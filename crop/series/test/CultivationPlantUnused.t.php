<?php
namespace series;

/**
 * Changer l'espèce d'une culture est refusé quand une autre culture de la série porte déjà la nouvelle
 * espèce (`Cultivation::plant.unused`), sans quoi l'écriture lève l'index unique (series, plant), que
 * `CultivationLib::update()` ne rattrape pas.
 *
 * La recherche de cette autre culture écartait la culture modifiée par l'identifiant de son ancienne
 * espèce et non par le sien. Espèces et cultures vivent dans la même base de structure, avec chacune
 * leur numérotation : la culture dont le numéro égale celui de l'ancienne espèce échappait au refus.
 * Le cas pose cette coïncidence, en créant l'ancienne espèce sous le numéro de l'autre culture.
 *
 * Lancement : dev/test package=series file=CultivationPlantUnused
 */
class CultivationPlantUnusedTest extends SeriesFixtureTest {

	/** Construit `plant` sur la culture relue comme la page de modification la lit, et rend les fails levés. */
	private function buildPlant(Cultivation $eCultivation, \plant\Plant $ePlant): array {

		$eCultivation = CultivationLib::getById($eCultivation['id']);

		$fw = new \FailWatch();
		$eCultivation->build(['plant'], ['plant' => (string)$ePlant['id']], new \PropertyList('update'));

		return array_map(fn($fail) => $fail[1], $fw->get());

	}

	public function testOtherCultivationNumberedAsFormerPlant(): void {

		$eSeries = $this->createSeries();

		$ePlantTaken = $this->createPlant();
		$eCultivationOther = $this->createCultivation($eSeries, $ePlantTaken);

		if($this->assertDecorPresent(\plant\Plant::model()->whereId($eCultivationOther['id'])->exists() === FALSE, 'un numéro d\'espèce libre égal à celui de la culture') === FALSE) {
			return;
		}

		$ePlantFormer = new \plant\Plant([
			'id' => $eCultivationOther['id'],
			'name' => 'Espèce du décor série '.uniqid(),
			'structure' => $this->eStructure,
			'cycle' => \plant\Plant::ANNUAL,
		]);

		\plant\PlantLib::create($ePlantFormer);

		$eCultivation = $this->createCultivation($eSeries, $ePlantFormer);

		$this->assertEquals(['Cultivation::plant.unused'], $this->buildPlant($eCultivation, $ePlantTaken), 'l\'espèce de l\'autre culture est refusée, même quand son numéro égale celui de l\'ancienne espèce');
		$this->assertEquals([], $this->buildPlant($eCultivation, $ePlantFormer), 'garder son espèce reste permis');

	}

}
?>
