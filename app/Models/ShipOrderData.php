<?php

namespace App\Models;

use App\Support\NumberSequence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;

class ShipOrderData extends Model
{
    use HasFactory, LogsActivity;

    protected $fillable = [
        'order_number',
        'order_type',
        'client_requirements',
        'noloans',
        'shipping_date',
        'aging_date',
        'notes',
        'containers_type',
        'containers_number',
        'loading_way',
        'transfers_count',
        'handel_way',
    ];

    protected $casts = [
        // Stored as DECIMAL(15,2); kept as a JSON number for the frontend.
        'noloans' => 'float',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('ship_orders');
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        $activity->description = class_basename($this)." {$eventName}";
    }

    /**
     * Orders the user may see: every order for admins and holders of the given
     * "view_any" permission, otherwise only orders charged to one of the user's
     * treasuries. A missing user (e.g. a deleted share-link owner) sees nothing.
     */
    public function scopeVisibleTo(Builder $query, ?User $user, string $permission = 'view_any ship_order_data'): Builder
    {
        if (! $user) {
            return $query->whereRaw('1 = 0');
        }
        if ($user->hasRole('admin') || $user->can($permission)) {
            return $query;
        }

        return $query->whereHas('treasuries', fn (Builder $q) => $q->whereIn('treasuries.id', $user->treasuries()->pluck('treasuries.id')));
    }

    /** Format of numbers the system hands out, e.g. ORD-2026-12-02-0042. */
    public const AUTO_NUMBER_PATTERN = '/^ORD-\d{4}-\d{2}-\d{2}-\d{4,}$/';

    private static function formatOrderNumber(int $sequence): string
    {
        $today = now();

        return sprintf('ORD-%d-%02d-%02d-%04d', $today->year, $today->month, $today->day, $sequence);
    }

    /**
     * Takes the next order number from the shared counter (safe when several people
     * save at once) and skips any number already used, e.g. by imported data.
     * The counter continues across days; it is not reset daily.
     */
    public static function nextOrderNumber(): string
    {
        do {
            $number = self::formatOrderNumber(NumberSequence::next('ship_order'));
        } while (static::where('order_number', $number)->exists());

        return $number;
    }

    /** The number shown on the new-order form. Nothing is reserved until the order is saved. */
    public static function suggestedOrderNumber(): string
    {
        return self::formatOrderNumber(NumberSequence::peek('ship_order'));
    }

    /** Stop with 403 unless the user may see this order (ShipOrderDataPolicy::view). */
    public static function authorizeVisible(?User $user, ?int $id, string $permission = 'view_any ship_order_data'): void
    {
        $order = $id === null ? null : static::find($id);
        abort_unless($order, 403, \App\Policies\ShipOrderDataPolicy::DENIED);
        \App\Support\Access::authorize($user, 'view', [$order, $permission]);
    }

    public function treasuries()
    {
        return $this->belongsToMany(
            Treasury::class,
            'order_treasury'
        );
    }

    public function orderReceipts()
    {
        return $this->hasMany(OrderReceipt::class, 'ship_order_id');
    }

    public function transportReceipt()
    {
        return $this->hasMany(TransportReceipt::class, 'ship_order_id', 'id');
    }

    public function operatingOrder()
    {
        return $this->hasOne(OperatingOrder::class);
    }

    public function shipLineClients()
    {
        return $this->hasMany(ShipLineClient::class, 'ship_order_data_id');
    }

    public function shipPolicies()
    {
        return $this->hasMany(ShipPolicy::class, 'ship_order_data_id');
    }

    public function shipBookings()
    {
        return $this->hasMany(ShipBooking::class, 'ship_order_data_id');
    }

    public function shipContactData()
    {
        return $this->hasOne(ShipContactData::class, 'ship_order_data_id');
    }

    public function getShipOrderType()
    {
        if ($this->shipPolicies()->exists()) {
            return $this->shipPolicies()->first();
        } elseif ($this->shipBookings()->exists()) {
            return $this->shipBookings()->first();
        }

        return null;
    }

    public function policies()
    {
        return $this->hasMany(Policy::class);
    }

    public function canCreateMorePolicies()
    {
        return $this->policies()->count() < $this->transfers_count;
    }

    public function remainingPolicySlots()
    {
        return max(0, $this->transfers_count - $this->policies()->count());
    }
}
