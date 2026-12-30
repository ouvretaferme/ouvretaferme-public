<?php
namespace main;

/**
 * L'installation qui ne contient que la structure d'une archive de portabilité (`\portability\RequestLib::build()`),
 * que pose `docker/install.sh --archive`.
 *
 * L'archive garde les identifiants de la production : chargée à côté de la démonstration, ses comptes et sa structure
 * peuvent heurter ceux du dump. L'installation charge donc le dump, en retire la démonstration et ne garde que ce que
 * l'archive ne contient pas et dont elle cite les identifiants, les référentiels. Elle charge ensuite l'archive, puis
 * tire un mot de passe pour l'administrateur de la structure, que l'archive livre sans adresse ni mot de passe.
 */
class LocalArchiveLib {

	// Le registre des migrations jouées : sans lui, data/upgrade rejouerait tout migration/ sur les référentiels.
	const PACKAGES_KEPT = ['migration'];

	/**
	 * Retire du dump la démonstration : chaque base de structure, et dans la base commune les lignes que l'export
	 * n'y range pas comme référentiel (`\portability\ExportLib::getManifest()`). Un module commun emporté garde ses
	 * lignes sans structure, partagées par toutes. Refuse une base qui n'est pas le dump seul (`checkDump()`).
	 *
	 * @return string[] Les tables de la base commune qu'aucun module ne décrit, laissées telles quelles
	 */
	public static function empty(): array {

		self::checkDump(\structure\Structure::model()
			->select('id')
			->getColumn('id'));

		$manifest = \portability\ExportLib::getManifest();

		// Par base, puis par table, chaque table nommée avec la base que son module donne : la connexion n'en choisit aucune.
		$tables = [];

		foreach(\portability\ExportLib::getModules() as $module => $m) {

			if(\portability\ExportLib::isStructureModule($m)) {
				continue;
			}

			if(
				array_key_exists($module, $manifest[\portability\ExportLib::RANK_REFERENCE]) or
				in_array($m->getPackage(), self::PACKAGES_KEPT, TRUE)
			) {
				$tables[$m->getDatabase()][$m->getTable()] = NULL;
			} else if(
				array_key_exists($module, $manifest[\portability\ExportLib::RANK_COMMON]) and
				$m->hasProperty('structure')
			) {
				$tables[$m->getDatabase()][$m->getTable()] = 'DELETE FROM %s WHERE structure IS NOT NULL';
			} else {
				$tables[$m->getDatabase()][$m->getTable()] = 'TRUNCATE TABLE %s';
			}

		}

		$pdo = \structure\Structure::model()->pdo();

		$prefix = substr(\structure\StructureSetting::getDatabaseName(new \structure\Structure(['id' => 0])), 0, -1);
		$bases = $pdo
			->select('SHOW DATABASES LIKE '.$pdo->quote(str_replace('_', '\_', $prefix).'%'))
			->fetchAll(\PDO::FETCH_COLUMN);

		\data\CleanTestStructureLib::dropDatabases($bases);

		$unknown = [];

		// Table par table en SQL, hors des Lib : vider une base entière n'est le geste d'aucun module, et les règles
		// qu'un Lib tient sur une ligne (journal, compteurs, synchronisation) n'ont rien à garder sur une base vidée.
		foreach($tables as $database => $tablesDatabase) {

			foreach($pdo->select('SHOW TABLES FROM '.$pdo->api->field($database))->fetchAll(\PDO::FETCH_COLUMN) as $table) {

				if(array_key_exists($table, $tablesDatabase) === FALSE) {
					$unknown[] = $database.'.'.$table;
				} else if($tablesDatabase[$table] !== NULL) {
					$pdo->exec(sprintf($tablesDatabase[$table], $pdo->api->field($database).'.'.$pdo->api->field($table)));
				}

			}

		}

		return $unknown;

	}

	/**
	 * Refuse une base qui n'est pas le dump public tel que docker/install.sh vient de le charger : la démonstration et
	 * les structures du décor des tests, rien d'autre. La présence de la démonstration seule ne prouve pas que la base
	 * ne contient que le dump : une dev qui a travaillé dessus, ou une copie de production qui aurait gagné un
	 * identifiant 1, la portent aussi, et `empty()` y supprimerait toutes les bases de structure.
	 *
	 * Les structures du dump se lisent dans `StructureSetting::FIXTURE_STRUCTURES`, le décor des tests que le dump
	 * contient avec la démonstration : une liste relevée dans la base au chargement se relèverait aussi dans une base
	 * travaillée. Une structure du décor absente de la base passe : un dump plus ancien que le code n'a pas reçu les
	 * dernières.
	 *
	 * @param int[] $structureIds Les identifiants de toutes les structures de la base
	 */
	public static function checkDump(array $structureIds): void {

		if(in_array(\structure\Structure::DEMO, $structureIds) === FALSE) {
			throw new \Exception('La base ne contient pas la démonstration du dump : main/localArchive ne vide que la base que docker/install.sh vient de charger.');
		}

		$outside = array_diff($structureIds, [\structure\Structure::DEMO], \structure\StructureSetting::FIXTURE_STRUCTURES);

		if($outside !== []) {
			throw new \Exception('La base contient '.count($outside).' structure(s) que le dump ne pose pas, dont '.implode(', ', array_slice($outside, 0, 5)).' : main/localArchive ne vide que la base que docker/install.sh vient de charger.');
		}

	}

	/**
	 * La structure de l'archive, seule dans la base une fois l'archive chargée. Lève sur une base qui en contient
	 * aucune ou plusieurs.
	 */
	public static function getStructure(): \structure\Structure {

		$cStructure = \structure\Structure::model()
			->select('id')
			->getCollection();

		if($cStructure->count() !== 1) {
			throw new \Exception('La base contient '.$cStructure->count().' structures, et non la seule structure d\'une archive chargée par docker/install.sh --archive.');
		}

		return $cStructure->first();

	}

	/**
	 * L'administrateur de la structure, le premier à l'avoir rejointe : l'archive ne dit pas qui l'a créée.
	 */
	public static function getUser(\structure\Structure $eStructure): \user\User {

		$cMember = \structure\MemberLib::getAdminsByStructure($eStructure, ['email', 'firstName', 'lastName']);

		if($cMember->empty()) {
			throw new \Exception('La structure de l\'archive n\'a aucun administrateur actif.');
		}

		return $cMember->first()['user'];

	}

	/**
	 * L'adresse que reçoit un compte que l'archive livre sans adresse, et qui lui sert d'identifiant.
	 */
	public static function getInventedEmail(\user\User $eUser): string {

		return $eUser['id'].'@'.\Lime::getDomain();

	}

	public static function getAuth(\user\User $eUser): \user\UserAuth {

		return \user\UserAuth::model()
			->select('id', 'login')
			->whereType(\user\UserAuth::BASIC)
			->whereUser($eUser)
			->get();

	}

	/**
	 * Tire un mot de passe et le rend en clair. Un compte sans adresse, comme l'archive les livre, reçoit une adresse
	 * inventée (`getInventedEmail()`), qui lui sert d'identifiant.
	 */
	public static function draw(\user\User $eUser): string {

		$eUserAuth = self::getAuth($eUser);

		if($eUserAuth->notEmpty()) {
			$eUserAuth['user'] = $eUser;
			return LocalLoginLib::draw($eUserAuth);
		}

		if($eUser['email'] === NULL) {
			$eUser['email'] = self::getInventedEmail($eUser);
		}

		$eUser['auth'] = new \user\UserAuth([
			'user' => $eUser,
			'type' => \user\UserAuth::BASIC,
			'login' => $eUser['email'],
		]);

		$password = bin2hex(random_bytes(8));

		$fw = new \FailWatch();

		\user\SignUpLib::matchBasicPassword('reset', $eUser, ['password' => $password]);

		$fw->validate();

		\user\SignUpLib::updatePassword($eUser);

		$fw->validate();

		return $password;

	}

}
?>
