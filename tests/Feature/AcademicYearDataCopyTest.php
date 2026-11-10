<?php

namespace Tests\Feature;

use App\Models\Absensi;
use App\Models\AcademicYear;
use App\Models\AttendanceMeetings;
use App\Models\Attendances;
use App\Models\Classes;
use App\Models\ClassWaliKelas;
use App\Models\DailyTestMeetings;
use App\Models\DailyTestScores;
use App\Models\MapelSettings;
use App\Models\NilaiMapel;
use App\Models\SettingsWaliKelas;
use App\Models\Students;
use App\Models\StudentWaliKelas;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AcademicYearDataCopyTest extends TestCase
{
    use RefreshDatabase;

    public function test_creating_even_semester_copies_class_and_student_master_data(): void
    {
        $user = User::factory()->create(['role' => 'mapel']);
        $ganjil = $this->academicYear($user, '2026/2027', 'GANJIL', true);
        $sourceClass = $this->mapelClass($ganjil);
        $this->mapelStudent($sourceClass, '1001');
        $this->mapelStudent($sourceClass, '1002');

        $response = $this->actingAs($user)->post(route('academic-years.store'), [
            'year' => '2026/2027',
            'semester' => 'GENAP',
            'is_active' => '1',
        ]);

        $response->assertRedirect(route('academic-years.index'));
        $response->assertSessionHas('success', fn (string $message): bool => str_contains($message, '2 siswa'));

        $genap = $this->findYear($user, '2026/2027', 'GENAP');
        $targetClass = Classes::query()
            ->where('academic_year_id', $genap->id)
            ->where('name', $sourceClass->name)
            ->firstOrFail();

        $this->assertSame(2, Students::query()->where('academic_year_id', $genap->id)->count());
        $this->assertDatabaseHas('students', [
            'academic_year_id' => $genap->id,
            'class_id' => $targetClass->id,
            'nis' => '1001',
        ]);
        $this->assertDatabaseHas('students', [
            'academic_year_id' => $ganjil->id,
            'class_id' => $sourceClass->id,
            'nis' => '1001',
        ]);
    }

    public function test_creating_even_semester_does_not_copy_data_from_a_different_year(): void
    {
        $user = User::factory()->create(['role' => 'mapel']);
        $ganjil = $this->academicYear($user, '2025/2026', 'GANJIL', true);
        $sourceClass = $this->mapelClass($ganjil);
        $this->mapelStudent($sourceClass, '1101');

        $this->actingAs($user)->post(route('academic-years.store'), [
            'year' => '2026/2027',
            'semester' => 'GENAP',
            'is_active' => '1',
        ])->assertRedirect(route('academic-years.index'));

        $genap = $this->findYear($user, '2026/2027', 'GENAP');

        $this->assertSame(0, Classes::query()->where('academic_year_id', $genap->id)->count());
        $this->assertSame(0, Students::query()->where('academic_year_id', $genap->id)->count());
    }

    public function test_manual_copy_is_idempotent_and_adds_new_source_students(): void
    {
        $user = User::factory()->create(['role' => 'mapel']);
        $ganjil = $this->academicYear($user, '2026/2027', 'GANJIL', true);
        $genap = $this->academicYear($user, '2026/2027', 'GENAP');
        $sourceClass = $this->mapelClass($ganjil);
        $this->mapelStudent($sourceClass, '1201');

        $this->actingAs($user)
            ->post(route('academic-years.copy-master-data', $genap))
            ->assertRedirect(route('academic-years.index'))
            ->assertSessionHas('success');

        $this->assertSame(1, Classes::query()->where('academic_year_id', $genap->id)->count());
        $this->assertSame(1, Students::query()->where('academic_year_id', $genap->id)->count());

        $this->actingAs($user)
            ->post(route('academic-years.copy-master-data', $genap))
            ->assertRedirect(route('academic-years.index'))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, 'Tidak ada data baru'));

        $this->assertSame(1, Students::query()->where('academic_year_id', $genap->id)->count());

        $this->mapelStudent($sourceClass, '1202');

        $this->actingAs($user)
            ->post(route('academic-years.copy-master-data', $genap))
            ->assertRedirect(route('academic-years.index'))
            ->assertSessionHas('success', fn (string $message): bool => str_contains($message, '1 siswa'));

        $this->assertSame(2, Students::query()->where('academic_year_id', $genap->id)->count());
        $this->assertSame(2, Students::query()->where('academic_year_id', $ganjil->id)->count());
    }

    public function test_copy_does_not_bring_attendance_or_scores(): void
    {
        $user = User::factory()->create(['role' => 'mapel']);
        $ganjil = $this->academicYear($user, '2026/2027', 'GANJIL', true);
        $genap = $this->academicYear($user, '2026/2027', 'GENAP');
        $sourceClass = $this->mapelClass($ganjil);
        $sourceStudent = $this->mapelStudent($sourceClass, '1301');

        $attendanceMeeting = AttendanceMeetings::factory()->create(['class_id' => $sourceClass->id]);
        $attendance = Attendances::factory()->create([
            'attendance_meeting_id' => $attendanceMeeting->id,
            'student_id' => $sourceStudent->id,
        ]);

        $dailyTestMeeting = DailyTestMeetings::factory()->create(['class_id' => $sourceClass->id]);
        $dailyTestScore = DailyTestScores::factory()->create([
            'daily_test_meeting_id' => $dailyTestMeeting->id,
            'student_id' => $sourceStudent->id,
        ]);

        $this->actingAs($user)->post(route('academic-years.copy-master-data', $genap));

        $targetClass = Classes::query()->where('academic_year_id', $genap->id)->firstOrFail();

        $this->assertSame(0, AttendanceMeetings::query()->where('class_id', $targetClass->id)->count());
        $this->assertSame(0, DailyTestMeetings::query()->where('class_id', $targetClass->id)->count());
        $this->assertDatabaseHas('attendances', ['id' => $attendance->id, 'student_id' => $sourceStudent->id]);
        $this->assertDatabaseHas('daily_test_scores', ['id' => $dailyTestScore->id, 'student_id' => $sourceStudent->id]);
    }

    public function test_wali_kelas_master_data_is_copied_without_learning_records(): void
    {
        $user = User::factory()->create(['role' => 'wali_kelas']);
        $ganjil = $this->academicYear($user, '2026/2027', 'GANJIL', true);
        $genap = $this->academicYear($user, '2026/2027', 'GENAP');

        $sourceClass = ClassWaliKelas::factory()->create([
            'user_id' => $user->id,
            'academic_year_id' => $ganjil->id,
            'name' => 'Kelas XI IPA 1',
        ]);
        $sourceStudent = $this->waliStudent($sourceClass, '2001');
        $this->waliStudent($sourceClass, '2002');

        $settings = SettingsWaliKelas::factory()->create(['academicYear_id' => $ganjil->id]);
        $matematika = MapelSettings::factory()->create([
            'settingsWaliKelas_id' => $settings->id,
            'mapel' => 'Matematika',
        ]);
        MapelSettings::factory()->create([
            'settingsWaliKelas_id' => $settings->id,
            'mapel' => 'Bahasa Indonesia',
        ]);

        $absensi = Absensi::factory()->create(['student_id' => $sourceStudent->id]);
        $nilai = NilaiMapel::factory()->create([
            'student_id' => $sourceStudent->id,
            'mapel_id' => $matematika->id,
        ]);

        $this->actingAs($user)
            ->post(route('academic-years.copy-master-data', $genap))
            ->assertRedirect(route('academic-years.index'));

        $targetClass = ClassWaliKelas::query()
            ->where('user_id', $user->id)
            ->where('academic_year_id', $genap->id)
            ->firstOrFail();
        $targetSettings = SettingsWaliKelas::query()->where('academicYear_id', $genap->id)->firstOrFail();
        $targetStudentIds = StudentWaliKelas::query()
            ->where('academic_year_id', $genap->id)
            ->pluck('id');

        $this->assertSame('Kelas XI IPA 1', $targetClass->name);
        $this->assertSame(2, $targetStudentIds->count());
        $this->assertSame($settings->school_name, $targetSettings->school_name);
        $this->assertSame(2, MapelSettings::query()->where('settingsWaliKelas_id', $targetSettings->id)->count());
        $this->assertSame(0, Absensi::query()->whereIn('student_id', $targetStudentIds)->count());
        $this->assertSame(0, NilaiMapel::query()->whereIn('student_id', $targetStudentIds)->count());
        $this->assertDatabaseHas('absensis', ['id' => $absensi->id]);
        $this->assertDatabaseHas('nilai_mapels', ['id' => $nilai->id]);
    }

    public function test_user_cannot_copy_another_users_academic_year(): void
    {
        $owner = User::factory()->create(['role' => 'mapel']);
        $otherUser = User::factory()->create(['role' => 'mapel']);

        $ganjil = $this->academicYear($owner, '2026/2027', 'GANJIL', true);
        $genap = $this->academicYear($owner, '2026/2027', 'GENAP');
        $this->mapelStudent($this->mapelClass($ganjil), '2101');

        $this->actingAs($otherUser)
            ->post(route('academic-years.copy-master-data', $genap))
            ->assertNotFound();

        $this->assertSame(0, Classes::query()->where('academic_year_id', $genap->id)->count());
    }

    public function test_student_nis_is_unique_per_semester_not_globally(): void
    {
        $user = User::factory()->create(['role' => 'mapel']);
        $ganjil = $this->academicYear($user, '2026/2027', 'GANJIL', true);
        $genap = $this->academicYear($user, '2026/2027', 'GENAP');
        $sourceClass = $this->mapelClass($ganjil);
        $this->mapelStudent($sourceClass, '2201');

        $this->actingAs($user)->post(route('academic-years.copy-master-data', $genap));

        $targetClass = Classes::query()->where('academic_year_id', $genap->id)->firstOrFail();
        $anotherTargetClass = $this->mapelClass($genap, 'Kelas X MIPA 2');

        $payload = $this->mapelStudentPayload($anotherTargetClass->id, '2201', 'N2201');

        $this->actingAs($user)
            ->postJson(route('students.store'), $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['nis', 'nisn']);

        $otherYear = $this->academicYear($user, '2027/2028', 'GANJIL');
        $otherClass = $this->mapelClass($otherYear, 'Kelas XI MIPA 1');
        $payload['class_id'] = $otherClass->id;

        $this->actingAs($user)
            ->postJson(route('students.store'), $payload)
            ->assertStatus(201);

        $this->assertDatabaseHas('students', ['class_id' => $otherClass->id, 'nis' => '2201']);
        $this->assertSame(1, Students::query()->where('class_id', $targetClass->id)->count());
    }

    public function test_wali_kelas_student_nis_is_unique_per_semester_not_globally(): void
    {
        $user = User::factory()->create(['role' => 'wali_kelas']);
        $ganjil = $this->academicYear($user, '2026/2027', 'GANJIL', true);
        $genap = $this->academicYear($user, '2026/2027', 'GENAP');

        $sourceClass = ClassWaliKelas::factory()->create([
            'user_id' => $user->id,
            'academic_year_id' => $ganjil->id,
        ]);
        $this->waliStudent($sourceClass, '2301');

        $this->actingAs($user)->post(route('academic-years.copy-master-data', $genap));

        $targetClass = ClassWaliKelas::query()
            ->where('user_id', $user->id)
            ->where('academic_year_id', $genap->id)
            ->firstOrFail();

        $payload = $this->waliStudentPayload($targetClass->id, '2301', 'W2301');

        $this->actingAs($user)
            ->postJson(route('wali-kelas.student-wali-kelas.store'), $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['nis', 'nisn']);

        $otherYear = $this->academicYear($user, '2027/2028', 'GANJIL');
        $otherClass = ClassWaliKelas::factory()->create([
            'user_id' => $user->id,
            'academic_year_id' => $otherYear->id,
        ]);
        $payload['class_id'] = $otherClass->id;

        $this->actingAs($user)
            ->postJson(route('wali-kelas.student-wali-kelas.store'), $payload)
            ->assertStatus(201);
    }

    public function test_semester_cannot_be_changed_when_class_data_exists(): void
    {
        $user = User::factory()->create(['role' => 'mapel']);
        $ganjil = $this->academicYear($user, '2026/2027', 'GANJIL', true);
        $this->mapelClass($ganjil);

        $this->actingAs($user)->put(route('academic-years.update', $ganjil), [
            'year' => '2026/2027',
            'semester' => 'GENAP',
            'is_active' => '0',
        ])->assertSessionHasErrors('semester');

        $this->assertDatabaseHas('academic_years', [
            'id' => $ganjil->id,
            'semester' => 'GANJIL',
        ]);
    }

    private function academicYear(User $user, string $year, string $semester, bool $active = false): AcademicYear
    {
        return AcademicYear::factory()->create([
            'user_id' => $user->id,
            'year' => $year,
            'semester' => $semester,
            'is_active' => $active,
        ]);
    }

    private function findYear(User $user, string $year, string $semester): AcademicYear
    {
        return AcademicYear::query()
            ->where('user_id', $user->id)
            ->where('year', $year)
            ->where('semester', $semester)
            ->firstOrFail();
    }

    private function mapelClass(AcademicYear $academicYear, string $name = 'Kelas X MIPA 1'): Classes
    {
        return Classes::factory()->create([
            'academic_year_id' => $academicYear->id,
            'name' => $name,
        ]);
    }

    private function mapelStudent(Classes $class, string $nis): Students
    {
        return Students::factory()->create([
            'class_id' => $class->id,
            'nis' => $nis,
            'nisn' => 'N'.$nis,
            'name' => 'Siswa '.$nis,
        ]);
    }

    private function waliStudent(ClassWaliKelas $class, string $nis): StudentWaliKelas
    {
        return StudentWaliKelas::factory()->create([
            'class_id' => $class->id,
            'nis' => $nis,
            'nisn' => 'W'.$nis,
            'name' => 'Siswa Wali '.$nis,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function mapelStudentPayload(int $classId, string $nis, string $nisn): array
    {
        return [
            'class_id' => $classId,
            'nis' => $nis,
            'nisn' => $nisn,
            'name' => 'Siswa Baru '.$nis,
            'gender' => 'L',
            'birth_place' => 'Jakarta',
            'birth_date' => '2010-01-01',
            'address' => 'Jl. Merdeka No. 1',
            'parent_name' => 'Orang Tua',
            'parent_phone' => '08123456789',
            'status' => 'ACTIVE',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function waliStudentPayload(int $classId, string $nis, string $nisn): array
    {
        return [
            'class_id' => $classId,
            'nis' => $nis,
            'nisn' => $nisn,
            'name' => 'Siswa Wali Baru '.$nis,
            'gender' => 'P',
            'birth_place' => 'Bandung',
            'birth_date' => '2010-01-01',
            'religion' => 'Islam',
            'family_status' => 'Anak Kandung',
            'child_order' => '1',
            'address' => 'Jl. Asia Afrika No. 1',
            'status' => 'ACTIVE',
        ];
    }
}
