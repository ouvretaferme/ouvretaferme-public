<?php
namespace overview;

/**
 * L'écart de règlement d'une recette du cahier de caisse aux seuils (lot seuils-ecart, avis de droit du 20/12/2026).
 * Un seuil en sommes encaissées compte l'écart, comme le livre des recettes ; un seuil en créances acquises compte la
 * vente à son prix.
 *
 * Attendus posés à la main : une vente de 10,00 € encaissée 9,60 € et une vente de 20,00 € encaissée 20,10 € font
 * 29,70 € encaissés pour 30,00 € vendus. Une pénalité au 658 saisie au journal n'est pas un écart de règlement.
 *
 * Lancement : dev/test package=overview file=ThresholdCashGap
 */
class ThresholdCashGapTest extends \journal\MicroBookFixtureTest {

	const DESCRIPTION = 'Recette du décor de l\'écart de règlement aux seuils';

	const CLASS_ANNEX = '70791';

	private ?bool $hasVatBefore = NULL;

	public function setUp(): void {

		parent::setUp();

		$this->hasVatBefore = \structure\Structure::getConnected()->conf()['hasVat'];

	}

	public function tearDown(): void {

		\structure\Structure::getConnected()->conf()['hasVat'] = $this->hasVatBefore;

		parent::tearDown();

	}

	/** Micro-BA : sommes encaissées (article 64 bis du CGI, I ; BOI-BA-REG-10-20-10 § 80), le même montant qu'au livre. */
	public function testTheMicroBaThresholdFollowsTheBook(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.' / '.($hasVat ? 'assujettie' : 'non assujettie').' : ';

			$this->prepare($accountingMode, $hasVat, \financialYear\FinancialYear::CASH);
			$this->setMicroBa(2024);

			$before = $this->getMicroBaReading();
			$bookBefore = $this->getBookTotal();

			$this->createReceipts();

			$after = $this->getMicroBaReading();

			$this->assertEquals(29.7, round($after['receipts'] - $before['receipts'], 2), $regime.'le seuil retient la somme encaissée, sans la pénalité');
			$this->assertEquals(29.7, round($this->getBookTotal() - $bookBefore, 2), $regime.'le livre aussi');
			$this->assertEquals($before['unlisted'], $after['unlisted'], $regime.'l\'écart n\'est pas un compte inconnu du seuil');

		});

	}

	/**
	 * Article 75 et TVA : la moitié des recettes agricoles, lue sur la seule année 2024, bouge de la moitié de la somme
	 * retenue. Encaissé en trésorerie et au livre, vendu à l'engagement (BOI-BA-CHAMP-10-40 § 290).
	 */
	public function testTheHalfFollowsTheTenure(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

				$isAccrual = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING and $accountingType === \financialYear\FinancialYear::ACCRUAL);
				$expected = $isAccrual ? 15.0 : 14.85;

				$regime = $accountingMode.' / '.$accountingType.' / '.($hasVat ? 'assujettie' : 'non assujettie').' : ';

				$this->prepare($accountingMode, $hasVat, $accountingType);

				$before = $this->getHalves();
				$this->createReceipts();
				$after = $this->getHalves();

				$this->assertEquals($hasVat ? [ThresholdLib::ARTICLE_75, ThresholdLib::VAT] : [ThresholdLib::ARTICLE_75], array_keys($after), $regime.'les cartes mesurées');

				foreach($after as $type => $half) {
					$this->assertEquals($expected, round($half - $before[$type], 2), $regime.$type.', la moitié des recettes agricoles');
				}

			}

		});

	}

	/** Réel normal : créances acquises (article 69 du CGI, V), la vente compte à son prix quelle que soit la tenue. */
	public function testTheRealNormalThresholdKeepsThePrice(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.' / '.($hasVat ? 'assujettie' : 'non assujettie').' : ';

			$this->prepare($accountingMode, $hasVat, \financialYear\FinancialYear::CASH);

			$before = $this->getRealNormalReceipts();
			$this->createReceipts();

			$this->assertEquals(30.0, round($this->getRealNormalReceipts() - $before, 2), $regime.'la vente à son prix');

		});

	}

	/**
	 * L'exercice 2024 à la tenue demandée, et 2025 qui ne lit que lui, la troisième année d'une activité commencée en
	 * 2023 (§ 290 de BOI-BA-CHAMP-10-40). Chaque tour efface les recettes du précédent : le décor n'a pas de règle du
	 * journal à respecter pour cela.
	 */
	private function prepare(string $accountingMode, bool $hasVat, string $accountingType): void {

		\journal\Operation::model()->whereDescription(self::DESCRIPTION)->delete();

		$this->updateFinancialYear($this->financialYearByYear('2024'), [
			'accountingMode' => $accountingMode,
			'accountingType' => $accountingType,
			'taxSystem' => \financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
			'incomeTax' => \financialYear\FinancialYear::IR,
		]);

		$this->updateFinancialYear($this->financialYearByYear('2025'), [
			'taxSystem' => \financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
			'incomeTax' => \financialYear\FinancialYear::IR,
			'vatSystem' => \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE,
			'vatFrequency' => \financialYear\FinancialYear::ANNUALLY,
			'vatOptionFinancialYear' => NULL,
		]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

		$this->eStructure['startedAt'] = 2023;
		$this->setAncillaryActivity(TRUE);
		$this->createAccount(self::CLASS_ANNEX, $this->financialYearByYear('2024'), \account\Account::COMMERCIAL_SALES);

	}

	private function createReceipts(): void {

		$eRegister = $this->createRegister();

		$this->createReceipt($eRegister, \cash\Cash::SELL_SALE, '701', \journal\Operation::CREDIT, 10.00, '2024-06-01');
		$this->createReceipt($eRegister, \cash\Cash::SELL_SALE, '658', \journal\Operation::DEBIT, 0.40, '2024-06-01');
		$this->createReceipt($eRegister, \cash\Cash::SELL_SALE, '701', \journal\Operation::CREDIT, 20.00, '2024-06-01');
		$this->createReceipt($eRegister, \cash\Cash::SELL_SALE, '758', \journal\Operation::CREDIT, 0.10, '2024-06-01');

		$this->createOperation($this->financialYearByYear('2024'), '658', \journal\Operation::DEBIT, 5.00, '2024-06-01');

	}

	private function getMicroBaReading(): array {

		$cFinancialYear = \journal\IncomeBookLib::getFinancialYears(2024);

		return ThresholdLib::getMicroBaReceipts([2024 => $cFinancialYear], \journal\IncomeBookLib::getCategoriesByClass($cFinancialYear))['years'][2024];

	}

	private function getBookTotal(): float {

		$sections = \journal\IncomeBookLib::getSections(\journal\IncomeBookLib::getStartDate(2024), \journal\IncomeBookLib::getEndDate(2024), \journal\IncomeBookLib::getFinancialYears(2024));

		return $sections[\journal\IncomeBookLib::AGRICULTURAL]['total'] ?? 0.0;

	}

	/** La limite de la moitié des recettes agricoles, par carte de l'exercice 2025. */
	private function getHalves(): array {

		$eFinancialYear = $this->financialYearByYear('2025');
		$thresholds = ThresholdLib::getArticle75($this->eStructure, $eFinancialYear) + ThresholdLib::getVat($this->eStructure, $eFinancialYear);

		return array_map(fn(array $threshold) => array_column($threshold['lines'], 'limit', 'kind')[ThresholdLib::HALF], $thresholds);

	}

	private function getRealNormalReceipts(): float {

		$eFinancialYear = $this->financialYearByYear('2024');

		return ThresholdLib::getIncomeByFinancialYear(new \Collection([$eFinancialYear['id'] => $eFinancialYear]))[$eFinancialYear['id']][\financialYear\Income::AGRICULTURAL];

	}

}
?>
