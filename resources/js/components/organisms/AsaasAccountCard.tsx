import { useForm } from '@inertiajs/react';
import { router } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { Badge } from '@/components/atoms/Badge';
import { Button } from '@/components/atoms/Button';
import { Icon } from '@/components/atoms/Icon';
import { Input } from '@/components/atoms/Input';
import { Select } from '@/components/atoms/Select';
import { FormField } from '@/components/molecules/FormField';

export interface AsaasAccountView {
    status: 'pending' | 'active' | 'rejected';
    detail: Record<string, string>;
    brandingStatus: string | null;
    checkedAt: string | null;
    environment: string;
}

export type AsaasDisplay =
    | { enabled: false }
    | {
          enabled: true;
          storeUrl: string;
          refreshUrl: string;
          flash: { type: 'success' | 'error'; message: string } | null;
          blocked: boolean;
          prefill: { name: string; email: string; cpfCnpj: string };
          account: AsaasAccountView | null;
      };

const STATUS: Record<
    AsaasAccountView['status'],
    { label: string; tone: 'success' | 'warning' | 'danger'; text: string }
> = {
    pending: {
        label: 'Em análise',
        tone: 'warning',
        text: 'O Asaas enviou um e-mail para você enviar os documentos e confirmar os dados. Quando aprovarem, as vendas dos seus eventos são liberadas.',
    },
    active: {
        label: 'Aprovada',
        tone: 'success',
        text: 'Sua conta está aprovada. As vendas dos seus eventos caem direto nela.',
    },
    rejected: {
        label: 'Recusada',
        tone: 'danger',
        text: 'O Asaas recusou o cadastro. Veja o e-mail que eles enviaram ou fale com a gente.',
    },
};

const DETAIL_LABEL: Record<string, string> = {
    commercialInfo: 'Dados comerciais',
    bankAccountInfo: 'Conta bancária',
    documentation: 'Documentos',
};

const DETAIL_TEXT: Record<string, string> = {
    APPROVED: 'Aprovado',
    PENDING: 'Pendente',
    AWAITING_APPROVAL: 'Em análise',
    REJECTED: 'Recusado',
};

/** Conta de pagamento (Asaas) do organizador: abrir a conta e acompanhar a aprovação. */
export function AsaasAccountCard({
    asaas,
}: {
    asaas: Extract<AsaasDisplay, { enabled: true }>;
}) {
    const { account } = asaas;
    const status = account ? STATUS[account.status] : null;

    return (
        <div className="rounded-card border border-border bg-surface p-4 sm:p-6">
            <div className="flex items-center justify-between gap-3 border-b border-border pb-4">
                <div className="flex items-center gap-2">
                    <Icon
                        name="credit-card"
                        size={18}
                        className="text-accent"
                    />
                    <h2 className="font-display text-display-sm text-foreground uppercase">
                        Conta de pagamento
                    </h2>
                </div>
                {status ? (
                    <Badge tone={status.tone}>{status.label}</Badge>
                ) : (
                    <Badge tone="warning">Pendente</Badge>
                )}
            </div>

            <div className="mt-5 flex flex-col gap-4">
                {asaas.flash && (
                    <p
                        role="status"
                        className={`font-body text-sm ${
                            asaas.flash.type === 'error'
                                ? 'text-danger-text'
                                : 'text-success'
                        }`}
                    >
                        {asaas.flash.message}
                    </p>
                )}

                {asaas.blocked && (
                    <p className="font-body text-sm text-muted-foreground">
                        Você está no painel como super admin: abrir a conta de
                        pagamento é só com o organizador.
                    </p>
                )}

                {account && status ? (
                    <div className="rounded-card border border-border bg-surface-2 p-4">
                        <p className="font-body text-sm text-foreground">
                            {status.text}
                        </p>
                        <ul className="mt-3 flex flex-col gap-1 font-body text-xs text-muted-foreground">
                            {Object.entries(DETAIL_LABEL).map(([key, label]) =>
                                account.detail[key] ? (
                                    <li key={key}>
                                        {label}:{' '}
                                        {DETAIL_TEXT[account.detail[key]] ??
                                            account.detail[key]}
                                    </li>
                                ) : null,
                            )}
                            {account.environment !== 'production' && (
                                <li>Ambiente de testes (sandbox).</li>
                            )}
                        </ul>
                        {!asaas.blocked && (
                            <Button
                                type="button"
                                size="sm"
                                variant="secondary"
                                className="mt-4"
                                onClick={() =>
                                    router.post(
                                        asaas.refreshUrl,
                                        {},
                                        { preserveScroll: true },
                                    )
                                }
                            >
                                Atualizar status
                            </Button>
                        )}
                    </div>
                ) : (
                    !asaas.blocked && <CreateForm asaas={asaas} />
                )}
            </div>
        </div>
    );
}

function CreateForm({
    asaas,
}: {
    asaas: Extract<AsaasDisplay, { enabled: true }>;
}) {
    const form = useForm({
        name: asaas.prefill.name,
        email: asaas.prefill.email,
        cpf_cnpj: asaas.prefill.cpfCnpj,
        company_type: '',
        birth_date: '',
        mobile_phone: '',
        income_value: '',
        postal_code: '',
        address: '',
        address_number: '',
        complement: '',
        province: '',
    });
    const digits = form.data.cpf_cnpj.replace(/\D/g, '');
    const isCnpj = digits.length > 11;

    function submit(e: FormEvent) {
        e.preventDefault();
        form.post(asaas.storeUrl, { preserveScroll: true });
    }

    const field = (
        key: keyof typeof form.data,
        label: string,
        props: Record<string, string> = {},
    ) => (
        <FormField
            label={label}
            htmlFor={`asaas-${key}`}
            error={form.errors[key]}
        >
            <Input
                id={`asaas-${key}`}
                value={form.data[key]}
                onChange={(e) => form.setData(key, e.target.value)}
                {...props}
            />
        </FormField>
    );

    return (
        <form onSubmit={submit} className="flex flex-col gap-4">
            <p className="font-body text-sm text-muted-foreground">
                Para receber as vendas dos seus eventos você precisa de uma
                conta de pagamento. Preencha os dados do titular: o Asaas, nosso
                parceiro de pagamentos, vai pedir seus documentos por e-mail.
            </p>
            <div className="grid gap-4 sm:grid-cols-2">
                {field('name', 'Nome ou razão social')}
                {field('email', 'E-mail', { type: 'email' })}
                {field('cpf_cnpj', 'CPF ou CNPJ', { inputMode: 'numeric' })}
                {isCnpj ? (
                    <FormField
                        label="Tipo da empresa"
                        htmlFor="asaas-company_type"
                        error={form.errors.company_type}
                    >
                        <Select
                            id="asaas-company_type"
                            value={form.data.company_type}
                            onChange={(e) =>
                                form.setData('company_type', e.target.value)
                            }
                        >
                            <option value="">Escolha</option>
                            <option value="MEI">MEI</option>
                            <option value="LIMITED">Limitada (LTDA)</option>
                            <option value="INDIVIDUAL">
                                Empresário individual
                            </option>
                            <option value="ASSOCIATION">Associação</option>
                        </Select>
                    </FormField>
                ) : (
                    field('birth_date', 'Data de nascimento', { type: 'date' })
                )}
                {field('mobile_phone', 'Celular com DDD', { inputMode: 'tel' })}
                {field('income_value', 'Faturamento ou renda mensal (R$)', {
                    inputMode: 'decimal',
                })}
                {field('postal_code', 'CEP', { inputMode: 'numeric' })}
                {field('address', 'Rua')}
                {field('address_number', 'Número')}
                {field('complement', 'Complemento (opcional)')}
                {field('province', 'Bairro')}
            </div>
            <div>
                <Button type="submit" disabled={form.processing}>
                    {form.processing ? 'Criando…' : 'Criar conta de pagamento'}
                </Button>
            </div>
        </form>
    );
}
