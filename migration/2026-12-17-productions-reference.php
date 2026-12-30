<?php
return new class extends \data\UpgradeLib {

	/*
	 * Les ateliers qu'une structure peut déclarer quittent les constantes de `structure\Production` pour une table du
	 * référentiel. Le code qui les lit lève sur une table vide : `check()` compte donc les lignes, et `run()` sème toute
	 * table vide, qu'il vienne de la créer ou non, pour qu'un semis interrompu se reprenne au passage suivant. Seul un
	 * script écrit dans cette table, l'équipe n'y organise rien qu'un nouveau semis écraserait.
	 */

	// Dans l'ordre de l'écran des ateliers d'une structure : cultures, élevage, artisanat, puis « Autre production ».
	private const PRODUCTIONS = [
		['maraichage', \reference\Production::CROP, 'Maraichage diversifié'],
		['legume', \reference\Production::CROP, 'Légume de plein champ'],
		['arboriculture', \reference\Production::CROP, 'Arboriculture'],
		['grande-culture', \reference\Production::CROP, 'Grande culture'],
		['vigne', \reference\Production::CROP, 'Vigne'],
		['petit-fruit', \reference\Production::CROP, 'Petit fruit'],
		['fleur', \reference\Production::CROP, 'Fleur'],
		['semence', \reference\Production::CROP, 'Semence'],
		['horticulture', \reference\Production::CROP, 'Horticulture'],
		['ppam', \reference\Production::CROP, 'Plante aromatique et médicinale'],
		['champignon', \reference\Production::CROP, 'Champignon'],
		['bovin', \reference\Production::ANIMAL, 'Bovin'],
		['caprin', \reference\Production::ANIMAL, 'Caprin'],
		['equin', \reference\Production::ANIMAL, 'Équin'],
		['ovin', \reference\Production::ANIMAL, 'Ovin'],
		['porcin', \reference\Production::ANIMAL, 'Porcin'],
		['volaille', \reference\Production::ANIMAL, 'Volaille'],
		['apiculture', \reference\Production::ANIMAL, 'Apiculture'],
		['cuniculture', \reference\Production::ANIMAL, 'Cuniculture'],
		['boulangerie', \reference\Production::CRAFT, 'Boulangerie'],
		['brasserie', \reference\Production::CRAFT, 'Brasserie'],
		['conserverie', \reference\Production::CRAFT, 'Conserverie'],
		['cosmetique', \reference\Production::CRAFT, 'Cosmétique'],
		['restauration', \reference\Production::CRAFT, 'Restauration'],
		['transformation', \reference\Production::CRAFT, 'Transformation'],
		['other', \reference\Production::OTHER, 'Autre production'],
	];

	public function check(): bool {

		foreach($this->getBases() as $base) {

			if(
				\data\SchemaLib::hasTable($base, 'referenceProduction') === FALSE or
				\data\SchemaLib::countRows($base, 'referenceProduction') === 0
			) {
				return FALSE;
			}

		}

		return TRUE;

	}

	public function run(): void {

		foreach($this->getBases() as $base) {

			$this->createTable($base);

			if(\data\SchemaLib::countRows($base, 'referenceProduction') === 0) {
				$this->seed($base);
			}

		}

		// Tout script qui écrit dans la table efface la liste mise en cache par `reference\ProductionLib::getAll()`.
		\Cache::redis()->delete('reference-production-all');

	}

	private function createTable(string $base): void {

		if(\data\SchemaLib::hasTable($base, 'referenceProduction')) {
			return;
		}

		// `init()` crée la table dans la base de son modèle, toujours la base commune : la redirection la fait créer
		// dans chacune des bases de `getBases()`.
		$redirected = \ModuleModel::getRedirectedModules();
		\ModuleModel::redirectModules(['reference\\Production' => $base] + $redirected);

		try {
			new \ModuleAdministration('reference\\Production')->init();
		} finally {
			\ModuleModel::redirectModules($redirected);
		}

	}

	private function seed(string $base): void {

		$pdo = \structure\Structure::model()->pdo();
		$values = [];

		foreach(self::PRODUCTIONS as $position => [$fqn, $domain, $name]) {
			$values[] = '('.$pdo->api->quote($fqn).', '.$pdo->api->quote($domain).', '.$pdo->api->quote($name).', '.($position + 1).')';
		}

		\data\SchemaLib::exec('INSERT INTO `'.$base.'`.`referenceProduction` (fqn, domain, name, position) VALUES '.implode(', ', $values));

	}

};
?>
