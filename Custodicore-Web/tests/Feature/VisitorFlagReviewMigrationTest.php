<?php

namespace Tests\Feature;

use App\Models\StaffProfile;
use App\Models\VisitorFlag;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * Migration 2026_12_02_000300 (review fields on visitor_flags): existing
 * flags keep their status and are backfilled as reviewed by whoever added
 * them; rollback works when only old values are used and is refused —
 * changing nothing — while a report is pending or dismissed.
 */
class VisitorFlagReviewMigrationTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;

    private const COLUMNS = ['action_taken', 'visitor_summary', 'review_note', 'reviewed_by', 'reviewed_at'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPhase1Fixtures();
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_12_02_000300_add_review_fields_to_visitor_flags_table.php');
    }

    private function staffId(): int
    {
        return StaffProfile::where('account_id', $this->recordOfficerAccount->account_id)->value('staff_id');
    }

    private function insertOldFlag(string $status, string $createdAt): int
    {
        return DB::table('visitor_flags')->insertGetId([
            'visitor_id' => $this->visitor->visitor_id,
            'flag_type' => 'rule_violation',
            'description' => 'Flag from before the migration.',
            'flagged_by' => $this->staffId(),
            'status' => $status,
            'created_at' => $createdAt,
        ], 'flag_id');
    }

    public function test_existing_flags_are_kept_and_backfilled_through_down_and_up(): void
    {
        $migration = $this->migration();
        $migration->down();
        foreach (self::COLUMNS as $column) {
            $this->assertFalse(Schema::hasColumn('visitor_flags', $column), "{$column} dropped by down()");
        }

        $active = $this->insertOldFlag('active', '2026-09-01 08:00:00');
        $resolved = $this->insertOldFlag('resolved', '2026-08-15 14:30:00');

        $migration->up();

        foreach ([[$active, 'active', '2026-09-01 08:00:00'], [$resolved, 'resolved', '2026-08-15 14:30:00']] as [$id, $status, $created]) {
            $flag = VisitorFlag::findOrFail($id);
            $this->assertSame($status, $flag->status, 'Status unchanged.');
            $this->assertSame($this->staffId(), (int) $flag->reviewed_by, 'Reviewed by whoever added it.');
            $this->assertSame($created, CarbonImmutable::parse($flag->getRawOriginal('reviewed_at'))->format('Y-m-d H:i:s'));
            $this->assertSame('Flag from before the migration.', $flag->description);
        }
        $this->assertSame(2, $this->visitor->fresh()->violationCount());

        // The new values are accepted after up().
        VisitorFlag::create([
            'visitor_id' => $this->visitor->visitor_id, 'flag_type' => 'disruptive_behavior',
            'description' => 'New type.', 'flagged_by' => $this->staffId(), 'status' => 'pending_review',
        ]);
        $this->assertSame(3, VisitorFlag::count());
    }

    public function test_rollback_is_refused_while_a_report_uses_a_new_value_and_nothing_changes(): void
    {
        foreach (['pending_review', 'dismissed'] as $status) {
            VisitorFlag::create([
                'visitor_id' => $this->visitor->visitor_id, 'flag_type' => 'rule_violation',
                'description' => "A {$status} report.", 'flagged_by' => $this->staffId(), 'status' => $status,
            ]);
        }

        try {
            $this->migration()->down();
            $this->fail('down() must refuse while pending or dismissed reports exist.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Cannot roll back: 2 visitor flag(s)', $e->getMessage());
        }

        foreach (self::COLUMNS as $column) {
            $this->assertTrue(Schema::hasColumn('visitor_flags', $column), "{$column} kept");
        }
        $this->assertSame(2, VisitorFlag::whereIn('status', ['pending_review', 'dismissed'])->count());
    }
}
