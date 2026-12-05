<?php

namespace App\Services;

use App\Mail\OpsAlertMail;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PlatformAdmin;
use App\Support\Money;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Alertas operacionais por e-mail ao administrador da plataforma. Nunca
 * quebra o fluxo de quem chama: qualquer erro ao montar ou enfileirar o
 * alerta é logado e engolido. Sem destinatário configurado, só loga.
 *
 * Throttle: o mesmo tipo de alerta, para o mesmo pedido, sai no máximo uma
 * vez a cada 24h. O alerta do Drive é agregado (limite de falhas numa janela,
 * no máximo 1 por hora).
 */
class OpsAlerts
{
    private const ORDER_TTL_HOURS = 24;

    private const DRIVE_ALERT_TTL_HOURS = 1;

    /** Estorno automático que o gateway recusou: alguém precisa estornar na mão. */
    public function refundFailed(Order $order, Payment $payment, string $reason): void
    {
        $this->safely(function () use ($order, $payment, $reason): void {
            $this->sendOncePerOrder('refund-failed', $order, new OpsAlertMail(
                alertSubject: "Estorno automático falhou: pedido {$order->reference}",
                heading: 'Estorno automático falhou',
                intro: 'O Mercado Pago recusou o estorno automático de um pagamento que não pode ser entregue. O dinheiro continua com a plataforma até alguém devolver.',
                lines: $this->orderLines($order, $payment, $reason),
                action: 'Estorne manualmente no Mercado Pago, pelo id do pagamento acima.',
            ));
        });
    }

    /** Pagamento em duplicidade estornado com sucesso: só informativo. */
    public function duplicatePaymentRefunded(Order $order, Payment $payment, string $reason): void
    {
        $this->safely(function () use ($order, $payment, $reason): void {
            $this->sendOncePerOrder('duplicate-refunded', $order, new OpsAlertMail(
                alertSubject: "Pagamento em duplicidade estornado: pedido {$order->reference}",
                heading: 'Pagamento em duplicidade estornado',
                intro: 'Um segundo pagamento aprovado chegou para um pedido que já estava pago. Ele foi estornado automaticamente e o pedido continua válido.',
                lines: $this->orderLines($order, $payment, $reason),
                action: 'Nenhuma ação necessária. O comprador foi avisado por e-mail.',
            ));
        });
    }

    /**
     * Registra uma falha de download no Google Drive e alerta quando elas se
     * acumulam (limite dentro da janela), no máximo 1 alerta por hora.
     */
    public function driveFailure(int $photoId, string $error): void
    {
        $this->safely(function () use ($photoId, $error): void {
            $window = max(1, (int) config('kena.alerts.drive_window_minutes', 15));
            $limit = max(1, (int) config('kena.alerts.drive_failures', 5));
            $ttl = now()->addMinutes($window);

            Cache::add('kena:ops-alert:drive:count', 0, $ttl);
            $count = (int) Cache::increment('kena:ops-alert:drive:count');

            /** @var list<int> $photos */
            $photos = Cache::get('kena:ops-alert:drive:photos', []);
            if (! in_array($photoId, $photos, true) && count($photos) < 5) {
                $photos[] = $photoId;
            }
            Cache::put('kena:ops-alert:drive:photos', $photos, $ttl);
            Cache::put('kena:ops-alert:drive:last-error', mb_substr($error, 0, 300), $ttl);

            if ($count < $limit || ! Cache::add('kena:ops-alert:drive:sent', 1, now()->addHours(self::DRIVE_ALERT_TTL_HOURS))) {
                return;
            }

            $mail = new OpsAlertMail(
                alertSubject: 'Google Drive falhando: downloads de fotos',
                heading: 'Google Drive falhando',
                intro: "Houve {$count} falhas ao baixar originais do Drive em até {$window} minutos. Compradores de fotos podem estar sem conseguir baixar.",
                lines: [
                    'Falhas na janela' => (string) $count,
                    'Exemplos de fotos (id)' => implode(', ', $photos),
                    'Último erro' => (string) Cache::get('kena:ops-alert:drive:last-error', $error),
                ],
                action: 'Confira as credenciais da conta de serviço, a cota e o acesso à pasta no Google Drive.',
            );

            if (! $this->deliver($mail)) {
                Cache::forget('kena:ops-alert:drive:sent');
            }
        });
    }

    /** @return array<string, string> */
    private function orderLines(Order $order, Payment $payment, string $reason): array
    {
        return [
            'Pedido' => $order->reference,
            'Tipo' => $order->isPhotos() ? 'Fotos' : 'Ingresso',
            'Valor' => 'R$ '.number_format(Money::toReais($payment->amount_cents), 2, ',', '.'),
            'Id do pagamento no Mercado Pago' => (string) ($payment->gateway_payment_id ?? 'sem id'),
            'Motivo' => rtrim($reason, '.'),
        ];
    }

    private function sendOncePerOrder(string $type, Order $order, OpsAlertMail $mail): void
    {
        $key = "kena:ops-alert:{$type}:order:{$order->id}";
        if (! Cache::add($key, 1, now()->addHours(self::ORDER_TTL_HOURS))) {
            return;
        }

        if (! $this->deliver($mail)) {
            Cache::forget($key);
        }
    }

    /** Enfileira para os destinatários. False se não há ninguém configurado. */
    private function deliver(OpsAlertMail $mail): bool
    {
        $to = $this->recipients();
        if ($to === []) {
            Log::warning('Alerta operacional sem destinatário configurado.', ['alerta' => $mail->heading]);

            return false;
        }

        Mail::to($to)->queue($mail);

        return true;
    }

    /** @return list<string> */
    private function recipients(): array
    {
        $configured = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) config('kena.alerts.email')),
        )));
        if ($configured !== []) {
            return $configured;
        }

        /** @var list<string> */
        return PlatformAdmin::query()->pluck('email')->filter()->values()->all();
    }

    private function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable $e) {
            Log::error('Falha ao enviar alerta operacional.', ['erro' => $e->getMessage()]);
        }
    }
}
