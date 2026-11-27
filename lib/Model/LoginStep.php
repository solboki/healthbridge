<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Model;

use SensitiveParameter;

/**
 * Outcome of a sign-in with e-mail and password: either the session, or a
 * pending state when the brand first wants a verification code.
 */
final class LoginStep {
	/**
	 * @param ?string $pendingState opaque text to hand back unchanged with the code;
	 *                              it holds session cookies: treat it as a secret
	 */
	public function __construct(
		#[SensitiveParameter] public readonly ?TokenSet $tokens,
		#[SensitiveParameter] public readonly ?string $pendingState = null,
	) {
	}

	public function needsCode(): bool {
		return $this->tokens === null;
	}
}
