<?php

declare(strict_types=1);

namespace Reconcile\Tests\Unit;

use Unity\Contacts\Interfaces\Contact;
use function Brain\Monkey\Functions\when;
use Mockery;
use BleedingDeacons\WpMocks\WpState;
use Reconcile\Group\GroupImporter;
use Unity\Contacts\Interfaces\ContactFactory;
use Unity\Groups\Interfaces\Group;
use Unity\Groups\Interfaces\GroupFactory;
use Unity\Groups\Interfaces\GroupRepository;
use Unity\Meetings\Interfaces\Meeting;
use Unity\Testing\Doubles\InMemoryGroupContactWriter;

/*
 * Row-level and dependency tests for GroupImporter (the changing-event
 * behaviour is covered separately in GroupImporterChangingEventTest).
 */

covers(GroupImporter::class);

const GROUP_ROWS_HEADERS = [
    'Group ID', 'Group Name', 'Group Email',
    'Contact 1 Name', 'Contact 1 Email', 'Contact 1 Phone',
];

/**
 * @param array<int, array<int, string>> $rows
 */
function groupRowsCsv(array $headers, array $rows): string
{
    $path = tempnam(sys_get_temp_dir(), 'grp_import_') . '.csv';
    $handle = fopen($path, 'w');
    fputcsv($handle, $headers, ',', '"', '');
    foreach ($rows as $row) {
        fputcsv($handle, $row, ',', '"', '');
    }
    fclose($handle);
    return $path;
}

/**
 * @param Contact[] $contacts
 * @param Meeting[] $meetings
 * @return Group&Mockery\MockInterface
 */
function importedGroup(int $id = 5, array $contacts = [], array $meetings = [])
{
    $g = Mockery::mock(Group::class);
    $g->allows(['getContacts' => $contacts, 'getMeetings' => $meetings]);
    $g->shouldReceive('getId')->andReturn($id);
    $g->shouldReceive('getTitle')->andReturn('Tuesday Group');
    $g->shouldReceive('isValid')->andReturn(true);
    return $g;
}

beforeEach(function () {
    $this->repo = Mockery::mock(GroupRepository::class);
    $this->factory = Mockery::mock(GroupFactory::class);
    $this->contactFactory = Mockery::mock(ContactFactory::class);
    $this->contactFactory->shouldReceive('create')->andReturnUsing(
        static function (string $name, string $email, string $phone): Contact {
            $contact = Mockery::mock(Contact::class);
            $contact->allows(['getName' => $name, 'getEmail' => $email, 'getPhone' => $phone]);
            return $contact;
        }
    );
    $this->contactWriter = new InMemoryGroupContactWriter();
    $this->repo->shouldReceive('findAll')->andReturn([])->byDefault();

    $this->importer = function (): GroupImporter {
        return new GroupImporter($this->repo, $this->factory, $this->contactFactory, $this->contactWriter, 'tsml_group');
    };
});

it('reports a null repository as an error', function () {
    $result = (new GroupImporter(null, $this->factory, $this->contactFactory, $this->contactWriter, 'tsml_group'))
        ->import(groupRowsCsv(GROUP_ROWS_HEADERS, []));
    expect($result->hasErrors())->toBeTrue();
});

it('reports a null factory as an error', function () {
    $result = (new GroupImporter($this->repo, null, $this->contactFactory, $this->contactWriter, 'tsml_group'))
        ->import(groupRowsCsv(GROUP_ROWS_HEADERS, []));
    expect($result->hasErrors())->toBeTrue();
});

it('stops when nothing can write contacts, on a dry run too', function (bool $dryRun) {
    $this->contactWriter = null;

    $result = ($this->importer)()->import('unread.csv', $dryRun);

    expect($result->getErrors())
        ->toBe(['Unity GroupContactWriter is not available. Please update Unity and TSML for Unity.']);
})->with(['for real' => [false], 'dry run' => [true]]);

it('replaces the email and contacts of the group it updates', function () {
    $this->repo->shouldReceive('findById')->with(5)->andReturn(importedGroup(5));

    $result = ($this->importer)()->import(groupRowsCsv(
        ['Group ID', 'Group Email', 'Contact 1 Name', 'Contact 2 Name', 'Contact 2 Phone', 'Contact 3 Email'],
        [['5', 'g@example.com', '', 'Sam', '555', 'kim@example.com']]
    ));

    // The first is empty, so the other two move up.
    expect($result->getUpdated())->toBe(1)
        ->and($this->contactWriter->emails)->toBe([5 => 'g@example.com'])
        ->and(array_map(
            static fn (Contact $contact): array => [$contact->getName(), $contact->getEmail(), $contact->getPhone()],
            $this->contactWriter->contacts[5]
        ))->toBe([['Sam', '', '555'], ['', 'kim@example.com', '']]);
});

it('reports a missing email column as an error', function () {
    // Group ID present but no Group Email column.
    $result = ($this->importer)()->import(groupRowsCsv(['Group ID'], [['5']]));
    expect($result->hasErrors())->toBeTrue();
});

it('reports missing identifier columns as an error', function () {
    // Email present, but neither Group ID nor Group Name.
    $result = ($this->importer)()->import(groupRowsCsv(['Group Email'], [['a@b.com']]));
    expect($result->hasErrors())->toBeTrue();
});

it('skips a row with an empty ID and name', function () {
    $result = ($this->importer)()->import(
        groupRowsCsv(GROUP_ROWS_HEADERS, [['', '', 'e@example.com', '', '', '']])
    );
    expect($result->getSkipped())->toBe(1);
});

it('skips a non-numeric ID', function () {
    $result = ($this->importer)()->import(
        groupRowsCsv(GROUP_ROWS_HEADERS, [['abc', 'Tuesday', 'e@example.com', '', '', '']])
    );
    expect($result->getSkipped())->toBe(1);
});

it('skips an ID that does not exist', function () {
    $this->repo->shouldReceive('findById')->with(99)->andReturn(null);

    $result = ($this->importer)()->import(
        groupRowsCsv(GROUP_ROWS_HEADERS, [['99', 'Tuesday', 'e@example.com', '', '', '']])
    );
    expect($result->getSkipped())->toBe(1);
});

it('skips a name resolving to an unloadable group', function () {
    // The lookup resolves "Tuesday" to id 5, but findById(5) returns null,
    // so the row is skipped rather than silently created.
    $match = Mockery::mock(Group::class);
    $match->shouldReceive('getId')->andReturn(5);
    $match->shouldReceive('getTitle')->andReturn('Tuesday');
    $this->repo->shouldReceive('findAll')->andReturn([$match]);
    $this->repo->shouldReceive('findById')->with(5)->andReturn(null);

    $result = ($this->importer)()->import(
        groupRowsCsv(GROUP_ROWS_HEADERS, [['', 'Tuesday', 'e@example.com', '', '', '']])
    );

    expect($result->getSkipped())->toBe(1);
});

it('counts an existing group as an update on a dry run', function () {
    $this->repo->shouldReceive('findById')->with(5)->andReturn(importedGroup(5));

    $result = ($this->importer)()->import(
        groupRowsCsv(GROUP_ROWS_HEADERS, [['5', 'Tuesday', 'e@example.com', '', '', '']]),
        true
    );

    expect($result->getUpdated())->toBe(1);
});

it('counts an unresolved name as a create on a dry run', function () {
    $result = ($this->importer)()->import(
        groupRowsCsv(GROUP_ROWS_HEADERS, [['', 'Brand New', 'e@example.com', '', '', '']]),
        true
    );

    expect($result->getCreated())->toBe(1);
});

it('creates a new group with contacts', function () {
    // A named group that does not resolve is created via wp_insert_post,
    // exercising contact building and the meta-field writes.
    WpState::$nextPostId = 88;

    $this->contactFactory->shouldReceive('create')
        ->andReturnUsing(function ($name, $email, $phone) {
            $c = Mockery::mock(Contact::class);
            $c->shouldReceive('getName')->andReturn($name);
            $c->shouldReceive('getEmail')->andReturn($email);
            $c->shouldReceive('getPhone')->andReturn($phone);
            return $c;
        });

    $result = ($this->importer)()->import(
        groupRowsCsv(GROUP_ROWS_HEADERS, [
            ['', 'Brand New', 'e@example.com', 'Alice', 'alice@example.com', '0700'],
        ])
    );

    expect($result->getCreated())->toBe(1)
        ->and($result->getSkipped())->toBe(0)
        // The only post type tsml-for-unity reads groups from.
        ->and(array_column(WpState::$insertedPosts, 'post_type'))->toBe(['tsml_group']);
});

it('skips a create whose post insert fails', function () {
    when('wp_insert_post')->justReturn(0);
    $this->contactFactory->shouldReceive('create')->andReturnUsing(
        fn () => Mockery::mock(Contact::class)->shouldIgnoreMissing()
    );

    $result = ($this->importer)()->import(
        groupRowsCsv(GROUP_ROWS_HEADERS, [['', 'Brand New', 'e@example.com', '', '', '']])
    );

    expect($result->getSkipped())->toBe(1)
        ->and($result->getCreated())->toBe(0);
});

it('processes multiple rows in one file', function () {
    $existing = Mockery::mock(Group::class)->shouldIgnoreMissing();
    $existing->shouldReceive('getId')->andReturn(5);
    $existing->shouldReceive('isValid')->andReturn(true);
    $this->repo->shouldReceive('findById')->with(5)->andReturn($existing);
    WpState::$nextPostId = 90;
    $this->contactFactory->shouldReceive('create')->andReturnUsing(
        fn () => Mockery::mock(Contact::class)->shouldIgnoreMissing()
    );

    $result = ($this->importer)()->import(groupRowsCsv(GROUP_ROWS_HEADERS, [
        ['5', 'Tuesday', 'e@example.com', '', '', ''],   // update
        ['', '', 'x@example.com', '', '', ''],           // skip (no id/name)
        ['', 'Fresh Group', 'f@example.com', '', '', ''], // create
    ]));

    expect($result->getTotalRows())->toBe(3)
        ->and($result->getUpdated())->toBe(1)
        ->and($result->getCreated())->toBe(1)
        ->and($result->getSkipped())->toBe(1);
});

it('updates an existing group', function () {
    $existing = Mockery::mock(Group::class)->shouldIgnoreMissing();
    $existing->shouldReceive('getId')->andReturn(5);
    $existing->shouldReceive('isValid')->andReturn(true);
    $this->repo->shouldReceive('findById')->with(5)->andReturn($existing);

    $this->contactFactory->shouldReceive('create')->andReturnUsing(function ($name, $email, $phone) {
        return Mockery::mock(Contact::class)->shouldIgnoreMissing();
    });

    $result = ($this->importer)()->import(
        groupRowsCsv(GROUP_ROWS_HEADERS, [
            ['5', 'Tuesday', 'e@example.com', 'Alice', 'alice@example.com', '0700'],
        ])
    );

    expect($result->getUpdated())->toBe(1);
});

// A file without contact columns used to clear the contacts of every group it
// matched, and one with only some of them cleared the rest.
describe('a file without all of the contact columns', function () {
    beforeEach(function () {
        $this->contact = static function (string $name, string $email, string $phone): Contact {
            $contact = Mockery::mock(Contact::class);
            $contact->allows(['getName' => $name, 'getEmail' => $email, 'getPhone' => $phone]);
            return $contact;
        };
        $this->stored = [
            ($this->contact)('Ann', 'ann@example.com', '111'),
            ($this->contact)('Bob', 'bob@example.com', '222'),
        ];

        // Import one row for group 5 and return the contacts written for it,
        // null when none were.
        $this->importContacts = function (array $columns, array $meetings = [], array $meetingContacts = []): ?array {
            $this->repo->shouldReceive('findById')->with(5)
                ->andReturn(importedGroup(5, [...$this->stored, ...$meetingContacts], $meetings));

            $path = groupRowsCsv(
                ['Group ID', 'Group Email', ...array_keys($columns)],
                [['5', 'new@example.com', ...array_values($columns)]]
            );
            $result = ($this->importer)()->import($path);
            unlink($path);

            expect($result->getUpdated())->toBe(1)
                ->and($this->contactWriter->emails)->toBe([5 => 'new@example.com']);

            return isset($this->contactWriter->contacts[5])
                ? array_map(
                    static fn (Contact $c): array => [$c->getName(), $c->getEmail(), $c->getPhone()],
                    $this->contactWriter->contacts[5]
                )
                : null;
        };
    });

    it('does not touch the contacts when it has none of them', function () {
        expect(($this->importContacts)([]))->toBeNull();
    });

    it('changes one field and keeps the rest', function () {
        expect(($this->importContacts)(['Contact 1 Email' => 'ann@new.example']))
            ->toBe([['Ann', 'ann@new.example', '111'], ['Bob', 'bob@example.com', '222']]);
    });

    it('still clears a field whose cell is blank', function () {
        expect(($this->importContacts)(['Contact 1 Email' => '', 'Contact 2 Phone' => '']))
            ->toBe([['Ann', '', '111'], ['Bob', 'bob@example.com', '']]);
    });

    it('still clears a contact whose cells are all blank', function () {
        expect(($this->importContacts)(['Contact 1 Name' => '', 'Contact 1 Email' => '', 'Contact 1 Phone' => '']))
            ->toBe([['Bob', 'bob@example.com', '222']]);
    });

    it('adds to a place the group has no contact in', function () {
        expect(($this->importContacts)(['Contact 3 Name' => 'Cat']))
            ->toBe([['Ann', 'ann@example.com', '111'], ['Bob', 'bob@example.com', '222'], ['Cat', '', '']]);
    });

    it("does not store a meeting's contact as the group's own", function () {
        // Unity lists the contacts of a group's meetings after its own.
        $dee = ($this->contact)('Dee', 'dee@example.com', '444');
        $meeting = Mockery::mock(Meeting::class);
        $meeting->allows(['getContacts' => [$dee]]);

        expect(($this->importContacts)(['Contact 1 Phone' => '999'], [$meeting], [$dee]))
            ->toBe([['Ann', 'ann@example.com', '999'], ['Bob', 'bob@example.com', '222']]);
    });

    it('creates a group from a file with no contact columns', function () {
        WpState::$nextPostId = 88;

        $result = ($this->importer)()->import(
            groupRowsCsv(['Group Name', 'Group Email'], [['Brand New', 'new@example.com']])
        );

        expect($result->getCreated())->toBe(1)
            ->and($this->contactWriter->emails)->toBe([88 => 'new@example.com']);
    });
});

it('clears every contact when all the columns are there and blank', function () {
    $contact = Mockery::mock(Contact::class);
    $contact->allows(['getName' => 'Ann', 'getEmail' => 'ann@example.com', 'getPhone' => '111']);
    $this->repo->shouldReceive('findById')->with(5)->andReturn(importedGroup(5, [$contact]));

    $headers = ['Group ID', 'Group Email'];
    foreach ([1, 2, 3] as $slot) {
        array_push($headers, "Contact {$slot} Name", "Contact {$slot} Email", "Contact {$slot} Phone");
    }
    ($this->importer)()->import(groupRowsCsv($headers, [['5', 'g@example.com', ...array_fill(0, 9, '')]]));

    expect($this->contactWriter->contacts)->toBe([5 => []]);
});
