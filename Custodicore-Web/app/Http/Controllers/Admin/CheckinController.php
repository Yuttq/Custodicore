<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\VisitCheckin;
use App\Support\DateSearch;
use App\Support\Pages;
use App\Support\Sanitizer;
use App\Support\SimplePdf;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Module 1.5 Visit Check-In and Check-Out (QR code-based) — read-only.
 *
 * Actual check-in/out happens at the gate (Front Desk module scanning a
 * visitor's QR — see \App\Http\Controllers\FrontDesk\CheckinCheckoutController).
 * This admin view only lists the real visit_checkins rows; the admin
 * cannot check anyone in or out manually. One search box finds records by a
 * date, month or year ("2026-10-20", "October 2026", "2026"), a time, or a
 * reference / visitor name, and the PDF export uses the same search.
 */
class CheckinController extends Controller
{
    /**
     * GET admin/checkins — the Check-In / Check-Out log.
     *
     * How it works:
     *  1. With no search, the page defaults to today's date, so it opens on
     *     today's gate activity. ?all=1 turns that default off.
     *  2. rows() loads every matching gate record (date search in SQL,
     *     name/reference search in PHP).
     *  3. The summary cards count those rows; ?filter=inside then narrows
     *     only the table to visitors who have not checked out yet.
     *  4. The rows are paged and handed to the view.
     */
    public function index(Request $request): View
    {
        // Cleaned search text (null when the box is empty).
        $search = Sanitizer::text($request->query('q'));

        // Opening the page shows TODAY's visits. A search shows what it matches,
        // and "Show all dates" (?all=1) lists every record.
        $showAll = $request->boolean('all');
        $todayDefault = $search === null && ! $showAll;
        if ($todayDefault) {
            $search = now()->toDateString();
        }

        // Is the text (or today's date) a date/time, or words to search for?
        $parsed = DateSearch::parse($search);

        // Clicking "Currently Inside" shows only visitors still inside: ?filter=inside.
        $filter = $request->query('filter') === 'inside' ? 'inside' : null;

        // The cards describe every record matching the search; the filter narrows the table only.
        $all = $this->rows($parsed);
        $checkedIn = count(array_filter($all, fn ($c) => $c['status'] === 'checked_in'));
        $checkins = $filter === 'inside' ? $this->onlyInside($all) : $all;

        // The two clickable cards at the top of the page. Each card links back
        // to this page with the same search, with or without the "inside"
        // filter; 'active' highlights the card that matches the current view.
        $summary = [
            ['label' => 'Visitors Entered', 'value' => (string) count($all), 'icon' => 'qrcode', 'accent' => 'info',
                'href' => route('admin.checkins.index', array_filter(['q' => $search])), 'active' => $filter === null],
            ['label' => 'Currently Inside', 'value' => (string) $checkedIn, 'icon' => 'check-circle', 'accent' => 'success',
                'href' => route('admin.checkins.index', array_filter(['q' => $search, 'filter' => 'inside'])), 'active' => $filter === 'inside'],
        ];

        // Kept for the view's sake even though nothing on this read-only
        // page lets you pick a name anymore — harmless if the view no
        // longer uses it.
        $suggestedVisitors = VisitorController::verifiedNames();

        // "Filtered" means the user typed a search themselves; the automatic
        // today's-date default does not count.
        $filtered = $search !== null && ! $todayDefault;
        // Readable name of the searched period, e.g. "October 20, 2026".
        $dateLabel = $parsed['label'];
        // Split the rows into pages of 10 (reads ?page= from the URL).
        $checkins = Pages::of($checkins);

        return view('admin.checkins.index', compact('checkins', 'summary', 'suggestedVisitors', 'search', 'filtered', 'dateLabel', 'filter', 'todayDefault', 'showAll'));
    }

    /**
     * PDF of every row matching the page's filters (24-hour times).
     *
     * How it works: it reads the same ?q= and ?filter= as the page, builds
     * the same rows with rows(), then lays them out as a table with
     * SimplePdf::table() and sends the file as a download. Unlike the page,
     * it is not paged — every matching row goes into the PDF.
     */
    public function export(Request $request): Response
    {
        // Same search and filter handling as index(), so the PDF matches the screen.
        $search = Sanitizer::text($request->query('q'));
        $parsed = DateSearch::parse($search);
        $rows = $this->rows($parsed);
        $onlyInside = $request->query('filter') === 'inside';
        if ($onlyInside) {
            $rows = $this->onlyInside($rows);
        }

        // How many of the exported visitors are still inside.
        $inside = count(array_filter($rows, fn ($c) => $c['status'] === 'checked_in'));

        // The lines printed under the PDF title: what was searched and the totals.
        $meta = [
            'Showing: ' . ($search === null ? 'All records' : ($parsed['label'] ?? 'Search "' . $search . '"')) . ($onlyInside ? ' · currently inside only' : ''),
            'Visitors entered: ' . count($rows) . '   ·   Currently inside: ' . $inside . '   ·   Times are in 24-hour format',
        ];

        // Table columns: the heading text and the column width in PDF points.
        $columns = [
            ['label' => 'Date', 'width' => 62],
            ['label' => 'Reference', 'width' => 108],
            ['label' => 'Visitor', 'width' => 108],
            ['label' => 'PDL', 'width' => 108],
            ['label' => 'Purpose', 'width' => 100],
            ['label' => 'Check-In', 'width' => 50],
            ['label' => 'Check-Out', 'width' => 58],
            ['label' => 'Duration', 'width' => 88],
            ['label' => 'Status', 'width' => 78],
        ];

        // One table line per record, in the same order as $columns. A missing
        // check-out time reads "Still inside" or "Not recorded", and a status
        // like "checked_out" becomes "Checked Out".
        $body = array_map(fn ($c) => [
            $c['date'],
            $c['reference'],
            $c['visitor'],
            $c['pdl'],
            $c['purpose'],
            $c['check_in_time'] ?? '—',
            $c['check_out_time'] ?? ($c['status'] === 'checked_in' ? 'Still inside' : 'Not recorded'),
            $c['duration'] ?? '—',
            $c['status'] === 'exit_unrecorded' ? 'Exit Not Recorded' : ucwords(str_replace('_', ' ', (string) $c['status'])),
        ], $rows);

        // Build the PDF bytes, then send them with headers that make the
        // browser download the file, named with the current date and time.
        $pdf = SimplePdf::table('Check-In / Check-Out Log', $meta, $columns, $body, 'CustodiCore · Admin · Check-In / Check-Out');

        return response($pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="checkin-checkout-' . now()->format('Y-m-d_Hi') . '.pdf"',
        ]);
    }

    /**
     * Time spent inside the facility, in hours and minutes: "2 hrs 5 min",
     * "1 hr", "45 min". With no check-out: the time so far while the
     * visitor is still inside ("1 hr 10 min so far"), otherwise null
     * (exit not recorded, so the stay is unknown).
     */
    public static function stayLabel(?\DateTimeInterface $in, ?\DateTimeInterface $out, bool $stillInside): ?string
    {
        if ($in === null) {
            return null;
        }
        if ($out === null && ! $stillInside) {
            return null;
        }

        $end = $out ?? now();
        $minutes = max(0, intdiv($end->getTimestamp() - $in->getTimestamp(), 60));
        $hours = intdiv($minutes, 60);
        $rest = $minutes % 60;

        $parts = [];
        if ($hours > 0) {
            $parts[] = $hours . ' ' . ($hours === 1 ? 'hr' : 'hrs');
        }
        if ($rest > 0 || $hours === 0) {
            $parts[] = $rest . ' min';
        }
        $label = implode(' ', $parts);

        return $out === null ? $label . ' so far' : $label;
    }

    /** Only the visitors who have checked in and not yet out. */
    private function onlyInside(array $rows): array
    {
        return array_values(array_filter($rows, fn ($c) => $c['status'] === 'checked_in'));
    }

    /**
     * Every matching gate record, newest first.
     *
     * How it works: a date search is done in SQL on check_in_time. A word
     * search is done afterwards in PHP, because the visitor/PDL names shown
     * ("Dela Cruz, Juan") are built by listName() and are not single
     * database columns.
     */
    private function rows(array $parsed): array
    {
        // The typed words in lower case, for case-insensitive matching.
        $needle = $parsed['text'] !== null ? mb_strtolower($parsed['text']) : null;

        return VisitCheckin::query()
            // Load the visit, visitor, PDL and relationship up front (avoids one query per row).
            ->with(['visitRequest.visitor', 'visitRequest.pdl', 'visitRequest.relationship'])
            // Only visits where the visitor actually came through the gate.
            ->whereNotNull('check_in_time')
            ->when($parsed['active'], fn ($q) => DateSearch::apply($q, 'check_in_time', $parsed))
            ->orderByDesc('check_in_time')
            ->get()
            ->map(fn ($c) => [
                // The reference looks like "VIS-2026-1020-007": the visit
                // request's creation date plus its id padded to 3 digits.
                'date' => $c->check_in_time?->format('Y-m-d'),
                'reference' => 'VIS-' . ($c->visitRequest?->created_at?->format('Y-md') ?? now()->format('Y-md')) . '-' . str_pad((string) $c->visit_request_id, 3, '0', STR_PAD_LEFT),
                'visitor' => $c->visitRequest?->visitor?->listName() ?? 'Unknown',
                // Staff-only photo for the avatar; null falls back to initials.
                'photo' => $c->visitRequest?->visitor?->photoUrl(),
                'pdl' => $c->visitRequest?->pdl?->listName() ?? '—',
                // There is no separate "purpose" field on a visit request, so it is
                // worked out from the visitor's relationship to the PDL.
                'purpose' => $c->visitRequest?->relationship?->relationship_type === 'legal_counsel'
                    ? 'Legal consultation'
                    : 'Family visit',
                'check_in_time' => $c->check_in_time?->format('H:i'),
                'check_out_time' => $c->check_out_time?->format('H:i'),
                // How long the visitor stayed in the facility (check-in to
                // check-out), e.g. "1 hr 25 min". Still inside: time so far.
                'duration' => self::stayLabel($c->check_in_time, $c->check_out_time, $c->status === 'checked_in'),
                'status' => $c->status,
            ])
            ->when($needle, function ($rows) use ($needle) {
                // Names show last name first; every typed word must appear, in
                // any order, so "Juan Dela Cruz" and "Dela Cruz, Juan" both match.
                $words = preg_split('/[\s,]+/u', $needle, -1, PREG_SPLIT_NO_EMPTY) ?: [$needle];
                $hasAll = fn (string $name) => collect($words)->every(fn ($w) => str_contains(mb_strtolower($name), $w));

                return $rows->filter(
                    fn ($r) => str_contains(mb_strtolower($r['reference']), $needle)
                        || $hasAll($r['visitor'])
                        || $hasAll($r['pdl'])
                );
            })
            ->values()
            ->all();
    }
}
