<?php
namespace dev;

/**
 * Le tri d'une lecture bornée départage ses lignes égales par l'identifiant (`ModuleModel::buildSortTie()`).
 *
 * MySQL ne garde aucun ordre entre des lignes égales d'un LIMIT à l'autre : une liste triée par date, lue page par page,
 * montrait une facture sur deux pages et une autre sur aucune.
 *
 * Les tâches du décor portent toutes la même échéance. L'ordre attendu est donc celui de leurs identifiants, croissant ou
 * décroissant comme le tri : un ordre que MySQL rendrait par chance dans un sens ne tient pas dans l'autre.
 *
 * Les lectures laissées telles quelles se jugent à la requête envoyée, que MySQL exécute.
 * L'union de tables découpées, laissée telle quelle elle aussi, n'est pas jouée : aucun module n'en découpe.
 *
 * Lancement : dev/test package=dev file=SortTie
 */
class SortTieTest extends TransactionTest {

	/** Un entier nu : `reference` ne porte aucune clé étrangère. */
	const REFERENCE = 999999983;

	const ACTION = 'dev.test.sortTie';

	const ROWS = 230;

	const PAGE = 50;

	/** Les identifiants du décor, croissants. */
	private array $ids = [];

	public function setUp(): void {

		parent::setUp();

		$cTask = new \Collection();

		for($element = 1; $element <= self::ROWS; $element++) {
			$cTask[] = new \queue\Task([
				'reference' => self::REFERENCE,
				'action' => self::ACTION,
				'element' => $element,
				'payload' => [],
				'status' => \queue\Task::PENDING,
				'tries' => 0,
				'runAt' => '2026-01-01 00:00:00'
			]);
		}

		// Sans build() : le décor pose des valeurs déjà valides, et TaskLib::upsert() ne prend qu'une tâche à la fois
		\queue\Task::model()->insert($cTask);

		$this->ids = \queue\Task::model()
			->select('id')
			->whereAction(self::ACTION)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getIds();

		$this->assertDecorPresent(count($this->ids) === self::ROWS, self::ROWS.' tâches de même échéance');

	}

	protected function getTransactionModel(): \ModuleModel {
		return \queue\Task::model();
	}

	private function tasks(): \queue\TaskModel {

		return \queue\Task::model()
			->select('id')
			->where('m1.action', self::ACTION);

	}

	/** Les identifiants des pages d'une liste, à la suite, la page d'après la dernière comprise. */
	private function readPages(\Closure $tasks): array {

		$ids = [];

		for($page = 0; $page <= ceil(self::ROWS / self::PAGE); $page++) {
			array_push($ids, ...$tasks()->getCollection($page * self::PAGE, self::PAGE)->getIds());
		}

		return $ids;

	}

	/** Le tri de la requête envoyée par `$read`, borne et verrou compris. */
	private function captureSort(\Closure $read): string {

		$queries = \Database::capture($read);

		$this->assertEquals(1, count($queries), 'témoin : une requête envoyée');

		return strstr($queries[0], 'ORDER BY');

	}

	public function testPagesHoldEachRowOnce(): void {

		$ids = $this->readPages(fn() => $this->tasks()->sort(['runAt' => SORT_ASC]));
		$this->assertEquals($this->ids, $ids, 'croissant : chaque tâche une fois, par identifiant croissant');

		$ids = $this->readPages(fn() => $this->tasks()->sort(['runAt' => SORT_DESC]));
		$this->assertEquals(array_reverse($this->ids), $ids, 'décroissant : chaque tâche une fois, par identifiant décroissant');

		$ids = $this->readPages(fn() => $this->tasks()->sort('runAt'));
		$this->assertEquals($this->ids, $ids, 'un tri donné par un nom, sans sens');

		$ids = $this->readPages(fn() => $this->tasks()->sort(['runAt' => SORT_DESC, 'tries' => SORT_ASC]));
		$this->assertEquals($this->ids, $ids, 'deux critères : le sens du dernier');

	}

	public function testPagesOfASortWrittenInSql(): void {

		$ids = $this->readPages(fn() => $this->tasks()->sort(new \Sql('tries = 0, runAt DESC')));
		$this->assertEquals(array_reverse($this->ids), $ids, 'décroissant');

		$ids = $this->readPages(fn() => $this->tasks()->sort(new \Sql("\n\trunAt DESC,\n\ttries DESC\n\t")));
		$this->assertEquals(array_reverse($this->ids), $ids, 'décroissant, écrit sur plusieurs lignes');

		$ids = $this->readPages(fn() => $this->tasks()->sort(new \Sql('runAt DESC, IF(tries = 0, 1, 2)')));
		$this->assertEquals($this->ids, $ids, 'croissant, le dernier critère sans sens');

	}

	/** Un `id` seul serait ambigu : les deux tables en portent un. */
	public function testPagesOfAJoin(): void {

		$tasks = fn() => $this->tasks()->join(new \queue\TaskModel(), 'm2.id = m1.id');

		$ids = $this->readPages(fn() => $tasks()->sort(['m2.runAt' => SORT_ASC]));
		$this->assertEquals($this->ids, $ids, 'croissant');

		$ids = $this->readPages(fn() => $tasks()->sort(['m2.runAt' => SORT_DESC]));
		$this->assertEquals(array_reverse($this->ids), $ids, 'décroissant');

		$sort = $this->captureSort(fn() => $tasks()->sort(['m2.id' => SORT_DESC])->getCollection(0, self::PAGE));
		$this->assertEquals('ORDER BY `m2`.`id` DESC, `m1`.`id` DESC LIMIT 50', $sort, 'l\'identifiant de la table jointe ne départage pas la table principale');

		$sort = $this->captureSort(fn() => $tasks()->sort(['m1_id' => SORT_DESC])->getCollection(0, self::PAGE));
		$this->assertEquals('ORDER BY `m1_id` DESC LIMIT 50', $sort, 'l\'identifiant de la table principale, par son alias de sélection');

	}

	/** Une requête citée numérote ses tables sur son propre préfixe : `m1` y nommerait la requête du dessus. */
	public function testCitedQueryKeepsItsAlias(): void {

		$sql = (string)new \queue\TaskModel()
			->select('id')
			->sort(['runAt' => SORT_DESC])
			->getSql('s', 0, self::PAGE);

		$this->assertEquals('ORDER BY `runAt` DESC, `s1`.`id` DESC LIMIT 50)', strstr($sql, 'ORDER BY'));

	}

	/** L'appelant a déjà départagé, où et dans le sens qu'il a choisis : son tri part tel qu'il l'a écrit. */
	public function testSortAlreadyOnTheIdentifier(): void {

		foreach([
			[['runAt' => SORT_ASC, 'id' => SORT_DESC], 'ORDER BY `runAt` ASC, `id` DESC LIMIT 50'],
			[['id' => SORT_DESC, 'runAt' => SORT_ASC], 'ORDER BY `id` DESC, `runAt` ASC LIMIT 50'],
			[['m1.id' => SORT_ASC], 'ORDER BY `m1`.`id` ASC LIMIT 50'],
			['id', 'ORDER BY `id` LIMIT 50'],
			[new \Sql('tries = 0, m1.id DESC'), 'ORDER BY tries = 0, m1.id DESC LIMIT 50'],
			[new \Sql('runAt,id'), 'ORDER BY runAt,id LIMIT 50'],
		] as [$sort, $expected]) {
			$this->assertEquals($expected, $this->captureSort(fn() => $this->tasks()->sort($sort)->getCollection(0, self::PAGE)));
		}

		$sort = $this->captureSort(fn() => $this->tasks()->sort(new \Sql('FIELD(m1.id, 0) DESC'))->getCollection(0, self::PAGE));
		$this->assertEquals('ORDER BY FIELD(m1.id, 0) DESC, `m1`.`id` DESC LIMIT 50', $sort, 'un identifiant pris dans un calcul ne départage pas');

	}

	/** MySQL refuse un tri hors du groupe ou de la sélection d'un DISTINCT : la lecture lèverait. */
	public function testGroupAndDistinctAreReadAsWritten(): void {

		$tries = NULL;

		$sort = $this->captureSort(function() use(&$tries) {
			$tries = \queue\Task::model()
				->select('tries')
				->whereAction(self::ACTION)
				->group('tries')
				->sort(['tries' => SORT_ASC])
				->getCollection(0, self::PAGE)
				->getColumn('tries');
		});

		$this->assertEquals('ORDER BY `tries` ASC LIMIT 50', $sort, 'groupe');
		$this->assertEquals([0], $tries, 'groupe : la seule valeur du décor');

		$sort = $this->captureSort(function() use(&$tries) {
			$tries = \queue\Task::model()
				->select(['value' => new \Sql('DISTINCT tries', 'int')])
				->whereAction(self::ACTION)
				->sort(['tries' => SORT_ASC])
				->getCollection(0, self::PAGE)
				->getColumn('value');
		});

		$this->assertEquals('ORDER BY `tries` ASC LIMIT 50', $sort, 'DISTINCT');
		$this->assertEquals([0], $tries, 'DISTINCT : la seule valeur du décor');

	}

	/** MySQL rend une ligne et laisse le tri d'un agrégat sans groupe : le départage ne l'empêche pas de se lire. */
	public function testAggregateIsStillRead(): void {

		$cTask = \queue\Task::model()
			->select(['count' => new \Sql('COUNT(*)', 'int')])
			->whereAction(self::ACTION)
			->sort(new \Sql('count DESC'))
			->getCollection(0, self::PAGE);

		$this->assertEquals([self::ROWS], $cTask->getColumn('count'));

	}

	/** Un départage qui fait perdre l'index à une lecture sous verrou lui ferait verrouiller toutes les lignes triées. */
	public function testLockedReadKeepsItsSort(): void {

		$queries = \Database::capture(fn() => $this->tasks()->sort(['runAt' => SORT_ASC])->option('for-update')->getCollection(0, self::PAGE));

		$this->assertEquals(0, $this->findLockOn($queries, \queue\Task::model()), 'témoin : la lecture pose son verrou');
		$this->assertTrue(str_contains($queries[0], 'ORDER BY `runAt` ASC LIMIT 50'), $queries[0]);

	}

	/** Une ligne seule, une liste entière et un module sans identifiant : rien à départager, ou rien pour le faire. */
	public function testReadsWithoutPages(): void {

		$sort = $this->captureSort(fn() => $this->tasks()->sort(['runAt' => SORT_ASC])->get());
		$this->assertEquals('ORDER BY `runAt` ASC LIMIT 1', $sort, 'une ligne');

		$sort = $this->captureSort(fn() => $this->tasks()->sort(['runAt' => SORT_ASC])->getCollection(0, 0));
		$this->assertEquals('ORDER BY `runAt` ASC LIMIT 0', $sort, 'aucune ligne');

		$sort = $this->captureSort(fn() => $this->tasks()->sort(['runAt' => SORT_ASC])->getCollection());
		$this->assertEquals('ORDER BY `runAt` ASC', $sort, 'une liste entière');

		$queries = \Database::capture(fn() => $this->tasks()->getCollection(0, self::PAGE));
		$this->assertFalse(str_contains($queries[0], 'ORDER BY'), 'une lecture sans tri n\'en reçoit pas : '.$queries[0]);

		$sort = $this->captureSort(fn() => \user\Log::model()->select('createdAt')->whereUser(0)->sort(['createdAt' => SORT_DESC])->getCollection(0, self::PAGE));
		$this->assertEquals('ORDER BY `createdAt` DESC LIMIT 50', $sort, 'le journal des connexions n\'a pas d\'identifiant');

	}

}
?>
