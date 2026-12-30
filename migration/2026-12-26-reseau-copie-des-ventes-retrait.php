<?php
return new class extends \data\UpgradeLib {

	const IRREVERSIBLE = 'Sur la base commune, ce que chaque groupe demandait et ce que chaque structure accordait pour la copie des ventes (colonne shareSellingDuplicate de structureCommunity et de structureAffiliation), les groupes à qui elle était ouverte (structureCommunity.hasSellingDuplicate) et ceux qui demandaient les prix des structures (structureCommunity.contributesQuotation), que plus rien ne lit depuis le temps A du lot G267 (8838b61ccc)';

	const COLUMNS = [
		'structureCommunity' => ['shareSellingDuplicate', 'contributesQuotation', 'hasSellingDuplicate'],
		'structureAffiliation' => ['shareSellingDuplicate'],
	];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			foreach(self::COLUMNS as $table => $columns) {

				foreach($columns as $column) {

					if(\data\SchemaLib::hasColumn($base, $table, $column)) {
						return FALSE;
					}

				}

			}

		}

		return TRUE;

	}

	public function run(): void {

		// Un modèle qui déclare encore une colonne la lit à chaque lecture d'un groupe ou d'un rattachement.
		foreach(self::COLUMNS as $table => $columns) {

			$mModule = match($table) {
				'structureCommunity' => \structure\Community::model(),
				'structureAffiliation' => \structure\Affiliation::model(),
			};

			foreach($columns as $column) {

				if($mModule->hasProperty($column)) {
					throw new \Exception($table.' still declares '.$column.', nothing is dropped');
				}

			}

		}

		foreach($this->getBases() as $base) {

			foreach(self::COLUMNS as $table => $columns) {

				foreach($columns as $column) {

					if(\data\SchemaLib::hasColumn($base, $table, $column)) {
						\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`'.$table.'` DROP COLUMN `'.$column.'`, ALGORITHM=INSTANT');
					}

				}

			}

		}

	}

};
?>
