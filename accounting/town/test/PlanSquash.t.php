<?php
namespace town;

/**
 * Le champ du bourg reçoit la sorte d'une courge ou d'une salade que le plan 3D lit (`SceneLib::getKind()`), y compris quand seuls les
 * tags de sa variété de référence la disent. Ce que dit chaque tag est dans `SceneKind.t.php` de `production/map`.
 *
 * Lancement : dev/test package=town file=PlanSquash
 */
class PlanSquashTest extends \series\SeriesFixtureTest {

	/** Une culture en place sur sa planche, dans sa propre série : une série ne porte pas deux fois la même espèce. */
	private function createCultivationPlaced(\plant\Plant $ePlant, \reference\PlantVariety $eVarietyReference): \series\Cultivation {

		$eSeries = $this->createSeriesBed('Série du bourg');
		$this->createPlace($eSeries, $this->createBed(), 10);

		$eCultivation = $this->createCultivation($eSeries, $ePlant);
		$this->createSlice($eCultivation, $this->createVariety($ePlant, $eVarietyReference));

		return $eCultivation;

	}

	public function testPlansCarryTheKindOfReference(): void {

		if($this->requirePlantShared('courge') === FALSE or $this->requirePlantShared('laitue') === FALSE) {
			return;
		}

		// Le bourg ne prend que les plans qui ont un centre, donc une parcelle tracée. Sans build(), qui vérifierait que le polygone
		// posté est fermé et sans croisement : ce triangle fermé l'est
		\map\ZoneLib::create(new \map\Zone([
			'name' => 'Parcelle du bourg '.uniqid(),
			'structure' => $this->eStructure,
			'area' => 10000,
			'coordinates' => [[3.0, 45.0], [3.2, 45.0], [3.2, 45.2], [3.0, 45.0]],
			'seasonFirst' => NULL,
			'seasonLast' => NULL,
		]));

		$ePlant = $this->createPlantSquash();
		$eCultivationReference = $this->createCultivationPlaced($ePlant, $this->createVarietyShared($this->getPlantShared('courge'), ['butternut']));
		$eCultivationSilent = $this->createCultivationPlaced($ePlant, new \reference\PlantVariety());
		$eCultivationLettuce = $this->createCultivationPlaced($this->createPlantLettuce(), $this->createVarietyShared($this->getPlantShared('laitue'), ['batavia', 'rouge']));

		$plans = TownLib::getPlans($this->eStructure, [$this->getSeason().'-06']);

		$this->assertEquals(1, count($plans), 'une saison, un plan');

		$kinds = array_column(array_merge(...array_column($plans[0]['series'] ?? [], 'cultivations')), 'kind', 'id');

		$this->assertTrue(array_key_exists($eCultivationSilent['id'], $kinds), 'la culture que rien ne rattache est dans le plan');
		$this->assertEquals('butternut', $kinds[$eCultivationReference['id']] ?? NULL, 'la courge que le référentiel dit « Butternut » part au bourg en butternut');
		$this->assertEquals(NULL, $kinds[$eCultivationSilent['id']] ?? NULL, 'celle que rien ne rattache garde la courge orange');
		$this->assertEquals('laitue-batavia~batavia-rouge', $kinds[$eCultivationLettuce['id']] ?? NULL, 'la laitue que le référentiel dit « Batavia » et « Rouge » part au bourg en batavia rouge');

	}

}
?>
