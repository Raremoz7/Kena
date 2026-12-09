import { Head, InfiniteScroll, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { Badge } from '@/components/atoms/Badge';
import type { BadgeProps } from '@/components/atoms/Badge';
import { Button } from '@/components/atoms/Button';
import { Icon } from '@/components/atoms/Icon';
import { Input } from '@/components/atoms/Input';
import { Price } from '@/components/atoms/Price';
import { Tag } from '@/components/atoms/Tag';
import { cn } from '@/lib/utils';
import type { EventStatus, VenueInfo } from '@/lib/veludo/types';

export interface ListedEvent {
    id: number;
    slug: string;
    title: string;
    kicker: string;
    status: EventStatus;
    ended: boolean;
    venue: VenueInfo;
    dateLabel: string;
    timeLabel: string;
    bannerImage?: string;
    bannerThumb?: string;
    bannerSrcSet?: string;
    priceFrom: number;
}

/** Espelha as proporções do EventCard para o grid não pular ao carregar a página seguinte. */
function EventCardSkeleton() {
    return (
        <div
            className="overflow-hidden rounded-card border border-border bg-surface"
            aria-hidden="true"
        >
            <div className="h-40 animate-pulse bg-surface-2" />
            <div className="p-5">
                <span className="block h-2.5 w-20 animate-pulse rounded-full bg-surface-2" />
                <span className="mt-2 block h-5 w-3/4 animate-pulse rounded-full bg-surface-2" />
                <span className="mt-3 block h-3 w-2/3 animate-pulse rounded-full bg-surface-2" />
                <span className="mt-1.5 block h-3 w-1/2 animate-pulse rounded-full bg-surface-2" />
                <div className="mt-4 flex items-center justify-between border-t border-border pt-4">
                    <span className="h-3 w-16 animate-pulse rounded-full bg-surface-2" />
                    <span className="h-4 w-14 animate-pulse rounded-full bg-surface-2" />
                </div>
            </div>
        </div>
    );
}

export function EventCard({
    event,
    priority = false,
    lcp = false,
}: {
    event: ListedEvent;
    /** Carrega sem lazy (cards acima da dobra no desktop). */
    priority?: boolean;
    /** Só o primeiro card: no mobile ele é o LCP e não deve disputar banda com os outros. */
    lcp?: boolean;
}) {
    const soldOut = event.status.tone === 'danger';
    const ended = event.ended;

    return (
        <Link
            href={`/e/${event.slug}`}
            className={cn(
                'group block overflow-hidden rounded-card border border-border bg-surface transition-colors hover:border-accent/50',
            )}
        >
            {/* Na lista, o banner é só a foto: o degradê fica no topo da página do evento. */}
            <div className="relative h-40 overflow-hidden bg-surface-2">
                {event.bannerImage && (
                    <img
                        src={event.bannerThumb ?? event.bannerImage}
                        srcSet={event.bannerSrcSet}
                        sizes="(min-width: 1152px) 368px, (min-width: 640px) calc(50vw - 2.25rem), calc(100vw - 2rem)"
                        width={480}
                        height={160}
                        loading={priority ? 'eager' : 'lazy'}
                        fetchPriority={lcp ? 'high' : 'auto'}
                        decoding="async"
                        alt=""
                        aria-hidden="true"
                        className={cn(
                            'absolute inset-0 size-full object-cover transition-transform duration-500 group-hover:scale-105',
                            ended && 'opacity-60 grayscale',
                        )}
                    />
                )}
                <span className="absolute top-4 left-4">
                    <Badge tone={event.status.tone as BadgeProps['tone']}>
                        {event.status.label}
                    </Badge>
                </span>
            </div>
            <div className="p-5">
                <Tag>{event.kicker}</Tag>
                <h2 className="mt-1.5 font-display text-display-sm text-foreground uppercase">
                    {event.title}
                </h2>
                <p className="mt-2 flex items-center gap-1.5 font-body text-sm text-muted-foreground">
                    <Icon name="calendar" size={15} />
                    {event.dateLabel} · {event.timeLabel}
                </p>
                <p className="flex items-center gap-1.5 font-body text-sm text-muted-foreground">
                    <Icon name="map-pin" size={15} />
                    {event.venue.name}
                </p>
                <div className="mt-4 flex items-center justify-between border-t border-border pt-4">
                    <span className="font-body text-xs text-faint">
                        {ended
                            ? 'Evento realizado'
                            : soldOut
                              ? 'Esgotado'
                              : 'a partir de'}
                    </span>
                    {!soldOut && !ended && (
                        <Price
                            value={event.priceFrom}
                            className="text-lg text-foreground"
                        />
                    )}
                </div>
            </div>
        </Link>
    );
}

/** Paginator do Laravel; o <InfiniteScroll> concatena em `events.data`. */
interface EventsPaginator {
    data: ListedEvent[];
}

export default function EventsPage({
    events,
    q = '',
}: {
    events: EventsPaginator;
    q?: string;
}) {
    const [term, setTerm] = useState(q);

    function search(e: FormEvent) {
        e.preventDefault();
        router.get('/eventos', term.trim() ? { q: term.trim() } : {}, {
            preserveState: true,
            preserveScroll: true,
        });
    }

    return (
        <>
            <Head title="Eventos" />
            <div className="mx-auto max-w-6xl px-4 py-10 sm:px-6 sm:py-12">
                <Tag>Em cartaz</Tag>
                <h1 className="mt-2 font-display text-display-lg text-foreground uppercase">
                    Eventos
                </h1>
                <p className="mt-1 font-body text-sm text-muted-foreground">
                    Teatro, concertos e espetáculos com assento marcado.
                </p>

                <form onSubmit={search} className="mt-6 flex max-w-md gap-2">
                    <div className="relative flex-1">
                        <Icon
                            name="search"
                            size={16}
                            className="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-faint"
                        />
                        <Input
                            value={term}
                            onChange={(e) => setTerm(e.target.value)}
                            placeholder="Buscar por evento ou cidade"
                            aria-label="Buscar eventos"
                            className="pl-9"
                        />
                    </div>
                    <Button type="submit" variant="secondary">
                        Buscar
                    </Button>
                </form>

                {events.data.length === 0 ? (
                    <div className="mt-10 rounded-card border border-border bg-surface px-6 py-12 text-center">
                        <p className="font-body text-sm text-muted-foreground">
                            {q
                                ? `Nenhum evento para “${q}”.`
                                : 'Nenhum evento em cartaz no momento.'}
                        </p>
                        {q && (
                            <Link
                                href="/eventos"
                                className="mt-2 inline-block font-body text-sm text-accent-text hover:underline"
                            >
                                Limpar busca
                            </Link>
                        )}
                    </div>
                ) : (
                    <InfiniteScroll
                        data="events"
                        className="mt-8 grid gap-5 sm:grid-cols-2 lg:grid-cols-3"
                        loading={<EventCardSkeleton />}
                    >
                        {events.data.map((e, i) => (
                            <EventCard
                                key={e.id}
                                event={e}
                                priority={i < 3}
                                lcp={i === 0}
                            />
                        ))}
                    </InfiniteScroll>
                )}
            </div>
        </>
    );
}
