<?php
namespace amap;

require_once __DIR__.'/../../../base/mail/test/RefusedMailFixture.php';

/**
 * La confirmation d'adresse d'une demande d'adhésion, et l'entrée dans l'AMAP qui la suit.
 *
 * Ce qui s'y prouve :
 *
 * 1. une demande envoyée porte un jeton et attend sa confirmation : le bureau ne la voit pas, ne la
 *    compte pas et ne peut ni l'accepter ni la refuser ;
 * 2. le lien confirme une fois, se rejoue sans rien changer, et ne confirme plus rien passé le délai
 *    du collectif ni sur un jeton inconnu ;
 * 3. le renvoi part pour la session qui a envoyé la demande et pour elle seule, jamais deux fois dans
 *    la minute, trois fois au plus dans l'heure par adresse, et toujours avec le même lien ; une redemande à une adresse en attente renvoie le lien
 *    de sa demande et la donne à la session, ou la réécrit quand le lien a expiré ;
 * 4. la purge efface les demandes non confirmées dont le lien a expiré, et seulement elles ;
 * 5. la page qui suit l'envoi est la même qu'un compte existe ou non, propose le renvoi et ne porte
 *    jamais le jeton ; la réponse entière, scripts et feuilles compris, ne dit pas qu'un e-mail est
 *    parti, au formulaire comme au renvoi ;
 * 6. l'accueil du compte qui a fait la demande montre l'attente, puis l'entrée, qui rattache le compte
 *    et mène à l'accueil de l'AMAP ; l'e-mail d'acceptation mène au même endroit, et un autre compte y
 *    apprend avec lequel entrer, sauf le compte que le bureau a invité, renvoyé à son invitation, dont
 *    l'acceptation mène à l'accueil de l'AMAP, à l'écran comme dans le courriel ; le lien d'une demande
 *    tranchée dit l'acceptation ou le refus ; un foyer que le bureau sort avant qu'il soit entré n'est
 *    plus invité à entrer ;
 * 7. la page de réglages écrit le délai du lien et refuse zéro ;
 * 8. le compte vérifié qui poste sa propre adresse, la casse mise à part, l'a déjà confirmée : sa
 *    demande arrive au bureau sans lien, remplace une demande non confirmée de l'adresse, et ne
 *    double ni une demande confirmée ni l'avis au bureau ; un compte non vérifié, un compte vérifié
 *    qui poste une autre adresse et un visiteur passent par le lien, et aucun d'eux ne lit
 *    « transmise » sur une adresse déjà confirmée ;
 * 9. la page qui suit la demande arrivée au bureau, par le lien comme par le compte, sait si l'AMAP
 *    est complète au moment où elle s'affiche, pour y dire l'attente d'une place ;
 * 10. le compte vérifié dont la demande attend le bureau retrouve le formulaire sur ses réponses, sans
 *     pouvoir en changer l'adresse ; un visiteur, un compte non vérifié et un autre compte n'en voient
 *     rien, ni personne d'une demande non confirmée ou déjà tranchée ;
 * 11. son nouvel envoi change la même demande, qui garde sa date, sans second avis au bureau, et la
 *     page dit la modification ; ce que le formulaire ne demande plus garde sa réponse ;
 * 12. le bureau qui accepte depuis un panneau ouvert avant la modification, une demande ou plusieurs,
 *     écrit la fiche et l'adhésion sur les réponses que la demande porte alors ; le tarif qu'il a choisi
 *     au panneau ne cède pas en silence à celui que le foyer a choisi depuis ;
 * 13. le formulaire rouvert puis envoyé quand le bureau a répondu, ou sans le compte qui l'a ouvert, est
 *     refusé sans rien écrire.
 *
 * Aucun courriel ne part : `SendLib::send()` rend la main en dev pour une adresse hors de
 * `MailSetting::$devSendOnly`, et les adresses du décor sont en example.org. Un e-mail ne s'y lit
 * donc qu'à ce qu'il laisse sur la demande : le lien de confirmation par `token` et `sentAt`, l'avis
 * au bureau par la demande confirmée qu'il accompagne, écrite une seule fois. Le point 11 compte les
 * avis enregistrés : `countNotices()` ouvre l'adresse du bureau et ferme les requêtes HTTP.
 *
 * Décor : `MembershipRequestFixtureTest`, qui ouvre et annule la transaction de chaque méthode.
 *
 * Lancement : dev/test package=amap file=MembershipRequestConfirm
 */
class MembershipRequestConfirmTest extends MembershipRequestFixtureTest {

	use \mail\RefusedMailFixture;

	/** Les adresses auxquelles un cas renvoie l'e-mail, dont `setUp()` et `tearDown()` effacent le compte. */
	const EMAILS_RESENT = [
		self::EMAIL_EMPLOYEE,
		'zztest.attente@example.org',
		'zztest.autre-session@example.org',
		'zztest.basile@example.org',
		'zztest.camille@example.org',
		'zztest.confirmee@example.org',
		'zztest.inconnue@example.org',
		'zztest.inconnue.avec@example.org',
		'zztest.inconnue.sans@example.org',
	];

	public function setUp(): void {

		parent::setUp();

		$this->clearResends();

	}

	public function tearDown(): void {

		\session\SessionLib::delete(MembershipRequestLib::getSessionKey($this->getStructure($this->amap)));
		\session\SessionLib::delete(MembershipRequestLib::getSessionKeySentAt($this->getStructure($this->amap)));
		\session\SessionLib::delete(MembershipRequestLib::getSessionKeyEmail($this->getStructure($this->amap)));

		$this->clearResends();

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		parent::tearDown();

	}

	/** Les renvois se comptent dans Redis, hors de la transaction : le compte d'une passe retiendrait la suivante. */
	private function clearResends(): void {

		foreach(self::EMAILS_RESENT as $email) {
			\user\ThrottleLib::clear('mail-resend', MembershipRequestLib::getResendSubject($email, 'button'));
			\user\ThrottleLib::clear('mail-resend', MembershipRequestLib::getResendSubject($email, 'form'));
		}

	}

	public function testARequestWaitsForItsAddressBeforeReachingTheBureau(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$eMembershipRequest = $this->submit($eStructure, ['firstName' => 'Firmin']);

		$this->assertEquals(30, strlen((string)$eMembershipRequest['token']), 'la demande porte le jeton de son lien');
		$this->assertTrue($eMembershipRequest['sentAt'] !== NULL, 'et l\'heure de son envoi');
		$this->assertEquals(NULL, $eMembershipRequest['confirmedAt'], 'elle n\'est pas confirmée');

		$this->assertFalse(in_array($eMembershipRequest['id'], $this->bureauRequestIds()), 'le bureau ne la voit pas');
		$this->assertEquals(0, MembershipRequestLib::getCounts($eStructure)[MembershipRequest::WAITING], 'et ne la compte pas');

		$this->assertEquals([\NotExpectedAction::class, 'acceptAccept'], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]), 'il ne peut pas l\'accepter');
		$this->assertEquals([\NotExpectedAction::class, 'acceptRefuse'], $this->executePage('amap/membershipRequest:doRefuse', ['id' => $eMembershipRequest['id']]), 'ni la refuser');

		$this->assertEquals([\AmapBaseAction::class, NULL], $this->executePage($this->pathConfirm(), ['token' => $eMembershipRequest['token']], 'GET'), 'le lien de l\'e-mail se suit');

		$eMembershipRequestConfirmed = MembershipRequestLib::getById($eMembershipRequest['id']);

		$this->assertTrue($eMembershipRequestConfirmed['confirmedAt'] !== NULL, 'et confirme l\'adresse');
		$this->assertTrue(in_array($eMembershipRequest['id'], $this->bureauRequestIds()), 'le bureau voit désormais la demande');
		$this->assertEquals(1, MembershipRequestLib::getCounts($eStructure)[MembershipRequest::WAITING], 'et la compte');
		$this->assertTrue($eMembershipRequestConfirmed->acceptAccept(), 'il peut la trancher');

		$this->assertEquals([\AmapBaseAction::class, NULL], $this->executePage($this->pathConfirm(), ['token' => $eMembershipRequest['token']], 'GET'), 'le lien se suit une seconde fois');
		$this->assertEquals($eMembershipRequestConfirmed['confirmedAt'], MembershipRequestLib::getById($eMembershipRequest['id'])['confirmedAt'], 'sans rien changer à la confirmation');

	}

	public function testAnUnknownOrExpiredLinkConfirmsNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$eMembershipRequest = $this->submit($eStructure);

		$action = $this->executePageAction($this->pathConfirm(), ['token' => str_repeat('0', 30)], 'GET');

		$this->assertEquals(\AmapBaseAction::class, get_class($action), 'un jeton inconnu rend une page');
		$this->assertTrue($this->getData($action)->e->empty(), 'qui ne trouve aucune demande');

		$this->setClock(date('Y-m-d H:i:s', strtotime($eMembershipRequest['createdAt'].' +8 days')));

		$action = $this->executePageAction($this->pathConfirm(), ['token' => $eMembershipRequest['token']], 'GET');

		$this->assertTrue($this->getData($action)->e->empty(), 'passé les 7 jours du collectif, le lien ne trouve plus rien');
		$this->assertEquals(NULL, MembershipRequestLib::getById($eMembershipRequest['id'])['confirmedAt'], 'et ne confirme rien');

		$this->setClock(date('Y-m-d H:i:s', strtotime($eMembershipRequest['createdAt'].' +6 days')));

		$action = $this->executePageAction($this->pathConfirm(), ['token' => $eMembershipRequest['token']], 'GET');

		$this->assertTrue($this->getData($action)->e->notEmpty(), 'dans le délai, le lien trouve la demande');
		$this->assertTrue(MembershipRequestLib::getById($eMembershipRequest['id'])['confirmedAt'] !== NULL, 'et la confirme');

	}

	public function testTheResendIsBoundToTheSessionAndToTheMinute(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$eMembershipRequest = $this->submit($eStructure);

		$this->setClock(date('Y-m-d H:i:s', strtotime($eMembershipRequest['sentAt'].' +10 seconds')));

		$this->assertEquals([\FailAction::class, 'MembershipRequest::resendTooSoon'], $this->executePage($this->pathResend(), []), 'dans la minute, le renvoi est refusé');
		$this->assertTrue(AlertUi::getError('MembershipRequest::resendTooSoon') !== NULL, 'avec son message');

		$resentAt = date('Y-m-d H:i:s', strtotime($eMembershipRequest['sentAt'].' +61 seconds'));
		$this->setClock($resentAt);

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathResend(), []), 'passé la minute, le renvoi part');

		$eMembershipRequestResent = MembershipRequestLib::getById($eMembershipRequest['id']);

		$this->assertEquals($resentAt, $eMembershipRequestResent['sentAt'], 'et retient l\'heure de l\'envoi');
		$this->assertEquals($eMembershipRequest['token'], $eMembershipRequestResent['token'], 'avec le même lien');

		\session\SessionLib::delete(MembershipRequestLib::getSessionKey($eStructure));

		$this->setClock(date('Y-m-d H:i:s', strtotime($resentAt.' +5 minutes')));

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathResend(), []), 'une autre session reçoit la même réponse');
		$this->assertEquals($resentAt, MembershipRequestLib::getById($eMembershipRequest['id'])['sentAt'], 'et rien ne part');

	}

	public function testARedemandOnAWaitingAddressSendsItsOwnLinkAgain(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$emailBasile = 'zztest.basile@example.org';

		$eMembershipRequestBasile = $this->submit($eStructure, ['firstName' => 'Basile', 'email' => $emailBasile]);
		$eMembershipRequestCapucine = $this->submit($eStructure, ['firstName' => 'Capucine', 'email' => 'zztest.capucine@example.org']);

		$this->assertEquals($eMembershipRequestCapucine['id'], $this->getSessionRequest($eStructure), 'la session tient la dernière demande envoyée');

		$redemandAt = date('Y-m-d H:i:s', strtotime($eMembershipRequestCapucine['sentAt'].' +2 minutes'));
		$this->setClock($redemandAt);

		$this->submit($eStructure, ['firstName' => 'Basile', 'email' => $emailBasile]);

		$eMembershipRequestBasileAgain = MembershipRequestLib::getById($eMembershipRequestBasile['id']);

		$this->assertEquals(1, $this->countByEmail($eStructure, $emailBasile), 'une redemande à une adresse en attente n\'écrit pas de seconde demande');
		$this->assertEquals($redemandAt, $eMembershipRequestBasileAgain['sentAt'], 'elle renvoie le lien de la demande en attente');
		$this->assertEquals($eMembershipRequestBasile['token'], $eMembershipRequestBasileAgain['token'], 'le même lien');
		$this->assertEquals($eMembershipRequestBasile['id'], $this->getSessionRequest($eStructure), 'et la session qui tenait une autre demande tient désormais celle de cette adresse');

		$this->setClock(date('Y-m-d H:i:s', strtotime($redemandAt.' +10 seconds')));

		$this->assertEquals([\FailAction::class, 'MembershipRequest::resendTooSoon'], $this->executePage($this->pathResend(), []), 'le renvoi qui suit reste sous la borne de la minute');

		$resentAt = date('Y-m-d H:i:s', strtotime($redemandAt.' +2 minutes'));
		$this->setClock($resentAt);

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathResend(), []), 'passé la minute, le renvoi part');
		$this->assertEquals($resentAt, MembershipRequestLib::getById($eMembershipRequestBasile['id'])['sentAt'], 'vers l\'adresse que la page affiche');
		$this->assertEquals($eMembershipRequestCapucine['sentAt'], MembershipRequestLib::getById($eMembershipRequestCapucine['id'])['sentAt'], 'et jamais vers celle d\'une autre demande');

		\session\SessionLib::delete(MembershipRequestLib::getSessionKey($eStructure));

		$this->setClock(date('Y-m-d H:i:s', strtotime($resentAt.' +10 seconds')));

		$this->submit($eStructure, ['firstName' => 'Basile', 'email' => $emailBasile]);

		$this->assertEquals($resentAt, MembershipRequestLib::getById($eMembershipRequestBasile['id'])['sentAt'], 'depuis une session neuve, dans la minute, rien ne repart');
		$this->assertEquals($eMembershipRequestBasile['id'], $this->getSessionRequest($eStructure), 'mais la session tient la demande');

		\session\SessionLib::delete(MembershipRequestLib::getSessionKey($eStructure));

		$redemandFreshAt = date('Y-m-d H:i:s', strtotime($resentAt.' +2 minutes'));
		$this->setClock($redemandFreshAt);

		$this->submit($eStructure, ['firstName' => 'Basile', 'email' => $emailBasile]);

		$this->assertEquals($redemandFreshAt, MembershipRequestLib::getById($eMembershipRequestBasile['id'])['sentAt'], 'passé la minute, la redemande depuis une session neuve renvoie le lien');
		$this->assertEquals($eMembershipRequestBasile['id'], $this->getSessionRequest($eStructure), 'et la session tient la demande');

		$this->setClock(date('Y-m-d H:i:s', strtotime($eMembershipRequestBasile['createdAt'].' +8 days')));

		$this->submit($eStructure, ['firstName' => 'Basile', 'email' => $emailBasile]);

		$eMembershipRequestBasileNew = $this->lastRequest($eStructure);

		$this->assertTrue(MembershipRequestLib::getById($eMembershipRequestBasile['id'])->empty(), 'le lien expiré, la demande s\'efface');
		$this->assertEquals($emailBasile, $eMembershipRequestBasileNew['email'], 'et se réécrit');
		$this->assertEquals(1, $this->countByEmail($eStructure, $emailBasile), 'seule');
		$this->assertTrue($eMembershipRequestBasileNew['token'] !== $eMembershipRequestBasile['token'], 'avec un lien neuf');
		$this->assertEquals(NULL, $eMembershipRequestBasileNew['confirmedAt'], 'à confirmer');
		$this->assertEquals($eMembershipRequestBasileNew['id'], $this->getSessionRequest($eStructure), 'que la session tient');

	}

	/**
	 * Un renvoi forgé juste après le formulaire répond de la même façon quelle que soit l'adresse : une
	 * réponse qui varierait dirait à qui essaie une liste lesquelles ont une demande chez ce collectif.
	 */
	public function testTheResendRightAfterTheFormSaysNothingOfTheAddress(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$emailWaiting = 'zztest.attente@example.org';
		$emailConfirmed = 'zztest.confirmee@example.org';

		$this->submit($eStructure, ['email' => $emailWaiting]);
		$eMembershipRequestConfirmed = $this->submit($eStructure, ['email' => $emailConfirmed]);
		$this->confirm($eMembershipRequestConfirmed);

		$submittedAt = date('Y-m-d H:i:s', strtotime($eMembershipRequestConfirmed['sentAt'].' +5 minutes'));

		foreach([
			'pour une adresse inconnue' => 'zztest.inconnue@example.org',
			'pour une demande non confirmée' => $emailWaiting,
			'pour une demande confirmée en attente' => $emailConfirmed
		] as $case => $email) {

			\session\SessionLib::delete(MembershipRequestLib::getSessionKey($eStructure));

			$this->setClock($submittedAt);
			$this->submit($eStructure, ['email' => $email]);

			$this->setClock(date('Y-m-d H:i:s', strtotime($submittedAt.' +10 seconds')));

			$this->assertEquals([\FailAction::class, 'MembershipRequest::resendTooSoon'], $this->executePage($this->pathResend(), []), 'le renvoi dans la minute qui suit le formulaire est refusé, '.$case);

			$submittedAt = date('Y-m-d H:i:s', strtotime($submittedAt.' +5 minutes'));

		}

		$this->assertEquals($eMembershipRequestConfirmed['sentAt'], MembershipRequestLib::getById($eMembershipRequestConfirmed['id'])['sentAt'], 'la demande confirmée garde l\'heure de son dernier envoi réel');

	}

	/**
	 * Trois renvois par heure et par adresse, chacun à une minute du précédent, qu'un e-mail parte ou non.
	 * Sans plafond, un visiteur qui saisit l'adresse d'un tiers lui en envoie un par minute.
	 */
	public function testTheResendsOfAnHourAreCountedTheSameForEveryAddress(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$emails = [
			'inconnue' => 'zztest.inconnue@example.org',
			'en attente' => 'zztest.attente@example.org',
			'confirmée' => 'zztest.confirmee@example.org'
		];

		$this->submit($eStructure, ['email' => $emails['en attente']]);
		$eMembershipRequestConfirmed = $this->submit($eStructure, ['email' => $emails['confirmée']]);
		$this->confirm($eMembershipRequestConfirmed);

		$at = strtotime($eMembershipRequestConfirmed['sentAt'].' +5 minutes');

		$sent = [\ViewAction::class, NULL];
		$tooSoon = [\FailAction::class, 'MembershipRequest::resendTooSoon'];
		$throttled = [\FailAction::class, 'MembershipRequest::resendThrottled'];

		foreach($emails as $case => $email) {

			$this->setClock(date('Y-m-d H:i:s', $at));
			$this->submit($eStructure, ['email' => $email]);

			$answers = [];

			// Le second renvoi se tente dix secondes après le premier, puis à la minute.
			foreach([61, 71, 122, 183, 244] as $delay) {
				$this->setClock(date('Y-m-d H:i:s', $at + $delay));
				$answers[] = $this->executePage($this->pathResend(), []);
			}

			$this->assertEquals([$sent, $tooSoon, $sent, $sent, $throttled], $answers, 'les renvois à une adresse '.$case);

			if($case !== 'confirmée') {
				$this->assertEquals($at + 183, strtotime(MembershipRequestLib::getById($this->getSessionRequest($eStructure))['sentAt']), 'le dernier e-mail part au troisième renvoi, adresse '.$case);
			}

			// La session neuve d'un visiteur qui ressaisit la même adresse, la casse mise à part.
			\session\SessionLib::delete(MembershipRequestLib::getSessionKey($eStructure));
			\session\SessionLib::delete(MembershipRequestLib::getSessionKeySentAt($eStructure));
			\session\SessionLib::delete(MembershipRequestLib::getSessionKeyEmail($eStructure));

			$this->setClock(date('Y-m-d H:i:s', $at + 400));
			$this->submit($eStructure, ['email' => ucfirst($email)]);
			$this->setClock(date('Y-m-d H:i:s', $at + 500));

			$this->assertEquals($throttled, $this->executePage($this->pathResend(), []), 'une session neuve garde le plafond, adresse '.$case);

			$at += 600;

		}

		$this->assertEquals($eMembershipRequestConfirmed['sentAt'], MembershipRequestLib::getById($eMembershipRequestConfirmed['id'])['sentAt'], 'rien ne part vers une adresse confirmée');
		$this->assertTrue(AlertUi::getError('MembershipRequest::resendThrottled') !== NULL, 'le plafond a son message');

	}

	/**
	 * Le formulaire reposté sur une demande en attente en renvoie l'e-mail trois fois par heure au plus. Au
	 * plafond la page reste la même, et le bouton garde ses trois renvois.
	 */
	public function testTheFormPostedAgainIsCappedWithoutSayingIt(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$email = 'zztest.attente@example.org';
		$eMembershipRequest = $this->submit($eStructure, ['email' => $email]);

		$at = strtotime($eMembershipRequest['sentAt']);

		$sent = [];
		$answers = [];

		foreach([61, 122, 183, 244] as $delay) {
			$this->setClock(date('Y-m-d H:i:s', $at + $delay));
			$answers[] = $this->answer($this->pathCreate(), 'doCreate', $this->input(['email' => $email]));
			$sent[] = strtotime(MembershipRequestLib::getById($eMembershipRequest['id'])['sentAt']) - $at;
		}

		$this->assertEquals([61, 122, 183, 183], $sent, 'trois e-mails repartent, pas le quatrième');
		$this->assertEquals(1, count(array_unique($answers)), 'la page est la même à chaque envoi');

		$resends = [];

		foreach([305, 366, 427] as $delay) {
			$this->setClock(date('Y-m-d H:i:s', $at + $delay));
			$resends[] = $this->executePage($this->pathResend(), []);
		}

		$this->assertEquals(array_fill(0, 3, [\ViewAction::class, NULL]), $resends, 'le bouton garde ses trois renvois');
		$this->assertEquals($at + 427, strtotime(MembershipRequestLib::getById($eMembershipRequest['id'])['sentAt']), 'qui partent');

	}

	/** Un e-mail parti d'une autre session dans la minute ne repart pas, et la réponse ne le dit pas. */
	public function testAnEmailSentFromAnotherSessionIsNotSaid(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$email = 'zztest.autre-session@example.org';
		$eMembershipRequest = $this->submit($eStructure, ['email' => $email]);

		$sentAt = date('Y-m-d H:i:s', strtotime($eMembershipRequest['sentAt'].' +60 seconds'));

		// Sans `build()` : l'envoi de l'autre session, dont il ne reste que l'heure.
		MembershipRequest::model()->update($eMembershipRequest, ['sentAt' => $sentAt]);

		$this->setClock(date('Y-m-d H:i:s', strtotime($sentAt.' +10 seconds')));

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathResend(), []), 'la réponse est celle d\'un renvoi parti');

		$this->assertEquals($sentAt, MembershipRequestLib::getById($eMembershipRequest['id'])['sentAt'], 'et rien ne part');

	}

	/**
	 * La réponse entière, avec les feuilles et les scripts que la requête a demandés, est la même quelle
	 * que soit l'adresse. Une demande confirmée ne renvoie pas d'e-mail : ce que l'e-mail des autres
	 * adresses demanderait la désignerait. Le bandeau d'e-mail ne se joue pas ici, son adresse étant fixe
	 * en dev (`MailStructureUi::getBannerUrl()`).
	 */
	public function testTheWholeAnswerSaysNothingOfTheAddress(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		$eConfiguration = $this->configure($eStructure, fields: []);

		$emailWaiting = 'zztest.attente@example.org';
		$emailConfirmed = 'zztest.confirmee@example.org';

		$eMembershipRequestWaiting = $this->submit($eStructure, ['email' => $emailWaiting]);
		$eMembershipRequestConfirmed = $this->submit($eStructure, ['email' => $emailConfirmed]);
		$this->confirm($eMembershipRequestConfirmed);

		$submittedAt = date('Y-m-d H:i:s', strtotime($eMembershipRequestConfirmed['sentAt'].' +5 minutes'));

		foreach([
			'sans logo' => NULL,
			'avec logo' => \media\UtilLib::generateHash().'p'.'#000000'.'001'
		] as $case => $logo) {

			// Sans `build()` ni téléversement : l'e-mail ne tire du logo que l'adresse de l'image.
			\structure\Structure::model()->update($eStructure, ['logo' => $logo]);
			$this->forgetSeed();

			$eMembershipRequestMail = new MembershipRequest(['amap' => $this->getStructure($this->amap), 'eConfiguration' => $eConfiguration] + $eMembershipRequestWaiting->getArrayCopy());

			$this->assertEquals($logo !== NULL, str_contains(implode(MembershipRequestUi::getConfirmMail($eMembershipRequestMail)), '/structure-logo/'), $case.' : témoin, le logo dans l\'e-mail de confirmation');

			$answers = [];

			foreach([
				'inconnue' => 'zztest.inconnue.'.($logo === NULL ? 'sans' : 'avec').'@example.org',
				'en attente' => $emailWaiting,
				'confirmée' => $emailConfirmed
			] as $address => $email) {

				\session\SessionLib::delete(MembershipRequestLib::getSessionKey($eStructure));

				$this->setClock($submittedAt);
				$answers['formulaire'][$address] = str_replace($email, 'ADRESSE', $this->answer($this->pathCreate(), 'doCreate', $this->input(['email' => $email])));

				$this->setClock(date('Y-m-d H:i:s', strtotime($submittedAt.' +2 minutes')));
				$answers['renvoi'][$address] = $this->answer($this->pathResend(), '/amap/{id@int}/adherer/:doResend', []);

				$submittedAt = date('Y-m-d H:i:s', strtotime($submittedAt.' +5 minutes'));

			}

			foreach($answers as $gesture => $answersByAddress) {

				$this->assertEquals($answersByAddress['confirmée'], $answersByAddress['inconnue'], $case.', '.$gesture.' : une adresse inconnue reçoit la même réponse qu\'une adresse confirmée');
				$this->assertEquals($answersByAddress['confirmée'], $answersByAddress['en attente'], $case.', '.$gesture.' : une demande non confirmée reçoit la même réponse qu\'une adresse confirmée');

			}

		}

		$eMembershipRequestWaiting = MembershipRequestLib::getById($eMembershipRequestWaiting['id']);
		$eMembershipRequestConfirmedNow = MembershipRequestLib::getById($eMembershipRequestConfirmed['id']);

		$this->assertTrue($eMembershipRequestWaiting['sentAt'] > $eMembershipRequestConfirmed['sentAt'], 'témoin, l\'e-mail de la demande non confirmée est reparti');
		$this->assertEquals($eMembershipRequestConfirmed['sentAt'], $eMembershipRequestConfirmedNow['sentAt'], 'et celui de la demande confirmée, non');

	}

	public function testTheLinkOfARefusedRequestSaysTheRefusal(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$eMembershipRequest = $this->receive($eStructure);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doRefuse', [
			'id' => $eMembershipRequest['id'],
			'refusedReason' => 'Le collectif est complet cette saison.'
		]), 'le bureau refuse');

		$html = $this->renderConfirm($eMembershipRequest['token']);

		$this->assertTrue(str_contains($html, 'Le bureau n\'a pas retenu votre demande d\'adhésion'), 'le lien d\'une demande refusée dit le refus');
		$this->assertFalse(str_contains($html, 'ne vaut plus'), 'et ne se dit pas périmé');
		$this->assertFalse(str_contains($html, MembershipRequestUi::urlPublic($eStructure)), 'ni n\'invite à refaire la demande');

		$html = $this->renderConfirm(str_repeat('0', 30));

		$this->assertTrue(str_contains($html, 'ne vaut plus'), 'un lien faux se dit périmé');

	}

	public function testThePurgeErasesExpiredUnconfirmedRequestsOnly(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$eMembershipRequestUnconfirmed = $this->submit($eStructure, ['email' => 'zztest.sans-suite@example.org']);
		$eMembershipRequestConfirmed = $this->receive($eStructure, ['email' => 'zztest.confirmee@example.org']);

		$this->setClock(date('Y-m-d H:i:s', strtotime($eMembershipRequestUnconfirmed['createdAt'].' +6 days')));

		MembershipRequestLib::purgeUnconfirmed();

		$this->assertTrue(MembershipRequestLib::getById($eMembershipRequestUnconfirmed['id'])->notEmpty(), 'dans le délai, la demande non confirmée reste');

		$this->setClock(date('Y-m-d H:i:s', strtotime($eMembershipRequestUnconfirmed['createdAt'].' +8 days')));

		MembershipRequestLib::purgeUnconfirmed();

		$this->assertTrue(MembershipRequestLib::getById($eMembershipRequestUnconfirmed['id'])->empty(), 'passé le délai, elle s\'efface');
		$this->assertTrue(MembershipRequestLib::getById($eMembershipRequestConfirmed['id'])->notEmpty(), 'la demande confirmée reste, aussi vieille soit-elle');

	}

	public function testTheSentPageNamesTheAddressAndOffersTheResend(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$actionAccount = $this->executePageAction($this->pathCreate(), $this->input(['email' => self::EMAIL_PRODUCER]));
		$actionNone = $this->executePageAction($this->pathCreate(), $this->input(['email' => 'zztest.sans-compte@example.org']));

		$uiMembershipRequest = new MembershipRequestUi();

		$sentAccount = $uiMembershipRequest->getSent($eStructure, $this->getData($actionAccount)->e);
		$sentNone = $uiMembershipRequest->getSent($eStructure, $this->getData($actionNone)->e);

		$this->assertEquals(
			str_replace(self::EMAIL_PRODUCER, 'adresse', $sentAccount),
			str_replace('zztest.sans-compte@example.org', 'adresse', $sentNone),
			'la même page, l\'adresse mise à part, qu\'un compte existe ou non'
		);

		$html = html_entity_decode($sentNone, ENT_QUOTES);

		$this->assertTrue(str_contains($html, '/amap/'.$this->amap.'/adherer/:doResend'), 'la page ne propose pas le renvoi');
		$this->assertTrue(str_contains($html, 'data-delay="'.MembershipRequest::RESEND_DELAY.'"'), 'grisé le temps que le serveur refuse');

		$this->assertFalse(str_contains($sentNone, $this->lastRequest($eStructure)['token']), 'le jeton ne va jamais dans la page');

	}

	public function testTheHomeCardWaitsThenLetsTheAccountEnter(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$eUserEmployee = $this->getUser($this->userEmployee);
		$eUserProducer = $this->getUser($this->userProducer);

		$this->assertTrue(\selling\CustomerLib::getByEmailAndStructure(self::EMAIL_EMPLOYEE, $eStructure)->empty(), 'le décor ne connaît pas encore ce foyer dans l\'AMAP');

		$this->submit($eStructure, ['email' => self::EMAIL_EMPLOYEE]);

		$this->assertEquals('', $this->customerSpace($eUserEmployee), 'une demande non confirmée ne fait aucune carte');

		$this->confirm($this->lastRequest($eStructure));

		$cMembershipRequest = MembershipRequestLib::getByUser($eUserEmployee);

		$this->assertEquals(1, $cMembershipRequest->count(), 'la demande confirmée fait une carte');
		$this->assertEquals('', $this->customerSpace($eUserProducer), 'sur le seul compte de l\'adresse');

		$html = $this->customerSpace($eUserEmployee);

		$this->assertFalse(str_contains($html, HomeUi::urlEnter($eStructure)), 'sans entrée tant que le bureau n\'a pas accepté');

		$eMembershipRequest = $this->lastRequest($eStructure);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]), 'le bureau accepte');

		$eMembershipRequest = MembershipRequestLib::getById($eMembershipRequest['id']);

		$this->assertTrue(\selling\CustomerInviteLib::getByCustomer(\selling\CustomerLib::getById($eMembershipRequest['customer']['id']))->empty(), 'l\'adresse a un compte : aucune invitation n\'en double l\'entrée');

		// Ce que l'acceptation a posé avant d'envoyer l'e-mail, que la relecture ne porte pas.
		$eMembershipRequest['hasAccount'] = TRUE;

		$mail = implode('', MembershipRequestUi::getAcceptedMail($eMembershipRequest));

		$this->assertTrue(str_contains($mail, \Lime::getUrl().HomeUi::urlEnter($eStructure)), 'l\'e-mail d\'acceptation mène à l\'entrée');

		$eMembershipRequestNamed = clone $eMembershipRequest;
		$eMembershipRequestNamed['firstName'] = 'D\'Or & Cie';
		$eMembershipRequestNamed['eConfiguration'] = ConfigurationLib::readByStructure($eStructure);

		$mails = [
			'de confirmation' => MembershipRequestUi::getConfirmMail($eMembershipRequestNamed),
			'd\'acceptation' => MembershipRequestUi::getAcceptedMail($eMembershipRequestNamed)
		];

		$eMembershipRequestNamed['hasAccount'] = FALSE;
		$mails['d\'acceptation sans compte'] = MembershipRequestUi::getAcceptedMail($eMembershipRequestNamed);

		foreach($mails as $case => [, $text]) {
			$this->assertTrue(str_contains($text, 'D\'Or & Cie'), 'la version texte de l\'e-mail '.$case.' porte le prénom échappé pour le HTML');
		}

		$html = $this->customerSpace($eUserEmployee);

		$this->assertTrue(str_contains($html, HomeUi::urlEnter($eStructure)), 'la carte mène désormais à l\'entrée');

		$data = $this->loadCustomerSpace($eUserEmployee);
		// Écrites hors des Lib, qui n'inviteraient pas une fiche déjà rattachée à un compte : le filtre ne
		// lit que le lien entre l'invitation et la fiche, et le cas veut précisément ce lien.
		$cInvite = new \Collection();

		foreach([$eMembershipRequest['customer'], new \selling\Customer()] as $eCustomerInvited) {

			$eInvite = new \structure\Invite([
				'structure' => $eStructure,
				'type' => \structure\Invite::CUSTOMER,
				'key' => 'test-'.uniqid(),
				'status' => \structure\Invite::PENDING,
				'used' => 0
			]);

			\structure\Invite::model()->insert($eInvite);

			if($eCustomerInvited->notEmpty()) {

				$eCustomerInvite = new \selling\CustomerInvite([
					'structure' => $eStructure,
					'invite' => $eInvite,
					'customer' => $eCustomerInvited
				]);

				\selling\CustomerInvite::model()->insert($eCustomerInvite);

			}

			$cInvite[$eInvite['id']] = $eInvite;

		}

		$this->assertEquals(1, \main\CustomerSpaceLib::filterInvites($cInvite, $data->customerSpace)->count(), 'l\'accueil n\'offre pas une invitation à la fiche que la carte rattache, et garde les autres');

		// Le foyer reclique ensuite sur son lien, qui accepterait ces invitations sans adresse
		foreach($cInvite as $eInvite) {
			\structure\InviteLib::delete($eInvite);
		}

		$html = $this->clickConfirmAgain($eStructure, $eMembershipRequest);

		$this->assertTrue(str_contains($html, HomeUi::urlEnter($eStructure)), 'le foyer qui reclique sur son lien après l\'acceptation trouve l\'entrée');

		\user\ConnectionLib::setOnline($eUserProducer);

		$this->assertEquals(\AmapBaseAction::class, get_class($this->executePageAction(substr(HomeUi::urlEnter($eStructure), 1), [], 'GET')), 'un autre compte reçoit une page');
		$this->assertTrue(\selling\CustomerLib::getById($eMembershipRequest['customer']['id'])['user']->empty(), 'et n\'entre pas à sa place');

		$html = $this->renderView(substr(HomeUi::urlEnter($eStructure), 1), 'amap/membershipRequest', '/amap/{id@int}/entrer');

		$this->assertFalse(str_contains($html, self::EMAIL_EMPLOYEE), 'la page montre l\'adresse du foyer accepté à un autre compte');
		$this->assertTrue(str_contains($html, '/user/log:out'), 'et lui propose de changer de compte');

		\user\ConnectionLib::setOnline($eUserEmployee);

		$action = $this->executePageAction(substr(HomeUi::urlEnter($eStructure), 1), [], 'GET');

		$this->assertEquals(\RedirectAction::class, get_class($action), 'l\'entrée redirige');
		$this->assertEquals(HomeUi::url($eStructure), new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action), 'vers l\'accueil de l\'AMAP');
		$this->assertEquals($eUserEmployee['id'], \selling\CustomerLib::getById($eMembershipRequest['customer']['id'])['user']['id'], 'et rattache le compte à la fiche du foyer');
		$this->assertTrue(MembershipRequestLib::getByUser($eUserEmployee)->empty(), 'la carte a fait son office');

	}

	public function testAHouseholdTakenOutBeforeEnteringIsNoLongerInvitedIn(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$eUserEmployee = $this->getUser($this->userEmployee);

		$this->submit($eStructure, ['email' => self::EMAIL_EMPLOYEE]);
		$this->confirm($this->lastRequest($eStructure));

		$eMembershipRequest = $this->lastRequest($eStructure);
		$this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]);

		$this->assertTrue(str_contains($this->customerSpace($eUserEmployee), HomeUi::urlEnter($eStructure)), 'témoin : la demande acceptée ne mène pas à l\'entrée');

		$eCustomer = MembershipRequestLib::getById($eMembershipRequest['id'])['customer'];

		$this->executePage('amap/customer:doRetire', ['id' => $eCustomer['id']]);

		$this->assertEquals(\selling\Customer::INACTIVE, \selling\CustomerLib::getById($eCustomer['id'])['status'], 'témoin : le foyer n\'est pas sorti de l\'AMAP');
		$this->assertEquals('', $this->customerSpace($eUserEmployee), 'un foyer sorti de l\'AMAP est encore invité à y entrer');

		$this->executePage('amap/customer:doRestore', ['id' => $eCustomer['id']]);

		$this->assertTrue(str_contains($this->customerSpace($eUserEmployee), HomeUi::urlEnter($eStructure)), 'un foyer réintégré ne retrouve pas l\'entrée');

	}

	/**
	 * L'adhérent que le bureau a inscrit et invité lui-même n'a pas de demande : l'entrée le renvoie à
	 * son invitation, qu'il accepte de lui-même, au lieu de lui dire que son compte n'est pas le bon.
	 */
	public function testAnInvitedAccountIsSentToItsInvitation(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$path = substr(HomeUi::urlEnter($eStructure), 1);

		$eUserEmployee = $this->getUser($this->userEmployee);

		$eCustomer = $this->createCustomer($eStructure, 'Ines', self::EMAIL_EMPLOYEE);
		$eCustomerElsewhere = $this->createCustomer($this->getStructure($this->producer), 'Ines', self::EMAIL_EMPLOYEE);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('selling/customerInvite:doCreate', ['customer' => $eCustomerElsewhere['id'], 'email' => self::EMAIL_EMPLOYEE]), 'une autre structure invite la même adresse');

		\user\ConnectionLib::setOnline($eUserEmployee);

		$this->assertEquals([\AmapBaseAction::class, NULL], $this->executePage($path, [], 'GET'), 'l\'invitation d\'une autre structure n\'ouvre pas l\'entrée de l\'AMAP');

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		$eInviteMember = new \structure\Invite([
			'structure' => $eStructure,
			'type' => \structure\Invite::MEMBER,
			'memberRole' => \structure\RoleLib::getOne($eStructure, 'producer'),
			'email' => self::EMAIL_EMPLOYEE,
			'notifyEmail' => FALSE
		]);

		\structure\InviteLib::create($eInviteMember);

		\user\ConnectionLib::setOnline($eUserEmployee);

		$this->assertEquals([\AmapBaseAction::class, NULL], $this->executePage($path, [], 'GET'), 'une invitation à un rôle de l\'AMAP n\'est pas celle d\'un adhérent');

		// Une invitation en cours à la même adresse ferait refuser celle de l'adhérent comme doublon.
		\structure\InviteLib::delete($eInviteMember);

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('selling/customerInvite:doCreate', ['customer' => $eCustomer['id'], 'email' => self::EMAIL_EMPLOYEE]), 'le bureau invite l\'adhérent');

		$eInvite = \selling\CustomerInviteLib::getByCustomer($eCustomer);

		\user\ConnectionLib::setOnline($eUserEmployee);

		$this->assertEquals($eInvite->getLink(), $this->redirection($path, [], 'GET'), 'le compte invité est renvoyé à son invitation');
		$this->assertTrue(\selling\CustomerLib::getById($eCustomer['id'])['user']->empty(), 'sans que l\'entrée l\'accepte à sa place');

		\user\ConnectionLib::setOnline($this->getUser($this->userProducer));

		$this->assertEquals([\AmapBaseAction::class, NULL], $this->executePage($path, [], 'GET'), 'un autre compte apprend toujours avec lequel entrer');

	}

	/**
	 * L'invitation acceptée rattache le compte à la fiche de l'adhérent, et l'accueil qui suit mène à
	 * l'AMAP, où ce compte entre désormais.
	 */
	public function testAnAcceptedInvitationLeadsToTheAmap(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$eUserEmployee = $this->getUser($this->userEmployee);

		$eCustomer = $this->createCustomer($eStructure, 'Ines', self::EMAIL_EMPLOYEE);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('selling/customerInvite:doCreate', ['customer' => $eCustomer['id'], 'email' => self::EMAIL_EMPLOYEE]), 'le bureau invite l\'adhérent');

		$eInvite = \selling\CustomerInviteLib::getByCustomer($eCustomer);

		\user\ConnectionLib::setOnline($eUserEmployee);

		$welcome = '/structure/invite:welcome?key='.$eInvite['key'];

		$this->assertEquals($welcome, $this->redirection('structure/invite:doJoin', ['key' => $eInvite['key']]), 'l\'adhérent accepte son invitation');

		$eCustomer = \selling\CustomerLib::getById($eCustomer['id']);

		$this->assertEquals($eUserEmployee['id'], $eCustomer['user']['id'], 'son compte porte désormais la fiche');
		$this->assertTrue($eCustomer->acceptAmapHome(), 'qui ouvre l\'accueil de l\'AMAP');

		$html = $this->renderRoute($welcome);

		$this->assertTrue(str_contains($html, 'href="'.HomeUi::url($eStructure).'"'), 'l\'accueil qui suit l\'acceptation mène à l\'AMAP');

		[, , $mail] = \structure\InviteUi::getAcceptCustomerMail(\structure\InviteLib::getByKey($eInvite['key'], onlyPending: FALSE), $eUserEmployee);

		$this->assertTrue(str_contains($mail, 'href="'.\Lime::getUrl().HomeUi::url($eStructure).'"'), 'le courriel d\'acceptation mène au même endroit');

	}

	public function testAnAddressWithoutAccountKeepsItsInvitation(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$eMembershipRequest = $this->receive($eStructure, ['email' => 'zztest.sans-compte@example.org']);

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]), 'le bureau accepte');

		$eMembershipRequest = MembershipRequestLib::getById($eMembershipRequest['id']);

		$this->assertTrue(\selling\CustomerInviteLib::getByCustomer(\selling\CustomerLib::getById($eMembershipRequest['customer']['id']))->notEmpty(), 'sans compte, l\'invitation à le créer part');

		$eMembershipRequest['hasAccount'] = FALSE;

		$mail = implode('', MembershipRequestUi::getAcceptedMail($eMembershipRequest));

		$this->assertTrue(str_contains($mail, 'second e-mail'), 'et l\'e-mail d\'acceptation l\'annonce');

		$html = $this->clickConfirmAgain($eStructure, $eMembershipRequest);

		$this->assertTrue(str_contains($html, 'invitation reçue'), 'le foyer qui reclique sur son lien après l\'acceptation apprend que l\'invitation l\'attend');
		$this->assertFalse(str_contains($html, HomeUi::urlEnter($eStructure)), 'sans entrée, faute de compte');

	}

	public function testTheSettingsPageWritesTheConfirmDays(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$this->assertEquals([\FailAction::class, 'Configuration::formConfirmDays.check'], $this->executePage('amap/configuration:doUpdateFormConfirmDays', [
			'amap' => $this->amap,
			'formConfirmDays' => '0'
		]), 'zéro jour n\'est pas un délai');
		$this->assertTrue(AlertUi::getError('Configuration::formConfirmDays.check') !== NULL, 'et le refus a son message');

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage('amap/configuration:doUpdateFormConfirmDays', [
			'amap' => $this->amap,
			'formConfirmDays' => '14'
		]), 'le délai s\'enregistre');

		$this->assertEquals(14, ConfigurationLib::readByStructure($eStructure)['formConfirmDays']);
		$this->assertTrue(AlertUi::getSuccess('Configuration::formConfirmDaysUpdated') !== NULL, 'avec son message de succès');

	}

	public function testAVerifiedAccountSendsItsRequestStraightToTheBureau(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: [], emailForm: TRUE);

		$this->connectEmployee(TRUE);

		$action = $this->executePageAction($this->pathCreate(), $this->input(['firstName' => 'Salomé', 'email' => mb_strtoupper(self::EMAIL_EMPLOYEE)]));

		$eMembershipRequest = $this->lastRequest($eStructure);

		$this->assertEquals(1, $this->countByEmail($eStructure, self::EMAIL_EMPLOYEE), 'la demande est écrite');
		$this->assertTrue($eMembershipRequest['confirmedAt'] !== NULL, 'confirmée dès la réception, la casse de l\'adresse mise à part');
		$this->assertEquals([NULL, NULL], [$eMembershipRequest['token'], $eMembershipRequest['sentAt']], 'sans lien à suivre ni e-mail de confirmation');
		$this->assertTrue($this->getData($action)->e['confirmedAt'] !== NULL, 'la page qui suit l\'envoi lit la confirmation');
		$this->assertEquals($eMembershipRequest['id'], $this->getSessionRequest($eStructure), 'la session tient la demande');

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		$this->assertTrue(in_array($eMembershipRequest['id'], $this->bureauRequestIds()), 'le bureau voit la demande');
		$this->assertEquals(1, MembershipRequestLib::getCounts($eStructure)[MembershipRequest::WAITING], 'et la compte');

	}

	public function testAnUnverifiedAccountOrAnotherAddressGoesThroughTheLink(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: [], emailForm: TRUE);

		foreach([
			'compte non vérifié, son adresse' => [FALSE, self::EMAIL_EMPLOYEE],
			'compte vérifié, une autre adresse' => [TRUE, 'zztest.autre-adresse@example.org'],
		] as $case => [$verified, $email]) {

			$this->connectEmployee($verified);

			$action = $this->executePageAction($this->pathCreate(), $this->input(['firstName' => 'Salomé', 'email' => $email]));

			$eMembershipRequest = $this->lastRequest($eStructure);

			$this->assertEquals($email, $eMembershipRequest['email'], 'la demande est écrite ('.$case.')');
			$this->assertEquals(NULL, $eMembershipRequest['confirmedAt'], 'elle attend sa confirmation ('.$case.')');
			$this->assertEquals(30, strlen((string)$eMembershipRequest['token']), 'elle porte le jeton de son lien ('.$case.')');
			$this->assertTrue($eMembershipRequest['sentAt'] !== NULL, 'que l\'e-mail de confirmation envoie ('.$case.')');
			$this->assertEquals(NULL, $this->getData($action)->e['confirmedAt'], 'la page qui suit l\'envoi demande de confirmer ('.$case.')');

			\user\ConnectionLib::setOnline($this->getUser(self::USER));

			$this->assertFalse(in_array($eMembershipRequest['id'], $this->bureauRequestIds()), 'le bureau ne voit pas la demande ('.$case.')');

		}

	}

	public function testAVerifiedAccountReplacesAnUnconfirmedRequestOfItsAddress(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: [], emailForm: TRUE);

		$eMembershipRequestUnconfirmed = $this->submit($eStructure, ['firstName' => 'Salomé', 'email' => self::EMAIL_EMPLOYEE]);
		$eMembershipRequestElsewhere = $this->submit($eStructure, ['firstName' => 'Salomé', 'email' => 'zztest.ailleurs@example.org']);

		$this->assertEquals($eMembershipRequestElsewhere['id'], $this->getSessionRequest($eStructure), 'témoin : la session tient une demande sous une autre adresse');

		$this->connectEmployee(TRUE);

		$eMembershipRequest = $this->submit($eStructure, ['firstName' => 'Salomé', 'email' => self::EMAIL_EMPLOYEE]);

		$this->assertEquals(1, $this->countByEmail($eStructure, self::EMAIL_EMPLOYEE), 'une seule demande sous l\'adresse');
		$this->assertTrue(MembershipRequestLib::getById($eMembershipRequestUnconfirmed['id'])->empty(), 'la demande non confirmée s\'efface');
		$this->assertTrue($eMembershipRequest['confirmedAt'] !== NULL, 'la neuve est confirmée');
		$this->assertEquals($eMembershipRequest['id'], MembershipRequestLib::getBySession($eStructure, ConfigurationLib::readByStructure($eStructure))['id'], 'la session la tient, et non la demande antérieure');

		$this->setClock(date('Y-m-d H:i:s', strtotime($eMembershipRequestElsewhere['sentAt'].' +5 minutes')));

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathResend(), []), 'le renvoi qui suit répond comme d\'habitude');
		$this->assertEquals($eMembershipRequestElsewhere['sentAt'], MembershipRequestLib::getById($eMembershipRequestElsewhere['id'])['sentAt'], 'et ne vise pas la demande antérieure de la session');

	}

	public function testAConfirmedAddressStaysWaitingForWhoDoesNotProveIt(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: [], emailForm: TRUE);

		$eMembershipRequestConfirmed = $this->receive($eStructure, ['firstName' => 'Salomé', 'email' => self::EMAIL_EMPLOYEE]);

		$this->assertTrue($eMembershipRequestConfirmed['confirmedAt'] !== NULL, 'témoin : une demande confirmée attend sous l\'adresse');

		foreach([
			'visiteur' => fn() => \user\ConnectionLib::setOnline(new \user\User()),
			'compte non vérifié' => fn() => $this->connectEmployee(FALSE),
		] as $case => $connect) {

			$connect();

			$action = $this->executePageAction($this->pathCreate(), $this->input(['firstName' => 'Autre', 'phone' => '0639980099', 'email' => self::EMAIL_EMPLOYEE]));

			$this->assertEquals(NULL, $this->getData($action)->e['confirmedAt'], 'la page ne dit pas l\'adresse confirmée ('.$case.')');
			$this->assertTrue($this->getData($action)->e['eMembershipRequestWaiting']->empty(), 'la page dit qu\'une demande attendait ('.$case.')');
			$this->assertEquals(1, $this->countByEmail($eStructure, self::EMAIL_EMPLOYEE), 'aucune demande de plus ('.$case.')');

			$eMembershipRequest = MembershipRequestLib::getById($eMembershipRequestConfirmed['id']);

			$this->assertEquals(['Salomé', $eMembershipRequestConfirmed['phone']], [$eMembershipRequest['firstName'], $eMembershipRequest['phone']], 'l\'envoi change la demande de quelqu\'un d\'autre ('.$case.')');

		}

	}

	public function testAVerifiedAccountPostingAgainKeepsItsRequest(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: [], emailForm: TRUE);

		$this->connectEmployee(TRUE);

		$eMembershipRequest = $this->submit($eStructure, ['firstName' => 'Salomé', 'email' => self::EMAIL_EMPLOYEE]);

		$this->assertTrue($eMembershipRequest['confirmedAt'] !== NULL, 'témoin : la première demande du compte est confirmée');

		$this->setClock(date('Y-m-d H:i:s', strtotime($eMembershipRequest['confirmedAt'].' +2 minutes')));

		$action = $this->executePageAction($this->pathCreate(), $this->input(['firstName' => 'Salomé', 'email' => self::EMAIL_EMPLOYEE]));

		$this->assertEquals(1, $this->countByEmail($eStructure, self::EMAIL_EMPLOYEE), 'aucune demande de plus');
		$this->assertEquals($eMembershipRequest['id'], $this->lastRequest($eStructure)['id'], 'la même demande attend');
		$this->assertEquals($eMembershipRequest['confirmedAt'], $this->getData($action)->e['confirmedAt'], 'la page qui suit l\'envoi lit sa confirmation');
		$this->assertEquals($eMembershipRequest['id'], $this->getSessionRequest($eStructure), 'que la session tient');

	}

	public function testTheFormReopensOnTheAnswersOfTheWaitingRequest(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		[, $eMembershipPriceReduced, , $eMethodTransfer] = $this->configureMembership($eStructure, [MembershipRequest::FIELD_ADDRESS, MembershipRequest::FIELD_HOUSEHOLD]);

		$this->connectEmployee(TRUE);

		$eMembershipRequest = $this->submit($eStructure, [
			'firstName' => 'Salomé',
			'lastName' => 'zzTest Reprise',
			'email' => self::EMAIL_EMPLOYEE,
			'phone' => '0639980011',
			'fields' => ['address' => '3 rue des Lilas', 'household' => '4'],
			'price' => (string)$eMembershipPriceReduced['id'],
			'method' => (string)$eMethodTransfer['id']
		]);

		$this->setClock(date('Y-m-d H:i:s', strtotime($eMembershipRequest['createdAt'].' +3 days')));

		$data = $this->formData();

		$this->assertEquals($eMembershipRequest['id'], $data->e['eMembershipRequestWaiting']['id'], 'la page ne trouve pas la demande qui attend');
		$this->assertEquals(['Salomé', 'zzTest Reprise', $eMembershipRequest['phone']], [$data->e['firstName'], $data->e['lastName'], $data->e['phone']], 'l\'identité n\'est pas celle de la demande');

		$form = new MembershipRequestUi()->getForm($data->eStructure, $data->eConfiguration, $data->e);

		$this->assertTrue(str_contains($form, \util\DateUi::numeric($eMembershipRequest['createdAt'], \util\DateUi::DATE)), 'le formulaire ne dit pas de quand date la demande');
		$this->assertTrue(str_contains($form, '3 rue des Lilas'), 'l\'adresse postale déjà donnée manque');
		$this->assertEquals('4', $this->getInputs($form, 'fields[household]')[0]['value'], 'le nombre de personnes déjà donné manque');

		$emails = $this->getInputs($form, 'email');

		$this->assertEquals([['hidden', self::EMAIL_EMPLOYEE]], array_map(fn(array $input) => [$input['type'], $input['value']], $emails), 'l\'adresse qui désigne la demande se change au formulaire');

		$this->assertEquals([(string)$eMembershipPriceReduced['id']], $this->getChecked($form, 'price'), 'le tarif coché n\'est pas celui de la demande');
		$this->assertEquals([(string)$eMethodTransfer['id']], $this->getChecked($form, 'method'), 'le moyen coché n\'est pas celui de la demande');

		// Le bureau a renommé le tarif de la demande depuis.
		MembershipPriceLib::synchronize($eStructure, new \Collection([
			new MembershipPrice(['amap' => $eStructure, 'name' => 'zzTarif plein', 'amount' => 25.0]),
			new MembershipPrice(['amap' => $eStructure, 'name' => 'zzTarif solidaire', 'amount' => 12.0])
		]));
		$this->forgetSeed();

		$data = $this->formData();

		$this->assertEquals('zzTarif réduit', $data->e['priceName'], 'témoin : la demande ne porte plus son tarif');
		$this->assertEquals([(string)MembershipPriceLib::getByAmap($eStructure)->first()['id']], $this->getChecked(new MembershipRequestUi()->getForm($data->eStructure, $data->eConfiguration, $data->e), 'price'), 'le tarif de la demande n\'est plus proposé, et le premier n\'est pas coché');

	}

	public function testOnlyItsOwnerReopensAWaitingRequest(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		\user\ConnectionLib::setOnline(new \user\User());

		$eMembershipRequest = $this->submit($eStructure, ['firstName' => 'Salomé', 'email' => self::EMAIL_EMPLOYEE, 'phone' => '0639980011']);

		$this->connectEmployee(TRUE);

		$this->assertTrue($this->formData()->e['eMembershipRequestWaiting']->empty(), 'une demande non confirmée se rouvre, que n\'importe qui a pu écrire');

		$this->confirm($eMembershipRequest);
		$this->connectEmployee(TRUE);

		$this->assertEquals($eMembershipRequest['id'], $this->formData()->e['eMembershipRequestWaiting']['id'] ?? NULL, 'témoin : la demande confirmée ne se rouvre pas pour son auteur');

		$eUserOther = $this->getUser(self::USER);

		if($this->assertDecorPresent($eUserOther->isVerified(), 'un autre compte à l\'adresse vérifiée') === FALSE) {
			return;
		}

		foreach([
			'visiteur' => fn() => \user\ConnectionLib::setOnline(new \user\User()),
			'compte non vérifié' => fn() => $this->connectEmployee(FALSE),
			'autre compte vérifié' => fn() => \user\ConnectionLib::setOnline($eUserOther),
		] as $case => $connect) {

			$connect();

			$data = $this->formData();

			$this->assertTrue($data->e['eMembershipRequestWaiting']->empty(), 'la demande se rouvre ('.$case.')');
			$this->assertFalse(str_contains(new MembershipRequestUi()->getForm($data->eStructure, $data->eConfiguration, $data->e), $eMembershipRequest['phone']), 'le formulaire montre le téléphone de la demande ('.$case.')');

		}

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		$this->assertEquals([\ReloadAction::class, NULL], $this->executePage('amap/membershipRequest:doRefuse', ['id' => $eMembershipRequest['id'], 'refusedReason' => '']), 'témoin : le bureau ne refuse pas la demande');

		$this->connectEmployee(TRUE);

		$this->assertTrue($this->formData()->e['eMembershipRequestWaiting']->empty(), 'une demande déjà tranchée se rouvre');

	}

	public function testSendingAgainChangesTheWaitingRequest(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$eStructure = $this->getStructure($this->amap);

		[$eMembershipPriceFull, $eMembershipPriceReduced, $eMethodCheck, $eMethodTransfer] = $this->configureMembership($eStructure, [MembershipRequest::FIELD_ADDRESS, MembershipRequest::FIELD_HOUSEHOLD]);

		// Le voisin de file, à l'adresse que le décor poste par défaut.
		$eMembershipRequestOther = $this->receive($eStructure, [
			'firstName' => 'Firmin',
			'price' => (string)$eMembershipPriceFull['id'],
			'method' => (string)$eMethodCheck['id']
		]);

		$this->connectEmployee(TRUE);

		$input = $this->input([
			'firstName' => 'Salomé',
			'email' => self::EMAIL_EMPLOYEE,
			'phone' => '0639980011',
			'fields' => ['address' => '3 rue des Lilas', 'household' => '4'],
			'price' => (string)$eMembershipPriceFull['id'],
			'method' => (string)$eMethodCheck['id']
		]);

		[$action, $notices] = $this->countNotices($eStructure, fn() => $this->executePageAction($this->pathCreate(), $input));

		$this->assertEquals(1, $notices, 'témoin : le bureau n\'est pas prévenu de la première demande');
		$this->assertTrue($this->getData($action)->e['eMembershipRequestWaiting']->empty(), 'la première demande se dit modifiée');
		$this->assertTrue(str_contains(new MembershipRequestUi()->getSent($eStructure, $this->getData($action)->e), 'est transmise au bureau'), 'la première demande ne se dit pas transmise');

		$eMembershipRequest = $this->lastRequest($eStructure);

		$this->assertEquals([25.0, 'zzTarif plein', $eMethodCheck['id']], [$eMembershipRequest['amount'], $eMembershipRequest['priceName'], $eMembershipRequest['method']['id']], 'témoin : la première demande ne porte pas son tarif et son moyen');

		$this->setClock(date('Y-m-d H:i:s', strtotime($eMembershipRequest['createdAt'].' +3 days')));

		[$action, $notices] = $this->countNotices($eStructure, fn() => $this->executePageAction($this->pathCreate(), [
			'firstName' => 'Salomée',
			'lastName' => 'zzTest Reprise',
			'phone' => '0639980022',
			'fields' => ['address' => '', 'household' => '2'],
			'price' => (string)$eMembershipPriceReduced['id'],
			'method' => (string)$eMethodTransfer['id'],
			'waiting' => $this->getWaitingPosted()
		] + $input));

		$this->assertEquals(0, $notices, 'le bureau est prévenu une seconde fois');
		$this->assertEquals(1, $this->countByEmail($eStructure, self::EMAIL_EMPLOYEE), 'une seconde demande attend');

		$eMembershipRequestChanged = MembershipRequestLib::getById($eMembershipRequest['id']);

		$this->assertEquals(['Salomée', 'zzTest Reprise'], [$eMembershipRequestChanged['firstName'], $eMembershipRequestChanged['lastName']], 'la demande garde l\'ancien nom');
		$this->assertTrue(str_ends_with($eMembershipRequestChanged['phone'], '39980022'), 'la demande garde l\'ancien téléphone');
		$this->assertEquals(['household' => 2], $eMembershipRequestChanged['fields'], 'la demande garde l\'adresse vidée ou l\'ancien ménage');
		$this->assertEquals([12.0, 'zzTarif réduit', $eMethodTransfer['id']], [$eMembershipRequestChanged['amount'], $eMembershipRequestChanged['priceName'], $eMembershipRequestChanged['method']['id']], 'la demande garde l\'ancien tarif ou l\'ancien moyen');
		$this->assertEquals([$eMembershipRequest['createdAt'], $eMembershipRequest['confirmedAt'], self::EMAIL_EMPLOYEE], [$eMembershipRequestChanged['createdAt'], $eMembershipRequestChanged['confirmedAt'], $eMembershipRequestChanged['email']], 'la demande perd sa place dans la file');

		$eMembershipRequestOtherAfter = MembershipRequestLib::getById($eMembershipRequestOther['id']);

		$this->assertEquals(['Firmin', $eMembershipRequestOther['phone'], 25.0], [$eMembershipRequestOtherAfter['firstName'], $eMembershipRequestOtherAfter['phone'], $eMembershipRequestOtherAfter['amount']], 'la demande d\'un autre foyer change aussi');

		$this->assertEquals($eMembershipRequest['id'], $this->getData($action)->e['eMembershipRequestWaiting']['id'], 'la page qui suit l\'envoi ne sait pas qu\'elle a modifié la demande');
		$this->assertTrue(str_contains(new MembershipRequestUi()->getSent($eStructure, $this->getData($action)->e), 'est modifiée'), 'la page qui suit l\'envoi ne dit pas la modification');

	}

	public function testAnAnswerTheFormNoLongerAsksStays(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		[, $eMembershipPriceReduced, , $eMethodTransfer] = $this->configureMembership($eStructure, [MembershipRequest::FIELD_ADDRESS, MembershipRequest::FIELD_HOUSEHOLD]);

		$this->connectEmployee(TRUE);

		$eMembershipRequest = $this->submit($eStructure, [
			'email' => self::EMAIL_EMPLOYEE,
			'phone' => '0639980011',
			'fields' => ['address' => '3 rue des Lilas', 'household' => '4'],
			'price' => (string)$eMembershipPriceReduced['id'],
			'method' => (string)$eMethodTransfer['id']
		]);

		// L'AMAP est complète depuis, et le bureau a fermé l'adresse postale.
		\user\ConnectionLib::setOnline($this->getUser(self::USER));
		$this->configureMembership($eStructure, [MembershipRequest::FIELD_HOUSEHOLD], capacity: $this->countHouseholds($eStructure));
		$this->connectEmployee(TRUE);

		$data = $this->formData();

		$this->assertFalse($data->e['membershipAsked'], 'témoin : le formulaire demande encore la cotisation');
		$this->assertTrue(str_contains(new MembershipRequestUi()->getForm($data->eStructure, $data->eConfiguration, $data->e), 'est complète pour le moment'), 'le formulaire rouvert retire la cotisation sans dire que l\'AMAP est complète');

		$this->submit($eStructure, [
			'waiting' => $this->getWaitingPosted(),
			'email' => self::EMAIL_EMPLOYEE,
			'phone' => '0639980022',
			'fields' => ['household' => '2'],
			'price' => NULL
		]);

		$eMembershipRequest = MembershipRequestLib::getById($eMembershipRequest['id']);

		$this->assertTrue(str_ends_with($eMembershipRequest['phone'], '39980022'), 'témoin : l\'envoi ne change pas la demande');
		$this->assertEquals(2, $eMembershipRequest->getField(MembershipRequest::FIELD_HOUSEHOLD), 'le ménage ne change pas');
		$this->assertEquals('3 rue des Lilas', $eMembershipRequest->getField(MembershipRequest::FIELD_ADDRESS), 'l\'adresse postale que le formulaire ne demande plus s\'efface');
		$this->assertEquals([12.0, 'zzTarif réduit', $eMethodTransfer['id']], [$eMembershipRequest['amount'], $eMembershipRequest['priceName'], $eMembershipRequest['method']['id'] ?? NULL], 'la cotisation que le formulaire ne demande plus s\'efface');

	}

	/** La cotisation reste demandée, l'AMAP ne propose plus de moyen de la régler. */
	public function testTheMethodStaysWhenTheAmapNoLongerOffersAny(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		[$eMembershipPriceFull, $eMembershipPriceReduced, , $eMethodTransfer] = $this->configureMembership($eStructure, []);

		$this->connectEmployee(TRUE);

		$eMembershipRequest = $this->submit($eStructure, [
			'email' => self::EMAIL_EMPLOYEE,
			'price' => (string)$eMembershipPriceFull['id'],
			'method' => (string)$eMethodTransfer['id']
		]);

		$this->inStructure($eStructure, function() use($eStructure) {

			$eConfiguration = ConfigurationLib::readByStructure($eStructure);
			$eConfiguration['membershipMethods'] = [];

			ConfigurationLib::update($eConfiguration, ['membershipMethods']);

		});
		$this->forgetSeed();

		$data = $this->formData();

		$this->assertTrue($data->e['membershipAsked'], 'témoin : la cotisation n\'est plus demandée');
		$this->assertEquals([], $this->getInputs(new MembershipRequestUi()->getForm($data->eStructure, $data->eConfiguration, $data->e), 'method'), 'témoin : le formulaire propose encore un moyen');

		$this->submit($eStructure, [
			'waiting' => $this->getWaitingPosted(),
			'email' => self::EMAIL_EMPLOYEE,
			'price' => (string)$eMembershipPriceReduced['id']
		]);

		$eMembershipRequest = MembershipRequestLib::getById($eMembershipRequest['id']);

		$this->assertEquals('zzTarif réduit', $eMembershipRequest['priceName'], 'témoin : l\'envoi ne change pas la demande');
		$this->assertEquals($eMethodTransfer['id'], $eMembershipRequest['method']['id'] ?? NULL, 'le moyen que le foyer avait choisi s\'efface');

	}

	/** Le formulaire ouvert sur une demande que le bureau tranche avant l'envoi. */
	public function testAnAnsweredRequestIsNotChangedNorSentAgain(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: [], emailForm: TRUE);

		// Le refus d'abord : la même adresse dépose ensuite la demande que le bureau accepte.
		foreach(['doRefuse' => MembershipRequest::REFUSED, 'doAccept' => MembershipRequest::ACCEPTED] as $answer => $status) {

			$this->connectEmployee(TRUE);

			$eMembershipRequest = $this->submit($eStructure, ['firstName' => 'Salomé', 'email' => self::EMAIL_EMPLOYEE]);
			$input = $this->input(['firstName' => 'Salomée', 'email' => self::EMAIL_EMPLOYEE, 'waiting' => $this->getWaitingPosted()]);

			\user\ConnectionLib::setOnline($this->getUser(self::USER));
			$this->executePage('amap/membershipRequest:'.$answer, ['id' => $eMembershipRequest['id'], 'refusedReason' => '']);

			$this->assertEquals($status, MembershipRequestLib::getById($eMembershipRequest['id'])['status'], 'témoin : le bureau n\'a pas répondu ('.$answer.')');

			$count = $this->countByEmail($eStructure, self::EMAIL_EMPLOYEE);

			$this->connectEmployee(TRUE);

			[$outcome, $notices] = $this->countNotices($eStructure, fn() => $this->executePage($this->pathCreate(), $input));

			$this->assertEquals([\FailAction::class, 'MembershipRequest::waiting.answered'], $outcome, 'l\'envoi ne dit pas que le bureau a répondu ('.$answer.')');
			$this->assertEquals([$count, 0], [$this->countByEmail($eStructure, self::EMAIL_EMPLOYEE), $notices], 'une seconde demande arrive au bureau ('.$answer.')');
			$this->assertEquals(['Salomé', $status], array_values(MembershipRequestLib::getById($eMembershipRequest['id'])->extracts(['firstName', 'status'])), 'la demande tranchée change ('.$answer.')');

		}

	}

	/** Une nouvelle demande attend, et un onglet resté ouvert sur l'ancienne ne l'écrase pas. */
	public function testAFormOpenedOnAnOlderRequestDoesNotChangeTheNewOne(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$this->connectEmployee(TRUE);

		$eMembershipRequestOld = $this->submit($eStructure, ['firstName' => 'Salomé', 'email' => self::EMAIL_EMPLOYEE]);
		$input = $this->input(['firstName' => 'Ancienne', 'email' => self::EMAIL_EMPLOYEE, 'waiting' => $this->getWaitingPosted()]);

		\user\ConnectionLib::setOnline($this->getUser(self::USER));
		$this->executePage('amap/membershipRequest:doRefuse', ['id' => $eMembershipRequestOld['id'], 'refusedReason' => '']);

		$this->connectEmployee(TRUE);

		$eMembershipRequestNew = $this->submit($eStructure, ['firstName' => 'Nouvelle', 'email' => self::EMAIL_EMPLOYEE]);

		$this->assertFalse($eMembershipRequestOld->is($eMembershipRequestNew), 'témoin : la seconde demande n\'est pas neuve');
		$this->assertEquals([\FailAction::class, 'MembershipRequest::waiting.answered'], $this->executePage($this->pathCreate(), $input), 'l\'ancien onglet modifie la nouvelle demande');
		$this->assertEquals('Nouvelle', MembershipRequestLib::getById($eMembershipRequestNew['id'])['firstName'], 'la nouvelle demande porte les réponses de l\'ancien onglet');

	}

	public function testTheReopenedFormIsRefusedWithoutItsAccount(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$this->connectEmployee(TRUE);

		$eMembershipRequest = $this->submit($eStructure, ['firstName' => 'Salomé', 'email' => self::EMAIL_EMPLOYEE]);
		$input = $this->input(['firstName' => 'Salomée', 'email' => self::EMAIL_EMPLOYEE, 'waiting' => $this->getWaitingPosted()]);

		foreach([
			'déconnecté' => fn() => \user\ConnectionLib::setOnline(new \user\User()),
			'autre compte' => fn() => \user\ConnectionLib::setOnline($this->getUser(self::USER)),
		] as $case => $connect) {

			$connect();

			$this->assertEquals([\FailAction::class, 'MembershipRequest::waiting.account'], $this->executePage($this->pathCreate(), $input), 'la modification se perd sans rien dire ('.$case.')');
			$this->assertEquals([1, 'Salomé'], [$this->countByEmail($eStructure, self::EMAIL_EMPLOYEE), MembershipRequestLib::getById($eMembershipRequest['id'])['firstName']], 'la demande change ou se double ('.$case.')');

		}

		$this->connectEmployee(TRUE);

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathCreate(), $input), 'témoin : le même envoi, le compte reconnecté, est refusé');
		$this->assertEquals('Salomée', MembershipRequestLib::getById($eMembershipRequest['id'])['firstName'], 'témoin : la demande ne change pas');

	}

	/** Le bureau choisit un tarif pour une demande reçue sans montant, que le foyer modifie avec le sien. */
	public function testThePriceChosenByTheBureauIsNotReplacedInSilence(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$this->connectEmployee(TRUE);

		$eMembershipRequest = $this->submit($eStructure, ['firstName' => 'Salomé', 'email' => self::EMAIL_EMPLOYEE]);

		$this->assertTrue($eMembershipRequest['amount'] === NULL, 'témoin : la demande porte un montant');

		[$eMembershipPriceFull, $eMembershipPriceReduced, , $eMethodTransfer] = $this->configureMembership($eStructure, []);

		$this->submit($eStructure, [
			'waiting' => $this->getWaitingPosted(),
			'firstName' => 'Salomé',
			'email' => self::EMAIL_EMPLOYEE,
			'price' => (string)$eMembershipPriceReduced['id'],
			'method' => (string)$eMethodTransfer['id']
		]);

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		$this->assertEquals([\FailAction::class, 'MembershipRequest::amount.changed'], $this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id'], 'price' => (string)$eMembershipPriceFull['id']]), 'l\'acceptation remplace le tarif du bureau sans le dire');

		$eMembershipRequestRefused = MembershipRequestLib::getById($eMembershipRequest['id']);

		$this->assertEquals([MembershipRequest::WAITING, 0], [$eMembershipRequestRefused['status'], \selling\Customer::model()->whereStructure($eStructure)->whereEmail(self::EMAIL_EMPLOYEE)->count()], 'l\'acceptation refusée a tranché la demande ou créé la fiche');

		$this->executePage('amap/membershipRequest:doAccept', $this->readPanel('accept', ['id' => $eMembershipRequest['id']]));
		$this->assertEquals([12.0, 'zzTarif réduit'], $this->getMembershipPrice($eMembershipRequest), 'le panneau rouvert n\'accepte pas la demande au tarif du foyer');

	}

	public function testTheBureauAcceptsTheAnswersTheRequestCarriesNow(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		[$eMembershipPriceFull, , $eMethodCheck, $eMethodTransfer] = $this->configureMembership($eStructure, []);

		$this->connectEmployee(TRUE);

		$eMembershipRequest = $this->submit($eStructure, [
			'email' => self::EMAIL_EMPLOYEE,
			'phone' => '0639980011',
			'price' => (string)$eMembershipPriceFull['id'],
			'method' => (string)$eMethodCheck['id']
		]);

		// La demande telle que le bureau l'a lue avant que le foyer la change.
		$eMembershipRequestRead = MembershipRequestLib::getById($eMembershipRequest['id']);
		$eMembershipRequestRead['eConfiguration'] = ConfigurationLib::readByStructure($eStructure);
		MembershipRequestLib::fillMembershipCovered($eStructure, new \Collection([$eMembershipRequestRead]));

		$this->submit($eStructure, [
			'firstName' => 'Salomé',
			'lastName' => 'zzTest Reprise',
			'email' => self::EMAIL_EMPLOYEE,
			'phone' => '0639980022',
			'price' => (string)$eMembershipPriceFull['id'],
			'method' => (string)$eMethodTransfer['id']
		]);

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		$this->inStructure($eStructure, fn() => MembershipRequestLib::accept($eMembershipRequestRead, 25.0, NULL));

		$eMembershipRequest = MembershipRequestLib::getById($eMembershipRequest['id']);

		$this->assertEquals(MembershipRequest::ACCEPTED, $eMembershipRequest['status'], 'la demande n\'est pas acceptée');

		$eCustomer = $this->inStructure($eStructure, fn() => \selling\CustomerLib::getById($eMembershipRequest['customer']['id']));

		$this->assertEquals(['Salomé', 'zzTest Reprise'], [$eCustomer['firstName'], $eCustomer['lastName']], 'la fiche porte l\'ancien nom');
		$this->assertTrue(str_ends_with($eCustomer['phone'], '39980022'), 'la fiche porte l\'ancien téléphone');

		$eMembership = MembershipLib::getById($eMembershipRequest['membership']['id']);

		$this->assertEquals([25.0, 'zzTarif plein', $eMethodTransfer['id']], [$eMembership['amount'], $eMembership['priceName'], $eMembership['method']['id']], 'l\'adhésion porte l\'ancien moyen, ou un autre tarif');

	}

	/** Le panneau d'une acceptation en lot, ouvert avant que le foyer change son nom et son moyen de règlement. */
	public function testTheBureauAcceptsACollectionOnTheAnswersOfTheMoment(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);

		[$eMembershipPriceFull, , $eMethodCheck, $eMethodTransfer] = $this->configureMembership($eStructure, []);

		$eMembershipRequestOther = $this->receive($eStructure, ['price' => (string)$eMembershipPriceFull['id'], 'method' => (string)$eMethodCheck['id']]);

		$this->connectEmployee(TRUE);

		$eMembershipRequest = $this->submit($eStructure, [
			'email' => self::EMAIL_EMPLOYEE,
			'price' => (string)$eMembershipPriceFull['id'],
			'method' => (string)$eMethodCheck['id']
		]);

		$cMembershipRequestRead = MembershipRequestLib::getByIds([$eMembershipRequestOther['id'], $eMembershipRequest['id']]);
		MembershipRequestLib::prepareCollection($cMembershipRequestRead, ConfigurationLib::readByStructure($eStructure));

		$this->submit($eStructure, [
			'waiting' => $this->getWaitingPosted(),
			'firstName' => 'Salomé',
			'email' => self::EMAIL_EMPLOYEE,
			'price' => (string)$eMembershipPriceFull['id'],
			'method' => (string)$eMethodTransfer['id']
		]);

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		$this->inStructure($eStructure, fn() => MembershipRequestLib::acceptCollection($cMembershipRequestRead, [$eMembershipRequestOther['id'] => 25.0, $eMembershipRequest['id'] => 25.0], []));

		$answers = [];

		foreach([$eMembershipRequestOther, $eMembershipRequest] as $eMembershipRequestAccepted) {

			$eMembershipRequestAccepted = MembershipRequestLib::getById($eMembershipRequestAccepted['id']);

			$answers[] = [$eMembershipRequestAccepted['customer']['firstName'], MembershipLib::getById($eMembershipRequestAccepted['membership']['id'])['method']['id']];

		}

		$this->assertEquals([['Camille', $eMethodCheck['id']], ['Salomé', $eMethodTransfer['id']]], $answers, 'le lot accepte la demande sur les réponses que le bureau avait lues');

	}

	/**
	 * Le bureau lit 25 € à encaisser, le foyer passe au tarif de 12 € avant que le bureau envoie le
	 * panneau : l'acceptation est refusée sans rien écrire, et le panneau rouvert écrit 12 €.
	 */
	public function testASumTheBureauHasReadIsNotWrittenAtAnotherValue(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[$eStructure, , $eMembershipRequest, $changePrice] = $this->pricedRequests();
		$ids = ['id' => $eMembershipRequest['id']];

		$read = $this->readPanel('accept', $ids);

		$this->assertEquals('25', $read['amount'] ?? NULL, 'le panneau ne reposte pas le montant qu\'il annonce');

		$changePrice();

		$this->assertEquals([\FailAction::class, 'MembershipRequest::amount.changed'], $this->executePage('amap/membershipRequest:doAccept', $read), 'l\'adhésion s\'écrit à 12 € quand le bureau a lu 25 €');
		$this->assertEquals([MembershipRequest::WAITING, 0], [MembershipRequestLib::getById($eMembershipRequest['id'])['status'], \selling\Customer::model()->whereStructure($eStructure)->whereEmail(self::EMAIL_EMPLOYEE)->count()], 'l\'acceptation refusée a tranché la demande ou créé la fiche');

		$this->executePage('amap/membershipRequest:doAccept', $this->readPanel('accept', $ids));
		$this->assertEquals([12.0, 'zzTarif réduit'], $this->getMembershipPrice($eMembershipRequest), 'le panneau rouvert n\'accepte pas la demande au tarif du foyer');

	}

	/** Comme une seule demande, le total du lot : aucune des deux demandes n'est acceptée. */
	public function testATotalTheBureauHasReadIsNotWrittenAtAnotherValue(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		[, $eMembershipRequestOther, $eMembershipRequest, $changePrice] = $this->pricedRequests();
		$ids = ['ids' => [(string)$eMembershipRequestOther['id'], (string)$eMembershipRequest['id']]];

		$read = $this->readPanel('acceptCollection', $ids);

		$this->assertEquals([$eMembershipRequestOther['id'] => '25', $eMembershipRequest['id'] => '25'], $read['amounts'] ?? NULL, 'le panneau du lot ne reposte pas les montants qu\'il annonce');

		$changePrice();

		$this->assertEquals([\FailAction::class, 'MembershipRequest::amount.changed'], $this->executePage('amap/membershipRequest:doAcceptCollection', $read), 'le lot écrit 12 € quand le bureau a lu 25 €');
		$this->assertEquals([MembershipRequest::WAITING, MembershipRequest::WAITING], array_map(fn(int $id) => MembershipRequestLib::getById($id)['status'], [$eMembershipRequestOther['id'], $eMembershipRequest['id']]), 'le lot refusé a tranché une des deux demandes');

		$this->assertEquals(\ReloadAction::class, $this->executePage('amap/membershipRequest:doAcceptCollection', $this->readPanel('acceptCollection', $ids))[0], 'le panneau rouvert n\'accepte pas le lot');
		$this->assertEquals([[25.0, 'zzTarif plein'], [12.0, 'zzTarif réduit']], [$this->getMembershipPrice($eMembershipRequestOther), $this->getMembershipPrice($eMembershipRequest)], 'les adhésions ne portent pas les tarifs des foyers');

	}

	/**
	 * Deux demandes au tarif de 25 €, celle de Camille et celle du compte salarié, que la fermeture
	 * rendue passe à 12 € par le formulaire rouvert. Le bureau est connecté au retour de l'une et de l'autre.
	 *
	 * @return array{0: \structure\Structure, 1: MembershipRequest, 2: MembershipRequest, 3: \Closure}
	 */
	private function pricedRequests(): array {

		$eStructure = $this->getStructure($this->amap);

		[$eMembershipPriceFull, $eMembershipPriceReduced, $eMethodCheck] = $this->configureMembership($eStructure, []);

		$eMembershipRequestOther = $this->receive($eStructure, ['price' => (string)$eMembershipPriceFull['id'], 'method' => (string)$eMethodCheck['id']]);

		$input = ['firstName' => 'Salomé', 'email' => self::EMAIL_EMPLOYEE, 'method' => (string)$eMethodCheck['id']];

		$this->connectEmployee(TRUE);
		$eMembershipRequest = $this->submit($eStructure, ['price' => (string)$eMembershipPriceFull['id']] + $input);
		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		return [$eStructure, $eMembershipRequestOther, $eMembershipRequest, function() use($eStructure, $input, $eMembershipPriceReduced): void {
			$this->connectEmployee(TRUE);
			$this->submit($eStructure, ['waiting' => $this->getWaitingPosted(), 'price' => (string)$eMembershipPriceReduced['id']] + $input);
			\user\ConnectionLib::setOnline($this->getUser(self::USER));
		}];

	}

	/** Ce que le panneau d'acceptation poste, lu dans ses champs cachés comme le navigateur l'enverrait. */
	private function readPanel(string $route, array $input): array {

		$data = $this->getData($this->executePageAction('amap/membershipRequest:'.$route, $input, 'GET'));
		$view = $this->getView('amap/membershipRequest', $route);
		$panel = new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, new \PanelTemplate());

		preg_match_all('/<input(?=[^>]*type="hidden")[^>]*>/', $panel->body, $fields);

		$pairs = [];

		foreach($fields[0] as $field) {
			preg_match('/ name="([^"]+)"/', $field, $name);
			preg_match('/ value="([^"]*)"/', $field, $value);
			$pairs[] = urlencode(html_entity_decode($name[1])).'='.urlencode(html_entity_decode($value[1] ?? ''));
		}

		parse_str(implode('&', $pairs), $posted);

		return $posted;

	}

	private function getMembershipPrice(MembershipRequest $eMembershipRequest): array {

		$eMembership = MembershipLib::getById(MembershipRequestLib::getById($eMembershipRequest['id'])['membership']['id']);

		return [$eMembership['amount'], $eMembership['priceName']];

	}

	public function testTheNextStepsKnowWhetherTheAmapIsFull(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$households = $this->countHouseholds($eStructure);

		foreach([
			'AMAP complète' => [$households, TRUE],
			'une place libre' => [$households + 1, FALSE],
		] as $case => [$capacity, $full]) {

			$this->configure($eStructure, fields: [], capacity: $capacity, emailForm: TRUE);

			\user\ConnectionLib::setOnline(new \user\User());

			$eMembershipRequest = $this->submit($eStructure, ['firstName' => 'Firmin', 'email' => 'zztest.firmin-'.($full ? 'complete' : 'place').'@example.org']);

			$action = $this->executePageAction($this->pathConfirm(), ['token' => $eMembershipRequest['token']], 'GET');

			$this->assertTrue(MembershipRequestLib::getById($eMembershipRequest['id'])['confirmedAt'] !== NULL, 'témoin : le lien confirme la demande ('.$case.')');
			$this->assertEquals($full, $this->getData($action)->e['collectiveFull'], 'la page du lien sait si l\'AMAP est complète ('.$case.')');

			$this->connectEmployee(TRUE);

			$action = $this->executePageAction($this->pathCreate(), $this->input(['firstName' => 'Salomé', 'email' => self::EMAIL_EMPLOYEE]));

			$this->assertTrue($this->getData($action)->e['confirmedAt'] !== NULL, 'témoin : la demande du compte vérifié arrive au bureau dès l\'envoi ('.$case.')');
			$this->assertEquals($full, $this->getData($action)->e['collectiveFull'], 'la page qui suit l\'envoi le sait aussi ('.$case.')');

		}

	}

	private function pathConfirm(): string {
		return 'amap/'.$this->amap.'/adherer/confirmer';
	}

	private function pathResend(): string {
		return 'amap/'.$this->amap.'/adherer/:doResend';
	}

	/** Ce que le navigateur reçoit d'un envoi de la page publique, feuilles et scripts compris. */
	private function answer(string $path, string $name, array $input): string {

		// Ce qu'une requête précédente du même processus a demandé n'est pas à celle-ci
		\Asset::importJson();

		$action = $this->executePageAction($path, $input);
		$view = $this->getView('amap/membershipRequest', $name);
		$data = $this->getData($action);

		$template = $this->getTemplate($action, $view);
		$template->setData($data);

		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);

		return json_encode($template->pushInstructions()->pushAssets()->getOutput(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

	}

	/**
	 * Deux tarifs et deux moyens de règlement au formulaire, dont le foyer choisit l'un et l'autre.
	 *
	 * @return array{0: MembershipPrice, 1: MembershipPrice, 2: \payment\Method, 3: \payment\Method}
	 */
	private function configureMembership(\structure\Structure $eStructure, array $fields, ?int $capacity = NULL): array {

		$eConfiguration = $this->configure($eStructure, features: ['form', 'membership'], fields: $fields, capacity: $capacity, emailForm: TRUE);

		// Sans `buildIndex()` : le décor pose les deux montants que le cas compare.
		MembershipPriceLib::synchronize($eStructure, new \Collection([
			new MembershipPrice(['amap' => $eStructure, 'name' => 'zzTarif plein', 'amount' => 25.0]),
			new MembershipPrice(['amap' => $eStructure, 'name' => 'zzTarif réduit', 'amount' => 12.0])
		]));

		$methods = $this->inStructure($eStructure, function() use($eStructure, $eConfiguration) {

			$methods = array_map(fn(string $fqn) => \payment\MethodLib::getByFqn($eStructure, $fqn), [\payment\MethodLib::CHECK, \payment\MethodLib::TRANSFER]);

			$eConfiguration['membershipMethods'] = array_map(fn(\payment\Method $eMethod) => $eMethod['id'], $methods);
			ConfigurationLib::update($eConfiguration, ['membershipMethods']);

			return $methods;

		});

		$this->forgetSeed();

		return [...array_values(MembershipPriceLib::getByAmap($eStructure)->getArrayCopy()), ...$methods];

	}

	/** Ce que la page du formulaire public prépare. */
	private function formData(): \stdClass {
		return $this->getData($this->executePageAction('amap/'.$this->amap.'/adherer', [], 'GET'));
	}

	/** La demande que le formulaire rouvert annonce modifier, telle qu'il la poste. */
	private function getWaitingPosted(): string {

		$data = $this->formData();
		$inputs = $this->getInputs(new MembershipRequestUi()->getForm($data->eStructure, $data->eConfiguration, $data->e), 'waiting');

		$this->assertEquals(1, count($inputs), 'le formulaire rouvert ne dit pas quelle demande il modifie');

		return $inputs[0]['value'] ?? '';

	}

	/**
	 * Les champs `<input>` d'un nom, avec leurs attributs.
	 *
	 * @return list<array<string, string>>
	 */
	private function getInputs(string $html, string $name): array {

		preg_match_all('/<input [^>]*name="'.preg_quote($name, '/').'"[^>]*>/', $html, $inputs);

		return array_map(function(string $input): array {
			preg_match_all('/([a-z-]+)="([^"]*)"/', $input, $attributes);
			return array_combine($attributes[1], $attributes[2]) + ['checked' => preg_match('/ checked\b/', $input) ? 'checked' : ''];
		}, $inputs[0]);

	}

	/** Les valeurs cochées d'un groupe de boutons radio. */
	private function getChecked(string $html, string $name): array {
		return array_column(array_filter($this->getInputs($html, $name), fn(array $input) => $input['checked'] !== ''), 'value');
	}

	/**
	 * L'action jouée et le nombre d'avis qu'elle envoie au bureau. En dev, un e-mail ne s'enregistre que
	 * si son adresse est dans `MailSetting::$devSendOnly`, puis il part chez le fournisseur : l'adresse de
	 * l'AMAP y est mise et les requêtes HTTP fermées, comme dans `MembershipRequestCollectionTest`.
	 *
	 * @return array{0: \Action, 1: int}
	 */
	private function countNotices(\structure\Structure $eStructure, \Closure $play): array {

		$devSendOnly = \mail\MailSetting::$devSendOnly;
		$last = (int)\mail\Email::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'];

		\mail\MailSetting::$devSendOnly = [$eStructure['legalEmail']];
		\util\CurlLib::setLocked(TRUE);

		try {
			$action = $play();
		} finally {
			\util\CurlLib::setLocked(FALSE);
			\mail\MailSetting::$devSendOnly = $devSendOnly;
		}

		return [$action, \mail\Email::model()->where('id', '>', $last)->whereTo($eStructure['legalEmail'])->count()];

	}

	/** La demande telle que le formulaire la dépose, avant que le lien de l'e-mail soit suivi. */
	private function submit(\structure\Structure $eStructure, array $fields = []): MembershipRequest {

		$this->assertEquals([\ViewAction::class, NULL], $this->executePage($this->pathCreate(), $this->input($fields)), 'la demande est envoyée');

		return $this->lastRequest($eStructure);

	}

	/**
	 * Le lien de l'e-mail, suivi de nouveau bien après son délai : une demande acceptée ne s'y lit
	 * jamais comme un lien périmé.
	 */
	private function clickConfirmAgain(\structure\Structure $eStructure, MembershipRequest $eMembershipRequest): string {

		$eMembershipRequest = MembershipRequestLib::getById($eMembershipRequest['id']);

		$this->setClock(date('Y-m-d H:i:s', strtotime($eMembershipRequest['createdAt'].' +30 days')));

		$html = new MembershipRequestUi()->getConfirmed($eStructure, $this->getData($this->executePageAction($this->pathConfirm(), ['token' => $eMembershipRequest['token']], 'GET'))->e);

		$this->assertFalse(str_contains($html, 'ne vaut plus'), 'le lien d\'une demande acceptée ne se dit pas périmé');
		$this->assertFalse(str_contains($html, MembershipRequestUi::urlPublic($eStructure)), 'et n\'invite pas à refaire la demande');

		return $html;

	}

	private function renderConfirm(string $token): string {
		return $this->renderView($this->pathConfirm(), 'amap/membershipRequest', '/amap/{id@int}/adherer/confirmer', ['token' => $token]);
	}

	/** La demande que la session tient, celle que « Renvoyer l'e-mail » viserait. */
	private function getSessionRequest(\structure\Structure $eStructure): int {

		$key = MembershipRequestLib::getSessionKey($eStructure);

		return \session\SessionLib::exists($key) ? (int)\session\SessionLib::get($key) : 0;

	}

	/**
	 * Le salarié du décor, connecté, son adresse vérifiée ou non selon le cas.
	 *
	 * Sans `UserLib` ni `build()` : seul le lien signé de l'e-mail vérifie une adresse dans le produit,
	 * et le cas éprouve les deux états du même compte, que la transaction de la méthode annule.
	 */
	private function connectEmployee(bool $verified): void {

		\user\User::model()->update(new \user\User(['id' => $this->userEmployee]), ['verified' => $verified]);

		\user\ConnectionLib::setOnline($this->getUser($this->userEmployee));

	}

	private function countByEmail(\structure\Structure $eStructure, string $email): int {

		return MembershipRequest::model()
			->whereAmap($eStructure)
			->whereEmail($email)
			->count();

	}

	/** Les demandes que l'écran du bureau liste, telles que sa page les prépare. */
	private function bureauRequestIds(): array {
		return $this->getData($this->executePageAction('ferme/'.$this->amap.'/demandes', [], 'GET'))->cMembershipRequest->getIds();
	}

	private function getData(\ViewAction $action): \stdClass {
		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);
	}

	/**
	 * L'espace client du compte, préparé et rendu comme l'accueil le prépare et le rend : la carte n'y
	 * arrive que par l'événement de `main`, que ce chemin éprouve.
	 */
	private function loadCustomerSpace(\user\User $eUser): \stdClass {

		$data = new \stdClass();
		$data->eUserOnline = $eUser;

		\main\CustomerSpaceLib::load($data);

		return $data;

	}

	private function customerSpace(\user\User $eUser): string {
		return new \main\HomeUi()->getCustomerSpace($this->loadCustomerSpace($eUser)->customerSpace);
	}

}
?>
