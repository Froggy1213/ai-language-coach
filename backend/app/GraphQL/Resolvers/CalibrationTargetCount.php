<?php

namespace App\GraphQL\Resolvers;

use App\Models\User;

final class CalibrationTargetCount
{
    /**
     * @param  array<string, mixed>  $args
     */
    public function __invoke(User $user, array $args): int
    {
        return (int) config('assessments.calibration.session_threshold', 3);
    }
}
