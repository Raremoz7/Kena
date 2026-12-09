<?php

namespace App\Alkio;

use Alkio\Panel\Pages\Page;
use Alkio\Panel\Pages\Ui;
use App\Mail\TicketsIssuedMail;
use App\Services\Payments\MercadoPagoDiagnostic;
use App\Services\Payments\MercadoPagoOAuth;
use App\Support\GoogleWalletSettings;
use App\Support\MailSettings;
use App\Support\MailUsage;
use App\Support\MercadoPagoSettings;
use App\Support\Platform\OrganizationAdmin;
use App\Support\Platform\PlatformSettings;
use App\Support\SampleTicketOrder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Configurações da plataforma (SMTP, Mercado Pago, Google Wallet), com o
 * resumo do que está valendo e um formulário por grupo. Campos de senha e
 * chave em branco mantêm o valor salvo.
 */
class SettingsPage extends Page
{
    /** Campos de cada formulário (o resto é ignorado). */
    private const GROUPS = [
        'mail' => ['mail_mailer', 'mail_host', 'mail_port', 'mail_username', 'mail_password', 'mail_encryption', 'mail_from_address', 'mail_from_name', 'mail_daily_limit'],
        'mail-backup' => ['mail_backup_host', 'mail_backup_port', 'mail_backup_username', 'mail_backup_password', 'mail_backup_encryption'],
        'mercadopago' => ['mp_access_token', 'mp_public_key', 'mp_webhook_secret', 'mp_statement_descriptor', 'mp_pix_expiration'],
        'wallet' => ['gw_issuer_id', 'gw_class_id', 'gw_sa_email', 'gw_private_key'],
    ];

    public function key(): string
    {
        return 'plataforma';
    }

    public function label(): string
    {
        return 'Plataforma';
    }

    public function icon(): string
    {
        return 'Settings';
    }

    public function group(): string
    {
        return 'Sistema';
    }

    public function sort(): int
    {
        return 20;
    }

    public function render(Request $request): array
    {
        $mail = MailSettings::display();
        $backup = MailSettings::backupDisplay();
        $usage = MailUsage::summary();
        $oauth = MercadoPagoOAuth::enabled();

        return [
            'description' => 'E-mail, Mercado Pago, Google Wallet e taxas padrão da plataforma. Senhas e chaves em branco mantêm o valor salvo.',
            'actions' => [
                Ui::action('mail', 'E-mail (SMTP)', [
                    'variant' => 'secondary',
                    'submit' => 'Salvar',
                    'fields' => [
                        Ui::field('mail_mailer', 'Tipo de envio', 'text', ['value' => $mail['mailer'], 'help' => 'Normalmente "smtp".']),
                        Ui::field('mail_host', 'Servidor', 'text', ['value' => $mail['host']]),
                        Ui::field('mail_port', 'Porta', 'number', ['value' => $mail['port'], 'min' => 1, 'max' => 65535]),
                        Ui::field('mail_username', 'Usuário', 'text', ['value' => $mail['username']]),
                        Ui::field('mail_password', 'Senha', 'password', ['help' => $mail['passwordConfigured'] ? 'Já configurada. Em branco mantém.' : 'Ainda não configurada.']),
                        Ui::field('mail_encryption', 'Criptografia', 'select', ['value' => $mail['encryption'], 'options' => self::encryptionOptions()]),
                        Ui::field('mail_from_address', 'E-mail do remetente', 'email', ['value' => $mail['fromAddress']]),
                        Ui::field('mail_from_name', 'Nome do remetente', 'text', ['value' => $mail['fromName']]),
                        Ui::field('mail_daily_limit', 'Limite diário de e-mails', 'number', ['value' => $usage['dailyLimit'] > 0 ? $usage['dailyLimit'] : null, 'min' => 1, 'help' => 'Em branco mantém o atual.']),
                    ],
                ]),
                Ui::action('mail-backup', 'SMTP secundário', [
                    'variant' => 'secondary',
                    'submit' => 'Salvar',
                    'confirm' => 'Usado se o principal recusar (por exemplo, quando a cota do dia acaba). Servidor em branco desliga o secundário.',
                    'fields' => [
                        Ui::field('mail_backup_host', 'Servidor', 'text', ['value' => $backup['host']]),
                        Ui::field('mail_backup_port', 'Porta', 'number', ['value' => $backup['host'] !== '' ? $backup['port'] : null, 'min' => 1, 'max' => 65535]),
                        Ui::field('mail_backup_username', 'Usuário', 'text', ['value' => $backup['username']]),
                        Ui::field('mail_backup_password', 'Senha', 'password', ['help' => $backup['passwordConfigured'] ? 'Já configurada. Em branco mantém.' : 'Ainda não configurada.']),
                        Ui::field('mail_backup_encryption', 'Criptografia', 'select', ['value' => $backup['encryption'], 'options' => self::encryptionOptions()]),
                    ],
                ]),
                Ui::action('test-mail', 'Enviar e-mail de teste', [
                    'variant' => 'secondary',
                    'confirm' => 'Envia um e-mail de exemplo, com a configuração salva, para o seu e-mail de superadmin.',
                    'submit' => 'Enviar',
                ]),
                Ui::action('mercadopago', 'Mercado Pago', [
                    'variant' => 'secondary',
                    'submit' => 'Salvar',
                    'fields' => [
                        ...($oauth ? [] : [
                            Ui::field('mp_access_token', 'Access Token', 'password', ['help' => MercadoPagoSettings::hasAccessToken() ? 'Já configurado. Em branco mantém.' : 'Ainda não configurado.']),
                            Ui::field('mp_public_key', 'Public Key', 'text', ['value' => (string) MercadoPagoSettings::publicKey()]),
                        ]),
                        Ui::field('mp_webhook_secret', 'Segredo do webhook', 'password', ['help' => filled(MercadoPagoSettings::webhookSecret()) ? 'Já configurado. Em branco mantém.' : 'Ainda não configurado.']),
                        Ui::field('mp_statement_descriptor', 'Nome na fatura (padrão)', 'text', ['value' => MercadoPagoSettings::statementDescriptor(), 'help' => 'Cada organização pode ter o seu.']),
                        Ui::field('mp_pix_expiration', 'Prazo do Pix em minutos (padrão)', 'number', ['value' => MercadoPagoSettings::pixExpirationMinutes(), 'min' => 1, 'max' => 1440]),
                    ],
                ]),
                Ui::action('test-mp', 'Testar Mercado Pago', [
                    'variant' => 'secondary',
                    'confirm' => 'Só leitura: confere token e chaves, sem fazer cobrança.',
                    'submit' => 'Testar',
                ]),
                Ui::action('wallet', 'Google Wallet', [
                    'variant' => 'secondary',
                    'submit' => 'Salvar',
                    'fields' => [
                        Ui::field('gw_issuer_id', 'Issuer ID', 'text', ['value' => (string) GoogleWalletSettings::issuerId()]),
                        Ui::field('gw_class_id', 'Class ID', 'text', ['value' => (string) GoogleWalletSettings::classId()]),
                        Ui::field('gw_sa_email', 'E-mail da conta de serviço', 'email', ['value' => (string) GoogleWalletSettings::serviceAccountEmail()]),
                        Ui::field('gw_private_key', 'Chave privada', 'textarea', ['help' => filled(GoogleWalletSettings::privateKey()) ? 'Já configurada. Em branco mantém.' : 'Ainda não configurada.']),
                    ],
                ]),
            ],
            'blocks' => [
                Ui::details([
                    Ui::item('Servidor de e-mail', $mail['host']),
                    Ui::item('Remetente', $mail['fromAddress']),
                    Ui::item('E-mails enviados hoje', $usage['sentToday'].($usage['dailyLimit'] > 0 ? ' de '.$usage['dailyLimit'] : '')),
                    Ui::item('SMTP secundário', $backup['configured'] ? $backup['host'] : 'Desligado'),
                    Ui::item('Mercado Pago', $oauth ? 'Conta conectada por organizador (OAuth)' : (MercadoPagoSettings::hasAccessToken() ? 'Access Token configurado' : 'Sem Access Token')),
                    Ui::item('Google Wallet', GoogleWalletSettings::isConfigured() ? 'Configurado' : 'Não configurado'),
                    Ui::item('Taxa padrão de ingressos', (float) config('kena.service_fee_percent', 6), 'percent'),
                    Ui::item('Taxa padrão de fotos', (float) config('kena.photo_fee_percent', 6), 'percent'),
                ], 'Resumo'),
            ],
        ];
    }

    public function handle(Request $request, string $action, ?string $record, array $values): array
    {
        if (array_key_exists($action, self::GROUPS)) {
            $rules = array_intersect_key(PlatformSettings::rules(), array_flip(self::GROUPS[$action]));
            $data = Validator::make(array_intersect_key($values, $rules), $rules)->validate();
            // Campo em branco chega como texto vazio: vira "sem valor".
            PlatformSettings::save(array_map(fn ($v) => $v === '' ? null : $v, $data));

            return Ui::result('Configurações salvas.');
        }

        return match ($action) {
            'test-mail' => $this->testMail(),
            'test-mp' => $this->testMercadoPago(),
            default => throw new NotFoundHttpException,
        };
    }

    public function actionAbility(string $action): string
    {
        // Credenciais da plataforma: só admin.
        return 'admin';
    }

    /** @return array<string, mixed> */
    private function testMail(): array
    {
        $admin = OrganizationAdmin::currentAdmin() ?? throw ValidationException::withMessages(['mail' => 'Sessão expirada.']);
        MailSettings::apply();

        try {
            Mail::to((string) $admin->email)->sendNow(new TicketsIssuedMail(SampleTicketOrder::make((string) $admin->name), preview: true));
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['mail' => 'Falha ao enviar: '.$e->getMessage()]);
        }

        return Ui::result("E-mail de teste enviado para {$admin->email}.", reload: false);
    }

    /** @return array<string, mixed> */
    private function testMercadoPago(): array
    {
        $result = app(MercadoPagoDiagnostic::class)->run();
        $lines = collect($result['checks'])->map(fn (array $c): string => $c['label'].': '.$c['detail'])->implode(' | ');

        return Ui::result(($result['ok'] ? 'Tudo certo. ' : 'Atenção: ').$lines, reload: false);
    }

    /** @return list<array{value: string, label: string}> */
    private static function encryptionOptions(): array
    {
        return [
            ['value' => 'tls', 'label' => 'TLS'],
            ['value' => 'ssl', 'label' => 'SSL'],
            ['value' => 'none', 'label' => 'Nenhuma'],
        ];
    }
}
