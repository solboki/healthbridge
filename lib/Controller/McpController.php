<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Controller;

use OCA\HealthBridge\AppInfo\Application;
use OCA\HealthBridge\Mcp\McpServer;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\AnonRateLimit;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\Attribute\PublicPage;
use OCP\AppFramework\Http\Attribute\UserRateLimit;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\Http\Response;
use OCP\IDateTimeZone;
use OCP\IRequest;

/**
 * Door for assistants: the Model Context Protocol over HTTP ("streamable
 * HTTP" transport, answers as plain JSON, no stream and no session).
 *
 * The caller authenticates the way any Nextcloud client does, best with an
 * app password. The page is declared public only so that a caller without
 * credentials gets a 401 it understands, rather than the login page.
 */
class McpController extends Controller {
	/** A request is a few hundred bytes: anything large is not for us. */
	private const MAX_BODY = 262144;
	private const MAX_BATCH = 20;

	public function __construct(
		IRequest $request,
		private ?string $userId,
		private McpServer $server,
		private IDateTimeZone $timeZone,
	) {
		parent::__construct(Application::APP_ID, $request);
	}

	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 600)]
	#[UserRateLimit(limit: 1200, period: 3600)]
	public function message(): Response {
		if (!$this->sameOrigin()) {
			return new JSONResponse(McpServer::error(null, McpServer::INVALID_REQUEST, 'Requests from another site are refused'), Http::STATUS_FORBIDDEN);
		}
		if ($this->userId === null) {
			$response = new JSONResponse(McpServer::error(null, McpServer::INVALID_REQUEST, 'Authentication required: send a Nextcloud app password'), Http::STATUS_UNAUTHORIZED);
			$response->addHeader('WWW-Authenticate', 'Bearer realm="Health Bridge", Basic realm="Health Bridge"');
			return $response;
		}

		$body = $this->body();
		if (strlen($body) > self::MAX_BODY) {
			return new JSONResponse(McpServer::error(null, McpServer::INVALID_REQUEST, 'Request too large'), Http::STATUS_REQUEST_ENTITY_TOO_LARGE);
		}
		try {
			$message = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return new JSONResponse(McpServer::error(null, McpServer::PARSE_ERROR, 'Not JSON'), Http::STATUS_BAD_REQUEST);
		}

		$zone = $this->timeZone->getTimeZone();
		if (is_array($message) && $message !== [] && array_is_list($message)) {
			// Several messages at once, as older versions of the protocol allow.
			if (count($message) > self::MAX_BATCH) {
				return new JSONResponse(McpServer::error(null, McpServer::INVALID_REQUEST, 'Too many messages at once'), Http::STATUS_BAD_REQUEST);
			}
			$answers = [];
			foreach ($message as $one) {
				$answer = $this->server->handle($this->userId, $one, $zone);
				if ($answer !== null) {
					$answers[] = $answer;
				}
			}
			return $answers === [] ? $this->accepted() : $this->json($answers);
		}
		$answer = $this->server->handle($this->userId, $message, $zone);
		return $answer === null ? $this->accepted() : $this->json($answer);
	}

	/**
	 * A client may ask for a stream of messages from the server, or to end a
	 * session. This server has neither.
	 */
	#[PublicPage]
	#[NoCSRFRequired]
	#[AnonRateLimit(limit: 30, period: 600)]
	public function unsupported(): Response {
		$response = new JSONResponse(McpServer::error(null, McpServer::INVALID_REQUEST, 'Only POST is supported'), Http::STATUS_METHOD_NOT_ALLOWED);
		$response->addHeader('Allow', 'POST');
		return $response;
	}

	/**
	 * A browser names the site a request comes from. A page of another site
	 * must not be able to make the browser of a signed-in user ask for us.
	 * Programs that are not browsers send no such header.
	 */
	private function sameOrigin(): bool {
		$origin = $this->request->getHeader('Origin');
		if ($origin === '') {
			return true;
		}
		$host = parse_url($origin, PHP_URL_HOST);
		// The name alone is compared: the port a proxy listens on may differ from the public one.
		$ours = strtolower((string)preg_replace('/:\d+$/', '', $this->request->getServerHost()));
		return is_string($host) && $host !== '' && strtolower($host) === $ours;
	}

	/**
	 * @param array<mixed> $answer
	 */
	private function json(array $answer): JSONResponse {
		$response = new JSONResponse($answer);
		// Measures of health: nothing on the way may keep a copy.
		$response->addHeader('Cache-Control', 'no-store');
		return $response;
	}

	private function accepted(): Response {
		$response = new Response();
		$response->setStatus(Http::STATUS_ACCEPTED);
		return $response;
	}

	protected function body(): string {
		return (string)file_get_contents('php://input', false, null, 0, self::MAX_BODY + 1);
	}
}
