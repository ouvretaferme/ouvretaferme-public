<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasColumn($base, 'learningDateEnrollment', 'anonymizedAt') === FALSE or
				$this->hasIndexDiagnostic($base) === FALSE
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// Une colonne vide par défaut, posée à sa place du .yml : aucune ligne ne se réécrit
			if(\data\SchemaLib::hasColumn($base, 'learningDateEnrollment', 'anonymizedAt') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`learningDateEnrollment` ADD COLUMN `anonymizedAt` DATETIME NULL DEFAULT NULL AFTER `closingMailedAt`, ALGORITHM=INSTANT');
			}

			// L'index que la passe de nuit lit pour savoir si une inscription garde encore un diagnostic,
			// posé sans bloquer les écritures
			if($this->hasIndexDiagnostic($base) === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`learningDateEnrollment` ADD INDEX `learningDateEnrollment_index_2` (`diagnostic`), ALGORITHM=INPLACE, LOCK=NONE');
			}

		}

	}

	// Un index se reconnait à ses colonnes, son nom changeant d'une base à l'autre (`SchemaLib::getIndexes()`).
	private function hasIndexDiagnostic(string $base): bool {
		return in_array(['diagnostic'], \data\SchemaLib::getIndexes($base, 'learningDateEnrollment'), TRUE);
	}

};
?>
