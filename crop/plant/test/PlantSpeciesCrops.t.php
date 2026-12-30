<?php
namespace plant;

/**
 * Les cultures phytosanitaires des dix espèces du 2026-12-28 (`PlantReferenceLib::SPECIES_ILLUSTRATED`) et des 45 du
 * 2026-12-29 (`PlantReferenceLib::SPECIES_MORE`) :
 *
 * - chaque espèce a celles que l'annexe du catalogue national des usages lui donne en la nommant, elle ou sa culture de
 *   référence, ou en nommant toutes les légumineuses pour le mélilot, et aucune autre ;
 * - `migration/2026-12-28-phyto-especes-illustratrice.php`, puis `migration/2026-12-29-phyto-especes-suite.php`, les
 *   écrivent sur les usages déjà en base, et se disent joués ensuite.
 *
 * Lancement : dev/test package=plant file=PlantSpeciesCrops
 */
class PlantSpeciesCropsTest extends \dev\TransactionTest {

	protected function getTransactionModel(): \ModuleModel {
		return \reference\Plant::model();
	}

	/** « Traitements généraux » couvre toutes les espèces et n'est donc pas compté. */
	public function testEachPlantHasTheCropsOfTheCatalog(): void {

		$expected = [
			'arachide' => ['arachide', 'grandes cultures'],
			'caseille' => [],
			'chayotte' => ['cultures légumières'],
			'noisette' => ['cultures fruitières', 'fruits à coque', 'noisetier'],
			'pensee' => [],
			'pois-chiche' => ['cultures légumières', 'légumineuses potagères (sèches)'],
			'pourpier' => ['cultures légumières', 'epinard'],
			'salsifis' => ['carotte', 'cultures légumières', 'salsifis'],
			'scorsonere' => ['carotte', 'cultures légumières', 'salsifis'],
			'trefle' => ['grandes cultures', 'légumineuses fourragères'],
		];

		$this->assertEquals($expected, $this->getCrops(PlantReferenceLib::SPECIES_ILLUSTRATED));

	}

	/** Les 39 autres n'ont que « Traitements généraux » : l'annexe ne les nomme pas, ou au milieu de cultures laissées dehors. */
	public function testSixPlantsOfTheLastBatchHaveCrops(): void {

		$crops = $this->getCrops(PlantReferenceLib::SPECIES_MORE);

		$this->assertEquals(45, count($crops));
		$this->assertEquals([
			'angelique' => ['fines herbes'],
			'houblon' => ['grandes cultures', 'houblon'],
			'lentille' => ['cultures légumières', 'légumineuses potagères (sèches)'],
			'melilot' => ['grandes cultures', 'légumineuses fourragères'],
			'persil-tubereux' => ['carotte', 'cultures légumières'],
			'tabac' => ['grandes cultures', 'tabac'],
		], array_filter($crops));

	}

	public function testTheScriptWritesTheUsages(): void {
		$this->playScripts('2026-12-28-bibliotheque-especes-illustratrice', '2026-12-28-phyto-especes-illustratrice', PlantReferenceLib::SPECIES_ILLUSTRATED, 'Salsifis', ['salsifis', 'scorsonere']);
	}

	public function testTheLastScriptWritesTheUsages(): void {
		$this->playScripts('2026-12-29-bibliotheque-especes-suite', '2026-12-29-phyto-especes-suite', PlantReferenceLib::SPECIES_MORE, 'Tabac', ['tabac']);
	}

	/** `$name` pose les espèces, `$namePhyto` écrit leurs usages. */
	private function playScripts(string $name, string $namePhyto, array $plants, string $crop, array $fqns): void {

		$script = require LIME_DIRECTORY.'/migration/'.$namePhyto.'.php';

		\reference\Plant::model()->whereFqn('IN', array_keys($plants))->delete();

		$this->assertFalse($script->check(), 'sans les espèces, le script reste à jouer');

		(require LIME_DIRECTORY.'/migration/'.$name.'.php')->run();

		\reference\PhytoUsage::model()->whereCrop('IN', $script::CROPS)->delete();

		$this->assertTrue($script->check(), 'une installation sans catalogue des usages ne l\'attend pas');

		$ePhytoUsage = $this->createUsage($crop);
		$ePhytoUsageOutside = $this->createUsage('Riz');

		$this->assertFalse($script->check(), 'un usage sans ses espèces, le script reste à jouer');

		$script->run();

		$this->assertTrue($script->check(), 'joué, il le dit');

		$expected = \reference\Plant::model()->whereFqn('IN', $fqns)->sort('id')->getColumn('id');

		$this->assertEquals(count($fqns), count($expected));
		$this->assertEquals([$expected, []], [$this->getPlants($ePhytoUsage), $this->getPlants($ePhytoUsageOutside)], $crop.' couvre ses espèces, le riz aucune');

	}

	private function getCrops(array $plants): array {

		$crops = [];

		foreach(array_keys($plants) as $fqn) {
			$crops[$fqn] = array_keys(array_filter(\reference\PhytoUsageLib::CROPS, fn(array|string $fqns) => is_array($fqns) and in_array($fqn, $fqns, TRUE)));
			sort($crops[$fqn]);
		}

		return $crops;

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
