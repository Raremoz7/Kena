<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\RecognizeGalleryFaces;
use App\Models\Event;
use App\Models\Photo;
use App\Models\PhotoFace;
use App\Models\PhotoGallery;
use App\Models\PhotoPerson;
use App\Services\Photos\Faces\FaceDetector;
use App\Services\Photos\Faces\FaceGroupNamer;
use App\Support\PhotoImageUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Reconhecimento facial e conferência por criança no painel: rodar o
 * reconhecimento, ver as fotos de uma criança, tirar as erradas, confirmar
 * sugestões e adicionar fotos à mão.
 */
class PhotoFacesController extends Controller
{
    private const ADD_PER_PAGE = 48;

    /** Enfileira o reconhecimento (referências, rostos das fotos e comparação). */
    public function recognize(Event $event, FaceDetector $detector): RedirectResponse
    {
        $gallery = $event->photoGallery ?? abort(404);

        if (! $detector->isAvailable()) {
            throw ValidationException::withMessages(['faces_folder' => 'O reconhecimento de rostos não está instalado neste servidor.']);
        }
        if (blank($gallery->faces_folder) && ! $gallery->people()->whereNotNull('reference_embedding')->exists()) {
            throw ValidationException::withMessages(['faces_folder' => 'Salve o link da pasta com as fotos de cada criança antes de reconhecer.']);
        }
        if (in_array($gallery->faces_status, ['queued', 'running'], true) && $gallery->updated_at->gt(now()->subHours(3))) {
            throw ValidationException::withMessages(['faces_folder' => 'O reconhecimento já está rodando. Aguarde terminar.']);
        }

        $gallery->update(['faces_status' => 'queued', 'faces_report' => null]);
        RecognizeGalleryFaces::dispatch($gallery->id);

        return back()->with('status', 'Reconhecimento iniciado. O andamento aparece aqui.');
    }

    /** Fotos de uma criança: marcadas, sugestões para conferir e o resto da galeria para adicionar. */
    public function person(Request $request, Event $event, PhotoPerson $person): Response
    {
        $gallery = $event->photoGallery ?? abort(404);
        abort_unless($person->photo_gallery_id === $gallery->id, 404);

        // Rosto dela em cada foto: a região guardada na marcação ou, na marcada à mão, o rosto reconhecido.
        $faceBoxes = PhotoFace::where('photo_person_id', $person->id)
            ->where('status', '!=', PhotoFace::REJECTED)
            ->get(['photo_id', 'box'])
            ->mapWithKeys(fn (PhotoFace $f): array => [$f->photo_id => $f->box]);

        $tagged = $person->photos()->orderedByEnvironment()->get()
            ->map(function (Photo $p) use ($faceBoxes): array {
                /** @var object{source: ?string, score: ?float, region: ?string} $pivot */
                $pivot = $p->getRelation('pivot');

                return [
                    ...self::photoRow($p),
                    'source' => $pivot->source ?? 'xmp',
                    'score' => $pivot->score !== null ? round((float) $pivot->score, 2) : null,
                    'box' => self::regionBox($pivot->region) ?? $faceBoxes->get($p->id),
                ];
            })->values();
        $taggedIds = $tagged->pluck('id')->all();

        $suggestions = PhotoFace::with('photo')
            ->where('photo_person_id', $person->id)
            ->where('status', PhotoFace::SUGGESTED)
            ->whereNotIn('photo_id', $taggedIds)
            ->orderByDesc('score')
            ->get()
            ->map(fn (PhotoFace $f): array => [
                'faceId' => $f->id,
                ...self::photoRow($f->photo),
                'score' => round((float) $f->score, 2),
                'box' => $f->box,
            ])->values();

        $others = $gallery->photos()
            ->whereNotIn('id', $taggedIds)
            ->orderedByEnvironment()
            ->paginate(self::ADD_PER_PAGE)
            ->withQueryString()
            ->through(fn (Photo $p): array => self::photoRow($p));

        return Inertia::render('admin/photo-person', [
            'shell' => self::shell($event, $gallery),
            'person' => [
                'id' => $person->id,
                'name' => $person->name,
                'face' => $person->face_path ? PhotoImageUrl::face($person) : null,
                'hidden' => (bool) $person->hidden,
                'hasReference' => filled($person->reference_embedding),
            ],
            'tagged' => $tagged,
            'suggestions' => $suggestions,
            'others' => $others,
        ]);
    }

    /** Marca a criança nas fotos escolhidas à mão. */
    public function addPhotos(Request $request, PhotoPerson $person): RedirectResponse
    {
        $data = $request->validate([
            'photo_ids' => ['required', 'array', 'min:1', 'max:500'],
            'photo_ids.*' => ['integer', Rule::exists('photos', 'id')->where('photo_gallery_id', $person->photo_gallery_id)],
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['photo_ids'])));
        DB::transaction(function () use ($person, $ids): void {
            $existing = DB::table('photo_person')->where('photo_person_id', $person->id)->whereIn('photo_id', $ids)->pluck('photo_id')->all();
            $new = array_diff($ids, $existing);
            DB::table('photo_person')->where('photo_person_id', $person->id)->whereIn('photo_id', $existing)->update(['source' => 'manual']);
            DB::table('photo_person')->insert(array_map(fn (int $id): array => [
                'photo_id' => $id, 'photo_person_id' => $person->id, 'region' => null, 'source' => 'manual', 'score' => null,
            ], array_values($new)));
        });

        $n = count($ids);

        return back()->with('status', $n === 1 ? '1 foto adicionada.' : "{$n} fotos adicionadas.");
    }

    /** Marca várias crianças em várias fotos de uma vez (lista de nomes colada no painel). */
    public function addMany(Request $request, Event $event): RedirectResponse
    {
        $gallery = $event->photoGallery ?? abort(404);
        $data = $request->validate([
            'photo_ids' => ['required', 'array', 'min:1', 'max:500'],
            'photo_ids.*' => ['integer', Rule::exists('photos', 'id')->where('photo_gallery_id', $gallery->id)],
            'person_ids' => ['required', 'array', 'min:1', 'max:200'],
            'person_ids.*' => ['integer', Rule::exists('photo_people', 'id')->where('photo_gallery_id', $gallery->id)],
        ]);

        $photoIds = array_values(array_unique(array_map('intval', $data['photo_ids'])));
        $personIds = array_values(array_unique(array_map('intval', $data['person_ids'])));

        DB::transaction(function () use ($personIds, $photoIds): void {
            foreach ($personIds as $personId) {
                $existing = DB::table('photo_person')->where('photo_person_id', $personId)->whereIn('photo_id', $photoIds)->pluck('photo_id')->all();
                $new = array_diff($photoIds, $existing);
                DB::table('photo_person')->where('photo_person_id', $personId)->whereIn('photo_id', $existing)->update(['source' => 'manual']);
                DB::table('photo_person')->insert(array_map(fn (int $id): array => [
                    'photo_id' => $id, 'photo_person_id' => $personId, 'region' => null, 'source' => 'manual', 'score' => null,
                ], array_values($new)));
            }
        });

        $c = count($personIds);
        $p = count($photoIds);

        return back()->with('status', ($c === 1 ? '1 criança marcada' : "{$c} crianças marcadas").' em '.($p === 1 ? '1 foto.' : "{$p} fotos."));
    }

    /** Marca pares foto + criança (aceitar sugestões, copiar para as vizinhas). Sem aviso: o painel mostra o seu, com Desfazer. */
    public function addPairs(Request $request, Event $event): RedirectResponse
    {
        $pairs = $this->pairs($request, $event);

        DB::transaction(function () use ($pairs): void {
            foreach ($pairs as [$photoId, $personId]) {
                $exists = DB::table('photo_person')->where('photo_id', $photoId)->where('photo_person_id', $personId)->exists();
                if ($exists) {
                    DB::table('photo_person')->where('photo_id', $photoId)->where('photo_person_id', $personId)->update(['source' => 'manual']);
                } else {
                    DB::table('photo_person')->insert([
                        'photo_id' => $photoId, 'photo_person_id' => $personId, 'region' => null, 'source' => 'manual', 'score' => null,
                    ]);
                }
            }
        });

        return back();
    }

    /** Desfaz uma marcação em lote: tira só os pares enviados, sem rejeitar rostos. */
    public function removePairs(Request $request, Event $event): RedirectResponse
    {
        $pairs = $this->pairs($request, $event);

        DB::transaction(function () use ($pairs): void {
            foreach ($pairs as [$photoId, $personId]) {
                DB::table('photo_person')->where('photo_id', $photoId)->where('photo_person_id', $personId)->delete();
            }
        });

        return back();
    }

    /**
     * Pares foto + criança validados: todos precisam ser da galeria do evento.
     *
     * @return array<int, array{0: int, 1: int}>
     */
    private function pairs(Request $request, Event $event): array
    {
        $gallery = $event->photoGallery ?? abort(404);
        $data = $request->validate([
            'pairs' => ['required', 'array', 'min:1', 'max:3000'],
            'pairs.*.photo_id' => ['required', 'integer', Rule::exists('photos', 'id')->where('photo_gallery_id', $gallery->id)],
            'pairs.*.person_id' => ['required', 'integer', Rule::exists('photo_people', 'id')->where('photo_gallery_id', $gallery->id)],
        ]);

        /** @var array<int, array{photo_id: int|string, person_id: int|string}> $pairs */
        $pairs = $data['pairs'];

        return collect($pairs)
            ->map(fn (array $p): array => [(int) $p['photo_id'], (int) $p['person_id']])
            ->unique(fn (array $p): string => $p[0].'-'.$p[1])
            ->values()->all();
    }

    /** Tira a criança da foto. O reconhecimento não volta a marcá-la ali. */
    public function removePhoto(PhotoPerson $person, Photo $photo): RedirectResponse
    {
        abort_unless($photo->photo_gallery_id === $person->photo_gallery_id, 404);

        DB::transaction(function () use ($person, $photo): void {
            $person->photos()->detach($photo->id);
            PhotoFace::where('photo_id', $photo->id)
                ->where('photo_person_id', $person->id)
                ->update(['status' => PhotoFace::REJECTED]);
        });

        return back()->with('status', 'Foto retirada.');
    }

    public function confirmSuggestion(PhotoFace $face): RedirectResponse
    {
        $person = $face->person ?? abort(404);

        DB::transaction(function () use ($face, $person): void {
            $person->photos()->syncWithoutDetaching([$face->photo_id => [
                'region' => json_encode([
                    'x' => $face->box[0] + $face->box[2] / 2, 'y' => $face->box[1] + $face->box[3] / 2,
                    'w' => $face->box[2], 'h' => $face->box[3],
                ]),
                'source' => 'manual',
                'score' => $face->score,
            ]]);
            $face->update(['status' => PhotoFace::AUTO]);
        });

        return back()->with('status', 'Foto confirmada.');
    }

    public function rejectSuggestion(PhotoFace $face): RedirectResponse
    {
        abort_if($face->photo_person_id === null, 404);
        $face->update(['status' => PhotoFace::REJECTED]);

        return back()->with('status', 'Sugestão descartada.');
    }

    /** Dá nome a um grupo de rostos desconhecidos: vira pessoa (ou soma à que já tem o nome). */
    public function nameGroup(Request $request, Event $event, int $cluster, FaceGroupNamer $namer): RedirectResponse
    {
        $gallery = $event->photoGallery ?? abort(404);
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);

        $faces = FaceGroupNamer::faces($gallery, $cluster);
        abort_if($faces->isEmpty(), 404);

        $result = $namer->name($gallery, $faces, $data['name']);
        $n = $result['photos'];

        return back()->with('status', ($n === 1 ? '1 foto marcada' : "{$n} fotos marcadas").' como '.$result['person']->name.'.');
    }

    /** Ignora um grupo de rostos desconhecidos (plateia, figurante). Não volta a aparecer. */
    public function ignoreGroup(Event $event, int $cluster): RedirectResponse
    {
        $gallery = $event->photoGallery ?? abort(404);

        $faces = FaceGroupNamer::faces($gallery, $cluster);
        abort_if($faces->isEmpty(), 404);

        PhotoFace::whereIn('id', $faces->pluck('id'))->update(['status' => PhotoFace::IGNORED, 'cluster' => null]);

        return back()->with('status', 'Grupo ignorado.');
    }

    /**
     * Região da marcação (centro e tamanho, em frações) como retângulo [x, y, w, h].
     *
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    private static function regionBox(?string $region): ?array
    {
        $r = $region !== null ? json_decode($region, true) : null;
        if (! is_array($r) || ! isset($r['x'], $r['y'], $r['w'], $r['h'])) {
            return null;
        }

        $w = (float) $r['w'];
        $h = (float) $r['h'];

        return $w > 0 && $h > 0 ? [(float) $r['x'] - $w / 2, (float) $r['y'] - $h / 2, $w, $h] : null;
    }

    /** @return array{id: int, filename: string, width: int, height: int, thumb: string, preview: string} */
    private static function photoRow(Photo $p): array
    {
        return [
            'id' => $p->id,
            'filename' => $p->filename,
            'width' => $p->width,
            'height' => $p->height,
            'thumb' => PhotoImageUrl::photo($p->id, 'thumb'),
            'preview' => PhotoImageUrl::photo($p->id, 'preview'),
        ];
    }

    /** @return array<string, mixed> */
    private static function shell(Event $event, PhotoGallery $gallery): array
    {
        return [
            'event' => ['id' => $event->id, 'title' => $event->title, 'slug' => $event->slug],
            'exists' => true,
            'status' => $gallery->status,
            'photoCount' => $gallery->photos()->count(),
            'peopleCount' => $gallery->people()->count(),
        ];
    }
}
