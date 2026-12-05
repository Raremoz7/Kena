<?php

namespace Tests\Feature\Kena;

use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use App\Models\WebhookEvent;
use App\Services\OrderService;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentResult;
use App\Services\SeatReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Kena\Concerns\MakesKenaData;
use Tests\Feature\Kena\Support\FakeGateway;
use Tests\TestCase;

/** Notificações no formato antigo (IPN / Feed v2.0), sem x-signature. */
class MercadoPagoIpnTest extends TestCase
{
    use MakesKenaData;
    use RefreshDatabase;

    private const PAYMENT_ID = '189639867731';

    private FakeGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        config(['kena.mercadopago.webhook_secret' => 'topsecret']);
        $this->gateway = new FakeGateway;
        $this->app->instance(PaymentGateway::class, $this->gateway);
    }

    private function pendingOrder(): Order
    {
        $session = $this->makeSession(1, 4500);
        $user = User::factory()->create();
        $reservation = app(SeatReservationService::class)
            ->hold($session, $user, $this->availableSeatIds($session, 1));
        $order = app(OrderService::class)->createFromReservation($reservation);

        Payment::create([
            'order_id' => $order->id,
            'gateway' => 'mercadopago',
            'method' => Payment::METHOD_PIX,
            'status' => Payment::STATUS_PENDING,
            'amount_cents' => $order->total_cents,
            'gateway_payment_id' => self::PAYMENT_ID,
        ]);

        return $order;
    }

    private function ipn(string $id = self::PAYMENT_ID, string $topic = 'payment')
    {
        return $this->post("/webhooks/mercadopago?id={$id}&topic={$topic}");
    }

    public function test_unsigned_ipn_syncs_existing_payment(): void
    {
        $order = $this->pendingOrder();

        $this->ipn()->assertNoContent();

        $this->assertSame(Order::STATUS_PAID, $order->refresh()->status);
        $this->assertSame(0, WebhookEvent::count());
    }

    public function test_second_ipn_for_same_payment_is_processed(): void
    {
        $order = $this->pendingOrder();

        $this->ipn()->assertNoContent();
        $this->assertSame(Order::STATUS_PAID, $order->refresh()->status);

        $this->gateway->fetchStatus = PaymentResult::STATUS_REFUNDED;
        $this->gateway->fetchMpStatus = 'refunded';
        $this->ipn()->assertNoContent();

        $this->assertSame(Payment::STATUS_REFUNDED, Payment::first()->status);
        $this->assertNotSame(Order::STATUS_PAID, $order->refresh()->status);
    }

    public function test_ipn_for_unknown_payment_changes_nothing(): void
    {
        $order = $this->pendingOrder();

        $this->ipn('999')->assertNoContent();

        $this->assertSame(Payment::STATUS_PENDING, Payment::first()->status);
        $this->assertNotSame(Order::STATUS_PAID, $order->refresh()->status);
    }

    public function test_ipn_merchant_order_is_ignored(): void
    {
        $order = $this->pendingOrder();

        $this->ipn(self::PAYMENT_ID, 'merchant_order')->assertNoContent();

        $this->assertSame(Payment::STATUS_PENDING, Payment::first()->status);
        $this->assertNotSame(Order::STATUS_PAID, $order->refresh()->status);
    }

    public function test_new_format_without_signature_still_rejected(): void
    {
        $this->postJson('/webhooks/mercadopago?data.id='.self::PAYMENT_ID.'&type=payment',
            ['type' => 'payment', 'data' => ['id' => self::PAYMENT_ID]],
        )->assertStatus(401);
    }

    public function test_invalid_signature_still_rejected(): void
    {
        $this->postJson('/webhooks/mercadopago?id='.self::PAYMENT_ID.'&topic=payment',
            [],
            ['x-signature' => 'ts=123,v1=deadbeef', 'x-request-id' => 'req-1'],
        )->assertStatus(401);
    }
}
