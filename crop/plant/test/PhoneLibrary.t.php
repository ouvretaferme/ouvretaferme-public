<?php
namespace plant;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les listes de la bibliothèque de cultures au téléphone : les espèces de l'accueil, les variétés d'une espèce et celles
 * d'un mois. La tête nomme une fois ce que chaque rang porte, garde ses tris, et chaque rang garde ses valeurs et ce
 * qu'il ouvre.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`). Le rendu à 360 px se juge dans Chrome. Espèces et
 * variétés sont écrites à la main : aucune base n'est lue.
 *
 * Lancement : dev/test package=plant file=PhoneLibrary
 */
class PhoneLibraryTest extends \Test {

	use \main\PhoneFixture;

	private const FILTERS = ['action' => \series\Cultivation::PLANTING, 'actionHome' => NULL, 'actionShown' => NULL, 'actionRequested' => NULL, 'mode' => NULL, 'altitude' => NULL, 'climate' => NULL, 'climateRequested' => NULL, 'month' => NULL, 'harvest' => NULL, 'sort' => NULL, 'sortHome' => NULL, 'reseau' => NULL, 'bedWidth' => NULL, 'seasonCreate' => NULL];

	/**
	 * Deux espèces aux valeurs toutes différentes, l'une sans part sous abri : un nombre pris à la voisine, ou un mois qui
	 * ouvre l'autre espèce, se lit dans la différence.
	 */
	public function testEachSpeciesKeepsItsValues(): void {

		$bars = fn(int $month) => array_replace(array_fill(1, 12, 0), [$month => 1]);

		$cPlant = new \Collection([
			1 => new \reference\Plant(['id' => 1, 'name' => 'Navet', 'fqn' => 'navet', 'structures' => 252, 'conduct' => ['action' => \series\Cultivation::SOWING], 'greenhouse' => 22, 'isConductDefault' => TRUE, 'bars' => $bars(3)]),
			2 => new \reference\Plant(['id' => 2, 'name' => 'Laitue', 'fqn' => 'laitue', 'structures' => 402, 'conduct' => ['action' => \series\Cultivation::PLANTING], 'greenhouse' => NULL, 'isConductDefault' => TRUE, 'bars' => $bars(8)]),
		]);

		$search = CommunityHomeLib::getSearch(NULL);

		$document = $this->getPhoneDocument(new \ReflectionMethod(CommunityHomeUi::class, 'getTable')->invoke(new CommunityHomeUi(), $this->getStructure(), $cPlant, NULL, TRUE, 402, ['harvest' => 1] + self::FILTERS, $search));

		$this->assertEquals(['Espèce', 'Fermes', 'Mois de récolte', 'Abri'], $this->getPhoneHead($document), 'la tête nomme ce que le rang montre');
		$this->assertEquals(['Espèce' => 'name', 'Fermes' => 'structures'], $this->getPhoneSorts($document), 'chaque tri range par la colonne qu\'il nomme');

		$rows = [];

		foreach($document->querySelectorAll('.util-table-row') as $row) {
			$rows[] = [
				$this->getPhoneText($row->querySelector('.util-list-subject')),
				$this->getPhoneText($row->querySelector('.community-list-structures')),
				$this->getPhoneText($row->querySelector('.community-list-greenhouse')),
				array_map($this->getSpecies(...), array_column(iterator_to_array($row->querySelectorAll('a')), NULL)),
			];
		}

		$this->assertEquals([
			['Navet', '252', '22 %', ['navet', 'navet mars']],
			['Laitue', '402', '', ['laitue', 'laitue août']],
		], $rows, 'nom, fermes, abri, puis ce qu\'ouvrent le rang et son mois');

	}

	/**
	 * Une variété notée et sous abri, une autre aux mois trop dispersés, sans note.
	 */
	public function testEachVarietyKeepsItsValues(): void {

		$varietyList = [
			'rows' => [
				['id' => 11, 'name' => 'Noire de Crimée', 'structures' => 123, 'months' => array_replace(array_fill(1, 12, 0), [4 => 90]), 'greenhouse' => 81],
				['id' => 12, 'name' => 'Rose de Berne', 'structures' => 109, 'months' => array_fill(1, 12, 0), 'greenhouse' => 80],
			],
			'under' => 0,
			'floor' => 5,
			'structuresPeak' => 123,
			'hasGreenhouse' => TRUE,
		];

		$document = $this->getPhoneDocument(new \ReflectionMethod(CommunityUi::class, 'getVarieties')->invoke(new CommunityUi(), $this->getStructure(), $varietyList, [11 => ['value' => 4.0, 'structures' => 7]], CommunityHomeLib::getSearch('structures-'), self::FILTERS));

		$this->assertEquals(['Variété', 'Fermes', "Mois d'implantation", 'Abri'], $this->getPhoneHead($document), 'la tête nomme ce que le rang montre');
		$this->assertEquals(['Variété' => 'name', 'Fermes' => 'structures'], $this->getPhoneSorts($document), 'chaque tri range par la colonne qu\'il nomme');

		$rows = [];

		foreach($document->querySelectorAll('a.util-table-row') as $row) {
			$rows[] = [
				$this->getPhoneText($row->querySelector('.util-list-subject')),
				$this->getPhoneText($row->querySelector('.community-list-structures')),
				$this->getPhoneText($row->querySelector('.community-list-greenhouse')),
				$this->getMonths($row),
				$row->querySelector('.util-rating') !== NULL,
				(int)basename(parse_url($row->getAttribute('href'), PHP_URL_PATH)),
			];
		}

		$this->assertEquals([
			['Noire de Crimée', '123', '81 %', 'avril', TRUE, 11],
			['Rose de Berne', '109', '80 %', 'Mois trop dispersés', FALSE, 12],
		], $rows, 'nom, fermes, abri, mois, note, puis la variété ouverte');

	}

	/**
	 * Les variétés d'un mois n'ont que leur nom et leurs fermes, sous leur propre tête.
	 */
	public function testAMonthNamesTheFarmsOfItsVarieties(): void {

		$slot = ['month' => 4, 'varieties' => [
			['id' => 21, 'name' => 'Andine cornue', 'structures' => 98],
			['id' => 22, 'name' => 'Marmande', 'structures' => 41],
		]];

		$document = $this->getPhoneDocument(new \ReflectionMethod(CommunityUi::class, 'getSlotPopular')->invoke(new CommunityUi(), $this->getStructure(), $slot, 0, TRUE, self::FILTERS));

		$this->assertEquals(['Variété', 'Fermes'], $this->getPhoneHead($document), 'une tête pour les deux valeurs du rang');
		$this->assertEquals([['Andine cornue98', 21], ['Marmande41', 22]], array_map(fn(\Dom\Element $row) => [$this->getPhoneText($row), (int)basename(parse_url($row->getAttribute('href'), PHP_URL_PATH))], iterator_to_array($document->querySelectorAll('a.util-table-row'))), 'chaque variété, ses fermes et sa fiche');

	}

	private function getStructure(): \structure\Structure {
		return new \structure\Structure(['type' => \structure\Structure::PRODUCER, 'id' => \structure\FixtureLib::F1]);
	}

	/** L'espèce qu'ouvre un lien, et le mois qu'il choisit. */
	private function getSpecies(\Dom\Element $link): string {

		$url = parse_url($link->getAttribute('href'));
		parse_str($url['query'] ?? '', $query);

		return trim(basename($url['path']).' '.(isset($query['month']) ? \util\DateUi::months()[$query['month']] : ''));

	}

	/** Les mois d'une variété : ceux dont la barre est remplie, ou la phrase qui les remplace. */
	private function getMonths(\Dom\Element $row): string {

		$bars = $row->querySelectorAll('.community-variety-bars > span');

		if($bars->length === 0) {
			return $this->getPhoneText($row->querySelector('.community-list-months'));
		}

		$months = [];

		foreach($bars as $position => $bar) {
			if($bar->getAttribute('style') !== '--bar: 0') {
				$months[] = \util\DateUi::months()[$position + 1];
			}
		}

		return implode(', ', $months);

	}

}
?>
