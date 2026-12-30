<?php
namespace data;

/**
 * Pose dans les bases de dev ce que les modules déclarent et qu'elles n'ont pas (`data/schema`) : l'écart se lit par
 * `SchemaLib`, la table se crée ou se reconstruit par `ModuleAdministration`. En production, un changement de schéma
 * passe par sa migration, et `assertEnvironment()` refuse toute autre installation que la dev.
 *
 * La reconstruction ne recopie que les colonnes communes à l'ancienne table et au module. Une colonne qu'elle perdrait,
 * ou dont le nouveau type arrondirait les valeurs sans que MySQL le refuse, se lit donc d'abord, dans toutes les bases, et
 * arrête avant la première écriture (`getPlan()`). Une colonne en trop dans une table qu'elle ne touche pas ne risque rien,
 * et se dit seulement.
 */
class SchemaInstallLib {

	const EXIT_FAILED = 1;
	const EXIT_WAITING = 2;

	/** `remove=all` accepte toute perte : le contrôle d'une contribution, sur une base jetable */
	const REMOVE_ALL = 'all';

	public static function assertEnvironment(string $environment): void {

		if($environment !== ENV_DEV) {
			throw new \Exception('data/schema ne tourne qu\'en dev, jamais en '.$environment);
		}

	}

	/**
	 * Les bases à lire avec leurs modules : la base commune, puis celle de chaque structure, que rien n'ouvre ici.
	 * `connect` rattache les packages à la base juste avant son écriture, sans jouer ses migrations. `late` dit une
	 * base de structure que `data/upgrade` n'a pas mise au niveau du code.
	 *
	 * Les tables comptables ne sont dues qu'à une structure qui a la comptabilité (`hasAccounting`), comme dans les
	 * migrations de `MigrateLib`, et dont la base l'a reçue par `CompanyLib::initializeAccounting()`, qui pose toutes les
	 * tables et remplit `journal\JournalCode`. Une base de dev recréée sous une structure qui avait déjà la comptabilité ne
	 * porte que les tables des migrations jouées depuis : les compléter ici la laisserait sans ses journaux.
	 *
	 * @return array<string, array{models: \ModuleModel[], connect: \Closure, late: bool, notes: string[]}>
	 */
	public static function getBases(string $package = '', string $module = ''): array {

		if($module !== '' and $package === '') {
			throw new \Exception('module='.$module.' se donne avec son package=');
		}

		$isKept = fn(\ModuleModel $model) => (
			($package === '' or $model->getPackage() === $package) and
			($module === '' or $model->getModule() === $package.'\\'.$module)
		);

		$bases = [];

		foreach(array_filter(SchemaLib::getCommonModels(), $isKept) as $model) {
			$bases[$model->getDatabase()] ??= ['models' => [], 'connect' => fn() => NULL, 'late' => FALSE, 'notes' => []];
			$bases[$model->getDatabase()]['models'][] = $model;
		}

		$packagesStructure = \structure\StructureSetting::getPackages();

		$classes = array_filter(\structure\StructureLib::getModuleNames(), fn(string $class) => in_array(explode('\\', $class)[0], $packagesStructure));
		$models = array_values(array_filter(array_map(fn(string $class) => ('\\'.$class)::model(), $classes), $isKept));

		if($bases === [] and $models === []) {
			throw new \Exception('aucun module ne répond à package='.$package.' module='.$module);
		}

		if($models === []) {
			return $bases;
		}

		$basesByStructure = \structure\StructureLib::getDatabasesWithTable(\securing\Log::model()->getTable());

		$cStructure = \structure\Structure::model()
			->select('id', 'version')
			->whereId('IN', array_keys($basesByStructure))
			->sort('id')
			->getCollection();

		$packagesAccounting = \structure\StructureSetting::getAccountingPackages();
		$modelsStart = array_values(array_filter($models, fn(\ModuleModel $model) => in_array($model->getPackage(), $packagesAccounting) === FALSE));

		$structuresAccounting = \structure\Feature::model()
			->whereHasAccounting(TRUE)
			->getColumn('structure')
			->getIds();

		// Une reconstruction interrompue peut n'avoir laissé du témoin que sa copie
		$basesAccounting = ($packagesAccounting === []) ? [] : (
			\structure\StructureLib::getDatabasesWithTable(\journal\JournalCode::model()->getTable()) +
			\structure\StructureLib::getDatabasesWithTable('backup_'.\journal\JournalCode::model()->getTable())
		);

		foreach($cStructure as $eStructure) {

			$hasAccounting = in_array($eStructure['id'], $structuresAccounting);
			$isInstalled = array_key_exists($eStructure['id'], $basesAccounting);

			$modelsDue = ($hasAccounting and $isInstalled) ? $models : $modelsStart;
			$isSkipped = ($hasAccounting and $isInstalled === FALSE and $models !== $modelsStart);

			if($modelsDue === [] and $isSkipped === FALSE) {
				continue;
			}

			$bases[$basesByStructure[$eStructure['id']]] = [
				'models' => $modelsDue,
				'connect' => fn() => \structure\StructureLib::connectDatabase($eStructure, migrate: FALSE),
				'late' => $eStructure['version'] < MigrateLib::VERSION * 10,
				'notes' => $isSkipped ? ['comptabilité activée sans que sa base l\'ait reçue, ses tables comptables ne sont pas lues'] : []
			];

		}

		return $bases;

	}

	/**
	 * Lit toutes les bases, puis n'écrit que si aucune n'arrête. `$isForced` reconstruit chaque table lue, `$remove`
	 * nomme en `table.colonne` les colonnes qu'on accepte de perdre ou de voir arrondies. `$bounds` porte les bornes
	 * reçues, que reprennent les commandes à taper ensuite.
	 *
	 * @return array{code: int, lines: string[], end: string}
	 */
	public static function play(array $bases, bool $isWrite, bool $isForced = FALSE, array $remove = [], string $bounds = '', string $environment = LIME_ENV): array {

		self::assertEnvironment($environment);

		$tables = [];
		$stops = [];
		$losses = [];
		$notes = [];
		$removed = [];

		foreach($bases as $base => ['models' => $models, 'late' => $isLate, 'notes' => $notesBase]) {

			if($isLate) {
				$stops[] = $base.' : base en retard de migration. Jouer d\'abord : '.self::getPhp('data/upgrade');
				continue;
			}

			$plan = self::getPlan($base, $models, $isForced, $remove);

			$tables[$base] = $plan['tables'];
			$removed = [...$removed, ...$plan['removed']];

			foreach($plan['stops'] as $stop) {
				$stops[] = $base.' : '.$stop;
			}

			foreach($plan['losses'] as $name => $loss) {
				$losses[] = ['name' => $name, 'line' => $base.' : '.$loss];
			}

			foreach([...$notesBase, ...$plan['notes']] as $note) {
				$notes[] = $base.' : '.$note;
			}

		}

		$isAll = ($remove === [self::REMOVE_ALL]);
		$accepted = $isAll ? $remove : array_values(array_intersect($remove, $removed));

		// Toutes les pertes ensemble : une commande qui n'en accepterait qu'une s'arrêterait sur la suivante
		$command = self::getCommand($bounds, array_unique([...$accepted, ...array_column($losses, 'name')]));

		foreach($losses as ['line' => $line]) {
			$stops[] = $line.'. Pour l\'accepter : '.$command;
		}

		if($isAll === FALSE) {
			foreach(array_diff($remove, $removed) as $column) {
				$stops[] = 'remove='.$column.' ne désigne aucune colonne à perdre. Sans elle : '.$command;
			}
		}

		$tables = array_filter($tables);

		if($stops !== []) {
			return [
				'code' => self::EXIT_FAILED,
				'lines' => [...$stops, ...$notes, ...self::getLines($tables)],
				'end' => MigrationPlayLib::getEnd('ECHEC', 'rien n\'a été écrit, '.count($stops).' point(s) à régler ci-dessus', $command)
			];
		}

		$lines = self::getLines($tables);

		$count = count(array_filter($bases, fn(array $base) => $base['models'] !== []));

		if($isForced and $lines === []) {
			return ['code' => self::EXIT_FAILED, 'lines' => $notes, 'end' => MigrationPlayLib::getEnd('ECHEC', 'aucune table posée pour '.$bounds.', '.$count.' base(s) lue(s)'.($count === 0 ? ', aucune structure n\'a de base qui porte ce module' : ''))];
		}

		if($lines !== [] and $isWrite === FALSE) {
			return ['code' => self::EXIT_WAITING, 'lines' => [...$notes, ...$lines], 'end' => MigrationPlayLib::getEnd('EN ATTENTE', 'lecture à blanc, '.count($lines).' table(s) à poser', $command)];
		}

		$written = [];

		try {

			foreach($tables as $base => $tablesBase) {

				$bases[$base]['connect']();

				foreach($tablesBase as $table => ['model' => $model, 'action' => $action]) {
					self::write($base, $model, $action);
					$written[] = $base.'.'.$table;
				}

			}

		} catch(\Throwable $e) {
			throw new \Exception(rtrim($e->getMessage(), '.').'. Déjà posé : '.($written === [] ? 'rien' : implode(', ', $written)).'. Suite : '.$command, previous: $e);
		}

		return ['code' => 0, 'lines' => [...$notes, ...$lines], 'end' => self::getEnd($count, count($lines), $isForced)];

	}

	/**
	 * La dernière ligne d'un passage sans arrêt : ce qui a été lu, et ce que la lecture ne compare pas.
	 */
	private static function getEnd(int $bases, int $tables, bool $isForced): string {

		$said = $bases.' base(s) lue(s), '.$tables.' table(s) posée(s)';

		if($isForced) {
			return MigrationPlayLib::getEnd('REUSSI', $said.' telles que leur .m.php les déclare');
		}

		$next = self::getPhp('data/schema package=<package> module=<Module> write=1').' pour un module changé sur l\'un de ces points';

		if($tables === 0) {
			$next = self::getPhp('dev/module package=<package> module=<Module> flags=EB').' pour un .yml de la base commune changé sans son .m.php, flags=ET pour une table neuve, flags=E puis data/schema pour une base de structure, '.$next;
		}

		return MigrationPlayLib::getEnd('REUSSI', $said.', aucune table, colonne ni valeur d\'enum des .m.php ne manque. Les types, les index, la nullabilité, les valeurs par défaut et les valeurs d\'enum retirées ne sont pas comparés', $next);

	}

	private static function getCommand(string $bounds, array $remove): string {
		return self::getPhp('data/schema'.($bounds === '' ? '' : ' '.$bounds).($remove === [] ? '' : ' remove='.implode(',', $remove)).' write=1');
	}

	private static function getPhp(string $command): string {
		return 'php framework/lime.php -e dev '.$command;
	}

	/**
	 * Régénère le `.m.php`. Dans la base commune, `flags=E` seul est refusé tant qu'une colonne manque à la table
	 * (`dev\ModuleLib::getMissingColumns()`), et `B` la reconstruit du même geste. Il n'ouvre pas les bases de structure.
	 */
	private static function getModuleCommand(\ModuleModel $model, bool $isInstalled): string {

		$isCommon = in_array($model->getPackage(), \structure\StructureSetting::getPackages()) === FALSE;

		return self::getPhp('dev/module package='.$model->getPackage().' module='.explode('\\', $model->getModule())[1].' flags='.(($isCommon and $isInstalled) ? 'EB' : 'E'));

	}

	private static function getSql(string $query): string {
		return 'mysql -e "'.$query.'"';
	}

	/**
	 * @return string[] Une ligne par table à créer ou à reconstruire
	 */
	private static function getLines(array $tables): array {

		$lines = [];

		foreach($tables as $base => $tablesBase) {
			foreach($tablesBase as $table => ['action' => $action, 'reasons' => $reasons]) {
				$lines[] = $base.' : '.$table.', '.(($action === 'init') ? 'à créer' : 'à reconstruire, '.SchemaLib::countRows($base, $table).' ligne(s)').($reasons === [] ? '' : ' ('.implode(', ', $reasons).')');
			}
		}

		return $lines;

	}

	/**
	 * Ce que la base demande : les tables à créer ou à reconstruire, ce qui arrête, les pertes que `$remove` n'accepte
	 * pas, ce qui est en trop ailleurs, et les colonnes de `$remove` qu'elle porte.
	 */
	private static function getPlan(string $base, array $models, bool $isForced, array $remove): array {

		$real = SchemaLib::getColumnTypes($base);
		$models = array_combine(array_map(fn(\ModuleModel $model) => $model->getTable(), $models), $models);
		$installed = array_intersect_key($real, $models);

		$tables = [];

		foreach(SchemaLib::compareSchema($models, $installed) as $missing) {

			$table = explode('.', $missing)[0];

			$tables[$table] ??= ['model' => $models[$table], 'action' => array_key_exists($table, $installed) ? 'rebuild' : 'init', 'reasons' => []];

			if($missing !== $table) {
				$tables[$table]['reasons'][] = '+ '.$missing;
			}

		}

		$extra = SchemaLib::compareExtra($models, $installed);
		$isAll = ($remove === [self::REMOVE_ALL]);

		$removed = [];

		foreach($isAll ? $extra : $remove as $name) {

			[$table, $column] = explode('.', $name, 2) + [1 => ''];

			if(
				array_key_exists($column, $installed[$table] ?? []) and
				$models[$table]->hasProperty($column) === FALSE
			) {
				$tables[$table] ??= ['model' => $models[$table], 'action' => 'rebuild', 'reasons' => []];
				$tables[$table]['reasons'][] = '- '.$name;
				$removed[] = $name;
			}

		}

		if($isForced) {
			foreach(array_keys($installed) as $table) {
				$tables[$table] ??= ['model' => $models[$table], 'action' => 'rebuild', 'reasons' => []];
			}
		}

		$stops = [];
		$losses = [];
		$notes = [];

		if($isForced) {
			foreach(array_keys(array_diff_key($models, $installed, $tables)) as $table) {
				$notes[] = $table.' n\'est pas en base, et SchemaLib::HERITAGE la dit jamais créée, elle n\'est pas posée';
			}
		}

		foreach($extra as $name) {

			[$table, $column] = explode('.', $name);

			if(array_key_exists($table, $tables) === FALSE) {
				$notes[] = $name.' est en base et son module ne la déclare plus'.(self::isRefusingInsert($base, $table, $column) ? ', NOT NULL et sans valeur par défaut : chaque insertion dans '.$table.' échoue' : '').'. Pour la retirer : '.self::getCommand('', [$name]);
			}

		}

		foreach(array_intersect_key($installed, $tables) as $table => $columns) {

			$model = $models[$table];
			$added = array_diff($model->getProperties(), array_keys($columns));

			// Une colonne laissée en base par `HERITAGE` n'est pas un écart, mais une reconstruction la perdrait
			foreach(array_diff(array_keys($columns), $model->getProperties()) as $column) {
				$losses[$table.'.'.$column] = $table.'.'.$column.' est en base et son module ne la déclare plus, la reconstruction la perdrait'.($added === [] ? '' : '. Si elle a changé de nom : '.self::getSql('ALTER TABLE '.$base.'.'.$table.' RENAME COLUMN '.$column.' TO '.implode('|', $added)));
			}

			if(SchemaLib::countRows($base, $table) === 0) {
				continue;
			}

			foreach($columns as $column => $type) {
				if($model->hasProperty($column) and self::isNarrowed($model, $column, $type)) {
					$losses[$table.'.'.$column] = $table.'.'.$column.' est en '.$type.' en base, et le type que déclare son module peut en arrondir ou en couper les valeurs';
				}
			}

			foreach($added as $property) {
				if(self::isRequired($model, $property)) {
					$stops[] = $table.'.'.$property.' refuse NULL et n\'a pas de valeur par défaut en base, les lignes de la table ne peuvent pas la recevoir. La rendre facultative ou lui donner une valeur par défaut dans le .yml, puis : '.self::getModuleCommand($model, isInstalled: TRUE);
				}
			}

		}

		if($isAll) {
			$losses = [];
		} else {
			$removed = array_unique([...$removed, ...array_intersect($remove, array_keys($losses))]);
			$losses = array_diff_key($losses, array_flip($remove));
		}

		foreach(array_keys($models) as $table) {
			if(array_key_exists('backup_'.$table, $real)) {
				$stops[] = self::getBackupStop($base, $table, array_key_exists($table, $real));
			}
		}

		return [
			'tables' => $tables,
			'stops' => $stops,
			'losses' => $losses,
			'notes' => $notes,
			'removed' => $removed
		];

	}

	/**
	 * Une reconstruction interrompue a laissé `backup_<table>`. Une table vide se retire sans rien perdre. Quand les deux
	 * portent des lignes, leur nombre ne dit pas lesquelles : une table que la coupure a laissée vide a pu se remplir
	 * depuis. Aucune commande qui retire l'une des deux n'est alors donnée.
	 */
	private static function getBackupStop(string $base, string $table, bool $hasTable): string {

		$backup = 'backup_'.$table;

		$rows = $hasTable ? SchemaLib::countRows($base, $table) : 0;
		$rowsBackup = SchemaLib::countRows($base, $backup);

		$message = $backup.' porte '.$rowsBackup.' ligne(s) depuis une reconstruction interrompue, et '.$table.($hasTable ? ' en porte '.$rows : ' est absente');

		if($rows === 0) {
			return $message.'. Pour remettre la copie : '.self::getSql(($hasTable ? 'DROP TABLE '.$base.'.'.$table.'; ' : '').'RENAME TABLE '.$base.'.'.$backup.' TO '.$base.'.'.$table);
		}

		if($rowsBackup === 0) {
			return $message.'. Pour retirer la copie vide : '.self::getSql('DROP TABLE '.$base.'.'.$backup);
		}

		return $message.', sans que leurs contenus aient été comparés. Retirer '.$backup.' perd les lignes d\'avant la coupure que '.$table.' n\'a pas reçues, retirer '.$table.' perd ce qui s\'y est écrit depuis. Pour les comparer avant de choisir : '.self::getSql('SELECT * FROM '.$base.'.'.$backup.'; SELECT * FROM '.$base.'.'.$table);

	}

	/**
	 * La recopie peut changer la valeur sans que MySQL le refuse : une décimale arrondie, une heure perdue, une valeur
	 * d'enum devenue son rang. Un texte, un entier ou un enum trop étroit se refuse, et l'ancienne table revient.
	 */
	private static function isNarrowed(\ModuleModel $model, string $property, string $installed): bool {

		$type = $model->getPropertyType($property);

		// Un texte garde tout ce qu'un nombre, une date ou un enum écrivent
		$isText = preg_match('/^(int|serial|element|decimal|float|bool|set|date|time|enum|ipv4)/', $type) !== 1;

		if($isText) {
			return FALSE;
		}

		return match(strtok($installed, '( ')) {
			'decimal' => $type !== 'decimal' or $model->getProperty($property)['decimal'] < (int)explode(',', $installed)[1],
			'float' => str_starts_with($type, 'float') === FALSE,
			'double' => $type !== 'float64',
			'datetime' => $type !== 'datetime',
			'date' => in_array($type, ['date', 'datetime']) === FALSE,
			'time' => $type !== 'time',
			'tinyint', 'smallint', 'mediumint', 'int', 'bigint' => ($type === 'enum' or str_starts_with($type, 'float')),
			'enum', 'char', 'varchar', 'text', 'mediumtext', 'longtext', 'json' => $type !== 'enum',
			default => FALSE
		};

	}

	private static function isRefusingInsert(string $base, string $table, string $column): bool {
		return (SchemaLib::isNullable($base, $table, $column) === FALSE and SchemaLib::getColumnDefault($base, $table, $column) === NULL);
	}

	/**
	 * La colonne n'a aucune valeur à donner aux lignes en place : `ModuleAdministration::buildField()` ne pose en base
	 * qu'un défaut scalaire ou un `Set`, jamais l'heure, la personne en ligne ni un tableau.
	 */
	private static function isRequired(\ModuleModel $model, string $property): bool {

		$default = $model->getDefaultValue($property);

		return (
			$model->isPropertyNull($property) === FALSE and
			is_scalar($default) === FALSE and
			$default instanceof \Set === FALSE
		);

	}

	private static function write(string $base, \ModuleModel $model, string $action): void {

		if($model->getDatabase() !== $base) {
			throw new \Exception($model->getModule().' écrirait dans '.$model->getDatabase().' au lieu de '.$base);
		}

		try {

			$administration = new \ModuleAdministration($model->getModule());

			match($action) {
				'init' => $administration->init(),
				'rebuild' => $administration->rebuild()
			};

		} catch(\Throwable $e) {

			$table = $model->getTable();

			if(SchemaLib::hasTable($base, 'backup_'.$table)) {
				$state = self::getBackupStop($base, $table, SchemaLib::hasTable($base, $table));
			} else {
				$state = 'Aucune ligne n\'est perdue. Corriger le .yml, puis : '.self::getModuleCommand($model, isInstalled: $action === 'rebuild');
			}

			throw new \Exception($base.' : '.$table.' n\'a pas été posée, '.rtrim($e->getMessage(), '.').'. '.$state, previous: $e);

		}

	}

}
?>
