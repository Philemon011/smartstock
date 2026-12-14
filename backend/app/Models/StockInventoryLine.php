<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StockInventoryLine extends Model
{
    use BelongsToTenant, HasUlids;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'is_manual' => 'boolean',
            'system_quantity' => 'decimal:3',
            'counted_quantity' => 'decimal:3',
            'counted_at' => 'datetime',
            'expiry_date' => 'date',
            'variance' => 'decimal:3',
            'variance_value' => 'decimal:4',
        ];
    }

    public function stockInventory(): BelongsTo
    {
        return $this->belongsTo(StockInventory::class);
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }

    public function allocations(): HasMany
    {
        return $this->hasMany(StockInventoryAllocation::class)->orderBy('created_at')->orderBy('id');
    }
}