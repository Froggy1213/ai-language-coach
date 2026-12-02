<?php

namespace App\Enums;

/**
 * What a voice session is for: a grammar lesson, a role-play scenario, or a placement interview.
 */
enum VoiceSessionKind: string
{
    case Lesson = 'lesson';
    case Scenario = 'scenario';
    case Assessment = 'assessment';
}
