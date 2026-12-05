<?php

namespace App\Services\Photos\Faces;

use App\Models\PhotoFace;
use App\Models\PhotoGallery;
use App\Models\PhotoPerson;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Compara cada rosto achado nas fotos com as referências de cada criança.
 *
 * - Cada criança tem a foto de referência e, além dela, os rostos de que já se
 *   tem certeza (confirmados pela equipe ou automáticos com semelhança alta),
 *   que cobrem poses e luzes diferentes. A pontuação é a maior semelhança entre
 *   o rosto e essas referências. Roda em rodadas: o que vira automático com
 *   folga serve de referência na seguinte.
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
    /**
     * Com $dryRun não grava nada: devolve, além dos totais, o que mudaria.
     *
     * @return array<string, int>
     */
    public function match(PhotoGallery $gallery, bool $dryRun = false): array
    {
        $auto = (float) config('kena.photos.faces.auto_threshold', 0.45);
        $margin = (float) config('kena.photos.faces.auto_margin', 0.10);
        $suggest = (float) config('kena.photos.faces.suggest_threshold', 0.32);
        $trust = (float) config('kena.photos.faces.trust_threshold', 0.55);
        $extra = max(0, (int) config('kena.photos.faces.max_extra_refs', 8));
        $rounds = max(1, (int) config('kena.photos.faces.rounds', 3));

        $base = []; // pessoa => vetor da foto de referência
        foreach ($gallery->people()->whereNotNull('reference_embedding')->get(['id', 'reference_embedding']) as $person) {
            $vector = self::decode((string) $person->reference_embedding);
            if ($vector !== null) {
                $base[$person->id] = $vector;
            }
        }

        $photoIds = $gallery->photos()->pluck('id');
        $faces = PhotoFace::whereIn('photo_id', $photoIds)
            ->where(fn ($q) => $q->whereNull('status')->orWhereNotIn('status', [PhotoFace::REJECTED, PhotoFace::IGNORED, PhotoFace::CONFIRMED]))
            ->get(['id', 'photo_id', 'box', 'embedding', 'photo_person_id', 'status']);
        $byId = $faces->keyBy('id');

        // Rostos de que já se tem certeza viram referências extras da criança.
        $pool = $this->trustedPool($photoIds, array_keys($base), $trust);

        $decisions = [];
        $winner = [];
        for ($round = 1; $round <= $rounds; $round++) {
            $refs = self::buildRefs($base, $pool, $extra);
            [$decisions, $winner] = $this->decide($faces, $refs, $auto, $margin, $suggest);

            // Quem virou automático com folga entra como referência na rodada seguinte.
            $added = false;
            foreach ($winner as $faceId) {
                $d = $decisions[$faceId];
                $personId = (int) $d['person'];
                if ($d['score'] >= $trust && ! isset($pool[$personId][$faceId])) {
                    $vector = self::decode($byId[$faceId]->embedding);
                    if ($vector !== null) {
                        $pool[$personId][$faceId] = $vector;
                        $added = true;
                    }
                }
            }
            if (! $added) {
                break;
            }
        }

        if ($dryRun) {
            return $this->preview($faces, $decisions, $winner, $gallery);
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
     * Rostos de que já se tem certeza: confirmados pela equipe ou automáticos com semelhança alta.
     *
     * @param  Collection<int, int>  $photoIds
     * @param  list<int>  $personIds
     * @return array<int, array<int, list<float>>> pessoa => [id do rosto => vetor]
     */
    private function trustedPool(Collection $photoIds, array $personIds, float $trust): array
    {
        $table = (new PhotoFace)->getTable();
        $rows = PhotoFace::whereIn('photo_id', $photoIds)
            ->whereIn('photo_person_id', $personIds)
            ->where(fn ($q) => $q
                ->where('status', PhotoFace::CONFIRMED)
                ->orWhere(fn ($q) => $q->where('status', PhotoFace::AUTO)->where('score', '>=', $trust))
                ->orWhere(fn ($q) => $q->where('status', PhotoFace::AUTO)->whereExists(fn ($s) => $s
                    ->from('photo_person')
                    ->whereColumn('photo_person.photo_id', $table.'.photo_id')
                    ->whereColumn('photo_person.photo_person_id', $table.'.photo_person_id')
                    ->where('photo_person.source', 'manual'))))
            ->get(['id', 'photo_person_id', 'embedding']);

        $pool = [];
        foreach ($rows as $row) {
            $vector = self::decode($row->embedding);
            if ($vector !== null) {
                $pool[(int) $row->photo_person_id][(int) $row->id] = $vector;
            }
        }

        return $pool;
    }

    /**
     * Referências de cada criança: a foto de referência mais até $extra rostos
     * certos, escolhidos para cobrir poses diferentes (sempre o mais distante
     * dos já escolhidos).
     *
     * @param  array<int, list<float>>  $base
     * @param  array<int, array<int, list<float>>>  $pool
     * @return array<int, list<array{0: list<float>, 1: int|null}>>
     */
    private static function buildRefs(array $base, array $pool, int $extra): array
    {
        $refs = [];
        foreach ($base as $personId => $reference) {
            $chosen = [[$reference, null]];
            $candidates = $pool[$personId] ?? [];
            while ($extra > 0 && $candidates !== [] && count($chosen) <= $extra) {
                $pickId = null;
                $pickSim = 2.0;
                foreach ($candidates as $faceId => $vector) {
                    $sim = -1.0;
                    foreach ($chosen as [$c]) {
                        $sim = max($sim, self::dot($vector, $c));
                    }
                    if ($sim < $pickSim) {
                        $pickSim = $sim;
                        $pickId = $faceId;
                    }
                }
                if ($pickId === null) {
                    break;
                }
                $chosen[] = [$candidates[$pickId], $pickId];
                unset($candidates[$pickId]);
            }
            $refs[$personId] = $chosen;
        }

        return $refs;
    }

    /**
     * @param  Collection<int, PhotoFace>  $faces
     * @param  array<int, list<array{0: list<float>, 1: int|null}>>  $refs
     * @return array{0: array<int, array<string, mixed>>, 1: array<string, int>}
     */
    private function decide(Collection $faces, array $refs, float $auto, float $margin, float $suggest): array
    {
        $decisions = []; // face id => [person|null, score|null, status|null, photo, box]
        foreach ($faces as $face) {
            $vector = self::decode($face->embedding);
            [$best, $bestScore, $second] = $vector !== null && $refs !== [] ? self::best($vector, $refs, $face->id) : [null, null, -1.0];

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

        return [$decisions, $winner];
    }

    /**
     * O que a simulação mostra: totais e quanto muda em relação ao que está gravado.
     *
     * @param  Collection<int, PhotoFace>  $faces
     * @param  array<int, array<string, mixed>>  $decisions
     * @param  array<string, int>  $winner
     * @return array<string, int>
     */
    private function preview(Collection $faces, array $decisions, array $winner, PhotoGallery $gallery): array
    {
        $out = [
            'faces' => count($decisions),
            'auto' => count($winner),
            'suggested' => count(array_filter($decisions, fn (array $d): bool => $d['status'] === PhotoFace::SUGGESTED)),
            'people' => PhotoPerson::where('photo_gallery_id', $gallery->id)->has('photos')->count(),
            'new_auto' => 0,
            'suggestions_resolved' => 0,
            'unknown_resolved' => 0,
            'lost_auto' => 0,
            'changed_person' => 0,
        ];
        foreach ($faces as $face) {
            $d = $decisions[$face->id];
            $was = $face->status;
            $now = $d['status'];
            if ($now === PhotoFace::AUTO && $was !== PhotoFace::AUTO) {
                $out['new_auto']++;
                $was === PhotoFace::SUGGESTED ? $out['suggestions_resolved']++ : $out['unknown_resolved']++;
            }
            if ($was === PhotoFace::AUTO && $now !== PhotoFace::AUTO) {
                $out['lost_auto']++;
            }
            if ($was === PhotoFace::AUTO && $now === PhotoFace::AUTO && $face->photo_person_id !== $d['person']) {
                $out['changed_person']++;
            }
        }

        return $out;
    }

    /**
     * Pontuação de cada criança = a maior semelhança entre o rosto e as referências
     * dela (o próprio rosto nunca conta como referência de si mesmo).
     *
     * @param  list<float>  $vector
     * @param  array<int, list<array{0: list<float>, 1: int|null}>>  $refs
     * @return array{0: int|null, 1: float|null, 2: float}
     */
    private static function best(array $vector, array $refs, int $faceId): array
    {
        $best = null;
        $bestScore = -1.0;
        $second = -1.0;

        foreach ($refs as $id => $personRefs) {
            $dot = -1.0;
            foreach ($personRefs as [$ref, $refFace]) {
                if ($refFace === $faceId) {
                    continue;
                }
                $dot = max($dot, self::dot($vector, $ref));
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

    /**
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    private static function dot(array $a, array $b): float
    {
        $dot = 0.0;
        foreach ($a as $i => $v) {
            $dot += $v * $b[$i];
        }

        return $dot;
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
