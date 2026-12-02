<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Pdl;
use App\Support\Sanitizer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use App\Support\Pages;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * Module 1.2 PDL Management — read-only.
 *
 * PDL custody records are created/edited from the Records Officer module
 * (see \App\Http\Controllers\PdlController), not from this admin dashboard.
 * The Warden can search the list and open a PDL to VIEW their profile,
 * legal records and disciplinary records. Nothing here writes anything.
 */
class PdlController extends Controller
{
    /**
     * GET admin/pdls — the PDL list.
     *
     * How it works:
     *  1. Read the search box (?q=) and the card filter (?filter=).
     *  2. Query the PDLs, counting each one's active restrictions, and
     *     narrow the list by the filter and/or the search words.
     *  3. Count totals for the summary cards (always over ALL PDLs).
     *  4. Page the rows and render the view.
     */
    public function index(Request $request): View
    {
        // Cleaned search text, and the same text as a "%...%" LIKE pattern.
        $search = Sanitizer::text($request->query('q'));
        $like = $search !== null ? Sanitizer::like($search) : null;

        // Clicking a summary card filters the list: ?filter=active|restricted.
        $filter = $request->query('filter');
        $filter = in_array($filter, ['active', 'restricted'], true) ? $filter : null;

        $pdls = Pdl::query()
            // Adds an 'active_restrictions' number to each PDL (how many
            // restrictions are still in force), shown in the table.
            ->withCount(['restrictions as active_restrictions' => fn ($q) => $q->where('status', 'active')])
            // ?filter=active  -> only PDLs currently in custody.
            ->when($filter === 'active', fn ($query) => $query->where('custody_status', 'active'))
            // ?filter=restricted -> only PDLs with at least one active restriction.
            ->when($filter === 'restricted', fn ($query) => $query->whereHas('restrictions', fn ($q) => $q->where('status', 'active')))
            // Search: match the words against any name part, the alias, the
            // PDL number or the cell block. whereNameMatches() also catches
            // names typed in a different order ("Dela Cruz, Juan").
            ->when($like, function ($query) use ($like, $search) {
                $query->where(function ($q) use ($like, $search) {
                    $q->where('full_name', 'like', $like)
                        ->orWhere(fn ($n) => $n->whereNameMatches((string) $search))
                        ->orWhere('first_name', 'like', $like)
                        ->orWhere('middle_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('alias', 'like', $like)
                        ->orWhere('pdl_number', 'like', $like)
                        ->orWhere('cell_block', 'like', $like);
                });
            })
            ->orderBy('pdl_number')
            ->get()
            ->map(fn ($pdl) => [
                'id' => $pdl->pdl_id,
                'pdl_number' => $pdl->pdl_number,
                'full_name' => $pdl->full_name,
                'list_name' => $pdl->listName(),
                'photo' => self::photoUrl($pdl),
                'classification' => $pdl->classification,
                'cell_block' => $pdl->cell_block,
                'custody_status' => $pdl->custody_status,
                'active_restrictions' => $pdl->active_restrictions,
            ])
            ->all();

        // Summary cards always describe ALL PDLs, not just the search result.
        $total = Pdl::count();
        $activeCustody = Pdl::where('custody_status', 'active')->count();
        $withRestrictions = Pdl::whereHas('restrictions', fn ($q) => $q->where('status', 'active'))->count();

        $summary = [
            ['label' => 'Total PDLs', 'value' => (string) $total, 'icon' => 'identification', 'accent' => 'info',
                'href' => route('admin.pdls.index'), 'active' => $filter === null && $search === null],
            ['label' => 'Active in Custody', 'value' => (string) $activeCustody, 'icon' => 'check-circle', 'accent' => 'success',
                'href' => route('admin.pdls.index', ['filter' => 'active']), 'active' => $filter === 'active'],
            ['label' => 'With Restrictions', 'value' => (string) $withRestrictions, 'icon' => 'warning', 'accent' => 'danger',
                'href' => route('admin.pdls.index', ['filter' => 'restricted']), 'active' => $filter === 'restricted'],
        ];

        // Heading text for the current filter (null when no filter is on).
        $filterLabel = ['active' => 'PDLs in active custody', 'restricted' => 'PDLs with active restrictions'][$filter] ?? null;

        // 10 PDLs per page (reads ?page= from the URL).
        $pdls = Pages::of($pdls);

        return view('admin.pdls.index', [
            'pdls' => $pdls,
            'summary' => $summary,
            'search' => $search,
            'filter' => $filter,
            'filterLabel' => $filterLabel,
            'totalPdls' => $total,
        ]);
    }

    /**
     * The PDL's photo through the admin photo route, or null (initials are shown).
     *
     * The "?v=..." on the end is a short fingerprint of the file path. When
     * a new photo is uploaded the path changes, so the URL changes and the
     * browser fetches the new photo instead of showing its cached copy.
     */
    public static function photoUrl(Pdl $pdl): ?string
    {
        return $pdl->photo_path
            ? route('admin.pdls.photo', $pdl->pdl_id) . '?v=' . substr(md5($pdl->photo_path), 0, 8)
            : null;
    }

    /**
     * GET admin/pdl-visits?order=most|least — opened from the dashboard cards.
     *   most:  "Most Visited"  — only PDLs who HAVE had visits, most visits first
     *   least: "No Visits Yet" — only PDLs in custody with zero visits
     * Visits are counted the same way as those cards: visits that were assigned a schedule.
     */
    public function visits(Request $request): View
    {
        $order = $request->query('order') === 'least' ? 'least' : 'most';
        $search = Sanitizer::text($request->query('q'));
        $like = $search !== null ? Sanitizer::like($search) : null;

        $rows = Pdl::query()
            ->where('custody_status', 'active')
            // visit_count: how many of the PDL's visits were assigned a schedule.
            ->withCount(['visitRequests as visit_count' => fn ($q) => $q->whereNotNull('assigned_at')])
            // last_visit_at: the most recent of those assignments.
            ->withMax(['visitRequests as last_visit_at' => fn ($q) => $q->whereNotNull('assigned_at')], 'assigned_at')
            // Optional search by name, PDL number or cell block.
            ->when($like, fn ($query) => $query->where(fn ($q) => $q
                ->where('full_name', 'like', $like)
                ->orWhere(fn ($n) => $n->whereNameMatches((string) $search))
                ->orWhere('pdl_number', 'like', $like)
                ->orWhere('cell_block', 'like', $like)))
            ->orderBy('visit_count', 'desc')
            ->orderBy('pdl_number')
            ->get()
            // Most Visited: visited PDLs only. No Visits Yet: unvisited PDLs only.
            ->filter(fn ($pdl) => $order === 'most' ? $pdl->visit_count > 0 : (int) $pdl->visit_count === 0)
            ->map(fn ($pdl) => [
                'id' => $pdl->pdl_id,
                'pdl_number' => $pdl->pdl_number,
                'full_name' => $pdl->full_name,
                'list_name' => $pdl->listName(),
                'photo' => self::photoUrl($pdl),
                'cell_block' => $pdl->cell_block,
                'visit_count' => (int) $pdl->visit_count,
                'last_visit' => $pdl->last_visit_at ? \Illuminate\Support\Carbon::parse($pdl->last_visit_at)->format('M j, Y') : null,
            ])
            ->all();

        // Opens on the top 5 (most visits first); "Show all" (?all=1) or a search lists everyone.
        // array_values() renumbers the rows 0, 1, 2... after the filter above
        // left gaps; $total is counted before cutting the list to 5.
        $rows = array_values($rows);
        $total = count($rows);
        $showAll = $request->boolean('all') || $search !== null;
        if (! $showAll) {
            $rows = array_slice($rows, 0, 5);
        }

        return view('admin.pdls.visits', [
            'pdls' => Pages::of($rows),
            'order' => $order,
            'search' => $search,
            'showAll' => $showAll,
            'total' => $total,
        ]);
    }

    /** View one PDL: profile, legal records, disciplinary records. */
    public function show(Pdl $pdl): View
    {
        // Laravel finds the PDL from the {pdl} in the URL (404 if missing).
        // load() fetches the related records the page shows, all at once.
        $pdl->load(['legalRecords', 'disciplinaryRecords.restrictions', 'visitorRelationships.visitor']);

        // Authorized visitors: people whose relationship to this PDL has been
        // verified by the Records Officer AND whose own account is verified.
        // Listed alphabetically by name.
        $authorizedVisitors = $pdl->visitorRelationships
            ->filter(fn ($rel) => $rel->isVerified()
                && $rel->visitor
                && $rel->visitor->verification_status === 'verified')
            ->sortBy(fn ($rel) => mb_strtolower($rel->visitor->listName()))
            ->values();

        // Linked to this PDL but not (yet) cleared to visit.
        $awaitingVisitors = $pdl->visitorRelationships->count() - $authorizedVisitors->count();

        return view('admin.pdls.show', [
            'pdl' => $pdl,
            'nameParts' => $pdl->nameParts(),
            'authorizedVisitors' => $authorizedVisitors,
            'awaitingVisitors' => $awaitingVisitors,
        ]);
    }

    /** The PDL's photo (stored privately, so it has to be streamed through a route). */
    public function photo(Pdl $pdl): Response
    {
        // 404 when the PDL has no photo, or the file is missing from disk.
        // Otherwise the file is sent from the private 'local' disk, and the
        // browser may keep it in its own (private) cache for one day.
        abort_unless($pdl->photo_path && Storage::disk('local')->exists($pdl->photo_path), 404);

        return Storage::disk('local')->response($pdl->photo_path, null, [
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
