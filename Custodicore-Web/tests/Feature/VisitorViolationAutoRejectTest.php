<?php

namespace Tests\Feature;

use App\Models\EligibilityAssessment;
use App\Models\VisitorFlag;
use App\Models\VisitRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * The eligibility check goes through the visitor's list of violations
 * (active flags). A violation that still applies on the visit date rejects
 * the visit automatically, instead of sending it to review.
 */
class VisitorViolationAutoRejectTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPhase1Fixtures();
        $this->withoutVite();
    }

    private function visitRequest(): VisitRequest
    {
        return VisitRequest::create([
            'visitor_id' => $this->visitor->visitor_id, 'pdl_id' => $this->pdl->pdl_id,
            'relationship_id' => $this->relationship->relationship_id, 'schedule_id' => $this->schedule->schedule_id, 'status' => 'assigned',
        ]);
    }

    private function violation(string $type, ?string $expiresAt = null, string $status = 'active'): VisitorFlag
    {
        return VisitorFlag::create([
            'visitor_id' => $this->visitor->visitor_id, 'flag_type' => $type,
            'description' => 'Recorded during an earlier visit.', 'status' => $status, 'expires_at' => $expiresAt,
            'flagged_by' => \App\Models\StaffProfile::first()->staff_id,
        ]);
    }

    public function test_a_clean_visitor_is_eligible(): void
    {
        $assessment = $this->makeEligibleForApproval($this->visitRequest());

        $this->assertSame('clean', $assessment->history_check_result);
        $this->assertSame('eligible', $assessment->overall_result);
    }

    public function test_violations_on_record_reject_the_visit_automatically_and_are_listed(): void
    {
        $visit = $this->visitRequest();
        $this->violation('rule_violation');
        $this->violation('prohibited_item_attempt');

        $assessment = $this->makeEligibleForApproval($visit);

        $this->assertSame('has_prior_violations', $assessment->history_check_result);
        $this->assertSame('rejected', $assessment->overall_result);
        $this->assertSame(
            'Visitor has violations on record: Rule Violation, Prohibited Item Attempt. Automatically rejected from visitation.',
            $assessment->flagged_reason
        );
        $this->assertFalse($assessment->needsReview());
    }

    public function test_resolved_violations_and_ones_ending_before_the_visit_do_not_reject(): void
    {
        $visit = $this->visitRequest();
        $this->violation('rule_violation', status: 'resolved');
        // Ends the day before the visit: no longer applies on the visit date.
        $this->violation('other', $this->schedule->schedule_date->copy()->subDay()->toDateString());

        $assessment = $this->makeEligibleForApproval($visit);

        $this->assertSame('clean', $assessment->history_check_result);
        $this->assertSame('eligible', $assessment->overall_result);
    }

    public function test_reaching_the_violation_limit_bars_the_visitor_even_after_they_are_resolved(): void
    {
        $visit = $this->visitRequest();
        $this->violation('rule_violation', status: 'resolved');
        $this->violation('other', status: 'resolved');
        $this->assertSame('eligible', $this->makeEligibleForApproval($visit)->overall_result);

        // The third violation reaches the limit; resolving it does not lift the bar.
        $this->violation('prohibited_item_attempt', status: 'resolved');
        $this->assertSame(3, VisitorFlag::BAR_AFTER_VIOLATIONS);
        $this->assertTrue($this->visitor->fresh()->isBarredFromVisitation());

        $assessment = $this->makeEligibleForApproval($visit);
        $this->assertSame('rejected', $assessment->overall_result);
        $this->assertStringContainsString('can no longer visit', $assessment->flagged_reason);

        // Booking is refused on any date.
        $this->assertTrue(\App\Services\VisitAssignmentService::flagCovers($this->visitor->fresh(), now()->addYear()));
    }

    public function test_visitor_page_says_a_barred_visitor_can_no_longer_visit(): void
    {
        $this->actingAs($this->recordOfficerAccount, 'web');
        foreach (['rule_violation', 'other', 'denied_visit'] as $type) {
            $this->violation($type, status: 'resolved');
        }

        $this->get("/visitors/{$this->visitor->visitor_id}")->assertOk()
            ->assertSee('can no longer visit')
            ->assertSee('3 violations on record');
    }

    public function test_visitor_page_says_the_visitor_will_be_automatically_rejected(): void
    {
        $this->actingAs($this->recordOfficerAccount, 'web');
        $page = "/visitors/{$this->visitor->visitor_id}";

        $this->get($page)->assertOk()->assertDontSee('will be automatically rejected from visitation');

        $this->violation('prohibited_item_attempt');

        $this->get($page)->assertOk()
            ->assertSee('will be automatically rejected from visitation')
            ->assertSee('Prohibited Item Attempt');
    }
}
