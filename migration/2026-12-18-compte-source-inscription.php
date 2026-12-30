<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'user', 'source') === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// Une colonne vide par défaut, posée à sa place du .yml : aucune ligne ne se réécrit
			if(\data\SchemaLib::hasColumn($base, 'user', 'source') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`user` ADD COLUMN `source` VARCHAR(30) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL AFTER `referer`, ALGORITHM=INSTANT');
			}

		}

	}

};
?>
