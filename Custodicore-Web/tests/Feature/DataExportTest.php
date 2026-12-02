<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Pdl;
use App\Models\PdlLegalRecord;
use App\Models\StaffProfile;
use App\Models\VisitRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * Record Officer "Export Data": PDL records, legal cases and visits as CSV
 * files for analytics, with filters, audit logging and formula-safe cells.
 */
class DataExportTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPhase1Fixtures();
        $this->withoutVite();
        $this->actingAs($this->recordOfficerAccount, 'web');
    }

    /** @return list<list<string>> rows of the downloaded CSV, header first */
    private function csv(\Illuminate\Testing\TestResponse $response): array
    {
        $response->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $text = $response->streamedContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $text, 'UTF-8 BOM so Excel shows accents.');

        $lines = preg_split('/\r?\n/', trim(substr($text, 3)));

        return array_map('str_getcsv', $lines);
    }

    private function secondPdl(array $overrides = []): Pdl
    {
        return Pdl::create(array_merge([
            'pdl_number' => 'PDL-TEST-002',
            'first_name' => 'Pedro',
            'last_name' => 'Reyes',
            'date_of_birth' => '1985-03-03',
            'gender' => 'male',
            'classification' => 'drug_related',
            'admission_date' => '2025-01-01',
            'custody_status' => 'released',
            'registered_by' => StaffProfile::first()->staff_id,
        ], $overrides));
    }

    public function test_the_page_lists_the_three_exports(): void
    {
        $this->get(route('exports.index'))
            ->assertOk()
            ->assertSee('PDL Records')
            ->assertSee('Legal Cases')
            ->assertSee('Visits')
            ->assertSee(route('exports.pdls'), false)
            ->assertSee(route('exports.cases'), false)
            ->assertSee(route('exports.visits'), false);
    }

    public function test_export_data_is_opened_from_activity_history_not_the_sidebar(): void
    {
        $this->get(route('activity-log.index'))
            ->assertOk()
            ->assertSee('<a class="btn btn-outline-neutral" href="' . route('exports.index') . '">Export Data</a>', false);

        // Sidebar: no Export Data link; Activity History stays highlighted on the export page.
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Export Data');
        $this->get(route('exports.index'))
            ->assertOk()
            ->assertSee('← Back to Activity History')
            ->assertSee('<a href="' . route('activity-log.index') . '" class="active">', false);
    }

    public function test_pdl_export_has_one_row_per_pdl_and_follows_the_filters(): void
    {
        $this->secondPdl();
        PdlLegalRecord::create(['pdl_id' => $this->pdl->pdl_id, 'case_number' => 'CR-1', 'offense_code' => 'other', 'offense' => 'Theft', 'case_status' => 'Pending trial', 'recorded_by' => StaffProfile::first()->staff_id]);

        $all = $this->csv($this->get(route('exports.pdls')));
        $this->assertSame('PDL Number', $all[0][0]);
        $this->assertCount(3, $all, 'Header + 2 PDLs');

        $active = $this->csv($this->get(route('exports.pdls', ['status' => 'active'])));
        $this->assertCount(2, $active);
        $row = array_combine($active[0], $active[1]);
        $this->assertSame('PDL-TEST-001', $row['PDL Number']);
        $this->assertSame('In custody', $row['Custody Status']);
        $this->assertSame('1', $row['Cases']);
        $this->assertSame('Theft', $row['Offenses']);
        $this->assertSame('1990-01-01', $row['Date of Birth']);
    }

    public function test_case_export_filters_by_status_and_drug_type(): void
    {
        $other = $this->secondPdl(['custody_status' => 'active']);
        PdlLegalRecord::create(['pdl_id' => $this->pdl->pdl_id, 'case_number' => 'CR-1', 'offense_code' => 'other', 'offense' => 'Theft', 'case_status' => 'Pending trial', 'recorded_by' => StaffProfile::first()->staff_id]);
        PdlLegalRecord::create(['pdl_id' => $other->pdl_id, 'case_number' => 'CR-2', 'offense_code' => 'ra9165_possession', 'offense' => 'Possession of dangerous drugs (Sec. 11)', 'case_status' => 'Dismissed', 'recorded_by' => StaffProfile::first()->staff_id]);

        $all = $this->csv($this->get(route('exports.cases')));
        $this->assertCount(3, $all);

        $drug = $this->csv($this->get(route('exports.cases', ['kind' => 'drug'])));
        $this->assertCount(2, $drug);
        $row = array_combine($drug[0], $drug[1]);
        $this->assertSame('CR-2', $row['Case Number']);
        $this->assertSame('Yes', $row['Drug-related']);

        $open = $this->csv($this->get(route('exports.cases', ['case_status' => 'open'])));
        $this->assertCount(2, $open);
        $this->assertSame('CR-1', array_combine($open[0], $open[1])['Case Number']);
    }

    public function test_visit_export_covers_the_date_range(): void
    {
        VisitRequest::create([
            'visitor_id' => $this->visitor->visitor_id,
            'pdl_id' => $this->pdl->pdl_id,
            'relationship_id' => $this->relationship->relationship_id,
            'schedule_id' => $this->schedule->schedule_id,
            'status' => 'confirmed',
        ]);
        $date = $this->schedule->schedule_date->toDateString();

        $rows = $this->csv($this->get(route('exports.visits', ['from' => $date, 'to' => $date])));
        $this->assertCount(2, $rows);
        $row = array_combine($rows[0], $rows[1]);
        $this->assertSame($date, $row['Visit Date']);
        $this->assertSame('Confirmed', $row['Status']);
        $this->assertSame('PDL-TEST-001', $row['PDL Number']);
        $this->assertSame('09:00', $row['Session Start']);

        $before = \Carbon\CarbonImmutable::parse($date)->subDay()->toDateString();
        $this->assertCount(1, $this->csv($this->get(route('exports.visits', ['from' => $before, 'to' => $before]))), 'Header only');
        $this->assertCount(1, $this->csv($this->get(route('exports.visits', ['from' => $date, 'to' => $date, 'visit_status' => 'cancelled']))));
    }

    public function test_visit_dates_are_checked(): void
    {
        $this->from(route('exports.index'))->get(route('exports.visits'))->assertSessionHasErrors(['from', 'to']);
        $this->get(route('exports.visits', ['from' => '2026-05-02', 'to' => '2026-05-01']))->assertSessionHasErrors('to');
        $this->get(route('exports.visits', ['from' => '2025-01-01', 'to' => '2026-06-01']))->assertSessionHasErrors('to');
    }

    public function test_text_that_looks_like_a_formula_is_kept_as_plain_text(): void
    {
        $this->pdl->update(['alias' => '=HYPERLINK("http://evil.test","x")']);

        $rows = $this->csv($this->get(route('exports.pdls')));
        $row = array_combine($rows[0], $rows[1]);
        $this->assertSame('\'=HYPERLINK("http://evil.test","x")', $row['Alias']);
    }

    public function test_each_export_is_recorded_in_the_audit_log(): void
    {
        $this->get(route('exports.pdls', ['status' => 'active']))->streamedContent();

        $log = AuditLog::where('record_type', 'data_exports')->sole();
        $this->assertSame($this->recordOfficerAccount->account_id, $log->account_id);
        $this->assertSame('Exported PDL records to CSV (1 rows; In custody)', $log->description);
    }

    public function test_other_roles_cannot_export(): void
    {
        $this->actingAs($this->frontDeskAccount, 'web');

        $this->get(route('exports.pdls'))->assertForbidden();
        $this->get(route('exports.index'))->assertForbidden();
    }
}
