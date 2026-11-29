@extends('portal.ticketing.layout')
@section('ticket-page-title', 'Check In Records')

@section('ticket-content')
<div class="section-heading">
    <div>
        <div class="eyebrow">Ticketing / Entrance</div>
        <h1 class="admin-title">Check In Records</h1>
        <p class="muted">Checked in guests, their seat, check-in time, and the staff member who checked them in.</p>
    </div>
    <a class="btn btn-primary" href="{{ route('portal.ticketing.checkin.records.export') }}">Export Excel ↗</a>
</div>

<div class="table-responsive"><table>
    <thead><tr><th>Booking Code</th><th>Customer Name</th><th>Customer Phone Number</th><th>Customer Seat</th><th>Checked in Time</th><th>Checkin Officer</th></tr></thead>
    <tbody>
    @forelse($records as $item)
        <tr>
            <td><strong>{{ $item->order?->booking_code ?? '—' }}</strong></td>
            <td>{{ $item->order?->customer?->name ?? '—' }}</td>
            <td>{{ $item->order?->customer?->phone ?? '—' }}</td>
            <td>{{ $item->seat_label ?: 'Free Seating' }}</td>
            <td>{{ $item->checked_in_at?->timezone('Asia/Jakarta')->format('Y-m-d H:i:s') ?? '—' }}</td>
            <td>{{ $item->checkinOfficer?->name ?? '—' }}</td>
        </tr>
    @empty
        <tr><td colspan="6">No checked-in tickets found.</td></tr>
    @endforelse
    </tbody>
</table></div>
{{ $records->links('portal.components.pagination') }}
@endsection
