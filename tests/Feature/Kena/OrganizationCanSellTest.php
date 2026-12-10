<?php

namespace Tests\Feature\Kena;

use App\Models\AsaasAccount;
use App\Models\Organization;
use App\Models\PanelUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Quem pode vender: o token do servidor é da Vitória (org 1) e nunca vale para as
 * outras. Organização nova só vende pelo Asaas, com a subconta aprovada.
 */
class OrganizationCanSellTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'kena.mercadopago.access_token' => 'TOKEN-DA-VITORIA',
            'kena.mercadopago.oauth.enabled' => false,
            'kena.asaas.enabled' => true,
            'kena.asaas.environment' => 'sandbox',
        ]);
    }

    private function subaccount(Organization $org, string $status): void
    {
        AsaasAccount::withoutGlobalScopes()->create([
            'organization_id' => $org->id, 'asaas_account_id' => 'acc_'.$org->id, 'wallet_id' => 'w_'.$org->id, 'api_key' => 'k', 'webhook_token' => 't',
            'environment' => 'sandbox', 'cpf_cnpj' => '12345678909', 'status' => $status,
        ]);
    }

    public function test_new_organization_cannot_sell_with_the_main_organizations_token(): void
    {
        $org = Organization::create(['name' => 'Teatro Novo', 'slug' => 'teatro-novo']);

        $this->assertFalse($org->canSell());
        $this->assertNotContains($org->id, Organization::query()->selling()->pluck('id')->all());
        $this->assertTrue(Organization::query()->findOrFail(Organization::DEFAULT_ID)->canSell());
    }

    public function test_asaas_organization_sells_only_with_an_approved_subaccount(): void
    {
        $org = Organization::create(['name' => 'Teatro Novo', 'slug' => 'teatro-novo']);
        $org->update(['payment_provider' => Organization::PROVIDER_ASAAS]);

        // Sem subconta e com subconta em análise: não vende.
        $this->assertFalse($org->fresh()->canSell());
        $this->subaccount($org, AsaasAccount::STATUS_PENDING);
        $this->assertFalse($org->fresh()->canSell());
        $this->assertNotContains($org->id, Organization::query()->selling()->pluck('id')->all());

        // Aprovada: vende e aparece na vitrine.
        AsaasAccount::withoutGlobalScopes()->where('organization_id', $org->id)->update(['status' => AsaasAccount::STATUS_ACTIVE]);
        $this->assertTrue($org->fresh()->canSell());
        $this->assertContains($org->id, Organization::query()->selling()->pluck('id')->all());

        // Suspensa ou com o Asaas desligado: não vende.
        config(['kena.asaas.enabled' => false]);
        $this->assertFalse($org->fresh()->canSell());
        $this->assertNotContains($org->id, Organization::query()->selling()->pluck('id')->all());
    }

    public function test_settings_page_does_not_say_ready_for_an_organization_that_cannot_sell(): void
    {
        $org = Organization::create(['name' => 'Teatro Novo', 'slug' => 'teatro-novo']);
        $user = PanelUser::factory()->forOrganization($org)->create();

        $this->actingAs($user, 'painel')->get(route('admin.settings'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('setup.canSell', false)
                ->where('setup.isMain', false));

        $main = PanelUser::factory()->create();
        $this->actingAs($main, 'painel')->get(route('admin.settings'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('setup.canSell', true)
                ->where('setup.isMain', true));
    }
}
