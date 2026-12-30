<?php
namespace pass;

/**
 * La colonne Règlement des listes d'abonnés (`PassUi::getPaymentCell()`, `getPaymentListCell()`), sur l'abonnement que la
 * page des abonnements prépare :
 * - rien n'attend : la prochaine échéance, même au-delà des trente jours que la page liste, y compris entamée ; « Réglé en
 *   entier » ; le mode d'un abonnement réglé par la cagnotte. La phrase est atténuée, et la vente d'une livraison nomme
 *   l'abonnement sans dire où il en est ;
 * - rien n'était dû, résilié avant sa première livraison et remboursé : la cellule est vide ;
 * - ce qui attend est au bout du nom sur la carte du téléphone, dans une pastille quand un geste est demandé, en texte nu
 *   quand la somme n'est pas en retard. Une somme due à la souscription n'a pas d'échéance.
 *
 * Les offres : 30 € pour six livraisons à la demande, 5 € par livraison.
 *
 * Lancement : dev/test package=pass file=PaymentCell
 */
class PaymentCellTest extends WalletFixtureTest {

	/**
	 * En trois fois, une échéance par mois depuis le 5 décembre, la première réglée le jour même : la deuxième tombe dans
	 * trente et un jours. Entamée par un prestataire, elle reste la prochaine ; couverte, la troisième la suit.
	 */
	public function testNextPayment(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3]);

		$this->pay($ePass, 10.0);

		if($this->assertDecorPresent($this->getConsolePass($ePass)['cPaymentNext']->empty(), 'aucune échéance sous trente jours') === FALSE) {
			return;
		}

		$this->assertCell('<div><span class="color-muted">Prochaine échéance le 05/01/2027</span></div>', $ePass, 'la première réglée');

		$subscription = 'Abonnement n°'.\selling\SaleLib::getById($ePass['sale']['id'])['document'];

		$this->assertEquals($subscription, self::getText(DeliveryUi::getSalePayment($this->getConsolePass($ePass))), 'la première réglée : la vente d\'une livraison nomme l\'abonnement');

		$this->pay($ePass, 4.0, collected: TRUE);
		$this->assertCell('<div><span class="color-muted">Prochaine échéance le 05/01/2027</span></div>', $ePass, 'la deuxième entamée');

		$this->pay($ePass, 6.0);
		$this->assertCell('<div><span class="color-muted">Prochaine échéance le 05/02/2027</span></div>', $ePass, 'la deuxième couverte');

		$this->pay($ePass, 10.0);
		$this->assertCell('<div><span class="color-muted">Réglé en entier</span></div>', $ePass, 'les trois réglées');
		$this->assertEquals($subscription, self::getText(DeliveryUi::getSalePayment($this->getConsolePass($ePass))), 'les trois réglées : de même');

	}

	/** Résilié sans aucune livraison faite, sa première échéance rendue : il n'y a rien eu à régler. */
	public function testNothingDue(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3] + $this->getPaid(self::TODAY));
		$this->generateDeposits(\selling\SaleLib::getById($ePass['sale']['id']));

		$action = $this->runOpen(fn() => $this->runPage('pass/pass', 'doCancel', 'POST', ['id' => (string)$ePass['id'], 'end' => '0', 'canceledReason' => ''] + $this->getRefundPosted(10.0)));
		$this->assertTrue($action instanceof \ReloadAction, 'décor : résilié, l\'échéance rendue : '.get_class($action));

		$ePassConsole = $this->getConsolePass($ePass);

		if($this->assertDecorPresent([$ePassConsole['isSettled'], $ePassConsole['settledDue']] === [TRUE, 0.0], 'soldé, sans rien avoir dû') === FALSE) {
			return;
		}

		$this->assertCell('<div></div>', $ePass, 'résilié et remboursé');
		$this->assertEquals('Rien à régler', PassUi::getPaymentSettled($ePassConsole), 'sa fiche le dit en toutes lettres');

	}

	/** À la demande et en une fois, la somme est due dès la souscription, sans échéance ; en trois fois, elle en a une. */
	public function testOwed(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL]);
		$ePassInstalments = $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3]);

		$this->assertCell('<div class="util-table-stack-action">'.\util\TextUi::money(30.0).' à régler</div>', $ePass, 'en une fois');
		$this->assertCell('<div class="util-table-stack-action">'.\util\TextUi::money(10.0).' à régler</div>', $ePassInstalments, 'en trois fois');

		$ePassConsole = $this->getConsolePass($ePass);

		$this->assertEquals('sans échéance', PassUi::getPaymentDeadline($ePassConsole->getPaymentDue()), 'en une fois, aucune date');
		$this->assertEquals('', PassUi::getPaymentSettled($ePassConsole), 'ni prochaine échéance');
		$this->assertEquals('échéance du 05/12/2026', PassUi::getPaymentDeadline($this->getConsolePass($ePassInstalments)->getPaymentDue()), 'en trois fois, celle du jour');

		$this->setClock('2026-12-06 12:00:00');

		$this->assertCell('<div class="util-table-stack-action"><span class="badge badge-warning badge-dot badge-text-sm-down">'.\util\TextUi::money(10.0).' en retard</span></div>', $ePassInstalments, 'le lendemain');

	}

	/**
	 * Réglé par une cagnotte de 4 €, moins que la part d'une livraison, puis portée au prix entier : le mode tient lieu
	 * d'échéance jusqu'au dernier débit.
	 */
	public function testWallet(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribeWallet($this->createWalletOffer());

		$this->credit(4.0);
		$this->assertCell('<div class="util-table-stack-action"><span class="badge badge-warning badge-dot badge-text-sm-down">Cagnotte à créditer</span></div>', $ePass, 'il manque 1 € pour la première livraison');

		$this->credit(26.0);
		$this->assertTrue($this->done($ePass, 1), 'décor : une livraison débitée');

		$this->assertCell('<div><span class="color-muted">Par la cagnotte du client</span></div>', $ePass, 'la prochaine livraison couverte');

		foreach([2, 3, 4, 5, 6] as $position) {
			$this->assertTrue($this->done($ePass, $position), 'décor : livraison '.$position.' débitée');
		}

		$this->assertCell('<div><span class="color-muted">Réglé en entier</span></div>', $ePass, 'les six livraisons débitées');

	}

	private function assertCell(string $expected, Pass $ePass, string $case): void {

		// L'espace insécable devant la date, écrite en clair dans la valeur attendue
		$cell = str_replace('&nbsp;', ' ', PassUi::getPaymentListCell($this->getConsolePass($ePass)));

		$this->assertEquals($expected, $cell, $case);

	}

	// L'abonnement que la page des abonnements prépare, terminé ou résilié compris
	private function getConsolePass(Pass $ePass): Pass {
		return $this->getConsoleData()->cPassFound[$ePass['id']];
	}

	private function createCountOffer(): Offer {
		return $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]);
	}

	// Un règlement de la souscription, noté à la main, ou encaissé par un prestataire, qui seul en règle une échéance en partie
	private function pay(Pass $ePass, float $amount, bool $collected = FALSE): void {

		$cPayment = new \Collection([new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		])]);

		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePass['sale']['id']), $cPayment, $collected));

	}

}
?>
