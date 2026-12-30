<?php
namespace overview;

/**
 * Les analyses financières au téléphone : la référence des écarts ne s'y écrit qu'une fois, la période d'un exercice ne
 * s'y coupe pas en deux, et le titre du solde de TVA dit à lui seul le sens de ses barres.
 *
 * Ce que le téléphone cache se retire du document par les sélecteurs que la feuille des analyses porte elle-même. Rendu
 * pur, aucune base : les montants et les exercices sont posés en mémoire. Le rendu à 360 px se juge dans Chrome.
 *
 * Lancement : dev/test package=overview file=PhoneAnalysis
 */
class PhoneAnalysisTest extends \Test {

	// « 2025 - 2026 » sans rien qui laisse le navigateur couper, ni aux espaces ni après le tiret
	const PERIOD = "2025\u{00A0}\u{2011}\u{00A0}2026";

	public function testTheReferenceIsWrittenOnce(): void {

		// Le premier chiffre ne se compare pas : la référence se lit sous le premier qui la porte
		$metrics = AnalysisLib::getMetrics(
			values: [SigLib::CHIFFRE_AFFAIRES => 500.0, SigLib::EBE => 1200.0, SigLib::RESULTAT_NET => 900.0],
			valuesComparison: [SigLib::CHIFFRE_AFFAIRES => 0.0, SigLib::EBE => 1000.0, SigLib::RESULTAT_NET => 1000.0],
			treasury: 300.0,
			treasuryComparison: 300.0
		);

		$document = $this->getDocument(new AnalysisUi()->getResults($metrics, $this->getFinancialYear('2024-01-01', '2024-12-31')));

		$this->assertEquals(4, $document->querySelectorAll('.util-figure-value')->length, 'contrôle du décor : quatre chiffres');
		$this->assertEquals(3, substr_count($document->body->textContent, 'par rapport à 2024'), 'au bureau, sous chaque écart');

		$hidden = $this->getPhoneSelectors('display: none');

		$this->assertTrue($hidden !== [], 'contrôle du décor : la feuille des analyses cache des éléments au téléphone');

		foreach($document->querySelectorAll(implode(', ', $hidden)) as $node) {
			$node->remove();
		}

		$text = $document->body->textContent;

		$this->assertEquals(1, substr_count($text, 'par rapport à 2024'), 'au téléphone, une seule fois');
		$this->assertEquals([1, 1, 1], [substr_count($text, '+20 %'), substr_count($text, '-10 %'), substr_count($text, '=')], 'et chaque écart reste écrit');

	}

	/** La synthèse se lit en rangs dans les deux régimes, et le livre des recettes garde ses investissements à part. */
	public function testEachResultIsARow(): void {

		$metrics = AnalysisLib::getMetrics(
			values: [SigLib::CHIFFRE_AFFAIRES => 500.0, SigLib::RESULTAT_NET => 900.0],
			valuesComparison: [],
			treasury: 300.0,
			treasuryComparison: 0.0
		);

		$rows = implode(', ', $this->getPhoneSelectors('grid-template-columns: minmax(0, 1fr) auto'));

		$this->assertTrue($rows !== '', 'contrôle du décor : la feuille des analyses range des chiffres au téléphone');

		$accounting = $this->getDocument(new AnalysisUi()->getResults($metrics, new \financialYear\FinancialYear()));

		$this->assertEquals(count($metrics), $accounting->querySelectorAll($rows)->length, 'la comptabilité d\'engagement : un rang par chiffre');

		\Asset::getCss();

		$cashReceipts = $this->getDocument(new \financialYear\FinancialYearUi()->cashReceipts(
			$this->getFinancialYear('2026-01-01', '2026-12-31', \financialYear\FinancialYear::CASH_RECEIPTS),
			['receipts' => 1500.0, 'expenses' => 600.0, 'assets' => 250.0, 'result' => 900.0, 'hasAssets' => TRUE],
			FALSE
		));

		// Sa disposition du bureau est une grille à deux colonnes dès 576 px, où `flex-direction` est sans effet
		$columns = implode(', ', array_intersect($this->getPhoneSelectors('display: flex'), $this->getPhoneSelectors('flex-direction: column')));

		$this->assertTrue($columns !== '' and $cashReceipts->querySelector('.util-figures-3')?->matches($columns), 'le livre des recettes : les rangs se suivent dans une seule colonne');

		$sheets = array_filter(\Asset::getCss(), fn(string $sheet) => str_contains($sheet, 'analysis.css'));

		$this->assertEquals(1, count($sheets), 'la synthèse du livre des recettes demande la feuille qui pose les rangs');

		$figures = array_map(
			fn(\Dom\Element $row) => [$row->querySelector('.util-figure-label')->textContent, preg_replace('/[^0-9]/', '', $row->querySelector('.util-figure-value')->textContent), preg_replace('/[^0-9]/', '', $row->querySelector('.util-annotation')?->textContent ?? '')],
			iterator_to_array($cashReceipts->querySelectorAll($rows))
		);

		$this->assertEquals([['Recettes', '1500', ''], ['Dépenses', '600', '250'], ['Recettes moins dépenses', '900', '']], $figures, 'le livre des recettes : un rang par chiffre, les investissements sous les dépenses');

	}

	public function testThePeriodStaysWhole(): void {

		$eFinancialYear = $this->getFinancialYear('2025-07-01', '2026-06-30');

		$this->assertTrue(str_contains(HeaderUi::getOverviewName($eFinancialYear), self::PERIOD), 'le titre de la synthèse');
		$this->assertTrue(str_contains(\structure\StructureUi::getSelectedFinancialYear(new \structure\Structure(['eFinancialYear' => $eFinancialYear])), self::PERIOD), 'le sous-titre des pages de la comptabilité');

		$document = $this->getDocument(new IncomeStatementUi()->getTable(
			new \structure\Structure(['id' => 1, 'legalName' => 'EARL du décor']),
			new \financialYear\FinancialYear(),
			$eFinancialYear,
			['incomes' => ['operating' => [], 'financial' => [], 'exceptional' => []], 'expenses' => ['operating' => [], 'financial' => [], 'exceptional' => []]],
			new \Collection()
		));

		$titles = array_values(array_filter(
			array_map(fn(\Dom\Element $node) => $node->textContent, iterator_to_array($document->querySelectorAll('thead th, thead td'))),
			fn(string $text) => str_contains($text, 'EARL du décor')
		));

		$this->assertTrue($titles !== [], 'contrôle du décor : le compte de résultat porte son bandeau');

		foreach($titles as $title) {
			$this->assertTrue(str_contains($title, self::PERIOD), 'le bandeau du compte de résultat : '.$title);
		}

	}

	/** Une structure au livre des recettes tient des années civiles : rien à couper, et son titre ne change pas. */
	public function testACivilYearIsWrittenAlone(): void {

		$eFinancialYear = $this->getFinancialYear('2026-01-01', '2026-12-31', \financialYear\FinancialYear::CASH_RECEIPTS);

		$this->assertEquals('Synthèse de 2026', HeaderUi::getOverviewName($eFinancialYear), 'le titre de la synthèse au livre des recettes');

	}

	public function testTheVatBalanceTitleTellsBothSigns(): void {

		$document = $this->getDocument(new AnalysisUi()->getVatCharts([
			['period' => '2026-10', 'collected' => 60.0, 'deductible' => 25.0, 'balance' => 35.0],
			['period' => '2026-11', 'collected' => 45.0, 'deductible' => 900.0, 'balance' => -855.0],
		]));

		$cards = iterator_to_array($document->querySelectorAll('.util-card'));

		$this->assertEquals(2, count($cards), 'contrôle du décor : les deux graphiques');

		$text = $cards[1]->textContent;

		$this->assertTrue(preg_match('/décaisser[^,.]*au-dessus/u', $text) === 1, 'au-dessus de zéro, la TVA à décaisser : '.$text);
		$this->assertTrue(preg_match('/crédit de TVA[^,.]*en dessous/u', $text) === 1, 'en dessous, le crédit : '.$text);
		$this->assertEquals($cards[1]->querySelector('.util-card-title')->textContent, $text, 'le titre suffit, sans phrase qui explique le graphique');

	}

	public function testAFigureKeepsItsLink(): void {

		$document = $this->getDocument(new AnalysisUi()->getFigures(['Valeur brute' => 42000.0, 'Valeur nette' => 30000.0], ['Valeur nette' => '<a href="/immobilisations">Voir</a>']));

		$figures = [];

		foreach($document->querySelectorAll('.util-figure-value') as $value) {
			$figure = $value->parentElement;
			$figures[$figure->querySelector('.util-figure-label')->textContent] = [preg_replace('/[^0-9]/', '', $value->textContent), $figure->querySelector('a')?->getAttribute('href')];
		}

		$this->assertEquals(['Valeur brute' => ['42000', NULL], 'Valeur nette' => ['30000', '/immobilisations']], $figures, 'chaque montant sous son intitulé, et le lien sous le chiffre qui le propose');

	}

	/** Les sélecteurs des règles que la feuille des analyses pose sous 768 px avec cette déclaration. */
	private function getPhoneSelectors(string $declaration): array {

		$css = preg_replace('#/\*.*?\*/#s', '', file_get_contents(LIME_DIRECTORY.'/accounting/overview/static/css/analysis.css'));

		preg_match('/@media not all and \(min-width: 768px\) \{(.*?)\n\}/s', $css, $media);
		preg_match_all('/([^{}]+)\{([^{}]*)\}/', $media[1] ?? '', $rules, PREG_SET_ORDER);

		return array_map(fn(array $rule) => trim($rule[1]), array_values(array_filter($rules, fn(array $rule) => str_contains($rule[2], $declaration.';'))));

	}

	private function getDocument(string $html): \Dom\HTMLDocument {
		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$html, LIBXML_NOERROR);
	}

	private function getFinancialYear(string $startDate, string $endDate, string $accountingMode = \financialYear\FinancialYear::ACCOUNTING): \financialYear\FinancialYear {

		return new \financialYear\FinancialYear([
			'id' => 1,
			'startDate' => $startDate,
			'endDate' => $endDate,
			'accountingMode' => $accountingMode,
			'status' => \financialYear\FinancialYear::OPEN,
		]);

	}

}
?>
