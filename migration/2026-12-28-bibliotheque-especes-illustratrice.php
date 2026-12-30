<?php
return new class extends \data\UpgradeLib {

	/*
	 * Entrent au référentiel dix espèces, avec la famille botanique qui manquait à la noisette. Les bases des structures
	 * n'en reçoivent rien ici.
	 *
	 * « Traitements généraux » couvre toutes les espèces du référentiel : les usages phytosanitaires se recalculent en
	 * dernier. Arrêté juste avant, ce script se dirait joué, et c'est `2026-12-01-phyto-fruits`, qui compare chaque usage
	 * à la table, qui se redirait à jouer.
	 */

	const FAMILIES = [
		'betulaceae' => ['name' => 'Bétulacées'],
	];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasColumn($base, 'referencePlantFamily', 'fqn') === FALSE or
				\data\SchemaLib::hasColumn($base, 'referencePlant', 'fqn') === FALSE
			) {
				return FALSE;
			}

		}

		return (
			\reference\PlantFamily::model()->whereFqn('IN', array_keys(self::FAMILIES))->count() === count(self::FAMILIES) and
			\reference\Plant::model()->whereFqn('IN', array_keys(\plant\PlantReferenceLib::SPECIES_ILLUSTRATED))->count() === count(\plant\PlantReferenceLib::SPECIES_ILLUSTRATED)
		);

	}

	public function run(): void {

		$this->checkBefore();

		\plant\PlantReferenceLib::createFamilies(self::FAMILIES, TRUE);
		\plant\PlantReferenceLib::createPlants(\plant\PlantReferenceLib::SPECIES_ILLUSTRATED, TRUE);

		$unknown = \reference\PhytoUsageLib::updatePlants();

		if($unknown !== []) {
			echo 'Cultures absentes de la table : '.implode(', ', $unknown)."\n";
		}

	}

	/**
	 * Ce qui arrêterait la fournée au milieu, ou poserait un modèle sur l'id d'une espèce de structure, arrête le script
	 * avant sa première écriture : un nom déjà pris par une autre espèce, une séquence d'ids montée au-delà de
	 * `ID_FLOOR_OWNED`, que `2026-11-30-bibliotheque-fruits` a redescendue.
	 */
	private function checkBefore(): void {

		$cPlant = \reference\Plant::model()
			->select(['name', 'fqn'])
			->whereName('IN', array_column(\plant\PlantReferenceLib::SPECIES_ILLUSTRATED, 'name'))
			->whereFqn('NOT IN', array_keys(\plant\PlantReferenceLib::SPECIES_ILLUSTRATED))
			->getCollection();

		if($cPlant->notEmpty()) {
			throw new \Exception('Noms déjà portés par une autre espèce du référentiel : '.implode(', ', $cPlant->makeArray(fn(\reference\Plant $ePlant) => $ePlant['name'].' ('.$ePlant['fqn'].')')));
		}

		foreach($this->getBases() as $base) {

			$autoIncrement = \structure\Structure::model()->pdo()->manager->getAutoIncrement($base, 'referencePlant');

			if($autoIncrement !== NULL and $autoIncrement + count(\plant\PlantReferenceLib::SPECIES_ILLUSTRATED) >= \reference\PlantLib::ID_FLOOR_OWNED) {
				throw new \Exception($base.'.referencePlant : la séquence des ids est à '.$autoIncrement.', un modèle neuf coïnciderait avec une espèce de structure. La redescendre comme lowerNextId() de migration/2026-11-30-bibliotheque-fruits.php, puis rejouer ce script');
			}

		}

	}

};
?>
