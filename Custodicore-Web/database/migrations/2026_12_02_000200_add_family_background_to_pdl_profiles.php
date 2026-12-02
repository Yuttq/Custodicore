<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The PDL's family background, as printed on PSA documents, so visitors'
 * relationship documents can be checked against the PDL's own record
 * (App\Services\RelationshipCheck). All optional: older records don't have it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pdl_profiles', function (Blueprint $table) {
            $table->string('place_of_birth', 150)->nullable()->after('date_of_birth');
            $table->string('father_name', 150)->nullable()->after('place_of_birth');
            $table->string('mother_maiden_name', 150)->nullable()->after('father_name');
            $table->string('civil_status', 20)->nullable()->after('mother_maiden_name');
            $table->string('spouse_name', 150)->nullable()->after('civil_status');
        });
    }

    public function down(): void
    {
        Schema::table('pdl_profiles', function (Blueprint $table) {
            $table->dropColumn(['place_of_birth', 'father_name', 'mother_maiden_name', 'civil_status', 'spouse_name']);
        });
    }
};
