<?php

namespace App\Http\Requests\Api\V1;

use App\Models\Settings;
use App\Services\Booking\BookingDraftLine;
use App\ValueObjects\DateRange;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * A customer booking from the app: one or more lines, each an option of a
 * published listing, how many, the stay for a room or the day for another
 * listing's fixed-capacity option (`starts_on` alone), the guests, and the
 * answers to the listing's booking questions keyed by question id (CP-10).
 * BookingService checks the answers and the stock by the desk's own rules.
 */
class StoreBookingRequest extends FormRequest
{
    /**
     * The most lines one booking takes.
     */
    public const MAX_LINES = 10;

    /**
     * The `customer` middleware has already decided who may.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'lines' => ['required', 'array', 'min:1', 'max:'.self::MAX_LINES],
            'lines.*.option_id' => ['required', 'integer'],
            'lines.*.quantity' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'lines.*.starts_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'required_with:lines.*.ends_on', 'after_or_equal:'.Settings::current()->today()],
            'lines.*.ends_on' => ['sometimes', 'nullable', 'date_format:Y-m-d', 'after:lines.*.starts_on'],
            'lines.*.adults' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'lines.*.kids' => ['sometimes', 'integer', 'min:0', 'max:50'],
            'lines.*.answers' => ['sometimes', 'array'],
        ];
    }

    /**
     * Get the messages for the rules, worded as at the desk.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['lines.*.starts_on.after_or_equal' => __('The booking cannot start in the past.')];
    }

    /**
     * The validated lines as the booking engine takes them.
     *
     * @return list<BookingDraftLine>
     */
    public function draftLines(): array
    {
        /** @var list<array{option_id: int|string, quantity?: int|string, starts_on?: string|null, ends_on?: string|null, adults?: int|string, kids?: int|string, answers?: array<int|string, mixed>}> $lines */
        $lines = $this->validated('lines');

        return array_map(fn (array $line): BookingDraftLine => new BookingDraftLine(
            optionId: (int) $line['option_id'],
            quantity: (int) ($line['quantity'] ?? 1),
            stay: isset($line['starts_on']) ? DateRange::of($line['starts_on'], $line['ends_on'] ?? $line['starts_on']) : null,
            adults: (int) ($line['adults'] ?? 1),
            kids: (int) ($line['kids'] ?? 0),
            answers: $line['answers'] ?? [],
        ), $lines);
    }

    /**
     * The option ids the lines name, by line index.
     *
     * @return array<int, int>
     */
    public function optionIds(): array
    {
        return array_map(fn (BookingDraftLine $line): int => $line->optionId, $this->draftLines());
    }
}
