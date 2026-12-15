<?php

namespace App\GraphQL\Mutations;

use App\Enums\CefrLevel;
use App\Models\CustomScenario;
use App\Models\User;
use App\Scenarios\ScenarioDraft;
use App\Scenarios\ScenarioDrafter;
use App\Scenarios\ScenarioRegister;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;
use Throwable;

final class DraftCustomScenario
{
    public function __construct(private readonly ScenarioDrafter $drafter) {}

    /**
     * @param  array{prompt: string, register?: string|null, level?: CefrLevel|string|null, code?: string|null}  $args
     * @return array<string, mixed>
     */
    public function __invoke(mixed $root, array $args, GraphQLContext $context): array
    {
        $user = $context->user();
        assert($user instanceof User);

        if (! $user->hasVerifiedEmail()) {
            throw new Error(
                'Email verification is required before drafting a custom scenario.',
                extensions: ['code' => 'EMAIL_VERIFICATION_REQUIRED'],
            );
        }

        $prompt = trim($args['prompt']);
        $registerValue = trim((string) ($args['register'] ?? ''));
        $register = $registerValue !== ''
            ? ScenarioRegister::from($registerValue)
            : ScenarioRegister::Neutral;

        $levelArg = $args['level'] ?? null;
        $level = match (true) {
            $levelArg instanceof CefrLevel => $levelArg,
            is_string($levelArg) && $levelArg !== '' => CefrLevel::from($levelArg),
            default => $user->current_level,
        };

        $existing = null;
        $codeArg = trim((string) ($args['code'] ?? ''));

        if ($codeArg !== '') {
            $existing = $user->customScenarios()
                ->where('language', $user->target_language)
                ->where('code', $codeArg)
                ->first();

            if (! $existing instanceof CustomScenario) {
                throw new Error(
                    'This scenario does not exist.',
                    extensions: ['code' => 'SCENARIO_NOT_FOUND'],
                );
            }
        }

        $dailyLimit = (int) config('voice.daily_scenario_draft_limit', 20);
        if ($dailyLimit > 0) {
            $now = Date::now('UTC');
            $key = sprintf('quota:scenario_draft:%d:%s', $user->getKey(), $now->format('Y-m-d'));
            $ttlSeconds = max(1, (int) $now->diffInSeconds($now->copy()->endOfDay()) + 1);

            Cache::add($key, 0, $ttlSeconds);
            $count = (int) Cache::increment($key);

            if ($count > $dailyLimit) {
                throw new Error(
                    "Daily scenario draft limit reached ({$dailyLimit} per day). Please try again tomorrow.",
                    extensions: ['code' => 'SCENARIO_DRAFT_DAILY_LIMIT_REACHED'],
                );
            }
        }

        try {
            $draft = $this->drafter->draft($user, $prompt, $level, $register);
        } catch (Throwable $exception) {
            report($exception);

            throw new Error(
                'Could not draft the scenario. Please try again.',
                extensions: ['code' => 'SCENARIO_DRAFT_FAILED'],
                previous: $exception,
            );
        }

        // Prune stale unconfirmed drafts for this learner so abandoned attempts do not pile up.
        $user->customScenarios()
            ->whereNull('confirmed_at')
            ->where('updated_at', '<', Date::now()->subDay())
            ->when(
                $existing instanceof CustomScenario,
                static fn ($query) => $query->whereKeyNot($existing->getKey()),
            )
            ->delete();

        $attributes = $this->draftAttributes($draft, $prompt);

        if ($existing instanceof CustomScenario) {
            // Editing a published scenario keeps its confirmed columns intact
            // until the learner confirms the regenerated draft.
            if ($existing->confirmed_at !== null) {
                $existing->update(['draft_data' => $attributes]);
                $scenario = $existing->fresh();
                assert($scenario instanceof CustomScenario);

                return $scenario->toDraftScenarioContent()->toGraphQLArray();
            }

            $existing->update([
                ...$attributes,
                'draft_data' => null,
                'confirmed_at' => null,
            ]);
            $scenario = $existing->fresh();
        } else {
            $scenario = $user->customScenarios()->create([
                ...$attributes,
                'language' => (string) $user->target_language,
                'code' => CustomScenario::generateCode(),
            ]);
        }

        assert($scenario instanceof CustomScenario);

        return $scenario->toScenarioContent()->toGraphQLArray();
    }

    /**
     * @return array<string, mixed>
     */
    private function draftAttributes(ScenarioDraft $draft, string $prompt): array
    {
        return [
            'user_prompt' => $prompt,
            'title' => $draft->title,
            'summary' => $draft->summary,
            'level' => $draft->level->value,
            'register' => $draft->register->value,
            'setting' => $draft->setting,
            'ai_role' => $draft->aiRole,
            'ai_goal' => $draft->aiGoal,
            'learner_role' => $draft->learnerRole,
            'learner_goal' => $draft->learnerGoal,
            'complications' => $draft->complications,
            'opening_line' => $draft->openingLine,
            'success_criteria' => $draft->successCriteria,
            'useful_phrases' => $draft->usefulPhrases,
        ];
    }
}
