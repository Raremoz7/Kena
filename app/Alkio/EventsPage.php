<?php

namespace App\Alkio;

use Alkio\Panel\Pages\Page;
use Alkio\Panel\Pages\Ui;
use App\Models\Event;
use App\Models\EventSession;
use App\Models\Order;
use App\Models\Organization;
use App\Models\SessionSeat;
use App\Support\Money;
use Illuminate\Http\Request;

/** Eventos de todos os organizadores. */
class EventsPage extends Page
{
    private const PER_PAGE = 25;

    public function key(): string
    {
        return 'eventos';
    }

    public function label(): string
    {
        return 'Eventos';
    }

    public function icon(): string
    {
        return 'Ticket';
    }

    public function group(): string
    {
        return 'Plataforma';
    }

    public function sort(): int
    {
        return 20;
    }

    public function render(Request $request): array
    {
        $q = trim((string) $request->query('q', ''));
        $organizationId = (int) $request->query('organizacao', 0) ?: null;

        $events = Event::query()
            ->with(['organization', 'venue', 'sessions'])
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->where('title', 'like', "%{$q}%")
                ->orWhereIn('organization_id', Organization::query()->where('name', 'like', "%{$q}%")->select('id'))))
            ->when($organizationId !== null, fn ($query) => $query->where('organization_id', $organizationId))
            ->latest('id')
            ->paginate(self::PER_PAGE, ['*'], 'page', max(1, (int) $request->query('page', 1)));

        $sessionIds = $events->getCollection()->flatMap(fn (Event $e) => $e->sessions->pluck('id'));
        $capacity = SessionSeat::query()->whereIn('session_id', $sessionIds)->selectRaw('session_id, count(*) as total')->groupBy('session_id')->pluck('total', 'session_id');
        $sold = SessionSeat::query()->whereIn('session_id', $sessionIds)->where('status', SessionSeat::STATUS_SOLD)->selectRaw('session_id, count(*) as total')->groupBy('session_id')->pluck('total', 'session_id');
        $gross = Order::query()->where('status', Order::STATUS_PAID)->whereIn('session_id', $sessionIds)->selectRaw('session_id, sum(total_cents) as total')->groupBy('session_id')->pluck('total', 'session_id');

        $rows = $events->getCollection()->map(function (Event $event) use ($capacity, $sold, $gross): array {
            $ids = $event->sessions->pluck('id');
            $next = $event->sessions->first(fn (EventSession $s): bool => $s->starts_at->isFuture()) ?? $event->sessions->last();

            return [
                'id' => $event->id,
                'title' => ['label' => $event->title, 'href' => route('events.show', $event->slug)],
                'organization' => $event->organization !== null
                    ? ['label' => $event->organization->name, 'href' => 'x/organizacoes?record='.$event->organization->id]
                    : null,
                'status' => $event->status,
                'venue' => trim(($event->venue->name ?? '').', '.($event->venue->city ?? ''), ', '),
                'next' => $next?->starts_at->toIso8601String(),
                'sold' => (int) $ids->sum(fn ($id) => $sold[$id] ?? 0).' / '.(int) $ids->sum(fn ($id) => $capacity[$id] ?? 0),
                'gross' => Money::toReais((int) $ids->sum(fn ($id) => $gross[$id] ?? 0)),
            ];
        })->values()->all();

        return [
            'description' => 'Eventos de todos os organizadores.',
            'filters' => [
                Ui::filter('organizacao', 'Organização', 'select', ['options' => Concerns::organizationOptions()]),
                Ui::filter('q', 'Buscar', 'search', ['placeholder' => 'Evento ou organização']),
            ],
            'blocks' => [
                Ui::table(
                    [
                        Ui::column('title', 'Evento', 'link'),
                        Ui::column('organization', 'Organização', 'link'),
                        Ui::column('status', 'Status', 'badge', ['labels' => Concerns::EVENT_STATUS_LABELS, 'tones' => Concerns::EVENT_STATUS_TONES]),
                        Ui::column('venue', 'Local', 'text', ['muted' => true]),
                        Ui::column('next', 'Próxima sessão', 'datetime'),
                        Ui::column('sold', 'Vendidos', 'text', ['align' => 'right']),
                        Ui::column('gross', 'Vendido', 'money'),
                    ],
                    $rows,
                    ['empty' => 'Nenhum evento encontrado.', 'pagination' => Concerns::pagination($events)],
                ),
            ],
        ];
    }
}
