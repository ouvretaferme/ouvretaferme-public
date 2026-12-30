<?php
return new class extends \data\UpgradeLib {

	/*
	 * Les usages E-Phy couvrent huit des dix espèces entrées au référentiel le 28/12/2026
	 * (`2026-12-28-bibliotheque-especes-illustratrice`). Le recalcul réécrit tous les usages d'après
	 * `\reference\PhytoUsageLib::CROPS` : il se rejoue sans dommage.
	 */

	const CROPS = ['Arachide', 'Carotte', 'Cultures fruitières', 'Cultures légumières', 'Epinard', 'Fruits à coque', 'Grandes cultures', 'Légumineuses fourragères', 'Légumineuses potagères (sèches)', 'Noisetier', 'Salsifis'];

	public function check(): bool {

		$plantsByCrop = \reference\PhytoUsageLib::getPlantsByCrop();

		// La noisette manque encore au référentiel : le script reste à jouer
		if($plantsByCrop['noisetier'] === []) {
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
