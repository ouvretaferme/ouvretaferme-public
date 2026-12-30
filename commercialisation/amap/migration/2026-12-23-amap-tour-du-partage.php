<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {
			if(\data\SchemaLib::hasColumn($base, 'amapSubscription', 'secondDistributions') === FALSE) {
				return FALSE;
			}
		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {
			if(\data\SchemaLib::hasColumn($base, 'amapSubscription', 'secondDistributions') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE '.$base.'.amapSubscription ADD COLUMN secondDistributions JSON DEFAULT NULL AFTER secondFrom, ALGORITHM=INSTANT');
			}
		}

	}

};
?>
