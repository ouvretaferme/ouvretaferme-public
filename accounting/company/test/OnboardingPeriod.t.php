<?php
namespace company;

/**
 * Les dates de l'exercice dans le récapitulatif du démarrage (`OnboardingUi::getPreviewFinancialYear()`, puis
 * `CompanyOnboarding.renderPreview()` pendant la saisie) : elles passent entières à la ligne, et s'écrivent pareil que
 * l'exercice soit déjà créé ou encore en cours de saisie.
 *
 * Lancement : dev/test package=company file=OnboardingPeriod
 */
class OnboardingPeriodTest extends \Test {

	// Des espaces insécables autour de la flèche
	const PERIOD = "01/07/2025\u{00A0}→\u{00A0}30/06/2026";

	public function testTheCreatedFinancialYearKeepsItsDatesTogether(): void {

		$html = new \ReflectionMethod(OnboardingUi::class, 'getPreviewFinancialYear')->invoke(new OnboardingUi(), new \financialYear\FinancialYear([
			'id' => 1,
			'startDate' => '2025-07-01',
			'endDate' => '2026-06-30',
			'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
			'accountingType' => \financialYear\FinancialYear::ACCRUAL,
			'taxSystem' => \financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
		]), 2);

		$this->assertTrue(str_contains(html_entity_decode($html), self::PERIOD), 'le récapitulatif de l\'exercice créé : '.strip_tags($html));

	}

	public function testTheTypedFinancialYearKeepsItsDatesTogether(): void {

		$script = '
			const vm = require("node:vm");
			const { readFileSync } = require("node:fs");

			const directory = '.json_encode(LIME_DIRECTORY).';
			const files = ["main/main/static/js/onboarding.js", "accounting/company/static/js/onboarding.js"];
			const context = { document: { addEventListener: () => {}, delegateEventListener: () => {} }, console };
			const CompanyOnboarding = vm.runInNewContext(files.map(file => readFileSync(directory + "/" + file, "utf8")).join("\n") + "\n;CompanyOnboarding", context);

			const list = { innerHTML: "" };
			const title = { textContent: "" };
			const tile = text => ({ closest: () => ({ qs: () => ({ textContent: text }) }) });

			const fields = {
				"input[name=\"accountingMode\"]:checked": { value: "accounting", ...tile("Comptabilité complète") },
				"input[name=\"taxSystem\"]:checked": { value: "ba-reel-simplifie", ...tile("Réel simplifié") },
				"input[name=\"startDate\"]": { value: "2025-07-01" },
				"input[name=\"endDate\"]": { value: "2026-06-30" },
				"select[name=\"accountingType\"]": { selectedIndex: 0, options: [{ textContent: "Engagement" }] }
			};

			const block = {
				dataset: { previewTexts: JSON.stringify({ dates: "Dates" }) },
				classList: { add: () => {}, remove: () => {} },
				qs: selector => (selector === "ul") ? list : title
			};

			CompanyOnboarding.root = { qs: selector => (selector === "[data-onboarding-preview-financial-year]") ? block : { qs: selector => fields[selector] ?? null } };
			CompanyOnboarding.renderPreview();

			process.stdout.write(JSON.stringify({ html: list.innerHTML }));
		';

		$html = \scene\NodeTest::run($this, $script, 'ce test éprouve le récapitulatif du démarrage')['html'] ?? '';

		$this->assertTrue(str_contains($html, self::PERIOD), 'le récapitulatif pendant la saisie : '.strip_tags($html));

	}

}
?>
