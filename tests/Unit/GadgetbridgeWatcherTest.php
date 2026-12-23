<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use DateTimeZone;
use OCA\HealthBridge\BackgroundJob\GadgetbridgeCheckJob;
use OCA\HealthBridge\BackgroundJob\GadgetbridgeJob;
use OCA\HealthBridge\Controller\GadgetbridgeController;
use OCA\HealthBridge\Import\GadgetbridgeReader;
use OCA\HealthBridge\Model\FetchResult;
use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Service\GadgetbridgeWatcher;
use OCA\HealthBridge\Service\ImportService;
use OCA\HealthBridge\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\NotFoundException;
use OCP\IRequest;
use OCP\ITempManager;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

require_once __DIR__ . '/../nextcloud_stubs.php';

class GadgetbridgeWatcherTest extends TestCase {
	/** @var array<string, array<string, string>> user => key => value */
	private array $config = [];
	/** @var array<string, array{content: string, time: int}> place in the files of alice => file */
	private array $files = [];
	private int $now = 1796200000;
	/** @var list<array{0: string, 1: string, 2: FetchResult}> */
	private array $saved = [];
	/** @var list<mixed> */
	private array $queued = [];
	/** @var list<string> */
	private array $logged = [];
	/** @var list<string> */
	private array $tempFiles = [];
	private GadgetbridgeWatcher $watcher;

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
		$userConfig->method('searchUsersByValueString')->willReturnCallback(function (string $app, string $key, string $value) {
			foreach ($this->config as $user => $values) {
				if (($values[$key] ?? null) === $value) {
					yield $user;
				}
			}
		});

		$userFolder = $this->createMock(Folder::class);
		$userFolder->method('get')->willReturnCallback(function (string $path) {
			if (isset($this->files[$path])) {
				return $this->file($path);
			}
			$children = [];
			foreach (array_keys($this->files) as $place) {
				if (dirname($place) === $path) {
					$children[] = $this->file($place);
				}
			}
			if ($children === []) {
				throw new NotFoundException();
			}
			$folder = $this->createMock(Folder::class);
			$folder->method('getDirectoryListing')->willReturn($children);
			return $folder;
		});
		$root = $this->createMock(IRootFolder::class);
		$root->method('getUserFolder')->with('alice')->willReturn($userFolder);

		$jobs = $this->createMock(IJobList::class);
		$jobs->method('add')->willReturnCallback(function (string $class, $argument): void {
			$this->queued[] = [$class, $argument];
		});
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(function () {
			return $this->tempFiles[] = (string)tempnam(sys_get_temp_dir(), 'hbw');
		});
		$imports = $this->createMock(ImportService::class);
		$imports->method('timeZone')->willReturn(new DateTimeZone('Europe/Paris'));
		$sync = $this->createMock(SyncService::class);
		$sync->method('storeFetched')->willReturnCallback(function (string $user, string $source, FetchResult $result): int {
			$this->saved[] = [$user, $source, $result];
			return count($result->points);
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn () => $this->now);
		$logger = $this->createMock(LoggerInterface::class);
		$record = function (string $message, array $context = []): void {
			$this->logged[] = strtr($message, array_combine(
				array_map(static fn (string $key): string => '{' . $key . '}', array_keys($context)),
				array_map('strval', $context),
			));
		};
		$logger->method('info')->willReturnCallback($record);
		$logger->method('warning')->willReturnCallback($record);

		$this->watcher = new GadgetbridgeWatcher($root, $userConfig, $jobs, $temp, $imports, $sync, $time, $logger);
	}

	protected function tearDown(): void {
		foreach ($this->tempFiles as $path) {
			self::assertFileDoesNotExist($path, 'the local copy must be erased');
		}
	}

	private function file(string $place): File {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn(basename($place));
		$file->method('getMTime')->willReturnCallback(fn () => $this->files[$place]['time']);
		$file->method('getSize')->willReturnCallback(fn () => strlen($this->files[$place]['content']));
		$file->method('fopen')->willReturnCallback(function () use ($place) {
			$stream = fopen('php://memory', 'w+');
			fwrite($stream, $this->files[$place]['content']);
			rewind($stream);
			return $stream;
		});
		return $file;
	}

	/** Content of a Gadgetbridge database with this many steps on 1 December 2026. */
	private function database(int $steps): string {
		if (!GadgetbridgeReader::available()) {
			self::markTestSkipped('This PHP has no pdo_sqlite module.');
		}
		$path = (string)tempnam(sys_get_temp_dir(), 'hbd');
		$db = new PDO('sqlite:' . $path);
		$db->exec('CREATE TABLE DEVICE (_id INTEGER PRIMARY KEY, NAME TEXT NOT NULL)');
		$db->exec("INSERT INTO DEVICE VALUES (1, 'Watch named after its owner')");
		$db->exec('CREATE TABLE GARMIN_ACTIVITY_SAMPLE (TIMESTAMP INTEGER NOT NULL, DEVICE_ID INTEGER NOT NULL, USER_ID INTEGER NOT NULL, STEPS INTEGER NOT NULL, HEART_RATE INTEGER NOT NULL)');
		$db->exec('INSERT INTO GARMIN_ACTIVITY_SAMPLE VALUES (1796122800, 1, 1, ' . $steps . ', 64)');
		$db->exec('CREATE TABLE GARMIN_SOLAR_CHARGE_SAMPLE (TIMESTAMP INTEGER NOT NULL, PERCENT REAL NOT NULL)');
		$db->exec('INSERT INTO GARMIN_SOLAR_CHARGE_SAMPLE VALUES (1, 3.5)');
		unset($db);
		$content = (string)file_get_contents($path);
		unlink($path);
		return $content;
	}

	private function steps(FetchResult $result): float {
		foreach ($result->points as $point) {
			if ($point->type === MeasureType::STEPS) {
				return $point->value;
			}
		}
		self::fail('No steps were read.');
	}

	public function testAFileIsFollowedReadOnceThenAgainOnlyWhenItChanges(): void {
		$this->files['Gadgetbridge/Gadgetbridge.db'] = ['content' => $this->database(4200), 'time' => $this->now - 3600];

		$this->watcher->follow('alice', ' /Gadgetbridge/Gadgetbridge.db ');
		self::assertSame('Gadgetbridge/Gadgetbridge.db', $this->watcher->path('alice'));
		self::assertSame('waiting', $this->watcher->state('alice')['status']);
		self::assertSame([[GadgetbridgeCheckJob::class, ['user' => 'alice']]], $this->queued);
		self::assertSame(['alice'], $this->watcher->users());

		$this->watcher->check('alice', true);
		self::assertCount(1, $this->saved);
		self::assertSame(['alice', 'gadgetbridge'], array_slice($this->saved[0], 0, 2));
		self::assertSame(4200.0, $this->steps($this->saved[0][2]));
		$state = $this->watcher->state('alice');
		self::assertSame('done', $state['status']);
		self::assertSame(4, $state['added']);
		self::assertSame(0, $state['workouts']);

		// The hourly round: nothing changed, nothing is read.
		$this->now += 3600;
		$this->watcher->check('alice');
		self::assertCount(1, $this->saved);

		// The phone sent a new export, a minute ago: wait until it is whole.
		$this->files['Gadgetbridge/Gadgetbridge.db'] = ['content' => $this->database(9100), 'time' => $this->now - 60];
		$this->watcher->check('alice');
		self::assertCount(1, $this->saved);

		$this->now += 3600;
		$this->watcher->check('alice');
		self::assertCount(2, $this->saved);
		self::assertSame(9100.0, $this->steps($this->saved[1][2]));

		// The log names tables and counts, never a device, a value or a file.
		$log = implode("\n", $this->logged);
		self::assertStringContainsString('Tables left out: GARMIN_SOLAR_CHARGE_SAMPLE (1)', $log);
		self::assertStringNotContainsString('owner', $log);
		self::assertStringNotContainsString('9100', $log);
		self::assertStringNotContainsString('Gadgetbridge.db', $log);
	}

	public function testAFolderIsFollowedThroughItsMostRecentDatabase(): void {
		$this->files['Phone/old.db'] = ['content' => $this->database(100), 'time' => $this->now - 90000];
		$this->files['Phone/Gadgetbridge.db'] = ['content' => $this->database(7300), 'time' => $this->now - 4000];
		$this->files['Phone/notes.txt'] = ['content' => 'newer, but not a database', 'time' => $this->now - 1000];

		$this->watcher->follow('alice', 'Phone');
		$this->watcher->check('alice', true);
		self::assertSame(7300.0, $this->steps($this->saved[0][2]));
	}

	public function testAPlaceWithNothingIsRefusedAndAPathCannotClimbOut(): void {
		foreach (['Nowhere/Gadgetbridge.db', '../bob/files/Gadgetbridge.db'] as $path) {
			try {
				$this->watcher->follow('alice', $path);
				self::fail('Followed: ' . $path);
			} catch (\OCA\HealthBridge\Import\ImportException $e) {
				self::assertSame('missing', $e->getMessage());
			}
		}
		self::assertSame('', $this->watcher->path('alice'));
		self::assertSame([], $this->queued);
	}

	public function testAFileThatIsNotADatabaseIsReportedOnceAndNotQuoted(): void {
		if (!GadgetbridgeReader::available()) {
			self::markTestSkipped('This PHP has no pdo_sqlite module.');
		}
		$this->files['Gadgetbridge.db'] = ['content' => 'weight 78.4 kg, private', 'time' => $this->now - 3600];
		$this->watcher->follow('alice', 'Gadgetbridge.db');
		$this->watcher->check('alice', true);

		self::assertSame([], $this->saved);
		self::assertSame('failed', $this->watcher->state('alice')['status']);
		self::assertSame('unknown_format', $this->watcher->state('alice')['error']);
		self::assertStringNotContainsString('78.4', implode("\n", $this->logged));

		// Not tried again every hour while it stays the same.
		$this->logged = [];
		$this->watcher->check('alice');
		self::assertSame([], $this->logged);
	}

	public function testAFileThatWentAwayIsSaidAndFollowingCanBeStopped(): void {
		$this->files['Gadgetbridge.db'] = ['content' => $this->database(10), 'time' => $this->now - 3600];
		$this->watcher->follow('alice', 'Gadgetbridge.db');
		$this->files = [];
		$this->watcher->check('alice');
		self::assertSame('missing', $this->watcher->state('alice')['error']);

		$this->watcher->follow('alice', '');
		self::assertSame('', $this->watcher->path('alice'));
		self::assertSame(['status' => 'none'], $this->watcher->state('alice'));
		self::assertSame([], $this->watcher->users());
	}

	public function testTheJobsAndThePageReachTheWatcher(): void {
		$watcher = $this->createMock(GadgetbridgeWatcher::class);
		$watcher->method('users')->willReturn(['alice', 'bob']);
		$checked = [];
		$watcher->method('check')->willReturnCallback(function (string $user, bool $force = false) use (&$checked): void {
			$checked[] = [$user, $force];
		});
		$time = $this->createMock(ITimeFactory::class);
		$run = new \ReflectionMethod(GadgetbridgeJob::class, 'run');
		$run->invoke(new GadgetbridgeJob($time, $watcher), null);
		$run = new \ReflectionMethod(GadgetbridgeCheckJob::class, 'run');
		$run->invoke(new GadgetbridgeCheckJob($time, $watcher), ['user' => 'carol']);
		$run->invoke(new GadgetbridgeCheckJob($time, $watcher), 'not an argument');
		self::assertSame([['alice', false], ['bob', false], ['carol', true]], $checked);

		$request = $this->createMock(IRequest::class);
		self::assertSame(401, (new GadgetbridgeController($request, null, $this->watcher))->save('x')->getStatus());
		self::assertSame(401, (new GadgetbridgeController($request, null, $this->watcher))->check()->getStatus());
		$controller = new GadgetbridgeController($request, 'alice', $this->watcher);
		$answer = $controller->save('Nowhere.db');
		self::assertSame(404, $answer->getStatus());
		self::assertSame(['status' => 'failed', 'error' => 'missing'], $answer->getData());
		$this->files['Gadgetbridge.db'] = ['content' => 'x', 'time' => 1];
		self::assertSame(200, $controller->save('Gadgetbridge.db')->getStatus());
		self::assertSame(200, $controller->check()->getStatus());
		self::assertCount(2, $this->queued);
	}
}
