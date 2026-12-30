<?php
namespace pass;

/**
 * Un règlement reçu pour un abonnement ne se corrige pas en montant négatif, sur sa vente comme sur sa facture, au panneau
 * comme par l'API. Le refus le dit, et non celui du montant total, que la même saisie peut aussi fausser. Un règlement reçu
 * se corrige à la baisse, et la facture d'une vente ordinaire accepte un montant négatif.
 *
 * La vente à trop-perçu ou soldée est dans `SaleOverpaidRefund`, la facture électronique dans
 * `\invoicing\FinalSettledInvoicingTest`.
 *
 * L'offre : 100 € pour cinq livraisons à la demande, 20 € par livraison, en deux échéances de 50 €.
 *
 * Lancement : dev/test package=pass file=ReceivedNegative
 */
class ReceivedNegativeTest extends CreditNoteFixtureTest {

	const REFUSAL = [['Payment::passReceivedNegative', 'Un règlement reçu ne peut pas être négatif. Corrigez son montant, ou supprimez-le si vous ne l\'avez pas reçu.']];

	/**
	 * Trois livraisons faites, facturé puis résilié : 60 € dus pour 50 € et 30 € reçus, dont 20 € rendus. La facture est
	 * soldée, et ses 30 € ne se corrigent pas en -10 €. Ils se corrigent en 25 €.
	 */
	public function testInvoiceSettled(): void {

		$ePass = $this->subscribePaid();

		$this->done($ePass, 3);
		self::createInvoices($ePass['sale']);
		$this->assertCanceled($ePass, 0.0, 'décor');

		$eInvoice = $this->getPiece($ePass['sale']);

		$this->assertSaved($this->postPiecePanel($eInvoice, $this->correctSecond($eInvoice, 30.0)), 'décor : 50 € corrigés en 30 €');
		$this->assertRefunded($ePass, 20.0, 'décor');

		$this->assertEquals([[[50.0, 30.0], [-20.0]], [60.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], 'témoin : la facture est soldée');
		$this->assertTrue($this->getSale($ePass)->acceptPaidAmount(40.0), 'témoin : la garde des montants accepte 40 € reçus');

		$this->assertNotNegative($eInvoice, -10.0, 'la facture soldée');
		$this->assertEquals([[50.0, 30.0], [-20.0]], $this->readAmounts($ePass), 'rien n\'est écrit');

		$this->assertSaved($this->postPiecePanel($eInvoice, $this->correctSecond($eInvoice, 25.0)), '30 € corrigés en 25 €');
		$this->assertEquals([[[50.0, 25.0], [-20.0]], [60.0, 5.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], 'la facture réclame les 5 € qui manquent');

	}

	/**
	 * En cours, les deux échéances réglées : la seconde corrigée en -10 € laisserait 40 € reçus, un montant qu'aucune
	 * échéance ne fait. C'est le montant négatif qui se refuse. Corrigée en 10 €, c'est le total.
	 */
	public function testRunningSaysNegative(): void {

		foreach(['la vente' => FALSE, 'la facture' => TRUE] as $case => $invoiced) {

			$ePass = $this->subscribePaid();

			if($invoiced) {
				self::createInvoices($ePass['sale']);
			}

			$ePiece = $this->getPiece($ePass['sale']);

			$this->assertEquals($invoiced, $ePiece instanceof \selling\Invoice, $case.' : témoin, la pièce qui porte les règlements');
			$this->assertFalse($this->getSale($ePass)->acceptPaidAmount(40.0), $case.' : témoin, la garde des montants refuserait aussi 40 € reçus');

			$this->assertNotNegative($ePiece, -10.0, $case);

			$this->assertEquals([\FailAction::class, ['Payment::passPartial']], $this->describeAction($this->postPiecePanel($ePiece, $this->correctSecond($ePiece, 10.0))), $case.' : 10 € au lieu de 50 €, le refus parle des échéances');
			$this->assertEquals([[50.0, 50.0], []], $this->readAmounts($ePass), $case.' : rien n\'est écrit');

		}

	}

	/** La facture d'une vente ordinaire de 12 €, réglée en 10 € et 2 € : les 2 € se corrigent en -2 €. */
	public function testOrdinaryInvoice(): void {

		$eInvoice = $this->createOrdinaryInvoice();

		$this->assertSaved($this->postPiecePanel($eInvoice, $this->payFirstLine($this->readPanelForm($this->renderPiecePanel($eInvoice)), 10.0)), 'décor : 10 €');
		$this->assertSaved($this->postPiecePanel($eInvoice, $this->addLine($this->readPanelForm($this->renderPiecePanel($eInvoice)), 2.0)), 'décor : 2 €');

		$this->assertSaved($this->postPiecePanel($eInvoice, $this->correctSecond($eInvoice, -2.0)), '2 € corrigés en -2 €');
		$this->assertEquals([[\payment\Payment::PAID, 10.0], [\payment\Payment::PAID, -2.0]], $this->readElementPayments($eInvoice), 'les deux règlements sont notés');

	}

	// Un abonnement dont les deux échéances de 50 € sont réglées
	private function subscribePaid(): Pass {

		$ePass = $this->subscribeCount(100.0, 5, 2);

		$this->addPayment($this->getSale($ePass), 50.0);
		$this->addPayment($this->getSale($ePass), 50.0);

		return $ePass;

	}

	// Le panneau et l'API refusent de corriger le second règlement de la pièce en `$amount`
	private function assertNotNegative(\Element $ePiece, float $amount, string $case): void {

		$payments = $this->getApiPayments($ePiece);
		$payments[1]['amountIncludingVat'] = $amount;

		$this->assertEquals(self::REFUSAL, $this->readPanelRefusal($this->postPiecePanel($ePiece, $this->correctSecond($ePiece, $amount))), $case.' : le panneau');
		$this->assertEquals([400, self::REFUSAL], $this->patchPiece($ePiece, $payments), $case.' : l\'API');

	}

	// Le panneau d'une pièce à deux règlements, le second corrigé en `$amount`
	private function correctSecond(\Element $ePiece, float $amount): array {

		$input = $this->readPanelForm($this->renderPiecePanel($ePiece));
		$input['amountIncludingVat'][1] = (string)$amount;

		return $input;

	}

}
?>
