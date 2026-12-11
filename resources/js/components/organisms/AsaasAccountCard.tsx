import { useForm } from '@inertiajs/react';
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import type { KeyboardEvent } from 'react';
import { Badge } from '@/components/atoms/Badge';
import { Button } from '@/components/atoms/Button';
import { Icon } from '@/components/atoms/Icon';
import { Input } from '@/components/atoms/Input';
import { Select } from '@/components/atoms/Select';
import { FormField } from '@/components/molecules/FormField';
import { maskCep, maskCpfCnpj, maskPhone } from '@/lib/masks';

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
                <p className="font-body text-xs text-muted-foreground">
                    Conta mantida pelo Asaas, instituição responsável pelos
                    serviços financeiros. O Kena é apenas o canal de acesso e
                    não é instituição financeira.
                </p>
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

type CepState = 'idle' | 'loading' | 'found' | 'notfound';

function CreateForm({
    asaas,
}: {
    asaas: Extract<AsaasDisplay, { enabled: true }>;
}) {
    const form = useForm({
        name: asaas.prefill.name,
        email: asaas.prefill.email,
        cpf_cnpj: maskCpfCnpj(asaas.prefill.cpfCnpj),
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
    const [cepState, setCepState] = useState<CepState>('idle');
    const lastCep = useRef('');
    const digits = form.data.cpf_cnpj.replace(/\D/g, '');
    const isCnpj = digits.length > 11;
    const cepDigits = form.data.postal_code.replace(/\D/g, '');

    // CEP completo: busca rua e bairro (ViaCEP, só o CEP vai na consulta) e
    // leva o cursor para o número. Se falhar, a pessoa preenche na mão.
    useEffect(() => {
        if (cepDigits.length !== 8 || cepDigits === lastCep.current) {
            return;
        }

        lastCep.current = cepDigits;
        const controller = new AbortController();
        setCepState('loading');

        fetch(`https://viacep.com.br/ws/${cepDigits}/json/`, {
            signal: controller.signal,
        })
            .then((r) => (r.ok ? r.json() : Promise.reject(new Error('cep'))))
            .then(
                (data: {
                    erro?: boolean | string;
                    logradouro?: string;
                    bairro?: string;
                }) => {
                    if (data.erro) {
                        setCepState('notfound');

                        return;
                    }

                    form.setData((prev) => ({
                        ...prev,
                        address: data.logradouro || prev.address,
                        province: data.bairro || prev.province,
                    }));
                    setCepState('found');
                    document.getElementById('asaas-address_number')?.focus();
                },
            )
            .catch((e: unknown) => {
                if ((e as Error).name !== 'AbortError') {
                    setCepState('notfound');
                }
            });

        return () => controller.abort();
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [cepDigits]);

    // Este bloco mora dentro do <form> de Configurações: um <form> aqui dentro seria
    // aninhado (inválido) e o navegador recarregaria a página sem enviar nada. Por
    // isso é um <div>, e o envio é pelo botão ou pelo Enter nos campos.
    function submit() {
        form.transform((data) => ({
            ...data,
            cpf_cnpj: data.cpf_cnpj.replace(/\D/g, ''),
            mobile_phone: data.mobile_phone.replace(/\D/g, ''),
            postal_code: data.postal_code.replace(/\D/g, ''),
        }));
        form.post(asaas.storeUrl, { preserveScroll: true });
    }

    const field = (
        key: keyof typeof form.data,
        label: string,
        props: Record<string, string> = {},
        mask?: (value: string) => string,
        helper?: string,
        className?: string,
    ) => (
        <FormField
            label={label}
            htmlFor={`asaas-${key}`}
            error={form.errors[key]}
            helper={helper}
            className={className}
        >
            <Input
                id={`asaas-${key}`}
                value={form.data[key]}
                onChange={(e) =>
                    form.setData(
                        key,
                        mask ? mask(e.target.value) : e.target.value,
                    )
                }
                {...props}
            />
        </FormField>
    );

    const cepHelper =
        cepState === 'loading'
            ? 'Buscando o endereço…'
            : cepState === 'found'
              ? 'Endereço encontrado. Confira e informe o número.'
              : cepState === 'notfound'
                ? 'Não achei esse CEP. Preencha a rua e o bairro.'
                : 'Digite o CEP e a gente preenche a rua e o bairro.';

    return (
        <div
            role="group"
            aria-label="Dados da conta de pagamento"
            onKeyDown={(e: KeyboardEvent<HTMLDivElement>) => {
                if (
                    e.key === 'Enter' &&
                    e.target instanceof HTMLInputElement &&
                    !form.processing
                ) {
                    e.preventDefault();
                    submit();
                }
            }}
            className="flex flex-col gap-6"
        >
            <p className="font-body text-sm text-muted-foreground">
                Para receber as vendas dos seus eventos você precisa de uma
                conta de pagamento. Preencha os dados do titular: o Asaas, nosso
                parceiro de pagamentos, vai pedir seus documentos por e-mail.
            </p>

            <fieldset className="flex flex-col gap-4">
                <legend className="kicker mb-3 text-faint">Titular</legend>
                <div className="grid gap-4 sm:grid-cols-2">
                    {field('name', 'Nome ou razão social', {
                        autoComplete: 'name',
                    })}
                    {field(
                        'cpf_cnpj',
                        'CPF ou CNPJ',
                        { inputMode: 'numeric', placeholder: '000.000.000-00' },
                        maskCpfCnpj,
                        isCnpj
                            ? 'Pessoa jurídica: informe o tipo da empresa.'
                            : undefined,
                    )}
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
                        field('birth_date', 'Data de nascimento', {
                            type: 'date',
                            autoComplete: 'bday',
                        })
                    )}
                    {field('email', 'E-mail', {
                        type: 'email',
                        autoComplete: 'email',
                    })}
                    {field(
                        'mobile_phone',
                        'Celular com DDD',
                        {
                            inputMode: 'tel',
                            autoComplete: 'tel-national',
                            placeholder: '(00) 00000-0000',
                        },
                        maskPhone,
                    )}
                    {field(
                        'income_value',
                        'Faturamento ou renda mensal (R$)',
                        { inputMode: 'decimal', placeholder: '5000' },
                        (v) => v.replace(/[^\d.,]/g, ''),
                        'Uma estimativa. O Asaas usa só para o cadastro.',
                    )}
                </div>
            </fieldset>

            <fieldset className="flex flex-col gap-4">
                <legend className="kicker mb-3 text-faint">Endereço</legend>
                <div className="grid gap-4 sm:grid-cols-6">
                    {field(
                        'postal_code',
                        'CEP',
                        {
                            inputMode: 'numeric',
                            autoComplete: 'postal-code',
                            placeholder: '00000-000',
                        },
                        maskCep,
                        cepHelper,
                        'sm:col-span-2',
                    )}
                    {field(
                        'address',
                        'Rua',
                        { autoComplete: 'address-line1' },
                        undefined,
                        undefined,
                        'sm:col-span-4',
                    )}
                    {field(
                        'address_number',
                        'Número',
                        { inputMode: 'numeric' },
                        undefined,
                        undefined,
                        'sm:col-span-2',
                    )}
                    {field(
                        'complement',
                        'Complemento (opcional)',
                        { autoComplete: 'address-line2' },
                        undefined,
                        undefined,
                        'sm:col-span-2',
                    )}
                    {field(
                        'province',
                        'Bairro',
                        { autoComplete: 'address-level3' },
                        undefined,
                        undefined,
                        'sm:col-span-2',
                    )}
                </div>
            </fieldset>

            <div>
                <Button
                    type="button"
                    onClick={submit}
                    disabled={form.processing}
                >
                    {form.processing ? 'Criando…' : 'Criar conta de pagamento'}
                </Button>
            </div>
        </div>
    );
}
