<?php
namespace work;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le formulaire du matériel demande les types de l'intervention choisie à chaque changement (`Routine.refresh()`). Revenir à
 * « Non, matériel polyvalent » envoie un choix vide : le champ des types se vide, au lieu d'un refus.
 *
 * Lancement : dev/test package=work file=ToolRoutinesField
 */
class ToolRoutinesFieldTest extends WorkFixtureTest {

	use \structure\PageReplayFixture;

	public function testAToolWithoutActionHasNoRoutine(): void {

		$this->assertEquals([], $this->getRoutines(''));

	}

	public function testAnActionGivesItsRoutines(): void {

		if($this->requireAction(ACTION_SEMIS_PEPINIERE) === FALSE) {
			return;
		}

		$routines = $this->getRoutines((string)$this->getAction(ACTION_SEMIS_PEPINIERE)['id']);

		$this->assertTrue(is_array($routines) and $routines !== [], 'le semis en pépinière a ses types');

	}

	public function testAnUnknownActionIsRefused(): void {

		foreach(['999999999', '0', 'abc'] as $action) {
			$this->assertTrue($this->getRoutines($action) instanceof \NotExistsAction, 'intervention « '.$action.' »');
		}

	}

	private function getRoutines(string $action): array|\Throwable {

		$thrown = $this->replayPage('work/tool', 'getRoutinesField', 'POST', \user\UserLib::getByEmail(\structure\FixtureLib::AUTHOR), [
			'structure' => (string)$this->eStructure['id'],
			'action' => $action,
		]);

		return ($thrown instanceof \ViewAction) ? new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown)->routines : $thrown;

	}

}
?>
