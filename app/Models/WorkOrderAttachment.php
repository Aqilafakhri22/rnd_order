<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WorkOrderAttachment extends Model
{
    protected $fillable = ['work_order_id', 'user_id', 'file_name', 'file_path', 'caption'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}