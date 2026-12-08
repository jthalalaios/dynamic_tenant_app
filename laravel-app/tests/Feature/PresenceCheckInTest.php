<?php

use App\Enums\AppointmentStatus;
use App\Enums\TenantType;
use App\Models\Appointment;
use App\Models\Patient;
use App\Models\PresenceSession;

beforeEach(function () {
    $this->clinic = $this->createTenant(TenantType::Doctor);
    $this->receptionist = $this->createUser($this->clinic, 'receptionist');
    // Checking other people in is a doctor's right (and an administrator's)
    $this->doctor = $this->createUser($this->clinic, 'doctor');
    $this->appointment = Appointment::factory()
        ->for(Patient::factory()->for($this->clinic))
        ->create(['tenant_id' => $this->clinic->id]);
});

it('refuses check-in while the user is offline', function () {
    $this->actingAsUser($this->doctor)
        ->postJson("/api/v1/doctor/appointments/{$this->appointment->id}/check-in")
        ->assertConflict()
        ->assertJsonPath('code', 'user_offline');

    expect($this->appointment->fresh()->status)->toBe(AppointmentStatus::Scheduled);
});

it('checks a patient in once the user is online', function () {
    $this->actingAsUser($this->doctor)->postJson('/api/v1/doctor/presence/online')
        ->assertOk()
        ->assertJsonPath('data.online', true);

    $this->actingAsUser($this->doctor)
        ->postJson("/api/v1/doctor/appointments/{$this->appointment->id}/check-in")
        ->assertOk()
        ->assertJsonPath('data.status', 'checked_in')
        ->assertJsonPath('data.checked_in_by.id', $this->doctor->id);
});

it('treats a session without a recent heartbeat as offline', function () {
    $this->actingAsUser($this->doctor)->postJson('/api/v1/doctor/presence/online');

    $this->travel(config('tenancy.presence.timeout_minutes') + 1)->minutes();

    $this->actingAsUser($this->doctor)->getJson('/api/v1/doctor/presence')->assertJsonPath('data.online', false);
    $this->actingAsUser($this->doctor)
        ->postJson("/api/v1/doctor/appointments/{$this->appointment->id}/check-in")
        ->assertJsonPath('code', 'user_offline');
});

it('keeps the session alive with heartbeats and ends it when going offline', function () {
    $this->actingAsUser($this->receptionist)->postJson('/api/v1/doctor/presence/online');

    $this->travel(config('tenancy.presence.timeout_minutes') - 1)->minutes();
    $this->actingAsUser($this->receptionist)->postJson('/api/v1/doctor/presence/heartbeat')->assertJsonPath('data.online', true);
    $this->travel(config('tenancy.presence.timeout_minutes') - 1)->minutes();
    $this->actingAsUser($this->receptionist)->getJson('/api/v1/doctor/presence')->assertJsonPath('data.online', true);

    $this->actingAsUser($this->receptionist)->postJson('/api/v1/doctor/presence/offline')->assertJsonPath('data.online', false);
    expect(PresenceSession::query()->withoutGlobalScopes()->whereNull('ended_at')->count())->toBe(0);
});

it('never opens two sessions for the same user', function () {
    $this->actingAsUser($this->receptionist)->postJson('/api/v1/doctor/presence/online');
    $this->actingAsUser($this->receptionist)->postJson('/api/v1/doctor/presence/online');

    expect(PresenceSession::query()->withoutGlobalScopes()->where('user_id', $this->receptionist->id)->count())->toBe(1);
});

it('never lets front-desk staff check other people in', function () {
    $this->actingAsUser($this->receptionist)->postJson('/api/v1/doctor/presence/online')->assertOk();

    $this->actingAsUser($this->receptionist)
        ->postJson("/api/v1/doctor/appointments/{$this->appointment->id}/check-in")
        ->assertForbidden();
    // Not through the generic status endpoint either (appointments.update)
    $this->actingAsUser($this->receptionist)
        ->patchJson("/api/v1/doctor/appointments/{$this->appointment->id}/status", ['status' => 'checked_in'])
        ->assertForbidden();

    expect($this->appointment->fresh()->status)->toBe(AppointmentStatus::Scheduled);

    // ...and the API does not offer it to them
    $this->actingAsUser($this->receptionist)->getJson('/api/v1/doctor/appointments')
        ->assertJsonPath('data.0.abilities.check_in', false);
});

it('lets a doctor undo a check-in while online', function () {
    $this->actingAsUser($this->doctor)->postJson('/api/v1/doctor/presence/online');
    $this->actingAsUser($this->doctor)->postJson("/api/v1/doctor/appointments/{$this->appointment->id}/check-in")
        ->assertOk()
        ->assertJsonPath('data.abilities.undo_check_in', true);

    $this->actingAsUser($this->doctor)->deleteJson("/api/v1/doctor/appointments/{$this->appointment->id}/check-in")
        ->assertOk()
        ->assertJsonPath('data.status', 'scheduled')
        ->assertJsonPath('data.checked_in_by', null)
        ->assertJsonPath('data.abilities.check_in', true);

    expect($this->appointment->fresh())
        ->status->toBe(AppointmentStatus::Scheduled)
        ->checked_in_at->toBeNull();

    // Nothing to undo any more
    $this->actingAsUser($this->doctor)->deleteJson("/api/v1/doctor/appointments/{$this->appointment->id}/check-in")
        ->assertUnprocessable()
        ->assertJsonPath('code', 'invalid_status_transition');
});

it('requires the presence.toggle permission to go online', function () {
    $clerk = $this->createUser($this->clinic);

    $this->actingAsUser($clerk)->postJson('/api/v1/doctor/presence/online')->assertForbidden();
});

it('follows the appointment state machine', function () {
    $this->actingAsUser($this->doctor)->postJson('/api/v1/doctor/presence/online');

    $this->actingAsUser($this->doctor)
        ->patchJson("/api/v1/doctor/appointments/{$this->appointment->id}/status", ['status' => 'completed'])
        ->assertUnprocessable()
        ->assertJsonPath('code', 'invalid_status_transition');

    $this->actingAsUser($this->doctor)->postJson("/api/v1/doctor/appointments/{$this->appointment->id}/check-in")->assertOk();
    $this->actingAsUser($this->doctor)->postJson("/api/v1/doctor/appointments/{$this->appointment->id}/check-in")
        ->assertJsonPath('code', 'invalid_status_transition');

    $this->actingAsUser($this->doctor)
        ->patchJson("/api/v1/doctor/appointments/{$this->appointment->id}/status", ['status' => 'completed'])
        ->assertOk()
        ->assertJsonPath('data.status', 'completed')
        ->assertJsonPath('data.allowed_transitions', []);
});

it('closes stale sessions from the scheduler command', function () {
    $this->actingAsUser($this->receptionist)->postJson('/api/v1/doctor/presence/online');
    $this->travel(config('tenancy.presence.timeout_minutes') + 1)->minutes();

    $this->artisan('presence:close-stale')->assertSuccessful();

    $session = PresenceSession::query()->withoutGlobalScopes()->first();
    expect($session->ended_at)->not->toBeNull()
        ->and($session->ended_at->equalTo($session->last_heartbeat_at))->toBeTrue();
});

it('shows today\'s queue on the dashboard in the viewer\'s timezone', function () {
    $this->doctor->update(['timezone' => 'Europe/Athens']);

    $this->actingAsUser($this->doctor)->getJson('/api/v1/doctor/dashboard')
        ->assertOk()
        ->assertJsonPath('data.stats.waiting', 1)
        ->assertJsonPath('data.queue.0.id', $this->appointment->id)
        ->assertJsonPath('data.queue.0.scheduled_at', $this->appointment->scheduled_at->copy()->setTimezone('Europe/Athens')->toIso8601String());
})->skip(fn () => now('Europe/Athens')->addHour()->isTomorrow(), 'The fixture appointment would fall on another local day');

it('keeps today\'s check-in queue for doctors and administrators', function () {
    $this->actingAsUser($this->receptionist)->getJson('/api/v1/doctor/dashboard')->assertForbidden();
    $this->actingAsUser($this->createUser($this->clinic, 'member'))->getJson('/api/v1/doctor/dashboard')->assertForbidden();
    $this->actingAsUser($this->createUser($this->clinic, 'admin'))->getJson('/api/v1/doctor/dashboard')->assertOk();
});
