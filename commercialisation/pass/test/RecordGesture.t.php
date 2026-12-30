<?php
namespace pass;

require_once __DIR__.'/../../payment/test/PartnerProviderFixture.php';

/**
 * Les gestes que la fiche d'un abonnement ouvre, en disques, au pied de ses règlements et sur ses livraisons, et le panneau
 * « Corriger une livraison » qu'elle ouvre.
 *
 * - Marqué « Ne sera pas payé », « Noter le règlement » reste au pied des règlements, vers la vente puis vers sa facture
 *   finale : c'est lui qui retire la marque. Éteint le temps de créer cette facture, il s'en va quand plus rien n'est à
 *   régler ;
 * - « Plus d'actions » annule une livraison et résilie, sous les gestes du règlement et le commentaire, dont les cas sont dans
 *   `RecordSettle`. « Facturer » a les siens dans `InvoiceOrdinary` ;
 * - la relance d'une échéance est un disque, et nulle part ailleurs ;
 * - résilié et encore livré, l'abonnement garde ses disques, sans « Décaler une livraison », et « Réabonner le client » s'y
 *   ajoute dans les trente jours de la dernière livraison. Clos, il n'a plus que ce disque, « Plus d'actions » et, sans
 *   facture, « Facturer », et garde les gestes de ses règlements et de ses livraisons ;
 * - une livraison faite se corrige sur sa ligne. Dans un exercice clos, le geste reste, éteint, avec sa cause ;
 * - un membre au rôle vente qui n'administre pas la structure a les gestes des livraisons, « Créditer la cagnotte »,
 *   « Plus d'actions » et, avant la facture finale, « Noter le règlement » ;
 * - qui lit la fiche sans écrire dans les ventes, sur une structure école, voit les dates sans lien et aucun geste.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=RecordGesture
 */
class RecordGestureTest extends PassFixtureTest {

	const TODAY = '2026-12-05';

	// Un jour d'un exercice clos de la structure du décor
	const CLOSED = '2025-12-20';

	// La fonctionnalité Abonnements sur la structure du décor, sans quoi aucune offre ne se souscrit ni ne se renouvelle
	public function setUp(): void {

		parent::setUp();

		$this->setContracts();
		$this->setClock(self::TODAY.' 12:00:00');

		// Sans compte de paiement en ligne, aucun lien de paiement ne s'ajoute à « Plus d'actions »
		\payment\PartnerProviderFixture::install();
		\payment\PartnerLib::clearCache();

	}

	public function tearDown(): void {

		\payment\PartnerProviderFixture::uninstall();
		\payment\PartnerLib::clearCache();

		parent::tearDown();

	}

	/**
	 * Marqué sur sa vente, puis facturé et résilié après une livraison : le geste suit la pièce qui porte le dû, éteint
	 * avec sa cause le temps de la générer. Que le règlement noté lève la marque se lit dans
	 * `CardNeverPaid::testInvoicePaymentReopens` pour la facture, et `CardNeverPaid::testUnmarkedLateByPayment` pour la vente.
	 */
	public function testNeverPaidNote(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT]), ['startAt' => NULL]);

		\payment\PaymentTransactionLib::updateNeverPaid(\selling\SaleLib::getById($ePass['sale']['id']));

		$this->assertEquals(['/selling/sale:updatePayment?id='.$ePass['sale']['id'].'&new=1&origin=pass'], $this->readNotes($ePass), 'sans facture, vers la vente');

		$this->done($ePass, 1);
		$this->invoice($ePass);
		$this->cancelAfter($ePass, 1);

		$eInvoice = $this->getFinal($ePass);

		$readSettle = function() use($ePass): array {

			$payments = $this->getRecordBlock($this->renderRecord($ePass), s("Règlements"));

			return [str_contains($payments, 'disabled">'.s("Noter le règlement").'<'), str_contains($payments, s("Facture en cours de création"))];

		};

		$this->assertEquals(\selling\Invoice::CONFIRMED, $eInvoice['status'], 'témoin : la finale attend sa génération');
		$this->assertEquals([[TRUE, TRUE], []], [$readSettle(), $this->readNotes($ePass)], 'en création, le bouton est éteint et le bloc dit pourquoi');

		self::setGenerated($eInvoice);

		$this->assertTrue($this->getRecordData($ePass)->isNeverPaid(), 'témoin : la marque tient une fois la finale émise');
		$this->assertEquals([FALSE, FALSE], $readSettle(), 'générée, le bloc ne dit plus qu\'elle est en création');
		$this->assertEquals(['/selling/invoice:updatePayment?id='.$eInvoice['id'].'&new=1&origin=pass'], $this->readNotes($ePass), 'facturé, vers la facture');

	}

	/**
	 * Résilié, 10 € réglés, sa finale marquée « Ne sera pas payé » : après une livraison il a réglé 5 € de trop, et seul le
	 * remboursement se note. Après trois, il manque 5 €, et le règlement se note.
	 */
	public function testNeverPaidOverpaid(): void {

		foreach([1 => [0.0, 5.0], 3 => [5.0, 0.0]] as $done => [$remaining, $overpaid]) {

			$eInvoice = $this->createCanceledFinal($done);
			$ePass = $this->getPassByFinal($eInvoice);

			\payment\PaymentTransactionLib::updateNeverPaid($eInvoice);

			$ePassRecord = $this->getRecordData($ePass);

			$this->assertEquals([TRUE, $remaining, $overpaid], [$ePassRecord->isNeverPaid(), $ePassRecord->getSettledRemaining(), $ePassRecord['overpaid']], 'témoin : après '.$done.' faites, ce qui reste à régler et ce qui est à rendre');
			$this->assertEquals($overpaid > 0.0, str_contains($this->renderRecord($ePass), 'href="/pass/pass:refund?id='.$ePass['id'].'"'), 'après '.$done.' faites, le remboursement');
			$this->assertEquals(($remaining > 0.0) ? ['/selling/invoice:updatePayment?id='.$eInvoice['id'].'&new=1&origin=pass'] : [], $this->readNotes($ePass), 'après '.$done.' faites, le règlement');

		}

	}

	/**
	 * Marqué sur sa vente, facturé à sa 1re livraison, remise à livrer ensuite, et résilié jusqu'à elle, puis cette livraison
	 * annulée : les avoirs soldent la finale, dont la page refuse tout règlement
	 * (`\selling\Invoice::acceptUpdatePaymentUnsettled()`).
	 */
	public function testNeverPaidCovered(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT]), ['startAt' => NULL]);

		\payment\PaymentTransactionLib::updateNeverPaid(\selling\SaleLib::getById($ePass['sale']['id']));

		$this->done($ePass, 1);
		$this->invoice($ePass);
		$this->assertTrue(DeliveryLib::undo($this->getDelivery($ePass, 1)), 'décor : la livraison remise à livrer');

		$this->cancelAfter($ePass, 1);
		self::setGenerated($this->getFinal($ePass));

		$note = '/selling/invoice:updatePayment?id='.$this->getFinal($ePass)['id'].'&new=1&origin=pass';

		$this->assertEquals([5.0, [$note]], [$this->getRecordData($ePass)->getSettledRemaining(), $this->readNotes($ePass)], 'témoin : la livraison à faire se règle');

		$this->assertTrue(DeliveryLib::cancel($this->getDelivery($ePass, 1)), 'décor : la dernière livraison annulée');

		$ePassRecord = $this->getRecordData($ePass);

		$this->assertEquals([TRUE, 0.0, FALSE], [$ePassRecord->isNeverPaid(), $ePassRecord->getSettledRemaining(), $ePassRecord->isInvoiceWaiting()], 'témoin : la marque tient, la finale est générée et plus rien n\'est dû');
		$this->assertEquals([], $this->readNotes($ePass), 'aucun règlement à noter');

	}

	/**
	 * En cours, la 1re échéance réglée : son règlement se change et l'abonnement se commente. Un acompte facturé ferme
	 * l'annulation d'une livraison jusqu'à la facture finale.
	 */
	public function testMore(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT]), ['startAt' => NULL, 'payments' => 3] + $this->getPaid(self::TODAY), invoiced: FALSE);

		$settle = ['/selling/sale:updatePayment?id='.$ePass['sale']['id'].'&origin=pass', '/selling/sale:update?id='.$ePass['sale']['id']];
		$cancel = '/pass/pass:cancel?id='.$ePass['id'];

		$this->assertEquals([...$settle, '/pass/delivery:cancel?id='.$this->getDelivery($ePass, 1)['id'], $cancel], $this->readMore($ePass), 'changer le règlement, commenter, annuler une livraison, puis résilier');

		self::createDeposits($ePass['sale']);

		$this->assertEquals([...$settle, $cancel], $this->readMore($ePass), 'l\'acompte facturé, plus de livraison à annuler');

	}

	/**
	 * Résilié jusqu'à sa 5e livraison, sa 1re échéance en retard : la relance reste, et « Décaler une livraison » s'en va.
	 * « Réabonner le client » attend que la 5e soit dans les trente jours.
	 */
	public function testCanceledStillDelivered(): void {

		$ePass = $this->subscribeLate();
		$dateEnd = $this->getDelivery($ePass, 5)['date'];

		$this->assertEquals([
			$this->getRemind() => TRUE,
			s("Décaler une livraison") => TRUE,
			s("Facturer") => TRUE,
			s("Plus d'actions") => TRUE,
		], $this->readDiscs($ePass), 'témoin : en cours');

		$this->cancelAfter($ePass, 5);

		$this->assertEquals([Pass::ACTIVE, TRUE], [$this->getRecordData($ePass)['status'], $dateEnd > self::addDays(\Clock::date(), PassSetting::HORIZON_DAYS)], 'témoin : encore livré, sa dernière livraison à plus de trente jours');
		$this->assertEquals([
			$this->getRemind() => TRUE,
			s("Facturer") => TRUE,
			s("Plus d'actions") => TRUE,
		], $this->readDiscs($ePass), 'résilié');
		$this->assertEquals(1, $this->countReminds($ePass), 'la relance n\'est qu\'en disque');

		$this->setClock(self::addDays($dateEnd, -PassSetting::HORIZON_DAYS).' 12:00:00');

		$this->assertEquals([
			$this->getRemind() => TRUE,
			s("Réabonner le client") => TRUE,
			s("Facturer") => TRUE,
			s("Plus d'actions") => TRUE,
		], $this->readDiscs($ePass), 'à trente jours de sa dernière livraison');

	}

	/**
	 * Résilié sans facture jusqu'à sa 2e livraison, puis clos par elle, sa 1re échéance en retard : il se réabonne et se
	 * facture, « Plus d'actions » reste, et la fiche garde « Noter le règlement », sur la vente, et « Corriger ». Celui qui a
	 * trop réglé, facturé à sa résiliation avec son acompte, garde « Noter le remboursement ».
	 */
	public function testCanceledClosed(): void {

		$ePass = $this->subscribeLate();

		$this->assertTrue(array_key_exists($this->getRemind(), $this->readDiscs($ePass)), 'témoin : la relance est offerte avant la résiliation');

		$this->cancelAfter($ePass, 2);

		$eDelivery = $this->getDelivery($ePass, 2);

		$this->setClock($eDelivery['date'].' 12:00:00');
		$this->done($ePass, 2);

		$ePassRecord = $this->getRecordData($ePass);

		$this->assertEquals([Pass::CANCELED, 10.0], [$ePassRecord['status'], $ePassRecord['owedLate']], 'témoin : clos, et son échéance toujours en retard');
		$this->assertEquals([s("Réabonner le client") => TRUE, s("Facturer") => TRUE, s("Plus d'actions") => TRUE], $this->readDiscs($ePass), 'sans relance');
		$this->assertEquals(0, $this->countReminds($ePass), 'aucune relance');
		$this->assertEquals(['/selling/sale:updatePayment?id='.$ePass['sale']['id'].'&new=1&origin=pass'], $this->readNotes($ePass), 'son règlement se note');
		$this->assertTrue($this->isCorrectable($ePass, 2), 'sa dernière livraison se corrige');

		$ePassOverpaid = $this->subscribe($this->createOffer(['type' => Offer::COUNT]), ['startAt' => NULL, 'payments' => 3] + $this->getPaid(\Clock::date()));

		$this->done($ePassOverpaid, 1);
		$this->cancelAfter($ePassOverpaid, 1);

		$this->assertDecorPresent($this->getFinal($ePassOverpaid)->notEmpty(), 'la facture finale, créée par la résiliation');
		$this->assertEquals([s("Réabonner le client") => TRUE, s("Plus d'actions") => TRUE], $this->readDiscs($ePassOverpaid), 'trop réglé et facturé, il ne se facture plus');
		$this->assertTrue(str_contains($this->renderRecord($ePassOverpaid), 'href="/pass/pass:refund?id='.$ePassOverpaid['id'].'"'), 'et son remboursement se note');

	}

	/**
	 * Un membre au rôle vente, sans administrer la structure : les gestes des livraisons et « Noter le règlement » vers la
	 * vente, dont les routes lui sont ouvertes, marque « Ne sera pas payé » comprise. La finale émise, le règlement se note
	 * sur elle, que l'administrateur seul modifie.
	 */
	public function testSellerGestures(): void {

		$ePass = $this->subscribeLate();
		$note = '/selling/sale:updatePayment?id='.$ePass['sale']['id'].'&new=1&origin=pass';

		$this->assertEquals([
			$this->getRemind() => TRUE,
			s("Décaler une livraison") => TRUE,
			s("Facturer") => TRUE,
			s("Plus d'actions") => TRUE,
		], $this->readDiscs($ePass), 'témoin : l\'administrateur');
		$this->assertEquals(1, $this->countReminds($ePass), 'témoin : une relance');

		$this->runAsSeller(function() use($ePass, $note) {

			$this->assertEquals([s("Décaler une livraison") => TRUE, s("Plus d'actions") => TRUE], $this->readDiscs($ePass), 'le vendeur');
			$this->assertEquals(0, $this->countReminds($ePass), 'aucune relance');
			$this->assertTrue($this->isCorrectable($ePass, 1), 'il corrige la livraison faite');
			$this->assertEquals([$note], $this->readNotes($ePass), 'le règlement se note sur la vente');

		});

		\payment\PaymentTransactionLib::updateNeverPaid(\selling\SaleLib::getById($ePass['sale']['id']));

		$this->runAsSeller(fn() => $this->assertEquals([$note], $this->readNotes($ePass), 'marqué « Ne sera pas payé », il se note encore'));

		$this->invoice($ePass);
		$this->cancelAfter($ePass, 1);
		self::setGenerated($this->getFinal($ePass));

		$this->assertEquals(['/selling/invoice:updatePayment?id='.$this->getFinal($ePass)['id'].'&new=1&origin=pass'], $this->readNotes($ePass), 'témoin : facturé, l\'administrateur le note sur la finale');
		$this->runAsSeller(fn() => $this->assertEquals([], $this->readNotes($ePass), 'facturé, le vendeur n\'a plus le geste'));

	}

	/** Trop réglé par une livraison annulée : seul l'administrateur note le remboursement, que le vendeur lit sans geste. */
	public function testSellerRefund(): void {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT]), ['startAt' => NULL] + $this->getPaid(self::TODAY));

		$this->assertTrue(DeliveryLib::cancel($this->getDelivery($ePass, 6)), 'décor : une livraison annulée');

		$read = function() use($ePass): array {

			$body = $this->renderRecord($ePass);

			return [
				str_contains($this->getRecordItems($body)[s("Règlement")], s("{value} à rembourser", \util\TextUi::money(5.0))),
				str_contains($this->getRecordBlock($body, s("Règlements")), 'href="/pass/pass:refund?id='.$ePass['id'].'"'),
			];

		};

		$this->assertEquals([TRUE, TRUE], $read(), 'témoin : l\'administrateur');
		$this->runAsSeller(fn() => $this->assertEquals([TRUE, FALSE], $read(), 'le vendeur'));

	}

	/** Réglé par la cagnotte : le vendeur la crédite depuis la fiche, comme l'administrateur. */
	public function testSellerCredit(): void {

		$ePass = $this->runOpen(fn() => $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'paymentMode' => Offer::WALLET]), ['startAt' => NULL]));

		$discs = [s("Créditer la cagnotte") => TRUE, s("Plus d'actions") => TRUE];

		$this->assertEquals($discs, $this->readDiscs($ePass), 'témoin : l\'administrateur');
		$this->runAsSeller(fn() => $this->assertEquals($discs, $this->readDiscs($ePass), 'le vendeur'));

	}

	/** Une structure école, lue par un compte qui n'en est pas membre : les dates restent, sans lien ni geste. */
	public function testReaderWithoutGesture(): void {

		$ePass = $this->subscribeLate();
		$date = mb_ucfirst(PassUi::getDate($this->getDelivery($ePass, 1)['date']));

		$read = function() use($ePass, $date): array {

			$body = $this->renderRecord($ePass);
			$rows = implode('', $this->getRecordRows($body, 'deliveries'));

			return [str_contains($rows, $date), str_contains($rows, '/livraisons/'), $this->getDiscs($body) !== [], preg_match('/ class="btn[ "]/', $body) === 1];

		};

		$this->assertEquals([TRUE, TRUE, TRUE, TRUE], $read(), 'témoin : l\'administrateur a la date, son lien et les gestes');

		// Sans build() : une structure école est posée par le groupe qui l'affilie, aucun formulaire ne propose cette valeur
		\structure\Structure::model()->update($this->eStructure, ['producerType' => \structure\Structure::SCHOOL]);

		$this->runAsReader(function() use($read) {

			$eStructure = \structure\StructureLib::getById($this->eStructure['id']);

			$this->assertEquals([TRUE, FALSE], [$eStructure->canSelling(), $eStructure->canWriteSelling()], 'témoin : le compte lit les ventes sans y écrire');
			$this->assertEquals([TRUE, FALSE, FALSE, FALSE], $read(), 'la date seule');

		});

	}

	/**
	 * La 1re livraison faite et la 2e à faire, l'exercice de leurs dates clos depuis : « Corriger » et « Marquer livrée »
	 * restent à leur place, éteints, sous leur cause.
	 */
	public function testClosedYearRefused(): void {

		$ePass = $this->subscribe($this->createOffer());

		$this->setClock($this->getDelivery($ePass, 2)['date'].' 12:00:00');
		$this->done($ePass, 1);

		$read = fn(): array => array_map(
			fn(string $row) => [preg_match('/ disabled">([^<]*)<\/a>/', $row, $gesture) === 1 ? $gesture[1] : NULL, str_contains($row, s("Exercice clos"))],
			array_slice($this->getRecordRows($this->renderRecord($ePass), 'deliveries'), 0, 2)
		);

		$this->assertEquals([[NULL, FALSE], [NULL, FALSE]], $read(), 'témoin : exercice ouvert, rien d\'éteint');

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate(self::CLOSED, \financialYear\FinancialYearLib::getAll());

		if($this->assertDecorPresent($eFinancialYear->notEmpty() and $eFinancialYear->isClosed(), 'la structure '.static::STRUCTURE.' porte un exercice clos le '.self::CLOSED) === FALSE) {
			return;
		}

		// Sans DeliveryLib : la clôture est venue après les dates prévues, que le produit refuse d'écrire après coup
		Delivery::model()->update($this->getDelivery($ePass, 1), ['date' => self::addDays(self::CLOSED, -1)]);
		Delivery::model()->update($this->getDelivery($ePass, 2), ['date' => self::CLOSED]);

		$this->assertEquals([[s("Corriger"), TRUE], [s("Marquer livrée"), TRUE]], $read(), 'exercice clos, les deux gestes sont éteints avec leur cause');

	}

	/**
	 * Deux livraisons faites, ouvert sur la seconde : le panneau propose les deux, et seule la date de la livraison choisie se
	 * poste. Ses deux boutons corrigent la date de la première, puis remettent la seconde à livrer, ce qui ferme ce panneau.
	 */
	public function testCorrectPanel(): void {

		$ePass = $this->subscribe($this->createOffer());

		$this->setClock($this->getDelivery($ePass, 1)['date'].' 12:00:00');
		$this->done($ePass, 1);
		$this->setClock($this->getDelivery($ePass, 2)['date'].' 12:00:00');
		$this->done($ePass, 2);

		$eDeliveryFirst = $this->getDelivery($ePass, 1);
		$eDeliverySecond = $this->getDelivery($ePass, 2);

		$html = $this->renderPanel('pass/delivery', 'correct', ['id' => (string)$eDeliverySecond['id']]);

		preg_match_all('/<option value="(\d+)"( selected="selected")?/', $html, $options);
		preg_match_all('/<div data-delivery="(\d+)"( class="hide")?>/', $html, $blocks);
		preg_match_all('/<input [^>]*name="date"[^>]*>/', $html, $fields);

		$this->assertEquals([(string)$eDeliveryFirst['id'] => FALSE, (string)$eDeliverySecond['id'] => TRUE], array_combine($options[1], array_map(fn(string $selected) => $selected !== '', $options[2])), 'les deux livraisons, la seconde choisie');
		$this->assertEquals([(string)$eDeliveryFirst['id'] => FALSE, (string)$eDeliverySecond['id'] => TRUE], array_combine($blocks[1], array_map(fn(string $hidden) => $hidden === '', $blocks[2])), 'la seconde seule est montrée');
		$this->assertEquals([TRUE, FALSE], array_map(fn(string $field) => str_contains($field, 'disabled'), $fields[0]), 'et sa date seule se poste');
		$this->assertEquals([2, 2], [substr_count($html, 'data-ajax-submit="/pass/delivery:doUpdateDate"'), substr_count($html, 'data-ajax-submit="/pass/delivery:doUndo" post-origin="correct"')], 'chacune a ses deux boutons');

		$dateCorrected = self::addDays($eDeliveryFirst['date'], 1);
		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doUpdateDate', 'POST', ['id' => (string)$eDeliveryFirst['id'], 'date' => $dateCorrected]));

		$this->assertTrue($action instanceof \ReloadAction, 'la date se corrige : '.json_encode($this->describeAction($action)));
		$this->assertEquals([$dateCorrected, $eDeliverySecond['date']], [$this->getDelivery($ePass, 1)['date'], $this->getDelivery($ePass, 2)['date']], 'celle de la première seule');

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'doUndo', 'POST', ['id' => (string)$eDeliverySecond['id'], 'origin' => 'correct']));
		$data = $this->getViewData($action);

		$this->assertEquals([Delivery::DONE, Delivery::PLANNED], [$this->getDelivery($ePass, 1)['status'], $this->getDelivery($ePass, 2)['status']], 'la seconde seule est de nouveau à livrer');

		// La vue lit l'origine postée, que `runPage()` a remise
		$postBefore = $_POST;
		$_POST = ['origin' => 'correct'];

		try {
			$output = new \ReflectionMethod(\View::class, 'getOutput')->invoke($this->getView('pass/delivery', 'doUndo'), $data, NULL);
		} finally {
			$_POST = $postBefore;
		}

		$this->assertTrue(in_array(['js', [['closePanel', ['#panel-pass-correct']]]], $output['__instructions'], TRUE), 'le panneau se ferme');
		$this->assertTrue(in_array(['qs', '#panel-pass-correct', [['setAttribute', ['data-close', 'reload']]]], $output['__instructions'], TRUE), 'et sa fermeture relit la fiche');

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'correct', 'GET', ['id' => (string)$eDeliverySecond['id']]));

		$this->assertEquals([\FailAction::class, ['Delivery::undo']], $this->describeAction($action), 'une livraison à faire ne se corrige pas');

	}

	// Une offre toutes les deux semaines en trois fois, rien de réglé, la 1re livraison faite et la 1re échéance passée d'un jour
	private function subscribeLate(): Pass {

		$ePass = $this->subscribe($this->createOffer(['frequency' => Offer::W2]), ['payments' => 3]);
		$date = $this->getDelivery($ePass, 1)['date'];

		$this->setClock($date.' 12:00:00');
		$this->done($ePass, 1);
		$this->setClock(self::addDays($date, 1).' 12:00:00');

		return PassLib::getById($ePass['id']);

	}

	private function done(Pass $ePass, int $position): void {
		$this->assertTrue(DeliveryLib::done($this->getDelivery($ePass, $position)), 'décor : la livraison '.$position.' faite');
	}

	private function invoice(Pass $ePass): void {
		self::createInvoices($ePass['sale']);
	}

	private function cancelAfter(Pass $ePass, int $position): void {

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => $this->getDelivery($ePass, $position)['id']
		])), 'décor : résilié après la livraison '.$position);

	}

	private function getDelivery(Pass $ePass, int $position): Delivery {
		return $this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first();
	}

	private function getFinal(Pass $ePass): \selling\Invoice {

		$eInvoice = \selling\SaleLib::getById($ePass['sale']['id'])['invoice'];

		return $eInvoice->empty() ? $eInvoice : \selling\InvoiceLib::getById($eInvoice['id'], \selling\Invoice::getSelection());

	}

	private function getPassByFinal(\selling\Invoice $eInvoice): Pass {

		$eSale = \selling\Sale::model()
			->select(['pass'])
			->whereInvoice($eInvoice)
			->get();

		return PassLib::getById($eSale['pass']['id']);

	}

	private function renderRecord(Pass $ePass): string {
		return $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']])[1];
	}

	private function readDiscs(Pass $ePass): array {
		return $this->getDiscs($this->renderRecord($ePass));
	}

	// Les adresses de tous les liens « Noter le règlement » de la fiche
	private function readNotes(Pass $ePass): array {

		// Sans `new`, l'adresse est celle de « Changer le règlement »
		preg_match_all('/href="(\/selling\/(?:sale|invoice):updatePayment\?id=\d+&new=1[^"]*)"/', $this->renderRecord($ePass), $matches);

		return $matches[1];

	}

	// Les adresses que « Plus d'actions » ouvre
	private function readMore(Pass $ePass): array {
		return array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array(self::parseRendered($this->renderRecord($ePass))->querySelectorAll('.util-record-actions .dropdown-list a[href]')));
	}

	private function getRemind(): string {
		return strip_tags(s("Envoyer la 1<sup>re</sup> relance"));
	}

	private function countReminds(Pass $ePass): int {
		return substr_count($this->renderRecord($ePass), 'data-ajax="/pass/payment:doRemind"');
	}

	// Si la livraison se corrige sur sa ligne
	private function isCorrectable(Pass $ePass, int $position): bool {
		return str_contains(implode('', $this->getRecordRows($this->renderRecord($ePass), 'deliveries')), 'href="'.DeliveryUi::urlCorrect($this->getDelivery($ePass, $position)).'"');
	}

	private static function addDays(string $date, int $days): string {
		return date('Y-m-d', strtotime($date.' '.sprintf('%+d', $days).' days'));
	}

}
?>
