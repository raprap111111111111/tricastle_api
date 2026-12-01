<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('applicant_educations', 'remarks')) {
            Schema::table('applicant_educations', function (Blueprint $table) {
                $table->string('remarks')->nullable()->after('honors');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('applicant_educations', 'remarks')) {
            Schema::table('applicant_educations', function (Blueprint $table) {
                $table->dropColumn('remarks');
            });
        }
    }
};