<?php
namespace structure;

require_once __DIR__.'/PageReplayFixture.php';

/**
 * Les pages d'un groupe ouvertes depuis un écran que quelqu'un d'autre a dépassé : une fonctionnalité éteinte, un
 * membre parti. Le clic et l'adresse ouverte en page entière disent ce qui a changé, et le droit se juge avant : qui
 * ne l'a pas reçoit la même erreur dans tous les cas, et n'apprend rien du groupe.
 *
 * Décor : le réseau G4, son administrateur, une personne de son équipe, un membre et un compte qui n'en est pas. Une
 * transaction par méthode, annulée en `tearDown()`.
 *
 * Lancement : dev/test package=structure file=CommunityStale
 */
class CommunityStaleTest extends \dev\TransactionTest {

	use PageReplayFixture;

	const COMMUNITY = FixtureLib::G4;

	/** Un autre groupe du même administrateur. */
	const COMMUNITY_FOREIGN = FixtureLib::G6;

	const EMAIL_ADMIN = 'decor.c.admin@example.org';

	const EMAIL_FOREIGN = 'decor.c.lecteur@example.org';

	const EMAIL_ADVISOR = 'decor.f2.admin@example.org';

	const EMAIL_MEMBER = 'decor.f1.admin@example.org';

	const EMAIL_OUTSIDE = 'decor.f4.admin@example.org';

	private \user\User $eUserInitial;

	public function init(): void {
		$this->eUserInitial = \user\ConnectionLib::getOnline();
	}

	protected function getTransactionModel(): \ModuleModel {
		return Feature::model();
	}

	public function setUp(): void {

		// Le départ d'un membre ouvre la base du groupe, et la migration qui peut y jouer validerait la transaction
		StructureLib::connectDatabase(StructureLib::getById(self::COMMUNITY));

		parent::setUp();
		$this->forgetMemoized();

	}

	public function tearDown(): void {

		parent::tearDown();
		$this->readFeatures();
		\user\ConnectionLib::setOnline($this->eUserInitial);

	}

	public function testDisabledFeatures(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$eSection = new Section([
			'structure' => $this->getStructure(self::COMMUNITY),
			'name' => 'zzTest sous-groupe',
			'status' => Section::OPEN,
		]);

		SectionLib::create($eSection);

		foreach([
			['/groupe/{id}/maraichage', [], 'hasCommunityVegetable', 'Feature::disabled', [self::EMAIL_MEMBER, self::EMAIL_OUTSIDE]],
			['/groupe/{id}/maraichage/{section@int}', ['section' => (string)$eSection['id']], 'hasCommunityVegetable', 'Feature::disabled', [self::EMAIL_MEMBER, self::EMAIL_OUTSIDE]],
			['/groupe/{id}/sous-groupes', [], 'hasCommunitySections', 'Section::disabled', [self::EMAIL_ADVISOR, self::EMAIL_MEMBER, self::EMAIL_OUTSIDE]],
		] as [$name, $input, $feature, $fail, $emailsWithoutRight]) {

			$this->setFeature($feature, TRUE);
			$this->assertPasses($name, 'GET', $input, 'allumée');

			$this->setFeature($feature, FALSE);
			$this->assertStale($fail, $name, 'GET', $input, $emailsWithoutRight);

		}

	}

	/**
	 * Un membre qui n'est plus là, et celui d'un autre groupe, reçoivent le même refus : un identifiant tapé
	 * n'apprend pas qu'il désigne quelqu'un.
	 */
	public function testMemberGone(): void {

		if($this->assertDecor() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure(self::COMMUNITY);
		$eMember = MemberLib::getByUserAndStructure(\user\UserLib::getByEmail(self::EMAIL_MEMBER), $eStructure);
		$eMemberForeign = MemberLib::getByUserAndStructure(\user\UserLib::getByEmail(self::EMAIL_FOREIGN), $this->getStructure(self::COMMUNITY_FOREIGN));

		if($this->assertDecorPresent($eMember->notEmpty() and $eMemberForeign->notEmpty(), 'un membre de G4 et un membre de G6') === FALSE) {
			return;
		}

		$input = ['member' => (string)$eMember['id']];
		$emailsWithoutRight = [self::EMAIL_ADVISOR, self::EMAIL_OUTSIDE];

		$this->assertPasses('breakMember', 'GET', $input, 'membre du groupe');
		$this->assertStale('Member::gone', 'breakMember', 'GET', ['member' => (string)$eMemberForeign['id']], $emailsWithoutRight);

		\user\ConnectionLib::setOnline(\user\UserLib::getByEmail(self::EMAIL_ADMIN));
		$fw = new \FailWatch();
		MemberLib::delete(MemberLib::getById($eMember['id']));
		\user\ConnectionLib::setOnline(new \user\User());

		$this->assertTrue($fw->ok(), 'le membre est retiré, lu : '.json_encode($fw->get()));
		$this->assertTrue(MemberLib::getById($eMember['id'])->empty(), 'et n\'a plus de ligne');

		$this->assertStale('Member::gone', 'breakMember', 'GET', $input, $emailsWithoutRight);

		$this->assertTrue(str_contains(AlertUi::getError('Member::gone', [])->call(new AlertUi(), $eStructure), StructureUi::getText($eStructure, 'of')), 'la phrase nomme le groupe par son type');

	}

	private function assertDecor(): bool {

		$gaps = FixtureLib::check([self::COMMUNITY, self::COMMUNITY_FOREIGN, FixtureLib::F4]);

		return $this->assertDecorPresent($gaps === [], 'les structures G4, G6 et F4 du décor ('.implode(' ; ', $gaps).')');

	}

	private function getStructure(int $id): Structure {
		return StructureLib::getById($id, Structure::getSelection());
	}

	/** Le membre en ligne, la demande du groupe et ses réglages sont mémoïsés par processus : chaque état se relit. */
	private function forgetMemoized(): void {

		foreach([Structure::class, ConfigurationLib::class, FeatureLib::class, MemberLib::class, AffiliationLib::class] as $class) {

			foreach(new \ReflectionClass($class)->getProperties(\ReflectionProperty::IS_STATIC) as $property) {

				if($property->getDeclaringClass()->getName() === $class and $property->hasDefaultValue()) {
					$property->setValue(NULL, $property->getDefaultValue());
				}

			}

		}

	}

	private function setFeature(string $feature, bool $value): void {

		FeatureLib::updateFeature($this->getStructure(self::COMMUNITY), $feature, $value);
		$this->readFeatures();

	}

	/**
	 * Hors ligne de commande, chaque page remet dans le mémo les fonctionnalités des structures du compte connecté
	 * (`main\PageLib::common()`), que `StructureLib::getOnline()` garde pour tout le processus, sans méthode pour les
	 * oublier : celles du groupe s'y relisent après chaque écriture, et après l'annulation de la transaction.
	 */
	private function readFeatures(): void {

		$this->forgetMemoized();

		$eUserOnlineInitial = \user\ConnectionLib::getOnline();

		foreach([self::EMAIL_ADMIN, self::EMAIL_ADVISOR, self::EMAIL_MEMBER] as $email) {

			\user\ConnectionLib::setOnline(\user\UserLib::getByEmail($email));

			$eStructure = StructureLib::getOnline()[Structure::COMMUNITY][self::COMMUNITY];
			$eStructure['feature'] = FeatureLib::readByStructure($eStructure);

		}

		\user\ConnectionLib::setOnline($eUserOnlineInitial);

	}

	/** Une route de la page du groupe, demandée par un clic (`ajax`) ou en page entière (`http`). */
	private function play(string $requestedWith, string $name, string $method, string $email, array $input): \Throwable {

		$this->forgetMemoized();

		$property = new \ReflectionProperty(\Route::class, 'requestedWith');
		$requestedWithInitial = $property->getValue();

		// Hors ligne de commande, `\main\PageLib::common()` relit dans la session ce que la connexion y pose
		\session\SessionLib::set('userDeletedAt', NULL);
		$property->setValue(NULL, $requestedWith);

		try {
			return $this->replayPage('structure/community', $name, $method, \user\UserLib::getByEmail($email), ['id' => (string)self::COMMUNITY] + $input);
		} finally {
			$property->setValue(NULL, $requestedWithInitial);
		}

	}

	private function assertPasses(string $name, string $method, array $input, string $case): void {

		foreach(['ajax', 'http'] as $requestedWith) {
			$thrown = $this->play($requestedWith, $name, $method, self::EMAIL_ADMIN, $input);
			$this->assertTrue($thrown instanceof \ViewAction, $name.', '.$case.', '.$requestedWith.' : la page s\'ouvre, lu : '.$this->describeThrown($thrown));
		}

	}

	private function assertStale(string $fail, string $name, string $method, array $input, array $emailsWithoutRight): void {

		$this->assertTrue(AlertUi::getError($fail, []) !== NULL, $fail.' a son message');

		foreach(['ajax', 'http'] as $requestedWith) {

			$thrown = $this->play($requestedWith, $name, $method, self::EMAIL_ADMIN, $input);
			$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has($fail), $name.', '.$requestedWith.' : la page dit '.$fail.', lu : '.$this->describeThrown($thrown));

			foreach($emailsWithoutRight as $email) {
				$thrown = $this->play($requestedWith, $name, $method, $email, $input);
				$this->assertTrue($thrown instanceof \NotAllowedAction, $name.', '.$requestedWith.' : '.$email.', sans droit, garde l\'erreur, lu : '.$this->describeThrown($thrown));
			}

		}

	}

}
?>
