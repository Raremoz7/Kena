import { Price } from '@/components/atoms/Price';
import {
    Card,
    Columns,
    CumulativeLine,
    Empty,
    ExpandableCard,
    formatDay,
    GroupedColumns,
    HBars,
    Metric,
    pctOf,
} from '@/components/organisms/OverviewInsights';
import type {
    OverviewInsightsData,
    Series,
} from '@/components/organisms/OverviewInsights';

export interface GeneralInsightsData {
    kpis: {
        revenue: number;
        ticketsRevenue: number;
        photosRevenue: number;
        /** Parte da plataforma (interna), já incluída na receita. */
        platformFee: number;
        orders: number;
        ticketOrders: number;
        photoOrders: number;
        buyers: number;
    };
    payments: OverviewInsightsData['payments'];
    revenueByDay: {
        date: string;
        amount: number;
        tickets: number;
        photos: number;
        cumulative: number;
    }[];
    activity: {
        byHour: { hour: number; tickets: number; photos: number }[];
        byDay: { date: string; tickets: number; photos: number }[];
    };
    signups: { date: string; count: number }[];
}

const KINDS: Series<'tickets' | 'photos'>[] = [
    {
        key: 'tickets',
        label: 'Ingressos',
        unit: 'compra(s) de ingresso',
        bar: 'bg-accent',
    },
    {
        key: 'photos',
        label: 'Fotos',
        unit: 'compra(s) de fotos',
        bar: 'bg-info',
    },
];

const brl = (v: number) =>
    v.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });

/** Divisão da receita entre ingressos e fotos numa barra só. */
function RevenueSplit({
    tickets,
    photos,
}: {
    tickets: number;
    photos: number;
}) {
    const total = tickets + photos;
    const t = total > 0 ? (tickets / total) * 100 : 0;

    return (
        <>
            <div
                className="mt-2 flex h-1.5 overflow-hidden rounded-full bg-surface-2"
                role="img"
                aria-label={`Ingressos ${pctOf(tickets, total)}%, fotos ${pctOf(photos, total)}%`}
            >
                <div className="h-full bg-accent" style={{ width: `${t}%` }} />
                <div
                    className="h-full bg-info"
                    style={{ width: `${total > 0 ? 100 - t : 0}%` }}
                />
            </div>
            <p className="mt-1.5 flex flex-wrap gap-x-3 font-body text-xs text-muted-foreground">
                <span className="inline-flex items-center gap-1">
                    <span className="size-2 rounded-sm bg-accent" />
                    Ingressos {brl(tickets)}
                </span>
                <span className="inline-flex items-center gap-1">
                    <span className="size-2 rounded-sm bg-info" />
                    Fotos {brl(photos)}
                </span>
            </p>
        </>
    );
}

/** Aba "Geral": ingressos e fotos somados, com a divisão entre os dois. */
export function OverviewGeneralInsights({
    data,
}: {
    data: GeneralInsightsData;
}) {
    const { kpis, payments, revenueByDay, activity, signups } = data;
    const paidTotal = payments.reduce((s, p) => s + p.orders, 0);
    const hasActivity = activity.byHour.some((h) => h.tickets + h.photos > 0);
    const peak = activity.byHour.reduce(
        (best, h) =>
            h.tickets + h.photos > best.tickets + best.photos ? h : best,
        activity.byHour[0] ?? { hour: 0, tickets: 0, photos: 0 },
    );

    return (
        <>
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <div className="col-span-2">
                    <Metric
                        label="Receita total"
                        value={<Price value={kpis.revenue} />}
                        hint={
                            kpis.platformFee > 0
                                ? `Ingressos + fotos pagos (cortesias não contam). Inclui a taxa da plataforma: ${brl(kpis.platformFee)}.`
                                : 'Ingressos + fotos pagos (cortesias não contam).'
                        }
                    >
                        <RevenueSplit
                            tickets={kpis.ticketsRevenue}
                            photos={kpis.photosRevenue}
                        />
                    </Metric>
                </div>
                <Metric
                    label="Pedidos pagos"
                    value={kpis.orders}
                    hint={`${kpis.ticketOrders} de ingresso · ${kpis.photoOrders} de fotos`}
                />
                <Metric
                    label="Compradores"
                    value={kpis.buyers}
                    hint="Pessoas com ao menos um pedido pago."
                />
            </div>

            <div className="mt-6 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
                <Card
                    title="Formas de pagamento"
                    description={`${paidTotal} compra(s) paga(s), ingressos e fotos`}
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
                        <Empty>Nenhuma compra paga ainda.</Empty>
                    )}
                </Card>

                <ExpandableCard
                    id="general-revenue"
                    title="Receita acumulada"
                    description={
                        <>
                            <Price
                                value={revenueByDay.at(-1)?.cumulative ?? 0}
                            />{' '}
                            em {revenueByDay.length} dia(s) com venda
                        </>
                    }
                    className="md:col-span-1 xl:col-span-2"
                >
                    {(expanded) =>
                        revenueByDay.length > 0 ? (
                            <CumulativeLine
                                rows={revenueByDay}
                                expanded={expanded}
                                detail={(r) =>
                                    `ingr. ${brl(r.tickets)} · fotos ${brl(r.photos)}`
                                }
                            />
                        ) : (
                            <Empty>Nenhuma venda paga ainda.</Empty>
                        )
                    }
                </ExpandableCard>

                <ExpandableCard
                    id="general-peaks"
                    title="Horários de pico"
                    description={
                        hasActivity
                            ? `Pico de compras às ${String(peak.hour).padStart(2, '0')}h (${peak.tickets + peak.photos}). Soma de todos os dias.`
                            : 'Por hora do dia, somando todos os dias.'
                    }
                    className="md:col-span-2 xl:col-span-3"
                >
                    {(expanded) =>
                        hasActivity ? (
                            <GroupedColumns
                                expanded={expanded}
                                series={KINDS}
                                ariaLabel="Compras pagas de ingressos e de fotos por hora do dia"
                                rows={activity.byHour.map((h) => ({
                                    key: String(h.hour),
                                    label: `${String(h.hour).padStart(2, '0')}h`,
                                    tickets: h.tickets,
                                    photos: h.photos,
                                }))}
                            />
                        ) : (
                            <Empty>Sem movimento ainda.</Empty>
                        )
                    }
                </ExpandableCard>

                <ExpandableCard
                    id="general-days"
                    title="Compras por data"
                    description="Ingressos x fotos pagos, últimos dias com venda."
                    className="md:col-span-2"
                >
                    {(expanded) =>
                        activity.byDay.length > 0 ? (
                            <GroupedColumns
                                expanded={expanded}
                                series={KINDS}
                                ariaLabel="Compras pagas de ingressos e de fotos por data"
                                rows={activity.byDay.map((d) => ({
                                    key: d.date,
                                    label: formatDay(d.date),
                                    tickets: d.tickets,
                                    photos: d.photos,
                                }))}
                            />
                        ) : (
                            <Empty>Sem movimento ainda.</Empty>
                        )
                    }
                </ExpandableCard>

                <ExpandableCard
                    id="signups"
                    title="Novos cadastros"
                    description={`${signups.reduce((s, d) => s + d.count, 0)} conta(s) nos últimos dias com cadastro`}
                >
                    {(expanded) =>
                        signups.length > 0 ? (
                            <Columns
                                expanded={expanded}
                                rows={signups.map((d) => ({
                                    key: d.date,
                                    label: formatDay(d.date),
                                    value: d.count,
                                }))}
                            />
                        ) : (
                            <Empty>Nenhum cadastro ainda.</Empty>
                        )
                    }
                </ExpandableCard>
            </div>
        </>
    );
}
