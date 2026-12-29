@extends('pdf.layout')

@section('title', "Payment Receipt {$payment->receipt_number}")
@section('doc-title', 'MONEY RECEIPT')
@section('client-label', 'Received From')

@section('doc-meta')
    <div style="margin-top: 6px">Receipt No: <strong>{{ $payment->receipt_number }}</strong></div>
    <div class="muted">Date: {{ $payment->paid_at->format('d M Y') }}</div>
    <div style="margin-top: 8px"><span class="stamp" style="color: #047857; border-color: #047857">PAID</span></div>
@endsection

@section('content')
    @php
        // Only payments up to and including this one, so re-generating an old receipt stays accurate.
        $receivedToDate = $project->payments
            ->filter(fn ($p) => $p->paid_at->lt($payment->paid_at) || ($p->paid_at->eq($payment->paid_at) && $p->id <= $payment->id))
            ->sum('amount');
        $outstanding = max(0, (float) $project->total_value - $receivedToDate);

        // The uploaded signature is the signatory's, so never print it above another receiver's name.
        $normalize = fn (?string $name): string => (string) str($name)->squish()->lower();
        $signedBySignatory = ! $payment->receiver
            || $normalize($payment->receiver->name) === $normalize(setting('signatory_name'));
    @endphp

    <table class="items" style="margin-top: 20px">
        <thead>
            <tr>
                <th style="width: 34%">Particulars</th>
                <th>Details</th>
            </tr>
        </thead>
        <tbody>
            <tr><td>Amount received</td><td><strong>{{ bdt($payment->amount) }}</strong></td></tr>
            <tr><td>Amount in words</td><td>{{ \App\Support\AmountInWords::taka($payment->amount) }}</td></tr>
            <tr><td>Payment for</td><td>{{ $payment->paymentRequest?->stage ?? 'Project payment' }} — {{ $project->name }}</td></tr>
            @if ($payment->paymentRequest)
                <tr><td>Against invoice</td><td>{{ $payment->paymentRequest->number }}</td></tr>
            @endif
            <tr><td>Payment method</td><td>{{ $payment->method->getLabel() }}</td></tr>
            @if ($payment->reference)
                <tr><td>Transaction / reference no.</td><td>{{ $payment->reference }}</td></tr>
            @endif
            <tr><td>Payment date</td><td>{{ $payment->paid_at->format('d M Y') }}</td></tr>
            @if ($payment->notes)
                <tr><td>Notes</td><td class="pre">{{ $payment->notes }}</td></tr>
            @endif
        </tbody>
    </table>

    <h2>Project Account Summary</h2>
    <table class="totals" style="width: 55%">
        <tr><td>Total project value</td><td class="right">{{ bdt($project->total_value) }}</td></tr>
        <tr><td>Total received (incl. this payment)</td><td class="right">{{ bdt($receivedToDate) }}</td></tr>
        <tr class="grand"><td>Outstanding balance</td><td class="right">{{ bdt($outstanding) }}</td></tr>
    </table>

    <div class="words">Thank you for your payment.@if ($outstanding <= 0) This project is fully paid.@endif</div>

    <table style="margin-top: 10px">
        <tr>
            <td>
                @include('pdf.signature', [
                    'name' => $payment->receiver?->name ?? (setting('signatory_name') ?: setting('company_name')),
                    'caption' => 'Received by',
                    'signed' => $signedBySignatory,
                ])
            </td>
            <td class="right muted" style="vertical-align: bottom; font-size: 9px">
                Computer-generated receipt — {{ now()->format('d M Y, h:i A') }}
            </td>
        </tr>
    </table>
@endsection
