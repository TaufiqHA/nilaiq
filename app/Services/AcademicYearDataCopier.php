<?php

namespace App\Services;

use App\Models\AcademicYear;
use App\Models\Classes;
use App\Models\ClassWaliKelas;
use App\Models\MapelSettings;
use App\Models\SettingsWaliKelas;
use App\Models\Students;
use App\Models\StudentWaliKelas;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AcademicYearDataCopier
{
    /**
     * Find the odd semester that belongs to the same academic year.
     */
    public function findOddSemesterSource(AcademicYear $target): ?AcademicYear
    {
        if ($target->semester !== 'GENAP') {
            return null;
        }

        return AcademicYear::query()
            ->where('user_id', $target->user_id)
            ->where('year', $target->year)
            ->where('semester', 'GANJIL')
            ->latest('id')
            ->first();
    }

    /**
     * Copy master data from the odd semester to the even semester.
     *
     * Attendance, scores, and other learning records are intentionally excluded.
     *
     * @return array{classes: int, students: int, wali_classes: int, wali_students: int, subjects: int}
     */
    public function copyMasterData(AcademicYear $source, AcademicYear $target): array
    {
        $this->ensureCopyIsAllowed($source, $target);

        return DB::transaction(function () use ($source, $target): array {
            $summary = [
                'classes' => 0,
                'students' => 0,
                'wali_classes' => 0,
                'wali_students' => 0,
                'subjects' => 0,
            ];

            $this->copyClassesAndStudents($source, $target, $summary);
            $this->copyWaliKelasClassAndStudents($source, $target, $summary);
            $this->copyWaliKelasSettings($source, $target, $summary);

            return $summary;
        });
    }

    /**
     * Copy classes and their students.
     *
     * @param  array{classes: int, students: int, wali_classes: int, wali_students: int, subjects: int}  $summary
     */
    private function copyClassesAndStudents(AcademicYear $source, AcademicYear $target, array &$summary): void
    {
        $existingNis = Students::query()
            ->where('academic_year_id', $target->id)
            ->pluck('nis')
            ->flip();

        $sourceClasses = Classes::query()
            ->where('academic_year_id', $source->id)
            ->orderBy('id')
            ->get();

        foreach ($sourceClasses as $sourceClass) {
            $targetClass = Classes::query()->firstOrCreate([
                'academic_year_id' => $target->id,
                'name' => $sourceClass->name,
            ]);

            if ($targetClass->wasRecentlyCreated) {
                $summary['classes']++;
            }

            $sourceStudents = Students::query()
                ->where('academic_year_id', $source->id)
                ->where('class_id', $sourceClass->id)
                ->orderBy('id')
                ->get();

            foreach ($sourceStudents as $sourceStudent) {
                if ($existingNis->has($sourceStudent->nis)) {
                    continue;
                }

                $copy = $sourceStudent->replicate(['id', 'created_at', 'updated_at']);
                $copy->class_id = $targetClass->id;
                $copy->academic_year_id = $target->id;
                $copy->save();

                $existingNis->put($sourceStudent->nis, true);
                $summary['students']++;
            }
        }
    }

    /**
     * Copy the wali kelas class and its students.
     *
     * @param  array{classes: int, students: int, wali_classes: int, wali_students: int, subjects: int}  $summary
     */
    private function copyWaliKelasClassAndStudents(AcademicYear $source, AcademicYear $target, array &$summary): void
    {
        $sourceClass = ClassWaliKelas::query()
            ->where('user_id', $source->user_id)
            ->where('academic_year_id', $source->id)
            ->orderBy('id')
            ->first();

        if ($sourceClass === null) {
            return;
        }

        $targetClass = ClassWaliKelas::query()->firstOrCreate(
            [
                'user_id' => $target->user_id,
                'academic_year_id' => $target->id,
            ],
            [
                'name' => $sourceClass->name,
            ],
        );

        if ($targetClass->wasRecentlyCreated) {
            $summary['wali_classes']++;
        }

        $existingNis = StudentWaliKelas::query()
            ->where('academic_year_id', $target->id)
            ->pluck('nis')
            ->flip();

        $sourceStudents = StudentWaliKelas::query()
            ->where('academic_year_id', $source->id)
            ->where('class_id', $sourceClass->id)
            ->orderBy('id')
            ->get();

        foreach ($sourceStudents as $sourceStudent) {
            if ($existingNis->has($sourceStudent->nis)) {
                continue;
            }

            $copy = $sourceStudent->replicate(['id', 'created_at', 'updated_at']);
            $copy->class_id = $targetClass->id;
            $copy->academic_year_id = $target->id;
            $copy->save();

            $existingNis->put($sourceStudent->nis, true);
            $summary['wali_students']++;
        }
    }

    /**
     * Copy wali kelas settings and the subject list.
     *
     * @param  array{classes: int, students: int, wali_classes: int, wali_students: int, subjects: int}  $summary
     */
    private function copyWaliKelasSettings(AcademicYear $source, AcademicYear $target, array &$summary): void
    {
        $sourceSettings = SettingsWaliKelas::query()
            ->where('academicYear_id', $source->id)
            ->first();

        if ($sourceSettings === null) {
            return;
        }

        $targetSettings = SettingsWaliKelas::query()
            ->where('academicYear_id', $target->id)
            ->first();

        if ($targetSettings === null) {
            $targetSettings = $sourceSettings->replicate(['id', 'created_at', 'updated_at']);
            $targetSettings->academicYear_id = $target->id;
            $targetSettings->save();
        }

        $existingSubjects = MapelSettings::query()
            ->where('settingsWaliKelas_id', $targetSettings->id)
            ->pluck('mapel')
            ->flip();

        $sourceSubjects = MapelSettings::query()
            ->where('settingsWaliKelas_id', $sourceSettings->id)
            ->orderBy('id')
            ->get();

        foreach ($sourceSubjects as $sourceSubject) {
            if ($existingSubjects->has($sourceSubject->mapel)) {
                continue;
            }

            $copy = $sourceSubject->replicate(['id', 'created_at', 'updated_at']);
            $copy->settingsWaliKelas_id = $targetSettings->id;
            $copy->save();

            $existingSubjects->put($sourceSubject->mapel, true);
            $summary['subjects']++;
        }
    }

    /**
     * Ensure only the odd semester can copy into the even semester of the same year.
     */
    private function ensureCopyIsAllowed(AcademicYear $source, AcademicYear $target): void
    {
        if (
            (int) $source->user_id !== (int) $target->user_id
            || $source->year !== $target->year
            || $source->semester !== 'GANJIL'
            || $target->semester !== 'GENAP'
        ) {
            throw new InvalidArgumentException('Sumber dan tujuan penyalinan data semester tidak valid.');
        }
    }
}
