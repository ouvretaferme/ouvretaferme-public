<?php
namespace proof;

/**
 * Une structure sans aucun exercice télécharge ses justificatifs : l'archive se découpe alors par année
 * civile de la date du justificatif, ou de son dépôt sans date, avec le contenu et les chemins de l'archive
 * d'un exercice. Une structure qui a un exercice garde le découpage par exercice (`ExportFinancialYear.t.php`).
 *
 * La structure du décor porte des exercices : chaque cas les retire dans sa transaction, après ses dépôts,
 * et oublie ce que la requête en savait.
 *
 * Lancement : dev/test package=proof file=ExportWithoutFinancialYear
 */
class ExportWithoutFinancialYearTest extends ProofFixtureTest {

	public function testWithoutFinancialYearByCalendarYear(): void {

		$year = \Clock::year();

		$eProofDated = $this->setDate($this->depositOk(name: 'sans-exercice.pdf'), '2023-05-10');
		$eProofUndated = $this->depositOk(name: 'sans-exercice-sans-date.pdf');

		$this->removeFinancialYears();

		$this->assertTrue(ExportLib::getFinancialYears()->empty(), 'contrôle du décor : aucun exercice à proposer');

		$years = ExportLib::getYears();

		$this->assertTrue(in_array(2023, $years, TRUE), 'l\'année de la date du justificatif est proposée');
		$this->assertTrue(in_array($year, $years, TRUE), 'l\'année du dépôt d\'un justificatif sans date est proposée');
		$this->assertEquals($years, array_values(array_unique($years)), 'chaque année une seule fois');

		$yearsSorted = $years;
		rsort($yearsSorted);

		$this->assertEquals($yearsSorted, $years, 'la plus récente en tête');

		$cProof2023 = ExportLib::getByYear(2023, ProofUi::p('folder')->values);

		$this->assertTrue($cProof2023->offsetExists($eProofDated['id']), 'daté de 2023, il part avec 2023');
		$this->assertFalse($cProof2023->offsetExists($eProofUndated['id']), 'sans date, il ne part pas avec l\'année d\'une autre date');
		$this->assertEquals('2023-05/2023-05-10 sans-exercice.pdf', $cProof2023[$eProofDated['id']]['exportPath'], 'rangé par mois comme dans l\'archive d\'un exercice');

		$cProofYear = ExportLib::getByYear($year, ProofUi::p('folder')->values);

		$this->assertTrue($cProofYear->offsetExists($eProofUndated['id']), 'sans date, il part avec l\'année de son dépôt');
		$this->assertFalse($cProofYear->offsetExists($eProofDated['id']), 'daté de 2023, il ne part pas avec l\'année de son dépôt');

	}

	public function testLoanRunsIntoLaterYears(): void {

		$year = \Clock::year();

		$eProof = $this->setDate($this->depositOk(name: 'sans-exercice-emprunt.pdf'), '2023-05-10');
		$eProof['folder'] = Proof::LOAN;
		ProofLib::update($eProof, ['folder']);

		$this->depositOk(name: 'sans-exercice-annee.pdf');

		$this->removeFinancialYears();

		$this->assertTrue(ExportLib::getByYear(2023, ProofUi::p('folder')->values)->offsetExists($eProof['id']), 'un contrat d\'emprunt part avec l\'année de sa date');
		$this->assertTrue(ExportLib::getByYear($year, ProofUi::p('folder')->values)->offsetExists($eProof['id']), 'et avec chaque année qui suit, où il court (DO-9)');
		$this->assertFalse(ExportLib::getByYear(2022, ProofUi::p('folder')->values)->offsetExists($eProof['id']), 'pas avec une année qui précède sa date');

	}

	public function testTrashIsNotArchived(): void {

		$eProof = $this->depositOk(name: 'sans-exercice-corbeille.pdf');
		ProofLib::delete($eProof);

		$this->removeFinancialYears();

		$this->assertFalse(ExportLib::getByYear(\Clock::year(), ProofUi::p('folder')->values)->offsetExists($eProof['id']), 'la corbeille ne part pas');

	}

	public function testWithFinancialYearNoCalendarYear(): void {

		$this->depositOk(name: 'avec-exercice.pdf');

		$this->assertTrue(\financialYear\FinancialYearLib::getAll()->notEmpty(), 'contrôle du décor : la structure porte un exercice');
		$this->assertEquals([], ExportLib::getYears(), 'avec un exercice, l\'archive reste découpée par exercice');

	}

	/** Les exercices de la structure retirés dans la transaction du cas, comme ceux d'une structure qui n'en a jamais créé. */
	private function removeFinancialYears(): void {

		// Sans `FinancialYearLib::delete()`, qui refuse de retirer un exercice qui porte des écritures : ce cas ne veut que
		// l'absence d'exercice, et l'annulation de la transaction rend ceux du décor
		\financialYear\FinancialYear::model()
			->where(TRUE)
			->delete();

		\financialYear\FinancialYearLib::deleteCache(\structure\Structure::getConnected());

	}

	/** La date posée sans `build()`, qui la contrôle contre les exercices que ces cas retirent ensuite. */
	private function setDate(Proof $eProof, string $date): Proof {

		$eProof['date'] = $date;

		ProofLib::update($eProof, ['date']);

		return $this->reload($eProof);

	}

}
?>
