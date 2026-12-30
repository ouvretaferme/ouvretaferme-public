<?php
namespace pass;

require_once __DIR__.'/CardProviderFixture.php';

/**
 * Le débit du matin et la reprise ouvrent la base de la structure migrée (`PaymentLib::debitCards()`, `resumeCards()`) : le
 * débit d'une facture envoyée à la plateforme agréée y lit et y écrit sa facture électronique, qu'une base en retard sur le
 * code ne sait pas recevoir.
 *
 * Sans transaction, une migration attendant qu'elle se termine (`\data\MigrateLib::live()`). La structure posée n'a pas de
 * base, comme dans `\data\MigrateResumeTest` : la migration en retard rend la main sans aucun DDL, et sa version monte. Elle
 * et son abonnement s'écrivent et s'effacent par le modèle, sans leur Lib : `StructureLib::create()` ferait une base, et la
 * souscription tirerait des numéros de document. Seule compte la structure que l'abonnement porte.
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=PassMigrated
 */
class PassMigratedTest extends \Test {

	public function setUp(): void {
		\user\ConnectionLib::setOnline(\user\UserLib::getById((\api\ApiSetting::$devAccessTokenUser)(\structure\FixtureLib::F1)['id']));
		CardProviderFixture::install();
	}

	public function tearDown(): void {
		PassSetting::$structures = NULL;
		CardProviderFixture::uninstall();
		\user\ConnectionLib::setOnline(new \user\User());
	}

	public function testDebit(): void {
		$this->assertMigrated(fn() => PaymentLib::debitCards());
	}

	public function testResume(): void {
		$this->assertMigrated(fn() => PaymentLib::resumeCards(Payment::PROCESSING), Payment::PROCESSING);
	}

	// La reprise de l'heure n'ouvre pas la base d'une structure qui n'a aucun débit à reprendre
	public function testResumeNothing(): void {

		foreach([NULL, Payment::PAID, Payment::FAILED, Payment::UNKNOWN] as $card) {
			$this->assertMigrated(fn() => PaymentLib::resumeCards(Payment::PROCESSING), $card, FALSE);
		}

	}

	// `$card` : l'état du débit de l'échéance de l'abonnement
	private function assertMigrated(\Closure $run, ?string $card = NULL, bool $expected = TRUE): void {

		$head = \data\MigrateLib::VERSION * 10;

		$eStructure = new \structure\Structure([
			'name' => 'Structure du test de débit '.uniqid(),
			'legalEmail' => 'pass-migrated-ai@example.org',
			'version' => $head - 10,
		]);

		\structure\Structure::model()->insert($eStructure);

		$ePass = new Pass([
			'structure' => $eStructure,
			'offer' => new Offer(['id' => 1]),
			'customer' => new \selling\Customer(['id' => 1]),
			// Une vente par abonnement (`pass.yml`), au-delà de toute vente de la base
			'sale' => new \selling\Sale(['id' => 4000000000 + $eStructure['id']]),
			'price' => 10.0,
			'deliveries' => 1,
		]);

		try {

			Pass::model()->insert($ePass);

			// Son abonnement n'existe plus : un débit repris se libère sans lire de vente
			$ePayment = new Payment([
				'pass' => new Pass(['id' => 4000000000 + $eStructure['id']]),
				'structure' => $eStructure,
				'position' => 1,
				'dueAt' => \Clock::date(),
				'amount' => 10.0,
				'card' => $card,
			]);

			Payment::model()->insert($ePayment);

			PassSetting::$structures = [$eStructure['id']];

			$run();

			$this->assertEquals($expected ? $head : $head - 10, $this->getVersion($eStructure), 'débit '.($card ?? 'à faire').($expected ? ' : la base en retard est migrée avant' : ' : la base ne s\'ouvre pas'));

		} finally {
			Payment::model()->whereStructure($eStructure)->delete();
			Pass::model()->whereStructure($eStructure)->delete();
			\structure\Structure::model()->delete($eStructure);
		}

	}

	private function getVersion(\structure\Structure $eStructure): int {

		return (int)\structure\Structure::model()
			->select('version')
			->whereId($eStructure)
			->get()['version'];

	}

}
?>
