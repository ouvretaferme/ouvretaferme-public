<?php
namespace cash;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Une opération de caisse n'entre pas dans un exercice clos, ni à la saisie ni par un changement de date.
 *
 * Défaut relevé le 21/12/2026 : un cahier validé moins loin que la fin d'un exercice clos y acceptait une opération. La
 * ligne ne se modifiait plus, ne se supprimait plus, et la comptabilité la refusait. La date est celle de la période
 * figée par la clôture (PCG, art. 1031-4).
 *
 * Un cahier se tient aussi sans comptabilité activée ou sans exercice : aucune date n'y est close, et la saisie, la
 * modification et la suppression y restent ouvertes.
 *
 * F1 porte 2024 et 2025 clos, 2026 ouvert, et aucun exercice en 2023. Le cahier du décor n'est jamais validé : seul
 * l'exercice peut refuser une date. L'API a son cas dans `CashApi`.
 *
 * Lancement : dev/test package=cash file=CashDateClosed
 */
class CashDateClosedTest extends RegisterFixtureTest {

	use \structure\PageReplayFixture;

	const DATE_OPEN = '2026-03-15';
	const DATE_CLOSED = '2025-12-15';
	const DATE_WITHOUT_FINANCIAL_YEAR = '2023-06-15';

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2026-11-20 10:00:00');
		$this->setAdminOnline();

		$this->assertDecorPresent($this->financialYearByYear('2025')->isClosed() and $this->financialYearByYear('2024')->isClosed(), 'F1 porte 2024 et 2025 clos');
		$this->assertDecorPresent($this->financialYearByYear('2026')->isClosed() === FALSE, 'et 2026 ouvert');
		$this->assertDecorPresent($this->findFinancialYearByYear('2023')->empty(), 'et aucun exercice en 2023');

	}

	/** Un réglage mémoïsé par structure survit au rollback. */
	public function tearDown(): void {

		parent::tearDown();

		\structure\FeatureLib::forget($this->eStructure);

	}

	protected function getMethod(): \payment\Method {
		return $this->once('method', fn() => \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CASH));
	}

	public function testAnEntryIsRefusedInAClosedFinancialYear(): void {

		$eRegister = $this->createRegisterOpen(100.0);

		$this->assertRefused($this->postCreate($eRegister, self::DATE_CLOSED), 'une saisie au 15/12/2025');
		$this->assertEquals([], $this->getDates($eRegister), 'rien n\'est écrit au cahier');

		$this->assertAccepted($this->postCreate($eRegister, self::DATE_OPEN), 'la même saisie au 15/03/2026');
		$this->assertAccepted($this->postCreate($eRegister, self::DATE_WITHOUT_FINANCIAL_YEAR), 'et à une date sans exercice');
		$this->assertEquals([self::DATE_WITHOUT_FINANCIAL_YEAR, self::DATE_OPEN], $this->getDates($eRegister), 'les deux sont écrites à leur date');

	}

	public function testALineDoesNotMoveIntoAClosedFinancialYear(): void {

		$eRegister = $this->createRegisterOpen(100.0);
		$eCash = $this->createCash($eRegister, self::DATE_OPEN);

		$this->assertRefused($this->postUpdate($eCash, self::DATE_CLOSED), 'un déplacement au 15/12/2025');
		$this->assertEquals([self::DATE_OPEN], $this->getDates($eRegister), 'la ligne garde sa date');

		$this->assertAccepted($this->postUpdate($eCash, '2026-04-02'), 'le déplacement dans l\'exercice ouvert');
		$this->assertEquals(['2026-04-02'], $this->getDates($eRegister), 'la ligne prend sa nouvelle date');

	}

	/** Le geste « corriger le solde » écrit une ligne d'écart à la date choisie. */
	public function testABalanceGapIsRefusedInAClosedFinancialYear(): void {

		$eRegister = $this->createRegisterOpen(100.0);

		$post = fn(string $date) => $this->replay('cash/cash', 'doUpdateBalance', ['id' => $eRegister['id'], 'balance' => '90', 'date' => $date, 'description' => 'Écart de comptage']);

		$this->assertRefused($post(self::DATE_CLOSED), 'un écart de caisse au 15/12/2025');
		$this->assertEquals([], $this->getDates($eRegister), 'rien n\'est écrit au cahier');

		$this->assertAccepted($post(self::DATE_OPEN), 'le même écart au 15/03/2026');
		$this->assertEquals([self::DATE_OPEN], $this->getDates($eRegister), 'il est écrit');

	}

	public function testTheBoundsAreTheDaysOfTheFinancialYear(): void {

		foreach(['2024-01-01', '2025-12-31'] as $date) {
			$this->assertTrue($this->build(Cash::BANK_MANUAL, $date)->has('Cash::date.closed'), $date.' est dans un exercice clos');
		}

		foreach(['2023-12-31', '2026-01-01'] as $date) {
			$this->assertTrue($this->build(Cash::BANK_MANUAL, $date)->ok(), $date.' n\'y est pas');
		}

	}

	/**
	 * Le message donne le premier jour après tous les exercices clos, même quand deux se suivent, et demande la mention de
	 * la date réelle, que le même article exige.
	 */
	public function testTheMessageGivesTheFirstDayNotClosedAndAsksForTheRealDate(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$this->setClosedRegime($accountingMode, $hasVat);

			$period = match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => 'd\'un exercice clos',
				\financialYear\FinancialYear::CASH_RECEIPTS => 'd\'une année close',
			};

			$this->assertEquals(
				[['Cash::date.closed', 'Le 10 juin 2024 fait partie '.$period.'. Choisissez une date à partir du 1er janvier 2026 et indiquez la vraie date dans le libellé.', 'date']],
				$this->build(Cash::BANK_MANUAL, '2024-06-10')->format(),
				$accountingMode
			);

		});

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** Les raccourcis de date du panneau de saisie n'offrent aucun jour que l'enregistrement refuserait. */
	public function testTheShortcutsSkipTheClosedFinancialYear(): void {

		$this->setClock('2026-01-03 10:00:00');

		$getShortcuts = function(string $closedAt): array {

			$eRegister = $this->createRegisterOpen(100.0);
			$eRegister['closedAt'] = $closedAt;
			$eRegister['isCashReceipts'] = FALSE;

			$body = new CashUi()->create(new Cash(['register' => $eRegister, 'source' => Cash::BANK_MANUAL, 'type' => Cash::DEBIT, 'date' => NULL, 'transaction' => new Transaction()]))->body;

			preg_match_all('/[?&;]date=(\d{4}-\d{2}-\d{2})/', $body, $matches);

			return $matches[1];

		};

		$this->assertEquals(['2026-01-03', '2026-01-02', '2026-01-01'], $getShortcuts('2025-10-31'), 'les jours de 2025, clos, ne sont pas offerts');
		$this->assertEquals(['2026-01-03'], $getShortcuts('2026-01-02'), 'ni les jours déjà validés');

		$this->deleteFinancialYears();

		$this->assertEquals(['2026-01-03', '2026-01-02', '2026-01-01', '2025-12-31', '2025-12-30', '2025-12-29', '2025-12-28'], $getShortcuts('2025-10-31'), 'sans exercice, les sept derniers jours');

	}

	/** Les bornes s'affichent pour une date à choisir, pas pour celle d'un mouvement du compte, qui peut être plus ancienne. */
	public function testAMovementOfTheAccountShowsNoBounds(): void {

		$getBounds = fn(Transaction $eTransaction) => (CashUi::p('date')->labelAfter)(new Cash([
			'register' => new Register(['closedAt' => '2025-10-31']),
			'transaction' => $eTransaction,
		]));

		$this->assertTrue(str_contains($getBounds(new Transaction()), '01/01/2026'), 'une saisie libre lit sa première date');
		$this->assertEquals('', $getBounds(new Transaction(['id' => 1])), 'un mouvement du compte n\'en lit aucune');

	}

	/** Les dates que l'écran propose ou nomme sautent l'exercice clos quand le cahier est validé moins loin que sa fin. */
	public function testTheFirstEntryDateSkipsTheClosedFinancialYear(): void {

		$getDate = fn(?string $closedAt) => new Register(['closedAt' => $closedAt])->getFirstEntryDate();

		$this->assertEquals('2026-01-01', $getDate('2025-10-31'), 'un cahier validé au 31/10/2025 se reprend au 01/01/2026');
		$this->assertEquals('2026-01-01', $getDate('2025-12-31'), 'validé au 31/12/2025, de même');
		$this->assertEquals('2026-04-01', $getDate('2026-03-31'), 'validé dans l\'exercice ouvert, au lendemain');
		$this->assertEquals(NULL, $getDate(NULL), 'jamais validé, aucune date');
		$this->assertEquals('2025-11-01', new Register(['closedAt' => '2025-10-31'])->getFirstOpenDate(), 'l\'import garde le premier jour ouvert du cahier');

		$this->deleteFinancialYears();

		$this->assertEquals('2025-11-01', $getDate('2025-10-31'), 'sans exercice, le lendemain de la validation');

	}

	public function testEverySourceTypedByHandIsRefusedInEveryRegime(): void {

		$sources = [Cash::PRIVATE, Cash::BANK_MANUAL, Cash::BUY_MANUAL, Cash::SELL_MANUAL, Cash::OTHER, Cash::BALANCE];

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use ($sources) {

			$this->setClosedRegime($accountingMode, $hasVat);

			foreach($sources as $source) {

				$label = $source.', '.$accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

				$this->assertTrue($this->build($source, self::DATE_CLOSED)->has('Cash::date.closed'), $label.' : refusée au 15/12/2025');
				$this->assertFalse($this->build($source, self::DATE_OPEN)->has('Cash::date.closed'), $label.' : pas au 15/03/2026');

			}

		});

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** Le solde initial marque le point de départ du cahier, il n'est pas une opération de l'exercice. */
	public function testAnInitialBalanceStaysAccepted(): void {
		$this->assertTrue($this->build(Cash::INITIAL, self::DATE_CLOSED)->ok(), 'un cahier s\'ouvre encore au 15/12/2025');
	}

	/** La date d'un mouvement du compte ne se choisit pas : la refuser laisserait la transaction sans issue. */
	public function testAMovementOfTheAccountKeepsItsDate(): void {

		$this->assertTrue($this->build(Cash::BANK_MANUAL, self::DATE_CLOSED, ['transaction' => new Transaction(['id' => 1])])->ok(), 'un mouvement du 15/12/2025 se saisit à sa date');
		$this->assertTrue($this->build(Cash::BANK_MANUAL, self::DATE_CLOSED, ['transaction' => new Transaction()])->has('Cash::date.closed'), 'une saisie libre non');

	}

	/** Une ligne d'un exercice clos garde son état d'avant : ni modifiable ni supprimable. */
	public function testALineAlreadyInAClosedFinancialYearStaysFrozen(): void {

		$eRegister = $this->createRegisterOpen(100.0);
		$eCash = $this->createCash($eRegister, self::DATE_CLOSED);

		$this->assertFailNamed('Cash::updateStale', $this->postUpdate($eCash, self::DATE_OPEN), 'sa modification');
		$this->assertFailNamed('Cash::deleteStale', $this->postDelete($eCash), 'sa suppression');
		$this->assertEquals([self::DATE_CLOSED], $this->getDates($eRegister), 'elle reste au cahier');

		$eCash['source'] = Cash::BANK_MANUAL;

		$fw = new \FailWatch();
		$eCash->build(['date'], ['date' => self::DATE_CLOSED]);
		$this->assertFalse($fw->has('Cash::date.closed'), 'sa propre date n\'est pas un déplacement');

	}

	public function testWithoutFinancialYearNoDateIsClosed(): void {

		$this->deleteFinancialYears();

		$this->assertGesturesOpen('sans exercice');

	}

	/** Un cahier se tient sans comptabilité activée : c'est `hasFinancialYears` qui l'éteint, l'accès aux cahiers restant ouvert. */
	public function testWithoutAccountingNoDateIsClosed(): void {

		$this->deleteFinancialYears();

		\structure\Feature::model()
			->whereStructure($this->eStructure)
			->update(['hasFinancialYears' => FALSE]);

		\structure\FeatureLib::forget($this->eStructure);

		$this->assertFalse(\structure\Structure::getConnected()->usesAccounting(), 'la structure ne tient pas de comptabilité');

		$this->assertGesturesOpen('sans comptabilité activée');

	}

	/** Saisir, déplacer et supprimer, sur les dates mêmes que l'exercice clos refuse. */
	private function assertGesturesOpen(string $label): void {

		$eRegister = $this->createRegisterOpen(100.0);

		$this->assertAccepted($this->postCreate($eRegister, self::DATE_CLOSED), $label.', une saisie au 15/12/2025');
		$this->assertEquals([self::DATE_CLOSED], $this->getDates($eRegister), $label.', elle est écrite');

		$eCash = Cash::model()
			->select(Cash::getSelection())
			->whereRegister($eRegister)
			->whereSource('!=', Cash::INITIAL)
			->get();

		$this->assertAccepted($this->postUpdate($eCash, '2025-11-04'), $label.', son déplacement au 04/11/2025');
		$this->assertEquals(['2025-11-04'], $this->getDates($eRegister), $label.', elle prend sa nouvelle date');

		$this->assertAccepted($this->postDelete($eCash), $label.', sa suppression');
		$this->assertEquals([], $this->getDates($eRegister), $label.', elle quitte le cahier');

	}

	private function assertRefused(\Throwable $thrown, string $label): void {
		$this->assertFailNamed('Cash::date.closed', $thrown, $label);
	}

	private function assertFailNamed(string $fail, \Throwable $thrown, string $label): void {

		$fails = ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : [];

		$this->assertEquals([$fail], $fails, $label.' est refusée : '.$this->describeThrown($thrown));

	}

	private function assertAccepted(\Throwable $thrown, string $label): void {
		$this->assertTrue($thrown instanceof \RedirectAction or $thrown instanceof \ReloadAction, $label.' est acceptée : '.$this->describeThrown($thrown));
	}

	private function postCreate(Register $eRegister, string $date): \Throwable {

		return $this->replay('cash/cash', 'doCreate', [
			'register' => $eRegister['id'],
			'source' => Cash::BANK_MANUAL,
			'type' => Cash::DEBIT,
			'date' => $date,
			'description' => 'Dépôt du décor',
			'amountIncludingVat' => '20',
		]);

	}

	private function postUpdate(Cash $eCash, string $date): \Throwable {

		return $this->replay('cash/cash', 'doUpdate', [
			'id' => $eCash['id'],
			'date' => $date,
			'description' => 'Dépôt du décor',
			'amountIncludingVat' => '20',
		]);

	}

	private function postDelete(Cash $eCash): \Throwable {
		return $this->replay('cash/cash', 'doDelete', ['id' => $eCash['id']]);
	}

	private function replay(string $request, string $name, array $input): \Throwable {
		return $this->replayPage($request, $name, 'POST', \user\ConnectionLib::getOnline(), array_map(strval(...), $input) + ['structure' => (string)static::STRUCTURE]);
	}

	/** Le contrôle de la date seule, celui que l'écran et l'API partagent. */
	private function build(string $source, string $date, array $properties = []): \FailWatch {

		$eCash = new Cash($properties + [
			'register' => $this->once('register', fn() => $this->createRegisterOpen(100.0)),
			'source' => $source,
			'type' => ($source === Cash::INITIAL) ? Cash::CREDIT : Cash::DEBIT,
			'amountIncludingVat' => 20.0,
		]);

		$fw = new \FailWatch();

		$eCash->build(['date'], ['date' => $date]);

		return $fw;

	}

	private function createCash(Register $eRegister, string $date): Cash {

		$eCash = new Cash([
			'register' => $eRegister,
			'date' => $date,
			'type' => Cash::DEBIT,
			'source' => Cash::BANK_MANUAL,
			'description' => 'Dépôt du décor',
			'amountIncludingVat' => 20.0,
			'amountExcludingVat' => NULL,
			'hasVat' => FALSE,
			'vat' => NULL,
			'vatRate' => NULL,
		]);

		CashLib::create($eCash); // Sans build() : il refuserait la date close d'une ligne d'avant ce contrôle, que le cas pose exprès.

		return CashLib::getById($eCash['id']);

	}

	/** Les dates des opérations du cahier, solde initial exclu, telles que la base les porte. */
	private function getDates(Register $eRegister): array {

		return Cash::model()
			->select(['date'])
			->whereRegister($eRegister)
			->whereSource('!=', Cash::INITIAL)
			->whereStatus('!=', Cash::DELETED)
			->sort(['date' => SORT_ASC])
			->getCollection()
			->getColumn('date');

	}

	private function setClosedRegime(string $accountingMode, bool $hasVat): void {

		// Sans build() : le cas pose le régime d'exercices déjà clos, ce que l'écran refuserait
		\financialYear\FinancialYear::model()
			->whereId('IN', \financialYear\FinancialYearLib::getAll()->getIds())
			->update(['accountingMode' => $accountingMode]);

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\ConfigurationLib::forget($this->eStructure);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	private function deleteFinancialYears(): void {

		// Sans le Lib : il efface aussi les écritures et les archives de l'exercice, que le cas ne lit pas
		\financialYear\FinancialYear::model()
			->whereId('IN', \financialYear\FinancialYearLib::getAll()->getIds())
			->delete();

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->assertTrue(\financialYear\FinancialYearLib::getAll()->empty(), 'la structure n\'a plus d\'exercice');

	}

}
?>
