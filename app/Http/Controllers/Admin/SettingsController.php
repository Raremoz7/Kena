<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Controllers\SuperAdmin\ImpersonationController;
use App\Mail\TicketsIssuedMail;
use App\Models\AsaasAccount;
use App\Models\MercadoPagoAccount;
use App\Models\Organization;
use App\Services\Payments\AsaasSubaccountService;
use App\Services\Payments\MercadoPagoDiagnostic;
use App\Services\Payments\MercadoPagoOAuth;
use App\Support\CurrentOrganization;
use App\Support\GoogleWalletSettings;
use App\Support\MailSettings;
use App\Support\MailUsage;
use App\Support\MercadoPagoSettings;
use App\Support\Platform\PlatformSettings;
use App\Support\SampleTicketOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Inertia\Inertia;
use Inertia\Response;

class SettingsController extends Controller
{
    /** Configurações da organização (painel do organizador). */
    public function show(): Response
    {
        return $this->render(platform: false);
    }

    /** Configurações da plataforma (super admin, /admin/config). */
    public function showPlatform(): Response
    {
        return $this->render(platform: true);
    }

    private function render(bool $platform): Response
    {
        return Inertia::render($platform ? 'super/settings' : 'admin/settings', [
            // organization: nome, Mercado Pago (OAuth), fatura e Pix da organização.
            // platform: SMTP, Wallet, webhook, credenciais globais e padrões.
            'scope' => $platform ? 'platform' : 'organization',
            // Nome público do organizador (aparece no evento, na página dele e no e-mail).
            'organizationName' => $platform ? '' : (string) Organization::query()->whereKey(CurrentOrganization::id() ?? Organization::DEFAULT_ID)->value('name'),
            // Página pública do organizador (lista os eventos à venda dele).
            'organizationUrl' => $platform ? '' : route('organizers.show', (string) Organization::query()->whereKey(CurrentOrganization::id() ?? Organization::DEFAULT_ID)->value('slug')),
            // Contato público para dúvidas e reembolsos (evento e e-mail dos ingressos).
            'organizationEmail' => $platform ? '' : (string) Organization::query()->whereKey(CurrentOrganization::id() ?? Organization::DEFAULT_ID)->value('contact_email'),
            'mp' => [
                // Valores efetivos. Segredos nunca saem do servidor.
                'publicKey' => $platform ? (string) MercadoPagoSettings::publicKey() : '',
                'accessTokenConfigured' => MercadoPagoSettings::hasAccessToken(),
                'webhookSecretConfigured' => filled(MercadoPagoSettings::webhookSecret()),
                'statementDescriptor' => MercadoPagoSettings::statementDescriptor(),
                'pixExpiration' => MercadoPagoSettings::pixExpirationMinutes(),
            ],
            // Configuração da plataforma: só sai do servidor para o super admin.
            'mail' => $platform ? MailSettings::display() : self::blankMail(),
            'mailBackup' => $platform ? MailSettings::backupDisplay() : self::blankMailBackup(),
            'mailUsage' => $platform ? MailUsage::summary() : ['sentToday' => 0, 'dailyLimit' => 0, 'warn' => false, 'over' => false],
            'gw' => $platform ? [
                'issuerId' => (string) GoogleWalletSettings::issuerId(),
                'classId' => (string) GoogleWalletSettings::classId(),
                'saEmail' => (string) GoogleWalletSettings::serviceAccountEmail(),
                'privateKeyConfigured' => filled(GoogleWalletSettings::privateKey()),
                'configured' => GoogleWalletSettings::isConfigured(),
            ] : ['issuerId' => '', 'classId' => '', 'saEmail' => '', 'privateKeyConfigured' => false, 'configured' => false],
            'mpOauth' => $this->oauthDisplay($platform),
            'asaas' => $this->asaasDisplay($platform),
            'webhookUrl' => $platform ? route('webhooks.mercadopago') : '',
            'saveUrl' => $platform ? route('super.settings.update') : route('admin.settings.update'),
            'testMailUrl' => $platform ? route('super.settings.test-mail') : '',
            'testMpUrl' => $platform ? route('super.settings.test-mp') : route('admin.settings.test-mp'),
            'setup' => [
                'mpAccessToken' => MercadoPagoSettings::hasAccessToken(),
                'mpPublicKey' => filled(MercadoPagoSettings::publicKey()),
                'mpWebhookSecret' => filled(MercadoPagoSettings::webhookSecret()),
                'mail' => MailSettings::isConfigured(),
                // A organização pode vender agora? (verdade do servidor: suspensa, provedor e conta aprovada)
                'canSell' => ! $platform && (bool) Organization::query()->find(CurrentOrganization::id() ?? Organization::DEFAULT_ID)?->canSell(),
                'isMain' => (CurrentOrganization::id() ?? Organization::DEFAULT_ID) === Organization::DEFAULT_ID,
            ],
        ]);
    }

    /** @return array<string, mixed> */
    private static function blankMail(): array
    {
        return ['mailer' => '', 'host' => '', 'port' => 0, 'username' => '', 'encryption' => '', 'fromAddress' => '', 'fromName' => '', 'passwordConfigured' => false];
    }

    /** @return array<string, mixed> */
    private static function blankMailBackup(): array
    {
        return ['configured' => false, 'host' => '', 'port' => 0, 'username' => '', 'encryption' => '', 'passwordConfigured' => false];
    }

    /** Organização: nome público, nome na fatura e prazo do Pix. */
    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'organization_name' => ['nullable', 'string', 'max:120'],
            'organization_email' => ['nullable', 'email', 'max:255'],
            'mp_statement_descriptor' => ['nullable', 'string', 'max:60'],
            'mp_pix_expiration' => ['nullable', 'integer', 'min:1', 'max:1440'],
        ]);

        $organization = Organization::findOrFail(CurrentOrganization::id() ?? Organization::DEFAULT_ID);
        $organization->update([
            'name' => filled($data['organization_name'] ?? null) ? $data['organization_name'] : $organization->name,
            'contact_email' => filled($data['organization_email'] ?? null) ? mb_strtolower(trim($data['organization_email'])) : null,
            'statement_descriptor' => filled($data['mp_statement_descriptor'] ?? null) ? $data['mp_statement_descriptor'] : null,
            'pix_expiration_minutes' => filled($data['mp_pix_expiration'] ?? null) ? (int) $data['mp_pix_expiration'] : $organization->pix_expiration_minutes,
        ]);

        return back();
    }

    /** Plataforma (super admin): SMTP, Wallet, webhook, credenciais globais e padrões. */
    public function updatePlatform(Request $request): RedirectResponse
    {
        $data = $request->validate(PlatformSettings::rules());

        // Tela completa: campo ausente conta como vazio (mesmo comportamento de sempre).
        PlatformSettings::save(array_merge(array_fill_keys(array_keys(PlatformSettings::rules()), null), $data));

        return back();
    }

    /**
     * Estado da conta de pagamento Asaas para a tela. Nunca inclui chaves.
     *
     * @return array<string, mixed>
     */
    private function asaasDisplay(bool $platform): array
    {
        $organizationId = CurrentOrganization::id() ?? Organization::DEFAULT_ID;
        // A principal vende pelo Mercado Pago; a plataforma não tem conta própria aqui.
        if ($platform || ! AsaasSubaccountService::enabled() || $organizationId === Organization::DEFAULT_ID) {
            return ['enabled' => false];
        }

        $organization = Organization::query()->find($organizationId);
        $account = AsaasAccount::forOrganization($organizationId);

        return [
            'enabled' => true,
            'storeUrl' => route('admin.settings.asaas.store'),
            'refreshUrl' => route('admin.settings.asaas.refresh'),
            'flash' => session('asaas'),
            'blocked' => session()->has(ImpersonationController::SESSION_KEY),
            'prefill' => [
                'name' => (string) $organization?->name,
                'email' => (string) $organization?->contact_email,
                'cpfCnpj' => (string) $organization?->document,
            ],
            'account' => $account === null ? null : [
                'status' => $account->status,
                'detail' => $account->status_detail ?? [],
                'brandingStatus' => $account->checkout_branding_status,
                'checkedAt' => $account->status_checked_at?->toIso8601String(),
                'environment' => $account->environment,
            ],
        ];
    }

    /**
     * Estado do "Conectar com Mercado Pago" para a tela. Nunca inclui tokens.
     *
     * @return array<string, mixed>
     */
    private function oauthDisplay(bool $platform): array
    {
        if (! MercadoPagoOAuth::enabled()) {
            return ['enabled' => false];
        }

        // Na plataforma não há "conta conectada": cada organizador conecta a sua.
        $account = $platform ? null : MercadoPagoAccount::current();
        // Super admin dentro do painel do organizador não conecta conta por ele.
        $impersonating = ! $platform && session()->has(ImpersonationController::SESSION_KEY);

        return [
            'enabled' => true,
            'configured' => MercadoPagoOAuth::configured(),
            'connectUrl' => route('admin.settings.mp.connect'),
            'disconnectUrl' => route('admin.settings.mp.disconnect'),
            'flash' => session('mp_oauth'),
            'blocked' => $impersonating,
            'legacy' => ! $platform && MercadoPagoSettings::usesLegacyCredentials(),
            'legacyFallback' => ! $platform && MercadoPagoSettings::ownsLegacyCredentials() && filled(MercadoPagoSettings::legacyAccessToken()),
            'account' => $account === null ? null : [
                'needsReconnect' => $account->needsReconnect(),
                'nickname' => $account->nickname,
                'mpUserId' => $account->mp_user_id,
                'liveMode' => $account->live_mode,
                'connectedAt' => $account->connected_at->toIso8601String(),
                'expiresAt' => $account->expires_at?->toIso8601String(),
            ],
        ];
    }

    /** Diagnostico da integracao com o Mercado Pago — so leitura, sem cobranca. */
    public function testMercadoPago(MercadoPagoDiagnostic $diagnostic): JsonResponse
    {
        return response()->json($diagnostic->run());
    }

    /** Envia um e-mail de teste (síncrono) para o próprio organizador, com a config salva. */
    public function testMail(): JsonResponse
    {
        MailSettings::apply();

        // Só no /admin: vai para o e-mail do super admin logado.
        $user = Auth::guard('admin')->user();
        $to = (string) $user->email;

        // Mesmo e-mail que o comprador recebe, com ingressos de exemplo (nada é salvo):
        // testa o SMTP e mostra o design real. Síncrono, para o erro voltar aqui.
        try {
            Mail::to($to)->sendNow(new TicketsIssuedMail(SampleTicketOrder::make((string) $user->name), preview: true));
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Falha ao enviar: '.$e->getMessage()], 422);
        }

        return response()->json(['message' => "E-mail de teste enviado para {$to}."]);
    }
}
