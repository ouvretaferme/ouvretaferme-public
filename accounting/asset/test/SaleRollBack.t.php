<?php
namespace asset;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');

/**
 * Les refus d'une sortie ou d'une vente d'immobilisation, dont ceux de deux gestes lancés ensemble sur la même fiche.
 *
 * Deux tombent après une première écriture, l'affectation de subvention et le taux de TVA, que `disposeFromInput()` et
 * `sell()` défont par `rollBack()`. Les autres précèdent toute écriture : la fiche relue y dit que le refus n'écrit rien,
 * et non qu'il annule. La fiche du décor survit au `rollBack()` (`openTestTransaction()`, `framework/core/Module.php`).
 *
 * Lancement : dev/test package=asset file=SaleRollBack
 */
class SaleRollBackTest extends SaleFixtureTest {

	use \structure\PageReplayFixture;

	private const FAIL_MISSING = 'asset\\Asset::vatRate.missing';

	/** L'affectation de subvention, écrite avant la sortie, est la seule écriture qui précède le refus. */
	public function testUnknownDeductionRefusesAnEmptyRateAndKeepsNoAllocation(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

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

		$eAsset = $this->createAsset(acquisitionVat: NULL);
		$before = $this->readDisposal($eAsset);

		$this->assertEquals(self::FAIL_MISSING, $this->getRefusal(fn() => AssetLib::disposeFromInput($eAsset, $this->input([
			'vatRate' => '',
			'grant' => (string)$eAssetGrant['id'],
			'grantAmount' => '500',
		]), sale: TRUE)), 'TVA de l\'achat inconnue : le taux vide est refusé');

		$this->assertEquals(0, Allocation::model()->whereAsset($eAsset)->count(), 'aucune affectation ne survit au refus');
		$this->assertTrue(AssetLib::getDisposalProducts($eAsset)->empty(), 'ni écriture de vente');
		$this->assertEquals($before, $this->readDisposal($eAsset), 'la fiche reste comme avant le refus');

	}

	public function testSaleFromTheRecordRefusesAnEmptyRate(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eAsset = $this->createAsset(acquisitionVat: NULL);

		AssetLib::disposeFromInput($eAsset, $this->input(), sale: FALSE);

		$this->assertEquals(self::FAIL_MISSING, $this->getRefusal(fn() => AssetLib::sell(AssetLib::getById($eAsset['id']), ['vatRate' => ''])), 'depuis la fiche aussi, le taux vide est refusé');
		$this->assertTrue(AssetLib::getDisposalProducts($eAsset)->empty(), 'rien n\'est écrit');

	}

	/**
	 * Un incorporel dont la TVA d'achat n'a pas été déduite ne reçoit plus 0 d'office : sa cession est
	 * une prestation de services, taxable dès que le cédant est assujetti (articles L211-33 et L211-47 du CIBS), et le taux
	 * vide est refusé comme pour toute vente d'une structure assujettie (décision du 08/10).
	 */
	public function testIntangibleNotDeductedRefusesAnEmptyRate(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eAsset = $this->createAsset(acquisitionVat: FALSE, input: [
			'accountNumber' => '205',
			'accountLabel' => '20500000',
			'description' => 'Licence vendue',
		]);

		AssetLib::disposeFromInput($eAsset, $this->input(), sale: FALSE);

		$this->assertEquals(self::FAIL_MISSING, $this->getRefusal(fn() => AssetLib::sell(AssetLib::getById($eAsset['id']), ['vatRate' => ''])), 'incorporel sans TVA déduite : le taux vide est refusé');
		$this->assertTrue(AssetLib::getDisposalProducts($eAsset)->empty(), 'rien n\'est écrit');

	}

	/** Le seul refus de `sell()` qui tombe après l'écriture du taux : celui de `writeSale()`. */
	public function testSaleFromTheRecordRefusedByWriteSaleKeepsNoRate(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYearClosed = $this->findFinancialYearByYear('2025');

		if($this->assertDecorPresent($eFinancialYearClosed->notEmpty() and $eFinancialYearClosed->isClosed(), 'l\'exercice 2025 clos sur la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		$eAsset = $this->createAsset();

		AssetLib::disposeFromInput($eAsset, $this->input(), sale: FALSE);

		// Une cession sur un exercice déjà clos ne se saisit plus par le panneau, dont la date est bornée
		// à l'exercice ouvert : la date se pose donc en base, sur une fiche déjà sortie.
		Asset::model()->update($eAsset, ['endedDate' => '2025-06-30']);

		$before = $this->readDisposal($eAsset);

		$this->assertEquals(\NotExpectedAction::class, $this->getRefusal(fn() => AssetLib::sell(AssetLib::getById($eAsset['id']), ['vatRate' => (string)self::VAT_RATE])), 'exercice clos : writeSale() refuse après l\'écriture du taux');
		$this->assertEquals($before, $this->readDisposal($eAsset), 'le taux ne survit pas au refus');

	}

	/**
	 * Deux sorties de la même fiche lancées ensemble : la page juge `acceptDispose()` sur la fiche lue avant la
	 * transaction, et les deux requêtes passent. Le cas rejoue l'entrelacement sur une seule connexion : la fiche
	 * est lue, la première écriture passe, puis la fiche lue avant est écrite de nouveau, comme le ferait la seconde
	 * requête après avoir attendu le COMMIT de la première. Une lecture simple voit aussi ce qui vient d'être écrit :
	 * le cas prouve que la garde relit avant d'écrire, pas qu'elle attend le verrou.
	 */
	public function testDisposedMeanwhile(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eAsset = $this->createAsset();
		$eAssetRead = AssetLib::getById($eAsset['id']);

		AssetLib::disposeFromInput(AssetLib::getById($eAsset['id']), $this->input(), sale: FALSE);

		$countOperations = $this->countDisposalOperations($eAsset);
		$before = $this->readDisposal($eAsset);

		$this->assertTrue($countOperations > 0, 'la première sortie écrit ses écritures');

		$this->assertEquals('asset\\Asset::disposed.already', $this->getRefusal(fn() => AssetLib::disposeFromInput($eAssetRead, $this->input(), sale: FALSE)), 'la seconde sortie, lue avant la première, est refusée');
		$this->assertEquals([$countOperations, $before], [$this->countDisposalOperations($eAsset), $this->readDisposal($eAsset)], 'la première sortie reste seule écrite');

	}

	/** Le même refus depuis la page : l'envoi d'un panneau resté ouvert lit un message, et non une page introuvable. */
	public function testDisposedMeanwhileFromThePage(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eAsset = $this->createAsset();

		AssetLib::disposeFromInput(AssetLib::getById($eAsset['id']), $this->input(), sale: FALSE);

		// Avec la vente cochée, que la page juge avant d'appeler le Lib
		$thrown = $this->replayPage('asset/index', 'doDispose', 'POST', $this->getUser(), ['id' => (string)$eAsset['id'], 'structure' => (string)static::STRUCTURE, 'saleOperation' => '1'] + $this->input());

		$this->assertTrue($thrown instanceof \FailAction, 'la page répond par un message ('.$this->describeThrown($thrown).')');
		$this->assertEquals('asset\\Asset::disposed.already', $thrown instanceof \FailAction ? new \ReflectionProperty(\FailAction::class, 'fail')->getValue($thrown) : NULL);

	}

	/** Une part cédée qui ne vaut rien se refuse par un message, et rien n'est écrit. */
	public function testDisposedValueWithoutAmount(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eAsset = $this->createAsset();
		$before = $this->readDisposal($eAsset);

		$this->assertEquals(NULL, AssetLib::getDisposedValue($eAsset, ['disposedValue' => '']), 'vide : la fiche entière');

		foreach(['0', '-100', '0.004'] as $disposedValue) {
			$this->assertEquals('asset\\Asset::disposedValue.check', $this->getRefusal(fn() => AssetLib::getDisposedValue($eAsset, ['disposedValue' => $disposedValue])), 'part de '.$disposedValue);
		}

		$this->assertEquals('asset\\Asset::disposedValue.check', $this->getRefusal(fn() => AssetLib::disposeFromInput(AssetLib::getById($eAsset['id']), $this->input(['disposedValue' => '0']), sale: FALSE)), 'à l\'enregistrement');
		$this->assertEquals($before, $this->readDisposal($eAsset), 'la fiche n\'est pas sortie');

	}

	/** La fiche dotée par une clôture passée entre l'ouverture du formulaire et son envoi garde la valeur que la dotation a lue. */
	public function testUpdatedAfterTheClosing(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eAsset = $this->createAsset();

		$eAssetRead = AssetLib::getById($eAsset['id']);
		$eAssetRead['value'] = 9000.0;
		AssetLib::updateAll($eAssetRead, ['value']);
		$this->assertEquals(9000.0, AssetLib::getById($eAsset['id'])['value'], 'sans dotation, la fiche se modifie');

		$eAssetRead = AssetLib::getById($eAsset['id']);

		AssetLib::amortizeAll($this->eFinancialYear());
		$this->assertTrue(AssetLib::hasAmortization($eAsset), 'la clôture a doté la fiche');

		$eAssetRead['value'] = 500.0;
		$this->assertEquals('asset\\Asset::update.frozen', $this->getRefusal(fn() => AssetLib::updateAll($eAssetRead, ['value'])), 'la modification lue avant est refusée');
		$this->assertEquals(9000.0, AssetLib::getById($eAsset['id'])['value'], 'et la valeur reste');

	}

	/** La page et l'API tiennent les exercices dans le même ordre : dans deux ordres, elles pourraient s'attendre l'une l'autre. */
	public function testFinancialYearsAreLockedInTheSameOrder(): void {

		$lockBefore = new \ReflectionMethod(Asset_0_1betaApi::class, 'getLockBefore')
			->invoke(new \ReflectionClass(Asset_0_1betaApi::class)->newInstanceWithoutConstructor(), new Asset());

		$ids = array_map(fn(\financialYear\FinancialYear $e) => $e['id'], $lockBefore);
		$sorted = $ids;
		sort($sorted);

		$this->assertTrue(count($ids) > 1, 'plusieurs exercices');
		$this->assertEquals($sorted, $ids, 'API : par identifiant croissant');

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eAsset = $this->createAsset();

		$queries = \Database::capture(fn() => AssetLib::updateAll(AssetLib::getById($eAsset['id']), ['value']));
		$lock = $this->findLockOn($queries, \financialYear\FinancialYear::model());

		if($this->assertTrue($lock !== NULL, 'page : les exercices sont verrouillés')) {
			$this->assertEquals(1, preg_match('/ORDER BY\s+[`m1.]*id`?(\s+ASC)?\s/i', $queries[$lock]), 'page : par identifiant croissant ('.$queries[$lock].')');
		}

	}

	/**
	 * La sortie attend une clôture en cours avant toute lecture : une lecture simple passée devant le verrou des exercices
	 * figerait les dotations d'avant la clôture, et la fiche verrouillée devant lui croiserait l'ordre de la clôture.
	 */
	public function testTheDisposalLocksTheFinancialYearsFirst(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eAsset = $this->createAsset();
		$input = $this->input();

		// Rien n'a encore lu la liste des exercices : c'est alors qu'une lecture simple passerait devant le verrou
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$selects = array_values(array_filter(
			\Database::capture(fn() => AssetLib::disposeFromInput($eAsset, $input, sale: FALSE)),
			fn(string $query) => preg_match('/^\s*SELECT\b/i', $query) === 1
		));

		$this->assertEquals(0, $this->findLockOn($selects, \financialYear\FinancialYear::model()), 'les exercices, avant toute autre lecture ('.$selects[0].')');
		$this->assertEquals(1, preg_match('/ORDER BY\s+[`m1.]*id`?(\s+ASC)?\s/i', $selects[0]), 'par identifiant croissant ('.$selects[0].')');
		$this->assertEquals(1, $this->findLockOn($selects, Asset::model()), 'puis la fiche ('.$selects[1].')');

	}

	/** Deux ventes de la même fiche lancées ensemble, que la page juge par `acceptSale()`, rejouées comme deux sorties. */
	public function testSoldMeanwhile(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eAsset = $this->createAsset();

		AssetLib::disposeFromInput($eAsset, $this->input(), sale: FALSE);

		$eAssetRead = AssetLib::getById($eAsset['id']);

		AssetLib::sell(AssetLib::getById($eAsset['id']), ['vatRate' => (string)self::VAT_RATE]);

		$this->assertEquals(1, AssetLib::getDisposalProducts($eAsset)->count(), 'la première vente écrit son produit');

		$this->assertEquals('asset\\Asset::sold.already', $this->getRefusal(fn() => AssetLib::sell($eAssetRead, ['vatRate' => (string)self::VAT_RATE])), 'la seconde vente, lue avant la première, est refusée');
		$this->assertEquals(1, AssetLib::getDisposalProducts($eAsset)->count(), 'la première vente reste seule écrite');

	}

	/** Ce qu'une sortie ou une vente écrit sur la fiche. */
	private function readDisposal(Asset $eAsset): array {

		return Asset::model()
			->select(['status', 'endedDate', 'vatRate'])
			->whereId($eAsset['id'])
			->get()
			->getArrayCopy();

	}

	private function countDisposalOperations(Asset $eAsset): int {

		return \journal\OperationAsset::model()
			->whereAsset($eAsset)
			->whereMode(\journal\OperationAsset::DISPOSAL)
			->count();

	}

}
?>
