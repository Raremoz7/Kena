import { Head, router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { FormEvent } from 'react';
import { Badge } from '@/components/atoms/Badge';
import { Button } from '@/components/atoms/Button';
import { Icon } from '@/components/atoms/Icon';
import { Input } from '@/components/atoms/Input';
import { Select } from '@/components/atoms/Select';
import { Textarea } from '@/components/atoms/Textarea';
import { FormActions } from '@/components/molecules/FormActions';
import { FormField } from '@/components/molecules/FormField';
import { AdminPage, PageHeader } from '@/components/molecules/PageHeader';
import { AsaasAccountCard } from '@/components/organisms/AsaasAccountCard';
import type { AsaasDisplay } from '@/components/organisms/AsaasAccountCard';
import { api, ApiError } from '@/lib/veludo/api';
import { veludoToast } from '@/lib/veludo/toast';

interface Mp {
    publicKey: string;
    accessTokenConfigured: boolean;
    webhookSecretConfigured: boolean;
    statementDescriptor: string;
    pixExpiration: number;
}

interface Mail {
    mailer: string;
    host: string;
    port: number;
    username: string;
    encryption: string;
    fromAddress: string;
    fromName: string;
    passwordConfigured: boolean;
}

interface MailBackup {
    configured: boolean;
    host: string;
    port: number;
    username: string;
    encryption: string;
    passwordConfigured: boolean;
}

interface MailUsage {
    sentToday: number;
    dailyLimit: number;
    warn: boolean;
    over: boolean;
}

interface Setup {
    mpAccessToken: boolean;
    mpPublicKey: boolean;
    mpWebhookSecret: boolean;
    mail: boolean;
    canSell: boolean;
    isMain: boolean;
}

interface Gw {
    issuerId: string;
    classId: string;
    saEmail: string;
    privateKeyConfigured: boolean;
    configured: boolean;
}

interface MpOauthAccount {
    /** Renovação falhou: precisa conectar de novo. */
    needsReconnect: boolean;
    nickname: string | null;
    mpUserId: string;
    liveMode: boolean | null;
    connectedAt: string;
    expiresAt: string | null;
}

/** "Conectar com Mercado Pago" (OAuth). Desligado, só vem `enabled: false`. */
type MpOauth =
    | { enabled: false }
    | {
          enabled: true;
          configured: boolean;
          connectUrl: string;
          disconnectUrl: string;
          flash: { type: 'success' | 'error'; message: string } | null;
          /** Super admin no "entrar como": não conecta pela organização. */
          blocked: boolean;
          /**
           * Organização principal sem conta conectada: vende pela conta do
           * Mercado Pago configurada no servidor.
           */
          legacy: boolean;
          /** Desconectar volta para a conta do servidor (organização principal). */
          legacyFallback: boolean;
          account: MpOauthAccount | null;
      };

interface SettingsProps {
    /**
     * organization: painel do organizador (nome, Mercado Pago dele, fatura, Pix).
     * platform: super admin em /admin (SMTP, Wallet, webhook, credenciais e padrões).
     */
    scope: 'organization' | 'platform';
    saveUrl: string;
    /** Nome público do organizador. */
    organizationName: string;
    /** E-mail público para dúvidas e reembolsos. */
    organizationEmail: string;
    /** Página pública do organizador. */
    organizationUrl: string;
    mp: Mp;
    mpOauth: MpOauth;
    asaas: AsaasDisplay;
    mail: Mail;
    mailBackup: MailBackup;
    mailUsage: MailUsage;
    gw: Gw;
    webhookUrl: string;
    setup: Setup;
    testMailUrl: string;
    testMpUrl: string;
}

type CheckStatus = 'ok' | 'warn' | 'fail';

interface MpCheck {
    key: string;
    label: string;
    status: CheckStatus;
    detail: string;
}

interface MpDiagnostic {
    ok: boolean;
    checks: MpCheck[];
}

const checkTone: Record<
    CheckStatus,
    { icon: 'check' | 'alert' | 'close'; dot: string; text: string }
> = {
    ok: {
        icon: 'check',
        dot: 'bg-success text-white',
        text: 'text-foreground',
    },
    warn: {
        icon: 'alert',
        dot: 'bg-warning text-warning-fg',
        text: 'text-foreground',
    },
    fail: {
        icon: 'close',
        dot: 'bg-danger text-white',
        text: 'text-foreground',
    },
};

/** Resultado de uma checagem: o que falhou e o que fazer a respeito. */
function DiagnosticItem({ check }: { check: MpCheck }) {
    const tone = checkTone[check.status];

    return (
        <li className="flex items-start gap-2.5">
            <span
                className={`mt-0.5 flex size-5 shrink-0 items-center justify-center rounded-full ${tone.dot}`}
            >
                <Icon name={tone.icon} size={12} />
            </span>
            <div className="min-w-0">
                <p className={`font-body text-sm font-medium ${tone.text}`}>
                    {check.label}
                </p>
                <p className="font-body text-xs text-muted-foreground">
                    {check.detail}
                </p>
            </div>
        </li>
    );
}

function ChecklistItem({ done, label }: { done: boolean; label: string }) {
    return (
        <li className="flex items-center gap-2.5 font-body text-sm">
            <span
                className={`flex size-5 shrink-0 items-center justify-center rounded-full ${
                    done
                        ? 'bg-success text-white'
                        : 'border border-border text-faint'
                }`}
            >
                <Icon name={done ? 'check' : 'clock'} size={12} />
            </span>
            <span
                className={done ? 'text-foreground' : 'text-muted-foreground'}
            >
                {label}
            </span>
        </li>
    );
}

function formatDate(iso: string | null): string {
    return iso
        ? new Date(iso).toLocaleDateString('pt-BR', {
              day: '2-digit',
              month: '2-digit',
              year: 'numeric',
          })
        : '—';
}

/** Conta do Mercado Pago que recebe as vendas, conectada por OAuth. */
function MercadoPagoConnection({
    oauth,
}: {
    oauth: Extract<MpOauth, { enabled: true }>;
}) {
    const { account } = oauth;

    function disconnect() {
        if (
            !window.confirm(
                oauth.legacyFallback
                    ? 'Desconectar a conta? As vendas novas voltam para a conta do Mercado Pago configurada no servidor.'
                    : 'Desconectar a conta? Novas vendas ficam bloqueadas até conectar outra.',
            )
        ) {
            return;
        }

        router.post(oauth.disconnectUrl, {}, { preserveScroll: true });
    }

    return (
        <div className="rounded-card border border-border bg-surface-2 p-4">
            {oauth.flash && (
                <p
                    role="status"
                    className={`mb-3 font-body text-sm ${
                        oauth.flash.type === 'error'
                            ? 'text-danger-text'
                            : 'text-success'
                    }`}
                >
                    {oauth.flash.message}
                </p>
            )}

            {oauth.blocked && (
                <p className="mb-3 font-body text-sm text-muted-foreground">
                    Você está no painel como super admin: conectar ou
                    desconectar o Mercado Pago é só com o organizador.
                </p>
            )}

            {account?.needsReconnect && (
                <p
                    role="alert"
                    className="mb-3 rounded-btn border border-warning bg-warning/10 p-3 font-body text-sm text-foreground"
                >
                    Não conseguimos renovar a conexão com o Mercado Pago. Clique
                    em “Reconectar” para continuar vendendo.
                </p>
            )}

            {account ? (
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="min-w-0">
                        <p className="font-body text-sm font-medium text-foreground">
                            {account.nickname ?? `Conta ${account.mpUserId}`}
                            {account.liveMode === false && ' (teste)'}
                        </p>
                        <p className="font-body text-xs text-muted-foreground">
                            Conectada em {formatDate(account.connectedAt)} ·{' '}
                            {account.needsReconnect
                                ? `vale até ${formatDate(account.expiresAt)}`
                                : `renovação automática antes de ${formatDate(account.expiresAt)}`}
                        </p>
                    </div>
                    {!oauth.blocked && (
                        <div className="flex gap-2">
                            <Button
                                asChild
                                variant={
                                    account.needsReconnect
                                        ? 'primary'
                                        : 'secondary'
                                }
                                size="sm"
                            >
                                <a href={oauth.connectUrl}>
                                    {account.needsReconnect
                                        ? 'Reconectar'
                                        : 'Trocar conta'}
                                </a>
                            </Button>
                            <Button
                                type="button"
                                variant="outline-danger"
                                size="sm"
                                onClick={disconnect}
                            >
                                Desconectar
                            </Button>
                        </div>
                    )}
                </div>
            ) : (
                <div className="flex flex-wrap items-center justify-between gap-3">
                    <p className="min-w-0 font-body text-sm text-muted-foreground">
                        {oauth.legacy
                            ? 'As vendas já caem na conta do Mercado Pago configurada no servidor. Se conectar outra conta aqui, ela passa a receber as vendas novas.'
                            : oauth.configured
                              ? 'Conecte a conta do Mercado Pago que vai receber as vendas.'
                              : 'Faltam o Client ID e o Client Secret da aplicação no servidor (.env).'}
                    </p>
                    {oauth.configured && !oauth.blocked && (
                        <Button asChild size="sm">
                            <a href={oauth.connectUrl}>
                                {oauth.legacy
                                    ? 'Conectar outra conta'
                                    : 'Conectar com Mercado Pago'}
                            </a>
                        </Button>
                    )}
                </div>
            )}
        </div>
    );
}

export default function Settings({
    scope,
    saveUrl,
    organizationName,
    organizationEmail,
    organizationUrl,
    mp,
    mpOauth,
    asaas,
    mail,
    mailBackup,
    mailUsage,
    gw,
    webhookUrl,
    setup,
    testMailUrl,
    testMpUrl,
}: SettingsProps) {
    const platform = scope === 'platform';
    const [testingMail, setTestingMail] = useState(false);
    const [testingMp, setTestingMp] = useState(false);
    const [mpDiagnostic, setMpDiagnostic] = useState<MpDiagnostic | null>(null);

    async function testMercadoPago() {
        if (testingMp) {
            return;
        }

        setTestingMp(true);

        try {
            const res = await api.post<MpDiagnostic>(testMpUrl);
            setMpDiagnostic(res);

            if (res.ok) {
                veludoToast.success('Mercado Pago', 'Integração funcionando.');
            } else {
                veludoToast.error(
                    'Mercado Pago',
                    'Encontramos problemas — veja os detalhes abaixo.',
                );
            }
        } catch (e) {
            const message =
                e instanceof ApiError
                    ? e.message
                    : 'Não foi possível rodar o diagnóstico.';
            veludoToast.error('Mercado Pago', message);
        } finally {
            setTestingMp(false);
        }
    }

    async function sendTestMail() {
        if (testingMail) {
            return;
        }

        setTestingMail(true);

        try {
            const res = await api.post<{ message: string }>(testMailUrl);
            veludoToast.success('E-mail de teste', res.message);
        } catch (e) {
            const message =
                e instanceof ApiError
                    ? e.message
                    : 'Falha ao enviar o e-mail de teste.';
            veludoToast.error('E-mail de teste', message);
        } finally {
            setTestingMail(false);
        }
    }

    const form = useForm({
        organization_name: organizationName,
        organization_email: organizationEmail,
        mp_access_token: '',
        mp_public_key: mp.publicKey,
        mp_webhook_secret: '',
        mp_statement_descriptor: mp.statementDescriptor,
        mp_pix_expiration: String(mp.pixExpiration || 30),

        mail_mailer: mail.mailer || 'smtp',
        mail_host: mail.host || '',
        mail_port: String(mail.port || 587),
        mail_username: mail.username || '',
        mail_password: '',
        mail_encryption: mail.encryption || 'tls',
        mail_from_address: mail.fromAddress || '',
        mail_from_name: mail.fromName || '',
        mail_daily_limit: String(mailUsage.dailyLimit),

        mail_backup_host: mailBackup.host || '',
        mail_backup_port: String(mailBackup.port || 587),
        mail_backup_username: mailBackup.username || '',
        mail_backup_password: '',
        mail_backup_encryption: mailBackup.encryption || 'tls',

        gw_issuer_id: gw.issuerId || '',
        gw_class_id: gw.classId || '',
        gw_sa_email: gw.saEmail || '',
        gw_private_key: '',
    });

    function submit(e: FormEvent) {
        e.preventDefault();
        form.post(saveUrl, {
            preserveScroll: true,
            onSuccess: () => {
                veludoToast.success(
                    'Configurações salvas',
                    'Parâmetros atualizados.',
                );
                form.setData('mp_access_token', '');
                form.setData('mp_webhook_secret', '');
                form.setData('mail_password', '');
                form.setData('mail_backup_password', '');
                form.setData('gw_private_key', '');
            },
        });
    }

    // Organizador: com OAuth, falta só conectar a conta. Plataforma: credenciais
    // (ou a aplicação OAuth), webhook e SMTP.
    // Organizador: o servidor diz se já pode vender (suspensão, provedor e conta
    // aprovada). Nunca "tudo pronto" só porque a tela abriu.
    const mpReady = platform
        ? mpOauth.enabled
            ? mpOauth.configured
            : setup.mpAccessToken && setup.mpPublicKey
        : setup.canSell;
    const allReady =
        mpReady && (!platform || (setup.mpWebhookSecret && setup.mail));
    // Diagnóstico confere as credenciais de quem as configura.
    const showDiagnostic = platform ? !mpOauth.enabled : mpOauth.enabled;

    return (
        <>
            <Head
                title={
                    platform
                        ? 'Admin — Configurações da plataforma'
                        : 'Painel — Configurações'
                }
            />
            <AdminPage>
                <PageHeader
                    title={
                        platform
                            ? 'Configurações da plataforma'
                            : 'Configurações'
                    }
                    description={
                        platform
                            ? 'Valem para todos os organizadores: e-mail, Google Wallet, webhook e padrões do Mercado Pago.'
                            : 'Preencha as etapas abaixo para deixar seus eventos prontos para vender.'
                    }
                />

                {/* Checklist */}
                <div className="rounded-card border border-border bg-surface p-4 sm:p-6">
                    <div className="flex items-center justify-between gap-3">
                        <h2 className="font-display text-display-sm text-foreground uppercase">
                            Pronto para vender
                        </h2>
                        <Badge tone={allReady ? 'success' : 'warning'}>
                            {allReady ? 'Tudo pronto' : 'Faltam etapas'}
                        </Badge>
                    </div>
                    <ul className="mt-4 flex flex-col gap-2.5">
                        {!platform && asaas.enabled && !setup.isMain && (
                            <>
                                <ChecklistItem
                                    done={asaas.account?.status === 'active'}
                                    label="Conta de pagamento aprovada pelo Asaas"
                                />
                                <ChecklistItem
                                    done={setup.canSell}
                                    label={
                                        setup.canSell
                                            ? 'Vendas liberadas'
                                            : 'Vendas liberadas pela Kena depois da aprovação'
                                    }
                                />
                            </>
                        )}
                        {mpOauth.enabled && !platform && !asaas.enabled && (
                            <ChecklistItem
                                done={setup.mpAccessToken && setup.mpPublicKey}
                                label={
                                    mpOauth.legacy
                                        ? 'Mercado Pago: vendas pela conta configurada no servidor'
                                        : 'Mercado Pago: conta conectada'
                                }
                            />
                        )}
                        {mpOauth.enabled && platform && (
                            <ChecklistItem
                                done={mpOauth.configured}
                                label="Mercado Pago: aplicação OAuth (Client ID e Secret)"
                            />
                        )}
                        {!mpOauth.enabled && !platform && setup.isMain && (
                            <ChecklistItem
                                done={setup.canSell}
                                label="Mercado Pago: vendas pela conta da plataforma"
                            />
                        )}
                        {!mpOauth.enabled &&
                            !platform &&
                            !setup.isMain &&
                            !asaas.enabled && (
                                <ChecklistItem
                                    done={false}
                                    label="Conta de pagamento: ainda não disponível. Fale com a Kena."
                                />
                            )}
                        {!mpOauth.enabled && platform && (
                            <>
                                <ChecklistItem
                                    done={setup.mpAccessToken}
                                    label="Mercado Pago: Access Token"
                                />
                                <ChecklistItem
                                    done={setup.mpPublicKey}
                                    label="Mercado Pago: Public Key"
                                />
                            </>
                        )}
                        {platform && (
                            <>
                                <ChecklistItem
                                    done={setup.mpWebhookSecret}
                                    label="Mercado Pago: Webhook Secret"
                                />
                                <ChecklistItem
                                    done={setup.mail}
                                    label="E-mail (SMTP) configurado"
                                />
                            </>
                        )}
                    </ul>

                    {showDiagnostic && (
                        <div className="mt-5 border-t border-border pt-4">
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <div className="min-w-0">
                                    <p className="kicker text-faint">
                                        Diagnóstico da integração
                                    </p>
                                    <p className="mt-1 font-body text-xs text-muted-foreground">
                                        Confere as credenciais direto na API do
                                        Mercado Pago. Não cria cobrança nem
                                        deixa registro na sua conta.
                                    </p>
                                </div>
                                <Button
                                    type="button"
                                    variant="secondary"
                                    size="sm"
                                    onClick={testMercadoPago}
                                    disabled={testingMp}
                                >
                                    {testingMp
                                        ? 'Testando…'
                                        : 'Testar integração'}
                                </Button>
                            </div>

                            {mpDiagnostic && (
                                <div
                                    className={`mt-4 rounded-card border p-4 ${
                                        mpDiagnostic.ok
                                            ? 'border-success bg-success/5'
                                            : 'border-danger bg-danger/5'
                                    }`}
                                >
                                    <p className="font-body text-sm font-medium text-foreground">
                                        {mpDiagnostic.ok
                                            ? 'Integração pronta para receber pagamentos.'
                                            : 'A integração não está pronta:'}
                                    </p>
                                    <ul className="mt-3 flex flex-col gap-3">
                                        {mpDiagnostic.checks.map((check) => (
                                            <DiagnosticItem
                                                key={check.key}
                                                check={check}
                                            />
                                        ))}
                                    </ul>
                                </div>
                            )}
                        </div>
                    )}

                    {platform && (
                        <>
                            <div className="mt-5 border-t border-border pt-4">
                                <p className="kicker text-faint">
                                    URL do webhook (cole no painel do Mercado
                                    Pago)
                                </p>
                                <div className="mt-2 flex items-center gap-2">
                                    <code className="min-w-0 flex-1 truncate rounded-btn border border-border bg-bg px-3 py-2 font-mono text-xs text-muted-foreground">
                                        {webhookUrl}
                                    </code>
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        size="sm"
                                        onClick={() => {
                                            void navigator.clipboard?.writeText(
                                                webhookUrl,
                                            );
                                            veludoToast.success(
                                                'Copiado',
                                                'URL do webhook na área de transferência.',
                                            );
                                        }}
                                    >
                                        Copiar
                                    </Button>
                                </div>
                            </div>

                            <p className="mt-4 flex items-start gap-1.5 font-body text-[11px] text-faint">
                                <Icon name="info" size={14} className="mt-px" />
                                <span>
                                    Os e-mails são enviados em segundo plano —
                                    mantenha um <strong>worker de fila</strong>{' '}
                                    rodando no servidor (`php artisan
                                    queue:work`).
                                </span>
                            </p>
                        </>
                    )}
                </div>

                <form
                    onSubmit={submit}
                    className="mt-6 grid items-start gap-5 lg:grid-cols-2 lg:gap-6"
                >
                    {/* Organização */}
                    {!platform && (
                        <div className="rounded-card border border-border bg-surface p-4 sm:p-6">
                            <FormField
                                label="Nome do organizador"
                                htmlFor="organization_name"
                                helper="Aparece para o público no evento, na sua página e no e-mail dos ingressos."
                                error={form.errors.organization_name}
                            >
                                <Input
                                    id="organization_name"
                                    value={form.data.organization_name}
                                    maxLength={120}
                                    onChange={(e) =>
                                        form.setData(
                                            'organization_name',
                                            e.target.value,
                                        )
                                    }
                                />
                            </FormField>
                            <p className="mt-3 font-body text-xs text-muted-foreground">
                                Sua página pública:{' '}
                                <a
                                    href={organizationUrl}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="break-all text-accent-text underline-offset-4 hover:underline"
                                >
                                    {organizationUrl}
                                </a>{' '}
                                (aparece quando houver evento à venda).
                            </p>
                            <FormField
                                label="E-mail de contato"
                                htmlFor="organization_email"
                                helper="Aparece no evento e no e-mail dos ingressos para dúvidas e pedidos de reembolso."
                                error={form.errors.organization_email}
                                className="mt-4"
                            >
                                <Input
                                    id="organization_email"
                                    type="email"
                                    value={form.data.organization_email}
                                    onChange={(e) =>
                                        form.setData(
                                            'organization_email',
                                            e.target.value,
                                        )
                                    }
                                    placeholder="contato@suaprodutora.com.br"
                                />
                            </FormField>
                        </div>
                    )}

                    {/* Mercado Pago */}
                    {!platform && asaas.enabled ? (
                        <AsaasAccountCard asaas={asaas} />
                    ) : (
                        <div className="rounded-card border border-border bg-surface p-4 sm:p-6">
                            <div className="flex items-center justify-between gap-3 border-b border-border pb-4">
                                <div className="flex items-center gap-2">
                                    <Icon
                                        name="credit-card"
                                        size={18}
                                        className="text-accent"
                                    />
                                    <h2 className="font-display text-display-sm text-foreground uppercase">
                                        Mercado Pago
                                    </h2>
                                </div>
                                <Badge
                                    tone={
                                        mp.accessTokenConfigured
                                            ? 'success'
                                            : 'warning'
                                    }
                                >
                                    {mp.accessTokenConfigured
                                        ? 'Configurado'
                                        : 'Pendente'}
                                </Badge>
                            </div>

                            <div className="mt-5 flex flex-col gap-4">
                                {mpOauth.enabled ? (
                                    platform ? (
                                        <p className="font-body text-sm text-muted-foreground">
                                            Cada organizador conecta a própria
                                            conta do Mercado Pago no painel
                                            dele. Aqui ficam o webhook e os
                                            padrões.
                                        </p>
                                    ) : (
                                        <MercadoPagoConnection
                                            oauth={mpOauth}
                                        />
                                    )
                                ) : !platform ? (
                                    <p className="font-body text-sm text-muted-foreground">
                                        As vendas usam a conta do Mercado Pago
                                        da plataforma.
                                    </p>
                                ) : (
                                    <>
                                        <FormField
                                            label="Public Key"
                                            htmlFor="mp_public_key"
                                            helper="Chave pública usada no checkout (Bricks)."
                                        >
                                            <Input
                                                id="mp_public_key"
                                                value={form.data.mp_public_key}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'mp_public_key',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="APP_USR-..."
                                            />
                                        </FormField>

                                        <FormField
                                            label="Access Token"
                                            htmlFor="mp_access_token"
                                            helper={
                                                mp.accessTokenConfigured
                                                    ? 'Já configurado — deixe em branco para manter.'
                                                    : 'Token secreto do servidor.'
                                            }
                                            error={form.errors.mp_access_token}
                                        >
                                            <Input
                                                id="mp_access_token"
                                                type="password"
                                                autoComplete="off"
                                                value={
                                                    form.data.mp_access_token
                                                }
                                                onChange={(e) =>
                                                    form.setData(
                                                        'mp_access_token',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder={
                                                    mp.accessTokenConfigured
                                                        ? '•••••••• (configurado)'
                                                        : 'APP_USR-...'
                                                }
                                            />
                                        </FormField>
                                    </>
                                )}

                                {platform && (
                                    <FormField
                                        label="Webhook Secret"
                                        htmlFor="mp_webhook_secret"
                                        helper={
                                            mp.webhookSecretConfigured
                                                ? 'Já configurado — deixe em branco para manter.'
                                                : 'Assinatura dos webhooks do Mercado Pago.'
                                        }
                                        error={form.errors.mp_webhook_secret}
                                    >
                                        <Input
                                            id="mp_webhook_secret"
                                            type="password"
                                            autoComplete="off"
                                            value={form.data.mp_webhook_secret}
                                            onChange={(e) =>
                                                form.setData(
                                                    'mp_webhook_secret',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder={
                                                mp.webhookSecretConfigured
                                                    ? '•••••••• (configurado)'
                                                    : ''
                                            }
                                        />
                                    </FormField>
                                )}

                                <div className="grid gap-4 sm:grid-cols-2">
                                    <FormField
                                        label="Descritor na fatura"
                                        htmlFor="mp_statement_descriptor"
                                    >
                                        <Input
                                            id="mp_statement_descriptor"
                                            value={
                                                form.data
                                                    .mp_statement_descriptor
                                            }
                                            onChange={(e) =>
                                                form.setData(
                                                    'mp_statement_descriptor',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="KENA INGRESSOS"
                                        />
                                    </FormField>
                                    <FormField
                                        label="Expiração do Pix (min)"
                                        htmlFor="mp_pix_expiration"
                                        error={form.errors.mp_pix_expiration}
                                    >
                                        <Input
                                            id="mp_pix_expiration"
                                            type="number"
                                            inputMode="numeric"
                                            value={form.data.mp_pix_expiration}
                                            onChange={(e) =>
                                                form.setData(
                                                    'mp_pix_expiration',
                                                    e.target.value,
                                                )
                                            }
                                        />
                                    </FormField>
                                </div>
                            </div>
                        </div>
                    )}

                    {platform && (
                        <>
                            {/* E-mail (SMTP) */}
                            <div className="rounded-card border border-border bg-surface p-4 sm:p-6">
                                <div className="flex items-center justify-between gap-3 border-b border-border pb-4">
                                    <div className="flex items-center gap-2">
                                        <Icon
                                            name="info"
                                            size={18}
                                            className="text-accent"
                                        />
                                        <h2 className="font-display text-display-sm text-foreground uppercase">
                                            E-mail (SMTP)
                                        </h2>
                                    </div>
                                    <Badge
                                        tone={
                                            setup.mail ? 'success' : 'warning'
                                        }
                                    >
                                        {setup.mail
                                            ? 'Configurado'
                                            : 'Pendente'}
                                    </Badge>
                                </div>

                                {/* Cota do dia no SMTP principal (Brevo grátis: 300/dia). */}
                                <div
                                    className={`mt-5 rounded-btn border p-4 ${mailUsage.over ? 'border-danger bg-danger/10' : mailUsage.warn ? 'border-warning bg-warning/15' : 'border-border bg-bg'}`}
                                >
                                    <div className="flex flex-wrap items-baseline justify-between gap-2">
                                        <p className="font-body text-sm text-foreground">
                                            <strong className="tabular-nums">
                                                {mailUsage.sentToday}
                                            </strong>{' '}
                                            de{' '}
                                            <span className="tabular-nums">
                                                {mailUsage.dailyLimit}
                                            </span>{' '}
                                            e-mails enviados hoje
                                        </p>
                                        <span className="font-body text-xs text-faint">
                                            zera à meia-noite (Brasília)
                                        </span>
                                    </div>
                                    <div className="mt-2 h-2 w-full overflow-hidden rounded-full bg-surface-2">
                                        <div
                                            className={`h-full rounded-full ${mailUsage.over ? 'bg-danger' : mailUsage.warn ? 'bg-warning' : 'bg-accent'}`}
                                            style={{
                                                width: `${Math.min(100, Math.round((mailUsage.sentToday / mailUsage.dailyLimit) * 100))}%`,
                                            }}
                                        />
                                    </div>
                                    {(mailUsage.warn || mailUsage.over) && (
                                        <p
                                            role="status"
                                            className="mt-2 font-body text-xs text-foreground"
                                        >
                                            {mailUsage.over
                                                ? mailBackup.configured
                                                    ? 'Limite do dia atingido: os e-mails estão saindo pelo SMTP secundário.'
                                                    : 'Limite do dia atingido e sem SMTP secundário: os e-mails podem não sair até amanhã.'
                                                : mailBackup.configured
                                                  ? 'Perto do limite do dia. Quando passar, o SMTP secundário assume sozinho.'
                                                  : 'Perto do limite do dia. Configure um SMTP secundário abaixo.'}
                                        </p>
                                    )}
                                </div>

                                <div className="mt-5 flex flex-col gap-4">
                                    <div className="grid gap-4 sm:grid-cols-[1fr_120px]">
                                        <FormField
                                            label="Servidor (host)"
                                            htmlFor="mail_host"
                                            error={form.errors.mail_host}
                                        >
                                            <Input
                                                id="mail_host"
                                                value={form.data.mail_host}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'mail_host',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="smtp.seuprovedor.com"
                                            />
                                        </FormField>
                                        <FormField
                                            label="Porta"
                                            htmlFor="mail_port"
                                            error={form.errors.mail_port}
                                        >
                                            <Input
                                                id="mail_port"
                                                type="number"
                                                inputMode="numeric"
                                                value={form.data.mail_port}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'mail_port',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="587"
                                            />
                                        </FormField>
                                    </div>

                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <FormField
                                            label="Usuário"
                                            htmlFor="mail_username"
                                            error={form.errors.mail_username}
                                        >
                                            <Input
                                                id="mail_username"
                                                value={form.data.mail_username}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'mail_username',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="usuario@provedor.com"
                                            />
                                        </FormField>
                                        <FormField
                                            label="Senha"
                                            htmlFor="mail_password"
                                            helper={
                                                mail.passwordConfigured
                                                    ? 'Já configurada — deixe em branco para manter.'
                                                    : undefined
                                            }
                                            error={form.errors.mail_password}
                                        >
                                            <Input
                                                id="mail_password"
                                                type="password"
                                                autoComplete="off"
                                                value={form.data.mail_password}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'mail_password',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder={
                                                    mail.passwordConfigured
                                                        ? '•••••••• (configurada)'
                                                        : ''
                                                }
                                            />
                                        </FormField>
                                    </div>

                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <FormField
                                            label="Criptografia"
                                            htmlFor="mail_encryption"
                                        >
                                            <Select
                                                id="mail_encryption"
                                                value={
                                                    form.data.mail_encryption
                                                }
                                                onChange={(e) =>
                                                    form.setData(
                                                        'mail_encryption',
                                                        e.target.value,
                                                    )
                                                }
                                            >
                                                <option value="tls">
                                                    TLS (porta 587)
                                                </option>
                                                <option value="ssl">
                                                    SSL (porta 465)
                                                </option>
                                                <option value="none">
                                                    Nenhuma
                                                </option>
                                            </Select>
                                        </FormField>
                                        <FormField
                                            label="Limite diário do principal"
                                            htmlFor="mail_daily_limit"
                                            error={form.errors.mail_daily_limit}
                                            helper="Brevo grátis: 300 por dia. Só para o aviso acima."
                                        >
                                            <Input
                                                id="mail_daily_limit"
                                                type="number"
                                                inputMode="numeric"
                                                min={1}
                                                value={
                                                    form.data.mail_daily_limit
                                                }
                                                onChange={(e) =>
                                                    form.setData(
                                                        'mail_daily_limit',
                                                        e.target.value,
                                                    )
                                                }
                                            />
                                        </FormField>
                                    </div>

                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <FormField
                                            label="Remetente (e-mail)"
                                            htmlFor="mail_from_address"
                                            error={
                                                form.errors.mail_from_address
                                            }
                                        >
                                            <Input
                                                id="mail_from_address"
                                                type="email"
                                                value={
                                                    form.data.mail_from_address
                                                }
                                                onChange={(e) =>
                                                    form.setData(
                                                        'mail_from_address',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="contato@kena.com.br"
                                            />
                                        </FormField>
                                        <FormField
                                            label="Remetente (nome)"
                                            htmlFor="mail_from_name"
                                        >
                                            <Input
                                                id="mail_from_name"
                                                value={form.data.mail_from_name}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'mail_from_name',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="Kena"
                                            />
                                        </FormField>
                                    </div>
                                </div>

                                {/* SMTP secundário: assume sozinho se o principal recusar (ex.: cota do dia). */}
                                <div className="mt-6 rounded-btn border border-dashed border-border p-4">
                                    <div className="flex items-center justify-between gap-3">
                                        <h3 className="font-body text-sm font-semibold text-foreground">
                                            SMTP secundário (reserva)
                                        </h3>
                                        <Badge
                                            tone={
                                                mailBackup.configured
                                                    ? 'success'
                                                    : 'neutral'
                                            }
                                        >
                                            {mailBackup.configured
                                                ? 'Ativo'
                                                : 'Desligado'}
                                        </Badge>
                                    </div>
                                    <p className="mt-1 font-body text-xs text-muted-foreground">
                                        Se o principal recusar um envio (por
                                        exemplo, porque a cota grátis do dia
                                        acabou), o e-mail sai por aqui na hora,
                                        sem se perder. Opções grátis: outra
                                        conta Brevo (300/dia), SMTP2GO
                                        (1.000/mês) ou um Gmail com senha de app
                                        (500/dia). O remetente precisa ser
                                        aceito por esse provedor. Deixe o
                                        servidor em branco para desligar.
                                    </p>
                                    <div className="mt-4 flex flex-col gap-4">
                                        <div className="grid gap-4 sm:grid-cols-[1fr_120px]">
                                            <FormField
                                                label="Servidor (host)"
                                                htmlFor="mail_backup_host"
                                                error={
                                                    form.errors.mail_backup_host
                                                }
                                            >
                                                <Input
                                                    id="mail_backup_host"
                                                    value={
                                                        form.data
                                                            .mail_backup_host
                                                    }
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'mail_backup_host',
                                                            e.target.value,
                                                        )
                                                    }
                                                    placeholder="mail.smtp2go.com"
                                                />
                                            </FormField>
                                            <FormField
                                                label="Porta"
                                                htmlFor="mail_backup_port"
                                                error={
                                                    form.errors.mail_backup_port
                                                }
                                            >
                                                <Input
                                                    id="mail_backup_port"
                                                    type="number"
                                                    inputMode="numeric"
                                                    value={
                                                        form.data
                                                            .mail_backup_port
                                                    }
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'mail_backup_port',
                                                            e.target.value,
                                                        )
                                                    }
                                                />
                                            </FormField>
                                        </div>
                                        <div className="grid gap-4 sm:grid-cols-2">
                                            <FormField
                                                label="Usuário"
                                                htmlFor="mail_backup_username"
                                                error={
                                                    form.errors
                                                        .mail_backup_username
                                                }
                                            >
                                                <Input
                                                    id="mail_backup_username"
                                                    autoComplete="off"
                                                    value={
                                                        form.data
                                                            .mail_backup_username
                                                    }
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'mail_backup_username',
                                                            e.target.value,
                                                        )
                                                    }
                                                />
                                            </FormField>
                                            <FormField
                                                label="Senha"
                                                htmlFor="mail_backup_password"
                                                error={
                                                    form.errors
                                                        .mail_backup_password
                                                }
                                                helper={
                                                    mailBackup.passwordConfigured
                                                        ? 'Já configurada. Em branco = manter.'
                                                        : undefined
                                                }
                                            >
                                                <Input
                                                    id="mail_backup_password"
                                                    type="password"
                                                    autoComplete="new-password"
                                                    value={
                                                        form.data
                                                            .mail_backup_password
                                                    }
                                                    onChange={(e) =>
                                                        form.setData(
                                                            'mail_backup_password',
                                                            e.target.value,
                                                        )
                                                    }
                                                    placeholder={
                                                        mailBackup.passwordConfigured
                                                            ? '••••••••'
                                                            : ''
                                                    }
                                                />
                                            </FormField>
                                        </div>
                                        <FormField
                                            label="Criptografia"
                                            htmlFor="mail_backup_encryption"
                                        >
                                            <Select
                                                id="mail_backup_encryption"
                                                value={
                                                    form.data
                                                        .mail_backup_encryption
                                                }
                                                onChange={(e) =>
                                                    form.setData(
                                                        'mail_backup_encryption',
                                                        e.target.value,
                                                    )
                                                }
                                            >
                                                <option value="tls">
                                                    TLS (porta 587)
                                                </option>
                                                <option value="ssl">
                                                    SSL (porta 465)
                                                </option>
                                                <option value="none">
                                                    Nenhuma
                                                </option>
                                            </Select>
                                        </FormField>
                                    </div>
                                </div>

                                <div className="mt-5 flex flex-wrap items-center gap-3 border-t border-border pt-4">
                                    <Button
                                        type="button"
                                        variant="secondary"
                                        size="sm"
                                        onClick={sendTestMail}
                                        disabled={testingMail}
                                    >
                                        <Icon name="info" size={15} />
                                        {testingMail
                                            ? 'Enviando…'
                                            : 'Enviar e-mail de teste'}
                                    </Button>
                                    <span className="font-body text-[11px] text-faint">
                                        Vai para o seu e-mail. Salve as
                                        configurações antes de testar.
                                    </span>
                                </div>

                                <p className="mt-4 flex items-start gap-1.5 font-body text-[11px] text-faint">
                                    <Icon
                                        name="shield"
                                        size={14}
                                        className="mt-px text-success"
                                    />
                                    Segredos são guardados encriptados no banco
                                    (AES via APP_KEY) e nunca retornam ao
                                    navegador.
                                </p>
                            </div>

                            {/* Google Wallet (opcional) */}
                            <div className="rounded-card border border-border bg-surface p-4 sm:p-6">
                                <div className="flex items-center justify-between gap-3 border-b border-border pb-4">
                                    <div className="flex items-center gap-2">
                                        <Icon
                                            name="ticket"
                                            size={18}
                                            className="text-accent"
                                        />
                                        <h2 className="font-display text-display-sm text-foreground uppercase">
                                            Google Wallet
                                        </h2>
                                    </div>
                                    <Badge
                                        tone={
                                            gw.configured
                                                ? 'success'
                                                : 'neutral'
                                        }
                                    >
                                        {gw.configured
                                            ? 'Configurado'
                                            : 'Opcional'}
                                    </Badge>
                                </div>
                                <p className="mt-3 font-body text-xs text-muted-foreground">
                                    Habilita o botão "Adicionar ao Google
                                    Wallet" nos ingressos. Antes de preencher os
                                    campos abaixo, é preciso fazer um cadastro
                                    único no Google (fora daqui):
                                </p>

                                <ol className="mt-3 flex flex-col gap-2 border-l-2 border-border pl-4 font-body text-xs text-muted-foreground">
                                    <li>
                                        <strong className="text-foreground">
                                            1.
                                        </strong>{' '}
                                        Crie (ou acesse) sua conta de emissor no{' '}
                                        <a
                                            href="https://pay.google.com/business/console"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="text-accent-text hover:underline"
                                        >
                                            Google Wallet Console
                                        </a>{' '}
                                        — lá você encontra o{' '}
                                        <strong className="text-foreground">
                                            Issuer ID
                                        </strong>
                                        .
                                    </li>
                                    <li>
                                        <strong className="text-foreground">
                                            2.
                                        </strong>{' '}
                                        Ainda no Wallet Console, crie uma{' '}
                                        <strong className="text-foreground">
                                            Generic Class
                                        </strong>{' '}
                                        para o evento — o identificador dela é o{' '}
                                        <strong className="text-foreground">
                                            Class ID
                                        </strong>
                                        .
                                    </li>
                                    <li>
                                        <strong className="text-foreground">
                                            3.
                                        </strong>{' '}
                                        No{' '}
                                        <a
                                            href="https://console.cloud.google.com/iam-admin/serviceaccounts"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            className="text-accent-text hover:underline"
                                        >
                                            Google Cloud Console
                                        </a>
                                        , crie uma service account e gere uma
                                        chave em formato JSON. Libere o e-mail
                                        dela como colaboradora no Wallet Console
                                        (passo 1).
                                    </li>
                                    <li>
                                        <strong className="text-foreground">
                                            4.
                                        </strong>{' '}
                                        Abra o JSON baixado: copie{' '}
                                        <code className="rounded bg-bg px-1 py-0.5 font-mono">
                                            client_email
                                        </code>{' '}
                                        para "Service account" e{' '}
                                        <code className="rounded bg-bg px-1 py-0.5 font-mono">
                                            private_key
                                        </code>{' '}
                                        (inteira, com as linhas{' '}
                                        <code className="rounded bg-bg px-1 py-0.5 font-mono">
                                            BEGIN/END
                                        </code>
                                        ) para "Chave privada" abaixo.
                                    </li>
                                </ol>

                                <div className="mt-5 flex flex-col gap-4">
                                    <div className="grid gap-4 sm:grid-cols-2">
                                        <FormField
                                            label="Issuer ID"
                                            htmlFor="gw_issuer_id"
                                            error={form.errors.gw_issuer_id}
                                        >
                                            <Input
                                                id="gw_issuer_id"
                                                value={form.data.gw_issuer_id}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'gw_issuer_id',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="3388000000000000000"
                                            />
                                        </FormField>
                                        <FormField
                                            label="Class ID (sufixo)"
                                            htmlFor="gw_class_id"
                                            error={form.errors.gw_class_id}
                                        >
                                            <Input
                                                id="gw_class_id"
                                                value={form.data.gw_class_id}
                                                onChange={(e) =>
                                                    form.setData(
                                                        'gw_class_id',
                                                        e.target.value,
                                                    )
                                                }
                                                placeholder="kena_evento"
                                            />
                                        </FormField>
                                    </div>
                                    <FormField
                                        label="Service account (e-mail)"
                                        htmlFor="gw_sa_email"
                                        error={form.errors.gw_sa_email}
                                    >
                                        <Input
                                            id="gw_sa_email"
                                            type="email"
                                            value={form.data.gw_sa_email}
                                            onChange={(e) =>
                                                form.setData(
                                                    'gw_sa_email',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="kena@projeto.iam.gserviceaccount.com"
                                        />
                                    </FormField>
                                    <FormField
                                        label="Chave privada (PEM)"
                                        htmlFor="gw_private_key"
                                        helper={
                                            gw.privateKeyConfigured
                                                ? 'Já configurada — deixe em branco para manter.'
                                                : 'Cole a private_key da service account (-----BEGIN PRIVATE KEY----- …).'
                                        }
                                        error={form.errors.gw_private_key}
                                    >
                                        <Textarea
                                            id="gw_private_key"
                                            rows={4}
                                            className="font-mono text-xs"
                                            value={form.data.gw_private_key}
                                            onChange={(e) =>
                                                form.setData(
                                                    'gw_private_key',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder={
                                                gw.privateKeyConfigured
                                                    ? '•••••••• (configurada)'
                                                    : '-----BEGIN PRIVATE KEY-----'
                                            }
                                        />
                                    </FormField>
                                </div>
                            </div>
                        </>
                    )}

                    <div className="lg:col-span-2">
                        <FormActions>
                            <Button type="submit" disabled={form.processing}>
                                {form.processing ? 'Salvando…' : 'Salvar'}
                            </Button>
                        </FormActions>
                    </div>
                </form>
            </AdminPage>
        </>
    );
}
