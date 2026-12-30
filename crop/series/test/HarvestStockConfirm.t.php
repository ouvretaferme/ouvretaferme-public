<?php
namespace series;

/**
 * Le texte de l'étoile « Ajouter automatiquement les quantités récoltées de … à ce stock » (`TaskUi::getStockInput()`)
 * nomme l'unité où les stocks proposés sont choisis (`\product\StockLib::getCompatibleProducts()`) : celle de la récolte,
 * et, tant que rien n'est récolté, l'unité principale de la culture. Un nom qui porte une apostrophe ou une esperluette
 * s'y lit tel qu'il est écrit, comme dans le choix du stock. Aucun test ne touche la base.
 *
 * Lancement : dev/test package=series file=HarvestStockConfirm
 */
class HarvestStockConfirmTest extends \Test {

	public function testUnitOfTheHarvest(): void {

		$this->assertTrue(str_contains($this->getConfirmText(Task::UNIT, Cultivation::KG), 'Radis (pièce)'), 'une récolte en pièces');
		$this->assertTrue(str_contains($this->getConfirmText(Task::BUNCH, Cultivation::KG), 'Radis (botte)'), 'une récolte en bottes sur une culture au kilo');

	}

	public function testUnitOfTheCultivationBeforeAnyHarvest(): void {

		$this->assertTrue(str_contains($this->getConfirmText(NULL, Cultivation::BUNCH), 'Radis (botte)'), 'une culture en bottes encore sans récolte');
		$this->assertTrue(str_contains($this->getConfirmText(NULL, Cultivation::KG), 'Radis (kg)'), 'une culture au kilo encore sans récolte');

	}

	public function testNamesReadAsWritten(): void {

		$html = $this->getHtml(Task::BUNCH, Cultivation::KG, 'Pomme d\'api & co', 'Rouge d\'hiver');

		$this->assertTrue(str_contains($this->readConfirmText($html), 'Pomme d\'api & co (botte) / Rouge d\'hiver'), 'la confirmation, que le navigateur affiche en texte');

		preg_match('/<span>(Pomme[^<]*)<\/span>/', $html, $match);

		$this->assertEquals(encode('Pomme d\'api & co (l\'unité) / Rouge d\'hiver'), str_replace("\u{00A0}", ' ', $match[1] ?? ''), 'le choix du stock, échappé une fois');

	}

	private function getConfirmText(?string $harvestUnit, string $mainUnit): string {
		return $this->readConfirmText($this->getHtml($harvestUnit, $mainUnit));
	}

	private function readConfirmText(string $html): string {

		$this->assertTrue(preg_match('/data-confirm-text="([^"]*)"/', $html, $match) === 1, 'le texte de l\'étoile est absent');

		return html_entity_decode($match[1] ?? '', ENT_QUOTES | ENT_HTML5);

	}

	private function getHtml(?string $harvestUnit, string $mainUnit, string $name = 'Radis', ?string $variety = NULL): string {

		$eTask = new Task([
			'plant' => new \plant\Plant(['name' => $name]),
			'variety' => ($variety === NULL) ? new \plant\Variety() : new \plant\Variety(['id' => 1, 'name' => $variety]),
			'harvestUnit' => $harvestUnit,
			'cultivation' => new Cultivation(['mainUnit' => $mainUnit]),
		]);

		$cProductStock = new \Collection([
			new \product\Product([
				'id' => 1,
				'vignette' => NULL,
				'profile' => \product\Product::PLANT,
				'name' => $name,
				'variety' => $variety,
				'unit' => new \product\Unit(['id' => 1, 'singular' => 'l\'unité', 'short' => 'u']),
			]),
		]);

		return new TaskUi()->getStockInput(new \util\FormUi(), $eTask, $cProductStock, new \product\Product());

	}

}
