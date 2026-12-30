<?php
namespace quotation;

require_once __DIR__.'/QuotationBaseFixture.php';

/**
 * Le détail mois par mois d'une cotation compare chaque mois au même mois de l'année d'avant à partir de
 * FEATURE_QUOTATION_PREVIOUS (`main/Lime.s.php`) : la veille, la colonne « Écart n-1 » n'est pas là, le jour même elle
 * l'est, avec l'écart. L'horloge et les relevés se posent d'après la constante, qui peut être repoussée.
 *
 * Le chemin est celui de la page `/ferme/{id}/releves-de-prix/resultats?quotation=…` (`page/result.p.php`) : les deux
 * lectures de `ChartLib::getMonths()`, puis le tableau de `ChartUi::getMonths()`. La page entière n'est pas rejouée :
 * elle demande une structure contributrice, consentante et couverte, que le décor ne porte pas.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=quotation file=ChartPrevious
 */
class ChartPreviousTest extends \dev\TransactionTest {

	use QuotationBaseFixture;

	private const COLUMN = 'Écart n-1';

	protected function getTransactionModel(): \ModuleModel {
		return Quotation::model();
	}

	public function testTheColumnIsAbsentOnTheEve(): void {

		$this->setClock($this->getEve().' 23:59:59');

		[$header, $current] = $this->play($this->seed());

		$this->assertFalse(in_array(self::COLUMN, $header, TRUE), 'la veille, pas de colonne d\'écart, lu : '.implode(' | ', $header));
		$this->assertEquals('2,50 €', $current[1], 'témoin : le prix du mois est au tableau');
		$this->assertEquals(count($header), count($current), 'la ligne n\'a pas plus de cases que l\'en-tête');
		$this->assertFalse(str_contains(implode(' | ', $current), '%'), 'et ne porte aucun écart, lu : '.implode(' | ', $current));

	}

	/** 2,50 € contre 2,00 € au même mois de l'année d'avant : + 25 %, et non l'écart au mois voisin, relevé à 4,00 €. */
	public function testTheColumnComparesToThePreviousYearOnTheDay(): void {

		$this->setClock(FEATURE_QUOTATION_PREVIOUS.' 00:00:00');

		[$header, $current, $previous] = $this->play($this->seed());

		$position = array_search(self::COLUMN, $header, TRUE);

		$this->assertTrue($position !== FALSE, 'le jour même, la colonne est là, lu : '.implode(' | ', $header));
		$this->assertEquals(count($header), count($current), 'la ligne a une case par colonne');
		$this->assertEquals('2,50 €', $current[1], 'le prix du mois');
		$this->assertEquals('+25 %', $current[$position], 'son écart à l\'année d\'avant, dans sa colonne');
		$this->assertEquals('2,00 €', $previous[1], 'le prix de l\'année d\'avant');
		$this->assertEquals('', $previous[$position], 'qui n\'a pas d\'écart, faute de relevé un an plus tôt');

	}

	private function getEve(): string {
		return date('Y-m-d', strtotime(FEATURE_QUOTATION_PREVIOUS.' - 1 day'));
	}

	/** Le mois de la veille relevé à 2,50 €, le même mois de l'année d'avant à 2,00 €, et un autre mois de cette année-là à 4,00 €. */
	private function seed(): Quotation {

		$eQuotation = $this->createQuotationBase('zzTest écart n-1', range(1, 12));

		[$year, $month] = array_map(intval(...), explode('-', $this->getEve()));

		foreach([
			[$year, $month, 2.50],
			[$year - 1, $month, 2.00],
			[$year - 1, $month % 12 + 1, 4.00],
		] as [$referenceYear, $referenceMonth, $price]) {

			// Sans build() : un relevé se calcule sur les prix déclarés, aucun formulaire ne le saisit
			ReferenceLib::create(new Reference([
				'date' => sprintf('%04d-%02d-01', $referenceYear, $referenceMonth),
				'quotation' => $eQuotation,
				'type' => Reference::PRIVATE,
				'level' => QuotationSetting::getLevel('FR'),
				'area' => 'FR',
				'organic' => Reference::ALL,
				'price' => $price,
				'productPrice' => $price,
				'structures' => 280,
			]));

		}

		return $eQuotation;

	}

	/**
	 * Le tableau que la page rend au dernier relevé, celui de la veille : les cases de son en-tête, puis celles du mois de la
	 * veille, cette année et l'année d'avant.
	 *
	 * @return array{array<string>, array<string>, array<string>}
	 */
	private function play(Quotation $eQuotation): array {

		$date = $this->getEve();
		$year = (int)mb_substr($date, 0, 4);
		$filters = ['area' => 'FR', 'organic' => Reference::ALL, 'type' => Reference::PRIVATE];

		$html = new ChartUi()->getMonths(
			ChartLib::getMonths($eQuotation, $year, $date, $filters, $date),
			ChartLib::getMonths($eQuotation, $year - 1, ($year - 1).'-12-31', $filters, $date),
			$year
		);

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="utf-8"?>'.$html, LIBXML_NOERROR);
		$xpath = new \DOMXPath($document);

		$getCells = fn(\DOMNode $row) => array_map(
			fn(\DOMNode $cell) => trim(preg_replace('/\s+/u', ' ', $cell->textContent)),
			iterator_to_array($xpath->query('./div', $row), FALSE)
		);

		$header = $xpath->query('//div[@class="util-table-head"]')->item(0);
		$month = mb_ucfirst(\util\DateUi::getMonthName((int)mb_substr($date, 5, 2)));
		$rows = iterator_to_array($xpath->query('//div[@class="util-table-row"][./div[1][normalize-space()="'.$month.'"]]'), FALSE);

		$this->assertEquals([TRUE, 2], [$header !== NULL, count($rows)], 'témoin : un en-tête, et le mois de la veille sur les deux années');

		return [$getCells($header), $getCells($rows[0]), $getCells($rows[1])];

	}

}
?>
