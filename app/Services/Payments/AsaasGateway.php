<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentException;
use App\Models\AsaasAccount;
use App\Models\Order;
use App\Models\Payment;
use App\Support\MercadoPagoSettings;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Adapter do Asaas. A cobrança nasce na SUBCONTA do organizador (a venda cai na
 * conta dele) e a taxa de serviço do pedido vai para a conta-pai da Somo por
 * split de valor fixo. Pix dentro do Kena; cartão pela fatura hospedada do Asaas.
 */
class AsaasGateway implements PaymentGateway
{
    public function chargeCard(
        Order $order,
        string $cardToken,
        int $installments,
        ?string $paymentMethodId,
        string $payerEmail,
        ?string $payerDoc,
    ): PaymentResult {
        // Sem dado de cartão no nosso servidor: o comprador paga na fatura segura do
        // Asaas (com logo e cores do Kena) e volta para o checkout.
        $account = $this->saleAccount($order);
        $client = AsaasClient::forAccount($account);

        try {
            $body = $this->chargeBody($client, $order, $payerEmail, $payerDoc, 'CREDIT_CARD');
            $body['dueDate'] = now()->format('Y-m-d');
            $body['callback'] = [
                'successUrl' => $this->returnUrl($order),
                'autoRedirect' => true,
            ];

            try {
                $payment = $client->post('/v3/payments', $body);
            } catch (PaymentException $e) {
                // Subconta sem site cadastrado: o Asaas recusa o retorno automático.
                // Cobra sem ele (o comprador volta pelo link da fatura) e avisa o time.
                if (! str_contains(mb_strtolower($e->getMessage()), 'domínio')) {
                    throw $e;
                }
                Log::warning('Asaas: subconta sem site cadastrado; cartão segue sem retorno automático.', ['conta' => $account->id]);
                unset($body['callback']);
                $payment = $client->post('/v3/payments', $body);
            }
        } catch (PaymentException $e) {
            Log::warning('Asaas: falha ao criar a cobrança do cartão.', ['pedido' => $order->id, 'erro' => $e->getMessage()]);

            throw new PaymentException('Não foi possível abrir o pagamento com cartão agora. Tente de novo ou use o Pix.');
        }

        $invoiceUrl = $payment['invoiceUrl'] ?? null;
        if (! is_string($invoiceUrl) || $invoiceUrl === '') {
            throw new PaymentException('Não foi possível abrir o pagamento com cartão agora. Tente de novo ou use o Pix.');
        }

        return new PaymentResult(
            gatewayPaymentId: (string) ($payment['id'] ?? ''),
            status: PaymentResult::STATUS_PENDING,
            method: 'card',
            raw: $payment,
        );
    }

    /** Para onde o Asaas devolve o comprador depois de pagar na fatura. */
    private function returnUrl(Order $order): string
    {
        if ($order->isPhotos()) {
            return route('photos.checkout', ['reference' => $order->reference]);
        }

        return route('checkout', ['reservation' => $order->reservation_id]);
    }

    /**
     * Corpo comum da cobrança: cliente, valor, referência e a taxa da plataforma por split.
     *
     * @return array<string, mixed>
     */
    private function chargeBody(AsaasClient $client, Order $order, string $payerEmail, ?string $payerDoc, string $billingType): array
    {
        $body = [
            'customer' => $this->customerId($client, $order, $payerEmail, $payerDoc),
            'billingType' => $billingType,
            'value' => round($order->total_cents / 100, 2),
            'dueDate' => now()->addDay()->format('Y-m-d'),
            'description' => 'Kena · '.$order->reference,
            'externalReference' => $order->reference,
        ];
        if ($order->fee_cents > 0) {
            $body['split'] = [[
                'walletId' => $this->platformWalletId(),
                'fixedValue' => round($order->fee_cents / 100, 2),
            ]];
        }

        return $body;
    }

    public function createPix(Order $order, string $payerEmail, ?string $payerDoc): PaymentResult
    {
        $account = $this->saleAccount($order);
        $client = AsaasClient::forAccount($account);

        try {
            // O Pix vale pelo prazo do Kena (a reserva): a cobrança é apagada ao expirar.
            $body = $this->chargeBody($client, $order, $payerEmail, $payerDoc, 'PIX');

            $payment = $client->post('/v3/payments', $body);
            $id = (string) ($payment['id'] ?? '');
            $qr = $client->get('/v3/payments/'.$id.'/pixQrCode');
        } catch (PaymentException $e) {
            Log::warning('Asaas: falha ao criar o Pix.', ['pedido' => $order->id, 'erro' => $e->getMessage()]);

            throw new PaymentException('Não foi possível gerar o Pix agora. Tente de novo ou fale com a organização.');
        }

        $minutes = MercadoPagoSettings::pixExpirationMinutes($order->organization_id);

        return new PaymentResult(
            gatewayPaymentId: $id,
            status: PaymentResult::STATUS_PENDING,
            method: 'pix',
            raw: $payment,
            pixQrBase64: isset($qr['encodedImage']) ? (string) $qr['encodedImage'] : null,
            pixCopyPaste: isset($qr['payload']) ? (string) $qr['payload'] : null,
            pixExpiresAt: Carbon::now()->addMinutes($minutes),
        );
    }

    public function fetchPayment(string $gatewayPaymentId): PaymentResult
    {
        $data = AsaasClient::forAccount($this->accountForPayment($gatewayPaymentId))
            ->get('/v3/payments/'.$gatewayPaymentId);

        return new PaymentResult(
            gatewayPaymentId: $gatewayPaymentId,
            status: ($data['deleted'] ?? false) === true
                ? PaymentResult::STATUS_CANCELLED
                : self::normalizeStatus((string) ($data['status'] ?? '')),
            method: ($data['billingType'] ?? 'PIX') === 'PIX' ? 'pix' : 'card',
            raw: $data,
        );
    }

    public function refund(string $gatewayPaymentId, ?int $amountCents = null, ?string $idempotencyKey = null): RefundResult
    {
        $body = $amountCents !== null ? ['value' => round($amountCents / 100, 2)] : [];

        try {
            AsaasClient::forAccount($this->accountForPayment($gatewayPaymentId))
                ->post('/v3/payments/'.$gatewayPaymentId.'/refund', $body);
        } catch (PaymentException $e) {
            Log::warning('Asaas: estorno recusado.', ['pagamento' => $gatewayPaymentId, 'erro' => $e->getMessage()]);

            return new RefundResult(false);
        }

        // O Asaas não dá id ao estorno: ele é identificado pelo pagamento (e pelo valor, se parcial).
        return new RefundResult(true, $gatewayPaymentId.($amountCents !== null ? ':'.$amountCents : ''));
    }

    public function cancelPayment(string $gatewayPaymentId): bool
    {
        try {
            $data = AsaasClient::forAccount($this->accountForPayment($gatewayPaymentId))
                ->delete('/v3/payments/'.$gatewayPaymentId);
        } catch (PaymentException $e) {
            Log::warning('Asaas: não consegui apagar a cobrança.', ['pagamento' => $gatewayPaymentId, 'erro' => $e->getMessage()]);

            return false;
        }

        return ($data['deleted'] ?? true) === true;
    }

    /** Status do Asaas no vocabulário do Kena. Desconhecido espera (nunca reprova sozinho). */
    public static function normalizeStatus(string $status): string
    {
        return match ($status) {
            'RECEIVED', 'CONFIRMED', 'RECEIVED_IN_CASH',
            // Estorno pedido: o dinheiro ainda é nosso até o REFUNDED.
            'REFUND_REQUESTED', 'REFUND_IN_PROGRESS' => PaymentResult::STATUS_APPROVED,
            'REFUNDED', 'CHARGEBACK_REQUESTED', 'CHARGEBACK_DISPUTE', 'AWAITING_CHARGEBACK_REVERSAL' => PaymentResult::STATUS_REFUNDED,
            'OVERDUE' => PaymentResult::STATUS_CANCELLED,
            default => PaymentResult::STATUS_PENDING,
        };
    }

    /** Subconta que recebe a venda: precisa estar aprovada pelo Asaas. */
    private function saleAccount(Order $order): AsaasAccount
    {
        $account = AsaasAccount::forOrganization($order->organization_id);
        if ($account === null || ! $account->isActive()) {
            throw new PaymentException('Este organizador ainda não pode receber pagamentos. Fale com a organização.');
        }

        return $account;
    }

    /** Subconta que criou o pagamento (mesmo que depois tenha sido desligada). */
    private function accountForPayment(string $gatewayPaymentId): AsaasAccount
    {
        $payment = Payment::withoutGlobalScopes()
            ->where('gateway', 'asaas')
            ->where('gateway_payment_id', $gatewayPaymentId)
            ->first();
        $organizationId = $payment !== null
            ? Order::withoutGlobalScopes()->whereKey($payment->order_id)->value('organization_id')
            : null;
        $account = $organizationId === null ? null : AsaasAccount::withoutGlobalScopes()
            ->where('organization_id', $organizationId)
            ->where('environment', config('kena.asaas.environment'))
            ->latest('id')
            ->first();

        return $account ?? throw new PaymentException('Conta do Asaas do pagamento não encontrada.');
    }

    /** Cliente (pagador) na subconta: reaproveita o do mesmo CPF. */
    private function customerId(AsaasClient $client, Order $order, string $email, ?string $doc): string
    {
        $cpf = preg_replace('/\D/', '', (string) $doc);
        if ($cpf !== '') {
            $found = $client->get('/v3/customers', ['cpfCnpj' => $cpf, 'limit' => 1]);
            $existing = data_get($found, 'data.0.id');
            if (is_string($existing) && $existing !== '') {
                return $existing;
            }
        }

        $created = $client->post('/v3/customers', array_filter([
            'name' => $order->user->name ?? 'Comprador',
            'email' => $email,
            'cpfCnpj' => $cpf !== '' ? $cpf : null,
            'notificationDisabled' => true,
        ], fn ($v) => $v !== null));

        return (string) ($created['id'] ?? throw new PaymentException('O Asaas não criou o cliente.'));
    }

    /** walletId da conta-pai (destino da taxa): do .env, senão da API, guardado por um dia. */
    private function platformWalletId(): string
    {
        $configured = config('kena.asaas.platform_wallet_id');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        $id = Cache::remember('asaas.platform_wallet_id.'.config('kena.asaas.environment'), now()->addDay(), function () {
            $wallet = data_get(AsaasClient::parent()->get('/v3/wallets/'), 'data.0.id');

            return is_string($wallet) ? $wallet : null;
        });

        return $id ?? throw new PaymentException('Não consegui descobrir a carteira da plataforma no Asaas.');
    }
}
