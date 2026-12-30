<?php
namespace preaccounting;

/**
 * Un abonnement sans facture, à l'engagement, résilié ou corrigé par l'annulation d'une livraison : sa vente entre à sa
 * livraison, réglée ou non (`SaleLib::filterForAccrualImport()`), et ce que la résiliation retire doit sortir de la
 * comptabilité, que l'argent soit venu ou non.
 *
 * La TVA est à l'encaissement : elle attend au 44588, et chaque règlement la fait passer au 44571. À 5,5 %, débit moins
 * crédit :
 * - la vente de 240,00 € porte 240 - 240 / 1,055 = 12,51 € de TVA et 227,49 € hors taxes : 411 +240,00, 70 -227,49,
 *   44588 -12,51 ;
 * - les 80,00 € reçus soldent 80,00 € au 411 et font passer 12,51 / 3 = 4,17 € de TVA : il reste 160,00 € au 411 et
 *   12,51 - 4,17 = 8,34 € au 44588 ;
 * - après trois paniers livrés, l'avoir de 210,00 € porte 10,95 € de TVA et 199,05 € hors taxes : 411 160 - 210 = -50,00,
 *   70 -227,49 + 199,05 = -28,44, 44588 -8,34 + 10,95 = 2,61 ;
 * - les 50,00 € rendus soldent le 411 et reprennent 10,95 x 50 / 210 = 2,61 € de TVA : le 44588 est à zéro, et le 44571 à
 *   -4,17 + 2,61 = -1,56. Il reste 28,44 + 1,56 = 30,00 €, les trois paniers, en banque ;
 * - rien de livré, l'avoir reprend les 240,00 € de la vente et le remboursement les 80,00 € reçus : tout est à zéro ;
 * - une livraison annulée rend 10,00 €, dont 0,52 € de TVA et 9,48 € hors taxes : 411 160 - 10 = 150,00,
 *   70 -227,49 + 9,48 = -218,01, 44588 -8,34 + 0,52 = -7,82.
 *
 * Ne sont pas joués : la trésorerie (`PassCreditNoteNotInvoiced`), la TVA sur les débits, la déclaration de TVA, le lettrage
 * du 411, la clôture, une résiliation dans l'exercice suivant, les espèces, et un mois dont les écritures sont déjà
 * validées, où l'import écrit l'avoir à sa date comme toute vente.
 *
 * Lancement : dev/test package=preaccounting file=PassCreditNoteAccrual
 */
class PassCreditNoteAccrualTest extends PassNotInvoicedFixtureTest {

	private const array MONTHS = ['2026-10', '2026-11'];

	private const string DAY_PAID = '2026-10-05';
	private const string DAY_CANCELED = '2026-11-10';
	private const string DAY_REFUNDED = '2026-11-16';

	/** Débit moins crédit : la vente seule, avec ses 80,00 € reçus, et ce qui reste de trois paniers livrés. */
	private const array SOLD = ['411' => 240.00, '70' => -227.49, '44588' => -12.51];
	private const array SOLD_AND_RECEIVED = ['411' => 160.00, '70' => -227.49, '44588' => -8.34, '44571' => -4.17, '512' => 80.00];
	private const array REMAINING = ['70' => -28.44, '44571' => -1.56, '512' => 30.00];

	/**
	 * Entré, jamais réglé, résilié sans livraison : le client ne doit rien, rien n'est vendu, et la vente importée en octobre
	 * est reprise au plus tard par l'import du mois de la résiliation. Le cas ne juge que les soldes, et non la forme de la
	 * reprise, un avoir ou une écriture inverse.
	 *
	 * Bug nommé : la vente s'annule sans avoir (`\pass\PassLib::cancel()`), l'import ne lit plus une vente annulée, et ses
	 * 240,00 € restent au 411 et au produit.
	 */
	public function testNothingReceived(): void {

		if($this->prepareAccrual() === FALSE) {
			return;
		}

		$eSale = $this->subscribe(0, self::DAY_PAID);
		$this->import('sale', '2026-10');
		$this->assertBalances(self::SOLD, 'la vente entre sans règlement');

		$this->cancelUnpaid($eSale);

		$this->import('sale', '2026-11');
		$this->assertBalances([], 'jamais réglé, résilié sans livraison : il ne reste rien');
		$this->assertImportedOnce([$eSale], 'jamais réglé');

	}

	/**
	 * Le même, le mois de la résiliation déjà importé avant elle : par le décor, qui y a fait entrer une autre vente, puis le
	 * jour même, l'abonnement étant en comptabilité. L'avoir, du jour de la résiliation, entre à l'import suivant, une seule
	 * fois, et la pièce d'octobre ne change pas.
	 */
	public function testMonthImportedBefore(): void {

		if($this->prepareAccrual() === FALSE) {
			return;
		}

		$eSale = $this->subscribe(0, self::DAY_PAID);
		$this->import('sale', '2026-10');

		$this->importCurrentMonth(self::DAY_CANCELED);
		$this->assertBalances(self::SOLD, 'novembre importé avant la résiliation');

		$this->cancelUnpaid($eSale);

		$this->assertEquals([[self::DAY_CANCELED, -240.0, TRUE]], \selling\Sale::model()
			->select(['deliveredAt', 'priceIncludingVat', 'invoice'])
			->whereDuplicateOf($eSale)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\selling\Sale $eSaleCredit) => [$eSaleCredit['deliveredAt'], $eSaleCredit['priceIncludingVat'], $eSaleCredit['invoice']->empty()]), 'un seul avoir, du jour de la résiliation, sans facture');

		$this->import('sale', '2026-11');

		$this->assertBalances(self::SOLD, 'octobre est intact', to: '2026-10-31');
		$this->assertBalances(['411' => -240.00, '70' => 227.49, '44588' => 12.51], 'l\'avoir, au jour de la résiliation', from: self::DAY_CANCELED, to: self::DAY_CANCELED);
		$this->assertBalances([], 'novembre importé de nouveau : il ne reste rien');
		$this->assertImportedOnce([$eSale], 'mois déjà importé');

	}

	/** Entré, 80,00 € reçus, résilié sans livraison et remboursé par la banque : tout revient à zéro, banque comprise. */
	public function testNothingDelivered(): void {

		if($this->prepareAccrual() === FALSE) {
			return;
		}

		$eSale = $this->subscribe(0, self::DAY_PAID);
		$this->receive($eSale, self::INSTALLMENT, self::DAY_PAID);
		$this->import('sale', '2026-10');
		$this->assertBalances(self::SOLD_AND_RECEIVED, 'la vente et ses 80,00 € reçus');

		$eSaleCredit = $this->cancel($eSale, self::DAY_CANCELED);

		$this->assertEquals([-240.0, -80.0], [$eSaleCredit['priceIncludingVat'], $eSaleCredit['paymentAmount']], 'décor : l\'avoir de tout l\'abonnement rend les 80,00 €');

		$this->reconcile($eSaleCredit);
		$this->import('sale', '2026-11');

		$this->assertBalances(self::SOLD_AND_RECEIVED, 'octobre est intact', to: '2026-10-31');
		$this->assertBalances([], 'remboursé, rien de livré : il ne reste rien');
		$this->assertImportedOnce([$eSale, $eSaleCredit], 'rien de livré');

	}

	/**
	 * Entré, 80,00 € reçus, résilié après trois paniers livrés : l'avoir laisse les 50,00 € du client au 411, leur
	 * remboursement les solde, et il reste les trois paniers.
	 */
	public function testDelivered(): void {

		if($this->prepareAccrual() === FALSE) {
			return;
		}

		$eSale = $this->subscribe(3, self::DAY_PAID);
		$this->receive($eSale, self::INSTALLMENT, self::DAY_PAID);
		$this->import('sale', '2026-10');
		$this->assertBalances(self::SOLD_AND_RECEIVED, 'la vente et ses 80,00 € reçus');

		$eSaleCredit = $this->cancel($eSale, self::DAY_CANCELED);
		$this->import('sale', '2026-11');
		$this->assertBalances(['411' => -50.00, '70' => -28.44, '44588' => 2.61, '44571' => -4.17, '512' => 80.00], 'l\'avoir des 21 paniers annulés, 50,00 € à rendre');

		$this->refund($eSale, self::DAY_REFUNDED);
		$this->reconcile($eSaleCredit);
		$this->import('sale', '2026-11');

		$this->assertBalances(self::SOLD_AND_RECEIVED, 'octobre est intact', to: '2026-10-31');
		$this->assertBalances(self::REMAINING, 'il reste les trois paniers livrés');
		$this->assertImportedOnce([$eSale, $eSaleCredit], 'trois paniers livrés');

	}

	/** Entré, 80,00 € reçus, puis une livraison annulée sans résilier : l'avoir de 10,00 € entre une fois, à son prix. */
	public function testDeliveryCanceled(): void {

		if($this->prepareAccrual() === FALSE) {
			return;
		}

		$eSale = $this->subscribe(3, self::DAY_PAID);
		$this->receive($eSale, self::INSTALLMENT, self::DAY_PAID);
		$this->import('sale', '2026-10');
		$this->assertBalances(self::SOLD_AND_RECEIVED, 'la vente et ses 80,00 € reçus');

		$this->setClock(self::DAY_CANCELED.' 10:00:00');

		$eDelivery = \pass\DeliveryLib::getByPass($eSale['pass'])
			->find(fn(\pass\Delivery $eDelivery) => $eDelivery['status'] === \pass\Delivery::PLANNED)
			->last();

		$this->play(fn() => \pass\DeliveryLib::cancel($eDelivery), 'une livraison s\'annule');

		$eSaleCredit = $this->getCreditNote($eSale);

		$this->assertEquals([-10.0, -0.52], [$eSaleCredit['priceIncludingVat'], $eSaleCredit['vat']], 'décor : l\'avoir d\'un panier');

		$this->import('sale', '2026-11');

		$this->assertBalances(self::SOLD_AND_RECEIVED, 'octobre est intact', to: '2026-10-31');
		$this->assertBalances(['411' => 150.00, '70' => -218.01, '44588' => -7.82, '44571' => -4.17, '512' => 80.00], 'la vente moins un panier');
		$this->assertImportedOnce([$eSale, $eSaleCredit], 'une livraison annulée');

	}

	/** Comme `testDelivered()`, résilié et remboursé avant tout import : les deux mois importés ensuite font les mêmes soldes. */
	public function testDeliveredBeforeImport(): void {

		if($this->prepareAccrual() === FALSE) {
			return;
		}

		$eSale = $this->subscribe(3, self::DAY_PAID);
		$this->receive($eSale, self::INSTALLMENT, self::DAY_PAID);

		$eSaleCredit = $this->cancel($eSale, self::DAY_CANCELED);
		$this->refund($eSale, self::DAY_REFUNDED);
		$this->reconcile($eSaleCredit);

		$this->import('sale', '2026-10');
		$this->assertBalances(self::SOLD_AND_RECEIVED, 'octobre porte la vente entière et ses 80,00 € reçus');

		$this->import('sale', '2026-11');
		$this->assertBalances(self::REMAINING, 'il reste les trois paniers livrés');
		$this->assertImportedOnce([$eSale, $eSaleCredit], 'résilié avant l\'import');

	}

	private function prepareAccrual(): bool {
		return $this->prepare(self::MONTHS, accountingType: \financialYear\FinancialYear::ACCRUAL);
	}

	/** « Résilier » un abonnement que rien n'a réglé ni livré, sans le `cancel()` du décor, qui attend un avoir. */
	private function cancelUnpaid(\selling\Sale $eSale): void {

		$this->setClock(self::DAY_CANCELED.' 10:00:00');

		$this->play(fn() => \pass\PassLib::cancel(new \pass\Pass([
			'id' => $eSale['pass']['id'],
			'canceledReason' => NULL,
			'cancelEnd' => 0,
		])), 'l\'abonnement se résilie');

	}

	/** L'import des ventes d'un mois le jour donné, avant qu'il soit échu : `import()` du décor attend le mois suivant. */
	private function importCurrentMonth(string $date): void {

		$this->setClock($date.' 10:00:00');

		$eStructure = $this->getStructureAccounting();
		$this->setAdminOnline();

		$fw = new \FailWatch();

		$hasIgnored = ImportLib::do($eStructure, 'sale', date('Y-m-01', strtotime($date)), new \cash\Register(), \invoicing\Invoicing::OUT);

		$this->assertTrue($fw->ok(), 'l\'import du mois en cours passe ; refus '.json_encode($fw->get()));
		$this->assertFalse($hasIgnored, 'l\'import du mois en cours n\'écarte aucune opération');

	}

	/** Plus aucun règlement des ventes données à importer, et les deux mois relancés n'écrivent rien de plus. */
	private function assertImportedOnce(array $sales, string $label): void {

		$operationLast = $this->getOperationLast();

		foreach(self::MONTHS as $month) {

			$this->assertProposed($month, $sales, [], [], $label);

			foreach(['sale', 'invoice'] as $type) {
				$this->import($type, $month);
			}

		}

		$this->assertEquals($operationLast, $this->getOperationLast(), $label.' : un import relancé n\'écrit rien');

	}

}
?>
