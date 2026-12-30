<?php
namespace asset;

/**
 * Une sortie ne se date pas dans un exercice déjà clôturé une fois, même rouvert (chantier cession-immo,
 * lot L22). La clôture a écrit les dotations, les dépréciations et les états de l'exercice sans la sortie,
 * et la réouverture ne change que son statut : la sortie y doterait une seconde fois la même période, et
 * laisserait faux les états déjà produits, y compris pour un terrain ou un titre qui n'a pas de dotation.
 * L'exercice clôturé une fois se reconnaît à sa `closeDate`, que la réouverture laisse en place
 * (`FinancialYearLib::countClosings()`).
 *
 * La clôture est jouée par `AmortizationLib::amortize()` sur la seule fiche du cas, comme
 * `AssetLib::amortizeAll()` la joue sur chacune, puis par la `closeDate` de l'exercice, posée à la main.
 *
 * Le contrôle de clôture d'un exercice rouvert nomme l'exercice qui recevra la sortie de ses biens vendus encore au
 * bilan (lot L23), le même que celui où le panneau Céder se règle (`AssetLib::getFinancialYearForDisposal()`).
 *
 * Décor : F1, celui de `SaleFixtureTest`, exercices 2026 et 2027 ouverts et jamais clôturés.
 *
 * Lancement : dev/test package=asset file=DisposalClosedYear
 */
class DisposalClosedYearTest extends SaleFixtureTest {

	/** La date d'une clôture de 2026 déjà jouée, que la réouverture laisse sur l'exercice. */
	private const CLOSE_DATE = '2027-01-15';

	/** L'exercice dont le cas pose la date de clôture est mémoïsé par structure, au-delà de la transaction qui la défait. */
	public function tearDown(): void {

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		parent::tearDown();

	}

	public function testDisposalInTheYearOfTodayClosedOnceIsRefused(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setClock('2026-10-20 12:00:00');

		$this->assertRefusedAfterClosing();

	}

	public function testDisposalInAPreviousYearClosedOnceIsRefused(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		if($this->assertDecorPresent(\financialYear\FinancialYearLib::getOpenFinancialYearByDate('2027-02-01')->notEmpty(), 'un exercice ouvert au 01/02/2027 sur la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		$this->setClock('2027-02-01 12:00:00');

		$this->assertRefusedAfterClosing();

	}

	public function testLandInAYearClosedOnceIsRefused(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setClock('2027-02-01 12:00:00');

		$eAsset = $this->createAsset(input: ['accountNumber' => '211', 'accountLabel' => '21100000', 'economicMode' => Asset::WITHOUT, 'fiscalMode' => Asset::WITHOUT, 'description' => 'Terrain']);

		$this->setCloseDate(self::CLOSE_DATE);

		$this->assertEquals('asset\\Asset::endedDate.closed', $this->getRefusal(fn() => AssetLib::dispose(AssetLib::getById($eAsset['id']), $this->scrapInput(), simulate: FALSE)), 'un terrain, sans dotation, ne sort pas non plus dans un exercice clôturé une fois');

	}

	/**
	 * L'exercice 2026 clos pendant que la sortie attendait, le bien n'y étant pas doté : enregistré pendant les contrôles de
	 * la clôture, elle ne l'a pas vu. La page avait lu l'exercice ouvert, et la sortie datée de 2027 y écrirait sa dotation.
	 */
	public function testDisposalAfterAConcurrentClosingWritesNothingInTheClosedYear(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYearNext = $this->findFinancialYearByYear('2027');

		if($this->assertDecorPresent($eFinancialYearNext->notEmpty(), 'l\'exercice 2027 sur la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		$this->setClock('2027-02-01 12:00:00');

		$eFinancialYear = $this->eFinancialYear();
		$eAsset = $this->createAsset();
		$input = $this->scrapInput();
		$input['endedDate'] = '2027-01-20';

		// Les deux listes que la page garde en mémoire : celle où la sortie cherche les exercices à doter, et celle où une écriture
		// vérifie que le sien est ouvert
		$isOpen = fn() => (
			\financialYear\FinancialYearLib::getAll()->find(fn(\financialYear\FinancialYear $e) => $e->is($eFinancialYear), limit: 1)->hasClosed() === FALSE and
			in_array($eFinancialYear['id'], \financialYear\FinancialYearLib::getOpenFinancialYears()->getIds())
		);

		$this->assertTrue($isOpen(), 'contrôle du décor, la page a lu 2026 ouvert');

		// La clôture concurrente, sans le Lib, qui viderait la mémoire de ce processus : seul compte ici l'exercice validé
		\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => self::CLOSE_DATE]);

		$this->assertTrue($isOpen(), 'contrôle du décor, la mémoire le dit encore ouvert');

		$this->assertEquals(NULL, $this->getRefusal(fn() => AssetLib::disposeFromInput($eAsset, $input, sale: FALSE)), 'la sortie passe');

		$financialYears = Amortization::model()
			->select('financialYear')
			->whereAsset($eAsset)
			->whereType(Amortization::ECONOMIC)
			->getColumn('financialYear')
			->getIds();

		$this->assertTrue(in_array($eFinancialYearNext['id'], $financialYears), 'la sortie dote le bien sur l\'exercice de sa date');
		$this->assertFalse(in_array($eFinancialYear['id'], $financialYears), 'et pas sur l\'exercice clos');

		$this->assertEquals(0, \journal\Operation::model()
			->join(\journal\OperationAsset::model(), 'm1.id = m2.operation')
			->where('m2.asset', $eAsset)
			->where('m1.financialYear', $eFinancialYear)
			->count(), 'dont le journal ne reçoit aucune ligne');

	}

	public function testDisposalInAPreviousYearNeverClosedPasses(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setClock('2027-02-01 12:00:00');

		$eAsset = $this->createAsset();

		$this->assertEquals(NULL, $this->getRefusal(fn() => AssetLib::dispose(AssetLib::getById($eAsset['id']), $this->scrapInput(), simulate: FALSE)), 'jamais clôturé, l\'exercice précédent encore ouvert reçoit la sortie');
		$this->assertEquals(1, $this->countAmortizations($eAsset), 'qui écrit la seule dotation de l\'exercice');

	}

	public function testClosingCheckOfAYearNeverClosedNamesNoOtherYear(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->setClock('2026-10-20 12:00:00');

		$this->assertTrue(AssetLib::getDisposalReconciliation($this->eFinancialYear())['eFinancialYearDisposal']->empty(), 'jamais clôturé, l\'exercice contrôlé reçoit lui-même la sortie de ses biens');

	}

	public function testClosingCheckOfAYearClosedOnceNamesTheYearReceivingTheDisposal(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYearNext = $this->findFinancialYearByYear('2027');

		if($this->assertDecorPresent($eFinancialYearNext->notEmpty() and $eFinancialYearNext->hasClosed() === FALSE, 'l\'exercice 2027, ouvert et jamais clôturé, sur la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		$this->setClock('2026-10-20 12:00:00');

		$this->setCloseDate(self::CLOSE_DATE);

		$this->assertEquals($eFinancialYearNext['id'], AssetLib::getDisposalReconciliation($this->eFinancialYear())['eFinancialYearDisposal']['id'], 'clôturé une fois, l\'exercice contrôlé nomme le dernier ouvert jamais clôturé, celui où le panneau Céder se règle');
		$this->assertEquals($eFinancialYearNext['id'], AssetLib::getFinancialYearForDisposal($this->eFinancialYear())['id'], 'et le panneau, consulté depuis cet exercice, se règle sur le même');

	}

	public function testClosingCheckWithoutAYearReceivingTheDisposalNamesNone(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eFinancialYearNext = $this->findFinancialYearByYear('2027');

		if($this->assertDecorPresent($eFinancialYearNext->notEmpty(), 'l\'exercice 2027 sur la structure '.static::STRUCTURE) === FALSE) {
			return;
		}

		$this->setClock('2026-10-20 12:00:00');

		$this->setCloseDate(self::CLOSE_DATE);

		// Sans build() : comme setCloseDate(), seule la date de clôture de 2027 est lue
		\financialYear\FinancialYear::model()->update($eFinancialYearNext, ['closeDate' => self::CLOSE_DATE]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertTrue(AssetLib::getDisposalReconciliation($this->eFinancialYear())['eFinancialYearDisposal']->empty(), 'aucun exercice ouvert jamais clôturé, le contrôle n\'en nomme aucun et mène à la création du suivant');

	}

	private function assertRefusedAfterClosing(): void {

		$eAsset = $this->createAsset();

		$eJournalCode = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD_BILAN);
		AmortizationLib::amortize($this->eFinancialYear(), AssetLib::getById($eAsset['id']), endDate: NULL, eJournalCode: $eJournalCode, simulate: FALSE);

		if($this->assertDecorPresent($this->countAmortizations($eAsset) === 1, 'la dotation de clôture 2026 du tracteur') === FALSE) {
			return;
		}

		$this->setCloseDate(self::CLOSE_DATE);

		$this->assertEquals('asset\\Asset::endedDate.closed', $this->getRefusal(fn() => AssetLib::dispose(AssetLib::getById($eAsset['id']), $this->scrapInput(), simulate: FALSE)), 'une sortie datée dans un exercice clôturé puis rouvert est refusée, par un message rattaché au champ');
		$this->assertEquals(1, $this->countAmortizations($eAsset), 'et la fiche ne porte que la dotation de la clôture');

	}

	/** L'exercice 2026 du décor reste ouvert : il porte la date d'une clôture suivie d'une réouverture. */
	private function setCloseDate(string $closeDate): void {

		// Sans build() : la clôture et la réouverture passent par leurs écrans, qui écrivent les à-nouveaux et
		// les contrôles de fin d'exercice dont le cas n'a pas besoin. Seule la date de clôture est lue.
		\financialYear\FinancialYear::model()->update($this->eFinancialYear(), ['closeDate' => $closeDate]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** Les dotations économiques de la fiche sur l'exercice du décor, celles que la clôture et la sortie écrivent. */
	private function countAmortizations(Asset $eAsset): int {

		return Amortization::model()
			->whereAsset($eAsset)
			->whereFinancialYear($this->eFinancialYear())
			->whereType(Amortization::ECONOMIC)
			->count();

	}

	private function scrapInput(): array {

		return $this->input([
			'disposalReason' => Asset::SCRAPPING,
			'amountSold' => NULL,
			'vatRate' => NULL,
		]);

	}

}
?>
