import { Head, Link, useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Button } from '@/components/atoms/Button';
import { Input } from '@/components/atoms/Input';
import { Select } from '@/components/atoms/Select';
import { FormActions } from '@/components/molecules/FormActions';
import { FormField } from '@/components/molecules/FormField';
import {
    FieldRow,
    FormColumns,
    FormSection,
} from '@/components/molecules/FormSection';
import { AdminPage, PageHeader } from '@/components/molecules/PageHeader';

interface EventOption {
    id: number;
    title: string;
}
interface CouponData {
    id: number;
    code: string;
    type: string;
    value: number;
    max_uses: number | null;
    expires_at: string | null;
    active: boolean;
    event_id: number | null;
}

export default function CouponForm({
    coupon,
    events,
}: {
    coupon: CouponData | null;
    events: EventOption[];
}) {
    const editing = !!coupon;
    const form = useForm({
        code: coupon?.code ?? '',
        type: coupon?.type === 'fixed' ? 'fixed' : 'percent',
        value: coupon ? String(coupon.value) : '',
        max_uses: coupon?.max_uses != null ? String(coupon.max_uses) : '',
        expires_at: coupon?.expires_at ?? '',
        active: coupon?.active ?? true,
        event_id: coupon?.event_id ?? ('' as number | ''),
    });

    function submit(e: FormEvent) {
        e.preventDefault();

        if (editing && coupon) {
            form.put(`/organizadores/cupons/${coupon.id}`);
        } else {
            form.post('/organizadores/cupons');
        }
    }

    const isPercent = form.data.type === 'percent';

    return (
        <>
            <Head title={editing ? 'Editar cupom' : 'Novo cupom'} />
            <AdminPage>
                <PageHeader
                    back={{ href: '/organizadores/cupons', label: 'Cupons' }}
                    title={editing ? 'Editar cupom' : 'Novo cupom'}
                />

                <form onSubmit={submit} className="flex flex-col gap-5">
                    <FormColumns>
                        <FormSection
                            title="Desconto"
                            description="Código que o comprador digita e quanto ele abate."
                        >
                            <FormField
                                label="Código"
                                htmlFor="code"
                                error={form.errors.code}
                            >
                                <Input
                                    id="code"
                                    value={form.data.code}
                                    onChange={(e) =>
                                        form.setData(
                                            'code',
                                            e.target.value.toUpperCase(),
                                        )
                                    }
                                    placeholder="NOITE10"
                                    className="uppercase"
                                />
                            </FormField>

                            <FieldRow>
                                <FormField label="Tipo" htmlFor="type">
                                    <Select
                                        id="type"
                                        value={form.data.type}
                                        onChange={(e) =>
                                            form.setData('type', e.target.value)
                                        }
                                    >
                                        <option value="percent">
                                            Percentual (%)
                                        </option>
                                        <option value="fixed">
                                            Valor fixo (R$)
                                        </option>
                                    </Select>
                                </FormField>
                                <FormField
                                    label={
                                        isPercent
                                            ? 'Desconto (%)'
                                            : 'Desconto (R$)'
                                    }
                                    htmlFor="value"
                                    error={form.errors.value}
                                >
                                    <Input
                                        id="value"
                                        type="number"
                                        step={isPercent ? '1' : '0.01'}
                                        inputMode="decimal"
                                        value={form.data.value}
                                        onChange={(e) =>
                                            form.setData(
                                                'value',
                                                e.target.value,
                                            )
                                        }
                                        placeholder={isPercent ? '10' : '15,00'}
                                    />
                                </FormField>
                            </FieldRow>
                        </FormSection>

                        <FormSection
                            title="Regras"
                            description="Limites e onde o cupom vale."
                        >
                            <FieldRow>
                                <FormField
                                    label="Limite de usos"
                                    htmlFor="max_uses"
                                    helper="Em branco = ilimitado."
                                    error={form.errors.max_uses}
                                >
                                    <Input
                                        id="max_uses"
                                        type="number"
                                        inputMode="numeric"
                                        value={form.data.max_uses}
                                        onChange={(e) =>
                                            form.setData(
                                                'max_uses',
                                                e.target.value,
                                            )
                                        }
                                        placeholder="Ilimitado"
                                    />
                                </FormField>
                                <FormField
                                    label="Expira em"
                                    htmlFor="expires_at"
                                    helper="Em branco = sem validade."
                                >
                                    <Input
                                        id="expires_at"
                                        type="datetime-local"
                                        value={form.data.expires_at}
                                        onChange={(e) =>
                                            form.setData(
                                                'expires_at',
                                                e.target.value,
                                            )
                                        }
                                    />
                                </FormField>
                            </FieldRow>

                            <FormField
                                label="Evento"
                                htmlFor="event_id"
                                helper="Restringe o cupom a um evento."
                            >
                                <Select
                                    id="event_id"
                                    value={
                                        form.data.event_id === ''
                                            ? ''
                                            : String(form.data.event_id)
                                    }
                                    onChange={(e) =>
                                        form.setData(
                                            'event_id',
                                            e.target.value
                                                ? Number(e.target.value)
                                                : '',
                                        )
                                    }
                                >
                                    <option value="">Todos os eventos</option>
                                    {events.map((ev) => (
                                        <option key={ev.id} value={ev.id}>
                                            {ev.title}
                                        </option>
                                    ))}
                                </Select>
                            </FormField>

                            <label className="flex items-center gap-2 font-body text-sm text-foreground">
                                <input
                                    type="checkbox"
                                    checked={form.data.active}
                                    onChange={(e) =>
                                        form.setData('active', e.target.checked)
                                    }
                                    className="size-4 rounded border-border-strong"
                                />
                                Ativo
                            </label>
                        </FormSection>
                    </FormColumns>

                    <FormActions>
                        <Button asChild variant="secondary">
                            <Link href="/organizadores/cupons">Cancelar</Link>
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing
                                ? 'Salvando…'
                                : editing
                                  ? 'Salvar alterações'
                                  : 'Criar cupom'}
                        </Button>
                    </FormActions>
                </form>
            </AdminPage>
        </>
    );
}
