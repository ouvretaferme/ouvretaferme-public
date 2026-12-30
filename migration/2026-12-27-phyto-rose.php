<?php
return new class extends \data\UpgradeLib {

	/*
	 * Les usages E-Phy de la culture « Rosier » couvrent la rose, entrée au référentiel le 27/12/2026
	 * (`2026-12-27-bibliotheque-especes`). Le recalcul réécrit tous les usages d'après `\reference\PhytoUsageLib::CROPS` :
	 * il se rejoue sans dommage.
	 */

	public function check(): bool {

		$plants = \reference\PhytoUsageLib::getPlantsByCrop()['rosier'];

		// La rose manque encore au référentiel : le script reste à jouer
		if($plants === []) {
			return FALSE;
		}

		$cPhytoUsage = \reference\PhytoUsage::model()
			->select('plants')
			->whereCrop('Rosier')
			->group('plants')
			->getCollection();

		foreach($cPhytoUsage as $ePhytoUsage) {

			if($ePhytoUsage['plants'] !== $plants) {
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
