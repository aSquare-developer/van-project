<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Hidden(['response_body'])]
class InspectionAttemptCall extends Model
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['http_status' => 'integer', 'created_at' => 'immutable_datetime'];
    }

    public function attempt(): BelongsTo
    {
        return $this->belongsTo(InspectionAttempt::class, 'inspection_attempt_id');
    }
}
