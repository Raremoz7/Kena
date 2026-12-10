import { Head, Link, useForm } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/components/atoms/Button';
import { Icon } from '@/components/atoms/Icon';
import type { IconName } from '@/components/atoms/Icon';
import { Input } from '@/components/atoms/Input';
import { Select } from '@/components/atoms/Select';
import { Textarea } from '@/components/atoms/Textarea';
import { FormActions } from '@/components/molecules/FormActions';
import { FormField } from '@/components/molecules/FormField';
import { FormColumns, FormSection } from '@/components/molecules/FormSection';
import { AdminPage, PageHeader } from '@/components/molecules/PageHeader';
import { bannerGradient } from '@/lib/veludo/banner';

interface Venue {
    id: number;
    name: string;
    city: string;
    seats: number;
}
interface SessionField {
    id?: number;
    starts_at: string;
    doors_at: string;
}
interface EventData {
    id: number;
    venue_id: number;
    title: string;
    kicker: string;
    description: string;
    status: string;
    duration_label: string | null;
    banner_from: string;
    banner_to: string;
    banner_from_opacity: number;
    banner_to_opacity: number;
    banner_image: string | null;
    sector_name: string;
    price: number;
    sessions: { id: number; starts_at: string; doors_at: string | null }[];
}

// Atalhos de degradê (hex, para o seletor de cor do navegador).
// Atalhos: a cor da esquerda; a direita fica no escuro padrão. O 1º é o visual
// clássico (escuro forte à esquerda, para o título, sumindo para a direita).
const presets = [
    { label: 'Escuro', from: '#0d0806', to: '#0d0806' },
    { label: 'Roxo', from: '#2f2b59', to: '#0d0806' },
    { label: 'Vinho', from: '#4f1a1b', to: '#0d0806' },
    { label: 'Azul', from: '#0f253b', to: '#0d0806' },
    { label: 'Verde', from: '#012f1c', to: '#0d0806' },
];

/** Hex válido para o <input type="color"> (valor antigo fora do padrão vira preto). */
const asHex = (value: string) =>
    /^#[0-9a-f]{6}$/i.test(value) ? value : '#000000';

function sessionLinks(id: number): {
    label: string;
    description: string;
    href: string;
    icon: IconName;
}[] {
    return [
        {
            label: 'Assentos',
            description: 'Bloquear ou liberar lugares',
            href: `/organizadores/sessoes/${id}/assentos`,
            icon: 'map-pin',
        },
        {
            label: 'Lotes',
            description: 'Preço e quantidade à venda',
            href: `/organizadores/sessoes/${id}/lotes`,
            icon: 'ticket',
        },
        {
            label: 'Pedidos',
            description: 'Compras desta sessão',
            href: `/organizadores/pedidos?session=${id}`,
            icon: 'receipt',
        },
    ];
}

export default function EventForm({
    venues,
    event,
}: {
    venues: Venue[];
    event: EventData | null;
}) {
    const editing = !!event;
    // Prévia da imagem escolhida antes de salvar (URL local, liberada ao trocar/sair).
    const [bannerPreview, setBannerPreview] = useState<string | null>(null);
    useEffect(
        () => () => {
            if (bannerPreview) {
                URL.revokeObjectURL(bannerPreview);
            }
        },
        [bannerPreview],
    );
    const form = useForm({
        venue_id: event?.venue_id ?? venues[0]?.id ?? 0,
        title: event?.title ?? '',
        kicker: event?.kicker ?? '',
        description: event?.description ?? '',
        status: event?.status === 'on_sale' ? 'on_sale' : 'draft',
        duration_label: event?.duration_label ?? '',
        banner_from: event?.banner_from ?? presets[0].from,
        banner_to: event?.banner_to ?? presets[0].to,
        banner_from_opacity: event?.banner_from_opacity ?? 94,
        banner_to_opacity: event?.banner_to_opacity ?? 35,
        banner_image: null as File | null,
        sector_name: event?.sector_name ?? 'Plateia',
        price: event ? String(event.price) : '',
        sessions: (event?.sessions?.map((s) => ({
            id: s.id,
            starts_at: s.starts_at,
            doors_at: s.doors_at ?? '',
        })) ?? [{ starts_at: '', doors_at: '' }]) as SessionField[],
    });

    function submit(e: FormEvent) {
        e.preventDefault();

        if (editing && event) {
            form.put(`/organizadores/eventos/${event.id}`);
        } else {
            form.post('/organizadores/eventos');
        }
    }

    function setSession(i: number, patch: Partial<SessionField>) {
        form.setData(
            'sessions',
            form.data.sessions.map((s, idx) =>
                idx === i ? { ...s, ...patch } : s,
            ),
        );
    }
    function addSession() {
        form.setData('sessions', [
            ...form.data.sessions,
            { starts_at: '', doors_at: '' },
        ]);
    }
    function removeSession(i: number) {
        form.setData(
            'sessions',
            form.data.sessions.filter((_, idx) => idx !== i),
        );
    }

    const venue = venues.find((v) => v.id === Number(form.data.venue_id));

    return (
        <>
            <Head title={editing ? 'Editar evento' : 'Novo evento'} />
            <AdminPage>
                <PageHeader
                    back={{ href: '/organizadores/eventos', label: 'Eventos' }}
                    title={editing ? 'Editar evento' : 'Novo evento'}
                />

                <form onSubmit={submit} className="flex flex-col gap-5">
                    <FormColumns>
                        <FormSection title="Informações">
                            <FormField label="Local" htmlFor="venue">
                                <Select
                                    id="venue"
                                    value={form.data.venue_id}
                                    onChange={(e) =>
                                        form.setData(
                                            'venue_id',
                                            Number(e.target.value),
                                        )
                                    }
                                >
                                    {venues.map((v) => (
                                        <option key={v.id} value={v.id}>
                                            {v.name} · {v.city} ({v.seats}{' '}
                                            lugares)
                                        </option>
                                    ))}
                                </Select>
                            </FormField>
                            {venue && venue.seats === 0 && (
                                <p className="font-body text-xs text-warning-text">
                                    Esse local não tem assentos cadastrados — o
                                    mapa ficará vazio.
                                </p>
                            )}

                            <FormField
                                label="Título"
                                htmlFor="title"
                                error={form.errors.title}
                            >
                                <Input
                                    id="title"
                                    value={form.data.title}
                                    onChange={(e) =>
                                        form.setData('title', e.target.value)
                                    }
                                    placeholder="O Quebra-Nozes"
                                />
                            </FormField>
                            <FormField
                                label="Categoria (kicker)"
                                htmlFor="kicker"
                                error={form.errors.kicker}
                            >
                                <Input
                                    id="kicker"
                                    value={form.data.kicker}
                                    onChange={(e) =>
                                        form.setData('kicker', e.target.value)
                                    }
                                    placeholder="Ballet · Clássico"
                                />
                            </FormField>
                            <FormField
                                label="Descrição"
                                htmlFor="description"
                                error={form.errors.description}
                            >
                                <Textarea
                                    id="description"
                                    rows={4}
                                    value={form.data.description}
                                    onChange={(e) =>
                                        form.setData(
                                            'description',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="Sobre o espetáculo…"
                                />
                            </FormField>

                            <div className="grid gap-4 sm:grid-cols-2">
                                <FormField label="Duração" htmlFor="duration">
                                    <Input
                                        id="duration"
                                        value={form.data.duration_label}
                                        onChange={(e) =>
                                            form.setData(
                                                'duration_label',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="1h50 · com intervalo"
                                    />
                                </FormField>
                                <FormField label="Status" htmlFor="status">
                                    <Select
                                        id="status"
                                        value={form.data.status}
                                        onChange={(e) =>
                                            form.setData(
                                                'status',
                                                e.target.value,
                                            )
                                        }
                                    >
                                        <option value="draft">
                                            Rascunho (oculto)
                                        </option>
                                        <option value="on_sale">
                                            À venda (público)
                                        </option>
                                    </Select>
                                </FormField>
                            </div>
                        </FormSection>

                        <FormSection title="Banner">
                            <FormField
                                label="Banner do evento"
                                error={
                                    form.errors.banner_image ??
                                    form.errors.banner_from ??
                                    form.errors.banner_to ??
                                    form.errors.banner_from_opacity ??
                                    form.errors.banner_to_opacity
                                }
                            >
                                <div className="flex flex-col gap-4">
                                    {/* Prévia do topo do evento: foto por baixo, degradê horizontal por cima. */}
                                    <span className="relative block h-28 w-full overflow-hidden rounded-btn border border-border bg-[#0d0806]">
                                        {(bannerPreview ??
                                            event?.banner_image) && (
                                            <img
                                                src={
                                                    bannerPreview ??
                                                    event?.banner_image ??
                                                    ''
                                                }
                                                alt=""
                                                className="absolute inset-0 size-full object-cover"
                                            />
                                        )}
                                        <span
                                            className="absolute inset-0"
                                            style={{
                                                background: bannerGradient({
                                                    from: form.data.banner_from,
                                                    fromOpacity:
                                                        form.data
                                                            .banner_from_opacity,
                                                    to: form.data.banner_to,
                                                    toOpacity:
                                                        form.data
                                                            .banner_to_opacity,
                                                }),
                                            }}
                                        />
                                        <span className="absolute bottom-2 left-3 font-display text-sm font-bold text-white uppercase">
                                            {form.data.title ||
                                                'Título do evento'}
                                        </span>
                                    </span>

                                    <div className="grid gap-4 sm:grid-cols-2">
                                        {(
                                            [
                                                [
                                                    'banner_from',
                                                    'banner_from_opacity',
                                                    'Esquerda',
                                                ],
                                                [
                                                    'banner_to',
                                                    'banner_to_opacity',
                                                    'Direita',
                                                ],
                                            ] as const
                                        ).map(
                                            ([colorKey, opacityKey, side]) => (
                                                <div
                                                    key={colorKey}
                                                    className="flex flex-col gap-2 rounded-btn border border-border p-3"
                                                >
                                                    <span className="font-body text-xs font-semibold text-foreground">
                                                        {side}
                                                    </span>
                                                    <label className="flex items-center gap-2 font-body text-sm text-muted-foreground">
                                                        <input
                                                            type="color"
                                                            aria-label={`Cor da ${side.toLowerCase()} do degradê`}
                                                            value={asHex(
                                                                form.data[
                                                                    colorKey
                                                                ],
                                                            )}
                                                            onChange={(e) =>
                                                                form.setData(
                                                                    colorKey,
                                                                    e.target
                                                                        .value,
                                                                )
                                                            }
                                                            className="size-9 cursor-pointer rounded-btn border border-border-strong bg-transparent p-0.5"
                                                        />
                                                        <span className="font-mono text-xs uppercase">
                                                            {asHex(
                                                                form.data[
                                                                    colorKey
                                                                ],
                                                            )}
                                                        </span>
                                                    </label>
                                                    <label className="flex flex-col gap-1 font-body text-xs text-muted-foreground">
                                                        <span className="flex items-center justify-between">
                                                            Opacidade
                                                            <span className="text-foreground tabular-nums">
                                                                {
                                                                    form.data[
                                                                        opacityKey
                                                                    ]
                                                                }
                                                                %
                                                            </span>
                                                        </span>
                                                        <input
                                                            type="range"
                                                            min={0}
                                                            max={100}
                                                            step={1}
                                                            aria-label={`Opacidade da ${side.toLowerCase()} do degradê`}
                                                            value={
                                                                form.data[
                                                                    opacityKey
                                                                ]
                                                            }
                                                            onChange={(e) =>
                                                                form.setData(
                                                                    opacityKey,
                                                                    Number(
                                                                        e.target
                                                                            .value,
                                                                    ),
                                                                )
                                                            }
                                                            className="w-full accent-[var(--accent)]"
                                                        />
                                                    </label>
                                                </div>
                                            ),
                                        )}
                                    </div>

                                    <div className="flex flex-wrap items-center gap-2">
                                        <span className="font-body text-xs text-faint">
                                            Atalhos:
                                        </span>
                                        {presets.map((p) => (
                                            <button
                                                key={p.label}
                                                type="button"
                                                aria-label={`Degradê ${p.label}`}
                                                title={p.label}
                                                onClick={() => {
                                                    form.setData(
                                                        'banner_from',
                                                        p.from,
                                                    );
                                                    form.setData(
                                                        'banner_to',
                                                        p.to,
                                                    );
                                                }}
                                                className="h-8 w-12 rounded-btn border border-border"
                                                style={{
                                                    background: bannerGradient({
                                                        from: p.from,
                                                        fromOpacity: 100,
                                                        to: p.to,
                                                        toOpacity: 100,
                                                    }),
                                                }}
                                            />
                                        ))}
                                    </div>

                                    <p className="font-body text-[11px] text-faint">
                                        O degradê aparece só no topo da página
                                        do evento, da esquerda para a direita,
                                        por cima da foto. Na lista de eventos o
                                        cartão mostra só a foto. Deixe a
                                        esquerda mais forte para o título
                                        continuar legível.
                                    </p>

                                    <label className="flex cursor-pointer items-center gap-2 rounded-btn border border-dashed border-border px-3 py-2 font-body text-sm text-muted-foreground transition-colors hover:border-accent hover:text-foreground">
                                        <Icon name="image" size={16} />
                                        {form.data.banner_image
                                            ? form.data.banner_image.name
                                            : event?.banner_image
                                              ? 'Trocar imagem do banner'
                                              : 'Enviar imagem do banner (opcional)'}
                                        <input
                                            type="file"
                                            accept="image/png,image/jpeg,image/webp"
                                            className="hidden"
                                            onChange={(e) => {
                                                const file =
                                                    e.target.files?.[0] ?? null;
                                                form.setData(
                                                    'banner_image',
                                                    file,
                                                );
                                                setBannerPreview(
                                                    file
                                                        ? URL.createObjectURL(
                                                              file,
                                                          )
                                                        : null,
                                                );
                                            }}
                                        />
                                    </label>
                                    <p className="font-body text-[11px] text-faint">
                                        Foto do banner: JPG, PNG ou WebP, até 4
                                        MB. Aparece no topo do evento e no
                                        cartão da lista.
                                    </p>
                                </div>
                            </FormField>
                        </FormSection>

                        <FormSection wide title="Ingresso e sessões">
                            <div className="grid gap-4 sm:grid-cols-2">
                                <FormField label="Setor" htmlFor="sector_name">
                                    <Input
                                        id="sector_name"
                                        value={form.data.sector_name}
                                        onChange={(e) =>
                                            form.setData(
                                                'sector_name',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Plateia"
                                    />
                                </FormField>
                                <FormField
                                    label="Preço (R$)"
                                    htmlFor="price"
                                    error={form.errors.price}
                                >
                                    <Input
                                        id="price"
                                        type="number"
                                        step="0.01"
                                        inputMode="decimal"
                                        value={form.data.price}
                                        onChange={(e) =>
                                            form.setData(
                                                'price',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="45"
                                    />
                                </FormField>
                            </div>
                            <div className="flex flex-col gap-3">
                                <div className="flex items-center justify-between">
                                    <span className="kicker text-faint">
                                        Sessões
                                    </span>
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        onClick={addSession}
                                    >
                                        <Icon name="plus" size={15} /> Adicionar
                                        sessão
                                    </Button>
                                </div>

                                {form.data.sessions.map((s, i) => (
                                    <div
                                        key={s.id ?? `new-${i}`}
                                        className="grid gap-4 rounded-btn border border-border bg-bg p-4 sm:grid-cols-2"
                                    >
                                        <FormField
                                            label="Início"
                                            htmlFor={`starts_at_${i}`}
                                            error={
                                                form.errors[
                                                    `sessions.${i}.starts_at` as keyof typeof form.errors
                                                ]
                                            }
                                        >
                                            <Input
                                                id={`starts_at_${i}`}
                                                type="datetime-local"
                                                value={s.starts_at}
                                                onChange={(e) =>
                                                    setSession(i, {
                                                        starts_at:
                                                            e.target.value,
                                                    })
                                                }
                                            />
                                        </FormField>
                                        <FormField
                                            label="Abertura dos portões"
                                            htmlFor={`doors_at_${i}`}
                                        >
                                            <Input
                                                id={`doors_at_${i}`}
                                                type="datetime-local"
                                                value={s.doors_at}
                                                onChange={(e) =>
                                                    setSession(i, {
                                                        doors_at:
                                                            e.target.value,
                                                    })
                                                }
                                            />
                                        </FormField>
                                        {s.id && (
                                            <ul className="grid gap-2 sm:col-span-2 sm:grid-cols-3">
                                                {sessionLinks(s.id).map((l) => (
                                                    <li key={l.href}>
                                                        <Link
                                                            href={l.href}
                                                            className="flex h-full items-center gap-3 rounded-btn border border-border bg-surface px-3 py-2.5 transition-colors hover:border-border-strong hover:bg-surface-2 active:scale-[0.99]"
                                                        >
                                                            <span className="flex size-9 shrink-0 items-center justify-center rounded-full bg-accent/10 text-accent-text">
                                                                <Icon
                                                                    name={
                                                                        l.icon
                                                                    }
                                                                    size={18}
                                                                />
                                                            </span>
                                                            <span className="min-w-0 flex-1">
                                                                <span className="block font-body text-sm font-semibold text-foreground">
                                                                    {l.label}
                                                                </span>
                                                                <span className="block font-body text-xs text-muted-foreground">
                                                                    {
                                                                        l.description
                                                                    }
                                                                </span>
                                                            </span>
                                                            <Icon
                                                                name="chevron-right"
                                                                size={16}
                                                                className="text-faint"
                                                            />
                                                        </Link>
                                                    </li>
                                                ))}
                                            </ul>
                                        )}
                                        {form.data.sessions.length > 1 && (
                                            <div className="sm:col-span-2">
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="sm"
                                                    onClick={() =>
                                                        removeSession(i)
                                                    }
                                                    className="-ml-2 text-faint hover:text-danger-text"
                                                >
                                                    <Icon
                                                        name="trash"
                                                        size={15}
                                                    />
                                                    Remover sessão
                                                </Button>
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>
                            <p className="flex items-start gap-1.5 font-body text-[11px] text-faint">
                                <Icon name="info" size={14} className="mt-px" />
                                {editing
                                    ? 'Cada sessão tem seu próprio mapa. Novas sessões geram o mapa do local; remover uma sessão só é possível se ela não tiver lugares vendidos.'
                                    : 'Cada sessão gera automaticamente um mapa de assentos a partir do local selecionado.'}
                            </p>
                        </FormSection>
                    </FormColumns>

                    <FormActions>
                        <Button asChild variant="secondary">
                            <Link href="/organizadores/eventos">Cancelar</Link>
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing
                                ? 'Salvando…'
                                : editing
                                  ? 'Salvar alterações'
                                  : 'Criar evento'}
                        </Button>
                    </FormActions>
                </form>
            </AdminPage>
        </>
    );
}
