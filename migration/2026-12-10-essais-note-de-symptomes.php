<?php
return new class extends \data\UpgradeLib {

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasTable($base, 'trialCriterion') and
				str_contains(\data\SchemaLib::getColumnType($base, 'trialCriterion', 'type'), "'symptom'") === FALSE
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// Une base sans la table la reçoit de `2026-11-12-essais-montage`, qui la crée depuis le .yml,
			// valeur comprise.
			if(\data\SchemaLib::hasTable($base, 'trialCriterion') === FALSE) {
				continue;
			}

			$type = \data\SchemaLib::getColumnType($base, 'trialCriterion', 'type');

			// La valeur s'ajoute en fin de la liste lue en base : en fin de liste, MySQL l'ajoute sans
			// recopier la table.
			if(str_contains($type, "'symptom'") === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`trialCriterion` MODIFY COLUMN type '.substr($type, 0, -1).",'symptom') CHARACTER SET ascii COLLATE ascii_bin NOT NULL, ALGORITHM=INSTANT");
			}

		}

	}

};
?>
