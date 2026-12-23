<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Import;

use Exception;

/**
 * A file that cannot be imported. The message is one of the codes below
 * and never quotes the content of the file.
 */
class ImportException extends Exception {
	public const UNKNOWN_FORMAT = 'unknown_format';
	public const UNREADABLE = 'unreadable';
	public const TOO_LARGE = 'too_large';
	public const EMPTY = 'empty';
	/** This PHP cannot open a SQLite file (module pdo_sqlite). */
	public const NO_SQLITE = 'no_sqlite';
	/** The file or the folder to watch is not there. */
	public const MISSING = 'missing';
}
