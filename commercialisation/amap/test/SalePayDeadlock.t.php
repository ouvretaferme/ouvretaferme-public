<?php
namespace amap;

require_once __DIR__.'/../../pass/test/CronDatabaseFixture.php';

/**
 * L'encaissement d'une vente que la base interrompt (`SaleLib::pay()`) :
 *
 * 1. la vente interrompue est encaissée au second passage, avec un seul règlement, et les autres ventes du geste ne
 *    sont encaissées qu'une fois ;
 * 2. une vente interrompue après l'écriture de son règlement n'en porte qu'un, et elle est sécurisée en base ;
 * 3. dans la transaction d'un appelant, l'interruption remonte jusqu'à lui sans rejeu : la base a défait aussi ce
 *    qu'il avait écrit.
 *
 * L'interruption est simulée (`\pass\CronDatabaseFixture`) : MySQL lève lui-même l'erreur d'un interblocage, une seule
 * fois. Il faudrait deux processus et des ventes validées en base pour un vrai.
 *
 * Décor : `CompositeFixtureTest`, un contrat à quatre dates d'un panier réglé à la distribution, une vente livrée à
 * chacune des deux premières.
 *
 * Lancement : dev/test package=amap file=SalePayDeadlock
 */
class SalePayDeadlockTest extends CompositeFixtureTest {

	const PRICE = 12.5;

	private \pass\CronDatabaseFixture $database;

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

	public function testAnInterruptedSaleIsPaidOnTheSecondPass(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cSale, $eMethod] = $this->sales();

		$fw = new \FailWatch();
		$cPayment = NULL;

		$this->database->failIn('pay', \pass\CronDatabaseFixture::DEADLOCK);

		$this->assertTrue(
			$this->database->run(function() use($cSale, $eMethod, &$cPayment): void {
				$cPayment = SaleLib::pay($cSale, $eMethod);
			}),
			'l\'encaissement rend la main en laissant sa transaction ouverte'
		);

		$this->assertEquals('pay', $this->database->failed, 'témoin : aucune vente n\'a été interrompue');
		$this->assertTrue($fw->ok(), 'l\'encaissement est refusé : '.json_encode($fw->get()));

		$this->assertEquals([self::PRICE, self::PRICE], $this->getPaid($cSale), 'chaque vente ne porte pas un seul règlement de son prix');
		$this->assertEquals($cSale->getIds(), array_values($cPayment->getColumnCollection('sale')->getIds()), 'les règlements rendus à la feuille ne sont pas ceux des deux ventes');

		foreach($cSale as $eSale) {
			$this->assertEquals(\selling\Sale::PAID, \selling\SaleLib::getById($eSale['id'])['paymentStatus'], 'une vente encaissée ne se lit pas réglée');
		}

	}

	public function testASaleInterruptedAfterItsPaymentIsSecured(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		// Livrée, une vente est déjà sécurisée : celle-ci se règle le jour de la distribution, avant sa livraison
		[$cSale, $eMethod] = $this->sales(FALSE);

		foreach($cSale as $eSale) {
			$this->assertFalse($eSale['secured'], 'témoin : une vente est sécurisée avant son règlement');
		}

		$this->database->failIn('pay', \pass\CronDatabaseFixture::DEADLOCK, match: fn(string $query): bool => (
			str_starts_with($query, 'UPDATE') and
			str_contains($query, \selling\Sale::model()->getTable()) and
			str_contains($query, 'secured')
		));

		$this->database->run(function() use($cSale, $eMethod): void {
			SaleLib::pay($cSale, $eMethod);
		});

		$this->assertEquals('pay', $this->database->failed, 'témoin : aucune vente n\'a été interrompue');
		$this->assertEquals([self::PRICE, self::PRICE], $this->getPaid($cSale), 'chaque vente ne porte pas un seul règlement de son prix');

		foreach($cSale as $eSale) {
			$this->assertTrue(\selling\SaleLib::getById($eSale['id'])['secured'], 'une vente encaissée n\'est pas sécurisée');
		}

	}

	public function testNothingIsPlayedAgainInTheTransactionOfACaller(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$cSale, $eMethod] = $this->sales();

		$exception = NULL;

		$this->database->failIn('payInTransaction', \pass\CronDatabaseFixture::DEADLOCK);

		$this->database->run(function() use($cSale, $eMethod, &$exception): void {
			$exception = $this->payInTransaction($cSale, $eMethod);
		});

		$this->assertEquals('payInTransaction', $this->database->failed, 'témoin : l\'appelant n\'a pas été interrompu');
		$this->assertTrue($exception instanceof \DeadLockException, 'l\'interruption ne remonte pas à l\'appelant');
		$this->assertEquals([], $this->getPaid($cSale), 'une vente est encaissée malgré l\'interruption');

	}

	private function payInTransaction(\Collection $cSale, \payment\Method $eMethod): ?\Throwable {

		\selling\Sale::model()->beginTransaction();

		try {
			SaleLib::pay($cSale, $eMethod);
			\selling\Sale::model()->commit();
		} catch(\Throwable $e) {
			\selling\Sale::model()->rollBack();
			return $e;
		}

		return NULL;

	}

	/** Les montants encaissés sur ces ventes, un par règlement, dans l'ordre des ventes. */
	private function getPaid(\Collection $cSale): array {

		return \payment\Payment::model()
			->select(['id', 'amountIncludingVat'])
			->whereSale('IN', $cSale)
			->whereStatus(\payment\Payment::PAID)
			->sort(['sale' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection()
			->getColumn('amountIncludingVat');

	}

	/** Deux ventes à régler du même adhérent, livrées ou non, et les espèces chez le producteur. */
	private function sales(bool $delivered = TRUE): array {

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(4, self::PRICE);

		$this->tune($eContract, ['paymentMode' => Contract::SALE]);

		$eContract = ContractLib::getById($eContract['id'], Contract::getSelection());

		$this->engage($eStructureAmap, $eContract, $this->customer($eStructureAmap, 'Noé'), $eProduct, $ePoint, $cDistribution);

		$this->serve($eContract, $cDistribution, 2);

		$cSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShopDate('IN', [$this->nth($cDistribution, 0)['shopDate'], $this->nth($cDistribution, 1)['shopDate']])
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'id');

		$this->assertEquals(2, $cSale->count(), 'témoin : le décor n\'a pas ses deux ventes');

		if($delivered) {

			foreach($cSale as $eSale) {
				$this->updatePreparationStatus($eSale, \selling\Sale::DELIVERED);
			}

		}

		return [$cSale, \payment\MethodLib::getByFqn($this->producer($eContract)['producer'], \payment\MethodLib::CASH)];

	}

}
?>
