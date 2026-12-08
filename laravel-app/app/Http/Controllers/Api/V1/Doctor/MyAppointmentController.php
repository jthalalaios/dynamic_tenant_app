<?php

namespace App\Http\Controllers\Api\V1\Doctor;

use App\Http\Controllers\Controller;
use App\Http\Resources\AppointmentResource;
use App\Models\Appointment;
use App\Models\Patient;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * Patient self-service: the signed-in member's own visits (appointments.self). Acting on one
 * goes through the shared check-in / undo / cancel endpoints, which AppointmentPolicy limits
 * to the member's own visits.
 */
class MyAppointmentController extends Controller
{
    public function __invoke(Request $request): AnonymousResourceCollection
    {
        $request->validate(['when' => ['nullable', 'in:upcoming,past']]);

        // One indexed lookup (patients.user_id is unique); no record linked = no visits
        $patientId = Patient::query()->where('user_id', $request->user()->getKey())->value('id');
        $past = $request->input('when') === 'past';
        // "Today" is the member's own day: this morning's visit is still upcoming until midnight
        $startOfToday = now(user_timezone())->startOfDay()->utc();

        // Served by appointments (patient_id, scheduled_at), in either direction
        $appointments = Appointment::query()
            ->where('patient_id', $patientId ?? 0)
            ->where('scheduled_at', $past ? '<' : '>=', $startOfToday)
            ->with(['patient', 'doctor:id,name', 'checkedInBy:id,name', 'latestPayment'])
            ->orderBy('scheduled_at', $past ? 'desc' : 'asc')
            ->orderBy('id', $past ? 'desc' : 'asc')
            ->paginate($this->perPage($request));

        return AppointmentResource::collection($appointments);
    }
}
