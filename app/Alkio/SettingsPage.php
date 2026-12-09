<?php

namespace App\Alkio;

use Alkio\Panel\Pages\Page;
use Alkio\Panel\Pages\Ui;
use App\Support\MailSettings;
use App\Support\MailUsage;
use Illuminate\Http\Request;

/**
 * Configurações da plataforma (SMTP, Mercado Pago, Google Wallet). O
 * formulário completo continua na tela do Kena em /admin/config; aqui fica o
 * resumo e o atalho.
 */
class SettingsPage extends Page
{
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
        $usage = MailUsage::summary();

        return [
            'description' => 'E-mail, Mercado Pago, Google Wallet e taxas padrão da plataforma.',
            'blocks' => [
                Ui::notice('A edição continua na tela de configurações do Kena. Use o link abaixo.', 'info'),
                Ui::details([
                    Ui::item('Editar configurações', ['label' => 'Abrir configurações da plataforma', 'href' => route('super.settings')], 'link'),
                    Ui::item('Servidor de e-mail', $mail['host']),
                    Ui::item('Remetente', $mail['fromAddress']),
                    Ui::item('E-mails enviados hoje', $usage['sentToday'].($usage['dailyLimit'] > 0 ? ' de '.$usage['dailyLimit'] : '')),
                    Ui::item('Taxa padrão de ingressos', (float) config('kena.service_fee_percent', 6), 'percent'),
                    Ui::item('Taxa padrão de fotos', (float) config('kena.photo_fee_percent', 6), 'percent'),
                ], 'Resumo'),
            ],
        ];
    }
}
