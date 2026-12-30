<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'passOffer', 'description') === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'passOffer', 'description') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`passOffer` ADD COLUMN `description` MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL AFTER `name`, ALGORITHM=INSTANT');
			}

		}

	}

};
?>
