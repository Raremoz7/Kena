import { Link, router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/atoms/Button';
import { Icon } from '@/components/atoms/Icon';
import { Input } from '@/components/atoms/Input';
import { FormField } from '@/components/molecules/FormField';
import { folderId } from '@/components/organisms/photos/DriveImportSection';
import { cn } from '@/lib/utils';

export interface FacesState {
    available: boolean;
    hasFolder: boolean;
    references: number;
    status: 'queued' | 'running' | 'done' | 'failed' | null;
    finishedAt: string | null;
    error: string | null;
    progress: {
        stage: 'referencias' | 'fotos' | 'comparando';
        done: number;
        total: number | null;
        current: string | null;
        elapsed: number;
    } | null;
    result: {
        references: number;
        faces: number;
        auto: number;
        suggested: number;
        people: number;
        noFace: string[];
        ignored: string[];
    } | null;
}

const STAGE_TITLE: Record<'referencias' | 'fotos' | 'comparando', string> = {
    referencias: 'Lendo as fotos de referência',
    fotos: 'Procurando rostos nas fotos',
    comparando: 'Comparando os rostos',
};

/** Tempo restante a partir do ritmo médio até aqui. */
function remaining(
    done: number,
    total: number,
    elapsed: number,
): string | null {
    if (done < 2 || elapsed < 1 || done >= total) {
        return null;
    }

    const seconds = ((total - done) * elapsed) / done;

    if (seconds < 60) {
        return 'menos de 1 min';
    }

    const minutes = Math.round(seconds / 60);

    return minutes < 60
        ? `cerca de ${minutes} min`
        : `cerca de ${Math.floor(minutes / 60)} h ${minutes % 60} min`;
}

/** Andamento do reconhecimento: fila, referências, rostos e comparação. */
function FaceProgress({ faces }: { faces: FacesState }) {
    const p = faces.progress;
    const total = p?.total ?? null;
    const known = total !== null && total > 0;
    const percent = known
        ? Math.min(100, Math.round((p!.done / total) * 100))
        : 0;

    let title: string;

    if (faces.status === 'queued') {
        title = 'Na fila, começa em instantes…';
    } else if (p) {
        title = STAGE_TITLE[p.stage];
    } else {
        title = 'Preparando o reconhecimento…';
    }

    const eta = known && p ? remaining(p.done, total, p.elapsed) : null;

    return (
        <div
            role="status"
            aria-live="polite"
            className="flex flex-col gap-2.5 rounded-card border border-border bg-bg px-4 py-3"
        >
            <div className="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1">
                <p className="flex items-center gap-2 font-body text-sm font-medium text-foreground">
                    <Icon
                        name="users"
                        size={16}
                        className="shrink-0 text-accent"
                    />
                    {title}
                </p>
                {known && (
                    <p className="font-body text-sm text-muted-foreground tabular-nums">
                        {percent}%{eta && ` · ${eta}`}
                    </p>
                )}
            </div>

            <div
                role="progressbar"
                aria-label="Andamento do reconhecimento"
                aria-valuemin={0}
                aria-valuemax={100}
                aria-valuenow={known ? percent : undefined}
                className="relative h-2 overflow-hidden rounded-full bg-surface-2"
            >
                {known ? (
                    <div
                        className="h-full rounded-full bg-accent transition-[width] duration-700 ease-out"
                        style={{ width: `${Math.max(percent, 2)}%` }}
                    />
                ) : (
                    <div className="absolute inset-y-0 w-1/3 animate-[import-slide_1.4s_ease-in-out_infinite] rounded-full bg-accent/70" />
                )}
            </div>

            {p && known && (
                <div className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 font-body text-xs text-muted-foreground">
                    <p className="tabular-nums">
                        {p.done} de {total}
                    </p>
                    {p.current && p.done < total && (
                        <p
                            className="max-w-full truncate font-mono text-[11px] text-faint sm:max-w-80"
                            title={p.current}
                        >
                            {p.current}
                        </p>
                    )}
                </div>
            )}
        </div>
    );
}

interface Props {
    faces: FacesState;
    eventId: number;
    value: string;
    savedValue: string;
    onChange: (value: string) => void;
    error?: string;
}

/**
 * Pasta com uma foto de cada criança e botão para rodar o reconhecimento.
 * O andamento e o último resultado aparecem no mesmo cartão.
 */
export function FaceRecognitionSection({
    faces,
    eventId,
    value,
    savedValue,
    onChange,
    error,
}: Props) {
    const [starting, setStarting] = useState(false);
    const running = faces.status === 'queued' || faces.status === 'running';
    const unsaved = folderId(value) !== folderId(savedValue);

    // Enquanto o motor trabalha, pergunta o andamento a cada poucos segundos.
    useEffect(() => {
        if (!running) {
            return;
        }

        const timer = setInterval(
            () => router.reload({ only: ['faces'] }),
            1500,
        );

        return () => clearInterval(timer);
    }, [running]);

    function recognize() {
        router.post(
            `/organizadores/fotos/${eventId}/reconhecer-rostos`,
            {},
            {
                preserveScroll: true,
                onStart: () => setStarting(true),
                onFinish: () => setStarting(false),
            },
        );
    }

    const disabled =
        !faces.available ||
        (!faces.hasFolder && faces.references === 0) ||
        unsaved ||
        running ||
        starting;

    return (
        <section className="flex flex-col gap-4 rounded-card border border-border bg-surface p-4 sm:p-6">
            <div>
                <h2 className="font-display text-display-sm text-foreground uppercase">
                    Reconhecimento de rostos
                </h2>
                <p className="mt-1 font-body text-sm text-muted-foreground">
                    Coloque numa pasta do Drive uma foto de cada criança, com o
                    nome dela no nome do arquivo (ex.: Alice Braga.jpg). O Kena
                    acha cada uma nas fotos do espetáculo. Tudo roda no nosso
                    servidor, as fotos não saem do Kena.
                </p>
            </div>

            {!faces.available && (
                <p
                    role="status"
                    className="flex items-start gap-2 rounded-card border border-warning bg-warning/10 px-4 py-3 font-body text-sm text-foreground"
                >
                    <Icon name="alert" size={18} className="mt-0.5 shrink-0" />
                    <span>
                        O reconhecimento de rostos ainda não está instalado
                        neste servidor.
                    </span>
                </p>
            )}

            <FormField
                label="Pasta com a foto de cada criança"
                htmlFor="faces_folder"
                helper={
                    faces.available
                        ? 'Compartilhe a pasta com o mesmo e-mail acima.'
                        : undefined
                }
                error={error}
            >
                <Input
                    id="faces_folder"
                    inputMode="url"
                    value={value}
                    onChange={(e) => onChange(e.target.value)}
                    placeholder="https://drive.google.com/drive/folders/..."
                />
            </FormField>

            {faces.available && (
                <>
                    <div className="flex flex-wrap items-center gap-3">
                        <Button
                            type="button"
                            variant="secondary"
                            onClick={recognize}
                            disabled={disabled}
                        >
                            {running ? 'Reconhecendo…' : 'Reconhecer rostos'}
                        </Button>
                        {unsaved && (
                            <span className="font-body text-xs text-faint">
                                Salve as alterações para reconhecer a pasta
                                nova.
                            </span>
                        )}
                    </div>

                    {running && <FaceProgress faces={faces} />}

                    {faces.status === 'failed' && faces.error && (
                        <p
                            role="alert"
                            className="rounded-card border border-danger bg-danger/10 px-4 py-3 font-body text-sm text-danger-text"
                        >
                            {faces.error}
                        </p>
                    )}

                    {faces.status === 'done' && faces.result && (
                        <div
                            role="status"
                            className="flex flex-col gap-2 rounded-card border border-border bg-bg px-4 py-3"
                        >
                            <p className="font-body text-sm text-foreground">
                                Último reconhecimento
                                {faces.finishedAt
                                    ? ` (${faces.finishedAt})`
                                    : ''}
                                : <strong>{faces.result.references}</strong>{' '}
                                crianças com referência,{' '}
                                <strong>{faces.result.faces}</strong> rostos
                                achados, <strong>{faces.result.auto}</strong>{' '}
                                marcados sozinhos,{' '}
                                <strong>{faces.result.suggested}</strong> para
                                conferir.
                            </p>
                            <Link
                                href={`/organizadores/fotos/${eventId}/pessoas`}
                                className={cn(
                                    'inline-flex items-center gap-1 font-body text-sm text-accent-text hover:underline',
                                )}
                            >
                                Conferir por criança
                                <Icon name="arrow-right" size={14} />
                            </Link>
                            {faces.result.noFace.length > 0 && (
                                <p className="font-body text-xs text-danger-text">
                                    Sem rosto encontrado:{' '}
                                    {faces.result.noFace
                                        .slice(0, 20)
                                        .join(', ')}
                                    {faces.result.noFace.length > 20
                                        ? ` e mais ${faces.result.noFace.length - 20}`
                                        : ''}
                                </p>
                            )}
                            {faces.result.ignored.length > 0 && (
                                <p className="font-body text-xs text-muted-foreground">
                                    Ignorados (sem nome no arquivo ou subpasta):{' '}
                                    {faces.result.ignored
                                        .slice(0, 20)
                                        .join(', ')}
                                    {faces.result.ignored.length > 20
                                        ? ` e mais ${faces.result.ignored.length - 20}`
                                        : ''}
                                </p>
                            )}
                        </div>
                    )}
                </>
            )}
        </section>
    );
}
