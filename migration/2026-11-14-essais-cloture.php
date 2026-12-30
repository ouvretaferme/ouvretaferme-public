<?php
return new class extends \data\UpgradeLib {

	const COLUMNS = [
		['trial', 'closedAt', 'DATETIME NULL DEFAULT NULL AFTER status'],
		['trial', 'reminderDays', 'SMALLINT UNSIGNED NOT NULL DEFAULT 30 AFTER reminder'],
		['trialParticipant', 'remindedAt', 'DATETIME NULL DEFAULT NULL AFTER invitedAt'],
	];

	public function check(): bool {

		foreach($this->getBases() as $base) {
			foreach(self::COLUMNS as [$table, $column]) {
				if(\data\SchemaLib::hasColumn($base, $table, $column) === FALSE) {
					return FALSE;
				}
			}
		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			foreach(self::COLUMNS as [$table, $column, $definition]) {

				if(\data\SchemaLib::hasColumn($base, $table, $column) === FALSE) {
					\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`'.$table.'` ADD COLUMN '.$column.' '.$definition.', ALGORITHM=INSTANT');
				}

			}

		}

	}

};
?>
