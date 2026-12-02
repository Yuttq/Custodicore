<?php

namespace Tests\Feature;

use App\Models\CellBlock;
use App\Models\Pdl;
use App\Services\RelationshipCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\MakesTestImages;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * The PDL's family background (parents, birthplace, civil status, spouse),
 * recorded at registration or in Edit Profile, and used to check visitors'
 * relationship claims (RelationshipCheck).
 */
class PdlFamilyBackgroundTest extends TestCase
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
            'first_name' => 'Juan', 'middle_name' => 'Santos', 'last_name' => 'Dela Cruz',
            'date_of_birth' => '1991-05-05', 'gender' => 'male',
            'admission_date' => now()->subMonth()->toDateString(), 'cell_block' => 'Dorm 1',
            'photo' => $this->fakePhoto(),
            'case_number' => 'CR-2026-0001', 'offense_code' => 'other', 'offense_other' => 'Theft of a motorcycle',
        ], $overrides);
    }

    public function test_registration_saves_the_family_background_cleaned_up(): void
    {
        $this->get(route('pdl.create'))->assertOk()
            ->assertSee('Family Background')
            ->assertSee('name="father_last_name"', false)
            ->assertSee('name="father_suffix"', false)
            ->assertSee('name="mother_last_name"', false)
            ->assertDontSee('name="mother_suffix"', false)
            ->assertSee('name="spouse_first_name"', false);

        $this->post('/pdls', $this->registration([
            'father_first_name' => 'PEDRO', 'father_last_name' => 'dela cruz', 'father_suffix' => 'Sr.',
            'mother_first_name' => '  Rosa ', 'mother_middle_name' => 'Reyes', 'mother_last_name' => 'Santos',
            'place_of_birth' => 'Quezon City, Metro Manila', 'civil_status' => 'married',
            'spouse_first_name' => 'Ana', 'spouse_last_name' => 'Lopez',
        ]))->assertSessionHasNoErrors();

        $pdl = Pdl::where('full_name', 'Juan Santos Dela Cruz')->sole();
        $this->assertSame('Pedro', $pdl->father_first_name);
        $this->assertSame('Dela Cruz', $pdl->father_last_name);
        $this->assertSame('Pedro Dela Cruz Sr.', $pdl->father_name, 'The full name is composed from the parts.');
        $this->assertSame('Rosa Reyes Santos', $pdl->mother_maiden_name);
        $this->assertSame('Quezon City, Metro Manila', $pdl->place_of_birth);
        $this->assertSame('married', $pdl->civil_status);
        $this->assertSame('Ana Lopez', $pdl->spouse_name);

        $this->get(route('pdl.show', $pdl->pdl_id))->assertOk()
            ->assertSee('Santos, Rosa Reyes')->assertSee('Married')->assertSee('Lopez, Ana')
            ->assertSee('Dela Cruz, Pedro Sr.');
    }

    public function test_it_is_optional_and_checked(): void
    {
        $this->post('/pdls', $this->registration())->assertSessionHasNoErrors();
        $this->assertNull(Pdl::where('full_name', 'Juan Santos Dela Cruz')->sole()->mother_maiden_name);

        $this->post('/pdls', $this->registration([
            'first_name' => 'Pedro', 'case_number' => 'CR-2026-0002',
            'father_first_name' => 'P3dro', 'father_last_name' => 'Cruz', 'civil_status' => 'complicated',
        ]))->assertSessionHasErrors(['father_first_name', 'civil_status']);

        // A name in parts needs both the first and the last name.
        $this->post('/pdls', $this->registration([
            'first_name' => 'Pedro', 'case_number' => 'CR-2026-0002',
            'mother_first_name' => 'Rosa', 'spouse_suffix' => 'Jr.',
        ]))->assertSessionHasErrors(['mother_last_name', 'spouse_first_name', 'spouse_last_name']);
    }

    public function test_edit_profile_updates_it(): void
    {
        $this->put(route('pdl.update', $this->pdl->pdl_id), [
            'first_name' => 'Example', 'last_name' => 'PDL', 'date_of_birth' => '1990-01-01', 'gender' => 'male',
            'admission_date' => '2024-01-01', 'cell_block' => 'Dorm 1', 'custody_status' => 'active',
            'current_password' => 'password',
            'mother_first_name' => 'Maria', 'mother_last_name' => 'Dela Cruz', 'civil_status' => 'single',
        ])->assertSessionHasNoErrors();

        $this->pdl->refresh();
        $this->assertSame('Maria Dela Cruz', $this->pdl->mother_maiden_name);
        $this->assertSame('single', $this->pdl->civil_status);

        // Clearing every part clears the full name.
        $this->put(route('pdl.update', $this->pdl->pdl_id), [
            'first_name' => 'Example', 'last_name' => 'PDL', 'date_of_birth' => '1990-01-01', 'gender' => 'male',
            'admission_date' => '2024-01-01', 'cell_block' => 'Dorm 1', 'custody_status' => 'active',
            'current_password' => 'password', 'mother_first_name' => '', 'mother_last_name' => '',
        ])->assertSessionHasNoErrors();
        $this->assertNull($this->pdl->fresh()->mother_maiden_name);
    }

    // ------------------------------------------------- checked on claims

    public function test_a_parent_claim_is_compared_with_the_recorded_parent(): void
    {
        // A married woman carries her maiden surname as her middle name.
        $this->visitor->update(['full_name' => 'Maria Dela Cruz Santos', 'date_of_birth' => '1960-01-01', 'gender' => 'female']);

        $this->pdl->update(['mother_first_name' => 'Maria', 'mother_middle_name' => 'Reyes', 'mother_last_name' => 'Dela Cruz']);
        $match = RelationshipCheck::for($this->visitor, $this->pdl, 'parent');
        $this->assertSame([], $match['warnings']);
        $this->assertStringContainsString('"Dela Cruz, Maria Reyes" as the mother, which matches', $match['matches'][0]);

        $this->pdl->update(['mother_first_name' => 'Lourdes', 'mother_middle_name' => null, 'mother_last_name' => 'Garcia']);
        $other = RelationshipCheck::for($this->visitor, $this->pdl, 'parent');
        $this->assertSame([], $other['matches']);
        $this->assertStringContainsString('"Garcia, Lourdes" as the mother, not "Maria Dela Cruz Santos"', $other['warnings'][0]);

        // Nothing recorded: nothing to compare.
        $this->pdl->update(['mother_first_name' => null, 'mother_last_name' => null]);
        $this->assertSame([], RelationshipCheck::for($this->visitor, $this->pdl, 'parent')['warnings']);
    }

    public function test_spouse_and_live_in_partner_claims_use_the_civil_status(): void
    {
        $this->pdl->update(['civil_status' => 'married', 'spouse_first_name' => 'Maria', 'spouse_middle_name' => 'D.', 'spouse_last_name' => 'Santos']);
        $spouse = RelationshipCheck::for($this->visitor, $this->pdl, 'spouse');
        $this->assertSame([], $spouse['warnings']);
        $this->assertCount(1, $spouse['matches']);

        $partner = RelationshipCheck::for($this->visitor, $this->pdl, 'live_in_partner');
        $this->assertStringContainsString('recorded as married to "Santos, Maria D."', $partner['warnings'][0]);

        $this->pdl->update(['civil_status' => 'single', 'spouse_first_name' => null, 'spouse_middle_name' => null, 'spouse_last_name' => null]);
        $this->assertStringContainsString('recorded as single, not married', RelationshipCheck::for($this->visitor, $this->pdl, 'spouse')['warnings'][0]);
        $this->assertSame([], RelationshipCheck::for($this->visitor, $this->pdl, 'live_in_partner')['warnings']);
    }

    public function test_the_compare_panel_shows_the_recorded_family(): void
    {
        $this->pdl->update(['father_first_name' => 'Jose', 'father_last_name' => 'Example', 'mother_first_name' => 'Lourdes', 'mother_last_name' => 'Garcia', 'place_of_birth' => 'Cebu City']);
        $this->relationship->update(['relationship_type' => 'sibling']);

        $this->get(route('visitor.show', $this->visitor->visitor_id))->assertOk()
            ->assertSee('Example, Jose')->assertSee('Garcia, Lourdes')->assertSee('Cebu City')
            ->assertSee('recorded parents: father &quot;Example, Jose&quot; and mother &quot;Garcia, Lourdes&quot;', false);
    }

    public function test_name_matching(): void
    {
        $this->assertSame('match', RelationshipCheck::nameMatch('Rosa Reyes Santos', 'ROSA santos'));
        $this->assertSame('match', RelationshipCheck::nameMatch('José Rizal Jr.', 'Jose Rizal'));
        $this->assertSame('partial', RelationshipCheck::nameMatch('Rosa Reyes', 'Ana Reyes'));
        $this->assertSame('none', RelationshipCheck::nameMatch('Rosa Reyes', 'Ana Lopez'));
    }
}
