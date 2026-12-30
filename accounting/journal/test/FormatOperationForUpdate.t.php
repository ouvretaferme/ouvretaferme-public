<?php
namespace journal;

/**
 * Le formulaire de modification n'affiche que les lignes que l'utilisateur a saisies : une écriture de
 * TVA est portée par son écriture d'origine, quel que soit l'ordre des identifiants du groupe.
 *
 * Une saisie insère la TVA après sa ligne, mais une reprise peut l'avoir insérée avant. Affichée comme
 * une ligne, elle postait son identifiant, et la modification réécrivait sur elle l'écriture d'origine,
 * qui gardait un lien vers une ligne de TVA effacée : c'est ce que relève le contrôle d'intégrité
 * de la TVA (vat\DevObserverLib::checkVatRules()).
 *
 * Lancement : dev/test package=journal file=FormatOperationForUpdate
 */
class FormatOperationForUpdateTest extends \Test {

	private const HASH = 'zztestformatupdate-w';

	public function testVatBeforeItsOperationIsNotALine(): void {

		$cOperationFormatted = new OperationWriteUi()->formatOperationForUpdate(new \bank\Cashflow(), $this->group(vatId: 10, chargeId: 12));

		$this->assertEquals([11, 12], $this->getIds($cOperationFormatted), 'la TVA n\'est pas une ligne du formulaire');
		$this->assertEquals(10, $this->getCharge($cOperationFormatted)['vatOperation']['id'], 'elle reste portée par sa ligne d\'origine');

	}

	public function testVatAfterItsOperationIsNotALine(): void {

		$cOperationFormatted = new OperationWriteUi()->formatOperationForUpdate(new \bank\Cashflow(), $this->group(vatId: 12, chargeId: 10));

		$this->assertEquals([10, 11], $this->getIds($cOperationFormatted), 'la TVA n\'est pas une ligne du formulaire');
		$this->assertEquals(12, $this->getCharge($cOperationFormatted)['vatOperation']['id'], 'elle reste portée par sa ligne d\'origine');

	}

	/** Un paiement fait depuis deux banques au même montant : seule la ligne de la banque de l'opération se recalcule. */
	public function testOnlyTheLineOfTheBankOfTheCashflowIsHidden(): void {

		$eCashflow = $this->getCashflow('5122');

		$cOperation = new \Collection([
			10 => new Operation(['id' => 10, 'hash' => self::HASH, 'accountNumber' => '613', 'accountLabel' => '61300000', 'type' => Operation::DEBIT, 'amount' => 100.00, 'operation' => new Operation()]),
			11 => new Operation(['id' => 11, 'hash' => self::HASH, 'accountNumber' => '5121', 'accountLabel' => '51210000', 'type' => Operation::CREDIT, 'amount' => 50.00, 'operation' => new Operation()]),
			12 => new Operation(['id' => 12, 'hash' => self::HASH, 'accountNumber' => '5122', 'accountLabel' => '51220000', 'type' => Operation::CREDIT, 'amount' => 50.00, 'operation' => new Operation()]),
		]);

		$this->assertEquals([10, 11], $this->getIds(new OperationWriteUi()->formatOperationForUpdate($eCashflow, $cOperation)), 'la ligne de l\'autre banque reste dans le formulaire');

	}

	/** Un virement vers une autre banque : la ligne qui le reçoit est au sens inverse, elle reste dans le formulaire. */
	public function testTheLineOfTheReceivingBankIsDisplayed(): void {

		$eCashflow = $this->getCashflow(NULL);

		$cOperation = new \Collection([
			10 => new Operation(['id' => 10, 'hash' => self::HASH, 'accountNumber' => '5122', 'accountLabel' => '51220000', 'type' => Operation::DEBIT, 'amount' => 50.00, 'operation' => new Operation()]),
			11 => new Operation(['id' => 11, 'hash' => self::HASH, 'accountNumber' => '5121', 'accountLabel' => '51210000', 'type' => Operation::CREDIT, 'amount' => 50.00, 'operation' => new Operation()]),
		]);

		$this->assertEquals([10], $this->getIds(new OperationWriteUi()->formatOperationForUpdate($eCashflow, $cOperation)), 'la ligne de la banque de l\'opération se recalcule, celle qui reçoit reste');

	}

	/** Une charge payée depuis deux banques à des montants différents : seule la ligne au montant de l'opération se recalcule. */
	public function testALineOfAnotherAmountIsDisplayed(): void {

		$cOperation = new \Collection([
			10 => new Operation(['id' => 10, 'hash' => self::HASH, 'accountNumber' => '613', 'accountLabel' => '61300000', 'type' => Operation::DEBIT, 'amount' => 80.00, 'operation' => new Operation()]),
			11 => new Operation(['id' => 11, 'hash' => self::HASH, 'accountNumber' => '5121', 'accountLabel' => '51210000', 'type' => Operation::CREDIT, 'amount' => 30.00, 'operation' => new Operation()]),
			12 => new Operation(['id' => 12, 'hash' => self::HASH, 'accountNumber' => '5122', 'accountLabel' => '51220000', 'type' => Operation::CREDIT, 'amount' => 50.00, 'operation' => new Operation()]),
		]);

		$this->assertEquals([10, 11], $this->getIds(new OperationWriteUi()->formatOperationForUpdate($this->getCashflow(NULL), $cOperation)), 'la ligne de 30,00 € reste dans le formulaire');

	}

	/**
	 * Une opération de 50,00 € dont un rapprochement règle 30,00 € : sa ligne est celle des 20,00 € restants, pas celle
	 * que l'autre banque paie au montant entier.
	 */
	public function testTheLineOfAPartlySettledCashflowIsHidden(): void {

		$eCashflow = $this->getCashflow(NULL);
		$eCashflow['cReconciliation'] = new \Collection([new \bank\Reconciliation(['accountingHash' => NULL, 'amount' => -30.00])]);

		$cOperation = new \Collection([
			10 => new Operation(['id' => 10, 'hash' => self::HASH, 'accountNumber' => '613', 'accountLabel' => '61300000', 'type' => Operation::DEBIT, 'amount' => 70.00, 'operation' => new Operation()]),
			11 => new Operation(['id' => 11, 'hash' => self::HASH, 'accountNumber' => '5121', 'accountLabel' => '51210000', 'type' => Operation::CREDIT, 'amount' => 20.00, 'operation' => new Operation()]),
			12 => new Operation(['id' => 12, 'hash' => self::HASH, 'accountNumber' => '5122', 'accountLabel' => '51220000', 'type' => Operation::CREDIT, 'amount' => 50.00, 'operation' => new Operation()]),
		]);

		$this->assertEquals([10, 12], $this->getIds(new OperationWriteUi()->formatOperationForUpdate($eCashflow, $cOperation)), 'la ligne de 50,00 € reste dans le formulaire');

	}

	/** Deux lignes de banque du même sens, dont aucune n'est au montant de l'opération : rien ne dit laquelle est la sienne. */
	public function testTwoLinesOfOtherAmountsAreDisplayed(): void {

		$cOperation = new \Collection([
			10 => new Operation(['id' => 10, 'hash' => self::HASH, 'accountNumber' => '613', 'accountLabel' => '61300000', 'type' => Operation::DEBIT, 'amount' => 70.00, 'operation' => new Operation()]),
			11 => new Operation(['id' => 11, 'hash' => self::HASH, 'accountNumber' => '5121', 'accountLabel' => '51210000', 'type' => Operation::CREDIT, 'amount' => 30.00, 'operation' => new Operation()]),
			12 => new Operation(['id' => 12, 'hash' => self::HASH, 'accountNumber' => '5122', 'accountLabel' => '51220000', 'type' => Operation::CREDIT, 'amount' => 40.00, 'operation' => new Operation()]),
		]);

		$this->assertEquals([10, 11, 12], $this->getIds(new OperationWriteUi()->formatOperationForUpdate($this->getCashflow(NULL), $cOperation)), 'les deux lignes restent dans le formulaire');

	}

	/** Une pièce dont la ligne de banque manque : sa seule ligne 512 est un écart de quelques centimes, qui reste à corriger. */
	public function testAGapOnTheBankAccountIsDisplayed(): void {

		$cOperation = new \Collection([
			10 => new Operation(['id' => 10, 'hash' => self::HASH, 'accountNumber' => '613', 'accountLabel' => '61300000', 'type' => Operation::DEBIT, 'amount' => 50.00, 'operation' => new Operation()]),
			11 => new Operation(['id' => 11, 'hash' => self::HASH, 'accountNumber' => '5121', 'accountLabel' => '51210000', 'type' => Operation::CREDIT, 'amount' => 0.04, 'operation' => new Operation()]),
		]);

		$this->assertEquals([10, 11], $this->getIds(new OperationWriteUi()->formatOperationForUpdate($this->getCashflow(NULL), $cOperation)), 'l\'écart reste dans le formulaire');

	}

	/** Une dépense dont la seule ligne de banque est une entrée : elle n'est pas celle de l'opération. */
	public function testALineOfTheOtherDirectionIsDisplayed(): void {

		$cOperation = new \Collection([
			10 => new Operation(['id' => 10, 'hash' => self::HASH, 'accountNumber' => '613', 'accountLabel' => '61300000', 'type' => Operation::CREDIT, 'amount' => 30.00, 'operation' => new Operation()]),
			11 => new Operation(['id' => 11, 'hash' => self::HASH, 'accountNumber' => '5121', 'accountLabel' => '51210000', 'type' => Operation::DEBIT, 'amount' => 30.00, 'operation' => new Operation()]),
		]);

		$this->assertEquals([10, 11], $this->getIds(new OperationWriteUi()->formatOperationForUpdate($this->getCashflow(NULL), $cOperation)), 'l\'entrée reste dans le formulaire');

	}

	/** Une opération de 50,00 € que rien d'autre ne règle, sur une banque au numéro donné. */
	private function getCashflow(?string $accountNumber): \bank\Cashflow {

		return new \bank\Cashflow([
			'id' => 1,
			'type' => \bank\Cashflow::DEBIT,
			'amount' => -50.00,
			'account' => new \bank\BankAccount(['id' => 1, 'accountNumber' => $accountNumber]),
			'cReconciliation' => new \Collection(),
			'cOperationCashflow' => new \Collection(),
		]);

	}

	private function getIds(\Collection $cOperation): array {

		$ids = $cOperation->getColumn('id');
		sort($ids);

		return $ids;

	}

	private function getCharge(\Collection $cOperation): Operation {

		return $cOperation->find(fn($eOperation) => $eOperation['accountNumber'] === '613', limit: 1, default: new Operation());

	}

	/** Une charge, sa TVA et le fournisseur, triés par identifiant comme getByHash() les rend. */
	private function group(int $vatId, int $chargeId): \Collection {

		$cOperation = new \Collection([
			$vatId => new Operation(['id' => $vatId, 'accountNumber' => '44566', 'accountLabel' => '44566000', 'amount' => 20.00, 'operation' => new Operation(['id' => $chargeId])]),
			11 => new Operation(['id' => 11, 'accountNumber' => '401', 'accountLabel' => '40100000', 'amount' => 120.00, 'operation' => new Operation()]),
			$chargeId => new Operation(['id' => $chargeId, 'accountNumber' => '613', 'accountLabel' => '61300000', 'amount' => 100.00, 'operation' => new Operation()]),
		]);

		$cOperation->sort('id');

		return $cOperation;

	}

}
