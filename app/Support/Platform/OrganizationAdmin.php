<?php

namespace App\Support\Platform;

use App\Http\Controllers\Painel\OrganizerSignupController;
use App\Http\Controllers\SuperAdmin\ImpersonationController;
use App\Mail\OrganizationStatusMail;
use App\Mail\PanelPasswordResetMail;
use App\Models\AsaasAccount;
use App\Models\Organization;
use App\Models\PanelUser;
use App\Models\PlatformAdmin;
use App\Models\PlatformAuditLog;
use App\Services\Payments\AsaasSubaccountService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Ações do superadmin sobre as organizações (usadas pelas páginas do Alkio).
 * Suspender fecha as vendas na hora, mas mantém o painel do organizador (ele
 * ainda precisa ver pedidos e estornar). Tudo fica no registro da plataforma.
 */
class OrganizationAdmin
{
    /**
     * Cria a organização com o primeiro organizador, que recebe por e-mail o
     * link para criar a própria senha (ninguém conhece a senha dele).
     *
     * @param  array<string, mixed>  $values
     */
    public static function create(array $values, ?PlatformAdmin $admin): Organization
    {
        $data = Validator::make($values, [
            'organization_name' => ['required', 'string', 'max:120'],
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique('panel_users', 'email')],
        ], ['email.unique' => 'Este e-mail já tem conta no painel.'], [
            'organization_name' => 'nome da organização',
            'name' => 'nome do organizador',
            'email' => 'e-mail',
        ])->validate();

        $email = mb_strtolower(trim((string) $data['email']));

        /** @var PanelUser|null $owner */
        $owner = null;
        $organization = DB::transaction(function () use ($data, $email, &$owner): Organization {
            $organization = Organization::create([
                'name' => $data['organization_name'],
                'slug' => Organization::uniqueSlug((string) $data['organization_name']),
                'contact_email' => $email,
            ]);
            $owner = PanelUser::create([
                'organization_id' => $organization->id,
                'name' => $data['name'],
                'email' => $email,
                'password' => Str::random(40),
                'role' => PanelUser::ROLE_ORGANIZER,
                'email_verified_at' => now(),
            ]);

            return $organization;
        });

        /** @var PanelUser $owner */
        self::sendInvite($owner, $organization);
        PlatformAuditLog::record($admin, 'organization.create', $organization->id, ['email' => $email]);

        return $organization;
    }

    /** @param  array<string, mixed>  $values */
    public static function suspend(Organization $organization, array $values, ?PlatformAdmin $admin): void
    {
        $data = Validator::make($values, ['reason' => ['required', 'string', 'max:255']], [], ['reason' => 'motivo'])->validate();

        $organization->update([
            'status' => Organization::STATUS_SUSPENDED,
            'suspended_at' => now(),
            'suspended_reason' => $data['reason'],
        ]);
        PlatformAuditLog::record($admin, 'organization.suspend', $organization->id, ['reason' => $data['reason']]);
        self::notifyOrganizers($organization, new OrganizationStatusMail($organization->name, true, (string) $data['reason']));
    }

    public static function reactivate(Organization $organization, ?PlatformAdmin $admin): void
    {
        $organization->update(['status' => Organization::STATUS_ACTIVE, 'suspended_at' => null, 'suspended_reason' => null]);
        PlatformAuditLog::record($admin, 'organization.reactivate', $organization->id);
        self::notifyOrganizers($organization, new OrganizationStatusMail($organization->name, false));
    }

    /**
     * Taxas negociadas: ingresso e fotos são independentes. Campo presente e
     * vazio volta para a taxa padrão da plataforma; campo ausente não muda.
     *
     * @param  array<string, mixed>  $values
     */
    public static function setFees(Organization $organization, array $values, ?PlatformAdmin $admin): void
    {
        $data = Validator::make($values, [
            'fee_percent' => ['nullable', 'numeric', 'min:0', 'max:30'],
            'photo_fee_percent' => ['nullable', 'numeric', 'min:0', 'max:30'],
        ], [], ['fee_percent' => 'taxa de ingressos', 'photo_fee_percent' => 'taxa de fotos'])->validate();

        $changes = [];
        if (array_key_exists('fee_percent', $values)) {
            $changes['service_fee_percent'] = filled($data['fee_percent'] ?? null) ? $data['fee_percent'] : null;
        }
        if (array_key_exists('photo_fee_percent', $values)) {
            $changes['photo_fee_percent'] = filled($data['photo_fee_percent'] ?? null) ? $data['photo_fee_percent'] : null;
        }
        if ($changes === []) {
            return;
        }
        $organization->update($changes);
        PlatformAuditLog::record($admin, 'organization.fee', $organization->id, $changes);
    }

    /**
     * Pode trocar para o Asaas: integração ligada, não é a organização principal
     * (segue no Mercado Pago), ainda não está no Asaas e a subconta foi aprovada.
     */
    public static function canUseAsaas(Organization $organization): bool
    {
        return AsaasSubaccountService::enabled()
            && $organization->id !== Organization::DEFAULT_ID
            && $organization->payment_provider !== Organization::PROVIDER_ASAAS
            && AsaasAccount::forOrganization($organization->id)?->isActive() === true;
    }

    /**
     * Passa as vendas NOVAS da organização para o Asaas. Pagamentos que já existem
     * continuam no provedor em que foram criados (estorno, consulta, webhook).
     */
    public static function useAsaas(Organization $organization, ?PlatformAdmin $admin): void
    {
        if ($organization->id === Organization::DEFAULT_ID) {
            throw ValidationException::withMessages(['organization' => 'A organização principal segue no Mercado Pago.']);
        }
        if (! AsaasSubaccountService::enabled()) {
            throw ValidationException::withMessages(['organization' => 'A integração com o Asaas está desligada.']);
        }
        if ($organization->payment_provider === Organization::PROVIDER_ASAAS) {
            throw ValidationException::withMessages(['organization' => "{$organization->name} já vende pelo Asaas."]);
        }
        if (AsaasAccount::forOrganization($organization->id)?->isActive() !== true) {
            throw ValidationException::withMessages(['organization' => "A conta do Asaas de {$organization->name} ainda não foi aprovada."]);
        }

        $previous = $organization->payment_provider;
        $organization->update(['payment_provider' => Organization::PROVIDER_ASAAS]);
        PlatformAuditLog::record($admin, 'organization.payment_provider', $organization->id, ['from' => $previous, 'to' => Organization::PROVIDER_ASAAS]);
    }

    /**
     * "Entrar como": abre o painel da organização como o primeiro organizador.
     * Fica um aviso fixo no painel e entrada/saída ficam no registro.
     */
    public static function impersonate(Organization $organization, PlatformAdmin $admin): void
    {
        $owner = self::owner($organization);
        if ($owner === null) {
            throw ValidationException::withMessages(['organization' => "{$organization->name} não tem organizador para entrar."]);
        }

        Auth::guard('painel')->login($owner);
        session()->put(ImpersonationController::SESSION_KEY, [
            'admin_id' => $admin->id,
            'admin_name' => $admin->name,
            'organization_id' => $organization->id,
            'organization_name' => $organization->name,
        ]);
        PlatformAuditLog::record($admin, 'impersonate.start', $organization->id, ['panel_user_id' => $owner->id]);
    }

    /** Manda para o organizador um link para criar uma nova senha. */
    public static function sendPasswordLink(PanelUser $user, ?PlatformAdmin $admin): void
    {
        Password::broker('panel_users')->sendResetLink(['email' => $user->email]);
        PlatformAuditLog::record($admin, 'panel_user.password_link', $user->organization_id, ['panel_user_id' => $user->id]);
    }

    /** Reenvia o link de confirmação de e-mail de quem ainda não confirmou. */
    public static function resendVerification(PanelUser $user, ?PlatformAdmin $admin): void
    {
        if ($user->email_verified_at !== null) {
            throw ValidationException::withMessages(['email' => "{$user->email} já confirmou o e-mail."]);
        }

        OrganizerSignupController::sendVerification($user);
        PlatformAuditLog::record($admin, 'panel_user.verification', $user->organization_id, ['panel_user_id' => $user->id]);
    }

    /**
     * Corrige nome e e-mail do responsável. Se o e-mail muda, a conta volta a
     * ficar sem confirmação e o link vai para o novo endereço (evita digitar
     * um e-mail que ninguém lê). O contato da organização acompanha quando era
     * o e-mail antigo.
     *
     * @param  array<string, mixed>  $values
     */
    public static function updateOwner(Organization $organization, array $values, ?PlatformAdmin $admin): void
    {
        $owner = self::owner($organization)
            ?? throw ValidationException::withMessages(['organization' => "{$organization->name} não tem responsável."]);

        $data = Validator::make($values, [
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique('panel_users', 'email')->ignore($owner->id)],
        ], ['email.unique' => 'Este e-mail já tem conta no painel.'], ['name' => 'nome', 'email' => 'e-mail'])->validate();

        $email = mb_strtolower(trim((string) $data['email']));
        $oldEmail = $owner->email;
        $changed = $email !== mb_strtolower((string) $oldEmail);

        DB::transaction(function () use ($owner, $organization, $data, $email, $oldEmail, $changed): void {
            $owner->forceFill(['name' => $data['name'], 'email' => $email]);
            if ($changed) {
                $owner->email_verified_at = null;
            }
            $owner->save();

            if ($changed && mb_strtolower((string) $organization->contact_email) === mb_strtolower((string) $oldEmail)) {
                $organization->update(['contact_email' => $email]);
            }
        });

        if ($changed) {
            OrganizerSignupController::sendVerification($owner);
        }
        PlatformAuditLog::record($admin, 'panel_user.update', $organization->id, ['panel_user_id' => $owner->id, 'email' => $changed ? "{$oldEmail} -> {$email}" : null]);
    }

    /** Primeiro organizador da organização (quem o "entrar como" assume). */
    public static function owner(Organization $organization): ?PanelUser
    {
        return PanelUser::query()
            ->where('organization_id', $organization->id)
            ->where('role', PanelUser::ROLE_ORGANIZER)
            ->orderBy('id')
            ->first();
    }

    private static function sendInvite(PanelUser $owner, Organization $organization): void
    {
        // Convite: link para criar a senha, válido por 7 dias.
        $token = Password::broker('panel_invites')->createToken($owner);
        $url = route('painel.password.reset', ['token' => $token, 'email' => $owner->email, 'convite' => 1]);
        Mail::to($owner->email)->send(new PanelPasswordResetMail(
            (string) $owner->name, $url, (int) config('auth.passwords.panel_invites.expire', 10080), invite: true, organizationName: $organization->name,
        ));
    }

    /** Avisa os organizadores (não a equipe de check-in) da organização. */
    private static function notifyOrganizers(Organization $organization, OrganizationStatusMail $mail): void
    {
        $emails = PanelUser::query()
            ->where('organization_id', $organization->id)
            ->where('role', PanelUser::ROLE_ORGANIZER)
            ->pluck('email')
            ->all();

        if ($emails !== []) {
            Mail::to($emails)->queue($mail);
        }
    }

    public static function currentAdmin(): ?PlatformAdmin
    {
        $admin = Auth::guard('admin')->user();

        return $admin instanceof PlatformAdmin ? $admin : null;
    }
}
