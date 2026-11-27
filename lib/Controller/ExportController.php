<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Controller;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Service\WorkoutReader;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataDownloadResponse;
use OCP\AppFramework\Http\Response;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;

/**
 * Full export in open formats, so that nobody is ever locked in.
 */
class ExportController extends Controller {
	private const CHUNK = 2000;

	public function __construct(
		IRequest $request,
		private ?string $userId,
		private MeasureMapper $measures,
		private WorkoutReader $workouts,
		private ITimeFactory $time,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Read-only download started by a plain link, hence no CSRF token.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function download(string $format): Response {
		if ($this->userId === null) {
			return new Response(Http::STATUS_UNAUTHORIZED);
		}
		$rows = [];
		for ($offset = 0; ; $offset += self::CHUNK) {
			$chunk = $this->measures->findForUser($this->userId, null, null, null, self::CHUNK, $offset);
			foreach ($chunk as $measure) {
				$rows[] = $measure->toPublicArray();
			}
			if (count($chunk) < self::CHUNK) {
				break;
			}
		}
		$stamp = gmdate('Ymd', $this->time->getTime());

		if ($format === 'json') {
			// Sport and name of the workouts. Their figures are also among
			// the measures; the CSV file holds the measures only.
			$workouts = [];
			for ($offset = 0; ; $offset += self::CHUNK) {
				$chunk = $this->workouts->list($this->userId, null, null, self::CHUNK, $offset);
				foreach ($chunk as $workout) {
					$workouts[] = WorkoutReader::toPublicArray($workout);
				}
				if (count($chunk) < self::CHUNK) {
					break;
				}
			}
			$json = json_encode([
				'format' => 'healthbridge-export',
				'version' => 1,
				'exported_at' => gmdate('Y-m-d\TH:i:s\Z', $this->time->getTime()),
				'measures' => $rows,
				'workouts' => $workouts,
			], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
			return new DataDownloadResponse($json, "healthbridge-$stamp.json", 'application/json');
		}
		if ($format === 'csv') {
			$out = fopen('php://temp', 'w+');
			fputcsv($out, ['measured_at', 'type', 'value', 'unit', 'provider'], ',', '"', '');
			foreach ($rows as $row) {
				fputcsv($out, [$row['measured_at'], $row['type'], $row['value'], $row['unit'], $row['provider']], ',', '"', '');
			}
			rewind($out);
			$csv = (string)stream_get_contents($out);
			fclose($out);
			return new DataDownloadResponse($csv, "healthbridge-$stamp.csv", 'text/csv');
		}
		return new Response(Http::STATUS_NOT_FOUND);
	}
}
