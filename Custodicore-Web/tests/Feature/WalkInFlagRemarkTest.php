<?php

namespace Tests\Feature;

use App\Models\StaffProfile;
use App\Models\VisitorFlag;
use App\Models\WalkInAssessment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * A walk-in's Automatic Checks name the flag behind "Visitor Eligibility"
 * (type, how long, who, why, with a link to it) instead of only "Has an
 * active flag", so the Records Officer sees what was recorded.
 */
class WalkInFlagRemarkTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPhase1Fixtures();
        $this->withoutVite();
        $this->actingAs($this->recordOfficerAccount, 'web');

        $this->visitor->forceFill(['registered_via' => 'walk_in'])->save();
        WalkInAssessment::create(['visitor_id' => $this->visitor->visitor_id, 'visit_purpose' => 'Family visit']);
    }

    private function flag(string $status): VisitorFlag
    {
        return VisitorFlag::create([
            'visitor_id' => $this->visitor->visitor_id,
            'flag_type' => 'prohibited_item_attempt',
            'description' => 'Tried to bring in a phone at the walk-in desk.',
            'flagged_by' => StaffProfile::where('account_id', $this->frontDeskAccount->account_id)->value('staff_id'),
            'status' => $status,
        ]);
    }

    public function test_active_flag_is_named_in_the_walk_in_checks(): void
    {
        $this->flag(VisitorFlag::STATUS_ACTIVE);

        $this->get(route('visitor.show', $this->visitor->visitor_id))->assertOk()
            ->assertSeeInOrder(['Visitor Eligibility', 'Flagged:', 'Tried to bring in a phone at the walk-in desk.', 'See flag', 'Authorized Visitor'], false)
            ->assertDontSee('Has an active flag');
    }

    public function test_pending_report_shows_the_hold(): void
    {
        $this->flag(VisitorFlag::STATUS_PENDING_REVIEW)->forceFill(['on_hold' => true])->save();

        $this->get(route('visitor.show', $this->visitor->visitor_id))->assertOk()
            ->assertSeeInOrder(['Visitor Eligibility', 'On hold:', 'See report', 'Authorized Visitor'], false);
    }

    public function test_no_flag(): void
    {
        $this->get(route('visitor.show', $this->visitor->visitor_id))->assertOk()
            ->assertSeeInOrder(['Visitor Eligibility', 'No active flags', 'Authorized Visitor'], false);
    }
}
