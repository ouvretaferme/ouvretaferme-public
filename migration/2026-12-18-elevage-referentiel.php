<?php
return new class extends \data\UpgradeLib {

	/*
	 * Le référentiel des espèces et races élevées (chantier agriculture, lot E1-especes) : deux tables neuves de la base
	 * commune, dont la première reçoit quinze espèces quand elle est vide, l'atelier de l'escargot (`heliciculture`) entrant
	 * avant elles dans `referenceProduction`, puis la recopie de ces espèces dans chaque base de
	 * structure qui porte déjà `animalSpecies`. Ces bases ont passé `MigrateLib::do382()` avant le référentiel, et
	 * `animal\SpeciesLib::duplicateMissing()` n'y a rien écrit.
	 *
	 * `check()` ne lit que le schéma (README, « Un semis ne se rejoue pas ») : l'équipe pourra renommer ou retirer une
	 * espèce du référentiel sans qu'un passage suivant la repose.
	 */

	// L'atelier que l'escargot demande, rangé après le dernier atelier d'élevage (Cuniculture), décidé le 2026-12-18. Son
	// id suit ceux de la table, sans valeur fixée.
	private const PRODUCTION = ['heliciculture', 'Héliciculture', 'cuniculture'];

	// fqn, nom, couleur, atelier du domaine ANIMAL de `referenceProduction` (`2026-12-17-productions-reference`).
	private const SPECIES = [
		['abeille', 'Abeille', '#d9a21b', 'apiculture'],
		['ane', 'Âne', '#8c7a6b', 'equin'],
		['bovin', 'Bovin', '#7a4a2a', 'bovin'],
		['caille', 'Caille', '#b59a6d', 'volaille'],
		['canard', 'Canard', '#3f7f5a', 'volaille'],
		['chevre', 'Chèvre', '#a88a5c', 'caprin'],
		['cheval', 'Cheval', '#5c3b28', 'equin'],
		['dinde', 'Dinde', '#8b2f2f', 'volaille'],
		['escargot', 'Escargot', '#a07850', 'heliciculture'],
		['lapin', 'Lapin', '#9f8f80', 'cuniculture'],
		['mouton', 'Mouton', '#c9c0a8', 'ovin'],
		['oie', 'Oie', '#9aa5ad', 'volaille'],
		['pintade', 'Pintade', '#4f4f6f', 'volaille'],
		['porc', 'Porc', '#d98c8c', 'porcin'],
		['poule', 'Poule', '#c0632b', 'volaille'],
	];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasTable($base, 'referenceAnimalSpecies') === FALSE or
				\data\SchemaLib::hasTable($base, 'referenceAnimalBreed') === FALSE
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			if(\data\SchemaLib::hasTable($base, 'referenceAnimalSpecies') === FALSE) {
				$this->createTable($base, 'reference\\AnimalSpecies');
			}

			// Sur une table vide, et non sur une table qu'on vient de créer : un passage interrompu après la création
			// laisse une table sans espèce, que le passage suivant sème.
			if(\data\SchemaLib::countRows($base, 'referenceAnimalSpecies') === 0) {
				$this->addProduction($base);
				$this->seed($base);
			}

			if(\data\SchemaLib::hasTable($base, 'referenceAnimalBreed') === FALSE) {
				$this->createTable($base, 'reference\\AnimalBreed');
			}

		}

		// Tout script qui écrit dans `referenceProduction` efface la liste mise en cache par `reference\ProductionLib::getAll()`.
		\Cache::redis()->delete('reference-production-all');

		$this->copy(first($this->getBases()));

	}

	/**
	 * L'atelier se pose par son fqn, et seulement s'il manque : un passage qui le trouve déjà n'y touche pas. Les ateliers
	 * rangés après celui qui le précède reculent d'un rang pour lui faire place.
	 */
	private function addProduction(string $base): void {

		[$fqn, $name, $after] = self::PRODUCTION;

		$pdo = \structure\Structure::model()->pdo();

		$exists = $pdo
			->select('SELECT COUNT(*) FROM `'.$base.'`.`referenceProduction` WHERE fqn = '.$pdo->api->quote($fqn))
			->fetchColumn();

		if((int)$exists > 0) {
			return;
		}

		$position = (int)$pdo
			->select('SELECT position FROM `'.$base.'`.`referenceProduction` WHERE fqn = '.$pdo->api->quote($after))
			->fetchColumn();

		\data\SchemaLib::exec('UPDATE `'.$base.'`.`referenceProduction` SET position = position + 1 WHERE position > '.$position);
		\data\SchemaLib::exec(
			'INSERT INTO `'.$base.'`.`referenceProduction` (fqn, domain, name, position) VALUES ('
				.$pdo->api->quote($fqn).', '.$pdo->api->quote(\reference\Production::ANIMAL).', '.$pdo->api->quote($name).', '.($position + 1)
			.')'
		);

	}

	private function createTable(string $base, string $module): void {

		// `init()` crée la table dans la base de son modèle, toujours la base commune : la redirection la fait créer
		// dans chacune des bases de `getBases()`.
		$redirected = \ModuleModel::getRedirectedModules();
		\ModuleModel::redirectModules([$module => $base] + $redirected);

		try {
			new \ModuleAdministration($module)->init();
		} finally {
			\ModuleModel::redirectModules($redirected);
		}

	}

	private function seed(string $base): void {

		$pdo = \structure\Structure::model()->pdo();
		$values = [];

		foreach(self::SPECIES as [$fqn, $name, $color, $production]) {

			$values[] = '('.$pdo->api->quote($fqn).', '.$pdo->api->quote($name).', '.$pdo->api->quote($color).', '
				.'(SELECT id FROM `'.$base.'`.`referenceProduction` WHERE fqn = '.$pdo->api->quote($production).' AND domain = '.$pdo->api->quote(\reference\Production::ANIMAL).'), '
				.'CURDATE())';

		}

		\data\SchemaLib::exec('INSERT INTO `'.$base.'`.`referenceAnimalSpecies` (fqn, name, color, production, createdAt) VALUES '.implode(', ', $values));

	}

	/**
	 * La recopie de `animal\SpeciesLib::duplicateMissing()`, en SQL : une espèce dont le `fqn` ou le nom est déjà pris
	 * dans la structure se saute, et `INSERT IGNORE` couvre une copie concurrente. Une structure supprimée n'a plus de
	 * base à servir ; une base sans `animalSpecies` la recevra de `do380()`, et sa copie de `do382()`.
	 */
	private function copy(string $base): void {

		$pdo = \structure\Structure::model()->pdo();

		$ids = $pdo
			->select('SELECT id FROM `'.$base.'`.`structure`')
			->fetchAll(\PDO::FETCH_COLUMN);

		foreach($ids as $id) {

			$database = \structure\StructureSetting::getDatabaseName(new \structure\Structure(['id' => (int)$id]));

			if(
				\data\SchemaLib::hasDatabase($database) === FALSE or
				\data\SchemaLib::hasTable($database, 'animalSpecies') === FALSE
			) {
				continue;
			}

			\data\SchemaLib::exec(
				'INSERT IGNORE INTO `'.$database.'`.`animalSpecies` (name, fqn, reference, structure, color, production, status, createdAt)'
				.' SELECT r.name, r.fqn, r.id, '.(int)$id.', r.color, r.production, r.status, CURDATE()'
				.' FROM `'.$base.'`.`referenceAnimalSpecies` r'
				.' WHERE NOT EXISTS ('
					.'SELECT 1 FROM `'.$database.'`.`animalSpecies` s'
					.' WHERE s.structure = '.(int)$id.' AND (s.fqn = r.fqn OR s.name = r.name)'
				.')'
			);

		}

	}

};
?>
