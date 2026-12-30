<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'networkPerson', 'leftAt') === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// Vide partout, départs passés compris : rien n'a gardé leur date, et aucune ne se déduit.
			if(\data\SchemaLib::hasColumn($base, 'networkPerson', 'leftAt') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`networkPerson` ADD COLUMN `leftAt` DATETIME NULL DEFAULT NULL AFTER `status`, ALGORITHM=INSTANT');
			}

		}

	}

};
?>
