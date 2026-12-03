<?php

namespace Tests\Feature;

use App\Models\CellBlock;
use App\Models\Pdl;
use App\Models\PdlLegalRecord;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesTestImages;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * Register PDL "+ Add another case": extra cases are saved as more legal
 * records with the same checks as the first, and any drug case makes the
 * PDL drug-related.
 */
class PdlRegisterMultipleCasesTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;
    use MakesTestImages;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedPhase1Fixtures();
        $this->withoutVite();
        Storage::fake('local');
        $this->actingAs($this->recordOfficerAccount, 'web');
        CellBlock::create(['name' => 'Dorm 1', 'capacity' => 10, 'designation' => 'any']);
    }

    private function registration(array $overrides = []): array
    {
        return array_merge([
            'first_name' => 'Juan',
            'middle_name' => 'Santos',
            'last_name' => 'Dela Cruz',
            'date_of_birth' => '1991-05-05',
            'gender' => 'male',
            'admission_date' => now()->subMonth()->toDateString(),
            'cell_block' => 'Dorm 1',
            'photo' => $this->fakePhoto(),
            'case_number' => 'CR-2026-0001',
            'offense_code' => 'other',
            'offense_other' => 'Theft of a motorcycle',
        ], $overrides);
    }

    private function newestPdl(): Pdl
    {
        return Pdl::orderByDesc('pdl_id')->firstOrFail();
    }

    public function test_one_case_still_works_as_before(): void
    {
        $this->post('/pdls', $this->registration())->assertSessionHasNoErrors();

        $pdl = $this->newestPdl();
        $this->assertSame(1, $pdl->legalRecords()->count());
        $this->assertSame('non_drug_related', $pdl->classification);
    }

    public function test_extra_cases_are_saved_and_a_drug_case_makes_the_pdl_drug_related(): void
    {
        $this->post('/pdls', $this->registration([
            'extra_cases' => [
                0 => ['case_number' => 'cr-2026-0002', 'offense_code' => 'ra9165_possession', 'court' => 'RTC Branch 12',
                    'next_hearing_at' => now()->addWeek()->format('Y-m-d\TH:i')],
                3 => ['case_number' => 'CR-2020-0009', 'offense_code' => 'other', 'offense_other' => 'Estafa',
                    'case_status' => PdlLegalRecord::CONVICTED, 'convicted_on' => '2024-02-01', 'sentence_years' => '2'],
            ],
        ]))->assertSessionHasNoErrors();

        $pdl = $this->newestPdl();
        $records = $pdl->legalRecords()->orderBy('legal_record_id')->get();

        $this->assertSame(['CR-2026-0001', 'CR-2026-0002', 'CR-2020-0009'], $records->pluck('case_number')->all());
        $this->assertSame('drug_related', $pdl->classification);
        $this->assertSame(PdlLegalRecord::PENDING, $records[1]->case_status);
        $this->assertSame(1, $records[1]->hearings()->count());
        $this->assertSame(PdlLegalRecord::CONVICTED, $records[2]->case_status);
        $this->assertSame(2, $records[2]->sentence_years);
        $this->assertSame('Estafa', $records[2]->offense);
    }

    public function test_errors_name_the_case_and_nothing_is_saved(): void
    {
        $before = Pdl::count();
        $this->post('/pdls', $this->registration([
            'extra_cases' => [
                0 => ['case_number' => '', 'offense_code' => 'other', 'offense_other' => 'Estafa'],
                1 => ['case_number' => 'CR-2026-0003', 'offense_code' => 'other', 'offense_other' => 'Estafa',
                    'case_status' => PdlLegalRecord::CONVICTED],
            ],
        ]))->assertSessionHasErrors([
            'extra_cases.0.case_number' => 'Case 2: Enter the case number.',
            'extra_cases.1.convicted_on' => 'Case 3: Enter the date of conviction.',
        ]);

        $this->assertSame($before, Pdl::count());
    }

    public function test_the_same_case_number_cannot_be_entered_twice(): void
    {
        $before = Pdl::count();
        $this->post('/pdls', $this->registration([
            'extra_cases' => [
                0 => ['case_number' => 'cr-2026-0001', 'offense_code' => 'other', 'offense_other' => 'Estafa'],
            ],
        ]))->assertSessionHasErrors([
            'extra_cases.0.case_number' => 'Case 2: Case number CR-2026-0001 is already entered as case 1.',
        ]);

        $this->assertSame($before, Pdl::count());
    }

    public function test_an_extra_case_cannot_be_acquitted_or_dismissed(): void
    {
        foreach (PdlLegalRecord::CLOSED_STATUSES as $status) {
            $this->post('/pdls', $this->registration([
                'extra_cases' => [0 => ['case_number' => 'CR-2026-0002', 'offense_code' => 'other', 'offense_other' => 'Estafa', 'case_status' => $status]],
            ]))->assertSessionHasErrors('extra_cases.0.case_status');
        }
    }

    public function test_profile_and_extra_case_errors_show_together(): void
    {
        $this->post('/pdls', $this->registration([
            'first_name' => '',
            'extra_cases' => [0 => ['case_number' => 'CR-2026-0002', 'offense_code' => '']],
        ]))->assertSessionHasErrors(['first_name', 'extra_cases.0.offense_code']);
    }

    public function test_too_many_cases_are_refused(): void
    {
        $before = Pdl::count();
        $extra = [];
        for ($i = 0; $i <= \App\Http\Controllers\PdlController::MAX_EXTRA_CASES; $i++) {
            $extra[] = ['case_number' => 'CR-X-' . $i, 'offense_code' => 'other', 'offense_other' => 'Estafa'];
        }

        $this->post('/pdls', $this->registration(['extra_cases' => $extra]))->assertSessionHasErrors('extra_cases');
        $this->assertSame($before, Pdl::count());
    }

    public function test_the_form_shows_the_add_another_case_button(): void
    {
        $this->get('/pdls/create')
            ->assertOk()
            ->assertSee('+ Add another case')
            ->assertSee('extra_cases[__INDEX__][case_number]', false);
    }
}
