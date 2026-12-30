<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'trialParticipant', 'declinedAt') === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// Vide partout : jusqu'ici, une ferme invitée ne pouvait pas refuser un essai.
			if(\data\SchemaLib::hasColumn($base, 'trialParticipant', 'declinedAt') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`trialParticipant` ADD COLUMN `declinedAt` DATETIME NULL DEFAULT NULL AFTER `remindedAt`, ALGORITHM=INSTANT');
			}

		}

	}

};
?>
