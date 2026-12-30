<?php
namespace pass;

/**
 * « Résilier » un abonnement réglé par la cagnotte (`PassLib::cancel()`) : les livraisons à venir sont annulées, les
 * parts déjà débitées restent acquises, et rien n'est rendu, ni avoir, ni facture, ni trop-perçu. Marqué « Ne sera pas
 * payé », l'abonnement n'est plus débité, et le panneau ne dit rien de la cagnotte. « Annuler une livraison » à venir :
 * `WalletDeliveryCancel`. La route et l'API qui refusent cette marque : `WalletOwed`.
 *
 * Lancement : dev/test package=pass file=WalletCancel
 */
class WalletCancelTest extends WalletFixtureTest {

	public function testCancelAfterADelivery(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(25.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->assertEquals([5.0, 20.0], [$this->paid($ePass), $this->balance()]);

		// Ce que le panneau annonce
		$ePassPanel = PassLib::getById($ePass['id'], Pass::getSelection());
		PaymentLib::fill($ePassPanel);
		PassLib::fillCancel($ePassPanel);

		$this->assertTrue($ePassPanel->acceptCancel(), 'résiliable');

		$effects = $ePassPanel['cCancelEnd']->first()['effects'];

		$this->assertEquals(
			['final' => 0.0, 'credit' => 0.0, 'overpaid' => 0.0, 'paymentsRemoved' => 0.0, 'refunded' => 0.0, 'walletDue' => 0.0],
			['final' => $effects['final'], 'credit' => $effects['credit'], 'overpaid' => $effects['overpaid'], 'paymentsRemoved' => $effects['paymentsRemoved'], 'refunded' => (float)$ePassPanel['refunded'], 'walletDue' => $effects['walletDue']],
			'ni facture, ni avoir, ni trop-perçu, ni échéance, ni acompte à rendre, ni part due'
		);

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel($this->getReason($ePass))), 'résilié');

		$ePass = PassLib::getById($ePass['id']);

		$this->assertEquals(Pass::CANCELED, $ePass['status']);
		$this->assertEquals(0, \selling\Sale::model()->whereDuplicateOf($ePass['sale'])->count(), 'aucun avoir');
		$this->assertEquals(0, \selling\Invoice::model()->whereCustomer($this->getCustomer())->count(), 'aucune facture');
		$this->assertEquals([5.0, 20.0], [$this->paid($ePass), $this->balance()], 'la part débitée reste acquise, le solde ne change pas');
		$this->assertEquals(5, DeliveryLib::getByPass($ePass, canceled: TRUE)->find(fn(Delivery $e) => $e['status'] === Delivery::CANCELED)->count(), 'les cinq livraisons à venir annulées');

		$this->credit(10.0);
		$this->assertEquals([5.0, 30.0], [$this->paid($ePass), $this->balance()], 'un crédit ne débite rien des livraisons annulées');

	}

	public function testCanceledPassStillOwesItsDeliveredParts(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->done($ePass, 2));

		$ePassPanel = PassLib::getById($ePass['id'], Pass::getSelection());
		PaymentLib::fill($ePassPanel);
		PassLib::fillCancel($ePassPanel);

		$this->assertEquals(10.0, $ePassPanel['cCancelEnd']->first()['effects']['walletDue'], 'le panneau annonce les deux parts dues');

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel($this->getReason($ePass))), 'résilié avec deux parts dues');

		$this->credit(20.0);
		$this->assertEquals([10.0, 10.0], [$this->paid($ePass), $this->balance()], 'le crédit rattrape les parts des deux livraisons faites, et rien d\'autre');

	}

	public function testCancelBeforeAnyDelivery(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(25.0);

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel($this->getReason($ePass))), 'résilié');

		$this->assertEquals(\selling\Sale::CANCELED, $this->getSale($ePass)['preparationStatus'], 'la vente de l\'abonnement est annulée');
		$this->assertEquals(0, \selling\Sale::model()->whereDuplicateOf($ePass['sale'])->count(), 'aucun avoir');
		$this->assertEquals(25.0, $this->balance(), 'le solde ne change pas');

	}

	/**
	 * Une livraison faite que la cagnotte n'a pas réglée, puis « Ne sera pas payé » : le panneau annonçait qu'elle serait
	 * débitée au prochain crédit, il ne dit plus rien de la cagnotte, et le crédit ne débite rien.
	 */
	public function testNeverPaidSaysNothingOfTheWallet(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->assertTrue($this->done($ePass, 1), 'décor : livraison faite');

		// La cagnotte et le montant qu'elle réglerait, sans la phrase entière : seule la marque doit les retirer
		$readWallet = function() use($ePass): array {
			$announced = $this->getAnnounced($ePass);
			return [str_contains($announced, 'cagnotte'), str_contains($announced, '<b>'.\util\TextUi::money(5.0).'</b>')];
		};

		$this->assertEquals([TRUE, TRUE], $readWallet(), 'témoin : avant la marque, le prochain crédit règle les 5 € de la livraison faite');

		// Par le Lib : la route et l'API refusent la marque à un tel abonnement
		$this->runOpen(fn() => \payment\PaymentTransactionLib::updateNeverPaid($this->getSale($ePass)));

		$this->assertEquals([FALSE, FALSE], $readWallet(), 'marqué, le panneau ne dit rien de la cagnotte');

		$this->assertTrue($this->runOpen(fn() => PassLib::cancel($this->getReason($ePass))), 'résilié');

		$this->credit(20.0);
		$this->assertEquals([0.0, 20.0], [$this->paid($ePass), $this->balance()], 'le crédit ne débite rien');

	}

	// Ce que le panneau annonce pour la « Dernière livraison prise » choisie d'avance
	private function getAnnounced(Pass $ePass): string {

		$html = $this->renderPanel('pass/pass', 'cancel', ['id' => (string)$ePass['id']]);
		$cancelEnd = $this->getReason($ePass)['cancelEnd'];
		$announced = array_find(explode('<div data-end="', $html), fn(string $block) => str_starts_with($block, $cancelEnd.'"'));

		$this->assertTrue($announced !== NULL, 'le panneau propose cette dernière livraison prise');

		return $announced ?? '';

	}

	private function getReason(Pass $ePass): Pass {

		$cDeliveryDone = DeliveryLib::getByPass($ePass)->find(fn(Delivery $e) => $e['status'] === Delivery::DONE);

		return new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => $cDeliveryDone->empty() ? 0 : $cDeliveryDone->last()['id'],
		]);

	}

}
?>
