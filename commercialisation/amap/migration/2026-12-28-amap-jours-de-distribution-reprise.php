<?php
return new class extends \data\UpgradeLib {

	// Les valeurs de `amap\Configuration::MONDAY` à `SUNDAY`, un bit par jour.
	const DAYS = ['monday' => 1, 'tuesday' => 2, 'wednesday' => 4, 'thursday' => 8, 'friday' => 16, 'saturday' => 32, 'sunday' => 64];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			// Sans `day`, `2026-12-29-amap-jour-unique-retrait.php` est passé et a vérifié la reprise.
			if(
				\data\SchemaLib::hasColumn($base, 'amapConfiguration', 'day') and
				(int)\structure\Structure::model()->pdo()->selectUnique('SELECT COUNT(*) FROM '.$base.'.amapConfiguration WHERE day IS NOT NULL AND days IS NULL') > 0
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'amapConfiguration', 'day') === FALSE) {
				continue;
			}

			// Le jour réglé devient une liste d'un jour. Une liste déjà remplie ne se touche pas : le bureau a pu la changer.
			foreach(self::DAYS as $day => $bit) {
				\data\SchemaLib::exec('UPDATE '.$base.'.amapConfiguration SET days = '.$bit.' WHERE day = "'.$day.'" AND days IS NULL');
			}

		}

	}

};
?>
