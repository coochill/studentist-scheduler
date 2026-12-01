<?php

namespace App\Http\Controllers;

use App\Models\Appointment;
use App\Models\Patient;
use App\Services\GoogleCalendarSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PatientController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $search = trim((string) $request->query('search', ''));

        $patients = Patient::query()
            ->with('patientCases.caseType', 'patientCases.tasks')   // ← unchanged
            ->where('user_id', $request->user()->getKey())
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('first_name', 'like', "%{$search}%")
                        ->orWhere('last_name', 'like', "%{$search}%");
                });
            })
            ->orderBy('last_name')
            ->orderBy('first_name')
            ->get();

        return response()->json($patients);
    }

    public function store(Request $request): JsonResponse
    {
        $patient = $request->user()->patients()->create($this->validatedData($request));

        return response()->json($patient->load('patientCases.caseType', 'patientCases.tasks'), 201);
    }

    public function show(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, $request->user()->getKey());

        return response()->json($patient->load(
            'patientCases.caseType.checklistItems',
            'patientCases.images',
            'patientCases.tasks.appointments',
        ));
    }

    public function update(Request $request, Patient $patient): JsonResponse
    {
        $this->authorizePatient($patient, $request->user()->getKey());
        $patient->update($this->validatedData($request));

        return response()->json($patient->fresh()->load('patientCases.caseType', 'patientCases.tasks'));
    }

    public function destroy(Request $request, Patient $patient, GoogleCalendarSyncService $syncService): JsonResponse
    {
        $this->authorizePatient($patient, $request->user()->getKey());
        $connection = $request->user()->googleCalendarConnection;
        $appointments = Appointment::query()
            ->whereHas('patientCase', fn ($query) => $query->where('patient_id', $patient->getKey()))
            ->get();

        foreach ($appointments as $appointment) {
            $syncService->deleteAppointment($connection, $appointment);
        }

        $patient->delete();

        return response()->json(null, 204);
    }

    private function authorizePatient(Patient $patient, int $userId): void
    {
        abort_unless((int) $patient->user_id === $userId, 404);
    }

    private function validatedData(Request $request): array
    {
        return $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'contact_number' => ['nullable', 'string', 'max:50'],
            'date_of_birth' => ['nullable', 'date'],
            'address' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ]);
    }
}
