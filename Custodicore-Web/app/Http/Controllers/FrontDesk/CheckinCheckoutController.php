<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Http\Requests\FrontDesk\CloseUnrecordedExitRequest;
use App\Http\Requests\FrontDesk\ManualCheckInRequest;
use App\Http\Requests\FrontDesk\QrCheckInRequest;
use App\Http\Requests\FrontDesk\ScanQrRequest;
use App\Models\AuditLog;
use App\Models\Module;
use App\Models\QrCode;
use App\Models\VisitCheckin;
use App\Models\VisitRequest;
use App\Models\VisitorId;
use App\Models\VisitSchedule;
use App\Services\VisitGateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Front Desk Check-In / Check-Out
 *
 * Handles:
 * - QR-code based visitor verification
 * - Registered ID verification
 * - Replacement/new ID recording
 * - Manual check-in backup
 * - Visitor check-out
 * - Today's gate history
 *
 * A visit may have a morning and an afternoon session (whole-day visit).
 * Each check-in enters one session (see VisitGateService); a check-out with
 * a later session still ahead is the midday exit and leaves the visit
 * confirmed, the last one completes it.
 */
class CheckinCheckoutController extends Controller
{
    // check_in_officer_id / check_out_officer_id: the signed-in officer.
    use \App\Http\Controllers\Concerns\ResolvesActingStaff;

    private const ACCOUNT_INACTIVE_MESSAGE =
        "This visitor's account is deactivated. Do not admit them; refer them to the Warden.";

    private const PREVIOUS_DAY_CHECKOUT_MESSAGE =
        'This visitor was checked in on a previous day and their exit was never recorded. Use "Close record – exit not recorded" under "Still marked inside from a previous day" instead of checking them out.';

    private const ALREADY_INSIDE_MESSAGE =
        'This visitor is already inside. Switch to Check-Out and record their check-out.';

    public function __construct(
        private VisitGateService $gate
    ) {
    }

    /**
     * Whether the visit's visitor has an account that is switched off
     * (Admin → Visitor Management). Read from the database, not a loaded
     * relation, so a deactivation a moment ago is seen. Check-out is never
     * blocked: someone already inside can always leave.
     */
    private function visitorAccountInactive(VisitRequest $visitRequest): bool
    {
        $accountId = $visitRequest->visitor?->account_id;

        return $accountId !== null
            && \App\Models\Account::whereKey($accountId)->value('status') !== 'active';
    }

    /**
     * Locks the visit's visitor profile row for the rest of the transaction,
     * so check-ins for two different visits of the same visitor run one
     * after the other and the second sees the first's gate record.
     *
     * Call it right after the visit-request lock, before any ordinary
     * (non-locking) read in the transaction: MySQL REPEATABLE READ takes
     * the read snapshot at the first ordinary read, and it must be taken
     * after this lock is granted. Lock order: visit_requests ->
     * visitor_profiles -> qr_codes.
     */
    private function lockVisitor(VisitRequest $visitRequest): void
    {
        if ($visitRequest->visitor_id !== null) {
            \App\Models\VisitorProfile::whereKey($visitRequest->visitor_id)->lockForUpdate()->first();
        }
    }

    /**
     * ---------------------------------------------------------------
     * DISPLAY CHECK-IN / CHECK-OUT PAGE
     * ---------------------------------------------------------------
     */
    public function index(): View
    {
        /*
         * Visitors expected today: not inside now, with a session still
         * to enter (includes a whole-day visitor out for the midday break).
         */
        $expected = $this->expectedToday();

        /*
         * Visitors currently inside the facility.
         */
        $insideNow = VisitCheckin::where('status', 'checked_in')
            ->with([
                'visitRequest.visitor',
                'visitRequest.pdl.activeRestrictions',
                'visitRequest.relationship',
                'visitRequest.schedule',
                'visitRequest.sessionSchedules',
                'visitRequest.checkins',
                'schedule',
                'qrCode',
            ])
            ->orderByDesc('check_in_time')
            ->get();

        /*
         * Visits whose visitor is still inside after the visit's last
         * session ended (Overstayed badge).
         */
        $overstayedVisitIds = $insideNow
            ->filter(fn (VisitCheckin $c) => $c->visitRequest && $this->gate->isOverstayed($c->visitRequest))
            ->pluck('visit_request_id')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();

        /*
         * Today's complete gate history.
         */
        $todayHistory = VisitCheckin::whereDate(
                'check_in_time',
                today()
            )
            ->with([
                'visitRequest.visitor',
                'visitRequest.pdl',
                'visitRequest.relationship',
                'visitRequest.schedule',
                'qrCode',
                'checkInOfficer',
                'checkOutOfficer',
            ])
            ->orderByDesc('check_in_time')
            ->get();

        /*
         * Today's check-outs (the visitor may have entered on an earlier day).
         */
        $todayCheckouts = VisitCheckin::whereDate(
                'check_out_time',
                today()
            )
            ->with([
                'visitRequest.visitor',
                'visitRequest.pdl',
                'visitRequest.relationship',
                'checkInOfficer',
                'checkOutOfficer',
            ])
            ->orderByDesc('check_out_time')
            ->get();

        /*
         * Search lists for the manual (no-QR) check-in and check-out
         * backups, read by frontdesk-checkin.js and the page script.
         * Relations are eager-loaded above and the registered IDs read in
         * one query, so the page's query count does not grow per visitor.
         */
        $registeredIdsByVisitor = $this->registeredIdsByVisitor(
            $expected->pluck('visitor_id')->merge($insideNow->pluck('visitRequest.visitor_id'))
        );

        // Visitors already reported at the gate today (open report) are left
        // out of the manual check-in search: the gate refuses them for the
        // rest of the day, and a second Deny would only duplicate the report.
        $reportedToday = \App\Models\VisitorFlag::openGateReportOn(today())
            ->whereIn('visitor_id', $expected->pluck('visitor_id')->filter()->unique())
            ->pluck('visitor_id')
            ->flip();

        $manualCheckinVisitors = $expected
            ->reject(fn (VisitRequest $visit) => $reportedToday->has($visit->visitor_id))
            ->map(function (VisitRequest $visit) use ($registeredIdsByVisitor) {
            $session = $this->gate->remainingSessions($visit)->first() ?? $visit->schedule;
            $registered = $registeredIdsByVisitor->get($visit->visitor?->visitor_id, collect())->first() ?? [];

            return [
                'visitRequestId' => $visit->visit_request_id,
                'registeredIdType' => $registered['type_label'] ?? 'No verified ID on file',
                'registeredIdStatus' => isset($registered['status']) ? ucfirst($registered['status']) : '—',
                'visitorId' => $visit->visitor?->visitor_id,
                'visitorName' => $visit->visitor?->listName() ?? '—',
                'pdlName' => $visit->pdl?->listName() ?? '—',
                'pdlNumber' => $visit->pdl?->pdl_number ?? '—',
                'scheduleDate' => $session ? Carbon::parse($session->schedule_date)->format('M d, Y') : null,
                'scheduleStart' => $session ? Carbon::parse($session->time_slot_start)->format('H:i') : null,
                'scheduleEnd' => $session ? Carbon::parse($session->time_slot_end)->format('H:i') : null,
            ];
        })->values();

        /*
         * Records still open from an earlier day are closed with "Close
         * record – exit not recorded", never checked out, so they are
         * listed on their own and left out of the manual check-out search.
         */
        [$previousDayInside, $checkoutable] = $insideNow->partition(
            fn (VisitCheckin $c) => $c->isFromPreviousDay()
        );

        $manualCheckoutVisitors = $checkoutable->filter(fn (VisitCheckin $c) => $c->visitRequest)
            ->map(function (VisitCheckin $checkin) use ($overstayedVisitIds, $registeredIdsByVisitor) {
                $visit = $checkin->visitRequest;
                $details = $this->visitDetails($visit, 'Checked in');
                $registered = $registeredIdsByVisitor->get($visit->visitor?->visitor_id, collect())->first() ?? [];
                $surrendered = $this->surrenderedId($checkin);
                $session = $checkin->schedule ?? $visit->schedule;

                return [
                    'checkinId' => $checkin->checkin_id,
                    // For Report Incident (FrontDesk\IncidentReportController).
                    'visitRequestId' => $visit->visit_request_id,
                    'visitorId' => $visit->visitor?->visitor_id,
                    'visitorName' => $visit->visitor?->listName() ?? '—',
                    'pdlName' => $visit->pdl?->listName() ?? '—',
                    'pdlNumber' => $visit->pdl?->pdl_number ?? '—',
                    'relationship' => $details['relationship'],
                    'pdlStatus' => $details['pdl_status'],
                    'building' => $details['building'],
                    'classification' => $details['classification'],
                    'visitStatus' => $details['visit_status'],
                    'scheduleDate' => $session ? Carbon::parse($session->schedule_date)->format('M d, Y') : '—',
                    'scheduleTime' => $session
                        ? Carbon::parse($session->time_slot_start)->format('H:i').' – '
                            .Carbon::parse($session->time_slot_end)->format('H:i')
                            .' ('.ucfirst($this->gate->sessionName($session)).')'
                        : '—',
                    'checkinTime' => $checkin->check_in_time
                        ? Carbon::parse($checkin->check_in_time)->format('M d, Y H:i')
                        : '—',
                    'status' => 'Inside Facility',
                    'overstayed' => in_array((int) $visit->visit_request_id, $overstayedVisitIds, true),
                    'registeredIdType' => $registered['type_label'] ?? '—',
                    'registeredIdStatus' => isset($registered['status']) ? ucfirst($registered['status']) : '—',
                    'idType' => $surrendered['type_label'],
                ];
            })->values();

        return view(
            'frontdesk.checkin-checkout',
            compact(
                'expected',
                'insideNow',
                'todayHistory',
                'todayCheckouts',
                'manualCheckinVisitors',
                'manualCheckoutVisitors',
                'overstayedVisitIds',
                'previousDayInside'
            )
        );
    }

    /**
     * Confirmed visits today whose visitor is not inside and that still have
     * a session to enter. Shared with the Front Desk dashboard.
     *
     * @return \Illuminate\Support\Collection<int, VisitRequest>
     */
    public static function expectedToday()
    {
        $gate = app(VisitGateService::class);

        return VisitRequest::where('status', 'confirmed')
            ->whereHas('schedule', function ($q) {
                $q->whereDate('schedule_date', today());
            })
            ->whereDoesntHave('checkins', fn ($q) => $q->where('status', 'checked_in'))
            ->with([
                'visitor',
                // "On hold" chip: refused at the gate until reviewed.
                'visitor.activeHolds',
                'pdl',
                'schedule',
                'qrCode',
                // Read by remainingSessions() below and on the page, so
                // the list costs no query per visit.
                'checkins',
                'sessionSchedules.rule',
            ])
            ->orderBy('confirmed_at')
            ->get()
            ->filter(fn (VisitRequest $visit) => $gate->remainingSessions($visit)->isNotEmpty())
            ->values();
    }

    /**
     * Schedule block of a scan response for the session being entered.
     */
    private function sessionPayload(VisitRequest $visitRequest, VisitSchedule $session): array
    {
        $date = Carbon::parse($session->schedule_date);
        $start = Carbon::parse($session->time_slot_start)->format('H:i');
        $end = Carbon::parse($session->time_slot_end)->format('H:i');
        $isReentry = $visitRequest->checkins()->exists();
        $name = ucfirst($this->gate->sessionName($session));

        return [
            'date' => $date->format('M d, Y'),
            'start' => $start,
            'end' => $end,
            'session' => $name,
            'is_reentry' => $isReentry,
            'whole_day' => $visitRequest->sessions()->count() > 1,
            'display' => $date->format('M d, Y').' · '.$start.' - '.$end
                .' · '.$name.($isReentry ? ' (re-entry)' : ''),
        ];
    }

    /**
     * Visit details shown on the scan result panels (check-in and
     * check-out): relationship, PDL eligibility, housing, classification
     * and visit status.
     */
    private function visitDetails(VisitRequest $visitRequest, string $visitStatus): array
    {
        $visitRequest->loadMissing(['relationship', 'pdl.activeRestrictions']);
        $pdl = $visitRequest->pdl;

        $pdlStatus = match (true) {
            ! $pdl => '—',
            $pdl->custody_status !== 'active' => ucfirst((string) $pdl->custody_status),
            $pdl->activeRestrictions->isNotEmpty() => 'Restricted',
            default => 'Eligible',
        };

        return [
            'visitor_id' => $visitRequest->visitor?->visitor_id,
            'visitor_verified' => (bool) $visitRequest->visitor?->isVerified(),
            'relationship' => $visitRequest->relationship?->relationshipLabel() ?? '—',
            'pdl_status' => $pdlStatus,
            'building' => $pdl?->cell_block ?: '—',
            'classification' => match ($pdl?->classification) {
                'drug_related' => 'Drug-related',
                'non_drug_related' => 'Non-drug-related',
                default => '—',
            },
            'visit_status' => $visitStatus,
        ];
    }

    /**
     * Decodes a `data:image/jpeg|png;base64,...` ID photo. Returns the image
     * bytes and file extension, or null when it is not a valid JPG/PNG
     * under 5 MB.
     *
     * @return array{contents: string, extension: string}|null
     */
    private function decodeIdPhoto(string $dataUrl): ?array
    {
        if (! preg_match('#^data:image/(jpeg|png);base64,(.+)$#s', $dataUrl, $m)) {
            return null;
        }

        $contents = base64_decode($m[2], true);

        if ($contents === false || strlen($contents) > 5 * 1024 * 1024) {
            return null;
        }

        $info = @getimagesizefromstring($contents);

        if (! $info || ! in_array($info['mime'] ?? null, ['image/jpeg', 'image/png'], true)) {
            return null;
        }

        return [
            'contents' => $contents,
            'extension' => $info['mime'] === 'image/png' ? 'png' : 'jpg',
        ];
    }

    /**
     * Removes a replacement ID photo stored for a check-in that was not
     * saved. A failed delete is only logged: the check-in answer stands.
     */
    private function deleteIdPhoto(?string $path): void
    {
        if ($path === null) {
            return;
        }

        try {
            Storage::disk(VisitorId::DISK)->delete($path);
        } catch (\Throwable $e) {
            Log::warning('Could not delete an unused ID photo: '.$e->getMessage());
        }
    }

    /**
     * The type of ID a visitor surrendered at check-in, with its label.
     * The Front Desk does not record ID numbers.
     *
     * @return array{type: ?string, type_label: string}
     */
    private function surrenderedId(VisitCheckin $checkin): array
    {
        $type = $checkin->id_surrendered_type;

        return [
            'type' => $type,
            'type_label' => $type ? (new VisitorId(['id_type' => $type]))->typeLabel() : '—',
        ];
    }

    /**
     * Visitor's verified IDs, newest first, for the scan result panels.
     */
    private function registeredIds(?int $visitorId): \Illuminate\Support\Collection
    {
        return $this->registeredIdsByVisitor(collect([$visitorId]))->get($visitorId, collect());
    }

    /**
     * registeredIds() for many visitors in one query, keyed by visitor_id
     * (visitors with no verified ID are absent).
     *
     * @return \Illuminate\Support\Collection<int, \Illuminate\Support\Collection<int, array>>
     */
    private function registeredIdsByVisitor(\Illuminate\Support\Collection $visitorIds): \Illuminate\Support\Collection
    {
        $visitorIds = $visitorIds->filter()->unique()->values();

        if ($visitorIds->isEmpty()) {
            return collect();
        }

        return VisitorId::whereIn('visitor_id', $visitorIds)
            ->whereIn('verification_status', ['verified', 'approved'])
            ->orderByDesc('verified_at')
            ->get()
            ->groupBy('visitor_id')
            ->map(fn ($ids) => $ids->map(fn (VisitorId $id) => [
                'id' => $id->visitor_id_doc_id,
                'type' => $id->id_type,
                'type_label' => $id->typeLabel(),
                'status' => $id->verification_status,
                'reason' => $id->reason,
                // From the Records Officer: valid, soon, expired, none or unknown.
                'expiry_state' => $id->expiryState(),
                'expiry_label' => $id->expiryLabel(),
                'expiry_date' => $id->expiry_date?->format('M j, Y'),
            ])->values());
    }

    /**
     * Why the visitor's registered ID (the newest verified one, the one
     * Step 3 compares against) cannot be accepted at the gate: Records has
     * it as expired. Null when it can be accepted or there is none.
     */
    private function registeredIdExpiredMessage(?int $visitorId): ?string
    {
        $registered = $this->registeredIds($visitorId)->first();

        if (! $registered || $registered['expiry_state'] !== 'expired') {
            return null;
        }

        return "The visitor's registered {$registered['type_label']} expired on {$registered['expiry_date']} according to Records. "
            .'Do not accept it. Ask the visitor for another valid ID and choose "No, different ID".';
    }

    /**
     * ---------------------------------------------------------------
     * QR SCANNER
     * ---------------------------------------------------------------
     *
     * This endpoint ONLY verifies the QR code.
     *
     * It does NOT create a check-in.
     * It does NOT mark the QR as used.
     */
    public function scanQr(ScanQrRequest $request): JsonResponse
    {
        // Cleaned and validated by ScanQrRequest.
        $data = $request->validated();

        try {

            $qr = QrCode::where(
                'qr_token',
                $data['qr_token']
            )
                ->with([
                    'visitRequest.visitor',
                    'visitRequest.pdl',
                    'visitRequest.schedule',
                    'visitRequest.checkin',
                ])
                ->first();

            if (! $qr) {
                return response()->json([
                    'success' => false,
                    'message' => 'QR code not recognized.',
                ], 404);
            }

            /*
             * CHECK-OUT SCAN (frontdesk-checkin.js sends mode=checkout).
             *
             * Check-in marks the QR as `used`, so the exit scan must accept
             * a used QR — but only to look up the visitor's ACTIVE check-in.
             * The actual check-out still goes through checkOut(), which
             * re-validates the check-in status.
             */
            if ($request->input('mode') === 'checkout') {
                $visitRequest = $qr->visitRequest;
                $checkin = $visitRequest ? $this->gate->activeCheckin($visitRequest) : null;

                if (! $visitRequest || ! $checkin || $checkin->status !== 'checked_in') {
                    return response()->json([
                        'success' => false,
                        'message' => 'This visitor is not currently checked in.',
                        'status' => $checkin?->status,
                    ], 422);
                }

                if ($checkin->isFromPreviousDay()) {
                    return response()->json([
                        'success' => false,
                        'message' => self::PREVIOUS_DAY_CHECKOUT_MESSAGE,
                        'previous_day' => true,
                    ], 422);
                }

                $registeredIds = $this->registeredIds($visitRequest->visitor?->visitor_id);
                $session = VisitSchedule::find($checkin->schedule_id) ?? $visitRequest->schedule;

                return response()->json([
                    'success' => true,
                    'message' => 'Checked-in visitor found.',
                    'visit_request_id' => $visitRequest->visit_request_id,
                    'checkin_id' => $checkin->checkin_id,
                    'status_label' => 'Inside Facility',
                    'visitor' => [
                        'visitor_id' => $visitRequest->visitor?->visitor_id,
                        'name' => $visitRequest->visitor?->listName() ?? '—',
                        'pdl' => $visitRequest->pdl?->listName() ?? '—',
                        'pdl_number' => $visitRequest->pdl?->pdl_number ?? '—',
                    ],
                    'details' => $this->visitDetails($visitRequest, 'Checked in'),
                    'schedule' => $session ? $this->sessionPayload($visitRequest, $session) : null,
                    'registered_ids' => $registeredIds,
                    'surrendered_id' => $this->surrenderedId($checkin),
                    'checkin' => [
                        'checkin_id' => $checkin->checkin_id,
                        'visitor_name' => $visitRequest->visitor?->listName() ?? '—',
                        'pdl_name' => $visitRequest->pdl?->listName() ?? '—',
                        'pdl_number' => $visitRequest->pdl?->pdl_number ?? '—',
                        'check_in_time' => $checkin->check_in_time
                            ? Carbon::parse($checkin->check_in_time)->format('M d, Y H:i')
                            : null,
                        'id_surrendered_type' => $checkin->id_surrendered_type,
                        'status' => 'checked_in',
                    ],
                ]);
            }

            /*
             * Wrong scan mode: a visitor already inside is told apart before
             * the pass's status and expiry (which a pass shown at the exit
             * fails), so the officer is pointed to check-out.
             */
            if ($qr->visitRequest && $this->gate->activeCheckin($qr->visitRequest)) {
                return response()->json([
                    'success' => false,
                    'message' => self::ALREADY_INSIDE_MESSAGE,
                    'already_inside' => true,
                ], 422);
            }

            /*
             * QR must still be active.
             */
            if ($qr->status !== 'active') {
                return response()->json([
                    'success' => false,
                    'message' => 'This QR code is no longer active.',
                    'status' => $qr->status,
                ], 422);
            }

            /*
             * Check QR expiration.
             */
            if (
                $qr->expires_at &&
                $qr->expires_at->isPast()
            ) {
                $qr->update([
                    'status' => 'expired',
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'This QR code has expired.',
                ], 422);
            }

            $visitRequest = $qr->visitRequest;

            if (! $visitRequest) {
                return response()->json([
                    'success' => false,
                    'message' =>
                        'This QR code is not linked to a valid visit.',
                ], 422);
            }

            /*
             * Only confirmed visits can proceed.
             */
            if ($visitRequest->status !== 'confirmed') {
                return response()->json([
                    'success' => false,
                    'message' => 'This visit is not confirmed.',
                    'visit_status' => $visitRequest->status,
                ], 422);
            }

            /*
             * A deactivated visitor account is refused, even with a pass
             * saved before it was deactivated.
             */
            if ($this->visitorAccountInactive($visitRequest)) {
                return response()->json([
                    'success' => false,
                    'message' => self::ACCOUNT_INACTIVE_MESSAGE,
                ], 422);
            }

            /*
             * The visitor must not be barred or flagged for today. No
             * front-desk override; also stops a same-day re-entry.
             */
            if ($visitorError = $this->gate->visitorBlockedMessage($visitRequest)) {
                return response()->json([
                    'success' => false,
                    'message' => $visitorError,
                ], 422);
            }

            /*
             * The PDL must be in custody with no restriction covering
             * today. No front-desk override.
             */
            if ($pdlError = $this->gate->pdlUnavailableMessage($visitRequest)) {
                return response()->json([
                    'success' => false,
                    'message' => $pdlError,
                ], 422);
            }

            /*
             * Make sure there is a schedule.
             */
            if (
                ! $visitRequest->schedule ||
                ! $visitRequest->schedule->schedule_date
            ) {
                return response()->json([
                    'success' => false,
                    'message' =>
                        'No valid visit schedule was found.',
                ], 422);
            }

            /*
             * QR is only valid for today's scheduled visit.
             */
            $scheduleDate = Carbon::parse(
                $visitRequest->schedule->schedule_date
            );

            if (! $scheduleDate->isToday()) {
                return response()->json([
                    'success' => false,
                    'message' =>
                        'This QR code is not for today\'s visit.',
                    'schedule_date' =>
                        $scheduleDate->format('M d, Y'),
                ], 422);
            }

            /*
             * The visitor may be inside for only one visit at a time.
             */
            if ($elsewhere = $this->gate->visitorInsideElsewhereMessage($visitRequest)) {
                return response()->json([
                    'success' => false,
                    'message' => $elsewhere,
                    'inside_elsewhere' => true,
                ], 422);
            }

            /*
             * The session this entry is for (morning, or the afternoon
             * re-entry of a whole-day visit).
             */
            [$session, $sessionError] = $this->gate->enterableSession($visitRequest);

            if (! $session) {
                return response()->json([
                    'success' => false,
                    'message' => $sessionError,
                ], 422);
            }

            /*
             * Get visitor's registered IDs.
             */
            $registeredIds = $this->registeredIds($visitRequest->visitor?->visitor_id);

            return response()->json([
                'success' => true,

                'message' =>
                    'QR code verified successfully.',

                'visit_request_id' =>
                    $visitRequest->visit_request_id,

                'qr_code_id' =>
                    $qr->qr_code_id,

                'visitor' => [
                    'visitor_id' =>
                        $visitRequest->visitor?->visitor_id,

                    'name' =>
                        $visitRequest->visitor?->listName() ?? '—',

                    'pdl' =>
                        $visitRequest->pdl?->listName() ?? '—',

                    'pdl_number' =>
                        $visitRequest->pdl?->pdl_number ?? '—',
                ],

                /*
                 * Registered ID information.
                 */
                'registered_ids' =>
                    $registeredIds,

                'schedule' =>
                    $this->sessionPayload($visitRequest, $session),

                'details' =>
                    $this->visitDetails($visitRequest, 'Confirmed'),

                'checkin' => null,
            ]);

        } catch (\Throwable $e) {

            Log::error(
                'QR verification failed: ' .
                $e->getMessage()
            );

            return response()->json([
                'success' => false,
                'message' =>
                    'Could not process the QR code. Please scan again, or use Manual Check-In if it keeps failing.',
            ], 500);
        }
    }

    /**
     * ---------------------------------------------------------------
     * CONFIRM QR CHECK-IN
     * ---------------------------------------------------------------
     *
     * This method:
     *
     * 1. Re-validates the QR
     * 2. Checks the visitor's ID
     * 3. Optionally records a replacement/new ID
     * 4. Creates the check-in
     * 5. Marks QR as used
     *
     * IMPORTANT:
     *
     * A replacement/new ID is NOT automatically verified.
     *
     * It is stored as pending verification for the Records Officer.
     */
    public function confirmQrCheckIn(
        QrCheckInRequest $request
    ): JsonResponse {

        // Cleaned and validated by QrCheckInRequest (a different ID requires its type and reason).
        $data = $request->validated();

        $staffId = $this->actingStaffId();
        if ($staffId === null) {
            return response()->json([
                'success' => false,
                'message' => self::NO_STAFF_PROFILE_MESSAGE,
            ], 403);
        }

        $newIdPhoto = null;

        if ($data['id_match_status'] === 'replaced' && ! empty($data['new_id_photo'])) {
            $newIdPhoto = $this->decodeIdPhoto($data['new_id_photo']);

            if (! $newIdPhoto) {
                return response()->json([
                    'success' => false,
                    'message' => 'The ID photo could not be read. Retake it as a JPG or PNG image under 5 MB, or remove it.',
                ], 422);
            }
        }

        /*
         * A replacement ID photo is stored before the transaction, not
         * while it holds the visit and visitor locks (a slow storage write
         * would hold them), and deleted again unless the check-in is saved.
         */
        $photoPath = null;

        try {

            $qr = QrCode::where(
                'qr_token',
                $data['qr_token']
            )->first();

            if (! $qr) {
                return response()->json([
                    'success' => false,
                    'message' =>
                        'QR code not recognized.',
                ], 404);
            }

            if ($data['id_match_status'] === 'replaced' && $newIdPhoto) {
                $photoPath = 'visitor-ids/'.Str::random(40).'.'.$newIdPhoto['extension'];
                Storage::disk(VisitorId::DISK)->put($photoPath, $newIdPhoto['contents']);
            }

            /*
             * Validate and check in under a lock on the visit, then its
             * visitor, then its QR (check-out locks the visit first too).
             * A repeated or concurrent request for the same visit waits
             * here and is re-validated against what the first one wrote.
             * Up to 3 attempts: a deadlock is retried rather than shown to
             * the officer as an error.
             */
            $result = DB::transaction(function () use ($qr, $data, $staffId, $photoPath) {

                $visitRequest = VisitRequest::lockForUpdate()
                    ->find($qr->visit_request_id);

                /*
                 * The visitor lock MUST come before the first ordinary
                 * (non-locking) read of this transaction. Under MySQL
                 * REPEATABLE READ the read snapshot is taken at that first
                 * ordinary read, so taking it after this lock is granted
                 * means a check-in of the same visitor on another visit,
                 * committed while we waited, is seen by
                 * visitorInsideElsewhereMessage() below.
                 */
                if ($visitRequest) {
                    $this->lockVisitor($visitRequest);
                }

                $qr = QrCode::lockForUpdate()
                    ->find($qr->qr_code_id);

                /*
                 * Already inside: checked before the pass's status and
                 * expiry, so the officer is pointed to check-out.
                 */
                if ($visitRequest && $this->gate->activeCheckin($visitRequest)) {
                    return response()->json([
                        'success' => false,
                        'message' => self::ALREADY_INSIDE_MESSAGE,
                        'already_inside' => true,
                    ], 422);
                }

                /*
                 * QR must still be active.
                 */
                if (! $qr || $qr->status !== 'active') {
                    return response()->json([
                        'success' => false,
                        'message' =>
                            'This QR code is no longer active.',
                    ], 422);
                }

                /*
                 * Check expiration.
                 */
                if (
                    $qr->expires_at &&
                    $qr->expires_at->isPast()
                ) {
                    $qr->update([
                        'status' => 'expired',
                    ]);

                    return response()->json([
                        'success' => false,
                        'message' =>
                            'This QR code has expired.',
                    ], 422);
                }

                if (! $visitRequest) {
                    return response()->json([
                        'success' => false,
                        'message' =>
                            'This QR code is not linked to a valid visit.',
                    ], 422);
                }

                /*
                 * Visit must still be confirmed.
                 */
                if ($visitRequest->status !== 'confirmed') {
                    return response()->json([
                        'success' => false,
                        'message' =>
                            'This visit is no longer confirmed.',
                    ], 422);
                }

                /*
                 * Re-checked under the lock: the account may have been
                 * deactivated after the scan.
                 */
                if ($this->visitorAccountInactive($visitRequest)) {
                    return response()->json([
                        'success' => false,
                        'message' => self::ACCOUNT_INACTIVE_MESSAGE,
                    ], 422);
                }

                /*
                 * Re-checked under the lock: the visitor may have been
                 * flagged after the scan. No override.
                 */
                if ($visitorError = $this->gate->visitorBlockedMessage($visitRequest)) {
                    return response()->json([
                        'success' => false,
                        'message' => $visitorError,
                    ], 422);
                }

                /*
                 * Re-checked under the lock: the PDL may have left custody
                 * or been restricted after the scan. No override.
                 */
                if ($pdlError = $this->gate->pdlUnavailableMessage($visitRequest)) {
                    return response()->json([
                        'success' => false,
                        'message' => $pdlError,
                    ], 422);
                }

                /*
                 * Validate today's schedule.
                 */
                if (
                    ! $visitRequest->schedule ||
                    ! $visitRequest->schedule->schedule_date
                ) {
                    return response()->json([
                        'success' => false,
                        'message' =>
                            'No valid visit schedule was found.',
                    ], 422);
                }

                $scheduleDate = Carbon::parse(
                    $visitRequest->schedule->schedule_date
                );

                if (! $scheduleDate->isToday()) {
                    return response()->json([
                        'success' => false,
                        'message' =>
                            'This visit is not scheduled for today.',
                    ], 422);
                }

                /*
                 * The visitor may be inside for only one visit at a time
                 * (the visitor row was locked at the top of this
                 * transaction).
                 */
                if ($elsewhere = $this->gate->visitorInsideElsewhereMessage($visitRequest)) {
                    return response()->json([
                        'success' => false,
                        'message' => $elsewhere,
                        'inside_elsewhere' => true,
                    ], 422);
                }

                /*
                 * A session that already has a gate record (checked
                 * out or not) is never offered again.
                 */
                [$session, $sessionError] = $this->gate->enterableSession($visitRequest);

                if (! $session) {
                    return response()->json([
                        'success' => false,
                        'message' => $sessionError,
                    ], 422);
                }

                /*
                 * "Yes, same ID" is refused when Records has the registered
                 * ID as expired; "Registered ID expired" is only a reason
                 * when it really is.
                 */
                $expiredMessage = $this->registeredIdExpiredMessage($visitRequest->visitor?->visitor_id);

                if ($data['id_match_status'] === 'matched' && $expiredMessage) {
                    return response()->json([
                        'success' => false,
                        'message' => $expiredMessage,
                        'registered_id_expired' => true,
                    ], 422);
                }

                if (($data['new_id_reason'] ?? null) === 'registered_expired' && ! $expiredMessage) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Records does not have the registered ID as expired. Choose another reason for the different ID.',
                    ], 422);
                }

                /*
                 * ---------------------------------------------------
                 * SAVE REPLACEMENT ID
                 * ---------------------------------------------------
                 *
                 * The new ID is stored under the same visitor.
                 *
                 * It is NOT automatically verified.
                 *
                 * Records Officer will review it later.
                 */
                if (
                    $data['id_match_status'] === 'replaced'
                ) {

                    VisitorId::create([
                        'visitor_id' =>
                            $visitRequest->visitor?->visitor_id,

                        'id_type' =>
                            $data['new_id_type'],

                        'id_number' =>
                            'PENDING',

                        'file_path' =>
                            $photoPath,

                        /*
                         * IMPORTANT:
                         *
                         * Front Desk records the ID but does not
                         * approve it.
                         */
                        'verification_status' =>
                            'pending',

                        'reason' =>
                            $data['new_id_reason'],

                        // As read off the card by the officer; Records checks it.
                        'expiry_date' =>
                            $data['new_id_expiry_date'] ?? null,

                        'no_expiry' =>
                            (bool) ($data['new_id_no_expiry'] ?? false),

                        'verified_by' =>
                            null,

                        'verified_at' =>
                            null,
                    ]);
                }

                /*
                 * ---------------------------------------------------
                 * ACTUAL CHECK-IN
                 * ---------------------------------------------------
                 *
                 * Always a new gate record: the session was checked
                 * above to have none, so an existing (checked-out)
                 * record is never overwritten and reopened. The unique
                 * (visit_request_id, schedule_id) index backs this up.
                 */
                $checkin = VisitCheckin::create([
                    'visit_request_id' =>
                        $visitRequest->visit_request_id,

                    'schedule_id' =>
                        $session->schedule_id,

                    'qr_code_id' =>
                        $qr->qr_code_id,

                    'id_surrendered_type' =>
                        $data['id_surrendered_type'],

                    'id_surrender_time' =>
                        now(),

                    'check_in_time' =>
                        now(),

                    'check_in_officer_id' =>
                        $staffId,

                    'verification_method' =>
                        'qr_scan',

                    'override_reason' =>
                        $data['id_match_status'] === 'replaced'
                            ? $data['new_id_reason']
                            : null,

                    'status' =>
                        'checked_in',
                ]);

                /*
                 * Mark QR as used once no later session is left to enter.
                 * A whole-day visitor keeps the same QR for the afternoon
                 * re-entry.
                 */
                if ($this->gate->isLastSession($visitRequest, $session)) {
                    $qr->update([
                        'status' => 'used',
                    ]);
                }

                return [$visitRequest, $checkin, $session];
            }, 3);

            /*
             * A failed check returned its error response.
             */
            if ($result instanceof JsonResponse) {
                $this->deleteIdPhoto($photoPath);

                return $result;
            }

            [$visitRequest, $checkin, $session] = $result;

            // Saved with the check-in: never deleted from here on.
            $photoPath = null;

            $sessionName = $this->gate->sessionName($session);

            /*
             * Audit trail (written once the check-in is committed).
             */
            try {

                AuditLog::record(
                    'check_in',
                    'visit_checkins',
                    $checkin->checkin_id,

                    "QR checked in visitor {$visitRequest->visitor?->full_name} for visit request #{$visitRequest->visit_request_id} ({$sessionName})",

                    Module::CODE_CHECKIN_CHECKOUT
                );

                /*
                 * Additional audit record if a replacement ID
                 * was submitted.
                 */
                if (
                    $data['id_match_status'] === 'replaced'
                ) {

                    AuditLog::record(
                        'visitor_id_update',
                        'visitor_ids',
                        null,

                        "Replacement ID submitted for visitor {$visitRequest->visitor?->full_name}. Reason: {$data['new_id_reason']}. Awaiting Records Officer verification.",

                        Module::CODE_CHECKIN_CHECKOUT
                    );
                }

            } catch (\Throwable $e) {

                Log::warning(
                    'Audit log write failed: ' .
                    $e->getMessage()
                );
            }

            /*
             * Return success.
             */
            return response()->json([
                'success' => true,

                'message' =>
                    $data['id_match_status'] === 'replaced'
                        ? 'Visitor checked in. The replacement ID has been recorded and is pending Records Officer verification.'
                        : 'Visitor checked in successfully.',

                'visitor' => [
                    'name' =>
                        $visitRequest->visitor?->listName() ?? '—',

                    'pdl' =>
                        $visitRequest->pdl?->listName() ?? '—',

                    'pdl_number' =>
                        $visitRequest->pdl?->pdl_number ?? '—',
                ],

                'checkin' => [
                    'id' =>
                        $checkin->checkin_id,

                    'time' =>
                        $checkin->check_in_time?->format(
                            'H:i'
                        ),

                    'method' =>
                        'QR Scan',

                    'session' =>
                        ucfirst($sessionName),
                ],

                'new_id_pending' =>
                    $data['id_match_status'] === 'replaced',
            ]);

        } catch (\Throwable $e) {

            $this->deleteIdPhoto($photoPath);

            Log::error(
                'QR check-in confirmation failed: ' .
                $e->getMessage()
            );

            return response()->json([
                'success' => false,
                'message' =>
                    'Could not complete the check-in. Please try again, or contact the system administrator if it keeps happening.',
            ], 500);
        }
    }

    /**
     * ---------------------------------------------------------------
     * MANUAL CHECK-IN BACKUP
     * ---------------------------------------------------------------
     */
    public function checkIn(
        ManualCheckInRequest $request,
        VisitRequest $visitRequest
    ): RedirectResponse {

        // Cleaned and validated by ManualCheckInRequest.
        $data = $request->validated();

        $staffId = $this->actingStaffId();
        if ($staffId === null) {
            return back()->with('error', self::NO_STAFF_PROFILE_MESSAGE);
        }

        try {

            /*
             * Validate and check in under a lock on the visit, then its
             * visitor, then its QR (check-out locks the visit first too),
             * so a repeated or concurrent request re-validates against
             * what the first one wrote.
             */
            $result = DB::transaction(function () use ($visitRequest, $data, $staffId) {

                $visitRequest = VisitRequest::lockForUpdate()
                    ->findOrFail($visitRequest->visit_request_id);

                /*
                 * The visitor lock MUST come before the first ordinary
                 * (non-locking) read of this transaction. Under MySQL
                 * REPEATABLE READ the read snapshot is taken at that first
                 * ordinary read, so taking it after this lock is granted
                 * means a check-in of the same visitor on another visit,
                 * committed while we waited, is seen by
                 * visitorInsideElsewhereMessage() below.
                 */
                $this->lockVisitor($visitRequest);

                /*
                 * Only confirmed visits.
                 */
                if ($visitRequest->status !== 'confirmed') {
                    return back()->with(
                        'error',
                        'This visit is not confirmed.'
                    );
                }

                /*
                 * Make sure the visit is scheduled for today.
                 */
                if (
                    ! $visitRequest->schedule ||
                    ! $visitRequest->schedule->schedule_date
                ) {
                    return back()->with(
                        'error',
                        'No valid visit schedule was found.'
                    );
                }

                if (
                    ! Carbon::parse(
                        $visitRequest->schedule->schedule_date
                    )->isToday()
                ) {
                    return back()->with(
                        'error',
                        'This visit is not scheduled for today.'
                    );
                }

                /*
                 * Prevent duplicate check-in.
                 */
                if ($this->gate->activeCheckin($visitRequest)) {
                    return back()->with(
                        'error',
                        self::ALREADY_INSIDE_MESSAGE
                    );
                }

                /*
                 * The visitor may be inside for only one visit at a time
                 * (the visitor row was locked at the top of this
                 * transaction).
                 */
                if ($elsewhere = $this->gate->visitorInsideElsewhereMessage($visitRequest)) {
                    return back()->with('error', $elsewhere);
                }

                /*
                 * A session that already has a gate record (checked
                 * out or not) is never offered again.
                 */
                [$session, $sessionError] = $this->gate->enterableSession($visitRequest);

                if (! $session) {
                    return back()->with(
                        'error',
                        $sessionError
                    );
                }

                /*
                 * Make sure visitor exists.
                 */
                if (! $visitRequest->visitor) {
                    return back()->with(
                        'error',
                        'No visitor profile is linked to this visit.'
                    );
                }

                if ($this->visitorAccountInactive($visitRequest)) {
                    return back()->with('error', self::ACCOUNT_INACTIVE_MESSAGE);
                }

                /*
                 * The visitor must not be barred or flagged for today.
                 * No override, manual check-in included.
                 */
                if ($visitorError = $this->gate->visitorBlockedMessage($visitRequest)) {
                    return back()->with('error', $visitorError);
                }

                /*
                 * The PDL must be in custody with no restriction covering
                 * today. No override, manual check-in included.
                 */
                if ($pdlError = $this->gate->pdlUnavailableMessage($visitRequest)) {
                    return back()->with('error', $pdlError);
                }

                /*
                 * The surrendered ID must not be the registered ID that
                 * Records has as expired.
                 */
                $registered = $this->registeredIds($visitRequest->visitor->visitor_id)->first();

                if (
                    $registered
                    && $registered['type'] === $data['id_surrendered_type']
                    && ($expiredMessage = $this->registeredIdExpiredMessage($visitRequest->visitor->visitor_id))
                ) {
                    return back()->with('error', str_replace(
                        'choose "No, different ID"',
                        'select that ID type instead',
                        $expiredMessage
                    ));
                }

                /*
                 * ---------------------------------------------------
                 * SAVE REPLACEMENT ID
                 * ---------------------------------------------------
                 */
                if (
                    ($data['id_match_status'] ?? null) === 'replaced'
                ) {

                    VisitorId::create([
                        'visitor_id' =>
                            $visitRequest->visitor->visitor_id,

                        'id_type' =>
                            $data['new_id_type'],

                        'id_number' =>
                            'PENDING',

                        'file_path' =>
                            null,

                        'verification_status' =>
                            'pending',

                        'reason' =>
                            $data['new_id_reason'],

                        'verified_by' =>
                            null,

                        'verified_at' =>
                            null,
                    ]);
                }

                /*
                 * Make sure visitor has a QR record.
                 */
                $qr = $visitRequest->qrCode()->lockForUpdate()->first()
                    ?? QrCode::generateFor($visitRequest);

                /*
                 * Always a new gate record: the session was checked
                 * above to have none, so an existing (checked-out)
                 * record is never overwritten and reopened. The unique
                 * (visit_request_id, schedule_id) index backs this up.
                 */
                $checkin = VisitCheckin::create([
                    'visit_request_id' =>
                        $visitRequest->visit_request_id,

                    'schedule_id' =>
                        $session->schedule_id,

                    'qr_code_id' =>
                        $qr->qr_code_id,

                    'id_surrendered_type' =>
                        $data['id_surrendered_type'] ?? null,

                    'id_surrender_time' =>
                        ! empty(
                            $data['id_surrendered_type']
                        )
                            ? now()
                            : null,

                    'check_in_time' =>
                        now(),

                    'check_in_officer_id' =>
                        $staffId,

                    'verification_method' =>
                        $data['verification_method']
                        ?? 'manual_override',

                    'override_reason' =>
                        ($data['id_match_status'] ?? null) === 'replaced'
                            ? $data['new_id_reason']
                            : (
                                $data['override_reason']
                                ?? 'Manual Front Desk check-in'
                            ),

                    'status' =>
                        'checked_in',
                ]);

                /*
                 * Mark QR as used once no later session is left to enter.
                 */
                if (
                    $qr->status !== 'used' &&
                    $this->gate->isLastSession($visitRequest, $session)
                ) {
                    $qr->update([
                        'status' => 'used',
                    ]);
                }

                return [$checkin, $session];
            }, 3); // up to 3 attempts: a deadlock is retried, not shown as an error

            /*
             * A failed check returned its error redirect.
             */
            if ($result instanceof RedirectResponse) {
                return $result;
            }

            [$checkin, $session] = $result;

        } catch (\Throwable $e) {

            Log::error(
                'Manual check-in failed: ' .
                $e->getMessage()
            );

            return back()->with(
                'error',
                'Could not check this visitor in. Please try again, or contact the system administrator if it keeps happening.'
            );
        }

        /*
         * Audit trail.
         */
        try {

            AuditLog::record(
                'check_in',
                'visit_checkins',
                $checkin->checkin_id,

                "Manually checked in visitor {$visitRequest->visitor?->full_name} for visit request #{$visitRequest->visit_request_id} ({$this->gate->sessionName($session)}). "
                    .'Surrendered '.(new VisitorId(['id_type' => $data['id_surrendered_type']]))->typeLabel().". Reason: {$data['override_reason']}",

                Module::CODE_CHECKIN_CHECKOUT
            );

        } catch (\Throwable $e) {

            Log::warning(
                'Audit log write failed: ' .
                $e->getMessage()
            );
        }

        return redirect()
            ->route('frontdesk.checkin-checkout')
            ->with(
                'status',
                'Visitor checked in manually.'
            );
    }

    /**
     * ---------------------------------------------------------------
     * CHECK OUT
     * ---------------------------------------------------------------
     */
    public function checkOut(
        VisitCheckin $checkin
    ): RedirectResponse {

        $staffId = $this->actingStaffId();
        if ($staffId === null) {
            return back()->with('error', self::NO_STAFF_PROFILE_MESSAGE);
        }

        try {

            /*
             * Check out in one transaction under a lock on the visit,
             * then this gate record (the same order as check-in). A
             * repeated or concurrent check-out waits here, then finds
             * the record already checked out and changes nothing.
             */
            $result = DB::transaction(function () use ($checkin, $staffId) {

                $visitRequest = VisitRequest::lockForUpdate()
                    ->find($checkin->visit_request_id);

                $checkin = VisitCheckin::lockForUpdate()
                    ->find($checkin->checkin_id);

                /*
                 * Prevent checking out an already completed visit.
                 */
                if (! $checkin || $checkin->status !== 'checked_in') {
                    return back()->with(
                        'error',
                        'This visitor is not currently checked in.'
                    );
                }

                /*
                 * A record left open from an earlier day: the visitor
                 * left without a recorded exit, so a check-out now would
                 * record a false exit time.
                 */
                if ($checkin->isFromPreviousDay()) {
                    return back()->with('error', self::PREVIOUS_DAY_CHECKOUT_MESSAGE);
                }

                /*
                 * Leaving with a later session of the visit still ahead is
                 * the midday exit: the visit stays confirmed and the same QR
                 * admits the visitor again for the afternoon session.
                 */
                $temporaryExit = $visitRequest
                    && $this->gate->hasReturnSession($visitRequest, $checkin);

                $checkin->update([
                    'check_out_time' =>
                        now(),

                    'check_out_officer_id' =>
                        $staffId,

                    /*
                     * Return the surrendered ID.
                     */
                    'id_returned_time' =>
                        now(),

                    'status' =>
                        'checked_out',
                ]);

                /*
                 * Final check-out completes the visit and retires its QR.
                 */
                if ($visitRequest && ! $temporaryExit) {
                    $visitRequest->update([
                        'status' =>
                            'completed',
                    ]);

                    $visitRequest->qrCode()
                        ->where('status', 'active')
                        ->update(['status' => 'used']);
                }

                return [$checkin, $visitRequest, $temporaryExit];
            }, 3); // up to 3 attempts: a deadlock is retried, not shown as an error

            /*
             * A failed check returned its error redirect.
             */
            if ($result instanceof RedirectResponse) {
                return $result;
            }

            [$checkin, $visitRequest, $temporaryExit] = $result;

        } catch (\Throwable $e) {

            Log::error(
                'Check-out failed: ' .
                $e->getMessage()
            );

            return back()->with(
                'error',
                'Could not check this visitor out. Please try again, or contact the system administrator if it keeps happening.'
            );
        }

        /*
         * Audit trail.
         */
        try {

            AuditLog::record(
                'check_out',
                'visit_checkins',
                $checkin->checkin_id,

                $temporaryExit
                    ? "Visitor {$visitRequest->visitor?->full_name} exited for the midday break (visit request #{$visitRequest->visit_request_id} continues in the afternoon session)"
                    : "Checked out visitor {$checkin->visitRequest?->visitor?->full_name}",

                Module::CODE_CHECKIN_CHECKOUT
            );

        } catch (\Throwable $e) {

            Log::warning(
                'Audit log write failed: ' .
                $e->getMessage()
            );
        }

        return redirect()
            ->route('frontdesk.checkin-checkout')
            ->with(
                'status',
                $temporaryExit
                    ? 'Visitor exited for the midday break. The same QR pass admits them for the afternoon session.'
                    : 'Visitor checked out successfully.'
            );
    }

    /**
     * ---------------------------------------------------------------
     * CLOSE RECORD – EXIT NOT RECORDED
     * ---------------------------------------------------------------
     *
     * For a visitor still marked inside after the visit's last session
     * ended because nobody recorded their check-out. This is NOT a
     * check-out: no exit was witnessed, so check_out_time,
     * check_out_officer_id and id_returned_time stay empty. The gate
     * record becomes `exit_unrecorded`, the visit is completed and its QR
     * retired, and the audit log keeps who closed it, why, and whether the
     * visitor's surrendered ID is still at the desk. Password-confirmed
     * (`reauth`). The nightly job never does this on its own.
     */
    public function closeUnrecordedExit(
        CloseUnrecordedExitRequest $request,
        VisitCheckin $checkin
    ): RedirectResponse {

        $data = $request->validated();

        if ($this->actingStaffId() === null) {
            return back()->with('error', self::NO_STAFF_PROFILE_MESSAGE);
        }

        try {

            /*
             * Same lock order as check-in and check-out: the visit, then
             * this gate record. A repeated or concurrent request waits,
             * then finds the record no longer inside and changes nothing.
             */
            $result = DB::transaction(function () use ($checkin, $data) {

                $visitRequest = VisitRequest::lockForUpdate()
                    ->find($checkin->visit_request_id);

                $checkin = VisitCheckin::lockForUpdate()
                    ->find($checkin->checkin_id);

                if (! $checkin || ! $checkin->isCheckedIn() || ! $visitRequest) {
                    return back()->with('error', 'This visitor is not marked inside any more.');
                }

                /*
                 * Only once the visit's last session has ended: during the
                 * visit the visitor may really be inside.
                 */
                if (! $checkin->isFromPreviousDay() && ! $this->gate->isOverstayed($visitRequest)) {
                    return back()->with(
                        'error',
                        'This record can only be closed after the visit\'s last session has ended. If the visitor is leaving now, record their check-out instead.'
                    );
                }

                $checkin->update([
                    'status' => VisitCheckin::STATUS_EXIT_UNRECORDED,
                ]);

                /*
                 * The last session has ended, so no session is left to
                 * enter: the visit is over, as after a final check-out.
                 */
                if ($visitRequest->status === 'confirmed') {
                    $visitRequest->update(['status' => 'completed']);
                }

                $visitRequest->qrCode()
                    ->where('status', 'active')
                    ->update(['status' => 'used']);

                /*
                 * Written in the same transaction: the record is never
                 * closed without its explanation. The reason comes before
                 * the visitor's name so a long entry loses the name (the
                 * visit number already identifies it), not the reason.
                 */
                AuditLog::record(
                    'update',
                    'visit_checkins',
                    $checkin->checkin_id,
                    Str::limit(
                        "Closed record – exit not recorded (visit #{$visitRequest->visit_request_id}, checked in "
                            .($checkin->check_in_time?->format('M j, Y H:i') ?? '—').'). '
                            .'Surrendered ID still at desk: '.$data['id_at_desk'].'. '
                            ."Reason: {$data['reason']}. "
                            .'Visitor: '.($visitRequest->visitor?->listName() ?? '—'),
                        255,
                        ''
                    ),
                    Module::CODE_CHECKIN_CHECKOUT
                );

                return $checkin;
            }, 3); // up to 3 attempts: a deadlock is retried, not shown as an error

            if ($result instanceof RedirectResponse) {
                return $result;
            }

        } catch (\Throwable $e) {

            Log::error('Closing a record without a check-out failed: '.$e->getMessage());

            return back()->with(
                'error',
                'Could not close this record. Please try again, or contact the system administrator if it keeps happening.'
            );
        }

        return back()->with(
            'status',
            $data['id_at_desk'] === 'yes'
                ? 'Record closed – exit not recorded. The visitor\'s ID is still at the desk: keep it for collection.'
                : 'Record closed – exit not recorded.'
        );
    }
}