import type { ReactNode } from 'react';
import { cn } from '@/lib/utils';

/**
 * Grade padrão dos formulários do painel: duas colunas no desktop (a partir
 * de lg) e uma só no celular. Cada filho costuma ser um FormSection; use
 * `span` num filho com `lg:col-span-2` para ocupar a linha toda.
 */
export function FormColumns({
    children,
    className,
}: {
    children: ReactNode;
    className?: string;
}) {
    return (
        <div
            className={cn(
                'grid items-start gap-5 lg:grid-cols-2 lg:gap-6',
                className,
            )}
        >
            {children}
        </div>
    );
}

/** Cartão de um grupo de campos, com título e descrição opcionais. */
export function FormSection({
    title,
    description,
    wide,
    children,
    className,
}: {
    title?: string;
    description?: ReactNode;
    /** Ocupa as duas colunas no desktop. */
    wide?: boolean;
    children: ReactNode;
    className?: string;
}) {
    return (
        <section
            className={cn(
                'flex flex-col gap-4 rounded-card border border-border bg-surface p-4 sm:p-6',
                wide && 'lg:col-span-2',
                className,
            )}
        >
            {(title || description) && (
                <header>
                    {title && (
                        <h2 className="font-display text-display-sm text-foreground uppercase">
                            {title}
                        </h2>
                    )}
                    {description && (
                        <p className="mt-1 font-body text-sm text-muted-foreground">
                            {description}
                        </p>
                    )}
                </header>
            )}
            {children}
        </section>
    );
}

/** Dois campos lado a lado a partir de sm; um embaixo do outro no celular. */
export function FieldRow({
    children,
    className,
}: {
    children: ReactNode;
    className?: string;
}) {
    return (
        <div className={cn('grid gap-4 sm:grid-cols-2', className)}>
            {children}
        </div>
    );
}
