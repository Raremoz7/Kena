<x-mail.layout :title="$heading">
<h1 style="font-family:'Oswald','Arial Narrow','Helvetica Neue',Arial,sans-serif;color:#2A1F1A;text-transform:uppercase;font-size:22px;margin:0 0 12px;">{{ $heading }}</h1>

<p style="color:#6B5F57;font-size:14px;line-height:1.6;margin:0;">{{ $intro }}</p>

<x-mail.info-panel>
@foreach ($lines as $label => $value)
<div style="color:#6B5F57;font-size:13px;margin-bottom:4px;">{{ $label }}: <strong style="color:#2A1F1A;">{{ $value }}</strong></div>
@endforeach
</x-mail.info-panel>

<p style="color:#2A1F1A;font-size:14px;font-weight:600;margin:0;">{{ $action }}</p>
</x-mail.layout>
