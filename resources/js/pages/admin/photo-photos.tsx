import { Head, Link, router, usePage } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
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
import { veludoToast } from '@/lib/veludo/toast';

interface PhotoRow {
    id: number;
    filename: string;
    thumb: string;
    preview: string;
    group: string | null;
    people: string[];
    tags: { id: number; name: string }[];
    suggested: { id: number; name: string }[];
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
    personIds: number[];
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

const normalize = (s: string) =>
    s
        .normalize('NFD')
        .replace(/\p{Diacritic}/gu, '')
        .toLowerCase()
        .trim();

const MENU_CLASS =
    'absolute left-0 right-0 z-30 mt-1 max-h-60 min-w-40 overflow-y-auto rounded-card border border-border-strong bg-bg p-1 shadow-lg';

const menuClass = (up?: boolean) =>
    cn(MENU_CLASS, up && 'bottom-full mt-0 mb-1');

const Chevron = ({ open }: { open?: boolean }) => (
    <svg
        viewBox="0 0 24 24"
        width="16"
        height="16"
        fill="none"
        stroke="currentColor"
        strokeWidth="2"
        strokeLinecap="round"
        strokeLinejoin="round"
        aria-hidden="true"
        className={cn('shrink-0 transition-transform', open && 'rotate-180')}
    >
        <path d="M6 9l6 6 6-6" />
    </svg>
);

/** Quadrado de seleção da foto: grande o bastante para o dedo, vinho quando marcado. */
function SelectSquare({
    checked,
    onToggle,
    label,
}: {
    checked: boolean;
    onToggle: (shift: boolean) => void;
    label: string;
}) {
    return (
        <label
            title="Shift + clique marca um intervalo"
            className="absolute top-1.5 right-1.5 z-10 flex size-8 cursor-pointer items-center justify-center"
        >
            <input
                type="checkbox"
                checked={checked}
                onChange={() => {}}
                onClick={(e) => onToggle(e.shiftKey)}
                aria-label={label}
                className="peer sr-only"
            />
            <span
                className={cn(
                    'flex size-6 items-center justify-center rounded-[7px] border-2 border-white bg-black/35 text-accent-fg shadow-md backdrop-blur-sm transition-all',
                    'hover:scale-110 hover:bg-black/50',
                    'peer-checked:border-accent peer-checked:bg-accent',
                    'peer-focus-visible:ring-2 peer-focus-visible:ring-accent peer-focus-visible:ring-offset-2',
                    '[&_svg]:scale-50 [&_svg]:opacity-0 [&_svg]:transition-all peer-checked:[&_svg]:scale-100 peer-checked:[&_svg]:opacity-100',
                )}
            >
                <Icon name="check" size={14} strokeWidth={3} />
            </span>
        </label>
    );
}

/** Troca de quantidade por página: botão que abre uma lista, no lugar do select nativo. */
function PerPageSelect({
    value,
    options,
    onChange,
    up,
}: {
    value: number;
    options: number[];
    onChange: (n: number) => void;
    up?: boolean;
}) {
    const [open, setOpen] = useState(false);

    return (
        <div
            className="relative"
            onBlur={(e) => {
                if (!e.currentTarget.contains(e.relatedTarget)) {
                    setOpen(false);
                }
            }}
            onKeyDown={(e) => e.key === 'Escape' && setOpen(false)}
        >
            <button
                type="button"
                aria-haspopup="listbox"
                aria-expanded={open}
                onClick={() => setOpen((o) => !o)}
                className="inline-flex min-h-9 min-w-20 items-center justify-between gap-2 rounded-btn border border-border-strong bg-bg px-3 font-body text-sm font-semibold text-foreground transition-colors outline-none hover:bg-surface-2 focus-visible:ring-[3px] focus-visible:ring-accent/20"
            >
                {value}
                <Chevron open={open} />
            </button>
            {open && (
                <ul
                    role="listbox"
                    className={cn(menuClass(up), 'right-auto w-28')}
                >
                    {options.map((n) => (
                        <li key={n} role="option" aria-selected={n === value}>
                            <button
                                type="button"
                                onClick={() => {
                                    setOpen(false);

                                    if (n !== value) {
                                        onChange(n);
                                    }
                                }}
                                className={cn(
                                    'flex w-full items-center justify-between rounded-btn px-3 py-2 text-left font-body text-sm transition-colors outline-none hover:bg-surface-2 focus-visible:bg-surface-2',
                                    n === value
                                        ? 'font-semibold text-accent-text'
                                        : 'text-foreground',
                                )}
                            >
                                {n}
                                {n === value && <Icon name="check" size={14} />}
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

/**
 * Campo de nome com lista de sugestões própria: digita parte do nome, sem
 * acento ou maiúscula, e escolhe com o mouse ou com as setas e Enter. `onPick`
 * recebe o id quando o texto bate com uma criança (ou é o único nome que contém
 * o texto) e null caso contrário. Com `commitOnPick`, marca ao escolher e limpa o campo.
 */
function PersonAutocomplete({
    people,
    onPick,
    onEnter,
    placeholder,
    ariaLabel,
    className,
    commitOnPick = false,
    up = false,
}: {
    people: { id: number; name: string }[];
    onPick: (id: number | null) => void;
    onEnter?: () => void;
    placeholder: string;
    ariaLabel: string;
    className: string;
    commitOnPick?: boolean;
    up?: boolean;
}) {
    const [text, setText] = useState('');
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    const q = normalize(text);
    const matches = people.filter((p) => normalize(p.name).includes(q));
    const chosen = people.find((p) => normalize(p.name) === q);

    function resolve(value: string): number | null {
        const n = normalize(value);

        if (n === '') {
            return null;
        }

        const exact = people.find((p) => normalize(p.name) === n);

        if (exact) {
            return exact.id;
        }

        const found = people.filter((p) => normalize(p.name).includes(n));

        return found.length === 1 ? found[0].id : null;
    }

    function pick(p: { id: number; name: string }) {
        setOpen(false);
        onPick(p.id);
        setText(commitOnPick ? '' : p.name);
    }

    return (
        <div className="relative">
            <input
                type="text"
                role="combobox"
                aria-expanded={open}
                aria-autocomplete="list"
                value={text}
                placeholder={placeholder}
                aria-label={ariaLabel}
                autoComplete="off"
                onFocus={() => setOpen(true)}
                onBlur={() => setOpen(false)}
                onChange={(e) => {
                    setText(e.target.value);
                    setOpen(true);
                    setActive(0);

                    if (!commitOnPick) {
                        onPick(resolve(e.target.value));
                    }
                }}
                onKeyDown={(e) => {
                    if (e.key === 'Escape') {
                        setOpen(false);
                    } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                        e.preventDefault();
                        setOpen(true);
                        setActive((a) =>
                            Math.max(
                                0,
                                Math.min(
                                    matches.length - 1,
                                    a + (e.key === 'ArrowDown' ? 1 : -1),
                                ),
                            ),
                        );
                    } else if (e.key === 'Enter') {
                        e.preventDefault();
                        const target =
                            open && matches[active]
                                ? matches[active]
                                : people.find((p) => p.id === resolve(text));

                        if (target) {
                            const was =
                                !commitOnPick && chosen?.id === target.id;
                            pick(target);

                            // Já escolhida e Enter de novo: confirma a marcação em lote.
                            if (was) {
                                onEnter?.();
                            }
                        } else if (!commitOnPick) {
                            onEnter?.();
                        }
                    }
                }}
                className={className}
            />
            {open && (
                <ul role="listbox" className={menuClass(up)}>
                    {matches.length === 0 ? (
                        <li className="px-3 py-2 font-body text-sm text-muted-foreground">
                            Nenhuma criança com esse nome
                        </li>
                    ) : (
                        matches.map((p, i) => (
                            <li
                                key={p.id}
                                role="option"
                                aria-selected={chosen?.id === p.id}
                            >
                                <button
                                    type="button"
                                    tabIndex={-1}
                                    // mousedown antes do blur do campo: a lista não fecha antes do clique.
                                    onMouseDown={(e) => {
                                        e.preventDefault();
                                        pick(p);
                                    }}
                                    onMouseEnter={() => setActive(i)}
                                    className={cn(
                                        'flex w-full items-center justify-between gap-2 rounded-btn px-3 py-2 text-left font-body text-sm text-foreground transition-colors',
                                        i === active && 'bg-surface-2',
                                    )}
                                >
                                    <span className="truncate">{p.name}</span>
                                    {chosen?.id === p.id && (
                                        <Icon
                                            name="check"
                                            size={14}
                                            className="shrink-0 text-accent-text"
                                        />
                                    )}
                                </button>
                            </li>
                        ))
                    )}
                </ul>
            )}
        </div>
    );
}

type NamedPerson = { id: number; name: string };
type Unresolved = { text: string; hint: string };

/** Tira numeração e marcadores de uma linha colada ("1. Ana", "- Ana"). */
const cleanLine = (s: string) =>
    s.replace(/^\s*(?:[-*•]+|\d+\s*[.)\-:])\s*/, '').trim();

/**
 * Reconhece uma lista de nomes colada (um por linha ou separados por vírgula).
 * Nome igual ou que só uma criança contém vira marcação; os demais voltam
 * como pendência, com o motivo.
 */
function parseNames(raw: string, people: NamedPerson[]) {
    const found: NamedPerson[] = [];
    const pending: Unresolved[] = [];
    const seen = new Set<string>();

    for (const piece of raw.split(/[\n\r,;]+/)) {
        const text = cleanLine(piece);
        const q = normalize(text);

        if (q === '' || seen.has(q)) {
            continue;
        }

        seen.add(q);
        const exact = people.find((p) => normalize(p.name) === q);
        const matches = exact
            ? [exact]
            : people.filter((p) => normalize(p.name).includes(q));

        if (matches.length === 1) {
            found.push(matches[0]);
        } else if (matches.length === 0) {
            pending.push({ text, hint: 'não encontrada' });
        } else {
            pending.push({
                text,
                hint: `mais de uma: ${matches
                    .slice(0, 3)
                    .map((m) => m.name)
                    .join(', ')}${matches.length > 3 ? '…' : ''}`,
            });
        }
    }

    return { found, pending };
}

/**
 * Escolha de várias crianças para marcar de uma vez: digita e escolhe na lista,
 * ou cola uma lista de nomes. Cada criança vira uma etiqueta que pode ser tirada;
 * nomes sem par ficam à vista para corrigir.
 */
function NameListPicker({
    people,
    chosen,
    onChange,
    onSubmit,
    groups,
    last,
}: {
    people: NamedPerson[];
    chosen: NamedPerson[];
    onChange: (next: NamedPerson[]) => void;
    onSubmit: () => void;
    groups: Group[];
    last: NamedPerson[];
}) {
    const [groupOpen, setGroupOpen] = useState(false);
    const [text, setText] = useState('');
    const [open, setOpen] = useState(false);
    const [active, setActive] = useState(0);
    const [pending, setPending] = useState<Unresolved[]>([]);
    const q = normalize(text);
    const matches = people.filter(
        (p) =>
            !chosen.some((c) => c.id === p.id) && normalize(p.name).includes(q),
    );

    function add(list: NamedPerson[]) {
        const merged = [...chosen];

        for (const p of list) {
            if (!merged.some((c) => c.id === p.id)) {
                merged.push(p);
            }
        }

        onChange(merged);
    }

    function absorb(raw: string) {
        const { found, pending: left } = parseNames(raw, people);
        add(found);
        setPending((cur) => [...cur, ...left]);
        setText('');
    }

    return (
        <div className="min-w-0 flex-1">
            <div className="relative">
                <input
                    type="text"
                    role="combobox"
                    aria-expanded={open}
                    aria-autocomplete="list"
                    value={text}
                    placeholder="Digite um nome ou cole a lista de crianças…"
                    aria-label="Crianças a marcar"
                    autoComplete="off"
                    onFocus={() => setOpen(true)}
                    onBlur={() => setOpen(false)}
                    onPaste={(e) => {
                        const pasted = e.clipboardData.getData('text');

                        // Uma lista (várias linhas ou vírgulas) é reconhecida de uma vez.
                        if (/[\n\r,;]/.test(pasted.trim())) {
                            e.preventDefault();
                            absorb(pasted);
                        }
                    }}
                    onChange={(e) => {
                        setText(e.target.value);
                        setOpen(true);
                        setActive(0);
                    }}
                    onKeyDown={(e) => {
                        if (e.key === 'Escape') {
                            setOpen(false);
                        } else if (
                            e.key === 'ArrowDown' ||
                            e.key === 'ArrowUp'
                        ) {
                            e.preventDefault();
                            setOpen(true);
                            setActive((a) =>
                                Math.max(
                                    0,
                                    Math.min(
                                        matches.length - 1,
                                        a + (e.key === 'ArrowDown' ? 1 : -1),
                                    ),
                                ),
                            );
                        } else if (e.key === 'Enter') {
                            e.preventDefault();

                            if (text.trim() !== '') {
                                const target = open
                                    ? matches[active]
                                    : undefined;

                                if (target) {
                                    add([target]);
                                    setText('');
                                } else {
                                    absorb(text);
                                }
                            } else if (chosen.length > 0) {
                                onSubmit();
                            }
                        }
                    }}
                    className="min-h-10 w-full rounded-btn border border-border-strong bg-bg px-3 font-body text-sm text-foreground"
                />
                {open && (
                    <ul role="listbox" className={MENU_CLASS}>
                        {matches.length === 0 ? (
                            <li className="px-3 py-2 font-body text-sm text-muted-foreground">
                                Nenhuma criança com esse nome
                            </li>
                        ) : (
                            matches.map((p, i) => (
                                <li
                                    key={p.id}
                                    role="option"
                                    aria-selected={false}
                                >
                                    <button
                                        type="button"
                                        tabIndex={-1}
                                        onMouseDown={(e) => {
                                            e.preventDefault();
                                            add([p]);
                                            setText('');
                                        }}
                                        onMouseEnter={() => setActive(i)}
                                        className={cn(
                                            'flex w-full items-center rounded-btn px-3 py-2 text-left font-body text-sm text-foreground transition-colors',
                                            i === active && 'bg-surface-2',
                                        )}
                                    >
                                        <span className="truncate">
                                            {p.name}
                                        </span>
                                    </button>
                                </li>
                            ))
                        )}
                    </ul>
                )}
            </div>
            <div className="mt-2 flex flex-wrap items-center gap-x-4 gap-y-1">
                {groups.some((g) => g.personIds.length > 0) && (
                    <div
                        className="relative"
                        onBlur={(e) => {
                            if (!e.currentTarget.contains(e.relatedTarget)) {
                                setGroupOpen(false);
                            }
                        }}
                        onKeyDown={(e) =>
                            e.key === 'Escape' && setGroupOpen(false)
                        }
                    >
                        <button
                            type="button"
                            aria-expanded={groupOpen}
                            onClick={() => setGroupOpen((o) => !o)}
                            className="inline-flex items-center gap-1 font-body text-xs font-semibold text-accent-text underline-offset-4 hover:underline"
                        >
                            Adicionar as crianças de uma turma
                            <Chevron open={groupOpen} />
                        </button>
                        {groupOpen && (
                            <ul
                                role="listbox"
                                className={cn(
                                    MENU_CLASS,
                                    'right-auto min-w-52',
                                )}
                            >
                                {groups
                                    .filter((g) => g.personIds.length > 0)
                                    .map((g) => (
                                        <li key={g.id}>
                                            <button
                                                type="button"
                                                onClick={() => {
                                                    add(
                                                        people.filter((p) =>
                                                            g.personIds.includes(
                                                                p.id,
                                                            ),
                                                        ),
                                                    );
                                                    setGroupOpen(false);
                                                }}
                                                className="flex w-full items-center justify-between gap-3 rounded-btn px-3 py-2 text-left font-body text-sm text-foreground transition-colors outline-none hover:bg-surface-2 focus-visible:bg-surface-2"
                                            >
                                                {g.name}
                                                <span className="text-xs text-muted-foreground tabular-nums">
                                                    {g.personIds.length}
                                                </span>
                                            </button>
                                        </li>
                                    ))}
                            </ul>
                        )}
                    </div>
                )}
                {last.length > 0 && chosen.length === 0 && (
                    <button
                        type="button"
                        onClick={() => add(last)}
                        className="font-body text-xs font-semibold text-accent-text underline-offset-4 hover:underline"
                    >
                        Usar as mesmas de antes ({last.length})
                    </button>
                )}
            </div>
            {(chosen.length > 0 || pending.length > 0) && (
                <ul className="mt-2 flex flex-wrap gap-1.5">
                    {chosen.map((p) => (
                        <li key={p.id}>
                            <button
                                type="button"
                                onClick={() =>
                                    onChange(
                                        chosen.filter((c) => c.id !== p.id),
                                    )
                                }
                                aria-label={`Tirar ${p.name}`}
                                className="inline-flex items-center gap-1 rounded-badge bg-accent px-2 py-1 font-body text-xs font-semibold text-accent-fg transition-opacity hover:opacity-85"
                            >
                                {p.name}
                                <Icon name="close" size={12} />
                            </button>
                        </li>
                    ))}
                    {pending.map((u, i) => (
                        <li key={`${u.text}-${i}`}>
                            <button
                                type="button"
                                onClick={() =>
                                    setPending((cur) =>
                                        cur.filter((_, j) => j !== i),
                                    )
                                }
                                aria-label={`Ignorar ${u.text}`}
                                className="inline-flex items-center gap-1 rounded-badge border border-warning bg-warning/10 px-2 py-1 font-body text-xs text-foreground transition-colors hover:bg-warning/20"
                            >
                                <span className="font-semibold">{u.text}</span>
                                <span className="text-muted-foreground">
                                    ({u.hint})
                                </span>
                                <Icon name="close" size={12} />
                            </button>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

/** Crianças marcadas na foto: todas à vista (quebram linha), cada uma com o x para tirar. */
function PhotoTags({
    photoId,
    tags,
}: {
    photoId: number;
    tags: NamedPerson[];
}) {
    const [all, setAll] = useState(false);
    const LIMIT = 3;
    const shown = all ? tags : tags.slice(0, LIMIT);

    if (tags.length === 0) {
        return (
            <p className="flex items-center gap-1 font-body text-xs text-faint">
                <Icon name="users" size={12} />
                Ninguém marcado
            </p>
        );
    }

    return (
        <ul className="flex flex-wrap gap-1">
            {shown.map((t) => (
                <li key={t.id}>
                    <button
                        type="button"
                        title={`Tirar ${t.name} desta foto`}
                        aria-label={`Tirar ${t.name} desta foto`}
                        onClick={() =>
                            router.delete(
                                `/organizadores/fotos/pessoas/${t.id}/fotos/${photoId}`,
                                { preserveScroll: true },
                            )
                        }
                        className="group inline-flex max-w-full items-center gap-1 rounded-badge bg-surface-2 px-1.5 py-0.5 font-body text-[11px] text-foreground transition-colors hover:bg-danger/10 hover:text-danger"
                    >
                        <span className="truncate">{t.name}</span>
                        <Icon
                            name="close"
                            size={10}
                            className="shrink-0 opacity-40 group-hover:opacity-100"
                        />
                    </button>
                </li>
            ))}
            {tags.length > LIMIT && (
                <li>
                    <button
                        type="button"
                        onClick={() => setAll((a) => !a)}
                        className="rounded-badge px-1.5 py-0.5 font-body text-[11px] font-semibold text-accent-text hover:underline"
                    >
                        {all ? 'ver menos' : `+${tags.length - LIMIT}`}
                    </button>
                </li>
            )}
        </ul>
    );
}

/** Sugestões pela vizinhança: quem estava na foto de antes e na de depois. Um clique aceita. */
function SuggestChips({
    suggested,
    onAccept,
    dark = false,
}: {
    suggested: NamedPerson[];
    onAccept: (p: NamedPerson) => void;
    dark?: boolean;
}) {
    if (suggested.length === 0) {
        return null;
    }

    return (
        <ul
            className="flex flex-wrap items-center gap-1"
            aria-label="Sugestões pela vizinhança"
        >
            <li
                className={cn(
                    'font-body text-[11px]',
                    dark ? 'text-white/60' : 'text-faint',
                )}
            >
                Pode ter:
            </li>
            {suggested.map((s) => (
                <li key={s.id}>
                    <button
                        type="button"
                        onClick={() => onAccept(s)}
                        title={`Marcar ${s.name} nesta foto`}
                        className="inline-flex items-center gap-0.5 rounded-badge border border-dashed border-accent px-1.5 py-0.5 font-body text-[11px] font-semibold text-accent-text transition-colors hover:bg-accent hover:text-accent-fg"
                    >
                        + {s.name}
                    </button>
                </li>
            ))}
        </ul>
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
                <Link href={`/organizadores/fotos/${eventId}`}>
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
                        `/organizadores/fotos/${eventId}/importar-drive`,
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
    taggablePeople,
    perPage,
    perPageOptions,
}: {
    taggablePeople: { id: number; name: string }[];
    perPage: number;
    perPageOptions: number[];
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
    const base = `/organizadores/fotos/${shell.event.id}/galeria`;
    const running = isRunning(drive);
    const [savingHidden, setSavingHidden] = useState(false);
    const [pickerOpen, setPickerOpen] = useState(false);
    const [busyPhoto, setBusyPhoto] = useState<number | null>(null);
    const [viewing, setViewing] = useState<number | null>(null);
    const [selected, setSelected] = useState<number[]>([]);
    const [tagPeople, setTagPeople] = useState<NamedPerson[]>([]);
    const [tagKey, setTagKey] = useState(0);
    const [tagging, setTagging] = useState(false);
    const [lastClicked, setLastClicked] = useState<number | null>(null);
    const [copyCount, setCopyCount] = useState(5);
    const viewed = viewing !== null ? photos.data[viewing] : undefined;
    const total = photos.data.length;

    useEffect(() => {
        if (viewing === null) {
            return;
        }

        const onKey = (e: KeyboardEvent) => {
            // Digitando o nome, as setas movem o cursor e a lista, não a foto.
            if ((e.target as HTMLElement).tagName === 'INPUT') {
                return;
            }

            const delta =
                e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
            const next = viewing + delta;

            if (delta !== 0 && next >= 0 && next < total) {
                setViewing(next);
            }
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [viewing, total]);

    // Shift + clique marca o intervalo entre o último clique e este.
    function toggleSelected(id: number, shift = false) {
        const ids = photos.data.map((p) => p.id);

        if (shift && lastClicked !== null && ids.includes(lastClicked)) {
            const a = ids.indexOf(lastClicked);
            const b = ids.indexOf(id);
            const range = ids.slice(Math.min(a, b), Math.max(a, b) + 1);
            setSelected((s) => [...new Set([...s, ...range])]);
        } else {
            setSelected((s) =>
                s.includes(id) ? s.filter((x) => x !== id) : [...s, id],
            );
        }

        setLastClicked(id);
    }

    const lastKey = `kena-fotos-ultima-lista-${shell.event.id}`;
    const [lastList, setLastList] = useState<NamedPerson[]>(() => {
        try {
            return JSON.parse(
                window.localStorage.getItem(lastKey) ?? '[]',
            ) as NamedPerson[];
        } catch {
            return [];
        }
    });

    /**
     * Marca pares foto + criança que ainda não existem, avisa e oferece Desfazer
     * (que tira só o que esta ação criou).
     */
    function applyPairs(
        pairs: [number, number][],
        message: string,
        after?: () => void,
    ) {
        const have = new Map(
            photos.data.map((p) => [p.id, new Set(p.tags.map((t) => t.id))]),
        );
        const fresh = pairs.filter(([ph, pe]) => !have.get(ph)?.has(pe));

        if (fresh.length === 0) {
            veludoToast.info(
                'Nada novo para marcar',
                'Essas crianças já estão nessas fotos.',
            );
            after?.();

            return;
        }

        const body = {
            pairs: fresh.map(([photo_id, person_id]) => ({
                photo_id,
                person_id,
            })),
        };

        router.post(`/organizadores/fotos/${shell.event.id}/marcar-pares`, body, {
            preserveScroll: true,
            onStart: () => setTagging(true),
            onSuccess: () => {
                after?.();
                veludoToast.success(message, undefined, {
                    label: 'Desfazer',
                    onClick: () =>
                        router.post(
                            `/organizadores/fotos/${shell.event.id}/desfazer-pares`,
                            body,
                            {
                                preserveScroll: true,
                                onSuccess: () =>
                                    veludoToast.info('Marcação desfeita'),
                            },
                        ),
                });
            },
            onFinish: () => setTagging(false),
        });
    }

    function tagSelected() {
        if (tagPeople.length === 0 || selected.length === 0 || tagging) {
            return;
        }

        const who =
            tagPeople.length === 1
                ? tagPeople[0].name
                : `${tagPeople.length} crianças`;

        applyPairs(
            selected.flatMap((ph) =>
                tagPeople.map((pe): [number, number] => [ph, pe.id]),
            ),
            `${who} em ${selected.length} ${selected.length === 1 ? 'foto' : 'fotos'}`,
            () => {
                window.localStorage.setItem(lastKey, JSON.stringify(tagPeople));
                setLastList(tagPeople);
                setSelected([]);
                setTagPeople([]);
                setTagKey((k) => k + 1);
            },
        );
    }

    const suggestedPairs = photos.data.flatMap((p) =>
        p.suggested.map((s): [number, number] => [p.id, s.id]),
    );

    function copyToNext(photo: PhotoRow, count: number) {
        const at = photos.data.findIndex((p) => p.id === photo.id);
        const targets = photos.data.slice(at + 1, at + 1 + count);

        if (targets.length === 0 || photo.tags.length === 0) {
            return;
        }

        applyPairs(
            targets.flatMap((t) =>
                photo.tags.map((tag): [number, number] => [t.id, tag.id]),
            ),
            `${photo.tags.length === 1 ? photo.tags[0].name : `${photo.tags.length} crianças`} copiad${photo.tags.length === 1 ? 'a' : 'as'} para as próximas ${targets.length} fotos`,
        );
    }

    function setHidden(photo: PhotoRow, hidden: boolean) {
        router.put(
            `/organizadores/fotos/foto/${photo.id}/venda`,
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

        if (perPage !== 100) {
            params.por_pagina = String(perPage);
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
            `/organizadores/fotos/${shell.event.id}/outras-fotos`,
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
                        <div className="mb-3 flex flex-wrap items-center gap-x-4 gap-y-2 font-body text-sm text-muted-foreground">
                            <div className="flex items-center gap-2">
                                Fotos por página
                                <PerPageSelect
                                    value={perPage}
                                    options={perPageOptions}
                                    onChange={(n) =>
                                        router.get(
                                            base,
                                            {
                                                ...query(current),
                                                por_pagina: String(n),
                                            },
                                            { preserveScroll: true },
                                        )
                                    }
                                />
                            </div>
                            {photos.data.length > 0 && (
                                <button
                                    type="button"
                                    onClick={() =>
                                        setSelected(
                                            selected.length ===
                                                photos.data.length
                                                ? []
                                                : photos.data.map((p) => p.id),
                                        )
                                    }
                                    className="font-semibold text-accent-text underline-offset-4 hover:underline"
                                >
                                    {selected.length === photos.data.length
                                        ? 'Limpar seleção'
                                        : 'Selecionar todas desta página'}
                                </button>
                            )}
                            {suggestedPairs.length > 0 && (
                                <button
                                    type="button"
                                    disabled={tagging}
                                    onClick={() =>
                                        applyPairs(
                                            suggestedPairs,
                                            `${suggestedPairs.length} ${suggestedPairs.length === 1 ? 'sugestão aceita' : 'sugestões aceitas'}`,
                                        )
                                    }
                                    className="font-semibold text-accent-text underline-offset-4 hover:underline disabled:opacity-50"
                                    title="Quem estava na foto de antes e na de depois"
                                >
                                    Aceitar as {suggestedPairs.length} sugestões
                                    desta página
                                </button>
                            )}
                        </div>
                        {selected.length > 0 && (
                            <div className="sticky top-2 z-20 mb-3 flex flex-col gap-2 rounded-card border border-accent bg-surface px-4 py-3 shadow-lg sm:flex-row sm:items-start">
                                <p className="font-body text-sm font-semibold whitespace-nowrap text-foreground sm:py-2.5">
                                    {selected.length}{' '}
                                    {selected.length === 1
                                        ? 'foto selecionada'
                                        : 'fotos selecionadas'}
                                </p>
                                <NameListPicker
                                    key={tagKey}
                                    people={taggablePeople}
                                    chosen={tagPeople}
                                    onChange={setTagPeople}
                                    onSubmit={tagSelected}
                                    groups={groups}
                                    last={lastList}
                                />
                                <Button
                                    type="button"
                                    onClick={tagSelected}
                                    disabled={tagging || tagPeople.length === 0}
                                >
                                    {tagPeople.length > 1
                                        ? `Marcar ${tagPeople.length} crianças`
                                        : 'Marcar nas selecionadas'}
                                </Button>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    onClick={() => setSelected([])}
                                >
                                    Cancelar
                                </Button>
                            </div>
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
                                        className={cn(
                                            'rounded-card border bg-surface transition-shadow',
                                            selected.includes(photo.id)
                                                ? 'border-accent ring-2 ring-accent'
                                                : 'border-border',
                                        )}
                                    >
                                        <div className="relative aspect-[4/3] overflow-hidden rounded-t-[calc(var(--radius-card)-1px)] bg-surface-2">
                                            <SelectSquare
                                                checked={selected.includes(
                                                    photo.id,
                                                )}
                                                onToggle={(shift) =>
                                                    toggleSelected(
                                                        photo.id,
                                                        shift,
                                                    )
                                                }
                                                label={`Selecionar ${photo.filename}`}
                                            />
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
                                            <button
                                                type="button"
                                                onClick={() =>
                                                    setViewing(
                                                        photos.data.indexOf(
                                                            photo,
                                                        ),
                                                    )
                                                }
                                                aria-label={`Abrir ${photo.filename} em tela cheia`}
                                                className="size-full cursor-zoom-in focus-visible:ring-2 focus-visible:ring-accent focus-visible:outline-none"
                                            >
                                                <img
                                                    src={photo.thumb}
                                                    alt={photo.filename}
                                                    loading="lazy"
                                                    className="size-full object-cover"
                                                />
                                            </button>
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
                                            <PhotoTags
                                                photoId={photo.id}
                                                tags={photo.tags}
                                            />
                                            <SuggestChips
                                                suggested={photo.suggested}
                                                onAccept={(s) =>
                                                    applyPairs(
                                                        [[photo.id, s.id]],
                                                        `${s.name} marcada`,
                                                    )
                                                }
                                            />
                                            <PersonAutocomplete
                                                people={taggablePeople}
                                                placeholder="Marcar criança…"
                                                ariaLabel="Marcar criança nesta foto"
                                                commitOnPick
                                                onPick={(id) => {
                                                    const who =
                                                        taggablePeople.find(
                                                            (p) => p.id === id,
                                                        );

                                                    if (who) {
                                                        applyPairs(
                                                            [
                                                                [
                                                                    photo.id,
                                                                    who.id,
                                                                ],
                                                            ],
                                                            `${who.name} marcada`,
                                                        );
                                                    }
                                                }}
                                                className="w-full rounded-btn border border-border-strong bg-bg px-1.5 py-1 font-body text-xs text-foreground"
                                            />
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
            <Dialog.Root
                open={viewed !== undefined}
                onOpenChange={(o) => !o && setViewing(null)}
            >
                <Dialog.Portal>
                    <Dialog.Overlay className="fixed inset-0 z-[80] bg-[rgb(11_8_9)]" />
                    <Dialog.Content
                        aria-describedby={undefined}
                        className="fixed inset-0 z-[80] flex flex-col text-white outline-none"
                    >
                        <Dialog.Title className="sr-only">
                            {viewed?.filename ?? 'Foto'}
                        </Dialog.Title>
                        <div className="flex items-center justify-between px-4 pt-3 pb-2 sm:px-6">
                            <span className="truncate font-mono text-xs text-white/70">
                                {viewed?.filename}
                                <span className="ml-2 text-white/40 tabular-nums">
                                    {viewing !== null ? viewing + 1 : 0} de{' '}
                                    {total}
                                </span>
                            </span>
                            <Dialog.Close
                                aria-label="Fechar"
                                className="inline-flex size-10 items-center justify-center rounded-full text-white/80 hover:bg-white/10 hover:text-white focus-visible:ring-2 focus-visible:ring-white focus-visible:outline-none"
                            >
                                <Icon name="close" size={20} />
                            </Dialog.Close>
                        </div>
                        <div className="relative flex min-h-0 flex-1 items-center justify-center px-2 pb-4 sm:px-20">
                            {viewed && (
                                <img
                                    key={viewed.id}
                                    src={viewed.preview}
                                    alt={viewed.filename}
                                    className="max-h-full max-w-full rounded-[4px] object-contain"
                                />
                            )}
                            {[-1, 1].map((d) => (
                                <button
                                    key={d}
                                    type="button"
                                    onClick={() =>
                                        setViewing((i) =>
                                            i === null ? i : i + d,
                                        )
                                    }
                                    disabled={
                                        viewing === null ||
                                        viewing + d < 0 ||
                                        viewing + d >= total
                                    }
                                    aria-label={
                                        d < 0 ? 'Foto anterior' : 'Próxima foto'
                                    }
                                    className={cn(
                                        'absolute top-1/2 flex size-12 -translate-y-1/2 items-center justify-center rounded-full bg-white/10 text-white hover:bg-white/20 focus-visible:ring-2 focus-visible:ring-white focus-visible:outline-none disabled:opacity-0',
                                        d < 0
                                            ? 'left-2 sm:left-4'
                                            : 'right-2 sm:right-4',
                                    )}
                                >
                                    <Icon
                                        name={
                                            d < 0
                                                ? 'chevron-left'
                                                : 'chevron-right'
                                        }
                                        size={22}
                                    />
                                </button>
                            ))}
                        </div>
                        {viewed && (
                            <div className="mx-auto w-full max-w-3xl space-y-2 px-4 pb-4 sm:px-6">
                                <PhotoTags
                                    photoId={viewed.id}
                                    tags={viewed.tags}
                                />
                                <SuggestChips
                                    dark
                                    suggested={viewed.suggested}
                                    onAccept={(s) =>
                                        applyPairs(
                                            [[viewed.id, s.id]],
                                            `${s.name} marcada`,
                                        )
                                    }
                                />
                                <div className="flex flex-wrap items-center gap-3">
                                    <div className="w-full sm:w-64">
                                        <PersonAutocomplete
                                            up
                                            people={taggablePeople}
                                            placeholder="Marcar criança nesta foto…"
                                            ariaLabel="Marcar criança nesta foto"
                                            commitOnPick
                                            onPick={(id) => {
                                                const who = taggablePeople.find(
                                                    (p) => p.id === id,
                                                );

                                                if (who) {
                                                    applyPairs(
                                                        [[viewed.id, who.id]],
                                                        `${who.name} marcada`,
                                                    );
                                                }
                                            }}
                                            className="min-h-10 w-full rounded-btn border border-white/25 bg-white/10 px-3 font-body text-sm text-white placeholder:text-white/50"
                                        />
                                    </div>
                                    {viewed.tags.length > 0 &&
                                        viewing !== null &&
                                        viewing < total - 1 && (
                                            <div className="flex items-center gap-2 font-body text-sm text-white/80">
                                                <button
                                                    type="button"
                                                    disabled={tagging}
                                                    onClick={() =>
                                                        copyToNext(
                                                            viewed,
                                                            copyCount,
                                                        )
                                                    }
                                                    className="rounded-btn border border-white/25 px-3 py-2 font-semibold transition-colors hover:bg-white/10 disabled:opacity-50"
                                                >
                                                    Copiar essas crianças para
                                                    as próximas
                                                </button>
                                                <PerPageSelect
                                                    up
                                                    value={copyCount}
                                                    options={[3, 5, 10, 20]}
                                                    onChange={setCopyCount}
                                                />
                                                fotos
                                            </div>
                                        )}
                                </div>
                            </div>
                        )}
                    </Dialog.Content>
                </Dialog.Portal>
            </Dialog.Root>
        </>
    );
}
