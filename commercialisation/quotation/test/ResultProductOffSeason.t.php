<?php
namespace quotation;

require_once __DIR__.'/QuotationBaseFixture.php';

/**
 * La fiche d'une cotation hors saison, sans prix au relevé du jour, montre le prix de la structure et son écart au
 * dernier prix, en nommant la date de ce dernier prix (décidé le 2026-12-21). Sans prix de la structure, la fiche
 * n'a que le dernier prix.
 *
 * L'écart vient de `ResultLib::addLastPublished()`, qui le pose sur le dernier prix pour la fiche comme pour la ligne
 * repliée de la liste. Il se mesure au prix que la tuile voisine montre, celui de la zone regardée, même quand la
 * liste compare à la région.
 *
 * Le chemin est celui de la page `/ferme/{id}/releves-de-prix/resultats?quotation=…` (`page/result.p.php`) jusqu'au
 * rendu des tuiles de tête (`ResultUi::getProductFigures()`, privée, appelée par réflexion). La page entière n'est pas
 * rejouée : elle demande une structure contributrice, consentante et couverte, et des graphiques que le décor ne
 * porte pas. Les prix de la structure sont posés sur la cotation à la place de `addOwnPrices()`.
 *
 * Une cotation neuve hors saison en janvier, dernier prix au 27/09/1999 : 4,00 € en France, 4,18 € en Auvergne.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=quotation file=ResultProductOffSeason
 */
class ResultProductOffSeasonTest extends \dev\TransactionTest {

	use QuotationBaseFixture;

	private const DATE = '2000-01-15';
	private const LAST = '1999-09-27';
	private const REGION = 'AUV';

	protected function getTransactionModel(): \ModuleModel {
		return Quotation::model();
	}

	private function seed(): Quotation {

		$eQuotation = $this->createQuotationBase('zzTest fiche hors saison', [5, 6, 7, 8, 9]);

		foreach(['FR' => [4.00, 280], self::REGION => [4.18, 26]] as $area => [$price, $structures]) {

			ReferenceLib::create(new Reference([
				'date' => self::LAST,
				'quotation' => $eQuotation,
				'type' => Reference::PRIVATE,
				'level' => QuotationSetting::getLevel($area),
				'area' => $area,
				'organic' => Reference::ALL,
				'price' => $price,
				'productPrice' => $price,
				'structures' => $structures,
			]));

		}

		return $eQuotation;

	}

	/**
	 * La cotation telle que la page la sert à la fiche, et le HTML de ses tuiles de tête.
	 *
	 * @return array{Quotation, string}
	 */
	private function play(Quotation $eQuotationSeeded, ?float $own, string $level): array {

		$filters = [
			'area' => 'FR',
			'organic' => Reference::ALL,
			'type' => Reference::PRIVATE,
			'region' => self::REGION,
			'level' => $level,
		];

		$cQuotation = ResultLib::getByDate(self::DATE, $filters, [$eQuotationSeeded['id']]);

		$this->assertTrue($cQuotation->offsetExists($eQuotationSeeded['id']), 'la cotation figure dans les relevés');

		foreach($cQuotation as $eQuotationRow) {
			$eQuotationRow['ownPrivate'] = $eQuotationRow->is($eQuotationSeeded) ? $own : NULL;
			$eQuotationRow['ownPro'] = NULL;
		}

		ResultLib::addRegionPrices($cQuotation, $filters['region'], self::DATE, $filters);
		ResultLib::addDeviations($cQuotation, $filters);
		ResultLib::addTableData($cQuotation, self::DATE);
		ResultLib::addLastPublished($cQuotation, $filters, self::DATE);

		$eQuotation = $cQuotation[$eQuotationSeeded['id']];

		$this->assertTrue($eQuotation['offSeason'], 'témoin : la cotation est hors saison');
		$this->assertEquals(NULL, $eQuotation['resultPrivate'], 'témoin : elle n\'est pas publiée au relevé du jour');

		// Les mêmes arguments que getProduct() : pas de prix du jour, le dernier prix hors saison.
		$html = new \ReflectionMethod(ResultUi::class, 'getProductFigures')->invoke(
			new ResultUi(),
			new \structure\Structure(),
			$eQuotation,
			NULL,
			$eQuotation['last'],
			'Private',
			$filters + ['contributor' => TRUE],
			self::DATE
		);

		return [$eQuotation, $html];

	}

	public function testOwnPriceIsComparedToTheLastPrice(): void {

		[$eQuotation, $html] = $this->play($this->seed(), 5.00, \structure\Member::COUNTRY);

		$this->assertEquals(0.25, $eQuotation['last']['deviation'] ?? NULL, 'écart au dernier prix : 5,00 contre 4,00');
		$this->assertTrue(str_contains($html, 'dernier prix de référence'), 'témoin : la tuile du dernier prix est rendue');
		$this->assertTrue(str_contains($html, 'votre prix'), 'la tuile du prix de la structure est rendue');
		$this->assertTrue(str_contains($html, '+25,0 % par rapport au prix du 27/09/1999'), 'son écart nomme la date du dernier prix');

	}

	public function testOwnPriceIsComparedToTheShownPriceWhenTheListComparesToTheRegion(): void {

		[$eQuotation, $html] = $this->play($this->seed(), 5.00, \structure\Member::REGION);

		$this->assertEquals(26, $eQuotation['reference']['n'] ?? NULL, 'témoin : la liste compare à l\'Auvergne');
		$this->assertTrue(str_contains($html, '+25,0 % par rapport au prix du 27/09/1999'), 'la fiche compare au prix national qu\'elle montre');

	}

	public function testNoOwnPriceKeepsTheLastPriceAlone(): void {

		[, $html] = $this->play($this->seed(), NULL, \structure\Member::COUNTRY);

		$this->assertTrue(str_contains($html, 'dernier prix de référence'), 'témoin : la tuile du dernier prix est rendue');
		$this->assertFalse(str_contains($html, 'votre prix'), 'sans prix de la structure, pas de tuile du prix');
		$this->assertFalse(str_contains($html, 'par rapport'), 'ni d\'écart');

	}

}
?>
