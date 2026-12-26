<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class BudgetResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $spent = $this->resource->spent_minor;

        return [
            'id' => $this->id,
            'category_id' => $this->category_id,
            'category' => $this->whenLoaded('category', fn () => $this->category ? [
                'id' => $this->category->id,
                'name_ar' => $this->category->name_ar,
                'icon' => $this->category->icon,
                'color' => $this->category->color,
            ] : null),
            'month' => $this->month,
            'limit_minor' => $this->limit_minor,
            'spent_minor' => $spent,
            'remaining_minor' => $spent === null ? null : $this->limit_minor - $spent,
            'progress' => $spent === null ? null : round($spent / max(1, $this->limit_minor), 4),
            'is_over' => $spent !== null && $spent > $this->limit_minor,
        ];
    }
}
