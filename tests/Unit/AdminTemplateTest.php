<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use OCP\IL10N;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../template_functions.php';

/**
 * Renders the administration page with a translator that fills
 * placeholders the way Nextcloud does.
 */
class AdminTemplateTest extends TestCase {
	public function testBothKindsOfSourcesAreDisplayed(): void {
		$french = json_decode((string)file_get_contents(__DIR__ . '/../../l10n/fr.json'), true)['translations'];
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($french[$text] ?? $text, $parameters),
		);
		$_ = ['providers' => [
			['id' => 'withings', 'name' => 'Withings', 'clientId' => 'abc', 'hasSecret' => true, 'gateway' => false,
				'callbackUrl' => 'https://cloud.example/cb', 'saveUrl' => '/save/withings'],
			['id' => 'garmin', 'name' => 'Garmin', 'clientId' => 'http://healthbridge-garmin:8765', 'hasSecret' => false, 'gateway' => true,
				'callbackUrl' => 'https://cloud.example/unused', 'saveUrl' => '/save/garmin'],
		]];
		ob_start();
		try {
			include __DIR__ . '/../../templates/admin.php';
		} finally {
			$html = (string)ob_get_clean();
		}
		$text = (string)preg_replace('/\s+/', ' ', strip_tags($html));

		self::assertStringContainsString('Adresse de retour à déclarer chez le fabricant : https://cloud.example/cb', $text);
		self::assertStringContainsString('Identifiant client', $text);
		self::assertStringContainsString('Garmin ne propose pas d&#039;accès officiel aux particuliers', $text);
		self::assertStringContainsString('Adresse de la passerelle', $text);
		self::assertStringContainsString('Secret de la passerelle', $text);
		self::assertStringNotContainsString('https://cloud.example/unused', $text);
		self::assertStringContainsString('value="http://healthbridge-garmin:8765"', $html);
		// The secret is never sent back to the browser.
		self::assertSame(2, substr_count($html, 'type="password"'));
		self::assertStringNotContainsString('value="" type="password"', $html);
	}
}
