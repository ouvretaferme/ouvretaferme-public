<?php
namespace financialYear;

/**
 * Les gestes de clôture qui remplacent un groupe d'écritures, ou figent l'exercice, relisent sous verrou ce que la
 * page a lu avant eux. Chaque cas joue la course en deux appels successifs, le second sur l'élément lu avant le
 * premier, comme la seconde requête l'a lu : c'est l'état où elle se trouve une fois le verrou obtenu.
 *
 * Sur F5, exercice 2026 ouvert.
 *
 * Lancement : dev/test package=financialYear file=ClosingLock
 */
class ClosingLockTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		// createdBy est un SPECIAL(user) : les écritures et l'archive datent leur geste de l'utilisateur connecté
		$this->eUserInitial = \user\ConnectionLib::getOnline();

		\user\ConnectionLib::setOnline(\user\User::model()
			->select(['id'])
			->whereId(\structure\Member::model()->select('user')->whereStructure($this->eStructure)->getValue('user'))
			->get());

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	/**
	 * Deux enregistrements d'un même point : le second remplace le groupe que le premier vient d'écrire, et non le
	 * groupe vide qu'il avait lu. Sans relecture, le groupe du premier restait au journal, sans ligne qui le désigne.
	 */
	public function testStaleReconciliationReplacesTheCurrentGroup(): void {

		$eFinancialYear = $this->financialYearByYear('2026');
		$accountLabel = \account\AccountLabelLib::pad(\account\AccountSetting::MSA_CLASS);

		$eReconciliationStale = ReconciliationLib::getEntryHolder($eFinancialYear, ReconciliationLib::CHECK_SOCIAL, $accountLabel);

		$this->writeSocial($eFinancialYear, ReconciliationLib::getEntryHolder($eFinancialYear, ReconciliationLib::CHECK_SOCIAL, $accountLabel));

		$hashFirst = $this->getHolder($eFinancialYear, $accountLabel)['hash'];

		$this->assertEquals(2, \journal\OperationLib::getByHash($hashFirst)->count(), 'contrôle du décor : le premier enregistrement passe son groupe');

		$this->writeSocial($eFinancialYear, $eReconciliationStale);

		$hashSecond = $this->getHolder($eFinancialYear, $accountLabel)['hash'];

		$this->assertEquals(
			[0, 2],
			[\journal\OperationLib::getByHash($hashFirst)->count(), \journal\OperationLib::getByHash($hashSecond)->count()],
			'le second enregistrement remplace le groupe du premier, un seul groupe reste'
		);

	}

	/** Validé entre la lecture de la page et l'enregistrement : refusé par un message, le groupe validé reste entier. */
	public function testReconciliationValidatedSinceReadIsRefused(): void {

		$eFinancialYear = $this->financialYearByYear('2026');
		$accountLabel = \account\AccountLabelLib::pad(\account\AccountSetting::MSA_CLASS);

		$eReconciliationStale = ReconciliationLib::getEntryHolder($eFinancialYear, ReconciliationLib::CHECK_SOCIAL, $accountLabel);

		$this->writeSocial($eFinancialYear, ReconciliationLib::getEntryHolder($eFinancialYear, ReconciliationLib::CHECK_SOCIAL, $accountLabel));

		$hash = $this->getHolder($eFinancialYear, $accountLabel)['hash'];

		\journal\OperationLib::lockUntil(\journal\OperationLib::getByHash($hash)->first());

		$this->assertEquals(
			'financialYear\\Reconciliation::entryValidated',
			$this->getFail(fn() => $this->writeSocial($eFinancialYear, $eReconciliationStale)),
			'la réécriture d\'un groupe validé depuis la lecture est refusée par un message'
		);

		$this->assertEquals(
			[2, $hash],
			[\journal\OperationLib::getByHash($hash)->count(), $this->getHolder($eFinancialYear, $accountLabel)['hash']],
			'le groupe validé reste entier, et le point le désigne toujours'
		);

	}

	/**
	 * Deux enregistrements de l'inventaire d'un compte ajouté : le second remplace les écritures du premier, et
	 * met à jour la ligne qu'il a créée. Sans relecture, il partait de la ligne vide lue par la page, laissait les
	 * écritures du premier au journal et comptait le stock deux fois.
	 */
	public function testStaleInventoryReplacesTheCurrentGroup(): void {

		$eStructure = \structure\Structure::getConnected();
		$eFinancialYear = $this->financialYearByYear('2026');

		$accountLabel = array_key_first(InventoryLib::getAddableAccounts($eStructure, $eFinancialYear, InventoryLib::getLines($eStructure, $eFinancialYear)));

		InventoryLib::record($eStructure, $eFinancialYear, $this->inventoryPosted($eFinancialYear, $accountLabel, 450.0));

		$eInventoryFirst = InventoryLib::getByFinancialYear($eFinancialYear)[$accountLabel];

		$this->assertEquals(2, \journal\OperationLib::getByHash($eInventoryFirst['hash'])->count(), 'contrôle du décor : le premier enregistrement passe sa constatation, stock contre variation');

		InventoryLib::record($eStructure, $eFinancialYear, $this->inventoryPosted($eFinancialYear, $accountLabel, 450.0));

		$cInventory = Inventory::model()
			->select(['id', 'hash'])
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel($accountLabel)
			->getCollection();

		$this->assertEquals(
			[1, 0, 2],
			[$cInventory->count(), \journal\OperationLib::getByHash($eInventoryFirst['hash'])->count(), \journal\OperationLib::getByHash($cInventory->first()['hash'])->count()],
			'une seule ligne, et seule la constatation du second enregistrement reste'
		);

	}

	/** Une ligne retirée après qu'un enregistrement a remplacé son groupe : c'est ce groupe-là qui part avec elle. */
	public function testStaleInventoryDeleteRemovesTheCurrentGroup(): void {

		$eStructure = \structure\Structure::getConnected();
		$eFinancialYear = $this->financialYearByYear('2026');

		$accountLabel = array_key_first(InventoryLib::getAddableAccounts($eStructure, $eFinancialYear, InventoryLib::getLines($eStructure, $eFinancialYear)));

		InventoryLib::record($eStructure, $eFinancialYear, $this->inventoryPosted($eFinancialYear, $accountLabel, 450.0));

		$eInventoryStale = InventoryLib::getById(InventoryLib::getByFinancialYear($eFinancialYear)[$accountLabel]['id'], [
			'id', 'accountLabel', 'hash', 'financialYear' => FinancialYear::getSelection(),
		]);

		$cInventoryPosted = new \Collection();
		$cInventoryPosted[$accountLabel] = InventoryLib::getByFinancialYear($eFinancialYear)[$accountLabel];
		$cInventoryPosted[$accountLabel]['value'] = 600.0;

		InventoryLib::record($eStructure, $eFinancialYear, $cInventoryPosted);

		$hashCurrent = InventoryLib::getByFinancialYear($eFinancialYear)[$accountLabel]['hash'];

		$this->assertTrue($hashCurrent !== $eInventoryStale['hash'], 'contrôle du décor : le second enregistrement change le groupe');

		InventoryLib::delete($eInventoryStale);

		$this->assertEquals(0, \journal\OperationLib::getByHash($hashCurrent)->count(), 'la suppression emporte le groupe que la ligne porte au moment de partir');

	}

	/**
	 * Un enregistrement sur une ligne qu'une autre requête vient de retirer : la ligne se recrée et porte ses écritures.
	 * Sans cela, l'enregistrement gardait l'id lu par la page, sa mise à jour ne touchait aucune ligne, et ses
	 * écritures restaient au journal sans ligne qui les désigne.
	 */
	public function testStaleInventoryOnARemovedLineRecreatesIt(): void {

		$eStructure = \structure\Structure::getConnected();
		$eFinancialYear = $this->financialYearByYear('2026');

		$accountLabel = array_key_first(InventoryLib::getAddableAccounts($eStructure, $eFinancialYear, InventoryLib::getLines($eStructure, $eFinancialYear)));

		InventoryLib::record($eStructure, $eFinancialYear, $this->inventoryPosted($eFinancialYear, $accountLabel, 450.0));

		$cInventoryStale = new \Collection();
		$cInventoryStale[$accountLabel] = InventoryLib::getByFinancialYear($eFinancialYear)[$accountLabel];
		$cInventoryStale[$accountLabel]['value'] = 600.0;

		InventoryLib::delete(InventoryLib::getById($cInventoryStale[$accountLabel]['id'], [
			'id', 'accountLabel', 'hash', 'financialYear' => FinancialYear::getSelection(),
		]));

		InventoryLib::record($eStructure, $eFinancialYear, $cInventoryStale);

		$cInventory = Inventory::model()
			->select(['id', 'hash'])
			->whereFinancialYear($eFinancialYear)
			->whereAccountLabel($accountLabel)
			->getCollection();

		$this->assertEquals(1, $cInventory->count(), 'la ligne retirée se recrée');
		$this->assertEquals(2, \journal\OperationLib::getByHash($cInventory->first()['hash'])->count(), 'et porte la constatation écrite');

	}

	/** Clos par une autre requête pendant la saisie d'un point de clôture : refusé par un message, rien n'est écrit. */
	public function testReconciliationOnAYearClosedSinceReadIsRefused(): void {

		$eFinancialYear = $this->financialYearByYear('2026');
		$accountLabel = \account\AccountLabelLib::pad(\account\AccountSetting::MSA_CLASS);

		$eReconciliationStale = ReconciliationLib::getEntryHolder($eFinancialYear, ReconciliationLib::CHECK_SOCIAL, $accountLabel);

		// La clôture concurrente, sans le Lib : seul compte ici le statut qu'elle écrit
		FinancialYear::model()->update($eFinancialYear, ['status' => FinancialYear::CLOSE, 'closeDate' => '2027-02-01 09:59:00']);

		$this->assertEquals('financialYear\\Reconciliation::financialYearClosed', $this->getFail(fn() => $this->writeSocial($eFinancialYear, $eReconciliationStale)), 'le point d\'un exercice clos depuis la lecture est refusé par un message');
		$this->assertEquals(NULL, $this->getHolder($eFinancialYear, $accountLabel)['hash'], 'sans groupe écrit pour le point');

	}

	/** Clos par une autre requête pendant la saisie de l'inventaire : refusé par un message, aucune écriture de stock. */
	public function testInventoryOnAYearClosedSinceReadIsRefused(): void {

		$eStructure = \structure\Structure::getConnected();
		$eFinancialYear = $this->financialYearByYear('2026');

		$accountLabel = array_key_first(InventoryLib::getAddableAccounts($eStructure, $eFinancialYear, InventoryLib::getLines($eStructure, $eFinancialYear)));

		// La clôture concurrente, sans le Lib : seul compte ici le statut qu'elle écrit
		FinancialYear::model()->update($eFinancialYear, ['status' => FinancialYear::CLOSE, 'closeDate' => '2027-02-01 09:59:00']);

		$this->assertEquals('financialYear\\Inventory::financialYearClosed', $this->getFail(fn() => InventoryLib::record($eStructure, $eFinancialYear, $this->inventoryPosted($eFinancialYear, $accountLabel, 450.0))), 'l\'inventaire d\'un exercice clos depuis la lecture est refusé par un message');
		$this->assertEquals(0, Inventory::model()->whereFinancialYear($eFinancialYear)->whereAccountLabel($accountLabel)->count(), 'sans ligne ni écriture');

	}

	/** Clos par une autre requête pendant la saisie de l'affectation : refusé par un message, rien n'est écrit. */
	public function testAllocationOnAYearClosedSinceReadIsRefused(): void {

		$eFinancialYear = $this->financialYearByYear('2026');
		$eFinancialYearPrevious = FinancialYearLib::getPreviousFinancialYear($eFinancialYear);

		$eResultAllocation = new ResultAllocation([
			'financialYear' => $eFinancialYear,
			'accountLabel' => \account\AccountLabelLib::pad(\account\AccountSetting::PROFIT_RETAINED_CLASS),
			'amount' => 100.0,
		]);

		// La clôture concurrente, sans le Lib : seul compte ici le statut qu'elle écrit
		FinancialYear::model()->update($eFinancialYear, ['status' => FinancialYear::CLOSE, 'closeDate' => '2027-02-01 09:59:00']);

		$this->assertEquals('financialYear\\ResultAllocation::financialYearClosed', $this->getFail(fn() => ResultAllocationLib::record($eFinancialYear, $eFinancialYearPrevious, 100.0, new \Collection([$eResultAllocation]))), 'l\'affectation d\'un exercice clos depuis la lecture est refusée par un message');
		$this->assertEquals(0, ResultAllocation::model()->whereFinancialYear($eFinancialYear)->count(), 'sans ligne d\'affectation');

	}

	/** Refermé par une autre requête depuis la lecture : la seconde refermeture est refusée par un message, sans rien journaliser. */
	public function testRecloseSinceReadIsRefused(): void {

		// Au réel comme au livre des recettes, la refermeture passe par lockForReclose() ; l'assujettissement n'y joue pas
		$this->eachRegime(function(string $accountingMode) {

			$eFinancialYear = $this->financialYearByYear('2026');

			// Un exercice clos puis rouvert, tel que la réouverture le laisse : par le modèle, seul l'état compte ici, et le
			// mode se verrouille dès qu'un exercice porte des écritures
			FinancialYear::model()->update($eFinancialYear, ['status' => FinancialYear::OPEN, 'closeDate' => '2027-01-15 10:00:00', 'accountingMode' => $accountingMode]);
			FinancialYearLib::deleteCache($this->eStructure);

			$eFinancialYearStale = FinancialYearLib::getById($eFinancialYear['id']);

			$this->assertTrue($eFinancialYearStale->acceptReClose(), 'contrôle du décor : l\'exercice lu se referme ('.$accountingMode.')');

			// La refermeture concurrente, sans le Lib : seul compte ici le statut qu'elle écrit
			FinancialYear::model()->update($eFinancialYear, ['status' => FinancialYear::CLOSE]);

			$nLog = $this->countLogs(\securing\LogSetting::EVENT_FINANCIAL_YEAR_RECLOSE);

			$this->assertEquals('financialYear\\FinancialYear::reclosedConcurrent', $this->getFail(fn() => ClosingLib::reclose($eFinancialYearStale)), 'la seconde refermeture est refusée par un message ('.$accountingMode.')');
			$this->assertEquals($nLog, $this->countLogs(\securing\LogSetting::EVENT_FINANCIAL_YEAR_RECLOSE), 'sans seconde refermeture journalisée ('.$accountingMode.')');

		});

	}

	/** Clos par une autre requête depuis la lecture, au livre des recettes : la seconde clôture n'écrit rien. */
	public function testCashReceiptsCloseSinceReadIsRefused(): void {

		$this->setClock('2027-02-01 10:00:00');

		$eFinancialYear = $this->financialYearByYear('2026');

		// Sans build() : le mode se verrouille dès qu'un exercice porte des écritures, et c'est l'état de clôture seul
		// que le cas éprouve
		FinancialYear::model()->update($eFinancialYear, ['accountingMode' => FinancialYear::CASH_RECEIPTS]);
		FinancialYearLib::deleteCache($this->eStructure);

		$eFinancialYearStale = FinancialYearLib::getById($eFinancialYear['id']);

		// La clôture concurrente, sans le Lib : seul compte ici le statut qu'elle écrit
		FinancialYear::model()->update($eFinancialYear, ['status' => FinancialYear::CLOSE, 'closeDate' => '2027-02-01 09:59:00']);

		$nLog = $this->countLogs(\securing\LogSetting::EVENT_FINANCIAL_YEAR_CLOSE);

		$fw = new \FailWatch();

		$this->assertFalse(ClosingLib::closeFinancialYear($this->eStructure, $eFinancialYearStale), 'la seconde clôture n\'aboutit pas');
		$this->assertTrue($fw->has('FinancialYear::closedConcurrent'), 'et le dit par un message');
		$this->assertEquals($nLog, $this->countLogs(\securing\LogSetting::EVENT_FINANCIAL_YEAR_CLOSE), 'sans seconde clôture journalisée');

	}

	private function writeSocial(FinancialYear $eFinancialYear, Reconciliation $eReconciliation): void {

		ReconciliationLib::writeEntry(
			$eFinancialYear,
			$eReconciliation,
			$this->getLines(\account\AccountLabelLib::pad(\account\AccountSetting::PERSONAL_SOCIAL_CHARGE_CLASS), $eReconciliation['accountLabel'], 50.0),
			'Régularisation sociale'
		);

	}

	private function getHolder(FinancialYear $eFinancialYear, string $accountLabel): Reconciliation {

		return Reconciliation::model()
			->select(Reconciliation::getSelection())
			->whereFinancialYear($eFinancialYear)
			->whereCheckKey(ReconciliationLib::CHECK_SOCIAL)
			->whereAccountLabel($accountLabel)
			->get();

	}

	/** Un groupe équilibré, débit puis crédit, tel que ReconciliationLib::getOperations() le lit. */
	private function getLines(string $debitLabel, string $creditLabel, float $amount): array {

		$lines = [];

		foreach([$debitLabel => \journal\Operation::DEBIT, $creditLabel => \journal\Operation::CREDIT] as $accountLabel => $type) {

			$lines[] = [
				'eAccount' => \account\AccountLib::askByClass(mb_substr($accountLabel, 0, 3)),
				'accountLabel' => $accountLabel,
				'eThirdParty' => new \thirdParty\ThirdParty(),
				'description' => NULL,
				'document' => NULL,
				'type' => $type,
				'amount' => $amount,
			];

		}

		return $lines;

	}

	/** La ligne d'un compte ajouté, telle que la page la construit avant que l'autre requête ne l'écrive. */
	private function inventoryPosted(FinancialYear $eFinancialYear, string $accountLabel, float $value): \Collection {

		$cInventory = new \Collection();
		$cInventory[$accountLabel] = new Inventory([
			'financialYear' => $eFinancialYear,
			'accountLabel' => $accountLabel,
			'value' => $value,
		]);

		return $cInventory;

	}

	private function countLogs(string $event): int {

		return \securing\Log::model()
			->whereEvent($event)
			->count();

	}

	private function getFail(\Closure $gesture): ?string {

		try {
			$gesture();
		} catch(\FailAction $e) {
			return new \ReflectionProperty(\FailAction::class, 'fail')->getValue($e);
		}

		return NULL;

	}

}
?>
