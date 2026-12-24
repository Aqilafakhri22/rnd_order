<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

trait HasUserOwnership
{
    public function scopeVisibleTo(Builder $query, ?User $user = null): Builder
    {
        $user ??= Auth::user();

        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        if (($user->role ?? null) === 'admin' || (method_exists($user, 'isAdmin') && $user->isAdmin())) {
            return $query;
        }

        return $query->where('user_id', $user->id);
    }

    public function isAccessibleBy(?User $user = null): bool
    {
        $user ??= Auth::user();

        if (! $user) {
            return false;
        }

        if (($user->role ?? null) === 'admin' || (method_exists($user, 'isAdmin') && $user->isAdmin())) {
            return true;
        }

        return (int) $this->user_id === (int) $user->id;
    }
}