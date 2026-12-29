@php
    $brand = setting('brand_color');
    $client = $project->client;
@endphp
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>@yield('title')</title>
    <style>
        @page { margin: 32px 40px 60px; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10.5px; color: #1e293b; line-height: 1.45; }
        table { width: 100%; border-collapse: collapse; }
        td { vertical-align: top; }
        h2 { font-size: 13px; color: {{ $brand }}; margin: 18px 0 6px; padding-bottom: 4px; border-bottom: 1px solid #e2e8f0; }
        .brand { color: {{ $brand }}; }
        .muted { color: #64748b; }
        .right { text-align: right; }
        .center { text-align: center; }
        .doc-title { font-size: 24px; font-weight: bold; color: {{ $brand }}; letter-spacing: 1px; }
        .label { font-size: 8.5px; text-transform: uppercase; font-weight: bold; color: #64748b; letter-spacing: .5px; }
        .box { border: 1px solid #e2e8f0; border-radius: 6px; padding: 10px 12px; }
        .items th { background: {{ $brand }}; color: #fff; text-align: left; padding: 7px 8px; font-size: 9px; text-transform: uppercase; }
        .items td { padding: 7px 8px; border-bottom: 1px solid #e2e8f0; }
        .totals td { padding: 4px 8px; }
        .grand td { font-size: 12.5px; font-weight: bold; border-top: 2px solid {{ $brand }}; padding-top: 7px; }
        .words { background: #f1f5f9; border-left: 3px solid {{ $brand }}; padding: 7px 10px; margin-top: 12px; }
        .pre { white-space: pre-line; }
        .signature { margin-top: 50px; width: 220px; border-top: 1px solid #94a3b8; padding-top: 4px; }
        .signature-image { height: 50px; }
        .signature-image img { max-height: 48px; max-width: 220px; }
        .footer { position: fixed; bottom: -40px; left: 0; right: 0; text-align: center; font-size: 8.5px; color: #94a3b8; border-top: 1px solid #e2e8f0; padding-top: 6px; }
        .stamp { display: inline-block; padding: 4px 14px; border: 2px solid; border-radius: 6px; font-weight: bold; font-size: 12px; letter-spacing: 2px; }
    </style>
</head>
<body>
    <div class="footer">
        {{ setting('company_name') }}
        @if (setting('company_website')) · {{ setting('company_website') }} @endif
        @if (setting('company_email')) · {{ setting('company_email') }} @endif
        @if (setting('company_phone')) · {{ setting('company_phone') }} @endif
    </div>

    <table>
        <tr>
            <td style="width: 58%">
                @if ($logoPath)
                    <img src="{{ $logoPath }}" style="height: 54px; margin-bottom: 6px">
                @endif
                <div style="font-size: 17px; font-weight: bold" class="brand">{{ setting('company_name') }}</div>
                @if (setting('company_tagline'))<div class="muted">{{ setting('company_tagline') }}</div>@endif
                <div class="muted" style="margin-top: 4px">
                    {{ setting('company_address') }}<br>
                    {{ collect([setting('company_phone'), setting('company_email')])->filter()->implode(' · ') }}
                </div>
            </td>
            <td class="right">
                <div class="doc-title">@yield('doc-title')</div>
                @yield('doc-meta')
            </td>
        </tr>
    </table>

    <table style="margin-top: 20px">
        <tr>
            <td style="width: 50%; padding-right: 8px">
                <div class="box">
                    <div class="label">@yield('client-label', 'Prepared For')</div>
                    <div style="font-size: 12.5px; font-weight: bold; margin-top: 3px">{{ $client->company_name }}</div>
                    @if ($client->contact_person)
                        <div>{{ $client->contact_person }}@if ($client->designation), {{ $client->designation }}@endif</div>
                    @endif
                    @if ($client->address)<div class="muted">{{ $client->address }}</div>@endif
                    <div class="muted">{{ collect([$client->phone, $client->email])->filter()->implode(' · ') }}</div>
                </div>
            </td>
            <td style="width: 50%; padding-left: 8px">
                <div class="box">
                    <div class="label">Project</div>
                    <div style="font-size: 12.5px; font-weight: bold; margin-top: 3px">{{ $project->name }}</div>
                    <div class="muted">Project ID: {{ $project->code }}</div>
                    @if ($project->type)<div class="muted">Type: {{ $project->type }}</div>@endif
                </div>
            </td>
        </tr>
    </table>

    @yield('content')
</body>
</html>
