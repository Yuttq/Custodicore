<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\RelationshipDocument;
use App\Models\VisitorId;
use App\Models\VisitorProfile;
use App\Services\RelationshipCheck;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SeedsVisitAssignmentFixtures;
use Tests\TestCase;

/**
 * Helping the Record Officer judge relationship documents:
 *   - "Compare the documents with the records": visitor and PDL side by
 *     side, what the documents should show, and birthday warnings;
 *   - a warning when the exact same file was uploaded elsewhere.
 */
class RelationshipDocumentChecksTest extends TestCase
{
    use RefreshDatabase;
    use SeedsVisitAssignmentFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seedPhase1Fixtures();
        $this->withoutVite();
        $this->actingAs($this->recordOfficerAccount, 'web');
    }

    private function upload(VisitorProfile $visitor, string $key, string $contents, ?int $relationshipId = null): RelationshipDocument
    {
        $path = 'relationship-documents/' . uniqid() . '.png';
        Storage::disk('local')->put($path, $contents);

        return RelationshipDocument::create([
            'visitor_id' => $visitor->visitor_id, 'relationship_id' => $relationshipId, 'requirement_key' => $key,
            'file_path' => $path, 'original_name' => "{$key}.png", 'status' => 'pending', 'uploaded_at' => now(),
        ]);
    }

    private function otherVisitor(string $name, string $status = 'pending'): VisitorProfile
    {
        $account = Account::create([
            'role_id' => $this->visitorRole->role_id,
            'username' => str_replace(' ', '.', strtolower($name)),
            'email' => str_replace(' ', '.', strtolower($name)) . '@example.com',
            'password_hash' => Hash::make('password'),
            'status' => 'active',
        ]);

        return VisitorProfile::create([
            'account_id' => $account->account_id, 'full_name' => $name, 'date_of_birth' => '1960-06-01',
            'gender' => 'female', 'contact_number' => '09170000000', 'verification_status' => $status,
        ]);
    }

    // ------------------------------------------------------- compare panel

    public function test_the_visitor_page_compares_the_documents_with_both_records(): void
    {
        $this->relationship->update(['relationship_type' => 'parent']);

        $this->get(route('visitor.show', $this->visitor->visitor_id))->assertOk()
            ->assertSee('Compare the documents with the records')
            ->assertSee('PDL-TEST-001')
            ->assertSee('Jan 1, 1990')
            ->assertSee('Mar 14, 1985')
            ->assertSee('PDL&#039;s birth certificate is for &quot;Example PDL&quot;, born Jan 1, 1990.', false)
            ->assertSee('It lists &quot;Maria D. Santos&quot; as the mother.', false)
            // Born 1985, the PDL 1990: too close to be the PDL's parent.
            ->assertSee('The visitor is only 4 years older than the PDL.');
    }

    public function test_birthday_warnings_for_parent_and_child(): void
    {
        $this->visitor->update(['date_of_birth' => '1995-01-01']); // younger than the PDL (1990)

        $parent = RelationshipCheck::for($this->visitor, $this->pdl, 'parent');
        $this->assertStringContainsString('not older than the PDL', $parent['warnings'][0]);

        $child = RelationshipCheck::for($this->visitor, $this->pdl, 'child');
        $this->assertSame(['The PDL is only 5 years older than the visitor. Check both birthdays before approving as child.'], $child['warnings']);

        $this->visitor->update(['date_of_birth' => '2015-01-01']);
        $this->assertSame([], RelationshipCheck::for($this->visitor, $this->pdl, 'child')['warnings']);
        $this->assertSame([], RelationshipCheck::for($this->visitor, $this->pdl, 'spouse')['warnings'], 'Only parent and child are checked.');
    }

    public function test_live_in_partner_asks_for_the_childs_certificate_only_with_children(): void
    {
        $without = RelationshipCheck::for($this->visitor, $this->pdl, 'live_in_partner', false)['checks'];
        $with = RelationshipCheck::for($this->visitor, $this->pdl, 'live_in_partner', true)['checks'];

        $this->assertCount(count($without) + 1, $with);
        $this->assertStringContainsString("Child's birth certificate lists both", implode("\n", $with));
    }

    public function test_account_review_shows_the_panel_and_reloads_it_for_the_chosen_pdl(): void
    {
        $visitor = $this->otherVisitor('Ana Reyes');
        VisitorId::create(['visitor_id' => $visitor->visitor_id, 'id_type' => 'national_id', 'id_number' => 'N-1',
            'file_path' => 'visitor-ids/id.png', 'verification_status' => 'pending']);
        $url = route('visitor.relationship-compare', $visitor->visitor_id);

        $this->get('/account-reviews')->assertOk()
            ->assertSee('data-rel-compare data-url="' . $url . '"', false)
            ->assertSee('Choose the PDL to compare.');

        $this->get($url . '?pdl_id=' . $this->pdl->pdl_id . '&relationship_type=parent')->assertOk()
            ->assertSee('Example PDL')
            ->assertSee('It lists &quot;Ana Reyes&quot; as the mother.', false)
            ->assertDontSee('years older than the PDL', false); // born 1960: fits

        $this->get($url . '?pdl_id=' . $this->pdl->pdl_id)->assertOk()
            ->assertSee('Choose the relationship to see what the documents should show.');
        $this->get($url . '?relationship_type=friend')->assertSessionHasErrors('relationship_type');
    }

    public function test_only_record_officers_can_open_the_panel(): void
    {
        $this->actingAs($this->frontDeskAccount, 'web')
            ->get(route('visitor.relationship-compare', $this->visitor->visitor_id))
            ->assertForbidden();
    }

    // ---------------------------------------------------------- duplicates

    public function test_a_file_also_uploaded_by_another_visitor_is_flagged(): void
    {
        $mine = $this->upload($this->visitor, 'pdl_birth_certificate', 'same bytes', $this->relationship->relationship_id);
        $other = $this->otherVisitor('Ana Reyes');
        $theirs = $this->upload($other, 'pdl_birth_certificate', 'same bytes');

        $this->assertSame(hash('sha256', 'same bytes'), $mine->file_hash);
        $this->assertSame([$theirs->document_id], $mine->duplicates()->pluck('document_id')->all());
        $this->assertSame([$mine->document_id], $theirs->duplicates()->pluck('document_id')->all());

        $this->get(route('visitor.show', $this->visitor->visitor_id))->assertOk()
            ->assertSee('Same file also uploaded as:')
            ->assertSee('Ana Reyes')
            ->assertSee(route('visitor.show', $other->visitor_id), false);

        // Account Review shows it on the other visitor's registration files.
        $this->get('/account-reviews')->assertOk()->assertSee('Same file also uploaded as:')->assertSee('Maria D. Santos');
    }

    public function test_one_file_sent_for_two_requirements_is_flagged(): void
    {
        $a = $this->upload($this->visitor, 'cenomar_visitor', 'one cenomar');
        $b = $this->upload($this->visitor, 'cenomar_pdl', 'one cenomar');

        $this->assertSame([$b->document_id], $a->duplicates()->pluck('document_id')->all());
    }

    public function test_resending_the_same_file_for_the_same_requirement_is_not_flagged(): void
    {
        $first = $this->upload($this->visitor, 'pdl_birth_certificate', 'resent');
        $this->upload($this->visitor, 'pdl_birth_certificate', 'resent');
        $this->upload($this->visitor, 'marriage_certificate', 'something else');

        $this->assertTrue($first->duplicates()->isEmpty());
    }

    public function test_a_missing_file_has_no_hash_and_is_never_flagged(): void
    {
        $doc = RelationshipDocument::create([
            'visitor_id' => $this->visitor->visitor_id, 'requirement_key' => 'pdl_birth_certificate',
            'file_path' => 'relationship-documents/gone.png', 'original_name' => 'gone.png', 'status' => 'pending', 'uploaded_at' => now(),
        ]);

        $this->assertNull($doc->file_hash);
        $this->assertTrue($doc->duplicates()->isEmpty());
    }
}
