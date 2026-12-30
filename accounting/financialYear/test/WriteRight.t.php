<?php
namespace financialYear;

/**
 * Créer un exercice, en supprimer un et déposer un FEC demandent le droit d'écrire en comptabilité
 * (`Structure::canManageAccounting()`). Chaque route est jouée par un membre qui n'a pas ce droit, par l'administrateur
 * d'une autre structure et par un utilisateur sans structure : refus, et aucune requête d'écriture. L'administrateur
 * la joue ensuite avec la même saisie et va au bout, sans quoi le refus tiendrait à la saisie.
 *
 * `AttackBench` rejoue la suppression par des non-membres, et aucune création.
 *
 * Le rôle du membre se pose sur ce que `MemberLib` a mémoïsé, comme `InventoryRightTest` : rien n'est écrit dans les rôles.
 *
 * Lancement : dev/test package=financialYear file=WriteRight
 */
class WriteRightTest extends \account\AccountingTest {

	/** Le membre à qui le cas donne la lecture de la comptabilité : elle ouvre la page de l'import, où seul le droit d'écrire refuse le dépôt. */
	const READER = 'decor.f1.observateur@example.org';

	const REFUSED = [
		self::READER => 'un membre qui lit la comptabilité sans y écrire',
		'decor.f2.admin@example.org' => 'l\'administrateur d\'une autre structure',
		'decor.sans.structure@example.org' => 'un utilisateur sans structure',
	];

	private \structure\Structure $eStructureInitial;
	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		$this->eStructureInitial = \structure\Structure::getConnected();
		$this->eUserInitial = \user\ConnectionLib::getOnline();

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);
		\structure\Structure::setConnected($this->eStructureInitial);
		\structure\MemberLib::clearCache();

		parent::tearDown();

	}

	public function testCreate(): void {

		$eFinancialYearLast = $this->openPlace();

		if($eFinancialYearLast->empty()) {
			return;
		}

		$startDate = date('Y-m-d', strtotime($eFinancialYearLast['endDate'].' + 1 DAY'));

		$input = ['startDate' => $startDate, 'endDate' => date('Y-m-d', strtotime($startDate.' + 1 YEAR - 1 DAY')), 'incomeTax' => FinancialYear::IR]
			+ array_map(fn($value) => ($value === NULL) ? '' : (string)$value, $eFinancialYearLast->extracts(['accountingMode', 'accountingType', 'taxSystem', 'incomeTax', 'plan', 'legalCategory', 'associates', 'gaecFormat']));

		$this->assertRight('index', 'doCreate', $input, fn() => FinancialYear::model()->count(), 1);

	}

	public function testDelete(): void {

		$eFinancialYearLast = $this->openPlace();

		if($eFinancialYearLast->empty()) {
			return;
		}

		$startDate = date('Y-m-d', strtotime($eFinancialYearLast['endDate'].' + 1 DAY'));

		$eFinancialYear = new FinancialYear(
			['startDate' => $startDate, 'endDate' => date('Y-m-d', strtotime($startDate.' + 1 YEAR - 1 DAY')), 'status' => FinancialYear::OPEN]
			+ $eFinancialYearLast->extracts(['accountingMode', 'accountingType', 'taxSystem', 'plan', 'legalCategory'])
		);

		// Hors Lib : un exercice nu, que la suppression accepte
		FinancialYear::model()->insert($eFinancialYear);
		FinancialYearLib::deleteCache($this->eStructure);

		$this->assertRight('index', 'doDelete', ['id' => (string)$eFinancialYear['id']], fn() => FinancialYear::model()->count(), -1);

	}

	public function testDeposit(): void {

		$eFinancialYear = FinancialYearLib::getCurrentOpenFinancialYear();

		if($this->assertDecorPresent($eFinancialYear->notEmpty(), 'un exercice ouvert dans la structure du décor') === FALSE) {
			return;
		}

		$date = str_replace('-', '', $eFinancialYear['startDate']);

		$path = tempnam(sys_get_temp_dir(), 'write-right');
		file_put_contents($path, implode("\n", [
			'JournalCode|JournalLib|EcritureNum|EcritureDate|CompteNum|CompteLib|CompAuxNum|CompAuxLib|PieceRef|PieceDate|EcritureLib|Debit|Credit|EcritureLet|DateLet|ValidDate|Montantdevise|Idevise',
			'ACH|Achats|1|'.$date.'|60100000|Achats|||F1|'.$date.'|Achat du décor|10,00|0,00|||'.$date.'||',
			'ACH|Achats|1|'.$date.'|40100000|Fournisseurs|||F1|'.$date.'|Achat du décor|0,00|10,00|||'.$date.'||',
		]));

		$filesInitial = $_FILES;
		$_FILES = ['fec' => ['name' => ['decor-droit.txt'], 'type' => ['text/plain'], 'tmp_name' => [$path], 'error' => [UPLOAD_ERR_OK], 'size' => [filesize($path)]]];

		try {
			$this->assertRight('fec', 'doDeposit', [], fn() => Import::model()->count(), 1);
		} finally {
			$_FILES = $filesInitial;
			unlink($path);
		}

	}

	/** @param int $expected Ce que la route change au nombre de lignes quand elle va au bout */
	private function assertRight(string $page, string $action, array $input, \Closure $count, int $expected): void {

		$before = $count();

		foreach(self::REFUSED as $email => $who) {

			$thrown = NULL;

			$queries = \Database::capture(function() use($email, $page, $action, $input, &$thrown) {
				$thrown = $this->executePage($email, $page, $action, $input);
			});

			$this->assertEquals(\NotAllowedAction::class, get_class($thrown), $action.' par '.$who.' : '.$thrown->getMessage());
			$this->assertEquals([], $this->getWrites($queries), $action.' par '.$who.' : aucune requête d\'écriture');
			$this->assertEquals($before, $count(), $action.' par '.$who.' : aucune ligne changée');

		}

		$thrown = $this->executePage(\structure\FixtureLib::AUTHOR, $page, $action, $input);

		$reason = ($thrown instanceof \FailAction) ? (string)$thrown->getFailWatch() : $thrown->getMessage();

		$this->assertEquals($before + $expected, $count(), $action.' par l\'administrateur, avec la même saisie : la route va au bout ('.get_class($thrown).' '.$reason.')');

	}

	/** Les requêtes d'écriture d'un refus, hors le journal des erreurs, qui le garde, et la date de visite du membre. */
	private function getWrites(array $queries): array {

		return array_values(array_filter(
			preg_grep('/^\s*(INSERT|UPDATE|DELETE|REPLACE)\b/i', $queries),
			fn(string $query) => preg_match('/^\s*INSERT INTO `[^`]+`\.`devError|^\s*UPDATE `[^`]+`\.`structureMember` AS `m1` SET `visitedAt` = \'[^\']+\' WHERE/', $query) === 0
		));

	}

	/** Le dernier exercice, une place libre sous la limite des exercices ouverts. */
	private function openPlace(): FinancialYear {

		$eFinancialYearLast = FinancialYearLib::getLastFinancialYear();

		if($this->assertDecorPresent($eFinancialYearLast->notEmpty(), 'un exercice dans la structure du décor') === FALSE) {
			return new FinancialYear();
		}

		// Hors Lib : le cas ne demande que la place, pas une clôture
		FinancialYear::model()
			->whereStatus(FinancialYear::OPEN)
			->update(['status' => FinancialYear::CLOSE]);

		FinancialYearLib::deleteCache($this->eStructure);

		return FinancialYearLib::getLastFinancialYear();

	}

	/** Ce que lève la route, jouée en POST. */
	private function executePage(string $email, string $page, string $action, array $input): \Throwable {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		\structure\MemberLib::clearCache();
		\user\ConnectionLib::setOnline(\user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get());

		if($email === self::READER) {

			\structure\MemberLib::getOnline()[static::STRUCTURE]['role'] = new \structure\Role([
				'admin' => FALSE,
				'accounting' => \structure\Role::LIMITED,
				'accountingAnalyze' => TRUE,
				'selling' => FALSE,
				'planning' => \structure\Role::DENIED,
				'productionAnalyze' => FALSE,
				'productionObserve' => FALSE,
				'commercialisationAnalyze' => FALSE,
			]);

			$this->assertTrue(\structure\StructureLib::getById(static::STRUCTURE)->canObserveAccounting(), 'le membre lit la comptabilité');

		}

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], $input, $input + ['structure' => (string)static::STRUCTURE]];

		ob_start();

		try {
			\Page::execute([['financialYear/'.$page, $action, [], NULL]], new \stdClass());
			return new \Exception('aucune action');
		} catch(\Throwable $thrown) {
			return $thrown;
		} finally {
			ob_end_clean();
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
		}

	}

}
?>
