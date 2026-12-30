<?php
return new class extends \data\UpgradeLib {

	/**
	 * La bibliothèque d'un réseau lit à chaque page les fermes de sa population qui ont des cultures en ligne
	 * (`aggregate\CultivationLib::getStructuresOnline()`) : sans index sur `structure`, la requête parcourt toute la table.
	 */
	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasIndex($base, 'aggregateCultivation', 'aggregateCultivation_index_2') === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasIndex($base, 'aggregateCultivation', 'aggregateCultivation_index_2') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE '.$base.'.aggregateCultivation ADD INDEX aggregateCultivation_index_2 (structure, online), ALGORITHM=INPLACE, LOCK=NONE');
			}

		}

	}

};
?>
