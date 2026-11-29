<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Mcp;

use DateTimeZone;
use OCA\HealthBridge\AppInfo\Application;
use OCP\App\IAppManager;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * The Model Context Protocol, as far as a server that only offers tools
 * needs it: JSON-RPC 2.0 messages, one answer per request, no session.
 *
 * Nothing is remembered between two requests, so any number of assistants
 * can talk to it at once.
 */
class McpServer {
	/** Versions of the protocol this server can speak, newest first. */
	public const VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

	public const PARSE_ERROR = -32700;
	public const INVALID_REQUEST = -32600;
	public const METHOD_NOT_FOUND = -32601;
	public const INVALID_PARAMS = -32602;
	public const INTERNAL_ERROR = -32603;

	public function __construct(
		private HealthTools $tools,
		private IAppManager $apps,
		private LoggerInterface $logger,
	) {
	}

	/**
	 * Answer one message.
	 *
	 * @return ?array<string, mixed> null when the message expects no answer
	 */
	public function handle(string $userId, mixed $message, DateTimeZone $zone): ?array {
		if (!is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0') {
			return self::error(null, self::INVALID_REQUEST, 'Not a JSON-RPC 2.0 message');
		}
		$hasId = array_key_exists('id', $message);
		$id = $message['id'] ?? null;
		if ($hasId && !is_string($id) && !is_int($id)) {
			return self::error(null, self::INVALID_REQUEST, 'The id must be a text or a whole number');
		}
		$method = $message['method'] ?? null;
		if (!is_string($method)) {
			// An answer to something we never asked: nothing to say.
			return $hasId && !isset($message['result']) && !isset($message['error'])
				? self::error($id, self::INVALID_REQUEST, 'No method')
				: null;
		}
		if (!$hasId) {
			// A notification ("notifications/initialized", "notifications/cancelled"...).
			return null;
		}
		$params = $message['params'] ?? [];
		if (!is_array($params)) {
			return self::error($id, self::INVALID_PARAMS, 'The parameters must be an object');
		}

		return match ($method) {
			'initialize' => self::result($id, $this->initialize($params)),
			'ping' => self::result($id, (object)[]),
			'tools/list' => self::result($id, ['tools' => $this->tools->describe()]),
			'tools/call' => $this->callTool($userId, $id, $params, $zone),
			default => self::error($id, self::METHOD_NOT_FOUND, 'Method not found'),
		};
	}

	/**
	 * @param array<mixed> $params
	 * @return array<string, mixed>
	 */
	private function initialize(array $params): array {
		$asked = $params['protocolVersion'] ?? null;
		return [
			'protocolVersion' => in_array($asked, self::VERSIONS, true) ? $asked : self::VERSIONS[0],
			'capabilities' => ['tools' => (object)[]],
			'serverInfo' => [
				'name' => 'healthbridge',
				'title' => 'Health Bridge',
				'version' => $this->apps->getAppVersion(Application::APP_ID),
			],
			'instructions' => 'Health measures of one person, copied to their own server from their devices (scale, watch, tape measure, phone). Read-only. '
				. 'Start with health_overview to learn which types exist and over which dates. Use health_summary for trends and long periods, '
				. 'health_measures for the values of a short period, health_workouts for sport sessions. '
				. 'These are consumer devices: a value can be wrong, and a gap means "not measured", not zero.',
		];
	}

	/**
	 * @param array<mixed> $params
	 * @return array<string, mixed>
	 */
	private function callTool(string $userId, string|int $id, array $params, DateTimeZone $zone): array {
		$name = $params['name'] ?? null;
		$arguments = $params['arguments'] ?? [];
		if (!is_string($name) || !is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
			return self::error($id, self::INVALID_PARAMS, 'A tool call needs a name and an object of arguments');
		}
		if (!in_array($name, array_column($this->tools->describe(), 'name'), true)) {
			return self::error($id, self::INVALID_PARAMS, 'Unknown tool');
		}
		try {
			$answer = $this->tools->call($userId, $name, $arguments, $zone);
			return self::result($id, [
				'content' => [['type' => 'text', 'text' => json_encode($answer, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
				'isError' => false,
			]);
		} catch (ToolException $e) {
			// The assistant can correct its request: told as a result, not as a protocol error.
			return self::result($id, ['content' => [['type' => 'text', 'text' => $e->getMessage()]], 'isError' => true]);
		} catch (Throwable $e) {
			// The message of another error may quote a value: keep its class only.
			$this->logger->warning('Health Bridge: the tool {tool} failed: {reason}', [
				'app' => Application::APP_ID,
				'tool' => $name,
				'reason' => $e::class,
			]);
			return self::error($id, self::INTERNAL_ERROR, 'The tool failed');
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function result(string|int $id, mixed $result): array {
		return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
	}

	/**
	 * @return array<string, mixed>
	 */
	public static function error(string|int|null $id, int $code, string $message): array {
		return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
	}
}
