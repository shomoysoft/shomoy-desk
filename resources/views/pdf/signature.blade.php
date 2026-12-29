{{-- Company signature block. Expects $name and $caption; pass $signed = false to leave the line blank. --}}
@php
    $showSignature = $signaturePath && ($signed ?? true);
@endphp
<div style="page-break-inside: avoid">
    @if ($showSignature)
        <div class="signature-image"><img src="{{ $signaturePath }}"></div>
    @endif
    <div class="signature" @if ($showSignature) style="margin-top: 0" @endif>
        <strong>{{ $name }}</strong><br>
        <span class="muted">{{ $caption }}, {{ setting('company_name') }}</span>
    </div>
</div>
