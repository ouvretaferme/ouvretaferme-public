<?php
namespace structure;

require_once __DIR__.'/TriggerFixture.php';

/**
 * L'outil par lequel les tests posent et retirent un déclencheur (`TriggerFixture`) : ce qu'il fait d'une table qu'une
 * autre connexion tient. Ce qu'il fait sous une transaction est dans `TriggerTransaction.t.php`.
 *
 * La table tenue est celle du test, qu'il crée et supprime, jamais une table du produit : une instruction en attente y
 * arrêterait les requêtes des autres sessions. `LOCK TABLES` la tient comme la transaction d'un voisin qui l'aurait lue.
 *
 * Lancement : dev/test package=structure file=Trigger
 */
class TriggerTest extends \Test {

	use TriggerFixture;

	const TABLE = 'zzTriggerFixture';
	const TRIGGER = 'zzTriggerFixtureBi';

	const REFUSAL = "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = '".self::TRIGGER."'";

	// Le délai de session que chaque cas pose avant l'outil et relit après lui
	const SESSION_WAIT = 9;

	private \ModuleModel $mStructureTable;

	// La connexion qui tient la table
	private \Database $neighbour;

	public function init(): void {

		$this->mStructureTable = new class() extends StructureModel {
			protected string $table = TriggerTest::TABLE;
		};

	}

	public function setUp(): void {

		// La table est la même pour tous les lancements de ce fichier
		if((int)$this->mStructureTable->pdo()->selectUnique('SELECT GET_LOCK(\''.self::TABLE.'\', 60)') !== 1) {
			throw new \Exception('Un autre lancement de ce fichier tient sa table depuis une minute');
		}

		$this->neighbour = new \Database('structure');

		$this->triggerWait = 1;
		$this->triggerTries = 2;

		$this->mStructureTable->pdo()->exec('DROP TABLE IF EXISTS '.$this->getTableName());
		$this->mStructureTable->pdo()->exec('CREATE TABLE '.$this->getTableName().' (id INT)');
		$this->mStructureTable->pdo()->exec('SET SESSION lock_wait_timeout = '.self::SESSION_WAIT);

	}

	public function tearDown(): void {

		// La table ne se supprime qu'une fois rendue
		unset($this->neighbour);

		$this->mStructureTable->pdo()->exec('DROP TABLE IF EXISTS '.$this->getTableName());
		$this->mStructureTable->pdo()->exec('SET SESSION lock_wait_timeout = DEFAULT');
		$this->mStructureTable->pdo()->selectUnique('SELECT RELEASE_LOCK(\''.self::TABLE.'\')');

	}

	public function testTheTriggerIsReplacedThenRemoved(): void {

		$this->createTrigger($this->mStructureTable, self::TRIGGER, 'INSERT', self::REFUSAL);
		$this->createTrigger($this->mStructureTable, self::TRIGGER, 'INSERT', 'IF NEW.id = 2 THEN '.self::REFUSAL.'; END IF');

		$this->mStructureTable->pdo()->exec('INSERT INTO '.$this->getTableName().' VALUES (1)');

		$failed = $this->getFailure(fn() => $this->mStructureTable->pdo()->exec('INSERT INTO '.$this->getTableName().' VALUES (2)'));

		$this->assertTrue(str_contains($failed?->getMessage() ?? '', self::TRIGGER), 'la ligne visée est refusée, elle seule : '.$failed?->getMessage());

		$this->dropTrigger($this->mStructureTable, self::TRIGGER);

		$this->assertEquals(0, $this->countTriggers(), 'le déclencheur est retiré');
		$this->assertEquals([], $this->getStatements(fn() => $this->dropTrigger($this->mStructureTable, self::TRIGGER)), 'un déclencheur absent ne demande pas la table');
		$this->assertSessionWait();

	}

	/** La voisine rend la table d'elle-même, par le délai d'inactivité que MySQL applique à sa connexion. */
	public function testTheTableIsAskedAgainUntilItIsFree(): void {

		$this->triggerTries = 30;

		$this->neighbour->exec('SET SESSION wait_timeout = 4');
		$this->holdTable();

		$statements = $this->getStatements(fn() => $this->createTrigger($this->mStructureTable, self::TRIGGER, 'INSERT', self::REFUSAL));

		$this->assertTrue(count($statements) > 1, 'la table est redemandée après un premier refus : '.count($statements).' essai(s)');
		$this->assertEquals(1, $this->countTriggers(), 'et le déclencheur est posé');
		$this->assertSessionWait();

	}

	public function testATableHeldTooLongIsGivenUp(): void {

		$this->createTrigger($this->mStructureTable, self::TRIGGER, 'INSERT', self::REFUSAL);
		$this->holdTable();

		$failed = NULL;

		$statements = $this->getStatements(function() use(&$failed) {
			$failed = $this->getFailure(fn() => $this->dropTrigger($this->mStructureTable, self::TRIGGER));
		});

		$message = $failed?->getMessage() ?? 'rien n\'est levé';

		$this->assertEquals(2, count($statements), 'la table est demandée autant de fois que prévu, puis plus');

		foreach([self::TRIGGER, $this->mStructureTable->getDatabase().'.'.self::TABLE, 'Lock wait timeout exceeded'] as $expected) {
			$this->assertTrue(str_contains($message, $expected), 'l\'abandon nomme '.$expected.' : '.$message);
		}

		$this->assertSessionWait();

		// Ce que l'abandon rend aux autres : la table se lit, et le déclencheur se retire une fois la voisine partie
		$this->neighbour->exec('UNLOCK TABLES');
		$this->dropTrigger($this->mStructureTable, self::TRIGGER);

		$this->assertEquals(0, $this->countTriggers(), 'le lancement suivant le retire');

	}

	public function testAnotherErrorIsNotTriedAgain(): void {

		$failed = NULL;

		$statements = $this->getStatements(function() use(&$failed) {
			$failed = $this->getFailure(fn() => $this->createTrigger($this->mStructureTable, self::TRIGGER, 'INSERT', 'SET NEW.absent = 1'));
		});

		$this->assertEquals(1054, $failed?->getCode(), 'l\'erreur de MySQL remonte telle quelle : '.$failed?->getMessage());
		$this->assertEquals(1, count($statements), 'au premier essai');
		$this->assertSessionWait();

	}

	private function holdTable(): void {
		$this->neighbour->exec('LOCK TABLES '.$this->getTableName().' READ');
	}

	/** Les instructions que `$run` présente sur le déclencheur, refusées comprises. */
	private function getStatements(\Closure $run): array {
		return array_filter(\Database::capture($run), fn(string $query) => preg_match('/^(CREATE|DROP) /', $query) === 1);
	}

	private function getFailure(\Closure $run): ?\Exception {

		try {
			$run();
			return NULL;
		} catch(\Exception $e) {
			return $e;
		}

	}

	private function assertSessionWait(): void {
		$this->assertEquals(self::SESSION_WAIT, (int)$this->mStructureTable->pdo()->selectUnique('SELECT @@SESSION.lock_wait_timeout'), 'le délai de la session est rendu');
	}

	private function countTriggers(): int {
		return (int)$this->mStructureTable->pdo()->selectUnique('SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_NAME = \''.self::TRIGGER.'\'');
	}

	private function getTableName(): string {
		return $this->mStructureTable->field($this->mStructureTable->getDatabase()).'.'.$this->mStructureTable->field($this->mStructureTable->getTable());
	}

}
?>
