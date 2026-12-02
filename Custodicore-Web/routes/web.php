<?php

use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\CheckinController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\PdlController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\VisitorController;

use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\MfaController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\StaffSetupController;

use App\Http\Controllers\LegalController;
use App\Http\Controllers\MyProfileController;
use App\Http\Controllers\VisitationTrackingController;

use App\Http\Controllers\FrontDesk\DashboardController as FrontDeskDashboardController;
use App\Http\Controllers\FrontDesk\CheckinCheckoutController;
use App\Http\Controllers\FrontDesk\ScheduleController as FrontDeskScheduleController;
use App\Http\Controllers\FrontDesk\VisitorLookupController;
use App\Http\Controllers\FrontDesk\AttendanceLogController;
use App\Http\Controllers\FrontDesk\WalkInController;

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Auth
|--------------------------------------------------------------------------
| Session login shared by the three staff dashboards below (Warden/Admin,
| Record Officer, Front Desk Officer) — see App\Http\Controllers\Auth\
| LoginController. Visitor accounts are mobile-app only (Sanctum, see
| routes/api.php) and are refused here even though they share the same
| `accounts` table.
*/

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
    Route::post('/login', [LoginController::class, 'login'])->middleware('throttle:10,1,staff-login')->name('login.attempt');
});

/*
| Staff two-step verification — the second step of the login above. The
| officer is still a guest here: the session only holds `mfa_pending` until
| the code is right. See App\Http\Controllers\Auth\MfaController.
*/
Route::middleware('guest')->prefix('login/mfa')->name('mfa.')->group(function () {
    Route::get('/', [MfaController::class, 'challenge'])->name('challenge');
    Route::post('/', [MfaController::class, 'verify'])->middleware('throttle:10,1,mfa-verify')->name('verify');
    Route::post('/email', [MfaController::class, 'emailCode'])->middleware('throttle:6,1,mfa-email')->name('email');
    Route::get('/setup', [MfaController::class, 'setup'])->name('setup');
    Route::post('/setup', [MfaController::class, 'setupConfirm'])->middleware('throttle:10,1,mfa-setup')->name('setup.confirm');
    Route::get('/cancel', [MfaController::class, 'cancel'])->name('cancel');
});

Route::post('/logout', [LoginController::class, 'logout'])
    ->name('logout')
    ->middleware('auth');

// Opening /logout as a page (Back, Refresh, history, an expired session) used
// to show "405 Method Not Allowed". It now goes home instead: the sign-in page
// when signed out, or the officer's dashboard when still signed in. It does NOT
// sign anyone out — that still needs the Sign out button (a POST with CSRF).
Route::get('/logout', fn () => redirect('/'));

/*
|--------------------------------------------------------------------------
| Terms & Conditions / Privacy Policy
|--------------------------------------------------------------------------
| Public on purpose — people read these BEFORE registering. Text comes from
| config/legal.php (the mobile app gets the same text from GET /api/legal).
*/

Route::get('/terms', [LegalController::class, 'terms'])->name('legal.terms');
Route::get('/privacy', [LegalController::class, 'privacy'])->name('legal.privacy');

/*
|--------------------------------------------------------------------------
| Visitor email verification
|--------------------------------------------------------------------------
| Public: opened from the link in the visitor's verification email. GET
| only shows a confirmation page; the single-use token is consumed by the
| POST. Never signs anyone in. See EmailVerificationController.
*/

Route::get('/email/verify/{token}', [EmailVerificationController::class, 'show'])
    ->middleware('throttle:20,1,email-verify-page')
    ->name('email-verification.show');
Route::post('/email/verify', [EmailVerificationController::class, 'verify'])
    ->middleware('throttle:10,1,email-verify-web')
    ->name('email-verification.verify');

/*
|--------------------------------------------------------------------------
| Password reset (visitors and staff)
|--------------------------------------------------------------------------
| Public: opened from the link in the reset email — requested from the
| mobile app's "Forgot Password" (POST /api/auth/password/forgot, visitors)
| or the web login page's "Forgot password?" (POST /forgot-password, staff). GET only shows the
| form; the single-use token is consumed by the POST. Never signs anyone
| in. 'password.reset' is the name Laravel's password broker expects.
| See PasswordResetController / PasswordResetService.
*/

// Staff "Forgot password?" (link on the web login page). Guests only; the
// answer is the same whether or not the address has an account.
Route::middleware('guest')->group(function () {
    Route::get('/forgot-password', [PasswordResetController::class, 'forgotForm'])
        ->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'sendStaffLink'])
        ->middleware('throttle:5,1,staff-password-forgot')
        ->name('password.email');
});

Route::get('/password/reset/{token}', [PasswordResetController::class, 'show'])
    ->middleware('throttle:20,1,password-reset-page')
    ->name('password.reset');
Route::post('/password/reset', [PasswordResetController::class, 'reset'])
    ->middleware('throttle:10,1,password-reset-submit')
    ->name('password.update');

/*
|--------------------------------------------------------------------------
| Staff account setup
|--------------------------------------------------------------------------
| Public: opened from the link the Warden's "Register Officer" sends to a
| new officer by email and SMS. The officer chooses their own password
| here. GET only shows the form; the single-use token is consumed by the
| POST. See StaffSetupController / StaffInvitationService.
*/

Route::get('/staff/setup/{token}', [StaffSetupController::class, 'show'])
    ->middleware('throttle:20,1,staff-setup-page')
    ->name('staff-setup.show');
Route::post('/staff/setup', [StaffSetupController::class, 'submit'])
    ->middleware('throttle:10,1,staff-setup-submit')
    ->name('staff-setup.submit');

/*
|--------------------------------------------------------------------------
| My Profile (profile picture)
|--------------------------------------------------------------------------
| Any signed-in staff member (Warden, Record Officer, Front Desk Officer)
| manages their OWN picture here. See MyProfileController.
*/

Route::prefix('account')
    ->name('account.')
    ->middleware(['auth', 'role:System Administrator/Warden,Record Officer,Front Desk Officer'])
    ->group(function () {
        Route::get('/profile', [MyProfileController::class, 'show'])->name('profile');
        Route::post('/profile/photo', [MyProfileController::class, 'update'])->name('photo.update');
        Route::delete('/profile/photo', [MyProfileController::class, 'destroy'])->name('photo.destroy');
        Route::get('/photo/{staff}', [MyProfileController::class, 'photo'])->name('photo.show');

        // Two-step verification backup codes (shown once) and making new ones.
        Route::get('/mfa/backup-codes', [MfaController::class, 'backupCodes'])->name('mfa.backup-codes');
        Route::get('/mfa/continue', [MfaController::class, 'continue'])->name('mfa.continue');
        Route::post('/mfa/regenerate', [MfaController::class, 'regenerate'])
            ->middleware(['throttle:6,1,mfa-regenerate', 'reauth'])
            ->name('mfa.regenerate');
    });

// A visitor's own photo (taken in the mobile app): any staff role can view it
// — Records Officers during Account Review, Front Desk at the gate.
Route::get('/visitors/{visitor}/photo', [\App\Http\Controllers\VisitorController::class, 'photo'])
    ->middleware(['auth', 'role:System Administrator/Warden,Record Officer,Front Desk Officer'])
    ->name('visitor.photo');

/*
|--------------------------------------------------------------------------
| Home
|--------------------------------------------------------------------------
| Sends a logged-in officer straight to their own dashboard.
*/

Route::get('/', function () {
    if (! auth()->check()) {
        return redirect()->route('login');
    }

    return match (auth()->user()->role?->role_name) {
        'System Administrator/Warden' => redirect()->route('admin.dashboard'),
        'Record Officer' => redirect()->route('dashboard'),
        'Front Desk Officer' => redirect()->route('frontdesk.dashboard'),

        default => redirect()
            ->route('login')
            ->with(
                'status',
                'This account type has no web dashboard — use the mobile app instead.'
            ),
    };
})->name('home');


/*
|--------------------------------------------------------------------------
| System Administrator / Warden dashboard
|--------------------------------------------------------------------------
*/

Route::prefix('admin')
    ->name('admin.')
    ->middleware([
        'auth',
        'role:System Administrator/Warden'
    ])
    ->group(function () {

        /*
        |--------------------------------------------------------------------------
        | Dashboard
        |--------------------------------------------------------------------------
        */

        Route::get('/', [DashboardController::class, 'index'])
            ->name('dashboard');


        /*
        |--------------------------------------------------------------------------
        | User Management
        |--------------------------------------------------------------------------
        */

        Route::get('/users', [UserController::class, 'index'])
            ->name('users.index');

        Route::post('/users', [UserController::class, 'store'])
            ->name('users.store');

        // Live "is this email already used?" check for the Register / Edit Officer forms.
        Route::get('/users/check-email', [UserController::class, 'checkEmail'])
            ->middleware('throttle:60,1,staff-email-check')
            ->name('users.check-email');

        // Changing an existing officer's details / status requires the
        // admin to re-enter their own password as the final step.
        Route::patch('/users/{id}', [UserController::class, 'update'])
            ->middleware('reauth')
            ->name('users.update');

        Route::patch('/users/{id}/toggle-status', [UserController::class, 'toggleStatus'])
            ->middleware('reauth')
            ->name('users.toggle-status');

        // New link for an officer who has not finished setting up (the old
        // link stops working). Changes no one's details, so no password prompt.
        Route::post('/users/{id}/resend-invite', [UserController::class, 'resendInvite'])
            ->name('users.resend-invite');


        /*
        |--------------------------------------------------------------------------
        | PDL Management
        |--------------------------------------------------------------------------
        */

        Route::get('/pdls', [PdlController::class, 'index'])
            ->name('pdls.index');

        // Read-only profile / legal records / disciplinary records of one PDL.
        // Every PDL in custody by number of visits (the dashboard's Most / Least Visited cards open it).
        Route::get('/pdl-visits', [PdlController::class, 'visits'])
            ->name('pdls.visits');

        // Sidebar badges, refreshed by the admin layout every 30 seconds.
        Route::get('/nav-badges', \App\Http\Controllers\Admin\NavBadgesController::class)
            ->name('nav-badges');

        Route::get('/pdls/{pdl}', [PdlController::class, 'show'])
            ->name('pdls.show');

        // The PDL's photo is private storage, so the Warden gets their own route to it.
        Route::get('/pdls/{pdl}/photo', [PdlController::class, 'photo'])
            ->name('pdls.photo');


        /*
        |--------------------------------------------------------------------------
        | Visitor Management
        |--------------------------------------------------------------------------
        */

        Route::get('/visitors', [VisitorController::class, 'index'])
            ->name('visitors.index');

        // Read-only profile / PDL relationships / visit history / flags of one visitor.
        Route::get('/visitors/{visitor}', [VisitorController::class, 'show'])
            ->name('visitors.show');

        // Switch the visitor's ACCOUNT on/off (not their verification).
        Route::patch('/visitors/{visitor}/account-status', [VisitorController::class, 'setAccountStatus'])
            ->middleware('reauth')
            ->name('visitors.account-status');

        // Review a Front Desk report (confirm / dismiss), or dismiss a
        // confirmed flag to correct a mistake. Warden re-enters their password.
        Route::post('/visitors/{visitor}/flags/{flag}/confirm', [VisitorController::class, 'confirmFlag'])
            ->middleware('reauth')
            ->name('visitors.flags.confirm');
        Route::post('/visitors/{visitor}/flags/{flag}/dismiss', [VisitorController::class, 'dismissFlag'])
            ->middleware('reauth')
            ->name('visitors.flags.dismiss');

        // Phase 3b: holds, resolve, revise, reinstate (a mistaken dismissal)
        // and lifting a permanent bar. Each needs a reason and the password.
        Route::post('/visitors/{visitor}/flags/{flag}/hold', [VisitorController::class, 'holdFlag'])
            ->middleware('reauth')
            ->name('visitors.flags.hold');
        Route::post('/visitors/{visitor}/flags/{flag}/release-hold', [VisitorController::class, 'releaseHoldFlag'])
            ->middleware('reauth')
            ->name('visitors.flags.release-hold');
        Route::post('/visitors/{visitor}/flags/{flag}/resolve', [VisitorController::class, 'resolveFlag'])
            ->middleware('reauth')
            ->name('visitors.flags.resolve');
        Route::post('/visitors/{visitor}/flags/{flag}/revise', [VisitorController::class, 'reviseFlag'])
            ->middleware('reauth')
            ->name('visitors.flags.revise');
        Route::post('/visitors/{visitor}/flags/{flag}/reinstate', [VisitorController::class, 'reinstateFlag'])
            ->middleware('reauth')
            ->name('visitors.flags.reinstate');
        Route::post('/visitors/{visitor}/lift-bar', [VisitorController::class, 'liftBar'])
            ->middleware('reauth')
            ->name('visitors.lift-bar');
        /*
        |--------------------------------------------------------------------------
        | Check-In / Check-Out
        |--------------------------------------------------------------------------
        */

        Route::get('/checkins', [CheckinController::class, 'index'])
            ->name('checkins.index');

        // PDF of the check-in / check-out log (same filters as the page).
        Route::get('/checkins/export', [CheckinController::class, 'export'])
            ->name('checkins.export');


        /*
        |--------------------------------------------------------------------------
        | Audit Trail
        |--------------------------------------------------------------------------
        */

        Route::get('/audit', [AuditController::class, 'index'])
            ->name('audit.index');


        /*
        |--------------------------------------------------------------------------
        | Settings
        |--------------------------------------------------------------------------
        */

        Route::get('/settings', [SettingsController::class, 'index'])
            ->name('settings.index');
        // Help Center contact shown in the visitor app; admin re-enters their password.
        Route::put('/settings/facility-contact', [SettingsController::class, 'updateFacilityContact'])
            ->middleware('reauth')
            ->name('settings.facility-contact');
        // Weekly visit limit per visitor; admin re-enters their password.
        Route::put('/settings/visiting-rules', [SettingsController::class, 'updateVisitingRules'])
            ->middleware('reauth')
            ->name('settings.visiting-rules');
    });


/*
|--------------------------------------------------------------------------
| Records Officer module
|--------------------------------------------------------------------------
*/

Route::middleware([
    'auth',
    'role:Record Officer'
])->group(function () {

    /*
    |--------------------------------------------------------------------------
    | Dashboard
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/dashboard',
        [\App\Http\Controllers\DashboardController::class, 'index']
    )->name('dashboard');


    /*
    |--------------------------------------------------------------------------
    | Old pages, now merged elsewhere (kept as redirects for bookmarks)
    |--------------------------------------------------------------------------
    | Custody History      → each PDL profile's "Custody History" panel, and
    |                        Activity Log filtered to custody changes.
    | Visitation Tracking  → PDL Management's "Last Visit" column and
    |                        "Visits" filter.
    */

    Route::get('/custody-history', fn () => redirect()->route('activity-log.index', ['category' => 'custody']))
        ->name('custody-history.index');

    Route::get('/visitation-tracking', fn () => redirect()->route('pdl.index', ['visits' => 'stale']))
        ->name('visitation-tracking.index');

    // One PDL's visit history (linked from the PDL profile and list).
    Route::get(
        '/visitation-tracking/{pdl}',
        [VisitationTrackingController::class, 'show']
    )->name('visitation-tracking.show');


    /*
    |--------------------------------------------------------------------------
    | Export Data (CSV for reports / analytics)
    |--------------------------------------------------------------------------
    */

    Route::get('/exports', [\App\Http\Controllers\DataExportController::class, 'index'])->name('exports.index');
    Route::get('/exports/pdls', [\App\Http\Controllers\DataExportController::class, 'pdls'])->name('exports.pdls');
    Route::get('/exports/cases', [\App\Http\Controllers\DataExportController::class, 'cases'])->name('exports.cases');
    Route::get('/exports/visits', [\App\Http\Controllers\DataExportController::class, 'visits'])->name('exports.visits');


    /*
    |--------------------------------------------------------------------------
    | PDL Management
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/pdls',
        [\App\Http\Controllers\PdlController::class, 'index']
    )->name('pdl.index');

    Route::get(
        '/pdls/create',
        [\App\Http\Controllers\PdlController::class, 'create']
    )->name('pdl.create');

    Route::post(
        '/pdls',
        [\App\Http\Controllers\PdlController::class, 'store']
    )->name('pdl.store');

    Route::get(
        '/pdls/{pdl}',
        [\App\Http\Controllers\PdlController::class, 'show']
    )->name('pdl.show');

    // PDL photo from the private disk (never publicly reachable).
    Route::get(
        '/pdls/{pdl}/photo',
        [\App\Http\Controllers\PdlController::class, 'photo']
    )->name('pdl.photo');

    // Editing a PDL's details requires the Record Officer to re-enter
    // their own password as the final step.
    Route::put(
        '/pdls/{pdl}',
        [\App\Http\Controllers\PdlController::class, 'update']
    )->middleware('reauth')->name('pdl.update');

    // A released or transferred PDL back into custody on the same record.
    Route::post(
        '/pdls/{pdl}/readmit',
        [\App\Http\Controllers\PdlController::class, 'readmit']
    )->middleware('reauth')->name('pdl.readmit');

    Route::post(
        '/pdls/{pdl}/legal-records',
        [\App\Http\Controllers\PdlController::class, 'storeLegalRecord']
    )->name('pdl.legal-records.store');

    // Status, date filed, next hearing, conviction and remarks of one case.
    Route::patch(
        '/pdls/{pdl}/legal-records/{record}',
        [\App\Http\Controllers\PdlController::class, 'updateLegalRecord']
    )->name('pdl.legal-records.update');

    Route::post(
        '/pdls/{pdl}/disciplinary-records',
        [\App\Http\Controllers\PdlController::class, 'storeDisciplinaryRecord']
    )->name('pdl.disciplinary-records.store');

    Route::post(
        '/pdls/{pdl}/restrictions',
        [\App\Http\Controllers\PdlController::class, 'storeRestriction']
    )->name('pdl.restrictions.store');

    Route::patch(
        '/pdls/{pdl}/restrictions/{restriction}/lift',
        [\App\Http\Controllers\PdlController::class, 'liftRestriction']
    )->name('pdl.restrictions.lift');


    /*
    |--------------------------------------------------------------------------
    | Cell Blocks (capacity + occupancy, feeds the PDL Cell/Block dropdown)
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/cell-blocks',
        [\App\Http\Controllers\CellBlockController::class, 'index']
    )->name('cell-blocks.index');

    Route::post(
        '/cell-blocks',
        [\App\Http\Controllers\CellBlockController::class, 'store']
    )->name('cell-blocks.store');

    Route::put(
        '/cell-blocks/{cellBlock}',
        [\App\Http\Controllers\CellBlockController::class, 'update']
    )->name('cell-blocks.update');

    // A dorm's own visiting schedule (replaces the classification days for its PDLs).
    Route::get('/cell-blocks/{cellBlock}/visiting-hours', [\App\Http\Controllers\DormVisitingHoursController::class, 'index'])
        ->name('cell-blocks.visiting-hours');
    Route::post('/cell-blocks/{cellBlock}/visiting-hours', [\App\Http\Controllers\DormVisitingHoursController::class, 'store'])
        ->name('cell-blocks.visiting-hours.store');
    Route::delete('/cell-blocks/{cellBlock}/visiting-hours/{rule}', [\App\Http\Controllers\DormVisitingHoursController::class, 'destroy'])
        ->name('cell-blocks.visiting-hours.destroy');


    /*
    |--------------------------------------------------------------------------
    | Manage Visitor Slots (capacity of each visiting session)
    |--------------------------------------------------------------------------
    | Dated sessions are visit_schedules rows; the weekly defaults are
    | facility_visitation_rules. Rules live in App\Services\VisitSlotService.
    */

    // Sidebar badges, refreshed by the page every minute.
    Route::get('/nav-badges', \App\Http\Controllers\NavBadgesController::class)->name('nav-badges');

    // Who is coming: confirmed / awaiting visits from today onward.
    Route::get(
        '/upcoming-visits',
        [\App\Http\Controllers\UpcomingVisitsController::class, 'index']
    )->name('upcoming-visits.index');

    Route::get(
        '/visitor-slots',
        [\App\Http\Controllers\VisitSlotController::class, 'index']
    )->name('visitor-slots.index');

    Route::post(
        '/visitor-slots',
        [\App\Http\Controllers\VisitSlotController::class, 'store']
    )->name('visitor-slots.store');

    // Special visiting day: open a date outside the regular Thu–Sun days.
    Route::post(
        '/visitor-slots/special',
        [\App\Http\Controllers\VisitSlotController::class, 'storeSpecial']
    )->name('visitor-slots.special');

    Route::get(
        '/visitor-slots/{visitSchedule}',
        [\App\Http\Controllers\VisitSlotController::class, 'show']
    )->whereNumber('visitSchedule')->name('visitor-slots.show');

    Route::put(
        '/visitor-slots/{visitSchedule}',
        [\App\Http\Controllers\VisitSlotController::class, 'update']
    )->whereNumber('visitSchedule')->name('visitor-slots.update');

    Route::patch(
        '/visitor-slots/{visitSchedule}/status',
        [\App\Http\Controllers\VisitSlotController::class, 'updateStatus']
    )->whereNumber('visitSchedule')->name('visitor-slots.status');


    /*
    |--------------------------------------------------------------------------
    | Visitor Management
    |--------------------------------------------------------------------------
    */

    Route::get(
        '/visitors',
        [\App\Http\Controllers\VisitorController::class, 'index']
    )->name('visitor.index');

    Route::get(
        '/visitors/{visitor}',
        [\App\Http\Controllers\VisitorController::class, 'show']
    )->name('visitor.show');

    // Staff review of the visitor's submitted information/documents
    // (visitor_profiles.verification_status). Separate from email verification.
    // Read-only log of everything done in the Records area.
    Route::get(
        '/activity-log',
        [\App\Http\Controllers\ActivityLogController::class, 'index']
    )->name('activity-log.index');

    // Review Queue: one sidebar entry for every review list. Opens Accounts
    // when accounts are waiting, else PDL Links when only those are waiting.
    // (Visit requests need no review: a booking is confirmed at once.)
    Route::get('/review-queue', function () {
        $accountsWaiting = \App\Services\ReviewQueue::accountsQuery()->exists();
        $pdlLinksWaiting = ! $accountsWaiting
            && (\App\Services\ReviewQueue::pdlLinksQuery()->exists() || \App\Services\ReviewQueue::pdlRequestsQuery()->exists());

        return redirect()->route($pdlLinksWaiting ? 'pdl-links.index' : 'account-reviews.index');
    })->name('review-queue');

    // Queue of visitor accounts waiting for approval (identity check).
    Route::get(
        '/account-reviews',
        [\App\Http\Controllers\AccountReviewController::class, 'index']
    )->name('account-reviews.index');

    // Pending PDL relationships of approved visitors (an additional PDL).
    // List only: each row opens the visitor page, where the relationship is
    // reviewed and approved as before.
    Route::get(
        '/review-queue/pdl-links',
        [\App\Http\Controllers\PdlLinkReviewController::class, 'index']
    )->name('pdl-links.index');

    // Phase 5B, Stage 3: a visitor's request to add another PDL — view its
    // documents, match it to the actual PDL (creates, reuses or reopens a
    // pending relationship), or reject it.
    Route::get('/review-queue/pdl-requests/{pdlLinkRequest}', [\App\Http\Controllers\PdlLinkReviewController::class, 'show'])
        ->whereNumber('pdlLinkRequest')->name('pdl-requests.show');
    Route::post('/review-queue/pdl-requests/{pdlLinkRequest}/link', [\App\Http\Controllers\PdlLinkReviewController::class, 'link'])
        ->whereNumber('pdlLinkRequest')->name('pdl-requests.link');
    Route::post('/review-queue/pdl-requests/{pdlLinkRequest}/reject', [\App\Http\Controllers\PdlLinkReviewController::class, 'reject'])
        ->whereNumber('pdlLinkRequest')->name('pdl-requests.reject');

    Route::get(
        '/visitors/{visitor}/ids/{idDocument}/file',
        [\App\Http\Controllers\VisitorController::class, 'idFile']
    )->name('visitor.ids.file');

    Route::post(
        '/visitors/{visitor}/approve',
        [\App\Http\Controllers\VisitorController::class, 'approve']
    )->name('visitor.approve');

    Route::post(
        '/visitors/{visitor}/reject',
        [\App\Http\Controllers\VisitorController::class, 'reject']
    )->name('visitor.reject');

    // Returned accounts left uncorrected: close (Closed tab) and reopen.
    Route::post('/visitors/{visitor}/close-return', [\App\Http\Controllers\VisitorController::class, 'closeReturn'])
        ->name('visitor.return.close');
    Route::post('/visitors/{visitor}/reopen-return', [\App\Http\Controllers\VisitorController::class, 'reopenReturn'])
        ->name('visitor.return.reopen');

    Route::post(
        '/visitors/{visitor}/ids/{idDocument}/verify',
        [\App\Http\Controllers\VisitorController::class, 'verifyId']
    )->name('visitor.ids.verify');

    Route::post(
        '/visitors/{visitor}/ids/{idDocument}/reject',
        [\App\Http\Controllers\VisitorController::class, 'rejectId']
    )->name('visitor.ids.reject');

    // The ID's expiry date as printed on it, or "no expiry date".
    Route::post(
        '/visitors/{visitor}/ids/{idDocument}/expiry',
        [\App\Http\Controllers\VisitorController::class, 'setIdExpiry']
    )->name('visitor.ids.expiry');

    // A duplicate ID waiting for review, set aside (kept, never approved).
    Route::post(
        '/visitors/{visitor}/ids/{idDocument}/set-aside',
        [\App\Http\Controllers\VisitorController::class, 'setAsideId']
    )->name('visitor.ids.set-aside');

    // The visitor's own photo: reject it, or ask for a new one (reject only; no per-item approve).
    Route::post(
        '/visitors/{visitor}/photo/reject',
        [\App\Http\Controllers\VisitorController::class, 'rejectPhoto']
    )->name('visitor.photo.reject');

    // Approved visitor: accept the replacements they sent.
    Route::post(
        '/visitors/{visitor}/replacements/accept',
        [\App\Http\Controllers\VisitorController::class, 'acceptReplacements']
    )->name('visitor.replacements.accept');

    // PDL search for the "Add PDL Relationship" form (JSON).
    Route::get(
        '/visitors/{visitor}/relatable-pdls',
        [\App\Http\Controllers\VisitorController::class, 'searchRelatablePdls']
    )->middleware('throttle:60,1,pdl-search')->name('visitor.relatable-pdls');

    // "Compare the documents with the records" panel (HTML), refreshed on
    // Account Review when the officer picks another PDL or relationship.
    Route::get(
        '/visitors/{visitor}/relationship-compare',
        \App\Http\Controllers\RelationshipCompareController::class
    )->middleware('throttle:60,1,pdl-search')->name('visitor.relationship-compare');

    // Registers a visitor↔PDL relationship as pending; verify it below.
    Route::post(
        '/visitors/{visitor}/relationships',
        [\App\Http\Controllers\VisitorController::class, 'storeRelationship']
    )->name('visitor.relationships.store');

    Route::post(
        '/visitors/{visitor}/relationships/{relationship}/verify',
        [\App\Http\Controllers\VisitorController::class, 'verifyRelationship']
    )->name('visitor.relationships.verify');

    Route::post(
        '/visitors/{visitor}/relationships/{relationship}/reject',
        [App\Http\Controllers\VisitorController::class, 'rejectRelationship']
    )->name('visitor.relationships.reject');

    // Send a pending relationship back with what to fix (instead of a Reject per file).
    Route::post(
        '/visitors/{visitor}/relationships/{relationship}/return',
        [App\Http\Controllers\RelationshipRequirementController::class, 'returnRelationship']
    )->name('visitor.relationships.return');

    // BJMP requirements per relationship (documents the visitor uploads
    // from the app, officer confirmations, relationship details).
    Route::patch(
        '/visitors/{visitor}/relationships/{relationship}',
        [App\Http\Controllers\RelationshipRequirementController::class, 'updateDetails']
    )->name('visitor.relationships.update');

    Route::get(
        '/visitors/{visitor}/relationships/{relationship}/supporting-document',
        [App\Http\Controllers\RelationshipRequirementController::class, 'legacyFile']
    )->name('visitor.relationships.legacy-file');

    Route::post(
        '/visitors/{visitor}/relationships/{relationship}/confirmations/{key}',
        [App\Http\Controllers\RelationshipRequirementController::class, 'confirm']
    )->name('visitor.relationships.confirm');

    Route::delete(
        '/visitors/{visitor}/relationships/{relationship}/confirmations/{key}',
        [App\Http\Controllers\RelationshipRequirementController::class, 'unconfirm']
    )->name('visitor.relationships.unconfirm');

    Route::get(
        '/relationship-documents/{document}/file',
        [App\Http\Controllers\RelationshipRequirementController::class, 'file']
    )->name('relationship-documents.file');

    Route::post(
        '/relationship-documents/{document}/verify',
        [App\Http\Controllers\RelationshipRequirementController::class, 'verifyDocument']
    )->name('relationship-documents.verify');

    Route::post(
        '/relationship-documents/{document}/reject',
        [App\Http\Controllers\RelationshipRequirementController::class, 'rejectDocument']
    )->name('relationship-documents.reject');

    Route::post(
        '/visitors/{visitor}/flags',
        [App\Http\Controllers\VisitorController::class, 'storeFlag']
    )->name('visitor.flags.store');

    Route::post(
        '/visitors/{visitor}/flags/{flag}/resolve',
        [App\Http\Controllers\VisitorController::class, 'resolveFlag']
    )->name('visitor.flags.resolve');

    // Review a Front Desk incident report (VisitorFlagService).
    Route::post(
        '/visitors/{visitor}/flags/{flag}/confirm',
        [App\Http\Controllers\VisitorController::class, 'confirmFlag']
    )->name('visitor.flags.confirm');

    Route::post(
        '/visitors/{visitor}/flags/{flag}/dismiss',
        [App\Http\Controllers\VisitorController::class, 'dismissFlag']
    )->name('visitor.flags.dismiss');

    // Hold the account while a report is reviewed, or release the hold.
    Route::post(
        '/visitors/{visitor}/flags/{flag}/hold',
        [App\Http\Controllers\VisitorController::class, 'holdFlag']
    )->name('visitor.flags.hold');

    Route::post(
        '/visitors/{visitor}/flags/{flag}/release-hold',
        [App\Http\Controllers\VisitorController::class, 'releaseHoldFlag']
    )->name('visitor.flags.release-hold');

    Route::post(
        '/visitors/{visitor}/visits/assign',
        [\App\Http\Controllers\VisitAssignmentController::class, 'store']
    )->name('visitor.visits.assign');
});


/*
|--------------------------------------------------------------------------
| Front Desk Officer
|--------------------------------------------------------------------------
| Front Desk handles visitor-facing gate operations:
|
| - Dashboard
| - QR Check-In / Check-Out
| - Walk-in Visitors
| - Visit Schedule
| - Visitor Lookup
| - Attendance Log
| - Settings
|
| IMPORTANT CHECK-IN FLOW:
|
| QR Scan
|     ↓
| Verify QR / Visitor / Schedule
|     ↓
| Display Visitor Information
|     ↓
| Front Desk verifies surrendered ID
|     ↓
| Confirm Check-In
|     ↓
| Create VisitCheckin record
|     ↓
| Mark QR as used
|     ↓
| Audit the transaction
|--------------------------------------------------------------------------
*/

Route::prefix('front-desk')
    ->name('frontdesk.')
    ->middleware([
        'auth',
        'role:Front Desk Officer'
    ])
    ->group(function () {

        /*
        |--------------------------------------------------------------------------
        | Front Desk Dashboard
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/',
            [FrontDeskDashboardController::class, 'index']
        )->name('dashboard');

        Route::get(
            '/dashboard/stats',
            [FrontDeskDashboardController::class, 'stats']
        )->name('dashboard.stats');

        // Sidebar badges (FrontDeskNavBadges), refreshed by the layout.
        Route::get('/nav-badges', \App\Http\Controllers\FrontDesk\NavBadgesController::class)
            ->name('nav-badges');

        // Deny Entry / Report Violation at the gate, or Report Incident for a
        // visitor inside: a pending_review report (VisitorFlagService::report).
        Route::post('/visits/{visitRequest}/incident-report', \App\Http\Controllers\FrontDesk\IncidentReportController::class)
            ->middleware('throttle:20,1,incident-report')
            ->name('incident-report.store');


        /*
        |--------------------------------------------------------------------------
        | Check-In / Check-Out
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/checkin-checkout',
            [CheckinCheckoutController::class, 'index']
        )->name('checkin-checkout');


        /*
        |--------------------------------------------------------------------------
        | QR Code Scanner
        |--------------------------------------------------------------------------
        |
        | The scanner only verifies the QR code.
        |
        | It does NOT check the visitor in yet.
        |
        */

        Route::post(
            '/checkin-checkout/scan',
            [CheckinCheckoutController::class, 'scanQr']
        )->name('checkin-checkout.scan');


        /*
        |--------------------------------------------------------------------------
        | Confirm QR Check-In
        |--------------------------------------------------------------------------
        |
        | This is the actual check-in action.
        |
        | The Front Desk Officer must first:
        |
        | 1. Scan the QR
        | 2. Review visitor information
        | 3. Verify the visitor's ID
        | 4. Select the surrendered ID type
        | 5. Click Confirm Check-In
        |
        */

        Route::post(
            '/checkin-checkout/confirm',
            [CheckinCheckoutController::class, 'confirmQrCheckIn']
        )->name('checkin-checkout.confirm');


        /*
        |--------------------------------------------------------------------------
        | Manual Check-In
        |--------------------------------------------------------------------------
        |
        | Backup option when QR scanning cannot be used.
        |
        */

        Route::post(
            '/checkin-checkout/{visitRequest}/check-in',
            [CheckinCheckoutController::class, 'checkIn']
        )->name('checkin-checkout.check-in');


        /*
        |--------------------------------------------------------------------------
        | Check-Out
        |--------------------------------------------------------------------------
        |
        | Used when a visitor leaves the facility.
        |
        */

        Route::post(
            '/checkin-checkout/{checkin}/check-out',
            [CheckinCheckoutController::class, 'checkOut']
        )->name('checkin-checkout.check-out');


        /*
        |--------------------------------------------------------------------------
        | Close Record – Exit Not Recorded
        |--------------------------------------------------------------------------
        |
        | For a visitor still marked inside after their visit ended because
        | nobody recorded the check-out. Not a check-out: no exit time is
        | recorded. Requires an explanation and the officer's password.
        |
        */

        Route::post(
            '/checkin-checkout/{checkin}/close-unrecorded',
            [CheckinCheckoutController::class, 'closeUnrecordedExit']
        )->middleware('reauth')
            ->name('checkin-checkout.close-unrecorded');


        /*
        |--------------------------------------------------------------------------
        | Visit Schedule
        |--------------------------------------------------------------------------
        |
        | Today's visitors (one tab per dashboard card) and the upcoming
        | visiting sessions.
        |
        */

        Route::get(
            '/schedule/{tab?}',
            [FrontDeskScheduleController::class, 'index']
        )->whereIn('tab', [...array_keys(FrontDeskDashboardController::LISTS), FrontDeskScheduleController::SESSIONS_TAB])
            ->name('schedule');


        /*
        |--------------------------------------------------------------------------
        | Visitor Lookup
        |--------------------------------------------------------------------------
        */

        Route::get(
            '/visitor-lookup',
            [VisitorLookupController::class, 'index']
        )->name('visitor-lookup');

        Route::get(
            '/visitor-lookup/{visitor}',
            [VisitorLookupController::class, 'show']
        )->name('visitor-lookup.show');

        Route::get(
            '/visitor-lookup/{visitor}/ids/{idDocument}/photo',
            [VisitorLookupController::class, 'idPhoto']
        )->name('visitor-lookup.id-photo');


        /*
        |--------------------------------------------------------------------------
        | Walk-in Visitors
        |--------------------------------------------------------------------------
        |
        | Visitors without a phone: found or registered at the desk, with the
        | PDL and a session Records opened; the Front Desk checks the originals
        | and approves (or rejects) once, which books that session; then
        | checked in and out at the gate (WalkInService).
        |
        */

        Route::get('/walk-ins', [WalkInController::class, 'index'])->name('walk-ins.index');
        Route::get('/walk-ins/create', [WalkInController::class, 'create'])->name('walk-ins.create');
        Route::get('/walk-ins/pdl-search', [WalkInController::class, 'pdlSearch'])->middleware('throttle:60,1,pdl-search')->name('walk-ins.pdl-search');
        Route::get('/walk-ins/slots', [WalkInController::class, 'slots'])->middleware('throttle:60,1,walk-in-slots')->name('walk-ins.slots');
        Route::post('/walk-ins', [WalkInController::class, 'store'])->name('walk-ins.store');
        Route::get('/walk-ins/{visitor}', [WalkInController::class, 'show'])->name('walk-ins.show');
        // A registered walk-in came back: a new arrival, approved at the desk.
        Route::post('/walk-ins/{visitor}/arrivals', [WalkInController::class, 'storeArrival'])->name('walk-ins.arrivals.store');
        // Another date or session for an arrival not decided yet.
        Route::post('/walk-ins/{visitor}/slot', [WalkInController::class, 'updateSlot'])->name('walk-ins.slot.update');
        // A walk-in registered without an email: added once, for the mobile app.
        Route::post('/walk-ins/{visitor}/email', [WalkInController::class, 'addEmail'])->name('walk-ins.email.store');
        // The walk-in assessment (approve or reject) and the files it is decided on.
        Route::post('/walk-ins/{visitor}/assessment', [WalkInController::class, 'assess'])->name('walk-ins.assessment');
        Route::get('/walk-ins/{visitor}/files/{kind}/{file}', [WalkInController::class, 'file'])
            ->whereIn('kind', ['id', 'document'])->whereNumber('file')->name('walk-ins.file');


        /*
        |--------------------------------------------------------------------------
        | Attendance Log
        |--------------------------------------------------------------------------
        |
        | Read-only list of every check-in / check-out for a chosen day.
        |
        */

        Route::get(
            '/attendance-log',
            [AttendanceLogController::class, 'index']
        )->name('attendance-log');

    });