<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use OCA\HealthBridge\BackgroundJob\ImportJob;
use OCA\HealthBridge\Controller\ImportController;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Db\WorkoutMapper;
use OCA\HealthBridge\Import\ImportException;
use OCA\HealthBridge\Model\FetchResult;
use OCA\HealthBridge\Service\ImportService;
use OCA\HealthBridge\Service\SyncService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFile;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IRequest;
use OCP\ITempManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class ImportServiceTest extends TestCase {
	/** @var array<string, string> name of a stored piece => content */
	private array $stored = [];
	private bool $folderExists = false;
	/** @var array<string, string> */
	private array $config = [];
	private int $now = 1795600000;
	/** @var list<array{0: string, 1: string, 2: FetchResult}> */
	private array $saved = [];
	/** @var list<mixed> */
	private array $queued = [];
	/** @var list<string> */
	private array $logged = [];
	/** @var list<string> */
	private array $tempFiles = [];
	private SyncService&MockObject $sync;
	private ImportService $service;

	protected function setUp(): void {
		$folder = $this->createMock(ISimpleFolder::class);
		$folder->method('newFile')->willReturnCallback(function (string $name, $content) {
			$this->stored[$name] = (string)$content;
			return $this->createMock(ISimpleFile::class);
		});
		$folder->method('getFile')->willReturnCallback(function (string $name) {
			if (!isset($this->stored[$name])) {
				throw new NotFoundException();
			}
			$file = $this->createMock(ISimpleFile::class);
			$file->method('read')->willReturnCallback(function () use ($name) {
				$stream = fopen('php://memory', 'w+');
				fwrite($stream, $this->stored[$name]);
				rewind($stream);
				return $stream;
			});
			return $file;
		});
		$folder->method('delete')->willReturnCallback(function (): void {
			$this->stored = [];
			$this->folderExists = false;
		});
		$appData = $this->createMock(IAppData::class);
		$appData->method('getFolder')->willReturnCallback(function (string $name) use ($folder) {
			self::assertMatchesRegularExpression('/^import-[0-9a-f]{40}$/', $name);
			if (!$this->folderExists) {
				throw new NotFoundException();
			}
			return $folder;
		});
		$appData->method('newFolder')->willReturnCallback(function () use ($folder) {
			$this->folderExists = true;
			return $folder;
		});

		$config = $this->createMock(IUserConfig::class);
		$config->method('getValueString')->willReturnCallback(
			fn (string $user, string $app, string $key, string $default = '') => $this->config["$user/$app/$key"] ?? ($key === 'timezone' ? 'Europe/Paris' : $default),
		);
		$config->method('setValueString')->willReturnCallback(function (string $user, string $app, string $key, string $value): bool {
			$this->config["$user/$app/$key"] = $value;
			return true;
		});
		$config->method('deleteUserConfig')->willReturnCallback(function (string $user, string $app, string $key): void {
			unset($this->config["$user/$app/$key"]);
		});

		$jobs = $this->createMock(IJobList::class);
		$jobs->method('add')->willReturnCallback(function ($job, $argument): void {
			$this->queued[] = [$job, $argument];
		});
		$temp = $this->createMock(ITempManager::class);
		$temp->method('getTemporaryFile')->willReturnCallback(fn () => $this->tempFiles[] = (string)tempnam(sys_get_temp_dir(), 'hb'));
		$this->sync = $this->createMock(SyncService::class);
		$this->sync->method('storeFetched')->willReturnCallback(function (string $user, string $source, FetchResult $result): int {
			$this->saved[] = [$user, $source, $result];
			return count($result->points);
		});
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturnCallback(fn () => $this->now);
		$logger = $this->createMock(LoggerInterface::class);
		$log = function (string $message, array $context = []): void {
			$this->logged[] = strtr($message, array_combine(
				array_map(static fn (string $key): string => '{' . $key . '}', array_keys($context)),
				array_map('strval', array_values($context)),
			));
		};
		$logger->method('info')->willReturnCallback($log);
		$logger->method('warning')->willReturnCallback($log);

		$this->service = new ImportService($appData, $config, $jobs, $temp, $this->sync, $time, $logger);
	}

	protected function tearDown(): void {
		foreach ($this->tempFiles as $file) {
			self::assertFileDoesNotExist($file, 'The file must not stay on the server');
		}
	}

	private const CSV = "Time of Measurement,Weight(kg),Body Fat(%)\n2024.01.15 07:32:10,75.2,21.3\n2024.01.16 07:30:00,75.0,21.1\n";

	public function testASmallFileSentInPiecesIsReadAtOnce(): void {
		self::assertSame(['status' => 'none'], $this->service->status('alice'));
		$upload = $this->service->start('alice');
		$this->service->addChunk('alice', $upload, 0, substr(self::CSV, 0, 30));
		$this->service->addChunk('alice', $upload, 1, substr(self::CSV, 30));
		// The browser did not get the answer and sends the last piece again.
		$this->service->addChunk('alice', $upload, 1, substr(self::CSV, 30));

		$status = $this->service->finish('alice', $upload, true);

		self::assertSame('done', $status['status']);
		self::assertSame('renpho', $status['source']);
		self::assertSame(4, $status['added']);
		self::assertCount(1, $this->saved);
		self::assertSame(['alice', 'renpho'], [$this->saved[0][0], $this->saved[0][1]]);
		self::assertSame(gmmktime(6, 32, 10, 1, 15, 2024), $this->saved[0][2]->points[0]->measuredAt, 'Local times are those of the user');
		self::assertSame([], $this->stored, 'The pieces are erased');
		self::assertSame([], $this->queued);
		// No measure in the log.
		self::assertStringContainsString('import for alice: renpho, 4 values read, 4 added or corrected', $this->logged[0]);
		self::assertStringNotContainsString('75', implode(' ', $this->logged));
		// What the page receives leaves the internal details out.
		self::assertSame(['status', 'source', 'added', 'workouts', 'partial', 'time'], array_keys(ImportController::publicStatus($status)));
	}

	public function testALargeFileIsLeftToABackgroundJob(): void {
		$upload = $this->service->start('alice');
		$xml = '<?xml version="1.0"?><HealthData locale="fr_FR">'
			. '<Record type="HKQuantityTypeIdentifierBodyMass" sourceName="Balance" unit="kg" startDate="2024-01-15 07:00:00 +0100" endDate="2024-01-15 07:00:00 +0100" value="75"/>'
			. '<Record type="HKQuantityTypeIdentifierBodyMass" sourceName="Withings" unit="kg" startDate="2024-01-16 07:00:00 +0100" endDate="2024-01-16 07:00:00 +0100" value="75"/>'
			. '<Record type="HKQuantityTypeIdentifierDietaryCaffeine" sourceName="App" unit="mg" startDate="2024-01-16 07:00:00 +0100" endDate="2024-01-16 07:00:00 +0100" value="80"/>';
		$filler = '<!-- ' . str_repeat('x', 3 * 1024 * 1024) . ' -->';
		$this->service->addChunk('alice', $upload, 0, $xml . $filler);
		$this->service->addChunk('alice', $upload, 1, $filler);
		$this->service->addChunk('alice', $upload, 2, $filler . '</HealthData>');

		$status = $this->service->finish('alice', $upload, false);
		self::assertSame('queued', $status['status']);
		self::assertSame([[ImportJob::class, ['user' => 'alice', 'upload' => $upload]]], $this->queued);
		self::assertSame([], $this->saved);

		// A job for an older upload does nothing.
		$this->service->run('alice', 'another-upload');
		self::assertSame('queued', $this->service->status('alice')['status']);

		$job = new ImportJob($this->createMock(ITimeFactory::class), $this->service);
		$run = new \ReflectionMethod($job, 'run');
		$run->invoke($job, null);
		$run->invoke($job, ['user' => 'alice']);
		self::assertSame('queued', $this->service->status('alice')['status'], 'A job without a full argument does nothing');
		$run->invoke($job, ['user' => 'alice', 'upload' => $upload]);

		$status = $this->service->status('alice');
		self::assertSame('done', $status['status']);
		self::assertSame('apple_health', $status['source']);
		self::assertSame(2, $status['added'], 'The user asked to keep what Withings wrote');
		self::assertSame([], $this->stored);
		self::assertStringContainsString('Kinds left out: HKQuantityTypeIdentifierDietaryCaffeine (1)', $this->logged[0]);
		self::assertStringNotContainsString('Balance', implode(' ', $this->logged));
	}

	public function testAFileThatIsNotUnderstoodIsRefusedAndErased(): void {
		$upload = $this->service->start('alice');
		$this->service->addChunk('alice', $upload, 0, "name,email\nAlice,alice@example.org\n");
		$status = $this->service->finish('alice', $upload, true);

		self::assertSame(['status' => 'failed', 'error' => 'unknown_format', 'time' => $this->now], $status);
		self::assertSame([], $this->stored);
		self::assertSame([], $this->saved);
		self::assertStringNotContainsString('example.org', implode(' ', $this->logged));
	}

	public function testAFailureWhileStoringIsReportedWithoutItsMessage(): void {
		$this->sync->method('storeFetched')->willThrowException(new \RuntimeException('duplicate entry 75.2 for alice'));
		$sync = $this->createMock(SyncService::class);
		$sync->method('storeFetched')->willThrowException(new \RuntimeException('duplicate entry 75.2'));
		$upload = $this->service->start('alice');
		$this->service->addChunk('alice', $upload, 0, self::CSV);
		// Swap the store for one that fails.
		(new \ReflectionProperty(ImportService::class, 'sync'))->setValue($this->service, $sync);

		self::assertSame('failed', $this->service->finish('alice', $upload, true)['status']);
		self::assertSame('error', $this->service->status('alice')['error']);
		self::assertStringContainsString('RuntimeException', $this->logged[0]);
		self::assertStringNotContainsString('75.2', $this->logged[0]);
	}

	public function testPiecesMustComeInOrderForTheRightUpload(): void {
		$upload = $this->service->start('alice');
		$this->service->addChunk('alice', $upload, 0, 'a');
		foreach ([[$upload, 2, 'b'], ['other', 1, 'b'], [$upload, 1, ''], [$upload, 1, str_repeat('x', 7 * 1024 * 1024)]] as [$id, $index, $data]) {
			try {
				$this->service->addChunk('alice', $id, $index, $data);
				self::fail('Accepted');
			} catch (ImportException) {
				self::assertCount(1, $this->stored);
			}
		}
		// Another user cannot add to it, nor finish it.
		$this->expectException(ImportException::class);
		$this->service->finish('bob', $upload, true);
	}

	public function testANewUploadReplacesTheOldOneAndALostImportIsReported(): void {
		$first = $this->service->start('alice');
		$this->service->addChunk('alice', $first, 0, 'old');
		$second = $this->service->start('alice');
		self::assertNotSame($first, $second);
		self::assertSame([], $this->stored);

		$this->service->addChunk('alice', $second, 0, self::CSV);
		$this->now += 7 * 3600;
		self::assertSame('interrupted', $this->service->status('alice')['error']);

		$this->service->forget('alice');
		self::assertSame(['status' => 'none'], $this->service->status('alice'));
	}

	public function testOnlyImportedSourcesCanBeErasedFromTheImportPage(): void {
		$measures = $this->createMock(MeasureMapper::class);
		$measures->expects(self::once())->method('deleteForUser')->with('alice', 'apple_health')->willReturn(12);
		$workouts = $this->createMock(WorkoutMapper::class);
		$workouts->expects(self::once())->method('deleteForUser')->with('alice', 'apple_health');
		$controller = new ImportController($this->createMock(IRequest::class), 'alice', $this->service, $measures, $workouts);

		self::assertSame(404, $controller->delete('withings')->getStatus());
		self::assertSame(['status' => 'ok', 'deleted' => 12], $controller->delete('apple_health')->getData());
		self::assertSame(401, (new ImportController($this->createMock(IRequest::class), null, $this->service, $measures, $workouts))->start()->getStatus());
	}
}
