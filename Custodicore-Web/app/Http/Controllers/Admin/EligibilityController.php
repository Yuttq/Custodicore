<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EligibilityAssessment;
use App\Models\VisitorFlag;
use App\Support\Pages;
use Illuminate\View\View;

/** Module 1.6 Visitor Eligibility Assessment — read-only view here (the Records Officer module runs/reviews checks). */
class EligibilityController extends Controller
{
    /**
     * Eligibility checks and visitor flags page.
     * (Note: no route in routes/web.php points here at the moment.)
     *
     * How it works:
     *  1. Load every eligibility assessment (newest first). Each one holds
     *     the result of four checks on a visit request — identity,
     *     relationship, visit history and PDL restrictions — plus an
     *     overall result.
     *  2. Load every visitor flag (warnings raised about a visitor).
     *  3. Count eligible / flagged assessments for the summary cards.
     *  4. Page the assessments table and render the view.
     */
    public function index(): View
    {
        // Step 1: the assessments, with their visitor and PDL loaded in advance.
        $assessments = EligibilityAssessment::query()
            ->with(['visitRequest.visitor', 'visitRequest.pdl'])
            ->orderByDesc('assessed_at')
            ->get()
            ->map(fn ($a) => [
                'visitor' => $a->visitRequest?->visitor?->listName() ?? '—',
                'pdl' => $a->visitRequest?->pdl?->listName() ?? '—',
                'identity_check' => $a->identity_check_result,
                'relationship_check' => $a->relationship_check_result,
                'history_check' => $a->history_check_result,
                'restriction_check' => $a->pdl_restriction_check_result,
                'overall_result' => $a->overall_result,
            ])
            ->all();

        // Step 2: the visitor flags (not paged; shown in full under the table).
        $visitorFlags = VisitorFlag::query()
            ->with('visitor')
            ->orderByDesc('created_at')
            ->get()
            ->map(fn ($f) => [
                'visitor' => $f->visitor?->listName() ?? '—',
                'flag_type' => $f->flag_type,
                'description' => $f->description,
                'status' => $f->status,
            ])
            ->all();

        // Step 3: totals for the cards, counted from the rows loaded above.
        $eligible = count(array_filter($assessments, fn ($a) => $a['overall_result'] === 'eligible'));
        $flagged = count(array_filter($assessments, fn ($a) => $a['overall_result'] === 'flagged_for_review'));

        $summary = [
            ['label' => 'Assessments', 'value' => (string) count($assessments), 'icon' => 'shield-check', 'accent' => 'info'],
            ['label' => 'Eligible', 'value' => (string) $eligible, 'icon' => 'check-circle', 'accent' => 'success'],
            ['label' => 'Flagged for Review', 'value' => (string) $flagged, 'icon' => 'warning', 'accent' => 'danger'],
        ];

        // Step 4: 10 assessments per page (reads ?page= from the URL).
        $assessments = Pages::of($assessments);

        return view('admin.eligibility.index', compact('assessments', 'visitorFlags', 'summary'));
    }
}
