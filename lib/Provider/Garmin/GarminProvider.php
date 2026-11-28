<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Provider\Garmin;

use DateTimeImmutable;
use DateTimeZone;
use OCA\HealthBridge\Model\FetchResult;
use OCA\HealthBridge\Model\LoginStep;
use OCA\HealthBridge\Model\MeasurePoint;
use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Model\Sport;
use OCA\HealthBridge\Model\WorkoutInfo;
use OCA\HealthBridge\Model\TokenSet;
use OCA\HealthBridge\Provider\IGatewayProvider;
use OCA\HealthBridge\Provider\ProviderException;
use OCA\HealthBridge\Service\ProviderConfig;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Http\Client\IClientService;
use SensitiveParameter;
use Throwable;

/**
 * Garmin Connect, through the Health Bridge Garmin gateway.
 *
 * Garmin has no open API for individuals. A small separate service (see
 * garmin-gateway/) signs in the way the Garmin apps do. It keeps nothing:
 * this class sends it the saved session with every request and stores the
 * possibly renewed session that comes back. If Garmin breaks that unofficial
 * access, only the gateway is affected.
 */
class GarminProvider implements IGatewayProvider {
	public const ID = 'garmin';

	/** Days re-read on every run: Garmin devices upload late and totals grow. */
	private const RECENT_DAYS_BACK = 2;

	/** History is imported backwards, this many days per run. */
	private const BACKFILL_DAYS = 14;

	/** History stops after this many consecutive runs without any data... */
	private const BACKFILL_EMPTY_RUNS = 5;

	/** ...or this far in the past. */
	private const BACKFILL_MAX_YEARS = 15;

	/** Cursor value once the whole history is imported. */
	private const CURSOR_DONE = 1;

	/** The session renews itself inside the gateway: it never "expires" here. */
	private const NEVER = 4102444800;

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
		return 'Garmin';
	}

	/** The "client id" slot holds the gateway address, the "client secret" slot its secret. */
	public function isConfigured(): bool {
		return $this->gatewayUrl() !== null && $this->config->getClientSecret(self::ID) !== '';
	}

	public function getScopes(): array {
		return [];
	}

	public function login(#[SensitiveParameter] string $email, #[SensitiveParameter] string $password): LoginStep {
		$answer = $this->call('POST', '/v1/login', ['email' => $email, 'password' => $password]);
		if (($answer['status'] ?? null) === 'needs_code' && is_string($answer['state'] ?? null) && $answer['state'] !== '') {
			return new LoginStep(null, $answer['state']);
		}
		return new LoginStep($this->tokens($answer));
	}

	public function completeLogin(#[SensitiveParameter] string $pendingState, #[SensitiveParameter] string $code): TokenSet {
		return $this->tokens($this->call('POST', '/v1/login/code', ['state' => $pendingState, 'code' => $code]));
	}

	public function keepsPassword(): bool {
		return false;
	}

	public function checkGateway(): string {
		$answer = $this->call('GET', '/v1/health');
		return is_string($answer['gateway'] ?? null) ? $answer['gateway'] : '?';
	}

	public function refresh(#[SensitiveParameter] string $refreshToken): TokenSet {
		throw new ProviderException('Garmin: the session is renewed by the gateway', ProviderException::UNEXPECTED);
	}

	/**
	 * The cursor is not a date of last change: Garmin has no such notion.
	 * It tracks the backwards import of the history instead:
	 *   0         nothing imported yet
	 *   1         whole history imported
	 *   otherwise YYYYMMDD of the oldest day imported, times 100, plus the
	 *             number of consecutive runs that found no data.
	 */
	public function fetchMeasures(#[SensitiveParameter] string $accessToken, int $cursor, array $grantedScopes): FetchResult {
		$today = (new DateTimeImmutable('@' . $this->time->getTime()))->setTimezone(new DateTimeZone('UTC'))->setTime(0, 0);
		// "Tomorrow" in UTC is already "today" east of Greenwich.
		$recentFrom = $today->modify('-' . self::RECENT_DAYS_BACK . ' days');
		$ranges = [['from' => $recentFrom->format('Y-m-d'), 'to' => $today->modify('+1 day')->format('Y-m-d')]];

		$oldest = null;
		$emptyRuns = 0;
		$backfill = null;
		if ($cursor !== self::CURSOR_DONE) {
			if ($cursor > 0) {
				$oldest = DateTimeImmutable::createFromFormat('!Ymd', (string)intdiv($cursor, 100), new DateTimeZone('UTC')) ?: null;
				$emptyRuns = $cursor % 100;
			}
			$oldest ??= $recentFrom;
			$backfill = [
				'from' => $oldest->modify('-' . self::BACKFILL_DAYS . ' days')->format('Y-m-d'),
				'to' => $oldest->modify('-1 day')->format('Y-m-d'),
			];
			$ranges[] = $backfill;
		}

		$answer = $this->call('POST', '/v1/fetch', ['tokens' => $accessToken, 'ranges' => $ranges]);
		$rotated = is_string($answer['tokens'] ?? null) && $answer['tokens'] !== '' ? $this->tokens($answer) : null;

		$points = [];
		$foundInBackfill = false;
		foreach ((is_array($answer['points'] ?? null) ? $answer['points'] : []) as $raw) {
			$point = $this->point($raw);
			if ($point === null) {
				continue;
			}
			$points[] = $point;
			if ($backfill !== null && self::dayOf($point) >= $backfill['from'] && self::dayOf($point) <= $backfill['to']) {
				$foundInBackfill = true;
			}
		}

		$newCursor = $cursor;
		if ($backfill !== null) {
			$failedDays = is_array($answer['failed_days'] ?? null) ? $answer['failed_days'] : [];
			$backfillFailed = array_filter($failedDays, static fn ($day): bool => is_string($day) && $day >= $backfill['from'] && $day <= $backfill['to']);
			if ($backfillFailed === []) {
				// Otherwise the same stretch is simply read again on the next run.
				$emptyRuns = $foundInBackfill ? 0 : $emptyRuns + 1;
				$reached = $oldest->modify('-' . self::BACKFILL_DAYS . ' days');
				$limit = $today->modify('-' . self::BACKFILL_MAX_YEARS . ' years');
				$newCursor = ($emptyRuns >= self::BACKFILL_EMPTY_RUNS || $reached < $limit)
					? self::CURSOR_DONE
					: (int)$reached->format('Ymd') * 100 + $emptyRuns;
			}
		}

		$workouts = [];
		foreach ((is_array($answer['workouts'] ?? null) ? $answer['workouts'] : []) as $raw) {
			$workout = $this->workout($raw);
			if ($workout !== null) {
				$workouts[] = $workout;
			}
		}

		return new FetchResult($points, $newCursor, $rotated, $workouts);
	}

	/** Calendar day a point belongs to, as YYYY-MM-DD. */
	private static function dayOf(MeasurePoint $point): string {
		if (preg_match('/^(?:day|sleep):(\d{4}-\d{2}-\d{2})$/', $point->externalId, $match) === 1) {
			return $match[1];
		}
		return gmdate('Y-m-d', $point->measuredAt);
	}

	/**
	 * The gateway is trusted for transport, not for content: every point is
	 * checked, and the unit always comes from our own vocabulary.
	 */
	private function point(mixed $raw): ?MeasurePoint {
		if (!is_array($raw)
			|| !is_string($raw['external_id'] ?? null) || $raw['external_id'] === '' || strlen($raw['external_id']) > 128
			|| !is_string($raw['type'] ?? null) || !MeasureType::isKnown($raw['type'])
			|| !(is_int($raw['value'] ?? null) || is_float($raw['value'] ?? null)) || !is_finite((float)$raw['value'])
			|| !is_int($raw['measured_at'] ?? null) || $raw['measured_at'] <= 0) {
			return null;
		}
		return new MeasurePoint(
			$raw['external_id'],
			$raw['type'],
			round((float)$raw['value'], 3),
			MeasureType::UNITS[$raw['type']],
			$raw['measured_at'],
		);
	}

	/** Checked like a point: the name is free text typed by the user, kept short and without control characters. */
	private function workout(mixed $raw): ?WorkoutInfo {
		if (!is_array($raw)
			|| !is_string($raw['external_id'] ?? null) || $raw['external_id'] === '' || strlen($raw['external_id']) > 128
			|| !is_int($raw['started_at'] ?? null) || $raw['started_at'] <= 0) {
			return null;
		}
		$name = null;
		if (is_string($raw['name'] ?? null) && mb_check_encoding($raw['name'], 'UTF-8')) {
			$clean = trim((string)preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $raw['name']));
			$name = $clean === '' ? null : mb_substr($clean, 0, 200);
		}
		return new WorkoutInfo($raw['external_id'], Sport::code($raw['sport'] ?? null), $name, $raw['started_at']);
	}

	/**
	 * @param array<string, mixed> $answer
	 */
	private function tokens(#[SensitiveParameter] array $answer): TokenSet {
		if (!is_string($answer['tokens'] ?? null) || $answer['tokens'] === '') {
			throw new ProviderException('Garmin gateway: the answer holds no session', ProviderException::UNEXPECTED);
		}
		// The whole session travels as one opaque value; there is no separate refresh token.
		return new TokenSet($answer['tokens'], 'none', self::NEVER);
	}

	private function gatewayUrl(): ?string {
		$url = rtrim($this->config->getClientId(self::ID), '/');
		return preg_match('#^https?://[^\s/?\#]+(?:/[^\s?\#]*)?$#', $url) === 1 ? $url : null;
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array<string, mixed> the decoded answer, whose status is not "error"
	 */
	private function call(string $method, string $path, #[SensitiveParameter] array $body = []): array {
		$url = $this->gatewayUrl();
		$secret = $this->config->getClientSecret(self::ID);
		if ($url === null || $secret === '') {
			throw new ProviderException('Garmin: the gateway is not configured', ProviderException::NOT_CONFIGURED);
		}
		$options = [
			'headers' => ['Authorization' => 'Bearer ' . $secret, 'Content-Type' => 'application/json'],
			// A fetch reads about two pages per day from Garmin.
			'timeout' => 240,
			// The gateway lives next to Nextcloud, on a private address,
			// which the HTTP client of Nextcloud refuses by default.
			'nextcloud' => ['allow_local_address' => true],
		];
		try {
			$client = $this->clientService->newClient();
			if ($method === 'GET') {
				$response = $client->get($url . $path, $options);
			} else {
				$response = $client->post($url . $path, $options + ['body' => json_encode($body, JSON_THROW_ON_ERROR)]);
			}
			$raw = $response->getBody();
			$json = json_decode(is_string($raw) ? $raw : '', true);
		} catch (Throwable $e) {
			// The original message may echo the request: keep only its class.
			if ($e->getCode() === 401) {
				throw new ProviderException('Garmin gateway: wrong secret', ProviderException::NOT_CONFIGURED);
			}
			throw new ProviderException('Garmin gateway: unreachable (' . $e::class . ')', ProviderException::UNEXPECTED);
		}
		if (!is_array($json) || !is_string($json['status'] ?? null)) {
			throw new ProviderException('Garmin gateway: unreadable answer', ProviderException::UNEXPECTED);
		}
		if ($json['status'] !== 'error') {
			return $json;
		}

		// The gateway writes its messages without any secret or measure.
		$message = 'Garmin: ' . (is_string($json['message'] ?? null) ? substr($json['message'], 0, 200) : 'error');
		$exception = new ProviderException($message, match ($json['code'] ?? null) {
			'auth_failed', 'auth_revoked' => ProviderException::AUTH_REVOKED,
			'rate_limited' => ProviderException::RATE_LIMITED,
			'unauthorized' => ProviderException::NOT_CONFIGURED,
			default => ProviderException::UNEXPECTED,
		});
		if (is_string($json['tokens'] ?? null) && $json['tokens'] !== '') {
			$exception->rotatedTokens = $this->tokens($json);
		}
		throw $exception;
	}
}
