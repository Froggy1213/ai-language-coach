<?php

namespace App\Voice;

use App\Assessments\AnalyzeInterviewAssessment;
use App\Enums\AssessmentStatus;
use App\Enums\VoiceSessionFailReason;
use App\Enums\VoiceSessionStatus;
use App\Mistakes\AnalyzeVoiceSessionMistakes;
use App\Models\Assessment;
use App\Models\VoiceSession;
use App\Observability\PublishSessionMetrics;
use App\Observability\PublishTurnMetrics;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Moves a voice session between states exactly once (plan §5).
 *
 * Every transition is written as a conditional UPDATE guarded by the status it
 * expects to find, and the transitions are only applied from the states that
 * legitimately precede them. That is what makes the endpoints idempotent: a
 * retried `room_finished` matches no rows, changes nothing, and leaves a
 * completed session completed instead of resurrecting it as abandoned.
 *
 * Reading the row under `lockForUpdate` and then writing inside the same
 * transaction keeps two deliveries of the same event from both deciding the
 * transition applies.
 */
final class VoiceSessionLifecycle
{
    /**
     * The agent joined the room during start-up, so the reserved session is
     * ready for the learner.
     */
    public function activate(int $sessionId): bool
    {
        return $this->transitionById(
            $sessionId,
            from: [VoiceSessionStatus::Pending],
            to: VoiceSessionStatus::Active,
        );
    }

    /**
     * The learner or the agent actually entered the room, so the conversation
     * is live and the session is no longer merely reserved.
     */
    public function participantJoined(string $roomName): bool
    {
        return $this->transition(
            $roomName,
            from: [VoiceSessionStatus::Pending],
            to: VoiceSessionStatus::Active,
        );
    }

    /**
     * The room closed. Why it closed is what separates the two terminal states
     * plan §3 distinguishes:
     *
     * - `ROOM_END_API_DELETE` — the agent finished its scenario and closed the
     *   room itself, so the lesson ran to the end: `completed`.
     * - `ROOM_END_IDLE_TIMEOUT` — the room sat empty past its timeout, which
     *   means the learner walked away: `abandoned`.
     * - `ROOM_END_SERVER_SHUTDOWN` / `ROOM_END_OPEN_FAILED` — infrastructure,
     *   not the learner: `failed`, with the reason preserved.
     *
     * An unrecognised or absent reason is treated as `completed`: a scenario
     * that reached its end must not be recorded as an abandonment.
     */
    public function finished(string $roomName, ?string $reason, ?int $durationSeconds = null): bool
    {
        [$status, $failReason] = match ($reason) {
            'ROOM_END_IDLE_TIMEOUT' => [VoiceSessionStatus::Abandoned, null],
            'ROOM_END_SERVER_SHUTDOWN' => [VoiceSessionStatus::Failed, VoiceSessionFailReason::LivekitServerShutdown->value],
            'ROOM_END_OPEN_FAILED' => [VoiceSessionStatus::Failed, VoiceSessionFailReason::LivekitRoomOpenFailed->value],
            default => [VoiceSessionStatus::Completed, null],
        };

        return $this->transition(
            $roomName,
            from: [VoiceSessionStatus::Pending, VoiceSessionStatus::Active],
            to: $status,
            attributes: array_filter([
                'fail_reason' => $failReason,
                'duration_sec' => $durationSeconds,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    /**
     * The learner pressed "finish", so the conversation ended deliberately
     * rather than by walking away.
     *
     * Used by the `finishVoiceSession` resolver once the learner has left the
     * room. Recording the outcome here is what keeps a normally finished lesson
     * from being written down as an abandonment when the room eventually times
     * out.
     */
    public function completed(int $sessionId, ?int $durationSeconds = null): bool
    {
        return $this->transitionById(
            $sessionId,
            from: [VoiceSessionStatus::Pending, VoiceSessionStatus::Active],
            to: VoiceSessionStatus::Completed,
            attributes: array_filter([
                'duration_sec' => $durationSeconds,
            ], static fn (mixed $value): bool => $value !== null),
        );
    }

    /**
     * The session's room is stale: it still says `active` (or `pending`), but
     * LiveKit reports no agent participant in it, so there is nobody left to
     * talk to.
     *
     * Used by the idempotency guard in `requestVoiceToken` when the learner's
     * current session points at a room whose agent has exited. Marking it here
     * is what lets the next attempt open a fresh room instead of handing back a
     * silent one.
     */
    public function abandoned(int $sessionId): bool
    {
        return $this->transitionById(
            $sessionId,
            from: [VoiceSessionStatus::Pending, VoiceSessionStatus::Active],
            to: VoiceSessionStatus::Abandoned,
        );
    }

    /**
     * The agent hit an STT/TTS/LLM failure and said so itself before
     * disconnecting (plan §5). LiveKit never sees this — a broken provider
     * stream is not a room event — which is why it has its own endpoint.
     *
     * Only a session that is still in flight can fail: a session already marked
     * completed by a webhook that arrived first must not be downgraded.
     */
    public function failed(int $sessionId, VoiceSessionFailReason|string $reason): bool
    {
        return $this->transitionById(
            $sessionId,
            from: [VoiceSessionStatus::Pending, VoiceSessionStatus::Active],
            to: VoiceSessionStatus::Failed,
            attributes: ['fail_reason' => $reason instanceof VoiceSessionFailReason ? $reason->value : $reason],
        );
    }

    /**
     * Records latency metrics and transcript for a single conversational turn (plan §5).
     *
     * Idempotent: redelivered turns with the same turn_id update the turn in place
     * rather than appending a duplicate.
     *
     * Terminal sessions (completed, abandoned, failed) accept turns so in-flight
     * turn telemetry is not dropped if room closure races ahead of the agent's HTTP report.
     *
     * @param  array{turn_id: string, transcript: ?string, stt_final: ?float, llm_first_token: ?float, tts_first_chunk: ?float, total_turnaround: ?float}  $turn
     * @return bool whether the session exists and the turn was recorded
     */
    public function recordTurn(int $sessionId, array $turn): bool
    {
        return DB::transaction(function () use ($sessionId, $turn): bool {
            $session = VoiceSession::query()
                ->where('id', $sessionId)
                ->lockForUpdate()
                ->first();

            if (! $session instanceof VoiceSession) {
                return false;
            }

            $turnId = (string) ($turn['turn_id'] ?? $turn['speech_id'] ?? '');
            $transcript = $session->transcript ?? [];
            if (! is_array($transcript)) {
                $transcript = [];
            }

            $updated = false;
            foreach ($transcript as $index => $item) {
                if (is_array($item) && (($item['turn_id'] ?? null) === $turnId || ($item['speech_id'] ?? null) === $turnId)) {
                    $transcript[$index] = array_merge($item, array_filter($turn, static fn (mixed $value): bool => $value !== null));
                    $updated = true;
                    break;
                }
            }

            if (! $updated) {
                $transcript[] = $turn;
            }

            $session->transcript = array_values($transcript);
            $session->save();

            $this->publishTurnMetrics($session, $turn);

            $turnTranscript = trim((string) ($turn['transcript'] ?? ''));
            $isLearnerUtterance = ($turnTranscript !== '') && (($turn['type'] ?? null) !== 'analysis');

            if ($session->status->isTerminal()
                && ! $session->isAssessment()
                && $isLearnerUtterance
                && ! $session->mistakes()->exists()
                && ! $session->hasAnalysisMarker()
            ) {
                $this->dispatchAnalysis($session);
            }

            return true;
        });
    }

    /**
     * @param  list<VoiceSessionStatus>  $from
     * @param  array<string, mixed>  $attributes
     * @return bool whether this delivery is the one that applied the transition
     */
    private function transition(string $roomName, array $from, VoiceSessionStatus $to, array $attributes = []): bool
    {
        return $this->applyTransition(
            VoiceSession::query()->where('room_name', $roomName),
            $from,
            $to,
            $attributes,
        );
    }

    /**
     * @param  list<VoiceSessionStatus>  $from
     * @param  array<string, mixed>  $attributes
     * @return bool whether this delivery is the one that applied the transition
     */
    private function transitionById(int $sessionId, array $from, VoiceSessionStatus $to, array $attributes = []): bool
    {
        return $this->applyTransition(
            VoiceSession::query()->where('id', $sessionId),
            $from,
            $to,
            $attributes,
        );
    }

    /**
     * @param  Builder<VoiceSession>  $query
     * @param  list<VoiceSessionStatus>  $from
     * @param  array<string, mixed>  $attributes
     * @return bool whether this delivery is the one that applied the transition
     */
    private function applyTransition(Builder $query, array $from, VoiceSessionStatus $to, array $attributes = []): bool
    {
        return DB::transaction(function () use ($query, $from, $to, $attributes): bool {
            $session = $query->lockForUpdate()->first();

            if (! $session instanceof VoiceSession || ! in_array($session->status, $from, true)) {
                return false;
            }

            if (
                $session->status === VoiceSessionStatus::Active
                && in_array($to, [VoiceSessionStatus::Failed, VoiceSessionStatus::Abandoned], true)
                && $session->duration_sec === null
                && ! array_key_exists('duration_sec', $attributes)
            ) {
                $maxSeconds = (int) config('voice.max_session_seconds', 900);
                $elapsed = max(0, (int) ($session->created_at?->diffInSeconds(Carbon::now()) ?? 0));
                $attributes['duration_sec'] = min($maxSeconds, $elapsed);
            }

            $session->fill($attributes);
            $session->status = $to;
            $session->save();

            if ($to === VoiceSessionStatus::Failed) {
                Log::warning('Voice session failed.', [
                    'session_id' => $session->getKey(),
                    'room_name' => $session->room_name,
                    'fail_reason' => $session->fail_reason,
                ]);
            }

            if ($to->isTerminal()) {
                // What the call cost, for the CloudWatch series the AWS Budget
                // alert is read next to (plan §7). Queued, so a metrics outage
                // never delays a webhook LiveKit would then retry.
                PublishSessionMetrics::dispatch($session->id)->afterCommit();

                if ($session->isAssessment()) {
                    if ($to === VoiceSessionStatus::Completed && $session->hasLearnerUtterances()) {
                        $this->createInterviewAssessmentIfNeeded($session);
                    }
                } elseif ($session->hasLearnerUtterances()) {
                    $this->dispatchAnalysis($session);
                }
            }

            return true;
        });
    }

    /**
     * Idempotently create an `Assessment` row for a completed assessment voice session
     * and dispatch `AnalyzeInterviewAssessment`.
     *
     * @param  list<array{role: string, text: string}>|null  $dialogue
     */
    public function ensureInterviewAssessment(int $sessionId, ?array $dialogue = null, ?int $userTurns = null): ?Assessment
    {
        return DB::transaction(function () use ($sessionId, $dialogue, $userTurns): ?Assessment {
            $session = VoiceSession::query()
                ->where('id', $sessionId)
                ->lockForUpdate()
                ->first();

            if (! $session instanceof VoiceSession || ! $session->isAssessment()) {
                return null;
            }

            return $this->createInterviewAssessmentIfNeeded($session, $dialogue, $userTurns);
        });
    }

    /**
     * @param  list<array{role: string, text: string}>|null  $dialogue
     */
    private function createInterviewAssessmentIfNeeded(
        VoiceSession $session,
        ?array $dialogue = null,
        ?int $userTurns = null,
    ): ?Assessment {
        $existing = Assessment::query()
            ->where('voice_session_id', $session->getKey())
            ->first();

        if ($existing instanceof Assessment) {
            return $existing;
        }

        $learnerUtterances = [];
        if (is_array($dialogue)) {
            foreach ($dialogue as $turn) {
                if (($turn['role'] ?? 'user') !== 'assistant') {
                    $text = trim((string) ($turn['text'] ?? ''));
                    if ($text !== '') {
                        $learnerUtterances[] = $text;
                    }
                }
            }
        }

        if ($learnerUtterances === []) {
            $learnerUtterances = $session->learnerUtterances();
        }

        if ($learnerUtterances === []) {
            return null;
        }

        $assessment = Assessment::query()->create([
            'user_id' => $session->user_id,
            'voice_session_id' => $session->getKey(),
            'source' => 'voice_interview',
            'status' => AssessmentStatus::Processing,
            'audio_url' => null,
            'raw_data' => array_filter([
                'dialogue' => $dialogue,
                'transcript' => implode("\n", $learnerUtterances),
                'duration_seconds' => $session->duration_sec,
                'user_turns' => $userTurns ?? count($learnerUtterances),
            ], static fn (mixed $value): bool => $value !== null),
        ]);

        AnalyzeInterviewAssessment::dispatch($assessment)->afterCommit();

        return $assessment;
    }

    /**
     * Queue the mistake analysis after a short delay, so that turn reports the
     * agent is still flushing when the room closes are in the transcript by the
     * time the job reads it. The job is idempotent under its own lock, so a
     * second dispatch from a late turn costs one no-op run at most.
     */
    private function dispatchAnalysis(VoiceSession $session): void
    {
        $delay = (int) config('voice.mistake_analysis_delay_seconds', 10);
        $pending = AnalyzeVoiceSessionMistakes::dispatch($session);

        if ($delay > 0) {
            $pending->delay(now()->addSeconds($delay));
        }

        $pending->afterCommit();
    }

    /**
     * Hand the turn's stages to the metrics sink (plan §7).
     *
     * Only the stages the agent actually reported are published: a missing TTS
     * measurement is not a zero, and recording it as one would drag the P95 the
     * dashboard is watched through.
     *
     * @param  array<string, mixed>  $turn
     */
    private function publishTurnMetrics(VoiceSession $session, array $turn): void
    {
        $stages = [];

        foreach (PublishTurnMetrics::STAGES as $stage) {
            $value = $turn[$stage] ?? null;

            if (is_numeric($value)) {
                $stages[$stage] = (float) $value;
            }
        }

        if ($stages === []) {
            return;
        }

        PublishTurnMetrics::dispatch($session->id, $stages)->afterCommit();
    }

    /**
     * The room's lifetime from LiveKit, used when the event does not carry an
     * end timestamp of its own.
     */
    public static function durationSeconds(?int $roomCreatedAt, ?int $roomFinishedAt): ?int
    {
        if ($roomCreatedAt === null || $roomFinishedAt === null || $roomFinishedAt < $roomCreatedAt) {
            return null;
        }

        return $roomFinishedAt - $roomCreatedAt;
    }
}
