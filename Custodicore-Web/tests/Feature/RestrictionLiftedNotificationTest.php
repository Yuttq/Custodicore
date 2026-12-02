<?php

namespace Tests\Feature;

use App\Models\Notification;
use App\Models\PdlRestriction;
use App\Models\StaffProfile;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * When a PDL's restriction is lifted (by a Record Officer or automatically
 * after its end date), the PDL's verified visitors get an in-app notice that
 * visits can be booked again — but only when nothing else still blocks them.
 */
class RestrictionLiftedNotificationTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-07 10:00:00', 'Asia/Manila'));
        $this->seedPhase1Fixtures();
        $this->withoutVite();
    }

    private function restriction(string $start, ?string $end, string $type = 'quarantine'): PdlRestriction
    {
        return PdlRestriction::withoutEvents(fn () => PdlRestriction::create([
            'pdl_id' => $this->pdl->pdl_id,
            'restriction_type' => $type,
            'status' => 'active',
            'start_date' => $start,
            'end_date' => $end,
            'reason' => 'Medical quarantine',
            'imposed_by' => StaffProfile::first()->staff_id,
        ]));
    }

    private function notices()
    {
        return Notification::where('account_id', $this->visitorAccount->account_id)
            ->where('notification_type', 'visit_pdl_available');
    }

    public function test_officer_lifting_a_restriction_notifies_the_visitor(): void
    {
        $restriction = $this->restriction('2026-10-01', '2026-10-20');

        $this->actingAs($this->recordOfficerAccount, 'web')
            ->patch(route('pdl.restrictions.lift', [$this->pdl->pdl_id, $restriction->restriction_id]))
            ->assertRedirect(route('pdl.show', $this->pdl->pdl_id));

        $notice = $this->notices()->sole();
        $this->assertSame('PDL Available for Visits', $notice->title);
        $this->assertStringContainsString($this->pdl->full_name, $notice->message);
        $this->assertStringNotContainsString('quarantine', strtolower($notice->message), 'Restriction details stay with staff.');
        $this->assertSame('pdls', $notice->related_record_type);
        $this->assertSame($this->pdl->pdl_id, $notice->related_record_id);
    }

    public function test_no_notice_while_another_restriction_still_blocks_visits(): void
    {
        $restriction = $this->restriction('2026-10-01', '2026-10-20');
        $this->restriction('2026-10-01', null, 'court_order');

        $this->actingAs($this->recordOfficerAccount, 'web')
            ->patch(route('pdl.restrictions.lift', [$this->pdl->pdl_id, $restriction->restriction_id]));

        $this->assertSame('lifted', $restriction->fresh()->status);
        $this->assertSame(0, $this->notices()->count());
    }

    public function test_unverified_visitors_are_not_notified(): void
    {
        $this->relationship->update(['verification_status' => 'pending']);
        $restriction = $this->restriction('2026-10-01', '2026-10-20');

        $this->actingAs($this->recordOfficerAccount, 'web')
            ->patch(route('pdl.restrictions.lift', [$this->pdl->pdl_id, $restriction->restriction_id]));

        $this->assertSame(0, $this->notices()->count());
    }

    public function test_automatic_lift_notifies_once_even_when_several_restrictions_end_together(): void
    {
        $this->restriction('2026-09-01', '2026-10-06');
        $this->restriction('2026-09-01', '2026-10-05', 'disciplinary');

        $this->artisan('restrictions:lift-ended')->assertSuccessful();

        $this->assertSame(1, $this->notices()->count());

        // Running again lifts nothing and sends nothing more.
        $this->artisan('restrictions:lift-ended')->assertSuccessful();
        $this->assertSame(1, $this->notices()->count());
    }
}
