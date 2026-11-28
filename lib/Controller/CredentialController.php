<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Controller;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Model\TokenSet;
use OCA\HealthBridge\Provider\ICredentialProvider;
use OCA\HealthBridge\Provider\ProviderException;
use OCA\HealthBridge\Provider\ProviderRegistry;
use OCA\HealthBridge\Service\SyncService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\Attribute\UseSession;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use OCP\ISession;
use Psr\Log\LoggerInterface;
use SensitiveParameter;
use Throwable;

/**
 * Sign-in with e-mail and password, for sources without an open API.
 *
 * The password is never logged. It only passes through, except for a
 * provider whose keepsPassword() is true: that one hands it back inside the
 * tokens, to be stored encrypted like them. Both actions keep the CSRF
 * protection of Nextcloud and are rate limited, to protect the account at
 * the brand as well.
 */
class CredentialController extends Controller {
	private const SESSION_KEY = 'healthbridge.credentials';

	/** The verification code must be entered within ten minutes. */
	private const PENDING_LIFETIME = 600;

	public function __construct(
		IRequest $request,
		private ?string $userId,
		private ProviderRegistry $registry,
		private SyncService $syncService,
		private ISession $session,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Step 1. Answers "connected", or "needs_code" when the brand sent a
	 * verification code to the user.
	 */
	#[NoAdminRequired]
	#[UseSession]
	#[UserRateLimit(limit: 5, period: 900)]
	public function login(string $provider, #[SensitiveParameter] string $email = '', #[SensitiveParameter] string $password = ''): JSONResponse {
		$this->session->remove(self::SESSION_KEY);
		$impl = $this->registry->get($provider);
		if (!$impl instanceof ICredentialProvider || $this->userId === null || !$impl->isConfigured()) {
			return new JSONResponse(['status' => 'not_configured']);
		}
		if (trim($email) === '' || $password === '') {
			return new JSONResponse(['status' => 'refused']);
		}
		try {
			$step = $impl->login(trim($email), $password);
		} catch (Throwable $e) {
			return $this->failure($provider, $e);
		}
		if ($step->needsCode()) {
			// Nextcloud encrypts the session data it stores.
			$this->session->set(self::SESSION_KEY, json_encode([
				'provider' => $provider,
				'state' => $step->pendingState,
				'time' => $this->time->getTime(),
			]));
			return new JSONResponse(['status' => 'needs_code']);
		}
		return $this->connected($provider, $step->tokens);
	}

	/**
	 * Step 2, only after "needs_code".
	 */
	#[NoAdminRequired]
	#[UseSession]
	#[UserRateLimit(limit: 10, period: 900)]
	public function code(string $provider, #[SensitiveParameter] string $code = ''): JSONResponse {
		$pending = json_decode((string)$this->session->get(self::SESSION_KEY), true);
		$this->session->remove(self::SESSION_KEY);

		$impl = $this->registry->get($provider);
		if (!$impl instanceof ICredentialProvider || $this->userId === null) {
			return new JSONResponse(['status' => 'not_configured']);
		}
		$code = preg_replace('/\s+/', '', $code) ?? '';
		if (!is_array($pending)
			|| ($pending['provider'] ?? null) !== $provider
			|| !is_string($pending['state'] ?? null)
			|| $this->time->getTime() - (int)($pending['time'] ?? 0) > self::PENDING_LIFETIME
			|| $code === '') {
			return new JSONResponse(['status' => 'expired']);
		}
		try {
			$tokens = $impl->completeLogin($pending['state'], $code);
		} catch (Throwable $e) {
			return $this->failure($provider, $e);
		}
		return $this->connected($provider, $tokens);
	}

	private function connected(string $provider, #[SensitiveParameter] ?TokenSet $tokens): JSONResponse {
		if ($tokens === null || $this->userId === null) {
			return new JSONResponse(['status' => 'error']);
		}
		try {
			$connection = $this->syncService->saveConnection($this->userId, $provider, $tokens);
		} catch (Throwable $e) {
			return $this->failure($provider, $e);
		}
		try {
			$this->syncService->sync($connection);
		} catch (ProviderException) {
			// The link exists; the background job will retry the first import.
		}
		return new JSONResponse(['status' => 'connected']);
	}

	private function failure(string $provider, Throwable $e): JSONResponse {
		$this->logger->warning('Health Bridge: could not sign in to {provider}: {message}', [
			'app' => Application::APP_ID,
			'provider' => $provider,
			// Only our own exceptions carry a message that is safe to log.
			'message' => $e instanceof ProviderException ? $e->getMessage() : $e::class,
		]);
		return new JSONResponse(['status' => match ($e instanceof ProviderException ? $e->getCode() : 0) {
			ProviderException::AUTH_REVOKED => 'refused',
			ProviderException::RATE_LIMITED => 'blocked',
			ProviderException::NOT_CONFIGURED => 'not_configured',
			default => 'error',
		}]);
	}
}
