<?php

namespace Tests\Feature;

use App\Models\CellBlock;
use App\Models\FacilityVisitationRule;
use App\Models\PdlLegalRecord;
use App\Models\VisitSchedule;
use App\Services\PdlVisitingAvailability;
use App\Services\VisitAssignmentService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * A PDL with both drug and non-drug cases may visit on both classifications'
 * days, unless their dorm has its own hours (the dorm schedule wins).
 * Sessions starting at the same time on one day show as one slot.
 *
 * "Now" is Wed 2026-10-07 10:00 Asia/Manila: Thu 10-08 / Sat 10-10 are
 * drug-related days, Fri 10-09 / Sun 10-11 non-drug-related days.
 */
class MixedCaseVisitingScheduleTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-07 10:00:00', 'Asia/Manila'));
        $this->seedPhase1Fixtures();

        // The fixture has non_drug fri 09:00–11:30 (capacity 2, published on 10-09).
        foreach ([
            ['non_drug_related', 'fri', '13:00:00', '16:30:00'],
            ['non_drug_related', 'sun', '09:00:00', '11:30:00'],
            ['drug_related', 'thu', '09:00:00', '11:30:00'],
            ['drug_related', 'sat', '09:00:00', '11:30:00'],
        ] as [$classification, $day, $start, $end]) {
            $this->addRule($classification, $day, $start, $end);
        }
    }

    private function addRule(string $classification, string $day, string $start, string $end, int $capacity = 30): FacilityVisitationRule
    {
        return FacilityVisitationRule::create([
            'pdl_classification' => $classification,
            'day_of_week' => $day,
            'time_slot_start' => $start,
            'time_slot_end' => $end,
            'max_capacity' => $capacity,
            'effective_from' => '2024-01-01',
        ]);
    }

    /** Gives the fixture PDL cases with these offense codes. */
    private function givePdlCases(string ...$codes): void
    {
        foreach ($codes as $i => $code) {
            PdlLegalRecord::create([
                'pdl_id' => $this->pdl->pdl_id, 'case_number' => 'CR-'.($i + 1), 'offense_code' => $code,
                'offense' => $code, 'recorded_by' => $this->pdl->registered_by,
            ]);
        }
        $this->pdl->refreshClassification();
        $this->pdl->refresh();
    }

    private function makeMixed(): void
    {
        $this->givePdlCases('theft', 'ra9165_possession');
    }

    private function calendar(string $from = '2026-10-07', string $to = '2026-10-13'): array
    {
        Sanctum::actingAs($this->visitorAccount);

        return $this->getJson('/api/schedules/availability?'.http_build_query(['from' => $from, 'to' => $to]))
            ->assertOk()->json('relationships.0');
    }

    private function day(array $relationship, string $date): array
    {
        return collect($relationship['days'])->firstWhere('date', $date);
    }

    private function availableDays(array $relationship): array
    {
        return collect($relationship['days'])->where('available', true)->pluck('dayOfWeek')->unique()->sort()->values()->all();
    }

    private function book(string $date, string|array $start)
    {
        Sanctum::actingAs($this->visitorAccount);

        return $this->postJson('/api/visit-requests', [
            'relationshipId' => $this->relationship->relationship_id, 'date' => $date,
        ] + (is_array($start) ? ['startTimes' => $start] : ['startTime' => $start]));
    }

    private function scheduleFor(FacilityVisitationRule $rule, string $date): VisitSchedule
    {
        return VisitSchedule::where('rule_id', $rule->rule_id)->whereDate('schedule_date', $date)->firstOrFail();
    }

    // ---------------------------------------------------------- Eligibility

    public function test_drug_only_pdl_keeps_drug_days(): void
    {
        $this->givePdlCases('ra9165_possession', 'ra9165_use');
        $this->publishSessions('2026-10-07', '2026-10-13');

        $this->assertSame(['drug_related'], FacilityVisitationRule::groupKeysForPdl($this->pdl));
        $relationship = $this->calendar();
        $this->assertSame(['thu', 'sat'], $relationship['visitingDays']);
        $this->assertSame(['sat', 'thu'], $this->availableDays($relationship));
        $this->assertSame('not_eligible', $this->day($relationship, '2026-10-09')['slots'][0]['reason']);

        $this->book('2026-10-09', '09:00')->assertStatus(422);
        $this->book('2026-10-08', '09:00')->assertCreated();
    }

    public function test_non_drug_only_pdl_keeps_non_drug_days(): void
    {
        $this->givePdlCases('theft', 'robbery');
        $this->publishSessions('2026-10-07', '2026-10-13');

        $this->assertSame(['non_drug_related'], FacilityVisitationRule::groupKeysForPdl($this->pdl));
        $relationship = $this->calendar();
        $this->assertSame(['fri', 'sun'], $relationship['visitingDays']);
        $this->assertSame(['fri', 'sun'], $this->availableDays($relationship));

        $this->book('2026-10-08', '09:00')->assertStatus(422);
        $this->book('2026-10-09', '09:00')->assertCreated();
    }

    public function test_mixed_case_pdl_gets_both_groups_days_without_duplicates(): void
    {
        $this->makeMixed();
        $this->publishSessions('2026-10-07', '2026-10-20');

        $this->assertSame('drug_related', $this->pdl->classification);
        $this->assertSame(['drug_related', 'non_drug_related'], FacilityVisitationRule::groupKeysForPdl($this->pdl));

        $relationship = $this->calendar('2026-10-07', '2026-10-20');
        $this->assertSame(['thu', 'fri', 'sat', 'sun'], $relationship['visitingDays']);
        $this->assertSame(['fri', 'sat', 'sun', 'thu'], $this->availableDays($relationship));
        // Classification fields are unchanged.
        $this->assertSame('drug_related', $relationship['classification']);
        $this->assertSame('Drug-related', $relationship['classificationLabel']);

        // One entry per date, and no duplicate start time within a day.
        $dates = array_column($relationship['days'], 'date');
        $this->assertSame($dates, array_values(array_unique($dates)));
        foreach ($relationship['days'] as $day) {
            $starts = array_column($day['slots'], 'startTime');
            $this->assertSame($starts, array_values(array_unique($starts)), $day['date']);
        }
    }

    public function test_mixed_case_pdl_can_book_either_groups_session(): void
    {
        $this->makeMixed();
        $this->publishSessions('2026-10-07', '2026-10-13');

        $this->book('2026-10-08', '09:00')->assertCreated(); // drug Thursday
        $this->book('2026-10-09', '13:00')->assertCreated(); // non-drug Friday
    }

    public function test_staff_can_assign_either_groups_session_to_a_mixed_case_pdl(): void
    {
        $this->makeMixed();
        $this->publishSessions('2026-10-07', '2026-10-13');
        $thursday = $this->scheduleFor(FacilityVisitationRule::where('pdl_classification', 'drug_related')->where('day_of_week', 'thu')->first(), '2026-10-08');

        $visit = app(VisitAssignmentService::class)->assign([
            'visitor_id' => $this->visitor->visitor_id,
            'pdl_id' => $this->pdl->pdl_id,
            'relationship_id' => $this->relationship->relationship_id,
            'schedule_id' => $thursday->schedule_id,
        ]);

        $this->assertSame($thursday->schedule_id, (int) $visit->schedule_id);
    }

    public function test_staff_still_cannot_assign_a_drug_session_to_a_non_drug_only_pdl(): void
    {
        $this->givePdlCases('theft');
        $this->publishSessions('2026-10-07', '2026-10-13');
        $thursday = $this->scheduleFor(FacilityVisitationRule::where('pdl_classification', 'drug_related')->where('day_of_week', 'thu')->first(), '2026-10-08');

        $this->expectException(ValidationException::class);
        app(VisitAssignmentService::class)->assign([
            'visitor_id' => $this->visitor->visitor_id,
            'pdl_id' => $this->pdl->pdl_id,
            'relationship_id' => $this->relationship->relationship_id,
            'schedule_id' => $thursday->schedule_id,
        ]);
    }

    public function test_dorm_schedule_wins_over_mixed_case_days(): void
    {
        $this->makeMixed();
        $dorm = CellBlock::create(['name' => 'Dorm 1', 'capacity' => 10, 'designation' => 'any']);
        $this->pdl->update(['cell_block' => 'Dorm 1']);
        FacilityVisitationRule::create([
            'cell_block_id' => $dorm->cell_block_id, 'day_of_week' => 'thu',
            'time_slot_start' => '08:00:00', 'time_slot_end' => '11:30:00', 'max_capacity' => 10, 'effective_from' => '2026-01-01',
        ]);
        $this->publishSessions('2026-10-07', '2026-10-13');

        $this->assertSame(['dorm:'.$dorm->cell_block_id], FacilityVisitationRule::groupKeysForPdl($this->pdl->fresh()));
        $relationship = $this->calendar();
        $this->assertSame(['thu'], $relationship['visitingDays']);
        $this->assertSame('Dorm 1 schedule', PdlVisitingAvailability::for($this->pdl->fresh())['source']);

        $this->book('2026-10-08', '09:00')->assertStatus(422); // drug classification slot
        $this->book('2026-10-09', '09:00')->assertStatus(422); // non-drug classification slot
        $this->book('2026-10-08', '08:00')->assertCreated();   // dorm slot
    }

    public function test_availability_source_label_for_a_mixed_case_pdl(): void
    {
        $this->makeMixed();

        $this->assertSame('Drug-related and non-drug-related days', PdlVisitingAvailability::for($this->pdl)['source']);
        $this->assertStringContainsString('Thu', PdlVisitingAvailability::for($this->pdl)['weekly']);
        $this->assertStringContainsString('Fri', PdlVisitingAvailability::for($this->pdl)['weekly']);
    }

    // ------------------------------------------------- Same-day sessions

    public function test_different_sessions_on_the_same_day_are_combined_and_sorted(): void
    {
        $this->makeMixed();
        $this->addRule('drug_related', 'fri', '07:00:00', '08:30:00');
        $this->publishSessions('2026-10-07', '2026-10-13');

        $friday = $this->day($this->calendar(), '2026-10-09');
        $this->assertSame(['07:00', '09:00', '13:00'], array_column($friday['slots'], 'startTime'));
        $this->assertTrue($friday['available']);
        $this->assertSame(['07:00', '09:00', '13:00'], $friday['wholeDay']['startTimes']);
        $this->assertSame('07:00', $friday['wholeDay']['startTime']);
        $this->assertSame('16:30', $friday['wholeDay']['endTime']);

        // The whole day books as one visit across both groups' sessions.
        $this->book('2026-10-09', ['07:00', '09:00', '13:00'])->assertCreated();
        $this->assertSame(1, \App\Models\VisitRequest::count());
        $this->assertSame(3, \App\Models\VisitSession::count());
    }

    public function test_identical_sessions_show_once_with_the_one_with_more_seats(): void
    {
        $this->makeMixed();
        $drugFriday = $this->addRule('drug_related', 'fri', '09:00:00', '11:30:00', 30);
        $this->publishSessions('2026-10-07', '2026-10-13');

        $friday = $this->day($this->calendar(), '2026-10-09');
        $this->assertSame(['09:00', '13:00'], array_column($friday['slots'], 'startTime'));
        $this->assertSame(['09:00', '13:00'], $friday['wholeDay']['startTimes']);
        $slot = $friday['slots'][0];
        $this->assertSame((string) $drugFriday->rule_id, $slot['ruleId']);
        $this->assertSame(30, $slot['slotsRemaining']); // not pooled with the other session's 2

        // The booking takes its seat from that session only.
        $this->book('2026-10-09', '09:00')->assertCreated();
        $this->assertSame(1, $this->scheduleFor($drugFriday, '2026-10-09')->slots_taken);
        $this->assertSame(0, $this->schedule->fresh()->slots_taken);
    }

    public function test_identical_full_or_closed_session_gives_way_to_the_open_one(): void
    {
        $this->makeMixed();
        $drugFriday = $this->addRule('drug_related', 'fri', '09:00:00', '11:30:00', 30);
        $this->publishSessions('2026-10-07', '2026-10-13');
        $this->scheduleFor($drugFriday, '2026-10-09')->update(['status' => 'closed']);

        $slot = $this->day($this->calendar(), '2026-10-09')['slots'][0];
        $this->assertTrue($slot['available']);
        $this->assertSame((string) $this->rule->rule_id, $slot['ruleId']);
        $this->assertSame((string) $this->schedule->schedule_id, $slot['scheduleId']);

        $this->book('2026-10-09', '09:00')->assertCreated();
        $this->assertSame(1, $this->schedule->fresh()->slots_taken);
    }

    public function test_same_start_with_equal_seats_keeps_the_later_end(): void
    {
        $this->makeMixed();
        $drugFriday = $this->addRule('drug_related', 'fri', '09:00:00', '12:00:00', 2);
        $this->publishSessions('2026-10-07', '2026-10-13');

        $slot = $this->day($this->calendar(), '2026-10-09')['slots'][0];
        $this->assertSame('12:00', $slot['endTime']);
        $this->assertSame((string) $drugFriday->rule_id, $slot['ruleId']);
    }

    public function test_fully_tied_sessions_keep_the_lower_rule_id(): void
    {
        $this->makeMixed();
        $this->addRule('drug_related', 'fri', '09:00:00', '11:30:00', 2);
        $this->publishSessions('2026-10-07', '2026-10-13');

        $slot = $this->day($this->calendar(), '2026-10-09')['slots'][0];
        $this->assertSame((string) $this->rule->rule_id, $slot['ruleId']);
    }

    // --------------------------------------- Calendar and booking agree

    public function test_every_calendar_slot_matches_the_booking_result(): void
    {
        $this->makeMixed();
        $this->addRule('drug_related', 'fri', '09:00:00', '11:30:00', 30); // identical
        $this->addRule('drug_related', 'sun', '13:00:00', '16:30:00');     // extra session
        $this->publishSessions('2026-10-07', '2026-10-13');
        $this->scheduleFor(
            FacilityVisitationRule::where('pdl_classification', 'drug_related')->where('day_of_week', 'sat')->first(),
            '2026-10-10'
        )->update(['status' => 'closed']);

        // Every slot is tried in turn, which would trip the API rate limit.
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

        $relationship = $this->calendar();
        $checked = 0;
        foreach ($relationship['days'] as $day) {
            foreach ($day['slots'] as $slot) {
                DB::beginTransaction();
                $response = $this->book($day['date'], $slot['startTime']);
                DB::rollBack();

                $this->assertSame(
                    $slot['available'] ? 201 : 422,
                    $response->status(),
                    "{$day['date']} {$slot['startTime']} ({$slot['reason']})"
                );
                $checked++;
            }
        }

        $this->assertGreaterThan(0, $checked);
        $this->assertSame(0, \App\Models\VisitRequest::count());
    }
}
