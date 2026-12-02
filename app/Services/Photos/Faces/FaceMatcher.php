<?php

namespace App\Services\Photos\Faces;

use App\Models\PhotoFace;
use App\Models\PhotoGallery;
use App\Models\PhotoPerson;
use Illuminate\Support\Facades\DB;

/**
 * Compara cada rosto achado nas fotos com a referência de cada criança.
 *
 * - Semelhança alta e bem acima da 2ª candidata: marca sozinho (aparece no
 *   filtro dos pais, origem "auto").
 * - Semelhança média: vira sugestão, que a equipe confirma no painel.
 * - Rosto que a equipe tirou (rejected) não volta; marcação manual e do
 *   Lightroom nunca são mexidas.
 *
 * Pode rodar quantas vezes quiser: refaz só o que é automático.
 */
final class FaceMatcher
{
    /** @return array{faces: int, auto: int, suggested: int, people: int} */
    public function match(PhotoGallery $gallery): array
    {
        $auto = (float) config('kena.photos.faces.auto_threshold', 0.45);
        $margin = (float) config('kena.photos.faces.auto_margin', 0.10);
        $suggest = (float) config('kena.photos.faces.suggest_threshold', 0.32);

        $refs = [];
        foreach ($gallery->people()->whereNotNull('reference_embedding')->get(['id', 'reference_embedding']) as $person) {
            $vector = self::decode((string) $person->reference_embedding);
            if ($vector !== null) {
                $refs[$person->id] = $vector;
            }
        }

        $photoIds = $gallery->photos()->pluck('id');
        $faces = PhotoFace::whereIn('photo_id', $photoIds)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', [PhotoFace::REJECTED, PhotoFace::IGNORED, PhotoFace::CONFIRMED]))
            ->get(['id', 'photo_id', 'box', 'embedding']);

        // Decide cada rosto.
        $decisions = []; // face id => [person|null, score|null, status|null, photo, box]
        foreach ($faces as $face) {
            $vector = self::decode($face->embedding);
            [$best, $bestScore, $second] = $vector !== null && $refs !== [] ? self::best($vector, $refs) : [null, null, -1.0];

            $status = null;
            if ($best !== null && $bestScore >= $auto && $bestScore - $second >= $margin) {
                $status = PhotoFace::AUTO;
            } elseif ($best !== null && $bestScore >= $suggest) {
                $status = PhotoFace::SUGGESTED;
            }

            $decisions[$face->id] = [
                'person' => $status !== null ? $best : null,
                'score' => $bestScore !== null ? round($bestScore, 4) : null,
                'status' => $status,
                'photo' => $face->photo_id,
                'box' => $face->box,
            ];
        }

        // A mesma criança aparece no máximo uma vez por foto: fica o rosto mais parecido.
        $winner = [];
        foreach ($decisions as $id => $d) {
            if ($d['status'] !== PhotoFace::AUTO) {
                continue;
            }
            $key = $d['photo'].':'.$d['person'];
            if (! isset($winner[$key]) || $decisions[$winner[$key]]['score'] < $d['score']) {
                if (isset($winner[$key])) {
                    $decisions[$winner[$key]]['status'] = PhotoFace::SUGGESTED;
                }
                $winner[$key] = $id;
            } else {
                $decisions[$id]['status'] = PhotoFace::SUGGESTED;
            }
        }

        DB::transaction(function () use ($decisions, $photoIds, $winner): void {
            foreach ($decisions as $id => $d) {
                PhotoFace::whereKey($id)->update([
                    'photo_person_id' => $d['person'],
                    'score' => $d['score'],
                    'status' => $d['status'],
                ]);
            }

            DB::table('photo_person')->whereIn('photo_id', $photoIds)->where('source', 'auto')->delete();

            $kept = DB::table('photo_person')->whereIn('photo_id', $photoIds)
                ->get(['photo_id', 'photo_person_id'])
                ->map(fn ($r): string => $r->photo_id.':'.$r->photo_person_id)
                ->flip();

            $rows = [];
            foreach ($winner as $key => $faceId) {
                if (isset($kept[$key])) {
                    continue; // já marcada à mão ou pelo Lightroom
                }
                $d = $decisions[$faceId];
                $face = (new DetectedFace(self::box($d['box']), 0, ''))->region();
                $rows[] = [
                    'photo_id' => $d['photo'],
                    'photo_person_id' => $d['person'],
                    'region' => json_encode($face),
                    'source' => 'auto',
                    'score' => $d['score'],
                ];
            }
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('photo_person')->insert($chunk);
            }
        });

        $suggestedCount = count(array_filter($decisions, fn (array $d): bool => $d['status'] === PhotoFace::SUGGESTED));

        return [
            'faces' => count($decisions),
            'auto' => count($winner),
            'suggested' => $suggestedCount,
            'people' => PhotoPerson::where('photo_gallery_id', $gallery->id)->has('photos')->count(),
        ];
    }

    /**
     * @param  list<float>  $vector
     * @param  array<int, list<float>>  $refs
     * @return array{0: int|null, 1: float|null, 2: float}
     */
    private static function best(array $vector, array $refs): array
    {
        $best = null;
        $bestScore = -1.0;
        $second = -1.0;
        $n = count($vector);

        foreach ($refs as $id => $ref) {
            $dot = 0.0;
            for ($i = 0; $i < $n; $i++) {
                $dot += $vector[$i] * $ref[$i];
            }
            if ($dot > $bestScore) {
                $second = $bestScore;
                $bestScore = $dot;
                $best = $id;
            } elseif ($dot > $second) {
                $second = $dot;
            }
        }

        return [$best, $best !== null ? $bestScore : null, $second];
    }

    /** @return list<float>|null */
    public static function decode(string $embedding): ?array
    {
        $bytes = base64_decode($embedding, true);
        if ($bytes === false || $bytes === '' || strlen($bytes) % 4 !== 0) {
            return null;
        }

        /** @var array<int, float> $values */
        $values = unpack('g*', $bytes);

        return array_values($values);
    }

    /** @return array{0: float, 1: float, 2: float, 3: float} */
    private static function box(mixed $box): array
    {
        $b = array_map('floatval', array_values((array) $box)) + [0.0, 0.0, 0.0, 0.0];

        return [$b[0], $b[1], $b[2], $b[3]];
    }
}
