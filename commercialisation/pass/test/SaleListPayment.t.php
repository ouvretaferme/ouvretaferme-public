<?php
namespace pass;

/**
 * Ce que l'abonnement d'une vente doit déjà, préparé pour la liste des ventes (`PassLib::fillBySales()`), où la ligne de
 * sa souscription le dit (`PassUi::getSalePayment()`) : le reste dû du filtre de la console des abonnements
 * (`Pass::getOwedToDate()`), et s'il est soldé (`isSettled`).
 *
 * - réglé par la cagnotte, il ne doit rien quand chaque livraison faite est débitée, même si sa vente de souscription
 *   n'est payée qu'en partie, et doit sinon les parts des livraisons faites que la cagnotte n'a pas réglées, comme sa
 *   fiche les chiffre (`walletDue`) ; sans rien devoir, il dit la cagnotte à créditer quand elle ne couvre pas la
 *   prochaine livraison, et la dit désactivée, comme la fiche, quand elle l'est ;
 * - en plusieurs fois, une échéance à venir n'est pas encore due : il doit celle du jour de l'ajout, ne doit rien une fois
 *   qu'elle est réglée sans être soldé, puis, quarante jours après un ajout sans règlement, doit en retard ses deux
 *   premières échéances, le même montant que le filtre de la console ;
 * - réglé à l'ajout, il est soldé et ne doit rien ;
 * - marqué « Ne sera pas payé », il ne doit rien, et la liste des ventes, la feuille et l'export le disent, sauf quand il
 *   reste un trop-perçu à rendre.
 *
 * La feuille de distribution compte les abonnements qui restent à régler, la cagnotte sur ses seules livraisons faites.
 * Un abonnement livré deux fois le même jour dit le même reste dû sur ses deux lignes, et l'export ne l'écrit qu'une fois.
 *
 * L'offre à cagnotte est celle de `WalletFixtureTest` : six livraisons à 30 €, 5 € la part, comme l'offre à la demande
 * réglée à la souscription.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=SaleListPayment
 */
class SaleListPaymentTest extends WalletFixtureTest {

	// Deux livraisons faites et débitées, sur 25 € de cagnotte : 10 € réglés sur 30 €
	public function testWalletCoveredOwesNothing(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(25.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->done($ePass, 2));

		// Témoin : la vente de souscription n'est payée qu'en partie, ce que la liste lisait à tort
		$this->assertEquals(\selling\Sale::PARTIAL_PAID, $this->getSale($ePass)['paymentStatus'], 'décor : la souscription est payée en partie');

		$this->assertEquals(0.0, $this->getRecordData($ePass)['walletDue'], 'la fiche : rien de dû');

		$ePassList = $this->getListPass($this->getDeliverySale($ePass, 2));

		$this->assertEquals([0.0, 0.0], [$ePassList['walletDue'], $ePassList->getOwedToDate()], 'la liste : rien de dû sur les livraisons faites');
		$this->assertFalse($ePassList['isSettled'], 'la liste : pas soldé, quatre livraisons restent à débiter');

		$this->assertEquals(0, $this->getSheetData()->unpaid, 'la feuille ne compte aucun abonnement à régler');

		$this->assertEquals([Pass::PAYMENT_UP_TO_DATE, Pass::PAYMENT_UP_TO_DATE], [$ePassList->getPaymentStatus(), $this->getListPass($ePass['sale'])->getPaymentStatus()], 'la liste le dit à jour, sur la livraison comme sur la souscription');

	}

	// Deux livraisons faites sur 3 € de cagnotte : aucune part débitée, puis une seule après un crédit de 4 €
	public function testWalletOwesItsDoneDeliveries(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(3.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->done($ePass, 2));

		$ePassList = $this->getListPass($this->getDeliverySale($ePass, 1));

		$this->assertEquals([10.0, 10.0], [$ePassList['walletDue'], $ePassList->getOwedToDate()], 'la liste : les deux parts des livraisons faites, pas l\'abonnement entier');
		$this->assertEquals(Pass::PAYMENT_OWED, $ePassList->getPaymentStatus(), 'la vente dit un reste dû');

		$this->credit(4.0);

		$this->assertEquals(5.0, $this->getRecordData($ePass)['walletDue'], 'la fiche : une part reste due');

		$ePassList = $this->getListPass($this->getDeliverySale($ePass, 1));

		$this->assertEquals([5.0, 5.0], [$ePassList['walletDue'], $ePassList->getOwedToDate()], 'la liste : la part restée due, comme la fiche');

		$this->assertEquals(5.0, $this->getListPass($ePass['sale'])->getOwedToDate(), 'la souscription : la même part restée due');

		$this->assertEquals(1, $this->getSheetData()->unpaid, 'la feuille compte l\'abonnement à régler');

	}

	/**
	 * Une livraison faite et débitée, qui vide la cagnotte : rien n'est dû, et la prochaine livraison n'est pas couverte.
	 * La liste le prépare pour la vente de la livraison comme pour celle de la souscription, la ligne de la souscription
	 * l'écrit, et un crédit de la part suivante le retire.
	 */
	public function testWalletMissingForNextDelivery(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(5.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->assertEquals(0.0, $this->balance(), 'décor : la cagnotte est vide');

		$eSale = $this->getDeliverySale($ePass, 1);
		$missing = '>'.s("Cagnotte à créditer").'</span>';

		foreach(['livraison' => $eSale, 'souscription' => $ePass['sale']] as $case => $eSaleList) {

			$ePassList = $this->getListPass($eSaleList);

			$this->assertEquals([0.0, 5.0, Pass::PAYMENT_WALLET], [$ePassList->getOwedToDate(), $ePassList->getWalletMissing(), $ePassList->getPaymentStatus()], 'la liste, vente de la '.$case.' : rien de dû, et 5 € manquent pour la suivante');

		}

		$this->assertTrue(str_contains($this->renderSubscriptionPayment($ePass), $missing), 'la ligne de la souscription l\'écrit');
		$this->assertEquals([s("Cagnotte à créditer")], $this->getSheetPayments(), 'la feuille aussi');
		$this->assertEquals([[s("Cagnotte à créditer"), NULL], [s("Cagnotte à créditer"), NULL]], $this->getExportPayments(self::TODAY), 'et l\'export, sur chaque produit');

		$this->credit(5.0);

		$this->assertEquals(Pass::PAYMENT_UP_TO_DATE, $this->getListPass($eSale)->getPaymentStatus(), 'créditée de la part suivante : la liste dit à jour');
		$this->assertFalse(str_contains($this->renderSubscriptionPayment($ePass), $missing), 'et la ligne de la souscription ne l\'écrit plus');

	}

	/**
	 * La même cagnotte, désactivée alors que cinq livraisons restent à faire : la ligne de la souscription, celle de la date,
	 * la feuille et l'export disent « Cagnotte désactivée », les mots de la fiche, et ne demandent plus de la créditer.
	 */
	public function testWalletDisabledForNextDelivery(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(5.0);

		$this->assertTrue($this->done($ePass, 1));

		$missing = '>'.s("Cagnotte à créditer").'</span>';

		$this->assertTrue(str_contains($this->renderDate(self::TODAY), $missing), 'témoin : active et vide, la ligne de la date dit de la créditer');

		// Sans `WalletLib::disable()`, qui refuse tant qu'une livraison reste à faire : le cas est celui d'une cagnotte
		// désactivée avant cette garde
		\selling\Customer::model()->update($ePass['customer'], ['wallet' => NULL]);

		$disabled = '>'.s("Cagnotte désactivée").'</span>';

		foreach(['la ligne de la souscription' => $this->renderSubscriptionPayment($ePass), 'la ligne de la date' => $this->renderDate(self::TODAY)] as $case => $html) {
			$this->assertEquals([TRUE, FALSE], [str_contains($html, $disabled), str_contains($html, $missing)], $case.' la dit désactivée, et non à créditer');
		}

		$this->assertEquals([s("Cagnotte désactivée")], $this->getSheetPayments(), 'la feuille la dit désactivée');
		$this->assertEquals([[s("Cagnotte désactivée"), NULL], [s("Cagnotte désactivée"), NULL]], $this->getExportPayments(self::TODAY), 'l\'export aussi');

	}

	// En trois fois, rien de réglé, une échéance par mois depuis l'ajout, la 1re livraison faite le jour de l'ajout
	public function testUpcomingInstalmentIsNotOwed(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->runOpen(fn() => $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3]));
		$this->assertTrue($this->done($ePass, 1));

		$eSale = $this->getDeliverySale($ePass, 1);

		$ePassList = $this->getListPass($eSale);

		$this->assertEquals(10.0, $ePassList->getOwedToDate(), 'la liste : l\'échéance du jour, pas les deux à venir');
		$this->assertEquals(Pass::PAYMENT_OWED, $ePassList->getPaymentStatus(), 'la vente dit un reste dû');
		$this->assertEquals(10.0, $this->getListPass($ePass['sale'])->getOwedToDate(), 'la souscription : l\'échéance du jour');

		$this->setClock(date('Y-m-d H:i:s', strtotime(self::TODAY.' + 40 days')));

		$ePassList = $this->getListPass($eSale);

		$this->assertEquals(20.0, $ePassList->getOwedToDate(), 'la liste : les deux premières échéances, pas la troisième');
		$this->assertEquals(20.0, $this->getConsoleOwed($ePass), 'le même reste dû que la console');
		$this->assertEquals(20.0, $this->getListPass($ePass['sale'])->getOwedToDate(), 'la souscription : le même reste dû');
		$this->assertEquals(Pass::PAYMENT_LATE, $ePassList->getPaymentStatus(), 'la vente dit un retard');

	}

	// En trois fois, la première échéance réglée le jour de l'ajout : les deux à venir ne sont pas dues
	public function testUpToDateInstalmentIsNotSettled(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->runOpen(fn() => $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3]));
		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePass['sale']['id']), $this->getManualPayment(10.0)));
		$this->assertTrue($this->done($ePass, 1));

		$eSale = $this->getDeliverySale($ePass, 1);

		$ePassList = $this->getListPass($eSale);

		$this->assertFalse($ePassList['isSettled'], 'témoin : la souscription reste à régler');
		$this->assertEquals([0.0, Pass::PAYMENT_UP_TO_DATE], [$ePassList->getOwedToDate(), $ePassList->getPaymentStatus()], 'la liste : rien de dû, à jour et pas payé');
		$this->assertEquals(0.0, $this->getListPass($ePass['sale'])->getOwedToDate(), 'la souscription : rien de dû');

	}

	/**
	 * En trois fois, rien de réglé, livré deux fois le même jour, quarante jours après l'ajout : ses deux lignes de la feuille
	 * disent les 20 € des deux premières échéances, et l'export ne les écrit qu'une fois. Chaque livraison a deux produits,
	 * donc deux lignes d'export.
	 */
	public function testTwiceSameDayInstalments(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->runOpen(fn() => $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3]));

		$this->setClock('2027-01-14 12:00:00');

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->done($ePass, 2));

		$this->assertTwiceSameDay($ePass, '2027-01-14', 20.0);

	}

	// Réglé par la cagnotte, vide, et livré deux fois le même jour : de même pour les 10 € de ses deux livraisons
	public function testTwiceSameDayWallet(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->done($ePass, 2));

		$this->assertTwiceSameDay($ePass, self::TODAY, 10.0);

	}

	/**
	 * Une livraison faite, puis « Ne sera pas payé » sur la vente de la souscription : la liste des ventes ne dit plus de
	 * reste dû, et ni la feuille ni l'export ne le réclament.
	 */
	public function testNeverPaid(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->runOpen(fn() => $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3]));
		$this->assertTrue($this->done($ePass, 1));

		$eSale = $this->getDeliverySale($ePass, 1);

		$this->assertEquals([Pass::PAYMENT_OWED, 1], [$this->getListPass($eSale)->getPaymentStatus(), $this->getSheetData()->unpaid], 'témoin : il doit l\'échéance du jour');

		$owed = '>'.s("{value} à régler", \util\TextUi::money(10.0)).'</div>';

		$this->assertTrue(str_contains($this->renderSubscriptionPayment($ePass), $owed), 'témoin : la ligne de la souscription l\'écrit');

		$action = $this->runPage('selling/sale', 'doUpdateNeverPaid', 'POST', ['id' => (string)$ePass['sale']['id']]);
		$this->assertTrue($action instanceof \ReloadAction, 'le geste passe : '.json_encode($this->describeAction($action)));

		$ePassList = $this->getListPass($eSale);

		$this->assertEquals([0.0, Pass::PAYMENT_NEVER_PAID], [$ePassList->getOwedToDate(), $ePassList->getPaymentStatus()], 'la liste : rien de dû, et ce qui ne sera pas payé');
		$this->assertEquals(0, $this->getSheetData()->unpaid, 'la feuille ne compte aucun abonnement à régler');

		$status = \payment\PaymentTransactionUi::getPaymentStatusLabel(\selling\Sale::NEVER_PAID, isRefund: FALSE);

		$this->assertEquals([[$status, NULL], [$status, NULL]], $this->getExportPayments(self::TODAY), 'l\'export le dit sur chaque produit, sans reste à régler');

		$payment = $this->renderSubscriptionPayment($ePass);

		$this->assertTrue(str_contains($payment, '>'.$status.'</div>'), 'la ligne de la souscription l\'écrit');
		$this->assertFalse(str_contains($payment, $owed), 'à la place du reste dû');

	}

	// La même souscription, réglée à l'ajout
	public function testPaidOwesNothing(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->runOpen(fn() => $this->subscribe($this->createCountOffer(), ['startAt' => NULL] + $this->getPaid(self::TODAY)));
		$this->assertTrue($this->done($ePass, 1));

		$ePassList = $this->getListPass($this->getDeliverySale($ePass, 1));

		$this->assertEquals([TRUE, 0.0], [$ePassList['isSettled'], $ePassList->getOwedToDate()], 'la liste : soldé, rien de dû');
		$this->assertEquals(Pass::PAYMENT_PAID, $ePassList->getPaymentStatus(), 'la vente le dit payé');

	}

	// 20 € réglés en trois fois, résilié après deux livraisons qui en valent 10 : 10 € de trop-perçu, qui restent à rendre
	// une fois sa finale marquée « Ne sera pas payée »
	public function testCanceledOverpaid(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->runOpen(fn() => $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3]));
		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePass['sale']['id']), $this->getManualPayment(20.0)));

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->done($ePass, 2));
		$this->assertTrue($this->runOpen(fn() => PassLib::cancel($this->getCancelReason($ePass))), 'résilié');

		$ePassList = $this->getListPass($this->getDeliverySale($ePass, 2));

		$this->assertEquals([10.0, Pass::PAYMENT_OVERPAID], [$ePassList['overpaid'], $ePassList->getPaymentStatus()], 'la vente dit le trop-perçu');

		$eInvoice = \selling\SaleLib::getById($ePass['sale']['id'])['invoice'];

		if($this->assertDecorPresent($eInvoice->notEmpty(), 'la facture finale') === FALSE) {
			return;
		}

		// Écrit sans build() : seul compte ici l'ordre des deux états. Le panneau de règlement accepte la marque sur une finale
		// que ses seuls acomptes règlent, dont l'état reste vide
		\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => \selling\Invoice::NEVER_PAID]);

		$ePassList = $this->getListPass($this->getDeliverySale($ePass, 2));

		$this->assertTrue($ePassList->isNeverPaid(), 'témoin : la marque est lue');
		$this->assertEquals([10.0, Pass::PAYMENT_OVERPAID], [$ePassList['overpaid'], $ePassList->getPaymentStatus()], 'la liste : la somme à rendre se dit avant la marque');

		$this->assertTrue(str_contains($this->renderSubscriptionPayment($ePass), '>'.s("{value} à rembourser", \util\TextUi::money(10.0)).'</span>'), 'la ligne de la souscription : de même');
		$this->assertEquals([s("À rembourser"), s("À rembourser")], $this->getSheetPayments(), 'la feuille : sur ses deux livraisons du jour');
		$this->assertEquals(array_fill(0, 4, [s("À rembourser"), NULL]), $this->getExportPayments(self::TODAY), 'l\'export : sur chaque produit de ses deux livraisons');

	}

	// Une cagnotte résiliée après une livraison débitée : la part débitée est acquise, sans trop-perçu
	public function testWalletCanceledHasNoOverpaid(): void {

		$this->setClock(self::TODAY);

		$ePass = $this->subscribeWallet($this->createWalletOffer());
		$this->credit(25.0);

		$this->assertTrue($this->done($ePass, 1));
		$this->assertTrue($this->runOpen(fn() => PassLib::cancel($this->getCancelReason($ePass))), 'résilié');

		$ePassList = $this->getListPass($this->getDeliverySale($ePass, 1));

		$this->assertEquals(Pass::CANCELED, PassLib::getById($ePass['id'])['status'], 'décor : résilié');
		$this->assertEquals(0.0, $ePassList->getOwedToDate(), 'la part de la livraison faite est réglée');
		$this->assertEquals([TRUE, Pass::PAYMENT_PAID], [$ePassList['isSettled'], $ePassList->getPaymentStatus()], 'la vente le dit payé, pas en trop-perçu sur une part débitée');

	}

	// Résiliation après la dernière livraison faite
	private function getCancelReason(Pass $ePass): Pass {

		$cDeliveryDone = DeliveryLib::getByPass($ePass)->find(fn(Delivery $e) => $e['status'] === Delivery::DONE);

		return new Pass(['id' => $ePass['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => $cDeliveryDone->last()['id']]);

	}

	// Un règlement noté au panneau de la vente
	private function getManualPayment(float $amount): \Collection {

		return new \Collection([new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		])]);

	}

	private function createCountOffer(): Offer {
		return $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]);
	}

	// L'abonnement seul de la date, livré deux fois : le même reste dû sur ses deux lignes, écrit une fois par l'export
	private function assertTwiceSameDay(Pass $ePass, string $date, float $owed): void {

		$data = $this->getSheetData($date);
		$cDelivery = $data->ccDelivery[$ePass['customer']['id']];

		$this->assertEquals([$ePass['id'], $ePass['id']], $cDelivery->getColumnCollection('pass')->getIds(), 'décor : les deux livraisons du même abonnement');
		$this->assertEquals([$owed, $owed], $cDelivery->makeArray(fn(Delivery $eDelivery) => $eDelivery['pass']->getOwedToDate()), 'la feuille : le même reste dû sur les deux lignes');
		$this->assertEquals(1, $data->unpaid, 'la feuille compte l\'abonnement une fois');

		$this->assertEquals([
			[s("À régler"), \util\TextUi::csvNumber($owed)],
			[s("À régler"), NULL],
			[s("À régler"), NULL],
			[s("À régler"), NULL],
		], $this->getExportPayments($date), 'l\'export : à régler sur chaque ligne, le montant sur la première seule');

	}

	// Ce que la feuille d'une date écrit du règlement, une ligne par livraison
	private function getSheetPayments(string $date = self::TODAY): array {

		$data = $this->getSheetData($date);
		$html = new DeliveryUi()->getPdf($data->eStructure, $data->date, $data->ccDelivery, $data->deliveries, $data->unpaid, $data->products, $data->cOfferClosed, FALSE);

		preg_match_all('/<td>([^<]*)<\/td><td class="pass-sheet-pdf-check">/', $html, $matches);

		return $matches[1];

	}

	// Le règlement et le reste à régler de chaque ligne que la route exporte, une par produit de chaque livraison de la date
	private function getExportPayments(string $date): array {

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'csv', 'GET', ['structure' => (string)$this->eStructure['id'], 'date' => $date]));

		$this->assertTrue($action instanceof \CsvAction, get_class($action));

		return array_map(fn(array $line) => [$line[10], $line[11]], array_slice(new \ReflectionProperty(\CsvAction::class, 'lines')->getValue($action), 1));

	}

	// Le reste dû de l'abonnement sous « Reste dû », dans la console
	private function getConsoleOwed(Pass $ePass): float {

		$ePassConsole = $this->getOwedPasses($this->getConsoleData()->owed)[$ePass['id']] ?? NULL;

		$this->assertDecorPresent($ePassConsole !== NULL, 'l\'abonnement est sous « Reste dû »');

		return ($ePassConsole === NULL) ? -1.0 : $ePassConsole['owed'];

	}

	// La vente de la livraison de rang donné
	private function getDeliverySale(Pass $ePass, int $position): \selling\Sale {

		$eDelivery = $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first();

		$this->assertDecorPresent($eDelivery !== NULL and $eDelivery['sale']->notEmpty(), 'la livraison '.$position.' a sa vente');

		return $eDelivery['sale'];

	}

	// L'abonnement que la liste des ventes prépare pour la ligne de la vente
	private function getListPass(\selling\Sale $eSale): Pass {

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/ventes', 'GET', ['id' => (string)$this->eStructure['id'], 'ids' => (string)$eSale['id']])));

		$this->assertEquals([$eSale['id']], $data->cSale->getIds(), 'la liste porte la vente');

		return $data->cSale->first()['ePassSource'];

	}

	// Le règlement que la liste des ventes écrit sur la ligne de la souscription
	private function renderSubscriptionPayment(Pass $ePass): string {
		return PassUi::getSalePayment($this->getListPass($ePass['sale']));
	}

	// Le corps de la page d'une date
	private function renderDate(string $date): string {

		return $this->renderView('pass/delivery', '/ferme/{id}/abonnements/livraisons/{date}', [
			'id' => (string)$this->eStructure['id'],
			'structure' => (string)$this->eStructure['id'],
			'date' => $date,
		])[1];

	}

	// La feuille de distribution de la date, lue sur l'adresse signée comme Puppeteer la lit (`DeliverySheetTest::getRemoteData()`)
	private function getSheetData(string $date = self::TODAY): \stdClass {

		$url = \Lime::signRemote('selling', '/pass/delivery:getPdf?structure='.$this->eStructure['id'].'&date='.$date.'&phone=0');

		$get = [];
		parse_str(parse_url($url, PHP_URL_QUERY), $get);

		$requestUri = $_SERVER['REQUEST_URI'] ?? NULL;
		$_SERVER['REQUEST_URI'] = $url;

		try {
			$data = $this->getViewData($this->runOpen(fn() => $this->runPage('pass/delivery', 'getPdf', 'GET', $get)));
		} finally {
			$_SERVER['REQUEST_URI'] = $requestUri;
		}

		$this->assertDecorPresent($data->deliveries > 0, 'la feuille du jour porte les livraisons faites');

		return $data;

	}

}
?>
