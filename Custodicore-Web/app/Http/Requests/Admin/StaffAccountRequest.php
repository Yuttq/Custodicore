<?php

namespace App\Http\Requests\Admin;

use App\Models\StaffProfile;
use App\Support\Sanitizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Register Officer (POST admin/users) and Edit Officer (PATCH admin/users/{id}).
 *
 * Input is cleaned first (Sanitizer), then validated. Duplicates are refused
 * at three levels so one real person cannot end up with two accounts: the
 * email, the mobile number, and the exact same name.
 *
 * There is no separate "official email" any more: `personal_email` is the
 * officer's own email. It is where the setup link is sent AND the address they
 * sign in with (UserController copies it to accounts.email). They can also sign
 * in with the unique username they choose on the setup page.
 */
class StaffAccountRequest extends FormRequest
{
    /** The only roles an officer account can be given. */
    public const ROLE_NAMES = ['System Administrator/Warden', 'Record Officer', 'Front Desk Officer'];

    /**
     * How a FormRequest works in Laravel: before the controller method runs,
     * Laravel calls authorize(), then prepareForValidation(), then checks
     * rules(). If any rule fails, the user is sent back to the form with the
     * error messages from messages() and the controller never runs.
     */
    public function authorize(): bool
    {
        return true; // 'auth' + 'role:System Administrator/Warden' already guard the route group
    }

    /**
     * Runs before the rules: replaces each raw input with a cleaned version
     * (tidy name capitalisation/spacing, lower-case trimmed email, etc.) so
     * the rules check — and the controller saves — the cleaned values.
     */
    protected function prepareForValidation(): void
    {
        $this->merge([
            'last_name' => Sanitizer::name($this->input('last_name')),
            'first_name' => Sanitizer::name($this->input('first_name')),
            'middle_name' => Sanitizer::name($this->input('middle_name')),
            'suffix' => Sanitizer::suffix($this->input('suffix')),
            'role_name' => Sanitizer::text($this->input('role_name')),
            'personal_email' => Sanitizer::email($this->input('personal_email')),
            'contact_number' => self::cleanMobile($this->input('contact_number')),
        ]);
    }

    /**
     * Sanitizer::mobile() keeps only the digits, so "09171234567abc" would pass.
     * A number typed with letters or other symbols is left as typed instead, so
     * the mobile-number rule rejects it. Spaces, dashes, dots, brackets and a
     * leading + are still fine (e.g. "+63 (917) 123-4567").
     */
    private static function cleanMobile($value): ?string
    {
        if (is_string($value) && preg_match('/[^0-9\s+\-().]/u', $value)) {
            return trim($value);
        }

        return Sanitizer::mobile($value);
    }

    /**
     * The validation rules. When editing, the URL has an {id}: we look up
     * that account and its staff profile so the "must be unique" rules skip
     * the officer's own current values. When registering, both are null.
     */
    public function rules(): array
    {
        $accountId = $this->route('id') ? (int) $this->route('id') : null;
        $staffId = $accountId ? StaffProfile::where('account_id', $accountId)->value('staff_id') : null;

        return [
            'last_name' => [
                'required', 'string', 'min:2', 'max:100', 'regex:' . Sanitizer::NAME_REGEX,
                // Same first + middle + last + suffix = same person.
                function (string $attribute, $value, \Closure $fail) use ($staffId) {
                    $lower = fn ($v) => mb_strtolower((string) $v);

                    $exists = StaffProfile::query()
                        ->whereRaw('LOWER(first_name) = ?', [$lower($this->input('first_name'))])
                        ->whereRaw('LOWER(last_name) = ?', [$lower($value)])
                        ->whereRaw("LOWER(COALESCE(middle_name, '')) = ?", [$lower($this->input('middle_name'))])
                        ->whereRaw("LOWER(COALESCE(suffix, '')) = ?", [$lower($this->input('suffix'))])
                        ->when($staffId, fn ($q) => $q->where('staff_id', '!=', $staffId))
                        ->exists();

                    if ($exists) {
                        $fail('A staff member with this exact name already exists. If it is a different person, add a middle name or suffix.');
                    }
                },
            ],
            'first_name' => ['required', 'string', 'min:2', 'max:100', 'regex:' . Sanitizer::NAME_REGEX],
            'middle_name' => ['nullable', 'string', 'max:100', 'regex:' . Sanitizer::NAME_REGEX],
            'suffix' => ['nullable', Rule::in(Sanitizer::SUFFIXES)],
            'role_name' => ['required', Rule::in(self::ROLE_NAMES)],
            'contact_number' => [
                'required', 'regex:' . Sanitizer::MOBILE_REGEX,
                Rule::unique('staff_profiles', 'contact_number')->ignore($staffId, 'staff_id'),
            ],
            // The officer's own email (e.g. Gmail): the setup link goes here and it is
            // also their sign-in email. Required for a new officer; optional when
            // editing an older account (blank = keep what the account has now).
            // Must not already be anybody's sign-in email or staff personal email.
            'personal_email' => [
                $this->isMethod('post') ? 'required' : 'nullable',
                'email:rfc', 'max:100',
                Rule::unique('staff_profiles', 'personal_email')->ignore($staffId, 'staff_id'),
                Rule::unique('accounts', 'email')->ignore($accountId, 'account_id'),
                // Also catches the same address saved with different capitals or
                // stray spaces, whatever the database collation does.
                function (string $attribute, $value, \Closure $fail) use ($accountId) {
                    if ($value !== null && $value !== '' && ($message = self::emailTakenMessage((string) $value, $accountId))) {
                        $fail($message);
                    }
                },
            ],
        ];
    }

    /**
     * Why $email cannot be used for a staff account, or null when it is free.
     * Compared case- and space-insensitively against every account's sign-in
     * email (staff AND visitors share the accounts table) and every officer's
     * personal email. $ignoreAccountId = the account being edited.
     * Also used by UserController::checkEmail() for the live check in the form.
     */
    public static function emailTakenMessage(string $email, ?int $ignoreAccountId = null): ?string
    {
        $email = mb_strtolower(trim($email));
        if ($email === '') {
            return null;
        }

        // Check 1: is it any account's sign-in email? The message differs
        // for visitors vs. staff so the Warden knows who already has it.
        $account =\App\Models\Account::query()
            ->with('role')
            ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
            ->when($ignoreAccountId, fn ($q) => $q->where('account_id', '!=', $ignoreAccountId))
            ->first();

        if ($account) {
            return $account->isVisitor()
                ? 'This email is already registered to a visitor account. Use a different email for the officer.'
                : 'This email is already registered to another staff account ('.$account->displayName().'). Use a different email.';
        }

        // Check 2: is it another officer's personal email?
        $profile = StaffProfile::query()
            ->whereRaw('LOWER(TRIM(personal_email)) = ?', [$email])
            ->when($ignoreAccountId, fn ($q) => $q->where('account_id', '!=', $ignoreAccountId))
            ->first();

        if ($profile) {
            return 'This email is already used by another staff member ('.$profile->full_name.'). Use a different email.';
        }

        return null;
    }

    /** Friendlier error messages for specific rule failures ("field.rule" => text). */
    public function messages(): array
    {
        return [
            'last_name.regex' => 'The last name may only contain letters, spaces, dots, apostrophes and hyphens.',
            'first_name.regex' => 'The first name may only contain letters, spaces, dots, apostrophes and hyphens.',
            'middle_name.regex' => 'The middle name may only contain letters, spaces, dots, apostrophes and hyphens.',
            'suffix.in' => 'Choose a suffix from the list (Jr., Sr., II, III, IV, V) or leave it blank.',
            'personal_email.required' => 'Enter the officer\'s email — the setup link is sent there and they sign in with it.',
            'personal_email.email' => 'Enter a valid email address, e.g. juan.delacruz@gmail.com.',
            'personal_email.unique' => 'This email is already used by another account. Use a different email.',
            'contact_number.regex' => 'Enter a valid Philippine mobile number, e.g. 0917 123 4567.',
            'contact_number.unique' => 'This mobile number already belongs to another staff member.',
        ];
    }

    /** Field names as they appear inside Laravel's default messages ("The mobile number field is required."). */
    public function attributes(): array
    {
        return ['contact_number' => 'mobile number', 'role_name' => 'role', 'personal_email' => 'email'];
    }
}
