<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Model;

/**
 * Sources that are fed by a file the user sends, not by a connection.
 * Their id is stored next to each measure, like the id of a provider.
 */
final class ImportSource {
	public const APPLE_HEALTH = 'apple_health';
	public const RENPHO = 'renpho';

	/** @var array<string, string> id => English name, translated by the caller */
	public const NAMES = [
		self::APPLE_HEALTH => 'Apple Health',
		self::RENPHO => 'Renpho',
	];

	public static function isKnown(string $id): bool {
		return isset(self::NAMES[$id]);
	}
}
