<?php
namespace series;

/**
 * La copie d'un plan de culture d'une ferme vers une autre emprunte-t-elle la chaîne de l'import ?
 *
 * La copie ne réécrit rien : elle exporte le plan de la ferme source dans la forme du CSV de
 * Ouvretaferme, le repasse par le convertisseur qui sert déjà à l'import d'un fichier, puis fait
 * analyser la liste obtenue contre la ferme d'arrivée. Trois pièces qui existaient toutes, une
 * seule à écrire — le découplage de l'analyse d'avec le cache du téléversement.
 *
 * Ce test rejoue ce chemin entier. Il ne pose rien dans le cache : c'est justement ce qu'il
 * prouve, que l'analyse se passe de la provenance.
 *
 * Il porte aussi la saison d'arrivée, qui est le second apport du lot. Sans elle, la saison venait
 * de la source et une saison absente de la ferme d'arrivée levait une erreur bloquante que rien ne
 * savait réparer. Le test l'établit dans les deux sens : une saison hors des bornes de la ferme
 * refuse, la même copie vers une saison ouverte passe. Le décalage des dates est dans `CopyPlanSeason`.
 *
 * La ferme source reçoit son plan dans la transaction du test, par l'import d'un fichier : un plan
 * pris tel qu'il est en base dépendrait de ce que d'autres y ont écrit, et ne dirait pas ce que le
 * test copie.
 *
 * Lancement : dev/test package=series file=CopyPlan
 */
class CopyPlanTest extends \dev\TransactionTest {

	/** Deux fermes du décor : celle dont on copie le plan, celle qui le reçoit. */
	private const SOURCE = \structure\FixtureLib::F1;
	private const DESTINATION = \structure\FixtureLib::F3;

	private const SPECIES = ['Carotte', 'Tomate'];

	/** La seule espèce du plan qui porte une densité et un rendement, tous deux sous l'unité. */
	private const SPECIES_SMALL = 'Carotte';
	private const DENSITY_SMALL = 0.5;
	private const YIELD_SMALL = 0.8;

	/**
	 * La répartition des variétés de chaque espèce, en % : trois tiers, qui font 100 à trois décimales et 99,99 à deux, et
	 * un 29 dont 29 / 100 * 100 fait 28,999…
	 */
	private const PARTS = ['Carotte' => [33.333, 33.333, 33.333], 'Tomate' => [29, 70.5, 0.5]];

	private \structure\Structure $eStructureSource;

	private \user\User $eUserInitial;

	/** La saison où la source porte son plan. */
	private int $season;

	protected function getTransactionModel(): \ModuleModel {
		return Series::model();
	}

	// Les espèces vivent dans la base de chaque structure : les deux se migrent avant la transaction, dans
	// laquelle une migration ne jouerait pas, et la source reste connectée.
	public function init(): void {

		\structure\StructureLib::keepConnection(fn() => \structure\StructureLib::connectDatabase(\structure\StructureLib::getById(self::DESTINATION), migrate: TRUE));
		\structure\StructureLib::connectDatabase(\structure\StructureLib::getById(self::SOURCE), migrate: TRUE);

	}

	public function setUp(): void {

		parent::setUp();

		// L'écriture d'une série demande un membre qui planifie : l'administrateur de la source.
		$this->eUserInitial = \user\ConnectionLib::getOnline();

		\user\ConnectionLib::setOnline(\user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(\structure\FixtureLib::AUTHOR)
			->get());

		$this->eStructureSource = $this->getStructure(self::SOURCE);
		$this->season = (int)$this->eStructureSource->conf(\map\Configuration::class)['seasonLast'];

		$result = CsvLib::getCultivationsFromImport($this->eStructureSource, $this->getPlan());

		if($result['errorsCount'] > 0) {
			throw new \Exception('Le plan de la ferme source ne passe pas l\'analyse : '.json_encode($result['errorsGlobal']));
		}

		// Pas de cache de téléversement à purger : le plan n'a pas été déposé, il est écrit par le test.
		CsvLib::importCultivations($this->eStructureSource, $result['import'], reset: FALSE);

	}

	public function tearDown(): void {

		parent::tearDown();

		\user\ConnectionLib::setOnline($this->eUserInitial);

	}

	private function getStructure(int $id): \structure\Structure {

		return \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId($id)
			->get();

	}

	/**
	 * Une série en bloc par espèce : la copie ne dépend pas de l'usage, et une série sur planches
	 * demanderait en plus une largeur de planche par défaut à la ferme source.
	 */
	private function getPlan(array $list = self::SPECIES): array {

		$plan = [];

		foreach($list as $species) {

			$parts = self::PARTS[$species] ?? [100];

			$plan[] = [
				'series' => [
					'season' => $this->season,
					'name' => 'Plan copié '.$species,
					'mode' => Series::OPEN_FIELD,
					'use' => Series::BLOCK,
					'bed_length' => NULL,
					'block_area' => 100,
					'finished' => FALSE,
				],
				'cultivations' => [[
					'species' => $species,
					'planting_type' => NULL,
					'seeds_per_hole' => NULL,
					'young_plants_tray' => NULL,
					'young_plants_tray_size' => NULL,
					'sowing_date' => NULL,
					'planting_date' => NULL,
					'first_harvest_date' => NULL,
					'last_harvest_date' => NULL,
					'block_density' => ($species === self::SPECIES_SMALL) ? self::DENSITY_SMALL : NULL,
					'block_spacing_rows' => NULL,
					'block_spacing_plants' => NULL,
					'bed_density' => NULL,
					'bed_rows' => NULL,
					'bed_spacing_plants' => NULL,
					'harvest_unit' => Cultivation::KG,
					'yield_expected_area' => ($species === self::SPECIES_SMALL) ? self::YIELD_SMALL : NULL,
					'yield_expected_length' => NULL,
					'varieties_unit' => Cultivation::PERCENT,
					'varieties' => array_map(fn(int $position, float|int $part) => [
						'variety' => 'Variété '.($position + 1).' du plan',
						'part' => $part,
						'eVariety' => new \plant\Variety()
					], array_keys($parts), $parts),
				]],
			];

		}

		return $plan;

	}

	/**
	 * Le plan de la source traverse la chaîne et arrive analysable.
	 */
	public function testPlanCrossesTheImportChain(): void {

		$import = CsvLib::getImportFromStructure($this->eStructureSource, $this->season, $this->season);

		$this->assertDiffer(NULL, $import, "la conversion rend une liste et non un échec");
		$this->assertEquals(count(self::SPECIES), count($import), "la liste porte les séries de la source");

		// La forme attendue par l'analyse, et par `importCultivations()` derrière elle.
		$this->assertTrue(array_key_exists('series', $import[0]), "chaque entrée porte sa série");
		$this->assertTrue(array_key_exists('cultivations', $import[0]), "chaque entrée porte ses cultures");

		$eStructureDestination = $this->getStructure(self::DESTINATION);

		$result = CsvLib::getCultivationsFromImport($eStructureDestination, $import);

		$this->assertTrue(array_key_exists('errorsCount', $result), "l'analyse rend son compte d'erreurs");
		$this->assertTrue(array_key_exists('errorsGlobal', $result), "l'analyse rend ses erreurs globales");
		$this->assertEquals(count($import), count($result['import']), "toutes les séries traversent l'analyse");

	}

	/**
	 * Un rendement et une densité inférieurs à 1 arrivent dans le plan copié.
	 *
	 * L'export écrit le rendement avec une virgule : sans elle, `0,8` se lit comme un zéro, donc
	 * comme un rendement absent. L'espèce sans rendement ni densité n'en reçoit pas.
	 */
	public function testSmallNumbersSurviveTheCopy(): void {

		$import = CsvLib::getImportFromStructure($this->eStructureSource, $this->season, $this->season);
		$result = CsvLib::getCultivationsFromImport($this->getStructure(self::DESTINATION), $import);

		$cultivations = [];

		foreach($result['import'] as ['cultivations' => $list]) {
			foreach($list as $cultivation) {
				$cultivations[$cultivation['species']] = [$cultivation['block_density'], $cultivation['yield_expected_area']];
			}
		}

		$this->assertEquals(count(self::SPECIES), count($cultivations), "le plan copié porte chaque espèce de la source");
		$this->assertEquals([self::DENSITY_SMALL, self::YIELD_SMALL], $cultivations[self::SPECIES_SMALL], "la densité et le rendement sous l'unité sont copiés");

		foreach(array_diff(self::SPECIES, [self::SPECIES_SMALL]) as $species) {
			$this->assertEquals([NULL, NULL], $cultivations[$species], "une espèce sans densité ni rendement n'en reçoit pas");
		}

	}

	/** Une répartition arrive avec sa virgule dans le plan copié, et l'analyse y trouve 100 %. */
	public function testPartsSurviveTheCopy(): void {

		$import = CsvLib::getImportFromStructure($this->eStructureSource, $this->season, $this->season);
		$result = CsvLib::getCultivationsFromImport($this->getStructure(self::DESTINATION), $import);

		$parts = [];

		foreach($result['import'] as ['cultivations' => $list]) {
			foreach($list as $cultivation) {
				$parts[$cultivation['species']] = array_column($cultivation['varieties'], 'part');
				$this->assertFalse(in_array('varietyParts', $cultivation['errors'], TRUE), $cultivation['species'].' : '.implode(', ', $cultivation['errors']));
			}
		}

		ksort($parts);

		$this->assertEquals(['Carotte' => [33.333, 33.333, 33.333], 'Tomate' => [29.0, 70.5, 0.5]], $parts);

	}

	/**
	 * Une répartition en m² sur une série sans surface sort de l'export sans part. L'analyse la refuse et l'aperçu la
	 * montre à 0 %, sans arrêter la copie des autres séries.
	 */
	public function testPartWithoutAreaIsShownAndRefused(): void {

		$eSeries = Series::model()
			->select('id')
			->whereStructure($this->eStructureSource)
			->whereSeason($this->season)
			->whereName('Plan copié Tomate')
			->get();

		$eCultivation = Cultivation::model()
			->select('id')
			->whereSeries($eSeries)
			->get();

		Series::model()->update($eSeries, ['area' => NULL, 'areaTarget' => NULL]);
		Cultivation::model()->update($eCultivation, ['varietiesUnit' => Cultivation::AREA]);
		Slice::model()->whereCultivation($eCultivation)->update(['partPercent' => NULL, 'partArea' => 10]);

		// L'aperçu ne montre les variétés que d'une espèce connue : la source se copie chez elle, où le test a ses espèces
		$import = CsvLib::getImportFromStructure($this->eStructureSource, $this->season, $this->season);
		$result = CsvLib::getCultivationsFromImport($this->eStructureSource, $import);

		$cultivations = array_column(array_merge(...array_column($result['import'], 'cultivations')), NULL, 'species');

		$this->assertEquals([0.0, 0.0, 0.0], array_column($cultivations['Tomate']['varieties'], 'part'));
		$this->assertTrue(in_array('varietyPartZero', $cultivations['Tomate']['errors'], TRUE), implode(', ', $cultivations['Tomate']['errors']));
		$this->assertFalse(in_array('varietyPartZero', $cultivations['Carotte']['errors'], TRUE), implode(', ', $cultivations['Carotte']['errors']));

		$cAction = \work\ActionLib::getByStructure($this->eStructureSource, fqn: [ACTION_SEMIS_DIRECT, ACTION_SEMIS_PEPINIERE, ACTION_PLANTATION, ACTION_RECOLTE], index: 'fqn');
		$h = new CsvUi()->getImportFile($this->eStructureSource, $result, $cAction);

		$this->assertEquals(3, substr_count($h, 'du plan '.\util\TextUi::pc(0)), 'les trois variétés de la série sans surface');
		$this->assertEquals(3, substr_count($h, 'du plan '.\util\TextUi::pc(33.333, 2)), 'les trois variétés de l\'autre série');

	}

	/**
	 * La ferme d'arrivée n'a ni « Petit pois » ni « Ciboule ». La copie les crée : la première renvoie au pois, dont elle est un
	 * autre nom, sans en porter le `fqn` ; la seconde porte le nom même du référentiel, elle en est la copie. Un fichier qui
	 * nomme une espèce inconnue reste refusé, et n'en crée aucune.
	 *
	 * L'écriture demande de gérer la ferme d'arrivée : c'est ici celle de la personne en ligne.
	 */
	public function testTheCopyLinksTheSpeciesItCreates(): void {

		$eStructureDestination = $this->eStructureSource;

		$names = ['Petit pois', 'Ciboule'];

		$references = \reference\Plant::model()
			->select(['id', 'fqn', 'family'])
			->whereFqn('IN', ['pois', 'ciboule-de-chine'])
			->getCollection(index: 'fqn');

		$this->assertEquals(2, $references->count(), 'le référentiel a les deux espèces');

		$getPlants = fn(): array => \plant\Plant::model()
			->select(['name', 'fqn', 'reference', 'family'])
			->whereStructure($eStructureDestination)
			->whereName('IN', $names)
			->sort(['name' => SORT_DESC])
			->getCollection()
			->makeArray(fn(\plant\Plant $ePlant) => [$ePlant['name'], $ePlant['fqn'], $ePlant['reference']['id'] ?? NULL, $ePlant['family']['id'] ?? NULL]);

		\plant\Plant::model()->whereStructure($eStructureDestination)->whereName('IN', $names)->delete();

		$file = CsvLib::getCultivationsFromImport($eStructureDestination, $this->getPlan($names));

		$this->assertEquals([$names, []], [array_values($file['errorsGlobal']['species']), $getPlants()], 'un fichier ne crée pas d\'espèce');

		$copy = CsvLib::getCultivationsFromImport($eStructureDestination, $this->getPlan($names), fromStructure: TRUE);

		$this->assertEquals([0, $names], [$copy['errorsCount'], array_values($copy['infoGlobal']['speciesCreate'])], json_encode($copy['errorsGlobal']));

		$fw = new \FailWatch();

		$this->assertTrue(CsvLib::importCultivations($eStructureDestination, $copy['import'], reset: FALSE), json_encode($fw->get()));

		$this->assertEquals([
			['Petit pois', NULL, $references['pois']['id'], $references['pois']['family']['id']],
			['Ciboule', 'ciboule-de-chine', $references['ciboule-de-chine']['id'], $references['ciboule-de-chine']['family']['id']],
		], array_values($getPlants()));

	}

	/**
	 * La saison d'arrivée remplace celle de la source, et fait disparaître le conflit de saison.
	 *
	 * ⚠️ Le contrôle porte dans les deux sens. Prouver qu'une saison ouverte ne lève pas d'erreur
	 * ne dit rien tant qu'on n'a pas vu la même copie en lever une vers une saison fermée : une
	 * analyse qui n'échoue jamais rendrait le premier contrôle vert pour la mauvaise raison.
	 */
	public function testDestinationSeasonRemovesTheSeasonConflict(): void {

		$eStructureDestination = $this->getStructure(self::DESTINATION);

		// Les saisons ouvertes d'une ferme sont dans sa base, où l'analyse se joue comme dans la page
		\map\ConfigurationLib::forget($eStructureDestination);

		\structure\StructureLib::runInStructure($eStructureDestination, migrate: FALSE, closure: fn() => $this->checkDestinationSeason($eStructureDestination));

	}

	private function checkDestinationSeason(\structure\Structure $eStructureDestination): void {

		// Une saison que la ferme d'arrivée ne connaît pas : elle est hors de ses bornes par
		// construction, `seasonFirst` et `seasonLast` encadrant les saisons ouvertes.
		$seasonOut = (int)$eStructureDestination->conf(\map\Configuration::class)['seasonLast'] + 10;

		$out = CsvLib::getCultivationsFromImport($eStructureDestination, CsvLib::getImportFromStructure($this->eStructureSource, $this->season, $seasonOut));

		$this->assertEquals([$seasonOut], $out['errorsGlobal']['seasons'], "une saison que la ferme d'arrivée n'ouvre pas est refusée");

		$seasonIn = (int)$eStructureDestination->conf(\map\Configuration::class)['seasonLast'];

		$in = CsvLib::getCultivationsFromImport($eStructureDestination, CsvLib::getImportFromStructure($this->eStructureSource, $this->season, $seasonIn));

		$this->assertEquals([], $in['errorsGlobal']['seasons'], "vers une saison ouverte, le conflit de saison n'existe pas");
		$this->assertEquals([$seasonIn, $seasonIn], array_column(array_column($in['import'], 'series'), 'season'), "la saison d'arrivée est celle qui sera écrite");

	}

}
?>
