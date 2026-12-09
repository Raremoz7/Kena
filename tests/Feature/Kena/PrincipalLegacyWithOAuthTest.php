<?php

namespace Tests\Feature\Kena;

use App\Models\EventSession;
use App\Models\MercadoPagoAccount;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\User;
use App\Services\OrderService;
use App\Services\Payments\MercadoPagoGateway;
use App\Services\SeatReservationService;
use App\Support\CurrentOrganization;
use App\Support\MercadoPagoSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Kena\Concerns\MakesKenaData;
use Tests\TestCase;

/**
 * Com o OAuth ligado, cada organizador vende pela própria conta conectada,
 * mas a organização principal continua vendendo pela credencial do servidor
 * (.env/painel) enquanto não conectar uma conta: as vendas dela não param.
 */
class PrincipalLegacyWithOAuthTest extends TestCase
{
    use MakesKenaData;
    use RefreshDatabase;

    private Organization $b;

    private Organization $c;

    private EventSession $sessionA;

    private EventSession $sessionB;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'kena.service_fee_percent' => 6,
            'kena.mercadopago.access_token' => 'APP_USR-PRINCIPAL-ENV',
            'kena.mercadopago.public_key' => 'APP_USR-PRINCIPAL-PK',
            'kena.mercadopago.oauth.enabled' => true,
            'kena.mercadopago.oauth.client_id' => 'APP-1',
            'kena.mercadopago.oauth.client_secret' => 'SECRET',
        ]);

        $this->sessionA = $this->makeSession(2, 10000);
        $this->b = Organization::create(['name' => 'Teatro B', 'slug' => 'teatro-b']);
        $this->c = Organization::create(['name' => 'Teatro C', 'slug' => 'teatro-c']);
        $this->sessionB = CurrentOrganization::run($this->b->id, fn (): EventSession => $this->makeSession(2, 10000));
        MercadoPagoAccount::create([
            'organization_id' => $this->b->id, 'mp_user_id' => '200', 'access_token' => 'APP_USR-B',
            'public_key' => 'APP_USR-B-PK', 'connected_at' => now(), 'expires_at' => now()->addDays(100),
        ]);
    }

    private function order(EventSession $session): Order
    {
        $reservation = app(SeatReservationService::class)
            ->hold($session, User::factory()->create(), $this->availableSeatIds($session, 1));

        return app(OrderService::class)->createFromReservation($reservation);
    }

    public function test_principal_keeps_the_server_credential_and_others_use_their_own(): void
    {
        $this->assertTrue(MercadoPagoSettings::usesLegacyCredentials(Organization::DEFAULT_ID));
        $this->assertSame('APP_USR-PRINCIPAL-ENV', MercadoPagoSettings::accessToken(Organization::DEFAULT_ID));
        $this->assertSame('APP_USR-PRINCIPAL-PK', MercadoPagoSettings::publicKey(Organization::DEFAULT_ID));
        $this->assertNull(MercadoPagoSettings::currentAccountId(Organization::DEFAULT_ID));

        $this->assertSame('APP_USR-B', MercadoPagoSettings::accessToken($this->b->id));
        $this->assertSame('APP_USR-B-PK', MercadoPagoSettings::publicKey($this->b->id));

        // C não conectou: não vende e nunca recebe a credencial da principal.
        $this->assertFalse(MercadoPagoSettings::usesLegacyCredentials($this->c->id));
        $this->assertNull(MercadoPagoSettings::accessToken($this->c->id));
        $this->assertNull(MercadoPagoSettings::publicKey($this->c->id));
        $this->assertFalse($this->c->canSell());
    }

    public function test_principal_and_connected_organizations_appear_and_sell(): void
    {
        $this->assertTrue(Organization::findOrFail(Organization::DEFAULT_ID)->canSell());
        $this->assertTrue($this->b->canSell());
        $this->assertEqualsCanonicalizing(
            [Organization::DEFAULT_ID, $this->b->id],
            Organization::query()->selling()->pluck('id')->all(),
        );
        $this->assertTrue($this->sessionA->fresh()?->isSellable());
        $this->assertTrue($this->sessionB->fresh()?->isSellable());
    }

    public function test_principal_charges_with_server_token_and_no_application_fee(): void
    {
        Http::fake(['*/v1/payments' => Http::response(['id' => 1, 'status' => 'pending'])]);

        app(MercadoPagoGateway::class)->createPix($this->order($this->sessionA), 'p@x.test', '52998224725');
        app(MercadoPagoGateway::class)->createPix($this->order($this->sessionB), 'p@x.test', '52998224725');

        Http::assertSent(fn (Request $r): bool => $r->hasHeader('Authorization', 'Bearer APP_USR-PRINCIPAL-ENV')
            && ! array_key_exists('application_fee', $r->data()));
        Http::assertSent(fn (Request $r): bool => $r->hasHeader('Authorization', 'Bearer APP_USR-B')
            && ($r->data()['application_fee'] ?? null) === 6.0);
    }

    public function test_old_principal_payments_keep_the_server_token(): void
    {
        $order = $this->order($this->sessionA);
        Payment::create([
            'order_id' => $order->id, 'gateway' => 'mercadopago', 'method' => Payment::METHOD_PIX,
            'status' => Payment::STATUS_APPROVED, 'amount_cents' => $order->total_cents, 'gateway_payment_id' => 'MP-OLD',
        ]);

        $this->assertSame('APP_USR-PRINCIPAL-ENV', MercadoPagoSettings::accessTokenForPayment('MP-OLD'));
    }

    public function test_principal_switches_to_its_connected_account_and_back(): void
    {
        $account = MercadoPagoAccount::create([
            'organization_id' => Organization::DEFAULT_ID, 'mp_user_id' => '100', 'access_token' => 'APP_USR-A',
            'connected_at' => now(), 'expires_at' => now()->addDays(100),
        ]);

        $this->assertFalse(MercadoPagoSettings::usesLegacyCredentials(Organization::DEFAULT_ID));
        $this->assertSame('APP_USR-A', MercadoPagoSettings::accessToken(Organization::DEFAULT_ID));
        $this->assertSame($account->id, MercadoPagoSettings::currentAccountId(Organization::DEFAULT_ID));

        $account->update(['disconnected_at' => now()]);
        $this->assertSame('APP_USR-PRINCIPAL-ENV', MercadoPagoSettings::accessToken(Organization::DEFAULT_ID));
    }

    public function test_without_server_credential_principal_needs_a_connected_account(): void
    {
        config(['kena.mercadopago.access_token' => null]);

        $this->assertFalse(MercadoPagoSettings::usesLegacyCredentials(Organization::DEFAULT_ID));
        $this->assertFalse(Organization::findOrFail(Organization::DEFAULT_ID)->canSell());
        $this->assertSame([$this->b->id], Organization::query()->selling()->pluck('id')->all());
    }
}
