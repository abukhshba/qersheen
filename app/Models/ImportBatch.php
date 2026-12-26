<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Manifest of one committed data import: what it created, so it can be undone exactly. */
class ImportBatch extends Model
{
    protected $fillable = ['batch', 'user_id', 'account_id', 'source', 'created_category_ids', 'summary', 'committed_at'];

    protected function casts(): array
    {
        return ['created_category_ids' => 'array', 'summary' => 'array', 'committed_at' => 'datetime'];
    }
}
