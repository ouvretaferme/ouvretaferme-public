<?php
return new class extends \data\UpgradeLib {

	/*
	 * Une espèce du référentiel et un mot de variété disent leurs ateliers par des usages. Ce script pose à côté
	 * `productions`, les ids de ces ateliers dans `referenceProduction`, et la remplit.
	 *
	 * NULL dit « pas traduite », une liste vide « aucun atelier désigné ». Un atelier absent du référentiel laisse donc
	 * NULL à toute la liste, jamais une liste amputée de cet atelier.
	 *
	 * Seules les lignes NULL s'écrivent : le jour où le code n'écrira plus les usages, ce script ne doit pas refaire
	 * d'après eux une liste que l'équipe aura changée.
	 */

	/** Les ateliers de chaque usage, dans l'ordre que rend `plant\Plant::getProductions()`. */
	const PRODUCTIONS = [
		'vegetable' => ['maraichage', 'legume'],
		'fruit' => ['arboriculture', 'vigne'],
		'small-fruit' => ['petit-fruit'],
		'flower' => ['fleur', 'horticulture'],
		'aromatic' => ['ppam'],
		'mushroom' => ['champignon'],
		'field' => ['grande-culture', 'semence'],
	];

	/** Pour chaque table, la dernière colonne d'usage, et ce qui dit qu'une ligne porte un usage. */
	const TABLES = [
		'referencePlant' => [
			'last' => 'usageField',
			'usages' => [
				'vegetable' => '`usageVegetable`',
				'fruit' => '`usageFruit`',
				'small-fruit' => '`usageSmallFruit`',
				'flower' => '`usageFlower`',
				'aromatic' => '`usageAromatic`',
				'mushroom' => '`usageMushroom`',
				'field' => '`usageField`',
			],
		],
		'referencePlantTag' => [
			'last' => 'usage',
			'usages' => [
				'vegetable' => '`usage` = \'vegetable\'',
				'fruit' => '`usage` = \'fruit\'',
				'small-fruit' => '`usage` = \'small-fruit\'',
				'flower' => '`usage` = \'flower\'',
				'aromatic' => '`usage` = \'aromatic\'',
				'mushroom' => '`usage` = \'mushroom\'',
				'field' => '`usage` = \'field\'',
			],
		],
	];

	public function check(): bool {

		$database = \structure\Structure::model()->pdo();

		foreach($this->getBases() as $base) {

			foreach(array_keys(self::TABLES) as $table) {

				if($this->isOff($base, $table)) {
					continue;
				}

				if(
					\data\SchemaLib::hasColumn($base, $table, 'productions') === FALSE or
					(int)$database->selectUnique('SELECT COUNT(*) FROM `'.$base.'`.`'.$table.'` WHERE productions IS NULL AND '.$this->getTranslation($base, $table).' IS NOT NULL') > 0
				) {
					return FALSE;
				}

			}

		}

		return TRUE;

	}

	public function run(): void {

		$database = \structure\Structure::model()->pdo();

		foreach($this->getBases() as $base) {

			foreach(array_keys(self::TABLES) as $table) {

				if($this->isOff($base, $table)) {
					continue;
				}

				if(\data\SchemaLib::hasColumn($base, $table, 'productions') === FALSE) {

					// Chaque table en clair : `MigrationSchemaSentinel` lit son nom dans la commande.
					\data\SchemaLib::exec(match($table) {
						'referencePlant' => 'ALTER TABLE `'.$base.'`.`referencePlant` ADD COLUMN productions JSON NULL DEFAULT NULL AFTER `usageField`, ALGORITHM=INSTANT',
						'referencePlantTag' => 'ALTER TABLE `'.$base.'`.`referencePlantTag` ADD COLUMN productions JSON NULL DEFAULT NULL AFTER `usage`, ALGORITHM=INSTANT',
					});

				}

				\data\SchemaLib::exec('UPDATE `'.$base.'`.`'.$table.'` SET productions = '.$this->getTranslation($base, $table).' WHERE productions IS NULL');

				$unknown = $database->select('SELECT fqn FROM `'.$base.'`.`'.$table.'` WHERE productions IS NULL ORDER BY fqn')->fetchAll(\PDO::FETCH_COLUMN);

				if($unknown !== []) {
					echo 'Lignes de '.$table.' dont un atelier manque au référentiel, laissées sans ateliers : '.implode(', ', $unknown)."\n";
				}

			}

		}

	}

	/**
	 * Vrai quand il n'y a rien à traduire dans cette table. Les sept usages d'une espèce partent ensemble : le dernier
	 * répond pour tous.
	 */
	private function isOff(string $base, string $table): bool {

		return (
			\data\SchemaLib::hasTable($base, 'referenceProduction') === FALSE or
			\data\SchemaLib::hasColumn($base, $table, self::TABLES[$table]['last']) === FALSE
		);

	}

	/**
	 * Les ids des ateliers d'une ligne, en SQL. `JSON_MERGE_PRESERVE()` met les listes bout à bout et rend NULL dès que
	 * l'une d'elles est NULL.
	 */
	private function getTranslation(string $base, string $table): string {

		$ids = \structure\Structure::model()->pdo()->select('SELECT fqn, id FROM `'.$base.'`.`referenceProduction`')->fetchAll(\PDO::FETCH_KEY_PAIR);

		$lists = [];

		foreach(self::TABLES[$table]['usages'] as $usage => $condition) {

			$productions = array_map(fn(string $fqn): ?int => $ids[$fqn] ?? NULL, self::PRODUCTIONS[$usage]);

			$lists[] = 'IF('.$condition.', '.(in_array(NULL, $productions, TRUE) ? 'NULL' : '\''.json_encode($productions).'\'').', \'[]\')';

		}

		return 'JSON_MERGE_PRESERVE('.implode(', ', $lists).')';

	}

};
?>
