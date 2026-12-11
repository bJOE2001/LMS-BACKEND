<?php

namespace App\Http\Controllers\Attendance;

use App\Http\Controllers\Controller;
use App\Models\Attendance\DtrTransmittal;
use App\Models\DepartmentAdmin;
use App\Models\EmployeeDepartmentAssignment;
use App\Models\HrisEmployee;
use App\Services\Attendance\DtrTransmittalService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Manages Department Admin DTR transmittal charge references (BIO_DB.tblDtrTransmittal)
 * and transmittal generation.
 */
class DtrTransmittalController extends Controller
{
    public function __construct(
        private readonly DtrTransmittalService $transmittalService
    ) {}

    /**
     * Generate DTR Transmittal preview/print groups for the Department Admin's office.
     */
    public function generate(Request $request): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof DepartmentAdmin || ! $admin->department_id) {
            return response()->json(['message' => 'Department admin access required.'], 403);
        }

        $validated = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d'],
            'employment_status' => ['nullable', 'string', 'max:50'],
            'charge_name' => ['nullable', 'string', 'max:255'],
            'search' => ['nullable', 'string', 'max:100'],
        ]);

        $payload = $this->transmittalService->generate(
            $admin,
            (string) $validated['start_date'],
            (string) $validated['end_date'],
            $validated['employment_status'] ?? null,
            $validated['charge_name'] ?? null,
            $validated['search'] ?? null
        );

        return response()->json($payload);
    }

    /**
     * List saved charge references for the authenticated Department Admin's office
     * alongside active CONTRACTUAL / HONORARIUM charges from pmis2027.
     */
    public function references(Request $request): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof DepartmentAdmin || ! $admin->department_id) {
            return response()->json(['message' => 'Department admin access required.'], 403);
        }

        $departmentId = (int) $admin->department_id;

        $references = DtrTransmittal::query()
            ->forDepartment($departmentId)
            ->orderBy('charge_name')
            ->get();

        $hrisCharges = $this->resolveDepartmentHrisCharges($departmentId);

        return response()->json([
            'department_id' => $departmentId,
            'references' => $references,
            'hris_charges' => $hrisCharges,
        ]);
    }

    /**
     * Create or update (upsert) a charge reference by (department_id, charge_name).
     */
    public function storeReference(Request $request): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof DepartmentAdmin || ! $admin->department_id) {
            return response()->json(['message' => 'Department admin access required.'], 403);
        }

        $validated = $request->validate([
            'charge_name' => ['required', 'string', 'max:255'],
            'program_label' => ['nullable', 'string', 'max:255'],
            'rc_code' => ['nullable', 'string', 'max:100'],
            'ac_code' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $departmentId = (int) $admin->department_id;
        $chargeName = trim((string) $validated['charge_name']);
        if ($chargeName === '') {
            return response()->json(['message' => 'Charge name is required.'], 422);
        }

        $existing = DtrTransmittal::query()
            ->forDepartment($departmentId)
            ->where('charge_name', $chargeName)
            ->first();

        $payload = [
            'program_label' => $this->nullableTrim($validated['program_label'] ?? null),
            'rc_code' => $this->nullableTrim($validated['rc_code'] ?? null),
            'ac_code' => $this->nullableTrim($validated['ac_code'] ?? null),
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : true,
            'updated_by_admin_id' => (int) $admin->id,
        ];

        if ($existing) {
            $existing->update($payload);
            $record = $existing->fresh();
            $status = 200;
        } else {
            $record = DtrTransmittal::query()->create(array_merge($payload, [
                'department_id' => $departmentId,
                'charge_name' => $chargeName,
                'created_by_admin_id' => (int) $admin->id,
            ]));
            $status = 201;
        }

        return response()->json([
            'message' => 'Transmittal charge reference saved.',
            'reference' => $record,
        ], $status);
    }

    /**
     * Update an existing charge reference belonging to the Department Admin's office.
     */
    public function updateReference(Request $request, int $id): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof DepartmentAdmin || ! $admin->department_id) {
            return response()->json(['message' => 'Department admin access required.'], 403);
        }

        $departmentId = (int) $admin->department_id;

        $record = DtrTransmittal::query()
            ->forDepartment($departmentId)
            ->where('id', $id)
            ->first();

        if (! $record) {
            return response()->json(['message' => 'Transmittal charge reference not found.'], 404);
        }

        $validated = $request->validate([
            'charge_name' => ['sometimes', 'required', 'string', 'max:255'],
            'program_label' => ['nullable', 'string', 'max:255'],
            'rc_code' => ['nullable', 'string', 'max:100'],
            'ac_code' => ['nullable', 'string', 'max:100'],
            'is_active' => ['nullable', 'boolean'],
        ]);

        $newChargeName = array_key_exists('charge_name', $validated)
            ? trim((string) $validated['charge_name'])
            : $record->charge_name;

        if ($newChargeName === '') {
            return response()->json(['message' => 'Charge name cannot be empty.'], 422);
        }

        if ($newChargeName !== $record->charge_name) {
            $duplicate = DtrTransmittal::query()
                ->forDepartment($departmentId)
                ->where('charge_name', $newChargeName)
                ->where('id', '!=', $record->id)
                ->exists();

            if ($duplicate) {
                return response()->json(['message' => 'A reference for this charge name already exists in your office.'], 422);
            }
        }

        $record->update([
            'charge_name' => $newChargeName,
            'program_label' => array_key_exists('program_label', $validated) ? $this->nullableTrim($validated['program_label']) : $record->program_label,
            'rc_code' => array_key_exists('rc_code', $validated) ? $this->nullableTrim($validated['rc_code']) : $record->rc_code,
            'ac_code' => array_key_exists('ac_code', $validated) ? $this->nullableTrim($validated['ac_code']) : $record->ac_code,
            'is_active' => array_key_exists('is_active', $validated) ? (bool) $validated['is_active'] : $record->is_active,
            'updated_by_admin_id' => (int) $admin->id,
        ]);

        return response()->json([
            'message' => 'Transmittal charge reference updated.',
            'reference' => $record->fresh(),
        ]);
    }

    /**
     * Delete a charge reference belonging to the Department Admin's office.
     */
    public function deleteReference(Request $request, int $id): JsonResponse
    {
        $admin = $request->user();
        if (! $admin instanceof DepartmentAdmin || ! $admin->department_id) {
            return response()->json(['message' => 'Department admin access required.'], 403);
        }

        $record = DtrTransmittal::query()
            ->forDepartment((int) $admin->department_id)
            ->where('id', $id)
            ->first();

        if (! $record) {
            return response()->json(['message' => 'Transmittal charge reference not found.'], 404);
        }

        $record->delete();

        return response()->json([
            'message' => 'Transmittal charge reference deleted.',
        ]);
    }

    /**
     * Collect distinct non-empty charges for active CONTRACTUAL and HONORARIUM employees in the office.
     *
     * @return array<int, string>
     */
    private function resolveDepartmentHrisCharges(int $departmentId): array
    {
        $assignedControlNos = EmployeeDepartmentAssignment::query()
            ->where('department_id', $departmentId)
            ->pluck('employee_control_no')
            ->filter(static fn ($val): bool => trim((string) $val) !== '')
            ->values()
            ->all();

        if ($assignedControlNos === []) {
            return [];
        }

        $directory = HrisEmployee::directoryByControlNos($assignedControlNos);
        $targetControlNos = [];
        foreach ($directory as $employee) {
            $status = strtoupper(trim((string) ($employee->status ?? '')));
            if (! in_array($status, ['CONTRACTUAL', 'HONORARIUM'], true)) {
                continue;
            }
            $controlNo = trim((string) ($employee->control_no ?? ''));
            if ($controlNo !== '') {
                $targetControlNos[] = $controlNo;
            }
        }

        if ($targetControlNos === []) {
            return [];
        }

        $chargesByControlNo = HrisEmployee::chargesByControlNos($targetControlNos);
        $distinct = array_values(array_unique(array_filter(array_map('trim', array_values($chargesByControlNo)))));
        sort($distinct, SORT_NATURAL | SORT_FLAG_CASE);

        return $distinct;
    }

    private function nullableTrim(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed !== '' ? $trimmed : null;
    }
}
