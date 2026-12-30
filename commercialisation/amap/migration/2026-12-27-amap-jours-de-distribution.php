<?php
return new class extends \data\UpgradeLib {

	// Remplie par `2026-12-28-amap-jours-de-distribution-reprise.php`, avec le code qui la lit.
	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'amapConfiguration', 'days') === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'amapConfiguration', 'days') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE '.$base.'.amapConfiguration ADD COLUMN days INT UNSIGNED NULL DEFAULT NULL AFTER day, ALGORITHM=INSTANT');
			}

		}

	}

};
?>
