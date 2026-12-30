<?php
namespace loan;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Le tableau d'amortissement d'un emprunt au téléphone : une échéance y garde ses intérêts et son capital, que la tête
 * nomme une fois dans l'ordre où le rang les écrit, et une année les siens, avec son total et le capital restant dû.
 *
 * Les échéances sont écrites à la main, aucune base n'est lue. Le rendu à 360 px se juge dans Chrome.
 *
 * Lancement : dev/test package=loan file=PhoneSchedule
 */
class PhoneScheduleTest extends \Test {

	use \main\PhoneFixture;

	/** Une échéance réglée, puis le solde anticipé, qui n'a pas de numéro. */
	public function testARowKeepsItsInterestAndItsCapital(): void {

		$document = $this->getPhoneDocument($this->getTable());

		$this->assertEquals(['DateN° · Intérêts · Capital', 'Échéance', 'Capital restant dû'], $this->getPhoneHead($document), 'chaque valeur a son nom dans la tête');

		$this->assertEquals([
			['2026 2', '70,51 €', '9 610,00 €', '9 657,51 €', '0,00 €'],
			['44', '01/12/2026', '57,51 €', '600,00 €', '657,51 €', '9 000,00 €'],
			['Soldé le 15/12/2026'],
			['', '15/12/2026', '12,00 €', '9 000,00 €', '9 012,00 €', '0,00 €'],
		], $this->readRows($document));

	}

	/** Le bureau garde ses six colonnes, et les sommes d'intérêts et de capital de l'année. */
	public function testTheDeskKeepsItsColumns(): void {

		$document = $this->getDesktopDocument($this->getTable());

		$this->assertEquals(['N°', 'Date', 'Intérêts', 'Capital', 'Échéance', 'Capital restant dû'], $this->getPhoneHead($document));

		$this->assertEquals([
			['2026 2', '70,51 €', '9 610,00 €', '9 657,51 €', '0,00 €'],
			['44', '01/12/2026', '57,51 €', '600,00 €', '657,51 €', '9 000,00 €'],
			['Soldé le 15/12/2026'],
			['', '15/12/2026', '12,00 €', '9 000,00 €', '9 012,00 €', '0,00 €'],
		], $this->readRows($document));

	}

	private function getTable(): string {

		$row = ['realigned' => [], 'isFuture' => FALSE, 'cCashflow' => new \Collection()];

		$eLoan = new class(['id' => 1, 'endedAt' => '2026-12-15', 'openYears' => [2026], 'years' => [2026 => [
			// Les sommes d'une année ne sont pas celles de ses deux échéances : le tableau les affiche sans les recalculer
			'interest' => 70.51,
			'principal' => 9610.0,
			'total' => 9657.51,
			'remaining' => 0.0,
			'rows' => [
				['position' => 44, 'date' => '2026-12-01', 'interest' => 57.51, 'principal' => 600.0, 'total' => 657.51, 'remaining' => 9000.0, 'settlement' => FALSE] + $row,
				['position' => 45, 'date' => '2026-12-15', 'interest' => 12.0, 'principal' => 9000.0, 'total' => 9012.0, 'remaining' => 0.0, 'settlement' => TRUE] + $row,
			],
		]]]) extends Loan {

			// Le droit de modifier le solde lit un compte et une structure : il n'est pas ce que le cas éprouve
			public function assertSettle(): bool {
				return FALSE;
			}

		};

		return new class() extends LoanUi {

			public function getSchedule(Loan $eLoan): string {
				return $this->getTable($eLoan);
			}

		}->getSchedule($eLoan);

	}

	private function readRows(\Dom\HTMLDocument $document): array {
		return array_map(fn(\Dom\Element $row) => array_map(fn(\Dom\Element $cell) => strtr($this->getPhoneText($cell), ["\u{A0}" => ' ', "\u{202F}" => ' ']), iterator_to_array($row->children)), iterator_to_array($document->querySelectorAll('tbody > tr')));
	}

}
?>
