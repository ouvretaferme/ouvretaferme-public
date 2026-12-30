<?php
namespace main;

/**
 * Chaque action de la file a-t-elle son runner dans la crontab, et chaque runner son consommateur ?
 *
 * Un consommateur déclaré ne suffit pas : `queue/cron/run` ne sert que les actions que sa ligne nomme
 * dans `action=`, et `dev/crontab` régénère la ligne sans ce paramètre, qui se pose donc à la main.
 * Une action oubliée dépose des tâches que personne ne prend, et rien ne fait vieillir une tâche en
 * attente : elle reste là sans une erreur nulle part. Vu à la relecture du lot 3b des notifications,
 * dix types ajoutés et la ligne restée sur le seul `shop-sale`.
 *
 * Dans l'autre sens, une action nommée sans consommateur fait lever `queue/cron/run` avant qu'il ne
 * serve quoi que ce soit : toute la ligne s'arrête, les actions voisines comprises.
 *
 * Remplace le contrôle que portait `NotificationTypeSentinel`, borné au préfixe `notification.` :
 * la file sert aussi d'autres familles depuis le lot 7 des notifications.
 *
 * Lancement : dev/test package=main file=QueueCrontabSentinel
 */
class QueueCrontabSentinelTest extends \Test {

	const ENVIRONMENTS = [ENV_PROD, ENV_DEV];

	// La borne de cronie (MAX_COMMAND), prise sur la ligne entière pour garder de la marge
	const LINE_MAX = 1000;

	/**
	 * Les actions de `framework/queue/test/Queue.t.php`, que son `init()` déclare à la file sans
	 * possibilité de les retirer : une passe `dev/test package='*'` fait tourner tous les tests dans un
	 * seul processus, et la sentinelle les verrait sans ligne de crontab dès qu'elle passe après lui.
	 */
	const TEST_PREFIX = 'queue.test.';

	/**
	 * Les actions qui prennent leurs lignes `queue/cron/run` à elles seules, avec ce qu'une voisine de
	 * ligne en subirait : un état que leur consommateur laisse dans le processus, ou une attente.
	 */
	const ALONE = [
		'api.webhook-delivery' => 'la lecture de la ressource connecte la structure de la clé et le compte de l\'API pour tout le processus (`\ApiRoute::read()`)',
		'proof.read' => 'chaque lecture attend le service de lecture, de quelques secondes à plusieurs minutes, et un tour en sert jusqu\'à cent avant de passer à l\'action suivante (`\queue\QueueLib::BATCH`)',
	];

	/**
	 * Les actions que plusieurs lignes servent en même temps, une ligne valant un processus, avec le nombre
	 * de lignes et sa raison. Toute autre action n'en a qu'une.
	 */
	const LINES = [
		'proof.read' => ['count' => 3, 'reason' => 'trois justificatifs se lisent en même temps, pour qu\'un document long ne fasse pas attendre tous les autres (décidé le 2026-12-23)'],
	];

	public function testEveryActionHasItsCrontabRunner(): void {

		$consumed = array_values(array_filter(
			\queue\QueueLib::getActions(),
			fn(string $action) => str_starts_with($action, self::TEST_PREFIX) === FALSE
		));

		$this->assertTrue($consumed !== [], 'la file déclare au moins une action, sinon le contrôle ne lit rien');

		foreach(self::ENVIRONMENTS as $environment) {

			$run = $this->getRun($environment);

			$missing = array_values(array_diff($consumed, $run));
			$orphan = array_values(array_diff($run, $consumed));

			$this->assertEquals([], $missing, 'crontab '.$environment.' : actions de la file qu\'aucune ligne queue/cron/run ne sert : '.implode(', ', $missing));
			$this->assertEquals([], $orphan, 'crontab '.$environment.' : actions servies par une ligne queue/cron/run sans consommateur : '.implode(', ', $orphan));

		}

	}

	/**
	 * Une ligne de trop lance un processus de plus sur la même famille, que son consommateur ne supporte pas
	 * toujours ; une ligne qui manque en retire un sans que rien ne le dise, les tâches étant servies quand même.
	 */
	public function testEveryActionHasItsNumberOfLines(): void {

		foreach(self::ENVIRONMENTS as $environment) {

			$counts = array_count_values($this->getRun($environment));

			$wrong = [];

			foreach(array_keys($counts + self::LINES) as $action) {

				$count = $counts[$action] ?? 0;
				$expected = self::LINES[$action]['count'] ?? 1;

				if($count !== $expected) {
					$wrong[] = $action.' ('.$count.' au lieu de '.$expected.(isset(self::LINES[$action]) ? ', '.self::LINES[$action]['reason'] : '').')';
				}

			}

			$this->assertEquals([], $wrong, 'crontab '.$environment.' : actions dont le nombre de lignes queue/cron/run n\'est pas celui que déclare LINES, une ligne pour une action qui n\'y est pas. La déclaration fait foi : ajouter ou retirer la ligne, et ne changer LINES que si le nombre de processus a été décidé : '.implode(', ', $wrong));

		}

	}

	/**
	 * Une ligne sert jusqu'à l'heure suivante, ou jusqu'à la panne qui l'arrête : parties à des minutes différentes, une
	 * autre ligne de la même action repart sans attendre l'heure pile.
	 */
	public function testLinesOfAnActionStartApart(): void {

		foreach(self::ENVIRONMENTS as $environment) {

			foreach(array_keys(self::LINES) as $action) {

				$minutes = [];
				$wrong = [];

				foreach($this->getRunLines($environment) as ['time' => $time, 'actions' => $actions]) {

					if(in_array($action, $actions, TRUE) === FALSE) {
						continue;
					}

					if(preg_match('/^(\d+) \* \* \* \*$/', $time, $match) === 1) {
						$minutes[] = (int)$match[1];
					} else {
						$wrong[] = $time;
					}

				}

				$this->assertEquals([], $wrong, 'crontab '.$environment.' : une ligne de '.$action.' part chaque heure, à une minute écrite en clair');
				$this->assertEquals(array_values(array_unique($minutes)), $minutes, 'crontab '.$environment.' : les lignes de '.$action.' partent à des minutes différentes');

			}

		}

	}

	public function testAloneActionsShareNoLine(): void {

		foreach(self::ENVIRONMENTS as $environment) {

			$lists = $this->getRunLists($environment);

			foreach(self::ALONE as $action => $reason) {

				$shared = array_values(array_filter(
					$lists,
					fn(array $actions) => (in_array($action, $actions, TRUE) and count($actions) > 1)
				));

				$this->assertTrue(in_array([$action], $lists, TRUE), 'crontab '.$environment.' : '.$action.' n\'a pas de ligne queue/cron/run à elle seule');
				$this->assertEquals([], $shared, 'crontab '.$environment.' : '.$action.' partage sa ligne queue/cron/run avec d\'autres actions, alors que '.$reason.' ; lui donner une ligne à elle seule');

			}

		}

	}

	/**
	 * Le cron du serveur refuse une ligne trop longue à l'installation, et la ligne des notifications
	 * grossit d'une action à chaque type ajouté : refusée le 04/10/2026 à 1 055 caractères. Une ligne
	 * qui dépasse se coupe en deux lignes `queue/cron/run`, les actions réparties entre elles.
	 */
	public function testEveryLineFitsTheServerCron(): void {

		foreach(self::ENVIRONMENTS as $environment) {

			$file = \Package::getPath('main').'/conf/crontab/'.$environment;

			$long = [];

			foreach(file($file, FILE_IGNORE_NEW_LINES) as $number => $line) {
				if(strlen($line) > self::LINE_MAX) {
					$long[] = 'ligne '.($number + 1).' ('.strlen($line).' caractères)';
				}
			}

			$this->assertEquals([], $long, 'crontab '.$environment.' : lignes de plus de '.self::LINE_MAX.' caractères, que le serveur refuse ; couper la ligne en deux : '.implode(', ', $long));

		}

	}

	/**
	 * Les actions nommées par les lignes `queue/cron/run` d'une crontab, toutes lignes confondues.
	 */
	protected function getRun(string $environment): array {
		return array_merge(...$this->getRunLists($environment));
	}

	/**
	 * Les actions de chaque ligne `queue/cron/run` d'une crontab, une liste par ligne.
	 */
	protected function getRunLists(string $environment): array {
		return array_column($this->getRunLines($environment), 'actions');
	}

	/**
	 * Le moment et les actions de chaque ligne `queue/cron/run` d'une crontab.
	 */
	protected function getRunLines(string $environment): array {

		$runs = [];

		foreach(\data\CrontabLib::getLines(file_get_contents(\Package::getPath('main').'/conf/crontab/'.$environment)) as $line) {

			if(preg_match('/^(\S+ \S+ \S+ \S+ \S+) .*queue\/cron\/run action=(\S+)/', $line, $match) === 1) {
				$runs[] = ['time' => $match[1], 'actions' => explode(',', $match[2])];
			}

		}

		return $runs;

	}

}
?>
