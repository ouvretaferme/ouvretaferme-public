<?php
namespace structure;

/**
 * Les `canRead()` des modules de la structure, et `Structure::canNote()`, jugés sur un profil refusé et sur un profil
 * admis, pour qu'une garde ramenée à `return TRUE;` rougisse.
 *
 * Aucune route ne les isole : les lectures de l'API ne jugent aucun droit (`ModuleApi::read()`), la fiche d'un rôle
 * pèse `Structure::canManage()` avant `Role::canRead()`, et la création d'une candidature à l'AMAP ou la réponse à
 * l'enquête posent toujours la personne en ligne comme propriétaire. Les éléments se construisent donc en mémoire,
 * rattachés à F1 ou au compte de son administratrice, et la personne en ligne change d'un cas à l'autre.
 *
 * Profils : l'administratrice de F1, un salarié de F1 (planning limité), la comptable de F1 (ni planning, ni vente,
 * ni observation de la production) et un compte qui n'adhère à rien.
 *
 * Lancement : dev/test package=structure file=ReadGuards
 */
class ReadGuardsTest extends \dev\TransactionTest {

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';
	const EMAIL_EMPLOYEE = 'decor.f1.planning@example.org';
	const EMAIL_ACCOUNTANT = 'decor.f1.comptable@example.org';
	const EMAIL_OUTSIDER = 'decor.sans.structure@example.org';

	/** @var \user\User[] */
	private array $users = [];

	private Structure $eStructure;

	private \user\User $eUserInitial;
	private array $visitorUsersInitial;
	private array $adminInitial;

	private ?string $decorFailure = NULL;

	protected function getTransactionModel(): \ModuleModel {
		return Member::model();
	}

	public function init(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->visitorUsersInitial = StructureSetting::$visitorUsers;
		$this->adminInitial = \user\UserSetting::$admin;

		try {
			$this->readDecor();
		} catch(\Throwable $e) {
			$this->decorFailure = $e->getMessage();
		}

	}

	public function setUp(): void {

		parent::setUp();

		// Ni l'équipe du site ni les visiteurs des réseaux ne décident du profil : les comptes du test en sortent.
		StructureSetting::$visitorUsers = [];
		\user\UserSetting::$admin = array_values(array_diff($this->adminInitial, array_map(fn(\user\User $eUser) => $eUser['id'], $this->users)));
		MemberLib::clearCache();

	}

	public function tearDown(): void {

		$this->restore();

		parent::tearDown();

	}

	public function finalize(): void {
		$this->restore();
	}

	/** Lire une structure : qui en est membre, pas qui n'y adhère pas. */
	public function testMembership(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$elements = [
			'Invite' => new Invite(['structure' => $this->eStructure]),
			'Member' => new Member(['structure' => $this->eStructure]),
			'Production' => new Production(['structure' => $this->eStructure]),
			'System' => new System(['structure' => $this->eStructure]),
			'Section' => new Section(['structure' => $this->eStructure]),
		];

		$this->assertReads($elements, self::EMAIL_EMPLOYEE, TRUE, 'salarié de F1');
		$this->assertReads($elements, self::EMAIL_OUTSIDER, FALSE, 'compte qui n\'adhère à rien');

	}

	/** Lire les réglages et les rôles d'une structure : qui la gère, pas un salarié. */
	public function testManagement(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$elements = [
			'Configuration' => new Configuration(['structure' => $this->eStructure]),
			'Role' => new Role(['structure' => $this->eStructure]),
		];

		$this->assertReads($elements, self::EMAIL_ADMIN, TRUE, 'administratrice de F1');
		$this->assertReads($elements, self::EMAIL_EMPLOYEE, FALSE, 'salarié de F1');
		$this->assertReads($elements, self::EMAIL_OUTSIDER, FALSE, 'compte qui n\'adhère à rien');

	}

	/** Une candidature à l'AMAP et une réponse à l'enquête ne se lisent que par leur auteur. */
	public function testOwner(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eUserOwner = $this->users[self::EMAIL_ADMIN];

		$elements = [
			'BetaAmap' => new BetaAmap(['user' => $eUserOwner]),
			'ProducerSurvey' => new ProducerSurvey(['user' => $eUserOwner]),
		];

		$this->assertReads($elements, self::EMAIL_ADMIN, TRUE, 'son auteur');
		$this->assertReads($elements, self::EMAIL_EMPLOYEE, FALSE, 'un autre compte');

		// Sans auteur, personne ne lit, pas même la personne en ligne
		$this->assertReads([
			'BetaAmap' => new BetaAmap(['user' => new \user\User()]),
			'ProducerSurvey' => new ProducerSurvey(['user' => new \user\User()]),
		], self::EMAIL_ADMIN, FALSE, 'élément sans auteur');

	}

	/** Les notes se lisent par un membre qui planifie, observe la production ou vend, pas par un membre sans ces droits. */
	public function testNote(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->connect(self::EMAIL_ACCOUNTANT);

		$eMember = $this->eStructure->getMember();

		$this->assertEquals(
			[TRUE, FALSE, Role::DENIED, FALSE, FALSE],
			[$eMember->notEmpty(), $eMember['role']['admin'], $eMember['role']['planning'], $eMember['role']['selling'], $eMember['role']['productionObserve']],
			'précondition : la comptable de F1 en est membre, sans planning, vente ni observation de la production'
		);

		$this->assertEquals(FALSE, $this->eStructure->canNote(), 'Structure::canNote(), comptable de F1');

		$this->connect(self::EMAIL_OUTSIDER);
		$this->assertEquals(FALSE, $this->eStructure->canNote(), 'Structure::canNote(), compte qui n\'adhère à rien');

		$this->connect(self::EMAIL_EMPLOYEE);
		$this->assertEquals(TRUE, $this->eStructure->canNote(), 'Structure::canNote(), salarié de F1');

	}

	private function assertReads(array $elements, string $email, bool $expected, string $profile): void {

		$this->connect($email);

		foreach($elements as $module => $e) {
			$this->assertEquals($expected, $e->canRead(), $module.'::canRead(), '.$profile);
		}

	}

	private function connect(string $email): void {

		\user\ConnectionLib::setOnline($this->users[$email]);
		MemberLib::clearCache();

	}

	private function requireDecor(): bool {
		return $this->assertDecorPresent($this->decorFailure === NULL, 'décor des tests de F1 : '.$this->decorFailure);
	}

	private function readDecor(): void {

		$gaps = FixtureLib::check([FixtureLib::F1]);

		if($gaps !== []) {
			throw new \Exception(implode(' ; ', $gaps));
		}

		$emails = [self::EMAIL_ADMIN, self::EMAIL_EMPLOYEE, self::EMAIL_ACCOUNTANT, self::EMAIL_OUTSIDER];

		$cUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('IN', $emails)
			->getCollection(index: 'email');

		foreach($emails as $email) {

			if($cUser->offsetExists($email) === FALSE) {
				throw new \Exception('le compte '.$email.' est absent');
			}

			$this->users[$email] = $cUser[$email];

		}

		$this->eStructure = Structure::model()
			->select(Structure::getSelection())
			->whereId(FixtureLib::F1)
			->get();

	}

	private function restore(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);
		StructureSetting::$visitorUsers = $this->visitorUsersInitial;
		\user\UserSetting::$admin = $this->adminInitial;
		MemberLib::clearCache();

	}

}
?>
