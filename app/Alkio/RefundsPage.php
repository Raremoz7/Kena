<?php

namespace App\Alkio;

use Alkio\Panel\Pages\Page;
use Alkio\Panel\Pages\Ui;
use App\Models\Refund;
use App\Support\Money;
use Illuminate\Http\Request;

/** Estornos de todos os organizadores (inclui os que vieram de chargeback). */
class RefundsPage extends Page
{
    private const PER_PAGE = 25;

    private const STATUS_LABELS = [
        Refund::STATUS_PENDING => 'Pendente',
        Refund::STATUS_DONE => 'Concluído',
        Refund::STATUS_FAILED => 'Falhou',
    ];

    private const STATUS_TONES = [
        Refund::STATUS_PENDING => 'warn',
        Refund::STATUS_DONE => 'good',
        Refund::STATUS_FAILED => 'bad',
    ];

    public function key(): string
    {
        return 'estornos';
    }

    public function label(): string
    {
        return 'Estornos';
    }

    public function icon(): string
    {
        return 'Undo2';
    }

    public function group(): string
    {
        return 'Plataforma';
    }

    public function sort(): int
    {
        return 35;
    }

    public function render(Request $request): array
    {
        $status = (string) $request->query('status', '');
        $status = array_key_exists($status, self::STATUS_LABELS) ? $status : '';
        $organizationId = (int) $request->query('organizacao', 0) ?: null;
        $q = trim((string) $request->query('q', ''));

        $refunds = Refund::query()
            ->with(['order.organization', 'order.user'])
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->when($organizationId !== null, fn ($query) => $query->whereHas('order', fn ($o) => $o->where('organization_id', $organizationId)))
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->where('reason', 'like', "%{$q}%")
                ->orWhereHas('order', fn ($o) => $o->where('reference', 'like', "%{$q}%"))))
            ->latest('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', max(1, (int) $request->query('page', 1)));

        $rows = $refunds->getCollection()->map(fn (Refund $refund): array => [
            'id' => $refund->id,
            'created' => $refund->created_at?->toIso8601String(),
            'organization' => $refund->order?->organization !== null
                ? ['label' => $refund->order->organization->name, 'href' => 'x/organizacoes?record='.$refund->order->organization->id]
                : null,
            'order' => $refund->order?->reference,
            'buyer' => trim(($refund->order?->user->name ?? '').' · '.($refund->order?->user->email ?? ''), ' ·'),
            'amount' => Money::toReais($refund->amount_cents),
            'reason' => $refund->reason,
            'status' => $refund->status,
        ])->values()->all();

        return [
            'description' => 'Estornos de todos os organizadores, inclusive os causados por contestação da compra (chargeback). O estorno em si é feito pelo painel do organizador.',
            'filters' => [
                Ui::filter('status', 'Status', 'select', ['options' => [
                    ['value' => '', 'label' => 'Todos'],
                    ...collect(self::STATUS_LABELS)->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])->values()->all(),
                ]]),
                Ui::filter('organizacao', 'Organização', 'select', ['options' => Concerns::organizationOptions()]),
                Ui::filter('q', 'Buscar', 'search', ['placeholder' => 'Pedido ou motivo']),
            ],
            'blocks' => [
                Ui::table(
                    [
                        Ui::column('created', 'Data', 'datetime'),
                        Ui::column('organization', 'Organização', 'link'),
                        Ui::column('order', 'Pedido'),
                        Ui::column('buyer', 'Comprador', 'text', ['muted' => true]),
                        Ui::column('amount', 'Valor', 'money'),
                        Ui::column('reason', 'Motivo', 'text', ['muted' => true]),
                        Ui::column('status', 'Status', 'badge', ['labels' => self::STATUS_LABELS, 'tones' => self::STATUS_TONES]),
                    ],
                    $rows,
                    ['empty' => 'Nenhum estorno encontrado.', 'pagination' => Concerns::pagination($refunds)],
                ),
            ],
        ];
    }
}
