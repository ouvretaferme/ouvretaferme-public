<?php
namespace taxReturn;

/**
 * La liasse ne s'ouvre qu'à un exercice tenu au plan comptable agricole, sauf à une seule structure
 * (`FinancialYearSetting::TAX_RETURN_NON_AGRICULTURAL_STRUCTURE`), décision du 17/12/2026 : c'est une règle de produit,
 * qu'aucun texte ne porte.
 *
 * Le plan se croise avec les quatre régimes : la règle ne lit que le plan et la structure, et rend donc la même réponse
 * dans chacun. La structure de l'exception est posée en mémoire par son identifiant, sans rien lire de sa base, et la
 * valeur vide de la copie publique se pose par réflexion. Les exercices sont en mémoire, rien ne s'écrit.
 *
 * Lancement : dev/test package=taxReturn file=PlanClosed
 */
class PlanClosedTest extends \account\AccountingTest {

	const PLANS = [\financialYear\FinancialYear::AGRICULTURAL, \financialYear\FinancialYear::GENERAL, \financialYear\FinancialYear::ASSOCIATION];

	/** Tient lieu de la structure de l'exception dans la copie publique, qui n'en déclare aucune. */
	const STRUCTURE_EXCEPTION = 999999;

	private function getStructureException(): \structure\Structure {
		return new \structure\Structure(['id' => \financialYear\FinancialYearSetting::TAX_RETURN_NON_AGRICULTURAL_STRUCTURE ?? self::STRUCTURE_EXCEPTION]);
	}

	private function financialYear(string $plan, string $accountingMode, string $incomeTax = \financialYear\FinancialYear::IR): \financialYear\FinancialYear {

		return new \financialYear\FinancialYear([
			'id' => 0,
			'startDate' => '2026-01-01',
			'endDate' => '2026-12-31',
			'status' => \financialYear\FinancialYear::OPEN,
			'closeDate' => NULL,
			'taxSystem' => \financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
			'incomeTax' => $incomeTax,
			'plan' => $plan,
			'legalCategory' => ($incomeTax === \financialYear\FinancialYear::IS) ? \structure\StructureSetting::CATEGORIE_JURIDIQUE_SARL : \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL,
			'accountingMode' => $accountingMode,
			'accountingType' => \financialYear\FinancialYear::ACCRUAL,
		]);

	}

	private function setNonAgriculturalStructure(?int $id): void {
		new \ReflectionProperty(TaxReturnLib::class, 'nonAgriculturalStructure')->setValue(NULL, $id);
	}

	public function tearDown(): void {

		$this->setNonAgriculturalStructure(\financialYear\FinancialYearSetting::TAX_RETURN_NON_AGRICULTURAL_STRUCTURE);

		parent::tearDown();

	}

	public function testOnlyAgriculturalPlanOpens(): void {

		$this->assertEquals(\financialYear\FinancialYearSetting::TAX_RETURN_NON_AGRICULTURAL_STRUCTURE, new \ReflectionProperty(TaxReturnLib::class, 'nonAgriculturalStructure')->getValue(), 'la règle lit la structure que le réglage déclare');

		// La copie de l'exploitant déclare la structure de l'exception, la copie publique la reçoit vide
		if(\structure\StructureSetting::hasSubscriptionPackage()) {
			$this->assertTrue(\financialYear\FinancialYearSetting::TAX_RETURN_NON_AGRICULTURAL_STRUCTURE !== NULL, 'la copie de l\'exploitant déclare la structure de l\'exception');
		} else {
			$this->assertEquals(NULL, \financialYear\FinancialYearSetting::TAX_RETURN_NON_AGRICULTURAL_STRUCTURE, 'la copie publique ne déclare aucune structure');
		}

		$eStructureException = $this->getStructureException();
		$this->setNonAgriculturalStructure($eStructureException['id']);

		$this->assertTrue($this->eStructure['id'] !== $eStructureException['id'], 'la structure du décor n\'est pas celle de l\'exception');

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eStructureException) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			foreach(self::PLANS as $plan) {

				$eFinancialYear = $this->financialYear($plan, $accountingMode);
				$isAgricultural = ($plan === \financialYear\FinancialYear::AGRICULTURAL);

				$this->assertEquals($isAgricultural, TaxReturnLib::acceptPlan($this->eStructure, $eFinancialYear), $regime.', plan '.$plan.' : la liasse ne s\'ouvre qu\'au plan agricole');
				$this->assertTrue(TaxReturnLib::acceptPlan($eStructureException, $eFinancialYear), $regime.', plan '.$plan.' : la structure de l\'exception garde la liasse');
				$this->assertEquals($isAgricultural, TaxReturnLib::acceptPlan(new \structure\Structure(), $eFinancialYear), $regime.', plan '.$plan.' : une structure vide n\'est pas l\'exception');

			}

		});

	}

	/**
	 * La copie publique vide la constante : personne n'a l'exception, et une structure vide, dont l'identifiant vaut NULL
	 * comme la constante, ne la reçoit pas.
	 */
	public function testPublicCopyHasNoException(): void {

		$this->setNonAgriculturalStructure(NULL);

		$eStructureException = $this->getStructureException();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eStructureException) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			foreach(self::PLANS as $plan) {

				$eFinancialYear = $this->financialYear($plan, $accountingMode);
				$isAgricultural = ($plan === \financialYear\FinancialYear::AGRICULTURAL);

				$this->assertEquals($isAgricultural, TaxReturnLib::acceptPlan($eStructureException, $eFinancialYear), $regime.', plan '.$plan.' : sans valeur, aucune exception');
				$this->assertEquals($isAgricultural, TaxReturnLib::acceptPlan(new \structure\Structure(), $eFinancialYear), $regime.', plan '.$plan.' : une structure vide ne vaut pas la valeur vide');

			}

		});

	}

	/**
	 * Le formulaire qu'un geste rattaché à la liasse relit (panneau de la référence, envoi). Une société à l'IS en
	 * comptabilité d'engagement a sa 2033 sur tous les plans sans la règle : elle la garde au plan agricole et n'en a plus aucune ailleurs sans dépôt, ce qui
	 * prouve que la réponse vient du plan.
	 */
	public function testFormShownFollowsPlan(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			// Au livre des recettes, aucune liasse n'est produite, quel que soit le plan (TaxReturnLib::getForm())
			$form = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING) ? TaxReturnLib::FORM_2065_2033 : NULL;

			$this->assertEquals($form, TaxReturnLib::getFormShown($this->eStructure, $this->financialYear(\financialYear\FinancialYear::AGRICULTURAL, $accountingMode, \financialYear\FinancialYear::IS)), $regime.', plan agricole : la 2033 de la société à l\'IS en comptabilité d\'engagement');

			foreach([\financialYear\FinancialYear::GENERAL, \financialYear\FinancialYear::ASSOCIATION] as $plan) {
				$this->assertEquals(NULL, TaxReturnLib::getFormShown($this->eStructure, $this->financialYear($plan, $accountingMode, \financialYear\FinancialYear::IS)), $regime.', plan '.$plan.' sans dépôt : aucun formulaire');
			}

		});

		$this->setNonAgriculturalStructure($this->eStructure['id']);

		$this->assertEquals(TaxReturnLib::FORM_2065_2033, TaxReturnLib::getFormShown($this->eStructure, $this->financialYear(\financialYear\FinancialYear::GENERAL, \financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::IS)), 'la structure de l\'exception garde sa 2033 au plan général');

	}


	/**
	 * La page d'envoi en EDI : au plan agricole, une liasse qui peut partir s'y envoie ; hors du plan agricole, elle ne
	 * part plus, et un envoi fait avant se suit encore, sans geste, comme une liasse déposée se lit. Sans envoi, la page
	 * n'existe pas.
	 */
	public function testSendAccessFollowsPlan(): void {

		$eStructureException = $this->getStructureException();
		$this->setNonAgriculturalStructure($eStructureException['id']);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($eStructureException) {

			$regime = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie');

			foreach(self::PLANS as $plan) {

				$eFinancialYear = $this->financialYear($plan, $accountingMode, \financialYear\FinancialYear::IS);
				$isAgricultural = ($plan === \financialYear\FinancialYear::AGRICULTURAL);

				foreach([TRUE, FALSE] as $hasTransmission) {

					$label = $regime.', plan '.$plan.($hasTransmission ? ', avec un envoi' : ', sans envoi');
					$follow = $hasTransmission ? TaxReturnLib::SEND_FOLLOW : NULL;

					$this->assertEquals($isAgricultural ? TaxReturnLib::SEND_OPEN : $follow, TaxReturnLib::getSendAccess($this->eStructure, $eFinancialYear, TRUE, $hasTransmission), $label.' : la liasse part au plan agricole, ailleurs l\'envoi fait se suit');
					$this->assertEquals($follow, TaxReturnLib::getSendAccess($this->eStructure, $eFinancialYear, FALSE, $hasTransmission), $label.' : une liasse qui ne peut pas partir suit son envoi');
					$this->assertEquals(TaxReturnLib::SEND_OPEN, TaxReturnLib::getSendAccess($eStructureException, $eFinancialYear, TRUE, $hasTransmission), $label.' : la structure de l\'exception envoie sur tous les plans');

				}

			}

		});

	}
}
?>
