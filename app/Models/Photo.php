<?php

namespace App\Models;

use App\Models\Concerns\ScopedThroughParent;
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

    protected function casts(): array
    {
        return ['faces_scanned_at' => 'datetime', 'hidden' => 'boolean'];
    }

    public function organizationParent(): string
    {
        return 'gallery';
    }
}
