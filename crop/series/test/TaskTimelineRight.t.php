<?php
namespace series;

/**
 * Les gestes que la page d'une série propose sur ses interventions, selon le rôle : la page affiche le diagramme à qui
 * observe la production, qui n'a aucun geste à y faire.
 *
 * - l'observateur n'a ni case, ni « tout cocher », ni pastille ni récolte à déplacer ;
 * - le planning limité coche, pour commenter et saisir son temps, et ne déplace rien ;
 * - le planning complet coche et déplace.
 *
 * Et le diagramme se dessine quand une étape est posée sur toute la série, sans culture.
 *
 * Lancement : dev/test package=series file=TaskTimelineRight
 */
class TaskTimelineRightTest extends \planning\HarvestFixtureTest {

	public function testEachRoleSeesItsOwnGestures(): void {

		$eSeries = $this->createSeries('Série '.uniqid());
		$eCultivation = $this->createCultivation($eSeries);

		$this->createTask($eCultivation, ACTION_PLANTATION, Task::TODO, $this->getSeason().'-W20');
		$this->createTask($eCultivation, ACTION_RECOLTE, Task::TODO, $this->getSeason().'-W30');

		Cultivation::model()->update($eCultivation, [
			'harvestWeeksExpected' => [$this->getSeason().'-W30', $this->getSeason().'-W31', $this->getSeason().'-W32']
		]);

		$eUserPlanner = $this->getMemberPlanning();

		$this->assertEquals([2, 0, 0, 0, 0], $this->getGestures($eSeries, $this->getObserver()), 'l\'observateur lit deux interventions et n\'a aucun geste');

		$eMember = \structure\Member::model()
			->select(['role'])
			->whereUser($eUserPlanner)
			->whereStructure($this->eStructure)
			->get();

		$this->setPlanning($eMember['role'], \structure\Role::FULL);

		$this->assertEquals([2, 1, 2, 2, 2], $this->getGestures($eSeries, $eUserPlanner), 'le planning complet coche et déplace');

		$this->setPlanning($eMember['role'], \structure\Role::LIMITED);

		$this->assertEquals([2, 1, 2, 0, 0], $this->getGestures($eSeries, $eUserPlanner), 'le planning limité coche sans déplacer');

	}

	public function testStepOfTheWholeSeriesIsDrawn(): void {

		$eSeries = $this->createSeries('Série '.uniqid());
		$eCultivation = $this->createCultivation($eSeries);

		$this->createTask($eCultivation, ACTION_PLANTATION, Task::TODO, $this->getSeason().'-W20');
		$this->createTask($eCultivation, ACTION_RECOLTE, Task::TODO, $this->getSeason().'-W30');

		$eTaskWhole = $this->createTask($eCultivation, ACTION_PLANTATION, Task::TODO, $this->getSeason().'-W20');
		Task::model()->update($eTaskWhole, ['cultivation' => new Cultivation(), 'plant' => new \plant\Plant()]);

		$warnings = [];

		set_error_handler(function(int $code, string $message) use(&$warnings) {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			$gestures = $this->getGestures($eSeries, $this->getObserver());
		} finally {
			restore_error_handler();
		}

		$this->assertEquals([3, 0, 0, 0, 0], $gestures, 'les trois interventions sont dessinées');
		$this->assertEquals([], $warnings, 'aucune ne lit une culture qu\'elle n\'a pas');

	}

	/** Par le Lib, qui vide les rôles de la structure du cache : une page déjà affichée les y laisse 24 h. */
	private function setPlanning(\structure\Role $eRole, string $planning): void {

		$eRole['structure'] = $this->eStructure;
		$eRole['planning'] = $planning;

		\structure\RoleLib::update($eRole, ['planning']);

	}

	/** Pastilles, « tout cocher », cases, pastilles à déplacer, bords de récolte à déplacer. */
	private function getGestures(Series $eSeries, \user\User $eUser): array {

		$eUserInitial = \user\ConnectionLib::getOnline();

		\user\ConnectionLib::setOnline($eUser);
		\structure\MemberLib::clearCache();

		try {

			$action = $this->executePage('ferme/'.$this->eStructure['id'].'/serie/'.$eSeries['id'], [], 'GET');

			if($this->assertTrue($action instanceof \ViewAction, 'la page de la série s\'ouvre pour '.$eUser['email']) === FALSE) {
				return [];
			}

			[, , $html] = $this->runView('/ferme/{structure}/serie/{id@int}', $action, 'series', 'series');

		} finally {
			\user\ConnectionLib::setOnline($eUserInitial);
			\structure\MemberLib::clearCache();
		}

		$wrapper = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html.'</body>', LIBXML_NOERROR)
			->querySelector('#series-task-wrapper');

		return array_map(fn(string $selector) => $wrapper->querySelectorAll($selector)->length, [
			'.flow-timeline-pill',
			'input.batch-all',
			'.flow-timeline-select input',
			'.flow-timeline-pill-movable',
			'.flow-timeline-harvest-bound'
		]);

	}

	private function getObserver(): \user\User {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f1.observateur@example.org')
			->get();

		$this->assertDecorPresent($eUser->notEmpty(), 'compte decor.f1.observateur@example.org introuvable : monte le décor par dev/test package=structure file=Fixture');

		return $eUser;

	}

}
?>
