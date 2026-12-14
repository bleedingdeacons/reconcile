<?php

declare(strict_types=1);

namespace Reconcile\Tests\Unit;

use Unity\Testing\UnityAbsent;

/*
 * Reconcile with no Unity: switched off, or on with its kill switch set, as it
 * is for a moment in every deploy of Unity. Reconcile logs through Unity's
 * HasLogger, so none of its classes that do can be loaded then, and its main
 * file must not reach one. Each case runs in a process of its own.
 */

// No covers(): nothing here runs in this process.

it('starts without Unity', function (bool $admin) {
    $run = UnityAbsent::load(dirname(__DIR__) . '/reconcile.php', admin: $admin, active: ['scrutiny']);

    expect($run->error)->toBeNull()
        ->and($run->loggers)->toBe([]);
})->with(['a page' => false, 'an admin page' => true]);

it('can be deactivated without Unity', function () {
    $run = UnityAbsent::load(dirname(__DIR__) . '/reconcile.php', 'deactivate', admin: true, active: ['scrutiny']);

    expect($run->error)->toBeNull()
        ->and($run->loggers)->toBe([]);
});

it('refuses to be activated without Unity', function () {
    $run = UnityAbsent::load(dirname(__DIR__) . '/reconcile.php', 'activate', admin: true, active: ['scrutiny']);

    expect($run->error)->toBeNull()
        ->and($run->refused)->toContain('Unity')
        ->and($run->loggers)->toBe([]);
});
