<?php

namespace App\Models;

use App\Models\Concerns\ScopedThroughParent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Pessoa marcada nas fotos (nome dado ao rosto na edição).
 *
 * @property int $id
 * @property int $photo_gallery_id
 * @property string $name
 * @property string|null $face_path
 * @property string|null $reference_embedding
 * @property string|null $reference_ref
 */
class PhotoPerson extends Model
{
    use ScopedThroughParent;

    protected $table = 'photo_people';

    protected $guarded = [];

    /** @return BelongsToMany<Photo, $this> */
    public function photos(): BelongsToMany
    {
        return $this->belongsToMany(Photo::class, 'photo_person')->withPivot(['region', 'source', 'score']);
    }

    public function organizationParent(): string
    {
        return 'gallery';
    }

    /** @return BelongsTo<PhotoGallery, $this> */
    public function gallery(): BelongsTo
    {
        return $this->belongsTo(PhotoGallery::class, 'photo_gallery_id');
    }
}
