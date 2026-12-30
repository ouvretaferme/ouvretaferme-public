<?php
namespace pass;

/**
 * Rendre au client le trop-perçu d'un abonnement sans facture. Il se note par « Noter le remboursement » de la fiche, sur
 * les avoirs de livraisons qui le fondent :
 *
 * - un règlement négatif ajouté à la vente à trop-perçu est refusé au panneau et par l'API, même quand la garde des
 *   montants (`PaymentLib::acceptPaidAmount()`) l'accepterait. Le refus est le même pour tous, une clé d'API agissant sous
 *   un compte qui n'est membre d'aucune structure : il dit qu'un administrateur note ce remboursement sur la fiche ;
 * - un règlement reçu s'y corrige à la baisse, et ne devient pas négatif, soldé ou à trop-perçu ;
 * - ni soldé ni à trop-perçu, un règlement négatif reprend sur la vente un chèque revenu impayé : il reste accepté, et se
 *   corrige ;
 * - « Payé » depuis la liste note sur l'avoir ce qui reste à rendre, et non son montant ;
 * - « Noter le remboursement » s'ouvre aussi sur ce qu'un prestataire encaisse après la résiliation, avec ou sans avoir ;
 * - l'administrateur peut en noter une part sur l'avoir, et la fiche garde le reste à rendre.
 *
 * L'abonnement soldé, qui n'accepte plus rien, est dans `SaleSettledPayment`.
 *
 * Lancement : dev/test package=pass file=SaleOverpaidRefund
 */
class SaleOverpaidRefundTest extends CreditNoteFixtureTest {

	const RECORD = [['Payment::passRefundRecord', 'Vous ne pouvez pas noter ce remboursement ici. Un administrateur de la structure peut le noter sur la fiche de l\'abonnement.']];
	const RECEIVED = [['Payment::passReceivedNegative', 'Un règlement reçu ne peut pas être négatif. Corrigez son montant, ou supprimez-le si vous ne l\'avez pas reçu.']];

	/**
	 * Résilié, 80 € reçus pour 30 € dus : ni les 50 € en trop ni les 80 € reçus ne se rendent sur la vente. Le règlement
	 * qu'elle porte s'y corrige encore.
	 */
	public function testRefusedOnSale(): void {

		$ePass = $this->createOverpaid();
		$eSale = $this->getSale($ePass);

		foreach([[-50.0, 30.0], [-80.0, 0.0]] as [$amount, $received]) {

			$this->assertTrue($eSale->acceptPaidAmount($received), 'témoin : la garde des montants accepte '.$received.' € reçus');

			$this->assertRefused($eSale, $amount, $this->patchSale(...), 'l\'administrateur, '.$amount.' €');
			$this->runAsSeller(fn() => $this->assertRefused($eSale, $amount, $this->patchSaleByApp(...), 'le vendeur, '.$amount.' €'));

		}

		$this->assertEquals([[80.0], []], $this->readAmounts($ePass), 'rien n\'est écrit');

		$input = $this->payFirstLine($this->readPanelForm($this->renderSalePanel($eSale)), 80.0);
		$input['paidAt'][0] = date('Y-m-d', \Clock::shift('-1 day'));

		$this->assertSaved($this->postSalePanel($input), 'la date du règlement');
		$this->assertEquals([[80.0, $input['paidAt'][0]]], array_map(fn(array $payment) => [$payment['amountIncludingVat'], $payment['paidAt']], $this->getApiPayments($eSale)), 'il porte la veille');
		$this->assertEquals([30.0, 0.0, 50.0], $this->readRecord($ePass), 'et les 50 € restent à rendre');

	}

	/** Les mêmes 80 € reçus pour 30 € dus : le vendeur corrige le règlement en 30 €, et plus rien n'est à rendre. */
	public function testReceivedLowered(): void {

		$ePass = $this->createOverpaid();

		$this->runAsSeller(fn() => $this->assertSaved($this->postSalePanel($this->payFirstLine($this->readPanelForm($this->renderSalePanel($ePass['sale'])), 30.0)), '80 € corrigés en 30 €'));

		$this->assertEquals([[[30.0], []], [30.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], 'le règlement est de 30 €, pour 30 € dus');

	}

	/**
	 * Deux règlements de 50 € et trois livraisons de 20 € faites, puis résilié : 60 € dus. Le second ne se corrige pas en
	 * remboursement, à trop-perçu comme une fois ramené à 30 €, remboursé de 20 € et l'abonnement soldé.
	 */
	public function testReceivedNeverNegative(): void {

		$ePass = $this->subscribeCount(100.0, 5, 2);

		$this->addPayment($this->getSale($ePass), 50.0);
		$this->addPayment($this->getSale($ePass), 50.0);
		$this->done($ePass, 3);
		$this->assertCanceled($ePass, 0.0, 'décor');

		$eSale = $this->getSale($ePass);

		$this->assertEquals([60.0, 0.0, 40.0], $this->readRecord($ePass), 'témoin : 60 € dus et 40 € à rendre');

		$this->assertNotNegative($eSale, -20.0, 30.0, $this->patchSale(...), 'à trop-perçu, l\'administrateur');
		$this->runAsSeller(fn() => $this->assertNotNegative($eSale, -20.0, 30.0, $this->patchSaleByApp(...), 'à trop-perçu, le vendeur'));

		$this->assertSaved($this->postSalePanel($this->correctSecond($eSale, 30.0)), 'décor : 50 € corrigés en 30 €');
		$this->assertRefunded($ePass, 20.0, 'décor');

		$this->assertEquals([60.0, 0.0, 0.0], $this->readRecord($ePass), 'témoin : l\'abonnement est soldé');

		$this->assertNotNegative($eSale, -10.0, 40.0, $this->patchSale(...), 'soldé, l\'administrateur');

		$this->assertEquals([[50.0, 30.0], [-20.0]], $this->readAmounts($ePass), 'rien n\'est écrit');

	}

	/** Ce que la même règle laisse passer : une ligne déjà négative qui le reste, et le règlement d'une vente ordinaire. */
	public function testNegativeStillCorrected(): void {

		$ePass = $this->subscribeCount(100.0, 5, 1);
		$this->addPayment($this->getSale($ePass), 100.0);

		foreach([50.0, -50.0] as $amount) {
			$this->assertSaved($this->postSalePanel($this->addLine($this->readPanelForm($this->renderSalePanel($ePass['sale'])), $amount)), 'décor : '.$amount.' €');
		}

		$input = $this->readPanelForm($this->renderSalePanel($ePass['sale']));
		$input['amountIncludingVat'][2] = '-40';

		$this->assertSaved($this->postSalePanel($input), '-50 € corrigés en -40 €');
		$this->assertEquals([[100.0, 50.0, -40.0], []], $this->readAmounts($ePass), 'la ligne reste négative');

		$eSaleOrdinary = $this->createOrdinarySale();

		$this->assertSaved($this->postSalePanel($this->payFirstLine($this->readPanelForm($this->renderSalePanel($eSaleOrdinary)), 10.0)), 'décor : 10 €');
		$this->assertSaved($this->postSalePanel($this->addLine($this->readPanelForm($this->renderSalePanel($eSaleOrdinary)), 2.0)), 'décor : 2 €');
		$this->assertSaved($this->postSalePanel($this->correctSecond($eSaleOrdinary, -2.0)), 'une vente ordinaire, 2 € corrigés en -2 €');

		$this->assertEquals([[\payment\Payment::PAID, 10.0], [\payment\Payment::PAID, -2.0]], $this->readElementPayments($eSaleOrdinary), 'les deux règlements sont notés');

	}

	/**
	 * En cours, sans avoir, deux échéances de 50 € réglées et déjà entrées en comptabilité : le vendeur reprend la seconde,
	 * dont le chèque est revenu impayé, par un règlement négatif.
	 */
	public function testBouncedWithoutCreditNote(): void {

		$ePass = $this->subscribeCount(100.0, 5, 2);

		$this->addPayment($this->getSale($ePass), 50.0);
		$this->addPayment($this->getSale($ePass), 50.0);

		// Sans build() ni journal : ce que pose l'import en comptabilité, qui fige le règlement
		\payment\Payment::model()
			->whereSale($ePass['sale'])
			->whereStatus(\payment\Payment::PAID)
			->update(['accountingHash' => 'zztest'.uniqid(), 'closed' => TRUE]);

		$this->runAsSeller(fn() => $this->assertSaved($this->postSalePanel($this->addLine($this->readPanelForm($this->renderSalePanel($ePass['sale'])), -50.0)), 'le chèque revenu impayé'));

		$this->assertEquals([[50.0, 50.0, -50.0], []], $this->readAmounts($ePass), 'les trois règlements sont sur la vente');

	}

	/** Résilié, 20 € reçus pour 30 € dus : rien n'est à rendre, et le règlement se reprend sur la vente. */
	public function testBouncedOnceCanceled(): void {

		$ePass = $this->subscribeThree();

		$this->done($ePass, 3);
		$this->assertCanceled($ePass, 0.0, 'décor');
		$this->addPayment($this->getSale($ePass), 20.0);

		$this->assertEquals([30.0, 10.0, 0.0], $this->readRecord($ePass), 'témoin : 30 € dus, 10 € à régler');

		$this->assertSaved($this->postSalePanel($this->addLine($this->readPanelForm($this->renderSalePanel($ePass['sale'])), -20.0)), 'le règlement repris');

		$this->assertEquals([[20.0, -20.0], []], $this->readAmounts($ePass), 'les deux règlements sont sur la vente');
		$this->assertEquals([30.0, 30.0, 0.0], $this->readRecord($ePass), 'et les 30 € sont de nouveau à régler');

	}

	/**
	 * Un lien de paiement réglé après la résiliation, 80 € : le geste que le refus indique s'ouvre et note le remboursement,
	 * sur l'avoir des livraisons annulées, ou sur la vente que la résiliation a annulée sans avoir.
	 */
	public function testCollectedOnceCanceled(): void {

		$cases = [
			'3 livrées, un avoir' => [3, 50.0, [30.0, 0.0, 0.0], [[80.0], [-50.0]]],
			'rien de livré, la vente annulée' => [0, 80.0, [0.0, 0.0, 0.0], [[80.0, -80.0], []]],
		];

		foreach($cases as $case => [$done, $overpaid, $record, $amounts]) {

			$ePass = $this->subscribeThree();

			$this->done($ePass, $done);
			$this->assertCanceled($ePass, 0.0, $case);

			\payment\PaymentTransactionLib::addCollection($this->getSale($ePass), new \Collection([
				new \payment\Payment([
					'structure' => $this->eStructure,
					'method' => $this->getTransfer(),
					'amountIncludingVat' => 80.0,
					'status' => \payment\Payment::PAID,
					'paidAt' => \Clock::date(),
				])
			]), collected: TRUE);

			$this->assertEquals($overpaid, $this->readRecord($ePass)[2], $case.' : témoin, ce qui est à rendre');

			$html = $this->renderPanel('pass/pass', 'refund', ['id' => (string)$ePass['id']]);
			$this->assertTrue(str_contains($html, \util\TextUi::money($overpaid)), $case.' : « Noter le remboursement » s\'ouvre sur ce montant');

			$this->assertRefunded($ePass, $overpaid, $case);

			$this->assertEquals([$record, $amounts], [$this->readRecord($ePass), $this->readAmounts($ePass)], $case.' : plus rien à rendre');

		}

	}

	/** Un avoir qui rend 50 € : l'administrateur en note 20 € dessus, puis « Noter le remboursement » les 30 € restants. */
	public function testPartOnCreditNote(): void {

		$ePass = $this->createOverpaid();
		$eSaleCredit = $this->getSale($this->getCreditNotes($ePass)->first());

		$this->assertSaved($this->postSalePanel($this->payFirstLine($this->readPanelForm($this->renderSalePanel($eSaleCredit)), -20.0)), 'le remboursement de 20 €');

		$this->assertEquals([[80.0], [-20.0]], $this->readAmounts($ePass), 'il est sur l\'avoir');
		$this->assertEquals([30.0, 0.0, 30.0], $this->readRecord($ePass), 'et 30 € restent à rendre');

		$this->assertRefunded($ePass, 30.0, 'le reste');

		$this->assertEquals([[80.0], [-20.0, -30.0]], $this->readAmounts($ePass), 'sur le même avoir');
		$this->assertEquals([30.0, 0.0, 0.0], $this->readRecord($ePass), 'plus rien n\'est à rendre');

	}

	/**
	 * « Payé » depuis la liste sur un avoir de 210 € qui rend 50 €, puis sur deux avoirs qui se les partagent, l'un d'une
	 * livraison annulée, 10 €, l'autre de la résiliation, 200 €, dont 40 € : le panneau annonce ce que le geste note.
	 */
	public function testPaidCollection(): void {

		$ePass = $this->createOverpaid();

		$this->assertCollectionPaid($this->getCreditNotes($ePass)->first(), 50.0);
		$this->assertEquals([[[80.0], [-50.0]], [30.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], 'un avoir : 50 € notés, plus rien à rendre');

		$ePass = $this->subscribeThree();

		$this->addPayment($this->getSale($ePass), 80.0);
		$this->assertTrue($this->cancelDelivery($ePass, self::DELIVERIES), 'décor : une livraison annulée');
		$this->done($ePass, 3);
		$this->assertCanceled($ePass, 0.0, 'décor');

		$cSaleCredit = $this->getCreditNotes($ePass);

		$this->assertEquals([-10.0, -200.0], $cSaleCredit->getColumn('priceIncludingVat'), 'témoin : les deux avoirs');
		$this->assertEquals([30.0, 0.0, 50.0], $this->readRecord($ePass), 'témoin : 50 € à rendre');

		$this->assertCollectionPaid($cSaleCredit->last(), 40.0);
		$this->assertCollectionPaid($cSaleCredit->first(), 10.0);

		$this->assertEquals([[[80.0], [-40.0, -10.0]], [30.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], 'deux avoirs : 40 € puis 10 € notés, plus rien à rendre');

	}

	/**
	 * Un avoir qui rend 50 €, dont 20 € déjà notés. « Payé » ne s'y propose plus, comme sur toute vente payée en partie, et
	 * l'enregistrement n'y noterait que les 30 € restants. Aucun geste ne laisse un moyen attendu à côté d'un remboursement
	 * noté : le test l'écrit.
	 */
	public function testPaidCollectionPart(): void {

		$ePass = $this->createOverpaid();
		$eSaleCredit = $this->getSale($this->getCreditNotes($ePass)->first());

		$this->assertSaved($this->postSalePanel($this->payFirstLine($this->readPanelForm($this->renderSalePanel($eSaleCredit)), -20.0)), 'décor : 20 € remboursés');

		$eSaleCredit = $this->getSale($eSaleCredit);

		\payment\PaymentTransactionLib::createForTransaction($eSaleCredit, new \payment\Payment([
			'method' => $this->getTransfer(),
			'status' => \payment\Payment::NOT_PAID,
			'paidAt' => NULL,
			'amountIncludingVat' => NULL,
		]));

		$this->assertEquals([\NotExpectedAction::class], $this->describeAction($this->markPaid('selling/sale', [$eSaleCredit['id']])), 'la liste ne le prend plus');

		\payment\PaymentTransactionLib::updatePaid($eSaleCredit);

		$this->assertEquals([[[80.0], [-20.0, -30.0]], [30.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], 'le reste est noté, et plus rien n\'est à rendre');

	}

	// 80 € réglés, trois livraisons faites, puis résilié : 30 € dus, 50 € à rendre
	private function createOverpaid(): Pass {

		$ePass = $this->subscribeThree();

		$this->addPayment($this->getSale($ePass), 80.0);
		$this->done($ePass, 3);
		$this->assertCanceled($ePass, 0.0, 'décor');

		$this->assertEquals([30.0, 0.0, 50.0], $this->readRecord($ePass), 'témoin : la fiche dit 30 € dus et 50 € à rendre');

		return $ePass;

	}

	// Le panneau de la vente et l'API refusent `$amount` ajouté à ses règlements. `$patch` écrit par une clé, dont la session est le
	// compte d'API et la personne un administrateur, ou par le jeton de l'appli de caisse, au nom du compte connecté
	private function assertRefused(\selling\Sale $eSale, float $amount, \Closure $patch, string $case): void {

		$this->assertEquals(self::RECORD, $this->readPanelRefusal($this->postSalePanel($this->addLine($this->readPanelForm($this->renderSalePanel($eSale)), $amount))), $case.' : le panneau');
		$this->assertEquals([400, self::RECORD], $patch('payments', $eSale, ['payments' => [...$this->getApiPayments($eSale), $this->getApiPayment($amount)]]), $case.' : l\'API');

	}

	/**
	 * Le panneau et l'API (`$patch`, comme `assertRefused()`) refusent de corriger le second règlement en `$amount`, que la
	 * garde des montants accepterait pour un reçu de `$received`.
	 */
	private function assertNotNegative(\selling\Sale $eSale, float $amount, float $received, \Closure $patch, string $case): void {

		$this->assertTrue($this->getSale($eSale)->acceptPaidAmount($received), $case.' : témoin, la garde des montants accepte '.$received.' € reçus');

		$payments = $this->getApiPayments($eSale);
		$payments[1]['amountIncludingVat'] = $amount;

		$this->assertEquals(self::RECEIVED, $this->readPanelRefusal($this->postSalePanel($this->correctSecond($eSale, $amount))), $case.' : le panneau');
		$this->assertEquals([400, self::RECEIVED], $patch('payments', $eSale, ['payments' => $payments]), $case.' : l\'API');

	}

	// Le panneau d'une vente à deux règlements, le second corrigé en `$amount`
	private function correctSecond(\selling\Sale $eSale, float $amount): array {

		$input = $this->readPanelForm($this->renderSalePanel($eSale));
		$input['amountIncludingVat'][1] = (string)$amount;

		return $input;

	}

	// Un virement attendu sur l'avoir puis « Payé », dont le panneau dit deux fois le montant : son total et sa ligne
	private function assertCollectionPaid(\selling\Sale $eSaleCredit, float $refund): void {

		$ids = [(string)$eSaleCredit['id']];

		$this->awaitTransfer('selling/sale', $ids);

		$html = $this->renderPanel('selling/sale', 'updatePaymentStatusCollection', ['ids' => $ids]);
		$this->assertEquals(2, substr_count($html, \util\TextUi::money(-$refund)), 'le panneau annonce '.$refund.' € rendus');

		$this->assertSaved($this->postPaidForm($eSaleCredit, $this->readPaidForm($eSaleCredit)), '« Payé »');
		$this->assertEquals([[\payment\Payment::PAID, -$refund]], $this->readElementPayments($eSaleCredit), $refund.' € sont notés sur l\'avoir');

	}

}
?>
