<?php

namespace App\Http\Controllers;

use App\Models\AcademicYear;
use App\Services\AcademicYearDataCopier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AcademicYearController extends Controller
{
    public function __construct(private readonly AcademicYearDataCopier $copier) {}

    /**
     * Display a listing of the academic years.
     */
    public function index(Request $request): JsonResponse|View
    {
        $academicYears = AcademicYear::where('user_id', auth()->id())
            ->orderBy('year', 'desc')
            ->orderBy('semester', 'asc')
            ->get();

        $ganjilYears = $academicYears
            ->where('semester', 'GANJIL')
            ->keyBy('year');

        if ($request->wantsJson()) {
            return response()->json($academicYears);
        }

        return view('auth.AcademicYear', compact('academicYears', 'ganjilYears'));
    }

    /**
     * Store a newly created academic year in storage.
     */
    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $validated = $request->validate($this->validationRules());

        $validated['is_active'] = $request->boolean('is_active');
        $validated['user_id'] = auth()->id();

        $academicYear = null;
        $copySummary = null;

        DB::transaction(function () use ($validated, &$academicYear, &$copySummary): void {
            if ($validated['is_active']) {
                AcademicYear::where('user_id', auth()->id())->update(['is_active' => false]);
            }

            $academicYear = AcademicYear::create($validated);

            if ($academicYear->semester === 'GENAP') {
                $source = $this->copier->findOddSemesterSource($academicYear);

                if ($source !== null) {
                    $copySummary = $this->copier->copyMasterData($source, $academicYear);
                }
            }
        });

        $message = 'Academic year created successfully.';
        if ($copySummary !== null && array_sum($copySummary) > 0) {
            $message = 'Tahun ajaran berhasil dibuat. '.$this->copySummaryMessage($copySummary).' disalin dari semester Ganjil.';
        }

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $message,
                'data' => $academicYear,
                'copy' => $copySummary,
            ], 201);
        }

        return redirect()->route('academic-years.index')->with('success', $message);
    }

    /**
     * Display the specified academic year.
     */
    public function show(Request $request, AcademicYear $academicYear): JsonResponse|View
    {
        if ($academicYear->user_id !== auth()->id()) {
            abort(403, 'Akses ditolak.');
        }

        if ($request->wantsJson()) {
            return response()->json($academicYear);
        }

        $academicYears = AcademicYear::where('user_id', auth()->id())
            ->orderBy('year', 'desc')
            ->orderBy('semester', 'asc')
            ->get();

        $ganjilYears = $academicYears
            ->where('semester', 'GANJIL')
            ->keyBy('year');

        return view('auth.AcademicYear', compact('academicYears', 'academicYear', 'ganjilYears'));
    }

    /**
     * Update the specified academic year in storage.
     */
    public function update(Request $request, AcademicYear $academicYear): JsonResponse|RedirectResponse
    {
        if ($academicYear->user_id !== auth()->id()) {
            abort(403, 'Akses ditolak.');
        }

        $validated = $request->validate($this->validationRules());

        if ($academicYear->semester !== $validated['semester'] && $academicYear->hasClassMasterData()) {
            throw ValidationException::withMessages([
                'semester' => 'Semester tidak dapat diubah karena tahun ajaran ini sudah memiliki data kelas. Tambahkan tahun ajaran baru untuk semester yang berbeda.',
            ]);
        }

        $validated['is_active'] = $request->boolean('is_active');

        if ($validated['is_active']) {
            AcademicYear::where('user_id', auth()->id())
                ->where('id', '!=', $academicYear->id)
                ->update(['is_active' => false]);
        }

        $academicYear->update($validated);

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Academic year updated successfully.',
                'data' => $academicYear,
            ]);
        }

        return redirect()->route('academic-years.index')->with('success', 'Academic year updated successfully.');
    }

    /**
     * Activate the specified academic year and deactivate the others.
     */
    public function activate(Request $request, AcademicYear $academicYear): JsonResponse|RedirectResponse
    {
        if ($academicYear->user_id !== auth()->id()) {
            abort(403, 'Akses ditolak.');
        }

        DB::transaction(function () use ($academicYear): void {
            AcademicYear::where('user_id', auth()->id())
                ->where('id', '!=', $academicYear->id)
                ->update(['is_active' => false]);

            $academicYear->update(['is_active' => true]);
        });

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Academic year activated successfully.',
                'data' => $academicYear->refresh(),
            ]);
        }

        return redirect()->route('academic-years.index')->with('success', 'Academic year activated successfully.');
    }

    /**
     * Copy class and student master data from the odd semester.
     */
    public function copyMasterData(Request $request, AcademicYear $academicYear): JsonResponse|RedirectResponse
    {
        if ($academicYear->user_id !== auth()->id()) {
            abort(403, 'Akses ditolak.');
        }

        if ($academicYear->semester !== 'GENAP') {
            $message = 'Penyalinan data hanya tersedia untuk semester Genap.';

            if ($request->wantsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return redirect()->route('academic-years.index')->withErrors(['copy' => $message]);
        }

        $source = $this->copier->findOddSemesterSource($academicYear);

        if ($source === null) {
            $message = 'Data semester Ganjil untuk tahun ajaran ini tidak ditemukan.';

            if ($request->wantsJson()) {
                return response()->json(['message' => $message], 422);
            }

            return redirect()->route('academic-years.index')->withErrors(['copy' => $message]);
        }

        $summary = $this->copier->copyMasterData($source, $academicYear);

        $message = array_sum($summary) > 0
            ? 'Berhasil menyalin '.$this->copySummaryMessage($summary).' dari semester Ganjil. Absensi dan nilai tidak disalin.'
            : 'Tidak ada data baru yang perlu disalin dari semester Ganjil.';

        if ($request->wantsJson()) {
            return response()->json([
                'message' => $message,
                'data' => $summary,
            ]);
        }

        return redirect()->route('academic-years.index')->with('success', $message);
    }

    /**
     * Remove the specified academic year from storage.
     */
    public function destroy(AcademicYear $academicYear): JsonResponse|RedirectResponse
    {
        if ($academicYear->user_id !== auth()->id()) {
            abort(403, 'Akses ditolak.');
        }

        $academicYear->delete();

        if (request()->wantsJson()) {
            return response()->json([
                'message' => 'Academic year deleted successfully.',
            ]);
        }

        return redirect()->route('academic-years.index')->with('success', 'Academic year deleted successfully.');
    }

    /**
     * Alias for destroy method to support explicit 'delete' request.
     */
    public function delete(AcademicYear $academicYear): JsonResponse|RedirectResponse
    {
        return $this->destroy($academicYear);
    }

    /**
     * Build a human readable copy summary.
     *
     * @param  array{classes: int, students: int, wali_classes: int, wali_students: int, subjects: int}  $summary
     */
    private function copySummaryMessage(array $summary): string
    {
        $parts = [];

        if ($summary['classes'] > 0) {
            $parts[] = $summary['classes'].' kelas';
        }

        if ($summary['students'] > 0) {
            $parts[] = $summary['students'].' siswa';
        }

        if ($summary['wali_classes'] > 0) {
            $parts[] = $summary['wali_classes'].' kelas wali';
        }

        if ($summary['wali_students'] > 0) {
            $parts[] = $summary['wali_students'].' siswa wali';
        }

        if ($summary['subjects'] > 0) {
            $parts[] = $summary['subjects'].' mata pelajaran';
        }

        return implode(', ', $parts);
    }

    /**
     * Get the validation rules for the academic year request.
     *
     * @return array<string, array<int, string>>
     */
    private function validationRules(): array
    {
        return [
            'year' => ['required', 'string', 'max:50'],
            'semester' => ['required', 'string', 'in:GANJIL,GENAP'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
