<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Service;

use DateTimeZone;
use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\BackgroundJob\ImportJob;
use OCA\HealthBridge\Import\AppleHealthReader;
use OCA\HealthBridge\Import\GadgetbridgeReader;
use OCA\HealthBridge\Import\ImportException;
use OCA\HealthBridge\Import\ParsedFile;
use OCA\HealthBridge\Import\RenphoCsvReader;
use OCA\HealthBridge\Model\FetchResult;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Import of a file sent by the user.
 *
 * The browser sends the file in pieces, so that no limit on the size of a
 * request gets in the way. A small file is read at once; a large one is
 * read by a background job, since it can take minutes. One import at a
 * time per user: starting a new one drops the pieces of the previous one.
 */
class ImportService {
	/** Size of a piece the browser is asked to send, and the most that is accepted. */
	public const CHUNK_BYTES = 4 * 1024 * 1024;
	private const MAX_CHUNK_BYTES = 6 * 1024 * 1024;
	private const MAX_CHUNKS = 1500;
	/** Up to this size, a file is read while the user waits. */
	private const INLINE_BYTES = 8 * 1024 * 1024;
	/** An import that has not moved for this long is taken as lost. */
	private const STALE_AFTER = 6 * 3600;

	private const KEY = 'import';

	public function __construct(
		private IAppData $appData,
		private IUserConfig $userConfig,
		private IJobList $jobs,
		private ITempManager $temp,
		private SyncService $sync,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Where the import of a user stands.
	 *
	 * @return array{status: string, upload?: string, chunks?: int, bytes?: int, skip?: bool, time?: int,
	 *               source?: string, added?: int, workouts?: int, partial?: bool, error?: string}
	 *         status is one of none, uploading, queued, running, done, failed
	 */
	public function status(string $userId): array {
		$state = json_decode($this->userConfig->getValueString($userId, Application::APP_ID, self::KEY, ''), true);
		if (!is_array($state) || !is_string($state['status'] ?? null)) {
			return ['status' => 'none'];
		}
		$pending = in_array($state['status'], ['uploading', 'queued', 'running'], true);
		if ($pending && $this->time->getTime() - (int)($state['time'] ?? 0) > self::STALE_AFTER) {
			return ['status' => 'failed', 'error' => 'interrupted', 'time' => (int)($state['time'] ?? 0)];
		}
		return $state;
	}

	/**
	 * Get ready to receive a file.
	 *
	 * @return string id of the upload, to give back with each piece
	 */
	public function start(string $userId): string {
		$this->dropChunks($userId);
		$upload = bin2hex(random_bytes(12));
		$this->save($userId, ['status' => 'uploading', 'upload' => $upload, 'chunks' => 0, 'bytes' => 0]);
		return $upload;
	}

	/**
	 * Keep one piece. Pieces come in order, starting at 0.
	 *
	 * @throws ImportException
	 */
	public function addChunk(string $userId, string $upload, int $index, string $data): void {
		$state = $this->status($userId);
		if ($state['status'] !== 'uploading' || ($state['upload'] ?? '') !== $upload) {
			throw new ImportException(ImportException::UNREADABLE);
		}
		if ($index === ($state['chunks'] ?? 0) - 1) {
			// The browser sends a piece again when it did not get our answer.
			return;
		}
		if ($index !== ($state['chunks'] ?? -1)) {
			throw new ImportException(ImportException::UNREADABLE);
		}
		if ($data === '' || strlen($data) > self::MAX_CHUNK_BYTES || $index >= self::MAX_CHUNKS) {
			throw new ImportException(ImportException::TOO_LARGE);
		}
		$this->folder($userId, true)->newFile(self::chunkName($upload, $index), $data);
		$state['chunks'] = $index + 1;
		$state['bytes'] = (int)($state['bytes'] ?? 0) + strlen($data);
		$this->save($userId, $state);
	}

	/**
	 * Every piece has arrived: read the file now if it is small, later if it is large.
	 *
	 * @return array<string, mixed> the status, as status() gives it
	 * @throws ImportException
	 */
	public function finish(string $userId, string $upload, bool $skipConnected): array {
		$state = $this->status($userId);
		if ($state['status'] !== 'uploading' || ($state['upload'] ?? '') !== $upload || ($state['chunks'] ?? 0) < 1) {
			throw new ImportException(ImportException::UNREADABLE);
		}
		$state['status'] = 'queued';
		$state['skip'] = $skipConnected;
		$this->save($userId, $state);
		if (($state['bytes'] ?? 0) <= self::INLINE_BYTES) {
			$this->run($userId, $upload);
		} else {
			$this->jobs->add(ImportJob::class, ['user' => $userId, 'upload' => $upload]);
		}
		return $this->status($userId);
	}

	/**
	 * Read the file that was received and store what it holds. Never throws:
	 * the outcome is in status().
	 */
	public function run(string $userId, string $upload): void {
		$state = $this->status($userId);
		if ($state['status'] !== 'queued' || ($state['upload'] ?? '') !== $upload) {
			return;
		}
		$state['status'] = 'running';
		$this->save($userId, $state);

		$path = null;
		try {
			$path = $this->assemble($userId, $upload, (int)($state['chunks'] ?? 0));
			$parsed = $this->parse($userId, $path, (bool)($state['skip'] ?? true));
			$added = $this->sync->storeFetched($userId, $parsed->source, new FetchResult($parsed->points, 0, null, $parsed->workouts));
			$this->save($userId, [
				'status' => 'done',
				'source' => $parsed->source,
				'added' => $added,
				'workouts' => count($parsed->workouts),
				'partial' => $parsed->partial,
			]);
			// Names of kinds of data only: never a value, never the name of a device.
			$this->logger->info('Health Bridge: import for {user}: {source}, {read} values read, {added} added or corrected, {workouts} workouts{partial}. Kinds left out: {unread}', [
				'app' => Application::APP_ID,
				'user' => $userId,
				'source' => $parsed->source,
				'read' => count($parsed->points),
				'added' => $added,
				'workouts' => count($parsed->workouts),
				'partial' => $parsed->partial ? ', damaged file read in part' : '',
				'unread' => $parsed->unread === [] ? 'none' : implode(', ', array_map(
					static fn (string $name, int $count): string => $name . ' (' . $count . ')',
					array_keys(array_slice($parsed->unread, 0, 60, true)), array_slice($parsed->unread, 0, 60),
				)),
			]);
		} catch (Throwable $e) {
			$error = $e instanceof ImportException ? $e->getMessage() : 'error';
			$this->save($userId, ['status' => 'failed', 'error' => $error]);
			// The message of another error may quote the file: keep its class only.
			$this->logger->warning('Health Bridge: import failed for {user}: {reason}', [
				'app' => Application::APP_ID,
				'user' => $userId,
				'reason' => $e instanceof ImportException ? $error : $e::class,
			]);
		} finally {
			if ($path !== null) {
				@unlink($path);
			}
			$this->dropChunks($userId);
		}
	}

	/** Forget the import of a user: its pieces and its status. */
	public function forget(string $userId): void {
		$this->dropChunks($userId);
		$this->userConfig->deleteUserConfig($userId, Application::APP_ID, self::KEY);
	}

	/**
	 * Read a local file, whatever its kind.
	 *
	 * @throws ImportException
	 */
	public function parse(string $userId, string $path, bool $skipConnected): ParsedFile {
		$head = (string)file_get_contents($path, false, null, 0, 65536);
		if (AppleHealthReader::recognizes($head)) {
			return (new AppleHealthReader())->read($path, $skipConnected);
		}
		if (GadgetbridgeReader::recognizes($head)) {
			return (new GadgetbridgeReader())->read($path, $this->timeZone($userId));
		}
		if (RenphoCsvReader::recognizes($head)) {
			return (new RenphoCsvReader())->read($path, $this->timeZone($userId));
		}
		throw new ImportException(ImportException::UNKNOWN_FORMAT);
	}

	/** Time zone the user chose in Nextcloud, for files that give local times. */
	public function timeZone(string $userId): DateTimeZone {
		try {
			return new DateTimeZone($this->userConfig->getValueString($userId, 'core', 'timezone', 'UTC'));
		} catch (Throwable) {
			return new DateTimeZone('UTC');
		}
	}

	/**
	 * Put the pieces back together in a local file.
	 *
	 * @throws ImportException
	 */
	private function assemble(string $userId, string $upload, int $chunks): string {
		$path = $this->temp->getTemporaryFile('.healthbridge');
		$out = $path === false ? false : fopen($path, 'wb');
		if ($path === false || $out === false) {
			throw new ImportException(ImportException::UNREADABLE);
		}
		try {
			$folder = $this->folder($userId, false);
			for ($index = 0; $index < $chunks; $index++) {
				$in = $folder->getFile(self::chunkName($upload, $index))->read();
				if (!is_resource($in) || stream_copy_to_stream($in, $out) === false) {
					throw new ImportException(ImportException::UNREADABLE);
				}
				fclose($in);
			}
		} catch (NotFoundException) {
			@unlink($path);
			throw new ImportException(ImportException::UNREADABLE);
		} finally {
			fclose($out);
		}
		return $path;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private function save(string $userId, array $state): void {
		$state['time'] = $this->time->getTime();
		$this->userConfig->setValueString($userId, Application::APP_ID, self::KEY, json_encode($state, JSON_THROW_ON_ERROR));
	}

	private function dropChunks(string $userId): void {
		try {
			$this->folder($userId, false)->delete();
		} catch (Throwable) {
			// Nothing was there.
		}
	}

	/**
	 * @throws NotFoundException
	 */
	private function folder(string $userId, bool $create): ISimpleFolder {
		// A user id may hold characters a folder name cannot.
		$name = 'import-' . sha1($userId);
		try {
			return $this->appData->getFolder($name);
		} catch (NotFoundException $e) {
			if (!$create) {
				throw $e;
			}
			return $this->appData->newFolder($name);
		}
	}

	private static function chunkName(string $upload, int $index): string {
		return $upload . '-' . $index;
	}
}
