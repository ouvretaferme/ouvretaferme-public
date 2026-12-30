<?php
namespace amap;

/**
 * Le formulaire public d'adhésion et l'écran du bureau qui le tranche (lot D3).
 *
 * Ce qui s'y prouve :
 *
 * 1. le formulaire éteint ne se sert pas, et la porte est sur `acceptCreate()` et non seulement sur
 *    la route : une API à venir n'appelle que les `accept*` ;
 * 2. une demande reçue fige la cotisation annoncée, l'intention de règlement et l'état d'attente ;
 * 3. la charte refuse l'envoi quand le collectif la demande, et se tait quand il ne la demande pas ;
 * 4. les réponses sont réduites aux champs que le collectif ouvre, et une réponse vide ne s'écrit pas ;
 * 5. un foyer que le collectif connaît déjà est rattaché dès la réception, à sa fiche conservée quand
 *    seule une fiche absorbée par une fusion porte le courriel de la demande ; une demande rapprochée
 *    d'un adhérent sorti de l'AMAP le dit ;
 * 6. une file pleine n'annonce aucune cotisation, et n'empêche aucun envoi ;
 * 7. l'acceptation crée le client, l'adhésion valide et les rattache, une seule fois ;
 * 8. le refus écrit son état, sa date et son message, une seule fois, et son panneau annonce l'e-mail
 *    qui part à la personne, même sans message ;
 * 9. les portes de l'écran du bureau : qui n'administre pas, une structure qui n'est pas une AMAP ;
 *    le formulaire éteint, l'écran ne garde que les changements de formule (G11-16) ;
 * 10. la page de réglages pose les champs facultatifs en interrupteurs, sort de la liste le champ
 *     passé à non, écrit la capacité et refuse zéro ;
 * 11. au delà du plafond d'avis du jour, le bureau cesse d'être prévenu et la demande s'écrit quand
 *     même ;
 * 12. une seconde demande à une adresse déjà en attente ne crée rien, n'envoie rien, et rend la même
 *     confirmation que la première : le formulaire anonyme ne dit jamais qu'il connaît une adresse ;
 * 13. la page qui suit l'envoi est la même pour une adresse qui a un compte et pour une adresse qui
 *     n'en a pas (le renvoi du lien est éprouvé par `MembershipRequestConfirmTest`) ;
 * 14. le formulaire servi à un compte connecté reprend son identité ;
 * 15. un même poste n'envoie qu'un nombre borné de demandes dans l'heure : au delà, l'envoi est
 *     refusé avec son message, et rien ne s'écrit ;
 * 16. à côté de sa date, l'ancienneté d'une demande compte les jours du calendrier.
 *
 * Aucun courriel ne part : `SendLib::send()` rend la main en dev pour une adresse hors de
 * `MailSetting::$devSendOnly`, et les adresses du décor sont en example.org.
 *
 * Décor : `MembershipRequestFixtureTest`, qu'il partage avec `MembershipRequestCapacityTest`.
 *
 * Isolation : une transaction par méthode, annulée en tearDown(). Chaque méthode pose les réglages
 * qu'elle suppose : aucune ne dépend de ce qu'une autre a écrit.
 *
 * Lancement : dev/test package=amap file=MembershipRequest
 */
class MembershipRequestTest extends MembershipRequestFixtureTest {

	public function testTheClosedFormIsNotServed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, features: []);

		$this->assertEquals(\NotExistsAction::class, $this->executePage($this->pathForm(), [], 'GET')[0], 'le formulaire éteint ne sert pas la page publique');
		$this->assertEquals(\NotExistsAction::class, $this->executePage($this->pathCreate(), $this->input())[0], 'ni ne reçoit de demande');
		$this->assertEquals(0, $this->countRequests($eStructure), 'et rien n\'est écrit');

		$eConfigurationClosed = $this->configure($eStructure, features: []);

		$this->assertFalse(MembershipRequestLib::getNew($eStructure, $eConfigurationClosed)->acceptCreate(), 'la porte est sur l\'élément, que ModuleApi lira aussi');

		$eConfigurationOpen = $this->configure($eStructure);

		$this->assertTrue(MembershipRequestLib::getNew($eStructure, $eConfigurationOpen)->acceptCreate(), 'le formulaire allumé ouvre la création');

		$eProducer = new MembershipRequest([
			'amap' => $this->getStructure($this->producer),
			'eConfiguration' => $eConfigurationOpen
		]);

		$this->assertFalse($eProducer->acceptCreate(), 'une structure productrice ne reçoit pas de demande d\'adhésion, même avec les réglages d\'une AMAP');
		$this->assertTrue($eConfigurationClosed['formFields'] === $eConfigurationOpen['formFields'], 'les deux réglages portent la même liste de champs : seule la fonctionnalité les sépare');

	}

	/**
	 * Le formulaire allumé sur un collectif fermé : ni la page ni l'envoi ne passent, rien ne s'écrit,
	 * et l'un comme l'autre mènent à la page du collectif fermé (G11-01). Ouvert, l'envoi passe
	 * (témoin). La porte est aussi sur `acceptCreate()` : la page des écrans de l'adhérent laisse
	 * passer, elle, qui suit encore une souscription.
	 */
	public function testAClosedCollectiveTakesNoRequest(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$eConfiguration = $this->configure($eStructure, fields: []);

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathCreate(), $this->input()), 'témoin : la demande n\'est pas reçue sur un collectif ouvert');
		$this->assertEquals(1, $this->countRequests($eStructure), 'témoin : la demande n\'est pas écrite sur un collectif ouvert');

		// En direct : fermer un collectif est le geste d'un écran qui ne se joue pas dans la
		// transaction d'un test, et `build()` n'aurait rien à vérifier sur un statut voulu exactement.
		\structure\Structure::model()->update($eStructure, ['status' => \structure\Structure::CLOSED]);

		$eStructureClosed = $this->getStructure($this->amap);

		$closed = HomeUi::urlClosed($eStructure);

		$this->assertEquals($closed, $this->redirection($this->pathForm(), [], 'GET'), 'le formulaire ne mène pas à la page du collectif fermé');
		$this->assertEquals($closed, $this->redirection($this->pathCreate(), $this->input(['email' => 'zztest.camille2@example.org'])), 'une demande n\'est pas menée à la page du collectif fermé');
		$this->assertEquals(1, $this->countRequests($eStructure), 'une demande est écrite sur un collectif fermé');
		$this->assertFalse(MembershipRequestLib::getNew($eStructureClosed, $eConfiguration)->acceptCreate(), 'la porte de l\'élément, que ModuleApi lira aussi, laisse passer un collectif fermé');

	}

	public function testOneConnectionSendsABoundedNumberOfRequests(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		for($i = 1; $i <= MembershipRequestLib::THROTTLE_LIMIT_IP; $i++) {
			$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathCreate(), $this->input(['email' => 'zztest.plafond'.$i.'@example.org'])), 'la demande '.$i.' sous le plafond est refusée');
		}

		$this->assertEquals([\FailAction::class, 'MembershipRequest::throttled'], $this->executePage($this->pathCreate(), $this->input(['email' => 'zztest.plafond0@example.org'])), 'la demande de trop n\'est pas refusée');
		$this->assertTrue(AlertUi::getError('MembershipRequest::throttled') !== NULL, 'le refus n\'a pas de message');
		$this->assertEquals(MembershipRequestLib::THROTTLE_LIMIT_IP, $this->countRequests($eStructure), 'la demande refusée est écrite');

	}

	public function testAReceivedRequestFreezesWhatWasAnnounced(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$eConfiguration = $this->configure($eStructure, amount: 25.0);

		$this->assertTrue(MembershipRequestLib::isMembershipAsked($eConfiguration, 12), 'sans capacité déclarée, la cotisation est demandée');

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathCreate(), $this->input([
			'fields' => [
				'address' => "3 rue des Lilas\n69000 Lyon",
				'household' => '4',
				'charter' => '1'
			]
		])), 'la demande est reçue');

		$eMembershipRequest = $this->lastRequest($eStructure);

		$this->assertEquals(MembershipRequest::WAITING, $eMembershipRequest['status']);
		$this->assertEquals(25.0, $eMembershipRequest['amount'], 'la cotisation annoncée est figée à la réception');
		$this->assertEquals(MembershipPriceUi::getNameDefault(), $eMembershipRequest['priceName'], 'avec le nom du tarif choisi');
		$this->assertTrue($eMembershipRequest['customer']->empty(), 'aucun client n\'est créé par la réception');
		$this->assertTrue($eMembershipRequest['membership']->empty(), 'ni aucune adhésion');
		$this->assertEquals("3 rue des Lilas\n69000 Lyon", $eMembershipRequest->getField(MembershipRequest::FIELD_ADDRESS));
		$this->assertEquals(4, $eMembershipRequest->getField(MembershipRequest::FIELD_HOUSEHOLD));
		$this->assertEquals(TRUE, $eMembershipRequest->getField(MembershipRequest::FIELD_CHARTER));

		$this->assertEquals([\FailAction::class, 'MembershipRequest::email.check'], $this->executePage($this->pathCreate(), $this->input(['email' => 'pas-une-adresse', 'fields' => ['charter' => '1']])), 'une adresse invalide est refusée par le schéma');
		$this->assertTrue(AlertUi::getError('MembershipRequest::email.check') !== NULL, 'et le refus a son message');
		$this->assertEquals(1, $this->countRequests($eStructure), 'un refus n\'écrit rien');

		$this->assertEquals([\FailAction::class, 'MembershipRequest::phone.check'], $this->executePage($this->pathCreate(), $this->input(['phone' => '', 'fields' => ['charter' => '1']])), 'un téléphone vide est refusé');
		$this->assertTrue(AlertUi::getError('MembershipRequest::phone.check') !== NULL, 'et le refus a son message');
		$this->assertEquals(1, $this->countRequests($eStructure), 'lui non plus n\'écrit rien');

	}

	/**
	 * Deux tarifs se choisissent sur le formulaire : chacun se poste sous `price`, celui que la demande
	 * reçoit, le premier coché d'office, et la demande fige le montant du tarif posté.
	 */
	public function testTwoPricesArePostedUnderThePriceTheRequestReads(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, amount: 25.0);

		// Sans `buildIndex()` : le décor pose les deux montants que le test choisit.
		MembershipPriceLib::synchronize($eStructure, new \Collection([
			new MembershipPrice(['amap' => $eStructure, 'name' => 'zzTarif plein', 'amount' => 25.0]),
			new MembershipPrice(['amap' => $eStructure, 'name' => 'zzTarif réduit', 'amount' => 12.0])
		]));

		$this->forgetSeed();

		$this->cMembershipPrice = MembershipPriceLib::getByAmap($eStructure);

		$this->assertEquals(2, $this->cMembershipPrice->count(), 'le décor ne pose pas deux tarifs');

		[$eMembershipPriceFirst, $eMembershipPriceSecond] = array_values($this->cMembershipPrice->getArrayCopy());

		$form = $this->form($eStructure);

		preg_match_all('/<input(?=[^>]*type="radio")(?=[^>]*name="price")[^>]*value="([0-9]+)"[^>]*>/', $form, $radios);
		preg_match_all('/<input(?=[^>]*type="radio")(?=[^>]*name="price")(?=[^>]*checked)[^>]*value="([0-9]+)"[^>]*>/', $form, $checked);

		$this->assertEquals([(string)$eMembershipPriceFirst['id'], (string)$eMembershipPriceSecond['id']], $radios[1], 'le formulaire ne poste pas chaque tarif sous price');
		$this->assertEquals([(string)$eMembershipPriceFirst['id']], $checked[1], 'le formulaire ne coche pas d\'office le premier tarif, et lui seul');

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathCreate(), $this->input([
			'price' => (string)$eMembershipPriceSecond['id'],
			'fields' => ['charter' => '1']
		])), 'la demande au second tarif est reçue');

		$eMembershipRequest = $this->lastRequest($eStructure);

		$this->assertEquals([12.0, 'zzTarif réduit'], [$eMembershipRequest['amount'], $eMembershipRequest['priceName']], 'la demande ne fige pas le tarif posté');

	}

	/**
	 * Le formulaire servi à un compte connecté reprend son identité, que le foyer n'a pas à
	 * ressaisir ; servi sans connexion, il arrive vide.
	 */
	public function testTheFormTakesTheIdentityOfTheConnectedAccount(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure);

		$eUser = \user\UserLib::getById($this->userEmployee, ['firstName', 'lastName', 'email', 'phone']);

		\user\ConnectionLib::setOnline($this->getUser($this->userEmployee));

		$form = $this->form($eStructure);

		foreach(['lastName', 'email'] as $property) {
			$this->assertEquals(1, preg_match('/<input(?=[^>]*name="'.$property.'")(?=[^>]*value="'.preg_quote(encode($eUser[$property]), '/').'")[^>]*>/', $form), 'le champ '.$property.' ne reprend pas le compte connecté');
		}

		\user\ConnectionLib::setOnline(new \user\User());

		$form = $this->form($eStructure);

		$this->assertFalse(str_contains($form, 'value="'.encode($eUser['email']).'"'), 'sans connexion, le formulaire reprend une adresse');

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

	}

	public function testTheCharterIsAskedOnlyWhenTheCollectiveAsksIt(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure);

		$this->assertEquals([\FailAction::class, 'MembershipRequest::fields.charter'], $this->executePage($this->pathCreate(), $this->input(['fields' => ['address' => '3 rue des Lilas']])), 'la charte non cochée refuse l\'envoi');
		$this->assertTrue(AlertUi::getError('MembershipRequest::fields.charter') !== NULL, 'et le refus a son message');
		$this->assertEquals(0, $this->countRequests($eStructure), 'rien n\'est écrit');

		// `lime.js:1150` pose le message du fail sur **tous** les nœuds qui portent le wrapper : les
		// trois champs facultatifs vivant dans la même propriété json, un seul d'entre eux peut
		// porter `fields`, sinon le refus de la charte s'affiche aussi sous l'adresse.
		$form = $this->form($eStructure);
		$group = substr($form, strpos($form, 'data-wrapper="fields"'));

		$this->assertEquals(1, substr_count($form, 'data-wrapper="fields"'), 'un seul champ porte le wrapper du json');
		$this->assertTrue(str_contains(substr($group, 0, strpos($group, 'data-wrapper=', 1)), 'name="fields[charter]"'), 'et c\'est la charte, la seule réponse que le formulaire sache refuser');

		$this->configure($eStructure, fields: [MembershipRequest::FIELD_ADDRESS]);

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathCreate(), $this->input(['fields' => ['address' => '3 rue des Lilas']])), 'le collectif qui ne demande pas la charte reçoit la même demande');
		$this->assertEquals(1, $this->countRequests($eStructure));

	}

	public function testAnswersAreReducedToTheOpenedFields(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, fields: [MembershipRequest::FIELD_ADDRESS]);

		$this->executePage($this->pathCreate(), $this->input([
			'fields' => [
				'address' => '3 rue des Lilas',
				'household' => '4',
				'charter' => '1',
				'revenue' => '30000'
			]
		]));

		$this->assertEquals(['address' => '3 rue des Lilas'], $this->lastRequest($eStructure)['fields'], 'seul le champ ouvert entre, et une clé forgée n\'entre pas');

		$this->configure($eStructure);

		// Une seconde adresse, la première étant désormais en attente : une demande de plus à la même
		// adresse ne s'écrirait pas (`MembershipRequestLib::getWaitingByEmail()`).
		$this->executePage($this->pathCreate(), $this->input([
			'email' => 'zztest.vide@example.org',
			'fields' => [
				'address' => '   ',
				'household' => '0',
				'charter' => '1'
			]
		]));

		$this->assertEquals(['charter' => TRUE], $this->lastRequest($eStructure)['fields'], 'une réponse laissée vide ne s\'écrit pas : l\'écran du bureau lit son absence');

	}

	/** Le bug : reçue la veille à 8 h, la demande se lisait à 23 h « il y a 2 jours », à côté de la date de la veille. */
	public function testTheAgeOfARequestCountsTheDaysOfTheCalendar(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure);

		$day = \Clock::date();

		$this->setClock($day.' 08:00:00');
		$this->receive($eStructure, ['fields' => ['charter' => '1']]);

		$getAge = function(string $datetime): string {

			$this->setClock($datetime);

			$text = preg_replace('/\s+/u', ' ', strip_tags(str_replace('<', ' <', $this->screen())));

			return preg_match('/[0-9]{2}\/[0-9]{2}\/[0-9]{4} il y a [0-9]+ \p{L}+/u', $text, $match) === 1 ? $match[0] : 'aucune date de réception';

		};

		$date = \util\DateUi::numeric($day, \util\DateUi::DATE);

		$this->assertEquals($date.' il y a 3 heures', $getAge($day.' 11:00:00'), 'le jour même, l\'heure ne se lit plus');
		$this->assertEquals($date.' il y a 1 jour', $getAge(date('Y-m-d', strtotime($day.' + 1 day')).' 23:00:00'), 'le lendemain soir compte deux jours');
		$this->assertFalse(str_contains($this->screen(), 'data-label="Contact"') or str_contains($this->screen(), 'data-label="Reçue le"'), 'chaque demande redit le nom de ses colonnes au téléphone');
		$this->assertEquals($date.' il y a 2 jours', $getAge(date('Y-m-d', strtotime($day.' + 2 days')).' 06:00:00'), 'le surlendemain matin en compte un');

	}

	public function testAKnownHouseholdIsRecognisedOnArrival(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, fields: []);

		$eCustomer = $this->createCustomer($eStructure, 'Adèle', 'zztest.adele@example.org');

		$this->executePage($this->pathCreate(), $this->input(['email' => 'zztest.adele@example.org']));

		$this->assertEquals($eCustomer['id'], $this->lastRequest($eStructure)['customer']['id'], 'le foyer déjà connu est rattaché dès la réception');

		$this->executePage($this->pathCreate(), $this->input(['email' => 'zztest.inconnue@example.org']));

		$this->assertTrue($this->lastRequest($eStructure)['customer']->empty(), 'un foyer inconnu n\'est rattaché à personne');

	}

	/**
	 * Edgar a trois fiches, fusionnées l'une dans l'autre : l'ancienne dans le double, puis le double
	 * dans la fiche conservée. Une demande envoyée sous le courriel d'une fiche absorbée, à un
	 * niveau ou à deux, se rattache à la fiche conservée, et l'acceptation n'en crée pas une quatrième.
	 */
	public function testAHouseholdKnownUnderAnAbsorbedFicheJoinsItsKeptFiche(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, fields: []);

		$eCustomerKept = $this->createCustomer($eStructure, 'Edgar', 'zztest.edgar@example.org');
		$eCustomerDouble = $this->createCustomer($eStructure, 'Edgar', 'zztest.edgar.doublon@example.org');
		$eCustomerOld = $this->createCustomer($eStructure, 'Edgar', 'zztest.edgar.ancien@example.org');

		$merge = function(\selling\Customer $eCustomerKept, \selling\Customer $eCustomerMerged): void {

			$fw = new \FailWatch();

			\selling\CustomerMergeLib::merge(
				\selling\CustomerLib::getById($eCustomerKept['id'], \selling\CustomerMergeLib::getSelection()),
				\selling\CustomerLib::getById($eCustomerMerged['id'], \selling\CustomerMergeLib::getSelection())
			);

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('fusion refusée : '.json_encode($fw->get())));

		};

		$merge($eCustomerDouble, $eCustomerOld);
		$merge($eCustomerKept, $eCustomerDouble);

		$this->executePage($this->pathCreate(), $this->input(['firstName' => 'Edgar', 'email' => 'zztest.edgar.doublon@example.org']));

		$eMembershipRequest = $this->lastRequest($eStructure);

		$this->assertEquals('zztest.edgar.doublon@example.org', $eMembershipRequest['email'], 'témoin : la demande sous le courriel du double est reçue');
		$this->assertEquals($eCustomerKept['id'], $eMembershipRequest['customer']['id'], 'elle se rattache à la fiche qui a absorbé le double');

		$this->executePage($this->pathCreate(), $this->input(['firstName' => 'Edgar', 'email' => 'zztest.edgar.ancien@example.org']));

		$this->assertEquals($eCustomerKept['id'], $this->lastRequest($eStructure)['customer']['id'], 'et sous le courriel de l\'ancienne, absorbée deux fois, à la même');

		$customers = \selling\Customer::model()->whereStructure($eStructure)->count();

		$this->confirm($eMembershipRequest);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]), 'le bureau accepte');

		$this->assertEquals($customers, \selling\Customer::model()->whereStructure($eStructure)->count(), 'aucune fiche ne naît');
		$eMembership = MembershipLib::getById(MembershipRequestLib::getById($eMembershipRequest['id'])['membership']['id']);

		$this->assertEquals($eCustomerKept['id'], $eMembership['customer']['id'], 'l\'adhésion est celle de la fiche conservée');

	}

	public function testAFullCollectiveAsksNoAmountAndRefusesNoOne(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		// La configuration s'écrit avant la fiche, comme dans les autres décors : dans l'ordre inverse, deux tests
		// s'interbloquent.
		$this->configure($eStructure);

		// Un foyer posé avant de compter : la capacité minimale est 1, et une AMAP semée sans client ne
		// pourrait pas être pleine.
		$this->createCustomer($eStructure, 'Prudence', 'zztest.prudence@example.org');

		$households = $this->countHouseholds($eStructure);

		$this->configure($eStructure, fields: [], amount: 25.0, capacity: $households + 1);

		$this->executePage($this->pathCreate(), $this->input());

		$this->assertEquals(25.0, $this->lastRequest($eStructure)['amount'], 'une place libre annonce la cotisation');

		$this->configure($eStructure, fields: [], amount: 25.0, capacity: $households);

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathCreate(), $this->input(['email' => 'zztest.file@example.org'])), 'la file pleine reçoit quand même la demande');

		$eMembershipRequest = $this->lastRequest($eStructure);

		$this->assertEquals(NULL, $eMembershipRequest['amount'], 'une place qu\'on n\'a pas ne se fait pas payer');
		$this->assertEquals(NULL, $eMembershipRequest['priceName'], 'ni aucun tarif');

	}

	/**
	 * Le formulaire d'un collectif complet le dit au foyer, au lieu de retirer la cotisation sans rien
	 * dire, et ne dépend pas d'un tarif : un collectif sans tarif peut aussi être complet.
	 */
	public function testAFullCollectiveSaysSoOnTheForm(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		// Avant la fiche, comme au-dessus
		$this->configure($eStructure);

		$this->createCustomer($eStructure, 'Prudence', 'zztest.prudence@example.org');

		$households = $this->countHouseholds($eStructure);

		$this->configure($eStructure, fields: [], amount: 25.0, capacity: $households + 1);

		$eMembershipRequest = $this->formData()->e;

		$this->assertEquals([FALSE, TRUE], [$eMembershipRequest['collectiveFull'], $eMembershipRequest['membershipAsked']], 'une place libre se dit complète, ou ne demande pas la cotisation');

		$this->configure($eStructure, fields: [], amount: 25.0, capacity: $households);

		$eMembershipRequest = $this->formData()->e;

		$this->assertEquals([TRUE, FALSE], [$eMembershipRequest['collectiveFull'], $eMembershipRequest['membershipAsked']], 'le collectif complet ne le dit pas, ou demande la cotisation');

		$this->configure($eStructure, fields: [], amount: NULL, capacity: $households);

		$this->assertTrue($this->formData()->e['collectiveFull'], 'le collectif complet et sans tarif ne le dit pas');

		$this->configure($eStructure, fields: [], amount: NULL, capacity: NULL);

		$this->assertFalse($this->formData()->e['collectiveFull'], 'un collectif sans capacité se dit complet');

	}

	/**
	 * Une seconde demande à une adresse déjà en attente ne crée rien, n'envoie rien, et reçoit la
	 * **même** confirmation que la première.
	 *
	 * L'indistinguabilité est la partie qui compte, et elle se prouve ici par comparaison des deux
	 * réponses rendues, octet à octet. Un refus visible répondrait « cette adresse est connue ici » à
	 * qui essaierait une liste d'adresses sur un formulaire que rien n'authentifie : ce serait un
	 * moyen d'énumérer les adhérents du collectif, et c'est pour cela que la règle est muette.
	 *
	 * L'envoi ne s'observe pas en dev (`SendLib::send()` rend la main sans rien écrire pour une
	 * adresse hors de `MailSetting::$devSendOnly`). Ce qui l'éprouve est la position de la garde,
	 * mesurée sur ce qu'elle précède : la cotisation annoncée et le rattachement du foyer sont posés
	 * **avant** l'écriture, l'avis part **après** ; une seconde demande qui ne porte ni l'une ni
	 * l'autre n'a atteint aucun des trois.
	 */
	public function testASecondWaitingRequestOnTheSameEmailIsIndistinguishable(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, amount: 25.0, emailForm: TRUE);

		$input = $this->input(['fields' => ['charter' => '1']]);
		$email = $input['email'];

		$this->assertTrue(MembershipRequestLib::getWaitingByEmail($eStructure, ConfigurationLib::readByStructure($eStructure), $email)->empty(), 'le collectif ne porte encore rien à cette adresse');

		$actionFirst = $this->executePageAction($this->pathCreate(), $input);

		$this->assertEquals(\ViewAction::class, get_class($actionFirst), 'la première demande est reçue');
		$this->assertEquals(1, $this->countRequests($eStructure), 'et s\'écrit');
		$this->assertTrue(MembershipRequestLib::getWaitingByEmail($eStructure, ConfigurationLib::readByStructure($eStructure), $email)->notEmpty(), 'l\'adresse est désormais en attente');

		$eMembershipRequestFirst = $this->lastRequest($eStructure);

		$this->assertEquals(25.0, $eMembershipRequestFirst['amount'], 'la première a reçu sa cotisation annoncée');

		$actionSecond = $this->executePageAction($this->pathCreate(), $input);

		$this->assertEquals(\ViewAction::class, get_class($actionSecond), 'la seconde demande est reçue de la même façon : aucun refus ne remonte');
		$this->assertEquals(1, $this->countRequests($eStructure), 'et rien n\'est écrit de plus');
		$this->assertEquals($eMembershipRequestFirst['id'], $this->lastRequest($eStructure)['id'], 'la demande en base est toujours la première, intacte');

		$eMembershipRequestSecond = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($actionSecond)->e;

		$this->assertFalse($eMembershipRequestSecond->offsetExists('amount'), 'la seconde n\'est pas allée jusqu\'à la cotisation annoncée');
		$this->assertFalse($eMembershipRequestSecond->offsetExists('customer'), 'ni jusqu\'au rattachement du foyer, tous deux posés avant l\'écriture : l\'avis au bureau, qui vient après, est hors d\'atteinte');

		$uiMembershipRequest = new MembershipRequestUi();

		$sentFirst = $uiMembershipRequest->getSent($eStructure, new \ReflectionProperty(\ViewAction::class, 'data')->getValue($actionFirst)->e);
		$sentSecond = $uiMembershipRequest->getSent($eStructure, $eMembershipRequestSecond);

		$this->assertEquals($sentFirst, $sentSecond, 'les deux réponses sont le même texte, octet à octet : rien ne dit au visiteur que l\'adresse était déjà connue');
		$this->assertTrue($sentSecond !== '', 'et c\'est bien la confirmation ordinaire, non une page vide qui trahirait autant');

		$eMembershipRequestOther = $this->receive($eStructure, ['email' => 'zztest.autre@example.org', 'fields' => ['charter' => '1']]);

		$this->assertEquals(2, $this->countRequests($eStructure), 'une autre adresse, elle, s\'écrit : la règle ne ferme pas le formulaire');
		$this->assertEquals(25.0, $eMembershipRequestOther['amount'], 'et va jusqu\'au bout de la réception');

	}

	/**
	 * La réponse d'envoi remplace le formulaire par `outerHtml`, que le client refuse dès que le HTML
	 * porte plus d'une racine (`renderOuter()`, framework/util/static/js/lime.js) : la confirmation
	 * ne s'affichait alors pas, et le formulaire restait à l'écran. La racine garde l'identifiant du
	 * formulaire pour qu'un nouvel envoi depuis la page retrouve sa cible, et pour que l'écran y
	 * remonte : la confirmation est plus courte que le formulaire, dont le bouton est en bas.
	 */
	public function testTheSentPageReplacesTheFormWithASingleNode(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$action = $this->executePageAction($this->pathCreate(), $this->input(['email' => 'zztest.une-racine@example.org']));

		$this->assertEquals(\ViewAction::class, get_class($action), 'la demande est reçue');

		$view = $this->getView('amap/membershipRequest', 'doCreate');
		$template = new \AjaxTemplate();
		$template->setData(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action));

		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $template->getData(), $template);

		$instructions = $template->formatInstructions();

		$this->assertEquals([
			['#amap-membership-request-form', 'outerHtml'],
			['#amap-membership-request-form', 'scrollTo']
		], array_map(fn(array $instruction) => [$instruction[1], $instruction[2][0][0]], $instructions), 'la réponse remplace le formulaire, puis ramène l\'écran sur la confirmation');

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="UTF-8"><body>'.$instructions[0][2][0][1][0].'</body>', LIBXML_NOERROR);

		$roots = array_values(array_filter(
			iterator_to_array($document->getElementsByTagName('body')->item(0)->childNodes),
			fn(\DOMNode $node) => $node->nodeType === XML_ELEMENT_NODE or trim($node->textContent) !== ''
		));

		$this->assertEquals(1, count($roots), 'la réponse n\'a qu\'une racine');
		$this->assertEquals('amap-membership-request-form', $roots[0]->getAttribute('id'), 'qui garde l\'identifiant du formulaire');

	}

	/**
	 * La borne du dépôt anonyme : au delà du plafond du jour, l'avis au bureau ne part plus, et la
	 * demande, elle, s'écrit toujours.
	 *
	 * L'envoi ne s'observe pas en dev, `SendLib::send()` rendant la main sans rien écrire pour une
	 * adresse hors de `MailSetting::$devSendOnly` : c'est donc la décision qui s'éprouve, des deux
	 * côtés du plafond et dans le même cas.
	 */
	public function testTheSentPageSaysWhatFollowsWithOrWithoutAnAccount(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$this->assertEquals(self::EMAIL_PRODUCER, $this->getUser($this->userProducer)['email'], 'une adresse du décor a un compte');

		$actionAccount = $this->executePageAction($this->pathCreate(), $this->input(['email' => self::EMAIL_PRODUCER]));
		$actionNone = $this->executePageAction($this->pathCreate(), $this->input(['email' => 'zztest.sans-compte@example.org']));

		$this->assertEquals([\ViewAction::class, \ViewAction::class], [get_class($actionAccount), get_class($actionNone)], 'les deux demandes sont reçues');

		$uiMembershipRequest = new MembershipRequestUi();

		$sentAccount = $uiMembershipRequest->getSent($eStructure, new \ReflectionProperty(\ViewAction::class, 'data')->getValue($actionAccount)->e);
		$sentNone = $uiMembershipRequest->getSent($eStructure, new \ReflectionProperty(\ViewAction::class, 'data')->getValue($actionNone)->e);

		$this->assertEquals(
			str_replace(self::EMAIL_PRODUCER, 'adresse', $sentAccount),
			str_replace('zztest.sans-compte@example.org', 'adresse', $sentNone),
			'la même page, l\'adresse tapée mise à part, que l\'adresse ait un compte ou non'
		);

		$html = html_entity_decode($sentNone, ENT_QUOTES);

		$this->assertFalse(str_contains(str_replace('zztest.sans-compte@example.org', '', $html), 'compte'), 'rien sur un compte');

	}

	public function testTheDailyLimitStopsTheEmailAndNeverTheRequest(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, fields: [], emailForm: TRUE);

		$this->receive($eStructure);

		$this->assertFalse(MembershipRequestLib::isEmailLimitReached($eStructure), 'la première demande du jour prévient le bureau');

		// Chaque demande vient ici d'un foyer et d'un poste différents : le plafond par poste, que
		// `testOneConnectionSendsABoundedNumberOfRequests()` éprouve, se remet à zéro avant chacune.
		for($received = MembershipRequestLib::countTodayByAmap($eStructure); $received < MembershipRequestLib::EMAIL_LIMIT_PER_DAY; $received++) {
			\user\ThrottleLib::clear(MembershipRequestLib::THROTTLE_SCOPE, getIp());
			$this->receive($eStructure, ['email' => 'zztest.file'.$received.'@example.org']);
		}

		\user\ThrottleLib::clear(MembershipRequestLib::THROTTLE_SCOPE, getIp());

		$this->assertEquals(MembershipRequestLib::EMAIL_LIMIT_PER_DAY, MembershipRequestLib::countTodayByAmap($eStructure), 'la file du jour atteint le plafond');
		$this->assertFalse(MembershipRequestLib::isEmailLimitReached($eStructure), 'la dernière demande sous le plafond prévient encore');

		$eMembershipRequest = $this->receive($eStructure, ['email' => 'zztest.file.tardive@example.org']);

		$this->assertEquals('zztest.file.tardive@example.org', $eMembershipRequest['email'], 'elle est bien la dernière écrite');
		$this->assertEquals(MembershipRequest::WAITING, $eMembershipRequest['status'], 'elle attend le bureau, qui la lit dans son tableau');
		$this->assertTrue(MembershipRequestLib::isEmailLimitReached($eStructure), 'seul l\'avis s\'arrête : le formulaire ne se ferme à personne');

	}

	public function testTheBureauMakesTheHouseholdEnter(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: [], amount: 25.0);

		$eMembershipRequest = $this->receive($eStructure);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'amount' => (string)$eMembershipRequest['amount']]), 'le bureau accepte');

		$eMembershipRequest = MembershipRequestLib::getById($eMembershipRequest['id']);

		$this->assertEquals(MembershipRequest::ACCEPTED, $eMembershipRequest['status']);
		$this->assertTrue($eMembershipRequest['customer']->notEmpty(), 'le foyer devient client du collectif');
		$this->assertTrue($eMembershipRequest['membership']->notEmpty(), 'et reçoit son adhésion');

		$eMembership = MembershipLib::getById($eMembershipRequest['membership']['id']);

		$this->assertEquals(Membership::VALID, $eMembership['status'], 'l\'adhésion est valide, le chèque se suivant sur la vente');
		$this->assertEquals(Membership::FORM, $eMembership['source'], 'et elle vient du formulaire');
		$this->assertEquals(25.0, $eMembership['amount'], 'au montant annoncé au foyer, pas à celui des réglages du jour');

		$this->assertFalse($eMembershipRequest->acceptAccept(), 'une demande tranchée ne se retranche pas');
		$this->assertEquals([\FailAction::class, 'MembershipRequest::status.answered'], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'amount' => (string)$eMembershipRequest['amount']]), 'et l\'action le refuse par l\'alerte de la demande tranchée');

		$this->assertEquals([25.0], ConfigurationLib::readByStructure($eStructure)['cMembershipPrice']->getColumn('amount'), 'les réglages n\'ont pas bougé');

	}

	/**
	 * Une demande reçue sans cotisation, ici quand le collectif n'avait pas encore de tarif, ne prend
	 * pas d'office un tarif que le foyer n'a pas choisi : le panneau d'acceptation fait choisir le
	 * bureau parmi les tarifs du jour, et refuse l'accord sans choix.
	 */
	public function testARequestReceivedWithoutAmountTakesThePriceTheBureauChooses(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, features: ['form', 'membership'], fields: []);

		$eMembershipRequest = $this->receive($eStructure);

		$this->assertEquals(NULL, $eMembershipRequest['amount'], 'sans tarif, la demande ne reçoit aucune cotisation');

		// Un tarif seul n'est imposé à personne : le panneau le coche
		MembershipPriceLib::synchronize($eStructure, MembershipPriceLib::prepareByInput($eStructure, ['Tarif normal'], ['18']));

		$this->forgetSeed();

		$eConfiguration = ConfigurationLib::readByStructure($eStructure);

		// Comme `applyElement()` de la page : le champ du tarif lit les tarifs sur la demande.
		$eMembershipRequestAccept = MembershipRequestLib::getById($eMembershipRequest['id']);
		$eMembershipRequestAccept['eConfiguration'] = $eConfiguration;
		$eMembershipRequestAccept['origin'] = NULL;
		MembershipRequestLib::prepareCollection(new \Collection([$eMembershipRequestAccept]), $eConfiguration);

		$panel = new MembershipRequestUi()->accept($eMembershipRequestAccept, $eConfiguration, 0, 1, new \Collection())->body;

		$this->assertEquals(1, preg_match_all('/<input(?=[^>]*type="radio")(?=[^>]*name="price")(?=[^>]*checked)[^>]*>/', $panel), 'le tarif seul n\'est pas coché');

		MembershipPriceLib::synchronize($eStructure, MembershipPriceLib::prepareByInput($eStructure, ['Tarif normal', 'Tarif réduit'], ['18', '9']));

		$this->forgetSeed();

		$eConfiguration = ConfigurationLib::readByStructure($eStructure);
		$eMembershipPriceReduced = $eConfiguration['cMembershipPrice']->find(fn(MembershipPrice $eMembershipPrice) => $eMembershipPrice['name'] === 'Tarif réduit')->first();

		$eMembershipRequestAccept = MembershipRequestLib::getById($eMembershipRequest['id']);
		$eMembershipRequestAccept['eConfiguration'] = $eConfiguration;
		$eMembershipRequestAccept['origin'] = NULL;
		MembershipRequestLib::prepareCollection(new \Collection([$eMembershipRequestAccept]), $eConfiguration);

		$panel = new MembershipRequestUi()->accept($eMembershipRequestAccept, $eConfiguration, 0, 1, new \Collection())->body;

		$this->assertEquals(2, preg_match_all('/<input(?=[^>]*type="radio")(?=[^>]*name="price")[^>]*>/', $panel, $radios), 'le panneau ne propose pas les deux tarifs du jour');
		$this->assertFalse(str_contains(implode('', $radios[0]), 'checked'), 'le panneau coche d\'office un tarif que le foyer n\'a pas choisi');

		$this->assertEquals([\FailAction::class, 'MembershipRequest::priceName.offered'], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]), 'le bureau accepte sans choisir de tarif');
		$this->assertEquals(MembershipRequest::WAITING, MembershipRequestLib::getById($eMembershipRequest['id'])['status'], 'l\'accord sans tarif a tranché la demande');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'price' => (string)$eMembershipPriceReduced['id']]), 'le bureau accepte au tarif réduit');

		$eMembership = MembershipLib::getById(MembershipRequestLib::getById($eMembershipRequest['id'])['membership']['id']);

		$this->assertEquals([9.0, 'Tarif réduit'], [$eMembership['amount'], $eMembership['priceName']], 'l\'adhésion ne prend pas le tarif que le bureau a choisi');

	}

	/**
	 * Le bug visé : la demande admet « 06.12.34.56.78 », la fiche client non, et le bureau ne peut plus
	 * accepter la demande qu'il lit.
	 */
	public function testAPhoneWrittenWithSignsOpensTheFiche(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		foreach([
			'zztest.points@example.org' => ['06.39.98.03.04', '06 39 98 03 04'],
			'zztest.tirets@example.org' => ['06-39 - 98/03/04', '06 39 98 03 04'],
			'zztest.indicatif@example.org' => [' +33 6.39.98.03.04 ', '+33 6 39 98 03 04'],
			// Une espace insécable, celle d'un numéro collé depuis une page
			'zztest.insecable@example.org' => ["06\u{00A0}39\u{00A0}98\u{00A0}03\u{00A0}04", '06 39 98 03 04']
		] as $email => [$phone, $phoneExpected]) {

			$eMembershipRequest = $this->receive($eStructure, ['email' => $email, 'phone' => $phone]);

			$this->assertEquals($phoneExpected, $eMembershipRequest['phone'], 'la demande ne garde pas les chiffres de « '.$phone.' » séparés par des espaces');
			$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]), 'le bureau ne peut pas accepter la demande qui a donné « '.$phone.' »');
			$this->assertEquals($phoneExpected, $this->customerPhone($eStructure, $eMembershipRequest), 'la fiche ne porte pas le numéro de la demande');

		}

	}

	/** Le bug visé : un texte, deux chiffres ou deux cents chiffres passent pour un numéro. */
	public function testAPhoneThatIsNotANumberIsRefusedOnItsField(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		foreach(['voir mon e-mail', '+33 (0)6 39 98 03 04', '06 39 98 03 04 poste 2', '06', '12345', '1234567890123456', str_repeat('0', 203), '0639+980304', '...'] as $phone) {
			$this->assertEquals([['MembershipRequest::phone.format', 'phone']], $this->refusals(['phone' => $phone]), 'le numéro « '.$phone.' » n\'est pas refusé sur son champ');
		}

		$this->assertTrue(str_contains(AlertUi::getError('MembershipRequest::phone.format') ?? '', '06 12 34 56 78'), 'le refus ne montre pas la forme attendue');
		$this->assertEquals(0, $this->countRequests($eStructure), 'une demande refusée est écrite');

		// Les deux bornes de l'intervalle passent, sans quoi les refus ci-dessus ne prouveraient rien.
		foreach(['zztest.court@example.org' => '123456', 'zztest.long@example.org' => '+123456789012345'] as $email => $phone) {
			$this->assertEquals($phone, $this->receive($eStructure, ['email' => $email, 'phone' => $phone])['phone'], 'le numéro « '.$phone.' » est refusé');
		}

	}

	/**
	 * Le foyer que l'AMAP connait déjà donne un numéro au formulaire : l'acceptation l'écrit sur sa fiche,
	 * et son panneau montre les deux quand ils diffèrent. Le bug visé : le numéro est demandé, puis perdu.
	 */
	public function testThePhoneOfTheRequestReachesTheKnownFiche(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$eConfiguration = $this->configure($eStructure, fields: []);

		foreach([
			// Le numéro de la fiche, celui de la demande, celui que la fiche garde, ce que le panneau en montre
			'zztest.sans@example.org' => [NULL, '06.39.98.03.04', '06 39 98 03 04', ['06 39 98 03 04']],
			'zztest.autre@example.org' => ['06 39 98 11 11', '06 39 98 22 22', '06 39 98 22 22', ['06 39 98 22 22', '06 39 98 11 11']],
			'zztest.meme@example.org' => ['0639983333', '06 39 98 33 33', '0639983333', []]
		] as $email => [$phoneBefore, $phone, $phoneAfter, $phonesPanel]) {

			$eCustomer = $this->createCustomer($eStructure, 'Adèle', $email);

			if($phoneBefore !== NULL) {
				$this->inStructure($eStructure, function() use($eCustomer, $phoneBefore) {
					$eCustomer['phone'] = $phoneBefore;
					\selling\CustomerLib::update($eCustomer, ['phone']);
				});
			}

			$eMembershipRequest = $this->receive($eStructure, ['firstName' => 'Adèle', 'email' => $email, 'phone' => $phone]);
			$eMembershipRequestPanel = $this->acceptPanel($eMembershipRequest);

			foreach([
				'le panneau' => new MembershipRequestUi()->accept($eMembershipRequestPanel, $eConfiguration, 1, 1, new \Collection()),
				'le panneau du lot' => $this->acceptCollectionPanel($eMembershipRequest)
			] as $name => $panel) {
				preg_match_all('/06[0-9 ]{8,12}/', strip_tags($panel->body), $matches);
				$this->assertEquals($phonesPanel, array_map(trim(...), $matches[0]), $name.' ne montre pas les numéros de '.$email);
			}

			$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]), 'témoin : le bureau n\'accepte pas la demande de '.$email);
			$this->assertEquals($eCustomer['id'], $this->customerOf($eMembershipRequest)['id'], 'témoin : la demande n\'est pas acceptée sur la fiche de '.$email);
			$this->assertEquals($phoneAfter, $this->customerPhone($eStructure, $eMembershipRequest), 'la fiche de '.$email.' ne porte pas le bon numéro');

		}

	}

	/** Le bug visé : « 9223372036854775807 personne » ou « -3 personne » se lisent chez le bureau. */
	public function testTheHouseholdIsCountedBetweenOneAndNinetyNine(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: [MembershipRequest::FIELD_ADDRESS, MembershipRequest::FIELD_HOUSEHOLD]);

		foreach(['-3', '100', '9223372036854775807', '99999999999999999999'] as $household) {
			$this->assertEquals([['MembershipRequest::fields.household', 'fields[household]']], $this->refusals(['fields' => ['household' => $household]]), 'un ménage de '.$household.' n\'est pas refusé sur son champ');
		}

		$this->assertTrue(str_contains(AlertUi::getError('MembershipRequest::fields.household') ?? '', '99'), 'le refus ne dit pas combien de personnes sont admises');
		$this->assertEquals(0, $this->countRequests($eStructure), 'une demande refusée est écrite');

		foreach(['zztest.seul@example.org' => '1', 'zztest.nombreux@example.org' => '99'] as $email => $household) {
			$this->assertEquals((int)$household, $this->receive($eStructure, ['email' => $email, 'fields' => ['household' => $household]])->getField(MembershipRequest::FIELD_HOUSEHOLD), 'un ménage de '.$household.' est refusé');
		}

	}

	/** Le bug visé : une adresse de trois mille caractères remplit la liste des demandes. */
	public function testTheAddressStaysTheLengthOfAnAddress(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: [MembershipRequest::FIELD_ADDRESS, MembershipRequest::FIELD_HOUSEHOLD]);

		$this->assertEquals([['MembershipRequest::fields.address', 'fields[address]']], $this->refusals(['fields' => ['address' => str_repeat('é', MembershipRequest::ADDRESS_MAX + 1)]]), 'l\'adresse trop longue n\'est pas refusée sur son champ');
		$this->assertTrue(str_contains(AlertUi::getError('MembershipRequest::fields.address') ?? '', (string)MembershipRequest::ADDRESS_MAX), 'le refus ne dit pas la longueur admise');

		$address = str_repeat('é', MembershipRequest::ADDRESS_MAX);

		$this->assertEquals($address, $this->receive($eStructure, ['fields' => ['address' => $address]])->getField(MembershipRequest::FIELD_ADDRESS), 'l\'adresse de la longueur admise est refusée');

	}

	/**
	 * Le panneau d'acceptation d'un foyer déjà connu le rattache à sa fiche, qu'une adhésion coure
	 * encore ou non : l'acceptation crée dans les deux cas une adhésion neuve, qui part au lendemain
	 * de l'échéance quand la précédente court encore.
	 */
	public function testTheAcceptPanelOfAKnownHouseholdHoldsWithOrWithoutAMembership(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$eConfiguration = $this->configure($eStructure, fields: []);

		$eCustomer = $this->createCustomer($eStructure, 'Adèle', 'zztest.adele@example.org');
		$eMembershipRequest = $this->receive($eStructure, ['firstName' => 'Adèle', 'email' => 'zztest.adele@example.org']);

		$eMembershipRequestPanel = $this->acceptPanel($eMembershipRequest);

		$this->assertEquals($eCustomer['id'], $eMembershipRequestPanel['customer']['id'], 'le foyer connu sans adhésion n\'est pas rattaché à sa fiche');

		$eMembership = MembershipLib::getNew($eStructure, $eCustomer);
		$eMembership['amount'] = NULL;
		[$eMembership['startAt'], $eMembership['endAt']] = MembershipLib::getDefaultPeriod($eConfiguration, $eCustomer, \Clock::date());

		MembershipLib::create($eMembership);

		$this->assertTrue(Membership::model()->whereCustomer($eCustomer)->whereStatus(Membership::VALID)->whereEndAt('>=', \Clock::date())->exists(), 'le décor ne pose pas d\'adhésion en cours, et le second cas ne prouve rien');

		$eMembershipRequestPanel = $this->acceptPanel($eMembershipRequest);

		$this->assertEquals($eCustomer['id'], $eMembershipRequestPanel['customer']['id'], 'le foyer connu dont l\'adhésion court n\'est pas rattaché à sa fiche');

	}

	public function testTheBureauRefusesWithOrWithoutAMessage(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, fields: []);

		$eMembershipRequest = $this->receive($eStructure);

		$action = $this->executePageAction('amap/membershipRequest:refuse', ['id' => $eMembershipRequest['id']], 'GET');
		$panel = new MembershipRequestUi()->refuse(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->e)->body;

		$this->assertTrue(str_contains($panel, '<b>Camille zzTest D3</b> recevra un e-mail lui annonçant que le bureau ne peut pas donner suite à sa demande.'), 'le panneau de refus tait l\'e-mail qui part à la personne');
		$this->assertTrue(str_contains($panel, 'Sans message, elle reçoit le refus sans explication.'), 'le panneau de refus ne dit pas ce que la personne reçoit sans message');
		$this->assertTrue(str_contains($panel, 'vous ne pourrez pas la rouvrir'), 'le panneau de refus ne dit pas que le refus est définitif');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doRefuse', [
			'id' => $eMembershipRequest['id'],
			'refusedReason' => 'Le collectif est complet cette saison.'
		]), 'le bureau refuse');

		$eMembershipRequest = MembershipRequestLib::getById($eMembershipRequest['id']);

		$this->assertEquals(MembershipRequest::REFUSED, $eMembershipRequest['status']);
		$this->assertEquals('Le collectif est complet cette saison.', $eMembershipRequest['refusedReason']);
		$this->assertTrue($eMembershipRequest['refusedAt'] !== NULL, 'la date du refus est écrite');
		$this->assertTrue($eMembershipRequest['customer']->empty(), 'et aucun client n\'est créé');

		$this->assertEquals([\FailAction::class, 'MembershipRequest::status.answered'], $this->executePage('amap/membershipRequest:doRefuse', ['id' => $eMembershipRequest['id']]), 'une demande tranchée ne se retranche pas, et le refus le dit par l\'alerte de la demande tranchée');

		$eMembershipRequestSilent = $this->receive($eStructure, ['email' => 'zztest.silence@example.org']);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doRefuse', ['id' => $eMembershipRequestSilent['id']]), 'un refus sans message passe');
		$this->assertEquals(NULL, MembershipRequestLib::getById($eMembershipRequestSilent['id'])['refusedReason']);

	}

	/**
	 * Une demande acceptée mène à la fiche de l'adhérent qu'elle a fait entrer.
	 */
	public function testAnAcceptedRequestLeadsToTheMember(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, fields: []);

		$eMembershipRequest = $this->receive($eStructure, ['firstName' => 'Louise', 'email' => 'zztest.louise@example.org']);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]), 'le bureau accepte');

		$eCustomer = MembershipRequestLib::getById($eMembershipRequest['id'])['customer'];

		$html = $this->screen(MembershipRequest::ACCEPTED);

		$this->assertTrue(str_contains($html, 'href="'.CustomerUi::url($eCustomer).'"'), 'la demande acceptée ne mène pas à la fiche de l\'adhérent');

	}

	/**
	 * Accepter la demande d'un foyer sans compte l'invite à en ouvrir un, sans `build()` sur l'invitation :
	 * son adresse s'enregistre en minuscules, celle que l'acceptation compare à l'adresse du compte.
	 */
	public function testAnAcceptedRequestInvitesInLowercase(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, fields: []);

		$eMembershipRequest = $this->receive($eStructure, ['firstName' => 'Louise', 'email' => 'ZZtest.G151.Demande@Example.org']);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]), 'le bureau accepte');

		$emails = \structure\Invite::model()
			->select('email')
			->whereStructure($eStructure)
			->whereEmail('zztest.g151.demande@example.org')
			->getColumn('email');

		$this->assertEquals(['zztest.g151.demande@example.org'], $emails, 'et l\'invitation du foyer est enregistrée en minuscules');

	}

	public function testTheDoorsOfTheBureauScreen(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, fields: []);

		$eMembershipRequest = $this->receive($eStructure);

		$this->assertEquals([\AmapAction::class, NULL], $this->executePage('ferme/'.$this->amap.'/demandes', [], 'GET'), 'le bureau lit sa file');

		$this->assertEquals([\NotExpectedAction::class, 'isAmap'], $this->executePage('ferme/'.$this->producer.'/demandes', [], 'GET'), 'une structure productrice n\'a pas de file de demandes');

		\user\ConnectionLib::setOnline($this->getUser($this->userProducer));

		$this->assertEquals([\NotAllowedAction::class, 'canManage'], $this->executePage('ferme/'.$this->amap.'/demandes', [], 'GET'), 'qui n\'administre pas l\'AMAP ne lit pas sa file');
		$this->assertEquals([\NotAllowedAction::class, 'canAccept'], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]), 'ni ne tranche une demande');

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		$this->configure($eStructure, features: []);

		// Sans formulaire, aucune demande n'arrive : l'écran se refuse comme le réglage du formulaire,
		// et son entrée quitte le menu des adhérents.
		$this->assertEquals(\NotExistsAction::class, $this->executePage('ferme/'.$this->amap.'/demandes', [], 'GET')[0], 'le formulaire éteint laisse l\'écran des demandes ouvert');
		$this->assertFalse(in_array('membershipRequest', \structure\MenuLib::getAmapGroupMenus($this->getStructure($this->amap))['amap-customer'], TRUE), 'le formulaire éteint laisse les demandes au menu');

		// Les quatre routes des réponses se ferment par l'état, comme l'écran, et la demande attend.
		$this->assertEquals([\NotExpectedAction::class, 'acceptAccept'], $this->executePage('amap/membershipRequest:accept', ['id' => $eMembershipRequest['id']], 'GET'), 'le formulaire éteint laisse ouvert le panneau d\'acceptation');
		$this->assertEquals([\NotExpectedAction::class, 'acceptRefuse'], $this->executePage('amap/membershipRequest:refuse', ['id' => $eMembershipRequest['id']], 'GET'), 'le formulaire éteint laisse ouvert le panneau de refus');
		$this->assertEquals([\NotExpectedAction::class, 'acceptAccept'], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]), 'le formulaire éteint laisse accepter');
		$this->assertEquals([\NotExpectedAction::class, 'acceptRefuse'], $this->executePage('amap/membershipRequest:doRefuse', ['id' => $eMembershipRequest['id']]), 'le formulaire éteint laisse refuser');
		$this->assertEquals(MembershipRequest::WAITING, MembershipRequestLib::getById($eMembershipRequest['id'])['status'], 'la demande ne reste pas en attente');

		$this->configure($eStructure, fields: []);

		$this->assertTrue(MembershipRequestLib::getById($eMembershipRequest['id'])->assertAccept(), 'le formulaire rallumé ne rend pas la demande au bureau');

		$this->assertTrue(in_array('membershipRequest', \structure\MenuLib::getAmapGroupMenus($this->getStructure($this->amap))['amap-customer'], TRUE), 'le formulaire allumé ne met pas les demandes au menu');

	}

	public function testTheBureauScreenShowsTheQueue(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, fields: []);

		$this->assertTrue(str_contains($this->screen(), MembershipRequestUi::urlPublicAbsolute($eStructure)), 'une file vide ne propose pas l\'adresse publique à partager');

		$this->receive($eStructure, ['firstName' => 'Adèle', 'email' => 'zztest.adele@example.org']);
		$eMembershipRequestRefused = $this->receive($eStructure, ['firstName' => 'Basile', 'email' => 'zztest.basile@example.org']);

		MembershipRequestLib::refuse($eMembershipRequestRefused);

		$this->assertEquals(['Adèle'], $this->getFirstNames(), 'la file ne montre pas la seule demande en attente');

		$html = $this->screen();

		$this->assertEquals(1, substr_count($html, '/amap/membershipRequest:accept?id='), 'un geste d\'acceptation par demande en attente');

		// Les deux gestes se comptent séparément parce qu'ils sont posés séparément : le refus est gardé
		// par `assertRefuse()` et non par le prédicat de l'acceptation, que rien n'oblige à rester son
		// jumeau. Comptés ensemble, une garde qui tomberait ne se verrait pas.
		$this->assertEquals(1, substr_count($html, '/amap/membershipRequest:refuse?id='), 'et un geste de refus, sous sa propre garde');

		$this->assertEquals(['Basile'], $this->getFirstNames(MembershipRequest::REFUSED), 'l\'onglet des refusées ne montre pas la seule demande refusée');

		$html = $this->screen(MembershipRequest::REFUSED);

		$this->assertFalse(str_contains($html, '/amap/membershipRequest:accept?id='), 'sans geste, la demande étant tranchée');
		$this->assertFalse(str_contains($html, '/amap/membershipRequest:refuse?id='), 'ni l\'un ni l\'autre');

	}

	public function testTwoRequestsOfTheSameHouseholdAreBroughtTogether(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, fields: [MembershipRequest::FIELD_ADDRESS]);

		$eMembershipRequestJulien = $this->receive($eStructure, ['firstName' => 'Julien', 'lastName' => 'zzTest Foyer', 'email' => 'zztest.julien@example.org', 'fields' => ['address' => "3 rue des Lilas\n69000 Lyon"]]);
		$this->receive($eStructure, ['firstName' => 'Clara', 'lastName' => 'ZZTEST FOYER', 'email' => 'zztest.clara@example.org', 'fields' => ['address' => '3, rue des lilas 69000 LYON']]);
		$this->receive($eStructure, ['firstName' => 'Marc', 'lastName' => 'zzTest Foyer', 'email' => 'zztest.marc@example.org', 'fields' => ['address' => '12 chemin Vert']]);
		$this->receive($eStructure, ['firstName' => 'Inès', 'lastName' => 'zzTest Voisine', 'email' => 'zztest.ines@example.org', 'fields' => ['address' => '12 chemin vert']]);
		$this->receive($eStructure, ['firstName' => 'Anatole', 'lastName' => 'zzTest Seul', 'email' => 'zztest.anatole@example.org', 'fields' => ['address' => '']]);

		// Une demande dont le lien de l'e-mail n'a pas été suivi, au nom et à l'adresse de Julien : le
		// bureau ne la voit pas, elle ne se nomme donc sous aucune autre.
		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathCreate(), $this->input(['firstName' => 'Rose', 'lastName' => 'zzTest Foyer', 'email' => 'zztest.rose@example.org', 'fields' => ['address' => '3 rue des Lilas 69000 Lyon']])), 'la demande de Rose est envoyée');

		$eMembershipRequestRose = $this->lastRequest($eStructure);

		$this->assertEquals(['Rose', NULL], [$eMembershipRequestRose['firstName'], $eMembershipRequestRose['confirmedAt']], 'elle attend la confirmation de son adresse');

		$cMembershipRequest = MembershipRequestLib::getByAmap($eStructure, MembershipRequest::WAITING);

		MembershipRequestLib::fillHouseholds($eStructure, $cMembershipRequest);

		$names = fn(\Collection $c) => $c->makeArray(fn(MembershipRequest $e) => $e['firstName']);
		$byFirstName = [];

		foreach($cMembershipRequest as $eMembershipRequest) {
			$byFirstName[$eMembershipRequest['firstName']] = [
				$names($eMembershipRequest['cMembershipRequestHousehold']),
				$names($eMembershipRequest['cMembershipRequestSameName']),
				$names($eMembershipRequest['cMembershipRequestSameAddress'])
			];
		}

		$this->assertEquals([['Clara'], ['Marc'], []], $byFirstName['Julien'], 'même nom et même adresse à la casse et à la ponctuation près, même nom ailleurs');
		$this->assertEquals([[], ['Julien', 'Clara'], ['Inès']], $byFirstName['Marc'], 'le nom seul, l\'adresse seule');
		$this->assertEquals([[], [], []], $byFirstName['Anatole'], 'une adresse vide ne rapproche personne');
		$this->assertFalse(str_contains(json_encode($byFirstName, JSON_UNESCAPED_UNICODE), 'Rose'), 'une demande non confirmée n\'est nommée sous aucune autre');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequestJulien['id']]), 'le bureau accepte Julien');

		$eCustomer = MembershipRequestLib::getById($eMembershipRequestJulien['id'])['customer'];

		$cMembershipRequest = MembershipRequestLib::getByAmap($eStructure, MembershipRequest::WAITING);

		MembershipRequestLib::fillHouseholds($eStructure, $cMembershipRequest);

		$eMembershipRequestClara = $cMembershipRequest->find(fn(MembershipRequest $eMembershipRequest) => $eMembershipRequest['firstName'] === 'Clara')->first();

		$this->assertEquals(
			[[MembershipRequest::ACCEPTED, $eCustomer['id']]],
			array_values($eMembershipRequestClara['cMembershipRequestHousehold']->makeArray(fn(MembershipRequest $eMembershipRequest) => [$eMembershipRequest['status'], $eMembershipRequest['customer']['id']])),
			'une demande acceptée ne se rapproche plus, ou ne mène pas à la fiche de l\'adhérent'
		);

		$this->assertEquals(\selling\Customer::ACTIVE, $eMembershipRequestClara['cMembershipRequestHousehold']->first()['customer']['status'], 'Julien est encore dans l\'AMAP');

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doRetire', ['id' => $eCustomer['id'], 'notify' => 0, 'origin' => '']), 'le bureau sort Julien de l\'AMAP');

		$cMembershipRequest = MembershipRequestLib::getByAmap($eStructure, MembershipRequest::WAITING);

		MembershipRequestLib::fillHouseholds($eStructure, $cMembershipRequest);

		$eMembershipRequestClara = $cMembershipRequest->find(fn(MembershipRequest $eMembershipRequest) => $eMembershipRequest['firstName'] === 'Clara')->first();

		$this->assertEquals(\selling\Customer::INACTIVE, $eMembershipRequestClara['cMembershipRequestHousehold']->first()['customer']['status'], 'Julien, sorti, se présente encore comme un adhérent');

	}

	/** Une personne revenue a deux demandes acceptées sous une même fiche : le bureau ne la lit qu'une fois, au plus près. */
	public function testAReturningMemberIsNamedOnceInTheHousehold(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, fields: [MembershipRequest::FIELD_ADDRESS]);

		$julien = fn(string $address) => ['firstName' => 'Julien', 'lastName' => 'zzTest Foyer', 'email' => 'zztest.julien@example.org', 'fields' => ['address' => $address]];

		$eMembershipRequestFirst = $this->receive($eStructure, $julien('3 rue des Lilas'));

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequestFirst['id']]), 'témoin : la première demande est refusée');

		$eCustomer = MembershipRequestLib::getById($eMembershipRequestFirst['id'])['customer'];

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/customer:doRetire', ['id' => $eCustomer['id'], 'notify' => 0, 'origin' => '']), 'témoin : la sortie est refusée');

		// Il revient sous une autre adresse : cette demande ne ressemble plus à celle de Clara que par le nom.
		$eMembershipRequestAgain = $this->receive($eStructure, $julien('12 chemin Vert'));

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequestAgain['id']]), 'témoin : la seconde demande est refusée');
		$this->assertTrue(MembershipRequestLib::getById($eMembershipRequestAgain['id'])['customer']->is($eCustomer), 'témoin : le retour a créé une autre fiche');

		$eMembershipRequestClara = $this->receive($eStructure, ['firstName' => 'Clara', 'lastName' => 'zzTest Foyer', 'email' => 'zztest.clara@example.org', 'fields' => ['address' => '3 rue des Lilas']]);
		$eMembershipRequestMarc = $this->receive($eStructure, ['firstName' => 'Marc', 'lastName' => 'zzTest Foyer', 'email' => 'zztest.marc@example.org', 'fields' => ['address' => '1 place Verte']]);

		$cMembershipRequest = MembershipRequestLib::getByAmap($eStructure, MembershipRequest::WAITING);

		MembershipRequestLib::fillHouseholds($eStructure, $cMembershipRequest);

		$named = function(MembershipRequest $e) use($cMembershipRequest, $eCustomer): array {

			$eMembershipRequest = $cMembershipRequest->find(fn(MembershipRequest $eMembershipRequest) => $eMembershipRequest->is($e))->first();

			return array_map(
				fn(string $property) => array_values($eMembershipRequest[$property]->find(fn(MembershipRequest $eMembershipRequestNamed) => $eMembershipRequestNamed['customer']->is($eCustomer))->getIds()),
				['cMembershipRequestHousehold', 'cMembershipRequestSameName', 'cMembershipRequestSameAddress']
			);

		};

		$this->assertEquals([[$eMembershipRequestFirst['id']], [], []], $named($eMembershipRequestClara), 'Clara habite avec Julien, qui se lit deux fois ou seulement par son nom');
		$this->assertEquals([[], [$eMembershipRequestAgain['id']], []], $named($eMembershipRequestMarc), 'Marc porte le nom de Julien, qui se lit deux fois ou par sa plus ancienne demande');

	}

	public function testTheSettingsPageWritesTheCapacity(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure, fields: []);

		$this->assertEquals([\FailAction::class, 'Configuration::formCapacity.check'], $this->executePage('amap/configuration:doUpdateFormCapacity', [
			'amap' => $this->amap,
			'formCapacity' => '0'
		]), 'zéro foyer n\'est pas une capacité');
		$this->assertTrue(AlertUi::getError('Configuration::formCapacity.check') !== NULL, 'et le refus a son message');

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('amap/configuration:doUpdateFormCapacity', [
			'amap' => $this->amap,
			'formCapacity' => '62'
		]), 'la capacité s\'enregistre');

		$this->assertEquals(62, ConfigurationLib::readByStructure($eStructure)['formCapacity']);

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('amap/configuration:doUpdateFormCapacity', [
			'amap' => $this->amap,
			'formCapacity' => ''
		]), 'et se vide');

		$this->assertEquals(NULL, ConfigurationLib::readByStructure($eStructure)['formCapacity']);

		$this->configure($eStructure, features: []);

		$this->assertEquals([\NotExpectedAction::class, 'acceptUpdateForm'], $this->executePage('amap/configuration:doUpdateFormField', [
			'amap' => $this->amap,
			'field' => MembershipRequest::FIELD_ADDRESS,
			'value' => '1'
		]), 'un collectif qui n\'a pas allumé le formulaire n\'en règle pas les champs');

	}

	/**
	 * L'écran de réglages pose les trois champs facultatifs en interrupteurs, et l'interrupteur rendu
	 * poste l'état contraire de celui du champ.
	 *
	 * Le tour complet plutôt qu'une écriture seule : c'est la paire écran/route qui a changé de forme,
	 * et un POST juste sur un écran qui ne le produit pas ne prouverait rien.
	 */
	public function testTheThreeFieldsAreSwitchesAndPassingOneToNoRemovesIt(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$html = $this->settingsScreen($this->configure($eStructure, fields: []));

		foreach(MembershipRequest::FIELDS as $field) {
			$this->assertEquals('1', self::getSwitch($html, ConfigurationUi::getFormFieldRowId($field)), $field.' : sur un collectif qui n\'a rien ouvert, son geste ne l\'allume pas');
		}

		foreach(MembershipRequest::FIELDS as $field) {

			$this->assertEquals([\ViewAction::class, NULL], $this->executePage('amap/configuration:doUpdateFormField', [
				'amap' => $this->amap,
				'field' => $field,
				'value' => '1'
			]), $field.' passe à oui');

		}

		$this->assertEquals(MembershipRequest::FIELDS, ConfigurationLib::readByStructure($eStructure)['formFields'], 'et la liste les porte tous les trois');

		$html = $this->settingsScreen(ConfigurationLib::readByStructure($eStructure));

		foreach(MembershipRequest::FIELDS as $field) {
			$this->assertEquals('0', self::getSwitch($html, ConfigurationUi::getFormFieldRowId($field)), $field.' : allumé, son geste ne l\'éteint pas');
		}

		$this->executePage('amap/configuration:doUpdateFormField', [
			'amap' => $this->amap,
			'field' => MembershipRequest::FIELD_CHARTER,
			'value' => '0'
		]);

		$this->assertEquals([MembershipRequest::FIELD_ADDRESS, MembershipRequest::FIELD_HOUSEHOLD], ConfigurationLib::readByStructure($eStructure)['formFields'], 'le champ passé à non sort de la liste, et ses voisins y restent');

		$html = $this->settingsScreen(ConfigurationLib::readByStructure($eStructure));

		$this->assertEquals('1', self::getSwitch($html, ConfigurationUi::getFormFieldRowId(MembershipRequest::FIELD_CHARTER)), 'et son geste le rallume');
		$this->assertEquals('0', self::getSwitch($html, ConfigurationUi::getFormFieldRowId(MembershipRequest::FIELD_ADDRESS)), 'sans toucher à ses voisins');

	}

	/** L'écran des réglages du formulaire, rendu sur les réglages donnés. */
	private function settingsScreen(Configuration $eConfiguration): string {
		return new ConfigurationUi()->getFormForm($this->getStructure($this->amap), $eConfiguration);
	}

	/** La valeur que poste le geste de l'interrupteur que porte la rangée. */
	private static function getSwitch(string $html, string $rowId): ?string {

		if(preg_match('#id="'.$rowId.'".*?<(?:a|button) ([^>]*)>#s', $html, $match) === 0) {
			return NULL;
		}

		preg_match('#post-value="([^"]*)"#', $match[1], $value);

		return $value[1] ?? NULL;

	}

	private function pathForm(): string {
		return 'amap/'.$this->amap.'/adherer';
	}

	/** Ce que la page du formulaire public prépare. */
	private function formData(): \stdClass {

		$action = $this->executePageAction($this->pathForm(), [], 'GET');

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

	}

	/** Le formulaire public, rendu sur ce que sa page prépare. */
	private function form(\structure\Structure $eStructure): string {

		$data = $this->formData();

		return new MembershipRequestUi()->getForm($data->eStructure, $data->eConfiguration, $data->e);

	}

	/** Les prénoms des demandes que l'écran du bureau prépare pour un onglet. */
	private function getFirstNames(?string $tab = NULL): array {

		$action = $this->executePageAction('ferme/'.$this->amap.'/demandes', ($tab === NULL) ? [] : ['tab' => $tab], 'GET');

		$cMembershipRequest = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->cMembershipRequest;

		return array_values($cMembershipRequest->makeArray(fn(MembershipRequest $eMembershipRequest) => $eMembershipRequest['firstName']));

	}

	/** Les refus du formulaire public posté avec ces champs, chacun avec le champ où il s'affiche. */
	private function refusals(array $fields): array {

		$action = $this->executePageAction($this->pathCreate(), $this->input($fields));

		if($action instanceof \FailAction === FALSE) {
			return [];
		}

		return array_map(fn(array $fail) => [$fail[1], $fail[3]], $action->getFailWatch()->get());

	}

	private function customerOf(MembershipRequest $eMembershipRequest): \selling\Customer {
		return MembershipRequestLib::getById($eMembershipRequest['id'], ['customer'])['customer'];
	}

	/** Le numéro que porte la fiche née de la demande, ou qui l'a reçue. */
	private function customerPhone(\structure\Structure $eStructure, MembershipRequest $eMembershipRequest): ?string {
		return $this->inStructure($eStructure, fn() => \selling\CustomerLib::getById($this->customerOf($eMembershipRequest)['id'])['phone']);
	}

	/** Le panneau du lot, rendu sur ce que sa page prépare. */
	private function acceptCollectionPanel(MembershipRequest $eMembershipRequest): \Panel {

		$action = $this->executePageAction('amap/membershipRequest:acceptCollection', ['ids' => [$eMembershipRequest['id']]], 'GET');
		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		return new MembershipRequestUi()->acceptCollection($data->c, $data->cMembershipRequest, $data->c->first()['eConfiguration'], $data->households, 1);

	}

	private function countRequests(\structure\Structure $eStructure): int {

		return MembershipRequest::model()
			->whereAmap($eStructure)
			->count();

	}

	/** La demande telle que la lecture `accept` de la page la prépare pour son panneau. */
	private function acceptPanel(MembershipRequest $eMembershipRequest): MembershipRequest {

		$e = MembershipRequestLib::getById($eMembershipRequest['id'])->merge(['origin' => NULL]);

		MembershipRequestLib::prepareCollection(new \Collection([$e]), ConfigurationLib::readByStructure($e['amap']));

		return $e;

	}

}
?>
