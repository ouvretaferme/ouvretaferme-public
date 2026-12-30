<?php
return new class extends \data\UpgradeLib {

	/*
	 * Le code écrit l'id du référentiel (`production`) de chaque atelier d'une structure à côté de `fqn`, qui va partir.
	 * Ce script prépare la table à ce retrait : `production` devient obligatoire et unique par structure, et `fqn`
	 * accepte NULL pour le code qui ne l'écrira plus. Un `DEFAULT ''` ne conviendrait pas : `fqn` reste unique par
	 * structure jusqu'à son retrait, et le deuxième atelier d'une structure serait refusé.
	 *
	 * Une base qui n'a plus `fqn` est jouée.
	 */

	private const int SHOWN = 20;

	// L'attente des verrous de la table, en secondes : au-delà, l'`ALTER` renonce au lieu de faire attendre derrière lui
	// chaque requête sur la table.
	private const int LOCK_WAIT = 5;

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasColumn($base, 'structureProduction', 'fqn') === FALSE) {
				continue;
			}

			if(
				$this->isRequired($base) === FALSE or
				\data\SchemaLib::isNullable($base, 'structureProduction', 'fqn') === FALSE or
				$this->hasUnique($base) === FALSE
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
				throw new \Exception('structureProduction n\'a pas de colonne production : jouer d\'abord 2026-12-19-ateliers-structure-production.');
			}

			$this->refuseGaps($base);

			$changes = [];

			if(\data\SchemaLib::isNullable($base, 'structureProduction', 'fqn') === FALSE) {
				$changes[] = 'MODIFY COLUMN fqn varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL';
			}

			if($this->isRequired($base) === FALSE) {
				$changes[] = 'MODIFY COLUMN production int unsigned NOT NULL';
			}

			// Sans rang à la fin du nom : `ModuleModel::handleException()` lirait `unique_1` comme le deuxième UNIQUE du
			// schéma, qui n'en déclare qu'un, et un atelier déjà présent lèverait un avertissement au lieu de son refus.
			if($this->hasUnique($base) === FALSE) {
				$changes[] = 'ADD UNIQUE KEY structureProduction_unique_reference (structure, production)';
			}

			if($changes !== []) {
				$this->bound('structureProduction', fn() => \data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`structureProduction` '.implode(', ', $changes).', ALGORITHM=INPLACE, LOCK=NONE'));
			}

		}

	}

	/**
	 * Joue un `ALTER` avec une attente courte et le mode strict, sans lequel InnoDB refuse `ALGORITHM=INPLACE` sur une
	 * colonne qui devient obligatoire et une recopie remplacerait un NULL sans erreur. La session retrouve ses réglages.
	 */
	private function bound(string $table, \Closure $alter): void {

		$database = \structure\Structure::model()->pdo();
		$mode = (string)$database->selectUnique('SELECT @@SESSION.sql_mode');
		$wait = (int)$database->selectUnique('SELECT @@SESSION.lock_wait_timeout');

		\data\SchemaLib::exec('SET SESSION sql_mode = CONCAT_WS(\',\', NULLIF(@@SESSION.sql_mode, \'\'), \'STRICT_TRANS_TABLES\')');
		\data\SchemaLib::exec('SET SESSION lock_wait_timeout = '.self::LOCK_WAIT);

		try {
			$alter();
		} catch(\QueryDatabaseException $e) {

			// 1205 : l'attente est passée.
			if($e->getCode() !== 1205) {
				throw $e;
			}

			throw new \Exception($table.' n\'a pas changé : une transaction ouverte sur la table a fait attendre plus de '.self::LOCK_WAIT.' s. Relancer le script quand elle est finie.', previous: $e);

		} finally {
			\data\SchemaLib::exec('SET SESSION sql_mode = '.$database->quote($mode));
			\data\SchemaLib::exec('SET SESSION lock_wait_timeout = '.$wait);
		}

	}

	private function isRequired(string $base): bool {

		return (
			\data\SchemaLib::hasColumn($base, 'structureProduction', 'production') and
			\data\SchemaLib::isNullable($base, 'structureProduction', 'production') === FALSE
		);

	}

	private function hasUnique(string $base): bool {
		return in_array(['structure', 'production'], \data\SchemaLib::getIndexes($base, 'structureProduction'), TRUE);
	}

	/**
	 * Lève avant tout `ALTER` si un atelier n'a pas d'id, ou si une structure porte deux fois le même.
	 */
	private function refuseGaps(string $base): void {

		$database = \structure\Structure::model()->pdo();
		$table = '`'.$base.'`.`structureProduction`';
		$refusals = [];

		$empty = $database->select('SELECT id FROM '.$table.' WHERE production IS NULL ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN);

		if($empty !== []) {
			$refusals[] = count($empty).' sans id (lignes '.$this->shorten($empty).')';
		}

		$duplicates = $database->select(
			'SELECT CONCAT(\'structure \', structure, \' atelier \', production) FROM '.$table
			.' WHERE production IS NOT NULL'
			.' GROUP BY structure, production HAVING COUNT(*) > 1 ORDER BY structure, production'
		)->fetchAll(\PDO::FETCH_COLUMN);

		if($duplicates !== []) {
			$refusals[] = count($duplicates).' en double ('.$this->shorten($duplicates).')';
		}

		if($refusals !== []) {
			throw new \Exception('Rien n\'est changé, structureProduction porte des ateliers à corriger : '.implode(', ', $refusals).'.');
		}

	}

	private function shorten(array $values): string {
		return implode(', ', array_slice($values, 0, self::SHOWN)).((count($values) > self::SHOWN) ? '…' : '');
	}

};
?>
