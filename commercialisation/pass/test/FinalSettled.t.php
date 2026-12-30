<?php
namespace pass;

/**
 * La facture finale d'un abonnement que ses avoirs de livraisons soldent (`PaymentLib::getFinalsSettled()`) se dit
 * « Soldée » (`\selling\Sale::SETTLED`), avec ce que le client a réglé et ce que les avoirs déduisent : sur sa fiche,
 * dans la liste des factures, sur la fiche de l'abonnement et sur la commande que lit la cliente. Sans règlement à elle,
 * elle n'ouvre plus le panneau de règlement (`FinalSettledCorrect.t.php` joue celle qui en porte un). L'état est affiché,
 * jamais écrit : la finale garde en base celui de ses règlements. Une finale réglée en argent, une finale qui doit encore
 * une échéance et une facture hors abonnement gardent leur état. La recherche des factures retient les avoirs déduits sous
 * « Déduit » (`\selling\SaleLib::SEARCH_DEDUCTED`), et plus sous « Remboursé ».
 *
 * La finale qui doit encore dit ce que ses avoirs lui laissent (`\selling\InvoiceLib::getOwed()`) : sa page réclame ce
 * reste sous son montant, son panneau de règlement le propose, et les totaux de l'accueil et de la liste des factures la
 * comptent pour lui. Une facture hors abonnement réclame son net, comme son PDF. La relance de la finale réclame ce même
 * reste une fois ses échéances passées (`\selling\InvoiceLib::fillPassLate()`, éprouvée par `InvoiceRemind`).
 *
 * Une finale que ses avoirs couvrent, soldée ou à trop-perçu, n'attend plus rien : les requêtes l'écartent de ce qui
 * reste à encaisser et des relances (`PaymentLib::applyFinalsNotCovered()`), la relance d'une seule facture la refuse,
 * à l'écran comme par l'API, et la recherche la retient sous « Soldée » (`\selling\SaleLib::SEARCH_SETTLED`), ni sous
 * « Non payé » ni sous « Payé partiellement ». La règle est écrite deux fois, en SQL et en PHP
 * (`PaymentLib::getFinalsCovered()`) : `testSqlMatchesPhp()` compare les deux sur chaque décor.
 *
 * La finale à trop-perçu se dit « Trop-perçu » dans la liste des factures comme dans celle des ventes, et la recherche
 * de chacune la retient sous Trop-perçu, plus sous Payé. Sans règlement à elle, elle n'en propose aucun à choisir, et dit
 * sous son trop-perçu ce que ses avoirs déduisent. La recherche des ventes ne retient la souscription couverte
 * sous aucune valeur qui attend un règlement ; elle propose « Soldée » à une structure qui tient des abonnements, et y
 * retient la souscription soldée. Une facture ou une vente hors abonnement payée en trop garde l'état et le chiffre
 * qu'elle a en base, et sa place dans la recherche.
 *
 * L'offre : 30 € pour six livraisons à la demande, 5 € par livraison, en trois échéances de 10 €.
 *
 * Le rendu des vraies vues n'est lu que pour l'adresse du panneau de règlement, que l'œil ne voit pas, et pour la somme
 * que la page d'une facture réclame, que sa vue choisit. Les marques et leur place se jugent dans Chrome.
 *
 * Lancement : dev/test package=pass file=FinalSettled
 */
class FinalSettledTest extends PassFixtureTest {

	/**
	 * La première échéance réglée, deux livraisons faites, résilié : l'avoir des quatre autres ramène le dû aux 10 €
	 * réglés. La finale de 30 € est soldée de 10 € réglés et de 20 € déduits par l'avoir.
	 */
	public function testFinalSettledByCreditNote(): void {

		[$ePass, $eSale, $eInvoice, $eInvoiceCredit] = $this->createCanceled(done: 2);

		if($this->assertDecorPresent([10.0, 10.0] === [PaymentLib::getDue($ePass, $eSale), PaymentLib::getPaid($eSale)], 'les avoirs ramènent le dû au réglé') === FALSE) {
			return;
		}

		$expected = ['paid' => 10.0, 'deducted' => 20.0, 'count' => 1, 'creditNotes' => [$eInvoiceCredit['number']], 'settledAt' => $eInvoiceCredit['date']];

		$this->assertTrue($eInvoiceCredit['number'] !== NULL, 'témoin : l\'avoir généré porte un numéro');
		$this->assertEquals(['covered' => [$eSale['id']], 'settled' => [$eSale['id'] => $expected], 'overpaid' => [], 'owed' => []], PaymentLib::getFinalsSettled(new \Collection([$eSale])), 'la finale est soldée de 10 € réglés et 20 € déduits par son avoir, le jour de sa facture');

		// La facture, dans la liste des factures et sur sa fiche. Le règlement de l'échéance est resté sur la vente : la
		// finale n'en porte aucun
		$paymentStatus = $eInvoice['paymentStatus'];

		$this->assertTrue(in_array($paymentStatus, [NULL, \selling\Invoice::NOT_PAID], TRUE), 'témoin : en base, la finale n\'est pas payée');

		$cInvoice = new \Collection([$eInvoice['id'] => $eInvoice]);
		\selling\InvoiceLib::fillPaymentStatusShown($cInvoice);

		$this->assertEquals([\selling\Sale::SETTLED, $expected], [$eInvoice['paymentStatusShown'], $eInvoice['settledShown']], 'la facture se dit soldée, avec son détail');
		$this->assertEquals($paymentStatus, \selling\InvoiceLib::getById($eInvoice['id'])['paymentStatus'], 'en base, la finale garde l\'état de ses règlements');

		[, $htmlInvoice] = $this->renderView('selling/invoice', '/facture/{id}', ['id' => (string)$eInvoice['id']]);

		$this->assertFalse(str_contains($htmlInvoice, 'invoice:updatePayment?id='.$eInvoice['id']), 'sa fiche n\'ouvre plus le panneau de règlement');

		// La fiche de l'abonnement
		[, $htmlPass] = $this->renderRecordHead($ePass);

		$this->assertEquals('Réglé en entier 10,00 € après l\'avoir', $this->readRecordItem($htmlPass, s("Règlement")), 'la fiche de l\'abonnement dit réglés les 10 € que l\'avoir laisse');
		$this->assertFalse(str_contains($htmlPass, 'invoice:updatePayment?id='.$eInvoice['id']), 'sans lien vers le panneau de la finale');

		// La liste des ventes de la structure et la commande de la cliente
		$cSale = \selling\SaleLib::getByIds([$eSale['id']]);
		\selling\SaleLib::fillPaymentStatusShown($cSale);

		$this->assertEquals([\selling\Sale::SETTLED, $expected, $expected], [$cSale->first()['paymentStatusShown'], $cSale->first()['settledShown'], $cSale->first()['invoice']['settledShown']], 'la souscription se dit soldée, et sa facture porte le détail pour la liste des ventes');

		[$dataOrder] = $this->runAs($this->getUser(), fn() => $this->renderView('selling/order', '/commande/{id}', ['id' => (string)$eSale['id']]));

		$this->assertEquals([\selling\Sale::SETTLED, $expected], [$dataOrder->e['paymentStatusShown'], $dataOrder->e['settledShown']], 'la cliente lit ce que lit la structure');

	}

	/**
	 * Résilié après une seule livraison faite, le client doit 5 € et en a réglé 10 : 5 € attendent de lui être rendus.
	 * La finale à trop-perçu ne se dit pas soldée, ni sur la facture ni sur la commande de la cliente.
	 */
	public function testFinalOverpaidIsNotSettled(): void {

		[$ePass, $eSale, $eInvoice, $eInvoiceCredit] = $this->createCanceled(done: 1);

		if($this->assertDecorPresent([5.0, 10.0] === [PaymentLib::getDue($ePass, $eSale), PaymentLib::getPaid($eSale)], 'le client a réglé 5 € de trop') === FALSE) {
			return;
		}

		$expected = ['overpaid' => 5.0, 'deducted' => 25.0, 'count' => 1, 'creditNotes' => [$eInvoiceCredit['number']]];

		$this->assertEquals(['covered' => [$eSale['id']], 'settled' => [], 'overpaid' => [$eSale['id'] => $expected], 'owed' => []], PaymentLib::getFinalsSettled(new \Collection([$eSale])), 'la finale à trop-perçu n\'est pas soldée, elle garde 5 € à rendre, une fois les 25 € de son avoir déduits');

		$cInvoice = new \Collection([$eInvoice['id'] => $eInvoice]);
		\selling\InvoiceLib::fillPaymentStatusShown($cInvoice);

		$cSale = \selling\SaleLib::getByIds([$eSale['id']]);
		\selling\SaleLib::fillPaymentStatusShown($cSale);

		$this->assertTrue($eInvoice['paymentStatusShown'] !== \selling\Sale::SETTLED and $cSale->first()['paymentStatusShown'] !== \selling\Sale::SETTLED, 'ni la facture ni la vente ne le disent');

	}

	/**
	 * Résilié après trois livraisons faites, le client doit 15 € et en a réglé 10 : la finale attend encore 5 € et garde
	 * son état. Sa page réclame ces 5 €, avec l'avoir qui déduit les 15 autres, quand le net du PDF, sans lui, en dit 20.
	 * Son panneau de règlement les propose, et rien au-delà.
	 */
	public function testFinalOwing(): void {

		[$ePass, $eSale, $eInvoice, $eInvoiceCredit] = $this->createCanceled(done: 3);

		if($this->assertDecorPresent([15.0, 10.0] === [PaymentLib::getDue($ePass, $eSale), PaymentLib::getPaid($eSale)], 'l\'avoir laisse 5 € à régler') === FALSE) {
			return;
		}

		$owed = ['remaining' => 5.0, 'deducted' => 15.0, 'count' => 1, 'creditNotes' => [$eInvoiceCredit['number']]];

		$this->assertEquals(['covered' => [], 'settled' => [], 'overpaid' => [], 'owed' => [$eSale['id'] => $owed]], PaymentLib::getFinalsSettled(new \Collection([$eSale])), 'la finale attend 5 €, une fois les 15 € de son avoir déduits');

		$cInvoice = new \Collection([$eInvoice['id'] => $eInvoice]);
		\selling\InvoiceLib::fillPaymentStatusShown($cInvoice);

		$this->assertEquals([NULL, NULL, $owed], [$eInvoice['paymentStatusShown'], $eInvoice['settledShown'], $eInvoice['owedShown']], 'elle dit l\'état de ses règlements, et son reste');

		[$data, $htmlInvoice] = $this->renderView('selling/invoice', '/facture/{id}', ['id' => (string)$eInvoice['id']]);

		$this->assertTrue(str_contains($htmlInvoice, 'invoice:updatePayment?id='.$eInvoice['id']), 'elle ouvre son panneau de règlement');
		$this->assertEquals([10.0, 20.0], $data->e['paymentAmounts'], 'témoin : le net de son PDF reste de 20 €');
		$this->assertEquals([s("Montant") => 30.0, s("Déjà réglé") => 10.0, s("À régler") => 5.0], $this->readInvoiceAmounts($htmlInvoice), 'sa page réclame les 5 € de la fiche de l\'abonnement');
		$this->assertTrue(str_contains($this->getRecordItems($htmlInvoice)[s("À régler")] ?? '', encode($eInvoiceCredit['number'])), 'et nomme l\'avoir déduit');

		$panel = $this->renderPanel('selling/invoice', 'updatePayment', ['id' => (string)$eInvoice['id']]);

		$this->assertEquals([5.0, 5.0], $this->readPanelAmounts($panel), 'son panneau de règlement propose 5 € et ne vise pas plus');
		$this->assertTrue(str_contains($panel, s("À régler {value}", \util\TextUi::money(5.0))), 'sous un titre qui dit ce reste');

	}

	/**
	 * À régler en une fois, sans rien de réglé, et résilié après trois livraisons faites : le panneau ne lit pas son
	 * échéance, et la facture n'a ni acompte ni règlement. Sa page et son panneau réclament les 15 € que l'avoir laisse sur
	 * les 30.
	 */
	public function testFinalOwingOnce(): void {

		[$ePass, $eSale, $eInvoice] = $this->cancel($this->subscribe($this->createCountOffer(), ['startAt' => NULL]), 3);

		if($this->assertDecorPresent([15.0, 0.0, 1] === [PaymentLib::getDue($ePass, $eSale), PaymentLib::getPaid($eSale), PaymentLib::getByPass($ePass)->count()], 'l\'avoir laisse 15 € à régler, sans règlement') === FALSE) {
			return;
		}

		[, $htmlInvoice] = $this->renderView('selling/invoice', '/facture/{id}', ['id' => (string)$eInvoice['id']]);

		$this->assertEquals([s("Montant") => 30.0, s("À régler") => 15.0], $this->readInvoiceAmounts($htmlInvoice), 'sa page réclame 15 €, sous son montant');
		$this->assertEquals([15.0, 15.0], $this->readPanelAmounts($this->renderPanel('selling/invoice', 'updatePayment', ['id' => (string)$eInvoice['id']])), 'son panneau de règlement propose 15 € et ne vise pas plus');

	}

	/**
	 * Souscrit et réglé en une fois, sans livraison annulée : la finale est payée en argent, aucun avoir n'y déduit
	 * rien, et elle se dit Payé.
	 */
	public function testFinalPaidInMoneyIsUnchanged(): void {

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL] + $this->getPaid(\Clock::date()));
		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

		if($this->assertDecorPresent($eSale['invoice']->notEmpty(), 'la souscription réglée en une fois est facturée') === FALSE) {
			return;
		}

		self::setGenerated(\selling\InvoiceLib::getById($eSale['invoice']['id'], \selling\Invoice::getSelection()));

		$eInvoice = \selling\InvoiceLib::getById($eSale['invoice']['id']);

		$this->assertEquals(\selling\Invoice::PAID, $eInvoice['paymentStatus'], 'témoin : la finale est payée');
		$this->assertEquals(['covered' => [], 'settled' => [], 'overpaid' => [], 'owed' => []], PaymentLib::getFinalsSettled(new \Collection([$eSale])), 'aucun avoir ne la solde, et elle ne doit rien');

		$cInvoice = new \Collection([$eInvoice['id'] => $eInvoice]);
		\selling\InvoiceLib::fillPaymentStatusShown($cInvoice);

		$this->assertEquals([NULL, NULL], [$eInvoice['paymentStatusShown'], $eInvoice['settledShown']], 'elle dit Payé, son état');

		$cSale = \selling\SaleLib::getByIds([$eSale['id']]);
		\selling\SaleLib::fillPaymentStatusShown($cSale);

		$this->assertEquals(NULL, $cSale->first()['paymentStatusShown'], 'sa souscription aussi');

	}

	/**
	 * Une facture de vente hors abonnement, générée et non réglée, n'est jamais soldée : elle garde son état, et sa page
	 * comme son panneau de règlement réclament son prix.
	 */
	public function testOrdinaryInvoiceIsUnchanged(): void {

		$eSale = $this->createSale();
		$this->createItem($eSale, unitPrice: 12.0);
		$eSale = \selling\SaleLib::getById($eSale['id']);

		$eInvoice = \selling\InvoiceLib::getNew($this->eStructure, \selling\Invoice::FINAL);

		$eInvoice->merge([
			'customer' => $eSale['customer'],
			'status' => \selling\Invoice::CONFIRMED,
			'cSale' => new \Collection([$eSale]),
			'sales' => [$eSale['id']],
			'dueDate' => \Clock::date(),
		]);

		\selling\InvoiceLib::create($eInvoice);

		self::setGenerated(\selling\InvoiceLib::getById($eInvoice['id'], \selling\Invoice::getSelection()));

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

		$cInvoice = new \Collection([$eInvoice['id'] => $eInvoice]);
		\selling\InvoiceLib::fillPaymentStatusShown($cInvoice);

		$this->assertEquals([NULL, NULL, NULL], [$eInvoice['paymentStatusShown'], $eInvoice['settledShown'], $eInvoice['owedShown']], 'une facture hors abonnement dit son état');

		$cSale = \selling\SaleLib::getByIds([$eSale['id']]);
		\selling\SaleLib::fillPaymentStatusShown($cSale);

		$this->assertEquals(NULL, $cSale->first()['paymentStatusShown'], 'sa vente aussi');

		[, $htmlInvoice] = $this->renderView('selling/invoice', '/facture/{id}', ['id' => (string)$eInvoice['id']]);

		$this->assertTrue(str_contains($htmlInvoice, 'invoice:updatePayment?id='.$eInvoice['id']), 'et ouvre son panneau de règlement');
		$this->assertEquals([s("À régler") => 12.0], $this->readInvoiceAmounts($htmlInvoice), 'sa page réclame son prix, sur une seule rangée');
		$this->assertEquals([12.0, 12.0], $this->readPanelAmounts($this->renderPanel('selling/invoice', 'updatePayment', ['id' => (string)$eInvoice['id']])), 'son panneau aussi');

	}

	/**
	 * La recherche des factures par état : la facture de l'avoir déduit sort sous Déduit, ni sous Remboursé ni sous
	 * À rembourser.
	 */
	public function testSearchDeducted(): void {

		[, , $eInvoice, $eInvoiceCredit] = $this->createCanceled(done: 2);

		$this->assertEquals([$eInvoiceCredit['id']], $this->searchInvoiceIds($eInvoiceCredit, \selling\SaleLib::SEARCH_DEDUCTED), 'Déduit retient la facture de l\'avoir déduit');
		$this->assertEquals([], $this->searchInvoiceIds($eInvoiceCredit, \selling\SaleLib::SEARCH_REFUNDED), 'Remboursé l\'écarte');
		$this->assertEquals([], $this->searchInvoiceIds($eInvoiceCredit, \selling\SaleLib::SEARCH_TO_REFUND), 'À rembourser aussi');

		$this->assertEquals([], $this->searchInvoiceIds($eInvoice, \selling\SaleLib::SEARCH_DEDUCTED), 'Déduit ne retient pas la finale');

	}

	/**
	 * La règle de la finale couverte, écrite en SQL (`PaymentLib::applyFinalsNotCovered()`, `applyFinalsSettled()`) et en
	 * PHP (`PaymentLib::getFinalsCovered()`, `\selling\InvoiceLib::getSettled()`), rend la même chose sur chaque décor, et ce
	 * qui reste à encaisser (`\selling\InvoiceLib::applyAwaitingPayment()`) est l'attente de la facture sans la finale
	 * couverte (`isAwaitingPayment()`). Chaque décor dit aussi ce qu'il attend, pour que les deux écritures ne puissent pas
	 * se tromper ensemble.
	 */
	public function testSqlMatchesPhp(): void {

		[, , $eInvoiceSettled] = $this->createCanceled(done: 2);
		$this->assertFinalRule($eInvoiceSettled, covered: TRUE, settled: TRUE, name: 'soldée', overpaid: FALSE);

		[, , $eInvoiceOverpaid] = $this->createCanceled(done: 1);
		$this->assertFinalRule($eInvoiceOverpaid, covered: TRUE, settled: FALSE, name: 'à trop-perçu', overpaid: TRUE);

		[, , $eInvoiceOwing] = $this->createCanceled(done: 3);
		$this->assertFinalRule($eInvoiceOwing, covered: FALSE, settled: FALSE, name: 'qui doit encore', overpaid: FALSE, deducted: TRUE);

		$eInvoiceOrdinary = $this->createOrdinaryInvoice();
		$this->assertFinalRule($eInvoiceOrdinary, covered: FALSE, settled: FALSE, name: 'hors abonnement', overpaid: FALSE);

		// Réglée en entier sans livraison annulée : aucun avoir ne ramène le dû sous le prix
		$ePassPaid = $this->subscribe($this->createCountOffer(), ['startAt' => NULL] + $this->getPaid(\Clock::date()));
		$eSalePaid = \selling\SaleLib::getById($ePassPaid['sale']['id']);

		if($this->assertDecorPresent($eSalePaid['invoice']->notEmpty(), 'la souscription réglée en une fois est facturée') === FALSE) {
			return;
		}

		$this->assertFinalRule($eSalePaid['invoice'], covered: FALSE, settled: FALSE, name: 'réglée en argent, sans avoir', overpaid: FALSE);

		// La finale soldée dont 3 € sont rendus sur l'avoir : le réglé net tombe à 7 € sous les 10 € dus
		[, $eSaleRefundedPart, $eInvoiceRefundedPart] = $this->createCanceled(done: 2);
		$this->insertPaid($this->getCreditNote($eSaleRefundedPart), -3.0);

		$this->assertFinalRule($eInvoiceRefundedPart, covered: FALSE, settled: FALSE, name: 'remboursement noté sur l\'avoir d\'une finale soldée', overpaid: FALSE, deducted: TRUE);

		// Les 17 € restants de l'avoir rendus aussi, il n'y déduit plus rien
		$this->insertPaid($this->getCreditNote($eSaleRefundedPart), -17.0);

		$this->assertFinalRule($eInvoiceRefundedPart, covered: FALSE, settled: FALSE, name: 'avoir rendu en entier au client', overpaid: FALSE, deducted: FALSE);

		// Réglée en entier à la souscription, deux livraisons faites : l'avoir de 20 € laisse 20 € à rendre. Un
		// remboursement de 25 € noté sur l'avoir n'en compte que 20, son montant : le réglé net égale le dû
		[$ePassRefunded, $eSaleRefunded, $eInvoiceRefunded] = $this->createCanceledPaidInFull(done: 2);
		$eSaleCreditRefunded = $this->getCreditNote($eSaleRefunded);

		$this->assertFinalRule($eInvoiceRefunded, covered: TRUE, settled: FALSE, name: 'réglée en entier, avant le remboursement', overpaid: TRUE);

		$this->insertPaid($eSaleCreditRefunded, -25.0);

		if($this->assertDecorPresent([10.0, 10.0] === [PaymentLib::getDue($ePassRefunded, $eSaleRefunded), PaymentLib::getPaid($eSaleRefunded)], 'le remboursement au-delà de l\'avoir ne compte que son montant') === FALSE) {
			return;
		}

		$this->assertFinalRule($eInvoiceRefunded, covered: TRUE, settled: FALSE, name: 'remboursement noté au-delà de l\'avoir', overpaid: FALSE);

		// Un règlement d'une autre structure ne compte ni sur la souscription ni sur son avoir, comme dans `getPaid()`
		$eStructureOther = new \structure\Structure(['id' => \structure\FixtureLib::F2]);

		$this->insertPaid($eSaleRefunded, -40.0, $eStructureOther);

		[, $eSaleSettled, $eInvoiceSettledOther] = $this->createCanceled(done: 2);
		$this->insertPaid($this->getCreditNote($eSaleSettled), -5.0, $eStructureOther);

		if($this->assertDecorPresent([10.0, 10.0] === [PaymentLib::getPaid($eSaleRefunded), PaymentLib::getPaid($eSaleSettled)], 'les règlements d\'une autre structure ne comptent pas') === FALSE) {
			return;
		}

		$this->assertFinalRule($eInvoiceRefunded, covered: TRUE, settled: FALSE, name: 'règlement de la souscription par une autre structure', overpaid: FALSE);
		$this->assertFinalRule($eInvoiceSettledOther, covered: TRUE, settled: TRUE, name: 'remboursement de l\'avoir par une autre structure', overpaid: FALSE);

		// L'avoir annulé ne retranche plus rien du dû : la finale attend de nouveau ses 20 €
		[, $eSaleCanceled, $eInvoiceCanceled] = $this->createCanceled(done: 2);

		// Écrit sans build() : aucun geste du produit n'annule l'avoir d'une résiliation, la règle le lit pourtant
		\selling\Sale::model()->update($this->getCreditNote($eSaleCanceled), ['preparationStatus' => \selling\Sale::CANCELED]);

		$this->assertFinalRule($eInvoiceCanceled, covered: FALSE, settled: FALSE, name: 'avoir annulé', overpaid: FALSE);

		// La finale soldée regroupée avec une autre vente sur la même facture : la facture attend aussi cette vente
		[, $eSaleGrouped, $eInvoiceGrouped] = $this->createCanceled(done: 2);
		$this->groupSale($eInvoiceGrouped);

		$this->assertFinalRule(\selling\InvoiceLib::getById($eInvoiceGrouped['id']), covered: FALSE, settled: FALSE, name: 'facture qui porte une autre vente', overpaid: FALSE);

		// L'avoir posé sur un autre abonnement que la souscription : `getDue()` ne le compte pas (`wherePass()`), et le SQL
		// non plus. La liste le compte, sans lire son abonnement. `\pass\PassLib::refund()` ne crée jamais ce cas
		[, $eSaleOther, $eInvoiceOther] = $this->createCanceled(done: 2);
		$ePassOther = $this->subscribe($this->createCountOffer(), ['startAt' => NULL]);

		// Écrit sans build() : aucun geste ne change l'abonnement d'un avoir
		\selling\Sale::model()->update($this->getCreditNote($eSaleOther), ['pass' => $ePassOther]);

		$this->assertFinalRule($eInvoiceOther, covered: FALSE, settled: NULL, name: 'avoir d\'un autre abonnement', isListed: FALSE);

	}

	/**
	 * Échue et sans règlement sur elle, la finale soldée attendrait en base sa 1re relance. Elle n'entre ni dans les tuiles
	 * des relances (`getFigures()`), ni dans leur file (`getForReminder()`), et le geste de la tuile ne la relance pas.
	 * Réglée en partie, elle n'entre pas non plus parmi les échues qu'aucune relance ne prend (`applyUnreminded()`). Sa
	 * couverture retirée, elle attend sa relance : c'est elle seule qui l'en écartait. La finale à trop-perçu, à l'état
	 * `NULL`, sort des files de même.
	 */
	public function testReminderSkipsCovered(): void {

		[$ePass, $eSale, $eInvoice] = $this->createCanceled(done: 2);
		$this->setDue($eInvoice);

		$eStructure = \structure\StructureLib::getById($eInvoice['structure']['id']);
		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

		if($this->assertDecorPresent($this->isDueInBase($eInvoice), 'en base, la finale soldée attend sa 1re relance') === FALSE) {
			return;
		}

		$figures = \selling\InvoiceLib::getFigures($eStructure);

		$this->assertFalse($this->inReminder($eStructure, $eInvoice), 'la file de la 1re relance ne la retient pas');

		$fw = new \FailWatch();

		$this->assertTrue(\selling\InvoiceLib::reminderCollection($eStructure, new \Collection([$eInvoice['id'] => $eInvoice]), \selling\Invoice::REMINDER_FIRST)->empty(), 'le geste de la tuile ne la relance pas');
		$this->assertTrue($fw->has('Invoice::noReminderFirst'), 'et dit qu\'aucune facture n\'attend la relance');

		// Réglée en partie, elle n'est dans aucune file et reste à encaisser en base
		// Écrit sans build() : l'état d'une facture ne s'écrit que par le recalcul de ses règlements
		\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => \selling\Invoice::PARTIAL_PAID]);

		$this->assertFalse($this->inUnreminded($eStructure, $eInvoice), 'réglée en partie, les échues sans relance ne la retiennent pas');

		// Témoin : l'avoir annulé, la finale ne l'est plus et reprend sa place
		// Écrit sans build() : aucun geste du produit n'annule l'avoir d'une résiliation
		\selling\Sale::model()->update($this->getCreditNote($eSale), ['preparationStatus' => \selling\Sale::CANCELED]);

		$this->assertTrue($this->inReminder($eStructure, $eInvoice), 'témoin : sans sa couverture, réglée en partie, elle attend sa 1re relance');

		// Écrit sans build() : l'état d'une facture ne s'écrit que par le recalcul de ses règlements
		\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => NULL]);

		$this->assertTrue($this->inReminder($eStructure, $eInvoice), 'témoin : sans sa couverture, elle attend sa 1re relance');
		$this->assertEquals($figures[\selling\Invoice::REMINDER_FIRST] + 1, \selling\InvoiceLib::getFigures($eStructure)[\selling\Invoice::REMINDER_FIRST], 'témoin : la tuile de la 1re relance la compte alors');

		// La finale à trop-perçu, sans règlement sur elle
		[, , $eInvoiceOverpaid] = $this->createCanceled(done: 1);
		$this->setDue($eInvoiceOverpaid);
		$eInvoiceOverpaid = \selling\InvoiceLib::getById($eInvoiceOverpaid['id']);

		if($this->assertDecorPresent($this->isDueInBase($eInvoiceOverpaid), 'en base, la finale à trop-perçu attend sa 1re relance') === FALSE) {
			return;
		}

		$this->assertFalse($this->inReminder($eStructure, $eInvoiceOverpaid), 'la finale à trop-perçu n\'est pas dans la file');

	}

	/**
	 * La relance d'une seule facture refuse la finale couverte, sans rien envoyer : `\selling\InvoiceLib::reminder()` à
	 * l'écran, et la route `invoice/{id}/remind` de l'API, qui rend 412 `accept_reminder` comme pour une facture qui
	 * n'attend pas de relance.
	 */
	public function testSingleReminderRefused(): void {

		[, , $eInvoice] = $this->createCanceled(done: 2);
		$this->setDue($eInvoice);
		$this->setContent($eInvoice);

		$eStructure = \structure\StructureLib::getById($eInvoice['structure']['id']);
		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

		if($this->assertDecorPresent($this->isDueInBase($eInvoice), 'en base, la facture attend sa 1re relance') === FALSE) {
			return;
		}

		$fw = new \FailWatch();

		\selling\InvoiceLib::reminder($eStructure, $eInvoice);

		$this->assertTrue($fw->has('Invoice::reminderCovered'), 'la relance est refusée, la finale est couverte');
		$this->assertEquals(NULL, \selling\InvoiceLib::getById($eInvoice['id'])['remindedAt'], 'aucune relance n\'est datée');

		$response = $this->callApi('PATCH', 'invoice/{id}/remind', get: ['id' => $eInvoice['id']]);

		$this->assertEquals([412, ['accept_reminder']], [$response['status'], array_column($response['body'], 'code')], 'l\'API la refuse : '.json_encode($response['body']));
		$this->assertEquals(NULL, \selling\InvoiceLib::getById($eInvoice['id'])['remindedAt'], 'et ne la date pas');

	}

	/**
	 * Échue et sans règlement sur elle, la finale qui doit encore 5 €, 15 € déduits par l'avoir, attend sa 1re relance comme
	 * une facture hors abonnement : elle est dans la file, sa fiche la propose et l'envoi groupé la retient. Elle réclame 5 €,
	 * pas les 30 € du PDF, et les 20 € qu'elle doit de nouveau une fois l'avoir rendu en entier au client.
	 */
	public function testReminderTakesDeducted(): void {

		[, $eSale, $eInvoice] = $this->createCanceled(done: 3);
		$this->setDue($eInvoice);

		$eInvoiceOrdinary = $this->createOrdinaryInvoice();
		$this->setDue($eInvoiceOrdinary);

		// Sans adresse, une facture retenue s'arrête à `noCustomerEmail`, après le tri et avant tout envoi. Écrit sans
		// build() : le test ne lit du client que cette adresse absente
		\selling\Customer::model()->update($this->getCustomer(), ['email' => NULL, 'invoiceEmail' => NULL]);

		$eStructure = \structure\StructureLib::getById($eInvoice['structure']['id']);

		$this->assertEquals([TRUE, FALSE], [$this->inReminder($eStructure, $eInvoice), $this->inUnreminded($eStructure, $eInvoice)], 'déduite en partie, elle est dans la file de la 1re relance');
		$this->assertEquals([TRUE, FALSE], [$this->inReminder($eStructure, $eInvoiceOrdinary), $this->inUnreminded($eStructure, $eInvoiceOrdinary)], 'comme la facture hors abonnement');
		$this->assertTrue($this->hasReminderButton($eInvoice), 'sa fiche propose de la relancer');
		$this->assertEquals(5.0, $this->getLateAmount($eInvoice), 'elle réclame ce que l\'acompte et l\'avoir lui laissent');

		$this->assertEquals([[$eInvoice['id'], $eInvoiceOrdinary['id']], ['Pdf::noCustomerEmail', 'Pdf::noCustomerEmail']], $this->remindFirst($eStructure, [$eInvoice, $eInvoiceOrdinary]), 'l\'envoi groupé retient les deux');

		$this->insertPaid($this->getCreditNote($eSale), -15.0);

		$this->assertTrue($this->inReminder($eStructure, $eInvoice), 'l\'avoir rendu au client, elle attend toujours sa 1re relance');
		$this->assertEquals(20.0, $this->getLateAmount($eInvoice), 'et réclame aussi ce qui lui a été rendu');

	}

	/**
	 * La finale dont un avoir déduit une part et une facture hors abonnement de 12 €, chacune relancée une fois il y a plus
	 * longtemps que le délai de la 2e relance. Les deux sont dans la file de cette relance, dans sa tuile et dans la
	 * recherche que la tuile ouvre, et la finale y compte pour les 5 € qu'elle doit.
	 */
	public function testSecondReminderTakesDeducted(): void {

		[, , $eInvoice] = $this->createCanceled(done: 3);
		$eInvoiceOrdinary = $this->createOrdinaryInvoice();

		$ids = [$eInvoice['id'], $eInvoiceOrdinary['id']];

		$eStructure = \structure\StructureLib::getById($eInvoice['structure']['id']);
		$daysInitial = $eStructure->conf(\selling\Configuration::class)['invoiceSecondReminderDays'];

		try {

			\selling\ConfigurationLib::updateProperty($eStructure, 'invoiceSecondReminderDays', 7);

			$before = \selling\InvoiceLib::getFigures($eStructure);

			foreach([$eInvoice, $eInvoiceOrdinary] as $eInvoiceReminded) {
				$this->setDue($eInvoiceReminded, 20);
				$this->setReminded($eInvoiceReminded, 8);
			}

			$queue = \selling\InvoiceLib::getForReminder($eStructure, \selling\Invoice::REMINDER_SECOND)->getIds();

			$this->assertEquals([TRUE, TRUE], array_map(fn(int $id) => in_array($id, $queue, TRUE), $ids), 'la file : la finale déduite, puis la facture hors abonnement');

			$figures = \selling\InvoiceLib::getFigures($eStructure);

			$this->assertEquals(
				[2, 17.0],
				[
					$figures[\selling\Invoice::REMINDER_SECOND] - $before[\selling\Invoice::REMINDER_SECOND],
					round($figures[\selling\Invoice::REMINDER_SECOND.'Due'] - $before[\selling\Invoice::REMINDER_SECOND.'Due'], 2)
				],
				'la tuile : deux factures de plus, 5 € et 12 €'
			);

			[$cInvoiceFound] = \selling\InvoiceLib::getByStructure($eStructure, search: new \Search([
				'ids' => implode(',', $ids),
				'reminder' => \selling\Invoice::REMINDER_SECOND,
			]));

			$idsFound = $cInvoiceFound->getIds();
			sort($idsFound);

			$this->assertEquals($ids, $idsFound, 'la recherche que la tuile ouvre');

		} finally {
			// Le `rollBack()` de fin de test ne touche que la base : le réglage resterait en mémoire pour les suivants
			\selling\ConfigurationLib::updateProperty($eStructure, 'invoiceSecondReminderDays', $daysInitial);
		}

	}

	/**
	 * Ce qui reste à encaisser ne compte pas la finale couverte : la tuile « Attente de règlement » et son reste dû
	 * (`getFigures()`), et la recherche `?awaiting`, que lit aussi le bloc des impayés de l'accueil. Ils comptent la finale
	 * qui doit encore.
	 */
	public function testAwaitingSkipsCovered(): void {

		$eStructure = \structure\StructureLib::getById($this->eStructure['id']);

		$figures = \selling\InvoiceLib::getFigures($eStructure);

		[, , $eInvoiceSettled] = $this->createCanceled(done: 2);
		[, , $eInvoiceOverpaid] = $this->createCanceled(done: 1);

		$this->assertEquals([$figures['awaiting'], $figures['due']], [\selling\InvoiceLib::getFigures($eStructure)['awaiting'], \selling\InvoiceLib::getFigures($eStructure)['due']], 'la finale soldée et la finale à trop-perçu ne comptent pas');
		$this->assertEquals([], $this->searchAwaitingIds($eInvoiceSettled), 'la recherche des factures en attente écarte la soldée');
		$this->assertEquals([], $this->searchAwaitingIds($eInvoiceOverpaid), 'et celle à trop-perçu');

		[, , $eInvoiceOwing] = $this->createCanceled(done: 3);

		$this->assertEquals([$figures['awaiting'] + 1, round($figures['due'] + 5.0, 2)], [\selling\InvoiceLib::getFigures($eStructure)['awaiting'], round(\selling\InvoiceLib::getFigures($eStructure)['due'], 2)], 'la finale qui doit encore compte, pour les 5 € que l\'acompte et l\'avoir lui laissent');
		$this->assertEquals([$eInvoiceOwing['id']], $this->searchAwaitingIds($eInvoiceOwing), 'et la recherche la retient');

	}

	/**
	 * Les échues sans relance retiennent dans une même requête la facture hors abonnement réglée en partie et la finale déjà
	 * relancée, que le délai vide de la 2e relance ne rend à aucune file. La finale dont un avoir déduit une part, réglée en
	 * partie ou non, attend sa relance comme la facture hors abonnement sans règlement, et la finale couverte n'attend rien.
	 */
	public function testUnremindedTakesBothKinds(): void {

		[, , $eInvoiceDeducted] = $this->createCanceled(done: 3);
		[, , $eInvoiceBoth] = $this->createCanceled(done: 3);
		[, , $eInvoiceReminded] = $this->createCanceled(done: 3);
		[, , $eInvoiceCovered] = $this->createCanceled(done: 2);
		$eInvoicePartial = $this->createOrdinaryInvoice();
		$eInvoicePending = $this->createOrdinaryInvoice();

		$ids = [];

		foreach([$eInvoiceDeducted, $eInvoiceBoth, $eInvoiceReminded, $eInvoiceCovered, $eInvoicePartial, $eInvoicePending] as $eInvoice) {
			$this->setDue($eInvoice, 3);
			$ids[] = $eInvoice['id'];
		}

		$this->setReminded($eInvoiceReminded, 1);

		// Écrit sans build() : l'état d'une facture ne s'écrit que par le recalcul de ses règlements
		foreach([$eInvoiceBoth, $eInvoiceCovered, $eInvoicePartial] as $eInvoice) {
			\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => \selling\Invoice::PARTIAL_PAID]);
		}

		$eStructure = \structure\StructureLib::getById($eInvoiceDeducted['structure']['id']);
		$eConfiguration = $eStructure->conf(\selling\Configuration::class);
		$daysInitial = $eConfiguration['invoiceSecondReminderDays'];

		try {

			\selling\ConfigurationLib::updateProperty($eStructure, 'invoiceSecondReminderDays', NULL);

			$cInvoicePass = \selling\InvoiceLib::getPassAwaiting($eStructure);

			$read = function(\Closure $apply) use($ids): array {

				$mInvoice = \selling\Invoice::model()
					->select('id')
					->whereId('IN', $ids)
					->sort(['id' => SORT_ASC]);

				$apply($mInvoice);

				return array_values($mInvoice->getCollection()->getIds());

			};

			$this->assertEquals(
				[$eInvoiceReminded['id'], $eInvoicePartial['id']],
				$read(fn(\selling\InvoiceModel $mInvoice) => \selling\InvoiceLib::applyUnreminded($mInvoice, $eConfiguration, $cInvoicePass)),
				'sans relance à faire : la finale relancée, puis la facture hors abonnement réglée en partie'
			);

			$this->assertEquals(
				[$eInvoiceDeducted['id'], $eInvoiceBoth['id'], $eInvoicePending['id']],
				$read(fn(\selling\InvoiceModel $mInvoice) => \selling\InvoiceLib::applyReminder($mInvoice, $eConfiguration, $cInvoicePass)),
				'à relancer : la finale déduite, déduite et réglée en partie, puis la facture hors abonnement sans règlement'
			);

		} finally {
			// Même raison qu'à `testSecondReminderTakesDeducted()`
			\selling\ConfigurationLib::updateProperty($eStructure, 'invoiceSecondReminderDays', $daysInitial);
		}

	}

	/**
	 * Les tuiles de la liste et le bloc de l'accueil comptent la finale échue pour ce que sa page réclame : 5 € une fois
	 * 10 € réglés et 15 € déduits par l'avoir, 15 € sans rien de réglé, et les 20 € de son net quand les 15 € de l'avoir
	 * sont rendus au client. La facture de l'avoir, émise et échue elle aussi, au montant négatif, n'y entre pas : ses 15 €
	 * seraient déduits deux fois. La finale attend sa 1re relance, qui réclame ce reste. La notification de l'échéance
	 * annonce le même, et ne s'envoie pas pour l'avoir.
	 */
	public function testTotalsReadThePage(): void {

		// La fiche se lit sous le producteur, que les appels à l'API des autres méthodes laissent connecté autrement
		$eUserAuthor = \user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get();

		foreach([
			'acompte et avoir' => [fn() => $this->createCanceled(done: 3), 0.0, 5.0, s("À régler")],
			'avoir seul' => [fn() => $this->cancel($this->subscribe($this->createCountOffer(), ['startAt' => NULL]), 3), 0.0, 15.0, s("À régler")],
			'avoir rendu au client' => [fn() => $this->createCanceled(done: 3), -15.0, 20.0, s("Net à payer")],
		] as $case => [$create, $refund, $remaining, $label]) {

			$before = $this->readInvoiceTotals();

			[, $eSale, $eInvoice, $eInvoiceCredit] = $create();

			if($this->assertDecorPresent([30.0, -15.0] === [$eInvoice['priceIncludingVat'], $eInvoiceCredit['priceIncludingVat']], $case.' : la finale de 30 € et son avoir de 15 € ont chacun leur facture') === FALSE) {
				continue;
			}

			$this->setDue($eInvoice);
			$this->setDue($eInvoiceCredit);

			if($refund < 0.0) {
				$this->insertPaid($this->getCreditNote($eSale), $refund);
			}

			$counted = [1, $remaining];

			$this->assertEquals([
				'tuile en attente' => $counted,
				'tuile 1re relance' => $counted,
				'accueil' => $counted,
				'accueil 1re relance' => $counted,
				'accueil sans relance' => [0, 0.0],
			], $this->readInvoiceTotals($before), $case.' : la finale seule, pour son reste');
			$this->assertEquals($remaining, $this->getLateAmount($eInvoice), $case.' : celui que sa relance réclame');

			[, $html] = $this->runAs($eUserAuthor, fn() => $this->renderView('selling/invoice', '/facture/{id}', ['id' => (string)$eInvoice['id']]));

			$this->assertEquals($remaining, $this->readInvoiceAmounts($html)[$label] ?? NULL, $case.' : celui que sa page réclame');
			$this->assertEquals([$remaining, NULL], [$this->readInvoiceNotified($eInvoice), $this->readInvoiceNotified($eInvoiceCredit)], $case.' : celui qu\'annonce la notification de son échéance, et rien pour son avoir');

		}

	}

	/**
	 * La recherche des factures par état : Non payé et Payé partiellement ne retiennent plus la finale soldée, que Soldée
	 * retient seule. La finale à trop-perçu n'est sous aucun des trois (`testSearchOverpaid()`).
	 */
	public function testSearchSettled(): void {

		[, , $eInvoice] = $this->createCanceled(done: 2);

		$this->assertEquals([], $this->searchInvoiceIds($eInvoice, \selling\Invoice::NOT_PAID), 'Non payé ne retient plus la finale soldée');
		$this->assertEquals([$eInvoice['id']], $this->searchInvoiceIds($eInvoice, \selling\SaleLib::SEARCH_SETTLED), 'Soldée la retient');

		// Écrit sans build() : l'état d'une facture ne s'écrit que par le recalcul de ses règlements
		\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => \selling\Invoice::PARTIAL_PAID]);

		$this->assertEquals([], $this->searchInvoiceIds($eInvoice, \selling\Invoice::PARTIAL_PAID), 'Payé partiellement ne la retient plus');
		$this->assertEquals([$eInvoice['id']], $this->searchInvoiceIds($eInvoice, \selling\SaleLib::SEARCH_SETTLED), 'Soldée la retient sous cet état aussi');

		[, , $eInvoiceOverpaid] = $this->createCanceled(done: 1);

		foreach([\selling\Invoice::NOT_PAID, \selling\Invoice::PARTIAL_PAID, \selling\SaleLib::SEARCH_SETTLED] as $paymentStatus) {
			$this->assertEquals([], $this->searchInvoiceIds($eInvoiceOverpaid, $paymentStatus), $paymentStatus.' ne retient pas la finale à trop-perçu');
		}

		[, , $eInvoiceOwing] = $this->createCanceled(done: 3);

		$this->assertEquals([$eInvoiceOwing['id']], $this->searchInvoiceIds($eInvoiceOwing, \selling\Invoice::NOT_PAID), 'Non payé retient la finale qui doit encore');
		$this->assertEquals([], $this->searchInvoiceIds($eInvoiceOwing, \selling\SaleLib::SEARCH_SETTLED), 'Soldée ne la retient pas');

	}

	/**
	 * « Soldée le » date le jour où la finale l'est devenue, le plus tardif du dernier règlement de la finale et de la
	 * facture de l'avoir. Tant que la facture de l'avoir attend son numéro, la finale soldée n'a pas de date.
	 */
	public function testSettledAt(): void {

		[, $eSale, $eInvoice, $eInvoiceCredit] = $this->createCanceled(done: 2);

		// Écrit sans build() : la date de facture et celle du dernier règlement ne s'écrivent que par la génération et le
		// recalcul, que le décor ne joue pas à ces jours-là
		\selling\Invoice::model()->update($eInvoice, ['paidAt' => '2026-11-02']);
		\selling\Invoice::model()->update($eInvoiceCredit, ['date' => '2026-11-05']);

		$this->assertEquals('2026-11-05', $this->getSettledAt($eSale), 'l\'avoir arrivé après le dernier règlement date la finale soldée');

		// Écrit sans build() : même raison
		\selling\Invoice::model()->update($eInvoiceCredit, ['date' => '2026-10-30']);

		$this->assertEquals('2026-11-02', $this->getSettledAt($eSale), 'le règlement arrivé après l\'avoir la date');

		// Écrit sans build() : même raison
		\selling\Invoice::model()->update($eInvoiceCredit, ['number' => NULL]);

		$this->assertEquals(NULL, $this->getSettledAt($eSale), 'l\'avoir sans numéro ne la date pas');

	}

	/**
	 * La souscription dont les avoirs couvrent la finale au-delà de ce qu'elle doit se dit Trop-perçu dans la liste des
	 * ventes, sur la commande et dans la liste des factures, chiffré comme sur la fiche de l'abonnement
	 * (`PaymentLib::getOverpaid()`).
	 */
	public function testOverpaidFinalShown(): void {

		[$ePass, $eSale] = $this->createCanceled(done: 1);

		$overpaid = PaymentLib::getOverpaid($ePass, $eSale);

		if($this->assertDecorPresent($overpaid === 5.0, 'la fiche dit 5 € de trop-perçu') === FALSE) {
			return;
		}

		$cSale = \selling\SaleLib::getByIds([$eSale['id']]);
		\selling\SaleLib::fillPaymentStatusShown($cSale);

		$this->assertEquals([\selling\Sale::OVERPAID, $overpaid, $overpaid], [$cSale->first()['paymentStatusShown'], $cSale->first()['overpaidShown'], $cSale->first()['invoice']['overpaidShown']], 'la souscription se dit à trop-perçu du montant de la fiche, et sa facture le porte');

		// La liste des factures, que la finale soit réglée en base ou non
		foreach([NULL, \selling\Invoice::PAID] as $paymentStatus) {

			// Écrit sans build() : l'état d'une facture ne s'écrit que par le recalcul de ses règlements
			\selling\Invoice::model()->update($eSale['invoice'], ['paymentStatus' => $paymentStatus]);

			$cInvoice = new \Collection([$eSale['invoice']['id'] => \selling\InvoiceLib::getById($eSale['invoice']['id'])]);
			\selling\InvoiceLib::fillPaymentStatusShown($cInvoice);

			$this->assertEquals([\selling\Sale::OVERPAID, $overpaid, NULL], [$cInvoice->first()['paymentStatusShown'], $cInvoice->first()['overpaidShown'], $cInvoice->first()['settledShown']], 'la facture se dit à trop-perçu du montant de la fiche, à l\'état '.($paymentStatus ?? 'vide').' en base');

		}

	}

	/**
	 * L'échéance réglée est restée sur la vente : la finale à trop-perçu ne porte aucun règlement et n'en attend aucun. Ni
	 * sa page ni la liste des factures ne proposent d'en choisir un, quand le panneau réclamerait 20 € à un client à qui
	 * 5 € reviennent. Sous le trop-perçu, elles nomment l'avoir et ce qu'il déduit, moins ce qu'il a déjà rendu : le
	 * montant, le déjà réglé et ce déduit rendent le trop-perçu.
	 */
	public function testOverpaidFinalWithoutPayment(): void {

		[, $eSale, $eInvoice, $eInvoiceCredit] = $this->createCanceled(done: 1);

		if($this->assertDecorPresent(\payment\Payment::model()->whereInvoice($eInvoice)->count() === 0, 'la finale à trop-perçu ne porte aucun règlement') === FALSE) {
			return;
		}

		$number = '<span class="util-unit-breakable">'.encode($eInvoiceCredit['number']).'</span>';

		// 30 - 10 - 25 = -5
		$this->assertOverpaidShown($eInvoice, FALSE, [s("Montant") => 30.0, s("Déjà réglé") => 10.0], 5.0, s("{deducted} déduits par l'avoir {creditNotes}", ['deducted' => \util\TextUi::money(25.0), 'creditNotes' => $number]), 'sans règlement');

		// 2 € rendus sur l'avoir : il n'en déduit plus que 23, et 3 € restent à rendre. 30 - 10 - 23 = -3
		$this->insertPaid($this->getCreditNote($eSale), -2.0);

		$this->assertOverpaidShown($eInvoice, FALSE, [s("Montant") => 30.0, s("Déjà réglé") => 10.0], 3.0, s("{deducted} déduits par l'avoir {creditNotes}", ['deducted' => \util\TextUi::money(23.0), 'creditNotes' => $number]), 'sans règlement, 2 € rendus');

	}

	/**
	 * Réglée en entier à la souscription, la finale à trop-perçu porte son règlement : sa page et la liste ouvrent encore
	 * le panneau qui le corrige, et disent sous le trop-perçu ce que l'avoir déduit. L'avoir entièrement rendu au client
	 * quand il a réglé 4 € au-delà du prix, plus rien n'est déduit, et la ligne ne se dit plus.
	 */
	public function testOverpaidFinalWithPayment(): void {

		[, $eSale, $eInvoice, $eInvoiceCredit] = $this->createCanceledPaidInFull(done: 1);

		if($this->assertDecorPresent(\payment\Payment::model()->whereInvoice($eInvoice)->count() === 1, 'la finale à trop-perçu porte le règlement de la souscription') === FALSE) {
			return;
		}

		// 30 - 30 - 25 = -25
		$this->assertOverpaidShown($eInvoice, TRUE, [s("Payée") => 30.0], 25.0, s("{deducted} déduits par l'avoir {creditNotes}", ['deducted' => \util\TextUi::money(25.0), 'creditNotes' => '<span class="util-unit-breakable">'.encode($eInvoiceCredit['number']).'</span>']), 'réglée en entier');

		$this->insertPaid($eSale, 4.0);
		$this->insertPaid($this->getCreditNote($eSale), -25.0);

		$this->assertOverpaidShown($eInvoice, TRUE, [s("Payée") => 30.0], 4.0, NULL, 'réglée au-delà du prix, l\'avoir rendu en entier');

	}

	/**
	 * Deux avoirs déduits : chaque numéro passe à la ligne d'un seul tenant, le premier avec sa virgule, et la phrase ne se
	 * coupe qu'entre eux. Attrape une ligne qui finit sur « FA- » quand la suivante commence par « 2026-605 ».
	 */
	public function testCreditNoteNumbersUnbroken(): void {

		foreach($this->getDetails(['FA-2026-604', 'FA-2026-605']) as $case => $detail) {

			$document = self::parseRendered($detail);
			$numbers = [];

			foreach($document->querySelectorAll('.util-unit-breakable') as $number) {
				$numbers[] = $number->textContent;
			}

			$this->assertEquals(['FA-2026-604,', 'FA-2026-605'], $numbers, $case.' : chaque numéro d\'un seul tenant');
			$this->assertTrue(str_ends_with($document->body->textContent, ' déduits par les avoirs FA-2026-604, FA-2026-605'), $case.' : une espace entre les deux');

		}

	}

	/** Un numéro s'écrit tel quel, balise et esperluette comprises : la phrase ne se fie pas à ce qu'un préfixe accepte. */
	public function testCreditNoteNumbersEncoded(): void {

		foreach($this->getDetails(['<b>FA</b>-1', 'FA&amp;-2']) as $case => $detail) {
			$this->assertTrue(str_ends_with(self::parseRendered($detail)->body->textContent, ' déduits par les avoirs <b>FA</b>-1, FA&amp;-2'), $case.' : les numéros échappés');
		}

	}

	/**
	 * Échue et sans règlement sur elle, la finale à trop-perçu attendrait en base sa 1re relance. Sa fiche ne propose pas
	 * de la relancer, comme pour une finale soldée : rien n'y reste à encaisser. Sa couverture retirée, la fiche le
	 * propose de nouveau.
	 */
	public function testOverpaidFinalNotReminded(): void {

		[, $eSale, $eInvoice] = $this->createCanceled(done: 1);
		$this->setDue($eInvoice);

		if($this->assertDecorPresent($this->isDueInBase(\selling\InvoiceLib::getById($eInvoice['id'])), 'en base, la finale à trop-perçu attend sa 1re relance') === FALSE) {
			return;
		}

		$this->assertFalse($this->hasReminderButton($eInvoice), 'sa fiche ne propose pas de la relancer');

		// Témoin : l'avoir annulé, la finale n'est plus couverte
		// Écrit sans build() : aucun geste du produit n'annule l'avoir d'une résiliation
		\selling\Sale::model()->update($this->getCreditNote($eSale), ['preparationStatus' => \selling\Sale::CANCELED]);

		$this->assertTrue($this->hasReminderButton($eInvoice), 'témoin : sans sa couverture, sa fiche propose la relance');

	}

	/**
	 * La recherche des factures par état : Trop-perçu retient la finale à trop-perçu quel que soit l'état de ses
	 * règlements en base, Payé ne la retient plus, et une finale qui ne sera pas payée n'est pas à trop-perçu.
	 */
	public function testSearchOverpaid(): void {

		[, , $eInvoice] = $this->createCanceled(done: 1);

		$this->assertEquals([$eInvoice['id']], $this->searchInvoiceIds($eInvoice, \selling\Invoice::OVERPAID), 'Trop-perçu retient la finale à trop-perçu');

		// Écrit sans build() : l'état d'une facture ne s'écrit que par le recalcul de ses règlements
		\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => \selling\Invoice::PAID]);

		$this->assertEquals([$eInvoice['id']], $this->searchInvoiceIds($eInvoice, \selling\Invoice::OVERPAID), 'Trop-perçu la retient réglée en base');
		$this->assertEquals([], $this->searchInvoiceIds($eInvoice, \selling\Invoice::PAID), 'Payé ne la retient plus');

		// Écrit sans build() : même raison
		\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => \selling\Invoice::NEVER_PAID]);

		$this->assertEquals([], $this->searchInvoiceIds($eInvoice, \selling\Invoice::OVERPAID), 'Trop-perçu ne retient pas la finale qui ne sera pas payée');

		// La finale soldée n'est pas à trop-perçu
		[, , $eInvoiceSettled] = $this->createCanceled(done: 2);

		$this->assertEquals([], $this->searchInvoiceIds($eInvoiceSettled, \selling\Invoice::OVERPAID), 'Trop-perçu ne retient pas la finale soldée');

	}

	/**
	 * Une facture hors abonnement payée en trop garde l'état que ses règlements lui donnent en base, Trop-perçu, chiffré
	 * par la facture elle-même : la liste ne lui montre aucun autre état, Trop-perçu la retient et Payé ne la retient pas.
	 * Payée sans écart, elle reste sous Payé.
	 */
	public function testOrdinaryOverpaidIsUnchanged(): void {

		$eInvoice = $this->createOrdinaryInvoice();

		// Écrit sans build() : l'état d'une facture ne s'écrit que par le recalcul de ses règlements, que le décor ne joue pas
		\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => \selling\Invoice::OVERPAID]);

		$cInvoice = new \Collection([$eInvoice['id'] => \selling\InvoiceLib::getById($eInvoice['id'])]);
		\selling\InvoiceLib::fillPaymentStatusShown($cInvoice);

		$this->assertEquals([NULL, NULL, NULL], [$cInvoice->first()['paymentStatusShown'], $cInvoice->first()['overpaidShown'], $cInvoice->first()['settledShown']], 'la liste lui laisse son état et le chiffre de la facture');
		$this->assertEquals([$eInvoice['id']], $this->searchInvoiceIds($eInvoice, \selling\Invoice::OVERPAID), 'Trop-perçu la retient');
		$this->assertEquals([], $this->searchInvoiceIds($eInvoice, \selling\Invoice::PAID), 'Payé ne la retient pas');

		// Écrit sans build() : même raison
		\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => \selling\Invoice::PAID]);

		$this->assertEquals([$eInvoice['id']], $this->searchInvoiceIds($eInvoice, \selling\Invoice::PAID), 'payée sans écart, Payé la retient');
		$this->assertEquals([], $this->searchInvoiceIds($eInvoice, \selling\Invoice::OVERPAID), 'et Trop-perçu ne la retient pas');

	}

	/**
	 * La recherche des ventes par état : Trop-perçu retient la souscription dont la finale est à trop-perçu, quel que soit
	 * l'état des règlements de sa finale en base, ni Payé ni À payer ne la retiennent, et celle dont la finale ne sera pas
	 * payée n'est pas à trop-perçu. La souscription soldée ne sort ni sous À payer ni sous Trop-perçu.
	 */
	public function testSearchOverpaidSale(): void {

		[, $eSale, $eInvoice] = $this->createCanceled(done: 1);
		$ids = [$eSale['id']];

		$this->assertEquals($ids, $this->searchSaleIds($ids, \selling\Sale::OVERPAID), 'Trop-perçu retient la souscription à trop-perçu');

		// Écrit sans build() : l'état d'une facture ne s'écrit que par le recalcul de ses règlements
		\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => NULL]);

		$this->assertEquals($ids, $this->searchSaleIds($ids, \selling\Sale::OVERPAID), 'Trop-perçu la retient quand sa finale est sans état');
		$this->assertEquals([], $this->searchSaleIds($ids, \selling\SaleLib::SEARCH_TO_PAY), 'À payer ne la retient pas');

		// Écrit sans build() : même raison
		\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => \selling\Invoice::PAID]);

		$this->assertEquals($ids, $this->searchSaleIds($ids, \selling\Sale::OVERPAID), 'Trop-perçu la retient quand sa finale est réglée en base');
		$this->assertEquals([], $this->searchSaleIds($ids, \selling\Sale::PAID), 'Payé ne la retient pas');

		// Écrit sans build() : même raison
		\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => \selling\Invoice::NEVER_PAID]);

		$this->assertEquals([], $this->searchSaleIds($ids, \selling\Sale::OVERPAID), 'Trop-perçu ne retient pas la souscription dont la finale ne sera pas payée');

		[, $eSaleSettled, $eInvoiceSettled] = $this->createCanceled(done: 2);
		$idsSettled = [$eSaleSettled['id']];

		if($this->assertDecorPresent(in_array($eInvoiceSettled['paymentStatus'], [NULL, \selling\Invoice::NOT_PAID, \selling\Invoice::PARTIAL_PAID], TRUE), 'la finale soldée attend encore un règlement en base') === FALSE) {
			return;
		}

		$this->assertEquals($idsSettled, $this->searchSaleIds($idsSettled, \selling\SaleLib::SEARCH_SETTLED), 'Soldée retient la souscription soldée');
		$this->assertEquals([], $this->searchSaleIds($ids, \selling\SaleLib::SEARCH_SETTLED), 'et pas celle à trop-perçu');
		$this->assertEquals([], $this->searchSaleIds($idsSettled, \selling\SaleLib::SEARCH_TO_PAY), 'À payer ne retient pas la souscription soldée');
		$this->assertEquals([], $this->searchSaleIds($idsSettled, $eInvoiceSettled['paymentStatus'] ?? \selling\Sale::NOT_PAID), 'ni l\'état des règlements de sa finale, gardé dans une adresse');
		$this->assertEquals([], $this->searchSaleIds($idsSettled, \selling\Sale::OVERPAID), 'ni Trop-perçu');

		// Écrit sans build() : l'état d'une facture ne s'écrit que par le recalcul de ses règlements
		foreach([\selling\Invoice::PARTIAL_PAID, \selling\Invoice::FAILED] as $paymentStatus) {

			\selling\Invoice::model()->update($eInvoiceSettled, ['paymentStatus' => $paymentStatus]);

			$this->assertEquals([], $this->searchSaleIds($idsSettled, \selling\SaleLib::SEARCH_TO_PAY), 'À payer ne retient pas la souscription soldée dont la finale est '.$paymentStatus.' en base');
			$this->assertEquals([], $this->searchSaleIds($idsSettled, $paymentStatus), 'ni la valeur '.$paymentStatus.', gardée dans une adresse');
			$this->assertEquals($idsSettled, $this->searchSaleIds($idsSettled, \selling\SaleLib::SEARCH_SETTLED), 'Soldée la retient');

		}

	}

	/**
	 * La recherche de la liste des ventes propose Soldée là où le menu ouvre les abonnements : la fonctionnalité allumée,
	 * le package ouvert à la structure. Sans l'un ou l'autre, la valeur ne se propose pas.
	 */
	public function testSettledOfferedWithContracts(): void {

		$offered = function(bool $open): bool {

			$eUserAuthor = \user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get();

			$run = fn() => $this->runAs($eUserAuthor, fn() => $this->runPage('selling/index', '/ferme/{id}/ventes', 'GET', ['id' => (string)$this->eStructure['id']]));
			$data = $this->getViewData($open ? $this->runOpen($run) : $run());

			$fields = \selling\SaleUi::getSalesSearchFields($data->eStructure, $data->search, new \Collection(), $data->hasContracts);
			$field = array_find($fields, fn(array $field) => $field['name'] === 'paymentStatus');

			return array_key_exists(\selling\SaleLib::SEARCH_SETTLED, $field['values']);

		};

		$this->setContracts(TRUE);

		$this->assertTrue($offered(TRUE), 'les abonnements allumés et ouverts, Soldée se propose');
		$this->assertFalse($offered(FALSE), 'le package fermé à la structure, elle ne se propose pas');

		$this->setContracts(FALSE);

		$this->assertFalse($offered(TRUE), 'la fonctionnalité éteinte non plus');

	}

	/**
	 * Une vente hors abonnement payée en trop garde son état dans la liste des ventes et sa place dans la recherche,
	 * qu'elle soit facturée ou non : Trop-perçu la retient, Payé et À payer non. Payée sans écart, elle reste sous Payé.
	 */
	public function testOrdinaryOverpaidSaleIsUnchanged(): void {

		$eSale = $this->createSale();
		$this->createItem($eSale, unitPrice: 12.0);
		$ids = [$eSale['id']];

		// Écrit sans build() : l'état d'une vente ne s'écrit que par le recalcul de ses règlements, que le décor ne joue pas
		\selling\Sale::model()->update($eSale, ['paymentStatus' => \selling\Sale::OVERPAID]);

		$cSale = \selling\SaleLib::getByIds($ids);
		\selling\SaleLib::fillPaymentStatusShown($cSale);

		$this->assertEquals([NULL, NULL], [$cSale->first()['paymentStatusShown'], $cSale->first()['overpaidShown'] ?? NULL], 'la liste laisse son état à la vente non facturée');
		$this->assertEquals($ids, $this->searchSaleIds($ids, \selling\Sale::OVERPAID), 'Trop-perçu retient la vente non facturée');
		$this->assertEquals([], $this->searchSaleIds($ids, \selling\Sale::PAID), 'Payé ne la retient pas');
		$this->assertEquals([], $this->searchSaleIds($ids, \selling\SaleLib::SEARCH_TO_PAY), 'À payer non plus');

		$eInvoice = $this->createOrdinaryInvoice();
		$idsInvoiced = \selling\Sale::model()->whereInvoice($eInvoice)->getColumn('id');

		// Écrit sans build() : même raison, pour la facture
		\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => \selling\Invoice::OVERPAID]);

		$cSaleInvoiced = \selling\SaleLib::getByIds($idsInvoiced);
		\selling\SaleLib::fillPaymentStatusShown($cSaleInvoiced);

		$this->assertEquals(NULL, $cSaleInvoiced->first()['paymentStatusShown'], 'la liste laisse à la vente facturée l\'état de sa facture');
		$this->assertEquals($idsInvoiced, $this->searchSaleIds($idsInvoiced, \selling\Sale::OVERPAID), 'Trop-perçu retient la vente dont la facture est payée en trop');
		$this->assertEquals([], $this->searchSaleIds($idsInvoiced, \selling\Sale::PAID), 'Payé ne la retient pas');

		// Écrit sans build() : même raison
		\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => \selling\Invoice::PAID]);

		$this->assertEquals($idsInvoiced, $this->searchSaleIds($idsInvoiced, \selling\Sale::PAID), 'payée sans écart, Payé la retient');
		$this->assertEquals([], $this->searchSaleIds($idsInvoiced, \selling\Sale::OVERPAID), 'et Trop-perçu ne la retient pas');

	}

	/**
	 * Une finale couverte qui ne sera pas payée garde son état : elle ne se dit ni soldée, ni à
	 * trop-perçu. Elle reste couverte, et la liste le sait.
	 */
	public function testNeverPaidNotSettled(): void {

		[, $eSale, $eInvoice] = $this->createCanceled(done: 2);

		// Écrit sans build() : « Ne sera pas payée » s'écrit par le panneau de règlement, que le décor ne joue pas
		\selling\Invoice::model()->update($eInvoice, ['paymentStatus' => \selling\Invoice::NEVER_PAID]);

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$this->assertEquals([], PaymentLib::getFinalsSettled(new \Collection([$eSale]))['settled'], 'la finale qui ne sera pas payée n\'est pas soldée');
		$this->assertEquals([], \selling\InvoiceLib::getSettled(new \Collection([$eInvoice['id'] => \selling\InvoiceLib::getById($eInvoice['id'])])), 'ni dans la liste des factures');

		// La finale à trop-perçu qui ne sera pas payée ne se dit pas à trop-perçu non plus
		[, $eSaleOverpaid, $eInvoiceOverpaid] = $this->createCanceled(done: 1);

		// Écrit sans build() : même raison
		\selling\Invoice::model()->update($eInvoiceOverpaid, ['paymentStatus' => \selling\Invoice::NEVER_PAID]);

		$this->assertEquals(['covered' => [$eSaleOverpaid['id']], 'settled' => [], 'overpaid' => [], 'owed' => []], PaymentLib::getFinalsSettled(new \Collection([\selling\SaleLib::getById($eSaleOverpaid['id'])])), 'la finale à trop-perçu qui ne sera pas payée garde son état');

		// À payer en une fois, celle qui doit encore 15 € ne les réclame plus. Son panneau de règlement, qui permet de revenir
		// sur ce choix, propose ces 15 € et non les 30 € de la facture
		[, , $eInvoiceOwing] = $this->cancel($this->subscribe($this->createCountOffer(), ['startAt' => NULL]), 3);

		// Sa page et son panneau se lisent sous le producteur, que les appels à l'API des autres méthodes laissent connecté autrement
		$eUserAuthor = \user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get();
		$readPage = fn(): ?float => $this->readInvoiceAmounts($this->runAs($eUserAuthor, fn() => $this->renderView('selling/invoice', '/facture/{id}', ['id' => (string)$eInvoiceOwing['id']]))[1])[s("À régler")] ?? NULL;

		$this->assertEquals(15.0, $readPage(), 'témoin : sa page réclame son reste avant la marque');

		// Écrit sans build() : même raison
		\selling\Invoice::model()->update($eInvoiceOwing, ['paymentStatus' => \selling\Invoice::NEVER_PAID]);

		$this->assertEquals(NULL, $readPage(), 'la finale qui doit encore et ne sera pas payée ne réclame rien');
		$this->assertEquals([15.0, 15.0], $this->readPanelAmounts($this->runAs($eUserAuthor, fn() => $this->renderPanel('selling/invoice', 'updatePayment', ['id' => (string)$eInvoiceOwing['id']]))), 'son panneau de règlement propose 15 € et ne vise pas plus');
		$this->assertFinalRule($eInvoiceOwing, FALSE, NULL, 'qui doit encore, et ne sera pas payée');

		foreach(['soldée' => $eInvoice, 'à trop-perçu' => $eInvoiceOverpaid] as $case => $eInvoiceNeverPaid) {
			$this->assertFinalRule($eInvoiceNeverPaid, TRUE, NULL, $case.', qui ne sera pas payée');
		}

	}

	/**
	 * La phrase des avoirs, d'après leurs numéros, sous une finale soldée et sous celle qui doit encore ou à trop-perçu.
	 *
	 * @return array<string, string>
	 */
	private function getDetails(array $creditNotes): array {

		return [
			'soldée' => \payment\PaymentTransactionUi::getSettledDetail(['paid' => 10.0, 'deducted' => 20.0, 'creditNotes' => $creditNotes]),
			'qui doit encore' => \payment\PaymentTransactionUi::getDeductedDetail(['deducted' => 20.0, 'creditNotes' => $creditNotes]),
		];

	}

	// Ce que la page d'une finale à trop-perçu et la liste des factures disent de son règlement : le lien du panneau, les
	// montants de la page, le trop-perçu et, dessous, ce que les avoirs déduisent, `NULL` quand rien ne l'est
	private function assertOverpaidShown(\selling\Invoice $eInvoice, bool $withLink, array $amounts, float $overpaid, ?string $deducted, string $case): void {

		$eUserAuthor = \user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get();

		[$htmlInvoice, $htmlList] = $this->runAs($eUserAuthor, function() use($eInvoice) {

			[, $htmlInvoice] = $this->renderView('selling/invoice', '/facture/{id}', ['id' => (string)$eInvoice['id']]);

			// La vue de la liste pose les tuiles et la recherche autour de `getList()`, que le règlement ne concerne pas
			$data = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/factures', 'GET', ['id' => (string)$this->eStructure['id'], 'ids' => (string)$eInvoice['id']])));

			return [$htmlInvoice, new \selling\InvoiceUi()->getList($data->cInvoice, $data->cPaymentMethod)];

		});

		$this->assertEquals($amounts, $this->readInvoiceAmounts($htmlInvoice), $case.' : les montants de sa page');
		$this->assertEquals($withLink, str_contains($htmlInvoice, 'invoice:updatePayment?id='.$eInvoice['id']), $case.' : le lien du panneau de règlement, sur toute sa page');

		foreach([
			'sa page' => $this->getRecordItems($htmlInvoice)[s("Règlement")] ?? '',
			'la liste' => $htmlList
		] as $screen => $html) {

			$this->assertEquals($withLink, str_contains($html, 'invoice:updatePayment?id='.$eInvoice['id']), $case.' : le lien du panneau de règlement, '.$screen);
			$this->assertTrue(str_contains($html, '>'.\util\TextUi::money($overpaid).'<'), $case.' : le trop-perçu, '.$screen);
			$this->assertEquals($deducted !== NULL, str_contains($html, 'déduits par'), $case.' : une ligne de déduction, '.$screen);

			if($deducted !== NULL) {
				$this->assertTrue(str_contains($html, '>'.$deducted.'</div>'), $case.' : ce que l\'avoir déduit, '.$screen);
			}

		}

	}

	// La règle de la finale couverte dans ses deux écritures, sur une facture. `$settled` et `$overpaid` à `NULL` ne
	// comparent que la couverture et l'attente, `$isListed` à `FALSE` laisse la liste de côté. `$deducted` dit si un avoir
	// déduit encore une part de ce qui reste à encaisser
	private function assertFinalRule(\selling\Invoice $eInvoice, bool $covered, ?bool $settled, string $name, ?bool $overpaid = NULL, bool $isListed = TRUE, bool $deducted = FALSE): void {

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

		$coveredPhp = PaymentLib::getFinalsCovered(new \Collection([$eInvoice['id'] => $eInvoice]))->offsetExists($eInvoice['id']);

		$mInvoice = \selling\Invoice::model()->whereId($eInvoice);
		PaymentLib::applyFinalsNotCovered($mInvoice, 'm');
		$coveredSql = ($mInvoice->exists() === FALSE);

		$this->assertEquals([$covered, $covered], [$coveredPhp, $coveredSql], $name.' : couverte en PHP et en SQL');

		if($isListed) {

			// Ce que l'écran d'une liste lit sans le demander à chaque facture (`\selling\InvoiceUi::isCovered()`)
			$cInvoiceCovered = new \Collection([$eInvoice['id'] => \selling\InvoiceLib::getById($eInvoice['id'])]);
			\selling\InvoiceLib::fillPaymentStatusShown($cInvoiceCovered);

			$this->assertEquals($covered, $cInvoiceCovered->first()['finalCovered'], $name.' : couverte dans la liste');
			$this->assertEquals($deducted, ($cInvoiceCovered->first()['owedShown']['deducted'] ?? 0.0) > 0.0, $name.' : un avoir en déduit encore une part');

		}

		$mInvoice = \selling\Invoice::model()->whereId($eInvoice);
		\selling\InvoiceLib::applyAwaitingPayment($mInvoice);

		$this->assertEquals($eInvoice->isAwaitingPayment() and $coveredPhp === FALSE, $mInvoice->exists(), $name.' : à encaisser en PHP et en SQL');

		if($overpaid !== NULL) {

			// La liste dit Trop-perçu ou Payé par l'état qu'elle montre, ou par celui de la facture quand elle n'en montre pas
			$cInvoiceShown = new \Collection([$eInvoice['id'] => \selling\InvoiceLib::getById($eInvoice['id'])]);
			\selling\InvoiceLib::fillPaymentStatusShown($cInvoiceShown);
			$shown = $cInvoiceShown->first()['paymentStatusShown'] ?? $eInvoice['paymentStatus'];

			$this->assertEquals([$overpaid, $overpaid], [$shown === \selling\Invoice::OVERPAID, $this->searchInvoiceIds($eInvoice, \selling\Invoice::OVERPAID) === [$eInvoice['id']]], $name.' : à trop-perçu en PHP et sous Trop-perçu');
			$this->assertEquals($shown === \selling\Invoice::PAID, $this->searchInvoiceIds($eInvoice, \selling\Invoice::PAID) === [$eInvoice['id']], $name.' : Payé à l\'écran et sous Payé');

			// La liste des ventes dit l'état de chaque vente de la facture, celui qu'elle montre ou celui de la facture, et
			// Trop-perçu, Payé, À payer et Soldée retiennent chacune ce qu'elles disent, et elles seules
			$cSale = \selling\Sale::model()
				->select(\selling\Sale::getSelection())
				->whereInvoice($eInvoice)
				->getCollection(index: 'id');

			\selling\SaleLib::fillPaymentStatusShown($cSale);

			foreach($cSale as $eSale) {

				$shownSale = $eSale['paymentStatusShown'] ?? $eSale['invoice']['paymentStatus'];
				$ids = [$eSale['id']];

				$this->assertEquals(
					[
						'overpaid' => ($shownSale === \selling\Sale::OVERPAID),
						'paid' => ($shownSale === \selling\Sale::PAID),
						'to-pay' => in_array($shownSale, [NULL, \selling\Sale::NOT_PAID, \selling\Sale::PARTIAL_PAID, \selling\Sale::FAILED], TRUE),
						'settled' => ($shownSale === \selling\Sale::SETTLED)
					],
					[
						'overpaid' => ($this->searchSaleIds($ids, \selling\Sale::OVERPAID) === $ids),
						'paid' => ($this->searchSaleIds($ids, \selling\Sale::PAID) === $ids),
						'to-pay' => ($this->searchSaleIds($ids, \selling\SaleLib::SEARCH_TO_PAY) === $ids),
						'settled' => ($this->searchSaleIds($ids, \selling\SaleLib::SEARCH_SETTLED) === $ids)
					],
					$name.' : la liste des ventes retient la vente '.$eSale['id'].' sous ce qu\'elle en dit ('.($shownSale ?? 'sans état').')'
				);

			}

		}

		if($settled === NULL) {
			return;
		}

		$settledPhp = array_key_exists($eInvoice['id'], \selling\InvoiceLib::getSettled(new \Collection([$eInvoice['id'] => $eInvoice])));
		$settledSql = ($this->searchInvoiceIds($eInvoice, \selling\SaleLib::SEARCH_SETTLED) === [$eInvoice['id']]);

		$this->assertEquals([$settled, $settled], [$settledPhp, $settledSql], $name.' : soldée en PHP et en SQL');

	}

	// Une vente hors abonnement ajoutée à la facture de la finale
	private function groupSale(\selling\Invoice $eInvoice): void {

		$eSale = $this->createSale();
		$this->createItem($eSale, unitPrice: 12.0);

		// Écrit sans build() : une finale d'abonnement ne se regroupe pas à l'écran, la règle doit pourtant refuser ce cas
		\selling\Sale::model()->update($eSale, ['invoice' => $eInvoice]);
		\selling\Invoice::model()->update($eInvoice, ['sales' => array_merge($eInvoice['sales'], [$eSale['id']])]);

	}

	/**
	 * Un abonnement réglé en entier à la souscription, résilié après `$done` livraisons faites, sa finale et la facture
	 * de son avoir posées générées.
	 *
	 * @return array{0: Pass, 1: \selling\Sale, 2: \selling\Invoice, 3: \selling\Invoice}
	 */
	private function createCanceledPaidInFull(int $done): array {

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL] + $this->getPaid(\Clock::date()));

		return $this->cancel($ePass, $done);

	}

	private function getCreditNote(\selling\Sale $eSale): \selling\Sale {

		return \selling\Sale::model()
			->select(['id', 'structure', 'customer', 'invoice'])
			->whereDuplicateOf($eSale)
			->get();

	}

	// Un règlement reçu sur une vente, au montant donné, de la structure du décor ou de `$eStructure`
	private function insertPaid(\selling\Sale $eSale, float $amount, \structure\Structure $eStructure = new \structure\Structure()): void {

		$cMethod = \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer());

		// Écrit sans build() : `acceptCreditNoteAmount()` refuse un remboursement au-delà de l'avoir, et aucun geste ne
		// pose un règlement sous une autre structure que celle de la vente, deux cas que la règle borne pourtant à la lecture.
		// « Noter le remboursement » rend tout le trop-perçu d'un coup, et une part seule s'écrit d'ici de même
		$ePayment = new \payment\Payment([
			'source' => \payment\Payment::SALE,
			'sale' => $eSale,
			'customer' => $eSale['customer'],
			'structure' => $eStructure->empty() ? $this->eStructure : $eStructure,
			'method' => $cMethod->first(),
			'methodName' => $cMethod->first()['name'],
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => \Clock::date(),
		]);

		\payment\Payment::model()->insert($ePayment);

	}

	// La facture générée, échue depuis `$days` jours et datée de la veille de cette échéance, comme celles de l'abonnement
	// qu'elle porte
	private function setDue(\selling\Invoice $eInvoice, int $days = 1): void {

		$dueDate = date('Y-m-d', strtotime(\Clock::date().' - '.$days.' days'));

		// Écrit sans build() : le décor veut une facture échue, ce qu'aucun formulaire ne date
		\selling\Invoice::model()->update($eInvoice, [
			'status' => \selling\Invoice::GENERATED,
			'date' => date('Y-m-d', strtotime($dueDate.' - 1 day')),
			'dueDate' => $dueDate
		]);

		// Sans build() : les échéances partent de la première livraison, que le décor fait aujourd'hui
		Payment::model()
			->wherePass('IN', Pass::model()
				->select('id')
				->whereSale('IN', $eInvoice['sales'])
				->getCollection())
			->update(['dueAt' => $dueDate]);

	}

	// La facture relancée une fois, il y a `$days` jours. Écrit sans build() : la relance ne se date qu'à l'envoi de son
	// e-mail, qu'aucun de ces tests ne fait partir
	private function setReminded(\selling\Invoice $eInvoice, int $days): void {
		\selling\Invoice::model()->update($eInvoice, ['remindedAt' => date('Y-m-d', strtotime(\Clock::date().' - '.$days.' days'))]);
	}

	// Sans l'abonnement, ses colonnes seules feraient attendre à la facture sa 1re relance : échue, sans règlement sur elle et
	// jamais relancée
	private function isDueInBase(\selling\Invoice $eInvoice): bool {

		return (
			$eInvoice['status'] === \selling\Invoice::GENERATED and
			$eInvoice['paymentStatus'] === NULL and
			$eInvoice['dueDate'] < \Clock::date() and
			$eInvoice['remindedAt'] === NULL
		);

	}

	// Ce que la relance de la finale réclame
	private function getLateAmount(\selling\Invoice $eInvoice): float {

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);
		\selling\InvoiceLib::fillPassLate(new \Collection([$eInvoice]));

		return $eInvoice->getPassLate()['amount'];

	}

	private function inReminder(\structure\Structure $eStructure, \selling\Invoice $eInvoice): bool {
		return \selling\InvoiceLib::getForReminder($eStructure, \selling\Invoice::REMINDER_FIRST)->find(fn(\selling\Invoice $eInvoiceFound) => $eInvoiceFound->is($eInvoice))->notEmpty();
	}

	private function inUnreminded(\structure\Structure $eStructure, \selling\Invoice $eInvoice): bool {

		$cInvoicePass = \selling\InvoiceLib::getPassAwaiting($eStructure);

		$mInvoice = \selling\Invoice::model()->whereId($eInvoice);
		\selling\InvoiceLib::applyUnreminded($mInvoice, $eStructure->conf(\selling\Configuration::class), $cInvoicePass);

		return $mInvoice->exists();

	}

	/**
	 * L'envoi groupé de la 1re relance.
	 *
	 * @return array{0: list<int>, 1: list<string>} les factures retenues, puis les refus
	 */
	private function remindFirst(\structure\Structure $eStructure, array $invoices): array {

		$cInvoice = new \Collection();

		foreach($invoices as $eInvoice) {
			$cInvoice[$eInvoice['id']] = \selling\InvoiceLib::getById($eInvoice['id']);
		}

		$fw = new \FailWatch();
		$cInvoiceReminder = \selling\InvoiceLib::reminderCollection($eStructure, $cInvoice, \selling\Invoice::REMINDER_FIRST);

		return [array_values($cInvoiceReminder->getIds()), array_column($fw->get(), 1)];

	}

	// Si la fiche de la facture propose sa 1re relance. Elle se lit sous le producteur, que les appels à l'API des autres
	// méthodes laissent connecté autrement
	private function hasReminderButton(\selling\Invoice $eInvoice): bool {

		$eUserAuthor = \user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get();

		[, $html] = $this->runAs($eUserAuthor, fn() => $this->renderView('selling/invoice', '/facture/{id}', ['id' => (string)$eInvoice['id']]));

		return str_contains($html, 'invoice:doReminderFirstCollection');

	}

	private function getSettledAt(\selling\Sale $eSale): ?string {

		$eSale = \selling\SaleLib::getById($eSale['id']);

		return PaymentLib::getFinalsSettled(new \Collection([$eSale]))['settled'][$eSale['id']]['settledAt'];

	}

	// La recherche des factures qui attendent un règlement, bornée à une facture
	private function searchAwaitingIds(\selling\Invoice $eInvoice): array {

		return \selling\InvoiceLib::getByStructure($this->eStructure, search: new \Search([
			'ids' => (string)$eInvoice['id'],
			'awaiting' => '1',
		]))[0]->getIds();

	}

	/**
	 * Un abonnement en trois échéances dont la première est réglée, résilié après `$done` livraisons faites, sa finale et
	 * la facture de son avoir posées générées.
	 *
	 * @return array{0: Pass, 1: \selling\Sale, 2: \selling\Invoice, 3: \selling\Invoice}
	 */
	private function createCanceled(int $done): array {

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3] + $this->getPaid(\Clock::date()));

		return $this->cancel($ePass, $done);

	}

	/**
	 * L'abonnement résilié après `$done` livraisons faites, sa finale et la facture de son avoir posées générées. Sans acompte
	 * facturé, la résiliation n'émet pas de finale : l'abonnement que le décor n'a pas facturé l'est avant elle.
	 *
	 * @return array{0: Pass, 1: \selling\Sale, 2: \selling\Invoice, 3: \selling\Invoice}
	 */
	private function cancel(Pass $ePass, int $done): array {

		foreach($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] <= $done) as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livraison faite');
		}

		if(
			\selling\SaleLib::getById($ePass['sale']['id'])['invoice']->empty() and
			PassLib::getById($ePass['id'], Pass::getSelection())->isDepositInvoiced() === FALSE
		) {
			self::createInvoices($ePass['sale']);
		}

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => DeliveryLib::getByPass($ePass)->find(fn(Delivery $e) => $e['status'] === Delivery::DONE)->last()['id']
		])), 'décor : résilié');

		$ePass = PassLib::getById($ePass['id']);
		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

		$eSaleCredit = \selling\Sale::model()
			->select(['id', 'invoice'])
			->whereDuplicateOf($eSale)
			->get();

		self::setGenerated(\selling\InvoiceLib::getById($eSale['invoice']['id'], \selling\Invoice::getSelection()));
		self::setGenerated(\selling\InvoiceLib::getById($eSaleCredit['invoice']['id'], \selling\Invoice::getSelection()));

		return [$ePass, $eSale, \selling\InvoiceLib::getById($eSale['invoice']['id']), \selling\InvoiceLib::getById($eSaleCredit['invoice']['id'])];

	}

	/**
	 * Le PDF de la facture, que la relance lit avant de juger la couverture (`InvoiceLib::reminder()`, `fileEmpty`).
	 * `setGenerated()` ne le construit pas : le décor pose la ligne de contenu sans fichier, que rien ici ne télécharge.
	 */
	private function setContent(\selling\Invoice $eInvoice): void {

		// Sans `PdfLib::generateDocument()`, qui écrit aussi le fichier au stockage des médias : la ligne seule, comme
		// l'écrit `InvoiceLines.t.php` (`setIssued()`)
		$eInvoice['content'] = new \selling\PdfContent(['hash' => \media\UtilLib::generateHash().'f']);
		\selling\PdfContent::model()->insert($eInvoice['content']);

		\selling\InvoiceLib::update($eInvoice, ['content']);

	}

	private function createCountOffer(): Offer {
		return $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]);
	}

	// La liste des ventes de la structure, bornée à des ventes. La recherche lit la souscription par sa facture dans une
	// structure fermée aux abonnements, et par sa vente dans une structure ouverte : facturée, elle se trouve de même
	private function searchSaleIds(array $ids, string $paymentStatus): array {

		$search = fn() => \selling\SaleLib::getSalesByStructure($this->eStructure, search: new \Search([
			'ids' => implode(',', $ids),
			'paymentStatus' => $paymentStatus,
		]))->getIds();

		$found = $search();

		$this->assertEquals($found, $this->runOpen($search), 'la recherche « '.$paymentStatus.' » trouve les mêmes ventes une fois la structure ouverte');

		return $found;

	}

	// La liste des factures de la structure, bornée à une facture
	private function searchInvoiceIds(\selling\Invoice $eInvoice, string $paymentStatus): array {

		return \selling\InvoiceLib::getByStructure($this->eStructure, search: new \Search([
			'ids' => (string)$eInvoice['id'],
			'paymentStatus' => $paymentStatus,
		]))[0]->getIds();

	}

	private function runAs(\user\User $eUser, \Closure $run): mixed {

		$eUserOnline = \user\ConnectionLib::getOnline();

		try {
			\user\ConnectionLib::setOnline($eUser);
			\structure\MemberLib::clearCache();
			return $run();
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
			\structure\MemberLib::clearCache();
		}

	}

}
?>
