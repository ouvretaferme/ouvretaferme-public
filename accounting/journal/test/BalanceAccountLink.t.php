<?php
namespace journal;

/**
 * Dans la balance détaillée, le numéro d'un compte ouvre le livre-journal de l'exercice qui porte sa ligne : celui que la
 * balance affiche dès que le compte y a une ligne, l'exercice d'avant quand il n'en a que là.
 *
 * Les lignes sont écrites à la main, aucune base n'est lue.
 *
 * Lancement : dev/test package=journal file=BalanceAccountLink
 */
class BalanceAccountLinkTest extends \Test {

	public function setUp(): void {
		\structure\Structure::setConnected(new \structure\Structure(['id' => \structure\FixtureLib::F1, 'type' => \structure\Structure::PRODUCER]));
	}

	public function tearDown(): void {
		\structure\Structure::resetConnected();
	}

	public function testTheNumberOpensTheYearOfItsLine(): void {

		$links = $this->getLinks(
			['21540000' => $this->getLine('21540000'), '41100000' => $this->getLine('41100000')],
			$this->getFinancialYear(2025),
			['41100000' => $this->getLine('41100000'), '60110000' => $this->getLine('60110000')]
		);

		$this->assertEquals([
			'21540000' => $this->getUrl(2026, '21540000'),
			'41100000' => $this->getUrl(2026, '41100000'),
			'60110000' => $this->getUrl(2025, '60110000'),
		], $links, 'le compte de 2026 seul et celui des deux exercices ouvrent 2026, celui de 2025 seul ouvre 2025');

	}

	public function testTheNumberNamesTheYearWithoutAPreviousOne(): void {

		$links = $this->getLinks(['21540000' => $this->getLine('21540000')], new \financialYear\FinancialYear(), []);

		$this->assertEquals(['21540000' => $this->getUrl(2026, '21540000')], $links, 'sans exercice d\'avant, le lien nomme l\'exercice affiché');

	}

	/** @return array<string, string> l'adresse de chaque numéro de compte détaillé, dans l'ordre de la balance */
	private function getLinks(array $balance, \financialYear\FinancialYear $eFinancialYearPrevious, array $balancePrevious): array {

		$html = new BalanceUi()->getTBody($this->getFinancialYear(2026), $eFinancialYearPrevious, $balance, $balancePrevious, new \Search(), 'web');
		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body><table><tbody>'.$html.'</tbody></table>', LIBXML_NOERROR);

		$links = [];

		foreach($document->querySelectorAll('td:nth-child(2) a') as $link) {
			$links[trim($link->textContent)] = $link->getAttribute('href');
		}

		return $links;

	}

	private function getLine(string $account): array {
		return ['account' => $account, 'accountLabel' => 'Compte '.$account, 'accountDetail' => $account, 'debit' => 100.0, 'credit' => 0.0, 'isControlled' => FALSE, 'isAboveThreshold' => FALSE];
	}

	private function getUrl(int $year, string $account): string {
		return \structure\StructureUi::urlBase(\structure\Structure::getConnected()).'/exercice/'.$year.'/journal/livre-journal?accountLabel='.$account;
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
