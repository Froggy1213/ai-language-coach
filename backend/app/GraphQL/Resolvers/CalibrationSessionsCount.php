<?php

namespace App\GraphQL\Resolvers;

use App\Models\User;

final class CalibrationSessionsCount
{
    /**
     * @param  array<string, mixed>  $args
     */
    public function __invoke(User $user, array $args): int
    {
        return $user->qualifyingCalibrationSessionsCount();
    }
}
