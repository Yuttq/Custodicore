<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\FacilityVisitationRule;
use App\Models\Notification;
use App\Models\QrCode;
use App\Models\Role;
use App\Models\StaffProfile;
use App\Models\VisitorFlag;
use App\Models\VisitorId;
use App\Models\VisitorRestrictionAction as Action;
use App\Models\VisitRequest;
use App\Models\VisitSchedule;
use App\Services\AdminNavBadges;
use App\Services\VisitAssignmentService;
use App\Services\VisitGateService;
use App\Services\VisitorFlagService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * Phase 3b: holds placed by an officer, permanent-bar lifts, the Warden's
 * resolve / revise / reinstate, the count since the latest lift (by
 * incident time), and the append-only restriction history.
 *
 * "Now" starts at Wednesday 2026-10-07 10:00 Asia/Manila; visits are on
 * Friday 2026-10-09 and the Fridays after.
 */
class VisitorRestrictionActionsTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;

    private const FRIDAY = '2026-10-09';

    private const NEXT_FRIDAY = '2026-10-16';

    private const FOLLOWING_FRIDAY = '2026-10-23';

    private const WARDEN_PASSWORD = 'warden-pass-123';

    private Account $wardenAccount;

    private VisitorFlagService $flags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-07 10:00:00', 'Asia/Manila'));
        $this->seedPhase1Fixtures();
        $this->withoutVite();

        FacilityVisitationRule::create([
            'pdl_classification' => 'non_drug_related', 'day_of_week' => 'fri',
            'time_slot_start' => '13:00:00', 'time_slot_end' => '16:30:00',
            'max_capacity' => 30, 'effective_from' => '2024-01-01',
        ]);
        VisitorId::create([
            'visitor_id' => $this->visitor->visitor_id, 'id_type' => 'national_id',
            'id_number' => 'ID-1', 'file_path' => 'x.png', 'verification_status' => 'verified',
        ]);
        $this->publishSessions('2026-10-01', '2026-11-30');

        $this->wardenAccount = Account::create([
            'role_id' => Role::where('role_name', 'System Administrator/Warden')->value('role_id'),
            'username' => 'warden', 'email' => 'warden@bjmp.gov.ph',
            'password_hash' => Hash::make(self::WARDEN_PASSWORD), 'status' => 'active',
        ]);
        StaffProfile::create([
            'account_id' => $this->wardenAccount->account_id, 'employee_number' => 'EMP-001',
            'full_name' => 'Ana R. Villareal', 'position' => 'Warden',
        ]);

        $this->flags = app(VisitorFlagService::class);
    }

    // ------------------------------------------------------------ Helpers

    private function staff(Account $account): int
    {
        return StaffProfile::where('account_id', $account->account_id)->value('staff_id');
    }

    private function ro(): int
    {
        return $this->staff($this->recordOfficerAccount);
    }

    private function warden(): int
    {
        return $this->staff($this->wardenAccount);
    }

    private function confirmedVisit(string $date = self::FRIDAY, array $startTimes = ['09:00']): VisitRequest
    {
        Sanctum::actingAs($this->visitorAccount);
        $id = $this->postJson('/api/visit-requests', [
            'relationshipId' => $this->relationship->relationship_id, 'date' => $date, 'startTimes' => $startTimes,
        ])->assertCreated()->json('id');
        $this->completeRequirements();

        return VisitRequest::findOrFail($id);
    }

    private function at(string $time, string $date = self::FRIDAY): void
    {
        $this->travelTo(CarbonImmutable::parse("{$date} {$time}:00", 'Asia/Manila'));
    }

    private function qrToken(VisitRequest $visit): string
    {
        Sanctum::actingAs($this->visitorAccount);

        return $this->getJson("/api/schedules/{$visit->visit_request_id}/qr")->assertOk()->json('qrToken');
    }

    /**
     * A flag saved with an explicit incident time. created_at is not mass
     * assignable, so it is set with forceFill (the model only fills it when
     * empty).
     */
    private function makeFlag(array $attributes, ?CarbonImmutable $at): VisitorFlag
    {
        $flag = (new VisitorFlag)->forceFill($attributes + [
            'visitor_id' => $this->visitor->visitor_id,
            'created_at' => $at ?? now(),
        ]);
        $flag->save();

        return $flag->fresh();
    }

    /** A pending report written directly (as the Front Desk would), reported at $at. */
    private function pending(string $type = 'prohibited_item_attempt', ?CarbonImmutable $at = null): VisitorFlag
    {
        return $this->makeFlag([
            'flag_type' => $type, 'description' => 'Reported at the gate for the test.',
            'flagged_by' => $this->staff($this->frontDeskAccount), 'status' => 'pending_review',
        ], $at);
    }

    /** A confirmed flag reported at $at (incident time). */
    private function confirmed(?CarbonImmutable $at = null, string $status = 'active', string $type = 'rule_violation'): VisitorFlag
    {
        return $this->makeFlag([
            'flag_type' => $type, 'description' => 'Confirmed for the test.',
            'flagged_by' => $this->ro(), 'reviewed_by' => $this->ro(), 'status' => $status,
            'resolved_at' => $status === 'resolved' ? now() : null,
        ], $at);
    }

    private function bar(): void
    {
        foreach (range(1, VisitorFlag::BAR_AFTER_VIOLATIONS) as $i) {
            $this->confirmed(CarbonImmutable::now()->subDays(10 + $i), 'resolved');
        }
        $this->assertTrue($this->visitor->fresh()->isBarredFromVisitation());
    }

    private function refused(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail("Expected refusal: {$message}");
        } catch (ValidationException $e) {
            $this->assertContains($message, collect($e->errors())->flatten()->all());
        }
    }

    private function notices(string $title): int
    {
        return Notification::where('account_id', $this->visitorAccount->account_id)
            ->where('notification_type', 'compliance_record')->where('title', $title)->count();
    }

    // ------------------------------------------------------------- Holds

    public function test_a_hold_needs_an_officer_and_a_reason_and_never_touches_bookings(): void
    {
        $visit = $this->confirmedVisit(self::NEXT_FRIDAY);
        $slot = fn () => (int) VisitSchedule::whereDate('schedule_date', self::NEXT_FRIDAY)->where('time_slot_start', '09:00:00')->value('slots_taken');
        $qr = QrCode::where('visit_request_id', $visit->visit_request_id)->value('status');
        $seats = $slot();
        $report = $this->pending();

        $this->assertFalse($this->visitor->fresh()->hasReviewHold(), 'No automatic hold.');
        $this->refused(fn () => $this->flags->placeHold($report, $this->staff($this->frontDeskAccount), 'Front desk trying to hold.'),
            'Only a Records Officer or the Warden can place a hold.');
        $this->refused(fn () => $this->flags->placeHold($report, $this->ro(), 'short'),
            'Give the reason for placing the hold in at least 10 characters.');

        $this->flags->placeHold($report, $this->ro(), 'Blade found; hold until reviewed.');
        $this->assertTrue($this->visitor->fresh()->hasReviewHold());
        $this->assertSame(1, $this->notices('Account On Hold'));
        $this->assertSame(VisitorFlagService::HOLD_PLACED_NOTICE, Notification::where('title', 'Account On Hold')->value('message'));

        // Bookings untouched.
        $this->assertSame('confirmed', $visit->fresh()->status);
        $this->assertSame($qr, QrCode::where('visit_request_id', $visit->visit_request_id)->value('status'));
        $this->assertSame($seats, $slot());

        // New booking refused; gate refused on the visit day.
        Sanctum::actingAs($this->visitorAccount);
        $this->postJson('/api/visit-requests', [
            'relationshipId' => $this->relationship->relationship_id, 'date' => self::FOLLOWING_FRIDAY, 'startTimes' => ['09:00'],
        ])->assertStatus(422)->assertJsonFragment([VisitAssignmentService::HOLD_VISITOR_MESSAGE]);
        $this->at('09:20', self::NEXT_FRIDAY);
        $token = $this->qrToken($visit);
        $this->actingAs($this->frontDeskAccount, 'web')->postJson('/front-desk/checkin-checkout/scan', ['qr_token' => $token])
            ->assertStatus(422)->assertJsonPath('message', VisitGateService::VISITOR_ON_HOLD_MESSAGE);

        // Released: the same visit and QR work.
        $this->flags->releaseHold($report, $this->ro(), 'Item verified as allowed by the duty officer.');
        $this->assertFalse($this->visitor->fresh()->hasReviewHold());
        $this->assertSame(1, $this->notices('Hold Released'));
        $this->assertSame('confirmed', $visit->fresh()->status);
        $this->assertSame($seats, $slot());
        $this->actingAs($this->frontDeskAccount, 'web')->postJson('/front-desk/checkin-checkout/scan', ['qr_token' => $token])
            ->assertOk()->assertJsonPath('success', true);
    }

    public function test_repeated_hold_cycles_are_all_kept_and_notices_follow_the_first_hold_and_last_release(): void
    {
        $first = $this->pending();
        $second = $this->pending('disruptive_behavior');

        foreach (range(1, 3) as $cycle) {
            $this->flags->placeHold($first, $this->ro(), "Cycle {$cycle}: hold pending review.");
            $this->flags->releaseHold($first, $this->warden(), "Cycle {$cycle}: released after checking.");
        }
        $this->assertSame(3, Action::where('flag_id', $first->flag_id)->where('action', 'hold_placed')->count());
        $this->assertSame(3, Action::where('flag_id', $first->flag_id)->where('action', 'hold_released')->count());
        $this->assertSame(3, $this->notices('Account On Hold'));
        $this->assertSame(3, $this->notices('Hold Released'));

        // Two holds at once: one notice on the first, one on the last release.
        $this->flags->placeHold($first, $this->ro(), 'Hold on the first report.');
        $this->flags->placeHold($second, $this->ro(), 'Hold on the second report.');
        $this->assertSame(4, $this->notices('Account On Hold'));
        $this->flags->releaseHold($first, $this->ro(), 'First report checked, still one hold.');
        $this->assertTrue($this->visitor->fresh()->hasReviewHold());
        $this->assertSame(3, $this->notices('Hold Released'));
        $this->flags->releaseHold($second, $this->ro(), 'Second report checked too.');
        $this->assertSame(4, $this->notices('Hold Released'));

        // Every action was audited too.
        $this->assertSame(10, AuditLog::where('record_type', 'visitor_flags')->where('description', 'like', '%hold%')->count());
    }

    public function test_a_second_request_on_a_changed_state_is_refused(): void
    {
        $report = $this->pending();
        $this->flags->placeHold($report, $this->ro(), 'Blade found; hold until reviewed.');
        $this->refused(fn () => $this->flags->placeHold($report, $this->warden(), 'Same hold again from the Warden.'),
            'This report is already holding the account.');

        $this->flags->confirm($report, $this->ro(), '30', null);
        $this->refused(fn () => $this->flags->releaseHold($report, $this->warden(), 'Release after it was confirmed.'),
            'This report is not holding the account.');
        $this->refused(fn () => $this->flags->placeHold($report, $this->ro(), 'Hold a confirmed flag again.'),
            'Only a report still waiting for review can be put on hold.');
    }

    public function test_confirming_ends_the_hold_quietly_and_dismissing_ends_it_with_a_notice(): void
    {
        $a = $this->pending();
        $this->flags->placeHold($a, $this->ro(), 'Blade found; hold until reviewed.');
        $this->flags->confirm($a, $this->warden(), '30', null);
        $this->assertFalse($this->visitor->fresh()->hasReviewHold());
        $this->assertSame('Report confirmed.', Action::where('flag_id', $a->flag_id)->where('action', 'hold_released')->value('reason'));
        $this->assertSame(0, $this->notices('Hold Released'), 'The suspension takes over: no release notice.');
        $this->assertSame(1, $this->notices('Violation Recorded'));

        $b = $this->pending('rule_violation');
        $this->flags->placeHold($b, $this->ro(), 'Hold while we check CCTV.');
        $this->flags->dismiss($b, $this->ro(), 'CCTV shows no violation happened.');
        $this->assertSame('Report dismissed.', Action::where('flag_id', $b->flag_id)->where('action', 'hold_released')->value('reason'));
        $this->assertSame(1, $this->notices('Hold Released'));
    }

    // ----------------------------------------------------- Bar and count

    public function test_lifting_the_bar_keeps_history_and_restarts_the_count_and_works_twice(): void
    {
        $this->refused(fn () => $this->flags->liftBar($this->visitor, $this->warden(), 'Nothing to lift here.'), 'This visitor is not barred.');
        $this->bar();

        $this->refused(fn () => $this->flags->liftBar($this->visitor->fresh(), $this->ro(), 'Records Officer lifting.'),
            'Only the Warden can lift a permanent bar.');
        $this->travel(1)->hours();
        $this->flags->liftBar($this->visitor->fresh(), $this->warden(), 'Reviewed with the visitor; privileges restored.');

        $visitor = $this->visitor->fresh();
        $this->assertFalse($visitor->isBarredFromVisitation());
        $this->assertSame(0, $visitor->violationCount());
        $this->assertSame(3, $visitor->totalViolationCount(), 'History kept.');
        $this->assertSame(1, $this->notices('Visitation Restored'));

        // Three new violations bar again; a second lift works the same way.
        $this->travel(1)->days();
        foreach (range(1, 3) as $i) {
            $this->confirmed(CarbonImmutable::now(), 'resolved');
            $this->travel(1)->minutes();
        }
        $this->assertTrue($this->visitor->fresh()->isBarredFromVisitation());
        $this->flags->liftBar($this->visitor->fresh(), $this->warden(), 'Second review; restored again.');
        $this->assertFalse($this->visitor->fresh()->isBarredFromVisitation());
        $this->assertSame(6, $this->visitor->fresh()->totalViolationCount());

        $lifts = Action::where('visitor_id', $this->visitor->visitor_id)->where('action', 'bar_lifted')->orderBy('action_id')->get();
        $this->assertCount(2, $lifts);
        $this->assertSame(3, $lifts[0]->details['violations_counted']);
        $this->assertSame(6, $lifts[1]->details['violations_total']);
        $this->assertSame(2, AuditLog::where('record_type', 'visitor_profiles')->where('description', 'like', 'Warden lifted the permanent bar%')->count());
    }

    public function test_a_report_from_before_a_lift_confirmed_after_it_does_not_count(): void
    {
        $this->bar();
        $old = $this->pending('rule_violation', CarbonImmutable::now()->subDay());
        $this->flags->liftBar($this->visitor->fresh(), $this->warden(), 'Privileges restored after review.');

        $this->flags->confirm($old, $this->ro(), '7', null);
        $this->assertSame('active', $old->fresh()->status);
        $this->assertSame(0, $this->visitor->fresh()->violationCount(), 'Old conduct is not a new violation.');
        $this->assertSame(4, $this->visitor->fresh()->totalViolationCount());
    }

    public function test_dismiss_then_reinstate_restores_the_same_record_with_its_original_date(): void
    {
        $incident = CarbonImmutable::now()->subDays(20);
        $flag = $this->confirmed($incident, 'resolved');

        $this->flags->dismiss($flag, $this->warden(), 'Entered on the wrong visitor by mistake.');
        $this->assertSame(0, $this->visitor->fresh()->violationCount());

        $this->refused(fn () => $this->flags->reinstate($flag, $this->ro(), 'Records Officer reinstating.'),
            'Only the Warden can reinstate a dismissed flag.');
        $this->flags->reinstate($flag, $this->warden(), 'The dismissal was the mistake; restoring.');

        $flag->refresh();
        $this->assertSame('resolved', $flag->status);
        $this->assertSame($incident->toDateTimeString(), $flag->created_at->toDateTimeString(), 'Incident date unchanged.');
        $this->assertSame(1, $this->visitor->fresh()->violationCount());
        $this->assertSame('resolved', Action::where('flag_id', $flag->flag_id)->where('action', 'reinstated')->value('details')['restored_status']);

        // Reinstating something that is not a dismissed confirmed flag is refused.
        $this->refused(fn () => $this->flags->reinstate($flag, $this->warden(), 'Reinstate twice by accident.'),
            'Only a confirmed flag that was dismissed can be reinstated.');
        $report = $this->pending('rule_violation');
        $this->flags->dismiss($report, $this->ro(), 'Not a violation after all.');
        $this->refused(fn () => $this->flags->reinstate($report, $this->warden(), 'Try to reinstate a dismissed report.'),
            'Only a confirmed flag that was dismissed can be reinstated.');
    }

    public function test_a_reinstated_pre_lift_flag_does_not_count_as_new(): void
    {
        $this->bar();
        $oldest = VisitorFlag::confirmed()->orderBy('created_at')->first();
        $this->flags->dismiss($oldest, $this->warden(), 'Thought it was a mistake at first.');
        $this->assertFalse($this->visitor->fresh()->isBarredFromVisitation());

        // A further violation bars again, then the bar is lifted.
        $this->confirmed(CarbonImmutable::now(), 'resolved');
        $this->travel(1)->hours();
        $this->flags->liftBar($this->visitor->fresh(), $this->warden(), 'Privileges restored after review.');

        $this->flags->reinstate($oldest, $this->warden(), 'It was a real violation after all.');
        $this->assertSame(0, $this->visitor->fresh()->violationCount());
        $this->assertSame(4, $this->visitor->fresh()->totalViolationCount());
    }

    // ------------------------------------------- Warden resolve / revise

    public function test_the_warden_revises_and_resolves_with_a_reason(): void
    {
        $near = $this->confirmedVisit(self::NEXT_FRIDAY);
        $flag = VisitorFlag::create([
            'visitor_id' => $this->visitor->visitor_id, 'flag_type' => 'rule_violation',
            'description' => 'Ends before the next Friday.', 'flagged_by' => $this->ro(), 'reviewed_by' => $this->ro(),
            'status' => 'active', 'expires_at' => CarbonImmutable::parse('2026-10-12 12:00:00', 'Asia/Manila'),
        ]);
        $this->assertSame('confirmed', $near->fresh()->status);

        $this->refused(fn () => $this->flags->revise($flag, $this->ro(), '2026-10-20', 'Records Officer revising.'),
            'Only the Warden can revise how long a flag applies.');
        $this->refused(fn () => $this->flags->revise($flag, $this->warden(), '2026-10-01', 'Ending it in the past.'),
            'The new end date must be today or later.');

        // Lengthened past next Friday: that visit is now covered and cancelled.
        $this->flags->revise($flag, $this->warden(), '2026-10-20', 'Repeat behaviour reported by the duty officer.');
        $this->assertSame('2026-10-20', $flag->fresh()->expires_at->toDateString());
        $this->assertSame('cancelled', $near->fresh()->status);
        $details = Action::where('flag_id', $flag->flag_id)->where('action', 'duration_revised')->value('details');
        $this->assertStringStartsWith('2026-10-12', $details['from']);
        $this->assertStringStartsWith('2026-10-20', $details['to']);
        $this->assertSame(1, $this->notices('Suspension Updated'));

        $this->refused(fn () => $this->flags->revise($flag, $this->warden(), '2026-10-20', 'Same date again.'),
            'Choose an end different from the current one.');

        $this->refused(fn () => $this->flags->resolve($flag, $this->warden(), ''), 'Give the reason for resolving in at least 10 characters.');
        $this->flags->resolve($flag, $this->warden(), 'Visitor completed the counselling session.');
        $this->assertSame('resolved', $flag->fresh()->status);
        $this->assertSame('Visitor completed the counselling session.', Action::where('flag_id', $flag->flag_id)->where('action', 'resolved')->value('reason'));
        $this->assertSame(1, $this->visitor->fresh()->violationCount(), 'Resolved still counts.');
    }

    // -------------------------------------------------- History integrity

    public function test_the_restriction_history_cannot_be_changed_through_the_app(): void
    {
        $report = $this->pending();
        $this->flags->placeHold($report, $this->ro(), 'Blade found; hold until reviewed.');
        $action = Action::sole();

        try {
            $action->update(['reason' => 'Edited']);
            $this->fail('An update must be refused.');
        } catch (\LogicException) {
        }
        try {
            $action->delete();
            $this->fail('A delete must be refused.');
        } catch (\LogicException) {
        }
        $this->assertSame('Blade found; hold until reviewed.', $action->fresh()->reason);
    }

    public function test_on_mysql_the_database_itself_rejects_changes_and_a_visitor_purge_still_cascades(): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('Database triggers exist on MySQL only (migration 2026_12_02_000500).');
        }

        $report = $this->pending();
        $this->flags->placeHold($report, $this->ro(), 'Blade found; hold until reviewed.');

        foreach ([
            fn () => DB::table('visitor_restriction_actions')->update(['reason' => 'tampered']),
            fn () => DB::table('visitor_restriction_actions')->delete(),
        ] as $tamper) {
            try {
                $tamper();
                $this->fail('The trigger must reject the statement.');
            } catch (\Illuminate\Database\QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
        $this->assertSame(1, DB::table('visitor_restriction_actions')->count());

        // Deleting the flag and the visitor (as cc:purge-visitors does) cascades.
        DB::table('visitor_flags')->where('visitor_id', $this->visitor->visitor_id)->delete();
        $this->assertSame(0, DB::table('visitor_restriction_actions')->count());
    }

    // ------------------------------------------------------- HTTP routes

    public function test_warden_routes_need_the_password_and_a_reason_and_pages_show_the_controls(): void
    {
        $this->bar();
        $report = $this->pending();
        $vid = $this->visitor->visitor_id;

        $this->actingAs($this->wardenAccount, 'web')->get(route('admin.visitors.show', $vid))->assertOk()
            ->assertSee('Lift Permanent Bar')->assertSee('Place Hold')
            ->assertSee('3 of ' . VisitorFlag::BAR_AFTER_VIOLATIONS . ' violations counted');

        $this->actingAs($this->wardenAccount, 'web')
            ->post(route('admin.visitors.lift-bar', $vid), ['reason' => 'Restored after review.'])
            ->assertSessionHasErrors('current_password');
        $this->actingAs($this->wardenAccount, 'web')
            ->post(route('admin.visitors.lift-bar', $vid), ['current_password' => self::WARDEN_PASSWORD])
            ->assertSessionHasErrors('reason');
        $this->assertTrue($this->visitor->fresh()->isBarredFromVisitation());

        $this->actingAs($this->wardenAccount, 'web')
            ->post(route('admin.visitors.lift-bar', $vid), ['reason' => 'Restored after review.', 'current_password' => self::WARDEN_PASSWORD])
            ->assertSessionHas('success');
        $this->assertFalse($this->visitor->fresh()->isBarredFromVisitation());

        $this->actingAs($this->wardenAccount, 'web')
            ->post(route('admin.visitors.flags.hold', [$vid, $report->flag_id]), ['reason' => 'Hold until reviewed.', 'current_password' => self::WARDEN_PASSWORD])
            ->assertSessionHas('success');
        $this->assertTrue($report->fresh()->isHold());

        // The Records Officer holds from their own page, without a password; the Front Desk cannot.
        $this->actingAs($this->recordOfficerAccount, 'web')
            ->post(route('visitor.flags.release-hold', [$vid, $report->flag_id]), ['reason' => 'Item allowed after checking.'])
            ->assertSessionHas('success');
        $this->assertFalse($report->fresh()->isHold());
        $this->actingAs($this->frontDeskAccount, 'web')
            ->post(route('visitor.flags.hold', [$vid, $report->flag_id]), ['reason' => 'Front Desk trying.'])
            ->assertForbidden();
        $this->actingAs($this->recordOfficerAccount, 'web')
            ->post(route('admin.visitors.lift-bar', $vid), ['reason' => 'Records Officer trying.', 'current_password' => 'password'])
            ->assertForbidden();

        $this->actingAs($this->recordOfficerAccount, 'web')->get(route('visitor.show', $vid))->assertOk()
            ->assertSee('Restriction history')->assertSee('Permanent bar lifted')->assertSee('Hold released')
            ->assertSee('The Warden lifted a permanent bar');
    }

    public function test_a_prohibited_item_report_reaches_the_warden_badge_at_once(): void
    {
        $this->pending('prohibited_item_attempt');
        $badge = app(AdminNavBadges::class)->all()['visitors'];
        $this->assertSame(1, $badge['value']);
        $this->assertSame(route('admin.visitors.index', ['filter' => 'reports']), $badge['url']);
    }

    // ---------------------------------------------------------- Migration

    public function test_the_migration_carries_over_automatic_holds_and_refuses_to_lose_history(): void
    {
        $path = database_path('migrations/2026_12_02_000400_create_visitor_restriction_actions_table.php');
        $migration = require $path;
        $migration->down();

        $held = DB::table('visitor_flags')->insertGetId([
            'visitor_id' => $this->visitor->visitor_id, 'flag_type' => 'prohibited_item_attempt',
            'description' => 'Pending before the change.', 'flagged_by' => $this->staff($this->frontDeskAccount),
            'status' => 'pending_review', 'created_at' => now(),
        ], 'flag_id');
        $notHeld = DB::table('visitor_flags')->insertGetId([
            'visitor_id' => $this->visitor->visitor_id, 'flag_type' => 'rule_violation',
            'description' => 'Pending, not a hold type.', 'flagged_by' => $this->staff($this->frontDeskAccount),
            'status' => 'pending_review', 'created_at' => now(),
        ], 'flag_id');

        $migration->up();

        $this->assertTrue(VisitorFlag::find($held)->isHold());
        $this->assertFalse(VisitorFlag::find($notHeld)->isHold());
        $carry = Action::sole();
        $this->assertSame('hold_placed', $carry->action);
        $this->assertNull($carry->staff_id);
        $this->assertSame($held, (int) $carry->flag_id);
        $this->assertSame(2, VisitorFlag::count(), 'Nothing deleted.');

        // Carry-over rows alone can be rolled back; an officer's action cannot.
        $this->flags->releaseHold(VisitorFlag::find($held), $this->ro(), 'Released after the deploy check.');
        try {
            $migration->down();
            $this->fail('down() must refuse once an officer action exists.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Cannot roll back', $e->getMessage());
        }
        $this->assertSame(2, Action::count());
    }
}
