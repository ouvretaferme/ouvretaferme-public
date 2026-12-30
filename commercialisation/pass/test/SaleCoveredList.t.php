<?php
namespace pass;

/**
 * L'état de règlement que la liste des ventes et la fiche du client disent de la vente d'un abonnement sans facture, quand
 * des avoirs de livraisons la corrigent (`\selling\SaleLib::fillPaymentStatusShown()`) : Soldée, Trop-perçu ou ce que ses
 * règlements disent, comme la fiche de l'abonnement, avant sa facture comme après. La liste lit en lot, en un
 * nombre de requêtes qui ne dépend pas de celui des abonnements, et ne lit rien de plus sans abonnement.
 *
 * Le menu de ces mêmes ventes, qui n'encaisse que celle qui doit encore, est dans `\sumup\FinalSettledSumupTest`, la
 * recherche dans `\selling\SalePaymentStatusSearchTest`, l'avoir lui-même dans `CreditNoteToRefund`.
 *
 * Lancement : dev/test package=pass file=SaleCoveredList
 */
class SaleCoveredListTest extends CreditNoteFixtureTest {

	/** 80 € réglés sur 240 €, puis résilié après 8, 3 ou 12 livraisons de 10 €, à côté d'un abonnement en cours. */
	public function testStates(): void {

		// Les livraisons faites avant de résilier ; puis l'état, si la vente n'encaisse plus rien et son trop-perçu, et la fiche.
		// En cours sans avoir, le dû ne compte que les factures d'acompte (`PaymentLib::getDue()`), et il n'y en a pas
		$cases = [
			'soldée' => [8, [\selling\Sale::SETTLED, TRUE, NULL], [80.0, 0.0, 0.0]],
			'à trop-perçu' => [3, [\selling\Sale::OVERPAID, TRUE, 50.0], [30.0, 0.0, 50.0]],
			'qui doit encore' => [12, [NULL, FALSE, NULL], [120.0, 40.0, 0.0]],
			'en cours, sans avoir' => [NULL, [NULL, FALSE, NULL], [0.0, 160.0, 0.0]],
		];

		$passes = array_map(fn(array $case) => $this->subscribePaid($case[0]), $cases);
		$ids = array_values(array_map(fn(Pass $ePass) => $ePass['sale']['id'], $passes));

		$cSaleList = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/ventes', 'GET', ['id' => (string)$this->eStructure['id'], 'ids' => implode(',', $ids)])))->cSale;
		$cSaleCustomer = $this->getViewData($this->runPageAs('http', 'selling/customer', '/client/{id}', 'GET', ['id' => (string)$this->getCustomer()['id']]))->cSale;

		foreach($cases as $case => [, $expected, $record]) {

			$ePass = $passes[$case];

			$this->assertEquals($record, $this->readRecord($ePass), $case.' : témoin, la fiche dit le dû, le reste à régler et ce qui est à rendre');
			$this->assertEquals([$expected, $expected], [$this->readShown($cSaleList, $ePass), $this->readShown($cSaleCustomer, $ePass)], $case.' : la liste des ventes et la fiche du client');

		}

		$eSaleSettled = $cSaleList->find(fn(\selling\Sale $eSale) => $eSale['id'] === $passes['soldée']['sale']['id'])->first();

		$this->assertEquals([80.0, 160.0], [$eSaleSettled['settledShown']['paid'], $eSaleSettled['settledShown']['deducted']], 'soldée : 80 € réglés, 160 € déduits par l\'avoir');

	}

	/** Un abonnement soldé, puis trois qui ont chacun leur avoir : le même nombre de requêtes. Une vente ordinaire n'en coute aucune. */
	public function testQueries(): void {

		$sales = array_map(fn(int $done) => $this->getSale($this->subscribePaid($done)), [8, 3, 12]);

		$countQueries = fn(\selling\Sale ...$sales): int => count(\Database::capture(fn() => \selling\SaleLib::fillPaymentStatusShown(new \Collection($sales))));

		$one = $countQueries($sales[0]);

		$this->assertTrue($one > 0, 'témoin : un abonnement lit ses avoirs et ses règlements');
		$this->assertEquals($one, $countQueries(...$sales), 'trois abonnements, le même nombre de requêtes');

		$eSaleOrdinary = $this->getSale($this->createOrdinarySale());

		$this->assertEquals(0, $countQueries($eSaleOrdinary), 'une vente ordinaire, aucune');
		$this->assertEquals($one, $countQueries($sales[0], $eSaleOrdinary), 'et aucune de plus à côté d\'un abonnement');

	}

	// 80 € réglés, puis `$done` livraisons faites et l'abonnement résilié, ou en cours pour NULL
	private function subscribePaid(?int $done): Pass {

		$ePass = $this->subscribeThree();
		$this->addPayment($this->getSale($ePass), 80.0);

		if($done !== NULL) {
			$this->done($ePass, $done);
			$this->assertCanceled($ePass, 0.0, 'décor');
		}

		return $ePass;

	}

	/**
	 * L'état décidé pour la vente, s'il n'y a plus rien à y encaisser, et son trop-perçu.
	 *
	 * @return array{0: ?string, 1: bool, 2: ?float}
	 */
	private function readShown(\Collection $cSale, Pass $ePass): array {

		$eSale = $cSale->find(fn(\selling\Sale $eSale) => $eSale->is($ePass['sale']))->first();

		$this->assertTrue($eSale !== NULL, 'témoin : la vente est dans la page');

		return [$eSale['paymentStatusShown'], $eSale['passCovered'], $eSale['overpaidShown'] ?? NULL];

	}

}
?>
