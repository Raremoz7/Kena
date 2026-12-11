<x-mail.layout title="Reembolso confirmado">
<h1 style="font-family:'Oswald','Arial Narrow','Helvetica Neue',Arial,sans-serif;color:#2A1F1A;text-transform:uppercase;font-size:22px;margin:0 0 12px;">Reembolso confirmado</h1>

@if ($partial)
<p style="color:#6B5F57;font-size:14px;line-height:1.6;margin:0;">Olá {{ $order->user->name }}, o reembolso de {{ count($seatCodes) === 1 ? 'um ingresso' : count($seatCodes).' ingressos' }} do pedido <strong style="color:#2A1F1A;">{{ $order->reference }}</strong> foi processado.</p>
@else
<p style="color:#6B5F57;font-size:14px;line-height:1.6;margin:0;">Olá {{ $order->user->name }}, seu reembolso do pedido <strong style="color:#2A1F1A;">{{ $order->reference }}</strong> foi processado.</p>
@endif
<p style="color:#6B5F57;font-size:13px;margin:8px 0 0;"><strong style="color:#2A1F1A;">{{ $event->title }}</strong></p>
<p style="color:#6B5F57;font-size:13px;margin:0;">{{ $sessionLabel }}</p>

<x-mail.info-panel>
@if ($seatCodes !== [])
<div style="color:#6B5F57;font-size:13px;margin-bottom:6px;">{{ count($seatCodes) === 1 ? 'Assento reembolsado' : 'Assentos reembolsados' }}: <strong style="color:#2A1F1A;">{{ implode(', ', $seatCodes) }}</strong></div>
@endif
<div style="color:#2A1F1A;font-size:14px;font-weight:600;">Valor reembolsado: R$ {{ number_format($amount, 2, ',', '.') }}</div>
<div style="color:#6B5F57;font-size:12px;margin-top:6px;">O estorno aparece no seu meio de pagamento conforme o prazo do {{ $order->paymentProviderName() }}, instituição responsável pelo pagamento.</div>
</x-mail.info-panel>

@if (filled($reason ?? null))
<p style="color:#6B5F57;font-size:13px;margin:0 0 8px;">Motivo: {{ $reason }}</p>
@endif
@if ($isPhotos ?? false)
<p style="color:#6B5F57;font-size:13px;margin:0;">O download das fotos desse pedido foi encerrado.</p>
@elseif ($partial)
<p style="color:#6B5F57;font-size:13px;margin:0;">Os demais ingressos desse pedido continuam válidos.</p>
@else
<p style="color:#6B5F57;font-size:13px;margin:0;">Seus ingressos desse pedido foram cancelados.</p>
@endif
</x-mail.layout>
