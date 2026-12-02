<?php

namespace App\Services;

use App\Http\Controllers\Api\VisitorPhotoController;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Module;
use App\Models\Pdl;
use App\Models\RelationshipDocument;
use App\Models\Role;
use App\Models\VisitorId;
use App\Models\VisitorPdlRelationship;
use App\Models\VisitorProfile;
use App\Models\VisitRequest;
use App\Models\WalkInAssessment;
use Carbon\CarbonImmutable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Walk-in visitors: people without a phone (or who can't use the app),
 * registered at the Front Desk. The walk-in visit runs in six phases:
 *
 *   1. Front Desk: finds the visitor (or registers them — exactly what the
 *      app's registration creates: a Visitor account, a pending profile, the
 *      government ID and the relationship documents) and selects the PDL
 *      from a partial-name search.
 *   2. Front Desk: chooses a date and session from those Records opened
 *      (openSlots()), checked against capacity and the booking rules.
 *   3. Records Officer: reviews the visitor, the ID and relationship
 *      documents and the PDL's eligibility, then approves or rejects ONCE
 *      (assess()).
 *   4. System: approval books the chosen session in the same transaction
 *      (same checks as an app request, VisitAssignmentService), confirmed at
 *      once; if it cannot be booked, nothing is approved.
 *   5–6. Front Desk: manual check-in and check-out (CheckinCheckoutController).
 *
 * Each arrival is a walk-in assessment (WalkInAssessment) holding the
 * purpose, the PDL and session chosen, and the Records decision.
 */
class WalkInService
{
    public function __construct(
        private readonly VisitAssignmentService $assignments,
        private readonly ScheduleAvailabilityService $availability,
    ) {}

    /** How far ahead (days, today included) the Front Desk can choose a session. */
    public const SLOT_DAYS = 14;

    /** Why a session Records opened cannot be chosen, for the Front Desk. */
    public const SLOT_REASONS = [
        ScheduleAvailabilityService::REASON_FULL => 'Full',
        ScheduleAvailabilityService::REASON_WEEKLY_LIMIT => 'Weekly visit limit reached',
        ScheduleAvailabilityService::REASON_DAILY_LIMIT => 'Already has a visit that day',
        ScheduleAvailabilityService::REASON_ALREADY_SCHEDULED => 'Already booked with this PDL that day',
        ScheduleAvailabilityService::REASON_PDL_UNAVAILABLE => 'PDL not available for visits',
    ];

    /**
     * @param  array{full_name:string,first_name:string,last_name:string,date_of_birth:string,gender:string,address?:?string,contact_number?:?string,email?:?string,
     *               guardian_full_name?:?string,guardian_relationship?:?string,guardian_contact_number?:?string,
     *               pdl_id:int,requested_date:string,requested_start_times:array<int,string>,
     *               visit_purpose:string,relationship_type:string,has_children_together?:?bool,
     *               id_type?:?string}  $data
     * @param  array<string, UploadedFile>  $documents  relationship documents by requirement key
     */
    public function register(array $data, UploadedFile $photo, ?UploadedFile $governmentId, array $documents, int $staffId): VisitorProfile
    {
        $pdl = Pdl::findOrFail($data['pdl_id']);

        // Written once, before the transaction: a rollback cannot remove files.
        $photoPath = VisitorPhotoController::storeFile($photo);
        $stored = [];

        try {
            return DB::transaction(function () use ($data, $pdl, $photoPath, $governmentId, $documents, $staffId, &$stored) {
                $now = now();

                // No usable password: the visitor signs in only after claiming
                // the account with a password reset (needs an email on file).
                $account = Account::create([
                    'role_id' => Role::where('role_name', 'Visitor')->firstOrFail()->role_id,
                    'username' => $this->uniqueUsername($data['full_name']),
                    'email' => $data['email'] ?? null,
                    'password_hash' => Hash::make(Str::random(64)),
                    'status' => 'active',
                    // The officer confirms the visitor agreed at the desk.
                    'terms_accepted_at' => $now,
                    'privacy_accepted_at' => $now,
                    'consent_version' => (string) config('legal.version'),
                ]);

                $type = $data['relationship_type'];
                $hint = VisitorPdlRelationship::TYPE_LABELS[$type] ?? $type;
                if ($type === 'live_in_partner' && isset($data['has_children_together'])) {
                    $hint .= $data['has_children_together'] ? ' (has children together)' : ' (no children together)';
                }

                $profile = VisitorProfile::create([
                    'account_id' => $account->account_id,
                    'full_name' => $data['full_name'],
                    'first_name' => $data['first_name'],
                    'middle_name' => $data['middle_name'] ?? null,
                    'last_name' => $data['last_name'],
                    'suffix' => $data['suffix'] ?? null,
                    'date_of_birth' => $data['date_of_birth'],
                    'gender' => $data['gender'],
                    'address' => $data['address'] ?? null,
                    'contact_number' => ($data['contact_number'] ?? null) ?: 'N/A',
                    'guardian_full_name' => $data['guardian_full_name'] ?? null,
                    'guardian_relationship' => $data['guardian_relationship'] ?? null,
                    'guardian_contact_number' => $data['guardian_contact_number'] ?? null,
                    'relationship_hint' => $hint,
                    // The PDL the desk selected; the Record Officer still
                    // verifies the relationship before it is linked.
                    'intended_pdl_name' => $pdl->full_name,
                    'intended_pdl_number' => $pdl->pdl_number,
                    'verification_status' => 'pending',
                    'registered_via' => 'walk_in',
                    'walk_in_registered_by' => $staffId,
                ]);

                if ($governmentId) {
                    $stored[] = $path = $governmentId->store('visitor-ids', VisitorId::DISK);
                    VisitorId::create([
                        'visitor_id' => $profile->visitor_id,
                        'id_type' => $data['id_type'],
                        'id_number' => 'PENDING', // The Front Desk does not record ID numbers.
                        'file_path' => $path,
                        'verification_status' => 'pending',
                    ]);
                }

                // Kept on the visitor until the Record Officer links the PDL,
                // exactly like documents sent with an app registration.
                foreach ($documents as $key => $file) {
                    $stored[] = $path = $file->store('relationship-documents', 'local');
                    RelationshipDocument::create([
                        'relationship_id' => null,
                        'visitor_id' => $profile->visitor_id,
                        'requirement_key' => $key,
                        'file_path' => $path,
                        'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
                        'status' => 'pending',
                        'uploaded_at' => $now,
                    ]);
                }

                // Taken at the desk; verified together with the walk-in (approveAtDesk / AccountApproval).
                $profile->update(['photo_path' => $photoPath, 'photo_uploaded_at' => $now, 'photo_status' => VisitorProfile::PHOTO_PENDING]);

                WalkInAssessment::create([
                    'visitor_id' => $profile->visitor_id,
                    'visit_purpose' => $data['visit_purpose'],
                    'relationship_type' => $type,
                    'has_children_together' => $type === 'live_in_partner' && isset($data['has_children_together'])
                        ? (bool) $data['has_children_together']
                        : null,
                    'pdl_id' => $pdl->pdl_id,
                    'requested_date' => $data['requested_date'],
                    'requested_start_times' => self::normalizeTimes($data['requested_start_times']),
                    'extra_visits' => collect($data['extra_visits'] ?? [])
                        ->map(fn ($visit) => ['date' => $visit['date'], 'start_times' => self::normalizeTimes($visit['start_times'])])
                        ->values()->all() ?: null,
                    'decision' => 'pending',
                ]);

                AuditLog::record('create', 'visitor_profiles', $profile->visitor_id,
                    "Front Desk registered walk-in visitor {$profile->full_name} (to visit {$pdl->full_name} ({$pdl->pdl_number}) on "
                    .$data['requested_date'].' '.implode(' + ', self::normalizeTimes($data['requested_start_times']))
                    .collect($data['extra_visits'] ?? [])->map(fn ($v) => ', '.$v['date'].' '.implode(' + ', self::normalizeTimes($v['start_times'])))->implode('')
                    .', '
                    .count($documents).' relationship document(s)'.($governmentId ? ', government ID' : '').')',
                    Module::CODE_VISITOR_MANAGEMENT);

                return $profile;
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($photoPath);
            foreach ($stored as $path) {
                Storage::disk('local')->delete($path);
            }

            throw $e;
        }
    }

    /**
     * Where a walk-in stands, for the Front Desk. The label is one of the
     * five walk-in statuses (Pending Approval, Approved, Rejected, Checked
     * In, Checked Out); the key says why, for the page's explanation:
     *   waiting  — the Record Officer has not approved the account yet
     *   returned — rejected; rejection_reason says why
     *   declined — the Record Officer rejected this arrival (final)
     *   linking  — approved, but no verified relationship to a PDL yet
     *   assess   — approved and linked; waiting for the walk-in decision
     *   ready    — approved without a booked visit (arrivals decided before
     *              approval booked the chosen session); a new arrival can be
     *              recorded
     *   booked   — the approval booked the chosen session (today or later),
     *              not checked in yet
     *   inside   — checked in now
     *   done     — today's visit is over
     *   returning — the last arrival's visit is over (an earlier day, or
     *               missed); a new arrival can be recorded when they come back
     *
     * @return array{key:string,label:string,tone:string,visit:?VisitRequest}
     */
    public function status(VisitorProfile $visitor): array
    {
        $assessment = $this->assessment($visitor);
        // Today's visit first (the desk checks it in), else the visit the
        // newest arrival's approval booked (it may be for a later day).
        $visit = $this->todaysVisit($visitor) ?? $this->arrivalVisit($assessment);
        $decision = $assessment?->decision;
        $today = $this->availability->now()->toDateString();
        $visitDay = $visit?->schedule?->schedule_date?->toDateString();

        [$key, $label, $tone] = match (true) {
            $visitor->verification_status === 'rejected' => ['returned', 'Rejected', 'danger'],
            $decision === 'declined' => ['declined', 'Rejected', 'danger'],
            $visitor->verification_status !== 'verified' => ['waiting', 'Pending Approval', 'warning'],
            $visit && $visit->checkins->contains('status', 'checked_in') => ['inside', 'Checked In', 'info'],
            $visit && $visit->status === 'completed' && $visitDay === $today => ['done', 'Checked Out', 'neutral'],
            $visit && $visit->status === 'confirmed' && $visitDay >= $today => ['booked', 'Approved', 'success'],
            // The visit is over (an earlier day, missed or cancelled): a
            // registered walk-in, ready for a new arrival (newArrival()).
            $visit !== null => ['returning', 'Registered', 'neutral'],
            $this->verifiedRelationships($visitor)->isEmpty() => ['linking', 'Pending Approval', 'warning'],
            $decision !== 'approved' => ['assess', 'Pending Approval', 'warning'],
            default => ['ready', 'Approved', 'success'],
        };

        return compact('key', 'label', 'tone', 'visit');
    }

    /** The visit booked for this arrival, if any. */
    private function arrivalVisit(?WalkInAssessment $assessment): ?VisitRequest
    {
        return $assessment?->visit_request_id
            ? VisitRequest::with(['pdl', 'checkins', 'sessionSchedules', 'schedule'])->find($assessment->visit_request_id)
            : null;
    }

    /**
     * Phase 2: the dates and sessions Records opened (published, not closed,
     * not ended) for this PDL over the next SLOT_DAYS days, as the visitor
     * calendar sees them: seats left, and for a known visitor the weekly
     * limit and one-PDL-per-day rule. Sessions that cannot be booked are
     * listed with the reason; days without an open session are left out.
     *
     * @return array{pdlAvailable:bool,message:?string,days:array<int, array<string, mixed>>}
     */
    public function openSlots(Pdl $pdl, ?VisitorProfile $visitor = null, ?string $relationshipType = null): array
    {
        $from = $this->availability->now()->startOfDay();
        $to = $from->addDays(self::SLOT_DAYS - 1);
        // A visitor not registered yet has no bookings: id 0 matches none.
        $visitor ??= (new VisitorProfile)->forceFill(['visitor_id' => 0]);
        $result = $this->availability->forRelationships(
            $visitor, collect([$this->relationshipFor($pdl, $visitor, $relationshipType)]), $from, $to
        )[0];

        $hidden = [
            ScheduleAvailabilityService::REASON_PAST,
            ScheduleAvailabilityService::REASON_ENDED,
            ScheduleAvailabilityService::REASON_CLOSED,
            ScheduleAvailabilityService::REASON_NOT_PUBLISHED,
        ];
        $reasonLabel = fn (?string $reason) => $reason === null ? null : (self::SLOT_REASONS[$reason] ?? 'Not available');

        $days = [];
        foreach ($result['days'] as $day) {
            $slots = collect($day['slots'])
                ->filter(fn ($slot) => $slot['scheduleId'] !== null && ! in_array($slot['reason'], $hidden, true))
                ->map(fn ($slot) => [
                    'startTime' => $slot['startTime'],
                    'endTime' => $slot['endTime'],
                    'available' => $slot['available'],
                    'remaining' => $slot['slotsRemaining'],
                    'capacity' => $slot['capacity'],
                    'reason' => $reasonLabel($slot['reason']),
                ])
                ->values();
            if ($slots->isEmpty()) {
                continue;
            }

            // The whole day only when every session of the day is open.
            $whole = $day['wholeDay'] && count($day['wholeDay']['startTimes']) === $slots->count() ? [
                'startTimes' => $day['wholeDay']['startTimes'],
                'startTime' => $day['wholeDay']['startTime'],
                'endTime' => $day['wholeDay']['endTime'],
                'available' => $day['wholeDay']['available'],
                'reason' => $reasonLabel($day['wholeDay']['reason']),
            ] : null;

            $days[] = [
                'date' => $day['date'],
                'label' => CarbonImmutable::parse($day['date'])->format('D, M j'),
                'today' => $day['date'] === $from->toDateString(),
                'slots' => $slots->all(),
                'wholeDay' => $whole,
            ];
        }

        return ['pdlAvailable' => $result['pdlAvailable'], 'message' => $result['message'], 'days' => $days];
    }

    /**
     * The chosen date and session(s) must be one Records opened for this PDL
     * and bookable right now (seats, booking rules). Several start times
     * must be the whole day. The booking at approval checks all of it again.
     *
     * @param  array<int, string>  $startTimes
     *
     * @throws ValidationException
     */
    public function assertSlotOpen(Pdl $pdl, ?VisitorProfile $visitor, ?string $relationshipType, string $date, array $startTimes): void
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['requested_start_times' => $message]);
        $times = self::normalizeTimes($startTimes);
        $day = collect($this->openSlots($pdl, $visitor, $relationshipType)['days'])->firstWhere('date', $date);

        if (! $day) {
            $fail('Records has not opened a session for this PDL on that date. Choose one of the dates shown.');
        }
        if ($times === []) {
            $fail('Choose a session.');
        }

        if (count($times) > 1) {
            $whole = $day['wholeDay'];
            if (! $whole || $whole['startTimes'] !== $times) {
                $fail('Choose one session, or the whole day.');
            }
            if (! $whole['available']) {
                $fail('The whole day cannot be booked: '.($whole['reason'] ?? 'not available').'.');
            }

            return;
        }

        $slot = collect($day['slots'])->firstWhere('startTime', $times[0]);
        if (! $slot) {
            $fail('That session is not open on the chosen date.');
        }
        if (! $slot['available']) {
            $fail("That session cannot be booked: {$slot['reason']}.");
        }
    }

    /**
     * The visitor's verified relationship to this PDL, or an unsaved one
     * standing in for it (the PDL is not linked yet) so the availability
     * service can describe the PDL's sessions.
     */
    private function relationshipFor(Pdl $pdl, VisitorProfile $visitor, ?string $relationshipType): VisitorPdlRelationship
    {
        $pdl->loadMissing('activeRestrictions');

        if ($visitor->exists) {
            $verified = $this->verifiedRelationships($visitor)->firstWhere('pdl_id', $pdl->pdl_id);
            if ($verified) {
                return $verified->setRelation('pdl', $pdl);
            }
        }

        return (new VisitorPdlRelationship)
            ->forceFill([
                'visitor_id' => $visitor->visitor_id,
                'pdl_id' => $pdl->pdl_id,
                'relationship_type' => $relationshipType ?: 'other',
            ])
            ->setRelation('pdl', $pdl);
    }

    /** ["13:00:00", "09:00"] -> ["09:00", "13:00"] */
    public static function normalizeTimes(array $startTimes): array
    {
        return collect($startTimes)
            ->map(fn ($time) => substr(trim((string) $time), 0, 5))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * The PDL this arrival is for: the one the Front Desk selected when the
     * visitor is linked to it; else the PDL Records linked; else the
     * selection, or the one PDL matching what the visitor gave.
     */
    public function arrivalPdl(VisitorProfile $visitor, ?WalkInAssessment $assessment = null): ?Pdl
    {
        $assessment ??= $this->assessment($visitor);
        $verified = $this->verifiedRelationships($visitor);

        if ($assessment?->pdl_id && $linked = $verified->firstWhere('pdl_id', $assessment->pdl_id)) {
            return $linked->pdl;
        }
        if ($verified->isNotEmpty()) {
            return $verified->first()->pdl;
        }
        if ($assessment?->pdl_id) {
            return $assessment->pdl;
        }

        $matches = $this->matchingPdls($visitor);

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * Chooses the date and session of an arrival still waiting for the
     * Records decision that has none yet (one recorded before sessions were
     * chosen at the desk). Once chosen — at Submit for approval or here — the
     * date and session are locked: if that session can no longer be booked,
     * Records rejects the arrival and the desk records a new one.
     *
     * @param  array<int, string>  $startTimes
     */
    public function changeRequestedVisit(VisitorProfile $visitor, string $date, array $startTimes, int $staffId): WalkInAssessment
    {
        $assessment = $this->assessment($visitor);
        if (! $assessment || $assessment->isDecided() || $assessment->visit_request_id) {
            throw ValidationException::withMessages(['requested_start_times' => 'The Records Officer has already decided on this arrival, so its date and session can no longer be changed.']);
        }
        if ($assessment->hasRequestedVisit()) {
            throw ValidationException::withMessages(['requested_start_times' => 'The visit date and session were set when the walk-in was submitted and cannot be changed. If that session can no longer be booked, the Records Officer rejects this arrival and the Front Desk records a new one.']);
        }

        $pdl = $this->arrivalPdl($visitor, $assessment)
            ?? throw ValidationException::withMessages(['requested_start_times' => 'No PDL is selected for this walk-in yet.']);
        $this->assertSlotOpen($pdl, $visitor, $assessment->relationship_type, $date, $startTimes);

        $assessment->update([
            'pdl_id' => $pdl->pdl_id,
            'requested_date' => $date,
            'requested_start_times' => self::normalizeTimes($startTimes),
        ]);

        AuditLog::record('update', 'walk_in_assessments', $assessment->assessment_id,
            "Front Desk set the walk-in visit of {$visitor->full_name} with {$pdl->full_name} to {$assessment->requestedVisitLabel()}",
            Module::CODE_VISITOR_MANAGEMENT);

        return $assessment;
    }

    /**
     * Approved walk-ins the Record Officer still has to decide on (Review
     * Queue). Pending accounts are already in the queue's Accounts list.
     */
    public function awaitingDecision()
    {
        return VisitorProfile::where('registered_via', 'walk_in')
            ->where('verification_status', 'verified')
            ->whereHas('walkInAssessments', fn ($q) => $q->where('decision', 'pending')->whereNull('visit_request_id')
                ->whereRaw('walk_in_assessments.assessment_id = (select max(a.assessment_id) from walk_in_assessments a where a.visitor_id = walk_in_assessments.visitor_id)'))
            ->orderBy('created_at')
            ->get();
    }

    /** App registration matched a walk-in that has no email on file. */
    public const ALREADY_A_WALK_IN_MESSAGE = 'You are already registered at the facility as a walk-in visitor. '
        .'Ask the Front Desk to add your email to your account, then use Forgot Password to sign in.';

    /** ...and one that gave an email at the desk (not shown, so it is not revealed). */
    public const ALREADY_A_WALK_IN_WITH_EMAIL_MESSAGE = 'You are already registered at the facility as a walk-in visitor. '
        .'Use Forgot Password with the email you gave at the Front Desk to sign in.';

    /**
     * The walk-in this app registration would duplicate: same date of birth
     * and the same name (full name, or first + last name, ignoring case and
     * spacing). One person keeps one account, so the weekly limit and the
     * one-PDL-per-day rule cannot be split across two.
     */
    public static function matchingWalkIn(?string $fullName, ?string $firstName, ?string $lastName, mixed $dateOfBirth): ?VisitorProfile
    {
        try {
            $day = CarbonImmutable::parse((string) $dateOfBirth)->toDateString();
        } catch (\Throwable) {
            return null;
        }

        $norm = fn (?string $name) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $name)));
        $full = $norm($fullName);
        $firstLast = $norm($firstName) !== '' && $norm($lastName) !== '' ? $norm($firstName).' '.$norm($lastName) : null;

        return VisitorProfile::where('registered_via', 'walk_in')
            ->whereDate('date_of_birth', $day)
            ->get()
            ->first(function (VisitorProfile $walkIn) use ($norm, $full, $firstLast) {
                $names = array_filter([$norm($walkIn->full_name), $norm($walkIn->first_name.' '.$walkIn->last_name)]);

                return ($full !== '' && in_array($full, $names, true))
                    || ($firstLast !== null && in_array($firstLast, $names, true));
            });
    }

    /**
     * Walk-ins who may be the same person as this app sign-up, for the Review
     * Queue card. Sign-up already refuses an exact name + birthday match
     * (matchingWalkIn), so these are the near misses: the same birthday and
     * a name word in common (e.g. the surname, or a middle name added), or
     * the same mobile number. Only a warning: the Records Officer decides.
     *
     * @return \Illuminate\Support\Collection<int, array{visitor: VisitorProfile, reasons: array<int, string>}>
     */
    public static function possibleWalkInMatches(VisitorProfile $visitor): \Illuminate\Support\Collection
    {
        if ($visitor->isWalkIn()) {
            return collect();
        }

        // Name words worth comparing: 3+ letters, not a suffix ("jr", "iii").
        $words = function (?string $name): array {
            $parts = preg_split('/[^\p{L}]+/u', mb_strtolower((string) $name), -1, PREG_SPLIT_NO_EMPTY);

            return array_values(array_unique(array_filter($parts,
                fn ($w) => mb_strlen($w) >= 3 && ! in_array($w, ['jr', 'sr', 'iii'], true))));
        };
        // Last 10 digits, so 0917… and +63917… compare equal.
        $phone = function (?string $number): ?string {
            $digits = preg_replace('/\D/', '', (string) $number);

            return strlen($digits) >= 10 ? substr($digits, -10) : null;
        };

        $myWords = $words($visitor->full_name . ' ' . $visitor->first_name . ' ' . $visitor->last_name);
        $myPhone = $phone($visitor->contact_number);
        $born = $visitor->date_of_birth?->toDateString();

        if (! $born && ! $myPhone) {
            return collect();
        }

        return VisitorProfile::where('registered_via', 'walk_in')
            ->where('visitor_id', '!=', $visitor->visitor_id)
            // Narrow in SQL (same birthday, or a number ending the same);
            // the exact checks run below.
            ->where(function ($q) use ($born, $myPhone) {
                $q->when($born, fn ($w) => $w->orWhereDate('date_of_birth', $born))
                    ->when($myPhone, fn ($w) => $w->orWhere('contact_number', 'like', '%' . substr($myPhone, -7)));
            })
            ->orderBy('created_at')
            ->get()
            ->map(function (VisitorProfile $walkIn) use ($words, $phone, $myWords, $myPhone, $born) {
                $reasons = [];
                $shared = array_intersect($myWords, $words($walkIn->full_name . ' ' . $walkIn->first_name . ' ' . $walkIn->last_name));
                if ($born && $walkIn->date_of_birth?->toDateString() === $born && $shared) {
                    $reasons[] = 'same birthday and a similar name';
                }
                if ($myPhone && $phone($walkIn->contact_number) === $myPhone) {
                    $reasons[] = 'same mobile number';
                }

                return ['visitor' => $walkIn, 'reasons' => $reasons];
            })
            ->filter(fn ($match) => $match['reasons'] !== [])
            ->values();
    }

    /**
     * Statuses (status()) from which the Front Desk can record a new arrival:
     * also while a visit is booked or under way, so the desk can schedule the
     * same visitor for another day. The booking rules (one visit per day,
     * weekly limit, open seats) still decide which sessions can be chosen.
     */
    public const NEW_ARRIVAL_STATUSES = ['returning', 'declined', 'ready', 'booked', 'inside', 'done'];

    /** Whether the Front Desk can record a new arrival for this visitor now. */
    public function canRecordArrival(VisitorProfile $visitor): bool
    {
        return in_array($this->status($visitor)['key'], self::NEW_ARRIVAL_STATUSES, true)
            && ! $this->hasArrivalAwaitingDecision($visitor);
    }

    /** The newest arrival is still waiting for the Records Officer's decision. */
    private function hasArrivalAwaitingDecision(VisitorProfile $visitor): bool
    {
        $assessment = $this->assessment($visitor);

        return $assessment !== null && ! $assessment->isDecided() && $assessment->visit_request_id === null;
    }

    /**
     * A registered walk-in came back: records the new arrival as a fresh
     * walk-in assessment (purpose, PDL and the date and session chosen from
     * those Records opened), which goes to the Record Officer for the
     * approve/reject decision exactly like the first one; approving it books
     * that session. The account, ID and PDL relationship are already
     * verified, so nothing is registered again.
     *
     * Only from NEW_ARRIVAL_STATUSES and never while another arrival is
     * still waiting for Records (one decision at a time). A booked visit
     * does not block it: the new arrival is for another day.
     *
     * @param  array<int, string>  $startTimes
     */
    public function newArrival(VisitorProfile $visitor, string $purpose, int $pdlId, string $date, array $startTimes, int $staffId): WalkInAssessment
    {
        $key = $this->status($visitor)['key'];
        if ($key === 'assess' || ($this->hasArrivalAwaitingDecision($visitor) && in_array($key, self::NEW_ARRIVAL_STATUSES, true))) {
            throw ValidationException::withMessages([
                'visit_purpose' => 'This visitor\'s arrival is still waiting for a decision. Approve or reject it in the Walk-in Assessment first.',
            ]);
        }
        if (! in_array($key, self::NEW_ARRIVAL_STATUSES, true)) {
            throw ValidationException::withMessages([
                'visit_purpose' => 'This walk-in has not been approved and linked to a PDL yet.',
            ]);
        }

        $relationship = $this->verifiedRelationships($visitor)->firstWhere('pdl_id', $pdlId)
            ?? throw ValidationException::withMessages(['pdl_id' => 'Choose a PDL this visitor is approved to visit.']);
        $this->assertSlotOpen($relationship->pdl, $visitor, $relationship->relationship_type, $date, $startTimes);

        $previous = $this->assessment($visitor);

        $assessment = WalkInAssessment::create([
            'visitor_id' => $visitor->visitor_id,
            'visit_purpose' => $purpose,
            'relationship_type' => $relationship->relationship_type ?? $previous?->relationship_type,
            'has_children_together' => $relationship->has_children_together ?? $previous?->has_children_together,
            'pdl_id' => $relationship->pdl_id,
            'requested_date' => $date,
            'requested_start_times' => self::normalizeTimes($startTimes),
            'decision' => 'pending',
        ]);

        AuditLog::record('create', 'walk_in_assessments', $assessment->assessment_id,
            "Front Desk recorded a new arrival of walk-in {$visitor->full_name} ({$purpose}) to visit "
            ."{$relationship->pdl->full_name} on {$assessment->requestedVisitLabel()}",
            Module::CODE_VISITOR_MANAGEMENT);

        return $assessment;
    }

    /** The current arrival's assessment (the newest). */
    public function assessment(VisitorProfile $visitor): ?WalkInAssessment
    {
        return $visitor->walkInAssessments()->with(['processedBy', 'pdl'])->first();
    }

    /**
     * The automatic part of the walk-in assessment, from the records:
     *   pdl_verification     verified when a PDL matches the name or PDL number
     *                        the visitor gave (or one is already linked), else not_found;
     *   visitor_eligibility  verified when the account is approved, a government
     *                        ID is verified and no flag is active, else for_review;
     *   authorized_visitor   yes when a relationship to the PDL is verified (all
     *                        its documents checked), no when every one was
     *                        rejected, else for_review;
     *   files                every file the visitor gave, with its review status.
     * `blockers` lists what still stops an Approved decision.
     *
     * @return array<string, mixed>
     */
    public function checks(VisitorProfile $visitor): array
    {
        $visitor->loadMissing(['idDocuments', 'relationships.pdl']);
        $relationships = $visitor->relationships->reject(fn ($rel) => $rel->verification_status === 'rejected');
        $linkedPdls = $relationships->pluck('pdl')->filter();
        $matches = $this->matchingPdls($visitor)->reject(fn (Pdl $pdl) => $linkedPdls->contains('pdl_id', $pdl->pdl_id));

        $pdlVerification = $linkedPdls->isNotEmpty() || $matches->isNotEmpty() ? 'verified' : 'not_found';

        $flagged = $visitor->activeFlags()->exists();
        $onHold = $visitor->hasReviewHold();
        $eligibility = $visitor->verification_status === 'verified' && $visitor->hasVerifiedId() && ! $flagged && ! $onHold
            ? 'verified' : 'for_review';

        $authorized = match (true) {
            $visitor->relationships->contains(fn ($rel) => $rel->isVerified()) => 'yes',
            $visitor->relationships->isNotEmpty() && $relationships->isEmpty() => 'no',
            default => 'for_review',
        };

        $documents = RelationshipDocument::where('visitor_id', $visitor->visitor_id)
            ->orWhereIn('relationship_id', $visitor->relationships->pluck('relationship_id'))
            ->with(['relationship.pdl', 'reviewedBy'])
            ->orderBy('uploaded_at')
            ->get();
        $pendingFiles = $visitor->idDocuments->where('verification_status', 'pending')->count()
            + $documents->where('status', 'pending')->count();

        $assessment = $this->assessment($visitor);

        $blockers = array_values(array_filter([
            $assessment && ! $assessment->hasRequestedVisit() ? 'The Front Desk has not chosen a visit date and session yet.' : null,
            $pdlVerification === 'not_found' ? 'No PDL matches the name or PDL number given. Find the PDL and link it.' : null,
            $linkedPdls->isEmpty() && $matches->count() === 1 ? 'Verify every document: the matched PDL is then linked automatically.' : null,
            $linkedPdls->isEmpty() && $matches->count() > 1 ? 'Several PDLs match: link the right one.' : null,
            $visitor->verification_status !== 'verified' ? 'Approve the visitor\'s account (after verifying their ID).' : null,
            $flagged ? 'The visitor has an active flag.' : null,
            $onHold ? 'The visitor is on hold: a prohibited-item report is waiting for review.' : null,
            $pendingFiles > 0 ? "Review every file: {$pendingFiles} still waiting." : null,
            $authorized !== 'yes' && $linkedPdls->isNotEmpty() ? 'Verify the relationship to the PDL (all its documents must be verified).' : null,
        ]));

        return [
            'pdl_verification' => $pdlVerification,
            'visitor_eligibility' => $eligibility,
            'authorized_visitor' => $authorized,
            'linkedPdls' => $linkedPdls->values(),
            'matches' => $matches->values(),
            'flagged' => $flagged,
            'ids' => $visitor->idDocuments,
            'documents' => $documents,
            'pendingFiles' => $pendingFiles,
            'blockers' => $blockers,
            'canApprove' => $blockers === [],
        ];
    }

    /**
     * Reviews one of the walk-in's relationship documents. Unlike the
     * relationship checklist, it works before the PDL is linked, so Records
     * checks the documents first; then autoLink() links the PDL.
     */
    public function reviewDocument(VisitorProfile $visitor, RelationshipDocument $document, bool $verified, ?string $reason, int $staffId): ?string
    {
        $relationship = $document->relationship;
        if ((int) ($document->visitor_id ?? $relationship?->visitor_id) !== (int) $visitor->visitor_id) {
            abort(404);
        }
        if ($relationship?->verification_status === 'verified') {
            throw ValidationException::withMessages(['document' => 'This relationship is already verified, so its documents are locked.']);
        }
        if ($document->status !== 'pending') {
            throw ValidationException::withMessages(['document' => 'This document has already been reviewed.']);
        }

        $document->update([
            'status' => $verified ? 'verified' : 'rejected',
            'rejection_reason' => $verified ? null : $reason,
            'reviewed_by' => $staffId,
            'reviewed_at' => now(),
        ]);

        AuditLog::record('update', 'relationship_documents', $document->document_id,
            ($verified ? 'Verified' : 'Rejected')." {$document->label()} of walk-in {$visitor->full_name}"
            .($verified ? '' : ": {$reason}"),
            Module::CODE_VISITOR_MANAGEMENT);

        return $verified ? $this->autoLink($visitor, $staffId) : null;
    }

    /**
     * The rest of a walk-in's one Approve (after the account and its ID are
     * approved): the officer has checked the walk-in's files on the page, so
     * approve the ones still waiting, link the PDL and approve the
     * relationship (autoLink), then save the walk-in decision as Approved,
     * which books the visit the Front Desk chose. Anything that still blocks
     * the decision leaves it Pending and is returned as a note.
     *
     * @return array{notes: array<int, string>, approved: bool}
     */
    public function approveInOneStep(VisitorProfile $visitor, int $staffId): array
    {
        $notes = [];
        $assessment = $this->assessment($visitor);
        if (! $assessment || $assessment->visit_request_id || $assessment->isDecided()) {
            return ['notes' => [], 'approved' => false];
        }

        // Files still waiting: the walk-in's uploads and its relationship's.
        $pending = RelationshipDocument::where('status', 'pending')
            ->where(fn ($q) => $q->where('visitor_id', $visitor->visitor_id)
                ->orWhereIn('relationship_id', $visitor->relationships()->pluck('relationship_id')))
            ->get();
        foreach ($pending as $document) {
            $document->update(['status' => 'verified', 'rejection_reason' => null, 'reviewed_by' => $staffId, 'reviewed_at' => now()]);
            AuditLog::record('update', 'relationship_documents', $document->document_id,
                "Verified {$document->label()} of walk-in {$visitor->full_name} (with the approval)",
                Module::CODE_VISITOR_MANAGEMENT);
        }

        if ($note = $this->autoLink($visitor, $staffId)) {
            $notes[] = $note;
        }

        $visitor->unsetRelation('relationships');
        $checks = $this->checks($visitor);
        if (! $checks['canApprove']) {
            $notes[] = 'Walk-in decision still Pending: ' . implode(' ', $checks['blockers']);

            return ['notes' => $notes, 'approved' => false];
        }

        try {
            [$saved, $visit] = $this->assess($visitor, [
                'decision' => 'approved',
                'walk_in_reason' => $assessment->walk_in_reason ?: 'No prior booking',
                'remarks' => $assessment->remarks,
            ], $staffId);
        } catch (ValidationException $e) {
            $notes[] = 'Walk-in decision still Pending: ' . collect($e->errors())->flatten()->first();

            return ['notes' => $notes, 'approved' => false];
        }

        $notes[] = 'Walk-in approved' . ($visit ? ': visit booked for ' . $saved->requestedVisitLabel() . '.' : '.');

        return ['notes' => $notes, 'approved' => true];
    }

    /** Remark saved on an arrival the Front Desk approved itself. */
    public const DESK_APPROVAL_REMARK = 'Approved at the Front Desk: the officer checked the original ID and documents in person.';

    /**
     * The Front Desk approves the current arrival itself, after checking
     * the visitor's original ID and documents in person: the account, the
     * government ID and every relationship document are verified, the PDL
     * is linked and the relationship verified (autoLink), and the arrival is
     * approved, which books the session the desk chose. assess() still runs
     * every check (flags, the PDL's restrictions and availability, seats,
     * weekly and daily limits), so the desk cannot approve what Records
     * could not.
     *
     * All or nothing: if anything blocks it, nothing is saved and the
     * arrival stays Pending for the Records Officer (the ValidationException
     * says why).
     *
     * @param  array<int, string>  $confirmations  officer confirmations the desk ticked (no_immediate_family)
     * @param  ?string  $reason  reason for the walk-in, as typed at the desk
     * @param  ?string  $remarks  the officer's remarks; DESK_APPROVAL_REMARK when empty
     *
     * @throws ValidationException
     */
    public function approveAtDesk(VisitorProfile $visitor, int $staffId, array $confirmations = [], ?string $reason = null, ?string $remarks = null): VisitRequest
    {
        return DB::transaction(function () use ($visitor, $staffId, $confirmations, $reason, $remarks) {
            // First statement: the visitor lock (see VisitAssignmentService::lockVisitor()).
            $this->assignments->lockVisitor($visitor);
            $visitor->refresh();

            $assessment = $this->assessment($visitor);
            if (! $assessment || $assessment->isDecided() || $assessment->visit_request_id) {
                throw ValidationException::withMessages(['decision' => 'This arrival has already been decided.']);
            }

            foreach ($visitor->idDocuments()->where('verification_status', 'pending')->get() as $id) {
                $id->update(['verification_status' => 'verified', 'verified_by' => $staffId, 'verified_at' => now(), 'rejection_reason' => null]);
                AuditLog::record('update', 'visitor_ids', $id->visitor_id_doc_id,
                    "Front Desk verified {$id->typeLabel()} of walk-in {$visitor->full_name} (original seen at the desk)",
                    Module::CODE_VISITOR_MANAGEMENT);
            }

            if ($visitor->verification_status !== 'verified') {
                $visitor->update(['verification_status' => 'verified', 'verified_by' => $staffId, 'verified_at' => now(), 'rejection_reason' => null]);
                AuditLog::record('update', 'visitor_profiles', $visitor->visitor_id,
                    "Front Desk approved walk-in account of {$visitor->full_name}",
                    Module::CODE_VISITOR_MANAGEMENT);
            }

            // The photo taken at the desk, if still waiting.
            $visitor->verifyPendingPhoto($staffId, "Front Desk verified photo of walk-in {$visitor->full_name} (taken at the desk)");

            $pending = RelationshipDocument::where('status', 'pending')
                ->where(fn ($q) => $q->where('visitor_id', $visitor->visitor_id)
                    ->orWhereIn('relationship_id', $visitor->relationships()->pluck('relationship_id')))
                ->get();
            foreach ($pending as $document) {
                $document->update(['status' => 'verified', 'rejection_reason' => null, 'reviewed_by' => $staffId, 'reviewed_at' => now()]);
                AuditLog::record('update', 'relationship_documents', $document->document_id,
                    "Front Desk verified {$document->label()} of walk-in {$visitor->full_name} (original seen at the desk)",
                    Module::CODE_VISITOR_MANAGEMENT);
            }

            // Links the PDL; verifies the relationship unless a confirmation is still missing.
            $this->autoLink($visitor, $staffId);
            if ($this->saveDeskConfirmations($visitor, $assessment, $staffId, $confirmations)) {
                $this->autoLink($visitor, $staffId);
            }
            $visitor->unsetRelation('relationships');

            [, $visit] = $this->assess($visitor, [
                'decision' => 'approved',
                'walk_in_reason' => $reason ?: ($assessment->walk_in_reason ?: 'No prior booking'),
                'remarks' => $remarks ?: self::DESK_APPROVAL_REMARK,
            ], $staffId, 'Front Desk');

            return $visit;
        });
    }

    /**
     * Confirmations the relationship's checklist asks for, made at the desk:
     * the adult accompanying a minor (the guardian named on the form) and,
     * when ticked, "no immediate family available" for a legal guardian.
     * Returns whether any was saved.
     */
    private function saveDeskConfirmations(VisitorProfile $visitor, WalkInAssessment $assessment, int $staffId, array $confirmations): bool
    {
        $relationship = $visitor->relationships()
            ->where('verification_status', 'pending')
            ->where('pdl_id', $assessment->pdl_id)
            ->first();
        if (! $relationship) {
            return false;
        }

        $notes = ['no_immediate_family' => null];
        if ($visitor->guardian_full_name) {
            $notes['accompanying_guardian'] = $visitor->guardian_full_name;
        }

        $wanted = collect(RelationshipRequirements::for($relationship))
            ->where('kind', 'confirmation')
            ->where('status', '!=', 'met')
            ->pluck('key')
            ->filter(fn ($key) => array_key_exists($key, $notes) && ($key !== 'no_immediate_family' || in_array($key, $confirmations, true)));
        if ($wanted->isEmpty()) {
            return false;
        }

        $saved = $relationship->officer_confirmations ?? [];
        foreach ($wanted as $key) {
            $saved[$key] = ['by' => $staffId, 'at' => now()->toIso8601String(), 'note' => $notes[$key]];
            AuditLog::record('update', 'visitor_pdl_relationships', $relationship->relationship_id,
                "Front Desk confirmed '".RelationshipRequirements::CONFIRMATIONS[$key][0]."' for walk-in {$visitor->full_name}"
                .($notes[$key] ? " ({$notes[$key]})" : ''),
                Module::CODE_VISITOR_MANAGEMENT);
        }
        $relationship->update(['officer_confirmations' => $saved]);

        return true;
    }

    /**
     * Run after each review step. Once every document for the relationship
     * the walk-in claimed is verified and exactly one PDL matches the name or
     * number they gave, links them to that PDL as that relationship. Then,
     * when the relationship's whole checklist is met (documents and valid
     * ID), verifies it. Returns what it did, or null.
     */
    public function autoLink(VisitorProfile $visitor, int $staffId): ?string
    {
        $assessment = $this->assessment($visitor);
        if (! $visitor->isWalkIn() || ! $assessment?->relationship_type || $assessment->visit_request_id) {
            return null;
        }

        $notes = [];
        $relationship = $visitor->relationships()->where('verification_status', '!=', 'rejected')->first();

        if (! $relationship) {
            $required = RelationshipRequirements::documentKeysFor($assessment->relationship_type, $assessment->has_children_together);
            if ($visitor->date_of_birth?->age < RelationshipRequirements::ADULT_AGE) {
                $required[] = RelationshipRequirements::MINOR_DOCUMENT;
            }
            $verifiedKeys = RelationshipDocument::registrationUploads()
                ->where('visitor_id', $visitor->visitor_id)
                ->where('status', 'verified')
                ->pluck('requirement_key')
                ->all();
            $matches = $this->matchingPdls($visitor);

            if (array_diff($required, $verifiedKeys) !== [] || $matches->count() !== 1) {
                return null;
            }

            $pdl = $matches->first();
            $relationship = VisitorPdlRelationship::create([
                'visitor_id' => $visitor->visitor_id,
                'pdl_id' => $pdl->pdl_id,
                'relationship_type' => $assessment->relationship_type,
                'has_children_together' => $assessment->has_children_together,
                'priority_tier' => VisitorPdlRelationship::priorityTierFor($assessment->relationship_type),
                'verification_status' => 'pending',
            ]);

            AuditLog::record('create', 'visitor_pdl_relationships', $relationship->relationship_id,
                "Automatically linked walk-in {$visitor->full_name} as {$relationship->relationshipLabel()} to {$pdl->full_name} ({$pdl->pdl_number}): documents verified, PDL matched",
                Module::CODE_VISITOR_MANAGEMENT);
            $notes[] = "Linked to {$pdl->full_name} as {$relationship->relationshipLabel()}.";
        }

        if ($relationship->verification_status === 'pending'
            && RelationshipRequirements::allMet(RelationshipRequirements::for($relationship->fresh()))) {
            $relationship->update(['verification_status' => 'verified', 'verified_by' => $staffId, 'verified_at' => now()]);

            AuditLog::record('update', 'visitor_pdl_relationships', $relationship->relationship_id,
                "Automatically verified relationship of walk-in {$visitor->full_name}: every requirement met",
                Module::CODE_VISITOR_MANAGEMENT);
            $notes[] = 'Relationship verified: every requirement is met.';
        }

        $visitor->unsetRelation('relationships');

        return $notes ? implode(' ', $notes) : null;
    }

    /**
     * PDLs matching what the visitor gave: the PDL the Front Desk selected
     * for the current arrival; else (older registrations) the exact PDL ID
     * number, or a name containing every word of the given name (in the
     * full name or alias).
     */
    public function matchingPdls(VisitorProfile $visitor)
    {
        $selected = $this->assessment($visitor)?->pdl;
        if ($selected) {
            return collect([$selected]);
        }

        $number = trim((string) $visitor->intended_pdl_number);
        $words = collect(preg_split('/\s+/u', mb_strtolower((string) $visitor->intended_pdl_name)))
            ->map(fn ($word) => trim($word, ".'’-"))
            ->filter(fn ($word) => mb_strlen($word) >= 2)
            ->values();

        if ($number === '' && $words->isEmpty()) {
            return collect();
        }

        return Pdl::query()
            ->where(function ($q) use ($number, $words) {
                if ($number !== '') {
                    $q->orWhereRaw('LOWER(pdl_number) = ?', [mb_strtolower($number)]);
                }
                if ($words->isNotEmpty()) {
                    $q->orWhere(fn ($name) => $words->each(fn ($word) => $name->whereRaw('LOWER(full_name) LIKE ?', ['%'.addcslashes($word, '%_\\').'%'])))
                        ->orWhere(fn ($alias) => $words->each(fn ($word) => $alias->whereRaw('LOWER(alias) LIKE ?', ['%'.addcslashes($word, '%_\\').'%'])));
                }
            })
            ->orderByName()
            ->limit(5)
            ->get();
    }

    /**
     * Phase 3–4: the Record Officer's decision on the current arrival, made
     * ONCE. The checks are filled in by the system (checks()) and saved with
     * it; Approved is refused while any check still blocks it. Pending can be
     * saved meanwhile (with remarks); Approved and Rejected are final — a
     * later visit is a new arrival recorded by the Front Desk.
     *
     * Approving books the date and session the Front Desk chose, in the same
     * transaction (bookVisit(): every booking rule and the eligibility check
     * apply, the seat is reserved, the visit is confirmed at once). If it
     * cannot be booked, nothing is saved and the decision stays Pending; the
     * reason is under the `booking` key.
     *
     * @param  array{decision:string,walk_in_reason:string,remarks:?string}  $data
     * @return array{0:WalkInAssessment,1:?VisitRequest}
     *
     * @throws ValidationException
     */
    public function assess(VisitorProfile $visitor, array $data, int $staffId, string $decidedBy = 'Record Officer'): array
    {
        return DB::transaction(function () use ($visitor, $data, $staffId, $decidedBy) {
            // First statement: the visitor lock (VisitAssignmentService::lockVisitor()),
            // then the arrival, so two officers cannot both decide it.
            $this->assignments->lockVisitor($visitor);
            $assessment = WalkInAssessment::where('visitor_id', $visitor->visitor_id)
                ->latest('assessment_id')
                ->lockForUpdate()
                ->first()
                ?? throw ValidationException::withMessages(['decision' => 'This visitor has no walk-in registration to assess.']);

            if ($assessment->visit_request_id !== null) {
                throw ValidationException::withMessages(['decision' => 'A visit was already booked for this walk-in.']);
            }
            if ($assessment->isDecided()) {
                throw ValidationException::withMessages([
                    'decision' => "This walk-in was already {$assessment->label('decision')}, and the decision is final. "
                        .'For another visit, the Front Desk records a new arrival.',
                ]);
            }

            $checks = $this->checks($visitor);
            if ($data['decision'] === 'approved' && ! $checks['canApprove']) {
                throw ValidationException::withMessages([
                    'decision' => 'The walk-in cannot be approved yet: '.implode(' ', $checks['blockers']),
                ]);
            }

            $assessment->update($data + collect($checks)->only(WalkInAssessment::AUTOMATIC)->all() + [
                'processed_by' => $staffId,
                'processed_at' => now(),
            ]);

            $visit = null;
            if ($assessment->decision === 'approved') {
                try {
                    $visit = $this->bookRequestedVisit($visitor, $assessment);
                } catch (ValidationException $e) {
                    // Rolls the decision back with the booking.
                    throw ValidationException::withMessages(['booking' => collect($e->errors())->flatten()->first()]);
                }
                $this->bookExtraVisits($visitor, $assessment, $visit);
            }

            AuditLog::record('update', 'walk_in_assessments', $assessment->assessment_id,
                "{$decidedBy} assessed walk-in {$visitor->full_name}: {$assessment->label('decision')}"
                .($assessment->remarks ? " ({$assessment->remarks})" : '')
                .($visit ? "; booked {$assessment->requestedVisitLabel()}" : '')
                .($visit && $assessment->extraVisits() ? ', '.implode(', ', $assessment->extraVisitLabels()) : ''),
                Module::CODE_VISITOR_MANAGEMENT);

            return [$assessment, $visit];
        });
    }

    /** Books the date and session(s) the Front Desk chose for this arrival. */
    private function bookRequestedVisit(VisitorProfile $visitor, WalkInAssessment $assessment): VisitRequest
    {
        if (! $assessment->hasRequestedVisit()) {
            throw ValidationException::withMessages(['requested_start_times' => 'The Front Desk has not chosen a visit date and session yet.']);
        }

        return $this->bookVisit(
            $visitor,
            $this->requestedRelationship($visitor, $assessment),
            $assessment->requested_start_times,
            CarbonImmutable::parse($assessment->requested_date->toDateString()),
        );
    }

    /**
     * Books the other days picked at registration, after the first visit,
     * with every rule of a booking (seats, one visit a day, weekly limit).
     * All or nothing with the approval: if one cannot be booked, the
     * approval is rolled back and the message names the day.
     *
     * @throws ValidationException
     */
    private function bookExtraVisits(VisitorProfile $visitor, WalkInAssessment $assessment, VisitRequest $first): void
    {
        $extras = $assessment->extraVisits();
        if ($extras === []) {
            return;
        }

        $relationship = $this->requestedRelationship($visitor, $assessment);
        foreach ($extras as $extra) {
            $label = WalkInAssessment::visitLabel($extra['date'], $extra['start_times']);
            try {
                // Confirmed at booking (no approval step).
                $visit = $this->assignments->submitVisitorRequest(
                    $visitor, $relationship, CarbonImmutable::parse($extra['date']), $extra['start_times']
                );
            } catch (ValidationException $e) {
                throw ValidationException::withMessages([
                    'booking' => "The added schedule {$label} cannot be booked: ".collect($e->errors())->flatten()->first(),
                ]);
            }
            $visit->update(['is_walk_in' => true]);

            AuditLog::record('update', 'visit_requests', $visit->visit_request_id,
                "Booked walk-in visit for {$visitor->full_name} → {$first->pdl->full_name} ({$label}, added at registration)",
                Module::CODE_VISIT_SCHEDULING);
        }
    }

    private function requestedRelationship(VisitorProfile $visitor, WalkInAssessment $assessment): VisitorPdlRelationship
    {
        return $this->verifiedRelationships($visitor)
            ->first(fn (VisitorPdlRelationship $r) => $assessment->pdl_id === null || (int) $r->pdl_id === (int) $assessment->pdl_id)
            ?? throw ValidationException::withMessages([
                'relationship' => 'The visitor is not linked to the PDL the Front Desk selected. Ask the Front Desk to choose the session again.',
            ]);
    }

    /**
     * Books a walk-in visit: the same request and approval as a
     * visitor-booked visit (every rule and the eligibility check apply), in
     * one step, marked as a walk-in and confirmed at once. Nothing is kept if
     * any check fails. $date defaults to today.
     *
     * @param  array<int, string>  $startTimes
     */
    public function bookVisit(VisitorProfile $visitor, VisitorPdlRelationship $relationship, array $startTimes, ?CarbonImmutable $date = null): VisitRequest
    {
        $assessment = $this->assessment($visitor);
        if ($assessment?->decision !== 'approved') {
            throw ValidationException::withMessages(['start_times' => 'The Records Officer has not approved this walk-in yet.']);
        }

        return DB::transaction(function () use ($visitor, $relationship, $startTimes, $assessment, $date) {
            // First statement of this (outer) transaction, before the
            // availability reads in submitVisitorRequest(): the read snapshot
            // must be taken after the visitor lock (see lockVisitor()).
            $this->assignments->lockVisitor($visitor);

            $date ??= CarbonImmutable::parse($this->availability->now()->toDateString());

            // Confirmed at booking (no approval step).
            $visit = $this->assignments->submitVisitorRequest($visitor, $relationship, $date, $startTimes);
            $visit->update(['is_walk_in' => true]);
            $assessment->update(['visit_request_id' => $visit->visit_request_id]);

            AuditLog::record('update', 'visit_requests', $visit->visit_request_id,
                "Booked walk-in visit for {$visitor->full_name} → {$visit->pdl->full_name}",
                Module::CODE_VISIT_SCHEDULING);

            return $visit->fresh(['pdl', 'schedule', 'sessionSchedules']);
        });
    }

    public function todaysVisit(VisitorProfile $visitor): ?VisitRequest
    {
        return VisitRequest::where('visitor_id', $visitor->visitor_id)
            ->whereIn('status', ['confirmed', 'completed'])
            ->whereHas('schedule', fn ($q) => $q->whereDate('schedule_date', today()))
            ->with(['pdl', 'checkins', 'sessionSchedules', 'schedule'])
            ->latest('visit_request_id')
            ->first();
    }

    private function verifiedRelationships(VisitorProfile $visitor)
    {
        return $visitor->relationships()->with('pdl')->get()
            ->filter(fn (VisitorPdlRelationship $relationship) => $relationship->isVerified())
            ->values();
    }

    /** "walkin.maria.santos", numbered when taken (accounts.username is 50 characters). */
    private function uniqueUsername(string $fullName): string
    {
        $base = 'walkin.'.Str::limit(Str::slug($fullName, '.'), 36, '');
        $username = $base;
        $suffix = 1;

        while (Account::where('username', $username)->exists()) {
            $username = $base.$suffix++;
        }

        return $username;
    }
}
