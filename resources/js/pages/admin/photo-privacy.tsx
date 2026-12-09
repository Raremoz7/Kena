import { Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { Badge } from '@/components/atoms/Badge';
import { Button } from '@/components/atoms/Button';
import { Select } from '@/components/atoms/Select';
import { EmptyState } from '@/components/molecules/EmptyState';
import { PhotoGalleryShell } from '@/components/organisms/photos/PhotoGalleryShell';
import type { GalleryShellData } from '@/components/organisms/photos/PhotoGalleryShell';

interface PrivacyRequest {
    id: number;
    guardianName: string;
    childName: string;
    contact: string;
    message: string | null;
    done: boolean;
    createdAt: string | null;
}

interface PersonOption {
    id: number;
    name: string;
    hidden: boolean;
}

function normalize(text: string): string {
    return text
        .normalize('NFD')
        .replace(/[̀-ͯ]/g, '')
        .toLowerCase()
        .trim();
}

function formatDate(iso: string | null): string {
    return iso
        ? new Date(iso).toLocaleString('pt-BR', {
              dateStyle: 'short',
              timeStyle: 'short',
          })
        : '';
}

function RequestCard({
    request,
    people,
}: {
    request: PrivacyRequest;
    people: PersonOption[];
}) {
    const guess = people.find(
        (p) => normalize(p.name) === normalize(request.childName),
    );
    const [personId, setPersonId] = useState(guess ? String(guess.id) : '');
    const [busy, setBusy] = useState(false);

    function resolve() {
        setBusy(true);
        router.put(
            `/organizadores/fotos/privacidade/${request.id}`,
            { person_id: personId ? Number(personId) : null },
            { preserveScroll: true, onFinish: () => setBusy(false) },
        );
    }

    return (
        <li className="rounded-card border border-border bg-surface p-4">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <p className="font-body text-sm font-semibold text-foreground">
                        {request.childName}
                    </p>
                    <p className="font-body text-sm text-muted-foreground">
                        Responsável: {request.guardianName} · {request.contact}
                    </p>
                </div>
                <div className="flex items-center gap-2">
                    <span className="font-body text-xs text-faint">
                        {formatDate(request.createdAt)}
                    </span>
                    <Badge tone={request.done ? 'success' : 'warning'}>
                        {request.done ? 'Tratado' : 'Pendente'}
                    </Badge>
                </div>
            </div>

            {request.message && (
                <p className="mt-3 rounded-input bg-surface-2 px-3 py-2 font-body text-sm text-foreground">
                    {request.message}
                </p>
            )}

            {!request.done && (
                <div className="mt-4 flex flex-col gap-2 sm:flex-row sm:items-center">
                    <Select
                        aria-label="Pessoa no filtro por rosto"
                        value={personId}
                        onChange={(e) => setPersonId(e.target.value)}
                        className="sm:max-w-xs"
                    >
                        <option value="">Só marcar como tratado</option>
                        {people.map((p) => (
                            <option key={p.id} value={p.id}>
                                {p.name}
                                {p.hidden ? ' (já escondida)' : ''}
                            </option>
                        ))}
                    </Select>
                    <Button onClick={resolve} disabled={busy}>
                        {personId
                            ? 'Tirar do filtro e concluir'
                            : 'Marcar como tratado'}
                    </Button>
                </div>
            )}
        </li>
    );
}

export default function PhotoPrivacy({
    shell,
    requests,
    people,
}: {
    shell: GalleryShellData;
    requests: PrivacyRequest[];
    people: PersonOption[];
}) {
    return (
        <>
            <Head title="Painel — Privacidade das fotos" />
            <PhotoGalleryShell shell={shell} tab="privacidade" width="medium">
                {requests.length === 0 ? (
                    <EmptyState
                        icon="users"
                        title="Nenhum pedido ainda"
                        description="Quando um responsável pedir para tirar a criança do filtro por rosto, o pedido aparece aqui."
                    />
                ) : (
                    <ul className="flex flex-col gap-3">
                        {requests.map((r) => (
                            <RequestCard
                                key={r.id}
                                request={r}
                                people={people}
                            />
                        ))}
                    </ul>
                )}
            </PhotoGalleryShell>
        </>
    );
}
