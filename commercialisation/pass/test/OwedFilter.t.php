<?php
namespace pass;

/**
 * « Reste dû » sur la page des abonnements (`PassLib::getOwed()`) : les abonnés qui doivent déjà quelque chose, terminés et
 * résiliés compris, chacun avec son reste dû (`owed`, posé par `PaymentLib::fillLate()`), et leur total, celui de la tuile. Une
 * échéance est à régler le jour même et en retard le lendemain, à venir elle n'est pas une dette. Un abonnement marqué « Ne
 * sera pas payé », sur sa vente ou sur sa facture, ne doit plus rien, tant qu'aucun règlement n'est noté sur sa facture.
 *
 * La même dette a deux parts : ce qui est en retard, et ce qui est à régler sans l'être. Un abonnement qui a les deux compte
 * une fois, comme il n'a qu'une ligne à l'écran (`Console::testOwedView()`).
 *
 * Les offres : 30 € pour six livraisons à la demande, 5 € par livraison, faites le jour du geste.
 *
 * Lancement : dev/test package=pass file=OwedFilter
 */
class OwedFilterTest extends PassFixtureTest {

	// Rien de réglé, deux livraisons faites, résilié après la 2e : il doit les 10 € des deux livraisons
	public function testCanceledOwed(): void {

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL]);
		$this->doneDeliveries($ePass, 2);
		$this->assertTrue(PassLib::cancel($this->getReason($ePass, 2)), 'résilié');

		$cPassOwed = $this->getOwedPasses($this->getConsoleData()->owed);

		if($this->assertDecorPresent($cPassOwed->offsetExists($ePass['id']), 'le résilié qui doit est sous « Reste dû »') === FALSE) {
			return;
		}

		$this->assertEquals([Pass::CANCELED, 10.0], [$cPassOwed[$ePass['id']]['status'], $cPassOwed[$ePass['id']]['owed']], 'il doit ses deux livraisons');

	}

	// Réglé en entier, ses deux livraisons faites : terminé, il ne doit rien
	public function testClosedSettledAbsent(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 2]), ['startAt' => NULL] + $this->getPaid(\Clock::date()));
		$this->doneDeliveries($ePass, 2);

		$this->assertEquals(Pass::CLOSED, PassLib::getById($ePass['id'])['status'], 'décor : terminé');

		$data = $this->getConsoleData();

		$this->assertTrue($data->cPassFound->offsetExists($ePass['id']), 'témoin : la page le lit');
		$this->assertFalse($this->getOwedPasses($data->owed)->offsetExists($ePass['id']), 'le terminé soldé n\'est pas sous « Reste dû »');

	}

	/**
	 * En trois fois, rien de réglé, une échéance par mois depuis l'ajout : le jour de l'ajout, il doit la première, pas les
	 * deux à venir ; quarante jours plus tard, il doit les deux premières, pas la troisième.
	 */
	public function testUpcomingNotOwed(): void {

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3]);

		$read = function() use($ePass): array {
			$data = $this->getConsoleData();
			return [$data->cPass[$ePass['id']]['owed'], $this->getOwedPasses($data->owed)->offsetExists($ePass['id'])];
		};

		$this->assertEquals([10.0, TRUE], $read(), 'l\'échéance du jour, pas les deux à venir');

		$this->setClock(date('Y-m-d H:i:s', strtotime(\Clock::datetime().' + 40 days')));

		$this->assertEquals([20.0, TRUE], $read(), 'les deux premières échéances, pas la troisième');

	}

	/**
	 * En trois fois, une échéance par mois depuis l'ajout du 5 décembre, la première réglée le jour même. La deuxième
	 * n'est pas due la veille, l'est le jour même sans retard, et est en retard le lendemain. Une échéance à venir se lit
	 * jusqu'à trente jours : la veille, la troisième est à trente-deux jours.
	 */
	public function testDueOnItsDay(): void {

		$this->setClock('2026-12-05 12:00:00');

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3]);
		$this->pay($ePass, 10.0);

		$cases = [
			'la veille de la 2e' => ['2027-01-04', 0.0, 0.0, NULL, ['2027-01-05']],
			'le jour de la 2e' => ['2027-01-05', 10.0, 0.0, NULL, []],
			'le lendemain de la 2e' => ['2027-01-06', 10.0, 10.0, '2027-01-05', ['2027-02-05']],
			'le jour de la 3e' => ['2027-02-05', 20.0, 10.0, '2027-01-05', []],
			'le lendemain de la 3e' => ['2027-02-06', 20.0, 20.0, '2027-01-05', []],
		];

		foreach($cases as $case => [$date, $owed, $owedLate, $paymentLate, $next]) {

			$this->setClock($date.' 12:00:00');

			$ePassConsole = $this->getConsoleData()->cPass[$ePass['id']];

			$this->assertEquals([$owed, $owedLate], [$ePassConsole['owed'], $ePassConsole['owedLate']], $case.' : le reste dû, et sa part en retard');
			$this->assertEquals($paymentLate, $ePassConsole['paymentLate'], $case.' : la première échéance en retard');
			$this->assertEquals($next, $ePassConsole['cPaymentNext']->getColumn('dueAt'), $case.' : les échéances à venir sous trente jours');

		}

	}

	// L'échéance du jour réglée en partie laisse son manque, qui passe en retard le lendemain, puis rien une fois réglée
	public function testPartiallyPaid(): void {

		$this->setClock('2026-12-05 12:00:00');

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3]);

		$read = function() use($ePass): array {
			$ePassConsole = $this->getConsoleData()->cPass[$ePass['id']];
			return [$ePassConsole['owed'], $ePassConsole['owedLate']];
		};

		$this->assertEquals([10.0, 0.0], $read(), 'témoin : rien de réglé, l\'échéance entière');

		// Une échéance ne se règle en partie que chez un prestataire, qui a déjà encaissé : la garde refuse 4 € à un règlement noté
		$this->pay($ePass, 4.0, collected: TRUE);
		$this->assertEquals([6.0, 0.0], $read(), '4 € réglés sur 10 : le manque');

		$this->setClock('2026-12-06 12:00:00');
		$this->assertEquals([6.0, 6.0], $read(), 'le lendemain, le manque est en retard');

		$this->pay($ePass, 6.0);
		$this->assertEquals([0.0, 0.0], $read(), 'le reste réglé : rien de dû');
		$this->assertFalse($this->getOwedPasses($this->getConsoleData()->owed)->offsetExists($ePass['id']), 'et l\'abonné n\'est plus sous « Reste dû »');

	}

	/**
	 * « Ne sera pas payé » sur la vente de la souscription, par le geste du panneau de règlement : l'abonnement quitte
	 * « Reste dû » et son total, où l'autre abonné reste, et dit « Ne sera pas payé ».
	 */
	public function testNeverPaidSale(): void {

		$eOffer = $this->createCountOffer();
		$ePass = $this->subscribe($eOffer, ['startAt' => NULL, 'payments' => 3]);
		$ePassOther = $this->subscribe($eOffer, ['startAt' => NULL, 'payments' => 3], $this->getCustomerOther());

		$data = $this->getConsoleData();
		$owed = $data->owed['total'];

		$getShown = fn(\stdClass $data) => array_values(array_intersect([$ePass['id'], $ePassOther['id']], $this->getOwedPasses($data->owed)->getIds()));

		$this->assertEquals([$ePass['id'], $ePassOther['id']], $getShown($data), 'témoin : les deux doivent');
		$this->assertEquals([10.0, 10.0], [$data->cPass[$ePass['id']]['owed'], $data->cPass[$ePassOther['id']]['owed']], 'témoin : leur première échéance');

		$action = $this->runPage('selling/sale', 'doUpdateNeverPaid', 'POST', ['id' => (string)$ePass['sale']['id']]);

		$this->assertTrue($action instanceof \ReloadAction, 'le geste passe : '.json_encode($this->describeAction($action)));

		$data = $this->getConsoleData();

		$this->assertEquals([$ePassOther['id']], $getShown($data), 'l\'autre abonné reste seul sous « Reste dû »');
		$this->assertEquals(round($owed - 10.0, 2), $data->owed['total'], 'le total ne le compte plus');

		$ePassConsole = $data->cPass[$ePass['id']];

		$this->assertEquals([0.0, Pass::PAYMENT_NEVER_PAID], [$ePassConsole['owed'], $ePassConsole->getPaymentStatus()], 'sous « En cours » : rien de dû, et ce qui ne sera pas payé');

	}

	/**
	 * Facturé puis résilié après une livraison, rien de réglé : il doit cette livraison. Sa facture finale marquée « Ne sera
	 * pas payée », que sa vente ne porte pas, il ne doit plus rien et quitte « Reste dû ».
	 */
	public function testNeverPaidInvoice(): void {

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL]);
		$this->doneDeliveries($ePass, 1);
		self::createInvoices($ePass['sale']);
		$this->assertTrue(PassLib::cancel($this->getReason($ePass, 1)), 'résilié');

		$data = $this->getConsoleData();
		$owed = $data->owed['total'];

		$this->assertEquals(5.0, ($this->getOwedPasses($data->owed)[$ePass['id']] ?? ['owed' => NULL])['owed'], 'témoin : il doit sa livraison');

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

		if($this->assertDecorPresent($eSale['invoice']->notEmpty(), 'la facture finale') === FALSE) {
			return;
		}

		\payment\PaymentTransactionLib::updateNeverPaid(\selling\InvoiceLib::getById($eSale['invoice']['id']));

		$data = $this->getConsoleData();

		$this->assertFalse($this->getOwedPasses($data->owed)->offsetExists($ePass['id']), 'il quitte « Reste dû »');
		$this->assertEquals(round($owed - 5.0, 2), $data->owed['total'], 'le total ne le compte plus');

		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
		PaymentLib::fillLate(new \Collection([new \Collection([$ePass['id'] => $ePassRead])]));

		$this->assertTrue($ePassRead['sale']['paymentStatus'] !== \selling\Sale::NEVER_PAID, 'témoin : la vente ne porte pas la marque de sa facture');
		$this->assertEquals([0.0, Pass::PAYMENT_NEVER_PAID], [$ePassRead['owed'], $ePassRead->getPaymentStatus()], 'rien de dû, et ce qui ne sera pas payé');

	}

	/**
	 * La vente marquée « Ne sera pas payé », puis deux livraisons faites, la facture et la résiliation : la facture nait
	 * sans état, et la marque de la vente tient. 4 € réglés sur la finale la lèvent : il doit les 6 € qui restent sur 10, puis
	 * rien une fois ces 6 € réglés, payé et non plus « Ne sera pas payé ».
	 */
	public function testNeverPaidSaleThenPaidInvoice(): void {

		// Sans offre, la page n'a pas d'onglet et ne lit pas ce qui reste dû
		$eOffer = $this->createCountOffer();
		$before = $this->getConsoleData()->owed['total'];

		$ePass = $this->subscribe($eOffer, ['startAt' => NULL]);

		$action = $this->runPage('selling/sale', 'doUpdateNeverPaid', 'POST', ['id' => (string)$ePass['sale']['id']]);
		$this->assertTrue($action instanceof \ReloadAction, 'décor : le geste passe : '.json_encode($this->describeAction($action)));

		$this->doneDeliveries($ePass, 2);
		self::createInvoices($ePass['sale']);
		$this->assertTrue(PassLib::cancel($this->getReason($ePass, 2)), 'résilié');

		$eInvoice = \selling\SaleLib::getById($ePass['sale']['id'])['invoice'];

		if($this->assertDecorPresent($eInvoice->notEmpty(), 'la facture finale') === FALSE) {
			return;
		}

		$read = function() use($ePass): array {

			$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
			PaymentLib::fillLate(new \Collection([new \Collection([$ePass['id'] => $ePassRead])]));

			$owed = $this->getConsoleData()->owed;

			return [
				$ePassRead['sale']['paymentStatus'],
				$ePassRead['sale']['invoice']['paymentStatus'],
				$ePassRead['owed'],
				$ePassRead->getPaymentStatus(),
				$this->getOwedPasses($owed)->offsetExists($ePass['id']),
				$owed['total']
			];

		};

		$never = \selling\Sale::NEVER_PAID;

		$this->assertEquals([$never, NULL, 0.0, Pass::PAYMENT_NEVER_PAID, FALSE, $before], $read(), 'la finale née sans état : la marque de la vente tient, rien de dû');

		$this->payInvoice($eInvoice, 4.0);

		$this->assertEquals([$never, \selling\Invoice::PARTIAL_PAID, 6.0, Pass::PAYMENT_OWED, TRUE, round($before + 6.0, 2)], $read(), '4 € réglés sur la finale : les 6 € qui restent, sous « Reste dû » et dans son total');

		$this->payInvoice($eInvoice, 6.0);

		$this->assertEquals([$never, \selling\Invoice::PARTIAL_PAID, 0.0, Pass::PAYMENT_PAID, FALSE, $before], $read(), 'le reste réglé, l\'avoir couvrant le surplus de la finale : payé');

	}

	/**
	 * La ligne d'un abonné sous « En cours » et « Reste dû » disent la même chose du même abonnement. En trois fois, une
	 * échéance par mois depuis l'ajout, à deux offres : l'abonné de la première a réglé la première échéance, et quarante
	 * jours plus tard il doit la deuxième, la troisième restant à venir ; celui de la seconde, ajouté ce jour-là, n'a
	 * réglé que sa première et attend les deux suivantes.
	 */
	public function testRowMatchesOwed(): void {

		$ePassLate = $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3]);
		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePassLate['sale']['id']), $this->getPayment(10.0)));

		$this->setClock(date('Y-m-d H:i:s', strtotime(\Clock::datetime().' + 40 days')));

		$ePassUpcoming = $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3]);
		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePassUpcoming['sale']['id']), $this->getPayment(10.0)));

		$data = $this->getConsoleData();
		$cPassOwed = $this->getOwedPasses($data->owed);

		$ePassLateConsole = $data->cPass[$ePassLate['id']];
		$ePassUpcomingConsole = $data->cPass[$ePassUpcoming['id']];

		$this->assertFalse($ePassLateConsole['isSettled'], 'témoin : le premier reste à régler');
		$this->assertFalse($ePassUpcomingConsole['isSettled'], 'témoin : le second reste à régler');

		$this->assertEquals([Pass::PAYMENT_LATE, 10.0], [$ePassLateConsole->getPaymentStatus(), $ePassLateConsole['owed']], 'la deuxième échéance passée, pas la troisième : en retard');
		$this->assertTrue($cPassOwed->offsetExists($ePassLate['id']), 'et sous « Reste dû »');

		$this->assertFalse($ePassUpcomingConsole->isUnsettled(), 'des échéances à venir seules : rien de dû');
		$this->assertFalse($cPassOwed->offsetExists($ePassUpcoming['id']), 'et hors de « Reste dû »');

	}

	/**
	 * En trois fois, rien de réglé, deux livraisons faites puis résilié après la 2e : ses échéances sont ramenées aux
	 * 10 € qu'il doit (`PaymentLib::truncate()`), et quarante jours plus tard le reste dû est celui de sa fiche.
	 */
	public function testCanceledScheduleOwed(): void {

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3]);
		$this->doneDeliveries($ePass, 2);
		$this->assertTrue(PassLib::cancel($this->getReason($ePass, 2)), 'résilié');

		$this->setClock(date('Y-m-d H:i:s', strtotime(\Clock::datetime().' + 40 days')));

		$ePassConsole = $this->getOwedPasses($this->getConsoleData()->owed)[$ePass['id']] ?? NULL;

		if($this->assertDecorPresent($ePassConsole !== NULL, 'le résilié à échéances est sous « Reste dû »') === FALSE) {
			return;
		}

		$this->assertEquals(10.0, $ePassConsole['owed'], 'ses deux livraisons');
		$this->assertEquals($ePassConsole->getSettledRemaining(), $ePassConsole['owed'], 'le reste dû de la fiche');

	}

	/**
	 * En trois fois, 20 € réglés, deux livraisons faites puis résilié après la 2e : le reçu dépassant le dû, la
	 * résiliation garde en base deux échéances de 10 € (`PaymentLib::getTruncationTarget()`). Un règlement de -20 € noté
	 * ensuite sur la facture finale ramène le réglé à zéro, et il doit les 10 € de ses deux livraisons. Sa commande, sa
	 * fiche et la console ne demandent que la première échéance : la seconde n'est ni à régler, ni à venir, ni en retard.
	 */
	public function testCanceledOverpaidThenWithdrawn(): void {

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3]);
		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePass['sale']['id']), $this->getPayment(20.0)));
		$this->doneDeliveries($ePass, 2);
		$this->assertTrue(PassLib::cancel($this->getReason($ePass, 2)), 'résilié');

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

		if($this->assertDecorPresent($eSale['invoice']->notEmpty(), 'la facture finale') === FALSE) {
			return;
		}

		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\InvoiceLib::getById($eSale['invoice']['id']), $this->getPayment(-20.0)));

		$this->assertEquals([10.0, 10.0], $this->readPaymentsWritten($ePass), 'témoin : la base garde les deux échéances');

		[$ePassOrder, $html] = $this->renderCustomer($ePass);

		$this->assertEquals([10.0, 10.0], [$ePassOrder['paymentLeft'], $ePassOrder->getSettledRemaining()], 'sa commande réclame les 10 € dus');
		$this->assertTrue(str_contains($html, s("Il vous reste {value} à régler.", \util\TextUi::money(10.0))), 'et le client les lit');
		$this->assertEquals([[10.0, FALSE]], $this->readPayments($ePass), 'une seule échéance à régler');
		$this->assertEquals(10.0, $this->getRecordData($ePass)['paymentLeft'], 'la fiche réclame la même somme');

		$start = \Clock::datetime();

		$this->setClock(date('Y-m-d H:i:s', strtotime($start.' + 10 days')));

		$ePassConsole = $this->getOwedPasses($this->getConsoleData()->owed)[$ePass['id']] ?? NULL;

		if($this->assertDecorPresent($ePassConsole !== NULL, 'le résilié est sous « Reste dû », sa première échéance passée') === FALSE) {
			return;
		}

		$this->assertEquals([10.0, []], [$ePassConsole['owed'], $ePassConsole['cPaymentNext']->getColumn('position')], 'la console n\'annonce pas de seconde échéance à venir');

		$this->setClock(date('Y-m-d H:i:s', strtotime($start.' + 100 days')));

		$ePassConsole = $this->getOwedPasses($this->getConsoleData()->owed)[$ePass['id']] ?? NULL;

		if($this->assertDecorPresent($ePassConsole !== NULL, 'le résilié est sous « Reste dû »') === FALSE) {
			return;
		}

		$this->assertEquals(10.0, $ePassConsole->getSettledRemaining(), 'témoin : sa fiche dit 10 €');
		$this->assertEquals(10.0, $ePassConsole['owed'], 'le reste dû de la fiche, pas les 20 € des échéances que la base garde');
		$this->assertEquals(10.0, $ePassConsole['owedLate'], 'sa part en retard ne le dépasse pas');

	}

	/**
	 * En trois fois, une échéance par mois depuis l'ajout du 5 décembre. 30 € réglés d'un coup émettent la finale, puis
	 * 10 € sont repris sur elle, sans carte ni lien de paiement : la vente reste « Payée », et la troisième échéance est à
	 * régler. La fiche et la page des abonnements comptent cette échéance : à venir la veille, due le jour même, en retard
	 * le lendemain, réglée une fois les 10 € notés de nouveau sur la finale.
	 */
	public function testWithdrawnFromFinal(): void {

		$this->setClock('2026-12-05 12:00:00');

		$ePass = $this->subscribe($this->createCountOffer(), ['startAt' => NULL, 'payments' => 3]);
		$this->pay($ePass, 30.0);

		$eInvoice = \selling\SaleLib::getById($ePass['sale']['id'])['invoice'];

		if($this->assertDecorPresent($eInvoice->notEmpty(), 'la facture finale') === FALSE) {
			return;
		}

		$assert = function(string $date, array $expected, bool $paid, string $case) use($ePass): void {

			$this->setClock($date.' 12:00:00');

			$ePassConsole = $this->getConsoleData()->cPass[$ePass['id']];
			$ePassRecord = $this->getRecordData($ePass);

			$this->assertEquals([[10.0, TRUE], [10.0, TRUE], [10.0, $paid]], $this->readPayments($ePass), $case.' : les échéances de la fiche');
			$this->assertEquals($paid ? 0.0 : 10.0, $ePassRecord->getSettledRemaining(), $case.' : ce que la fiche dit rester dû');
			$this->assertEquals($expected, [$ePassConsole['owed'], $ePassConsole['owedLate'], $ePassConsole->getPaymentStatus()], $case.' : la page des abonnements, à régler, en retard et l\'état');
			$this->assertEquals($expected, [$ePassRecord['owed'], $ePassRecord['owedLate'], $ePassRecord->getPaymentStatus()], $case.' : la tête de la fiche, de même');

		};

		$assert('2026-12-05', [0.0, 0.0, Pass::PAYMENT_PAID], TRUE, 'témoin, 30 € réglés');

		$this->payInvoice($eInvoice, -10.0);

		$this->assertEquals(\selling\Sale::PAID, \selling\SaleLib::getById($ePass['sale']['id'])['paymentStatus'], 'témoin : la vente reste « Payée »');

		$assert('2027-02-04', [0.0, 0.0, Pass::PAYMENT_UP_TO_DATE], FALSE, 'la veille de la 3e échéance');
		$assert('2027-02-05', [10.0, 0.0, Pass::PAYMENT_OWED], FALSE, 'le jour de la 3e échéance');
		$assert('2027-02-06', [10.0, 10.0, Pass::PAYMENT_LATE], FALSE, 'le lendemain de la 3e échéance');

		$this->payInvoice($eInvoice, 10.0);

		$assert('2027-02-06', [0.0, 0.0, Pass::PAYMENT_PAID], TRUE, 'réglée de nouveau sur la finale');

	}

	/**
	 * Le montant de la tuile est la somme des deux listes, terminés et résiliés compris. Le 9 janvier : un terminé de
	 * deux livraisons, sa deuxième échéance passée depuis le 5, doit 15 € en retard ; un résilié après deux livraisons doit
	 * leurs 10 €, en retard depuis la première, faite le 5 décembre ; un abonné en trois fois depuis le 9 décembre, sa
	 * première réglée, doit la deuxième, du jour ; un autre, qui n'a rien réglé, doit la première en retard et la deuxième du
	 * jour, et compte une fois.
	 */
	public function testTotal(): void {

		$eCustomerOther = $this->getCustomerOther();

		// Sans offre, la page n'a pas d'onglet et ne lit pas ce qui reste dû
		$this->setClock('2026-12-05 12:00:00');
		$eOffer = $this->createCountOffer();

		$this->setClock('2027-01-09 12:00:00');

		$owedBefore = $this->getConsoleData()->owed;

		$this->setClock('2026-12-05 12:00:00');

		$ePassClosed = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 2]), ['startAt' => NULL, 'payments' => 2]);
		$this->pay($ePassClosed, 15.0);
		$this->doneDeliveries($ePassClosed, 2);

		$ePassCanceled = $this->subscribe($eOffer, ['startAt' => NULL]);
		$this->doneDeliveries($ePassCanceled, 2);
		$this->assertTrue(PassLib::cancel($this->getReason($ePassCanceled, 2)), 'décor : résilié');

		$this->setClock('2026-12-09 12:00:00');

		$ePassDue = $this->subscribe($eOffer, ['startAt' => NULL, 'payments' => 3]);
		$this->pay($ePassDue, 10.0);
		$ePassBoth = $this->subscribe($eOffer, ['startAt' => NULL, 'payments' => 3], $eCustomerOther);

		$this->setClock('2027-01-09 12:00:00');

		$this->assertEquals(Pass::CLOSED, PassLib::getById($ePassClosed['id'], ['status'])['status'], 'décor : terminé');

		$owed = $this->getConsoleData()->owed;

		$passes = [$ePassClosed['id'], $ePassCanceled['id'], $ePassDue['id'], $ePassBoth['id']];

		$this->assertEquals($passes, array_values(array_intersect($passes, $owed['cPass']->getIds())), 'le terminé, le résilié, celui qui doit l\'échéance du jour et celui qui n\'a rien réglé');

		$getAdded = fn(string $key) => round($owed[$key] - $owedBefore[$key], 2);

		$this->assertEquals([35.0, 20.0], [$getAdded('totalLate'), $getAdded('totalDue')], 'en retard 15 + 10 + 10, à régler 10 + 10');
		$this->assertEquals(55.0, $getAdded('total'), 'le montant de la tuile est la somme des deux');
		$this->assertEquals(4, $owed['passes'] - $owedBefore['passes'], 'quatre abonnements, celui qui a les deux parts une fois');

	}

	private function createCountOffer(): Offer {
		return $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]);
	}

	// La « Dernière livraison prise », de rang `$end`
	private function getReason(Pass $ePass, int $end): Pass {

		$cancelEnd = DeliveryLib::getByPass($ePass)->find(fn(Delivery $e) => $e['rank'] === $end)->first()['id'];

		return new Pass(['id' => $ePass['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => $cancelEnd]);

	}

	private function doneDeliveries(Pass $ePass, int $number): void {

		foreach($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] <= $number and $e['status'] === Delivery::PLANNED) as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery));
		}

	}

	private function pay(Pass $ePass, float $amount, bool $collected = FALSE): void {
		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePass['sale']['id']), $this->getPayment($amount), $collected));
	}

	private function payInvoice(\selling\Invoice $eInvoice, float $amount): void {
		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\InvoiceLib::getById($eInvoice['id']), $this->getPayment($amount)));
	}

	// Un règlement noté au panneau de la vente ou de la facture
	private function getPayment(float $amount): \Collection {

		return new \Collection([new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		])]);

	}

}
?>
