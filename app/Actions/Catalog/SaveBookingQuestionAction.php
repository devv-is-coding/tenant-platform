<?php

namespace App\Actions\Catalog;

use App\Enums\AuditAction;
use App\Enums\BookingQuestionType;
use App\Models\BookingQuestion;
use App\Models\Item;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator as ValidatorInstance;

/**
 * A listing's booking questions (CP-10, the capstone's `attributes` linked
 * through `item_attributes`): what the guest is asked when they book it,
 * each with a type, whether it must be answered, and for a choice question
 * the choices, one per line.
 *
 * The questions follow their listing, like its stops and options: added,
 * changed and removed only while it is a draft or was rejected, so what a
 * guest is asked was approved along with the rest. Answers already given
 * keep their own copy of the wording, so changing or removing a question
 * never changes a past booking. Each change is recorded against the listing.
 */
class SaveBookingQuestionAction
{
    /**
     * The most questions one listing asks.
     */
    public const MAX_QUESTIONS = 20;

    /**
     * The most choices one choice question offers.
     */
    public const MAX_CHOICES = 20;

    public function __construct(private AuditRecorder $auditRecorder) {}

    /**
     * Add a question after the listing's others.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function add(User $actor, Item $item, array $input): BookingQuestion
    {
        Gate::forUser($actor)->authorize('update', $item);

        if ($item->bookingQuestions()->count() >= self::MAX_QUESTIONS) {
            throw ValidationException::withMessages(['label' => __('A listing asks at most :max questions.', ['max' => self::MAX_QUESTIONS])]);
        }

        $validated = $this->validate($input);

        return DB::transaction(function () use ($actor, $item, $validated): BookingQuestion {
            $question = BookingQuestion::create([
                'item_id' => $item->id,
                'sequence' => BookingQuestion::nextSequenceFor($item),
                ...$this->attributes($validated),
            ]);

            $this->auditRecorder->recordTenantEvent(AuditAction::ItemUpdated, $actor, subject: $item, description: __('Question ":question" added to :item.', ['question' => $question->label, 'item' => $item->name]));

            return $question;
        });
    }

    /**
     * Change a question's wording, type, choices or whether it is required.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function update(User $actor, BookingQuestion $question, array $input): BookingQuestion
    {
        $item = $this->itemOf($question);
        Gate::forUser($actor)->authorize('update', $item);

        $validated = $this->validate($input);

        $question->update($this->attributes($validated));

        $this->auditRecorder->recordTenantEvent(AuditAction::ItemUpdated, $actor, subject: $item, description: __('Question ":question" on :item changed.', ['question' => $question->label, 'item' => $item->name]));

        return $question;
    }

    /**
     * Stop asking a question. Answers already given stay on their bookings.
     */
    public function remove(User $actor, BookingQuestion $question): void
    {
        $item = $this->itemOf($question);
        Gate::forUser($actor)->authorize('update', $item);

        $question->delete();

        $this->auditRecorder->recordTenantEvent(AuditAction::ItemUpdated, $actor, subject: $item, description: __('Question ":question" removed from :item.', ['question' => $question->label, 'item' => $item->name]));
    }

    /**
     * Get the rules for a question.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'label' => ['required', 'string', 'max:255'],
            'question_type' => ['required', Rule::enum(BookingQuestionType::class)],
            'is_required' => ['required', 'boolean'],
            'choices' => ['nullable', 'required_if:question_type,'.BookingQuestionType::Choice->value, 'string', 'max:5000'],
        ];
    }

    /**
     * Validate a question; a choice question needs at least two different
     * choices.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function validate(array $input): array
    {
        return Validator::make($input, $this->rules(), [
            'choices.required_if' => __('List the choices, one per line.'),
        ])->after(function (ValidatorInstance $validator): void {
            $data = $validator->getData();

            if ((int) ($data['question_type'] ?? 0) !== BookingQuestionType::Choice->value || $validator->errors()->has('choices')) {
                return;
            }

            $choices = $this->choices((string) ($data['choices'] ?? ''));

            if (count($choices) < 2) {
                $validator->errors()->add('choices', __('Give at least two different choices, one per line.'));
            } elseif (count($choices) > self::MAX_CHOICES) {
                $validator->errors()->add('choices', __('Offer at most :max choices.', ['max' => self::MAX_CHOICES]));
            } elseif (collect($choices)->contains(fn (string $choice): bool => mb_strlen($choice) > 100)) {
                $validator->errors()->add('choices', __('Keep each choice to 100 characters.'));
            }
        })->validate();
    }

    /**
     * Get the question's columns from the validated input.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private function attributes(array $validated): array
    {
        $type = BookingQuestionType::from((int) $validated['question_type']);

        return [
            'label' => trim((string) $validated['label']),
            'question_type' => $type,
            'is_required' => (bool) $validated['is_required'],
            'choices' => $type === BookingQuestionType::Choice ? $this->choices((string) $validated['choices']) : null,
        ];
    }

    /**
     * Split the choices into their different, non-empty lines.
     *
     * @return list<string>
     */
    private function choices(string $text): array
    {
        return array_values(array_unique(array_filter(
            array_map('trim', preg_split('/\R/', $text) ?: []),
            fn (string $line): bool => $line !== '',
        )));
    }

    /**
     * Get the listing the question belongs to.
     */
    private function itemOf(BookingQuestion $question): Item
    {
        return Item::query()->findOrFail($question->item_id);
    }
}
