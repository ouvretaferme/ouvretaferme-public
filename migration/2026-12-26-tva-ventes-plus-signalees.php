<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'structureConfigurationHistory', 'salesIgnoredAt') === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// Vide partout : aucune structure n'a encore pu demander de ne plus signaler ses ventes
			if(\data\SchemaLib::hasColumn($base, 'structureConfigurationHistory', 'salesIgnoredAt') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`structureConfigurationHistory` ADD COLUMN `salesIgnoredAt` DATETIME NULL DEFAULT NULL AFTER `overwrittenBy`, ALGORITHM=INSTANT');
			}

		}

	}

};
?>
