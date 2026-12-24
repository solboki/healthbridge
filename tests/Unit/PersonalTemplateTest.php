<?php

declare(strict_types=1);

namespace OCA\HealthBridge\Tests\Unit;

use OCA\HealthBridge\Db\ConnectionMapper;
use OCA\HealthBridge\Db\MeasureMapper;
use OCA\HealthBridge\Model\MeasureType;
use OCA\HealthBridge\Provider\Garmin\GarminProvider;
use OCA\HealthBridge\Provider\ProviderRegistry;
use OCA\HealthBridge\Provider\Withings\WithingsProvider;
use OCA\HealthBridge\Service\ImportService;
use OCA\HealthBridge\Settings\Personal;
use OCP\IL10N;
use OCP\IURLGenerator;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../template_functions.php';

/**
 * Renders the personal page for real, with one stored measure of every
 * type and a translator that fills placeholders the way Nextcloud does.
 * Version 0.1.2 broke this page and no test noticed.
 */
class PersonalTemplateTest extends TestCase {
	/** Stand-in for Renpho, when a test needs one. */
	private ?\OCA\HealthBridge\Provider\Renpho\RenphoProvider $renpho = null;
	/** @var array<string, mixed> */
	private array $importStatus = ['status' => 'none'];
	/** @var list<list<string>> sources the user linked */
	private array $linked = [];
	private string $gadgetbridgePath = '';
	/** @var array<string, mixed> */
	private array $gadgetbridgeState = ['status' => 'none'];
	private string $html = '';

	private function render(string $scopes, bool $garminConfigured = false, ?string $garminStatus = null, ?string $renphoStatus = null): string {
		$summary = [];
		foreach (MeasureType::UNITS as $type => $unit) {
			$summary[$type] = ['count' => 3, 'first' => 1700000000, 'last' => 1795600000, 'value' => 25320.0, 'unit' => $unit];
		}
		$summary['left_by_an_old_version'] = ['count' => 1, 'first' => 1, 'last' => 2, 'value' => 50.0, 'unit' => '%'];
		$measures = $this->createMock(MeasureMapper::class);
		$measures->method('summaryByType')->willReturn($summary);

		$connection = new \OCA\HealthBridge\Db\Connection();
		$connection->setScopes($scopes);
		$connection->setLastStatus('ok');
		$connection->setLastSync(1795600000);
		$connections = $this->createMock(ConnectionMapper::class);
		$garminConnection = null;
		if ($garminStatus !== null) {
			$garminConnection = new \OCA\HealthBridge\Db\Connection();
			$garminConnection->setLastStatus($garminStatus);
			$garminConnection->setLastSync(1795600000);
		}
		$renphoConnection = null;
		if ($renphoStatus !== null) {
			$renphoConnection = new \OCA\HealthBridge\Db\Connection();
			$renphoConnection->setLastStatus($renphoStatus);
			$renphoConnection->setLastSync(1795600000);
		}
		$connections->method('findForUser')->willReturnCallback(
			static fn (string $user, string $id) => match ($id) {
				'withings' => $connection,
				'garmin' => $garminConnection,
				default => $renphoConnection,
			},
		);

		$provider = $this->createMock(WithingsProvider::class);
		$provider->method('getId')->willReturn('withings');
		$provider->method('getName')->willReturn('Withings');
		$provider->method('isConfigured')->willReturn(true);
		$provider->method('getScopes')->willReturn(['user.metrics', 'user.activity']);

		$garmin = $this->createMock(GarminProvider::class);
		$garmin->method('getId')->willReturn('garmin');
		$garmin->method('getName')->willReturn('Garmin');
		$garmin->method('isConfigured')->willReturn($garminConfigured);
		$garmin->method('getScopes')->willReturn([]);

		$urls = $this->createMock(IURLGenerator::class);
		$urls->method('linkToRoute')->willReturn('/some/url');
		$urls->method('getAbsoluteURL')->willReturn('https://cloud.example/api');

		$measures->method('countByProvider')->willReturn(['withings' => 40, 'apple_health' => 1234, 'renpho' => $renphoStatus === null ? 0 : 77]);
		$gadgetbridge = $this->createMock(\OCA\HealthBridge\Service\GadgetbridgeWatcher::class);
		$gadgetbridge->method('path')->willReturn($this->gadgetbridgePath);
		$gadgetbridge->method('state')->willReturn($this->gadgetbridgeState);
		$links = $this->createMock(\OCA\HealthBridge\Service\SourceLinks::class);
		$links->method('groups')->willReturn($this->linked);
		$imports = $this->createMock(ImportService::class);
		$imports->method('status')->willReturn($this->importStatus);

		$_ = (new Personal('alice', new ProviderRegistry($provider, $garmin, $this->renpho ?? new \OCA\HealthBridge\Provider\Renpho\RenphoProvider($this->createMock(\OCP\Http\Client\IClientService::class), $this->createMock(\Psr\Log\LoggerInterface::class))), $connections, $measures, $urls, $imports, $gadgetbridge, $links))->parameters();

		$french = json_decode((string)file_get_contents(__DIR__ . '/../../l10n/fr.json'), true)['translations'];
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnCallback(
			static fn (string $text, array $parameters = []): string => vsprintf($french[$text] ?? $text, $parameters),
		);
		$l->method('l')->willReturnCallback(static fn (string $type, $data): string => gmdate('d/m/Y', (int)$data));
		$l->method('getLocaleCode')->willReturn('fr_FR');

		ob_start();
		try {
			include __DIR__ . '/../../templates/personal.php';
		} finally {
			$html = (string)ob_get_clean();
		}
		$this->html = $html;
		// A hidden field marked "required" stops the browser from sending the form:
		// version 0.3.0 could not send the verification code because of that.
		self::assertStringNotContainsString(' required', $html);
		if (str_contains($html, 'healthbridge-signin')) {
			self::assertStringContainsString('class="healthbridge-signin" novalidate', $html);
		}
		return (string)preg_replace('/\s+/', ' ', strip_tags($html));
	}

	public function testEveryKindOfMeasureIsDisplayed(): void {
		$text = $this->render('user.metrics,user.activity');

		$french = json_decode((string)file_get_contents(__DIR__ . '/../../l10n/fr.json'), true)['translations'];
		foreach (MeasureType::LABELS as $label) {
			if ($french[$label] === $label) {
				continue; // same words in both languages ("VO2 max")
			}
			self::assertStringNotContainsString(' ' . $label . ' 3 ', $text, 'Label left in English: ' . $label);
		}
		self::assertStringContainsString('Poids 3 25 320 kg', str_replace(["\u{202f}", "\u{a0}"], ' ', $text));
		self::assertStringContainsString('Taux de masse grasse 3 25 320 %', str_replace(["\u{202f}", "\u{a0}"], ' ', $text));
		self::assertStringContainsString('Durée de sommeil 3 7 h 02 min', $text);
		self::assertStringContainsString('Score de sommeil 3 25', $text);
		self::assertStringContainsString('respirations/min', $text);
		self::assertStringContainsString('left_by_an_old_version 1 50 %', $text);
		// Body measures come first, sleep last, as in the vocabulary.
		self::assertLessThan(strpos($text, 'Durée de sommeil'), strpos($text, 'Poids'));
		self::assertStringNotContainsString('Autoriser', $text);
	}

	public function testGarminShowsASignInFormOnlyWhenItMakesSense(): void {
		// What stands before the line of Renpho, which always offers to sign in.
		$upToGarmin = static fn (string $text): string => substr($text, 0, (int)strpos($text, ' Renpho Non connecté.'));
		$notSetUp = $upToGarmin($this->render('user.metrics,user.activity'));
		self::assertStringContainsString('Garmin Pas encore configuré', $notSetUp);
		self::assertStringNotContainsString('Se connecter', $notSetUp);

		$ready = $upToGarmin($this->render('user.metrics,user.activity', true));
		self::assertStringContainsString('Garmin Non connecté.', $ready);
		self::assertStringContainsString('Garmin ne propose pas d&#039;accès officiel', $ready);
		self::assertStringContainsString('E-mail de votre compte Garmin', $ready);
		self::assertStringContainsString('Se connecter', $ready);

		$connected = $upToGarmin($this->render('user.metrics,user.activity', true, 'ok'));
		self::assertStringNotContainsString('Se connecter', $connected);
		self::assertSame(2, substr_count($connected, 'Synchroniser maintenant'));

		$ended = $upToGarmin($this->render('user.metrics,user.activity', true, 'reconnect'));
		self::assertStringContainsString('La session a pris fin', $ended);
		self::assertStringContainsString('Se connecter', $ended);
		self::assertSame(1, substr_count($ended, 'Synchroniser maintenant'));
		self::assertSame(2, substr_count($ended, 'Déconnecter'));
	}

	public function testOlderConnectionIsInvitedToAuthorizeActivityAndSleep(): void {
		self::assertStringContainsString('Autoriser', $this->render('user.metrics'));
	}

	public function testAFileCanBeImportedAndWhatCameFromFilesCanBeErased(): void {
		$this->importStatus = ['status' => 'done', 'source' => 'apple_health', 'added' => 12, 'workouts' => 3, 'partial' => false, 'time' => 1795600000, 'upload' => 'secret-id'];
		$text = $this->render('user.metrics,user.activity');

		self::assertStringContainsString('Importer un fichier', $text);
		self::assertStringContainsString('Apple Santé Mesures importées : 1234 Supprimer ces mesures', $text);
		self::assertStringNotContainsString('Renpho Mesures importées', $text);
		// The page script reads the status and the texts from attributes.
		self::assertSame(1, preg_match('/data-status="([^"]*)"/', $this->html, $match));
		$status = json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
		self::assertSame(['status' => 'done', 'source' => 'apple_health', 'added' => 12, 'workouts' => 3, 'partial' => false, 'time' => 1795600000], $status);
		self::assertSame(1, preg_match('/data-sources="([^"]*)"/', $this->html, $match));
		self::assertSame(['apple_health' => 'Apple Santé', 'renpho' => 'Renpho', 'gadgetbridge' => 'Gadgetbridge'], json_decode(html_entity_decode($match[1], ENT_QUOTES), true));
		self::assertStringContainsString('data-import-done="Dernier import : {source}, {date}. Mesures ajoutées ou corrigées : {added}. Séances de sport : {workouts}."', $this->html);
		self::assertStringContainsString('data-import-sending="Envoi du fichier : {percent} %"', $this->html);
		// The address for assistants, with what plugging one in means.
		self::assertStringContainsString('(Model Context Protocol)', $this->html);
		self::assertStringContainsString('Il peut tout lire et ne peut rien modifier.', $this->html);
		self::assertStringContainsString('data-import-error-unknown_format=', $this->html);
		self::assertStringContainsString('Supprimer les mesures importées de Apple Santé ?', html_entity_decode($this->html, ENT_QUOTES));
	}

	public function testTwoSourcesCanBeShownAsOneAndSeparatedAgain(): void {
		$text = $this->render('user.metrics,user.activity');
		self::assertStringContainsString('Afficher deux sources comme une seule', $text);
		self::assertStringContainsString('<option value="apple_health">Apple Santé</option>', $this->html);
		self::assertStringContainsString('<option value="withings">Withings</option>', $this->html);
		// A source without any measure is not offered.
		self::assertStringNotContainsString('<option value="renpho">', $this->html);
		self::assertStringNotContainsString('Séparer', $text);

		$this->linked = [['withings', 'apple_health']];
		$text = $this->render('user.metrics,user.activity');
		self::assertStringContainsString('Withings + Apple Santé Affichées sur une seule ligne. Séparer', $text);
	}

	public function testAGadgetbridgeFileCanBeFollowedAndItsLastReadingIsShown(): void {
		$text = $this->render('user.metrics,user.activity');
		self::assertStringContainsString('Suivre un fichier Gadgetbridge', $text);
		self::assertStringNotContainsString('Lire maintenant', $text);
		self::assertStringNotContainsString('Dernière lecture', $text);

		$this->gadgetbridgePath = 'Téléphone/Gadgetbridge "copie".db';
		$this->gadgetbridgeState = ['status' => 'done', 'time' => 1795600000, 'added' => 310, 'workouts' => 4, 'partial' => false, 'fileTime' => 1, 'fileSize' => 2];
		$text = $this->render('user.metrics,user.activity');
		self::assertStringContainsString('value="Téléphone/Gadgetbridge &quot;copie&quot;.db"', $this->html);
		self::assertStringContainsString('Lire maintenant', $text);
		self::assertStringContainsString('Ne plus suivre', $text);
		if (\OCA\HealthBridge\Import\GadgetbridgeReader::available()) {
			self::assertStringContainsString('Dernière lecture : 25/11/2026. Mesures ajoutées ou corrigées : 310. Séances de sport : 4.', $text);
		} else {
			self::assertStringContainsString('le module SQLite de PHP est absent', $text);
		}

		$this->gadgetbridgeState = ['status' => 'failed', 'error' => 'missing', 'time' => 1795600000];
		$text = $this->render('user.metrics,user.activity');
		if (\OCA\HealthBridge\Import\GadgetbridgeReader::available()) {
			self::assertStringContainsString("Aucun fichier Gadgetbridge n'a été trouvé à cet emplacement.", html_entity_decode($text, ENT_QUOTES));
		}
	}

	public function testRenphoSaysThatThePasswordIsKeptAndThatTheAppIsSignedOut(): void {
		$text = $this->render('user.metrics,user.activity');
		$renpho = substr($text, (int)strpos($text, ' Renpho Non connecté.'), 1400);
		self::assertStringContainsString('votre mot de passe est gardé sur ce serveur, chiffré', $renpho);
		self::assertStringContainsString('l&#039;application est déconnectée sur votre tablette', $renpho);
		self::assertStringNotContainsString('jamais conservés', $renpho);
		self::assertStringContainsString('E-mail de votre compte Renpho', $renpho);

		$onHold = $this->render('user.metrics,user.activity', false, null, 'paused');
		self::assertStringContainsString('Renpho En attente : vous vous êtes connecté à l&#039;application Renpho', $onHold);
		self::assertStringNotContainsString('E-mail de votre compte Renpho', $onHold);
		self::assertSame(2, substr_count($onHold, 'Synchroniser maintenant'));
		// Connected: its measures are erased from its own line, not as an imported file.
		self::assertStringNotContainsString('Renpho Mesures importées', $onHold);
	}
}
