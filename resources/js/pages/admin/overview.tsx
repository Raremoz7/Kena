import { Head, Link, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { Icon } from '@/components/atoms/Icon';
import type { IconName } from '@/components/atoms/Icon';
import { Price } from '@/components/atoms/Price';
import { AdminPage, PageHeader } from '@/components/molecules/PageHeader';
import { AdminEventsTable } from '@/components/organisms/AdminEventsTable';
import type { EventRow } from '@/components/organisms/AdminEventsTable';
import { OverviewGeneralInsights } from '@/components/organisms/OverviewGeneralInsights';
import type { GeneralInsightsData } from '@/components/organisms/OverviewGeneralInsights';
import {
    Metric,
    OverviewInsights,
} from '@/components/organisms/OverviewInsights';
import type { OverviewInsightsData } from '@/components/organisms/OverviewInsights';
import { OverviewPhotoInsights } from '@/components/organisms/OverviewPhotoInsights';
import type { PhotoInsightsData } from '@/components/organisms/OverviewPhotoInsights';
import { cn } from '@/lib/utils';

interface Kpis {
    events: number;
    sessions: number;
    capacity: number;
    sold: number;
    available: number;
    occupancy: number;
    revenue: number;
    /** Parte da plataforma (interna), já incluída na receita. */
    platformFee: number;
}

interface OnboardingStep {
    key: string;
    label: string;
    done: boolean;
    href: string;
}

const TABS = [
    { key: 'geral', label: 'Geral' },
    { key: 'ingressos', label: 'Ingressos' },
    { key: 'fotos', label: 'Fotos' },
] as const;

type TabKey = (typeof TABS)[number]['key'];

/**
 * Aba aberta vem de ?aba= (link compartilhável; sobrevive ao recarregar).
 * Lê da URL da página do Inertia, que existe também no SSR.
 */
function tabFromUrl(pageUrl: string): TabKey {
    const query = pageUrl.split('?')[1] ?? '';
    const aba = new URLSearchParams(query).get('aba');

    return TABS.some((t) => t.key === aba) ? (aba as TabKey) : 'geral';
}

function useTab(): [TabKey, (tab: TabKey) => void] {
    const pageUrl = usePage().url;
    const [tab, setTab] = useState<TabKey>(() => tabFromUrl(pageUrl));

    const change = (next: TabKey) => {
        setTab(next);

        const url = new URL(window.location.href);

        if (next === 'geral') {
            url.searchParams.delete('aba');
        } else {
            url.searchParams.set('aba', next);
        }

        // Só troca a URL; os dados das três abas já vieram na página.
        window.history.replaceState(window.history.state, '', url);
    };

    return [tab, change];
}

function OverviewTabs({
    current,
    onChange,
}: {
    current: TabKey;
    onChange: (tab: TabKey) => void;
}) {
    return (
        <div
            role="tablist"
            aria-label="Estatísticas"
            className="mb-6 flex gap-6 border-b border-border"
        >
            {TABS.map((t) => {
                const active = t.key === current;

                return (
                    <button
                        key={t.key}
                        type="button"
                        role="tab"
                        id={`tab-${t.key}`}
                        aria-selected={active}
                        aria-controls={`painel-${t.key}`}
                        onClick={() => onChange(t.key)}
                        className={cn(
                            '-mb-px inline-flex border-b-2 pb-3 font-body text-sm font-semibold transition-colors',
                            active
                                ? 'border-accent text-foreground'
                                : 'border-transparent text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {t.label}
                    </button>
                );
            })}
        </div>
    );
}

const shortcuts: { label: string; href: string; icon: IconName }[] = [
    { label: 'Novo evento', href: '/organizadores/eventos/novo', icon: 'plus' },
    { label: 'Check-in', href: '/organizadores/checkin', icon: 'qr' },
    { label: 'Cupons', href: '/organizadores/cupons', icon: 'tag' },
    { label: 'Cortesias', href: '/organizadores/cortesias', icon: 'gift' },
];

/** Primeiros passos do organizador novo: some quando tudo estiver feito. */
function Onboarding({ steps }: { steps: OnboardingStep[] }) {
    return (
        <section className="mb-6 rounded-card border border-accent/40 bg-surface p-4 sm:p-6">
            <h2 className="font-display text-display-sm text-foreground uppercase">
                Primeiros passos
            </h2>
            <p className="mt-1 font-body text-sm text-muted-foreground">
                Siga as etapas para começar a vender ingressos.
            </p>
            <ol className="mt-4 flex flex-col gap-2">
                {steps.map((step, i) => (
                    <li key={step.key}>
                        <Link
                            href={step.href}
                            className="flex items-center gap-3 rounded-btn px-2 py-1.5 font-body text-sm hover:bg-surface-2"
                        >
                            <span
                                className={`flex size-6 shrink-0 items-center justify-center rounded-full text-xs ${
                                    step.done
                                        ? 'bg-success text-white'
                                        : 'border border-border text-faint'
                                }`}
                            >
                                {step.done ? (
                                    <Icon name="check" size={12} />
                                ) : (
                                    i + 1
                                )}
                            </span>
                            <span
                                className={
                                    step.done
                                        ? 'text-muted-foreground line-through'
                                        : 'text-foreground'
                                }
                            >
                                {step.label}
                            </span>
                        </Link>
                    </li>
                ))}
            </ol>
        </section>
    );
}

export default function Overview({
    kpis,
    events,
    insights,
    photoInsights,
    generalInsights,
    onboarding = null,
}: {
    kpis: Kpis;
    events: EventRow[];
    insights?: OverviewInsightsData;
    photoInsights?: PhotoInsightsData;
    generalInsights?: GeneralInsightsData;
    onboarding?: OnboardingStep[] | null;
}) {
    const [tab, setTab] = useTab();
    const occupancy = Math.min(100, Math.max(0, kpis.occupancy));
    const organizationName = usePage().props.auth?.panelUser?.organizationName;

    return (
        <>
            <Head title="Painel — Visão geral" />
            <AdminPage>
                <PageHeader
                    title="Visão geral"
                    description={
                        organizationName
                            ? `Resumo de vendas e eventos de ${organizationName}.`
                            : 'Resumo de vendas e eventos.'
                    }
                />

                {onboarding && <Onboarding steps={onboarding} />}

                <OverviewTabs current={tab} onChange={setTab} />

                <div
                    role="tabpanel"
                    id={`painel-${tab}`}
                    aria-labelledby={`tab-${tab}`}
                >
                    {tab === 'geral' && generalInsights && (
                        <OverviewGeneralInsights data={generalInsights} />
                    )}

                    {tab === 'fotos' && photoInsights && (
                        <OverviewPhotoInsights data={photoInsights} />
                    )}

                    {tab === 'ingressos' && (
                        <>
                            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                                <div className="col-span-2 lg:col-span-1">
                                    <Metric
                                        label="Receita com ingressos"
                                        value={<Price value={kpis.revenue} />}
                                        hint={
                                            kpis.platformFee > 0
                                                ? `Pago pelos compradores (cortesias não contam). Inclui a taxa da plataforma: ${kpis.platformFee.toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' })}.`
                                                : 'Só o que foi pago (cortesias não contam)'
                                        }
                                    />
                                </div>
                                <Metric label="Vendidos" value={kpis.sold}>
                                    <div
                                        className="mt-2 h-1.5 overflow-hidden rounded-full bg-surface-2"
                                        role="meter"
                                        aria-label="Ocupação"
                                        aria-valuemin={0}
                                        aria-valuemax={100}
                                        aria-valuenow={occupancy}
                                    >
                                        <div
                                            className="h-full rounded-full bg-accent"
                                            style={{ width: `${occupancy}%` }}
                                        />
                                    </div>
                                    <p className="mt-1.5 font-body text-xs text-muted-foreground">
                                        {kpis.occupancy}% de ocupação
                                    </p>
                                </Metric>
                                <Metric
                                    label="Disponíveis"
                                    value={kpis.available}
                                />
                                <div className="col-span-2 lg:col-span-1">
                                    <Metric
                                        label="Capacidade"
                                        value={kpis.capacity}
                                        hint={`${kpis.events} evento(s) · ${kpis.sessions} sessão(ões)`}
                                    />
                                </div>
                            </div>

                            {insights && <OverviewInsights data={insights} />}
                        </>
                    )}
                </div>

                <nav
                    aria-label="Atalhos"
                    className="mt-6 grid grid-cols-4 gap-2 md:hidden"
                >
                    {shortcuts.map((s) => (
                        <Link
                            key={s.href}
                            href={s.href}
                            className="flex flex-col items-center gap-1.5 rounded-card border border-border bg-surface px-1 py-3 text-center font-body text-[11px] leading-tight font-medium text-foreground transition-transform active:scale-95"
                        >
                            <span className="flex size-9 items-center justify-center rounded-full bg-accent/10 text-accent-text">
                                <Icon name={s.icon} size={20} />
                            </span>
                            {s.label}
                        </Link>
                    ))}
                </nav>

                <section className="mt-8 sm:mt-10">
                    <div className="flex items-center justify-between">
                        <h2 className="kicker text-faint">Eventos</h2>
                        <Link
                            href="/organizadores/eventos"
                            className="inline-flex min-h-9 items-center font-body text-xs font-semibold text-accent-text hover:underline"
                        >
                            Ver todos
                        </Link>
                    </div>
                    <div className="mt-2">
                        <AdminEventsTable events={events} />
                    </div>
                </section>
            </AdminPage>
        </>
    );
}
