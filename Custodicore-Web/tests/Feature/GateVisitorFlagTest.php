<?php

namespace Tests\Feature;

use App\Models\FacilityVisitationRule;
use App\Models\StaffProfile;
use App\Models\VisitCheckin;
use App\Models\VisitorFlag;
use App\Models\VisitorId;
use App\Models\VisitRequest;
use App\Services\VisitGateService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * Visitor flags at the gate (security audit, Phase 1).
 *
 * A visit that already has a check-in is not cancelled when its visitor is
 * flagged (VisitAssignmentService::cancelVisitsForFlaggedVisitor skips it),
 * so the gate itself must refuse a flagged or barred visitor on every entry
 * path: QR scan, QR confirm check-in and manual check-in. Check-out is never
 * blocked.
 *
 * "Now" starts at Wednesday 2026-10-07 10:00 Asia/Manila; visits are on
 * Friday 2026-10-09 (morning 09:00–11:30, afternoon 13:00–16:30).
 */
class GateVisitorFlagTest extends TestCase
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
    }

    // ------------------------------------------------------------ Helpers

    /** A visitor-submitted, confirmed visit on Friday for $startTimes. */
    private function confirmedVisit(array $startTimes = ['09:00']): VisitRequest
    {
        Sanctum::actingAs($this->visitorAccount);
        $id = $this->postJson('/api/visit-requests', [
            'relationshipId' => $this->relationship->relationship_id,
            'date' => self::FRIDAY,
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

    /** The Records Officer flags the visitor through the real page action. */
    private function flagThroughPage(string $duration = '7'): void
    {
        $this->actingAs($this->recordOfficerAccount, 'web')
            ->post(route('visitor.flags.store', $this->visitor->visitor_id), [
                'flag_type' => 'rule_violation',
                'description' => 'Tried to pass a note to another PDL.',
                'duration' => $duration,
            ])
            ->assertSessionHas('success');
    }

    /** A flag written directly (no automatic visit cancellation). */
    private function quietFlag(array $attributes = []): VisitorFlag
    {
        return VisitorFlag::create($attributes + [
            'visitor_id' => $this->visitor->visitor_id,
            'flag_type' => 'rule_violation',
            'description' => 'Recorded for the gate test.',
            'flagged_by' => StaffProfile::where('account_id', $this->recordOfficerAccount->account_id)->value('staff_id'),
            'status' => 'active',
        ]);
    }

    /** Every entry path refuses with $message; nothing new is recorded. */
    private function assertAllEntryPathsRefuse(VisitRequest $visit, string $token, string $message): void
    {
        $before = VisitCheckin::count();

        $this->scan($token)->assertStatus(422)->assertJsonPath('message', $message);
        $this->checkIn($token)->assertStatus(422)->assertJsonPath('message', $message);
        $this->manualCheckIn($visit)->assertSessionHas('error', $message);

        $this->assertSame($before, VisitCheckin::count(), 'No check-in was recorded.');
    }

    // -------------------------------------------------------------- Tests

    public function test_a_visitor_flagged_at_midday_cannot_re_enter_for_the_afternoon(): void
    {
        $visit = $this->confirmedVisit(['09:00', '13:00']);
        $this->at('09:30');
        $token = $this->qrToken($visit);
        $this->checkIn($token)->assertOk();

        $this->at('11:30');
        $this->checkOut($this->activeCheckin($visit))->assertRedirect();

        // Flagged during the midday break. The visit already has a check-in,
        // so the automatic cancellation leaves it confirmed — the gate must refuse.
        $this->at('12:00');
        $this->flagThroughPage('7');
        $this->assertSame('confirmed', $visit->fresh()->status);

        $this->at('13:10');
        $this->assertAllEntryPathsRefuse($visit, $token, VisitGateService::VISITOR_FLAGGED_MESSAGE);
        $this->assertSame(1, VisitCheckin::where('visit_request_id', $visit->visit_request_id)->count());
    }

    public function test_a_visitor_flagged_while_inside_can_still_check_out_but_not_come_back(): void
    {
        $visit = $this->confirmedVisit(['09:00', '13:00']);
        $this->at('09:30');
        $token = $this->qrToken($visit);
        $this->checkIn($token)->assertOk();

        $this->at('10:00');
        $this->flagThroughPage('until_resolved');

        // Check-out is never blocked.
        $this->at('11:30');
        $checkin = $this->activeCheckin($visit);
        $this->checkOut($checkin)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotSame('checked_in', $checkin->fresh()->status);

        $this->at('13:10');
        $this->assertAllEntryPathsRefuse($visit, $token, VisitGateService::VISITOR_FLAGGED_MESSAGE);
    }

    public function test_an_active_flag_blocks_the_first_entry_even_without_the_automatic_cancellation(): void
    {
        $visit = $this->confirmedVisit();
        $this->quietFlag();
        $this->assertSame('confirmed', $visit->fresh()->status);

        $this->at('09:30');
        $this->assertAllEntryPathsRefuse($visit, $this->qrToken($visit), VisitGateService::VISITOR_FLAGGED_MESSAGE);
    }

    public function test_a_barred_visitor_is_refused_even_when_every_flag_is_resolved(): void
    {
        $visit = $this->confirmedVisit();
        foreach (range(1, VisitorFlag::BAR_AFTER_VIOLATIONS) as $i) {
            $this->quietFlag(['status' => 'resolved', 'resolved_at' => now()]);
        }
        $this->assertTrue($this->visitor->fresh()->isBarredFromVisitation());

        $this->at('09:30');
        $this->assertAllEntryPathsRefuse($visit, $this->qrToken($visit), VisitGateService::VISITOR_BARRED_MESSAGE);
    }

    public function test_a_flag_that_ended_before_the_visit_day_does_not_block_entry(): void
    {
        $visit = $this->confirmedVisit();
        // Ended Thursday; the visit is Friday. One resolved flag is below the bar.
        $this->quietFlag(['expires_at' => CarbonImmutable::parse('2026-10-08 12:00:00', 'Asia/Manila')]);
        $this->quietFlag(['flag_type' => 'other', 'status' => 'resolved', 'resolved_at' => now()]);

        $this->at('09:30');
        $token = $this->qrToken($visit);
        $this->scan($token)->assertOk()->assertJsonPath('success', true);
        $this->checkIn($token)->assertOk();
        $this->assertSame('checked_in', $this->activeCheckin($visit)->status);
    }

    public function test_a_flag_ending_during_the_visit_day_blocks_until_it_ends(): void
    {
        $visit = $this->confirmedVisit(['09:00', '13:00']);
        // Ends Friday 10:00: still in force for the morning session, over by the afternoon.
        $this->quietFlag(['expires_at' => CarbonImmutable::parse(self::FRIDAY.' 10:00:00', 'Asia/Manila')]);

        $this->at('09:30');
        $token = $this->qrToken($visit);
        $this->assertAllEntryPathsRefuse($visit, $token, VisitGateService::VISITOR_FLAGGED_MESSAGE);

        $this->at('13:10');
        $this->scan($token)->assertOk()->assertJsonPath('success', true);
        $this->checkIn($token)->assertOk();
    }

    public function test_a_clean_visitor_enters_and_re_enters_as_before(): void
    {
        $visit = $this->confirmedVisit(['09:00', '13:00']);
        $this->at('09:30');
        $token = $this->qrToken($visit);
        $this->checkIn($token)->assertOk();

        $this->at('11:30');
        $this->checkOut($this->activeCheckin($visit))->assertRedirect();

        $this->at('13:10');
        $this->scan($token)->assertOk()->assertJsonPath('success', true);
        $this->checkIn($token)->assertOk();
        $this->assertSame(2, VisitCheckin::where('visit_request_id', $visit->visit_request_id)->count());
    }
}
