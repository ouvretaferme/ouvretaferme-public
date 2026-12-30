<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'structureFeature', 'sequence') === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// Vraie par défaut : les structures existantes gardent leurs itinéraires techniques, comme celle que crée un code qui ignore la colonne
			if(\data\SchemaLib::hasColumn($base, 'structureFeature', 'sequence') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE '.$base.'.structureFeature ADD COLUMN sequence tinyint(1) NOT NULL DEFAULT 1 AFTER wallet, ALGORITHM=INSTANT');
			}

		}

	}

};
?>
