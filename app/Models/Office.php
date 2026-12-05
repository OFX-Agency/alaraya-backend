<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An office that owns cars (vehicles of type "office"). */
class Office extends Model
{
    protected $fillable = ['name'];

    /** Office names are compared without surrounding or repeated spaces. */
    public static function normalizeName(?string $name): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $name));
    }

    /** The office with this name, created if it does not exist yet. Null for an empty name. */
    public static function findOrCreateByName(?string $name): ?self
    {
        $name = self::normalizeName($name);

        return $name === '' ? null : static::firstOrCreate(['name' => $name]);
    }

    public function vehicles()
    {
        return $this->hasMany(Vehicle::class);
    }
}
