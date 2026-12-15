<?php

namespace App\Http\Controllers;

use App\Enums\VoiceSessionStatus;
use App\Models\VoiceSession;
use App\Voice\VoiceSessionLifecycle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Marks a voice session completed from the Python agent (used for adaptive
 * placement interviews) and triggers interview CEFR evaluation.
 *
 * Guarded by VerifyInternalSecret (X-Internal-Secret header).
 */
final class CompleteVoiceSessionController extends Controller
{
    public function __construct(private readonly VoiceSessionLifecycle $lifecycle) {}

    public function __invoke(Request $request, int $session): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:100'],
            'user_turns' => ['nullable', 'integer', 'min:0', 'max:100'],
            'duration_sec' => ['nullable', 'integer', 'min:0', 'max:3600'],
            'transcript' => ['nullable', 'array', 'max:100'],
            'transcript.*.role' => ['required_with:transcript', 'string', 'in:assistant,user'],
            'transcript.*.text' => ['required_with:transcript', 'string', 'max:10000'],
        ]);

        $voiceSession = VoiceSession::query()->find($session);

        if (! $voiceSession instanceof VoiceSession) {
            return response()->json(['applied' => false], 404);
        }

        $durationSec = isset($validated['duration_sec']) ? (int) $validated['duration_sec'] : null;
        $applied = $this->lifecycle->completed($session, $durationSec);

        // A late or duplicated report may reach a session that already ended as
        // failed or abandoned. Only a session that is completed now may own an
        // interview assessment, so re-read the row instead of trusting the
        // status loaded before the transition.
        $voiceSession->refresh();

        $assessment = null;
        if ($voiceSession->status === VoiceSessionStatus::Completed && $voiceSession->isAssessment()) {
            /** @var list<array{role: string, text: string}>|null $dialogue */
            $dialogue = $validated['transcript'] ?? null;
            $userTurns = isset($validated['user_turns']) ? (int) $validated['user_turns'] : null;
            $assessment = $this->lifecycle->ensureInterviewAssessment($session, $dialogue, $userTurns);
        }

        return response()->json([
            'applied' => $applied,
            'assessment_id' => $assessment?->getKey(),
        ]);
    }
}
