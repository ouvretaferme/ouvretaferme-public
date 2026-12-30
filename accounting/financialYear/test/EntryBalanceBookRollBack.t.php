<?php
namespace financialYear;

/**
 * Le refus de l'ouverture qui suit un livre tombe dans la transaction de `FinancialYearLib::openFinancialYear()`,
 * que son `rollBack()` défait.
 *
 * Lancement : dev/test package=financialYear file=EntryBalanceBookRollBack
 */
class EntryBalanceBookRollBackTest extends EntryBalanceBookFixtureTest {

	/**
	 * L'ouverture qui suit un livre, lancée sans le solde du compte bancaire, est refusée par OpeningLib::open() dans
	 * la transaction de FinancialYearLib::openFinancialYear(), qu'elle défait avant de lever : le nouvel exercice et la
	 * fiche restent tels qu'avant l'ouverture, et plus aucune transaction ne reste ouverte qu'une écriture de la page
	 * validerait ensuite.
	 */
	public function testOpeningRefusedWritesNothing(): void {

		$this->setAdminOnline();

		[$eFinancialYearPrevious, $eFinancialYearNext] = $this->createYears(1952);

		$eAssetMachine = $this->createAsset('2154', 50000.00, '1950-01-01');

		$this->closePreviousYear($eFinancialYearPrevious);

		$initial = $this->getOpeningState($eFinancialYearNext, $eAssetMachine);
		$this->assertEquals([NULL, 0, 50000.0], $initial, 'l\'exercice attend son ouverture, la fiche porte sa valeur d\'origine');

		$fail = NULL;

		try {
			FinancialYearLib::openFinancialYear($eFinancialYearNext, []);
		} catch(\FailAction $e) {
			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($e);
		}

		$this->assertEquals('FinancialYear::opening.check', $fail, 'l\'ouverture sans le solde du compte bancaire est refusée');

		$this->assertFalse(FinancialYear::model()->inTransaction(), 'plus aucune transaction ouverte');

		$this->assertEquals($initial, $this->getOpeningState($eFinancialYearNext, $eAssetMachine), 'l\'ouverture refusée n\'a rien écrit');

	}

	/** Ce que l'ouverture écrit : la date d'ouverture de l'exercice, ses écritures et la valeur de la fiche. */
	private function getOpeningState(FinancialYear $eFinancialYear, \asset\Asset $eAsset): array {

		return [
			FinancialYear::model()->whereId($eFinancialYear)->getValue('openDate'),
			\journal\Operation::model()->whereFinancialYear($eFinancialYear)->count(),
			\asset\Asset::model()->whereId($eAsset)->getValue('value'),
		];

	}

}
?>
