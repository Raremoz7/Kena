<?php

namespace App\Models;

use App\Models\Concerns\ScopedThroughParent;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Rosto achado numa foto pelo reconhecimento facial. A assinatura
 * (embedding) é comparada com a referência de cada criança.
 *
 * @property int $id
 * @property int $photo_id
 * @property array{0: float, 1: float, 2: float, 3: float} $box
 * @property string $embedding
 * @property float $det_score
 * @property int|null $photo_person_id
 * @property float|null $score
 * @property string|null $status
 */
class PhotoFace extends Model
{
    use ScopedThroughParent;

    public const AUTO = 'auto';

    public const SUGGESTED = 'suggested';

    public const REJECTED = 'rejected';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['box' => 'array', 'det_score' => 'float', 'score' => 'float'];
    }

    /** @return BelongsTo<Photo, $this> */
    public function photo(): BelongsTo
    {
        return $this->belongsTo(Photo::class);
    }

    /** @return BelongsTo<PhotoPerson, $this> */
    public function person(): BelongsTo
    {
        return $this->belongsTo(PhotoPerson::class, 'photo_person_id');
    }

    public function organizationParent(): string
    {
        return 'photo';
    }
}
