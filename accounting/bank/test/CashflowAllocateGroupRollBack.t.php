<?php
namespace bank;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * À l'engagement, l'écriture groupée d'un règlement au 401 se refuse comme celle d'une opération seule quand le
 * fournisseur n'est plus dû (`CashflowLib::checkSupplierDebt()`), et n'écrit rien. Les deux opérations ont deux dates,
 * donc une écriture chacune : la facture de 30 € couvre la première, qui s'écrit et se rattache, et la seconde, de 70 €,
 * tombe sur un fournisseur soldé. Le refus emporte aussi la première écriture.
 *
 * Les deux opérations et la facture survivent à l'annulation (`openTestTransaction()`, `framework/core/Module.php`), et
 * le cas y relit que les opérations attendent encore leur écriture.
 *
 * Lancement : dev/test package=bank file=CashflowAllocateGroupRollBack
 */
class CashflowAllocateGroupRollBackTest extends BankFixtureTest {

	use \structure\PageReplayFixture;

	private const SUPPLIER = \account\AccountSetting::THIRD_ACCOUNT_SUPPLIER_DEBT_CLASS;
	private const CHARGE = '627';

	public function testSupplierWithoutDebtIsRefused(): void {

		if($this->requireAllocationDecor(-1.0, self::SUPPLIER) === FALSE) {
			return;
		}

		// Sans build() : le produit ne change pas la tenue d'un exercice qui porte des écritures
		\financialYear\FinancialYear::model()
			->whereId($this->getFinancialYear())
			->update(['accountingType' => \financialYear\FinancialYear::ACCRUAL]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$description = 'Règlement sans dette '.uniqid();

		$eThirdParty = new \thirdParty\ThirdParty(['name' => $description]);
		\thirdParty\ThirdPartyLib::create($eThirdParty);

		$this->createInvoice($eThirdParty, 30.0, $description);

		$eCashflowFirst = $this->createBankCashflow(Cashflow::DEBIT, -30.0, $description, mb_substr($this->getFinancialYear()['startDate'], 0, 7).'-05');
		$eCashflowSecond = $this->createBankCashflow(Cashflow::DEBIT, -70.0, $description, mb_substr($this->getFinancialYear()['endDate'], 0, 7).'-20');

		$thrown = $this->replayPage('bank/cashflow', 'doAllocateGroup', 'POST', \user\UserLib::getByEmail(\structure\FixtureLib::AUTHOR), [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eCashflowFirst['id'],
			'group' => [(string)$eCashflowFirst['id'], (string)$eCashflowSecond['id']],
			'financialYear' => (string)$this->getFinancialYear()['id'],
			'journalCode' => (string)$this->getJournalCode(-1.0)['id'],
			'paymentMethod' => (string)$this->getMethod()['id'],
			'date' => [$eCashflowFirst['date']],
			'accountNumber' => [self::SUPPLIER],
			'accountLabel' => [\account\AccountLabelLib::pad(self::SUPPLIER)],
			'description' => [$description],
			'document' => [''],
			'thirdParty' => [(string)$eThirdParty['id']],
			'type' => [\journal\Operation::DEBIT],
			'amount' => ['100'],
			'vatRate' => ['0'],
			'vatValue' => ['0'],
		]);

		$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Cashflow::allocate.supplierDebt'), 'refusé faute de dette, '.$this->describeThrown($thrown));

		// Le refus nomme le fournisseur, son solde et le règlement refusé : un solde à zéro devant 70 € dit que la première
		// écriture a réglé la facture avant que la seconde soit jugée
		$debts = array_values(array_filter($thrown instanceof \FailAction ? $thrown->getFailWatch()->get() : [], fn(array $fail) => $fail[1] === 'Cashflow::allocate.supplierDebt'));
		$this->assertEquals([0.0, 70.0], $debts === [] ? [] : array_slice($debts[0][2], 1), 'la seconde écriture est refusée, la première ayant soldé le fournisseur');
		$this->assertEquals(0, array_sum(array_column(\ModuleModel::getTransactionStates(), 'stack')), 'plus aucune transaction n\'est ouverte');
		$this->assertEquals(0, \journal\Operation::model()->whereDescription($description)->count(), 'aucune des deux écritures ne reste');
		$this->assertEquals([$eCashflowFirst['status'], $eCashflowSecond['status']], Cashflow::model()->whereId('IN', [$eCashflowFirst['id'], $eCashflowSecond['id']])->sort(['id' => SORT_ASC])->getColumn('status'), 'les deux opérations gardent leur statut d\'avant l\'envoi');

	}

	/** Une facture du fournisseur, écrite avant le geste, dans la transaction du test. */
	private function createInvoice(\thirdParty\ThirdParty $eThirdParty, float $amount, string $description): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach([
			[self::CHARGE, \journal\Operation::DEBIT],
			[self::SUPPLIER, \journal\Operation::CREDIT],
		] as [$account, $type]) {

			\journal\OperationLib::createFromValues([
				'financialYear' => $this->getFinancialYear()['id'],
				'date' => mb_substr($this->getFinancialYear()['startDate'], 0, 7).'-02',
				'accountNumber' => $account,
				'accountLabel' => \account\AccountLabelLib::pad($account),
				'journalCode' => $this->getJournalCode(-1.0)['id'],
				'hash' => $hash,
				'thirdParty' => $eThirdParty['id'],
				'description' => 'Facture '.$description,
				'type' => $type,
				'amount' => $amount,
			]);

		}

	}

}
?>
