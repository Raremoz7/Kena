<?php

namespace App\Models;

use App\Models\Concerns\ScopedThroughParent;
use App\Services\Photos\PhotoRenditions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $event_id
 * @property string $status
 * @property bool $hide_untagged
 * @property string|null $description
 * @property string|null $copyright_holder
 * @property string $access_code
 * @property array<int, array{min_qty: int, unit_price_cents: int}> $price_tiers
 * @property Carbon|null $published_at
 * @property array<string, mixed>|null $import_report
 * @property Carbon|null $import_finished_at
 * @property Carbon|null $buyers_notified_at
 * @property string|null $drive_folder
 * @property list<string>|null $drive_folders
 * @property string|null $faces_folder
 * @property string|null $faces_status
 * @property array<string, mixed>|null $faces_report
 * @property Carbon|null $faces_finished_at
 * @property-read Event $event
 */
class PhotoGallery extends Model
{
    use ScopedThroughParent;

    protected $guarded = [];

    /** Palavras do ballet: fáceis de ditar e de ler em voz alta. */
    private const CODE_WORDS = [
        'NOZES', 'TUTU', 'PALCO', 'BALLET', 'CORTINA', 'SAPATILHA', 'ESTRELA', 'PIRUETA',
        'ARABESCO', 'PLIE', 'BAILARINA', 'CISNE', 'FLOCO', 'LAREIRA', 'PRESENTE', 'ENSAIO',
    ];

    protected static function booted(): void
    {
        static::creating(function (PhotoGallery $gallery): void {
            $gallery->access_code ??= self::newAccessCode();
        });
    }

    /**
     * Código único no formato PALAVRA-123456. Seis dígitos, sorteados com
     * random_int (gerador seguro): junto com a trava por galeria no
     * controller, chutar o código deixa de ser viável.
     */
    public static function newAccessCode(): string
    {
        do {
            $code = self::CODE_WORDS[random_int(0, count(self::CODE_WORDS) - 1)].'-'.random_int(100000, 999999);
        } while (self::where('access_code', $code)->exists());

        return $code;
    }

    /** Ignora caixa, espaço e hífen: "nozes 482193" vale como NOZES-482193. */
    public static function normalizeCode(string $code): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
    }

    public function acceptsCode(string $code): bool
    {
        $given = self::normalizeCode($code);

        return $given !== '' && hash_equals(self::normalizeCode($this->access_code), $given);
    }

    /** @return BelongsToMany<User, $this> */
    public function unlockedBy(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'photo_gallery_user')->withPivot('created_at');
    }

    /**
     * Pastas do Drive com as fotos, na ordem em que foram cadastradas.
     *
     * @return list<string>
     */
    public function driveFolders(): array
    {
        $folders = array_values(array_filter((array) ($this->drive_folders ?? []), 'is_string'));

        if ($folders === [] && filled($this->drive_folder)) {
            return [(string) $this->drive_folder];
        }

        return $folders;
    }

    protected function casts(): array
    {
        return [
            'price_tiers' => 'array',
            'hide_untagged' => 'boolean',
            'published_at' => 'datetime',
            'import_report' => 'array',
            'import_finished_at' => 'datetime',
            'buyers_notified_at' => 'datetime',
            'drive_folders' => 'array',
            'faces_report' => 'array',
            'faces_finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return HasMany<Photo, $this> */
    public function photos(): HasMany
    {
        return $this->hasMany(Photo::class)->orderBy('position');
    }

    /**
     * Fotos à venda na galeria pública. Ficam de fora as que a equipe ocultou uma a uma
     * e, com "Outras fotos" ocultas, as sem criança marcada (pessoa escondida do filtro não conta).
     *
     * @return HasMany<Photo, $this>
     */
    public function photosForSale(): HasMany
    {
        $query = $this->photos()->orderedByEnvironment()->where('hidden', false);
        if ($this->hide_untagged) {
            $query->whereHas('people', fn ($p) => $p->where('hidden', false));
        }

        return $query;
    }

    /** @return HasMany<PhotoGroup, $this> */
    public function groups(): HasMany
    {
        return $this->hasMany(PhotoGroup::class)->orderBy('position');
    }

    /** @return HasMany<PhotoPerson, $this> */
    public function people(): HasMany
    {
        return $this->hasMany(PhotoPerson::class)->orderBy('name');
    }

    /** Titular do direito autoral das prévias: o nome da galeria ou o padrão do config. */
    public function copyrightHolder(): string
    {
        $holder = trim((string) $this->copyright_holder);

        return $holder !== '' ? $holder : PhotoRenditions::defaultHolder();
    }

    /**
     * Faixas em ordem crescente de quantidade.
     *
     * @return array<int, array{min_qty: int, unit_price_cents: int}>
     */
    public function sortedTiers(): array
    {
        $tiers = $this->price_tiers;
        usort($tiers, fn ($a, $b) => $a['min_qty'] <=> $b['min_qty']);

        return $tiers;
    }

    public function organizationParent(): string
    {
        return 'event';
    }
}
