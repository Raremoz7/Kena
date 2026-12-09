<?php

namespace App\Alkio;

use Alkio\Panel\Pages\Page;
use Alkio\Panel\Pages\Ui;
use App\Models\PlatformAuditLog;
use Illuminate\Http\Request;

/** Registro do que o superadmin fez (suspensões, taxas, "entrar como"...). */
class AuditPage extends Page
{
    public const LABELS = [
        'impersonate.start' => 'Entrou como organizador',
        'impersonate.stop' => 'Saiu do painel do organizador',
        'organization.suspend' => 'Suspendeu as vendas',
        'organization.reactivate' => 'Reativou as vendas',
        'organization.fee' => 'Mudou a taxa',
        'organization.payment_provider' => 'Trocou o provedor de pagamento',
        'organization.create' => 'Criou a organização',
        'panel_user.password_link' => 'Enviou link de senha',
        'panel_user.verification' => 'Reenviou a confirmação de e-mail',
        'panel_user.update' => 'Editou o responsável',
    ];

    public function key(): string
    {
        return 'registro';
    }

    public function label(): string
    {
        return 'Registro';
    }

    public function icon(): string
    {
        return 'ScrollText';
    }

    public function group(): string
    {
        return 'Sistema';
    }

    public function sort(): int
    {
        return 10;
    }

    public function render(Request $request): array
    {
        $logs = PlatformAuditLog::query()
            ->with(['admin', 'organization'])
            ->latest('id')
            ->paginate(50, ['*'], 'page', max(1, (int) $request->query('page', 1)));

        $rows = $logs->getCollection()->map(fn (PlatformAuditLog $log): array => [
            'id' => $log->id,
            'when' => $log->created_at->toIso8601String(),
            'admin' => $log->admin->name ?? '—',
            'organization' => $log->organization !== null
                ? ['label' => $log->organization->name, 'href' => 'x/organizacoes?record='.$log->organization->id]
                : null,
            'action' => self::LABELS[$log->action] ?? $log->action,
            'details' => $log->meta !== null ? json_encode($log->meta, JSON_UNESCAPED_UNICODE) : null,
            'ip' => $log->ip,
        ])->values()->all();

        return [
            'description' => 'Tudo o que o superadmin fez nas organizações.',
            'blocks' => [
                Ui::table(
                    [
                        Ui::column('when', 'Quando', 'datetime'),
                        Ui::column('admin', 'Quem'),
                        Ui::column('organization', 'Organização', 'link'),
                        Ui::column('action', 'Ação'),
                        Ui::column('details', 'Detalhes', 'text', ['muted' => true]),
                        Ui::column('ip', 'IP', 'text', ['muted' => true]),
                    ],
                    $rows,
                    ['empty' => 'Nada registrado ainda.', 'pagination' => Concerns::pagination($logs)],
                ),
            ],
        ];
    }
}
