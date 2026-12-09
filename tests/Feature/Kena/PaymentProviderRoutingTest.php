<?php

namespace Tests\Feature\Kena;

use App\Exceptions\PaymentException;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Reservation;
use App\Models\User;
use App\Services\Payments\MercadoPagoGateway;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\RoutingPaymentGateway;
use App\Services\PaymentService;
use App\Services\SeatReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Kena\Concerns\MakesKenaData;
use Tests\Feature\Kena\Support\FakeGateway;
use Tests\TestCase;

/** O provedor de pagamento é escolhido por organização; hoje só o Mercado Pago existe. */
class PaymentProviderRoutingTest extends TestCase
{
    use MakesKenaData;
    use RefreshDatabase;

    private FakeGateway $mercadopago;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mercadopago = new FakeGateway;
        // O roteador resolve o Mercado Pago pelo container: aqui entra o fake.
        $this->app->instance(MercadoPagoGateway::class, $this->mercadopago);
    }

    private function makeReservation(): Reservation
    {
        $session = $this->makeSession(1, 4500);

        return app(SeatReservationService::class)
            ->hold($session, User::factory()->create(), $this->availableSeatIds($session, 1));
    }

    public function test_default_binding_is_the_routing_gateway(): void
    {
        $this->assertInstanceOf(RoutingPaymentGateway::class, app(PaymentGateway::class));
    }

    public function test_organization_defaults_to_mercadopago_and_payment_records_it(): void
    {
        $this->assertSame(
            Organization::PROVIDER_MERCADOPAGO,
            Organization::findOrFail(Organization::DEFAULT_ID)->payment_provider,
        );

        $order = app(PaymentService::class)->pay($this->makeReservation(), ['method' => 'pix']);

        $payment = Payment::where('order_id', $order->id)->firstOrFail();
        $this->assertSame('mercadopago', $payment->gateway);
        $this->assertSame(1, $this->mercadopago->pixCreated);
    }

    public function test_operations_on_existing_payment_follow_the_gateway_saved_on_it(): void
    {
        $order = app(PaymentService::class)->pay($this->makeReservation(), ['method' => 'pix']);
        $payment = Payment::where('order_id', $order->id)->firstOrFail();
        $router = app(PaymentGateway::class);

        $this->assertSame($payment->gateway_payment_id, $router->fetchPayment((string) $payment->gateway_payment_id)->gatewayPaymentId);
        $this->assertTrue($router->cancelPayment((string) $payment->gateway_payment_id));
        $this->assertContains($payment->gateway_payment_id, $this->mercadopago->cancellations);

        // Provedor que ainda não existe: falha clara, nunca cai no Mercado Pago por engano.
        $payment->update(['gateway' => Organization::PROVIDER_ASAAS]);
        $this->expectException(PaymentException::class);
        $router->fetchPayment((string) $payment->gateway_payment_id);
    }

    public function test_unsupported_provider_blocks_new_charges(): void
    {
        Organization::whereKey(Organization::DEFAULT_ID)->update(['payment_provider' => Organization::PROVIDER_ASAAS]);

        $this->expectException(PaymentException::class);
        app(PaymentService::class)->pay($this->makeReservation(), ['method' => 'pix']);
    }
}
