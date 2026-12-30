<?php
namespace pass;

require_once __DIR__.'/CardProviderFixture.php';
require_once __DIR__.'/../../payment/test/PartnerProviderFixture.php';

/**
 * La carte enregistrée sur un abonnement que la structure marque « Ne sera pas payé » (`Pass::isNeverPaid()`), sur sa
 * vente ou sur sa facture finale. Chaque cas a pour témoin un second abonnement du même client, ordinaire, ou le même
 * abonnement avant la marque :
 * - marqué avant le débit du matin, il ne se débite ni ce jour-là ni aux échéances suivantes, et aucun e-mail ne part à la
 *   place du débit du matin ; l'ordinaire se débite, que sa vente n'ait encore aucun état de règlement ou qu'elle soit
 *   payée en partie ;
 * - marqué entre la liste de la passe et son verrou, par sa vente ou par sa facture, il ne se débite pas et l'e-mail « à
 *   régler » ne part pas à la place du débit du matin ;
 * - marqué pendant son propre débit, la part réservée se rend et aucun règlement ne s'écrit ;
 * - marqué derrière un débit illisible, la reprise de nuit ne lui envoie rien quand le débit reste illisible ou se libère,
 *   et l'e-mail d'un débit abouti ;
 * - ni la fiche ni la commande du client ne lui annoncent de débit, et le producteur ne peut pas le relancer ;
 * - marqué sans carte, il n'en reçoit plus, ni par la commande ni par l'adresse directe de la page. Marqué avec une carte,
 *   la commande et la page de la carte ne promettent plus de débit, et le client retire encore la sienne ;
 * - sa facture finale sans règlement garde la marque de la vente : l'échéance d'après la résiliation ne se débite pas ;
 * - un règlement noté sur sa facture rouvre les débits à venir et ce qui les annonce. Supprimé, il les referme, la marque
 *   étant sur la vente. Noté sur sa vente avant la 2e échéance, la fiche dit le débit de celle-ci et le jour du prochain ;
 * - la marque défaite, une échéance passée de plus d'un jour ne se débite pas : le client reçoit un e-mail par échéance, la
 *   fiche la dit à régler, et la suivante se débite à sa date une fois la passée réglée.
 *
 * Deux e-mails partent encore sur un abonnement marqué, qu'aucun cas d'ici ne joue : celui du refus que la reprise de nuit
 * conclut sur un débit illisible (`PaymentLib::fallBackCard()`), et l'e-mail du jour d'une échéance sans carte, ou dont la
 * carte est retirée après l'heure du débit (`PaymentLib::emailDueByStructure()`).
 *
 * Le débit et la marque se croisent ici dans une seule connexion : ce qui tient une vraie course, l'ordre des verrous et
 * l'état relu sous chacun, se lit aux requêtes (`testLocks()`).
 *
 * L'offre du décor, 30 € en trois échéances de 10 €, la deuxième deux semaines après la première. Le prestataire de carte
 * est celui des tests (`CardProviderFixture`).
 *
 * Lancement : php framework/lime.php -e dev dev/test package=pass file=CardNeverPaid
 */
class CardNeverPaidTest extends PassFixtureTest {

	// Le jour de la souscription des cas qui avancent de plusieurs échéances
	const TODAY = '2026-12-05';

	public function setUp(): void {

		parent::setUp();

		CardProviderFixture::install();

		// Comme `CardDebitTest::setUp()` : sans compte de paiement en ligne, aucun lien ne ferme le débit
		\payment\PartnerProviderFixture::install();
		\payment\PartnerLib::clearCache();

	}

	public function tearDown(): void {

		\payment\PartnerProviderFixture::uninstall();
		\payment\PartnerLib::clearCache();
		CardProviderFixture::uninstall();

		parent::tearDown();

	}

	public function testMarkedBeforeDebit(): void {

		[$ePass, $ePassMarked] = $this->subscribeTwo();
		$dueAt = $this->saveCardBefore($ePass);
		$this->saveCardBefore($ePassMarked);

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);

		$this->assertDecorPresent($eSale['paymentStatus'] === NULL and $eSale['invoice']->empty(), 'une vente ordinaire sans état de règlement ni facture');

		$this->setClock($dueAt.' 07:00:00');

		$this->assertEquals([$this->getPayment($ePass, 1)['id'], $this->getPayment($ePassMarked, 1)['id']], $this->getDueIds(), 'témoin : les deux échéances sont à débiter');

		$this->markSale($ePassMarked);

		$this->assertEquals([$this->getPayment($ePass, 1)['id']], $this->getDueIds(), 'la passe ne prend plus que l\'ordinaire');
		$this->assertEquals(1, $this->debit(), 'l\'ordinaire se débite');
		$this->assertEquals([10.0], CardProviderFixture::$amounts, 'et lui seul est présenté au prestataire');

		$this->setClock($dueAt.' 08:00:00');
		$this->assertEquals(1, $this->runOpen(fn() => PaymentLib::emailDue()), 'le client reçoit le seul e-mail de l\'ordinaire');

		$this->setClock(self::addDays($dueAt, 1).' 07:00:00');
		$this->assertEquals(0, $this->debit(), 'le lendemain, aucun débit');

		$this->setClock(self::addDays($dueAt, 1).' 08:00:00');
		$this->assertEquals(0, $this->runOpen(fn() => PaymentLib::emailDue()), 'ni e-mail');

		$this->assertEquals([[Payment::PAID, TRUE], [NULL, FALSE]], [$this->readCard($ePass, 1), $this->readCard($ePassMarked, 1)], 'le marqué n\'a ni débit ni e-mail');

		$this->assertEquals(\selling\Sale::PARTIAL_PAID, \selling\SaleLib::getById($ePass['sale']['id'])['paymentStatus'], 'témoin : la vente ordinaire est payée en partie');

		$this->setClock($this->getPayment($ePass, 2)['dueAt'].' 07:00:00');
		$this->assertEquals(1, $this->debit(), 'à la 2e échéance, l\'ordinaire se débite encore');
		$this->assertEquals([Payment::PAID, NULL], [$this->readCard($ePass, 2)[0], $this->readCard($ePassMarked, 2)[0]], 'et le marqué toujours pas');

	}

	// La structure marque la vente du second abonnement pendant que la passe débite le premier
	public function testSaleMarkedBeforeLock(): void {

		[$ePass, $ePassMarked] = $this->subscribeTwo();

		$this->assertNotDebitedOnceMarked($ePass, $ePassMarked, fn() => \payment\PaymentTransactionLib::updateNeverPaid(\selling\SaleLib::getById($ePassMarked['sale']['id'])));

		$this->assertEquals(\selling\Sale::NEVER_PAID, \selling\SaleLib::getById($ePassMarked['sale']['id'])['paymentStatus'], 'la vente porte la marque');

	}

	// La même chose par la facture finale, dont la marque n'atteint pas la vente
	public function testInvoiceMarkedBeforeLock(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$ePassMarked = $this->subscribeInvoiced();

		$this->assertNotDebitedOnceMarked($ePass, $ePassMarked, fn() => $this->markInvoice($ePassMarked));

		$this->assertTrue(\selling\SaleLib::getById($ePassMarked['sale']['id'])['paymentStatus'] !== \selling\Sale::NEVER_PAID, 'témoin : la vente ne porte pas la marque de sa facture');

	}

	// Marqué entre les deux temps de son propre débit
	public function testMarkedDuringDebit(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = $this->saveCardBefore($ePass);

		$processing = NULL;

		CardProviderFixture::$between = function() use($ePass, &$processing): void {
			CardProviderFixture::$between = NULL;
			$processing = $this->getPayment($ePass, 1)['card'];
			\payment\PaymentTransactionLib::updateNeverPaid(\selling\SaleLib::getById($ePass['sale']['id']));
		};

		$this->setClock($dueAt.' 07:00:00');

		$this->assertEquals(0, $this->debit(), 'aucun débit n\'aboutit');
		$this->assertEquals([Payment::PROCESSING, [10.0]], [$processing, CardProviderFixture::$amounts], 'témoin : la part était réservée');

		$ePayment = $this->getPayment($ePass, 1);

		$this->assertEquals([NULL, NULL, TRUE], [$ePayment['card'], $ePayment['cardAt'], $ePayment['cardPayment']->empty()], 'l\'échéance est rendue');
		$this->assertEquals(0, \payment\Payment::model()->whereSale($ePass['sale'])->count(), 'aucun règlement ne s\'écrit');
		$this->assertEquals(\selling\Sale::NEVER_PAID, \selling\SaleLib::getById($ePass['sale']['id'])['paymentStatus'], 'la vente garde sa marque');

		$this->setClock(self::addDays($dueAt, 1).' 07:00:00');
		$this->debit();

		$this->assertEquals([10.0], CardProviderFixture::$amounts, 'le lendemain, rien n\'est présenté au prestataire');

	}

	// Encore illisible à la première nuit, le débit met en garde le client de l'abonnement ordinaire seul
	public function testUnknownNotWarned(): void {

		[$ePass, $ePassMarked] = $this->subscribeTwo();
		$dueAt = $this->debitUnknown([$ePass, $ePassMarked]);

		$this->markSale($ePassMarked);

		$cEmail = $this->resumeNight($ePass, $dueAt, 2, PassCardLib::UNKNOWN);

		$this->assertEquals([FALSE], $this->getMarked($cEmail, $ePassMarked), 'un seul e-mail, celui de l\'ordinaire');
		$this->assertEquals([Payment::UNKNOWN, FALSE], $this->readCard($ePassMarked, 1), 'le débit du marqué attend toujours sa réponse');

	}

	// Libéré après la mise en garde, le débit inviterait à régler ce qui ne sera pas payé
	public function testUnknownReleased(): void {

		[$ePass, $ePassMarked] = $this->subscribeTwo();
		$dueAt = $this->debitUnknown([$ePass, $ePassMarked]);

		$this->assertEquals([FALSE, TRUE], $this->getMarked($this->resumeNight($ePass, $dueAt, 2, PassCardLib::UNKNOWN), $ePassMarked), 'décor : les deux mises en garde sont parties');

		$this->markSale($ePassMarked);

		$cEmail = $this->resumeNight($ePass, $dueAt, 3, PassCardLib::RELEASED);

		$this->assertEquals([FALSE], $this->getMarked($cEmail, $ePassMarked), 'un seul e-mail, celui de l\'ordinaire');
		$this->assertEquals([NULL, NULL], [$this->readCard($ePass, 1)[0], $this->readCard($ePassMarked, 1)[0]], 'témoin : les deux débits sont libérés');

	}

	/**
	 * Un débit que le prestataire dit abouti a pris l'argent du client : il en lit le montant, que la marque soit sur la
	 * vente, que le règlement écrit efface, ou sur la facture, qui la garde.
	 */
	public function testUnknownPaid(): void {

		$ePassSale = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$ePassInvoice = $this->subscribeInvoiced();
		$dueAt = $this->debitUnknown([$ePassSale, $ePassInvoice]);

		$this->markSale($ePassSale);
		$this->markInvoice($ePassInvoice);

		$cEmail = $this->resumeNight($ePassSale, $dueAt, 2, PassCardLib::PAID);

		$this->assertDecorPresent($this->getPass($ePassInvoice)->isNeverPaid(), 'la facture garde sa marque après le débit abouti');

		$debited = 'Le débit de '.\util\TextUi::money(10.0).' sur la carte';

		$this->assertEquals([FALSE, TRUE], $this->getMarked($cEmail, $ePassInvoice), 'chacun a son e-mail');
		$this->assertEquals([TRUE, TRUE], $cEmail->makeArray(fn(\mail\Email $eEmail) => str_contains(html_entity_decode($eEmail['text'], ENT_QUOTES), $debited)), 'qui dit le montant débité');

	}

	// Ni la fiche ni la commande du client n'annoncent plus de débit
	public function testNoDebitAnnounced(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = $this->saveCardBefore($ePass);

		$read = fn(): array => array_map(fn(Pass $ePassPage) => [
			$ePassPage['cardNextAt'],
			count($ePassPage['cPayment']->getColumn('cardDebitAt'))
		], ['fiche' => $this->renderRecord($ePass), 'commande' => $this->renderOrder($ePass)]);

		$this->assertEquals(['fiche' => [$dueAt, 3], 'commande' => [$dueAt, 3]], $read(), 'témoin : le prochain débit, et un jour pour chaque échéance');

		$this->markSale($ePass);

		$this->assertEquals(['fiche' => [NULL, 0], 'commande' => [NULL, 0]], $read(), 'marqué, plus aucun jour de débit');

	}

	// Derrière un débit illisible, la carte retient l'échéance suivante, qu'elle prendrait une fois la réponse connue
	public function testNoDebitRetained(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$this->debitUnknown([$ePass]);

		$read = fn(): array => [$this->renderRecord($ePass)['cPayment'][2]['cardRetained'], $this->renderOrder($ePass)['cPayment'][2]['cardRetained']];

		$this->assertEquals([TRUE, TRUE], $read(), 'témoin : la 2e échéance attend la réponse');

		$this->markSale($ePass);

		$this->assertEquals([FALSE, FALSE], $read(), 'marqué, la carte ne la prendra pas');

	}

	// Un abonnement marqué ne se relance pas. Le témoin est la relance d'un abonnement sans carte, sa 1re échéance passée
	public function testNoReminder(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$ePayment = $this->getPayment($ePass, 1);

		$this->setClock(self::addDays($ePayment['dueAt'], 1).' 10:00:00');

		$read = function() use($ePass): array {

			$ePassRecord = $this->renderRecord($ePass, $html);

			return [$ePassRecord['cPayment'][1]->acceptRemind(), str_contains($html, 'data-ajax="/pass/payment:doRemind"')];

		};

		$this->assertEquals([TRUE, TRUE], $read(), 'témoin : la fiche propose la relance');

		$this->markSale($ePass);

		$this->assertEquals([FALSE, FALSE], $read(), 'marqué, la fiche n\'y mène plus');

		$action = $this->runOpen(fn() => $this->runPage('pass/payment', 'doRemind', 'POST', ['id' => (string)$ePayment['id']]));

		$this->assertEquals([\FailAction::class, ['Payment::noReminder']], $this->describeAction($action), 'et la route la refuse');
		$this->assertEquals(NULL, $this->getPayment($ePass, 1)['remindedAt'], 'aucune relance ne part');

	}

	/**
	 * Sans carte, un abonnement marqué n'en reçoit plus : la commande n'y invite plus, la page n'a plus de formulaire, et ses
	 * deux envois sont refusés. La marque défaite, le même envoi enregistre la carte.
	 */
	public function testCardNotOffered(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);

		$read = function() use($ePass): array {

			$this->renderOrder($ePass, $html);

			return [
				str_contains($html, 'href="'.PassUi::urlCard($ePass).'"'),
				str_contains($this->renderCard($ePass), s("Enregistrer la carte").'</button>')
			];

		};

		$this->assertEquals([TRUE, TRUE], $read(), 'témoin : la commande invite à enregistrer une carte, et sa page a le formulaire');
		$this->assertEquals([\JsonAction::class], $this->describeAction($this->runCard($ePass, ':doCreateSetup')), 'témoin : l\'enregistrement s\'ouvre');

		$this->markSale($ePass);

		$this->assertEquals([FALSE, FALSE], $read(), 'marqué, ni invitation ni formulaire');

		$input = ['setupIntent' => 'seti_carte'];

		$this->assertEquals([\FailAction::class, ['Pass::card.refused']], $this->describeAction($this->runCard($ePass, ':doCreateSetup')), 'l\'adresse directe refuse d\'ouvrir l\'enregistrement');
		$this->assertEquals([\FailAction::class, ['Pass::card.refused']], $this->describeAction($this->runCard($ePass, ':doSaveCard', $input)), 'et d\'enregistrer une carte');
		$this->assertEquals(NULL, $this->getPass($ePass)['cardExternalId'], 'aucune carte n\'est enregistrée');

		$this->unmarkSale($ePass);

		$this->assertEquals(\ReloadAction::class, $this->describeAction($this->runCard($ePass, ':doSaveCard', $input))[0], 'la marque défaite, le même envoi passe');
		$this->assertTrue($this->getPass($ePass)->hasCard(), 'et la carte est enregistrée');

	}

	/**
	 * Ce que la carte enregistrée promet : au client et au membre de la structure sur la commande, au client sur la page de sa
	 * carte. Marqué, plus personne ne lit de promesse de débit, et le client garde le lien qui mène au retrait de sa carte.
	 */
	public function testCardPromise(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = $this->saveCardBefore($ePass);

		$name = encode($this->eStructure['name']);
		$url = PassUi::urlCard($ePass);

		$read = function() use($ePass, $dueAt, $name, $url): array {

			$this->renderOrder($ePass, $htmlCustomer);
			$this->renderOrder($ePass, $htmlMember, $this->getAdmin());

			$htmlCard = $this->renderCard($ePass);

			return [
				'client' => [
					str_contains($htmlCustomer, s("La carte que vous avez enregistrée règle vos échéances, le matin de chacune.")),
					str_contains($htmlCustomer, s("Votre carte n'est plus débitée par {value} pour cet abonnement.", $name))
				],
				'membre' => [
					str_contains($htmlMember, s("La carte que le client a enregistrée règle ses échéances, le matin de chacune.")),
					str_contains($htmlMember, s("Cet abonnement est marqué « Ne sera pas payé », la carte du client n'est plus débitée."))
				],
				'page' => [
					str_contains($htmlCard, s("Votre carte règle vos échéances")),
					str_contains($htmlCard, s("Le prochain débit aura lieu le {value}.", \util\DateUi::textual($dueAt))),
					str_contains($htmlCard, s("Votre carte est enregistrée"))
				],
				'retrait' => [
					str_contains($htmlCustomer, 'href="'.$url.'"'),
					str_contains($htmlCard, 'data-ajax="'.$url.'/:doStopCard"')
				]
			];

		};

		$this->assertEquals([
			'client' => [TRUE, FALSE],
			'membre' => [TRUE, FALSE],
			'page' => [TRUE, TRUE, FALSE],
			'retrait' => [TRUE, TRUE]
		], $read(), 'témoin : la carte règle les échéances, et la page dit le prochain débit');

		$this->markSale($ePass);

		$this->assertEquals([
			'client' => [FALSE, TRUE],
			'membre' => [FALSE, TRUE],
			'page' => [FALSE, FALSE, TRUE],
			'retrait' => [TRUE, TRUE]
		], $read(), 'marqué, plus aucune promesse de débit, et la carte se retire encore');

		$button = $this->findRendered($this->renderCard($ePass), 'a[data-ajax$=":doStopCard"]');

		$this->assertEquals([\ReloadAction::class, 'Pass::cardStopped'], $this->describeAction($this->runAs($this->getUser(), fn() => $this->clickRendered($button))), 'le bouton de la page la retire');
		$this->assertFalse($this->getPass($ePass)->hasCard(), 'et la carte est retirée');

	}

	/**
	 * Une facture finale nait sans règlement, donc sans état : la marque de la vente tient encore, et la carte ne prend ni
	 * l'échéance passée ni celle d'après la résiliation. L'offre sans date fait tomber cette échéance un mois plus tard, quand la
	 * 4e livraison reste à faire : faite, elle résilierait l'abonnement, ce qui ferme déjà le débit.
	 *
	 * Un abonnement marqué ne reçoit pas de carte, et la facture puis la résiliation retirent celle qu'il avait : elle se pose
	 * ici pendant qu'un règlement de la facture lève la marque, qui revient quand ce règlement est supprimé.
	 */
	public function testFinalWithoutPayment(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribeCount('Panier ordinaire');
		$ePassMarked = $this->subscribeCount('Panier marqué');

		$this->markSale($ePassMarked);

		foreach([$ePass, $ePassMarked] as $ePassCanceled) {
			$this->doneDeliveries($ePassCanceled, 3);
			$this->invoiceFinal($ePassCanceled);
			$this->cancelAfterFourth($ePassCanceled);
		}

		$this->saveCard($ePass);

		$this->setFinalGenerated($ePassMarked);
		$this->noteInvoice($ePassMarked);
		$this->saveCard($ePassMarked);
		$this->deletePayment($ePassMarked);

		$ePassRead = $this->getPass($ePassMarked);

		$this->assertDecorPresent((
			$ePassRead['status'] === Pass::ACTIVE and
			$ePassRead->hasCard() and
			$ePassRead['sale']['paymentStatus'] === \selling\Sale::NEVER_PAID and
			$ePassRead['sale']['invoice']->notEmpty() and
			$ePassRead['sale']['invoice']['paymentStatus'] === NULL
		), 'un abonnement en cours avec sa carte, sa vente marquée, sa facture finale sans état');

		$dates = [];

		foreach([$ePass, $ePassMarked] as $ePassCanceled) {
			$dates[] = [$this->getPayment($ePassCanceled, 1)['dueAt'], $this->getPayment($ePassCanceled, 2)['dueAt']];
		}

		$this->assertDecorPresent($dates === [[self::TODAY, '2027-01-05'], [self::TODAY, '2027-01-05']], 'une échéance du jour et une un mois plus tard, pour chacun');

		[$debited] = $this->runMorning($ePass, self::addDays(self::TODAY, 1));

		$this->assertEquals([1, [10.0]], [$debited, CardProviderFixture::$amounts], 'le lendemain, l\'ordinaire seul se débite');

		[$debited] = $this->runMorning($ePass, '2027-01-05');

		$this->assertEquals([1, [10.0, 10.0]], [$debited, CardProviderFixture::$amounts], 'à l\'échéance d\'après, lui seul encore');
		$this->assertEquals([[Payment::PAID, Payment::PAID], [NULL, NULL]], [$this->readCards($ePass), $this->readCards($ePassMarked)], 'le marqué n\'a aucun débit');

	}

	/**
	 * Un règlement noté sur la facture lève la marque de la vente, sa suppression la rend : l'échéance à venir se débite dans le
	 * premier cas, pas dans le second, et l'échéance passée dans aucun.
	 *
	 * Le règlement supprimé, la 1re échéance redevient impayée et retiendrait aussi la 2e : ce qui distingue la marque ici est
	 * l'e-mail que la 1re n'envoie pas. `testFinalWithoutPayment()` juge le débit sur elle seule.
	 */
	public function testInvoicePaymentReopens(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribeMarkedInvoiced('Panier réglé');
		$ePassDeleted = $this->subscribeMarkedInvoiced('Panier supprimé');

		$this->setClock(self::addDays($this->getPayment($ePass, 1)['dueAt'], 5).' 10:00:00');

		foreach([$ePass, $ePassDeleted] as $ePassNoted) {
			$this->noteInvoice($ePassNoted);
			$this->assertFalse($this->getPass($ePassNoted)->isNeverPaid(), 'le règlement noté sur la facture lève la marque');
			$this->saveCard($ePassNoted);
		}

		$this->deletePayment($ePassDeleted);
		$this->assertTrue($this->getPass($ePassDeleted)->isNeverPaid(), 'le règlement supprimé la rend');

		$this->assertEquals([0, []], $this->runMorning($ePass, self::addDays($this->getPayment($ePass, 1)['dueAt'], 6)), 'le lendemain, l\'échéance passée ne se débite pour aucun des deux, et aucun e-mail ne la réclame');
		$this->assertEquals([], CardProviderFixture::$amounts, 'rien n\'est présenté au prestataire');

		[$debited] = $this->runMorning($ePass, $this->getPayment($ePass, 2)['dueAt']);

		$this->assertEquals([1, [10.0]], [$debited, CardProviderFixture::$amounts], 'à l\'échéance suivante, un seul débit');
		$this->assertEquals([[NULL, Payment::PAID], [NULL, NULL]], [$this->readCards($ePass), $this->readCards($ePassDeleted)], 'celui de l\'abonnement dont le règlement est resté');

	}

	/**
	 * Ce qui est annoncé suit le même aller et retour, dans la phrase de la commande et dans la donnée que la fiche et elle
	 * préparent. Ce que la fiche en écrit se lit dans `testRecordNextDebit()`.
	 */
	public function testInvoicePaymentAnnounced(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribeMarkedInvoiced('Panier réglé');
		$dueAt = $this->getPayment($ePass, 2)['dueAt'];

		$this->setClock(self::addDays($this->getPayment($ePass, 1)['dueAt'], 5).' 10:00:00');

		$read = function() use($ePass): array {

			$ePassOrder = $this->renderOrder($ePass, $html);
			$ePassRecord = $this->renderRecord($ePass);

			return [
				'fiche' => [$ePassRecord['cardNextAt'], count($ePassRecord['cPayment']->getColumn('cardDebitAt'))],
				'commande' => [$ePassOrder['cardNextAt'], count($ePassOrder['cPayment']->getColumn('cardDebitAt'))],
				'phrase' => [
					str_contains($html, s("La carte que vous avez enregistrée règle vos échéances, le matin de chacune.")),
					str_contains($html, s("Votre carte n'est plus débitée par {value} pour cet abonnement.", encode($this->eStructure['name'])))
				]
			];

		};

		$opened = ['fiche' => [$dueAt, 1], 'commande' => [$dueAt, 1], 'phrase' => [TRUE, FALSE]];
		$closed = ['fiche' => [NULL, 0], 'commande' => [NULL, 0], 'phrase' => [FALSE, TRUE]];

		$this->noteInvoice($ePass);
		$this->saveCard($ePass);

		$this->assertEquals($opened, $read(), 'le règlement noté, le débit de la 2e échéance s\'annonce');

		$this->deletePayment($ePass);

		$this->assertEquals($closed, $read(), 'le règlement supprimé, plus rien ne l\'annonce');

		$this->noteInvoice($ePass);

		$this->assertEquals($opened, $read(), 'noté de nouveau, il s\'annonce encore');

	}

	/**
	 * La marque défaite par un règlement noté sur la vente, cinq jours après la 2e échéance : la carte ne la prend plus, son
	 * e-mail part une fois et la fiche la dit à régler. Réglée, la 3e se débite à sa date.
	 */
	public function testUnmarkedLateByPayment(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = $this->saveCardBefore($ePass);
		$dueAtSecond = $this->getPayment($ePass, 2)['dueAt'];

		$this->markSale($ePass);

		$this->assertEquals([0, []], $this->runMorning($ePass, $dueAt), 'marqué, ni débit ni e-mail à la 1re échéance');

		$this->setClock(self::addDays($dueAtSecond, 5).' 10:00:00');
		$this->noteSale($ePass);

		$ePassRecord = $this->renderRecord($ePass);

		$this->assertEquals([FALSE, [TRUE, FALSE, FALSE]], [$ePassRecord->isNeverPaid(), $ePassRecord['cPayment']->makeArray(fn(Payment $ePayment) => $ePayment['paid'])], 'décor : le règlement lève la marque et couvre la 1re échéance');

		[$debited, $texts] = $this->runMorning($ePass, self::addDays($dueAtSecond, 6));

		$this->assertEquals([0, []], [$debited, CardProviderFixture::$amounts], 'la 2e échéance, passée, ne se débite pas');
		$this->assertEquals([TRUE], $this->findDue($texts, $dueAtSecond), 'son e-mail part à la place, et lui seul');

		$this->setClock(self::addDays($dueAtSecond, 6).' 10:00:00');

		$this->assertEquals([s("Règlement"), s("{value} en retard", \util\TextUi::money(10.0)), PassUi::getPaymentDeadline($dueAtSecond), TRUE], $this->renderRecordHead($ePass)[0], 'la fiche la réclame');

		$ePassRecord = $this->renderRecord($ePass);

		$this->assertEquals([TRUE, 0], [$ePassRecord['cPayment'][2]->acceptRemind(), count($ePassRecord['cPayment']->getColumn('cardDebitAt'))], 'le producteur peut la relancer, et aucun débit n\'est prévu');

		$this->assertEquals([0, []], $this->runMorning($ePass, self::addDays($dueAtSecond, 7)), 'le lendemain, ni débit ni second e-mail');

		$this->payByHand($ePass, 10.0);

		[$debited] = $this->runMorning($ePass, $this->getPayment($ePass, 3)['dueAt']);

		$this->assertEquals([1, [10.0]], [$debited, CardProviderFixture::$amounts], 'la 2e réglée, la 3e se débite à sa date');

	}

	/** Marqué la veille de la 1re échéance, puis celle-ci réglée à la main : la carte prendra la 2e, et la fiche le dit. */
	public function testRecordNextDebit(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$this->saveCardBefore($ePass);
		$this->markSale($ePass);

		$debitAt = $this->getPayment($ePass, 2)['dueAt'];

		$read = function() use($ePass, $debitAt): array {

			$body = $this->renderRecordHead($ePass)[1];
			$debit = lcfirst(s("Débit sur la carte le {value}", \util\DateUi::numeric($debitAt, PassUi::getDateFormat($debitAt))));

			return [
				array_map(fn(string $row) => str_contains($row, $debit), $this->getRecordRows($body, 'payments')),
				str_contains($this->getRecordItems($body)[s("Carte")], '>'.s("Prochain débit le {value}", PassUi::getDate($debitAt)).'<')
			];

		};

		$this->assertEquals([[], FALSE], $read(), 'témoin : marqué, aucune échéance réclamée ni débit annoncé');

		$this->noteSale($ePass);

		$this->assertEquals([[FALSE, TRUE, FALSE], TRUE], $read(), 'le règlement noté, sa ligne, puis celle de la 2e échéance et la rangée de la carte, qui disent le débit');

	}

	// La marque défaite sans aucun règlement, cinq jours après la 1re échéance
	public function testUnmarkedLateByMethod(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = $this->saveCardBefore($ePass);

		$this->markSale($ePass);

		$this->setClock(self::addDays($dueAt, 5).' 10:00:00');
		$this->unmarkSale($ePass);

		[$debited, $texts] = $this->runMorning($ePass, self::addDays($dueAt, 6));

		$this->assertEquals([0, []], [$debited, CardProviderFixture::$amounts], 'la 1re échéance, passée, ne se débite pas');
		$this->assertEquals([TRUE], $this->findDue($texts, $dueAt), 'son e-mail part à la place, et lui seul');

		$this->payByHand($ePass, 10.0);

		[$debited] = $this->runMorning($ePass, $this->getPayment($ePass, 2)['dueAt']);

		$this->assertEquals([1, [10.0]], [$debited, CardProviderFixture::$amounts], 'la 1re réglée, la 2e se débite à sa date');

	}

	// Deux échéances passées quand la marque est défaite : aucune ne se débite, et chacune a son e-mail le même matin
	public function testUnmarkedTwoLate(): void {

		$this->setClock(self::TODAY.' 12:00:00');

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = $this->saveCardBefore($ePass);
		$dueAtSecond = $this->getPayment($ePass, 2)['dueAt'];

		$this->markSale($ePass);

		$this->setClock(self::addDays($dueAtSecond, 5).' 10:00:00');
		$this->unmarkSale($ePass);

		[$debited, $texts] = $this->runMorning($ePass, self::addDays($dueAtSecond, 6));

		$this->assertEquals([0, []], [$debited, CardProviderFixture::$amounts], 'aucune des deux ne se débite');
		$this->assertEquals([[TRUE, FALSE], [FALSE, TRUE]], [$this->findDue($texts, $dueAt), $this->findDue($texts, $dueAtSecond)], 'un e-mail pour chacune');

		$this->assertEquals([0, []], $this->runMorning($ePass, self::addDays($dueAtSecond, 7)), 'le lendemain, plus rien ne part');

	}

	/**
	 * Le débit tient l'abonnement, la facture puis la vente, l'ordre d'un règlement
	 * (`\payment\PaymentTransactionLib::lockPassSubscription()`), et lit la marque sous chacun des deux derniers verrous :
	 * une lecture simple rendrait l'état d'avant l'attente.
	 */
	public function testLocks(): void {

		$ePass = $this->subscribeInvoiced();
		$this->saveCardBefore($ePass);

		$ePayment = $this->getPayment($ePass, 1);

		$queries = \Database::capture(fn() => $this->runOpen(fn() => PaymentLib::startCard($ePayment)));

		$ranks = [$this->findLock($queries, $ePass), $this->findLock($queries, $ePass['sale']['invoice']), $this->findLock($queries, $ePass['sale'])];

		if($this->assertTrue(in_array(NULL, $ranks, TRUE) === FALSE, 'les trois lignes sont verrouillées : '.json_encode($ranks)) === FALSE) {
			return;
		}

		$this->assertTrue($ranks[0] < $ranks[1] and $ranks[1] < $ranks[2], 'l\'abonnement, sa facture, puis sa vente : '.json_encode($ranks));
		$this->assertEquals([TRUE, TRUE], [str_contains($queries[$ranks[1]], '`paymentStatus`'), str_contains($queries[$ranks[2]], '`paymentStatus`')], 'la marque se lit sous le verrou de la facture et sous celui de la vente');

	}

	/**
	 * La passe commence avec les deux échéances et débite la première ; `$mark` marque le second abonnement avant que
	 * son tour vienne.
	 */
	private function assertNotDebitedOnceMarked(Pass $ePass, Pass $ePassMarked, \Closure $mark): void {

		$dueAt = $this->getPayment($ePass, 1)['dueAt'];

		// Enregistrées après le débit du matin, les cartes débitent le lendemain. Le jour même, un e-mail « à régler » attendrait
		// 08:00, et ce cas ne le verrait pas partir
		$this->setClock($dueAt.' 07:30:00');
		$this->saveCard($ePass);
		$this->saveCard($ePassMarked);

		$this->setClock(self::addDays($dueAt, 1).' 07:00:00');

		$this->assertEquals([$this->getPayment($ePass, 1)['id'], $this->getPayment($ePassMarked, 1)['id']], $this->getDueIds(), 'témoin : la passe commence avec les deux échéances');

		CardProviderFixture::$between = function() use($mark): void {
			CardProviderFixture::$between = NULL;
			$mark();
		};

		$this->assertEquals(1, $this->debit(), 'la passe débite le premier abonnement seul');
		$this->assertEquals([10.0], CardProviderFixture::$amounts, 'seul le premier est présenté au prestataire');
		$this->assertTrue($this->getPass($ePassMarked)->isNeverPaid(), 'décor : le second a été marqué pendant la passe');
		$this->assertEquals([[Payment::PAID, TRUE], [NULL, FALSE]], [$this->readCard($ePass, 1), $this->readCard($ePassMarked, 1)], 'le premier a son débit et son e-mail, le second ni l\'un ni l\'autre');

	}

	/**
	 * Deux abonnements du client du décor, en trois échéances de 10 € aux mêmes dates, dans l'ordre où la passe les
	 * prend. Leurs offres n'ont pas le même nom, que porte l'objet de leurs e-mails.
	 *
	 * @return array{0: Pass, 1: Pass}
	 */
	private function subscribeTwo(): array {

		return [
			$this->subscribe($this->createOffer(), ['payments' => 3]),
			$this->subscribe($this->createOffer(['name' => 'Panier marqué']), ['payments' => 3])
		];

	}

	// Un abonnement facturé à sa 1re livraison puis résilié après sa 4e, rien de réglé : il reste en cours
	private function subscribeInvoiced(): Pass {

		$ePass = $this->subscribe($this->createOffer(['name' => 'Panier facturé']), ['payments' => 3]);
		$this->doneDeliveries($ePass, 1);
		$this->invoiceFinal($ePass);
		$this->cancelAfterFourth($ePass);

		$ePass = $this->getPass($ePass);

		$this->assertDecorPresent($ePass['status'] === Pass::ACTIVE and $ePass['sale']['invoice']->notEmpty(), 'un abonnement en cours, sa facture finale émise');

		return $ePass;

	}

	// Le même, sa vente marquée avant la facture finale, qui est générée et n'a pas d'état
	private function subscribeMarkedInvoiced(string $name): Pass {

		$ePass = $this->subscribe($this->createOffer(['name' => $name]), ['payments' => 3]);

		$this->markSale($ePass);
		$this->doneDeliveries($ePass, 1);
		$this->invoiceFinal($ePass);
		$this->cancelAfterFourth($ePass);
		$this->setFinalGenerated($ePass);

		$ePass = $this->getPass($ePass);

		$this->assertDecorPresent((
			$ePass['status'] === Pass::ACTIVE and
			$ePass['sale']['paymentStatus'] === \selling\Sale::NEVER_PAID and
			$ePass['sale']['invoice']['paymentStatus'] === NULL
		), 'un abonnement en cours, sa vente marquée, sa facture finale sans état');

		return $ePass;

	}

	// Six livraisons sans date, en trois échéances d'un mois en un mois depuis le jour de l'ajout
	private function subscribeCount(string $name): Pass {
		return $this->subscribe($this->createOffer(['name' => $name, 'type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 3]);
	}

	private function doneDeliveries(Pass $ePass, int $number): void {

		foreach($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] <= $number) as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livraison faite');
		}

	}

	private function cancelAfterFourth(Pass $ePass): void {

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => DeliveryLib::getByPass($ePass)->find(fn(Delivery $e) => $e['rank'] === 4)->first()['id']
		])), 'décor : résilié après la 4e livraison');

	}

	private function invoiceFinal(Pass $ePass): void {
		self::createInvoices($ePass['sale']);
	}

	private function setFinalGenerated(Pass $ePass): void {
		self::setGenerated(\selling\InvoiceLib::getById($this->getPass($ePass)['sale']['invoice']['id']));
	}

	private function getPass(Pass $ePass): Pass {
		return PassLib::getById($ePass['id'], Pass::getSelection());
	}

	// Le client enregistre sa carte la veille de la 1re échéance, dont la date est rendue
	private function saveCardBefore(Pass $ePass): string {

		$dueAt = $this->getPayment($ePass, 1)['dueAt'];

		$this->setClock(self::addDays($dueAt, -1).' 18:00:00');
		$this->saveCard($ePass);

		return $dueAt;

	}

	// La carte du client, que le produit refuse à un abonnement facturé
	private function saveCard(Pass $ePass): void {

		$ePassRead = $this->getPass($ePass);

		if($ePassRead['sale']['invoice']->notEmpty()) {
			$this->putCardInvoiced($ePass);
			return;
		}

		$fw = new \FailWatch();

		$this->runOpen(fn() => PassLib::saveCard($ePassRead, 'seti_carte'.$ePass['id']));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

	}

	// La marque, par le geste du panneau de règlement de la vente
	private function markSale(Pass $ePass): void {

		$action = $this->runPage('selling/sale', 'doUpdateNeverPaid', 'POST', ['id' => (string)$ePass['sale']['id']]);

		$this->assertTrue($action instanceof \ReloadAction, 'le geste passe : '.json_encode($this->describeAction($action)));

	}

	private function markInvoice(Pass $ePass): void {
		\payment\PaymentTransactionLib::updateNeverPaid(\selling\InvoiceLib::getById($ePass['sale']['invoice']['id']));
	}

	// La marque défaite sans règlement : la vente n'a plus ni moyen ni état
	private function unmarkSale(Pass $ePass): void {

		\payment\PaymentTransactionLib::updateNotPaidMethod(\selling\SaleLib::getById($ePass['sale']['id']), new \payment\Method());

		$this->assertDecorPresent($this->getPass($ePass)['sale']['paymentStatus'] === NULL, 'la vente n\'est plus marquée');

	}

	// 10 €, une échéance, notés au panneau de règlement de la vente, puis de la facture finale
	private function noteSale(Pass $ePass): void {
		$this->assertEquals(\RedirectAction::class, $this->notePayment('selling/sale', $ePass['sale']['id'])::class, 'le règlement se note sur la vente');
	}

	private function noteInvoice(Pass $ePass): void {
		$this->assertEquals(\RedirectAction::class, $this->notePayment('selling/invoice', $this->getPass($ePass)['sale']['invoice']['id'])::class, 'le règlement se note sur la facture');
	}

	private function notePayment(string $page, int $id): \Action {

		return self::runDepositsWithoutPdf($this->eStructure, fn() => $this->runOpen(fn() => $this->runPage($page, 'doUpdatePaymentCollection', 'POST', [
			'id' => (string)$id,
			'origin' => 'pass',
			'payment' => ['', ''],
			'method' => [$this->getPaid(\Clock::date())['method'], ''],
			'status' => [\payment\Payment::PAID, ''],
			'amountIncludingVat' => ['10', ''],
			'paidAt' => [\Clock::date(), '']
		])));

	}

	// Le seul règlement de l'abonnement, supprimé par sa route
	private function deletePayment(Pass $ePass): void {

		$cPayment = \payment\Payment::model()
			->select(['id', 'source'])
			->whereSale($ePass['sale'])
			->getCollection();

		$this->assertEquals([\payment\Payment::INVOICE], $cPayment->makeArray(fn(\payment\Payment $ePayment) => $ePayment['source']), 'décor : un seul règlement, noté sur la facture');

		$action = $this->runOpen(fn() => $this->runPage('payment/payment', 'doDelete', 'POST', ['id' => (string)$cPayment->first()['id']]));

		$this->assertEquals(\ReloadAction::class, $action::class, 'le règlement se supprime : '.json_encode($this->describeAction($action)));

	}

	// Comme `CardDebitTest::payByHand()` : un règlement de plus sur la vente, ceux d'avant gardés
	private function payByHand(Pass $ePass, float $amount): void {

		$ePayment = new \payment\Payment([
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => \Clock::date(),
		]);

		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePass['sale']['id']), new \Collection([$ePayment])));

	}

	// Les débits de la 1re échéance de chaque abonnement, tous à la même date, devenus illisibles le lendemain
	private function debitUnknown(array $passes): string {

		foreach($passes as $ePass) {
			$dueAt = $this->saveCardBefore($ePass);
		}

		CardProviderFixture::$outcome = PassCardLib::WAITING;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		CardProviderFixture::$outcome = PassCardLib::UNKNOWN;

		$this->setClock(self::addDays($dueAt, 1).' 06:05:00');
		$this->resume(Payment::PROCESSING);

		foreach($passes as $ePass) {
			$this->assertEquals([Payment::UNKNOWN, FALSE], $this->readCard($ePass, 1), 'décor : le débit est illisible, sans e-mail parti');
		}

		return $dueAt;

	}

	// La reprise de nuit des débits illisibles, `$days` jours après l'échéance, et les e-mails qu'elle envoie au client
	private function resumeNight(Pass $ePass, string $dueAt, int $days, string $outcome): \Collection {

		CardProviderFixture::$outcome = $outcome;

		$this->setClock(self::addDays($dueAt, $days).' 04:25:00');

		return $this->getEmails($ePass, fn() => $this->resume(Payment::UNKNOWN));

	}

	/**
	 * La passe du matin, à l'heure du débit : le nombre d'échéances débitées, et le texte des e-mails que le client reçoit.
	 *
	 * @return array{0: int, 1: array}
	 */
	private function runMorning(Pass $ePass, string $date): array {

		$this->setClock($date.' 07:00:00');

		$debited = NULL;

		$cEmail = $this->getEmails($ePass, function() use(&$debited): void {
			$debited = $this->debit();
		});

		return [$debited, $cEmail->makeArray(fn(\mail\Email $eEmail) => html_entity_decode($eEmail['text'], ENT_QUOTES))];

	}

	// Pour chaque texte d'e-mail, s'il dit passée l'échéance de la date donnée
	private function findDue(array $texts, string $dueAt): array {
		return array_map(fn(string $text) => str_contains($text, 'tombait le '.PassUi::getDate($dueAt)), $texts);
	}

	// Les e-mails que le client de l'abonnement reçoit du geste
	private function getEmails(Pass $ePass, \Closure $run): \Collection {

		$email = $ePass['customer']['email'];

		// La table se lit à partir de son dernier e-mail : le destinataire n'y a pas d'index
		$eEmailLast = \mail\Email::model()
			->select('id')
			->sort(['id' => SORT_DESC])
			->get();

		$this->runListened($email, $run);

		return \mail\Email::model()
			->select(['id', 'subject', 'text'])
			->whereId('>', $eEmailLast->empty() ? 0 : $eEmailLast['id'])
			->whereTo($email)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	// Pour chaque e-mail, s'il porte l'offre de l'abonnement donné
	private function getMarked(\Collection $cEmail, Pass $ePass): array {
		return $cEmail->makeArray(fn(\mail\Email $eEmail) => str_contains($eEmail['subject'], $ePass['offer']['name']));
	}

	private function debit(): int {
		return self::runDepositsWithoutPdf($this->eStructure, fn() => $this->runOpen(fn() => PaymentLib::debitCards()));
	}

	private function resume(string $card): void {
		self::runDepositsWithoutPdf($this->eStructure, fn() => $this->runOpen(fn() => PaymentLib::resumeCards($card)));
	}

	// Les échéances que la passe du matin prendrait à cette heure
	private function getDueIds(): array {
		return PaymentLib::getCardDue($this->eStructure, \Clock::datetime())->getIds();
	}

	// Ce qu'une échéance garde de la carte et de son e-mail : l'état du débit, et si l'e-mail est parti
	private function readCard(Pass $ePass, int $position): array {

		$ePayment = $this->getPayment($ePass, $position);

		return [$ePayment['card'], $ePayment['emailedAt'] !== NULL];

	}

	// L'état du débit des deux premières échéances
	private function readCards(Pass $ePass): array {
		return [$this->readCard($ePass, 1)[0], $this->readCard($ePass, 2)[0]];
	}

	private function getPayment(Pass $ePass, int $position): Payment {

		return Payment::model()
			->select(Payment::getSelection())
			->wherePass($ePass)
			->wherePosition($position)
			->get();

	}

	// La commande de la souscription, rendue par sa vue pour le client, ou pour le membre donné : l'abonnement que la page a
	// préparé, et son corps
	private function renderOrder(Pass $ePass, ?string &$html = NULL, \user\User $eUser = new \user\User()): Pass {

		[$data, $html] = $this->runAs($eUser->empty() ? $this->getUser() : $eUser, fn() => $this->renderView('selling/order', '/commande/{id}', ['id' => (string)$ePass['sale']['id']]));

		return $data->ePass;

	}

	// La page de la carte, rendue pour le client
	private function renderCard(Pass $ePass): string {
		return $this->runAs($this->getUser(), fn() => $this->renderView('pass/card', '/commande/{id}/carte', ['id' => (string)$ePass['sale']['id']])[1]);
	}

	// Un geste de la page de la carte, envoyé par le client
	private function runCard(Pass $ePass, string $action, array $input = []): \Action {
		return $this->runAs($this->getUser(), fn() => $this->runOpen(fn() => $this->runPage('pass/card', '/commande/{id}/carte/'.$action, 'POST', $input + ['id' => (string)$ePass['sale']['id']])));
	}

	private function runAs(\user\User $eUser, \Closure $run): mixed {

		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUser);

		try {
			return $run();
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

	}

	// La fiche de l'abonnement, rendue de même pour le producteur, et son corps
	private function renderRecord(Pass $ePass, ?string &$html = NULL): Pass {

		[$data, $html] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);

		return $data->e;

	}

	private static function addDays(string $date, int $days): string {
		return date('Y-m-d', strtotime($date.' '.sprintf('%+d', $days).' days'));
	}

}
?>
