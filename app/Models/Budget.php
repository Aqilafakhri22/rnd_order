<?php

namespace App\Models;

use App\Models\Concerns\HasUserOwnership;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Budget extends Model
{
    use HasUserOwnership;

    protected $fillable = [
        'code',
        'type',
        'title',
        'peminta_id',
        'work_order_id',
        'limit_amount',
        'notes',
        'status',
        'user_id',
    ];

    public function peminta(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class, 'peminta_id');
    }

    public function workOrder(): BelongsTo
    {
        return $this->belongsTo(WorkOrder::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(BudgetItem::class);
    }

    public function totalUsed(): int
    {
        return (int) $this->items->sum('amount');
    }

    public function remaining(): int
    {
        return max(0, (int) $this->limit_amount -$this->totalUsed());
    }

    public function receiptsCount(): int
    {
        return $this->items->whereNotNull('receipt_path')->count();
    }
}