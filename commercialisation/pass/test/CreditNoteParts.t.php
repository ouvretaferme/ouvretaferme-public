<?php
namespace pass;

/**
 * Ce que devient chaque avoir de livraisons d'un abonnement (`PaymentLib::getCreditNotesParts()`) : ce qui reste à rendre
 * au client, ce qui lui est déjà rendu, et ce qui est déduit de ce que doit la souscription. Dans chaque cas, la somme des
 * trois parts est le total de l'avoir relu en base (`assertParts()`).
 *
 * - sans date : l'avoir déduit en entier ou en partie, au centime, rendu à moitié puis en entier, rendu au-delà de son
 *   montant ; la livraison annulée d'un abonnement qui court ; deux avoirs d'une même souscription ; un trop-perçu plus
 *   grand que l'avoir, dont le reste n'y est pas ; l'avoir d'une autre vente, qui n'y est pas ; un règlement en échec ou
 *   en attente, qui ne compte pas ; l'avoir marqué « Ne sera pas payée », qui garde ses parts ;
 * - à une date : un remboursement, un règlement, un avoir ou une résiliation d'après, qui ne comptent pas encore ; la date
 *   d'un mouvement bancaire, qui l'emporte sur celle du règlement ; le jour même, qui compte ; la base fermée et l'avoir
 *   d'une autre structure, refusés ;
 * - le remboursement daté avant la facture de son avoir, lu entre les deux : sans autre avoir, il n'est dans aucune part ;
 *   avec un avoir encore à rendre, il y compte comme rendu, au plus tôt le jour où l'argent sort et jusqu'à la veille de sa
 *   facture ; plus grand que ce qui y reste à rendre, il s'y arrête ; sur deux avoirs, il commence par le plus ancien ; un
 *   avoir déduit n'en reçoit rien ;
 * - un encaissement et son remboursement notés sur le même avoir, de part et d'autre de la date : l'avoir ne rend pas plus
 *   que son montant ;
 * - le nombre de requêtes, le même pour un avoir et pour quatre, leurs remboursements rapprochés de la banque ;
 * - `PaymentLib::getCreditNotesDeducted()` et `getCreditNotesDeductedByStructure()`, qui se tirent de la même lecture.
 *
 * L'offre : 30 € pour six livraisons à la demande, 5 € par livraison.
 *
 * Lancement : dev/test package=pass file=CreditNoteParts
 */
class CreditNotePartsTest extends PassFixtureTest {

	/**
	 * La première de trois échéances réglée, deux livraisons faites, résilié : la souscription ne doit plus que les 10 €
	 * réglés. L'avoir de 20 € n'a rien à rendre, il est déduit en entier.
	 */
	public function testDeductedInFull(): void {

		$ePass = $this->subscribeCount(['payments' => 3]);
		$this->doneDeliveries($ePass, 2);
		$eSaleCredit = $this->cancelPass($ePass);

		$this->assertParts([$eSaleCredit['id'] => [0.0, 0.0, 20.0]], new \Collection([$eSaleCredit]), 'l\'avoir est déduit en entier');
		$this->assertDeducted(TRUE, $eSaleCredit, 'déduit');

	}

	/**
	 * La première de trois échéances réglée, une livraison faite, résilié : 10 € réglés pour 5 € dus. L'avoir de 25 € en
	 * rend 5, et ses 20 autres sont déduits, avant comme après le remboursement.
	 */
	public function testDeductedInPart(): void {

		$ePass = $this->subscribeCount(['payments' => 3]);
		$this->doneDeliveries($ePass, 1);
		$eSaleCredit = $this->cancelPass($ePass);
		$cSaleCredit = new \Collection([$eSaleCredit]);

		$this->assertParts([$eSaleCredit['id'] => [5.0, 0.0, 20.0]], $cSaleCredit, '5 € à rendre, 20 € déduits');
		$this->assertDeducted(FALSE, $eSaleCredit, 'à rembourser');

		$this->refundOverpaid($ePass, 5.0);

		$this->assertParts([$eSaleCredit['id'] => [0.0, 5.0, 20.0]], $cSaleCredit, '5 € rendus, 20 € déduits');
		$this->assertDeducted(TRUE, $eSaleCredit, 'remboursé de sa part');

		// Ce que la liste des ventes et celle des factures lisent sur un avoir déduit
		$eSaleCreditDeducted = PaymentLib::getCreditNotesDeducted($cSaleCredit)[$eSaleCredit['id']];

		$this->assertEquals([
			'priceIncludingVat' => -25.0,
			'refundable' => 20.0,
			'refunded' => 5.0,
			'refund' => 0.0,
		], $eSaleCreditDeducted->extracts(['priceIncludingVat', 'refundable', 'refunded', 'refund']), 'l\'avoir déduit porte son prix, ce qui n\'y est pas rendu et ce qui l\'est');
		$this->assertTrue($eSaleCreditDeducted['invoice']->is($eSaleCredit['invoice']), 'et sa facture');

	}

	/**
	 * Réglé en une fois, deux livraisons faites, résilié : l'avoir rend 20 €, en deux remboursements de 10 €.
	 */
	public function testRefundedInTwoTimes(): void {

		$ePass = $this->subscribeCount();
		$this->doneDeliveries($ePass, 2);
		$eSaleCredit = $this->cancelPass($ePass);
		$cSaleCredit = new \Collection([$eSaleCredit]);

		$this->assertParts([$eSaleCredit['id'] => [20.0, 0.0, 0.0]], $cSaleCredit, 'tout est à rendre');

		$this->addPayment($eSaleCredit, -10.0);
		$this->assertParts([$eSaleCredit['id'] => [10.0, 10.0, 0.0]], $cSaleCredit, 'la moitié est rendue');

		$this->addPayment($eSaleCredit, -10.0);
		$this->assertParts([$eSaleCredit['id'] => [0.0, 20.0, 0.0]], $cSaleCredit, 'tout est rendu');
		$this->assertDeducted(FALSE, $eSaleCredit, 'rendu en entier');

	}

	/**
	 * Au centime : 80 € pour quatre livraisons, en trois échéances dont la première, 26,66 €, est réglée. Une livraison
	 * faite, résilié : 20 € dus. L'avoir de 60 € en rend 6,66, et 53,34 sont déduits.
	 */
	public function testCents(): void {

		$ePass = $this->subscribeCount(['payments' => 3], ['deliveries' => 4, 'price' => 80.0]);
		$this->doneDeliveries($ePass, 1);
		$eSaleCredit = $this->cancelPass($ePass);

		$this->assertParts([$eSaleCredit['id'] => [6.66, 0.0, 53.34]], new \Collection([$eSaleCredit]), 'les parts sont au centime');

	}

	/**
	 * Une livraison annulée sur un abonnement réglé en une fois, qui court toujours : sa part est à rendre.
	 */
	public function testCanceledDelivery(): void {

		$ePass = $this->subscribeCount();
		$eSaleCredit = $this->cancelDelivery($ePass, 6);

		$this->assertEquals(Pass::ACTIVE, PassLib::getById($ePass['id'])['status'], 'témoin : l\'abonnement court');
		$this->assertParts([$eSaleCredit['id'] => [5.0, 0.0, 0.0]], new \Collection([$eSaleCredit]), 'la livraison annulée est à rendre');

	}

	/**
	 * Deux livraisons annulées, et les 5 € rendus sur l'avoir de la seconde : chaque avoir garde ses parts, et l'avoir
	 * demandé seul a les mêmes, sans l'autre.
	 */
	public function testTwoCreditNotes(): void {

		$ePass = $this->subscribeCount();
		$eSaleCreditFirst = $this->cancelDelivery($ePass, 5);
		$eSaleCreditSecond = $this->cancelDelivery($ePass, 6);

		$this->addPayment($eSaleCreditSecond, -5.0);

		$this->assertParts([
			$eSaleCreditFirst['id'] => [5.0, 0.0, 0.0],
			$eSaleCreditSecond['id'] => [0.0, 5.0, 0.0],
		], new \Collection([$eSaleCreditFirst, $eSaleCreditSecond]), 'le remboursement compte sur l\'avoir qui l\'a reçu');

		$this->assertParts([$eSaleCreditFirst['id'] => [5.0, 0.0, 0.0]], new \Collection([$eSaleCreditFirst]), 'le premier avoir demandé seul');
		$this->assertParts([$eSaleCreditSecond['id'] => [0.0, 5.0, 0.0]], new \Collection([$eSaleCreditSecond]), 'le second avoir demandé seul');

	}

	/** L'avoir d'une vente ordinaire n'est pas celui d'un abonnement : il n'est pas dans le tableau, seul ou avec un autre. */
	public function testOrdinaryCreditNote(): void {

		$eSaleCredit = $this->cancelDelivery($this->subscribeCount(), 6);
		$eSaleCreditOrdinary = $this->createOrdinaryCreditNote();

		$this->assertParts([$eSaleCredit['id'] => [5.0, 0.0, 0.0]], new \Collection([$eSaleCreditOrdinary, $eSaleCredit]), 'seul l\'avoir de l\'abonnement y est');
		$this->assertParts([], new \Collection([$eSaleCreditOrdinary]), 'l\'avoir ordinaire demandé seul ne rend rien');

	}

	/**
	 * Un prestataire a rendu 25 € sur un avoir de 20 € : l'avoir n'a rendu que son montant.
	 */
	public function testRefundedBeyond(): void {

		$ePass = $this->subscribeCount();
		$this->doneDeliveries($ePass, 2);
		$eSaleCredit = $this->cancelPass($ePass);

		$this->addPayment($eSaleCredit, -25.0, collected: TRUE);

		$this->assertParts([$eSaleCredit['id'] => [0.0, 20.0, 0.0]], new \Collection([$eSaleCredit]), 'l\'avoir est rendu à concurrence de son montant');

	}

	/**
	 * Cinq livraisons faites, résilié, et 10 € encaissés de plus par un prestataire : le client a 15 € de trop. L'avoir de
	 * 5 € n'en fonde que 5, et les 10 autres ne sont dans aucune part.
	 */
	public function testOverpaidBeyondCreditNote(): void {

		$ePass = $this->subscribeCount();
		$this->doneDeliveries($ePass, 5);
		$eSaleCredit = $this->cancelPass($ePass);

		$this->addPayment(\selling\SaleLib::getById($ePass['sale']['id']), 10.0, collected: TRUE);

		$this->assertEquals(15.0, PaymentLib::getOverpaid(PassLib::getById($ePass['id']), \selling\SaleLib::getById($ePass['sale']['id'])), 'témoin : 15 € de trop-perçu');
		$this->assertParts([$eSaleCredit['id'] => [5.0, 0.0, 0.0]], new \Collection([$eSaleCredit]), 'l\'avoir ne rend que son montant');

	}

	/**
	 * La facture de l'avoir marquée « Ne sera pas payée », rien n'en étant rendu : son état n'est pas lu, et l'avoir garde
	 * sa part à rendre, sans date comme à une date.
	 */
	public function testNeverPaidCreditNote(): void {

		$ePass = $this->subscribeCount();
		$this->doneDeliveries($ePass, 2);
		$eSaleCredit = $this->cancelPass($ePass);

		self::setGenerated(\selling\InvoiceLib::getById($eSaleCredit['invoice']['id']));

		$eInvoiceCredit = \selling\InvoiceLib::getById($eSaleCredit['invoice']['id']);
		$this->assertTrue($eInvoiceCredit->acceptNeverPaid(), 'témoin : le geste est ouvert sur la facture de l\'avoir');

		\payment\PaymentTransactionLib::updateNeverPaid($eInvoiceCredit, checkReplace: TRUE);
		$this->assertEquals(\selling\Invoice::NEVER_PAID, \selling\InvoiceLib::getById($eInvoiceCredit['id'])['paymentStatus'], 'témoin : elle est marquée');

		$this->assertParts([$eSaleCredit['id'] => [20.0, 0.0, 0.0]], new \Collection([$eSaleCredit]), 'l\'avoir garde sa part à rendre');
		$this->assertParts([$eSaleCredit['id'] => [20.0, 0.0, 0.0]], new \Collection([$eSaleCredit]), 'à une date aussi', \Clock::date());

	}

	/**
	 * Un règlement refusé de 10 € sur la souscription et un remboursement de 5 € en attente sur l'avoir ne changent aucune
	 * part, ni aujourd'hui ni à une date.
	 */
	public function testUnpaidPaymentIsIgnored(): void {

		$ePass = $this->subscribeCount(['payments' => 3]);
		$this->doneDeliveries($ePass, 2);
		$eSaleCredit = $this->cancelPass($ePass);

		$this->createUnpaid($ePass['sale'], 10.0, \payment\Payment::FAILED);
		$this->createUnpaid($eSaleCredit, -5.0, \payment\Payment::NOT_PAID);

		$this->assertParts([$eSaleCredit['id'] => [0.0, 0.0, 20.0]], new \Collection([$eSaleCredit]), 'rien de payé, aucune part ne bouge');
		$this->assertParts([$eSaleCredit['id'] => [0.0, 0.0, 20.0]], new \Collection([$eSaleCredit]), 'à une date non plus', \Clock::date());

	}

	/** L'avoir de décembre remboursé le 8 janvier est encore à rendre en entier au 31 décembre, et jusqu'à la veille. */
	public function testRefundOfJanuary(): void {

		$this->setClock('2026-12-10 10:00:00');

		$ePass = $this->subscribeCount();
		$this->doneDeliveries($ePass, 2);
		$eSaleCredit = $this->cancelPass($ePass);
		$cSaleCredit = new \Collection([$eSaleCredit]);

		$this->setClock('2027-01-08 10:00:00');
		$this->refundOverpaid($ePass, 20.0);

		$this->assertParts([$eSaleCredit['id'] => [20.0, 0.0, 0.0]], $cSaleCredit, 'au 31 décembre, tout reste à rendre', '2026-12-31');
		$this->assertParts([$eSaleCredit['id'] => [20.0, 0.0, 0.0]], $cSaleCredit, 'la veille du remboursement aussi', '2027-01-07');
		$this->assertParts([$eSaleCredit['id'] => [0.0, 20.0, 0.0]], $cSaleCredit, 'le jour du remboursement, tout est rendu', '2027-01-08');
		$this->assertParts([$eSaleCredit['id'] => [0.0, 20.0, 0.0]], $cSaleCredit, 'et sans date');

	}

	/**
	 * Un remboursement daté du 30 décembre, dont le mouvement bancaire est du 4 janvier : la comptabilité le date de son
	 * mouvement, il n'est pas rendu au 31 décembre.
	 */
	public function testRefundDatedByItsCashflow(): void {

		$this->setClock('2026-12-10 10:00:00');

		$ePass = $this->subscribeCount();
		$this->doneDeliveries($ePass, 2);
		$eSaleCredit = $this->cancelPass($ePass);
		$cSaleCredit = new \Collection([$eSaleCredit]);

		$eCashflow = \cash\RegisterFixtureTest::createCashflow(\bank\Cashflow::DEBIT, -20.0, 'Remboursement de l\'abonnement', '2027-01-04');
		$this->addPayment($eSaleCredit, -20.0, ['paidAt' => '2026-12-30', 'cashflow' => $eCashflow]);

		$this->assertParts([$eSaleCredit['id'] => [20.0, 0.0, 0.0]], $cSaleCredit, 'au 31 décembre, le mouvement n\'est pas passé', '2026-12-31');
		$this->assertParts([$eSaleCredit['id'] => [0.0, 20.0, 0.0]], $cSaleCredit, 'le jour du mouvement, l\'avoir est rendu', '2027-01-04');

	}

	/**
	 * Résilié en décembre, 10 € réglés pour 10 € dus : l'avoir est déduit en entier. Un encaissement de 10 € arrivé d'un
	 * prestataire en janvier fait un trop-perçu, qui n'existait pas au 31 décembre.
	 */
	public function testPaymentOfJanuary(): void {

		$this->setClock('2026-12-10 10:00:00');

		$ePass = $this->subscribeCount(['payments' => 3]);
		$this->doneDeliveries($ePass, 2);
		$eSaleCredit = $this->cancelPass($ePass);
		$cSaleCredit = new \Collection([$eSaleCredit]);

		$this->setClock('2027-01-08 10:00:00');
		$this->addPayment(\selling\SaleLib::getById($ePass['sale']['id']), 10.0, collected: TRUE);

		$this->assertParts([$eSaleCredit['id'] => [0.0, 0.0, 20.0]], $cSaleCredit, 'au 31 décembre, rien n\'est à rendre', '2026-12-31');
		$this->assertParts([$eSaleCredit['id'] => [10.0, 0.0, 10.0]], $cSaleCredit, 'sans date, l\'encaissement de janvier est à rendre');

	}

	/**
	 * Résilié en décembre à la 4e livraison : l'avoir des deux dernières, 10 €, est déduit. En janvier, les livraisons 4, 3
	 * et 2 sont annulées, et la souscription doit moins que les 10 € réglés. Au 31 décembre, leurs avoirs n'y sont pas, et
	 * celui de décembre n'en est pas changé.
	 */
	public function testCreditNotesOfJanuary(): void {

		$this->setClock('2026-12-10 10:00:00');

		$ePass = $this->subscribeCount(['payments' => 3]);
		$eSaleCreditDecember = $this->cancelPass($ePass, 4);

		$this->setClock('2027-01-05 10:00:00');

		$eSaleCreditFourth = $this->cancelDelivery($ePass, 4);
		$eSaleCreditThird = $this->cancelDelivery($ePass, 3);
		$eSaleCreditSecond = $this->cancelDelivery($ePass, 2);

		$cSaleCredit = new \Collection([$eSaleCreditDecember, $eSaleCreditFourth, $eSaleCreditThird, $eSaleCreditSecond]);

		$this->assertParts([$eSaleCreditDecember['id'] => [0.0, 0.0, 10.0]], $cSaleCredit, 'au 31 décembre, le seul avoir de décembre, déduit', '2026-12-31');
		$this->assertParts([
			$eSaleCreditDecember['id'] => [5.0, 0.0, 5.0],
			$eSaleCreditFourth['id'] => [0.0, 0.0, 5.0],
			$eSaleCreditThird['id'] => [0.0, 0.0, 5.0],
			$eSaleCreditSecond['id'] => [0.0, 0.0, 5.0],
		], $cSaleCredit, 'sans date, les quatre avoirs, le plus ancien rendant les 5 € de trop');

	}

	/**
	 * Une livraison annulée en décembre, l'abonnement résilié en janvier : au 31 décembre, il se lit comme un abonnement qui
	 * court, avec sa seule livraison annulée.
	 */
	public function testCanceledInJanuary(): void {

		$this->setClock('2026-12-10 10:00:00');

		$ePass = $this->subscribeCount();
		$eSaleCreditDecember = $this->cancelDelivery($ePass, 6);
		$this->doneDeliveries($ePass, 2);

		$this->setClock('2027-01-05 10:00:00');
		$eSaleCreditJanuary = $this->cancelPass($ePass);

		$this->assertEquals(Pass::CANCELED, PassLib::getById($ePass['id'])['status'], 'témoin : l\'abonnement est résilié');

		$cSaleCredit = new \Collection([$eSaleCreditDecember, $eSaleCreditJanuary]);

		$this->assertParts([$eSaleCreditDecember['id'] => [5.0, 0.0, 0.0]], $cSaleCredit, 'au 31 décembre, la livraison annulée est à rendre', '2026-12-31');
		$this->assertParts([
			$eSaleCreditDecember['id'] => [5.0, 0.0, 0.0],
			$eSaleCreditJanuary['id'] => [15.0, 0.0, 0.0],
		], $cSaleCredit, 'sans date, la résiliation l\'est aussi');

	}

	/** L'avoir et son remboursement du 31 décembre comptent ce jour-là. La veille, l'avoir n'existe pas. */
	public function testSameDay(): void {

		$this->setClock('2026-12-10 10:00:00');

		$ePass = $this->subscribeCount();
		$this->doneDeliveries($ePass, 2);

		$this->setClock('2026-12-31 10:00:00');

		$eSaleCredit = $this->cancelPass($ePass);
		$this->refundOverpaid($ePass, 20.0);

		$this->assertParts([$eSaleCredit['id'] => [0.0, 20.0, 0.0]], new \Collection([$eSaleCredit]), 'le jour même, l\'avoir y est, rendu', '2026-12-31');
		$this->assertParts([], new \Collection([$eSaleCredit]), 'la veille, il n\'y est pas', '2026-12-30');

	}

	/**
	 * Un remboursement daté du 20 décembre, noté sur la facture d'un avoir du 5 janvier, n'y est pas tant que l'avoir n'y
	 * est pas.
	 */
	public function testRefundDatedBeforeItsCreditNote(): void {

		$this->setClock('2026-12-10 10:00:00');

		$ePass = $this->subscribeCount();
		$this->doneDeliveries($ePass, 2);

		$this->setClock('2027-01-05 10:00:00');

		$eSaleCredit = $this->cancelPass($ePass);
		$this->addPayment($eSaleCredit, -20.0, ['paidAt' => '2026-12-20']);

		$this->assertParts([], new \Collection([$eSaleCredit]), 'au 31 décembre, ni l\'avoir ni son remboursement', '2026-12-31');
		$this->assertParts([$eSaleCredit['id'] => [0.0, 20.0, 0.0]], new \Collection([$eSaleCredit]), 'le jour de l\'avoir, il est rendu', '2027-01-05');

	}

	/**
	 * Une livraison annulée en décembre, une autre en janvier, et 5 € virés le 30 décembre, notés sur le second avoir. Au
	 * 31 décembre, le client n'attend plus rien : ces 5 € sont rendus sur le premier. Le jour du second avoir, ils sont sur
	 * lui, et le client a deux livraisons annulées pour 5 € rendus : 5 € restent à rendre, sur le plus ancien.
	 */
	public function testRefundAheadOfItsCreditNote(): void {

		$this->setClock('2026-12-10 10:00:00');

		$ePass = $this->subscribeCount();
		$eSaleCreditDecember = $this->cancelDelivery($ePass, 6);

		$this->setClock('2027-01-05 10:00:00');

		$eSaleCreditJanuary = $this->cancelDelivery($ePass, 5);
		$this->addPayment($eSaleCreditJanuary, -5.0, ['paidAt' => '2026-12-30']);

		$cSaleCredit = new \Collection([$eSaleCreditDecember, $eSaleCreditJanuary]);
		$both = [
			$eSaleCreditDecember['id'] => [5.0, 0.0, 0.0],
			$eSaleCreditJanuary['id'] => [0.0, 5.0, 0.0],
		];

		$this->assertParts([$eSaleCreditDecember['id'] => [5.0, 0.0, 0.0]], $cSaleCredit, 'la veille du virement, le premier avoir est à rendre', '2026-12-29');
		$this->assertParts([$eSaleCreditDecember['id'] => [0.0, 5.0, 0.0]], $cSaleCredit, 'le jour du virement, il est rendu', '2026-12-30');
		$this->assertParts([$eSaleCreditDecember['id'] => [0.0, 5.0, 0.0]], $cSaleCredit, 'au 31 décembre aussi, le second n\'y est pas', '2026-12-31');
		$this->assertParts([$eSaleCreditDecember['id'] => [0.0, 5.0, 0.0]], $cSaleCredit, 'la veille du second avoir aussi', '2027-01-04');
		$this->assertParts($both, $cSaleCredit, 'le jour du second avoir, le virement est sur lui', '2027-01-05');
		$this->assertParts($both, $cSaleCredit, 'et sans date');

	}

	/**
	 * Une livraison annulée en décembre, l'abonnement résilié en janvier, et les 15 € de cet avoir virés le 30 décembre. Au
	 * 31 décembre, l'avoir de décembre n'en reçoit que ses 5 €, et les 10 autres ne sont dans aucune part.
	 */
	public function testRefundAheadBeyondCreditNote(): void {

		$this->setClock('2026-12-10 10:00:00');

		$ePass = $this->subscribeCount();
		$eSaleCreditDecember = $this->cancelDelivery($ePass, 6);
		$this->doneDeliveries($ePass, 2);

		$this->setClock('2027-01-05 10:00:00');

		$eSaleCreditJanuary = $this->cancelPass($ePass);
		$this->addPayment($eSaleCreditJanuary, -15.0, ['paidAt' => '2026-12-30']);

		$cSaleCredit = new \Collection([$eSaleCreditDecember, $eSaleCreditJanuary]);

		$this->assertParts([$eSaleCreditDecember['id'] => [0.0, 5.0, 0.0]], $cSaleCredit, 'au 31 décembre, l\'avoir est rendu à concurrence de son montant', '2026-12-31');
		$this->assertParts([
			$eSaleCreditDecember['id'] => [5.0, 0.0, 0.0],
			$eSaleCreditJanuary['id'] => [0.0, 15.0, 0.0],
		], $cSaleCredit, 'le jour de la résiliation, les 15 € sont sur son avoir', '2027-01-05');

	}

	/**
	 * Deux livraisons annulées en décembre, l'abonnement résilié en janvier, et 7 € de cet avoir virés le 30 décembre. Au
	 * 31 décembre, le plus ancien en reçoit 5, le suivant les 2 qui restent.
	 */
	public function testRefundAheadOnTwoCreditNotes(): void {

		$this->setClock('2026-12-10 10:00:00');

		$ePass = $this->subscribeCount();
		$eSaleCreditFirst = $this->cancelDelivery($ePass, 6);
		$eSaleCreditSecond = $this->cancelDelivery($ePass, 5);
		$this->doneDeliveries($ePass, 2);

		$this->setClock('2027-01-05 10:00:00');

		$eSaleCreditJanuary = $this->cancelPass($ePass);
		$this->addPayment($eSaleCreditJanuary, -7.0, ['paidAt' => '2026-12-30']);

		$this->assertParts([
			$eSaleCreditFirst['id'] => [0.0, 5.0, 0.0],
			$eSaleCreditSecond['id'] => [3.0, 2.0, 0.0],
		], new \Collection([$eSaleCreditFirst, $eSaleCreditSecond, $eSaleCreditJanuary]), 'au 31 décembre, du plus ancien au plus récent', '2026-12-31');

	}

	/**
	 * Résilié en décembre à la 4e livraison, 10 € réglés pour 20 € dus : l'avoir de 10 € est déduit. Trois livraisons
	 * annulées en janvier font 5 € de trop, virés dès le 30 décembre. Au 31 décembre, cet avoir n'a rien à rendre, et ne
	 * reçoit rien.
	 */
	public function testRefundAheadOfDeductedCreditNote(): void {

		$this->setClock('2026-12-10 10:00:00');

		$ePass = $this->subscribeCount(['payments' => 3]);
		$eSaleCreditDecember = $this->cancelPass($ePass, 4);

		$this->setClock('2027-01-05 10:00:00');

		$this->cancelDelivery($ePass, 4);
		$this->cancelDelivery($ePass, 3);
		$this->addPayment($this->cancelDelivery($ePass, 2), -5.0, ['paidAt' => '2026-12-30']);

		$this->assertParts([$eSaleCreditDecember['id'] => [0.0, 0.0, 10.0]], new \Collection([$eSaleCreditDecember]), 'au 31 décembre, l\'avoir reste déduit en entier', '2026-12-31');

	}

	/**
	 * Résilié en décembre à la 2e livraison, puis cette livraison annulée : un avoir de 20 € et un de 5 €, à rendre. Sur le
	 * premier, un encaissement de 10 € daté du 20 décembre et un remboursement de 30 € daté du 5 janvier, notés ensemble.
	 * Au 31 décembre, seul l'encaissement est passé : le premier avoir ne rend toujours que ses 20 €, et le second ses 5.
	 */
	public function testCollectedThenRefundedOnCreditNote(): void {

		$this->setClock('2026-12-10 10:00:00');

		$ePass = $this->subscribeCount();
		$eSaleCreditFirst = $this->cancelPass($ePass, 2);
		$eSaleCreditSecond = $this->cancelDelivery($ePass, 2);
		$cSaleCredit = new \Collection([$eSaleCreditFirst, $eSaleCreditSecond]);

		$this->setClock('2027-01-05 10:00:00');

		$this->addPayments($eSaleCreditFirst, [
			['amountIncludingVat' => 10.0, 'paidAt' => '2026-12-20'],
			['amountIncludingVat' => -30.0, 'paidAt' => '2027-01-05'],
		]);

		$this->assertParts([
			$eSaleCreditFirst['id'] => [20.0, 0.0, 0.0],
			$eSaleCreditSecond['id'] => [5.0, 0.0, 0.0],
		], $cSaleCredit, 'au 31 décembre, chaque avoir rend son montant', '2026-12-31');
		$this->assertParts([
			$eSaleCreditFirst['id'] => [0.0, 20.0, 0.0],
			$eSaleCreditSecond['id'] => [5.0, 0.0, 0.0],
		], $cSaleCredit, 'le jour du remboursement, le premier est rendu', '2027-01-05');

	}

	/**
	 * À une date, un règlement se lit dans la base de la structure : la base fermée est refusée, l'avoir d'une autre
	 * structure aussi, seul ou avec celui de la structure ouverte. Sans date, les deux structures se lisent ensemble.
	 */
	public function testDateNeedsTheStructureConnected(): void {

		$eSaleCredit = $this->cancelDelivery($this->subscribeCount(), 6);
		$eSaleCreditOther = $this->cancelDelivery($this->subscribeCount(), 6);

		// La seconde souscription, son avoir et leurs règlements passent à une autre structure du décor, sans le Lib : un
		// abonnement ne change pas de structure, et le créer là-bas demanderait d'ouvrir sa base, qui migrerait
		$eStructureOther = new \structure\Structure(['id' => \structure\FixtureLib::F2]);
		$salesOther = [$eSaleCreditOther['id'], $eSaleCreditOther['duplicateOf']['id']];

		\payment\Payment::model()
			->whereSale('IN', $salesOther)
			->update(['structure' => $eStructureOther]);

		\selling\Sale::model()
			->whereId('IN', $salesOther)
			->update(['structure' => $eStructureOther]);

		$cSaleCredit = new \Collection([$eSaleCredit, $eSaleCreditOther]);
		$date = \Clock::date();

		$parts = [
			$eSaleCredit['id'] => [5.0, 0.0, 0.0],
			$eSaleCreditOther['id'] => [5.0, 0.0, 0.0],
		];

		$this->assertParts($parts, $cSaleCredit, 'sans date, les avoirs de deux structures');
		$this->asClosed(fn() => $this->assertParts($parts, $cSaleCredit, 'sans date, la base fermée ne change rien'));

		$this->assertParts([$eSaleCredit['id'] => [5.0, 0.0, 0.0]], new \Collection([$eSaleCredit]), 'à une date, l\'avoir de la structure ouverte', $date);

		$refusedOther = 'Database of structure #'.\structure\FixtureLib::F2.' is not connected';

		$this->assertEquals($refusedOther, $this->getRefusal($cSaleCredit, $date), 'à une date, deux structures sont refusées');
		$this->assertEquals($refusedOther, $this->getRefusal(new \Collection([$eSaleCreditOther]), $date), 'une autre structure que celle qui est ouverte aussi');
		$this->assertEquals('Database of structure #'.$this->eStructure['id'].' is not connected', $this->asClosed(fn() => $this->getRefusal(new \Collection([$eSaleCredit]), $date)), 'la base fermée aussi');

	}

	/**
	 * Un avoir d'un abonnement et quatre avoirs de deux abonnements se lisent en autant de requêtes, sans date et à une date,
	 * remboursements datés avant leur avoir compris : au 31 décembre, un sur le premier abonnement, deux sur le second.
	 * Chaque remboursement a son mouvement bancaire, que les parts à une date lisent.
	 */
	public function testQueriesDoNotGrow(): void {

		$this->setClock('2026-12-10 10:00:00');

		$ePass = $this->subscribeCount();
		$cSaleCreditOne = new \Collection([$this->cancelDeliveryRefunded($ePass, 6, '2026-12-10')]);

		$ePassOther = $this->subscribeCount();
		$cSaleCreditFour = new \Collection([
			$cSaleCreditOne->first(),
			$this->cancelDeliveryRefunded($ePassOther, 6, '2026-12-10'),
			$this->cancelDeliveryRefunded($ePassOther, 5, '2026-12-10'),
			$this->cancelDeliveryRefunded($ePassOther, 4, '2026-12-10'),
		]);

		$this->setClock('2027-01-05 10:00:00');

		$this->cancelDeliveryRefunded($ePass, 5, '2026-12-30');
		$this->cancelDeliveryRefunded($ePassOther, 3, '2026-12-30');
		$this->cancelDeliveryRefunded($ePassOther, 2, '2026-12-30');

		foreach([NULL, '2027-01-05', '2026-12-31'] as $date) {

			$label = ($date === NULL) ? 'sans date' : 'au '.$date;

			// Le premier appel remplit ce que le processus garde en mémoire
			$this->assertEquals(4, count(PaymentLib::getCreditNotesParts($cSaleCreditFour, $date)), $label.', témoin : quatre avoirs lus');

			$queries = $this->countQueries(fn() => PaymentLib::getCreditNotesParts($cSaleCreditOne, $date));

			$this->assertTrue($queries > 0, $label.', témoin : un avoir se lit en base');
			$this->assertEquals($queries, $this->countQueries(fn() => PaymentLib::getCreditNotesParts($cSaleCreditFour, $date)), $label.', quatre avoirs en autant de requêtes qu\'un');

		}

		$this->assertEquals(0, $this->countQueries(fn() => $this->assertEquals([], PaymentLib::getCreditNotesParts(new \Collection(), \Clock::date()), 'aucun avoir, aucune part')), 'ni aucune requête');

	}

	/**
	 * Les parts de chaque avoir, `[à rendre, rendu, déduit]` sous son identifiant, et leur somme comparée au total de
	 * l'avoir relu en base. L'ordre des avoirs n'est promis à personne : les deux tableaux sont triés.
	 */
	private function assertParts(array $expected, \Collection $cSaleCredit, string $message, ?string $date = NULL): void {

		$expected = array_map(fn(array $amounts) => array_combine(['refund', 'refunded', 'deducted'], $amounts), $expected);
		ksort($expected);

		$parts = PaymentLib::getCreditNotesParts($cSaleCredit, $date);
		ksort($parts);

		$this->assertEquals($expected, $parts, $message);

		foreach($parts as $saleId => $amounts) {

			$total = \selling\Sale::model()
				->whereId($saleId)
				->getValue('priceIncludingVat');

			$this->assertEquals(-$total, round(array_sum($amounts), 2), $message.' : la somme des parts est le total de l\'avoir');

		}

	}

	// L'avoir est, ou non, parmi ceux que la liste des ventes et la recherche « À rembourser » disent déduits
	private function assertDeducted(bool $expected, \selling\Sale $eSaleCredit, string $message): void {

		$this->assertEquals([$expected, $expected], [
			PaymentLib::getCreditNotesDeducted(new \Collection([$eSaleCredit]))->offsetExists($eSaleCredit['id']),
			PaymentLib::getCreditNotesDeductedByStructure($this->eStructure)->offsetExists($eSaleCredit['id']),
		], $message.' : '.($expected ? 'parmi les avoirs déduits' : 'absent des avoirs déduits').', par la liste d\'avoirs et par la structure');

	}

	private function getRefusal(\Collection $cSaleCredit, string $date): ?string {

		try {
			PaymentLib::getCreditNotesParts($cSaleCredit, $date);
		}
		catch(\Exception $exception) {
			return $exception->getMessage();
		}

		return NULL;

	}

	// `$closure` jouée sans structure ouverte
	private function asClosed(\Closure $closure): mixed {

		return \structure\StructureLib::keepConnection(function() use($closure) {

			\structure\Structure::resetConnected();

			return $closure();

		});

	}

	// Un abonnement au nombre de livraisons, son premier règlement noté le jour de l'horloge
	private function subscribeCount(array $input = [], array $offer = []): Pass {
		return $this->subscribe($this->createOffer($offer + ['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL] + $input + $this->getPaid(\Clock::date()));
	}

	private function doneDeliveries(Pass $ePass, int $number): void {

		foreach($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] <= $number) as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livraison faite');
		}

	}

	// Résilie après la dernière livraison faite, ou après celle de rang `$position`, encore à faire, et rend l'avoir
	private function cancelPass(Pass $ePass, ?int $position = NULL): \selling\Sale {

		$cDelivery = DeliveryLib::getByPass($ePass);

		$eDeliveryEnd = ($position === NULL) ?
			$cDelivery->find(fn(Delivery $e) => $e['status'] === Delivery::DONE)->last() :
			$cDelivery->find(fn(Delivery $e) => $e['position'] === $position)->first();

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => $eDeliveryEnd['id'],
		])), 'décor : résilié');

		return $this->getCreditNoteLast($ePass);

	}

	private function cancelDelivery(Pass $ePass, int $position): \selling\Sale {

		$this->assertTrue(DeliveryLib::cancel($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first()), 'décor : livraison '.$position.' annulée');

		return $this->getCreditNoteLast($ePass);

	}

	// Annule une livraison et rend les 5 € de son avoir, par un règlement rapproché de son mouvement bancaire de `$date`
	private function cancelDeliveryRefunded(Pass $ePass, int $position, string $date): \selling\Sale {

		$eSaleCredit = $this->cancelDelivery($ePass, $position);

		$this->addPayment($eSaleCredit, -5.0, [
			'paidAt' => $date,
			'cashflow' => \cash\RegisterFixtureTest::createCashflow(\bank\Cashflow::DEBIT, -5.0, 'Remboursement de la livraison '.$position, $date),
		]);

		return $eSaleCredit;

	}

	// Le dernier avoir de la souscription, celui du geste qui vient d'être joué
	private function getCreditNoteLast(Pass $ePass): \selling\Sale {

		return \selling\Sale::model()
			->select(['id', 'structure', 'customer', 'invoice', 'duplicateOf'])
			->whereDuplicateOf($ePass['sale'])
			->sort(['id' => SORT_DESC])
			->getCollection(0, 1)
			->first();

	}

	/**
	 * Un règlement noté à la main sur la facture de la vente, au jour de l'horloge sauf `$properties`. `$collected`, un
	 * prestataire l'a passé de lui-même : son montant n'est pas refusé.
	 */
	private function addPayment(\selling\Sale $eSale, float $amount, array $properties = [], bool $collected = FALSE): void {
		$this->addPayments($eSale, [['amountIncludingVat' => $amount] + $properties], $collected);
	}

	// Des règlements notés ensemble, dont le produit juge la somme et non chacun
	private function addPayments(\selling\Sale $eSale, array $payments, bool $collected = FALSE): void {

		$cPayment = new \Collection();

		foreach($payments as $properties) {

			$cPayment[] = new \payment\Payment($properties + [
				'structure' => $this->eStructure,
				'method' => $this->getMethod(),
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date(),
			]);

		}

		\payment\PaymentTransactionLib::addCollection(\selling\InvoiceLib::getById($eSale['invoice']['id']), $cPayment, collected: $collected);

	}

	// « Noter le remboursement » du trop-perçu, au jour de l'horloge, dont le décor vérifie le montant
	private function refundOverpaid(Pass $ePass, float $overpaid): void {

		$ePass = PassLib::getById($ePass['id']);

		$this->assertEquals($overpaid, PaymentLib::getOverpaid($ePass, \selling\SaleLib::getById($ePass['sale']['id'])), 'décor : le trop-perçu à rembourser');

		$this->assertTrue(PassLib::refundOverpaid($ePass, new \payment\Payment([
			'method' => $this->getMethod(),
			'paidAt' => \Clock::date(),
		])), 'décor : remboursé');

	}

	private function getMethod(): \payment\Method {
		return \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first();
	}

	// Un règlement en échec ou en attente, avec son montant
	private function createUnpaid(\selling\Sale $eSale, float $amount, string $status): void {

		$eMethod = $this->getMethod();

		// Sans build(), qui ne pose pas de montant sur une ligne non payée : celle d'un paiement en ligne en garde un
		$ePayment = new \payment\Payment([
			'source' => \payment\Payment::SALE,
			'sale' => $eSale,
			'customer' => $this->getCustomer(),
			'structure' => $this->eStructure,
			'method' => $eMethod,
			'methodName' => $eMethod['name'],
			'status' => $status,
			'amountIncludingVat' => $amount,
		]);

		\payment\Payment::model()->insert($ePayment);

	}

	// L'avoir d'une vente ordinaire de 10 €, livrée du jour
	private function createOrdinaryCreditNote(): \selling\Sale {

		$eSale = $this->createSale();
		$this->createItem($eSale, unitPrice: 10.0);

		$eSaleCredit = $this->createCreditNoteOf(\selling\SaleLib::getById($eSale['id']));

		$this->assertEquals([-10.0, $eSale['id']], [$eSaleCredit['priceIncludingVat'], $eSaleCredit['duplicateOf']['id'] ?? NULL], 'témoin : un avoir de 10 € sur la vente ordinaire');

		return $eSaleCredit;

	}

}
?>
