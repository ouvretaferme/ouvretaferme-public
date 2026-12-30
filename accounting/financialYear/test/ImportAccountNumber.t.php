<?php
namespace financialYear;

/**
 * Le numéro de compte d'un FEC : `ImportLib::normalizeAccount()` retire ce qui ouvrirait une balise ou un attribut, dans
 * les deux lectures du fichier, et garde les formes que les cabinets écrivent. Les écrans encodent le numéro, dans le
 * texte et dans l'adresse, pour un compte déjà en base.
 *
 * Lancement : dev/test package=financialYear file=ImportAccountNumber
 */
class ImportAccountNumberTest extends \account\AccountingTest {

	const HEADER = 'JournalCode|JournalLib|EcritureNum|EcritureDate|CompteNum|CompteLib|CompAuxNum|CompAuxLib|PieceRef|PieceDate|EcritureLib|Debit|Credit|EcritureLet|DateLet|ValidDate|Montantdevise|Idevise';

	const HOSTILE = '401<b>"&A';

	/** Les formes relevées sur les fichiers de la dev : aucune ne change, donc aucune ne se refuse. */
	public function testLegitimateFormsAreKept(): void {

		foreach(['401', '6010000', '401DUPONT', '401C&A', '401 Ab', '401A.', '401A..', '401Martin', '401A1B2', '411000000012345'] as $account) {
			$this->assertEquals($account, ImportLib::normalizeAccount($account), $account);
		}

	}

	public function testMarkupIsRemovedByBothReadings(): void {

		$content = self::HEADER."\n".'AC|Achats|1|20260310|401<b>"x|Fournisseur|||F1|20260310|Achat|0,00|10,00|||20260310||';

		$this->assertEquals([], ImportLib::checkFormat($content, '|'), 'le fichier n\'est pas refusé');

		$lines = iterator_to_array(ImportLib::extractLines($content, '|'), FALSE);

		$this->assertEquals(1, count($lines));
		$this->assertEquals('401bx', $lines[0][\preaccounting\FecLib::FEC_COLUMN_ACCOUNT_LABEL], 'lecture des à-nouveaux');

		$headerModel = FecLib::HEADER_MODEL_DEBIT_CREDIT;

		foreach(array_slice(explode("\n", $content), 1) as $line) {
			$cols = ImportLib::extractLineElements('|', $line, explode('|', self::HEADER), $headerModel);
			$this->assertEquals('401bx000', $cols[\preaccounting\FecLib::FEC_COLUMN_ACCOUNT_LABEL], 'lecture des écritures');
		}

	}

	public function testScreensEncodeTheNumber(): void {

		$eStructure = \structure\StructureLib::getById(self::STRUCTURE);

		$html = new \vat\VatUi()->getOpeningReport($eStructure, [
			'amount' => 10.0,
			'eFinancialYear' => $this->financialYearByYear('2026'),
			'byClass' => [self::HOSTILE => 10.0],
			'accountLabelCharge' => '67800000',
			'deadline' => NULL,
			'deadlineFrom' => '2024-01-01',
			'isWithinDeadline' => TRUE,
			'precision' => 0,
			'cOperationOrigin' => new \Collection(),
		], \vat\Declaration::CA3, FALSE);

		$this->assertEncoded($html, 2, 'la TVA reprise aux à-nouveaux');

		$check = [
			'key' => 'social',
			'balances' => [self::HOSTILE => [
				'accountLabel' => 'Cotisations',
				'charge' => 100.0,
				'stated' => 120.0,
				'gap' => -20.0,
				'eFile' => new File(),
				'entry' => [],
				'eReconciliation' => new Reconciliation(),
				'eAccount' => new \account\Account(),
				'hasOwnAccount' => FALSE,
			]],
			'debt' => 0.0,
			'paid' => 0.0,
			'otherSocialAccounts' => [['accountLabel' => self::HOSTILE, 'total' => 50.0]],
		];

		$html = new \ReflectionMethod(FinancialYearUi::class, 'closeCheckSocial')->invoke(new FinancialYearUi(), $eStructure, $this->financialYearByYear('2025'), $check);

		$this->assertEncoded($html, 1, 'le rapprochement des cotisations');

	}

	private function assertEncoded(string $html, int $minimum, string $label): void {

		$this->assertFalse(str_contains($html, '401<b>'), $label.' : aucune balise du numéro');
		$this->assertTrue(substr_count($html, encode(self::HOSTILE)) >= $minimum, $label.' : le numéro se lit encodé');
		$this->assertTrue(str_contains($html, 'accountLabel='.urlencode(self::HOSTILE)), $label.' : l\'adresse garde le numéro entier, esperluette comprise');

	}

}
?>
