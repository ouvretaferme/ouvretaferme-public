<?php
namespace structure;

require_once __DIR__.'/PageReplayFixture.php';

/**
 * Une route que son écran appelle ne s'ouvre pas plus largement que lui : le PDF du plan et le panneau d'une parcelle
 * demandent la production, comme le plan (`MapLib::load()`), et le PDF des semences et plants demande l'analyse de la
 * production, comme `/ferme/{id}/semences-plants`.
 *
 * Lancement : dev/test package=structure file=ScreenRight
 */
class ScreenRightTest extends \dev\ApiTest {

	use PageReplayFixture;

	const string EMAIL = 'decor.f1.observateur@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return new RoleModel();
	}

	public function setUp(): void {

		parent::setUp();

		\main\PdfLib::setBlank(TRUE);

	}

	/** Les rôles d'une structure se gardent aussi dans Redis, que l'annulation de la transaction n'atteint pas. */
	public function tearDown(): void {

		\main\PdfLib::setBlank(FALSE);

		parent::tearDown();

		RoleLib::deleteCache($this->eStructure);
		MemberLib::clearCache();

	}

	public function testPlanNeedsTheProduction(): void {

		$zone = $this->callApi('POST', 'zone', body: ['name' => 'Parcelle du décor', 'area' => 10000, 'coordinates' => NULL, 'seasonFirst' => NULL])['body']['id'];

		$download = fn(\user\User $eUser) => $this->replayPage('map/map', 'downloadPlan', 'GET', $eUser, ['id' => $this->eStructure['id'], 'season' => date('Y')]);
		$panel = fn(\user\User $eUser) => $this->replayPage('map/map', 'getZone', 'GET', $eUser, ['structure' => $this->eStructure['id'], 'zone' => $zone, 'season' => date('Y')]);

		$eUserPlanning = $this->getUserWith(['planning' => Role::LIMITED]);

		$this->assertAction(\PdfAction::class, $download($eUserPlanning), 'le PDF du plan s\'ouvre à qui lit le planning');
		$this->assertAction(\ViewAction::class, $panel($eUserPlanning), 'le panneau d\'une parcelle aussi');

		$eUserSeller = $this->getUserWith(['selling' => TRUE]);

		$this->assertAction(\NotAllowedAction::class, $download($eUserSeller), 'le PDF du plan se refuse à qui n\'a que les ventes');
		$this->assertAction(\NotAllowedAction::class, $panel($eUserSeller), 'le panneau d\'une parcelle aussi');

	}

	public function testSeedlingNeedsTheAnalysis(): void {

		$cases = [
			'l\'analyse de la production' => [['productionAnalyze' => TRUE], \PdfAction::class, \ViewAction::class],
			'le planning limité' => [['planning' => Role::LIMITED], \NotAllowedAction::class, \NotAllowedAction::class],
			'l\'observation de la production' => [['productionObserve' => TRUE], \NotAllowedAction::class, \NotAllowedAction::class],
		];

		foreach($cases as $label => [$rights, $download, $screen]) {

			$eUser = $this->getUserWith($rights);

			$this->assertAction($screen, $this->replayPage('series/index', '/ferme/{id}/semences-plants', 'GET', $eUser, ['id' => $this->eStructure['id']]), 'l\'écran des semences et plants, avec '.$label);
			$this->assertAction($download, $this->replayPage('series/series', 'downloadSeedling', 'GET', $eUser, ['id' => $this->eStructure['id'], 'season' => date('Y')]), 'son PDF, avec '.$label);

		}

	}

	private function assertAction(string $expected, \Throwable $thrown, string $message): void {
		$this->assertTrue($thrown instanceof $expected, $message.' ('.$this->describeThrown($thrown).')');
	}

	/** Un membre de la structure qui n'a que les droits de `$rights`. */
	private function getUserWith(array $rights): \user\User {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(self::EMAIL)
			->get();

		$this->assertDecorPresent($eUser->notEmpty(), 'le compte '.self::EMAIL.', monté par dev/test package=structure file=Fixture');

		// Sans build() : le rôle n'a qu'un nom à vérifier, posé par le test, et ses droits sont le cas éprouvé
		$eRole = new Role($rights + [
			'name' => 'zzTest '.uniqid(),
			'fqn' => NULL,
			'structure' => $this->eStructure,
			'admin' => FALSE,
			'planning' => Role::DENIED,
		]);

		RoleLib::create($eRole);

		$eMember = MemberLib::getByUserAndStructure($eUser, $this->eStructure);

		$this->assertDecorPresent($eMember->notEmpty(), 'le compte '.self::EMAIL.' est membre de la structure du décor');

		$eMember['role'] = $eRole;

		MemberLib::update($eMember, ['role']);
		MemberLib::clearCache();

		return $eUser;

	}

}
?>
