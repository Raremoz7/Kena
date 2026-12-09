import { Price } from '@/components/atoms/Price';
import {
    Card,
    CumulativeLine,
    Empty,
    ExpandableCard,
    formatDay,
    GroupedColumns,
    HBars,
    Metric,
    pctOf,
    Stat,
} from '@/components/organisms/OverviewInsights';
import type {
    OverviewInsightsData,
    Series,
} from '@/components/organisms/OverviewInsights';
import { PhotoOrdersList } from '@/components/organisms/PhotoOrdersList';
import type { PhotoOrderRow } from '@/components/organisms/PhotoOrdersList';

export interface PhotoInsightsData {
    kpis: {
        revenue: number;
        /** Parte da plataforma (interna), já incluída na receita. */
        platformFee: number;
        orders: number;
        photosSold: number;
        buyers: number;
        packageDiscount: number;
        galleries: number;
    };
    averages: { ticket: number; photosPerOrder: number };
    funnel: { unlocked: number; ordered: number; paid: number };
    payments: OverviewInsightsData['payments'];
    failures: OverviewInsightsData['failures'];
    revenueByDay: OverviewInsightsData['revenueByDay'];
    activity: {
        byHour: { hour: number; purchases: number }[];
        byDay: { date: string; purchases: number }[];
    };
    galleries: {
        id: number;
        title: string;
        orders: number;
        photos: number;
        amount: number;
    }[];
    /** Últimas compras pagas, cada uma com as fotos compradas. */
    recentOrders: PhotoOrderRow[];
}

const PURCHASES: Series<'purchases'>[] = [
    {
        key: 'purchases',
        label: 'Compras pagas',
        unit: 'compra(s)',
        bar: 'bg-accent',
    },
];

const brl = (v: number) =>
    v.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });

/** Aba "Fotos" da visão geral: o mesmo olhar dos ingressos, para as fotos. */
export function OverviewPhotoInsights({ data }: { data: PhotoInsightsData }) {
    const {
        kpis,
        averages,
        funnel,
        payments,
        failures,
        revenueByDay,
        activity,
        galleries,
        recentOrders,
    } = data;
    const paidTotal = payments.reduce((s, p) => s + p.orders, 0);
    const hasActivity = activity.byHour.some((h) => h.purchases > 0);
    const peak = activity.byHour.reduce(
        (best, h) => (h.purchases > best.purchases ? h : best),
        activity.byHour[0] ?? { hour: 0, purchases: 0 },
    );

    return (
        <>
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div className="col-span-2 lg:col-span-1">
                    <Metric
                        label="Receita com fotos"
                        value={<Price value={kpis.revenue} />}
                        hint={
                            kpis.platformFee > 0
                                ? `Pago pelos compradores. Inclui a taxa da plataforma: ${brl(kpis.platformFee)}.`
                                : 'Só pedidos de fotos pagos.'
                        }
                    />
                </div>
                <Metric
                    label="Fotos vendidas"
                    value={kpis.photosSold}
                    hint={`${kpis.galleries} galeria(s) publicada(s)`}
                />
                <Metric
                    label="Pedidos pagos"
                    value={kpis.orders}
                    hint={`${kpis.buyers} comprador(es)`}
                />
                <div className="col-span-2 lg:col-span-1">
                    <Metric
                        label="Desconto de pacote"
                        value={<Price value={kpis.packageDiscount} />}
                        hint="Economia dada pelas faixas de preço."
                    />
                </div>
            </div>

            <div className="mt-6 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                <PhotoOrdersList orders={recentOrders} total={kpis.orders} />

                <Card
                    title="Formas de pagamento"
                    description={`${paidTotal} compra(s) paga(s)`}
                >
                    {payments.length > 0 ? (
                        <HBars
                            rows={payments.map((p) => ({
                                key: p.method,
                                label: p.label,
                                value: p.orders,
                                display: (
                                    <>
                                        {p.orders} ·{' '}
                                        {pctOf(p.orders, paidTotal)}% ·{' '}
                                        <Price value={p.amount} />
                                    </>
                                ),
                            }))}
                        />
                    ) : (
                        <Empty>Nenhuma compra de fotos paga ainda.</Empty>
                    )}
                </Card>

                <Card
                    title="Ticket médio"
                    description="Pedidos de fotos com valor."
                >
                    <div className="grid grid-cols-2 gap-3">
                        <Stat
                            label="Por compra"
                            value={<Price value={averages.ticket} />}
                        />
                        <Stat
                            label="Fotos por compra"
                            value={averages.photosPerOrder.toLocaleString(
                                'pt-BR',
                                { maximumFractionDigits: 1 },
                            )}
                        />
                    </div>
                </Card>

                <Card
                    title="Funil de conversão"
                    description="Pessoas em cada etapa."
                >
                    {funnel.unlocked + funnel.ordered > 0 ? (
                        <>
                            <HBars
                                rows={[
                                    {
                                        key: 'u',
                                        label: 'Abriram galeria com código',
                                        value: funnel.unlocked,
                                        display: funnel.unlocked,
                                    },
                                    {
                                        key: 'o',
                                        label: 'Criaram pedido',
                                        value: funnel.ordered,
                                        display: `${funnel.ordered} · ${pctOf(funnel.ordered, funnel.unlocked)}%`,
                                    },
                                    {
                                        key: 'p',
                                        label: 'Pagaram',
                                        value: funnel.paid,
                                        display: `${funnel.paid} · ${pctOf(funnel.paid, funnel.unlocked)}%`,
                                    },
                                ]}
                            />
                            <p className="mt-3 font-body text-xs text-muted-foreground">
                                Galerias públicas não pedem código, então quem
                                compra nelas pode não aparecer na 1ª etapa.
                            </p>
                        </>
                    ) : (
                        <Empty>Sem movimento ainda.</Empty>
                    )}
                </Card>

                <Card
                    title="Recusas e Pix expirados"
                    description={
                        failures.people > 0
                            ? `${failures.recovered} de ${failures.people} pessoa(s) acabaram comprando fotos depois.`
                            : undefined
                    }
                >
                    <div className="grid grid-cols-2 gap-3">
                        <div>
                            <Stat
                                label="Cartões recusados"
                                value={failures.cardRejected}
                            />
                            <p className="tabular mt-0.5 font-body text-xs text-faint">
                                <Price value={failures.cardRejectedAmount} />
                            </p>
                        </div>
                        <div>
                            <Stat
                                label="Pix não pagos"
                                value={failures.pixExpired}
                            />
                            <p className="tabular mt-0.5 font-body text-xs text-faint">
                                <Price value={failures.pixExpiredAmount} />
                            </p>
                        </div>
                    </div>
                </Card>

                <Card
                    title="Galerias que mais venderam"
                    description="Por receita."
                    className="md:col-span-2"
                >
                    {galleries.length > 0 ? (
                        <HBars
                            rows={galleries.map((g) => ({
                                key: String(g.id),
                                label: g.title,
                                value: g.amount,
                                display: (
                                    <>
                                        <Price value={g.amount} /> · {g.photos}{' '}
                                        foto(s) · {g.orders} pedido(s)
                                    </>
                                ),
                            }))}
                        />
                    ) : (
                        <Empty>Nenhuma galeria vendeu ainda.</Empty>
                    )}
                </Card>

                <ExpandableCard
                    id="photos-revenue"
                    title="Receita acumulada"
                    description={
                        <>
                            <Price
                                value={revenueByDay.at(-1)?.cumulative ?? 0}
                            />{' '}
                            em {revenueByDay.length} dia(s) com venda
                        </>
                    }
                    className="md:col-span-2 xl:col-span-3"
                >
                    {(expanded) =>
                        revenueByDay.length > 0 ? (
                            <CumulativeLine
                                rows={revenueByDay}
                                expanded={expanded}
                            />
                        ) : (
                            <Empty>Nenhuma venda de fotos paga ainda.</Empty>
                        )
                    }
                </ExpandableCard>

                <ExpandableCard
                    id="photos-peaks"
                    title="Horários de pico"
                    description={
                        hasActivity && peak.purchases > 0
                            ? `Pico de compras de fotos às ${String(peak.hour).padStart(2, '0')}h (${peak.purchases}). Soma de todos os dias.`
                            : 'Por hora do dia, somando todos os dias.'
                    }
                    className="md:col-span-2 xl:col-span-3"
                >
                    {(expanded) =>
                        hasActivity ? (
                            <GroupedColumns
                                expanded={expanded}
                                series={PURCHASES}
                                ariaLabel="Compras de fotos pagas por hora do dia"
                                rows={activity.byHour.map((h) => ({
                                    key: String(h.hour),
                                    label: `${String(h.hour).padStart(2, '0')}h`,
                                    purchases: h.purchases,
                                }))}
                            />
                        ) : (
                            <Empty>Sem movimento ainda.</Empty>
                        )
                    }
                </ExpandableCard>

                <ExpandableCard
                    id="photos-days"
                    title="Compras por data"
                    description="Pedidos de fotos pagos, últimos dias com venda."
                    className="md:col-span-2 xl:col-span-3"
                >
                    {(expanded) =>
                        activity.byDay.length > 0 ? (
                            <GroupedColumns
                                expanded={expanded}
                                series={PURCHASES}
                                ariaLabel="Compras de fotos pagas por data"
                                rows={activity.byDay.map((d) => ({
                                    key: d.date,
                                    label: formatDay(d.date),
                                    purchases: d.purchases,
                                }))}
                            />
                        ) : (
                            <Empty>Sem movimento ainda.</Empty>
                        )
                    }
                </ExpandableCard>
            </div>
        </>
    );
}
