<?php
namespace animal;

require_once __DIR__.'/../../../main/main/test/ListSwipeFixture.php';
require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les espèces élevées et leurs races au téléphone. Une espèce y dit ses races et sa production quand elle en a, sans
 * tête au-dessus d'elle, et un rang ouvre ce que sa roue ouvre au bureau : chaque geste vise l'espèce ou la race qu'il
 * nomme. Qui lit sans gérer ouvre les races.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`), sauf ce que le bureau garde et le point entre les races
 * et la production, lus sur la page servie. Le rendu à 360 px et le glissé se jugent dans Chrome.
 * Espèces et races sont écrites à la main : aucune base n'est lue.
 *
 * Lancement : dev/test package=animal file=PhoneSpecies
 */
class PhoneSpeciesTest extends \Test {

	use \main\ListSwipeFixture;
	use \main\PhoneFixture;

	/** Une structure du décor, citée par les adresses attendues et jamais lue. */
	private const int STRUCTURE = \structure\FixtureLib::F1;

	/**
	 * Une copie du référentiel, active, avec des races, et une espèce propre, désactivée, sans race ni production : une
	 * valeur prise à la voisine, ou un geste qui vise l'autre, se lit dans la différence.
	 */
	public function testEachSpeciesKeepsItsValuesAndItsGestures(): void {

		$rows = $this->getSpeciesRows(TRUE);

		$this->assertEquals([
			[TRUE, (string)self::STRUCTURE, '7', Species::INACTIVE],
			[FALSE, (string)self::STRUCTURE, '8', Species::ACTIVE],
		], array_map(fn(\Dom\Element $row) => [
			$this->isSwitchOn($row),
			...array_map(fn(string $name) => $row->querySelector('.field-switch[data-ajax="/animal/species:doUpdateStatus"]')?->getAttribute($name), ['post-structure', 'post-id', 'post-status']),
		], $rows), 'l\'interrupteur montre l\'état de son espèce, la vise, et demande l\'état qu\'elle n\'a pas');

		$this->assertRowsOpenTheirMenu($rows);

		$this->assertSwipe(['Modifier' => '/animal/species:update?structure='.self::STRUCTURE.'&id=7'], $rows[0], 'Poule');
		$this->assertSwipe(['Modifier' => '/animal/species:update?structure='.self::STRUCTURE.'&id=8'], $rows[1], 'Pintade');

		$this->assertEquals([
			['Poule', '/animal/breed?id='.self::STRUCTURE.'&species=7', ['/animal/breed?id='.self::STRUCTURE.'&species=7', '/animal/species:update?structure='.self::STRUCTURE.'&id=7'], NULL],
			['Pintade des haies', '/animal/breed?id='.self::STRUCTURE.'&species=8', ['/animal/breed?id='.self::STRUCTURE.'&species=8', '/animal/species:update?structure='.self::STRUCTURE.'&id=8'], '8'],
		], array_map(fn(\Dom\Element $row) => [
			$row->querySelector('.dropdown-title')?->textContent,
			$row->querySelector('.util-list-subject a')?->getAttribute('href'),
			array_map(fn(\Dom\Element $link) => $link->getAttribute('href'), iterator_to_array($row->querySelectorAll('.dropdown-list a[href]'))),
			$row->querySelector('.dropdown-list [data-ajax="/animal/species:doDelete"]')?->getAttribute('post-id'),
		], $rows), 'le menu nomme son espèce, commence par la page que le nom ouvre au bureau, et ne supprime qu\'une espèce propre sans race');

		$this->assertDeletesAreConfirmed(1, $rows);

	}

	/** Une espèce tait ce qu'elle n'a pas : un « 0 » ou un tiret sans tête au-dessus d'eux ne nomment rien. */
	public function testSpeciesSaysOnlyWhatItHas(): void {

		$production = \structure\ProductionUi::get('volaille');

		$this->assertEquals([
			'Poule, 5 races, '.$production,
			'Faisan, 1 race, '.$production,
			'Caille, '.$production,
			'Daim, 2 races',
			'Pintade des haies',
		], array_map(fn(\Dom\Element $row) => implode(', ', array_filter([
			$this->getPhoneText($row->querySelector('.util-list-subject')),
			$this->getBreeds($row),
			$this->getPhoneText($row->querySelector('.animal-species-production')),
		], fn(string $text) => $text !== '')), $this->getSpeciesRows(TRUE, $this->getSpeciesMix())), 'les races, accordées, puis la production, et rien pour l\'espèce qui n\'a ni l\'une ni l\'autre');

	}

	/**
	 * Le point ne sépare que deux valeurs montrées : devant une production seule, il ouvrirait la ligne. La feuille le pose
	 * d'après la cellule voisine, que la page servie porte encore quand le téléphone la cache.
	 */
	public function testDotStandsOnlyBetweenBreedsAndProduction(): void {

		$cSpecies = $this->getSpeciesMix();
		$document = $this->getServedDocument(new SpeciesUi()->getManage($this->getStructure(TRUE), $cSpecies));

		$this->assertEquals($cSpecies->count(), $document->querySelectorAll('tbody .animal-species-production')->length, 'chaque rang sert sa cellule de production');

		$dots = array_filter(\dev\CssLib::parse(file_get_contents(__DIR__.'/../static/css/animal.css')), fn(array $declaration) => $declaration['property'] === 'content' and str_contains($declaration['value'], '·'));

		$cells = array_merge(...array_map(fn(array $declaration) => iterator_to_array($document->querySelectorAll(str_replace('::before', '', $declaration['selector']))), $dots));
		$cellsShown = array_filter($cells, fn(\Dom\Element $cell) => $cell->matches('.util-table-stack-table-only') === FALSE);

		$this->assertEquals(['Poule', 'Faisan'], array_values(array_map(fn(\Dom\Element $cell) => $this->getPhoneText($cell->parentElement->querySelector('.util-table-row-name')), $cellsShown)), 'les seules espèces qui ont des races et une production');

	}

	/** Les intitulés du bureau nomment des colonnes que la carte n'a pas : « Races » s'y lirait au-dessus d'une espèce. */
	public function testNoHeadStandsAboveTheNames(): void {

		$html = new SpeciesUi()->getManage($this->getStructure(TRUE), $this->getSpecies());

		$this->assertEquals(['Nom', 'Races', 'Production', 'Activé'], $this->getPhoneHead($this->getServedDocument($html)), 'le bureau garde ses intitulés, une fois chacun');
		$this->assertEquals([], $this->getPhoneHead($this->getPhoneDocument($html)), 'le téléphone n\'en montre aucun');
		$this->assertEquals(0, $this->getPhoneDocument($html)->querySelectorAll('tbody [data-label]')->length, 'ni dans les rangs');

	}

	/** Le téléphone cache l'intitulé de la colonne : l'interrupteur y dit son état. Au bureau, il reste muet. */
	public function testSwitchSaysItsStateOnThePhoneOnly(): void {

		foreach([TRUE, FALSE] as $canManage) {
			$this->assertEquals(['Oui', 'Non'], array_map($this->getSwitchLabel(...), $this->getSpeciesRows($canManage)), 'le mot suit l\'état de l\'espèce, que l\'interrupteur soit ouvert ou verrouillé');
		}

		$document = $this->getServedDocument(new SpeciesUi()->getManage($this->getStructure(TRUE), $this->getSpecies()));

		foreach($document->querySelectorAll('.util-table-stack-card-only') as $node) {
			$node->remove();
		}

		$this->assertEquals(['', ''], array_map($this->getPhoneText(...), iterator_to_array($document->querySelectorAll('.field-switch'))), 'aucun mot au bureau, dont la colonne porte déjà son intitulé');

	}

	/**
	 * Un nom long revient à la ligne sous lui-même. Le retrait de la cellule et celui de sa première ligne s'annulent :
	 * l'un sans l'autre, la pastille ou la seconde ligne sortirait de l'alignement.
	 */
	public function testLongNameWrapsUnderItself(): void {

		$this->assertEquals([TRUE, TRUE], array_map(fn(\Dom\Element $row) => $row->querySelector('.animal-species-name > .animal-circle + .util-table-row-name') !== NULL, $this->getSpeciesRows(TRUE)), 'la cellule que la feuille retire porte la pastille, puis le nom');

		$declarations = array_filter(\dev\CssLib::parse(file_get_contents(__DIR__.'/../static/css/animal.css')), fn(array $declaration) => str_ends_with($declaration['selector'], '.animal-species-name'));

		$this->assertEquals([
			'padding-left' => 'var(--animal-species-indent)',
			'text-indent' => 'calc(-1 * var(--animal-species-indent))',
		], array_diff_key(array_column($declarations, 'value', 'property'), ['--animal-species-indent' => TRUE]), 'chaque ligne part du nom, et la première de la pastille');
		$this->assertEquals(['@media not all and (min-width: 768px)'], array_values(array_unique(array_column($declarations, 'media'))), 'au téléphone seulement');

	}

	public function testReaderOpensTheBreeds(): void {

		$rows = $this->getSpeciesRows(FALSE);

		$this->assertEquals(['/animal/breed?id='.self::STRUCTURE.'&species=7', '/animal/breed?id='.self::STRUCTURE.'&species=8'], array_map(fn(\Dom\Element $row) => $row->querySelector('.util-table-stack-action > a')?->getAttribute('href'), $rows), 'le rang ouvre les races de son espèce');
		$this->assertEquals([NULL, NULL], array_map(fn(\Dom\Element $row) => $row->querySelector('.dropdown-list, .util-list-swipe'), $rows), 'sans menu ni glissé, qui sont à qui gère');
		$this->assertEquals([[TRUE, TRUE, FALSE], [FALSE, TRUE, FALSE]], array_map(fn(\Dom\Element $row) => [
			$this->isSwitchOn($row),
			...array_map(fn(string $name) => $row->querySelector('.field-switch')?->hasAttribute($name), ['disabled', 'data-ajax']),
		], $rows), 'l\'interrupteur dit l\'état sans le changer, ce que la route lui refuserait');

	}

	public function testEachBreedKeepsItsGestures(): void {

		$cBreed = new \Collection([
			21 => new Breed(['id' => 21, 'name' => 'Marans']),
			22 => new Breed(['id' => 22, 'name' => 'Faverolles <b>']),
		]);

		$rows = $this->getBreedRows(TRUE, $cBreed);

		$this->assertSwipe(['Modifier' => '/animal/breed:update?structure='.self::STRUCTURE.'&id=21'], $rows[0], 'Marans');
		$this->assertSwipe(['Modifier' => '/animal/breed:update?structure='.self::STRUCTURE.'&id=22'], $rows[1], 'Faverolles');

		$this->assertEquals([
			['Marans', 'Marans', '/animal/breed:update?structure='.self::STRUCTURE.'&id=21', '21'],
			['Faverolles <b>', 'Faverolles <b>', '/animal/breed:update?structure='.self::STRUCTURE.'&id=22', '22'],
		], array_map(fn(\Dom\Element $row) => [
			$this->getPhoneText($row->firstElementChild),
			$row->querySelector('.dropdown-title')?->textContent,
			$row->querySelector('.dropdown-list a[href]')?->getAttribute('href'),
			$row->querySelector('.dropdown-list [data-ajax="/animal/breed:doDelete"]')?->getAttribute('post-id'),
		], $rows), 'le rang et son menu nomment la race que leurs gestes modifient et suppriment');

		$this->assertRowsOpenTheirMenu($rows);
		$this->assertDeletesAreConfirmed(2, $rows);

		$rows = $this->getBreedRows(FALSE, $cBreed);

		$this->assertEquals(['Marans', 'Faverolles <b>'], array_map($this->getPhoneText(...), $rows), 'qui lit sans gérer garde les noms');
		$this->assertEquals([NULL, NULL], array_map(fn(\Dom\Element $row) => $row->querySelector('.dropdown-list, .util-list-swipe'), $rows), 'sans menu ni glissé');

	}

	private function assertRowsOpenTheirMenu(array $rows): void {
		$this->assertEquals([TRUE, TRUE], array_map(fn(\Dom\Element $row) => $row->matches('.util-table-row-open:has(> .util-table-stack-action > [data-dropdown])'), $rows), 'le rang entier ouvre son menu');
	}

	private function assertDeletesAreConfirmed(int $expected, array $rows): void {

		$deletes = array_merge(...array_map(fn(\Dom\Element $row) => iterator_to_array($row->querySelectorAll('[data-ajax$=":doDelete"]')), $rows));

		$this->assertEquals(array_fill(0, $expected, TRUE), array_map(fn(\Dom\Element $link) => $link->hasAttribute('data-confirm'), $deletes), 'aucune suppression ne part sans confirmation');

	}

	private function getSpeciesRows(bool $canManage, ?\Collection $cSpecies = NULL): array {

		$cSpecies ??= $this->getSpecies();

		$rows = iterator_to_array($this->getPhoneDocument(new SpeciesUi()->getManage($this->getStructure($canManage), $cSpecies))->querySelectorAll('#animal-species-manage tbody > tr'));

		$this->assertEquals($cSpecies->count(), count($rows), 'un rang par espèce');

		return $rows;

	}

	private function getBreedRows(bool $canManage, \Collection $cBreed): array {

		$panel = new BreedUi()->display($this->getStructure($canManage), $this->getSpecies()[7], $cBreed);
		$rows = iterator_to_array($this->getPhoneDocument($panel->body)->querySelectorAll('.animal-breed-list > div.util-table-row'));

		$this->assertEquals($cBreed->count(), count($rows), 'un rang par race');

		return $rows;

	}

	/** Le nombre de races et l'unité que le socle imprime après lui ; vide pour une cellule que le téléphone cache. */
	private function getBreeds(\Dom\Element $row): string {

		$cell = $row->querySelector('.util-table-unit');

		return trim($this->getPhoneText($cell).' '.$cell?->getAttribute('data-unit'));

	}

	/** Le mot que l'interrupteur montre : le premier quand il est ouvert, le second sinon. */
	private function getSwitchLabel(\Dom\Element $row): string {
		return $this->getPhoneText($row->querySelector($this->isSwitchOn($row) ? '.field-switch-text > :first-child' : '.field-switch-text > :last-child'));
	}

	/** L'état que l'interrupteur d'un rang montre ; NULL sans interrupteur. */
	private function isSwitchOn(\Dom\Element $row): ?bool {
		return $row->querySelector('.field-switch')?->matches('.field-switch-on:not(.field-switch-off)');
	}

	/** Les quatre cas d'une espèce, avec ou sans races, avec ou sans production, et une race au singulier. */
	private function getSpeciesMix(): \Collection {

		$get = fn(int $id, string $name, int $breeds, ?string $production) => new Species(['id' => $id, 'name' => $name, 'fqn' => NULL, 'color' => '#aa0000', 'breeds' => $breeds, 'production' => new \reference\Production(($production === NULL) ? [] : ['id' => 3, 'fqn' => $production]), 'status' => Species::ACTIVE]);

		return new \Collection([
			7 => $get(7, 'Poule', 5, 'volaille'),
			8 => $get(8, 'Faisan', 1, 'volaille'),
			9 => $get(9, 'Caille', 0, 'volaille'),
			10 => $get(10, 'Daim', 2, NULL),
			11 => $get(11, 'Pintade des haies', 0, NULL),
		]);

	}

	private function getSpecies(): \Collection {

		return new \Collection([
			7 => new Species(['id' => 7, 'name' => 'Poule', 'fqn' => 'poule', 'color' => '#aa0000', 'breeds' => 5, 'production' => new \reference\Production(['id' => 3, 'fqn' => 'volaille']), 'status' => Species::ACTIVE]),
			8 => new Species(['id' => 8, 'name' => 'Pintade des haies', 'fqn' => NULL, 'color' => '#00aa00', 'breeds' => 0, 'production' => new \reference\Production(), 'status' => Species::INACTIVE]),
		]);

	}

	/** Le droit se pose sans compte ni base : l'écran ne lit que `canManage()`. */
	private function getStructure(bool $canManage): \structure\Structure {

		$eStructure = new class(['id' => self::STRUCTURE, 'type' => \structure\Structure::PRODUCER]) extends \structure\Structure {

			public bool $isManager = FALSE;

			public function canManage(): bool {
				return $this->isManager;
			}

		};

		$eStructure->isManager = $canManage;

		return $eStructure;

	}

}
?>
