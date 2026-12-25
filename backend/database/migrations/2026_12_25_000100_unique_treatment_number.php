<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** One admission per patient and treatment number, enforced by the database itself. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('admissions', fn (Blueprint $t) => $t->unique(['patient_id', 'treatment_number'], 'admissions_patient_treatment_unique'));
        Schema::table('admissions', fn (Blueprint $t) => $t->dropIndex('admissions_patient_id_treatment_number_index'));
    }

    public function down(): void
    {
        Schema::table('admissions', fn (Blueprint $t) => $t->index(['patient_id', 'treatment_number']));
        Schema::table('admissions', fn (Blueprint $t) => $t->dropUnique('admissions_patient_treatment_unique'));
    }
};
