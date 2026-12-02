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
 * top 5 PDLs by number of cases with their dorm) and the "Duration"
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

    private function giveCases(Pdl $pdl, int $count, string $status = PdlLegalRecord::PENDING): void
    {
        for ($i = 1; $i <= $count; $i++) {
            PdlLegalRecord::create([
                'pdl_id' => $pdl->pdl_id, 'case_number' => "CR-{$pdl->pdl_id}-{$status}-{$i}",
                'offense_code' => 'theft', 'offense' => 'theft', 'case_status' => $status,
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

    public function test_top_five_pdls_by_cases_with_dorm(): void
    {
        $pdls = [];
        foreach ([1 => 3, 2 => 5, 3 => 1, 4 => 2, 5 => 4, 6 => 2] as $n => $cases) {
            $pdls[$n] = $this->makePdl("PDL-C-00{$n}", "Case Pdl {$n}", "Dorm {$n}");
            $this->giveCases($pdls[$n], $cases);
        }
        $this->giveCases($pdls[2], 1, PdlLegalRecord::DISMISSED); // 6 cases, 5 open
        // Released PDLs are left out even with many cases.
        $this->giveCases($this->makePdl('PDL-C-099', 'Released Pdl', 'Dorm 9', 'released'), 9);

        $top = $this->actingAs($this->admin, 'web')
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertSee('PDLs With the Most Cases')
            ->viewData('mostCasesPdls');

        $this->assertSame(['PDL-C-002', 'PDL-C-005', 'PDL-C-001', 'PDL-C-004', 'PDL-C-006'], array_column($top, 'pdl_number'));
        $this->assertSame([6, 4, 3, 2, 2], array_column($top, 'cases'));
        $this->assertSame(5, $top[0]['open_cases']);
        $this->assertSame('Dorm 2', $top[0]['dorm']);
        $this->assertNotEmpty($top[0]['list_name']);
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
