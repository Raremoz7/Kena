<?php

namespace App\Services\Photos\Faces;

use App\Models\Photo;
use App\Models\PhotoFace;
use App\Models\PhotoGallery;
use App\Models\PhotoPerson;
use App\Services\Photos\PhotoImporter;
use App\Services\Photos\PhotoOriginalStore;
use App\Services\Photos\PhotoRenditions;
use App\Services\Photos\XmpReader;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Dá nome a um grupo de rostos desconhecidos: cria a pessoa (ou usa a que já
 * tem esse nome), marca as fotos do grupo nela e guarda a assinatura média
 * como referência, para o próximo reconhecimento achar a mesma pessoa.
 */
final class FaceGroupNamer
{
    public function __construct(
        private readonly PhotoOriginalStore $originals,
        private readonly XmpReader $xmp,
        private readonly PhotoRenditions $renditions,
    ) {}

    /** @return Collection<int, PhotoFace> rostos do grupo ainda sem decisão */
    public static function faces(PhotoGallery $gallery, int $cluster): Collection
    {
        return PhotoFace::whereIn('photo_id', $gallery->photos()->select('id'))
            ->where('cluster', $cluster)
            ->whereNull('status')
            ->get();
    }

    /**
     * @param  Collection<int, PhotoFace>  $faces
     * @return array{person: PhotoPerson, photos: int}
     */
    public function name(PhotoGallery $gallery, Collection $faces, string $name): array
    {
        $name = trim($name);
        $person = $gallery->people()->whereRaw('lower(name) = ?', [mb_strtolower($name)])->first();
        $isNew = $person === null;

        // Um rosto por foto: o maior.
        $byPhoto = $faces->sortByDesc(fn (PhotoFace $f): float => (float) $f->box[2])->unique('photo_id')->values();

        $person = DB::transaction(function () use ($gallery, $person, $name, $faces, $byPhoto): PhotoPerson {
            $person ??= $gallery->people()->create(['name' => $name]);

            if (blank($person->reference_embedding)) {
                $person->update(['reference_embedding' => FaceClusterer::center($faces)]);
            }

            $person->photos()->syncWithoutDetaching($byPhoto->mapWithKeys(fn (PhotoFace $f): array => [$f->photo_id => [
                'region' => json_encode([
                    'x' => $f->box[0] + $f->box[2] / 2, 'y' => $f->box[1] + $f->box[3] / 2,
                    'w' => $f->box[2], 'h' => $f->box[3],
                ]),
                'source' => 'manual',
                'score' => null,
            ]])->all());

            PhotoFace::whereIn('id', $byPhoto->pluck('id'))->update([
                'photo_person_id' => $person->id, 'status' => PhotoFace::CONFIRMED, 'cluster' => null,
            ]);
            // Outro rosto parecido na mesma foto não é ela: sai do grupo.
            PhotoFace::whereIn('id', $faces->pluck('id')->diff($byPhoto->pluck('id')))->update([
                'status' => PhotoFace::IGNORED, 'cluster' => null,
            ]);

            return $person;
        });

        if ($isNew || blank($person->face_path)) {
            $best = $byPhoto->first();
            if ($best !== null) {
                $this->saveFace($person, $best);
            }
        }

        return ['person' => $person, 'photos' => $byPhoto->count()];
    }

    /** O rosto do grupo vira a foto da pessoa no painel. Do original; sem ele, da prévia. */
    private function saveFace(PhotoPerson $person, PhotoFace $face): void
    {
        $photo = Photo::find($face->photo_id);
        if ($photo === null) {
            return;
        }

        $image = false;
        $original = null;
        try {
            $original = $this->originals->open($photo);
            if ($original !== null) {
                $image = @imagecreatefromjpeg($original->path);
                if ($image !== false) {
                    $image = PhotoImporter::orient($image, $this->xmp->read($original->path)->orientation);
                }
            }
        } catch (Throwable) {
            $image = false;
        } finally {
            $original?->release();
        }

        if ($image === false) {
            $bytes = Storage::disk(config('kena.photos.disk'))->get($photo->preview_path);
            $image = is_string($bytes) ? @imagecreatefromstring($bytes) : false;
        }
        if ($image === false) {
            return;
        }

        try {
            $detected = new DetectedFace([(float) $face->box[0], (float) $face->box[1], (float) $face->box[2], (float) $face->box[3]], 0, '');
            $path = $this->renditions->face(
                $image,
                $detected->region(),
                sprintf('fotos/%d/rostos/%d.webp', $person->photo_gallery_id, $person->id),
            )['path'];
            $person->update(['face_path' => $path]);
        } finally {
            imagedestroy($image);
        }
    }
}
