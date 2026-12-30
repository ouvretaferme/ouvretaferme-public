<?php
namespace pass;

require_once __DIR__.'/CardProviderFixture.php';
require_once __DIR__.'/../../payment/test/PartnerProviderFixture.php';

/**
 * Le reste dû de la console (`PaymentLib::fillLate()`) quand l'abonné a enregistré une carte. Une échéance que la carte
 * tient (`Payment::isCardHeld()`) n'est ni à régler ni en retard :
 * - celle qu'elle débitera, la veille comme le jour même, avant et après le débit de 07:00, au jour que dit la fiche, y
 *   compris pour une carte enregistrée ce jour-là, et sur la page d'une date plus lointaine que l'horizon de la console ;
 * - celle dont le débit est en cours, ou reste sans réponse du prestataire. Derrière un débit sans réponse, et lui seul, la
 *   suivante aussi, que la carte prendra une fois la réponse connue.
 *
 * Elle redevient à régler dès que la carte ne la prend plus : débit refusé, carte retirée, carte enregistrée après sa date,
 * e-mail de l'échéance déjà parti, échéance précédente impayée, lien de paiement actif sur la vente ou sa facture. La
 * console lit les liens de tous ses abonnés à la fois : celui d'un abonné ne change rien au reste d'un autre.
 *
 * La page d'une date et la vente d'une livraison écrivent chacun de ces temps : le débit prévu, avec son jour, puis en cours,
 * à confirmer sans réponse du prestataire, et après un refus l'échéance à régler le jour même, en retard le lendemain.
 *
 * Les listes rendues disent de même le débit à confirmer et la marque « Ne sera pas payé » : la ligne de l'abonné dans
 * l'onglet « Abonnés » et sur la page de son offre, et la page de chaque date, celle d'une échéance à venir comprise.
 *
 * La fiche dit la même chose : rien de dû avant le débit, derrière un débit en cours ou sans réponse, que la ligne de
 * l'échéance nomme, et l'échéance à régler dès le refus. Sa rangée « Règlement » dit le jour du débit, puis « Débit à
 * confirmer » dès qu'il est sans réponse, ou en cours depuis la veille, puis le retard dès qu'une autre échéance l'est.
 * Marqué « Ne sera pas payé », l'abonnement le dit avant tout débit. Résilié derrière un débit sans réponse, « Noter le
 * règlement » attend, éteint, que la facture finale soit générée. De deux liens de paiement actifs sur la vente, la console
 * et la fiche lisent le même. Un lien actif suspend le débit à venir, et la rangée de la carte le dit à la place de sa date.
 *
 * « Débits à confirmer », dans la page des abonnements, réunit les débits sans réponse et ceux restés en cours depuis la
 * veille, chacun avec sa somme tant que la base la garde, hors du total à régler. Une échéance que la carte prendra derrière
 * un tel débit y est à venir sans aucun jour.
 *
 * L'offre du décor, 30 € en trois échéances de 10 €, la deuxième deux semaines après la première. Le prestataire de carte est
 * celui des tests (`CardProviderFixture`).
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=OwedCard
 */
class OwedCardTest extends PassFixtureTest {

	public function setUp(): void {

		parent::setUp();

		CardProviderFixture::install();

		// Comme `CardDebitTest::setUp()` : sans compte de paiement en ligne, un refus ne crée aucun lien
		\payment\PartnerProviderFixture::install();
		\payment\PartnerLib::clearCache();

	}

	public function tearDown(): void {

		\payment\PartnerProviderFixture::uninstall();
		\payment\PartnerLib::clearCache();
		CardProviderFixture::uninstall();

		parent::tearDown();

	}

	public function testPlanned(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$cases = [
			'la veille' => [self::addDays($dueAt, -1).' 18:30:00', $dueAt],
			'le jour même, avant le débit' => [$dueAt.' 06:30:00', $dueAt],
			'le jour même, après l\'heure du débit' => [$dueAt.' 07:30:00', self::addDays($dueAt, 1)],
		];

		foreach($cases as $case => [$datetime, $debitAt]) {

			$this->setClock($datetime);

			$ePassConsole = $this->getConsolePass($ePass);

			$this->assertOwed([0.0, 0.0, NULL], $ePassConsole, $case);

			$ePaymentNext = $ePassConsole['cPaymentNext']->first();

			$this->assertEquals([1, $debitAt], [$ePaymentNext['position'], $ePaymentNext['cardDebitAt']], $case.' : l\'échéance est à venir, avec le jour de son débit');
			$this->assertPayment(Pass::PAYMENT_DEBIT, s("Débit sur la carte le {value}", \util\DateUi::numeric($debitAt, PassUi::getDateFormat($debitAt))), $ePassConsole, $case);

			$ePassRecord = PassLib::getById($ePass['id'], Pass::getSelection());
			PassLib::fillCard($ePassRecord);

			$this->assertEquals($debitAt, $ePassRecord['cardNextAt'], $case.' : le même jour que sur la fiche');

		}

	}

	/**
	 * 30 € en deux échéances, la première réglée à la souscription, la seconde six semaines après, le 19 janvier. La page de
	 * cette date, ouverte le 5 décembre, lit déjà son débit ; la console, qui s'arrête à trente jours, pas encore.
	 */
	public function testPlannedAhead(): void {

		$this->setClock('2026-12-05 12:00:00');

		$ePass = $this->subscribe($this->createOffer(['deliveries' => 12]), ['payments' => 2] + $this->getPaid('2026-12-05'), invoiced: FALSE);
		$this->saveCard($ePass);

		$date = $this->getPayment($ePass, 2)['dueAt'];

		$this->assertDecorPresent($date > PassSetting::getHorizon(), 'une échéance au-delà de l\'horizon de la console');

		$read = function(?string $date) use($ePass): Pass {

			$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
			PaymentLib::fillLate(new \Collection([new \Collection([$ePass['id'] => $ePassRead])]), $date);

			return $ePassRead;

		};

		$ePassDate = $read($date);

		$this->assertEquals([Pass::PAYMENT_DEBIT, 0.0], [$ePassDate->getPaymentStatus($date), $ePassDate->getOwedOn($date)], 'la carte prendra l\'échéance, hors du reste dû');
		$this->assertEquals(s("Débit sur la carte le {value}", \util\DateUi::numeric($date, PassUi::getDateFormat($date))), strip_tags(PassUi::getPaymentCell($ePassDate, $date)), 'au jour de la date');

		$this->assertEquals(Pass::PAYMENT_UP_TO_DATE, $read(NULL)->getPaymentStatus(), 'témoin : sans date, le débit n\'est pas lu');

	}

	// La réponse peut arriver toute la journée où le débit est parti. Passé minuit, il est à confirmer
	public function testProcessing(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->debitWith($ePass, $dueAt, PassCardLib::WAITING, Payment::PROCESSING);

		foreach([
			'le jour même' => [$dueAt.' 23:55:00', NULL, Pass::PAYMENT_DEBIT, s("Débit en cours sur la carte")],
			'le lendemain' => [self::addDays($dueAt, 1).' 00:05:00', 1, Pass::PAYMENT_UNCONFIRMED, s("Débit à confirmer")],
		] as $case => [$datetime, $position, $status, $text]) {

			$this->setClock($datetime);

			$ePassConsole = $this->getConsolePass($ePass);

			$this->assertOwed([0.0, 0.0, NULL], $ePassConsole, 'débit en cours, '.$case);
			$this->assertEquals($position, $ePassConsole['ePaymentToConfirm']['position'] ?? NULL, 'débit en cours, '.$case.' : l\'échéance à confirmer');
			$this->assertPayment($status, $text, $ePassConsole, 'débit en cours, '.$case);

		}

	}

	// Sans réponse du prestataire, l'échéance n'est pas réclamée, et la suivante non plus le jour venu : la carte la prendra
	// une fois la réponse connue
	public function testUnknown(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->debitWith($ePass, $dueAt, PassCardLib::UNKNOWN, Payment::UNKNOWN);

		foreach(['le jour même' => $dueAt, 'le lendemain' => self::addDays($dueAt, 1), 'le jour de la 2e' => $this->getPayment($ePass, 2)['dueAt']] as $case => $date) {

			$this->setClock($date.' 12:00:00');

			$ePassConsole = $this->getConsolePass($ePass);

			$this->assertOwed([0.0, 0.0, NULL], $ePassConsole, 'débit sans réponse, '.$case);
			$this->assertEquals(1, $ePassConsole['ePaymentToConfirm']['position'] ?? NULL, 'débit sans réponse, '.$case.' : l\'échéance à confirmer');
			$this->assertTrue($ePassConsole['ePaymentToConfirm']->isCardHeld(), 'débit sans réponse, '.$case.' : la carte tient l\'échéance');
			$this->assertEquals([2, 3], $ePassConsole['cPaymentNext']->getColumn('position'), 'débit sans réponse, '.$case.' : elle n\'est pas parmi celles à venir');
			$this->assertPayment(Pass::PAYMENT_UNCONFIRMED, s("Débit à confirmer"), $ePassConsole, 'débit sans réponse, '.$case);

		}

	}

	public function testConsoleUnknown(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->assertEquals([], $this->getConsoleData()->cPassDebit->getIds(), 'témoin : la veille du débit, rien à confirmer');

		$this->debitWith($ePass, $dueAt, PassCardLib::UNKNOWN, Payment::UNKNOWN);

		$this->assertDebits([$ePass['id']], $dueAt, 'sans réponse, le jour même');
		$this->assertDebits([$ePass['id']], self::addDays($dueAt, 1), 'sans réponse, le lendemain');

	}

	// La réponse peut arriver toute la journée : un débit en cours n'est à confirmer que s'il est parti la veille ou avant
	public function testConsoleProcessing(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->debitWith($ePass, $dueAt, PassCardLib::WAITING, Payment::PROCESSING);

		$this->assertDebits([], $dueAt, 'en cours, parti le matin même');
		$this->assertDebits([$ePass['id']], self::addDays($dueAt, 1), 'en cours, parti la veille');

	}

	/** Deux abonnés dont le débit est resté sans réponse : la vue dit, pour chacun, l'offre, le jour du débit et sa somme. */
	public function testDebitsView(): void {

		$this->setClock('2026-12-05 12:00:00');

		$customers = [$this->getCustomer(), $this->getCustomerOther()];
		$passes = [
			$this->subscribe($this->createOffer(), ['startAt' => '2026-12-08', 'payments' => 3], $customers[0]),
			$this->subscribe($this->createOffer(['name' => 'Grand panier', 'price' => 60.0]), ['startAt' => '2026-12-08', 'payments' => 3], $customers[1]),
		];

		$this->setClock('2026-12-07 18:00:00');

		foreach($passes as $ePass) {
			$this->saveCard($ePass);
		}

		$this->debitWith($passes[0], '2026-12-08', PassCardLib::UNKNOWN, Payment::UNKNOWN);
		$this->assertEquals(Payment::UNKNOWN, $this->getPayment($passes[1], 1)['card'], 'décor : le second débit aussi');

		$this->setClock('2026-12-10 12:00:00');

		$date = mb_ucfirst(PassUi::getDate('2026-12-08'));

		$html = $this->renderDue('debits');

		$this->assertEquals([
			'' => [NULL, [
				[$customers[0]->getName(), 'Panier du décor', $date, \util\TextUi::money(10.0)],
				[$customers[1]->getName(), 'Grand panier', $date, \util\TextUi::money(20.0)],
			]]
		], $this->getConsoleSections($html), 'chaque débit sur sa ligne');
		$this->assertEquals([\util\TextUi::money(30.0), '2 abonnements', '', TRUE], $this->getConsoleViews($html)[s("Débits à confirmer")] ?? NULL, 'et leur somme sur la tuile');

		// Résilié sans livraison faite, il ne doit rien : la base ne garde pas la somme demandée à la carte
		$this->assertTrue(PassLib::cancel(new Pass(['id' => $passes[0]['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => 0])), 'décor : le premier résilié');

		$html = $this->renderDue('debits');

		$this->assertEquals([
			'' => [NULL, [
				[$customers[0]->getName().' '.lcfirst(PassUi::p('status')->values[Pass::CANCELED]), 'Panier du décor', $date, ''],
				[$customers[1]->getName(), 'Grand panier', $date, \util\TextUi::money(20.0)],
			]]
		], $this->getConsoleSections($html), 'la somme inconnue manque à sa ligne');

		$getOffers = fn(array $input): array => array_column($this->getConsoleSections($this->renderDue('debits', $input))[''][1] ?? [], 1);

		$this->assertEquals([['Panier du décor'], ['Grand panier'], ['Grand panier'], []], [
			$getOffers(['filter' => 'canceled']),
			$getOffers(['filter' => 'running']),
			$getOffers(['offers' => (string)$passes[1]['offer']['id']]),
			$getOffers(['filter' => 'closed']),
		], 'croisés avec un état ou une offre, les débits de ceux qui y répondent');

		$this->assertEquals([\util\TextUi::money(20.0), '2 abonnements', '', TRUE], $this->getConsoleViews($html)[s("Débits à confirmer")] ?? NULL, 'et la tuile compte l\'autre');

	}

	/**
	 * Derrière un débit sans réponse, la carte prendra la 2e et la 3e échéance une fois la réponse connue, et aucun jour ne se
	 * sait d'avance : leurs lignes le disent, la 2e à venir comme le jour venu, au lieu d'une date que la carte ne tiendra pas.
	 */
	public function testNextRetained(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$secondAt = $this->getPayment($ePass, 2)['dueAt'];
		$getDates = fn(): array => array_column(array_values($this->readView('owed'))[0][1] ?? [], 2);
		$getDebit = fn(string $date): string => mb_ucfirst(PassUi::getDate($date)).' '.s("échéance du {value}", PassUi::getDate($date)).' '.s("Débit sur la carte le {value}", \util\DateUi::numeric($date, PassUi::getDateFormat($date)));

		$this->assertEquals([$getDebit($dueAt), $getDebit($secondAt), $getDebit($this->getPayment($ePass, 3)['dueAt'])], $getDates(), 'témoin : avant tout débit, chaque échéance dit sa date et le jour de son débit');

		$this->debitWith($ePass, $dueAt, PassCardLib::UNKNOWN, Payment::UNKNOWN);

		foreach(['le lendemain' => self::addDays($dueAt, 1), 'le jour de la 2e' => $secondAt] as $case => $date) {

			$this->setClock($date.' 12:00:00');

			$this->assertEquals(array_fill(0, 2, s("Après la confirmation du débit précédent")), $getDates(), $case);

		}

	}

	// Refusé le matin, le débit rend l'échéance à l'abonné le jour même, en retard le lendemain ; la suivante, que la carte ne
	// prend pas tant que la première est impayée, s'y ajoute à sa date
	public function testFailed(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->debitWith($ePass, $dueAt, PassCardLib::FAILED, Payment::FAILED);

		$this->setClock($dueAt.' 12:00:00');

		$ePassConsole = $this->getConsolePass($ePass);

		$this->assertTrue($ePassConsole->hasCard(), 'témoin : un premier refus garde la carte');
		$this->assertOwed([10.0, 0.0, NULL], $ePassConsole, 'débit refusé, le jour même');
		$this->assertPayment(Pass::PAYMENT_OWED, s("{value} à régler", \util\TextUi::money(10.0)), $ePassConsole, 'débit refusé, le jour même');

		$this->setClock(self::addDays($dueAt, 1).' 06:30:00');

		$ePassConsole = $this->getConsolePass($ePass);

		$this->assertOwed([10.0, 10.0, $dueAt], $ePassConsole, 'débit refusé, le lendemain');
		$this->assertPayment(Pass::PAYMENT_LATE, s("{value} en retard", \util\TextUi::money(10.0)), $ePassConsole, 'débit refusé, le lendemain');

		$this->setClock($this->getPayment($ePass, 2)['dueAt'].' 06:30:00');
		$this->assertOwed([20.0, 10.0, $dueAt], $this->getConsolePass($ePass), 'une échéance précédente impayée, le jour de la 2e');

	}

	/** L'échéance que la carte débitera : la fiche ne la réclame ni la veille ni à son jour, et sa ligne dit le jour du débit. */
	public function testRecordPlanned(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		foreach([
			'la veille' => [self::addDays($dueAt, -1).' 18:30:00', $dueAt],
			'le jour même, avant le débit' => [$dueAt.' 06:30:00', $dueAt],
			'le jour même, après l\'heure du débit' => [$dueAt.' 07:30:00', self::addDays($dueAt, 1)],
		] as $case => [$datetime, $debitAt]) {

			$this->setClock($datetime);

			$body = $this->renderRecordHead($ePass)[1];
			$debit = 'Débit sur la carte le '.\util\DateUi::numeric($debitAt, PassUi::getDateFormat($debitAt));

			$this->assertEquals([$debit.' En 3 fois, rien de réglé', FALSE], $this->describePayment($body), $case.' : le règlement dit le débit, sans rien réclamer');
			$this->assertEquals([TRUE, FALSE, FALSE], $this->findInPayments($body, lcfirst($debit)), $case.' : la ligne de l\'échéance aussi, et elle seule');
			$this->assertEquals(0.0, $this->getConsolePass($ePass)['owed'], $case.' : la console ne compte rien');

		}

	}

	public function testRecordProcessing(): void {
		$this->assertRecordAwaited(PassCardLib::WAITING, Payment::PROCESSING);
	}

	public function testRecordUnknown(): void {
		$this->assertRecordAwaited(PassCardLib::UNKNOWN, Payment::UNKNOWN);
	}

	/**
	 * Le débit sans réponse se règle au pied des règlements, et de là seulement. La carte retirée et la 2e échéance passée,
	 * les deux valent ensemble : la rangée « Règlement » dit le retard, le débit reste sur sa ligne, et le geste ne se répète
	 * pas.
	 */
	public function testRecordUnknownThenLate(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->debitWith($ePass, $dueAt, PassCardLib::UNKNOWN, Payment::UNKNOWN);
		$this->setClock($dueAt.' 12:00:00');

		$note = '/selling/sale:updatePayment?id='.$ePass['sale']['id'].'&new=1&origin=pass';
		$count = fn(string $html) => array_map(fn(string $part) => substr_count($part, $note), [$this->getRecordBlock($html, s("Règlements")), $html]);

		$this->assertEquals([1, 1], $count($this->renderRecordHead($ePass)[1]), 'le débit sans réponse : son geste, et lui seul');

		$this->assertTrue(PassLib::stopCard(PassLib::getById($ePass['id'], Pass::getSelection())), 'décor : la carte est retirée');

		$dueSecond = $this->getPayment($ePass, 2)['dueAt'];
		$this->setClock(self::addDays($dueSecond, 1).' 12:00:00');

		[$head, $body] = $this->renderRecordHead($ePass);

		$this->assertEquals([s("Règlement"), s("{value} en retard", \util\TextUi::money(10.0)), PassUi::getPaymentDeadline($dueSecond), TRUE], $head, 'la 2e échéance passée : la fiche la demande, sans celle du débit');
		$this->assertEquals([[TRUE, FALSE, FALSE], [FALSE, TRUE, FALSE]], [$this->findInPayments($body, s("Débit à confirmer")), $this->findInPayments($body, s("En retard"))], 'chacune sur sa ligne');
		$this->assertEquals([1, 1], $count($body), 'et un seul geste');

	}

	/**
	 * Un débit resté sans réponse, la carte retirée, puis facturé et résilié après la 1re livraison, sa facture en création :
	 * « Noter le règlement » est éteint, avec sa raison. Générée, il mène à elle.
	 */
	public function testRecordUnknownInvoiceWaiting(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->debitWith($ePass, $dueAt, PassCardLib::UNKNOWN, Payment::UNKNOWN);
		$this->setClock($dueAt.' 12:00:00');

		$eDelivery = $this->getDeliveries($ePass)->first();

		$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : la 1re livraison faite');
		$this->assertTrue($this->runOpen(fn() => PassLib::stopCard(PassLib::getById($ePass['id'], Pass::getSelection()))), 'décor : la carte retirée');
		self::createInvoices($ePass['sale']);
		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => $eDelivery['id']])), 'décor : résilié après elle');

		$eInvoice = \selling\InvoiceLib::getById(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']['id'], \selling\Invoice::getSelection());

		$read = function() use($ePass, $eInvoice): array {

			$block = $this->getRecordBlock($this->renderRecordHead($ePass)[1], s("Règlements"));

			return [
				str_contains($block, 'disabled">'.s("Noter le règlement").'<'),
				str_contains($block, '>'.s("Facture en cours de création").'<'),
				str_contains($block, '/selling/invoice:updatePayment?id='.$eInvoice['id'].'&new=1&origin=pass')
			];

		};

		$this->assertEquals(\selling\Invoice::CONFIRMED, $eInvoice['status'], 'témoin : la finale attend sa génération');
		$this->assertEquals([TRUE, TRUE, FALSE], $read(), 'en création, le bouton est éteint, avec sa raison');

		self::setGenerated($eInvoice);

		$this->assertEquals([FALSE, FALSE, TRUE], $read(), 'générée, le règlement se note sur elle');

	}

	/**
	 * Un débit resté sans réponse, la carte retirée, puis facturé : la relance de la facture ne réclame pas l'échéance que la
	 * carte a peut-être payée. La 2e échéance passée, elle réclame celle-là, puis la 2e et la 3e une fois toutes passées. La
	 * liste des factures n'y voit pas de retard non plus, et n'annonce pas une échéance déjà passée.
	 */
	public function testInvoiceRemindUnknown(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->debitWith($ePass, $dueAt, PassCardLib::UNKNOWN, Payment::UNKNOWN);
		$this->setClock($dueAt.' 12:00:00');

		$this->assertTrue(DeliveryLib::done($this->getDeliveries($ePass)->first()), 'décor : la 1re livraison faite');
		$this->assertTrue($this->runOpen(fn() => PassLib::stopCard(PassLib::getById($ePass['id'], Pass::getSelection()))), 'décor : la carte retirée');
		self::createInvoices($ePass['sale']);

		$invoiceId = \selling\SaleLib::getById($ePass['sale']['id'])['invoice']['id'];
		self::setGenerated(\selling\InvoiceLib::getById($invoiceId, \selling\Invoice::getSelection()));

		$dueSecond = $this->getPayment($ePass, 2)['dueAt'];
		$dueThird = $this->getPayment($ePass, 3)['dueAt'];

		$read = function(string $day) use($invoiceId): array {

			$this->setClock($day.' 12:00:00');

			$eInvoice = \selling\InvoiceLib::getById($invoiceId);
			\selling\InvoiceLib::fillPassLate(new \Collection([$eInvoice]));

			return [$eInvoice->getPendingReminder(), $eInvoice->getPassLate()['amount'], $eInvoice->getLateDays()];

		};

		$this->assertEquals([NULL, 0.0, NULL], $read(self::addDays($dueAt, 1)), 'le lendemain du débit : ni relance ni retard');
		$this->assertEquals([\selling\Invoice::REMINDER_FIRST, 10.0, 1], $read(self::addDays($dueSecond, 1)), 'la 2e échéance passée, sans celle du débit');
		$this->assertEquals([\selling\Invoice::REMINDER_FIRST, 20.0, 15], $read(self::addDays($dueThird, 1)), 'la 3e passée, toujours sans elle');

		$this->setClock(self::addDays($dueAt, 1).' 12:00:00');

		$readList = fn(): string => self::readRendered($this->renderView('selling/index', '/ferme/{id}/factures', ['id' => (string)$this->eStructure['id'], 'ids' => (string)$invoiceId])[1]);

		$this->assertTrue(str_contains($readList(), 'Échoit le '), 'le lendemain du débit, la liste annonce l\'échéance à venir');

		// Sans build() : le jour de la seule échéance que la carte tient, comme pour un abonnement en une fois
		\selling\Invoice::model()->whereId($invoiceId)->update(['dueDate' => $dueAt]);

		$text = $readList();
		$this->assertEquals([FALSE, FALSE], [str_contains($text, 'Échoit le '), str_contains($text, 'jour de retard')], 'l\'échéance de la facture passée elle aussi, la liste ne dit ni qu\'elle échoit ni un retard');

	}

	public function testRecordFailed(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->debitWith($ePass, $dueAt, PassCardLib::FAILED, Payment::FAILED);
		$this->setClock($dueAt.' 12:00:00');

		[$head, $body] = $this->renderRecordHead($ePass);

		$this->assertEquals([s("Règlement"), s("{value} à régler", \util\TextUi::money(10.0)), PassUi::getPaymentDeadline($dueAt), TRUE], $head, 'débit refusé : la fiche demande l\'échéance');
		$this->assertEquals(10.0, $this->getConsolePass($ePass)['owed'], 'débit refusé : la console aussi');

		$refused = s("Débit refusé, {value}", mb_strtolower(PaymentUi::p('cardFailure')->values[Payment::DECLINED]));

		$this->assertEquals([TRUE, FALSE, FALSE], $this->findInPayments($body, $refused), 'débit refusé : la ligne de l\'échéance le dit, et elle seule');

	}

	// Marqué « Ne sera pas payé » pendant que son débit attend une réponse : la fiche dit cette marque, et ne demande plus ni
	// les échéances ni de confirmer le débit
	public function testRecordNeverPaid(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->debitWith($ePass, $dueAt, PassCardLib::UNKNOWN, Payment::UNKNOWN);
		$this->setClock($dueAt.' 12:00:00');

		\payment\PaymentTransactionLib::updateNeverPaid(\selling\SaleLib::getById($ePass['sale']['id']));

		$this->assertTrue($this->getPayment($ePass, 1)->isCardAwaited(), 'témoin : le débit attend encore sa réponse');

		$body = $this->renderRecordHead($ePass)[1];

		$status = \payment\PaymentTransactionUi::getPaymentStatusLabel(\selling\Sale::NEVER_PAID, isRefund: FALSE);

		$this->assertEquals([$status.' En 3 fois, rien de réglé', FALSE], $this->describePayment($body), 'le règlement dit la marque, sans rien réclamer');
		$this->assertEquals([], $this->getRecordRows($body, 'payments'), 'et aucune échéance n\'est réclamée');

	}

	/**
	 * Le débit de la 1re échéance est resté sans réponse. Les listes demandent de le confirmer, la page de la date où tombe la
	 * 2e échéance aussi : la carte garde celle-ci, et le client ne la règlera pas en prenant son panier.
	 */
	public function testListsUnconfirmed(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$dates = [$dueAt, $this->getPayment($ePass, 2)['dueAt']];

		$this->assertEquals(array_fill(0, 4, 'Débit sur la carte le '.\util\DateUi::numeric($dueAt, PassUi::getDateFormat($dueAt))), $this->readLists($ePass, $dates), 'témoin : la veille, elles disent le jour du débit');

		$this->debitWith($ePass, $dueAt, PassCardLib::UNKNOWN, Payment::UNKNOWN);
		$this->setClock($dueAt.' 12:00:00');

		$this->assertEquals(array_fill(0, 4, 'Débit à confirmer'), $this->readLists($ePass, $dates), 'sans réponse, elles demandent de le confirmer');

	}

	/** Sans carte, la 1re échéance est du jour et la 2e à venir. Une fois la vente marquée, aucune liste ne les réclame. */
	public function testListsNeverPaid(): void {

		$ePass = $this->subscribeInstalments();
		$dates = [$this->getPayment($ePass, 1)['dueAt'], $this->getPayment($ePass, 2)['dueAt']];

		$this->setClock($dates[0].' 12:00:00');

		$this->assertEquals(['10,00 € à régler', '10,00 € à régler', '10,00 € à régler', '20,00 € à régler'], $this->readLists($ePass, $dates), 'témoin : l\'échéance du jour, et les deux à la date de la 2e');

		\payment\PaymentTransactionLib::updateNeverPaid(\selling\SaleLib::getById($ePass['sale']['id']));

		$this->assertEquals(array_fill(0, 4, 'Ne sera pas payé'), $this->readLists($ePass, $dates), 'marqué, elles disent la marque');

	}

	/**
	 * Ce que dit le règlement de l'abonné sur sa ligne de l'onglet « Abonnés », sur celle de la page de son offre, puis sur
	 * celle de la page de chaque date.
	 *
	 * @return list<string>
	 */
	private function readLists(Pass $ePass, array $dates): array {

		$id = (string)$this->eStructure['id'];

		// Le règlement est la cellule de rang `$column` de la ligne qui ouvre la fiche
		$read = fn(string $page, string $name, array $input, int $column): string => self::readRendered(
			$this->findRendered($this->renderView($page, $name, ['id' => $id] + $input)[1], '.util-table-row:has(a[href^="'.PassUi::url($ePass).'?"])')->children[$column]->innerHTML
		);

		return [
			$read('pass/index', '/ferme/{id}/abonnements', ['tab' => 'passes'], 4),
			$read('pass/index', '/ferme/{id}/abonnements/offre/{offer}', ['offer' => (string)$ePass['offer']['id']], 3),
			...array_map(fn(string $date) => $read('pass/delivery', '/ferme/{id}/abonnements/livraisons/{date}', ['structure' => $id, 'date' => $date], 3), $dates),
		];

	}

	public function testStopped(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->assertTrue(PassLib::stopCard(PassLib::getById($ePass['id'], Pass::getSelection())), 'décor : la carte est retirée la veille');

		$this->setClock($dueAt.' 06:30:00');
		$this->assertOwed([10.0, 0.0, NULL], $this->getConsolePass($ePass), 'carte retirée la veille');

	}

	// La carte ne prend que les échéances depuis le jour de son enregistrement. Avant l'heure du débit, elle prendrait encore
	// celle de la veille
	public function testSavedAfterDue(): void {

		$ePass = $this->subscribeInstalments();
		$dueAt = $this->getPayment($ePass, 1)['dueAt'];

		$this->setClock(self::addDays($dueAt, 1).' 06:30:00');
		$this->saveCard($ePass);

		$ePassConsole = $this->getConsolePass($ePass);

		$this->assertTrue($ePassConsole->hasCard(), 'témoin : la carte est enregistrée');
		$this->assertOwed([10.0, 10.0, $dueAt], $ePassConsole, 'carte enregistrée le lendemain de l\'échéance');

	}

	// Enregistrée le jour même de l'échéance, la carte la débite le matin même, ou le lendemain une fois l'heure du débit
	// passée
	public function testSavedOnDueDay(): void {

		foreach(['avant l\'heure du débit' => ['06:30:00', 0], 'après l\'heure du débit' => ['07:30:00', 1]] as $case => [$time, $days]) {

			$ePass = $this->subscribeInstalments();
			$dueAt = $this->getPayment($ePass, 1)['dueAt'];

			$this->setClock($dueAt.' '.$time);
			$this->assertOwed([10.0, 0.0, NULL], $this->getConsolePass($ePass), 'témoin, sans carte, '.$case);

			$this->saveCard($ePass);

			$ePassConsole = $this->getConsolePass($ePass);

			$this->assertOwed([0.0, 0.0, NULL], $ePassConsole, 'carte enregistrée le jour même, '.$case);

			$ePaymentNext = $ePassConsole['cPaymentNext']->first();

			$this->assertEquals([1, self::addDays($dueAt, $days)], [$ePaymentNext['position'], $ePaymentNext['cardDebitAt']], 'carte enregistrée le jour même, '.$case.' : le jour de son débit');

		}

	}

	// L'e-mail de l'échéance a demandé à l'abonné de la régler : la carte enregistrée ensuite, le même jour, ne la prend pas
	public function testEmailed(): void {

		$ePass = $this->subscribeInstalments();
		$dueAt = $this->getPayment($ePass, 1)['dueAt'];

		$this->setClock($dueAt.' 08:00:00');
		$this->runListened($ePass['customer']['email'], fn() => $this->runOpen(fn() => PaymentLib::emailDue()));

		$this->assertDiffer(NULL, $this->getPayment($ePass, 1)['emailedAt'], 'décor : l\'e-mail de l\'échéance est parti');

		$this->setClock($dueAt.' 10:00:00');
		$this->saveCard($ePass);

		$ePassConsole = $this->getConsolePass($ePass);

		$this->assertTrue($ePassConsole->hasCard(), 'témoin : la carte est enregistrée');
		$this->assertOwed([10.0, 0.0, NULL], $ePassConsole, 'e-mail de l\'échéance parti');

	}

	// Un lien clos ne se règle plus : la carte reprend l'échéance
	public function testLinked(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->setClock($dueAt.' 06:30:00');
		$this->assertOwed([0.0, 0.0, NULL], $this->getConsolePass($ePass), 'témoin, sans lien');

		$eLink = $this->createLink($ePass, 10.0, self::addDays($dueAt, 10));

		$this->assertOwed([10.0, 0.0, NULL], $this->getConsolePass($ePass), 'lien de paiement actif sur la vente');

		foreach(['désactivé' => \payment\Link::INACTIVE, 'expiré' => \payment\Link::EXPIRED] as $case => $status) {

			// Écrit sans build() : seul compte que le lien soit clos
			\payment\Link::model()->update($eLink, ['status' => $status]);

			$this->assertOwed([0.0, 0.0, NULL], $this->getConsolePass($ePass), 'lien de paiement '.$case);

		}

	}

	/**
	 * Un lien de paiement actif sur la facture finale empêche le débit comme celui de la vente : la console réclame la
	 * 3e échéance le jour même, et la rend à la carte une fois le lien clos. Un autre abonné au même point, sans lien, ne
	 * voit rien changer.
	 */
	public function testLinkedInvoice(): void {

		[$ePass, $dueAt] = $this->subscribeInvoiced();
		[$ePassOther] = $this->subscribeInvoiced($this->getCustomerOther());

		$eInvoice = \selling\SaleLib::getById($ePass['sale']['id'])['invoice'];
		$eLink = $this->createLink($ePass, 10.0, self::addDays($dueAt, 10), $eInvoice);

		$this->setClock($dueAt.' 06:30:00');

		$this->assertOwed([10.0, 0.0, NULL], $this->getConsolePass($ePass), 'lien de paiement actif sur la facture');
		$this->assertOwed([0.0, 0.0, NULL], $this->getConsolePass($ePassOther), 'l\'autre abonné, sans lien');

		// Écrit sans build() : seul compte que le lien soit clos
		\payment\Link::model()->update($eLink, ['status' => \payment\Link::INACTIVE]);

		$this->assertOwed([0.0, 0.0, NULL], $this->getConsolePass($ePass), 'témoin, lien de la facture clos');

	}

	/**
	 * La rangée de la carte dit le débit suspendu tant qu'un lien de paiement est actif, sur la vente ou sur la finale, et
	 * redonne sa date une fois le lien clos. Marqué « Ne sera pas payé », l'abonnement n'a aucun débit à suspendre.
	 */
	public function testRecordSuspended(): void {

		foreach(['sur la vente' => FALSE, 'sur la facture' => TRUE] as $case => $invoiced) {

			[$ePass, $dueAt] = $invoiced ? $this->subscribeInvoiced($this->getCustomerOther()) : $this->subscribeWithCard();

			$planned = [TRUE, FALSE];

			$this->assertEquals($planned, $this->readCardRow($ePass, $dueAt), $case.', témoin sans lien : la rangée donne la date du débit');

			$eLink = $this->createLink($ePass, 10.0, self::addDays($dueAt, 10), $invoiced ? \selling\SaleLib::getById($ePass['sale']['id'])['invoice'] : new \selling\Invoice());

			$this->assertEquals([FALSE, TRUE], $this->readCardRow($ePass, $dueAt), $case.', lien actif : elle dit le débit suspendu');

			// Écrit sans build() : seul compte que le lien soit clos
			\payment\Link::model()->update($eLink, ['status' => \payment\Link::INACTIVE]);

			$this->assertEquals($planned, $this->readCardRow($ePass, $dueAt), $case.', lien clos : elle redonne la date');

		}

		[$ePass, $dueAt] = $this->subscribeWithCard();
		$this->createLink($ePass, 10.0, self::addDays($dueAt, 10));

		\payment\PaymentTransactionLib::updateNeverPaid(\selling\SaleLib::getById($ePass['sale']['id']));

		$this->assertEquals([FALSE, FALSE], $this->readCardRow($ePass, $dueAt), 'ne sera pas payé : ni date ni suspension');

	}

	/**
	 * Le lien n'est pour rien dans l'arrêt des débits derrière une échéance que la carte ne prend pas : la fiche ne les dit
	 * pas suspendus par lui. Le débit de la première est resté sans réponse, ou son e-mail est parti et le lien ne la
	 * couvre pas. Le lien qui la couvre, une fois réglé, laisse la carte prendre la suivante.
	 */
	public function testRecordHeldWithoutLink(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->debitWith($ePass, $dueAt, PassCardLib::UNKNOWN, Payment::UNKNOWN);
		$this->createLink($ePass, 10.0, self::addDays($dueAt, 10));

		$this->assertEquals([FALSE, FALSE], $this->readCardRow($ePass, $this->getPayment($ePass, 2)['dueAt']), 'derrière un débit à confirmer');

		$ePass = $this->subscribeInstalments($this->getCustomerOther());
		$dueAt = $this->getPayment($ePass, 1)['dueAt'];

		// Écrit sans build() : l'e-mail de l'échéance part au matin de son jour, et `testEmailed()` joue cet envoi
		Payment::model()->update($this->getPayment($ePass, 1), ['emailedAt' => $dueAt.' 08:00:00']);

		$this->setClock($dueAt.' 10:00:00');
		$this->saveCard($ePass);

		$secondAt = $this->getPayment($ePass, 2)['dueAt'];
		$eLink = $this->createLink($ePass, 5.0, self::addDays($dueAt, 10));

		$this->assertEquals([FALSE, FALSE], $this->readCardRow($ePass, $secondAt), 'derrière une échéance que le client règle lui-même et que le lien ne couvre pas');

		// Écrit sans build() : seul compte ici le montant du lien
		\payment\Link::model()->update($eLink, ['amountIncludingVat' => 10.0]);

		$this->assertEquals([FALSE, TRUE], $this->readCardRow($ePass, $secondAt), 'témoin : le lien la couvre, et retient seul la suivante');

	}

	// Si la rangée de la carte donne le débit au jour `$debitAt`, et si elle le dit suspendu
	private function readCardRow(Pass $ePass, string $debitAt): array {

		[, $body] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);
		$row = $this->getRecordItems($body)[s("Carte")];

		return [
			str_contains($row, '>'.s("Prochain débit le {value}", PassUi::getDate($debitAt)).'<'),
			str_contains($row, '>'.s("Débit suspendu, un lien de paiement est actif").'<')
		];

	}

	/**
	 * 30 € réglés d'un coup émettent la finale, puis sont repris sur elle. La carte débite la première échéance, et ses 10 €
	 * s'écrivent sur la vente, qui passe « Payée partiellement ». Elle le reste quand les 20 € suivants sont notés sur la
	 * finale : l'abonnement a réglé ses 30 €, et la console, la feuille et la vente de la livraison le disent payé.
	 */
	public function testSettledOnInvoiceAfterDebit(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->payByHand($ePass, 30.0);
		$this->assertDecorPresent(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']->notEmpty(), 'la facture finale');
		$this->putCardInvoiced($ePass);
		$this->payByHand($ePass, -30.0);

		$this->debitWith($ePass, $dueAt, PassCardLib::PAID, Payment::PAID);

		$eDelivery = $this->getDeliveries($ePass)->first();
		$this->setClock($dueAt.' 12:00:00');
		$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($eDelivery)), 'décor : la livraison du jour est faite');

		$this->assertEquals(Pass::PAYMENT_DEBIT, $this->getConsolePass($ePass)->getPaymentStatus(), 'témoin, 10 € débités sur 30 : la carte prendra la 2e échéance');

		$this->payByHand($ePass, 20.0);

		$this->assertEquals(\selling\Sale::PARTIAL_PAID, \selling\SaleLib::getById($ePass['sale']['id'])['paymentStatus'], 'témoin : la vente reste « Payée partiellement »');

		$this->assertEquals(Pass::PAYMENT_PAID, $this->getConsolePass($ePass)->getPaymentStatus(), '20 € notés sur la finale : la console');

		// Une ligne par produit du panier
		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'csv', 'GET', ['structure' => (string)$this->eStructure['id'], 'date' => $dueAt]));
		$lines = array_slice(new \ReflectionProperty(\CsvAction::class, 'lines')->getValue($action), 1);

		$this->assertEquals([s("Payé"), s("Payé")], array_column($lines, 10), 'l\'export de la feuille du jour');

		$cSale = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/ventes', 'GET', ['id' => (string)$this->eStructure['id'], 'ids' => (string)$ePass['sale']['id']])))->cSale;

		$this->assertEquals(s("Réglé en entier"), self::getText(PassUi::getSalePayment($cSale->first()['ePassSource'])), 'la ligne de l\'abonnement dans la liste des ventes');

	}

	/**
	 * Deux liens actifs sur la même vente, le premier de la première échéance, le second des trois. Derrière un débit sans
	 * réponse, la carte garde la deuxième échéance sauf si le lien la couvre : la console et la fiche lisent le premier, et
	 * ne la réclament ni l'une ni l'autre.
	 */
	public function testTwoLinks(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->debitWith($ePass, $dueAt, PassCardLib::UNKNOWN, Payment::UNKNOWN);

		$secondAt = $this->getPayment($ePass, 2)['dueAt'];
		$this->setClock($secondAt.' 12:00:00');

		$eLink = $this->createLink($ePass, 10.0, self::addDays($secondAt, 10));
		$this->createLink($ePass, 30.0, self::addDays($secondAt, 10));

		$this->assertOwed([0.0, 0.0, NULL], $this->getConsolePass($ePass), 'deux liens : la console lit le premier');
		$this->assertTrue($this->isSecondHeldOnRecord($ePass), 'deux liens : la fiche aussi');

		// Écrit sans build() : seul compte que le lien soit clos
		\payment\Link::model()->update($eLink, ['status' => \payment\Link::INACTIVE]);

		$this->assertOwed([10.0, 0.0, NULL], $this->getConsolePass($ePass), 'témoin, le second seul : la console réclame la deuxième échéance');
		$this->assertFalse($this->isSecondHeldOnRecord($ePass), 'témoin, le second seul : la fiche aussi');

	}

	// Si la carte garde la deuxième échéance sur la fiche
	private function isSecondHeldOnRecord(Pass $ePass): bool {

		$ePassRecord = PassLib::getById($ePass['id'], Pass::getSelection());
		PassLib::fillCard($ePassRecord);

		return $ePassRecord['cPayment'][2]->isCardHeld();

	}

	// Écrit sans build() : le lien n'est pas le sujet, seul compte qu'il soit actif, sur la vente ou sur la facture donnée
	private function createLink(Pass $ePass, float $amount, string $validUntil, \selling\Invoice $eInvoice = new \selling\Invoice()): \payment\Link {

		$eLink = new \payment\Link([
			'structure' => $this->eStructure,
			'source' => $eInvoice->empty() ? \payment\Link::SALE : \payment\Link::INVOICE,
			'sale' => $eInvoice->empty() ? $ePass['sale'] : new \selling\Sale(),
			'invoice' => $eInvoice,
			'partner' => \payment\Link::STRIPE,
			'amountIncludingVat' => $amount,
			'validUntil' => $validUntil,
			'status' => \payment\Link::ACTIVE,
			'url' => 'https://example.org/lien',
			'createdBy' => $this->getUser(),
		]);

		\payment\Link::model()->insert($eLink);

		return $eLink;

	}

	// Le reste dû, sa part en retard et la date de la première échéance en retard
	private function assertOwed(array $expected, Pass $ePass, string $case): void {
		$this->assertEquals($expected, [$ePass['owed'], $ePass['owedLate'], $ePass['paymentLate']], $case.' : le reste dû, sa part en retard et depuis quand');
	}

	// Les abonnements sous « Débits à confirmer » à midi, que le total à régler ne compte jamais
	private function assertDebits(array $expected, string $date, string $case): void {

		$this->setClock($date.' 12:00:00');

		$data = $this->getConsoleData();

		$this->assertEquals($expected, $data->cPassDebit->getIds(), $case.' : débits à confirmer');
		$this->assertEquals([0.0, 0], [$data->owed['total'], $data->owed['passes']], $case.' : hors du total à régler');

	}

	// L'état du règlement et ce que la page d'une date et la vente d'une livraison en écrivent
	private function assertPayment(string $status, string $text, Pass $ePass, string $case): void {
		$this->assertEquals([$status, $text], [$ePass->getPaymentStatus(), strip_tags(PassUi::getPaymentCell($ePass))], $case.' : l\'état du règlement et son texte');
	}

	/**
	 * La veille, rien n'est tenté ni réglé, et la fiche dit le jour du débit sans rien demander : la carte prendra
	 * l'échéance. Le débit parti, rien n'est dû, le jour même comme le lendemain, et la ligne de l'échéance dit où il en
	 * est, jamais « En retard ». Sans réponse, ou encore en cours le lendemain, il se confirme : la rangée « Règlement » le
	 * demande, et la ligne de l'échéance dit sa somme et son jour. Le règlement ne se note que derrière un débit sans
	 * réponse, un débit en cours pouvant encore prendre la somme.
	 */
	private function assertRecordAwaited(string $outcome, string $card): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$planned = 'Débit sur la carte le '.\util\DateUi::numeric($dueAt, PassUi::getDateFormat($dueAt));
		$processing = 'Débit en cours sur la carte';
		$unconfirmed = 'Débit à confirmer';

		$toConfirm = [$unconfirmed, TRUE, '10,00 € '.$unconfirmed.' '.self::readRendered(s("débit du {value}, à vérifier chez le prestataire", PassUi::getDate($dueAt)))];

		$note = '/selling/sale:updatePayment?id='.$ePass['sale']['id'].'&new=1&origin=pass';

		$body = $this->renderRecordHead($ePass)[1];

		$this->assertEquals([$planned.' En 3 fois, rien de réglé', FALSE], $this->describePayment($body), 'témoin : la veille, la fiche dit le jour du débit');
		$this->assertEquals([[FALSE, FALSE, FALSE], [FALSE, FALSE, FALSE]], [$this->findInPayments($body, lcfirst($processing)), $this->findInPayments($body, $unconfirmed)], 'témoin : la veille, aucune ligne ne dit de débit parti');

		$this->debitWith($ePass, $dueAt, $outcome, $card);

		foreach([
			'le jour même' => [$dueAt, ($card === Payment::UNKNOWN) ? $toConfirm : [$processing, FALSE, '10,00 € '.lcfirst($processing)]],
			'le lendemain' => [self::addDays($dueAt, 1), $toConfirm],
		] as $case => [$date, [$state, $isTodo, $line]]) {

			$this->setClock($date.' 12:00:00');

			$body = $this->renderRecordHead($ePass)[1];

			$this->assertEquals([$state.' En 3 fois, rien de réglé', $isTodo], $this->describePayment($body), $case.' : le règlement dit où en est le débit, sans réclamer l\'échéance');
			$this->assertEquals($line, $this->readRecordRows($body, 'payments')[0], $case.' : la ligne de l\'échéance le dit aussi');
			$this->assertEquals([FALSE, FALSE, FALSE], $this->findInPayments($body, s("En retard")), $case.' : aucune ligne ne dit de retard');
			$this->assertEquals(($card === Payment::UNKNOWN) ? 1 : 0, substr_count($body, $note), $case.' : « Noter le règlement »');
			$this->assertEquals(0.0, $this->getConsolePass($ePass)['owed'], $case.' : la console ne compte rien');

		}

	}

	// Les groupes d'une vue de la page des abonnements
	private function readView(string $due): array {
		return $this->getConsoleSections($this->renderDue($due));
	}

	private function renderDue(string $due, array $input = []): string {
		return $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'due' => $due] + $input)[1];
	}

	/**
	 * Ce que dit la rangée « Règlement » de la fiche, et si elle attend un geste.
	 *
	 * @return array{0: string, 1: bool}
	 */
	private function describePayment(string $body): array {
		return [$this->readRecordItem($body, s("Règlement")), str_contains($this->getRecordItems($body)[s("Règlement")], 'util-record-item-todo')];
	}

	// Si la ligne de chacune des trois échéances de la fiche porte le texte
	private function findInPayments(string $body, string $text): array {
		return array_map(fn(string $row) => str_contains($row, $text), $this->getRecordRows($body, 'payments'));
	}

	private static function addDays(string $date, int $days): string {
		return date('Y-m-d', strtotime($date.' '.sprintf('%+d', $days).' days'));
	}

	private function subscribeInstalments(\selling\Customer $eCustomer = new \selling\Customer()): Pass {

		$this->setClock('2026-12-05 12:00:00');

		return $this->subscribe($this->createOffer(), ['payments' => 3], $eCustomer);

	}

	// La souscription en trois échéances, sa carte enregistrée la veille de la première, et la date de cette échéance
	private function subscribeWithCard(\selling\Customer $eCustomer = new \selling\Customer()): array {

		$ePass = $this->subscribeInstalments($eCustomer);
		$dueAt = $this->getPayment($ePass, 1)['dueAt'];

		$this->setClock(self::addDays($dueAt, -1).' 18:00:00');
		$this->saveCard($ePass);

		return [$ePass, $dueAt];

	}

	// La même, ses 30 € réglés à la main d'un coup, ce qui émet la finale et retire la carte, remise ici, puis 10 € repris au
	// client, et la date de la 3e échéance, la seule qui reste à régler
	private function subscribeInvoiced(\selling\Customer $eCustomer = new \selling\Customer()): array {

		[$ePass] = $this->subscribeWithCard($eCustomer);

		$this->payByHand($ePass, 30.0);
		$this->assertDecorPresent(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']->notEmpty(), 'la facture finale');
		$this->putCardInvoiced($ePass);

		$this->payByHand($ePass, -10.0);

		return [$ePass, $this->getPayment($ePass, 3)['dueAt']];

	}

	// Comme `CardDebitTest::payByHand()` : un règlement de plus sur la vente, ou sur sa finale une fois émise, ceux d'avant
	// gardés
	private function payByHand(Pass $ePass, float $amount): void {

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$eElement = $eSale['invoice']->empty() ? $eSale : \selling\InvoiceLib::getById($eSale['invoice']['id']);

		$ePayment = new \payment\Payment([
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => \Clock::date(),
		]);

		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection($eElement, new \Collection([$ePayment])));

	}

	private function saveCard(Pass $ePass): void {

		$fw = new \FailWatch();

		$this->runOpen(fn() => PassLib::saveCard(PassLib::getById($ePass['id'], Pass::getSelection()), 'seti_carte'.$ePass['id']));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

	}

	// Le débit du matin de la première échéance, à l'issue donnée par le prestataire
	private function debitWith(Pass $ePass, string $dueAt, string $outcome, string $card): void {

		CardProviderFixture::$outcome = $outcome;

		$this->setClock($dueAt.' 07:00:00');

		self::runDepositsWithoutPdf($this->eStructure, fn() => $this->runOpen(fn() => PaymentLib::debitCards()));

		$this->assertEquals($card, $this->getPayment($ePass, 1)['card'], 'décor : l\'issue du débit');

	}

	private function getPayment(Pass $ePass, int $position): Payment {

		return Payment::model()
			->select(Payment::getSelection())
			->wherePass($ePass)
			->wherePosition($position)
			->get();

	}

	// L'abonnement tel que la console le prépare pour sa rangée
	private function getConsolePass(Pass $ePass): Pass {

		return $this->getConsoleData()->cPass[$ePass['id']];

	}

}
?>
