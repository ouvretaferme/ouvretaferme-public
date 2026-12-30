<?php
namespace series;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * La liste des cultures qu'un groupe compare, au téléphone : chaque ferme garde son rendement moyen et sa surface, chaque
 * culture les six valeurs du bureau, et la tête nomme une fois, dans l'ordre des cartes, celles qui ne se lisent pas seules.
 *
 * Un cas ne lit que ce que l'écran montre (`PhoneFixture`). Le rendu à 360 px se juge dans Chrome. Les fermes et leurs
 * cultures sont écrites à la main et rien n'est lu en base.
 *
 * Lancement : dev/test package=series file=PhoneCompare
 */
class PhoneCompareTest extends \Test {

	use \main\PhoneFixture;

	/** Un semis, une plantation dont l'écartement n'est pas saisi, une culture sans rendement : aucune valeur n'est perdue. */
	public function testEachCultivationKeepsItsValues(): void {

		$rows = $this->getRows($this->getPhoneDocument($this->getHtml()));

		$this->assertEquals([
			['Ferme du <b>Haut', '3,75 kg / m²', '400 m²'],
			['Carotte primeur', 'S10 2026', '—', '128,21 /m²', '5 rangs · 3 cm sur le rang', '3 kg / m²', '100 m²'],
			['Carotte de conservation', '—', 'S24 2026', '40 /m²', '4 kg / m²', '300 m²'],
			['Ferme du Bas', '—', '50 m²'],
			['Carotte jaune', 'S12 2026', '—', '—', '2 rangs', '—', '50 m²'],
		], $rows);

	}

	/** Une valeur sans nom ni unité ne dirait plus ce qu'elle est : la tête et les cartes portent les mêmes noms, dans le même ordre. */
	public function testTheHeadNamesEachValueOnce(): void {

		$document = $this->getPhoneDocument($this->getHtml());
		$head = $this->getPhoneHead($document);

		$this->assertEquals(['Semis', 'Plantation', 'Densité', 'Objectif de rendement'], $head);

		$rows = $document->querySelectorAll('tbody > tr:has(.util-list-subject)');
		$this->assertEquals(3, $rows->length, 'les trois cultures');

		foreach($rows as $row) {
			$labels = array_map(fn(\Dom\Element $cell) => $cell->getAttribute('data-label'), iterator_to_array($row->querySelectorAll('[data-label]')));
			$this->assertEquals($head, $labels);
		}

	}

	/** Le bureau garde une cellule par colonne : l'écartement absent y reste un tiret. */
	public function testTheDesktopKeepsItsColumns(): void {

		$document = $this->getDesktopDocument($this->getHtml());

		$this->assertEquals(['Culture', 'Semis', 'Plantation', 'Densité', 'Écartement', 'Objectif de rendement', 'Surface'], $this->getPhoneHead($document));
		$this->assertEquals(['Carotte de conservation', '—', 'S24 2026', '40 /m²', '—', '4 kg / m²', '300 m²'], $this->getRows($document)[2]);

	}

	/** Le texte de chaque cellule que l'écran montre, rang par rang. */
	private function getRows(\Dom\HTMLDocument $document): array {
		return array_map(
			fn(\Dom\Element $row) => array_map($this->getPhoneText(...), iterator_to_array($row->children)),
			iterator_to_array($document->querySelectorAll('tbody > tr'))
		);
	}

	private function getHtml(): string {

		$cStructure = new \Collection([
			1 => $this->getFarm(1, 'Ferme du <b>Haut'),
			2 => $this->getFarm(2, 'Ferme du Bas')
		]);

		$ccCultivation = new \Collection([
			1 => new \Collection([
				$this->getCultivation('Carotte primeur', '2026-W10', NULL, 128.21, 5, 3.0, 3.0, 100.0),
				$this->getCultivation('Carotte de conservation', NULL, '2026-W24', 40.0, NULL, NULL, 4.0, 300.0)
			]),
			2 => new \Collection([
				$this->getCultivation('Carotte jaune', '2026-W12', NULL, NULL, 2, NULL, NULL, 50.0)
			])
		]);

		return new \ReflectionMethod(CompareUi::class, 'getFigures')->invoke(NULL, $cStructure, $ccCultivation, 2026);

	}

	private function getFarm(int $id, string $name): \structure\Structure {
		return new \structure\Structure(['id' => $id, 'name' => $name, 'logo' => NULL, 'defaultLogo' => NULL, 'canReadSeries' => FALSE]);
	}

	/** `rows` et `spacing` vides ensemble : la culture est conduite à la densité, sans écartement à saisir. */
	private function getCultivation(string $name, ?string $sowing, ?string $planting, ?float $density, ?int $rows, ?float $spacing, ?float $yield, float $area): Cultivation {
		return new Cultivation([
			'series' => new Series(['id' => 1, 'name' => $name]),
			'sowingWeek' => $sowing,
			'plantingWeek' => $planting,
			'density' => $density,
			'distance' => ($rows === NULL and $spacing === NULL) ? Cultivation::DENSITY : Cultivation::SPACING,
			'rows' => $rows,
			'plantSpacing' => $spacing,
			'yieldExpected' => $yield,
			'mainUnit' => 'kg',
			'area' => $area
		]);
	}

}
?>
