{{-- Company signature block. Expects $name and $caption. --}}
<div style="page-break-inside: avoid">
    @if ($signaturePath)
        <div class="signature-image"><img src="{{ $signaturePath }}"></div>
    @endif
    <div class="signature" @if ($signaturePath) style="margin-top: 0" @endif>
        <strong>{{ $name }}</strong><br>
        <span class="muted">{{ $caption }}, {{ setting('company_name') }}</span>
    </div>
</div>
