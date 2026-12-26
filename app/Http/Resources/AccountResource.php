<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AccountResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'type' => $this->type->value,
            'balance_minor' => $this->balance_minor,
            'opening_balance_minor' => $this->opening_balance_minor,
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
