<?php

declare(strict_types=1);

namespace Freedom\Tests;

use function Brain\Monkey\Functions\when;
use Freedom\Auth\ClientSecrets;
use Freedom\Config\ConfigValue;
use Freedom\Tests\Support\FreedomWorld;

/**
 * What is already stored on a site has to keep opening.
 *
 * The other tests encrypt and decrypt with the same code, so they would pass
 * if the key or the layout changed and every stored secret became unreadable.
 * The values below were written by the release before this test, and are never
 * to be regenerated. The last test reads a new value without the plugin's
 * help, so that an earlier release could open it too after a rollback.
 */
const STORED_FORMAT_SALT = 'stored-format-test-salt';

beforeEach(function () {
    when('wp_salt')->justReturn(STORED_FORMAT_SALT);

    $this->world = new FreedomWorld();
});

test('a configuration value stored by an earlier release still opens', function (string $stored, string $plaintext) {
    $value = new ConfigValue(1, $this->world->app->id, 0, 'smtp.host', $stored, false, 1, 1_700_000_000, 1);

    expect($this->world->editor->reveal($value))->toBe($plaintext);
})->with([
    'a value' => ['qKl5x4ttVNTO377HIibtziX3Im6PyoXhlTpaine4b30ssr+4PAY9xCuKU0w=', 'mail.example.org'],
    'an empty value, which is not the same as an unreadable one' => ['Dhu3QESSaS5ik6mBDKrzOXOb3mLYfjKORqZpJg==', ''],
]);

test('a client secret stored by an earlier release still opens', function () {
    expect((new ClientSecrets())->decrypt('wnof7bzejeTggvD7A8022uCCE6kEl+So93+o02yutK/7WtmKJM5SRNuVrg=='))->toBe('a-client-secret');
});

test('new values and client secrets are stored in the same format', function () {
    $w = $this->world;
    $w->editor->set($w->app(), 0, 'smtp.host', 'mail.example.org', false, 1);

    $stored = $w->values->find($w->app->id, 0, 'smtp.host')->storedValue;
    expect(storedFormatOpen($stored, hash('sha256', STORED_FORMAT_SALT . '|freedom-values', true)))->toBe('mail.example.org');

    $secret = (new ClientSecrets())->encrypt('a-client-secret');
    expect(storedFormatOpen($secret, hash('sha256', STORED_FORMAT_SALT . '|freedom-oauth-clients', true)))->toBe('a-client-secret');
});

/** base64 of IV (12 bytes), tag (16), AES-256-GCM ciphertext. */
function storedFormatOpen(string $stored, string $key): string|false
{
    $raw = (string) base64_decode($stored, true);

    return openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
}
