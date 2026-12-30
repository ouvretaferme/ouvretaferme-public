<?php
namespace plant;

/**
 * Les lecteurs des ateliers d'une espèce lisent sa liste `productions`, et répondent comme ils répondaient sur ses usages,
 * pour chaque combinaison d'usages du référentiel des espèces. NULL, « pas traduite », n'est pas la liste vide d'une espèce
 * sans usage.
 *
 * Les lectures qui signalent les espèces à NULL, et les familles de la recherche locale, se jouent dans leurs décors :
 * `series:SeriesCloseRate`, `toolbox:Treatment`, `local:Search`.
 *
 * Lancement : dev/test package=plant file=PlantProductionsReaders
 */
class PlantProductionsReadersTest extends \Test {

	const array PRODUCTIONS = [
		'usageVegetable' => ['maraichage', 'legume'],
		'usageFruit' => ['arboriculture', 'vigne'],
		'usageSmallFruit' => ['petit-fruit'],
		'usageFlower' => ['fleur', 'horticulture'],
		'usageAromatic' => ['ppam'],
		'usageMushroom' => ['champignon'],
		'usageField' => ['grande-culture', 'semence'],
	];

	const array COMBINATIONS = [
		[],
		['usageVegetable'],
		['usageFruit'],
		['usageSmallFruit'],
		['usageFlower'],
		['usageAromatic'],
		['usageMushroom'],
		['usageField'],
		['usageFlower', 'usageAromatic'],
		['usageVegetable', 'usageField'],
		['usageVegetable', 'usageAromatic'],
		['usageFlower', 'usageField'],
		['usageSmallFruit', 'usageAromatic'],
		['usageAromatic', 'usageField'],
	];

	public function testRatingAndTrialAnswerAsTheUsagesDid(): void {

		foreach(self::COMBINATIONS as $usages) {

			$case = implode('+', $usages) ?: 'sans usage';

			$vegetable = in_array('usageVegetable', $usages, TRUE);
			$fruit = in_array('usageFruit', $usages, TRUE);

			$values = ['id' => 1, 'fqn' => 'zz', 'productions' => $this->getIds($usages)];
			$eReference = new \reference\Plant($values);

			$this->assertEquals($vegetable, new Plant($values)->acceptRating(), $case.' : la notation');
			$this->assertEquals($vegetable or $fruit, \trial\Trial::acceptPlant($eReference), $case.' : l\'espèce d\'un essai');
			$this->assertEquals($fruit, new \trial\Trial(['plant' => $eReference])->isFruit(), $case.' : un essai d\'arbres');
			$this->assertEquals($fruit, \trial\TrialSetting::getCriteriaProposed($eReference) !== [], $case.' : les critères proposés');

		}

		$values = ['id' => 1, 'fqn' => 'zz', 'productions' => NULL];
		$eReference = new \reference\Plant($values);

		$this->assertFalse(new Plant($values)->acceptRating(), 'à NULL : hors de la notation');
		$this->assertFalse(\trial\Trial::acceptPlant($eReference), 'à NULL : hors des essais');
		$this->assertFalse(new \trial\Trial(['plant' => $eReference])->isFruit(), 'à NULL : pas un essai d\'arbres');
		$this->assertEquals([], \trial\TrialSetting::getCriteriaProposed($eReference), 'à NULL : aucun critère');

	}

	/**
	 * Aucune combinaison d'usages ne sépare le maraîchage du légume de plein champ : une liste qui n'en porte qu'un suffit.
	 */
	public function testEachWorkshopAloneCounts(): void {

		foreach(['maraichage', 'legume', 'arboriculture'] as $fqn) {

			$values = ['id' => 1, 'fqn' => 'zz', 'productions' => [\reference\ProductionLib::getByFqn($fqn)['id']]];

			$this->assertEquals($fqn !== 'arboriculture', new Plant($values)->acceptRating(), $fqn.' seul : la notation');
			$this->assertTrue(\trial\Trial::acceptPlant(new \reference\Plant($values)), $fqn.' seul : l\'espèce d\'un essai');

		}

	}

	/**
	 * Chaque atelier végétal tour à tour seul bio : la conduite dit si l'espèce s'y cultive seulement, avec d'autres, ou pas.
	 */
	public function testTreatmentBookAnswersAsTheUsagesDid(): void {

		$workshops = array_merge(...array_values(self::PRODUCTIONS));

		foreach($workshops as $organic) {

			$cProduction = $this->getWorkshops($workshops, fn(string $fqn) => ($fqn === $organic) ? \structure\Production::YES : \structure\Production::NO);

			foreach(self::COMBINATIONS as $usages) {

				$fqns = $this->getFqns($usages) ?: $workshops;
				$values = array_values(array_unique(array_map(fn(string $fqn) => ($fqn === $organic), array_intersect($workshops, $fqns))));

				$this->assertEquals(
					(count($values) === 1) ? $values[0] : NULL,
					\toolbox\TreatmentLib::getOrganic($cProduction, NULL, new Plant(['id' => 1, 'productions' => $this->getIds($usages)])),
					(implode('+', $usages) ?: 'sans usage').', seul bio : '.$organic
				);

			}

		}

	}

	public function testTreatmentBookFollowsTheProfileOnNull(): void {

		$workshops = ['maraichage', 'arboriculture'];
		$cProduction = $this->getWorkshops($workshops, fn() => \structure\Production::YES);

		$ePlantEmpty = new Plant(['id' => 1, 'productions' => []]);
		$ePlantNull = new Plant(['id' => 2, 'productions' => NULL]);

		$this->assertTrue(\toolbox\TreatmentLib::getOrganic($cProduction, \structure\Structure::NO, $ePlantEmpty), 'sans usage : tous les ateliers végétaux, bio');
		$this->assertFalse(\toolbox\TreatmentLib::getOrganic($cProduction, \structure\Structure::NO, $ePlantNull), 'à NULL : le profil, pas les ateliers');
		$this->assertEquals(NULL, \toolbox\TreatmentLib::getOrganic($cProduction, NULL, $ePlantNull), 'à NULL, profil muet : rien');

	}

	public function testReferenceSearchProposesTheSameSpecies(): void {

		$cPlant = \reference\Plant::model()
			->select(['fqn', 'usageVegetable', 'usageFruit'])
			->whereStatus(\reference\Plant::ACTIVE)
			->getCollection();

		$expected = $cPlant
			->find(fn(\reference\Plant $ePlant) => (($ePlant['usageVegetable'] or $ePlant['usageFruit']) and $ePlant['fqn'] !== 'vigne'))
			->getColumn('fqn');

		$found = \reference\PlantLib::search('', 1000, \trial\TrialSetting::PLANT_PRODUCTIONS, \trial\TrialSetting::PLANT_EXCLUDED)->getColumn('fqn');

		sort($expected);
		sort($found);

		if($this->assertDecorPresent($expected !== [] and count($expected) < $cPlant->count(), 'un référentiel avec des légumes et d\'autres espèces') === FALSE) {
			return;
		}

		$this->assertEquals($expected, $found);

	}

	public function testAnUnknownProductionThrows(): void {

		foreach([
			'une espèce' => fn() => new Plant(['id' => 1, 'productions' => []])->hasProduction(['zz-inconnu']),
			'une espèce à NULL' => fn() => new Plant(['id' => 1, 'productions' => NULL])->hasProduction(['maraichage', 'zz-inconnu']),
			'la recherche du référentiel' => fn() => \reference\PlantLib::search('', 1, ['zz-inconnu']),
		] as $case => $read) {

			$message = '';

			try {
				$read();
			} catch(\Exception $e) {
				$message = $e->getMessage();
			}

			$this->assertTrue(str_contains($message, 'Unknown production'), $case.' : lu « '.$message.' »');

		}

	}

	private function getFqns(array $usages): array {
		return array_merge([], ...array_map(fn(string $usage) => self::PRODUCTIONS[$usage], $usages));
	}

	private function getIds(array $usages): array {
		return array_map(fn(string $fqn) => \reference\ProductionLib::getByFqn($fqn)['id'], $this->getFqns($usages));
	}

	private function getWorkshops(array $fqns, \Closure $organic): \Collection {

		return new \Collection(array_map(fn(string $fqn) => new \structure\Production([
			'fqn' => $fqn,
			'production' => \reference\ProductionLib::getByFqn($fqn),
			'organic' => $organic($fqn),
			'status' => \structure\Production::ACTIVE,
		]), $fqns));

	}

}
?>
