<?php

namespace App\Support\Platform;

use App\Models\Setting;
use App\Services\Payments\MercadoPagoOAuth;
use Illuminate\Validation\Rule;

/**
 * Configurações da plataforma (SMTP, Mercado Pago, Google Wallet) gravadas
 * pelo superadmin. Usado pela tela do Kena e pela página do Alkio. Só mexe nos
 * campos presentes em $data, então um formulário pode enviar só um grupo.
 */
class PlatformSettings
{
    /** @return array<string, array<int, mixed>> */
    public static function rules(): array
    {
        return [
            'mp_access_token' => ['nullable', 'string', 'max:255'],
            'mp_public_key' => ['nullable', 'string', 'max:255'],
            'mp_webhook_secret' => ['nullable', 'string', 'max:255'],
            'mp_statement_descriptor' => ['nullable', 'string', 'max:60'],
            'mp_pix_expiration' => ['nullable', 'integer', 'min:1', 'max:1440'],

            'mail_mailer' => ['nullable', 'string', 'max:30'],
            'mail_host' => ['nullable', 'string', 'max:120'],
            'mail_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'mail_username' => ['nullable', 'string', 'max:180'],
            'mail_password' => ['nullable', 'string', 'max:255'],
            'mail_encryption' => ['nullable', Rule::in(['tls', 'ssl', 'none'])],
            'mail_from_address' => ['nullable', 'email', 'max:120'],
            'mail_from_name' => ['nullable', 'string', 'max:80'],
            'mail_daily_limit' => ['nullable', 'integer', 'min:1', 'max:1000000'],

            // SMTP secundário: usado se o principal recusar (ex.: cota do dia acabou).
            'mail_backup_host' => ['nullable', 'string', 'max:120'],
            'mail_backup_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'mail_backup_username' => ['nullable', 'string', 'max:180'],
            'mail_backup_password' => ['nullable', 'string', 'max:255'],
            'mail_backup_encryption' => ['nullable', Rule::in(['tls', 'ssl', 'none'])],

            'gw_issuer_id' => ['nullable', 'string', 'max:60'],
            'gw_class_id' => ['nullable', 'string', 'max:120'],
            'gw_sa_email' => ['nullable', 'email', 'max:180'],
            'gw_private_key' => ['nullable', 'string', 'max:8000'],
        ];
    }

    /**
     * @param  array<string, mixed>  $data  já validado com rules()
     */
    public static function save(array $data): void
    {
        $has = fn (string $key): bool => array_key_exists($key, $data);

        // Com OAuth ligado, token e Public Key vêm só da conta conectada: o painel não grava.
        $oauth = MercadoPagoOAuth::enabled();

        // Segredos: só sobrescreve quando um novo valor é enviado (em branco = manter).
        $secrets = ['mp_webhook_secret', 'mail_password', 'mail_backup_password', 'gw_private_key'];
        if (! $oauth) {
            $secrets[] = 'mp_access_token';
        }
        foreach ($secrets as $secret) {
            if (filled($data[$secret] ?? null)) {
                Setting::put($secret, $data[$secret]);
            }
        }

        // MP: demais campos (permitem editar/limpar).
        if (! $oauth && $has('mp_public_key')) {
            Setting::put('mp_public_key', $data['mp_public_key']);
        }
        // Padrões da plataforma (cada organização pode ter os seus).
        if ($has('mp_statement_descriptor')) {
            Setting::put('mp_statement_descriptor', $data['mp_statement_descriptor']);
        }
        if (filled($data['mp_pix_expiration'] ?? null)) {
            Setting::put('mp_pix_expiration', (string) $data['mp_pix_expiration']);
        }

        // E-mail (SMTP).
        foreach (['mail_mailer', 'mail_host', 'mail_username', 'mail_encryption', 'mail_from_address', 'mail_from_name'] as $key) {
            if ($has($key)) {
                Setting::put($key, $data[$key]);
            }
        }
        if (filled($data['mail_port'] ?? null)) {
            Setting::put('mail_port', (string) $data['mail_port']);
        }
        if (filled($data['mail_daily_limit'] ?? null)) {
            Setting::put('mail_daily_limit', (string) $data['mail_daily_limit']);
        }

        // SMTP secundário. Servidor em branco = desligado (a senha some junto).
        foreach (['mail_backup_host', 'mail_backup_username', 'mail_backup_encryption'] as $key) {
            if ($has($key)) {
                Setting::put($key, $data[$key]);
            }
        }
        if ($has('mail_backup_port')) {
            Setting::put('mail_backup_port', filled($data['mail_backup_port']) ? (string) $data['mail_backup_port'] : null);
        }
        if ($has('mail_backup_host') && blank($data['mail_backup_host'])) {
            Setting::put('mail_backup_password', null);
        }

        // Google Wallet (não-secretos).
        foreach (['gw_issuer_id', 'gw_class_id', 'gw_sa_email'] as $key) {
            if ($has($key)) {
                Setting::put($key, $data[$key]);
            }
        }
    }
}
