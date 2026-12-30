<?php
namespace quotation;

require_once __DIR__.'/QuotationBaseFixture.php';

/**
 * Une ligne hors saison des relevés de prix lit la région, l'écart et les producteurs au relevé de son dernier prix
 * (décidé le 2026-12-21), et une ligne publiée au relevé du jour garde les valeurs de ce relevé.
 *
 * Signalé le 21/12/2026 : dans le repli « prix hors saison », la Tomate ronde affichait son dernier prix national du
 * 30/11 avec, à côté, une colonne régionale vide, ni position, ni écart, ni producteurs, alors que le relevé du 30/11
 * portait l'Auvergne et l'effectif. La région et la référence se lisaient au relevé du jour, qui ne publie pas la
 * cotation.
 *
 * Le chemin est celui de la page `/ferme/{id}/releves-de-prix/resultats` (`page/result.p.php`), dans son ordre, depuis
 * `ResultLib::getByDate()`. La page elle-même n'est pas rejouée : elle demande une structure contributrice, consentante
 * et couverte, que le décor de dev ne porte pas. Les prix de la structure sont posés sur les cotations à la place de
 * `addOwnPrices()`, qui les lit dans ses saisies.
 *
 * Quatre cotations neuves, des relevés datés de 1999 et 2000 que la base ne porte pas :
 * - A, hors saison en janvier, dernier prix au 27/09/1999, que l'Auvergne publie aussi ce jour-là ;
 * - B, hors saison, dernier prix au 20/09/1999, que l'Auvergne ne publie pas ce jour-là mais le 27/09 ;
 * - C, en saison, publiée au relevé du jour en France et en Auvergne ;
 * - D, en saison mais sans assez de producteurs au relevé du jour, publiée le 27/09 : sa ligne dit la raison et ne
 *   se compare pas, elle ne prend pas l'écart d'un autre relevé.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=quotation file=ResultOffSeasonLast
 */
class ResultOffSeasonLastTest extends \dev\TransactionTest {

	use QuotationBaseFixture;

	private const DATE = '2000-01-15';
	private const LAST_A = '1999-09-27';
	private const LAST_B = '1999-09-20';
	private const REGION = 'AUV';

	protected function getTransactionModel(): \ModuleModel {
		return Quotation::model();
	}

	/** @return Quotation[] */
	private function seed(): array {

		$eQuotationA = $this->createQuotationBase('zzTest hors saison A', [5, 6, 7, 8, 9]);
		$eQuotationB = $this->createQuotationBase('zzTest hors saison B', [5, 6, 7, 8, 9]);
		$eQuotationC = $this->createQuotationBase('zzTest en saison C', range(1, 12));
		$eQuotationD = $this->createQuotationBase('zzTest en saison D', range(1, 12));

		$this->reference($eQuotationA, 'FR', self::LAST_A, 4.00, 280);
		$this->reference($eQuotationA, self::REGION, self::LAST_A, 4.18, 26);
		// Le dernier prix de B tombe ce jour-là : la région de A ce jour-là n'est pas la sienne.
		$this->reference($eQuotationA, self::REGION, self::LAST_B, 9.00, 99);

		$this->reference($eQuotationB, 'FR', self::LAST_B, 2.00, 50);
		$this->reference($eQuotationB, self::REGION, self::LAST_A, 7.00, 30);

		$this->reference($eQuotationC, 'FR', self::DATE, 5.00, 100);
		$this->reference($eQuotationC, self::REGION, self::DATE, 6.00, 20);
		$this->reference($eQuotationC, 'FR', self::LAST_A, 1.00, 10);
		$this->reference($eQuotationC, self::REGION, self::LAST_A, 1.50, 11);

		$this->reference($eQuotationD, 'FR', self::LAST_A, 3.00, 40);
		$this->reference($eQuotationD, self::REGION, self::LAST_A, 3.50, 21);

		return [$eQuotationA, $eQuotationB, $eQuotationC, $eQuotationD];

	}

	private function reference(Quotation $eQuotation, string $area, string $date, float $price, int $structures): void {

		ReferenceLib::create(new Reference([
			'date' => $date,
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

	/**
	 * La chaîne de la page, de `getByDate()` au tri. `$own` : le prix de la structure par cotation.
	 */
	private function play(array $own, string $level, string $sort = ''): \Collection {

		$filters = [
			'area' => 'FR',
			'organic' => Reference::ALL,
			'type' => Reference::PRIVATE,
			'region' => self::REGION,
			'level' => $level,
		];

		$cQuotation = ResultLib::getByDate(self::DATE, $filters, array_keys($own));

		foreach($cQuotation as $eQuotation) {
			$eQuotation['ownPrivate'] = $own[$eQuotation['id']] ?? NULL;
			$eQuotation['ownPro'] = NULL;
		}

		ResultLib::addRegionPrices($cQuotation, $filters['region'], self::DATE, $filters);
		ResultLib::addDeviations($cQuotation, $filters);
		ResultLib::addEvolution($cQuotation, self::DATE, $filters);
		ResultLib::addTableData($cQuotation, self::DATE);
		ResultLib::addLastPublished($cQuotation, $filters, self::DATE);

		return ResultLib::sortQuotations($cQuotation, new \Search()->sort($sort), Reference::PRIVATE);

	}

	private function assertDecor(\Collection $cQuotation, Quotation ...$cases): void {

		foreach($cases as $eQuotation) {
			$this->assertTrue($cQuotation->offsetExists($eQuotation['id']), $eQuotation['name'].' figure dans les relevés');
		}

	}

	public function testOffSeasonRowReadsItsLastReading(): void {

		[$eQuotationA, $eQuotationB] = $this->seed();

		$cQuotation = $this->play([$eQuotationA['id'] => 5.00, $eQuotationB['id'] => 1.50], \structure\Member::COUNTRY);
		$this->assertDecor($cQuotation, $eQuotationA, $eQuotationB);

		$eQuotationRowA = $cQuotation[$eQuotationA['id']];
		$eQuotationRowB = $cQuotation[$eQuotationB['id']];

		$this->assertTrue($eQuotationRowA['offSeason'], 'témoin : A est hors saison');
		$this->assertEquals(NULL, $eQuotationRowA['resultPrivate'], 'témoin : A n\'est pas publiée au relevé du jour');
		$this->assertEquals(self::LAST_A, $eQuotationRowA['last']['date'], 'témoin : le dernier prix de A est celui du 27/09');

		$this->assertEquals(4.18, $eQuotationRowA['resultRegionPrivate']['price'] ?? NULL, 'la région de A est celle du relevé de son dernier prix');
		$this->assertEquals(26, $eQuotationRowA['resultRegionPrivate']['n'] ?? NULL, 'avec l\'effectif régional de ce relevé');
		$this->assertEquals(280, $eQuotationRowA['reference']['n'] ?? NULL, 'les producteurs de A sont ceux du relevé de son dernier prix');
		$this->assertEquals(0.25, $eQuotationRowA['deviation'], 'écart de A : 5,00 contre 4,00 au dernier relevé');

		$this->assertEquals(NULL, $eQuotationRowB['resultRegionPrivate'], 'B n\'a pas de prix régional à la date de son dernier prix, celui d\'une autre date ne le remplace pas');
		$this->assertEquals(50, $eQuotationRowB['reference']['n'] ?? NULL, 'les producteurs de B sont ceux de son propre dernier relevé');
		$this->assertEquals(-0.25, $eQuotationRowB['deviation'], 'écart de B : 1,50 contre 2,00 au dernier relevé');

	}

	public function testOffSeasonRowComparesToTheRegionWhenTheRegionIsTheBase(): void {

		[$eQuotationA, $eQuotationB] = $this->seed();

		$cQuotation = $this->play([$eQuotationA['id'] => 5.00, $eQuotationB['id'] => 1.50], \structure\Member::REGION);
		$this->assertDecor($cQuotation, $eQuotationA, $eQuotationB);

		$eQuotationRowA = $cQuotation[$eQuotationA['id']];
		$eQuotationRowB = $cQuotation[$eQuotationB['id']];

		$this->assertEquals(26, $eQuotationRowA['reference']['n'] ?? NULL, 'base régionale : les producteurs de l\'Auvergne au dernier relevé');
		$this->assertEquals(round((5.00 - 4.18) / 4.18, 6), round($eQuotationRowA['deviation'] ?? 0.0, 6), 'base régionale : écart à 4,18');

		$this->assertEquals(NULL, $eQuotationRowB['reference'], 'base régionale : B n\'a rien en Auvergne au relevé de son dernier prix');
		$this->assertEquals(NULL, $eQuotationRowB['deviation'], 'et pas d\'écart');

	}

	public function testSortReadsTheOffSeasonValues(): void {

		[$eQuotationA, $eQuotationB] = $this->seed();

		$own = [$eQuotationA['id'] => 5.00, $eQuotationB['id'] => 1.50];

		$order = fn(\Collection $cQuotation) => array_values(array_intersect($cQuotation->getIds(), [$eQuotationA['id'], $eQuotationB['id']]));

		$this->assertEquals([$eQuotationA['id'], $eQuotationB['id']], $order($this->play($own, \structure\Member::COUNTRY)), 'témoin : sans tri, A précède B');
		$this->assertEquals([$eQuotationB['id'], $eQuotationA['id']], $order($this->play($own, \structure\Member::COUNTRY, 'deviation+')), 'écart croissant : B (-25 %) avant A (+25 %)');
		$this->assertEquals([$eQuotationB['id'], $eQuotationA['id']], $order($this->play($own, \structure\Member::COUNTRY, 'structures+')), 'producteurs croissants : B (50) avant A (280)');

	}

	public function testRowPublishedTodayKeepsTodayValues(): void {

		[, , $eQuotationC] = $this->seed();

		$cQuotation = $this->play([$eQuotationC['id'] => 4.00], \structure\Member::COUNTRY);
		$this->assertDecor($cQuotation, $eQuotationC);

		$eQuotationRowC = $cQuotation[$eQuotationC['id']];

		$this->assertFalse($eQuotationRowC['offSeason'], 'témoin : C est en saison');
		$this->assertEquals(6.00, $eQuotationRowC['resultRegionPrivate']['price'] ?? NULL, 'la région de C est celle du relevé du jour');
		$this->assertEquals(20, $eQuotationRowC['resultRegionPrivate']['n'] ?? NULL);
		$this->assertEquals(100, $eQuotationRowC['reference']['n'] ?? NULL, 'les producteurs de C sont ceux du relevé du jour');
		$this->assertEquals(-0.2, $eQuotationRowC['deviation'], 'écart de C : 4,00 contre 5,00 au relevé du jour');

	}

	public function testInSeasonRowWithoutPriceTodayIsNotCompared(): void {

		[, , , $eQuotationD] = $this->seed();

		$cQuotation = $this->play([$eQuotationD['id'] => 4.00], \structure\Member::COUNTRY);
		$this->assertDecor($cQuotation, $eQuotationD);

		$eQuotationRowD = $cQuotation[$eQuotationD['id']];

		$this->assertFalse($eQuotationRowD['offSeason'], 'témoin : D est en saison');
		$this->assertEquals(self::LAST_A, $eQuotationRowD['last']['date'] ?? NULL, 'témoin : D a un dernier prix, au 27/09');
		$this->assertEquals(NULL, $eQuotationRowD['reference'], 'D n\'a pas de producteurs à comparer au relevé du jour');
		$this->assertEquals(NULL, $eQuotationRowD['deviation'], 'ni d\'écart, qui la rangerait parmi les publiées au tri');

	}

}
?>
