<?php

namespace Tests\Feature\Kena\Support;

use App\Models\Order;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentResult;
use App\Services\Payments\RefundResult;

/** Gateway de pagamento fake para testes — sem rede. */
class FakeGateway implements PaymentGateway
{
    public string $chargeStatus = PaymentResult::STATUS_APPROVED;

    public string $fetchStatus = PaymentResult::STATUS_APPROVED;

    /** Quantas cobranças de cartão foram feitas no gateway (espião). */
    public int $cardCharges = 0;

    public function chargeCard(
        Order $order,
        string $cardToken,
        int $installments,
        ?string $paymentMethodId,
        string $payerEmail,
        ?string $payerDoc,
    ): PaymentResult {
        $this->cardCharges++;

        return new PaymentResult('FAKE-'.$order->id, $this->chargeStatus, 'card', ['id' => 'FAKE-'.$order->id]);
    }

    /** Quantos Pix foram criados no gateway (espião). */
    public int $pixCreated = 0;

    /** @var list<string> IDs cancelados no gateway (espião). */
    public array $cancellations = [];

    /** Simula falha no cancelamento pelo gateway quando false. */
    public bool $cancelOk = true;

    public function cancelPayment(string $gatewayPaymentId): bool
    {
        $this->cancellations[] = $gatewayPaymentId;

        return $this->cancelOk;
    }

    /** CPF enviado no último Pix (espião). */
    public ?string $lastPixDoc = null;

    public function createPix(Order $order, string $payerEmail, ?string $payerDoc): PaymentResult
    {
        $this->pixCreated++;
        $this->lastPixDoc = $payerDoc;

        return new PaymentResult(
            'FAKE-PIX-'.$order->id,
            PaymentResult::STATUS_PENDING,
            'pix',
            ['id' => 'FAKE-PIX-'.$order->id],
            pixQrBase64: 'cXItYmFzZTY0',
            pixCopyPaste: '00020126-fake-pix',
            pixExpiresAt: now()->addMinutes(30),
        );
    }

    /** Status cru do Mercado Pago no payload consultado (ex.: charged_back). */
    public ?string $fetchMpStatus = null;

    public function fetchPayment(string $gatewayPaymentId): PaymentResult
    {
        $raw = ['id' => $gatewayPaymentId];
        if ($this->fetchMpStatus !== null) {
            $raw['status'] = $this->fetchMpStatus;
        }

        return new PaymentResult($gatewayPaymentId, $this->fetchStatus, 'pix', $raw);
    }

    /** @var list<string> IDs estornados (espião para asserções). */
    public array $refunds = [];

    /** @var list<int|null> Valores estornados, na ordem (null = total). */
    public array $refundAmounts = [];

    /** @var list<string|null> Chaves de idempotência recebidas, na ordem. */
    public array $refundKeys = [];

    /** Simula recusa de estorno pelo gateway quando false. */
    public bool $refundOk = true;

    public function refund(string $gatewayPaymentId, ?int $amountCents = null, ?string $idempotencyKey = null): RefundResult
    {
        $this->refunds[] = $gatewayPaymentId;
        $this->refundAmounts[] = $amountCents;
        $this->refundKeys[] = $idempotencyKey;

        return new RefundResult($this->refundOk, $this->refundOk ? 'FAKE-REFUND-'.count($this->refunds) : null);
    }
}
