<?php
namespace journal;

/**
 * La balance à l'écran : chaque montant reste sous le nom de sa colonne, avec et sans l'exercice d'avant, avec et sans le
 * montant non justifié. Le cadre ne se resserre qu'avec l'exercice d'avant, et ne défile qu'avec le montant non justifié en
 * plus. La place que prend le tableau, et les largeurs où ces règles jouent, se jugent dans Chrome.
 *
 * Les montants sont écrits à la main, aucune base n'est lue.
 *
 * Lancement : dev/test package=journal file=BalanceColumns
 */
class BalanceColumnsTest extends \Test {

	public function setUp(): void {
		\structure\Structure::setConnected(new \structure\Structure(['id' => \structure\FixtureLib::F1, 'type' => \structure\Structure::PRODUCER]));
	}

	public function tearDown(): void {
		\structure\Structure::resetConnected();
	}

	public function testEachAmountStaysUnderItsColumn(): void {

		$totals = ['Totaux Débit' => '1 500,00 €', 'Totaux Crédit' => '300,00 €'];
		$balances = ['Soldes exercice 2026 Débit' => '1 200,00 €', 'Soldes exercice 2026 Crédit' => ''];
		$proof = ['Justificatifs Non justifié' => '450,00 €', 'Justificatifs Part' => '30,0 %'];
		$previous = ['Soldes exercice 2025 Débit' => '', 'Soldes exercice 2025 Crédit' => '80,00 €'];

		foreach([
			[FALSE, FALSE, $totals + $balances],
			[TRUE, FALSE, $totals + $balances + $previous],
			[FALSE, TRUE, $totals + $balances + $proof],
			[TRUE, TRUE, $totals + $balances + $proof + $previous],
		] as [$hasPrevious, $showProof, $expected]) {

			$this->assertEquals($expected, $this->getAmounts($hasPrevious, $showProof), ($hasPrevious ? 'avec' : 'sans').' l\'exercice d\'avant, '.($showProof ? 'avec' : 'sans').' le montant non justifié');

		}

	}

	/** Les classes du cadre sont le contrat de `balance.css` : elles seules disent quand le tableau se resserre et défile. */
	public function testTheFrameTightensOnlyWithThePreviousYear(): void {

		foreach([
			[FALSE, FALSE, []],
			[TRUE, FALSE, ['journal-balance-frame']],
			[FALSE, TRUE, []],
			[TRUE, TRUE, ['journal-balance-frame', 'journal-balance-frame-proof', 'util-scroll-fade']],
		] as [$hasPrevious, $showProof, $expected]) {

			$frame = $this->getDocument($hasPrevious, $showProof)->querySelector('table')->parentElement;

			$this->assertEquals($expected, iterator_to_array($frame->classList), ($hasPrevious ? 'avec' : 'sans').' l\'exercice d\'avant, '.($showProof ? 'avec' : 'sans').' le montant non justifié');

		}

	}

	/** Les montants du compte au bureau, chacun sous les deux rangs de la tête qui le nomment. */
	private function getAmounts(bool $hasPrevious, bool $showProof): array {

		$document = $this->getDocument($hasPrevious, $showProof);

		// Ce que le téléphone lit seul : sa tête, et l'année d'un solde d'avant
		foreach($document->querySelectorAll('.util-table-stack-card-only') as $node) {
			$node->remove();
		}

		$getTexts = fn(string $selector) => array_map(fn(\Dom\Element $cell) => trim(preg_replace('/[\s\x{00A0}\x{202F}]+/u', ' ', $cell->textContent)), iterator_to_array($document->querySelectorAll($selector)));

		$names = [];

		foreach($document->querySelectorAll('thead > tr:first-child > th[colspan="2"]:not([rowspan])') as $group) {
			array_push($names, $group->textContent, $group->textContent);
		}

		$columns = array_map(fn(string $group, string $name) => $group.' '.$name, $names, $getTexts('thead > tr:last-child > th'));
		$amounts = array_slice($getTexts('tbody > tr:first-child > td'), 3);

		if($this->assertEquals(count($columns), count($amounts), 'autant de montants que de colonnes') === FALSE) {
			return [];
		}

		return array_combine($columns, $amounts);

	}

	private function getDocument(bool $hasPrevious, bool $showProof): \Dom\HTMLDocument {

		$search = new \Search();
		$search->set('summary', '');

		$searchYear = new \Search();
		$searchYear->set('startDate', '');
		$searchYear->set('endDate', '');

		$html = new BalanceUi()->list(
			$this->getFinancialYear(2026),
			$hasPrevious ? $this->getFinancialYear(2025) : new \financialYear\FinancialYear(),
			['601' => ['account' => '601', 'accountLabel' => 'Achats de semences', 'accountDetail' => '', 'debit' => 1500.0, 'credit' => 300.0, 'isControlled' => TRUE, 'isAboveThreshold' => FALSE, 'nonJustified' => 450.0, 'share' => 30.0]],
			$hasPrevious ? ['601' => ['account' => '601', 'accountLabel' => 'Achats de semences', 'accountDetail' => '', 'debit' => 20.0, 'credit' => 100.0]] : [],
			$search,
			['current' => $searchYear, 'previous' => $searchYear],
			hasProof: $showProof,
			showProof: $showProof,
			nonJustified: $showProof ? 450.0 : 0.0
		);

		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR);

	}

	private function getFinancialYear(int $year): \financialYear\FinancialYear {

		return new \financialYear\FinancialYear([
			'id' => $year,
			'startDate' => $year.'-01-01',
			'endDate' => $year.'-12-31',
			'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
		]);

	}

}
?>
