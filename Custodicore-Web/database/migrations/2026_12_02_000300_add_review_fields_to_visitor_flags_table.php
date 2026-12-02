<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Incident reports on the existing visitor flags (no separate module).
 *
 *  - status: `pending_review` (a Front Desk report waiting for the Records
 *    Officer or Warden) and `dismissed` (a report or flag set aside; never
 *    counts toward the permanent bar). `active` and `resolved` are the
 *    confirmed flags, as before.
 *  - flag_type: `disruptive_behavior`.
 *  - action_taken: what the gate did (internal).
 *  - visitor_summary: the only free text a visitor is ever shown.
 *  - review_note: the reviewer's internal note (the reason for a dismissal).
 *  - reviewed_by / reviewed_at: who confirmed or dismissed it, and when.
 *
 * Existing flags were added directly by a Records Officer, so they count as
 * reviewed by whoever added them: backfilled reviewed_by = flagged_by and
 * reviewed_at = created_at. Their status is unchanged.
 *
 * down() refuses while any row uses a value the old columns cannot hold
 * (pending_review, dismissed, disruptive_behavior), so a rollback never
 * deletes or silently changes a report.
 */
return new class extends Migration
{
    private const OLD_STATUSES = ['active', 'resolved'];

    private const NEW_STATUSES = ['pending_review', 'active', 'resolved', 'dismissed'];

    private const OLD_TYPES = [
        'denied_visit', 'disciplinary_issue', 'officer_conflict',
        'rule_violation', 'prohibited_item_attempt', 'other',
    ];

    public function up(): void
    {
        Schema::withoutForeignKeyConstraints(function () {
            Schema::table('visitor_flags', function (Blueprint $table) {
                $table->enum('status', self::NEW_STATUSES)->default('active')->change();
                $table->enum('flag_type', [...self::OLD_TYPES, 'disruptive_behavior'])->change();
            });
        });

        Schema::table('visitor_flags', function (Blueprint $table) {
            $table->string('action_taken', 255)->nullable()->after('description');
            $table->string('visitor_summary', 500)->nullable()->after('action_taken');
            $table->string('review_note', 500)->nullable()->after('visitor_summary');
            $table->foreignId('reviewed_by')->nullable()->after('flagged_by')
                ->constrained('staff_profiles', 'staff_id')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
        });

        DB::table('visitor_flags')->whereNull('reviewed_by')->update([
            'reviewed_by' => DB::raw('flagged_by'),
            'reviewed_at' => DB::raw('created_at'),
        ]);
    }

    public function down(): void
    {
        $blocking = DB::table('visitor_flags')
            ->where(fn ($q) => $q->whereNotIn('status', self::OLD_STATUSES)
                ->orWhereNotIn('flag_type', self::OLD_TYPES))
            ->count();

        if ($blocking > 0) {
            throw new RuntimeException(
                "Cannot roll back: {$blocking} visitor flag(s) are pending review, dismissed or of type disruptive_behavior. "
                .'Review or remove them first; nothing was changed.'
            );
        }

        Schema::table('visitor_flags', function (Blueprint $table) {
            $table->dropForeign(['reviewed_by']);
        });

        Schema::table('visitor_flags', function (Blueprint $table) {
            $table->dropColumn(['action_taken', 'visitor_summary', 'review_note', 'reviewed_by', 'reviewed_at']);
        });

        Schema::withoutForeignKeyConstraints(function () {
            Schema::table('visitor_flags', function (Blueprint $table) {
                $table->enum('status', self::OLD_STATUSES)->default('active')->change();
                $table->enum('flag_type', self::OLD_TYPES)->change();
            });
        });
    }
};
