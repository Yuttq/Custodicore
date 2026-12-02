<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\Role;
use App\Models\StaffProfile;
use App\Models\VisitorFlag;
use App\Models\VisitorRestrictionAction as Action;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * Records Officer "Flag This Visitor": the visitor gets the same "Violation
 * Recorded" notice as a confirmed report (category, optional visitor
 * message, end date — never the internal description), and the form shows
 * the violation count and warns before the flag that triggers the bar.
 *
 * "Now" is Wednesday 2026-10-21 10:00 Asia/Manila.
 */
class DirectFlagNotificationTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;

    private const INTERNAL = 'INTERNAL: CCTV shows the visitor passing a phone to the PDL.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-21 10:00:00', 'Asia/Manila'));
        $this->seedPhase1Fixtures();
        $this->withoutVite();
    }

    private function flagAs(?Account $as = null, array $data = [])
    {
        return $this->actingAs($as ?? $this->recordOfficerAccount, 'web')
            ->post("/visitors/{$this->visitor->visitor_id}/flags", $data + [
                'flag_type' => 'rule_violation',
                'description' => self::INTERNAL,
                'duration' => '30',
            ]);
    }

    private function complianceNotices()
    {
        return Notification::where('account_id', $this->visitorAccount->account_id)
            ->where('notification_type', 'compliance_record')
            ->get();
    }

    /** A confirmed violation already on record (counts toward the bar). */
    private function priorViolation(string $type): void
    {
        (new VisitorFlag)->forceFill([
            'visitor_id' => $this->visitor->visitor_id,
            'flag_type' => $type,
            'description' => 'Earlier violation.',
            'flagged_by' => StaffProfile::where('account_id', $this->recordOfficerAccount->account_id)->value('staff_id'),
            'status' => VisitorFlag::STATUS_RESOLVED,
            'resolved_at' => now()->subDays(5),
            'created_at' => now()->subDays(10),
        ])->save();
    }

    private function records(): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->visitorAccount);

        return $this->getJson('/api/me/compliance-records')->assertOk();
    }

    public function test_a_direct_flag_sends_exactly_one_violation_notice_with_the_visitor_message(): void
    {
        $this->flagAs(data: ['visitor_summary' => 'You passed an item to the PDL during the visit.'])
            ->assertSessionHasNoErrors();

        $notices = $this->complianceNotices();
        $this->assertCount(1, $notices);
        $notice = $notices->sole();
        $this->assertSame('Violation Recorded', $notice->title);
        $this->assertStringContainsString('Rule Violation', $notice->message);
        $this->assertStringContainsString('You passed an item to the PDL during the visit.', $notice->message);
        $this->assertStringContainsString('Nov 20, 2026', $notice->message);
        $this->assertStringNotContainsString('INTERNAL', $notice->message);
        $this->assertStringNotContainsString('CCTV', $notice->message);

        $flag = VisitorFlag::sole();
        $this->assertSame(self::INTERNAL, $flag->description);
        $this->assertSame('You passed an item to the PDL during the visit.', $flag->visitor_summary);
        $this->assertTrue($flag->isActive(), 'Direct flags stay active at once.');

        $response = $this->records()
            ->assertJsonPath('records.0.summary', 'You passed an item to the PDL during the visit.')
            ->assertJsonPath('records.0.typeLabel', 'Rule Violation')
            ->assertJsonPath('records.0.until', '2026-11-20')
            ->assertJsonPath('status.state', 'suspended');
        $this->assertStringNotContainsString('INTERNAL', $response->getContent());
        $this->assertStringNotContainsString('CCTV', $response->getContent());
    }

    public function test_without_a_visitor_message_the_notice_and_record_stay_clean(): void
    {
        $this->flagAs(data: ['visitor_summary' => '   ', 'duration' => 'until_resolved'])->assertSessionHasNoErrors();

        $notice = $this->complianceNotices()->sole();
        $this->assertSame(
            'A violation was recorded on your account: Rule Violation. Visits cannot be booked until the facility resolves it. See Profile › Compliance Record, or contact the facility.',
            $notice->message,
        );
        $this->assertNull(VisitorFlag::sole()->visitor_summary);

        $response = $this->records()->assertJsonPath('records.0.summary', null)->assertJsonPath('records.0.until', null);
        $this->assertStringNotContainsString('INTERNAL', $response->getContent());
    }

    public function test_the_visitor_message_is_limited_to_500_characters(): void
    {
        $this->flagAs(data: ['visitor_summary' => str_repeat('a', 501)])->assertSessionHasErrors('visitor_summary');

        $this->assertSame(0, VisitorFlag::count());
        $this->assertCount(0, $this->complianceNotices());
    }

    public function test_the_form_shows_the_count_and_warns_only_before_the_flag_that_bars(): void
    {
        $page = fn () => $this->actingAs($this->recordOfficerAccount, 'web')
            ->get("/visitors/{$this->visitor->visitor_id}")->assertOk();

        $page()->assertSee('Violations counted:')->assertSee('0 of 3')
            ->assertDontSee('data-flag-bar-warning', false)
            ->assertSee('What happened (internal — the visitor does not see this)')
            ->assertSee('Message to the visitor (optional)');

        $this->priorViolation('other');
        $page()->assertSee('1 of 3')->assertDontSee('data-flag-bar-warning', false)->assertDontSee('PERMANENTLY BARRED');

        $this->priorViolation('denied_visit');
        $page()->assertSee('2 of 3')
            ->assertSee('data-flag-bar-warning', false)
            ->assertSee('PERMANENTLY BARRED')
            ->assertSee('Flag and permanently bar');

        // The flag that reaches the bar: the notice uses the limit wording.
        $this->flagAs()->assertSessionHasNoErrors();
        $this->assertTrue($this->visitor->fresh()->isBarredFromVisitation());
        $this->assertStringContainsString('reached the limit of violations', $this->complianceNotices()->sole()->message);

        $page()->assertSee('3 of 3')->assertSee('already permanently barred')->assertDontSee('data-flag-bar-warning', false);
    }

    public function test_role_duplicate_audit_and_history_safeguards_are_unchanged(): void
    {
        // Front Desk and the Warden cannot flag directly.
        $warden = Account::create([
            'role_id' => Role::where('role_name', 'System Administrator/Warden')->value('role_id'),
            'username' => 'warden', 'email' => 'warden@bjmp.gov.ph',
            'password_hash' => Hash::make('warden-pass-123'), 'status' => 'active',
        ]);
        $this->flagAs($this->frontDeskAccount)->assertForbidden();
        $this->flagAs($warden)->assertForbidden();
        $this->assertSame(0, VisitorFlag::count());
        $this->assertCount(0, $this->complianceNotices());

        // Records Officer: flagged, audited, one history row.
        $this->flagAs()->assertSessionHasNoErrors();
        $flag = VisitorFlag::sole();
        $this->assertTrue(AuditLog::where('record_type', 'visitor_flags')->where('record_id', $flag->flag_id)->exists());
        $action = Action::where('flag_id', $flag->flag_id)->sole();
        $this->assertSame(Action::CONFIRMED, $action->action);

        // A second active flag of the same type is refused: no new flag, no new notice.
        $this->flagAs()->assertSessionHasErrors('flag_type');
        $this->assertSame(1, VisitorFlag::count());
        $this->assertCount(1, $this->complianceNotices());

        // History stays append-only.
        $this->expectException(\LogicException::class);
        $action->update(['reason' => 'changed']);
    }
}
