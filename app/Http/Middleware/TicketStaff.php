<?php
namespace App\Http\Middleware;
use Closure;
use Illuminate\Support\Facades\Auth;
class TicketStaff {
    public function handle($request, Closure $next, $access = 'admin') {
        $user = Auth::guard('portal')->user();
        abort_unless($user && match ($access) {
            'fees' => $user->canManagePayments(),
            'review' => $user->isAdministrator() || $user->isAdm2() || $user->hasRole('ticket_operator'),
            'checkin-records' => $user->canManageTicketing(),
            default => $user->isAdministrator() || $user->isAdm2(),
        },403);
        return $next($request);
    }
}
