<?php

namespace App\GraphQL\Mutations;

use App\Models\User;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

final class DismissCalibrationNotice
{
    /**
     * @param  array<string, mixed>  $args
     */
    public function __invoke(mixed $root, array $args, GraphQLContext $context): User
    {
        $user = $context->user();
        assert($user instanceof User);

        $user->forceFill([
            'calibration_dismissed_at' => now(),
        ])->save();

        return $user->fresh();
    }
}
