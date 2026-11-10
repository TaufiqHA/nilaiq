<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->foreignId('academic_year_id')
                ->nullable()
                ->after('class_id')
                ->constrained('academic_years')
                ->cascadeOnDelete();
        });

        Schema::table('student_wali_kelas', function (Blueprint $table) {
            $table->foreignId('academic_year_id')
                ->nullable()
                ->after('class_id')
                ->constrained('academic_years')
                ->cascadeOnDelete();
        });

        DB::table('students')->update([
            'academic_year_id' => DB::raw(
                '(SELECT academic_year_id FROM classes WHERE classes.id = students.class_id)',
            ),
        ]);

        DB::table('student_wali_kelas')->update([
            'academic_year_id' => DB::raw(
                '(SELECT academic_year_id FROM class_wali_kelas WHERE class_wali_kelas.id = student_wali_kelas.class_id)',
            ),
        ]);

        Schema::table('students', function (Blueprint $table) {
            $table->dropUnique('students_nis_unique');
            $table->dropUnique('students_nisn_unique');
            $table->unique(['academic_year_id', 'nis']);
            $table->unique(['academic_year_id', 'nisn']);
        });

        Schema::table('student_wali_kelas', function (Blueprint $table) {
            $table->dropUnique('student_wali_kelas_nis_unique');
            $table->dropUnique('student_wali_kelas_nisn_unique');
            $table->unique(['academic_year_id', 'nis']);
            $table->unique(['academic_year_id', 'nisn']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('students', function (Blueprint $table) {
            $table->dropUnique(['academic_year_id', 'nis']);
            $table->dropUnique(['academic_year_id', 'nisn']);
            $table->unique('nis');
            $table->unique('nisn');
        });

        Schema::table('student_wali_kelas', function (Blueprint $table) {
            $table->dropUnique(['academic_year_id', 'nis']);
            $table->dropUnique(['academic_year_id', 'nisn']);
            $table->unique('nis');
            $table->unique('nisn');
        });

        Schema::table('students', function (Blueprint $table) {
            $table->dropConstrainedForeignId('academic_year_id');
        });

        Schema::table('student_wali_kelas', function (Blueprint $table) {
            $table->dropConstrainedForeignId('academic_year_id');
        });
    }
};
