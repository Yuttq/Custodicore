<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\FacilityVisitationRule;
use App\Models\Notification;
use App\Models\QrCode;
use App\Models\Role;
use App\Models\StaffProfile;
use App\Models\VisitCheckin;
use App\Models\VisitorFlag;
use App\Models\VisitorId;
use App\Models\VisitRequest;
use App\Models\VisitSchedule;
use App\Services\VisitAssignmentService;
use App\Services\VisitGateService;
use App\Services\VisitorFlagService;
use App\Services\WalkInService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * Incident reports on visitor flags (Phase 2): Front Desk reports start
 * `pending_review`; a hold an officer places on a pending report (no new
 * booking, no gate entry, no cancellation); any open report blocks further
 * entry that day; only confirmed flags count toward the bar; Records Officer
 * and Warden review; only the Warden dismisses a confirmed flag.
 *
 * "Now" starts at Wednesday 2026-10-07 10:00 Asia/Manila; visits are on
 * Friday 2026-10-09 and the Friday after, 2026-10-16.
 */
class VisitorFlagReviewTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;

    private const FRIDAY = '2026-10-09';

    private const NEXT_FRIDAY = '2026-10-16';

    private const FOLLOWING_FRIDAY = '2026-10-23';

    private const DESCRIPTION = 'Blade found taped inside a food container during inspection.';

    private Account $wardenAccount;

    private VisitorFlagService $flags;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-07 10:00:00', 'Asia/Manila'));
        $this->seedPhase1Fixtures();
        $this->withoutVite();

        FacilityVisitationRule::create([
            'pdl_classification' => 'non_drug_related',
            'day_of_week' => 'fri',
            'time_slot_start' => '13:00:00',
            'time_slot_end' => '16:30:00',
            'max_capacity' => 30,
            'effective_from' => '2024-01-01',
        ]);

        VisitorId::create([
            'visitor_id' => $this->visitor->visitor_id,
            'id_type' => 'national_id',
            'id_number' => 'ID-1',
            'file_path' => 'x.png',
            'verification_status' => 'verified',
        ]);

        $this->publishSessions('2026-10-01', '2026-11-30');

        $this->wardenAccount = Account::create([
            'role_id' => Role::where('role_name', 'System Administrator/Warden')->value('role_id'),
            'username' => 'warden',
            'email' => 'warden@bjmp.gov.ph',
            'password_hash' => Hash::make('password'),
            'status' => 'active',
        ]);
        StaffProfile::create([
            'account_id' => $this->wardenAccount->account_id,
            'employee_number' => 'EMP-001',
            'full_name' => 'Ana R. Villareal',
            'position' => 'Warden',
        ]);

        $this->flags = app(VisitorFlagService::class);
    }

    // ------------------------------------------------------------ Helpers

    private function staffId(Account $account): int
    {
        return StaffProfile::where('account_id', $account->account_id)->value('staff_id');
    }

    private function frontDesk(): int
    {
        return $this->staffId($this->frontDeskAccount);
    }

    private function recordsOfficer(): int
    {
        return $this->staffId($this->recordOfficerAccount);
    }

    private function warden(): int
    {
        return $this->staffId($this->wardenAccount);
    }

    /** A visitor-submitted, confirmed visit on $date. */
    private function confirmedVisit(string $date = self::FRIDAY, array $startTimes = ['09:00']): VisitRequest
    {
        Sanctum::actingAs($this->visitorAccount);
        $id = $this->bookResponse($date, $startTimes)->assertCreated()->json('id');
        $this->completeRequirements();

        return VisitRequest::findOrFail($id);
    }

    private function bookResponse(string $date, array $startTimes = ['09:00']): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->visitorAccount);

        return $this->postJson('/api/visit-requests', [
            'relationshipId' => $this->relationship->relationship_id,
            'date' => $date,
            'startTimes' => $startTimes,
        ]);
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

    private function scan(string $token): \Illuminate\Testing\TestResponse
    {
        $this->actingAs($this->frontDeskAccount, 'web');

        return $this->postJson('/front-desk/checkin-checkout/scan', ['qr_token' => $token]);
    }

    private function checkIn(string $token): \Illuminate\Testing\TestResponse
    {
        $this->actingAs($this->frontDeskAccount, 'web');

        return $this->postJson('/front-desk/checkin-checkout/confirm', [
            'qr_token' => $token,
            'id_surrendered_type' => 'national_id',
            'id_match_status' => 'matched',
        ]);
    }

    private function manualCheckIn(VisitRequest $visit): \Illuminate\Testing\TestResponse
    {
        $this->actingAs($this->frontDeskAccount, 'web');

        return $this->from('/front-desk/checkin-checkout')
            ->post("/front-desk/checkin-checkout/{$visit->visit_request_id}/check-in", [
                'verification_method' => 'manual_override',
                'id_surrendered_type' => 'national_id',
                'override_reason' => 'Visitor phone battery is dead',
            ]);
    }

    private function checkOut(VisitCheckin $checkin): \Illuminate\Testing\TestResponse
    {
        $this->actingAs($this->frontDeskAccount, 'web');

        return $this->post("/front-desk/checkin-checkout/{$checkin->checkin_id}/check-out");
    }

    private function activeCheckin(VisitRequest $visit): VisitCheckin
    {
        return VisitCheckin::where('visit_request_id', $visit->visit_request_id)->where('status', 'checked_in')->sole();
    }

    private function report(VisitRequest $visit, string $type = 'prohibited_item_attempt', bool $deny = true, ?int $staffId = null): VisitorFlag
    {
        return $this->flags->report($visit, $staffId ?? $this->frontDesk(), [
            'flag_type' => $type,
            'description' => self::DESCRIPTION,
            'action_taken' => 'Blade confiscated; turned over to the duty officer.',
        ], $deny)['flag'];
    }

    /** A flag written directly with $status (no service, no cancellation). */
    private function quietFlag(string $status, string $type = 'rule_violation'): VisitorFlag
    {
        return VisitorFlag::create([
            'visitor_id' => $this->visitor->visitor_id,
            'flag_type' => $type,
            'description' => 'Recorded for the test.',
            // Pending reports come from the Front Desk; flags from Records.
            'flagged_by' => $status === 'pending_review' ? $this->frontDesk() : $this->recordsOfficer(),
            'status' => $status,
            'resolved_at' => $status === 'resolved' ? now() : null,
        ]);
    }

    private function assertRefused(callable $action, string $message): void
    {
        try {
            $action();
            $this->fail("Expected refusal: {$message}");
        } catch (ValidationException $e) {
            $this->assertContains($message, collect($e->errors())->flatten()->all());
        }
    }

    private function assertGateRefuses(VisitRequest $visit, string $token, string $message): void
    {
        $before = VisitCheckin::count();
        $this->scan($token)->assertStatus(422)->assertJsonPath('message', $message);
        $this->checkIn($token)->assertStatus(422)->assertJsonPath('message', $message);
        $this->manualCheckIn($visit)->assertSessionHas('error', $message);
        $this->assertSame($before, VisitCheckin::count());
    }

    // ------------------------------------------------------------ Reports

    public function test_a_front_desk_report_is_pending_linked_to_the_visit_and_officer_and_audited(): void
    {
        $visit = $this->confirmedVisit();
        $this->at('09:20');

        $flag = $this->report($visit, 'rule_violation', deny: false);

        $this->assertSame(VisitorFlag::STATUS_PENDING_REVIEW, $flag->status);
        $this->assertSame($visit->visit_request_id, (int) $flag->related_visit_request_id);
        $this->assertSame($this->frontDesk(), (int) $flag->flagged_by);
        $this->assertSame('Blade confiscated; turned over to the duty officer.', $flag->action_taken);
        $this->assertNull($flag->reviewed_by);
        $this->assertNull($flag->expires_at);
        $this->assertFalse($flag->isActive(), 'A pending report is not a flag in force.');
        $this->assertSame(0, $this->visitor->fresh()->violationCount());
        $this->assertTrue(AuditLog::where('record_type', 'visitor_flags')->where('record_id', $flag->flag_id)
            ->where('description', 'like', '%Front Desk reported%pending review%')->exists());
    }

    public function test_deny_entry_before_check_in_cancels_the_visit_voids_the_qr_and_frees_the_seat(): void
    {
        $visit = $this->confirmedVisit();
        $this->at('09:20');
        $token = $this->qrToken($visit);
        $morning = VisitSchedule::whereDate('schedule_date', self::FRIDAY)->where('time_slot_start', '09:00:00')->sole();
        $this->assertSame(1, (int) $morning->slots_taken);

        $result = $this->flags->report($visit, $this->frontDesk(), [
            'flag_type' => 'rule_violation', 'description' => 'Refused the body search at the gate.',
        ], true);

        $this->assertTrue($result['cancelled']);
        $visit->refresh();
        $this->assertSame('cancelled', $visit->status);
        $this->assertSame(VisitAssignmentService::DENIED_AT_GATE_REASON, $visit->cancellation_reason);
        $this->assertSame('void', QrCode::where('visit_request_id', $visit->visit_request_id)->value('status'));
        $this->assertSame(0, (int) $morning->fresh()->slots_taken);
        $this->assertTrue(Notification::where('account_id', $this->visitorAccount->account_id)
            ->where('title', 'Visit Cancelled')->where('message', 'like', '%entry was denied at the gate%')->exists());

        $this->scan($token)->assertStatus(422);
        $this->assertSame(0, VisitCheckin::count());
    }

    public function test_deny_entry_at_the_afternoon_re_entry_keeps_the_visit_and_blocks_the_rest_of_the_day(): void
    {
        $visit = $this->confirmedVisit(self::FRIDAY, ['09:00', '13:00']);
        $this->at('09:30');
        $token = $this->qrToken($visit);
        $this->checkIn($token)->assertOk();
        $this->at('11:30');
        $this->checkOut($this->activeCheckin($visit))->assertRedirect();

        $this->at('13:05');
        $result = $this->flags->report($visit, $this->frontDesk(), [
            'flag_type' => 'disruptive_behavior', 'description' => 'Shouted at officers during the re-entry search.',
        ], true);

        $this->assertFalse($result['cancelled'], 'A visit with gate history is not cancelled.');
        $this->assertSame('confirmed', $visit->fresh()->status);
        $this->assertSame('void', QrCode::where('visit_request_id', $visit->visit_request_id)->value('status'));
        $this->manualCheckIn($visit)->assertSessionHas('error', VisitGateService::VISITOR_REPORTED_TODAY_MESSAGE);
        $this->assertSame(1, VisitCheckin::count());
    }

    public function test_a_report_for_a_visitor_inside_cannot_deny_entry_and_never_blocks_check_out(): void
    {
        $visit = $this->confirmedVisit(self::FRIDAY, ['09:00', '13:00']);
        $this->at('09:30');
        $token = $this->qrToken($visit);
        $this->checkIn($token)->assertOk();

        $this->at('10:15');
        $this->assertRefused(fn () => $this->report($visit, 'disruptive_behavior', deny: true),
            'This visitor is inside. Report the incident without denying entry, then check them out.');

        $flag = $this->report($visit, 'disruptive_behavior', deny: false);
        $this->assertTrue($flag->isPendingReview());

        $checkin = $this->activeCheckin($visit);
        $this->checkOut($checkin)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotSame('checked_in', $checkin->fresh()->status);

        $this->at('13:10');
        $this->manualCheckIn($visit)->assertSessionHas('error', VisitGateService::VISITOR_REPORTED_TODAY_MESSAGE);
    }

    public function test_an_open_report_blocks_any_further_entry_that_day_but_not_the_next_visit_day(): void
    {
        $friday = $this->confirmedVisit();
        $nextFriday = $this->confirmedVisit(self::NEXT_FRIDAY);
        $this->at('09:20');
        $this->report($friday, 'rule_violation', deny: true);

        // An ordinary report: no hold, other bookings untouched.
        $this->assertSame('confirmed', $nextFriday->fresh()->status);
        $this->bookResponse(self::FRIDAY)->assertUnprocessable()
            ->assertJsonFragment([VisitAssignmentService::REPORTED_TODAY_MESSAGE]);
        $this->getJson("/api/schedules/{$friday->visit_request_id}/qr")
            ->assertStatus(409)
            ->assertJsonPath('status', 'cancelled');
        $this->bookResponse(self::FOLLOWING_FRIDAY)->assertCreated();

        $this->at('09:20', self::NEXT_FRIDAY);
        $token = $this->qrToken($nextFriday);
        $this->scan($token)->assertOk()->assertJsonPath('success', true);
    }

    public function test_dismissing_an_open_report_restores_same_day_booking_eligibility(): void
    {
        $visit = $this->confirmedVisit();
        $this->at('09:20');
        $report = $this->report($visit, 'rule_violation', deny: true);

        $this->bookResponse(self::FRIDAY)->assertUnprocessable()
            ->assertJsonFragment([VisitAssignmentService::REPORTED_TODAY_MESSAGE]);

        $this->flags->dismiss($report, $this->recordsOfficer(), 'The report was made in error.');

        $this->assertFalse($this->visitor->fresh()->hasOpenReportOn(self::FRIDAY));
        $this->bookResponse(self::FRIDAY)->assertCreated();
    }

    public function test_resolving_a_confirmed_gate_report_restores_booking_when_no_other_rule_blocks_it(): void
    {
        $visit = $this->confirmedVisit();
        $this->at('09:20');
        $report = $this->report($visit, 'rule_violation', deny: true);
        $this->flags->confirm($report, $this->recordsOfficer(), '7', null);

        $this->bookResponse(self::FRIDAY)->assertUnprocessable()
            ->assertJsonFragment([VisitAssignmentService::REPORTED_TODAY_MESSAGE]);

        $this->flags->resolve($report, $this->recordsOfficer(), 'Review completed.');

        $this->assertFalse($this->visitor->fresh()->hasOpenReportOn(self::FRIDAY));
        $this->bookResponse(self::FRIDAY)->assertCreated();
    }

    public function test_one_open_report_per_visit_and_only_for_a_visit_scheduled_today(): void
    {
        $visit = $this->confirmedVisit();
        $later = $this->confirmedVisit(self::NEXT_FRIDAY);

        $this->at('09:20');
        $this->assertRefused(fn () => $this->report($later, deny: false),
            'Incidents can only be reported for a visit scheduled today.');

        $first = $this->report($visit, 'rule_violation', deny: false);
        $this->assertRefused(fn () => $this->report($visit, 'other', deny: false), 'An open report already exists for this visit.');

        // Once dismissed it is no longer open: a new report is accepted.
        $this->flags->dismiss($first, $this->recordsOfficer(), 'Checked the CCTV: no violation happened.');
        $this->assertTrue($this->report($visit, 'other', deny: false)->isPendingReview());
    }

    public function test_only_listed_categories_can_be_reported(): void
    {
        $visit = $this->confirmedVisit();
        $this->at('09:20');

        $this->assertRefused(fn () => $this->report($visit, 'officer_conflict', deny: false), 'Choose a violation category from the list.');
        $this->assertSame(0, VisitorFlag::count());
    }

    // ------------------------------------------------------------- Holds

    public function test_a_hold_placed_by_an_officer_blocks_booking_and_the_gate_without_cancelling_visits(): void
    {
        $friday = $this->confirmedVisit();
        $nextFriday = $this->confirmedVisit(self::NEXT_FRIDAY);
        $this->at('09:20');
        $report = $this->report($friday, 'prohibited_item_attempt', deny: true);

        // Phase 3b: no automatic hold — an officer places it, with a reason.
        $this->assertFalse($this->visitor->fresh()->hasReviewHold(), 'A report alone never holds the account.');
        $this->flags->placeHold($report, $this->recordsOfficer(), 'Blade found; hold until the report is reviewed.');

        $this->assertTrue($this->visitor->fresh()->hasReviewHold());
        $this->assertSame('confirmed', $nextFriday->fresh()->status, 'A hold never cancels a booked visit.');

        // App booking.
        $this->bookResponse(self::FOLLOWING_FRIDAY)->assertStatus(422)
            ->assertJsonFragment([VisitAssignmentService::HOLD_VISITOR_MESSAGE]);
        // Staff assignment.
        $this->assertRefused(fn () => app(VisitAssignmentService::class)->assignSessions(
            $this->visitor->fresh(), $this->relationship->fresh(), CarbonImmutable::parse(self::FOLLOWING_FRIDAY), ['09:00']
        ), VisitAssignmentService::HOLD_VISITOR_MESSAGE);
        // Walk-in desk approval.
        $this->assertContains('The visitor is on hold: an incident report is waiting for review.',
            app(WalkInService::class)->checks($this->visitor->fresh())['blockers']);
        // Gate, on the next visit day.
        $this->at('09:20', self::NEXT_FRIDAY);
        $token = $this->qrToken($nextFriday);
        $this->assertGateRefuses($nextFriday, $token, VisitGateService::VISITOR_ON_HOLD_MESSAGE);
        $this->assertSame(0, $this->visitor->fresh()->violationCount(), 'A hold is not a violation on record.');

        // Dismissed: the hold is gone at once, the visit goes ahead.
        $this->flags->dismiss($report, $this->recordsOfficer(), 'The item was a plastic butter knife, allowed.');
        $this->assertFalse($this->visitor->fresh()->hasReviewHold());
        $this->scan($token)->assertOk()->assertJsonPath('success', true);
        $this->checkIn($token)->assertOk();
    }

    public function test_other_pending_categories_are_not_a_hold(): void
    {
        $visit = $this->confirmedVisit();
        $this->at('09:20');
        $this->report($visit, 'disruptive_behavior', deny: false);

        $this->assertFalse($this->visitor->fresh()->hasReviewHold());
        $this->bookResponse(self::NEXT_FRIDAY)->assertCreated();
    }

    // --------------------------------------------------------- Bar count

    public function test_only_confirmed_flags_count_toward_the_permanent_bar(): void
    {
        $this->quietFlag('active');
        $this->quietFlag('resolved', 'other');
        $pending = $this->quietFlag('pending_review', 'disruptive_behavior');
        $this->quietFlag('dismissed', 'denied_visit');

        $visitor = $this->visitor->fresh();
        $this->assertSame(2, $visitor->violationCount());
        $this->assertFalse($visitor->isBarredFromVisitation());
        $this->assertSame(2, $visitor->load('flags')->violationCount(), 'Same count from loaded flags.');

        $this->flags->confirm($pending, $this->recordsOfficer(), '7', null);
        $this->assertSame(3, $this->visitor->fresh()->violationCount());
        $this->assertTrue($this->visitor->fresh()->isBarredFromVisitation());
    }

    // ------------------------------------------------------------- Review

    public function test_confirming_a_report_puts_the_flag_in_force_cancels_covered_visits_and_notifies_safely(): void
    {
        $friday = $this->confirmedVisit();
        $nextFriday = $this->confirmedVisit(self::NEXT_FRIDAY);
        $this->at('09:20');
        $report = $this->report($friday, 'prohibited_item_attempt', deny: true);

        $result = $this->flags->confirm($report, $this->recordsOfficer(), '30',
            'You tried to bring a sharp object into the facility.');

        $flag = $result['flag'];
        $this->assertSame(VisitorFlag::STATUS_ACTIVE, $flag->status);
        $this->assertSame($this->recordsOfficer(), (int) $flag->reviewed_by);
        $this->assertNotNull($flag->reviewed_at);
        $this->assertTrue($flag->expires_at->isSameDay(now()->addDays(30)));
        $this->assertSame('You tried to bring a sharp object into the facility.', $flag->visitor_summary);
        $this->assertFalse($this->visitor->fresh()->hasReviewHold(), 'The hold became the confirmed flag.');
        $this->assertSame(1, $result['cancelled']);
        $this->assertSame('cancelled', $nextFriday->fresh()->status);
        $this->assertSame(VisitAssignmentService::FLAGGED_VISITOR_MESSAGE, $nextFriday->fresh()->cancellation_reason);

        $notice = Notification::where('account_id', $this->visitorAccount->account_id)
            ->where('notification_type', 'compliance_record')->sole();
        $this->assertSame('Violation Recorded', $notice->title);
        $this->assertStringContainsString('Prohibited Item Attempt', $notice->message);
        $this->assertStringContainsString('You tried to bring a sharp object into the facility.', $notice->message);
        $this->assertStringContainsString($flag->expires_at->format('M j, Y'), $notice->message);
        foreach ([self::DESCRIPTION, 'confiscated', 'Fernandez', 'Salcedo'] as $private) {
            $this->assertStringNotContainsString($private, $notice->message);
        }
        $this->assertTrue(AuditLog::where('record_id', $flag->flag_id)->where('record_type', 'visitor_flags')
            ->where('description', 'like', 'Records Officer confirmed report%(30 days)')->exists());
    }

    public function test_the_warden_can_confirm_and_dismiss_pending_reports(): void
    {
        $friday = $this->confirmedVisit();
        $nextFriday = $this->confirmedVisit(self::NEXT_FRIDAY);
        $this->at('09:20');
        $first = $this->report($friday, 'rule_violation', deny: false);
        $this->flags->dismiss($first, $this->warden(), 'Duplicate of a report already handled.');
        $this->assertTrue($first->fresh()->isDismissed());
        $this->assertSame($this->warden(), (int) $first->fresh()->reviewed_by);
        $this->assertSame('Duplicate of a report already handled.', $first->fresh()->review_note);

        $this->at('09:20', self::NEXT_FRIDAY);
        $second = $this->report($nextFriday, 'rule_violation', deny: false);
        $this->flags->confirm($second, $this->warden(), 'until_resolved', null);
        $this->assertSame(VisitorFlag::STATUS_ACTIVE, $second->fresh()->status);
        $this->assertNull($second->fresh()->expires_at);
        $this->assertTrue(AuditLog::where('record_id', $second->flag_id)
            ->where('description', 'like', 'Warden confirmed report%')->exists());
    }

    public function test_only_the_warden_can_dismiss_a_confirmed_flag_and_it_stops_counting(): void
    {
        $this->quietFlag('active');
        $this->quietFlag('resolved', 'other');
        $mistake = $this->quietFlag('active', 'prohibited_item_attempt');
        $this->assertTrue($this->visitor->fresh()->isBarredFromVisitation());

        $this->assertRefused(fn () => $this->flags->dismiss($mistake, $this->recordsOfficer(), 'Entered on the wrong visitor.'),
            'Only the Warden can dismiss a confirmed flag.');
        $this->assertSame('active', $mistake->fresh()->status);

        $this->flags->dismiss($mistake, $this->warden(), 'Entered on the wrong visitor.');
        $this->assertTrue($mistake->fresh()->isDismissed());
        $this->assertSame(2, $this->visitor->fresh()->violationCount());
        $this->assertFalse($this->visitor->fresh()->isBarredFromVisitation());
        $this->assertTrue(AuditLog::where('record_id', $mistake->flag_id)
            ->where('description', 'like', 'Warden dismissed confirmed (active) flag%Reason: Entered on the wrong visitor.')->exists());
    }

    public function test_review_permissions_by_role(): void
    {
        $visit = $this->confirmedVisit();
        $this->at('09:20');
        $report = $this->report($visit, 'rule_violation', deny: false);
        $active = $this->quietFlag('active', 'other');

        // Front Desk reports only.
        $this->assertRefused(fn () => $this->flags->confirm($report, $this->frontDesk(), '7', null),
            'Only a Records Officer or the Warden can review a report.');
        $this->assertRefused(fn () => $this->flags->dismiss($report, $this->frontDesk(), 'Not a real violation.'),
            'Only a Records Officer or the Warden can review a report.');
        $this->assertRefused(fn () => $this->flags->resolve($active, $this->frontDesk()), 'Only a Records Officer or the Warden can resolve a flag.');
        $this->assertRefused(fn () => $this->flags->flag($this->visitor, $this->frontDesk(), [
            'flag_type' => 'rule_violation', 'description' => 'Trying to suspend directly.', 'duration' => '7',
        ]), 'Only a Records Officer can flag a visitor directly.');

        // Records Officer and Warden do not report at the gate.
        $this->assertRefused(fn () => $this->report($visit, 'other', deny: false, staffId: $this->recordsOfficer()),
            'Only a Front Desk officer can report an incident at the gate.');
        $this->assertRefused(fn () => $this->report($visit, 'other', deny: false, staffId: $this->warden()),
            'Only a Front Desk officer can report an incident at the gate.');

        // Phase 3b: the Warden may resolve, but only with a reason.
        $this->assertRefused(fn () => $this->flags->resolve($active, $this->warden()), 'Give the reason for resolving in at least 10 characters.');

        // No staff profile.
        $this->assertRefused(fn () => $this->flags->confirm($report, null, '7', null), VisitorFlagService::NO_STAFF_PROFILE);

        $this->assertTrue($report->fresh()->isPendingReview());
        $this->assertSame('active', $active->fresh()->status);
    }

    public function test_an_officer_cannot_review_a_report_they_made(): void
    {
        $visit = $this->confirmedVisit();
        $this->at('09:20');
        $report = $this->report($visit, 'rule_violation', deny: false);

        // The reporting officer later moved to Records.
        $this->frontDeskAccount->update(['role_id' => $this->recordOfficerRole->role_id]);

        $this->assertRefused(fn () => $this->flags->confirm($report, $this->frontDesk(), '7', null),
            'You reported this yourself, so another officer must review it.');
        $this->assertRefused(fn () => $this->flags->dismiss($report, $this->frontDesk(), 'I made a mistake here.'),
            'You reported this yourself, so another officer must review it.');
        $this->assertTrue($report->fresh()->isPendingReview());
    }

    public function test_a_report_is_reviewed_once(): void
    {
        $visit = $this->confirmedVisit();
        $this->at('09:20');
        $report = $this->report($visit, 'rule_violation', deny: false);

        $this->flags->confirm($report, $this->recordsOfficer(), '7', null);
        $this->assertRefused(fn () => $this->flags->confirm($report, $this->warden(), '30', null),
            'This report was already confirmed by Rico P. Salcedo.');
        $this->assertTrue($report->fresh()->expires_at->isSameDay(now()->addDays(7)), 'The first decision stands.');
    }

    public function test_dismissing_needs_a_reason_and_resolving_needs_a_confirmed_flag(): void
    {
        $visit = $this->confirmedVisit();
        $this->at('09:20');
        $report = $this->report($visit, 'rule_violation', deny: false);

        $this->assertRefused(fn () => $this->flags->dismiss($report, $this->recordsOfficer(), 'no'),
            'Give the reason for dismissing in at least 10 characters.');
        $this->assertRefused(fn () => $this->flags->resolve($report, $this->recordsOfficer()),
            'This report is still waiting for review. Confirm or dismiss it instead.');
        $this->assertTrue($report->fresh()->isPendingReview());
    }

    public function test_the_records_officer_page_still_flags_and_resolves_as_before(): void
    {
        $this->actingAs($this->recordOfficerAccount, 'web')
            ->post(route('visitor.flags.store', $this->visitor->visitor_id), [
                'flag_type' => 'rule_violation',
                'description' => 'Tried to pass a note to another PDL.',
                'duration' => '30',
            ])
            ->assertSessionHas('success');

        $flag = VisitorFlag::sole();
        $this->assertSame('active', $flag->status);
        $this->assertSame($this->recordsOfficer(), (int) $flag->reviewed_by, 'A direct flag is reviewed by whoever added it.');

        $this->actingAs($this->recordOfficerAccount, 'web')
            ->post(route('visitor.flags.resolve', [$this->visitor->visitor_id, $flag->flag_id]))
            ->assertSessionHas('success', 'Flag resolved.');
        $this->assertSame('resolved', $flag->fresh()->status);
        $this->assertSame($this->recordsOfficer(), (int) $flag->fresh()->resolved_by);
    }
}
