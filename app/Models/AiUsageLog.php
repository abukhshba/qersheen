<?php

namespace App\Models;

use App\Enums\AiFeature;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiUsageLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['user_id', 'feature', 'tokens_used', 'provider'];

    protected function casts(): array
    {
        return ['feature' => AiFeature::class, 'tokens_used' => 'integer'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
