<?php
namespace pass;

require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * La base d'une structure ne s'ouvre pas, sa migration étant en échec : ses exercices et ses cahiers ne se lisent pas, et
 * rien ne dit que sa comptabilité prend en charge un abonnement. L'offre se ferme et le journal garde
 * l'échec, sans rien lever : c'est ce que lisent le lien d'abonnement et le script d'une offre, dont les pages n'ouvrent pas
 * la base elles-mêmes. Les écrans du producteur, qui l'ouvrent, sont dans `SaleLockGestures::testUnread()`.
 *
 * Sans transaction, sous laquelle une ouverture ne migre pas (`\data\MigrateLib::live()`), et sans rien écrire : la version
 * sous le plancher, que `live()` refuse avant de toucher la base, et la fonctionnalité ne vit que dans la mémoire du
 * processus.
 *
 * Lancement : dev/test package=pass file=SaleLockUnread
 */
class SaleLockUnreadTest extends \Test {

	use \structure\StructureConnectionFixture;

	const VERSION_FAILED = (\data\MigrateLib::FLOOR - 1) * 10;

	private array $packages = [];
	private bool $isAccrualRegisterClosedBefore;
	private \structure\Structure $eStructure;

	public function init(): void {
		$this->packages = \Database::getPackages();
	}

	public function setUp(): void {
		$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);

		$this->isAccrualRegisterClosedBefore = PassSetting::$isAccrualRegisterClosed;
		PassSetting::$isAccrualRegisterClosed = TRUE;
	}

	public function tearDown(): void {
		PassSetting::$isAccrualRegisterClosed = $this->isAccrualRegisterClosedBefore;
		\structure\ConfigurationLib::forgetEverywhere();
		\structure\StructureLib::disconnectDatabase($this->packages);
	}

	public function testClosedWithoutThrowing(): void {

		$this->expectWarning('pass: structure '.$this->eStructure['id']);

		$this->assertEquals([NULL, FALSE], $this->readDisconnected($this->eStructure), 'témoin : la base à jour s\'ouvre le temps de la lecture');

		$eStructureFailed = clone $this->eStructure;
		$eStructureFailed['version'] = self::VERSION_FAILED;

		$this->assertEquals([Offer::LOCK_UNREAD, FALSE], $this->readDisconnected($eStructureFailed), 'la base en échec : fermée, sans rien lever ni la laisser ouverte');
		$this->assertEquals([NULL, FALSE], $this->readDisconnected($this->eStructure), 'la base revenue : ouverte');

	}

	/** L'offre que le lien et le script jugent, sans que leur page ait ouvert la base. */
	public function testOffer(): void {

		$this->expectWarning('pass: structure '.$this->eStructure['id']);

		foreach(['à jour' => NULL, 'en échec' => self::VERSION_FAILED] as $case => $version) {

			$eStructure = clone $this->eStructure;
			$eStructure['version'] = $version ?? $eStructure['version'];

			$eOffer = new Offer(['structure' => $eStructure, 'status' => Offer::ACTIVE, 'type' => Offer::COUNT, 'frequency' => NULL]);

			$this->prepare();
			$eStructure->conf(\structure\Feature::class)['hasContracts'] = TRUE;

			$this->assertEquals($version === NULL, $eOffer->acceptSubscribe(), 'la base '.$case);

		}

	}

	/** @return array{0: ?string, 1: bool} Le verrou lu sans structure ouverte, puis si une l'est ensuite */
	private function readDisconnected(\structure\Structure $eStructure): array {

		$this->prepare();

		return [OfferLib::getSaleLock($eStructure), \structure\Structure::hasConnected()];

	}

	// Une structure avec sa comptabilité, et aucune base ouverte
	private function prepare(): void {

		\structure\ConfigurationLib::forgetEverywhere();
		\structure\StructureLib::disconnectDatabase($this->packages);

		$this->eStructure->conf(\structure\Feature::class)['hasAccounting'] = TRUE;

	}

}
?>
