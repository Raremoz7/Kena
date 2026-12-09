import { router } from '@inertiajs/react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/atoms/Button';
import { Icon } from '@/components/atoms/Icon';
import { Input } from '@/components/atoms/Input';
import { FormField } from '@/components/molecules/FormField';
import { ImportProgress } from '@/components/organisms/photos/ImportProgress';

export interface DriveState {
    configured: boolean;
    email: string | null;
    hasFolder: boolean;
    status: 'queued' | 'running' | 'done' | 'failed' | null;
    finishedAt: string | null;
    error: string | null;
    progress: {
        total: number | null;
        done: number;
        imported: number;
        skipped: number;
        failed: number;
        current: string | null;
        elapsed: number;
    } | null;
    result: {
        imported: number;
        skipped: number;
        people: number;
        failed: { ref: string; reason: string }[];
        failedCount: number;
    } | null;
}

interface Props {
    drive: DriveState;
    eventId: number;
    values: string[];
    savedValues: string[];
    onChange: (values: string[]) => void;
    errors?: Record<string, string | undefined>;
}

/**
 * Id da pasta dentro do link, como no DriveFolderSource::extractId do servidor.
 * O servidor guarda só o id: comparar o texto cru deixaria "?usp=sharing"
 * como alteração pendente mesmo depois de salvar.
 */
export function folderId(input: string): string {
    const text = input.trim();
    const match =
        text.match(/\/folders\/([A-Za-z0-9_-]{10,})/) ??
        text.match(/[?&]id=([A-Za-z0-9_-]{10,})/);

    return match ? match[1] : text;
}

/** Assinatura das pastas pelos ids, ignorando entradas vazias. */
function folderSignature(values: string[]): string {
    return values
        .map(folderId)
        .filter((id) => id !== '')
        .join('\n');
}

/** Links das pastas do Drive, e-mail da conta de serviço e importação em fila. */
export function DriveImportSection({
    drive,
    eventId,
    values,
    savedValues,
    onChange,
    errors,
}: Props) {
    const [copied, setCopied] = useState(false);
    const [starting, setStarting] = useState(false);
    const running = drive.status === 'queued' || drive.status === 'running';
    const unsaved = folderSignature(values) !== folderSignature(savedValues);

    // Enquanto a fila trabalha, pergunta o andamento a cada poucos segundos.
    useEffect(() => {
        if (!running) {
            return;
        }

        const timer = setInterval(
            () => router.reload({ only: ['drive'] }),
            1500,
        );

        return () => clearInterval(timer);
    }, [running]);

    function copyEmail() {
        if (!drive.email) {
            return;
        }

        navigator.clipboard
            ?.writeText(drive.email)
            .then(() => {
                setCopied(true);
                setTimeout(() => setCopied(false), 2000);
            })
            .catch(() => undefined);
    }

    function importNow() {
        router.post(
            `/organizadores/fotos/${eventId}/importar-drive`,
            {},
            {
                preserveScroll: true,
                onStart: () => setStarting(true),
                onFinish: () => setStarting(false),
            },
        );
    }

    function updateFolder(index: number, value: string) {
        const next = [...values];
        next[index] = value;
        onChange(next);
    }

    function removeFolder(index: number) {
        onChange(values.filter((_, i) => i !== index));
    }

    return (
        <section className="flex flex-col gap-4 rounded-card border border-border bg-surface p-4 sm:p-6">
            <div>
                <h2 className="font-display text-display-sm text-foreground uppercase">
                    Fotos do Google Drive
                </h2>
                <p className="mt-1 font-body text-sm text-muted-foreground">
                    O editor exporta do Lightroom para uma pasta do Drive, uma
                    subpasta por turma. Cole os links das pastas do evento,
                    salve e importe.
                </p>
            </div>

            {drive.configured ? (
                <div className="flex flex-col gap-2 rounded-card border border-border bg-bg px-4 py-3">
                    <p className="font-body text-sm text-muted-foreground">
                        Compartilhe a pasta, como leitor, com este e-mail:
                    </p>
                    <div className="flex flex-wrap items-center gap-2">
                        <code className="font-mono text-sm break-all text-foreground">
                            {drive.email}
                        </code>
                        <Button
                            type="button"
                            variant="secondary"
                            size="sm"
                            onClick={copyEmail}
                        >
                            {copied ? 'Copiado' : 'Copiar'}
                        </Button>
                    </div>
                </div>
            ) : (
                <p
                    role="status"
                    className="flex items-start gap-2 rounded-card border border-warning bg-warning/10 px-4 py-3 font-body text-sm text-foreground"
                >
                    <Icon name="alert" size={18} className="mt-0.5 shrink-0" />
                    <span>
                        O Google Drive ainda não foi configurado neste servidor.
                        O passo a passo está em{' '}
                        <code className="font-mono">
                            docs/fotos/configurar-google-drive.md
                        </code>
                        .
                    </span>
                </p>
            )}

            <div className="flex flex-col gap-3">
                {values.map((value, index) => (
                    <div key={index} className="flex items-end gap-2">
                        <FormField
                            label={`Pasta ${index + 1}`}
                            htmlFor={`drive_folder_${index}`}
                            className="flex-1"
                            error={errors?.[`drive_folders.${index}`]}
                        >
                            <Input
                                id={`drive_folder_${index}`}
                                inputMode="url"
                                value={value}
                                onChange={(e) =>
                                    updateFolder(index, e.target.value)
                                }
                                placeholder="https://drive.google.com/drive/folders/..."
                            />
                        </FormField>
                        {values.length > 1 && (
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon"
                                className="mb-0.5 shrink-0"
                                onClick={() => removeFolder(index)}
                                aria-label={`Remover pasta ${index + 1}`}
                            >
                                <Icon name="trash" size={18} />
                            </Button>
                        )}
                    </div>
                ))}
            </div>

            {errors?.drive_folders && (
                <p className="font-body text-xs text-danger-text">
                    {errors.drive_folders}
                </p>
            )}

            <div>
                <Button
                    type="button"
                    variant="secondary"
                    size="sm"
                    onClick={() => onChange([...values, ''])}
                    disabled={values.length >= 10}
                >
                    <Icon name="plus" size={15} /> Adicionar outra pasta
                </Button>
            </div>

            <p className="font-body text-xs text-faint">
                Uma pasta por fotógrafo, se quiser. Fotos repetidas entram uma
                vez só.
            </p>

            <div className="flex flex-wrap items-center gap-3">
                <Button
                    type="button"
                    variant="secondary"
                    onClick={importNow}
                    disabled={
                        !drive.hasFolder || unsaved || running || starting
                    }
                >
                    {running ? 'Importando…' : 'Importar agora'}
                </Button>
                {unsaved && (
                    <span className="font-body text-xs text-faint">
                        Salve as alterações para importar a pasta nova.
                    </span>
                )}
            </div>

            {running && <ImportProgress drive={drive} />}

            {drive.status === 'failed' && drive.error && (
                <p
                    role="alert"
                    className="rounded-card border border-danger bg-danger/10 px-4 py-3 font-body text-sm text-danger-text"
                >
                    {drive.error}
                </p>
            )}

            {drive.status === 'done' && drive.result && (
                <div
                    role="status"
                    className="flex flex-col gap-2 rounded-card border border-border bg-bg px-4 py-3"
                >
                    <p className="font-body text-sm text-foreground">
                        Última importação{' '}
                        {drive.finishedAt ? `(${drive.finishedAt})` : ''}:{' '}
                        <strong>{drive.result.imported}</strong> importadas,{' '}
                        <strong>{drive.result.skipped}</strong> já existiam,{' '}
                        <strong>{drive.result.failedCount}</strong> falharam,{' '}
                        <strong>{drive.result.people}</strong> pessoas novas.
                    </p>
                    {drive.result.failed.length > 0 && (
                        <ul className="flex flex-col gap-1 font-body text-xs text-danger-text">
                            {drive.result.failed.map((f) => (
                                <li key={f.ref}>
                                    {f.ref}: {f.reason}
                                </li>
                            ))}
                            {drive.result.failedCount >
                                drive.result.failed.length && (
                                <li>
                                    e mais{' '}
                                    {drive.result.failedCount -
                                        drive.result.failed.length}
                                    …
                                </li>
                            )}
                        </ul>
                    )}
                </div>
            )}
        </section>
    );
}
