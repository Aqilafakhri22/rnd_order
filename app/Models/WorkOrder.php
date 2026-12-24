<?php

namespace App\Models;

use App\Models\Concerns\HasUserOwnership;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class WorkOrder extends Model
{
    use HasUserOwnership;

    protected $fillable = [
        'ticket_code',
        'type',
        'peminta_id',
        'pic_id',
        'client_name',
        'product_name',
        'quantity',
        'status',
        'notes',
        'user_id',
    ];

    public function peminta(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class, 'peminta_id');
    }

    public function pic(): BelongsTo
    {
        return $this->belongsTo(Karyawan::class, 'pic_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(WorkOrderLog::class)->latest();
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(WorkOrderAttachment::class)->latest();
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            'draft' => 'Belum Diambil',
            'prototyping' => 'Sedang Dikerjakan',
            'approval' => 'Menunggu Review',
            'production' => 'Proses Lanjutan',
            'qc' => 'Pengecekan',
            'completed' => 'Selesai',
            'cancelled' => 'Dibatalkan',
            default => ucfirst($this->status),
        };
    }

    public function statusBadgeClass(): string
    {
        return match ($this->status) {
            'draft' => 'bg-stone-100 text-stone-700 border-stone-200',
            'prototyping' => 'bg-[#C89B54]/15 text-[#7A561D] border-[#C89B54]/30',
            'approval' => 'bg-amber-50 text-amber-800 border-amber-200',
            'production' => 'bg-blue-50 text-blue-800 border-blue-200',
            'qc' => 'bg-purple-50 text-purple-800 border-purple-200',
            'completed' => 'bg-emerald-50 text-emerald-800 border-emerald-200',
            'cancelled' => 'bg-red-50 text-red-700 border-red-200',
            default => 'bg-stone-100 text-stone-700 border-stone-200',
        };
    }
}