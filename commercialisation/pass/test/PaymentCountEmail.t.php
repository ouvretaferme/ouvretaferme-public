<?php
namespace pass;

/**
 * L'e-mail d'un nombre de livraisons réglé en une fois (`PaymentLib::emailDue()`) : son échéance nait quand le producteur
 * marque la première livraison. Marquée avant 8 h, l'e-mail part le jour même ; marquée après, le lendemain à 8 h, avec
 * la même phrase (`PHRASE`). Un seul e-mail part, et aucun quand le client a réglé, quand le producteur a déjà relancé,
 * quand la livraison est remise à livrer, quand l'abonnement est résilié ou marqué « Ne sera pas payé », quand un débit de
 * carte est en cours, ou quand le client n'a pas d'adresse. Réglé en partie, l'abonnement garde son e-mail, qui dit ce qui
 * reste.
 *
 * Les autres échéances n'ont que leur jour : `PaymentOnce` pour une offre à dates, et ici un nombre de livraisons réglé en
 * plusieurs fois. Son texte selon la façon de régler est dans `testTexts()`. Un paiement qui attend au TPE est dans
 * `CancelTerminal`.
 *
 * Ce qui a déjà été demandé au client se lit dans l'historique de la vente (`pass-payment-requested`), propre à chaque
 * abonnement.
 *
 * Lancement : dev/test package=pass file=PaymentCountEmail
 */
class PaymentCountEmailTest extends PassFixtureTest {

	const COUNT = [
		'name' => 'Carnet du stand',
		'type' => Offer::COUNT,
		'deliveries' => 6,
		'price' => 30.0,
	];

	// Ce que dit l'e-mail de l'échéance, le jour même comme le lendemain
	const PHRASE = 'Vous avez reçu la première livraison de votre abonnement Carnet du stand.';

	const ADDED_AT = '2026-03-02 10:00:00';

	// L'e-mail de l'échéance et la relance, par leur première phrase
	const DUE = 'échéance';
	const REMINDER = 'relance';

	public function setUp(): void {

		parent::setUp();

		// L'événement de la migration du lot, sur une base de tests qui ne l'a pas encore jouée
		$script = require LIME_DIRECTORY.'/commercialisation/pass/migration/2026-12-28-abonnement-reglement-demande.php';

		if($script->check() === FALSE) {
			$script->run();
		}

		$this->setClock(self::ADDED_AT);

	}

	/** Marquée à 7 h le jeudi 5 mars, l'e-mail part à 8 h, et le lendemain n'en envoie pas un second. */
	public function testMarkedBeforeEmail(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 07:00:00');

		$this->assertEquals([[self::DUE], [], []], $this->passDays($ePass, ['2026-03-05', '2026-03-06', '2026-03-07']));

	}

	/** Marquée à 9 h, l'e-mail part le lendemain, une seule fois même si la passe se rejoue. */
	public function testMarkedAfterEmail(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 09:00:00');

		$this->assertEquals([[self::DUE]], $this->passDays($ePass, ['2026-03-06']));

		$this->setClock('2026-03-06 08:05:00');
		$this->assertEquals([], $this->getKinds($this->runEmails($ePass, fn() => PaymentLib::emailDue())), 'la passe rejouée');

		$this->assertEquals([[]], $this->passDays($ePass, ['2026-03-07']), 'le surlendemain');

	}

	/** Marquée la veille à 18 h. */
	public function testMarkedInTheEvening(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-04 18:00:00');

		$this->assertEquals([[self::DUE], []], $this->passDays($ePass, ['2026-03-05', '2026-03-06']));

	}

	/** La passe du lendemain manquée, le surlendemain n'envoie rien. */
	public function testTwoDaysLater(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 09:00:00');

		$this->assertEquals([[]], $this->passDays($ePass, ['2026-03-07']));

	}

	/** L'objet et le texte entier, le jour même puis, pour un autre client, le lendemain. */
	public function testContent(): void {

		foreach([
			'le jour même' => ['2026-03-05 07:00:00', '2026-03-05 08:00:00', new \selling\Customer()],
			'le lendemain' => ['2026-03-05 09:00:00', '2026-03-06 08:00:00', $this->getCustomerOther()],
		] as $case => [$markedAt, $passAt, $eCustomer]) {

			$ePass = $this->subscribeCount($eCustomer);
			$this->mark($ePass, $markedAt);

			$this->setClock($passAt);
			$this->assertContent($this->runEmails($ePass, fn() => PaymentLib::emailDue())->first(), $case);

		}

	}

	private function assertContent(\mail\Email $eEmail, string $case): void {

		$this->assertTrue(str_ends_with($eEmail['subject'], '] Règlement de votre abonnement Carnet du stand'), $case.' : '.$eEmail['subject']);
		$this->assertEquals(
			"Bonjour,\n\n".
			self::PHRASE." Vous pouvez maintenant régler cet abonnement de ".\util\TextUi::money(30.0).", directement avec ".$this->eStructure['name'].".\n\n".
			"Il vous reste 5 livraisons sur 6.\n\n".
			"Cordialement,\n".$this->eStructure['name'],
			$this->readEmail($eEmail),
			$case
		);

	}

	/** Réglé en entier avant la passe. */
	public function testPaid(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 09:00:00');
		$this->pay($ePass, 30.0);

		$this->assertEquals([[30.0, TRUE]], $this->readPayments($ePass), 'décor : réglé');
		$this->assertEquals([[]], $this->passDays($ePass, ['2026-03-06']));

	}

	/** Réglé en partie, l'e-mail dit ce qui reste. */
	public function testPaidInPart(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 09:00:00');
		$this->pay($ePass, 10.0);

		$this->setClock('2026-03-06 08:00:00');
		$cEmail = $this->runEmails($ePass, fn() => PaymentLib::emailDue());

		$this->assertEquals([self::DUE], $this->getKinds($cEmail));
		$this->assertTrue(str_contains($this->readEmail($cEmail->first()), self::PHRASE.' Vous pouvez maintenant régler les '.\util\TextUi::money(20.0).' restants, directement avec '));

	}

	/**
	 * Le texte entier de chaque façon de régler, avec ou sans une part déjà réglée, et celui d'une seule livraison, qui n'est
	 * pas « la première » et n'en laisse aucune.
	 */
	public function testTexts(): void {

		$ePass = $this->subscribeCount();
		$ePassSingle = $this->subscribe($this->createOffer(['deliveries' => 1] + self::COUNT), ['startAt' => NULL], $this->getCustomerOther());

		$this->mark($ePass, '2026-03-05 07:00:00');
		$this->mark($ePassSingle, '2026-03-05 07:00:00');

		$structure = $this->eStructure['name'];
		$total = \util\TextUi::money(30.0);
		$rest = \util\TextUi::money(12.0);
		$account = new \editor\ReadorFormatterUi()->getFromXml($this->getAccount(), ['isEmail' => TRUE]);
		$transfer = "\n\nVirement bancaire\nIBAN FR76 1111 2222\n";

		$direct = 'Vous pouvez maintenant régler cet abonnement de '.$total.', directement avec '.$structure.'.';
		$directRest = 'Vous pouvez maintenant régler les '.$rest.' restants, directement avec '.$structure.'.';
		$transferred = 'Vous pouvez maintenant régler cet abonnement de '.$total.' par virement bancaire.';
		$transferredRest = 'Vous pouvez maintenant régler les '.$rest.' restants par virement bancaire.';

		foreach([
			'aucun moyen choisi' => [NULL, FALSE, 30.0, $direct],
			'avec le producteur' => [Offer::DIRECT, FALSE, 30.0, $direct],
			'carte choisie et non débitée' => [\payment\MethodLib::ONLINE_CARD, FALSE, 30.0, $direct],
			'virement' => [\payment\MethodLib::TRANSFER, TRUE, 30.0, $transferred.$transfer],
			'virement sans coordonnées' => [\payment\MethodLib::TRANSFER, FALSE, 30.0, $transferred],
			'aucun moyen choisi, une part réglée' => [NULL, FALSE, 12.0, $directRest],
			'avec le producteur, une part réglée' => [Offer::DIRECT, FALSE, 12.0, $directRest],
			'virement, une part réglée' => [\payment\MethodLib::TRANSFER, TRUE, 12.0, $transferredRest.$transfer],
		] as $case => [$way, $hasAccount, $missing, $settle]) {

			foreach([
				[$ePass, self::PHRASE, "\n\nIl vous reste 5 livraisons sur 6."],
				[$ePassSingle, 'Vous avez reçu la livraison de votre abonnement Carnet du stand.', ''],
			] as [$e, $received, $left]) {

				[$title, $text, $html] = $this->getMail($e, $way, $hasAccount, $missing);

				$this->assertEquals('Règlement de votre abonnement Carnet du stand', $title, $case);
				$this->assertEquals(
					"Bonjour,\n\n".$received.' '.$settle.$left."\n\nCordialement,\n".$structure,
					trim(html_entity_decode($text, ENT_QUOTES)),
					$case
				);
				$this->assertEquals($hasAccount, str_contains($html, \main\MailStructureUi::getPanel('Virement bancaire', $account)), $case.', l\'encadré des coordonnées');

			}

		}

	}

	/**
	 * Un nom d'offre et un nom de structure avec du HTML : échappés dans le HTML, tels quels dans la version texte et dans
	 * l'objet.
	 */
	public function testNamesEscaped(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 07:00:00');

		foreach([NULL, \payment\MethodLib::TRANSFER] as $way) {

			[$title, $text, $html] = $this->getMail($ePass, $way, FALSE, 30.0, 'Carnet <b>A</b> & "B"', 'Jardin <i>C</i> & "D"');

			$this->assertEquals('Règlement de votre abonnement Carnet <b>A</b> & "B"', $title);

			$this->assertTrue(str_contains($text, 'de votre abonnement Carnet <b>A</b> & "B".'), $text);
			$this->assertTrue(str_contains($text, "Cordialement,\nJardin <i>C</i> & \"D\""), $text);

			$this->assertEquals([FALSE, FALSE], [str_contains($html, '<b>A'), str_contains($html, '<i>C')], 'aucune balise saisie');
			$this->assertTrue(str_contains($html, 'de votre abonnement '.encode('Carnet <b>A</b> & "B"').'.'), 'le nom de l\'offre');
			$this->assertTrue(str_contains($html, encode('Jardin <i>C</i> & "D"')), 'le nom de la structure');

		}

	}

	/** Le producteur relance le lendemain avant 8 h : le client n'a que la relance. */
	public function testReminded(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 09:00:00');

		$this->remind($ePass, '2026-03-06 07:30:00');

		$this->assertEquals([[]], $this->passDays($ePass, ['2026-03-06']));

	}

	/** Relancé, puis la livraison remise à livrer et marquée de nouveau : la relance effacée avec l'échéance compte encore. */
	public function testRemindedThenMarkedAgain(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 09:00:00');

		$this->remind($ePass, '2026-03-06 07:30:00');
		$this->undo($ePass, '2026-03-06 07:40:00');
		$this->mark($ePass, '2026-03-06 09:00:00');

		$this->assertEquals([NULL, '2026-03-06'], array_values($this->getPayment($ePass)->extracts(['remindedAt', 'dueAt'])), 'décor : l\'échéance neuve ne porte plus la relance');
		$this->assertEquals([[]], $this->passDays($ePass, ['2026-03-07']));

	}

	/** Une relance envoyée pendant que la passe prépare son e-mail : il ne part pas. */
	public function testRemindedMeanwhile(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 09:00:00');

		$this->setClock('2026-03-06 08:00:00');

		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
		PaymentLib::fill($ePassRead);

		$ePaymentRead = $ePassRead['cPayment']->first();
		$ePaymentRead['cardDebited'] = NULL;

		$this->remind($ePass, '2026-03-06 08:00:00');

		$this->assertEquals([], $this->getKinds($this->runEmails($ePass, fn() => new \ReflectionMethod(PaymentLib::class, 'emailPayment')->invoke(NULL, $ePassRead, $ePaymentRead))));
		$this->assertEquals(NULL, $this->getPayment($ePass)['emailedAt'], 'rien n\'est réservé');

	}

	/** Facturé, c'est la facture qui se relance : relancée, l'e-mail ne part pas ; pas encore, il part. */
	public function testInvoiceReminded(): void {

		$ePass = $this->subscribeCount();
		$ePassNotReminded = $this->subscribeCount($this->getCustomerOther());

		foreach([$ePass, $ePassNotReminded] as $e) {
			self::createInvoices($e['sale']);
			$this->mark($e, '2026-03-05 09:00:00');
		}

		$this->remindInvoice($ePass, '2026-03-05');

		$this->assertEquals([[]], $this->passDays($ePass, ['2026-03-06']), 'relancée');

		// La passe a servi les deux clients, mais l'e-mail du second, dont l'adresse n'est pas écoutée, ne s'enregistre pas
		$this->assertEquals([NULL, '2026-03-06 08:00:00'], [$this->getPayment($ePass)['emailedAt'], $this->getPayment($ePassNotReminded)['emailedAt']], 'seul celui qui n\'est pas relancé est réservé');

	}

	/** La facture relancée avant la première livraison, marquée le matin : l'e-mail de 8 h ne part pas non plus. */
	public function testInvoiceRemindedSameDay(): void {

		$ePass = $this->subscribeCount();

		self::createInvoices($ePass['sale']);
		$this->remindInvoice($ePass, '2026-03-04');
		$this->mark($ePass, '2026-03-05 07:00:00');

		$this->assertEquals([[], []], $this->passDays($ePass, ['2026-03-05', '2026-03-06']));

	}

	/** Relancé à 7 h 30, remis à livrer et marqué de nouveau avant 8 h : l'échéance neuve tombe le jour de la passe. */
	public function testRemindedThenMarkedAgainSameMorning(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 09:00:00');

		$this->remind($ePass, '2026-03-06 07:30:00');
		$this->undo($ePass, '2026-03-06 07:40:00');
		$this->mark($ePass, '2026-03-06 07:45:00');

		$this->assertEquals([[], []], $this->passDays($ePass, ['2026-03-06', '2026-03-07']));

	}

	/** Un lien de paiement valide et déjà envoyé, sur la vente puis sur la facture, demande la même somme : pas d'e-mail. */
	public function testLinkSent(): void {

		foreach(['la vente', 'la facture'] as $case) {

			$this->setClock(self::ADDED_AT);
			$ePass = $this->subscribeCount();

			if($case === 'la facture') {
				self::createInvoices($ePass['sale']);
			}

			$this->mark($ePass, '2026-03-05 09:00:00');
			$this->createLink($ePass);

			$this->assertEquals([[], []], $this->passDays($ePass, ['2026-03-06', '2026-03-07']), 'le lien de '.$case);

		}

	}

	/** Un lien valide jusqu'au jour de la passe se règle encore ce jour-là : l'e-mail ne part pas. */
	public function testLinkLastDay(): void {

		$ePass = $this->subscribeCount();

		$this->mark($ePass, '2026-03-05 09:00:00');
		$this->createLink($ePass, ['validUntil' => '2026-03-06']);

		$this->assertEquals([[]], $this->passDays($ePass, ['2026-03-06']));

	}

	/** Un lien éteint, expiré, passé de date ou jamais envoyé ne retient rien. */
	public function testLinkOver(): void {

		foreach([
			'éteint' => ['status' => \payment\Link::INACTIVE],
			'expiré' => ['status' => \payment\Link::EXPIRED],
			'passé de date, pas encore éteint' => ['validUntil' => '2026-03-05'],
			'jamais envoyé' => ['sentToClientAt' => NULL],
		] as $case => $input) {

			$this->setClock(self::ADDED_AT);
			$ePass = $this->subscribeCount();

			$this->mark($ePass, '2026-03-05 09:00:00');
			$this->createLink($ePass, $input);

			$this->assertEquals([[self::DUE]], $this->passDays($ePass, ['2026-03-06']), $case);

		}

	}

	/** Une seule livraison : l'abonnement est terminé dès qu'elle est marquée, et l'e-mail du lendemain part quand même. */
	public function testSingleDelivery(): void {

		$ePass = $this->subscribe($this->createOffer(['deliveries' => 1] + self::COUNT), ['startAt' => NULL]);
		$this->mark($ePass, '2026-03-05 09:00:00');

		$this->assertEquals(Pass::CLOSED, PassLib::getById($ePass['id'])['status'], 'décor : terminé');

		$this->setClock('2026-03-06 08:00:00');
		$cEmail = $this->runEmails($ePass, fn() => PaymentLib::emailDue());

		$this->assertEquals(1, $cEmail->count());
		$this->assertTrue(str_contains($this->readEmail($cEmail->first()), 'Vous avez reçu la livraison de votre abonnement Carnet du stand.'));

	}

	/** Deux livraisons, toutes deux faites avant la passe : la première reste la première, et il n'en reste aucune à dire. */
	public function testAllDelivered(): void {

		$ePass = $this->subscribe($this->createOffer(['deliveries' => 2] + self::COUNT), ['startAt' => NULL]);
		$this->mark($ePass, '2026-03-05 09:00:00');

		$this->assertTrue($this->runOpen(fn() => DeliveryLib::done($this->getDeliveries($ePass)->last())), 'décor : la seconde faite');

		$this->setClock('2026-03-06 08:00:00');
		$cEmail = $this->runEmails($ePass, fn() => PaymentLib::emailDue());

		$this->assertEquals([self::DUE], $this->getKinds($cEmail));
		$this->assertFalse(str_contains($this->readEmail($cEmail->first()), 'Il vous reste'));

	}

	/**
	 * L'événement absent de la base, sa migration pas encore jouée : l'e-mail ne part pas, le journal le dit, et l'abonné
	 * suivant reçoit le sien.
	 */
	public function testEventMissing(): void {

		$ePass = $this->subscribeCount();
		$ePassDates = $this->subscribe($this->createOffer(['type' => Offer::DATES, 'frequency' => Offer::W1, 'weekday' => 4, 'price' => 30.0]), ['startAt' => '2026-03-05'], $this->getCustomerOther());

		$this->mark($ePass, '2026-03-05 07:00:00');
		$this->assertEquals('2026-03-05', $this->getPayment($ePassDates)['dueAt'], 'décor : l\'abonné suivant règle le même jour');

		$this->removeEvent();

		$this->setClock('2026-03-05 08:00:00');
		$warnings = [];

		set_error_handler(function(int $code, string $message) use(&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		}, E_USER_WARNING);

		try {
			$sent = $this->runOpen(fn() => PaymentLib::emailDue());
		} finally {
			restore_error_handler();
		}

		$this->assertEquals([1, NULL, '2026-03-05 08:00:00'], [$sent, $this->getPayment($ePass)['emailedAt'], $this->getPayment($ePassDates)['emailedAt']], 'l\'abonné suivant est servi');
		$this->assertEquals(1, count(array_filter($warnings, fn(string $message) => str_contains($message, 'Missing event \'pass-payment-requested\''))), implode("\n", $warnings));

	}

	/**
	 * L'événement retiré après la lecture de la passe : la ligne de l'historique ne s'écrit pas, et l'e-mail ne part pas sans
	 * elle. Attrape une ligne écrite une fois l'envoi validé.
	 */
	public function testEventMissingMeanwhile(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 07:00:00');

		$this->setClock('2026-03-05 08:00:00');

		$ePassRead = PassLib::getById($ePass['id'], Pass::getSelection());
		PaymentLib::fill($ePassRead);

		$ePaymentRead = $ePassRead['cPayment']->first();
		$ePaymentRead['cardDebited'] = NULL;

		$this->removeEvent();

		$error = NULL;
		$cEmail = $this->runEmails($ePass, function() use($ePassRead, $ePaymentRead, &$error): void {
			$error = $this->getError(fn() => new \ReflectionMethod(PaymentLib::class, 'emailPayment')->invoke(NULL, $ePassRead, $ePaymentRead));
		});

		$this->assertTrue(str_contains((string)$error, 'pass-payment-requested'), (string)$error);
		$this->assertEquals([[], NULL], [$this->getKinds($cEmail), $this->getPayment($ePass)['emailedAt']]);

	}

	/** Sans l'événement, la relance échoue : ni date, ni ligne, ni e-mail. */
	public function testEventMissingReminder(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 07:00:00');

		$this->removeEvent();
		$this->setClock('2026-03-06 09:00:00');

		$count = fn() => \selling\History::model()->whereSale($ePass['sale'])->count();
		$before = $count();
		$error = NULL;
		$cEmail = $this->runEmails($ePass, function() use($ePass, &$error): void {
			$error = $this->getError(fn() => $this->postRemind($ePass));
		});

		$this->assertTrue(str_contains((string)$error, 'pass-payment-requested'), (string)$error);
		$this->assertEquals([[], NULL, $before], [$this->getKinds($cEmail), $this->getPayment($ePass)['remindedAt'], $count()]);

	}

	/**
	 * L'envoi arrêté une fois la ligne et l'e-mail écrits, avant la fin de la transaction : ni l'un ni l'autre ne reste, et la
	 * date non plus. Attrape une ligne écrite hors de la transaction de l'envoi.
	 */
	public function testStoppedWhileSending(): void {

		foreach([
			'emailedAt' => ['2026-03-05 08:00:00', fn(Pass $ePass) => PaymentLib::emailDue()],
			'remindedAt' => ['2026-03-06 09:00:00', fn(Pass $ePass) => $this->postRemind($ePass)],
		] as $property => [$at, $send]) {

			$this->setClock(self::ADDED_AT);

			$ePass = $this->subscribeCount();
			$this->mark($ePass, '2026-03-05 07:00:00');
			$this->setClock($at);

			$written = NULL;
			$cEmail = $this->runEmails($ePass, function() use($ePass, $property, $send, &$written): void {
				$written = $this->runStopped(fn() => $send($ePass), fn() => [$this->countClaims($ePass), $this->getPayment($ePass)[$property] !== NULL]);
			});

			$this->assertEquals([1, TRUE], $written, 'décor : la ligne et la date écrites à l\'arrêt, '.$property);
			$this->assertEquals([[], 0, NULL], [$this->getKinds($cEmail), $this->countClaims($ePass), $this->getPayment($ePass)[$property]], $property);

		}

	}

	/** L'historique de la vente garde l'e-mail puis la relance, et rien pour un abonnement à dates ou en plusieurs fois. */
	public function testHistory(): void {

		$ePass = $this->subscribeCount();
		$ePassDates = $this->subscribe($this->createOffer(['type' => Offer::DATES, 'frequency' => Offer::W1, 'weekday' => 4, 'price' => 30.0]), ['startAt' => '2026-03-05'], $this->getCustomerOther());

		$this->mark($ePass, '2026-03-05 07:00:00');
		$this->passDays($ePass, ['2026-03-05']);

		$this->assertEquals('2026-03-05 08:00:00', $this->getPayment($ePassDates)['emailedAt'], 'décor : l\'abonnement à dates a son e-mail');
		$this->assertEquals([1, 0], [$this->countClaims($ePass), $this->countClaims($ePassDates)], 'l\'e-mail');

		$this->remind($ePass, '2026-03-06 09:00:00');
		$this->runListened($this->getCustomerOther()['email'], fn() => $this->runOpen(fn() => $this->runPage('pass/payment', 'doRemind', 'POST', ['id' => (string)$this->getPayment($ePassDates)['id']])));

		$this->assertEquals('2026-03-06', $this->getPayment($ePassDates)['remindedAt'], 'décor : l\'abonnement à dates relancé');
		$this->assertEquals([2, 0], [$this->countClaims($ePass), $this->countClaims($ePassDates)], 'la relance');

		\selling\ConfigurationLib::updateProperty($this->eStructure, 'invoiceSecondReminderDays', 15);
		$this->remindSecond($ePass, '2026-03-21 09:00:00');

		$this->assertEquals(3, $this->countClaims($ePass), 'la seconde relance');

	}

	/** L'offre renommée entre l'e-mail et le nouveau marquage : pas de second e-mail. */
	public function testOfferRenamed(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 07:00:00');

		$this->assertEquals([[self::DUE]], $this->passDays($ePass, ['2026-03-05']), 'décor : l\'e-mail de 8 h');

		$this->undo($ePass, '2026-03-05 09:00:00');
		Offer::model()->update($ePass['offer'], ['name' => 'Carnet renommé']);
		$this->mark($ePass, '2026-03-05 10:00:00');

		$this->assertEquals([[]], $this->passDays($ePass, ['2026-03-06']));

	}

	/** Deux carnets du même nom : la relance du premier, après la souscription du second, ne retient pas l'e-mail du second. */
	public function testSameNameReminded(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-03 09:00:00');
		$this->assertEquals([[self::DUE]], $this->passDays($ePass, ['2026-03-04']), 'décor : l\'e-mail du premier');

		$this->setClock('2026-03-04 10:00:00');
		$ePassNext = $this->subscribeCount();

		$this->remind($ePass, '2026-03-05 07:00:00');
		$this->mark($ePassNext, '2026-03-05 09:00:00');

		$this->assertEquals([[self::DUE]], $this->passDays($ePassNext, ['2026-03-06']));

	}

	/** La même offre renouvelée dès le premier abonnement terminé, avant son e-mail : le second garde le sien. */
	public function testRenewed(): void {

		$eOffer = $this->createOffer(['deliveries' => 1] + self::COUNT);

		$ePass = $this->subscribe($eOffer, ['startAt' => NULL]);
		$this->mark($ePass, '2026-03-03 09:00:00');

		$this->setClock('2026-03-03 11:00:00');
		$ePassNext = $this->subscribe($eOffer, ['startAt' => NULL]);

		$this->setClock('2026-03-04 08:00:00');
		$this->assertEquals(1, $this->runEmails($ePass, fn() => PaymentLib::emailDue())->count(), 'décor : l\'e-mail du premier');

		$this->mark($ePassNext, '2026-03-04 09:00:00');

		$this->setClock('2026-03-05 08:00:00');
		$this->assertEquals(1, $this->runEmails($ePassNext, fn() => PaymentLib::emailDue())->count(), 'l\'e-mail du second');

	}

	/** Marquée par erreur puis remise à livrer. */
	public function testUndone(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 09:00:00');
		$this->undo($ePass, '2026-03-05 10:00:00');

		$this->assertEquals([[]], $this->passDays($ePass, ['2026-03-06']));

	}

	/** L'e-mail de 8 h parti, la livraison remise à livrer et marquée de nouveau le jour même : pas de second e-mail. */
	public function testMarkedAgainAfterEmail(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 07:00:00');

		$this->assertEquals([[self::DUE]], $this->passDays($ePass, ['2026-03-05']), 'décor : l\'e-mail de 8 h');

		$this->undo($ePass, '2026-03-05 09:00:00');
		$this->mark($ePass, '2026-03-05 10:00:00');

		$this->assertEquals(NULL, $this->getPayment($ePass)['emailedAt'], 'décor : l\'échéance neuve ne porte plus l\'e-mail');
		$this->assertEquals([[], []], $this->passDays($ePass, ['2026-03-06', '2026-03-07']));

	}

	/** L'e-mail de 8 h parti, la livraison remise à livrer et marquée de nouveau le lendemain avant 8 h : pas de second e-mail. */
	public function testMarkedAgainNextMorning(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 07:00:00');

		$this->assertEquals([[self::DUE]], $this->passDays($ePass, ['2026-03-05']), 'décor : l\'e-mail de 8 h');

		$this->undo($ePass, '2026-03-05 09:00:00');
		$this->mark($ePass, '2026-03-06 07:00:00');

		$this->assertEquals([NULL, '2026-03-06'], array_values($this->getPayment($ePass)->extracts(['emailedAt', 'dueAt'])), 'décor : l\'échéance neuve tombe le jour de la passe');
		$this->assertEquals([[], []], $this->passDays($ePass, ['2026-03-06', '2026-03-07']));

	}

	/** Le client a reçu l'e-mail d'un carnet précédent du même nom : le suivant garde le sien. */
	public function testNextPass(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 07:00:00');

		$this->assertEquals([[self::DUE]], $this->passDays($ePass, ['2026-03-05']), 'décor : l\'e-mail du premier carnet');

		$this->setClock('2026-03-05 10:00:00');
		$ePassNext = $this->subscribeCount();
		$this->mark($ePassNext, '2026-03-05 11:00:00');

		$this->assertEquals([[self::DUE]], $this->passDays($ePassNext, ['2026-03-06']));

	}

	/** L'e-mail qu'un autre abonné de la même offre a reçu ne retient pas celui-ci. */
	public function testOtherCustomer(): void {

		$eOffer = $this->createOffer(self::COUNT);
		$ePassOther = $this->subscribe($eOffer, ['startAt' => NULL], $this->getCustomerOther());
		$ePass = $this->subscribe($eOffer, ['startAt' => NULL]);

		$this->mark($ePassOther, '2026-03-05 07:00:00');
		$this->assertEquals([[self::DUE]], $this->passDays($ePassOther, ['2026-03-05']), 'décor : l\'e-mail de l\'autre abonné');

		$this->mark($ePass, '2026-03-05 09:00:00');
		$this->assertEquals([[self::DUE]], $this->passDays($ePass, ['2026-03-06']));

	}

	/** Résilié après la livraison faite, il doit encore 5 €, et ne reçoit pas d'e-mail. */
	public function testCanceled(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 09:00:00');

		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => NULL, 'cancelEnd' => $this->getDeliveries($ePass)->first()['id']])), 'décor : résilié');
		$this->assertEquals([[5.0, FALSE]], $this->readPayments($ePass), 'témoin : 5 € restent à régler');

		$this->assertEquals([[]], $this->passDays($ePass, ['2026-03-06']));

	}

	/** Marqué « Ne sera pas payé ». */
	public function testNeverPaid(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 09:00:00');

		\payment\PaymentTransactionLib::updateNeverPaid(\selling\SaleLib::getById($ePass['sale']['id']));

		$this->assertTrue(PassLib::getById($ePass['id'], Pass::getSelection())->isNeverPaid(), 'décor : marqué « Ne sera pas payé »');
		$this->assertEquals([[]], $this->passDays($ePass, ['2026-03-06']));

	}

	/** Un débit de carte sans issue connue, que rien n'écrit aujourd'hui sur un abonnement réglé en une fois. */
	public function testCardAwaited(): void {

		$ePass = $this->subscribeCount();
		$this->mark($ePass, '2026-03-05 09:00:00');

		foreach([Payment::PROCESSING, Payment::UNKNOWN] as $card) {

			// Sans build() : seul le débit d'une carte écrit cet état, et il refuse un abonnement réglé en une fois
			$this->assertEquals(1, Payment::model()->update($this->getPayment($ePass), ['card' => $card]), 'décor : '.$card);
			$this->assertEquals([[]], $this->passDays($ePass, ['2026-03-06']), $card);

		}

		Payment::model()->update($this->getPayment($ePass), ['card' => NULL]);
		$this->assertEquals([[self::DUE]], $this->passDays($ePass, ['2026-03-06']), 'témoin : sans débit, il part');

	}

	/** Un client sans adresse : rien ne part et rien n'est réservé. */
	public function testNoEmail(): void {

		$eCustomer = new \selling\Customer([
			'structure' => $this->eStructure,
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'firstName' => 'Perrine',
			'lastName' => 'Sans adresse du décor',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		\selling\CustomerLib::create($eCustomer);

		$ePass = $this->subscribeCount(\selling\CustomerLib::getById($eCustomer['id']));
		$this->mark($ePass, '2026-03-05 09:00:00');

		$this->setClock('2026-03-06 08:00:00');

		$this->assertEquals([0, NULL], [$this->runOpen(fn() => PaymentLib::emailDue()), $this->getPayment($ePass)['emailedAt']]);

	}

	/** Réglé en trois fois, le même nombre de livraisons ajouté après 8 h ne reçoit rien le lendemain. */
	public function testInstalments(): void {

		$ePass = $this->subscribe($this->createOffer(['payments' => 3] + self::COUNT), ['startAt' => NULL, 'payments' => 3]);

		$this->assertEquals('2026-03-02', $this->getPayment($ePass)['dueAt'], 'décor : la 1re échéance le jour de l\'ajout');
		$this->assertEquals([[]], $this->passDays($ePass, ['2026-03-03']));

	}

	// Une offre par abonnement, toutes du même nom
	private function subscribeCount(\selling\Customer $eCustomer = new \selling\Customer()): Pass {
		return $this->subscribe($this->createOffer(self::COUNT), ['startAt' => NULL], $eCustomer);
	}

	private function removeEvent(): void {
		$this->assertEquals(1, \selling\Event::model()->whereFqn('pass-payment-requested')->update(['fqn' => 'pass-payment-requested-absent']), 'décor : l\'événement absent');
	}

	// Ce que `$run` lève, NULL quand il va au bout
	private function getError(\Closure $run): ?string {

		try {
			$run();
		} catch(\Throwable $exception) {
			return $exception->getMessage();
		}

		return NULL;

	}

	/**
	 * Joue `$run` et l'arrête à la remise de l'e-mail, déjà enregistré : `runListened()` refuse l'appel au fournisseur, et
	 * l'avertissement que `\mail\SendLib` en donne devient une exception.
	 *
	 * @return ?array Ce que `$read` lit à cet instant, NULL quand rien n'a été arrêté
	 */
	private function runStopped(\Closure $run, \Closure $read): ?array {

		$written = NULL;

		set_error_handler(function(int $code, string $message) use($read, &$written): bool {

			if(str_contains($message, 'mail error with mail')) {
				$written = $read();
				throw new \Exception('Stopped by the test');
			}

			return str_contains($message, 'Stopped by the test');

		});

		try {
			$this->getError($run);
		} finally {
			restore_error_handler();
		}

		return $written;

	}

	// L'e-mail de l'échéance tel que la passe l'écrit, sous un autre moyen de règlement, un autre reste dû ou d'autres noms
	private function getMail(Pass $ePass, ?string $way, bool $hasAccount, float $missing, ?string $offer = NULL, ?string $structure = NULL): array {

		$ePass = PassLib::getById($ePass['id'], Pass::getSelection());

		PaymentLib::fill($ePass);
		PaymentLib::fillDue($ePass);

		$this->assertEquals(NULL, $ePass['paymentWay'], 'décor : ajouté par le producteur, aucun moyen choisi');

		$ePass['paymentWay'] = $way;
		$ePass['transferAccount'] = $hasAccount ? $this->getAccount() : NULL;

		if($offer !== NULL) {
			$ePass['offer']['name'] = $offer;
			$ePass['structure'] = (clone $ePass['structure'])->merge(['name' => $structure]);
		}

		$ePayment = $ePass['cPayment']->first();
		$ePayment['missing'] = $missing;

		return MailUi::getDueMail($ePass, $ePayment);

	}

	private function getAccount(): string {
		return new \editor\XmlLib()->fromHtml('<p>IBAN FR76 1111 2222</p>');
	}

	// Sans build() : la relance d'une facture joint son PDF, que ce test ne génère pas, et n'écrit que cette date
	private function remindInvoice(Pass $ePass, string $date): void {

		$eInvoice = \selling\SaleLib::getById($ePass['sale']['id'])['invoice'];

		$this->assertEquals(1, \selling\Invoice::model()->update($eInvoice, ['remindedAt' => $date]), 'décor : la facture relancée');

	}

	// Un lien envoyé au client, sur la facture de l'abonnement quand il en a une. Posé par le modèle : LinkLib::create() crée
	// le lien chez le prestataire
	private function createLink(Pass $ePass, array $input = []): void {

		$eSale = \selling\SaleLib::getById($ePass['sale']['id']);
		$eInvoice = $eSale['invoice'];

		$eLink = new \payment\Link($input + [
			'source' => $eInvoice->empty() ? \payment\Link::SALE : \payment\Link::INVOICE,
			'invoice' => $eInvoice,
			'sale' => $eInvoice->empty() ? $eSale : new \selling\Sale(),
			'partner' => \payment\Link::STRIPE,
			'customer' => $eSale['customer'],
			'structure' => $this->eStructure,
			'amountIncludingVat' => 30.0,
			'paymentLinkId' => 'plink_zzPaymentCountEmail_'.$eSale['id'],
			'validUntil' => '2026-03-30',
			'status' => \payment\Link::ACTIVE,
			'sentToClientAt' => '2026-03-05 09:30:00',
		]);

		\payment\Link::model()->insert($eLink);

	}

	private function countClaims(Pass $ePass): int {

		return \selling\History::model()
			->whereSale($ePass['sale'])
			->whereEvent(\selling\Event::model()->select('id')->whereFqn('pass-payment-requested')->get())
			->count();

	}

	// « Marquer livrée » la première livraison, par sa route
	private function mark(Pass $ePass, string $at): void {

		$this->postDelivery('doDone', $ePass, $at);
		$this->assertEquals(substr($at, 0, 10), $this->getPayment($ePass)['dueAt'], 'décor : l\'échéance nait au jour du geste');

	}

	// « Remettre à livrer », par sa route
	private function undo(Pass $ePass, string $at): void {

		$this->postDelivery('doUndo', $ePass, $at);
		$this->assertTrue(PaymentLib::getByPass($ePass)->empty(), 'décor : l\'échéance retirée');

	}

	private function postDelivery(string $action, Pass $ePass, string $at): void {

		$this->setClock($at);

		$result = $this->runOpen(fn() => $this->runPage('pass/delivery', $action, 'POST', ['id' => (string)$this->getDeliveries($ePass)->first()['id']]));

		$this->assertEquals([\ViewAction::class], $this->describeAction($result), 'décor : '.$action);

	}

	// La relance que la fiche propose, envoyée par sa route
	private function remind(Pass $ePass, string $at): void {

		$this->setClock($at);

		$cEmail = $this->runEmails($ePass, fn() => $this->postRemind($ePass));

		$this->assertEquals([self::REMINDER], $this->getKinds($cEmail), 'décor : la relance partie');

	}

	private function remindSecond(Pass $ePass, string $at): void {

		$this->setClock($at);

		$this->assertEquals(1, $this->runEmails($ePass, fn() => $this->postRemind($ePass))->count(), 'décor : la seconde relance partie');
		$this->assertEquals(substr($at, 0, 10), $this->getPayment($ePass)['secondRemindedAt'], 'décor : la seconde relance datée');

	}

	private function postRemind(Pass $ePass): void {
		$this->runPage('pass/payment', 'doRemind', 'POST', ['id' => (string)$this->getPayment($ePass)['id']]);
	}

	// Une somme encaissée, que la garde des échéances entières ne juge pas
	private function pay(Pass $ePass, float $amount): void {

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

	/**
	 * Les e-mails que le client de l'abonnement reçoit à la passe de 8 h de chacun de ces jours.
	 *
	 * @return list<list<string>>
	 */
	private function passDays(Pass $ePass, array $dates): array {

		return array_map(function(string $date) use($ePass): array {

			$this->setClock($date.' 08:00:00');

			return $this->getKinds($this->runEmails($ePass, fn() => PaymentLib::emailDue()));

		}, $dates);

	}

	// Les e-mails enregistrés pour le client de l'abonnement pendant `$run`, lus après le dernier de la table : le
	// destinataire n'y a pas d'index
	private function runEmails(Pass $ePass, \Closure $run): \Collection {

		$email = \selling\CustomerLib::getById($ePass['customer']['id'])['email'];

		$eEmailLast = \mail\Email::model()
			->select('id')
			->sort(['id' => SORT_DESC])
			->get();

		$this->runListened($email, fn() => $this->runOpen($run));

		return \mail\Email::model()
			->select(['id', 'subject', 'text'])
			->whereId('>', $eEmailLast->empty() ? 0 : $eEmailLast['id'])
			->whereTo($email)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	/**
	 * @return list<string>
	 */
	private function getKinds(\Collection $cEmail): array {

		return array_values($cEmail->makeArray(function(\mail\Email $eEmail): string {

			$text = $this->readEmail($eEmail);

			foreach([
				self::DUE => self::PHRASE,
				self::REMINDER => 'Votre abonnement Carnet du stand était à régler le ',
			] as $kind => $words) {
				if(str_contains($text, $words)) {
					return $kind;
				}
			}

			return $text;

		}));

	}

	private function readEmail(\mail\Email $eEmail): string {
		return trim(html_entity_decode($eEmail['text'], ENT_QUOTES));
	}

	private function getPayment(Pass $ePass): Payment {
		return PaymentLib::getByPass($ePass)->first();
	}

}
?>
