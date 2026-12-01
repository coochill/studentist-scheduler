<?php

namespace App\Http\Controllers;

use App\Models\CaseType;
use App\Models\PatientCase;
use App\Services\GoogleCalendarSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PatientCaseController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $patientCases = PatientCase::query()
            ->with('patient', 'caseType', 'images', 'tasks')   // ← add 'tasks'
            ->whereHas('patient', fn ($query) => $query->where('user_id', $request->user()->getKey()))
            ->when($request->filled('patient_id'), fn ($query) => $query->where('patient_id', $request->integer('patient_id')))
            ->when($request->filled('case_type_id'), fn ($query) => $query->where('case_type_id', $request->integer('case_type_id')))
            ->latest()
            ->get();

        return response()->json($patientCases);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $this->validatedData($request);
        $patient = $request->user()->patients()->findOrFail($validated['patient_id']);

        $patientCase = DB::transaction(function () use ($validated, $patient) {
            $imagePaths = $validated['image_paths'] ?? [];
            unset($validated['image_paths']);

            $patientCase = $patient->patientCases()->create($validated);
            $patientCase->images()->createMany(array_map(
                fn (string $imagePath): array => ['image_path' => $imagePath],
                $imagePaths,
            ));

            $patientCase->load('caseType.checklistItems');
            $patientCase->tasks()->createMany($patientCase->caseType->checklistItems->map(fn ($item) => [
                'case_type_checklist_item_id' => $item->id,
                'title' => $item->title,
                'status' => 'pending',
            ])->all());

            return $patientCase;
        });

        return response()->json($patientCase->load('patient', 'caseType', 'images', 'tasks'), 201);
    }

    public function show(Request $request, PatientCase $patientCase): JsonResponse
    {
        $this->authorizePatientCase($patientCase, $request->user()->getKey());

        return response()->json($patientCase->load('patient', 'caseType', 'images', 'tasks', 'appointments'));
    }

    public function update(Request $request, PatientCase $patientCase): JsonResponse
    {
        $this->authorizePatientCase($patientCase, $request->user()->getKey());
        $validated = $this->validatedData($request, $patientCase);
        $request->user()->patients()->findOrFail($validated['patient_id']);

        $patientCase = DB::transaction(function () use ($validated, $patientCase) {
            $imagePaths = $validated['image_paths'] ?? null;
            unset($validated['image_paths']);

            $patientCase->update($validated);

            if ($patientCase->wasChanged('case_type_id')) {
                $patientCase->tasks()->delete();
                $patientCase->load('caseType.checklistItems');
                $patientCase->tasks()->createMany($patientCase->caseType->checklistItems->map(fn ($item) => [
                    'case_type_checklist_item_id' => $item->id,
                    'title' => $item->title,
                    'status' => 'pending',
                ])->all());
            }

            if ($imagePaths !== null) {
                $patientCase->images()->delete();
                $patientCase->images()->createMany(array_map(
                    fn (string $imagePath): array => ['image_path' => $imagePath],
                    $imagePaths,
                ));
            }

            return $patientCase->fresh();
        });

        return response()->json($patientCase->load('patient', 'caseType', 'images', 'tasks'));
    }

    public function destroy(Request $request, PatientCase $patientCase, GoogleCalendarSyncService $syncService): JsonResponse
    {
        $this->authorizePatientCase($patientCase, $request->user()->getKey());
        $connection = $request->user()->googleCalendarConnection;

        foreach ($patientCase->appointments as $appointment) {
            $syncService->deleteAppointment($connection, $appointment);
        }

        $patientCase->delete();

        return response()->json(null, 204);
    }

    private function validatedData(Request $request, ?PatientCase $patientCase = null): array
    {
        $validated = $request->validate([
            'patient_id' => ['required', 'integer', 'exists:patients,id'],
            'case_type_id' => ['required', 'integer', 'exists:case_types,id'],
            'details' => ['nullable', 'string'],
            'image_paths' => ['sometimes', 'array'],
            'image_paths.*' => ['string', 'max:2048'],
        ]);

        if (
            ! CaseType::query()->whereKey($validated['case_type_id'])->where('active', true)->exists()
            && ($patientCase === null || $patientCase->case_type_id !== $validated['case_type_id'])
        ) {
            throw ValidationException::withMessages([
                'case_type_id' => 'Inactive case types cannot be assigned to new patient cases.',
            ]);
        }

        return $validated;
    }

    private function authorizePatientCase(PatientCase $patientCase, int $userId): void
    {
        abort_unless(
            $patientCase->patient()->where('user_id', $userId)->exists(),
            404,
        );
    }
}
