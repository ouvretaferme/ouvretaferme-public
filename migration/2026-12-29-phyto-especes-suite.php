<?php
return new class extends \data\UpgradeLib {

	/*
	 * Les usages E-Phy couvrent six des 45 espèces entrées au référentiel le 29/12/2026
	 * (`2026-12-29-bibliotheque-especes-suite`). Le recalcul réécrit tous les usages d'après
	 * `\reference\PhytoUsageLib::CROPS` : il se rejoue sans dommage.
	 */

	const CROPS = ['Carotte', 'Cultures légumières', 'Fines Herbes', 'Grandes cultures', 'Houblon', 'Légumineuses fourragères', 'Légumineuses potagères (sèches)', 'Tabac'];

	public function check(): bool {

		$plantsByCrop = \reference\PhytoUsageLib::getPlantsByCrop();

		// Le houblon manque encore au référentiel : le script reste à jouer
		if($plantsByCrop['houblon'] === []) {
			return FALSE;
		}

		$cPhytoUsage = \reference\PhytoUsage::model()
			->select(['crop', 'plants'])
			->whereCrop('IN', self::CROPS)
			->group(['crop', 'plants'])
			->getCollection();

		foreach($cPhytoUsage as $ePhytoUsage) {

			if($ePhytoUsage['plants'] !== $plantsByCrop[\reference\PhytoUsageLib::getCropKey($ePhytoUsage['crop'])]) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		$unknown = \reference\PhytoUsageLib::updatePlants();

		if($unknown !== []) {
			echo 'Cultures absentes de la table : '.implode(', ', $unknown)."\n";
		}

	}

};
?>
