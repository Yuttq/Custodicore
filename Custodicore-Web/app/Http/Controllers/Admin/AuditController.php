<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\DateSearch;
use App\Support\Pages;
use App\Support\Sanitizer;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Module 1.7 Audit Trail.
 *
 * Reads the real audit_logs table now — the same one every module
 * (Admin/Warden, Records Officer, Front Desk) writes to via
 * App\Models\AuditLog::record(), so actions taken anywhere in the system
 * show up here together, tagged with the module they actually happened in.
 *
 * One search box does everything: type a date, month or year ("2026-10-20",
 * "October 2026", "2026") or a time ("21:58") and every action in that period
 * is listed; type anything else and it searches names, actions, modules and
 * descriptions. See App\Support\DateSearch for the accepted spellings.
 */
class AuditController extends Controller
{
    /**
     * GET admin/audit — the Audit Trail page.
     *
     * How it works:
     *  1. Read the search box (?q=) and clean it with Sanitizer::text().
     *  2. DateSearch::parse() decides whether the text is a date/time
     *     (then 'active' is true and 'text' is null) or plain words
     *     (then 'text' holds the words to look for).
     *  3. Build one query on audit_logs that applies either the word search
     *     or the date range, newest entries first, capped at 2000 rows.
     *  4. Turn each row into a small array the Blade view can print.
     *  5. Split the rows into pages with Pages::of() and render the view.
     */
    public function index(Request $request): View
    {
        // Clean the raw search text: strips HTML tags and hidden characters,
        // squeezes repeated spaces, trims it, and turns "" into null.
        $search = Sanitizer::text($request->query('q'));
        // Work out whether the text is a date/time or ordinary words.
        $parsed = DateSearch::parse($search);

        // Words to look for (null when the box held a date / time).
        $words = $parsed['text'];
        // Sanitizer::like() wraps the words as "%words%" for a SQL LIKE
        // ("contains") match, escaping any % or _ the user typed.
        $like =$words !== null ? Sanitizer::like($words) : null;
        // "check in" typed with a space should still find the check_in action.
        $likeAction = $words !== null ? Sanitizer::like(str_replace(' ', '_', $words)) : null;

        // True when the page is showing a search result (the view uses it for
        // the "Showing results for ..." text and the clear-search link).
        $filtered = $search !== null;

        $auditLogs = AuditLog::query()
            // Load who did it and which module, in one go, so the loop below
            // does not run an extra query per row.
            ->with(['account.staffProfile', 'account.visitorProfile', 'module'])
            // Word search: a row matches if ANY of these fields contains the
            // words — the description, the action, the record type, the
            // account's email/username/full name, or the module name.
            ->when($like, function ($query) use ($like, $likeAction) {
                $query->where(function ($q) use ($like, $likeAction) {
                    $q->where('description', 'like', $like)
                        ->orWhere('action_type', 'like', $likeAction)
                        ->orWhere('record_type', 'like', $like)
                        ->orWhereHas('account', fn ($a) => $a->where('email', 'like', $like)
                            ->orWhere('username', 'like', $like)
                            ->orWhereHas('staffProfile', fn ($p) => $p->where('full_name', 'like', $like))
                            ->orWhereHas('visitorProfile', fn ($p) => $p->where('full_name', 'like', $like)))
                        ->orWhereHas('module', fn ($m) => $m->where('module_name', 'like', $like));
                });
            })
            // Date search: keep only the entries created inside the typed
            // day / month / year / time.
            ->when($parsed['active'], fn ($query) => DateSearch::apply($query, 'created_at', $parsed))
            // Newest first; the id breaks ties between entries in the same second.
            ->orderByDesc('created_at')
            ->orderByDesc('audit_log_id')
            // Safety cap so a huge log cannot slow the page down.
            ->take(2000)
            ->get()
            // Convert each model into a plain array with only what the table shows.
            ->map(fn ($log) => [
                'created_at' => $log->created_at?->format('Y-m-d H:i'),
                // The person's name (staff, or visitor for visitor actions) — never the email.
                'account' => $log->account ? $log->account->displayName() : 'System',
                'is_system' => $log->account === null,
                'action_type' => $log->action_type,
                'module' => $log->module?->module_name ?? '—',
                'description' => $log->description,
            ])
            ->all();

        // The card always counts every entry, not just the search result.
        $totalLogs = AuditLog::count();

        $summary = [
            ['label' => 'Log Entries', 'value' => (string) $totalLogs, 'icon' => 'clipboard', 'accent' => 'info'],
        ];

        // A readable name for the searched period (e.g. "October 2026"), or null.
        $dateLabel = $parsed['label'];
        // Split the rows into pages (reads ?page= from the URL).
        $auditLogs = Pages::of($auditLogs);

        return view('admin.audit.index', compact('auditLogs', 'summary', 'search', 'totalLogs', 'filtered', 'dateLabel'));
    }
}
