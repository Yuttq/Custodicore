<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Concerns\ResolvesActingStaff;
use App\Http\Controllers\Controller;
use App\Http\Requests\FrontDesk\ReportIncidentRequest;
use App\Models\VisitRequest;
use App\Services\VisitorFlagService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

/**
 * POST front-desk/visits/{visitRequest}/incident-report
 *
 * The gate's Deny Entry / Report Violation (deny_entry=1, after a check-in
 * scan) and Report Incident (deny_entry=0, a visitor inside or at
 * check-out). Creates a `pending_review` report for the Records Officer;
 * the Front Desk never suspends anyone. Check-out is never blocked.
 */
class IncidentReportController extends Controller
{
    use ResolvesActingStaff;

    public function __invoke(ReportIncidentRequest $request, VisitRequest $visitRequest, VisitorFlagService $flags): JsonResponse|RedirectResponse
    {
        $data = $request->validated();
        $deny = (bool) ($data['deny_entry'] ?? false);

        try {
            ['cancelled' => $cancelled] = $flags->report($visitRequest, $this->actingStaffId(), $data, $deny);
        } catch (ValidationException $e) {
            $message = collect($e->errors())->flatten()->first();

            return $request->expectsJson()
                ? response()->json(['success' => false, 'message' => $message], 422)
                : back()->withInput()->with('error', $message);
        }

        $message = $deny
            ? 'Entry denied and the report sent to the Records Officer for review.'
                .($cancelled ? ' The visit was cancelled and its QR pass voided.' : ' The QR pass was voided.')
            : 'Incident reported to the Records Officer for review.';

        return $request->expectsJson()
            ? response()->json(['success' => true, 'message' => $message, 'denied' => $deny])
            : back()->with('success', $message);
    }
}
