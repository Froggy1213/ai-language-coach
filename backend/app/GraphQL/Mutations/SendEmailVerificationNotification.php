<?php

namespace App\GraphQL\Mutations;

use App\Models\User;
use GraphQL\Error\Error;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;
use Throwable;

final class SendEmailVerificationNotification
{
    /**
     * @param  array<string, mixed>  $args
     */
    public function __invoke(mixed $root, array $args, GraphQLContext $context): bool
    {
        $user = $context->user();
        assert($user instanceof User);

        if ($user->hasVerifiedEmail()) {
            return true;
        }

        try {
            $user->sendEmailVerificationNotification();
        } catch (Throwable $e) {
            report($e);

            throw new Error(
                'Failed to send verification email.',
                extensions: ['code' => 'MAIL_DELIVERY_FAILED'],
            );
        }

        return true;
    }
}
