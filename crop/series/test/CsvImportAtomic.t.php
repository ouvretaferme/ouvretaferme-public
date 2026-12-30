<?php
namespace series;

/**
 * Un plan de culture importé ou copié s'écrit entier ou pas du tout.
 *
 * Chaque série s'écrivait dans sa propre transaction : une série refusée à l'écriture était défaite, mais celles
 * d'avant restaient, la boucle continuait et l'import se disait réussi. Le même fichier renvoyé après correction
 * recréait alors en double les séries déjà passées.
 *
 * Le refus rejoué est celui d'une culture qui cite deux variétés neuves dont seule la casse diffère : la première se
 * crée, la seconde se résout sur elle et la culture la porte deux fois (`Cultivation::variety.duplicate`). L'analyse
 * écarte un tel fichier : le nom fautif se pose donc après elle, sur un plan qu'elle a accepté. Le test n'ouvre pas de
 * transaction autour de l'import, qui n'en ouvrirait aucune pour les séries passées : ce qu'un import fautif écrirait
 * est retiré à la fin.
 *
 * Lancement : dev/test package=series file=CsvImportAtomic
 */
class CsvImportAtomicTest extends \Test {

	private const STRUCTURE = \structure\FixtureLib::F1;
	private const SPECIES = 'Carotte';

	private string $prefix;

	private ?int $bedWidthInitial;

	// Les espèces vivent dans la base de la structure : elle se connecte avant toute écriture.
	public function init(): void {

		\structure\StructureLib::connectDatabase(\structure\StructureLib::getById(self::STRUCTURE), migrate: TRUE);

	}

	public function setUp(): void {

		parent::setUp();

		$this->prefix = 'zzImport atomique '.uniqid();

		// L'import crée chaque série au nom de qui gère la structure (`SeriesLib::prepareCreate()`)
		\user\ConnectionLib::setOnline(\user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f1.admin@example.org')
			->get());

		// Une série sur planches est refusée sans largeur par défaut, que la structure du décor n'a pas. Posée sur la
		// configuration mémoïsée seulement : sans transaction, une écriture resterait en base si le test s'arrêtait.
		$eConfiguration = $this->getConfiguration();

		$this->bedWidthInitial = $eConfiguration['defaultBedWidth'];
		$eConfiguration['defaultBedWidth'] = 80;

	}

	public function tearDown(): void {

		$cSeries = Series::model()
			->select(['id', 'structure', 'cycle', 'perennialFirst', 'perennialSeason'])
			->whereStructure(self::STRUCTURE)
			->whereName('LIKE', $this->prefix.'%')
			->getCollection();

		SeriesLib::deleteCollection($cSeries);

		// Sans `VarietyLib` : la variété qu'un import fautif laisse n'est citée par aucune culture, et sa suppression
		// par le Lib juge un usage que le cas n'a pas.
		\plant\Variety::model()
			->whereStructure(self::STRUCTURE)
			->whereName('LIKE', $this->prefix.'%')
			->delete();

		$this->getConfiguration()['defaultBedWidth'] = $this->bedWidthInitial;

		\Cache::redis()->delete('import-cultivations-'.self::STRUCTURE);

		\user\ConnectionLib::setOnline(new \user\User());

		parent::tearDown();

	}

	private function getConfiguration(): \map\Configuration {
		return \structure\StructureLib::getById(self::STRUCTURE)->conf(\map\Configuration::class);
	}

	private function getSeries(string $name, array $varieties): array {

		return [
			'series' => [
				'season' => \Clock::year(),
				'name' => $name,
				'mode' => 'open-field',
				'use' => 'bed',
				'bed_length' => 100,
				'block_area' => NULL,
				'finished' => FALSE,
			],
			'cultivations' => [[
				'species' => self::SPECIES,
				'planting_type' => NULL,
				'seeds_per_hole' => NULL,
				'young_plants_tray' => NULL,
				'young_plants_tray_size' => NULL,
				'sowing_date' => NULL,
				'planting_date' => NULL,
				'first_harvest_date' => NULL,
				'last_harvest_date' => NULL,
				'block_density' => NULL,
				'block_spacing_rows' => NULL,
				'block_spacing_plants' => NULL,
				'bed_density' => NULL,
				'bed_rows' => NULL,
				'bed_spacing_plants' => NULL,
				'harvest_unit' => Cultivation::KG,
				'yield_expected_area' => NULL,
				'yield_expected_length' => NULL,
				'varieties_unit' => Cultivation::PERCENT,
				'varieties' => array_map(fn(array $variety) => $variety + ['eVariety' => new \plant\Variety()], $varieties),
			]],
		];

	}

	public function testRefusedSeriesUndoesThePlan(): void {

		$eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(self::STRUCTURE)
			->get();

		\Cache::redis()->set('import-cultivations-'.self::STRUCTURE, [
			$this->getSeries($this->prefix.' 1', [['variety' => 'Variété non renseignée', 'part' => 100]]),
			$this->getSeries($this->prefix.' 2', [['variety' => $this->prefix, 'part' => 50], ['variety' => $this->prefix.' autre', 'part' => 50]]),
		]);

		$data = CsvLib::getCultivations($eStructure);

		if($this->assertEquals(0, $data['errorsCount'], 'l\'analyse refuse le plan du décor : '.json_encode(array_map(fn(array $series) => array_column($series['cultivations'], 'errors'), $data['import']))) === FALSE) {
			return;
		}

		$data['import'][1]['cultivations'][0]['varieties'][1]['variety'] = mb_strtolower($this->prefix);

		$fw = new \FailWatch();

		try {
			CsvLib::importCultivations($eStructure, $data['import'], reset: FALSE);
			$refused = FALSE;
		} catch(\FailAction) {
			$refused = TRUE;
		}

		$this->assertTrue($fw->has('Cultivation::variety.duplicate'), 'la seconde série n\'est pas refusée à l\'écriture : '.json_encode($fw->get()));
		$this->assertTrue($refused, 'l\'import se dit réussi');

		$written = Series::model()
			->whereStructure(self::STRUCTURE)
			->whereName('LIKE', $this->prefix.'%')
			->count();

		$this->assertEquals(0, $written, 'une série passée avant le refus reste écrite');

	}

}
?>
