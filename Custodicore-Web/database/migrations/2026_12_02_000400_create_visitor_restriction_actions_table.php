<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Restriction history (Phase 3b).
 *
 *  - visitor_restriction_actions: append-only, one row per action on a
 *    visitor's restrictions (hold placed / released, report confirmed /
 *    dismissed / reinstated, flag resolved, duration revised, permanent bar
 *    lifted), with who, when and why. Never updated or deleted by the app
 *    (App\Models\VisitorRestrictionAction); the next migration adds database
 *    triggers. Rows go only when the visitor (or flag) is deleted, through
 *    the foreign-key cascade, as the purge command does.
 *  - visitor_flags.on_hold: whether this pending report currently holds the
 *    account (a hold is now placed by an officer, not automatically).
 *  - visitor_profiles.bar_lifted_at: the latest permanent-bar lift. Only
 *    confirmed violations reported after it count toward a new bar; every
 *    lift is a row in the history.
 *
 * Carry-over: a pending prohibited-item report was an automatic hold before
 * this change. Each one stays on hold, with a system row explaining why, so
 * no hold silently disappears at deploy. Nothing is deleted or reset.
 *
 * down() refuses while any history other than those carry-over rows exists,
 * or any bar was lifted, so a rollback never loses an officer's action.
 */
return new class extends Migration
{
    public const CARRY_OVER_REASON = 'Carried over from the automatic prohibited-item hold when holds became an officer decision.';

    private const ACTIONS = [
        'hold_placed', 'hold_released', 'confirmed', 'dismissed', 'reinstated',
        'resolved', 'duration_revised', 'bar_lifted',
    ];

    public function up(): void
    {
        Schema::create('visitor_restriction_actions', function (Blueprint $table) {
            $table->id('action_id');
            $table->foreignId('visitor_id')->constrained('visitor_profiles', 'visitor_id')->cascadeOnDelete();
            $table->foreignId('flag_id')->nullable()->constrained('visitor_flags', 'flag_id')->cascadeOnDelete();
            $table->enum('action', self::ACTIONS);
            $table->string('reason', 500);
            $table->json('details')->nullable();
            // Null only for a system action (the carry-over below).
            $table->foreignId('staff_id')->nullable()->constrained('staff_profiles', 'staff_id');
            $table->timestamp('created_at')->useCurrent();
            $table->index(['visitor_id', 'created_at']);
        });

        Schema::table('visitor_flags', function (Blueprint $table) {
            $table->boolean('on_hold')->default(false)->after('status');
        });

        Schema::table('visitor_profiles', function (Blueprint $table) {
            $table->timestamp('bar_lifted_at')->nullable();
        });

        $now = now();
        $held = DB::table('visitor_flags')
            ->where('status', 'pending_review')
            ->where('flag_type', 'prohibited_item_attempt')
            ->get(['flag_id', 'visitor_id']);

        foreach ($held as $flag) {
            DB::table('visitor_flags')->where('flag_id', $flag->flag_id)->update(['on_hold' => true]);
            DB::table('visitor_restriction_actions')->insert([
                'visitor_id' => $flag->visitor_id,
                'flag_id' => $flag->flag_id,
                'action' => 'hold_placed',
                'reason' => self::CARRY_OVER_REASON,
                'details' => null,
                'staff_id' => null,
                'created_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        $history = DB::table('visitor_restriction_actions')
            ->where(fn ($q) => $q->where('action', '!=', 'hold_placed')
                ->orWhereNotNull('staff_id')
                ->orWhere('reason', '!=', self::CARRY_OVER_REASON))
            ->count();
        $lifts = DB::table('visitor_profiles')->whereNotNull('bar_lifted_at')->count();

        if ($history > 0 || $lifts > 0) {
            throw new RuntimeException(
                "Cannot roll back: {$history} restriction action(s) and {$lifts} permanent-bar lift(s) are on record. "
                .'Rolling back would lose that history; nothing was changed.'
            );
        }

        Schema::table('visitor_profiles', function (Blueprint $table) {
            $table->dropColumn('bar_lifted_at');
        });
        Schema::table('visitor_flags', function (Blueprint $table) {
            $table->dropColumn('on_hold');
        });
        Schema::dropIfExists('visitor_restriction_actions');
    }
};
