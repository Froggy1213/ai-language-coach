<?php

namespace App\Enums;

/**
 * How the learner's current CEFR level was established.
 */
enum LevelSource: string
{
    case VoiceInterview = 'voice_interview';
    case Monologue = 'monologue';
    case SelfSelected = 'self_selected';
    case Skipped = 'skipped';
    case Calibrated = 'calibrated';
}
