<?php

namespace App\Alkio;

use Alkio\Panel\Pages\Page;
use Alkio\Panel\Pages\Ui;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Refund;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;

/** Início do superadmin: vendas e taxas de todos os organizadores. */
class OverviewPage extends Page
{
    public const PERIODS = ['7d' => 'Últimos 7 dias', '30d' => 'Últimos 30 dias', '90d' => 'Últimos 90 dias', '12m' => 'Últimos 12 meses', 'all' => 'Tudo'];

    public function key(): string
    {
        return 'visao-geral';
    }

    public function label(): string
    {
        return 'Visão geral';
    }

    public function icon(): string
    {
        return 'LayoutDashboard';
    }

    public function group(): string
    {
        return 'Plataforma';
    }

    public function sort(): int
    {
        return 0;
    }

    public function render(Request $request): array
    {
        $period = (string) $request->query('periodo', '30d');
        if (! array_key_exists($period, self::PERIODS)) {
            $period = '30d';
        }
        $since = self::since($period);

        $paid = Order::query()
            ->where('status', Order::STATUS_PAID)
            ->when($since !== null, fn ($q) => $q->where('paid_at', '>=', $since));

        $totals = (clone $paid)->toBase()->selectRaw('count(*) as orders, coalesce(sum(total_cents), 0) as gross, coalesce(sum(fee_cents), 0) as fees')->first();
        $refunded = (int) Refund::query()
            ->where('status', Refund::STATUS_DONE)
            ->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since))
            ->sum('amount_cents');

        $names = Organization::query()->pluck('name', 'id');
        $active = Organization::query()->where('status', Organization::STATUS_ACTIVE)->count();
        $byOrganization = (clone $paid)
            ->toBase()
            ->selectRaw('organization_id, count(*) as orders, sum(total_cents) as gross, sum(fee_cents) as fees')
            ->groupBy('organization_id')
            ->orderByDesc('gross')
            ->get()
            ->map(fn ($row): array => [
                'id' => (int) $row->organization_id,
                'name' => ['label' => (string) ($names[$row->organization_id] ?? '—'), 'href' => 'x/organizacoes?record='.(int) $row->organization_id],
                'orders' => (int) $row->orders,
                'gross' => Money::toReais((int) $row->gross),
                'fees' => Money::toReais((int) $row->fees),
            ])
            ->values()
            ->all();

        $orders = (int) ($totals->orders ?? 0);

        return [
            'description' => 'Vendas e taxas de todos os organizadores.',
            'filters' => [
                Ui::filter('periodo', 'Período', 'select', [
                    'value' => '30d',
                    'options' => collect(self::PERIODS)->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])->values()->all(),
                ]),
            ],
            'blocks' => [
                Ui::stats([
                    Ui::stat('Vendido', Money::toReais((int) ($totals->gross ?? 0)), 'money', "{$orders} pedidos pagos", 'good', 'Wallet'),
                    Ui::stat('Taxas da Kena', Money::toReais((int) ($totals->fees ?? 0)), 'money', 'receita da plataforma', 'info', 'CreditCard'),
                    Ui::stat('Estornado', Money::toReais($refunded), 'money', null, 'warn', 'Undo2'),
                    Ui::stat('Organizações ativas', $active, 'number', 'de '.$names->count().' cadastradas', 'neutral', 'Building2'),
                ]),
                Ui::columns(
                    [Ui::bars('Vendido por mês (12 meses)', $this->months(), 'money')],
                    [Ui::table(
                        [
                            Ui::column('name', 'Organização', 'link'),
                            Ui::column('orders', 'Pedidos', 'number'),
                            Ui::column('gross', 'Vendido', 'money'),
                            Ui::column('fees', 'Taxas', 'money'),
                        ],
                        $byOrganization,
                        ['title' => 'Por organização', 'empty' => 'Nenhuma venda no período.'],
                    )],
                ),
            ],
        ];
    }

    private static function since(string $period): ?CarbonInterface
    {
        return match ($period) {
            '7d' => now()->subDays(7),
            '90d' => now()->subDays(90),
            '12m' => now()->subMonths(12),
            'all' => null,
            default => now()->subDays(30),
        };
    }

    /**
     * Últimos 12 meses (vendido), agrupados em PHP para funcionar igual em
     * SQLite e MySQL.
     *
     * @return list<array{label: string, value: float}>
     */
    private function months(): array
    {
        $start = now()->startOfMonth()->subMonths(11);
        $buckets = [];
        for ($i = 0; $i < 12; $i++) {
            $m = $start->copy()->addMonths($i);
            $buckets[$m->format('Y-m')] = ['label' => $m->translatedFormat('M/y'), 'cents' => 0];
        }

        Order::query()
            ->where('status', Order::STATUS_PAID)
            ->where('paid_at', '>=', $start)
            ->select(['id', 'paid_at', 'total_cents'])
            ->lazyById(1000)
            ->each(function (Order $order) use (&$buckets): void {
                $key = $order->paid_at?->format('Y-m');
                if ($key !== null && isset($buckets[$key])) {
                    $buckets[$key]['cents'] += $order->total_cents;
                }
            });

        return array_values(array_map(fn (array $b): array => [
            'label' => $b['label'],
            'value' => Money::toReais((int) $b['cents']),
        ], $buckets));
    }
}
