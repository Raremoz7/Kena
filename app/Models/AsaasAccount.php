<?php

namespace App\Models;

use App\Models\Concerns\BelongsToOrganization;
use App\Support\CurrentOrganization;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Subconta do Asaas do organizador. apiKey e webhook_token ficam encriptados em
 * repouso (APP_KEY) e nunca são enviados ao frontend.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $asaas_account_id
 * @property string $wallet_id
 * @property string $api_key
 * @property string $webhook_token
 * @property string $environment
 * @property string $cpf_cnpj
 * @property string $status
 * @property array<string, string>|null $status_detail
 * @property string|null $checkout_branding_status
 * @property Carbon|null $status_checked_at
 * @property Carbon|null $disconnected_at
 */
class AsaasAccount extends Model
{
    use BelongsToOrganization;

    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_REJECTED = 'rejected';

    protected $guarded = [];

    protected $hidden = ['api_key', 'webhook_token'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'webhook_token' => 'encrypted',
            'status_detail' => 'array',
            'status_checked_at' => 'datetime',
            'disconnected_at' => 'datetime',
        ];
    }

    /** Subconta ativa da organização (a mais recente que não foi desligada). */
    public static function forOrganization(?int $organizationId = null): ?self
    {
        $id = $organizationId ?? CurrentOrganization::id();

        return static::withoutGlobalScopes()
            ->when($id !== null, fn (Builder $q) => $q->where('organization_id', $id))
            ->whereNull('disconnected_at')
            ->where('environment', config('kena.asaas.environment'))
            ->latest('id')
            ->first();
    }

    /** O Asaas liberou a subconta para receber (cadastro aprovado). */
    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE && $this->disconnected_at === null;
    }
}
