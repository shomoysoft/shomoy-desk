@extends('pdf.layout')

@section('title', "Proposal {$proposal->number}")
@section('doc-title', 'PROPOSAL')

@section('doc-meta')
    <div style="margin-top: 6px">No: <strong>{{ $proposal->number }}</strong></div>
    <div class="muted">Date: {{ $proposal->issue_date->format('d M Y') }}</div>
    @if ($proposal->valid_until)
        <div class="muted">Valid until: {{ $proposal->valid_until->format('d M Y') }}</div>
    @endif
@endsection

@section('content')
    <div style="margin-top: 18px; font-size: 14px; font-weight: bold">{{ $proposal->title }}</div>
    @if ($proposal->package_name)
        <div class="muted">Package: {{ $proposal->package_name }}</div>
    @endif

    @if ($proposal->introduction)
        <h2>Introduction</h2>
        <div class="pre">{{ $proposal->introduction }}</div>
    @endif

    @if ($proposal->scope)
        <h2>Scope of Work</h2>
        <div class="pre">{{ $proposal->scope }}</div>
    @endif

    <h2>Investment</h2>
    <table class="items">
        <thead>
            <tr>
                <th style="width: 6%">#</th>
                <th>Description</th>
                <th class="right" style="width: 9%">Qty</th>
                <th class="right" style="width: 17%">Unit Price</th>
                <th class="right" style="width: 18%">Amount</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($proposal->items ?? [] as $item)
                <tr>
                    <td>{{ $loop->iteration }}</td>
                    <td>
                        <strong>{{ $item['description'] ?? '' }}</strong>
                        @if (! empty($item['details']))
                            <div class="muted pre">{{ $item['details'] }}</div>
                        @endif
                    </td>
                    <td class="right">{{ $item['quantity'] ?? 1 }}</td>
                    <td class="right">{{ bdt($item['unit_price'] ?? 0) }}</td>
                    <td class="right">{{ bdt((float) ($item['quantity'] ?? 1) * (float) ($item['unit_price'] ?? 0)) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <table style="margin-top: 6px">
        <tr>
            <td style="width: 55%"></td>
            <td>
                <table class="totals">
                    @if ((float) $proposal->discount > 0)
                        <tr><td>Subtotal</td><td class="right">{{ bdt($proposal->subtotal()) }}</td></tr>
                        <tr><td>Discount</td><td class="right">- {{ bdt($proposal->discount) }}</td></tr>
                    @endif
                    <tr class="grand"><td>Total</td><td class="right">{{ bdt($proposal->total) }}</td></tr>
                </table>
            </td>
        </tr>
    </table>

    <div class="words"><strong>In words:</strong> {{ \App\Support\AmountInWords::taka($proposal->total) }}</div>

    @if ($proposal->timeline || $proposal->payment_terms)
        <h2>Timeline &amp; Payment</h2>
        <table>
            <tr>
                @if ($proposal->timeline)
                    <td style="width: 50%"><div class="label">Estimated Timeline</div>{{ $proposal->timeline }}</td>
                @endif
                @if ($proposal->payment_terms)
                    <td><div class="label">Payment Schedule</div>{{ $proposal->payment_terms }}</td>
                @endif
            </tr>
        </table>
    @endif

    @if ($proposal->terms)
        <h2>Terms &amp; Conditions</h2>
        <div class="pre muted">{{ $proposal->terms }}</div>
    @endif

    <table style="margin-top: 10px">
        <tr>
            <td>
                <div class="signature">
                    <strong>{{ setting('signatory_name') ?: setting('company_name') }}</strong><br>
                    <span class="muted">{{ setting('signatory_title') }}, {{ setting('company_name') }}</span>
                </div>
            </td>
            <td>
                <div class="signature" style="margin-left: auto">
                    <strong>Accepted by</strong><br>
                    <span class="muted">{{ $project->client->company_name }}</span>
                </div>
            </td>
        </tr>
    </table>
@endsection
