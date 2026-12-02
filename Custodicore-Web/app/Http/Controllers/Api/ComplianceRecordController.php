<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\VisitorFlag;
use App\Models\VisitorProfile;
use App\Services\VisitorFlagService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/me/compliance-records — the signed-in visitor's Compliance
 * Record (Profile › Compliance Record in the app).
 *
 *  status:  {state: clear|on_hold|suspended|barred, message, until}
 *           in the gate's order: barred, then suspended, then on hold.
 *           `until` (Y-m-d) only for a suspension with an end date.
 *  records: CONFIRMED violations only (active, expired or resolved),
 *           newest first, with allowlisted fields. Pending reports,
 *           dismissed records, the internal description, the action taken,
 *           review notes and staff names are never sent.
 *
 * A hold is shown only as the generic on_hold status (no report details).
 */
class ComplianceRecordController extends Controller
{
    public const CLEAR_MESSAGE = 'Your account is in good standing. You may book visits.';

    public const BARRED_MESSAGE = 'Your account has reached the limit of violations, so you can no longer book visits. Please contact the facility.';

    public const SUSPENDED_UNTIL_MESSAGE = 'Visits cannot be booked until %s because of a violation on record.';

    public const SUSPENDED_OPEN_MESSAGE = 'Visits cannot be booked until the facility resolves a violation on record.';

    public function __invoke(Request $request): JsonResponse
    {
        $visitor = $request->user()?->visitorProfile()->first();
        abort_unless($visitor instanceof VisitorProfile, 403, 'This account has no visitor profile.');

        $visitor->load('flags');

        $records = $visitor->flags
            ->filter->isConfirmed()
            ->sortByDesc(fn (VisitorFlag $f) => [$f->created_at?->timestamp ?? 0, $f->flag_id])
            ->map(fn (VisitorFlag $f) => $this->record($f))
            ->values();

        return response()->json([
            'status' => $this->status($visitor),
            'records' => $records,
        ]);
    }

    /** @return array{state: string, message: string, until: ?string} */
    private function status(VisitorProfile $visitor): array
    {
        if ($visitor->isBarredFromVisitation()) {
            return ['state' => 'barred', 'message' => self::BARRED_MESSAGE, 'until' => null];
        }

        $flag = $visitor->longestActiveFlag();
        if ($flag) {
            return $flag->expires_at
                ? ['state' => 'suspended',
                    'message' => sprintf(self::SUSPENDED_UNTIL_MESSAGE, $flag->expires_at->format('M j, Y')),
                    'until' => $flag->expires_at->toDateString()]
                : ['state' => 'suspended', 'message' => self::SUSPENDED_OPEN_MESSAGE, 'until' => null];
        }

        if ($visitor->hasReviewHold()) {
            return ['state' => 'on_hold', 'message' => VisitorFlagService::HOLD_PLACED_NOTICE, 'until' => null];
        }

        return ['state' => 'clear', 'message' => self::CLEAR_MESSAGE, 'until' => null];
    }

    /** One confirmed violation, visitor-safe fields only. */
    private function record(VisitorFlag $flag): array
    {
        $state = match (true) {
            $flag->status === VisitorFlag::STATUS_RESOLVED => 'resolved',
            $flag->hasExpired() => 'expired',
            default => 'active',
        };

        return [
            'id' => (string) $flag->flag_id,
            'type' => $flag->flag_type,
            'typeLabel' => $flag->typeLabel(),
            'summary' => $flag->visitor_summary,
            'state' => $state,
            'recordedOn' => $flag->created_at?->toDateString(),
            // null = until the facility resolves it.
            'until' => $flag->expires_at?->toDateString(),
            'resolvedOn' => $state === 'resolved' ? $flag->resolved_at?->toDateString() : null,
        ];
    }
}
