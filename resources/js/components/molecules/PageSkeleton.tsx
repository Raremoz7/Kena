import { cn } from '@/lib/utils';

const bar = 'animate-pulse rounded-full bg-surface-2';

function Bar({ className }: { className?: string }) {
    return <span className={cn('block', bar, className)} />;
}

/** Cabecalho de pagina (titulo + subtitulo + acao). */
function HeaderSkeleton() {
    return (
        <div className="flex items-end justify-between gap-4">
            <div className="min-w-0 flex-1 space-y-3">
                <Bar className="h-7 w-48 max-w-full" />
                <Bar className="h-3 w-72 max-w-full" />
            </div>
            <span className="hidden h-10 w-32 animate-pulse rounded-btn bg-surface-2 sm:block" />
        </div>
    );
}

/** Painel: cabecalho, linha de cards de numeros e tabela. */
function AdminSkeleton() {
    return (
        <div className="space-y-8 p-4 md:p-8">
            <HeaderSkeleton />
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {Array.from({ length: 4 }).map((_, i) => (
                    <div
                        key={i}
                        className="rounded-card border border-border bg-surface p-4"
                    >
                        <Bar className="h-2.5 w-20" />
                        <Bar className="mt-4 h-7 w-24" />
                    </div>
                ))}
            </div>
            <div className="overflow-hidden rounded-card border border-border bg-surface">
                <div className="border-b border-border px-4 py-3">
                    <Bar className="h-3 w-32" />
                </div>
                {Array.from({ length: 6 }).map((_, i) => (
                    <div
                        key={i}
                        className="flex items-center gap-4 border-b border-border px-4 py-4 last:border-0"
                    >
                        <span className="size-9 shrink-0 animate-pulse rounded-btn bg-surface-2" />
                        <div className="min-w-0 flex-1 space-y-2">
                            <Bar className="h-3 w-1/3" />
                            <Bar className="h-2.5 w-1/2" />
                        </div>
                        <Bar className="hidden h-3 w-16 sm:block" />
                    </div>
                ))}
            </div>
        </div>
    );
}

/** Loja do comprador: cabecalho e grade de cards. */
function BuyerSkeleton() {
    return (
        <div className="mx-auto w-full max-w-6xl space-y-8 px-4 py-8 md:px-6">
            <HeaderSkeleton />
            <div className="grid gap-5 sm:grid-cols-2 lg:grid-cols-3">
                {Array.from({ length: 6 }).map((_, i) => (
                    <div
                        key={i}
                        className="overflow-hidden rounded-card border border-border bg-surface"
                    >
                        <div className="h-40 animate-pulse bg-surface-2" />
                        <div className="space-y-3 p-5">
                            <Bar className="h-2.5 w-20" />
                            <Bar className="h-5 w-3/4" />
                            <Bar className="h-3 w-1/2" />
                        </div>
                    </div>
                ))}
            </div>
        </div>
    );
}

/**
 * Placeholder exibido no lugar da pagina enquanto a proxima carrega, para o
 * clique dar retorno imediato em vez de parecer travado.
 */
export function PageSkeleton({ variant }: { variant: 'admin' | 'buyer' }) {
    return (
        <div role="status" aria-busy="true" aria-label="Carregando">
            <span className="sr-only">Carregando</span>
            <div aria-hidden="true">
                {variant === 'admin' ? <AdminSkeleton /> : <BuyerSkeleton />}
            </div>
        </div>
    );
}
