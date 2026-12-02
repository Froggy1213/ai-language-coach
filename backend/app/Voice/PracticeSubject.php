<?php

namespace App\Voice;

use App\Enums\VoiceSessionKind;
use App\Models\LessonCard;
use App\Scenarios\ScenarioContent;

/**
 * What a voice session practises: exactly one lesson card, one scenario, or
 * a placement assessment interview (plan §4.2).
 *
 * The constructor is private so "none or multiple subjects" is not a state
 * that has to be checked at runtime — it cannot be represented. Every caller
 * goes through the named factories, which is also what keeps the
 * `voice_sessions` row and the agent metadata filling exactly one subject.
 */
final readonly class PracticeSubject
{
    private function __construct(
        public ?LessonCard $lessonCard,
        public ?ScenarioContent $scenario,
        public bool $isAssessment = false,
    ) {}

    public static function lesson(LessonCard $card): self
    {
        return new self($card, null, false);
    }

    public static function scenario(ScenarioContent $scenario): self
    {
        return new self(null, $scenario, false);
    }

    public static function assessment(): self
    {
        return new self(null, null, true);
    }

    public function isLesson(): bool
    {
        return $this->lessonCard instanceof LessonCard;
    }

    public function isAssessment(): bool
    {
        return $this->isAssessment;
    }

    public function kind(): VoiceSessionKind
    {
        if ($this->isAssessment) {
            return VoiceSessionKind::Assessment;
        }

        if ($this->lessonCard instanceof LessonCard) {
            return VoiceSessionKind::Lesson;
        }

        return VoiceSessionKind::Scenario;
    }

    /**
     * A stable, human-readable identifier for logs and metrics — not a room
     * name and never a secret.
     */
    public function label(): string
    {
        if ($this->isAssessment) {
            return 'assessment';
        }

        if ($this->lessonCard instanceof LessonCard) {
            return 'lesson:'.$this->lessonCard->getKey();
        }

        assert($this->scenario instanceof ScenarioContent);

        return 'scenario:'.$this->scenario->code;
    }
}
