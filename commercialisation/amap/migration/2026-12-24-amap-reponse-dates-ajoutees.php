<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {
			if(\data\SchemaLib::hasColumn($base, 'amapProducer', 'datesAnsweredAt') === FALSE) {
				return FALSE;
			}
		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {
			if(\data\SchemaLib::hasColumn($base, 'amapProducer', 'datesAnsweredAt') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE '.$base.'.amapProducer ADD COLUMN datesAnsweredAt DATE DEFAULT NULL AFTER datesEndAt, ALGORITHM=INSTANT');
			}
		}

	}

};
?>
