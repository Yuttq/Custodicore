<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\CellBlock;
use App\Models\Module;
use App\Models\Pdl;
use App\Models\PdlLegalRecord;
use App\Models\VisitRequest;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Record Officer — Export Data: PDL records, legal cases and visits as CSV
 * files (open in Excel / Google Sheets) for reports and analytics. Each
 * export has its own filters, uses plain YYYY-MM-DD dates so spreadsheets
 * can sort them, and is written to the audit log (it contains personal data).
 */
class DataExportController extends Controller
{
    public const CUSTODY_STATUSES = [
        'active' => 'In custody',
        'released' => 'Released',
        'transferred' => 'Transferred',
        'deceased' => 'Deceased',
    ];

    public const CASE_STATUS_GROUPS = [
        'open' => 'Open (pending or convicted)',
        'convicted' => 'Convicted (incl. on appeal)',
        'closed' => 'Closed (acquitted or dismissed)',
    ];

    public const CASE_KINDS = [
        'drug' => 'Drug-related (RA 9165)',
        'non_drug' => 'Non-drug-related',
    ];

    public const VISIT_STATUSES = [
        'assigned' => 'Waiting for Records review',
        'pending_confirmation' => 'Waiting for visitor to confirm',
        'confirmed' => 'Confirmed',
        'declined' => 'Declined',
        'cancelled' => 'Cancelled',
        'completed' => 'Completed',
        'no_show' => 'No-show',
    ];

    /** Longest date range for one visits export. */
    public const MAX_VISIT_DAYS = 366;

    public function index()
    {
        return view('exports.index', [
            'cellBlocks' => CellBlock::orderBy('name')->pluck('name'),
            'caseGroups' => Pdl::CASE_GROUPS,
            'visitFrom' => today()->subDays(30)->toDateString(),
            'visitTo' => today()->toDateString(),
        ]);
    }

    // -----------------------------------------------------------------
    // PDL records: one row per PDL
    // -----------------------------------------------------------------
    public function pdls(Request $request): StreamedResponse
    {
        $filters = $request->validate([
            'status' => ['nullable', Rule::in(array_keys(self::CUSTODY_STATUSES))],
            'cell' => ['nullable', 'string', 'max:50'],
            'cases' => ['nullable', Rule::in(array_keys(Pdl::CASE_GROUPS))],
        ]);

        $pdls = Pdl::query()
            ->select('pdl_profiles.*')
            // Last actual visit = latest front-desk check-in for this PDL.
            ->addSelect(['last_visit_at' => DB::table('visit_checkins as vc')
                ->join('visit_requests as vr', 'vr.visit_request_id', '=', 'vc.visit_request_id')
                ->whereColumn('vr.pdl_id', 'pdl_profiles.pdl_id')
                ->whereNotNull('vc.check_in_time')
                ->selectRaw('MAX(vc.check_in_time)')])
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('custody_status', $s))
            ->when($filters['cell'] ?? null, fn ($q, $c) => $q->where('cell_block', $c))
            ->with(['legalRecords.hearings', 'restrictions'])
            ->orderByName()
            ->orderBy('pdl_id')
            ->get()
            ->when($filters['cases'] ?? null, fn ($all, $group) => $all->filter(fn (Pdl $p) => $p->caseGroup() === $group));

        $rows = $pdls->map(function (Pdl $p) {
            $parts = $p->nameParts();
            $next = $p->legalRecords->map->nextHearing()->filter()->sortBy('hearing_at')->first();

            return [
                $p->pdl_number,
                $parts['last'] ?? '',
                $parts['first'] ?? '',
                $parts['middle'] ?? '',
                $parts['suffix'] ?? '',
                $p->alias,
                ucfirst((string) $p->gender),
                $p->date_of_birth?->toDateString(),
                $p->date_of_birth?->age,
                $p->cell_block,
                $p->admission_date?->toDateString(),
                $p->custodyLabel(),
                $p->released_at ? CarbonImmutable::parse($p->released_at)->toDateString() : null,
                $p->classificationLabel(),
                Pdl::CASE_GROUPS[$p->caseGroup()] ?? '',
                $p->legalRecords->count(),
                $p->legalRecords->reject->isClosed()->count(),
                $p->legalRecords->pluck('offense')->filter()->unique()->join('; '),
                $next?->hearing_at->format('Y-m-d H:i'),
                $p->restrictions->contains(fn ($r) => $r->coversDate(today())) ? 'Yes' : 'No',
                $p->last_visit_at ? CarbonImmutable::parse($p->last_visit_at)->format('Y-m-d H:i') : null,
            ];
        });

        return $this->download('pdl-records', [
            'PDL Number', 'Last Name', 'First Name', 'Middle Name', 'Suffix', 'Alias', 'Gender',
            'Date of Birth', 'Age', 'Cell/Block', 'Admission Date', 'Custody Status', 'Released On',
            'Classification', 'Case Group', 'Cases', 'Open Cases', 'Offenses', 'Next Court Hearing',
            'Restricted Today', 'Last Visit',
        ], $rows, 'PDL records', $this->describe([
            'status' => self::CUSTODY_STATUSES[$filters['status'] ?? ''] ?? null,
            'cell' => $filters['cell'] ?? null,
            'cases' => Pdl::CASE_GROUPS[$filters['cases'] ?? ''] ?? null,
        ]));
    }

    // -----------------------------------------------------------------
    // Legal cases: one row per case
    // -----------------------------------------------------------------
    public function cases(Request $request): StreamedResponse
    {
        $filters = $request->validate([
            'case_status' => ['nullable', Rule::in(array_keys(self::CASE_STATUS_GROUPS))],
            'kind' => ['nullable', Rule::in(array_keys(self::CASE_KINDS))],
            'status' => ['nullable', Rule::in(array_keys(self::CUSTODY_STATUSES))],
        ]);

        $statuses = match ($filters['case_status'] ?? null) {
            'open' => PdlLegalRecord::OPEN_STATUSES,
            'convicted' => PdlLegalRecord::CONVICTED_STATUSES,
            'closed' => PdlLegalRecord::CLOSED_STATUSES,
            default => null,
        };

        $records = PdlLegalRecord::query()
            ->join('pdl_profiles', 'pdl_profiles.pdl_id', '=', 'pdl_legal_records.pdl_id')
            ->select('pdl_legal_records.*')
            ->when($statuses, fn ($q) => $q->whereIn('pdl_legal_records.case_status', $statuses))
            ->when($filters['status'] ?? null, fn ($q, $s) => $q->where('pdl_profiles.custody_status', $s))
            ->with(['pdl', 'hearings'])
            ->orderBy('pdl_profiles.pdl_number')
            ->orderBy('pdl_legal_records.legal_record_id')
            ->get()
            ->when($filters['kind'] ?? null, fn ($all, $kind) => $all->filter(
                fn (PdlLegalRecord $r) => $r->isDrugRelated() === ($kind === 'drug')
            ));

        $rows = $records->map(fn (PdlLegalRecord $r) => [
            $r->pdl?->pdl_number,
            $r->pdl?->full_name,
            $r->pdl?->custodyLabel(),
            $r->case_number,
            $r->offense,
            $r->isDrugRelated() ? 'Yes' : 'No',
            $r->court,
            $r->case_status,
            $r->date_filed?->toDateString(),
            $r->convicted_on?->toDateString(),
            $r->sentence_years,
            $r->sentence_months,
            $r->sentence_days,
            $r->nextHearing()?->hearing_at->format('Y-m-d H:i'),
            $r->pastHearings()->count(),
        ]);

        return $this->download('legal-cases', [
            'PDL Number', 'PDL Name', 'PDL Custody Status', 'Case Number', 'Offense', 'Drug-related',
            'Court', 'Case Status', 'Date Filed', 'Convicted On', 'Sentence Years', 'Sentence Months',
            'Sentence Days', 'Next Court Hearing', 'Past Hearings',
        ], $rows, 'legal cases', $this->describe([
            'case_status' => self::CASE_STATUS_GROUPS[$filters['case_status'] ?? ''] ?? null,
            'kind' => self::CASE_KINDS[$filters['kind'] ?? ''] ?? null,
            'status' => self::CUSTODY_STATUSES[$filters['status'] ?? ''] ?? null,
        ]));
    }

    // -----------------------------------------------------------------
    // Visits: one row per visit request in a date range
    // -----------------------------------------------------------------
    public function visits(Request $request): StreamedResponse
    {
        $filters = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
            'visit_status' => ['nullable', Rule::in(array_keys(self::VISIT_STATUSES))],
        ], [
            'from.required' => 'Choose the first visit date to export.',
            'to.required' => 'Choose the last visit date to export.',
            'to.after_or_equal' => 'The last date must be on or after the first date.',
        ]);

        $from = CarbonImmutable::parse($filters['from']);
        $to = CarbonImmutable::parse($filters['to']);
        if ($from->diffInDays($to) >= self::MAX_VISIT_DAYS) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'to' => 'Export at most ' . self::MAX_VISIT_DAYS . ' days of visits at a time.',
            ]);
        }

        $visits = VisitRequest::query()
            ->select('visit_requests.*')
            ->join('visit_schedules', 'visit_schedules.schedule_id', '=', 'visit_requests.schedule_id')
            ->whereDate('visit_schedules.schedule_date', '>=', $from->toDateString())
            ->whereDate('visit_schedules.schedule_date', '<=', $to->toDateString())
            ->when($filters['visit_status'] ?? null, fn ($q, $s) => $q->where('visit_requests.status', $s))
            ->with(['visitor', 'pdl', 'relationship', 'schedule', 'checkins'])
            ->orderBy('visit_schedules.schedule_date')
            ->orderBy('visit_schedules.time_slot_start')
            ->orderBy('visit_requests.visit_request_id')
            ->get();

        $rows = $visits->map(function (VisitRequest $v) {
            $checkIn = $v->checkins->pluck('check_in_time')->filter()->sort()->first();
            $checkOut = $v->checkins->pluck('check_out_time')->filter()->sort()->last();
            $date = $v->schedule?->schedule_date;

            return [
                $v->visit_request_id,
                $date?->toDateString(),
                $date?->format('l'),
                $v->schedule ? substr((string) $v->schedule->time_slot_start, 0, 5) : null,
                $v->schedule ? substr((string) $v->schedule->time_slot_end, 0, 5) : null,
                self::VISIT_STATUSES[$v->status] ?? $v->status,
                $v->is_walk_in ? 'Yes' : 'No',
                $v->visitor?->full_name,
                $v->relationship?->relationshipLabel(),
                $v->pdl?->pdl_number,
                $v->pdl?->full_name,
                $v->pdl?->classificationLabel(),
                $v->assigned_at?->format('Y-m-d H:i'),
                $v->confirmed_at?->format('Y-m-d H:i'),
                $v->cancelled_at?->format('Y-m-d H:i'),
                $v->cancellation_reason,
                $checkIn?->format('Y-m-d H:i'),
                $checkOut?->format('Y-m-d H:i'),
            ];
        });

        return $this->download('visits', [
            'Visit ID', 'Visit Date', 'Day', 'Session Start', 'Session End', 'Status', 'Walk-in',
            'Visitor', 'Relationship', 'PDL Number', 'PDL Name', 'PDL Classification',
            'Requested On', 'Confirmed On', 'Cancelled On', 'Cancellation Reason', 'Checked In', 'Checked Out',
        ], $rows, 'visits', $this->describe([
            'dates' => $from->format('M j, Y') . ' to ' . $to->format('M j, Y'),
            'visit_status' => self::VISIT_STATUSES[$filters['visit_status'] ?? ''] ?? null,
        ]));
    }

    // -----------------------------------------------------------------

    /** "In custody · Dorm 1", or "all" with no filters — for the audit log. */
    private function describe(array $filters): string
    {
        $parts = array_values(array_filter($filters));

        return $parts ? implode(' · ', $parts) : 'all';
    }

    /**
     * Streams the rows as a CSV file. Starts with a UTF-8 BOM so Excel shows
     * ñ and other accents correctly, and is written to the audit log.
     */
    private function download(string $name, array $header, iterable $rows, string $what, string $filters): StreamedResponse
    {
        $rows = collect($rows)->values();

        AuditLog::record('create', 'data_exports', 0,
            mb_substr("Exported {$what} to CSV ({$rows->count()} rows; {$filters})", 0, 255),
            Module::CODE_AUDIT_REPORTING);

        return response()->streamDownload(function () use ($header, $rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, $header);
            foreach ($rows as $row) {
                fputcsv($out, array_map(fn ($value) => self::cell($value), $row));
            }
            fclose($out);
        }, $name . '-' . now()->format('Y-m-d_Hi') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /**
     * Text a spreadsheet would run as a formula (=, +, -, @ first) gets a
     * leading apostrophe, so a name or reason typed as "=HYPERLINK(...)"
     * stays plain text when the file is opened.
     */
    public static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        $text = (string) $value;

        return preg_match('/^[=+\-@\t\r]/', $text) ? "'" . $text : $text;
    }
}
