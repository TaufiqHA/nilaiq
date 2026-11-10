<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Models\ClassWaliKelas;
use App\Models\StudentWaliKelas;
use App\Rules\OwnedExists;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class StudentWaliKelasController extends Controller
{
    /**
     * Display a listing of student wali kelas or render blade view.
     */
    public function index(Request $request): View|JsonResponse
    {
        if ($request->wantsJson()) {
            $query = StudentWaliKelas::ownedBy(auth()->user())->with('classWaliKelas');

            if ($request->has('class_id')) {
                $query->where('class_id', $request->input('class_id'));
            }

            if ($request->has('status')) {
                $query->where('status', $request->input('status'));
            }

            return response()->json($query->get());
        }

        $userId = auth()->id();
        $activeAcademicYear = AcademicYear::getActive();
        $classWaliKelas = $activeAcademicYear
            ? ClassWaliKelas::where('user_id', $userId)->where('academic_year_id', $activeAcademicYear->id)->first()
            : ClassWaliKelas::where('user_id', $userId)->first();

        $students = collect();
        if ($classWaliKelas) {
            $students = StudentWaliKelas::where('class_id', $classWaliKelas->id)->get();
        }

        return view('auth.waliKelas.siswa', compact('students', 'classWaliKelas'));
    }

    /**
     * Store a newly created student wali kelas in storage.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $academicYearId = $this->targetAcademicYearId($request);
        $validated = $request->validate($this->validationRules(null, $academicYearId), $this->validationMessages());

        $studentWaliKelas = StudentWaliKelas::create($validated);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Student wali kelas created successfully.',
                'data' => $studentWaliKelas->load('classWaliKelas'),
            ], 201);
        }

        return redirect()->back()->with('success', 'Data siswa berhasil ditambahkan.');
    }

    /**
     * Display the specified student wali kelas.
     */
    public function show(StudentWaliKelas $studentWaliKelas): JsonResponse
    {
        return response()->json($studentWaliKelas->load('classWaliKelas'));
    }

    /**
     * Update the specified student wali kelas in storage.
     */
    public function update(Request $request, StudentWaliKelas $studentWaliKelas): RedirectResponse|JsonResponse
    {
        $academicYearId = $this->targetAcademicYearId($request);
        $validated = $request->validate($this->validationRules($studentWaliKelas->id, $academicYearId), $this->validationMessages());

        $studentWaliKelas->update($validated);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Student wali kelas updated successfully.',
                'data' => $studentWaliKelas->load('classWaliKelas'),
            ]);
        }

        return redirect()->back()->with('success', 'Data siswa berhasil diperbarui.');
    }

    /**
     * Remove the specified student wali kelas from storage.
     */
    public function destroy(Request $request, StudentWaliKelas $studentWaliKelas): RedirectResponse|JsonResponse
    {
        $studentWaliKelas->delete();

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Student wali kelas deleted successfully.',
            ]);
        }

        return redirect()->back()->with('success', 'Data siswa berhasil dihapus.');
    }

    /**
     * Import multiple student wali kelas records.
     */
    public function import(Request $request): JsonResponse|RedirectResponse
    {
        $academicYearId = $this->targetAcademicYearId($request);

        $validated = $request->validate([
            'class_id' => ['required', new OwnedExists(ClassWaliKelas::class)],
            'students' => ['required', 'array', 'min:1'],
            'students.*.nis' => ['required', 'string', 'max:255', 'distinct', Rule::unique('student_wali_kelas', 'nis')->where('academic_year_id', $academicYearId)],
            'students.*.nisn' => ['nullable', 'string', 'max:255', 'distinct', Rule::unique('student_wali_kelas', 'nisn')->where('academic_year_id', $academicYearId)],
            'students.*.name' => ['required', 'string', 'max:255'],
            'students.*.gender' => ['required', 'string', Rule::in(['L', 'P'])],
            'students.*.birth_place' => ['required', 'string', 'max:255'],
            'students.*.birth_date' => ['nullable', 'date'],
            'students.*.religion' => ['nullable', 'string', 'max:255'],
            'students.*.family_status' => ['nullable', 'string', 'max:255'],
            'students.*.child_order' => ['nullable', 'string', 'max:255'],
            'students.*.address' => ['required', 'string'],
            'students.*.previous_school' => ['nullable', 'string', 'max:255'],
            'students.*.registration_status' => ['nullable', 'string', 'max:255'],
            'students.*.accepted_class' => ['nullable', 'string', 'max:255'],
            'students.*.accepted_date' => ['nullable', 'date'],
            'students.*.father_name' => ['nullable', 'string', 'max:255'],
            'students.*.father_job' => ['nullable', 'string', 'max:255'],
            'students.*.mother_name' => ['nullable', 'string', 'max:255'],
            'students.*.mother_job' => ['nullable', 'string', 'max:255'],
            'students.*.parent_address' => ['nullable', 'string'],
            'students.*.parent_phone' => ['nullable', 'string', 'max:255'],
            'students.*.guardian_name' => ['nullable', 'string', 'max:255'],
            'students.*.guardian_job' => ['nullable', 'string', 'max:255'],
            'students.*.guardian_address' => ['nullable', 'string'],
            'students.*.guardian_phone' => ['nullable', 'string', 'max:255'],
            'students.*.status' => ['nullable', Rule::in(['ACTIVE', 'INACTIVE'])],
        ], [
            'students.*.nis.unique' => 'NIS :value sudah terdaftar di semester ini.',
            'students.*.nisn.unique' => 'NISN :value sudah terdaftar di semester ini.',
            'students.*.nis.distinct' => 'NIS :value duplikat di dalam file import.',
            'students.*.nisn.distinct' => 'NISN :value duplikat di dalam file import.',
        ]);

        DB::transaction(function () use ($validated) {
            foreach ($validated['students'] as $studentData) {
                $studentData['class_id'] = $validated['class_id'];
                $studentData['religion'] = $studentData['religion'] ?? 'Islam';
                $studentData['family_status'] = $studentData['family_status'] ?? 'Anak Kandung';
                $studentData['child_order'] = $studentData['child_order'] ?? '1';
                $studentData['status'] = $studentData['status'] ?? 'ACTIVE';

                StudentWaliKelas::create($studentData);
            }
        });

        $updatedStudents = StudentWaliKelas::ownedBy(auth()->user())
            ->where('class_id', $validated['class_id'])
            ->get();

        if ($request->wantsJson()) {
            return response()->json([
                'message' => count($validated['students']).' data siswa berhasil diimport.',
                'data' => $updatedStudents,
            ]);
        }

        return redirect()->back()->with('success', count($validated['students']).' data siswa berhasil diimport.');
    }

    /**
     * Alias for destroy method to support explicit 'delete' request.
     */
    public function delete(Request $request, StudentWaliKelas $studentWaliKelas): RedirectResponse|JsonResponse
    {
        return $this->destroy($request, $studentWaliKelas);
    }

    /**
     * Get the academic year of the class selected in the request.
     */
    private function targetAcademicYearId(Request $request): ?int
    {
        $classId = $request->input('class_id');

        if (! $classId || ! is_numeric($classId)) {
            return null;
        }

        $academicYearId = ClassWaliKelas::ownedBy(auth()->user())
            ->whereKey((int) $classId)
            ->value('academic_year_id');

        return $academicYearId !== null ? (int) $academicYearId : null;
    }

    /**
     * Get the custom validation messages for student wali kelas requests.
     *
     * @return array<string, string>
     */
    private function validationMessages(): array
    {
        return [
            'nis.unique' => 'NIS sudah terdaftar di semester ini.',
            'nisn.unique' => 'NISN sudah terdaftar di semester ini.',
        ];
    }

    /**
     * Get the validation rules for student wali kelas request.
     *
     * @return array<string, array<int, mixed>>
     */
    private function validationRules(?int $ignoreId = null, ?int $academicYearId = null): array
    {
        $uniqueNis = Rule::unique('student_wali_kelas', 'nis')->where('academic_year_id', $academicYearId);
        $uniqueNisn = Rule::unique('student_wali_kelas', 'nisn')->where('academic_year_id', $academicYearId);

        if ($ignoreId !== null) {
            $uniqueNis->ignore($ignoreId);
            $uniqueNisn->ignore($ignoreId);
        }

        return [
            'class_id' => ['required', new OwnedExists(ClassWaliKelas::class)],
            'nis' => ['required', 'string', 'max:255', $uniqueNis],
            'nisn' => ['nullable', 'string', 'max:255', $uniqueNisn],
            'name' => ['required', 'string', 'max:255'],
            'gender' => ['required', Rule::in(['L', 'P'])],
            'birth_place' => ['required', 'string', 'max:255'],
            'birth_date' => ['nullable', 'date'],
            'religion' => ['required', 'string', 'max:255'],
            'family_status' => ['required', 'string', 'max:255'],
            'child_order' => ['required', 'string', 'max:255'],
            'address' => ['required', 'string'],
            'previous_school' => ['nullable', 'string', 'max:255'],
            'registration_status' => ['nullable', 'string', 'max:255'],
            'accepted_class' => ['nullable', 'string', 'max:255'],
            'accepted_date' => ['nullable', 'date'],
            'father_name' => ['nullable', 'string', 'max:255'],
            'father_job' => ['nullable', 'string', 'max:255'],
            'mother_name' => ['nullable', 'string', 'max:255'],
            'mother_job' => ['nullable', 'string', 'max:255'],
            'parent_address' => ['nullable', 'string'],
            'parent_phone' => ['nullable', 'string', 'max:255'],
            'guardian_name' => ['nullable', 'string', 'max:255'],
            'guardian_job' => ['nullable', 'string', 'max:255'],
            'guardian_address' => ['nullable', 'string'],
            'guardian_phone' => ['nullable', 'string', 'max:255'],
            'status' => ['nullable', Rule::in(['ACTIVE', 'INACTIVE'])],
        ];
    }
}
