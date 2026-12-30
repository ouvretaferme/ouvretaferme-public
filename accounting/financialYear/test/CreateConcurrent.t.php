<?php
namespace financialYear;

/**
 * Deux gestes simultanés ne créent pas deux fois le même exercice : la création prend le verrou de la structure et relit
 * ses exercices avant d'écrire. Le geste concurrent est joué par une écriture directe, posée après la lecture que le
 * premier geste garde en mémoire (`FinancialYearLib::getAll()`) : une seule connexion ne montre pas l'attente elle-même.
 *
 * Décor : la F2, au livre des recettes, avec un seul exercice, que le test fait finir au mois dernier.
 *
 * Lancement : dev/test package=financialYear file=CreateConcurrent
 */
class CreateConcurrentTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	public function setUp(): void {

		parent::setUp();

		\user\ConnectionLib::setOnline(new \user\User(['id' => 1]));

	}

	/** Le dernier exercice, au livre des recettes et fini au mois dernier, gardé en mémoire comme au début d'une requête. */
	private function prepareLast(): FinancialYear {

		// Hors Lib : update() jouerait les contrôles du régime, que le cas n'éprouve pas
		FinancialYear::model()->update(FinancialYearLib::getLastFinancialYear(), [
			'accountingMode' => FinancialYear::CASH_RECEIPTS,
			'endDate' => date('Y-m-t', strtotime('first day of previous month')),
		]);

		FinancialYearLib::deleteCache($this->eStructure);

		return FinancialYearLib::getLastFinancialYear();

	}

	/** L'exercice du geste concurrent, écrit sans que la mémoire de ce processus le sache. */
	private function insertConcurrent(FinancialYear $eFinancialYearLast, string $startDate, string $endDate): FinancialYear {

		$e = new FinancialYear(
			['startDate' => $startDate, 'endDate' => $endDate, 'status' => FinancialYear::OPEN]
			+ $eFinancialYearLast->extracts(['accountingMode', 'accountingType', 'taxSystem', 'plan', 'legalCategory'])
		);

		FinancialYear::model()->insert($e);

		return $e;

	}

	private function countAt(string $date): int {

		return FinancialYear::model()
			->whereStartDate('<=', $date)
			->whereEndDate('>=', $date)
			->count();

	}

	public function testCreateUntilDateReturnsTheConcurrentYear(): void {

		$date = date('Y-m-d');
		$eFinancialYearLast = $this->prepareLast();
		$this->assertEquals(0, $this->countAt($date), 'décor : aucun exercice ne couvre la date');

		$startDate = date('Y-m-d', strtotime($eFinancialYearLast['endDate'].' +1 day'));
		$eFinancialYearConcurrent = $this->insertConcurrent($eFinancialYearLast, $startDate, substr($startDate, 0, 4).'-12-31');

		$eFinancialYear = FinancialYearLib::createUntilDate($date);

		$this->assertEquals($eFinancialYearConcurrent['id'], $eFinancialYear['id'] ?? NULL, 'l\'exercice de l\'autre geste est rendu');
		$this->assertEquals(1, $this->countAt($date), 'un seul exercice couvre la date');

	}

	/**
	 * createCashReceiptsYear() relit la base avant le verrou, et une seule connexion n'écrit rien entre les deux : le cas
	 * joue la section verrouillée elle-même.
	 */
	public function testTheLockedSectionReturnsTheConcurrentYear(): void {

		$eFinancialYearLast = $this->prepareLast();
		$createLocked = new \ReflectionMethod(FinancialYearLib::class, 'createLocked');
		$calls = 0;

		$create = function() use(&$calls): FinancialYear {
			$calls++;
			return new FinancialYear();
		};

		$createLocked->invoke(NULL, '1950-06-15', $create);
		$this->assertEquals(1, $calls, 'sans exercice à cette date, la création est jouée');

		$eFinancialYearConcurrent = $this->insertConcurrent($eFinancialYearLast, '1950-01-01', '1950-12-31');

		$this->assertEquals($eFinancialYearConcurrent['id'], $createLocked->invoke(NULL, '1950-06-15', $create)['id'] ?? NULL, 'l\'exercice de l\'autre geste est rendu');
		$this->assertEquals(1, $calls, 'et la création n\'est pas rejouée');

	}

	public function testCreateLocksTheStructureBeforeWriting(): void {

		$this->prepareLast();

		$queries = \Database::capture(fn() => FinancialYearLib::createUntilDate(date('Y-m-d')));

		$lock = $this->findLock($queries, $this->eStructure);
		$insert = array_find_key($queries, fn(string $query) => preg_match('/^\s*INSERT.*`?financialYear`?\b/is', $query) === 1);

		$this->assertTrue($lock !== NULL, 'la structure est verrouillée');
		$this->assertTrue($insert !== NULL and $lock < $insert, 'avant l\'écriture de l\'exercice');

	}

	public function testCreateRefusesTheOverlap(): void {

		$eFinancialYearLast = $this->prepareLast();
		$this->insertConcurrent($eFinancialYearLast, '2101-01-01', '2101-12-31');

		$this->assertEquals('FinancialYear::startDate.overlap', $this->create($eFinancialYearLast, '2101-01-01', '2101-12-31'));
		$this->assertEquals(1, $this->countAt('2101-06-01'), 'rien n\'est écrit');

		$this->assertEquals(NULL, $this->create($eFinancialYearLast, '2102-01-01', '2102-12-31'), 'l\'année suivante est acceptée');

	}

	/** La limite d'exercices ouverts ne vaut que pour qui la demande : la reprise d'un fichier crée plusieurs exercices. */
	public function testCreateRefusesTheOpenLimit(): void {

		$eFinancialYearLast = $this->prepareLast();

		for($year = 2101; $year <= 2100 + FinancialYearSetting::MAX_FINANCIAL_YEAR_OPEN; $year++) {
			$this->insertConcurrent($eFinancialYearLast, $year.'-01-01', $year.'-12-31');
		}

		$this->assertEquals('FinancialYear::openLimit', $this->create($eFinancialYearLast, '2120-01-01', '2120-12-31', ['openLimitRefusal' => fn() => new \FailAction('financialYear\FinancialYear::openLimit', [$eFinancialYearLast])]));
		$this->assertEquals(0, $this->countAt('2120-06-01'), 'rien n\'est écrit');

		$this->assertEquals(NULL, $this->create($eFinancialYearLast, '2120-01-01', '2120-12-31'), 'sans la limite, l\'exercice est créé');
		$this->assertEquals(1, $this->countAt('2120-06-01'));

	}

	/**
	 * Formulaire ouvert avec une place libre, exercice ouvert ensuite par un autre geste, puis envoi des mêmes dates : l'écran
	 * rend l'alerte, au mot de la tenue. Chaque requête repart sans mémoire, comme un nouveau processus.
	 */
	public function testThePageRefusesTheOpenLimit(): void {

		foreach([FinancialYear::CASH_RECEIPTS => 'années ouvertes', FinancialYear::ACCOUNTING => 'exercices ouverts'] as $accountingMode => $text) {

			$eFinancialYearLast = $this->prepareLast();

			FinancialYear::model()->update($eFinancialYearLast, ['accountingMode' => $accountingMode]);
			$eFinancialYearLast['accountingMode'] = $accountingMode;
			FinancialYearLib::deleteCache($this->eStructure);

			$this->assertEquals(\ViewAction::class, get_class($this->executePage('GET', 'create')), $accountingMode.' : le formulaire s\'ouvre');

			$eFinancialYearConcurrent = $this->insertConcurrent($eFinancialYearLast, '2101-01-01', '2101-12-31');
			FinancialYearLib::deleteCache($this->eStructure);

			$this->assertOpenLimit($this->executePage('POST', 'doCreate', $this->getInput($eFinancialYearLast, '2101-01-01', '2101-12-31')), $text);
			$this->assertEquals(1, $this->countAt('2101-06-01'), $accountingMode.' : rien n\'est écrit');

			$this->assertEquals(\NotExpectedAction::class, get_class($this->executePage('GET', 'create')), $accountingMode.' : le formulaire ne s\'ouvre plus');

			FinancialYear::model()->delete($eFinancialYearConcurrent);

		}

	}

	/** La limite atteinte pendant l'envoi, après que la page a compté : la relecture sous le verrou rend la même alerte. */
	public function testThePageRefusesTheOpenLimitUnderLock(): void {

		$eFinancialYearLast = $this->prepareLast();
		$this->assertEquals(1, FinancialYearLib::getOpenFinancialYears()->count(), 'une place est libre, et ce compte reste en mémoire');

		$this->insertConcurrent($eFinancialYearLast, '2101-01-01', '2101-12-31');

		$this->assertOpenLimit($this->executePage('POST', 'doCreate', $this->getInput($eFinancialYearLast, '2120-01-01', '2120-12-31')), 'années ouvertes');
		$this->assertEquals(0, $this->countAt('2120-06-01'), 'rien n\'est écrit');

	}

	private function assertOpenLimit(\Throwable $thrown, string $text): void {

		$this->assertEquals(\FailAction::class, get_class($thrown), $text.' : '.$thrown->getMessage());

		if($thrown instanceof \FailAction) {

			$fw = $thrown->getFailWatch();

			$this->assertTrue($fw->has('FinancialYear::openLimit'), 'le refus de la limite : '.$fw);
			$this->assertTrue(str_contains((string)$fw, $text), $text.' : '.$fw);

		}

	}

	/** Ce que le formulaire envoie. */
	private function getInput(FinancialYear $eFinancialYearLast, string $startDate, string $endDate): array {

		return ['startDate' => $startDate, 'endDate' => $endDate]
			+ array_map(fn($value) => ($value === NULL) ? '' : (string)$value, $eFinancialYearLast->extracts(['accountingMode', 'accountingType', 'taxSystem', 'incomeTax', 'plan', 'legalCategory', 'associates', 'gaecFormat']));

	}

	/** Ce que lève une route de création d'exercice. */
	private function executePage(string $method, string $name, array $input = []): \Throwable {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, $method);

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f2.admin@example.org')
			->get());

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [($method === 'GET') ? $input : [], ($method === 'POST') ? $input : [], $input + ['structure' => (string)static::STRUCTURE]];

		ob_start();

		try {
			\Page::execute([['financialYear/index', $name, [], NULL]], new \stdClass());
			return new \Exception('aucune action');
		} catch(\Throwable $thrown) {
			return $thrown;
		} finally {
			ob_end_clean();
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

	/** Le code du refus, NULL quand l'exercice est créé. */
	private function create(FinancialYear $eFinancialYearLast, string $startDate, string $endDate, array $properties = []): ?string {

		$e = new FinancialYear(
			['startDate' => $startDate, 'endDate' => $endDate]
			+ $properties
			+ $eFinancialYearLast->extracts(['accountingMode', 'accountingType', 'taxSystem', 'plan', 'legalCategory', 'associates'])
		);

		$fw = new \FailWatch();

		try {
			FinancialYearLib::create($e);
			return NULL;
		} catch(\FailAction $action) {

			$action->getFailWatch();

			foreach(['FinancialYear::startDate.overlap', 'FinancialYear::openLimit'] as $code) {
				if($fw->has($code)) {
					return $code;
				}
			}

			return 'autre refus';

		}

	}

}
?>
