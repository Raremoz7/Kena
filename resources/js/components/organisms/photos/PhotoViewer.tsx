import * as Dialog from '@radix-ui/react-dialog';
import { useEffect, useRef } from 'react';
import type { PointerEvent as ReactPointerEvent } from 'react';
import { Icon } from '@/components/atoms/Icon';
import { cn } from '@/lib/utils';

export interface ViewerPhoto {
    id: number;
    src: string;
    caption: string;
    /** Retângulo do rosto em frações [x, y, w, h], desenhado sobre a foto. */
    box?: [number, number, number, number];
}

interface PhotoViewerProps {
    photos: ViewerPhoto[];
    index: number | null;
    onIndexChange: (index: number | null) => void;
}

/**
 * Foto em tela cheia no painel: setas e teclado no desktop, arrastar para o
 * lado no celular, Esc ou X para fechar.
 */
export function PhotoViewer({
    photos,
    index,
    onIndexChange,
}: PhotoViewerProps) {
    const open = index !== null && photos[index] !== undefined;
    const photo = open ? photos[index] : null;
    const startX = useRef<number | null>(null);

    const go = (delta: number) => {
        if (index === null) {
            return;
        }

        const next = index + delta;

        if (next >= 0 && next < photos.length) {
            onIndexChange(next);
        }
    };

    useEffect(() => {
        if (!open) {
            return;
        }

        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'ArrowRight') {
                go(1);
            } else if (e.key === 'ArrowLeft') {
                go(-1);
            }
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    });

    // Pré-carrega as vizinhas: a troca fica instantânea.
    useEffect(() => {
        if (index === null) {
            return;
        }

        [photos[index - 1], photos[index + 1]].forEach((p) => {
            if (p) {
                new Image().src = p.src;
            }
        });
    }, [index, photos]);

    function onPointerDown(e: ReactPointerEvent) {
        startX.current = e.clientX;
    }

    function onPointerUp(e: ReactPointerEvent) {
        if (startX.current === null) {
            return;
        }

        const dx = e.clientX - startX.current;
        startX.current = null;

        if (Math.abs(dx) > 50) {
            go(dx < 0 ? 1 : -1);
        }
    }

    return (
        <Dialog.Root
            open={open}
            onOpenChange={(o) => !o && onIndexChange(null)}
        >
            <Dialog.Portal>
                <Dialog.Overlay className="fixed inset-0 z-[80] bg-[rgb(11_8_9)] data-[state=open]:animate-in data-[state=open]:fade-in" />
                <Dialog.Content
                    aria-describedby={undefined}
                    className="fixed inset-0 z-[80] flex flex-col text-white outline-none data-[state=open]:animate-in data-[state=open]:fade-in"
                >
                    <Dialog.Title className="sr-only">
                        {photo?.caption ?? 'Foto'}
                    </Dialog.Title>

                    <div className="flex items-center justify-between gap-4 px-4 pt-[max(0.75rem,env(safe-area-inset-top))] pb-2 sm:px-6">
                        <span className="min-w-0 truncate font-body text-sm text-white/70">
                            <span className="tabular-nums">
                                {index !== null ? index + 1 : 0}
                            </span>
                            <span className="text-white/40">
                                {' '}
                                de {photos.length}
                            </span>
                            {photo && (
                                <span className="ml-3 text-white/50">
                                    {photo.caption}
                                </span>
                            )}
                        </span>
                        <Dialog.Close
                            aria-label="Fechar"
                            className="inline-flex size-10 shrink-0 items-center justify-center rounded-full text-white/80 transition-colors hover:bg-white/10 hover:text-white focus-visible:ring-2 focus-visible:ring-white focus-visible:outline-none"
                        >
                            <Icon name="close" size={20} />
                        </Dialog.Close>
                    </div>

                    <div
                        className="relative flex min-h-0 flex-1 touch-pan-y items-center justify-center px-2 pb-4 select-none sm:px-20"
                        onPointerDown={onPointerDown}
                        onPointerUp={onPointerUp}
                    >
                        {photo && (
                            <div
                                key={photo.id}
                                className="relative grid max-h-full max-w-full animate-in duration-200 fade-in"
                            >
                                <img
                                    src={photo.src}
                                    alt=""
                                    draggable={false}
                                    className="max-h-[calc(100dvh-5rem)] max-w-full rounded-[4px] object-contain"
                                />
                                {photo.box && (
                                    <span
                                        aria-hidden="true"
                                        className="pointer-events-none absolute rounded-sm border-2 border-accent"
                                        style={{
                                            left: `${photo.box[0] * 100}%`,
                                            top: `${photo.box[1] * 100}%`,
                                            width: `${photo.box[2] * 100}%`,
                                            height: `${photo.box[3] * 100}%`,
                                        }}
                                    />
                                )}
                            </div>
                        )}
                        {[-1, 1].map((d) => (
                            <button
                                key={d}
                                type="button"
                                onClick={() => go(d)}
                                disabled={
                                    index === null ||
                                    index + d < 0 ||
                                    index + d >= photos.length
                                }
                                aria-label={
                                    d < 0 ? 'Foto anterior' : 'Próxima foto'
                                }
                                className={cn(
                                    'absolute top-1/2 hidden size-12 -translate-y-1/2 items-center justify-center rounded-full bg-white/10 text-white transition-all hover:bg-white/20 focus-visible:ring-2 focus-visible:ring-white focus-visible:outline-none disabled:opacity-0 sm:flex',
                                    d < 0 ? 'left-4' : 'right-4',
                                )}
                            >
                                <Icon
                                    name={
                                        d < 0 ? 'chevron-left' : 'chevron-right'
                                    }
                                    size={22}
                                />
                            </button>
                        ))}
                    </div>
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}
