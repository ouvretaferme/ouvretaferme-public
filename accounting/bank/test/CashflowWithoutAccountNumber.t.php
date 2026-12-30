<?php
namespace bank;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les pages d'une opération bancaire dont la banque n'a pas encore son numéro de compte. Un import FEC peut l'avoir
 * rapprochée avant : ses écritures se modifient et se dissocient. Une opération en attente, elle, ne reçoit rien.
 *
 * Lancement : dev/test package=bank file=CashflowWithoutAccountNumber
 */
class CashflowWithoutAccountNumberTest extends BankFixtureTest {

	use \structure\PageReplayFixture;

	const EMAIL_ADMIN = 'decor.f1.admin@example.org';

	const AMOUNT = -12.5;

	public function setUp(): void {

		parent::setUp();

		$this->requalifyAsCash();

	}

	public function testAnAllocatedCashflowKeepsItsPages(): void {

		if($this->requireAllocationDecor(self::AMOUNT) === FALSE) {
			return;
		}

		$eCashflow = $this->createAllocatedCashflow(self::AMOUNT);
		$this->removeAccountNumber();

		$thrown = $this->replay('addAllocate', 'POST', $eCashflow, ['index' => '1', 'financialYear' => (string)$this->getFinancialYear()['id']]);
		$this->assertTrue($thrown instanceof \ViewAction, 'une ligne s\'ajoute au panneau de modification, '.$this->describeThrown($thrown));

		foreach(['dissociate', 'delete'] as $action) {
			$thrown = $this->replay('deAllocate', 'GET', $eCashflow, ['action' => $action]);
			$this->assertTrue($thrown instanceof \ViewAction, $action.' : le panneau s\'ouvre, '.$this->describeThrown($thrown));
		}

		$hash = $this->getAllocationHash($eCashflow);

		$thrown = $this->replay('doDeallocate', 'POST', $eCashflow, ['action' => 'delete']);

		$this->assertTrue($thrown instanceof \ReloadAction, 'les écritures se suppriment, '.$this->describeThrown($thrown));
		$this->assertEquals(0, \journal\Operation::model()->whereHash($hash)->count(), 'le groupe a disparu');
		$this->assertEquals(Cashflow::WAITING, CashflowLib::getById($eCashflow['id'])['status'], 'l\'opération attend de nouveau une écriture');

	}

	/** Déjà affectée, l'opération ne reçoit pas de seconde écriture : la garde de la page ne la retient plus, celles des gestes oui. */
	public function testAnAllocatedCashflowReceivesNoOtherEntry(): void {

		if($this->requireAllocationDecor(self::AMOUNT) === FALSE) {
			return;
		}

		$eCashflow = $this->createAllocatedCashflow(self::AMOUNT);
		$eCashflowOther = $this->createBankCashflow(Cashflow::DEBIT, self::AMOUNT, 'Autre virement du décor');
		$creations = $this->getCreations($eCashflow, $eCashflowOther);

		$this->removeAccountNumber();

		foreach($creations as $name => $input) {
			$this->checkNothingWritten($name, $eCashflow, $input, 'opération affectée');
		}

	}

	public function testAWaitingCashflowReceivesNothing(): void {

		if($this->requireAllocationDecor(self::AMOUNT) === FALSE) {
			return;
		}

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, self::AMOUNT, 'Virement du décor');
		$eCashflowOther = $this->createBankCashflow(Cashflow::DEBIT, self::AMOUNT, 'Autre virement du décor');

		$thrown = $this->replay('allocate', 'GET', $eCashflow, []);
		$this->assertFalse($thrown instanceof \NotExistsAction, 'avec son numéro, le panneau s\'ouvre, '.$this->describeThrown($thrown));

		$creations = $this->getCreations($eCashflow, $eCashflowOther);

		$this->removeAccountNumber();

		foreach(['allocate', 'attach'] as $name) {
			$thrown = $this->replay($name, 'GET', $eCashflow, []);
			$this->assertTrue($thrown instanceof \NotExistsAction, $name.' : le panneau ne s\'ouvre pas, '.$this->describeThrown($thrown));
		}

		foreach($creations as $name => $input) {
			$thrown = $this->checkNothingWritten($name, $eCashflow, $input, 'opération en attente');
			$this->assertTrue($thrown instanceof \NotExistsAction, $name.' : la page refuse, '.$this->describeThrown($thrown));
		}

	}

	/** Ce que chaque geste qui écrit au journal envoie. À lire tant que la banque a son numéro : le décor y écrit une pièce à rattacher. */
	private function getCreations(Cashflow $eCashflow, Cashflow $eCashflowOther): array {

		$eOperation = $this->createJournalOperation();

		$entry = [
			'financialYear' => (string)$this->getFinancialYear()['id'],
			'cashflow' => (string)$eCashflow['id'],
			'journalCode' => '',
			'paymentMethod' => (string)$this->getMethod()['id'],
			'date' => [$eCashflow['date']],
			'accountNumber' => ['627'],
			'accountLabel' => [\account\AccountLabelLib::pad('627')],
			'description' => ['Commission du décor'],
			'type' => [\journal\Operation::DEBIT],
			'vatRate' => ['0'],
		];

		return [
			'doAllocate' => ['amount' => [(string)abs(self::AMOUNT)], 'missingTreatment' => \proof\WithoutProofLib::CHARGE] + $entry,
			'doAllocateGroup' => ['amount' => [(string)(2 * abs(self::AMOUNT))], 'group' => [(string)$eCashflow['id'], (string)$eCashflowOther['id']]] + $entry,
			'doAttach' => ['operations' => [(string)$eOperation['id']], 'thirdParty' => ''],
		];

	}

	private function checkNothingWritten(string $name, Cashflow $eCashflow, array $input, string $case): \Throwable {

		$count = \journal\Operation::model()->count();
		$countLinks = \journal\OperationCashflow::model()->count();

		$thrown = $this->replay($name, 'POST', $eCashflow, $input);

		$this->assertTrue($thrown instanceof \Action, $case.', '.$name.' : un refus et non une panne, '.$this->describeThrown($thrown));
		$this->assertEquals($count, \journal\Operation::model()->count(), $case.', '.$name.' : aucune écriture');
		$this->assertEquals($countLinks, \journal\OperationCashflow::model()->count(), $case.', '.$name.' : aucun rattachement');

		return $thrown;

	}

	private function createJournalOperation(): \journal\Operation {

		$eCashflow = $this->createAllocatedCashflow(self::AMOUNT);
		[$eOperation] = $this->splitAllocation(\journal\OperationLib::getByHash($this->getAllocationHash($eCashflow)));

		return $eOperation;

	}

	private function replay(string $name, string $method, Cashflow $eCashflow, array $input): \Throwable {

		return $this->replayPage('bank/cashflow', $name, $method, \user\UserLib::getByEmail(self::EMAIL_ADMIN), [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eCashflow['id'],
		] + $input);

	}

	/** Le modèle et non build(), qui refuse de vider le numéro d'une banque rattachée : c'est l'état que laisse la reprise d'un FEC. */
	private function removeAccountNumber(): void {

		BankAccount::model()
			->whereId($this->getBankAccount())
			->update(['accountNumber' => NULL]);

	}

}
?>
