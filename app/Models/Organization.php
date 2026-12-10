<?php

namespace App\Models;

use App\Services\Payments\MercadoPagoOAuth;
use App\Support\MercadoPagoSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Organizador de eventos (tenant). Eventos, locais, cupons, pedidos, equipe e
 * conta do Mercado Pago pertencem a uma organização.
 *
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property string|null $document
 * @property string|null $contact_email
 * @property string $payment_provider
 * @property string $status
 * @property Carbon|null $suspended_at
 * @property string|null $suspended_reason
 * @property string|null $service_fee_percent
 * @property string|null $photo_fee_percent
 * @property string|null $statement_descriptor
 * @property int|null $pix_expiration_minutes
 * @property Carbon|null $terms_accepted_at
 */
class Organization extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_SUSPENDED = 'suspended';

    /** Provedores de pagamento que uma organização pode usar. */
    public const PROVIDER_MERCADOPAGO = 'mercadopago';

    public const PROVIDER_ASAAS = 'asaas';

    /** Organização criada pela migração com todos os dados de antes do multi-tenant. */
    public const DEFAULT_ID = 1;

    /** Nome provisório que a migração dá à organização de antes (trocar no perfil). */
    public const DEFAULT_NAME = 'Organização principal';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'suspended_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'pix_expiration_minutes' => 'integer',
        ];
    }

    public function isSuspended(): bool
    {
        return $this->status === self::STATUS_SUSPENDED;
    }

    /** Taxa de serviço desta organização (exceção negociada) ou a padrão da plataforma. */
    public function serviceFeePercent(): float
    {
        return $this->service_fee_percent !== null
            ? (float) $this->service_fee_percent
            : (float) config('kena.service_fee_percent', 6);
    }

    /**
     * Pode vender: não suspensa e, com o OAuth ligado, com conta do Mercado
     * Pago conectada (a venda cai direto na conta dela). A principal também
     * vende pela credencial do servidor (sempre com o OAuth desligado e, com
     * ele ligado, enquanto não conectar conta própria).
     */
    public function canSell(): bool
    {
        if ($this->isSuspended()) {
            return false;
        }

        // Organização no Asaas: só vende com a subconta aprovada (a venda cai nela).
        if ($this->payment_provider === self::PROVIDER_ASAAS) {
            return (bool) config('kena.asaas.enabled', false)
                && AsaasAccount::forOrganization($this->id)?->isActive() === true;
        }

        if (MercadoPagoSettings::usesLegacyCredentials($this->id)) {
            return true;
        }
        if (! MercadoPagoOAuth::enabled()) {
            return false;
        }
        $account = MercadoPagoAccount::forOrganization($this->id);

        return $account !== null && $account->isUsable();
    }

    /**
     * Organizações que aparecem e vendem no site: ativas e, com OAuth, com
     * conta do Mercado Pago conectada (mesma regra de canSell()).
     *
     * @param  Builder<self>  $query
     */
    public function scopeSelling(Builder $query): void
    {
        $query->where('status', self::STATUS_ACTIVE);

        $asaasOn = (bool) config('kena.asaas.enabled', false);

        if (! MercadoPagoOAuth::enabled()) {
            $query->where(function (Builder $q) use ($asaasOn): void {
                $q->whereKey(self::DEFAULT_ID);
                if ($asaasOn) {
                    $q->orWhere(function (Builder $a): void {
                        self::applyAsaasReady($a);
                    });
                }
            });

            return;
        }

        $connected = fn ($q) => $q->selectRaw('1')
            ->from('mercadopago_accounts')
            ->whereColumn('mercadopago_accounts.organization_id', 'organizations.id')
            ->whereNull('mercadopago_accounts.disconnected_at');
        $legacy = filled(MercadoPagoSettings::legacyAccessToken());

        $query->where(function (Builder $q) use ($connected, $legacy, $asaasOn): void {
            $q->whereExists(fn ($e) => $connected($e)
                // Vencida e sem renovação não recebe: sai da vitrine.
                ->where(fn ($u) => $u->whereNull('mercadopago_accounts.refresh_failed_at')
                    ->orWhereNull('mercadopago_accounts.expires_at')
                    ->orWhere('mercadopago_accounts.expires_at', '>', now())));

            if ($asaasOn) {
                $q->orWhere(function (Builder $a): void {
                    self::applyAsaasReady($a);
                });
            }

            // A principal sem conta conectada vende pela credencial do servidor.
            if ($legacy) {
                $q->orWhere(fn ($p) => $p->whereKey(self::DEFAULT_ID)->whereNotExists($connected));
            }
        });
    }

    /**
     * Organização no Asaas com a subconta aprovada (mesma regra de canSell()).
     *
     * @param  Builder<self>  $query
     */
    private static function applyAsaasReady(Builder $query): void
    {
        $query->where('payment_provider', self::PROVIDER_ASAAS)
            ->whereExists(fn ($e) => $e->selectRaw('1')
                ->from('asaas_accounts')
                ->whereColumn('asaas_accounts.organization_id', 'organizations.id')
                ->whereNull('asaas_accounts.disconnected_at')
                ->where('asaas_accounts.environment', config('kena.asaas.environment'))
                ->where('asaas_accounts.status', AsaasAccount::STATUS_ACTIVE));
    }

    /** Taxa das fotos desta organização (separada da do ingresso) ou a padrão. */
    public function photoFeePercent(): float
    {
        return $this->photo_fee_percent !== null
            ? (float) $this->photo_fee_percent
            : (float) config('kena.photo_fee_percent', 6);
    }

    /** @return HasMany<Event, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    /** @return HasMany<PanelUser, $this> */
    public function panelUsers(): HasMany
    {
        return $this->hasMany(PanelUser::class);
    }

    public static function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'organizador';
        $slug = $base;
        $i = 2;
        while (static::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }
}
