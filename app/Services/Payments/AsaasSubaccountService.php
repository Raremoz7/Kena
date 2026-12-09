<?php

namespace App\Services\Payments;

use App\Exceptions\PaymentException;
use App\Models\AsaasAccount;
use App\Models\Organization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Subconta do Asaas do organizador: cria, acompanha o status de aprovação e
 * aplica a aparência do Kena na página de pagamento.
 */
class AsaasSubaccountService
{
    /** Eventos que o Kena precisa receber de cada subconta. */
    public const WEBHOOK_EVENTS = [
        'PAYMENT_CONFIRMED',
        'PAYMENT_RECEIVED',
        'PAYMENT_OVERDUE',
        'PAYMENT_DELETED',
        'PAYMENT_REFUNDED',
        'PAYMENT_PARTIALLY_REFUNDED',
        'PAYMENT_CREDIT_CARD_CAPTURE_REFUSED',
        'PAYMENT_CHARGEBACK_REQUESTED',
        'PAYMENT_SPLIT_DONE',
        'PAYMENT_SPLIT_CANCELLED',
        'PAYMENT_SPLIT_DIVERGENCE_BLOCK',
        'ACCOUNT_STATUS_GENERAL_APPROVAL_APPROVED',
        'ACCOUNT_STATUS_GENERAL_APPROVAL_REJECTED',
        'ACCOUNT_STATUS_COMMERCIAL_INFO_REJECTED',
        'ACCOUNT_STATUS_DOCUMENT_REJECTED',
        'ACCOUNT_STATUS_BANK_ACCOUNT_INFO_REJECTED',
    ];

    public static function enabled(): bool
    {
        return (bool) config('kena.asaas.enabled', false);
    }

    /**
     * Cria a subconta do organizador no Asaas e guarda apiKey e walletId.
     *
     * @param  array<string, mixed>  $data  name, email, cpfCnpj, companyType?, birthDate?, mobilePhone, incomeValue, address, addressNumber, complement?, province, postalCode
     */
    public function create(Organization $organization, array $data): AsaasAccount
    {
        if (AsaasAccount::forOrganization($organization->id) !== null) {
            throw new PaymentException('Esta organização já tem uma conta de pagamento.');
        }

        $token = Str::random(48);
        $site = self::siteUrl();
        $body = $data + ($site !== null ? [
            // O Asaas só aceita devolver o comprador (callback) a um endereço do site cadastrado.
            'site' => $site,
        ] : []) + [
            'webhooks' => [[
                'name' => 'Kena',
                'url' => config('kena.asaas.webhook_url') ?: url('/webhooks/asaas'),
                'email' => (string) config('kena.asaas.webhook_alert_email'),
                'enabled' => true,
                'interrupted' => false,
                'authToken' => $token,
                'sendType' => 'SEQUENTIALLY',
                'apiVersion' => 3,
                'events' => self::WEBHOOK_EVENTS,
            ]],
        ];

        $response = AsaasClient::parent()->post('/v3/accounts', $body);

        // A apiKey só vem agora: guarda ANTES de qualquer outra chamada.
        $apiKey = $response['apiKey'] ?? data_get($response, 'accessToken.apiKey');
        $accountId = $response['id'] ?? null;
        $walletId = $response['walletId'] ?? null;
        if (! is_string($apiKey) || ! is_string($accountId) || ! is_string($walletId)) {
            Log::error('Asaas: subconta criada sem apiKey/walletId na resposta.', ['organizacao' => $organization->id, 'id' => $accountId]);
            throw new PaymentException('O Asaas criou a conta, mas não devolveu as credenciais. Fale com o suporte do Kena.');
        }

        $account = DB::transaction(fn () => AsaasAccount::withoutGlobalScopes()->create([
            'organization_id' => $organization->id,
            'asaas_account_id' => $accountId,
            'wallet_id' => $walletId,
            'api_key' => $apiKey,
            'webhook_token' => $token,
            'environment' => (string) config('kena.asaas.environment'),
            'cpf_cnpj' => preg_replace('/\D/', '', (string) $data['cpfCnpj']),
            'status' => AsaasAccount::STATUS_PENDING,
        ]));

        // O resto é "melhor esforço": a conta já existe e o organizador pode tentar de novo.
        $this->applyBranding($account);
        $this->refreshStatus($account);

        return $account;
    }

    /** Atualiza o status de aprovação da subconta no Asaas. */
    public function refreshStatus(AsaasAccount $account): AsaasAccount
    {
        try {
            $detail = AsaasClient::forAccount($account)->get('/v3/myAccount/status/');
        } catch (PaymentException $e) {
            Log::warning('Asaas: não consegui consultar o status da subconta.', ['conta' => $account->id, 'erro' => $e->getMessage()]);

            return $account;
        }

        $general = (string) ($detail['general'] ?? '');
        $account->forceFill([
            'status' => self::mapStatus($general),
            'status_detail' => array_filter([
                'general' => $general,
                'commercialInfo' => $detail['commercialInfo'] ?? null,
                'bankAccountInfo' => $detail['bankAccountInfo'] ?? null,
                'documentation' => $detail['documentation'] ?? null,
            ]),
            'status_checked_at' => now(),
        ])->save();

        return $account;
    }

    /** Aplica logo e cores do Kena na página de pagamento da subconta (o Asaas aprova antes de publicar). */
    public function applyBranding(AsaasAccount $account): bool
    {
        $brand = (array) config('kena.asaas.brand');
        $logo = (string) ($brand['logo'] ?? '');
        if ($logo === '' || ! is_file($logo)) {
            return false;
        }

        try {
            $result = AsaasClient::forAccount($account)->postWithFile('/v3/myAccount/paymentCheckoutConfig/', [
                'logoBackgroundColor' => $brand['logo_background'],
                'infoBackgroundColor' => $brand['info_background'],
                'fontColor' => $brand['font_color'],
                'enabled' => 'true',
            ], 'logoFile', $logo);
        } catch (PaymentException $e) {
            Log::warning('Asaas: não consegui aplicar a aparência na subconta.', ['conta' => $account->id, 'erro' => $e->getMessage()]);

            return false;
        }

        $account->forceFill(['checkout_branding_status' => $result['status'] ?? 'AWAITING_APPROVAL'])->save();

        return true;
    }

    /** Resumo do status geral do Asaas: APPROVED libera, REJECTED bloqueia, o resto espera. */
    public static function mapStatus(string $general): string
    {
        return match ($general) {
            'APPROVED' => AsaasAccount::STATUS_ACTIVE,
            'REJECTED' => AsaasAccount::STATUS_REJECTED,
            default => AsaasAccount::STATUS_PENDING,
        };
    }

    /** Endereço público (https) do Kena para cadastrar como site da subconta; null em ambiente local. */
    public static function siteUrl(): ?string
    {
        $url = rtrim((string) config('app.url'), '/');
        $host = (string) parse_url($url, PHP_URL_HOST);
        $local = $host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.test');

        return str_starts_with($url, 'https://') && ! $local ? $url : null;
    }
}
