<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ComplianceRecordController;
use App\Models\Account;
use App\Models\Role;
use App\Models\StaffProfile;
use App\Models\VisitorFlag;
use App\Services\VisitorFlagService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * Phase 4: GET /api/me/compliance-records — the visitor's status and their
 * CONFIRMED violations only, with visitor-safe fields.
 */
class ComplianceRecordApiTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;

    private const URL = '/api/me/compliance-records';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-10-07 10:00:00', 'Asia/Manila'));
        $this->seedPhase1Fixtures();
    }

    private function flag(array $attributes, string $createdAt = '2026-10-01 09:00:00'): VisitorFlag
    {
        $flag = (new VisitorFlag)->forceFill($attributes + [
            'visitor_id' => $this->visitor->visitor_id,
            'flag_type' => 'rule_violation',
            'description' => 'INTERNAL: officer notes about the incident',
            'flagged_by' => $this->staffId($this->frontDeskAccount),
            'created_at' => CarbonImmutable::parse($createdAt, 'Asia/Manila'),
        ]);
        $flag->save();

        return $flag->fresh();
    }

    private function staffId(Account $account): int
    {
        return StaffProfile::where('account_id', $account->account_id)->value('staff_id');
    }

    private function records(): \Illuminate\Testing\TestResponse
    {
        Sanctum::actingAs($this->visitorAccount);

        return $this->getJson(self::URL)->assertOk();
    }

    public function test_a_visitor_with_no_violations_is_clear_with_no_records(): void
    {
        $this->records()->assertExactJson([
            'status' => ['state' => 'clear', 'message' => ComplianceRecordController::CLEAR_MESSAGE, 'until' => null],
            'records' => [],
        ]);
    }

    public function test_only_confirmed_violations_are_listed_with_visitor_safe_fields(): void
    {
        $this->flag(['status' => 'pending_review'], '2026-10-06 09:00:00');
        $this->flag(['status' => 'dismissed'], '2026-10-05 09:00:00');
        $resolved = $this->flag([
            'status' => 'resolved', 'flag_type' => 'disruptive_behavior', 'resolved_at' => '2026-09-20 10:00:00',
            'expires_at' => '2026-10-30 23:59:59', 'visitor_summary' => 'Raised voice at the gate.',
            'action_taken' => 'Escorted out', 'review_note' => 'Checked CCTV',
        ], '2026-09-10 09:00:00');
        $expired = $this->flag(['status' => 'active', 'expires_at' => '2026-10-03 23:59:59'], '2026-09-25 09:00:00');

        $response = $this->records();
        $records = $response->json('records');

        $this->assertCount(2, $records);
        // Newest incident first.
        $this->assertSame([(string) $expired->flag_id, (string) $resolved->flag_id], array_column($records, 'id'));
        $this->assertSame([
            'id' => (string) $resolved->flag_id,
            'type' => 'disruptive_behavior',
            'typeLabel' => 'Disruptive Behavior',
            'summary' => 'Raised voice at the gate.',
            'state' => 'resolved',
            'recordedOn' => '2026-09-10',
            'until' => '2026-10-30',
            'resolvedOn' => '2026-09-20',
        ], $records[1]);
        $this->assertSame('expired', $records[0]['state']);
        $this->assertNull($records[0]['summary']);

        // Nothing internal leaks.
        $body = $response->getContent();
        foreach (['INTERNAL', 'Escorted out', 'Checked CCTV', 'description', 'flagged_by', 'reviewed_by', 'review_note'] as $secret) {
            $this->assertStringNotContainsString($secret, $body);
        }
        $this->assertSame('clear', $response->json('status.state'));
    }

    public function test_an_active_violation_shows_as_a_suspension_with_its_end_date(): void
    {
        $this->flag(['status' => 'active', 'expires_at' => '2026-11-06 23:59:59']);

        $this->records()->assertJsonPath('status.state', 'suspended')
            ->assertJsonPath('status.until', '2026-11-06')
            ->assertJsonPath('status.message', sprintf(ComplianceRecordController::SUSPENDED_UNTIL_MESSAGE, 'Nov 6, 2026'))
            ->assertJsonPath('records.0.state', 'active');
    }

    public function test_an_open_ended_violation_shows_a_suspension_without_an_end_date(): void
    {
        $this->flag(['status' => 'active', 'expires_at' => null]);

        $this->records()->assertJsonPath('status.state', 'suspended')
            ->assertJsonPath('status.until', null)
            ->assertJsonPath('status.message', ComplianceRecordController::SUSPENDED_OPEN_MESSAGE)
            ->assertJsonPath('records.0.until', null);
    }

    public function test_a_hold_shows_only_the_generic_status_and_no_report(): void
    {
        $report = $this->flag(['status' => 'pending_review', 'flag_type' => 'prohibited_item_attempt',
            'flagged_by' => $this->staffId($this->frontDeskAccount)]);
        app(VisitorFlagService::class)->placeHold($report, $this->staffId($this->recordOfficerAccount), 'Items found in the bag at the gate.');

        $response = $this->records()->assertExactJson([
            'status' => ['state' => 'on_hold', 'message' => VisitorFlagService::HOLD_PLACED_NOTICE, 'until' => null],
            'records' => [],
        ]);
        $this->assertStringNotContainsString('Items found', $response->getContent());
        $this->assertStringNotContainsString('Prohibited', $response->getContent());
    }

    public function test_barred_then_clear_after_the_warden_lifts_the_bar_with_history_kept(): void
    {
        foreach (['2026-08-01', '2026-08-15', '2026-09-01'] as $day) {
            $this->flag(['status' => 'resolved', 'resolved_at' => "{$day} 12:00:00"], "{$day} 09:00:00");
        }

        $this->records()->assertJsonPath('status.state', 'barred')
            ->assertJsonPath('status.message', ComplianceRecordController::BARRED_MESSAGE)
            ->assertJsonCount(3, 'records');

        $warden = Account::create([
            'role_id' => Role::where('role_name', 'System Administrator/Warden')->value('role_id'),
            'username' => 'warden', 'email' => 'warden@bjmp.gov.ph',
            'password_hash' => Hash::make('warden-pass-123'), 'status' => 'active',
        ]);
        StaffProfile::create([
            'account_id' => $warden->account_id, 'employee_number' => 'EMP-001',
            'full_name' => 'Ana R. Villareal', 'position' => 'Warden',
        ]);
        app(VisitorFlagService::class)->liftBar($this->visitor->fresh(), $this->staffId($warden), 'Appeal granted by the Warden.');

        $this->records()->assertJsonPath('status.state', 'clear')->assertJsonCount(3, 'records');
    }

    public function test_staff_accounts_get_403_and_guests_get_401(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();

        Sanctum::actingAs($this->recordOfficerAccount);
        $this->getJson(self::URL)->assertForbidden();
    }
}
