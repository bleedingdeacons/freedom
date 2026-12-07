<?php

declare(strict_types=1);

namespace Freedom\Config;

if (!defined('ABSPATH')) {
    exit;
}

use Freedom\Logger\HasLogger;
use Principle\EnvelopeSealer;
use Principle\Purpose;
use Principle\SealingException;
use Principle\XWingPublicKey;

/**
 * Seals one secret value to one tablet's public key.
 *
 * <b>Principle's envelope</b>, which Link and Monitor use too. The library is
 * the copy Fellowship ships.
 *
 * <b>The key and version travel inside the seal.</b> A sealed value is a
 * blob, and without them one blob could be put in another key's place in
 * a response and the tablet would store it there. The tablet checks both
 * against the entry the envelope arrived in.
 *
 * What this protects: a secret in a logged response, a proxy that
 * terminates TLS, a stolen bearer token without the key. What it does not:
 * this server reads every value, and a tablet holding a secret knows it.
 */
final class ValueSealer
{
    use HasLogger;

    public function __construct(private readonly EnvelopeSealer $sealer = new EnvelopeSealer())
    {
    }

    protected static function logChannel(): string
    {
        return 'freedom';
    }

    /** @return array{v: int, c: string, p: string}|null Null when it cannot be sealed; never an empty payload. */
    public function seal(string $key, int $version, #[\SensitiveParameter] string $plaintext, string $publicKey): ?array
    {
        $tabletKey = XWingPublicKey::tryParse($publicKey);
        if ($tabletKey === null) {
            return null;
        }

        try {
            return $this->sealer->seal(
                ['key' => $key, 'version' => $version, 'value' => $plaintext],
                $tabletKey,
                Purpose::FREEDOM_VALUE,
            );
        } catch (SealingException $e) {
            self::logError('A value could not be sealed: ' . $e->getMessage(), ['key' => $key]);

            return null;
        }
    }
}
