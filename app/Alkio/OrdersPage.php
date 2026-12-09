<?php

namespace App\Alkio;

use Alkio\Panel\Pages\Page;
use Alkio\Panel\Pages\Ui;
use App\Models\Order;
use App\Models\User;
use App\Support\Money;
use Illuminate\Http\Request;

/** Pedidos de todos os organizadores (só leitura; estorno é no painel do organizador). */
class OrdersPage extends Page
{
    private const PER_PAGE = 25;

    public function key(): string
    {
        return 'pedidos';
    }

    public function label(): string
    {
        return 'Pedidos';
    }

    public function icon(): string
    {
        return 'Receipt';
    }

    public function group(): string
    {
        return 'Plataforma';
    }

    public function sort(): int
    {
        return 30;
    }

    public function render(Request $request): array
    {
        $q = trim((string) $request->query('q', ''));
        $digits = (string) preg_replace('/\D/', '', $q);
        $status = (string) $request->query('status', '');
        $status = array_key_exists($status, Concerns::ORDER_STATUS_LABELS) ? $status : '';
        $organizationId = (int) $request->query('organizacao', 0) ?: null;

        $orders = Order::query()
            ->with(['organization', 'user', 'session.event', 'photoGallery.event'])
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->where('reference', 'like', "%{$q}%")
                ->orWhereIn('user_id', User::query()
                    ->where('email', 'like', "%{$q}%")
                    ->orWhere('name', 'like', "%{$q}%")
                    ->when(strlen($digits) >= 6, fn ($u) => $u->orWhere('cpf', 'like', "%{$digits}%"))
                    ->select('id'))))
            ->when($status !== '', fn ($query) => $query->where('status', $status))
            ->when($organizationId !== null, fn ($query) => $query->where('organization_id', $organizationId))
            ->latest('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', max(1, (int) $request->query('page', 1)));

        $rows = $orders->getCollection()->map(fn (Order $order): array => [
            'id' => $order->id,
            'reference' => $order->reference,
            'created' => $order->created_at?->toIso8601String(),
            'kind' => $order->isPhotos() ? 'Fotos' : 'Ingressos',
            'organization' => $order->organization !== null
                ? ['label' => $order->organization->name, 'href' => 'x/organizacoes?record='.$order->organization->id]
                : null,
            'event' => $order->event()?->title,
            'buyer' => trim(($order->user->name ?? '').' · '.($order->user->email ?? ''), ' ·'),
            'status' => $order->status,
            'total' => Money::toReais($order->total_cents),
            'fee' => Money::toReais($order->fee_cents),
        ])->values()->all();

        return [
            'description' => 'Pedidos de todos os organizadores. Estornos são feitos pelo painel do organizador.',
            'filters' => [
                Ui::filter('status', 'Status', 'select', ['options' => [
                    ['value' => '', 'label' => 'Todos'],
                    ...collect(Concerns::ORDER_STATUS_LABELS)->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])->values()->all(),
                ]]),
                Ui::filter('organizacao', 'Organização', 'select', ['options' => Concerns::organizationOptions()]),
                Ui::filter('q', 'Buscar', 'search', ['placeholder' => 'Código, comprador ou CPF']),
            ],
            'blocks' => [
                Ui::table(
                    [
                        Ui::column('reference', 'Pedido'),
                        Ui::column('created', 'Data', 'datetime'),
                        Ui::column('organization', 'Organização', 'link'),
                        Ui::column('event', 'Evento'),
                        Ui::column('kind', 'Tipo', 'text', ['muted' => true]),
                        Ui::column('buyer', 'Comprador', 'text', ['muted' => true]),
                        Ui::column('status', 'Status', 'badge', ['labels' => Concerns::ORDER_STATUS_LABELS, 'tones' => Concerns::ORDER_STATUS_TONES]),
                        Ui::column('total', 'Total', 'money'),
                        Ui::column('fee', 'Taxa', 'money'),
                    ],
                    $rows,
                    ['empty' => 'Nenhum pedido encontrado.', 'pagination' => Concerns::pagination($orders)],
                ),
            ],
        ];
    }
}
