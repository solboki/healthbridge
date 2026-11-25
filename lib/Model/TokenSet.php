<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Model;

use SensitiveParameter;

/**
 * Clear-text tokens. Lives in memory only, never logged, never serialized.
 */
final class TokenSet {
	public function __construct(
		#[SensitiveParameter] public readonly string $accessToken,
		#[SensitiveParameter] public readonly string $refreshToken,
		public readonly int $expiresAt,
		public readonly string $scopes = '',
		public readonly ?string $externalUserId = null,
	) {
	}
}
