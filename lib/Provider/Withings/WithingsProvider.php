<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Provider\Withings;

use OCA\HealthBridge\Model\FetchResult;
use OCA\HealthBridge\Model\MeasurePoint;
use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Model\TokenSet;
use OCA\HealthBridge\Provider\IOAuthProvider;
use OCA\HealthBridge\Provider\ProviderException;
use OCA\HealthBridge\Service\ProviderConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClientService;
use SensitiveParameter;
use Throwable;

/**
 * Withings Public API (OAuth 2.0 web flow).
 *
 * Reference: https://developer.withings.com/api-reference
 * The instance talks to Withings directly, over HTTPS only.
 */
class WithingsProvider implements IOAuthProvider {
	public const ID = 'withings';

	private const AUTHORIZE_URL = 'https://account.withings.com/oauth2_user/authorize2';
	private const TOKEN_URL = 'https://wbsapi.withings.net/v2/oauth2';
	private const MEASURE_URL = 'https://wbsapi.withings.net/measure';
	private const ACTIVITY_URL = 'https://wbsapi.withings.net/v2/measure';
	private const SLEEP_URL = 'https://wbsapi.withings.net/v2/sleep';

	/** Punctual measurements: weight, blood pressure, temperature... */
	public const SCOPE_METRICS = 'user.metrics';

	/** Daily activity and sleep summaries. */
	public const SCOPE_ACTIVITY = 'user.activity';

	/** Hard stop against an endless pagination. */
	private const MAX_PAGES = 200;

	/** @var array<int, string> Withings measure code => Health Bridge type */
	public const TYPE_MAP = [
		1 => MeasureType::WEIGHT,
		4 => MeasureType::HEIGHT,
		5 => MeasureType::FAT_FREE_MASS,
		6 => MeasureType::FAT_RATIO,
		8 => MeasureType::FAT_MASS,
		9 => MeasureType::BP_DIASTOLIC,
		10 => MeasureType::BP_SYSTOLIC,
		11 => MeasureType::HEART_RATE,
		12 => MeasureType::TEMPERATURE,
		54 => MeasureType::SPO2,
		71 => MeasureType::BODY_TEMPERATURE,
		73 => MeasureType::SKIN_TEMPERATURE,
		76 => MeasureType::MUSCLE_MASS,
		77 => MeasureType::HYDRATION,
		88 => MeasureType::BONE_MASS,
		91 => MeasureType::PULSE_WAVE_VELOCITY,
		123 => MeasureType::VO2_MAX,
		140 => MeasureType::VASCULAR_AGE,
	];

	/**
	 * Fields of a daily activity summary. Durations are seconds, distance
	 * is meters, calories are kcal. "elevation" is a number of floors.
	 *
	 * @var array<string, string> Withings field => Health Bridge type
	 */
	public const ACTIVITY_MAP = [
		'steps' => MeasureType::STEPS,
		'distance' => MeasureType::DISTANCE,
		'elevation' => MeasureType::FLOORS_CLIMBED,
		'calories' => MeasureType::ACTIVE_CALORIES,
		'totalcalories' => MeasureType::TOTAL_CALORIES,
		'soft' => MeasureType::ACTIVITY_LIGHT_DURATION,
		'moderate' => MeasureType::ACTIVITY_MODERATE_DURATION,
		'intense' => MeasureType::ACTIVITY_INTENSE_DURATION,
		'hr_average' => MeasureType::HEART_RATE_DAY_AVG,
		'hr_min' => MeasureType::HEART_RATE_DAY_MIN,
		'hr_max' => MeasureType::HEART_RATE_DAY_MAX,
	];

	/**
	 * Fields of a sleep summary. Durations are seconds.
	 *
	 * @var array<string, string> Withings field => Health Bridge type
	 */
	public const SLEEP_MAP = [
		'total_sleep_time' => MeasureType::SLEEP_DURATION,
		'total_timeinbed' => MeasureType::SLEEP_TIME_IN_BED,
		'lightsleepduration' => MeasureType::SLEEP_LIGHT_DURATION,
		'deepsleepduration' => MeasureType::SLEEP_DEEP_DURATION,
		'remsleepduration' => MeasureType::SLEEP_REM_DURATION,
		'wakeupduration' => MeasureType::SLEEP_AWAKE_DURATION,
		'sleep_latency' => MeasureType::SLEEP_LATENCY,
		'wakeupcount' => MeasureType::SLEEP_WAKEUPS,
		'sleep_score' => MeasureType::SLEEP_SCORE,
		'snoring' => MeasureType::SNORING_DURATION,
		'hr_average' => MeasureType::HEART_RATE_SLEEP_AVG,
		'hr_min' => MeasureType::HEART_RATE_SLEEP_MIN,
		'hr_max' => MeasureType::HEART_RATE_SLEEP_MAX,
		'rr_average' => MeasureType::RESPIRATORY_RATE_SLEEP_AVG,
	];

	/** A heart or respiratory rate of zero means "not measured". */
	private const ZERO_MEANS_ABSENT = [
		'hr_average', 'hr_min', 'hr_max', 'rr_average', 'sleep_score',
	];

	public function __construct(
		private IClientService $clientService,
		private ProviderConfig $config,
		private ITimeFactory $time,
	) {
	}

	public function getId(): string {
		return self::ID;
	}

	public function getName(): string {
		return 'Withings';
	}

	public function isConfigured(): bool {
		return $this->config->getClientId(self::ID) !== '' && $this->config->getClientSecret(self::ID) !== '';
	}

	public function getScopes(): array {
		return [self::SCOPE_METRICS, self::SCOPE_ACTIVITY];
	}

	public function getAuthorizationUrl(string $state, string $redirectUri): string {
		return self::AUTHORIZE_URL . '?' . http_build_query([
			'response_type' => 'code',
			'client_id' => $this->config->getClientId(self::ID),
			'scope' => implode(',', $this->getScopes()),
			'redirect_uri' => $redirectUri,
			'state' => $state,
		]);
	}

	public function exchangeCode(#[SensitiveParameter] string $code, string $redirectUri): TokenSet {
		return $this->requestToken([
			'grant_type' => 'authorization_code',
			'code' => $code,
			'redirect_uri' => $redirectUri,
		]);
	}

	public function refresh(#[SensitiveParameter] string $refreshToken): TokenSet {
		return $this->requestToken([
			'grant_type' => 'refresh_token',
			'refresh_token' => $refreshToken,
		]);
	}

	public function fetchMeasures(#[SensitiveParameter] string $accessToken, int $cursor, array $grantedScopes): FetchResult {
		$points = [];
		$newCursor = $cursor;

		// 1. Punctual measurements. Their answer carries the server time,
		//    which becomes the next cursor: whatever changes after it during
		//    the following calls is simply fetched again on the next run.
		$this->eachPage(self::MEASURE_URL, [
			'action' => 'getmeas',
			'meastypes' => implode(',', array_keys(self::TYPE_MAP)),
			'category' => 1, // real measures, not user objectives
			'lastupdate' => $cursor,
		], $accessToken, function (array $body) use (&$points, &$newCursor): void {
			foreach ($this->rows($body, 'measuregrps') as $group) {
				array_push($points, ...$this->parseGroup($group));
			}
			if (isset($body['updatetime']) && is_numeric($body['updatetime'])) {
				$newCursor = max($newCursor, (int)$body['updatetime']);
			}
		});

		if (!in_array(self::SCOPE_ACTIVITY, $grantedScopes, true)) {
			// The user connected before activity and sleep were supported.
			return new FetchResult($points, $newCursor);
		}

		// 2. Daily activity. Withings may return several rows for one day
		//    (watch and phone): keep one per day.
		$days = [];
		$this->eachPage(self::ACTIVITY_URL, [
			'action' => 'getactivity',
			'lastupdate' => $cursor,
			'data_fields' => implode(',', array_keys(self::ACTIVITY_MAP)),
		], $accessToken, function (array $body) use (&$days): void {
			foreach ($this->rows($body, 'activities') as $row) {
				$date = $row['date'] ?? null;
				if (!is_string($date) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
					continue;
				}
				if (!isset($days[$date]) || self::isBetterActivity($row, $days[$date])) {
					$days[$date] = $row;
				}
			}
		});
		foreach ($days as $date => $row) {
			array_push($points, ...$this->parseActivity((string)$date, $row));
		}

		// 3. Sleep summaries.
		$this->eachPage(self::SLEEP_URL, [
			'action' => 'getsummary',
			'lastupdate' => $cursor,
			'data_fields' => implode(',', array_merge(array_keys(self::SLEEP_MAP), ['asleepduration'])),
		], $accessToken, function (array $body) use (&$points): void {
			foreach ($this->rows($body, 'series') as $row) {
				array_push($points, ...$this->parseSleep($row));
			}
		});

		return new FetchResult($points, $newCursor);
	}

	/**
	 * Call a paginated service and hand the body of every page to $onPage.
	 *
	 * @param array<string, scalar> $params
	 * @param callable(array<string, mixed>): void $onPage
	 */
	private function eachPage(string $url, array $params, #[SensitiveParameter] string $accessToken, callable $onPage): void {
		for ($page = 0; $page < self::MAX_PAGES; $page++) {
			$body = $this->call($url, $params, $accessToken);
			$onPage($body);
			if (empty($body['more']) || !isset($body['offset'])) {
				return;
			}
			$params['offset'] = (int)$body['offset'];
		}
		throw new ProviderException('Withings: too many pages', ProviderException::UNEXPECTED);
	}

	/**
	 * @param array<string, mixed> $body
	 * @return list<array<string, mixed>>
	 */
	private function rows(array $body, string $key): array {
		$rows = [];
		foreach ((is_array($body[$key] ?? null) ? $body[$key] : []) as $row) {
			if (is_array($row)) {
				$rows[] = $row;
			}
		}
		return $rows;
	}

	/**
	 * A row tracked by a device wins over one estimated by the phone; then
	 * the row with more steps wins.
	 *
	 * @param array<string, mixed> $candidate
	 * @param array<string, mixed> $current
	 */
	private static function isBetterActivity(array $candidate, array $current): bool {
		$rank = static fn (array $row): array => [
			empty($row['is_tracker']) ? 0 : 1,
			is_numeric($row['steps'] ?? null) ? (float)$row['steps'] : 0.0,
		];
		return $rank($candidate) > $rank($current);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return list<MeasurePoint>
	 */
	private function parseActivity(string $date, array $row): array {
		// A daily total has no instant. Noon in the time zone of the day
		// keeps the right calendar date whatever zone it is later read in.
		try {
			$zone = new \DateTimeZone(is_string($row['timezone'] ?? null) ? $row['timezone'] : 'UTC');
		} catch (Throwable) {
			$zone = new \DateTimeZone('UTC');
		}
		$noon = (new \DateTimeImmutable($date . ' 12:00:00', $zone))->getTimestamp();

		return $this->parseFields('activity:' . $date, $row, self::ACTIVITY_MAP, $noon);
	}

	/**
	 * @param array<string, mixed> $row
	 * @return list<MeasurePoint>
	 */
	private function parseSleep(array $row): array {
		if (!isset($row['id'], $row['enddate']) || !is_numeric($row['enddate']) || !is_array($row['data'] ?? null)) {
			return [];
		}
		$data = $row['data'];
		// Nights entered by hand or by another app have no sleep stages.
		if (!is_numeric($data['total_sleep_time'] ?? null) && is_numeric($data['asleepduration'] ?? null)) {
			$data['total_sleep_time'] = $data['asleepduration'];
		}
		return $this->parseFields('sleep:' . $row['id'], $data, self::SLEEP_MAP, (int)$row['enddate']);
	}

	/**
	 * @param array<string, mixed> $values
	 * @param array<string, string> $map Withings field => Health Bridge type
	 * @return list<MeasurePoint>
	 */
	private function parseFields(string $externalId, array $values, array $map, int $measuredAt): array {
		$points = [];
		foreach ($map as $field => $type) {
			$value = $values[$field] ?? null;
			if (!is_numeric($value) || (float)$value < 0) {
				continue;
			}
			if ((float)$value === 0.0 && in_array($field, self::ZERO_MEANS_ABSENT, true)) {
				continue;
			}
			$points[] = new MeasurePoint($externalId, $type, round((float)$value, 3), MeasureType::UNITS[$type], $measuredAt);
		}
		return $points;
	}

	/**
	 * @param array<string, mixed> $group
	 * @return list<MeasurePoint>
	 */
	private function parseGroup(array $group): array {
		if (!isset($group['grpid'], $group['date']) || !is_array($group['measures'] ?? null)) {
			return [];
		}
		$points = [];
		foreach ($group['measures'] as $measure) {
			if (!is_array($measure) || !isset($measure['type'], $measure['value'], $measure['unit'])) {
				continue;
			}
			$type = self::TYPE_MAP[(int)$measure['type']] ?? null;
			if ($type === null) {
				continue;
			}
			// Withings sends an integer and a power of ten: 72400 and -3 mean 72.4.
			$exponent = (int)$measure['unit'];
			$value = round((float)$measure['value'] * (10 ** $exponent), max(0, -$exponent));
			$points[] = new MeasurePoint(
				(string)$group['grpid'],
				$type,
				$value,
				MeasureType::UNITS[$type],
				(int)$group['date'],
			);
		}
		return $points;
	}

	/**
	 * @param array<string, string> $grant
	 */
	private function requestToken(#[SensitiveParameter] array $grant): TokenSet {
		if (!$this->isConfigured()) {
			throw new ProviderException('Withings is not configured', ProviderException::NOT_CONFIGURED);
		}
		$body = $this->call(self::TOKEN_URL, array_merge([
			'action' => 'requesttoken',
			'client_id' => $this->config->getClientId(self::ID),
			'client_secret' => $this->config->getClientSecret(self::ID),
		], $grant));

		if (!is_string($body['access_token'] ?? null) || !is_string($body['refresh_token'] ?? null)) {
			throw new ProviderException('Withings: token response is incomplete', ProviderException::UNEXPECTED);
		}
		return new TokenSet(
			$body['access_token'],
			$body['refresh_token'],
			$this->time->getTime() + (int)($body['expires_in'] ?? 0),
			is_string($body['scope'] ?? null) ? $body['scope'] : '',
			isset($body['userid']) ? (string)$body['userid'] : null,
		);
	}

	/**
	 * @param array<string, scalar> $params
	 * @return array<string, mixed> the "body" member of the Withings answer
	 */
	private function call(string $url, #[SensitiveParameter] array $params, #[SensitiveParameter] ?string $accessToken = null): array {
		$headers = ['Content-Type' => 'application/x-www-form-urlencoded'];
		if ($accessToken !== null) {
			$headers['Authorization'] = 'Bearer ' . $accessToken;
		}
		try {
			$response = $this->clientService->newClient()->post($url, [
				'body' => http_build_query($params),
				'headers' => $headers,
				'timeout' => 30,
			]);
			$raw = $response->getBody();
			$json = json_decode(is_string($raw) ? $raw : '', true);
		} catch (Throwable $e) {
			// The original message may echo the request: keep only its class.
			throw new ProviderException('Withings: request failed (' . $e::class . ')', ProviderException::UNEXPECTED);
		}
		if (!is_array($json) || !isset($json['status'])) {
			throw new ProviderException('Withings: unreadable answer', ProviderException::UNEXPECTED);
		}

		$status = (int)$json['status'];
		if ($status === 0) {
			return is_array($json['body'] ?? null) ? $json['body'] : [];
		}
		if ($status === 601) {
			throw new ProviderException('Withings: rate limit reached', ProviderException::RATE_LIMITED);
		}
		// 401: authentication failed. 342/343: credentials or access token invalid.
		if (in_array($status, [401, 342, 343], true)) {
			throw new ProviderException('Withings: access refused (status ' . $status . ')', ProviderException::AUTH_REVOKED);
		}
		throw new ProviderException('Withings: error status ' . $status, ProviderException::UNEXPECTED);
	}
}
