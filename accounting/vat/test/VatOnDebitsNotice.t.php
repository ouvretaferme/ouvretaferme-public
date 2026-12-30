<?php
namespace vat;

/**
 * L'encart de l'onglet Général sur la TVA sur les débits, quand l'engagement n'est pas en service. L'import compte
 * la vente et sa TVA au règlement : une facture saisie à la main en plus les compterait deux fois, au micro comme
 * au réel, en trésorerie comme au livre des recettes. Le texte est donc le même partout.
 *
 * L'engagement fermé se joue sur la première structure de FinancialYearSetting::ACCRUAL_STRUCTURE_EXCLUDED, que la
 * porte ne lit que par son identifiant. La copie publique vide cette liste : ce côté n'y est pas joué.
 *
 * Lancement : dev/test package=vat file=VatOnDebitsNotice
 */
class VatOnDebitsNoticeTest extends \account\AccountingTest {

	private const STRUCTURE_OUTSIDE = \financialYear\FinancialYearSetting::ACCRUAL_STRUCTURE_EXCLUDED[0] ?? NULL;

	private const NOTICE = 'La TVA des ventes importées est comptée à la date de leur règlement. Avec la TVA sur les débits, la TVA d\'une vente peut être due plus tôt, à la date de sa facture. Ne saisissez pas à la main une facture dont vous importerez le règlement : la vente et sa TVA seraient comptées deux fois.';

	private const TAX_SYSTEMS_MICRO = [
		\financialYear\FinancialYear::MICRO_BA,
		\financialYear\FinancialYear::MICRO_ENTREPRISE,
	];

	private const TAX_SYSTEMS = [
		...self::TAX_SYSTEMS_MICRO,
		\financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
		\financialYear\FinancialYear::BA_REEL_NORMAL,
		\financialYear\FinancialYear::REEL_SIMPLIFIE_GENERAL,
		\financialYear\FinancialYear::REEL_NORMAL_GENERAL,
	];

	public function init(): void {

		parent::init();

		// L'onglet lit le code postal et la raison sociale, qu'AccountingTest ne charge pas
		$this->eStructure = \structure\Structure::model()->select(\structure\Structure::getSelection())->whereId(static::STRUCTURE)->get();

	}

	private function getTab(string $taxSystem, string $accountingType, string $accountingMode = \financialYear\FinancialYear::ACCOUNTING, bool $vatOnDebits = TRUE): string {

		$eFinancialYear = new \financialYear\FinancialYear([
			'siret' => NULL,
			'id' => 1,
			'startDate' => '2096-01-01',
			'endDate' => '2096-12-31',
			'status' => \financialYear\FinancialYear::OPEN,
			'closeDate' => NULL,
			'taxSystem' => $taxSystem,
			'plan' => \financialYear\FinancialYear::AGRICULTURAL,
			'accountingMode' => $accountingMode,
			'accountingType' => $accountingType,
			'vatSystem' => \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE,
			'vatFrequency' => \financialYear\FinancialYear::ANNUALLY,
			'vatOptionDate' => NULL,
			'vatOptionFinancialYear' => FALSE,
			'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL,
			'vatOnDebits' => $vatOnDebits,
			'hasVat' => TRUE,
			'hasDeclared' => FALSE,
			'cDeclarationDraft' => new \Collection(),
		]);

		$vatParameters = [
			'from' => '2096-01-01',
			'to' => '2096-12-31',
			'limit' => '2097-05-05',
			'financialYear' => $eFinancialYear,
			'isVatFinancialYear' => FALSE,
			'intercalaire' => NULL,
		];

		return new VatUi()->getGeneralTab($this->eStructure, $this->eStructure, $eFinancialYear, $eFinancialYear, $vatParameters, Declaration::CA12A, new Declaration(), ['2096-01-01' => \structure\Configuration::DEBIT]);

	}

	/** Avec l'encart, le texte entier ; sans lui, ni ce texte ni un autre encart sur l'option. */
	private function assertNotice(string $html, bool $expected, string $label): void {

		$this->assertEquals($expected ? 1 : 0, substr_count($html, self::NOTICE), $label.' : le texte de l\'encart');
		$this->assertEquals($expected ? 1 : 0, substr_count($html, '<div class="util-info">'), $label.' : le nombre d\'encarts');

	}

	/** Le livre des recettes n'existe qu'au micro. */
	public function testTreasury(): void {

		foreach(self::TAX_SYSTEMS as $taxSystem) {
			$this->assertNotice($this->getTab($taxSystem, \financialYear\FinancialYear::CASH), TRUE, $taxSystem.', trésorerie');
		}

		foreach(self::TAX_SYSTEMS_MICRO as $taxSystem) {
			$this->assertNotice($this->getTab($taxSystem, \financialYear\FinancialYear::CASH, \financialYear\FinancialYear::CASH_RECEIPTS), TRUE, $taxSystem.', livre des recettes');
		}

	}

	/** À l'engagement en service, la TVA suit la facture : aucun encart, quel que soit le régime. */
	public function testAccrualOpen(): void {

		foreach(self::TAX_SYSTEMS as $taxSystem) {
			$this->assertNotice($this->getTab($taxSystem, \financialYear\FinancialYear::ACCRUAL), FALSE, $taxSystem.', engagement ouvert');
		}

	}

	/** Un exercice à l'engagement que la porte n'ouvre pas s'importe au règlement, comme en trésorerie. */
	public function testAccrualClosed(): void {

		$this->assertTrue($this->eStructure->acceptAccrual(), 'la structure des tests passe la porte, sans quoi testAccrualOpen ne prouverait rien');

		if(self::STRUCTURE_OUTSIDE === NULL) {
			$this->assertTrue(new \structure\Structure(['id' => $this->eStructure['id'] + 1])->acceptAccrual(), 'sans structure exclue, toute structure passe la porte');
			return;
		}

		$eStructureConnected = \structure\Structure::getConnected();

		\structure\Structure::setConnected(new \structure\Structure(['id' => self::STRUCTURE_OUTSIDE]));

		try {

			foreach(self::TAX_SYSTEMS as $taxSystem) {
				$this->assertNotice($this->getTab($taxSystem, \financialYear\FinancialYear::ACCRUAL), TRUE, $taxSystem.', engagement fermé');
			}

		} finally {
			\structure\Structure::setConnected($eStructureConnected);
		}

	}

	/** Sans l'option pour les débits, la TVA se compte au règlement et l'encart n'a pas d'objet. */
	public function testWithoutOption(): void {

		foreach(self::TAX_SYSTEMS as $taxSystem) {
			$this->assertNotice($this->getTab($taxSystem, \financialYear\FinancialYear::CASH, vatOnDebits: FALSE), FALSE, $taxSystem.', sans l\'option');
		}

	}

}
?>
