<?php

namespace App\Actions\Fortify;

use App\Concerns\PasswordValidationRules;
use App\Events\PasswordChanged;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Laravel\Fortify\Contracts\ResetsUserPasswords;

class ResetUserPassword implements ResetsUserPasswords
{
    use PasswordValidationRules;

    /**
     * Validate and reset the user's forgotten password, and tell them in the
     * agency's feed when the reset happened on its domain (CP-9).
     *
     * @param  array<string, string>  $input
     */
    public function reset(User $user, array $input): void
    {
        Validator::make($input, [
            'password' => $this->passwordRules(),
        ])->validate();

        $user->forceFill([
            'password' => $input['password'],
        ])->save();

        PasswordChanged::dispatch($user);
    }
}
