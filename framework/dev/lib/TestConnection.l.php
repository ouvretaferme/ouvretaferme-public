<?php
namespace dev;

/**
 * Ferme la connexion qu'un test tué laisse derrière lui.
 *
 * MySQL ne voit la mort d'un client qu'à la fin de l'instruction en cours. Un test tué pendant qu'il attend
 * une ligne garde donc celles qu'il a prises jusqu'au bout de cette attente, cinq minutes sous
 * `ModuleModel::openTestTransaction()`, et un test tué pendant un calcul les garde jusqu'à la fin du calcul :
 * tous ceux qui partagent son décor s'arrêtent avec lui.
 *
 * Chaque connexion de test porte un verrou nommé d'après son processus. Il disparait avec elle, donc un nom
 * désigne toujours une connexion ouverte, jamais une autre qui en aurait repris le numéro.
 */
class TestConnectionLib {

	const PREFIX = 'otf-test-';

	/** La variable d'environnement qui donne son propre espace à un test, dont les voisins ne ferment alors rien. */
	const SPACE = 'OTF_TEST_SPACE';

	/** Le code d'erreur d'un processus qui n'existe pas (ESRCH) ; un processus d'un autre compte en rend un autre. */
	private const NO_PROCESS = 3;

	public static function getName(int $pid): string {
		return self::getPrefix().$pid;
	}

	/**
	 * Un numéro de processus ne vaut que dans la machine, ou le conteneur, où il a été donné : le test d'un autre
	 * conteneur sur la même base passerait ici pour mort.
	 */
	private static function getPrefix(): string {

		$space = is_link('/proc/self/ns/pid') ? readlink('/proc/self/ns/pid') : '';

		return self::PREFIX.substr(md5(gethostname().$space.getenv(self::SPACE)), 0, 8).'-';

	}

	/**
	 * Un compte sans droit sur `performance_schema` ne voit aucune connexion et n'en ferme aucune : les lignes d'un
	 * test tué se rendent alors à la fin de son instruction. Un test qui n'emploie pas la base se joue aussi sans elle.
	 *
	 * @return array<int, int> Les connexions fermées, par processus mort
	 */
	public static function closeOrphans(): array {

		$prefix = self::getPrefix();

		try {

			// À part de celle des modèles : ouverte avant une longue attente, elle servirait ensuite aux tests, coupée si MySQL redémarre
			$pdo = new \Database('queue');
			$connections = $pdo->select('
				SELECT OBJECT_NAME AS name, PROCESSLIST_ID AS id
				FROM performance_schema.metadata_locks
				JOIN performance_schema.threads ON THREAD_ID = OWNER_THREAD_ID
				WHERE OBJECT_TYPE = "USER LEVEL LOCK" AND LOCK_STATUS = "GRANTED" AND OBJECT_NAME LIKE "'.$prefix.'%"
			')->fetchAll();

		} catch(\ConnectionDatabaseException|\LostServerException|\PDOException) {
			return [];
		}

		$closed = [];

		foreach($connections as ['name' => $name, 'id' => $id]) {

			$pid = (int)substr($name, strlen($prefix));

			if(self::isDead($pid) === FALSE) {
				continue;
			}

			// Deux tests qui démarrent ensemble trouvent la même connexion : le second la trouve déjà fermée
			try {
				$pdo->exec('KILL '.(int)$id);
				$closed[$pid] = (int)$id;
			} catch(\QueryDatabaseException) {
			}

		}

		return $closed;

	}

	private static function isDead(int $pid): bool {
		return (posix_kill($pid, 0) === FALSE and posix_get_last_error() === self::NO_PROCESS);
	}

}
