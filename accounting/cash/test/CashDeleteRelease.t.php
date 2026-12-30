<?php
namespace cash;

/**
 * Supprimer une ligne de vente du cahier remet son règlement en attente, et le règlement ainsi rendu se corrige puis
 * s'importe ailleurs sans garder de lien vers la ligne supprimée.
 *
 * Les deux cas rejouent les gestes relevés le 2026-12-17 dans le journal d'une structure : une vente réglée par carte
 * dont la ligne se supprime, puis dont le règlement passe en trois chèques importés au cahier des chèques ; une vente
 * réglée par carte et en espèces, à laquelle s'ajoute un règlement carte de quelques centimes avant que la ligne carte
 * se supprime.
 *
 * Le décor se monte dans la transaction de la méthode.
 *
 * Lancement : dev/test package=cash file=CashDeleteRelease
 */
class CashDeleteReleaseTest extends RegisterFixtureTest {

	protected function getMethod(): \payment\Method {
		return $this->once('methodCard', fn() => $this->createMethod());
	}

	private function getMethodCheck(): \payment\Method {
		return $this->once('methodCheck', fn() => $this->createMethod());
	}

	private function getMethodCash(): \payment\Method {
		return $this->once('methodCash', fn() => $this->createMethod());
	}

	/** Une vente du jour, ses règlements payés, un par couple mode et montant. */
	private function createSalePaid(float $amount, array $payments): \selling\Sale {

		$eSale = $this->createSale($amount, \Clock::date(), withPayment: FALSE);

		foreach($payments as [$eMethod, $amountPaid]) {

			\payment\PaymentTransactionLib::createForTransaction($eSale, new \payment\Payment([
				'method' => $eMethod,
				'status' => \payment\Payment::PAID,
				'amountIncludingVat' => $amountPaid,
				'paidAt' => \Clock::date(),
			]));

		}

		return \selling\SaleLib::getById($eSale['id']);

	}

	private function getPayments(\selling\Sale $eSale): \Collection {

		return \payment\Payment::model()
			->select(['id', 'method', 'amountIncludingVat', 'status', 'paidAt', 'cash', 'register', 'cashStatus', 'locked'])
			->whereSale($eSale)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	private function getPaymentByMethodAndAmount(\selling\Sale $eSale, \payment\Method $eMethod, float $amount): \payment\Payment {
		return $this->getPayments($eSale)->find(fn($ePayment) => $ePayment['method']->is($eMethod) and (float)$ePayment['amountIncludingVat'] === $amount)->first() ?? new \payment\Payment();
	}

	private function import(Register $eRegister, \payment\Payment $ePayment): Cash {

		$this->assertTrue(SuggestionLib::import(RegisterLib::getById($eRegister['id']), Cash::SELL_SALE, $ePayment['id'])->notEmpty(), 'le règlement #'.$ePayment['id'].' s\'importe');

		// L'import rend la ligne avant son écriture, qui peut se répartir par taux de TVA : la ligne se relit par son règlement
		return Cash::model()
			->select(Cash::getSelection())
			->whereRegister($eRegister)
			->wherePayment($ePayment['id'])
			->whereStatus(Cash::DRAFT)
			->get();

	}

	/** Aucun règlement de la vente ne reste attaché à une ligne supprimée. */
	private function assertNoPaymentOnDeleted(\selling\Sale $eSale): void {

		$cashes = $this->getPayments($eSale)->find(fn($ePayment) => $ePayment['cash']->notEmpty())->getColumnCollection('cash')->getIds();

		$deleted = ($cashes === []) ? 0 : Cash::model()->whereId('IN', $cashes)->whereStatus(Cash::DELETED)->count();

		$this->assertEquals(0, $deleted, 'aucun règlement de la vente ne pointe vers une ligne supprimée');

	}

	public function testDeletedLineReleasesPaymentWhichMovesToAnotherRegister(): void {

		$eRegisterCard = $this->createRegisterOpen(eMethod: $this->getMethod());
		$eRegisterCheck = $this->createRegisterOpen(eMethod: $this->getMethodCheck());

		$eSale = $this->createSalePaid(165.00, [[$this->getMethod(), 165.00]]);
		$ePayment = $this->getPayments($eSale)->first();

		$eCashCard = $this->import($eRegisterCard, $ePayment);

		CashLib::delete($eCashCard);

		$ePaymentReleased = $this->getPayments($eSale)->first();

		$this->assertEquals(Cash::DELETED, Cash::model()->select('status')->whereId($eCashCard['id'])->get()['status'], 'la ligne carte est supprimée');
		$this->assertTrue($ePaymentReleased['cash']->empty(), 'le règlement ne porte plus la ligne');
		$this->assertEquals(\payment\Payment::WAITING, $ePaymentReleased['cashStatus'], 'le règlement revient en attente');
		$this->assertFalse($ePaymentReleased['locked'], 'le règlement se modifie de nouveau');

		// Le geste de l'écran des règlements : le règlement carte devient un premier chèque, deux chèques s'y ajoutent
		$ePaymentReleased = \payment\PaymentLib::getById($ePayment['id']);
		$ePaymentReleased['method'] = $this->getMethodCheck();
		$ePaymentReleased['amountIncludingVat'] = 55.00;

		\payment\PaymentTransactionLib::replaceCollection($eSale, new \Collection([
			$ePaymentReleased,
			new \payment\Payment(['method' => $this->getMethodCheck(), 'amountIncludingVat' => 55.00, 'status' => \payment\Payment::PAID, 'paidAt' => \Clock::date()]),
			new \payment\Payment(['method' => $this->getMethodCheck(), 'amountIncludingVat' => 55.00, 'status' => \payment\Payment::PAID, 'paidAt' => \Clock::date()]),
		]));

		$cPayment = $this->getPayments($eSale);
		$this->assertEquals(3, $cPayment->count(), 'trois chèques');

		foreach($cPayment as $ePaymentCheck) {
			$this->import($eRegisterCheck, $ePaymentCheck);
		}

		$ePaymentMoved = \payment\Payment::model()->select(['cash', 'register', 'cashStatus'])->whereId($ePayment['id'])->get();

		$this->assertTrue($ePaymentMoved['register']->is($eRegisterCheck), 'le règlement rendu entre dans le cahier des chèques');
		$this->assertEquals(Cash::DRAFT, Cash::model()->select('status')->whereId($ePaymentMoved['cash']['id'])->get()['status'], 'sur une ligne vivante');
		$this->assertNoPaymentOnDeleted($eSale);

	}

	public function testDeletedCardLineKeepsTheOtherRegister(): void {

		$eRegisterCard = $this->createRegisterOpen(eMethod: $this->getMethod());
		$eRegisterCash = $this->createRegisterOpen(eMethod: $this->getMethodCash());

		$eSale = $this->createSalePaid(129.49, [[$this->getMethod(), 93.55], [$this->getMethodCash(), 35.94]]);

		$eCashCard = $this->import($eRegisterCard, $this->getPaymentByMethodAndAmount($eSale, $this->getMethod(), 93.55));
		$eCashCash = $this->import($eRegisterCash, $this->getPaymentByMethodAndAmount($eSale, $this->getMethodCash(), 35.94));

		// Le trop-perçu de la remise carte, ajouté comme un second règlement carte avant la suppression
		\payment\PaymentTransactionLib::addCollection($eSale, new \Collection([
			new \payment\Payment(['method' => $this->getMethod(), 'amountIncludingVat' => 0.77, 'status' => \payment\Payment::PAID, 'paidAt' => \Clock::date()]),
		]));

		CashLib::delete($eCashCard);

		$ePaymentCard = $this->getPaymentByMethodAndAmount($eSale, $this->getMethod(), 93.55);
		$ePaymentOverpaid = $this->getPaymentByMethodAndAmount($eSale, $this->getMethod(), 0.77);
		$ePaymentCash = $this->getPaymentByMethodAndAmount($eSale, $this->getMethodCash(), 35.94);

		$this->assertTrue($ePaymentCard['cash']->empty(), 'le règlement carte ne porte plus la ligne supprimée');
		$this->assertEquals(\payment\Payment::WAITING, $ePaymentCard['cashStatus'], 'et revient en attente');
		$this->assertTrue($ePaymentOverpaid->notEmpty() and $ePaymentOverpaid['cash']->empty(), 'le règlement ajouté attend son import');
		$this->assertTrue($ePaymentCash['cash']->is($eCashCash), 'le règlement en espèces garde sa ligne dans l\'autre cahier');
		$this->assertEquals(Cash::DRAFT, Cash::model()->select('status')->whereId($eCashCash['id'])->get()['status'], 'que la suppression ne touche pas');

		$suggested = SuggestionLib::getForSale(RegisterLib::getById($eRegisterCard['id']), \Clock::date(), \Clock::date())->getColumn('reference');

		$this->assertTrue(in_array($ePaymentCard['id'], $suggested), 'le règlement carte revient dans « À importer »');
		$this->assertTrue(in_array($ePaymentOverpaid['id'], $suggested), 'avec le règlement ajouté');
		$this->assertNoPaymentOnDeleted($eSale);

	}

}
