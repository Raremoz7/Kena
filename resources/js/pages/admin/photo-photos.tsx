import { Head, Link, router, usePage } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/atoms/Button';
import { Icon } from '@/components/atoms/Icon';
import { EmptyState } from '@/components/molecules/EmptyState';
import { Pagination } from '@/components/molecules/Pagination';
import type { Paginator } from '@/components/molecules/Pagination';
import type { DriveState } from '@/components/organisms/photos/DriveImportSection';
import { FaceFilter } from '@/components/organisms/photos/FaceFilter';
import { ImportProgress } from '@/components/organisms/photos/ImportProgress';
import { PhotoGalleryShell } from '@/components/organisms/photos/PhotoGalleryShell';
import type { GalleryShellData } from '@/components/organisms/photos/PhotoGalleryShell';
import type { GalleryPerson } from '@/lib/photos/types';
import { cn } from '@/lib/utils';

interface PhotoRow {
    id: number;
    filename: string;
    thumb: string;
    group: string | null;
    people: string[];
    hidden: boolean;
    forSale: boolean;
    suggestions: number;
}

interface PersonRow extends GalleryPerson {
    hidden: boolean;
}

interface Query {
    turma: string;
    mostrar: string;
    pessoas: number[];
}

interface Group {
    id: number;
    name: string;
    count: number;
}

function Chip({
    href,
    active,
    children,
}: {
    href: string;
    active: boolean;
    children: React.ReactNode;
}) {
    return (
        <Link
            href={href}
            preserveScroll
            aria-current={active ? 'true' : undefined}
            className={cn(
                'inline-flex min-h-9 items-center gap-1.5 rounded-badge border px-3 font-body text-sm whitespace-nowrap transition-colors',
                active
                    ? 'border-accent bg-accent text-accent-fg'
                    : 'border-border-strong text-muted-foreground hover:bg-surface-2 hover:text-foreground',
            )}
        >
            {children}
        </Link>
    );
}

const isRunning = (drive: DriveState) =>
    drive.status === 'queued' || drive.status === 'running';

/**
 * Galeria vazia: importa do Drive ali mesmo. Sem pasta salva (ou sem Drive
 * configurado), leva aos ajustes, onde se cola o link da pasta.
 */
function EmptyImport({
    eventId,
    drive,
}: {
    eventId: number;
    drive: DriveState;
}) {
    const [starting, setStarting] = useState(false);
    const error = usePage().props.errors?.drive_folder as string | undefined;
    const ready = drive.configured && drive.hasFolder;

    if (isRunning(drive)) {
        return (
            <ImportProgress
                drive={drive}
                className="w-full max-w-md text-left"
            />
        );
    }

    if (!ready) {
        return (
            <Button asChild>
                <Link href={`/painel/fotos/${eventId}`}>
                    <Icon name="settings" size={16} /> Configurar a pasta do
                    Drive
                </Link>
            </Button>
        );
    }

    return (
        <div className="flex flex-col items-center gap-3">
            <Button
                type="button"
                disabled={starting}
                onClick={() =>
                    router.post(
                        `/painel/fotos/${eventId}/importar-drive`,
                        {},
                        {
                            preserveScroll: true,
                            onStart: () => setStarting(true),
                            onFinish: () => setStarting(false),
                        },
                    )
                }
            >
                <Icon name="download" size={16} />
                {starting ? 'Iniciando…' : 'Importar fotos do Drive'}
            </Button>
            {(error ?? drive.error) && (
                <p
                    role="alert"
                    className="max-w-80 font-body text-sm text-danger-text"
                >
                    {error ?? drive.error}
                </p>
            )}
        </div>
    );
}

export default function PhotoPhotos({
    shell,
    drive,
    photos,
    turma,
    mostrar,
    selectedPeople,
    people,
    groups,
    noGroupCount,
    untaggedCount,
    forSaleCount,
    suggestedCount,
    hiddenPersonCount,
    finaleCount,
    finaleMin,
    hiddenCount,
    hideUntagged,
    totalCount,
}: {
    shell: GalleryShellData;
    drive: DriveState;
    photos: Paginator<PhotoRow>;
    turma: string;
    mostrar: string;
    selectedPeople: number[];
    people: PersonRow[];
    groups: Group[];
    noGroupCount: number;
    untaggedCount: number;
    forSaleCount: number;
    suggestedCount: number;
    hiddenPersonCount: number;
    finaleCount: number;
    finaleMin: number;
    hiddenCount: number;
    hideUntagged: boolean;
    totalCount: number;
}) {
    const base = `/painel/fotos/${shell.event.id}/galeria`;
    const running = isRunning(drive);
    const [savingHidden, setSavingHidden] = useState(false);
    const [pickerOpen, setPickerOpen] = useState(false);
    const [busyPhoto, setBusyPhoto] = useState<number | null>(null);

    function setHidden(photo: PhotoRow, hidden: boolean) {
        router.put(
            `/painel/fotos/foto/${photo.id}/venda`,
            { hidden },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => setBusyPhoto(photo.id),
                onFinish: () => setBusyPhoto(null),
            },
        );
    }
    const current: Query = { turma, mostrar, pessoas: selectedPeople };
    const filtering =
        turma !== '' || mostrar !== '' || selectedPeople.length > 0;
    const pickerPeople: GalleryPerson[] = people.map((p) => ({
        id: p.id,
        name: p.hidden ? `${p.name} (oculta)` : p.name,
        face: p.face,
        count: p.count,
    }));

    function query(next: Query) {
        const params: Record<string, string> = {};

        if (next.turma) {
            params.turma = next.turma;
        }

        if (next.mostrar) {
            params.mostrar = next.mostrar;
        }

        if (next.pessoas.length > 0) {
            params.pessoas = next.pessoas.join(',');
        }

        return params;
    }

    function href(next: Partial<Query>) {
        const qs = new URLSearchParams(
            query({ ...current, ...next }),
        ).toString();

        return qs ? `${base}?${qs}` : base;
    }

    function togglePerson(id: number) {
        router.get(
            base,
            query({
                ...current,
                pessoas: selectedPeople.includes(id)
                    ? selectedPeople.filter((x) => x !== id)
                    : [...selectedPeople, id],
            }),
            { preserveScroll: true, preserveState: true },
        );
    }
    const untaggedLabel =
        untaggedCount === 1
            ? '1 foto sem criança marcada:'
            : `${untaggedCount} fotos sem criança marcada:`;

    function toggleUntagged() {
        router.put(
            `/painel/fotos/${shell.event.id}/outras-fotos`,
            { hidden: !hideUntagged },
            {
                preserveScroll: true,
                onStart: () => setSavingHidden(true),
                onFinish: () => setSavingHidden(false),
            },
        );
    }

    // Enquanto a fila importa, recarrega a página (mesmo depois que as
    // primeiras fotos chegam): a lista cresce até a importação terminar.
    useEffect(() => {
        if (!running) {
            return;
        }

        const timer = setInterval(() => router.reload(), 1500);

        return () => clearInterval(timer);
    }, [running]);

    return (
        <>
            <Head title={`Painel — Fotos importadas de ${shell.event.title}`} />
            <PhotoGalleryShell shell={shell} tab="fotos">
                {running && totalCount > 0 && (
                    <ImportProgress drive={drive} className="mb-5" />
                )}
                {totalCount === 0 ? (
                    <div className="rounded-card border border-border py-14">
                        <EmptyState
                            icon="image"
                            title="Nenhuma foto importada"
                            description={
                                drive.configured && drive.hasFolder
                                    ? 'Traga as fotos da pasta do Drive deste evento, com turmas e rostos.'
                                    : 'Cole o link da pasta do Drive nos ajustes para importar as fotos deste evento.'
                            }
                            action={
                                <EmptyImport
                                    eventId={shell.event.id}
                                    drive={drive}
                                />
                            }
                        />
                    </div>
                ) : (
                    <>
                        {people.length > 0 && (
                            <section className="mb-5" aria-label="Pessoas">
                                <p className="mb-2 font-body text-sm font-semibold text-foreground">
                                    Pessoas
                                </p>
                                <FaceFilter
                                    people={pickerPeople}
                                    selected={selectedPeople}
                                    onToggle={togglePerson}
                                    onClear={() =>
                                        router.get(
                                            base,
                                            query({ ...current, pessoas: [] }),
                                            {
                                                preserveScroll: true,
                                                preserveState: true,
                                            },
                                        )
                                    }
                                    pickerOpen={pickerOpen}
                                    onPickerOpenChange={setPickerOpen}
                                />
                            </section>
                        )}
                        <div
                            role="group"
                            aria-label="Filtrar por situação"
                            className="-mx-4 mb-2 flex gap-2 overflow-x-auto px-4 pb-1 sm:mx-0 sm:flex-wrap sm:px-0"
                        >
                            <Chip
                                href={href({ mostrar: '' })}
                                active={mostrar === ''}
                            >
                                Todas
                                <span className="tabular-nums opacity-70">
                                    {totalCount}
                                </span>
                            </Chip>
                            {(hideUntagged || hiddenCount > 0) && (
                                <Chip
                                    href={href({ mostrar: 'avenda' })}
                                    active={mostrar === 'avenda'}
                                >
                                    Na galeria e à venda
                                    <span className="tabular-nums opacity-70">
                                        {forSaleCount}
                                    </span>
                                </Chip>
                            )}
                            {(hideUntagged || hiddenCount > 0) && (
                                <Chip
                                    href={href({ mostrar: 'fora' })}
                                    active={mostrar === 'fora'}
                                >
                                    Ocultas da galeria
                                    <span className="tabular-nums opacity-70">
                                        {totalCount - forSaleCount}
                                    </span>
                                </Chip>
                            )}
                            {untaggedCount > 0 && (
                                <Chip
                                    href={href({ mostrar: 'ninguem' })}
                                    active={mostrar === 'ninguem'}
                                >
                                    Sem criança marcada
                                    <span className="tabular-nums opacity-70">
                                        {untaggedCount}
                                    </span>
                                </Chip>
                            )}
                            {suggestedCount > 0 && (
                                <Chip
                                    href={href({ mostrar: 'sugestoes' })}
                                    active={mostrar === 'sugestoes'}
                                >
                                    Com sugestões
                                    <span className="tabular-nums opacity-70">
                                        {suggestedCount}
                                    </span>
                                </Chip>
                            )}
                            {finaleCount > 0 && (
                                <Chip
                                    href={href({ mostrar: 'final' })}
                                    active={mostrar === 'final'}
                                >
                                    <span
                                        title={`Fotos com ${finaleMin} ou mais crianças marcadas`}
                                    >
                                        Agradecimento
                                    </span>
                                    <span className="tabular-nums opacity-70">
                                        {finaleCount}
                                    </span>
                                </Chip>
                            )}
                            {hiddenPersonCount > 0 && (
                                <Chip
                                    href={href({ mostrar: 'oculta' })}
                                    active={mostrar === 'oculta'}
                                >
                                    Com pessoa oculta
                                    <span className="tabular-nums opacity-70">
                                        {hiddenPersonCount}
                                    </span>
                                </Chip>
                            )}
                        </div>
                        <div
                            role="group"
                            aria-label="Filtrar por turma"
                            className="-mx-4 mb-5 flex gap-2 overflow-x-auto px-4 pb-1 sm:mx-0 sm:flex-wrap sm:px-0"
                        >
                            <Chip
                                href={href({ turma: '' })}
                                active={turma === ''}
                            >
                                Todas as turmas
                            </Chip>
                            {groups.map((g) => (
                                <Chip
                                    key={g.id}
                                    href={href({ turma: String(g.id) })}
                                    active={turma === String(g.id)}
                                >
                                    {g.name}
                                    <span className="tabular-nums opacity-70">
                                        {g.count}
                                    </span>
                                </Chip>
                            ))}
                            {noGroupCount > 0 && (
                                <Chip
                                    href={href({ turma: 'sem' })}
                                    active={turma === 'sem'}
                                >
                                    Sem turma
                                    <span className="tabular-nums opacity-70">
                                        {noGroupCount}
                                    </span>
                                </Chip>
                            )}
                        </div>

                        {untaggedCount > 0 && (
                            <div
                                className={cn(
                                    'mb-5 flex flex-col gap-3 rounded-card border px-4 py-3 sm:flex-row sm:items-center sm:justify-between',
                                    hideUntagged
                                        ? 'border-warning bg-warning/10'
                                        : 'border-border bg-surface',
                                )}
                            >
                                <p className="flex items-start gap-2 font-body text-sm text-foreground">
                                    <Icon
                                        name={hideUntagged ? 'alert' : 'eye'}
                                        size={18}
                                        className="mt-0.5 shrink-0"
                                    />
                                    {hideUntagged
                                        ? `${untaggedLabel} fora da galeria e da venda.`
                                        : `${untaggedLabel} em "Outras fotos" na galeria, à venda.`}
                                </p>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={toggleUntagged}
                                    disabled={savingHidden}
                                    className="w-full shrink-0 sm:w-auto"
                                >
                                    {hideUntagged
                                        ? 'Mostrar na galeria'
                                        : 'Ocultar da galeria'}
                                </Button>
                            </div>
                        )}

                        {filtering && (
                            <p className="mb-3 font-body text-sm text-muted-foreground">
                                {photos.total ?? photos.data.length} fotos com
                                esses filtros.{' '}
                                <Link
                                    href={base}
                                    preserveScroll
                                    className="underline underline-offset-4 hover:text-foreground"
                                >
                                    Limpar filtros
                                </Link>
                            </p>
                        )}
                        {photos.data.length === 0 ? (
                            <p className="py-10 text-center font-body text-sm text-muted-foreground">
                                Nenhuma foto com esses filtros.
                            </p>
                        ) : (
                            <ul className="grid grid-cols-2 gap-3 sm:grid-cols-3 md:grid-cols-4 xl:grid-cols-6">
                                {photos.data.map((photo) => (
                                    <li
                                        key={photo.id}
                                        className="overflow-hidden rounded-card border border-border bg-surface"
                                    >
                                        <div className="relative aspect-[4/3] bg-surface-2">
                                            {(!photo.forSale ||
                                                photo.suggestions > 0) && (
                                                <div className="absolute top-1.5 left-1.5 flex flex-wrap gap-1">
                                                    {!photo.forSale && (
                                                        <span className="rounded-badge bg-bg/90 px-1.5 py-0.5 font-body text-[11px] font-semibold text-foreground">
                                                            Oculta
                                                        </span>
                                                    )}
                                                    {photo.suggestions > 0 && (
                                                        <span className="rounded-badge bg-accent px-1.5 py-0.5 font-body text-[11px] font-semibold text-accent-fg">
                                                            {photo.suggestions}{' '}
                                                            {photo.suggestions ===
                                                            1
                                                                ? 'sugestão'
                                                                : 'sugestões'}
                                                        </span>
                                                    )}
                                                </div>
                                            )}
                                            <img
                                                src={photo.thumb}
                                                alt={photo.filename}
                                                loading="lazy"
                                                className="size-full object-cover"
                                            />
                                        </div>
                                        <div className="space-y-1 px-2.5 py-2">
                                            <p
                                                className="truncate font-mono text-[11px] text-muted-foreground"
                                                title={photo.filename}
                                            >
                                                {photo.filename}
                                            </p>
                                            <p className="truncate font-body text-xs text-foreground">
                                                {photo.group ?? (
                                                    <span className="text-faint">
                                                        Sem turma
                                                    </span>
                                                )}
                                            </p>
                                            <p
                                                className="flex items-center gap-1 truncate font-body text-xs text-faint"
                                                title={photo.people.join(', ')}
                                            >
                                                <Icon name="users" size={12} />
                                                {photo.people.length === 0
                                                    ? 'Ninguém marcado'
                                                    : photo.people.join(', ')}
                                            </p>
                                            {photo.hidden || photo.forSale ? (
                                                <button
                                                    type="button"
                                                    disabled={
                                                        busyPhoto === photo.id
                                                    }
                                                    onClick={() =>
                                                        setHidden(
                                                            photo,
                                                            !photo.hidden,
                                                        )
                                                    }
                                                    className="mt-1 font-body text-xs font-semibold text-accent-text underline-offset-4 hover:underline disabled:opacity-50"
                                                >
                                                    {photo.hidden
                                                        ? 'Colocar à venda'
                                                        : 'Tirar da venda'}
                                                </button>
                                            ) : (
                                                <p className="mt-1 font-body text-[11px] text-faint">
                                                    Fora da venda: sem criança
                                                    marcada
                                                </p>
                                            )}
                                        </div>
                                    </li>
                                ))}
                            </ul>
                        )}
                        <Pagination links={photos.links} />
                    </>
                )}
            </PhotoGalleryShell>
        </>
    );
}
