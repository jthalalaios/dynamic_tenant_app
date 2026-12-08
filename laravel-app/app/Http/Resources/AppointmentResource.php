<?php

namespace App\Http\Resources;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Appointment */
class AppointmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $viewer = $request->user();

        return [
            'id' => $this->id,
            'scheduled_at' => to_user_timezone($this->scheduled_at),
            'duration_minutes' => $this->duration_minutes,
            'reason' => $this->reason->value,
            'status' => $this->status->value,
            'allowed_transitions' => array_map(fn ($s) => $s->value, $this->status->transitions()),
            'checked_in_at' => to_user_timezone($this->checked_in_at),
            'completed_at' => to_user_timezone($this->completed_at),
            // Staff notes; a patient viewing their own visit does not see them
            'notes' => $this->when($viewer?->hasPermission('appointments.view') ?? false, fn () => $this->notes),
            'fee_cents' => $this->fee_cents,
            'currency' => $this->currency,
            'paid_at' => to_user_timezone($this->paid_at),
            'can_pay' => $this->canAcceptPayment(),
            // The viewer is this visit's patient: acting on it needs no presence (see AppointmentService)
            'is_mine' => $viewer !== null && $this->isOwnedBy($viewer),
            'abilities' => $this->abilities($viewer),
            'payment' => $this->whenLoaded('latestPayment', fn () => $this->latestPayment ? new PaymentResource($this->latestPayment) : null),
            'patient' => new PatientResource($this->whenLoaded('patient')),
            'doctor' => $this->whenLoaded('doctor', fn () => $this->doctor ? ['id' => $this->doctor->id, 'name' => $this->doctor->name] : null),
            'checked_in_by' => $this->whenLoaded('checkedInBy', fn () => $this->checkedInBy ? ['id' => $this->checkedInBy->id, 'name' => $this->checkedInBy->name] : null),
        ];
    }

    /**
     * What the viewer may do with this visit right now: their rights (AppointmentPolicy) and the
     * status machine together, so clients offer exactly the actions the API will accept.
     *
     * @return array{check_in: bool, undo_check_in: bool, cancel: bool}
     */
    private function abilities(?User $viewer): array
    {
        if ($viewer === null) {
            return ['check_in' => false, 'undo_check_in' => false, 'cancel' => false];
        }

        $status = $this->status;

        return [
            'check_in' => $status->canTransitionTo(AppointmentStatus::CheckedIn) && $viewer->can('checkIn', $this->resource),
            'undo_check_in' => $status === AppointmentStatus::CheckedIn && $viewer->can('undoCheckIn', $this->resource),
            'cancel' => $status->canTransitionTo(AppointmentStatus::Cancelled) && $viewer->can('cancel', $this->resource),
        ];
    }
}
