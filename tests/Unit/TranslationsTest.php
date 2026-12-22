<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every language says the same things as the French one, which the other
 * tests hold against the code: no text missing, no text left over, and the
 * places where a value goes kept as they are.
 */
class TranslationsTest extends TestCase {
	private const DIRECTORY = __DIR__ . '/../../l10n/';

	/** @return array<string, array{0: string}> */
	public static function languages(): array {
		$languages = [];
		foreach (glob(self::DIRECTORY . '*.json') ?: [] as $file) {
			$languages[basename($file, '.json')] = [basename($file, '.json')];
		}
		return $languages;
	}

	/** @return array<string, mixed> */
	private static function read(string $language): array {
		return json_decode((string)file_get_contents(self::DIRECTORY . $language . '.json'), true, 8, JSON_THROW_ON_ERROR);
	}

	/** @return list<string> the places where a value goes, sorted */
	private static function placeholders(string $text): array {
		preg_match_all('/%(?:\d+\$)?[sdn]|\{\w+\}/', $text, $found);
		sort($found[0]);
		return $found[0];
	}

	public function testTheLanguagesAreThere(): void {
		self::assertSame(['de', 'de_DE', 'es', 'fr', 'it', 'nl', 'pt_BR', 'pt_PT'], array_keys(self::languages()));
	}

	#[DataProvider('languages')]
	public function testALanguageSaysEverythingAndKeepsThePlaceholders(string $language): void {
		$reference = self::read('fr')['translations'];
		$file = self::read($language);
		self::assertMatchesRegularExpression('/^nplurals=\d; plural=.+;$/', $file['pluralForm']);
		$translations = $file['translations'];
		self::assertSame(array_keys($reference), array_keys($translations), 'same texts, in the same order');
		foreach ($translations as $source => $translation) {
			self::assertIsString($translation);
			self::assertNotSame('', trim($translation), $source);
			self::assertSame(self::placeholders((string)$source), self::placeholders($translation), $language . ': ' . $source);
			// The translator of Nextcloud reads any other "%" as the start of a placeholder.
			$rest = preg_replace('/%(?:\d+\$)?[sdn]/', '', $translation);
			self::assertSame(substr_count((string)preg_replace('/%(?:\d+\$)?[sdn]/', '', (string)$source), '%'), substr_count((string)$rest, '%'), $language . ': stray % in ' . $source);
		}
	}

	#[DataProvider('languages')]
	public function testTheFileForTheBrowserSaysTheSame(string $language): void {
		$file = self::read($language);
		$script = (string)file_get_contents(self::DIRECTORY . $language . '.js');
		self::assertSame(1, preg_match('/^OC\.L10N\.register\(\s*"healthbridge",\s*(\{.*\}),\s*"([^"]+)"\);\s*$/s', $script, $parts), 'shape of the file');
		self::assertSame($file['translations'], json_decode($parts[1], true, 8, JSON_THROW_ON_ERROR));
		self::assertSame($file['pluralForm'], $parts[2]);
	}
}
