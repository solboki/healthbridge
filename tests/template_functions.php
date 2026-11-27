<?php

declare(strict_types=1);

// Stand-in for the print helper that Nextcloud gives to templates.
if (!function_exists('p')) {
	function p(mixed $value): void {
		echo htmlspecialchars((string)$value, ENT_QUOTES);
	}
}
