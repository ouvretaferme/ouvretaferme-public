<?php
namespace taxReturn;

/**
 * L'impôt sur les sociétés de la 2033 (CorporateTaxLib) : les deux taux, le plafond proratisé, les conditions du taux
 * réduit, ce qui empêche le calcul, le solde, sa date limite et les acomptes de l'exercice suivant, depuis des valeurs
 * posées à la main. Les acomptes versés se lisent dans les écritures (TaxReturnLib::getCorporateTaxPaid()), sur
 * l'exercice 2026 de F5 (`FixtureLib`), où chaque cas pose ses pièces dans la transaction d'AccountingTest : aucune
 * écriture de F5 ne porte le compte 444, ce que le test prouve avant de poser les siennes.
 *
 * Lancement : dev/test package=taxReturn file=CorporateTax
 */
class CorporateTaxTest extends \account\AccountingTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	/** 15 % jusqu'au plafond, 25 % au-delà, puis le solde après acomptes et crédits. */
	public function testRates(): void {

		$corporateTax = $this->compute(100000, paid: 5000, credits: 1000);

		$this->assertEquals(TRUE, $corporateTax['isComputed'], 'calculé');
		$this->assertEquals(TRUE, $corporateTax['isReduced'], 'les trois conditions se lisent');
		$this->assertEquals([
			CorporateTaxLib::REDUCED_BASE => 42500,
			CorporateTaxLib::REDUCED => 6375,
			CorporateTaxLib::NORMAL_BASE => 57500,
			CorporateTaxLib::NORMAL => 14375,
			CorporateTaxLib::TOTAL => 20750,
			CorporateTaxLib::PAID => 5000,
			CorporateTaxLib::CREDITS => 1000,
			CorporateTaxLib::BALANCE => 14750,
			CorporateTaxLib::EXCESS => 0,
		], $corporateTax['cases'], '42 500 € à 15 %, le reste à 25 %, le solde après acomptes et crédits');

		$corporateTax = $this->compute(30000, paid: 6000);

		$this->assertEquals([30000, 4500, 0, 0], [$corporateTax['cases'][CorporateTaxLib::REDUCED_BASE], $corporateTax['cases'][CorporateTaxLib::REDUCED], $corporateTax['cases'][CorporateTaxLib::NORMAL_BASE], $corporateTax['cases'][CorporateTaxLib::NORMAL]], 'sous le plafond, tout à 15 %');
		$this->assertEquals([0, 1500], [$corporateTax['cases'][CorporateTaxLib::BALANCE], $corporateTax['cases'][CorporateTaxLib::EXCESS]], 'des acomptes plus grands que l\'impôt font un excédent, en positif, et aucun solde à payer');

		$corporateTax = $this->compute(30000, paid: 4000, credits: 500);

		$this->assertEquals([0, 0], [$corporateTax['cases'][CorporateTaxLib::BALANCE], $corporateTax['cases'][CorporateTaxLib::EXCESS]], 'des acomptes et des crédits égaux à l\'impôt ne laissent ni solde ni excédent');

		$corporateTax = $this->compute(1001);

		$this->assertEquals(150, $corporateTax['cases'][CorporateTaxLib::REDUCED], 'l\'impôt s\'arrondit à l\'euro le plus proche');

	}

	/** Une condition qui tombe fait passer tout le bénéfice à 25 %, et dit laquelle. */
	public function testConditions(): void {

		$this->assertEquals(TRUE, $this->compute(100000, turnover: 10000000)['isReduced'], '10 000 000 € de chiffre d\'affaires restent au taux réduit');

		$corporateTax = $this->compute(100000, turnover: 10000001);

		$this->assertEquals(['turnover' => FALSE, 'paidUp' => TRUE, 'natural' => TRUE], $corporateTax['conditions'], 'le chiffre d\'affaires tombe');
		$this->assertEquals([0, 0, 100000, 25000, 25000], [
			$corporateTax['cases'][CorporateTaxLib::REDUCED_BASE],
			$corporateTax['cases'][CorporateTaxLib::REDUCED],
			$corporateTax['cases'][CorporateTaxLib::NORMAL_BASE],
			$corporateTax['cases'][CorporateTaxLib::NORMAL],
			$corporateTax['cases'][CorporateTaxLib::TOTAL],
		], 'tout à 25 %');

		$corporateTax = $this->compute(100000, isPaidUp: FALSE);

		$this->assertEquals(['turnover' => TRUE, 'paidUp' => FALSE, 'natural' => TRUE], $corporateTax['conditions'], 'le capital non libéré tombe');
		$this->assertEquals(25000, $corporateTax['cases'][CorporateTaxLib::TOTAL], 'tout à 25 %');

		$corporateTax = $this->compute(100000, cAssociate: $this->associates([Associate::NATURAL, 70, 70], [Associate::LEGAL, 30, 30]));

		$this->assertEquals(['turnover' => TRUE, 'paidUp' => TRUE, 'natural' => FALSE], $corporateTax['conditions'], 'une société associée ne compte pas dans les 75 %');
		$this->assertEquals(TRUE, $corporateTax['isComputed'], 'des parts qui font 100 % donnent le taux');
		$this->assertEquals(25000, $corporateTax['cases'][CorporateTaxLib::TOTAL], 'tout à 25 %');

		$corporateTax = $this->compute(100000, cAssociate: $this->associates([Associate::NATURAL, 80, 60], [Associate::LEGAL, 20, 40]));

		$this->assertEquals(FALSE, $corporateTax['conditions']['natural'], 'les 75 % se lisent aussi en droits aux bénéfices');

		$corporateTax = $this->compute(100000, cAssociate: $this->associates([Associate::NATURAL, 50, 50], [Associate::NATURAL, 25, 25], [Associate::LEGAL, 25, 25]));

		$this->assertEquals(TRUE, $corporateTax['isReduced'], '75 % tout juste, en deux personnes physiques');

	}

	/** Le plafond se proratise au mois et au trentième de mois, à la baisse comme à la hausse. */
	public function testCeiling(): void {

		$this->assertEquals(42500, $this->compute(100000)['ceiling'], 'douze mois');
		$this->assertEquals(30104, $this->compute(100000, startDate: '2026-01-01', endDate: '2026-09-15')['ceiling'], 'du 1er janvier au 15 septembre, 8,5 mois (BOI-IS-LIQ-20-20 § 50)');
		$this->assertEquals(49583, $this->compute(100000, startDate: '2025-11-01', endDate: '2026-12-31')['ceiling'], 'quatorze mois après une clôture au 31 octobre');
		$this->assertEquals(49111, $this->compute(100000, startDate: '2024-11-06', endDate: '2025-12-31')['ceiling'], 'treize mois et vingt-six jours, commencés en cours de mois');

		$corporateTax = $this->compute(100000, startDate: '2026-01-01', endDate: '2026-09-15');

		$this->assertEquals([30104, 4516, 69896, 17474], [
			$corporateTax['cases'][CorporateTaxLib::REDUCED_BASE],
			$corporateTax['cases'][CorporateTaxLib::REDUCED],
			$corporateTax['cases'][CorporateTaxLib::NORMAL_BASE],
			$corporateTax['cases'][CorporateTaxLib::NORMAL],
		], 'le taux réduit s\'arrête au plafond proratisé');

	}

	/**
	 * Une ouverture ou une clôture corrigée dans le mois change le plafond, donc l'impôt : 40 000 € de bénéfice, le taux
	 * réduit sur 42 500 € ramenés à la période, le reste à 25 %.
	 */
	public function testTheTaxOfAPeriodToTheDay(): void {

		$cases = [
			['2026-03-01', '2026-12-31', 35417, 5313, 4583, 1146, 6459],
			['2026-03-15', '2026-12-31', 33882, 5082, 6118, 1530, 6612],
			['2026-01-01', '2026-09-15', 30104, 4516, 9896, 2474, 6990],
		];

		foreach($cases as [$startDate, $endDate, $ceiling, $reduced, $normalBase, $normal, $total]) {

			$corporateTax = $this->compute(40000, startDate: $startDate, endDate: $endDate);

			$this->assertEquals([$ceiling, $ceiling, $reduced, $normalBase, $normal, $total], [
				$corporateTax['ceiling'],
				$corporateTax['cases'][CorporateTaxLib::REDUCED_BASE],
				$corporateTax['cases'][CorporateTaxLib::REDUCED],
				$corporateTax['cases'][CorporateTaxLib::NORMAL_BASE],
				$corporateTax['cases'][CorporateTaxLib::NORMAL],
				$corporateTax['cases'][CorporateTaxLib::TOTAL],
			], 'du '.$startDate.' au '.$endDate);

		}

	}

	/**
	 * Un exercice du 1er janvier clos l'année suivante n'a pas d'impôt, rien ne disant si la société est nouvelle. Une
	 * ouverture corrigée au 10 janvier le dit : une seule période, treize mois et dix-neuf jours, tout sous le plafond.
	 */
	public function testAnOpeningInJanuaryIsANewCompany(): void {

		$this->assertEquals([CorporateTaxLib::CALENDAR_YEAR], $this->compute(40000, startDate: '2026-01-01', endDate: '2027-02-28')['reasons'], 'ouvert le 1er janvier');

		$corporateTax = $this->compute(40000, startDate: '2026-01-10', endDate: '2027-02-28');

		$this->assertEquals([TRUE, [], 48285], [$corporateTax['isComputed'], $corporateTax['reasons'], $corporateTax['ceiling']], 'ouvert le 10 janvier, l\'impôt se calcule');
		$this->assertEquals([40000, 6000, 0, 6000], [
			$corporateTax['cases'][CorporateTaxLib::REDUCED_BASE],
			$corporateTax['cases'][CorporateTaxLib::REDUCED],
			$corporateTax['cases'][CorporateTaxLib::NORMAL_BASE],
			$corporateTax['cases'][CorporateTaxLib::TOTAL],
		], 'tout à 15 %');

	}

	/** Après une liquidation, aucun exercice ne suit : ni acompte, ni chapitre à l'écran, et le solde reste dû. */
	public function testALiquidationHasNoInstalment(): void {

		$eFinancialYear = new \financialYear\FinancialYear(['id' => 1, 'startDate' => '2026-01-01', 'endDate' => '2026-09-30', 'eDepositShown' => new Deposit()]);

		$screens = [];

		foreach([FALSE, TRUE] as $isLiquidated) {

			$corporateTax = $this->compute(40000, endDate: '2026-09-15', isLiquidated: $isLiquidated);

			$this->assertEquals([6990, '2027-01-15'], [$corporateTax['cases'][CorporateTaxLib::TOTAL], $corporateTax['deadline']], 'l\'impôt et l\'échéance du solde ne dépendent que des dates');
			$this->assertEquals([$isLiquidated === FALSE, $isLiquidated === FALSE], [$corporateTax['next'] !== NULL, $corporateTax['instalments'] !== NULL], 'un exercice suivant et ses acomptes, sauf après une liquidation');

			$screens[] = str_contains($this->getScreen($eFinancialYear, $corporateTax), '2571');

		}

		$this->assertEquals([TRUE, FALSE], $screens, 'l\'écran n\'invite à payer des acomptes que quand un exercice suit');

	}

	/** Une année civile sans bilan coupe l'impôt au 31 décembre, ce que la comptabilité ne sait pas faire. */
	public function testSinglePeriod(): void {

		$this->assertEquals([CorporateTaxLib::CALENDAR_YEAR], $this->compute(100000, startDate: '2025-01-01', endDate: '2026-02-28')['reasons'], 'commencé un 1er janvier et fini l\'année suivante, 2025 n\'a peut-être pas de bilan');
		$this->assertEquals([CorporateTaxLib::CALENDAR_YEAR], $this->compute(100000, startDate: '2024-11-01', endDate: '2026-01-31')['reasons'], 'trois années civiles, celle du milieu sans bilan');
		$this->assertEquals([CorporateTaxLib::CALENDAR_YEAR], $this->compute(0, startDate: '2025-01-01', endDate: '2026-02-28')['reasons'], 'une période qui peut être bénéficiaire sous un exercice déficitaire');

		$corporateTax = $this->compute(100000, startDate: '2025-01-01', endDate: '2026-02-28');

		$this->assertEquals([FALSE, NULL, NULL], [$corporateTax['isComputed'], $corporateTax['cases'][CorporateTaxLib::TOTAL], $corporateTax['instalments']], 'ni impôt ni acomptes');

		$this->assertEquals([], $this->compute(100000, startDate: '2025-07-01', endDate: '2026-06-30')['reasons'], 'un exercice décalé suit la clôture de son précédent, la veille de son début');
		$this->assertEquals([], $this->compute(100000, startDate: '2024-11-06', endDate: '2025-12-31')['reasons'], 'une société existante a clos en 2024, une société nouvelle déclare en une seule période');

	}

	/** Sans associés, ou avec des parts qui ne disent pas les 75 %, le taux ne se connaît pas. */
	public function testAssociates(): void {

		$corporateTax = $this->compute(100000, cAssociate: new \Collection());

		$this->assertEquals([FALSE, [CorporateTaxLib::ASSOCIATES_MISSING]], [$corporateTax['isComputed'], $corporateTax['reasons']], 'sans associés');
		$this->assertEquals([5000, NULL], [$corporateTax['cases'][CorporateTaxLib::PAID], $corporateTax['cases'][CorporateTaxLib::BALANCE]], 'les acomptes se lisent, le solde ne se calcule pas');

		$corporateTax = $this->compute(0, cAssociate: new \Collection());

		$this->assertEquals([TRUE, 0], [$corporateTax['isComputed'], $corporateTax['cases'][CorporateTaxLib::TOTAL]], 'une base nulle n\'a pas besoin du taux');

		$this->assertEquals([CorporateTaxLib::SHARES_OVER], $this->compute(100000, cAssociate: $this->associates([Associate::NATURAL, 60, 50], [Associate::NATURAL, 50, 50]))['reasons'], 'un capital qui dépasse 100 %');
		$this->assertEquals([CorporateTaxLib::SHARES_OVER], $this->compute(100000, cAssociate: $this->associates([Associate::NATURAL, 50, 60], [Associate::NATURAL, 50, 50]))['reasons'], 'des droits aux bénéfices qui dépassent 100 %');
		$this->assertEquals([CorporateTaxLib::SHARES_INCOMPLETE], $this->compute(100000, cAssociate: $this->associates([Associate::NATURAL, 60, 60]))['reasons'], 'il manque 40 %, peut-être des personnes physiques');
		$this->assertEquals([CorporateTaxLib::SHARES_INCOMPLETE], $this->compute(100000, cAssociate: $this->associates([Associate::NATURAL, 100, 70]))['reasons'], 'il manque 30 % des droits aux bénéfices');

		$corporateTax = $this->compute(100000, cAssociate: $this->associates([Associate::NATURAL, 80, 80]));

		$this->assertEquals([TRUE, TRUE, TRUE], [$corporateTax['isComputed'], $corporateTax['isReduced'], $corporateTax['isSharesIncomplete']], 'il manque 20 %, mais les personnes physiques saisies atteignent déjà 75 %');

		$corporateTax = $this->compute(100000, cAssociate: $this->associates([Associate::NATURAL, 60, 60], [Associate::LEGAL, 40, 20]));

		$this->assertEquals([TRUE, FALSE, TRUE, 25000], [$corporateTax['isComputed'], $corporateTax['isReduced'], $corporateTax['isSharesIncomplete'], $corporateTax['cases'][CorporateTaxLib::TOTAL]], 'le capital complet en laisse 40 % à une société, le taux réduit est exclu quels que soient les droits aux bénéfices');

		$corporateTax = $this->compute(100000, cAssociate: $this->associates([Associate::NATURAL, 60, 80], [Associate::LEGAL, 20, 20]));

		$this->assertEquals([FALSE, [CorporateTaxLib::SHARES_INCOMPLETE]], [$corporateTax['isComputed'], $corporateTax['reasons']], 'le capital incomplet peut encore revenir à des personnes physiques, que les droits aux bénéfices complets laissent à 80 %');

		$this->assertEquals(FALSE, $this->compute(100000)['isSharesIncomplete'], 'des parts complètes');

	}

	/** L'entrepreneur individuel à l'IS tient lieu d'associé unique : sans associé saisi, seul le chiffre d'affaires se lit. */
	public function testIndividualEntrepreneur(): void {

		$corporateTax = $this->compute(100000, isPaidUp: FALSE, cAssociate: new \Collection(), isCompany: FALSE);

		$this->assertEquals([TRUE, [], FALSE], [$corporateTax['isComputed'], $corporateTax['reasons'], $corporateTax['isSharesIncomplete']], 'calculé sans associé');
		$this->assertEquals(['turnover' => TRUE, 'paidUp' => TRUE, 'natural' => TRUE], $corporateTax['conditions'], 'ni capital à libérer ni associé à compter');
		$this->assertEquals([42500, 6375, 57500, 14375, 20750], [
			$corporateTax['cases'][CorporateTaxLib::REDUCED_BASE],
			$corporateTax['cases'][CorporateTaxLib::REDUCED],
			$corporateTax['cases'][CorporateTaxLib::NORMAL_BASE],
			$corporateTax['cases'][CorporateTaxLib::NORMAL],
			$corporateTax['cases'][CorporateTaxLib::TOTAL],
		], '15 % jusqu\'au plafond, 25 % au-delà');

		$corporateTax = $this->compute(100000, turnover: 10000001, cAssociate: new \Collection(), isCompany: FALSE);

		$this->assertEquals([TRUE, ['turnover' => FALSE, 'paidUp' => TRUE, 'natural' => TRUE], 25000], [$corporateTax['isComputed'], $corporateTax['conditions'], $corporateTax['cases'][CorporateTaxLib::TOTAL]], 'le chiffre d\'affaires fait tout passer à 25 %');

	}

	/** Le solde se paie le 15 du quatrième mois qui suit la clôture, le 15 mai pour une clôture au 31 décembre. */
	public function testDeadline(): void {

		$this->assertEquals('2027-05-15', CorporateTaxLib::getDeadline('2026-12-31'), 'clôture au 31 décembre');
		$this->assertEquals('2027-01-15', CorporateTaxLib::getDeadline('2026-09-30'), 'clôture au 30 septembre');
		$this->assertEquals('2026-07-15', CorporateTaxLib::getDeadline('2026-03-31'), 'clôture au 31 mars');
		$this->assertEquals('2027-03-15', CorporateTaxLib::getDeadline('2026-11-30'), 'clôture au 30 novembre');

	}

	/** Quatre quarts de l'impôt ramené à douze mois, aux échéances que fixe la clôture. */
	public function testInstalments(): void {

		$instalments = $this->compute(100000)['instalments'];

		$this->assertEquals([TRUE, 5188, CorporateTaxLib::FIRST_UNKNOWN], [$instalments['isDue'], $instalments['quarter'], $instalments['first']], 'un quart de 20 750 €, et le premier avant la déclaration, sur un impôt précédent inconnu');
		$this->assertEquals([
			['date' => '2027-03-15', 'amount' => NULL],
			['date' => '2027-06-15', 'amount' => NULL],
			['date' => '2027-09-15', 'amount' => 5188],
			['date' => '2027-12-15', 'amount' => 5188],
		], $instalments['list'], 'sans l\'impôt de l\'exercice précédent, ni le premier acompte ni sa régularisation ne se connaissent');

		$this->assertEquals([3000, 7376, 5188, 5188], $this->getAmounts($this->compute(100000, annualPrevious: 12000)), 'le premier sur l\'exercice précédent, régularisé au deuxième');
		$this->assertEquals([0, 10376, 5188, 5188], $this->getAmounts($this->compute(100000, annualPrevious: 0)), 'après un exercice sans impôt, le premier se verse avec le deuxième (BOI-IS-DECLA-20-10 § 130)');
		$this->assertEquals([12500, 0, 3064, 5188], $this->getAmounts($this->compute(100000, annualPrevious: 50000)), 'un premier plus grand que la moitié se retranche aussi du troisième');
		$this->assertEquals([0, 10376, 5188, 5188], $this->getAmounts($this->compute(100000, annualPrevious: 3000)), 'un impôt précédent de 3 000 € dispense du premier, que le deuxième régularise (BOI-IS-DECLA-20-10 § 370)');
		$this->assertEquals([750, 9626, 5188, 5188], $this->getAmounts($this->compute(100000, annualPrevious: 3001)), 'à 3 001 €, le premier est dû');

		$corporateTax = $this->compute(100000, isPreviousIncomeTax: TRUE);

		$this->assertEquals(CorporateTaxLib::FIRST_INCOME_TAX, $corporateTax['instalments']['first'], 'après un exercice à l\'impôt sur le revenu');
		$this->assertEquals([0, 10376, 5188, 5188], $this->getAmounts($corporateTax), 'premier exercice à l\'impôt sur les sociétés : rien au premier acompte, la moitié au deuxième (BOI-IS-DECLA-20-30 § 10)');
		$this->assertEquals(CorporateTaxLib::FIRST_PREVIOUS, $this->compute(100000, annualPrevious: 12000)['instalments']['first'], 'sur l\'impôt de l\'exercice précédent');
		$this->assertEquals(NULL, $this->compute(100000, startDate: '2025-06-01', endDate: '2026-05-31', isPreviousIncomeTax: TRUE)['instalments']['first'], 'un premier acompte qui suit la déclaration se calcule sur l\'exercice, quel que soit le précédent');

		$instalments = $this->compute(100000, startDate: '2025-06-01', endDate: '2026-05-31', annualPrevious: 12000)['instalments'];

		$this->assertEquals(NULL, $instalments['first'], 'clôture au 31 mai : le premier acompte suit la déclaration, due le 31 août');
		$this->assertEquals([
			['date' => '2026-09-15', 'amount' => 5188],
			['date' => '2026-12-15', 'amount' => 5188],
			['date' => '2027-03-15', 'amount' => 5188],
			['date' => '2027-06-15', 'amount' => 5188],
		], $instalments['list'], 'clôture du 20 mai au 19 août, premier acompte au 15 septembre');

		$this->assertEquals(['2026-12-15', TRUE], $this->getFirst($this->compute(100000, startDate: '2025-10-01', endDate: '2026-09-30')), 'clôture au 30 septembre, premier au 15 décembre, avant la déclaration due le 31 décembre');
		$this->assertEquals(['2026-12-15', TRUE], $this->getFirst($this->compute(100000, startDate: '2025-11-20', endDate: '2026-11-19')), 'le 19 novembre ferme encore la tranche du 15 décembre');
		$this->assertEquals(['2027-03-15', FALSE], $this->getFirst($this->compute(100000, startDate: '2025-11-21', endDate: '2026-11-20')), 'le 20 novembre ouvre celle du 15 mars, après la déclaration due le 20 février');
		$this->assertEquals(['2026-03-15', TRUE], $this->getFirst($this->compute(100000, startDate: '2025-02-20', endDate: '2026-02-19')), 'le 19 février ferme encore la tranche du 15 mars, avant la déclaration due le 19 mai');
		$this->assertEquals(['2026-06-15', FALSE], $this->getFirst($this->compute(100000, startDate: '2025-02-21', endDate: '2026-02-20')), 'le 20 février ouvre celle du 15 juin, après la déclaration due le 20 mai');
		$this->assertEquals(['2026-06-15', TRUE], $this->getFirst($this->compute(100000, startDate: '2025-05-20', endDate: '2026-05-19')), 'le 19 mai ferme encore la tranche du 15 juin, avant la déclaration due le 19 août');
		$this->assertEquals(['2026-09-15', FALSE], $this->getFirst($this->compute(100000, startDate: '2025-05-21', endDate: '2026-05-20')), 'le 20 mai ouvre celle du 15 septembre, après la déclaration due le 20 août');
		$this->assertEquals(['2026-09-15', TRUE], $this->getFirst($this->compute(100000, startDate: '2025-08-20', endDate: '2026-08-19')), 'le 19 août ferme encore la tranche du 15 septembre, avant la déclaration due le 19 novembre');
		$this->assertEquals(['2026-12-15', FALSE], $this->getFirst($this->compute(100000, startDate: '2025-08-21', endDate: '2026-08-20')), 'le 20 août ouvre celle du 15 décembre, après la déclaration due le 20 novembre');
		$this->assertEquals(['2027-03-15', TRUE], $this->getFirst($this->compute(100000, startDate: '2025-12-16', endDate: '2026-12-15')), 'clôture au 15 décembre, premier le 15 mars, le jour même où expire le délai de déclaration : encore sur l\'exercice précédent');

		$instalments = $this->compute(100000, startDate: '2026-01-01', endDate: '2026-09-15')['instalments'];

		$this->assertEquals(7761, $instalments['quarter'], 'sur 8,5 mois, l\'impôt de 21 990 € ramené à douze mois fait 31 045 €');

	}

	/**
	 * Chaque acompte est arrondi à l'euro le plus proche, et non leur total (article 1668 du CGI, 1). 45 750 € d'impôt font
	 * des acomptes de 11 438 €, et deux acomptes de 22 876 €, pas la moitié de 22 875 €. Du 20 janvier au 31 décembre, onze
	 * mois et 12 trentièmes, 45 962 € d'impôt font 48 381 € sur douze mois, des acomptes de 12 095 €, et deux de 24 190 €.
	 * Le deuxième vaut le même montant que l'exercice soit connu comme le premier, ou que l'écran ne puisse que le supposer.
	 */
	public function testTwoInstalmentsAreTwoRoundedQuarters(): void {

		$eFinancialYear = new \financialYear\FinancialYear(['id' => 1, 'startDate' => '2026-01-01', 'endDate' => '2026-12-31', 'eDepositShown' => new Deposit()]);

		$twelveMonths = s("Les trois acomptes suivants sont calculés sur l'impôt de {year} ramené à douze mois.", ['year' => '2026']);

		// Ouverture d'un exercice clos en décembre, d'un autre de même durée clos en mai, impôt sur douze mois, un acompte,
		// deux acomptes, et la moitié que gardait une photo plus ancienne
		$cases = [
			['2026-01-01', '2025-06-01', 45750, 11438, 22876, 22875],
			['2026-01-20', '2025-06-20', 48381, 12095, 24190, 24191],
		];

		foreach($cases as [$startDate, $startDateMay, $annual, $quarter, $amount, $half]) {

			$corporateTax = $this->compute(200000, startDate: $startDate);

			$this->assertEquals([$annual, [NULL, NULL, $quarter, $quarter]], [$corporateTax['annual'], $this->getAmounts($corporateTax)], $annual.' € sur douze mois, premier exercice inconnu');
			$this->assertEquals([0, $amount, $quarter, $quarter], $this->getAmounts($this->compute(200000, startDate: $startDate, isPreviousIncomeTax: TRUE)), $annual.' € sur douze mois, premier exercice connu');

			$this->assertEquals([$quarter, $quarter, $quarter, $quarter], $this->getAmounts($this->compute(200000, startDate: $startDateMay, endDate: '2026-05-31')), $annual.' € sur douze mois, le premier acompte après la déclaration : rien à régulariser');
			$this->assertEquals([$quarter, $quarter, $quarter, $quarter], $this->getAmounts($this->compute(200000, startDate: $startDate, annualPrevious: $annual)), $annual.' € sur douze mois, comme l\'exercice précédent : rien à régulariser');

			$corporateTaxOlder = $corporateTax;
			$corporateTaxOlder['instalments']['half'] = $half;

			$sentence = s("Si {year} est votre premier exercice à l'impôt sur les sociétés, versez {amount} € en tout, soit deux acomptes de {quarter} €. Sinon, ajoutez ou déduisez la régularisation du premier acompte.", [
				'year' => '2026',
				'amount' => \util\TextUi::number($amount, 0),
				'quarter' => \util\TextUi::number($quarter, 0),
			]);

			foreach(['le jour même' => $corporateTax, 'depuis la photo' => $this->readPhoto($corporateTax), 'depuis une photo plus ancienne' => $this->readPhoto($corporateTaxOlder)] as $label => $value) {

				$screen = $this->getScreen($eFinancialYear, $value);

				$this->assertEquals(TRUE, str_contains($this->getRow($screen, $value, 1), $sentence), $annual.' € sur douze mois, '.$label.' : deux acomptes arrondis, à la ligne du deuxième');
				$this->assertEquals(TRUE, str_contains($this->getRow($screen, $value, 1), '>'.new TaxReturnUi()->getCaseOrZero($quarter).'</td>'), $annual.' € sur douze mois, '.$label.' : un seul acompte en face, la note disant ce qui s\'y ajoute');
				$this->assertEquals($startDate !== '2026-01-01', str_contains($this->getRow($screen, $value, 0), $twelveMonths), $annual.' € sur douze mois, '.$label.' : la ligne du premier dit quand l\'impôt est ramené à douze mois');

			}

		}

	}

	/**
	 * Une activité qui commence n'a pas d'exercice avant elle : rien au premier acompte, et les suivants comme après un
	 * exercice à l'impôt sur le revenu. 45 962 € sur onze mois et 12 trentièmes font 48 381 € sur douze, 12 095 € par quart.
	 */
	public function testAStartedActivityHasNoFirstInstalment(): void {

		$corporateTax = $this->compute(200000, startDate: '2026-01-20', isStarted: TRUE);

		$this->assertEquals(CorporateTaxLib::FIRST_INCOME_TAX, $corporateTax['instalments']['first'], 'le premier exercice');
		$this->assertEquals([0, 24190, 12095, 12095], $this->getAmounts($corporateTax), 'rien, deux quarts, puis un quart à chaque échéance');
		$this->assertEquals(['isDue' => FALSE, 'reason' => CorporateTaxLib::NO_PROFIT], $this->compute(0, startDate: '2026-01-20', isStarted: TRUE)['instalments'], 'sans bénéfice, aucun acompte');

	}

	/**
	 * Les acomptes se calculent sur un impôt ramené à douze mois, qui n'est pas celui que l'écran affiche quand l'exercice
	 * n'en dure pas douze (article 359 de l'annexe III au CGI, 1). La ligne du premier le dit, des quatre acomptes quand il
	 * se calcule comme les autres, des trois suivants sinon. À douze mois, ou quand les trois suivants sont nuls, rien.
	 * Calculé sur l'exercice précédent, le premier dit de même si c'est cet exercice qui n'a pas duré douze mois.
	 */
	public function testTheInstalmentsSayTheTaxTheyAreComputedOn(): void {

		$yearsBefore = "2024\u{00A0}-\u{00A0}2025";
		$years = "2025\u{00A0}-\u{00A0}2026";

		// Ouverture, clôture, bénéfice, ce qui précède, les deux exercices nommés et ce que dit la ligne du premier acompte
		$cases = [
			'douze mois, exercice précédent connu' => ['2026-01-01', '2026-12-31', 200000, ['annualPrevious' => 12000], '2025', '2026', ['previous']],
			'dix mois, exercice précédent connu' => ['2026-03-01', '2026-12-31', 200000, ['annualPrevious' => 12000], $years, '2026', ['previous', 'three']],
			'douze mois, exercice précédent hors de douze mois' => ['2026-01-01', '2026-12-31', 200000, ['annualPrevious' => 12000, 'isPreviousProrated' => TRUE], '2025', '2026', ['previousProrated']],
			'dix mois, exercice précédent hors de douze mois' => ['2026-03-01', '2026-12-31', 200000, ['annualPrevious' => 12000, 'isPreviousProrated' => TRUE], $years, '2026', ['previousProrated', 'three']],
			'douze mois, exercice précédent hors de douze mois à l\'impôt inconnu' => ['2026-01-01', '2026-12-31', 200000, ['isPreviousProrated' => TRUE], '2025', '2026', ['unknown']],
			'douze mois, exercice précédent inconnu' => ['2026-01-01', '2026-12-31', 200000, [], '2025', '2026', ['unknown']],
			'dix mois, exercice précédent inconnu' => ['2026-03-01', '2026-12-31', 200000, [], $years, '2026', ['unknown', 'three']],
			'douze mois, premier exercice' => ['2026-01-01', '2026-12-31', 200000, ['isPreviousIncomeTax' => TRUE], '2025', '2026', ['incomeTax']],
			'dix mois, premier exercice' => ['2026-03-01', '2026-12-31', 200000, ['isPreviousIncomeTax' => TRUE], $years, '2026', ['incomeTax', 'three']],
			'onze mois et 12 trentièmes, ouverture corrigée' => ['2026-01-20', '2026-12-31', 200000, ['isStarted' => TRUE], $years, '2026', ['incomeTax', 'three']],
			'douze mois, premier acompte après la déclaration' => ['2025-06-01', '2026-05-31', 200000, [], $yearsBefore, $years, []],
			'cinq mois, premier acompte après la déclaration' => ['2026-01-01', '2026-05-31', 200000, [], '2025', '2026', ['four']],
			'quatorze mois, premier acompte après la déclaration' => ['2025-04-01', '2026-05-31', 200000, [], $yearsBefore, $years, ['four']],
			'six mois, 3 000 € sur douze, seul le premier est dû' => ['2026-07-01', '2026-12-31', 10000, ['annualPrevious' => 12000], $years, '2026', ['deducted']],
			'six mois, 3 000 € sur douze, le premier inconnu' => ['2026-07-01', '2026-12-31', 10000, [], $years, '2026', ['unknownAlone']],
		];

		foreach($cases as $label => [$startDate, $endDate, $profit, $before, $previous, $year, $expected]) {

			$eFinancialYear = new \financialYear\FinancialYear(['id' => 1, 'startDate' => $startDate, 'endDate' => $endDate, 'eDepositShown' => new Deposit()]);
			$corporateTax = $this->compute($profit, ...$before, startDate: $startDate, endDate: $endDate);

			$sentences = [
				'previous' => s("Calculé sur l'impôt de {previous}, et régularisé avec le deuxième acompte.", ['previous' => $previous]),
				'previousProrated' => s("Calculé sur l'impôt de {previous} ramené à douze mois, et régularisé avec le deuxième acompte.", ['previous' => $previous]),
				'unknown' => s("Si votre exercice {previous} était à l'impôt sur les sociétés, le premier acompte est calculé sur lui et régularisé avec le deuxième. Si {year} est votre premier exercice à l'impôt sur les sociétés, rien n'est dû à cette date.", ['previous' => $previous, 'year' => $year]),
				'unknownAlone' => s("Si votre exercice {previous} était à l'impôt sur les sociétés, le premier acompte est calculé sur lui. Si {year} est votre premier exercice à l'impôt sur les sociétés, rien n'est dû à cette date.", ['previous' => $previous, 'year' => $year]),
				'incomeTax' => s("{year} est votre premier exercice à l'impôt sur les sociétés, donc rien n'est dû à cette date.", ['year' => $year]),
				'deducted' => s("Comme les trois acomptes suivants sont nuls, les {amount} versés le {date} viendront en déduction du solde de l'exercice.", ['amount' => \util\TextUi::money(3000, precision: 0), 'date' => \util\DateUi::numeric('2027-03-15', \util\DateUi::DAY_MONTH)]),
				'three' => s("Les trois acomptes suivants sont calculés sur l'impôt de {year} ramené à douze mois.", ['year' => $year]),
				'four' => s("Les quatre acomptes sont calculés sur l'impôt de {year} ramené à douze mois.", ['year' => $year]),
			];

			$screen = $this->getScreen($eFinancialYear, $corporateTax);
			$first = $this->getRow($screen, $corporateTax, 0);

			$positions = array_filter(array_map(fn(string $sentence) => strpos($first, $sentence), $sentences), is_int(...));
			asort($positions);

			$this->assertEquals($expected, array_keys($positions), $label.' : ce que dit la ligne du premier acompte, dans l\'ordre de l\'écran');
			$this->assertEquals(array_intersect($expected, ['previousProrated', 'three', 'four']) !== [], str_contains($screen, 'douze mois'), $label.' : l\'écran ne parle de douze mois que si les acomptes s\'en déduisent');

		}

	}

	/**
	 * Une liasse déposée garde ce que sa photo dit du premier acompte. Une photo prise avant que l'exercice précédent hors
	 * de douze mois ait sa phrase dit `previous` : l'écran nomme l'exercice sans dire son impôt ramené, sans avertissement.
	 */
	public function testAnOlderDepositNamesThePreviousFinancialYearOnly(): void {

		$eFinancialYear = new \financialYear\FinancialYear(['id' => 1, 'startDate' => '2026-01-01', 'endDate' => '2026-12-31', 'eDepositShown' => new Deposit()]);

		$corporateTax = $this->compute(200000, annualPrevious: 12000, isPreviousProrated: TRUE);

		$corporateTaxOlder = $corporateTax;
		$corporateTaxOlder['instalments']['first'] = 'previous';

		$cases = [
			'une photo d\'aujourd\'hui' => [$corporateTax, [FALSE, TRUE]],
			'une photo plus ancienne' => [$corporateTaxOlder, [TRUE, FALSE]],
		];

		foreach($cases as $label => [$value, $expected]) {

			$corporateTaxPhoto = $this->readPhoto($value);

			$warnings = [];
			set_error_handler(function(int $errno, string $message) use(&$warnings) {
				$warnings[] = $message;
				return TRUE;
			});

			try {
				$screen = $this->getScreen($eFinancialYear, $corporateTaxPhoto);
			} finally {
				restore_error_handler();
			}

			$this->assertEquals([], $warnings, $label.' : aucun avertissement');
			$this->assertEquals($expected, [
				str_contains($screen, s("Calculé sur l'impôt de {previous}, et régularisé avec le deuxième acompte.", ['previous' => '2025'])),
				str_contains($screen, s("Calculé sur l'impôt de {previous} ramené à douze mois, et régularisé avec le deuxième acompte.", ['previous' => '2025'])),
			], $label.' : l\'exercice précédent nommé, ou nommé avec son impôt ramené');

		}

	}

	/**
	 * Le seuil de 3 000 € se juge sur l'impôt ramené à douze mois (article 359 de l'annexe III au CGI, 3). Six mois à
	 * 10 000 € de bénéfice font 1 500 € d'impôt, et quinze mois à 25 000 € en font 3 750 € : 3 000 € sur douze mois, comme
	 * une année à 20 000 €.
	 */
	public function testTheThresholdIsTheOneOfTwelveMonths(): void {

		$cases = [
			'douze mois' => ['2026-01-01', 20000, 3000, '2026', [TRUE, FALSE]],
			'six mois' => ['2026-07-01', 10000, 1500, '2026', [FALSE, TRUE]],
			'quinze mois' => ['2025-10-01', 25000, 3750, "2025\u{00A0}-\u{00A0}2026", [FALSE, TRUE]],
		];

		foreach($cases as $label => [$startDate, $profit, $total, $year, $expected]) {

			$eFinancialYear = new \financialYear\FinancialYear(['id' => 1, 'startDate' => $startDate, 'endDate' => '2026-12-31', 'eDepositShown' => new Deposit()]);
			$corporateTax = $this->compute($profit, startDate: $startDate, isPreviousIncomeTax: TRUE);

			$this->assertEquals(
				[$total, 3000, ['isDue' => FALSE, 'reason' => CorporateTaxLib::BELOW_THRESHOLD]],
				[$corporateTax['cases'][CorporateTaxLib::TOTAL], $corporateTax['annual'], $corporateTax['instalments']],
				$label.' : l\'impôt affiché, 3 000 € sur douze mois, et aucun acompte'
			);

			$screen = $this->getScreen($eFinancialYear, $corporateTax);
			$arguments = ['next' => '2027', 'year' => $year, 'threshold' => \util\TextUi::number(3000, 0)];

			$this->assertEquals($expected, [
				str_contains($screen, s("Aucun acompte n'est dû pour {next}, car l'impôt de {year} ne dépasse pas {threshold} €.", $arguments)),
				str_contains($screen, s("Aucun acompte n'est dû pour {next}, car l'impôt de {year} ramené à douze mois ne dépasse pas {threshold} €.", $arguments)),
			], $label.' : le seuil se compare à l\'impôt affiché, ou à celui de douze mois');

		}

	}

	/**
	 * Un exercice clos au 31 mai se déclare avant son premier acompte, qui se calcule donc sur lui, activité nouvelle
	 * comprise. Du 10 juin au 9 mai, onze mois, puis 22 jours : 41 556 € à 15 % et 58 444 € à 25 % font 20 844 € d'impôt,
	 * 21 318 € sur douze mois.
	 */
	public function testAFirstInstalmentAfterTheDeclarationIsAlwaysAQuarter(): void {

		$corporateTax = $this->compute(100000, startDate: '2025-06-10', endDate: '2026-05-31', isStarted: TRUE);

		$this->assertEquals([NULL, [5330, 5330, 5330, 5330]], [$corporateTax['instalments']['first'], $this->getAmounts($corporateTax)], 'quatre quarts, le premier compris');

	}

	/** Sans ouverture corrigée, rien ne dit si l'exercice est le premier : l'écran garde les deux cas à chaque acompte. */
	public function testAnUncorrectedOpeningKeepsBothCases(): void {

		$eFinancialYear = new \financialYear\FinancialYear(['id' => 1, 'startDate' => '2026-01-01', 'endDate' => '2026-12-31', 'eDepositShown' => new Deposit()]);

		$screen = $this->getScreen($eFinancialYear, $this->compute(200000));

		$this->assertTrue(str_contains($screen, s("Si votre exercice {previous} était à l'impôt sur les sociétés, le premier acompte est calculé sur lui et régularisé avec le deuxième. Si {year} est votre premier exercice à l'impôt sur les sociétés, rien n'est dû à cette date.", ['previous' => '2025', 'year' => '2026'])), 'les deux cas du premier acompte');
		$this->assertTrue(str_contains($screen, s("Si {year} est votre premier exercice à l'impôt sur les sociétés, versez {amount} € en tout, soit deux acomptes de {quarter} €. Sinon, ajoutez ou déduisez la régularisation du premier acompte.", ['year' => '2026', 'amount' => \util\TextUi::number(22876, 0), 'quarter' => \util\TextUi::number(11438, 0)])), 'et les deux du deuxième');

	}

	/** Aucun acompte après un exercice sans bénéfice, ni quand l'impôt n'excède pas 3 000 €. */
	public function testNoInstalment(): void {

		$this->assertEquals(['isDue' => FALSE, 'reason' => CorporateTaxLib::NO_PROFIT], $this->compute(0, annualPrevious: 0)['instalments'], 'sans bénéfice, après un exercice sans impôt');
		$this->assertEquals(['isDue' => FALSE, 'reason' => CorporateTaxLib::BELOW_THRESHOLD], $this->compute(20000, annualPrevious: 3000)['instalments'], '3 000 € tout juste, après un impôt qui dispense aussi du premier');
		$this->assertEquals(['isDue' => FALSE, 'reason' => CorporateTaxLib::NO_PROFIT], $this->compute(0, isPreviousIncomeTax: TRUE)['instalments'], 'sans bénéfice, après un exercice à l\'impôt sur le revenu');
		$this->assertEquals(['isDue' => FALSE, 'reason' => CorporateTaxLib::NO_PROFIT], $this->compute(0, startDate: '2025-06-01', endDate: '2026-05-31', annualPrevious: 12000)['instalments'], 'sans bénéfice, le premier acompte suivant la déclaration');
		$this->assertEquals(TRUE, $this->compute(20004, annualPrevious: 0)['instalments']['isDue'], '3 001 €');

		$instalments = $this->compute(0, annualPrevious: 12000)['instalments'];

		$this->assertEquals([TRUE, CorporateTaxLib::NO_PROFIT, CorporateTaxLib::FIRST_PREVIOUS], [$instalments['isDue'], $instalments['reason'], $instalments['first']], 'sans bénéfice, le premier acompte reste dû sur l\'exercice précédent (article 359 de l\'annexe III au CGI)');
		$this->assertEquals([3000, 0, 0, 0], $this->getAmounts(['instalments' => $instalments]), 'et sa régularisation ne reprend rien');
		$instalments = $this->compute(20000, annualPrevious: 12000)['instalments'];

		$this->assertEquals([TRUE, CorporateTaxLib::BELOW_THRESHOLD], [$instalments['isDue'], $instalments['reason']], 'sous 3 000 €, le premier acompte reste dû et se déduira du solde, sans la dispense du déficit');
		$this->assertEquals([3000, 0, 0, 0], $this->getAmounts(['instalments' => $instalments]), 'de même sous 3 000 €');

		$instalments = $this->compute(0)['instalments'];

		$this->assertEquals([TRUE, CorporateTaxLib::FIRST_UNKNOWN], [$instalments['isDue'], $instalments['first']], 'sans bénéfice, un impôt précédent inconnu laisse le premier acompte possible');
		$this->assertEquals([NULL, 0, 0, 0], $this->getAmounts(['instalments' => $instalments]), 'seul le premier ne se connaît pas');

	}

	/** Un solde en 109, 1011, 1012, 1014 ou 4562 dit un capital non libéré, un 101 nu se signale. */
	public function testPaidUp(): void {

		$this->assertEquals(TRUE, CorporateTaxLib::isPaidUp(['10130000' => -10000.0, '512' => 10000.0]), 'capital appelé et versé');
		$this->assertEquals(FALSE, CorporateTaxLib::isPaidUp(['10120000' => -2000.0]), 'capital appelé non versé');
		$this->assertEquals(FALSE, CorporateTaxLib::isPaidUp(['10110000' => -2000.0]), 'capital non appelé');
		$this->assertEquals(FALSE, CorporateTaxLib::isPaidUp(['109' => 2000.0]), 'actionnaires, capital souscrit non appelé');
		$this->assertEquals(FALSE, CorporateTaxLib::isPaidUp(['10140000' => -2000.0]), 'capital appelé non versé du plan agricole');
		$this->assertEquals(FALSE, CorporateTaxLib::isPaidUp(['45620000' => 2000.0]), 'apporteurs, capital appelé non versé du plan général');
		$this->assertEquals(FALSE, CorporateTaxLib::isPaidUp(['45625000' => 2000.0]), 'et ses sous-comptes');

		$this->assertEquals(['10100000'], CorporateTaxLib::getCapitalUnsubdivided(['10100000' => -10000.0, '10130000' => -5000.0, '512' => 10000.0]), 'seul le 101 nu qui porte un solde');

	}

	/** L'écart avec le 695 se dit à partir d'un euro, et un 695 vide se tait. */
	public function testBookedGap(): void {

		$corporateTax = $this->compute(100000);

		$this->assertEquals([], CorporateTaxLib::getBookedGap(['69500000' => 20750.4], $corporateTax), 'l\'impôt comptabilisé');
		$this->assertEquals(['booked' => 20000, 'computed' => 20750], CorporateTaxLib::getBookedGap(['69500000' => 15000.0, '69510000' => 5000.0], $corporateTax), 'un 695 avec ses sous-comptes, qui s\'écarte');
		$this->assertEquals([], CorporateTaxLib::getBookedGap(['512' => 1000.0], $corporateTax), 'un 695 vide');
		$this->assertEquals([], CorporateTaxLib::getBookedGap(['69500000' => 15000.0], $this->compute(100000, cAssociate: new \Collection())), 'un impôt non calculé');

	}

	/** Les acomptes versés : les débits du 444 payés en trésorerie, moins la dette d'impôt d'ouverture. */
	public function testPaid(): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		$this->assertEquals(0, TaxReturnLib::getCorporateTaxPaid($eFinancialYear), 'aucune écriture de F5 ne porte le compte 444');

		$this->createPiece([
			[\journal\Operation::DEBIT, '444', 3000.0],
			[\journal\Operation::CREDIT, '512', 3000.0],
		]);

		$this->assertEquals(3000, TaxReturnLib::getCorporateTaxPaid($eFinancialYear), 'un acompte payé par la banque');

		$this->createPiece([
			[\journal\Operation::DEBIT, '444', 500.0],
			[\journal\Operation::CREDIT, '699', 500.0],
		]);

		$this->createPiece([
			[\journal\Operation::DEBIT, '444', 200.0],
		], hasHash: FALSE);

		$this->assertEquals(3000, TaxReturnLib::getCorporateTaxPaid($eFinancialYear), 'ni un crédit d\'impôt imputé, ni une ligne sans pièce');

		$this->createPiece([
			[\journal\Operation::DEBIT, '512', 1000.0],
			[\journal\Operation::CREDIT, '444', 1000.0],
		], isOpening: TRUE);

		$this->assertEquals(2000, TaxReturnLib::getCorporateTaxPaid($eFinancialYear), 'le solde de l\'exercice précédent, réglé dans l\'exercice, n\'est pas un acompte');

		$this->createPiece([
			[\journal\Operation::DEBIT, '512', 5000.0],
			[\journal\Operation::CREDIT, '444', 5000.0],
		], isOpening: TRUE);

		$this->assertEquals(0, TaxReturnLib::getCorporateTaxPaid($eFinancialYear), 'une dette d\'ouverture plus grande que les versements : aucun acompte');

	}

	/**
	 * La note du premier acompte nomme l'exercice précédent : ses dates quand OTF le connaît, même court, douze mois
	 * qui finissent la veille sinon.
	 */
	public function testPrevious(): void {

		$this->assertEquals(['startDate' => '2025-01-01', 'endDate' => '2025-12-31'], $this->compute(100000)['previous'], 'douze mois quand OTF ne le connaît pas');
		$this->assertEquals(['startDate' => '2024-06-01', 'endDate' => '2025-05-31'], $this->compute(100000, startDate: '2025-06-01', endDate: '2026-05-31')['previous'], 'douze mois décalés');

		$previous = ['startDate' => '2025-07-01', 'endDate' => '2025-12-31'];
		$this->assertEquals($previous, $this->compute(100000, previous: $previous)['previous'], 'un exercice précédent court, connu de OTF');

	}

	/**
	 * L'exercice précédent à l'impôt sur le revenu se lit sur son impôt, l'EARL de F5 relevant de l'IR à défaut d'un
	 * choix saisi. F5 n'est pas en bêta de l'activité annexe : aucun de ses exercices ne peut en porter une.
	 */
	public function testPreviousIncomeTax(): void {

		$eFinancialYearPrevious = $this->financialYearByYear('2025');

		$this->assertEquals([FALSE, FALSE], [$eFinancialYearPrevious->isCorporateTax(), $eFinancialYearPrevious->acceptAncillaryResult()], 'l\'exercice 2025 de F5 est à l\'IR, sans activité annexe possible');
		$this->assertEquals(TRUE, $this->getData('2026')['isPreviousIncomeTax'], 'un exercice précédent à l\'IR');
		$this->assertEquals(FALSE, $this->getData('2025')['isPreviousIncomeTax'], 'un premier exercice dans OTF, dont le précédent ne se connaît pas');
		$this->assertEquals($eFinancialYearPrevious->extracts(['startDate', 'endDate']), $this->getData('2026')['corporateTax']['previous'], 'l\'exercice précédent connu de OTF, avec ses dates');

		// build() dirait si l'impôt se choisit encore sur cet exercice : le test veut seulement un exercice précédent à
		// l'IS, quel que soit l'état qui en aurait permis la saisie
		\financialYear\FinancialYear::model()->update($eFinancialYearPrevious, ['incomeTax' => \financialYear\FinancialYear::IS]);

		$this->assertEquals(FALSE, $this->getData('2026')['isPreviousIncomeTax'], 'un exercice précédent à l\'IS');

	}

	private function getData(string $year): array {

		$eFinancialYear = $this->financialYearByYear($year);

		// L'identité de la liasse lit le nom et le SIRET de la structure
		$eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId($this->eStructure['id'])
			->get();

		return TaxReturnLib::getData2033($eStructure, $eFinancialYear, \structure\ConfigurationLib::getHasVatByDate($eStructure, $eFinancialYear['startDate']));

	}

	/**
	 * L'impôt d'un exercice de 2026 d'une société dont deux personnes physiques détiennent tout le capital, au
	 * capital libéré, avec 500 000 € de chiffre d'affaires et 5 000 € d'acomptes, sauf ce que le cas change.
	 */
	private function compute(int $profit, string $startDate = '2026-01-01', string $endDate = '2026-12-31', int $turnover = 500000, bool $isPaidUp = TRUE, ?\Collection $cAssociate = NULL, int $paid = 5000, int $credits = 0, ?int $annualPrevious = NULL, bool $isPreviousIncomeTax = FALSE, bool $isCompany = TRUE, ?array $previous = NULL, bool $isStarted = FALSE, bool $isLiquidated = FALSE, bool $isPreviousProrated = FALSE): array {

		return CorporateTaxLib::compute(
			profit: $profit,
			startDate: $startDate,
			endDate: $endDate,
			turnover: $turnover,
			isCompany: $isCompany,
			isPaidUp: $isPaidUp,
			cAssociate: $cAssociate ?? $this->associates([Associate::NATURAL, 60, 60], [Associate::NATURAL, 40, 40]),
			paid: $paid,
			credits: $credits,
			annualPrevious: $annualPrevious,
			isPreviousIncomeTax: $isPreviousIncomeTax,
			previous: $previous,
			isStarted: $isStarted,
			isLiquidated: $isLiquidated,
			isPreviousProrated: $isPreviousProrated
		);

	}

	/**
	 * Des associés par [type, part du capital, part des bénéfices].
	 */
	private function associates(array ...$associates): \Collection {

		$cAssociate = new \Collection();

		foreach($associates as [$type, $capitalShare, $profitShare]) {
			$cAssociate[] = new Associate([
				'type' => $type,
				'capitalShare' => (float)$capitalShare,
				'profitShare' => (float)$profitShare,
			]);
		}

		return $cAssociate;

	}

	/** L'onglet de l'impôt d'une société au capital de 10 000 €, lu sans pouvoir l'écrire. */
	private function getScreen(\financialYear\FinancialYear $eFinancialYear, array $corporateTax): string {

		$toFill = ResultLib::getPrecomputedEntries([CorporateTaxLib::PAID => 5000], []) + ResultLib::getEntries([CorporateTaxLib::CREDITS], []);

		return new CorporateTaxUi()->get($this->eStructure, $eFinancialYear, $corporateTax, $toFill, TRUE, 10000, FALSE);

	}

	/** L'impôt tel que l'écran le relit dans la photo d'une liasse déposée. */
	private function readPhoto(array $corporateTax): array {

		return DepositLib::getFromPhoto(new Deposit([
			'form' => TaxReturnLib::FORM_2065_2033,
			'photo' => DepositLib::encodePhoto(['taxReturnData' => ['corporateTax' => $corporateTax, 'toFill' => []]], TaxReturnLib::FORM_2065_2033),
		]))['taxReturnData']['corporateTax'];

	}

	/**
	 * Ce que l'écran dit d'un acompte, de sa date à celle du suivant. Le solde, écrit plus haut, échoit le même jour que le
	 * premier après une clôture au 31 mai : la date se cherche après le titre des acomptes.
	 */
	private function getRow(string $screen, array $corporateTax, int $index): string {

		$dates = array_map(fn(array $instalment) => \util\DateUi::numeric($instalment['date'], \util\DateUi::DATE), $corporateTax['instalments']['list']);

		$title = s("Acomptes de l'exercice {year}", ['year' => new \financialYear\FinancialYear($corporateTax['next'])->getLabel()]);

		return strstr(strstr(strstr($screen, $title), $dates[$index]), $dates[$index + 1], TRUE);

	}

	private function getAmounts(array $corporateTax): array {
		return array_column($corporateTax['instalments']['list'], 'amount');
	}

	private function getFirst(array $corporateTax): array {
		return [$corporateTax['instalments']['list'][0]['date'], $corporateTax['instalments']['first'] !== NULL];
	}

	/**
	 * Une pièce sur l'exercice 2026 de F5, une ligne par [type, compte, montant]. Sans hash, la ligne n'appartient à
	 * aucune pièce.
	 */
	private function createPiece(array $lines, bool $hasHash = TRUE, bool $isOpening = FALSE): void {

		$hash = $hasHash ? \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE) : NULL;

		foreach($lines as [$type, $accountNumber, $amount]) {

			$eOperation = \journal\OperationLib::createFromValues([
				'financialYear' => $this->financialYearByYear('2026')['id'],
				'date' => $isOpening ? '2026-01-01' : '2026-06-15',
				'accountNumber' => $accountNumber,
				'accountLabel' => \account\AccountLabelLib::pad($accountNumber),
				'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD)['id'],
				'hash' => $hash,
				'description' => 'Acompte d\'impôt sur les sociétés',
				'type' => $type,
				'amount' => $amount,
			]);

			// L'à-nouveau naît de la clôture de l'exercice précédent, qu'aucun geste du produit ne rejoue sur une pièce
			// isolée : le décor le marque par le modèle
			if($isOpening) {
				\journal\Operation::model()->update($eOperation, ['isOpening' => TRUE]);
			}

		}

	}

}
?>
