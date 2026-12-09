<?php

namespace Tests\Feature\Kena;

use App\Models\Event;
use App\Models\PanelUser;
use App\Models\Photo;
use App\Models\PhotoFace;
use App\Models\PhotoGallery;
use App\Models\PhotoPerson;
use App\Models\PhotoPrivacyRequest;
use App\Models\User;
use App\Services\Photos\PhotoOrderService;
use App\Support\PhotoPriceTiers;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Kena\Concerns\MakesKenaData;
use Tests\TestCase;

/** Área de fotos do painel: acesso, faixas de preço, publicação e pessoas. */
class PhotoGalleryAdminTest extends TestCase
{
    use MakesKenaData;
    use RefreshDatabase;

    private function organizer(): PanelUser
    {
        return PanelUser::factory()->create();
    }

    private function event(): Event
    {
        return $this->makeSession()->event;
    }

    private function gallery(?Event $event = null, string $status = 'draft'): PhotoGallery
    {
        return PhotoGallery::create([
            'event_id' => ($event ?? $this->event())->id,
            'status' => $status,
            'published_at' => $status === 'published' ? now() : null,
            'price_tiers' => [
                ['min_qty' => 1, 'unit_price_cents' => 3500],
                ['min_qty' => 10, 'unit_price_cents' => 2000],
            ],
        ]);
    }

    private function photo(PhotoGallery $gallery, string $name = 'a.jpg'): Photo
    {
        return Photo::create([
            'photo_gallery_id' => $gallery->id,
            'filename' => $name,
            'preview_path' => 'fotos/p-'.$name,
            'thumb_path' => 'fotos/t-'.$name,
            'width' => 800,
            'height' => 600,
        ]);
    }

    private function person(PhotoGallery $gallery, string $name): PhotoPerson
    {
        return PhotoPerson::create(['photo_gallery_id' => $gallery->id, 'name' => $name]);
    }

    /** @return array<string, mixed> */
    private function payload(array $tiers): array
    {
        return ['description' => 'Registros do espetáculo.', 'tiers' => $tiers];
    }

    // --- Acesso -----------------------------------------------------------

    public function test_staff_cannot_reach_any_photo_page(): void
    {
        $staff = PanelUser::factory()->staff()->create();
        $gallery = $this->gallery();
        $event = $gallery->event;
        $person = $this->person($gallery, 'Alice');

        $this->actingAs($staff, 'painel');
        $this->get(route('admin.photos'))->assertRedirect(route('admin.checkin'));
        $this->get(route('admin.photos.edit', $event))->assertRedirect(route('admin.checkin'));
        $this->get(route('admin.photos.people', $event))->assertRedirect(route('admin.checkin'));
        $this->get(route('admin.photos.photos', $event))->assertRedirect(route('admin.checkin'));
        $this->put(route('admin.photos.save', $event), $this->payload([['min_qty' => 1, 'price' => '30']]))->assertForbidden();
        $this->post(route('admin.photos.publish', $event))->assertForbidden();
        $this->post(route('admin.photos.unpublish', $event))->assertForbidden();
        $this->put(route('admin.photos.people.rename', $person), ['name' => 'X'])->assertForbidden();
        $this->put(route('admin.photos.people.toggle', $person), ['hidden' => true])->assertForbidden();

        $this->assertSame('draft', $gallery->fresh()->status);
        $this->assertSame('Alice', $person->fresh()->name);
    }

    public function test_buyer_and_guest_are_sent_to_the_panel_login(): void
    {
        $event = $this->gallery()->event;

        $this->actingAs(User::factory()->create())
            ->get(route('admin.photos'))->assertRedirect(route('painel.login'));
        $this->post(route('admin.photos.publish', $event))->assertRedirect(route('painel.login'));
    }

    public function test_organizer_reaches_the_photo_pages(): void
    {
        $gallery = $this->gallery();
        $event = $gallery->event;

        $this->actingAs($this->organizer(), 'painel');
        $this->get(route('admin.photos'))->assertOk();
        $this->get(route('admin.photos.edit', $event))->assertOk();
        $this->get(route('admin.photos.people', $event))->assertOk();
        $this->get(route('admin.photos.photos', $event))->assertOk();
    }

    public function test_people_and_photos_pages_are_404_without_a_gallery(): void
    {
        $event = $this->event();

        $this->actingAs($this->organizer(), 'painel');
        $this->get(route('admin.photos.edit', $event))->assertOk();
        $this->get(route('admin.photos.people', $event))->assertNotFound();
        $this->get(route('admin.photos.photos', $event))->assertNotFound();
    }

    // --- Faixas de preço ----------------------------------------------------

    public function test_valid_tiers_are_saved_in_cents_and_create_a_draft_gallery(): void
    {
        $event = $this->event();

        $this->actingAs($this->organizer(), 'painel')
            ->put(route('admin.photos.save', $event), $this->payload([
                ['min_qty' => 1, 'price' => '35,00'],
                ['min_qty' => 5, 'price' => '25.50'],
                ['min_qty' => 10, 'price' => '20'],
            ]))
            ->assertSessionHasNoErrors();

        $gallery = PhotoGallery::where('event_id', $event->id)->firstOrFail();
        $this->assertSame('draft', $gallery->status);
        $this->assertSame([
            ['min_qty' => 1, 'unit_price_cents' => 3500],
            ['min_qty' => 5, 'unit_price_cents' => 2550],
            ['min_qty' => 10, 'unit_price_cents' => 2000],
        ], $gallery->price_tiers);
    }

    public function test_first_tier_must_start_at_one(): void
    {
        $event = $this->event();

        $this->actingAs($this->organizer(), 'painel')
            ->put(route('admin.photos.save', $event), $this->payload([
                ['min_qty' => 2, 'price' => '35'],
                ['min_qty' => 10, 'price' => '20'],
            ]))
            ->assertSessionHasErrors('tiers');

        $this->assertNull(PhotoGallery::where('event_id', $event->id)->first());
    }

    public function test_quantities_must_be_increasing(): void
    {
        $this->actingAs($this->organizer(), 'painel')
            ->put(route('admin.photos.save', $this->event()), $this->payload([
                ['min_qty' => 1, 'price' => '35'],
                ['min_qty' => 5, 'price' => '25'],
                ['min_qty' => 5, 'price' => '20'],
            ]))
            ->assertSessionHasErrors('tiers');
    }

    public function test_prices_must_decrease(): void
    {
        $this->actingAs($this->organizer(), 'painel')
            ->put(route('admin.photos.save', $this->event()), $this->payload([
                ['min_qty' => 1, 'price' => '20'],
                ['min_qty' => 10, 'price' => '20'],
            ]))
            ->assertSessionHasErrors('tiers');
    }

    public function test_invalid_price_values_are_rejected(): void
    {
        $this->actingAs($this->organizer(), 'painel')
            ->put(route('admin.photos.save', $this->event()), $this->payload([
                ['min_qty' => 1, 'price' => 'abc'],
            ]))
            ->assertSessionHasErrors('tiers.0.price');

        $this->actingAs($this->organizer(), 'painel')
            ->put(route('admin.photos.save', $this->event()), ['tiers' => []])
            ->assertSessionHasErrors('tiers');
    }

    public function test_tier_rules_directly(): void
    {
        $ok = [
            ['min_qty' => 1, 'unit_price_cents' => 3500],
            ['min_qty' => 10, 'unit_price_cents' => 2000],
        ];
        $this->assertSame([], PhotoPriceTiers::errors($ok));
        $this->assertSame([], PhotoPriceTiers::errors([['min_qty' => 1, 'unit_price_cents' => 3500]]));

        $this->assertNotEmpty(PhotoPriceTiers::errors([]));
        $this->assertNotEmpty(PhotoPriceTiers::errors([['min_qty' => 3, 'unit_price_cents' => 3500]]));
        $this->assertNotEmpty(PhotoPriceTiers::errors([
            ['min_qty' => 1, 'unit_price_cents' => 3500],
            ['min_qty' => 1, 'unit_price_cents' => 2000],
        ]));
        $this->assertNotEmpty(PhotoPriceTiers::errors([
            ['min_qty' => 1, 'unit_price_cents' => 2000],
            ['min_qty' => 5, 'unit_price_cents' => 2500],
        ]));
    }

    // --- Publicação -------------------------------------------------------------

    public function test_cannot_publish_an_empty_gallery(): void
    {
        $gallery = $this->gallery();

        $this->actingAs($this->organizer(), 'painel')
            ->post(route('admin.photos.publish', $gallery->event))
            ->assertSessionHasErrors('publish');

        $this->assertSame('draft', $gallery->fresh()->status);
    }

    public function test_publish_and_unpublish_toggle_the_public_listing(): void
    {
        $gallery = $this->gallery();
        $this->photo($gallery);
        $event = $gallery->event;
        $organizer = $this->organizer();

        $this->get('/fotos/'.$event->slug)->assertNotFound();

        $this->actingAs($organizer, 'painel')->post(route('admin.photos.publish', $event))->assertRedirect();
        $this->assertSame('published', $gallery->fresh()->status);
        $this->assertNotNull($gallery->fresh()->published_at);
        $this->get('/fotos/'.$event->slug)->assertOk();

        $this->actingAs($organizer, 'painel')->post(route('admin.photos.unpublish', $event))->assertRedirect();
        $this->assertSame('draft', $gallery->fresh()->status);
        $this->get('/fotos/'.$event->slug)->assertNotFound();
    }

    public function test_publishing_sends_no_email_and_the_notice_can_be_previewed(): void
    {
        Mail::fake();
        $gallery = $this->gallery();
        $this->photo($gallery);
        $event = $gallery->event;
        $this->actingAs($this->organizer(), 'painel');

        $this->post(route('admin.photos.publish', $event))->assertRedirect();
        Mail::assertNothingOutgoing();

        $this->get(route('admin.photos.notify-preview', $event))
            ->assertOk()
            ->assertSee($event->title)
            ->assertSee('Maria');
        Mail::assertNothingOutgoing();
        $this->assertNull($gallery->fresh()->buyers_notified_at);
    }

    // --- Pessoas -------------------------------------------------------------------

    public function test_organizer_renames_a_person_but_not_into_an_existing_name(): void
    {
        $gallery = $this->gallery();
        $alice = $this->person($gallery, 'Alice M.');
        $this->person($gallery, 'Bia');
        $organizer = $this->organizer();

        $this->actingAs($organizer, 'painel')
            ->put(route('admin.photos.people.rename', $alice), ['name' => 'Alice Moura'])
            ->assertSessionHasNoErrors();
        $this->assertSame('Alice Moura', $alice->fresh()->name);

        $this->actingAs($organizer, 'painel')
            ->put(route('admin.photos.people.rename', $alice), ['name' => 'Bia'])
            ->assertSessionHasErrors('name');
        $this->assertSame('Alice Moura', $alice->fresh()->name);
    }

    public function test_merge_moves_photos_and_removes_the_source_person(): void
    {
        $gallery = $this->gallery();
        $short = $this->person($gallery, 'Alice M.');
        $full = $this->person($gallery, 'Alice Moura');
        [$p1, $p2, $p3] = [$this->photo($gallery, '1.jpg'), $this->photo($gallery, '2.jpg'), $this->photo($gallery, '3.jpg')];
        $short->photos()->attach([$p1->id, $p2->id]);
        $full->photos()->attach([$p2->id, $p3->id]);

        $this->actingAs($this->organizer(), 'painel')
            ->post(route('admin.photos.people.merge', $short), ['into' => $full->id])
            ->assertSessionHasNoErrors();

        $this->assertNull(PhotoPerson::find($short->id));
        $this->assertEqualsCanonicalizing(
            [$p1->id, $p2->id, $p3->id],
            $full->photos()->pluck('photos.id')->all(),
        );
    }

    public function test_cannot_merge_with_a_person_from_another_gallery(): void
    {
        $mine = $this->person($this->gallery(), 'Alice');
        $other = $this->person($this->gallery(), 'Outra');

        $this->actingAs($this->organizer(), 'painel')
            ->post(route('admin.photos.people.merge', $mine), ['into' => $other->id])
            ->assertSessionHasErrors('into');

        $this->assertNotNull(PhotoPerson::find($mine->id));
    }

    public function test_hidden_person_leaves_the_public_filter_but_keeps_the_photos(): void
    {
        $gallery = $this->gallery(status: 'published');
        $photo = $this->photo($gallery);
        $alice = $this->person($gallery, 'Alice');
        $bia = $this->person($gallery, 'Bia');
        $photo->people()->attach([$alice->id, $bia->id]);
        $slug = $gallery->event->slug;

        $this->actingAs($this->organizer(), 'painel')
            ->put(route('admin.photos.people.toggle', $alice), ['hidden' => true])
            ->assertRedirect();

        $this->get('/fotos/'.$slug)->assertInertia(fn ($page) => $page
            ->has('people', 1)
            ->where('people.0.name', 'Bia')
            ->has('photos', 1));

        $this->actingAs($this->organizer(), 'painel')
            ->put(route('admin.photos.people.toggle', $alice), ['hidden' => false]);

        $this->get('/fotos/'.$slug)->assertInertia(fn ($page) => $page->has('people', 2));
    }

    // --- Conferência das fotos -------------------------------------------------------

    public function test_photos_page_filters_by_group(): void
    {
        $gallery = $this->gallery();
        $group = $gallery->groups()->create(['name' => 'Turma A', 'position' => 1]);
        $this->photo($gallery, '1.jpg')->update(['photo_group_id' => $group->id]);
        $this->photo($gallery, '2.jpg');

        $this->actingAs($this->organizer(), 'painel');

        $this->get(route('admin.photos.photos', ['event' => $gallery->event, 'turma' => $group->id]))
            ->assertInertia(fn ($page) => $page->has('photos.data', 1)->where('turma', (string) $group->id));
        $this->get(route('admin.photos.photos', ['event' => $gallery->event, 'turma' => 'sem']))
            ->assertInertia(fn ($page) => $page->has('photos.data', 1)->where('noGroupCount', 1));
        $this->get(route('admin.photos.photos', $gallery->event))
            ->assertInertia(fn ($page) => $page->has('photos.data', 2)->where('totalCount', 2));
    }

    public function test_photos_tab_filters_by_person_status_and_hidden_ones(): void
    {
        $gallery = $this->gallery();
        $gallery->update(['hide_untagged' => true]);
        $ana = $this->person($gallery, 'Ana');
        $org = $this->person($gallery, 'Organizadora');
        $org->update(['hidden' => true]);

        $withAna = $this->photo($gallery, 'ana.jpg');
        $onlyOrg = $this->photo($gallery, 'org.jpg');
        $nobody = $this->photo($gallery, 'ninguem.jpg');
        $withAna->people()->attach($ana->id, ['source' => 'manual']);
        $onlyOrg->people()->attach($org->id, ['source' => 'manual']);
        PhotoFace::create([
            'photo_id' => $nobody->id, 'box' => [0.4, 0.3, 0.1, 0.1], 'embedding' => 'x', 'det_score' => 0.9,
            'photo_person_id' => $ana->id, 'status' => PhotoFace::SUGGESTED,
        ]);

        $this->actingAs($this->organizer(), 'painel');
        $url = route('admin.photos.photos', $gallery->event);

        $this->get($url)->assertInertia(fn ($p) => $p
            ->has('photos.data', 3)
            ->where('forSaleCount', 1)
            ->where('suggestedCount', 1)
            ->where('hiddenPersonCount', 1)
            ->where('untaggedCount', 2)
            ->has('people', 2));
        $this->get($url.'?mostrar=fora')->assertInertia(fn ($p) => $p->has('photos.data', 2));
        $this->get($url.'?mostrar=avenda')->assertInertia(fn ($p) => $p->has('photos.data', 1)->where('photos.data.0.forSale', true));
        $this->get($url.'?mostrar=sugestoes')->assertInertia(fn ($p) => $p->has('photos.data', 1)->where('photos.data.0.suggestions', 1));
        $this->get($url.'?mostrar=oculta')->assertInertia(fn ($p) => $p->has('photos.data', 1));
        $this->get($url.'?pessoas='.$ana->id)->assertInertia(fn ($p) => $p->has('photos.data', 1)->where('selectedPeople', [$ana->id]));
    }

    public function test_photos_tab_filters_the_thank_you_finale_by_marked_children(): void
    {
        config(['kena.photos.finale_min' => 3]);
        $gallery = $this->gallery();
        $kids = collect(['A', 'B', 'C', 'D'])->map(fn (string $n) => $this->person($gallery, $n));
        $hidden = $this->person($gallery, 'Organizadora');
        $hidden->update(['hidden' => true]);

        $finale = $this->photo($gallery, 'final.jpg');
        $finale->people()->attach($kids->take(3)->pluck('id')->all(), ['source' => 'auto']);
        $almost = $this->photo($gallery, 'quase.jpg');
        $almost->people()->attach($kids->take(2)->pluck('id')->push($hidden->id)->all(), ['source' => 'auto']);

        $this->actingAs($this->organizer(), 'painel');
        $url = route('admin.photos.photos', $gallery->event);

        $this->get($url)->assertInertia(fn ($p) => $p->where('finaleCount', 1)->where('finaleMin', 3));
        $this->get($url.'?mostrar=final')->assertInertia(fn ($p) => $p
            ->has('photos.data', 1)
            ->where('photos.data.0.filename', 'final.jpg'));
    }

    public function test_panel_can_take_a_single_photo_off_sale_and_put_it_back(): void
    {
        $gallery = $this->gallery(null, 'published');
        $keep = $this->photo($gallery, 'fica.jpg');
        $hide = $this->photo($gallery, 'sai.jpg');

        $this->actingAs($this->organizer(), 'painel');
        $url = route('admin.photos.photos', $gallery->event);

        $this->put(route('admin.photos.sale', $hide), ['hidden' => true])->assertRedirect();
        $this->assertTrue($hide->fresh()->hidden);
        $this->assertSame([$keep->id], $gallery->photosForSale()->pluck('id')->all());

        $this->get($url)->assertInertia(fn ($p) => $p->has('photos.data', 2)->where('forSaleCount', 1)->where('hiddenCount', 1));
        $this->get($url.'?mostrar=fora')->assertInertia(fn ($p) => $p
            ->has('photos.data', 1)
            ->where('photos.data.0.id', $hide->id)
            ->where('photos.data.0.hidden', true)
            ->where('photos.data.0.forSale', false));
        $this->get($url.'?mostrar=avenda')->assertInertia(fn ($p) => $p->has('photos.data', 1)->where('photos.data.0.id', $keep->id));

        // Fora da venda também não entra em pedido, mesmo que esteja num carrinho antigo.
        $user = User::factory()->create();
        $this->expectException(ValidationException::class);
        try {
            app(PhotoOrderService::class)->createFromSelection($user, $gallery, [$hide->id]);
        } finally {
            $this->put(route('admin.photos.sale', $hide), ['hidden' => false])->assertRedirect();
            $this->assertFalse($hide->fresh()->hidden);
            $this->assertCount(2, $gallery->photosForSale()->get());
        }
    }

    public function test_only_panel_staff_can_toggle_a_photo_sale(): void
    {
        $gallery = $this->gallery();
        $photo = $this->photo($gallery);

        $this->put(route('admin.photos.sale', $photo), ['hidden' => true])->assertRedirect();
        $this->assertFalse($photo->fresh()->hidden);
    }

    public function test_panel_tags_many_children_in_many_photos_at_once(): void
    {
        $event = $this->event();
        $gallery = $this->gallery($event);
        $ana = PhotoPerson::create(['photo_gallery_id' => $gallery->id, 'name' => 'Ana']);
        $bia = PhotoPerson::create(['photo_gallery_id' => $gallery->id, 'name' => 'Bia']);
        $p1 = $this->photo($gallery, 'a.jpg');
        $p2 = $this->photo($gallery, 'b.jpg');
        $other = PhotoPerson::create(['photo_gallery_id' => $this->gallery($this->event())->id, 'name' => 'Fora']);

        $this->actingAs($this->organizer(), 'painel')
            ->post("/organizadores/fotos/{$event->id}/marcar-varias", [
                'photo_ids' => [$p1->id, $p2->id],
                'person_ids' => [$ana->id, $bia->id],
            ])->assertSessionHas('status');

        $this->assertSame(2, $ana->photos()->count());
        $this->assertSame(2, $bia->photos()->count());

        $this->actingAs($this->organizer(), 'painel')
            ->post("/organizadores/fotos/{$event->id}/marcar-varias", [
                'photo_ids' => [$p1->id],
                'person_ids' => [$other->id],
            ])->assertSessionHasErrors('person_ids.0');
    }

    public function test_photos_tab_suggests_children_seen_in_the_photos_before_and_after(): void
    {
        $event = $this->event();
        $gallery = $this->gallery($event);
        $group = $gallery->groups()->create(['name' => 'Juvenil']);
        $ana = $this->person($gallery, 'Ana');
        $bia = $this->person($gallery, 'Bia');
        [$a, $b, $c] = [
            $this->photo($gallery, 'x1.jpg'),
            $this->photo($gallery, 'x2.jpg'),
            $this->photo($gallery, 'x3.jpg'),
        ];
        Photo::whereIn('id', [$a->id, $b->id, $c->id])->update(['photo_group_id' => $group->id]);
        $a->people()->attach([$ana->id, $bia->id]);
        $c->people()->attach([$ana->id, $bia->id]);
        $b->people()->attach($bia->id);

        $this->actingAs($this->organizer(), 'painel')
            ->get("/organizadores/fotos/{$event->id}/galeria")
            ->assertInertia(fn ($page) => $page
                ->where('photos.data', fn ($rows) => collect($rows)->firstWhere('id', $b->id)['suggested'] === [['id' => $ana->id, 'name' => 'Ana']]
                    && collect($rows)->firstWhere('id', $a->id)['suggested'] === []));
    }

    public function test_panel_adds_and_undoes_photo_person_pairs(): void
    {
        $event = $this->event();
        $gallery = $this->gallery($event);
        $ana = $this->person($gallery, 'Ana');
        $photo = $this->photo($gallery);
        $foreign = $this->person($this->gallery($this->event()), 'Fora');
        $pairs = [['photo_id' => $photo->id, 'person_id' => $ana->id]];

        $this->actingAs($this->organizer(), 'painel')
            ->post("/organizadores/fotos/{$event->id}/marcar-pares", ['pairs' => $pairs])->assertRedirect();
        $this->assertSame(1, $ana->photos()->count());

        $this->actingAs($this->organizer(), 'painel')
            ->post("/organizadores/fotos/{$event->id}/marcar-pares", ['pairs' => [['photo_id' => $photo->id, 'person_id' => $foreign->id]]])
            ->assertSessionHasErrors('pairs.0.person_id');

        $this->actingAs($this->organizer(), 'painel')
            ->post("/organizadores/fotos/{$event->id}/desfazer-pares", ['pairs' => $pairs])->assertRedirect();
        $this->assertSame(0, $ana->photos()->count());
    }

    public function test_privacy_requests_show_in_panel_and_resolve_hides_person(): void
    {
        $event = $this->event();
        $gallery = $this->gallery($event);
        $person = PhotoPerson::create(['photo_gallery_id' => $gallery->id, 'name' => 'Ana']);
        $request = PhotoPrivacyRequest::create([
            'photo_gallery_id' => $gallery->id,
            'guardian_name' => 'Maria',
            'contact' => 'maria@example.com',
            'child_name' => 'Ana',
        ]);

        $this->actingAs($this->organizer(), 'painel')
            ->get("/organizadores/fotos/{$event->id}/privacidade")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('admin/photo-privacy')
                ->where('shell.privacyCount', 1)
                ->has('requests', 1));

        $this->actingAs($this->organizer(), 'painel')
            ->put("/organizadores/fotos/privacidade/{$request->id}", ['person_id' => $person->id])
            ->assertSessionHas('status');

        $this->assertTrue((bool) $person->fresh()->hidden);
        $this->assertSame(PhotoPrivacyRequest::STATUS_DONE, $request->fresh()->status);
    }
}
