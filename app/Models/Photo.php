<?php

namespace App\Models;

use App\Models\Concerns\ScopedThroughParent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $photo_gallery_id
 * @property int|null $photo_group_id
 * @property string $filename
 * @property bool $hidden
 * @property string|null $original_ref
 * @property string $preview_path
 * @property string $thumb_path
 * @property int $width
 * @property int $height
 * @property Carbon|null $faces_scanned_at
 */
class Photo extends Model
{
    use ScopedThroughParent;

    protected $guarded = [];

    /** @return BelongsTo<PhotoGallery, $this> */
    public function gallery(): BelongsTo
    {
        return $this->belongsTo(PhotoGallery::class, 'photo_gallery_id');
    }

    /** @return BelongsTo<PhotoGroup, $this> */
    public function group(): BelongsTo
    {
        return $this->belongsTo(PhotoGroup::class, 'photo_group_id');
    }

    /** @return BelongsToMany<PhotoPerson, $this> */
    public function people(): BelongsToMany
    {
        return $this->belongsToMany(PhotoPerson::class, 'photo_person')->withPivot(['region', 'source', 'score']);
    }

    /** @return HasMany<PhotoFace, $this> */
    public function faces(): HasMany
    {
        return $this->hasMany(PhotoFace::class);
    }

    /**
     * Ambiente da foto: 0 Apresentação (palco), 1 Bastidor, 2 Ensaio (estúdio). Ordem de exibição.
     * Não há coluna própria: vem do nome da pasta/turma (photo_groups.name) ou,
     * quando a importação não tem pastas, do nome do arquivo. Sem pista, é palco.
     */
    public const ENV_STAGE = 0;

    public const ENV_BACKSTAGE = 1;

    public const ENV_STUDIO = 2;

    private const ENV_KEYWORDS = [
        self::ENV_STUDIO => ['studio', 'est_dio', 'ensaio'],
        self::ENV_BACKSTAGE => ['bastidor', 'backstage', 'camarim'],
    ];

    /**
     * Ordena por ambiente (Apresentação, Bastidor, Ensaio) e, dentro de cada um,
     * pela posição de importação. Feito em SQL para valer com paginação.
     *
     * @param  Builder<Photo>  $query
     */
    public function scopeOrderedByEnvironment(Builder $query): void
    {
        $group = "lower(coalesce((select g.name from photo_groups g where g.id = photos.photo_group_id), ''))";
        $file = 'lower(photos.filename)';
        $case = 'case';
        foreach (self::ENV_KEYWORDS as $env => $words) {
            $likes = [];
            foreach ($words as $w) {
                $likes[] = "{$group} like '%{$w}%' or {$file} like '%{$w}%'";
            }
            $case .= ' when '.implode(' or ', $likes).' then '.$env;
        }
        $case .= ' else '.self::ENV_STAGE.' end';

        $query->reorder()
            ->orderByRaw($case)
            ->orderBy('photos.position')
            ->orderBy('photos.id');
    }

    protected function casts(): array
    {
        return ['faces_scanned_at' => 'datetime', 'hidden' => 'boolean'];
    }

    public function organizationParent(): string
    {
        return 'gallery';
    }
}
