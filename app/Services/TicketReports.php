<?php
namespace App\Services;

use App\Models\{TicketEvent,TicketOrder};
use Illuminate\Support\Facades\DB;

class TicketReports {
    public function orders(array $filters=[],bool $includeRemoved=false) {
        $query=TicketOrder::query();
        if ($includeRemoved) $query->withoutGlobalScope('active');
        return $query->when($filters['q']??null,fn($q,$term)=>$q->where(function($q) use($term) {
            $q->where('reference','like','%'.$term.'%')->orWhere('booking_code','like','%'.$term.'%')
                ->orWhere('referral_code','like','%'.$term.'%')->orWhere('singer_name','like','%'.$term.'%')
                ->orWhereHas('customer',fn($q)=>$q->where('name','like','%'.$term.'%')->orWhere('email','like','%'.$term.'%'));
        }))->when($filters['status']??null,function($q,$status) {
            if ($status==='expired') $q->where(fn($q)=>$q->where('status','expired')->orWhere(fn($q)=>$q->where('status','awaiting_payment')->where('expires_at','<=',now())));
            else { $q->where('status',$status); if ($status==='awaiting_payment') $q->where('expires_at','>',now()); }
        });
    }
    public static function status(TicketOrder $order): string {
        return $order->status==='awaiting_payment' && $order->expires_at?->lte(now())?'expired':$order->status;
    }
    public static function fees(TicketOrder $order): int {
        return (int)array_sum($order->payment_snapshot['fees']??[]);
    }
    public function dashboard(?int $eventId=null): array {
        $events=TicketEvent::with('classes')->orderByDesc('starts_at')->get();
        $selected=$eventId ? $events->firstWhere('id',$eventId) : null;
        if ($eventId) abort_unless($selected,404);
        $scope=$selected ? $events->where('id',$selected->id) : $events;
        $orders=TicketOrder::whereIn('ticket_event_id',$scope->modelKeys())->withCount('items')->get();
        $totals=['capacity'=>0,'paid'=>0,'unpaid'=>0,'remaining'=>0,'revenue'=>0,'fees'=>0,'receipts'=>0,'discount'=>0,'paid_orders'=>0,'review'=>0,'unpaid_value'=>0];
        $rows=[]; $referrals=[]; $statuses=[];
        foreach ($scope as $event) {
            $row=['event'=>$event,'capacity'=>(int)$event->classes->sum('capacity'),'paid'=>0,'unpaid'=>0,'remaining'=>0,'revenue'=>0,'fees'=>0,'receipts'=>0,'discount'=>0,'paid_orders'=>0,'review'=>0,'unpaid_value'=>0];
            foreach ($orders->where('ticket_event_id',$event->id) as $order) {
                $status=self::status($order);
                $statuses[$status]=($statuses[$status]??0)+1;
                if ($status==='paid') {
                    $fees=self::fees($order); $revenue=$order->total-$fees;
                    $row['paid']+=$order->items_count; $row['paid_orders']++;
                    $row['revenue']+=$revenue; $row['fees']+=$fees; $row['receipts']+=$order->total; $row['discount']+=$order->discount;
                    if ($order->referral_code) {
                        $key=$order->referral_code;
                        if (!isset($referrals[$key])) $referrals[$key]=['name'=>$order->singer_name,'code'=>$key,'seats'=>0,'orders'=>0,'revenue'=>0];
                        $referrals[$key]['seats']+=$order->items_count; $referrals[$key]['orders']++; $referrals[$key]['revenue']+=$revenue;
                    }
                } elseif (in_array($status,['awaiting_payment','payment_review','midtrans_pending'],true)) {
                    $row['unpaid']+=$order->items_count; $row['unpaid_value']+=$order->total-self::fees($order);
                    if ($status==='payment_review') $row['review']++;
                }
            }
            $row['remaining']=max(0,$row['capacity']-$row['paid']-$row['unpaid']);
            foreach ($totals as $key=>$value) $totals[$key]+=$row[$key];
            $rows[]=$row;
        }
        $referrals=array_values($referrals);
        usort($referrals,fn($a,$b)=>($b['seats']<=>$a['seats']) ?: (($b['revenue']<=>$a['revenue']) ?: strcmp($a['code'],$b['code'])));

        // Attendance is counted per paid, active ticket. For "all concerts", the
        // headline is the unweighted average of each concert's attendance rate.
        $attendanceRows=DB::table('ticket_order_items as items')
            ->join('ticket_orders as orders','orders.id','=','items.ticket_order_id')
            ->whereIn('orders.ticket_event_id',$scope->modelKeys())
            ->where('orders.RowStatus',0)->where('orders.status','paid')->where('items.RowStatus',0)
            ->select('orders.ticket_event_id')
            ->selectRaw('COUNT(items.id) as paid_tickets')
            ->selectRaw('SUM(CASE WHEN items.checked_in_at IS NOT NULL THEN 1 ELSE 0 END) as checked_in_tickets')
            ->groupBy('orders.ticket_event_id')->get()->keyBy('ticket_event_id');
        $checkinStats=[];
        foreach ($scope as $event) {
            $stats=$attendanceRows->get($event->id);
            $paidTickets=(int)($stats->paid_tickets??0);
            $checkedIn=(int)($stats->checked_in_tickets??0);
            $checkinStats[]=['event'=>$event,'paid_tickets'=>$paidTickets,'checked_in_tickets'=>$checkedIn,
                'rate'=>$paidTickets?round($checkedIn/$paidTickets*100,1):null];
        }
        $measuredRates=array_values(array_filter(array_column($checkinStats,'rate'),fn($rate)=>$rate!==null));
        $checkinSummary=[
            'average_rate'=>count($measuredRates)?round(array_sum($measuredRates)/count($measuredRates),1):null,
            'paid_tickets'=>array_sum(array_column($checkinStats,'paid_tickets')),
            'checked_in_tickets'=>array_sum(array_column($checkinStats,'checked_in_tickets')),
            'concerts_counted'=>count($measuredRates),
        ];

        // This report intentionally ignores the selected-concert filter. A
        // customer counts as a repeat purchaser after buying paid tickets for
        // at least two distinct active concerts.
        $purchases=DB::table('ticket_orders as orders')
            ->join('ticket_order_items as items','items.ticket_order_id','=','orders.id')
            ->join('customers','customers.id','=','orders.customer_id')
            ->whereIn('orders.ticket_event_id',$events->modelKeys())
            ->where('orders.RowStatus',0)->where('orders.status','paid')->where('items.RowStatus',0)
            ->select('orders.customer_id','customers.name','customers.email','orders.ticket_event_id')
            ->selectRaw('COUNT(items.id) as paid_tickets')
            ->selectRaw('SUM(CASE WHEN items.checked_in_at IS NOT NULL THEN 1 ELSE 0 END) as checked_in_tickets')
            ->groupBy('orders.customer_id','customers.name','customers.email','orders.ticket_event_id')
            ->get();
        $purchasers=[];
        foreach ($purchases as $purchase) {
            $customerId=(int)$purchase->customer_id;
            if (!isset($purchasers[$customerId])) $purchasers[$customerId]=[
                'name'=>$purchase->name,'email'=>$purchase->email,'concerts_purchased'=>0,
                'concerts_attended'=>0,'concerts_no_show'=>0,'paid_tickets'=>0,
                'checked_in_tickets'=>0,'not_checked_in_tickets'=>0,
            ];
            $tickets=(int)$purchase->paid_tickets;
            $checkedIn=(int)$purchase->checked_in_tickets;
            $purchasers[$customerId]['concerts_purchased']++;
            $purchasers[$customerId]['concerts_attended']+=$checkedIn>0?1:0;
            $purchasers[$customerId]['concerts_no_show']+=$checkedIn===0?1:0;
            $purchasers[$customerId]['paid_tickets']+=$tickets;
            $purchasers[$customerId]['checked_in_tickets']+=$checkedIn;
            $purchasers[$customerId]['not_checked_in_tickets']+=$tickets-$checkedIn;
        }
        $purchaserRows=array_values(array_filter($purchasers,fn($purchaser)=>$purchaser['concerts_purchased']>=2));
        usort($purchaserRows,fn($a,$b)=>($b['concerts_purchased']<=>$a['concerts_purchased']) ?: strcmp($a['name'],$b['name']));

        return compact('events','selected','totals','rows','statuses','checkinStats','checkinSummary','purchaserRows')+['referrals'=>array_slice($referrals,0,5),'generatedAt'=>now()->timezone('Asia/Jakarta')];
    }
}
