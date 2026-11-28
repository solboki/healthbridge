<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Provider\Renpho;

use OCA\HealthBridge\Model\FetchResult;
use OCA\HealthBridge\Model\LoginStep;
use OCA\HealthBridge\Model\MeasurePoint;
use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Model\TokenSet;
use OCA\HealthBridge\Provider\ICredentialProvider;
use OCA\HealthBridge\Provider\ProviderException;
use OCP\Http\Client\IClientService;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

/**
 * Renpho Health: the body measurements taken with the smart tape measure.
 *
 * Renpho has no open API. This class talks to the servers of Renpho the way
 * the Renpho Health app does. What is known about that exchange comes from
 * the work of volunteers (the renpho-api project, MIT licence); Renpho may
 * change it without notice.
 *
 * Renpho allows one session per account: signing in here signs the app out,
 * and signing in to the app ends the session kept here. That is why the
 * password is kept (encrypted, in the slot of the refresh token): Health
 * Bridge signs in again by itself. SyncService decides when.
 */
class RenphoProvider implements ICredentialProvider {
	public const ID = 'renpho';

	private const BASE_URL = 'https://cloud.renpho.com/';
	private const LOGIN = 'renpho-aggregation/user/login';
	private const GIRTHS = 'RenphoHealth/renpho/girth/queryAllGirthsDataList';

	/**
	 * Key the app uses to wrap its messages (AES-128, ECB). It is the same
	 * for everybody and public: it hides nothing, HTTPS does. The servers
	 * pick it from the app version below: a newer version number means
	 * another key and a refused message.
	 */
	private const MESSAGE_KEY = 'ed*wijdi$h6fe3ew';
	private const APP_VERSION = '6.6.0';
	private const PLATFORM = 'android';

	/** Kinds of devices the app lists when it signs in. Sent as the app sends them. */
	private const DEVICE_TYPES = [
		'00001', '00002', '00003', '00006', '00007', '00008', '00009', '00010', '00011', '00012',
		'00015', '00016', '00024', '00025', '00026', '00027', '00029', '00032', '00033', '00034',
		'00035', '00036', '00051', '00054', '00038', '00044', '00046', '00048', '00023', '00042',
		'00043', '00057', '00045', '00047', '00049', '00050', '00053', '00055', '00059', '00052',
		'00058', '00061', '00062', '00063', '00064', '00065', '00067', '00060', '00076', '00070',
		'00072', '00073', '00071',
	];

	private const PAGE_SIZE = 100;
	private const MAX_PAGES = 50;

	/** Answer codes that mean "done". */
	private const SUCCESS = ['0', '101', '200', '20000'];
	private const WRONG_CREDENTIALS = ['104', '106', '20001'];
	private const SESSION_OVER = ['401', '403'];

	/** The session lasts 90 days at most; its end shows as a refusal, handled like any other. */
	private const NEVER = 4102444800;

	/** @var array<string, string> field of a Renpho record => Health Bridge type */
	private const SITES = [
		'neckValue' => MeasureType::GIRTH_NECK,
		'shoulderValue' => MeasureType::GIRTH_SHOULDER,
		'chestValue' => MeasureType::GIRTH_CHEST,
		'waistValue' => MeasureType::GIRTH_WAIST,
		'abdomenValue' => MeasureType::GIRTH_ABDOMEN,
		'hipValue' => MeasureType::GIRTH_HIP,
		'armValue' => MeasureType::GIRTH_ARM,
		'leftArmValue' => MeasureType::GIRTH_ARM_LEFT,
		'rightArmValue' => MeasureType::GIRTH_ARM_RIGHT,
		'thighValue' => MeasureType::GIRTH_THIGH,
		'leftThighValue' => MeasureType::GIRTH_THIGH_LEFT,
		'rightThighValue' => MeasureType::GIRTH_THIGH_RIGHT,
		'calfValue' => MeasureType::GIRTH_CALF,
		'leftCalfValue' => MeasureType::GIRTH_CALF_LEFT,
		'rightCalfValue' => MeasureType::GIRTH_CALF_RIGHT,
	];

	public function __construct(
		private IClientService $clientService,
		private LoggerInterface $logger,
	) {
	}

	public function getId(): string {
		return self::ID;
	}

	public function getName(): string {
		return 'Renpho';
	}

	/** Nothing to set up: there is no developer application and no gateway. */
	public function isConfigured(): bool {
		return true;
	}

	public function getScopes(): array {
		return [];
	}

	public function keepsPassword(): bool {
		return true;
	}

	public function login(#[SensitiveParameter] string $email, #[SensitiveParameter] string $password): LoginStep {
		return new LoginStep($this->signIn($email, $password));
	}

	public function completeLogin(#[SensitiveParameter] string $pendingState, #[SensitiveParameter] string $code): TokenSet {
		throw new ProviderException('Renpho: no verification code is expected', ProviderException::UNEXPECTED);
	}

	/**
	 * Sign in again with the kept e-mail and password. This signs the
	 * Renpho app out on the devices of the user.
	 */
	public function refresh(#[SensitiveParameter] string $refreshToken): TokenSet {
		$kept = json_decode($refreshToken, true);
		if (!is_array($kept) || !is_string($kept['email'] ?? null) || !is_string($kept['password'] ?? null)) {
			throw new ProviderException('Renpho: the kept sign-in is unreadable', ProviderException::AUTH_REVOKED);
		}
		return $this->signIn($kept['email'], $kept['password']);
	}

	/**
	 * Renpho has no "changed since": the whole list is read every time. It
	 * is short (one record per measuring session). Records already stored
	 * are recognized and left alone.
	 */
	public function fetchMeasures(#[SensitiveParameter] string $accessToken, int $cursor, array $grantedScopes): FetchResult {
		$session = json_decode($accessToken, true);
		if (!is_array($session) || !is_string($session['token'] ?? null) || !is_string($session['user'] ?? null)) {
			throw new ProviderException('Renpho: the kept session is unreadable', ProviderException::SESSION_ENDED);
		}

		$records = [];
		$seen = [];
		for ($page = 1; $page <= self::MAX_PAGES; $page++) {
			$data = $this->call(self::GIRTHS, ['pageNum' => $page, 'pageSize' => self::PAGE_SIZE], $session);
			$list = self::records($data);
			if ($list === null && $data !== null && $page === 1) {
				// Names only, never a value: they tell what Renpho changed.
				$this->logger->warning('Health Bridge: Renpho answered in an unknown form: {shape}', [
					'app' => 'healthbridge', 'shape' => self::names($data),
				]);
			}
			$fresh = 0;
			$list ??= [];
			foreach ($list as $record) {
				$key = is_array($record) ? self::stamp($record) : null;
				if ($key !== null && !isset($seen[$key])) {
					$seen[$key] = true;
					$records[] = $record;
					$fresh++;
				}
			}
			// A short page is the last one; a page without anything new means the server repeats itself.
			if ($fresh === 0 || count($list) < self::PAGE_SIZE) {
				break;
			}
		}

		$points = [];
		$otherUnit = 0;
		foreach ($records as $record) {
			$time = (int)self::stamp($record);
			foreach (self::SITES as $field => $type) {
				$value = self::number($record[$field] ?? null);
				if ($value === null || $value <= 0) {
					// A place that was not measured comes back as zero.
					continue;
				}
				// "0" is the centimetre. Anything else is left out rather than guessed.
				$unit = $record[substr($field, 0, -5) . 'Unit'] ?? 0;
				if (!is_scalar($unit) || !in_array((string)$unit, ['0', ''], true)) {
					$otherUnit++;
					continue;
				}
				$points[] = new MeasurePoint('girth:' . $time, $type, round($value, 2), MeasureType::UNITS[$type], $time);
			}
			$ratio = self::number($record['whrValue'] ?? null);
			if ($ratio !== null && $ratio > 0) {
				$points[] = new MeasurePoint('girth:' . $time, MeasureType::WAIST_HIP_RATIO, round($ratio, 3), MeasureType::UNITS[MeasureType::WAIST_HIP_RATIO], $time);
			}
		}

		$this->logger->info('Health Bridge: Renpho, {records} records, {points} values, {other} values in another unit left out; fields: {fields}', [
			'app' => 'healthbridge',
			'records' => count($records),
			'points' => count($points),
			'other' => $otherUnit,
			'fields' => $records === [] ? 'none' : self::names($records[0]),
		]);

		return new FetchResult($points, $cursor);
	}

	private function signIn(#[SensitiveParameter] string $email, #[SensitiveParameter] string $password): TokenSet {
		$data = $this->call(self::LOGIN, [
			'questionnaire' => new \stdClass(),
			'login' => [
				'password' => $password,
				'areaCode' => 'US',
				'appRevision' => self::APP_VERSION,
				'cellphoneType' => 'Android',
				'systemType' => '11',
				'email' => $email,
				'platform' => self::PLATFORM,
			],
			'bindingList' => ['deviceTypes' => self::DEVICE_TYPES],
		], null);
		$login = is_array($data) && is_array($data['login'] ?? null) ? $data['login'] : [];
		$token = $login['token'] ?? null;
		$user = $login['id'] ?? null;
		if (!is_string($token) || $token === '' || !(is_string($user) || is_int($user)) || (string)$user === '') {
			throw new ProviderException('Renpho: the answer to the sign-in holds no session', ProviderException::UNEXPECTED);
		}
		return new TokenSet(
			json_encode(['token' => $token, 'user' => (string)$user], JSON_THROW_ON_ERROR),
			json_encode(['email' => $email, 'password' => $password], JSON_THROW_ON_ERROR),
			self::NEVER,
			'',
			(string)$user,
		);
	}

	/**
	 * One wrapped exchange with Renpho.
	 *
	 * @param array<string, mixed> $payload
	 * @param ?array{token: string, user: string} $session null for the sign-in itself
	 * @return mixed the unwrapped "data" of the answer, null when there is none
	 * @throws ProviderException
	 */
	private function call(string $endpoint, #[SensitiveParameter] array $payload, #[SensitiveParameter] ?array $session): mixed {
		$headers = ['Content-Type' => 'application/json', 'appVersion' => self::APP_VERSION, 'platform' => self::PLATFORM];
		if ($session !== null) {
			$headers['token'] = $session['token'];
			$headers['userId'] = $session['user'];
		}
		try {
			$wrapped = openssl_encrypt(json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), 'aes-128-ecb', self::MESSAGE_KEY, OPENSSL_RAW_DATA);
			if ($wrapped === false) {
				throw new ProviderException('Renpho: the message could not be prepared', ProviderException::UNEXPECTED);
			}
			$response = $this->clientService->newClient()->post(self::BASE_URL . $endpoint, [
				'headers' => $headers,
				'body' => json_encode(['encryptData' => base64_encode($wrapped)], JSON_THROW_ON_ERROR),
				'timeout' => 40,
			]);
			$raw = $response->getBody();
			$answer = json_decode(is_string($raw) ? $raw : '', true);
		} catch (ProviderException $e) {
			throw $e;
		} catch (Throwable $e) {
			// The original message may echo the request: keep only its class.
			$status = (string)$e->getCode();
			if ($session !== null && in_array($status, self::SESSION_OVER, true)) {
				throw new ProviderException('Renpho: the session was ended by a sign-in elsewhere', ProviderException::SESSION_ENDED);
			}
			if ($status === '429') {
				throw new ProviderException('Renpho: too many requests', ProviderException::RATE_LIMITED);
			}
			throw new ProviderException('Renpho: no answer (' . $e::class . ')', ProviderException::UNEXPECTED);
		}
		if (!is_array($answer)) {
			throw new ProviderException('Renpho: unreadable answer', ProviderException::UNEXPECTED);
		}

		$code = is_scalar($answer['code'] ?? null) ? (string)$answer['code'] : '';
		$text = $answer['msg'] ?? $answer['message'] ?? '';
		$done = in_array($code, self::SUCCESS, true) || (is_string($text) && strtolower($text) === 'success');
		if (!$done) {
			// The code only: the text of Renpho is not ours to vouch for.
			$shown = preg_match('/^-?\d{1,6}$/', $code) === 1 ? $code : '?';
			if ($session !== null && in_array($code, self::SESSION_OVER, true)) {
				throw new ProviderException('Renpho: the session was ended by a sign-in elsewhere', ProviderException::SESSION_ENDED);
			}
			if (in_array($code, self::WRONG_CREDENTIALS, true)) {
				throw new ProviderException('Renpho refused the e-mail or the password (code ' . $shown . ')', ProviderException::AUTH_REVOKED);
			}
			if ($code === '429') {
				throw new ProviderException('Renpho: too many requests', ProviderException::RATE_LIMITED);
			}
			throw new ProviderException('Renpho refused the request (code ' . $shown . ')', ProviderException::UNEXPECTED);
		}

		if (!is_string($answer['data'] ?? null) || $answer['data'] === '') {
			return null;
		}
		$clear = openssl_decrypt((string)base64_decode($answer['data'], true), 'aes-128-ecb', self::MESSAGE_KEY, OPENSSL_RAW_DATA);
		$data = $clear === false ? null : json_decode($clear, true);
		if ($data === null) {
			throw new ProviderException('Renpho: the answer could not be unwrapped', ProviderException::UNEXPECTED);
		}
		return $data;
	}

	/**
	 * The records of a page, wherever Renpho put them.
	 *
	 * @return ?list<mixed> null when the answer holds no list
	 */
	private static function records(mixed $data): ?array {
		if (!is_array($data)) {
			return null;
		}
		if (array_is_list($data)) {
			return $data;
		}
		foreach (['list', 'data', 'records', 'measurements'] as $key) {
			if (is_array($data[$key] ?? null) && array_is_list($data[$key])) {
				return $data[$key];
			}
		}
		return isset($data['timeStamp']) ? [$data] : null;
	}

	/**
	 * Time of a record, in seconds, as text.
	 *
	 * @param array<mixed> $record
	 */
	private static function stamp(array $record): ?string {
		$time = self::number($record['timeStamp'] ?? null);
		if ($time === null || $time <= 0) {
			return null;
		}
		// Seconds are expected; milliseconds would be thirteen digits long.
		$seconds = (int)($time > 100_000_000_000 ? $time / 1000 : $time);
		return $seconds > 0 && $seconds < self::NEVER ? (string)$seconds : null;
	}

	private static function number(mixed $value): ?float {
		if (is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) {
			$number = (float)$value;
			return is_finite($number) ? $number : null;
		}
		return null;
	}

	/** Names of the fields of an answer, never their values. */
	private static function names(mixed $data): string {
		if (!is_array($data)) {
			return gettype($data);
		}
		$names = [];
		foreach (array_keys($data) as $name) {
			$names[] = is_string($name) ? substr((string)preg_replace('/[^A-Za-z0-9_]/', '?', $name), 0, 40) : '#';
		}
		return substr(implode(', ', array_unique($names)), 0, 1200);
	}
}
