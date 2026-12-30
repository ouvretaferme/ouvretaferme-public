<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'structureAffiliation', 'productionInvitedAt') === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// Une colonne vide par défaut, posée à sa place du .yml : aucune ligne ne se réécrit
			if(\data\SchemaLib::hasColumn($base, 'structureAffiliation', 'productionInvitedAt') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`structureAffiliation` ADD COLUMN `productionInvitedAt` DATETIME NULL DEFAULT NULL AFTER `shareSellingDuplicate`, ALGORITHM=INSTANT');
			}

		}

	}

};
?>
