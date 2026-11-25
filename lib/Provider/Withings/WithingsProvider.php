<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Provider\Withings;

use OCA\HealthBridge\Model\FetchResult;
use OCA\HealthBridge\Model\MeasurePoint;
use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Model\TokenSet;
use OCA\HealthBridge\Provider\IProvider;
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
class WithingsProvider implements IProvider {
	public const ID = 'withings';

	private const AUTHORIZE_URL = 'https://account.withings.com/oauth2_user/authorize2';
	private const TOKEN_URL = 'https://wbsapi.withings.net/v2/oauth2';
	private const MEASURE_URL = 'https://wbsapi.withings.net/measure';

	/** Only the "punctual measurements" scope is requested. */
	private const SCOPE = 'user.metrics';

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

	public function getAuthorizationUrl(string $state, string $redirectUri): string {
		return self::AUTHORIZE_URL . '?' . http_build_query([
			'response_type' => 'code',
			'client_id' => $this->config->getClientId(self::ID),
			'scope' => self::SCOPE,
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

	public function fetchMeasures(#[SensitiveParameter] string $accessToken, int $cursor): FetchResult {
		$points = [];
		$offset = null;
		$newCursor = $cursor;

		for ($page = 0; $page < self::MAX_PAGES; $page++) {
			$params = [
				'action' => 'getmeas',
				'meastypes' => implode(',', array_keys(self::TYPE_MAP)),
				'category' => 1, // real measures, not user objectives
				'lastupdate' => $cursor,
			];
			if ($offset !== null) {
				$params['offset'] = $offset;
			}
			$body = $this->call(self::MEASURE_URL, $params, $accessToken);

			foreach (($body['measuregrps'] ?? []) as $group) {
				if (!is_array($group)) {
					continue;
				}
				array_push($points, ...$this->parseGroup($group));
			}
			if (isset($body['updatetime']) && is_numeric($body['updatetime'])) {
				$newCursor = max($newCursor, (int)$body['updatetime']);
			}
			if (empty($body['more']) || !isset($body['offset'])) {
				return new FetchResult($points, $newCursor);
			}
			$offset = (int)$body['offset'];
		}

		throw new ProviderException('Withings: too many pages', ProviderException::UNEXPECTED);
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
