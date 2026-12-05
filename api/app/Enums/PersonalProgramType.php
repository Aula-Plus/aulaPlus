<?php

namespace App\Enums;

/**
 * The two kinds of PTP/PEI (screen 06, P06-PTP-05; P06-DEC-10): «Apoyo»
 * adjusts how the student reaches the program's objective (or gives them
 * their own objectives in a subject); «Enriquecimiento curricular» widens the
 * objective beyond what the program asks for their grade.
 */
enum PersonalProgramType: string
{
    case Support = 'support';
    case Enrichment = 'enrichment';

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
