<?php

namespace App\Enums;

/** How one call to the AI provider ended. */
enum AiCallOutcome: string
{
    case Ok = 'ok';
    case HttpError = 'http_error';
    case Unreachable = 'unreachable';
}
