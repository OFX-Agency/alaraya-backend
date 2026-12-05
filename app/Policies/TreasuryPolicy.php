<?php

namespace App\Policies;

use App\Models\Treasury;
use App\Models\User;

/**
 * Treasury access. Money is moved only from treasuries the user belongs to;
 * "view_any treasury" lets a user look at any treasury; managing treasuries is admin only.
 * Deposits and transfers are permission-based (TreasuryOperationsController).
 */
class TreasuryPolicy
{
    /** Pay from / charge to this treasury: admin or member. Takes the id so no model load is needed. */
    public function use(User $user, int $treasuryId): bool
    {
        return $user->hasRole('admin') || $user->treasuries()->where('treasuries.id', $treasuryId)->exists();
    }

    public function view(User $user, Treasury $treasury): bool
    {
        return $user->can('view_any treasury') || $this->use($user, $treasury->id);
    }

    public function create(User $user): bool
    {
        return $user->hasRole('admin');
    }

    public function update(User $user, Treasury $treasury): bool
    {
        return $user->hasRole('admin');
    }

    public function delete(User $user, Treasury $treasury): bool
    {
        return $user->hasRole('admin');
    }
}
