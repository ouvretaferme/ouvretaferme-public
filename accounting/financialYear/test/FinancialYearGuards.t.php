<?php
namespace financialYear;

/**
 * Cinq gardes d'état du package, éprouvées par le chemin qui les lit : la route jouée pour de vrai (\Page::execute),
 * ou le Lib quand la garde ne décide que d'un affichage. Chaque cas pose un élément dans l'état que la garde refuse,
 * constate le refus et que rien n'est écrit, puis joue le cas accepté à côté, pour que le refus veuille dire quelque
 * chose.
 *
 * Quand le Lib relit lui-même l'état sous verrou (`ImportLib::requestAttach()`), le refus attendu est celui de la
 * route, `NotExpectedAction`, et non l'échec du Lib, qui ne viendrait qu'après elle.
 *
 * `Reconciliation::acceptWrite()` n'a pas de cas : aucune route ni aucun Lib ne l'appelle, la saisie d'un point
 * passant par `FinancialYear::acceptCheck()` (`index.p.php`, `doReconcile`).
 *
 * Décor F1 : 2024 et 2025 clos, 2026 ouvert avec son bilan d'ouverture, 2027 ouvert sans bilan d'ouverture. Tout
 * s'écrit dans la transaction du test, sous l'administrateur du décor.
 *
 * Lancement : dev/test package=financialYear file=FinancialYearGuards
 */
class FinancialYearGuardsTest extends \account\AccountingTest {

	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		$this->eUserInitial = \user\ConnectionLib::getOnline();

		\user\ConnectionLib::setOnline(\user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(\structure\FixtureLib::AUTHOR)
			->get());

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	/** La classe de l'action que lève la route, ou ce qui l'a interrompue. */
	private function execute(string $method, string $page, string $action, array $input): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, $method);

		$input = array_map(fn($value) => is_array($value) ? $value : (string)$value, $input);

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];

		if($method === 'POST') {
			[$_GET, $_POST] = [[], $input];
		} else {
			[$_GET, $_POST] = [$input, []];
		}

		$_REQUEST = $input + ['structure' => (string)static::STRUCTURE];

		ob_start();

		try {
			\Page::execute([['financialYear/'.$page, $action, [], NULL]], new \stdClass());
			return 'aucune action';
		} catch(\RedirectAction $exception) {
			return new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($exception);
		} catch(\Action $exception) {
			return get_class($exception);
		} catch(\Throwable $exception) {
			return get_class($exception).' '.$exception->getMessage();
		} finally {
			ob_end_clean();
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
		}

	}

	private static function getByYear(int $year): FinancialYear {

		return FinancialYear::model()
			->select(FinancialYear::getSelection())
			->whereStartDate($year.'-01-01')
			->get();

	}

	/**
	 * `acceptSceneTeaser()` : l'annonce du bourg ne vaut que pour un exercice ouvert qui tient sa trésorerie.
	 * `TownLib::getEntry()` la lit avant tout le reste, donc un exercice qu'elle accepterait à tort rendrait
	 * l'annonce au lieu de rien.
	 */
	public function testSceneTeaser(): void {

		$eStructure = \structure\StructureLib::getById(static::STRUCTURE);

		if($this->assertDecorPresent($eStructure->acceptSoftware(\structure\Structure::SOFTWARE_MANAGEMENT) and $eStructure->usesAccounting(), 'F1 avec la gestion et la comptabilité') === FALSE) {
			return;
		}

		$eFinancialYearOpen = self::getByYear(2027);
		$eFinancialYearClosed = self::getByYear(2025);

		$this->assertEquals(\town\TownSetting::ENTRY_TEASER, \town\TownLib::getEntry($eStructure, $eFinancialYearOpen, 0, FALSE), 'un exercice ouvert à l\'engagement : l\'annonce');

		$this->assertTrue($eFinancialYearClosed->isClosed(), '2025 est clos');
		$this->assertEquals(NULL, \town\TownLib::getEntry($eStructure, $eFinancialYearClosed, 0, FALSE), 'un exercice clos sans écriture : ni annonce, ni aperçu');

		$eFinancialYearOpen['accountingMode'] = FinancialYear::CASH_RECEIPTS;
		$this->assertEquals(NULL, \town\TownLib::getEntry($eStructure, $eFinancialYearOpen, 0, FALSE), 'un exercice ouvert au livre des recettes : pas d\'annonce');

	}

	/**
	 * `acceptCloseScreen()` : l'écran de clôture d'un exercice à l'engagement attend son bilan d'ouverture quand un
	 * exercice le précède, et celui du livre des recettes un exercice non clos. Sinon, la synthèse, qui dit pourquoi tant
	 * que l'exercice précédent est ouvert, et propose le bilan d'ouverture ensuite.
	 */
	public function testCloseScreen(): void {

		$eFinancialYearAccepted = self::getByYear(2026);
		$eFinancialYearWithoutOpening = self::getByYear(2027);
		$eFinancialYearClosed = self::getByYear(2025);

		if($this->assertDecorPresent($eFinancialYearAccepted->hasOpeningBalance() and $eFinancialYearWithoutOpening->hasOpeningBalance() === FALSE, '2026 avec son bilan d\'ouverture, 2027 sans') === FALSE) {
			return;
		}

		$this->assertEquals(\ViewAction::class, $this->execute('GET', 'index', 'close', ['id' => $eFinancialYearAccepted['id']]), '2026, ouvert sur son bilan d\'ouverture : l\'écran de clôture');

		$error = '?error=financialYear\\FinancialYear::notClosedPreviousFinancialYear';

		$this->assertTrue(str_ends_with($this->execute('GET', 'index', 'close', ['id' => $eFinancialYearWithoutOpening['id']]), '/etats-financiers/'.$error), '2027, sans bilan d\'ouverture derrière 2026 ouvert : la synthèse, avec son message');

		// Sans la clôture par son écran : le cas ne lit que le statut de l'exercice précédent
		FinancialYear::model()->update($eFinancialYearAccepted, ['status' => FinancialYear::CLOSE]);
		FinancialYearLib::deleteCache($this->eStructure);

		$this->assertTrue(str_ends_with($this->execute('GET', 'index', 'close', ['id' => $eFinancialYearWithoutOpening['id']]), '/etats-financiers/'), '2026 clos : la synthèse seule, qui propose le bilan d\'ouverture');

		// Sans build() : le mode d'un exercice qui porte des écritures ne se change pas par le formulaire, et le cas ne
		// veut que l'état « clos au livre des recettes »
		FinancialYear::model()->update($eFinancialYearClosed, ['accountingMode' => FinancialYear::CASH_RECEIPTS]);
		FinancialYearLib::deleteCache($this->eStructure);

		$this->assertTrue(str_ends_with($this->execute('GET', 'index', 'close', ['id' => $eFinancialYearClosed['id']]), '/etats-financiers/'), '2025, clos au livre des recettes : la synthèse');

	}

	/** Un import de l'exercice 2026 dans le statut demandé, sans lignes : la garde ne lit que le statut. */
	private function createImport(string $status): Import {

		$eImport = new Import([
			'financialYear' => self::getByYear(2026),
			'filename' => 'zzGuardsAi.txt',
			'status' => $status,
			'content' => '',
			'rules' => [],
			'warningOpening' => FALSE,
			'warningResume' => FALSE,
			'createdBy' => \user\ConnectionLib::getOnline(),
		]);

		// Sans ImportLib::create() : un import ne prend ses statuts que par son traitement, que le cas ne joue pas
		Import::model()->insert($eImport);

		return $eImport;

	}

	private static function getRules(Import $eImport): array {
		return Import::model()->select('rules')->whereId($eImport)->get()['rules'];
	}

	/**
	 * `Import::acceptAttach()` : le rapprochement bancaire ne se relance que sur un import terminé. La route refuse
	 * l'import qui ne l'est pas, sans poser la demande ni pousser de tâche.
	 */
	public function testAttach(): void {

		foreach([Import::CREATED, Import::CANCELLED] as $status) {

			$eImport = $this->createImport($status);

			$this->assertEquals(\NotExpectedAction::class, $this->execute('POST', 'fec', 'doAttach', ['id' => $eImport['id']]), $status.' : la relance est refusée');
			$this->assertEquals(\NotExpectedAction::class, $this->execute('POST', 'fec', 'doAttachTie', ['id' => $eImport['id'], 'cashflow' => 1, 'operation' => 1]), $status.' : l\'égalité ne se tranche pas');
			$this->assertEquals([], self::getRules($eImport), $status.' : aucune demande posée');
			$this->assertTrue(\queue\TaskLib::getByElements(static::STRUCTURE, ImportLib::ATTACH, [$eImport['financialYear']['id']])->empty(), $status.' : aucune tâche');

		}

		$eImport = $this->createImport(Import::DONE);

		$this->assertEquals(\ReloadAction::class, $this->execute('POST', 'fec', 'doAttach', ['id' => $eImport['id']]), 'un import terminé : la relance est demandée');
		$this->assertTrue(self::getRules($eImport)['rapprochement']['demande'], 'la demande est posée');

		\queue\TaskLib::deleteByReference(static::STRUCTURE, ImportLib::ATTACH);

	}

	/**
	 * `Income::acceptWrite()` : la saisie des recettes d'une année ne s'ouvre qu'à l'activité annexe ou à un exercice
	 * dont un seuil lit l'activité agricole seule. Tous les exercices au micro-entreprise, sans activité annexe, la
	 * ferment ; au micro-BA elle s'ouvre.
	 */
	public function testIncome(): void {

		$eConfiguration = \structure\Structure::getConnected()->conf(\account\Configuration::class);
		$hasAncillaryActivitySaved = $eConfiguration['hasAncillaryActivity'];
		$eConfiguration['hasAncillaryActivity'] = FALSE;

		$post = [
			'year' => 2023,
			'amountExcludingVat' => [Income::AGRICULTURAL => '40000'],
			'amountIncludingVat' => [Income::AGRICULTURAL => '42000'],
			'amountSubsidy' => [Income::AGRICULTURAL => ''],
		];

		try {

			foreach([FinancialYear::MICRO_ENTREPRISE => FALSE, FinancialYear::MICRO_BA => TRUE] as $taxSystem => $isOpen) {

				foreach(FinancialYearLib::getAll() as $eFinancialYear) {
					// Sans build() : le régime d'un exercice qui porte des écritures ne se change pas par le formulaire, et
					// le cas ne veut que l'état « tous au même régime »
					FinancialYear::model()->update($eFinancialYear, ['taxSystem' => $taxSystem]);
				}

				FinancialYearLib::deleteCache($this->eStructure);

				$this->assertFalse(\account\Account::isAncillaryWritable(), $taxSystem.' : la porte de l\'activité annexe est fermée');

				if($isOpen) {
					$this->assertEquals(\ReloadAction::class, $this->execute('POST', 'income', 'doUpdate', $post), $taxSystem.' : la saisie s\'enregistre');
					$this->assertEquals([Income::AGRICULTURAL], IncomeLib::getByYear(2023)->getKeys(), $taxSystem.' : la ligne agricole est écrite');
				} else {
					$this->assertEquals(\NotExpectedAction::class, $this->execute('POST', 'income', 'doUpdate', $post), $taxSystem.' : la saisie est refusée');
					$this->assertTrue(IncomeLib::getByYear(2023)->empty(), $taxSystem.' : aucune ligne écrite');
				}

			}

		} finally {
			$eConfiguration['hasAncillaryActivity'] = $hasAncillaryActivitySaved;
		}

	}

	/**
	 * `Inventory::acceptWrite()` : une ligne d'inventaire ne se supprime que si l'exercice accepte encore
	 * l'inventaire. Une simulation de clôture, exercice ouvert mais pas terminé, le refuse alors que
	 * `InventoryLib::delete()`, qui ne relit que le statut, laisserait passer.
	 */
	public function testInventoryDelete(): void {

		$this->setClock('2027-02-15 12:00:00');

		$eStructure = \structure\Structure::getConnected();
		$eFinancialYear = FinancialYearLib::getById(self::getByYear(2026)['id']);

		$accountLabel = array_key_first(InventoryLib::getAddableAccounts($eStructure, $eFinancialYear, InventoryLib::getLines($eStructure, $eFinancialYear)));

		if($this->assertDecorPresent($eFinancialYear->acceptInventory() and $accountLabel !== NULL, '2026 ouvert à l\'inventaire au 15/02/2027, avec un compte de stock à ajouter') === FALSE) {
			return;
		}

		$cInventory = new \Collection();
		$cInventory[$accountLabel] = new Inventory([
			'financialYear' => $eFinancialYear,
			'accountLabel' => $accountLabel,
			'value' => 750.0,
		]);

		InventoryLib::record($eStructure, $eFinancialYear, $cInventory);

		$eInventory = InventoryLib::getByFinancialYear($eFinancialYear)[$accountLabel];

		// Le 20/12/2026, 2026 n'est pas terminé : sa clôture n'est qu'une simulation
		$this->setClock('2026-12-20 12:00:00');

		$this->assertEquals(\NotExpectedAction::class, $this->execute('POST', 'inventory', 'doDelete', ['id' => $eInventory['id']]), 'en simulation de clôture : la suppression est refusée');
		$this->assertTrue(InventoryLib::getById($eInventory['id'])->notEmpty(), 'la ligne reste');
		$this->assertTrue(\journal\Operation::model()->whereHash($eInventory['hash'])->count() > 0, 'avec ses écritures');

		$this->setClock('2027-02-15 12:00:00');

		$this->assertEquals(\ReloadAction::class, $this->execute('POST', 'inventory', 'doDelete', ['id' => $eInventory['id']]), 'l\'exercice terminé : la ligne se supprime');
		$this->assertTrue(InventoryLib::getById($eInventory['id'])->empty(), 'la ligne a disparu');

	}

}
?>
