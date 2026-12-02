<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The PDL's father, mother (maiden name) and spouse in separate name parts,
 * like the PDL's own name. father_name / mother_maiden_name / spouse_name
 * stay as the composed full names (kept in sync by Pdl, read by the PDL page
 * and RelationshipCheck). Full names saved before this are split here: the
 * last word becomes the last name, the rest the first name.
 */
return new class extends Migration
{
    private const PEOPLE = [
        // prefix => [composed column, has a suffix]
        'father' => ['father_name', true],
        'mother' => ['mother_maiden_name', false],
        'spouse' => ['spouse_name', true],
    ];

    public function up(): void
    {
        Schema::table('pdl_profiles', function (Blueprint $table) {
            foreach (self::PEOPLE as $prefix => [$composed, $hasSuffix]) {
                $table->string("{$prefix}_first_name", 100)->nullable()->after($composed);
                $table->string("{$prefix}_middle_name", 100)->nullable()->after("{$prefix}_first_name");
                $table->string("{$prefix}_last_name", 100)->nullable()->after("{$prefix}_middle_name");
                if ($hasSuffix) {
                    $table->string("{$prefix}_suffix", 10)->nullable()->after("{$prefix}_last_name");
                }
            }
        });

        foreach (self::PEOPLE as $prefix => [$composed]) {
            DB::table('pdl_profiles')->whereNotNull($composed)->where($composed, '!=', '')
                ->select(['pdl_id', $composed])->orderBy('pdl_id')
                ->chunkById(200, function ($rows) use ($prefix, $composed) {
                    foreach ($rows as $row) {
                        $words = preg_split('/\s+/', trim($row->{$composed})) ?: [];
                        $last = count($words) > 1 ? array_pop($words) : null;
                        DB::table('pdl_profiles')->where('pdl_id', $row->pdl_id)->update([
                            "{$prefix}_first_name" => implode(' ', $words) ?: null,
                            "{$prefix}_last_name" => $last,
                        ]);
                    }
                }, 'pdl_id');
        }
    }

    public function down(): void
    {
        Schema::table('pdl_profiles', function (Blueprint $table) {
            foreach (self::PEOPLE as $prefix => [, $hasSuffix]) {
                $table->dropColumn(array_filter([
                    "{$prefix}_first_name", "{$prefix}_middle_name", "{$prefix}_last_name",
                    $hasSuffix ? "{$prefix}_suffix" : null,
                ]));
            }
        });
    }
};
