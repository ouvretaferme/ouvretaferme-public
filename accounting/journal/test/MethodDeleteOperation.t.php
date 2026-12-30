<?php
namespace journal;

/**
 * Un mode de règlement cité par une écriture ne se supprime pas, et un mode utilisé n'offre pas sa suppression.
 *
 * Une écriture saisie au journal avec un mode personnalisé ne crée aucun règlement : seul `journal\Operation`
 * garde le mode. Supprimé, il laisserait à l'écriture un id sans nom, que le détail de l'écriture, le livre des
 * recettes et l'archive de l'exercice afficheraient vide. La suppression se refuse comme pour un mode utilisé par
 * une vente, et le mode reste désactivable.
 *
 * Lancement : dev/test package=journal file=MethodDeleteOperation
 */
class MethodDeleteOperationTest extends \account\AccountingTest {

	private function createMethod(): \payment\Method {

		$eMethod = new \payment\Method([
			'structure' => $this->eStructure,
			'fqn' => NULL,
			'name' => 'Mode du test de suppression '.uniqid(),
			'online' => FALSE,
			'status' => \payment\Method::ACTIVE,
		]);

		\payment\MethodLib::create($eMethod);

		return $eMethod;

	}

	private function createOperation(\payment\Method $eMethod, string $accountingMode, bool $hasVat): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		// Sans build() : l'écran de l'exercice refuse de changer la tenue d'un exercice qui porte des écritures
		\financialYear\FinancialYear::model()->update($eFinancialYear, [
			'accountingMode' => $accountingMode,
			'accountingType' => match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => \financialYear\FinancialYear::ACCRUAL,
				\financialYear\FinancialYear::CASH_RECEIPTS => \financialYear\FinancialYear::CASH,
			},
		]);

		// Sans build() : l'assujettissement se choisit dans la configuration, le cas ne lit que la suppression du mode
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$eOperation = new Operation([
			'financialYear' => $eFinancialYear,
			'date' => '2026-03-12',
			'accountNumber' => '512',
			'accountLabel' => \account\AccountLabelLib::pad('512'),
			'journalCode' => JournalCodeLib::getByCode(JournalSetting::JOURNAL_CODE_OD),
			'hash' => OperationLib::generateHash(JournalSetting::HASH_LETTER_WRITE),
			'description' => 'Écriture saisie avec un mode personnalisé',
			'type' => Operation::DEBIT,
			'amount' => 25.00,
			'paymentDate' => '2026-03-12',
			'paymentMethod' => $eMethod,
		]);

		// Sans build() : le test pose l'écriture telle que la saisie l'écrit, le mode et sa structure ne sont pas l'objet ici
		$eOperation['occurredAt'] = $eOperation['date'];
		Operation::model()->insert($eOperation);

	}

	private function exists(\payment\Method $eMethod): bool {
		return \payment\Method::model()->whereId($eMethod['id'])->exists();
	}

	public function testMethodCitedByAnOperationIsKept(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$regime = $accountingMode.($hasVat ? ' assujettie' : ' non assujettie');

			$eMethod = $this->createMethod();
			$this->createOperation($eMethod, $accountingMode, $hasVat);

			$fw = new \FailWatch();
			\payment\MethodLib::delete(\payment\MethodLib::getById($eMethod['id']));

			$this->assertTrue($fw->has('Method::deleteOperationUsed'), $regime.' : la suppression d\'un mode cité par une écriture est refusée');
			$this->assertTrue($this->exists($eMethod), $regime.' : le mode reste en base');

		});

	}

	public function testMethodWithoutOperationIsDeleted(): void {

		$eMethod = $this->createMethod();

		$fw = new \FailWatch();
		\payment\MethodLib::delete(\payment\MethodLib::getById($eMethod['id']));

		$this->assertTrue($fw->ok(), 'un mode qu\'aucune écriture ne cite se supprime');
		$this->assertFalse($this->exists($eMethod), 'le mode n\'est plus en base');

	}

	/** Les modes de la structure tels que la page les prépare, indexés par id. */
	private function getManaged(): \Collection {

		$cMethod = \payment\MethodLib::getByStructure($this->eStructure, NULL, FALSE);
		\payment\MethodLib::fillUsed($this->eStructure, $cMethod);

		foreach($cMethod as $eMethod) {
			$eMethod['statusUpdatable'] = TRUE;
		}

		return $cMethod;

	}

	/** La confirmation demandée avant de supprimer un mode, NULL quand l'écran n'offre pas la suppression. */
	private function getDeleteConfirm(\Collection $cMethod, \payment\Method $eMethod): ?string {

		$h = new \payment\MethodUi()->getManage($this->eStructure, NULL, $cMethod, new \Collection(), new \Collection());

		if(preg_match('/<a data-ajax="\/payment\/method:doDelete" post-id="'.$eMethod['id'].'"([^>]*)>/', $h, $matches) === 0) {
			return NULL;
		}

		return preg_match('/ data-confirm="([^"]+)"/', $matches[1], $confirm) === 1 ? $confirm[1] : '';

	}

	private function createPayment(\payment\Method $eMethod): void {

		// Sans build() : seul le mode que cite le règlement est l'objet du cas
		$ePayment = new \payment\Payment([
			'source' => \payment\Payment::SALE,
			'structure' => $this->eStructure,
			'amountIncludingVat' => 25.00,
			'method' => $eMethod,
			'methodName' => $eMethod['name'],
			'status' => \payment\Payment::PAID,
			'paidAt' => '2026-03-12',
		]);

		\payment\Payment::model()->insert($ePayment);

	}

	private function createRegister(\payment\Method $eMethod): \cash\Register {

		// Sans build() : seul le mode que cite le cahier est l'objet du cas
		$eRegister = new \cash\Register(['paymentMethod' => $eMethod]);
		\cash\Register::model()->insert($eRegister);

		return $eRegister;

	}

	public function testUsedMethodOffersNoDeletion(): void {

		$eMethodPayment = $this->createMethod();
		$this->createPayment($eMethodPayment);

		$eMethodRegister = $this->createMethod();
		$eRegister = $this->createRegister($eMethodRegister);

		$eMethodReceived = $this->createMethod();
		$eRegisterMethod = new \cash\RegisterMethod(['register' => $eRegister, 'paymentMethod' => $eMethodReceived]);
		\cash\RegisterMethod::model()->insert($eRegisterMethod);

		$eMethodOperation = $this->createMethod();
		$this->createOperation($eMethodOperation, \financialYear\FinancialYear::ACCOUNTING, TRUE);

		$eMethodUnused = $this->createMethod();

		$cMethod = $this->getManaged();

		foreach([
			'deleteUsed' => [$eMethodPayment, 'un règlement'],
			'deleteCashUsed' => [$eMethodRegister, 'un cahier de caisse'],
			'deleteOperationUsed' => [$eMethodOperation, 'une écriture'],
		] as $fail => [$eMethod, $source]) {

			$this->assertTrue($cMethod[$eMethod['id']]['used'], 'cité par '.$source.', le mode est utilisé');
			$this->assertEquals(NULL, $this->getDeleteConfirm($cMethod, $eMethod), 'cité par '.$source.', sa suppression n\'est pas offerte');

			// L'écran et le refus lisent les mêmes sources
			$fw = new \FailWatch();
			\payment\MethodLib::delete(\payment\MethodLib::getById($eMethod['id']));
			$this->assertTrue($fw->has('Method::'.$fail), 'cité par '.$source.', sa suppression est refusée');

		}

		$this->assertTrue($cMethod[$eMethodReceived['id']]['used'], 'reçu par un cahier, le mode est utilisé');
		$this->assertEquals(NULL, $this->getDeleteConfirm($cMethod, $eMethodReceived), 'reçu par un cahier, sa suppression n\'est pas offerte');

		$this->assertFalse($cMethod[$eMethodUnused['id']]['used'], 'un mode que rien ne cite n\'est pas utilisé');
		$this->assertTrue(($this->getDeleteConfirm($cMethod, $eMethodUnused) ?? '') !== '', 'sa suppression est offerte, avec une confirmation');

	}

	public function testDefaultMethodNeverOffersDeletion(): void {

		$cMethod = $this->getManaged();
		$cMethodDefault = $cMethod->find(fn(\payment\Method $eMethod) => $eMethod['fqn'] !== NULL);

		$this->assertTrue($cMethodDefault->notEmpty(), 'la structure a des modes fournis par défaut');

		foreach($cMethodDefault as $eMethod) {
			$this->assertEquals(NULL, $this->getDeleteConfirm($cMethod, $eMethod), $eMethod['fqn'].' : la suppression n\'est pas offerte');
		}

	}

	public function testWithoutAccountingOnlyPaymentsCount(): void {

		$eFeature = $this->eStructure->conf(\structure\Feature::class);
		$hasAccounting = $eFeature['hasAccounting'];

		$eMethodPayment = $this->createMethod();
		$this->createPayment($eMethodPayment);

		$eMethodUnused = $this->createMethod();

		// En mémoire : le réglage est gardé pour le processus, et l'annulation de la transaction ne le rendrait pas
		$eFeature['hasAccounting'] = FALSE;

		try {
			$cMethod = $this->getManaged();
		} finally {
			$eFeature['hasAccounting'] = $hasAccounting;
		}

		$this->assertEquals(NULL, $this->getDeleteConfirm($cMethod, $eMethodPayment), 'sans comptabilité, un mode cité par un règlement n\'offre pas sa suppression');
		$this->assertTrue(($this->getDeleteConfirm($cMethod, $eMethodUnused) ?? '') !== '', 'sans comptabilité, un mode inutilisé l\'offre');

	}

}
?>
