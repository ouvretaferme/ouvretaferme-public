<?php
namespace amap;

/**
 * La réponse que lit la personne dont le bureau a refusé la demande d'adhésion : sur l'accueil de son
 * compte, sur la page d'entrée de l'AMAP, et pour le bureau dans l'onglet des demandes refusées.
 *
 * Ce qui s'y prouve :
 * 1. la page d'entrée disait « Vous n'êtes pas encore adhérent » à une personne refusée, sans la
 *    réponse, sa date ni le message du bureau ;
 * 2. l'accueil du compte ne montrait plus rien de la demande une fois refusée ;
 * 3. la réponse quitte l'accueil au bout de `REFUSED_DAYS` jours, dès que la personne redemande, et
 *    dès qu'elle a rejoint l'AMAP par une autre voie ; la demande acceptée après un refus ouvre l'entrée,
 *    et le refus ne revient pas quand un autre compte du foyer a pris la fiche acceptée ;
 * 4. une demande en double, refusée, ne retire pas l'entrée ouverte par la demande acceptée ;
 * 5. l'onglet des demandes refusées ne montrait pas le message que le bureau avait écrit.
 *
 * Aucun courriel ne part : les adresses du décor sont en example.org.
 *
 * Décor : `MembershipRequestFixtureTest`, qui ouvre et annule la transaction de chaque méthode.
 *
 * Lancement : dev/test package=amap file=MembershipRequestRefused
 */
class MembershipRequestRefusedTest extends MembershipRequestFixtureTest {

	private const REASON = 'Les paniers sont tous pris <b>cette année</b>.';

	public function tearDown(): void {

		\session\SessionLib::delete(MembershipRequestLib::getSessionKey($this->getStructure($this->amap)));
		\session\SessionLib::delete(MembershipRequestLib::getSessionKeySentAt($this->getStructure($this->amap)));
		\session\SessionLib::delete(MembershipRequestLib::getSessionKeyEmail($this->getStructure($this->amap)));

		\user\ConnectionLib::setOnline($this->getUser(self::USER));

		parent::tearDown();

	}

	public function testTheEntryPageSaysTheAnswer(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$this->assertTrue(str_contains($this->entry($eStructure), 'Vous n\'êtes pas encore adhérent de cette AMAP.'), 'témoin : sans demande, la page ne dit pas où en est le compte');

		$eMembershipRequest = $this->refuse($this->receive($eStructure, ['email' => self::EMAIL_EMPLOYEE]), self::REASON);

		$html = $this->entry($eStructure);

		$this->assertTrue(str_contains($html, 'Le bureau a refusé votre demande d\'adhésion le '.\util\DateUi::numeric($eMembershipRequest['refusedAt'], \util\DateUi::DATE).'.'), 'la réponse et sa date ne se lisent pas');
		$this->assertTrue(str_contains($html, self::REASON), 'le message du bureau ne se lit pas');
		$this->assertFalse(str_contains($html, 'Vous n\'êtes pas encore adhérent'), 'la page se tait sur le refus');
		$this->assertTrue(str_contains($html, 'href="'.MembershipRequestUi::urlPublic($eStructure).'"'), 'la page ne propose pas de redemander');

		// Un autre compte ne lit rien de la demande de celui-ci
		$this->assertFalse(str_contains($this->entry($eStructure, $this->userProducer), 'a refusé'), 'la réponse se lit sous un autre compte');

		$this->configure($eStructure, features: []);

		$html = $this->entry($eStructure);

		$this->assertTrue(str_contains($html, self::REASON), 'le message disparait avec le formulaire');
		$this->assertFalse(str_contains($html, 'Contactez son bureau'), 'la page invite à redemander au bureau ce qu\'il vient de refuser');
		$this->assertFalse(str_contains($html, 'href="'.MembershipRequestUi::urlPublic($eStructure).'"'), 'la page propose un formulaire fermé');

	}

	public function testTheAccountReadsTheAnswerThenTheNewRequest(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$this->assertEquals('', $this->card(), 'témoin : le compte a déjà une demande');

		$eMembershipRequest = $this->refuse($this->receive($eStructure, ['email' => self::EMAIL_EMPLOYEE]), NULL);

		$html = $this->card();

		$this->assertTrue(str_contains($html, 'Le bureau a refusé votre demande d\'adhésion le '), 'l\'accueil ne dit pas la réponse');
		$this->assertFalse(str_contains($html, 'Message du bureau'), 'un refus sans message annonce un message');
		$this->assertTrue(str_contains($html, 'href="'.MembershipRequestUi::urlPublic($eStructure).'"'), 'l\'accueil ne propose pas de redemander');

		$this->date($eMembershipRequest, MembershipRequestLib::REFUSED_DAYS - 1);
		$this->assertTrue(str_contains($this->card(), 'a refusé'), 'la réponse quitte l\'accueil trop tôt');

		$this->date($eMembershipRequest, MembershipRequestLib::REFUSED_DAYS + 1);
		$this->assertEquals('', $this->card(), 'la réponse reste sur l\'accueil');
		$this->assertTrue(str_contains($this->entry($eStructure), 'a refusé'), 'la page de l\'AMAP oublie la réponse');

		$this->date($eMembershipRequest, 1);
		$eMembershipRequestNew = $this->receive($eStructure, ['email' => self::EMAIL_EMPLOYEE]);

		$html = $this->card();

		$this->assertTrue(str_contains($html, 'Demande envoyée le '), 'la nouvelle demande ne se lit pas');
		$this->assertFalse(str_contains($html, 'a refusé'), 'le refus reste à côté de la nouvelle demande');
		$this->assertFalse(str_contains($this->entry($eStructure), 'a refusé'), 'la page de l\'AMAP garde le refus à côté de la nouvelle demande');

		$this->connect(self::USER);
		$this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequestNew['id']]);

		$html = $this->card();

		$this->assertTrue(str_contains($html, HomeUi::urlEnter($eStructure)), 'la demande acceptée après un refus n\'ouvre pas l\'entrée');
		$this->assertFalse(str_contains($html, 'a refusé'), 'le refus se lit encore une fois la demande acceptée');

	}

	public function testTheAccountReadsTheMessageAndNoClosedForm(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$this->refuse($this->receive($eStructure, ['email' => self::EMAIL_EMPLOYEE]), self::REASON);

		$this->assertTrue(str_contains($this->card(), self::REASON), 'le message ne se lit pas sur l\'accueil');

		$this->configure($eStructure, features: []);

		$html = $this->card();

		$this->assertTrue(str_contains($html, self::REASON), 'le message quitte l\'accueil avec le formulaire');
		$this->assertFalse(str_contains($html, 'Demander à adhérer'), 'l\'accueil propose un formulaire fermé');

	}

	public function testTheAnswerLeavesWithTheMembership(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$this->refuse($this->receive($eStructure, ['email' => self::EMAIL_EMPLOYEE]), self::REASON);

		$eCustomer = $this->createCustomer($eStructure, 'Ines', self::EMAIL_EMPLOYEE);

		$this->assertTrue(str_contains($this->card(), 'a refusé'), 'témoin : une fiche sans compte retire la réponse');

		\selling\CustomerLib::associateUser($eCustomer, $this->getUser($this->userEmployee));

		$this->assertEquals('', $this->card(), 'la personne qui a rejoint l\'AMAP lit encore son refus');

	}

	public function testARefusalFollowedByAnAcceptanceNeverComesBack(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$this->refuse($this->receive($eStructure, ['email' => self::EMAIL_EMPLOYEE]), self::REASON);
		$this->assertTrue(str_contains($this->card(), 'a refusé'), 'témoin : le refus ne se lit pas');

		$eMembershipRequest = $this->receive($eStructure, ['email' => self::EMAIL_EMPLOYEE]);

		$this->connect(self::USER);
		$this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]);

		$eCustomer = MembershipRequestLib::getById($eMembershipRequest['id'])['customer'];

		\selling\CustomerLib::associateUser(\selling\CustomerLib::getById($eCustomer['id']), $this->getUser($this->userProducer));

		$this->assertEquals('', $this->card(), 'l\'accueil relit le refus d\'une demande acceptée depuis');

		$html = $this->entry($eStructure);

		$this->assertTrue(str_contains($html, $eStructure['name']), 'témoin : la page d\'entrée ne s\'ouvre pas');
		$this->assertFalse(str_contains($html, 'a refusé'), 'la page d\'entrée relit le refus d\'une demande acceptée depuis');

	}

	public function testARefusedDuplicateKeepsTheEntryOpen(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$eMembershipRequest = $this->receive($eStructure, ['email' => self::EMAIL_EMPLOYEE]);

		$this->connect(self::USER);
		$this->executePage('amap/membershipRequest:doAccept', ['id' => $eMembershipRequest['id']]);

		$this->assertTrue(str_contains($this->card(), HomeUi::urlEnter($eStructure)), 'témoin : la demande acceptée n\'ouvre pas l\'entrée');

		$this->refuse($this->receive($eStructure, ['email' => self::EMAIL_EMPLOYEE]), NULL);

		$html = $this->card();

		$this->assertTrue(str_contains($html, HomeUi::urlEnter($eStructure)), 'le refus du doublon ferme l\'entrée de la personne acceptée');
		$this->assertFalse(str_contains($html, 'a refusé'), 'le refus du doublon se lit à la place de l\'accord');

	}

	public function testTheBureauReadsItsMessageAgain(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure, fields: []);

		$this->refuse($this->receive($eStructure, ['email' => 'zztest-refus-1@example.org']), NULL);

		$this->connect(self::USER);
		$html = html_entity_decode($this->screen(MembershipRequest::REFUSED), ENT_QUOTES);

		$this->assertTrue(str_contains($html, 'zztest-refus-1@example.org'), 'témoin : la demande refusée ne se lit pas');
		$this->assertFalse(str_contains($html, self::REASON), 'témoin : le message se lit avant d\'être écrit');

		$this->refuse($this->receive($eStructure, ['email' => 'zztest-refus-2@example.org']), self::REASON);

		$this->connect(self::USER);
		$html = $this->screen(MembershipRequest::REFUSED);

		$this->assertTrue(str_contains(html_entity_decode($html, ENT_QUOTES), self::REASON), 'le bureau ne relit pas son message');
		$this->assertFalse(str_contains($html, self::REASON), 'le message part à l\'écran sans être échappé');

	}

	/** La page d'entrée telle que la lit ce compte. */
	private function entry(\structure\Structure $eStructure, ?int $user = NULL): string {

		$this->connect($user ?? $this->userEmployee);

		return html_entity_decode($this->renderRoute(substr(HomeUi::urlEnter($eStructure), 1)), ENT_QUOTES);

	}

	/** Les demandes telles que l'accueil du compte les montre. */
	private function card(): string {
		return html_entity_decode(new HomeUi()->getRequests(MembershipRequestLib::getByUser($this->getUser($this->userEmployee))), ENT_QUOTES);
	}

	private function refuse(MembershipRequest $e, ?string $reason): MembershipRequest {

		$this->connect(self::USER);
		$this->executePage('amap/membershipRequest:doRefuse', ['id' => $e['id'], 'refusedReason' => (string)$reason]);

		$eMembershipRequest = MembershipRequestLib::getById($e['id']);

		$this->assertEquals([MembershipRequest::REFUSED, $reason], [$eMembershipRequest['status'], $eMembershipRequest['refusedReason']], 'la demande n\'est pas refusée');

		return $eMembershipRequest;

	}

	/** Un refus vieux de `$days` jours. Sans `build()` : le produit date un refus de l'instant où il se fait. */
	private function date(MembershipRequest $e, int $days): void {
		MembershipRequest::model()->update($e, ['refusedAt' => date('Y-m-d H:i:s', \Clock::timestamp() - $days * 86400)]);
	}

	private function connect(int $user): void {

		\user\ConnectionLib::setOnline($this->getUser($user));
		$this->forgetSeed();

	}

}
