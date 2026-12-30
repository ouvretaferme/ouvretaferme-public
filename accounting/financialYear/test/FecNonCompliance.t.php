<?php
namespace financialYear;

/**
 * Le contrôle d'un FEC provisoire ne propose un geste qu'à qui peut le faire, et que s'il lève la non-conformité :
 * corriger demande une écriture en cause et la gestion de la comptabilité, renseigner le SIRET demande d'être
 * administrateur de la structure. Les autres lisent le constat.
 *
 * Sur un exercice clôturé, personne n'est invité à corriger. Aucun mode de tenue ni régime de TVA n'entre dans ces conditions.
 *
 * Lancement : dev/test package=financialYear file=FecNonCompliance
 */
class FecNonComplianceTest extends \account\AccountingTest {

	/** Un utilisateur fictif, qu'aucune base ne porte : seul le cache des membres le connaît. */
	const USER = 910104;

	/** Une écriture sans pièce : qui gère la comptabilité est invité à la corriger, un lecteur ne lit que le constat. */
	public function testOperationIsCorrectedByTheAccountingManager(): void {

		$html = $this->renderAs(isAdmin: FALSE, accounting: \structure\Role::FULL, data: ['noDocument' => 1]);

		$this->assertTrue(str_contains($html, $this->getFound()), 'la non-conformité est dite');
		$this->assertTrue(str_contains($html, $this->getCorrect()), 'qui gère la comptabilité est invité à corriger');

		$html = $this->renderAs(isAdmin: FALSE, accounting: \structure\Role::DENIED, data: ['noDocument' => 1]);

		$this->assertTrue(str_contains($html, $this->getFound()), 'la non-conformité est dite au lecteur');
		$this->assertFalse(str_contains($html, $this->getCorrect()), 'sans gérer la comptabilité, aucune invitation à corriger');

	}

	/** Le SIREN seul manque : aucune écriture n'est en cause, seul le lien vers le SIRET reste, à qui peut le suivre. */
	public function testMissingSirenAsksForNoCorrection(): void {

		foreach([
			'administrateur' => [TRUE, \structure\Role::DENIED, TRUE],
			'gestionnaire de la comptabilité' => [FALSE, \structure\Role::FULL, FALSE],
			'lecteur' => [FALSE, \structure\Role::DENIED, FALSE],
		] as $label => [$isAdmin, $accounting, $hasLink]) {

			$html = $this->renderAs($isAdmin, $accounting, ['hasSiren' => FALSE]);

			$this->assertTrue(str_contains($html, $this->getFound()), $label.' : la non-conformité est dite');
			$this->assertTrue(str_contains($html, s("Non renseigné")), $label.' : le SIREN absent est dit');
			$this->assertFalse(str_contains($html, $this->getCorrect()), $label.' : aucune écriture à corriger');
			$this->assertEquals($hasLink, str_contains($html, $this->getUrlUpdate()), $label.' : le lien vers la fiche de la structure');

		}

	}

	/** Un exercice clôturé ne propose aucune correction, même à qui gère la comptabilité, et ne le dit que si une écriture est en cause. */
	public function testClosedFinancialYear(): void {

		$html = $this->renderAs(TRUE, \structure\Role::FULL, ['hasSiren' => FALSE], FinancialYear::CLOSE);

		$this->assertTrue(str_contains($html, $this->getFound()), 'SIREN absent : la non-conformité est dite');
		$this->assertFalse(str_contains($html, $this->getClosed()), 'SIREN absent : aucune écriture en cause');

		$html = $this->renderAs(TRUE, \structure\Role::FULL, ['hasSiren' => FALSE, 'noDocument' => 3], FinancialYear::CLOSE);

		$this->assertTrue(str_contains($html, '2 non-conformités'), 'SIREN et pièces : deux non-conformités');
		$this->assertTrue(str_contains($html, $this->getClosed()), 'pièces : les écritures ne se modifient plus');
		$this->assertFalse(str_contains($html, $this->getCorrect()), 'pièces : aucune invitation à corriger');

	}

	private function getFound(): string {
		return '1 non-conformité a été détectée';
	}

	private function getCorrect(): string {
		return 'Corrigez les écritures';
	}

	private function getClosed(): string {
		return 'exercice clôturé';
	}

	private function getUrlUpdate(): string {
		return '/structure/structure:update?id='.$this->eStructure['id'];
	}

	/**
	 * Le panneau tel qu'un membre du rôle donné le voit, conforme sauf ce que `$data` en dit. Le membre est fictif et posé dans le cache de `MemberLib`,
	 * propriété de processus que le rollback n'annule pas : il est retiré, avec l'utilisateur, avant de rendre la main.
	 */
	private function renderAs(bool $isAdmin, string $accounting, array $data, string $status = FinancialYear::OPEN): string {

		$eFinancialYear = new FinancialYear($this->financialYearByYear('2026')->getArrayCopy());
		$eFinancialYear['status'] = $status;
		$eFinancialYear['closeDate'] = ($status === FinancialYear::CLOSE) ? '2027-01-15' : NULL;

		$eStructure = new \structure\Structure($this->eStructure->getArrayCopy());
		$eStructure['siret'] = '12345678900011';

		$eUserInitial = \user\ConnectionLib::getOnline();
		$property = new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline');
		$cMemberOnlineInitial = $property->getValue();

		$eMember = new \structure\Member([
			'structure' => $this->eStructure['id'],
			'role' => new \structure\Role([
				'admin' => $isAdmin,
				'accounting' => $accounting,
				'selling' => FALSE,
				'planning' => \structure\Role::DENIED,
				'productionAnalyze' => FALSE,
				'productionObserve' => FALSE,
				'commercialisationAnalyze' => FALSE,
			]),
		]);

		\user\ConnectionLib::setOnline(new \user\User(['id' => self::USER]));
		$property->setValue(NULL, [self::USER => new \Collection([$this->eStructure['id'] => $eMember])] + ($cMemberOnlineInitial ?? []));

		try {
			$panel = new FecUi()->getView($eStructure, $eFinancialYear, $data + ['hasSiren' => TRUE, 'noJournal' => 0, 'noDocument' => 0, 'journalBalance' => [], 'cJournalCode' => new \Collection()]);
		} finally {
			$property->setValue(NULL, $cMemberOnlineInitial);
			\user\ConnectionLib::setOnline($eUserInitial);
		}

		return $panel->body;

	}

}
?>
