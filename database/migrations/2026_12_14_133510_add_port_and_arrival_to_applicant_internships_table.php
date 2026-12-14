<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('applicant_internships', function (Blueprint $table) {
            $table->string('port_of_entry')->nullable()->default('Narita')->after('status');
            $table->date('arrival_date')->nullable()->after('port_of_entry');
        });
    }

    public function down(): void
    {
        Schema::table('applicant_internships', function (Blueprint $table) {
            $table->dropColumn(['port_of_entry', 'arrival_date']);
        });
    }
};
