<?php
namespace financialYear;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le régime du bénéfice agricole que le formulaire de création propose à l'exercice qui suit le dernier
 * (`FinancialYearLib::proposeTaxSystem()`), d'après la moyenne des encaissements des trois années civiles qui
 * précèdent la sienne (CGI, art. 69 I).
 *
 * Le décor est celui des cartes du micro (`journal\MicroBookFixtureTest`) : F1, avec ses exercices civils de 2024 à
 * 2027, devient dans la transaction de chaque méthode une entreprise individuelle tenue en trésorerie, 2025 et 2026
 * clos, 2027 ouvert et dernier. L'exercice proposé est donc 2028, qui juge les revenus 2028 sur 2025 à 2027, sous la
 * limite de 129 200 € (`ThresholdLib::MICRO_BA_THRESHOLDS`, BOI-BAREME-000044 § 40). Les montants attendus sont
 * calculés à la main.
 *
 * Les cas qui parcourent les régimes passent par `eachRegime()` : en comptabilité, assujettie ou non, la proposition
 * suit la moyenne ; au livre des recettes, rien n'est proposé, la sortie vers le réel attendant le bilan d'entrée.
 *
 * Lancement : dev/test package=financialYear file=TaxSystemProposal
 */
class TaxSystemProposalTest extends \journal\MicroBookFixtureTest {

	use \structure\PageReplayFixture;

	const DESCRIPTION = 'Recette du décor de la proposition du régime fiscal';

	const CLASS_AGRICULTURAL = '70111';
	const CLASS_ANCILLARY = '70791';

	/** La fin de chaque phrase qui demande une saisie ou des paiements */
	private const PROMISE = ' pour connaître le régime suggéré pour 2028.';

	public function setUp(): void {

		parent::setUp();

		// 2027 n'est pas fini : la moyenne se lit « à ce jour »
		$this->setClock('2027-11-15 10:00:00');

	}

	/** 3 × 140 000 / 3 = 140 000 > 129 200 : le micro-BA passe au réel simplifié, et l'impôt sur le revenu se propose. */
	public function testMicroAboveTheThresholdGoesReal(): void {

		$this->eachProposalRegime(function(string $accountingMode, string $label) {

			$this->prepare($accountingMode, FinancialYear::MICRO_BA);
			$this->createReceipts([2025 => 140000.0, 2026 => 140000.0, 2027 => 140000.0]);

			$eFinancialYear = $this->propose();

			if($accountingMode === FinancialYear::CASH_RECEIPTS) {
				$this->assertEquals(FinancialYear::MICRO_BA, $eFinancialYear['taxSystem'], $label.' : après un livre des recettes, le régime est recopié');
				$this->assertEquals(NULL, $eFinancialYear['taxSystemProposal'], $label.' : sans proposition');
				return;
			}

			$this->assertEquals(FinancialYear::BA_REEL_SIMPLIFIE, $eFinancialYear['taxSystemProposal']['taxSystem'], $label.' : le réel simplifié est proposé');
			$this->assertEquals(NULL, $eFinancialYear['taxSystem'], $label.' : sans être coché, le choix reste à faire (décidé le 2026-11-08)');
			$this->assertEquals(NULL, $eFinancialYear['incomeTax'], $label.' : ni l\'impôt, qui suit le régime');
			$this->assertEquals(FALSE, $eFinancialYear['isIncomeTaxProposed'], $label.' : proposeIncomeTax() ne propose rien sans régime');
			$this->assertEquals(140000.0, $eFinancialYear['taxSystemProposal']['threshold']['lines'][0]['amount'], $label.' : la moyenne de 2025 à 2027');
			$this->assertEquals(129200, $eFinancialYear['taxSystemProposal']['threshold']['lines'][0]['limit'], $label.' : la limite des revenus 2028');
			$this->assertEquals([2025, 2026, 2027], $eFinancialYear['taxSystemProposal']['threshold']['years'], $label.' : les trois années lues');
			$this->assertEquals(TRUE, $eFinancialYear['taxSystemProposal']['isProvisional'], $label.' : 2027 n\'est pas fini au 15/11/2027');

		});

	}

	/** La moyenne égale au seuil ne le dépasse pas (« excède », art. 69 I) : le micro-BA reste. */
	public function testMicroAtTheThresholdStays(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::MICRO_BA);
		$this->createReceipts([2025 => 129200.0, 2026 => 129200.0, 2027 => 129200.0]);

		$eFinancialYear = $this->propose();

		$this->assertEquals(FinancialYear::MICRO_BA, $eFinancialYear['taxSystem'], 'le micro-BA reste');
		$this->assertEquals(NULL, $eFinancialYear['taxSystemProposal'], 'rien ne change, rien ne se dit');

	}

	/** 3 × 100 000 / 3 = 100 000 ≤ 129 200 : une entreprise individuelle au réel revient au micro-BA, sans choix d'impôt. */
	public function testRealBelowTheThresholdReturnsToMicro(): void {

		$this->eachProposalRegime(function(string $accountingMode, string $label) {

			$this->prepare($accountingMode, FinancialYear::BA_REEL_SIMPLIFIE);
			$this->createReceipts([2025 => 100000.0, 2026 => 100000.0, 2027 => 100000.0]);

			$eFinancialYear = $this->propose();

			if($accountingMode === FinancialYear::CASH_RECEIPTS) {
				$this->assertEquals(NULL, $eFinancialYear['taxSystemProposal'], $label.' : après un livre des recettes, rien n\'est proposé');
				return;
			}

			$this->assertEquals(FinancialYear::MICRO_BA, $eFinancialYear['taxSystemProposal']['taxSystem'], $label.' : le micro-BA est proposé');
			$this->assertEquals(NULL, $eFinancialYear['taxSystem'], $label.' : sans être coché');
			$this->assertEquals(NULL, $eFinancialYear['incomeTax'], $label.' : le micro ne porte pas de choix d\'impôt (incomeTax.micro)');
			$this->assertEquals(100000.0, $eFinancialYear['taxSystemProposal']['threshold']['lines'][0]['amount'], $label.' : la moyenne');

		});

	}

	/** Une SCEA créée depuis 1997 relève du réel (CGI, art. 69 D) : son régime est recopié. */
	public function testACompanyStaysReal(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE, legalCategory: 6597);
		$this->createReceipts([2025 => 100000.0, 2026 => 100000.0, 2027 => 100000.0]);

		$eFinancialYear = $this->propose();

		$this->assertEquals(FinancialYear::BA_REEL_SIMPLIFIE, $eFinancialYear['taxSystem'], 'le réel simplifié est recopié');
		$this->assertEquals(NULL, $eFinancialYear['taxSystemProposal'], 'sans proposition');

	}

	/** Une année qui manque n'y change rien : la SCEA au réel n'a rien à se voir proposer. */
	public function testACompanyWithAMissingYearStaysReal(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE, legalCategory: 6597);
		$this->createReceipts([2025 => 10000.0, 2026 => 10000.0, 2027 => 10000.0]);

		$this->updateFinancialYear($this->financialYearByYear('2025'), ['accountingType' => FinancialYear::ACCRUAL]);

		$eFinancialYear = $this->propose();

		$this->assertEquals(FinancialYear::BA_REEL_SIMPLIFIE, $eFinancialYear['taxSystem'], 'le réel simplifié est recopié');
		$this->assertEquals(NULL, $eFinancialYear['taxSystemProposal'], 'sans proposition');

	}

	/** Au-dessus du seuil, une société au micro-BA passe au réel comme un entrepreneur individuel (art. 69 I). */
	public function testACompanyAboveTheThresholdGoesReal(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::MICRO_BA, legalCategory: 6598);
		$this->createReceipts([2025 => 140000.0, 2026 => 140000.0, 2027 => 140000.0]);

		$eFinancialYear = $this->propose();

		$this->assertEquals(FinancialYear::BA_REEL_SIMPLIFIE, $eFinancialYear['taxSystemProposal']['taxSystem'], 'le réel simplifié est proposé');

	}

	/** Le réel normal sous le seuil revient lui aussi au micro-BA. */
	public function testRealNormalBelowTheThresholdReturnsToMicro(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_NORMAL);
		$this->createReceipts([2025 => 100000.0, 2026 => 100000.0, 2027 => 100000.0]);

		$this->assertEquals(FinancialYear::MICRO_BA, $this->propose()['taxSystemProposal']['taxSystem'], 'le micro-BA est proposé');

	}

	/**
	 * Un GAEC de deux associés : la limite est celle d'un exploitant multipliée par deux, 2 × 129 200 = 258 400
	 * (art. 71, 1°). 250 000 de moyenne reste dessous, 260 000 la dépasse.
	 */
	public function testAGaecMultipliesTheLimit(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE, legalCategory: \structure\StructureSetting::CATEGORIE_GAEC, associates: 2);
		$this->createReceipts([2025 => 250000.0, 2026 => 250000.0, 2027 => 250000.0]);

		$eFinancialYear = $this->propose();

		$this->assertEquals(FinancialYear::MICRO_BA, $eFinancialYear['taxSystemProposal']['taxSystem'], 'sous 258 400, le GAEC revient au micro-BA');
		$this->assertEquals(258400, $eFinancialYear['taxSystemProposal']['threshold']['lines'][0]['limit'], 'la limite de deux associés');

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::MICRO_BA, legalCategory: \structure\StructureSetting::CATEGORIE_GAEC, associates: 2);
		$this->createReceipts([2025 => 260000.0, 2026 => 260000.0, 2027 => 260000.0]);

		$this->assertEquals(FinancialYear::BA_REEL_SIMPLIFIE, $this->propose()['taxSystemProposal']['taxSystem'], '780 000 / 3 = 260 000 > 258 400 : le réel simplifié');

	}

	/**
	 * Une EARL dont l'associé unique est une personne physique qui la dirige peut relever du micro-BA (CGI, art. 69 D,
	 * second alinéa). Le produit ne connaît que le nombre d'associés exploitants : la proposition est faite à une EARL
	 * qui en déclare un, à 100 000 de moyenne sous 129 200 (décidé le 2026-11-13).
	 */
	public function testAnEarlWithASingleAssociateReturnsToMicro(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE, legalCategory: \structure\StructureSetting::CATEGORIE_EARL, associates: 1);
		$this->createReceipts([2025 => 100000.0, 2026 => 100000.0, 2027 => 100000.0]);

		$eFinancialYear = $this->propose();

		$this->assertEquals(FinancialYear::MICRO_BA, $eFinancialYear['taxSystemProposal']['taxSystem'], 'le micro-BA est proposé à l\'EARL d\'un associé');
		$this->assertEquals(NULL, $eFinancialYear['taxSystem'], 'sans être coché, le choix reste à faire');
		$this->assertEquals(129200, $eFinancialYear['taxSystemProposal']['threshold']['lines'][0]['limit'], 'la limite d\'un exploitant, que 71 ne multiplie que pour un GAEC');

	}

	/**
	 * Une EARL de deux associés exploitants n'a pas d'associé unique : 69 D, premier alinéa, la soumet au réel, et son
	 * régime est recopié. Sans nombre déclaré, rien ne dit qu'elle a un associé unique, et rien n'est proposé non plus.
	 */
	public function testAnEarlWithoutASingleAssociateStaysReal(): void {

		foreach([
			[2, 'deux associés'],
			[NULL, 'sans nombre d\'associés'],
		] as [$associates, $label]) {

			$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE, legalCategory: \structure\StructureSetting::CATEGORIE_EARL, associates: $associates);
			$this->createReceipts([2025 => 100000.0, 2026 => 100000.0, 2027 => 100000.0]);

			$eFinancialYear = $this->propose();

			$this->assertEquals(FinancialYear::BA_REEL_SIMPLIFIE, $eFinancialYear['taxSystem'], 'EARL '.$label.' : le réel simplifié est recopié');
			$this->assertEquals(NULL, $eFinancialYear['taxSystemProposal'], 'EARL '.$label.' : sans proposition');

		}

	}

	/**
	 * 71 sort du premier alinéa de 69 D le GAEC dont tous les associés participent à son activité, critère que la forme
	 * totale ou partielle ne dit pas : le GAEC de deux associés revient au micro-BA sous 258 400 quelle que soit sa
	 * forme, déclarée ou non (décidé le 2026-11-13).
	 */
	public function testAGaecReturnsToMicroWhateverItsFormat(): void {

		foreach([
			[FinancialYear::TOTAL, 'total'],
			[FinancialYear::PARTIAL, 'partiel'],
			[NULL, 'sans forme'],
		] as [$gaecFormat, $label]) {

			$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE, legalCategory: \structure\StructureSetting::CATEGORIE_GAEC, associates: 2, gaecFormat: $gaecFormat);
			$this->createReceipts([2025 => 250000.0, 2026 => 250000.0, 2027 => 250000.0]);

			$eFinancialYear = $this->propose();

			$this->assertEquals(FinancialYear::MICRO_BA, $eFinancialYear['taxSystemProposal']['taxSystem'], 'GAEC '.$label.' : le micro-BA est proposé');
			$this->assertEquals(258400, $eFinancialYear['taxSystemProposal']['threshold']['lines'][0]['limit'], 'GAEC '.$label.' : la limite de deux associés (art. 71, 1°)');

		}

	}

	/**
	 * Avec une activité annexe, ses recettes rangées sortent de la moyenne (BOI-BA-CHAMP-10-40 § 200) : 100 000 de
	 * recettes agricoles et 50 000 de ventes commerciales chaque année font 100 000 de moyenne, sous le seuil.
	 */
	public function testAncillaryReceiptsLeaveTheAverage(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);
		$this->setAncillaryActivity(TRUE);

		// À rebours : un compte créé se recopie sur les exercices suivants qui ne l'ont pas encore
		foreach(['2027', '2026', '2025'] as $year) {
			$this->createAccount(self::CLASS_ANCILLARY, $this->financialYearByYear($year), Income::COMMERCIAL_SALES);
		}

		$this->createReceipts([2025 => 100000.0, 2026 => 100000.0, 2027 => 100000.0]);

		foreach([2025, 2026, 2027] as $year) {
			$this->createOperation($this->financialYearByYear((string)$year), self::CLASS_ANCILLARY, \journal\Operation::CREDIT, 50000.0, $year.'-06-01');
		}

		$eFinancialYear = $this->propose();

		$this->assertEquals(FinancialYear::MICRO_BA, $eFinancialYear['taxSystemProposal']['taxSystem'], 'le micro-BA est proposé');
		$this->assertEquals(100000.0, $eFinancialYear['taxSystemProposal']['threshold']['lines'][0]['amount'], 'les ventes commerciales sortent de la moyenne');

	}

	/** Avec une activité annexe et aucun compte rangé, les recettes ne se séparent pas : les trois années manquent. */
	public function testUnrangedAncillaryYearsAreMissing(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::MICRO_BA);
		$this->setAncillaryActivity(TRUE);
		$this->createReceipts([2025 => 140000.0, 2026 => 140000.0, 2027 => 140000.0]);

		$eFinancialYear = $this->propose();

		$this->assertEquals(FinancialYear::MICRO_BA, $eFinancialYear['taxSystem'], 'le micro-BA est recopié');
		$this->assertEquals(NULL, $eFinancialYear['taxSystemProposal'], 'les trois années manquent, rien n\'est proposé');

	}

	/** Une année que rien ne couvre : le régime est recopié, et la phrase nomme l'année qui manque. */
	public function testAMissingYearKeepsTheCopy(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::MICRO_BA);
		$this->createReceipts([2025 => 140000.0, 2026 => 140000.0, 2027 => 140000.0]);

		// À l'engagement, 2025 ne se lit plus en encaissements (R45)
		$this->updateFinancialYear($this->financialYearByYear('2025'), ['accountingType' => FinancialYear::ACCRUAL]);

		$eFinancialYear = $this->propose();

		$this->assertEquals(FinancialYear::MICRO_BA, $eFinancialYear['taxSystem'], 'le micro-BA est recopié');
		$this->assertEquals(NULL, $eFinancialYear['taxSystemProposal'], 'sans proposition ni phrase (décidé le 2026-11-08)');

	}

	/**
	 * Un réel dont 2027 est couvert par son exercice sans aucune recette écrite : l'année se dit manquante au lieu de
	 * compter pour zéro (décidé le 2026-11-07), sinon (20 000 + 20 000 + 0) / 3 proposerait le micro-BA sur une année
	 * pas encore saisie. Aucun régime n'est proposé, et le formulaire reçoit l'année à nommer.
	 */
	public function testACoveredYearWithoutReceiptsIsMissing(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);
		$this->createReceipts([2025 => 20000.0, 2026 => 20000.0]);

		$eFinancialYear = $this->propose();

		$this->assertEquals(FinancialYear::BA_REEL_SIMPLIFIE, $eFinancialYear['taxSystem'], 'le réel simplifié est recopié');
		$this->assertEquals([NULL, [2027]], [$eFinancialYear['taxSystemProposal']['taxSystem'], $eFinancialYear['taxSystemProposal']['yearsUnpaid']], 'l\'année vide est manquante : aucun régime n\'est proposé, et l\'année est nommée');

	}

	/** Saisie à zéro, l'année sans vente payée compte : (60 000 + 60 000 + 0) / 3 = 40 000, et le micro-BA est proposé. */
	public function testAnUnpaidYearEnteredAtZeroCounts(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);
		$this->createReceipts([2025 => 60000.0, 2026 => 60000.0]);
		$this->createSale('2027', '2027-06-15', 1000.0, $this->createThirdParty());

		$this->assertEquals([NULL, [2027]], [$this->propose()['taxSystemProposal']['taxSystem'], $this->propose()['taxSystemProposal']['yearsUnpaid']], 'la vente que le client doit encore n\'est pas une vente payée');

		$this->enter(2027, 0.0);

		$proposal = $this->propose()['taxSystemProposal'];

		$this->assertEquals([FinancialYear::MICRO_BA, []], [$proposal['taxSystem'], $proposal['yearsUnpaid']], 'le micro-BA est proposé');
		$this->assertEquals(40000.0, $proposal['threshold']['lines'][0]['amount'], '120 000 sur trois ans');

	}

	/**
	 * 128 000, 129 000 et 130 000 encaissés, et 6 000 de 2027 qu'un client doit encore : 387 000 / 3 = 129 000, sous
	 * 129 200. Comptée à sa date, la vente porterait la moyenne à 131 000 et ferait proposer le réel.
	 */
	public function testAnUnpaidSaleDoesNotChangeTheRegime(): void {

		$this->eachProposalRegime(function(string $accountingMode, string $label) {

			foreach([FinancialYear::MICRO_BA, FinancialYear::BA_REEL_SIMPLIFIE] as $taxSystem) {

				$this->prepare($accountingMode, $taxSystem);
				$this->createReceipts([2025 => 128000.0, 2026 => 129000.0, 2027 => 130000.0]);
				$this->createSale('2027', '2027-06-15', 6000.0, $this->createThirdParty());

				$eFinancialYear = $this->propose();

				if($taxSystem === FinancialYear::MICRO_BA or $accountingMode === FinancialYear::CASH_RECEIPTS) {
					$this->assertEquals([$taxSystem, NULL], [$eFinancialYear['taxSystem'], $eFinancialYear['taxSystemProposal']], $label.', '.$taxSystem.' : le régime est recopié');
				} else {
					$this->assertEquals([FinancialYear::MICRO_BA, 129000.0], [$eFinancialYear['taxSystemProposal']['taxSystem'], $eFinancialYear['taxSystemProposal']['threshold']['lines'][0]['amount']], $label.' : le retour au micro-BA est proposé');
				}

			}

		});

	}

	/**
	 * Une vente de 2024 payée en 2025 entre dans la moyenne : 128 000 + 3 000, 129 000 et 129 600 font 389 600 / 3
	 * = 129 866,67, au-dessus de 129 200. Laissée à 2024, elle donnerait 128 866,67.
	 */
	public function testASalePaidTheYearAfterRaisesTheAverage(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::MICRO_BA);
		$this->createReceipts([2025 => 128000.0, 2026 => 129000.0, 2027 => 129600.0]);

		$eThirdParty = $this->createThirdParty();

		$this->createSale('2024', '2024-12-15', 3000.0, $eThirdParty);

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_CASHFLOW);
		$this->createOperation($this->financialYearByYear('2025'), '512', \journal\Operation::DEBIT, 3000.0, '2025-01-10', eThirdParty: $eThirdParty, hash: $hash);
		$this->createOperation($this->financialYearByYear('2025'), '411', \journal\Operation::CREDIT, 3000.0, '2025-01-10', eThirdParty: $eThirdParty, hash: $hash);

		$proposal = $this->propose()['taxSystemProposal'];

		$this->assertEquals([FinancialYear::BA_REEL_SIMPLIFIE, 129866.67], [$proposal['taxSystem'], $proposal['threshold']['lines'][0]['amount']], 'le réel simplifié est proposé');

	}

	/**
	 * Ce que le formulaire dit aux impôts dépend du régime de l'exercice d'avant : au réel simplifié, la renonciation a sa
	 * date, le deuxième jour ouvré après le 1er mai 2028, un lundi, soit le 3 (BOI-BA-REG-30 § 310).
	 */
	public function testTheReturnToMicroCarriesTheRegimeBefore(): void {

		foreach([
			[FinancialYear::BA_REEL_SIMPLIFIE, '3 mai 2028'],
			[FinancialYear::BA_REEL_NORMAL, NULL],
		] as [$taxSystem, $date]) {

			$this->prepare(FinancialYear::ACCOUNTING, $taxSystem);
			$this->createReceipts([2025 => 100000.0, 2026 => 100000.0, 2027 => 100000.0]);

			$eFinancialYear = $this->propose();

			$this->assertEquals([$taxSystem, '2028-05-03'], [$eFinancialYear['taxSystemProposal']['taxSystemPrevious'], $eFinancialYear['taxSystemProposal']['withdrawalDate']], $taxSystem.' : le régime d\'avant et la date');

			$h = $this->getForm($eFinancialYear);

			$this->assertEquals(3, substr_count($h, 'financial-year-tax-system-reason'), $taxSystem.' : une phrase par régime agricole');
			$this->assertEquals($date !== NULL, str_contains($h, '3 mai 2028'), $taxSystem.' : la date ne vaut que pour le réel simplifié');

		}

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::MICRO_BA);
		$this->createReceipts([2025 => 140000.0, 2026 => 140000.0, 2027 => 140000.0]);

		$this->assertEquals(0, substr_count($this->getForm($this->propose()), 'financial-year-tax-system-reason'), 'le passage au réel ne porte aucune de ces phrases');

	}

	/** Renoncer au réel se fait avant le 3 mai 2028 : la date se dit jusqu'à la veille, et ce jour-là il faut le demander aux impôts. */
	public function testThePassedWithdrawalDateIsNotTold(): void {

		foreach([
			['2028-05-02 10:00:00', '2028-05-03', TRUE],
			['2028-05-03 10:00:00', NULL, FALSE],
		] as [$clock, $withdrawalDate, $isTold]) {

			$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);
			$this->createReceipts([2025 => 100000.0, 2026 => 100000.0, 2027 => 100000.0]);
			$this->setClock($clock);

			$eFinancialYear = $this->propose();

			$this->assertEquals([FinancialYear::MICRO_BA, $withdrawalDate], [$eFinancialYear['taxSystemProposal']['taxSystem'], $eFinancialYear['taxSystemProposal']['withdrawalDate']], $clock.' : le micro-BA est proposé');

			$h = $this->getForm($eFinancialYear);

			$this->assertEquals([$isTold, $isTold === FALSE], [str_contains($h, '3 mai 2028'), str_contains($h, 'demandez-leur si vous pouvez y renoncer pour 2028')], $clock.' : la date, ou la demande à faire');

		}

	}

	/** Le formulaire ouvre la saisie d'une année finie, et seulement si elle suffit à calculer la moyenne. */
	public function testTheFormOffersTheEntryThatGivesTheRegime(): void {

		$isOffered = fn(int $year) => str_contains($this->getForm($this->propose()), '"'.IncomeUi::url($year, isFromCreation: TRUE).'"');

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);
		$this->createReceipts([2025 => 60000.0, 2027 => 60000.0]);

		$this->assertTrue($isOffered(2026), '2026 manque seule, et peut se saisir');

		$this->updateFinancialYear($this->financialYearByYear('2025'), ['accountingType' => FinancialYear::ACCRUAL]);

		$this->assertFalse($isOffered(2026), '2025 manque aussi, à l\'engagement : saisir 2026 ne suffit pas');

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);
		$this->createReceipts([2027 => 60000.0]);

		$this->assertEquals([2025, 2026], $this->propose()['taxSystemProposal']['yearsUnpaid'], 'deux années sans vente payée');
		$this->assertEquals([TRUE, TRUE, FALSE], [$isOffered(2025), $isOffered(2026), $isOffered(2027)], 'chacune des deux s\'ouvre à la saisie');

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);
		$this->createReceipts([2025 => 60000.0, 2026 => 60000.0]);

		$this->assertFalse($isOffered(2027), 'l\'année en cours ne se saisit pas');

		$this->setClock('2028-01-02 10:00:00');

		$this->assertTrue($isOffered(2027), 'finie, elle peut se saisir');

	}

	/** Le formulaire dit « agricole » quand l'année a des ventes payées hors du seuil, qu'elle soit finie ou en cours. */
	public function testTheFormNamesTheAgriculturalSales(): void {

		foreach([2026 => 2027, 2027 => 2026] as $yearUnpaid => $yearPaid) {

			$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);
			$this->createReceipts([2025 => 60000.0, $yearPaid => 60000.0]);
			$this->createSale((string)$yearUnpaid, $yearUnpaid.'-06-15', 1200.0, $this->createThirdParty());

			$hasPhrase = fn(string $phrase) => str_contains($this->getForm($this->propose()), $phrase);
			$none = 'Aucune vente payée en '.$yearUnpaid;
			$noneAgricultural = 'Aucune vente agricole de '.$yearUnpaid.' n\'est enregistrée comme payée.';

			$this->assertEquals([TRUE, FALSE], [$hasPhrase($none), $hasPhrase($noneAgricultural)], $yearUnpaid.' : aucune vente n\'est payée');

			$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

			$this->createOperation($this->financialYearByYear((string)$yearUnpaid), '512', \journal\Operation::DEBIT, 20000.0, $yearUnpaid.'-06-20', hash: $hash);
			$this->createOperation($this->financialYearByYear((string)$yearUnpaid), '707', \journal\Operation::CREDIT, 20000.0, $yearUnpaid.'-06-20', hash: $hash);

			$this->assertEquals([FALSE, TRUE], [$hasPhrase($none), $hasPhrase($noneAgricultural)], $yearUnpaid.' : des ventes du 707 sont payées');

		}

	}

	/**
	 * L'année en cours sans vente payée demande ses paiements : à la suite de son constat quand elle manque seule, dans un bloc à part,
	 * une seule fois et avec la saisie des années finies, quand il en manque aussi. Quand une année manque pour une autre raison, à
	 * l'engagement ou sans exercice, rien n'est promis.
	 */
	public function testTheYearInProgressAsksForItsPayments(): void {

		$getLink = fn(int $year, string $text) => '<a href="'.IncomeUi::url($year, isFromCreation: TRUE).'">'.$text.'</a>';

		$none = 'Aucune vente payée en 2027 n\'est encore enregistrée.';
		$noneAgricultural = 'Aucune vente agricole de 2027 n\'est enregistrée comme payée.';
		$payments = 'Enregistrez les paiements reçus en 2027';
		$one = $getLink(2026, 'Saisissez vos recettes de 2026').' et enregistrez les paiements reçus en 2027';
		$several = 'Saisissez vos recettes de chaque année, '.$getLink(2025, '2025').' et '.$getLink(2026, '2026').', et enregistrez les paiements reçus en 2027';
		$finished = 'Saisissez vos recettes de chaque année, '.$getLink(2025, '2025').' et '.$getLink(2026, '2026').',';
		$accrual = ['accountingType' => FinancialYear::ACCRUAL];
		$outside = ['startDate' => '1995-01-01', 'endDate' => '1995-12-31'];

		foreach([
			// Le cas, les recettes payées, ce qui change à l'exercice 2025, si 2027 a des ventes du 707 payées, les constats, ce qui est demandé, et si c'est dans un bloc à part
			['2027 seule', [2025 => 60000.0, 2026 => 60000.0], [], FALSE, [$none], $payments, FALSE],
			['2027 seule, avec le 707 payé', [2025 => 60000.0, 2026 => 60000.0], [], TRUE, [$noneAgricultural], $payments, FALSE],
			['2026 et 2027', [2025 => 60000.0], [], FALSE, ['Aucune vente payée en 2026 n\'est enregistrée.', $none], $one, TRUE],
			['2026 et 2027, avec le 707 payé en 2027', [2025 => 60000.0], [], TRUE, ['Aucune vente payée en 2026 n\'est enregistrée.', $noneAgricultural], $one, TRUE],
			['les trois années', [], [], FALSE, ['Aucune vente payée en 2025 et en 2026 n\'est enregistrée.', $none], $several, TRUE],
			['2025 et 2026, finies', [2027 => 60000.0], [], FALSE, ['Aucune vente payée en 2025 et en 2026 n\'est enregistrée.'], $finished, FALSE],
			['2027, et 2025 à l\'engagement', [2025 => 60000.0, 2026 => 60000.0], $accrual, FALSE, [$none], NULL, FALSE],
			['2027 avec le 707 payé, et 2025 à l\'engagement', [2025 => 60000.0, 2026 => 60000.0], $accrual, TRUE, [$noneAgricultural], NULL, FALSE],
			['2026 et 2027, et 2025 sans exercice', [], $outside, FALSE, ['Aucune vente payée en 2026 n\'est enregistrée.', $none], NULL, FALSE],
		] as [$label, $receipts, $changes, $hasOtherSales, $phrases, $asked, $isApart]) {

			$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);
			$this->createReceipts($receipts);

			$eFinancialYearFirst = $this->financialYearByYear('2025');

			if($changes !== []) {
				$this->updateFinancialYear($eFinancialYearFirst, $changes);
			}

			if($hasOtherSales) {

				$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

				$this->createSale('2027', '2027-06-15', 1200.0, $this->createThirdParty());
				$this->createOperation($this->financialYearByYear('2027'), '512', \journal\Operation::DEBIT, 20000.0, '2027-06-20', hash: $hash);
				$this->createOperation($this->financialYearByYear('2027'), '707', \journal\Operation::CREDIT, 20000.0, '2027-06-20', hash: $hash);

			}

			$form = $this->getForm($this->propose());

			foreach($phrases as $phrase) {
				$this->assertEquals(1, substr_count($form, $phrase), $label.' : '.$phrase);
			}

			$this->assertEquals(($asked === NULL) ? 0 : 1, substr_count($form, self::PROMISE), $label.' : le régime est promis une fois, ou pas du tout');

			if($asked !== NULL) {

				$asked .= self::PROMISE;

				$this->assertTrue(
					str_contains($form, $isApart ? \util\FormUi::info(last($phrases)).\util\FormUi::info($asked) : \util\FormUi::info(last($phrases).' '.$asked)),
					$label.' : '.($isApart ? 'dans un bloc à part, après le dernier constat' : 'à la suite du constat')
				);

			}

			// `prepare()` ne remet pas les dates de l'exercice
			$this->updateFinancialYear($eFinancialYearFirst, ['startDate' => '2025-01-01', 'endDate' => '2025-12-31']);

		}

	}

	/**
	 * Ce que la phrase demande donne le régime, par la route de la saisie et le chemin de l'écriture. 2026 clos et 2027 ouvert n'ont aucune
	 * vente payée, 2025 clos non plus dans le second cas : la structure saisit ses recettes de chaque année finie, le formulaire ne
	 * demande plus que 2027, elle y enregistre un paiement, et le micro-BA est proposé, (60 000 + 50 000 + 10 000) / 3 = 40 000.
	 */
	public function testWhatIsAskedGivesTheRegime(): void {

		$getLink = fn(int $year, string $text) => '<a href="'.IncomeUi::url($year, isFromCreation: TRUE).'">'.$text.'</a>';

		foreach([
			// Les recettes payées, les montants saisis de chaque année finie, hors taxes puis taxe comprise, et ce que le formulaire demande
			'une année finie' => [[2025 => 60000.0], [2026 => [50000.0, 52750.0]], $getLink(2026, 'Saisissez vos recettes de 2026')],
			'deux années finies' => [[], [2025 => [60000.0, 63300.0], 2026 => [50000.0, 52750.0]], 'Saisissez vos recettes de chaque année, '.$getLink(2025, '2025').' et '.$getLink(2026, '2026').','],
		] as $label => [$receipts, $entered, $asked]) {

			Income::model()->whereYear('IN', [2025, 2026])->delete();

			$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);
			$this->createReceipts($receipts);

			$eFinancialYear = $this->propose();
			$form = $this->getForm($eFinancialYear);

			$this->assertEquals([NULL, [...array_keys($entered), 2027]], [$eFinancialYear['taxSystemProposal']['taxSystem'], $eFinancialYear['taxSystemProposal']['yearsUnpaid']], $label.' : aucun régime proposé, ces années n\'ont aucune vente payée');
			$this->assertTrue(str_contains($form, $asked.' et enregistrez les paiements reçus en 2027'.self::PROMISE), $label.' : le formulaire demande la saisie et les paiements');

			foreach($entered as $year => [$amountExcludingVat, $amountIncludingVat]) {

				$thrown = $this->replayPage('financialYear/income', 'doUpdate', 'POST', \user\User::model()
					->select(\user\User::getSelection())
					->whereEmail(\structure\FixtureLib::AUTHOR)
					->get(), [
						'structure' => (string)static::STRUCTURE,
						'year' => (string)$year,
						'from' => 'creation',
						'amountExcludingVat' => [Income::AGRICULTURAL => (string)$amountExcludingVat],
						'amountIncludingVat' => [Income::AGRICULTURAL => (string)$amountIncludingVat],
					], rethrow: TRUE);

				$this->assertEquals([\ViewAction::class, $amountExcludingVat], [$thrown::class, IncomeLib::getByYear($year)[Income::AGRICULTURAL]['amountExcludingVat'] ?? NULL], $label.' : les recettes de '.$year.' sont enregistrées');

			}

			$eFinancialYear = $this->propose();
			$form = $this->getForm($eFinancialYear);

			$this->assertEquals([NULL, [2027]], [$eFinancialYear['taxSystemProposal']['taxSystem'], $eFinancialYear['taxSystemProposal']['yearsUnpaid']], $label.' : il ne manque plus que 2027');
			$this->assertTrue(str_contains($form, 'Aucune vente payée en 2027 n\'est encore enregistrée. Enregistrez les paiements reçus en 2027'.self::PROMISE), $label.' : le formulaire ne demande plus que les paiements de 2027');
			$this->assertFalse(str_contains($form, 'Saisissez vos recettes'), $label.' : ni aucune saisie');

			$fw = new \FailWatch();

			$cOperation = \journal\OperationLib::prepareOperations(\structure\Structure::getConnected(), [
				'financialYear' => $this->financialYearByYear('2027')['id'],
				'journalCode' => NULL,
				'date' => ['2027-11-10', '2027-11-10'],
				'accountNumber' => ['512', '7011'],
				'accountLabel' => [\account\AccountLabelLib::pad('512'), \account\AccountLabelLib::pad('7011')],
				'description' => [self::DESCRIPTION, self::DESCRIPTION],
				'type' => [\journal\Operation::DEBIT, \journal\Operation::CREDIT],
				'amount' => [10000.0, 10000.0],
				'vatRate' => [0.0, 0.0],
				'vatValue' => [0.0, 0.0],
				// Une vente sans taux se saisit avec une règle sans TVA : « Avec TVA » est refusé (`Operation::vatRate.missing`)
				'vatRule' => ['', \journal\Operation::VAT_0],
			], manualFrom: \journal\CashReceiptsBookLib::FROM_JOURNAL);

			$this->assertEquals([[], 2], [array_column($fw->get(), 1), $cOperation->count()], $label.' : le paiement de 2027 est enregistré');

			$eFinancialYear = $this->propose();
			$form = $this->getForm($eFinancialYear);

			$this->assertEquals([FinancialYear::MICRO_BA, 40000.0], [$eFinancialYear['taxSystemProposal']['taxSystem'], $eFinancialYear['taxSystemProposal']['threshold']['lines'][0]['amount'] ?? NULL], $label.' : le micro-BA est proposé, à 40 000 de moyenne');
			$this->assertFalse(str_contains($form, self::PROMISE), $label.' : plus rien n\'est demandé');

		}

	}

	/** Le nombre d'associés d'un GAEC n'est pas renseigné : sa limite reste inconnue, et ni la saisie ni les paiements ne donneraient le régime. */
	public function testAGaecWithoutItsAssociatesIsPromisedNothing(): void {

		foreach([2 => 1, 0 => 0] as $associates => $count) {

			foreach([
				'2026 seule, finie' => [2025 => 60000.0, 2027 => 60000.0],
				'2027 seule, en cours' => [2025 => 60000.0, 2026 => 60000.0],
				'2026 et 2027' => [2025 => 60000.0],
			] as $label => $receipts) {

				$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE, legalCategory: \structure\StructureSetting::CATEGORIE_GAEC, associates: ($associates === 0) ? NULL : $associates);
				$this->createReceipts($receipts);

				$this->assertPromised($count, $label.', '.(($associates === 0) ? 'associés non renseignés' : $associates.' associés'));

			}

		}

	}

	/**
	 * 2029 n'a pas encore de limite connue : ni la saisie ni les paiements ne donneraient le régime. L'exercice 2025 passe en 2028, comme
	 * dans `testAYearOutsideTheScale()`.
	 */
	public function testAYearOutsideTheScaleIsPromisedNothing(): void {

		$this->setClock('2028-11-15 10:00:00');

		foreach([
			'2027 seule, finie' => [2026, 2028],
			'2028 seule, en cours' => [2026, 2027],
			'2027 et 2028' => [2026],
		] as $label => $yearsPaid) {

			$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);

			$eFinancialYear2028 = $this->financialYearByYear('2025');
			$this->updateFinancialYear($eFinancialYear2028, ['startDate' => '2028-01-01', 'endDate' => '2028-12-31']);

			foreach($yearsPaid as $year) {
				$this->createOperation(($year === 2028) ? $eFinancialYear2028 : $this->financialYearByYear((string)$year), self::CLASS_AGRICULTURAL, \journal\Operation::CREDIT, 60000.0, $year.'-06-01');
			}

			$this->assertPromised(0, $label);

			$this->updateFinancialYear($eFinancialYear2028, ['startDate' => '2025-01-01', 'endDate' => '2025-12-31']);

		}

	}

	/**
	 * Au 1er juillet 2026, un exercice ouvert de deux ans couvre 2026 et 2027 : les paiements de 2027 ne sont pas encore reçus, le
	 * formulaire ne les demande pas, ni ceux de 2026, qui ne suffiraient pas.
	 */
	public function testAYearToComeIsNotAsked(): void {

		$this->setClock('2026-07-01 10:00:00');

		foreach([
			'2027 seule' => [2025 => 60000.0, 2026 => 60000.0],
			'2026 et 2027' => [2025 => 60000.0],
			'les trois années' => [],
		] as $label => $receipts) {

			$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);

			// L'exercice 2027 sort des années lues, et celui de 2026 prend sa place
			$eFinancialYear2026 = $this->financialYearByYear('2026');
			$eFinancialYear2027 = $this->financialYearByYear('2027');

			$this->updateFinancialYear($eFinancialYear2027, ['startDate' => '1995-01-01', 'endDate' => '1995-12-31', 'status' => FinancialYear::CLOSE, 'closeDate' => '1995-12-31']);
			$this->updateFinancialYear($eFinancialYear2026, ['endDate' => '2027-12-31', 'status' => FinancialYear::OPEN, 'closeDate' => NULL]);

			$this->createReceipts($receipts);

			$this->assertPromised(0, $label);

			// `prepare()` ne remet pas les dates des exercices
			$this->updateFinancialYear($eFinancialYear2026, ['endDate' => '2026-12-31']);
			$this->updateFinancialYear($eFinancialYear2027, ['startDate' => '2027-01-01', 'endDate' => '2027-12-31']);

		}

	}

	/** Des années sans vente payée ont leur constat, et la phrase qui promet le régime se montre `$count` fois. */
	private function assertPromised(int $count, string $label): void {

		$eFinancialYear = $this->propose();
		$form = $this->getForm($eFinancialYear);

		$this->assertTrue(str_contains($form, 'Aucune vente payée en '), $label.' : le constat se montre');
		$this->assertEquals([$count, $count], [substr_count($form, 'pour connaître le régime suggéré'), (int)(str_contains($form, 'Saisissez vos recettes') or str_contains($form, 'nregistrez les paiements'))], $label.' : le régime est promis, ou rien n\'est demandé');

	}

	/**
	 * L'activité commence en 2025, première année tenue ici, avec les seules ventes du 707 payées : le formulaire la demande.
	 * Saisie à zéro, il propose le micro-BA et ne la demande plus.
	 */
	public function testAFirstYearEnteredAtZeroIsNotAskedAgain(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);
		$this->updateFinancialYear($this->financialYearByYear('2024'), ['startDate' => '1995-01-01', 'endDate' => '1995-12-31']);
		$this->eStructure['startedAt'] = 2025;

		$this->createReceipts([2026 => 60000.0, 2027 => 60000.0]);
		$this->createOperation($this->financialYearByYear('2025'), '707', \journal\Operation::CREDIT, 20000.0, '2025-06-20');

		$eFinancialYear = $this->propose();

		$this->assertEquals([NULL, [2025]], [$eFinancialYear['taxSystemProposal']['taxSystem'], $eFinancialYear['taxSystemProposal']['yearsUnpaid']], '2025 manque');
		$this->assertTrue(str_contains($this->getForm($eFinancialYear), 'Aucune vente agricole de 2025 n\'est enregistrée comme payée.'), 'le formulaire la demande');

		$this->enter(2025, 0.0);

		$eFinancialYear = $this->propose();

		$this->assertEquals([FinancialYear::MICRO_BA, 40000.0], [$eFinancialYear['taxSystemProposal']['taxSystem'], $eFinancialYear['taxSystemProposal']['threshold']['lines'][0]['amount']], '120 000 sur trois ans');
		$this->assertFalse(str_contains($this->getForm($eFinancialYear), 'Aucune vente'), 'il ne la demande plus');
		$this->assertFalse(str_contains($this->getForm($eFinancialYear), 'sont estimées'), 'aucune année n\'est estimée');

	}

	/**
	 * La proposition de régime reçoit la part des recettes qui vient d'une créance reprise à la première ouverture, et l'aide qui y
	 * manque. Le formulaire dit l'année estimée, une fois, qu'il propose un régime ou qu'il demande une autre année.
	 */
	public function testTheProposalKnowsTheCarriedPart(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);
		$this->updateFinancialYear($this->financialYearByYear('2024'), ['startDate' => '1995-01-01', 'endDate' => '1995-12-31']);
		$this->eStructure['startedAt'] = 2025;

		$eThirdParty = $this->createThirdParty();
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		$this->createReceipts([2027 => 60000.0]);
		$this->createOperation($this->financialYearByYear('2025'), '411', \journal\Operation::DEBIT, 1200.0, '2025-01-01', isOpening: TRUE, eThirdParty: $eThirdParty, hash: \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED));
		$this->createOperation($this->financialYearByYear('2025'), '512', \journal\Operation::DEBIT, 1200.0, '2025-06-20', eThirdParty: $eThirdParty, hash: $hash);
		$this->createOperation($this->financialYearByYear('2025'), '411', \journal\Operation::CREDIT, 1200.0, '2025-06-20', eThirdParty: $eThirdParty, hash: $hash);

		// Une aide reprise au 4487 et versée sur ce compte, qu'aucun produit ne compte
		$hashGrant = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		$this->createOperation($this->financialYearByYear('2025'), '4487', \journal\Operation::DEBIT, 1441.30, '2025-01-01', isOpening: TRUE, hash: \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED));
		$this->createOperation($this->financialYearByYear('2025'), '512', \journal\Operation::DEBIT, 1441.30, '2025-03-05', hash: $hashGrant);
		$this->createOperation($this->financialYearByYear('2025'), '4487', \journal\Operation::CREDIT, 1441.30, '2025-03-05', hash: $hashGrant);

		$estimated = 'Les recettes de 2025 sont estimées. Elles comprennent '.\util\TextUi::money(1200.0, precision: 0).' de ventes d\'avant 2025, qui ne sont peut-être pas toutes agricoles.';

		$eFinancialYear = $this->propose();
		$form = $this->getForm($eFinancialYear);

		$this->assertEquals([NULL, [2026]], [$eFinancialYear['taxSystemProposal']['taxSystem'], $eFinancialYear['taxSystemProposal']['yearsUnpaid']], '2026 manque');
		$this->assertEquals([1, 1, 0], [substr_count($form, $estimated), substr_count($form, 'sont estimées'), substr_count($form, 'est estimé')], 'le formulaire demande 2026, et dit 2025 estimée');

		$this->createReceipts([2026 => 60000.0]);

		$eFinancialYear = $this->propose();
		$form = $this->getForm($eFinancialYear);
		$proposal = $eFinancialYear['taxSystemProposal'];

		$this->assertEquals([1, 1, 0], [substr_count($form, 'Vos recettes sont sous la limite du micro-BA. '.$estimated), substr_count($form, 'sont estimées'), substr_count($form, 'est estimé')], 'la proposition dit 2025 estimée');
		$this->assertEquals([FinancialYear::MICRO_BA, [2025 => 1200.0], [2025 => 1441.30]], [$proposal['taxSystem'], $proposal['threshold']['carried'], $proposal['threshold']['uncounted']], 'le micro-BA est proposé, 1 200 repris en 2025 et une aide de 1 441,30 qui y manque');

	}

	/**
	 * 1 200,00 repris à l'ouverture de 2025 et soldés par l'associé le premier jour ne comptent pas : le formulaire propose le micro-BA
	 * et dit 2025 estimée, sans montant.
	 */
	public function testTheProposalKnowsTheReceivableSettledByTheOwner(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);
		$this->updateFinancialYear($this->financialYearByYear('2024'), ['startDate' => '1995-01-01', 'endDate' => '1995-12-31']);
		$this->eStructure['startedAt'] = 2025;

		$eThirdParty = $this->createThirdParty();
		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		$this->createReceipts([2025 => 60000.0, 2026 => 60000.0, 2027 => 60000.0]);
		$this->createOperation($this->financialYearByYear('2025'), '411', \journal\Operation::DEBIT, 1200.0, '2025-01-01', isOpening: TRUE, eThirdParty: $eThirdParty, hash: \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED));
		$this->createOperation($this->financialYearByYear('2025'), '455', \journal\Operation::DEBIT, 1200.0, '2025-01-01', eThirdParty: $eThirdParty, hash: $hash);
		$this->createOperation($this->financialYearByYear('2025'), '411', \journal\Operation::CREDIT, 1200.0, '2025-01-01', eThirdParty: $eThirdParty, hash: $hash);

		$eFinancialYear = $this->propose();
		$form = $this->getForm($eFinancialYear);
		$threshold = $eFinancialYear['taxSystemProposal']['threshold'];

		$this->assertEquals([60000.0, [], [2025 => 0.0]], [$threshold['receipts'][2025], $threshold['carried'], $threshold['uncounted']], 'la somme ne compte pas, et 2025 est estimée');
		$this->assertEquals([1, 1, 0, 0], [substr_count($form, 'Vos recettes sont sous la limite du micro-BA. Les recettes de 2025 sont estimées.'), substr_count($form, 'sont estimées'), substr_count($form, 'est estimé'), substr_count($form, 'Elles comprennent')], 'la proposition dit 2025 estimée, sans montant');

	}

	/**
	 * Une année saisie à la main compte par sa saisie, même couverte par un exercice vide (décidé le 2026-11-08) :
	 * 2027 saisie à 140 000, (140 000 + 140 000 + 140 000) / 3 = 140 000 > 129 200, le micro-BA passe au réel.
	 */
	public function testAnEnteredYearCountsByItsEntry(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::MICRO_BA);
		$this->createReceipts([2025 => 140000.0, 2026 => 140000.0]);

		$this->enter(2027, 140000.0);

		$eFinancialYear = $this->propose();

		$this->assertEquals(FinancialYear::BA_REEL_SIMPLIFIE, $eFinancialYear['taxSystemProposal']['taxSystem'], 'le réel simplifié est proposé');
		$this->assertEquals([], $eFinancialYear['taxSystemProposal']['threshold']['missing'], 'l\'année saisie n\'est pas dite manquante');
		$this->assertEquals(140000.0, $eFinancialYear['taxSystemProposal']['threshold']['receipts'][2027], 'elle compte par sa saisie');

	}

	/**
	 * Les années d'avant le début restent à zéro, elles : créée en 2027, l'exploitation lit 2025 et 2026 pour zéro et
	 * 2027 à 30 000, (0 + 0 + 30 000) / 3 = 10 000, et revient au micro-BA.
	 */
	public function testYearsBeforeTheStartAreNotMissing(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE);
		$this->eStructure['startedAt'] = 2027;
		$this->createReceipts([2027 => 30000.0]);

		$eFinancialYear = $this->propose();

		$this->assertEquals(FinancialYear::MICRO_BA, $eFinancialYear['taxSystemProposal']['taxSystem'], 'le micro-BA est proposé');
		$this->assertEquals(10000.0, $eFinancialYear['taxSystemProposal']['threshold']['lines'][0]['amount'], 'la moyenne compte les années d\'avant pour zéro');

	}

	/**
	 * Une année qui manque ne propose rien, là même où elle pourrait changer le régime (décidé le 2026-11-08) : un
	 * entrepreneur individuel au réel garde le réel, une EARL au micro-BA garde le micro-BA.
	 */
	public function testAMissingYearProposesNothing(): void {

		foreach([
			[FinancialYear::BA_REEL_SIMPLIFIE, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL, 'un entrepreneur individuel au réel'],
			[FinancialYear::MICRO_BA, 6598, 'une EARL au micro-BA'],
		] as [$taxSystem, $legalCategory, $label]) {

			$this->prepare(FinancialYear::ACCOUNTING, $taxSystem, legalCategory: $legalCategory);
			$this->createReceipts([2025 => 10000.0, 2026 => 10000.0, 2027 => 10000.0]);

			$this->updateFinancialYear($this->financialYearByYear('2025'), ['accountingType' => FinancialYear::ACCRUAL]);

			$eFinancialYear = $this->propose();

			$this->assertEquals($taxSystem, $eFinancialYear['taxSystem'], $label.' garde son régime prérempli');
			$this->assertEquals(NULL, $eFinancialYear['taxSystemProposal'], $label.' n\'a pas de proposition');

		}

	}

	/**
	 * Une exploitation créée en 2026 : 2025 compte pour zéro (BOI-BA-REG-10-10 § 20), et 2 × 200 000 / 3
	 * = 133 333,33 > 129 200. Sans la date de début, 2025 se lirait à 100 000 et la moyenne serait de 166 666,67.
	 */
	public function testYearsBeforeTheStartCountZero(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::MICRO_BA);
		$this->eStructure['startedAt'] = 2026;
		$this->createReceipts([2025 => 100000.0, 2026 => 200000.0, 2027 => 200000.0]);

		$eFinancialYear = $this->propose();

		$this->assertEquals(FinancialYear::BA_REEL_SIMPLIFIE, $eFinancialYear['taxSystemProposal']['taxSystem'], 'le réel simplifié');
		$this->assertEquals(133333.33, $eFinancialYear['taxSystemProposal']['threshold']['lines'][0]['amount'], '400 000 sur trois ans');

	}

	/** L'impôt sur les sociétés n'a pas de micro-BA : rien n'est proposé, au-dessus comme en dessous. */
	public function testCorporateTaxIsLeftAlone(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::BA_REEL_SIMPLIFIE, legalCategory: 5710);
		$this->createReceipts([2025 => 10000.0, 2026 => 10000.0, 2027 => 10000.0]);

		$eFinancialYear = $this->propose();

		$this->assertEquals(FinancialYear::BA_REEL_SIMPLIFIE, $eFinancialYear['taxSystem'], 'une SAS reste au réel');
		$this->assertEquals(NULL, $eFinancialYear['taxSystemProposal'], 'sans proposition');

	}

	/** Un exercice décalé : le micro s'applique par année civile (BOI-BA-REG-30 § 140), rien n'est proposé ni dit. */
	public function testAShiftedExerciseIsLeftAlone(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::MICRO_BA);
		$this->createReceipts([2025 => 140000.0, 2026 => 140000.0, 2027 => 140000.0]);

		$this->updateFinancialYear($this->financialYearByYear('2027'), ['endDate' => '2028-06-30']);

		$eFinancialYear = $this->propose();

		$this->assertEquals('2028-07-01', $eFinancialYear['startDate'], 'l\'exercice suivant commence au 01/07');
		$this->assertEquals(FinancialYear::MICRO_BA, $eFinancialYear['taxSystem'], 'le régime est recopié');
		$this->assertEquals(NULL, $eFinancialYear['taxSystemProposal'], 'sans phrase');

	}

	/** Un exercice recréé avant le premier : son régime a déjà été déclaré, rien n'est proposé. */
	public function testAnExerciseBeforeTheFirstIsLeftAlone(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::MICRO_BA);
		$this->createReceipts([2025 => 140000.0, 2026 => 140000.0, 2027 => 140000.0]);

		$eFinancialYearFirst = FinancialYearLib::getAll()->find(fn(FinancialYear $e) => $e['startDate'] === '2024-01-01')->first();

		$eFinancialYear = new FinancialYear([
			'startDate' => '2023-01-01',
			'endDate' => '2023-12-31',
		] + $eFinancialYearFirst->extracts(['taxSystem', 'incomeTax', 'plan', 'accountingMode', 'accountingType', 'legalCategory', 'gaecFormat', 'associates']));

		FinancialYearLib::proposeTaxSystem($this->eStructure, $eFinancialYear, $eFinancialYearFirst);

		$this->assertEquals(NULL, $eFinancialYear['taxSystemProposal'], 'le voisin n\'est pas le dernier exercice');

	}

	/**
	 * 2029 n'a pas encore de limite connue : la mesure reste incomplète sans année manquante, rien ne se dit.
	 * L'exercice 2025 passe en 2028 pour que 2026 à 2028 soient couvertes et que 2029 suive le dernier.
	 */
	public function testAYearOutsideTheScale(): void {

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::MICRO_BA);

		$eFinancialYear2028 = $this->financialYearByYear('2025');
		$this->updateFinancialYear($eFinancialYear2028, ['startDate' => '2028-01-01', 'endDate' => '2028-12-31']);

		$this->createReceipts([2026 => 140000.0, 2027 => 140000.0]);
		$this->createOperation($eFinancialYear2028, self::CLASS_AGRICULTURAL, \journal\Operation::CREDIT, 140000.0, '2028-06-01');

		$eFinancialYear = $this->propose();

		$this->assertEquals('2029-01-01', $eFinancialYear['startDate'], 'l\'exercice suivant est 2029');
		$this->assertEquals(FinancialYear::MICRO_BA, $eFinancialYear['taxSystem'], 'le régime est recopié');
		$this->assertEquals(NULL, $eFinancialYear['taxSystemProposal'], 'sans phrase');

	}

	/** Au 1er janvier 2028, 2027 est fini : la moyenne n'est plus « à ce jour ». */
	public function testAFinishedYearIsNotProvisional(): void {

		$this->setClock('2028-01-02 10:00:00');

		$this->prepare(FinancialYear::ACCOUNTING, FinancialYear::MICRO_BA);
		$this->createReceipts([2025 => 140000.0, 2026 => 140000.0, 2027 => 140000.0]);

		$this->assertEquals(FALSE, $this->propose()['taxSystemProposal']['isProvisional'], 'la moyenne est arrêtée');

	}

	/**
	 * L'exercice que la page de création prépare : les dates qui suivent le dernier exercice, et ce que le formulaire
	 * recopie de lui (`financialYear/page/index.p.php`, `create`).
	 */
	private function propose(): FinancialYear {

		$this->forget();

		$eFinancialYearNeighbour = FinancialYearLib::getLastFinancialYear();
		$dates = FinancialYearLib::getNextFinancialYearDates();

		$eFinancialYear = new FinancialYear([
			'startDate' => $dates['startDate'],
			'endDate' => $dates['endDate'],
		] + $eFinancialYearNeighbour->extracts(['taxSystem', 'incomeTax', 'plan', 'accountingMode', 'accountingType', 'legalCategory', 'gaecFormat', 'associates']));

		FinancialYearLib::proposeTaxSystem($this->eStructure, $eFinancialYear, $eFinancialYearNeighbour);
		FinancialYearLib::proposeIncomeTax($eFinancialYear);

		return $eFinancialYear;

	}

	/**
	 * 2025 et 2026 clos, 2027 ouvert, tous tenus en trésorerie sous le régime et la forme juridique du cas, sans
	 * activité annexe. Sans build() : `updateFinancialYear()` le dit.
	 */
	private function prepare(string $accountingMode, string $taxSystem, int $legalCategory = \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL, ?int $associates = NULL, ?string $gaecFormat = NULL): void {

		\journal\Operation::model()->whereDescription(self::DESCRIPTION)->delete();

		$this->eStructure['startedAt'] = 2010;
		$this->setAncillaryActivity(FALSE);

		foreach(['2025', '2026', '2027'] as $year) {

			$eFinancialYear = $this->financialYearByYear($year);

			$this->updateFinancialYear($eFinancialYear, [
				'accountingMode' => $accountingMode,
				'accountingType' => FinancialYear::CASH,
				'taxSystem' => $taxSystem,
				'incomeTax' => ($taxSystem === FinancialYear::MICRO_BA) ? NULL : (FinancialYear::INCOME_TAX_BY_LEGAL_CATEGORY[$legalCategory] ?? NULL),
				'legalCategory' => $legalCategory,
				'associates' => $associates,
				'gaecFormat' => $gaecFormat,
				'status' => ($year === '2027') ? FinancialYear::OPEN : FinancialYear::CLOSE,
				'closeDate' => ($year === '2027') ? NULL : $eFinancialYear['endDate'],
			]);

		}

	}

	private function createReceipts(array $receipts): void {

		foreach($receipts as $year => $amount) {
			$this->createOperation($this->financialYearByYear((string)$year), self::CLASS_AGRICULTURAL, \journal\Operation::CREDIT, $amount, $year.'-06-01');
		}

	}

	/** Une vente au compte du client, sans TVA. */
	private function createSale(string $year, string $date, float $amount, \thirdParty\ThirdParty $eThirdParty): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		$this->createOperation($this->financialYearByYear($year), '411', \journal\Operation::DEBIT, $amount, $date, eThirdParty: $eThirdParty, hash: $hash);
		$this->createOperation($this->financialYearByYear($year), self::CLASS_AGRICULTURAL, \journal\Operation::CREDIT, $amount, $date, eThirdParty: $eThirdParty, hash: $hash);

	}

	/**
	 * Une année saisie à la main. Sans build(), comme ThresholdLib l'éprouve (Article302SeptiesABis) : des montants que le
	 * panneau accepterait, et `createdBy`, que `SPECIAL(user)` ne peuple pas hors session web.
	 */
	private function enter(int $year, float $amount): void {

		IncomeLib::create(new Income([
			'year' => $year,
			'incomeCategory' => Income::AGRICULTURAL,
			'amountExcludingVat' => $amount,
			'amountIncludingVat' => $amount,
			'amountTaxableIncludingVat' => NULL,
			'amountSubsidy' => 0.0,
			'createdBy' => \user\User::model()->select(['id'])->sort(['id' => SORT_ASC])->get(),
		]));

	}

	private function getForm(FinancialYear $eFinancialYear): string {

		// Posés par la page : l'exercice d'avant, et celui que la structure consulte
		$eFinancialYear['eFinancialYearPrevious'] = FinancialYearLib::getPreviousFinancialYear($eFinancialYear);
		$this->eStructure['eFinancialYear'] = $eFinancialYear['eFinancialYearPrevious'];

		return new FinancialYearUi()->createForm($this->eStructure, $eFinancialYear);

	}

	/** Les quatre régimes, en comptabilité et au livre des recettes, assujettis ou non. */
	private function eachProposalRegime(\Closure $scenario): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use ($scenario) {

			\structure\Configuration::model()
				->whereStructure($this->eStructure)
				->update(['hasVat' => $hasVat]);

			$scenario($accountingMode, $accountingMode.($hasVat ? ', assujettie' : ', non assujettie'));

		});

	}

}
?>
