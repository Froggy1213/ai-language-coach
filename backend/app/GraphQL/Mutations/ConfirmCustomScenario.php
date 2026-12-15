<?php

namespace App\GraphQL\Mutations;

use App\Enums\CefrLevel;
use App\Models\CustomScenario;
use App\Models\User;
use App\Scenarios\ScenarioRegister;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Nuwave\Lighthouse\Support\Contracts\GraphQLContext;

final class ConfirmCustomScenario
{
    /**
     * @param  array{input: array<string, mixed>}  $args
     * @return array<string, mixed>
     */
    public function __invoke(mixed $root, array $args, GraphQLContext $context): array
    {
        $user = $context->user();
        assert($user instanceof User);

        $input = $args['input'];
        $code = trim((string) $input['code']);

        $scenario = $user->customScenarios()
            ->where('language', $user->target_language)
            ->where('code', $code)
            ->first();

        if (! $scenario instanceof CustomScenario) {
            throw new Error(
                'This scenario does not exist.',
                extensions: ['code' => 'SCENARIO_NOT_FOUND'],
            );
        }

        $levelArg = $input['level'];
        $level = $levelArg instanceof CefrLevel
            ? $levelArg
            : CefrLevel::from((string) $levelArg);

        $register = ScenarioRegister::from(trim((string) $input['register']));

        $phrases = [];
        foreach ((array) $input['usefulPhrases'] as $phrase) {
            $trimmed = $this->sanitizeText($phrase, 160);
            if ($trimmed !== '') {
                $phrases[] = $trimmed;
            }
        }

        if (count($phrases) < 3 || count($phrases) > 5) {
            throw ValidationException::withMessages([
                'input.usefulPhrases' => 'Provide between three and five non-empty useful phrases.',
            ]);
        }

        $title = $this->requireText($input['title'], 'input.title', 140);
        $summary = $this->requireText($input['summary'], 'input.summary', 260);
        $setting = $this->requireText($input['setting'], 'input.setting', 260);
        $aiRole = $this->requireText($input['aiRole'], 'input.aiRole', 200);
        $learnerRole = $this->requireText($input['learnerRole'], 'input.learnerRole', 200);
        $learnerGoal = $this->requireText($input['learnerGoal'], 'input.learnerGoal', 220);

        // A published scenario being edited keeps its generated fields in
        // `draft_data`; merge them back when the learner confirms.
        $draft = is_array($scenario->draft_data) ? $scenario->draft_data : [];

        $scenario->update([
            'title' => $title,
            'summary' => $summary,
            'level' => $level,
            'register' => $register,
            'setting' => $setting,
            'ai_role' => $aiRole,
            'ai_goal' => $draft['ai_goal'] ?? $scenario->ai_goal,
            'learner_role' => $learnerRole,
            'learner_goal' => $learnerGoal,
            'complications' => $draft['complications'] ?? $scenario->complications,
            'opening_line' => $draft['opening_line'] ?? $scenario->opening_line,
            'success_criteria' => $draft['success_criteria'] ?? $scenario->success_criteria,
            'useful_phrases' => $phrases,
            'user_prompt' => $draft['user_prompt'] ?? $scenario->user_prompt,
            'draft_data' => null,
            'confirmed_at' => Date::now(),
        ]);

        return $scenario->fresh()->toScenarioContent()->toGraphQLArray();
    }

    private function requireText(mixed $value, string $field, int $maxLength): string
    {
        $text = $this->sanitizeText($value, $maxLength);

        if ($text === '') {
            throw ValidationException::withMessages([
                $field => 'This field cannot be blank.',
            ]);
        }

        return $text;
    }

    /**
     * Strip control characters and newlines from learner-editable scenario fields
     * so they cannot break single-line prompt framing downstream.
     */
    private function sanitizeText(mixed $value, int $maxLength): string
    {
        $text = (string) $value;
        // Replace line breaks and tabs with a single space, then strip all other
        // ASCII/Unicode control characters (Cc) to prevent prompt-line injection.
        $text = (string) preg_replace('/[\r\n\t]+/', ' ', $text);
        $text = (string) preg_replace('/[\x00-\x1F\x7F\p{Cc}]+/u', '', $text);
        $text = (string) preg_replace('/\s{2,}/', ' ', $text);

        return Str::limit(trim($text), $maxLength, '');
    }
}
