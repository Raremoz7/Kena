<?php

namespace App\Services;

use App\Models\AsaasAccount;
use App\Models\Payment;
use App\Models\WebhookEvent;
use App\Services\Payments\AsaasSubaccountService;
use App\Services\Payments\PaymentGateway;
use Illuminate\Support\Facades\Log;

/** Processamento idempotente de webhooks do Mercado Pago. */
class WebhookService
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly PaymentService $payments,
        private readonly AsaasSubaccountService $asaasAccounts,
    ) {}

    /**
     * Webhook do Asaas (já autenticado pelo token da subconta). Idempotente pelo
     * id do evento; eventos de cobrança reconciliam o pagamento na API, eventos
     * de conta atualizam o status de aprovação da subconta.
     *
     * @param  array<string, mixed>  $payload
     */
    public function handleAsaas(AsaasAccount $account, array $payload): void
    {
        $eventId = (string) ($payload['id'] ?? '');
        $event = (string) ($payload['event'] ?? '');
        if ($eventId === '' || $event === '') {
            return;
        }

        /** @var WebhookEvent $record */
        $record = WebhookEvent::firstOrCreate(
            ['gateway' => 'asaas', 'gateway_event_id' => $eventId],
            ['type' => $event, 'payload' => $payload],
        );
        if ($record->processed_at !== null) {
            return;
        }

        if (str_starts_with($event, 'ACCOUNT_STATUS_')) {
            $this->asaasAccounts->refreshStatus($account);
        } elseif (str_starts_with($event, 'PAYMENT_')) {
            $paymentId = (string) data_get($payload, 'payment.id', '');
            // Pagamento que ainda não existe aqui (ou de outra subconta): não é erro do Asaas,
            // então responde 200 igual e deixa a conciliação periódica resolver.
            if ($paymentId !== '' && ! $this->reconcileAsaas($account, $paymentId)) {
                return;
            }
        }

        $record->update(['processed_at' => now()]);
    }

    private function reconcileAsaas(AsaasAccount $account, string $gatewayPaymentId): bool
    {
        $payment = Payment::withoutGlobalScopes()
            ->where('gateway', 'asaas')
            ->where('gateway_payment_id', $gatewayPaymentId)
            ->first();
        // Só reconcilia pagamento da própria subconta que mandou o evento.
        if ($payment === null || (int) $payment->order()->withoutGlobalScopes()->value('organization_id') !== $account->organization_id) {
            return false;
        }

        return $this->reconcile($gatewayPaymentId);
    }

    /** @param array<string, mixed> $payload */
    public function handleMercadoPago(array $payload): void
    {
        $type = $payload['type'] ?? $payload['topic'] ?? null;
        $paymentId = $this->extractPaymentId($payload);
        $eventId = (string) ($payload['id'] ?? $paymentId);

        if ($eventId === '') {
            return;
        }

        /** @var WebhookEvent $record */
        $record = WebhookEvent::firstOrCreate(
            ['gateway' => 'mercadopago', 'gateway_event_id' => $eventId],
            ['type' => is_string($type) ? $type : null, 'payload' => $payload],
        );

        if ($record->processed_at !== null) {
            return; // já processado
        }

        if ($paymentId !== '' && ($type === 'payment' || $type === null)) {
            // Se o Payment ainda não existe (webhook chegou durante o pay()),
            // NÃO marca como processado — a reentrega do MP reprocessa depois.
            if (! $this->reconcile($paymentId)) {
                return;
            }
        }

        $record->update(['processed_at' => now()]);
    }

    /**
     * IPN (formato antigo): o `id` da query é o do PAGAMENTO, não o de um evento.
     * Não passa por WebhookEvent, senão a 2ª IPN do mesmo pagamento (ex.: aprovado
     * e depois estornado) seria descartada como já processada. Reconciliar é
     * idempotente (consulta o estado atual na API e PaymentService::sync()).
     */
    public function handleMercadoPagoIpn(string $paymentId): void
    {
        if ($paymentId !== '') {
            $this->reconcile($paymentId);
        }
    }

    private function reconcile(string $gatewayPaymentId): bool
    {
        $payment = Payment::where('gateway_payment_id', $gatewayPaymentId)->first();
        if ($payment === null) {
            return false;
        }

        try {
            $result = $this->gateway->fetchPayment($gatewayPaymentId);
        } catch (\Throwable $e) {
            Log::warning('Falha ao reconciliar pagamento MP', ['id' => $gatewayPaymentId, 'erro' => $e->getMessage()]);

            // Erro transitório na consulta: deixa reprocessar na reentrega.
            return false;
        }

        $this->payments->sync($payment, $result);

        return true;
    }

    /** @param array<string, mixed> $payload */
    private function extractPaymentId(array $payload): string
    {
        if (isset($payload['data']['id'])) {
            return (string) $payload['data']['id'];
        }
        if (isset($payload['resource']) && is_string($payload['resource'])) {
            return (string) preg_replace('/\D/', '', $payload['resource']);
        }

        return '';
    }
}
