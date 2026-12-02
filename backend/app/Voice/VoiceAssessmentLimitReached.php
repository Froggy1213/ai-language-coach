<?php

namespace App\Voice;

use GraphQL\Error\ClientAware;
use RuntimeException;

/**
 * The learner has reached their daily cap on placement voice interviews.
 */
final class VoiceAssessmentLimitReached extends RuntimeException implements ClientAware
{
    public function isClientSafe(): bool
    {
        return true;
    }

    public static function forLimit(int $limit): self
    {
        $unit = $limit === 1 ? 'interview' : 'interviews';

        return new self("Daily placement interview limit reached ({$limit} {$unit} per day). Please try again tomorrow.");
    }
}
