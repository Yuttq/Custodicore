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
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * Deny Entry / Report from the manual check-in search: a visitor who fails
 * the security inspection can be refused and reported without their QR
 * code ever being scanned. Same endpoint and service as the QR flow
 * (FrontDesk\IncidentReportController → VisitorFlagService::report).
 *
 * "Now" starts at Wednesday 2026-10-07 10:00 Asia/Manila; the visit is on
 * Friday 2026-10-09, morning session 09:00–11:30.
 */
class ManualDenyEntryTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;

    private const FRIDAY = '2026-10-09';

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
    }

    // ------------------------------------------------------------ Helpers

    private function confirmedVisit(): VisitRequest
    {
        Sanctum::actingAs($this->visitorAccount);
        $id = $this->postJson('/api/visit-requests', [
            'relationshipId' => $this->relationship->relationship_id,
            'date' => self::FRIDAY,
            'startTimes' => ['09:00'],
        ])->assertCreated()->json('id');
        $this->completeRequirements();

        return VisitRequest::findOrFail($id);
    }

    private function onFridayMorning(): void
    {
        $this->travelTo(CarbonImmutable::parse(self::FRIDAY.' 09:20:00', 'Asia/Manila'));
    }

    private function deny(VisitRequest $visit, ?Account $as = null, bool $denyEntry = true): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($as ?? $this->frontDeskAccount, 'web')
            ->postJson(route('frontdesk.incident-report.store', $visit->visit_request_id), [
                'flag_type' => 'prohibited_item_attempt',
                'description' => 'Lighter found in the bag during the security inspection.',
                'action_taken' => 'Lighter confiscated at the inspection table.',
                'deny_entry' => $denyEntry,
            ]);
    }

    /** visitRequestIds offered in the manual check-in search on the gate page. */
    private function manualSearchVisitIds(): array
    {
        $response = $this->actingAs($this->frontDeskAccount, 'web')->get('/front-desk/checkin-checkout')->assertOk();

        return collect($response->viewData('manualCheckinVisitors'))->pluck('visitRequestId')->all();
    }

    private function wardenAccount(): Account
    {
        $account = Account::create([
            'role_id' => Role::where('role_name', 'System Administrator/Warden')->value('role_id'),
            'username' => 'warden', 'email' => 'warden@bjmp.gov.ph',
            'password_hash' => Hash::make('warden-pass-123'), 'status' => 'active',
        ]);
        StaffProfile::create([
            'account_id' => $account->account_id, 'employee_number' => 'EMP-W',
            'full_name' => 'Ana R. Villareal', 'position' => 'Warden',
        ]);

        return $account;
    }

    // -------------------------------------------------------------- Tests

    public function test_deny_without_any_qr_scan_cancels_the_visit_voids_the_issued_pass_and_files_a_pending_report(): void
    {
        $visit = $this->confirmedVisit();
        $this->onFridayMorning();

        // The visitor opened their pass on the phone; the gate never scanned it.
        Sanctum::actingAs($this->visitorAccount);
        $this->getJson("/api/schedules/{$visit->visit_request_id}/qr")->assertOk();
        $this->assertSame('active', QrCode::where('visit_request_id', $visit->visit_request_id)->value('status'));

        $this->deny($visit)->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('denied', true)
            ->assertJsonPath('message', 'Entry denied and the report sent to the Records Officer for review. The visit was cancelled and its QR pass voided.');

        $visit->refresh();
        $this->assertSame('cancelled', $visit->status);
        $this->assertSame('void', QrCode::where('visit_request_id', $visit->visit_request_id)->value('status'));
        $this->assertSame(0, VisitCheckin::count());

        $flag = VisitorFlag::sole();
        $this->assertTrue($flag->isPendingReview());
        $this->assertFalse($flag->on_hold, 'A hold is never automatic.');
        $this->assertSame($visit->visit_request_id, (int) $flag->related_visit_request_id);
        $this->assertSame(
            StaffProfile::where('account_id', $this->frontDeskAccount->account_id)->value('staff_id'),
            (int) $flag->flagged_by,
        );
        $this->assertTrue(AuditLog::where('record_type', 'visitor_flags')->where('record_id', $flag->flag_id)->exists());
        $this->assertTrue(AuditLog::where('record_type', 'visit_requests')->where('record_id', $visit->visit_request_id)
            ->where('description', 'like', 'Front Desk denied entry%')->exists());
    }

    public function test_deny_works_when_no_qr_pass_was_ever_issued(): void
    {
        $visit = $this->confirmedVisit();
        $this->onFridayMorning();
        $this->assertSame(0, QrCode::where('visit_request_id', $visit->visit_request_id)->count());

        $this->deny($visit)->assertOk()->assertJsonPath('denied', true);

        $this->assertSame('cancelled', $visit->refresh()->status);
        $this->assertTrue(VisitorFlag::sole()->isPendingReview());
    }

    public function test_a_second_deny_for_the_same_visit_is_refused(): void
    {
        $visit = $this->confirmedVisit();
        $this->onFridayMorning();
        $this->deny($visit)->assertOk();

        $this->deny($visit)->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'An open report already exists for this visit.');

        $this->assertSame(1, VisitorFlag::count());
    }

    public function test_manual_search_offers_the_deny_link_and_hides_a_visitor_reported_today(): void
    {
        $visit = $this->confirmedVisit();
        $this->onFridayMorning();

        $this->assertContains($visit->visit_request_id, $this->manualSearchVisitIds());
        $this->actingAs($this->frontDeskAccount, 'web')->get('/front-desk/checkin-checkout')
            ->assertSee('id="manualDenyBtn"', false)
            ->assertSee('Failed inspection?');

        // Reported without denying (the visit stays confirmed): the open report
        // still takes the visitor out of the manual search for today.
        $this->deny($visit, denyEntry: false)->assertOk();
        $this->assertSame('confirmed', $visit->refresh()->status);
        $this->assertNotContains($visit->visit_request_id, $this->manualSearchVisitIds());

        // Dismissed: no open report any more, so the visitor is offered again.
        VisitorFlag::sole()->forceFill(['status' => VisitorFlag::STATUS_DISMISSED])->save();
        $this->assertContains($visit->visit_request_id, $this->manualSearchVisitIds());
    }

    public function test_only_the_front_desk_can_deny_entry(): void
    {
        $visit = $this->confirmedVisit();
        $this->onFridayMorning();

        $this->deny($visit, $this->recordOfficerAccount)->assertForbidden();
        $this->deny($visit, $this->wardenAccount())->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->postJson(route('frontdesk.incident-report.store', $visit->visit_request_id), [
            'flag_type' => 'rule_violation', 'description' => 'Not signed in at all.', 'deny_entry' => true,
        ])->assertUnauthorized();

        $this->assertSame(0, VisitorFlag::count());
        $this->assertSame('confirmed', $visit->refresh()->status);
    }
}
