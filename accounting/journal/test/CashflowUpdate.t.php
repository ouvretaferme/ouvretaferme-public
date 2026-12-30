<?php
namespace journal;

/**
 * Régression : en modifiant un groupe d'écritures rattaché à un cashflow, l'écriture de
 * banque (512) ne doit PAS être recréée à 0 €.
 *
 * Cause du bug : createBankOperationFromCashflow calculait le montant via
 * $eCashflow->getReconciliationMissing() sur un objet PÉRIMÉ (chargé par doUpdate AVANT que
 * deleteByHash ne supprime l'ancien groupe). Cet objet voyait encore l'ancienne écriture 512
 * → « reste à allouer » = 0 → 512 recréé à 0. Fix : recharger le cashflow frais via
 * \bank\CashflowLib::getReconciliationMissing($id).
 *
 * Données : l'allocation du décor bancaire (un salaire en 64111 et sa contrepartie 512, sans TVA),
 * posée dans la transaction de la méthode sur l'exercice ouvert de la structure 7. Le test empruntait
 * le mouvement 1496 de la production et son groupe, que tout rechargement de la base déplaçait.
 *
 * Lancement : dev/test package=journal file=CashflowUpdate
 */
class CashflowUpdateTest extends \bank\BankFixtureTest {

	private const AMOUNT = -2048.93;

	/** Étape 1 (bas niveau) : même avec un cashflow périmé, la ligne 512 prend le bon montant. */
	public function testBankLineRecomputedFromFreshCashflow(): void {

		if($this->requireAllocationDecor(self::AMOUNT) === FALSE) {
			return;
		}

		$eCashflow = $this->createAllocatedCashflow(self::AMOUNT);
		$hash = $this->getAllocationHash($eCashflow);

		$this->assertTrue($eCashflow->notEmpty(), 'le mouvement alloué du décor existe');

		$expected = round(abs($eCashflow['amount']), 2);

		// L'objet chargé est « périmé » : il voit encore l'ancien 512 → reste à allouer = 0.
		$this->assertEquals(0.0, round($eCashflow->getReconciliationMissing(), 2), 'objet périmé : tout alloué (le piège)');

		// Première chose que fait l'update : supprimer l'ancien groupe (+ détacher le cashflow).
		$newHash = OperationLib::generateHash(JournalSetting::HASH_LETTER_CASHFLOW);
		OperationLib::deleteByHash($hash, $newHash);

		// Régénération du 512 avec l'objet TOUJOURS périmé : le fix recharge frais → bon montant.
		$eOperationDefault = new Operation([
			'financialYear' => $this->getFinancialYear(),
			'paymentMethod' => $this->getMethod(),
			'journalCode' => $this->getJournalCode(self::AMOUNT),
			'hash' => $newHash,
			'thirdParty' => new \thirdParty\ThirdParty(),
		]);

		$eBank = OperationLib::createBankOperationFromCashflow($eCashflow, $eOperationDefault, 'TEST');

		$this->assertTrue($eBank['amount'] > 0, 'le 512 ne doit pas être à 0');
		$this->assertEquals($expected, round($eBank['amount'], 2), 'le 512 = montant du cashflow');

	}

	/** Étape 2 (end-to-end) : via prepareOperations(update), le 512 régénéré garde le bon montant. */
	public function testUpdateKeeps512Amount(): void {

		if($this->requireAllocationDecor(self::AMOUNT) === FALSE) {
			return;
		}

		$eCashflow = $this->createAllocatedCashflow(self::AMOUNT);
		$expected = round(abs($eCashflow['amount']), 2);

		// On reconstruit le $_POST du formulaire à partir des lignes NON bancaires du groupe.
		// prepareOperations lit certains champs via POST() (superglobal) → on le peuple aussi.
		$_POST = $this->buildInputFromGroup($eCashflow);

		$cOperation = OperationLib::prepareOperations($this->eStructure, $_POST, 'update', $eCashflow);

		$this->assertTrue($cOperation->count() >= 2, 'le groupe régénéré contient au moins 2 écritures');

		// La ligne banque (512)
		[, $eBank] = $this->splitAllocation($cOperation);

		$this->assertTrue($eBank !== NULL and $eBank->notEmpty(), 'une écriture 512 est générée');
		$this->assertTrue($eBank['amount'] > 0, 'le 512 ne doit pas être à 0');
		$this->assertEquals($expected, round($eBank['amount'], 2), 'le 512 = montant du cashflow');

		// Le groupe est équilibré
		$debit = $cOperation->reduce(fn($e, $c) => $c + ($e['type'] === Operation::DEBIT ? $e['amount'] : 0), 0.0);
		$credit = $cOperation->reduce(fn($e, $c) => $c + ($e['type'] === Operation::CREDIT ? $e['amount'] : 0), 0.0);
		$this->assertTrue(abs(round($debit - $credit, 2)) <= 0.005, 'groupe équilibré (D='.round($debit, 2).' C='.round($credit, 2).')');

	}

	/**
	 * Le panneau d'un groupe rattaché poste les identifiants de ses lignes et recrée la contrepartie de banque :
	 * une survenance distincte de la date reste à tout le groupe, contrepartie comprise.
	 */
	public function testUpdateKeepsADistinctOccurrenceOnTheBankLine(): void {

		if($this->requireAllocationDecor(self::AMOUNT) === FALSE) {
			return;
		}

		$eCashflow = $this->createAllocatedCashflow(self::AMOUNT);
		$hash = $this->getAllocationHash($eCashflow);

		// Sans build() : aucun geste ne sépare encore la survenance de la date, le cas pose celle qu'un redatage laisserait
		$occurredAt = $this->getFinancialYear()['startDate'];

		Operation::model()
			->whereHash($hash)
			->update(['occurredAt' => $occurredAt]);

		$_POST = $this->buildInputFromGroup($eCashflow, withIds: TRUE);

		$cOperation = OperationLib::prepareOperations($this->eStructure, $_POST, 'update', $eCashflow);

		$this->assertTrue($cOperation->notEmpty(), 'la correction est enregistrée');

		$cOperationGroup = Operation::model()
			->select(['accountLabel', 'occurredAt'])
			->whereHash($cOperation->first()['hash'])
			->getCollection();

		$this->assertEquals(1, $cOperationGroup->find(fn(Operation $e) => \account\AccountLabelLib::isFromClass($e['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS))->count(), 'la contrepartie de banque est recréée');
		$this->assertEquals([$occurredAt], array_values(array_unique($cOperationGroup->getColumn('occurredAt'))), 'tout le groupe garde la survenance, contrepartie de banque comprise');

	}

	/**
	 * Le rapprochement d'un FEC relie une pièce à une banque dont le numéro n'est pas celui du fichier, ou qui n'en a pas
	 * encore. Modifiée depuis le panneau, la pièce garde sa ligne de banque au compte du fichier, une seule fois et à son montant.
	 */
	public function testUpdateKeepsTheAccountOfTheBankLine(): void {

		if($this->requireAllocationDecor(self::AMOUNT) === FALSE) {
			return;
		}

		$bankLine = [\account\AccountLabelLib::pad(\account\AccountSetting::BANK_ACCOUNT_CLASS), Operation::CREDIT, abs(self::AMOUNT)];

		foreach([NULL, '5123'] as $accountNumber) {

			foreach([TRUE, FALSE] as $withIds) {

				$case = 'banque '.($accountNumber ?? 'sans numéro').', '.($withIds ? 'groupe réécrit en place' : 'groupe reconstruit');

				$this->setBankNumber(\account\AccountSetting::BANK_ACCOUNT_CLASS);

				$eCashflow = $this->createAllocatedCashflow(self::AMOUNT);
				$hash = $this->getAllocationHash($eCashflow);

				$this->setBankNumber($accountNumber);

				$eCashflow = \bank\CashflowLib::getById($eCashflow['id']);

				$cOperationDisplayed = new OperationWriteUi()->formatOperationForUpdate($eCashflow, OperationLib::getByHash($hash));

				$this->assertEquals(1, $cOperationDisplayed->count(), $case.' : le panneau n\'affiche que la ligne saisie');
				$this->assertFalse(\account\AccountLabelLib::isFromClass($cOperationDisplayed->first()['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS), $case.' : et pas celle de la banque');

				$_POST = ['description' => ['Salaire corrigé']] + $this->buildInputFromGroup($eCashflow, $withIds);

				$cOperation = OperationLib::prepareOperations($this->eStructure, $_POST, 'update', $eCashflow);

				$this->assertTrue($cOperation->notEmpty(), $case.' : la correction est enregistrée');

				$lines = $this->getLines($cOperation->first()['hash']);
				$bankLines = array_values(array_filter($lines, fn(array $line) => str_starts_with($line['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS)));

				$this->assertEquals(2, count($lines), $case.' : la pièce garde ses deux lignes');
				$this->assertEquals([$bankLine], array_map(fn(array $line) => [$line['accountLabel'], $line['type'], $line['amount']], $bankLines), $case.' : la ligne de banque reste au compte du fichier');
				$this->assertTrue(in_array('Salaire corrigé', array_column($lines, 'description'), TRUE), $case.' : la ligne saisie est corrigée');
				$this->assertEquals(0.0, \bank\CashflowLib::getReconciliationMissing($eCashflow['id']), $case.' : l\'opération bancaire reste entièrement affectée');

			}

		}

	}

	/**
	 * Un virement interne importé d'un FEC porte la ligne de chaque banque. Modifié depuis l'opération de celle qui paie, il
	 * garde les deux au montant du virement : la contrepartie ne compte pas la ligne de l'autre banque dans le reste à affecter.
	 */
	public function testUpdateKeepsTheTwoLinesOfATransfer(): void {

		if($this->requireAllocationDecor(self::AMOUNT) === FALSE) {
			return;
		}

		$receiving = ['accountNumber' => \account\AccountSetting::BANK_ACCOUNT_CLASS, 'accountLabel' => \account\AccountLabelLib::pad('5121')];

		foreach([NULL, '5123'] as $accountNumber) {

			foreach([TRUE, FALSE] as $withIds) {

				$case = 'banque '.($accountNumber ?? 'sans numéro').', '.($withIds ? 'groupe réécrit en place' : 'groupe reconstruit');

				$this->setBankNumber(\account\AccountSetting::BANK_ACCOUNT_CLASS);

				$eCashflow = $this->createAllocatedCashflow(self::AMOUNT);
				$input = $this->buildInputFromGroup($eCashflow, $withIds);
				[$eOperationTyped] = $this->splitAllocation(OperationLib::getByHash($input['hash']));

				// Sans build() : aucune saisie n'écrit les deux lignes d'un virement dans la même pièce, seul un FEC le fait
				Operation::model()
					->whereId($eOperationTyped)
					->update($receiving);

				$this->setBankNumber($accountNumber);

				$eCashflow = \bank\CashflowLib::getById($eCashflow['id']);

				$_POST = [
					'accountNumber' => [$receiving['accountNumber']],
					'accountLabel' => [$receiving['accountLabel']],
					'description' => ['Virement corrigé'],
				] + $input;

				$fw = new \FailWatch();

				$cOperation = OperationLib::prepareOperations($this->eStructure, $_POST, 'update', $eCashflow);

				$this->assertTrue($cOperation->notEmpty(), $case.' : la correction est enregistrée '.$fw);

				if($cOperation->empty()) {
					continue;
				}

				$lines = array_map(fn(array $line) => [$line['accountLabel'], $line['type'], $line['amount']], $this->getLines($cOperation->first()['hash']));
				sort($lines);

				$this->assertEquals([
					[\account\AccountLabelLib::pad(\account\AccountSetting::BANK_ACCOUNT_CLASS), Operation::CREDIT, abs(self::AMOUNT)],
					[$receiving['accountLabel'], Operation::DEBIT, abs(self::AMOUNT)],
				], $lines, $case.' : chaque banque garde sa ligne');

			}

		}

	}

	/** Une opération dont une facture règle déjà une partie : la pièce qui en écrit le reste se modifie et garde ce reste. */
	public function testUpdateKeepsTheRemainderOfAPartlyReconciledCashflow(): void {

		if($this->requireAllocationDecor(self::AMOUNT) === FALSE) {
			return;
		}

		$input = array_diff_key($this->buildInputFromGroup($this->createAllocatedCashflow(self::AMOUNT)), ['hash' => TRUE]);

		foreach([\account\AccountSetting::BANK_ACCOUNT_CLASS, NULL] as $accountNumber) {

			$case = 'banque '.($accountNumber ?? 'sans numéro');

			$this->setBankNumber(\account\AccountSetting::BANK_ACCOUNT_CLASS);

			$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -300.00, 'Virement du décor bancaire');

			$eReconciliation = new \bank\Reconciliation([
				'cashflow' => $eCashflow,
				'source' => \bank\Reconciliation::CASH,
				'amount' => -200.00,
				'paidAt' => $eCashflow['date'],
			]);

			// Sans ReconciliationLib : le cas ne lit que le montant déjà rapproché
			\bank\Reconciliation::model()->insert($eReconciliation);
			\bank\Cashflow::model()->whereId($eCashflow)->update(['reconciliationStatus' => \bank\Cashflow::PARTIAL]);

			$_POST = ['cashflow' => $eCashflow['id'], 'amount' => ['100']] + $input;

			$cOperation = OperationLib::prepareOperations($this->eStructure, $_POST, 'create', \bank\CashflowLib::getById($eCashflow['id']));

			$this->assertEquals([100.0, 100.0], array_values($cOperation->getColumn('amount')), $case.' : la pièce écrit le reste de l\'opération');

			$this->setBankNumber($accountNumber);

			$eCashflow = \bank\CashflowLib::getById($eCashflow['id']);
			$hash = $cOperation->first()['hash'];

			$this->assertEquals(1, new OperationWriteUi()->formatOperationForUpdate($eCashflow, OperationLib::getByHash($hash))->count(), $case.' : le panneau n\'affiche pas la ligne de banque');

			$_POST = ['description' => ['Reste corrigé']] + $this->buildInputFromGroup($eCashflow, withIds: TRUE);

			$fw = new \FailWatch();

			$cOperation = OperationLib::prepareOperations($this->eStructure, $_POST, 'update', $eCashflow);

			$this->assertTrue($cOperation->notEmpty(), $case.' : la correction est enregistrée '.$fw);

			if($cOperation->notEmpty()) {
				$this->assertEquals([100.0, 100.0], array_column($this->getLines($cOperation->first()['hash']), 'amount'), $case.' : les deux lignes gardent le reste');
			}

		}

	}

	/**
	 * Une opération comptée deux fois, par sa pièce et par une facture rapprochée sans écriture : rien n'en reste, et la
	 * pièce garde pourtant sa ligne de banque.
	 */
	public function testUpdateKeepsTheBankLineOfACashflowCountedTwice(): void {

		if($this->requireAllocationDecor(self::AMOUNT) === FALSE) {
			return;
		}

		foreach([\account\AccountSetting::BANK_ACCOUNT_CLASS, NULL] as $accountNumber) {

			foreach([TRUE, FALSE] as $withIds) {

				$case = 'banque '.($accountNumber ?? 'sans numéro').', '.($withIds ? 'groupe réécrit en place' : 'groupe reconstruit');

				$this->setBankNumber(\account\AccountSetting::BANK_ACCOUNT_CLASS);

				$eCashflow = $this->createAllocatedCashflow(self::AMOUNT);

				$eReconciliation = new \bank\Reconciliation([
					'cashflow' => $eCashflow,
					'source' => \bank\Reconciliation::CASH,
					'amount' => $eCashflow['amount'],
					'paidAt' => $eCashflow['date'],
				]);

				// Sans ReconciliationLib, qui refuserait une opération déjà affectée : l'état se trouve dans les bases
				\bank\Reconciliation::model()->insert($eReconciliation);

				$this->setBankNumber($accountNumber);

				$eCashflow = \bank\CashflowLib::getById($eCashflow['id']);
				$hash = $eCashflow['cOperationCashflow']->first()['operation']['hash'];
				$linesBank = fn(string $hash) => array_values(array_map(
					fn(array $line) => [$line['accountLabel'], $line['type'], $line['amount']],
					array_filter($this->getLines($hash), fn(array $line) => str_starts_with($line['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS))
				));
				$expected = $linesBank($hash);

				$this->assertEquals(0.0, round($eCashflow->getReconciliationMissing() + $eCashflow->getOperationAmount($hash), 2), $case.' : le décor ne laisse rien de l\'opération');
				$this->assertEquals(1, new OperationWriteUi()->formatOperationForUpdate($eCashflow, OperationLib::getByHash($hash))->count(), $case.' : le panneau n\'affiche pas la ligne de banque');

				$_POST = ['description' => ['Pièce corrigée']] + $this->buildInputFromGroup($eCashflow, $withIds);

				$fw = new \FailWatch();

				$cOperation = OperationLib::prepareOperations($this->eStructure, $_POST, 'update', $eCashflow);

				$this->assertTrue($cOperation->notEmpty(), $case.' : la correction est enregistrée '.$fw);

				if($cOperation->notEmpty()) {
					$this->assertEquals($expected, $linesBank($cOperation->first()['hash']), $case.' : la ligne de banque garde son compte, son sens et son montant');
				}

			}

		}

	}

	/**
	 * Une opération comptée en trop, par sa pièce entière et par un règlement rapproché d'une partie : la pièce ramenée à ce que
	 * le règlement laisse prend ce reste, et un montant qui n'est ni le sien ni ce reste est refusé.
	 */
	public function testUpdateTakesTheRemainderOfACashflowCountedInExcess(): void {

		if($this->requireAllocationDecor(self::AMOUNT) === FALSE) {
			return;
		}

		foreach([-200.00, 200.00] as $total) {

			foreach([TRUE, FALSE] as $withIds) {

				foreach(['200' => TRUE, '80' => TRUE, '150' => FALSE] as $amount => $isAccepted) {

					$case = 'opération de '.$total.', '.($withIds ? 'groupe réécrit en place' : 'groupe reconstruit').', pièce envoyée à '.$amount;

					$eCashflow = $this->createAllocatedCashflow($total);

					$eReconciliation = new \bank\Reconciliation([
						'cashflow' => $eCashflow,
						'source' => \bank\Reconciliation::CASH,
						'amount' => $total * 0.6,
						'paidAt' => $eCashflow['date'],
					]);

					// Sans ReconciliationLib, qui refuserait une opération déjà affectée : le rapprochement d'un FEC laisse cet état
					\bank\Reconciliation::model()->insert($eReconciliation);

					$eCashflow = \bank\CashflowLib::getById($eCashflow['id']);
					$_POST = ['amount' => [(string)$amount]] + $this->buildInputFromGroup($eCashflow, $withIds);

					$fw = new \FailWatch();

					$cOperation = OperationLib::prepareOperations($this->eStructure, $_POST, 'update', $eCashflow);

					$this->assertEquals($isAccepted, $cOperation->notEmpty(), $case.' : '.($isAccepted ? 'enregistrée' : 'refusée').' '.$fw);

					if($isAccepted === FALSE) {
						$this->assertTrue($fw->has('Operation::cashflow.unbalanced'), $case.' : le refus dit que le total ne correspond pas');
						continue;
					}

					if($cOperation->notEmpty()) {
						$this->assertEquals([(float)$amount, (float)$amount], array_map(floatval(...), array_column($this->getLines($cOperation->first()['hash']), 'amount')), $case.' : la ligne de banque est au montant de la pièce');
					}

				}

			}

		}

	}

	/**
	 * Le panneau n'affiche pas la ligne de banque. Un formulaire qui l'envoie quand même, ouvert avant qu'elle soit
	 * masquée ou composé à la main, la garderait à côté de sa contrepartie, qui s'écrirait à 0,00 €.
	 */
	public function testThePostedBankLineIsRefused(): void {

		if($this->requireAllocationDecor(self::AMOUNT) === FALSE) {
			return;
		}

		foreach([NULL, '5123'] as $accountNumber) {

			foreach([TRUE, FALSE] as $withIds) {

				$case = 'banque '.($accountNumber ?? 'sans numéro').', '.($withIds ? 'groupe réécrit en place' : 'groupe reconstruit');

				$this->setBankNumber(\account\AccountSetting::BANK_ACCOUNT_CLASS);

				$eCashflow = $this->createAllocatedCashflow(self::AMOUNT);

				$this->setBankNumber($accountNumber);

				$eCashflow = \bank\CashflowLib::getById($eCashflow['id']);

				$_POST = $this->buildInputFromGroup($eCashflow, $withIds, withBankLine: TRUE);

				$this->assertEquals(2, count($_POST['amount']), $case.' : l\'envoi porte la ligne saisie et celle de la banque');

				$fw = new \FailWatch();

				$cOperation = OperationLib::prepareOperations($this->eStructure, $_POST, 'update', $eCashflow);

				$this->assertTrue($cOperation->empty(), $case.' : rien n\'est rendu');
				$this->assertTrue($fw->has('Operation::attach.bankAccount'), $case.' : le refus nomme le compte de la banque '.$fw);

			}

		}

	}

	/** Une opération sans pièce s'écrit au compte de sa banque : sans numéro, elle est refusée, et passe une fois le numéro indiqué. */
	public function testANewEntryAwaitsTheNumberOfTheBank(): void {

		if($this->requireAllocationDecor(self::AMOUNT) === FALSE) {
			return;
		}

		$input = array_diff_key($this->buildInputFromGroup($this->createAllocatedCashflow(self::AMOUNT)), ['hash' => TRUE]);
		$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, self::AMOUNT, 'Virement du décor bancaire');

		$_POST = ['cashflow' => $eCashflow['id']] + $input;

		$this->setBankNumber(NULL);

		$operationsBefore = Operation::model()->count();
		$fw = new \FailWatch();

		$cOperation = OperationLib::prepareOperations($this->eStructure, $_POST, 'create', \bank\CashflowLib::getById($eCashflow['id']));

		$this->assertTrue($cOperation->empty(), 'rien n\'est rendu sans le numéro de la banque');
		$this->assertTrue($fw->has('Operation::cashflow.accountNumberMissing'), 'le refus demande le numéro '.$fw);
		$this->assertEquals($operationsBefore, Operation::model()->count(), 'aucune écriture n\'est créée');

		$this->setBankNumber(\account\AccountSetting::BANK_ACCOUNT_CLASS);

		$cOperation = OperationLib::prepareOperations($this->eStructure, $_POST, 'create', \bank\CashflowLib::getById($eCashflow['id']));

		$this->assertEquals(2, $cOperation->count(), 'la même saisie passe une fois le numéro indiqué');

	}

	/**
	 * Le modèle et non build(), qui refuse le 512 à une banque et de vider le numéro d'une banque rattachée : ce sont les
	 * états que laisse la reprise d'un FEC, pas une saisie.
	 */
	private function setBankNumber(?string $accountNumber): void {

		\bank\BankAccount::model()
			->whereId($this->getBankAccount())
			->update(['accountNumber' => $accountNumber]);

	}

	private function getLines(string $hash): array {

		return Operation::model()
			->select(['id', 'accountLabel', 'type', 'amount', 'description'])
			->whereHash($hash)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getArrayCopy();

	}

	/**
	 * Reconstruit le tableau $_POST attendu par prepareOperations depuis les lignes non bancaires du groupe. Avec les
	 * identifiants, comme les poste le panneau, le groupe se réécrit en place ; sans eux, il se reconstruit.
	 * `$withBankLine` y ajoute la ligne de banque, que le panneau n'envoie pas.
	 */
	private function buildInputFromGroup(\bank\Cashflow $eCashflow, bool $withIds = FALSE, bool $withBankLine = FALSE): array {

		$hash = $this->getAllocationHash($eCashflow);
		$cOperation = OperationLib::getByHash($hash);

		$input = [
			'financialYear' => $this->getFinancialYear()['id'],
			'hash' => $hash,
			'cashflow' => $eCashflow['id'],
			'paymentMethod' => $this->getMethod()['id'],
			'journalCode' => $this->getJournalCode(self::AMOUNT)['id'],
			'paymentDate' => $cOperation->first()['paymentDate'] ?? $cOperation->first()['date'],
		];

		$index = 0;
		foreach($cOperation as $eOperation) {

			// On saute la ligne banque : elle est régénérée automatiquement.
			if($withBankLine === FALSE and \account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::BANK_ACCOUNT_CLASS)) {
				continue;
			}

			if($withIds) {
				$input['id'][$index] = $eOperation['id'];
			}

			$input['accountNumber'][$index] = $eOperation['accountNumber'];
			$input['accountLabel'][$index] = $eOperation['accountLabel'];
			$input['amount'][$index] = (string)$eOperation['amount'];
			$input['type'][$index] = $eOperation['type'];
			$input['date'][$index] = $eOperation['date'];
			$input['description'][$index] = $eOperation['description'];
			$input['document'][$index] = $eOperation['document'];
			$input['vatRate'][$index] = (string)($eOperation['vatRate'] ?? 0);
			$input['vatRule'][$index] = $eOperation['vatRule'] ?? '';
			$input['vatValue'][$index] = '0';
			$input['thirdParty'][$index] = $eOperation['thirdParty']['id'] ?? '';

			$index++;
		}

		return $input;

	}

}
?>
