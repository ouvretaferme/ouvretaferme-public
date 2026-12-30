<?php
namespace pass;

/**
 * Le mode par défaut du client et la cagnotte, sur la vente d'un abonnement et sur ses avoirs. À leur naissance, ils
 * attendent ce mode, sauf la cagnotte, et un abonnement réglé par elle n'en attend aucun (`PaymentLib::getDefaultMethod()`).
 *
 * « Payé » recréditerait la cagnotte d'un client que son offre ne fait pas régler par elle. Depuis les listes, « Payé » et
 * le choix du mode la refusent donc sur la vente et la facture d'un tel abonnement, sur ses avoirs et leurs factures. Le
 * vendeur choisit un autre mode, puis « Payé », ou passe par « Noter le remboursement ».
 *
 * À l'inverse, la vente d'un abonnement réglé par la cagnotte ne reçoit que les débits de ses livraisons faites : la liste
 * des ventes n'ouvre ni « Payé » ni le choix du mode, et le serveur refuse les deux, par n'importe quel mode.
 *
 * « Payé » demande un mode attendu : quand aucun geste ne pose celui du cas, le décor l'écrit (`awaitWithoutGesture()`).
 *
 * Le panneau de règlement, qui ne propose pas la cagnotte et la refuse, est dans `WalletOrdinary`. Les montants rendus sont
 * dans `CreditNoteRefundLeft`.
 *
 * Lancement : dev/test package=pass file=CreditNoteWallet
 */
class CreditNoteWalletTest extends CreditNoteFixtureTest {

	/**
	 * Ce qu'attendent à leur naissance la vente d'un abonnement ordinaire, l'avoir d'une de ses livraisons, la vente d'un
	 * abonnement réglé par la cagnotte et une vente sans abonnement, selon le mode par défaut du client.
	 */
	public function testDefaultMethod(): void {

		$this->credit(25.0);

		$transfer = [[\payment\MethodLib::TRANSFER, \payment\Payment::NOT_PAID, NULL]];
		$wallet = [[\payment\MethodLib::WALLET, \payment\Payment::NOT_PAID, NULL]];

		foreach([
			'sans mode par défaut' => [new \payment\Method(), [], []],
			'virement par défaut' => [$this->getTransfer(), $transfer, $transfer],
			'cagnotte par défaut' => [$this->getWallet(), [], $wallet],
		] as $case => [$eMethodDefault, $expected, $expectedSale]) {

			$eCustomer = $eMethodDefault->empty() ? $this->getCustomer() : $this->setDefaultMethod($eMethodDefault);

			$this->assertEquals($expectedSale, $this->readMethods($this->createSale($eCustomer)), $case.' : témoin, une vente sans abonnement');

			$ePass = $this->subscribeCount(100.0, 5, 1);

			$this->assertEquals($expected, $this->readMethods($this->getSale($ePass)), $case.' : un abonnement ordinaire');

			$this->assertTrue($this->cancelDelivery($ePass, 5), $case.' : décor, une livraison annulée');
			$this->assertEquals($expected, $this->readMethods($this->getSale($this->getCreditNotes($ePass)->first())), $case.' : l\'avoir d\'une de ses livraisons');

			$this->assertEquals([], $this->readMethods($this->getSale($this->subscribeByWallet())), $case.' : un abonnement réglé par la cagnotte');

		}

	}

	/** Un client au virement par défaut : sa commande donne où virer pour l'abonnement ordinaire, et pas pour celui de la cagnotte. */
	public function testTransferAccount(): void {

		$this->setTransferAccount('IBAN du décor');
		$this->setDefaultMethod($this->getTransfer());

		$readAccount = fn(Pass $ePass): bool => str_contains(self::getText($this->renderCustomer($ePass)[1]), 'IBAN du décor');

		$this->assertTrue($readAccount($this->subscribeCount(100.0, 5, 1)), 'témoin : l\'abonnement à virer');
		$this->assertFalse($readAccount($this->subscribeByWallet()), 'l\'abonnement réglé par la cagnotte');

	}

	/** « Payé » se refuse en nommant l'avoir et laisse la cagnotte à 25 €. Un virement choisi, il rend les 50 €. */
	public function testPaidRefused(): void {

		$this->openWallet();

		foreach(['la vente' => FALSE, 'la facture' => TRUE] as $case => $invoiced) {

			[$ePass, $ePiece] = $this->createRefundable($invoiced);

			$this->awaitWithoutGesture($ePiece, $this->getWallet());
			$this->assertEquals([[\payment\MethodLib::WALLET, \payment\Payment::NOT_PAID, NULL]], $this->readMethods($ePiece), $case.' : témoin, l\'avoir attend la cagnotte');

			$this->assertEquals(
				[['Payment::method.passOrdinary', 'Choisissez un autre mode de règlement que la cagnotte pour rembourser l\'avoir '.$this->getPieceName($ePiece).'.']],
				$this->readPanelRefusal($this->postPaidForm($ePiece, $this->readPaidForm($ePiece))),
				$case.' : « Payé » se refuse'
			);
			$this->assertEquals([[[80.0], []], 25.0], [$this->readAmounts($ePass), $this->balance()], $case.' : rien n\'est rendu, la cagnotte reste à 25 €');

			$this->awaitTransfer($this->getPiecePage($ePiece), [$ePiece['id']]);

			$this->assertSaved($this->postPaidForm($ePiece, $this->readPaidForm($ePiece)), $case.' : « Payé » par virement');
			$this->assertEquals([[\payment\MethodLib::TRANSFER, \payment\Payment::PAID, -50.0]], $this->readMethods($ePiece), $case.' : 50 € rendus par virement');
			$this->assertEquals([[30.0, 0.0, 0.0], 25.0], [$this->readRecord($ePass), $this->balance()], $case.' : plus rien à rendre, la cagnotte reste à 25 €');

		}

	}

	/** « Noter le remboursement » de la fiche remplace la cagnotte attendue par le mode choisi. */
	public function testRefundRecorded(): void {

		$this->openWallet();

		foreach(['la vente' => FALSE, 'la facture' => TRUE] as $case => $invoiced) {

			[$ePass, $ePiece] = $this->createRefundable($invoiced);

			$this->awaitWithoutGesture($ePiece, $this->getWallet());
			$this->assertEquals([\payment\MethodLib::WALLET], array_column($this->readMethods($ePiece), 0), $case.' : témoin, l\'avoir attend la cagnotte');

			$this->assertRefunded($ePass, 50.0, $case);

			$this->assertEquals([[\payment\Payment::PAID, -50.0]], $this->readElementPayments($ePiece), $case.' : un seul règlement, les 50 € rendus');
			$this->assertFalse(in_array(\payment\MethodLib::WALLET, array_column($this->readMethods($ePiece), 0), TRUE), $case.' : par un autre mode que la cagnotte');
			$this->assertEquals([[30.0, 0.0, 0.0], 25.0], [$this->readRecord($ePass), $this->balance()], $case.' : plus rien à rendre, la cagnotte reste à 25 €');

		}

	}

	/**
	 * La cagnotte choisie depuis la liste pour la vente et la facture d'un abonnement que rien n'a réglé, puis pour l'avoir
	 * d'un autre et sa facture : chaque refus nomme la pièce, qui n'attend rien. Le virement s'y choisit.
	 */
	public function testMethodRefused(): void {

		$this->credit(25.0);

		$ePassOwed = $this->subscribeThree();
		$ePassInvoiced = $this->subscribeThree();

		$this->done($ePassInvoiced, 1);
		self::createInvoices($ePassInvoiced['sale']);

		$pieces = [
			'pour l\'abonnement de la vente' => $this->getPiece($ePassOwed['sale']),
			'pour l\'abonnement de la facture' => $this->getPiece($ePassInvoiced['sale']),
			'pour rembourser l\'avoir' => $this->createRefundable(FALSE)[1],
			'pour rembourser l\'avoir facturé' => $this->createRefundable(TRUE)[1],
		];

		foreach($pieces as $case => $ePiece) {

			$refusal = 'Choisissez un autre mode de règlement que la cagnotte '.str_replace(' facturé', '', $case).' '.$this->getPieceName($ePiece).'.';

			$this->assertEquals([], $this->readMethods($ePiece), $case.' : témoin, aucun mode n\'est attendu');
			$this->assertEquals([['Payment::method.passOrdinary', $refusal]], $this->readPanelRefusal($this->awaitWallet([$ePiece])), $case.' : la cagnotte se refuse');
			$this->assertEquals([], $this->readMethods($ePiece), $case.' : rien n\'est attendu');

			$this->awaitTransfer($this->getPiecePage($ePiece), [$ePiece['id']]);
			$this->assertEquals([[\payment\MethodLib::TRANSFER, \payment\Payment::NOT_PAID, NULL]], $this->readMethods($ePiece), $case.' : témoin, le virement est attendu');

		}

	}

	/**
	 * Une vente ordinaire de 12 € du même client, cochée avec celle d'un abonnement : la cagnotte s'y choisit, le refus ne
	 * nomme que l'abonnement, et « Payé » la débite de 12 €.
	 */
	public function testOrdinarySale(): void {

		$eCustomer = $this->openWallet();

		$eSalePass = $this->getPiece($this->subscribeThree()['sale']);

		$eSale = $this->createSale($eCustomer);
		$this->createItem($eSale, unitPrice: 12.0);

		$this->awaitTransfer('selling/sale', [$eSale['id']]);
		$this->assertEquals([[\payment\MethodLib::TRANSFER, \payment\Payment::NOT_PAID, NULL]], $this->readMethods($eSale), 'témoin : la vente ordinaire attend un virement');

		$this->assertEquals(
			[['Payment::method.passOrdinary', 'Choisissez un autre mode de règlement que la cagnotte pour l\'abonnement de la vente '.$this->getPieceName($eSalePass).'.']],
			$this->readPanelRefusal($this->awaitWallet([$eSalePass, $eSale])),
			'le refus ne nomme que la vente de l\'abonnement'
		);
		$this->assertEquals([[\payment\MethodLib::WALLET, \payment\Payment::NOT_PAID, NULL]], $this->readMethods($eSale), 'la vente ordinaire attend la cagnotte');

		$this->assertSaved($this->markPaid('selling/sale', [$eSale['id']]), '« Payé »');
		$this->assertEquals([[[\payment\MethodLib::WALLET, \payment\Payment::PAID, 12.0]], 13.0], [$this->readMethods($eSale), $this->balance()], 'la cagnotte la règle, et il y reste 13 €');

	}

	/**
	 * Six livraisons de 5 € réglées par la cagnotte. Le mode choisi poserait un règlement attendu, que « Payé » noterait de
	 * 30 € sans aucune livraison faite : un mode déjà attendu, « Payé » seul y suffirait, et la cagnotte passerait de 25 € à
	 * -5 €. Les deux gestes se refusent l'un après l'autre en nommant la vente, rien n'est écrit, et la première livraison
	 * faite débite ses 5 €.
	 */
	public function testWalletPassRefused(): void {

		$this->credit(25.0);
		$balance = 25.0;

		foreach(['aucun mode attendu' => new \payment\Method(), 'virement attendu' => $this->getTransfer(), 'cagnotte attendue' => $this->getWallet()] as $case => $eMethodAwaited) {

			$ePass = $this->subscribeByWallet();
			$eSale = $this->getPiece($ePass['sale']);

			if($eMethodAwaited->notEmpty()) {
				$this->awaitWithoutGesture($eSale, $eMethodAwaited);
			}

			$methods = $eMethodAwaited->empty() ? [] : [[$eMethodAwaited['fqn'], \payment\Payment::NOT_PAID, NULL]];
			$refusal = [['Payment::method.passWallet', 'Le client règle l\'abonnement de la vente '.$this->getPieceName($eSale).' par sa cagnotte, à chaque livraison faite.']];

			$this->assertEquals($methods, $this->readMethods($eSale), $case.' : témoin, ce que la vente attend');
			$this->assertEquals([[]], $this->readListGestures($eSale), $case.' : la liste n\'ouvre aucun des deux gestes');

			$this->assertEquals($refusal, $this->readPanelRefusal($this->awaitWallet([$eSale])), $case.' : le choix du mode se refuse');
			$this->assertEquals([$methods, $balance], [$this->readMethods($eSale), $this->balance()], $case.' : le mode attendu n\'a pas changé');

			$action = $this->markPaid('selling/sale', [$eSale['id']]);

			// Sans règlement attendu, la vente n'est pas « Non payé » et la route s'arrête avant le refus
			if($methods !== []) {
				$this->assertEquals($refusal, $this->readPanelRefusal($action), $case.' : « Payé » se refuse');
				$this->assertEquals($refusal, $this->readPanelRefusal($this->runOpen(fn() => $this->runPage('selling/sale', 'updatePaymentStatusCollection', 'GET', ['ids' => [(string)$eSale['id']]]))), $case.' : son panneau ne s\'ouvre pas');
			}

			$this->assertEquals([$methods, $balance], [$this->readMethods($eSale), $this->balance()], $case.' : rien n\'est payé, la cagnotte ne bouge pas');

			$this->done($ePass, 1);
			$balance -= 5.0;

			$this->assertEquals([[[\payment\MethodLib::WALLET, \payment\Payment::PAID, 5.0]], $balance], [$this->readMethods($eSale), $this->balance()], $case.' : la première livraison faite débite ses 5 €');

		}

	}

	/**
	 * Une vente ordinaire de 12 € du même client, réglée par la cagnotte et cochée avec celle de l'abonnement qu'elle règle :
	 * la liste lui ouvre les deux gestes, elle passe dans chacun des lots, et le refus ne nomme que l'abonnement.
	 */
	public function testWalletPassWithOrdinarySale(): void {

		$eCustomer = $this->openWallet();

		$eSalePass = $this->getPiece($this->subscribeByWallet()['sale']);
		$this->awaitWithoutGesture($eSalePass, $this->getWallet());

		$eSale = $this->createSale($eCustomer);
		$this->createItem($eSale, unitPrice: 12.0);

		$this->awaitTransfer('selling/sale', [$eSale['id']]);
		$this->assertEquals([[], ['accept-replace-payment', 'accept-pay-payment']], $this->readListGestures($eSalePass, $eSale), 'la liste n\'ouvre les deux gestes que sur la vente ordinaire');

		$refusal = [['Payment::method.passWallet', 'Le client règle l\'abonnement de la vente '.$this->getPieceName($eSalePass).' par sa cagnotte, à chaque livraison faite.']];

		$this->assertEquals($refusal, $this->readPanelRefusal($this->awaitWallet([$eSalePass, $eSale])), 'le choix du mode ne refuse que l\'abonnement');
		$this->assertEquals([[\payment\MethodLib::WALLET, \payment\Payment::NOT_PAID, NULL]], $this->readMethods($eSale), 'la vente ordinaire attend la cagnotte');

		$ids = [(string)$eSalePass['id'], (string)$eSale['id']];

		$inputs = self::parseRendered($this->renderPanel('selling/sale', 'updatePaymentStatusCollection', ['ids' => $ids]))->querySelectorAll('form input[type="hidden"][name^="ids["]');
		$this->assertEquals([(string)$eSale['id']], array_map(fn(\Dom\Element $input) => $input->getAttribute('value'), iterator_to_array($inputs, FALSE)), 'le panneau de « Payé » ne garde que la vente ordinaire');

		$this->assertEquals($refusal, $this->readPanelRefusal($this->markPaid('selling/sale', $ids)), '« Payé » ne refuse que l\'abonnement');
		$this->assertEquals([[[\payment\MethodLib::WALLET, \payment\Payment::PAID, 12.0]], 13.0], [$this->readMethods($eSale), $this->balance()], 'la cagnotte règle la vente ordinaire, et il y reste 13 €');
		$this->assertEquals([[\payment\MethodLib::WALLET, \payment\Payment::NOT_PAID, NULL]], $this->readMethods($eSalePass), 'rien n\'est noté sur l\'abonnement');

	}

	/** Trois abonnements cochés, ou dans la liste, lisent les offres autant de fois qu'un seul. */
	public function testWalletPassQueries(): void {

		$this->openWallet();

		$sales = array_map(fn() => $this->getPiece($this->subscribeByWallet()['sale']), range(1, 3));

		foreach($sales as $eSale) {
			$this->awaitWithoutGesture($eSale, $this->getWallet());
		}

		$gestures = [
			'la liste' => fn(array $sales) => $this->readListGestures(...$sales),
			'le choix du mode' => fn(array $sales) => $this->awaitWallet($sales),
			'« Payé »' => fn(array $sales) => $this->markPaid('selling/sale', array_map(fn(\selling\Sale $eSale) => $eSale['id'], $sales)),
		];

		foreach($gestures as $case => $gesture) {

			// Une première fois à vide, pour ce qui se garde en mémoire
			$gesture($sales);

			$countOffers = fn(array $sales): int => count(array_filter(\Database::capture(fn() => $gesture($sales)), fn(string $query) => str_contains($query, 'passOffer')));

			$one = $countOffers([$sales[0]]);

			$this->assertTrue($one > 0, $case.' : témoin, l\'offre est lue');
			$this->assertEquals($one, $countOffers($sales), $case.' : trois abonnements, autant de lectures qu\'un seul');

		}

	}

	// La cagnotte du client créditée de 25 €, et choisie pour mode par défaut sur sa fiche
	private function openWallet(): \selling\Customer {

		$this->credit(25.0);

		return $this->setDefaultMethod($this->getWallet());

	}

	private function getWallet(): \payment\Method {
		return \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::WALLET);
	}

	// Un mode attendu, écrit sans les listes ni le panneau, qui le refusent
	private function awaitWithoutGesture(\Element $ePiece, \payment\Method $eMethod): void {
		$this->runOpen(fn() => \payment\PaymentTransactionLib::updateNotPaidMethod($ePiece, $eMethod));
	}

	// Six livraisons de 5 €, que l'offre fait régler par la cagnotte à chaque livraison faite
	private function subscribeByWallet(): Pass {

		$eOffer = $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6, 'price' => 30.0, 'paymentMode' => Offer::WALLET]);

		return $this->runOpen(fn() => $this->subscribe($eOffer, ['startAt' => NULL], invoiced: FALSE));

	}

	// Les gestes de règlement que la liste des ventes ouvre sur la case de chaque vente, dans l'ordre demandé
	private function readListGestures(\selling\Sale ...$sales): array {

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/ventes', 'GET', ['id' => (string)$this->eStructure['id'], 'ids' => implode(',', array_map(fn(\selling\Sale $eSale) => $eSale['id'], $sales))])));
		$html = $this->runOpen(fn() => new \selling\SaleUi()->getListSales($data->eStructure, $data->cSale, $data->search, hide: ['items'], show: ['readerCheckout'], page: $data->page, cPaymentMethod: $data->cPaymentMethod));

		return array_map(fn(\selling\Sale $eSale) => array_values(array_intersect(
			['accept-replace-payment', 'accept-pay-payment'],
			explode(' ', $this->findRendered($html, 'input[name="batch[]"][value="'.$eSale['id'].'"]')->getAttribute('data-batch') ?? '')
		)), $sales);

	}

	// La cagnotte choisie pour les pièces cochées d'une même liste, comme `awaitTransfer()` le fait d'un virement
	private function awaitWallet(array $pieces): \Action {
		return $this->runOpen(fn() => $this->runPage($this->getPiecePage($pieces[0]), 'doUpdatePaymentNotPaidCollection', 'POST', ['ids' => array_map(fn(\Element $ePiece) => (string)$ePiece['id'], $pieces), 'paymentMethod' => (string)$this->getWallet()['id']]));
	}

	// Le mode, l'état et le montant de chaque règlement d'une pièce
	private function readMethods(\Element $ePiece): array {
		return \payment\PaymentTransactionLib::getAll($ePiece)->makeArray(fn(\payment\Payment $ePayment) => [$ePayment['method']['fqn'], $ePayment['status'], $ePayment['amountIncludingVat']]);
	}

}
?>
