<?php
namespace projection;

/**
 * Le lien d'une source comptable du prévisionnel mène à une page que l'exercice a : la balance en comptabilité, le livre
 * journal au livre des recettes, dont la page de la balance refuse l'exercice.
 *
 * Les exercices sont ceux que `ProjectionLib::prepare()` charge, pour que le régime lu soit celui de sa sélection. Sur F5 :
 * 2025 clos sert de référence à la période de 2026, 2026 et 2027 sont ouverts.
 *
 * Lancement : dev/test package=projection file=SourceLink
 */
class SourceLinkTest extends ProjectionFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	public function testAccountingSourcesOpenAPageOfTheFinancialYear(): void {

		$this->today();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setHasVat($hasVat);
			$this->setFinancialYears(['accountingMode' => $accountingMode]);

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');
			$page = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING) ? 'balance' : 'livre-journal';

			$eProjection = $this->prepare();
			$eFinancialYearReference = $this->financialYearByYear('2025');

			$this->assertTrue($eProjection['reference']['eFinancialYear']->is($eFinancialYearReference), $label.' : 2025 est la référence');

			$sources = [
				'résultat' => ['source' => SourceLib::ACCOUNTING],
				'prélèvements' => ['source' => SourceLib::OWNER_BANK],
				'TVA d\'avant' => ['source' => SourceLib::VAT_PREVIOUS_COMPUTED, 'eFinancialYear' => $eProjection['cFinancialYear'][$eFinancialYearReference['id']], 'deposit' => 0.0, 'isEstimated' => FALSE],
			];

			foreach($sources as $name => $source) {
				$this->assertLink($eProjection, $source, $eFinancialYearReference, $page, $label.' / '.$name);
			}

			// Sans exercice clos de douze mois, la source lit les douze derniers mois et mène à l'exercice en cours
			$eProjection['reference'] = ['eFinancialYear' => new \financialYear\FinancialYear(), 'firstDate' => '2025-10-01', 'months' => ProjectionSetting::MONTHS] + $eProjection['reference'];

			$this->assertLink($eProjection, ['source' => SourceLib::ACCOUNTING], $this->financialYearByYear('2026'), $page, $label.' / douze derniers mois');

		});

	}

	private function assertLink(Projection $eProjection, array $source, \financialYear\FinancialYear $eFinancialYear, string $page, string $label): void {

		$eStructure = \structure\Structure::getConnected();

		$phrase = new ProjectionUi()->getSourcePhrase($eStructure, $eProjection, $source, link: TRUE);

		$this->assertEquals(1, preg_match('/<a href="([^"]*)">/', $phrase, $matches), $label.' : la phrase porte un lien');
		$this->assertEquals(\structure\StructureUi::urlFinancialYear($eFinancialYear, $eStructure).'/journal/'.$page, $matches[1] ?? NULL, $label.' : la page et l\'exercice du lien');

	}

}
?>
