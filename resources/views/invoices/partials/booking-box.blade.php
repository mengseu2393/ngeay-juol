{{-- Booking money on the first invoice: what was paid early, what the owner kept and why, what goes back. Table-based for dompdf. --}}
@php
    $booking = $invoice->booking;
    $bookingMoney = fn ($v) => \App\Support\Money::format($v, $booking->currency);
@endphp
@if ($booking)
    <table class="pay-tbl" style="margin-top: 18px;">
        <thead>
            <tr>
                <th colspan="2">{{ __('Holding deposit') }} · {{ $booking->paid_at->format('d-m-Y') }}</th>
                <th class="num">{{ $bookingMoney($booking->amount) }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($booking->deductions as $deduction)
                <tr>
                    <td colspan="2">{{ __('Kept') }}: {{ $deduction->reason }}</td>
                    <td class="num">-{{ $bookingMoney($deduction->amount) }}</td>
                </tr>
            @endforeach
            <tr>
                <td colspan="2">{{ $booking->closed_at ? __('Given back') : __('To give back at move-out') }}</td>
                <td class="num">{{ $bookingMoney($booking->closed_at ? $booking->refund_amount : $booking->refundDue()) }}</td>
            </tr>
        </tbody>
    </table>
@endif
