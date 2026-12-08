<?php

namespace App\Policies;

use App\Models\Appointment;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Who may move a visit through check-in and cancellation.
 *
 * - appointments.check-in (doctors; administrators hold every permission): any visit.
 * - appointments.self (members, front desk): only visits whose patient record is linked to
 *   their own account. Everyone else never sees the action.
 *
 * Whether the visit's status allows the step is the service's rule (AppointmentService); the
 * resource combines both into `abilities` so clients only offer what will succeed.
 */
class AppointmentPolicy
{
    public function checkIn(User $user, Appointment $appointment): Response
    {
        return $this->checkInRights($user, $appointment);
    }

    public function undoCheckIn(User $user, Appointment $appointment): Response
    {
        return $this->checkInRights($user, $appointment);
    }

    /**
     * Staff who manage appointments cancel any visit; a patient cancels their own.
     */
    public function cancel(User $user, Appointment $appointment): Response
    {
        return $user->hasPermission('appointments.update') || $this->ownsAsPatient($user, $appointment)
            ? Response::allow()
            : Response::deny(__('messages.forbidden'));
    }

    public function actsOnAnyVisit(User $user): bool
    {
        return $user->hasPermission('appointments.check-in');
    }

    public function ownsAsPatient(User $user, Appointment $appointment): bool
    {
        return $user->hasPermission('appointments.self') && $appointment->isOwnedBy($user);
    }

    private function checkInRights(User $user, Appointment $appointment): Response
    {
        // The permission check is in memory; ownership may cost a query, so it runs last
        return $this->actsOnAnyVisit($user) || $this->ownsAsPatient($user, $appointment)
            ? Response::allow()
            : Response::deny(__('messages.forbidden'));
    }
}
