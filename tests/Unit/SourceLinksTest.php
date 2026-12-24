<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use OCA\HealthBridge\Service\SourceLinks;
use OCP\Config\IUserConfig;
use PHPUnit\Framework\TestCase;

class SourceLinksTest extends TestCase {
	/** @var array<string, array<string, string>> */
	private array $config = [];
	private SourceLinks $links;

	protected function setUp(): void {
		$userConfig = $this->createMock(IUserConfig::class);
		$userConfig->method('getValueString')->willReturnCallback(
			fn (string $user, string $app, string $key, string $default = '') => $this->config[$user][$key] ?? $default,
		);
		$userConfig->method('setValueString')->willReturnCallback(function (string $user, string $app, string $key, string $value): bool {
			$this->config[$user][$key] = $value;
			return true;
		});
		$userConfig->method('deleteUserConfig')->willReturnCallback(function (string $user, string $app, string $key): void {
			unset($this->config[$user][$key]);
		});
		$this->links = new SourceLinks($userConfig);
	}

	public function testTwoSourcesAreLinkedForOneUserOnly(): void {
		self::assertSame([], $this->links->groups('alice'));
		self::assertTrue($this->links->link('alice', 'garmin', 'gadgetbridge'));
		self::assertSame([['garmin', 'gadgetbridge']], $this->links->groups('alice'));
		self::assertSame(['garmin' => ['garmin', 0], 'gadgetbridge' => ['garmin', 1]], $this->links->map('alice'));
		self::assertSame([], $this->links->groups('bob'));

		// Asked twice, in either order: nothing changes.
		self::assertTrue($this->links->link('alice', 'gadgetbridge', 'garmin'));
		self::assertSame([['garmin', 'gadgetbridge']], $this->links->groups('alice'));
	}

	public function testLinksAreJoinedAndUndone(): void {
		$this->links->link('alice', 'garmin', 'gadgetbridge');
		$this->links->link('alice', 'withings', 'renpho');
		self::assertCount(2, $this->links->groups('alice'));

		$this->links->link('alice', 'gadgetbridge', 'apple_health');
		self::assertSame([['withings', 'renpho'], ['garmin', 'gadgetbridge', 'apple_health']], $this->links->groups('alice'));

		$this->links->unlink('alice', 'gadgetbridge');
		self::assertSame([['withings', 'renpho']], $this->links->groups('alice'));
		$this->links->unlink('alice', 'withings');
		self::assertSame([], $this->links->groups('alice'));
		self::assertArrayNotHasKey('source_links', $this->config['alice']);
	}

	public function testWhatCannotBeALinkIsRefusedOrIgnored(): void {
		self::assertFalse($this->links->link('alice', 'garmin', 'garmin'));
		self::assertFalse($this->links->link('alice', 'garmin', 'Not An Id'));
		self::assertSame([], $this->links->groups('alice'));

		// A damaged setting never breaks the page.
		$this->config['alice']['source_links'] = '[["garmin","garmin"],"x",[1,2],["a b","renpho"],["withings","renpho","garmin"]]';
		self::assertSame([['withings', 'renpho', 'garmin']], $this->links->groups('alice'));
		$this->config['alice']['source_links'] = 'not json';
		self::assertSame([], $this->links->groups('alice'));
	}
}
