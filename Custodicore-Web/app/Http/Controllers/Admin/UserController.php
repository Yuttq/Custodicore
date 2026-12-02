<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StaffAccountRequest;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Module;
use App\Models\Role;
use App\Models\StaffProfile;
use App\Services\Auth\StaffInvitationService;
use App\Support\Sanitizer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Support\Pages;
use Illuminate\View\View;

/**
 * Module 1.1 User Management — real accounts + staff_profiles rows (the
 * same tables the Records Officer and Front Desk modules' officers log
 * into).
 *
 * The admin's only write access on this dashboard is here: registering a
 * new BJMP officer account, updating an existing officer's details when
 * they request a change, and switching an account on or off.
 *
 * The admin never sets a password. A new account is created inactive and
 * the officer is sent a one-time "set up your account" link by email and
 * SMS (StaffInvitationService) to choose their own password. The admin can
 * resend the link while the officer has not finished setting up.
 */
class UserController extends Controller
{
    /** The staff roles this page manages (visitors are handled elsewhere). */
    private const ROLE_NAMES = StaffAccountRequest::ROLE_NAMES;

    /** Laravel passes in the invitation service, which creates accounts and sends setup links. */
    public function __construct(private StaffInvitationService $invitations) {}

    /**
     * GET admin/users — the officer accounts list.
     *
     * How it works:
     *  1. rows() loads every staff account that matches the search.
     *  2. If a summary card was clicked (?filter=), keep only the accounts
     *     that pass that card's test in $matches.
     *  3. The cards are counted from ALL accounts (rows(null)).
     *  4. Page the table and render the view.
     */
    public function index(Request $request): View
    {
        $search = Sanitizer::text($request->query('q'));

        // Clicking a summary card filters the table: ?filter=active|awaiting|inactive.
        $filter = $request->query('filter');
        $filter = in_array($filter, ['active', 'awaiting', 'inactive'], true) ? $filter : null;

        // One small test per filter. 'invite' is non-null while the officer
        // has not used their setup link yet (it is 'pending' or 'expired').
        $matches = [
            'active' =>fn ($a) => $a['status'] === 'active',
            'awaiting' => fn ($a) => $a['invite'] !== null,
            'inactive' => fn ($a) => $a['status'] !== 'active' && $a['invite'] === null,
        ];

        $accounts = self::rows($search);
        if ($filter) {
            $accounts = array_values(array_filter($accounts, $matches[$filter]));
        }

        // The cards always count ALL accounts, whatever the search or filter.
        $all = self::rows(null);
        // $count('active') = how many of all accounts pass the 'active' test, as text.
        $count = fn(string $key) => (string) count(array_filter($all, $matches[$key]));
        $summary = [
            ['label' => 'Total Accounts', 'value' => (string) count($all), 'icon' => 'users', 'accent' => 'info',
                'href' => route('admin.users.index'), 'active' => $filter === null && $search === null],
            ['label' => 'Active', 'value' => $count('active'), 'icon' => 'check-circle', 'accent' => 'success',
                'href' => route('admin.users.index', ['filter' => 'active']), 'active' => $filter === 'active'],
            ['label' => 'Awaiting Setup', 'value' => $count('awaiting'), 'icon' => 'clock', 'accent' => 'warning',
                'href' => route('admin.users.index', ['filter' => 'awaiting']), 'active' => $filter === 'awaiting'],
            ['label' => 'Inactive', 'value' => $count('inactive'), 'icon' => 'warning', 'accent' => 'danger',
                'href' => route('admin.users.index', ['filter' => 'inactive']), 'active' => $filter === 'inactive'],
        ];

        $filterLabel = ['active' => 'Active accounts', 'awaiting' => 'Accounts awaiting setup', 'inactive' => 'Inactive accounts'][$filter] ?? null;

        $accounts = Pages::of($accounts);

        return view('admin.users.index', [
            'accounts' => $accounts,
            'summary' => $summary,
            'search' => $search,
            'filter' => $filter,
            'filterLabel' => $filterLabel,
            'totalAccounts' => count($all),
            'suffixes' => Sanitizer::SUFFIXES,
            // False while MAIL_MAILER=log: the confirmation step then warns that nothing will really be emailed.
            'mailConnected' => ! StaffInvitationService::mailIsLogOnly(),
        ]);
    }

    /**
     * GET admin/users/check-email?email=&ignore= — live "is this email free?"
     * check for the Register / Edit Officer forms. The real check is still
     * StaffAccountRequest on submit; this only warns the Warden early.
     */
    public function checkEmail(Request $request): JsonResponse
    {
        // The email typed so far, cleaned. 'ignore' is the id of the account
        // being edited, so its own current email is not reported as taken.
        $email = Sanitizer::email(is_string($request->query('email')) ? $request->query('email') : null);
        $ignore = is_numeric($request->query('ignore')) ? (int) $request->query('ignore') : null;

        // Not a complete email yet: answer "unknown" (null) so the form
        // shows no warning while the Warden is still typing.
        if ($email === null || $email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return response()->json(['available' => null, 'message' => null]);
        }

        // Same check the form uses on submit: null means the email is free,
        // otherwise it is the message explaining who already uses it.
        $message = StaffAccountRequest::emailTakenMessage($email, $ignore);

        return response()->json(['available' => $message === null, 'message' => $message]);
    }

    /**
     * POST admin/users — register a new officer.
     *
     * How it works:
     *  1. StaffAccountRequest has already validated the form before this
     *     method runs; $data holds only the validated fields.
     *  2. Inside a transaction, re-check the email and create the account
     *     and staff profile (createStaffAccount makes it inactive, with a
     *     setup link instead of a password).
     *  3. Send the setup link by email/SMS, write an audit log entry, and
     *     return to the list with a status message.
     */
    public function store(StaffAccountRequest $request): RedirectResponse
    {
        $data = $request->validated();

        try {
            $account = DB::transaction(function () use ($data) {
                // Checked again right before saving: another admin may have used
                // this email between the form check and this request.
                if ($message = StaffAccountRequest::emailTakenMessage($data['personal_email'])) {
                    throw ValidationException::withMessages(['personal_email' => $message]);
                }

                return $this->invitations->createStaffAccount($data);
            });
        } catch (UniqueConstraintViolationException) {
            // A unique index in the database refused it (two saves at the same moment).
            throw ValidationException::withMessages([
                'personal_email' => 'This email or mobile number was just registered to another account. Nothing was saved — check the details and try again.',
            ]);
        }

        // Outside the transaction: a mail/SMS problem must not undo the account.
        $delivery = $this->deliverInvitation($account);
        $name = $account->staffProfile()->value('full_name');

        AuditLog::record(
            'create',
            'accounts',
            $account->account_id,
            // audit_logs.description is varchar(255) — keep within it.
            Str::limit("Registered BJMP officer account for {$name} ({$data['role_name']}); setup link sent", 250),
            Module::CODE_USER_MANAGEMENT
        );

        return redirect()->route('admin.users.index')
            ->with('status', "Account created for {$name}. They must open the setup link to choose their own password. {$delivery}");
    }

    /**
     * PATCH admin/users/{id} — edit an officer's details (behind `reauth`:
     * the Warden re-enters their password first).
     *
     * How it works:
     *  1. Refuse if the Warden is trying to change their own role.
     *  2. Note where the setup link currently goes.
     *  3. In a transaction, update the account (role, sign-in email) and
     *     the staff profile (name, contact, etc.), creating the profile if
     *     an old account never had one.
     *  4. If the officer still has not set up and their address changed,
     *     send a fresh setup link to the new address.
     *  5. Audit log + redirect back with a message.
     */
    public function update(StaffAccountRequest $request, int $id): RedirectResponse
    {
        $data = $request->validated();
        // 404 if no account has this id.
        $account = Account::with('staffProfile')->findOrFail($id);

        // Step 1: an admin cannot change their own role (so nobody can
        // accidentally remove their own admin access).
        if ((int) $account->account_id === (int) auth()->id() && $data['role_name'] !== $account->role?->role_name) {
            return back()->withInput($request->except(['current_password', '_token']))
                ->withErrors(['role_name' => 'You cannot change your own role. Ask another administrator.']);
        }

        // A pending officer's link goes to the personal email, so a change to it (or to the sign-in email when there is no personal one) means the old link went astray.
        $oldRecipient = mb_strtolower($this->invitations->recipientFor($account));

        // Step 3: save everything together — if any part fails, nothing is saved.
        DB::transaction(function () use ($account, $data) {
            $role = Role::where('role_name', $data['role_name'])->firstOrFail();

            $accountChanges = ['role_id' => $role->role_id];

            // Changing the officer's email also changes the address they sign in with.
            // Left blank, or unchanged, the account keeps the sign-in email it has now
            // (older accounts may still have an @bjmp.gov.ph one; the username works too).
            $newEmail = $data['personal_email'] ?? null;
            if ($newEmail && mb_strtolower($newEmail) !== mb_strtolower((string) $account->staffProfile?->personal_email)) {
                $accountChanges['email'] = $newEmail;
            }

            $account->update($accountChanges);

            $profile = [
                'first_name' => $data['first_name'],
                'middle_name' => $data['middle_name'] ?? null,
                'last_name' => $data['last_name'],
                'suffix' => $data['suffix'] ?? null,
                'position' => $data['role_name'],
                'contact_number' => $data['contact_number'],
                // Left blank: keep whatever the account already has.
                'personal_email' => $data['personal_email'] ?? $account->staffProfile?->personal_email,
            ];

            // Update the existing profile, or create one (with a new
            // employee number) for an older account that has none.
            if ($account->staffProfile) {
                $account->staffProfile->update($profile);
            } else {
                StaffProfile::create($profile + [
                    'account_id' => $account->account_id,
                    'employee_number' => $this->invitations->nextEmployeeNumber(),
                ]);
            }
        });

        // Re-read the saved account so the name and email below are the new ones.
        $account->refresh()->load('staffProfile');
        $name = $account->staffProfile->full_name;
        $note = '';

        // The officer has not set up yet and their address changed: the old
        // link went to the wrong place, so send a fresh one to the new address.
        $recipientChanged = mb_strtolower($this->invitations->recipientFor($account)) !== $oldRecipient;

        if ($account->invitationState() !== null && $recipientChanged) {
            $note = ' ' . $this->deliverInvitation($account);
        }

        AuditLog::record(
            'update',
            'accounts',
            $account->account_id,
            Str::limit("Updated account details for {$name} (requested update; password re-confirmed)", 250),
            Module::CODE_USER_MANAGEMENT
        );

        return redirect()->route('admin.users.index')->with('status', "Updated {$name}'s account.{$note}");
    }

    /**
     * PATCH admin/users/{id}/toggle-status (behind `reauth`) — switch an
     * officer's account between active and inactive.
     *
     * How it works: find the staff account, refuse two cases (officer has
     * not set up yet; admin switching off their own account), then flip the
     * status inside a locked transaction. Deactivating also signs the
     * officer out of every device. Finally, write an audit log entry.
     */
    public function toggleStatus(int $id): RedirectResponse
    {
        // Staff accounts only. Visitors are switched on/off from Visitor
        // Management (Admin\VisitorController::setAccountStatus), which asks
        // for a reason and keeps verification separate.
        $account = Account::with('staffProfile')
            ->whereHas('role', fn ($q) => $q->whereIn('role_name', self::ROLE_NAMES))
            ->findOrFail($id);

        if ($account->invitationState() !== null) {
            return redirect()->route('admin.users.index')
                ->with('status', "{$account->displayName()} has not set up their account yet — resend the setup link instead.");
        }

        if ((int) $account->account_id === (int) auth()->id()) {
            return redirect()->route('admin.users.index')
                ->with('status', 'You cannot deactivate your own account.');
        }

        // Row lock: two admins toggling at once flip it once each, in turn,
        // and the sign-out below always matches the status that was saved.
        $account->status = DB::transaction(function () use ($account) {
            $locked = Account::whereKey($account->account_id)->lockForUpdate()->firstOrFail();
            $locked->status = $locked->status === 'active' ? 'inactive' : 'active';
            $locked->save();

            if ($locked->status !== 'active') {
                $locked->signOutEverywhere();
            }

            return $locked->status;
        });

        AuditLog::record(
            'update',
            'accounts',
            $account->account_id,
            Str::limit("Set {$account->displayName()}'s account to {$account->status} (password re-confirmed)", 250),
            Module::CODE_USER_MANAGEMENT
        );

        return redirect()->route('admin.users.index')->with('status', 'Account status updated.');
    }

    /** POST admin/users/{id}/resend-invite — a new link (the old one stops working). */
    public function resendInvite(int $id): RedirectResponse
    {
        $account = Account::with(['staffProfile', 'role'])->findOrFail($id);

        // invitationState() is null once the officer has finished setup —
        // then there is nothing to resend.
        if ($account->invitationState() === null) {
            return redirect()->route('admin.users.index')
                ->with('status', "{$account->displayName()} has already set up their account.");
        }

        $delivery = $this->deliverInvitation($account);

        AuditLog::record(
            'update',
            'accounts',
            $account->account_id,
            Str::limit("Re-sent the account setup link to {$account->displayName()}", 250),
            Module::CODE_USER_MANAGEMENT
        );

        return redirect()->route('admin.users.index')
            ->with('status', "New setup link for {$account->displayName()}. The previous link no longer works. {$delivery}");
    }

    /**
     * Sends the setup link (email/SMS). If the email could not really be delivered,
     * the link is flashed once to the Warden's next page as a fallback. The flash
     * is removed after that single request; the link is never stored in plain text.
     */
    private function deliverInvitation(Account $account): string
    {
        $result = $this->invitations->send($account);

        // When the email really went out, the Warden never needs to see the link.
        // Only when it did not (mail not connected, or the send failed) is it
        // shown once so it can be handed over in person.
        if (empty($result['email_delivered'])) {
            session()->flash('setup_link', [
                'name' => $account->displayName(),
                'url' => $result['url'],
                'hours' => $this->invitations->expireHours(),
            ]);
        }

        // A short sentence saying where the link was sent (for the status message).
        return StaffInvitationService::describe($result);
    }

    /**
     * Every staff account matching the search, as arrays ready for the table
     * and for the Edit form.
     *
     * How it works: only accounts with a staff role are loaded. The search
     * matches the sign-in email, username, or any staff profile field (name
     * parts, employee number, phone, personal email). Results are sorted by
     * last name, then first name, then by when the account was created.
     */
    private static function rows(?string $search): array
    {
        $like = $search !== null && $search !== '' ? Sanitizer::like($search) : null;

        return Account::query()
            ->with(['role', 'staffProfile'])
            ->whereHas('role', fn ($q) => $q->whereIn('role_name', self::ROLE_NAMES))
            ->when($like, function ($query) use ($like, $search) {
                $query->where(function ($q) use ($like, $search) {
                    $q->where('accounts.email', 'like', $like)
                        ->orWhere('accounts.username', 'like', $like)
                        ->orWhereHas('staffProfile', function ($p) use ($like, $search) {
                            $p->where('last_name', 'like', $like)
                                ->orWhere(fn ($n) => $n->whereNameMatches((string) $search))
                                ->orWhere('first_name', 'like', $like)
                                ->orWhere('middle_name', 'like', $like)
                                ->orWhere('full_name', 'like', $like)
                                ->orWhere('employee_number', 'like', $like)
                                ->orWhere('contact_number', 'like', $like)
                                ->orWhere('personal_email', 'like', $like);
                        });
                });
            })
            // Sorted by last name, then first name (staff without name parts last).
            ->orderBy(StaffProfile::select('last_name')->whereColumn('staff_profiles.account_id', 'accounts.account_id')->limit(1))
            ->orderBy(StaffProfile::select('first_name')->whereColumn('staff_profiles.account_id', 'accounts.account_id')->limit(1))
            ->orderBy('accounts.created_at')
            ->get()
            ->map(function ($account) {
                $profile = $account->staffProfile;
                $invite = $account->invitationState();

                // Old rows without name parts: a best guess for the Edit form to confirm.
                // e.g. "Juan Santos Dela Cruz" -> first "Juan", last "Cruz",
                // middle "Santos Dela" — the Warden corrects it when editing.
                $parts =['first' => $profile?->first_name, 'middle' => $profile?->middle_name, 'last' => $profile?->last_name];
                if ($profile && $parts['first'] === null && $parts['last'] === null) {
                    $words = preg_split('/\s+/', trim((string) $profile->full_name), -1, PREG_SPLIT_NO_EMPTY);
                    if (count($words) >= 2) {
                        $parts = ['first' => array_shift($words), 'last' => array_pop($words), 'middle' => $words ? implode(' ', $words) : null];
                    } else {
                        $parts['first'] = $words[0] ?? '';
                    }
                }

                return [
                    'id' => $account->account_id,
                    'employee_number' => $profile?->employee_number ?? '—',
                    'full_name' => $account->displayName(),
                    'list_name' => $profile?->listName() ?? $account->displayName(),
                    'first_name' => $parts['first'],
                    'middle_name' => $parts['middle'],
                    'last_name' => $parts['last'],
                    'suffix' => $profile?->suffix,
                    'contact_number' => $profile?->contact_number,
                    'photo' => $profile?->photoUrl(),
                    'personal_email' => $profile?->personal_email,
                    'role_name' => $account->role?->role_name ?? '—',
                    'email' => $account->email,
                    'username' => $account->username,
                    'status' => $account->status,
                    'invite' => $invite,
                    // The status chip: "invited" / "invite_expired" while setup
                    // is unfinished, otherwise the account's own status.
                    'display_status' =>$invite === 'pending' ? 'invited' : ($invite === 'expired' ? 'invite_expired' : $account->status),
                    // True for the signed-in admin's own row (hides "Disable Account"
                    // and locks the role dropdown on the Edit form).
                    'is_self' =>(int) $account->account_id === (int) auth()->id(),
                    'last_login_at' => $account->last_login_at?->format('Y-m-d H:i') ?? 'Never',
                ];
            })
            ->all();
    }
}

/*
|--------------------------------------------------------------------------
| NOTES — how the three admin changes were made (Dec 2026)
|--------------------------------------------------------------------------
| These notes sit here on request; the code itself is in the files below.
|
| 1. Visit Log: "Duration" (how long a visitor stayed in the facility)
|    Files: app/Http/Controllers/Admin/CheckinController.php
|           resources/views/admin/checkins/index.blade.php
|    - CheckinController::rows() adds a 'duration' value to every gate record.
|    - It is worked out by CheckinController::stayLabel(check_in_time,
|      check_out_time): the minutes between check-in and check-out, written
|      as "2 hrs 15 min", "1 hr", "45 min".
|    - Visitor still inside: the time so far, e.g. "1 hr 30 min so far".
|    - Exit not recorded (no check-out time): shows "—" (the stay is unknown).
|    - The table has a new "Duration" column, and the Export PDF has the
|      same column (other column widths were narrowed so the page still fits).
|
| 2. Dashboard: "Most Visited PDLs" is now a bar chart
|    Files: app/Http/Controllers/Admin/DashboardController.php
|           resources/views/admin/dashboard/index.blade.php
|    - The query keeps the top 5 visited PDLs (->take(5)), most visits first.
|    - The view draws a horizontal Chart.js bar chart (canvas
|      #mostVisitedChart): one bar per PDL, the visit count at the end of
|      each bar. Clicking a bar opens the PDL profile.
|    - The other visited PDLs are on the "View all" page (the card heading
|      links to admin.pdls.visits?order=most).
|
| 3. Dashboard: "Most Common Offenses" (top 5 offenses, with PDLs and dorms)
|    Same two files as #2.
|    - DashboardController builds $mostCaseOffenses from the legal records
|      of PDLs in custody (custody_status = active), cases of any status.
|      Records are grouped by offense: a listed offense by its code (label
|      from App\Support\Offenses), a typed-in one by its text (ignoring
|      case/spacing). Most cases first, top 5; ties A to Z.
|    - Each offense carries its PDLs: name, PDL number, dorm (from
|      pdl_profiles.cell_block, "No dorm assigned" if empty), and how many
|      of that offense's cases are theirs.
|    - The view draws a horizontal bar chart (canvas #mostCasesChart) under
|      "Peak Hours": one bar per offense, then the case count and the PDLs
|      as "NAME (Dorm X)" beside it ("+N more" when they don't fit).
|      Hovering lists every PDL with their dorm.
|
| Tests: tests/Feature/AdminDashboardChartsAndStayTest.php
|   (run: php artisan test --filter AdminDashboardChartsAndStayTest)
|--------------------------------------------------------------------------
*/
