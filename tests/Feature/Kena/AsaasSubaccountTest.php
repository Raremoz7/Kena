<?php

namespace Tests\Feature\Kena;

use App\Models\AsaasAccount;
use App\Models\Organization;
use App\Models\PanelUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** Subconta do Asaas do organizador (desligada por padrão; a principal fica no Mercado Pago). */
class AsaasSubaccountTest extends TestCase
{
    use RefreshDatabase;

    private const CNPJ = '11222333000181';

    /** Status geral que o Asaas "devolve" na consulta (muda no meio de alguns testes). */
    private string $general = 'PENDING';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'kena.asaas.enabled' => true,
            'kena.asaas.environment' => 'sandbox',
            'kena.asaas.api_key' => 'PARENT-KEY',
            'kena.asaas.base_url' => 'https://api-sandbox.asaas.com',
            'kena.asaas.brand.logo' => public_path('apple-touch-icon.png'),
        ]);
    }

    private function organizer(): PanelUser
    {
        return PanelUser::factory()->forOrganization()->create();
    }

    /** @return array<string, mixed> */
    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Teatro Exemplo LTDA',
            'email' => 'contato@teatro.test',
            'cpf_cnpj' => self::CNPJ,
            'company_type' => 'LIMITED',
            'mobile_phone' => '(11) 99999-8888',
            'income_value' => '15000',
            'postal_code' => '01310-100',
            'address' => 'Av. Paulista',
            'address_number' => '1000',
            'province' => 'Bela Vista',
        ];
    }

    private function fakeAsaas(): void
    {
        Http::fake([
            '*/v3/accounts' => Http::response([
                'object' => 'account',
                'id' => 'acc-111',
                'walletId' => 'wallet-111',
                'apiKey' => '$aact_SUBKEY',
            ]),
            // Closure: o status muda no meio do teste (o Http::fake não troca respostas já registradas).
            '*/v3/myAccount/status/' => fn () => Http::response([
                'commercialInfo' => 'PENDING', 'bankAccountInfo' => 'PENDING',
                'documentation' => 'PENDING', 'general' => $this->general,
            ]),
            '*/v3/myAccount/paymentCheckoutConfig/' => Http::response(['status' => 'AWAITING_APPROVAL']),
        ]);
    }

    public function test_routes_do_not_exist_while_disabled(): void
    {
        config(['kena.asaas.enabled' => false]);

        $this->actingAs($this->organizer(), 'painel')->post(route('admin.settings.asaas.store'), $this->payload())->assertNotFound();
        $this->actingAs($this->organizer(), 'painel')->post(route('admin.settings.asaas.refresh'))->assertNotFound();
    }

    public function test_principal_organization_does_not_get_the_asaas_flow(): void
    {
        $this->actingAs(PanelUser::factory()->create(), 'painel')
            ->post(route('admin.settings.asaas.store'), $this->payload())
            ->assertNotFound();
    }

    public function test_creates_subaccount_and_stores_credentials_encrypted(): void
    {
        $this->fakeAsaas();
        $user = $this->organizer();

        $this->actingAs($user, 'painel')
            ->post(route('admin.settings.asaas.store'), $this->payload())
            ->assertRedirect(route('admin.settings'))
            ->assertSessionHas('asaas.type', 'success');

        $account = AsaasAccount::withoutGlobalScopes()->firstOrFail();
        $this->assertSame($user->organization_id, $account->organization_id);
        $this->assertSame('wallet-111', $account->wallet_id);
        $this->assertSame('$aact_SUBKEY', $account->api_key);
        $this->assertSame(AsaasAccount::STATUS_PENDING, $account->status);
        $this->assertSame('AWAITING_APPROVAL', $account->checkout_branding_status);

        // Em repouso a chave está encriptada, e nunca sai na serialização.
        $raw = (string) DB::table('asaas_accounts')->value('api_key');
        $this->assertStringNotContainsString('SUBKEY', $raw);
        $this->assertArrayNotHasKey('api_key', $account->toArray());
        $this->assertArrayNotHasKey('webhook_token', $account->toArray());

        // A subconta nasce com o webhook do Kena e o token que o Kena vai conferir.
        Http::assertSent(function (Request $request) use ($account): bool {
            if (! str_ends_with($request->url(), '/v3/accounts')) {
                return false;
            }
            $webhook = $request['webhooks'][0] ?? [];

            return $request->hasHeader('access_token', 'PARENT-KEY')
                && $request['cpfCnpj'] === self::CNPJ
                && $request['mobilePhone'] === '11999998888'
                && $webhook['authToken'] === $account->webhook_token
                && strlen($webhook['authToken']) >= 32
                && str_ends_with($webhook['url'], '/webhooks/asaas');
        });
    }

    public function test_settings_page_exposes_status_but_never_the_keys(): void
    {
        $this->fakeAsaas();
        $user = $this->organizer();
        $this->actingAs($user, 'painel')->post(route('admin.settings.asaas.store'), $this->payload());

        $response = $this->actingAs($user, 'painel')->get(route('admin.settings'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('asaas.enabled', true)
                ->where('asaas.account.status', 'pending'));
        $this->assertStringNotContainsString('SUBKEY', $response->getContent());
    }

    public function test_invalid_document_and_missing_fields_are_rejected(): void
    {
        Http::fake();

        $this->actingAs($this->organizer(), 'painel')
            ->post(route('admin.settings.asaas.store'), $this->payload(['cpf_cnpj' => '11222333000199', 'company_type' => '']))
            ->assertSessionHasErrors(['cpf_cnpj', 'company_type']);

        $this->assertSame(0, AsaasAccount::withoutGlobalScopes()->count());
        Http::assertNothingSent();
    }

    public function test_asaas_error_is_shown_and_nothing_is_saved(): void
    {
        Http::fake(['*/v3/accounts' => Http::response(['errors' => [['code' => 'invalid_object', 'description' => 'O CNPJ já está em uso.']]], 400)]);

        $this->actingAs($this->organizer(), 'painel')
            ->post(route('admin.settings.asaas.store'), $this->payload())
            ->assertSessionHas('asaas', ['type' => 'error', 'message' => 'O CNPJ já está em uso.']);

        $this->assertSame(0, AsaasAccount::withoutGlobalScopes()->count());
    }

    public function test_refresh_marks_the_account_active_when_asaas_approves(): void
    {
        $this->fakeAsaas();
        $user = $this->organizer();
        $this->actingAs($user, 'painel')->post(route('admin.settings.asaas.store'), $this->payload());

        $this->general = 'APPROVED';
        $this->actingAs($user, 'painel')->post(route('admin.settings.asaas.refresh'))->assertRedirect(route('admin.settings'));

        $account = AsaasAccount::withoutGlobalScopes()->firstOrFail();
        $this->assertSame(AsaasAccount::STATUS_ACTIVE, $account->status);
        $this->assertTrue($account->isActive());
    }

    public function test_second_account_for_the_same_organization_is_refused(): void
    {
        $this->fakeAsaas();
        $user = $this->organizer();
        $this->actingAs($user, 'painel')->post(route('admin.settings.asaas.store'), $this->payload());
        $this->actingAs($user, 'painel')->post(route('admin.settings.asaas.store'), $this->payload())
            ->assertSessionHas('asaas.type', 'error');

        $this->assertSame(1, AsaasAccount::withoutGlobalScopes()->count());
    }

    public function test_provider_stays_mercadopago_until_someone_switches_it(): void
    {
        $this->general = 'APPROVED';
        $this->fakeAsaas();
        $user = $this->organizer();
        $this->actingAs($user, 'painel')->post(route('admin.settings.asaas.store'), $this->payload());

        $this->assertSame(Organization::PROVIDER_MERCADOPAGO, Organization::findOrFail($user->organization_id)->payment_provider);
    }
}
