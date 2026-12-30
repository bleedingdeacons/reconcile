<?php

declare(strict_types=1);

namespace Reconcile\Member;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Column Mapper
 *
 * Maps spreadsheet column headers to Member property keys.
 *
 * The spreadsheet headers are normalised (lowercased, trimmed, special chars removed)
 * and then matched against a known set of aliases for each property.
 *
 * Currently supported properties:
 *  - member_id  (optional – identifies member by post ID; if supplied, used to find the member)
 *  - anonymous_name
 *  - home_group  (string – resolved to post ID via GroupLookup)
 *  - personal_email
 *  - mobile_number
 *  - landline_number     (optional – see the note on REQUIRED below)
 *  - preferred_contact   (optional – "Mobile" or "Landline"; which number the
 *                          helpline rings. Ignored for a member with no landline,
 *                          where Unity settles it as Mobile regardless.)
 *  - is_gsr
 *  - intergroup_position  (string – resolved to post ID via PositionLookup)
 *  - intergroup_position_rotation  (conditionally required when intergroup_position has a value)
 *  - is_twelfth_stepper  (optional – truthy/falsy string; parsed like is_gsr)
 *  - area                (optional – free text, geographic area covered)
 *  - accepts             (optional – pipe-separated list of who the member accepts
 *                          calls from, e.g. "male|female|non-binary|all")
 */
class MemberColumnMapper
{
    /**
     * Canonical property name => list of accepted header aliases (all lowercase)
     *
     * @var array<string, string[]>
     */
    private const ALIASES = [
        'member_id' => [
            'member id',
            'member_id',
            'memberid',
        ],
        'anonymous_name' => [
            'anonymous name',
            'anonymous_name',
            'anonymousname',
        ],
        'home_group' => [
            'home group',
            'home_group',
            'homegroup',
        ],
        'personal_email' => [
            'personal email',
            'personal_email',
            'personalemail',
        ],
        'mobile_number' => [
            'mobile number',
            'mobile_number',
            'mobile',
        ],
        'landline_number' => [
            'landline number',
            'landline_number',
            'landline',
        ],
        'preferred_contact' => [
            'preferred contact',
            'preferred_contact',
            'preferredcontact',
        ],
        'is_gsr' => [
            'gsr',
            'is_gsr',
            'isgsr',
        ],
        'intergroup_position' => [
            'intergroup position',
            'intergroup_position',
        ],
        'intergroup_position_rotation' => [
            'intergroup position rotation',
            'intergroup_position_rotation',
        ],
        'is_twelfth_stepper' => [
            '12th stepper',
            '12th_stepper',
            'twelfth stepper',
            'twelfth_stepper',
        ],
        'area' => [
            'area',
        ],
        'accepts' => [
            'accepts',
        ],
    ];

    /**
     * Properties that are always required in every import.
     *
     * Note: intergroup_position_rotation is conditionally required (when
     * intergroup_position has a value) — that validation is handled by
     * the MemberImporter at row level.
     *
     * landline_number and preferred_contact are deliberately absent, and
     * must stay absent: adding either would reject every spreadsheet
     * written before they existed. They are optional columns, and a file
     * that omits them leaves both fields untouched on the members it
     * updates.
     *
     * is_twelfth_stepper, area and accepts are optional in the same way: a
     * file without one of those columns leaves that field untouched. With the
     * column there, a blank cell means No, or empty.
     *
     * @var string[]
     */
    private const REQUIRED = [
        'anonymous_name',
        'home_group',
        'personal_email',
        'mobile_number',
        'is_gsr',
        'intergroup_position',
    ];

    /**
     * Map column header indices to canonical property names.
     *
     * @param string[] $headers Raw header row from the spreadsheet
     * @return array<int, string> column-index => canonical property name
     */
    public function mapHeaders(array $headers): array
    {
        $mapping = [];

        foreach ($headers as $index => $rawHeader) {
            $normalised = $this->normalise((string) $rawHeader);

            foreach (self::ALIASES as $property => $aliases) {
                if (in_array($normalised, $aliases, true)) {
                    $mapping[$index] = $property;
                    break;
                }
            }
        }

        return $mapping;
    }

    /**
     * Validate that all required columns are present in the mapping.
     *
     * @param array<int, string> $mapping The mapping from mapHeaders()
     * @return string[] List of missing property names (empty if all present)
     */
    public function validateMapping(array $mapping): array
    {
        $mapped = array_values($mapping);
        $missing = [];

        foreach (self::REQUIRED as $property) {
            if (!in_array($property, $mapped, true)) {
                $missing[] = $property;
            }
        }

        return $missing;
    }

    /**
     * Get human-readable labels for property names (for error messages).
     *
     * @return array<string, string> property => label
     */
    public static function getPropertyLabels(): array
    {
        return [
            'member_id'                     => 'Member ID',
            'anonymous_name'                => 'Anonymous Name',
            'home_group'                    => 'Home Group',
            'personal_email'                => 'Personal Email',
            'mobile_number'                 => 'Mobile',
            'landline_number'               => 'Landline',
            'preferred_contact'             => 'Preferred Contact',
            'is_gsr'                        => 'GSR Status',
            'intergroup_position'           => 'Intergroup Position',
            'intergroup_position_rotation'  => 'Intergroup Position Rotation',
            'is_twelfth_stepper'            => '12th Stepper',
            'area'                          => 'Area',
            'accepts'                       => 'Accepts',
        ];
    }

    /**
     * Get all accepted header aliases (for displaying help text).
     *
     * @return array<string, string[]>
     */
    public static function getAcceptedHeaders(): array
    {
        return self::ALIASES;
    }

    /**
     * Normalise a header string for matching.
     */
    private function normalise(string $value): string
    {
        $value = mb_strtolower(trim($value));

        // Strip non-alphanumeric characters except spaces and underscores.
        // preg_replace() returns null on a PCRE failure; keep the lower-cased
        // value rather than collapsing a column name to '', which would
        // silently match nothing.
        return preg_replace('/[^a-z0-9 _]/', '', $value) ?? $value;
    }
}
