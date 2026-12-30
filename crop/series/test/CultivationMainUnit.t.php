<?php
namespace series;

/**
 * L'unité principale d'une culture change après ses premières récoltes : le total récolté se compte dans la nouvelle
 * unité, et non plus dans l'ancienne. Une récolte faite dans une autre unité reste dans le détail par unité.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=series file=CultivationMainUnit
 */
class CultivationMainUnitTest extends SeriesFixtureTest {

	/** Une récolte terminée, dans l'unité demandée */
	private function harvest(Cultivation $eCultivation, string $unit, float $quantity): void {
		$this->createHarvest($this->createTaskHarvest((clone $eCultivation)->merge(['mainUnit' => $unit])), $quantity);
	}

	/** Le changement d'unité tel que la fiche d'une série le poste */
	private function updateMainUnit(Cultivation $eCultivation, array $input): void {

		$eCultivation = Cultivation::model()
			->select(Cultivation::getSelection())
			->whereId($eCultivation)
			->get();

		$fw = new \FailWatch();

		$properties = new \PropertyList('update');
		$eCultivation->build(array_keys($input), $input, $properties);

		CultivationLib::update($eCultivation, $properties->getBuilt());

		$this->assertTrue($fw->ok(), 'l\'unité est acceptée : '.json_encode($fw->get()));

	}

	/** Ce que la culture dit récolté, dans son unité principale puis ramené au kilo quand elle se compte en kilos */
	private function getHarvested(Cultivation $eCultivation): array {

		$eCultivation = Cultivation::model()
			->select(['mainUnit', 'harvested', 'harvestedNormalized', 'harvestedByUnit'])
			->whereId($eCultivation)
			->get();

		return [$eCultivation['mainUnit'], $eCultivation['harvested'], $eCultivation['harvestedNormalized'], $eCultivation['harvestedByUnit']];

	}

	public function testHarvestedFollowsTheMainUnit(): void {

		if($this->requireAction(ACTION_RECOLTE) === FALSE) {
			return;
		}

		$eCultivation = $this->createCultivation();

		$this->harvest($eCultivation, Cultivation::KG, 36.0);
		$this->harvest($eCultivation, Cultivation::BUNCH, 10.0);

		$byUnit = ['kg' => 36.0, 'bunch' => 10.0];

		$this->assertEquals([Cultivation::KG, 36.0, 36.0, $byUnit], $this->getHarvested($eCultivation), 'la culture se compte en kilos');

		$this->updateMainUnit($eCultivation, ['mainUnit' => Cultivation::BUNCH]);
		$this->assertEquals([Cultivation::BUNCH, 10.0, 10.0, $byUnit], $this->getHarvested($eCultivation), 'en bottes, seules les bottes comptent');

		$this->updateMainUnit($eCultivation, ['mainUnit' => Cultivation::UNIT]);
		$this->assertEquals([Cultivation::UNIT, 0.0, 0.0, $byUnit], $this->getHarvested($eCultivation), 'en pièces, aucune n\'a été récoltée');

		// 36 kg et 10 bottes de 0,2 kg
		$this->updateMainUnit($eCultivation, ['mainUnit' => Cultivation::KG, 'bunchWeight' => 0.2]);
		$this->assertEquals([Cultivation::KG, 36.0, 38.0, $byUnit], $this->getHarvested($eCultivation), 'de retour en kilos, le total ramené au kilo ajoute les bottes');

	}

	public function testCultivationWithoutHarvestStaysEmpty(): void {

		$eCultivation = $this->createCultivation();

		$this->updateMainUnit($eCultivation, ['mainUnit' => Cultivation::BUNCH]);
		$this->assertEquals([Cultivation::BUNCH, NULL, NULL, NULL], $this->getHarvested($eCultivation), 'sans récolte, aucun total n\'apparait');

	}

}
?>
