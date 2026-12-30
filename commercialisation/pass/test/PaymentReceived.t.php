<?php
namespace pass;

/**
 * Les règlements reçus et rendus d'un abonnement (`PaymentLib::getReceived()`), un par ligne, avec sa date et son mode :
 * - le remboursement noté sur l'avoir de la résiliation y est, à côté du règlement noté sur la souscription ;
 * - ils se rangent par date de règlement, et non dans l'ordre où ils sont notés ;
 * - un règlement en attente ou refusé n'y est pas, il y entre une fois payé ;
 * - un règlement d'une autre structure sur la même vente n'y est pas.
 *
 * Leur somme est ce que la fiche dit réglé (`PaymentLib::getPaid()`), sauf quand un remboursement dépasse le montant de son
 * avoir : la ligne le dit entier, et le total s'arrête au montant de l'avoir.
 *
 * Lancement : dev/test package=pass file=PaymentReceived
 */
class PaymentReceivedTest extends PassFixtureTest {

	const TODAY = '2026-12-05';

	/** 100 € réglés pour cinq livraisons, trois faites, puis résilié : les 40 € rendus sont sur l'avoir. */
	public function testRefundOnCreditNote(): void {

		$ePass = $this->subscribeThenCancel();

		$this->setClock('2026-12-12 12:00:00');

		$action = $this->runOpen(fn() => $this->runPage('pass/pass', 'doRefund', 'POST', ['id' => (string)$ePass['id']] + $this->getRefundPosted(40.0)));
		$this->assertTrue($action instanceof \ReloadAction, 'décor : remboursé : '.get_class($action));

		$this->assertReceived([[100.0, self::TODAY], [-40.0, '2026-12-12']], 60.0, $ePass, 'réglé puis remboursé');

	}

	/** Un prestataire a rendu 50 € sur l'avoir de 40 € : la ligne dit 50 €, et le total n'en compte que 40. */
	public function testRefundBeyondCreditNote(): void {

		$ePass = $this->subscribeThenCancel();
		$eSaleCredit = PaymentLib::getCreditNotes(\selling\SaleLib::getById($ePass['sale']['id']))->first();

		\payment\PaymentTransactionLib::addCollection(\selling\InvoiceLib::getById($eSaleCredit['invoice']['id']), new \Collection([$this->getPayment(-50.0, '2026-12-10')]), collected: TRUE);

		$this->assertReceived([[100.0, self::TODAY], [-50.0, '2026-12-10']], 60.0, $ePass, 'remboursé au-delà de l\'avoir : la somme des lignes est 50 €');

	}

	/** Le règlement du 8 noté après celui du 10. */
	public function testSortedByDate(): void {

		$this->setClock('2026-12-10 12:00:00');

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 5]);

		foreach(['2026-12-10', '2026-12-08'] as $paidAt) {
			self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePass['sale']['id']), new \Collection([$this->getPayment(20.0, $paidAt)])));
		}

		$this->assertReceived([[20.0, '2026-12-08'], [20.0, '2026-12-10']], 40.0, $ePass, 'du plus ancien au plus récent');

	}

	public function testPaidOnly(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL]);

		// Sans build(), qui ne pose pas de montant sur une ligne non payée : celle d'un paiement en ligne en garde un
		$ePayment = $this->insertPayment($ePass, ['status' => \payment\Payment::NOT_PAID, 'paidAt' => NULL]);
		$this->assertReceived([], 0.0, $ePass, 'en attente');

		\payment\Payment::model()->update($ePayment, ['status' => \payment\Payment::FAILED]);
		$this->assertReceived([], 0.0, $ePass, 'refusé');

		\payment\Payment::model()->update($ePayment, ['status' => \payment\Payment::PAID, 'paidAt' => self::TODAY]);
		$this->assertReceived([[100.0, self::TODAY]], 100.0, $ePass, 'payé');

	}

	public function testOtherStructure(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL] + $this->getPaid(self::TODAY));

		// Sans build() : aucun geste ne pose un règlement sous une autre structure que celle de la vente
		$ePayment = $this->insertPayment($ePass, ['structure' => new \structure\Structure(['id' => \structure\FixtureLib::F2])]);

		if($this->assertDecorPresent(\payment\Payment::model()->whereSale($ePass['sale'])->whereId($ePayment)->exists(), 'un second règlement sur la même vente') === FALSE) {
			return;
		}

		$this->assertReceived([[100.0, self::TODAY]], 100.0, $ePass, 'celui de la structure, seul');

	}

	/**
	 * Le montant et la date de chaque ligne, toutes au mode du décor, et ce que la fiche dit réglé.
	 *
	 * @param list<array{0: float, 1: string}> $expected
	 */
	private function assertReceived(array $expected, float $paid, Pass $ePass, string $case): void {

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$cSaleCredit = PaymentLib::getCreditNotes($eSale);
		$name = $this->getMethod()['name'];

		$this->assertEquals(
			array_map(fn(array $line) => [...$line, $name], $expected),
			PaymentLib::getReceived($eSale, $cSaleCredit)->makeArray(fn(\payment\Payment $e) => [$e['amountIncludingVat'], $e['paidAt'], $e['method']['name']]),
			$case
		);

		$this->assertEquals($paid, PaymentLib::getPaid($eSale, $cSaleCredit), $case.', le total');

	}

	// Réglé le 5 décembre, trois livraisons faites et résilié le 10
	private function subscribeThenCancel(): Pass {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL] + $this->getPaid(self::TODAY));

		$this->setClock('2026-12-10 12:00:00');

		$this->cancelDelivered($ePass, 3);

		return PassLib::getById($ePass['id']);

	}

	private function createCountOffer(): Offer {
		return $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 5, 'price' => 100.0]);
	}

	private function getMethod(): \payment\Method {
		return \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first();
	}

	private function getPayment(float $amount, string $paidAt): \payment\Payment {

		return new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => $this->getMethod(),
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'paidAt' => $paidAt,
		]);

	}

	// Un règlement de tout le prix, écrit sur la vente de la souscription, payé ce jour sauf `$properties`
	private function insertPayment(Pass $ePass, array $properties): \payment\Payment {

		$ePayment = new \payment\Payment($properties + [
			'source' => \payment\Payment::SALE,
			'sale' => $ePass['sale'],
			'customer' => $this->getCustomer(),
			'structure' => $this->eStructure,
			'method' => $this->getMethod(),
			'methodName' => $this->getMethod()['name'],
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => 100.0,
			'paidAt' => self::TODAY,
		]);

		\payment\Payment::model()->insert($ePayment);

		return $ePayment;

	}

}
?>
