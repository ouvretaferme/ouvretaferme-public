<?php
namespace amap;

require_once __DIR__.'/SaleOpeningFixture.t.php';
require_once __DIR__.'/../../pass/test/CronDatabaseFixture.php';

/**
 * Les deux passes des ventes, quand une écriture échoue au milieu des ventes d'un producteur (décidé le 2026-12-27) :
 *
 * 1. la création n'écrit rien du couple en erreur, journalise sa structure et sa date, sert les couples suivants et
 *    annonce leur fin des commandes ; le passage qui suit sert le couple une fois, sans vente en double ni seconde
 *    annonce ;
 * 2. la livraison laisse confirmées les ventes de la structure en erreur sur cette date, les journalise, livre celles de
 *    l'autre structure et celles de la même structure sur une autre date, donc dans une autre AMAP, qui a ses propres
 *    dates, et livre les premières au passage qui suit ;
 * 3. une annonce de la fin des commandes en erreur, à un producteur ou à l'AMAP, laisse partir les autres et repart
 *    seule au passage qui suit ;
 * 4. l'erreur sur les ventes d'une date passée qu'on rétablit se journalise, laisse servir l'autre producteur, et un
 *    second passage sert celui qui était en erreur ;
 * 5. une vente annulée pendant la livraison le reste, et celle de l'autre structure est livrée.
 *
 * MySQL lève lui-même l'erreur, une fois, sur une écriture qui en suit d'autres (`\pass\CronDatabaseFixture`), et tout
 * ce que la passe a écrit s'annule avec la transaction de la méthode. Décor : `SaleOpeningFixtureTest`.
 *
 * Lancement : dev/test package=amap file=SaleError
 */
class SaleErrorTest extends SaleOpeningFixtureTest {

	private \pass\CronDatabaseFixture $database;

	public function init(): void {

		parent::init();

		if($this->openingFailure !== NULL) {
			return;
		}

		// Une base en retard se migrerait pendant la passe, et ce DDL validerait la transaction de la méthode.
		\structure\StructureLib::keepConnection(function() {
			foreach($this->structures() as $eStructure) {
				\structure\StructureLib::connectDatabase(\structure\StructureLib::getById($eStructure['id'], ['id', 'type', 'version']));
			}
		});

		$this->forgetSeed();

	}

	public function setUp(): void {

		$this->database = \pass\CronDatabaseFixture::install();

		parent::setUp();

	}

	public function tearDown(): void {

		try {
			parent::tearDown();
		} finally {
			\pass\CronDatabaseFixture::uninstall();
		}

	}

	public function testAnErrorOnASaleLeavesTheFollowingOnesServed(): void {

		if($this->assertOpening() === FALSE) {
			return;
		}

		$cDistribution = $this->datesToServe();
		$eDistributionFirst = $this->nth($cDistribution, 0);
		$eDistributionSecond = $this->nth($cDistribution, 1);
		$day = $this->shift($eDistributionFirst, -1);

		$this->setClock($day.' 01:00:00');

		$this->failAfterSale('createByDistribution', $eDistributionFirst);

		$warnings = $this->play(fn() => $this->create($cDistribution));

		$this->assertEquals('createByDistribution', $this->database->failed, 'témoin : aucune création n\'a échoué');
		$this->assertEquals(1, count($warnings), 'le journal ne porte pas une ligne pour l\'erreur : '.json_encode($warnings));

		$cSaleFirst = $this->salesOf($eDistributionFirst);

		if($cSaleFirst->count() !== 1) {
			$this->assertFail('la date où un producteur est en erreur porte '.$cSaleFirst->count().' vente(s) au lieu de la seule vente de l\'autre');
			return;
		}

		$eStructureFailed = $this->structures()->find(fn(\structure\Structure $eStructure) => $eStructure->is($cSaleFirst->first()['structure']) === FALSE)->first();

		$this->assertTrue(
			str_starts_with($warnings[0], 'amap/cron/sale:create: structure '.$eStructureFailed['id'].', distribution '.$eDistributionFirst['id'].': '),
			'le journal ne nomme pas la structure et la date en erreur : '.$warnings[0]
		);

		$this->assertEquals(2, $this->salesOf($eDistributionSecond)->count(), 'la date suivante n\'est pas servie par ses deux producteurs');
		$this->assertEquals(1, $this->countProducersAnnounced($eDistributionFirst), 'la fin des commandes ne s\'annonce pas au seul producteur dont la vente est née');
		$this->assertEquals(2, $this->countProducersAnnounced($eDistributionSecond), 'la fin des commandes de la date suivante ne s\'annonce pas');
		$this->assertTrue($this->isAmapAnnounced($eDistributionFirst), 'l\'AMAP ne reçoit pas le récapitulatif quand un producteur est en erreur');

		$announced = $this->getAnnounced($cDistribution);

		$this->setClock($day.' 02:00:00');

		$this->assertEquals([], $this->play(fn() => $this->create($this->datesToServe())), 'le passage qui suit l\'erreur se journalise encore');

		foreach([$eDistributionFirst, $eDistributionSecond] as $eDistribution) {
			$this->assertEquals(2, $this->salesOf($eDistribution)->count(), 'le passage qui suit l\'erreur ne laisse pas une vente par producteur');
			$this->assertEquals(2, $this->countProducersAnnounced($eDistribution), 'un producteur n\'apprend pas la fin des commandes au passage qui suit l\'erreur');
		}

		$this->assertEquals($announced, array_intersect_key($this->getAnnounced($cDistribution), $announced), 'une fin des commandes déjà annoncée l\'est une seconde fois');

	}

	public function testAnErrorOnAnAnnouncementLeavesTheOthersSent(): void {

		if($this->assertOpening() === FALSE) {
			return;
		}

		$cDistribution = $this->datesToServe();
		$eDistributionFirst = $this->nth($cDistribution, 0);
		$day = $this->shift($eDistributionFirst, -1);

		// Quatre annonces aux producteurs, puis le récapitulatif de l'AMAP pour la première date.
		foreach(['announceEndedByProducer' => [3, TRUE], 'markEndEmailed' => [4, FALSE]] as $method => [$holders, $amap]) {

			$this->database->isolate(function() use($method, $holders, $amap, $day, $eDistributionFirst) {

				$countHolders = fn(): int => array_sum($this->datesToServe()->makeArray(fn(Distribution $eDistribution) => $this->countProducersAnnounced($eDistribution)));

				$this->setClock($day.' 01:00:00');

				$this->database->failIn($method);

				$warnings = $this->play(fn() => $this->create($this->datesToServe()));

				$this->assertEquals($method, $this->database->failed, 'témoin : aucune annonce n\'a échoué par '.$method);
				$this->assertEquals(1, count($warnings), $method.' : le journal ne porte pas une ligne pour l\'erreur : '.json_encode($warnings));
				$this->assertTrue(str_starts_with($warnings[0] ?? '', 'amap/cron/sale:create: end of orders, structure '), $method.' : le journal ne dit pas que l\'annonce a échoué');

				$this->assertEquals([$holders, $amap], [$countHolders(), $this->isAmapAnnounced($eDistributionFirst)], $method.' : une annonce en erreur en retient une autre');

				$announced = $this->getAnnounced($this->datesToServe());

				$this->setClock($day.' 02:00:00');

				$this->assertEquals([], $this->play(fn() => $this->create($this->datesToServe())), $method.' : le passage qui suit l\'erreur se journalise encore');
				$this->assertEquals([4, TRUE], [$countHolders(), $this->isAmapAnnounced($eDistributionFirst)], $method.' : l\'annonce en erreur ne repart pas au passage qui suit');
				$this->assertEquals($announced, array_intersect_key($this->getAnnounced($this->datesToServe()), $announced), $method.' : une annonce déjà partie repart au passage qui suit');

			});

		}

	}

	public function testAnErrorOnADeliveryLeavesTheFollowingStructureDelivered(): void {

		if($this->assertOpening() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistributionOpening, 0);

		$this->setClock($this->shift($eDistribution, 1).' 01:30:00');

		$this->failAfterSale('updatePreparationStatusCollection');

		$warnings = $this->play(fn() => $this->deliver());

		$this->assertEquals('updatePreparationStatusCollection', $this->database->failed, 'témoin : aucune livraison n\'a échoué');
		$this->assertEquals(1, count($warnings), 'le journal ne porte pas une ligne pour l\'erreur : '.json_encode($warnings));

		$cSale = $this->salesOf($eDistribution);
		$cSaleConfirmed = $cSale->find(fn(\selling\Sale $eSale) => $eSale['preparationStatus'] === \selling\Sale::CONFIRMED);
		$cSaleDelivered = $cSale->find(fn(\selling\Sale $eSale) => $eSale['preparationStatus'] === \selling\Sale::DELIVERED);

		$this->assertEquals([1, 1], [$cSaleConfirmed->count(), $cSaleDelivered->count()], 'la vente en erreur n\'est pas la seule à rester confirmée');

		$this->assertTrue(
			str_starts_with($warnings[0], 'amap/cron/sale:deliver: structure '.$cSaleConfirmed->first()['structure']['id'].', shop date '.$eDistribution['shopDate']['id'].': '),
			'le journal ne nomme pas la structure et la date en erreur : '.$warnings[0]
		);

		$this->assertEquals([], $this->play(fn() => $this->deliver()), 'le passage qui suit l\'erreur se journalise encore');
		$this->assertEquals([\selling\Sale::DELIVERED, \selling\Sale::DELIVERED], $this->statusesOf($eDistribution), 'la vente en erreur n\'est pas livrée au passage qui suit');

	}

	/** Le producteur annule sa vente entre la lecture de la passe et son verrou : elle repassait livrée. */
	public function testASaleCanceledDuringTheDeliveryStaysCanceled(): void {

		if($this->assertOpening() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->cDistributionOpening, 0);
		$eSaleCanceled = $this->salesOf($eDistribution)->first();

		$this->setClock($this->shift($eDistribution, 1).' 01:30:00');

		$canceled = FALSE;

		$this->database->failIn(NULL, match: function(string $query) use($eSaleCanceled, &$canceled): bool {

			if($canceled === FALSE and $this->findLockOn([$query], \selling\Sale::model()) !== NULL) {

				$canceled = TRUE;

				// Le geste d'un autre appareil, sans ses effets sur les règlements, qui n'entrent pas dans ce cas
				\selling\Sale::model()
					->whereId($eSaleCanceled)
					->update(['preparationStatus' => \selling\Sale::CANCELED]);

			}

			return FALSE;

		});

		$this->assertEquals([], $this->play(fn() => $this->deliver()), 'la vente annulée pendant la passe se journalise comme une erreur');
		$this->assertTrue($canceled, 'témoin : la vente n\'est pas annulée pendant la passe');

		$statuses = [];

		foreach($this->salesOf($eDistribution) as $eSale) {
			$statuses[$eSale->is($eSaleCanceled) ? 'canceled' : 'other'] = $eSale['preparationStatus'];
		}

		$this->assertEquals(['canceled' => \selling\Sale::CANCELED, 'other' => \selling\Sale::DELIVERED], $statuses, 'la vente annulée pendant la passe est livrée, ou retient celle de l\'autre structure');

	}

	public function testAnErrorOnADeliveryLeavesTheOtherDatesOfTheStructureDelivered(): void {

		if($this->assertOpening() === FALSE) {
			return;
		}

		$eDistributionLast = $this->nth($this->cDistributionOpening, self::DATES - 1);

		$this->setClock($this->shift($this->nth($this->cDistributionOpening, 1), -1).' 01:00:00');
		$this->assertEquals([], $this->play(fn() => $this->create($this->datesToServe())), 'témoin : les ventes des deux dernières dates ne naissent pas');

		$this->setClock($this->shift($eDistributionLast, 1).' 01:30:00');

		$this->failAfterSale('updatePreparationStatusCollection');

		$this->assertEquals(1, count($this->play(fn() => $this->deliver())), 'le journal ne porte pas une ligne pour l\'erreur');

		$cSaleConfirmed = new \Collection();
		$count = 0;

		foreach($this->cDistributionOpening as $eDistribution) {
			$cSale = $this->salesOf($eDistribution);
			$count += $cSale->count();
			$cSaleConfirmed->mergeCollection($cSale->find(fn(\selling\Sale $eSale) => $eSale['preparationStatus'] === \selling\Sale::CONFIRMED));
		}

		$this->assertEquals([2 * self::DATES, 1], [$count, $cSaleConfirmed->count()], 'l\'erreur sur une date retient d\'autres dates de la même structure');

	}

	public function testAnErrorOnARestoredDateLeavesTheOtherProducerServed(): void {

		if($this->assertOpening() === FALSE) {
			return;
		}

		$eDistribution = $this->nth($this->datesToServe(), 0);

		$this->setClock($this->shift($eDistribution, 1).' 10:00:00');

		$this->failAfterSale('createByDistribution');

		$resume = fn() => SaleLib::createResumedByDistributions(new \Collection([$eDistribution['id'] => $eDistribution]));

		$this->assertEquals(1, count($this->play($resume)), 'le journal ne porte pas une ligne pour l\'erreur');

		$this->assertEquals([\selling\Sale::DELIVERED], $this->statusesOf($eDistribution), 'le producteur qui suit l\'erreur n\'a pas ses ventes, livrées');

		$this->assertEquals([], $this->play($resume), 'le passage qui suit l\'erreur se journalise encore');
		$this->assertEquals([\selling\Sale::DELIVERED, \selling\Sale::DELIVERED], $this->statusesOf($eDistribution), 'le producteur en erreur n\'est pas servi au passage qui suit');

	}

	/**
	 * L'erreur tombe sur la première requête qui suit l'écriture d'une vente : elle laisse du travail à défaire.
	 * `$eDistribution` borne aux ventes de cette date, les dates étant servies dans l'ordre où la base rend leurs engagements.
	 */
	private function failAfterSale(string $method, Distribution $eDistribution = new Distribution()): void {

		$written = FALSE;

		$this->database->failIn($method, match: function(string $query) use($eDistribution, &$written): bool {

			if($written) {
				return TRUE;
			}

			$written = (
				preg_match('/^\s*(INSERT|UPDATE)\b[^(]*`?'.\selling\Sale::model()->getTable().'`?\b/i', $query) === 1 and
				($eDistribution->empty() or preg_match('/\b'.$eDistribution['shopDate']['id'].'\b/', $query) === 1)
			);

			return FALSE;

		});

	}

	/** Une passe dans son propre processus, et ce qu'elle journalise. */
	private function play(\Closure $pass, bool $closed = TRUE): array {

		return $this->warningsOf(function() use($pass, $closed) {
			$this->assertEquals($closed, $this->database->run($pass), 'la passe ne rend pas la main sans transaction ouverte');
		});

	}

	/** L'heure de chaque annonce déjà faite, aux producteurs et à l'AMAP. */
	private function getAnnounced(\Collection $cDistribution): array {

		$announced = [];

		$cDistributionHolder = DistributionHolder::model()
			->select(['id', 'orderEndEmailedAt'])
			->whereDistribution('IN', $cDistribution)
			->whereOrderEndEmailedAt('!=', NULL)
			->getCollection();

		foreach($cDistributionHolder as $eDistributionHolder) {
			$announced['holder-'.$eDistributionHolder['id']] = $eDistributionHolder['orderEndEmailedAt'];
		}

		$cShopDate = \shop\Date::model()
			->select(['id', 'orderEndEmailedAt'])
			->whereId('IN', $cDistribution->getColumnCollection('shopDate'))
			->whereOrderEndEmailedAt('!=', NULL)
			->getCollection();

		foreach($cShopDate as $eShopDate) {
			$announced['date-'.$eShopDate['id']] = $eShopDate['orderEndEmailedAt'];
		}

		return $announced;

	}

}
?>
