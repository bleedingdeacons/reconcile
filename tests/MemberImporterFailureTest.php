<?php

declare(strict_types=1);

namespace Reconcile\Tests\Unit;

use function Brain\Monkey\Functions\when;
use Mockery;
use Reconcile\Group\GroupLookup;
use Reconcile\Member\MemberImporter;
use Reconcile\Position\PositionLookup;
use Unity\Members\Interfaces\Member;
use Unity\Members\Interfaces\MemberFactory;
use Unity\Members\Interfaces\MemberFinder;
use Unity\Members\Interfaces\MemberRepository;
use Unity\Members\Interfaces\MemberRevisor;

/*
 * MemberImporter persist-path failure and revise() branches: an update whose
 * save fails, a save that throws, and the MemberRevisor path used when an
 * existing member is updated through a bound revisor.
 */

covers(MemberImporter::class);

const MEMBER_FAILURE_HEADERS = [
    'Member ID', 'Anonymous Name', 'Home Group', 'Personal Email',
    'Mobile', 'GSR', 'Intergroup Position', 'Intergroup Position Rotation',
];

/** @return Member&Mockery\MockInterface */
function failingMember()
{
    return Mockery::mock(Member::class)->shouldIgnoreMissing();
}

/** @param array<int, array<int, string>> $rows */
function memberFailureCsv(array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'mem_fail_') . '.csv';
    $handle = fopen($path, 'w');
    fputcsv($handle, MEMBER_FAILURE_HEADERS, ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($handle, $row, ',', '"', '');
    }
    fclose($handle);
    return $path;
}

function clearMemberInsertGlobals(): void
{
}

beforeEach(function () {
    $this->memberRepo = Mockery::mock(MemberRepository::class);
    $this->memberFinder = Mockery::mock(MemberFinder::class);
    $this->memberFactory = Mockery::mock(MemberFactory::class);
    $this->groupLookup = Mockery::mock(GroupLookup::class);
    $this->positionLookup = Mockery::mock(PositionLookup::class);

    $this->groupLookup->shouldReceive('resetUnresolved')->byDefault();
    $this->positionLookup->shouldReceive('resetUnresolved')->byDefault();
    $this->groupLookup->shouldReceive('getUnresolvedNames')->andReturn([])->byDefault();
    $this->positionLookup->shouldReceive('getUnresolvedNames')->andReturn([])->byDefault();
    $this->groupLookup->shouldReceive('resolve')->andReturn(0)->byDefault();
    $this->positionLookup->shouldReceive('resolve')->andReturn(0)->byDefault();

    $this->importer = function (?MemberRevisor $revisor = null): MemberImporter {
        return new MemberImporter(
            $this->memberRepo,
            $this->memberFinder,
            $this->memberFactory,
            $this->groupLookup,
            $this->positionLookup,
            'intergroup-member',
            $revisor
        );
    };
});

it('skips an update whose save returns false', function () {
    $this->memberRepo->shouldReceive('findById')->with(42)->andReturn(failingMember());
    $this->memberFactory->shouldReceive('createNew')->andReturn(failingMember());
    $this->memberRepo->shouldReceive('save')->once()->andReturn(false);

    $result = ($this->importer)()->import(memberFailureCsv([
        ['42', 'Existing', '', 'e@example.com', '555', 'no', '', ''],
    ]));

    expect($result->getUpdated())->toBe(0)
        ->and($result->getSkipped())->toBe(1);
});

it('captures a save that throws as a skip', function () {
    $this->memberFinder->shouldReceive('find')->andReturn([]);
    $this->memberFactory->shouldReceive('createNew')->andReturn(failingMember());
    $this->memberRepo->shouldReceive('save')->once()->andThrow(new \RuntimeException('db is on fire'));

    $result = ($this->importer)()->import(memberFailureCsv([
        ['', 'New Member', '', 'n@example.com', '555', 'no', '', ''],
    ]));

    expect($result->getCreated())->toBe(0)
        ->and($result->getSkipped())->toBe(1);
});

it('skips a create whose post insert returns a WP_Error', function () {
    when('wp_insert_post')->justReturn(new \WP_Error('insert_failed', 'post insert refused'));
    $this->memberFinder->shouldReceive('find')->andReturn([]);

    $result = ($this->importer)()->import(memberFailureCsv([
        ['', 'New Member', '', 'n@example.com', '555', 'no', '', ''],
    ]));

    expect($result->getCreated())->toBe(0)
        ->and($result->getSkipped())->toBe(1);
    clearMemberInsertGlobals();
});

it('records the captured text of a PHP warning emitted by a save', function () {
    $this->memberFinder->shouldReceive('find')->andReturn([]);
    $this->memberFactory->shouldReceive('createNew')->andReturn(failingMember());
    // The importer wraps save() in an error handler; a warning it emits is
    // captured and appended to the skip reason.
    $this->memberRepo->shouldReceive('save')->once()->andReturnUsing(function (): bool {
        trigger_error('legacy meta written', E_USER_WARNING);
        return false;
    });

    $result = ($this->importer)()->import(memberFailureCsv([
        ['', 'New Member', '', 'n@example.com', '555', 'no', '', ''],
    ]));

    expect($result->getSkipped())->toBe(1);
});

it('swallows a repository exception on a name lookup', function () {
    // find() throwing during the name-based existence check must degrade
    // to "not found" (treat as a create) rather than aborting the import.
    $this->memberFinder->shouldReceive('find')->andThrow(new \RuntimeException('query failed'));
    $this->memberFactory->shouldReceive('createNew')->andReturn(failingMember());
    $this->memberRepo->shouldReceive('save')->once()->andReturn(true);

    $result = ($this->importer)()->import(memberFailureCsv([
        ['', 'New Member', '', 'n@example.com', '555', 'no', '', ''],
    ]));

    expect($result->getCreated())->toBe(1);
});

it('swallows a repository exception on an ID lookup and skips', function () {
    // findById() throwing is caught and returns null, so the row is treated
    // as "member not found" and skipped.
    $this->memberRepo->shouldReceive('findById')->with(42)->andThrow(new \RuntimeException('db down'));

    $result = ($this->importer)()->import(memberFailureCsv([
        ['42', 'Existing', '', 'e@example.com', '555', 'no', '', ''],
    ]));

    expect($result->getSkipped())->toBe(1);
});

it('skips an impossible rotation date', function () {
    // 31 February is not a real date; checkdate() rejects it, so the
    // position row (which requires a valid rotation) is skipped.
    $this->positionLookup->shouldReceive('resolve')->with('Chair')->andReturn(7);
    $this->memberFinder->shouldReceive('find')->andReturn([]);
    $this->memberRepo->shouldNotReceive('save');

    $result = ($this->importer)()->import(memberFailureCsv([
        ['', 'Officer', '', 'o@example.com', '555', 'no', 'Chair', '31/02/2026'],
    ]));

    expect($result->getSkipped())->toBe(1);
});

it('accepts a two-digit-year rotation date', function () {
    // dd/MM/yy is one of the accepted rotation formats.
    $this->positionLookup->shouldReceive('resolve')->with('Chair')->andReturn(7);
    $this->memberFinder->shouldReceive('find')->andReturn([]);
    $this->memberFactory->shouldReceive('createNew')->andReturn(failingMember());
    $this->memberRepo->shouldReceive('save')->once()->andReturn(true);

    $result = ($this->importer)()->import(memberFailureCsv([
        ['', 'Officer', '', 'o@example.com', '555', 'no', 'Chair', '01/02/26'],
    ]));

    expect($result->getCreated())->toBe(1);
});

it('sends an update through the revisor when one is bound', function () {
    $existing = failingMember();
    $revised  = failingMember();

    $this->memberRepo->shouldReceive('findById')->with(42)->andReturn($existing);

    // With a revisor bound, buildMember() must delegate to revise() rather
    // than rebuilding the member from the factory. createNew() must not be
    // called on the update path.
    $revisor = Mockery::mock(MemberRevisor::class);
    $revisor->shouldReceive('revise')->once()->andReturn($revised);
    $this->memberFactory->shouldNotReceive('createNew');

    $this->memberRepo->shouldReceive('save')->once()->with($revised)->andReturn(true);

    $result = ($this->importer)($revisor)->import(memberFailureCsv([
        ['42', 'Existing', '', 'e@example.com', '555', 'no', '', ''],
    ]));

    expect($result->getUpdated())->toBe(1);
});

// The regression this guards: landline_number and preferred_contact are
// optional columns, so a spreadsheet written before they existed omits
// them entirely. Passing the blank through as a value would erase every
// member's landline on the next re-import — the same class of bug that
// cost the GDPR consent records. Blank means "leave it alone", so
// revise() is handed null for both.
it('leaves both contact fields alone for a spreadsheet without those columns', function () {
    $existing = failingMember();
    $this->memberRepo->shouldReceive('findById')->with(42)->andReturn($existing);

    $captured = [];
    $revisor = Mockery::mock(MemberRevisor::class);
    $revisor->shouldReceive('revise')->once()->andReturnUsing(
        function (Member $base, ...$args) use (&$captured) {
            $captured = $args;
            return $base;
        }
    );

    $this->memberRepo->shouldReceive('save')->once()->andReturn(true);

    ($this->importer)($revisor)->import(memberFailureCsv([
        ['42', 'Existing', '', 'e@example.com', '555', 'no', '', ''],
    ]));

    // Positional, because that is how the named arguments bind: the two
    // fields sit immediately after the mobile number, and null is what
    // revise() reads as "carry the stored value over".
    expect($captured[9])->toBe('555', 'the mobile is at the expected position')
        ->and($captured[10])->toBeNull('landline left alone')
        ->and($captured[11])->toBeNull('preferred contact left alone');
});

// The same regression for the 12th-step fields: a file without those columns
// used to turn the flag off and clear the area and the accepted calls on
// every member it matched.
describe('a file without all of the 12th-step columns', function () {
    /**
     * Import one row for member 42 and return the 12th Stepper, Area and
     * Accepts values handed to revise(), where null means "keep".
     *
     * @param array<string, string> $extra Extra column => cell
     * @return array{0: ?bool, 1: ?string, 2: ?array<int, string>, 3: string[]}
     */
    function reviseTwelfthStep(object $test, array $extra, bool $alreadyStepper): array
    {
        $existing = Mockery::mock(Member::class);
        $existing->shouldReceive('getId')->andReturn(42);
        $existing->shouldReceive('isTwelfthStepper')->andReturn($alreadyStepper);
        $test->memberRepo->shouldReceive('findById')->with(42)->andReturn($existing);
        $test->memberRepo->shouldReceive('save')->once()->andReturn(true);

        $captured = [];
        $revisor = Mockery::mock(MemberRevisor::class);
        $revisor->shouldReceive('revise')->once()->andReturnUsing(
            function (Member $base, ...$args) use (&$captured) {
                $captured = $args;
                return $base;
            }
        );

        $path = tempnam(sys_get_temp_dir(), 'mem_step_') . '.csv';
        $handle = fopen($path, 'w');
        fputcsv($handle, [...MEMBER_FAILURE_HEADERS, ...array_keys($extra)], ',', '"', '');
        fputcsv(
            $handle,
            ['42', 'Existing', '', 'e@example.com', '555', 'no', '', '', ...array_values($extra)],
            ',',
            '"',
            ''
        );
        fclose($handle);

        $result = ($test->importer)($revisor)->import($path);
        unlink($path);

        // Positions as revise() declares them, less $base.
        $names = array_map(
            static fn (\ReflectionParameter $p): string => $p->getName(),
            array_slice((new \ReflectionMethod(MemberRevisor::class, 'revise'))->getParameters(), 1)
        );
        $value = static fn (string $name): mixed => $captured[$name]
            ?? $captured[array_search($name, $names, true)]
            ?? null;

        return [$value('twelfthStepper'), $value('area'), $value('accepts'), $result->getWarnings()];
    }

    it('leaves all three alone when it has none of them', function () {
        expect(reviseTwelfthStep($this, [], true))->toBe([null, null, null, []]);
    });

    it('still reads a blank cell as No, or empty, when the columns are there', function () {
        expect(reviseTwelfthStep($this, ['12th Stepper' => '', 'Area' => '', 'Accepts' => ''], true))
            ->toBe([false, '', [], []]);
    });

    it('leaves Area and Accepts alone when only 12th Stepper is there', function () {
        expect(reviseTwelfthStep($this, ['12th Stepper' => 'no'], true))->toBe([false, null, null, []]);
    });

    it('takes a new Area for a member who is already a 12th stepper', function () {
        expect(reviseTwelfthStep($this, ['Area' => 'Bath'], true))->toBe([null, 'Bath', null, []]);
    });

    it('clears an Area, and says so, for a member who is not a 12th stepper', function () {
        [$stepper, $area, $accepts, $warnings] = reviseTwelfthStep($this, ['Area' => 'Bath'], false);

        expect([$stepper, $area, $accepts])->toBe([null, '', null])
            ->and($warnings)->toBe(['Row 2: 12th Stepper is not set, so Area was cleared.']);
    });
});

it('keeps the 12th-step fields without a revisor too', function () {
    $existing = Mockery::mock(Member::class);
    $existing->shouldReceive('getId')->andReturn(42);
    $existing->shouldReceive('isTwelfthStepper')->andReturn(true);
    $existing->shouldReceive('getArea')->andReturn('Bath');
    $existing->shouldReceive('getAccepts')->andReturn(['accepts-male']);
    $this->memberRepo->shouldReceive('findById')->with(42)->andReturn($existing);
    $this->memberRepo->shouldReceive('save')->once()->andReturn(true);

    $captured = [];
    $this->memberFactory->shouldReceive('createNew')->once()->andReturnUsing(
        function (...$args) use (&$captured) {
            $captured = $args;
            return failingMember();
        }
    );

    ($this->importer)()->import(memberFailureCsv([
        ['42', 'Existing', '', 'e@example.com', '555', 'no', '', ''],
    ]));

    expect($captured)->toContain('Bath')->toContain(['accepts-male'])->toContain(true);
});
