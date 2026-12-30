<?php
namespace util;

require_once __DIR__.'/ScreenNodeFixture.php';

/**
 * Dans une barre de sélection, le titre et sa croix dépassent au-dessus des boutons. Un menu ouvert vers le haut se pose
 * au-dessus d'eux (`Lime.Dropdown`, `lime.js`) : sur la croix, le clic qui annule la sélection tombe sur une entrée du menu.
 *
 * La barre est celle de `BatchUi`, le placement celui de `openAround()`. Les hauteurs sont posées par le test, node n'ayant
 * pas de mise en page.
 *
 * Lancement : dev/test package=util file=DropdownBatch
 */
class DropdownBatchTest extends \Test {

	use ScreenNodeFixture;

	// Le titre commence 37 px au-dessus du bouton, et 5 px séparent le menu de ce qui est dessous
	private const ABOVE_TITLE = [-42, 'min(var(--dropdown-list-max-height, 100vh), 490px)'];

	public function testAMenuOpensAboveTheTitleOfItsBar(): void {

		$this->assertEquals(self::ABOVE_TITLE, $this->getPlacement(BatchUi::group('batch', $this->getButton('top-start'))), 'dans la barre d\'une sélection');
		$this->assertEquals(self::ABOVE_TITLE, $this->getPlacement(BatchUi::group('batch', '', $this->getButton('top-end'))), 'depuis le côté droit de la barre');
		$this->assertEquals(self::ABOVE_TITLE, $this->getPlacement(BatchUi::mode('Titre', $this->getButton('top-start'))), 'dans la barre d\'un mode');

	}

	public function testAnotherMenuStaysAgainstItsButton(): void {

		$this->assertEquals([-5, NULL], $this->getPlacement('<div>'.$this->getButton('top-start').'</div>'.BatchUi::group('batch', '')), 'hors de la barre');
		$this->assertEquals([-5, NULL], $this->getPlacement(BatchUi::one('batch', $this->getButton('top-start'))), 'dans la barre d\'une seule ligne, qui n\'a pas de titre');
		$this->assertEquals([5, NULL], $this->getPlacement(BatchUi::group('batch', $this->getButton('bottom-start'))), 'ouvert vers le bas');

	}

	/** Le même menu peut se rouvrir ailleurs, sur un écran étroit par exemple : la hauteur de la barre ne le suit pas. */
	public function testAClosedMenuForgetsItsHeight(): void {
		$this->assertEquals([-42, ''], $this->getPlacement(BatchUi::group('batch', $this->getButton('top-start')), close: TRUE));
	}

	private function getButton(string $position): string {
		return '<a data-dropdown="'.$position.'">Menu</a>';
	}

	/**
	 * L'écart vertical donné à `Lime.Stick`, puis la hauteur de la liste : celle que `Lime.Stick` trouve en la mesurant, ou ce
	 * qui en reste une fois le menu fermé.
	 */
	private function getPlacement(string $html, bool $close = FALSE): ?array {

		$found = preg_match('/^Lime\.Dropdown = class \{.*?^\}/ms', file_get_contents(__DIR__.'/../static/js/lime.js'), $matches);

		$this->assertDecorPresent($found === 1, 'lime.js déclare Lime.Dropdown');

		return $this->playScreen([], ['bar' => $html.'<div id="list"></div>'], [], '

			open(screens.bar);

			vm.runInContext("Lime.getZIndex = () => 1; Lime.Stick = class { constructor(button, list, position, offset) { this.offset = offset; this.height = list.style.maxHeight ?? null; } destroy() {} };", context);
			vm.runInContext('.json_encode($matches[0]).', context);

			const button = get("[data-dropdown]");
			const list = get("#list");

			context.document.querySelectorAll(".batch-title").forEach(title => { title.getBoundingClientRect = () => ({top: 500}); });
			button.getBoundingClientRect = () => ({top: 537});

			context.Lime.Dropdown.openAround(button, button.dataset.dropdown, list);

			if('.json_encode($close).') {
				context.Lime.Dropdown.closePlaceholder = () => {};
				context.Lime.Dropdown.internalCloseAround(button, list);
				return [button.stick.offset.y, list.style.maxHeight];
			}

			return [button.stick.offset.y, button.stick.height];

		');

	}

}
?>
