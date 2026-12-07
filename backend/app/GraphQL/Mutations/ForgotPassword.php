<?php

namespace App\GraphQL\Mutations;

use Illuminate\Support\Facades\Password;

final class ForgotPassword
{
    /**
     * @param  array{email: string}  $args
     */
    public function __invoke(mixed $root, array $args): bool
    {
        rescue(
            fn () => Password::broker()->sendResetLink([
                'email' => trim($args['email']),
            ]),
            report: true,
        );

        return true;
    }
}
