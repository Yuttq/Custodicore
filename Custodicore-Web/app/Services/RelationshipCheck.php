<?php

namespace App\Services;

use App\Models\Pdl;
use App\Models\VisitorPdlRelationship;
use App\Models\VisitorProfile;

/**
 * "Compare with records" for the Record Officer: the visitor's and the PDL's
 * details side by side, and what the relationship documents should show for
 * the chosen relationship type, filled in with their real names and
 * birthdays. Officers compare the uploaded files against this instead of
 * from memory.
 *
 * It also raises warnings the records alone can prove, e.g. a "parent" who
 * is younger than the PDL. A warning never blocks Approve: the officer
 * decides. The system still cannot tell whether a document is genuine.
 */
class RelationshipCheck
{
    /** A parent this much older than the child, at least, for the dates to fit. */
    public const MIN_PARENT_AGE_GAP = 12;

    /**
     * @return array{
     *   visitor: array<string, string|null>,
     *   pdl: array<string, string|null>|null,
     *   type: string|null,
     *   typeLabel: string|null,
     *   checks: list<string>,
     *   warnings: list<string>,
     *   matches: list<string>
     * }
     */
    public static function for(VisitorProfile $visitor, ?Pdl $pdl, ?string $type, ?bool $childrenTogether = null): array
    {
        $type = isset(RelationshipRequirements::RELATIONSHIP_RULES[$type]) ? $type : null;
        [$familyWarnings, $matches] = $pdl && $type ? self::familyRecord($visitor, $pdl, $type) : [[], []];

        return [
            // Last, First Middle Suffix, as names are listed across the app.
            'visitor' => self::person($visitor->listName(), $visitor->date_of_birth, $visitor->gender),
            'pdl' => $pdl ? self::person($pdl->listName(), $pdl->date_of_birth, $pdl->gender) + [
                'alias' => $pdl->alias ?: null,
                'number' => $pdl->pdl_number,
                'birthplace' => $pdl->place_of_birth ?: null,
                // Family names as PDL names are listed: Last, First Middle Suffix.
                'father' => $pdl->familyListName('father'),
                'mother' => $pdl->familyListName('mother'),
                'civil' => $pdl->civilStatusLabel()
                    ? $pdl->civilStatusLabel() . ($pdl->familyListName('spouse') ? ' (' . $pdl->familyListName('spouse') . ')' : '')
                    : null,
            ] : null,
            'type' => $type,
            'typeLabel' => $type ? VisitorPdlRelationship::TYPE_LABELS[$type] : null,
            'checks' => $pdl && $type ? self::checks($visitor, $pdl, $type, $childrenTogether) : [],
            'warnings' => $pdl && $type ? [...self::warnings($visitor, $pdl, $type), ...$familyWarnings] : [],
            // What the PDL's own family record confirms about the claim.
            'matches' => $matches,
        ];
    }

    /**
     * The claim checked against the PDL's family background (when recorded):
     * a parent against the recorded father / mother, a spouse against the
     * recorded spouse and civil status, a live-in partner against a recorded
     * marriage.
     *
     * @return array{0: list<string>, 1: list<string>} [warnings, matches]
     */
    private static function familyRecord(VisitorProfile $visitor, Pdl $pdl, string $type): array
    {
        $warnings = [];
        $matches = [];
        $visitorName = (string) $visitor->full_name;
        // Matching uses the full names; messages show family names Last, First.
        $shown = fn (string $prefix) => $pdl->familyListName($prefix);

        if ($type === 'parent') {
            // Which recorded parent the visitor would be.
            $candidates = match ($visitor->gender) {
                'female' => ['mother' => $pdl->mother_maiden_name],
                'male' => ['father' => $pdl->father_name],
                default => ['mother' => $pdl->mother_maiden_name, 'father' => $pdl->father_name],
            };
            $candidates = array_filter($candidates);

            if ($candidates) {
                $best = null;
                foreach ($candidates as $role => $recorded) {
                    $how = self::nameMatch($recorded, $visitorName);
                    if ($best === null || self::rank($how) > self::rank($best[1])) {
                        $best = [$role, $how, $recorded];
                    }
                }
                [$role, $how] = $best;
                $recorded = $shown($role);
                if ($how === 'match') {
                    $matches[] = "The PDL's record lists \"{$recorded}\" as the {$role}, which matches the visitor's name.";
                } elseif ($how === 'partial') {
                    $warnings[] = "The PDL's record lists \"{$recorded}\" as the {$role}. The visitor's name \"{$visitorName}\" only partly matches. Check the birth certificate.";
                } else {
                    $warnings[] = "The PDL's record lists \"{$recorded}\" as the {$role}, not \"{$visitorName}\". Check the birth certificate closely.";
                }
            }
        }

        if ($type === 'spouse') {
            if ($pdl->civil_status && ! in_array($pdl->civil_status, ['married', 'separated'], true)) {
                $warnings[] = 'The PDL is recorded as ' . strtolower($pdl->civilStatusLabel()) . ', not married. Check the marriage certificate and its date.';
            }
            if ($pdl->spouse_name) {
                $how = self::nameMatch($pdl->spouse_name, $visitorName);
                $spouse = $shown('spouse');
                if ($how === 'match') {
                    $matches[] = "The PDL's record lists \"{$spouse}\" as the spouse, which matches the visitor's name.";
                } else {
                    $warnings[] = "The PDL's record lists \"{$spouse}\" as the spouse, not \"{$visitorName}\". Check the marriage certificate.";
                }
            }
        }

        if ($type === 'live_in_partner' && $pdl->civil_status === 'married') {
            $warnings[] = 'The PDL is recorded as married' . ($pdl->spouse_name ? ' to "' . $shown('spouse') . '"' : '')
                . '. A live-in partner needs the PDL\'s CENOMAR to show no marriage. Check it carefully.';
        }

        return [$warnings, $matches];
    }

    /**
     * How well a recorded name fits the visitor's name: 'match' (same first
     * name and at least one other name in common), 'partial' (some name in
     * common) or 'none'. Initials and suffixes are ignored. A married woman
     * usually carries her maiden surname as her middle name, so a mother's
     * maiden name still matches her married name.
     */
    public static function nameMatch(string $recorded, string $visitor): string
    {
        $r = self::nameWords($recorded);
        $v = self::nameWords($visitor);
        if (! $r || ! $v) {
            return 'none';
        }

        $common = array_intersect($r, $v);
        if ($common && in_array($r[0], $v, true) && (count($common) >= 2 || count($r) === 1)) {
            return 'match';
        }

        return $common ? 'partial' : 'none';
    }

    private static function rank(string $how): int
    {
        return ['none' => 0, 'partial' => 1, 'match' => 2][$how];
    }

    /** Lower-case name words, without initials, suffixes or accents. */
    private static function nameWords(string $name): array
    {
        $ascii = \Illuminate\Support\Str::ascii(mb_strtolower($name));
        $words = preg_split('/[^a-z]+/', $ascii, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($words, fn ($w) => strlen($w) > 1 && ! in_array($w, ['jr', 'sr', 'ii', 'iii', 'iv'], true)));
    }

    public static function forRelationship(VisitorPdlRelationship $relationship): array
    {
        $relationship->loadMissing(['visitor', 'pdl']);

        return self::for($relationship->visitor, $relationship->pdl, $relationship->relationship_type, $relationship->has_children_together);
    }

    private static function person(?string $name, $birth, ?string $gender): array
    {
        return [
            'name' => $name,
            'birth' => $birth?->format('M j, Y'),
            'age' => $birth ? (string) $birth->age : null,
            'sex' => in_array($gender, ['male', 'female'], true) ? ucfirst($gender) : null,
        ];
    }

    /** What the documents should show, with the real names and birthdays filled in. */
    private static function checks(VisitorProfile $visitor, Pdl $pdl, string $type, ?bool $childrenTogether): array
    {
        $v = '"' . $visitor->full_name . '"';
        $p = '"' . $pdl->full_name . '"';
        $vBorn = $visitor->date_of_birth ? ', born ' . $visitor->date_of_birth->format('M j, Y') : '';
        $pBorn = $pdl->date_of_birth ? ', born ' . $pdl->date_of_birth->format('M j, Y') : '';
        $vAs = self::parentWord($visitor->gender);
        $pAs = self::parentWord($pdl->gender);
        $isMinor = $visitor->date_of_birth && $visitor->date_of_birth->age < RelationshipRequirements::ADULT_AGE;

        $checks = match ($type) {
            'spouse' => [
                "Marriage certificate names {$v} and {$p} as the two spouses.",
            ],
            'live_in_partner' => array_merge([
                "Visitor's CENOMAR is for {$v}{$vBorn}, and shows no marriage on record.",
                "PDL's CENOMAR is for {$p}{$pBorn}, and shows no marriage on record.",
            ], $childrenTogether ? [
                "Child's birth certificate lists both {$v} and {$p} as the parents.",
            ] : []),
            'parent' => [
                "PDL's birth certificate is for {$p}{$pBorn}.",
                "It lists {$v} as the {$vAs}. A mother may appear under her maiden name.",
            ],
            'child' => [
                "Visitor's birth certificate is for {$v}{$vBorn}.",
                "It lists {$p} as the {$pAs}. A mother may appear under her maiden name.",
            ],
            'sibling' => [
                "Visitor's birth certificate is for {$v}{$vBorn}.",
                "PDL's birth certificate is for {$p}{$pBorn}.",
                self::sharedParentsLine($pdl),
            ],
            'legal_guardian' => [
                "The authorization names {$v} as the legal guardian of {$p}.",
            ],
            'extended_relative' => [
                "The facility's authorization names {$v} and allows visits to {$p}.",
            ],
            'legal_counsel' => [
                "The IBP ID is in the name of {$v}.",
                "The notice of appearance or authorization names {$p} as the client.",
            ],
            default => [],
        };

        if ($isMinor && $type !== 'child' && $type !== 'sibling') {
            $checks[] = "Visitor's birth certificate is for {$v}{$vBorn} (a minor's proof of identity).";
        }
        if (! $isMinor) {
            $checks[] = "The name on the valid ID matches {$v}.";
        }
        $checks[] = 'PSA documents are on PSA security paper, with no signs of editing.';

        return $checks;
    }

    /** Problems the records alone can prove. Shown as warnings; Approve is not blocked. */
    private static function warnings(VisitorProfile $visitor, Pdl $pdl, string $type): array
    {
        $vBirth = $visitor->date_of_birth;
        $pBirth = $pdl->date_of_birth;
        if (! $vBirth || ! $pBirth) {
            return [];
        }

        // Whole years; > 0: the visitor is older. (Carbon 3 returns a fraction.)
        $gap = (int) $vBirth->diffInYears($pBirth, false);
        $warnings = [];

        if ($type === 'parent' && $gap < self::MIN_PARENT_AGE_GAP) {
            $warnings[] = $gap <= 0
                ? 'The visitor is not older than the PDL, so they cannot be the PDL\'s parent. Check both birthdays.'
                : "The visitor is only {$gap} years older than the PDL. Check both birthdays before approving as parent.";
        }

        if ($type === 'child' && -$gap < self::MIN_PARENT_AGE_GAP) {
            $older = -$gap;
            $warnings[] = $older <= 0
                ? 'The PDL is not older than the visitor, so the visitor cannot be the PDL\'s child. Check both birthdays.'
                : "The PDL is only {$older} years older than the visitor. Check both birthdays before approving as child.";
        }

        return $warnings;
    }

    private static function sharedParentsLine(Pdl $pdl): string
    {
        $parents = array_filter([
            $pdl->father_name ? 'father "' . $pdl->familyListName('father') . '"' : null,
            $pdl->mother_maiden_name ? 'mother "' . $pdl->familyListName('mother') . '"' : null,
        ]);

        return $parents
            ? 'Both certificates list at least one of the PDL\'s recorded parents: ' . implode(' and ', $parents) . '.'
            : 'Both certificates list at least one of the same parents.';
    }

    private static function parentWord(?string $gender): string
    {
        return match ($gender) {
            'female' => 'mother',
            'male' => 'father',
            default => 'mother or father',
        };
    }
}
