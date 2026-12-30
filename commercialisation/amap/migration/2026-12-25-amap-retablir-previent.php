<?php
return new class extends \data\UpgradeLib {

	const COLUMNS = [
		'cancelNotified' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER canceledAt',
		'cancelMoved' => 'JSON DEFAULT NULL AFTER cancelNotified'
	];

	public function check(): bool {

		foreach($this->getBases() as $base) {
			foreach(array_keys(self::COLUMNS) as $column) {
				if(\data\SchemaLib::hasColumn($base, 'amapDistribution', $column) === FALSE) {
					return FALSE;
				}
			}
		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {
			foreach(self::COLUMNS as $column => $definition) {
				if(\data\SchemaLib::hasColumn($base, 'amapDistribution', $column) === FALSE) {
					\data\SchemaLib::exec('ALTER TABLE '.$base.'.amapDistribution ADD COLUMN '.$column.' '.$definition.', ALGORITHM=INSTANT');
				}
			}
		}

	}

};
?>
