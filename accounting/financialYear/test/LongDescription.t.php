<?php
namespace financialYear;

/**
 * Le libellé d'une écriture ou d'un compte occupe toute sa colonne, et l'ouverture ou la clôture y ajoute quelque
 * chose (`\journal\OperationLib::cutDescription()`) : l'écriture passe, et ce qui est ajouté se lit en entier.
 *
 * Lancement : dev/test package=financialYear file=LongDescription
 */
class LongDescriptionTest extends OpeningReversalFixtureTest {

	/** La borne de `journal\Operation.description` et de `account\Account.description`. */
	const MAX = 255;

	const SUFFIX = ' - À nouveau exercice 2026';

	/** 255 moins les 26 caractères du suffixe. */
	const ROOM = 229;

	/** La dernière lettre n'est pas celle qui se répète : un caractère perdu se voit. */
	private static function getLong(int $length): string {
		return 'Décor '.str_repeat('é', $length - 7).'à';
	}

	/** Avec TVA, les extournes s'écrivent une par une ; sans elle, en un seul lot (`OpeningReversalLib::create()`). */
	public function testLongDescriptionsAreReversed(): void {

		foreach([FinancialYear::ACCRUAL, FinancialYear::CASH] as $accountingType) {

			foreach([TRUE, FALSE] as $hasVat) {

				$label = $accountingType.($hasVat ? ', assujettie' : ', non assujettie').' : ';

				$this->restart(FinancialYear::ACCOUNTING, $hasVat, \vat\Declaration::CA3, $accountingType);

				$this->reverse(fn() => $this->write(self::DECEMBER, $hasVat ? [
					['6011', 100.0, ['vatRate' => 20.0, 'description' => self::getLong(self::MAX)]],
					['44566', 20.0, ['base' => 0, 'description' => self::getLong(self::ROOM + 1)]],
					['401', -120.0, ['description' => self::getLong(self::ROOM)]],
				] : [
					['6011', 100.0, ['description' => self::getLong(self::MAX)]],
					['6011', 20.0, ['description' => self::getLong(self::ROOM + 1)]],
					['401', -120.0, ['description' => self::getLong(self::ROOM)]],
				]));

				$this->assertTrue($this->eFinancialYear->hasOpeningBalance(), $label.'2027 est ouvert');

				$cut = 'Décor '.str_repeat('é', self::ROOM - 6).self::SUFFIX;

				$this->assertEquals([
					'100.00' => $cut,
					'120.00' => 'Décor '.str_repeat('é', self::ROOM - 7).'à'.self::SUFFIX,
					'20.00' => $cut,
				], self::getByAmount($this->getReversals()), $label.'chaque extourne garde le début du libellé et la mention de l\'ouverture');

				$this->assertEquals([
					'100.00' => self::getLong(self::MAX),
					'120.00' => self::getLong(self::ROOM),
					'20.00' => self::getLong(self::ROOM + 1),
				], $this->getReversed(), $label.'l\'écriture extournée garde le sien');

			}

		}

	}

	/** Une coupe sur une espace, insécable ou non, et une espace de fin n'en laissent pas deux devant la mention de l'ouverture. */
	public function testAReversalIsFoundByItsDescription(): void {

		$this->restart(FinancialYear::ACCOUNTING, FALSE, \vat\Declaration::CA3, FinancialYear::ACCRUAL);

		$start = 'Décor '.str_repeat('é', self::ROOM - 7);
		$end = str_repeat('é', self::MAX - self::ROOM);

		$this->reverse(fn() => $this->write(self::DECEMBER, [
			['6011', 100.0, ['description' => $start.' '.$end]],
			['6011', 20.0, ['description' => $start."\u{A0}".$end]],
			['401', -120.0, ['description' => 'Décor court']],
		]), fn(string $hash) => \journal\Operation::model()
			// L'espace de fin d'une ligne importée, que build() aurait retirée
			->whereHash($hash)
			->whereAccountLabel('40100000')
			->update(['description' => new \Sql('CONCAT(description, " ")')])
		);

		$written = self::getByAmount($this->getReversals());

		$this->assertEquals([
			'100.00' => $start.self::SUFFIX,
			'120.00' => 'Décor court'.self::SUFFIX,
			'20.00' => $start.self::SUFFIX,
		], $written, 'une seule espace devant la mention');

		$descriptions = $this->getReversed();

		foreach($descriptions as $amount => $description) {
			$this->assertTrue(OpeningReversalLib::isDescriptionOf($written[$amount], $description, $this->eFinancialYearPrevious), 'l\'extourne de '.$amount.' est celle de son écriture');
			$this->assertTrue(OpeningReversalLib::isDescriptionOf($written[$amount], $description.' ', $this->eFinancialYearPrevious), 'et d\'un libellé qui a gardé son espace, '.$amount);
		}

		$this->assertFalse(OpeningReversalLib::isDescriptionOf($written['120.00'], $descriptions['100.00'], $this->eFinancialYearPrevious), 'pas celle d\'une autre écriture');
		$this->assertFalse(OpeningReversalLib::isDescriptionOf($descriptions['120.00'], $descriptions['120.00'], $this->eFinancialYearPrevious), 'une écriture n\'est pas sa propre extourne');

	}

	/** L'à-nouveau d'un compte commence par le libellé du compte dans le plan. */
	public function testALongAccountIsCarriedForward(): void {

		$this->restart(FinancialYear::ACCOUNTING, TRUE, \vat\Declaration::CA3, FinancialYear::CASH);

		$this->reverse(fn() => $this->writeSale(self::DECEMBER, 100.0), fn() => $this->setLongAccounts($this->eFinancialYear));

		$descriptions = \journal\Operation::model()
			->select('description')
			->whereFinancialYear($this->eFinancialYear)
			->whereIsOpening(TRUE)
			->whereAccountLabel('41100000')
			->getColumn('description');

		$this->assertEquals([str_repeat('é', self::ROOM).self::SUFFIX], $descriptions, 'l\'à-nouveau du 411 garde la mention de l\'ouverture');

	}

	/** Le bilan d'entrée compose ses lignes de la même façon, après un livre comme après une comptabilité au micro-BA. */
	public function testALongAccountEntersTheOpeningBalance(): void {

		$this->restart(FinancialYear::ACCOUNTING, TRUE, \vat\Declaration::CA3, FinancialYear::CASH);
		$this->setClock('2027-02-05 10:00:00');

		$eFinancialYearNext = $this->createNext();
		$this->setLongAccounts($this->eFinancialYear);
		$this->setLongAccounts($eFinancialYearNext);

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED);

		$cOperation = new \Collection([
			new \ReflectionMethod(EntryBalanceLib::class, 'getBookOperation')->invoke(NULL, EntryBalanceLib::RULE_OWNER, '108', \journal\Operation::DEBIT, 10.0, $this->eFinancialYear, $eFinancialYearNext, ['hash' => $hash]),
			new \ReflectionMethod(EntryBalanceLib::class, 'getCorrectionOperation')->invoke(NULL, '108', \journal\Operation::CREDIT, 10.0, new \thirdParty\ThirdParty(), $this->eFinancialYear, $eFinancialYearNext, $hash, TRUE),
		]);

		\journal\OperationLib::createCollection($cOperation);

		$expected = str_repeat('é', self::ROOM).self::SUFFIX;

		$this->assertEquals([$expected, $expected], $this->getDescriptions($hash), 'chaque ligne garde la mention de l\'ouverture');

	}

	/** Une vente au libellé long, que l'ouverture extourne : la recherche des ventes en double la sait extournée. Une autre vente ne l'est pas. */
	public function testALongSaleIsKnownAsReversed(): void {

		$this->restart(FinancialYear::ACCOUNTING, FALSE, \vat\Declaration::CA3, FinancialYear::ACCRUAL);

		$hash = NULL;

		$this->reverse(function() use (&$hash): string {
			return $hash = $this->write(self::DECEMBER, [
				['411', 100.0, ['description' => self::getLong(self::MAX)]],
				['7011', -100.0, ['description' => self::getLong(self::MAX)]],
			]);
		});

		$cOperation = \journal\Operation::model()
			->select(['id', 'hash', 'accountLabel', 'date', 'type', 'amount', 'description', 'thirdParty', 'financialYear', 'journalCode' => ['isReversable']])
			->whereFinancialYear('IN', [$this->eFinancialYearPrevious['id'], $this->eFinancialYear['id']])
			->whereAccountLabel('LIKE', '701%')
			->whereIsOpening(FALSE)
			->getCollection();

		$cOperationSale = $cOperation->find(fn(\journal\Operation $eOperation) => $eOperation['hash'] === $hash);
		$cOperationReversal = $cOperation->find(fn(\journal\Operation $eOperation) => str_ends_with($eOperation['hash'], \journal\JournalSetting::HASH_LETTER_RETAINED));

		$read = fn(): array => new \ReflectionMethod(\preaccounting\SaleEnteredLib::class, 'getHashesReversedByOpening')->invoke(NULL, $cOperationSale, $cOperationReversal, FinancialYearLib::getAll());

		$this->assertEquals([1, 1], [$cOperationSale->count(), $cOperationReversal->count()], 'la vente de décembre et son extourne');
		$this->assertEquals([$hash => TRUE], $read(), 'la vente est extournée');

		$cOperationSale->first()['description'] = self::getLong(self::ROOM - 1);

		$this->assertEquals([], $read(), 'une vente à l\'autre libellé ne l\'est pas');

	}

	/** Une régularisation nomme la pièce après ce qu'elle constate, et une pièce peut occuper toute sa colonne. */
	public function testALongDocumentIsClosed(): void {

		$this->restart(FinancialYear::ACCOUNTING, TRUE, \vat\Declaration::CA3, FinancialYear::ACCRUAL);

		$eJournalCode = \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD);
		$account = ['eAccount' => \account\AccountLib::askByClass('401'), 'accountLabel' => '40100000'];
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_ACCRUAL);

		foreach(ReconciliationLib::getOperations($this->eFinancialYear, [
			ReconciliationLib::line($account, \journal\Operation::DEBIT, 10.0, 'Dette '.str_repeat('é', self::MAX)),
			ReconciliationLib::line($account, \journal\Operation::CREDIT, 10.0),
		], 'Régularisation', $hash, $eJournalCode) as $eOperation) {
			\journal\OperationLib::create($eOperation);
		}

		$this->assertEquals(['Dette '.str_repeat('é', self::MAX - 6), 'Régularisation'], $this->getDescriptions($hash), 'la régularisation garde ce qu\'elle constate');

	}

	/** L'inventaire nomme le compte de stock après son geste. */
	public function testALongStockAccountIsInventoried(): void {

		$this->restart(FinancialYear::ACCOUNTING, TRUE, \vat\Declaration::CA3, FinancialYear::ACCRUAL);

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_INVENTORY);
		$variationClass = InventoryLib::getVariationClass('31100000');

		foreach(InventoryLib::getOperations($this->eFinancialYear, [
			'accountLabel' => '31100000',
			'description' => str_repeat('é', self::MAX),
			'eAccount' => \account\AccountLib::askByClass('311'),
			'current' => 100.0,
			'variationAccountLabel' => \account\AccountLabelLib::pad($variationClass),
		], 50.0, $hash) as $eOperation) {
			\journal\OperationLib::create($eOperation);
		}

		$cancel = 'Annulation stock '.str_repeat('é', self::MAX - 17);
		$record = 'Stock inventorié '.str_repeat('é', self::MAX - 17);

		$this->assertEquals([$cancel, $cancel, $record, $record], $this->getDescriptions($hash), 'chaque écriture d\'inventaire garde son geste');

	}

	/** Le libellé de chaque ligne de la pièce de décembre, sous son montant. */
	private function getReversed(): array {

		return self::getByAmount(\journal\Operation::model()
			->select(['id', 'amount', 'description'])
			->whereFinancialYear($this->eFinancialYearPrevious)
			->whereDate(self::DECEMBER)
			->getCollection());

	}

	/** Le montant relie une ligne à son extourne : la base rend les lignes d'une pièce dans l'ordre qu'elle veut. */
	private static function getByAmount(\Collection $cOperation): array {

		$descriptions = [];

		foreach($cOperation as $eOperation) {
			$descriptions[number_format($eOperation['amount'], 2, '.', '')] = $eOperation['description'];
		}

		ksort($descriptions, SORT_STRING);

		return $descriptions;

	}

	/** Par le modèle : le plan se remplit d'un seul geste, que l'écran des comptes fait compte par compte. */
	private function setLongAccounts(FinancialYear $eFinancialYear): void {

		$affected = \account\Account::model()
			->whereFinancialYear($eFinancialYear)
			->update(['description' => str_repeat('é', self::MAX)]);

		$this->assertDecorPresent($affected > 0, 'le plan de l\'exercice '.$eFinancialYear->getLabel());

		\account\AccountLib::emptyCache($this->eStructure, $eFinancialYear);

	}

	private function getDescriptions(string $hash): array {

		return array_values(\journal\Operation::model()
			->select(['id', 'description'])
			->whereHash($hash)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getColumn('description'));

	}

}
?>
