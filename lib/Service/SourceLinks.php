<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Service;

use OCA\HealthBridge\AppInfo\Application;
use OCP\Config\IUserConfig;

/**
 * Sources a user chose to show as one: a watch read by its maker's service
 * first, then by another app, is one story and belongs on one line.
 *
 * Only the charts page follows these links. Nothing is changed in what is
 * stored: every measure keeps the source it came from, and the exports, the
 * API and the door for assistants still tell the sources apart.
 *
 * A link is an ordered list. Its first source gives the link its id and its
 * colour, and wins on a day that several sources of the link measured.
 */
class SourceLinks {
	private const KEY = 'source_links';
	private const ID = '/^[a-z0-9_]{1,32}$/';
	private const MAX_LINKS = 20;

	public function __construct(
		private IUserConfig $userConfig,
	) {
	}

	/**
	 * @return list<list<string>> each link, its main source first
	 */
	public function groups(string $userId): array {
		$stored = json_decode($this->userConfig->getValueString($userId, Application::APP_ID, self::KEY, ''), true);
		$groups = [];
		$taken = [];
		foreach (is_array($stored) ? $stored : [] as $group) {
			$members = $this->members($group, $taken);
			if (count($members) > 1) {
				$groups[] = $members;
				$taken = array_merge($taken, $members);
			}
		}
		return $groups;
	}

	/**
	 * The sources of one stored link that can be kept: well-formed ids, each
	 * once, none that an earlier link already holds.
	 *
	 * @param list<string> $taken
	 * @return list<string>
	 */
	private function members(mixed $group, array $taken): array {
		$members = [];
		foreach (is_array($group) ? $group : [] as $id) {
			if (is_string($id) && preg_match(self::ID, $id) === 1 && !in_array($id, $taken, true)) {
				$members[$id] = $id;
			}
		}
		return array_values($members);
	}

	/**
	 * Where each linked source goes: the id of its link, and its rank in it.
	 *
	 * @return array<string, array{0: string, 1: int}>
	 */
	public function map(string $userId): array {
		$map = [];
		foreach ($this->groups($userId) as $group) {
			foreach ($group as $rank => $id) {
				$map[$id] = [$group[0], $rank];
			}
		}
		return $map;
	}

	/**
	 * Show $second on the line of $first. When either is already linked, the
	 * links are joined, the one of $first ahead.
	 *
	 * @return bool false when the two ids cannot be linked
	 */
	public function link(string $userId, string $first, string $second): bool {
		if ($first === $second || preg_match(self::ID, $first) !== 1 || preg_match(self::ID, $second) !== 1) {
			return false;
		}
		$head = [$first];
		$tail = [$second];
		$others = [];
		foreach ($this->groups($userId) as $group) {
			if (in_array($first, $group, true)) {
				$head = $group;
			} elseif (in_array($second, $group, true)) {
				$tail = $group;
			} else {
				$others[] = $group;
			}
		}
		if (in_array($second, $head, true)) {
			return true; // already on the same line
		}
		if (count($others) >= self::MAX_LINKS) {
			return false;
		}
		$others[] = array_merge($head, $tail);
		$this->save($userId, $others);
		return true;
	}

	/** Undo the link that holds this source: its sources get their own lines back. */
	public function unlink(string $userId, string $id): void {
		$this->save($userId, array_values(array_filter(
			$this->groups($userId),
			static fn (array $group): bool => !in_array($id, $group, true),
		)));
	}

	/**
	 * @param list<list<string>> $groups
	 */
	private function save(string $userId, array $groups): void {
		if ($groups === []) {
			$this->userConfig->deleteUserConfig($userId, Application::APP_ID, self::KEY);
			return;
		}
		$this->userConfig->setValueString($userId, Application::APP_ID, self::KEY, json_encode($groups, JSON_THROW_ON_ERROR));
	}
}
