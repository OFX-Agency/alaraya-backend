<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;

class Treasury extends Model
{
    use HasFactory, LogsActivity;

    protected $fillable = [
        'name',
        'is_main',
        'balance',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('treasury');
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        $activity->description = class_basename($this) . " {$eventName}";
    }

    public function users()
    {
        return $this->belongsToMany(User::class, 'treasury_user');
    }
    public function shipOrders()
    {
        return $this->belongsToMany(
            ShipOrderData::class,
            'order_treasury',
            'treasury_id',
            'ship_order_data_id'
        );
    }
    public function receivableTransactions()
    {
        return $this->hasMany(TreasuryTransactions::class, 'receivable_id');
    }

    public function payableTransactions()
    {
        return $this->hasMany(TreasuryTransactions::class, 'payable_id');
    }

    public function deductions()
    {
        return $this->hasMany(TreasuryDeduction::class);
    }

    public function shiftHandles()
    {
        return $this->hasMany(TreasuryShiftHandle::class);
    }

    /**
     * Treasuries the user may see: all of them for admins and users with
     * `view_any treasury`, otherwise only the ones the user is assigned to.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if ($user->hasRole('admin') || $user->can('view_any treasury')) {
            return $query;
        }

        return $query->whereHas('users', fn (Builder $q) => $q->where('users.id', $user->id));
    }

    public function hasLedgerHistory(): bool
    {
        return $this->receivableTransactions()->exists()
            || $this->payableTransactions()->exists()
            || $this->deductions()->exists()
            || $this->shiftHandles()->exists()
            || TransportReceipt::where('treasury_id', $this->id)->exists()
            || OrderReceipt::where('treasury_id', $this->id)->exists();
    }
}
