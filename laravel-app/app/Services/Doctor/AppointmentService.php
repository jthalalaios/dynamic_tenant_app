<?php

namespace App\Services\Doctor;

use App\Enums\AppointmentStatus;
use App\Exceptions\BusinessRuleException;
use App\Models\Appointment;
use App\Models\User;
use App\Payments\PaymentService;
use Illuminate\Support\Facades\DB;

/**
 * Appointment state changes. Who may ask for one is AppointmentPolicy's call (HTTP layer);
 * the rules every caller must respect (jobs, console, ...) are enforced here:
 *
 * - the status machine (AppointmentStatus::transitions());
 * - staff acting on someone else's visit must be online; a patient acting on their own is not
 *   staff on duty, so presence does not apply to them.
 */
class AppointmentService
{
    public function __construct(
        private readonly PresenceService $presence,
        private readonly PaymentService $payments,
    ) {}

    public function checkIn(Appointment $appointment, User $actor): Appointment
    {
        $this->assertOnDutyUnlessOwner($appointment, $actor);

        return DB::transaction(function () use ($appointment, $actor) {
            $appointment = $this->lock($appointment);

            $this->assertTransition($appointment, AppointmentStatus::CheckedIn);

            $appointment->forceFill([
                'status' => AppointmentStatus::CheckedIn,
                'checked_in_at' => now(),
                'checked_in_by' => $actor->getKey(),
            ])->save();

            return $appointment;
        });
    }

    /**
     * Undo a check-in: the visit is waiting again and no longer records who checked it in.
     */
    public function undoCheckIn(Appointment $appointment, User $actor): Appointment
    {
        $this->assertOnDutyUnlessOwner($appointment, $actor);

        return DB::transaction(function () use ($appointment) {
            $appointment = $this->lock($appointment);

            $this->assertTransition($appointment, AppointmentStatus::Scheduled);

            $appointment->forceFill([
                'status' => AppointmentStatus::Scheduled,
                'checked_in_at' => null,
                'checked_in_by' => null,
            ])->save();

            return $appointment;
        });
    }

    public function transition(Appointment $appointment, AppointmentStatus $next, User $actor): Appointment
    {
        // Check-in and its undo carry their own bookkeeping (who, when) and presence rule
        if ($next === AppointmentStatus::CheckedIn) {
            return $this->checkIn($appointment, $actor);
        }

        if ($next === AppointmentStatus::Scheduled) {
            return $this->undoCheckIn($appointment, $actor);
        }

        $appointment = DB::transaction(function () use ($appointment, $next) {
            $appointment = $this->lock($appointment);

            $this->assertTransition($appointment, $next);

            $appointment->forceFill([
                'status' => $next,
                'completed_at' => $next === AppointmentStatus::Completed ? now() : $appointment->completed_at,
            ])->save();

            return $appointment;
        });

        // After the commit: a cancelled visit refunds its fee; a no-show keeps it but stops collecting
        if ($next === AppointmentStatus::Cancelled) {
            $this->payments->payableCancelled($appointment);
        } elseif ($next === AppointmentStatus::NoShow) {
            $this->payments->voidOpenCheckouts($appointment);
        }

        return $appointment;
    }

    private function assertOnDutyUnlessOwner(Appointment $appointment, User $actor): void
    {
        if (! $appointment->isOwnedBy($actor) && ! $this->presence->isOnline($actor)) {
            throw new BusinessRuleException(__('messages.must_be_online'), 'user_offline');
        }
    }

    private function lock(Appointment $appointment): Appointment
    {
        return Appointment::query()->lockForUpdate()->findOrFail($appointment->getKey());
    }

    private function assertTransition(Appointment $appointment, AppointmentStatus $next): void
    {
        if (! $appointment->status->canTransitionTo($next)) {
            throw new BusinessRuleException(
                __('messages.invalid_transition', ['from' => $appointment->status->value, 'to' => $next->value]),
                'invalid_status_transition',
                422,
            );
        }
    }
}
