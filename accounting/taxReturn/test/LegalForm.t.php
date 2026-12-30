<?php
namespace taxReturn;

/**
 * Ce que la forme de l'exercice dit à la liasse, dans les quatre régimes, pour cinq formes : l'entrepreneur
 * individuel, une société de la liste (SARL), l'association (forme « autre » au plan des associations), la forme
 * « autre » au plan agricole et la forme absente.
 *
 * Les valeurs attendues viennent des textes :
 * - une association n'a pas de capital, et le taux réduit de l'impôt sur les sociétés ne lui demande que le chiffre
 *   d'affaires, au plus 10 000 000 € sur douze mois (BOI-IS-LIQ-20-10 du 2023-06-21, § 20 et § 30) ;
 * - lucrative, elle relève de l'impôt sur les sociétés (BOI-IS-CHAMP-10-50-10-10 du 2026-08-05, § 1 et 10) : elle
 *   dépose la 2065 et la 2033, jamais la 2139, déclaration des exploitants agricoles (BOI-BA-DECLA-20) ;
 * - pour une société, le taux réduit demande en plus un capital détenu à 75 % par des personnes physiques
 *   (BOI-IS-LIQ-20-10, § 1), que la liasse ne sait pas sans ses associés ;
 * - une forme que rien ne classe ne dit ni associés ni capital : la liasse la demande avant tout calcul.
 *
 * Le livre des recettes ne tient pas de bilan et n'a pas de liasse (CL-07). Les exercices sont posés en mémoire,
 * sauf pour la revue, qui lit l'exercice 2026 de la structure de référence sans rien y écrire.
 *
 * Lancement : dev/test package=taxReturn file=LegalForm
 */
class LegalFormTest extends \account\AccountingTest {

	const INDIVIDUAL = 'entreprise individuelle';
	const SOCIETY = 'SARL';
	const ASSOCIATION = 'association';
	const OTHER_AGRICULTURAL = 'forme autre au plan agricole';
	const MISSING = 'forme absente';

	const FORMS = [
		self::INDIVIDUAL => [\structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL, \financialYear\FinancialYear::AGRICULTURAL],
		self::SOCIETY => [\structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL, \financialYear\FinancialYear::AGRICULTURAL],
		self::ASSOCIATION => [\structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE, \financialYear\FinancialYear::ASSOCIATION],
		self::OTHER_AGRICULTURAL => [\structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE, \financialYear\FinancialYear::AGRICULTURAL],
		self::MISSING => [NULL, \financialYear\FinancialYear::AGRICULTURAL],
	];

	/**
	 * Un exercice 2026 au réel simplifié du bénéfice agricole, l'impôt sur le revenu saisi : une association le lit à
	 * l'impôt sur les sociétés quoi que dise l'exercice.
	 */
	private function financialYear(string $form, string $accountingMode, ?string $incomeTax = \financialYear\FinancialYear::IR): \financialYear\FinancialYear {

		[$legalCategory, $plan] = self::FORMS[$form];

		return new \financialYear\FinancialYear([
			'id' => 0,
			'startDate' => '2026-01-01',
			'endDate' => '2026-12-31',
			'status' => \financialYear\FinancialYear::OPEN,
			'closeDate' => NULL,
			'taxSystem' => \financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
			'incomeTax' => $incomeTax,
			'plan' => $plan,
			'legalCategory' => $legalCategory,
			'accountingMode' => $accountingMode,
			'accountingType' => \financialYear\FinancialYear::ACCRUAL,
		]);

	}

	public function testWhatTheFormSays(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$known = [self::INDIVIDUAL => TRUE, self::SOCIETY => TRUE, self::ASSOCIATION => TRUE, self::OTHER_AGRICULTURAL => FALSE, self::MISSING => FALSE];

			foreach($known as $form => $expected) {
				$this->assertEquals($expected, $this->financialYear($form, $accountingMode)->isLegalFormKnown(), $form.' : la forme dit ou non associés et capital ('.$regime.')');
			}

			// Ni l'entrepreneur individuel ni l'association n'ont d'associés ni de capital à déclarer
			foreach([self::INDIVIDUAL => FALSE, self::SOCIETY => TRUE, self::ASSOCIATION => FALSE] as $form => $expected) {
				$this->assertEquals($expected, $this->financialYear($form, $accountingMode)->isCompany(), $form.' : associés et capital ('.$regime.')');
			}

			$this->assertEquals(\financialYear\FinancialYear::IS, $this->financialYear(self::ASSOCIATION, $accountingMode)->getIncomeTax(), 'l\'association est à l\'impôt sur les sociétés malgré l\'impôt sur le revenu saisi ('.$regime.')');
			$this->assertEquals(\financialYear\FinancialYear::IS, $this->financialYear(self::ASSOCIATION, $accountingMode, NULL)->getIncomeTax(), 'l\'association est à l\'impôt sur les sociétés sans impôt saisi ('.$regime.')');
			$this->assertEquals(NULL, $this->financialYear(self::OTHER_AGRICULTURAL, $accountingMode, NULL)->getIncomeTax(), 'une forme autre au plan agricole garde l\'impôt saisi ('.$regime.')');

		});

	}

	/**
	 * La liasse de chaque forme : la 2139 de l'exploitant agricole à l'impôt sur le revenu, la 2033 de l'association,
	 * la demande de la forme quand rien ne la classe. Au livre des recettes, aucune liasse.
	 */
	public function testTheTaxReturnOfEachForm(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');
			$ancillary = ['state' => TaxReturnLib::ANCILLARY_NONE];

			if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {

				foreach(array_keys(self::FORMS) as $form) {
					$eFinancialYear = $this->financialYear($form, $accountingMode);
					$this->assertEquals(NULL, TaxReturnLib::getForm($eFinancialYear), $form.' : pas de liasse au livre des recettes ('.$regime.')');
					$this->assertFalse($eFinancialYear->acceptTaxReturnScreen(), $form.' : pas de page de liasse au livre des recettes ('.$regime.')');
				}

				return;

			}

			$forms = [
				self::INDIVIDUAL => TaxReturnLib::FORM_2139,
				self::SOCIETY => TaxReturnLib::FORM_2139,
				self::ASSOCIATION => TaxReturnLib::FORM_2065_2033,
			];

			foreach($forms as $form => $expected) {
				$this->assertEquals($expected, TaxReturnLib::getForm($this->financialYear($form, $accountingMode)), $form.' : le formulaire ('.$regime.')');
			}

			$this->assertEquals(TaxReturnLib::FORM_2065_2033, TaxReturnLib::getForm($this->financialYear(self::ASSOCIATION, $accountingMode), incomeTax: \financialYear\FinancialYear::IR), 'l\'association n\'a jamais de 2139, même si l\'appelant lit l\'impôt sur le revenu ('.$regime.')');
			$this->assertEquals(TaxReturnLib::FORM_2065_2033, TaxReturnLib::getForm($this->financialYear(self::ASSOCIATION, $accountingMode, NULL)), 'l\'association sans impôt saisi dépose la 2033 ('.$regime.')');

			$eFinancialYearNormal = $this->financialYear(self::ASSOCIATION, $accountingMode);
			$eFinancialYearNormal['taxSystem'] = \financialYear\FinancialYear::BA_REEL_NORMAL;
			$this->assertEquals(TaxReturnLib::FORM_2065_2050, TaxReturnLib::getForm($eFinancialYearNormal), 'l\'association au réel normal dépose la 2050, jamais la 2143 ('.$regime.')');

			$screens = [
				self::INDIVIDUAL => TaxReturnLib::SCREEN_TAX_RETURN,
				self::SOCIETY => TaxReturnLib::SCREEN_TAX_RETURN,
				self::ASSOCIATION => TaxReturnLib::SCREEN_FORM_2033,
				self::OTHER_AGRICULTURAL => TaxReturnLib::SCREEN_LEGAL_FORM,
				self::MISSING => TaxReturnLib::SCREEN_LEGAL_FORM,
			];

			foreach($screens as $form => $expected) {
				$this->assertEquals($expected, TaxReturnLib::getScreen($this->financialYear($form, $accountingMode), $hasVat, $ancillary, NULL), $form.' : l\'écran de la liasse ('.$regime.')');
			}

			// L'impôt de l'association ne se demande pas à la porte : elle relève de l'impôt sur les sociétés
			$this->assertEquals(TaxReturnLib::SCREEN_FORM_2033, TaxReturnLib::getScreen($this->financialYear(self::ASSOCIATION, $accountingMode, NULL), $hasVat, $ancillary, NULL), 'l\'association sans impôt saisi ouvre la 2033 ('.$regime.')');
			$this->assertEquals(TaxReturnLib::SCREEN_LEGAL_FORM, TaxReturnLib::getScreen($this->financialYear(self::OTHER_AGRICULTURAL, $accountingMode, \financialYear\FinancialYear::IS), $hasVat, $ancillary, NULL), 'une forme autre à l\'impôt sur les sociétés attend aussi sa forme ('.$regime.')');

			// Une liasse déposée s'ouvre sur son formulaire : le dépôt fait foi
			$this->assertEquals(TaxReturnLib::SCREEN_TAX_RETURN, TaxReturnLib::getScreen($this->financialYear(self::OTHER_AGRICULTURAL, $accountingMode), $hasVat, $ancillary, TaxReturnLib::FORM_2139), 'une 2139 déposée sur une forme autre se relit ('.$regime.')');

		});

	}

	/**
	 * Le taux réduit d'une association ne dépend que du chiffre d'affaires, sans associés ni capital : ni « associés
	 * manquants », ni capital libéré à prouver. Une société sans associés saisis ne le connaît pas.
	 */
	public function testTheReducedRateOfAnAssociation(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$eFinancialYear = $this->financialYear(self::ASSOCIATION, $accountingMode);

			$corporateTax = $this->computeCorporateTax($eFinancialYear, 500000);

			$this->assertEquals([TRUE, [], TRUE], [$corporateTax['isComputed'], $corporateTax['reasons'], $corporateTax['isReduced']], 'association à 500 000 € de chiffre d\'affaires : l\'impôt se calcule au taux réduit ('.$regime.')');
			$this->assertEquals(['turnover' => TRUE, 'paidUp' => TRUE, 'natural' => TRUE], $corporateTax['conditions'], 'association : seule la condition de chiffre d\'affaires se lit ('.$regime.')');

			$corporateTax = $this->computeCorporateTax($eFinancialYear, 10000001);
			$this->assertEquals([TRUE, FALSE], [$corporateTax['isComputed'], $corporateTax['isReduced']], 'association au-delà de 10 000 000 € : l\'impôt se calcule, sans taux réduit ('.$regime.')');

			$corporateTax = $this->computeCorporateTax($this->financialYear(self::SOCIETY, $accountingMode), 500000);
			$this->assertEquals([FALSE, [CorporateTaxLib::ASSOCIATES_MISSING]], [$corporateTax['isComputed'], $corporateTax['reasons']], 'une société sans associés saisis ne connaît pas la détention de son capital ('.$regime.')');

		});

	}

	/**
	 * Les contrôles de la 2033 : l'association n'a pas d'associés à saisir ni de capital à lire, et garde la déclaration
	 * de ses filiales (2033-G), que l'entrepreneur individuel ne sert pas. Le 2033-G est la liste des filiales et
	 * participations du déclarant, sans lien avec son capital (annexe III au CGI, art. 38, III, 2°).
	 */
	public function testTheForm2033Controls(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$codes = fn(string $form) => array_column($this->getControls2033($this->financialYear($form, $accountingMode)), 'code');

			$this->assertEquals([FALSE, FALSE, TRUE], [in_array('associatesMissing', $codes(self::ASSOCIATION), TRUE), in_array('capitalUnsubdivided', $codes(self::ASSOCIATION), TRUE), in_array('subsidiaryMissing', $codes(self::ASSOCIATION), TRUE)], 'association : ni associés ni capital, ses filiales oui ('.$regime.')');
			$this->assertEquals([TRUE, TRUE], [in_array('associatesMissing', $codes(self::SOCIETY), TRUE), in_array('subsidiaryMissing', $codes(self::SOCIETY), TRUE)], 'société : ses associés et ses filiales ('.$regime.')');
			$this->assertEquals([FALSE, FALSE], [in_array('associatesMissing', $codes(self::INDIVIDUAL), TRUE), in_array('subsidiaryMissing', $codes(self::INDIVIDUAL), TRUE)], 'entreprise individuelle : ni 2033-F ni 2033-G ('.$regime.')');

		});

	}

	/**
	 * La revue ne pose pas à une association les questions d'une société : compte courant d'associé, capital,
	 * affectation du résultat entre associés, rémunération des gérants. Elle lui pose celle de l'impôt sur les
	 * sociétés.
	 */
	public function testTheReviewOfAnAssociation(): void {

		$eFinancialYearReference = $this->findFinancialYearByYear('2026');

		if($this->assertDecorPresent($eFinancialYearReference->notEmpty(), 'la structure de référence a un exercice 2026') === FALSE) {
			return;
		}

		$eStructure = \structure\Structure::getConnected();
		$companyQuestions = ['B-CCA-1', 'C-CHARGES-4', 'H-TNS-1', 'J-SOC-1', 'J-SOC-2'];

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eStructure, $eFinancialYearReference, $companyQuestions) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			foreach([self::ASSOCIATION => FALSE, self::SOCIETY => TRUE, self::INDIVIDUAL => FALSE] as $form => $expected) {

				[$legalCategory, $plan] = self::FORMS[$form];

				$eFinancialYear = clone $eFinancialYearReference;
				$eFinancialYear['legalCategory'] = $legalCategory;
				$eFinancialYear['plan'] = $plan;
				$eFinancialYear['taxSystem'] = \financialYear\FinancialYear::BA_REEL_SIMPLIFIE;
				$eFinancialYear['incomeTax'] = ($form === self::SOCIETY) ? \financialYear\FinancialYear::IS : \financialYear\FinancialYear::IR;
				$eFinancialYear['accountingMode'] = $accountingMode;

				$questions = \financialYear\ReviewLib::getQuestions($eStructure, $eFinancialYear);

				$this->assertEquals(array_fill_keys($companyQuestions, $expected), array_map(fn(string $key) => array_key_exists($key, $questions), array_combine($companyQuestions, $companyQuestions)), $form.' : les questions d\'une société ('.$regime.')');
				$this->assertEquals($form !== self::INDIVIDUAL, array_key_exists('I-IS-1', $questions), $form.' : la question de l\'impôt sur les sociétés ('.$regime.')');

			}

		});

	}

	/**
	 * La carte de la synthèse dit ce que la page de la liasse attend : la forme quand rien ne la classe, et jamais
	 * l'impôt d'une association, qui relève de l'impôt sur les sociétés.
	 */
	public function testTheOverviewCard(): void {

		$eStructure = \structure\Structure::getConnected();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eStructure) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$card = fn(string $form, ?string $incomeTax) => new TaxReturnUi()->getCard($eStructure, $this->financialYear($form, $accountingMode, $incomeTax), NULL, NULL, TaxReturnLib::ANCILLARY_NONE);

			$this->assertTrue(str_contains($card(self::MISSING, \financialYear\FinancialYear::IR), 'Forme juridique'), 'forme absente : la carte demande la forme ('.$regime.')');
			$this->assertFalse(str_contains(new TaxReturnUi()->getCard($eStructure, $this->financialYear(self::MISSING, $accountingMode), TaxReturnLib::FORM_2139, NULL, TaxReturnLib::ANCILLARY_NONE), '2139'), 'forme absente : la carte ne nomme pas de formulaire ('.$regime.')');
			$this->assertTrue(str_contains($card(self::OTHER_AGRICULTURAL, NULL), 'Forme juridique'), 'forme autre au plan agricole : la carte demande la forme avant l\'impôt ('.$regime.')');
			$this->assertFalse(str_contains($card(self::ASSOCIATION, NULL), 'Non renseigné'), 'association sans impôt saisi : la carte ne demande pas l\'impôt ('.$regime.')');
			$this->assertTrue(str_contains($card(self::INDIVIDUAL, NULL), 'Non renseigné'), 'entreprise individuelle sans impôt saisi : la carte le demande ('.$regime.')');

		});

	}

	/**
	 * Le premier acompte d'IS ne se dit nul que si l'exercice précédent est sûrement à l'IR : jamais pour une
	 * association, à l'IS quoi que dise son exercice (BOI-IS-CHAMP-10-50-10-10, § 1 et 10), ni pour une SAS sans impôt
	 * saisi, que sa forme met à l'IS. Une liasse déposée sur une forme que rien ne classe se lit sur la carte.
	 */
	public function testThePreviousYearAndTheDepositedCard(): void {

		$eStructure = \structure\Structure::getConnected();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eStructure) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			$this->assertFalse(TaxReturnLib::isPreviousIncomeTax($this->financialYear(self::ASSOCIATION, $accountingMode)), 'association, l\'impôt sur le revenu saisi l\'an passé : un premier acompte peut être dû ('.$regime.')');

			$eFinancialYearSas = $this->financialYear(self::SOCIETY, $accountingMode, NULL);
			$eFinancialYearSas['legalCategory'] = 5710; // SAS, que FinancialYear::INCOME_TAX_BY_LEGAL_CATEGORY met à l'IS
			$this->assertFalse(TaxReturnLib::isPreviousIncomeTax($eFinancialYearSas), 'SAS sans impôt saisi l\'an passé : un premier acompte peut être dû ('.$regime.')');

			$this->assertFalse(TaxReturnLib::isPreviousIncomeTax(new \financialYear\FinancialYear()), 'sans exercice précédent, rien ne dit l\'IR ('.$regime.')');

			$card = new TaxReturnUi()->getCard($eStructure, $this->financialYear(self::MISSING, $accountingMode), NULL, NULL, TaxReturnLib::ANCILLARY_NONE, TaxReturnLib::FORM_2139);
			$this->assertEquals([TRUE, FALSE], [str_contains($card, '2139'), str_contains($card, 'Forme juridique')], 'forme absente, 2139 déposée : la carte nomme la liasse déposée ('.$regime.')');

		});

	}

	private function computeCorporateTax(\financialYear\FinancialYear $eFinancialYear, int $turnover): array {

		return CorporateTaxLib::compute(
			profit: 100000,
			startDate: $eFinancialYear['startDate'],
			endDate: $eFinancialYear['endDate'],
			turnover: $turnover,
			isCompany: $eFinancialYear->isCompany(),
			isPaidUp: CorporateTaxLib::isPaidUp([]),
			cAssociate: new \Collection(),
			paid: 0,
			credits: 0,
			annualPrevious: NULL,
			isPreviousIncomeTax: FALSE,
			previous: NULL
		);

	}

	/**
	 * Les contrôles d'une 2033 posée à la main, comme `TaxReturnLib::getData2033()` la remplit pour l'exercice : un
	 * bénéfice au taux réduit, un capital porté au 101 nu, des titres de participation sans filiale saisie, aucun associé.
	 */
	private function getControls2033(\financialYear\FinancialYear $eFinancialYear): array {

		$balances = ['10100000' => -10000.0, '26100000' => 5000.0, '51200000' => 5000.0];
		$cAssociate = new \Collection();
		$isCompany = $eFinancialYear->isCompany();

		$gaps = array_fill_keys(['balance', 'bondPremium', 'unclassified', 'bare', 'liaison', 'register', 'excess', 'amortizationUnmatched', 'parts', 'carryBack', 'valueAddedDisposals', 'disposals', 'disposalTitles', 'openingDate', 'closingDate', 'periodOrder', 'openingOperations', 'closingOperations'], [])
			+ array_fill_keys(['unpriced', 'participationUndated', 'disposalTitlesUnread'], 0)
			+ ['subsidiaryMissing' => SubsidiaryLib::getMissingGap($balances, new \Collection())]
			+ ShareLib::getSumGaps2033($isCompany, $cAssociate);

		$taxReturnData = [
			'gaps' => $gaps,
			'isCompany' => $isCompany,
			'isIndividual' => $eFinancialYear->isIndividual(),
			'cAssociate' => $cAssociate,
			'balances' => $balances,
			'corporateTax' => $this->computeCorporateTax($eFinancialYear, 300000),
			'taxReturn' => ['cases' => [Form2033_2026Lib::PROFIT => 100000]],
			'form2065' => ['cases' => [Form2065_2026Lib::SIRET => ['value' => '00000005900014']]],
			'toFill' => [],
		];

		$eFinancialYearClosed = new \financialYear\FinancialYear(['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2027-03-31', 'accountingType' => \financialYear\FinancialYear::ACCRUAL]);

		return ControlLib::getForm2033($eFinancialYearClosed, $taxReturnData, Form2033_2026Lib::class);

	}

}
?>
