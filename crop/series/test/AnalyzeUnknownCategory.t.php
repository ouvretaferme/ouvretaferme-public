<?php
namespace series;

/**
 * Les analyses du temps de travail et des cultures reçoivent un onglet qu'elles ne connaissent pas, d'une
 * adresse ancienne ou retouchée (`?category=inconnu`) : elles ouvrent l'onglet retenu, comme pour une année inconnue,
 * au lieu de lever.
 *
 * Lancement : dev/test package=series file=AnalyzeUnknownCategory
 */
class AnalyzeUnknownCategoryTest extends \planning\HarvestFixtureTest {

	public function testUnknownCategoryOpensTheSavedOne(): void {

		if($this->requireMember() === FALSE) {
			return;
		}

		// Un temps et une saison du décor : chaque page a une année à montrer, donc un onglet à choisir
		$this->createTimesheet($this->createTask(status: Task::DONE), 1.0);

		foreach(['planning', 'cultures'] as $page) {

			$path = 'ferme/'.$this->eStructure['id'].'/analyses/'.$page;

			foreach(['inconnu', ['x']] as $category) {

				$action = $this->executeHttp($path, ['id' => $this->eStructure['id'], 'category' => $category]);

				$this->assertTrue($action instanceof \ViewAction, $page.' : l\'onglet '.json_encode($category).' ouvre une page, pas une erreur : '.($action === NULL ? 'rien' : get_class($action)));

			}

		}

	}

	/**
	 * La page entière, en requête `http` comme le routeur la pose : ses routes ne se déclarent pas en ligne de commande.
	 * Le mode se rend en `finally`, comme `amap\AmapFixtureTest::readOrigin()`.
	 */
	private function executeHttp(string $path, array $get): ?\Action {

		$property = new \ReflectionProperty(\Route::class, 'requestedWith');
		$initial = $property->getValue();

		// Hors ligne de commande, `\main\PageLib::common()` relit dans la session ce que la connexion y pose
		\session\SessionLib::set('userDeletedAt', NULL);
		$property->setValue(NULL, 'http');

		try {
			return $this->executePage($path, $get, 'GET');
		} finally {
			$property->setValue(NULL, $initial);
		}

	}

}
?>
