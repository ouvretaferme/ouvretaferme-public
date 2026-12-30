<?php
namespace pass;

/**
 * Qui note, corrige ou retire un règlement sur l'avoir d'un abonnement (`\selling\Sale::canUpdatePayment()`) : qui gère la
 * structure, et pas le vendeur, à la page de la vente comme par l'API. Les échéances, sur la vente de l'abonnement,
 * gardent le droit de la vente, et l'avoir d'une vente ordinaire ne change pas. Une vente de caisse et une vente mère de
 * vente collective n'ont pas de règlement à noter, et la vente d'une adhésion d'AMAP garde le droit d'une vente.
 *
 * Lancement : dev/test package=pass file=CreditNotePaymentRight
 */
class CreditNotePaymentRightTest extends CreditNoteFixtureTest {

	const NOT_ALLOWED = [403, [['user_not_allowed', 'The user can not write this element']]];

	/** 80 € réglés, trois livraisons faites, résilié : 50 € à rendre, que l'administrateur seul note, corrige et retire. */
	public function testCreditNoteAdminOnly(): void {

		$ePass = $this->subscribeThree();

		$this->addPayment($this->getSale($ePass), 80.0);
		$this->done($ePass, 3);
		$this->assertCanceled($ePass, 0.0, 'décor');

		$eSaleCredit = $this->getSale($this->getCreditNotes($ePass)->first());

		$this->runAsSeller(function() use($eSaleCredit) {

			$this->assertPaymentsRefused($eSaleCredit, 'rien de noté');
			$this->assertFalse($this->hasPaymentLink($eSaleCredit), 'la page de l\'avoir n\'offre pas au vendeur le geste refusé');

		});

		$this->assertEquals([[80.0], []], $this->readAmounts($ePass), 'rien n\'est écrit');

		$this->assertTrue($this->hasPaymentLink($eSaleCredit), 'elle l\'offre à l\'administrateur');
		$this->assertSaved($this->postSalePanel($this->payFirstLine($this->readPanelForm($this->renderSalePanel($eSaleCredit)), -50.0)), 'l\'administrateur note le remboursement : il');

		$this->runAsSeller(fn() => $this->assertPaymentsRefused($eSaleCredit, '50 € rendus'));

		$payments = $this->getApiPayments($eSaleCredit);
		$payments[0]['amountIncludingVat'] = -40.0;

		$this->assertEquals([200, []], $this->patchSaleByApp('payments', $eSaleCredit, ['payments' => $payments]), 'l\'administrateur le corrige par l\'appli');
		$this->assertEquals([[80.0], [-40.0]], $this->readAmounts($ePass), 'à 40 €, que le vendeur n\'a pas changés');

		$this->assertEquals([200, []], $this->patchSaleByApp('payments', $eSaleCredit, ['payments' => []]), 'puis le retire');
		$this->assertEquals([[80.0], []], $this->readAmounts($ePass), 'l\'avoir n\'a plus de règlement');

	}

	/** Sur la vente de l'abonnement, le vendeur note une échéance au panneau et la corrige par l'appli. */
	public function testScheduleKeepsSaleRight(): void {

		$ePass = $this->subscribeThree();
		$eSale = $this->getSale($ePass);

		$this->runAsSeller(function() use($ePass, $eSale) {

			$this->assertTrue($this->hasPaymentLink($eSale), 'la fiche de l\'abonnement lui offre le geste');
			$this->assertSaved($this->postSalePanel($this->payFirstLine($this->readPanelForm($this->renderSalePanel($eSale)), 80.0)), 'l\'échéance');
			$this->assertEquals([[80.0], []], $this->readAmounts($ePass), '80 € notés');

			$payments = $this->getApiPayments($eSale);
			$payments[0]['paidAt'] = date('Y-m-d', \Clock::shift('-1 day'));

			$this->assertEquals([200, []], $this->patchSaleByApp('payments', $eSale, ['payments' => $payments]), 'il en corrige la date');
			$this->assertEquals([$payments[0]['paidAt']], array_column($this->getApiPayments($eSale), 'paidAt'), 'la veille');

			$this->assertEquals([200, []], $this->patchSaleByApp('payments', $eSale, ['payments' => []]), 'il la retire');
			$this->assertEquals([[], []], $this->readAmounts($ePass), 'plus rien de réglé');

			$this->assertEquals([200, []], $this->patchSaleByApp('neverPaid', $eSale), 'et dit que la vente ne sera pas payée');

		});

	}

	/** L'avoir d'une vente ordinaire : le vendeur y note le remboursement au panneau, puis le corrige par l'appli. */
	public function testOrdinaryCreditNoteUnchanged(): void {

		$eSaleCredit = $this->createCreditNoteOf($this->createOrdinarySale());

		$this->assertEquals([-12.0, TRUE], [$eSaleCredit['priceIncludingVat'], $eSaleCredit['pass']->empty()], 'témoin : un avoir de 12 €, hors abonnement');

		$this->runAsSeller(function() use($eSaleCredit) {

			$this->assertTrue($this->hasPaymentLink($eSaleCredit), 'la page de l\'avoir lui offre le geste');
			$this->assertSaved($this->postSalePanel($this->payFirstLine($this->readPanelForm($this->renderSalePanel($eSaleCredit)), -12.0)), 'le remboursement');

			$payments = $this->getApiPayments($eSaleCredit);
			$payments[0]['amountIncludingVat'] = -10.0;

			$this->assertEquals([200, []], $this->patchSaleByApp('payments', $eSaleCredit, ['payments' => $payments]), 'corrigé par l\'appli');
			$this->assertEquals([[\payment\Payment::PAID, -10.0]], $this->readElementPayments($eSaleCredit), '10 € rendus');

		});

	}

	/**
	 * Une vente de caisse et la vente mère d'une vente collective n'ont pas de règlement à noter, même pour l'administrateur.
	 * La vente d'une adhésion d'AMAP garde le droit d'une vente, lue avec les seules colonnes que l'adhésion en demande.
	 */
	public function testOtherSales(): void {

		$eSale = $this->createOrdinarySale();

		// Le profil seul change : le droit se juge sur lui, avant de rien lire d'autre
		$canUpdatePayment = fn(string $profile): bool => (clone $eSale)->merge(['profile' => $profile])->canUpdatePayment();

		$this->assertEquals([TRUE, FALSE, FALSE], array_map($canUpdatePayment, [\selling\Sale::SALE, \selling\Sale::SALE_MARKET, \selling\Sale::SHARED]), 'une vente, une vente de caisse, une vente mère collective');

		$eSaleMembership = \selling\Sale::model()
			->select(['id', ...\amap\Membership::getSelection()['sale']])
			->whereId($eSale)
			->get();

		$this->assertTrue($eSaleMembership->canUpdatePayment(), 'la vente d\'une adhésion, pour l\'administrateur');
		$this->runAsSeller(fn() => $this->assertTrue($eSaleMembership->canUpdatePayment(), 'et pour le vendeur'));

	}

	/** Les neuf routes de la page et les deux de l'API refusent l'avoir au compte connecté, pour son droit. */
	private function assertPaymentsRefused(\selling\Sale $eSaleCredit, string $case): void {

		$id = (string)$eSaleCredit['id'];
		$payments = $this->readElementPayments($eSaleCredit);

		$routes = [
			'updatePayment' => ['GET', ['id' => $id]],
			'updateOverpaid' => ['GET', ['id' => $id]],
			'updatePaymentStatusCollection' => ['GET', ['ids' => [$id]]],
			'doUpdatePaymentCollection' => ['POST', [
				'id' => $id,
				'payment' => ['', ''],
				'method' => [(string)$this->getTransfer()['id']],
				'status' => [\payment\Payment::PAID],
				'amountIncludingVat' => ['-30'],
				'paidAt' => [\Clock::date()],
			]],
			'doUpdateNeverPaid' => ['POST', ['id' => $id]],
			'doUpdateOverpaid' => ['POST', ['id' => $id, 'overpaidAllocation' => \selling\Sale::WALLET]],
			'doDeletePaymentCollection' => ['POST', ['id' => $id]],
			'doUpdatePaymentNotPaidCollection' => ['POST', ['ids' => [$id], 'paymentMethod' => (string)$this->getTransfer()['id']]],
			'doUpdatePaymentStatusCollection' => ['POST', ['ids' => [$id], 'paidAt' => \Clock::date()]],
		];

		foreach($routes as $route => [$method, $input]) {
			$this->assertEquals([\NotAllowedAction::class], $this->describeAction($this->runOpen(fn() => $this->runPage('selling/sale', $route, $method, $input))), $case.' : '.$route);
		}

		$this->assertEquals(self::NOT_ALLOWED, $this->patchSaleByApp('payments', $eSaleCredit, ['payments' => [$this->getApiPayment(-30.0)]]), $case.' : l\'API, un règlement');
		$this->assertEquals(self::NOT_ALLOWED, $this->patchSaleByApp('neverPaid', $eSaleCredit), $case.' : l\'API, « Ne sera pas payée »');

		$this->assertEquals($payments, $this->readElementPayments($eSaleCredit), $case.' : l\'avoir garde ses règlements');

	}

	// L'écran de la vente (`renderSaleOrRecord()`) ouvre-t-il son panneau de règlement ?
	private function hasPaymentLink(\selling\Sale $eSale): bool {
		return str_contains($this->renderSaleOrRecord($eSale), '/selling/sale:updatePayment?id='.$eSale['id']);
	}

}
?>
