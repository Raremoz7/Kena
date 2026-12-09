<?php

namespace App\Services;

use App\Exceptions\PaymentException;
use App\Mail\DuplicatePaymentRefundedMail;
use App\Mail\OrderCancelledMail;
use App\Mail\RefundConfirmedMail;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Reservation;
use App\Models\SessionSeat;
use App\Models\User;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentResult;
use App\Services\Payments\RoutingPaymentGateway;
use App\Services\Photos\PhotoOrderService;
use App\Services\Photos\PhotoPricing;
use App\Support\MercadoPagoSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/** Orquestra pagamento: cria pedido, cobra no gateway e reconcilia status. */
class PaymentService
{
    /** Prazo para pagar o cartão na fatura hospedada do Asaas antes de liberar os lugares. */
    public const HOSTED_CARD_MINUTES = 30;

    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly OrderService $orders,
        private readonly CouponService $coupons,
        private readonly TicketIssuanceService $issuance,
        private readonly SeatReservationService $reservations,
        private readonly RefundService $refunds,
        private readonly PhotoOrderService $photoOrders,
        private readonly PhotoPricing $photoPricing,
        private readonly OpsAlerts $alerts,
    ) {}

    /**
     * Cria o pedido a partir da reserva e dispara o pagamento.
     *
     * @param  array{method?: string, token?: string, installments?: int, payment_method_id?: string, coupon_code?: string, document?: string}  $input
     */
    public function pay(Reservation $reservation, array $input): Order
    {
        // Sessão cancelada com checkout aberto não pode mais receber pagamento.
        $reservation->loadMissing('session');
        if ($reservation->session->status === 'cancelled') {
            throw new PaymentException('Esta sessão foi cancelada e não aceita mais pagamentos.');
        }
        $this->ensureOrganizationCanSell($reservation->session->event->organization ?? null);

        $coupon = $this->coupons->resolveForReservation($input['coupon_code'] ?? null, $reservation);
        $order = $this->orders->createFromReservation($reservation, $coupon);

        if ($order->status === Order::STATUS_PAID) {
            return $order;
        }

        // "Confirmar ingressos" sem pagamento só vale se o total zerou mesmo.
        if (($input['method'] ?? null) === Payment::METHOD_FREE && $order->total_cents > 0) {
            throw new PaymentException('O valor do pedido não está zerado. Escolha uma forma de pagamento.');
        }

        // Pedido gratuito (cupom 100%): não há o que cobrar — emite direto.
        if ($order->total_cents === 0) {
            Payment::create([
                'order_id' => $order->id,
                'gateway' => 'kena',
                'method' => Payment::METHOD_FREE,
                'status' => Payment::STATUS_APPROVED,
                'amount_cents' => 0,
            ]);
            $this->issuance->issueForOrder($order);

            return $order->fresh() ?? $order;
        }

        // Um comprador não pode acumular dois meios de pagamento vivos:
        // inclui pagamentos de pedidos substituídos (ex.: cupom mudou).
        $pendingPayments = Payment::query()
            ->whereIn('order_id', Order::where('reservation_id', $reservation->id)->select('id'))
            ->where('status', Payment::STATUS_PENDING)
            ->whereNotNull('gateway_payment_id')
            ->get();

        return $this->charge($order, $input, $pendingPayments, $reservation);
    }

    /**
     * Paga um pedido de fotos já criado (preço calculado no servidor ao criar).
     * Mesmo caminho do ingresso: Pix ou cartão no Mercado Pago, webhook,
     * conciliação e estorno. Pedido recusado ou com Pix vencido pode tentar de
     * novo: volta a pendente com o preço recalculado das faixas atuais.
     *
     * @param  array{method?: string, token?: string, installments?: int, payment_method_id?: string, document?: string}  $input
     */
    public function payPhotoOrder(Order $order, array $input): Order
    {
        if (! $order->isPhotos()) {
            throw new PaymentException('Pedido inválido.');
        }
        $this->ensureOrganizationCanSell($order->organization);

        $order = DB::transaction(function () use ($order): Order {
            $fresh = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            $count = 0;
            $reopen = in_array($fresh->status, [Order::STATUS_FAILED, Order::STATUS_CANCELLED], true);
            if ($reopen || $fresh->status === Order::STATUS_PENDING) {
                // Vale para pedido pendente e para o que vai ser reaberto: a
                // galeria pode ter sido despublicada ou a foto retirada da venda
                // depois que o pedido foi montado.
                $count = $this->ensurePhotosStillForSale($fresh);
            }
            if ($reopen) {
                $fresh->loadMissing('user');
                $itemIds = $fresh->photoItems->pluck('photo_id')->filter()->map(fn ($id): int => (int) $id)->all();
                if ($this->photoOrders->ownedPhotoIds($fresh->user, $itemIds) !== []) {
                    throw new PaymentException('Você já comprou fotos deste pedido em outra compra. Monte o carrinho de novo pela galeria.');
                }
                // Dois pedidos pendentes com as mesmas fotos deixariam o comprador
                // pagar duas vezes: reabrir só vale se nenhum outro pendente repete foto.
                $conflict = Order::photoOrders()
                    ->where('user_id', $fresh->user_id)
                    ->where('photo_gallery_id', $fresh->photo_gallery_id)
                    ->where('status', Order::STATUS_PENDING)
                    ->whereKeyNot($fresh->id)
                    ->whereHas('photoItems', fn ($q) => $q->whereIn('photo_id', $itemIds))
                    ->exists();
                if ($conflict) {
                    throw new PaymentException('Você já tem um pedido pendente com algumas dessas fotos. Use o pedido mais recente ou monte o carrinho de novo pela galeria.');
                }
                $quote = $this->photoPricing->quote($fresh->photoGallery, $count);
                $fresh->update([
                    'status' => Order::STATUS_PENDING,
                    'subtotal_cents' => $quote['subtotal_cents'],
                    'discount_cents' => $quote['discount_cents'],
                    'fee_cents' => $quote['fee_cents'],
                    'total_cents' => $quote['total_cents'],
                ]);
                $fresh->photoItems()->update(['unit_price_cents' => $quote['unit_price_cents']]);
            }

            return $fresh;
        });

        if ($order->status === Order::STATUS_PAID) {
            return $order;
        }
        if ($order->status !== Order::STATUS_PENDING) {
            throw new PaymentException('Este pedido não pode mais ser pago.');
        }
        if (($input['method'] ?? null) === Payment::METHOD_FREE || $order->total_cents <= 0) {
            throw new PaymentException('Escolha uma forma de pagamento.');
        }

        $pendingPayments = Payment::query()
            ->where('order_id', $order->id)
            ->where('status', Payment::STATUS_PENDING)
            ->whereNotNull('gateway_payment_id')
            ->get();

        return $this->charge($order, $input, $pendingPayments, null);
    }

    /**
     * Confere que a galeria está publicada e que TODAS as fotos do pedido
     * ainda estão à venda. Devolve a quantidade de fotos do pedido.
     */
    private function ensurePhotosStillForSale(Order $order): int
    {
        $order->loadMissing(['photoGallery', 'photoItems']);
        $gallery = $order->photoGallery;
        $items = $order->photoItems;
        $photoIds = $items->pluck('photo_id')->filter()->map(fn ($id): int => (int) $id)->all();

        $notForSale = $gallery === null
            || $gallery->status !== 'published'
            || $items->isEmpty()
            || count($photoIds) !== $items->count()
            || $gallery->photosForSale()->whereIn('id', $photoIds)->count() !== count($photoIds);

        if ($notForSale) {
            throw new PaymentException('Algumas fotos deste pedido não estão mais à venda. Monte o carrinho de novo pela galeria.');
        }

        return count($photoIds);
    }

    /** Organizador suspenso ou sem conta do Mercado Pago (com OAuth) não recebe pagamentos. */
    private function ensureOrganizationCanSell(?Organization $organization): void
    {
        if ($organization !== null && ! $organization->canSell()) {
            throw new PaymentException($organization->isSuspended()
                ? 'As vendas deste organizador estão suspensas.'
                : 'Este organizador ainda não está recebendo pagamentos.');
        }
    }

    /**
     * Cobra o pedido no gateway (Pix ou cartão), derrubando antes qualquer
     * outro pagamento vivo do comprador para o mesmo pedido/reserva.
     *
     * @param  Collection<int, Payment>  $pendingPayments
     * @param  array<string, mixed>  $input
     */
    private function charge(Order $order, array $input, Collection $pendingPayments, ?Reservation $reservation): Order
    {
        $order->loadMissing('user');
        $email = (string) $order->user->email;
        $method = ($input['method'] ?? 'card') === Payment::METHOD_PIX
            ? Payment::METHOD_PIX
            : Payment::METHOD_CARD;

        // Pix: o CPF digitado é de quem paga (pode ser outra pessoa) — vai só
        // para o Mercado Pago, sem trocar o CPF da conta.
        $informedPixDoc = $method === Payment::METHOD_PIX
            ? preg_replace('/\D/', '', (string) ($input['document'] ?? ''))
            : '';
        $doc = $informedPixDoc !== '' && strlen($informedPixDoc) === 11
            ? $informedPixDoc
            : $this->resolvePayerDocument($order, $input['document'] ?? null);

        $reusablePix = $method === Payment::METHOD_PIX
            ? $pendingPayments->first(fn (Payment $p): bool => $p->method === Payment::METHOD_PIX && $p->order_id === $order->id)
            : null;

        foreach ($pendingPayments as $pending) {
            if ($reusablePix !== null && $pending->id === $reusablePix->id) {
                continue;
            }

            // Mata o pagamento antigo no gateway — senão o QR/cobrança antiga
            // continua pagável e o cliente pode pagar em dobro.
            // Se o gateway não confirmou o cancelamento, o pagamento antigo segue
            // vivo: não marca como cancelado e não abre um segundo meio de pagamento.
            if (! $this->gateway->cancelPayment((string) $pending->gateway_payment_id)) {
                Log::error('Falha ao cancelar pagamento anterior no gateway; nova cobrança abortada.', [
                    'order_id' => $order->id,
                    'payment_id' => $pending->id,
                    'gateway_payment_id' => $pending->gateway_payment_id,
                ]);

                throw new PaymentException('Não conseguimos cancelar o pagamento anterior. Tente de novo em instantes.');
            }
            $pending->update(['status' => Payment::STATUS_CANCELLED]);
        }

        // Pix repetido pro mesmo pedido: reusa o QR pendente.
        if ($reusablePix !== null) {
            return $order->fresh() ?? $order;
        }

        if ($method === Payment::METHOD_PIX) {
            $result = $this->gateway->createPix($order, $email, $doc);
        } else {
            $result = $this->gateway->chargeCard(
                $order,
                (string) ($input['token'] ?? ''),
                (int) ($input['installments'] ?? 1),
                $input['payment_method_id'] ?? null,
                $email,
                $doc,
            );
        }

        $payment = Payment::create([
            'order_id' => $order->id,
            'gateway' => RoutingPaymentGateway::providerForOrder($order),
            // Conta conectada por OAuth que recebeu a venda (null com OAuth desligado).
            'mercadopago_account_id' => MercadoPagoSettings::currentAccountId($order->organization_id),
            'method' => $method,
            // Aprovado nasce pendente: quem o aprova é o sync(), que distingue a
            // primeira aprovação (transição) de reentregas do mesmo pagamento.
            'status' => $result->isApproved() ? Payment::STATUS_PENDING : $result->status,
            'amount_cents' => $order->total_cents,
            'gateway_payment_id' => $result->gatewayPaymentId,
            'pix_qr_base64' => $result->pixQrBase64,
            'pix_copy_paste' => $result->pixCopyPaste,
            'pix_expires_at' => $result->pixExpiresAt,
            'payload' => $result->raw,
        ]);

        // Pix pendente: estende o hold dos assentos até a expiração do Pix,
        // para o lugar não vencer (hold padrão = 10min) antes do pagamento (Pix ~30min).
        if ($reservation !== null && $method === Payment::METHOD_PIX && $result->isPending() && $result->pixExpiresAt !== null) {
            $this->extendHold($reservation, $result->pixExpiresAt);
        }

        // Cartão na fatura do Asaas: o comprador sai do Kena para pagar, então a
        // reserva ganha o prazo da fatura (HOSTED_CARD_MINUTES) para não vencer no meio.
        if ($reservation !== null && $method === Payment::METHOD_CARD && $result->isPending() && $payment->gateway === 'asaas') {
            $this->extendHold($reservation, now()->addMinutes(self::HOSTED_CARD_MINUTES));
        }

        $this->sync($payment, $result);

        return $order->fresh() ?? $order;
    }

    /** Cancela um pedido pendente (Pix vencido) e devolve os assentos. */
    public function expirePending(Payment $payment): void
    {
        $expired = DB::transaction(function () use ($payment): bool {
            // Estado atual sob lock — o snapshot do chamador pode estar velho
            // (o webhook pode ter aprovado o pedido no meio do caminho).
            $order = Order::whereKey($payment->order_id)->lockForUpdate()->firstOrFail();
            if ($order->status !== Order::STATUS_PENDING) {
                return false;
            }

            Payment::whereKey($payment->id)
                ->where('status', Payment::STATUS_PENDING)
                ->update(['status' => Payment::STATUS_CANCELLED]);
            $order->update(['status' => Order::STATUS_CANCELLED]);
            $this->coupons->release($order);
            $order->loadMissing('reservation');
            if ($order->reservation !== null) {
                $this->reservations->release($order->reservation);
            }

            return true;
        });

        // Avisa o comprador — sem isso um Pix abandonado morre em silêncio.
        if ($expired) {
            $order = $payment->order()->with('user')->first();
            if ($order !== null && filled($order->user->email)) {
                Mail::to($order->user->email)->queue(new OrderCancelledMail(
                    $order,
                    $order->isPhotos()
                        ? 'O prazo de pagamento terminou. As fotos continuam na galeria: se ainda quiser, é só finalizar a compra de novo.'
                        : 'O prazo de pagamento terminou e os assentos foram liberados. Se ainda quiser ir, faça uma nova compra.',
                ));
            }
        }
    }

    /**
     * CPF do pagador: usa o que já está no cadastro; se faltar e o comprador
     * informou um no checkout, persiste (o Mercado Pago exige CPF no cartão).
     */
    private function resolvePayerDocument(Order $order, ?string $informed): ?string
    {
        $existing = $order->user->cpf;
        if ($existing !== null && $existing !== '') {
            return $existing;
        }

        $digits = $informed !== null ? preg_replace('/\D/', '', $informed) : null;
        if ($digits === null || strlen($digits) !== 11) {
            return null;
        }

        // Não sobrescreve o CPF de outra conta (coluna única) — só grava se livre.
        $takenByOther = User::query()
            ->where('cpf', $digits)
            ->whereKeyNot($order->user->getKey())
            ->exists();
        if (! $takenByOther) {
            $order->user->forceFill(['cpf' => $digits])->save();
        }

        return $digits;
    }

    private function extendHold(Reservation $reservation, CarbonInterface $until): void
    {
        $buffered = $until->copy()->setTimezone((string) config('app.timezone'))->addMinutes(5);

        // Estender nunca encurta: uma data de vencimento estranha não pode
        // derrubar a reserva antes do prazo que ela já tinha.
        if ($buffered->lessThanOrEqualTo($reservation->expires_at)) {
            return;
        }

        $reservation->update(['expires_at' => $buffered]);
        SessionSeat::query()
            ->where('held_by_reservation_id', $reservation->id)
            ->where('status', SessionSeat::STATUS_HELD)
            ->update(['hold_expires_at' => $buffered]);
    }

    /** Reconcilia um pagamento existente com o resultado do gateway (webhook/polling). */
    public function sync(Payment $payment, PaymentResult $result): void
    {
        $previousStatus = $payment->status;

        // Pagamento que o Kena já estornou não volta a "aprovado" por um webhook
        // ou conciliação com dado velho (e não pode ser estornado de novo).
        if ($previousStatus === Payment::STATUS_REFUNDED && $result->isApproved()) {
            return;
        }

        $payment->update([
            'status' => $result->status,
            'gateway_payment_id' => $result->gatewayPaymentId !== '' ? $result->gatewayPaymentId : $payment->gateway_payment_id,
            'pix_qr_base64' => $result->pixQrBase64 ?? $payment->pix_qr_base64,
            'pix_copy_paste' => $result->pixCopyPaste ?? $payment->pix_copy_paste,
            'payload' => $result->raw !== [] ? $result->raw : $payment->payload,
        ]);

        $order = $payment->order;

        if ($result->isApproved()) {
            // Ingresso: emite os ingressos. Foto: libera o download.
            $outcome = $order->isPhotos()
                ? $this->photoOrders->fulfill($order)
                : $this->issuance->issueForOrder($order);

            // Aprovação chegou tarde (pedido cancelado ou assento revendido):
            // não há o que entregar — estorna o pagamento automaticamente.
            if ($outcome->requiresRefund()) {
                $this->refundLateApproval($payment, $order, 'Pagamento aprovado após a expiração da reserva, estorno automático.');

                return;
            }

            // Segunda aprovação num pedido que outro pagamento já quitou: é
            // duplicidade. Só a transição para aprovado conta (reentrega de
            // webhook/conciliação do mesmo pagamento, ou de um já estornado,
            // não estorna de novo). O pedido pago segue intacto.
            if ($outcome === IssueOutcome::AlreadyIssued
                && $previousStatus !== Payment::STATUS_APPROVED
                && Payment::where('order_id', $order->id)
                    ->whereKeyNot($payment->id)
                    ->where('status', Payment::STATUS_APPROVED)
                    ->exists()) {
                $this->refundLateApproval($payment, $order, 'Pagamento em duplicidade, estorno automático.', duplicate: true);
            }

            return;
        }

        // Estorno ou chargeback feito fora do Kena (painel do MP, banco do
        // comprador): o dinheiro voltou, então o ingresso não pode continuar
        // valendo. Só conta se este era o pagamento que quitou o pedido.
        $otherApproved = Payment::where('order_id', $order->id)
            ->whereKeyNot($payment->id)
            ->where('status', Payment::STATUS_APPROVED)
            ->exists();
        if ($result->status === PaymentResult::STATUS_REFUNDED && $order->status === Order::STATUS_PAID && ! $otherApproved) {
            $chargeback = in_array($result->raw['status'] ?? null, ['charged_back', 'CHARGEBACK_REQUESTED', 'CHARGEBACK_DISPUTE', 'AWAITING_CHARGEBACK_REVERSAL'], true);
            if ($chargeback) {
                Log::warning('Chargeback recebido: ingressos do pedido cancelados.', [
                    'order_id' => $order->id,
                    'gateway_payment_id' => $payment->gateway_payment_id,
                ]);
            }

            $this->refunds->recordExternalRefund($order, $chargeback
                ? 'Contestação da compra junto ao banco (chargeback).'
                : 'Estorno feito pelo Mercado Pago.');

            return;
        }

        // Só um pedido ainda aberto pode falhar, e só se nenhum outro pagamento
        // dele estiver vivo: o webhook do Pix que o próprio Kena cancelou (troca
        // por cartão em análise) não pode derrubar o pedido do cartão.
        $otherLive = Payment::where('order_id', $order->id)
            ->whereKeyNot($payment->id)
            ->whereIn('status', [Payment::STATUS_PENDING, Payment::STATUS_APPROVED])
            ->exists();
        if (! $result->isPending() && $order->status === Order::STATUS_PENDING && ! $otherLive) {
            $order->update(['status' => Order::STATUS_FAILED]);
            // Pedido morreu sem virar venda: devolve o uso do cupom pro retry.
            $this->coupons->release($order);
        }
    }

    /**
     * Estorna um pagamento aprovado que não pode mais ser entregue. Em
     * duplicidade ($duplicate) o pedido já está pago por outro pagamento:
     * não mexe no status do pedido, no cupom nem no acesso do comprador.
     */
    private function refundLateApproval(Payment $payment, Order $order, string $reason, bool $duplicate = false): void
    {
        $result = $payment->gateway_payment_id !== null
            ? $this->gateway->refund($payment->gateway_payment_id)
            : null;
        $gatewayOk = $result->ok ?? false;

        Refund::create([
            'order_id' => $order->id,
            'amount_cents' => $payment->amount_cents,
            'reason' => $reason,
            'status' => $gatewayOk ? Refund::STATUS_DONE : Refund::STATUS_FAILED,
            'gateway_refund_id' => $result?->gatewayRefundId,
        ]);

        if (! $gatewayOk) {
            Log::error('Estorno automático de aprovação atrasada falhou no gateway.', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
                'gateway_payment_id' => $payment->gateway_payment_id,
            ]);
            $this->alerts->refundFailed($order, $payment, $reason);

            return;
        }

        $payment->update(['status' => Payment::STATUS_REFUNDED]);
        if ($duplicate) {
            Log::warning('Pagamento em duplicidade estornado automaticamente.', [
                'order_id' => $order->id,
                'payment_id' => $payment->id,
            ]);
            $this->alerts->duplicatePaymentRefunded($order, $payment, $reason);
            $this->notifyBuyerOfDuplicate($order, $payment);

            return;
        }

        if ($order->refresh()->status === Order::STATUS_PENDING) {
            $order->update(['status' => Order::STATUS_CANCELLED]);
        }
        $this->coupons->release($order);

        $order->loadMissing('user');
        if (filled($order->user->email)) {
            Mail::to($order->user->email)->queue(new RefundConfirmedMail($order));
        }
    }

    /** Avisa o comprador da devolução em duplicidade; falha de e-mail nunca derruba o pagamento. */
    private function notifyBuyerOfDuplicate(Order $order, Payment $payment): void
    {
        try {
            $order->loadMissing('user');
            if (filled($order->user->email)) {
                Mail::to($order->user->email)->queue(new DuplicatePaymentRefundedMail($order, $payment->amount_cents));
            }
        } catch (\Throwable $e) {
            Log::error('Falha ao avisar o comprador do pagamento em duplicidade.', ['order_id' => $order->id, 'erro' => $e->getMessage()]);
        }
    }
}
