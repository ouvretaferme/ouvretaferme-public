<?php
namespace data;

require_once LIME_DIRECTORY.'/framework/dev/test/ModuleRebuildFixture.php';

/**
 * `data/schema` (`SchemaInstallLib`) pose dans les bases de dev ce que les modules déclarent, sans perdre une ligne ni
 * une colonne : ce qu'il ajoute, ce qui l'arrête avant la première écriture, et ce que chaque fin dit à l'appelant.
 *
 * L'écart se fabrique dans la base et non dans le module : une colonne retirée de la table est celle qu'une contribution
 * ajoute, une colonne de trop est celle qu'elle retire. `product\Unit` tient la base commune, `note\Note` celle d'une
 * structure.
 *
 * Tout s'écrit dans trois bases `dev_essai_*` créées puis supprimées par chaque méthode, auxquelles les deux packages
 * sont rattachés d'un bout à l'autre : aucune faute de l'outil n'atteint une vraie base. Sans transaction, un
 * `CREATE TABLE` la validerait. La commande elle-même ne se joue que sur un module inconnu ; son écriture dans les
 * bases des structures ouvertes par `StructureLib::connectDatabase()` ne se joue pas ici.
 *
 * Lancement : dev/test package=data file=SchemaInstall
 */
class SchemaInstallTest extends \Test {

	private array $packages;

	private string $common;
	private string $structure;
	private string $elsewhere;

	public function setUp(): void {

		$suffix = getmypid();

		$this->common = 'dev_essai_commune_'.$suffix;
		$this->structure = 'dev_essai_structure_'.$suffix;
		$this->elsewhere = 'dev_essai_ailleurs_'.$suffix;

		$this->packages = \Database::getPackages();

		foreach([$this->common, $this->structure, $this->elsewhere] as $base) {
			\Database::addBase($base, 'ouvretaferme');
			$this->exec('DROP DATABASE IF EXISTS `'.$base.'`');
			$this->exec('CREATE DATABASE `'.$base.'`');
		}

		$this->attach('product', $this->common);
		$this->attach('note', $this->structure);

		foreach(['product\Unit', 'product\Category', 'note\Note', 'note\Notebook'] as $module) {
			new \ModuleAdministration($module)->init();
		}

		$this->exec('INSERT INTO `'.$this->common.'`.productUnit (id, singular, plural, short, approximate, type) VALUES (3, \'botte\', \'bottes\', \'b\', 1, \'integer\'), (8, \'litre\', \'litres\', \'l\', 0, \'decimal\')');
		$this->exec('INSERT INTO `'.$this->common.'`.productCategory (id, name, position, createdAt) VALUES (5, \'Fruits\', 1, \'2026-01-02 03:04:05\')');
		$this->exec('INSERT INTO `'.$this->structure.'`.note (id, structure, title, content, pinned, createdAt, createdBy, updatedAt) VALUES (4, 1, \'Semis\', \'texte\', 1, \'2026-01-02 03:04:05\', 1, \'2026-01-02 03:04:05\'), (9, 1, \'Serre\', NULL, 0, \'2026-01-02 03:04:05\', 1, \'2026-01-02 03:04:05\'), (11, 1, \'Eau\', NULL, 0, \'2026-01-02 03:04:05\', 1, \'2026-01-02 03:04:05\')');
		$this->exec('INSERT INTO `'.$this->structure.'`.noteNotebook (id, structure, name, position, createdAt) VALUES (2, 1, \'Plein champ\', 1, \'2026-01-02 03:04:05\')');

		// Le rattachement que `connect` doit poser avant d'écrire
		$this->attach('note', $this->elsewhere);

	}

	public function tearDown(): void {

		\Database::setPackages($this->packages);
		\ModuleModel::resetDatabases();

		foreach([$this->common, $this->structure, $this->elsewhere] as $base) {
			$this->exec('DROP DATABASE IF EXISTS `'.$base.'`');
		}

	}

	public function testNothingToInstall(): void {

		$before = $this->snapshot();

		$this->assertResult(0, 'REUSSI', [], $this->play(), 'des bases au niveau du code');
		$this->assertEquals($before, $this->snapshot(), 'rien n\'a bougé');

	}

	/**
	 * Une colonne ajoutée par la contribution, avec sa valeur par défaut ou NULL sur les lignes en place.
	 */
	public function testAddedColumn(): void {

		$this->exec('ALTER TABLE `'.$this->common.'`.productUnit DROP COLUMN approximate');
		$this->exec('ALTER TABLE `'.$this->structure.'`.note DROP COLUMN content');

		$before = $this->snapshot();
		$lines = [
			$this->common.' : productUnit, à reconstruire, 2 ligne(s) (+ productUnit.approximate)',
			$this->structure.' : note, à reconstruire, 3 ligne(s) (+ note.content)',
		];

		$this->assertResult(2, 'EN ATTENTE', $lines, $this->play(isWrite: FALSE), 'à blanc');
		$this->assertEquals($before, $this->snapshot(), 'la lecture à blanc n\'écrit rien');

		$this->assertResult(0, 'REUSSI', $lines, $this->play(), 'une colonne ajoutée');

		$after = $this->snapshot();

		$this->assertEquals([3, 8], array_column($after['productUnit'], 'id'), 'les deux unités restent');
		$this->assertEquals([0, 0], array_map(intval(...), array_column($after['productUnit'], 'approximate')), 'la colonne reçoit sa valeur par défaut');
		$this->assertEquals([4, 9, 11], array_column($after['note'], 'id'), 'les trois notes restent');
		$this->assertEquals([NULL, NULL, NULL], array_column($after['note'], 'content'), 'la colonne facultative est vide');
		$this->assertEquals($before, $this->without($after, ['approximate', 'content']), 'aucune autre valeur n\'a bougé');
		$this->assertFalse(SchemaLib::hasTable($this->common, 'backup_productUnit'), 'la copie de travail est retirée');

		$this->assertResult(0, 'REUSSI', [], $this->play(), 'un second passage n\'a rien à poser');

	}

	/**
	 * Une valeur d'enum ajoutée par la contribution.
	 */
	public function testAddedEnumValue(): void {

		$this->exec('ALTER TABLE `'.$this->structure.'`.note MODIFY readers ENUM(\'admin\') CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT \'admin\'');

		$before = $this->snapshot();

		$this->assertResult(0, 'REUSSI', [$this->structure.' : note, à reconstruire, 3 ligne(s) (+ note.readers:team)'], $this->play(), 'une valeur d\'enum ajoutée');
		$this->assertEquals('enum(\'admin\',\'team\')', SchemaLib::getColumnType($this->structure, 'note', 'readers'));
		$this->assertEquals($before, $this->snapshot(), 'les lignes n\'ont pas bougé');

	}

	/**
	 * Une colonne retirée par la contribution reste, avec ce qu'elle porte, tant que `remove=` ne l'accepte pas.
	 */
	public function testRemovedColumn(): void {

		foreach([[$this->common, 'productUnit'], [$this->structure, 'note']] as [$base, $table]) {

			$this->exec('ALTER TABLE `'.$base.'`.`'.$table.'` ADD COLUMN ancienne VARCHAR(10) NULL DEFAULT \'gardée\'');

			$before = $this->snapshot();

			$result = $this->play();
			$this->assertResult(0, 'REUSSI', [$base.' : '.$table.'.ancienne est en base et son module ne la déclare plus. Pour la retirer : php framework/lime.php -e dev data/schema remove='.$table.'.ancienne write=1'], $result, $table.' : une colonne retirée');
			$this->assertEquals($before, $this->snapshot(), $table.' : la colonne garde ses valeurs');

			$result = $this->play(remove: [$table.'.ancienne', $table.'.inconnue']);
			$this->assertResult(1, 'ECHEC', NULL, $result, $table.' : une colonne que rien ne porte');
			$this->assertEquals('remove='.$table.'.inconnue ne désigne aucune colonne à perdre. Sans elle : php framework/lime.php -e dev data/schema remove='.$table.'.ancienne write=1', $result['lines'][0]);
			$this->assertResult(1, 'ECHEC', NULL, $this->play(remove: [$table.'.id']), $table.' : une colonne que le module déclare');
			$this->assertEquals($before, $this->snapshot(), $table.' : un retrait refusé n\'écrit rien');

			$this->assertResult(0, 'REUSSI', NULL, $this->play(remove: [$table.'.ancienne']), $table.' : un retrait accepté');
			$this->assertFalse(SchemaLib::hasColumn($base, $table, 'ancienne'), $table.' : la colonne est retirée');
			$this->assertEquals($this->without($before, ['ancienne']), $this->snapshot(), $table.' : toutes les lignes restent');

		}

	}

	public function testNewTable(): void {

		foreach([[$this->common, 'productUnit'], [$this->structure, 'note']] as [$base, $table]) {

			$this->exec('DROP TABLE `'.$base.'`.`'.$table.'`');

			$before = $this->snapshot();

			$this->assertResult(0, 'REUSSI', [$base.' : '.$table.', à créer'], $this->play(), $table.' : une table neuve');

			$expected = [$table => []] + $before;
			ksort($expected);

			$this->assertEquals($expected, $this->snapshot(), $table.' : elle est là, vide, et ses voisines gardent leurs lignes');

		}

	}

	/**
	 * Un renommage se lit comme un retrait et un ajout : reconstruire donnerait une colonne neuve vide.
	 */
	public function testRenamedColumn(): void {

		$this->exec('ALTER TABLE `'.$this->common.'`.productUnit RENAME COLUMN approximate TO environ');
		$result = $this->assertStopped('productUnit.environ', 'une colonne renommée de la base commune');
		$this->assertTrue(str_contains($result['lines'][0], 'mysql -e "ALTER TABLE '.$this->common.'.productUnit RENAME COLUMN environ TO approximate"'), $result['lines'][0]);
		$this->exec('ALTER TABLE `'.$this->common.'`.productUnit RENAME COLUMN environ TO approximate');

		$this->exec('ALTER TABLE `'.$this->structure.'`.note RENAME COLUMN content TO contenu');
		$this->assertStopped('note.contenu', 'une colonne renommée d\'une base de structure');

	}

	/**
	 * `remove=all` : tout ce qui est en trop part, y compris d'une table qui n'a rien d'autre à recevoir.
	 */
	public function testRemoveAll(): void {

		$this->exec('ALTER TABLE `'.$this->common.'`.productUnit RENAME COLUMN approximate TO environ');
		$this->exec('ALTER TABLE `'.$this->structure.'`.noteNotebook ADD COLUMN ancienne INT NULL DEFAULT 7');

		$before = $this->snapshot();

		$this->assertResult(0, 'REUSSI', NULL, $this->play(remove: [SchemaInstallLib::REMOVE_ALL]), 'toute perte acceptée');

		$after = $this->snapshot();

		$this->assertFalse(SchemaLib::hasColumn($this->common, 'productUnit', 'environ') or SchemaLib::hasColumn($this->structure, 'noteNotebook', 'ancienne'), 'les deux colonnes sont retirées');
		$this->assertEquals($this->without($before, ['environ', 'ancienne']), $this->without($after, ['approximate']), 'toutes les lignes restent');

	}

	/**
	 * Un type changé dans une table à reconstruire : MySQL arrondirait 12.75 et couperait l'heure sans rien refuser.
	 */
	public function testANarrowedColumnStops(): void {

		foreach([
			['productUnit', 'approximate', 'DECIMAL(8,2) NOT NULL DEFAULT 0.75', 'decimal(8,2)'],
			['productUnit', 'type', 'VARCHAR(20) NOT NULL', NULL],
			['productCategory', 'position', 'DOUBLE NOT NULL DEFAULT 1.5', 'double'],
		] as [$table, $column, $definition, $type]) {

			$installed = SchemaLib::getColumnType($this->common, $table, $column);

			$this->exec('ALTER TABLE `'.$this->common.'`.`'.$table.'` MODIFY `'.$column.'` '.$definition);
			$before = $this->snapshot();

			$this->assertResult(0, 'REUSSI', [], $this->play(), $table.'.'.$column.' : un type changé ne se voit pas seul');

			$result = $this->play(isForced: TRUE);

			if($type === NULL) {
				$this->assertResult(0, 'REUSSI', NULL, $result, $table.'.'.$column.' : un texte dont MySQL refuserait la valeur');
				$this->assertEquals($installed, SchemaLib::getColumnType($this->common, $table, $column), $table.'.'.$column.' : le type est posé');
				$this->assertEquals($before, $this->snapshot(), $table.'.'.$column.' : les valeurs restent');
				continue;
			}

			$this->assertResult(1, 'ECHEC', NULL, $result, $table.'.'.$column.' : un type rétréci');
			$this->assertEquals($this->common.' : '.$table.'.'.$column.' est en '.$type.' en base, et le type que déclare son module peut en arrondir ou en couper les valeurs. Pour l\'accepter : php framework/lime.php -e dev data/schema remove='.$table.'.'.$column.' write=1', $result['lines'][0]);
			$this->assertEquals($before, $this->snapshot(), $table.'.'.$column.' : rien n\'est écrit');

			$this->assertResult(0, 'REUSSI', NULL, $this->play(isForced: TRUE, remove: [$table.'.'.$column]), $table.'.'.$column.' : la perte acceptée');
			$this->assertEquals($installed, SchemaLib::getColumnType($this->common, $table, $column), $table.'.'.$column.' : le type est posé');

		}

	}

	/**
	 * Chaque paire de types que MySQL recopierait en changeant la valeur, l'heure d'un `DATETIME` vers `DATE` d'abord.
	 */
	public function testEveryLossyTypeStops(): void {

		$this->attach('hr', $this->common);
		new \ModuleAdministration('hr\Presence')->init();
		$this->exec('INSERT INTO `'.$this->common.'`.hrPresence (structure, user, `from`) VALUES (1, 1, \'2026-01-02\')');

		$cases = [
			[\product\Category::model(), 'createdAt', 'DATE', NULL],
			[\hr\Presence::model(), 'to', 'DATETIME', 'datetime'],
			[\hr\Presence::model(), 'to', 'TIME', 'time'],
			[\hr\Presence::model(), 'to', 'VARCHAR(20)', 'varchar(20)'],
			[\product\Category::model(), 'position', 'FLOAT', 'float'],
			[\product\Category::model(), 'position', 'DATE', 'date'],
			[\product\Category::model(), 'position', 'VARCHAR(20)', 'varchar(20)'],
			[\product\Unit::model(), 'type', 'INT', 'int'],
		];

		foreach($cases as [$model, $column, $definition, $type]) {

			$name = $model->getTable().'.'.$column;
			$case = $name.' en '.$definition;

			$this->exec('ALTER TABLE `'.$this->common.'`.`'.$model->getTable().'` DROP COLUMN `'.$column.'`');
			$this->exec('ALTER TABLE `'.$this->common.'`.`'.$model->getTable().'` ADD COLUMN `'.$column.'` '.$definition.' NULL');

			$result = SchemaInstallLib::play([$this->common => ['models' => [$model]] + $this->getBases()[$this->common]], isWrite: FALSE, isForced: TRUE);

			if($type === NULL) {
				$this->assertResult(2, 'EN ATTENTE', NULL, $result, $case.' : un type élargi');
				continue;
			}

			$this->assertResult(1, 'ECHEC', NULL, $result, $case);
			$this->assertTrue(str_starts_with($result['lines'][0], $this->common.' : '.$name.' est en '.$type.' en base, et le type que déclare son module peut en arrondir'), $case.' : '.$result['lines'][0]);

		}

	}

	/**
	 * Toutes les pertes tiennent dans la commande donnée : avec elle seule, tout se pose.
	 */
	public function testTheGivenCommandAcceptsEveryLoss(): void {

		$this->exec('ALTER TABLE `'.$this->common.'`.productUnit DROP COLUMN approximate, ADD COLUMN ancienne INT NULL');
		$this->exec('ALTER TABLE `'.$this->structure.'`.note DROP COLUMN content, ADD COLUMN ancienne INT NULL, MODIFY pinned DECIMAL(3,1) NOT NULL DEFAULT 0');

		$command = 'php framework/lime.php -e dev data/schema package=product remove=productUnit.ancienne,note.ancienne,note.pinned write=1';
		$result = $this->play(bounds: 'package=product');

		$this->assertResult(1, 'ECHEC', NULL, $result, 'trois pertes');
		$this->assertEquals('ECHEC : rien n\'a été écrit, 3 point(s) à régler ci-dessus. Suite : '.$command, $result['end']);
		$this->assertEquals([TRUE, TRUE, TRUE], array_map(fn(string $line) => str_ends_with($line, '. Pour l\'accepter : '.$command), array_slice($result['lines'], 0, 3)), 'chaque arrêt la donne en entier');

		$this->assertResult(0, 'REUSSI', NULL, $this->play(remove: ['productUnit.ancienne', 'note.ancienne', 'note.pinned']), 'la commande donnée');

	}

	/**
	 * Une colonne en trop dans la table à reconstruire arrête avant la première écriture, même quand la base lue la
	 * première n'a rien qui arrête.
	 */
	public function testAnExtraColumnInTheTableStopsEveryBase(): void {

		$this->exec('ALTER TABLE `'.$this->common.'`.productUnit DROP COLUMN approximate');
		$this->exec('ALTER TABLE `'.$this->structure.'`.note DROP COLUMN content, ADD COLUMN ancienne INT NULL DEFAULT 7');

		$this->assertStopped('note.ancienne', 'une colonne en trop dans la table à reconstruire');

	}

	/**
	 * Ailleurs, elle se dit et la colonne neuve se pose : c'est l'état de main entre les deux temps d'une migration.
	 */
	public function testAnExtraColumnElsewhereIsOnlyTold(): void {

		foreach([[$this->common, 'productUnit', 'approximate', 'productCategory'], [$this->structure, 'note', 'content', 'noteNotebook']] as [$base, $table, $column, $neighbour]) {

			$this->exec('ALTER TABLE `'.$base.'`.`'.$table.'` DROP COLUMN `'.$column.'`');
			$this->exec('ALTER TABLE `'.$base.'`.`'.$neighbour.'` ADD COLUMN ancienne INT NULL DEFAULT 7');

			$before = $this->snapshot();
			$count = count($before[$table]);

			$this->assertEquals([7], array_column($before[$neighbour], 'ancienne'), 'décor : la voisine porte sa colonne en trop');

			$this->assertResult(0, 'REUSSI', [
				$base.' : '.$neighbour.'.ancienne est en base et son module ne la déclare plus. Pour la retirer : php framework/lime.php -e dev data/schema remove='.$neighbour.'.ancienne write=1',
				$base.' : '.$table.', à reconstruire, '.$count.' ligne(s) (+ '.$table.'.'.$column.')',
			], $this->play(), $table.' : une colonne en trop dans une autre table');

			$after = $this->snapshot();

			$this->assertTrue(SchemaLib::hasColumn($base, $table, $column), $table.' : la colonne neuve est posée');
			$this->assertEquals($count, count($after[$table]), $table.' : ses lignes restent');
			$this->assertEquals($before, $this->without($after, [$column]), $table.' : la voisine est intacte, colonne en trop comprise');

			$this->exec('ALTER TABLE `'.$base.'`.`'.$neighbour.'` DROP COLUMN ancienne');

		}

	}

	/**
	 * Sans valeur par défaut, une colonne en trop fait échouer chaque insertion de la table : la note le dit.
	 */
	public function testAnExtraRequiredColumnIsToldAsSuch(): void {

		$this->exec('ALTER TABLE `'.$this->common.'`.productCategory ADD COLUMN facultative INT NULL, ADD COLUMN remplie INT NOT NULL DEFAULT 1, ADD COLUMN obligatoire INT NOT NULL');

		$result = $this->play();

		$this->assertResult(0, 'REUSSI', NULL, $result, 'trois colonnes en trop');
		$this->assertEquals(['productCategory.obligatoire'], array_values(array_map(fn(string $line) => explode(' ', $line)[2], array_filter($result['lines'], fn(string $line) => str_contains($line, 'chaque insertion dans productCategory échoue')))), implode("\n", $result['lines']));

	}

	public function testRequiredColumnWithoutDefault(): void {

		$this->exec('ALTER TABLE `'.$this->common.'`.productUnit DROP COLUMN approximate');
		$this->exec('ALTER TABLE `'.$this->structure.'`.note DROP COLUMN title');

		$result = $this->assertStopped('note.title', 'une colonne obligatoire sans valeur par défaut');
		$this->assertTrue(str_ends_with($result['lines'][0], 'puis : php framework/lime.php -e dev dev/module package=note module=Note flags=E'), $result['lines'][0]);

		$this->exec('ALTER TABLE `'.$this->common.'`.productUnit DROP COLUMN singular');
		$result = $this->play();
		$this->assertTrue(array_any($result['lines'], fn(string $line) => str_starts_with($line, $this->common.' : productUnit.singular refuse NULL') and str_ends_with($line, 'puis : php framework/lime.php -e dev dev/module package=product module=Unit flags=EB')), 'dans la base commune, le modèle seul serait refusé : '.implode("\n", $result['lines']));
		$this->exec('ALTER TABLE `'.$this->common.'`.productUnit ADD COLUMN singular VARCHAR(50) NOT NULL DEFAULT \'x\'');

		// La date de création se remplit par le code, jamais par la base
		$this->exec('ALTER TABLE `'.$this->structure.'`.note ADD COLUMN title VARCHAR(100) NOT NULL DEFAULT \'x\', DROP COLUMN createdAt');
		$this->assertStopped('note.createdAt', 'une date que seul le code remplit');

		$this->exec('ALTER TABLE `'.$this->structure.'`.note DROP COLUMN title');
		$this->exec('DELETE FROM `'.$this->structure.'`.note');
		$this->assertResult(0, 'REUSSI', NULL, $this->play(), 'une table vide n\'a aucune ligne à remplir');
		$this->assertTrue(SchemaLib::hasColumn($this->structure, 'note', 'title') and SchemaLib::hasColumn($this->common, 'productUnit', 'approximate'), 'les deux colonnes sont posées');

	}

	/**
	 * Une reconstruction interrompue laisse `backup_<table>`, et la table absente, vide ou remplie selon le moment. Elle
	 * arrête toujours, même quand la table est au niveau du code : vide, elle se remplirait avant qu'on remette ses lignes.
	 */
	public function testABackupTableStops(): void {

		$before = $this->snapshot();
		$restore = 'RENAME TABLE '.$this->structure.'.backup_note TO '.$this->structure.'.note"';

		$this->exec('RENAME TABLE `'.$this->structure.'`.note TO `'.$this->structure.'`.backup_note');
		$this->assertBackup(3, 'note est absente. Pour remettre la copie : mysql -e "'.$restore, 'avant la création');

		$this->exec('CREATE TABLE `'.$this->structure.'`.note LIKE `'.$this->structure.'`.backup_note');
		$this->assertBackup(3, 'note en porte 0. Pour remettre la copie : mysql -e "DROP TABLE '.$this->structure.'.note; '.$restore, 'avant la recopie');

		$this->exec('DROP TABLE '.$this->structure.'.note; RENAME TABLE '.$this->structure.'.backup_note TO '.$this->structure.'.note');
		$this->assertEquals($before, $this->snapshot(), 'la requête donnée remet les lignes');

		$this->exec('CREATE TABLE `'.$this->structure.'`.backup_note LIKE `'.$this->structure.'`.note');
		$this->assertBackup(0, 'note en porte 3. Pour retirer la copie vide : mysql -e "DROP TABLE '.$this->structure.'.backup_note"', 'sur une table vide, remplie depuis');

	}

	/**
	 * Autant de lignes des deux côtés, plus, ou moins : ce ne sont pas forcément les mêmes. Une table que la coupure a
	 * laissée vide s'est remplie depuis, et aucune commande donnée ne retire l'une des deux.
	 */
	public function testNoCommandDropsATableWithRows(): void {

		$this->exec('CREATE TABLE `'.$this->structure.'`.backup_note SELECT * FROM `'.$this->structure.'`.note');
		$this->exec('UPDATE `'.$this->structure.'`.note SET id = id + 20');

		foreach([3, 2, 1] as $rows) {

			$this->assertBackup(3, 'note en porte '.$rows.', sans que leurs contenus aient été comparés. Retirer backup_note perd les lignes d\'avant la coupure que note n\'a pas reçues, retirer note perd ce qui s\'y est écrit depuis. Pour les comparer avant de choisir : mysql -e "SELECT * FROM '.$this->structure.'.backup_note; SELECT * FROM '.$this->structure.'.note"', $rows.' lignes neuves');

			$this->exec('DELETE FROM `'.$this->structure.'`.note ORDER BY id LIMIT 1');

		}

		$this->exec('DELETE FROM `'.$this->structure.'`.backup_note WHERE id > 4');
		$this->exec('INSERT INTO `'.$this->structure.'`.note SELECT * FROM `'.$this->structure.'`.backup_note');
		$this->exec('UPDATE `'.$this->structure.'`.note SET id = 30');
		$this->exec('INSERT INTO `'.$this->structure.'`.note SELECT * FROM `'.$this->structure.'`.backup_note');

		$result = $this->assertStopped('backup_note', 'plus de lignes que la copie');
		$this->assertFalse(str_contains(implode("\n", $result['lines']), 'DROP TABLE'), implode("\n", $result['lines']));

	}

	private function assertBackup(int $rows, string $end, string $case): void {

		$result = $this->assertStopped('backup_note', 'coupée '.$case);
		$this->assertEquals($this->structure.' : backup_note porte '.$rows.' ligne(s) depuis une reconstruction interrompue, et '.$end, $result['lines'][0], $case);

	}

	public function testALateBaseStops(): void {

		$this->exec('ALTER TABLE `'.$this->common.'`.productUnit DROP COLUMN approximate');

		$bases = $this->getBases();
		$bases[$this->structure]['late'] = TRUE;

		$before = $this->snapshot();
		$result = SchemaInstallLib::play($bases, isWrite: TRUE);

		$this->assertResult(1, 'ECHEC', NULL, $result, 'une base en retard de migration');
		$this->assertEquals($this->structure.' : base en retard de migration. Jouer d\'abord : php framework/lime.php -e dev data/upgrade', $result['lines'][0]);
		$this->assertEquals($before, $this->snapshot(), 'rien n\'est écrit');

	}

	/**
	 * Un index changé ne se lit pas : un module nommé se reconstruit quand même.
	 */
	public function testANamedModuleIsRebuilt(): void {

		$index = array_search(['structure'], SchemaLib::getIndexes($this->common, 'productCategory'), TRUE);

		if($this->assertDecorPresent($index !== FALSE, 'un index sur la structure des catégories') === FALSE) {
			return;
		}

		$this->exec('ALTER TABLE `'.$this->common.'`.productCategory DROP INDEX `'.$index.'`');
		$before = $this->snapshot();

		$result = $this->play();
		$this->assertResult(0, 'REUSSI', [], $result, 'un index qui manque ne se voit pas');
		$this->assertEquals('REUSSI : 2 base(s) lue(s), 0 table(s) posée(s), aucune table, colonne ni valeur d\'enum des .m.php ne manque. Les types, les index, la nullabilité, les valeurs par défaut et les valeurs d\'enum retirées ne sont pas comparés. Suite : php framework/lime.php -e dev dev/module package=<package> module=<Module> flags=EB pour un .yml de la base commune changé sans son .m.php, flags=ET pour une table neuve, flags=E puis data/schema pour une base de structure, php framework/lime.php -e dev data/schema package=<package> module=<Module> write=1 pour un module changé sur l\'un de ces points', $result['end'], 'la fin dit ce que la commande n\'a pas lu');
		$this->assertFalse(SchemaLib::hasIndex($this->common, 'productCategory', $index), 'l\'index manque toujours');

		$bases = [$this->common => ['models' => [\product\Category::model()]] + $this->getBases()[$this->common]];

		$this->assertResult(0, 'REUSSI', [$this->common.' : productCategory, à reconstruire, 1 ligne(s)'], SchemaInstallLib::play($bases, isWrite: TRUE, isForced: TRUE), 'le module nommé');
		$this->assertTrue(SchemaLib::hasIndex($this->common, 'productCategory', $index), 'l\'index est posé');
		$this->assertEquals($before, $this->snapshot(), 'les lignes n\'ont pas bougé');

	}

	/**
	 * Une ligne que la nouvelle table refuse, ici une valeur d'enum retirée : l'ancienne table revient.
	 */
	public function testAFailedRebuildKeepsTheRows(): void {

		$this->exec('ALTER TABLE `'.$this->common.'`.productUnit MODIFY type ENUM(\'integer\', \'decimal\', \'vrac\') CHARACTER SET ascii COLLATE ascii_bin NOT NULL');
		$this->exec('UPDATE `'.$this->common.'`.productUnit SET type = \'vrac\' WHERE id = 8');

		$before = $this->snapshot();

		try {
			$this->play(isForced: TRUE);
			$this->assertFail('une ligne refusée par la nouvelle table lève');
		} catch(\Exception $e) {
			$this->assertTrue(str_starts_with($e->getMessage(), $this->common.' : productUnit n\'a pas été posée, '), $e->getMessage());
			$this->assertTrue(str_contains($e->getMessage(), 'Aucune ligne n\'est perdue. Corriger le .yml, puis : php framework/lime.php -e dev dev/module package=product module=Unit flags=EB. Déjà posé : '.$this->common.'.productCategory. Suite : php framework/lime.php -e dev data/schema write=1'), $e->getMessage());
		}

		$this->assertEquals($before, $this->snapshot(), 'l\'ancienne table est revenue avec ses lignes');

	}

	/**
	 * Un enum écrit sans sa liste, sur lequel PHP lève une Error et non une Exception : même message, mêmes lignes.
	 */
	public function testABrokenModuleIsToldLikeARefusedOne(): void {

		$properties = ['name' => ['text8', 'min' => 1, 'max' => NULL, 'cast' => 'string']];

		$this->attach('moduleRebuild', $this->common);

		try {

			\moduleRebuild\LineModel::$declared = $properties;
			new \ModuleAdministration('moduleRebuild\Line')->init();
			$this->exec('INSERT INTO `'.$this->common.'`.moduleRebuildLine (id, name) VALUES (3, \'botte\')');

			\moduleRebuild\LineModel::$declared = $properties + ['state' => ['enum', 'ouvert', 'null' => TRUE, 'cast' => 'string']];

			SchemaInstallLib::play([$this->common => ['models' => [new \moduleRebuild\LineModel()]] + $this->getBases()[$this->common]], isWrite: TRUE);
			$this->assertFail('un enum sans sa liste est accepté');

		} catch(\Exception $e) {
			$this->assertTrue(str_starts_with($e->getMessage(), $this->common.' : moduleRebuildLine n\'a pas été posée, '), $e->getMessage());
			$this->assertTrue(str_ends_with($e->getMessage(), 'Aucune ligne n\'est perdue. Corriger le .yml, puis : php framework/lime.php -e dev dev/module package=moduleRebuild module=Line flags=EB. Déjà posé : rien. Suite : php framework/lime.php -e dev data/schema write=1'), $e->getMessage());
		} finally {
			\moduleRebuild\LineModel::$declared = [];
		}

		$this->assertEquals(1, SchemaLib::countRows($this->common, 'moduleRebuildLine'), 'la ligne reste');

	}

	/**
	 * La seconde table échoue, une copie étant apparue après la lecture : la première, posée, se dit.
	 */
	public function testAFailureTellsWhatIsAlreadyWritten(): void {

		$this->exec('ALTER TABLE `'.$this->common.'`.productUnit DROP COLUMN approximate');
		$this->exec('ALTER TABLE `'.$this->structure.'`.note DROP COLUMN content');

		$bases = $this->getBases();
		$bases[$this->structure]['connect'] = function() {
			$this->attach('note', $this->structure);
			$this->exec('CREATE TABLE `'.$this->structure.'`.backup_note SELECT * FROM `'.$this->structure.'`.note');
		};

		try {
			SchemaInstallLib::play($bases, isWrite: TRUE);
			$this->assertFail('une copie déjà là est écrasée');
		} catch(\Exception $e) {
			$this->assertTrue(str_starts_with($e->getMessage(), $this->structure.' : note n\'a pas été posée, '), $e->getMessage());
			$this->assertTrue(str_contains($e->getMessage(), 'backup_note porte 3 ligne(s) depuis une reconstruction interrompue, et note en porte 3, sans que'), $e->getMessage());
			$this->assertTrue(str_ends_with($e->getMessage(), '. Déjà posé : '.$this->common.'.productUnit. Suite : php framework/lime.php -e dev data/schema write=1'), $e->getMessage());
		}

		$this->assertTrue(SchemaLib::hasColumn($this->common, 'productUnit', 'approximate'), 'la première table est posée');

	}

	/**
	 * Un module nommé que rien ne pose, sa table tue par `HERITAGE` ou aucune base ne le portant, n'est pas un succès.
	 */
	public function testANamedModulePlacedNowhereFails(): void {

		$table = array_key_last(SchemaLib::HERITAGE);

		$this->attach('moduleRebuild', $this->common);

		$model = new class() extends \moduleRebuild\LineModel {
			#[\Override]
			public function getTable(string $suffix = ''): string {
				return array_key_last(SchemaLib::HERITAGE);
			}
		};

		$bases = [$this->common => ['models' => [$model]] + $this->getBases()[$this->common]];

		foreach([FALSE, TRUE] as $isWrite) {

			$result = SchemaInstallLib::play($bases, isWrite: $isWrite, isForced: TRUE, bounds: 'package=x module=Y');
			$this->assertResult(1, 'ECHEC', [$this->common.' : '.$table.' n\'est pas en base, et SchemaLib::HERITAGE la dit jamais créée, elle n\'est pas posée'], $result, 'une table tue');
			$this->assertEquals('ECHEC : aucune table posée pour package=x module=Y, 1 base(s) lue(s)', $result['end']);

		}

		$result = SchemaInstallLib::play([], isWrite: TRUE, isForced: TRUE, bounds: 'package=x module=Y');
		$this->assertResult(1, 'ECHEC', [], $result, 'aucune base');
		$this->assertEquals('ECHEC : aucune table posée pour package=x module=Y, 0 base(s) lue(s), aucune structure n\'a de base qui porte ce module', $result['end']);

		$this->assertResult(0, 'REUSSI', [], SchemaInstallLib::play($bases, isWrite: TRUE), 'sans module nommé, une table tue n\'arrête rien');

	}

	/**
	 * Les modules se rattachent à une base par leur package : un rattachement manqué écrirait dans une autre.
	 */
	public function testAWriteElsewhereIsRefused(): void {

		$this->exec('ALTER TABLE `'.$this->structure.'`.note DROP COLUMN content');

		$bases = $this->getBases();
		$bases[$this->structure]['connect'] = fn() => NULL;

		$before = $this->snapshot();

		try {
			SchemaInstallLib::play($bases, isWrite: TRUE);
			$this->assertFail('une base que rien n\'a rattachée est refusée');
		} catch(\Exception $e) {
			$this->assertTrue(str_contains($e->getMessage(), 'écrirait dans '.$this->elsewhere), $e->getMessage());
		}

		$this->assertEquals($before, $this->snapshot(), 'rien n\'est écrit');

	}

	/**
	 * `HERITAGE` tolère une colonne laissée en base, que la reconstruction de sa table perdrait.
	 */
	public function testAnInheritedColumnStopsTheRebuildOfItsTable(): void {

		$model = \structure\Configuration::model();
		$table = $model->getTable();

		$this->exec('CREATE TABLE `'.$this->common.'`.`'.$table.'` ('.implode(', ', array_map(fn(string $property) => '`'.$property.'` INT NULL', $model->getProperties())).', vatFrequency INT NULL)');

		$bases = [$this->common => ['models' => [$model], 'connect' => fn() => NULL, 'late' => FALSE, 'notes' => []]];

		$this->assertResult(0, 'REUSSI', [], SchemaInstallLib::play($bases, isWrite: FALSE), 'la colonne héritée, seule');

		$this->exec('ALTER TABLE `'.$this->common.'`.`'.$table.'` DROP COLUMN structure');

		$result = SchemaInstallLib::play($bases, isWrite: FALSE);
		$this->assertResult(1, 'ECHEC', NULL, $result, 'la colonne héritée dans une table à reconstruire');
		$this->assertTrue(str_contains(implode("\n", $result['lines']), $table.'.vatFrequency est en base'), implode("\n", $result['lines']));

	}

	/**
	 * Refusé avant toute lecture : une base qui attend sa colonne reste telle quelle.
	 */
	public function testOnlyDev(): void {

		$this->exec('ALTER TABLE `'.$this->common.'`.productUnit DROP COLUMN approximate');
		$before = $this->snapshot();

		foreach([ENV_PROD, ENV_DEMO, ENV_SANDBOX, ENV_YESTERDAY] as $environment) {

			try {
				$this->play(environment: $environment);
				$this->assertFail($environment.' est accepté');
			} catch(\Exception $e) {
				$this->assertEquals('data/schema ne tourne qu\'en dev, jamais en '.$environment, $e->getMessage());
			}

		}

		$this->assertEquals($before, $this->snapshot(), 'rien n\'est écrit');
		$this->assertResult(0, 'REUSSI', NULL, $this->play(environment: ENV_DEV), 'en dev');

	}

	/**
	 * La commande rend le code et finit sur sa dernière ligne : `docker/install.sh` ne lit que le premier.
	 */
	public function testCommand(): void {

		$result = $this->runProgram([PHP_BINARY, LIME_DIRECTORY.'/framework/lime.php', '-e', LIME_ENV, 'data/schema', 'package=note', 'module=Inconnu'], getenv());

		$this->assertEquals([1, "ECHEC : aucun module ne répond à package=note module=Inconnu\n"], [$result['code'], $result['output']]);

	}

	private function getBases(): array {

		return [
			$this->common => [
				'models' => [\product\Unit::model(), \product\Category::model()],
				'connect' => fn() => NULL,
				'late' => FALSE,
				'notes' => []
			],
			$this->structure => [
				'models' => [\note\Note::model(), \note\Notebook::model()],
				'connect' => fn() => $this->attach('note', $this->structure),
				'late' => FALSE,
				'notes' => []
			],
		];

	}

	private function play(bool $isWrite = TRUE, bool $isForced = FALSE, array $remove = [], string $bounds = '', string $environment = LIME_ENV): array {

		$this->attach('note', $this->elsewhere);

		return SchemaInstallLib::play($this->getBases(), $isWrite, $isForced, $remove, $bounds, $environment);

	}

	private function assertStopped(string $name, string $case): array {

		$before = $this->snapshot();
		$result = $this->play();

		$this->assertResult(1, 'ECHEC', NULL, $result, $case);
		$this->assertTrue(array_any($result['lines'], fn(string $line) => str_contains($line, ' : '.$name.' ')), $case.', le nom de la colonne ou de la table : '.implode("\n", $result['lines']));
		$this->assertEquals($before, $this->snapshot(), $case.', rien n\'est écrit');

		return $result;

	}

	private function assertResult(int $code, string $word, ?array $lines, array $result, string $case): void {

		$this->assertEquals($code, $result['code'], $case.' : '.implode("\n", [...$result['lines'], $result['end']]));
		$this->assertTrue(str_starts_with($result['end'], $word.' : '), $case.' : '.$result['end']);

		if($lines !== NULL) {
			$this->assertEquals($lines, $result['lines'], $case);
		}

	}

	/**
	 * Chaque ligne des quatre tables, colonnes comprises, une table absente n'y figurant pas.
	 */
	private function snapshot(): array {

		$rows = [];

		foreach(['note' => $this->structure, 'noteNotebook' => $this->structure, 'productCategory' => $this->common, 'productUnit' => $this->common] as $table => $base) {

			if(SchemaLib::hasTable($base, $table)) {

				$rows[$table] = \structure\Structure::model()->pdo()->select('SELECT * FROM `'.$base.'`.`'.$table.'` ORDER BY id')->fetchAll();

				foreach($rows[$table] as &$row) {
					ksort($row);
				}
				unset($row);

			}

		}

		ksort($rows);

		return $rows;

	}

	private function without(array $snapshot, array $columns): array {
		return array_map(fn(array $rows) => array_map(fn(array $row) => array_diff_key($row, array_flip($columns)), $rows), $snapshot);
	}

	private function attach(string $package, string $base): void {
		\Database::setPackage($package, $base);
		\ModuleModel::resetDatabases();
	}

	private function exec(string $query): void {
		\structure\Structure::model()->pdo()->exec($query);
	}

}
?>
