<?php
namespace pass;

require_once __DIR__.'/CardProviderFixture.php';
require_once __DIR__.'/../../payment/test/PartnerProviderFixture.php';

/**
 * Le débit des échéances sur la carte de l'abonnement (`PaymentLib::debitCards()`), par le prestataire de test
 * (`CardProviderFixture`), qui tient les trois temps avec les verrous et les écrivains de `pass` :
 * - la sélection : une échéance due le jour de l'accord ou après, non réglée, les précédentes réglées, une seule fois ;
 *   ni avant l'accord, ni après un retrait, ni avec un lien de paiement actif sur la vente ou sa facture, ni sur un
 *   abonnement résilié ;
 * - le montant : ce qui manque pour couvrir l'échéance, jamais au-dessus ; une hausse d'échéance refusée tant que la
 *   carte est posée, une baisse admise ;
 * - un débit payé écrit le règlement de la vente, sans facture d'acompte ;
 * - un retrait de la carte entre le premier temps et le dernier libère la part, sans compter de refus ;
 * - une résiliation pendant un débit, ou quand il est resté sans réponse, garde l'échéance, ramenée à rien, puis la
 *   retire quand le débit se conclut sans rien prendre ; une livraison annulée ne touche aux échéances que par la même
 *   troncature (`DeliveryLib::cancel()`), éprouvée ici ;
 * - en cours avec sa facture finale, un règlement repris au client ne fait débiter une échéance que si elle est encore
 *   due, et de ce qui en reste dû ; la passe de nuit retire la carte de celui qui ne doit plus rien, et garde celle de
 *   l'abonnement dont un règlement repris pendant la passe rouvre une échéance ;
 * - une échéance réglée autrement puis remboursée pendant son débit, ou sans réponse, reste lue à montant nul jusqu'à ce
 *   que la reprise la conclue, sans rien débiter ni demander au client, qui ne lit sur sa commande que le débit sans
 *   réponse, et la base la garde entière : elle se lit de nouveau quand le remboursement est supprimé ;
 * - la fiche dit d'une échéance ramenée à rien son seul débit tant qu'il attend son issue, puis son règlement s'il a
 *   abouti ;
 * - un refus : l'e-mail d'échec qui réserve celui du jour ; au second refus de suite, la carte est retirée, et la
 *   notification au producteur ne relit que l'échéance de sa structure, au montant que l'e-mail dit au client ; restée en
 *   file, elle garde le montant d'un débit sans réponse, et se tait sur un refus dont l'échéance n'est plus due ;
 * - une échéance réglée en partie puis refusée : l'e-mail, la commande du client, le lien et la notification disent ce
 *   que la carte a tenté, et non le montant de l'échéance ;
 * - sous un prestataire de lien (`payment\PartnerProviderFixture`), le refus crée le lien de repli sur la vente de la
 *   souscription, ou sur sa facture finale une fois générée, et l'e-mail porte son adresse ; avant sa génération, il part
 *   sans lien ; un lien créé sur la facture pendant le débit est remplacé, ou reste seul quand son retrait échoue ; une
 *   échéance réglée pendant la création du lien voit son lien retiré et ne reçoit aucun e-mail, carte retirée comprise ;
 *   réglée avant le verrou, seule ou avec la suivante, elle ne reçoit ni lien ni e-mail ;
 * - résilié, rien n'étant plus dû, l'abonnement dont le débit est sans réponse reste sous « Débits à confirmer », avec la
 *   somme demandée à la carte, comme sur sa fiche, et sans montant quand la base ne la garde plus ;
 * - une échéance que la carte a peut-être prise ne se relance pas, son débit sans réponse ou en cours depuis la veille ;
 * - une échéance en cours de débit ferme l'enregistrement d'une autre carte ;
 * - l'e-mail du jour d'une échéance débitée dit le montant débité ; celui d'une échéance que la carte débite encore, ou
 *   débitera le lendemain, attend l'issue : débitée, elle reçoit l'e-mail du montant, illisible, une mise en garde
 *   puis l'e-mail de l'issue, sauf réglée autrement sans que le débit aboutisse ;
 * - une carte enregistrée le jour d'une échéance après le débit du matin la débite le lendemain, et le tableau le dit ;
 *   une échéance que la carte ne prend pas (réclamée par e-mail, après une précédente impayée, sous un lien actif)
 *   n'a pas de date de débit.
 *
 * Lancement : dev/test package=pass file=CardDebit
 */
class CardDebitTest extends PassFixtureTest {

	public function setUp(): void {

		parent::setUp();

		CardProviderFixture::install();

		// Un compte de paiement en ligne posé sur la structure 4 par un autre test créerait un lien au premier refus, et ce
		// lien fermerait le débit de l'échéance suivante
		\payment\PartnerProviderFixture::install();
		\payment\PartnerLib::clearCache();

	}

	public function tearDown(): void {

		\payment\PartnerProviderFixture::uninstall();
		\payment\PartnerLib::clearCache();
		CardProviderFixture::uninstall();

		parent::tearDown();

	}

	public function testDebit(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->setClock($dueAt.' 07:00:00');

		$this->assertEquals(1, $this->debitOnly(), 'la 1re échéance se débite le matin de son jour');

		$ePayment = $this->getPayment($ePass, 1);

		$this->assertEquals(Payment::PAID, $ePayment['card']);
		$this->assertTrue($ePayment['cardPayment']->notEmpty(), 'le règlement du débit est noté sur l\'échéance');
		$this->assertEquals([10.0], CardProviderFixture::$amounts, 'le débit vaut l\'échéance');

		$ePaymentSale = \payment\Payment::model()
			->select(['status', 'amountIncludingVat', 'sale'])
			->whereId($ePayment['cardPayment'])
			->get();

		$this->assertEquals(\payment\Payment::PAID, $ePaymentSale['status']);
		$this->assertEquals(10.0, $ePaymentSale['amountIncludingVat']);
		$this->assertTrue($ePaymentSale['sale']->is($ePass['sale']));

		$this->assertEquals([\selling\Sale::PARTIAL_PAID, 0], [
			\selling\SaleLib::getById($ePass['sale']['id'])['paymentStatus'],
			\selling\Invoice::model()->whereDepositSale($ePass['sale'])->count()
		], 'le débit payé règle la vente en partie, sans facture d\'acompte');

		$this->assertEquals(0, $this->debitOnly(), 'une échéance déjà débitée ne se débite pas deux fois');
		$this->assertEquals(1, count(CardProviderFixture::$amounts));

		// L'e-mail de 08:00 dit le montant débité
		$this->setClock($dueAt.' 08:00:00');

		$this->assertEquals(1, $this->runOpen(fn() => PaymentLib::emailDue()), 'l\'échéance débitée reçoit son e-mail');

		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
		PaymentLib::fill($ePassRead);
		PaymentLib::fillDue($ePassRead);

		[, $text] = MailUi::getDueMail($ePassRead, $ePassRead['cPayment'][1], 10.0);
		$this->assertTrue(str_contains($text, 'Le débit de '.\util\TextUi::money(10.0).' sur la carte'));

		// L'échéance suivante, le mois d'après
		$this->setClock($this->getPayment($ePass, 2)['dueAt'].' 07:00:00');

		$this->assertEquals(1, $this->debitOnly());
		$this->assertEquals(Payment::PAID, $this->getPayment($ePass, 2)['card']);

	}

	// Une échéance due avant l'accord n'est jamais débitée, et les suivantes attendent qu'elle soit réglée
	public function testBeforeConsent(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);

		$this->setClock($this->getPayment($ePass, 1)['dueAt'].' 09:00:00');
		$this->setClock(date('Y-m-d', strtotime(\Clock::date().' + 1 day')).' 06:30:00');

		$this->saveCard($ePass);

		// Le matin même, où la carte prendrait encore l'échéance de la veille : seul l'accord la lui ferme
		$this->setClock(\Clock::date().' 07:00:00');

		$this->assertEquals(0, $this->debit(), 'l\'échéance de la veille de l\'accord ne se débite pas');

		$this->setClock($this->getPayment($ePass, 2)['dueAt'].' 07:00:00');

		$this->assertEquals(0, $this->debit(), 'une échéance précédente non réglée bloque le débit');
		$this->assertEquals(NULL, $this->getPayment($ePass, 1)['card'], 'l\'échéance d\'avant l\'accord n\'est pas tentée');
		$this->assertEquals(NULL, $this->getPayment($ePass, 2)['card']);

	}

	public function testStopped(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->assertTrue(PassLib::stopCard(PassLib::getById($ePass['id'], Pass::getSelection())));

		$this->setClock($dueAt.' 07:00:00');

		$this->assertEquals(0, $this->debit(), 'aucun débit après le retrait de la carte');
		$this->assertEquals([], CardProviderFixture::$amounts);

	}

	// Une échéance lue avant un retrait ne passe pas en cours au premier temps (changement de carte)
	public function testSelectedThenStopped(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->setClock($dueAt.' 07:00:00');

		$cPayment = PaymentLib::getCardDue($this->eStructure, \Clock::datetime())->find(fn(Payment $ePayment) => $ePayment['pass']->is($ePass));
		$this->assertEquals(1, $cPayment->count());

		PassLib::stopCard(PassLib::getById($ePass['id'], Pass::getSelection()));

		$this->assertTrue(PaymentLib::startCard($cPayment->first())->empty());
		$this->assertEquals(NULL, $this->getPayment($ePass, 1)['card'], 'aucun débit en cours, aucun refus compté');

	}

	// Un lien de paiement actif sur la vente : le client le paierait aussi
	public function testLinked(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->setClock($dueAt.' 07:00:00');

		// Écrit sans build() : le lien n'est pas le sujet, seul compte qu'il soit actif sur la vente
		$eLink = new \payment\Link([
			'structure' => $this->eStructure,
			'source' => \payment\Link::SALE,
			'sale' => $ePass['sale'],
			'partner' => \payment\Link::STRIPE,
			'amountIncludingVat' => 10.0,
			'validUntil' => date('Y-m-d', strtotime($dueAt.' + 10 days')),
			'status' => \payment\Link::ACTIVE,
			'url' => 'https://example.org/lien',
			'createdBy' => $this->getUser(),
		]);

		\payment\Link::model()->insert($eLink);

		$this->assertEquals(0, $this->debit(), 'un lien de paiement actif empêche le débit');

		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
		PassLib::fillCard($ePassRead);

		$this->assertEquals(NULL, $ePassRead['cardNextAt'], 'et aucun débit n\'est annoncé');

	}

	/**
	 * Un lien de paiement actif sur la facture finale, que le client paierait aussi : la fiche n'annonce aucun débit et la
	 * carte ne prend pas l'échéance. Le lien clos, la fiche annonce le débit et la carte prend l'échéance.
	 */
	public function testLinkedInvoice(): void {

		$ePass = $this->subscribeSettled(0);
		$this->payByHand($ePass, -10.0);

		$dueAt = $this->getPayment($ePass, 3)['dueAt'];
		$eLink = $this->createFinalLink($ePass, 10.0, date('Y-m-d', strtotime($dueAt.' + 10 days')));

		foreach([
			'lien actif' => [\payment\Link::ACTIVE, 10.0, NULL, []],
			'lien clos' => [\payment\Link::INACTIVE, NULL, $dueAt, [10.0]],
		] as $case => [$status, $amountLinked, $debitAt, $amounts]) {

			// Écrit sans build() : seul compte que le lien soit actif ou clos
			\payment\Link::model()->update($eLink, ['status' => $status]);

			$this->setClock($dueAt.' 06:30:00');

			$ePassRecord = $this->renderRecord($ePass);

			$this->assertEquals(
				[$amountLinked, $debitAt],
				[$ePassRecord['cardLink']->empty() ? NULL : (float)$ePassRecord['cardLink']['amountIncludingVat'], $ePassRecord['cardNextAt']],
				$case.' : le lien et le jour du prochain débit sur la fiche'
			);

			$this->setClock($dueAt.' 07:00:00');

			$this->assertEquals([count($amounts), $amounts], [$this->debit(), CardProviderFixture::$amounts], $case.' : ce que la carte débite');

		}

	}

	public function testCanceled(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->setClock($dueAt.' 06:00:00');

		$this->cancelDone($ePass, 1);

		$this->assertEquals([[5.0, FALSE]], $this->readPayments($ePass), 'témoin : résilié après une livraison, 5 € restent à régler ce jour');

		// Écrit sans build() : la résiliation arrête aussi la carte (`PassLib::cancel()`), et seul compte ici le statut
		Pass::model()->update($ePass, ['cardStoppedAt' => NULL]);
		$this->assertTrue(PassLib::getById($ePass['id'], Pass::getSelection())->hasCard(), 'témoin : la carte est posée');

		$this->setClock($dueAt.' 07:00:00');

		$this->assertEquals(0, $this->debit(), 'un abonnement résilié ne se débite pas');

	}

	// Un abonnement terminé dont une échéance reste due se débite encore
	public function testClosed(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		// Écrit sans build() : seul compte le statut que laisse la dernière livraison faite
		Pass::model()->update($ePass, ['status' => Pass::CLOSED]);

		$this->setClock($dueAt.' 07:00:00');

		$this->assertEquals(1, $this->debit());

		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
		$this->assertTrue($ePassRead->acceptStopCard(), 'le client retire sa carte d\'un abonnement terminé');

	}

	// Le client retire sa carte pendant le débit : la part se libère, sans refus compté
	public function testStoppedDuringDebit(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->setClock($dueAt.' 07:00:00');

		CardProviderFixture::$between = function(Payment $ePayment) use($ePass) {

			$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());

			$this->assertTrue($ePassRead->acceptStopCard(), 'le retrait reste ouvert pendant un débit');
			PassLib::stopCard($ePassRead);

			// Le retrait chez le prestataire attend la fin du débit
			$this->assertFalse(PassLib::forgetCard($ePassRead));

		};

		$this->assertEquals(0, $this->debit());

		$ePayment = $this->getPayment($ePass, 1);

		$this->assertEquals(NULL, $ePayment['card'], 'la part libérée rend l\'échéance');
		$this->assertTrue($ePayment['cardPayment']->empty());
		$this->assertEquals([], CardProviderFixture::$forgets);

		// La passe de nuit retire la carte chez le prestataire, puis vide son identifiant
		$this->runOpen(fn() => PassLib::forgetCards());

		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());

		$this->assertEquals(['seti_carte'.$ePass['id']], CardProviderFixture::$forgets);
		$this->assertEquals(NULL, $ePassRead['cardExternalId']);
		$this->assertDiffer(NULL, $ePassRead['cardStoppedAt']);

	}

	// Une résiliation pendant le débit : l'échéance en cours reste, ramenée à rien, puis se retire à la libération
	public function testCanceledDuringDebit(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->setClock($dueAt.' 07:00:00');

		CardProviderFixture::$between = function(Payment $ePayment) use($ePass) {

			$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
			PaymentLib::fill($ePassRead);

			PaymentLib::truncate($ePassRead, 0.0);

			$this->assertEquals(0.0, $this->getPayment($ePass, 1)['amount'], 'l\'échéance en cours est ramenée à rien, pas retirée');
			$this->assertTrue($this->getPayment($ePass, 2)->empty());

		};

		$this->assertEquals(0, $this->debit());
		$this->assertTrue($this->getPayment($ePass, 1)->empty(), 'la libération retire l\'échéance ramenée à rien');

	}

	// La fiche d'un abonnement résilié sans livraison pendant un débit : l'échéance ramenée à rien ne dit que ce débit
	public function testPagesCanceledDuringDebit(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::WAITING;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$this->cancelDone($ePass, 0);

		$this->assertEquals([[0.0, Payment::PROCESSING]], $this->readCards($ePass, $html), 'témoin : une échéance à montant nul, en cours de débit');

		$this->assertEquals(['débit en cours sur la carte'], $this->readRecordRows($html, 'payments'), 'son débit en cours, ni réglée ni à régler');

	}

	/**
	 * Le même quand le prestataire avait déjà prélevé les 10 € : le débit se conclut payé, et la fiche dit ce règlement avec
	 * son jour, à rendre au client.
	 */
	public function testPagesCanceledPaid(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::WAITING;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$this->cancelDone($ePass, 0);

		// Les deux écritures du connecteur quand la part ne se libère plus (`\stripe\PassCardLib::finish()`)
		$this->payByHand($ePass, 10.0, collected: TRUE);

		$ePayment = $this->getPayment($ePass, 1);
		$ePayment['pass'] = PassLib::getById($ePass['id'], Pass::getSelection());
		PaymentLib::concludeCard($ePayment, PassCardLib::PAID);

		$this->assertEquals([[0.0, Payment::PAID]], $this->readCards($ePass, $html), 'témoin : une échéance à montant nul, débitée');
		$this->assertEquals([$this->getSettledText()], $this->readRecordRows($html, 'payments'), 'le règlement et son jour, et lui seul');

	}

	// Un débit sans réponse, l'échéance réglée autrement : la fiche la dit réglée, et plus son débit à vérifier
	public function testPagesPaidUnknown(): void {

		[$ePass] = $this->subscribeUnknown();

		$this->payByHand($ePass, 10.0);

		$this->assertEquals([10.0, Payment::UNKNOWN], $this->readCards($ePass, $html)[0], 'témoin : l\'échéance entière, son débit sans réponse');

		$rows = $this->readRecordRows($html, 'payments');

		$this->assertEquals([$this->getSettledText(), FALSE], [$rows[0], str_contains(implode(' ', $rows), 'Débit à confirmer')], 'réglée, sans rien dire de son débit');

	}

	/**
	 * Résilié sans livraison quand le débit est resté sans réponse : il a pu aboutir, et la reprise ne le cherche que par
	 * son échéance, qui reste, ramenée à rien. Conclu au refus, l'échéance se retire, sans e-mail ni lien de paiement.
	 */
	public function testCanceledUnknown(): void {

		[$ePass, $dueAt] = $this->subscribeUnknown();

		$this->cancelDone($ePass, 0);

		$this->assertEquals([0.0], $this->readPaymentsWritten($ePass), 'la base garde l\'échéance, à montant nul');
		$this->assertEquals([[0.0, Payment::UNKNOWN]], $this->readCards($ePass), 'la fiche aussi, son débit sans réponse');
		$this->assertDebitShown($ePass, $dueAt, NULL);

		$this->installLinkProvider();

		$cEmail = $this->resumeNight($ePass, $dueAt, 2, PassCardLib::FAILED);

		$this->assertEquals([], $this->readPaymentsWritten($ePass), 'le débit refusé, l\'échéance se retire');
		$this->assertEquals([0, 0], [$cEmail->count(), $this->getLinks($ePass)->count()], 'ni e-mail ni lien de paiement');

	}

	/**
	 * Résilié sans livraison pendant un débit, l'échéance réglée autrement puis remboursée : la base lui garde ses 10 €, et
	 * rien n'est plus dû. La reprise libère le débit sans rien prendre, et l'échéance n'est plus lue. Le remboursement
	 * supprimé, elle l'est de nouveau.
	 */
	public function testRefundedDuringDebit(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::WAITING;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$this->cancelRefunded($ePass);

		$this->assertEquals([10.0], $this->readPaymentsWritten($ePass), 'témoin : la base garde l\'échéance entière');
		$this->assertEquals([[0.0, Payment::PROCESSING]], $this->readCards($ePass), 'la fiche la garde à montant nul');
		$this->assertEquals([[0.0, TRUE]], $this->readPayments($ePass), 'sans rien lui demander');

		CardProviderFixture::$outcome = PassCardLib::PAID;
		$this->resume(Payment::PROCESSING);

		$this->assertEquals(0.0, PaymentLib::getPaid(\selling\SaleLib::getById($ePass['sale']['id'])), 'rien n\'est débité');
		$this->assertEquals([10.0], $this->readPaymentsWritten($ePass), 'la base garde l\'échéance entière');

		$ePayment = $this->getPayment($ePass, 1);

		$this->assertEquals([NULL, NULL, TRUE], [$ePayment['card'], $ePayment['cardAt'], $ePayment['cardPayment']->empty()], 'sans son débit');
		$this->assertEquals([], $this->readPayments($ePass), 'la fiche ne la montre plus');

		$this->deleteLastPayment($ePass);

		$this->assertEquals([[10.0, TRUE]], $this->readPayments($ePass), 'le remboursement supprimé, l\'échéance est de nouveau réglée');

	}

	/**
	 * Le même quand le débit est resté sans réponse : la reprise de nuit retrouve l'échéance et conclut au refus, sans
	 * e-mail ni lien de paiement pour une somme qui n'est plus due. La notification au producteur, restée en file, dit les
	 * 10 € que la carte a pu prendre, puis plus rien une fois le refus connu.
	 */
	public function testRefundedUnknown(): void {

		[$ePass, $dueAt] = $this->subscribeUnknown();

		$this->cancelRefunded($ePass);

		$this->assertEquals([10.0], $this->readPaymentsWritten($ePass), 'témoin : la base garde l\'échéance entière');
		$this->assertEquals([[0.0, Payment::UNKNOWN]], $this->readCards($ePass), 'la fiche la garde à montant nul');
		$this->assertEquals(10.0, $this->describeFailed($ePass, 1)['content']['amount'], 'la notification dit ce que la carte a pu prendre');
		$this->assertDebitShown($ePass, $dueAt, 10.0);

		$this->installLinkProvider();

		$cEmail = $this->resumeNight($ePass, $dueAt, 2, PassCardLib::FAILED);

		$this->assertEquals(Payment::FAILED, $this->getPayment($ePass, 1)['card'], 'le débit est conclu');
		$this->assertEquals([0, 0], [$cEmail->count(), $this->getLinks($ePass)->count()], 'ni e-mail ni lien de paiement');
		$this->assertTrue($this->describeFailed($ePass, 1)->empty(), 'ni notification');

	}

	/**
	 * Le remboursement laissé sur l'avoir, où la résiliation le note : la vente garde ses 10 € reçus, et l'échéance reste
	 * réglée, comme celles de tout abonnement résilié puis remboursé. Le débit refusé, le client n'en reçoit rien.
	 */
	public function testRefundedOnCreditNoteUnknown(): void {

		[$ePass, $dueAt] = $this->subscribeUnknown();

		$this->payByHand($ePass, 10.0, invoiced: FALSE);
		$this->cancelDone($ePass, 0, $this->getRefund());

		$this->assertEquals(0.0, PaymentLib::getPaid(\selling\SaleLib::getById($ePass['sale']['id'])), 'témoin : les 10 € sont rendus');
		$this->assertEquals([[10.0, Payment::UNKNOWN]], $this->readCards($ePass), 'l\'échéance entière, son débit sans réponse');
		$this->assertEquals([[10.0, TRUE]], $this->readPayments($ePass), 'réglée');

		$this->installLinkProvider();

		$cEmail = $this->resumeNight($ePass, $dueAt, 2, PassCardLib::FAILED);

		$this->assertEquals(Payment::FAILED, $this->getPayment($ePass, 1)['card'], 'le débit est conclu');
		$this->assertEquals([0, 0], [$cEmail->count(), $this->getLinks($ePass)->count()], 'ni e-mail ni lien de paiement');

	}

	// Le même, sur la commande du client : elle dit le débit sans réponse, et rien d'un règlement qu'il n'a plus à faire
	public function testOrderRefundedUnknown(): void {

		[$ePass] = $this->subscribeUnknown();

		$otherwise = 'Ne réglez pas cette échéance autrement pour le moment.';

		$this->renderOrder($ePass, $html);
		$this->assertTrue(str_contains($html, $otherwise), 'témoin : les 10 € encore dus, il est mis en garde contre un second règlement');

		$this->cancelRefunded($ePass);

		$ePassOrder = $this->renderOrder($ePass, $html);

		$this->assertEquals([[0.0, Payment::UNKNOWN]], $ePassOrder['cPayment']->makeArray(fn(Payment $ePayment) => [$ePayment['amount'], $ePayment['card']]), 'témoin : une échéance à montant nul, son débit sans réponse');
		$this->assertEquals([TRUE, FALSE], [str_contains($html, s("Un débit de votre carte n'est pas encore confirmé.")), str_contains($html, $otherwise)], 'le débit seul');

	}

	/**
	 * Un débit sans réponse, 20 € réglés à la main, résilié après deux livraisons faites, puis ces 20 € repris : il doit
	 * 10 €, que le débit a peut-être pris. La console ne compte pas la 2e échéance, que la base garde.
	 */
	public function testWithdrawnUnknown(): void {

		[$ePass] = $this->subscribeUnknown();

		$this->payByHand($ePass, 20.0);
		$this->cancelDone($ePass, 2);
		$this->payByHand($ePass, -20.0);

		$this->assertEquals([10.0, 10.0], $this->readPaymentsWritten($ePass), 'témoin : la base garde deux échéances');
		$this->assertEquals([[10.0, FALSE]], $this->readPayments($ePass), 'la fiche demande les 10 € dus');

		$this->setClock(date('Y-m-d', strtotime($this->getPayment($ePass, 2)['dueAt'].' + 1 day')).' 12:00:00');

		$ePassLate = PassLib::getById($ePass['id'], Pass::getSelection());
		PaymentLib::fillLate(new \Collection([new \Collection([$ePass['id'] => $ePassLate])]));

		$this->assertEquals([1, 0.0], [$ePassLate['ePaymentToConfirm']['position'] ?? NULL, $ePassLate['owed']], 'la 1re échéance à confirmer, et rien d\'autre à régler');

	}

	// En cours, 30 € réglés et deux livraisons annulées, leurs 10 € rendus sur l'avoir, puis 10 € repris sur la finale : il
	// doit encore 10 €, la nuit lui laisse sa carte, et elle prend la 3e échéance à sa date
	public function testWithdrawnOwed(): void {

		$ePass = $this->subscribeSettled(2);

		$this->refundOverpaid($ePass);
		$this->payByHand($ePass, -10.0);

		$this->setClock($this->getPayment($ePass, 3)['dueAt'].' 04:25:00');
		$this->runOpen(fn() => PassLib::forgetCards());

		$this->setClock($this->getPayment($ePass, 3)['dueAt'].' 07:00:00');

		$this->assertEquals([1, [10.0]], [$this->debit(), CardProviderFixture::$amounts], 'la 3e échéance se débite, pour les 10 € dus');

	}

	/**
	 * Trois livraisons annulées et 20 € repris : 10 € réglés pour 15 € dus. La carte prend les 5 € dus sur la 2e échéance, que
	 * la base garde à 10 €, et rien de la 3e à sa date.
	 */
	public function testWithdrawnReduced(): void {

		$ePass = $this->subscribeOwedReduced();

		$this->assertEquals([10.0, 10.0, 10.0], $this->readPaymentsWritten($ePass), 'témoin : la base garde les trois échéances entières');

		$this->setClock($this->getPayment($ePass, 2)['dueAt'].' 07:00:00');

		$this->assertEquals([1, [5.0]], [$this->debit(), CardProviderFixture::$amounts], 'la 2e échéance se débite des 5 € dus');
		$this->assertEquals(15.0, PaymentLib::getPaid(\selling\SaleLib::getById($ePass['sale']['id'])), 'il a réglé les 15 € dus');
		$this->assertEquals([[10.0, TRUE], [5.0, TRUE]], $this->readPayments($ePass), 'ses deux échéances sont réglées');

		$this->setClock($this->getPayment($ePass, 3)['dueAt'].' 07:00:00');

		$this->assertEquals([0, [5.0]], [$this->debit(), CardProviderFixture::$amounts], 'la 3e échéance ne se débite pas');

	}

	// Trois livraisons annulées et 10 € repris : 20 € réglés pour 15 € dus, la carte ne prend pas la 3e échéance, et la
	// passe de nuit la retire
	public function testWithdrawnNotOwed(): void {

		$ePass = $this->subscribeSettled(3);

		$this->payByHand($ePass, -10.0);

		$this->assertEquals(10.0, $this->getPayment($ePass, 3)['amount'], 'témoin : la base garde la 3e échéance');

		$this->setClock($this->getPayment($ePass, 3)['dueAt'].' 07:00:00');

		$this->assertEquals([0, []], [$this->debit(), CardProviderFixture::$amounts], 'rien ne se débite');
		$this->assertTrue(PassLib::getById($ePass['id'], Pass::getSelection())->hasCard(), 'témoin : la carte est encore enregistrée');

		$this->runOpen(fn() => PassLib::forgetCards());

		$this->assertFalse(PassLib::getById($ePass['id'], Pass::getSelection())->hasCard(), 'la passe de nuit la retire');

	}

	/**
	 * La passe de nuit lit l'abonnement tout réglé, et 10 € sont repris au client avant qu'elle retire sa carte : la 3e
	 * échéance est de nouveau à régler, la carte reste et la débitera. Les 10 € notés de nouveau, la carte se retire.
	 */
	public function testForgetCardsReopened(): void {

		$ePass = $this->subscribeSettled(0);

		$ePassSettled = PassLib::getById($ePass['id'], Pass::getSelection());

		$this->assertEquals([[10.0, TRUE], [10.0, TRUE], [10.0, TRUE]], $this->readPayments($ePass), 'témoin : tout est réglé quand la passe le lit');

		$this->payByHand($ePass, -10.0);

		$this->assertFalse(PassLib::stopCard($ePassSettled, ifUnused: TRUE), 'une échéance rouverte : la carte reste');

		$this->runOpen(fn() => PassLib::forgetCards());

		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());

		$this->assertEquals([NULL, 'seti_carte'.$ePass['id'], []], [$ePassRead['cardStoppedAt'], $ePassRead['cardExternalId'], CardProviderFixture::$forgets], 'la passe entière la laisse aussi, chez le prestataire comme ici');

		$this->payByHand($ePass, 10.0);

		$this->assertTrue(PassLib::stopCard($ePassSettled, ifUnused: TRUE), 'témoin : tout réglé, la carte se retire');

	}

	public function testAmount(): void {

		[$ePass] = $this->subscribeWithCard();

		$ePayment = $this->getPayment($ePass, 2);

		$ePayment['amount'] = 12.0;

		$this->assertThrows(fn() => PaymentLib::update($ePayment, ['amount']), 'une échéance ne monte pas sur un abonnement à carte');

		$ePayment['amount'] = 8.0;
		PaymentLib::update($ePayment, ['amount']);

		$this->assertEquals(8.0, $this->getPayment($ePass, 2)['amount'], 'une baisse passe');

		$ePaymentNew = new Payment([
			'pass' => $ePass,
			'structure' => $this->eStructure,
			'position' => 4,
			'dueAt' => $this->getPayment($ePass, 3)['dueAt'],
			'amount' => 2.0,
		]);

		$this->assertThrows(fn() => PaymentLib::create($ePaymentNew), 'aucune échéance ne s\'ajoute sur un abonnement à carte');

		// Le débit couvre ce qui manque, jamais plus que l'échéance
		$this->setClock($this->getPayment($ePass, 1)['dueAt'].' 07:00:00');
		$this->debit();

		$this->setClock($this->getPayment($ePass, 2)['dueAt'].' 07:00:00');
		$this->debit();

		$this->assertEquals([10.0, 8.0], CardProviderFixture::$amounts);

	}

	public function testFailed(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::FAILED;
		CardProviderFixture::$failure = Payment::INSUFFICIENT;

		$this->setClock($dueAt.' 07:00:00');

		$this->assertEquals(0, $this->debit());

		$ePayment = $this->getPayment($ePass, 1);

		$this->assertEquals(Payment::FAILED, $ePayment['card']);
		$this->assertEquals(Payment::INSUFFICIENT, $ePayment['cardFailure']);
		$this->assertDiffer(NULL, $ePayment['emailedAt'], 'l\'e-mail d\'échec réserve celui du jour');

		$this->assertEquals(0, $this->runOpen(fn() => PaymentLib::emailDue()), 'le client ne reçoit pas l\'e-mail du jour après celui du refus');

		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
		$this->assertTrue($ePassRead->hasCard(), 'un premier refus garde la carte');

		// L'échéance refusée ne se retente pas
		$this->assertEquals(0, $this->debit());
		$this->assertEquals(1, count(CardProviderFixture::$amounts));

		// Réglée à la main, l'échéance suivante se débite, et refusée de nouveau, la carte est retirée
		$this->payByHand($ePass, 10.0);

		$this->setClock($this->getPayment($ePass, 2)['dueAt'].' 07:00:00');

		$this->assertEquals(0, $this->debit());

		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());

		$this->assertDiffer(NULL, $ePassRead['cardStoppedAt'], 'au second refus de suite, la carte est retirée');
		$this->assertEquals(NULL, $ePassRead['cardExternalId'], 'et retirée chez le prestataire');

		PassLib::fillCard($ePassRead);
		$this->assertTrue($ePassRead['cardStoppedFailed']);

	}

	// Le client retire lui-même la carte qui en a remplacé une autre : les refus de l'ancienne ne font pas dire la
	// nouvelle retirée après deux refus, ni avant son retrait chez le prestataire, ni après
	public function testStoppedByCustomer(): void {

		foreach([
			'deux refus sur l\'ancienne' => [2, 0],
			'un refus sur chacune' => [1, 1]
		] as $case => [$failuresOld, $failuresNew]) {

			[$ePass] = $this->subscribeWithCard();

			for($position = 1; $position <= $failuresOld; $position++) {
				$this->failDebit($ePass, $position);
			}

			$stopped = ($failuresOld === 2);

			$this->assertEquals([$stopped, $stopped], $this->getStoppedFailed($ePass), $case.' : témoin, l\'ancienne n\'est dite retirée qu\'au second refus');

			$this->setClock(\Clock::date().' 10:00:00');
			$this->saveCard($ePass);

			for($position = $failuresOld + 1; $position <= $failuresOld + $failuresNew; $position++) {
				$this->failDebit($ePass, $position);
			}

			$this->setClock(\Clock::date().' 11:00:00');

			$this->assertTrue(PassLib::stopCard(PassLib::getById($ePass['id'], Pass::getSelection())), $case.' : décor, le client retire la nouvelle carte');
			$this->assertTrue(PassLib::getById($ePass['id'], Pass::getSelection())->hasCardStopping(), $case.' : décor, le retrait attend chez le prestataire');
			$this->assertEquals([FALSE, FALSE], $this->getStoppedFailed($ePass), $case.', retrait en attente : la commande et la fiche ne disent pas deux refus');

			$this->assertTrue($this->runOpen(fn() => PassLib::forgetCard($ePass)));
			$this->assertEquals(NULL, PassLib::getById($ePass['id'], Pass::getSelection())['cardExternalId'], $case.' : décor, la carte est retirée chez le prestataire');
			$this->assertEquals([FALSE, FALSE], $this->getStoppedFailed($ePass), $case.', retrait fait : la commande et la fiche ne disent pas deux refus');

		}

	}

	// Deux refus de suite sur la carte qui en a remplacé une autre : son retrait automatique se dit, avant son retrait chez
	// le prestataire comme après, y compris sur un abonnement dont ce retrait vidait encore la date de l'accord
	public function testStoppedAfterReplacement(): void {

		[$ePass] = $this->subscribeWithCard();

		$this->failDebit($ePass, 1);

		$this->setClock(\Clock::date().' 10:00:00');
		$this->saveCard($ePass);

		CardProviderFixture::$forgotten = FALSE;

		$this->failDebit($ePass, 2);
		$this->assertTrue(PassLib::getById($ePass['id'], Pass::getSelection())->hasCard(), 'le premier refus de la nouvelle carte la garde');

		$this->failDebit($ePass, 3);
		$this->assertTrue(PassLib::getById($ePass['id'], Pass::getSelection())->hasCardStopping(), 'décor : le second la retire, et son retrait attend chez le prestataire');
		$this->assertEquals([TRUE, TRUE], $this->getStoppedFailed($ePass), 'retrait en attente : la commande et la fiche disent les deux refus');

		CardProviderFixture::$forgotten = TRUE;

		$this->runOpen(fn() => PassLib::forgetCards());

		$this->assertEquals(NULL, PassLib::getById($ePass['id'], Pass::getSelection())['cardExternalId'], 'décor : la carte est retirée chez le prestataire');
		$this->assertEquals([TRUE, TRUE], $this->getStoppedFailed($ePass), 'retrait fait : elles les disent encore');

		// Écrit sans build() : l'état que laissait un retrait chez le prestataire quand il effaçait encore la date
		Pass::model()->update($ePass, ['cardConsentAt' => NULL]);

		$this->assertEquals([TRUE, TRUE], $this->getStoppedFailed($ePass), 'sans la date de l\'accord : elles les disent encore');

	}

	// Sous un prestataire de lien, le refus crée le lien de repli de l'échéance sur la vente de la souscription, et
	// l'e-mail d'échec en porte l'adresse
	public function testFailedLink(): void {

		$this->installLinkProvider();

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::FAILED;
		CardProviderFixture::$failure = Payment::INSUFFICIENT;

		$this->setClock($dueAt.' 07:00:00');

		$cEmail = $this->getEmails($ePass, fn() => $this->debit());

		$cLink = $this->getLinks($ePass);

		$this->assertEquals(1, $cLink->count(), 'le refus crée un lien sur la vente de la souscription');

		$eLink = $cLink->first();

		$this->assertEquals(
			[\payment\Link::SALE, \payment\Link::ACTIVE, 10.0, date('Y-m-d', strtotime($dueAt.' + '.PaymentLib::CARD_LINK_DAYS.' days'))],
			[$eLink['source'], $eLink['status'], (float)$eLink['amountIncludingVat'], $eLink['validUntil']],
			'un lien actif, au montant de l\'échéance, valable le délai du repli'
		);

		$this->assertEquals(1, $cEmail->count(), 'un e-mail d\'échec part');
		$this->assertTrue(str_contains($cEmail->first()['html'], 'href="'.\Lime::getUrl().'/paiement/test?id='.$eLink['id'].'"'), 'l\'e-mail porte l\'adresse du lien');

		$this->assertEquals([], \payment\PartnerProviderFixture::getRefused());

	}

	/**
	 * La souscription facturée, sa vente ne reçoit plus de lien : celui du repli se crée sur la facture finale, et l'e-mail
	 * d'échec comme la commande du client en portent l'adresse.
	 */
	public function testFailedInvoiceLink(): void {

		$this->installLinkProvider();

		$ePass = $this->subscribeOwedReduced();
		$this->generateFinal($ePass);

		$dueAt = $this->getPayment($ePass, 2)['dueAt'];
		$cEmail = $this->failWithoutWarning($ePass, $dueAt);

		$cLink = $this->getFinalLinks($ePass);

		$this->assertEquals([0, 1], [$this->getLinks($ePass)->count(), $cLink->count()], 'aucun lien sur la vente, un sur sa facture');

		$eLink = $cLink->first();

		$this->assertEquals(
			[\payment\Link::INVOICE, \payment\Link::ACTIVE, 5.0, date('Y-m-d', strtotime($dueAt.' + '.PaymentLib::CARD_LINK_DAYS.' days'))],
			[$eLink['source'], $eLink['status'], (float)$eLink['amountIncludingVat'], $eLink['validUntil']],
			'un lien actif, aux 5 € dus sur l\'échéance, valable le délai du repli'
		);

		$url = \Lime::getUrl().'/paiement/test?id='.$eLink['id'];

		$this->assertEquals(1, $cEmail->count(), 'un e-mail d\'échec part');
		$this->assertTrue(str_contains($cEmail->first()['html'], 'href="'.$url.'"'), 'l\'e-mail porte l\'adresse du lien');

		$ePassOrder = $this->renderOrder($ePass, $html);

		$this->assertEquals([2, $url], [$ePassOrder['cardRefused']['position'], $ePassOrder['cardLink']['url'] ?? NULL], 'la commande du client dit le refus et lit le lien de la facture');
		$this->assertTrue(str_contains($html, 'href="'.$url.'"'), 'elle le propose');

		$this->assertEquals([], \payment\PartnerProviderFixture::getRefused());

	}

	/**
	 * 30 € réglés, une livraison annulée, ses 5 € rendus sur l'avoir, puis les 25 € restants repris sur la finale : les
	 * échéances se couvrent par le reçu, avant ce que l'avoir a rendu, et 5 € couvrent la moitié de la 1re, de 10 €. La
	 * banque refuse les 5 € qui manquent : l'e-mail, la commande du client, le lien et la notification au producteur disent
	 * ces 5 €.
	 */
	public function testFailedPartlyPaid(): void {

		$this->installLinkProvider();

		$ePass = $this->subscribeSettled(1);
		$this->refundOverpaid($ePass);
		$this->payByHand($ePass, -25.0);
		$this->generateFinal($ePass);

		$this->assertEquals([[10.0, FALSE], [10.0, FALSE], [10.0, FALSE]], $this->readPayments($ePass), 'témoin : la fiche lit la 1re échéance à 10 €');

		$dueAt = $this->getPayment($ePass, 1)['dueAt'];
		$cEmail = $this->failWithoutWarning($ePass, $dueAt, 1);

		$this->assertEquals([5.0], CardProviderFixture::$amounts, 'témoin : la carte tente 5 €');

		$this->assertEquals([5.0], $this->getFinalLinks($ePass)->makeArray(fn(\payment\Link $eLink) => (float)$eLink['amountIncludingVat']), 'le lien demande 5 €');

		$this->assertEquals(1, $cEmail->count(), 'un e-mail d\'échec part');
		$this->assertTrue(str_contains(html_entity_decode($cEmail->first()['text'], ENT_QUOTES), ', de '.\util\TextUi::money(5.0).', sur la carte'), 'l\'e-mail dit 5 €');

		$this->renderOrder($ePass, $html);

		$this->assertTrue(str_contains($html, s("Votre banque a refusé le débit de l'échéance du {date}, de {amount}, faute de fonds suffisants.", ['date' => \util\DateUi::textual($dueAt), 'amount' => \util\TextUi::money(5.0)])), 'la commande du client aussi');
		$this->assertEquals(5.0, $this->describeFailed($ePass, 1)['content']['amount'], 'et la notification au producteur');

	}

	// Le lien créé sur la facture pendant le débit est remplacé par celui du repli : le client n'en a qu'un, au montant de
	// l'échéance refusée
	public function testFailedInvoiceReplaced(): void {

		[$ePass, $eLinkBefore] = $this->subscribeWaitingLinked();

		$cEmail = $this->getEmails($ePass, fn() => $this->resumeFailed());

		$this->assertEquals(Payment::FAILED, $this->getPayment($ePass, 1)['card'], 'décor : le débit est refusé');

		$cLinkActive = $this->getFinalLinks($ePass)->find(fn(\payment\Link $eLink) => $eLink['status'] === \payment\Link::ACTIVE);

		$this->assertEquals([10.0], $cLinkActive->makeArray(fn(\payment\Link $eLink) => (float)$eLink['amountIncludingVat']), 'un seul lien actif, aux 10 € de l\'échéance');
		$this->assertFalse($cLinkActive->contains(fn(\payment\Link $eLink) => $eLink->is($eLinkBefore)), 'celui de 25 € est retiré');

		$this->assertEquals(1, $cEmail->count(), 'un e-mail d\'échec part');
		$this->assertTrue(str_contains($cEmail->first()['html'], '/paiement/test?id='.$cLinkActive->first()['id'].'"'), 'avec l\'adresse du nouveau lien');

		$this->assertEquals([], \payment\PartnerProviderFixture::getRefused());

	}

	/**
	 * Le prestataire du lien créé pendant le débit n'est plus déclaré, et ce lien ne se retire pas : aucun autre ne se crée
	 * à côté de lui, l'e-mail d'échec part sans adresse de paiement, et une erreur va au journal.
	 */
	public function testFailedInvoiceNotReplaced(): void {

		[$ePass, $eLinkBefore] = $this->subscribeWaitingLinked();

		// Écrit sans build() : une page ouverte chez SumUp, que l'installation du test ne déclare pas
		\payment\Link::model()->update($eLinkBefore, ['partner' => \payment\Link::SUMUP, 'checkoutId' => 'zztest'.$eLinkBefore['id']]);

		$cEmail = $this->getEmailsWarned($ePass, fn() => $this->resumeFailed(), $warnings);

		$this->assertEquals(Payment::FAILED, $this->getPayment($ePass, 1)['card'], 'décor : le débit est refusé');

		$this->assertEquals([1, TRUE], [count($warnings), str_starts_with($warnings[0] ?? '', 'Payment link not created')], 'une erreur au journal : '.implode(' · ', $warnings));
		$this->assertEquals([[25.0, \payment\Link::ACTIVE]], $this->getFinalLinks($ePass)->makeArray(fn(\payment\Link $eLink) => [(float)$eLink['amountIncludingVat'], $eLink['status']]), 'le lien de 25 € reste le seul');

		$this->assertEquals(1, $cEmail->count(), 'un e-mail d\'échec part');
		$this->assertFalse(str_contains($cEmail->first()['html'], '/paiement/test?id='), 'sans adresse de paiement');

	}

	/**
	 * La facture finale attend encore son PDF et ne reçoit pas de lien : l'e-mail d'échec part sans lui, et rien ne signale
	 * d'erreur, le repli ne l'ayant pas demandé.
	 */
	public function testFailedInvoiceWaiting(): void {

		$this->installLinkProvider();

		$ePass = $this->subscribeOwedReduced();

		$this->assertDecorPresent(\selling\InvoiceLib::getById(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']['id'])['status'] === \selling\Invoice::CONFIRMED, 'la finale attend sa génération');

		$cEmail = $this->failWithoutWarning($ePass, $this->getPayment($ePass, 2)['dueAt']);

		$this->assertEquals([0, 0], [$this->getLinks($ePass)->count(), $this->getFinalLinks($ePass)->count()], 'aucun lien');

		$this->assertEquals(1, $cEmail->count(), 'un e-mail d\'échec part');
		$this->assertFalse(str_contains($cEmail->first()['html'], '/paiement/test?id='), 'sans adresse de paiement');

		$this->assertEquals([], \payment\PartnerProviderFixture::getRefused());

	}

	// Une échéance réglée pendant que le prestataire crée le lien : le lien se retire, et le client ne reçoit pas d'e-mail
	// d'échec pour une échéance qu'il a réglée, ni au premier refus, ni au second qui retire la carte
	public function testFailedPaidDuringLink(): void {

		$this->installLinkProvider();

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::FAILED;
		CardProviderFixture::$failure = Payment::DECLINED;

		$paid = 0;

		\payment\PartnerProviderFixture::$created = function() use($ePass, &$paid): void {
			$paid++;
			$this->payByHand($ePass, 10.0);
		};

		foreach([1 => FALSE, 2 => TRUE] as $position => $stopped) {

			$case = 'échéance '.$position.($stopped ? ', carte retirée' : '');

			$this->setClock($this->getPayment($ePass, $position)['dueAt'].' 07:00:00');

			$cEmail = $this->getEmails($ePass, fn() => $this->debit());

			$this->assertEquals($position, $paid, $case.' : décor, l\'échéance est réglée pendant la création du lien');
			$this->assertEquals(Payment::FAILED, $this->getPayment($ePass, $position)['card'], $case.' : décor, le débit est refusé');
			$this->assertEquals($stopped, PassLib::getById($ePass['id'], Pass::getSelection())['cardStoppedAt'] !== NULL, $case.' : décor, la carte retirée au second refus');

			$this->assertEquals(0, $this->getLinks($ePass)->find(fn(\payment\Link $eLink) => $eLink['status'] === \payment\Link::ACTIVE)->count(), $case.' : le lien ne reste pas actif');
			$this->assertEquals(0, $cEmail->count(), $case.' : aucun e-mail d\'échec pour une échéance réglée');

			$this->setClock($this->getPayment($ePass, $position)['dueAt'].' 08:00:00');
			$this->assertEquals(0, $this->runOpen(fn() => PaymentLib::emailDue()), $case.' : ni l\'e-mail du jour ensuite');

		}

		$this->assertEquals([], \payment\PartnerProviderFixture::getRefused());

	}

	// Une échéance réglée pendant une création de lien qui échoue : rien n'est dû, donc pas d'e-mail d'échec, et aucun
	// lien à retirer
	public function testFailedPaidDuringFailedLink(): void {

		$this->installLinkProvider();

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::FAILED;
		CardProviderFixture::$failure = Payment::DECLINED;

		$paid = 0;

		\payment\PartnerProviderFixture::$created = function() use($ePass, &$paid): void {
			$paid++;
			$this->payByHand($ePass, 10.0);
			throw new \Exception('prestataire injoignable');
		};

		$this->setClock($dueAt.' 07:00:00');

		// Le repli dit l'échec du lien par un avertissement, et dirait de même un retrait de lien qui échoue
		$cEmail = $this->getEmailsWarned($ePass, fn() => $this->debit(), $warnings);

		$this->assertEquals([1, Payment::FAILED], [$paid, $this->getPayment($ePass, 1)['card']], 'décor, le débit refusé, puis l\'échéance réglée pendant la création du lien');
		$this->assertTrue(str_starts_with($warnings[0] ?? '', 'Payment link not created'), 'décor, la création du lien échoue : '.implode(' · ', $warnings));
		$this->assertEquals(1, count($warnings), 'aucun retrait tenté sur le lien qui n\'a pas été créé : '.implode(' · ', $warnings));

		$this->assertEquals(0, $this->getLinks($ePass)->count(), 'aucun lien');
		$this->assertEquals(0, $cEmail->count(), 'aucun e-mail d\'échec pour une échéance réglée');

	}

	// Une échéance réglée entre la lecture du refus et le verrou du repli, seule ou avec la suivante : rien n'est dû, donc
	// ni lien ni e-mail d'échec
	public function testFailedPaidBeforeLink(): void {

		$this->installLinkProvider();

		$enabled = \notification\NotificationSetting::$enabled;

		try {

			foreach([10.0 => 'réglée', 20.0 => 'réglée avec la suivante'] as $amount => $case) {

				[$ePass, $dueAt] = $this->subscribeWithCard();

				CardProviderFixture::$outcome = PassCardLib::FAILED;
				CardProviderFixture::$failure = Payment::DECLINED;

				$paid = 0;

				// La notification au producteur (`NotificationLib::cardFailed()`) précède la lecture sous verrou : le
				// règlement noté par la structure à ce moment-là
				\notification\NotificationSetting::$enabled = function() use($ePass, $amount, &$paid): bool {

					if($paid === 0) {
						$paid++;
						$this->payByHand($ePass, (float)$amount);
					}

					return FALSE;

				};

				$this->setClock($dueAt.' 07:00:00');

				$cEmail = $this->getEmails($ePass, fn() => $this->debit());

				\notification\NotificationSetting::$enabled = $enabled;

				$this->assertEquals([1, Payment::FAILED], [$paid, $this->getPayment($ePass, 1)['card']], $case.' : décor, le débit refusé, puis l\'échéance réglée avant le verrou');
				$this->assertEquals(0, $this->getLinks($ePass)->count(), $case.' : aucun lien');
				$this->assertEquals(0, $cEmail->count(), $case.' : aucun e-mail d\'échec');

			}

		} finally {
			\notification\NotificationSetting::$enabled = $enabled;
		}

		$this->assertEquals([], \payment\PartnerProviderFixture::getRefused());

	}

	// Un prestataire injoignable n'est pas un refus de la carte
	public function testUnreachable(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::FAILED;
		CardProviderFixture::$failure = Payment::UNREACHABLE;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$this->payByHand($ePass, 10.0);

		$this->setClock($this->getPayment($ePass, 2)['dueAt'].' 07:00:00');
		$this->debit();

		$this->assertTrue(PassLib::getById($ePass['id'], Pass::getSelection())->hasCard());

	}

	/**
	 * Un débit non abouti parce que le prestataire attend encore le dossier de la structure : la notification le retient
	 * à son émission et la fiche du producteur le lit, pour dire le geste à la place d'un prestataire injoignable. Les
	 * phrases se jugent dans Chrome.
	 */
	public function testUnreachableChargesPending(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::FAILED;
		CardProviderFixture::$failure = Payment::UNREACHABLE;
		CardProviderFixture::$chargesPending = TRUE;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$ePayment = $this->getPayment($ePass, 1);

		$this->assertEquals('Prestataire des tests', NotificationLib::describe(NotificationLib::CARD_FAILED, $this->eStructure, $ePayment['id'])['content']['chargesPending'], 'la notification retient le prestataire qui attend le dossier');
		$this->assertEquals('Prestataire des tests', $this->renderRecord($ePass)['cardChargesPending'], 'la fiche du producteur le lit');

		CardProviderFixture::$chargesPending = FALSE;

		$this->assertEquals(NULL, NotificationLib::describe(NotificationLib::CARD_FAILED, $this->eStructure, $ePayment['id'])['content']['chargesPending'], 'un prestataire injoignable n\'est pas un dossier en attente');
		$this->assertEquals(NULL, $this->renderRecord($ePass)['cardChargesPending']);

	}

	// Un refus de la carte n'est jamais un dossier en attente, même quand le prestataire en attend un
	public function testDeclinedChargesPending(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::FAILED;
		CardProviderFixture::$chargesPending = TRUE;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$this->assertEquals(NULL, NotificationLib::describe(NotificationLib::CARD_FAILED, $this->eStructure, $this->getPayment($ePass, 1)['id'])['content']['chargesPending']);

	}

	// Une échéance en cours de débit ferme l'enregistrement d'une autre carte
	public function testProcessing(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->setClock($dueAt.' 07:00:00');

		CardProviderFixture::$between = function(Payment $ePayment) use($ePass) {

			$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
			PassLib::fillCard($ePassRead);

			$this->assertTrue($ePassRead['cardProcessing']);
			$this->assertFalse($ePassRead->acceptCard());

			$fw = new \FailWatch();
			PassLib::saveCard($ePassRead, 'seti_autre');
			$this->assertTrue($fw->has('Pass::card.refused'), 'une autre carte est refusée pendant le débit : '.json_encode($fw->get()));

		};

		$this->assertEquals(1, $this->debit());
		$this->assertEquals('seti_carte'.$ePass['id'], PassLib::getById($ePass['id'], Pass::getSelection())['cardExternalId']);

	}

	// L'e-mail de 08:00 laisse au débit une échéance en cours, qui reçoit celui de son issue
	public function testDueEmailAfterDebit(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::WAITING;

		$this->setClock($dueAt.' 07:00:00');
		$this->assertEquals(0, $this->debit());
		$this->assertEquals(Payment::PROCESSING, $this->getPayment($ePass, 1)['card']);

		$this->setClock($dueAt.' 08:00:00');
		$this->assertEquals(0, $this->runOpen(fn() => PaymentLib::emailDue()), 'aucun e-mail pendant le débit');
		$this->assertEquals(NULL, $this->getPayment($ePass, 1)['emailedAt']);

		CardProviderFixture::$outcome = PassCardLib::PAID;

		$this->setClock($dueAt.' 09:05:00');
		$this->resume(Payment::PROCESSING);

		$ePayment = $this->getPayment($ePass, 1);

		$this->assertEquals(Payment::PAID, $ePayment['card']);
		$this->assertTrue($ePayment['emailedAt'] !== NULL, 'le débit tranché envoie l\'e-mail de l\'échéance');

	}

	// Un débit devenu illisible attend la reprise de nuit : encore illisible, l'e-mail de l'échéance met le client en garde,
	// une seule fois
	public function testDueEmailAfterUnknown(): void {

		[$ePass, $dueAt] = $this->subscribeUnknown();

		$ePayment = $this->getPayment($ePass, 1);

		$this->assertEquals(Payment::UNKNOWN, $ePayment['card']);
		$this->assertEquals(NULL, $ePayment['emailedAt'], 'un débit illisible attend la reprise de nuit');

		$cEmail = $this->resumeNight($ePass, $dueAt, 2, PassCardLib::UNKNOWN);

		$this->assertEquals(['[dev] '.s("Échéance de votre abonnement {value}", $ePass['offer']['name'])], $cEmail->getColumn('subject'), 'encore illisible, l\'e-mail de l\'échéance part, sous un objet qui ne fait pas régler');

		$amount = \util\TextUi::money($ePayment['amount']);
		$pickup = 'Vous pouvez la régler au retrait de votre panier.';
		$unconfirmed = 'Un débit de votre carte n\'est pas encore confirmé. Ne réglez pas cette échéance autrement pour le moment.';

		$read = fn(string $content): array => array_map(fn(string $text) => str_contains(html_entity_decode($content, ENT_QUOTES), $text), [$unconfirmed, $amount.', débit à confirmer', $pickup, 'à régler']);

		$this->assertEquals([TRUE, TRUE, FALSE, FALSE], $read($cEmail->first()['text']), 'la mise en garde remplace l\'invitation à régler');
		$this->assertEquals([TRUE, TRUE, FALSE, FALSE], $read($cEmail->first()['html']), 'en HTML aussi');
		$this->assertFalse(str_contains($cEmail->first()['text'].$cEmail->first()['html'], 'Voyez avec'), 'sans renvoyer le client vers la structure');

		$this->assertEquals(0, $this->resumeNight($ePass, $dueAt, 3, PassCardLib::UNKNOWN)->count(), 'la nuit d\'après, toujours illisible, n\'envoie rien');

		// Le même e-mail, sans débit illisible, puis sur une échéance réglée autrement
		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
		PaymentLib::fill($ePassRead);
		PaymentLib::fillDue($ePassRead);

		$ePassRead['cPayment'][1]['card'] = NULL;

		$this->assertEquals([FALSE, FALSE, TRUE, TRUE], $read(MailUi::getDueMail($ePassRead, $ePassRead['cPayment'][1])[1]), 'témoin : sans débit illisible, l\'e-mail invite à régler au retrait');

		$ePassRead['cPayment'][1]['card'] = Payment::UNKNOWN;
		$ePassRead['cPayment'][1]['paid'] = TRUE;

		$this->assertFalse($read(MailUi::getDueMail($ePassRead, $ePassRead['cPayment'][1])[1])[0], 'réglée, l\'échéance n\'a plus de débit à confirmer');

	}

	// Après la mise en garde, l'issue du débit envoie un second e-mail, un seul, et le producteur est prévenu d'un refus
	public function testOutcomeEmailAfterUnknown(): void {

		foreach([
			PassCardLib::FAILED => 'n\'a pas abouti. Aucune somme n\'a quitté votre compte.',
			PassCardLib::PAID => 'sur la carte que vous avez enregistrée pour cet abonnement a abouti.',
			PassCardLib::RELEASED => 'Vous pouvez la régler au retrait de votre panier.'
		] as $outcome => $text) {

			[$ePass, $dueAt] = $this->subscribeUnknown();

			$this->assertEquals(1, $this->resumeNight($ePass, $dueAt, 2, PassCardLib::UNKNOWN)->count(), $outcome.', décor : la mise en garde est partie');

			foreach($this->getNotificationTasks($this->getPayment($ePass, 1)) as $eTask) {
				\queue\TaskLib::delete($eTask);
			}

			$this->runNotified(function() use($ePass, $dueAt, $outcome, &$cEmail): void {
				$cEmail = $this->resumeNight($ePass, $dueAt, 3, $outcome);
			});

			$this->assertEquals([TRUE], $cEmail->makeArray(fn(\mail\Email $eEmail) => str_contains(html_entity_decode($eEmail['text'], ENT_QUOTES), $text)), $outcome.' : l\'issue part au client, une fois');

			$ePayment = $this->getPayment($ePass, 1);

			$this->assertEquals(($outcome === PassCardLib::FAILED) ? 1 : 0, $this->getNotificationTasks($ePayment)->count(), $outcome.' : le producteur est prévenu d\'un refus');

			if($outcome === PassCardLib::FAILED) {
				$this->assertTrue($this->renderOrder($ePass)['cardRefused']->is($ePayment), 'la commande du client dit le refus');
			}

			$this->assertEquals(0, $this->resumeNight($ePass, $dueAt, 4, $outcome)->count(), $outcome.' : la nuit d\'après n\'envoie rien');

			$this->setClock(date('Y-m-d', strtotime($dueAt.' + 4 days')).' 07:00:00');
			$this->assertEquals(0, $this->debit(), $outcome.' : et la carte ne reprend pas l\'échéance');

		}

	}

	// Deux passes de nuit qui se croisent sur la même issue n'envoient qu'un e-mail
	public function testOutcomeEmailCrossed(): void {

		[$ePass, $dueAt] = $this->subscribeUnknown();

		$this->resumeNight($ePass, $dueAt, 2, PassCardLib::UNKNOWN);

		$crossed = 0;

		CardProviderFixture::$between = function() use(&$crossed): void {
			CardProviderFixture::$between = NULL;
			$crossed++;
			PaymentLib::resumeCards(Payment::UNKNOWN);
		};

		$cEmail = $this->resumeNight($ePass, $dueAt, 3, PassCardLib::FAILED);

		$this->assertEquals([1, Payment::FAILED], [$crossed, $this->getPayment($ePass, 1)['card']], 'décor : une passe a tranché pendant l\'autre');
		$this->assertEquals(1, $cEmail->count(), 'un seul e-mail de refus');

	}

	/**
	 * L'échéance réglée autrement pendant que le débit reste illisible n'a plus rien à régler : ni mise en garde, ni
	 * refus, ni libération. Un débit abouti se dit toujours, le client ayant alors payé deux fois.
	 */
	public function testOutcomeEmailPaidOtherwise(): void {

		foreach([PassCardLib::FAILED => 0, PassCardLib::RELEASED => 0, PassCardLib::PAID => 1] as $outcome => $expected) {

			foreach([TRUE, FALSE] as $warned) {

				$case = $outcome.($warned ? ', client mis en garde' : ', sans mise en garde');

				[$ePass, $dueAt] = $this->subscribeUnknown();

				if($warned) {
					$this->assertEquals(1, $this->resumeNight($ePass, $dueAt, 2, PassCardLib::UNKNOWN)->count(), $case.', décor : la mise en garde est partie');
				}

				$this->payByHand($ePass, 10.0);

				if($warned === FALSE) {
					$this->assertEquals(0, $this->resumeNight($ePass, $dueAt, 2, PassCardLib::UNKNOWN)->count(), $case.' : réglée, l\'échéance illisible ne reçoit rien');
				}

				$cEmail = $this->resumeNight($ePass, $dueAt, 3, $outcome);

				$this->assertEquals($expected, $cEmail->count(), $case);

				if($outcome === PassCardLib::PAID) {
					$this->assertTrue(str_contains(html_entity_decode($cEmail->first()['text'], ENT_QUOTES), 'Le débit de '.\util\TextUi::money(10.0).' sur la carte'), $case.' : il dit le montant débité');
				}

				// La carte retirée, l'échéance suivante de cet abonnement ne se débite pas pendant le cas suivant
				Pass::model()->update($ePass, ['cardExternalId' => NULL]);

			}

		}

	}

	// Tranché dès la première nuit, un refus envoie l'e-mail d'échec, seul
	public function testFailedEmailAfterUnknown(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::UNKNOWN;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$this->setClock($dueAt.' 08:00:00');
		$this->assertEquals(0, $this->runOpen(fn() => PaymentLib::emailDue()), 'un débit illisible tient l\'e-mail du jour');

		$cEmail = $this->resumeNight($ePass, $dueAt, 1, PassCardLib::FAILED);

		$this->assertEquals(Payment::FAILED, $this->getPayment($ePass, 1)['card']);
		$this->assertEquals(['[dev] '.s("Échéance de votre abonnement {value} non débitée", $ePass['offer']['name'])], $cEmail->getColumn('subject'), 'l\'e-mail d\'échec part à la reprise');

	}

	public function testRemindUnknown(): void {

		[$ePass] = $this->subscribeUnknown();

		$this->assertRemindOnceRefused($ePass, Payment::UNKNOWN);

	}

	public function testRemindProcessing(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::WAITING;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$this->setClock(date('Y-m-d', strtotime($dueAt.' + 1 day')).' 12:00:00');

		$this->assertRemindOnceRefused($ePass, Payment::PROCESSING);

	}

	// Une carte enregistrée le jour de l'échéance après le débit du matin la débite le lendemain : le tableau le dit, et
	// l'e-mail de 08:00 attend ce débit
	public function testSavedAfterDebit(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = $this->getPayment($ePass, 1)['dueAt'];
		$tomorrow = date('Y-m-d', strtotime($dueAt.' + 1 day'));

		$this->setClock($dueAt.' 06:30:00');

		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
		PassLib::fillCard($ePassRead);

		$this->assertEquals($dueAt, $ePassRead['cPaymentCard']->first()['cardDebitAt'], 'avant le débit du matin, le jour même');

		$this->setClock($dueAt.' 07:30:00');

		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
		PassLib::fillCard($ePassRead);

		$this->assertEquals($tomorrow, $ePassRead['cPaymentCard']->first()['cardDebitAt'], 'après le débit du matin, le lendemain');
		$this->assertEquals($tomorrow, $ePassRead['cardNextAt']);

		$this->saveCard($ePass);

		$this->setClock($dueAt.' 08:00:00');
		$this->assertEquals(0, $this->runOpen(fn() => PaymentLib::emailDue()), 'l\'e-mail attend le débit du lendemain');

		$this->setClock($tomorrow.' 07:00:00');
		$this->assertEquals(1, $this->debit());

		$this->assertTrue($this->getPayment($ePass, 1)['emailedAt'] !== NULL, 'le débit du lendemain envoie l\'e-mail de l\'échéance');

	}

	// Un débit libéré le matin, carte toujours enregistrée : l'e-mail de 08:00 attend le débit du lendemain, qui l'envoie
	public function testReleasedThenDebited(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::RELEASED;

		$this->setClock($dueAt.' 07:00:00');
		$this->assertEquals(0, $this->debit());
		$this->assertEquals(NULL, $this->getPayment($ePass, 1)['card']);

		$this->setClock($dueAt.' 08:00:00');
		$this->assertEquals(0, $this->runOpen(fn() => PaymentLib::emailDue()), 'pas de « à régler » pour une échéance que la carte retentera');

		CardProviderFixture::$outcome = PassCardLib::PAID;

		$this->setClock(date('Y-m-d', strtotime($dueAt.' + 1 day')).' 07:00:00');
		$this->assertEquals(1, $this->debit());

		$ePayment = $this->getPayment($ePass, 1);

		$this->assertEquals(Payment::PAID, $ePayment['card']);
		$this->assertTrue($ePayment['emailedAt'] !== NULL, 'le débit du lendemain envoie l\'e-mail du montant');

	}

	// Une échéance que la carte ne peut pas débiter, un lien de paiement actif sur la vente : l'e-mail part le lendemain
	public function testHeldThenRefused(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		// Écrit sans build(), comme dans testLinked()
		$eLink = new \payment\Link([
			'structure' => $this->eStructure,
			'source' => \payment\Link::SALE,
			'sale' => $ePass['sale'],
			'partner' => \payment\Link::STRIPE,
			'amountIncludingVat' => 10.0,
			'validUntil' => date('Y-m-d', strtotime($dueAt.' + 10 days')),
			'status' => \payment\Link::ACTIVE,
			'url' => 'https://example.org/lien',
			'createdBy' => $this->getUser(),
		]);

		\payment\Link::model()->insert($eLink);

		$this->setClock($dueAt.' 07:00:00');
		$this->assertEquals(0, $this->debit());

		$this->setClock($dueAt.' 08:00:00');
		$this->runOpen(fn() => PaymentLib::emailDue());

		$this->setClock(date('Y-m-d', strtotime($dueAt.' + 1 day')).' 07:00:00');
		$this->debit();

		$this->assertTrue($this->getPayment($ePass, 1)['emailedAt'] !== NULL, 'le débit refusé le lendemain envoie l\'e-mail ordinaire');

		// Le lien retiré, l'échéance annoncée « à régler » ne se débite plus, le matin même où la carte la prendrait encore
		\payment\Link::model()->delete($eLink);

		// Le jugement sous verrou, seul, la refuse aussi
		$this->assertTrue($this->runOpen(fn() => PaymentLib::startCard($this->getPayment($ePass, 1)))->empty(), 'le débit sous verrou refuse une échéance dont l\'e-mail est parti');

		$this->assertEquals(0, $this->debit(), 'une échéance dont l\'e-mail est parti ne se débite pas');
		$this->assertEquals(NULL, $this->getPayment($ePass, 1)['card']);

	}

	// Une carte enregistrée pendant la passe du matin n'est pas prise par elle : l'accord a promis le lendemain
	public function testSavedDuringDebit(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = $this->getPayment($ePass, 1)['dueAt'];

		$this->setClock($dueAt.' 07:00:05');
		$this->saveCard($ePass);

		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
		PassLib::fillCard($ePassRead);

		$this->assertEquals(date('Y-m-d', strtotime($dueAt.' + 1 day')), $ePassRead['cardNextAt'], 'l\'accord promet le lendemain');

		$ePayment = $this->getPayment($ePass, 1);

		$this->assertFalse(in_array($ePayment['id'], PaymentLib::getCardDue($this->eStructure, $dueAt.' 07:00:00')->getIds(), TRUE), 'la passe commencée avant l\'accord ne la prend pas');

		// Une passe partie quelques secondes après 07:00 ne la prend pas non plus : l'accord disait déjà le lendemain
		$this->setClock($dueAt.' 07:00:10');

		$this->assertEquals(0, $this->debit(), 'une passe partie en retard ne la prend pas');
		$this->assertEquals(NULL, $this->getPayment($ePass, 1)['card']);

		$this->setClock(date('Y-m-d', strtotime($dueAt.' + 1 day')).' 07:00:00');

		$this->assertTrue(in_array($ePayment['id'], PaymentLib::getCardDue($this->eStructure, \Clock::datetime())->getIds(), TRUE), 'la passe du lendemain la prend');

	}

	// La carte enregistrée après le débit du matin, puis retirée avant celui du lendemain : l'e-mail ordinaire part le
	// lendemain matin
	public function testSavedThenStopped(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = $this->getPayment($ePass, 1)['dueAt'];
		$tomorrow = date('Y-m-d', strtotime($dueAt.' + 1 day'));

		$this->setClock($dueAt.' 07:30:00');
		$this->saveCard($ePass);

		$this->setClock($dueAt.' 08:00:00');
		$this->assertEquals(0, $this->runOpen(fn() => PaymentLib::emailDue()));

		$this->setClock($dueAt.' 20:00:00');
		$this->assertTrue(PassLib::stopCard($ePass));

		$this->setClock($tomorrow.' 07:00:00');
		$this->assertEquals(0, $this->debit());

		$this->setClock($tomorrow.' 08:00:00');
		$this->assertEquals(1, $this->runOpen(fn() => PaymentLib::emailDue()), 'l\'e-mail tenu part le lendemain');

		$this->assertTrue($this->getPayment($ePass, 1)['emailedAt'] !== NULL);
		$this->assertEquals(0, $this->runOpen(fn() => PaymentLib::emailDue()), 'une seule fois');

	}

	/**
	 * Une échéance déjà réclamée par l'e-mail du jour, puis la carte enregistrée : le tableau de l'accord ne lui donne
	 * pas de date de débit et la dit à régler, la fiche du producteur ne l'annonce pas en débit, et la carte ne la
	 * débite pas, ni les suivantes, qui ne se prennent qu'après elle. Réglée à la main, la fiche annonce le débit de la
	 * suivante.
	 */
	public function testClaimedNotDebited(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = $this->getPayment($ePass, 1)['dueAt'];

		$this->setClock($dueAt.' 08:00:00');
		$this->assertEquals(1, $this->runOpen(fn() => PaymentLib::emailDue()));

		$this->setClock(date('Y-m-d', strtotime($dueAt.' + 1 day')).' 10:00:00');

		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
		PassLib::fillCard($ePassRead);

		$this->assertEquals(NULL, $ePassRead['cPayment'][1]['cardDebitAt'], 'aucune date de débit pour l\'échéance réclamée');
		$this->assertEquals(NULL, $ePassRead['cPayment'][2]['cardDebitAt'], 'ni pour la suivante, que le débit ne prend qu\'après elle');

		$this->assertEquals(NULL, $ePassRead['cardNextAt'], 'le tableau de l\'accord n\'annonce aucun débit');

		$this->saveCard($ePass);

		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
		PassLib::fillCard($ePassRead);

		$this->renderRecord($ePass, html: $htmlRecord);
		$row = $this->getRecordRows($htmlRecord, 'payments')[0];
		$this->assertEquals([TRUE, FALSE], [str_contains($row, s("En retard")), str_contains(mb_strtolower($row), 'débit')], 'la fiche la dit en retard, sans annoncer de débit');
		$this->assertEquals(NULL, $ePassRead['cardNextAt'], 'aucun débit annoncé tant que l\'échéance réclamée reste à régler');

		$this->setClock(date('Y-m-d', strtotime($dueAt.' + 2 days')).' 07:00:00');

		// Chaque garde seule : la sélection du matin ne la prend pas, et le jugement sous verrou la refuse
		$ePayment = $this->getPayment($ePass, 1);

		$this->assertFalse(in_array($ePayment['id'], PaymentLib::getCardDue($this->eStructure, \Clock::datetime())->getIds(), TRUE), 'la sélection écarte l\'échéance réclamée');
		$this->assertTrue($this->runOpen(fn() => PaymentLib::startCard($ePayment))->empty(), 'le débit sous verrou la refuse');

		$this->assertEquals(0, $this->debit(), 'la carte ne la débite pas');

		$this->payByHand($ePass, 10.0);
		$dueAtSecond = $this->getPayment($ePass, 2)['dueAt'];

		$this->renderRecord($ePass, html: $htmlRecord);
		$this->assertTrue(str_contains($this->getRecordRows($htmlRecord, 'payments')[1], lcfirst(s("Débit sur la carte le {value}", \util\DateUi::numeric($dueAtSecond, PassUi::getDateFormat($dueAtSecond))))), 'témoin : elle réglée, la fiche annonce le débit de la suivante');

	}

	// La notification relit l'échéance de sa structure seulement
	public function testNotification(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::FAILED;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$ePayment = $this->getPayment($ePass, 1);

		$eNotification = NotificationLib::describe(NotificationLib::CARD_FAILED, $this->eStructure, $ePayment['id']);

		$this->assertTrue($eNotification->notEmpty());
		$this->assertEquals(10.0, $eNotification['content']['amount']);
		$this->assertEquals(Payment::DECLINED, $eNotification['content']['failure']);

		$this->assertTrue(NotificationLib::describe(NotificationLib::CARD_FAILED, new \structure\Structure(['id' => 0]), $ePayment['id'])->empty(), 'une autre structure ne lit rien');

	}

	/**
	 * En cours avec sa facture finale, 30 € réglés, trois livraisons annulées et 20 € repris : 10 € réglés pour 15 € dus. La
	 * 2e échéance se débite de 5 €, la banque refuse, et le producteur lit le même montant que le client.
	 */
	public function testNotificationReduced(): void {

		$ePass = $this->subscribeSettled(3);

		$this->payByHand($ePass, -20.0);

		$ePayment = $this->getPayment($ePass, 2);

		$this->assertEquals(10.0, $ePayment['amount'], 'témoin : la base garde l\'échéance entière');

		CardProviderFixture::$outcome = PassCardLib::FAILED;

		$this->setClock($ePayment['dueAt'].' 07:00:00');

		$cEmail = $this->getEmails($ePass, fn() => $this->debit());

		$this->assertEquals([[5.0], Payment::FAILED], [CardProviderFixture::$amounts, $this->getPayment($ePass, 2)['card']], 'témoin : un débit de 5 € refusé');

		$refused = ', de '.\util\TextUi::money(5.0).', sur la carte';

		$this->assertTrue($cEmail->contains(fn(\mail\Email $eEmail) => str_contains(html_entity_decode($eEmail['text'], ENT_QUOTES), $refused)), 'l\'e-mail au client dit 5 €');
		$this->assertEquals(5.0, $this->describeFailed($ePass, 2)['content']['amount'], 'la notification au producteur aussi');

	}

	// La commande du client et la fiche du producteur, rendues par leur vue, à chaque état de la carte
	public function testPagesWithoutCard(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);

		$this->setClock(date('Y-m-d', strtotime($this->getPayment($ePass, 1)['dueAt'].' - 1 day')).' 18:00:00');

		$ePassOrder = $this->renderOrder($ePass);

		$this->assertTrue($this->runOpen(fn() => $ePassOrder->acceptCard()), 'sans débit refusé, la commande invite à enregistrer la carte');
		$this->assertTrue($ePassOrder['cardRefused']->empty(), 'et ne dit aucun refus');

		$ePassRecord = $this->renderRecord($ePass);

		$this->assertTrue($this->runOpen(fn() => $ePassRecord->acceptRequestCard()) and $ePassRecord['cardRequested'] === FALSE, 'le producteur peut demander la carte');

		$this->setAdminOnline();
		$this->assertTrue($this->runOpen(fn() => $this->runPage('pass/pass', 'doRequestCard', 'POST', ['id' => (string)$ePass['id']])) instanceof \ReloadAction);

		$this->assertTrue($this->renderRecord($ePass)['cardRequested'], 'le jour de la demande, la rangée la dit à la place du bouton');

		$this->setClock(date('Y-m-d', strtotime(\Clock::date().' + 1 day')).' 09:00:00');

		$this->assertFalse($this->renderRecord($ePass)['cardRequested'], 'le lendemain, le bouton revient');

	}

	public function testPagesSaved(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$this->assertTrue($this->renderOrder($ePass)->hasCard());
		$this->assertTrue($this->renderRecord($ePass)->assertStopCard(), 'le producteur peut retirer la carte');

		CardProviderFixture::$outcome = PassCardLib::WAITING;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$this->assertTrue($this->renderOrder($ePass)->hasCard(), 'pendant le débit');
		$this->assertTrue($this->renderRecord($ePass)['cardProcessing']);

		CardProviderFixture::$outcome = PassCardLib::PAID;

		$this->setClock($dueAt.' 08:05:00');
		$this->resume(Payment::PROCESSING);

		$this->assertEquals(Payment::PAID, $this->getPayment($ePass, 1)['card']);
		$this->assertTrue($this->renderOrder($ePass)->hasCard(), 'après le débit');
		$this->assertTrue($this->renderRecord($ePass)['cPayment'][1]['paid']);

	}

	public function testPagesRefused(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::FAILED;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$ePassOrder = $this->renderOrder($ePass, $html);
		$settle = 'Vous pouvez la régler directement auprès de '.encode($this->eStructure['name']).'.';

		$this->assertEquals(1, $ePassOrder['cardRefused']['position'], 'la commande dit le refus de la 1re échéance');
		$this->assertTrue(str_contains($html, $settle), 'et auprès de qui la régler');
		$this->assertTrue(PaymentLib::isCardRefused($ePassOrder['cardRefused']), 'un refus de la banque');
		$this->assertTrue($ePassOrder['cardLink']->empty());
		$this->assertEquals(Payment::FAILED, $this->renderRecord($ePass)['cPayment'][1]['card']);

		// Écrit sans build(), comme dans testLinked() : le lien de repli que le prestataire aurait créé
		$eLink = new \payment\Link([
			'structure' => $this->eStructure,
			'source' => \payment\Link::SALE,
			'sale' => $ePass['sale'],
			'partner' => \payment\Link::STRIPE,
			'amountIncludingVat' => 10.0,
			'validUntil' => date('Y-m-d', strtotime($dueAt.' + 10 days')),
			'status' => \payment\Link::ACTIVE,
			'url' => 'https://example.org/lien-de-repli',
			'createdBy' => $this->getUser(),
		]);

		\payment\Link::model()->insert($eLink);

		$ePassOrder = $this->renderOrder($ePass, $html);

		$this->assertEquals('https://example.org/lien-de-repli', $ePassOrder['cardLink']['url']);
		$this->assertTrue(str_contains($html, 'href="https://example.org/lien-de-repli"'), 'la commande mène au lien de repli');
		$this->assertFalse(str_contains($html, $settle), 'qui remplace le règlement auprès de la structure');

		\payment\Link::model()->delete($eLink);

		// Le second refus de suite retire la carte
		$this->payByHand($ePass, 10.0);

		$this->setClock($this->getPayment($ePass, 2)['dueAt'].' 07:00:00');
		$this->debit();

		$this->assertTrue($this->renderOrder($ePass)['cardStoppedFailed'], 'la carte est retirée après deux refus');
		$this->assertTrue($this->renderRecord($ePass)['cardStoppedFailed']);

	}

	/**
	 * Ce que la commande ne dit pas à qui la lit, états que seul un prestataire produit : un membre de la structure qui
	 * ouvre la commande du client n'y lit pas « votre carte », le refus que le bandeau de la carte dit déjà n'est pas
	 * répété sous son échéance, et « à vérifier chez le prestataire » reste à la structure (`testOrderCardUnknown()`).
	 */
	public function testOrderCardTexts(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$debitOwn = s("Débit prévu sur votre carte");

		$this->renderOrder($ePass, $html);
		$this->assertTrue(str_contains($html, $debitOwn), 'témoin : le client lit que sa carte débitera l\'échéance');

		$this->renderOrder($ePass, $htmlMember, $this->getAdmin());
		$this->assertFalse(str_contains($htmlMember, $debitOwn), 'un membre de la structure ne lit pas « votre carte »');

		CardProviderFixture::$outcome = PassCardLib::FAILED;
		CardProviderFixture::$failure = Payment::EXPIRED;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$refused = s("Débit refusé, {value}", mb_strtolower(PaymentUi::p('cardFailure')->values[Payment::EXPIRED]));

		$this->renderRecord($ePass, html: $htmlRecord);
		$this->assertTrue(str_contains($htmlRecord, $refused), 'témoin : la fiche dit le refus sous l\'échéance');

		$ePassOrder = $this->renderOrder($ePass, $html);
		$this->assertEquals(1, $ePassOrder['cardRefused']['position'], 'témoin : le bandeau de la commande dit le refus');
		$this->assertFalse(str_contains($html, $refused), 'l\'échéancier du client ne le répète pas');

	}

	// Un membre de la structure qui ouvre la commande lit ce que la carte fait pour le client, sans les gestes du client
	public function testOrderCardMember(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		$cardOwn = s("La carte que vous avez enregistrée règle vos échéances, le matin de chacune.");
		$cardUrl = 'href="'.PassUi::urlCard($ePass).'"';

		$ePassOrder = $this->renderOrder($ePass, $html);
		$leftOwn = s("Il vous reste {value} à régler.", \util\TextUi::money($ePassOrder['paymentLeft']));

		$this->assertTrue($ePassOrder['paymentLeft'] > 0.0, 'décor : il reste à régler');
		$this->assertEquals([TRUE, TRUE, TRUE], [str_contains($html, $cardOwn), str_contains($html, $cardUrl), str_contains($html, $leftOwn)], 'témoin : le client lit sa carte et son reste');

		$this->renderOrder($ePass, $htmlMember, $this->getAdmin());

		$this->assertEquals([FALSE, FALSE, FALSE], [str_contains($htmlMember, $cardOwn), str_contains($htmlMember, $cardUrl), str_contains($htmlMember, $leftOwn)], 'un membre ne lit ni « votre carte » ni « il vous reste », et n\'a pas le geste de la carte');
		$this->assertTrue(str_contains($htmlMember, s("La carte que le client a enregistrée règle ses échéances, le matin de chacune.")), 'il lit la carte du client');

		CardProviderFixture::$outcome = PassCardLib::FAILED;
		CardProviderFixture::$failure = Payment::DECLINED;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$refusedOwn = s("Aucune somme n'a quitté votre compte.");

		$this->renderOrder($ePass, $html);
		$this->assertTrue(str_contains($html, $refusedOwn), 'témoin : le client lit le refus de sa banque');

		$ePassMember = $this->renderOrder($ePass, $htmlMember, $this->getAdmin());
		$this->assertEquals(1, $ePassMember['cardRefused']['position'], 'témoin : le refus est sur la page du membre');
		$this->assertFalse(str_contains($htmlMember, $refusedOwn), 'le membre lit le refus sur le compte du client');

	}

	// Sans lien, l'e-mail du refus dit ce que la carte a tenté sur une échéance de 10 € réglée en partie (« de 4,00 € »), et
	// auprès de qui la régler
	public function testCardFailedMailAmount(): void {

		[$ePass] = $this->subscribeWithCard();

		$ePayment = $this->getPayment($ePass, 1);
		$ePayment['missing'] = 4.0;

		$amount = \util\TextUi::money(4.0);

		foreach([Payment::DECLINED, Payment::UNREACHABLE] as $failure) {

			$ePayment['cardFailure'] = $failure;

			[, $text] = MailUi::getCardFailedMail($ePass, $ePayment, new \payment\Link(), FALSE);

			$this->assertTrue(str_contains($text, ', de '.$amount.', sur la carte'), $failure.' : le montant après « de »');
			$this->assertFalse(str_contains($text, 'montant de'), $failure.' : sans « d\'un montant de »');
			$this->assertTrue(str_contains(html_entity_decode($text, ENT_QUOTES), 'Vous pouvez régler cette échéance directement auprès de '.$this->eStructure['name'].'.'), $failure.' : auprès de qui la régler');

		}

	}

	// Après deux refus de suite, la carte retirée se dit au client avec le geste d'en enregistrer une autre, et à un
	// membre de la structure sur la carte du client, sans le geste
	public function testCardStoppedAfterFailures(): void {

		$ePass = new Pass([
			'structure' => $this->eStructure,
			'status' => Pass::ACTIVE,
			'offer' => new Offer(['paymentMode' => Offer::SUBSCRIPTION]),
			'sale' => new \selling\Sale(['id' => 34, 'paymentStatus' => NULL, 'invoice' => new \selling\Invoice()]),
			'cPaymentCard' => new \Collection([new Payment(['id' => 1])]),
			'cardProcessing' => FALSE,
			'cardUnlinked' => FALSE,
			'cardExternalId' => NULL,
			'cardStoppedAt' => '2026-12-09 07:00:00',
			'cardStoppedFailed' => TRUE,
			'cardRequestable' => TRUE,
		]);

		$this->assertEquals([FALSE, TRUE], [$ePass->hasCard(), $this->runOpen(fn() => $ePass->acceptCard())], 'décor : la carte est retirée et une autre peut s\'enregistrer');

		$getCardLink = new \ReflectionMethod(SubscribeUi::class, 'getCardLink');

		$stoppedOwn = s("Après deux refus de suite, votre carte n'est plus utilisée pour cet abonnement. Vous pouvez en enregistrer une autre pour régler les échéances suivantes.");
		$stoppedMember = s("Après deux refus de suite, la carte du client n'est plus utilisée pour cet abonnement.");
		$cardUrl = 'href="'.PassUi::urlCard($ePass).'"';

		$html = $this->runOpen(fn() => $getCardLink->invoke(new SubscribeUi(), $ePass, TRUE));
		$this->assertEquals([TRUE, TRUE], [str_contains($html, $stoppedOwn), str_contains($html, $cardUrl)], 'témoin : le client lit sa carte retirée et peut en enregistrer une autre');

		$htmlMember = $this->runOpen(fn() => $getCardLink->invoke(new SubscribeUi(), $ePass, FALSE));
		$this->assertEquals([TRUE, FALSE, FALSE], [str_contains($htmlMember, $stoppedMember), str_contains($htmlMember, $stoppedOwn), str_contains($htmlMember, $cardUrl)], 'un membre lit la carte du client retirée, sans « votre carte » ni le geste du client');

		$ePass['cardRequestable'] = FALSE;

		$html = $this->runOpen(fn() => $getCardLink->invoke(new SubscribeUi(), $ePass, TRUE));
		$this->assertEquals(s("Après deux refus de suite, votre carte n'est plus utilisée pour cet abonnement."), strip_tags($html), 'sans échéance à régler par carte, le retrait se dit seul');
		$this->assertFalse(str_contains($html, '<a '), 'sans geste');

		// Sans échéance à venir, ou sur une structure qui ne débite plus de carte, la commande n'en dit rien
		foreach([TRUE, FALSE] as $requestable) {

			$ePass['cardRequestable'] = $requestable;
			$ePass['cardUnlinked'] = TRUE;

			$this->assertEquals('', $this->runOpen(fn() => $getCardLink->invoke(new SubscribeUi(), $ePass, TRUE)), 'l\'abonnement ne reçoit plus de carte');

		}

	}

	// Le second refus dit la carte retirée, et n'en propose une autre que si la commande la propose
	public function testCardStoppedMail(): void {

		$stopped = 'Après ce deuxième refus de suite, cette carte n\'est plus utilisée pour votre abonnement.';
		$another = 'Vous réglez vous-même les échéances suivantes, ou vous enregistrez une autre carte depuis la page de votre abonnement.';
		$following = 'Vous réglez vous-même les échéances suivantes';

		// Retrait différé chez le prestataire (`$forgotten` faux) : la carte ne se remplace pas encore. La 3e réclamée par
		// e-mail : la carte ne la prendrait pas, mais elle reste à venir
		foreach([
			[2, TRUE, FALSE, TRUE, TRUE],
			[3, TRUE, FALSE, FALSE, FALSE],
			[2, FALSE, FALSE, FALSE, TRUE],
			[2, TRUE, TRUE, FALSE, TRUE]
		] as [$position, $forgotten, $claimed, $expected, $expectedFollowing]) {

			$case = 'échéance '.$position.' sur 3'.($forgotten ? '' : ', retrait différé').($claimed ? ', 3e réclamée par e-mail' : '');

			CardProviderFixture::$forgotten = $forgotten;

			[$ePass, $dueAt] = $this->subscribeWithCard();

			CardProviderFixture::$outcome = PassCardLib::PAID;

			for($i = 1; $i <= $position; $i++) {

				if($i >= $position - 1) {
					CardProviderFixture::$outcome = PassCardLib::FAILED;
					CardProviderFixture::$failure = Payment::DECLINED;
				}

				$this->setClock($this->getPayment($ePass, $i)['dueAt'].' 07:00:00');

				// Écrit sans build() : la relance d'une échéance à venir n'a pas de geste
				if($claimed and $i === $position) {
					Payment::model()->update($this->getPayment($ePass, 3), ['emailedAt' => \Clock::datetime()]);
				}

				$cEmail = $this->getEmails($ePass, fn() => $this->debit());

				if($i === $position - 1) {
					$this->payByHand($ePass, $this->getPayment($ePass, $i)['amount']);
				}

			}

			$text = html_entity_decode($cEmail->first()['text'], ENT_QUOTES);

			$this->assertEquals([TRUE, $expected, $expectedFollowing], [str_contains($text, $stopped), str_contains($text, $another), str_contains($text, $following)], $case.' : une autre carte si la commande la propose, les échéances suivantes tant qu\'une reste à venir');
			$this->assertFalse(str_contains($text, 'lien de chaque'), $case.' : l\'e-mail du jour d\'échéance ne porte aucun lien, celui du retrait n\'en promet pas');

			$this->renderOrder($ePass, $html);
			$this->assertEquals($expected, str_contains($html, 'href="'.PassUi::urlCard($ePass).'"'), $case.' : la commande propose une autre carte de même');

			// Sans autre carte à proposer, la page de la carte dit le retrait comme la commande
			if($forgotten and $expected === FALSE) {

				$eUserOnline = \user\ConnectionLib::getOnline();
				\user\ConnectionLib::setOnline($this->getUser());

				try {
					$htmlCard = $this->renderView('pass/card', '/commande/{id}/carte', ['id' => (string)$ePass['sale']['id']])[1];
				} finally {
					\user\ConnectionLib::setOnline($eUserOnline);
				}

				$this->assertEquals([TRUE, FALSE], [
					str_contains($htmlCard, s("Après deux refus de suite, votre carte n'est plus utilisée pour cet abonnement.")),
					str_contains($htmlCard, s("Cet abonnement n'a plus d'échéance à venir que votre carte pourrait régler."))
				], $case.' : la page de la carte dit le retrait');

			}

		}

	}

	// La mise en garde, sur la page de la carte et sous l'échéance, dit quoi ne pas faire sans renvoyer le client vers la
	// structure (décidé le 2026-12-24)
	public function testUnconfirmedText(): void {

		$ePayment = new Payment(['id' => 1, 'dueAt' => '2026-12-23', 'amount' => 10.0, 'paid' => FALSE, 'card' => Payment::UNKNOWN]);

		$ePass = new Pass([
			'structure' => $this->eStructure,
			'cPaymentUnconfirmed' => new \Collection([$ePayment]),
			'cardRefused' => new Payment()
		]);

		foreach([
			'page de la carte' => new \ReflectionMethod(SubscribeUi::class, 'getCardUnconfirmed')->invoke(new SubscribeUi(), $ePass),
			'commande' => new \ReflectionMethod(PassUi::class, 'getPaymentCard')->invoke(new PassUi(), $ePass, $ePayment, TRUE)
		] as $place => $html) {
			$this->assertTrue(str_contains($html, 'n\'est pas encore confirmé. Ne réglez pas cette échéance autrement pour le moment.'), $place.' : la mise en garde');
			$this->assertEquals([FALSE, FALSE], [str_contains($html, 'Voyez avec'), str_contains($html, encode($this->eStructure['name']))], $place.' : sans nommer la structure');
		}

	}

	// Le bandeau du refus dit chaque cas en une phrase : celle d'une validation manquée n'est pas celle d'un refus
	public function testCardRefusedByFailure(): void {

		$ePass = new Pass([
			'cardLink' => new \payment\Link(),
			'structure' => $this->eStructure,
		]);

		// Le client, puis un membre de la structure, qui lit le même refus sur le compte du client
		foreach([TRUE, FALSE] as $own) {

			$sentences = [];

			foreach([Payment::DECLINED, Payment::OTHER, Payment::EXPIRED, Payment::INSUFFICIENT, Payment::AUTHENTICATION, Payment::UNREACHABLE] as $failure) {

				$ePass['cardRefused'] = new Payment(['id' => 1, 'dueAt' => '2026-12-23', 'missing' => 10.0, 'cardFailure' => $failure]);

				$html = new \ReflectionMethod(SubscribeUi::class, 'getCardRefused')->invoke(new SubscribeUi(), $ePass, $own);

				$sentences[$failure] = substr($html, 0, strpos($html, '</p>'));

			}

			$this->assertEquals($sentences[Payment::DECLINED], $sentences[Payment::OTHER], 'témoin : un refus sans raison se dit comme un refus');
			$this->assertEquals(5, count(array_unique($sentences)), 'une phrase par cas : '.implode(' | ', array_map(strip_tags(...), $sentences)));

		}

	}

	public function testOrderCardUnknown(): void {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::WAITING;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		CardProviderFixture::$outcome = PassCardLib::UNKNOWN;

		$this->setClock(date('Y-m-d', strtotime($dueAt.' + 1 day')).' 06:05:00');
		$this->resume(Payment::PROCESSING);

		$unknown = s("débit du {value}, à vérifier chez le prestataire", PassUi::getDate($dueAt));

		$ePassRecord = $this->renderRecord($ePass, html: $htmlRecord);
		$this->assertEquals(Payment::UNKNOWN, $ePassRecord['cPayment'][1]['card'], 'décor : le débit est illisible');
		$this->assertTrue(str_contains($htmlRecord, $unknown), 'témoin : la fiche demande à la structure de le vérifier');

		$this->renderOrder($ePass, $html);
		$this->assertFalse(str_contains($html, $unknown), 'la commande ne le demande pas au client');

		$unconfirmed = 'Un débit de votre carte n\'est pas encore confirmé. Ne réglez pas cette échéance autrement pour le moment.';
		$waiting = s("Le débit n'est pas encore confirmé.");

		$this->assertEquals([1, 0], [substr_count($html, $unconfirmed), substr_count($html, $waiting)], 'elle lui dit une fois de ne pas régler autrement');

		$rows = explode('<div class="util-table-row', substr($html, strpos($html, 'pass-payments')));
		$this->assertTrue(str_contains($rows[1], $unconfirmed), 'sous l\'échéance concernée');

		$late = s("En retard");
		$confirm = s("Débit à confirmer");

		$this->assertEquals([TRUE, FALSE, FALSE], [str_contains($rows[1], $confirm), str_contains($rows[1], $late), str_contains($rows[1], s("À régler"))], 'dont l\'état n\'est plus de la régler');
		$retained = s("Après la confirmation du débit précédent");

		$this->assertEquals([FALSE, TRUE, FALSE], [str_contains($rows[2], $confirm), str_contains($rows[2], $retained), str_contains($rows[2], s("À régler"))], 'la suivante attend la confirmation, sans « À régler »');

		$rowsRecord = $this->getRecordRows($htmlRecord, 'payments');

		$this->assertEquals([TRUE, FALSE], [str_contains($rowsRecord[0], $confirm), str_contains($rowsRecord[0], $late)], 'la fiche dit de même le débit à confirmer, et non un retard');
		$this->assertTrue(str_contains($rowsRecord[1], lcfirst($retained)), 'et la suivante, qui attend la confirmation');

		$this->renderOrder($ePass, $htmlMember, $this->getAdmin());
		$this->assertEquals([0, 1], [substr_count($htmlMember, $unconfirmed), substr_count($htmlMember, $waiting)], 'un membre de la structure ne lit pas « votre carte »');

	}

	// Une date de débit se calcule aussi sans carte (`PassLib::fillCard()`) : seule une carte enregistrée ferme la relance
	public function testRemindWithoutCard(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = $this->getPayment($ePass, 1)['dueAt'];

		$this->setClock(date('Y-m-d', strtotime($dueAt.' + 1 day')).' 10:00:00');

		$ePayment = $this->renderRecord($ePass)['cPayment'][1];

		$this->assertTrue($ePayment['late'], 'décor : la 1re échéance est en retard');

		// Posée à la main : `fillCard()` ne donne pas de date de débit à une échéance en retard sans carte, et la relance
		// ne doit pas en dépendre
		$ePayment['cardDebitAt'] = \Clock::date();

		$this->assertFalse($ePayment->isCardDebitPlanned(), 'sans carte, aucun débit n\'est prévu');
		$this->assertTrue($ePayment->acceptRemind(), 'et la relance reste ouverte');

	}

	// Entre minuit et le débit du matin, la relance d'une échéance que la carte va prendre est fermée
	public function testPagesClaimedByCard(): void {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = $this->getPayment($ePass, 1)['dueAt'];

		$this->setClock($dueAt.' 10:00:00');
		$this->saveCard($ePass);

		$tomorrow = date('Y-m-d', strtotime($dueAt.' + 1 day'));

		$this->setClock($tomorrow.' 00:30:00');

		$ePassRecord = $this->renderRecord($ePass, html: $html);

		$this->assertEquals($tomorrow, $ePassRecord['cPayment'][1]['cardDebitAt'], 'la fiche dit le jour du débit');
		$this->assertFalse($ePassRecord['cPayment'][1]->acceptRemind(), 'à la place de la relance');
		$this->assertFalse(str_contains($html, '/pass/payment:doRemind'), 'aucun bouton n\'appelle la relance');

		$this->setAdminOnline();
		$this->assertFalse($this->runOpen(fn() => $this->runPage('pass/payment', 'doRemind', 'POST', ['id' => (string)$this->getPayment($ePass, 1)['id']])) instanceof \ReloadAction, 'la route la refuse');
		$this->assertEquals(NULL, $this->getPayment($ePass, 1)['remindedAt']);

		$this->setClock($tomorrow.' 07:00:00');

		$this->assertEquals(1, $this->debit(), 'la carte prend l\'échéance');

	}

	// Un membre qui vend sans administrer ne voit ni « Demander la carte » ni « Retirer », que les routes lui refusent
	public function testPagesSeller(): void {

		$eMember = \structure\Member::model()
			->select(['user' => \user\User::getSelection(), 'role' => ['admin']])
			->whereStructure($this->eStructure)
			->whereStatus(\structure\Member::IN)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->find(fn(\structure\Member $eMember) => ($eMember['role']->notEmpty() and $eMember['role']['admin'] === FALSE and $eMember['user']->notEmpty()))
			->first() ?? new \structure\Member();

		if($this->assertDecorPresent($eMember->notEmpty(), 'la structure '.static::STRUCTURE.' a un membre qui ne l\'administre pas') === FALSE) {
			return;
		}

		$eUser = $eMember['user'];

		$cacheDisabled = \Cache::isDisabled();
		\Cache::disable();

		try {

			// Par le modèle, dans la transaction : le rôle de vente que `RoleLib::update()` poserait par le formulaire de l'équipe
			\structure\Role::model()->update($eMember['role'], ['selling' => TRUE]);
			\structure\MemberLib::clearCache();

			$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);

			$this->setClock(date('Y-m-d', strtotime($this->getPayment($ePass, 1)['dueAt'].' - 1 day')).' 18:00:00');

			$this->renderRecord($ePass, $eUser, $html);

			$this->assertFalse(str_contains($html, '/pass/pass:doRequestCard'), 'le membre qui vend ouvre la fiche, sans « Demander la carte »');

			\user\ConnectionLib::setOnline($eUser);
			$this->assertFalse($this->runOpen(fn() => $this->runPage('pass/pass', 'doRequestCard', 'POST', ['id' => (string)$ePass['id']])) instanceof \ReloadAction, 'que la route lui refuse');

			$this->saveCard($ePass);

			$this->renderRecord($ePass, $eUser, $html);

			$this->assertFalse(str_contains($html, '/pass/pass:doStopCard'), 'ni « Retirer »');

		} finally {

			$this->setAdminOnline();

			if($cacheDisabled === FALSE) {
				\Cache::enable();
			}

			\structure\MemberLib::clearCache();

		}

	}

	// Le renouvellement naît sans carte : il demande un nouvel accord
	public function testRenewed(): void {

		[$ePass] = $this->subscribeWithCard();

		$ePassNew = $this->subscribe($this->createOffer(), ['payments' => 2]);

		$this->assertEquals(NULL, PassLib::getById($ePassNew['id'], Pass::getSelection())['cardExternalId']);
		$this->assertTrue(PassLib::getById($ePass['id'], Pass::getSelection())->hasCard());

	}

	/**
	 * Un abonnement en trois échéances de 10 €, dont le client enregistre la carte la veille de la première.
	 *
	 * @return array{0: Pass, 1: string} l'abonnement et la date de la première échéance
	 */
	private function subscribeWithCard(): array {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);
		$dueAt = $this->getPayment($ePass, 1)['dueAt'];

		$this->setClock(date('Y-m-d', strtotime($dueAt.' - 1 day')).' 18:00:00');

		$this->saveCard($ePass);

		return [PassLib::getById($ePass['id'], Pass::getSelection()), $dueAt];

	}

	// Un abonnement à carte, ses 30 € réglés à la main d'un coup, ce qui émet la finale et retire la carte, remise ici, puis
	// ses `$canceled` dernières livraisons annulées
	private function subscribeSettled(int $canceled): Pass {

		[$ePass] = $this->subscribeWithCard();

		$this->payByHand($ePass, 30.0);

		$this->assertDecorPresent(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']->notEmpty(), 'la facture finale');
		$this->putCardInvoiced($ePass);

		foreach($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] > 6 - $canceled) as $eDelivery) {
			$this->assertTrue(DeliveryLib::cancel($eDelivery), 'décor : livraison annulée');
		}

		return $ePass;

	}

	// Trois livraisons annulées et 20 € repris sur la finale : 10 € réglés pour 15 € dus, dont 5 € sur la 2e échéance
	private function subscribeOwedReduced(): Pass {

		$ePass = $this->subscribeSettled(3);
		$this->payByHand($ePass, -20.0);

		return $ePass;

	}

	/**
	 * Une livraison annulée et les 30 € repris : 25 € dus, rien de réglé. Le débit de la 1re échéance est en cours quand le
	 * producteur crée un lien de ces 25 € depuis la facture finale. La banque le refuse à la reprise de l'heure
	 * (`resumeFailed()`).
	 *
	 * @return array{0: Pass, 1: \payment\Link}
	 */
	private function subscribeWaitingLinked(): array {

		$this->installLinkProvider();

		$ePass = $this->subscribeSettled(1);
		$this->payByHand($ePass, -30.0);
		$this->generateFinal($ePass);

		$dueAt = $this->getPayment($ePass, 1)['dueAt'];

		CardProviderFixture::$outcome = PassCardLib::WAITING;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$this->assertEquals([[10.0], Payment::PROCESSING], [CardProviderFixture::$amounts, $this->getPayment($ePass, 1)['card']], 'décor : le débit de 10 € est en cours');

		$eLink = $this->createFinalLink($ePass, 25.0, date('Y-m-d', strtotime($dueAt.' + 10 days')));

		CardProviderFixture::$outcome = PassCardLib::FAILED;
		CardProviderFixture::$failure = Payment::INSUFFICIENT;

		$this->setClock($dueAt.' 08:05:00');

		return [$ePass, $eLink];

	}

	// La facture finale générée, sans quoi elle ne reçoit pas de lien
	private function generateFinal(Pass $ePass): void {
		self::setGenerated(\selling\InvoiceLib::getById(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']['id'], \selling\Invoice::getSelection()));
	}

	// Résilié après ses `$done` premières livraisons, faites ici, ou sans aucune, ce qui rend tout ce qui est réglé
	private function cancelDone(Pass $ePass, int $done, \payment\Payment $ePaymentRefund = new \payment\Payment()): void {

		$end = 0;

		foreach($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] <= $done) as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livraison faite');
			$end = $eDelivery['id'];
		}

		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => 'Déménagement', 'cancelEnd' => $end]), $ePaymentRefund), 'décor : résilié');

	}

	/**
	 * 10 € réglés à la main, résilié sans livraison, puis ces 10 € remboursés sur la vente. La résiliation les note rendus
	 * sur son avoir (`testRefundedOnCreditNoteUnknown()`), d'où le producteur les retire pour les noter sur la vente : seul
	 * un règlement de la vente baisse ce qu'elle a reçu, et fait sortir l'échéance.
	 */
	private function cancelRefunded(Pass $ePass): void {

		$this->payByHand($ePass, 10.0, invoiced: FALSE);
		$this->cancelDone($ePass, 0, $this->getRefund());

		// Lus avant la requête des règlements, que leur propre lecture viderait
		$cSaleCredit = PaymentLib::getCreditNotes(\selling\SaleLib::getById($ePass['sale']['id']));

		\payment\PaymentLib::delete(\payment\Payment::model()
			->select(\payment\Payment::getSelection())
			->whereSale('IN', $cSaleCredit)
			->get());

		$this->payByHand($ePass, -10.0);

	}

	// « Noter le remboursement » de tout le trop-perçu
	private function refundOverpaid(Pass $ePass): void {
		$this->assertTrue(PassLib::refundOverpaid($ePass, $this->getRefund()), 'décor : le trop-perçu est remboursé');
	}

	private function getRefund(): \payment\Payment {

		return new \payment\Payment([
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'paidAt' => \Clock::date(),
		]);

	}

	// Les échéances que montre la fiche, chacune par son montant et l'état de son débit, et la page rendue
	private function readCards(Pass $ePass, ?string &$html = NULL): array {
		return $this->renderRecord($ePass, html: $html)['cPayment']->makeArray(fn(Payment $ePayment) => [$ePayment['amount'], $ePayment['card']]);
	}

	// Les 10 € d'une échéance réglée ce jour par `payByHand()`, sur la fiche
	private function getSettledText(): string {
		return '10,00 € réglé le '.\util\DateUi::numeric(\Clock::date()).' · '.\payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first()['name'];
	}

	// Le prestataire de lien des tests, sous la valeur Stripe, relié à la structure du décor
	private function installLinkProvider(): void {

		\payment\PartnerProviderFixture::install(\payment\Link::STRIPE);
		\payment\PartnerProviderFixture::link($this->eStructure);
		\payment\PartnerLib::clearCache();

	}

	// Les liens de paiement de la vente de la souscription
	private function getLinks(Pass $ePass): \Collection {

		return \payment\Link::model()
			->select(['id', 'source', 'status', 'amountIncludingVat', 'validUntil'])
			->whereSale($ePass['sale'])
			->getCollection();

	}

	// Les liens de paiement de la facture finale
	private function getFinalLinks(Pass $ePass): \Collection {

		return \payment\Link::model()
			->select(['id', 'source', 'status', 'amountIncludingVat', 'validUntil'])
			->whereInvoice(\selling\SaleLib::getById($ePass['sale']['id'])['invoice'])
			->getCollection();

	}

	// Écrit sans build() : le lien n'est pas le sujet, seul compte qu'il soit actif sur la facture finale
	private function createFinalLink(Pass $ePass, float $amount, string $validUntil): \payment\Link {

		$eLink = new \payment\Link([
			'structure' => $this->eStructure,
			'source' => \payment\Link::INVOICE,
			'invoice' => \selling\SaleLib::getById($ePass['sale']['id'])['invoice'],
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

	private function saveCard(Pass $ePass): void {

		$fw = new \FailWatch();

		$this->runOpen(fn() => PassLib::saveCard(PassLib::getById($ePass['id'], Pass::getSelection()), 'seti_carte'.$ePass['id']));

		$this->assertTrue($fw->ok(), json_encode($fw->get()));

	}

	/**
	 * La 1re échéance, passée, que la carte a peut-être prise : elle ne se relance ni depuis la fiche ni par la route, et se
	 * relance par les deux une fois son débit refusé.
	 */
	private function assertRemindOnceRefused(Pass $ePass, string $card): void {

		$ePayment = $this->getPayment($ePass, 1);

		$this->assertEquals($card, $ePayment['card'], 'décor : le débit n\'a pas d\'issue');

		$remind = function() use($ePass, $ePayment): array {

			$ePassRecord = $this->renderRecord($ePass, html: $html);

			$this->setAdminOnline();
			$action = $this->runOpen(fn() => $this->runPage('pass/payment', 'doRemind', 'POST', ['id' => (string)$ePayment['id']]));

			return [
				'late' => $ePassRecord['cPayment'][1]['late'],
				'button' => str_contains($html, '/pass/payment:doRemind'),
				'sent' => ($action instanceof \ReloadAction),
				'reminded' => ($this->getPayment($ePass, 1)['remindedAt'] !== NULL)
			];

		};

		$this->assertEquals(['late' => TRUE, 'button' => FALSE, 'sent' => FALSE, 'reminded' => FALSE], $remind(), 'le débit a pu aboutir');

		// Écrit sans build() : le débit tranché en refus
		Payment::model()->update($ePayment, ['card' => Payment::FAILED, 'cardFailure' => Payment::DECLINED]);

		$this->assertEquals(['late' => TRUE, 'button' => TRUE, 'sent' => TRUE, 'reminded' => TRUE], $remind(), 'témoin : refusé, l\'échéance se relance');

	}

	/**
	 * Résilié, l'abonnement ne doit plus rien et son débit attend toujours une réponse : « Débits à confirmer » et sa fiche
	 * le disent, avec la somme demandée à la carte, ou sans montant quand elle n'est plus gardée, et jamais 0,00 €.
	 */
	private function assertDebitShown(Pass $ePass, string $dueAt, ?float $amount): void {

		$money = ($amount === NULL) ? '' : \util\TextUi::money($amount);
		$html = $this->renderView('pass/index', '/ferme/{id}/abonnements', ['id' => (string)$this->eStructure['id'], 'due' => 'debits'])[1];

		$this->assertEquals([
			'' => [NULL, [
				[$ePass['customer']->getName().' '.lcfirst(PassUi::p('status')->values[Pass::CANCELED]), 'Panier du décor', mb_ucfirst(PassUi::getDate($dueAt)), $money],
			]]
		], $this->getConsoleSections($html), 'la vue le garde, avec la somme demandée à la carte');
		$this->assertEquals(
			($amount === NULL) ? ['1', 'abonnement', '', TRUE] : [$money, '1 abonnement', '', TRUE],
			$this->getConsoleViews($html)[s("Débits à confirmer")] ?? NULL,
			'la tuile porte la somme, ou le nombre quand elle est inconnue'
		);

		$this->renderRecord($ePass, html: $record);

		$this->assertTrue(str_starts_with($this->readRecordItem($record, s("Règlement")), 'Débit à confirmer'), 'la rangée du règlement le dit');

		$step = self::readRendered($money.' '.s("Débit à confirmer").' '.s("débit du {value}, à vérifier chez le prestataire", PassUi::getDate($dueAt)));

		$this->assertEquals([$step], array_values(array_filter($this->readRecordRows($record, 'payments'), fn(string $row) => str_contains($row, 'Débit à confirmer'))), 'et la ligne de son échéance la même somme, jamais 0,00 €');

	}

	// Un abonnement dont le débit de la 1re échéance est devenu illisible, le lendemain de sa date
	private function subscribeUnknown(): array {

		[$ePass, $dueAt] = $this->subscribeWithCard();

		CardProviderFixture::$outcome = PassCardLib::WAITING;

		$this->setClock($dueAt.' 07:00:00');
		$this->debit();

		$this->setClock($dueAt.' 08:00:00');
		$this->runOpen(fn() => PaymentLib::emailDue());

		CardProviderFixture::$outcome = PassCardLib::UNKNOWN;

		$this->setClock(date('Y-m-d', strtotime($dueAt.' + 1 day')).' 06:05:00');
		$this->resume(Payment::PROCESSING);

		return [$ePass, $dueAt];

	}

	// La reprise de nuit des débits illisibles, `$days` jours après l'échéance, et les e-mails qu'elle envoie au client
	private function resumeNight(Pass $ePass, string $dueAt, int $days, string $outcome): \Collection {

		CardProviderFixture::$outcome = $outcome;

		$this->setClock(date('Y-m-d', strtotime($dueAt.' + '.$days.' days')).' 04:25:00');

		return $this->getEmails($ePass, fn() => $this->resume(Payment::UNKNOWN));

	}

	// Les e-mails que `$run` envoie au client de l'abonnement
	private function getEmails(Pass $ePass, \Closure $run): \Collection {

		$email = $ePass['customer']['email'];

		// La table se lit à partir de son dernier e-mail : le destinataire n'y a pas d'index
		$eEmailLast = \mail\Email::model()
			->select('id')
			->sort(['id' => SORT_DESC])
			->get();

		$this->runListened($email, $run);

		return \mail\Email::model()
			->select(['id', 'subject', 'text', 'html'])
			->whereId('>', $eEmailLast['id'])
			->whereTo($email)
			->getCollection();

	}

	/**
	 * Les e-mails que `$run` envoie au client, et dans `$warnings` les avertissements qu'il lève. Le relevé se pose sous
	 * `runListened()`, qui retient tout ce qui se lève pendant le geste.
	 */
	private function getEmailsWarned(Pass $ePass, \Closure $run, ?array &$warnings): \Collection {

		$warnings = [];

		return $this->getEmails($ePass, function() use($run, &$warnings): void {

			set_error_handler(function(int $level, string $message) use(&$warnings): bool {

				if($level === E_USER_WARNING) {
					$warnings[] = $message;
				}

				return TRUE;

			});

			try {
				$run();
			} finally {
				restore_error_handler();
			}

		});

	}

	// L'échéance, la 2e par défaut, refusée par la carte à sa date `$dueAt`, sans que le repli signale d'erreur, et les
	// e-mails au client
	private function failWithoutWarning(Pass $ePass, string $dueAt, int $position = 2): \Collection {

		CardProviderFixture::$outcome = PassCardLib::FAILED;
		CardProviderFixture::$failure = Payment::INSUFFICIENT;

		$this->setClock($dueAt.' 07:00:00');

		$cEmail = $this->getEmailsWarned($ePass, fn() => $this->debit(), $warnings);

		$this->assertEquals(Payment::FAILED, $this->getPayment($ePass, $position)['card'], 'décor : le débit est refusé');
		$this->assertEquals([], $warnings, 'le repli ne signale aucune erreur');

		return $cEmail;

	}

	// L'échéance refusée le matin de son jour, puis réglée à la main : la suivante se débite
	private function failDebit(Pass $ePass, int $position): void {

		$ePayment = $this->getPayment($ePass, $position);

		CardProviderFixture::$outcome = PassCardLib::FAILED;
		CardProviderFixture::$failure = Payment::INSUFFICIENT;

		$this->setClock($ePayment['dueAt'].' 07:00:00');
		$this->debit();

		$this->assertEquals(Payment::FAILED, $this->getPayment($ePass, $position)['card'], 'décor : le débit de l\'échéance '.$position.' est refusé');

		$this->payByHand($ePass, $ePayment['amount']);

	}

	// La carte retirée après deux refus de suite, comme la lisent la commande du client puis la fiche du producteur
	private function getStoppedFailed(Pass $ePass): array {

		return [
			$this->renderOrder($ePass)['cardStoppedFailed'],
			$this->renderRecord($ePass)['cardStoppedFailed']
		];

	}

	// La passe du matin, puis les factures du décor sur ce qu'elle a débité
	private function debit(): int {
		return self::runDepositsWithoutPdf($this->eStructure, fn() => $this->debitOnly());
	}

	// La passe seule, pour juger ce que le débit écrit lui-même
	private function debitOnly(): int {
		return $this->runOpen(fn() => PaymentLib::debitCards());
	}

	private function resume(string $card): void {
		self::runDepositsWithoutPdf($this->eStructure, fn() => $this->runOpen(fn() => PaymentLib::resumeCards($card)));
	}

	// La reprise de l'heure d'un débit que la banque refuse, telle que la passe la joue : un refus ne règle rien, et le décor
	// n'a pas de facture à faire
	private function resumeFailed(): void {
		$this->runOpen(fn() => PaymentLib::resumeCards(Payment::PROCESSING));
	}

	/**
	 * La commande de la souscription, rendue par sa vue pour le client, ou pour le membre de la structure donné : rend
	 * l'abonnement que la page a préparé, et `$html` le rendu, dont se lisent les adresses des gestes et ce qu'il tait.
	 */
	private function renderOrder(Pass $ePass, ?string &$html = NULL, \user\User $eUser = new \user\User()): Pass {

		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUser->empty() ? $this->getUser() : $eUser);

		try {
			[$data, $html] = $this->renderView('selling/order', '/commande/{id}', ['id' => (string)$ePass['sale']['id']]);
			return $data->ePass;
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

	}

	// La fiche de l'abonnement, rendue de même pour le producteur, ou pour le membre donné
	private function renderRecord(Pass $ePass, \user\User $eUser = new \user\User(), ?string &$html = NULL): Pass {

		$eUserOnline = \user\ConnectionLib::getOnline();

		if($eUser->empty()) {
			$this->setAdminOnline();
		} else {
			\user\ConnectionLib::setOnline($eUser);
		}

		try {
			[$data, $html] = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']]);
			return $data->e;
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

	}

	// La notification du débit d'une échéance, telle que la file la traite
	private function describeFailed(Pass $ePass, int $position): \notification\Notification {
		return NotificationLib::describe(NotificationLib::CARD_FAILED, $this->eStructure, $this->getPayment($ePass, $position)['id']);
	}

	// Les notifications de refus posées pour l'échéance (`NotificationLib::cardFailed()`)
	private function getNotificationTasks(Payment $ePayment): \Collection {

		return \queue\Task::model()
			->select(['id'])
			->whereReference($this->eStructure['id'])
			->whereAction(\notification\NotificationLib::getAction(NotificationLib::CARD_FAILED))
			->whereElement($ePayment['id'])
			->getCollection();

	}

	// Les notifications ouvertes à la structure, comme une structure qui a l'offre
	private function runNotified(\Closure $run): void {

		$enabled = \notification\NotificationSetting::$enabled;
		$pilotage = \notification\NotificationSetting::$pilotage;

		\notification\NotificationSetting::$enabled = fn() => TRUE;
		\notification\NotificationSetting::$pilotage = fn() => TRUE;

		try {
			$run();
		} finally {
			\notification\NotificationSetting::$enabled = $enabled;
			\notification\NotificationSetting::$pilotage = $pilotage;
		}

	}

	// Un règlement noté à la main sur la vente de souscription, ou sur sa facture finale une fois émise, par le premier mode
	// que le panneau propose ; négatif, il est repris au client ; `$collected`, un prestataire l'a déjà encaissé ;
	// `$invoiced` à FALSE, sans les factures du décor (`invoicePaid()`) : un acompte serait rendu par son avoir à lui
	private function payByHand(Pass $ePass, float $amount, bool $collected = FALSE, bool $invoiced = TRUE): void {

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$eElement = $eSale['invoice']->empty() ? $eSale : \selling\InvoiceLib::getById($eSale['invoice']['id']);

		$ePayment = new \payment\Payment([
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => \Clock::date(),
		]);

		$pay = fn() => \payment\PaymentTransactionLib::addCollection($eElement, new \Collection([$ePayment]), $collected);

		if($invoiced) {
			self::runDepositsWithoutPdf($this->eStructure, $pay);
		} else {
			$pay();
		}

	}

	private function assertThrows(\Closure $run, string $message): void {

		try {
			$run();
		} catch(\Exception) {
			$this->assertTrue(TRUE);
			return;
		}

		$this->assertTrue(FALSE, $message);

	}

	private function getPayment(Pass $ePass, int $position): Payment {

		return Payment::model()
			->select(Payment::getSelection())
			->wherePass($ePass)
			->wherePosition($position)
			->get();

	}

}
?>
