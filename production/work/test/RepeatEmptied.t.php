<?php
namespace work;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Supprimer une action ou une catégorie que seule une répétition cite encore.
 *
 * L'usage ne se lisait que sur les interventions. Une répétition dont toutes les interventions ont été supprimées gardait donc
 * une action ou une catégorie disparue. En cours, elle en posait de nouvelles la semaine suivante. Terminée, elle arrêtait
 * l'archive des données de la structure, où l'action et la catégorie d'une répétition sont obligatoires.
 *
 * Lancement : dev/test package=work file=RepeatEmptied
 */
class RepeatEmptiedTest extends WorkFixtureTest {

	use \structure\PageReplayFixture;

	/** Écrite sans RepeatLib, qui poserait ses interventions : le cas veut une répétition qui n'en a plus. */
	private function createRepeat(Action $eAction, Category $eCategory, bool $completed): \series\Repeat {

		$week = \Clock::week();

		$eRepeat = new \series\Repeat([
			'structure' => $this->eStructure,
			'action' => $eAction,
			'category' => $eCategory,
			'status' => \series\Repeat::TODO,
			'frequency' => \series\Repeat::W1,
			'start' => week_date_starts($week),
			'current' => week_date_starts($week),
			'stop' => $completed ? $week : NULL,
			'completed' => $completed,
			'createdBy' => $this->getAdmin(),
		]);

		\series\Repeat::model()->insert($eRepeat);

		return $eRepeat;

	}

	private function createCategory(): Category {

		$eCategory = new Category(['structure' => $this->eStructure]);

		$fw = new \FailWatch();
		$eCategory->build(CategoryLib::getPropertiesCreate(), ['name' => 'Catégorie à supprimer']);
		$fw->validate();

		CategoryLib::create($eCategory);

		return $eCategory;

	}

	private function deleteByPage(string $page, Action|Category $e): ?\Throwable {

		return $this->replayPage($page, 'doDelete', 'POST', $this->getAdmin(), [
			'structure' => $this->eStructure['id'],
			'id' => $e['id'],
		]);

	}

	private function hasRepeat(\series\Repeat $eRepeat): bool {
		return \series\Repeat::model()->whereId($eRepeat)->exists();
	}

	private function requireDecor(): bool {

		return (
			$this->requireCategory(CATEGORIE_PRODUCTION) and
			$this->assertDecorPresent($this->getAdmin()->notEmpty(), 'l\'administrateur du décor')
		);

	}

	/** Terminée et vide, la répétition part avec l'action, et celle d'une autre action reste. */
	public function testAFinishedRepeatLeavesWithItsAction(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eAction = $this->createAction();
		$eRepeat = $this->createRepeat($eAction, $this->getCategory(CATEGORIE_PRODUCTION), TRUE);
		$eRepeatKept = $this->createRepeat($this->createAction(), $this->getCategory(CATEGORIE_PRODUCTION), TRUE);

		$thrown = $this->deleteByPage('work/action', $eAction);

		$this->assertTrue($thrown instanceof \ViewAction, 'la suppression est refusée : '.$this->describeThrown($thrown));
		$this->assertFalse(Action::model()->whereId($eAction)->exists(), 'l\'action est supprimée');
		$this->assertFalse($this->hasRepeat($eRepeat), 'sa répétition part avec elle');
		$this->assertTrue($this->hasRepeat($eRepeatKept), 'celle d\'une autre action reste');

	}

	/** En cours, la répétition poserait des interventions sans action : l'action sert encore. */
	public function testARunningRepeatKeepsItsAction(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eAction = $this->createAction();
		$eMethod = $this->createMethod($eAction);
		$eRepeat = $this->createRepeat($eAction, $this->getCategory(CATEGORIE_PRODUCTION), FALSE);

		$thrown = $this->deleteByPage('work/action', $eAction);

		$this->assertTrue($thrown instanceof \FailAction and str_contains($this->describeThrown($thrown), 'deleteUsed'), 'le refus : '.$this->describeThrown($thrown));
		$this->assertTrue(Action::model()->whereId($eAction)->exists(), 'l\'action reste');
		$this->assertTrue(Method::model()->whereId($eMethod)->exists(), 'sa méthode aussi');
		$this->assertTrue($this->hasRepeat($eRepeat), 'et la répétition');

	}

	/** La catégorie suit la même règle, dans les deux cas. */
	public function testTheCategoryFollowsTheSameRule(): void {

		if($this->requireDecor() === FALSE or $this->requireCategorySlot() === FALSE) {
			return;
		}

		$eCategory = $this->createCategory();
		$eRepeat = $this->createRepeat($this->createAction(), $eCategory, FALSE);

		$thrown = $this->deleteByPage('work/category', $eCategory);

		$this->assertTrue($thrown instanceof \FailAction and str_contains($this->describeThrown($thrown), 'deleteUsed'), 'le refus : '.$this->describeThrown($thrown));
		$this->assertTrue(Category::model()->whereId($eCategory)->exists(), 'la catégorie reste');
		$this->assertTrue($this->hasRepeat($eRepeat), 'et la répétition');

		// Écrite sans RepeatLib::update(), qui recalculerait la fin : le cas veut la même répétition, terminée
		\series\Repeat::model()->update($eRepeat, ['completed' => TRUE]);

		$thrown = $this->deleteByPage('work/category', $eCategory);

		$this->assertTrue($thrown instanceof \ViewAction, 'la suppression est refusée : '.$this->describeThrown($thrown));
		$this->assertFalse(Category::model()->whereId($eCategory)->exists(), 'la catégorie est supprimée');
		$this->assertFalse($this->hasRepeat($eRepeat), 'sa répétition part avec elle');

	}

}
?>
