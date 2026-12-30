<?php
namespace core;

/**
 * La largeur qu'un panneau déclare à sa construction (`new \Panel(width: …)`) et l'attribut qui la porte au client,
 * `data-panel-width`, que lime.css lit pour borner la fenêtre au bureau, et le plein écran qu'il admet
 * (`new \Panel(expandable: TRUE)`), porté par `data-panel-expand-label`.
 */
class PanelTest extends \Test {

	public function testUnknownWidth() {

		try {
			new \Panel(id: 'panel-test', width: 'narrow');
			$this->assertFail('une largeur inconnue doit lever');
		} catch(\Exception $e) {
			$this->assertException($e, 'Panel width \'narrow\' does not exist');
		}

	}

	public function testDefaultWidth() {

		$this->assertEquals('large', $this->getWidth(new \Panel(id: 'panel-test')), 'large par défaut');

	}

	public function testDeclaredWidth() {

		$this->assertEquals('short', $this->getWidth(new \Panel(id: 'panel-test', width: \Panel::SHORT)), 'court');
		$this->assertEquals('record', $this->getWidth(new \Panel(id: 'panel-test', width: \Panel::RECORD)), 'fiche');

	}

	public function testExpandable() {

		$this->assertFalse(array_key_exists('data-panel-expand-label', $this->getAttributes(new \Panel(id: 'panel-test'))), 'pas de plein écran par défaut');
		$this->assertTrue(($this->getAttributes(new \Panel(id: 'panel-test', expandable: TRUE))['data-panel-expand-label'] ?? '') !== '', 'le plein écran porte le nom de son bouton');

	}

	private function getAttributes(\Panel $panel): array {

		return $panel->export()[1][0][1][0]['attributes'];

	}

	private function getWidth(\Panel $panel): string {

		return $this->getAttributes($panel)['data-panel-width'];

	}

}
