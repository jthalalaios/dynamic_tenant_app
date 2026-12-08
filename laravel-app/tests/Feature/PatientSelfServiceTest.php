<?php

use App\Enums\AppointmentStatus;
use App\Enums\TenantType;
use App\Models\Appointment;
use App\Models\Patient;

/*
 * Patients with an account (members) act on their own visits only: check in, undo the
 * check-in, cancel. They never see, nor can reach, anyone else's. Doctors act on every visit.
 */

beforeEach(function () {
    $this->clinic = $this->createTenant(TenantType::Doctor);
    $this->member = $this->createUser($this->clinic, 'member');
    $this->doctor = $this->createUser($this->clinic, 'doctor');

    $this->ownPatient = Patient::factory()->for($this->clinic)->create(['notes' => 'Allergic to penicillin']);
    $this->ownPatient->forceFill(['user_id' => $this->member->id])->save();
    $this->own = Appointment::factory()->for($this->ownPatient)->create(['notes' => 'Staff only']);

    $this->other = Appointment::factory()->for(Patient::factory()->for($this->clinic))->create();
});

it('lists only the member\'s own visits, without staff notes', function () {
    $response = $this->actingAsUser($this->member)->getJson('/api/v1/doctor/my/appointments')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->own->id)
        ->assertJsonPath('data.0.is_mine', true)
        ->assertJsonPath('data.0.abilities', ['check_in' => true, 'undo_check_in' => false, 'cancel' => true]);

    expect($response->json('data.0'))->not->toHaveKey('notes')
        ->and($response->json('data.0.patient'))->not->toHaveKey('notes');

    $this->actingAsUser($this->member)->getJson('/api/v1/doctor/my/appointments?when=past')->assertOk()->assertJsonCount(0, 'data');
});

it('returns no visits to a member whose account is not linked to a patient', function () {
    $stranger = $this->createUser($this->clinic, 'member');

    $this->actingAsUser($stranger)->getJson('/api/v1/doctor/my/appointments')->assertOk()->assertJsonCount(0, 'data');
});

it('keeps the staff lists closed to members', function () {
    $this->actingAsUser($this->member)->getJson('/api/v1/doctor/appointments')->assertForbidden();
    $this->actingAsUser($this->member)->getJson("/api/v1/doctor/appointments/{$this->own->id}")->assertForbidden();
    $this->actingAsUser($this->member)->getJson('/api/v1/doctor/dashboard')->assertForbidden();
});

it('lets a member check in, undo and cancel their own visit without going online', function () {
    $this->actingAsUser($this->member)->postJson("/api/v1/doctor/appointments/{$this->own->id}/check-in")
        ->assertOk()
        ->assertJsonPath('data.status', 'checked_in')
        ->assertJsonPath('data.checked_in_by.id', $this->member->id)
        ->assertJsonPath('data.abilities.undo_check_in', true);

    $this->actingAsUser($this->member)->deleteJson("/api/v1/doctor/appointments/{$this->own->id}/check-in")
        ->assertOk()
        ->assertJsonPath('data.status', 'scheduled');

    $this->actingAsUser($this->member)->postJson("/api/v1/doctor/appointments/{$this->own->id}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.abilities', ['check_in' => false, 'undo_check_in' => false, 'cancel' => false]);

    expect($this->own->fresh()->status)->toBe(AppointmentStatus::Cancelled);
});

it('refuses a member any action on someone else\'s visit', function (string $method, string $suffix) {
    $this->actingAsUser($this->member)->json($method, "/api/v1/doctor/appointments/{$this->other->id}/{$suffix}")->assertForbidden();

    expect($this->other->fresh()->status)->toBe(AppointmentStatus::Scheduled);
})->with([
    'check in' => ['POST', 'check-in'],
    'undo check-in' => ['DELETE', 'check-in'],
    'cancel' => ['POST', 'cancel'],
]);

it('refuses check-in to users with neither right', function () {
    $chatOnly = $this->createUser($this->clinic);

    $this->actingAsUser($chatOnly)->postJson("/api/v1/doctor/appointments/{$this->other->id}/check-in")->assertForbidden();
    $this->actingAsUser($chatOnly)->getJson('/api/v1/doctor/my/appointments')->assertForbidden();
});

it('lets front-desk staff check in their own visit, and only that one', function () {
    $receptionist = $this->createUser($this->clinic, 'receptionist');
    $this->ownPatient->forceFill(['user_id' => $receptionist->id])->save();

    $abilities = collect($this->actingAsUser($receptionist)->getJson('/api/v1/doctor/appointments')->assertOk()->json('data'))
        ->mapWithKeys(fn (array $row) => [$row['id'] => $row['abilities']['check_in']]);

    expect($abilities[$this->own->id])->toBeTrue()
        ->and($abilities[$this->other->id])->toBeFalse();

    $this->actingAsUser($receptionist)->postJson("/api/v1/doctor/appointments/{$this->own->id}/check-in")->assertOk();
    $this->actingAsUser($receptionist)->postJson("/api/v1/doctor/appointments/{$this->other->id}/check-in")->assertForbidden();
});

it('lets a doctor act on every visit while online', function () {
    $this->actingAsUser($this->doctor)->postJson("/api/v1/doctor/appointments/{$this->own->id}/check-in")
        ->assertConflict()
        ->assertJsonPath('code', 'user_offline');

    $this->actingAsUser($this->doctor)->postJson('/api/v1/doctor/presence/online');

    $this->actingAsUser($this->doctor)->postJson("/api/v1/doctor/appointments/{$this->own->id}/check-in")->assertOk();
    $this->actingAsUser($this->doctor)->deleteJson("/api/v1/doctor/appointments/{$this->own->id}/check-in")->assertOk();
    $this->actingAsUser($this->doctor)->postJson("/api/v1/doctor/appointments/{$this->other->id}/cancel")
        ->assertOk()
        ->assertJsonPath('data.status', 'cancelled');
});

it('links and unlinks a patient record to a member account by email', function () {
    $receptionist = $this->createUser($this->clinic, 'receptionist');
    $patient = Patient::factory()->for($this->clinic)->create();
    $newcomer = $this->createUser($this->clinic, 'member');

    $this->actingAsUser($receptionist)->patchJson("/api/v1/doctor/patients/{$patient->id}", ['account_email' => $newcomer->email])
        ->assertOk()
        ->assertJsonPath('data.account.id', $newcomer->id);

    expect($patient->fresh()->user_id)->toBe($newcomer->id);

    $this->actingAsUser($receptionist)->patchJson("/api/v1/doctor/patients/{$patient->id}", ['account_email' => null])
        ->assertOk()
        ->assertJsonPath('data.account', null);

    expect($patient->fresh()->user_id)->toBeNull();
});

it('refuses to link an unknown, foreign or already linked account', function () {
    $receptionist = $this->createUser($this->clinic, 'receptionist');
    $foreign = $this->createUser($this->createTenant(TenantType::Doctor), 'member');

    foreach (['nobody@example.test', $foreign->email, $this->member->email] as $email) {
        $this->actingAsUser($receptionist)
            ->postJson('/api/v1/doctor/patients', ['first_name' => 'Ann', 'last_name' => 'Lee', 'account_email' => $email])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('account_email');
    }

    // Re-saving the record that already holds the link is fine
    $this->actingAsUser($receptionist)
        ->patchJson("/api/v1/doctor/patients/{$this->ownPatient->id}", ['account_email' => $this->member->email])
        ->assertOk();
});

it('never mass assigns the account link', function () {
    $receptionist = $this->createUser($this->clinic, 'receptionist');

    $this->actingAsUser($receptionist)
        ->postJson('/api/v1/doctor/patients', ['first_name' => 'Ann', 'last_name' => 'Lee', 'user_id' => $this->doctor->id])
        ->assertCreated();

    expect(Patient::query()->withoutGlobalScopes()->where('user_id', $this->doctor->id)->exists())->toBeFalse();
});
