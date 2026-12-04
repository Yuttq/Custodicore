<?php

use App\Http\Controllers\Api\AnnouncementApiController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\FacilityContactController;
use App\Http\Controllers\Api\NotificationApiController;
use App\Http\Controllers\Api\PasswordChangeController;
use App\Http\Controllers\Api\RegistrationRequirementsController;
use App\Http\Controllers\Api\ScheduleAvailabilityController;
use App\Http\Controllers\Api\VisitorApiController;
use App\Http\Controllers\Api\VisitorPhotoController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\LegalController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Mobile app API
|--------------------------------------------------------------------------
| Every route/shape here matches src/services/api.js in the mobile repo
| exactly (same paths, same HTTP verbs) — that file was already written
| against this contract before this backend existed, so nothing on the
| mobile side needs to change except src/mock/devFlags.js (flip the
| USE_MOCK_* flags off) and EXPO_PUBLIC_API_URL (point it at this backend).
|
| Auth: Sanctum bearer tokens (Authorization: Bearer <token>), issued by
| POST /auth/login (verified email only) and the Google endpoints — NOT by
| /auth/register, which only sends a verification email. See config/auth.php's 'sanctum'
| guard and App\Models\Account (the accounts table backs both staff web
| logins AND mobile visitor logins).
|
| Naming note: the mobile app's own routes use "scheduleId" for what this
| schema calls visit_requests.visit_request_id (see the doc comment on
| VisitorApiController) — kept as-is here so the mobile code doesn't need
| to change.
*/

Route::prefix('auth')->group(function () {
    // Throttled against password guessing.
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1,login');
    // Throttled: each call may fetch Google's signing keys.
    Route::post('/google', [AuthController::class, 'loginWithGoogle'])->middleware('throttle:10,1');
    // Also throttled against password guessing (a valid Google token is required too).
    Route::post('/google/link', [AuthController::class, 'linkGoogle'])->middleware('throttle:10,1');
    // Same limit: verifies a Google token and creates an account.
    Route::post('/google/register', [AuthController::class, 'registerWithGoogle'])->middleware('throttle:10,1');
    // Creates an account and sends a verification email; never signs in.
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1,register');
    // Email verification (Phase 2). Neither issues a token. Resend is also
    // limited per email address inside the controller.
    Route::post('/email/verify', [EmailVerificationController::class, 'verifyApi'])->middleware('throttle:10,1,email-verify');
    Route::post('/email/resend', [EmailVerificationController::class, 'resend'])->middleware('throttle:6,1,email-resend');
    // Forgot password: emails a reset link (eligible visitors only), same
    // answer for every address. Also limited per email inside the controller.
    Route::post('/password/forgot', [PasswordResetController::class, 'forgot'])->middleware('throttle:6,1,password-forgot');
    Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');
});

// Public: the registration screen shows these BEFORE the visitor has an
// account. Same text as the web /terms and /privacy pages (config/legal.php).
Route::get('/legal', [LegalController::class, 'api']);

// Public, read-only: relationship types and the documents each one needs
// (App\Services\RelationshipRequirements). Rules only — no PDL lookup.
Route::get('/registration/requirements', [RegistrationRequirementsController::class, 'index']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me',[AuthController::class, 'me']);
    Route::patch('/me', [AuthController::class, 'updateMe']);
    // Change password (Security Settings). Needs the current password; wrong
    // ones are also limited per account inside the controller.
    Route::post('/me/password', [PasswordChangeController::class, 'update'])->middleware('throttle:10,1');
    // The visitor's own photo (taken in the app after creating the account).
    Route::post('/me/photo', [VisitorPhotoController::class, 'store'])->middleware('throttle:10,1');
    Route::get('/me/photo', [VisitorPhotoController::class, 'show']);
    // Compliance Record: status + confirmed violations only (no pending or
    // dismissed reports, no staff notes). Any signed-in visitor.
    Route::get('/me/compliance-records', \App\Http\Controllers\Api\ComplianceRecordController::class);

    // Help Center contact (set by the Admin on Settings); null until a phone number is saved.
    Route::get('/facility-contact', FacilityContactController::class);

    Route::get('/documents', [VisitorApiController::class, 'documents']);
    Route::post('/documents', [VisitorApiController::class, 'storeDocument']);
    Route::post('/relationships/{relationship}/supporting-document', [VisitorApiController::class, 'storeSupportingDocument']);
    // Pending or returned visitors: replace a rejected document sent with the registration.
    Route::post('/registration-documents/{requirementKey}', [VisitorApiController::class, 'replaceRegistrationDocument'])
        ->middleware('throttle:10,1');
    // One file per BJMP requirement (marriage certificate, CENOMAR, ...).
    Route::post('/relationships/{relationship}/requirements/{requirementKey}', [VisitorApiController::class, 'storeRequirementDocument'])
        ->where('requirementKey', '[a-z_]+');

    // Visit features need a staff-approved visitor (verification_status =
    // verified). Pending/rejected visitors can still use /me, /documents
    // and /notifications above and below. PDL request submission has its own
    // narrow approved/returned check outside this group. See EnsureVisitorApproved.
    Route::middleware('visitor.approved')->group(function () {
        Route::get('/visits', [VisitorApiController::class, 'index']);
        Route::get('/visits/upcoming', [VisitorApiController::class, 'upcoming']);
        Route::get('/visits/history', [VisitorApiController::class, 'history']);

        // Read-only slot availability for the visitor's verified PDL
        // relationships (Home calendar). Books nothing.
        Route::get('/schedules/availability', [ScheduleAvailabilityController::class, 'index']);

        // The visitor requests one available slot. Created as `assigned`
        // (awaiting Record Officer review) — see VisitAssignmentService.
        Route::post('/visit-requests', [VisitorApiController::class, 'storeVisitRequest'])->middleware('throttle:10,1');

        Route::post('/schedules/{visitRequest}/confirm', [VisitorApiController::class, 'confirm']);
        Route::post('/schedules/{visitRequest}/decline', [VisitorApiController::class, 'decline']);
        Route::post('/schedules/{visitRequest}/cancel', [VisitorApiController::class, 'cancel'])->middleware('throttle:10,1');
        Route::get('/schedules/{visitRequest}/qr', [VisitorApiController::class, 'qr']);
        Route::get('/schedules/{visitRequest}/timeline', [VisitorApiController::class, 'timeline']);
    });

    // PDL requests are also a correction path for returned registrations.
    // The controller permits only approved or returned, email-verified visitors.
    Route::post('/pdl-requests', [\App\Http\Controllers\Api\PdlLinkRequestController::class, 'store'])
        ->middleware('throttle:5,1');

    // Phase 5B: cancel the own open PDL request. Signed-in visitor only (the
    // controller checks ownership, the service that it is still open), but
    // not visitor.approved: a visitor whose account was returned or is no
    // longer approved can still withdraw a request sent while approved.
    Route::post('/pdl-requests/{pdlLinkRequest}/cancel', [\App\Http\Controllers\Api\PdlLinkRequestController::class, 'cancel'])
        ->whereNumber('pdlLinkRequest')
        ->middleware('throttle:10,1');

    // Facility announcements (config/visitation.php) — any signed-in visitor.
    Route::get('/announcements', [AnnouncementApiController::class, 'index']);

    Route::get('/notifications', [NotificationApiController::class, 'index']);
    Route::get('/notifications/unread-count', [NotificationApiController::class, 'unreadCount']);
    Route::patch('/notifications/{notification}/read', [NotificationApiController::class, 'markRead']);
});
