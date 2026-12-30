<?php

declare(strict_types=1);

namespace Reconcile\Member;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Reconcile\Core\OperationResult;
use Reconcile\Core\SpreadsheetReader;
use Reconcile\Group\GroupLookup;
use Reconcile\Position\PositionLookup;
use RuntimeException;
use Unity\Core\Page;
use Unity\Members\Interfaces\Member;
use Unity\Members\Interfaces\MemberFactory;
use Unity\Members\Interfaces\MemberFinder;
use Unity\Members\Interfaces\MemberRepository;
use Unity\Members\Interfaces\MemberRevisor;
use Unity\Members\MemberQuery;
use Unity\Members\PreferredContact;

/**
 * Member Importer
 *
 * Orchestrates the import of member data from a spreadsheet file:
 *  1. Reads the file (CSV or XLSX)
 *  2. Maps column headers to Member properties
 *  3. Resolves Home Group name strings to post IDs via GroupLookup
 *  4. Resolves Intergroup Position name strings to post IDs via PositionLookup
 *  5. Parses and validates Position Rotation dates (accepted: yyyy/MM/dd, dd/MM/yyyy, dd/MM/yy)
 *  6. Parses GSR status from common truthy/falsy strings
 *  7. Resolves the target member:
 *     - If Member ID is provided, looks up by ID directly
 *     - If Member ID is not provided (no column or empty), falls back to anonymous name lookup
 *  8. Creates or updates members through the Unity MemberRepository
 *
 * Rows that cannot be imported are skipped with a "Skipped – [reason]" warning.
 *
 * Returns an OperationResult with counts and any warnings/errors.
 */
class MemberImporter
{
    /**
     * Values recognised as boolean true when parsing the GSR Status column.
     */
    private const TRUTHY_VALUES = ['yes', 'y', 'true', '1'];

    /**
     * Accepted date formats for Position Rotation, shown in help text.
     *
     * Separators /, - and . are all accepted for each format.
     */
    private const ACCEPTED_DATE_FORMATS = [
        'yyyy/MM/dd',
        'dd/MM/yyyy',
        'dd/MM/yy',
    ];

    private ?MemberRepository $memberRepository;
    private ?MemberFactory $memberFactory;
    private ?MemberRevisor $memberRevisor;
    private GroupLookup $groupLookup;
    private PositionLookup $positionLookup;
    private MemberColumnMapper $columnMapper;
    private SpreadsheetReader $reader;

    public function __construct(
        ?MemberRepository $memberRepository,
        private readonly ?MemberFinder $memberFinder,
        ?MemberFactory $memberFactory,
        GroupLookup $groupLookup,
        PositionLookup $positionLookup,
        private readonly string $memberPostType,
        ?MemberRevisor $memberRevisor = null
    ) {
        $this->memberRepository = $memberRepository;
        $this->memberFactory = $memberFactory;
        $this->memberRevisor = $memberRevisor;
        $this->groupLookup = $groupLookup;
        $this->positionLookup = $positionLookup;
        $this->columnMapper = new MemberColumnMapper();
        $this->reader = new SpreadsheetReader();
    }

    /**
     * The Unity MemberRepository, proven non-null.
     *
     * import() rejects a null repository before any of the private helpers
     * below can run, but PHPStan cannot carry that narrowing across a method
     * boundary. This states the invariant in one place rather than repeating
     * the entry guard in every helper; the throw is unreachable by
     * construction.
     */
    private function memberRepository(): MemberRepository
    {
        if ($this->memberRepository === null) {
            throw new RuntimeException('Unity MemberRepository is not available. Is Unity fully configured?');
        }

        return $this->memberRepository;
    }

    /**
     * The Unity MemberFactory, proven non-null. See memberRepository().
     */
    private function memberFactory(): MemberFactory
    {
        if ($this->memberFactory === null) {
            throw new RuntimeException('Unity MemberFactory is not available. Is Unity fully configured?');
        }

        return $this->memberFactory;
    }

    /**
     * Run the import from a file path.
     *
     * @param string $filePath Absolute path to the uploaded spreadsheet
     * @param bool $dryRun If true, validate only – do not persist anything
     * @return OperationResult
     */
    public function import(string $filePath, bool $dryRun = false): OperationResult
    {
        $result = new OperationResult();

        if ($this->memberRepository === null) {
            $result->addError('Unity MemberRepository is not available. Is Unity fully configured?');
            return $result;
        }

        // Without it no name could be looked up, and every row that gives only a
        // name would be imported as somebody new.
        if ($this->memberFinder === null) {
            $result->addError('Unity MemberFinder is not available. Please update Unity and TSML for Unity.');
            return $result;
        }

        if ($this->memberFactory === null) {
            $result->addError('Unity MemberFactory is not available. Is Unity fully configured?');
            return $result;
        }

        // 1. Read spreadsheet
        try {
            $data = $this->reader->read($filePath);
        } catch (RuntimeException $e) {
            $result->addError($e->getMessage());
            return $result;
        }

        $headers = $data['headers'];
        $rows = $data['rows'];

        // 2. Map columns
        $mapping = $this->columnMapper->mapHeaders($headers);
        $missing = $this->columnMapper->validateMapping($mapping);

        if (!empty($missing)) {
            $labels = MemberColumnMapper::getPropertyLabels();
            $missingLabels = array_map(fn($p) => $labels[$p] ?? $p, $missing);
            $result->addError(
                'Missing required columns: ' . implode(', ', $missingLabels) . '. '
                . 'Please ensure your spreadsheet has headers matching: '
                . implode(', ', array_map(fn($p) => $labels[$p] ?? $p, array_keys($labels))) . '.'
            );
            return $result;
        }

        $result->setTotalRows(count($rows));

        // 3. Reset lookups for fresh reporting
        $this->groupLookup->resetUnresolved();
        $this->positionLookup->resetUnresolved();

        // 4. Process each row
        foreach ($rows as $rowIndex => $row) {
            $lineNumber = $rowIndex + 2; // +1 for 0-index, +1 for header row

            try {
                $rowData = $this->extractRowData($row, $mapping);

                // Validate: anonymous name is required
                if (empty($rowData['anonymous_name'])) {
                    $result->skipRow($lineNumber, 'Anonymous Name is empty.', $this->buildRowDetails($rowData));
                    continue;
                }

                // Resolve home group string to post ID
                $homeGroupId = $this->groupLookup->resolve($rowData['home_group']);

                if (!empty($rowData['home_group']) && $homeGroupId === 0) {
                    $result->addWarning(
                        "Row {$lineNumber}: Home Group \"{$rowData['home_group']}\" "
                        . "could not be matched to an existing group. Set to 0."
                    );
                }

                // Resolve intergroup position string to post ID
                $intergroupPositionId = $this->positionLookup->resolve($rowData['intergroup_position']);

                if (!empty($rowData['intergroup_position']) && $intergroupPositionId === 0) {
                    $result->addWarning(
                        "Row {$lineNumber}: Intergroup Position \"{$rowData['intergroup_position']}\" "
                        . "could not be matched to an existing position. Set to 0."
                    );
                }

                // Parse and validate position rotation date
                $rawRotation = trim($rowData['intergroup_position_rotation']);
                $positionRotation = '';

                if ($rawRotation !== '') {
                    $parsed = $this->parseDate($rawRotation);
                    if ($parsed === null) {
                        $result->skipRow(
                            $lineNumber,
                            "Intergroup Position Rotation \"{$rawRotation}\" is not a recognised date format. "
                            . "Accepted formats: " . implode(', ', self::ACCEPTED_DATE_FORMATS) . ".",
                            $this->buildRowDetails($rowData, $homeGroupId, $intergroupPositionId)
                        );
                        continue;
                    }
                    $positionRotation = $parsed;
                } elseif (!empty($rowData['intergroup_position'])) {
                    $result->skipRow(
                        $lineNumber,
                        "Intergroup Position is set to \"{$rowData['intergroup_position']}\" "
                        . "but Intergroup Position Rotation is empty.",
                        $this->buildRowDetails($rowData, $homeGroupId, $intergroupPositionId)
                    );
                    continue;
                }

                // Parse GSR boolean
                $isGSR = $this->parseBool($rowData['is_gsr']);

                // Parse 12th-stepper fields. The Accepts column maps human
                // labels (Male/Female/Non-Binary/All) to ACF stored values;
                // unknown labels reject the row to avoid silently dropping
                // intent that the spreadsheet author clearly meant something by.
                //
                // Each is null when the file has no such column, which leaves an
                // existing member's value as it is. A blank cell in a column the
                // file does have still means No, or empty.
                $isTwelfthStepper = in_array('is_twelfth_stepper', $mapping, true)
                    ? $this->parseBool($rowData['is_twelfth_stepper'])
                    : null;
                $unknownAccepts = [];
                $accepts = in_array('accepts', $mapping, true)
                    ? $this->parseAcceptsList($rowData['accepts'], $unknownAccepts)
                    : null;
                $area = in_array('area', $mapping, true) ? trim($rowData['area']) : null;

                if (!empty($unknownAccepts)) {
                    $allowed = implode(', ', self::getAcceptedAcceptsLabels());
                    $unknownList = implode(', ', array_map(fn($v) => "\"{$v}\"", $unknownAccepts));
                    $result->skipRow(
                        $lineNumber,
                        "Accepts contains unrecognised value(s) {$unknownList}. "
                        . "Allowed labels (pipe-separated): {$allowed}.",
                        $this->buildRowDetails($rowData, $homeGroupId, $intergroupPositionId)
                    );
                    continue;
                }

                // Resolve the target member:
                // If Member ID is provided, use it to find the member directly.
                // If not provided, fall back to anonymous name lookup.
                $rawMemberId = trim($rowData['member_id']);
                $existingMember = null;

                if ($rawMemberId !== '') {
                    // Member ID was supplied — use it to find the member
                    if (!ctype_digit($rawMemberId)) {
                        $result->skipRow(
                            $lineNumber,
                            "Member ID \"{$rawMemberId}\" is not a valid numeric ID.",
                            $this->buildRowDetails($rowData, $homeGroupId, $intergroupPositionId)
                        );
                        continue;
                    }

                    $memberIdValue = (int) $rawMemberId;
                    $existingMember = $this->findExistingMemberById($memberIdValue);

                    if ($existingMember === null) {
                        $result->skipRow(
                            $lineNumber,
                            "Member ID {$memberIdValue} does not match an existing member.",
                            $this->buildRowDetails($rowData, $homeGroupId, $intergroupPositionId)
                        );
                        continue;
                    }
                } else {
                    // No Member ID supplied — fall back to anonymous name lookup
                    $existingMember = $this->findExistingMember($rowData['anonymous_name']);
                }

                // ACF makes member-area and member-accepts conditional on
                // is-twelfth-stepper == 1. If the spreadsheet has values for
                // those fields but the member is not a 12th stepper, we clear
                // them (so they don't sit as orphan data) and warn the operator
                // so they can correct the source if needed. Without a 12th
                // Stepper column, what the member already is decides it.
                $hasArea = $area !== null && $area !== '';
                $hasAccepts = $accepts !== null && $accepts !== [];
                if (
                    ($hasArea || $hasAccepts)
                    && !($isTwelfthStepper ?? $existingMember?->isTwelfthStepper() ?? false)
                ) {
                    $cleared = [];
                    if ($hasArea) {
                        $cleared[] = 'Area';
                        $area = '';
                    }
                    if ($hasAccepts) {
                        $cleared[] = 'Accepts';
                        $accepts = [];
                    }
                    $result->addWarning(
                        "Row {$lineNumber}: 12th Stepper is not set, so "
                        . implode(' and ', $cleared) . " "
                        . (count($cleared) === 1 ? 'was' : 'were')
                        . ' cleared.'
                    );
                }

                // Full context for persistence failures
                $fullDetails = $this->buildRowDetails(
                    $rowData,
                    $homeGroupId,
                    $intergroupPositionId,
                    $positionRotation,
                    $isGSR,
                    $existingMember ? $existingMember->getId() : null,
                    $isTwelfthStepper,
                    $area,
                    $accepts
                );

                if ($dryRun) {
                    if ($existingMember) {
                        $result->incrementUpdated();
                    } else {
                        $result->incrementCreated();
                    }
                    continue;
                }

                // Persist. The Member object is built only on the paths that
                // actually save it — never in a dry run (which reports counts
                // without touching the factory) and never on the create path
                // below, which rebuilds it around the freshly inserted post ID.
                if ($existingMember) {
                    $member = $this->buildMember(
                        $existingMember->getId(),
                        $rowData,
                        $homeGroupId,
                        $intergroupPositionId,
                        $positionRotation,
                        $isGSR,
                        $isTwelfthStepper,
                        $area,
                        $accepts,
                        $existingMember
                    );

                    $saveError = '';
                    $saved = $this->saveMember($member, $saveError);
                    if ($saved) {
                        $result->incrementUpdated();
                    } else {
                        $reason = "Failed to update member \"{$rowData['anonymous_name']}\".";
                        if ($saveError !== '') {
                            $reason .= " MemberRepository->save() error: {$saveError}";
                        } else {
                            $reason .= " MemberRepository->save() returned false with no error message.";
                        }
                        $fullDetails['Existing Member ID'] = (string) $existingMember->getId();
                        $result->skipRow($lineNumber, $reason, $fullDetails);
                    }
                } else {
                    $wpError = '';
                    $postId = $this->createMemberPost($rowData['anonymous_name'], $wpError);

                    if ($postId === 0) {
                        $reason = "Failed to create WordPress post for \"{$rowData['anonymous_name']}\".";
                        if ($wpError !== '') {
                            $reason .= " wp_insert_post error: {$wpError}";
                        }
                        $result->skipRow($lineNumber, $reason, $fullDetails);
                        continue;
                    }

                    $member = $this->buildMember(
                        $postId,
                        $rowData,
                        $homeGroupId,
                        $intergroupPositionId,
                        $positionRotation,
                        $isGSR,
                        $isTwelfthStepper,
                        $area,
                        $accepts
                    );

                    $saveError = '';
                    $saved = $this->saveMember($member, $saveError);

                    if ($saved) {
                        $result->incrementCreated();
                    } else {
                        $fullDetails['Post ID'] = (string) $postId;
                        $reason = "Post created (#{$postId}) but fields failed to save"
                            . " for \"{$rowData['anonymous_name']}\".";
                        if ($saveError !== '') {
                            $reason .= " MemberRepository->save() error: {$saveError}";
                        } else {
                            $reason .= " MemberRepository->save() returned false with no error message.";
                        }
                        $result->skipRow($lineNumber, $reason, $fullDetails);
                    }
                }
            } catch (\Exception $e) {
                $result->skipRow(
                    $lineNumber,
                    $e->getMessage(),
                    isset($rowData) ? $this->buildRowDetails($rowData) : []
                );
            }
        }

        // Append unresolved group warnings
        $unresolvedGroups = $this->groupLookup->getUnresolvedNames();
        if (!empty($unresolvedGroups)) {
            $result->addWarning(
                'The following Home Group names could not be matched to existing groups: '
                . implode(', ', array_map(fn($n) => "\"{$n}\"", $unresolvedGroups))
            );
        }

        // Append unresolved position warnings
        $unresolvedPositions = $this->positionLookup->getUnresolvedNames();
        if (!empty($unresolvedPositions)) {
            $result->addWarning(
                'The following Intergroup Position names could not be matched to existing positions: '
                . implode(', ', array_map(fn($n) => "\"{$n}\"", $unresolvedPositions))
            );
        }

        $imported = $result->getCreated() + $result->getUpdated();
        if ($imported > 0 && !$dryRun) {
            /** @see \Scrutiny\Audit\AuditTracker::onMemberImport() */
            do_action('unity/member_import', $imported, 'Name, Email, Mobile');
        }

        return $result;
    }

    /**
     * Extract a keyed array of property values from a raw row using the column mapping.
     *
     * @param string[] $row
     * @param array<int, string> $mapping
     * @return array<string, string>
     */
    private function extractRowData(array $row, array $mapping): array
    {
        $data = [
            'member_id'                     => '',
            'anonymous_name'                => '',
            'home_group'                    => '',
            'personal_email'                => '',
            'mobile_number'                 => '',
            'landline_number'               => '',
            'preferred_contact'             => '',
            'is_gsr'                        => '',
            'intergroup_position'           => '',
            'intergroup_position_rotation'  => '',
            'is_twelfth_stepper'            => '',
            'area'                          => '',
            'accepts'                       => '',
        ];

        foreach ($mapping as $colIndex => $property) {
            $data[$property] = $row[$colIndex] ?? '';
        }

        return $data;
    }

    /**
     * Get the list of string values recognised as boolean true.
     *
     * @return string[]
     */
    public static function getTruthyValues(): array
    {
        return self::TRUTHY_VALUES;
    }

    /**
     * Build a details array for a skipped row showing raw CSV values and resolved data.
     *
     * @param array<string, string> $rowData Raw extracted row data
     * @param int|null $homeGroupId Resolved home group post ID (null if not yet resolved)
     * @param int|null $intergroupPositionId Resolved position post ID (null if not yet resolved)
     * @param string|null $positionRotation Parsed rotation date (null if not yet parsed)
     * @param bool|null $isGSR Parsed GSR boolean (null if not yet parsed)
     * @param int|null $existingMemberId Existing member post ID if updating (null if not checked yet)
     * @param bool|null $isTwelfthStepper Parsed 12th-stepper boolean (null if not yet parsed, or not in the file)
     * @param string|null $area Parsed area (null if not yet parsed, or not in the file; post-clear-on-false)
     * @param array<int, string>|null $accepts Parsed accepts (null if not yet parsed, or not in the file;
     *                                         post-clear-on-false)
     * @return array<string, string>
     */
    private function buildRowDetails(
        array $rowData,
        ?int $homeGroupId = null,
        ?int $intergroupPositionId = null,
        ?string $positionRotation = null,
        ?bool $isGSR = null,
        ?int $existingMemberId = null,
        ?bool $isTwelfthStepper = null,
        ?string $area = null,
        ?array $accepts = null
    ): array {
        $labels = MemberColumnMapper::getPropertyLabels();
        $details = [];

        // Raw CSV values
        foreach ($rowData as $property => $value) {
            $label = $labels[$property] ?? $property;
            $details[$label] = $value !== '' ? $value : '(empty)';
        }

        // Resolved values (only include when available)
        if ($homeGroupId !== null) {
            $details['Home Group → Post ID'] = $homeGroupId === 0 && !empty($rowData['home_group'])
                ? '0 (not matched)'
                : (string) $homeGroupId;
        }

        if ($intergroupPositionId !== null) {
            $details['Intergroup Position → Post ID'] = $intergroupPositionId === 0 && !empty($rowData['intergroup_position'])
                ? '0 (not matched)'
                : (string) $intergroupPositionId;
        }

        if ($positionRotation !== null) {
            $details['Rotation → Parsed'] = $positionRotation !== '' ? $positionRotation : '(empty)';
        }

        if ($isGSR !== null) {
            $details['GSR → Parsed'] = $isGSR ? 'true' : 'false';
        }

        if ($isTwelfthStepper !== null) {
            $details['12th Stepper → Parsed'] = $isTwelfthStepper ? 'true' : 'false';
        }

        if ($area !== null) {
            $details['Area → Parsed'] = $area !== '' ? $area : '(empty)';
        }

        if ($accepts !== null) {
            $details['Accepts → Parsed'] = !empty($accepts) ? implode(', ', $accepts) : '(empty)';
        }

        if ($existingMemberId !== null) {
            $details['Existing Member ID'] = (string) $existingMemberId;
        }

        return $details;
    }

    /**
     * Parse a string value as a boolean.
     *
     * Accepts common truthy values defined in TRUTHY_VALUES.
     * Everything else (including empty string) is false.
     */
    private function parseBool(string $value): bool
    {
        $normalised = mb_strtolower(trim($value));

        return in_array($normalised, self::TRUTHY_VALUES, true);
    }

    /**
     * Parse the "Preferred Contact" column.
     *
     * Null for a blank cell — the column is optional, so blank means "leave
     * it alone" rather than "set to Mobile". Matching is case-insensitive
     * because a spreadsheet author writing "landline" is plainly asking for
     * the same thing as "Landline"; anything else unrecognised is also null,
     * so a typo leaves the stored preference alone rather than silently
     * moving the member onto their mobile.
     *
     * Unity has the final say either way: a member with no landline is
     * Mobile whatever this column says.
     */
    private static function parsePreferredContact(string $value): ?PreferredContact
    {
        $normalised = mb_strtolower(trim($value));

        return match ($normalised) {
            'mobile' => PreferredContact::Mobile,
            'landline' => PreferredContact::Landline,
            default => null,
        };
    }

    /**
     * Allowed labels (case-insensitive) for the "Accepts" column, mapped to
     * the ACF checkbox stored values.
     *
     * Backed by the ACF field `member-accepts` (key field_6a01f2aff213e), whose
     * stored choices are: accepts-male, accepts-female, accepts-non-binary.
     *
     * Spreadsheet authors write the human-readable label; the importer
     * translates to the stored value before persistence. The pseudo-label
     * "All" is a shorthand that expands to every concrete value — it is not
     * itself a stored ACF value (see ACCEPTS_ALL_EXPANSION).
     *
     * @var array<string, string>
     */
    private const ACCEPTS_LABEL_TO_VALUE = [
        'male'       => 'accepts-male',
        'female'     => 'accepts-female',
        'non-binary' => 'accepts-non-binary',
    ];

    /**
     * The values that the "All" shorthand expands to.
     *
     * Kept in a deterministic order so that round-trip exports are stable.
     *
     * @var array<int, string>
     */
    private const ACCEPTS_ALL_EXPANSION = [
        'accepts-male',
        'accepts-female',
        'accepts-non-binary',
    ];

    /**
     * Parse a pipe-separated list of "Accepts" labels into ACF stored values.
     *
     * Splits on the pipe character, trims and lowercases each entry, filters
     * out empties, and translates each label to its ACF stored value. Unknown
     * tokens are reported back via the $unknownLabels reference parameter so
     * the caller can decide whether to reject the row.
     *
     * The pseudo-label "All" expands to every concrete value. Combining "All"
     * with other labels is allowed and de-duplicated (e.g. "All|Female" is
     * equivalent to "All").
     *
     * Examples (success):
     *   "Male|Female"   → ['accepts-male', 'accepts-female']
     *   "All"           → ['accepts-male', 'accepts-female', 'accepts-non-binary']
     *   "All|Female"    → ['accepts-male', 'accepts-female', 'accepts-non-binary']
     *   "Non-Binary"    → ['accepts-non-binary']
     *   ""              → []
     *
     * @param string $value Raw cell value.
     * @param string[] $unknownLabels Populated by reference with any labels that
     *                                did not match the allow-list (preserved in
     *                                the order they appeared).
     * @return array<int, string> ACF stored values for matched labels.
     */
    private function parseAcceptsList(string $value, array &$unknownLabels = []): array
    {
        $unknownLabels = [];
        $value = trim($value);

        if ($value === '') {
            return [];
        }

        $values = [];

        foreach (explode('|', $value) as $part) {
            $normalised = mb_strtolower(trim($part));
            if ($normalised === '') {
                continue;
            }

            if ($normalised === 'all') {
                foreach (self::ACCEPTS_ALL_EXPANSION as $expanded) {
                    $values[] = $expanded;
                }
                continue;
            }

            if (isset(self::ACCEPTS_LABEL_TO_VALUE[$normalised])) {
                $values[] = self::ACCEPTS_LABEL_TO_VALUE[$normalised];
            } else {
                $unknownLabels[] = trim($part);
            }
        }

        // De-duplicate while preserving order: "All|Female" → All-expansion only.
        return array_values(array_unique($values));
    }

    /**
     * Get the list of allowed labels for the Accepts column (for help text).
     *
     * @return string[]
     */
    public static function getAcceptedAcceptsLabels(): array
    {
        return ['Male', 'Female', 'Non-Binary', 'All'];
    }

    /**
     * Parse a date string into ISO format (Y-m-d).
     *
     * Accepted formats (with /, - or . separators):
     *  - yyyy/MM/dd  (e.g. 2025/01/15, 2025-01-15, 2025.01.15)
     *  - dd/MM/yyyy  (e.g. 15/01/2025)
     *  - dd/MM/yy    (e.g. 15/01/25)
     *
     * @return string|null ISO date string (Y-m-d), or null if unrecognised
     */
    private function parseDate(string $value): ?string
    {
        $value = trim($value);

        if ($value === '') {
            return null;
        }

        // Normalise separators to /
        $normalised = str_replace(['-', '.'], '/', $value);

        $parts = explode('/', $normalised);
        if (count($parts) !== 3) {
            return null;
        }

        [$a, $b, $c] = $parts;

        // All segments must be numeric
        if (!ctype_digit($a) || !ctype_digit($b) || !ctype_digit($c)) {
            return null;
        }

        $year = 0;
        $month = 0;
        $day = 0;

        if (strlen($a) === 4) {
            // yyyy/MM/dd
            $year  = (int) $a;
            $month = (int) $b;
            $day   = (int) $c;
        } elseif (strlen($c) === 4) {
            // dd/MM/yyyy
            $day   = (int) $a;
            $month = (int) $b;
            $year  = (int) $c;
        } elseif (strlen($c) === 2 && strlen($a) <= 2) {
            // dd/MM/yy
            $day   = (int) $a;
            $month = (int) $b;
            $year  = 2000 + (int) $c;
        } else {
            return null;
        }

        // Validate the date is real
        if (!checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /**
     * Get the accepted date format labels (for admin help text).
     *
     * @return string[]
     */
    public static function getAcceptedDateFormats(): array
    {
        return self::ACCEPTED_DATE_FORMATS;
    }

    /**
     * Try to find an existing member by anonymous name.
     */
    private function findExistingMember(string $anonymousName): ?Member
    {
        if ($this->memberFinder === null) {
            return null;
        }

        try {
            $members = $this->memberFinder->find(
                new MemberQuery(anonymousName: $anonymousName, page: new Page(1, 1))
            );

            return $members[0] ?? null;
        } catch (\Exception $e) {
            \Reconcile\Plugin::logError('Reconcile: Error finding member by name: ' . $e->getMessage(), ['exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return null;
        }
    }

    /**
     * Try to find an existing member by its post ID.
     */
    private function findExistingMemberById(int $memberId): ?Member
    {
        if ($this->memberRepository === null) {
            return null;
        }

        try {
            return $this->memberRepository->findById($memberId);
        } catch (\Exception $e) {
            \Reconcile\Plugin::logError('Reconcile: Error finding member by ID: ' . $e->getMessage(), ['exception' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
            return null;
        }
    }

    /**
     * Build a Member object with the imported data, preserving any existing
     * fields that are not part of this import.
     *
     * @param int $id Post ID (0 for new members)
     * @param array<string, string> $rowData
     * @param int $homeGroupId Resolved home group post ID
     * @param int $intergroupPositionId Resolved intergroup position post ID
     * @param string $positionRotation Position rotation value from spreadsheet
     * @param bool $isGSR Parsed GSR status
     * @param bool|null $isTwelfthStepper Parsed 12th-stepper status (null if the file has no such column)
     * @param string|null $area Geographic area covered (already cleared if not a 12th-stepper;
     *                          null if the file has no such column)
     * @param array<int, string>|null $accepts ACF stored values for accepted call groups
     *                                         (already cleared if not a 12th-stepper;
     *                                         null if the file has no such column)
     * @param Member|null $existing Existing member for field preservation
     */
    private function buildMember(
        int $id,
        array $rowData,
        int $homeGroupId,
        int $intergroupPositionId,
        string $positionRotation,
        bool $isGSR,
        ?bool $isTwelfthStepper,
        ?string $area,
        ?array $accepts,
        ?Member $existing = null
    ): Member {
        // Updating an existing member: name only the fields this import
        // supplies. Everything else — the telephone-responder flag, the GDPR
        // consent record, the profile fields — is carried over by revise().
        // They used to be listed here one by one, and the ones that were
        // missed were silently erased on every re-import.
        if ($existing !== null && $this->memberRevisor !== null) {
            return $this->memberRevisor->revise(
                $existing,
                anonymousName: $rowData['anonymous_name'],
                intergroupPosition: $intergroupPositionId,
                // Blank in the spreadsheet means "leave it alone", which is
                // exactly what null means to revise().
                intergroupPositionRotation: $positionRotation !== '' ? $positionRotation : null,
                homeGroup: $homeGroupId,
                isGSR: $isGSR,
                personalEmail: $rowData['personal_email'],
                mobileNumber: $rowData['mobile_number'],
                // Blank means "leave it alone", as it does for the rotation
                // date above. These two columns are optional, so a blank is
                // far more often a spreadsheet that never had the column than
                // an intent to erase — and the mobile can afford the opposite
                // reading only because its column is required.
                landlineNumber: $rowData['landline_number'] !== ''
                    ? $rowData['landline_number']
                    : null,
                preferredContact: self::parsePreferredContact($rowData['preferred_contact']),
                // Null when the file has no such column: leave it alone.
                twelfthStepper: $isTwelfthStepper,
                area: $area,
                accepts: $accepts
            );
        }

        // Creating a member: there is no prior state, so createNew()'s
        // defaults are the correct starting values for everything the import
        // does not supply. $existing is set here only when no revisor is bound,
        // and then the columns the file lacks still keep their values.
        return $this->memberFactory()->createNew(
            id: $id,
            anonymousName: $rowData['anonymous_name'],
            intergroupPosition: $intergroupPositionId,
            intergroupPositionRotation: $positionRotation,
            homeGroup: $homeGroupId,
            isGSR: $isGSR,
            personalEmail: $rowData['personal_email'],
            mobileNumber: $rowData['mobile_number'],
            landlineNumber: $rowData['landline_number'],
            // A blank column leaves this at Mobile, which is also what Unity
            // would settle on for a member with no landline.
            preferredContact: self::parsePreferredContact($rowData['preferred_contact'])
                ?? PreferredContact::Mobile,
            twelfthStepper: $isTwelfthStepper ?? $existing?->isTwelfthStepper() ?? false,
            area: $area ?? $existing?->getArea() ?? '',
            accepts: $accepts ?? $existing?->getAccepts() ?? []
        );
    }

    /**
     * Save a member via the repository, capturing any PHP errors or exceptions.
     *
     * Temporarily installs an error handler to capture warning/notice text
     * for diagnostic reporting in the import result. The handler does NOT
     * suppress the error (returns false) so that other handlers in the
     * chain — including Sentinel's global logger — still see it.
     *
     * @param Member $member The member to save
     * @param string $errorMessage Populated with the error/exception message on failure
     * @return bool Whether the save succeeded
     */
    private function saveMember(Member $member, string &$errorMessage = ''): bool
    {
        $capturedErrors = [];

        // Temporarily capture PHP warnings/notices that the repository might trigger.
        // Returns false so the error continues to propagate to the previous handler
        // (Sentinel, Xdebug, PHP default) rather than being silently swallowed.
        set_error_handler(function (int $errno, string $errstr) use (&$capturedErrors): bool {
            $capturedErrors[] = $errstr;
            return false;
        });

        try {
            $saved = $this->memberRepository()->save($member);
        } catch (\Throwable $e) {
            $errorMessage = $e->getMessage();
            return false;
        } finally {
            restore_error_handler();
        }

        if (!$saved && !empty($capturedErrors)) {
            $errorMessage = implode('; ', $capturedErrors);
        }

        return $saved;
    }

    /**
     * Create a WordPress post for a new member.
     *
     * @param string $title The post title (anonymous name)
     * @param string $errorMessage Populated with the error message if creation fails
     * @return int The new post ID, or 0 on failure
     */
    private function createMemberPost(string $title, string &$errorMessage = ''): int
    {
        $postId = wp_insert_post([
            'post_type'   => $this->memberPostType,
            'post_status' => 'publish',
            'post_title'  => $title,
        ], true);

        if (is_wp_error($postId)) {
            $errorMessage = $postId->get_error_message();
            \Reconcile\Plugin::logError('Reconcile: wp_insert_post failed – ' . $errorMessage);
            return 0;
        }

        return (int) $postId;
    }
}
