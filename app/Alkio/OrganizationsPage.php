<?php

namespace App\Alkio;

use Alkio\Panel\Pages\Page;
use Alkio\Panel\Pages\Ui;
use App\Models\Event;
use App\Models\Order;
use App\Models\Organization;
use App\Models\PanelUser;
use App\Models\PlatformAuditLog;
use App\Support\Money;
use App\Support\Platform\OrganizationAdmin;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Organizações: status, conta de pagamento, taxas e ações do superadmin. */
class OrganizationsPage extends Page
{
    public function key(): string
    {
        return 'organizacoes';
    }

    public function label(): string
    {
        return 'Organizações';
    }

    public function icon(): string
    {
        return 'Building2';
    }

    public function group(): string
    {
        return 'Plataforma';
    }

    public function sort(): int
    {
        return 10;
    }

    public function render(Request $request): array
    {
        $q = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');

        $paid = Order::query()
            ->where('status', Order::STATUS_PAID)
            ->selectRaw('organization_id, count(*) as orders, sum(total_cents) as gross, sum(fee_cents) as fees')
            ->groupBy('organization_id')
            ->get()
            ->keyBy('organization_id');
        $events = Event::query()->selectRaw('organization_id, count(*) as total')->groupBy('organization_id')->pluck('total', 'organization_id');
        $payments = Concerns::paymentStatuses();
        $defaultFee = (float) config('kena.service_fee_percent', 6);
        $defaultPhotoFee = (float) config('kena.photo_fee_percent', 6);

        $rows = Organization::query()
            ->when(in_array($status, [Organization::STATUS_ACTIVE, Organization::STATUS_SUSPENDED], true), fn ($query) => $query->where('status', $status))
            ->when($q !== '', fn ($query) => $query->where(fn ($w) => $w
                ->where('name', 'like', "%{$q}%")
                ->orWhere('contact_email', 'like', "%{$q}%")
                ->orWhereIn('id', PanelUser::query()->where('email', 'like', "%{$q}%")->select('organization_id'))))
            ->orderBy('name')
            ->get()
            ->map(function (Organization $org) use ($paid, $events, $payments, $defaultFee, $defaultPhotoFee): array {
                $stats = $paid->get($org->id);
                $owner = OrganizationAdmin::owner($org);

                return [
                    'id' => $org->id,
                    'name' => $org->name,
                    'owner' => $owner?->email,
                    'status' => $org->status,
                    'active' => ! $org->isSuspended(),
                    'payment' => Concerns::paymentStatus($payments, $org->id),
                    'fee' => $org->service_fee_percent !== null ? (float) $org->service_fee_percent : $defaultFee,
                    'photoFee' => $org->photo_fee_percent !== null ? (float) $org->photo_fee_percent : $defaultPhotoFee,
                    'events' => (int) ($events[$org->id] ?? 0),
                    'orders' => (int) ($stats->orders ?? 0),
                    'gross' => Money::toReais((int) ($stats->gross ?? 0)),
                    'fees' => Money::toReais((int) ($stats->fees ?? 0)),
                    'hasOwner' => $owner !== null,
                ];
            })
            ->values()
            ->all();

        return [
            'description' => 'Organizadores cadastrados, conta de pagamento e taxas. Clique no nome para ver os detalhes.',
            'actions' => [$this->createAction()],
            'filters' => [
                Ui::filter('status', 'Status', 'select', ['options' => [
                    ['value' => '', 'label' => 'Todas'],
                    ['value' => Organization::STATUS_ACTIVE, 'label' => 'Ativas'],
                    ['value' => Organization::STATUS_SUSPENDED, 'label' => 'Suspensas'],
                ]]),
                Ui::filter('q', 'Buscar', 'search', ['placeholder' => 'Nome ou e-mail']),
            ],
            'blocks' => [
                Ui::table(
                    [
                        Ui::column('name', 'Organização'),
                        Ui::column('owner', 'Responsável', 'text', ['muted' => true]),
                        Ui::column('status', 'Status', 'badge', self::statusBadge()),
                        Ui::column('payment', 'Pagamento', 'badge', ['tones' => Concerns::PAYMENT_TONES, 'labels' => Concerns::PAYMENT_LABELS]),
                        Ui::column('fee', 'Taxa', 'percent'),
                        Ui::column('events', 'Eventos', 'number'),
                        Ui::column('gross', 'Vendido', 'money'),
                        Ui::column('fees', 'Taxas', 'money'),
                    ],
                    $rows,
                    [
                        'link' => true,
                        'empty' => 'Nenhuma organização encontrada.',
                        'actions' => $this->rowActions(),
                    ],
                ),
            ],
        ];
    }

    public function detail(Request $request, string $record): ?array
    {
        $org = Organization::query()->find((int) $record);
        if ($org === null) {
            return null;
        }

        $stats = Order::query()->where('organization_id', $org->id)->where('status', Order::STATUS_PAID)
            ->toBase()->selectRaw('count(*) as orders, coalesce(sum(total_cents), 0) as gross, coalesce(sum(fee_cents), 0) as fees')->first();
        $owner = OrganizationAdmin::owner($org);
        $payment = Concerns::paymentStatus(Concerns::paymentStatuses(), $org->id);
        $defaultFee = (float) config('kena.service_fee_percent', 6);
        $defaultPhotoFee = (float) config('kena.photo_fee_percent', 6);

        $team = PanelUser::query()->where('organization_id', $org->id)->orderBy('id')->get()
            ->map(fn (PanelUser $u): array => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role,
                'verified' => $u->email_verified_at !== null ? 'yes' : 'no',
                'unverified' => $u->email_verified_at === null,
            ])->all();

        $events = Event::query()->where('organization_id', $org->id)->latest('id')->limit(10)->get()
            ->map(fn (Event $e): array => [
                'id' => $e->id,
                'title' => ['label' => $e->title, 'href' => route('events.show', $e->slug)],
                'status' => $e->status,
                'created' => $e->created_at?->toIso8601String(),
            ])->all();

        $logs = PlatformAuditLog::query()->with('admin')->where('organization_id', $org->id)->latest('id')->limit(10)->get()
            ->map(fn (PlatformAuditLog $log): array => [
                'id' => $log->id,
                'when' => $log->created_at->toIso8601String(),
                'admin' => $log->admin->name ?? '—',
                'action' => AuditPage::LABELS[$log->action] ?? $log->action,
            ])->all();

        $row = ['id' => $org->id, 'active' => ! $org->isSuspended(), 'hasOwner' => $owner !== null, 'canUseAsaas' => OrganizationAdmin::canUseAsaas($org)];

        return [
            'title' => $org->name,
            'description' => 'Cadastrada em '.($org->created_at?->format('d/m/Y') ?? '—').' · /o/'.$org->slug,
            'actions' => array_values(array_filter(
                [...$this->rowActions(), $this->feesAction($org), $this->asaasAction(), ...($owner !== null ? [$this->ownerAction($owner)] : [])],
                fn (array $a): bool => (! isset($a['when']) || $row[$a['when']]) && (! isset($a['unless']) || ! $row[$a['unless']]),
            )),
            'blocks' => [
                ...($org->isSuspended() ? [Ui::notice('Motivo: '.($org->suspended_reason ?: 'não informado').'. O organizador ainda entra no painel para ver pedidos e estornar.', 'bad', 'Vendas suspensas')] : []),
                Ui::stats([
                    Ui::stat('Vendido', Money::toReais((int) ($stats->gross ?? 0)), 'money', ((int) ($stats->orders ?? 0)).' pedidos pagos', 'good', 'Wallet'),
                    Ui::stat('Taxas da Kena', Money::toReais((int) ($stats->fees ?? 0)), 'money', null, 'info', 'CreditCard'),
                    Ui::stat('Taxa de ingressos', $org->service_fee_percent !== null ? (float) $org->service_fee_percent : $defaultFee, 'percent', $org->service_fee_percent !== null ? 'negociada' : 'padrão da plataforma'),
                    Ui::stat('Taxa de fotos', $org->photo_fee_percent !== null ? (float) $org->photo_fee_percent : $defaultPhotoFee, 'percent', $org->photo_fee_percent !== null ? 'negociada' : 'padrão da plataforma'),
                ]),
                Ui::columns(
                    [Ui::details([
                        Ui::item('Responsável', $owner->name ?? '—'),
                        Ui::item('E-mail', $owner->email ?? '—'),
                        Ui::item('E-mail de contato', $org->contact_email ?? '—'),
                        Ui::item('Status', $org->status, 'badge', self::statusBadge()),
                        Ui::item('Pagamento', $payment, 'badge', ['tones' => Concerns::PAYMENT_TONES, 'labels' => Concerns::PAYMENT_LABELS]),
                        Ui::item('Vende por', $org->payment_provider === Organization::PROVIDER_ASAAS ? 'Asaas' : 'Mercado Pago'),
                        Ui::item('Página pública', ['label' => '/o/'.$org->slug, 'href' => route('organizers.show', $org->slug)], 'link'),
                    ], 'Conta')],
                    [Ui::table(
                        [
                            Ui::column('name', 'Nome'),
                            Ui::column('email', 'E-mail', 'text', ['muted' => true]),
                            Ui::column('role', 'Papel', 'badge', ['labels' => ['organizer' => 'Organizador', 'staff' => 'Check-in'], 'tones' => ['organizer' => 'info', 'staff' => 'neutral']]),
                        ],
                        $team,
                        [
                            'title' => 'Equipe',
                            'empty' => 'Sem contas no painel.',
                            'actions' => [Ui::action('resend-verification', 'Reenviar confirmação de e-mail', [
                                'when' => 'unverified',
                                'confirm' => 'Enviamos para o e-mail desta conta um novo link para confirmar o endereço.',
                                'submit' => 'Reenviar',
                            ]), Ui::action('password-link', 'Enviar link de senha', [
                                'confirm' => 'Enviamos para o e-mail desta conta um link para criar uma nova senha. A senha atual continua valendo até ser trocada.',
                                'submit' => 'Enviar',
                            ])],
                        ],
                    )],
                ),
                Ui::columns(
                    [Ui::table(
                        [
                            Ui::column('title', 'Evento', 'link'),
                            Ui::column('status', 'Status', 'badge', ['labels' => Concerns::EVENT_STATUS_LABELS, 'tones' => Concerns::EVENT_STATUS_TONES]),
                            Ui::column('created', 'Criado', 'date'),
                        ],
                        $events,
                        ['title' => 'Eventos recentes', 'empty' => 'Nenhum evento ainda.'],
                    )],
                    [Ui::table(
                        [
                            Ui::column('when', 'Quando', 'datetime'),
                            Ui::column('admin', 'Quem'),
                            Ui::column('action', 'Ação'),
                        ],
                        $logs,
                        ['title' => 'Registro', 'empty' => 'Nenhuma ação do superadmin.'],
                    )],
                ),
            ],
        ];
    }

    public function handle(Request $request, string $action, ?string $record, array $values): array
    {
        $admin = OrganizationAdmin::currentAdmin();

        if ($action === 'create') {
            $org = OrganizationAdmin::create($values, $admin);

            return Ui::result("{$org->name} criada. Enviamos para {$org->contact_email} o link para criar a senha.");
        }

        if ($action === 'resend-verification') {
            $user = PanelUser::query()->find((int) $record) ?? throw new NotFoundHttpException;
            OrganizationAdmin::resendVerification($user, $admin);

            return Ui::result("Confirmação enviada para {$user->email}.");
        }

        if ($action === 'password-link') {
            // Vem da tabela "Equipe" do detalhe: o registro é a conta do painel.
            $user = PanelUser::query()->find((int) $record) ?? throw new NotFoundHttpException;
            OrganizationAdmin::sendPasswordLink($user, $admin);

            return Ui::result("Link enviado para {$user->email}.");
        }

        $org = Organization::query()->find((int) $record) ?? throw new NotFoundHttpException;

        return match ($action) {
            'suspend' => tap(Ui::result("Vendas de {$org->name} suspensas."), fn () => OrganizationAdmin::suspend($org, $values, $admin)),
            'reactivate' => tap(Ui::result("{$org->name} voltou a vender."), fn () => OrganizationAdmin::reactivate($org, $admin)),
            'owner' => tap(Ui::result('Responsável atualizado.'), fn () => OrganizationAdmin::updateOwner($org, $values, $admin)),
            'use-asaas' => tap(Ui::result("{$org->name} passou a vender pelo Asaas."), fn () => OrganizationAdmin::useAsaas($org, $admin)),
            'fees' => tap(Ui::result("Taxas de {$org->name} atualizadas."), fn () => OrganizationAdmin::setFees($org, $values, $admin)),
            'impersonate' => $this->impersonate($org),
            default => throw new NotFoundHttpException,
        };
    }

    public function actionAbility(string $action): string
    {
        // Entrar como organizador age em nome de outra pessoa e trocar o provedor
        // muda para onde vai o dinheiro das vendas: só admin.
        return in_array($action, ['impersonate', 'use-asaas'], true) ? 'admin' : 'editor';
    }

    /** @return array<string, mixed> */
    private function impersonate(Organization $org): array
    {
        $admin = OrganizationAdmin::currentAdmin() ?? throw ValidationException::withMessages(['organization' => 'Sessão expirada.']);
        OrganizationAdmin::impersonate($org, $admin);

        return Ui::result(redirect: route('painel'));
    }

    /**
     * Só no detalhe: os campos vêm preenchidos com as taxas atuais, porque
     * campo vazio volta para a taxa padrão.
     *
     * @return array<string, mixed>
     */
    private function feesAction(Organization $org): array
    {
        $help = 'Em branco usa a taxa padrão da plataforma (%s%%).';

        return Ui::action('fees', 'Alterar taxas', [
            'variant' => 'secondary',
            'fields' => [
                Ui::field('fee_percent', 'Taxa de ingressos (%)', 'number', [
                    'value' => $org->service_fee_percent, 'min' => 0, 'max' => 30, 'step' => '0.1',
                    'help' => sprintf($help, (float) config('kena.service_fee_percent', 6)),
                ]),
                Ui::field('photo_fee_percent', 'Taxa de fotos (%)', 'number', [
                    'value' => $org->photo_fee_percent, 'min' => 0, 'max' => 30, 'step' => '0.1',
                    'help' => sprintf($help, (float) config('kena.photo_fee_percent', 6)),
                ]),
            ],
            'submit' => 'Salvar taxas',
        ]);
    }

    /**
     * Só no detalhe: campos já preenchidos com os dados atuais do responsável.
     *
     * @return array<string, mixed>
     */
    private function ownerAction(PanelUser $owner): array
    {
        return Ui::action('owner', 'Editar responsável', [
            'variant' => 'secondary',
            'confirm' => 'Se o e-mail mudar, a conta precisa confirmá-lo de novo: o link vai para o novo endereço.',
            'fields' => [
                Ui::field('name', 'Nome', 'text', ['value' => $owner->name, 'required' => true]),
                Ui::field('email', 'E-mail', 'email', ['value' => $owner->email, 'required' => true]),
            ],
            'submit' => 'Salvar',
        ]);
    }

    /**
     * Só no detalhe e só quando a subconta do Asaas foi aprovada (campo `canUseAsaas`).
     *
     * @return array<string, mixed>
     */
    private function asaasAction(): array
    {
        return Ui::action('use-asaas', 'Vender pelo Asaas', [
            'variant' => 'primary',
            'when' => 'canUseAsaas',
            'confirm' => 'As próximas vendas desta organização (Pix e cartão) passam a cair na subconta do Asaas, com a taxa da Kena por split. Pagamentos que já existem continuam no provedor em que foram feitos. A troca fica no registro.',
            'submit' => 'Trocar para o Asaas',
        ]);
    }

    /** @return array<string, mixed> */
    private function createAction(): array
    {
        return Ui::action('create', 'Nova organização', [
            'confirm' => 'O organizador recebe por e-mail um link para criar a senha (vale 7 dias).',
            'submit' => 'Criar e enviar convite',
            'fields' => [
                Ui::field('organization_name', 'Nome da organização', 'text', ['required' => true]),
                Ui::field('name', 'Nome do organizador', 'text', ['required' => true]),
                Ui::field('email', 'E-mail do organizador', 'email', ['required' => true]),
            ],
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function rowActions(): array
    {
        return [
            Ui::action('impersonate', 'Entrar como organizador', [
                'when' => 'hasOwner',
                'confirm' => 'Você vai abrir o painel desta organização como o organizador dela. A entrada e a saída ficam no registro.',
                'submit' => 'Entrar',
            ]),
            Ui::action('suspend', 'Suspender vendas', [
                'variant' => 'danger',
                'when' => 'active',
                'confirm' => 'As vendas param na hora. O organizador recebe um e-mail e continua entrando no painel para ver pedidos e estornar.',
                'fields' => [Ui::field('reason', 'Motivo', 'textarea', ['required' => true, 'help' => 'Vai no e-mail para o organizador.'])],
                'submit' => 'Suspender',
            ]),
            Ui::action('reactivate', 'Reativar vendas', [
                'variant' => 'primary',
                'unless' => 'active',
                'confirm' => 'A organização volta a vender e o organizador recebe um e-mail.',
                'submit' => 'Reativar',
            ]),
        ];
    }

    /** @return array<string, mixed> */
    private static function statusBadge(): array
    {
        return [
            'labels' => [Organization::STATUS_ACTIVE => 'Ativa', Organization::STATUS_SUSPENDED => 'Suspensa'],
            'tones' => [Organization::STATUS_ACTIVE => 'good', Organization::STATUS_SUSPENDED => 'bad'],
        ];
    }
}
