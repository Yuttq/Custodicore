<?php

namespace Tests\Feature;

use App\Http\Controllers\Admin\CheckinController;
use App\Models\Account;
use App\Models\Pdl;
use App\Models\PdlLegalRecord;
use App\Models\QrCode;
use App\Models\Role;
use App\Models\VisitCheckin;
use App\Models\VisitRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * Admin dashboard charts (Most Visited PDLs as a top 5 bar chart, the rest under View all;
 * top 5 offenses by number of cases, with the PDLs' names and dorms) and the "Duration"
 * column of the admin Visit Log.
 */
class AdminDashboardChartsAndStayTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;

    private Account $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPhase1Fixtures();
        $this->withoutVite();
        $this->travelTo(Carbon::parse('2026-10-19 15:00'));

        $this->admin = Account::create([
            'role_id' => Role::where('role_name', 'System Administrator/Warden')->value('role_id'),
            'username' => 'warden',
            'email' => 'warden@bjmp.gov.ph',
            'password_hash' => Hash::make('password'),
            'status' => 'active',
        ]);
    }

    private function makePdl(string $number, string $name, ?string $dorm, string $status = 'active'): Pdl
    {
        return Pdl::create([
            'pdl_number' => $number,
            'full_name' => $name,
            'date_of_birth' => '1990-01-01',
            'gender' => 'male',
            'classification' => 'non_drug_related',
            'cell_block' => $dorm,
            'admission_date' => '2024-01-01',
            'custody_status' => $status,
            'registered_by' => $this->pdl->registered_by,
        ]);
    }

    private function giveCases(Pdl $pdl, int $count, string $status = PdlLegalRecord::PENDING, string $code = 'theft', ?string $text = null): void
    {
        for ($i = 1; $i <= $count; $i++) {
            PdlLegalRecord::create([
                'pdl_id' => $pdl->pdl_id, 'case_number' => "CR-{$pdl->pdl_id}-{$status}-{$code}-" . md5((string) $text) . "-{$i}",
                'offense_code' => $code, 'offense' => $text ?? $code, 'case_status' => $status,
                'recorded_by' => $pdl->registered_by,
            ]);
        }
    }

    private function gateEntry(string $checkIn, ?string $checkOut, string $status): VisitCheckin
    {
        $visit = VisitRequest::create([
            'visitor_id' => $this->visitor->visitor_id,
            'pdl_id' => $this->pdl->pdl_id,
            'relationship_id' => $this->relationship->relationship_id,
            'schedule_id' => $this->schedule->schedule_id,
            'status' => $checkOut ? 'completed' : 'confirmed',
        ]);
        $qr = QrCode::create([
            'visit_request_id' => $visit->visit_request_id,
            'qr_token' => Str::random(64),
            'generated_at' => $checkIn,
            'status' => 'used',
        ]);

        return VisitCheckin::create([
            'visit_request_id' => $visit->visit_request_id,
            'qr_code_id' => $qr->qr_code_id,
            'id_surrendered_type' => 'national_id',
            'id_surrender_time' => $checkIn,
            'check_in_time' => $checkIn,
            'check_in_officer_id' => $this->frontDeskAccount->staffProfile->staff_id,
            'check_out_time' => $checkOut,
            'check_out_officer_id' => $checkOut ? $this->frontDeskAccount->staffProfile->staff_id : null,
            'id_returned_time' => $checkOut,
            'verification_method' => 'qr_scan',
            'status' => $status,
        ]);
    }

    public function test_top_five_offenses_with_pdl_names_and_dorms(): void
    {
        $a = $this->makePdl('PDL-C-001', 'Case Pdl A', 'Dorm 1');
        $b = $this->makePdl('PDL-C-002', 'Case Pdl B', 'Dorm 2');
        $c = $this->makePdl('PDL-C-003', 'Case Pdl C', '');

        $this->giveCases($a, 2, PdlLegalRecord::PENDING, 'theft');
        $this->giveCases($b, 1, PdlLegalRecord::DISMISSED, 'theft');     // any status counts
        $this->giveCases($b, 3, PdlLegalRecord::PENDING, 'murder');
        $this->giveCases($a, 1, PdlLegalRecord::PENDING, 'robbery');
        $this->giveCases($c, 1, PdlLegalRecord::PENDING, 'other', 'Arson');
        $this->giveCases($a, 1, PdlLegalRecord::PENDING, 'other', ' arson ');  // same typed-in offense
        $this->giveCases($c, 1, PdlLegalRecord::PENDING, 'estafa');
        $this->giveCases($c, 1, PdlLegalRecord::PENDING, 'homicide');        // 6th offense: left out (ties go A to Z)
        // Released PDLs are left out even with many cases.
        $this->giveCases($this->makePdl('PDL-C-099', 'Released Pdl', 'Dorm 9', 'released'), 9, PdlLegalRecord::PENDING, 'rape');

        $top = $this->actingAs($this->admin, 'web')
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('Most Common Offenses')
            ->viewData('mostCaseOffenses');

        $this->assertSame(['Murder', 'Theft', 'Arson', 'Estafa / swindling', 'Homicide'], array_column($top, 'offense'));
        $this->assertSame([3, 3, 2, 1, 1], array_column($top, 'cases'));

        // Theft: both PDLs, each with their dorm and own case count.
        $this->assertSame(['PDL-C-001', 'PDL-C-002'], array_column($top[1]['pdls'], 'pdl_number'));
        $this->assertSame(['Dorm 1', 'Dorm 2'], array_column($top[1]['pdls'], 'dorm'));
        $this->assertSame([2, 1], array_column($top[1]['pdls'], 'cases'));
        $this->assertNotEmpty($top[1]['pdls'][0]['list_name']);

        // A PDL with no dorm on file.
        $this->assertSame('No dorm assigned', $top[3]['pdls'][0]['dorm']);
    }

    public function test_most_visited_charts_only_the_top_five(): void
    {
        for ($n = 1; $n <= 7; $n++) {
            $pdl = $this->makePdl("PDL-V-00{$n}", "Visited Pdl {$n}", 'Dorm 1');
            for ($v = 0; $v < $n; $v++) {
                VisitRequest::create([
                    'visitor_id' => $this->visitor->visitor_id,
                    'pdl_id' => $pdl->pdl_id,
                    'relationship_id' => $this->relationship->relationship_id,
                    'schedule_id' => $this->schedule->schedule_id,
                    'status' => 'completed',
                    'assigned_at' => now(),
                ]);
            }
        }

        $visited = $this->actingAs($this->admin, 'web')
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('id="mostVisitedChart"', false)
            ->viewData('mostVisitedPdls');

        $this->assertCount(5, $visited);
        $this->assertSame([7, 6, 5, 4, 3], array_column($visited, 'visits_this_month'));
        $this->assertSame('PDL-V-007', $visited[0]['pdl_number']);
    }

    public function test_stay_label_formats_hours_and_minutes(): void
    {
        $in = Carbon::parse('2026-10-19 09:05');
        $this->assertSame('1 hr 35 min', CheckinController::stayLabel($in, Carbon::parse('2026-10-19 10:40'), false));
        $this->assertSame('2 hrs', CheckinController::stayLabel($in, Carbon::parse('2026-10-19 11:05'), false));
        $this->assertSame('45 min', CheckinController::stayLabel($in, Carbon::parse('2026-10-19 09:50'), false));
        $this->assertSame('0 min', CheckinController::stayLabel($in, $in, false));
        // Still inside: time so far (now is 15:00).
        $this->assertSame('5 hrs 55 min so far', CheckinController::stayLabel($in, null, true));
        // Exit not recorded: unknown.
        $this->assertNull(CheckinController::stayLabel($in, null, false));
    }

    public function test_visit_log_shows_time_inside(): void
    {
        $this->gateEntry('2026-10-19 09:05', '2026-10-19 11:20', 'checked_out');
        $this->gateEntry('2026-10-19 13:30', null, 'checked_in');

        $this->actingAs($this->admin, 'web')
            ->get(route('admin.checkins.index'))
            ->assertOk()
            ->assertSee('Duration')
            ->assertSee('2 hrs 15 min')
            ->assertSee('1 hr 30 min so far');

        $this->actingAs($this->admin, 'web')
            ->get(route('admin.checkins.export'))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
    }
}
