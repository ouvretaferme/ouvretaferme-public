<?php
return new class extends \data\UpgradeLib {

	/*
	 * `public` naît à 0 sur les essais existants, qui ne deviennent pas publics d'eux-mêmes (décidé le 2026-12-16),
	 * puis prend le défaut du .yml, la case cochée à la création. Le défaut seul dit si cette seconde moitié est jouée.
	 */
	const COLUMNS = [
		['trial', 'presentation', 'TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL DEFAULT NULL AFTER description'],
		['trial', 'public', 'TINYINT(1) NOT NULL DEFAULT 0 AFTER presentation'],
		['trial', 'publishedAt', 'DATETIME NULL DEFAULT NULL AFTER closedAt'],
	];

	const MODULES = ['trial\\Funder' => 'trialFunder'];

	// Le logo d'un financeur prend un type de média, que le vhost media sert en public comme celui d'un salon.
	const MEDIA_TYPES = ['trial-funder-logo'];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasTable($base, 'trial')) {

				foreach(self::COLUMNS as [$table, $column]) {
					if(\data\SchemaLib::hasColumn($base, $table, $column) === FALSE) {
						return FALSE;
					}
				}

				if(\data\SchemaLib::getColumnDefault($base, 'trial', 'public') !== '1') {
					return FALSE;
				}

			}

			foreach(self::MODULES as $table) {
				if(\data\SchemaLib::hasTable($base, $table) === FALSE) {
					return FALSE;
				}
			}

			if($this->getMediaTypesMissing($base) !== []) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			// Une base sans la table `trial` la reçoit de `2026-11-12-essais-montage`, qui la crée depuis le .yml,
			// colonnes comprises.
			if(\data\SchemaLib::hasTable($base, 'trial')) {

				foreach(self::COLUMNS as [$table, $column, $definition]) {
					if(\data\SchemaLib::hasColumn($base, $table, $column) === FALSE) {
						\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`'.$table.'` ADD COLUMN '.$column.' '.$definition.', ALGORITHM=INSTANT');
					}
				}

				if(\data\SchemaLib::getColumnDefault($base, 'trial', 'public') !== '1') {
					\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`trial` ALTER COLUMN public SET DEFAULT 1, ALGORITHM=INSTANT');
				}

			}

			foreach(self::MODULES as $module => $table) {

				if(\data\SchemaLib::hasTable($base, $table)) {
					continue;
				}

				// `init()` crée la table dans la base de son modèle, toujours la base commune : la redirection la fait
				// créer dans chacune des bases de `getBases()`.
				$redirected = \ModuleModel::getRedirectedModules();
				\ModuleModel::redirectModules([$module => $base] + $redirected);

				try {
					new \ModuleAdministration($module)->init();
				} finally {
					\ModuleModel::redirectModules($redirected);
				}

			}

			$missing = $this->getMediaTypesMissing($base);

			// La liste se lit en base plutôt que dans `MediaSetting::$images` : un MODIFY qui omettrait une valeur déjà en
			// base la retirerait, et l'ajout en fin de liste reste instantané.
			if($missing !== []) {

				$type = \data\SchemaLib::getColumnType($base, 'media', 'type');
				$values = implode(',', array_map(fn(string $value) => "'".$value."'", $missing));

				// Le `MODIFY` redéfinit la colonne entière : il reprend son jeu de caractères, sa collation et son
				// NULL tels que la base les porte, comme 2026-12-08-association-table-retiree.
				$database = \structure\Structure::model()->pdo();
				$column = $database->select('SELECT CHARACTER_SET_NAME, COLLATION_NAME, IS_NULLABLE, COLUMN_DEFAULT, COLUMN_COMMENT FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = '.$database->quote($base).' AND TABLE_NAME = \'media\' AND COLUMN_NAME = \'type\'')->fetch(\PDO::FETCH_ASSOC);

				if($column['COLUMN_DEFAULT'] !== NULL or $column['COLUMN_COMMENT'] !== '') {
					throw new \Exception($base.'.media.type has a default or a comment that the change would drop, nothing is added');
				}

				\data\SchemaLib::exec('ALTER TABLE `'.$base.'`.`media` MODIFY COLUMN type '.substr($type, 0, -1).','.$values.') CHARACTER SET '.$column['CHARACTER_SET_NAME'].' COLLATE '.$column['COLLATION_NAME'].($column['IS_NULLABLE'] === 'NO' ? ' NOT NULL' : ' NULL').', ALGORITHM=INSTANT');

			}

		}

	}

	private function getMediaTypesMissing(string $base): array {

		$type = \data\SchemaLib::getColumnType($base, 'media', 'type');

		return array_values(array_filter(self::MEDIA_TYPES, fn(string $value) => str_contains($type, "'".$value."'") === FALSE));

	}

};
?>
