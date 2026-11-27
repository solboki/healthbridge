<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Provider;

use Exception;
use OCA\HealthBridge\Model\TokenSet;

/**
 * Messages of this exception may be shown to the user and written to the
 * log: they must never contain a token, a secret or a measure.
 */
class ProviderException extends Exception {
	public const AUTH_REVOKED = 1;
	public const RATE_LIMITED = 2;
	public const NOT_CONFIGURED = 3;
	public const UNEXPECTED = 4;

	/** Set when the provider renewed the session before failing: it must still be saved. */
	public ?TokenSet $rotatedTokens = null;
}
