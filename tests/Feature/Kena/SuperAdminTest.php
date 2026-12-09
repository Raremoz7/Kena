<?php

namespace Tests\Feature\Kena;

use App\Models\AsaasAccount;
use App\Models\Event;
use App\Models\EventSession;
use App\Models\Order;
use App\Models\Organization;
use App\Models\PanelUser;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Models\Refund;
use App\Models\Setting;
use App\Models\User;
use App\Services\OrderService;
use App\Services\SeatReservationService;
use App\Support\CurrentOrganization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Kena\Concerns\MakesKenaData;
use Tests\TestCase;

/** Superadmin no Alkio (/alkio): conta própria, visão de todos, "entrar como". */
class SuperAdminTest extends TestCase
{
    use MakesKenaData;
    use RefreshDatabase;

    private PlatformAdmin $admin;

    private Organization $b;

    private PanelUser $ownerB;

    private Order $orderB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = PlatformAdmin::factory()->create(['name' => 'Somo', 'email' => 'somo@somo.test']);

        $this->paidOrder($this->makeSession(1));
        $this->b = Organization::create(['name' => 'Teatro B', 'slug' => 'teatro-b']);
        CurrentOrganization::run($this->b->id, function (): void {
            $session = $this->makeSession(1);
            $session->event->update(['title' => 'Espetaculo do B']);
            $this->orderB = $this->paidOrder($session);
        });
        $this->ownerB = PanelUser::factory()->forOrganization($this->b)->create(['email' => 'dono@teatrob.test']);
    }

    private function paidOrder(EventSession $session): Order
    {
        $reservation = app(SeatReservationService::class)
            ->hold($session, User::factory()->create(['email' => 'comprador'.$session->id.'@x.test']), $this->availableSeatIds($session, 1));
        $order = app(OrderService::class)->createFromReservation($reservation);
        $order->update(['status' => Order::STATUS_PAID, 'paid_at' => now()]);

        return $order;
    }

    /** GET de uma página do Kena no Alkio. */
    private function page(string $key, string $query = ''): TestResponse
    {
        return $this->getJson("/alkio/api/pages/{$key}".($query !== '' ? "?{$query}" : ''));
    }

    /** @param  array<string, mixed>  $values */
    private function action(string $key, string $action, int|string|null $record, array $values = []): TestResponse
    {
        return $this->postJson("/alkio/api/pages/{$key}/actions/{$action}", ['record' => $record, 'values' => $values]);
    }

    public function test_login_is_separate_from_the_panel(): void
    {
        $this->get('/alkio')->assertRedirect('/alkio/login');
        $this->get('/alkio/login')->assertOk();
        $this->get('/admin')->assertRedirect('/alkio');

        // Conta do painel não entra no Alkio.
        PanelUser::factory()->create(['email' => 'org@x.test']);
        $this->post('/alkio/login', ['email' => 'org@x.test', 'password' => 'password'])->assertSessionHasErrors('email');
        $this->actingAs(PanelUser::factory()->create(), 'painel')->getJson('/alkio/api/pages/organizacoes')->assertUnauthorized();

        $this->post('/alkio/login', ['email' => 'somo@somo.test', 'password' => 'password'])->assertRedirect('/alkio');
        $this->assertAuthenticatedAs($this->admin, 'admin');
    }

    public function test_menu_lists_the_kena_pages(): void
    {
        $keys = collect($this->actingAs($this->admin, 'admin')->getJson('/alkio/api/pages')->assertOk()->json('pages'))->pluck('key')->all();

        // A ordem na tela vem do grupo e da posição de cada página; aqui só importa quais existem.
        $this->assertEqualsCanonicalizing(['visao-geral', 'organizacoes', 'eventos', 'pedidos', 'estornos', 'registro', 'plataforma'], $keys);
    }

    public function test_super_admin_sees_every_organization_event_and_order(): void
    {
        $this->actingAs($this->admin, 'admin');

        $this->page('organizacoes')->assertOk()->assertJsonCount(2, 'content.blocks.0.rows');
        $this->page('eventos')->assertJsonPath('content.blocks.0.pagination.total', 2);
        $this->page('pedidos')->assertJsonPath('content.blocks.0.pagination.total', 2);
        $this->page('pedidos', 'q='.$this->orderB->reference)
            ->assertJsonPath('content.blocks.0.pagination.total', 1)
            ->assertJsonPath('content.blocks.0.rows.0.organization.label', 'Teatro B');
        $this->page('pedidos', 'organizacao='.$this->b->id)->assertJsonPath('content.blocks.0.pagination.total', 1);
        $this->page('eventos', 'q=Teatro B')->assertJsonPath('content.blocks.0.rows.0.title.label', 'Espetaculo do B');
        $this->page('organizacoes', 'record='.$this->b->id)->assertOk()->assertJsonPath('content.title', 'Teatro B');
        $this->page('organizacoes', 'record=999999')->assertNotFound();
    }

    public function test_financial_dashboard_sums_every_organization(): void
    {
        $orders = Order::query()->where('status', Order::STATUS_PAID)->get();

        $res = $this->actingAs($this->admin, 'admin')->page('visao-geral', 'periodo=30d')->assertOk();

        $stats = $res->json('content.blocks.0.items');
        $this->assertSame(round($orders->sum('total_cents') / 100, 2), (float) $stats[0]['value']);
        $this->assertSame(round($orders->sum('fee_cents') / 100, 2), (float) $stats[1]['value']);
        $this->assertCount(12, $res->json('content.blocks.1.blocks.0.0.items'));
        $this->assertCount(2, $res->json('content.blocks.1.blocks.1.0.rows'));
    }

    public function test_refunds_page_lists_every_organization(): void
    {
        Refund::create(['order_id' => $this->orderB->id, 'amount_cents' => 5000, 'reason' => 'Chargeback', 'status' => Refund::STATUS_DONE]);
        $this->actingAs($this->admin, 'admin');

        $this->page('estornos')->assertOk()
            ->assertJsonPath('content.blocks.0.pagination.total', 1)
            ->assertJsonPath('content.blocks.0.rows.0.organization.label', 'Teatro B');
        $this->page('estornos', 'organizacao='.$this->b->id)->assertJsonPath('content.blocks.0.pagination.total', 1);
        $this->page('estornos', 'status='.Refund::STATUS_FAILED)->assertJsonPath('content.blocks.0.pagination.total', 0);
    }

    public function test_payment_status_shows_the_asaas_subaccount(): void
    {
        config(['kena.asaas.environment' => 'sandbox']);
        AsaasAccount::withoutGlobalScopes()->create([
            'organization_id' => $this->b->id, 'asaas_account_id' => 'acc_1', 'wallet_id' => 'w_1', 'api_key' => 'k', 'webhook_token' => 't',
            'environment' => 'sandbox', 'cpf_cnpj' => '12345678909', 'status' => AsaasAccount::STATUS_ACTIVE,
        ]);
        $this->actingAs($this->admin, 'admin');

        $rows = collect($this->page('organizacoes')->assertOk()->json('content.blocks.0.rows'))->keyBy('id');
        $this->assertSame('asaas', $rows[$this->b->id]['payment']);
    }

    public function test_owner_can_be_edited_and_new_email_needs_confirmation(): void
    {
        Mail::fake();
        $this->actingAs($this->admin, 'admin');

        $this->action('organizacoes', 'owner', $this->b->id, ['name' => 'Novo Nome', 'email' => 'NOVO@teatrob.test'])->assertOk();

        $owner = $this->ownerB->fresh();
        $this->assertSame('Novo Nome', $owner->name);
        $this->assertSame('novo@teatrob.test', $owner->email);
        $this->assertNull($owner->email_verified_at);
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'panel_user.update', 'organization_id' => $this->b->id]);

        // Só o nome: e-mail igual não derruba a confirmação.
        PanelUser::query()->whereKey($this->ownerB->id)->update(['email_verified_at' => now()]);
        $this->action('organizacoes', 'owner', $this->b->id, ['name' => 'Outro', 'email' => 'novo@teatrob.test'])->assertOk();
        $this->assertNotNull($this->ownerB->fresh()->email_verified_at);

        // E-mail de outra conta é recusado.
        PanelUser::factory()->create(['email' => 'ocupado@x.test']);
        $this->action('organizacoes', 'owner', $this->b->id, ['name' => 'X', 'email' => 'ocupado@x.test'])->assertStatus(422);
    }

    public function test_verification_can_be_resent_only_to_unconfirmed_accounts(): void
    {
        Mail::fake();
        $this->actingAs($this->admin, 'admin');

        $this->ownerB->forceFill(['email_verified_at' => null])->save();
        $this->action('organizacoes', 'resend-verification', $this->ownerB->id)->assertOk();
        $this->assertDatabaseHas('platform_audit_logs', ['action' => 'panel_user.verification']);

        $this->ownerB->forceFill(['email_verified_at' => now()])->save();
        $this->action('organizacoes', 'resend-verification', $this->ownerB->id)->assertStatus(422);
    }

    public function test_platform_settings_are_saved_from_the_page_without_touching_other_groups(): void
    {
        Setting::put('mail_host', 'smtp.antigo.test');
        Setting::put('mail_password', 'segredo');
        Setting::put('gw_issuer_id', 'issuer-1');
        $this->actingAs($this->admin, 'admin');

        $this->action('plataforma', 'mail', null, ['mail_host' => 'smtp.novo.test', 'mail_port' => 465, 'mail_password' => '', 'mail_encryption' => 'ssl'])->assertOk();

        $this->assertSame('smtp.novo.test', Setting::get('mail_host'));
        $this->assertSame('465', Setting::get('mail_port'));
        $this->assertSame('segredo', Setting::get('mail_password'));
        $this->assertSame('issuer-1', Setting::get('gw_issuer_id'));

        $this->action('plataforma', 'mail', null, ['mail_encryption' => 'xx'])->assertStatus(422);
        $this->page('plataforma')->assertOk()->assertJsonPath('content.actions.0.key', 'mail');
    }

    private function asaasAccountFor(Organization $org, string $status): void
    {
        config(['kena.asaas.enabled' => true, 'kena.asaas.environment' => 'sandbox']);
        AsaasAccount::withoutGlobalScopes()->create([
            'organization_id' => $org->id, 'asaas_account_id' => 'acc_'.$org->id, 'wallet_id' => 'w_'.$org->id, 'api_key' => 'k', 'webhook_token' => 't',
            'environment' => 'sandbox', 'cpf_cnpj' => '12345678909', 'status' => $status,
        ]);
    }

    public function test_switching_to_asaas_needs_an_approved_subaccount_and_is_audited(): void
    {
        $this->actingAs($this->admin, 'admin');

        // Integração desligada e sem subconta: recusa.
        $this->action('organizacoes', 'use-asaas', $this->b->id)->assertStatus(422)->assertJsonValidationErrors('organization');

        // Subconta ainda em análise: recusa.
        $this->asaasAccountFor($this->b, AsaasAccount::STATUS_PENDING);
        $this->action('organizacoes', 'use-asaas', $this->b->id)->assertStatus(422)->assertJsonValidationErrors('organization');
        $this->assertSame('mercadopago', $this->b->fresh()?->payment_provider);

        AsaasAccount::withoutGlobalScopes()->where('organization_id', $this->b->id)->update(['status' => AsaasAccount::STATUS_ACTIVE]);
        $this->action('organizacoes', 'use-asaas', $this->b->id)->assertOk();
        $this->assertSame('asaas', $this->b->fresh()?->payment_provider);
        $this->assertSame(['organization.payment_provider'], PlatformAuditLog::query()->pluck('action')->all());

        // Já está no Asaas: não repete.
        $this->action('organizacoes', 'use-asaas', $this->b->id)->assertStatus(422);
    }

    public function test_main_organization_cannot_leave_mercado_pago(): void
    {
        $this->actingAs($this->admin, 'admin');
        $this->asaasAccountFor(Organization::query()->findOrFail(Organization::DEFAULT_ID), AsaasAccount::STATUS_ACTIVE);

        $this->action('organizacoes', 'use-asaas', Organization::DEFAULT_ID)->assertStatus(422)->assertJsonValidationErrors('organization');
        $this->assertSame('mercadopago', Organization::query()->findOrFail(Organization::DEFAULT_ID)->payment_provider);
    }

    public function test_suspend_reactivate_and_fee_are_audited(): void
    {
        $this->actingAs($this->admin, 'admin');

        $this->action('organizacoes', 'suspend', $this->b->id)->assertStatus(422)->assertJsonValidationErrors('reason');
        $this->action('organizacoes', 'suspend', $this->b->id, ['reason' => 'Denúncia'])->assertOk();
        $this->assertTrue($this->b->fresh()?->isSuspended());
        $this->action('organizacoes', 'reactivate', $this->b->id)->assertOk();
        $this->assertFalse($this->b->fresh()?->isSuspended());
        $this->action('organizacoes', 'fees', $this->b->id, ['fee_percent' => 4.5])->assertOk();
        $this->assertSame(4.5, $this->b->fresh()?->serviceFeePercent());
        $this->action('organizacoes', 'fees', $this->b->id, ['fee_percent' => 50])->assertStatus(422)->assertJsonValidationErrors('fee_percent');

        $this->assertSame(
            ['organization.suspend', 'organization.reactivate', 'organization.fee'],
            PlatformAuditLog::query()->orderBy('id')->pluck('action')->all(),
        );
    }

    public function test_impersonation_opens_the_organizer_panel_and_is_logged(): void
    {
        $this->actingAs($this->admin, 'admin')
            ->action('organizacoes', 'impersonate', $this->b->id)
            ->assertOk()
            ->assertJsonPath('redirect', route('painel'));

        $this->assertAuthenticatedAs($this->ownerB, 'painel');

        $this->get('/organizadores/eventos')
            ->assertSee('Espetaculo do B')
            ->assertInertia(fn (Assert $p) => $p
                ->where('impersonation.organizationName', 'Teatro B')
                ->where('impersonation.adminName', 'Somo')
                ->has('events.data', 1));

        $this->post('/organizadores/sair-do-modo-admin')->assertRedirect('/alkio/x/organizacoes');
        $this->assertGuest('painel');
        $this->assertAuthenticatedAs($this->admin, 'admin');

        $logs = PlatformAuditLog::query()->orderBy('id')->get();
        $this->assertSame(['impersonate.start', 'impersonate.stop'], $logs->pluck('action')->all());
        $this->assertSame($this->b->id, $logs[0]->organization_id);
        $this->assertSame($this->admin->id, $logs[0]->platform_admin_id);
    }

    public function test_organizer_cannot_fake_an_exit_or_impersonate(): void
    {
        $this->actingAs($this->ownerB, 'painel')->post('/organizadores/sair-do-modo-admin')->assertNotFound();
        $this->actingAs($this->ownerB, 'painel')->action('organizacoes', 'impersonate', $this->b->id)->assertUnauthorized();
        $this->assertSame(0, PlatformAuditLog::count());
    }

    public function test_admin_logout_also_ends_impersonation(): void
    {
        $this->actingAs($this->admin, 'admin')->action('organizacoes', 'impersonate', $this->b->id)->assertOk();

        $this->post('/alkio/logout')->assertRedirect('/alkio/login');
        $this->assertGuest('admin');
        $this->assertGuest('painel');
    }

    public function test_organization_without_organizer_cannot_be_impersonated(): void
    {
        $empty = Organization::create(['name' => 'Sem dono', 'slug' => 'sem-dono']);

        $this->actingAs($this->admin, 'admin')->action('organizacoes', 'impersonate', $empty->id)
            ->assertStatus(422);
        $this->assertGuest('painel');
    }

    public function test_old_addresses_redirect(): void
    {
        $this->get('/admin/organizacoes')->assertRedirect('/alkio');
        $this->get('/painel/eventos?pagina=2')->assertRedirect('/organizadores/eventos?pagina=2');
        $this->get('/painel')->assertRedirect('/organizadores');
    }

    public function test_command_creates_and_removes_super_admin(): void
    {
        $this->artisan('kena:super-admin', ['email' => 'nova@somo.test', '--name' => 'Nova'])
            ->expectsQuestion('Senha (mínimo 8, com letra e número)', 'senha1234')
            ->assertSuccessful();
        $this->assertTrue(PlatformAdmin::where('email', 'nova@somo.test')->exists());

        $this->artisan('kena:super-admin', ['email' => 'nova@somo.test', '--remove' => true])->assertSuccessful();
        $this->assertFalse(PlatformAdmin::where('email', 'nova@somo.test')->exists());
    }

    public function test_panel_no_longer_has_platform_pages(): void
    {
        $this->actingAs(PanelUser::factory()->create(), 'painel')->get('/organizadores/plataforma')->assertNotFound();
        $this->assertSame(2, Event::count());
    }
}
