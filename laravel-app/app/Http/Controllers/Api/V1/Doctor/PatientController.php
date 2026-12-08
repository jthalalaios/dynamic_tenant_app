<?php

namespace App\Http\Controllers\Api\V1\Doctor;

use App\Http\Controllers\Concerns\ResourcePermissions;
use App\Http\Controllers\Controller;
use App\Http\Requests\Doctor\PatientRequest;
use App\Http\Resources\PatientResource;
use App\Models\Patient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;

class PatientController extends Controller implements HasMiddleware
{
    use ResourcePermissions;

    public static function middleware(): array
    {
        return self::permissionMiddleware('patients');
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $patients = Patient::query()
            ->with('user:id,name,email')
            ->when($request->string('search')->trim()->value(), fn ($q, string $term) => $q->where(
                fn ($q) => $q->whereLike('first_name', "%{$term}%")
                    ->orWhereLike('last_name', "%{$term}%")
                    ->orWhereLike('email', "%{$term}%")
                    ->orWhereLike('phone', "%{$term}%")
            ))
            // Index order (tenant_id, last_name, first_name, id): no sort step, and the id keeps
            // pages stable when names repeat
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->orderBy('id')
            ->paginate($this->perPage($request));

        return PatientResource::collection($patients);
    }

    public function store(PatientRequest $request): JsonResponse
    {
        $patient = $this->fill(new Patient, $request->payload());
        $patient->save();

        return (new PatientResource($patient->load('user:id,name,email')))->response()->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Patient $patient): PatientResource
    {
        return new PatientResource($patient->load('user:id,name,email'));
    }

    public function update(PatientRequest $request, Patient $patient): PatientResource
    {
        $this->fill($patient, $request->payload())->save();

        return new PatientResource($patient->load('user:id,name,email'));
    }

    public function destroy(Patient $patient): Response
    {
        $patient->delete();

        return response()->noContent();
    }

    /**
     * Mass-assignable attributes plus the account link, which is never mass assignable.
     *
     * @param  array<string, mixed>  $payload
     */
    private function fill(Patient $patient, array $payload): Patient
    {
        if (array_key_exists('user_id', $payload)) {
            $patient->forceFill(['user_id' => $payload['user_id']]);
            unset($payload['user_id']);
        }

        return $patient->fill($payload);
    }
}
