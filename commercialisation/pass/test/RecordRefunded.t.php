<?php
namespace pass;

/**
 * Ce que la rangée « Règlement » de la fiche dit d'un abonnement à qui on a plus rendu que ce qu'il a réglé : son trop-perçu
 * est remboursé, puis son chèque revient impayé et se supprime. Elle dit à part ce qui est réglé et ce qui est remboursé :
 *
 * - après l'avoir d'une résiliation, facturé ou non, et quand il ne laisse rien de dû ;
 * - sans avoir, sur un abonnement en cours, et sur une vente annulée dont rien n'est dû ;
 * - un remboursement au-delà du montant de son avoir n'y compte que jusqu'à ce montant, comme dans la somme réclamée ;
 * - tant que le rendu ne passe pas le réglé, elle garde le net, ou « rien de réglé ».
 *
 * Les autres états de la rangée sont dans `RecordState`, et le bloc « Règlements » dans `RecordSettled`.
 *
 * L'offre : 240 € pour vingt-quatre livraisons de 10 € à la demande, réglée en trois fois 80 €.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=pass file=RecordRefunded
 */
class RecordRefundedTest extends CreditNoteFixtureTest {

	/** 80 € reçus, 30 € dus et 50 € rendus, puis un règlement se supprime : le seul, ou celui de 60 € sur 60 € et 20 €. */
	public function testAfterCreditNote(): void {

		$cases = [
			'rien de reçu' => [[80.0], [], '80,00 € à régler', '30,00 € en tout après l\'avoir, 50,00 € remboursés'],
			'20 € reçus' => [[60.0, 20.0], [20.0], '60,00 € à régler', '30,00 € en tout après l\'avoir, 20,00 € réglés, 50,00 € remboursés'],
		];

		foreach(['sans facture' => FALSE, 'avec sa facture' => TRUE] as $piece => $invoiced) {

			foreach($cases as $case => [$received, $kept, $lead, $details]) {

				$ePass = $this->createRefunded($received, $invoiced);

				$this->assertEquals(['', '30,00 € après l\'avoir'], $this->readSettled($ePass), $piece.', '.$case.' : témoin, soldé avant la suppression');

				$this->deletePayment($ePass, $received[0]);

				$this->assertEquals([[$kept, [-50.0]], [$lead, $details]], [$this->readAmounts($ePass), $this->readSettled($ePass)], $piece.', '.$case);

			}

		}

	}

	/** Les mêmes 50 € rendus, quand il reste 50 € reçus, puis 60 € : la rangée garde le net. */
	public function testNetNotNegative(): void {

		$cases = [
			'autant reçu que rendu' => [[50.0, 30.0], '30,00 € à régler', '30,00 € en tout après l\'avoir, rien de réglé'],
			'plus reçu que rendu' => [[60.0, 20.0], '20,00 € à régler', '30,00 € en tout après l\'avoir, 10,00 € réglés'],
		];

		foreach($cases as $case => [$received, $lead, $details]) {

			$ePass = $this->createRefunded($received, FALSE);

			$this->deletePayment($ePass, $received[1]);

			$this->assertEquals([[[$received[0]], [-50.0]], [$lead, $details]], [$this->readAmounts($ePass), $this->readSettled($ePass)], $case);

		}

	}

	/** 80 € reçus, résilié sans livraison faite et tout rendu sur l'avoir, puis le règlement se supprime. */
	public function testNothingDue(): void {

		$ePass = $this->subscribeThree();

		$this->addPayment($this->getSale($ePass), 80.0);
		$this->assertCanceled($ePass, 80.0, 'décor');

		$this->assertEquals([[[80.0], [-80.0]], [0.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], 'témoin : tout est rendu, rien n\'est dû');

		$this->deletePayment($ePass, 80.0);

		$this->assertEquals(['80,00 € à régler', 'Rien de dû après l\'avoir, 80,00 € remboursés'], $this->readSettled($ePass), 'le règlement supprimé');

	}

	/**
	 * Résilié sans rien de reçu ni de livré, la vente s'annule sans avoir ; 80 € encaissés ensuite se rendent sur elle.
	 * Aucun écran ne supprime ce règlement, qu'un prestataire a encaissé et dont la vente annulée n'ouvre plus le panneau :
	 * un virement en tient lieu, supprimé par la route que ce panneau appelle.
	 */
	public function testNothingDueWithoutCreditNote(): void {

		$ePass = $this->subscribeThree();

		$this->assertCanceled($ePass, 0.0, 'décor');
		$this->addPayments($this->getSale($ePass), [80.0], collected: TRUE);
		$this->assertRefunded($ePass, 80.0, 'décor');

		$this->assertEquals([[[80.0, -80.0], []], [0.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], 'témoin : rendu sur la vente, sans avoir, rien n\'est dû');

		$this->deletePayment($ePass, 80.0);

		$this->assertEquals(['80,00 € à régler', '80,00 € remboursés'], $this->readSettled($ePass), 'le règlement supprimé');

	}

	/** En cours et sans avoir : 80 € reçus, repris par un règlement négatif, puis un des règlements reçus se supprime. */
	public function testRunningWithoutCreditNote(): void {

		$cases = [
			'rien de reçu' => [[80.0], [-80.0], 'En 3 fois, 80,00 € remboursés'],
			'20 € reçus' => [[60.0, 20.0], [20.0, -80.0], 'En 3 fois, 20,00 € réglés, 80,00 € remboursés'],
		];

		foreach($cases as $case => [$received, $kept, $details]) {

			$ePass = $this->subscribeThree();

			$this->addPayments($this->getSale($ePass), $received);
			$this->assertSaved($this->postSalePanel($this->addLine($this->readPanelForm($this->renderSalePanel($ePass['sale'])), -80.0)), $case.' : décor, les 80 € repris');

			$this->assertEquals(['80,00 € à régler', 'En 3 fois, rien de réglé'], $this->readSettled($ePass), $case.' : témoin, autant repris que reçu');

			$this->deletePayment($ePass, $received[0]);

			$this->assertEquals([[$kept, []], ['80,00 € à régler', $details]], [$this->readAmounts($ePass), $this->readSettled($ePass)], $case);

		}

	}

	/**
	 * 240 € reçus, un avoir de 10 €, et un prestataire qui en rend 15, puis le règlement se supprime : 230 € dus et 240 €
	 * réclamés, l'avoir ne fondant que 10 €.
	 */
	public function testBeyondCreditNote(): void {

		$ePass = $this->subscribeCount(self::PRICE, self::DELIVERIES, 1);

		$this->addPayment($this->getSale($ePass), self::PRICE);
		$this->done($ePass, 1);
		$this->assertTrue($this->cancelDelivery($ePass, self::DELIVERIES), 'décor : une livraison annulée');

		$this->addPayments($this->getSale($this->getCreditNotes($ePass)->first()), [-15.0], collected: TRUE);
		$this->deletePayment($ePass, self::PRICE);

		$this->assertEquals([[], [-15.0]], $this->readAmounts($ePass), 'témoin : 15 € rendus sur l\'avoir de 10 €');
		$this->assertEquals(['240,00 € à régler', '230,00 € en tout après l\'avoir, 10,00 € remboursés'], $this->readSettled($ePass), 'la rangée en compte 10');

	}

	/**
	 * La somme que la rangée « Règlement » met en avant, puis sa dernière précision : ce qui est dû, reçu et rendu.
	 * L'échéance, entre les deux, est dans `RecordState`.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function readSettled(Pass $ePass): array {

		$row = self::parseRendered($this->getRecordItems($this->renderRecordHead($ePass)[1])[s("Règlement")] ?? '');
		$read = fn(?\Dom\Element $element): string => ($element === NULL) ? '' : self::readRendered($element->innerHTML);

		return [
			$read($row->querySelector('.util-record-lead')),
			$read(array_last(iterator_to_array($row->querySelectorAll('.util-annotation'), FALSE)))
		];

	}

	/**
	 * `$received`, 80 € en tout, trois livraisons faites, puis résilié : 30 € dus, et les 50 € en trop rendus sur l'avoir.
	 * Avec `$invoiced`, l'abonnement est facturé avant la résiliation, comme dans `createRefundable()`.
	 */
	private function createRefunded(array $received, bool $invoiced): Pass {

		$ePass = $this->subscribeThree();

		$this->addPayments($this->getSale($ePass), $received);
		$this->done($ePass, 3);

		if($invoiced) {
			self::createInvoices($ePass['sale']);
		}

		$this->assertCanceled($ePass, 0.0, 'décor');

		$ePiece = $this->getPiece($this->getCreditNotes($ePass)->first());

		$this->assertEquals($invoiced, $ePiece instanceof \selling\Invoice, 'témoin : l\'avoir '.($invoiced ? 'a' : 'n\'a pas').' sa facture');

		$this->assertRefunded($ePass, 50.0, 'décor');
		$this->assertEquals([[$received, [-50.0]], [30.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], 'témoin : 80 € reçus, 50 € rendus, 30 € dus et plus rien à régler');

		return $ePass;

	}

	// Des virements notés ensemble, leur total faisant une échéance, ou ce qu'un prestataire a déjà encaissé ou rendu, que
	// rien ne refuse (`$collected`)
	private function addPayments(\selling\Sale $eSale, array $amounts, bool $collected = FALSE): void {

		\payment\PaymentTransactionLib::addCollection($eSale, new \Collection(array_map(fn(float $amount) => new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => $this->getTransfer(),
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		]), $amounts)), $collected);

	}

	// Le règlement de `$amount` supprimé, tel que le panneau de la vente ou de sa facture le poste
	private function deletePayment(Pass $ePass, float $amount): void {

		$ePayment = \payment\PaymentTransactionLib::getAll($this->getPiece($ePass['sale']))->find(fn(\payment\Payment $e) => $e['amountIncludingVat'] === $amount, limit: 1, default: new \payment\Payment());

		if($this->assertDecorPresent($ePayment->notEmpty(), 'le règlement de '.$amount.' €') === FALSE) {
			return;
		}

		$this->assertSaved($this->runOpen(fn() => $this->runPage('payment/payment', 'doDelete', 'POST', ['id' => (string)$ePayment['id']])), 'décor : la suppression de '.$amount.' €');

	}

}
?>
