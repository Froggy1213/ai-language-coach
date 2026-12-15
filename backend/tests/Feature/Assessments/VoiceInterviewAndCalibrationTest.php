<?php

namespace Tests\Feature\Assessments;

use App\Assessments\AnalyzeInterviewAssessment;
use App\Assessments\AssessmentResult;
use App\Assessments\CefrAssessor;
use App\Assessments\LevelCalibrator;
use App\Assessments\PronunciationAnalyzer;
use App\Assessments\PronunciationAssessment;
use App\Assessments\Transcription;
use App\Enums\AssessmentStatus;
use App\Enums\CefrLevel;
use App\Enums\LessonCardStatus;
use App\Enums\LevelSource;
use App\Enums\VoiceSessionKind;
use App\Enums\VoiceSessionStatus;
use App\Grammar\RoadmapGenerator;
use App\Mistakes\AnalyzeVoiceSessionMistakes;
use App\Models\Assessment;
use App\Models\LessonCard;
use App\Models\User;
use App\Models\VoiceSession;
use Database\Seeders\GrammarPointSeeder;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class VoiceInterviewAndCalibrationTest extends TestCase
{
    use LazilyRefreshDatabase;
    use MakesGraphQLRequests;

    private const REQUEST_TOKEN = /** @lang GraphQL */ '
        mutation ($lessonCardId: ID, $scenarioCode: String, $assessment: Boolean) {
            requestVoiceToken(lessonCardId: $lessonCardId, scenarioCode: $scenarioCode, assessment: $assessment) {
                id
                kind
                status
                livekitUrl
                livekitToken
                lessonCard { id }
            }
        }
    ';

    private const SELECT_INITIAL_LEVEL = /** @lang GraphQL */ '
        mutation ($level: CefrLevel!, $source: LevelSource!) {
            selectInitialLevel(level: $level, source: $source) {
                id
                currentLevel
                levelSource
                previousLevel
                calibrationSessionsCount
                calibrationTargetCount
            }
        }
    ';

    private const DISMISS_CALIBRATION = /** @lang GraphQL */ '
        mutation {
            dismissCalibrationNotice {
                id
                calibrationDismissedAt
            }
        }
    ';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'voice.livekit.url' => 'wss://livekit.test',
            'voice.livekit.public_url' => null,
            'voice.livekit.api_key' => 'test-api-key',
            'voice.livekit.api_secret' => 'test-api-secret-that-is-long-enough',
            'voice.agent.join_timeout_seconds' => 5.0,
            'voice.internal_secret' => 'test-internal-secret',
            'assessments.interview.daily_limit' => 3,
            'assessments.calibration.session_threshold' => 3,
        ]);

        Http::preventStrayRequests();
    }

    public function test_request_voice_token_enforces_three_way_xor(): void
    {
        $user = User::factory()->create();
        $card = LessonCard::factory()->create(['status' => LessonCardStatus::Ready]);
        Sanctum::actingAs($user);

        $empty = $this->graphQL(self::REQUEST_TOKEN, []);
        $this->assertSame('PRACTICE_SUBJECT_INVALID', $empty->json('errors.0.extensions.code'), $empty->getContent());

        $both = $this->graphQL(self::REQUEST_TOKEN, [
            'lessonCardId' => $card->getKey(),
            'assessment' => true,
        ]);
        $this->assertSame('PRACTICE_SUBJECT_INVALID', $both->json('errors.0.extensions.code'), $both->getContent());
    }

    public function test_request_voice_token_starts_assessment_session_with_interview_metadata_and_idempotency(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        $dispatchedMetadata = null;

        Http::fake([
            '*/twirp/livekit.RoomService/CreateRoom' => Http::response([], 200),
            '*/twirp/livekit.AgentDispatchService/CreateDispatch' => function ($request) use (&$dispatchedMetadata) {
                $payload = $request->data();
                $dispatchedMetadata = json_decode((string) ($payload['metadata'] ?? '{}'), true);

                return Http::response([], 200);
            },
            '*/twirp/livekit.RoomService/ListParticipants' => Http::response([
                'participants' => [['identity' => 'agent-1', 'kind' => 'AGENT']],
            ], 200),
        ]);

        $first = $this->graphQL(self::REQUEST_TOKEN, ['assessment' => true]);
        $first->assertGraphQLErrorFree();
        $this->assertSame('assessment', $first->json('data.requestVoiceToken.kind'));
        $this->assertSame('active', $first->json('data.requestVoiceToken.status'));
        $this->assertNull($first->json('data.requestVoiceToken.lessonCard'));

        $this->assertIsArray($dispatchedMetadata);
        $this->assertSame('assessment', $dispatchedMetadata['kind']);
        $this->assertSame($user->target_language, $dispatchedMetadata['target_language']);
        $this->assertSame(5, $dispatchedMetadata['max_turns']);
        $this->assertSame(150, $dispatchedMetadata['max_duration_sec']);

        $session = VoiceSession::query()->sole();
        $this->assertSame(VoiceSessionKind::Assessment, $session->kind);
        $this->assertNull($session->lesson_card_id);
        $this->assertNull($session->scenario_code);

        // Idempotent retry returns the same active session.
        $second = $this->graphQL(self::REQUEST_TOKEN, ['assessment' => true]);
        $second->assertGraphQLErrorFree();
        $this->assertSame($first->json('data.requestVoiceToken.id'), $second->json('data.requestVoiceToken.id'));
        $this->assertSame(1, VoiceSession::query()->count());
    }

    public function test_request_voice_token_enforces_daily_assessment_limit(): void
    {
        config(['assessments.interview.daily_limit' => 2]);

        $user = User::factory()->create();
        Sanctum::actingAs($user);

        VoiceSession::factory()->count(2)->create([
            'user_id' => $user->getKey(),
            'lesson_card_id' => null,
            'scenario_code' => null,
            'kind' => VoiceSessionKind::Assessment,
            'status' => VoiceSessionStatus::Completed,
        ]);

        $response = $this->graphQL(self::REQUEST_TOKEN, ['assessment' => true]);
        $this->assertSame('VOICE_ASSESSMENT_LIMIT_REACHED', $response->json('errors.0.extensions.code'), $response->getContent());
    }

    public function test_internal_complete_endpoint_creates_interview_assessment_and_updates_user_level(): void
    {
        $this->seed(GrammarPointSeeder::class);

        $user = User::factory()->create(['current_level' => CefrLevel::A1, 'level_source' => null]);
        $session = VoiceSession::factory()->create([
            'user_id' => $user->getKey(),
            'lesson_card_id' => null,
            'scenario_code' => null,
            'kind' => VoiceSessionKind::Assessment,
            'status' => VoiceSessionStatus::Active,
        ]);

        $this->app->instance(CefrAssessor::class, new class implements CefrAssessor
        {
            public function assess(Transcription $transcription, User $user, PronunciationAssessment $pronunciation, PronunciationAnalyzer $analyzer): AssessmentResult
            {
                throw new \LogicException('Not used in interview test');
            }

            public function assessInterview(string $dialogueTranscript, User $user, ?int $durationSeconds = null): AssessmentResult
            {
                return new AssessmentResult(
                    level: CefrLevel::B1,
                    summary: 'Solid intermediate responses.',
                    strengths: ['Good past tense'],
                    weaknesses: ['Conditionals'],
                );
            }

            public function assessCalibration(string $utterancesTranscript, User $user, int $sessionCount): AssessmentResult
            {
                throw new \LogicException('Not used in interview test');
            }
        });

        Bus::fake([AnalyzeVoiceSessionMistakes::class]);

        $res = $this->postJson(
            "/api/internal/sessions/{$session->getKey()}/complete",
            [
                'reason' => 'assessment_completed',
                'user_turns' => 3,
                'duration_sec' => 112,
                'transcript' => [
                    ['role' => 'assistant', 'text' => 'What do you like to do on weekends?'],
                    ['role' => 'user', 'text' => 'I usually go hiking with my friends and cook dinner.'],
                ],
            ],
            ['X-Internal-Secret' => 'test-internal-secret'],
        );

        $res->assertOk()->assertJson(['applied' => true]);

        Bus::assertNotDispatched(AnalyzeVoiceSessionMistakes::class);

        $assessment = Assessment::query()->where('voice_session_id', $session->getKey())->sole();
        $this->assertSame(AssessmentStatus::Done, $assessment->status);
        $this->assertSame(CefrLevel::B1, $assessment->cefr_level);
        $this->assertSame('voice_interview', $assessment->source);
        $this->assertNull($assessment->audio_url);

        $user->refresh();
        $this->assertSame(CefrLevel::B1, $user->current_level);
        $this->assertSame(LevelSource::VoiceInterview, $user->level_source);
        $this->assertNotNull($user->level_placed_at);
        $this->assertNotNull($user->roadmap);
    }

    #[DataProvider('nonCompletedAssessmentStatuses')]
    public function test_internal_complete_endpoint_does_not_assess_a_failed_or_abandoned_session(VoiceSessionStatus $status): void
    {
        $user = User::factory()->create();
        $session = VoiceSession::factory()->create([
            'user_id' => $user->getKey(),
            'lesson_card_id' => null,
            'scenario_code' => null,
            'kind' => VoiceSessionKind::Assessment,
            'status' => $status,
            'transcript' => [
                ['turn_id' => 't1', 'transcript' => 'I usually go hiking with my friends.'],
            ],
        ]);

        Bus::fake([AnalyzeInterviewAssessment::class]);

        $res = $this->postJson(
            "/api/internal/sessions/{$session->getKey()}/complete",
            [
                'reason' => 'assessment_completed',
                'user_turns' => 1,
                'duration_sec' => 90,
                'transcript' => [
                    ['role' => 'assistant', 'text' => 'What do you do on weekends?'],
                    ['role' => 'user', 'text' => 'I usually go hiking with my friends.'],
                ],
            ],
            ['X-Internal-Secret' => 'test-internal-secret'],
        );

        $res->assertOk()->assertJson([
            'applied' => false,
            'assessment_id' => null,
        ]);

        $this->assertSame($status, $session->fresh()->status);
        $this->assertSame(0, Assessment::query()->where('voice_session_id', $session->getKey())->count());
        Bus::assertNotDispatched(AnalyzeInterviewAssessment::class);
    }

    public function test_internal_complete_endpoint_ensures_assessment_for_an_already_completed_session(): void
    {
        $user = User::factory()->create();
        $session = VoiceSession::factory()->create([
            'user_id' => $user->getKey(),
            'lesson_card_id' => null,
            'scenario_code' => null,
            'kind' => VoiceSessionKind::Assessment,
            'status' => VoiceSessionStatus::Completed,
            'transcript' => [
                ['turn_id' => 't1', 'transcript' => 'I usually go hiking with my friends.'],
            ],
        ]);

        $this->assertSame(0, Assessment::query()->count());

        Bus::fake([AnalyzeInterviewAssessment::class]);

        $payload = [
            'reason' => 'assessment_completed',
            'user_turns' => 1,
            'duration_sec' => 90,
            'transcript' => [
                ['role' => 'assistant', 'text' => 'What do you do on weekends?'],
                ['role' => 'user', 'text' => 'I usually go hiking with my friends.'],
            ],
        ];

        $first = $this->postJson(
            "/api/internal/sessions/{$session->getKey()}/complete",
            $payload,
            ['X-Internal-Secret' => 'test-internal-secret'],
        );

        $first->assertOk()->assertJson(['applied' => false]);
        $assessmentId = $first->json('assessment_id');
        $this->assertNotNull($assessmentId);

        $assessment = Assessment::query()->where('voice_session_id', $session->getKey())->sole();
        $this->assertSame($assessmentId, $assessment->getKey());
        $this->assertSame(AssessmentStatus::Processing, $assessment->status);
        $this->assertSame('voice_interview', $assessment->source);
        Bus::assertDispatchedTimes(AnalyzeInterviewAssessment::class, 1);

        // A redelivered report reuses the existing assessment instead of duplicating it.
        $second = $this->postJson(
            "/api/internal/sessions/{$session->getKey()}/complete",
            $payload,
            ['X-Internal-Secret' => 'test-internal-secret'],
        );

        $second->assertOk()->assertJson([
            'applied' => false,
            'assessment_id' => $assessmentId,
        ]);

        $this->assertSame(1, Assessment::query()->where('voice_session_id', $session->getKey())->count());
        Bus::assertDispatchedTimes(AnalyzeInterviewAssessment::class, 1);
    }

    /**
     * @return array<string, array{VoiceSessionStatus}>
     */
    public static function nonCompletedAssessmentStatuses(): array
    {
        return [
            'failed' => [VoiceSessionStatus::Failed],
            'abandoned' => [VoiceSessionStatus::Abandoned],
        ];
    }

    public function test_select_initial_level_and_dismiss_calibration_notice(): void
    {
        $this->seed(GrammarPointSeeder::class);

        $user = User::factory()->create(['current_level' => CefrLevel::A1, 'level_source' => null]);
        Sanctum::actingAs($user);

        $response = $this->graphQL(self::SELECT_INITIAL_LEVEL, [
            'level' => 'B1',
            'source' => 'self_selected',
        ]);

        $response->assertGraphQLErrorFree();
        $this->assertSame('B1', $response->json('data.selectInitialLevel.currentLevel'));
        $this->assertSame('self_selected', $response->json('data.selectInitialLevel.levelSource'));
        $this->assertSame(0, $response->json('data.selectInitialLevel.calibrationSessionsCount'));
        $this->assertSame(3, $response->json('data.selectInitialLevel.calibrationTargetCount'));

        $user->refresh();
        $this->assertSame(CefrLevel::B1, $user->current_level);
        $this->assertSame(LevelSource::SelfSelected, $user->level_source);
        $this->assertNotNull($user->roadmap);

        // Rejects non-fast-start sources.
        $this->graphQL(self::SELECT_INITIAL_LEVEL, [
            'level' => 'B1',
            'source' => 'calibrated',
        ])->assertGraphQLErrorMessage('Initial level source must be self_selected or skipped.');

        $dismiss = $this->graphQL(self::DISMISS_CALIBRATION);
        $dismiss->assertGraphQLErrorFree();
        $this->assertNotNull($dismiss->json('data.dismissCalibrationNotice.calibrationDismissedAt'));
    }

    public function test_level_calibrator_recalibrates_after_threshold_while_preserving_practised_lessons(): void
    {
        $this->seed(GrammarPointSeeder::class);

        $user = User::factory()->create([
            'current_level' => CefrLevel::B2,
            'level_source' => LevelSource::SelfSelected,
            'level_placed_at' => now()->subHour(),
        ]);

        $roadmap = app(RoadmapGenerator::class)->generate($user);
        $b1PractisedCard = $roadmap->lessonCards()
            ->whereHas('grammarPoint', fn ($q) => $q->where('level', CefrLevel::B1))
            ->firstOrFail();

        // Create 3 completed sessions (2 below threshold first, then 3rd).
        VoiceSession::factory()->create([
            'user_id' => $user->getKey(),
            'lesson_card_id' => $b1PractisedCard->getKey(),
            'kind' => VoiceSessionKind::Lesson,
            'status' => VoiceSessionStatus::Completed,
            'transcript' => [['turn_id' => 't1', 'transcript' => 'I go to work yesterday.']],
        ]);
        VoiceSession::factory()->create([
            'user_id' => $user->getKey(),
            'lesson_card_id' => null,
            'scenario_code' => 'cafe_order',
            'kind' => VoiceSessionKind::Scenario,
            'status' => VoiceSessionStatus::Completed,
            'transcript' => [['turn_id' => 't2', 'transcript' => 'I want coffee please.']],
        ]);

        $this->app->instance(CefrAssessor::class, new class implements CefrAssessor
        {
            public function assess(Transcription $transcription, User $user, PronunciationAssessment $pronunciation, PronunciationAnalyzer $analyzer): AssessmentResult
            {
                throw new \LogicException('Unused');
            }

            public function assessInterview(string $dialogueTranscript, User $user, ?int $durationSeconds = null): AssessmentResult
            {
                throw new \LogicException('Unused');
            }

            public function assessCalibration(string $utterancesTranscript, User $user, int $sessionCount): AssessmentResult
            {
                return new AssessmentResult(
                    level: CefrLevel::A2,
                    summary: 'Calibrated to A2.',
                    strengths: ['Simple present'],
                    weaknesses: ['Past tense'],
                );
            }
        });

        // Only 2 sessions so far — should not calibrate yet.
        app(LevelCalibrator::class)->evaluateIfReady($user->fresh());
        $this->assertSame(CefrLevel::B2, $user->fresh()->current_level);
        $this->assertSame(LevelSource::SelfSelected, $user->fresh()->level_source);

        // 3rd session crosses threshold.
        VoiceSession::factory()->create([
            'user_id' => $user->getKey(),
            'lesson_card_id' => null,
            'scenario_code' => 'cafe_order',
            'kind' => VoiceSessionKind::Scenario,
            'status' => VoiceSessionStatus::Completed,
            'transcript' => [['turn_id' => 't3', 'transcript' => 'Can I have water?']],
        ]);

        app(LevelCalibrator::class)->evaluateIfReady($user->fresh());

        $user->refresh();
        $this->assertSame(CefrLevel::A2, $user->current_level);
        $this->assertSame(CefrLevel::B2, $user->previous_level);
        $this->assertSame(LevelSource::Calibrated, $user->level_source);
        $this->assertNotNull($user->last_calibrated_at);
        $this->assertNull($user->calibration_dismissed_at);

        // The B1 card that the learner actually practised remains Completed!
        $this->assertSame(LessonCardStatus::Completed, $b1PractisedCard->fresh()->status);
    }
}
