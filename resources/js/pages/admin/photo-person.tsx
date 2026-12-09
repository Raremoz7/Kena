import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/atoms/Button';
import { Icon } from '@/components/atoms/Icon';
import { EmptyState } from '@/components/molecules/EmptyState';
import { Pagination } from '@/components/molecules/Pagination';
import type { Paginator } from '@/components/molecules/Pagination';
import { PhotoGalleryShell } from '@/components/organisms/photos/PhotoGalleryShell';
import type { GalleryShellData } from '@/components/organisms/photos/PhotoGalleryShell';
import { PhotoViewer } from '@/components/organisms/photos/PhotoViewer';
import type { ViewerPhoto } from '@/components/organisms/photos/PhotoViewer';
import { cn } from '@/lib/utils';

interface PhotoRow {
    id: number;
    filename: string;
    width: number;
    height: number;
    thumb: string;
    preview: string;
}

type Box = [number, number, number, number];

type Tagged = PhotoRow & {
    source: 'xmp' | 'auto' | 'manual';
    score: number | null;
    box: Box | null;
};

/** Retângulo do rosto sobre a foto (frações x, y, largura, altura). */
function FaceBox({ box }: { box: Box }) {
    const [x, y, w, h] = box;

    return (
        <span
            aria-hidden="true"
            className="pointer-events-none absolute rounded-sm border-2 border-accent shadow-[0_0_0_1px_rgb(0_0_0/0.35)]"
            style={{
                left: `${x * 100}%`,
                top: `${y * 100}%`,
                width: `${w * 100}%`,
                height: `${h * 100}%`,
            }}
        />
    );
}

type Suggestion = PhotoRow & {
    faceId: number;
    score: number;
    box: Box;
};

interface Person {
    id: number;
    name: string;
    face: string | null;
    hidden: boolean;
    hasReference: boolean;
}

const SOURCE_LABEL: Record<Tagged['source'], string> = {
    auto: 'Reconhecida',
    manual: 'Marcada a mão',
    xmp: 'Lightroom',
};

/** Cartão de sugestão: a foto inteira com o retângulo do rosto e a decisão. */
function SuggestionCard({
    item,
    onOpen,
}: {
    item: Suggestion;
    onOpen: () => void;
}) {
    const [busy, setBusy] = useState(false);

    function decide(kind: 'confirmar' | 'recusar') {
        router.post(
            `/organizadores/fotos/rostos/${item.faceId}/${kind}`,
            {},
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
            },
        );
    }

    return (
        <li className="flex flex-col overflow-hidden rounded-card border border-border bg-surface">
            <button
                type="button"
                onClick={onOpen}
                aria-label={`Ver ${item.filename} em tela cheia`}
                className="relative block cursor-zoom-in bg-surface-2 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                style={{ aspectRatio: `${item.width} / ${item.height}` }}
            >
                <img
                    src={item.thumb}
                    alt={item.filename}
                    loading="lazy"
                    className="size-full object-contain"
                />
                <FaceBox box={item.box} />
            </button>
            <div className="flex gap-2 px-2.5 py-2">
                <Button
                    size="sm"
                    className="flex-1"
                    disabled={busy}
                    onClick={() => decide('confirmar')}
                >
                    É ela
                </Button>
                <Button
                    size="sm"
                    variant="secondary"
                    className="flex-1"
                    disabled={busy}
                    onClick={() => decide('recusar')}
                >
                    Não é
                </Button>
            </div>
        </li>
    );
}

/** Foto já marcada, com a origem e o botão para tirar a criança dela. */
function TaggedCard({
    item,
    personId,
    onOpen,
}: {
    item: Tagged;
    personId: number;
    onOpen: () => void;
}) {
    const [busy, setBusy] = useState(false);

    function remove() {
        router.delete(`/organizadores/fotos/pessoas/${personId}/fotos/${item.id}`, {
            preserveScroll: true,
            onStart: () => setBusy(true),
            onFinish: () => setBusy(false),
        });
    }

    return (
        <li className="overflow-hidden rounded-card border border-border bg-surface">
            <button
                type="button"
                onClick={onOpen}
                aria-label={`Ver ${item.filename} em tela cheia`}
                className="relative block w-full cursor-zoom-in bg-surface-2 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none"
                style={{ aspectRatio: `${item.width} / ${item.height}` }}
            >
                <img
                    src={item.thumb}
                    alt={item.filename}
                    loading="lazy"
                    className="size-full object-contain"
                />
                {item.box && <FaceBox box={item.box} />}
            </button>
            <div className="flex items-center justify-between gap-2 px-2.5 py-2">
                <span className="rounded-badge bg-surface-2 px-1.5 py-0.5 font-body text-[11px] text-muted-foreground">
                    {SOURCE_LABEL[item.source]}
                </span>
                <Button
                    size="sm"
                    variant="ghost"
                    onClick={remove}
                    disabled={busy}
                >
                    <Icon name="close" size={14} />
                    Tirar
                </Button>
            </div>
        </li>
    );
}

/** Resto da galeria: toca nas fotos em que a criança aparece e adiciona. */
function AddPhotos({
    others,
    personId,
}: {
    others: Paginator<PhotoRow>;
    personId: number;
}) {
    const [selected, setSelected] = useState<Set<number>>(new Set());
    const [adding, setAdding] = useState(false);

    function toggle(id: number) {
        setSelected((prev) => {
            const next = new Set(prev);

            if (next.has(id)) {
                next.delete(id);
            } else {
                next.add(id);
            }

            return next;
        });
    }

    function add() {
        if (selected.size === 0) {
            return;
        }

        router.post(
            `/organizadores/fotos/pessoas/${personId}/fotos`,
            { photo_ids: [...selected] },
            {
                preserveScroll: true,
                onStart: () => setAdding(true),
                onFinish: () => setAdding(false),
                onSuccess: () => setSelected(new Set()),
            },
        );
    }

    return (
        <div>
            {others.data.length === 0 ? (
                <p className="py-8 text-center font-body text-sm text-muted-foreground">
                    Todas as fotos da galeria já estão aqui.
                </p>
            ) : (
                <ul className="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                    {others.data.map((photo) => {
                        const active = selected.has(photo.id);

                        return (
                            <li key={photo.id}>
                                <button
                                    type="button"
                                    aria-pressed={active}
                                    onClick={() => toggle(photo.id)}
                                    className={cn(
                                        'relative block w-full overflow-hidden rounded-card border-2 bg-surface transition-colors outline-none focus-visible:ring-2 focus-visible:ring-accent',
                                        active
                                            ? 'border-accent'
                                            : 'border-transparent hover:border-border-strong',
                                    )}
                                >
                                    <span className="block aspect-[4/3] bg-surface-2">
                                        <img
                                            src={photo.thumb}
                                            alt={photo.filename}
                                            loading="lazy"
                                            className="size-full object-cover"
                                        />
                                    </span>
                                    {active && (
                                        <span className="absolute top-2 right-2 flex size-6 items-center justify-center rounded-full bg-accent text-accent-fg">
                                            <Icon name="check" size={14} />
                                        </span>
                                    )}
                                </button>
                            </li>
                        );
                    })}
                </ul>
            )}

            <Pagination links={others.links} />

            {selected.size > 0 && (
                <div className="sticky bottom-[calc(4rem+env(safe-area-inset-bottom))] z-20 -mx-4 mt-4 flex flex-wrap items-center justify-between gap-3 border-t border-border bg-surface px-4 py-3 sm:-mx-8 sm:px-8 md:bottom-0">
                    <p className="font-body text-sm text-foreground tabular-nums">
                        {selected.size} selecionada
                        {selected.size === 1 ? '' : 's'}
                    </p>
                    <div className="flex items-center gap-2">
                        <Button
                            type="button"
                            variant="ghost"
                            size="sm"
                            onClick={() => setSelected(new Set())}
                        >
                            Limpar
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            onClick={add}
                            disabled={adding}
                        >
                            {adding
                                ? 'Adicionando…'
                                : `Adicionar ${selected.size} ${
                                      selected.size === 1 ? 'foto' : 'fotos'
                                  }`}
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}

export default function PhotoPerson({
    shell,
    person,
    tagged,
    suggestions,
    others,
}: {
    shell: GalleryShellData;
    person: Person;
    tagged: Tagged[];
    suggestions: Suggestion[];
    others: Paginator<PhotoRow>;
}) {
    const [viewing, setViewing] = useState<{
        list: 'suggestions' | 'tagged';
        index: number;
    } | null>(null);

    const viewerPhotos: ViewerPhoto[] =
        viewing?.list === 'suggestions'
            ? suggestions.map((s) => ({
                  id: s.faceId,
                  src: s.preview,
                  caption: s.filename,
                  box: s.box,
              }))
            : tagged.map((t) => ({
                  id: t.id,
                  src: t.preview,
                  caption: t.filename,
                  box: t.box ?? undefined,
              }));

    return (
        <>
            <Head title={`Painel - ${person.name}`} />
            <PhotoGalleryShell shell={shell} tab="pessoas">
                <div className="mb-6">
                    <Link
                        href={`/organizadores/fotos/${shell.event.id}/pessoas`}
                        className="inline-flex items-center gap-1 font-body text-sm text-muted-foreground hover:text-foreground"
                    >
                        <Icon name="chevron-left" size={16} />
                        Voltar para Pessoas
                    </Link>

                    <div className="mt-3 flex items-center gap-4">
                        {person.face ? (
                            <img
                                src={person.face}
                                alt={person.name}
                                loading="lazy"
                                className="size-16 shrink-0 rounded-full border border-border object-cover"
                            />
                        ) : (
                            <span className="flex size-16 shrink-0 items-center justify-center rounded-full border border-border bg-surface-2 text-muted-foreground">
                                <Icon name="user" size={28} />
                            </span>
                        )}
                        <div className="min-w-0">
                            <h1 className="truncate font-display text-display-sm text-foreground uppercase">
                                {person.name}
                            </h1>
                            <p className="mt-1 font-body text-sm text-muted-foreground tabular-nums">
                                {tagged.length}{' '}
                                {tagged.length === 1
                                    ? 'foto marcada'
                                    : 'fotos marcadas'}
                                {suggestions.length > 0 &&
                                    ` · ${suggestions.length} para conferir`}
                            </p>
                        </div>
                    </div>

                    {!person.hasReference && (
                        <p className="mt-3 rounded-card border border-border bg-surface-2 px-4 py-3 font-body text-sm text-muted-foreground">
                            Sem foto de referência: o reconhecimento não procura
                            esta criança. Marque as fotos à mão abaixo.
                        </p>
                    )}
                </div>

                {suggestions.length > 0 && (
                    <section className="mb-6">
                        <h2 className="font-display text-display-sm text-foreground uppercase">
                            Para conferir ({suggestions.length})
                        </h2>
                        <p className="mt-1 font-body text-sm text-muted-foreground">
                            O sistema achou um rosto parecido. Confirme se é
                            ela.
                        </p>
                        <ul className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                            {suggestions.map((item, i) => (
                                <SuggestionCard
                                    key={item.faceId}
                                    item={item}
                                    onOpen={() =>
                                        setViewing({
                                            list: 'suggestions',
                                            index: i,
                                        })
                                    }
                                />
                            ))}
                        </ul>
                    </section>
                )}

                <section className="mb-6">
                    <h2 className="font-display text-display-sm text-foreground uppercase">
                        Fotos marcadas ({tagged.length})
                    </h2>
                    {tagged.length === 0 ? (
                        <div className="mt-4 rounded-card border border-border py-12">
                            <EmptyState
                                icon="image"
                                title="Nenhuma foto marcada ainda"
                            />
                        </div>
                    ) : (
                        <ul className="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-4">
                            {tagged.map((item, i) => (
                                <TaggedCard
                                    key={item.id}
                                    item={item}
                                    personId={person.id}
                                    onOpen={() =>
                                        setViewing({ list: 'tagged', index: i })
                                    }
                                />
                            ))}
                        </ul>
                    )}
                </section>

                <section>
                    <h2 className="font-display text-display-sm text-foreground uppercase">
                        Adicionar fotos
                    </h2>
                    <p className="mt-1 font-body text-sm text-muted-foreground">
                        Toque nas fotos em que ela aparece e depois em
                        Adicionar.
                    </p>
                    <div className="mt-4">
                        <AddPhotos others={others} personId={person.id} />
                    </div>
                </section>
            </PhotoGalleryShell>

            <PhotoViewer
                photos={viewerPhotos}
                index={viewing?.index ?? null}
                onIndexChange={(i) =>
                    setViewing((v) =>
                        v && i !== null ? { ...v, index: i } : null,
                    )
                }
            />
        </>
    );
}
