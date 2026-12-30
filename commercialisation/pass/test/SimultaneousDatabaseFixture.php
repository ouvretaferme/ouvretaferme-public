<?php
namespace pass;

/**
 * Deux personnes au même instant sur le même abonnement, chacune sur sa connexion MySQL. `play()` joue le geste de la
 * première et, juste avant la requête que `$match` reconnait, celui de la seconde en entier, validé : ce que voit un
 * geste qui attend un verrou, son instantané fixé par ce qu'il a lu avant, les lignes validées pendant l'attente lues
 * sous le verrou une fois rendu. Rien n'attend pour de bon, et l'ordre est le même à chaque passage.
 *
 * La seconde personne est jouée dans le même processus, comme `RoleCacheTest::asOther()` : ses connexions, sans la
 * transaction de la première ni ses rappels. Elle ne lit que ce qui est validé, donc le décor l'est aussi, et le test le
 * retire. Un verrou que la première tient déjà ne la fait attendre que `LOCK_WAIT` secondes, puis son geste lève : le cas
 * échoue, sauf celui qui l'attend.
 *
 * Elle a aussi ses modèles (`replaceModels()`) : la première est arrêtée au milieu d'une requête, dont le modèle garde les
 * délégués et les propriétés calculées pour les lignes à venir. Une requête de la seconde sur ce modèle les remplacerait.
 *
 * Le reste du processus leur est commun : les caches statiques des Lib, l'horloge et la personne connectée. Un cache que
 * la seconde vide l'est aussi pour la première, alors que deux processus auraient chacun le leur : un cas qui dépend d'un
 * cache périmé ne se prouve pas ici.
 */
class SimultaneousDatabaseFixture extends \Database {

	const int LOCK_WAIT = 3;

	private ?\Closure $match = NULL;
	private ?\Closure $other = NULL;

	/**
	 * Rend ce que rend `$gesture`. Lève quand aucune requête n'a répondu à `$match` : `$other` n'a pas été joué, et le cas
	 * n'aurait rien éprouvé, même quand le geste s'est refusé.
	 */
	public static function play(\Closure $gesture, \Closure $match, \Closure $other): mixed {

		$initial = Pass::model()->pdo();

		$property = new \ReflectionProperty(\ModuleModel::class, 'db');
		$connections = $property->getValue();

		$database = new self('pass');
		$database->match = $match;
		$database->other = $other;

		$property->setValue(NULL, [array_search($initial, $connections, TRUE) => $database] + $connections);

		try {
			return $gesture();
		} finally {

			// Un geste qui a levé peut avoir laissé sa transaction ouverte, que la connexion d'avant ne porterait pas
			\ModuleModel::rollBackEverything();

			$property->setValue(NULL, $connections);

			if($database->other !== NULL) {
				throw new \Exception('L\'autre geste n\'a pas été joué, aucune requête ne répond à celle attendue');
			}

		}

	}

	#[\Override]
	public function exec($statement, bool $hasRows = FALSE): int {

		$this->playOther($statement);

		return parent::exec($statement, $hasRows);

	}

	#[\Override]
	public function select($statement, ...$options) {

		$this->playOther($statement);

		return parent::select($statement, ...$options);

	}

	private function playOther(string $statement): void {

		if($this->other === NULL or ($this->match)($statement) === FALSE) {
			return;
		}

		// Une seule fois
		$other = $this->other;
		$this->other = NULL;

		self::asOther($other);

	}

	private static function asOther(\Closure $other): void {

		$initial = [];

		foreach(['db', 'dbTransactionStack', 'dbTransactionBase', 'dbTransactionTest', 'dbCommitCallbacks'] as $name) {
			$property = new \ReflectionProperty(\ModuleModel::class, $name);
			$initial[$name] = $property->getValue();
			$property->setValue(NULL, []);
		}

		$models = self::replaceModels();

		try {

			Pass::model()->pdo()->exec('SET SESSION innodb_lock_wait_timeout = '.self::LOCK_WAIT);

			$other();

		} finally {

			\ModuleModel::rollBackEverything();

			foreach($initial as $name => $value) {
				new \ReflectionProperty(\ModuleModel::class, $name)->setValue(NULL, $value);
			}

			self::replaceModels($models);

		}

	}

	/**
	 * Remplace par `$models` le modèle que chaque module partage dans le processus (`Xxx::model()`). Celui qui n'y est pas se
	 * recrée à son prochain appel. Les modèles remplacés gardent leur requête en cours, que `resetModels()` de
	 * `\structure\PageReplayFixture` viderait.
	 *
	 * @return array Les modèles remplacés, par classe qui les porte
	 */
	private static function replaceModels(array $models = []): array {

		$replaced = [];

		foreach(get_declared_classes() as $class) {

			// Portée par la classe générée du module (`XxxElement`), privée, donc absente de `Xxx`
			if(is_subclass_of($class, \Element::class) === FALSE or property_exists($class, 'model') === FALSE) {
				continue;
			}

			$property = new \ReflectionProperty($class, 'model');

			if($property->isStatic() === FALSE) {
				continue;
			}

			$replaced[$class] = $property->getValue();
			$property->setValue(NULL, $models[$class] ?? NULL);

		}

		return $replaced;

	}

}
?>
