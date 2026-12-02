<?php

namespace App\Assessments;

use App\Enums\LevelSource;
use App\Enums\VoiceSessionKind;
use App\Enums\VoiceSessionStatus;
use App\Grammar\RoadmapGenerator;
use App\Models\User;
use App\Models\VoiceSession;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Continuously calibrates a learner's CEFR level after their first N real
 * voice sessions (lessons or scenarios) when they have not yet been calibrated.
 */
final class LevelCalibrator
{
    public function __construct(
        private readonly CefrAssessor $assessor,
        private readonly RoadmapGenerator $roadmaps,
    ) {}

    public function evaluateIfReady(User $user): void
    {
        if ($user->level_source === null || $user->level_source === LevelSource::Calibrated) {
            return;
        }

        $threshold = (int) config('assessments.calibration.session_threshold', 3);
        if ($threshold <= 0) {
            return;
        }

        $query = $user->voiceSessions()
            ->whereIn('kind', [VoiceSessionKind::Lesson, VoiceSessionKind::Scenario])
            ->where('status', VoiceSessionStatus::Completed)
            ->orderBy('id');

        if ($user->level_placed_at !== null) {
            $query->where('created_at', '>=', $user->level_placed_at);
        }

        $sessions = $query->get();

        $utterancesBySession = [];
        foreach ($sessions as $session) {
            /** @var VoiceSession $session */
            $utterances = $session->learnerUtterances();
            if ($utterances !== []) {
                $utterancesBySession[] = implode(' ', $utterances);
            }
        }

        if (count($utterancesBySession) < $threshold) {
            return;
        }

        $combinedTranscript = implode("\n\n", $utterancesBySession);

        try {
            $result = $this->assessor->assessCalibration($combinedTranscript, $user, count($utterancesBySession));
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        DB::transaction(function () use ($user, $result): void {
            $lockedUser = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->first();

            if (! $lockedUser instanceof User) {
                return;
            }

            if ($lockedUser->level_source === null || $lockedUser->level_source === LevelSource::Calibrated) {
                return;
            }

            $previousLevel = $lockedUser->current_level;

            if ($result->level === $previousLevel) {
                $lockedUser->forceFill([
                    'level_source' => LevelSource::Calibrated,
                ])->save();

                return;
            }

            $lockedUser->forceFill([
                'previous_level' => $previousLevel,
                'current_level' => $result->level,
                'level_source' => LevelSource::Calibrated,
                'last_calibrated_at' => now(),
                'calibration_dismissed_at' => null,
            ])->save();

            $this->roadmaps->recalibrate($lockedUser->refresh(), $result->level, $previousLevel);
        });
    }
}
