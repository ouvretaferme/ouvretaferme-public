<?php
namespace structure;

/**
 * Le déclencheur MySQL qu'un test pose sur une table de la base partagée, pour jouer un échec que la base seule sait rendre.
 *
 * Poser ou retirer un déclencheur attend que plus aucune transaction ne tienne la table, un an avec les réglages de MySQL.
 * Pendant cette attente, les écritures sur la table se rangent derrière l'instruction, et les lectures aussi dès qu'il ne
 * reste que des lectures à attendre, celles des autres tests et du site de dev comprises. Si la transaction attendue attend
 * elle-même une ligne d'une session ainsi rangée, MySQL n'y voit pas d'interblocage : tout reste arrêté jusqu'au bout de
 * cette attente de ligne, cinq minutes dans un test. L'instruction rend donc la file au bout de `$triggerWait` secondes par
 * verrou, laisse passer les autres, et se représente.
 *
 * Une instruction refusée valide quand même la transaction de sa connexion : un déclencheur se pose et se retire hors de
 * toute transaction. Celui qui ne se retire pas reste sur la table jusqu'au lancement suivant, qui commence par le
 * retirer : son corps ne vise que ce que le test écrit, pour ne rien refuser aux autres d'ici là.
 *
 * Un trait hors d'un `.t.php`, à charger par `require_once`, pour les raisons que donne `StructureConnectionFixture`.
 */
trait TriggerFixture {

	/**
	 * Le temps, en secondes, laissé à chacun des deux verrous que l'instruction prend sur la table, et le nombre d'essais :
	 * deux minutes avec les pauses quand un seul se fait attendre.
	 */
	protected int $triggerWait = 5;
	protected int $triggerTries = 20;

	/**
	 * Un déclencheur qui joue `$body` avant chaque `$event` (INSERT, UPDATE ou DELETE) sur la table de `$model`. Il prend la
	 * place de celui du même nom, quelle que soit la table de la même base qui le portait.
	 */
	protected function createTrigger(\ModuleModel $model, string $trigger, string $event, string $body): void {

		$this->dropTrigger($model, $trigger);

		$table = $model->getDatabase().'.'.$model->getTable();

		$this->execOnTable($model->pdo(), 'le déclencheur '.$trigger.' ne se pose pas sur '.$table, 'CREATE TRIGGER '.$this->getTriggerName($model, $trigger).' BEFORE '.$event.' ON '.$model->field($model->getDatabase()).'.'.$model->field($model->getTable()).' FOR EACH ROW '.$body);

	}

	/** Retire le déclencheur de la base de `$model`, sans effet s'il n'y est pas. */
	protected function dropTrigger(\ModuleModel $model, string $trigger): void {

		$pdo = $model->pdo();

		// Lu sur la connexion : après un rollBack() sous la transaction d'un test, la pile du modèle la dit fermée
		if($pdo->inTransaction()) {
			throw new \Exception('Le déclencheur '.$trigger.' ne se pose ni ne se retire sous une transaction, que l\'instruction validerait : la fermer d\'abord');
		}

		$table = $pdo->selectUnique('SELECT EVENT_OBJECT_TABLE FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '.$pdo->quote($model->getDatabase()).' AND TRIGGER_NAME = '.$pdo->quote($trigger));

		if($table !== NULL) {
			$this->execOnTable($pdo, 'le déclencheur '.$trigger.' ne se retire pas de '.$model->getDatabase().'.'.$table, 'DROP TRIGGER IF EXISTS '.$this->getTriggerName($model, $trigger));
		}

	}

	private function getTriggerName(\ModuleModel $model, string $trigger): string {
		return $model->field($model->getDatabase()).'.'.$model->field($trigger);
	}

	private function execOnTable(\Database $pdo, string $failure, string $statement): void {

		$wait = (int)$pdo->selectUnique('SELECT @@SESSION.lock_wait_timeout');

		$pdo->exec('SET SESSION lock_wait_timeout = '.$this->triggerWait);

		try {

			for($try = 1; ; $try++) {

				try {
					$pdo->exec($statement);
					return;
				} catch(\QueryDatabaseException $e) {

					// 1205 : le délai est passé. Toute autre erreur reviendrait à chaque essai
					if($e->getCode() !== 1205) {
						throw $e;
					}

					if($try === $this->triggerTries) {
						throw new \Exception('Après '.$try.' essais de '.$this->triggerWait.' s par verrou, '.$failure.', qu\'une autre connexion tient : '.$e->getMessage(), previous: $e);
					}

				}

				sleep(1);

			}

		} finally {
			$pdo->exec('SET SESSION lock_wait_timeout = '.$wait);
		}

	}

}
?>
