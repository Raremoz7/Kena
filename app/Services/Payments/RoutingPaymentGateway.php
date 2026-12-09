<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentException;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Payment;

/**
 * Escolhe o provedor de pagamento certo para cada operação.
 *
 * Cobrança nova (cartão, Pix): vale o provedor da organização dona do pedido.
 * Operação num pagamento que já existe (consulta, estorno, cancelamento): vale o
 * provedor gravado no próprio pagamento, mesmo que a organização tenha trocado de
 * provedor depois. Pagamentos antigos sem provedor reconhecido seguem no Mercado Pago.
 */
class RoutingPaymentGateway implements PaymentGateway
{
    public function chargeCard(
        Order $order,
        string $cardToken,
        int $installments,
        ?string $paymentMethodId,
        string $payerEmail,
        ?string $payerDoc,
    ): PaymentResult {
        return $this->forOrder($order)->chargeCard($order, $cardToken, $installments, $paymentMethodId, $payerEmail, $payerDoc);
    }

    public function createPix(Order $order, string $payerEmail, ?string $payerDoc): PaymentResult
    {
        return $this->forOrder($order)->createPix($order, $payerEmail, $payerDoc);
    }

    public function fetchPayment(string $gatewayPaymentId): PaymentResult
    {
        return $this->forGatewayPayment($gatewayPaymentId)->fetchPayment($gatewayPaymentId);
    }

    public function refund(string $gatewayPaymentId, ?int $amountCents = null, ?string $idempotencyKey = null): RefundResult
    {
        return $this->forGatewayPayment($gatewayPaymentId)->refund($gatewayPaymentId, $amountCents, $idempotencyKey);
    }

    public function cancelPayment(string $gatewayPaymentId): bool
    {
        return $this->forGatewayPayment($gatewayPaymentId)->cancelPayment($gatewayPaymentId);
    }

    /** Provedor da organização dona do pedido. */
    public static function providerForOrder(Order $order): string
    {
        return self::providerForOrganization((int) $order->organization_id);
    }

    public static function providerForOrganization(?int $organizationId): string
    {
        $provider = $organizationId === null ? null : Organization::query()->whereKey($organizationId)->value('payment_provider');

        return is_string($provider) && $provider !== '' ? $provider : Organization::PROVIDER_MERCADOPAGO;
    }

    private function forOrder(Order $order): PaymentGateway
    {
        return $this->resolve(self::providerForOrder($order));
    }

    private function forGatewayPayment(string $gatewayPaymentId): PaymentGateway
    {
        $provider = $gatewayPaymentId === '' ? null : Payment::withoutGlobalScopes()
            ->where('gateway_payment_id', $gatewayPaymentId)
            ->value('gateway');

        return $this->resolve(is_string($provider) ? $provider : Organization::PROVIDER_MERCADOPAGO);
    }

    private function resolve(string $provider): PaymentGateway
    {
        return match ($provider) {
            Organization::PROVIDER_MERCADOPAGO => app(MercadoPagoGateway::class),
            Organization::PROVIDER_ASAAS => app(AsaasGateway::class),
            default => throw new PaymentException('Provedor de pagamento não suportado: '.$provider),
        };
    }
}
