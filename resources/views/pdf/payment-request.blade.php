@extends('pdf.layout')

@section('title', "Proforma Invoice {$request->number}")
@section('doc-title', 'PROFORMA INVOICE')
@section('client-label', 'Billed To')

@section('doc-meta')
    <div style="margin-top: 6px">No: <strong>{{ $request->number }}</strong></div>
    <div class="muted">Date: {{ $request->issue_date->format('d M Y') }}</div>
    @if ($request->due_date)
        <div><strong>Due: {{ $request->due_date->format('d M Y') }}</strong></div>
    @endif
@endsection

@section('content')
    @php
        $previouslyPaid = $project->payments->where('payment_request_id', '!=', $request->id)->sum('amount');
    @endphp

    <table class="items" style="margin-top: 20px">
        <thead>
            <tr>
                <th>Description</th>
                <th class="right" style="width: 14%">Share</th>
                <th class="right" style="width: 22%">Amount</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>
                    <strong>{{ $request->stage }}</strong>
                    <div class="muted">{{ $project->name }} ({{ $project->code }})</div>
                    @if ($request->notes)<div class="muted pre">{{ $request->notes }}</div>@endif
                </td>
                <td class="right">{{ $request->percentage ? rtrim(rtrim(number_format($request->percentage, 2), '0'), '.').'%' : '—' }}</td>
                <td class="right">{{ bdt($request->amount) }}</td>
            </tr>
        </tbody>
    </table>

    <table style="margin-top: 6px">
        <tr>
            <td style="width: 50%"></td>
            <td>
                <table class="totals">
                    <tr><td class="muted">Total project value</td><td class="right muted">{{ bdt($project->total_value) }}</td></tr>
                    <tr><td class="muted">Received to date</td><td class="right muted">{{ bdt($previouslyPaid) }}</td></tr>
                    <tr class="grand"><td>Amount Payable</td><td class="right">{{ bdt($request->amount) }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    <div class="words"><strong>In words:</strong> {{ \App\Support\AmountInWords::taka($request->amount) }}</div>

    @if (setting('bank_details') || setting('mobile_banking'))
        <h2>Payment Information</h2>
        <table>
            <tr>
                @if (setting('bank_details'))
                    <td style="width: 55%; padding-right: 10px"><div class="label">Bank Transfer</div><div class="pre">{{ setting('bank_details') }}</div></td>
                @endif
                @if (setting('mobile_banking'))
                    <td><div class="label">Mobile Banking</div><div class="pre">{{ setting('mobile_banking') }}</div></td>
                @endif
            </tr>
        </table>
    @endif

    @if (setting('invoice_terms'))
        <h2>Notes</h2>
        <div class="pre muted">{{ setting('invoice_terms') }}</div>
    @endif

    <div class="muted" style="margin-top: 14px; font-size: 9px">This is a proforma invoice (payment request). An official money receipt will be issued once payment is received.</div>

    <div class="signature">
        <strong>{{ setting('signatory_name') ?: setting('company_name') }}</strong><br>
        <span class="muted">{{ setting('signatory_title') }}, {{ setting('company_name') }}</span>
    </div>
@endsection
