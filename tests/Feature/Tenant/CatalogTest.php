<?php

use App\Actions\Catalog\ListingApprovalAction;
use App\Enums\AuditAction;
use App\Enums\AvailabilityMode;
use App\Enums\BookingQuestionType;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Enums\PlanTier;
use App\Enums\Role;
use App\Models\AuditEvent;
use App\Models\BookingQuestion;
use App\Models\Item;
use App\Models\ItineraryStop;
use App\Models\Media;
use App\Models\Option;
use App\Models\Settings;
use App\Models\Tenant;
use App\Models\TourProfile;
use App\Models\User;
use App\Models\VisaProfile;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\travelTo;

/*
 * The tours here depart in December 2026: the clock stands a fortnight before,
 * so they can still be sent, approved and sold (a departed tour cannot, UX-8).
 */
beforeEach(function () {
    travelTo('2026-11-15 09:00:00');
});

/**
 * Open a listing's page (or a new listing's, with the type) as the user, from
 * within the agency.
 *
 * @param  array<string, mixed>  $parameters
 */
function listingPage(Tenant $tenant, User $user, array $parameters): Testable
{
    tenancy()->initialize($tenant);

    return Livewire::withQueryParams(isset($parameters['type']) ? ['type' => $parameters['type']] : [])
        ->actingAs($user)
        ->test('pages::tenant.catalog.listing', isset($parameters['listing']) ? ['listing' => $parameters['listing']] : []);
}

/**
 * A draft tour from 1 to 6 December 2026. Call inside the agency.
 */
function draftTour(): Item
{
    $tour = Item::factory()->create(['name' => 'Hokkaido Winter Tour']);
    TourProfile::factory()->for($tour)->create(['departs_on' => '2026-12-01', 'returns_on' => '2026-12-06']);

    return $tour;
}

/**
 * The draft tour with what sending needs: an option on sale, a featured
 * image and a stop within its dates. Call inside the agency.
 */
function readyTour(): Item
{
    $tour = draftTour();
    Option::factory()->for($tour)->create(['name' => 'Standard seat']);
    Media::factory()->for($tour)->featured()->create();
    ItineraryStop::factory()->for($tour)->create(['location' => 'Sapporo', 'starts_on' => '2026-12-02', 'ends_on' => '2026-12-04']);

    return $tour;
}

test('staff open the catalog on the agency\'s domain', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    withinTenant($tenant, fn (): Item => Item::factory()->create(['name' => 'Hokkaido Winter Tour']));

    actingAs(User::factory()->role(Role::Staff)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/catalog")
        ->assertOk()
        ->assertSee('Hokkaido Winter Tour');
});

test('another agency\'s listing is not found', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $elsewhere = withinTenant(tenantOnDomain(tier: PlanTier::Basic), fn (): Item => Item::factory()->create());
    withinTenant($tenant, fn () => Item::query()->whereKey($elsewhere->id)->forceDelete());

    actingAs(User::factory()->role(Role::Staff)->for($tenant)->create())
        ->get("http://{$tenant->id}.localhost/catalog/{$elsewhere->id}")
        ->assertNotFound();
});

test('staff write a tour, give it a stop and an option, and send it for approval, but cannot approve it', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();

    listingPage($tenant, $staff, ['type' => ItemType::Tour->value])
        ->set(['name' => 'Hokkaido Winter Tour', 'max_adults' => '20', 'max_kids' => '0', 'meeting_point' => 'NAIA Terminal 3', 'departs_on' => '2026-12-01', 'returns_on' => '2026-12-06'])
        ->call('save')
        ->assertHasNoErrors();

    $tour = Item::query()->sole();
    withinTenant($tenant, fn (): Media => Media::factory()->for($tour)->featured()->create());

    listingPage($tenant, $staff, ['listing' => $tour->id])
        ->call('openStop')
        ->set(['stop_location' => 'Sapporo', 'stop_country_code' => 'jp', 'stop_starts_on' => '2026-12-02', 'stop_ends_on' => '2026-12-04'])
        ->call('saveStop')
        ->assertHasNoErrors()
        ->call('openOption')
        ->set(['option_name' => 'Standard seat', 'option_price' => '49999.00'])
        ->call('saveOption')
        ->assertHasNoErrors()
        ->call('submit');

    expect([
        $tour->fresh()?->item_status,
        ItineraryStop::query()->sole()->only(['location', 'country_code']),
        Option::query()->sole()->only(['availability_mode', 'price_minor']),
    ])->toBe([ItemStatus::Pending, ['location' => 'Sapporo', 'country_code' => 'JP'], ['availability_mode' => AvailabilityMode::Capacity, 'price_minor' => 4999900]])
        ->and(fn () => app(ListingApprovalAction::class)->approve($staff, $tour))->toThrow(AuthorizationException::class);
});

test('a manager sending their own listing is told it is approved, and to publish it', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();
    $tour = withinTenant($tenant, fn (): Item => readyTour());

    listingPage($tenant, $manager, ['listing' => $tour->id])
        ->call('submit')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $event === 'toast-show' && $params['slots']['text'] === 'Hokkaido Winter Tour is approved. Publish it to put it on sale.');

    expect($tour->fresh()?->item_status)->toBe(ItemStatus::Approved);
});

test('sending a listing saves the details edited since the last save first', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => readyTour());

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->set('name', 'Hokkaido Snow Festival Tour')
        ->call('submit')
        ->assertHasNoErrors();

    expect($tour->fresh()?->only(['name', 'item_status']))->toBe(['name' => 'Hokkaido Snow Festival Tour', 'item_status' => ItemStatus::Pending]);
});

test('a listing whose edited details are invalid is not sent, and the error shows on the field', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => readyTour());

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->set('name', '')
        ->call('submit')
        ->assertHasErrors('name')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $params['dataset']['variant'] === 'danger' && $params['slots']['text'] === 'Not sent. Fix the details marked in red first.');

    expect($tour->fresh()?->only(['name', 'item_status']))->toBe(['name' => 'Hokkaido Winter Tour', 'item_status' => ItemStatus::Draft]);
});

test('the send action says what will happen: sent for approval, or on sale at once when the agency asks for none', function (bool $requiresApproval, string $label, ItemStatus $status) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function () use ($requiresApproval): Item {
        Settings::current()->update(['requires_listing_approval' => $requiresApproval]);

        return readyTour();
    });

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->assertSee($label)
        ->call('submit');

    expect($tour->fresh()?->item_status)->toBe($status);
})->with([
    'approval asked for' => [true, 'Send for approval', ItemStatus::Pending],
    'no approval asked for' => [false, 'Publish now', ItemStatus::Published],
]);

test('an empty listing lists what it still needs, and is not sent', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => draftTour());

    $page = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->assertSeeInOrder(['Ready to send?', 'At least one option on sale', 'A featured image', 'At least one stop on the route'])
        ->assertSeeHtmlInOrder(['href="#listing-options"', 'href="#listing-gallery"', 'href="#listing-itinerary"', 'Finish the items above to send it.'])
        ->call('submit');

    expect($page->errors()->first('readiness'))->toBe('Finish the listing before sending it: at least one option on sale, a featured image, at least one stop on the route.')
        ->and($tour->fresh()?->item_status)->toBe(ItemStatus::Draft);
});

test('a listing short of what sending needs offers Send as a reachable outline with how much is done, in the aside and the phone bar', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function (): Item {
        $tour = draftTour();
        Option::factory()->for($tour)->create();

        return $tour;
    });

    $page = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id]);
    $html = $page->html();

    $page->assertSeeHtml('data-test="send-bar"')
        ->assertSeeInOrder(['Send for approval', '· 2 of 4 done', 'Send for approval', '· 2 of 4 done']);

    expect([substr_count($html, 'aria-disabled="true"'), substr_count($html, "name: 'send-listing'")])->toBe([2, 0]);
});

test('an unready listing\'s Send goes to the section of the first thing it still needs, whose control that meets it is marked', function (bool $hasOption, bool $hasImage, string $section, string $control) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function () use ($hasOption, $hasImage): Item {
        $tour = draftTour();

        if ($hasOption) {
            Option::factory()->for($tour)->create();
        }

        if ($hasImage) {
            Media::factory()->for($tour)->create();
        }

        return $tour;
    });

    $html = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])->html();

    expect(substr_count($html, 'data-goes-to="'.$section.'"'))->toBe(2);
    expect(preg_match($control, $html, $tag))->toBe(1)
        ->and($tag[0])->toContain('data-readiness-control');
})->with([
    'no option on sale' => [false, false, 'listing-options', '/<button[^>]*wire:click="openOption"[^>]*>/'],
    'an empty gallery' => [true, false, 'listing-gallery', '/<input[^>]*type="file"[^>]*>/'],
    'an image not featured yet' => [true, true, 'listing-gallery', '/<button[^>]*wire:click="feature\(\d+\)"[^>]*>/'],
]);

test('once the gallery holds an image, Send goes to featuring it rather than to adding another', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function (): Item {
        $tour = draftTour();
        Option::factory()->for($tour)->create();
        Media::factory()->for($tour)->create();

        return $tour;
    });

    $html = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])->html();

    expect(preg_match('/<input[^>]*type="file"[^>]*>/', $html, $upload))->toBe(1)
        ->and($upload[0])->not->toContain('data-readiness-control');
});

test('a ready listing\'s Send opens the confirmation, in the aside and the phone bar', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => readyTour());

    $html = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->assertDontSee('of 3 done')
        ->html();

    expect([substr_count($html, 'aria-disabled="true"'), substr_count($html, "name: 'send-listing'")])->toBe([0, 2]);
});

test('a listing a manager sent back shows the reason once, above sending, with who sent it back and when', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create(['first_name' => 'Rosa', 'middle_name' => null, 'last_name' => 'Villanueva']);
    $tour = withinTenant($tenant, function () use ($manager): Item {
        $tour = readyTour();
        $tour->forceFill(['item_status' => ItemStatus::Rejected, 'rejection_reason' => 'Add the pickup time.', 'rejected_at' => '2026-12-03 09:00:00', 'approved_by' => $manager->id])->save();

        return $tour;
    });

    $page = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->assertSeeInOrder(['Rosa Villanueva sent it back on Dec 3, 2026', 'Add the pickup time.', 'Ready to send?']);

    expect(substr_count($page->html(), 'Add the pickup time.'))->toBe(1);
});

test('edited details are flagged as unsaved until they are saved', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => draftTour());

    $page = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id]);
    $whenOpened = $page->instance()->hasUnsavedDetails;

    $page->set('meeting_point', 'NAIA Terminal 3');
    $whenEdited = $page->instance()->hasUnsavedDetails;

    $page->call('save')->assertHasNoErrors();

    expect([$whenOpened, $whenEdited, $page->instance()->hasUnsavedDetails])->toBe([false, true, false]);
});

test('the unsaved-changes line watches every detail field in the browser', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => draftTour());

    $html = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])->html();
    preg_match('/wire:show="([^"]*)"[^>]*>\s*Unsaved changes/', $html, $match);
    $expression = html_entity_decode($match[1] ?? '', ENT_QUOTES);

    expect($expression)->toStartWith('$dirty(')->toEndWith(')')
        ->toContain('name')->toContain('description')->toContain('meeting_point');
});

test('an empty table has no header row, and a row\'s buttons name the row for screen readers', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    [$empty, $ready] = withinTenant($tenant, fn (): array => [draftTour(), readyTour()]);

    listingPage($tenant, $staff, ['listing' => $empty->id])
        ->assertSee(['No stops yet.', 'No options yet.'])
        ->assertDontSee('On the map');

    listingPage($tenant, $staff, ['listing' => $ready->id])
        ->assertSee('On the map')
        ->assertSeeHtml(['Edit<span class="sr-only"> Sapporo</span>', 'Remove<span class="sr-only"> Sapporo</span>', 'Turn off<span class="sr-only"> Standard seat</span>']);
});

test('a stop outside the tour\'s dates is refused, under the stop form\'s own field', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => draftTour());

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->call('openStop')
        ->set(['stop_location' => 'Sapporo', 'stop_starts_on' => '2026-11-30'])
        ->call('saveStop')
        ->assertHasErrors(['stop_starts_on' => 'Keep the stop within the tour, Dec 1, 2026 to Dec 6, 2026.']);
});

test('a tour cannot sell by the night, and a price must be a plain amount', function (array $input, string $field, string $message) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => draftTour());

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->call('openOption')
        ->set(['option_name' => 'Standard seat', 'option_price' => '499.00', ...$input])
        ->call('saveOption')
        ->assertHasErrors([$field => $message]);

    expect(Option::query()->count())->toBe(0);
})->with([
    'by the night' => [['option_availability_mode' => AvailabilityMode::Nightly->value, 'option_min_nights' => '1'], 'option_availability_mode', 'Only a hotel sells by the night.'],
    'with a comma' => [['option_price' => '1,000'], 'option_price', 'Enter the price as a number with at most two decimal places, without commas.'],
]);

test('staff add a choice question to the listing, and see it listed with its choices', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => draftTour());

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->call('openQuestion')
        ->set(['question_label' => 'T-shirt size', 'question_type' => BookingQuestionType::Choice->value, 'question_is_required' => true, 'question_choices' => "Small\nLarge"])
        ->call('saveQuestion')
        ->assertHasNoErrors()
        ->assertSee(['T-shirt size', 'Required', 'Small · Large']);

    expect(BookingQuestion::query()->sole()->only(['label', 'is_required', 'choices']))->toBe(['label' => 'T-shirt size', 'is_required' => true, 'choices' => ['Small', 'Large']]);
});

test('a choice question with one choice is refused, under the question form\'s own field', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => draftTour());

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->call('openQuestion')
        ->set(['question_label' => 'T-shirt size', 'question_type' => BookingQuestionType::Choice->value, 'question_choices' => 'Small'])
        ->call('saveQuestion')
        ->assertHasErrors(['question_choices' => 'Give at least two different choices, one per line.']);

    expect(BookingQuestion::query()->count())->toBe(0);
});

test('an image is added to the gallery and featured', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => draftTour());

    $page = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->set('uploads', [UploadedFile::fake()->image('sapporo.jpg', 800, 600)])
        ->call('addUpload', 0)
        ->assertHasNoErrors();

    $media = Media::query()->sole();
    $page->call('feature', $media->id);

    expect($media->fresh()?->featured_for_item_id)->toBe($tour->id);
});

test('several files are added one at a time; one that is refused is named, and does not hold the others back', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => draftTour());

    $page = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->set('uploads', [
            UploadedFile::fake()->image('sapporo.jpg', 800, 600),
            UploadedFile::fake()->create('notes.txt', 1, 'text/plain'),
            UploadedFile::fake()->image('otaru.png', 800, 600),
        ])
        ->call('addUpload', 0)
        ->call('addUpload', 1)
        ->call('addUpload', 2);

    expect($page->errors()->first('uploads'))->toStartWith('notes.txt: ')
        ->and(Media::query()->orderBy('sort_order')->pluck('file_name')->all())->toBe(['sapporo.jpg', 'otaru.png']);
});

test('adding several files says how it went once, after the last one, and each file is stored once', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => draftTour());

    $page = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->set('uploads', [
            UploadedFile::fake()->image('sapporo.jpg', 800, 600),
            UploadedFile::fake()->image('otaru.png', 800, 600),
            UploadedFile::fake()->image('hakodate.webp', 800, 600),
        ])
        ->call('addUpload', 0)
        ->call('addUpload', 1)
        ->call('addUpload', 1)
        ->assertNotDispatched('toast-show');

    $page->call('addUpload', 2)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $event === 'toast-show' && $params['slots']['text'] === '3 files added to the gallery.')
        ->assertSet('uploads', []);

    expect(Media::query()->orderBy('sort_order')->pluck('file_name')->all())->toBe(['sapporo.jpg', 'otaru.png', 'hakodate.webp']);
});

test('the gallery tells the writer what it still needs: a first image to feature, or which one to feature', function (int $images, bool $featured, string $says, string $doesNotSay) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function () use ($images, $featured): Item {
        $tour = draftTour();
        Media::factory()->count($images)->for($tour)->create();

        if ($featured) {
            Media::factory()->for($tour)->featured()->create();
        }

        return $tour;
    });

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->assertSee($says)
        ->assertDontSee($doesNotSay);
})->with([
    'an empty gallery' => [0, false, 'Add a featured image', 'Feature one of the images'],
    'images, none featured' => [2, false, 'Feature one of the images', 'Add a featured image'],
    'a featured image' => [1, true, 'Drop more files here', 'Feature one of the images'],
]);

test('a visa\'s page asks for no picture, and says one is optional', function (int $images, string $says) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $visa = withinTenant($tenant, function () use ($images): Item {
        $visa = Item::factory()->visa()->create();
        VisaProfile::factory()->for($visa)->create();
        Media::factory()->count($images)->for($visa)->create();

        return $visa;
    });

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $visa->id])
        ->assertSee(['At least one option on sale', $says])
        ->assertDontSee(['A featured image', 'cannot be sent without it']);
})->with([
    'an empty gallery' => [0, 'A visa needs no picture.'],
    'images, none featured' => [1, 'Feature one of the images if you want it to lead the listing in the app.'],
]);

test('a featured image leads the aside, above sending', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function (): Item {
        $tour = draftTour();
        Media::factory()->for($tour)->featured()->create();

        return $tour;
    });

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->assertSeeHtmlInOrder(['data-test="listing-featured-image"', 'Ready to send?']);
});

test('with no image featured, the aside shows none', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function (): Item {
        $tour = draftTour();
        Media::factory()->for($tour)->create();

        return $tour;
    });

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->assertDontSeeHtml('data-test="listing-featured-image"');
});

test('featuring another image offers to undo it, which features the one before again', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    [$tour, $before, $after] = withinTenant($tenant, function (): array {
        $tour = draftTour();

        return [$tour, Media::factory()->for($tour)->featured()->create(), Media::factory()->for($tour)->create()];
    });

    $page = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->call('feature', $after->id)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $params['action']['params'] === ['id' => $before->id]);
    $featuredAfter = $tour->featuredMedia()->value('id');

    $page->dispatch('listing-media-featured', id: $before->id);

    expect([$featuredAfter, $tour->featuredMedia()->value('id')])->toBe([$after->id, $before->id]);
});

test('staff describe a photo, and the description is its alt text; cleared, the photo is named by its place', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    [$tour, $photo] = withinTenant($tenant, function (): array {
        $tour = draftTour();
        Media::factory()->for($tour)->featured()->create();

        return [$tour, Media::factory()->for($tour)->create(['sort_order' => 2])];
    });

    $page = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->call('describeMedia', $photo->id)
        ->set('media_description', '  Snow lanterns along the Otaru canal  ')
        ->call('saveDescription')
        ->assertHasNoErrors()
        ->assertSeeHtml('alt="Snow lanterns along the Otaru canal"');
    $described = $photo->fresh()?->description;

    $page->call('describeMedia', $photo->id)
        ->set('media_description', ' ')
        ->call('saveDescription')
        ->assertSeeHtml('alt="Hokkaido Winter Tour, photo 2"');

    expect([$described, $photo->fresh()?->description])->toBe(['Snow lanterns along the Otaru canal', null]);
});

test('a photo description over 255 characters is refused', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    [$tour, $photo] = withinTenant($tenant, function (): array {
        $tour = draftTour();

        return [$tour, Media::factory()->for($tour)->create()];
    });

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->call('describeMedia', $photo->id)
        ->set('media_description', str_repeat('a', 256))
        ->call('saveDescription')
        ->assertHasErrors(['media_description' => 'Keep the description to 255 characters.']);

    expect($photo->fresh()?->description)->toBeNull();
});

test('only the listing\'s own photos are described, and only while it can be changed', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    [$tour, $elsewhere, $pending] = withinTenant($tenant, function (): array {
        $pending = Item::factory()->pending()->create();
        TourProfile::factory()->for($pending)->create();

        return [draftTour(), Media::factory()->for(draftTour())->create(), Media::factory()->for($pending)->create()];
    });

    listingPage($tenant, $staff, ['listing' => $tour->id])
        ->call('describeMedia', $elsewhere->id)
        ->assertNotFound();

    listingPage($tenant, $staff, ['listing' => $pending->item_id])
        ->call('describeMedia', $pending->id)
        ->assertForbidden();
});

test('staff move a stop earlier or later on the route; the first goes no earlier', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    [$tour, $otaru] = withinTenant($tenant, function (): array {
        $tour = readyTour();
        $removed = ItineraryStop::factory()->for($tour)->create(['location' => 'Hakodate', 'sequence' => 2]);
        $removed->delete();
        $otaru = ItineraryStop::factory()->for($tour)->create(['location' => 'Otaru', 'sequence' => 3]);
        ItineraryStop::factory()->for($tour)->create(['location' => 'Niseko', 'sequence' => 4]);

        return [$tour, $otaru];
    });
    $route = fn (): array => $tour->itineraryStops()->pluck('location')->all();

    $page = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->call('moveStop', $otaru->id, -1);
    $afterEarlier = $route();

    $page->call('moveStop', $otaru->id, -1);
    $atTheStart = $route();

    $page->call('moveStop', $otaru->id, 1)
        ->assertSeeInOrder(['1. Sapporo', '2. Otaru', '3. Niseko']);

    expect([$afterEarlier, $atTheStart, $route()])->toBe([
        ['Otaru', 'Sapporo', 'Niseko'],
        ['Otaru', 'Sapporo', 'Niseko'],
        ['Sapporo', 'Otaru', 'Niseko'],
    ]);
});

test('staff move a gallery file earlier or later; the featured image stays featured', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    [$tour, $featured, $second] = withinTenant($tenant, function (): array {
        $tour = draftTour();
        $featured = Media::factory()->for($tour)->featured()->create(['file_name' => 'sapporo.jpg']);
        $second = Media::factory()->for($tour)->create(['file_name' => 'otaru.jpg']);
        Media::factory()->for($tour)->create(['file_name' => 'niseko.jpg']);

        return [$tour, $featured, $second];
    });

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->call('moveMedia', $second->id, -1)
        ->call('moveMedia', $featured->id, 1)
        ->assertSeeInOrder(['otaru.jpg', 'niseko.jpg', 'sapporo.jpg']);

    expect([$tour->media()->pluck('file_name')->all(), $tour->featuredMedia()->value('id')])
        ->toBe([['otaru.jpg', 'niseko.jpg', 'sapporo.jpg'], $featured->id]);
});

test('a waiting listing\'s stops and gallery are not reordered', function (string $method, Closure $target) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function (): Item {
        $tour = readyTour();
        ItineraryStop::factory()->for($tour)->create(['location' => 'Otaru', 'sequence' => 5]);
        Media::factory()->for($tour)->create();
        $tour->forceFill(['item_status' => ItemStatus::Pending])->save();

        return $tour;
    });

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->call($method, withinTenant($tenant, fn (): int => $target($tour)), -1)
        ->assertForbidden();
})->with([
    'a stop' => ['moveStop', fn (Item $tour): int => $tour->itineraryStops()->where('location', 'Otaru')->value('id')],
    'a file' => ['moveMedia', fn (Item $tour): int => $tour->media()->whereNull('featured_for_item_id')->value('id')],
]);

test('turning an option off offers to undo it, which turns it back on', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => readyTour());
    $option = withinTenant($tenant, fn (): Option => Option::query()->sole());

    $page = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->call('setOptionActive', $option->id, false)
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $params['action']['params'] === ['id' => $option->id, 'active' => true]);
    $offAfterTurningOff = ! $option->fresh()?->is_active;

    $page->dispatch('listing-option-set', id: $option->id, active: true);

    expect([$offAfterTurningOff, $option->fresh()?->is_active])->toBe([true, true]);
});

test('removing a stop or a question asks first, then removes it', function (string $kind, Closure $makeTarget, string $heading) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => readyTour());
    $target = withinTenant($tenant, fn () => $makeTarget($tour));

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->call('confirmRemoval', $kind, $target->id)
        ->assertSee($heading)
        ->call('remove')
        ->assertDontSee($heading);

    expect($target->fresh()?->trashed())->toBeTrue();
})->with([
    'a stop' => ['stop', fn (Item $tour): ItineraryStop => $tour->itineraryStops()->sole(), 'Remove Sapporo from the tour?'],
    'a question' => ['question', fn (Item $tour): BookingQuestion => BookingQuestion::factory()->for($tour)->create(['label' => 'Passport number']), 'Stop asking “Passport number”?'],
]);

test('removing a gallery file asks first, then deletes it for good, from the disk too, and the audit log keeps the record', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => draftTour());

    $page = listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->set('uploads', [UploadedFile::fake()->image('sapporo.jpg', 800, 600)])
        ->call('addUpload', 0);
    $media = Media::query()->sole();
    $page->call('feature', $media->id);
    $storedBefore = Storage::disk(Media::DISK)->exists($media->path);

    $page->call('confirmRemoval', 'media', $media->id)
        ->assertSee(['Remove sapporo.jpg from the gallery?', 'The file is deleted for good, and the listing has no featured image until you feature another.'])
        ->call('remove');

    expect(Media::withTrashed()->whereKey($media->id)->exists())->toBeFalse();
    expect([$storedBefore, Storage::disk(Media::DISK)->exists($media->path)])->toBe([true, false]);
    expect(AuditEvent::query()->where('action', AuditAction::MediaDeleted)->sole()->description)->toBe('sapporo.jpg removed from Hokkaido Winter Tour.');
});

test('a removal is only for the listing\'s own stops, questions and files', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    [$tour, $elsewhere] = withinTenant($tenant, fn (): array => [draftTour(), readyTour()->itineraryStops()->sole()]);

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->call('confirmRemoval', 'stop', $elsewhere->id)
        ->assertNotFound();

    expect($elsewhere->fresh()?->trashed())->toBeFalse();
});

test('a listing waiting for approval cannot be changed from its page, and tells the manager it waits for them', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $pending = withinTenant($tenant, fn (): Item => Item::factory()->pending()->create(['name' => 'Before', 'submitted_at' => '2026-12-04 10:00:00']));
    withinTenant($tenant, fn () => TourProfile::factory()->for($pending)->create());

    listingPage($tenant, User::factory()->role(Role::Manager)->for($tenant)->create(), ['listing' => $pending->id])
        ->assertSeeInOrder(['Waiting for your decision', 'Sent on Dec 4, 2026.'])
        ->assertDontSee('Save details')
        ->set('name', 'After')
        ->call('save')
        ->assertForbidden();

    expect($pending->fresh()?->name)->toBe('Before');
});

test('a manager approves a waiting listing on its page, then publishes it', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();
    $tour = withinTenant($tenant, function (): Item {
        $tour = readyTour();
        $tour->forceFill(['item_status' => ItemStatus::Pending])->save();

        return $tour;
    });

    $page = listingPage($tenant, $manager, ['listing' => $tour->id])
        ->call('approve')
        ->assertSee('Approved, not on sale yet');
    $approved = [$tour->fresh()?->item_status, $tour->fresh()?->approved_by];

    $page->call('publish')->assertSee('On sale in the app');

    expect([...$approved, $tour->fresh()?->item_status])->toBe([ItemStatus::Approved, $manager->id, ItemStatus::Published]);
});

test('a manager approves a waiting listing and puts it on sale in one step from its page', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function (): Item {
        $tour = readyTour();
        $tour->forceFill(['item_status' => ItemStatus::Pending])->save();

        return $tour;
    });

    listingPage($tenant, User::factory()->role(Role::Manager)->for($tenant)->create(), ['listing' => $tour->id])
        ->assertSee('Approve & publish…')
        ->call('approveAndPublish')
        ->assertSee('On sale in the app')
        ->assertDispatched('toast-show', fn (string $event, array $params): bool => $params['slots']['text'] === 'Hokkaido Winter Tour is approved and on sale.');

    expect($tour->fresh()?->item_status)->toBe(ItemStatus::Published);
});

test('a manager is offered the listing waiting longest for a decision, never the one they have open', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();
    [$open, $oldest] = withinTenant($tenant, function (): array {
        $open = readyTour();
        $open->forceFill(['item_status' => ItemStatus::Pending, 'submitted_at' => '2026-11-10 09:00:00'])->save();
        $oldest = Item::factory()->pending()->create(['name' => 'Apo Island Snorkel', 'submitted_at' => '2026-11-01 09:00:00']);
        Item::factory()->pending()->create(['name' => 'Bohol Day Tour', 'submitted_at' => '2026-11-12 09:00:00']);

        return [$open, $oldest];
    });

    listingPage($tenant, $manager, ['listing' => $open->id])
        ->assertSee('Next waiting for a decision: Apo Island Snorkel');

    listingPage($tenant, $manager, ['listing' => $oldest->id])
        ->assertSee('Next waiting for a decision: Hokkaido Winter Tour');
});

test('no next listing is offered to staff, on a draft, or when nothing else waits', function (Role $role, ItemStatus $status, bool $othersWait) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function () use ($status, $othersWait): Item {
        $tour = readyTour();
        $tour->forceFill(['item_status' => $status])->save();

        if ($othersWait) {
            Item::factory()->pending()->create(['name' => 'Apo Island Snorkel']);
        }

        return $tour;
    });

    listingPage($tenant, User::factory()->role($role)->for($tenant)->create(), ['listing' => $tour->id])
        ->assertDontSeeHtml('data-test="next-waiting"');
})->with([
    'to staff' => [Role::Staff, ItemStatus::Pending, true],
    'to a manager on a draft' => [Role::Manager, ItemStatus::Draft, true],
    'when nothing else waits' => [Role::Manager, ItemStatus::Approved, false],
]);

test('a tour that has already left offers its manager no approving or publishing, only sending it back', function (ItemStatus $status, string $says, string $hidden) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function () use ($status): Item {
        $tour = readyTour();
        $tour->tourProfile()->update(['departs_on' => '2026-11-10', 'returns_on' => '2026-11-10']);
        $tour->forceFill(['item_status' => $status])->save();

        return $tour;
    });

    listingPage($tenant, User::factory()->role(Role::Manager)->for($tenant)->create(), ['listing' => $tour->id])
        ->assertSee($says)
        ->assertDontSeeHtml($hidden)
        ->assertSeeHtml('wire:click="confirmReject"')
        ->assertDontSee('Approve & publish…')
        ->call('approve')
        ->call('publish')
        ->call('approveAndPublish');

    expect($tour->fresh()?->item_status)->toBe($status);
})->with([
    'waiting for a decision' => [ItemStatus::Pending, 'It departed on Nov 10, 2026, so it cannot be approved as it is. Send it back so its writer can change the dates.', 'wire:click="approve"'],
    'approved' => [ItemStatus::Approved, 'It departed on Nov 10, 2026, so it cannot go on sale. Send it back so its writer can change the dates.', "name: 'publish-listing'"],
]);

test('a tour still on sale after it left is flagged, with taking it off sale offered first', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function (): Item {
        $tour = readyTour();
        $tour->tourProfile()->update(['departs_on' => '2026-11-10', 'returns_on' => '2026-11-10']);
        $tour->forceFill(['item_status' => ItemStatus::Published])->save();

        return $tour;
    });

    listingPage($tenant, User::factory()->role(Role::Manager)->for($tenant)->create(), ['listing' => $tour->id])
        ->assertSee(['Still on sale, but already departed', 'It departed on Nov 10, 2026. Take it off sale so no one books a trip that has left'])
        ->call('unpublish');

    expect($tour->fresh()?->item_status)->toBe(ItemStatus::Approved);
});

test('a draft whose departure has passed lists a new date as still needed, and says so by the field', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function (): Item {
        $tour = readyTour();
        $tour->tourProfile()->update(['departs_on' => '2026-11-10', 'returns_on' => '2026-11-10']);

        return $tour;
    });

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->assertSeeHtml(['href="#listing-details"', 'data-goes-to="listing-details"'])
        ->assertSee(['Departs today or later', '· 3 of 4 done', 'This day has passed. Pick one still ahead, then save.'])
        ->set(['departs_on' => '2026-12-01', 'returns_on' => '2026-12-06'])
        ->call('save')
        ->assertDontSee('This day has passed.')
        ->call('submit');

    expect($tour->fresh()?->item_status)->toBe(ItemStatus::Pending);
});

test('a manager sends a waiting listing back from its page with what to change, and the writer can edit it again', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function (): Item {
        $tour = readyTour();
        $tour->forceFill(['item_status' => ItemStatus::Pending])->save();

        return $tour;
    });

    listingPage($tenant, User::factory()->role(Role::Manager)->for($tenant)->create(), ['listing' => $tour->id])
        ->assertSee(['Send back…', 'Send Hokkaido Winter Tour back?'])
        ->assertDontSeeText('Reject')
        ->call('confirmReject')
        ->set('rejection_reason', ' ')
        ->call('reject')
        ->assertHasErrors(['rejection_reason' => 'Tell the writer what to change.'])
        ->set('rejection_reason', 'Add the ferry to Otaru.')
        ->call('reject')
        ->assertHasNoErrors()
        ->assertSee(['Sent back', 'Add the ferry to Otaru.', 'Save details'])
        ->assertDontSeeText('Rejected');

    expect($tour->fresh()?->only(['item_status', 'rejection_reason']))->toBe(['item_status' => ItemStatus::Rejected, 'rejection_reason' => 'Add the ferry to Otaru.']);
});

test('the writer takes a waiting listing back to change it: it is a draft again, and the record says so', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $writer = User::factory()->role(Role::Staff)->for($tenant)->create();
    $tour = withinTenant($tenant, function () use ($writer): Item {
        $tour = readyTour();
        $tour->forceFill(['created_by' => $writer->id])->save();
        app(ListingApprovalAction::class)->submit($writer, $tour);

        return $tour;
    });

    listingPage($tenant, $writer, ['listing' => $tour->id])
        ->assertSee('Take back to change')
        ->call('recall')
        ->assertSee(['Save details', 'Taken back to change']);

    expect($tour->fresh()?->only(['item_status', 'submitted_at']))->toBe(['item_status' => ItemStatus::Draft, 'submitted_at' => null])
        ->and(AuditEvent::query()->where('action', AuditAction::ItemRecalled)->sole()->actor_id)->toBe($writer->id);
});

test('only the writer takes a listing back, and only while it waits', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $writer = User::factory()->role(Role::Staff)->for($tenant)->create();
    [$pending, $approved] = withinTenant($tenant, function () use ($writer): array {
        $pending = readyTour();
        $approved = readyTour();
        $pending->forceFill(['created_by' => $writer->id, 'item_status' => ItemStatus::Pending])->save();
        $approved->forceFill(['created_by' => $writer->id, 'item_status' => ItemStatus::Approved])->save();

        return [$pending, $approved];
    });

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $pending->id])
        ->assertDontSee('Take back to change')
        ->call('recall')
        ->assertForbidden();

    listingPage($tenant, $writer, ['listing' => $approved->id])
        ->assertDontSee('Take back to change')
        ->call('recall')
        ->assertHasErrors(['status']);

    expect([$pending->fresh()?->item_status, $approved->fresh()?->item_status])->toBe([ItemStatus::Pending, ItemStatus::Approved]);
});

test('staff cannot approve, send back or publish from a listing\'s page', function (ItemStatus $status, string $method) {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function () use ($status): Item {
        $tour = readyTour();
        $tour->forceFill(['item_status' => $status])->save();

        return $tour;
    });

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->assertDontSeeHtml(['wire:click="approve"', 'wire:click="confirmReject"', 'publish-listing'])
        ->set('rejection_reason', 'Add the ferry to Otaru.')
        ->call($method)
        ->assertForbidden();

    expect($tour->fresh()?->item_status)->toBe($status);
})->with([
    'approve' => [ItemStatus::Pending, 'approve'],
    'send back' => [ItemStatus::Pending, 'reject'],
    'publish' => [ItemStatus::Approved, 'publish'],
]);

test('a listing\'s record lists its way through approval in order, with who took each step', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();
    $tour = withinTenant($tenant, function () use ($staff, $manager): Item {
        $tour = readyTour();
        $workflow = app(ListingApprovalAction::class);
        $workflow->submit($staff, $tour);
        $workflow->reject($manager, $tour, ['rejection_reason' => 'Add the ferry to Otaru.']);
        $workflow->submit($staff, $tour);
        $workflow->approve($manager, $tour);

        return $tour;
    });

    listingPage($tenant, $staff, ['listing' => $tour->id])
        ->assertSeeInOrder(['Record', 'Sent for approval', "by {$staff->full_name}", 'Sent back', "by {$manager->full_name}", 'Sent for approval', "by {$staff->full_name}", 'Approved', "by {$manager->full_name}"]);
});

test('a listing\'s record follows when each step happened, not the order they were written down', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $tour = withinTenant($tenant, function () use ($staff): Item {
        $tour = readyTour();
        app(ListingApprovalAction::class)->submit($staff, $tour);
        DB::table('audit_events')->insert([
            'actor_id' => $staff->id,
            'actor_role' => Role::Staff->value,
            'action' => AuditAction::ItemCreated->value,
            'subject_type' => $tour->getMorphClass(),
            'subject_id' => $tour->id,
            'created_at' => '2026-11-01 08:00:00',
        ]);

        return $tour;
    });

    listingPage($tenant, $staff, ['listing' => $tour->id])
        ->assertSeeInOrder(['Record', 'Nov 1, 2026', 'Written', 'Nov 15, 2026', 'Sent for approval']);
});

test('steps on the same day in a listing\'s record show the time, on the agency\'s clock', function () {
    // 20:00 on 15 November in UTC is 04:00 on the 16th in Manila.
    travelTo('2026-11-15 20:00:00');
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $manager = User::factory()->role(Role::Manager)->for($tenant)->create();
    $tour = withinTenant($tenant, function () use ($staff, $manager): Item {
        Settings::current()->update(['timezone' => 'Asia/Manila']);
        $tour = readyTour();
        DB::table('audit_events')->insert([
            'actor_id' => $staff->id,
            'actor_role' => Role::Staff->value,
            'action' => AuditAction::ItemCreated->value,
            'subject_type' => $tour->getMorphClass(),
            'subject_id' => $tour->id,
            'created_at' => '2026-11-01 08:00:00',
        ]);
        $workflow = app(ListingApprovalAction::class);
        $workflow->submit($staff, $tour);
        $workflow->reject($manager, $tour, ['rejection_reason' => 'Add the ferry to Otaru.']);

        return $tour;
    });

    listingPage($tenant, $staff, ['listing' => $tour->id])
        ->assertSeeInOrder(['Record', 'Nov 1, 2026', 'Written', 'Nov 16, 2026, 4:00 AM', 'Sent for approval', 'Nov 16, 2026, 4:00 AM', 'Sent back'])
        ->assertDontSee('Nov 1, 2026,');
});

test('a listing on sale reads as a summary, and tells staff who can change it and how', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, function (): Item {
        $tour = readyTour();
        $tour->forceFill(['item_status' => ItemStatus::Published])->save();
        $tour->tourProfile()->update(['meeting_point' => 'NAIA Terminal 3']);

        return $tour;
    });

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->assertSeeInOrder(['On sale in the app', 'ask a manager to take it off sale', 'Meeting point', 'NAIA Terminal 3'])
        ->assertDontSee(['Save details', 'Take off sale']);
});

test('a manager takes a listing off sale from its page; staff cannot', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => Item::factory()->published()->create());
    withinTenant($tenant, fn () => TourProfile::factory()->for($tour)->create());

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->call('unpublish')
        ->assertForbidden();

    listingPage($tenant, User::factory()->role(Role::Manager)->for($tenant)->create(), ['listing' => $tour->id])
        ->call('unpublish')
        ->assertSee('Approved, not on sale yet');

    expect($tour->fresh()?->item_status)->toBe(ItemStatus::Approved);
});

test('without Catalog in its plan an agency cannot start a listing', function () {
    $tenant = tenantOnDomain(tier: null);

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['type' => ItemType::Tour->value])
        ->assertForbidden();
});

test('staff delete a published listing from its page: it leaves the catalog, and the delete is audited', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $staff = User::factory()->role(Role::Staff)->for($tenant)->create();
    $tour = withinTenant($tenant, function (): Item {
        $tour = draftTour();
        $tour->forceFill(['item_status' => ItemStatus::Published])->save();

        return $tour;
    });

    listingPage($tenant, $staff, ['listing' => $tour->id])
        ->assertSeeHtml('aria-label="More for Hokkaido Winter Tour"')
        ->assertSee(['Delete listing', 'It is on sale in the app now.'])
        ->set('delete_reason', 'The season has ended.')
        ->call('deleteListing')
        ->assertRedirect(route('tenant.catalog'));

    $deleted = Item::withTrashed()->findOrFail($tour->id);
    $audit = AuditEvent::query()->where('action', AuditAction::ItemDeleted)->sole();

    expect([$deleted->trashed(), $deleted->deleted_by, $audit->actor_id, $audit->description])
        ->toBe([true, $staff->id, $staff->id, 'The season has ended.']);
});

test('a listing is not deleted without a reason', function () {
    $tenant = tenantOnDomain(tier: PlanTier::Basic);
    $tour = withinTenant($tenant, fn (): Item => draftTour());

    listingPage($tenant, User::factory()->role(Role::Staff)->for($tenant)->create(), ['listing' => $tour->id])
        ->set('delete_reason', ' ')
        ->call('deleteListing')
        ->assertHasErrors(['delete_reason' => 'Say why this is being deleted. The reason is kept in the audit log.'])
        ->assertNoRedirect();

    expect($tour->fresh()?->trashed())->toBeFalse();
});
