<?php

namespace Tests\Feature;

use App\Models\CaseType;
use App\Models\PatientCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CaseTypeManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_case_type_names_are_trimmed_and_active_state_is_persisted(): void
    {
        $user = User::factory()->create();

        $created = $this->actingAs($user, 'sanctum')
            ->postJson('/api/case-types', [
                'name' => '  Root canal  ',
                'description' => null,
                'checklist_items' => [],
            ])
            ->assertCreated()
            ->assertJsonPath('name', 'Root canal')
            ->assertJsonPath('active', true)
            ->json();

        $this->putJson('/api/case-types/'.$created['id'], [
            'name' => 'Root canal',
            'description' => null,
            'checklist_items' => [],
            'active' => false,
        ])->assertOk()->assertJsonPath('active', false);

        $this->assertDatabaseHas('case_types', [
            'id' => $created['id'],
            'name' => 'Root canal',
            'active' => false,
        ]);
    }

    public function test_inactive_case_types_cannot_be_assigned_to_new_cases_or_deleted_when_referenced(): void
    {
        $user = User::factory()->create();
        $patient = $user->patients()->create([
            'first_name' => 'Test',
            'last_name' => 'Patient',
        ]);
        $caseType = CaseType::create([
            'name' => 'Inactive type',
            'active' => false,
        ]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/patient-cases', [
                'patient_id' => $patient->id,
                'case_type_id' => $caseType->id,
                'details' => null,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('case_type_id');

        $existingCase = PatientCase::create([
            'patient_id' => $patient->id,
            'case_type_id' => $caseType->id,
        ]);

        $this->deleteJson('/api/case-types/'.$caseType->id)->assertStatus(409);

        $this->putJson('/api/patient-cases/'.$existingCase->id, [
            'patient_id' => $patient->id,
            'case_type_id' => $caseType->id,
            'details' => 'Historical case remains editable',
        ])->assertOk();
    }
}
