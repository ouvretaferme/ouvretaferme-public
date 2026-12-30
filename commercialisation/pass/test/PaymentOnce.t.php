<?php
namespace pass;

require_once __DIR__.'/CardProviderFixture.php';

/**
 * Un abonnement réglé en une fois a une seule échéance (`Pass::isPaidOnce()`), le jour de sa première livraison :
 *
 * - la veille il est à jour, le jour même à régler, le lendemain en retard, sur sa fiche, dans la console et sur la vente
 *   de sa souscription ; réglé à l'ajout, il a sa facture finale et aucun acompte ;
 * - l'échéance suit la première livraison, décalée, reportée par une date fermée puis rouverte, ou annulée ; en plusieurs
 *   fois, les dates annoncées ne bougent pas ; à la demande, elle nait à la première livraison faite, se corrige et se
 *   retire avec elle ;
 * - facturé, l'abonnement garde le délai que le client a reçu : l'échéance recule et ne se rapproche pas, et la facture ne
 *   change pas ; créée après l'échéance sans être réglée, elle est à régler le jour de son émission ; résilié sans
 *   facture, il garde son échéance ;
 * - à dates, l'e-mail part le jour même seulement, une fois par date, et jamais pour un abonnement marqué « Ne sera pas payé » ;
 *   comme les relances, il parle de l'abonnement, sans nommer une échéance ni son rang, et ne part pas pour une échéance
 *   décalée depuis sa lecture ; réglé en partie, il dit ce qui reste à régler, et les relances aussi ;
 * - le panneau de règlement reste celui de la vente, pour tout ce qui reste dû ;
 * - une carte posée par une autre voie ne débite rien ;
 * - la veille de la distribution, la page de la date, la feuille, le fichier et la vue « Reste dû » disent la même somme,
 *   un retard compris, et la console comme la vente d'une livraison disent celle du jour ;
 * - fermer une date ne demande pas plus d'une requête de plus par abonné qu'en plusieurs fois.
 *
 * Le paiement en ligne est dans `ShopSubscribe`, la finale déjà réglée à la résiliation dans `Cancel`, la reprise
 * des abonnements sans échéance dans `PaymentOnceUpgrade`.
 *
 * L'horloge est le dimanche 29 novembre 2026, et l'offre livre six jeudis de suite, à partir du 10 décembre.
 *
 * Lancement : dev/test package=pass file=PaymentOnce
 */
class PaymentOnceTest extends DeliveryDateFixtureTest {

	const TODAY = '2026-11-29';

	// Le jeudi d'avant la date de la page
	const PAST = '2026-12-03';

	const RHYTHM = [
		'name' => 'Panier du jeudi',
		'type' => Offer::DATES,
		'deliveries' => 6,
		'frequency' => Offer::W1,
		'weekday' => 4,
		'dates' => NULL,
		'price' => 30.0,
	];

	const COUNT = [
		'name' => 'Carnet du stand',
		'type' => Offer::COUNT,
		'deliveries' => 6,
		'price' => 30.0,
	];

	public function setUp(): void {

		parent::setUp();

		CardProviderFixture::install();

		$this->setClock(self::TODAY.' 10:00:00');

	}

	public function tearDown(): void {

		CardProviderFixture::uninstall();

		parent::tearDown();

	}

	/** La veille, le jour même et le lendemain de la première livraison, rien de réglé : le même état et la même somme partout. */
	public function testStatus(): void {

		$ePass = $this->subscribeRhythm();

		$this->assertEquals([[30.0], [self::DATE]], [$this->readPaymentsWritten($ePass), $this->getDueAts($ePass)], 'une échéance, au prix entier, à la première livraison');

		$dueAt = PassUi::getPaymentDeadline(self::DATE);

		foreach([
			'la veille' => ['2026-12-09', Pass::PAYMENT_UP_TO_DATE, 0.0, 0.0, [s("Livraisons"), s("{value} à livrer", 6), '', FALSE]],
			'le jour même' => [self::DATE, Pass::PAYMENT_OWED, 30.0, 0.0, [s("Règlement"), s("{value} à régler", \util\TextUi::money(30.0)), $dueAt, TRUE]],
			'le lendemain' => ['2026-12-11', Pass::PAYMENT_LATE, 30.0, 30.0, [s("Règlement"), s("{value} en retard", \util\TextUi::money(30.0)), $dueAt, TRUE]],
		] as $case => [$date, $status, $owed, $owedLate, $headExpected]) {

			$this->setClock($date.' 12:00:00');

			$passes = [
				'la fiche' => $this->getRecordData($ePass),
				'la console' => $this->getConsoleData()->cPass[$ePass['id']],
				'la vente' => $this->getListPass($ePass['sale']),
			];

			foreach($passes as $screen => $ePassShown) {
				$this->assertEquals([$status, $owed, $owedLate], [$ePassShown->getPaymentStatus(), $ePassShown['owed'], $ePassShown['owedLate']], $case.', sur '.$screen);
			}

			$this->assertEquals($headExpected, $this->renderRecordHead($ePass)[0], $case.', la première rangée en avant de la fiche');

		}

	}

	/** Le règlement noté à l'ajout règle l'échéance, sans acompte, et la facture créée ensuite est à régler à sa date. */
	public function testPaidAtAdd(): void {

		$ePass = $this->subscribeRhythm($this->getPaid(self::TODAY));

		$this->assertEquals([self::TODAY, self::TODAY], $this->getFinalDates($ePass), 'la finale, réglée, garde la date de son émission');
		$this->assertEquals(0, \selling\Invoice::model()->whereDepositSale($ePass['sale'])->count(), 'aucune facture d\'acompte');
		$this->assertEquals([[30.0, TRUE]], $this->readPayments($ePass), 'l\'échéance est réglée');
		$this->assertEquals([Pass::PAYMENT_PAID, 0.0], $this->readOwed($ePass), 'le règlement noté une seule fois, sans trop-perçu');

	}

	/** « Décaler » la première livraison, puis la ramener à sa date : l'échéance suit dans les deux sens. */
	public function testMoveFollowed(): void {

		$ePass = $this->subscribeRhythm();

		$this->move($ePass, self::DATE, '2027-01-21');
		$this->assertEquals(['2026-12-17'], $this->getDueAts($ePass), 'la deuxième livraison est devenue la première');

		$this->move($ePass, '2027-01-21', self::DATE);
		$this->assertEquals([self::DATE], $this->getDueAts($ePass), 'ramenée, elle est de nouveau la première');

	}

	/** « Fermer la date » reporte la première livraison, « Rouvrir » la ramène. */
	public function testClosedDateFollowed(): void {

		$ePass = $this->subscribeRhythm();

		$this->assertTrue($this->closeDate($ePass['offer']), 'décor : la date fermée');
		$this->assertEquals(['2026-12-17'], $this->getDueAts($ePass), 'fermée, l\'échéance passe à la livraison suivante');

		$this->assertTrue(DeliveryLib::reopenDate($this->loadOffer($ePass['offer']), self::DATE), 'décor : la date rouverte');
		$this->assertEquals([self::DATE], $this->getDueAts($ePass), 'rouverte, l\'échéance revient');

	}

	/** « Annuler la livraison » retire la première ; « Résilier » en gardant la deuxième garde aussi la première. */
	public function testCancelFollowed(): void {

		$ePass = $this->subscribeRhythm($this->getPaid(self::TODAY));

		$this->assertTrue(DeliveryLib::cancel($this->getDeliveryAt($ePass, self::DATE)), 'décor : la première annulée');
		$this->assertEquals(['2026-12-17'], $this->getDueAts($ePass), 'annulée, l\'échéance passe à la livraison suivante');

		$ePassCanceled = $this->subscribeRhythm();

		$this->assertTrue($this->cancelAfter($ePassCanceled, '2026-12-17'), 'décor : résilié après la deuxième');
		$this->assertEquals([self::DATE], $this->getDueAts($ePassCanceled), 'résilié, l\'échéance reste à la première');

	}

	/** En trois fois, les dates annoncées à la souscription restent, quoi qu'il arrive à la première livraison. */
	public function testInstalmentsStay(): void {

		$ePass = $this->subscribeRhythm(['payments' => 3]);
		$dueAts = [self::DATE, '2026-12-24', '2027-01-07'];

		$this->assertEquals($dueAts, $this->getDueAts($ePass), 'témoin : trois échéances');

		$this->assertTrue($this->closeDate($ePass['offer']), 'décor : la date fermée');
		$this->assertEquals($dueAts, $this->getDueAts($ePass), 'la première livraison reportée');

		// La livraison du 10 a pris le 21 janvier
		$this->move($ePass, '2026-12-17', '2027-01-28');
		$this->assertEquals($dueAts, $this->getDueAts($ePass), 'puis la suivante décalée');

	}

	/**
	 * À la demande, sans livraison datée, il n'a pas d'échéance et se doit depuis l'ajout. La première « Marquer livrée » la
	 * pose ce jour-là, la correction de sa date la déplace, « Remettre à livrer » la retire, et la deuxième livraison faite
	 * ne la change pas.
	 */
	public function testCountFollowed(): void {

		$ePass = $this->subscribe($this->createOffer(self::COUNT), ['startAt' => NULL]);

		$this->assertEquals([], $this->getDueAts($ePass), 'aucune échéance avant la première livraison');
		$this->assertEquals([Pass::PAYMENT_OWED, 30.0], $this->readOwed($ePass), 'il se doit depuis l\'ajout');

		$this->setClock('2026-12-10 12:00:00');

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)[0]), 'décor : la première faite');
		$this->assertEquals([[30.0], ['2026-12-10']], [$this->readPaymentsWritten($ePass), $this->getDueAts($ePass)], 'l\'échéance nait le jour de la première livraison');

		$eDelivery = $this->getDeliveries($ePass)[0];
		$eDelivery['date'] = '2026-12-08';

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::updateDate($eDelivery)), 'décor : sa date corrigée');
		$this->assertEquals(['2026-12-08'], $this->getDueAts($ePass), 'corrigée, l\'échéance suit');
		$this->assertEquals([Pass::PAYMENT_LATE, 30.0], $this->readOwed($ePass), 'et passe en retard');

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::undo($this->getDeliveries($ePass)[0])), 'décor : remise à livrer');
		$this->assertEquals([], $this->getDueAts($ePass), 'remise à livrer, l\'échéance se retire');

		$this->setClock('2026-12-12 12:00:00');
		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)[0]), 'décor : faite de nouveau');

		$this->setClock('2026-12-14 12:00:00');
		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)[1]), 'décor : la deuxième faite');

		$this->assertEquals(['2026-12-12'], $this->getDueAts($ePass), 'la deuxième livraison ne change pas l\'échéance');

	}

	/** Résilié avant sa première livraison sans rien régler, il n'a pas de facture, et son échéance garde sa date. */
	public function testCanceledBeforeFirstDelivery(): void {

		$ePass = $this->subscribeRhythm();

		$this->assertTrue($this->cancelAfter($ePass, '2026-12-17'), 'décor : résilié après la deuxième livraison');

		$this->assertTrue(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']->empty(), 'aucune facture');
		$this->assertEquals([[10.0], [self::DATE]], [$this->readPaymentsWritten($ePass), $this->getDueAts($ePass)], 'les deux livraisons gardées, à régler à la première');

	}

	/**
	 * La facture créée après la première livraison, faite et pas réglée, est à régler le jour de son émission. Résilié
	 * ensuite, l'abonnement garde son échéance, et son retard.
	 */
	public function testFinalAfterFirstDelivery(): void {

		$ePass = $this->subscribeRhythm();

		$this->setClock(self::DATE.' 12:00:00');
		$this->assertTrue(DeliveryLib::done($this->getDeliveryAt($ePass, self::DATE)), 'décor : la première faite');

		$this->setClock('2026-12-14 12:00:00');
		self::createInvoices($ePass['sale']);
		$this->assertTrue($this->cancelAfter($ePass, self::DATE), 'décor : résilié après elle');

		$this->assertEquals(['2026-12-14', '2026-12-14'], $this->getFinalDates($ePass), 'à régler le jour de son émission');
		$this->assertEquals([self::DATE], $this->getDueAts($ePass), 'l\'abonnement garde son échéance');
		$this->assertEquals([Pass::PAYMENT_LATE, 5.0], $this->readOwed($ePass), 'et reste en retard, de la livraison faite');

	}

	/**
	 * Facturé, l'échéance recule avec la première livraison, et reste là où le client l'a reçue quand la livraison se
	 * rapproche. La facture ne bouge dans aucun des deux cas.
	 */
	public function testInvoicedNeverBroughtForward(): void {

		$ePass = $this->subscribeRhythm($this->getPaid(self::TODAY));
		$final = $this->getFinalDates($ePass);

		$this->move($ePass, self::DATE, '2027-01-21');
		$this->assertEquals([['2026-12-17'], $final], [$this->getDueAts($ePass), $this->getFinalDates($ePass)], 'livraison reculée : l\'échéance suit, pas la facture');

		$this->move($ePass, '2027-01-21', self::DATE);
		$this->assertEquals([['2026-12-17'], $final], [$this->getDueAts($ePass), $this->getFinalDates($ePass)], 'livraison rapprochée : ni l\'une ni l\'autre');

	}

	/** L'e-mail d'une échéance ne part que le jour même : une première livraison passée n'en envoie aucun. */
	public function testEmailOnTheDayOnly(): void {

		$ePass = $this->subscribeRhythm();

		foreach([
			'dix jours après' => ['2026-12-20', 0],
			'le lendemain' => ['2026-12-11', 0],
			'le jour même' => [self::DATE, 1],
		] as $case => [$date, $sent]) {

			$this->setClock($date.' 08:00:00');

			$this->assertEquals([$sent, $sent === 1], [$this->emailDue(), $this->getPayment($ePass)['emailedAt'] !== NULL], $case);

		}

	}

	/** La livraison décalée après l'e-mail du matin : un second e-mail part à la nouvelle date, une seule fois. */
	public function testEmailAfterMove(): void {

		$ePass = $this->subscribeRhythm();

		$this->setClock(self::DATE.' 08:00:00');
		$this->assertEquals(1, $this->emailDue(), 'décor : l\'e-mail du matin parti');

		$this->setClock(self::DATE.' 09:00:00');
		$this->move($ePass, self::DATE, '2027-01-21');
		$this->assertEquals(0, $this->emailDue(), 'décalée, rien ne part le jour même');

		$this->setClock('2026-12-17 08:00:00');
		$this->assertEquals([1, 0], [$this->emailDue(), $this->emailDue()], 'à la nouvelle date, un e-mail et un seul');

	}

	/** L'échéance lue par la passe du matin, puis sa livraison décalée : l'e-mail ne part pas, et la nouvelle date garde le sien. */
	public function testEmailReadBeforeMove(): void {

		$ePass = $this->subscribeRhythm();
		$ePassMoved = $this->subscribeRhythm();

		$this->setClock(self::DATE.' 08:00:00');

		$read = function(Pass $e): array {

			$e = PassLib::getById($e['id'], Pass::getSelection());
			PaymentLib::fill($e);

			$ePayment = $e['cPayment']->first();
			$ePayment['cardDebited'] = NULL;

			return [$e, $ePayment];

		};

		$email = fn(Pass $e, Payment $ePayment) => $this->runOpen(fn() => new \ReflectionMethod(PaymentLib::class, 'emailPayment')->invoke(NULL, $e, $ePayment));

		$this->assertTrue($email(...$read($ePass)), 'témoin : sans décalage, l\'e-mail part');

		$readMoved = $read($ePassMoved);
		$this->move($ePassMoved, self::DATE, '2027-01-21');

		$this->assertFalse($email(...$readMoved), 'décalée depuis, il ne part pas');

		$ePayment = $this->getPayment($ePassMoved);
		$this->assertEquals(['2026-12-17', NULL], [$ePayment['dueAt'], $ePayment['emailedAt']], 'et la nouvelle date n\'est pas notée comme envoyée');

	}

	/** Une livraison décalée pendant qu'une relance se prépare : la relance est refusée, et la nouvelle date garde la sienne. */
	public function testRemindReadBeforeMove(): void {

		$ePass = $this->subscribeRhythm();
		$ePassMoved = $this->subscribeRhythm();

		$this->setClock('2026-12-11 12:00:00');

		$remind = fn(Pass $e) => $this->describeAction($this->runOpen(fn() => $this->runPage('pass/payment', 'doRemind', 'POST', ['id' => (string)$this->getPayment($e)['id']])));

		$this->assertEquals(\ReloadAction::class, $remind($ePass)[0], 'témoin : sans décalage, la relance part');

		CardProviderFixture::$reading = fn() => $this->move($ePassMoved, self::DATE, '2027-01-21');

		$this->assertEquals([\FailAction::class, ['Payment::noReminder']], $remind($ePassMoved), 'décalée depuis, elle est refusée');

		$ePayment = $this->getPayment($ePassMoved);
		$this->assertEquals(['2026-12-17', NULL], [$ePayment['dueAt'], $ePayment['remindedAt']], 'et la nouvelle date n\'est pas notée comme relancée');

	}

	/**
	 * L'un réglé à l'ajout, l'autre marqué « Ne sera pas payé » après sa première livraison : la livraison décalée, ni l'un
	 * ni l'autre ne reçoit d'e-mail, et la commande du second ne lui réclame plus rien.
	 */
	public function testNothingClaimed(): void {

		$ePassPaid = $this->subscribeRhythm($this->getPaid(self::TODAY));
		$ePass = $this->subscribeRhythm();

		$this->setClock('2026-12-11 12:00:00');

		$this->assertEquals([[$this->getDay(self::DATE), \util\TextUi::money(30.0), s("En retard")]], $this->getCustomerRows($ePass), 'témoin : sa commande dit le retard');

		\payment\PaymentTransactionLib::updateNeverPaid(\selling\SaleLib::getById($ePass['sale']['id']));

		$this->assertEquals([], $this->getCustomerRows($ePass), 'sa commande ne le dit plus');
		$this->assertEquals([Pass::PAYMENT_NEVER_PAID, 0.0], $this->readOwed($ePass), 'rien ne reste dû');
		$this->assertEquals([Pass::PAYMENT_PAID, 0.0], $this->readOwed($ePassPaid), 'ni au réglé');

		$this->move($ePass, self::DATE, '2027-01-21');
		$this->move($ePassPaid, self::DATE, '2027-01-21');

		$this->assertEquals([['2026-12-17'], ['2026-12-17']], [$this->getDueAts($ePass), $this->getDueAts($ePassPaid)], 'décor : les deux échéances décalées');

		$this->setClock('2026-12-17 08:00:00');
		$this->assertEquals(0, $this->emailDue(), 'aucun e-mail à la nouvelle date');

	}

	/**
	 * « Noter le règlement » ouvre le panneau de la vente : le montant entier, « Ne sera pas payée », et aucune marche. Le
	 * lien de paiement et le TPE proposent le même montant. En trois fois, le panneau est celui de l'échéance.
	 */
	public function testPanel(): void {

		$read = function(Pass $ePass): array {

			$data = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/sale', 'updatePayment', 'GET', ['id' => $ePass['sale']['id'], 'new' => 1])));
			$html = new \selling\SaleUi()->updatePayment($data->e, $data->cInvoiceDeposit, $data->paymentNext, $data->paymentSteps, $data->paymentNew, $data->ePassPayment)->body;

			return [
				'amounts' => $this->readPanelAmounts($html),
				'neverPaid' => str_contains($html, ':doUpdateNeverPaid'),
				'steps' => str_contains($html, 'data-steps'),
				'next' => \payment\PaymentTransactionLib::getNextByElement(\selling\SaleLib::getById($ePass['sale']['id'])),
			];

		};

		$this->assertEquals(['amounts' => [10.0, 30.0], 'neverPaid' => FALSE, 'steps' => TRUE, 'next' => 10.0], $read($this->subscribeRhythm(['payments' => 3])), 'témoin : en trois fois, le panneau de l\'échéance');
		$this->assertEquals(['amounts' => [30.0, 30.0], 'neverPaid' => TRUE, 'steps' => FALSE, 'next' => 30.0], $read($this->subscribeRhythm()), 'en une fois, celui de la vente');

	}

	/**
	 * Une carte posée sans passer par sa page, sur un abonnement en une fois et sur un autre en trois fois : à 07:00, seul
	 * le second est débité, et seul il ouvre l'enregistrement d'une carte et la dit sur sa fiche.
	 */
	public function testCardNeverDebited(): void {

		$passes = [
			'en trois fois' => [$this->subscribeRhythm(['payments' => 3]), [\JsonAction::class], TRUE, Payment::PAID],
			'en une fois' => [$this->subscribeRhythm(), [\FailAction::class, ['Pass::card.refused']], FALSE, NULL],
		];

		foreach($passes as $case => [$ePass, $setup, $shown]) {

			// Écrit sans `PassLib::saveCard()`, qui la refuserait en une fois
			Pass::model()->update($ePass, ['cardExternalId' => 'seti_'.$ePass['id'], 'cardConsentAt' => self::TODAY.' 10:00:00']);

			$this->assertEquals($setup, $this->describeAction($this->createCardSetup($ePass)), $case.' : la page de la carte');
			$this->assertEquals($shown, array_key_exists(s("Carte"), $this->getRecordItems($this->renderRecordHead($ePass)[1])), $case.' : la rangée « Carte » de la fiche');

		}

		$this->setClock(self::DATE.' 07:00:00');

		self::runDepositsWithoutPdf($this->eStructure, fn() => $this->runOpen(fn() => PaymentLib::debitCards()));

		$this->assertEquals([10.0], CardProviderFixture::$amounts, 'un seul débit, celui de l\'échéance en trois fois');

		foreach($passes as $case => [$ePass, , , $card]) {
			$this->assertEquals($card, $this->getPayment($ePass)['card'], $case.' : le débit de l\'échéance');
		}

	}

	/**
	 * La veille au soir, quatre abonnés n'ont rien réglé : la page de la date, la feuille, le fichier et la vue « Reste dû »
	 * de cette date disent ce que chacun devra le lendemain. Deux ont commencé une semaine plus tôt : en six fois, l'un doit
	 * une échéance en retard et une de la date, et la page dit la somme des deux ; en une fois, l'autre est en retard de tout.
	 * La console, sans date, ne dit de dû que les retards.
	 */
	public function testEve(): void {

		$eOffer = $this->createOffer(self::RHYTHM);
		$eOfferLate = $this->createOffer(['name' => 'Grand panier du jeudi', 'price' => 60.0] + self::RHYTHM);

		$passes = [
			30 => $this->subscribe($eOffer, ['startAt' => self::DATE]),
			10 => $this->subscribe($eOffer, ['startAt' => self::DATE, 'payments' => 3], $this->getCustomerOther()),
			20 => $this->subscribe($eOfferLate, ['startAt' => self::PAST, 'payments' => 6], $this->createCustomer('Nadia', 'En six fois')),
			60 => $this->subscribe($eOfferLate, ['startAt' => self::PAST], $this->createCustomer('Basile', 'En une fois')),
		];

		// Ce que la page de la date et la vue disent de chacun, et la première échéance qu'il n'a pas réglée, que la vue nomme
		$expected = [
			30 => [s("{value} à régler", \util\TextUi::money(30.0)), self::DATE],
			10 => [s("{value} à régler", \util\TextUi::money(10.0)), self::DATE],
			20 => [$this->getLateShare(), self::PAST],
			60 => [s("{value} en retard", \util\TextUi::money(60.0)), self::PAST],
		];

		$cDelivery = new \Collection(array_map(fn(Pass $ePass) => $this->getDeliveryAt($ePass, self::DATE), $passes));
		$ids = $cDelivery->getIds();

		$this->setClock('2026-12-09 18:00:00');

		[$dataDate, $htmlDate] = $this->renderDate(self::DATE);
		[$dataOwed, $htmlOwed] = $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'due' => 'owed', 'date' => self::DATE]);
		$dataSheet = $this->getRemoteData($ids);
		$sheet = new DeliveryUi()->getPdf($dataSheet->eStructure, $dataSheet->date, $dataSheet->ccDelivery, $dataSheet->deliveries, $dataSheet->unpaid, $dataSheet->products, $dataSheet->cOfferClosed, FALSE);

		$this->assertEquals([0.0, 0.0, 10.0, 60.0], array_map(fn(Pass $ePass) => $this->readOwed($ePass)[1], array_values($passes)), 'témoin : la veille, seuls les retards sont dus');

		$this->assertEquals([4, 4, 4], [$dataDate->owed, $dataSheet->unpaid, $dataOwed->owed['passes']], 'la page, la feuille et la vue comptent les quatre abonnés');
		$sections = $this->getConsoleSections($htmlOwed);

		$this->assertEquals([''], array_keys($sections), 'une seule liste, et rien à venir');

		$paymentsOwed = array_combine($this->getRowUrls($htmlOwed), array_column($sections[''][1], 4));

		foreach($passes as $amount => $ePass) {

			[$payment, $dueAt] = $expected[$amount];
			$money = \util\TextUi::money((float)$amount);

			$row = self::parseRendered('<div class="'.$this->getRow($htmlDate, $cDelivery[$amount]));

			$this->assertEquals($payment, self::readElement($row->querySelector('.util-table-stack-action')), $money.' sur la page de la date');
			$this->assertTrue(str_contains($sheet, s("À régler {value}", $money)), $money.' sur la feuille');
			$this->assertEquals($payment.' '.PassUi::getPaymentDeadline($dueAt), $paymentsOwed[PassUi::url($ePass)] ?? NULL, $money.' dans la vue, avec sa première échéance');

		}

		$lines = $this->getCsvLines($ids);
		$amounts = array_values(array_filter(array_column($lines, 11), fn(mixed $amount) => $amount !== NULL));
		sort($amounts);

		// Deux produits par livraison, le reste à régler sur le premier
		$this->assertEquals(array_fill(0, 8, s("À régler")), array_column($lines, 10), 'le fichier dit les quatre à régler');
		$this->assertEquals(array_map(\util\TextUi::csvNumber(...), [10.0, 20.0, 30.0, 60.0]), $amounts, 'et les mêmes sommes');

	}

	/**
	 * Le jour de la date, la première livraison des deux mêmes abonnés est en retard, avec leur règlement. Sur la console, la
	 * livraison et le règlement se disent chacun dans sa cellule, et celui qui n'est en retard que d'une part y lit tout ce
	 * qu'il doit. La ligne de l'abonnement, dans la liste des ventes, dit la même somme.
	 */
	public function testLateShareOnRow(): void {

		$eOffer = $this->createOffer(['price' => 60.0] + self::RHYTHM);

		$ePassShare = $this->subscribe($eOffer, ['startAt' => self::PAST, 'payments' => 6]);
		$ePassLate = $this->subscribe($eOffer, ['startAt' => self::PAST], $this->getCustomerOther());

		$this->setClock(self::DATE.' 12:00:00');

		[$data, $html] = $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'tab' => 'passes']);

		$date = html_entity_decode(PassUi::getShortDate(self::PAST));
		$late = \util\TextUi::money(60.0);

		$this->assertEquals([
			'desktop' => [s("{value} en retard", $date), $this->getLateShare()],
			'phone' => [s("Livraison du {value} en retard", mb_lcfirst($date)), $this->getLateShare()],
		], $this->getStateTexts($html, $ePassShare), 'en retard d\'une part');

		$this->assertEquals([
			'desktop' => [s("{value} en retard", $date), s("{value} en retard", $late)],
			'phone' => [s("Livraison du {value} en retard", mb_lcfirst($date)), s("{value} en retard", $late)],
		], $this->getStateTexts($html, $ePassLate), 'en retard de tout');

		foreach([
			'en retard d\'une part' => [$ePassShare, $this->getLateShare()],
			'en retard de tout' => [$ePassLate, s("{value} en retard", $late)],
		] as $case => [$ePass, $payment]) {
			$this->assertEquals($payment, self::getText(PassUi::getSalePayment($data->cPass[$ePass['id']])), $case.', dans la liste des ventes');
		}

	}

	/** Sur sa commande, le client lit son échéance à venir, puis à régler, et le reste seulement quand il en a réglé une partie. */
	public function testCustomer(): void {

		$ePass = $this->subscribeRhythm();
		$left = s("Il vous reste {value} à régler.", \util\TextUi::money(20.0));
		$row = [$this->getDay(self::DATE), \util\TextUi::money(30.0)];

		$this->assertEquals([[...$row, s("À venir")]], $this->getCustomerRows($ePass, $html), 'avant sa date');
		$this->assertFalse(str_contains($html, s("Il vous reste {value} à régler.", \util\TextUi::money(30.0))), 'la ligne dit déjà le reste');
		$this->assertEquals([TRUE, FALSE], [str_contains($html, s("Échéance")), str_contains($html, s("Échéances"))], 'et le titre n\'en annonce qu\'une');

		$this->setClock(self::DATE.' 12:00:00');

		$this->assertEquals([[...$row, s("À régler")]], $this->getCustomerRows($ePass), 'le jour même');

		$this->payPart($ePass, 10.0);

		$this->assertEquals([[...$row, s("À régler")]], $this->getCustomerRows($ePass, $html), 'réglée en partie, elle reste à régler');
		$this->assertTrue(str_contains($html, $left), 'et le reste se lit dessous');

	}

	/** La relance se confirme sur la somme, et ne nomme l'échéance par son rang qu'en plusieurs fois. */
	public function testRemindConfirm(): void {

		$ePass = $this->subscribeRhythm();
		$ePassInstalments = $this->subscribeRhythm(['payments' => 3]);

		$this->setClock('2026-12-11 12:00:00');

		$customer = $this->getRecordData($ePass)['customer']->getName();
		$read = fn(Pass $e) => $this->findRendered($this->renderRecordHead($e)[1], '.util-disc-link[data-ajax="/pass/payment:doRemind"]')->getAttribute('data-confirm');

		$this->assertEquals(s("Envoyer à {customer} une première relance par e-mail pour la {rank} de {amount} ?", ['customer' => $customer, 'rank' => PassUi::getPaymentRank(1), 'amount' => \util\TextUi::money(10.0)]), $read($ePassInstalments), 'témoin : en trois fois');
		$this->assertEquals(s("Envoyer à {customer} une première relance par e-mail pour {amount} ?", ['customer' => $customer, 'amount' => \util\TextUi::money(30.0)]), $read($ePass), 'en une fois');

	}

	/** Une partie encaissée par un prestataire : l'e-mail du jour et la relance demandent ce qui manque, comme la fiche. */
	public function testEmailAfterPartialPayment(): void {

		$ePass = $this->subscribeRhythm();
		$this->payPart($ePass, 10.0);

		$this->setClock(self::DATE.' 08:00:00');

		$this->assertEquals([Pass::PAYMENT_OWED, 20.0], $this->readOwed($ePass), 'témoin : la fiche demande 20 €');

		$ePass = PassLib::getById($ePass['id'], Pass::getSelection());

		PaymentLib::fill($ePass);
		PaymentLib::fillDue($ePass);

		$ePayment = $ePass['cPayment']->first();

		foreach([
			'l\'e-mail du jour' => MailUi::getDueMail($ePass, $ePayment),
			'la relance' => MailUi::getReminderMail($ePass, $ePayment, \selling\Invoice::REMINDER_FIRST),
		] as $case => [, $text]) {
			$this->assertEquals([TRUE, FALSE], [str_contains($text, \util\TextUi::money(20.0)), str_contains($text, \util\TextUi::money(30.0))], $case.' : '.$text);
		}

	}

	/**
	 * Les deux relances envoyées depuis la fiche, après une partie encaissée par un prestataire : elles disent ce qui reste à
	 * régler. Attrape la relance qui donnerait ce reste pour le montant de l'abonnement, ou dirait que rien n'a été reçu.
	 */
	public function testRemindAfterPartialPayment(): void {

		\selling\ConfigurationLib::updateProperty($this->eStructure, 'invoiceSecondReminderDays', 15);

		$ePassPartial = $this->subscribeRhythm();
		$this->payPart($ePassPartial, 10.0);

		$cases = [
			'témoin, sans règlement' => [$this->subscribeRhythm(), 30.0],
			'réglé en partie' => [$ePassPartial, 20.0],
		];

		$dueDate = \util\DateUi::textual(self::DATE);

		foreach([
			'première' => ['2026-12-11', "Votre abonnement Panier du jeudi était à régler le ".$dueDate.", et il vous reste {left} à régler.\n\nNous vous prions de bien vouloir régulariser la situation.\n"],
			'deuxième' => ['2026-12-26', "Nous vous avons envoyé une relance le ".\util\DateUi::textual('2026-12-11')." pour votre abonnement Panier du jeudi. Il était à régler le ".$dueDate.", et il vous reste toujours {left} à régler.\n\nNous vous demandons de régler votre abonnement sans attendre.\n"],
		] as $reminder => [$date, $expected]) {

			$this->setClock($date.' 12:00:00');

			foreach($cases as $case => [$ePass, $left]) {

				$text = $this->getRemindText($ePass);

				$this->assertTrue(str_contains($text, "Bonjour,\n\n".str_replace('{left}', \util\TextUi::money($left), $expected)), $case.', la '.$reminder.' relance dit ce qui reste : '.$text);
				$this->assertEquals([FALSE, FALSE], [str_contains($text, 'd\'un montant de'), str_contains($text, 'nous n\'avons toujours pas reçu')], $case.', la '.$reminder.' relance ne donne pas ce reste pour le montant de l\'abonnement, et ne dit pas que rien n\'est reçu');

			}

		}

	}

	/**
	 * L'e-mail du jour et les deux relances parlent de l'abonnement : ni échéance, ni rang, ni liste. En trois fois, ils
	 * nomment l'échéance.
	 */
	public function testEmailTexts(): void {

		$getMails = function(Pass $ePass): array {

			$ePass = PassLib::getById($ePass['id'], Pass::getSelection());

			PaymentLib::fill($ePass);
			PaymentLib::fillDue($ePass);

			$ePayment = $ePass['cPayment']->first();
			$ePayment['remindedAt'] = '2026-12-11';

			return [
				'jour' => MailUi::getDueMail($ePass, $ePayment),
				'première relance' => MailUi::getReminderMail($ePass, $ePayment, \selling\Invoice::REMINDER_FIRST),
				'deuxième relance' => MailUi::getReminderMail($ePass, $ePayment, \selling\Invoice::REMINDER_SECOND),
			];

		};

		$ePass = $this->subscribeRhythm();
		$ePassInstalments = $this->subscribeRhythm(['payments' => 3]);

		$this->setClock(self::DATE.' 08:00:00');

		foreach($getMails($ePassInstalments) as $case => $mail) {
			$this->assertTrue(str_contains(implode(' ', $mail), '1re échéance'), 'témoin : en trois fois, '.$case);
		}

		$mails = $getMails($ePass);

		foreach($mails as $case => $mail) {
			$this->assertEquals(0, preg_match('/échéance|1re/iu', implode(' ', $mail)), $case.' : '.$mail[0].', '.$mail[1]);
		}

		$money = \util\TextUi::money(30.0);
		$dueDate = \util\DateUi::textual(self::DATE);

		$this->assertEquals('Règlement de votre abonnement Panier du jeudi', $mails['jour'][0], 'l\'objet');
		$this->assertTrue(str_contains($mails['jour'][1], 'Votre abonnement Panier du jeudi est à régler aujourd\'hui, '.PassUi::getDate(self::DATE).'. Son montant est de '.$money.'.'), $mails['jour'][1]);
		$this->assertTrue(str_contains($mails['première relance'][1], 'Votre abonnement Panier du jeudi était à régler le '.$dueDate.', et il vous reste '.$money.' à régler.'), $mails['première relance'][1]);
		$this->assertTrue(str_contains($mails['deuxième relance'][1], 'une relance le '.\util\DateUi::textual('2026-12-11').' pour votre abonnement Panier du jeudi. Il était à régler le '.$dueDate.', et il vous reste toujours '.$money.' à régler.'), $mails['deuxième relance'][1]);
		$this->assertTrue(str_contains($mails['deuxième relance'][1], "\n\nNous vous demandons de régler votre abonnement sans attendre.\nSi vous l'avez réglé entre-temps, vous pouvez ignorer cette relance.\n\n"), 'elle demande le règlement et rien de plus');
		$this->assertFalse(str_contains(implode(' ', $mails['deuxième relance']), 'répondez à ce message'), 'sans inviter à répondre');

		$this->payPart($ePass, 10.0);

		$text = $getMails($ePass)['jour'][1];

		$this->assertTrue(str_contains($text, 'Il vous reste '.\util\TextUi::money(20.0).' à régler.'), 'réglé en partie, l\'e-mail dit ce qui reste : '.$text);
		$this->assertFalse(str_contains($text, 'Son montant'), 'et plus son montant');

	}

	/**
	 * L'e-mail du jour d'une offre à dates, mot pour mot, selon la façon de régler et ce qui est déjà réglé : la phrase d'un
	 * nombre de livraisons (`PaymentCountEmail`) n'y entre pas.
	 */
	public function testDueText(): void {

		$ePass = $this->subscribeRhythm();
		$this->setClock(self::DATE.' 08:00:00');

		$structure = $this->eStructure['name'];
		$start = "Bonjour,\n\nVotre abonnement Panier du jeudi est à régler aujourd'hui, ".PassUi::getDate(self::DATE).'. ';

		foreach([
			30.0 => 'Son montant est de '.\util\TextUi::money(30.0).'.',
			12.0 => 'Il vous reste '.\util\TextUi::money(12.0).' à régler.',
		] as $missing => $amount) {

			foreach([
				[NULL, 'Vous pouvez le régler au retrait de votre panier.'],
				[Offer::DIRECT, 'Vous pouvez le régler directement avec '.$structure.'.'],
				[\payment\MethodLib::TRANSFER, 'Vous pouvez le régler par virement bancaire.'],
			] as [$way, $settle]) {

				$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());

				PaymentLib::fill($ePassRead);
				PaymentLib::fillDue($ePassRead);

				$ePassRead['paymentWay'] = $way;

				$ePayment = $ePassRead['cPayment']->first();
				$ePayment['missing'] = (float)$missing;

				[$title, $text] = MailUi::getDueMail($ePassRead, $ePayment);

				$this->assertEquals('Règlement de votre abonnement Panier du jeudi', $title);
				$this->assertEquals(
					$start.$amount."\n".$settle."\n\nIl vous reste 6 livraisons sur 6.\n\nCordialement,\n".$structure,
					trim(html_entity_decode($text, ENT_QUOTES))
				);

			}

		}

	}

	// À l'ajout, le champ « Règlement » n'annonce ses échéances qu'à partir de deux
	public function testPaymentsGroup(): void {

		$eOffer = $this->createOffer(self::RHYTHM);
		$dates = OfferLib::getDates($eOffer, self::DATE);

		$hasInfo = function(int $payments) use($eOffer, $dates): bool {

			$cPayment = PaymentLib::build(new Pass(['structure' => $this->eStructure, 'offer' => $eOffer, 'price' => 30.0, 'deliveries' => 6]), $payments, $dates);
			$this->assertEquals($payments, $cPayment->count(), 'décor : '.$payments.' échéances');

			return str_contains(new PassUi()->getPaymentsGroup(new \util\FormUi(), 6, $cPayment, FALSE), 'form-info');

		};

		$this->assertEquals([TRUE, FALSE], [$hasInfo(3), $hasInfo(1)], 'en trois fois le champ les annonce, en une fois il ne dit rien');

	}

	/**
	 * Fermer une date reporte la première livraison de chacun de ses abonnés. Comparé au même geste en trois fois, où aucune
	 * échéance ne bouge, un abonné de plus en une fois ne demande au plus qu'une requête de plus.
	 */
	public function testCloseDateQueries(): void {

		$customers = [
			$this->createCustomer('Nadia', 'Perrin'),
			$this->createCustomer('Basile', 'Renard'),
			$this->createCustomer('Odile', 'Tissot'),
			$this->createCustomer('Ferdinand', 'Vasseur'),
		];

		$count = function(int $payments, int $number) use($customers): int {

			$eOffer = $this->createOffer(['name' => 'Panier à '.$number.' abonnés, en '.$payments.' fois'] + self::RHYTHM);
			$passes = [];

			foreach(array_slice($customers, 0, $number) as $eCustomer) {
				$passes[] = $this->subscribe($eOffer, ['startAt' => self::DATE, 'payments' => $payments], $eCustomer);
			}

			$queries = $this->countQueries(fn() => $this->closeDate($eOffer));

			foreach($passes as $ePass) {
				$this->assertEquals([($payments === 1) ? '2026-12-17' : self::DATE, 0], [$this->getDueAts($ePass)[0], Delivery::model()->wherePass($ePass)->whereDate(self::DATE)->count()], 'décor : la date fermée pour les '.$number.' abonnés, en '.$payments.' fois');
			}

			return $queries;

		};

		// Une première fois sans compter : le geste y remplit les caches qui durent d'un appel à l'autre
		$count(1, 1);
		$count(3, 1);

		$addedByThree = ($count(1, 4) - $count(1, 1)) - ($count(3, 4) - $count(3, 1));

		$this->assertTrue($addedByThree <= 3, 'trois abonnés de plus en une fois : '.$addedByThree.' requêtes de plus qu\'en trois fois, trois au plus');

	}

	// 30 € pour six jeudis, le premier le 10 décembre, à une offre neuve : le client du décor peut en avoir plusieurs
	private function subscribeRhythm(array $input = []): Pass {
		return $this->subscribe($this->createOffer(self::RHYTHM), ['startAt' => self::DATE] + $input);
	}

	private function move(Pass $ePass, string $from, string $to): void {

		$eDelivery = $this->getDeliveryAt($ePass, $from);
		$eDelivery['date'] = $to;

		$this->assertTrue(DeliveryLib::move($eDelivery), 'décor : la livraison du '.$from.' passe au '.$to);

	}

	private function closeDate(Offer $eOffer): bool {

		$eOffer = $this->loadOffer($eOffer);

		return DeliveryLib::closeDate(new \Collection([$eOffer['id'] => $eOffer]), self::DATE);

	}

	// Résilié en gardant ses livraisons jusqu'à celle du `$date`
	private function cancelAfter(Pass $ePass, string $date): bool {
		return PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => NULL, 'cancelEnd' => $this->getDeliveryAt($ePass, $date)['id']]));
	}

	// Une somme qu'un prestataire a encaissée, que la garde des échéances entières ne juge pas
	private function payPart(Pass $ePass, float $amount): void {

		$cPayment = new \Collection([
			new \payment\Payment([
				'structure' => $this->eStructure,
				'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
				'amountIncludingVat' => $amount,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date(),
			])
		]);

		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePass['sale']['id']), $cPayment, collected: TRUE));

	}

	// 20 € dus, dont une échéance de 10 € en retard
	private function getLateShare(): string {
		return s("{value} à régler", \util\TextUi::money(20.0)).' '.s("dont {value} en retard", \util\TextUi::money(10.0));
	}

	/**
	 * La prochaine livraison et le règlement d'un abonné sur sa ligne de la console, à chaque largeur sans ce qu'elle masque.
	 *
	 * @return array{desktop: list<string>, phone: list<string>}
	 */
	private function getStateTexts(string $html, Pass $ePass): array {

		$hidden = [
			'desktop' => '.util-table-stack-card-only',
			'phone' => '.util-table-stack-table-only, .hide-sm-down',
		];

		return array_map(function(string $selector) use($html, $ePass): array {

			$row = $this->findRendered($html, '.pass-found a[href^="'.PassUi::url($ePass).'?"]')->closest('.util-table-row');

			foreach($row->querySelectorAll($selector) as $element) {
				$element->remove();
			}

			// Après le client, ce qui reste à livrer et l'offre
			return array_slice(array_map(self::readElement(...), iterator_to_array($row->children, FALSE)), 3, 2);

		}, $hidden);

	}

	// La relance que la fiche propose, envoyée par elle, telle que le client la reçoit en texte
	private function getRemindText(Pass $ePass): string {

		$email = $this->getCustomer()['email'];

		// La table se lit à partir de son dernier e-mail : le destinataire n'y a pas d'index
		$eEmailLast = \mail\Email::model()
			->select('id')
			->sort(['id' => SORT_DESC])
			->get();

		$this->runListened($email, function() use($ePass, &$action): void {
			$action = $this->runOpen(fn() => $this->runPage('pass/payment', 'doRemind', 'POST', ['id' => (string)$this->getPayment($ePass)['id']]));
		});

		$this->assertEquals(\ReloadAction::class, $this->describeAction($action)[0], 'la relance part');

		$cEmail = \mail\Email::model()
			->select(['id', 'text'])
			->whereId('>', $eEmailLast->empty() ? 0 : $eEmailLast['id'])
			->whereTo($email)
			->getCollection();

		$this->assertEquals(1, $cEmail->count(), 'le client reçoit un e-mail');

		return html_entity_decode($cEmail->first()['text'] ?? '', ENT_QUOTES);

	}

	private function emailDue(): int {
		return $this->runOpen(fn() => PaymentLib::emailDue());
	}

	// L'enregistrement d'une carte, ouvert par le client depuis la page de sa commande
	private function createCardSetup(Pass $ePass): \Action {

		$eUserOnline = \user\ConnectionLib::getOnline();

		try {
			\user\ConnectionLib::setOnline($this->getUser());
			return $this->runOpen(fn() => $this->runPage('pass/card', '/commande/{id}/carte/:doCreateSetup', 'POST', ['id' => (string)$ePass['sale']['id']]));
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

	}

	// L'échéance en base, la première quand il y en a plusieurs
	private function getPayment(Pass $ePass): Payment {
		return PaymentLib::getByPass($ePass)->first();
	}

	/**
	 * @return list<string>
	 */
	private function getDueAts(Pass $ePass): array {
		return array_values(PaymentLib::getByPass($ePass)->getColumn('dueAt'));
	}

	/**
	 * L'état du règlement et le reste dû que la fiche lit.
	 *
	 * @return array{0: string, 1: float}
	 */
	private function readOwed(Pass $ePass): array {

		$ePassRecord = $this->getRecordData($ePass);

		return [$ePassRecord->getPaymentStatus(), $ePassRecord->getOwedToDate()];

	}

	/**
	 * La date d'émission de la facture finale, et celle à laquelle elle est à régler.
	 *
	 * @return array{0: string, 1: string}
	 */
	private function getFinalDates(Pass $ePass): array {

		$eInvoice = \selling\SaleLib::getById($ePass['sale']['id'])['invoice'];

		$this->assertDecorPresent($eInvoice->notEmpty(), 'la facture finale');

		$eInvoice = \selling\Invoice::model()
			->select(['date', 'dueDate'])
			->whereId($eInvoice)
			->get();

		return [$eInvoice['date'], $eInvoice['dueDate']];

	}

	// L'abonnement que la liste des ventes prépare pour la vente de sa souscription
	private function getListPass(\selling\Sale $eSale): Pass {
		return $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/ventes', 'GET', ['id' => (string)$this->eStructure['id'], 'ids' => (string)$eSale['id']])))->cSale->first()['ePassSource'];
	}

	private function getCsvLines(array $ids): array {

		$action = $this->runCsv($ids);

		$this->assertTrue($action instanceof \CsvAction, get_class($action));

		return array_slice(new \ReflectionProperty(\CsvAction::class, 'lines')->getValue($action), 1);

	}

	/**
	 * Les lignes de l'échéancier sur la commande que le client ouvre : la date, le montant et l'état.
	 *
	 * @return list<list<string>>
	 */
	private function getCustomerRows(Pass $ePass, ?string &$html = NULL): array {

		$html = $this->renderCustomer($ePass)[1];

		return array_map(
			fn(\Dom\Element $row) => array_map(self::readElement(...), iterator_to_array($row->children, FALSE)),
			iterator_to_array(self::parseRendered($html)->querySelectorAll('.pass-payments .util-table-row'), FALSE)
		);

	}

	private function getDay(string $date): string {
		return \util\DateUi::numeric($date, \util\DateUi::DATE);
	}

}
?>
