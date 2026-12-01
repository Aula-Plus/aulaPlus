<?php

namespace App\Models;

use App\Enums\AiCallOutcome;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Tokens, estimated cost and latency of one AI call made for a record.
 * Written by App\Services\AI\AiClient; holds no content (see the migration).
 */
class AiUsageRecord extends Model
{
    use BelongsToSchool;

    protected $fillable = [
        'school_id',
        'feature',
        'prompt_version',
        'subject_type',
        'subject_id',
        'provider',
        'model',
        'outcome',
        'http_status',
        'stop_reason',
        'input_tokens',
        'output_tokens',
        'cache_creation_input_tokens',
        'cache_read_input_tokens',
        'estimated_cost_usd',
        'latency_ms',
    ];

    protected function casts(): array
    {
        return [
            'outcome' => AiCallOutcome::class,
            'estimated_cost_usd' => 'decimal:6',
            'http_status' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cache_creation_input_tokens' => 'integer',
            'cache_read_input_tokens' => 'integer',
            'latency_ms' => 'integer',
        ];
    }

    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
