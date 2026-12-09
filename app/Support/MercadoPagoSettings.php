<?php

namespace App\Support;

use App\Models\MercadoPagoAccount;
use App\Models\Organization;
use App\Models\Payment;
use App\Models\Setting;
use App\Services\Payments\MercadoPagoOAuth;

/**
 * Credenciais efetivas do Mercado Pago.
 *
 * Credencial do servidor: o que foi salvo no painel (Setting, encriptado) tem
 * prioridade; cai para config/.env quando não há valor salvo. Ela é da conta do
 * Mercado Pago da organização principal (a de antes do multi-tenant) e vale SÓ
 * para ela: outra organização não recebe token, senão a venda dela cairia na
 * conta de outra pessoa.
 * OAuth ligado: vale a conta conectada da organização dona do evento. A
 * principal continua na credencial do servidor enquanto não conectar uma conta
 * própria (exceção mantida de propósito: as vendas dela não param ao ligar o
 * OAuth). As demais, sem conta conectada, não têm credencial.
 *
 * $organizationId null = organização do painel ou, fora dele, a principal.
 */
final class MercadoPagoSettings
{
    /** Token para vendas novas da organização. */
    public static function accessToken(?int $organizationId = null): ?string
    {
        if (self::usesLegacyCredentials($organizationId)) {
            return self::legacyAccessToken();
        }
        if (! MercadoPagoOAuth::enabled()) {
            return null;
        }
        $account = MercadoPagoAccount::forOrganization($organizationId);

        return $account !== null ? app(MercadoPagoOAuth::class)->freshToken($account) : null;
    }

    /**
     * A organização vende pela credencial do servidor (.env/painel)? Só a
     * principal: sempre com OAuth desligado e, com ele ligado, enquanto não
     * tiver conta conectada e a credencial do servidor existir.
     */
    public static function usesLegacyCredentials(?int $organizationId = null): bool
    {
        if (! self::ownsLegacyCredentials($organizationId)) {
            return false;
        }
        if (! MercadoPagoOAuth::enabled()) {
            return true;
        }

        return filled(self::legacyAccessToken())
            && MercadoPagoAccount::forOrganization($organizationId) === null;
    }

    /** Token da credencial do servidor (painel da plataforma ou .env). */
    public static function legacyAccessToken(): ?string
    {
        return self::resolve('mp_access_token', 'access_token');
    }

    /** Com OAuth desligado, só a organização principal usa a credencial salva. */
    public static function ownsLegacyCredentials(?int $organizationId = null): bool
    {
        return ($organizationId ?? CurrentOrganization::id() ?? Organization::DEFAULT_ID) === Organization::DEFAULT_ID;
    }

    /**
     * Token para operar um pagamento já criado (consulta, estorno, cancelamento):
     * o da conta que o criou, mesmo que ela não seja mais a conectada.
     */
    public static function accessTokenForPayment(string $gatewayPaymentId): ?string
    {
        if (MercadoPagoOAuth::enabled() && $gatewayPaymentId !== '') {
            $payment = Payment::withoutGlobalScopes()
                ->where('gateway_payment_id', $gatewayPaymentId)
                ->first();

            if ($payment !== null && $payment->mercadopago_account_id !== null) {
                $account = MercadoPagoAccount::withoutGlobalScopes()->find($payment->mercadopago_account_id);

                return $account !== null ? app(MercadoPagoOAuth::class)->freshToken($account) : null;
            }

            // Venda de antes de ligar o OAuth: foi criada com a credencial da
            // plataforma, então consulta e estorno continuam nela (não na conta
            // que o organizador conectou depois).
            if ($payment !== null) {
                return self::legacyAccessToken();
            }
        }

        // OAuth desligado: todo pagamento já criado usou a credencial salva
        // (só a organização principal vende assim), então consulta e estorno nela.
        return MercadoPagoOAuth::enabled() ? self::accessToken() : self::legacyAccessToken();
    }

    /** Para telas: há token? Nunca dispara a renovação (que pode falhar). */
    public static function hasAccessToken(?int $organizationId = null): bool
    {
        if (self::usesLegacyCredentials($organizationId)) {
            return filled(self::legacyAccessToken());
        }
        if (! MercadoPagoOAuth::enabled()) {
            return false;
        }
        $account = MercadoPagoAccount::forOrganization($organizationId);

        return $account !== null && $account->isUsable();
    }

    /** Há alguma credencial para operar (reconciliação em segundo plano)? */
    public static function anyCredentials(): bool
    {
        return filled(self::legacyAccessToken())
            || (MercadoPagoOAuth::enabled() && MercadoPagoAccount::withoutGlobalScopes()->exists());
    }

    /** Conta OAuth que recebe as vendas novas da organização (null = credencial do servidor ou nenhuma). */
    public static function currentAccountId(?int $organizationId = null): ?int
    {
        return MercadoPagoOAuth::enabled() && ! self::usesLegacyCredentials($organizationId)
            ? MercadoPagoAccount::forOrganization($organizationId)?->id
            : null;
    }

    public static function publicKey(?int $organizationId = null): ?string
    {
        if (self::usesLegacyCredentials($organizationId)) {
            return self::resolve('mp_public_key', 'public_key');
        }

        return MercadoPagoOAuth::enabled() ? MercadoPagoAccount::forOrganization($organizationId)?->public_key : null;
    }

    /**
     * Segredos aceitos na assinatura do webhook: o principal e, se houver, o
     * da aplicação do OAuth (quando ela é outra aplicação do Mercado Pago).
     *
     * @return list<string>
     */
    public static function webhookSecrets(): array
    {
        return array_values(array_filter(
            [self::webhookSecret(), config('kena.mercadopago.oauth.webhook_secret')],
            fn ($secret): bool => is_string($secret) && $secret !== '',
        ));
    }

    public static function webhookSecret(): ?string
    {
        return self::resolve('mp_webhook_secret', 'webhook_secret');
    }

    /** Nome na fatura do cartão: o da organização ou, sem ele, o global. */
    public static function statementDescriptor(?int $organizationId = null): string
    {
        $own = self::organization($organizationId)?->statement_descriptor;

        return filled($own)
            ? (string) $own
            : (self::resolve('mp_statement_descriptor', 'statement_descriptor') ?? 'KENA INGRESSOS');
    }

    public static function pixExpirationMinutes(?int $organizationId = null): int
    {
        $own = self::organization($organizationId)?->pix_expiration_minutes;
        if ($own !== null && $own > 0) {
            return $own;
        }

        $saved = Setting::get('mp_pix_expiration');

        return (int) ($saved !== null && $saved !== '' ? $saved : config('kena.mercadopago.pix_expiration_minutes', 30));
    }

    public static function baseUrl(): string
    {
        return (string) config('kena.mercadopago.base_url', 'https://api.mercadopago.com');
    }

    private static function organization(?int $organizationId): ?Organization
    {
        $id = $organizationId ?? CurrentOrganization::id();

        return $id !== null ? Organization::find($id) : null;
    }

    private static function resolve(string $settingKey, string $configKey): ?string
    {
        $saved = Setting::get($settingKey);
        if ($saved !== null && $saved !== '') {
            return $saved;
        }

        $fallback = config("kena.mercadopago.{$configKey}");

        return $fallback !== null ? (string) $fallback : null;
    }
}
