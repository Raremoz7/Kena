import { Link } from '@inertiajs/react';
import { useState } from 'react';
import { Icon } from '@/components/atoms/Icon';
import { Price } from '@/components/atoms/Price';
import { Card, Empty } from '@/components/organisms/OverviewInsights';

export interface PhotoOrderRow {
    id: number;
    reference: string;
    buyer: string;
    email: string;
    gallery: string;
    paidAt: string | null;
    total: number;
    photos: {
        id: number;
        filename: string;
        /** Sem endereço quando a foto saiu da galeria depois da compra. */
        thumb: string | null;
        preview: string | null;
    }[];
}

/** Quantas miniaturas cada compra mostra antes do "ver todas". */
const VISIBLE = 12;

const plural = (n: number) => `${n} ${n === 1 ? 'foto' : 'fotos'}`;

function Thumb({ photo }: { photo: PhotoOrderRow['photos'][number] }) {
    const [broken, setBroken] = useState(false);
    const frame =
        'block size-16 shrink-0 overflow-hidden rounded-sm border border-border bg-surface-2 sm:size-20';

    if (!photo.thumb || broken) {
        return (
            <span
                className={`${frame} flex items-center justify-center text-faint`}
                title={`${photo.filename} (fora da galeria)`}
            >
                <Icon name="image" size={20} />
                <span className="sr-only">{photo.filename}</span>
            </span>
        );
    }

    return (
        <a
            href={photo.preview ?? photo.thumb}
            target="_blank"
            rel="noreferrer"
            title={photo.filename}
            className={`${frame} focus-visible:ring-2 focus-visible:ring-accent focus-visible:outline-none`}
        >
            <img
                src={photo.thumb}
                alt={photo.filename}
                loading="lazy"
                onError={() => setBroken(true)}
                className="size-full object-cover transition-opacity hover:opacity-80"
            />
        </a>
    );
}

function OrderItem({ order }: { order: PhotoOrderRow }) {
    const [open, setOpen] = useState(false);
    const hidden = order.photos.length - VISIBLE;
    const shown = open ? order.photos : order.photos.slice(0, VISIBLE);

    return (
        <li className="py-4 first:pt-0 last:pb-0">
            <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-1">
                <div className="min-w-0">
                    <p className="truncate font-body text-sm font-semibold text-foreground">
                        {order.buyer || 'Comprador'}
                    </p>
                    <p className="truncate font-body text-xs text-muted-foreground">
                        {order.email}
                    </p>
                    <p className="mt-0.5 font-body text-xs text-faint">
                        {order.gallery}
                        {order.paidAt && <> · {order.paidAt}</>} ·{' '}
                        <span className="font-mono">{order.reference}</span>
                    </p>
                </div>
                <div className="text-right">
                    <Price value={order.total} className="text-base" />
                    <p className="font-body text-xs text-muted-foreground">
                        {plural(order.photos.length)}
                    </p>
                </div>
            </div>

            {order.photos.length > 0 && (
                <div className="mt-3 flex flex-wrap gap-2">
                    {shown.map((p) => (
                        <Thumb key={p.id} photo={p} />
                    ))}
                    {hidden > 0 && (
                        <button
                            type="button"
                            onClick={() => setOpen((v) => !v)}
                            aria-expanded={open}
                            className="flex size-16 shrink-0 items-center justify-center rounded-sm border border-border font-body text-xs font-semibold text-accent-text hover:bg-surface-2 sm:size-20"
                        >
                            {open ? 'Menos' : `+${hidden}`}
                        </button>
                    )}
                </div>
            )}
        </li>
    );
}

/** Aba "Fotos": cada compra paga com as fotos que o comprador levou. */
export function PhotoOrdersList({
    orders,
    total,
}: {
    orders: PhotoOrderRow[];
    total: number;
}) {
    return (
        <Card
            title="Compras de fotos"
            description={
                orders.length < total
                    ? `As ${orders.length} mais recentes de ${total} compra(s) paga(s).`
                    : 'Compras pagas, da mais recente para a mais antiga.'
            }
            className="md:col-span-2 xl:col-span-3"
        >
            {orders.length > 0 ? (
                <>
                    <ul className="divide-y divide-border">
                        {orders.map((o) => (
                            <OrderItem key={o.id} order={o} />
                        ))}
                    </ul>
                    {orders.length < total && (
                        <Link
                            href="/organizadores/pedidos"
                            className="mt-4 inline-flex min-h-9 items-center font-body text-xs font-semibold text-accent-text hover:underline"
                        >
                            Ver todos os pedidos
                        </Link>
                    )}
                </>
            ) : (
                <Empty>Nenhuma compra de fotos paga ainda.</Empty>
            )}
        </Card>
    );
}
