<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Service;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\BackgroundJob\GadgetbridgeCheckJob;
use OCA\HealthBridge\Import\GadgetbridgeReader;
use OCA\HealthBridge\Import\ImportException;
use OCA\HealthBridge\Model\FetchResult;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJobList;
use OCP\Config\IUserConfig;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\ITempManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Follows the database that the Gadgetbridge app exports into the files of
 * a user. Gadgetbridge writes the whole database again at each export, at
 * the same place; each time the file has changed, it is read again. The
 * first reading brings the whole history, the next ones what is new.
 *
 * The file is only read. It stays where the user put it.
 */
class GadgetbridgeWatcher {
	private const KEY_PATH = 'gadgetbridge_path';
	private const KEY_WATCH = 'gadgetbridge_watch';
	private const KEY_STATE = 'gadgetbridge_state';
	private const MAX_BYTES = 4 * 1024 * 1024 * 1024;
	/** A file that changed less than this long ago may still be arriving. */
	private const SETTLE = 120;

	public function __construct(
		private IRootFolder $root,
		private IUserConfig $userConfig,
		private IJobList $jobs,
		private ITempManager $temp,
		private ImportService $imports,
		private SyncService $sync,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
	}

	/** Place of the file or of its folder in the files of the user; empty when nothing is followed. */
	public function path(string $userId): string {
		return $this->userConfig->getValueString($userId, Application::APP_ID, self::KEY_PATH, '');
	}

	/**
	 * @return array{status: string, time?: int, added?: int, workouts?: int, partial?: bool, error?: string, fileTime?: int, fileSize?: int}
	 *         status is one of none, waiting, done, failed
	 */
	public function state(string $userId): array {
		$state = json_decode($this->userConfig->getValueString($userId, Application::APP_ID, self::KEY_STATE, ''), true);
		if (!is_array($state) || !is_string($state['status'] ?? null)) {
			return ['status' => 'none'];
		}
		return $state;
	}

	/**
	 * Start following a file or a folder, or stop with an empty path.
	 *
	 * @throws ImportException MISSING when nothing is at that place
	 */
	public function follow(string $userId, string $path): void {
		$path = self::clean($path);
		if ($path === '') {
			$this->forget($userId);
			return;
		}
		$this->find($userId, $path);
		$this->userConfig->setValueString($userId, Application::APP_ID, self::KEY_PATH, $path);
		$this->userConfig->setValueString($userId, Application::APP_ID, self::KEY_WATCH, '1');
		$this->queue($userId);
	}

	/** Stop following. What was already read is kept. */
	public function forget(string $userId): void {
		foreach ([self::KEY_PATH, self::KEY_WATCH, self::KEY_STATE] as $key) {
			$this->userConfig->deleteUserConfig($userId, Application::APP_ID, $key);
		}
	}

	/** Read the file at the next round of the background jobs, changed or not. */
	public function queue(string $userId): void {
		if ($this->path($userId) === '') {
			return;
		}
		$this->save($userId, ['status' => 'waiting']);
		$this->jobs->add(GadgetbridgeCheckJob::class, ['user' => $userId]);
	}

	/**
	 * @return list<string> users who follow a file
	 */
	public function users(): array {
		$users = [];
		foreach ($this->userConfig->searchUsersByValueString(Application::APP_ID, self::KEY_WATCH, '1') as $userId) {
			$users[] = (string)$userId;
		}
		return $users;
	}

	/**
	 * Read the file of a user if it changed since the last reading.
	 * Never throws: the outcome is in state().
	 *
	 * @param bool $force read it even if it did not change
	 */
	public function check(string $userId, bool $force = false): void {
		$path = $this->path($userId);
		if ($path === '') {
			return;
		}
		$previous = $this->state($userId);
		$local = null;
		$seen = [];
		try {
			if (!GadgetbridgeReader::available()) {
				throw new ImportException(ImportException::NO_SQLITE);
			}
			$file = $this->find($userId, $path);
			$seen = ['fileTime' => $file->getMTime(), 'fileSize' => (int)$file->getSize()];
			$same = ($previous['fileTime'] ?? null) === $seen['fileTime'] && ($previous['fileSize'] ?? null) === $seen['fileSize'];
			if ($same && !$force && $previous['status'] !== 'waiting') {
				return;
			}
			if (!$force && $this->time->getTime() - $seen['fileTime'] < self::SETTLE) {
				// Probably still arriving from the phone: the next round will read it.
				return;
			}
			if ($seen['fileSize'] > self::MAX_BYTES) {
				throw new ImportException(ImportException::TOO_LARGE);
			}
			$local = $this->copy($file);
			if (!GadgetbridgeReader::recognizes((string)file_get_contents($local, false, null, 0, 100))) {
				throw new ImportException(ImportException::UNKNOWN_FORMAT);
			}
			$parsed = (new GadgetbridgeReader())->read($local, $this->imports->timeZone($userId));
			$added = $this->sync->storeFetched($userId, $parsed->source, new FetchResult($parsed->points, 0, null, $parsed->workouts));
			$this->save($userId, $seen + [
				'status' => 'done',
				'added' => $added,
				'workouts' => count($parsed->workouts),
				'partial' => $parsed->partial,
			]);
			// Names of tables only: never a value, never the name of a device or of a file.
			$this->logger->info('Health Bridge: Gadgetbridge file of {user} read: {read} values, {added} added or corrected, {workouts} workouts{partial}. Tables left out: {unread}', [
				'app' => Application::APP_ID,
				'user' => $userId,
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
			// With the time and the size, a file that cannot be read is not tried again until it changes.
			$this->save($userId, ($error === ImportException::NO_SQLITE ? [] : $seen) + ['status' => 'failed', 'error' => $error]);
			// The message of another error may quote the file: keep its class only.
			$this->logger->warning('Health Bridge: Gadgetbridge file of {user} not read: {reason}', [
				'app' => Application::APP_ID,
				'user' => $userId,
				'reason' => $e instanceof ImportException ? $error : $e::class,
			]);
		} finally {
			if ($local !== null) {
				@unlink($local);
			}
		}
	}

	/** Without spaces around, without slashes at the ends. */
	public static function clean(string $path): string {
		return trim(str_replace('\\', '/', trim($path)), '/');
	}

	/**
	 * The file to read: the one named, or the most recent database of the folder named.
	 *
	 * @throws ImportException
	 */
	private function find(string $userId, string $path): File {
		if (strlen($path) > 1000 || in_array('..', explode('/', $path), true)) {
			throw new ImportException(ImportException::MISSING);
		}
		try {
			$node = $this->root->getUserFolder($userId)->get($path);
		} catch (Throwable) {
			throw new ImportException(ImportException::MISSING);
		}
		if ($node instanceof File) {
			return $node;
		}
		$newest = null;
		if ($node instanceof Folder) {
			foreach ($node->getDirectoryListing() as $child) {
				if ($child instanceof File && self::looksLikeADatabase($child) && ($newest === null || $child->getMTime() > $newest->getMTime())) {
					$newest = $child;
				}
			}
		}
		if ($newest === null) {
			throw new ImportException(ImportException::MISSING);
		}
		return $newest;
	}

	private static function looksLikeADatabase(Node $node): bool {
		$name = strtolower($node->getName());
		return str_ends_with($name, '.db') || str_ends_with($name, '.sqlite') || $name === 'gadgetbridge';
	}

	/**
	 * A local copy: SQLite needs a real file, and the files of a user may be
	 * encrypted or kept on another machine.
	 *
	 * @throws ImportException
	 */
	private function copy(File $file): string {
		$local = $this->temp->getTemporaryFile('.healthbridge');
		$in = $file->fopen('r');
		$out = $local === false ? false : fopen($local, 'wb');
		if ($local === false || !is_resource($in) || $out === false) {
			throw new ImportException(ImportException::UNREADABLE);
		}
		$copied = stream_copy_to_stream($in, $out);
		fclose($in);
		fclose($out);
		if ($copied === false) {
			@unlink($local);
			throw new ImportException(ImportException::UNREADABLE);
		}
		return $local;
	}

	/**
	 * @param array<string, mixed> $state
	 */
	private function save(string $userId, array $state): void {
		$state['time'] = $this->time->getTime();
		$this->userConfig->setValueString($userId, Application::APP_ID, self::KEY_STATE, json_encode($state, JSON_THROW_ON_ERROR));
	}
}
