<?php
namespace structure;

/**
 * Les cartes des écrans Exporter les données et Importer des données. Le titre de l'écran dit le geste, et chaque carte
 * ne nomme que ce qu'elle exporte ou importe. « Chercher une page » mélange les cartes des deux écrans, et garde donc le
 * geste dans leur titre (`SearchUi::getCardEntries()`).
 *
 * Décor : F1 et son administrateur, lus sans rien écrire. La plateforme agréée, que le décor ne porte pas sur F1, s'ouvre
 * en mémoire le temps de chaque méthode.
 *
 * Lancement : dev/test package=structure file=DataCards
 */
class DataCardsTest extends \Test {

	const STRUCTURE = FixtureLib::F1;

	const EMAIL_USER = 'decor.f1.admin@example.org';

	private \user\User $eUserInitial;

	private Structure $eStructure;

	public function init(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(self::EMAIL_USER)
			->get();

		\user\ConnectionLib::setOnline($eUser);

		$this->eStructure = StructureLib::getById(self::STRUCTURE);

	}

	public function finalize(): void {
		\user\ConnectionLib::setOnline($this->eUserInitial);
	}

	public function setUp(): void {
		$this->eStructure->conf(Feature::class)['hasPdp'] = TRUE;
	}

	public function tearDown(): void {
		FeatureLib::forget($this->eStructure);
	}

	public function testAnExportCardNamesItsFile(): void {

		$pages = StructureUi::getExportPages($this->eStructure);

		if($this->assertDecorPresent(count($pages) >= 10 and isset($pages['invoicings']), 'F1 exporte ses données de production, de vente et de gestion, factures électroniques comprises') === FALSE) {
			return;
		}

		// Le choix de l'année lit les saisons, qui vivent dans la base de la structure
		$html = StructureLib::keepConnection(function() {
			StructureLib::connectDatabase($this->eStructure);
			return new StructureUi()->export($this->eStructure, 2026, 2020);
		});

		$this->assertCards($pages, $html, 'Exporter');

	}

	public function testAnImportCardNamesItsFile(): void {

		$pages = StructureUi::getImportPages($this->eStructure);

		if($this->assertDecorPresent(count($pages) >= 5 and isset($pages['thirdParties']), 'F1 importe ses produits, ses clients, ses prix, son plan de culture et ses tiers') === FALSE) {
			return;
		}

		$this->assertCards($pages, new StructureUi()->import($this->eStructure), 'Importer');

	}

	/** Une carte d'Exporter et une carte d'Importer portent le même nom, « Produits » : seul le geste les distingue. */
	public function testTheSearchTellsTheGesture(): void {

		$titles = array_column([
			...array_values(StructureUi::getExportPages($this->eStructure)),
			...array_values(StructureUi::getImportPages($this->eStructure)),
		], 'title');

		$this->assertEquals([], array_values(array_filter($titles, fn(string $title) => preg_match('/^(Exporter|Importer) /', $title) !== 1)), 'chaque titre dit le geste');
		$this->assertEquals(count($titles), count(array_unique($titles)), 'aucun titre ne désigne deux cartes');

	}

	/**
	 * Les cartes de l'écran `$html` face à la liste `$pages` qu'il montre : chacune à l'adresse de son fichier, sous un nom que
	 * son propre titre contient, pour qu'un nom pris à la carte voisine se voie, sans le geste et sans jumelle.
	 */
	private function assertCards(array $pages, string $html, string $gesture): void {

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR);

		$names = [];

		foreach($document->querySelectorAll('a.util-deck') as $card) {
			$names[parse_url($card->getAttribute('href'), PHP_URL_PATH)] = trim($card->querySelector('.util-deck-title')->textContent);
		}

		$titles = [];

		foreach($pages as $page) {
			$titles[parse_url($page['url'], PHP_URL_PATH)] = $page['title'];
		}

		$this->assertEquals([], array_diff_key($titles, $names), 'chaque fichier a sa carte');
		$this->assertEquals([], array_diff_key($names, $titles), 'chaque carte a son fichier');

		$foreign = [];

		foreach(array_intersect_key($names, $titles) as $path => $name) {

			if($name === '' or mb_stripos($titles[$path], $name) === FALSE) {
				$foreign[$titles[$path]] = $name;
			}

		}

		$this->assertEquals([], $foreign, 'chaque carte porte le nom de son propre fichier');
		$this->assertEquals([], array_filter($names, fn(string $name) => mb_stripos($name, $gesture) !== FALSE), '« '.$gesture.' » ne se lit que dans le titre de l\'écran');
		$this->assertEquals(count($names), count(array_unique($names)), 'aucun nom ne désigne deux cartes de l\'écran');

	}

}
?>
