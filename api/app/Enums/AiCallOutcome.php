<?php

namespace App\Enums;

/** How one call to the AI provider ended. */
enum AiCallOutcome: string
{
    case Ok = 'ok';
    case HttpError = 'http_error';
    case Unreachable = 'unreachable';
    /** The provider is not configured: nothing was sent. */
    case NotConfigured = 'not_configured';
}
