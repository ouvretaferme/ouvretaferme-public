<?php
namespace selling;

/**
 * Le verrou que prennent les tests qui valident pour de bon un décor de vente ou de caisse, deux lancements du même test
 * compris. Ils partagent le compteur de documents de la structure, ses chaines signées et son unique compte SumUp : une
 * vente signée ou numérotée par l'un pendant le cas de l'autre le fait rougir à tort.
 *
 * Il se prend hors de toute transaction : l'attendre en tenant une ligne que l'autre attend les bloquerait tous les deux.
 * C'est lui qui autorise un cas à retirer le décor qu'un lancement tué a laissé, sans borne d'âge : un test qui validerait
 * le même décor sans le prendre pourrait se faire retirer le sien. Le second processus qu'un cas lance ne le prend pas : il
 * attendrait le cas, qui l'attend.
 *
 * `lockDecor()` tient une partie d'un cas. Un test qui écrit dès `setUp()` l'y prend par `takeDecorLock()` et le rend en
 * dernier dans `tearDown()`, dans un `finally` : le lanceur joue `tearDown()` même quand `setUp()` a levé.
 *
 * Un trait hors d'un `.t.php`, à charger par `require_once`, pour les raisons que donne
 * `\structure\StructureConnectionFixture`.
 */
trait DecorLockFixture {

	// Le nom du verrou, et le temps, en secondes, laissé à celui qui le tient
	const DECOR_LOCK = 'selling-market-decor';
	const DECOR_LOCK_WAIT = 300;

	// Sa connexion à lui, que MySQL ferme avec son verrou quand le processus est tué
	private ?\Database $decorLock = NULL;

	protected function takeDecorLock(): void {

		if(Sale::model()->inTransaction()) {
			throw new \Exception('Le verrou '.self::DECOR_LOCK.' se prend hors de toute transaction');
		}

		$database = new \Database('selling');

		// GET_LOCK() rend 1 quand le verrou est pris, 0 quand le délai passe, NULL sur une erreur
		$locked = $database->selectUnique('SELECT GET_LOCK("'.self::DECOR_LOCK.'", '.self::DECOR_LOCK_WAIT.')');

		if((int)$locked !== 1) {
			throw new \Exception('Le verrou '.self::DECOR_LOCK.' n\'est pas pris en '.self::DECOR_LOCK_WAIT.' secondes, GET_LOCK() a rendu '.var_export($locked, TRUE));
		}

		$this->decorLock = $database;

	}

	/** Sans effet quand le verrou n'est pas pris, ce qu'est un `setUp()` arrêté avant lui. */
	protected function releaseDecorLock(): void {

		$this->decorLock?->selectUnique('SELECT RELEASE_LOCK("'.self::DECOR_LOCK.'")');
		$this->decorLock = NULL;

	}

	protected function lockDecor(\Closure $run): void {

		$this->takeDecorLock();

		try {
			$run();
		} finally {
			$this->releaseDecorLock();
		}

	}

}
?>
