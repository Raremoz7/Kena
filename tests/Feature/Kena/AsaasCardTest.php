<?php

namespace Tests\Feature\Kena;

use App\Models\AsaasAccount;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\User;
use App\Services\SeatReservationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Kena\Concerns\MakesKenaData;
use Tests\TestCase;

/** Cartão pelo Asaas: o comprador paga na fatura hospedada, sem dado de cartão no Kena. */
class AsaasCardTest extends TestCase
{
    use MakesKenaData;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'kena.asaas.enabled' => true,
            'kena.asaas.environment' => 'sandbox',
            'kena.asaas.api_key' => 'PARENT-KEY',
            'kena.asaas.base_url' => 'https://api-sandbox.asaas.com',
            'kena.asaas.platform_wallet_id' => 'wallet-platform',
        ]);

        Organization::whereKey(Organization::DEFAULT_ID)->update(['payment_provider' => Organization::PROVIDER_ASAAS]);
        AsaasAccount::withoutGlobalScopes()->create([
            'organization_id' => Organization::DEFAULT_ID,
            'asaas_account_id' => 'acc-1',
            'wallet_id' => 'wallet-acc-1',
            'api_key' => 'SUB-KEY-1',
            'webhook_token' => 'tok-1-'.str_repeat('z', 40),
            'environment' => 'sandbox',
            'cpf_cnpj' => '11222333000181',
            'status' => AsaasAccount::STATUS_ACTIVE,
        ]);
    }

    private function fakeCard(): void
    {
        Http::fake(function (Request $request) {
            $url = $request->url();
            if (str_contains($url, '/v3/customers')) {
                return Http::response($request->method() === 'GET' ? ['data' => []] : ['id' => 'cus_1']);
            }
            if ($request->method() === 'DELETE') {
                return Http::response(['deleted' => true, 'id' => 'pay_card']);
            }

            return Http::response([
                'id' => 'pay_card',
                'status' => 'PENDING',
                'billingType' => 'CREDIT_CARD',
                'invoiceUrl' => 'https://sandbox.asaas.com/i/pay_card',
            ]);
        });
    }

    public function test_card_opens_the_hosted_invoice_without_any_card_data_or_token(): void
    {
        $this->fakeCard();
        $session = $this->makeSession(1, 10000);
        $buyer = User::factory()->create(['cpf' => '52998224725']);
        $reservation = app(SeatReservationService::class)->hold($session, $buyer, $this->availableSeatIds($session, 1));

        $response = $this->actingAs($buyer)->postJson(route('checkout.pay', $reservation), ['method' => 'card']);

        $response->assertOk()
            ->assertJsonPath('status', Order::STATUS_PENDING)
            ->assertJsonPath('cardRedirect', 'https://sandbox.asaas.com/i/pay_card');

        $payment = Payment::firstOrFail();
        $this->assertSame('asaas', $payment->gateway);
        $this->assertSame('card', $payment->method);
        $this->assertSame(Payment::STATUS_PENDING, $payment->status);

        Http::assertSent(function (Request $request) use ($reservation): bool {
            if ($request->method() !== 'POST' || ! str_ends_with($request->url(), '/v3/payments')) {
                return false;
            }

            return $request->hasHeader('access_token', 'SUB-KEY-1')
                && $request['billingType'] === 'CREDIT_CARD'
                && ! isset($request['creditCard'], $request['creditCardToken'])
                && $request['callback']['successUrl'] === route('checkout', $reservation)
                && $request['callback']['autoRedirect'] === true
                && $request['split'][0]['walletId'] === 'wallet-platform';
        });
    }

    public function test_hosted_card_extends_the_reservation_hold(): void
    {
        $this->fakeCard();
        $session = $this->makeSession(1, 10000);
        $buyer = User::factory()->create(['cpf' => '52998224725']);
        $reservation = app(SeatReservationService::class)->hold($session, $buyer, $this->availableSeatIds($session, 1));

        $this->actingAs($buyer)->postJson(route('checkout.pay', $reservation), ['method' => 'card'])->assertOk();

        $this->assertTrue($reservation->refresh()->expires_at->greaterThan(now()->addMinutes(30)));
    }

    public function test_checkout_page_flags_hosted_card_for_asaas_organizations(): void
    {
        $session = $this->makeSession(1, 10000);
        $buyer = User::factory()->create(['cpf' => '52998224725']);
        $reservation = app(SeatReservationService::class)->hold($session, $buyer, $this->availableSeatIds($session, 1));

        $this->actingAs($buyer)->get(route('checkout', $reservation))
            ->assertInertia(fn ($page) => $page->where('hostedCard', true));
    }

    public function test_mercado_pago_organizations_still_require_the_card_token(): void
    {
        Organization::whereKey(Organization::DEFAULT_ID)->update(['payment_provider' => Organization::PROVIDER_MERCADOPAGO]);
        $session = $this->makeSession(1, 10000);
        $buyer = User::factory()->create(['cpf' => '52998224725']);
        $reservation = app(SeatReservationService::class)->hold($session, $buyer, $this->availableSeatIds($session, 1));

        $this->actingAs($buyer)->postJson(route('checkout.pay', $reservation), ['method' => 'card'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('token');
    }

    public function test_abandoned_hosted_card_is_deleted_and_the_seats_are_released(): void
    {
        $this->fakeCard();
        $session = $this->makeSession(1, 10000);
        $buyer = User::factory()->create(['cpf' => '52998224725']);
        $reservation = app(SeatReservationService::class)->hold($session, $buyer, $this->availableSeatIds($session, 1));
        $this->actingAs($buyer)->postJson(route('checkout.pay', $reservation), ['method' => 'card'])->assertOk();

        Payment::query()->update(['created_at' => now()->subMinutes(40)]);
        config(['kena.mercadopago.access_token' => 'APP_USR-teste']);

        $this->artisan('kena:reconcile-payments')->assertSuccessful();

        $this->assertSame(Payment::STATUS_CANCELLED, Payment::firstOrFail()->status);
        $this->assertSame(Order::STATUS_CANCELLED, Order::firstOrFail()->status);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/v3/payments/pay_card'));
    }

    public function test_card_still_opens_without_callback_when_the_subaccount_has_no_site(): void
    {
        $calls = 0;
        Http::fake(function (Request $request) use (&$calls) {
            if (str_contains($request->url(), '/v3/customers')) {
                return Http::response($request->method() === 'GET' ? ['data' => []] : ['id' => 'cus_1']);
            }
            $calls++;
            if (isset($request['callback'])) {
                return Http::response(['errors' => [['code' => 'invalid_object', 'description' => 'Não há nenhum domínio configurado em sua conta.']]], 400);
            }

            return Http::response(['id' => 'pay_card', 'status' => 'PENDING', 'invoiceUrl' => 'https://sandbox.asaas.com/i/pay_card']);
        });
        $session = $this->makeSession(1, 10000);
        $buyer = User::factory()->create(['cpf' => '52998224725']);
        $reservation = app(SeatReservationService::class)->hold($session, $buyer, $this->availableSeatIds($session, 1));

        $this->actingAs($buyer)->postJson(route('checkout.pay', $reservation), ['method' => 'card'])
            ->assertOk()
            ->assertJsonPath('cardRedirect', 'https://sandbox.asaas.com/i/pay_card');
        $this->assertSame(2, $calls);
    }

    public function test_site_is_only_registered_for_a_public_https_url(): void
    {
        config(['app.url' => 'https://kena.somo.tec.br/']);
        $this->assertSame('https://kena.somo.tec.br', \App\Services\Payments\AsaasSubaccountService::siteUrl());

        foreach (['http://localhost', 'https://kena.test', 'http://kena.somo.tec.br'] as $url) {
            config(['app.url' => $url]);
            $this->assertNull(\App\Services\Payments\AsaasSubaccountService::siteUrl(), $url);
        }
    }
}
