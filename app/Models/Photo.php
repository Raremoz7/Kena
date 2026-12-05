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
     * Ambiente da foto, deduzido do nome da pasta/turma (photo_groups.name), pois
     * não há coluna própria: 0 Ensaio (estúdio), 1 Apresentação (palco e turmas),
     * 2 Bastidor, 3 sem ambiente (sem pasta).
     */
    public const ENV_STUDIO = 0;

    public const ENV_STAGE = 1;

    public const ENV_BACKSTAGE = 2;

    public const ENV_NONE = 3;

    /**
     * Ordena por ambiente (Ensaio, Apresentação, Bastidor, sem ambiente) e, dentro
     * de cada um, pela posição de importação. Feito em SQL para valer com paginação.
     *
     * @param  Builder<Photo>  $query
     */
    public function scopeOrderedByEnvironment(Builder $query): void
    {
        $name = 'lower(g.name)';
        $rank = '(select case'
            ." when {$name} like '%ensaio%' or {$name} like '%est_dio%' or {$name} like '%estudio%' then ".self::ENV_STUDIO
            ." when {$name} like '%bastidor%' or {$name} like '%backstage%' or {$name} like '%camarim%' then ".self::ENV_BACKSTAGE
            .' else '.self::ENV_STAGE.' end from photo_groups g where g.id = photos.photo_group_id)';

        $query->reorder()
            ->orderByRaw("coalesce({$rank}, ".self::ENV_NONE.')')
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
