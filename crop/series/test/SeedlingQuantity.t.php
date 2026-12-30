<?php
namespace series;

/**
 * Les colonnes « Semences » et « Plants » de Séries (`CultivationLib::fillSeedlingQuantity()`) : les quantités de
 * Semences et plants, marge de sécurité comprise, sur chaque culture.
 *
 * Aucun décor en base : le calcul ne lit que l'élément, construit ici avec ses seules propriétés.
 *
 * Lancement : dev/test package=series file=SeedlingQuantity
 */
class SeedlingQuantityTest extends \Test {

	public function testSeedling(): void {

		$this->assertQuantity([1100, NULL], [], 'un semis direct compte des semences, avec la marge du semis');
		$this->assertQuantity([2400, 1200], ['seedling' => Cultivation::YOUNG_PLANT, 'seedlingSeeds' => 2], 'un plant produit compte les deux, avec la marge des plants');
		$this->assertQuantity([NULL, 1000], ['seedling' => Cultivation::YOUNG_PLANT_BOUGHT], 'un plant acheté n\'a ni semence ni marge');
		$this->assertQuantity([NULL, NULL], ['seedling' => NULL], 'sans implantation choisie');
		$this->assertQuantity([NULL, NULL], ['density' => NULL], 'sans densité');

	}

	public function testVarieties(): void {

		$cSlice = new \Collection([
			new Slice(['variety' => new \plant\Variety(), 'partPercent' => 30]),
			new Slice(['variety' => new \plant\Variety(), 'partPercent' => 70])
		]);

		$this->assertQuantity([1100, NULL], ['cSlice' => $cSlice], 'les variétés se cumulent');

		// L'affichage des variétés de la ligne lit la même liste
		$eCultivation = $this->fill([]);
		$this->assertTrue($eCultivation['cSlice']->empty(), 'une culture sans variété n\'en reçoit pas');

	}

	public function testPerennial(): void {

		$this->assertQuantity([1100, NULL], [], 'la première saison d\'une pérenne s\'implante', ['cycle' => Series::PERENNIAL, 'perennialSeason' => 1]);
		$this->assertQuantity([NULL, NULL], [], 'une pérenne installée n\'a plus rien à semer', ['cycle' => Series::PERENNIAL, 'perennialSeason' => 2]);

	}

	public function testArea(): void {

		$this->assertQuantity([550, NULL], [], 'la surface assolée passe devant l\'objectif', ['area' => 50]);
		$this->assertQuantity([NULL, NULL], [], 'sans surface ni objectif', ['areaTarget' => NULL]);

	}

	private function assertQuantity(array $expected, array $cultivation, string $message, array $series = []): void {

		$eCultivation = $this->fill($cultivation, $series);

		$this->assertEquals($expected, [$eCultivation['seeds'], $eCultivation['youngPlants']], $message);

	}

	// 100 m² à 10 plants par m², une graine par plant
	private function fill(array $cultivation, array $series = []): Cultivation {

		$eCultivation = new Cultivation($cultivation + [
			'series' => new Series($series + [
				'use' => Series::BLOCK,
				'cycle' => Series::ANNUAL,
				'perennialSeason' => NULL,
				'area' => NULL,
				'areaTarget' => 100,
				'length' => NULL,
				'lengthTarget' => NULL
			]),
			'plant' => new \plant\Plant(['seedsSafetyMargin' => 10, 'plantsSafetyMargin' => 20]),
			'seedling' => Cultivation::SOWING,
			'seedlingSeeds' => 1,
			'distance' => Cultivation::DENSITY,
			'density' => 10.0,
			'varietiesUnit' => Cultivation::PERCENT,
			'cSlice' => new \Collection()
		]);

		CultivationLib::fillSeedlingQuantity(new \Collection([new \Collection([$eCultivation])])->setDepth(2));

		return $eCultivation;

	}

}
