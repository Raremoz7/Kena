<x-mail.layout title="Pagamento em duplicidade devolvido">
<h1 style="font-family:'Oswald','Arial Narrow','Helvetica Neue',Arial,sans-serif;color:#2A1F1A;text-transform:uppercase;font-size:22px;margin:0 0 12px;">Pagamento em duplicidade devolvido</h1>

<p style="color:#6B5F57;font-size:14px;line-height:1.6;margin:0;">Olá {{ $order->user->name }}, identificamos um pagamento em duplicidade no pedido <strong style="color:#2A1F1A;">{{ $order->reference }}</strong> e devolvemos R$ {{ number_format($amount, 2, ',', '.') }}. Sua compra continua válida.</p>
<p style="color:#6B5F57;font-size:13px;margin:8px 0 0;"><strong style="color:#2A1F1A;">{{ $event->title }}</strong></p>
<p style="color:#6B5F57;font-size:13px;margin:0;">{{ $sessionLabel }}</p>

<x-mail.info-panel>
<div style="color:#2A1F1A;font-size:14px;font-weight:600;">Valor devolvido: R$ {{ number_format($amount, 2, ',', '.') }}</div>
<div style="color:#6B5F57;font-size:12px;margin-top:6px;">O estorno aparece no seu meio de pagamento conforme o prazo do {{ $order->paymentProviderName() }}, instituição responsável pelo pagamento.</div>
</x-mail.info-panel>
</x-mail.layout>
