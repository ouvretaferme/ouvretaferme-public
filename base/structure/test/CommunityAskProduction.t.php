<?php
namespace structure;

require_once __DIR__.'/PageReplayFixture.php';
require_once __DIR__.'/../../mail/test/RefusedMailFixture.php';

/**
 * Le réseau qui se met à demander les données de production de ses fermes : son administrateur lit combien seront
 * prévenues et le confirme, chaque personne reçoit un seul e-mail, et une ferme invitée depuis moins de 7 jours n'est
 * pas relancée (décidé le 2026-12-23).
 *
 * Décor : le réseau G3, sa ferme F1 qui partage ses données de production et sa ferme F2 qui ne les partage pas. Le
 * lecteur principal des groupes en est fait administrateur, et le test rattache ce que chaque cas demande : F4, puis
 * F6 et F7 que ce même lecteur administre toutes les deux. La formation G2, qui n'a pas d'interrupteur. L'envoi est
 * ouvert aux seules adresses du décor, sans requête vers le fournisseur : l'e-mail se lit dans `mailEmail`. Une
 * transaction par méthode, annulée en `tearDown()`.
 *
 * Lancement : dev/test package=structure file=CommunityAskProduction
 */
class CommunityAskProductionTest extends \dev\TransactionTest {

	use PageReplayFixture;
	use \mail\RefusedMailFixture;

	const COMMUNITY = FixtureLib::G3;

	const EMAIL_ADMIN = 'decor.c.admin@example.org';
	const EMAIL_ADVISOR = 'decor.g3.conseiller@example.org';
	const EMAIL_F1 = 'decor.f1.admin@example.org';
	const EMAIL_F2 = 'decor.f2.admin@example.org';
	const EMAIL_F4 = 'decor.f4.admin@example.org';

	private array $devSendOnlyInitial;
	private \user\User $eUserInitial;
	private int $emailLast;

	public function init(): void {
		$this->eUserInitial = \user\ConnectionLib::getOnline();
	}

	protected function getTransactionModel(): \ModuleModel {
		return Affiliation::model();
	}

	public function setUp(): void {

		parent::setUp();
		$this->setClock('2026-12-20 10:00:00');
		$this->forgetMemoized();

		$this->devSendOnlyInitial = \mail\MailSetting::$devSendOnly;
		\mail\MailSetting::$devSendOnly = [self::EMAIL_ADMIN, self::EMAIL_F1, self::EMAIL_F2, self::EMAIL_F4];
		\util\CurlLib::setLocked(TRUE);

		$this->emailLast = (int)\mail\Email::model()->select(['id' => new \Sql('MAX(id)', 'int')])->get()['id'];

	}

	public function tearDown(): void {

		\util\CurlLib::setLocked(FALSE);
		\mail\MailSetting::$devSendOnly = $this->devSendOnlyInitial;

		parent::tearDown();
		$this->forgetMemoized();
		\user\ConnectionLib::setOnline($this->eUserInitial);

	}

	/**
	 * F1 partage déjà, F4 a été invitée la veille : seule F2 est prévenue.
	 */
	public function testOnlyThoseWhoDoNotShareAreAsked(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$this->affiliate(self::EMAIL_F4, FixtureLib::F4);
		$this->setInvitedAt(FixtureLib::F4, '2026-12-19 10:00:00');

		$this->assertEquals(1, $this->countShown(), 'l\'écran annonce une ferme');

		$thrown = $this->ask(1);

		$this->assertTrue($thrown instanceof \ReloadAction, 'la demande est faite, lu : '.$this->describeThrown($thrown));
		$this->assertTrue($this->isAsked(), 'et écrite');

		$emails = $this->getEmails();

		$this->assertEquals([self::EMAIL_F2], array_keys($emails), 'un seul e-mail part, à la personne qui a rattaché F2');
		$this->assertTrue(str_contains($emails[self::EMAIL_F2][0] ?? '', encode(FixtureLib::DECOR[FixtureLib::F2]['name'])), 'et il nomme sa ferme');
		$this->assertEquals([
			FixtureLib::F1 => [NULL],
			FixtureLib::F2 => ['2026-12-20 10:00:00'],
			FixtureLib::F4 => ['2026-12-19 10:00:00']
		], $this->getInvitedAt(), 'la date se pose sur la ferme prévenue, et sur elle seule');

	}

	public function testDelay(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->setInvitedAt(FixtureLib::F2, '2026-12-13 10:00:01');
		$this->assertEquals(0, $this->countShown(), 'invitée il y a sept jours moins une seconde, F2 n\'est pas relancée');

		$this->setInvitedAt(FixtureLib::F2, '2026-12-13 10:00:00');
		$this->assertEquals(1, $this->countShown(), 'au terme des sept jours, elle l\'est');

	}

	/**
	 * Éteindre puis rallumer la demande le même jour l'écrit, et n'écrit à personne.
	 */
	public function testSwitchingTwiceSendsOnce(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$this->ask(1);
		$this->assertEquals([self::EMAIL_F2 => 1], $this->countEmails(), 'le premier passage à Oui prévient F2');

		$thrown = $this->ask(NULL, value: 0);
		$this->assertTrue($thrown instanceof \ReloadAction and $this->isAsked() === FALSE, 'la demande s\'éteint sans rien confirmer, lu : '.$this->describeThrown($thrown));

		$this->setClock('2026-12-20 18:00:00');
		$this->assertEquals(0, $this->countShown(), 'l\'écran n\'annonce plus personne');

		$this->ask(0);
		$this->assertTrue($this->isAsked(), 'la demande se rallume');
		$this->assertEquals([self::EMAIL_F2 => 1], $this->countEmails(), 'sans second e-mail');

	}

	/**
	 * Une personne qui a rattaché deux fermes : les deux sont comptées, un seul e-mail les nomme.
	 */
	public function testOneEmailPerPerson(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$this->affiliate(self::EMAIL_ADMIN, FixtureLib::F6);
		$this->affiliate(self::EMAIL_ADMIN, FixtureLib::F7);

		$this->assertEquals(3, $this->countShown(), 'F2, F6 et F7');

		$this->ask(3);

		$this->assertEquals([self::EMAIL_ADMIN => 1, self::EMAIL_F2 => 1], $this->countEmails(), 'deux personnes, deux e-mails');

		$html = $this->getEmails()[self::EMAIL_ADMIN][0] ?? '';

		foreach([FixtureLib::F6, FixtureLib::F7] as $structure) {
			$this->assertTrue(str_contains($html, encode(FixtureLib::DECOR[$structure]['name'])), 'le sien nomme '.FixtureLib::DECOR[$structure]['name']);
		}

	}

	/**
	 * Deux associés ont rattaché F2 : ce que l'un accorde vaut pour la ferme, l'invitation reçue par l'un aussi, et la
	 * ferme prévenue ne l'est qu'une fois.
	 */
	public function testAssociatesCountForOneFarm(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$this->createMember(self::EMAIL_F1, FixtureLib::F2, 'admin');
		$this->affiliate(self::EMAIL_F1, FixtureLib::F2);

		$this->assertEquals(1, $this->countShown(), 'une ferme, deux associés');

		$this->setAssociate(['shareProduction' => \Set::fromArray([Community::STAFF])]);
		$this->assertEquals(0, $this->countShown(), 'le second associé accorde : la ferme partage');

		$this->setAssociate(['shareProduction' => new \Set(), 'productionInvitedAt' => '2026-12-19 10:00:00']);
		$this->assertEquals(0, $this->countShown(), 'le second associé a été invité la veille');

		$this->setAssociate(['productionInvitedAt' => NULL]);
		$this->ask(1);

		$this->assertEquals([self::EMAIL_F2 => 1], $this->countEmails(), 'le premier associé reçoit seul l\'e-mail');
		$this->assertEquals(['2026-12-20 10:00:00', '2026-12-20 10:00:00'], $this->getInvitedAt()[FixtureLib::F2], 'et la date vaut pour les deux');

	}

	public function testMemberGoneFromTheCommunity(): void {
		$this->checkUnreachable(fn(\user\User $eUser) => Member::model()->whereUser($eUser)->whereStructure(self::COMMUNITY)->update(['status' => Member::OUT]));
	}

	public function testMemberGoneFromTheFarm(): void {
		$this->checkUnreachable(fn(\user\User $eUser) => Member::model()->whereUser($eUser)->whereStructure(FixtureLib::F2)->update(['status' => Member::OUT]));
	}

	public function testMemberWithoutAddress(): void {
		$this->checkUnreachable(fn(\user\User $eUser) => \user\User::model()->whereId($eUser)->update(['email' => NULL]));
	}

	public function testClosedFarm(): void {
		$this->checkUnreachable(fn(\user\User $eUser) => Structure::model()->whereId(FixtureLib::F2)->update(['status' => Structure::CLOSED]));
	}

	/**
	 * L'auteur du rattachement parti du réseau ou de la ferme, sans adresse, ou la ferme fermée : ni comptée, ni
	 * prévenue, ni datée.
	 */
	private function checkUnreachable(\Closure $write): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->assertEquals(1, $this->countShown(), 'avant, F2 est à prévenir');

		// Hors build(), dispense des .t.php : chaque état est celui d'un geste que ce test n'éprouve pas.
		$write(\user\UserLib::getByEmail(self::EMAIL_F2));
		$this->forgetMemoized();

		$this->assertEquals(0, $this->countShown(), 'F2 n\'est plus comptée');

		$this->ask(0);

		$this->assertTrue($this->isAsked(), 'la demande est écrite');
		$this->assertEquals([], $this->countEmails(), 'aucun e-mail');
		$this->assertEquals([NULL], $this->getInvitedAt()[FixtureLib::F2], 'aucune date');

	}

	/**
	 * Une ferme est entrée entre l'écran et l'envoi : le nombre confirmé ne la compte pas, donc rien ne part.
	 */
	public function testMoreFarmsThanConfirmed(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$shown = $this->countShown();
		$this->assertEquals(1, $shown, 'l\'écran annonce une ferme');

		$this->affiliate(self::EMAIL_F4, FixtureLib::F4);

		$thrown = $this->ask($shown);

		$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Affiliation::productionInvitedAt.count'), 'l\'envoi est refusé, lu : '.$this->describeThrown($thrown));
		$this->assertTrue(str_starts_with((string)AlertUi::getError('Affiliation::productionInvitedAt.count', [2])->call(new AlertUi(), 2), '2 '), 'le refus dit le nombre à jour');
		$this->assertFalse($this->isAsked(), 'la demande n\'est pas écrite');
		$this->assertEquals([], $this->countEmails(), 'aucun e-mail');
		$this->assertEquals([FixtureLib::F1 => [NULL], FixtureLib::F2 => [NULL], FixtureLib::F4 => [NULL]], $this->getInvitedAt(), 'aucune date');

		$this->ask(3);

		$this->assertTrue($this->isAsked(), 'trois fermes confirmées pour deux restantes, la demande est écrite');
		$this->assertEquals([self::EMAIL_F2 => 1, self::EMAIL_F4 => 1], $this->countEmails(), 'et les deux fermes sont prévenues');

	}

	/**
	 * L'envoi attend la validation de la transaction qui le contient : annulée, elle n'écrit à personne.
	 */
	public function testNothingLeavesWithoutCommit(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$this->expectRefusedMail();

		$eStructure = $this->getStructure(self::COMMUNITY);

		$this->askInCallerTransaction($eStructure, commit: FALSE);
		$this->assertEquals([], $this->countEmails(), 'l\'annulation n\'envoie rien');

		$this->askInCallerTransaction($eStructure, commit: TRUE);
		$this->assertEquals([self::EMAIL_F2 => 1], $this->countEmails(), 'l\'e-mail part avec elle');

	}

	private function askInCallerTransaction(Structure $eStructure, bool $commit): void {

		Affiliation::model()->beginTransaction();

		AffiliationLib::askProduction($eStructure, 1);

		$this->assertEquals(['2026-12-20 10:00:00'], $this->getInvitedAt()[FixtureLib::F2], 'F2 est datée');
		$this->assertEquals([], $this->countEmails(), 'rien ne part avant la validation');

		if($commit) {
			Affiliation::model()->commit();
		} else {
			Affiliation::model()->rollBack();
		}

	}

	/**
	 * Un envoi qui tait le nombre n'a rien confirmé, et seul l'administrateur du réseau demande.
	 */
	public function testForgedRequests(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$thrown = $this->ask(NULL);
		$this->assertTrue($thrown instanceof \NotExpectedAction, 'sans nombre, lu : '.$this->describeThrown($thrown));

		foreach([self::EMAIL_ADVISOR, self::EMAIL_F2, self::EMAIL_F4] as $email) {
			$thrown = $this->ask(1, email: $email);
			$this->assertTrue($thrown instanceof \NotAllowedAction, $email.' ne demande rien au nom du réseau, lu : '.$this->describeThrown($thrown));
		}

		$this->assertFalse($this->isAsked(), 'la demande n\'est pas écrite');
		$this->assertEquals([], $this->countEmails(), 'aucun e-mail');

	}

	/**
	 * L'interrupteur demande confirmation quand une ferme sera prévenue, et poste le nombre qu'il a montré.
	 */
	public function testSwitchConfirms(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$switch = $this->getSwitch(self::COMMUNITY);

		$this->assertEquals('1', $switch?->getAttribute('post-structures'), 'l\'interrupteur poste le nombre');
		$this->assertTrue(str_contains($switch?->getAttribute('data-confirm') ?? '', '1 ferme sera'), 'et le fait confirmer, lu : '.$switch?->getAttribute('data-confirm'));

		$this->setInvitedAt(FixtureLib::F2, '2026-12-19 10:00:00');
		$switch = $this->getSwitch(self::COMMUNITY);

		$this->assertEquals('0', $switch?->getAttribute('post-structures'), 'personne à prévenir : le nombre part quand même');
		$this->assertFalse($switch?->hasAttribute('data-confirm') ?? TRUE, 'sans confirmation');

		$this->setAsked(TRUE);
		$this->setInvitedAt(FixtureLib::F2, NULL);
		$switch = $this->getSwitch(self::COMMUNITY);

		$this->assertEquals('0', $switch?->getAttribute('post-value'), 'la demande faite, l\'interrupteur l\'éteint');
		$this->assertFalse($switch?->hasAttribute('data-confirm') ?? TRUE, 'sans confirmation');

		$this->assertEquals(NULL, $this->getSwitch(FixtureLib::G2), 'une formation n\'a pas d\'interrupteur');

	}

	/**
	 * Le décor vérifié, puis le point de départ de chaque cas : G3, qui n'a pas d'administrateur et demande déjà ces
	 * données, en reçoit un et cesse de les demander.
	 */
	private function assertDecor(): bool {

		$gaps = FixtureLib::check([self::COMMUNITY, FixtureLib::G2, FixtureLib::F1, FixtureLib::F2, FixtureLib::F4, FixtureLib::F6, FixtureLib::F7]);

		if($this->assertDecorPresent($gaps === [], 'les structures G3, G2, F1, F2, F4, F6 et F7 du décor ('.implode(' ; ', $gaps).')') === FALSE) {
			return FALSE;
		}

		$this->createMember(self::EMAIL_ADMIN, self::COMMUNITY, 'admin');
		$this->setAsked(FALSE);

		return TRUE;

	}

	private function getStructure(int $id): Structure {
		return StructureLib::getById($id, Structure::getSelection());
	}

	/** L'interrupteur passé par l'administrateur du réseau, avec le nombre que son écran lui montrait. */
	private function ask(?int $confirmed, int $value = 1, string $email = self::EMAIL_ADMIN): \Throwable {

		$this->forgetMemoized();

		$input = ['id' => (string)self::COMMUNITY, 'right' => 'shareProduction', 'audience' => (string)Community::STAFF, 'value' => (string)$value];

		if($confirmed !== NULL) {
			$input['structures'] = (string)$confirmed;
		}

		$thrown = $this->replayPage('structure/community', 'doUpdateShare', 'POST', \user\UserLib::getByEmail($email), $input);

		$this->forgetMemoized();

		return $thrown;

	}

	/** Le nombre que le paramétrage prépare pour l'interrupteur, lu sur la page. */
	private function countShown(): int {
		return $this->readSettings(self::COMMUNITY)['structuresToAsk'];
	}

	private function readSettings(int $structure): Structure {

		$this->forgetMemoized();

		$email = ($structure === self::COMMUNITY) ? self::EMAIL_ADMIN : 'decor.g2.enseignant@example.org';
		$data = new \stdClass();

		$thrown = $this->replayPage('structure/structure', 'update', 'GET', \user\UserLib::getByEmail($email), ['id' => (string)$structure], data: $data);

		if(($data->e ?? NULL) instanceof Structure === FALSE or $data->e->offsetExists('structuresToAsk') === FALSE) {
			throw new \Exception('le paramétrage de '.$structure.' ne s\'ouvre pas : '.$this->describeThrown($thrown));
		}

		return $data->e;

	}

	/** L'interrupteur de la production tel que le paramétrage le rend, NULL quand le groupe n'en a pas. */
	private function getSwitch(int $structure): ?\DOMElement {

		$eStructure = $this->readSettings($structure);

		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="utf-8"?>'.new StructureCommunityUi()->getShareForm($eStructure, $eStructure->community()));

		return new \DOMXPath($document)->query('//button[@post-right="shareproduction" or @post-right="shareProduction"]')->item(0);

	}

	private function setAsked(bool $asked): void {

		// Hors build(), dispense des .t.php : la demande d'un réseau se règle d'un droit à la fois par la route qu'on éprouve.
		$eCommunity = CommunityLib::getByStructure($this->getStructure(self::COMMUNITY));
		$eCommunity['shareProduction'] = $asked ? \Set::fromArray([Community::STAFF]) : new \Set();
		CommunityLib::update($eCommunity, ['shareProduction']);

		$this->forgetMemoized();

	}

	private function isAsked(): bool {
		return $this->getStructure(self::COMMUNITY)->askedCommunityAudiences('shareProduction') === [Community::STAFF];
	}

	private function createMember(string $email, int $structure, string $role): void {

		$eStructure = $this->getStructure($structure);

		// Hors build(), dispense des .t.php : l'adhésion est le décor du cas.
		MemberLib::create(new Member([
			'user' => \user\UserLib::getByEmail($email),
			'structure' => $eStructure,
			'role' => RoleLib::getOne($eStructure, $role),
			'status' => Member::IN
		]));

		$this->forgetMemoized();

	}

	/** Cette personne entre dans le réseau si elle n'y est pas, et y rattache la ferme sans rien accorder. */
	private function affiliate(string $email, int $structure): void {

		$eStructureCommunity = $this->getStructure(self::COMMUNITY);
		$eUser = \user\UserLib::getByEmail($email);

		if(MemberLib::isMember($eUser, $eStructureCommunity) === FALSE) {
			$this->createMember($email, self::COMMUNITY, 'member');
		}

		$fw = new \FailWatch();

		AffiliationLib::create(new Affiliation([
			'user' => $eUser,
			'structureProducer' => $this->getStructure($structure),
			'structureCommunity' => $eStructureCommunity
		]), []);

		$this->assertTrue($fw->ok(), 'la ferme '.$structure.' est rattachée, lu : '.json_encode($fw->get()));
		$this->forgetMemoized();

	}

	/** Le rattachement de F2 par son second associé. */
	private function setAssociate(array $values): void {

		// Hors build(), dispense des .t.php : `AffiliationLib` écrit un accord sur tous les rattachements de la ferme.
		Affiliation::model()
			->whereStructureCommunity(self::COMMUNITY)
			->whereStructureProducer(FixtureLib::F2)
			->whereUser(\user\UserLib::getByEmail(self::EMAIL_F1))
			->update($values);

	}

	private function setInvitedAt(int $structure, ?string $invitedAt): void {

		// Hors build(), dispense des .t.php : la date d'un geste passé.
		Affiliation::model()
			->whereStructureCommunity(self::COMMUNITY)
			->whereStructureProducer($structure)
			->update(['productionInvitedAt' => $invitedAt]);

	}

	/** La date d'invitation de chaque ferme du réseau, sur chacun de ses rattachements. */
	private function getInvitedAt(): array {

		$cAffiliation = Affiliation::model()
			->select(['structureProducer', 'productionInvitedAt'])
			->whereStructureCommunity(self::COMMUNITY)
			->sort(['structureProducer' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		$dates = [];

		foreach($cAffiliation as $eAffiliation) {
			$dates[$eAffiliation['structureProducer']['id']][] = $eAffiliation['productionInvitedAt'];
		}

		return $dates;

	}

	/** Les e-mails enregistrés depuis le début du cas, leur contenu rangé par adresse. */
	private function getEmails(): array {

		$cEmail = \mail\Email::model()
			->select(['to', 'html'])
			->where('id', '>', $this->emailLast)
			->sort('to')
			->getCollection();

		$emails = [];

		foreach($cEmail as $eEmail) {
			$emails[$eEmail['to']][] = $eEmail['html'];
		}

		return $emails;

	}

	private function countEmails(): array {
		return array_map(fn(array $contents) => count($contents), $this->getEmails());
	}

	/** Le membre en ligne et la demande du groupe sont mémoïsés par processus : chaque état se relit. */
	private function forgetMemoized(): void {

		foreach([Structure::class, ConfigurationLib::class, FeatureLib::class, MemberLib::class, AffiliationLib::class] as $class) {

			foreach(new \ReflectionClass($class)->getProperties(\ReflectionProperty::IS_STATIC) as $property) {

				if($property->getDeclaringClass()->getName() === $class and $property->hasDefaultValue()) {
					$property->setValue(NULL, $property->getDefaultValue());
				}

			}

		}

	}

}
?>
