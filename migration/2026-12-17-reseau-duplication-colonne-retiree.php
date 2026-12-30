<?php
return new class extends \data\UpgradeLib {

	const IRREVERSIBLE = 'Les publics à qui chaque groupe demandait et chaque structure accordait la duplication de sa production, colonne shareProductionDuplicate de structureCommunity et de structureAffiliation sur la base commune, que plus rien ne lit depuis 2026-12-17-reseau-partage-equipe-seule';

	const TABLES = ['structureCommunity', 'structureAffiliation'];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			foreach(self::TABLES as $table) {

				if(\data\SchemaLib::hasColumn($base, $table, 'shareProductionDuplicate')) {
					return FALSE;
				}

			}

		}

		return TRUE;

	}

	public function run(): void {

		// Un modèle qui déclare encore la colonne la lit à chaque lecture d'un groupe ou d'un rattachement.
		if(
			\structure\Community::model()->hasProperty('shareProductionDuplicate') or
			\structure\Affiliation::model()->hasProperty('shareProductionDuplicate')
		) {
			throw new \Exception('structure\Community or structure\Affiliation still declares shareProductionDuplicate, nothing is dropped');
		}

		foreach($this->getBases() as $base) {

			foreach(self::TABLES as $table) {

				if(\data\SchemaLib::hasColumn($base, $table, 'shareProductionDuplicate')) {
					\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`'.$table.'` DROP COLUMN `shareProductionDuplicate`, ALGORITHM=INSTANT');
				}

			}

		}

	}

};
?>
