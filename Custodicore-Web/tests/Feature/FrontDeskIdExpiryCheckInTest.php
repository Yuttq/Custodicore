<?php

namespace Tests\Feature;

use App\Models\VisitCheckin;
use App\Models\VisitorId;
use App\Models\VisitRequest;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * Front Desk ID verification and expiry:
 *  - the scan sends the registered ID's expiry as Records has it;
 *  - "Yes, same ID" is refused when Records has the registered ID as
 *    expired (manual check-in too, for that ID type);
 *  - a different ID needs its expiry date (or "no expiry") and must not be
 *    expired; "expired" is not a reason the Front Desk picks, and
 *    "registered_expired" only when Records has it so.
 *
 * Visits are on Friday 2026-10-09, checked in at 09:00 Asia/Manila.
 */
class FrontDeskIdExpiryCheckInTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;

    private const FRIDAY = '2026-10-09';

    private VisitorId $registeredId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-07 10:00:00', 'Asia/Manila'));
        $this->seedPhase1Fixtures();
        $this->withoutVite();

        // The visitor's one verified ID (the fixtures may already have made it).
        $this->registeredId = VisitorId::firstOrCreate(
            ['visitor_id' => $this->visitor->visitor_id, 'verification_status' => 'verified'],
            ['id_number' => 'ID-1', 'file_path' => 'x.png', 'id_type' => 'drivers_license'],
        );
        $this->registeredId->update(['id_type' => 'drivers_license', 'expiry_date' => '2030-01-01', 'no_expiry' => false]);

        $this->publishSessions('2026-10-01', '2026-11-30');
    }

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

    /** Books the visit, then moves to Friday 09:00 with the pass in hand. */
    private function visitAtTheGate(): array
    {
        $visit = $this->confirmedVisit();
        $this->travelTo(CarbonImmutable::parse(self::FRIDAY.' 08:45:00', 'Asia/Manila'));
        Sanctum::actingAs($this->visitorAccount);
        $token = $this->getJson("/api/schedules/{$visit->visit_request_id}/qr")->assertOk()->json('qrToken');
        $this->travelTo(CarbonImmutable::parse(self::FRIDAY.' 09:00:00', 'Asia/Manila'));
        $this->actingAs($this->frontDeskAccount, 'web');

        return [$visit, $token];
    }

    /** Records has the registered ID as expired since yesterday. */
    private function expireRegisteredId(): void
    {
        $this->registeredId->update(['expiry_date' => '2026-10-08']);
    }

    private function confirm(string $token, array $data): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/front-desk/checkin-checkout/confirm', ['qr_token' => $token] + $data);
    }

    private function matched(string $token): \Illuminate\Testing\TestResponse
    {
        return $this->confirm($token, ['id_surrendered_type' => 'drivers_license', 'id_match_status' => 'matched']);
    }

    private function differentId(string $token, array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->confirm($token, $overrides + [
            'id_surrendered_type' => 'national_id',
            'id_match_status' => 'replaced',
            'new_id_type' => 'national_id',
            'new_id_reason' => 'not_carried',
            'new_id_expiry_date' => '2031-05-01',
        ]);
    }

    public function test_the_scan_sends_the_registered_id_expiry_from_records(): void
    {
        [, $token] = $this->visitAtTheGate();
        $this->expireRegisteredId();

        $this->postJson('/front-desk/checkin-checkout/scan', ['qr_token' => $token])
            ->assertOk()
            ->assertJsonPath('registered_ids.0.expiry_state', 'expired')
            ->assertJsonPath('registered_ids.0.expiry_date', 'Oct 8, 2026');
    }

    public function test_the_same_id_is_accepted_while_it_is_valid(): void
    {
        [, $token] = $this->visitAtTheGate();

        $this->matched($token)->assertOk();
        $this->assertSame(1, VisitCheckin::count());
    }

    public function test_the_same_id_is_refused_when_records_has_it_as_expired(): void
    {
        [, $token] = $this->visitAtTheGate();
        $this->expireRegisteredId();

        $this->matched($token)
            ->assertStatus(422)
            ->assertJsonPath('registered_id_expired', true)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'expired on Oct 8, 2026 according to Records') && str_contains($m, 'No, different ID'));
        $this->assertSame(0, VisitCheckin::count());
    }

    public function test_a_different_id_checks_in_when_the_registered_one_is_expired(): void
    {
        [, $token] = $this->visitAtTheGate();
        $this->expireRegisteredId();

        $this->differentId($token, ['new_id_reason' => 'registered_expired'])->assertOk();

        $this->assertSame(1, VisitCheckin::count());
        $newId = VisitorId::where('verification_status', 'pending')->sole();
        $this->assertSame('registered_expired', $newId->reason);
        $this->assertSame('2031-05-01', $newId->expiry_date->toDateString());
        $this->assertFalse($newId->no_expiry);
    }

    public function test_registered_expired_is_refused_when_records_has_the_id_as_valid(): void
    {
        [, $token] = $this->visitAtTheGate();

        $this->differentId($token, ['new_id_reason' => 'registered_expired'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Records does not have the registered ID as expired. Choose another reason for the different ID.');
        $this->assertSame(0, VisitCheckin::count());
    }

    public function test_expired_is_not_a_reason_the_front_desk_picks(): void
    {
        [, $token] = $this->visitAtTheGate();

        $this->differentId($token, ['new_id_reason' => 'expired'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['new_id_reason' => 'An expired ID cannot be accepted. Ask the visitor for another valid ID.']);
    }

    public function test_the_different_id_needs_its_expiry_date_or_no_expiry(): void
    {
        [, $token] = $this->visitAtTheGate();

        $this->differentId($token, ['new_id_expiry_date' => null])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['new_id_expiry_date' => 'Enter the expiry date printed on the new ID, or tick "No expiry date".']);

        $this->differentId($token, ['new_id_expiry_date' => null, 'new_id_no_expiry' => true])->assertOk();
        $this->assertTrue(VisitorId::where('verification_status', 'pending')->sole()->no_expiry);
    }

    public function test_an_expired_different_id_is_refused(): void
    {
        [, $token] = $this->visitAtTheGate();

        $this->differentId($token, ['new_id_expiry_date' => '2026-10-08'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['new_id_expiry_date' => 'The new ID is expired. An expired ID cannot be accepted. Ask the visitor for another valid ID.']);
        $this->assertSame(0, VisitCheckin::count());

        // Expiring today is still valid today.
        $this->differentId($token, ['new_id_expiry_date' => self::FRIDAY])->assertOk();
    }

    public function test_manual_check_in_refuses_the_expired_registered_id_type(): void
    {
        [$visit] = $this->visitAtTheGate();
        $this->expireRegisteredId();

        $manual = fn (string $type) => $this->from('/front-desk/checkin-checkout')
            ->post("/front-desk/checkin-checkout/{$visit->visit_request_id}/check-in", [
                'verification_method' => 'manual_override',
                'id_surrendered_type' => $type,
                'override_reason' => 'Visitor phone battery is dead',
            ]);

        $manual('drivers_license')->assertSessionHas('error', fn ($m) => str_contains($m, 'expired on Oct 8, 2026 according to Records'));
        $this->assertSame(0, VisitCheckin::count());

        $manual('national_id')->assertSessionMissing('error');
        $this->assertSame(1, VisitCheckin::count());
    }
}
