<?php
namespace pass;

/**
 * L'avoir d'un abonnement garde le compte posé sur l'article de la souscription qu'il rend, taux par taux. Une
 * résiliation écrit le sien par la même méthode (`PassLib::refund()`). L'export le lit quand un produit du contenu n'a
 * pas de compte (`\selling\Item::getAccountShares()`).
 *
 * Le repli d'un taux absent de la souscription est joué sur `PassLib::getRefundAccountNumber()` seul : l'avoir n'écrit
 * aucune ligne à un tel taux, `PassLib::getRefundRates()` l'écartant.
 *
 * Lancement : dev/test package=pass file=CreditNoteAccount
 */
class CreditNoteAccountTest extends PassFixtureTest {

	/** L'offre du décor a deux taux : chaque ligne de l'avoir prend le compte de la ligne de son taux. */
	public function testCanceledDelivery(): void {

		$ePass = $this->createPass();
		$expected = $this->setAccounts($ePass, ['7088', '7099']);

		$this->cancelDelivery($ePass);

		$this->assertEquals($expected, $this->getAccountsOfCreditNote($ePass), 'l\'avoir garde les comptes de la souscription');

	}

	public function testSubscriptionWithoutAccount(): void {

		$ePass = $this->createPass();
		$expected = $this->setAccounts($ePass, [NULL, '7099']);

		$this->cancelDelivery($ePass);

		$this->assertEquals($expected, $this->getAccountsOfCreditNote($ePass), 'une ligne sans compte reste sans compte');

	}

	/** Deux articles au même taux, dont un sans compte : celui qui en a un est repris, quel que soit leur ordre. */
	public function testItemWithoutAccountAtTheSameRate(): void {

		foreach([[NULL, '7088'], ['7088', NULL]] as $accountNumbers) {

			$ePass = $this->createPass();
			$this->setAccounts($ePass, $accountNumbers);

			// Sans build() : la souscription n'écrit qu'un article par taux, le cas en veut deux
			\selling\Item::model()
				->whereSale($ePass['sale'])
				->update(['vatRate' => 5.5]);

			$this->cancelDelivery($ePass);

			$this->assertEquals([[5.5, '7088']], $this->getAccountsOfCreditNote($ePass), 'comptes '.json_encode($accountNumbers));

		}

	}

	public function testAccountOfAnAbsentRate(): void {

		$eProduct = new \product\Product(['id' => 1]);
		$eProductOther = new \product\Product(['id' => 2]);

		$cItem = new \Collection([
			new \selling\Item(['product' => $eProductOther, 'vatRate' => 20.0, 'accountNumber' => '7011']),
			new \selling\Item(['product' => $eProduct, 'vatRate' => 20.0, 'accountNumber' => NULL]),
			new \selling\Item(['product' => $eProduct, 'vatRate' => 10.0, 'accountNumber' => '7088']),
			new \selling\Item(['product' => $eProduct, 'vatRate' => 2.1, 'accountNumber' => '7099']),
		]);

		$this->assertEquals('7088', PassLib::getRefundAccountNumber($cItem, $eProduct, 5.5), 'le premier compte du même produit');
		$this->assertEquals('7099', PassLib::getRefundAccountNumber($cItem, $eProduct, 2.1), 'témoin : un taux présent garde son compte');
		$this->assertEquals(NULL, PassLib::getRefundAccountNumber($cItem, new \product\Product(['id' => 3]), 5.5), 'aucun article de ce produit');

	}

	private function createPass(): Pass {
		return $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL] + $this->getPaid(\Clock::date()));
	}

	private function cancelDelivery(Pass $ePass): void {

		$eDelivery = $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === 3)->first();

		$this->assertTrue(DeliveryLib::cancel(DeliveryLib::getById($eDelivery['id'])), 'la livraison est annulée');

	}

	/** Pose un compte par taux de la souscription, et rend la liste sous la forme de `getAccountsOfCreditNote()`. */
	private function setAccounts(Pass $ePass, array $accountNumbers): array {

		$cItem = \selling\Item::model()
			->select(['id', 'vatRate'])
			->whereSale($ePass['sale'])
			->sort(['vatRate' => SORT_ASC])
			->getCollection();

		$this->assertDecorPresent($cItem->count() === 2, 'une souscription à deux taux');

		$expected = [];

		foreach($cItem as $eItem) {

			$accountNumber = array_shift($accountNumbers);
			$expected[] = [(float)$eItem['vatRate'], $accountNumber];

			// Sans build(), qui demande un compte admis et une structure en comptabilité : le cas ne lit que sa reprise
			\selling\Item::model()->update($eItem, ['accountNumber' => $accountNumber]);

		}

		return $expected;

	}

	/** Le taux et le compte de chaque article du seul avoir de la souscription, relus en base. */
	private function getAccountsOfCreditNote(Pass $ePass): array {

		$cSaleCredit = \selling\Sale::model()
			->select(['id'])
			->whereDuplicateOf($ePass['sale'])
			->getCollection();

		$this->assertEquals(1, $cSaleCredit->count(), 'témoin : un avoir');

		return array_values(\selling\Item::model()
			->select(['id', 'vatRate', 'accountNumber'])
			->whereSale('IN', $cSaleCredit)
			->sort(['vatRate' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\selling\Item $eItem) => [(float)$eItem['vatRate'], $eItem['accountNumber']]));

	}

}
?>
