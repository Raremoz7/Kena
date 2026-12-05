<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ImportPhotosFromDrive;
use App\Jobs\RegeneratePhotoGalleryRenditions;
use App\Mail\PhotoGalleryPublishedMail;
use App\Models\Event;
use App\Models\Photo;
use App\Models\PhotoFace;
use App\Models\PhotoGallery;
use App\Models\PhotoPerson;
use App\Models\PhotoPrivacyRequest;
use App\Models\User;
use App\Services\Photos\Drive\DriveClient;
use App\Services\Photos\Drive\DriveFolderSource;
use App\Services\Photos\Faces\FaceDetector;
use App\Services\Photos\PhotoGalleryAudience;
use App\Services\Photos\PhotoRenditions;
use App\Support\Money;
use App\Support\PhotoImageUrl;
use App\Support\PhotoPriceTiers;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Painel das fotos do espetáculo: uma galeria por evento (ajustes e publicação),
 * as pessoas identificadas e a conferência das fotos importadas.
 */
class PhotoGalleryController extends Controller
{
    /** Quantas fotos a tela de fotos mostra por página (a primeira é o padrão). */
    private const PER_PAGE_OPTIONS = [100, 48, 200, 400];

    /** Código escolhido à mão: curto demais vira chute fácil, mesmo com a trava. */
    private const MIN_CODE_LENGTH = 8;

    /** Faixas sugeridas ao criar uma galeria nova. */
    private const DEFAULT_TIERS = [
        ['min_qty' => 1, 'unit_price_cents' => 3500],
        ['min_qty' => 5, 'unit_price_cents' => 2500],
        ['min_qty' => 10, 'unit_price_cents' => 2000],
    ];

    public function index(): Response
    {
        $galleries = PhotoGallery::withCount(['photos', 'people', 'groups'])
            ->get()
            ->keyBy('event_id');

        $rows = Event::orderByDesc('id')->get(['id', 'title', 'slug'])
            ->map(function (Event $event) use ($galleries): array {
                $gallery = $galleries->get($event->id);

                return [
                    'id' => $event->id,
                    'title' => $event->title,
                    'hasGallery' => $gallery !== null,
                    'status' => $gallery?->status,
                    'photoCount' => $gallery->photos_count ?? 0,
                    'peopleCount' => $gallery->people_count ?? 0,
                    'groupCount' => $gallery->groups_count ?? 0,
                    'fromPrice' => $gallery ? $this->fromPrice($gallery) : null,
                    // Pagamento ainda não existe nesta branch: vendas entram quando ele chegar.
                    'sales' => null,
                    'publicUrl' => $gallery?->status === 'published' ? '/fotos/'.$event->slug : null,
                ];
            })
            // Quem já tem galeria vem primeiro.
            ->sortBy(fn (array $r): int => $r['hasGallery'] ? 0 : 1)
            ->values();

        return Inertia::render('admin/photos', ['events' => $rows]);
    }

    public function edit(Event $event, DriveClient $drive, PhotoGalleryAudience $audience, FaceDetector $detector): Response
    {
        $gallery = $event->photoGallery;

        return Inertia::render('admin/photo-gallery-form', [
            'shell' => $this->shell($event, $gallery),
            'drive' => $this->driveState($gallery, $drive),
            'faces' => $this->facesState($gallery, $detector),
            'notify' => $gallery === null ? null : [
                'published' => $gallery->status === 'published',
                'audience' => $audience->count($gallery),
                'sentAt' => $gallery->buyers_notified_at?->toIso8601String(),
                'sentCount' => $gallery->buyers_notified_count,
            ],
            'form' => [
                'driveFolder' => $gallery?->drive_folder ? self::driveUrl($gallery->drive_folder) : '',
                'driveFolders' => array_map(self::driveUrl(...), $gallery?->driveFolders() ?? []),
                'facesFolder' => $gallery?->faces_folder ? self::driveUrl($gallery->faces_folder) : '',
                'description' => $gallery->description ?? '',
                'copyright_holder' => $gallery->copyright_holder ?? '',
                'access_code' => $gallery->access_code ?? '',
                'default_holder' => PhotoRenditions::defaultHolder(),
                'tiers' => array_map(fn (array $t): array => [
                    'min_qty' => (int) $t['min_qty'],
                    'price' => Money::toReais((int) $t['unit_price_cents']),
                ], $gallery ? $gallery->sortedTiers() : self::DEFAULT_TIERS),
            ],
        ]);
    }

    public function save(Request $request, Event $event): RedirectResponse
    {
        // Aceita "35,50" como "35.50": o organizador digita em reais, com vírgula.
        if (is_array($request->input('tiers'))) {
            $request->merge(['tiers' => array_map(
                fn ($t) => is_array($t) && isset($t['price']) && is_string($t['price'])
                    ? [...$t, 'price' => str_replace(',', '.', trim($t['price']))]
                    : $t,
                $request->input('tiers'),
            )]);
        }

        $data = $request->validate([
            'drive_folder' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, Closure $fail): void {
                if (filled($value) && DriveFolderSource::extractId($value) === null) {
                    $fail('Não entendi o link da pasta do Drive. Cole o link da pasta (drive.google.com/drive/folders/...).');
                }
            }],
            // Várias pastas (um fotógrafo por pasta). Sem o campo, vale o drive_folder acima.
            'drive_folders' => ['sometimes', 'array', 'max:10'],
            'drive_folders.*' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, Closure $fail): void {
                if (filled($value) && DriveFolderSource::extractId($value) === null) {
                    $fail('Não entendi o link da pasta do Drive. Cole o link da pasta (drive.google.com/drive/folders/...).');
                }
            }],
            // Pasta com uma foto por criança, nome do arquivo = nome dela.
            'faces_folder' => ['nullable', 'string', 'max:500', function (string $attribute, mixed $value, Closure $fail): void {
                if (filled($value) && DriveFolderSource::extractId($value) === null) {
                    $fail('Não entendi o link da pasta do Drive. Cole o link da pasta (drive.google.com/drive/folders/...).');
                }
            }],
            'description' => ['nullable', 'string', 'max:1000'],
            'copyright_holder' => ['nullable', 'string', 'max:80'],
            // Código que a escola passa às famílias. Vazio mantém o atual (ou sorteia na criação).
            'access_code' => ['nullable', 'string', 'max:40', 'regex:/^[A-Za-z0-9 -]+$/', function (string $attribute, mixed $value, Closure $fail) use ($event): void {
                if (! filled($value)) {
                    return;
                }
                $code = PhotoGallery::normalizeCode((string) $value);
                if (strlen($code) < self::MIN_CODE_LENGTH || preg_match('/\d/', $code) !== 1) {
                    $fail('Use pelo menos '.self::MIN_CODE_LENGTH.' letras e números, com algum número. Ex.: NOZES-482193.');

                    return;
                }
                $taken = PhotoGallery::where('event_id', '!=', $event->id)->pluck('access_code')
                    ->contains(fn (string $other): bool => PhotoGallery::normalizeCode($other) === $code);
                if ($taken) {
                    $fail('Esse código já é de outra galeria. Escolha outro.');
                }
            }],
            'tiers' => ['required', 'array', 'min:1', 'max:'.PhotoPriceTiers::MAX_TIERS],
            'tiers.*.min_qty' => ['required', 'integer', 'min:1', 'max:1000'],
            'tiers.*.price' => ['required', 'numeric', 'min:0.01', 'max:10000'],
        ], [
            'copyright_holder.max' => 'O nome do titular pode ter no máximo 80 caracteres.',
            'access_code.regex' => 'O código aceita só letras, números, espaço e hífen.',
            'access_code.max' => 'O código pode ter no máximo 40 caracteres.',
            'tiers.required' => 'Informe pelo menos uma faixa de preço.',
            'tiers.*.min_qty.required' => 'Informe a quantidade mínima de cada faixa.',
            'tiers.*.min_qty.integer' => 'A quantidade mínima precisa ser um número inteiro.',
            'tiers.*.min_qty.min' => 'A quantidade mínima precisa ser pelo menos 1.',
            'tiers.*.price.required' => 'Informe o preço de cada faixa.',
            'tiers.*.price.numeric' => 'O preço de cada faixa precisa ser um valor em reais.',
            'tiers.*.price.min' => 'O preço de cada faixa precisa ser maior que zero.',
        ]);

        $tiers = PhotoPriceTiers::normalize(array_map(fn (array $t): array => [
            'min_qty' => $t['min_qty'],
            'unit_price_cents' => (int) round(((float) $t['price']) * 100),
        ], $data['tiers']));

        $errors = PhotoPriceTiers::errors($tiers);
        if ($errors !== []) {
            throw ValidationException::withMessages(['tiers' => $errors]);
        }

        $before = $event->photoGallery?->copyrightHolder();

        $folders = array_key_exists('drive_folders', $data)
            ? array_values(array_unique(array_filter(array_map(
                fn ($f): ?string => filled($f) ? DriveFolderSource::extractId((string) $f) : null,
                (array) $data['drive_folders'],
            ))))
            : (filled($data['drive_folder'] ?? null) ? [(string) DriveFolderSource::extractId($data['drive_folder'])] : []);

        $gallery = PhotoGallery::updateOrCreate(
            ['event_id' => $event->id],
            [
                'description' => filled($data['description'] ?? null) ? trim($data['description']) : null,
                'copyright_holder' => filled($data['copyright_holder'] ?? null) ? trim($data['copyright_holder']) : null,
                'price_tiers' => $tiers,
                'drive_folder' => $folders[0] ?? null,
                'drive_folders' => $folders !== [] ? $folders : null,
                'faces_folder' => filled($data['faces_folder'] ?? null) ? DriveFolderSource::extractId($data['faces_folder']) : null,
                ...(filled($data['access_code'] ?? null)
                    ? ['access_code' => strtoupper(trim((string) preg_replace('/\s+/', '-', trim($data['access_code']))))]
                    : []),
            ],
        );

        // O aviso está desenhado nas imagens: titular novo pede prévias novas.
        $status = 'Galeria salva.';
        if ($before !== null && $before !== $gallery->copyrightHolder() && $gallery->photos()->exists()) {
            RegeneratePhotoGalleryRenditions::dispatch($gallery->id);
            $status = 'Galeria salva. As prévias estão sendo refeitas com o novo titular; '
                .'isso roda na fila (ou rode "fotos:regerar '.$event->slug.'").';
        }

        return redirect()->route('admin.photos.edit', $event)->with('status', $status);
    }

    /** Enfileira a importação da pasta do Drive; o resultado aparece na tela de ajustes. */
    public function importDrive(Event $event, DriveClient $drive): RedirectResponse
    {
        $gallery = $this->galleryOf($event);

        if ($gallery->driveFolders() === []) {
            throw ValidationException::withMessages(['drive_folder' => 'Salve o link da pasta do Drive antes de importar.']);
        }
        if (! $drive->isConfigured()) {
            throw ValidationException::withMessages(['drive_folder' => 'O Google Drive ainda não foi configurado neste servidor (veja docs/fotos/configurar-google-drive.md).']);
        }
        // Uma importação por vez; uma que travou há mais de 2 horas não bloqueia.
        if (in_array($gallery->import_status, ['queued', 'running'], true) && $gallery->updated_at->gt(now()->subHours(2))) {
            throw ValidationException::withMessages(['drive_folder' => 'Já tem uma importação em andamento. Aguarde terminar.']);
        }

        $gallery->update(['import_status' => 'queued', 'import_report' => null]);
        ImportPhotosFromDrive::dispatch($gallery->id);

        return back()->with('status', 'Importação iniciada. O resultado aparece aqui quando terminar.');
    }

    public function publish(Event $event): RedirectResponse
    {
        $gallery = $this->galleryOf($event);

        if (! $gallery->photos()->exists()) {
            throw ValidationException::withMessages([
                'publish' => 'Importe as fotos antes de publicar: a galeria está vazia.',
            ]);
        }

        $gallery->update([
            'status' => 'published',
            'published_at' => $gallery->published_at ?? now(),
        ]);

        return back()->with('status', 'Galeria publicada em /fotos.');
    }

    /**
     * Avisa por e-mail quem comprou ingresso do evento que as fotos estão no ar.
     * Uma vez por galeria: o registro impede o segundo disparo (e o clique duplo).
     */
    public function notifyBuyers(Event $event, PhotoGalleryAudience $audience): RedirectResponse
    {
        $gallery = $this->galleryOf($event);

        if ($gallery->status !== 'published') {
            throw ValidationException::withMessages(['notify' => 'Publique a galeria antes de avisar: o e-mail leva direto para ela.']);
        }

        $claimed = PhotoGallery::whereKey($gallery->id)
            ->whereNull('buyers_notified_at')
            ->update(['buyers_notified_at' => now()]);

        if ($claimed === 0) {
            throw ValidationException::withMessages(['notify' => 'O aviso desta galeria já foi enviado.']);
        }

        $sent = 0;
        $audience->query($gallery)->chunkById(200, function ($users) use ($gallery, &$sent): void {
            foreach ($users as $user) {
                Mail::to($user->email)->queue(new PhotoGalleryPublishedMail($gallery, $user));
                $sent++;
            }
        });

        $gallery->update(['buyers_notified_count' => $sent]);

        return back()->with('status', $sent === 1
            ? 'Aviso enviado para 1 pessoa.'
            : "Aviso enviado para {$sent} pessoas.");
    }

    /** Prévia do e-mail de aviso, como o comprador vai receber. Não envia nada. */
    public function notifyPreview(Event $event): HttpResponse
    {
        $gallery = $this->galleryOf($event);
        $sample = new User(['name' => 'Maria Exemplo', 'email' => 'maria@exemplo.com']);

        return response((new PhotoGalleryPublishedMail($gallery, $sample, preview: true))->render());
    }

    public function unpublish(Event $event): RedirectResponse
    {
        $this->galleryOf($event)->update(['status' => 'draft']);

        return back()->with('status', 'Galeria despublicada.');
    }

    public function people(Event $event): Response
    {
        $gallery = $this->galleryOf($event);

        $suggested = PhotoFace::where('status', PhotoFace::SUGGESTED)
            ->whereIn('photo_person_id', $gallery->people()->select('id'))
            ->whereNotExists(fn ($q) => $q->from('photo_person')
                ->whereColumn('photo_person.photo_id', 'photo_faces.photo_id')
                ->whereColumn('photo_person.photo_person_id', 'photo_faces.photo_person_id'))
            ->selectRaw('photo_person_id, count(*) as n')
            ->groupBy('photo_person_id')
            ->pluck('n', 'photo_person_id');

        $people = $gallery->people()->withCount('photos')->orderBy('name')->get()
            ->map(fn (PhotoPerson $p): array => [
                'id' => $p->id,
                'name' => $p->name,
                'face' => $p->face_path ? PhotoImageUrl::face($p) : null,
                'photoCount' => $p->photos_count,
                'suggestionCount' => (int) ($suggested[$p->id] ?? 0),
                'hidden' => (bool) $p->hidden,
                'hasReference' => filled($p->reference_embedding),
                'href' => route('admin.photos.person', [$event, $p], false),
            ])->values();

        return Inertia::render('admin/photo-people', [
            'shell' => $this->shell($event, $gallery),
            'people' => $people,
            'unknownGroups' => self::unknownGroups($gallery),
        ]);
    }

    /**
     * Grupos de rostos que não bateram com ninguém da lista, do maior para o
     * menor. Cada foto aparece uma vez por grupo, com o maior rosto.
     *
     * @return list<array{cluster: int, photoCount: int, photos: list<array{id: int, filename: string, width: int, height: int, thumb: string, preview: string, box: array{0: float, 1: float, 2: float, 3: float}}>}>
     */
    private static function unknownGroups(PhotoGallery $gallery): array
    {
        $faces = PhotoFace::query()
            ->join('photos', 'photos.id', '=', 'photo_faces.photo_id')
            ->where('photos.photo_gallery_id', $gallery->id)
            ->whereNotNull('photo_faces.cluster')
            ->whereNull('photo_faces.status')
            ->get(['photo_faces.id', 'photo_faces.cluster', 'photo_faces.box', 'photo_faces.photo_id', 'photos.filename', 'photos.width', 'photos.height', 'photos.position']);

        $groups = [];
        foreach ($faces->groupBy('cluster') as $cluster => $rows) {
            $photos = $rows->sortByDesc(fn (PhotoFace $f): float => (float) $f->box[2])->unique('photo_id')
                ->sortBy(fn (PhotoFace $f): int => (int) $f->getAttribute('position'))
                ->map(fn (PhotoFace $f): array => [
                    'id' => (int) $f->photo_id,
                    'filename' => (string) $f->getAttribute('filename'),
                    'width' => (int) $f->getAttribute('width'),
                    'height' => (int) $f->getAttribute('height'),
                    'thumb' => PhotoImageUrl::photo($f->photo_id, 'thumb'),
                    'preview' => PhotoImageUrl::photo($f->photo_id, 'preview'),
                    'box' => [(float) $f->box[0], (float) $f->box[1], (float) $f->box[2], (float) $f->box[3]],
                ])->values()->all();

            $groups[] = ['cluster' => (int) $cluster, 'photoCount' => count($photos), 'photos' => array_values($photos)];
        }

        usort($groups, fn (array $a, array $b): int => $b['photoCount'] <=> $a['photoCount']);

        return $groups;
    }

    public function renamePerson(Request $request, PhotoPerson $person): RedirectResponse
    {
        $data = $request->validate([
            'name' => [
                'required', 'string', 'max:120',
                Rule::unique('photo_people', 'name')
                    ->where('photo_gallery_id', $person->photo_gallery_id)
                    ->ignore($person->id),
            ],
        ], [
            'name.unique' => 'Já existe uma pessoa com esse nome. Use "Unir com outra pessoa" para juntar as duas.',
        ]);

        $person->update(['name' => trim($data['name'])]);

        return back()->with('status', 'Nome atualizado.');
    }

    /** Junta esta pessoa a outra da mesma galeria: as fotos vão para a escolhida e esta some. */
    public function mergePerson(Request $request, PhotoPerson $person): RedirectResponse
    {
        $data = $request->validate([
            'into' => [
                'required', 'integer',
                Rule::exists('photo_people', 'id')->where('photo_gallery_id', $person->photo_gallery_id),
            ],
        ]);

        abort_if((int) $data['into'] === $person->id, 422);

        $target = PhotoPerson::findOrFail((int) $data['into']);

        DB::transaction(function () use ($person, $target): void {
            $already = DB::table('photo_person')->where('photo_person_id', $target->id)->pluck('photo_id');

            // Fotos em que as duas aparecem ficam só com a pessoa de destino.
            DB::table('photo_person')
                ->where('photo_person_id', $person->id)
                ->whereNotIn('photo_id', $already)
                ->update(['photo_person_id' => $target->id]);

            // Rostos reconhecidos acompanham a união.
            PhotoFace::where('photo_person_id', $person->id)->update(['photo_person_id' => $target->id]);

            $updates = [];
            if ($target->face_path === null && $person->face_path !== null) {
                $updates['face_path'] = $person->face_path;
            }
            if (blank($target->reference_embedding) && filled($person->reference_embedding)) {
                $updates['reference_embedding'] = $person->reference_embedding;
                $updates['reference_ref'] = $person->reference_ref;
            }
            // Se qualquer uma das duas estava escondida, a união continua escondida.
            if ($person->hidden && ! $target->hidden) {
                $updates['hidden'] = true;
            }
            if ($updates !== []) {
                $target->update($updates);
            }

            $person->delete();
        });

        return back()->with('status', 'Pessoas unidas em "'.$target->name.'".');
    }

    public function togglePerson(Request $request, PhotoPerson $person): RedirectResponse
    {
        $data = $request->validate(['hidden' => ['required', 'boolean']]);

        $person->update(['hidden' => $data['hidden']]);

        return back()->with('status', $data['hidden'] ? 'Pessoa escondida do filtro por rosto.' : 'Pessoa de volta ao filtro por rosto.');
    }

    /** Pedidos de responsáveis para tirar a criança do filtro por rosto. */
    public function privacy(Event $event): Response
    {
        $gallery = $this->galleryOf($event);

        $requests = PhotoPrivacyRequest::where('photo_gallery_id', $gallery->id)
            ->orderByRaw('case when status = ? then 0 else 1 end', [PhotoPrivacyRequest::STATUS_PENDING])
            ->latest('id')
            ->get()
            ->map(fn (PhotoPrivacyRequest $r): array => [
                'id' => $r->id,
                'guardianName' => $r->guardian_name,
                'childName' => $r->child_name,
                'contact' => $r->contact,
                'message' => $r->message,
                'done' => $r->status === PhotoPrivacyRequest::STATUS_DONE,
                'createdAt' => $r->created_at?->toIso8601String(),
            ])->values();

        $people = $gallery->people()->orderBy('name')->get(['id', 'name', 'hidden'])
            ->map(fn (PhotoPerson $p): array => [
                'id' => $p->id,
                'name' => $p->name,
                'hidden' => (bool) $p->hidden,
            ])->values();

        return Inertia::render('admin/photo-privacy', [
            'shell' => $this->shell($event, $gallery),
            'requests' => $requests,
            'people' => $people,
        ]);
    }

    /** Marca o pedido como tratado; com uma pessoa escolhida, também a esconde do filtro. */
    public function resolvePrivacy(Request $request, PhotoPrivacyRequest $privacyRequest): RedirectResponse
    {
        $data = $request->validate(['person_id' => ['nullable', 'integer']]);

        if (filled($data['person_id'] ?? null)) {
            $person = PhotoPerson::where('photo_gallery_id', $privacyRequest->photo_gallery_id)
                ->findOrFail((int) $data['person_id']);
            $person->update(['hidden' => true]);
        }

        $privacyRequest->update(['status' => PhotoPrivacyRequest::STATUS_DONE]);

        return back()->with('status', 'Pedido tratado.');
    }

    /** Tira uma foto da galeria pública e da venda, ou devolve. A foto continua guardada. */
    public function toggleSale(Request $request, Photo $photo): RedirectResponse
    {
        $data = $request->validate(['hidden' => ['required', 'boolean']]);

        $photo->update(['hidden' => $data['hidden']]);

        return back()->with('status', $data['hidden'] ? 'Foto fora da galeria e da venda.' : 'Foto de volta à galeria e à venda.');
    }

    /** Liga ou desliga a venda das fotos sem criança marcada ("Outras fotos"). */
    public function hideUntagged(Request $request, Event $event): RedirectResponse
    {
        $data = $request->validate(['hidden' => ['required', 'boolean']]);

        $this->galleryOf($event)->update(['hide_untagged' => $data['hidden']]);

        return back()->with('status', $data['hidden']
            ? 'Fotos sem criança marcada ocultas da galeria.'
            : 'Fotos sem criança marcada de volta à galeria.');
    }

    public function photos(Request $request, Event $event, DriveClient $drive): Response
    {
        $gallery = $this->galleryOf($event);

        $groups = $gallery->groups()->get(['id', 'name']);
        $groupCounts = $gallery->photos()->reorder()->selectRaw('photo_group_id, count(*) as total')
            ->groupBy('photo_group_id')->pluck('total', 'photo_group_id');

        $turma = (string) $request->query('turma', '');
        $turma = $turma === 'sem' || ctype_digit($turma) ? $turma : '';
        $mostrar = (string) $request->query('mostrar', '');
        $mostrar = in_array($mostrar, ['avenda', 'fora', 'ninguem', 'sugestoes', 'oculta', 'final'], true) ? $mostrar : '';
        $selected = collect(explode(',', (string) $request->query('pessoas', '')))
            ->filter(fn (string $v): bool => ctype_digit($v))
            ->map(fn (string $v): int => (int) $v)->unique()->values()->all();

        $hideUntagged = (bool) $gallery->hide_untagged;
        $peopleTable = (new PhotoPerson)->getTable();

        // Pessoa escondida (ex.: a organizadora) não conta como criança marcada.
        $visible = fn ($p) => $p->where('hidden', false);
        $untagged = fn ($q) => $q->whereDoesntHave('people', $visible);

        $untaggedCount = $untagged($gallery->photos())->count();
        $forSaleCount = $gallery->photosForSale()->count();
        $hiddenCount = $gallery->photos()->where('hidden', true)->count();
        $suggestedCount = $gallery->photos()->whereHas('faces', fn ($f) => $f->where('status', PhotoFace::SUGGESTED))->count();
        $finaleMin = max(2, (int) config('kena.photos.finale_min', 8));
        $finaleCount = $gallery->photos()->whereHas('people', $visible, '>=', $finaleMin)->count();
        $hiddenPersonCount = $gallery->photos()->whereHas('people', fn ($p) => $p->where('hidden', true))->count();

        $query = $gallery->photos()
            ->orderedByEnvironment()
            ->with(['group:id,name', 'people:id,name,hidden'])
            ->withCount(['faces as suggested_count' => fn ($f) => $f->where('status', PhotoFace::SUGGESTED)]);

        if ($turma === 'sem') {
            $query->whereNull('photo_group_id');
        } elseif ($turma !== '') {
            $query->where('photo_group_id', (int) $turma);
        }
        if ($selected !== []) {
            $query->whereHas('people', fn ($p) => $p->whereIn($peopleTable.'.id', $selected));
        }
        match ($mostrar) {
            'avenda' => $query->where('hidden', false)->when($hideUntagged, fn ($q) => $q->whereHas('people', $visible)),
            'fora' => $query->where(fn ($q) => $q->where('hidden', true)->when($hideUntagged, fn ($q) => $q->orWhereDoesntHave('people', $visible))),
            'ninguem' => $untagged($query),
            'sugestoes' => $query->whereHas('faces', fn ($f) => $f->where('status', PhotoFace::SUGGESTED)),
            'oculta' => $query->whereHas('people', fn ($p) => $p->where('hidden', true)),
            'final' => $query->whereHas('people', $visible, '>=', $finaleMin),
            default => null,
        };

        $perPage = (int) $request->query('por_pagina', self::PER_PAGE_OPTIONS[0]);
        $perPage = in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : self::PER_PAGE_OPTIONS[0];

        $photos = $query->paginate($perPage)->withQueryString()
            ->through(fn (Photo $p): array => [
                'id' => $p->id,
                'filename' => $p->filename,
                'thumb' => PhotoImageUrl::photo($p->id, 'thumb'),
                'preview' => PhotoImageUrl::photo($p->id, 'preview'),
                'group' => $p->group?->name,
                'people' => $p->people->pluck('name')->values(),
                'tags' => $p->people->map(fn (PhotoPerson $x): array => ['id' => $x->id, 'name' => $x->name])->values(),
                'hidden' => (bool) $p->hidden,
                'forSale' => ! $p->hidden && (! $hideUntagged || $p->people->contains(fn (PhotoPerson $x): bool => ! $x->hidden)),
                'suggestions' => (int) $p->getAttribute('suggested_count'),
            ]);

        $neighbors = $this->neighborSuggestions($gallery, collect($photos->items())->pluck('id')->all());
        $photos->through(fn (array $row): array => [...$row, 'suggested' => $neighbors[$row['id']] ?? []]);

        $groupPeople = DB::table('photo_person')
            ->join('photos', 'photos.id', '=', 'photo_person.photo_id')
            ->where('photos.photo_gallery_id', $gallery->id)
            ->whereNotNull('photos.photo_group_id')
            ->select('photos.photo_group_id', 'photo_person.photo_person_id')
            ->distinct()->get()
            ->groupBy('photo_group_id')
            ->map(fn ($rows) => $rows->pluck('photo_person_id')->map(fn ($id): int => (int) $id)->values());

        $people = $gallery->people()->withCount('photos')->get()
            ->filter(fn (PhotoPerson $p): bool => $p->photos_count > 0)
            ->map(fn (PhotoPerson $p): array => [
                'id' => $p->id,
                'name' => $p->name,
                'face' => $p->face_path ? PhotoImageUrl::face($p) : null,
                'count' => (int) $p->photos_count,
                'hidden' => (bool) $p->hidden,
            ])->values();

        return Inertia::render('admin/photo-photos', [
            'shell' => $this->shell($event, $gallery),
            // Galeria vazia: o estado vazio importa direto do Drive, sem passar pelos ajustes.
            'drive' => $this->driveState($gallery, $drive),
            'photos' => $photos,
            'turma' => $turma,
            'mostrar' => $mostrar,
            'selectedPeople' => $selected,
            'people' => $people,
            // Todas as crianças da galeria, mesmo sem foto marcada: servem para marcar em lote.
            'taggablePeople' => $gallery->people()->orderBy('name')->get(['id', 'name'])
                ->map(fn (PhotoPerson $p): array => ['id' => $p->id, 'name' => $p->name])->values(),
            'perPage' => $perPage,
            'perPageOptions' => collect(self::PER_PAGE_OPTIONS)->sort()->values(),
            'groups' => $groups->map(fn ($g): array => [
                'id' => $g->id,
                'name' => $g->name,
                'count' => (int) ($groupCounts[$g->id] ?? 0),
                'personIds' => $groupPeople->get($g->id, collect())->all(),
            ])->values(),
            'noGroupCount' => (int) ($groupCounts[''] ?? 0),
            'untaggedCount' => $untaggedCount,
            'forSaleCount' => $forSaleCount,
            'hiddenCount' => $hiddenCount,
            'suggestedCount' => $suggestedCount,
            'hiddenPersonCount' => $hiddenPersonCount,
            'finaleCount' => $finaleCount,
            'finaleMin' => $finaleMin,
            'hideUntagged' => $hideUntagged,
            'totalCount' => (int) $groupCounts->sum(),
        ]);
    }

    /**
     * Sugere crianças pela vizinhança: as fotos da mesma turma ou coreografia, na
     * ordem da galeria, costumam ser a mesma cena. Quem aparece na foto de antes e
     * na de depois, mas não nesta, provavelmente está nela (de costas, por exemplo).
     * A foto não guarda a hora em que foi tirada, então a sequência faz esse papel.
     *
     * @param  array<int, int>  $photoIds
     * @return array<int, array<int, array{id: int, name: string}>>
     */
    private function neighborSuggestions(PhotoGallery $gallery, array $photoIds): array
    {
        if ($photoIds === []) {
            return [];
        }

        $groupIds = Photo::whereIn('id', $photoIds)->pluck('photo_group_id')->unique()->values();
        $rows = $gallery->photos()
            ->orderedByEnvironment()
            ->where(fn ($q) => $q
                ->whereIn('photo_group_id', $groupIds->filter()->all())
                ->when($groupIds->contains(null), fn ($q) => $q->orWhereNull('photo_group_id')))
            ->with('people:id,name,hidden')
            ->get(['photos.id', 'photos.photo_group_id'])
            ->groupBy(fn (Photo $p): string => (string) $p->photo_group_id);

        $wanted = array_flip($photoIds);
        $out = [];

        foreach ($rows as $list) {
            $list = $list->values();
            foreach ($list as $i => $photo) {
                if (! isset($wanted[$photo->id]) || $i === 0 || $i === $list->count() - 1) {
                    continue;
                }

                $own = $photo->people->pluck('id');
                $next = $list[$i + 1]->people->where('hidden', false);
                $before = $list[$i - 1]->people->where('hidden', false)->pluck('id');
                $found = $next->filter(fn (PhotoPerson $p): bool => $before->contains($p->id) && ! $own->contains($p->id));

                if ($found->isNotEmpty()) {
                    $out[$photo->id] = $found->map(fn (PhotoPerson $p): array => ['id' => $p->id, 'name' => $p->name])->values()->all();
                }
            }
        }

        return $out;
    }

    private static function driveUrl(string $id): string
    {
        return 'https://drive.google.com/drive/folders/'.$id;
    }

    /**
     * Estado do Drive para a tela de ajustes: conta de serviço (o e-mail com
     * quem a pasta é compartilhada) e o resultado da última importação.
     *
     * @return array<string, mixed>
     */
    private function driveState(?PhotoGallery $gallery, DriveClient $drive): array
    {
        $report = $gallery?->import_report;
        /** @var array<string, string> $failed */
        $failed = is_array($report) && is_array($report['failed'] ?? null) ? $report['failed'] : [];

        return [
            'configured' => $drive->isConfigured(),
            'email' => $drive->serviceAccountEmail(),
            'hasFolder' => ($gallery?->driveFolders() ?? []) !== [],
            'status' => $gallery?->import_status,
            'finishedAt' => $gallery?->import_finished_at?->format('d/m/Y H:i'),
            'error' => is_array($report) ? ($report['error'] ?? null) : null,
            'progress' => in_array($gallery?->import_status, ['queued', 'running'], true)
                && is_array($report) && is_array($report['progress'] ?? null) ? [
                    'total' => isset($report['progress']['total']) ? (int) $report['progress']['total'] : null,
                    'done' => (int) ($report['progress']['done'] ?? 0),
                    'imported' => (int) ($report['progress']['imported'] ?? 0),
                    'skipped' => (int) ($report['progress']['skipped'] ?? 0),
                    'failed' => (int) ($report['progress']['failed'] ?? 0),
                    'current' => $report['progress']['current'] ?? null,
                    'elapsed' => (int) ($report['progress']['elapsed'] ?? 0),
                ] : null,
            'result' => is_array($report) && isset($report['imported']) ? [
                'imported' => (int) $report['imported'],
                'skipped' => (int) $report['skipped'],
                'people' => (int) $report['people'],
                'failed' => collect($failed)
                    ->map(fn (string $reason, string $ref): array => ['ref' => $ref, 'reason' => $reason])
                    ->values()->take(20)->all(),
                'failedCount' => count($failed),
            ] : null,
        ];
    }

    /** @return array<string, mixed> */
    private function facesState(?PhotoGallery $gallery, FaceDetector $detector): array
    {
        $report = is_array($gallery?->faces_report) ? $gallery->faces_report : null;
        $running = in_array($gallery?->faces_status, ['queued', 'running'], true);
        $p = $running && is_array($report['progress'] ?? null) ? $report['progress'] : null;

        return [
            'available' => $detector->isAvailable(),
            'hasFolder' => filled($gallery?->faces_folder),
            'references' => $gallery?->people()->whereNotNull('reference_embedding')->count() ?? 0,
            'status' => $gallery?->faces_status,
            'finishedAt' => $gallery?->faces_finished_at?->format('d/m/Y H:i'),
            'error' => $report['error'] ?? null,
            'progress' => $p === null ? null : [
                'stage' => (string) ($p['stage'] ?? 'fotos'),
                'done' => (int) ($p['done'] ?? 0),
                'total' => isset($p['total']) ? (int) $p['total'] : null,
                'current' => $p['current'] ?? null,
                'elapsed' => (int) ($p['elapsed'] ?? 0),
            ],
            'result' => ! $running && is_array($report) && isset($report['faces']) ? [
                'references' => (int) ($report['references'] ?? 0),
                'faces' => (int) $report['faces'],
                'auto' => (int) ($report['auto'] ?? 0),
                'suggested' => (int) ($report['suggested'] ?? 0),
                'people' => (int) ($report['people'] ?? 0),
                'noFace' => array_values((array) ($report['noFace'] ?? [])),
                'ignored' => array_values((array) ($report['ignored'] ?? [])),
            ] : null,
        ];
    }

    private function galleryOf(Event $event): PhotoGallery
    {
        return $event->photoGallery ?? abort(404);
    }

    /**
     * Cabeçalho comum das telas da galeria: evento, status e contagens das abas.
     *
     * @return array<string, mixed>
     */
    private function shell(Event $event, ?PhotoGallery $gallery): array
    {
        return [
            'event' => ['id' => $event->id, 'title' => $event->title, 'slug' => $event->slug],
            'exists' => $gallery !== null,
            'status' => $gallery?->status,
            'photoCount' => $gallery?->photos()->count() ?? 0,
            'peopleCount' => $gallery?->people()->count() ?? 0,
            'privacyCount' => $gallery
                ? PhotoPrivacyRequest::where('photo_gallery_id', $gallery->id)->where('status', PhotoPrivacyRequest::STATUS_PENDING)->count()
                : 0,
        ];
    }

    private function fromPrice(PhotoGallery $gallery): ?float
    {
        $tiers = $gallery->sortedTiers();

        return $tiers === [] ? null : Money::toReais((int) $tiers[0]['unit_price_cents']);
    }
}
