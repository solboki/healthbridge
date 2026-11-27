<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Controller;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Provider\IOAuthProvider;
use OCA\HealthBridge\Provider\ProviderException;
use OCA\HealthBridge\Provider\ProviderRegistry;
use OCA\HealthBridge\Service\SyncService;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\UseSession;
use OCP\AppFramework\Http\RedirectResponse;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IRequest;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\Security\ISecureRandom;
use Psr\Log\LoggerInterface;
use SensitiveParameter;

class OauthController extends Controller {
	private const SESSION_KEY = 'healthbridge.oauth';

	/** A grant must be completed within ten minutes. */
	private const STATE_LIFETIME = 600;

	public function __construct(
		IRequest $request,
		private ?string $userId,
		private ProviderRegistry $registry,
		private SyncService $syncService,
		private ISession $session,
		private ISecureRandom $random,
		private IURLGenerator $urlGenerator,
		private ITimeFactory $time,
		private LoggerInterface $logger,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	/**
	 * Step 1: send the user to the provider.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UseSession]
	public function connect(string $provider): RedirectResponse {
		$impl = $this->registry->get($provider);
		if (!$impl instanceof IOAuthProvider || !$impl->isConfigured()) {
			return $this->backToSettings('not_configured');
		}
		// The random state ties the answer of the provider to this browser session.
		$state = $this->random->generate(48, ISecureRandom::CHAR_ALPHANUMERIC);
		$this->session->set(self::SESSION_KEY, json_encode([
			'state' => $state,
			'provider' => $provider,
			'time' => $this->time->getTime(),
		]));
		return new RedirectResponse($impl->getAuthorizationUrl($state, $this->redirectUri($provider)));
	}

	/**
	 * Step 2: the provider sends the user back with a one-time code.
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	#[UseSession]
	public function callback(string $provider, #[SensitiveParameter] string $code = '', string $state = ''): RedirectResponse {
		$pending = json_decode((string)$this->session->get(self::SESSION_KEY), true);
		$this->session->remove(self::SESSION_KEY);

		$impl = $this->registry->get($provider);
		if (!$impl instanceof IOAuthProvider || $this->userId === null) {
			return $this->backToSettings('error');
		}
		if (!is_array($pending)
			|| !is_string($pending['state'] ?? null)
			|| $state === ''
			|| !hash_equals($pending['state'], $state)
			|| ($pending['provider'] ?? null) !== $provider
			|| $this->time->getTime() - (int)($pending['time'] ?? 0) > self::STATE_LIFETIME) {
			return $this->backToSettings('state_mismatch');
		}
		if ($code === '') {
			// The user refused on the provider side.
			return $this->backToSettings('refused');
		}

		try {
			$tokens = $impl->exchangeCode($code, $this->redirectUri($provider));
			$connection = $this->syncService->saveConnection($this->userId, $provider, $tokens);
		} catch (\Throwable $e) {
			$this->logger->warning('Health Bridge: could not connect {provider}: {message}', [
				'app' => Application::APP_ID,
				'provider' => $provider,
				'message' => $e instanceof ProviderException ? $e->getMessage() : $e::class,
			]);
			return $this->backToSettings('error');
		}

		try {
			$this->syncService->sync($connection);
		} catch (ProviderException) {
			// The link exists; the background job will retry the first import.
		}
		return $this->backToSettings('connected');
	}

	private function redirectUri(string $provider): string {
		return $this->urlGenerator->linkToRouteAbsolute('healthbridge.oauth.callback', ['provider' => $provider]);
	}

	private function backToSettings(string $result): RedirectResponse {
		$url = $this->urlGenerator->linkToRoute('settings.PersonalSettings.index', ['section' => Application::APP_ID]);
		return new RedirectResponse($url . '?healthbridge=' . $result);
	}
}
