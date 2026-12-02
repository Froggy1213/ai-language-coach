<?php

namespace App\Assessments;

use App\Enums\AssessmentStatus;
use App\Enums\LevelSource;
use App\Grammar\RoadmapGenerator;
use App\GraphQL\Subscriptions\AssessmentReady;
use App\Models\Assessment;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Nuwave\Lighthouse\Subscriptions\Contracts\BroadcastsSubscriptions;
use Throwable;

/**
 * Evaluates a completed adaptive voice placement interview and broadcasts `assessmentReady`.
 */
final class AnalyzeInterviewAssessment implements ShouldQueue
{
    use Dispatchable;
    use Queueable;
    use SerializesModels;

    public int $timeout = 180;

    public int $tries = 3;

    /**
     * @var list<int>
     */
    public array $backoff = [15, 60];

    public function __construct(public readonly Assessment $assessment) {}

    public function handle(
        CefrAssessor $assessor,
        RoadmapGenerator $roadmaps,
        BroadcastsSubscriptions $broadcasts,
    ): void {
        $assessment = $this->assessment->fresh();

        if (! $assessment instanceof Assessment || $assessment->status !== AssessmentStatus::Processing) {
            return;
        }

        $user = $assessment->user;

        if (! $user instanceof User) {
            return;
        }

        $raw = is_array($assessment->raw_data) ? $assessment->raw_data : [];
        $dialogueText = $this->formatDialogue($raw);

        if ($dialogueText === '') {
            $assessment->update([
                'status' => AssessmentStatus::Failed,
                'raw_data' => array_merge($raw, ['error' => 'No learner utterances recorded in interview.']),
            ]);

            $this->broadcast($broadcasts, $assessment->refresh());

            return;
        }

        $durationSeconds = isset($raw['duration_seconds']) && is_numeric($raw['duration_seconds'])
            ? (int) $raw['duration_seconds']
            : null;

        $result = $assessor->assessInterview($dialogueText, $user, $durationSeconds);

        DB::transaction(function () use ($assessment, $user, $result, $roadmaps, $raw): void {
            $user->forceFill([
                'current_level' => $result->level,
                'level_source' => LevelSource::VoiceInterview,
                'level_placed_at' => now(),
                'previous_level' => null,
                'last_calibrated_at' => null,
                'calibration_dismissed_at' => null,
            ])->save();

            $roadmaps->regenerate($user->refresh());

            $assessment->update([
                'status' => AssessmentStatus::Done,
                'cefr_level' => $result->level,
                'raw_data' => array_merge($raw, [
                    'analysis' => $result->toArray(),
                ]),
            ]);
        });

        $this->broadcast($broadcasts, $assessment->refresh());
    }

    public function failed(?Throwable $exception, ?BroadcastsSubscriptions $broadcasts = null): void
    {
        $assessment = $this->assessment->fresh();

        if (! $assessment instanceof Assessment || $assessment->status !== AssessmentStatus::Processing) {
            return;
        }

        $assessment->update([
            'status' => AssessmentStatus::Failed,
            'raw_data' => array_merge($assessment->raw_data ?? [], [
                'error' => $exception?->getMessage(),
            ]),
        ]);

        $this->broadcast($broadcasts ?? app(BroadcastsSubscriptions::class), $assessment->refresh());
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function formatDialogue(array $raw): string
    {
        $dialogue = $raw['dialogue'] ?? null;

        if (is_array($dialogue) && $dialogue !== []) {
            $lines = [];
            $hasLearnerLine = false;

            foreach ($dialogue as $turn) {
                if (! is_array($turn)) {
                    continue;
                }

                $text = trim((string) ($turn['text'] ?? ''));
                if ($text === '') {
                    continue;
                }

                $role = ($turn['role'] ?? 'user') === 'assistant' ? 'Agent' : 'Learner';
                if ($role === 'Learner') {
                    $hasLearnerLine = true;
                }

                $lines[] = "{$role}: {$text}";
            }

            if ($hasLearnerLine) {
                return implode("\n", $lines);
            }
        }

        $fallback = trim((string) ($raw['transcript'] ?? ''));

        return $fallback !== '' ? "Learner: {$fallback}" : '';
    }

    private function broadcast(BroadcastsSubscriptions $broadcasts, Assessment $assessment): void
    {
        try {
            $broadcasts->broadcast(new AssessmentReady, 'assessmentReady', $assessment);
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
