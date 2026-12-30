<?php
namespace bank;

/**
 * Une opération bancaire supprimée ne se marque plus « sans justificatif » ni « justificatif manquant » : son statut de
 * justificatif ne compte plus dans aucun suivi, et la marquer ferait croire qu'elle y compte encore
 * (`Cashflow::acceptProof()`, lu par `acceptProofStatus()`).
 *
 * L'action se joue entière, sur une opération au débit et d'une date ouverte, que seule la suppression ferme.
 *
 * Lancement : dev/test package=bank file=CashflowProofDeleted
 */
class CashflowProofDeletedTest extends BankFixtureTest {

	public function testDeletedCashflowRefusesProofStatus(): void {

		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -18.40, 'Achat de ficelle (test)', '2026-08-15');

		$this->assertEquals(\ReloadAction::class, $this->executeProofStatus($eCashflow, Cashflow::NOT_REQUIRED), 'une opération active se marque sans justificatif');

		CashflowLib::deleteCasfhlow(CashflowLib::getById($eCashflow['id']));

		$this->assertEquals(Cashflow::DELETED, CashflowLib::getById($eCashflow['id'])['status'], 'l\'opération est supprimée');

		// Retirer la marque ne demande aucun motif : seul l'état de l'opération peut refuser le geste
		$action = $this->executeProofStatus($eCashflow, NULL);

		$this->assertEquals(\NotExpectedAction::class, $action, 'une opération supprimée ne se marque plus');
		$this->assertEquals(Cashflow::NOT_REQUIRED, $this->readProofStatus($eCashflow), 'et son statut reste celui d\'avant la suppression');

	}

	private function readProofStatus(Cashflow $eCashflow): ?string {

		return Cashflow::model()
			->select('proofStatus')
			->whereId($eCashflow['id'])
			->getValue('proofStatus');

	}

	/**
	 * Joue `bank/cashflow:doUpdateProofStatus` sous l'auteur du décor et rend la classe de l'action levée.
	 */
	private function executeProofStatus(Cashflow $eCashflow, ?string $proofStatus): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::AUTHOR)->get());

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'POST');

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];

		$_GET = [];
		$_POST = [
			'id' => (string)$eCashflow['id'],
			// Un formulaire poste la chaîne vide pour « aucun statut », que build() lit NULL
			'proofStatus' => (string)$proofStatus,
		];
		$_REQUEST = $_POST + ['structure' => (string)static::STRUCTURE];

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, 'bank/cashflow:doUpdateProofStatus'), new \stdClass());
			return 'aucune action';
		} catch(\FailAction $action) {
			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);
			return \FailAction::class.' '.(is_string($fail) ? $fail : $fail->getLast());
		} catch(\Action $action) {
			return get_class($action);
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
			\user\ConnectionLib::setOnline($eUserInitial);
		}

	}

}
?>
