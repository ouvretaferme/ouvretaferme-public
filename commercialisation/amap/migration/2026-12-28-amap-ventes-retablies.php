<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {
			if(\data\SchemaLib::hasColumn($base, 'amapDistribution', 'salesResumed') === FALSE) {
				return FALSE;
			}
		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {
			if(\data\SchemaLib::hasColumn($base, 'amapDistribution', 'salesResumed') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE '.$base.'.amapDistribution ADD COLUMN salesResumed TINYINT(1) NOT NULL DEFAULT 0 AFTER cancelMoved, ALGORITHM=INSTANT');
			}
		}

	}

};
?>
