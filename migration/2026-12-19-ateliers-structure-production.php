<?php
return new class extends \data\UpgradeLib {

	/*
	 * Chaque atelier d'une structure (`structureProduction`) cite l'atelier du référentiel par son id, dans la colonne
	 * `production`, à côté de `fqn` qu'il garde. Le code écrit les deux colonnes ; ce script pose la colonne si elle
	 * manque et la remplit d'après `fqn` sur les lignes qui ne la portent pas encore.
	 *
	 * L'étape 1 du `.md` fait le même travail avant le code, qui écrit dans la colonne dès son déploiement. Ce script
	 * se joue après lui et rattrape les ateliers créés entre les deux par l'ancien code, qui ne connaît que `fqn`.
	 * Rejoué, il ne touche que les lignes encore vides.
	 *
	 * Une base qui n'a plus `fqn` est jouée : ses ateliers ne citent plus que l'id, et rien n'y est à traduire.
	 */

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'structureProduction', 'fqn') === FALSE) {
				continue;
			}

			if(
				\data\SchemaLib::hasColumn($base, 'structureProduction', 'production') === FALSE or
				$this->countEmpty($base) > 0
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'structureProduction', 'fqn') === FALSE) {
				continue;
			}

			if(\data\SchemaLib::hasColumn($base, 'structureProduction', 'production') === FALSE) {
				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`structureProduction` ADD COLUMN production int unsigned DEFAULT NULL AFTER fqn, ALGORITHM=INSTANT');
			}

			\data\SchemaLib::exec(
				'UPDATE `'.$base.'`.`structureProduction` m1'
				.' JOIN `'.$base.'`.`referenceProduction` m2 ON m2.fqn = m1.fqn'
				.' SET m1.production = m2.id'
				.' WHERE m1.production IS NULL'
			);

		}

	}

	/**
	 * Les ateliers dont le métier est au référentiel et qui ne le citent pas encore par son id. Un métier absent du
	 * référentiel n'a pas d'id à recevoir et ne compte pas.
	 */
	private function countEmpty(string $base): int {

		return (int)\structure\Structure::model()->pdo()
			->select(
				'SELECT COUNT(*) FROM `'.$base.'`.`structureProduction` m1'
				.' JOIN `'.$base.'`.`referenceProduction` m2 ON m2.fqn = m1.fqn'
				.' WHERE m1.production IS NULL'
			)
			->fetchColumn();

	}

};
?>
