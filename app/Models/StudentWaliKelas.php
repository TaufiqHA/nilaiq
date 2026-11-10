<?php

namespace App\Models;

use Database\Factories\StudentWaliKelasFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable([
    'class_id',
    'academic_year_id',
    'nis',
    'nisn',
    'name',
    'gender',
    'birth_place',
    'birth_date',
    'religion',
    'family_status',
    'child_order',
    'address',
    'previous_school',
    'registration_status',
    'accepted_class',
    'accepted_date',
    'father_name',
    'father_job',
    'mother_name',
    'mother_job',
    'parent_address',
    'parent_phone',
    'guardian_name',
    'guardian_job',
    'guardian_address',
    'guardian_phone',
    'status',
])]
class StudentWaliKelas extends Model
{
    /** @use HasFactory<StudentWaliKelasFactory> */
    use HasFactory;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'student_wali_kelas';

    /**
     * Keep the denormalized academic year in sync with the student's class.
     */
    protected static function booted(): void
    {
        static::saving(function (StudentWaliKelas $student): void {
            if ($student->class_id === null) {
                return;
            }

            if ($student->academic_year_id === null || $student->isDirty('class_id')) {
                $student->academic_year_id = ClassWaliKelas::query()
                    ->whereKey($student->class_id)
                    ->value('academic_year_id');
            }
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'accepted_date' => 'date',
        ];
    }

    /**
     * Get the class (wali kelas) that owns the student.
     */
    public function classWaliKelas(): BelongsTo
    {
        return $this->belongsTo(ClassWaliKelas::class, 'class_id');
    }

    /**
     * Get the academic year that owns the student.
     */
    public function academicYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class);
    }

    /**
     * Get the ekskul record associated with the student.
     */
    public function ekskul(): HasOne
    {
        return $this->hasOne(Ekskul::class, 'student_id');
    }

    /**
     * Get the prestasi record associated with the student.
     */
    public function prestasi(): HasOne
    {
        return $this->hasOne(Prestasi::class, 'student_id');
    }

    /**
     * Get the sikap record associated with the student.
     */
    public function sikap(): HasOne
    {
        return $this->hasOne(Sikap::class, 'student_id');
    }

    /**
     * Get the absensi record associated with the student.
     */
    public function absensi(): HasOne
    {
        return $this->hasOne(Absensi::class, 'student_id');
    }

    /**
     * Get the catatan wali kelas record associated with the student.
     */
    public function catatanWaliKelas(): HasOne
    {
        return $this->hasOne(CatatanWaliKelas::class, 'student_id');
    }

    /**
     * Get the nilai mapel records for the student.
     */
    public function nilaiMapels(): HasMany
    {
        return $this->hasMany(NilaiMapel::class, 'student_id');
    }

    /**
     * Limit the query to students owned by the given user.
     */
    public function scopeOwnedBy(Builder $query, User|int $user): Builder
    {
        return $query->whereHas(
            'classWaliKelas',
            fn (Builder $relation): Builder => $relation->where('user_id', $user instanceof User ? $user->id : $user),
        );
    }
}
