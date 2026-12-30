<?php
namespace amap;

/**
 * Le chèque reçu d'une échéance dont le montant a baissé depuis
 * (`SubscriptionPayment::isCheckExceeding()`), de sa lecture à son dépôt ou à son retour.
 *
 * Ce qui s'y prouve, sur 600 € en 3 échéances de 200 €, la première réglée et les chèques des deux
 * autres reçus, puis des distributions annulées à 50 € l'une :
 * 1. réglée au chèque, l'échéance crédite le montant du chèque, et l'écart reste au solde libre ;
 * 2. réglée à un autre moyen, elle crédite son propre montant ;
 * 3. à zéro, son chèque déposé tel quel va entier au solde libre ;
 * 4. annuler le règlement reprend le montant du chèque ;
 * 5. un lot crédite chaque échéance à son montant ;
 * 6. une échéance passée ramenée avant la remise du chèque n'a rien à remplacer ;
 * 7. à zéro, elle se lit tant que son chèque n'est pas rendu, et nulle part sans chèque ;
 * 8. le chèque rendu, elle redevient à remettre à son montant, ou sort quand elle est à zéro ;
 * 9. la résiliation garde les chèques reçus, pour ce qui reste dû ou à rendre ;
 * 10. le dû qui remonte rend l'échéance au montant de son chèque ;
 * 11. un chèque reçu se note réglé au chèque, même quand le contrat a un autre moyen par défaut ;
 * 12. « Résilier » annonce les distributions, le reste dû et les chèques que la résiliation écrit ensuite ;
 * 13. les e-mails d'une résiliation, d'un arrêt accepté et d'une signature disent les chèques à remplacer ou à rendre ;
 * 14. la fiche, l'onglet, la page d'une échéance, son pointage et l'espace de l'adhérent les disent aussi, et un chèque
 * à rendre n'y a ni case ni interrupteur ;
 * 15. la note au chèque dit ce qui reste dans la cagnotte, celle à un autre moyen que le chèque reste à rendre ;
 * 16. « Marquer réglées » sur une date dit ce que le chèque vaut de plus, et ne prend pas un chèque à rendre ;
 * 17. ce que le chèque déposé vaut de plus n'est à rendre qu'une fois le contrat entièrement réglé ;
 * 18. un chèque reçu puis réglé à un autre moyen se lit à rendre sur chaque écran, jusqu'au geste « Chèque rendu » ;
 * 19. le même chèque quand il vaut plus que l'échéance, au-dessus du pli de l'onglet, et l'annulation du règlement ;
 * 20. une échéance réglée par son chèque, ou dont le moyen n'est pas connu, ne demande de rendre aucun chèque ;
 * 21. « Chèque rendu » demande à confirmer le montant et l'adhérent, « Chèque non reçu » ne demande rien ;
 * 22. « Marquer réglées » dit, à un autre moyen que le chèque, les chèques reçus qui restent à rendre ;
 * 23. l'interrupteur le demande aussi quand le contrat n'accepte plus le chèque, et ne demande rien sinon.
 *
 * Lancement : dev/test package=amap file=SubscriptionPaymentExceeding
 */
class SubscriptionPaymentExceedingTest extends SubscriptionFixtureTest {

	const CHECK = 200.0;

	/** Même raison que `SheetTest::tearDown()` : les moyens se mémoïsent par processus. */
	public function tearDown(): void {

		parent::tearDown();

		\payment\MethodLib::deleteCache(new \structure\Structure(['id' => $this->structureFirst]));

	}

	public function testACheckAboveItsPaymentCreditsItsOwnAmount(): void {

		if(($scene = $this->exceedingScene('Aurore', 1)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates] = $scene;

		$this->assertEquals([150.0, self::CHECK], $this->amounts($eSubscription, $dueDates[2]), 'témoin : la baisse ne laisse pas une échéance de 150 € sous un chèque de 200 €');

		$balance = $this->balance($eSubscription);
		$envelope = $this->envelope($eSubscription);

		$this->pay($eSubscription, $dueDates[2], $this->method(\payment\MethodLib::CHECK));

		$this->assertEquals([self::CHECK, 150.0], [round($this->balance($eSubscription) - $balance, 2), round($this->envelope($eSubscription) - $envelope, 2)], 'le chèque de 200 € ne crédite pas 200 €, dont 150 € pour l\'échéancier');
		$this->assertEquals([150.0, self::CHECK], $this->amounts($eSubscription, $dueDates[2]), 'le règlement change le montant de l\'échéance ou celui de son chèque');

		// L'annulation du règlement reprend ce que le chèque a crédité, pas le montant de l'échéance.
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doUnpay', ['id' => $this->payment($eSubscription, $dueDates[2])['id']]), 'le règlement ne s\'annule pas');
		$this->assertEquals([$balance, $envelope], [$this->balance($eSubscription), $this->envelope($eSubscription)], 'annuler le règlement ne reprend pas les 200 € du chèque');

	}

	public function testAnotherMethodCreditsThePayment(): void {

		if(($scene = $this->exceedingScene('Bertille', 1)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates] = $scene;

		$balance = $this->balance($eSubscription);

		$this->pay($eSubscription, $dueDates[2], $this->methodCash());

		$this->assertEquals(150.0, round($this->balance($eSubscription) - $balance, 2), 'réglée en espèces, l\'échéance crédite le montant de son chèque');

	}

	public function testWhatTheCheckPaysAboveIsToReturnOnceTheContractIsPaid(): void {

		if(($scene = $this->exceedingScene('Capucine', 1)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, $eProducer, $cDistribution] = $scene;

		$this->pay($eSubscription, $dueDates[2], $this->method(\payment\MethodLib::CHECK));

		$this->assertEquals(0.0, $this->amountToReturn($eProducer, $eSubscription), 'le contrat a encore 200 € à régler, et 50 € sont déjà à rendre');

		$this->pay($eSubscription, $dueDates[1], $this->method(\payment\MethodLib::CHECK));

		$this->assertEquals(50.0, $this->amountToReturn($eProducer, $eSubscription), 'les 50 € que le chèque a réglés en trop ne sont pas à rendre');

		$canceled = $this->panelCanceled($eSubscription, $this->getDeliveryDate($this->nth($cDistribution, 10)));

		$this->assertEquals([550.0, 0.0, 600.0, 50.0, TRUE], [$canceled['amountAfter'], $canceled['owed'], $canceled['settled'], $canceled['overpaid'], $canceled['toReturn']], '« Résilier » ne compte pas ce que le chèque a réglé en trop');

	}

	public function testAnEmptyPaymentPutsItsWholeCheckInTheFreeBalance(): void {

		if(($scene = $this->exceedingScene('Clément', 5)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, $eProducer] = $scene;

		$this->assertEquals([0.0, self::CHECK], $this->amounts($eSubscription, $dueDates[2]), 'témoin : la baisse ne laisse pas une échéance à zéro sous un chèque de 200 €');

		$balance = $this->balance($eSubscription);
		$envelope = $this->envelope($eSubscription);

		$this->pay($eSubscription, $dueDates[2], $this->method(\payment\MethodLib::CHECK));

		$this->assertEquals([self::CHECK, 0.0], [round($this->balance($eSubscription) - $balance, 2), round($this->envelope($eSubscription) - $envelope, 2)], 'le chèque déposé sur une échéance à zéro n\'est pas entier au solde libre');

		$this->assertEquals(0.0, $this->amountToReturn($eProducer, $eSubscription), 'le contrat a encore 150 € à régler, et ce que ce chèque a payé au-delà est déjà à rendre');

	}

	public function testABatchCreditsEachPaymentAtItsOwnAmount(): void {

		if(($scene = $this->exceedingScene('Delphine', 1)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates] = $scene;

		$balance = $this->balance($eSubscription);

		// Le lot de l'onglet ne prend que les échéances arrivées.
		$this->setClock($dueDates[2].' 12:00:00');

		// Le chèque de la deuxième échéance vaut ce qu'elle demande, celui de la troisième la dépasse.
		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doPayCollection', [
			'ids' => [$this->payment($eSubscription, $dueDates[1])['id'], $this->payment($eSubscription, $dueDates[2])['id']],
			'method' => $this->method(\payment\MethodLib::CHECK),
			'paidAt' => \Clock::date()
		]), 'le lot ne se note pas réglé');

		$this->assertEquals(2 * self::CHECK, round($this->balance($eSubscription) - $balance, 2), 'le lot ne crédite pas deux chèques de 200 €');

	}

	public function testACheckGivenForALoweredPaymentHasNothingToReplace(): void {

		if(($scene = $this->exceedingScene('Émile', 1, received: FALSE)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates] = $scene;

		// La troisième échéance, passée, est ramenée par une seconde annulation avant que son chèque soit remis.
		$this->setClock(date('Y-m-d', strtotime($dueDates[2].' +1 day')).' 12:00:00');
		$this->tuneAmount($eSubscription, 45.0);

		[$amount, $amountCalled] = $this->amounts($eSubscription, $dueDates[2]);

		$this->assertTrue($amount < $amountCalled, 'témoin : l\'échéance passée n\'est pas ramenée sous son montant d\'appel');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doReceiveCheck', ['id' => $this->payment($eSubscription, $dueDates[2])['id']]), 'le chèque n\'est pas noté reçu');

		$this->assertEquals([$amount, $amount], $this->amounts($eSubscription, $dueDates[2]), 'le chèque remis pour le montant ramené se lit à remplacer');

	}

	public function testAnEmptyPaymentReadsUntilItsCheckIsReturned(): void {

		if(($scene = $this->exceedingScene('Fanny', 4)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, $eProducer] = $scene;

		$id = $this->payment($eSubscription, $dueDates[2])['id'];

		$this->assertTrue(SubscriptionPaymentLib::getByDate($eProducer, $dueDates[2])->offsetExists($id), 'la page de la date perd le chèque à rendre');
		$this->assertTrue(SubscriptionPaymentLib::findShown(SubscriptionPaymentLib::getBySubscription($eSubscription))->offsetExists($id), 'la souscription perd le chèque à rendre');

		// La date n'a plus d'échéance une fois le chèque rendu : sa page mène à l'onglet.
		$action = $this->executePageAction('amap/subscriptionPayment:doUnreceiveCheck', ['id' => $id]);

		$this->assertEquals(\RedirectAction::class, ($action === NULL) ? NULL : get_class($action), 'le chèque ne se note pas rendu');
		$this->assertTrue(str_starts_with(new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action), SubscriptionPaymentUi::url($eProducer['producer'], $eProducer, 'scheduled')), 'le chèque rendu ne mène pas à l\'onglet Règlements');

		$this->assertFalse(SubscriptionPaymentLib::getByDate($eProducer, $dueDates[2])->offsetExists($id), 'une échéance à zéro reste sur la page de sa date une fois son chèque rendu');
		$this->assertFalse(SubscriptionPaymentLib::findShown(SubscriptionPaymentLib::getBySubscription($eSubscription))->offsetExists($id), 'une échéance à zéro reste à la souscription une fois son chèque rendu');

	}

	public function testAReturnedCheckIsToBeGivenAgainForThePayment(): void {

		if(($scene = $this->exceedingScene('Gaspard', 1)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates] = $scene;

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doUnreceiveCheck', ['id' => $this->payment($eSubscription, $dueDates[2])['id']]), 'le chèque ne se note pas rendu');
		$this->assertEquals([150.0, 150.0], $this->amounts($eSubscription, $dueDates[2]), 'l\'échéance garde le montant du chèque rendu');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doReceiveCheck', ['id' => $this->payment($eSubscription, $dueDates[2])['id']]), 'le nouveau chèque ne se note pas reçu');
		$this->assertEquals([150.0, 150.0], $this->amounts($eSubscription, $dueDates[2]), 'le nouveau chèque se lit à remplacer');

	}

	public function testACancellationKeepsTheReceivedChecks(): void {

		if(($scene = $this->exceedingScene('Hélène', 0)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, , $cDistribution] = $scene;

		// Cinq paniers pris, 250 € dus dont 200 € réglés : le chèque suivant porte les 50 € restants, le dernier est à rendre.
		$this->cancelSubscription($eSubscription, $this->getDeliveryDate($this->nth($cDistribution, 4)));

		$this->assertEquals([50.0, self::CHECK], $this->amounts($eSubscription, $dueDates[1]), 'l\'échéance au chèque reçu ne porte pas le reste dû');
		$this->assertEquals([0.0, self::CHECK], $this->amounts($eSubscription, $dueDates[2]), 'la résiliation perd le chèque reçu d\'une échéance d\'après la borne');
		$this->assertEquals(3, SubscriptionPayment::model()->whereSubscription($eSubscription)->count(), 'la résiliation ajoute une échéance au reste que le chèque porte déjà');

	}

	public function testThePanelSaysWhatTheCancellationWrites(): void {

		if(($scene = $this->exceedingScene('Lucie', 0)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, , $cDistribution] = $scene;

		$endAt = $this->getDeliveryDate($this->nth($cDistribution, 4));

		$canceled = $this->panelCanceled($eSubscription, $endAt);

		$this->assertEquals([5, 12, 600.0, 250.0, 50.0], [$canceled['billedLeft'], $canceled['billed'], $canceled['amountBefore'], $canceled['amountAfter'], $canceled['owed']], 'le panneau ne dit pas 5 distributions sur 12, 600 € ramenés à 250 €, dont 50 € à régler');

		$announced = $canceled['cSubscriptionPaymentExceeding']->makeArray(fn(SubscriptionPayment $e) => [$e['dueAt'], $e['amount'], $e['amountCalled']]);

		$this->assertEquals([[$dueDates[1], 50.0, self::CHECK], [$dueDates[2], 0.0, self::CHECK]], array_values($announced), 'le panneau n\'annonce pas le chèque à remplacer et le chèque à rendre');

		$this->cancelSubscription($eSubscription, $endAt);

		$cSubscriptionPayment = SubscriptionPaymentLib::getBySubscription($eSubscription);

		$this->assertEquals($canceled['owed'], round($cSubscriptionPayment->find(fn(SubscriptionPayment $e) => $e['paidAt'] === NULL)->sum('amount'), 2), 'la résiliation ne laisse pas le reste dû que le panneau annonce');
		$this->assertEquals(array_values($announced), array_values(SubscriptionPaymentLib::findExceeding($cSubscriptionPayment)->makeArray(fn(SubscriptionPayment $e) => [$e['dueAt'], $e['amount'], $e['amountCalled']])), 'la résiliation n\'écrit pas les chèques que le panneau annonce');

	}

	/** Sans chèque, les échéances d'après la date sortent : ce qui reste dû ne se lit que sur le panneau. */
	public function testThePanelSaysTheRestWithoutAnyCheck(): void {

		if(($scene = $this->exceedingScene('Marius', 0, received: FALSE)) === NULL) {
			return;
		}

		[$eSubscription, , , $cDistribution] = $scene;

		// Trois paniers pris, 150 € dus pour 200 € réglés, puis cinq, dont 50 € restent à régler.
		$this->assertEquals(0.0, $this->panelCanceled($eSubscription, $this->getDeliveryDate($this->nth($cDistribution, 2)))['owed'], 'un règlement au-delà du dû laisse un reste à régler');

		$endAt = $this->getDeliveryDate($this->nth($cDistribution, 4));
		$canceled = $this->panelCanceled($eSubscription, $endAt);

		$this->assertEquals([50.0, TRUE], [$canceled['owed'], $canceled['cSubscriptionPaymentExceeding']->empty()], 'le panneau ne dit pas les 50 € restants, ou annonce un chèque que personne n\'a reçu');

		$this->cancelSubscription($eSubscription, $endAt);

		$this->assertEquals(50.0, round(SubscriptionPaymentLib::getBySubscription($eSubscription)->find(fn(SubscriptionPayment $e) => $e['paidAt'] === NULL)->sum('amount'), 2), 'la résiliation n\'écrit pas les 50 € annoncés');

	}

	public function testThePanelSaysNothingForAnotherDate(): void {

		if(($scene = $this->exceedingScene('Nina', 0)) === NULL) {
			return;
		}

		[$eSubscription, , , $cDistribution] = $scene;

		$endAt = $this->getDeliveryDate($this->nth($cDistribution, 4));

		$this->assertTrue($this->panelCanceled($eSubscription, $endAt) !== NULL, 'témoin : une date du sélecteur n\'a pas de chiffres');
		$this->assertEquals(NULL, $this->panelCanceled($eSubscription, date('Y-m-d', strtotime($endAt.' +1 day'))), 'une date que le sélecteur ne propose pas a des chiffres');

	}

	public function testTheMailsSayTheChecksToGiveBack(): void {

		if(($scene = $this->exceedingScene('Odile', 0)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, , $cDistribution] = $scene;

		$this->cancelSubscription($eSubscription, $this->getDeliveryDate($this->nth($cDistribution, 4)));

		$eSubscriptionRead = SubscriptionLib::getForMailByAmap($eSubscription);
		$eSubscriptionRead['eSubscriptionBefore'] = $eSubscriptionRead;

		foreach([
			'à l\'adhérent' => MailUi::getSubscriptionByAmapCustomerMail($eSubscriptionRead, SubscriptionLib::BY_AMAP_CANCEL),
			'au producteur' => MailUi::getSubscriptionByAmapProducerMail($eSubscriptionRead, SubscriptionLib::BY_AMAP_CANCEL),
			// La signature d'un changement de produit pose sur la nouvelle souscription le même état.
			'de signature' => MailUi::getSubscriptionSignedMail(SubscriptionLib::getForMail($eSubscription)),
			'de copie' => MailUi::getSubscriptionSignedCopyMail(SubscriptionLib::getForMail($eSubscription))
		] as $name => [, , $html]) {
			$this->assertChecks($html, $dueDates, 'l\'e-mail '.$name);
		}

	}

	public function testTheMailOfAStopSaysTheChecksToGiveBack(): void {

		if(($scene = $this->exceedingScene('Pablo', 0, account: TRUE)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, , $cDistribution] = $scene;

		$this->connect($this->userEmployee);

		// L'arrêt part de la sixième distribution : cinq paniers pris, comme la résiliation.
		$this->assertEquals([\RedirectAction::class, NULL], $this->executePage('amap/subscriptionRequest:doCreate', ['subscription' => $eSubscription['id'], 'type' => SubscriptionRequest::STOP, 'distribution' => $this->nth($cDistribution, 5)['id']]), 'témoin : la demande d\'arrêt est refusée');

		$eSubscriptionRequest = SubscriptionRequestLib::getWaitingBySubscription($eSubscription);

		$this->connect($this->userProducer);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionRequest:doAccept', ['id' => $eSubscriptionRequest['id']]), 'témoin : l\'arrêt n\'est pas accepté');

		$this->assertChecks(MailUi::getSubscriptionRequestStopAcceptedMail(SubscriptionRequestLib::getForMail($eSubscriptionRequest))[2], $dueDates, 'l\'e-mail d\'un arrêt accepté');

	}

	public function testTheChecksReadOnEveryScreen(): void {

		if(($scene = $this->exceedingScene('Quentin', 0, account: TRUE)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, $eProducer, $cDistribution] = $scene;

		$tabUrl = SubscriptionPaymentUi::url($eProducer['producer'], $eProducer, 'scheduled');
		[$toReplace, $toReturn] = [$this->payment($eSubscription, $dueDates[1])['id'], $this->payment($eSubscription, $dueDates[2])['id']];

		// Au jour de la troisième échéance, l'onglet coche les deux, dont le chèque vaut le montant.
		$this->setClock($dueDates[2].' 12:00:00');

		$tab = $this->renderRoute($tabUrl);

		$this->assertTrue($this->hasCheckbox($tab, $toReplace) and $this->hasCheckbox($tab, $toReturn), 'témoin : l\'onglet ne coche pas les échéances arrivées');

		// La baisse vient d'une résiliation notée au jour de la première échéance.
		$this->setClock($dueDates[0].' 12:00:00');
		$this->cancelSubscription($eSubscription, $this->getDeliveryDate($this->nth($cDistribution, 4)));
		$this->setClock($dueDates[2].' 12:00:00');

		$subscription = $this->renderRoute(SubscriptionUi::url($eProducer['producer'], $eSubscription));

		$this->assertExceeding($subscription, 'la fiche de la souscription chez le producteur');

		// Le chèque à remplacer attend toujours d'être encaissé, celui à rendre ne demande plus rien à l'adhérent.
		$groups = $this->dueGroups($subscription);

		$this->assertEquals([TRUE, TRUE], [
			str_contains(implode(' ', $groups['Chèques reçus'] ?? []), $this->flatten($this->toReplace())),
			str_contains(implode(' ', $groups['Réglé'] ?? []), $this->flatten($this->toReturn()))
		], 'un chèque qui dépasse son échéance n\'est pas sous son état');

		$tab = $this->renderRoute($tabUrl);

		$this->assertExceeding($tab, 'l\'onglet Règlements');
		$this->assertFalse($this->hasCheckbox($tab, $toReplace) or $this->hasCheckbox($tab, $toReturn), 'l\'onglet coche une échéance dont le chèque dépasse le montant');

		$dateReplace = $this->renderRoute(SubscriptionPaymentUi::urlDate($eProducer['producer'], $eProducer, $dueDates[1]));
		$dateReturn = $this->renderRoute(SubscriptionPaymentUi::urlDate($eProducer['producer'], $eProducer, $dueDates[2]));

		$this->assertTrue(str_contains($dateReplace, $this->toReplace()), 'la page de l\'échéance ne dit pas le chèque à remplacer');
		$this->assertTrue(str_contains($dateReturn, $this->toReturn()), 'la page de l\'échéance ne dit pas le chèque à rendre');
		$this->assertTrue(str_contains($dateReturn, 'amap/subscriptionPayment:doUnreceiveCheck'), 'la page de l\'échéance ne permet pas de noter le chèque rendu');

		// Le chèque à remplacer se coche et garde son interrupteur, celui à rendre n'a que sa roue.
		$this->assertEquals([TRUE, FALSE], [$this->hasCheckbox($dateReplace, $toReplace), $this->hasCheckbox($dateReturn, $toReturn)], 'le chèque à rendre se coche sur la page de son échéance, ou celui à remplacer ne s\'y coche plus');
		$this->assertEquals([TRUE, FALSE], [str_contains($dateReplace, 'field-switch-sm'), str_contains($dateReturn, 'field-switch-sm')], 'le chèque à rendre a un interrupteur, ou celui à remplacer n\'en a plus');

		$this->assertTrue(str_contains($this->pointageAt($eProducer, $dueDates[2]), s("Chèques à rendre")), 'le pointage ne dit pas le chèque à rendre');
		$this->assertFalse(str_contains($this->pointageAt($eProducer, $dueDates[1]), s("Chèques à rendre")), 'le pointage d\'un chèque à remplacer le dit à rendre');

		$this->connect($this->userEmployee);

		$this->assertExceeding($this->renderRoute(SubscriptionUi::urlSubscription($eProducer['amap'], $eSubscription)), 'l\'espace de l\'adhérent');

	}

	public function testTheConfirmationSaysWhatStaysInTheWallet(): void {

		if(($scene = $this->exceedingScene('Romane', 1, account: TRUE)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, $eProducer] = $scene;

		$date = $this->renderRoute(SubscriptionPaymentUi::urlDate($eProducer['producer'], $eProducer, $dueDates[2]));

		// Une échéance de 150 € sous un chèque de 200 €.
		foreach([
			s("Noter l'échéance de {amount} réglée aujourd'hui par le chèque de {check} ? Les {gap} en trop restent dans la cagnotte de l'adhérent.", ['amount' => \util\TextUi::money(150), 'check' => \util\TextUi::money(self::CHECK), 'gap' => \util\TextUi::money(50)]),
			s("Noter l'échéance de {amount} réglée aujourd'hui sans le chèque reçu ? Le chèque de {check} reste à rendre à l'adhérent.", ['amount' => \util\TextUi::money(150), 'check' => \util\TextUi::money(self::CHECK)])
		] as $question) {
			$this->assertTrue(str_contains($date, $question), 'la page de l\'échéance ne demande pas « '.$question.' »');
		}

		$this->pay($eSubscription, $dueDates[2], $this->method(\payment\MethodLib::CHECK));

		$this->assertTrue(str_contains(
			$this->renderRoute(SubscriptionPaymentUi::urlDate($eProducer['producer'], $eProducer, $dueDates[2])),
			s("Chèque de {value}", \util\TextUi::money(self::CHECK))
		), 'l\'échéance réglée ne dit plus au producteur le chèque qui valait plus qu\'elle');

		$this->connect($this->userEmployee);

		$this->assertTrue(str_contains(
			$this->renderRoute(SubscriptionUi::urlSubscription($eProducer['amap'], $eSubscription)),
			s("par un chèque de {value}", \util\TextUi::money(self::CHECK))
		), 'l\'échéance réglée ne dit plus à l\'adhérent le chèque qui valait plus qu\'elle');

	}

	public function testThePanelOfADateLeavesTheCheckToReturnOut(): void {

		if(($scene = $this->exceedingScene('Solène', 1)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, $eProducer] = $scene;

		$input = ['producer' => $eProducer['id'], 'dueAt' => $dueDates[2]];

		$data = $this->viewData('amap/subscriptionPayment:payCollection', $input);

		$this->assertEquals([$this->payment($eSubscription, $dueDates[2])['id']], $data->c->getIds(), 'témoin : le panneau de la date ne prend pas l\'échéance de 150 €');

		$html = new SubscriptionPaymentUi()->payCollection($data->date, $data->withYear, $data->c, $data->cMethod, $data->eMethodDefault, $data->amount, $data->paidAt)->body;

		$this->assertTrue(str_contains($html, s("Un des chèques reçus vaut {amount} de plus que son échéance. Si vous le déposez, cette somme reste dans la cagnotte de l'adhérent.", ['amount' => \util\TextUi::money(50)])), 'le panneau de la date ne dit pas les 50 € de trop');

		// À 36 € le panier, les onze paniers valent moins que les deux premières échéances : la troisième tombe à zéro, et la
		// date n'a plus rien à noter réglé.
		$this->tuneAmount($eSubscription, 36.0);

		$this->assertEquals([0.0, self::CHECK], $this->amounts($eSubscription, $dueDates[2]), 'témoin : l\'échéance ne tombe pas à zéro');
		$this->assertEquals(\NotExistsAction::class, $this->executePage('amap/subscriptionPayment:payCollection', $input, 'GET')[0], 'le panneau de la date prend le chèque à rendre');

	}

	public function testACancellationDropsThePaymentsWithoutCheck(): void {

		if(($scene = $this->exceedingScene('Isaure', 0, received: FALSE)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, , $cDistribution] = $scene;

		$this->cancelSubscription($eSubscription, $this->getDeliveryDate($this->nth($cDistribution, 4)));

		$this->assertTrue($this->payment($eSubscription, $dueDates[2])->empty(), 'la résiliation garde une échéance d\'après la borne dont aucun chèque n\'est reçu');

	}

	public function testARiseGivesBackTheAmountOfTheCheck(): void {

		if(($scene = $this->exceedingScene('Jules', 1)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates] = $scene;

		$this->tuneAmount($eSubscription, 55.0);

		$this->assertEquals([self::CHECK, self::CHECK], $this->amounts($eSubscription, $dueDates[2]), 'le dû remonté laisse le chèque à remplacer');

	}

	public function testAReceivedCheckIsPaidByCheckByDefault(): void {

		if(($scene = $this->exceedingScene('Karine', 1, methodDefault: \payment\MethodLib::CASH)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates] = $scene;

		// L'interrupteur ne poste aucun moyen.
		$this->pay($eSubscription, $dueDates[1], NULL);

		$method = SubscriptionPaymentLib::getById($this->payment($eSubscription, $dueDates[1])['id'], ['wallet' => ['payment' => ['method']]])['wallet']['payment']['method']['id'];

		$this->assertEquals($this->method(\payment\MethodLib::CHECK), $method, 'une échéance dont le chèque est reçu se note réglée au moyen par défaut du contrat');

	}

	public function testACheckKeptAfterAnotherMethodReadsOnEveryScreen(): void {

		if(($scene = $this->exceedingScene('Ursule', 0, account: TRUE)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, $eProducer, $cDistribution] = $scene;

		$id = $this->payment($eSubscription, $dueDates[2])['id'];

		$this->assertEquals([], $this->screensToReturn($eSubscription, $eProducer, $dueDates[2]), 'un chèque du bon montant se lit à rendre avant tout règlement');

		$this->pay($eSubscription, $dueDates[2], $this->methodCash());

		$this->assertEquals(['fiche', 'onglet', 'page de l\'échéance', 'pointage', 'espace', 'règlements'], $this->screensToReturn($eSubscription, $eProducer, $dueDates[2]), 'le chèque resté chez le producteur ne se lit pas partout');

		$date = $this->renderRoute(SubscriptionPaymentUi::urlDate($eProducer['producer'], $eProducer, $dueDates[2]));

		$this->assertTrue($this->hasUnreceive($date, $id), 'la page de l\'échéance réglée ne propose pas « Chèque rendu »');
		// Son compte a rattaché Ursule à la fiche cliente que le producteur lui tenait déjà, à un autre nom.
		$eCustomerProducer = SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection())['customerProducer'];

		$this->assertDiffer('Ursule', $eCustomerProducer['firstName'], 'le décor ne sépare pas le nom dans l\'AMAP du nom chez le producteur');
		$this->assertTrue(str_contains($date, $this->confirmReturn($eCustomerProducer['firstName'])), '« Chèque rendu » ne demande pas de confirmer le chèque d\'une échéance réglée');

		// Le contrat fini, l'échéance réglée quitte l'onglet de l'adhérent, sauf si son chèque est encore à rendre.
		$this->setClock(new \DateTimeImmutable($this->getDeliveryDate($this->nth($cDistribution, 11)))->modify('+1 month')->format('Y-m-d').' 12:00:00');

		$this->assertTrue(in_array('règlements', $this->screensToReturn($eSubscription, $eProducer, $dueDates[2]), TRUE), 'le contrat fini, l\'adhérent ne lit plus le chèque que le producteur lui doit');

		$action = $this->executePageAction('amap/subscriptionPayment:doUnreceiveCheck', ['id' => $id]);

		$this->assertEquals('SubscriptionPayment::checkReturned', ($action instanceof \ReloadAction) ? new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($action) : NULL, 'le chèque d\'une échéance réglée autrement ne se note pas rendu, ou se dit de nouveau à remettre');

		$eSubscriptionPayment = SubscriptionPaymentLib::getById($id, ['paidAt', 'checkReceivedAt', 'amount']);

		$this->assertEquals(NULL, $eSubscriptionPayment['checkReceivedAt'], 'le chèque rendu est encore noté reçu');
		$this->assertTrue($eSubscriptionPayment['paidAt'] !== NULL, 'rendre le chèque annule le règlement en espèces');
		$this->assertEquals(200.0, $eSubscriptionPayment['amount'], 'rendre le chèque change le montant réglé');

		$this->assertEquals([], $this->screensToReturn($eSubscription, $eProducer, $dueDates[2]), 'le chèque rendu se lit encore à rendre');
		$this->assertFalse($this->hasUnreceive($this->renderRoute(SubscriptionPaymentUi::urlDate($eProducer['producer'], $eProducer, $dueDates[2])), $id), 'le chèque rendu se rend une seconde fois');

		$this->assertEquals([\FailAction::class, 'amap\SubscriptionPayment::unreceiveCheck'], $this->executePage('amap/subscriptionPayment:doUnreceiveCheck', ['id' => $id]), 'un chèque déjà rendu se rend une seconde fois');

	}

	public function testAnExceedingCheckKeptComesBackWithItsPayment(): void {

		if(($scene = $this->exceedingScene('Violaine', 1, account: TRUE)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, $eProducer] = $scene;

		$id = $this->payment($eSubscription, $dueDates[2])['id'];
		$amounts = $this->amounts($eSubscription, $dueDates[2]);

		$this->pay($eSubscription, $dueDates[2], $this->methodCash());

		$this->assertEquals(['fiche', 'onglet', 'page de l\'échéance', 'pointage', 'espace', 'règlements'], $this->screensToReturn($eSubscription, $eProducer, $dueDates[2]), 'le chèque de 200 € d\'une échéance de 150 € réglée en espèces ne se lit pas partout à rendre');

		// L'onglet replie les échéances réglées de la date : celle dont le chèque reste à rendre se lit sans déplier.
		$group = $this->dateGroup($eProducer, $dueDates[2]);

		$this->assertEquals([$id], array_map(fn(SubscriptionPayment $eSubscriptionPayment) => $eSubscriptionPayment['id'], $group['rows']), 'le chèque à rendre est replié sous « Réglées »');
		$this->assertEquals([], $group['fold'], 'l\'échéance dont le chèque reste à rendre se lit aussi sous le pli');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doUnpay', ['id' => $id]), 'le règlement ne s\'annule pas');

		$this->assertTrue(SubscriptionPaymentLib::getById($id, ['checkReceivedAt'])['checkReceivedAt'] !== NULL, 'annuler le règlement rend le chèque');
		$this->assertEquals($amounts, $this->amounts($eSubscription, $dueDates[2]), 'annuler le règlement ne redonne pas l\'échéance et le chèque d\'avant');
		$this->assertEquals([], $this->screensToReturn($eSubscription, $eProducer, $dueDates[2]), 'un chèque à déposer se lit à rendre après l\'annulation du règlement');

	}

	public function testAPaymentThatKeepsNoCheckClaimsNothing(): void {

		if(($scene = $this->exceedingScene('Wilfried', 1, account: TRUE)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, $eProducer] = $scene;

		// Réglée par son chèque : il est déposé, il n'y a rien à rendre.
		$this->pay($eSubscription, $dueDates[2], $this->method(\payment\MethodLib::CHECK));

		$id = $this->payment($eSubscription, $dueDates[2])['id'];

		$this->assertEquals([], $this->screensToReturn($eSubscription, $eProducer, $dueDates[2]), 'un chèque déposé se lit à rendre');
		$this->assertFalse($this->hasUnreceive($this->renderRoute(SubscriptionPaymentUi::urlDate($eProducer['producer'], $eProducer, $dueDates[2])), $id), 'un chèque déposé se propose à rendre');

		// Réglée en espèces avant que la note écrive la cagnotte : la ligne manque, et avec elle le moyen. Aucun geste ne
		// produit plus cet état, `build()` n'a donc rien à vérifier.
		$this->pay($eSubscription, $dueDates[1], $this->methodCash());

		$idUnknown = $this->payment($eSubscription, $dueDates[1])['id'];
		SubscriptionPayment::model()->whereId($idUnknown)->update(['wallet' => new \payment\Wallet()]);

		$this->assertEquals([], $this->screensToReturn($eSubscription, $eProducer, $dueDates[1]), 'un règlement au moyen inconnu demande de rendre un chèque');

		foreach([$id, $idUnknown] as $refused) {
			$this->assertEquals([\FailAction::class, 'amap\SubscriptionPayment::unreceiveCheck'], $this->executePage('amap/subscriptionPayment:doUnreceiveCheck', ['id' => $refused]), 'un chèque que rien ne dit chez le producteur se note rendu');
		}

	}

	public function testReturningACheckAsksOnlyWhenItIsToGiveBack(): void {

		if(($scene = $this->exceedingScene('Xavière', 1)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, $eProducer] = $scene;

		$right = $this->renderRoute(SubscriptionPaymentUi::urlDate($eProducer['producer'], $eProducer, $dueDates[1]));

		$this->assertTrue($this->hasUnreceive($right, $this->payment($eSubscription, $dueDates[1])['id']), 'un chèque reçu du bon montant ne se note plus non reçu');
		$this->assertFalse(str_contains($right, $this->confirmReturn('Xavière')), 'un chèque du bon montant demande une confirmation');

		$exceeding = $this->renderRoute(SubscriptionPaymentUi::urlDate($eProducer['producer'], $eProducer, $dueDates[2]));

		$this->assertTrue(str_contains($exceeding, $this->confirmReturn('Xavière')), 'un chèque qui vaut plus que l\'échéance se note rendu sans confirmation');

		// Le chèque du bon montant reste à rendre dès que l'échéance se règle autrement.
		$this->assertTrue(str_contains($right, s("Noter l'échéance de {amount} réglée aujourd'hui sans le chèque reçu ? Le chèque de {check} reste à rendre à l'adhérent.", ['amount' => \util\TextUi::money(200), 'check' => \util\TextUi::money(self::CHECK)])), 'régler en espèces ne dit pas le chèque du bon montant qui reste à rendre');

	}

	public function testThePanelOfADateSaysTheChecksOfEachMethod(): void {

		if(($scene = $this->exceedingScene('Yolande', 1)) === NULL) {
			return;
		}

		[, $dueDates, $eProducer] = $scene;

		// 200 € au bon montant le premier jour, 200 € pour 150 € le second : le chèque reste à rendre les deux fois.
		foreach([$dueDates[1], $dueDates[2]] as $dueAt) {

			$data = $this->viewData('amap/subscriptionPayment:payCollection', ['producer' => $eProducer['id'], 'dueAt' => $dueAt]);
			$body = new SubscriptionPaymentUi()->payCollection($data->date, $data->withYear, $data->c, $data->cMethod, $data->eMethodDefault, $data->amount, $data->paidAt)->body;

			$this->assertTrue(str_contains($body, p("Le chèque de {amount} déjà reçu reste à rendre à l'adhérent.", "Les {value} chèques déjà reçus, de {amount} en tout, restent à rendre à leurs adhérents.", 1, ['amount' => \util\TextUi::money(self::CHECK)])), 'le panneau du '.$dueAt.' ne dit pas le chèque qu\'un autre moyen laisse à rendre');

			// L'écran choisit la phrase au moyen coché : seul le chèque porte la marque.
			$this->assertEquals([$this->method(\payment\MethodLib::CHECK)], $this->methodsMarked($body), 'la marque du chèque ne tient pas à son seul moyen');

		}

	}

	public function testTheSwitchAsksWhenTheContractNoLongerTakesChecks(): void {

		if(($scene = $this->exceedingScene('Zélie', 1)) === NULL) {
			return;
		}

		[$eSubscription, $dueDates, $eProducer] = $scene;

		$url = SubscriptionPaymentUi::urlDate($eProducer['producer'], $eProducer, $dueDates[1]);
		$id = $this->payment($eSubscription, $dueDates[1])['id'];

		$this->assertEquals('', $this->confirmSwitch($this->renderRoute($url), $id), 'l\'interrupteur note au chèque reçu, du bon montant, en demandant une confirmation');

		// Le panneau « Le règlement » retire un moyen d'un contrat signé : le chèque déjà reçu ne sert plus à régler.
		$this->tune(new Contract(['id' => $eSubscription['contract']['id']]), ['paymentMethods' => [$this->methodCash()], 'paymentMethodDefault' => new \payment\Method()]);

		$this->assertEquals(
			s("Noter l'échéance de {amount} réglée aujourd'hui sans le chèque reçu ? Le chèque de {check} reste à rendre à l'adhérent.", ['amount' => \util\TextUi::money(200), 'check' => \util\TextUi::money(self::CHECK)]),
			$this->confirmSwitch($this->renderRoute($url), $id),
			'l\'interrupteur règle à un autre moyen que le chèque reçu sans dire qu\'il reste à rendre'
		);

	}

	/**
	 * La souscription d'un adhérent, 600 € en 3 échéances de 200 €, la première réglée en espèces, les
	 * chèques des deux autres reçus sauf `$received` à faux, puis `$canceled` distributions annulées par
	 * le bureau à 50 € l'une. L'adhérent a un compte sous `$account`. `NULL` quand le décor manque.
	 *
	 * @return ?array{Subscription, string[], Producer, \Collection}
	 */
	private function exceedingScene(string $firstName, int $canceled, bool $received = TRUE, string $methodDefault = \payment\MethodLib::CHECK, bool $account = FALSE): ?array {

		if(
			$this->assertFixtures() === FALSE or
			$this->assertDecorPresent($this->method(\payment\MethodLib::CHECK) !== NULL, 'le chèque actif de la structure productrice') === FALSE
		) {
			return NULL;
		}

		$this->connect(self::USER);

		[$eStructureAmap, $eContract, $eProduct, $ePoint, $cDistribution] = $this->scene(12, 50.0);

		$dueDates = array_map(fn(int $position) => $this->getDeliveryDate($this->nth($cDistribution, $position)), [0, 4, 8]);

		// Sans `build()` : le décor veut un état du contrat, que `ContractPaymentScheduleTest` éprouve
		// par la marche du règlement.
		$this->tune($eContract, [
			'paymentMode' => Contract::SCHEDULE,
			'paymentDates' => $dueDates,
			'paymentMethods' => [$this->methodCash(), $this->method(\payment\MethodLib::CHECK)],
			'paymentMethodDefault' => new \payment\Method(['id' => $this->method($methodDefault)])
		]);

		$this->connect($this->userProducer);

		$eCustomer = $account
			? $this->customer($eStructureAmap, $firstName, $this->getUser($this->userEmployee), 'zzcheque-arret@example.org')
			: $this->customer($eStructureAmap, $firstName);

		$eSubscription = $this->engage($eStructureAmap, $eContract, $eCustomer, $eProduct, $ePoint, $cDistribution);

		$this->setClock($dueDates[0].' 12:00:00');

		$this->pay($eSubscription, $dueDates[0], $this->methodCash());

		if($received) {
			foreach([$dueDates[1], $dueDates[2]] as $dueAt) {
				$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doReceiveCheck', ['id' => $this->payment($eSubscription, $dueAt)['id']]), 'témoin : le chèque du '.$dueAt.' n\'est pas reçu');
			}
		}

		if($canceled > 0) {

			$this->connect(self::USER);

			$ids = array_map(fn(int $position) => $this->nth($cDistribution, $position)['id'], range(12 - $canceled, 11));

			$this->assertEquals(\ReloadAction::class, $this->executePage('amap/distribution:doCancelCollection', ['ids' => $ids])[0], 'témoin : les distributions ne sont pas annulées');

			$this->connect($this->userProducer);

		}

		return [$eSubscription, $dueDates, $this->producer($eContract), $cDistribution];

	}

	/** L'interrupteur « Réglée » du producteur, au moyen posté, ou au moyen par défaut sans moyen. */
	private function pay(Subscription $eSubscription, string $dueAt, ?int $method): void {

		$post = ['id' => $this->payment($eSubscription, $dueAt)['id']];

		if($method !== NULL) {
			$post['method'] = $method;
		}

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/subscriptionPayment:doPay', $post), 'l\'échéance du '.$dueAt.' ne se note pas réglée');

	}

	/** Le prix de la part et le repartage qu'il déclenche, sans `build()` : le formulaire ne pose que le prix du produit. */
	private function tuneAmount(Subscription $eSubscription, float $unitPrice): void {

		$eSubscription['unitPrice'] = $unitPrice;
		Subscription::model()->select(['unitPrice'])->update($eSubscription);

		SubscriptionPaymentLib::recalculateBySubscriptions(new \Collection([$eSubscription]));

	}

	/** Ce que le panneau « Résilier » du producteur annonce pour cette dernière distribution prise. */
	private function panelCanceled(Subscription $eSubscription, string $endAt): ?array {

		$action = $this->executePageAction('amap/subscription:cancel', ['id' => $eSubscription['id'], 'origin' => Subscription::PRODUCER, 'endAt' => $endAt], 'GET');

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		// Le corps se rend avec ou sans date choisie.
		$html = new SubscriptionUi()->cancel($data->e, $data->cDistribution)->body;
		$canceled = $data->e['canceled'];

		$this->assertEquals($canceled !== NULL, str_contains($html, '<dt>'.s("Distributions").'</dt>'), 'le panneau ne dit pas les chiffres de la date choisie, ou en dit sans date');

		if($canceled !== NULL) {

			$this->assertEquals(($canceled['owed'] !== NULL and $canceled['overpaid'] === 0.0), str_contains($html, s("Reste à régler")), 'le panneau ne dit pas le reste à régler, ou en dit un sous un trop-versé');

			foreach(SubscriptionPaymentUi::getExceedingFacts($canceled['cSubscriptionPaymentExceeding']) as [$label, $value]) {
				$this->assertTrue(str_contains($html, $label) and str_contains($html, $value), 'le panneau ne dit pas « '.$label.' '.$value.' »');
			}

		}

		return $canceled;

	}

	/** Le chèque de la deuxième échéance à remplacer par un de 50 €, celui de la troisième à rendre. */
	private function assertChecks(string $html, array $dueDates, string $name): void {

		$check = \util\TextUi::money(self::CHECK);

		$this->assertTrue(str_contains($html, s("Chèque de {check} à remplacer par un chèque de {amount}", ['check' => $check, 'amount' => \util\TextUi::money(50)])), $name.' ne dit pas le chèque à remplacer');
		$this->assertTrue(str_contains($html, $this->toReturn()), $name.' ne dit pas le chèque à rendre');

		foreach([$dueDates[1], $dueDates[2]] as $dueAt) {
			$this->assertTrue(str_contains($html, \util\DateUi::numeric($dueAt, \util\DateUi::DATE)), $name.' ne dit pas l\'échéance du '.$dueAt);
		}

	}

	private function toReplace(): string {
		return s("Chèque de {value} à remplacer", \util\TextUi::money(self::CHECK));
	}

	private function toReturn(): string {
		return s("Chèque de {value} à rendre", \util\TextUi::money(self::CHECK));
	}

	/** Les écrans qui disent le chèque à rendre, du producteur puis de l'adhérent, qui a son compte. */
	private function screensToReturn(Subscription $eSubscription, Producer $eProducer, string $dueAt): array {

		$this->forgetSeed();

		$html = [
			'fiche' => $this->renderRoute(SubscriptionUi::url($eProducer['producer'], $eSubscription)),
			'onglet' => $this->renderRoute(SubscriptionPaymentUi::url($eProducer['producer'], $eProducer, 'scheduled')),
			'page de l\'échéance' => $this->renderRoute(SubscriptionPaymentUi::urlDate($eProducer['producer'], $eProducer, $dueAt)),
			'pointage' => $this->pointageAt($eProducer, $dueAt)
		];

		$this->connect($this->userEmployee);

		$html['espace'] = $this->renderRoute(SubscriptionUi::urlSubscription($eProducer['amap'], $eSubscription));
		$html['règlements'] = $this->renderRoute(HomeUi::urlSpace($eProducer['amap'], 'payment'));

		$this->connect($this->userProducer);

		return array_keys(array_filter($html, fn(string $screen) => str_contains($screen, $this->toReturn())));

	}

	/** Le lien qui note le chèque rendu ou non reçu, pour cette échéance. */
	private function hasUnreceive(string $html, int $id): bool {
		return (preg_match('/<a data-ajax="[^"]*:doUnreceiveCheck" post-id="'.$id.'"/', $html) === 1);
	}

	/** Ce que l'interrupteur de cette échéance demande avant de la noter réglée, vide sans confirmation, `NULL` sans interrupteur. */
	private function confirmSwitch(string $html, int $id): ?string {

		preg_match_all('/<[^>]*post-id="'.$id.'"[^>]*>/', $html, $matches);

		foreach($matches[0] as $tag) {

			if(str_contains($tag, 'field-switch') and str_contains($tag, ':doPay"')) {
				return (preg_match('/data-confirm="([^"]*)"/', $tag, $confirm) === 1) ? html_entity_decode($confirm[1], ENT_QUOTES) : '';
			}

		}

		return NULL;

	}

	private function confirmReturn(string $firstName): string {
		return 'data-confirm="'.strstr(s("Noter le chèque de {check} rendu à {customer} ?", ['check' => \util\TextUi::money(self::CHECK), 'customer' => '|']), '|', TRUE).$firstName.' ';
	}

	/** Le groupe de cette date dans l'onglet « Sur échéancier ». */
	private function dateGroup(Producer $eProducer, string $dueAt): array {

		$this->forgetSeed();

		WalletLib::fillByProducer($eProducer);

		foreach(SubscriptionPaymentLib::getModesByProducer($eProducer, FALSE)['scheduled']['groups'] as $group) {
			if($group['date'] === $dueAt) {
				return $group;
			}
		}

		return ['rows' => [], 'fold' => []];

	}

	/** Les moyens du panneau qui portent la marque du chèque. */
	private function methodsMarked(string $html): array {

		preg_match_all('/<input[^>]*name="method"[^>]*>/', $html, $inputs);

		$methods = [];

		foreach($inputs[0] as $input) {
			if(str_contains($input, 'data-check="check"') and preg_match('/value="(\d+)"/', $input, $match) === 1) {
				$methods[] = (int)$match[1];
			}
		}

		return $methods;

	}

	private function assertExceeding(string $html, string $name): void {

		$this->assertTrue(str_contains($html, $this->toReplace()), $name.' ne dit pas le chèque à remplacer');
		$this->assertTrue(str_contains($html, $this->toReturn()), $name.' ne dit pas le chèque à rendre');

	}

	/** La case de sélection de l'échéance, telle que la barre de l'écran la poste. */
	private function hasCheckbox(string $html, int $id): bool {
		return (preg_match('/<input[^>]*name="batch\[\]"[^>]*value="'.$id.'"/', $html) === 1);
	}

	/** Le pointage imprimé d'une échéance, par la route que `PdfLib::build()` signe. */
	private function pointageAt(Producer $eProducer, string $date): string {

		$url = \Lime::signRemote('selling', '/amap/subscriptionPayment:getPdf?id='.$eProducer['id'].'&date='.$date);

		$get = [];
		parse_str(parse_url($url, PHP_URL_QUERY), $get);

		$requestUri = $_SERVER['REQUEST_URI'] ?? NULL;
		$_SERVER['REQUEST_URI'] = $url;

		try {
			$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($this->executePageAction('amap/subscriptionPayment:getPdf', $get, 'GET'));
		} finally {
			$_SERVER['REQUEST_URI'] = $requestUri;
		}

		return new PdfUi()->getPointage($data->eProducer, $data->date, $data->withYear, $data->cSubscriptionPaymentPaid, $data->cSubscriptionPaymentDue, $data->figures, $data->today);

	}

	/** La résiliation que le producteur poste, à cette date de fin. */
	private function cancelSubscription(Subscription $eSubscription, string $endAt): void {

		SubscriptionLib::cancel(SubscriptionLib::getById($eSubscription['id'], Subscription::getSelection()), [
			'endAt' => $endAt,
			'canceledReason' => 'zzTest chèque reçu',
			'canceledBy' => Subscription::PRODUCER,
			'notify' => '0'
		]);

	}

	/** Le moyen de la structure productrice, `NULL` s'il n'est pas actif. */
	private function method(string $fqn): ?int {

		$eMethod = $this->inStructure($this->getStructure($this->structureFirst), fn() => \payment\MethodLib::getByFqn($this->getStructure($this->structureFirst), $fqn));

		return ($eMethod->notEmpty() and $eMethod['status'] === \payment\Method::ACTIVE) ? $eMethod['id'] : NULL;

	}

	/** L'échéance de la souscription à cette date, vide si elle n'en a pas. */
	private function payment(Subscription $eSubscription, string $dueAt): SubscriptionPayment {

		return SubscriptionPayment::model()
			->select(['id', 'amount', 'amountCalled'])
			->whereSubscription($eSubscription)
			->whereDueAt($dueAt)
			->get();

	}

	/** Le montant de l'échéance à cette date, puis celui de son chèque. */
	private function amounts(Subscription $eSubscription, string $dueAt): array {

		$eSubscriptionPayment = $this->payment($eSubscription, $dueAt);

		return $eSubscriptionPayment->empty() ? [] : [round($eSubscriptionPayment['amount'], 2), round($eSubscriptionPayment['amountCalled'], 2)];

	}

	/** La fiche de l'adhérent chez le producteur, une ligne du producteur, qui la lit. */
	private function customerProducer(Subscription $eSubscription): \selling\Customer {

		$customer = Subscription::model()->select(['customerProducer'])->whereId($eSubscription)->get()['customerProducer']['id'];

		return $this->inStructure($this->structureProducerOf($eSubscription), fn() => \selling\CustomerLib::getById($customer));

	}

	private function balance(Subscription $eSubscription): float {

		$eCustomer = $this->customerProducer($eSubscription);

		return round(\selling\Customer::model()->select('wallet')->whereId($eCustomer)->get()['wallet'], 2);

	}

	/** Ce que l'onglet Règlements du producteur a à rendre à l'adhérent. */
	private function amountToReturn(Producer $eProducer, Subscription $eSubscription): float {

		WalletLib::fillByProducer($eProducer);

		return SubscriptionPaymentLib::getCustomersByProducer($eProducer, FALSE)[$this->customerProducer($eSubscription)['id']]['toReturn'];

	}

	private function envelope(Subscription $eSubscription): float {

		$eCustomer = $this->customerProducer($eSubscription);

		return WalletLib::getEnvelopesByCustomers(new \Collection([$eCustomer['id'] => $eCustomer]))[$eCustomer['id']];

	}

}
?>
