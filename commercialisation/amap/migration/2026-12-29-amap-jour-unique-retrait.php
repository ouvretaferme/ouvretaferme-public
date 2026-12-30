<?php
return new class extends \data\UpgradeLib {

	/**
	 * Les jours de distribution d'une AMAP vivent dans `amapConfiguration.days`, que
	 * `2026-12-28-amap-jours-de-distribution-reprise.php` a remplie depuis `day`. Le modèle ne déclare plus `day`,
	 * que le script retire.
	 */
	const IRREVERSIBLE = 'La colonne day de amapConfiguration, reprise dans days, que plus rien n\'écrit ni ne lit';

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'amapConfiguration', 'day')) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		if(\amap\Configuration::model()->hasProperty('day')) {
			throw new \Exception('amap\Configuration still declares day, nothing is dropped');
		}

		$bases = array_filter($this->getBases(), fn(string $base) => \data\SchemaLib::hasColumn($base, 'amapConfiguration', 'day'));

		// Toutes les bases se vérifient avant qu'une seule perde sa colonne.
		foreach($bases as $base) {

			if(
				\data\SchemaLib::hasColumn($base, 'amapConfiguration', 'days') === FALSE or
				(int)\amap\Configuration::model()->pdo()->selectUnique('SELECT COUNT(*) FROM `'.$base.'`.`amapConfiguration` WHERE `day` IS NOT NULL AND `days` IS NULL') > 0
			) {
				throw new \Exception($base.'.amapConfiguration still has a day to copy, play 2026-12-28-amap-jours-de-distribution-reprise first, nothing is dropped');
			}

		}

		foreach($bases as $base) {
			\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`amapConfiguration` DROP COLUMN `day`, ALGORITHM=INSTANT');
		}

	}

};
?>
