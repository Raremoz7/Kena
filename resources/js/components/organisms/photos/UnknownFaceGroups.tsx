import { router } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { Button } from '@/components/atoms/Button';
import { Icon } from '@/components/atoms/Icon';
import { Input } from '@/components/atoms/Input';
import { ConfirmDialog } from '@/components/molecules/ConfirmDialog';
import { PhotoViewer } from '@/components/organisms/photos/PhotoViewer';
import type { ViewerPhoto } from '@/components/organisms/photos/PhotoViewer';

export interface UnknownGroupPhoto {
    id: number;
    filename: string;
    width: number;
    height: number;
    thumb: string;
    preview: string;
    box: [number, number, number, number];
}

export interface UnknownGroup {
    cluster: number;
    photoCount: number;
    photos: UnknownGroupPhoto[];
}

function faceStyle(cover: UnknownGroupPhoto) {
    const [x, y, w, h] = cover.box;
    const a = cover.width / cover.height;
    const side = Math.max(w, h / a) * 1.4;

    return {
        width: `${100 / side}%`,
        height: 'auto',
        left: `${(-(x + w / 2 - side / 2) / side) * 100}%`,
        top: `${(-((y + h / 2) * (1 / a) - side / 2) / side) * 100}%`,
    };
}

const NAMES_LIST_ID = 'pessoas-identificadas';

function GroupCard({
    group,
    eventId,
    names,
    onOpenPhoto,
}: {
    group: UnknownGroup;
    eventId: number;
    names: string[];
    onOpenPhoto: (index: number) => void;
}) {
    const [name, setName] = useState('');
    const [error, setError] = useState<string | undefined>();
    const [naming, setNaming] = useState(false);
    const [ignoring, setIgnoring] = useState(false);
    const [mergeInto, setMergeInto] = useState<string | null>(null);

    const cover = group.photos[0];
    const thumbs = group.photos.slice(0, 4);

    function submitName(e: FormEvent) {
        e.preventDefault();

        const typed = name.trim().toLowerCase();

        if (typed === '') {
            return;
        }

        // O servidor junta com quem já tem esse nome: confirma antes.
        const existing = names.find((n) => n.trim().toLowerCase() === typed);

        if (existing) {
            setMergeInto(existing);

            return;
        }

        save();
    }

    function save() {
        setMergeInto(null);
        setError(undefined);
        router.post(
            `/organizadores/fotos/${eventId}/desconhecidos/${group.cluster}/nomear`,
            { name },
            {
                preserveScroll: true,
                onStart: () => setNaming(true),
                onFinish: () => setNaming(false),
                onError: (errs) => setError(errs.name),
            },
        );
    }

    function ignore() {
        router.post(
            `/organizadores/fotos/${eventId}/desconhecidos/${group.cluster}/ignorar`,
            {},
            {
                preserveScroll: true,
                onStart: () => setIgnoring(true),
                onFinish: () => setIgnoring(false),
            },
        );
    }

    return (
        <li className="flex flex-col gap-3 rounded-card border border-border bg-surface p-4">
            <div className="flex items-center gap-3">
                <span className="relative size-14 shrink-0 overflow-hidden rounded-full border border-border bg-surface-2">
                    <img
                        src={cover.thumb}
                        alt=""
                        loading="lazy"
                        className="absolute max-w-none"
                        style={faceStyle(cover)}
                    />
                </span>
                <div className="min-w-0">
                    <p className="font-body text-sm font-semibold text-foreground">
                        Sem nome
                    </p>
                    <p className="font-body text-xs text-faint tabular-nums">
                        {group.photoCount}{' '}
                        {group.photoCount === 1 ? 'foto' : 'fotos'}
                    </p>
                </div>
            </div>

            <div className="grid grid-cols-4 gap-1.5">
                {thumbs.map((photo, i) => (
                    <button
                        key={photo.id}
                        type="button"
                        onClick={() => onOpenPhoto(i)}
                        aria-label={`Ver ${photo.filename} em tela cheia`}
                        className="relative aspect-square cursor-zoom-in overflow-hidden rounded-[6px] bg-surface-2 focus-visible:ring-2 focus-visible:ring-accent focus-visible:outline-none"
                    >
                        <img
                            src={photo.thumb}
                            alt={photo.filename}
                            loading="lazy"
                            className="size-full object-cover"
                        />
                        {i === 3 && group.photos.length > 4 && (
                            <span className="absolute inset-0 flex items-center justify-center bg-black/55 font-body text-sm font-semibold text-white tabular-nums">
                                +{group.photoCount - 3}
                            </span>
                        )}
                    </button>
                ))}
            </div>

            <form className="flex gap-2" onSubmit={submitName}>
                <Input
                    value={name}
                    onChange={(e) => setName(e.target.value)}
                    placeholder="Nome da pessoa"
                    aria-label="Nome da pessoa"
                    list={NAMES_LIST_ID}
                    autoComplete="off"
                    required
                    maxLength={120}
                />
                <Button type="submit" size="sm" disabled={naming}>
                    {naming ? 'Salvando…' : 'Salvar'}
                </Button>
            </form>

            <ConfirmDialog
                open={mergeInto !== null}
                onOpenChange={(open) => !open && setMergeInto(null)}
                title={`Juntar com ${mergeInto ?? ''}?`}
                description={`Já existe ${mergeInto ?? ''} na lista. ${group.photoCount === 1 ? 'A foto deste grupo vai' : `As ${group.photoCount} fotos deste grupo vão`} para essa pessoa.`}
                confirmLabel="Juntar"
                onConfirm={save}
            />

            {error && <p className="font-body text-xs text-danger">{error}</p>}

            <div>
                <Button
                    type="button"
                    variant="ghost"
                    size="sm"
                    onClick={ignore}
                    disabled={ignoring}
                >
                    <Icon name="close" size={15} />
                    Ignorar
                </Button>
            </div>
        </li>
    );
}

export function UnknownFaceGroups({
    groups,
    eventId,
    names,
}: {
    groups: UnknownGroup[];
    eventId: number;
    /** Nomes já identificados: sugestões ao digitar e aviso de junção. */
    names: string[];
}) {
    const [viewer, setViewer] = useState<{
        cluster: number;
        index: number;
    } | null>(null);

    if (groups.length === 0) {
        return null;
    }

    const activeGroup = viewer
        ? groups.find((g) => g.cluster === viewer.cluster)
        : undefined;

    const viewerPhotos: ViewerPhoto[] = activeGroup
        ? activeGroup.photos.map((p) => ({
              id: p.id,
              src: p.preview,
              caption: p.filename,
              box: p.box,
          }))
        : [];

    return (
        <section className="mt-8">
            <h2 className="font-display text-display-sm text-foreground uppercase">
                Fora da lista ({groups.length})
            </h2>
            <p className="mt-1 font-body text-sm text-muted-foreground">
                Rostos que aparecem em várias fotos mas não batem com ninguém da
                lista. Dê um nome para marcar todas as fotos do grupo, ou ignore
                quem não interessa (plateia, figurante).
            </p>

            <ul className="mt-4 grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                {groups.map((group) => (
                    <GroupCard
                        key={group.cluster}
                        group={group}
                        eventId={eventId}
                        names={names}
                        onOpenPhoto={(index) =>
                            setViewer({ cluster: group.cluster, index })
                        }
                    />
                ))}
            </ul>

            <datalist id={NAMES_LIST_ID}>
                {names.map((n) => (
                    <option key={n} value={n} />
                ))}
            </datalist>

            <PhotoViewer
                photos={viewerPhotos}
                index={viewer?.index ?? null}
                onIndexChange={(i) =>
                    setViewer((v) =>
                        v && i !== null ? { ...v, index: i } : null,
                    )
                }
            />
        </section>
    );
}
