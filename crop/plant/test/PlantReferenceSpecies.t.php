<?php
namespace plant;

/**
 * Les espèces des trois fournées de décembre 2026 (`PlantReferenceLib::getSpecies()`) :
 *
 * - chacune a son dessin, sans quoi sa vignette reste vide, et un dessin n'emploie que ce que porte son symbole ;
 * - les noms que les structures ont saisis vont à leur espèce, et les noms d'une autre plante à aucune ;
 * - chacune de ses valeurs est admise au référentiel ;
 * - les deux œillets et la tagète portent la graphie « Oeillet », que la recherche ne rapproche pas de « Œillet ».
 *
 * Lancement : dev/test package=plant file=PlantReferenceSpecies
 */
class PlantReferenceSpeciesTest extends \Test {

	public function testEveryPlantHasItsDrawing(): void {

		$this->assertEquals([27, 10, 45, 82], [count(PlantReferenceLib::SPECIES), count(PlantReferenceLib::SPECIES_ILLUSTRATED), count(PlantReferenceLib::SPECIES_MORE), count(PlantReferenceLib::getSpecies())]);

		$missing = array_filter(array_keys(PlantReferenceLib::getSpecies()), fn(string $fqn) => PlantUi::hasVignette($fqn) === FALSE);

		$this->assertEquals([], array_values($missing), 'espèces sans symbole dans plants.svg : '.implode(', ', $missing));

	}

	/**
	 * Les planches recopient un symbole seul (`_symbol()`, `.claude/recette/commun.py`) : une classe ou un dégradé définis
	 * hors de lui n'y seraient pas. Et un identifiant commun à deux dessins ne dirait plus lequel des deux est cité.
	 */
	public function testADrawingStandsAlone(): void {

		$source = file_get_contents(\Package::getPath('plant').'/static/image/plants.svg');

		preg_match_all('/\sid="([^"]+)"/', $source, $ids);
		$this->assertEquals([], array_values(array_diff_key($ids[1], array_unique($ids[1]))), 'un identifiant sert deux fois');

		preg_match_all('/<symbol[^>]+id="([^"]+)".*?<\/symbol>/s', $source, $symbols, PREG_SET_ORDER);
		$this->assertEquals(substr_count($source, '<symbol'), count($symbols), 'chaque symbole est lu');

		foreach($symbols as [$symbol, $fqn]) {

			$this->assertFalse(str_contains($symbol, 'class='), $fqn.' : pas de classe');

			preg_match_all('/url\(#([^)]+)\)/', $symbol, $references);

			foreach($references[1] as $reference) {
				$this->assertTrue(str_contains($symbol, ' id="'.$reference.'"'), $fqn.' : '.$reference.' est dans son symbole');
			}

		}

	}

	public function testTypedNamesGoToTheirPlant(): void {

		$expected = [
			'Oeillet d\'Inde' => 'tagete',
			'Rose d\'Inde' => 'tagete',
			'Tagette' => 'tagete',
			'Œillet de poète' => 'oeillet-de-poete',
			'Oeillet de poète / dianthus barbatus' => 'oeillet-de-poete',
			'Oeillet Chabaud' => 'oeillet',
			'Rosier de Provins' => 'rose',
			'Mauve de Mauritanie' => 'mauve',
			'Cloches d\'Irlande' => 'molucelle',
			'Nielle des blés' => 'nielle-des-bles',
			'Pois chiches' => 'pois-chiche',
			'Christophine' => 'chayotte',
			'Viola cornuta' => 'pensee',
			'Pensée sauvage' => 'pensee',
			'Cacahuète' => 'arachide',
			'Noisetier' => 'noisette',
			'Salsifis noir' => 'scorsonere',
			'Salsifis' => 'salsifis',
			'Trèfle incarnat' => 'trefle',
			'Casseille' => 'caseille',
			'Pourpier d\'été' => 'pourpier',
			'Rose trémière' => 'rose-tremiere',
			'Verveine odorante' => 'verveine-citronnee',
			'Géranium' => 'geranium',
			'Géranium rosat' => 'geranium-rosat',
			'Myosotis' => 'myosotis',
			'Myosotis chinois' => 'cynoglosse',
			'Aster' => 'aster',
			'Lis' => 'lys',
			'Godetia' => 'clarkia',
			'Lunaire' => 'monnaie-du-pape',
			'Queue de lièvre' => 'lagurus',
			'Citronnelle de Madagascar' => 'citronnelle',
			'Crosne du Japon' => 'crosne',
			'Tétragone cornue' => 'tetragone',
			'Épinard de Malabar' => 'baselle',
			'Laurier sauce' => 'laurier',
			'Persil à grosse racine' => 'persil-tubereux',
		];

		foreach($expected as $name => $fqn) {
			$this->assertEquals(['fqn' => $fqn, 'blocked' => NULL], PlantReferenceLib::match($name, PlantReferenceLib::getSpecies()), '« '.$name.' » va à '.$fqn);
		}

		$others = [
			'Radis rose', 'Pavot de Californie', 'Laurier rose', 'Violette', 'Armoise annuelle',
			'Pourpier d\'hiver', 'Pois', 'Pois mangetout', 'Courge noisette', 'Rose et trèfle',
			'Aster de Chine', 'Verveine', 'Nepeta', 'Carotte sauvage', 'Ammi Dara', 'Ail', 'Persil', 'Mélilot blanc', 'Lentille corail', 'Herbe aux chats'
		];

		foreach($others as $name) {
			$this->assertEquals(NULL, PlantReferenceLib::match($name, PlantReferenceLib::getSpecies())['fqn'], '« '.$name.' » n\'est aucune d\'elles');
		}

	}

	public function testACompleteNameBelongsToOnePlant(): void {

		$names = array_merge(...array_values(array_column(PlantReferenceLib::getSpecies(), 'names')));

		$this->assertEquals([], array_values(array_diff_key($names, array_unique($names))), 'un nom est donné à deux espèces');

		foreach(PlantReferenceLib::getSpecies() as $fqn => $plant) {

			$this->assertEquals($fqn, PlantReferenceLib::match($plant['name'], PlantReferenceLib::getSpecies())['fqn'], 'le nom de '.$fqn.' la désigne');

			foreach([...$plant['names'], ...$plant['accepted']] as $name) {
				$this->assertEquals(toFqn($name, ' '), $name, '« '.$name.' » s\'écrit comme un nom saisi se lit');
			}

		}

	}

	public function testEveryValueExists(): void {

		$mPlant = \reference\Plant::model();

		foreach(PlantReferenceLib::getSpecies() as $fqn => $plant) {

			$this->assertEquals($fqn, toFqn($fqn), $fqn.' est une clé valable');
			$this->assertEquals([], array_diff($plant['usages'], PlantReferenceLib::USAGES), $fqn.' : usages connus');
			$this->assertTrue($plant['usages'] !== [], $fqn.' a un usage');
			$this->assertTrue(preg_match('/^#[0-9a-f]{6}$/', $plant['color']) === 1, $fqn.' : couleur');
			$this->assertTrue(mb_strlen($plant['aliases'] ?? '') <= 255, $fqn.' : autres noms');
			$this->assertTrue($mPlant->check('cycle', $plant['cycle']), $fqn.' : cycle');
			$this->assertTrue($mPlant->check('organ', $plant['organ']), $fqn.' : organe');
			$this->assertTrue($mPlant->check('storage', $plant['storage'] ?? 0), $fqn.' : conservation');
			$this->assertTrue(($plant['oepp'] ?? NULL) === NULL or isset(\reference\OeppLib::CULTURES[$plant['oepp']]), $fqn.' : culture du ministère');

		}

	}

	public function testCarnationsAreFoundWithoutTheLigature(): void {

		foreach(['tagete', 'oeillet', 'oeillet-de-poete'] as $fqn) {
			$this->assertTrue(str_contains(PlantReferenceLib::SPECIES[$fqn]['aliases'], 'Oeillet'), $fqn);
		}

	}

	/** Le ministère nomme plusieurs pavots et une tagète aromatique : un code faux irait au registre d'un producteur. */
	public function testADoubtfulCultureStaysEmpty(): void {

		$empty = array_keys(array_filter(PlantReferenceLib::getSpecies(), fn(array $plant) => array_key_exists('oepp', $plant) === FALSE));

		$this->assertEquals([
			'alchemille', 'millepertuis', 'pavot', 'tagete', 'caseille', 'pensee',
			'ail-des-ours', 'amelanchier', 'aubepine', 'baselle', 'crosne', 'tetragone',
		], $empty);
		$this->assertEquals([91008, 73001], [PlantReferenceLib::SPECIES['armoise']['oepp'], PlantReferenceLib::SPECIES['rose']['oepp']]);

		$this->assertEquals([
			'arachide' => 56001, 'chayotte' => 63205, 'noisette' => 24001, 'pois-chiche' => 65804,
			'pourpier' => 65003, 'salsifis' => 69001, 'scorsonere' => 69002, 'trefle' => 54502,
		], array_column(array_map(fn(string $fqn) => ['fqn' => $fqn] + PlantReferenceLib::SPECIES_ILLUSTRATED[$fqn], array_keys(PlantReferenceLib::SPECIES_ILLUSTRATED)), 'oepp', 'fqn'));

		// 22 espèces vont aux cultures ornementales, 17 à la culture de leur nom
		$oepp = array_map(fn(array $plant): ?int => $plant['oepp'] ?? NULL, PlantReferenceLib::SPECIES_MORE);

		$this->assertEquals([
			'absinthe' => 91001, 'angelique' => 91005, 'carthame' => 91055, 'cataire' => 91057,
			'citronnelle' => 91063, 'geranium-rosat' => 91086, 'houblon' => 53501, 'laurier' => 91099,
			'lentille' => 65805, 'melilot' => 91108, 'ortie' => 91131, 'persil-tubereux' => 62005,
			'reine-des-pres' => 91010, 'tabac' => 58501, 'tanaisie' => 91033, 'valeriane' => 91036,
			'verveine-citronnee' => 91039,
		], array_filter($oepp, fn(?int $code): bool => in_array($code, [NULL, 72001], TRUE) === FALSE));
		$this->assertEquals(22, count(array_keys($oepp, 72001, TRUE)));

	}

}
?>
