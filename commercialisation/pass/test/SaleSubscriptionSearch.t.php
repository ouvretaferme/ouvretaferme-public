<?php
namespace pass;

/**
 * La recherche par état de règlement, quand la structure a les abonnements. La liste des ventes trouve la vente d'un
 * abonnement sous l'état que sa ligne calcule (`\selling\SaleLib::fillPaymentStatusShown()`), avant sa facture comme après :
 * la règle écrite en SQL (`PaymentLib::getFinalCoveredSql()`) et la règle lue en PHP (`PaymentLib::getCoverageBySales()`)
 * rendent la même réponse sur chaque décor. La liste des factures trouve sous Remboursé la facture d'avoir dont une part a
 * été rendue, même quand le reste est déduit.
 *
 * La vente d'une livraison n'a pas de règlement à elle : aucune de ces recherches ne la trouve.
 *
 * Sans les abonnements, la recherche ne lit une souscription que par sa facture, et ne lit pas les avoirs déduits sous
 * Remboursé.
 *
 * Les ventes facturées sont dans `FinalSettled` et `\selling\SalePaymentStatusSearchTest`, une vente sans abonnement dans
 * `SaleWithoutSubscription`.
 *
 * L'offre : 240 € pour vingt-quatre livraisons de 10 € à la demande, réglée en trois fois 80 €.
 *
 * Lancement : dev/test package=pass file=SaleSubscriptionSearch
 */
class SaleSubscriptionSearchTest extends CreditNoteFixtureTest {

	const SEARCHES = [
		\selling\SaleLib::SEARCH_TO_PAY,
		\selling\Sale::NOT_PAID,
		\selling\Sale::PARTIAL_PAID,
		\selling\Sale::PAID,
		\selling\SaleLib::SEARCH_SETTLED,
		\selling\Sale::OVERPAID,
		\selling\Sale::NEVER_PAID,
	];

	/**
	 * Chaque vente sans facture, et toutes les recherches qui la trouvent : celles que l'état de sa ligne annonce, sans autre que
	 * celle que le cas ajoute. Une vente annulée réglée en partie est aussi sous Payé partiellement, quand sa ligne ne dit que
	 * Trop-perçu, comme sans abonnement (`SaleWithoutSubscription`).
	 */
	public function testStates(): void {

		$toPay = \selling\SaleLib::SEARCH_TO_PAY;
		$settled = \selling\SaleLib::SEARCH_SETTLED;

		$cases = [
			'soldé, 80 € réglés et 160 € d\'avoir' => [$this->subscribeCanceled(80.0, 8), [$settled]],
			'50 € réglés en trop' => [$this->subscribeCanceled(80.0, 3), [\selling\Sale::OVERPAID]],
			'240 € réglés, 160 € rendus sur l\'avoir' => [$this->subscribeRefunded(), [$settled]],
			'160 € réglés, 80 € rendus sur un avoir de 160 €' => [$this->subscribePartlyRefunded(), [$settled]],
			'240 € réglés, un avoir de 160 € à rendre' => [$this->subscribeCanceled(240.0, 8), [\selling\Sale::OVERPAID]],
			'240 € réglés, deux avoirs de 10 €, 20 € rendus sur l\'un' => [$this->subscribeRefundedBeyond(), [\selling\Sale::OVERPAID]],
			'résilié sans avoir, réglé ensuite' => [$this->subscribePaidAfterCancel(240.0, \selling\Sale::PAID), [\selling\Sale::OVERPAID]],
			'résilié sans avoir, réglé ensuite en partie' => [$this->subscribePaidAfterCancel(80.0, \selling\Sale::PARTIAL_PAID), [\selling\Sale::PARTIAL_PAID, \selling\Sale::OVERPAID], [\selling\Sale::PARTIAL_PAID]],
			'témoin, qui doit encore 40 €' => [$this->subscribeCanceled(80.0, 12), [$toPay, \selling\Sale::PARTIAL_PAID]],
			'témoin, en cours, une échéance réglée' => [$this->subscribePaid(80.0), [$toPay, \selling\Sale::PARTIAL_PAID]],
			'témoin, en cours, réglé en entier' => [$this->subscribePaid(240.0), [\selling\Sale::PAID]],
			'soldé, qui ne sera pas payé' => [$this->setNeverPaid($this->subscribeCanceled(80.0, 8)), [\selling\Sale::NEVER_PAID]],
			'50 € réglés en trop, qui ne sera pas payé' => [$this->setNeverPaid($this->subscribeCanceled(80.0, 3)), [\selling\Sale::NEVER_PAID]],
		];

		$ids = array_map(fn(array $case) => $case[0]['sale']['id'], $cases);

		$found = [];

		foreach(self::SEARCHES as $paymentStatus) {
			$found[$paymentStatus] = $this->getSales($ids, $paymentStatus)->getIds();
		}

		$cSale = $this->getSales($ids);

		foreach($cases as $case => $values) {

			[$ePass, $expected, $added] = $values + [2 => []];

			$eSale = $cSale->find(fn(\selling\Sale $eSale) => $eSale->is($ePass['sale']))->first();
			$searches = array_keys(array_filter($found, fn(array $idsFound) => in_array($ePass['sale']['id'], $idsFound, TRUE)));

			$this->assertEquals($expected, $searches, $case.' : les recherches qui la trouvent');
			$this->assertEquals([...$added, ...$this->getSearchesShown($eSale)], $searches, $case.' : les mêmes que l\'état calculé pour sa ligne');

		}

	}

	/**
	 * Une livraison faite, rien de réglé, deux échéances passées : À payer et Non payé trouvent la souscription en retard, et
	 * aucune recherche ne trouve sa livraison. La structure sans les abonnements garde les deux.
	 */
	public function testDeliveryOfLate(): void {

		$this->setClock('2026-12-05 12:00:00');

		$ePass = $this->subscribeThree();
		$this->done($ePass, 1);

		$this->setClock('2027-01-14 12:00:00');

		$payment = $this->findRendered($this->renderSaleList($ePass['sale']), 'td.sale-item-payment-type');
		$this->assertEquals('160,00 € en retard', self::readRendered($payment->innerHTML), 'témoin : la ligne de la souscription dit le retard');

		$ids = [$ePass['sale']['id'], $this->getDeliveries($ePass)->first()['sale']['id']];

		$sort = function(array $idsFound): array {
			sort($idsFound);
			return $idsFound;
		};

		$this->assertEquals($ids, $sort($this->getSales($ids)->getIds()), 'témoin : sans recherche, la liste porte la souscription et sa livraison');

		foreach(self::SEARCHES as $paymentStatus) {

			$awaits = in_array($paymentStatus, [\selling\SaleLib::SEARCH_TO_PAY, \selling\Sale::NOT_PAID], TRUE);

			$this->assertEquals($awaits ? [$ids[0]] : [], $this->getSales($ids, $paymentStatus)->getIds(), $paymentStatus.' : la souscription si elle y est, jamais sa livraison');

			$idsClosed = \selling\SaleLib::getSalesByStructure($this->eStructure, search: new \Search(['ids' => implode(',', $ids), 'paymentStatus' => $paymentStatus]))->getIds();
			$this->assertEquals($awaits ? $ids : [], $sort($idsClosed), $paymentStatus.' : sans les abonnements, la recherche garde les deux');

		}

	}

	/** La structure sans les abonnements garde ce que ses recherches trouvaient, et la requête qui le cherche. */
	public function testFeatureClosed(): void {

		$ePassSettled = $this->subscribeCanceled(80.0, 8);
		$ePassOverpaid = $this->subscribeCanceled(80.0, 3);

		$ids = [$ePassSettled['sale']['id'], $ePassOverpaid['sale']['id']];

		// Pour chaque valeur, chez la structure sans les abonnements, puis chez celle qui les a : ce qu'elle trouve, et le nombre
		// de conditions qui y retiennent une vente sans facture
		$cases = [
			\selling\SaleLib::SEARCH_TO_PAY => [[$ids, []], [1, 1]],
			\selling\Sale::PARTIAL_PAID => [[$ids, []], [1, 1]],
			\selling\SaleLib::SEARCH_SETTLED => [[[], [$ids[0]]], [0, 1]],
			\selling\Sale::OVERPAID => [[[], [$ids[1]]], [2, 3]],
			\selling\Sale::PAID => [[[], []], [1, 2]],
		];

		foreach($cases as $paymentStatus => [$expected, $conditions]) {

			$found = [];

			$search = function() use($ids, $paymentStatus, &$found): void {

				$idsFound = \selling\SaleLib::getSalesByStructure($this->eStructure, search: new \Search(['ids' => implode(',', $ids), 'paymentStatus' => $paymentStatus]))->getIds();
				sort($idsFound);

				$found[] = $idsFound;

			};

			$queriesClosed = \Database::capture($search);
			$queriesOpen = \Database::capture(fn() => $this->runOpen($search));

			$this->assertEquals($expected, $found, $paymentStatus.' : ce que trouve la structure sans les abonnements, puis avec');
			$this->assertEquals([FALSE, TRUE], [$this->readsSubscriptionItself($queriesClosed), $this->readsSubscriptionItself($queriesOpen)], $paymentStatus.' : seule la seconde cherche la souscription par sa vente');
			$this->assertEquals($conditions, [$this->countWithoutInvoice($queriesClosed), $this->countWithoutInvoice($queriesOpen)], $paymentStatus.' : la première n\'a aucune condition de plus');

		}

		foreach([\selling\SaleLib::SEARCH_REFUNDED, \selling\SaleLib::SEARCH_TO_REFUND, \selling\Sale::NEVER_PAID] as $paymentStatus) {

			$search = fn() => \Database::capture(fn() => \selling\SaleLib::getSalesByStructure($this->eStructure, search: new \Search(['ids' => implode(',', $ids), 'paymentStatus' => $paymentStatus])));

			// Une première lecture remplit les caches, que la suivante trouverait
			$search();

			$this->assertEquals($search(), $this->runOpen($search), $paymentStatus.' : les mêmes requêtes avec les abonnements et sans eux');

		}

	}

	/**
	 * Un avoir de 25 € facturé, dont 5 € sont à rendre et 20 € déduits de ce que doit l'abonnement : sa facture est sous À
	 * rembourser, puis sous Remboursé une fois les 5 € rendus. Celle d'un avoir tout déduit reste sous Déduit.
	 */
	public function testInvoicePartlyRefunded(): void {

		$ePass = $this->subscribeCount(30.0, 6, 3);

		$this->addPayment($this->getSale($ePass), 10.0);
		$this->done($ePass, 1);
		self::createInvoices($ePass['sale']);
		$this->assertCanceled($ePass, 0.0, 'décor');

		$this->assertEquals([5.0, 0.0, 5.0], $this->readRecord($ePass), 'témoin : la fiche dit 5 € dus et 5 € à rendre');

		$eInvoice = $this->getPiece($this->getCreditNotes($ePass)->first());
		$this->assertEquals(-25.0, $eInvoice['priceIncludingVat'], 'témoin : une facture d\'avoir de 25 €');

		[, $eInvoiceDeducted] = $this->createDeducted(TRUE);

		$ids = [$eInvoice['id'], $eInvoiceDeducted['id']];

		$this->assertEquals([[], [$ids[1]], [$ids[0]]], $this->searchInvoices($ids), 'avant : Remboursé, Déduit, À rembourser');

		$this->assertSaved($this->postPiecePanel($eInvoice, $this->payFirstLine($this->readPanelForm($this->renderPiecePanel($eInvoice)), -5.0)), 'décor : 5 € rendus');

		$this->assertEquals([[$ids[0]], [$ids[1]], []], $this->searchInvoices($ids), '5 € rendus, 20 € déduits : Remboursé, Déduit, À rembourser');

		// Sans les abonnements, l'avoir rendu en partie reste sous Déduit
		$search = fn(string $paymentStatus) => \selling\InvoiceLib::getByStructure($this->eStructure, search: new \Search(['ids' => implode(',', $ids), 'paymentStatus' => $paymentStatus]))[0]->getIds();

		$deducted = $search(\selling\SaleLib::SEARCH_DEDUCTED);
		sort($deducted);

		$this->assertEquals([[], $ids], [$search(\selling\SaleLib::SEARCH_REFUNDED), $deducted], 'la structure sans les abonnements : Remboursé, Déduit');

		$countReads = fn(string $paymentStatus): int => $this->countCreditNoteReads(fn() => $search($paymentStatus));

		$this->assertEquals(0, $countReads(\selling\SaleLib::SEARCH_REFUNDED), 'sans les abonnements, Remboursé ne lit pas les avoirs déduits');
		$this->assertTrue($this->runOpen(fn() => $countReads(\selling\SaleLib::SEARCH_DEDUCTED)) > 0, 'témoin : Déduit les lit');
		$this->assertEquals(
			$this->runOpen(fn() => $countReads(\selling\SaleLib::SEARCH_DEDUCTED)),
			$this->runOpen(fn() => $countReads(\selling\SaleLib::SEARCH_REFUNDED)),
			'avec les abonnements, Remboursé les lit autant que Déduit'
		);

	}

	private function subscribePaid(float $paid): Pass {

		$ePass = $this->subscribeThree();
		$this->addPayment($this->getSale($ePass), $paid);

		return $ePass;

	}

	// Résilié après `$done` livraisons faites, sans rien rendre au client
	private function subscribeCanceled(float $paid, int $done): Pass {

		$ePass = $this->subscribePaid($paid);

		$this->done($ePass, $done);
		$this->assertCanceled($ePass, 0.0, 'décor');

		return $ePass;

	}

	private function subscribeRefunded(): Pass {

		$ePass = $this->subscribeCanceled(240.0, 8);

		$this->assertRefunded($ePass, 160.0, 'décor');
		$this->assertEquals([[[240.0], [-160.0]], [80.0, 0.0, 0.0]], [$this->readAmounts($ePass), $this->readRecord($ePass)], 'témoin : 160 € rendus sur l\'avoir, plus rien à rendre');

		return $ePass;

	}

	private function subscribePartlyRefunded(): Pass {

		$ePass = $this->subscribeCanceled(160.0, 8);

		$this->assertRefunded($ePass, 80.0, 'décor');
		$this->assertEquals([-160.0, [80.0, 0.0, 0.0]], [$this->getCreditNotes($ePass)->first()['priceIncludingVat'], $this->readRecord($ePass)], 'témoin : la moitié de l\'avoir rendue, plus rien à rendre');

		return $ePass;

	}

	// Deux livraisons annulées, un avoir de 10 € chacune. Des 20 € rendus sur le premier, seuls ses 10 € comptent : l'autre reste
	// à rendre
	private function subscribeRefundedBeyond(): Pass {

		$ePass = $this->subscribePaid(self::PRICE);

		foreach([self::DELIVERIES, self::DELIVERIES - 1] as $position) {
			$this->assertTrue($this->cancelDelivery($ePass, $position), 'décor : la livraison '.$position.' annulée');
		}

		$eSaleCredit = $this->getCreditNotes($ePass)->first();
		$eMethod = $this->getTransfer();

		// Sans build() : `acceptCreditNoteAmount()` refuse un remboursement au-delà de l'avoir, que la règle borne pourtant à la
		// lecture
		$ePayment = new \payment\Payment([
			'source' => \payment\Payment::SALE,
			'sale' => $eSaleCredit,
			'customer' => $eSaleCredit['customer'],
			'structure' => $this->eStructure,
			'method' => $eMethod,
			'methodName' => $eMethod['name'],
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => -20.0,
			'paidAt' => \Clock::date(),
		]);

		\payment\Payment::model()->insert($ePayment);

		$this->assertEquals([-10.0, -10.0], array_values($this->getCreditNotes($ePass)->getColumn('priceIncludingVat')), 'témoin : deux avoirs de 10 €');
		$this->assertEquals([220.0, 0.0, 10.0], $this->readRecord($ePass), 'témoin : la fiche dit 220 € dus et 10 € à rendre');

		return $ePass;

	}

	// Résilié avant toute livraison, sa vente annulée, puis réglé de `$paid` par un encaissement parti avant la résiliation
	private function subscribePaidAfterCancel(float $paid, string $paymentStatus): Pass {

		$ePass = $this->subscribeThree();
		$this->assertCanceled($ePass, 0.0, 'décor');

		\payment\PaymentTransactionLib::addCollection($this->getSale($ePass), new \Collection([
			new \payment\Payment([
				'structure' => $this->eStructure,
				'method' => $this->getTransfer(),
				'amountIncludingVat' => $paid,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date(),
			])
		]), collected: TRUE);

		$eSale = $this->getSale($ePass);

		$this->assertEquals([\selling\Sale::CANCELED, $paymentStatus, 0], [$eSale['preparationStatus'], $eSale['paymentStatus'], $this->getCreditNotes($ePass)->count()], 'témoin : une vente annulée, réglée de '.$paid.' € en base, sans avoir');

		return $ePass;

	}

	// Sans build() : « Ne sera pas payé » se refuse sur une vente qui a un règlement, et le cas éprouvé est la vente que ses
	// avoirs couvrent et qui porte pourtant cet état
	private function setNeverPaid(Pass $ePass): Pass {

		\selling\Sale::model()->update($ePass['sale'], ['paymentStatus' => \selling\Sale::NEVER_PAID]);

		return $ePass;

	}

	// La liste des ventes de la structure, bornée à ces ventes, sous une valeur de recherche ou sans elle
	private function getSales(array $ids, ?string $paymentStatus = NULL): \Collection {

		return $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/ventes', 'GET', [
			'id' => (string)$this->eStructure['id'],
			'ids' => implode(',', $ids),
		] + (($paymentStatus === NULL) ? [] : ['paymentStatus' => $paymentStatus]))))->cSale;

	}

	/**
	 * Les recherches qui doivent trouver une vente d'après l'état calculé pour sa ligne, dans l'ordre de `SEARCHES`.
	 *
	 * @return list<string>
	 */
	private function getSearchesShown(\selling\Sale $eSale): array {

		$paymentStatus = $eSale['paymentStatusShown'] ?? $eSale->getPaymentDocument()['paymentStatus'];

		return match($paymentStatus) {
			NULL, \selling\Sale::NOT_PAID => [\selling\SaleLib::SEARCH_TO_PAY, \selling\Sale::NOT_PAID],
			\selling\Sale::PARTIAL_PAID => [\selling\SaleLib::SEARCH_TO_PAY, \selling\Sale::PARTIAL_PAID],
			\selling\Sale::SETTLED => [\selling\SaleLib::SEARCH_SETTLED],
			default => [$paymentStatus]
		};

	}

	/**
	 * La liste des factures de la structure, bornée à ces factures.
	 *
	 * @return array{0: list<int>, 1: list<int>, 2: list<int>} Celles que trouvent Remboursé, Déduit, puis À rembourser
	 */
	private function searchInvoices(array $ids): array {

		return array_map(
			fn(string $paymentStatus) => $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/factures', 'GET', [
				'id' => (string)$this->eStructure['id'],
				'ids' => implode(',', $ids),
				'paymentStatus' => $paymentStatus,
			])))->cInvoice->getIds(),
			[\selling\SaleLib::SEARCH_REFUNDED, \selling\SaleLib::SEARCH_DEDUCTED, \selling\SaleLib::SEARCH_TO_REFUND]
		);

	}

	// Une requête cherche la souscription par la vente `m1` de la requête de tête (`PaymentLib::getFinalCreditedModel()`)
	private function readsSubscriptionItself(array $queries): bool {
		return array_filter($queries, fn(string $query) => preg_match('/`id` ?= ?m1\.`?id\b/', $query) === 1) !== [];
	}

	// Les conditions sur une vente sans facture dans la requête de la recherche, celle qui lit la souscription sous `s1`
	private function countWithoutInvoice(array $queries): int {
		return max(array_map(fn(string $query) => str_contains($query, 's1.') ? preg_match_all('/\binvoice`? IS NULL/', $query) : 0, $queries));
	}

}
?>
