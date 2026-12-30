<?php
namespace asset;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');

/**
 * Les gestes qui changent ce qu'une clôture dote, quand elle est validée entre leur jugement par la page et leur
 * écriture : la création d'une fiche, l'import d'un fichier, la dépréciation et sa reprise, l'affectation d'une
 * subvention, sa suppression et celle d'une fiche. Chacun est rejugé sur ce que la clôture a laissé.
 *
 * Le cas rejoue l'entrelacement sur une seule connexion : le geste est jugé, l'exercice est clos en base, puis le geste
 * écrit. Il prouve que l'écriture rejuge, et que le verrou des exercices est sa première lecture, pas qu'elle attend.
 *
 * Décor : F1, celui de `SaleFixtureTest`, exercice 2025 clos, 2026 et 2027 ouverts.
 *
 * Lancement : dev/test package=asset file=ClosedMeanwhile
 */
class ClosedMeanwhileTest extends SaleFixtureTest {

	use \structure\PageReplayFixture;

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2027-02-01 12:00:00');

	}

	/** L'exercice que le cas clôt est mémoïsé par structure, au-delà de la transaction qui le défait. */
	public function tearDown(): void {

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		parent::tearDown();

	}

	/** La même fiche est refusée comme si elle avait été saisie après la clôture, et une fiche que l'exercice clos ne concerne pas passe. */
	public function testCreationIsJudgedAgain(): void {

		if($this->requireClosing() === FALSE) {
			return;
		}

		$eAssetStarted = $this->buildAsset(['description' => 'Commencée dans l\'exercice']);
		$eAssetResumed = $this->buildAsset(['description' => 'Reprise dans l\'exercice', 'acquisitionDate' => '2025-03-01', 'startDate' => '2025-03-01', 'resumeDate' => $this->eFinancialYear()['startDate']]);
		$eAssetNext = $this->buildAsset(['description' => 'Commencée dans l\'exercice suivant', 'acquisitionDate' => '2027-01-10', 'startDate' => '2027-01-10']);
		$eAssetLand = $this->buildAsset(['description' => 'Terrain'] + $this->land());

		$this->closeMeanwhile();

		$this->assertEquals('asset\\Asset::startDate.closed', $this->getRefusal(fn() => AssetLib::create($eAssetStarted)), 'mise en service dans l\'exercice clos, sans reprise');
		$this->assertEquals('asset\\Asset::resumeDate.notOpen', $this->getRefusal(fn() => AssetLib::create($eAssetResumed)), 'reprise au premier jour de l\'exercice clos');
		$this->assertEquals(NULL, $this->getRefusal(fn() => AssetLib::create($eAssetNext)), 'mise en service dans l\'exercice suivant, ouvert');
		$this->assertEquals(NULL, $this->getRefusal(fn() => AssetLib::create($eAssetLand)), 'un terrain, que la clôture ne dote pas');

		$this->assertEquals([0, 0, 1, 1], array_map($this->countByDescription(...), [$eAssetStarted, $eAssetResumed, $eAssetNext, $eAssetLand]), 'seules les deux fiches acceptées sont enregistrées');

	}

	/** Le virement d'une mise en service est écrit à la date d'acquisition, que la clôture a fermée. */
	public function testCommissioningIsJudgedAgain(): void {

		if($this->requireClosing() === FALSE) {
			return;
		}

		$eAssetInProgress = new Asset([
			'accountNumber' => '2313',
			'accountLabel' => '23130000',
			'value' => 1200.0,
			'residualValue' => 0.0,
			'description' => 'Hangar en construction',
			'economicMode' => Asset::WITHOUT,
			'fiscalMode' => Asset::WITHOUT,
			'isExcess' => FALSE,
			'isGrant' => FALSE,
			'acquisitionVat' => FALSE,
			'status' => Asset::WAITING,
			'createdBy' => $this->getUser(),
		]);

		// Sans build() : le formulaire ne crée une immobilisation en cours que depuis l'écriture qui la paie, que le cas ne lit pas
		Asset::model()->insert($eAssetInProgress);

		$eAsset = $this->buildAsset(['description' => 'Hangar']);
		$eAsset['eAssetInProgress'] = $eAssetInProgress;

		$this->closeMeanwhile();

		$this->assertEquals('asset\\Asset::acquisitionDate.closed', $this->getRefusal(fn() => AssetLib::create($eAsset)), 'l\'acquisition tombe dans l\'exercice clos');
		$this->assertEquals([0, Asset::WAITING], [$this->countByDescription($eAsset), AssetLib::getById($eAssetInProgress['id'])['status']], 'rien n\'est écrit, et l\'immobilisation reste en cours');

	}

	/** Le fichier entier est refusé, chaque ligne par la règle de sa date. */
	public function testImportIsJudgedAgain(): void {

		if($this->requireClosing() === FALSE) {
			return;
		}

		$eFinancialYear = $this->eFinancialYear();
		$lines = [
			$this->line(['description' => 'Ligne commencée', 'acquisitionDate' => '2026-03-01', 'startDate' => '2026-03-01']),
			$this->line(['description' => 'Ligne reprise', 'acquisitionDate' => '2025-03-01', 'startDate' => '2025-03-01', 'economicAmortization' => 1000.0]),
		];
		$count = fn() => Asset::model()->whereDescription('IN', array_column($lines, 'description'))->count();

		// Ce que la page du dépôt pose avant l'import (`page/csv.p.php`) : `build()` y lit la tenue de l'exercice
		\structure\Structure::getConnected()['eFinancialYear'] = $eFinancialYear;

		$this->assertEquals(NULL, $this->getRefusal(fn() => CsvLib::importAssets($eFinancialYear, $lines)), 'l\'exercice ouvert, le fichier passe');
		$this->assertEquals(2, $count(), 'avec ses deux fiches');

		$this->closeMeanwhile();

		$fw = new \FailWatch();

		$this->assertTrue($this->getRefusal(fn() => CsvLib::importAssets($eFinancialYear, $lines)) !== NULL, 'l\'exercice clos entre-temps, le fichier est refusé');
		$this->assertEquals(['Asset::startDate.closed', 'Asset::resumeDate.notOpen'], array_column($fw->get(), 1), 'une ligne par sa mise en service, l\'autre par sa reprise');
		$this->assertEquals(2, $count(), 'et aucune fiche ne s\'ajoute');

	}

	/** Le mouvement refusé laisse celui que la clôture a doté, que l'enregistrement aurait remplacé. */
	public function testDepreciationAndRecoveryAreJudgedAgain(): void {

		if($this->requireClosing() === FALSE) {
			return;
		}

		$eFinancialYear = $this->eFinancialYear();
		$eAsset = $this->createAsset(input: ['value' => 10000.0]);

		$this->assertEquals(NULL, $this->getRefusal(fn() => DepreciationLib::create($this->movement($eAsset, $eFinancialYear, Depreciation::DOTATION, 1500.0))), 'l\'exercice ouvert, la dépréciation passe');

		$this->closeMeanwhile();

		$this->assertEquals(\NotExpectedAction::class, $this->getRefusal(fn() => DepreciationLib::create($this->movement($eAsset, $eFinancialYear, Depreciation::DOTATION, 900.0))), 'une dépréciation de l\'exercice clos');
		$this->assertEquals(\NotExpectedAction::class, $this->getRefusal(fn() => DepreciationLib::create($this->movement($eAsset, $eFinancialYear, Depreciation::RECOVERY, 700.0))), 'comme une reprise');

		$movements = Depreciation::model()
			->select(['way', 'amount'])
			->whereAsset($eAsset)
			->getCollection()
			->makeArray(fn(Depreciation $e) => [$e['way'], (float)$e['amount']]);

		$this->assertEquals([[Depreciation::DOTATION, 1500.0]], $movements, 'la première reste seule');

	}

	/** La clôture a pu finir d'amortir le bien, ou solder la subvention : l'affectation ne lie plus rien. */
	public function testAllocationIsJudgedAgain(): void {

		if($this->requireClosing() === FALSE) {
			return;
		}

		$eAssetGrant = $this->createGrant();
		$eAsset = $this->createAsset(input: ['value' => 8000.0]);
		$eAssetEnded = $this->createAsset(input: ['value' => 8000.0]);

		// Ce que la clôture laisse sur la dernière annuité d'un bien (`AmortizationLib::amortize()`)
		Asset::model()->update($eAssetEnded, ['status' => Asset::ENDED]);

		$this->assertEquals('asset\\Allocation::asset.check', $this->getRefusal(fn() => $this->allocate($eAssetGrant, $eAssetEnded, 2000.0)), 'un bien entièrement amorti par la clôture');
		$this->assertEquals(NULL, $this->getRefusal(fn() => $this->allocate($eAssetGrant, $eAsset, 2000.0)), 'un bien encore en cours');

		Asset::model()->update($eAssetGrant, ['status' => Asset::ENDED]);

		$this->assertEquals('asset\\Allocation::grant.check', $this->getRefusal(fn() => $this->allocate($eAssetGrant, $eAsset, 1000.0)), 'une subvention soldée par la clôture');
		$this->assertEquals([2000.0], $this->getAllocated($eAssetGrant), 'seule l\'affectation acceptée est enregistrée');

	}

	/** La reprise de la clôture a été calculée au rythme du bien rattaché : le lien reste. */
	public function testAllocationDeletionIsJudgedAgain(): void {

		if($this->requireClosing() === FALSE) {
			return;
		}

		$eAssetGrant = $this->createGrant();
		$eAllocation = $this->allocate($eAssetGrant, $this->createAsset(input: ['value' => 8000.0]), 2000.0);
		$eAllocationFree = $this->allocate($this->createGrant(), $this->createAsset(input: ['value' => 8000.0]), 3000.0);

		$this->assertEquals(NULL, $this->getRefusal(fn() => AllocationLib::deleteUnderLock(AllocationLib::getById($eAllocationFree['id']))), 'avant toute reprise, le rattachement est supprimé');
		$this->assertTrue(AllocationLib::getById($eAllocationFree['id'])->empty(), 'il n\'existe plus');

		$eAllocationRead = AllocationLib::getById($eAllocation['id']);

		AssetLib::amortizeAll($this->eFinancialYear());

		$this->assertTrue(AssetLib::hasAmortization($eAssetGrant), 'contrôle du décor, la clôture a repris la subvention');
		$this->assertEquals(\NotExpectedAction::class, $this->getRefusal(fn() => AllocationLib::deleteUnderLock($eAllocationRead)), 'lu avant la clôture, il est refusé');
		$this->assertEquals([2000.0], $this->getAllocated($eAssetGrant), 'et reste');

	}

	/** La dotation de la clôture resterait au journal sans sa fiche. */
	public function testDeletionIsJudgedAgain(): void {

		if($this->requireClosing() === FALSE) {
			return;
		}

		$eAsset = $this->createAsset();
		$eAssetFree = $this->createAsset();

		$this->assertEquals(NULL, $this->getRefusal(fn() => AssetLib::deleteUnderLock($eAssetFree)), 'sans dotation, la fiche est supprimée');
		$this->assertTrue(AssetLib::getById($eAssetFree['id'])->empty(), 'elle n\'existe plus');

		$eAssetRead = AssetLib::getById($eAsset['id']);

		AssetLib::amortizeAll($this->eFinancialYear());

		$this->assertTrue(AssetLib::hasAmortization($eAsset), 'contrôle du décor, la clôture a doté la fiche');
		$this->assertEquals('asset\\Asset::update.frozen', $this->getRefusal(fn() => AssetLib::deleteUnderLock($eAssetRead)), 'lue avant la clôture, elle est refusée');
		$this->assertTrue(AssetLib::getById($eAsset['id'])->notEmpty() and AssetLib::hasAmortization($eAsset), 'et reste avec sa dotation');

	}

	/** Chaque geste prend tous les exercices avant toute lecture simple, qui figerait la transaction sur l'état d'avant la clôture. */
	public function testEachGestureLocksTheFinancialYearsFirst(): void {

		if($this->requireClosing() === FALSE) {
			return;
		}

		$eAsset = $this->createAsset(input: ['value' => 10000.0]);
		$eAssetGrant = $this->createGrant();
		$eAllocation = $this->allocate($eAssetGrant, $eAsset, 500.0);

		$eAssetBuilt = $this->buildAsset();
		$eAssetOther = $this->createAsset(input: ['value' => 9000.0]);
		$eFinancialYear = $this->eFinancialYear();
		$eDepreciation = $this->movement($eAsset, $eFinancialYear, Depreciation::DOTATION, 1500.0);
		$eDepreciationRecovery = $this->movement($eAsset, $eFinancialYear, Depreciation::RECOVERY, 200.0);
		$line = $this->line(['description' => 'Ligne', 'acquisitionDate' => '2026-03-01', 'startDate' => '2026-03-01']);

		$gestures = [
			'création' => fn() => AssetLib::create($eAssetBuilt),
			'import' => fn() => CsvLib::importAssets($eFinancialYear, [$line]),
			'dépréciation' => fn() => DepreciationLib::create($eDepreciation),
			'affectation' => fn() => AllocationLib::create(new Allocation(['grant' => $eAssetGrant, 'asset' => $eAssetOther, 'amount' => 700.0, 'createdBy' => $this->getUser()])),
			'reprise' => fn() => DepreciationLib::create($eDepreciationRecovery),
			'suppression d\'une affectation' => fn() => AllocationLib::deleteUnderLock($eAllocation),
			'modification d\'une fiche' => fn() => AssetLib::updateAll($eAssetOther, ['value']),
			'suppression d\'une fiche' => fn() => AssetLib::deleteUnderLock($eAssetOther),
		];

		foreach($gestures as $gesture => $write) {

			// Rien n'a encore lu la liste des exercices : c'est alors qu'une lecture simple passerait devant le verrou
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$selects = array_values(array_filter(
				\Database::capture($write),
				fn(string $query) => preg_match('/^\s*SELECT\b/i', $query) === 1
			));

			$this->assertEquals(0, $this->findLockOn($selects, \financialYear\FinancialYear::model()), $gesture.' : les exercices, avant toute autre lecture ('.$selects[0].')');
			$this->assertEquals([1, 0], [preg_match('/ORDER BY\s+[`m1.]*id`?(\s+ASC)?\s/i', $selects[0]), preg_match('/ WHERE /i', $selects[0])], $gesture.' : tous, par identifiant croissant');

		}

	}

	/** Les pages suppriment par la méthode qui attend la clôture. */
	public function testThePagesDeleteUnderTheLock(): void {

		if($this->requireClosing() === FALSE) {
			return;
		}

		$eAsset = $this->createAsset(input: ['value' => 8000.0]);
		$eAllocation = $this->allocate($this->createGrant(), $eAsset, 500.0);

		foreach([
			['asset/allocation', $eAllocation],
			['asset/index', $eAsset],
		] as [$page, $e]) {

			$thrown = NULL;

			$queries = \Database::capture(function() use($page, $e, &$thrown) {
				$thrown = $this->replayPage($page, 'doDelete', 'POST', $this->getUser(), ['id' => (string)$e['id'], 'structure' => (string)static::STRUCTURE]);
			});

			$this->assertTrue($thrown instanceof \ReloadAction, $page.' : la page répond ('.$this->describeThrown($thrown).')');
			$this->assertTrue($this->findLockOn($queries, \financialYear\FinancialYear::model()) !== NULL, $page.' : les exercices sont verrouillés');

		}

		$this->assertTrue(AllocationLib::getById($eAllocation['id'])->empty() and AssetLib::getById($eAsset['id'])->empty(), 'les deux sont supprimés');

	}

	private function requireClosing(): bool {

		return (
			$this->requireDecor() and
			$this->assertDecorPresent($this->findFinancialYearByYear('2025')->notEmpty() and $this->findFinancialYearByYear('2025')->isClosed(), 'l\'exercice 2025 clos sur la structure '.static::STRUCTURE) and
			$this->assertDecorPresent(\financialYear\FinancialYearLib::getOpenFinancialYearByDate('2027-02-01')->notEmpty(), 'un exercice ouvert au 01/02/2027 sur la structure '.static::STRUCTURE)
		);

	}

	/** La clôture concurrente, sans le Lib, qui viderait la mémoire de ce processus : seul compte ici l'exercice validé. */
	private function closeMeanwhile(): void {

		$eFinancialYear = $this->eFinancialYear();

		// La page l'a lu avant la clôture : un geste précédent du cas a pu vider cette mémoire
		\financialYear\FinancialYearLib::getOpenFinancialYears();

		\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2027-01-15']);

		$this->assertTrue(in_array($eFinancialYear['id'], \financialYear\FinancialYearLib::getOpenFinancialYears()->getIds()), 'contrôle du décor, la page a lu l\'exercice encore ouvert');

	}

	private function buildAsset(array $input = []): Asset {

		return self::buildAssetForm($this->eFinancialYear(), $input);

	}

	private function land(): array {

		return ['accountNumber' => '211', 'accountLabel' => '21100000', 'economicMode' => Asset::WITHOUT, 'economicDuration' => NULL, 'fiscalMode' => Asset::WITHOUT, 'fiscalDuration' => NULL];

	}

	/** Une ligne telle que le dépôt la range : linéaire sur cinq ans des deux côtés. */
	private function line(array $values): array {

		$eAccount = \account\Account::model()
			->select(['id', 'class'])
			->whereClass('LIKE', '215%')
			->whereFinancialYear($this->eFinancialYear())
			->sort(['id' => SORT_ASC])
			->get();

		$this->assertDecorPresent($eAccount->notEmpty(), 'un compte 215 au plan de l\'exercice');

		return $values + [
			'accountId' => $eAccount['id'],
			'account' => $eAccount['class'],
			'value' => 9000.0,
			'residualValue' => 0.0,
			'economicMode' => Asset::LINEAR,
			'economicDuration' => 60,
			'fiscalMode' => Asset::LINEAR,
			'fiscalDuration' => 60,
			'economicAmortization' => 0.0,
			'excessAmortization' => 0.0,
		];

	}

	private function movement(Asset $eAsset, \financialYear\FinancialYear $eFinancialYear, string $way, float $amount): Depreciation {

		// Sans build() : le formulaire borne le montant par la valeur à la clôture, que la page pose sur la fiche
		return new Depreciation([
			'asset' => AssetLib::getById($eAsset['id']),
			'financialYear' => $eFinancialYear,
			'amount' => $amount,
			'way' => $way,
			'type' => Depreciation::NORMAL,
			'reason' => 'Décor',
		]);

	}

	private function createGrant(): Asset {

		$eAssetGrant = new Asset([
			'accountNumber' => '131',
			'accountLabel' => \account\AccountLabelLib::pad('131'),
			'value' => 10000.0,
			'residualValue' => 0.0,
			'description' => 'Subvention du tracteur',
			'economicMode' => Asset::LINEAR,
			'economicDuration' => 60,
			'fiscalMode' => Asset::LINEAR,
			'fiscalDuration' => 60,
			'isExcess' => FALSE,
			'excessAmortization' => 0.0,
			'excessRecovery' => 0.0,
			'economicAmortization' => 0.0,
			'isGrant' => TRUE,
			'acquisitionVat' => FALSE,
			'acquisitionDate' => $this->eFinancialYear()['startDate'],
			'startDate' => $this->eFinancialYear()['startDate'],
			'status' => Asset::ONGOING,
			'createdBy' => $this->getUser(),
		]);

		// Sans build() : le formulaire de création ne saisit pas de subvention, le test la pose entière.
		AssetLib::create($eAssetGrant);

		return AssetLib::getById($eAssetGrant['id']);

	}

	private function allocate(Asset $eAssetGrant, Asset $eAsset, float $amount): Allocation {

		$eAllocation = new Allocation([
			'grant' => $eAssetGrant,
			'asset' => $eAsset,
			'amount' => $amount,
			'createdBy' => $this->getUser(),
		]);

		AllocationLib::create($eAllocation);

		return AllocationLib::getById($eAllocation['id']);

	}

	private function getAllocated(Asset $eAssetGrant): array {

		return array_map(floatval(...), Allocation::model()
			->whereGrant($eAssetGrant)
			->sort(['id' => SORT_ASC])
			->getColumn('amount'));

	}

	private function countByDescription(Asset $eAsset): int {

		return Asset::model()
			->whereDescription($eAsset['description'])
			->count();

	}

}
?>
