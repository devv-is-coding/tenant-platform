<?php

namespace App\Actions\Customers;

use App\Concerns\ProfileValidationRules;
use App\Enums\AuditAction;
use App\Enums\Role;
use App\Models\Booking;
use App\Models\User;
use App\Services\Audit\AuditRecorder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Registers a guest who walked in, from the desk, so staff can book for them
 * (CP-2, the capstone's `register_walkin_guest`): a customer of this agency,
 * whose email is taken as verified because staff vouch for them, with a
 * random password nobody is shown. The guest sets their own through "forgot
 * password" when they first sign in to the agency's app.
 *
 * The username comes from the email's local part, with a number added until
 * it is free (deleted accounts included, as they keep theirs). An email
 * already on the platform is refused: a customer belongs to one agency, and
 * moves only by a transfer the old one releases.
 */
class RegisterWalkInGuestAction
{
    use ProfileValidationRules;

    public function __construct(private AuditRecorder $auditRecorder) {}

    /**
     * Register the guest in the current agency.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    public function handle(User $actor, array $input): User
    {
        Gate::forUser($actor)->authorize('createAtDesk', Booking::class);

        $validated = Validator::make($input, $this->rules(), $this->messages())->validate();

        $guest = User::create([
            'username' => $this->freeUsername($validated['email']),
            'email' => $validated['email'],
            'password' => Str::password(32),
            'first_name' => $validated['first_name'],
            'middle_name' => ($validated['middle_name'] ?? null) ?: null,
            'last_name' => $validated['last_name'],
            'contact_number' => ($validated['contact_number'] ?? null) ?: null,
            'role' => Role::Customer,
            'tenant_id' => tenant()?->getTenantKey(),
            'is_active' => true,
        ]);

        $guest->forceFill(['email_verified_at' => now()])->save();

        $this->auditRecorder->recordTenantEvent(AuditAction::UserCreated, $actor, __(':name was registered at the desk as a walk-in guest.', ['name' => $guest->full_name]), subject: $guest);

        return $guest;
    }

    /**
     * Get the rules for a walk-in guest's details. Public so the desk's form
     * can check them a step at a time.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'first_name' => $this->givenNameRules(),
            'middle_name' => ['nullable', 'string', 'max:255'],
            'last_name' => $this->givenNameRules(),
            'email' => $this->emailRules(),
            'contact_number' => ['nullable', 'string', 'max:20'],
        ];
    }

    /**
     * Get the messages for the walk-in guest rules.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.unique' => __('This email already has an account. If they are your customer, find them instead; a customer of another agency must move to yours first.'),
        ];
    }

    /**
     * The email's local part as a username, with a number added until no
     * account has it.
     */
    private function freeUsername(string $email): string
    {
        $base = Str::of($email)->before('@')->replaceMatches('/[^A-Za-z0-9_-]/', '')->limit(40, '')->toString() ?: 'guest';
        $username = $base;

        for ($suffix = 2; User::withTrashed()->where('username', $username)->exists(); $suffix++) {
            $username = $base.$suffix;
        }

        return $username;
    }
}
