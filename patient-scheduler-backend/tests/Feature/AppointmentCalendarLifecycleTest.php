<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\AppointmentGoogleCalendarEvent;
use App\Models\CaseType;
use App\Models\GoogleCalendarConnection;
use App\Models\PatientCase;
use App\Models\PatientCaseTask;
use App\Models\User;
use App\Services\GoogleCalendarSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

class AppointmentCalendarLifecycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_create_and_update_succeed_when_google_synchronization_fails(): void
    {
        [$user, $task] = $this->makeTask();
        $this->makeConnection($user);
        $syncService = Mockery::mock(GoogleCalendarSyncService::class);
        $syncService->shouldReceive('syncAppointment')->twice()->andReturn(false);
        $this->app->instance(GoogleCalendarSyncService::class, $syncService);
        $this->actingAs($user, 'sanctum');

        $created = $this->postJson('/api/appointments', $this->payload($task->id))
            ->assertCreated()
            ->assertJsonPath('appointment_date', '2026-12-01')
            ->json();

        $this->putJson('/api/appointments/'.$created['id'], $this->payload($task->id, '2026-12-02'))
            ->assertOk()
            ->assertJsonPath('appointment_date', '2026-12-02');

        $this->assertDatabaseHas('appointments', [
            'id' => $created['id'],
            'appointment_date' => '2026-12-02',
        ]);
    }

    public function test_disconnected_google_calendar_does_not_change_appointment_crud(): void
    {
        [$user, $task] = $this->makeTask();
        $syncService = Mockery::mock(GoogleCalendarSyncService::class);
        $syncService->shouldNotReceive('syncAppointment');
        $syncService->shouldReceive('deleteAppointment')->once()->andReturn(false);
        $this->app->instance(GoogleCalendarSyncService::class, $syncService);
        $this->actingAs($user, 'sanctum');

        $appointment = $this->postJson('/api/appointments', $this->payload($task->id))
            ->assertCreated()
            ->json();

        $this->deleteJson('/api/appointments/'.$appointment['id'])->assertNoContent();
        $this->assertDatabaseMissing('appointments', ['id' => $appointment['id']]);
    }

    public function test_appointment_reads_and_mutations_are_scoped_to_the_owner(): void
    {
        [$owner, $task, $appointment] = $this->makeTaskWithAppointment();
        $otherUser = User::factory()->create();

        $this->actingAs($otherUser, 'sanctum')
            ->getJson('/api/appointments/'.$appointment->id)
            ->assertNotFound();

        $this->putJson('/api/appointments/'.$appointment->id, $this->payload($task->id, '2026-12-02'))
            ->assertNotFound();

        $this->deleteJson('/api/appointments/'.$appointment->id)->assertNotFound();

        $this->assertDatabaseHas('appointments', ['id' => $appointment->id]);
    }

    public function test_foreign_patient_tasks_cannot_be_used_to_create_appointments(): void
    {
        [, $foreignTask] = $this->makeTask();
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/appointments', $this->payload($foreignTask->id))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('task_ids');

        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_scheduled_time_conflicts_are_rejected_but_cancelled_appointments_can_be_moved(): void
    {
        [$user, $task] = $this->makeTask();
        $otherTask = PatientCaseTask::create([
            'patient_case_id' => $task->patient_case_id,
            'title' => 'Follow-up',
            'status' => 'pending',
        ]);
        $this->actingAs($user, 'sanctum');

        $appointment = $this->postJson('/api/appointments', $this->payload($task->id))
            ->assertCreated()
            ->json();

        $otherPayload = $this->payload($otherTask->id);
        $otherPayload['start_time'] = '10:15';
        $otherPayload['end_time'] = '11:00';
        $this->postJson('/api/appointments', $otherPayload)->assertCreated();

        $conflictingPayload = $this->payload($task->id);
        $conflictingPayload['start_time'] = '10:30';
        $conflictingPayload['end_time'] = '10:45';
        $this->putJson('/api/appointments/'.$appointment['id'], $conflictingPayload)
            ->assertStatus(409);

        $conflictingPayload['status'] = 'cancelled';
        $this->putJson('/api/appointments/'.$appointment['id'], $conflictingPayload)
            ->assertOk()
            ->assertJsonPath('status', 'cancelled');
    }

    public function test_patient_case_and_task_access_is_scoped_to_the_owner(): void
    {
        [$owner, $task] = $this->makeTask();
        $patient = $task->patientCase->patient;
        $otherUser = User::factory()->create();

        $this->actingAs($otherUser, 'sanctum')
            ->getJson('/api/patients')
            ->assertOk()
            ->assertExactJson([]);

        $this->getJson('/api/patients/'.$patient->id)->assertNotFound();
        $this->putJson('/api/patients/'.$patient->id, [
            'first_name' => 'Changed',
            'last_name' => 'Patient',
        ])->assertNotFound();
        $this->deleteJson('/api/patients/'.$patient->id)->assertNotFound();

        $this->getJson('/api/patient-cases/'.$task->patient_case_id)->assertNotFound();
        $this->putJson('/api/patient-cases/'.$task->patient_case_id, [
            'patient_id' => $patient->id,
            'case_type_id' => $task->patientCase->case_type_id,
        ])->assertNotFound();
        $this->deleteJson('/api/patient-cases/'.$task->patient_case_id)->assertNotFound();

        $this->postJson('/api/patient-cases', [
            'patient_id' => $patient->id,
            'case_type_id' => $task->patientCase->case_type_id,
        ])->assertNotFound();

        $this->getJson('/api/patient-case-tasks?patient_case_id='.$task->patient_case_id)
            ->assertOk()
            ->assertExactJson([]);
        $this->putJson('/api/patient-case-tasks/'.$task->id, [
            'status' => 'pending',
        ])->assertNotFound();

        $this->assertDatabaseHas('patients', ['id' => $patient->id, 'user_id' => $owner->id]);
    }

    public function test_deleting_a_patient_case_schedules_deletion_of_its_calendar_event(): void
    {
        [$user, $task] = $this->makeTask();
        $appointment = $this->createAppointment($task);
        AppointmentGoogleCalendarEvent::create([
            'user_id' => $user->id,
            'appointment_id' => $appointment->id,
            'google_calendar_id' => 'primary',
            'google_event_id' => 'event-123',
            'status' => 'synced',
            'sync_action' => 'upsert',
        ]);
        $this->actingAs($user, 'sanctum')
            ->deleteJson('/api/patient-cases/'.$task->patient_case_id)
            ->assertNoContent();

        $this->assertDatabaseMissing('patient_cases', ['id' => $task->patient_case_id]);
        $this->assertDatabaseMissing('appointments', ['id' => $appointment->id]);
        $this->assertDatabaseHas('appointment_google_calendar_events', [
            'appointment_id' => null,
            'deleted_appointment_id' => $appointment->id,
            'google_event_id' => 'event-123',
            'sync_action' => 'delete',
            'status' => 'failed',
        ]);
    }

    public function test_deleting_a_patient_schedules_deletion_of_its_calendar_event(): void
    {
        [$user, $task] = $this->makeTask();
        $appointment = $this->createAppointment($task);
        AppointmentGoogleCalendarEvent::create([
            'user_id' => $user->id,
            'appointment_id' => $appointment->id,
            'google_calendar_id' => 'primary',
            'google_event_id' => 'event-456',
            'status' => 'synced',
            'sync_action' => 'upsert',
        ]);
        $this->actingAs($user, 'sanctum')
            ->deleteJson('/api/patients/'.$task->patientCase->patient_id)
            ->assertNoContent();

        $this->assertDatabaseMissing('patients', ['id' => $task->patientCase->patient_id]);
        $this->assertDatabaseHas('appointment_google_calendar_events', [
            'appointment_id' => null,
            'deleted_appointment_id' => $appointment->id,
            'google_event_id' => 'event-456',
            'sync_action' => 'delete',
            'status' => 'failed',
        ]);
    }

    private function makeTaskWithAppointment(): array
    {
        [$user, $task] = $this->makeTask();
        $appointment = $this->createAppointment($task);

        return [$user, $task, $appointment];
    }

    private function createAppointment(PatientCaseTask $task): Appointment
    {
        $appointment = Appointment::create([
            'patient_case_id' => $task->patient_case_id,
            'appointment_date' => '2026-12-01',
            'start_time' => '09:30',
            'end_time' => '10:15',
            'status' => 'scheduled',
        ]);
        $appointment->tasks()->attach($task->id);

        return $appointment;
    }

    private function makeTask(): array
    {
        $user = User::factory()->create();
        $patient = $user->patients()->create([
            'first_name' => 'Test',
            'last_name' => 'Patient',
        ]);
        $caseType = CaseType::create(['name' => 'Type '.uniqid()]);
        $patientCase = PatientCase::create([
            'patient_id' => $patient->id,
            'case_type_id' => $caseType->id,
        ]);
        $task = PatientCaseTask::create([
            'patient_case_id' => $patientCase->id,
            'title' => 'Consultation',
            'status' => 'pending',
        ]);

        return [$user, $task];
    }

    private function makeConnection(User $user): GoogleCalendarConnection
    {
        return GoogleCalendarConnection::create([
            'user_id' => $user->id,
            'google_account_id' => 'account-'.$user->id,
            'google_email' => 'user@example.com',
            'refresh_token' => 'encrypted-refresh-token',
            'status' => 'connected',
        ]);
    }

    private function payload(int $taskId, string $date = '2026-12-01'): array
    {
        return [
            'task_ids' => [$taskId],
            'appointment_date' => $date,
            'start_time' => '09:30',
            'end_time' => '10:15',
            'status' => 'scheduled',
            'notes' => null,
        ];
    }
}
