<?php
namespace overview;

/**
 * Le menu d'un compte affiche son numéro en texte : repris d'un fichier d'écritures, il peut porter autre chose que
 * des chiffres. Il l'encode lui-même, donc l'écran qui l'appelle lui passe le numéro tel quel, sans quoi il
 * s'afficherait encodé deux fois.
 *
 * Test pur : aucune base, la structure, l'exercice et l'écriture sont montés en mémoire, sans écriture.
 *
 * Lancement : dev/test package=overview file=DropdownClass
 */
class DropdownClassTest extends \Test {

	const ACCOUNT = '512"><svg onload=x>';

	private \structure\Structure $eStructure;
	private \financialYear\FinancialYear $eFinancialYear;

	public function setUp(): void {

		parent::setUp();

		$this->eStructure = new \structure\Structure(['id' => 1]);
		$this->eFinancialYear = new \financialYear\FinancialYear(['id' => 1, 'startDate' => '2026-01-01', 'endDate' => '2026-12-31', 'accountingMode' => \financialYear\FinancialYear::ACCOUNTING]);

		// Le lien d'une écriture se construit sur la structure connectée
		\structure\Structure::setConnected($this->eStructure);

	}

	public function tearDown(): void {

		\structure\Structure::resetConnected();

		parent::tearDown();

	}

	public function testClassIsEscaped(): void {

		$this->assertEscaped(new CommonUi()->getDropdownClass($this->eStructure, $this->eFinancialYear, self::ACCOUNT), 5, 'le bouton, le titre et les trois liens');
		$this->assertEscaped(new CommonUi()->getDropdownClass($this->eStructure, $this->eFinancialYear, self::ACCOUNT, isBadge: TRUE), 5, 'la marque du livre-journal, le titre et les trois liens');

	}

	public function testLabelIsEscaped(): void {

		$h = new CommonUi()->getDropdownClass($this->eStructure, $this->eFinancialYear, '512', label: self::ACCOUNT);

		$this->assertEscaped($h, 2, 'le bouton et le titre d\'un numéro raccourci');

	}

	public function testJournalList(): void {

		$this->assertEscaped($this->getJournalList(), 5, 'livre journal');

	}

	private function assertEscaped(string $h, int $expected, string $screen): void {

		$this->assertEquals($expected, substr_count($h, encode(self::ACCOUNT)), $screen.' : le numéro s\'affiche encodé');
		$this->assertFalse(str_contains($h, '<svg'), $screen.' : jamais en HTML');
		$this->assertFalse(str_contains($h, encode(encode(self::ACCOUNT))), $screen.' : jamais encodé deux fois');

	}

	private function getJournalList(): string {

		$eOperation = new \journal\Operation([
			'id' => 1,
			'hash' => 'abc',
			'date' => '2026-03-01',
			'accountLabel' => self::ACCOUNT,
			'accountNumber' => '512',
			'description' => 'Virement',
			'document' => NULL,
			'type' => \journal\Operation::DEBIT,
			'amount' => 10.0,
			'thirdParty' => new \thirdParty\ThirdParty(),
			'cOperationCashflow' => new \Collection(),
		]);

		return new \journal\JournalUi()->list($this->eStructure, NULL, new \Collection([$eOperation]), $this->eFinancialYear, readonly: TRUE, displayOccurred: FALSE);

	}

}
?>
