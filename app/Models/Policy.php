<?php

namespace App\Models;

use App\Support\NumberSequence;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Models\Activity;
use Spatie\Activitylog\Traits\LogsActivity;

class Policy extends Model
{
    // Deleted policies are soft-deleted and hidden from every query by default.
    use HasFactory, LogsActivity, SoftDeletes;

    protected $fillable = [
        'user_id',
        'ship_order_data_id',
        'operating_order_id',
        'policy_number',
        'covenant_amount',
        'policy_type',
        'policy_aging_date',
        'policy_loading_date',
        'settled',
        'clearance_date',
        'settled_user',
        'settled_by_id',
        'settled_at',
    ];

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logFillable()
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('policies');
    }

    public function tapActivity(Activity $activity, string $eventName): void
    {
        $activity->description = class_basename($this)." {$eventName}";
    }

    protected $casts = [
        'policy_type' => 'boolean',
        // Stored as DECIMAL(15,2); kept as a JSON number for the frontend.
        // Money arithmetic must go through ReceiptAccounting cents, not this float.
        'covenant_amount' => 'float',
        'policy_aging_date' => 'string',
        'policy_loading_date' => 'string',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Who settled the bill (settled_by_id). Not loaded by default. */
    public function settledBy()
    {
        return $this->belongsTo(User::class, 'settled_by_id');
    }

    /**
     * Who settled the bill, read from settled_by_id; serialized as "settler", a key that
     * clashes with no column. Reports use this one.
     */
    public function settler()
    {
        return $this->belongsTo(User::class, 'settled_by_id');
    }

    /**
     * Old relation on the old settled_user column (same name as the column, which breaks
     * activity logging on fresh models). Still loaded for frontends that read it; to be
     * removed once the frontend reading "settler" is deployed.
     */
    public function settled_user()
    {
        return $this->belongsTo(User::class, 'settled_user');
    }

    public function transportReceipts()
    {
        return $this->hasOne(TransportReceipt::class);
    }

    public function shipOrderData()
    {
        return $this->belongsTo(ShipOrderData::class);
    }

    public function operatingOrder()
    {
        return $this->belongsTo(OperatingOrder::class);
    }

    public function vehicleDriverAssignments()
    {
        return $this->hasOne(VehicleDriverAssignment::class);
    }

    /** The bill number shown before saving. Nothing is reserved until the bill is saved. */
    public static function generatePolicyNumber()
    {
        return sprintf('BL-%05d', NumberSequence::peek('policy'));
    }

    /**
     * Takes the next bill number from the shared counter (safe when several people save
     * at once). Numbers of deleted bills are never reused; used numbers are skipped.
     */
    public static function nextPolicyNumber(): string
    {
        do {
            $number = sprintf('BL-%05d', NumberSequence::next('policy')); // BL-00001, BL-00002, ...
        } while (static::withTrashed()->where('policy_number', $number)->exists());

        return $number;
    }

    public static function boot()
    {
        parent::boot();

        static::creating(function ($policy) {
            if (empty($policy->policy_number)) {
                $policy->policy_number = self::nextPolicyNumber();
            }
        });
    }
}
