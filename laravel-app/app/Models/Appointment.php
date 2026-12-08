<?php

namespace App\Models;

use App\Enums\AppointmentReason;
use App\Enums\AppointmentStatus;
use App\Payments\Contracts\Payable;
use App\Payments\HasPayments;
use App\Tenancy\BelongsToTenant;
use Database\Factories\AppointmentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['patient_id', 'doctor_id', 'scheduled_at', 'duration_minutes', 'reason', 'notes', 'fee_cents', 'currency'])]
class Appointment extends Model implements Payable
{
    /** @use HasFactory<AppointmentFactory> */
    use BelongsToTenant, HasFactory, HasPayments, SoftDeletes;

    protected $attributes = [
        'status' => 'scheduled',
        'fee_cents' => 0,
    ];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'completed_at' => 'datetime',
            'duration_minutes' => 'integer',
            'fee_cents' => 'integer',
            'paid_at' => 'datetime',
            'reason' => AppointmentReason::class,
            'status' => AppointmentStatus::class,
        ];
    }

    public function paymentAmount(): int
    {
        return $this->fee_cents;
    }

    public function paymentCurrency(): string
    {
        return $this->currency;
    }

    public function paymentDescription(): string
    {
        // The clinic's wall time: that is what the patient booked
        $when = $this->scheduled_at->copy()->setTimezone($this->tenant?->timezone ?: 'UTC')->format('Y-m-d H:i');

        return __('messages.payment_description_visit', ['date' => $when]);
    }

    public function paymentCustomerEmail(): ?string
    {
        return $this->patient?->email;
    }

    public function paymentReturnPath(): string
    {
        return '/clinic/appointments';
    }

    public function canAcceptPayment(): bool
    {
        return $this->fee_cents > 0
            && $this->paid_at === null
            && ! in_array($this->status, [AppointmentStatus::Cancelled, AppointmentStatus::NoShow], true);
    }

    public function markPaid(Payment $payment): bool
    {
        if (! $this->canAcceptPayment()) {
            return false;
        }

        $this->forceFill(['paid_at' => $payment->paid_at ?? now()])->save();

        return true;
    }

    /**
     * The visit belongs to $user: its patient record is linked to that account. Uses the loaded
     * patient when there is one (lists eager load it), else reads the single column it needs.
     */
    public function isOwnedBy(User $user): bool
    {
        $ownerId = $this->relationLoaded('patient')
            ? $this->patient?->user_id
            : Patient::query()->withoutGlobalScopes()->whereKey($this->patient_id)->value('user_id');

        return $ownerId !== null && (int) $ownerId === (int) $user->getKey();
    }

    /**
     * @return BelongsTo<Patient, $this>
     */
    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class)->withTrashed();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function doctor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'doctor_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function checkedInBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'checked_in_by');
    }
}
