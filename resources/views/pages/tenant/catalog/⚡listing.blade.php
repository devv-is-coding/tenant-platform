<?php

use App\Actions\Catalog\DeleteItemMediaAction;
use App\Actions\Catalog\DeleteListingAction;
use App\Actions\Catalog\ListingApprovalAction;
use App\Actions\Catalog\SaveBookingQuestionAction;
use App\Actions\Catalog\SaveItineraryStopAction;
use App\Actions\Catalog\SaveListingAction;
use App\Actions\Catalog\SaveOptionAction;
use App\Actions\Catalog\StoreItemMediaAction;
use App\Concerns\RecordsAuditEvents;
use App\Enums\AuditAction;
use App\Enums\AvailabilityMode;
use App\Enums\BookingQuestionType;
use App\Enums\ItemStatus;
use App\Enums\ItemType;
use App\Enums\MediaType;
use App\Enums\PlanFeature;
use App\Models\AuditEvent;
use App\Models\BookingQuestion;
use App\Models\Item;
use App\Models\ItineraryStop;
use App\Models\Media;
use App\Models\Option;
use App\Models\Settings;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Catalog\ListingReadiness;
use Carbon\CarbonInterface;
use Flux\Flux;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/*
| One listing (TS-1): its details and its type's profile, a tour's stops,
| the options customers book, the questions the guest is asked when booking
| (CP-10), and its gallery; then send it for approval. A manager approves,
| rejects, publishes or takes it off sale here too (UX-7), as from Listing
| approvals. A new listing is written here too, by type, and opens on its
| own page once saved.
|
| Everything is changed only while the listing is a draft or was rejected
| (ItemPolicy::update); the actions check again and record each change.
| Any member of staff deletes it whatever its status (CP-5), after a
| confirmation, and is taken back to the catalog. Each action authorizes
| again, because Livewire's update requests do not re-run the route's
| middleware. The stop, option and question forms prefix their fields, so
| their errors do not land on the listing's own name and description.
*/
new #[Title('Listing')] class extends Component {
    use RecordsAuditEvents, WithFileUploads;

    /**
     * The listing's id, or null while a new one is written.
     */
    #[Locked]
    public ?int $listing_id = null;

    /**
     * The type of a new listing, an ItemType value, from the query string.
     */
    #[Url]
    public int $type = 1;

    public string $name = '';

    public string $description = '';

    public string $max_adults = '';

    public string $max_kids = '0';

    public string $baggage_allowance_kg = '';

    public string $meeting_point = '';

    public string $inclusions = '';

    public string $departs_on = '';

    public string $returns_on = '';

    public string $processing_days_min = '';

    public string $processing_days_max = '';

    public string $validity_days = '';

    public string $requirements = '';

    public string $amenities = '';

    public string $check_in_time = '';

    public string $check_out_time = '';

    /**
     * The stop the stop form is open for, or null for a new one.
     */
    #[Locked]
    public ?int $stop_id = null;

    public string $stop_location = '';

    public string $stop_country_code = '';

    public string $stop_starts_on = '';

    public string $stop_ends_on = '';

    /**
     * The option the option form is open for, or null for a new one.
     */
    #[Locked]
    public ?int $option_id = null;

    public string $option_name = '';

    public string $option_description = '';

    public int $option_availability_mode = 1;

    public string $option_price = '';

    public string $option_min_nights = '';

    public string $option_max_nights = '';

    /**
     * The booking question the question form is open for, or null for a new
     * one.
     */
    #[Locked]
    public ?int $question_id = null;

    public string $question_label = '';

    public int $question_type = 1;

    public bool $question_is_required = false;

    public string $question_choices = '';

    /**
     * Why the listing is being deleted, kept in the audit log.
     */
    public string $delete_reason = '';

    /**
     * What a manager sending the listing back asks its writer to change.
     */
    public string $rejection_reason = '';

    /**
     * The files chosen for the gallery. Once they have all arrived, the page
     * adds them one at a time with addUpload(), so it can count them in.
     *
     * @var array<int, TemporaryUploadedFile|null>
     */
    public array $uploads = [];

    /**
     * How adding the chosen files is going: how many were added, and each
     * refused one with its reason. Said once the last file is through.
     *
     * @var array{added: int, refused: list<string>}
     */
    public array $uploadOutcome = ['added' => 0, 'refused' => []];

    /**
     * What the removal confirmation is open for: a stop, a question or a
     * gallery file, and its id. Set only by confirmRemoval(), never by the
     * browser.
     */
    #[Locked]
    public ?string $removing = null;

    #[Locked]
    public ?int $removing_id = null;

    /**
     * The gallery image the description form is open for.
     */
    #[Locked]
    public ?int $describing_id = null;

    /**
     * What the image shows, read aloud to a screen reader as its alt text.
     */
    public string $media_description = '';

    /**
     * Mount the component: a new listing of the type in the query string, or
     * the agency's listing with this id.
     */
    public function mount(?int $listing = null): void
    {
        if ($listing === null) {
            $this->authorize('create', Item::class);
            $this->type = (ItemType::tryFrom($this->type) ?? ItemType::Tour)->value;

            if ($this->itemType === ItemType::Hotel) {
                $settings = Settings::current();
                $this->check_in_time = substr($settings->default_check_in_time, 0, 5);
                $this->check_out_time = substr($settings->default_check_out_time, 0, 5);
            }

            return;
        }

        $this->authorize('viewAny', Item::class);
        $item = Item::query()->findOrFail($listing);
        $this->listing_id = $item->id;
        $this->type = $item->item_type->value;
        $this->fillDetails($item);
    }

    /**
     * Save the listing's details: write a new one, or change this one.
     */
    public function save(SaveListingAction $listings): void
    {
        $input = $this->only(array_keys($listings->rules($this->itemType)));
        $this->resetErrorBag();

        if ($this->listing_id === null) {
            $item = $listings->create(Auth::user(), $this->itemType, $input);

            Flux::toast(variant: 'success', text: __(':item saved as a draft. Add its options, then send it for approval.', ['item' => $item->name]));
            $this->redirectRoute('tenant.catalog.show', $item->id, navigate: true);

            return;
        }

        $item = $listings->update(Auth::user(), $this->current(), $input);

        unset($this->listing);
        $this->fillDetails($this->current());
        Flux::toast(variant: 'success', text: __(':item saved.', ['item' => $item->name]));
    }

    /**
     * Send the listing for approval, or publish it when the agency asks for
     * none. A manager's own listing is approved as it is sent.
     *
     * The details on screen are saved first, so what is sent is what the
     * writer sees; invalid details close the confirmation and send nothing,
     * leaving the errors on their fields.
     */
    public function submit(SaveListingAction $listings, ListingApprovalAction $workflow): void
    {
        $this->resetErrorBag();

        try {
            $listings->update(Auth::user(), $this->current(), $this->only(array_keys($listings->rules($this->itemType))));
        } catch (ValidationException $invalid) {
            Flux::modal('send-listing')->close();
            Flux::toast(variant: 'danger', text: __('Not sent. Fix the details marked in red first.'));
            $this->js(<<<'JS'
                const error = [...document.querySelectorAll('#listing-details [data-flux-error]')].find((element) => element.textContent.trim() !== '');
                const field = error?.closest('[data-flux-field]') ?? error;
                field?.scrollIntoView({ block: 'center', behavior: 'smooth' });
                field?.querySelector('input, textarea, select')?.focus({ preventScroll: true });
            JS);

            throw $invalid;
        }

        unset($this->listing);
        $this->fillDetails($this->current());

        try {
            $item = $workflow->submit(Auth::user(), $this->current());
        } catch (ValidationException $refused) {
            Flux::modal('send-listing')->close();
            Flux::toast(variant: 'danger', text: __('Not sent. :reason', ['reason' => collect($refused->errors())->flatten()->first()]));

            throw $refused;
        }

        unset($this->listing, $this->readiness);
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: match ($item->item_status) {
            ItemStatus::Published => __(':item is on sale.', ['item' => $item->name]),
            ItemStatus::Approved => __(':item is approved. Publish it to put it on sale.', ['item' => $item->name]),
            default => __(':item was sent for approval.', ['item' => $item->name]),
        });
    }

    /**
     * Take the waiting listing back to a draft, as its writer, to change it
     * before a manager decides.
     */
    public function recall(ListingApprovalAction $workflow): void
    {
        $item = $workflow->recall(Auth::user(), $this->current());

        unset($this->listing);
        $this->fillDetails($this->current());
        Flux::toast(variant: 'success', text: __(':item is a draft again. Send it once it is ready.', ['item' => $item->name]));
    }

    /**
     * Approve the waiting listing, as a manager. It stays off sale until it
     * is published.
     */
    public function approve(ListingApprovalAction $workflow): void
    {
        $item = $workflow->approve(Auth::user(), $this->current());

        unset($this->listing);
        Flux::toast(variant: 'success', text: __(':item approved. Publish it to put it on sale.', ['item' => $item->name]));
    }

    /**
     * Approve the waiting listing and put it on sale at once, as a manager
     * who would otherwise approve it and then publish it (UX-8).
     */
    public function approveAndPublish(ListingApprovalAction $workflow): void
    {
        $item = $workflow->approveAndPublish(Auth::user(), $this->current());

        unset($this->listing);
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: __(':item is approved and on sale.', ['item' => $item->name]));
    }

    /**
     * Open the form for sending the listing back to its writer.
     */
    public function confirmReject(): void
    {
        $this->authorize('decide', $this->current());

        $this->resetErrorBag();
        $this->reset('rejection_reason');

        Flux::modal('reject-listing')->show();
    }

    /**
     * Send the waiting or approved listing back to its writer, with what to
     * change. It can be edited again.
     */
    public function reject(ListingApprovalAction $workflow): void
    {
        $this->resetErrorBag();
        $item = $workflow->reject(Auth::user(), $this->current(), $this->only('rejection_reason'));

        $this->reset('rejection_reason');
        unset($this->listing, $this->rejectedBy);
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: __(':item was sent back to its writer.', ['item' => $item->name]));
    }

    /**
     * Put the approved listing on sale.
     */
    public function publish(ListingApprovalAction $workflow): void
    {
        $item = $workflow->publish(Auth::user(), $this->current());

        unset($this->listing);
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: __(':item is on sale.', ['item' => $item->name]));
    }

    /**
     * Take the listing off sale, back to approved, so a manager can send it
     * back to be changed. Bookings already made on it stand.
     */
    public function unpublish(ListingApprovalAction $workflow): void
    {
        $item = $workflow->unpublish(Auth::user(), $this->current());

        unset($this->listing);
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: __(':item is off sale. To change it, send it back to its writer.', ['item' => $item->name]));
    }

    /**
     * Delete the listing with the reason given, then go back to the catalog.
     */
    public function deleteListing(DeleteListingAction $deleteListing): void
    {
        $item = $this->current();
        $deleteListing->handle(Auth::user(), $item, $this->only('delete_reason'));

        $this->reset('delete_reason');

        Flux::toast(variant: 'success', text: __(':item deleted.', ['item' => $item->name]));
        $this->redirectRoute('tenant.catalog', navigate: true);
    }

    /**
     * Open the stop form, empty for a new stop or filled for one of the tour's.
     */
    public function openStop(?int $id = null): void
    {
        $this->authorize('update', $this->current());
        $stop = $id === null ? null : $this->current()->itineraryStops()->findOrFail($id);

        $this->resetErrorBag();
        $this->stop_id = $stop?->id;
        $this->stop_location = $stop->location ?? '';
        $this->stop_country_code = $stop->country_code ?? '';
        $this->stop_starts_on = $stop?->starts_on?->toDateString() ?? '';
        $this->stop_ends_on = $stop?->ends_on?->toDateString() ?? '';

        Flux::modal('stop-form')->show();
    }

    /**
     * Save the stop form.
     */
    public function saveStop(SaveItineraryStopAction $stops): void
    {
        $input = [
            'location' => $this->stop_location,
            'country_code' => $this->stop_country_code,
            'starts_on' => $this->stop_starts_on,
            'ends_on' => $this->stop_ends_on,
        ];

        $this->withPrefixedErrors('stop_', fn () => $this->stop_id === null
            ? $stops->add(Auth::user(), $this->current(), $input)
            : $stops->update(Auth::user(), $this->current()->itineraryStops()->findOrFail($this->stop_id), $input));

        $this->reset('stop_id', 'stop_location', 'stop_country_code', 'stop_starts_on', 'stop_ends_on');
        unset($this->stops);
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: __('Stop saved.'));
    }

    /**
     * Move a stop one place earlier (-1) or later (1) on the route.
     */
    public function moveStop(SaveItineraryStopAction $stops, int $id, int $by): void
    {
        $stops->move(Auth::user(), $this->current()->itineraryStops()->findOrFail($id), $by);

        unset($this->stops);
    }

    /**
     * Move a gallery file one place earlier (-1) or later (1). The gallery
     * is numbered afresh from one, so files added before ordering existed
     * (all at zero) keep the order they are shown in.
     */
    public function moveMedia(int $id, int $by): void
    {
        $this->authorize('update', $this->current());
        $gallery = $this->current()->media()->get()->values();
        $index = $gallery->search(fn (Media $media): bool => $media->id === $id);

        abort_if($index === false, 404);

        $target = $index + ($by < 0 ? -1 : 1);

        if ($target < 0 || $target >= $gallery->count()) {
            return;
        }

        $order = $gallery->all();
        [$order[$index], $order[$target]] = [$order[$target], $order[$index]];

        DB::transaction(function () use ($order): void {
            foreach ($order as $position => $media) {
                if ($media->sort_order !== $position + 1) {
                    $media->update(['sort_order' => $position + 1]);
                }
            }
        });

        $moved = $gallery[$index];
        $this->recordAuditEvent(AuditAction::ItemUpdated, $this->current(), $by < 0
            ? __(':file moved earlier in the gallery of :item.', ['file' => $moved->file_name, 'item' => $this->current()->name])
            : __(':file moved later in the gallery of :item.', ['file' => $moved->file_name, 'item' => $this->current()->name]));

        unset($this->gallery);
    }

    /**
     * Take a stop off the tour's route.
     */
    private function removeStop(SaveItineraryStopAction $stops, int $id): void
    {
        $stops->remove(Auth::user(), $this->current()->itineraryStops()->findOrFail($id));

        unset($this->stops);
        Flux::toast(variant: 'success', text: __('Stop removed.'));
    }

    /**
     * Open the option form, empty for a new option or filled for one of the
     * listing's.
     */
    public function openOption(?int $id = null): void
    {
        $this->authorize('update', $this->current());
        $option = $id === null ? null : $this->current()->options()->findOrFail($id);

        $this->resetErrorBag();
        $this->option_id = $option?->id;
        $this->option_name = $option->name ?? '';
        $this->option_description = $option->description ?? '';
        $this->option_availability_mode = $option?->availability_mode->value
            ?? ($this->itemType === ItemType::Hotel ? AvailabilityMode::Nightly->value : AvailabilityMode::Capacity->value);
        $this->option_price = $option?->price->toDecimal() ?? '';
        $this->option_min_nights = (string) ($option->min_nights ?? ($this->itemType === ItemType::Hotel ? '1' : ''));
        $this->option_max_nights = (string) ($option->max_nights ?? '');

        Flux::modal('option-form')->show();
    }

    /**
     * Save the option form.
     */
    public function saveOption(SaveOptionAction $options): void
    {
        $nightly = $this->option_availability_mode === AvailabilityMode::Nightly->value;
        $input = [
            'name' => $this->option_name,
            'description' => $this->option_description,
            'availability_mode' => $this->option_availability_mode,
            'price' => $this->option_price,
            'min_nights' => $nightly ? $this->option_min_nights : null,
            'max_nights' => $nightly ? $this->option_max_nights : null,
        ];

        $this->withPrefixedErrors('option_', fn () => $this->option_id === null
            ? $options->create(Auth::user(), $this->current(), $input)
            : $options->update(Auth::user(), $this->current()->options()->findOrFail($this->option_id), $input));

        $this->reset('option_id', 'option_name', 'option_description', 'option_availability_mode', 'option_price', 'option_min_nights', 'option_max_nights');
        unset($this->options);
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: __('Option saved.'));
    }

    /**
     * Turn an option off, so it is not sold, or back on. The message offers
     * to undo it, which sets it back the way it was.
     */
    #[On('listing-option-set')]
    public function setOptionActive(int $id, bool $active): void
    {
        $option = $this->current()->options()->findOrFail($id);
        app(SaveOptionAction::class)->setActive(Auth::user(), $option, $active);

        unset($this->options);
        Flux::toast(
            variant: 'success',
            text: $active
                ? __(':option is on sale again.', ['option' => $option->name])
                : __(':option is off. Customers cannot book it until you turn it back on.', ['option' => $option->name]),
            action: ['label' => __('Undo'), 'event' => 'listing-option-set', 'params' => ['id' => $option->id, 'active' => ! $active]],
        );
    }

    /**
     * Open the question form, empty for a new question or filled for one of
     * the listing's.
     */
    public function openQuestion(?int $id = null): void
    {
        $this->authorize('update', $this->current());
        $question = $id === null ? null : $this->current()->bookingQuestions()->findOrFail($id);

        $this->resetErrorBag();
        $this->question_id = $question?->id;
        $this->question_label = $question->label ?? '';
        $this->question_type = $question?->question_type->value ?? BookingQuestionType::ShortText->value;
        $this->question_is_required = $question->is_required ?? false;
        $this->question_choices = implode("\n", $question->choices ?? []);

        Flux::modal('question-form')->show();
    }

    /**
     * Save the question form.
     */
    public function saveQuestion(SaveBookingQuestionAction $questions): void
    {
        $input = [
            'label' => $this->question_label,
            'question_type' => $this->question_type,
            'is_required' => $this->question_is_required,
            'choices' => $this->question_type === BookingQuestionType::Choice->value ? $this->question_choices : null,
        ];

        $this->withPrefixedErrors('question_', fn () => $this->question_id === null
            ? $questions->add(Auth::user(), $this->current(), $input)
            : $questions->update(Auth::user(), $this->current()->bookingQuestions()->findOrFail($this->question_id), $input));

        $this->reset('question_id', 'question_label', 'question_type', 'question_is_required', 'question_choices');
        unset($this->questions);
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: __('Question saved.'));
    }

    /**
     * Stop asking one of the listing's questions.
     */
    private function removeQuestion(SaveBookingQuestionAction $questions, int $id): void
    {
        $questions->remove(Auth::user(), $this->current()->bookingQuestions()->findOrFail($id));

        unset($this->questions);
        Flux::toast(variant: 'success', text: __('Question removed.'));
    }

    /**
     * Add one of the chosen files to the gallery (UX-8). The page calls this
     * for each file in turn, so it can say how many are in while ImageKit
     * takes them, and each appears as soon as it is stored. A file that is
     * refused does not hold the others back; after the last one, the error
     * names every refused file and one message counts the added ones.
     */
    public function addUpload(int $index): void
    {
        $listing = $this->current();
        $this->authorize('update', $listing);

        if ($index === 0) {
            $this->reset('uploadOutcome');
            $this->resetErrorBag('uploads');
        }

        $file = $this->uploads[$index] ?? null;

        if ($file !== null) {
            try {
                app(StoreItemMediaAction::class)->handle($listing, ['file' => $file]);
                $this->uploadOutcome['added']++;
                unset($this->gallery);
            } catch (ValidationException $invalid) {
                $this->uploadOutcome['refused'][] = __(':file: :reason', ['file' => $file->getClientOriginalName(), 'reason' => collect($invalid->errors())->flatten()->first()]);
            }

            $this->uploads[$index] = null;
        }

        if ($index >= count($this->uploads) - 1) {
            $this->finishUploads();
        }
    }

    /**
     * Say how adding the chosen files went, and clear them.
     */
    private function finishUploads(): void
    {
        ['added' => $added, 'refused' => $refused] = $this->uploadOutcome;

        $this->reset('uploads', 'uploadOutcome');

        if ($refused !== []) {
            $this->addError('uploads', implode(' ', $refused));
        }

        if ($added > 0) {
            Flux::toast(variant: 'success', text: trans_choice('{1} Added to the gallery.|[2,*] :count files added to the gallery.', $added, ['count' => $added]));
        }
    }

    /**
     * Make an image the listing's featured one. The message offers to undo
     * it, which features the image that led before, if there was one.
     */
    #[On('listing-media-featured')]
    public function feature(int $id): void
    {
        $this->authorize('update', $this->current());
        $media = $this->current()->media()->findOrFail($id);

        if ($media->media_type !== MediaType::Image) {
            throw ValidationException::withMessages(['uploads' => __('Only an image can be featured.')]);
        }

        $previous = $this->current()->featuredMedia()->value('id');
        $media->markAsFeatured();
        $this->recordAuditEvent(AuditAction::ItemUpdated, $this->current(), __(':file featured on :item.', ['file' => $media->file_name, 'item' => $this->current()->name]));

        unset($this->gallery);
        Flux::toast(
            variant: 'success',
            text: __(':file now leads the listing in the app.', ['file' => $media->file_name]),
            action: $previous !== null && $previous !== $media->id
                ? ['label' => __('Undo'), 'event' => 'listing-media-featured', 'params' => ['id' => $previous]]
                : null,
        );
    }

    /**
     * Open the description form for one of the gallery's images.
     */
    public function describeMedia(int $id): void
    {
        $this->authorize('update', $this->current());
        $media = $this->describable($id);

        $this->resetErrorBag();
        $this->describing_id = $media->id;
        $this->media_description = $media->description ?? '';

        Flux::modal('describe-media')->show();
    }

    /**
     * Save what the image shows. An empty description clears it, and the
     * page names the listing and the photo's place instead.
     */
    public function saveDescription(): void
    {
        $this->authorize('update', $this->current());
        $media = $this->describable((int) $this->describing_id);

        $validated = $this->validate(
            ['media_description' => ['nullable', 'string', 'max:255']],
            ['media_description.max' => __('Keep the description to 255 characters.')],
        );
        $description = trim((string) $validated['media_description']);

        $media->update(['description' => $description === '' ? null : $description]);
        $this->recordAuditEvent(AuditAction::ItemUpdated, $this->current(), __('The description of :file on :item changed.', ['file' => $media->file_name, 'item' => $this->current()->name]));

        $this->reset('describing_id', 'media_description');
        unset($this->gallery);
        Flux::modals()->close();
        Flux::toast(variant: 'success', text: __('Description saved.'));
    }

    /**
     * Find one of the listing's gallery images; a video, a PDF or another
     * listing's file is not described here.
     */
    private function describable(int $id): Media
    {
        return $this->current()->media()->where('media_type', MediaType::Image)->findOrFail($id);
    }

    /**
     * Take a file out of the gallery.
     */
    private function removeMedia(int $id): void
    {
        $this->authorize('update', $this->current());
        $media = $this->current()->media()->findOrFail($id);

        app(DeleteItemMediaAction::class)->handle($media);

        unset($this->gallery);
        Flux::toast(variant: 'success', text: __(':file removed from the gallery.', ['file' => $media->file_name]));
    }

    /**
     * Open the confirmation for removing a stop, a question or a gallery
     * file.
     */
    public function confirmRemoval(string $kind, int $id): void
    {
        $this->authorize('update', $this->current());
        $this->removalTarget($kind, $id);

        $this->removing = $kind;
        $this->removing_id = $id;
        unset($this->removal);

        Flux::modal('confirm-removal')->show();
    }

    /**
     * Remove what the confirmation is open for.
     */
    public function remove(SaveItineraryStopAction $stops, SaveBookingQuestionAction $questions): void
    {
        $id = (int) $this->removing_id;

        match ($this->removing) {
            'stop' => $this->removeStop($stops, $id),
            'question' => $this->removeQuestion($questions, $id),
            'media' => $this->removeMedia($id),
            default => abort(404),
        };

        $this->reset('removing', 'removing_id');
        unset($this->removal);
        Flux::modals()->close();
    }

    /**
     * Get the agency of the current request.
     */
    #[Computed]
    public function agency(): Tenant
    {
        $agency = tenant();

        abort_unless($agency instanceof Tenant, 404);

        return $agency;
    }

    /**
     * Get the listing, or null while a new one is written.
     */
    #[Computed]
    public function listing(): ?Item
    {
        return $this->listing_id === null ? null : Item::query()->findOrFail($this->listing_id);
    }

    /**
     * Get the listing's type.
     */
    #[Computed]
    public function itemType(): ItemType
    {
        return ItemType::from($this->type);
    }

    /**
     * Determine whether the signed-in user can change what is on the page.
     */
    #[Computed]
    public function canEdit(): bool
    {
        $user = Auth::user();

        return $this->listing === null
            ? (bool) $user?->can('create', Item::class)
            : (bool) $user?->can('update', $this->current());
    }

    /**
     * Get the names of the details form's fields for this type of listing.
     *
     * @return list<string>
     */
    #[Computed]
    public function detailFields(): array
    {
        return array_keys(app(SaveListingAction::class)->rules($this->itemType));
    }

    /**
     * Determine whether the details form holds edits that are not saved: it
     * differs from the saved listing, or a new listing has been started.
     * Changes the browser has not sent yet are caught on the page itself.
     */
    #[Computed]
    public function hasUnsavedDetails(): bool
    {
        if (! $this->canEdit) {
            return false;
        }

        if ($this->listing === null) {
            return trim($this->name) !== '' || trim($this->description) !== '';
        }

        return $this->only($this->detailFields) != $this->detailsOf($this->listing);
    }

    /**
     * Determine whether sending puts the listing on sale at once, because the
     * agency asks for no approval.
     */
    #[Computed]
    public function publishesAtOnce(): bool
    {
        return ! Settings::current()->requires_listing_approval;
    }

    /**
     * Get what sending the listing needs, and whether it has each.
     *
     * @return list<array{key: string, label: string, met: bool}>
     */
    #[Computed]
    public function readiness(): array
    {
        return $this->listing === null ? [] : app(ListingReadiness::class)->checksFor($this->listing);
    }

    /**
     * Get the day the tour left, when that day has passed (UX-8): it cannot
     * be approved or put on sale, and one on sale is flagged.
     */
    #[Computed]
    public function departedOn(): ?CarbonInterface
    {
        return $this->listing === null ? null : app(ListingReadiness::class)->departedOn($this->listing);
    }

    /**
     * Determine whether the listing has everything sending needs.
     */
    #[Computed]
    public function isReadyToSend(): bool
    {
        return collect($this->readiness)->every(fn (array $check): bool => $check['met']);
    }

    /**
     * Get how many of sending's checks the listing meets.
     */
    #[Computed]
    public function readinessDone(): int
    {
        return collect($this->readiness)->where('met', true)->count();
    }

    /**
     * Get the key of the first check the listing does not meet yet, which
     * names the page section that meets it (`#listing-{key}`).
     */
    #[Computed]
    public function firstStillNeeded(): ?string
    {
        return collect($this->readiness)->firstWhere('met', false)['key'] ?? null;
    }

    /**
     * Get the listing's way through approval, oldest first, from the audit
     * log: who wrote, sent, approved, sent back or published it, and when.
     * Only the last eight steps are shown; the audit log keeps them all.
     *
     * Each step is dated on the agency's own clock (`Settings::current()->timezone`),
     * as readiness judges departure days. Steps sharing a day also show the
     * time (`showsTime`), so a send-back and a resend the same afternoon
     * still read in order (UX-8).
     *
     * @return list<array{label: string, by: string|null, at: CarbonInterface, showsTime: bool}>
     */
    #[Computed]
    public function record(): array
    {
        if ($this->listing === null) {
            return [];
        }

        $labels = [
            AuditAction::ItemCreated->value => __('Written'),
            AuditAction::ItemSubmitted->value => __('Sent for approval'),
            AuditAction::ItemApproved->value => __('Approved'),
            AuditAction::ItemRejected->value => __('Sent back'),
            AuditAction::ItemPublished->value => __('Published'),
            AuditAction::ItemUnpublished->value => __('Taken off sale'),
            AuditAction::ItemRecalled->value => __('Taken back to change'),
        ];

        $events = AuditEvent::query()
            ->where('subject_type', $this->listing->getMorphClass())
            ->where('subject_id', $this->listing->id)
            ->whereIn('action', array_keys($labels))
            ->latest('created_at')
            ->latest('id')
            ->limit(8)
            ->get()
            ->reverse();

        $names = User::query()->whereIn('id', $events->pluck('actor_id')->filter()->unique())->get()->mapWithKeys(fn (User $user): array => [$user->id => $user->full_name]);

        $timezone = Settings::current()->timezone;

        $steps = $events->map(fn (AuditEvent $event): array => [
            'label' => $labels[$event->action->value],
            'by' => $names[$event->actor_id] ?? $event->actor_label,
            'at' => ($event->created_at ?? now())->copy()->setTimezone($timezone),
        ])->values();

        $stepsPerDay = $steps->countBy(fn (array $step): string => $step['at']->toDateString());

        return $steps->map(fn (array $step): array => [
            ...$step,
            'showsTime' => $stepsPerDay[$step['at']->toDateString()] > 1,
        ])->all();
    }

    /**
     * Get the manager who sent a rejected listing back, if they still exist.
     */
    #[Computed]
    public function rejectedBy(): ?User
    {
        return $this->listing?->item_status === ItemStatus::Rejected && $this->listing->approved_by !== null
            ? User::query()->find($this->listing->approved_by)
            : null;
    }

    /**
     * Get the listing waiting longest for a decision, other than this one,
     * so a manager clearing the queue goes on to it from here (UX-8). Only
     * a manager gets one, and not on a draft, which is still being written.
     */
    #[Computed]
    public function nextWaiting(): ?Item
    {
        if ($this->listing === null || $this->listing->item_status === ItemStatus::Draft || ! Auth::user()?->can('decide', $this->listing)) {
            return null;
        }

        return Item::query()
            ->where('item_status', ItemStatus::Pending)
            ->whereKeyNot($this->listing->id)
            ->oldest('submitted_at')
            ->oldest('id')
            ->first();
    }

    /**
     * Determine whether the signed-in user's own sending approves the
     * listing, as a manager's or the Admin's does.
     */
    #[Computed]
    public function approvesAsSent(): bool
    {
        return $this->listing !== null && (bool) Auth::user()?->can('decide', $this->listing);
    }

    /**
     * Get what the removal confirmation says, or null while it is closed.
     *
     * @return array{heading: string, text: string, button: string}|null
     */
    #[Computed]
    public function removal(): ?array
    {
        if ($this->removing === null || $this->removing_id === null) {
            return null;
        }

        $target = $this->removalTarget($this->removing, $this->removing_id);

        return match (true) {
            $target instanceof ItineraryStop => [
                'heading' => __('Remove :location from the tour?', ['location' => $target->location]),
                'text' => __('It leaves the route and the map. Bookings already made stand.'),
                'button' => __('Remove stop'),
            ],
            $target instanceof BookingQuestion => [
                'heading' => __('Stop asking “:question”?', ['question' => $target->label]),
                'text' => __('Guests who book from now on are not asked it. Answers already given stay on their bookings.'),
                'button' => __('Stop asking'),
            ],
            default => [
                'heading' => __('Remove :file from the gallery?', ['file' => $target->file_name]),
                'text' => match (true) {
                    $target->featured_for_item_id === null => __('The file is deleted for good. To show it again, upload it again.'),
                    $this->current()->item_type->needsFeaturedImage() => __('The file is deleted for good, and the listing has no featured image until you feature another. A listing needs one to be sent.'),
                    default => __('The file is deleted for good, and the listing has no featured image until you feature another.'),
                },
                'button' => __('Remove file'),
            ],
        };
    }

    /**
     * Get the tour's stops in route order.
     *
     * @return Collection<int, ItineraryStop>
     */
    #[Computed]
    public function stops(): Collection
    {
        return $this->listing?->itineraryStops()->get() ?? new Collection;
    }

    /**
     * Get the listing's options in the order they were added.
     *
     * @return Collection<int, Option>
     */
    #[Computed]
    public function options(): Collection
    {
        return $this->listing?->options()->get() ?? new Collection;
    }

    /**
     * Get what the listing asks the guest when they book, in order.
     *
     * @return Collection<int, BookingQuestion>
     */
    #[Computed]
    public function questions(): Collection
    {
        return $this->listing?->bookingQuestions()->get() ?? new Collection;
    }

    /**
     * Get the listing's gallery in display order.
     *
     * @return Collection<int, Media>
     */
    #[Computed]
    public function gallery(): Collection
    {
        return $this->listing?->media()->get() ?? new Collection;
    }

    /**
     * Get the image that leads the listing in the app, if one is featured.
     */
    #[Computed]
    public function featuredImage(): ?Media
    {
        return $this->gallery->first(fn (Media $media): bool => $media->featured_for_item_id !== null);
    }

    /**
     * Fill the details form from the listing and its profile.
     */
    private function fillDetails(Item $item): void
    {
        $this->fill($this->detailsOf($item));
    }

    /**
     * Get the listing's details as the form holds them: every value a string,
     * lists one per line.
     *
     * @return array<string, string>
     */
    private function detailsOf(Item $item): array
    {
        $profile = $item->profile();

        return [
            'name' => $item->name,
            'description' => $item->description ?? '',
            ...match ($item->item_type) {
                ItemType::Tour => [
                    'max_adults' => (string) $profile?->max_adults,
                    'max_kids' => (string) $profile?->max_kids,
                    'baggage_allowance_kg' => (string) $profile?->baggage_allowance_kg,
                    'meeting_point' => (string) $profile?->meeting_point,
                    'inclusions' => implode("\n", $profile->inclusions ?? []),
                    'departs_on' => (string) $profile?->departs_on?->toDateString(),
                    'returns_on' => (string) $profile?->returns_on?->toDateString(),
                ],
                ItemType::Visa => [
                    'processing_days_min' => (string) $profile?->processing_days_min,
                    'processing_days_max' => (string) $profile?->processing_days_max,
                    'validity_days' => (string) $profile?->validity_days,
                    'requirements' => implode("\n", $profile->requirements ?? []),
                ],
                ItemType::Hotel => [
                    'max_adults' => (string) $profile?->max_adults,
                    'amenities' => implode("\n", $profile->amenities ?? []),
                    'check_in_time' => substr((string) $profile?->check_in_time, 0, 5),
                    'check_out_time' => substr((string) $profile?->check_out_time, 0, 5),
                ],
            },
        ];
    }

    /**
     * Get the listing the page is open for; a new listing has no stops,
     * options or gallery to change yet.
     */
    private function current(): Item
    {
        $listing = $this->listing;

        abort_if($listing === null, 404);

        return $listing;
    }

    /**
     * Find the listing's own stop, question or gallery file a removal is
     * for; anything else is not found.
     */
    private function removalTarget(string $kind, int $id): ItineraryStop|BookingQuestion|Media
    {
        return match ($kind) {
            'stop' => $this->current()->itineraryStops()->findOrFail($id),
            'question' => $this->current()->bookingQuestions()->findOrFail($id),
            'media' => $this->current()->media()->findOrFail($id),
            default => abort(404),
        };
    }

    /**
     * Run the call, and put any validation errors under this form's prefixed
     * field names.
     */
    private function withPrefixedErrors(string $prefix, Closure $call): void
    {
        try {
            $call();
        } catch (ValidationException $invalid) {
            throw ValidationException::withMessages(collect($invalid->errors())
                ->mapWithKeys(fn (array $messages, string $key): array => [$prefix.$key => $messages])
                ->all());
        }
    }
}; ?>

<div class="flex flex-col gap-8">
    <div>
        <flux:link :href="route('tenant.catalog')" variant="subtle" class="inline-flex items-center gap-1 text-sm" wire:navigate>
            <flux:icon.chevron-left variant="micro" />
            {{ __('Catalog') }}
        </flux:link>

        {{-- The actions keep to the title's line, so on a phone a lone ⋯ does not wrap onto a row of its own (UX-8). --}}
        <div class="mt-4 flex items-start justify-between gap-4">
            <div class="flex min-w-0 flex-wrap items-center gap-3">
                <flux:heading size="xl" level="1">{{ $this->listing?->name ?? __('New :type', ['type' => mb_strtolower($this->itemType->label())]) }}</flux:heading>

                @if ($this->listing)
                    <flux:badge :color="$this->listing->item_status->color()" size="sm">{{ $this->listing->item_status->label() }}</flux:badge>
                @endif
            </div>

            @if ($this->listing)
                <div class="flex shrink-0 gap-2">
                    @if ($this->itemType->allowsItinerary())
                        @feature(PlanFeature::ItineraryMap)
                            <flux:button icon="map" :href="route('tenant.catalog.map', $this->listing->id)" wire:navigate>{{ __('Map') }}</flux:button>
                        @endfeature
                    @endif

                    @can('delete', $this->listing)
                        <flux:dropdown position="bottom" align="end">
                            <flux:button variant="ghost" icon="ellipsis-horizontal" :aria-label="__('More for :item', ['item' => $this->listing->name])" data-test="listing-more" />

                            <flux:menu>
                                <flux:menu.item variant="danger" icon="trash" x-on:click="$flux.modal('delete-listing').show()">{{ __('Delete listing') }}</flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    @endcan
                </div>
            @endif
        </div>

        @if ($this->listing)
            <flux:text class="mt-1">{{ $this->itemType->label() }}</flux:text>
        @else
            <flux:text class="mt-1">{{ $this->itemType->allowsItinerary()
                ? __('Start with its details. Once it is saved, you add its stops, the options customers book, booking questions and the gallery.')
                : __('Start with its details. Once it is saved, you add the options customers book, booking questions and the gallery.') }}</flux:text>
        @endif

        @if ($this->listing)
            @can('delete', $this->listing)
                <flux:modal name="delete-listing" class="md:w-[28rem]">
                    <form wire:submit="deleteListing" x-on:submit="$dispatch('listing-leaving')" class="space-y-6">
                        <div>
                            <flux:heading size="lg">{{ __('Delete :item?', ['item' => $this->listing->name]) }}</flux:heading>
                            <flux:text class="mt-2">
                                @if ($this->listing->item_status === ItemStatus::Published)
                                    {{ __('It is on sale in the app now.') }}
                                @endif
                                {{ __('It leaves the catalog and can no longer be booked. Bookings already made on it stand. Nothing is destroyed: the listing is kept, marked deleted, with your reason in the audit log.') }}
                            </flux:text>
                        </div>

                        <flux:textarea wire:model="delete_reason" :label="__('Reason')" rows="3" required />

                        <div class="flex justify-end gap-2">
                            <flux:modal.close>
                                <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                            </flux:modal.close>

                            <flux:button type="submit" variant="danger">{{ __('Delete listing') }}</flux:button>
                        </div>
                    </form>
                </flux:modal>
            @endcan
        @endif
    </div>

    <x-tenant.read-only-notice :agency="$this->agency" />

    @if (! $this->agency->status->isReadOnly())
        @unlessfeature(PlanFeature::Catalog)
            <x-tenant.feature-locked :feature="PlanFeature::Catalog" />
        @endfeature
    @endif

    <div class="grid gap-8 lg:grid-cols-3">
        @if ($this->listing)
            <aside class="flex flex-col gap-4 lg:sticky lg:top-[calc(var(--app-header)+1.5rem)] lg:col-start-3 lg:row-start-1 lg:self-start">
                {{-- The featured image leads the aside as it leads the listing in the app (UX-8). The gallery below names it, so here it is decorative. --}}
                @if ($this->featuredImage)
                    <figure class="flex flex-col gap-1.5" data-test="listing-featured-image">
                        <x-tenant.listing-image :src="$this->featuredImage->url()" alt="" class="rounded-xl" />
                        <figcaption>
                            <flux:text size="sm">{{ __('Featured image, as it leads the listing in the app') }}</flux:text>
                        </figcaption>
                    </figure>
                @endif
                @if ($this->listing->item_status === ItemStatus::Rejected && $this->listing->rejection_reason)
                    <x-tenant.listing-sent-back :listing="$this->listing" :rejected-by="$this->rejectedBy" />
                @elseif (! $this->listing->item_status->isEditable())
                    @php
                        $decides = (bool) auth()->user()?->can('decide', $this->listing);
                        $recalls = ! $decides && $this->listing->item_status === ItemStatus::Pending && (bool) auth()->user()?->can('recall', $this->listing);
                        $sentOn = $this->listing->submitted_at ? __('Sent on :date.', ['date' => $this->listing->submitted_at->toFormattedDateString()]).' ' : '';
                        [$lockHeading, $lockText] = match ($this->listing->item_status) {
                            ItemStatus::Pending => $decides
                                ? [__('Waiting for your decision'), $sentOn.__('Approve it, or send it back to its writer with what to change.')]
                                : [__('Waiting for a manager\'s decision'), $sentOn.($recalls
                                    ? __('It cannot be changed while it waits. To change it, take it back: it becomes a draft again, and leaves the approval queue until you send it.')
                                    : __('It cannot be changed while it waits. To change it, ask a manager to send it back to you.'))],
                            ItemStatus::Approved => [__('Approved, not on sale yet'), $decides
                                ? __('Publish it to put it on sale, or send it back to its writer with what to change.')
                                : __('To change it, ask a manager to send it back to you.')],
                            default => [__('On sale in the app'), $decides
                                ? __('To change it, take it off sale, then send it back to its writer. Bookings already made stand.')
                                : __('To change it, ask a manager to take it off sale and send it back to you.')],
                        };

                        // A tour whose departure day has passed cannot be
                        // approved or sold (UX-8): say so, and point at the
                        // way out instead of a step that would be refused.
                        $departed = $this->departedOn?->toFormattedDateString();

                        if ($departed !== null) {
                            [$lockHeading, $lockText] = match ($this->listing->item_status) {
                                ItemStatus::Pending => [$lockHeading, $sentOn.match (true) {
                                    $decides => __('It departed on :date, so it cannot be approved as it is. Send it back so its writer can change the dates.', ['date' => $departed]),
                                    $recalls => __('It departed on :date, so it cannot be approved as it is. Take it back to change the dates.', ['date' => $departed]),
                                    default => __('It departed on :date, so it cannot be approved as it is. Ask a manager to send it back to you.', ['date' => $departed]),
                                }],
                                ItemStatus::Approved => [$lockHeading, $decides
                                    ? __('It departed on :date, so it cannot go on sale. Send it back so its writer can change the dates.', ['date' => $departed])
                                    : __('It departed on :date, so it cannot go on sale. Ask a manager to send it back to you.', ['date' => $departed])],
                                default => [__('Still on sale, but already departed'), $decides
                                    ? __('It departed on :date. Take it off sale so no one books a trip that has left; bookings already made stand.', ['date' => $departed])
                                    : __('It departed on :date. Ask a manager to take it off sale so no one books a trip that has left.', ['date' => $departed])],
                            };
                        }
                    @endphp

                    @php
                        // A decision waiting on this manager is theirs to make, not a lock (UX-8).
                        $calloutIcon = match (true) {
                            $departed !== null => 'calendar-days',
                            $decides && in_array($this->listing->item_status, [ItemStatus::Pending, ItemStatus::Approved], true) => 'clipboard-document-check',
                            default => 'lock-closed',
                        };
                    @endphp

                    <flux:callout :icon="$calloutIcon" :heading="$lockHeading" data-test="listing-status-callout">
                        <flux:callout.text>{{ $lockText }}</flux:callout.text>

                        @if ($decides)
                            <x-slot name="actions">
                                @if ($this->listing->item_status === ItemStatus::Pending)
                                    @if ($departed === null)
                                        <flux:button size="sm" variant="primary" wire:click="approve">{{ __('Approve') }}</flux:button>
                                        @can('publish', $this->listing)
                                            <flux:modal.trigger name="approve-publish-listing">
                                                <flux:button size="sm">{{ __('Approve & publish…') }}</flux:button>
                                            </flux:modal.trigger>
                                        @endcan
                                    @endif
                                    <flux:button size="sm" wire:click="confirmReject">{{ __('Send back…') }}</flux:button>
                                @elseif ($this->listing->item_status === ItemStatus::Approved)
                                    @if ($departed === null)
                                        @can('publish', $this->listing)
                                            <flux:modal.trigger name="publish-listing">
                                                <flux:button size="sm" variant="primary">{{ __('Publish') }}</flux:button>
                                            </flux:modal.trigger>
                                        @endcan
                                    @endif
                                    <flux:button size="sm" wire:click="confirmReject">{{ __('Send back…') }}</flux:button>
                                @elseif ($this->listing->item_status === ItemStatus::Published)
                                    @can('publish', $this->listing)
                                        <flux:modal.trigger name="unpublish-listing">
                                            <flux:button size="sm" :variant="$departed !== null ? 'primary' : 'outline'">{{ __('Take off sale') }}</flux:button>
                                        </flux:modal.trigger>
                                    @endcan
                                @endif
                            </x-slot>
                        @elseif ($recalls)
                            <x-slot name="actions">
                                <flux:button size="sm" wire:click="recall">{{ __('Take back to change') }}</flux:button>
                            </x-slot>
                        @endif
                    </flux:callout>

                    <flux:error name="status" />
                @endif

                @if ($this->nextWaiting)
                    <flux:link :href="route('tenant.catalog.show', $this->nextWaiting->id)" wire:navigate class="self-start text-sm" data-test="next-waiting">
                        {{ __('Next waiting for a decision: :item', ['item' => $this->nextWaiting->name]) }}
                        <flux:icon.arrow-right variant="micro" class="inline-block align-[-0.125em]" />
                    </flux:link>
                @endif

                @if ($this->listing->item_status->isEditable())
                    @can('submit', $this->listing)
                        <flux:card id="listing-ready" class="flex scroll-mt-6 flex-col gap-4">
                            <div>
                                <flux:heading size="lg" level="2">{{ __('Ready to send?') }}</flux:heading>
                                <flux:text class="mt-1">{{ $this->publishesAtOnce ? __('Once these are done, publish it: your agency asks for no approval, so it goes on sale at once.') : __('Once these are done, send it to a manager for approval.') }}</flux:text>
                            </div>

                            <ul class="flex flex-col gap-2">
                                @foreach ($this->readiness as $check)
                                    <li class="flex items-center gap-2" wire:key="readiness-{{ $check['key'] }}">
                                        <flux:icon :icon="$check['met'] ? 'check-circle' : 'minus-circle'" variant="mini" @class(['shrink-0', 'text-zinc-800 dark:text-white' => $check['met'], 'text-zinc-400 dark:text-zinc-500' => ! $check['met']]) />
                                        @if ($check['met'])
                                            <flux:text class="text-zinc-800 dark:text-white">
                                                {{ $check['label'] }}
                                                <span class="sr-only">{{ __('(done)') }}</span>
                                            </flux:text>
                                        @else
                                            <flux:link href="#listing-{{ $check['key'] }}" class="text-sm" data-still-needed>
                                                {{ $check['label'] }}
                                                <span class="sr-only">{{ __('(still needed)') }}</span>
                                            </flux:link>
                                        @endif
                                    </li>
                                @endforeach
                            </ul>

                            <flux:error name="readiness" />
                            <flux:error name="status" />

                            {{-- While this Send is on screen, the phone bar's copy of it hides. --}}
                            <div
                                class="flex flex-col gap-2"
                                x-data
                                x-intersect:enter="$dispatch('listing-send-seen', true)"
                                x-intersect:leave="$dispatch('listing-send-seen', false)"
                            >
                                <x-tenant.listing-send-button :ready="$this->isReadyToSend" :publishes-at-once="$this->publishesAtOnce" :done="$this->readinessDone" :total="count($this->readiness)" :next="$this->firstStillNeeded" described-by="listing-send-help" />

                                <flux:text size="sm" id="listing-send-help" role="status">{{ $this->isReadyToSend ? __('Your edits on this page are saved first.') : __('Finish the items above to send it.') }}</flux:text>
                            </div>
                        </flux:card>
                    @endcan
                @endif

                @if ($this->record !== [])
                    <section aria-labelledby="listing-record-heading" class="flex flex-col gap-3 border-t border-zinc-200 pt-4 dark:border-white/10" data-test="listing-record">
                        <flux:heading level="2" id="listing-record-heading">{{ __('Record') }}</flux:heading>

                        <ol class="grid grid-cols-[max-content_1fr] gap-x-4 gap-y-2 text-sm">
                            @foreach ($this->record as $step)
                                <li class="col-span-2 grid grid-cols-subgrid">
                                    <time datetime="{{ $step['at']->toIso8601String() }}" class="text-zinc-500 tabular-nums dark:text-zinc-400">{{ $step['showsTime'] ? __(':date, :time', ['date' => $step['at']->toFormattedDateString(), 'time' => $step['at']->format('g:i A')]) : $step['at']->toFormattedDateString() }}</time>
                                    <span class="text-zinc-800 dark:text-white">
                                        {{ $step['label'] }}
                                        @if ($step['by'])
                                            <span class="text-zinc-500 dark:text-zinc-400">{{ __('by :name', ['name' => $step['by']]) }}</span>
                                        @endif
                                    </span>
                                </li>
                            @endforeach
                        </ol>
                    </section>
                @endif
            </aside>
        @endif

        <div class="flex flex-col gap-8 lg:col-span-2 lg:col-start-1 lg:row-start-1">
            @if ($this->listing && ! $this->canEdit)
                <x-tenant.listing-summary :listing="$this->listing" />
            @else
                <form
                    wire:submit="save"
                    id="listing-details"
                    class="flex scroll-mt-6 flex-col gap-6"
                    data-unsaved="{{ $this->hasUnsavedDetails ? 'true' : 'false' }}"
                    x-data="{
                        leaving: false,
                        unsaved() {
                            return ! this.leaving && (this.$wire.$dirty(@js($this->detailFields)) || this.$root.dataset.unsaved === 'true')
                        },
                    }"
                    x-on:listing-leaving.window="leaving = true"
                    x-on:beforeunload.window="if (unsaved()) { $event.preventDefault(); $event.returnValue = '' }"
                    x-on:livewire:navigate.document="if (unsaved() && ! confirm(@js(__('You have changes to the details that are not saved. Leave without saving them?')))) { $event.preventDefault() }"
                >
                    <flux:card class="flex flex-col gap-4">
                        <div>
                            <flux:heading size="lg" level="2">{{ __('Details') }}</flux:heading>
                            <flux:text class="mt-1">{{ __('What customers read about the listing in the app.') }}</flux:text>
                        </div>

                        <flux:input wire:model="name" :label="__('Name')" required />
                        <flux:textarea wire:model="description" :label="__('Description')" rows="4" />

                        @if ($this->itemType === ItemType::Tour)
                            <div class="grid gap-4 sm:grid-cols-2">
                                <flux:input wire:model="departs_on" type="date" :label="__('Departs')" required :description:trailing="$this->departedOn !== null ? __('This day has passed. Pick one still ahead, then save.') : null" data-readiness-control />
                                <flux:input wire:model="returns_on" type="date" :label="__('Returns')" required />
                            </div>

                            <div class="grid gap-4 sm:grid-cols-3">
                                <flux:input wire:model="max_adults" type="number" min="1" :label="__('Adults, at most')" required />
                                <flux:input wire:model="max_kids" type="number" min="0" :label="__('Children, at most')" required />
                                <flux:input wire:model="baggage_allowance_kg" type="number" min="0" :label="__('Baggage (kg)')" />
                            </div>

                            <flux:input wire:model="meeting_point" :label="__('Meeting point')" required />
                            <flux:textarea wire:model="inclusions" :label="__('Inclusions')" :description="__('One per line.')" rows="4" />
                        @elseif ($this->itemType === ItemType::Visa)
                            <div class="grid gap-4 sm:grid-cols-3">
                                <flux:input wire:model="processing_days_min" type="number" min="1" :label="__('Processing, shortest (days)')" required />
                                <flux:input wire:model="processing_days_max" type="number" min="1" :label="__('Processing, longest (days)')" required />
                                <flux:input wire:model="validity_days" type="number" min="1" :label="__('Valid for (days)')" required />
                            </div>

                            <flux:textarea wire:model="requirements" :label="__('Requirements')" :description="__('One per line.')" rows="4" />
                        @else
                            <div class="grid gap-4 sm:grid-cols-3">
                                <flux:input wire:model="max_adults" type="number" min="1" :label="__('Adults per room, at most')" required />
                                <flux:input wire:model="check_in_time" type="time" :label="__('Check-in')" required />
                                <flux:input wire:model="check_out_time" type="time" :label="__('Check-out')" required />
                            </div>

                            <flux:textarea wire:model="amenities" :label="__('Amenities')" :description="__('One per line.')" rows="4" />
                        @endif

                        <div class="flex flex-wrap items-center justify-end gap-3 border-t border-zinc-200 pt-4 dark:border-white/10">
                            <flux:error name="listing" class="me-auto" />

                            @if ($this->hasUnsavedDetails)
                                <flux:text size="sm">{{ __('Unsaved changes') }}</flux:text>
                            @else
                                <flux:text size="sm" wire:show="$dirty({{ \Illuminate\Support\Js::from($this->detailFields) }})" wire:cloak>{{ __('Unsaved changes') }}</flux:text>
                            @endif

                            {{-- While the listing can still be sent, Send is the writer's one primary (it saves first), so Save steps back (UX-8). --}}
                            <flux:button type="submit" :variant="$this->listing && auth()->user()?->can('submit', $this->listing) ? 'outline' : 'primary'" data-test="save-details">{{ $this->listing ? __('Save details') : __('Save draft') }}</flux:button>
                        </div>
                    </flux:card>
                </form>
            @endif

            @if ($this->listing)
                @if ($this->itemType->allowsItinerary())
                    <section id="listing-itinerary" class="flex scroll-mt-6 flex-col gap-4">
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <div>
                                <flux:heading size="lg" level="2">{{ __('Itinerary') }}</flux:heading>
                                <flux:text class="mt-1">{{ __('The tour\'s stops, in the order it visits them.') }}</flux:text>
                            </div>

                            @if ($this->canEdit)
                                <flux:button size="sm" icon="plus" class="max-sm:h-11!" wire:click="openStop" data-readiness-control>{{ __('Add stop') }}</flux:button>
                            @endif
                        </div>

                        <flux:table>
                            @if ($this->stops->isNotEmpty())
                                <flux:table.columns>
                                    <flux:table.column>{{ __('Stop') }}</flux:table.column>
                                    <flux:table.column class="max-sm:hidden">{{ __('Dates') }}</flux:table.column>
                                    <flux:table.column class="max-md:hidden">{{ __('On the map') }}</flux:table.column>
                                    <flux:table.column align="end"><span class="sr-only">{{ __('Actions') }}</span></flux:table.column>
                                </flux:table.columns>
                            @endif

                            <flux:table.rows>
                                @forelse ($this->stops as $stop)
                                    @php
                                        $stopDates = match (true) {
                                            $stop->starts_on === null => '—',
                                            $stop->ends_on !== null && ! $stop->ends_on->equalTo($stop->starts_on) => $stop->starts_on->toFormattedDateString().' – '.$stop->ends_on->toFormattedDateString(),
                                            default => $stop->starts_on->toFormattedDateString(),
                                        };
                                    @endphp
                                    <flux:table.row :key="$stop->id">
                                        <flux:table.cell class="whitespace-normal">
                                            <span class="font-medium text-zinc-800 dark:text-white">{{ $loop->iteration }}. {{ $stop->location }}</span>
                                            @if ($stop->country_code)
                                                <flux:text size="sm">{{ $stop->country_code }}</flux:text>
                                            @endif
                                            <flux:text size="sm" class="sm:hidden">{{ $stopDates }}</flux:text>
                                        </flux:table.cell>
                                        <flux:table.cell class="max-sm:hidden">{{ $stopDates }}</flux:table.cell>
                                        <flux:table.cell class="max-md:hidden">{{ $stop->latitude !== null ? __('Yes') : __('Not yet') }}</flux:table.cell>
                                        <flux:table.cell align="end">
                                            @if ($this->canEdit)
                                                <div class="flex justify-end gap-1">
                                                    @if ($this->stops->count() > 1)
                                                        <flux:button size="xs" variant="subtle" inset="top bottom" icon="arrow-up" class="max-sm:size-11!" wire:click="moveStop({{ $stop->id }}, -1)" :disabled="$loop->first" :aria-label="__('Move :stop earlier', ['stop' => $stop->location])" />
                                                        <flux:button size="xs" variant="subtle" inset="top bottom" icon="arrow-down" class="max-sm:size-11!" wire:click="moveStop({{ $stop->id }}, 1)" :disabled="$loop->last" :aria-label="__('Move :stop later', ['stop' => $stop->location])" />
                                                    @endif
                                                    <flux:button size="xs" variant="subtle" inset="top bottom" class="max-sm:h-11! max-sm:px-3!" wire:click="openStop({{ $stop->id }})">{{ __('Edit') }}<span class="sr-only"> {{ $stop->location }}</span></flux:button>
                                                    <flux:button size="xs" variant="subtle" inset="top bottom" class="max-sm:h-11! max-sm:px-3!" wire:click="confirmRemoval('stop', {{ $stop->id }})">{{ __('Remove') }}<span class="sr-only"> {{ $stop->location }}</span></flux:button>
                                                </div>
                                            @endif
                                        </flux:table.cell>
                                    </flux:table.row>
                                @empty
                                    <flux:table.row>
                                        <flux:table.cell colspan="4" class="py-8 text-center whitespace-normal">{{ __('No stops yet.') }}</flux:table.cell>
                                    </flux:table.row>
                                @endforelse
                            </flux:table.rows>
                        </flux:table>
                    </section>
                @endif

                <section id="listing-options" class="flex scroll-mt-6 flex-col gap-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <flux:heading size="lg" level="2">{{ __('Options') }}</flux:heading>
                            <flux:text class="mt-1">{{ __('What customers book, each with its own price and stock.') }}</flux:text>
                        </div>

                        @if ($this->canEdit)
                            <flux:button size="sm" icon="plus" class="max-sm:h-11!" wire:click="openOption" data-readiness-control>{{ __('Add option') }}</flux:button>
                        @endif
                    </div>

                    <flux:table>
                        @if ($this->options->isNotEmpty())
                            <flux:table.columns>
                                <flux:table.column>{{ __('Option') }}</flux:table.column>
                                <flux:table.column class="max-sm:hidden">{{ __('Availability') }}</flux:table.column>
                                <flux:table.column align="end">{{ __('Price') }}</flux:table.column>
                                <flux:table.column align="end"><span class="sr-only">{{ __('Actions') }}</span></flux:table.column>
                            </flux:table.columns>
                        @endif

                        <flux:table.rows>
                            @forelse ($this->options as $option)
                                <flux:table.row :key="$option->id">
                                    <flux:table.cell class="whitespace-normal">
                                        <span class="font-medium text-zinc-800 dark:text-white">{{ $option->name }}</span>
                                        @unless ($option->is_active)
                                            <flux:badge color="zinc" size="sm" inset="top bottom">{{ __('Off') }}</flux:badge>
                                        @endunless
                                        @if ($option->description)
                                            <flux:text size="sm">{{ $option->description }}</flux:text>
                                        @endif
                                        @php
                                            $nights = $option->availability_mode === AvailabilityMode::Nightly
                                                ? ($option->max_nights ? __(':min to :max nights', ['min' => $option->min_nights, 'max' => $option->max_nights]) : __(':min nights or more', ['min' => $option->min_nights]))
                                                : null;
                                        @endphp
                                        <flux:text size="sm" class="sm:hidden">{{ $option->availability_mode->label() }}@if ($nights) · {{ $nights }}@endif</flux:text>
                                    </flux:table.cell>
                                    <flux:table.cell class="max-sm:hidden">
                                        {{ $option->availability_mode->label() }}
                                        @if ($nights)
                                            <flux:text size="sm">{{ $nights }}</flux:text>
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell align="end">{{ $option->price->format() }}</flux:table.cell>
                                    <flux:table.cell align="end">
                                        <div class="flex justify-end gap-1">
                                            @if ($option->availability_mode->consumesInventory())
                                                <flux:button size="xs" variant="subtle" inset="top bottom" class="max-sm:h-11! max-sm:px-3!" :href="route('tenant.catalog.inventory', [$this->listing->id, $option->id])" wire:navigate>{{ __('Stock') }}<span class="sr-only"> {{ $option->name }}</span></flux:button>
                                            @endif
                                            @if ($this->canEdit)
                                                <flux:button size="xs" variant="subtle" inset="top bottom" class="max-sm:h-11! max-sm:px-3!" wire:click="openOption({{ $option->id }})">{{ __('Edit') }}<span class="sr-only"> {{ $option->name }}</span></flux:button>
                                                <flux:button size="xs" variant="subtle" inset="top bottom" class="max-sm:h-11! max-sm:px-3!" wire:click="setOptionActive({{ $option->id }}, {{ $option->is_active ? 'false' : 'true' }})">{{ $option->is_active ? __('Turn off') : __('Turn on') }}<span class="sr-only"> {{ $option->name }}</span></flux:button>
                                            @endif
                                        </div>
                                    </flux:table.cell>
                                </flux:table.row>
                            @empty
                                <flux:table.row>
                                    <flux:table.cell colspan="4" class="py-8 text-center whitespace-normal">{{ __('No options yet. A listing needs at least one to be booked.') }}</flux:table.cell>
                                </flux:table.row>
                            @endforelse
                        </flux:table.rows>
                    </flux:table>
                </section>

                <section class="flex flex-col gap-4">
                    <div class="flex flex-wrap items-center justify-between gap-3">
                        <div>
                            <flux:heading size="lg" level="2">{{ __('Booking questions') }}</flux:heading>
                            <flux:text class="mt-1">{{ __('What the guest is asked when they book, such as a passport number or a T-shirt size.') }}</flux:text>
                        </div>

                        @if ($this->canEdit)
                            <flux:button size="sm" icon="plus" class="max-sm:h-11!" wire:click="openQuestion">{{ __('Add question') }}</flux:button>
                        @endif
                    </div>

                    <flux:table>
                        @if ($this->questions->isNotEmpty())
                            <flux:table.columns>
                                <flux:table.column>{{ __('Question') }}</flux:table.column>
                                <flux:table.column class="max-sm:hidden">{{ __('Answer') }}</flux:table.column>
                                <flux:table.column align="end"><span class="sr-only">{{ __('Actions') }}</span></flux:table.column>
                            </flux:table.columns>
                        @endif

                        <flux:table.rows>
                            @forelse ($this->questions as $question)
                                <flux:table.row :key="$question->id">
                                    <flux:table.cell class="whitespace-normal">
                                        <span class="font-medium text-zinc-800 dark:text-white">{{ $loop->iteration }}. {{ $question->label }}</span>
                                        @if ($question->is_required)
                                            <flux:badge color="zinc" size="sm" inset="top bottom">{{ __('Required') }}</flux:badge>
                                        @endif
                                        <flux:text size="sm" class="sm:hidden">{{ $question->question_type->label() }}@if ($question->question_type === BookingQuestionType::Choice): {{ implode(' · ', $question->choices ?? []) }}@endif</flux:text>
                                    </flux:table.cell>
                                    <flux:table.cell class="max-sm:hidden whitespace-normal">
                                        {{ $question->question_type->label() }}
                                        @if ($question->question_type === BookingQuestionType::Choice)
                                            <flux:text size="sm">{{ implode(' · ', $question->choices ?? []) }}</flux:text>
                                        @endif
                                    </flux:table.cell>
                                    <flux:table.cell align="end">
                                        @if ($this->canEdit)
                                            <div class="flex justify-end gap-1">
                                                <flux:button size="xs" variant="subtle" inset="top bottom" class="max-sm:h-11! max-sm:px-3!" wire:click="openQuestion({{ $question->id }})">{{ __('Edit') }}<span class="sr-only"> {{ $question->label }}</span></flux:button>
                                                <flux:button size="xs" variant="subtle" inset="top bottom" class="max-sm:h-11! max-sm:px-3!" wire:click="confirmRemoval('question', {{ $question->id }})">{{ __('Remove') }}<span class="sr-only"> {{ $question->label }}</span></flux:button>
                                            </div>
                                        @endif
                                    </flux:table.cell>
                                </flux:table.row>
                            @empty
                                <flux:table.row>
                                    <flux:table.cell colspan="3" class="py-8 text-center whitespace-normal">{{ __('No questions. The guest is asked only for the dates and who is travelling.') }}</flux:table.cell>
                                </flux:table.row>
                            @endforelse
                        </flux:table.rows>
                    </flux:table>
                </section>

                <section id="listing-gallery" class="flex scroll-mt-6 flex-col gap-4">
                    <div>
                        <flux:heading size="lg" level="2">{{ __('Gallery') }}</flux:heading>
                        <flux:text class="mt-1">{{ __('Images, a video or a PDF brochure. The featured image leads the listing in the app.') }}</flux:text>
                    </div>

                    @if ($this->gallery->isEmpty())
                        @unless ($this->canEdit)
                            <flux:text class="py-8 text-center">{{ __('Nothing in the gallery yet.') }}</flux:text>
                        @endunless
                    @else
                        @if ($this->canEdit && $this->featuredImage === null)
                            <flux:text class="flex items-start gap-2" data-test="gallery-feature-hint" wire:key="gallery-feature-hint">
                                <flux:icon.star variant="mini" class="mt-0.5 shrink-0 text-zinc-400 dark:text-zinc-500" />
                                {{ $this->listing->item_type->needsFeaturedImage()
                                    ? __('Feature one of the images: it leads the listing in the app, and the listing cannot be sent without it.')
                                    : __('Feature one of the images if you want it to lead the listing in the app.') }}
                            </flux:text>
                        @endif

                        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3" wire:key="gallery-grid">
                            @foreach ($this->gallery as $media)
                                <flux:card class="flex flex-col gap-2 p-2!" wire:key="media-{{ $media->id }}">
                                    @if ($media->media_type === MediaType::Image)
                                        <x-tenant.listing-image
                                            :src="$media->url()"
                                            :alt="$media->description ?? ($media->featured_for_item_id !== null ? __(':item, the featured photo', ['item' => $this->listing->name]) : __(':item, photo :number', ['item' => $this->listing->name, 'number' => $loop->iteration]))"
                                            class="rounded-md"
                                        />
                                    @else
                                        <div class="flex aspect-video items-center justify-center rounded-md bg-zinc-100 dark:bg-white/10">
                                            <flux:icon :icon="$media->media_type === MediaType::Video ? 'film' : 'document-text'" />
                                        </div>
                                    @endif

                                    <div class="flex min-w-0 items-start gap-1">
                                        <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                                            <flux:text size="sm" class="truncate">{{ $media->file_name }}</flux:text>

                                            @if ($media->media_type === MediaType::Image)
                                                @if (filled($media->description))
                                                    <flux:text size="sm" class="line-clamp-2 text-zinc-800 dark:text-white" data-test="media-description">{{ $media->description }}</flux:text>
                                                @elseif ($this->canEdit)
                                                    <flux:text size="sm" class="italic">{{ __('Not described yet') }}</flux:text>
                                                @endif
                                            @endif
                                        </div>

                                        @if ($this->canEdit && $this->gallery->count() > 1)
                                            <div class="flex shrink-0">
                                                <flux:button size="xs" variant="subtle" icon="arrow-left" class="max-sm:size-11!" wire:click="moveMedia({{ $media->id }}, -1)" :disabled="$loop->first" :aria-label="__('Move :file earlier', ['file' => $media->file_name])" />
                                                <flux:button size="xs" variant="subtle" icon="arrow-right" class="max-sm:size-11!" wire:click="moveMedia({{ $media->id }}, 1)" :disabled="$loop->last" :aria-label="__('Move :file later', ['file' => $media->file_name])" />
                                            </div>
                                        @endif
                                    </div>

                                    <div class="flex flex-wrap items-center gap-1">
                                        @if ($media->featured_for_item_id !== null)
                                            <flux:badge color="zinc" size="sm">{{ __('Featured') }}</flux:badge>
                                        @elseif ($this->canEdit && $media->media_type === MediaType::Image)
                                            <flux:button size="xs" variant="subtle" class="max-sm:h-11! max-sm:px-3!" wire:click="feature({{ $media->id }})" data-readiness-control>{{ __('Feature') }}<span class="sr-only"> {{ $media->file_name }}</span></flux:button>
                                        @endif

                                        @if ($this->canEdit && $media->media_type === MediaType::Image)
                                            <flux:button size="xs" variant="subtle" class="max-sm:h-11! max-sm:px-3!" wire:click="describeMedia({{ $media->id }})">{{ filled($media->description) ? __('Edit description') : __('Describe') }}<span class="sr-only"> {{ $media->file_name }}</span></flux:button>
                                        @endif

                                        @if ($this->canEdit)
                                            <flux:button size="xs" variant="subtle" class="max-sm:h-11! max-sm:px-3!" wire:click="confirmRemoval('media', {{ $media->id }})">{{ __('Remove') }}<span class="sr-only"> {{ $media->file_name }}</span></flux:button>
                                        @endif
                                    </div>
                                </flux:card>
                            @endforeach
                        </div>
                    @endif

                    @if ($this->canEdit)
                        @php($galleryEmpty = $this->gallery->isEmpty())
                        @php($needsImage = $this->listing->item_type->needsFeaturedImage())

                        {{--
                            A drop zone around the file input (UX-8): a drop hands its files to the input, so Livewire uploads them as if chosen.
                            Two steps, each shown as it truly goes: sending the files here (the bar follows the bytes), then adding them to
                            the gallery one at a time (the bar counts the stored ones), since storing them sends each on to ImageKit.
                        --}}
                        <div
                            class="flex flex-col gap-3"
                            wire:key="gallery-drop-zone"
                            x-data="{
                                uploading: false,
                                progress: 0,
                                over: false,
                                total: 0,
                                stored: 0,
                                async addEach() {
                                    try {
                                        for (let index = 0; index < this.total; index++) {
                                            await this.$wire.addUpload(index)
                                            this.stored = index + 1
                                        }
                                    } finally {
                                        this.uploading = false
                                    }
                                },
                            }"
                            x-on:livewire-upload-start="uploading = true; progress = 0; stored = 0; total = $event.target.files.length"
                            x-on:livewire-upload-finish="addEach()"
                            x-on:livewire-upload-cancel="uploading = false"
                            x-on:livewire-upload-error="uploading = false"
                            x-on:livewire-upload-progress="progress = $event.detail.progress"
                        >
                            <label
                                @class([
                                    'flex cursor-pointer flex-col items-center justify-center gap-2 rounded-xl border border-dashed border-zinc-300 bg-white px-6 text-center transition-colors hover:border-zinc-400 hover:bg-zinc-50 has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-accent-content dark:border-white/20 dark:bg-white/5 dark:hover:border-white/30 dark:hover:bg-white/10',
                                    'py-10' => $galleryEmpty,
                                    'py-6' => ! $galleryEmpty,
                                ])
                                x-bind:class="{ 'border-zinc-500! bg-zinc-50! dark:border-white/50! dark:bg-white/10!': over, 'pointer-events-none opacity-60': uploading }"
                                x-on:dragover.prevent="over = ! uploading"
                                x-on:dragleave="if (! $el.contains($event.relatedTarget)) over = false"
                                x-on:drop.prevent="over = false; if (! uploading && $event.dataTransfer.files.length) { $refs.input.files = $event.dataTransfer.files; $refs.input.dispatchEvent(new Event('change', { bubbles: true })) }"
                                data-test="gallery-drop-zone"
                            >
                                <flux:icon.arrow-up-tray class="text-zinc-400 dark:text-zinc-500" />
                                <span class="text-sm font-medium text-zinc-800 dark:text-white">{{ $galleryEmpty && $needsImage ? __('Add a featured image') : __('Add to the gallery') }}</span>
                                <flux:text size="sm" class="max-w-sm">
                                    {{ match (true) {
                                        ! $galleryEmpty => __('Drop more files here, or choose them.'),
                                        $needsImage => __('Drop photos here, or choose them, then feature one: it leads the listing in the app, and the listing cannot be sent without it.'),
                                        default => __('A visa needs no picture. To add one anyway, drop it here or choose it.'),
                                    } }}
                                </flux:text>
                                <flux:button as="div" size="sm" icon="photo" class="mt-1" aria-hidden="true">{{ __('Choose files') }}</flux:button>
                                <flux:text size="sm" id="listing-gallery-formats" class="mt-1">{{ __('PNG, JPEG or WebP up to 5 MB, MP4 up to 50 MB, PDF up to 10 MB.') }}</flux:text>
                                <input
                                    x-ref="input"
                                    type="file"
                                    wire:model="uploads"
                                    multiple
                                    accept="image/png,image/jpeg,image/webp,video/mp4,application/pdf"
                                    class="sr-only"
                                    aria-label="{{ __('Add to the gallery') }}"
                                    aria-describedby="listing-gallery-formats"
                                    x-bind:disabled="uploading"
                                    @if ($needsImage && ! $this->gallery->contains('media_type', MediaType::Image)) data-readiness-control @endif
                                />
                            </label>

                            <div x-show="uploading && progress < 100" style="display: none" class="flex items-center gap-3">
                                <flux:progress x-bind:value="progress" class="flex-1" :aria-label="__('Sending')" />
                                <flux:text size="sm" class="tabular-nums" aria-hidden="true" x-text="`${progress}%`"></flux:text>
                            </div>

                            <div x-show="uploading && progress >= 100" style="display: none" class="flex flex-col gap-2" data-test="gallery-adding">
                                <flux:progress x-show="total > 1" x-bind:value="Math.round(stored / total * 100)" :aria-label="__('Added to the gallery')" />
                                <div class="flex items-center gap-2" role="status">
                                    <flux:icon.loading variant="mini" class="text-zinc-500 dark:text-zinc-400" />
                                    <flux:text
                                        size="sm"
                                        class="tabular-nums"
                                        x-text="total > 1
                                            ? @js(__('Adding :current of :total to the gallery…')).replace(':current', Math.min(stored + 1, total)).replace(':total', total)
                                            : @js(__('Adding to the gallery…'))"
                                    ></flux:text>
                                </div>
                            </div>

                            <flux:error name="uploads" />
                        </div>
                    @endif
                </section>
            @endif
        </div>
    </div>

    @if ($this->listing?->item_status->isEditable())
        @can('submit', $this->listing)
            {{-- On a phone the aside scrolls away above the form, so sending rides along the bottom edge, hidden while the aside's own Send is on screen. --}}
            <div
                class="sticky bottom-0 z-10 -mx-gutter -mt-4 border-t border-zinc-200 bg-ground px-gutter py-3 lg:hidden dark:border-white/10"
                data-test="send-bar"
                x-data="{ asideSendSeen: false }"
                x-on:listing-send-seen.window="asideSendSeen = $event.detail"
                x-show="! asideSendSeen"
            >
                <x-tenant.listing-send-button :ready="$this->isReadyToSend" :publishes-at-once="$this->publishesAtOnce" :done="$this->readinessDone" :total="count($this->readiness)" :next="$this->firstStillNeeded" described-by="listing-send-help" />
            </div>
        @endif
    @endif

    {{-- The modals sit outside the flex flow: as flex items, each closed one would still add a gap below the page. --}}
    <div class="absolute">
        @if ($this->listing)
            @if ($this->listing->item_status->isEditable())
                @can('submit', $this->listing)
                    <flux:modal name="send-listing" class="md:w-[28rem]">
                        <form wire:submit="submit" class="space-y-6">
                            <div>
                                <flux:heading size="lg">{{ $this->publishesAtOnce ? __('Publish :item now?', ['item' => $this->listing->name]) : __('Send :item for approval?', ['item' => $this->listing->name]) }}</flux:heading>
                                <flux:text class="mt-2">
                                    @if ($this->publishesAtOnce)
                                        {{ __('Your agency asks for no approval, so it goes on sale in the app at once.') }}
                                    @elseif ($this->approvesAsSent)
                                        {{ __('As a manager, sending it approves it. It goes on sale once you publish it.') }}
                                    @else
                                        {{ __('A manager reviews it before it goes on sale. It cannot be changed while it waits.') }}
                                    @endif
                                    {{ __('Your edits on this page are saved first.') }}
                                </flux:text>
                            </div>

                            <div class="flex justify-end gap-2">
                                <flux:modal.close>
                                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                                </flux:modal.close>

                                <flux:button type="submit" variant="primary">{{ $this->publishesAtOnce ? __('Publish now') : __('Send for approval') }}</flux:button>
                            </div>
                        </form>
                    </flux:modal>
                @endcan
            @endif

            @if (in_array($this->listing->item_status, [ItemStatus::Pending, ItemStatus::Approved], true))
                @can('decide', $this->listing)
                    <flux:modal name="reject-listing" class="md:w-[28rem]">
                        <form wire:submit="reject" class="space-y-6">
                            <div>
                                <flux:heading size="lg">{{ __('Send :item back?', ['item' => $this->listing->name]) }}</flux:heading>
                                <flux:text class="mt-2">{{ __('It goes back to its writer, who can edit it and send it again. They see your reason, and it is kept in the audit log.') }}</flux:text>
                            </div>

                            <flux:textarea wire:model="rejection_reason" :label="__('What to change')" rows="3" required />

                            <flux:error name="status" />

                            <div class="flex justify-end gap-2">
                                <flux:modal.close>
                                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                                </flux:modal.close>

                                <flux:button type="submit" variant="danger">{{ __('Send back') }}</flux:button>
                            </div>
                        </form>
                    </flux:modal>
                @endcan
            @endif

            @if ($this->listing->item_status === ItemStatus::Pending)
                @can('publish', $this->listing)
                    <flux:modal name="approve-publish-listing" class="md:w-[28rem]">
                        <form wire:submit="approveAndPublish" class="space-y-6">
                            <div>
                                <flux:heading size="lg">{{ __('Approve :item and put it on sale?', ['item' => $this->listing->name]) }}</flux:heading>
                                <flux:text class="mt-2">{{ __('Customers see it in the app straight away and can book it.') }}</flux:text>
                            </div>

                            <flux:error name="status" />

                            <div class="flex justify-end gap-2">
                                <flux:modal.close>
                                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                                </flux:modal.close>

                                <flux:button type="submit" variant="primary">{{ __('Approve & publish') }}</flux:button>
                            </div>
                        </form>
                    </flux:modal>
                @endcan
            @endif

            @if ($this->listing->item_status === ItemStatus::Approved)
                @can('publish', $this->listing)
                    <flux:modal name="publish-listing" class="md:w-[28rem]">
                        <form wire:submit="publish" class="space-y-6">
                            <div>
                                <flux:heading size="lg">{{ __('Put :item on sale?', ['item' => $this->listing->name]) }}</flux:heading>
                                <flux:text class="mt-2">{{ __('Customers see it in the app straight away and can book it.') }}</flux:text>
                            </div>

                            <flux:error name="status" />

                            <div class="flex justify-end gap-2">
                                <flux:modal.close>
                                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                                </flux:modal.close>

                                <flux:button type="submit" variant="primary">{{ __('Publish') }}</flux:button>
                            </div>
                        </form>
                    </flux:modal>
                @endcan
            @endif

            @if ($this->listing->item_status === ItemStatus::Published)
                @can('publish', $this->listing)
                    <flux:modal name="unpublish-listing" class="md:w-[28rem]">
                        <form wire:submit="unpublish" class="space-y-6">
                            <div>
                                <flux:heading size="lg">{{ __('Take :item off sale?', ['item' => $this->listing->name]) }}</flux:heading>
                                <flux:text class="mt-2">{{ __('Customers can no longer find or book it in the app. Bookings already made stand. It stays approved, so you can put it back on sale, or send it back to its writer for changes.') }}</flux:text>
                            </div>

                            <div class="flex justify-end gap-2">
                                <flux:modal.close>
                                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                                </flux:modal.close>

                                <flux:button type="submit" variant="danger">{{ __('Take off sale') }}</flux:button>
                            </div>
                        </form>
                    </flux:modal>
                @endcan
            @endif

            <flux:modal name="confirm-removal" class="md:w-[28rem]">
                @if ($this->removal)
                    <form wire:submit="remove" class="space-y-6">
                        <div>
                            <flux:heading size="lg">{{ $this->removal['heading'] }}</flux:heading>
                            <flux:text class="mt-2">{{ $this->removal['text'] }}</flux:text>
                        </div>

                        <div class="flex justify-end gap-2">
                            <flux:modal.close>
                                <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                            </flux:modal.close>

                            <flux:button type="submit" variant="danger">{{ $this->removal['button'] }}</flux:button>
                        </div>
                    </form>
                @endif
            </flux:modal>

            <flux:modal name="describe-media" class="md:w-[32rem]">
                <form wire:submit="saveDescription" class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ __('Describe this photo') }}</flux:heading>
                        <flux:text class="mt-2">{{ __('Say what it shows, as you would to someone who cannot see it. Screen readers read it aloud in place of the photo.') }}</flux:text>
                    </div>

                    <flux:textarea wire:model="media_description" :label="__('What the photo shows')" :placeholder="__('Snow lanterns along the Otaru canal at dusk')" rows="3" maxlength="255" />

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button type="submit" variant="primary">{{ __('Save description') }}</flux:button>
                    </div>
                </form>
            </flux:modal>

            <flux:modal name="stop-form" class="md:w-[32rem]">
                <form wire:submit="saveStop" class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ $stop_id ? __('Change this stop') : __('Add a stop') }}</flux:heading>
                        <flux:text class="mt-2">{{ __('Where the tour goes, and when. Place it on the map from the Map page.') }}</flux:text>
                    </div>

                    <flux:input wire:model="stop_location" :label="__('Place')" :placeholder="__('Tokyo')" required />
                    <flux:input wire:model="stop_country_code" :label="__('Country code')" :placeholder="__('JP')" maxlength="2" />

                    <div class="grid gap-4 sm:grid-cols-2">
                        <flux:input wire:model="stop_starts_on" type="date" :label="__('From')" />
                        <flux:input wire:model="stop_ends_on" type="date" :label="__('To')" />
                    </div>

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button type="submit" variant="primary">{{ __('Save stop') }}</flux:button>
                    </div>
                </form>
            </flux:modal>

            <flux:modal name="question-form" class="md:w-[32rem]">
                <form wire:submit="saveQuestion" class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ $question_id ? __('Change this question') : __('Add a question') }}</flux:heading>
                        <flux:text class="mt-2">{{ __('Asked when the guest books. Answers already given keep the wording they were asked in.') }}</flux:text>
                    </div>

                    <flux:input wire:model="question_label" :label="__('Question')" :placeholder="__('Passport number')" required />

                    <flux:select wire:model.live="question_type" :label="__('Answer')">
                        @foreach (BookingQuestionType::cases() as $type)
                            <flux:select.option :value="$type->value">{{ $type->label() }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    @if ($question_type === BookingQuestionType::Choice->value)
                        <flux:textarea wire:model="question_choices" :label="__('Choices')" :description="__('One per line, at least two.')" rows="4" required />
                    @endif

                    <flux:switch wire:model="question_is_required" :label="__('The guest must answer')" />

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button type="submit" variant="primary">{{ __('Save question') }}</flux:button>
                    </div>
                </form>
            </flux:modal>

            <flux:modal name="option-form" class="md:w-[32rem]">
                <form wire:submit="saveOption" class="space-y-6">
                    <div>
                        <flux:heading size="lg">{{ $option_id ? __('Change this option') : __('Add an option') }}</flux:heading>
                        <flux:text class="mt-2">{{ __('Prices are in :currency.', ['currency' => $this->agency->currency ?? 'PHP']) }}</flux:text>
                    </div>

                    <flux:input wire:model="option_name" :label="__('Name')" :placeholder="__('Standard seat')" required />
                    <flux:textarea wire:model="option_description" :label="__('Description')" rows="2" />

                    <flux:select wire:model.live="option_availability_mode" :label="__('Availability')" :disabled="$option_id !== null" :description="$option_id ? __('An option\'s availability is fixed once it is added.') : null">
                        @foreach (AvailabilityMode::cases() as $mode)
                            @if ($mode !== AvailabilityMode::Nightly || $this->itemType === ItemType::Hotel)
                                <flux:select.option :value="$mode->value">{{ $mode->label() }}</flux:select.option>
                            @endif
                        @endforeach
                    </flux:select>

                    <flux:input wire:model="option_price" :label="$option_availability_mode === AvailabilityMode::Nightly->value ? __('Price per night') : __('Price')" inputmode="decimal" required />

                    @if ($option_availability_mode === AvailabilityMode::Nightly->value)
                        <div class="grid gap-4 sm:grid-cols-2">
                            <flux:input wire:model="option_min_nights" type="number" min="1" :label="__('Shortest stay (nights)')" required />
                            <flux:input wire:model="option_max_nights" type="number" min="1" :label="__('Longest stay (nights)')" />
                        </div>
                    @endif

                    <flux:error name="option_availability_mode" />

                    <div class="flex justify-end gap-2">
                        <flux:modal.close>
                            <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                        </flux:modal.close>

                        <flux:button type="submit" variant="primary">{{ __('Save option') }}</flux:button>
                    </div>
                </form>
            </flux:modal>
        @endif
    </div>
</div>
