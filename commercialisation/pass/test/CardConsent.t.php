<?php
namespace pass;

require_once __DIR__.'/CardProviderFixture.php';

/**
 * L'enregistrement et le retrait de la carte d'un abonnement, par les routes du client (`page/card.p.php`) et par le
 * prestataire de test (`CardProviderFixture`) :
 * - seul le client connecté de l'abonnement ouvre la page et ses quatre gestes, ni un autre client ni le membre de la
 *   structure, l'abonnement se lisant depuis la vente de l'adresse ;
 * - une carte que le prestataire ne relit pas pour cet abonnement n'est pas posée ;
 * - la carte posée date l'accord et l'écrit dans l'historique de la vente ;
 * - changer de carte retire l'ancienne chez le prestataire avant de poser la nouvelle, et un retrait qui échoue refuse
 *   la nouvelle en laissant l'ancienne retirée ;
 * - retirer la carte la retire chez le prestataire, une seule fois même demandé deux fois, puis une autre carte peut se
 *   poser ;
 * - la carte s'enregistre et se retire par ce que la page de la carte porte, sans un champ de plus ;
 * - le producteur demande sa carte au client depuis la fiche : l'historique le dit, une demande par jour, aucune à un
 *   client sans compte ou sans adresse, ni sur un abonnement qui a déjà sa carte ; la fiche mène alors à l'invitation
 *   du client sans compte, sauf quand une invitation encore valable l'attend ;
 * - la demande part par e-mail, et fait régler d'abord un lien de paiement actif ;
 * - la commande et la page ne proposent la carte que si elle règlerait une échéance ;
 * - une structure dont la connexion ne débite pas une carte enregistrée, une offre réglée par la cagnotte ou un
 *   abonnement sans échéance à venir ferment l'enregistrement.
 *
 * Lancement : dev/test package=pass file=CardConsent
 */
class CardConsentTest extends PassFixtureTest {

	private \user\User $eUserOnline;

	// La table se lit à partir de son dernier e-mail : le destinataire n'y a pas d'index
	private \mail\Email $eEmailLast;

	public function setUp(): void {

		parent::setUp();

		CardProviderFixture::install();

		$this->eEmailLast = \mail\Email::model()
			->select('id')
			->sort(['id' => SORT_DESC])
			->get();

		$this->eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->getUser());

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserOnline);

		CardProviderFixture::uninstall();

		parent::tearDown();

	}

	public function testCustomer(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());

		$this->assertTrue($this->runCard($ePass, '/commande/{id}/carte', 'GET') instanceof \ViewAction, 'le client ouvre la page de la carte');

		$ePassOther = $this->subscribeBefore($this->getCustomerOther());

		$this->assertFalse($this->runCard($ePassOther, '/commande/{id}/carte', 'GET') instanceof \ViewAction, 'un autre utilisateur n\'ouvre pas la page');
		$this->assertFalse($this->runCard($ePassOther, '/commande/{id}/carte/:doSaveCard', 'POST', ['setupIntent' => 'seti_autre']) instanceof \ReloadAction);
		$this->assertEquals(NULL, $this->getPass($ePassOther)['cardExternalId'], 'ni n\'y pose une carte');
		$this->assertFalse($this->runCard($ePassOther, '/commande/{id}/carte/:doCreateSetup', 'POST') instanceof \JsonAction, 'ni n\'en ouvre l\'enregistrement');

		// Écrit sans build() : la carte du client de l'autre abonnement se pose par le formulaire du prestataire, que le test ne joue pas
		Pass::model()->update($ePassOther, ['cardExternalId' => 'seti_autre', 'cardConsentAt' => \Clock::datetime()]);

		$this->assertFalse($this->runCard($ePassOther, '/commande/{id}/carte/:doStopCard', 'POST') instanceof \ReloadAction);
		$this->assertEquals('seti_autre', $this->getPass($ePassOther)['cardExternalId'], 'ni ne retire la sienne');

		// Le membre de la structure qui gère l'abonnement n'est pas son client : il retire la carte depuis la fiche seulement
		\user\ConnectionLib::setOnline(\user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get());

		$this->assertFalse($this->runCard($ePassOther, '/commande/{id}/carte', 'GET') instanceof \ViewAction, 'le membre n\'ouvre pas la page du client');
		$this->assertFalse($this->runCard($ePassOther, '/commande/{id}/carte/:doCreateSetup', 'POST') instanceof \JsonAction);
		$this->assertFalse($this->runCard($ePassOther, '/commande/{id}/carte/:doSaveCard', 'POST', ['setupIntent' => 'seti_membre']) instanceof \ReloadAction);
		$this->assertFalse($this->runCard($ePassOther, '/commande/{id}/carte/:doStopCard', 'POST') instanceof \ReloadAction);
		$this->assertEquals('seti_autre', $this->getPass($ePassOther)['cardExternalId']);
		$this->assertEquals([], CardProviderFixture::$forgets);

	}

	public function testSave(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());

		CardProviderFixture::$setupRead = FALSE;

		$this->assertTrue($this->runCard($ePass, '/commande/{id}/carte/:doSaveCard', 'POST', ['setupIntent' => 'seti_1']) instanceof \FailAction);
		$this->assertEquals(NULL, $this->getPass($ePass)['cardExternalId'], 'une carte que le prestataire ne relit pas n\'est pas posée');

		CardProviderFixture::$setupRead = TRUE;

		$this->assertTrue($this->runCard($ePass, '/commande/{id}/carte/:doSaveCard', 'POST', ['setupIntent' => 'seti_1']) instanceof \ReloadAction);

		$ePassRead = $this->getPass($ePass);

		$this->assertEquals('seti_1', $ePassRead['cardExternalId']);
		$this->assertEquals(\Clock::datetime(), $ePassRead['cardConsentAt'], 'l\'accord est daté de l\'enregistrement');
		$this->assertEquals(1, $this->countHistory($ePass, 'pass-card-saved'));

		// Une autre carte remplace la première, retirée chez le prestataire avant
		$this->assertTrue($this->runCard($ePass, '/commande/{id}/carte/:doSaveCard', 'POST', ['setupIntent' => 'seti_2']) instanceof \ReloadAction);

		$this->assertEquals(['seti_1'], CardProviderFixture::$forgets);
		$this->assertEquals('seti_2', $this->getPass($ePass)['cardExternalId']);
		$this->assertEquals(NULL, $this->getPass($ePass)['cardStoppedAt']);
		$this->assertEquals(1, $this->countHistory($ePass, 'pass-card-removed'));

		// Un retrait qui échoue refuse la nouvelle carte et laisse l'ancienne retirée
		CardProviderFixture::$forgotten = FALSE;

		$this->assertTrue($this->runCard($ePass, '/commande/{id}/carte/:doSaveCard', 'POST', ['setupIntent' => 'seti_3']) instanceof \FailAction);

		$ePassRead = $this->getPass($ePass);

		$this->assertEquals('seti_2', $ePassRead['cardExternalId']);
		$this->assertDiffer(NULL, $ePassRead['cardStoppedAt'], 'l\'ancienne carte ne débite plus');
		$this->assertFalse($ePassRead->hasCard());

		// Tant que le retrait attend, aucune carte ne se pose ; la passe de nuit le reprend
		$this->assertFalse($this->runCard($ePass, '/commande/{id}/carte/:doSaveCard', 'POST', ['setupIntent' => 'seti_3']) instanceof \ReloadAction);
		$this->assertEquals('seti_2', $this->getPass($ePass)['cardExternalId']);

		CardProviderFixture::$forgotten = TRUE;

		$this->runOpen(fn() => PassLib::forgetCards());

		$this->assertEquals(NULL, $this->getPass($ePass)['cardExternalId']);
		$action = $this->runCard($ePass, '/commande/{id}/carte/:doSaveCard', 'POST', ['setupIntent' => 'seti_3']);
		$this->assertTrue($action instanceof \ReloadAction, get_class($action));
		$this->assertEquals('seti_3', $this->getPass($ePass)['cardExternalId']);

	}

	public function testStop(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());

		$this->runCard($ePass, '/commande/{id}/carte/:doSaveCard', 'POST', ['setupIntent' => 'seti_1']);

		$this->assertTrue($this->runCard($ePass, '/commande/{id}/carte/:doStopCard', 'POST') instanceof \ReloadAction);

		$ePassRead = $this->getPass($ePass);

		$this->assertEquals(['seti_1'], CardProviderFixture::$forgets, 'la carte est retirée chez le prestataire');
		$this->assertEquals(NULL, $ePassRead['cardExternalId']);
		$this->assertEquals(\Clock::datetime(), $ePassRead['cardConsentAt'], 'la date de l\'accord reste');

		$this->assertTrue($this->runCard($ePass, '/commande/{id}/carte/:doStopCard', 'POST') instanceof \ReloadAction, 'déjà retirée, le geste réussit');
		$this->assertEquals(['seti_1'], CardProviderFixture::$forgets, 'sans second retrait chez le prestataire');

		// Le producteur retire aussi la carte, depuis la fiche
		$this->runCard($ePass, '/commande/{id}/carte/:doSaveCard', 'POST', ['setupIntent' => 'seti_2']);

		// Par le membre de la structure qui la gère
		\user\ConnectionLib::setOnline(\user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get());

		$action = $this->runOpen(fn() => $this->runPage('pass/pass', 'doStopCard', 'POST', ['id' => (string)$ePass['id']]));

		$this->assertTrue($action instanceof \ReloadAction, get_class($action));
		$this->assertEquals(NULL, $this->getPass($ePass)['cardExternalId']);
		$this->assertEquals(2, $this->countHistory($ePass, 'pass-card-saved'), 'chaque carte posée est dans l\'historique');

	}

	/**
	 * Le formulaire est celui de Stripe, ou sans lui celui de `CardProviderUiFixture`. `stripeIntent.js` envoie ses champs
	 * nommés à `data-setup-url`, puis le seul `setupIntent` à `data-charge-url` : ni l'un ni l'autre ne porte la vente, que
	 * seule l'adresse nomme.
	 */
	public function testSaveFromRenderedForm(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());

		$form = $this->findRendered($this->openCard($ePass), 'form[data-payment-stripe-intent]');
		$input = [];

		foreach($form->querySelectorAll('[name]') as $field) {
			$input[$field->getAttribute('name')] = $field->getAttribute('value') ?? '';
		}

		$this->assertEquals([\JsonAction::class], $this->describeAction($this->postRendered($form->getAttribute('data-setup-url'), $input)), 'l\'enregistrement s\'ouvre');
		$this->assertEquals([\ReloadAction::class, 'Pass::cardSaved'], $this->describeAction($this->postRendered($form->getAttribute('data-charge-url'), ['setupIntent' => 'seti_1'])), 'la carte s\'enregistre');
		$this->assertEquals('seti_1', $this->getPass($ePass)['cardExternalId'], 'sur l\'abonnement de la commande');

	}

	// « Retirer la carte » n'envoie que son adresse : la page doit y trouver la commande
	public function testStopFromRenderedButton(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());

		$this->runOpen(fn() => PassLib::saveCard($ePass, 'seti_1'));

		$button = $this->findRendered($this->openCard($ePass), 'a[data-ajax$=":doStopCard"]');

		$this->assertEquals([\ReloadAction::class, 'Pass::cardStopped'], $this->describeAction($this->clickRendered($button)), 'le bouton répond que la carte est retirée');
		$this->assertEquals([NULL, ['seti_1']], [$this->getPass($ePass)['cardExternalId'], CardProviderFixture::$forgets], 'elle l\'est, chez le prestataire aussi');

	}

	public function testRequest(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());

		\user\ConnectionLib::setOnline(\user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get());

		$request = fn() => $this->runOpen(fn() => $this->runPage('pass/pass', 'doRequestCard', 'POST', ['id' => (string)$ePass['id']]));

		$action = $request();

		$this->assertTrue($action instanceof \ReloadAction, get_class($action));
		$this->assertEquals(1, $this->countHistory($ePass, 'pass-card-requested'), 'la demande est dans l\'historique');

		$this->assertFalse($request() instanceof \ReloadAction, 'une seule demande par jour');
		$this->assertEquals(1, $this->countHistory($ePass, 'pass-card-requested'));

		$this->setClock(date('Y-m-d H:i:s', strtotime(\Clock::datetime().' + 1 day')));

		$this->assertTrue($request() instanceof \ReloadAction, 'le lendemain, une nouvelle demande part');
		$this->assertEquals(2, $this->countHistory($ePass, 'pass-card-requested'));

		// Sans compte, la page de la carte refuserait le client : aucune demande ne part
		$eUserCustomer = \selling\Customer::model()->whereId($ePass['customer'])->getValue('user');
		\selling\Customer::model()->update($ePass['customer'], ['user' => NULL]);

		$this->setClock(date('Y-m-d H:i:s', strtotime(\Clock::datetime().' + 1 day')));

		$this->assertFalse($request() instanceof \ReloadAction, 'un client sans compte ne reçoit pas de demande');
		$this->assertEquals(2, $this->countHistory($ePass, 'pass-card-requested'));

		\selling\Customer::model()->update($ePass['customer'], ['user' => $eUserCustomer]);

		// Sans adresse, aucune demande ne part
		\selling\Customer::model()->update($ePass['customer'], ['email' => NULL, 'invoiceEmail' => NULL]);

		$this->setClock(date('Y-m-d H:i:s', strtotime(\Clock::datetime().' + 1 day')));

		$this->assertFalse($request() instanceof \ReloadAction, 'un client sans adresse ne reçoit pas de demande');
		$this->assertEquals(2, $this->countHistory($ePass, 'pass-card-requested'));

		// Un abonnement qui a sa carte ne la demande pas
		\user\ConnectionLib::setOnline($this->getUser());
		$this->runCard($ePass, '/commande/{id}/carte/:doSaveCard', 'POST', ['setupIntent' => 'seti_1']);

		\user\ConnectionLib::setOnline(\user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get());

		$this->assertFalse($request() instanceof \ReloadAction, 'une carte enregistrée ne se demande pas');

	}

	/**
	 * Ce que la carte réglera, dit au client avant qu'il l'enregistre : les échéances à venir. L'e-mail nomme celle que
	 * la carte ne prendra pas, passée sans être réglée, et qui retient les suivantes (`Payment::acceptCardDebit()`).
	 */
	public function testAnnounced(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());
		$cPayment = PaymentLib::getByPass($ePass);

		$html = $this->renderView('selling/order', '/commande/{id}', ['id' => (string)$ePass['sale']['id']])[1];

		$this->assertTrue(str_contains($html, s("Enregistrez votre carte pour régler vos échéances à venir le matin de leur date.")), 'la commande dit ce que la carte règle');
		$this->assertTrue(str_contains($html, s("Enregistrer ma carte")), 'et mène à sa page');

		$held = fn() => str_contains($this->getRequestText($ePass), 'L\'échéance du '.\util\DateUi::textual($cPayment->first()['dueAt']).' ne sera pas débitée sur votre carte.');

		$this->assertFalse($held(), 'à venir, la carte la prendra');

		$this->setClock(date('Y-m-d', strtotime($cPayment->first()['dueAt'].' + 1 day')).' 10:00:00');

		$this->assertTrue($held(), 'passée sans être réglée, l\'e-mail la nomme');
		$this->assertTrue(str_contains($this->getRequestText($ePass), 'régler les échéances à venir'), 'et n\'annonce que les suivantes');

	}

	// La carte ne se demande que pour une échéance qu'elle règlerait, et jamais pendant un débit à confirmer
	public function testRequestUseful(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());
		$cPayment = PaymentLib::getByPass($ePass);

		$read = function() use($ePass): Pass {
			$ePassRead = $this->getPass($ePass);
			PassLib::fillCard($ePassRead);
			return $ePassRead;
		};

		$accept = fn() => $this->runOpen(fn() => $read()->acceptRequestCard());

		$this->assertTrue($cPayment->count() > 1 and $accept(), 'témoin : des échéances à venir, la carte se demande');

		Payment::model()->update($cPayment->first(), ['emailedAt' => \Clock::date()]);

		$this->assertEquals([$cPayment->first()['id']], $read()['cPaymentHeld']->getIds(), 'une échéance à venir déjà réclamée par e-mail retient les suivantes');
		$this->assertTrue($accept(), 'que la carte règlera ensuite');

		Payment::model()->update($cPayment->first(), ['emailedAt' => NULL, 'card' => Payment::FAILED]);

		$this->assertEquals([$cPayment->first()['id']], $read()['cPaymentHeld']->getIds(), 'un débit refusé aussi');
		$this->assertTrue($accept(), 'et la carte se redemande');

		Payment::model()->update($cPayment->first(), ['card' => Payment::UNKNOWN]);

		$this->assertFalse($accept(), 'un débit à confirmer ne se fait pas régler autrement');

		foreach($cPayment as $ePayment) {
			Payment::model()->update($ePayment, ['card' => NULL, 'emailedAt' => \Clock::date()]);
		}

		$this->assertTrue($this->runOpen(fn() => $read()->acceptCard()), 'témoin : les échéances sont encore à venir');
		$this->assertFalse($accept(), 'toutes réclamées par e-mail, la carte n\'aurait rien à régler');

		$fw = new \FailWatch();

		try {
			$this->runOpen(fn() => PassLib::requestCard($ePass));
		} catch(\FailAction) {
		}

		$this->assertEquals(['Pass::cardRequested.refused'], array_column($fw->get(), 1), 'et la demande partie d\'une fiche ouverte avant est refusée');

	}

	// Un débit sans réponse du prestataire ferme la demande tant que son échéance reste à régler, et pas au-delà
	public function testRequestUnknownPaid(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());
		$ePayment = PaymentLib::getByPass($ePass)->first();

		Payment::model()->update($ePayment, ['card' => Payment::UNKNOWN]);

		$accept = function() use($ePass): bool {
			$ePassRead = $this->getPass($ePass);
			PassLib::fillCard($ePassRead);
			return $this->runOpen(fn() => $ePassRead->acceptRequestCard());
		};

		$this->assertFalse($accept(), 'témoin : à régler, elle ferme la demande');

		$this->settle($ePass, $ePayment['amount']);

		$this->assertEquals(Payment::UNKNOWN, PaymentLib::getByPass($ePass)->first()['card'], 'décor : le débit reste sans réponse');
		$this->assertTrue($accept(), 'réglée autrement, la carte se demande pour les suivantes');

	}

	/**
	 * La carte ne se propose que si elle règlerait une échéance : sinon la commande ne propose rien, et la page dit
	 * pourquoi à la place du formulaire. Une page ouverte avant garde son chemin.
	 */
	public function testShownWhenUseful(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());
		$cPayment = PaymentLib::getByPass($ePass);

		$url = 'href="'.PassUi::urlCard($ePass).'"';
		$nothing = s("Cet abonnement n'a plus d'échéance à venir que votre carte pourrait régler.");
		$unconfirmed = $this->getUnconfirmedText($cPayment->first());

		$read = function() use($ePass, $url, $nothing, $unconfirmed): array {

			$input = ['id' => (string)$ePass['sale']['id']];

			$order = $this->renderView('selling/order', '/commande/{id}', $input)[1];
			$card = $this->renderView('pass/card', '/commande/{id}/carte', $input)[1];

			return [
				'order' => str_contains($order, $url),
				'form' => str_contains($card, s("Enregistrer la carte").'</button>'),
				'nothing' => str_contains($card, $nothing),
				'unconfirmed' => str_contains($card, $unconfirmed),
			];

		};

		$this->assertEquals(['order' => TRUE, 'form' => TRUE, 'nothing' => FALSE, 'unconfirmed' => FALSE], $read(), 'témoin : trois échéances à venir');

		foreach($cPayment as $ePayment) {
			Payment::model()->update($ePayment, ['emailedAt' => \Clock::date()]);
		}

		$this->assertEquals(['order' => FALSE, 'form' => FALSE, 'nothing' => TRUE, 'unconfirmed' => FALSE], $read(), 'toutes réclamées par e-mail, la carte n\'aurait rien à régler');
		$this->assertTrue($this->runCard($ePass, '/commande/{id}/carte/:doCreateSetup', 'POST') instanceof \JsonAction, 'une page ouverte avant garde son chemin');

		foreach($cPayment as $ePayment) {
			Payment::model()->update($ePayment, ['emailedAt' => NULL]);
		}

		Payment::model()->update($cPayment->first(), ['card' => Payment::UNKNOWN]);

		$this->assertEquals(['order' => FALSE, 'form' => FALSE, 'nothing' => FALSE, 'unconfirmed' => TRUE], $read(), 'un débit sans réponse du prestataire se dit à la place du formulaire');

	}

	// Un enregistrement resté sans réponse a pu poser la carte : le message mène à la page qui dit si elle l'est
	public function testUnansweredSaveLeadsToTheCard(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());

		$read = fn(): \Dom\HTMLDocument => \Dom\HTMLDocument::createFromString('<!DOCTYPE html>'.$this->renderView('pass/card', '/commande/{id}/carte', ['id' => (string)$ePass['sale']['id']])[1], LIBXML_NOERROR);

		$form = $read()->querySelector('form[data-charge-failed]');

		if($this->assertTrue($form !== NULL, 'témoin : le formulaire de la carte est affiché') === FALSE) {
			return;
		}

		$message = \Dom\HTMLDocument::createFromString('<!DOCTYPE html>'.$form->getAttribute('data-charge-failed'));

		$this->assertEquals(PassUi::urlCard($ePass), $message->querySelector('a')?->getAttribute('href'));

		$this->assertTrue($this->runCard($ePass, '/commande/{id}/carte/:doSaveCard', 'POST', ['setupIntent' => 'seti_1']) instanceof \ReloadAction, 'la carte est posée');
		$this->assertTrue($read()->querySelector('form[data-charge-failed]') === NULL, 'la page ne propose plus de la saisir');

	}

	/**
	 * Un débit sans réponse laisse la carte enregistrée : la page met en garde en tête, une phrase par échéance, et le
	 * tableau de la carte ne dit pas de la régler. Réglée autrement, l'échéance ne se dit plus.
	 */
	public function testUnconfirmedWithCard(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());

		$this->runOpen(fn() => PassLib::saveCard($ePass, 'seti_carte'.$ePass['id']));

		$cPayment = PaymentLib::getByPass($ePass);

		$texts = [];

		foreach($cPayment as $ePayment) {
			$texts[] = $this->getUnconfirmedText($ePayment);
		}

		$saved = s("Votre carte règle vos échéances");
		$confirm = '<td>'.s("Débit à confirmer").'</td>';
		$settle = '<td>'.s("À régler").'</td>';
		$retained = '<td>'.s("Après la confirmation du débit précédent").'</td>';

		$render = fn(): string => $this->renderView('pass/card', '/commande/{id}/carte', ['id' => (string)$ePass['sale']['id']])[1];
		$count = fn(string $html): array => array_map(fn(string $text) => substr_count($html, $text), [...$texts, $confirm]);

		$html = $render();

		$this->assertTrue(str_contains($html, $saved), 'décor : la carte est enregistrée');
		$this->assertEquals([0, 0, 0, 0], $count($html), 'témoin : sans débit illisible, aucune mise en garde');

		Payment::model()->update($cPayment[1], ['card' => Payment::UNKNOWN]);

		$html = $render();

		$this->assertTrue(str_contains($html, $saved), 'la carte reste enregistrée');
		$this->assertEquals([1, 0, 0, 1], $count($html), 'l\'échéance concernée se nomme, et le tableau la dit à confirmer');
		$this->assertTrue(strpos($html, $texts[0]) < strpos($html, $saved), 'en tête de la page');
		$this->assertEquals([0, 2], [substr_count($html, $settle), substr_count($html, $retained)], 'les deux suivantes attendent la confirmation, sans « À régler »');

		Payment::model()->update($cPayment[2], ['card' => Payment::UNKNOWN]);

		$html = $render();

		$this->assertEquals([1, 1, 0, 2], $count($html), 'deux débits illisibles, une phrase chacun');
		$this->assertEquals(1, substr_count($html, $retained), 'la 3e attend leur confirmation');

		$this->settle($ePass, $cPayment[1]['amount']);

		$html = $render();

		$this->assertEquals([0, 1, 0, 1], $count($html), 'réglée autrement, la 1re ne se dit plus');
		$this->assertEquals(1, substr_count($html, $retained), 'la 3e attend toujours la 2e');

	}

	// La carte ne se propose ni sur la commande ni sur sa page quand la structure ne débite pas de carte
	public function testNotShownUnlinked(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());

		CardProviderFixture::$unlinked = TRUE;

		$input = ['id' => (string)$ePass['sale']['id']];

		$this->assertFalse(str_contains($this->renderView('selling/order', '/commande/{id}', $input)[1], 'href="'.PassUi::urlCard($ePass).'"'), 'la commande n\'y mène pas');
		$this->assertFalse(str_contains($this->renderView('pass/card', '/commande/{id}/carte', $input)[1], s("Enregistrer la carte").'</button>'), 'la page n\'a pas de formulaire');

	}

	// Un lien de paiement actif retient tous les débits : l'e-mail le fait régler d'abord, sans fermer la demande
	public function testRequestLinked(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());
		$cPayment = PaymentLib::getByPass($ePass);
		$ePayment = $cPayment->first();
		$amount = $ePayment['amount'];

		$this->assertFalse(str_contains($this->getRequestText($ePass), 'Réglez d\'abord'), 'témoin : sans lien, rien à régler d\'abord');

		// Écrit sans build() : seul compte que le lien soit actif sur la vente
		$eLink = new \payment\Link([
			'structure' => $this->eStructure,
			'source' => \payment\Link::SALE,
			'sale' => $ePass['sale'],
			'partner' => \payment\Link::STRIPE,
			'amountIncludingVat' => $amount,
			'validUntil' => date('Y-m-d', strtotime($ePayment['dueAt'].' + 10 days')),
			'status' => \payment\Link::ACTIVE,
			'url' => 'https://example.org/lien',
			'createdBy' => $this->getUser(),
		]);

		\payment\Link::model()->insert($eLink);

		Payment::model()->update($ePayment, ['card' => Payment::FAILED]);

		$ePassRead = $this->getPass($ePass);
		PassLib::fillCard($ePassRead);

		$this->assertTrue($this->runOpen(fn() => $ePassRead->acceptRequestCard()), 'la demande reste ouverte');

		[, $text, $html] = MailUi::getCardRequestMail($ePassRead);

		$this->assertTrue(str_contains($text, 'Réglez d\'abord le paiement de '.\util\TextUi::money($amount)), 'l\'e-mail dit le montant à régler d\'abord');
		$this->assertTrue(str_contains($text, 'https://example.org/lien') and str_contains($html, 'href="https://example.org/lien"'), 'et mène au lien, en texte et en HTML');
		$this->assertTrue(str_contains($text, PassUi::urlCard($ePass)), 'puis à la page de la carte');
		$this->assertTrue(strpos($text, 'https://example.org/lien') < strpos($text, PassUi::urlCard($ePass)), 'dans cet ordre');

		$this->assertFalse(str_contains($text, 'auprès de'), 'l\'échéance refusée, que le lien couvre, ne se règle pas une seconde fois auprès de la structure');

		// La suivante, déjà réclamée par e-mail, retient encore la carte une fois le lien réglé
		$ePaymentNext = $cPayment->slice(1, 1)->first();
		Payment::model()->update($ePaymentNext, ['emailedAt' => \Clock::date()]);

		$held = fn(Payment $e) => 'L\'échéance du '.\util\DateUi::textual($e['dueAt']).' ne sera pas débitée sur votre carte. Réglez-la auprès de ';
		$text = $this->getRequestText($ePass);

		$this->assertTrue(str_contains($text, $held($ePaymentNext)), 'l\'échéance que le lien ne couvre pas se règle auprès de la structure');
		$this->assertFalse(str_contains($text, \util\DateUi::textual($ePayment['dueAt'])), 'et elle seule');

		\payment\Link::model()->update($eLink, ['amountIncludingVat' => round($amount + $ePaymentNext['amount'], 2)]);

		$this->assertFalse(str_contains($this->getRequestText($ePass), 'auprès de'), 'un lien qui couvre les deux ne laisse rien à régler auprès de la structure');

		// La première réglée, le lien de la suivante la couvre : ce qui est déjà réglé compte
		$this->settle($ePass, $amount);
		\payment\Link::model()->update($eLink, ['amountIncludingVat' => $ePaymentNext['amount']]);

		$text = $this->getRequestText($ePass);

		$this->assertTrue(str_contains($text, 'https://example.org/lien'), 'témoin : le lien reste à régler');
		$this->assertFalse(str_contains($text, 'auprès de'), 'le lien s\'ajoute au réglé pour couvrir l\'échéance suivante');

		// Le lien de tout ce qui reste dû ne laisse rien à la carte
		$url = 'href="'.PassUi::urlCard($ePass).'"';
		$nothing = s("Cet abonnement n'a plus d'échéance à venir que votre carte pourrait régler.");

		$read = function() use($ePass, $url, $nothing): array {

			$input = ['id' => (string)$ePass['sale']['id']];

			$ePassRead = $this->getPass($ePass);
			PassLib::fillCard($ePassRead);

			return [
				'request' => $this->runOpen(fn() => $ePassRead->acceptRequestCard()),
				'order' => str_contains($this->renderView('selling/order', '/commande/{id}', $input)[1], $url),
				'nothing' => str_contains($this->renderView('pass/card', '/commande/{id}/carte', $input)[1], $nothing),
			];

		};

		$this->assertEquals(['request' => TRUE, 'order' => TRUE, 'nothing' => FALSE], $read(), 'témoin : la 3e échéance reste à la carte');

		\payment\Link::model()->update($eLink, ['amountIncludingVat' => round($ePaymentNext['amount'] + $cPayment->last()['amount'], 2)]);

		$this->assertEquals(['request' => FALSE, 'order' => FALSE, 'nothing' => TRUE], $read(), 'le lien couvre tout le reste, la carte n\'a rien à régler');

	}

	// La demande part au client par e-mail, une fois par jour : l'historique seul ne prouve pas l'envoi
	public function testRequestSent(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());
		$email = $this->getCustomer()['email'];

		\user\ConnectionLib::setOnline(\user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get());

		$request = fn() => $this->runListened($email, fn() => $this->runOpen(fn() => $this->runPage('pass/pass', 'doRequestCard', 'POST', ['id' => (string)$ePass['id']])));

		$read = fn() => \mail\Email::model()
			->select(['id', 'html'])
			->whereId('>', $this->eEmailLast->empty() ? 0 : $this->eEmailLast['id'])
			->whereTo($email)
			->getCollection();

		$this->assertEquals(0, $read()->count(), 'témoin : aucun e-mail avant la demande');

		$request();

		$cEmail = $read();

		$this->assertEquals(1, $cEmail->count(), 'la demande part au client');
		$this->assertTrue(str_contains($cEmail->first()['html'] ?? '', 'href="'.\Lime::getUrl().PassUi::urlCard($ePass).'"'), 'avec le lien de la page de la carte');

		$request();

		$this->assertEquals(1, $read()->count(), 'une seconde demande le même jour n\'envoie rien');

	}

	private function getRequestText(Pass $ePass): string {

		$ePassRead = $this->getPass($ePass);
		PassLib::fillCard($ePassRead);

		return MailUi::getCardRequestMail($ePassRead)[1];

	}

	// Le client sans compte s'invite depuis la fiche, une fois : l'invitation en cours le dit, expirée elle se renvoie
	public function testInviteWithoutAccount(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());
		$input = ['customer' => (string)$ePass['customer']['id']];
		$href = 'href="/selling/customerInvite:create?customer='.$input['customer'].'"';

		\user\ConnectionLib::setOnline(\user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get());

		$render = fn() => $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$ePass['id']])[1];

		$this->assertFalse(str_contains($render(), $href), 'un client qui a un compte ne s\'invite pas');

		\selling\Customer::model()->update($ePass['customer'], ['user' => NULL]);

		$this->assertTrue(str_contains($render(), $href), 'sans compte, la fiche mène à son invitation');
		$this->assertTrue($this->runPageAs('ajax', 'selling/customerInvite', 'create', 'GET', $input) instanceof \ViewAction, 'et la page de l\'invitation s\'ouvre');

		$eCustomer = \selling\CustomerLib::getById($ePass['customer']['id']);

		// Sans build() : l'invitation telle que son panneau la pose, sans l'e-mail
		$eInvite = new \structure\Invite([
			'structure' => $this->eStructure,
			'eCustomer' => $eCustomer,
			'type' => \structure\Invite::CUSTOMER,
			'email' => $eCustomer['email'],
			'sendMail' => FALSE
		]);

		\structure\InviteLib::create($eInvite);

		$this->assertTrue($this->getRecordData($ePass)['customerInvite']->is($eInvite), 'la fiche lit l\'invitation en cours');
		$this->assertFalse(str_contains($render(), $href), 'qui ne se renvoie pas');
		$this->assertTrue(str_contains($render(), s("Invitation envoyée le {value}", \util\DateUi::numeric($this->getRecordData($ePass)['customerInvite']['createdAt'], \util\DateUi::DATE))), 'et se dit avec sa date');

		// Écrit sans build() : une invitation expire avec le temps
		\structure\Invite::model()->update($eInvite, ['expiresAt' => date('Y-m-d', strtotime(\Clock::date().' - 1 day'))]);

		$this->assertTrue(str_contains($render(), $href), 'expirée, elle se renvoie');

	}

	public function testClosed(): void {

		$ePass = $this->subscribeBefore($this->getCustomer());

		CardProviderFixture::$unlinked = TRUE;

		$this->assertFalse($this->runCard($ePass, '/commande/{id}/carte/:doCreateSetup', 'POST') instanceof \JsonAction, 'une connexion qui ne débite pas de carte ferme l\'enregistrement');

		CardProviderFixture::$unlinked = FALSE;

		$this->assertTrue($this->runCard($ePass, '/commande/{id}/carte/:doCreateSetup', 'POST') instanceof \JsonAction);

		// Après la dernière échéance, plus rien n'est à régler par carte
		$this->setClock(date('Y-m-d', strtotime(PaymentLib::getByPass($ePass)->last()['dueAt'].' + 1 day')).' 10:00:00');

		$this->assertFalse($this->runCard($ePass, '/commande/{id}/carte/:doCreateSetup', 'POST') instanceof \JsonAction, 'un abonnement sans échéance à venir n\'enregistre pas de carte');

	}

	// Un abonnement en trois échéances, la veille de la première
	private function subscribeBefore(\selling\Customer $eCustomer): Pass {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3], $eCustomer);

		$this->setClock(date('Y-m-d', strtotime(PaymentLib::getByPass($ePass)->first()['dueAt'].' - 1 day')).' 18:00:00');

		return PassLib::getById($ePass['id'], Pass::getSelection());

	}

	private function getUnconfirmedText(Payment $ePayment): string {

		return s("Le débit de l'échéance du {date}, de {amount}, n'est pas encore confirmé. Ne réglez pas cette échéance autrement pour le moment.", [
			'date' => \util\DateUi::textual($ePayment['dueAt']),
			'amount' => \util\TextUi::money($ePayment['amount'])
		]);

	}

	private function settle(Pass $ePass, float $amount): void {

		$ePaymentPaid = new \payment\Payment([
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => \Clock::date(),
		]);

		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection(\selling\SaleLib::getById($ePass['sale']['id']), new \Collection([$ePaymentPaid])));

	}

	// La page de la carte, ouverte par le lien de la commande rendue
	private function openCard(Pass $ePass): string {

		$order = $this->renderView('selling/order', '/commande/{id}', ['id' => (string)$ePass['sale']['id']])[1];
		$url = $this->findRendered($order, 'a[href$="/carte"]')->getAttribute('href');

		[$page, $action, $address] = array_first(\Route::getCompatiblePages(ltrim($url, '/'), method: 'GET'));

		return $this->renderView($page, $action, $address)[1];

	}

	private function runCard(Pass $ePass, string $action, string $method, array $input = []): \Action {
		return $this->runOpen(fn() => $this->runPage('pass/card', $action, $method, $input + ['id' => (string)$ePass['sale']['id']]));
	}

	private function getPass(Pass $ePass): Pass {
		return PassLib::getById($ePass['id'], Pass::getSelection());
	}

	private function countHistory(Pass $ePass, string $fqn): int {

		return \selling\History::model()
			->whereSale($ePass['sale'])
			->whereEvent(\selling\Event::model()->select('id')->whereFqn($fqn)->get())
			->count();

	}

}
?>
