<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\Payments\AsaasSubaccountService;
use App\Services\Payments\PaymentGateway;
use App\Services\PaymentService;
use App\Support\MercadoPagoSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Rede de segurança do pagamento: consulta o gateway para pagamentos pendentes
 * (pega aprovações que o webhook perdeu) e expira Pix vencido (libera assentos).
 */
class ReconcilePayments extends Command
{
    protected $signature = 'kena:reconcile-payments';

    protected $description = 'Reconcilia pagamentos pendentes com o gateway e expira Pix vencido';

    public function handle(PaymentService $payments, PaymentGateway $gateway): int
    {
        // O Asaas tem credencial por subconta (no banco): ligado, a conciliação roda mesmo sem Mercado Pago.
        if (! MercadoPagoSettings::anyCredentials() && ! AsaasSubaccountService::enabled()) {
            $this->info('Sem credenciais de pagamento — nada a reconciliar.');

            return self::SUCCESS;
        }

        $reconciled = $this->reconcilePending($payments, $gateway);
        $expired = $this->expireOverduePix($payments, $gateway) + $this->expireAbandonedHostedCards($payments, $gateway);

        $this->info("Reconciliados: {$reconciled} · Pagamentos expirados: {$expired}");

        return self::SUCCESS;
    }

    private function reconcilePending(PaymentService $payments, PaymentGateway $gateway): int
    {
        $count = 0;
        $pending = Payment::query()
            ->where('status', Payment::STATUS_PENDING)
            ->whereNotNull('gateway_payment_id')
            ->with('order')
            ->get();

        foreach ($pending as $payment) {
            try {
                $result = $gateway->fetchPayment((string) $payment->gateway_payment_id);
                $payments->sync($payment, $result);
                $count++;
            } catch (\Throwable $e) {
                Log::warning('Reconciliação falhou', ['payment' => $payment->id, 'erro' => $e->getMessage()]);
            }
        }

        return $count;
    }

    private function expireOverduePix(PaymentService $payments, PaymentGateway $gateway): int
    {
        $count = 0;
        $overdue = Payment::query()
            ->where('status', Payment::STATUS_PENDING)
            ->where('method', Payment::METHOD_PIX)
            ->whereNotNull('pix_expires_at')
            ->where('pix_expires_at', '<=', now())
            ->with('order')
            ->get();

        foreach ($overdue as $payment) {
            // Pix do Asaas não vence sozinho no nosso prazo (a cobrança vale até o dia
            // seguinte): apaga antes de liberar os lugares. Se o Asaas recusar (pagou no
            // meio), mantém o pedido e o webhook cuida.
            if ($payment->gateway === 'asaas' && ! $gateway->cancelPayment((string) $payment->gateway_payment_id)) {
                continue;
            }
            $payments->expirePending($payment);
            $count++;
        }

        return $count;
    }

    /**
     * Cartão aberto na fatura do Asaas e nunca pago: apaga a cobrança (devolve o
     * limite da subconta e fecha o link) e libera os lugares. Se o Asaas recusar
     * apagar (pagou no meio), a cobrança fica e o webhook cuida.
     */
    private function expireAbandonedHostedCards(PaymentService $payments, PaymentGateway $gateway): int
    {
        $count = 0;
        $abandoned = Payment::query()
            ->where('status', Payment::STATUS_PENDING)
            ->where('method', Payment::METHOD_CARD)
            ->where('gateway', 'asaas')
            ->whereNotNull('gateway_payment_id')
            ->where('created_at', '<=', now()->subMinutes(PaymentService::HOSTED_CARD_MINUTES + 5))
            ->with('order')
            ->get();

        foreach ($abandoned as $payment) {
            if (! $gateway->cancelPayment((string) $payment->gateway_payment_id)) {
                continue;
            }
            $payments->expirePending($payment);
            $count++;
        }

        return $count;
    }
}
