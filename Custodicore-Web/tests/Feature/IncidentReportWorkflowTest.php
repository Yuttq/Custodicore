<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\FacilityVisitationRule;
use App\Models\QrCode;
use App\Models\Role;
use App\Models\StaffProfile;
use App\Models\VisitCheckin;
use App\Models\VisitorFlag;
use App\Models\VisitorId;
use App\Models\VisitRequest;
use App\Services\AdminNavBadges;
use App\Services\NavBadges;
use App\Services\VisitGateService;
use App\Services\VisitorFlagService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * Phase 3 staff workflow over HTTP: Front Desk Deny Entry / Report Incident,
 * Records Officer and Warden review pages and routes (Warden behind password
 * re-entry), the five flag statuses on every staff page, badges and filters.
 *
 * "Now" starts at Wednesday 2026-10-07 10:00 Asia/Manila; visits are on
 * Friday 2026-10-09 (morning 09:00–11:30, afternoon 13:00–16:30).
 */
class IncidentReportWorkflowTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;

    private const FRIDAY = '2026-10-09';

    private const WARDEN_PASSWORD = 'warden-pass-123';

    private Account $wardenAccount;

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

        $this->wardenAccount = $this->makeWarden('warden', withProfile: true);
    }

    // ------------------------------------------------------------ Helpers

    private function makeWarden(string $username, bool $withProfile): Account
    {
        $account = Account::create([
            'role_id' => Role::where('role_name', 'System Administrator/Warden')->value('role_id'),
            'username' => $username,
            'email' => "{$username}@bjmp.gov.ph",
            'password_hash' => Hash::make(self::WARDEN_PASSWORD),
            'status' => 'active',
        ]);
        if ($withProfile) {
            StaffProfile::create([
                'account_id' => $account->account_id,
                'employee_number' => 'EMP-' . $account->account_id,
                'full_name' => 'Ana R. Villareal',
                'position' => 'Warden',
            ]);
        }

        return $account;
    }

    private function confirmedVisit(array $startTimes = ['09:00'], string $date = self::FRIDAY): VisitRequest
    {
        Sanctum::actingAs($this->visitorAccount);
        $id = $this->postJson('/api/visit-requests', [
            'relationshipId' => $this->relationship->relationship_id,
            'date' => $date,
            'startTimes' => $startTimes,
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

    private function postReport(VisitRequest $visit, array $data, ?Account $as = null): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as ?? $this->frontDeskAccount, 'web')
            ->postJson(route('frontdesk.incident-report.store', $visit->visit_request_id), $data + [
                'flag_type' => 'rule_violation',
                'description' => 'Refused the body search at the gate.',
            ]);
    }

    private function pendingReport(string $type = 'rule_violation'): VisitorFlag
    {
        $visit = $this->confirmedVisit();
        $this->at('09:20');
        $this->postReport($visit, ['flag_type' => $type, 'action_taken' => 'Knife confiscated.', 'deny_entry' => false])->assertOk();

        return VisitorFlag::pendingReview()->sole();
    }

    private function staffId(Account $account): int
    {
        return StaffProfile::where('account_id', $account->account_id)->value('staff_id');
    }

    private function confirmedFlag(): VisitorFlag
    {
        return VisitorFlag::create([
            'visitor_id' => $this->visitor->visitor_id,
            'flag_type' => 'rule_violation',
            'description' => 'Confirmed for the test.',
            'flagged_by' => $this->staffId($this->recordOfficerAccount),
            'reviewed_by' => $this->staffId($this->recordOfficerAccount),
            'status' => 'active',
        ]);
    }

    // ------------------------------------------------------ Front Desk

    public function test_deny_entry_creates_a_pending_report_cancels_the_visit_and_the_gate_refuses(): void
    {
        $visit = $this->confirmedVisit();
        $this->at('09:20');
        $token = $this->qrToken($visit);

        $this->postReport($visit, [
            'flag_type' => 'prohibited_item_attempt',
            'description' => 'Blade found taped inside a food container.',
            'action_taken' => 'Blade confiscated; turned over to the duty officer.',
            'deny_entry' => true,
        ])->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('denied', true)
            ->assertJsonPath('message', 'Entry denied and the report sent to the Records Officer for review. The visit was cancelled and its QR pass voided.');

        $flag = VisitorFlag::sole();
        $this->assertTrue($flag->isPendingReview());
        $this->assertSame($visit->visit_request_id, (int) $flag->related_visit_request_id);
        $this->assertSame($this->staffId($this->frontDeskAccount), (int) $flag->flagged_by);
        $this->assertSame('cancelled', $visit->fresh()->status);
        $this->assertSame('void', QrCode::where('visit_request_id', $visit->visit_request_id)->value('status'));
        $this->assertTrue(AuditLog::where('record_type', 'visitor_flags')->where('record_id', $flag->flag_id)
            ->where('description', 'like', '%entry denied (pending review)')->exists());

        $this->actingAs($this->frontDeskAccount, 'web')
            ->postJson('/front-desk/checkin-checkout/scan', ['qr_token' => $token])->assertStatus(422);
        $this->assertSame(0, VisitCheckin::count());
    }

    public function test_report_incident_for_a_visitor_inside_keeps_check_out_working(): void
    {
        $visit = $this->confirmedVisit(['09:00', '13:00']);
        $this->at('09:30');
        $token = $this->qrToken($visit);
        $this->actingAs($this->frontDeskAccount, 'web')->postJson('/front-desk/checkin-checkout/confirm', [
            'qr_token' => $token, 'id_surrendered_type' => 'national_id', 'id_match_status' => 'matched',
        ])->assertOk();

        $this->at('10:30');
        // Deny is refused for someone inside; a plain report is accepted.
        $this->postReport($visit, ['flag_type' => 'disruptive_behavior', 'deny_entry' => true])
            ->assertStatus(422)->assertJsonPath('success', false);
        $this->postReport($visit, ['flag_type' => 'disruptive_behavior', 'deny_entry' => false])
            ->assertOk()->assertJsonPath('message', 'Incident reported to the Records Officer for review.');

        $checkin = VisitCheckin::where('status', 'checked_in')->sole();
        $this->actingAs($this->frontDeskAccount, 'web')
            ->post("/front-desk/checkin-checkout/{$checkin->checkin_id}/check-out")
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotSame('checked_in', $checkin->fresh()->status);

        $this->at('13:10');
        $this->actingAs($this->frontDeskAccount, 'web')
            ->postJson('/front-desk/checkin-checkout/scan', ['qr_token' => $token])
            ->assertStatus(422)->assertJsonPath('message', VisitGateService::VISITOR_REPORTED_TODAY_MESSAGE);
    }

    public function test_the_report_form_is_validated(): void
    {
        $visit = $this->confirmedVisit();
        $this->at('09:20');

        $this->postReport($visit, ['flag_type' => 'prohibited_item_attempt'])
            ->assertStatus(422)->assertJsonValidationErrors(['action_taken']);
        $this->postReport($visit, ['flag_type' => 'officer_conflict'])
            ->assertStatus(422)->assertJsonValidationErrors(['flag_type']);
        $this->postReport($visit, ['description' => 'short'])
            ->assertStatus(422)->assertJsonValidationErrors(['description']);
        $this->assertSame(0, VisitorFlag::count());
    }

    public function test_the_gate_page_has_the_report_dialog_and_the_inside_list_carries_the_visit(): void
    {
        $visit = $this->confirmedVisit();
        $this->at('09:30');
        $token = $this->qrToken($visit);
        $this->actingAs($this->frontDeskAccount, 'web')->postJson('/front-desk/checkin-checkout/confirm', [
            'qr_token' => $token, 'id_surrendered_type' => 'national_id', 'id_match_status' => 'matched',
        ])->assertOk();

        $this->actingAs($this->frontDeskAccount, 'web')->get('/front-desk/checkin-checkout')
            ->assertOk()
            ->assertSee('id="incidentReportModal"', false)
            ->assertSee('id="incidentDenyBtn"', false)
            ->assertSee('Failed inspection?')
            ->assertSee('id="qrCheckoutReportBtn"', false)
            ->assertSee('id="manualCheckoutReportBtn"', false)
            ->assertSee('"visitRequestId":' . $visit->visit_request_id, false);
    }

    // ------------------------------------------------------- Permissions

    public function test_only_the_right_roles_reach_each_route(): void
    {
        $visit = $this->confirmedVisit();
        $this->at('09:20');
        $this->postReport($visit, ['deny_entry' => false], $this->recordOfficerAccount)->assertForbidden();
        $this->postReport($visit, ['deny_entry' => false], $this->wardenAccount)->assertForbidden();

        $report = $this->pendingReportOn($visit);
        $vid = $this->visitor->visitor_id;

        // Front Desk cannot review, resolve or use the Warden routes.
        foreach (['visitor.flags.confirm', 'visitor.flags.dismiss', 'visitor.flags.resolve', 'admin.visitors.flags.confirm', 'admin.visitors.flags.dismiss'] as $name) {
            $this->actingAs($this->frontDeskAccount, 'web')
                ->post(route($name, [$vid, $report->flag_id]), ['duration' => '7', 'review_note' => 'Not a violation at all.'])
                ->assertForbidden();
        }
        // The Records Officer cannot use the Warden routes.
        $this->actingAs($this->recordOfficerAccount, 'web')
            ->post(route('admin.visitors.flags.dismiss', [$vid, $report->flag_id]), ['review_note' => 'Not a violation at all.', 'current_password' => 'password'])
            ->assertForbidden();

        $this->assertTrue($report->fresh()->isPendingReview());
    }

    private function pendingReportOn(VisitRequest $visit): VisitorFlag
    {
        $this->postReport($visit, ['deny_entry' => false])->assertOk();

        return VisitorFlag::pendingReview()->sole();
    }

    // -------------------------------------------------- Records Officer

    public function test_the_records_officer_reviews_on_the_visitor_page(): void
    {
        $report = $this->pendingReport('prohibited_item_attempt');
        $vid = $this->visitor->visitor_id;

        $this->actingAs($this->recordOfficerAccount, 'web')->get(route('visitor.show', $vid))
            ->assertOk()
            ->assertSee('Incident report: Prohibited Item Attempt')
            ->assertSee('PENDING REVIEW')
            ->assertSee('Reported by Noel D. Fernandez')
            ->assertSee('Action at the gate:')
            ->assertSee('on hold')
            ->assertSee('Confirm Report')
            ->assertSee('Dismiss Report');

        // Dismiss needs a reason.
        $this->actingAs($this->recordOfficerAccount, 'web')
            ->post(route('visitor.flags.dismiss', [$vid, $report->flag_id]), ['review_note' => ''])
            ->assertSessionHasErrors('review_note');

        $this->actingAs($this->recordOfficerAccount, 'web')
            ->post(route('visitor.flags.confirm', [$vid, $report->flag_id]), [
                'duration' => '30', 'visitor_summary' => 'You attempted to bring a sharp object inside.',
            ])
            ->assertSessionHas('success', fn ($m) => str_starts_with($m, 'Report confirmed.'));
        $report->refresh();
        $this->assertSame('active', $report->status);
        $this->assertSame($this->staffId($this->recordOfficerAccount), (int) $report->reviewed_by);
        $this->assertSame('You attempted to bring a sharp object inside.', $report->visitor_summary);

        // The Records Officer cannot dismiss a confirmed flag.
        $this->actingAs($this->recordOfficerAccount, 'web')
            ->post(route('visitor.flags.dismiss', [$vid, $report->flag_id]), ['review_note' => 'Changing my mind on this.'])
            ->assertSessionHas('error', 'Only the Warden can dismiss a confirmed flag.');
        $this->assertSame('active', $report->fresh()->status);
    }

    public function test_the_records_officer_page_shows_each_status_distinctly(): void
    {
        $sid = $this->staffId($this->recordOfficerAccount);
        $make = fn (array $a) => VisitorFlag::create($a + [
            'visitor_id' => $this->visitor->visitor_id, 'description' => 'Status display test.',
            'flagged_by' => $sid, 'reviewed_by' => $sid,
        ]);
        $make(['flag_type' => 'rule_violation', 'status' => 'active']);
        $make(['flag_type' => 'other', 'status' => 'resolved', 'resolved_at' => now()]);
        $make(['flag_type' => 'denied_visit', 'status' => 'active', 'expires_at' => now()->subDay()]);
        $make(['flag_type' => 'disruptive_behavior', 'status' => 'dismissed', 'review_note' => 'Wrong visitor selected.']);

        $page = $this->actingAs($this->recordOfficerAccount, 'web')->get(route('visitor.show', $this->visitor->visitor_id))->assertOk();
        $page->assertSee('CONFIRMED · ACTIVE')->assertSee('CONFIRMED · EXPIRED')->assertSee('RESOLVED')
            ->assertSee('DISMISSED')->assertSee('Dismissed: Wrong visitor selected.')
            ->assertSee('Reviewed By')->assertSee('Disruptive Behavior');
    }

    // ------------------------------------------------------------ Warden

    public function test_the_warden_reviews_behind_password_re_entry(): void
    {
        $report = $this->pendingReport();
        $vid = $this->visitor->visitor_id;

        $this->actingAs($this->wardenAccount, 'web')->get(route('admin.visitors.show', $vid))
            ->assertOk()
            ->assertSee('PENDING REVIEW')
            ->assertSee('id="confirm-flag-' . $report->flag_id . '"', false)
            ->assertSee('data-password-confirm', false);

        // No password, or a wrong one: nothing changes.
        $this->actingAs($this->wardenAccount, 'web')
            ->post(route('admin.visitors.flags.confirm', [$vid, $report->flag_id]), ['duration' => '7'])
            ->assertSessionHasErrors('current_password');
        $this->actingAs($this->wardenAccount, 'web')
            ->post(route('admin.visitors.flags.confirm', [$vid, $report->flag_id]), ['duration' => '7', 'current_password' => 'wrong'])
            ->assertSessionHasErrors('current_password');
        $this->assertTrue($report->fresh()->isPendingReview());

        $this->actingAs($this->wardenAccount, 'web')
            ->post(route('admin.visitors.flags.confirm', [$vid, $report->flag_id]), ['duration' => '7', 'current_password' => self::WARDEN_PASSWORD])
            ->assertSessionHas('success');
        $this->assertSame('active', $report->fresh()->status);
        $this->assertSame($this->staffId($this->wardenAccount), (int) $report->fresh()->reviewed_by);
        $this->assertTrue(AuditLog::where('record_id', $report->flag_id)->where('description', 'like', 'Warden confirmed report%')->exists());
    }

    public function test_the_warden_dismisses_a_confirmed_flag_with_a_reason_and_password(): void
    {
        $flag = $this->confirmedFlag();
        $vid = $this->visitor->visitor_id;

        $this->actingAs($this->wardenAccount, 'web')->get(route('admin.visitors.show', $vid))
            ->assertOk()->assertSee('Dismiss (correct a mistake)')->assertSee('CONFIRMED · ACTIVE');

        $this->actingAs($this->wardenAccount, 'web')
            ->post(route('admin.visitors.flags.dismiss', [$vid, $flag->flag_id]), ['review_note' => '', 'current_password' => self::WARDEN_PASSWORD])
            ->assertSessionHasErrors('review_note');

        $this->actingAs($this->wardenAccount, 'web')
            ->post(route('admin.visitors.flags.dismiss', [$vid, $flag->flag_id]), [
                'review_note' => 'Entered on the wrong visitor.', 'current_password' => self::WARDEN_PASSWORD,
            ])
            ->assertSessionHas('success');
        $this->assertTrue($flag->fresh()->isDismissed());
        $this->assertSame(0, $this->visitor->fresh()->violationCount());
        $this->assertTrue(AuditLog::where('record_id', $flag->flag_id)
            ->where('description', 'like', 'Warden dismissed confirmed (active) flag%Reason: Entered on the wrong visitor.')->exists());
    }

    public function test_a_warden_without_a_staff_profile_is_refused_and_nothing_changes(): void
    {
        $report = $this->pendingReport();
        $noProfile = $this->makeWarden('warden2', withProfile: false);

        $this->actingAs($noProfile, 'web')
            ->post(route('admin.visitors.flags.confirm', [$this->visitor->visitor_id, $report->flag_id]), [
                'duration' => '7', 'current_password' => self::WARDEN_PASSWORD,
            ])
            ->assertSessionHas('error', VisitorFlagService::NO_STAFF_PROFILE);
        $this->assertTrue($report->fresh()->isPendingReview());
    }

    // ----------------------------------------------- Badges and filters

    public function test_badges_and_filters_point_to_pending_reports(): void
    {
        $this->assertNull(app(NavBadges::class)->all()['visitors']);

        $report = $this->pendingReport();
        $badge = app(NavBadges::class)->all()['visitors'];
        $this->assertSame(1, $badge['value']);
        $this->assertSame('1 incident report is waiting for review', $badge['title']);
        $this->assertSame(route('visitor.index', ['report' => 'pending']), $badge['url']);

        $this->actingAs($this->recordOfficerAccount, 'web')->get(route('visitor.index', ['report' => 'pending']))
            ->assertOk()->assertSee('Front Desk incident report waiting for review')->assertSee('Santos');

        // A rule-violation report reaches the Warden's badge after 48 hours
        // (a prohibited item at once: VisitorRestrictionActionsTest).
        $this->assertNotSame(route('admin.visitors.index', ['filter' => 'reports']), app(AdminNavBadges::class)->all()['visitors']['url'] ?? null);
        $this->travel(49)->hours();
        $warden = app(AdminNavBadges::class)->all()['visitors'];
        $this->assertSame(1, $warden['value']);
        $this->assertSame('1 incident report needs attention (prohibited items at once, others after 48 hours unreviewed)', $warden['title']);
        $this->assertSame(route('admin.visitors.index', ['filter' => 'reports']), $warden['url']);
        $this->actingAs($this->wardenAccount, 'web')->get(route('admin.visitors.index', ['filter' => 'reports']))
            ->assertOk()->assertSee('Visitors with an incident report waiting for review')->assertSee('Santos');

        // Reviewed: the badges and the filter clear.
        app(VisitorFlagService::class)->dismiss($report, $this->staffId($this->recordOfficerAccount), 'Checked CCTV: nothing happened.');
        $this->assertNull(app(NavBadges::class)->all()['visitors']);
        $this->actingAs($this->recordOfficerAccount, 'web')->get(route('visitor.index', ['report' => 'pending']))
            ->assertOk()->assertDontSee('Maria D. Santos');
    }

    public function test_the_front_desk_profile_shows_pending_reports_and_statuses(): void
    {
        $report = $this->pendingReport('prohibited_item_attempt');
        app(VisitorFlagService::class)->placeHold($report, $this->staffId($this->recordOfficerAccount), 'Blade found; hold until reviewed.');

        $this->actingAs($this->frontDeskAccount, 'web')
            ->get(route('frontdesk.visitor-lookup.show', $this->visitor->visitor_id))
            ->assertOk()
            ->assertSee('1 incident report waiting for review')
            ->assertSee('account on hold until reviewed')
            ->assertSee('PENDING REVIEW');
    }
}
