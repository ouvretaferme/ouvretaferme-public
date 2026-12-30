<?php
namespace main;

/**
 * Un formulaire ouvert en pleine page prend les couleurs de l'univers que sa vue pose dans `$section`, par
 * le jeton `structure-<univers>` de `data-template`, que `reboot.css` lit. Sans univers, le gabarit reste
 * `panel` seul, et une vue qui n'en demande pas garde ses couleurs.
 *
 * Un panneau de l'administration, reconnu à sa page, prend les mots de l'administration, et aucun autre ne les prend.
 *
 * Non joué ici : la couleur rendue, mesurée dans Chrome, et les feuilles du panneau, jouées par `learning/EditionNight`.
 *
 * Lancement : dev/test package=main file=PanelSection
 */
class PanelSectionTest extends \Test {

	public function testWithoutSection(): void {

		$this->assertEquals('panel', $this->getTemplate(new \PanelTemplate()), 'sans univers, le gabarit reste panel seul');

	}

	public function testWithSection(): void {

		$t = new \PanelTemplate();
		$t->section = 'production';

		$this->assertEquals('panel structure-production', $this->getTemplate($t), 'avec un univers, le gabarit porte le jeton que reboot.css lit');

	}

	/**
	 * L'administration est un package (`main/admin`) et un dossier des autres : les deux s'écrivent autrement dans la page demandée.
	 */
	public function testAdministration(): void {

		$request = new \ReflectionProperty(\Page::class, 'currentRequest');
		$requestInitial = $request->getValue();

		$templates = [];

		try {

			foreach(['admin/statistics', 'api/admin/index', 'learning/chapter'] as $page) {
				$request->setValue(NULL, $page);
				$templates[$page] = $this->getTemplate(new \PanelTemplate());
			}

		} finally {
			$request->setValue(NULL, $requestInitial);
		}

		$this->assertEquals([
			'admin/statistics' => 'panel admin night',
			'api/admin/index' => 'panel admin night',
			'learning/chapter' => 'panel',
		], $templates, 'un panneau de l\'administration en prend les couleurs, celui d\'un utilisateur garde les siennes');

	}

	private function getTemplate(\PanelTemplate $t): string {
		return new \ReflectionMethod(\PanelTemplate::class, 'getTemplate')->invoke($t);
	}

}
?>
