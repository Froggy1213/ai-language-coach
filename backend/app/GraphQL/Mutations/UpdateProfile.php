<?php

namespace App\GraphQL\Mutations;

use App\Models\User;
use App\Privacy\PasswordMismatch;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Hash;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

final class UpdateProfile
{
    /**
     * @param  array{name: string, email: string, currentPassword?: string|null}  $args
     */
    public function __invoke(mixed $root, array $args, GraphQLContext $context): User
    {
        $user = $context->user();
        assert($user instanceof User);

        $name = trim($args['name']);
        $email = trim($args['email']);
        $emailChanged = mb_strtolower($user->email) !== mb_strtolower($email);

        if ($emailChanged) {
            $currentPassword = (string) ($args['currentPassword'] ?? '');

            if ($currentPassword === '' || ! Hash::check($currentPassword, $user->password)) {
                $exception = new PasswordMismatch('Current password is required to change your email address.');

                throw new Error(
                    $exception->getMessage(),
                    extensions: ['code' => 'PASSWORD_MISMATCH'],
                    previous: $exception,
                );
            }

            $user->email_verified_at = null;
        }

        $user->forceFill([
            'name' => $name,
            'email' => $email,
        ])->save();

        if ($emailChanged) {
            rescue(fn () => $user->sendEmailVerificationNotification(), report: true);
        }

        return $user->refresh();
    }
}
