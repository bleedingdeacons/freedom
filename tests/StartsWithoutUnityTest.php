<?php

declare(strict_types=1);

namespace Freedom\Tests;

use Unity\Testing\UnityAbsent;

/*
 * Freedom with no Unity: switched off, or on with its kill switch set, as it
 * is for a moment in every deploy of Unity. Freedom logs through Unity's
 * HasLogger, so none of its classes that do can be loaded then, and its main
 * file must not reach one. Each case runs in a process of its own.
 */

// No covers(): nothing here runs in this process.

it('starts without Unity', function (bool $admin) {
    $run = UnityAbsent::load(dirname(__DIR__) . '/freedom.php', admin: $admin, active: ['scrutiny', 'fellowship']);

    expect($run->error)->toBeNull()
        ->and($run->loggers)->toBe([]);
})->with(['a page' => false, 'an admin page' => true]);

it('can be deactivated without Unity', function () {
    $run = UnityAbsent::load(dirname(__DIR__) . '/freedom.php', 'deactivate', admin: true, active: ['scrutiny', 'fellowship']);

    expect($run->error)->toBeNull()
        ->and($run->loggers)->toBe([]);
});

it('refuses to be activated without Unity', function () {
    $run = UnityAbsent::load(dirname(__DIR__) . '/freedom.php', 'activate', admin: true, active: ['scrutiny', 'fellowship']);

    expect($run->error)->toBeNull()
        ->and($run->refused)->toContain('Unity')
        ->and($run->loggers)->toBe([]);
});

it('asks whether Fellowship is there without loading any of it', function () {
    $run = UnityAbsent::load(dirname(__DIR__) . '/freedom.php', admin: true, active: ['scrutiny', 'fellowship']);

    expect($run->missing)->not->toContain('Fellowship\\Plugin');
});
