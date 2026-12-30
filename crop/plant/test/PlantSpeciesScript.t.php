<?php
namespace plant;

/**
 * Les scripts qui posent une fournée d'espèces au référentiel (`migration/2026-12-27-bibliotheque-especes.php`,
 * `migration/2026-12-28-bibliotheque-especes-illustratrice.php` et
 * `migration/2026-12-29-bibliotheque-especes-suite.php`) face à leur liste : la famille de chaque espèce est au
 * référentiel ou entre avec elle, et aucune famille n'entre pour rien.
 *
 * Et les deux derniers, joués dans la transaction du test : chacun pose ses espèces, telles que la liste les dit et avec
 * leurs ateliers, les ajoute à « Traitements généraux », se dit alors joué, et n'écrit rien quand un nom est déjà pris.
 *
 * Lancement : dev/test package=plant file=PlantSpeciesScript
 */
class PlantSpeciesScriptTest extends \dev\TransactionTest {

	const ILLUSTRATED = '2026-12-28-bibliotheque-especes-illustratrice';
	const MORE = '2026-12-29-bibliotheque-especes-suite';

	protected function getTransactionModel(): \ModuleModel {
		return \reference\Plant::model();
	}

	/** Une famille mal écrite arrêterait le script avant sa première espèce. */
	public function testEveryFamilyIsKnown(): void {

		foreach(['2026-12-27-bibliotheque-especes' => PlantReferenceLib::SPECIES, self::ILLUSTRATED => PlantReferenceLib::SPECIES_ILLUSTRATED, self::MORE => PlantReferenceLib::SPECIES_MORE] as $name => $plants) {

			$script = $this->getScript($name);

			$known = [...\reference\PlantFamily::model()->select('fqn')->getColumn('fqn'), ...array_keys($script::FAMILIES)];
			$families = array_unique(array_column($plants, 'family'));

			$this->assertEquals([], array_values(array_diff($families, $known)), $name.' : familles ni au référentiel ni dans le script');
			$this->assertEquals([], array_values(array_diff(array_keys($script::FAMILIES), $families)), $name.' : familles créées pour rien');

		}

	}

	public function testTheScriptAddsThePlants(): void {

		$this->playScript(self::ILLUSTRATED, PlantReferenceLib::SPECIES_ILLUSTRATED, [
			'noisette' => ['Noisette', 'Noisetier', '#a56a34', 0, 24001, Plant::PERENNIAL, Plant::FRUIT, 'betulaceae'],
			'pensee' => ['Pensée', 'Viola cornuta', '#6b4a9e', 0, NULL, Plant::ANNUAL, NULL, 'violaceae'],
			'scorsonere' => ['Scorsonère', 'Salsifis noir', '#4a3a2c', 12, 69002, Plant::ANNUAL, Plant::ROOT, 'asteraceae'],
		]);

	}

	public function testTheLastScriptAddsThePlants(): void {

		$this->playScript(self::MORE, PlantReferenceLib::SPECIES_MORE, [
			'laurier' => ['Laurier', 'Laurier sauce', '#3f6b3a', 0, 91099, Plant::PERENNIAL, NULL, 'lauraceae'],
			'persil-tubereux' => ['Persil tubéreux', 'Persil à grosse racine, Persil racine', '#cdbb8d', 12, 62005, Plant::ANNUAL, Plant::ROOT, 'apiaceae'],
			'tetragone' => ['Tétragone', 'Tétragone cornue', '#4f8a4f', 0, NULL, Plant::ANNUAL, Plant::LEAF, 'aizoaceae'],
		]);

	}

	private function playScript(string $name, array $plants, array $expected): void {

		$script = $this->getScript($name);

		$this->removePlants($script, $plants);
		$ePhytoUsage = $this->createUsage('Traitements généraux');

		$this->assertFalse($script->check(), 'sans les espèces, le script reste à jouer');

		$script->run();

		$this->assertTrue($script->check(), 'joué, il le dit');

		$read = fn(): array => array_column(\reference\Plant::model()
			->select(['id', 'fqn', 'name', 'aliases', 'color', 'storage', 'oepp', 'cycle', 'organ', 'productions', 'family' => ['fqn']])
			->whereFqn('IN', array_keys($plants))
			->sort('fqn')
			->getCollection()
			->makeArray(fn(\reference\Plant $ePlant) => [...$ePlant->extracts(['id', 'fqn', 'name', 'aliases', 'color', 'storage', 'oepp', 'cycle', 'organ', 'productions']), 'family' => $ePlant['family']['fqn']]), NULL, 'fqn');

		$plantsRead = $read();

		$this->assertEquals(array_keys($plants), array_keys($plantsRead), 'toutes les espèces, et par ordre de nom');
		$this->assertEquals($expected, array_map(fn(string $fqn) => array_values(array_diff_key($plantsRead[$fqn], ['id' => NULL, 'fqn' => NULL, 'productions' => NULL])), array_combine(array_keys($expected), array_keys($expected))));

		// NULL quand un atelier manque au référentiel, une liste vide quand l'espèce n'a aucun usage
		$this->assertEquals([], array_keys(array_filter($plantsRead, fn(array $plant) => ($plant['productions'] ?? []) === [])), 'chaque espèce a ses ateliers');

		$ids = array_column($plantsRead, 'id');

		$this->assertEquals([], array_diff($ids, $this->getPlants($ePhytoUsage)), '« Traitements généraux » les couvre');

		$script->run();

		$this->assertEquals($ids, array_column($read(), 'id'), 'rejoué, il ne recrée rien');

		foreach(array_keys($script::FAMILIES) as $family) {

			\reference\PlantFamily::model()->whereFqn($family)->delete();
			$this->assertFalse($script->check(), 'sans la famille '.$family.', il reste à jouer');

			PlantReferenceLib::createFamilies($script::FAMILIES, TRUE);
			$this->assertTrue($script->check(), $family.' remise, il se redit joué');

		}

	}

	public function testATakenNameStopsTheScript(): void {

		$this->playTakenName(self::ILLUSTRATED, PlantReferenceLib::SPECIES_ILLUSTRATED, 'trefle');
		$this->playTakenName(self::MORE, PlantReferenceLib::SPECIES_MORE, 'laurier');

	}

	private function playTakenName(string $name, array $plants, string $fqn): void {

		$script = $this->getScript($name);

		$this->removePlants($script, $plants);

		$ePlantFamily = \reference\PlantFamily::model()->select('id')->whereFqn('fabaceae')->get();

		// build() validerait une saisie, et le décor veut exactement ce nom sous un autre fqn
		\reference\PlantLib::create(new \reference\Plant([
			'name' => $plants[$fqn]['name'], 'fqn' => 'zz-'.$fqn.'-du-decor', 'cycle' => Plant::ANNUAL, 'organ' => NULL,
			'color' => '#373737', 'family' => $ePlantFamily, 'storage' => 0,
		]));

		$message = NULL;

		try {
			$script->run();
		} catch(\Exception $e) {
			$message = $e->getMessage();
		}

		$this->assertEquals('Noms déjà portés par une autre espèce du référentiel : '.$plants[$fqn]['name'].' (zz-'.$fqn.'-du-decor)', $message);
		$this->assertEquals(0, \reference\Plant::model()->whereFqn('IN', array_keys($plants))->count(), 'aucune espèce écrite');
		$this->assertFalse(\reference\PlantFamily::model()->whereFqn('IN', array_keys($script::FAMILIES))->exists(), 'ni aucune famille');

	}

	private function getScript(string $name): \data\UpgradeLib {
		return require LIME_DIRECTORY.'/migration/'.$name.'.php';
	}

	/** Le référentiel d'avant le script, qui est peut-être déjà joué sur cette base. */
	private function removePlants(\data\UpgradeLib $script, array $plants): void {
		\reference\Plant::model()->whereFqn('IN', array_keys($plants))->delete();
		\reference\PlantFamily::model()->whereFqn('IN', array_keys($script::FAMILIES))->delete();
	}

	private function createUsage(string $crop): \reference\PhytoUsage {

		// build() validerait une saisie : ce produit est inventé, pour ne pas dépendre du catalogue de cette base
		$ePhyto = new \reference\Phyto(['amm' => 'TEST'.uniqid(), 'name' => 'Produit du décor '.uniqid(), 'otherNames' => []]);
		\reference\PhytoLib::create($ePhyto);

		$ePhytoUsage = new \reference\PhytoUsage(['product' => $ePhyto, 'crop' => $crop, 'treatment' => 'Trt Part.Aer.', 'target' => 'Mildiou(s)', 'plants' => []]);
		\reference\PhytoUsageLib::create($ePhytoUsage);

		return $ePhytoUsage;

	}

	private function getPlants(\reference\PhytoUsage $ePhytoUsage): array {
		return \reference\PhytoUsage::model()->select('plants')->whereId($ePhytoUsage)->get()['plants'];
	}

}
?>
