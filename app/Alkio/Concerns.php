<?php

namespace App\Alkio;

use App\Models\MercadoPagoAccount;
use App\Models\Organization;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

/** Pedaços comuns das páginas do Kena no Alkio. */
final class Concerns
{
    public const ORDER_STATUS_LABELS = [
        'pending' => 'Pendente',
        'paid' => 'Pago',
        'failed' => 'Recusado',
        'cancelled' => 'Cancelado',
        'refunded' => 'Estornado',
    ];

    public const ORDER_STATUS_TONES = [
        'pending' => 'warn',
        'paid' => 'good',
        'failed' => 'bad',
        'cancelled' => 'neutral',
        'refunded' => 'info',
    ];

    public const EVENT_STATUS_LABELS = [
        'draft' => 'Rascunho',
        'on_sale' => 'À venda',
        'sold_out' => 'Esgotado',
    ];

    public const EVENT_STATUS_TONES = [
        'draft' => 'neutral',
        'on_sale' => 'good',
        'sold_out' => 'info',
    ];

    public const PAYMENT_LABELS = [
        'ok' => 'Mercado Pago conectado',
        'expiring' => 'Renovação falhou',
        'reconnect' => 'Reconectar',
        'env' => 'Conta da plataforma',
        'none' => 'Sem conta',
    ];

    public const PAYMENT_TONES = [
        'ok' => 'good',
        'expiring' => 'warn',
        'reconnect' => 'bad',
        'env' => 'info',
        'none' => 'neutral',
    ];

    /**
     * @param  LengthAwarePaginator<int, mixed>  $paginator
     * @return array{page: int, lastPage: int, total: int}
     */
    public static function pagination(LengthAwarePaginator $paginator): array
    {
        return ['page' => $paginator->currentPage(), 'lastPage' => $paginator->lastPage(), 'total' => $paginator->total()];
    }

    /**
     * Status da conta de pagamento por organização:
     * ok | expiring (renovação falhou, ainda vale) | reconnect (parou) |
     * env (organização principal no token do servidor) | none.
     *
     * @return Collection<int, string>
     */
    public static function paymentStatuses(): Collection
    {
        /** @var Collection<int, string> $statuses */
        $statuses = MercadoPagoAccount::query()->whereNull('disconnected_at')->get()
            ->keyBy('organization_id')
            ->map(fn (MercadoPagoAccount $a): string => $a->isUsable() ? ($a->needsReconnect() ? 'expiring' : 'ok') : 'reconnect');

        return $statuses;
    }

    /** @param  Collection<int, string>  $statuses */
    public static function paymentStatus(Collection $statuses, int $organizationId): string
    {
        return $statuses->get($organizationId)
            ?? ($organizationId === Organization::DEFAULT_ID ? 'env' : 'none');
    }

    /** @return list<array{value: string, label: string}> */
    public static function organizationOptions(string $all = 'Todas'): array
    {
        return [
            ['value' => '', 'label' => $all],
            ...Organization::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Organization $o): array => ['value' => (string) $o->id, 'label' => $o->name])->all(),
        ];
    }
}
