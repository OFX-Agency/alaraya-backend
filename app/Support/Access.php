<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Runs a Laravel Policy check and stops with an HTTP 403 when it is denied.
 *
 * abort() (an HttpException) is used rather than Gate::authorize() (an
 * AuthorizationException) because the controllers' catch blocks and safeError()
 * already pass HttpExceptions through as 403; an AuthorizationException would be
 * turned into a 500 there.
 */
class Access
{
    public const DEFAULT_MESSAGE = 'ليس لديك صلاحية لتنفيذ هذه العملية.';

    public static function authorize(?User $user, string $ability, array $arguments): void
    {
        abort_unless($user, 403, self::DEFAULT_MESSAGE);
        $response = Gate::forUser($user)->inspect($ability, $arguments);
        abort_unless($response->allowed(), 403, $response->message() ?: self::DEFAULT_MESSAGE);
    }
}
