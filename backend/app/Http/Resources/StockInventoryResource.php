<?php

namespace App\Http\Resources;

use App\Enums\InventoryStatus;
use App\Support\Money;
use App\Support\Quantity;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\StockInventory
 */
class StockInventoryResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $current = app(CurrentTenant::class);
        $currency = $current->tenant()->currency;
        $writable = $current->tenant()->isWritable();
        $canCosts = $current->role()->canViewCosts();
        $money = fn (mixed $value): string => Money::normalize((string) $value, $currency);
        $plain = fn (mixed $value): string => rtrim(rtrim((string) $value, '0'), '.') ?: '0';

        $counting = $this->status === InventoryStatus::Counting;
        $review = $this->status === InventoryStatus::Review;
        $validated = $this->status === InventoryStatus::Validated;
        $hideSystem = $this->blind && $counting;

        return [
            'id' => $this->id,
            'number' => $this->number,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'warehouse' => ['id' => $this->warehouse->id, 'name' => $this->warehouse->name],
            'scope' => $this->scope,
            'category' => $this->category ? ['id' => $this->category->id, 'name' => $this->category->name] : null,
            'blind' => $this->blind,
            'notes' => $this->notes,
            'lines_count' => $this->whenCounted('lines'),
            'counted_count' => $this->whenCounted('counted_count'),
            'total_gain' => $this->when($validated && $canCosts, fn () => $money($this->total_gain)),
            'total_loss' => $this->when($validated && $canCosts, fn () => $money($this->total_loss)),
            'created_by' => $this->whenLoaded('creator', fn () => $this->creator?->name),
            'created_at' => $this->created_at?->toIso8601String(),
            'validated_at' => $this->validated_at?->toIso8601String(),
            'validated_by' => $this->whenLoaded('validator', fn () => $this->validator?->name),
            'lines' => $this->whenLoaded('lines', fn () => $this->lines
                ->sortBy(fn ($line) => mb_strtolower($line->article->name))
                ->values()
                ->map(function ($line) use ($hideSystem, $validated, $canCosts, $money, $plain) {
                    $decimals = (bool) $line->article->unit->allows_decimals;
                    $format = fn (mixed $value): string => Quantity::format((string) $value, $decimals);

                    $variance = null;

                    if ($line->counted_quantity !== null && ! $hideSystem) {
                        $variance = $validated && $line->variance !== null
                            ? (string) $line->variance
                            : bcsub((string) $line->counted_quantity, (string) $line->system_quantity, 3);
                    }

                    return [
                        'id' => $line->id,
                        'article' => [
                            'id' => $line->article->id,
                            'code' => $line->article->code,
                            'name' => $line->article->name,
                            'track_expiry' => (bool) $line->article->track_expiry,
                            'unit' => ['symbol' => $line->article->unit->symbol, 'allows_decimals' => $decimals],
                        ],
                        'is_manual' => $line->is_manual,
                        'system_quantity' => $this->when(! $hideSystem, fn () => $format($line->system_quantity)),
                        'counted_quantity' => $line->counted_quantity !== null ? $format($line->counted_quantity) : null,
                        'counted_at' => $line->counted_at?->toIso8601String(),
                        'note' => $line->note,
                        'expiry_date' => $line->expiry_date?->toDateString(),
                        'variance' => $this->when(! $hideSystem, fn () => $variance !== null ? $format($variance) : null),
                        'variance_value' => $this->when($validated && $canCosts, fn () => $line->variance_value !== null ? $money($line->variance_value) : null),
                        'allocations' => $this->when($validated, fn () => $line->allocations->map(fn ($allocation) => [
                            'id' => $allocation->id,
                            'direction' => $allocation->direction,
                            'lot' => [
                                'id' => $allocation->lot->id,
                                'code' => $allocation->lot->code,
                                'expiry_date' => $allocation->lot->expiry_date?->toDateString(),
                            ],
                            'quantity' => $format($allocation->quantity),
                            'unit_cost' => $this->when($canCosts, fn () => $plain($allocation->unit_cost)),
                            'value' => $this->when($canCosts, fn () => $money($allocation->value)),
                        ])->all()),
                    ];
                })->all()),
            'can' => [
                'count' => $writable && $counting,
                'finish' => $writable && $counting,
                'reopen' => $writable && $review,
                'validate' => $writable && $review,
                'delete' => $writable && ! $validated,
            ],
        ];
    }
}