<?php

namespace App\Models;

use App\Tenancy\BelongsToTenant;
use Database\Factories\PatientFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;

#[Fillable(['first_name', 'last_name', 'email', 'phone', 'date_of_birth', 'gender', 'notes'])]
class Patient extends Model
{
    /** @use HasFactory<PatientFactory> */
    use BelongsToTenant, HasFactory, SoftDeletes;

    /** How long the dashboard's patient total may be served from cache; writes flush it sooner */
    private const COUNT_TTL_SECONDS = 600;

    protected static function booted(): void
    {
        $flush = fn (self $patient) => Cache::forget(self::countCacheKey((int) $patient->tenant_id));

        static::created($flush);
        static::deleted($flush);
        static::restored($flush);
    }

    /**
     * Patients of the current clinic: COUNT(*) over a large table on every dashboard load is
     * the expensive part of it, so the number is cached (Redis) until a patient is added,
     * deleted or restored.
     */
    public static function cachedCount(int $tenantId): int
    {
        return (int) Cache::remember(self::countCacheKey($tenantId), self::COUNT_TTL_SECONDS, fn () => self::query()->count());
    }

    private static function countCacheKey(int $tenantId): string
    {
        return "clinic:t{$tenantId}:patients-count";
    }

    protected function casts(): array
    {
        return [
            'date_of_birth' => 'date',
        ];
    }

    /**
     * The member account this record belongs to (patient self-service). Set by staff through
     * PatientRequest's account_email, never mass assigned.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<Appointment, $this>
     */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    protected function fullName(): Attribute
    {
        return Attribute::get(fn () => trim("{$this->first_name} {$this->last_name}"));
    }
}
