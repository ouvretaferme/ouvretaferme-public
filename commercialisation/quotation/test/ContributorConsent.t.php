<?php
namespace quotation;

/**
 * Une ferme ne compte comme contributrice des relevés de prix que si elle consent au partage de ses données
 * (`SubmissionLib::isContributor()`, décision du 2026-12-17). Depuis que l'arrêté écarte une ferme sans consentement
 * (`ReferenceLib::getContributorsSql()`), elle ne pèse plus sur aucun prix publié, et elle lisait pourtant encore le
 * détail des prix de son réseau, comme si elle y contribuait.
 *
 * Le test suit F1 d'un consentement à l'autre, TRUE, FALSE, NULL puis TRUE de nouveau : `consentData` à NULL vaut
 * refus (`Quotation.s.php`), et un consentement rendu lui rend sa qualité sans qu'elle ait à saisir de nouveau ses
 * prix, que le retrait n'efface pas. À chaque étape, la ferme se lit sous deux formes : chargée entière, et réduite à
 * son identifiant, comme la rend une affiliation (`community.p.php`, `$prepareContributor`).
 *
 * Une ferme qui a donné ses prix à son réseau avant de partager ses données devient contributrice par cet accord, dès
 * cinq prix en cours, sans les envoyer de nouveau (`SubmissionLib::enter()`). Le suivi automatique d'une cotation
 * demande les mêmes conditions.
 *
 * Lancement : dev/test package=quotation file=ContributorConsent
 */
class ContributorConsentTest extends \catalog\CatalogFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F1;

	protected function getTransactionModel(): \ModuleModel {
		return new QuotationModel();
	}

	/** Les cotations créées par le test : deux du même nom seraient refusées comme un doublon. */
	private int $quotations = 0;

	public function testContributorFollowsConsent(): void {

		if($this->requireQuotation() === FALSE) {
			return;
		}

		// La déclaration validée que demande `isContributor()` en plus d'un prix récent
		$eFeature = \structure\FeatureLib::readByStructure($this->eStructure);
		$eFeature['hasQuotation'] = TRUE;
		\structure\FeatureLib::update($eFeature, ['hasQuotation']);

		SuggestionLib::create(new Suggestion([
			'structure' => $this->eStructure,
			'quotation' => $this->getQuotation(),
			'type' => Suggestion::PRIVATE,
			'price' => 3.0,
			'startsAt' => \Clock::date(),
			'endsAt' => \Clock::now()->modify('+1 year')->format('Y-m-d'),
		]));

		foreach([TRUE, FALSE, NULL, TRUE] as $consent) {

			// Sans build() : il jugerait un consentement saisi, quand le test pose aussi NULL, que le formulaire ne propose pas
			\structure\Structure::model()->update($this->eStructure, ['consentData' => $consent]);

			$label = 'consentData à '.var_export($consent, TRUE);
			$expected = ($consent === TRUE);

			$this->assertEquals($expected, SubmissionLib::isContributor(\structure\StructureLib::getById(self::STRUCTURE)), $label.' : la ferme chargée entière '.($expected ? 'contribue' : 'ne contribue pas'));
			$this->assertEquals($expected, SubmissionLib::isContributor(new \structure\Structure(['id' => self::STRUCTURE])), $label.' : la ferme réduite à son identifiant '.($expected ? 'contribue' : 'ne contribue pas'));

		}

		$this->assertEquals(1, Suggestion::model()->whereStructure($this->eStructure)->whereQuotation($this->getQuotation())->wherePrice(3.0)->count(), 'le retrait du consentement laisse son prix en place');

	}

	public function testConsentGivenAfterThePricesOpensTheOthers(): void {

		$this->resetContribution();

		$this->createPrices(QuotationSetting::MINIMUM_PRICES);

		SubmissionLib::enter($this->eStructure);

		$this->assertFalse($this->hasEntered(), 'cinq prix sans consentement n\'ouvrent rien');

		$this->giveConsent(FALSE);

		$this->assertFalse($this->hasEntered(), 'un refus n\'ouvre rien');

		$this->giveConsent(TRUE);

		$this->assertTrue($this->hasEntered(), 'l\'accord au partage fait entrer la ferme');
		$this->assertTrue(SubmissionLib::isContributor(\structure\StructureLib::getById(self::STRUCTURE)), 'et lui ouvre les prix des autres');

	}

	public function testConsentWithTooFewPricesOpensNothing(): void {

		$this->resetContribution();

		$this->createPrices(QuotationSetting::MINIMUM_PRICES - 1);

		// Un prix périmé ne compte pas
		$this->createPrices(1, date('Y-m-d', \Clock::shift('-1 day')));

		$this->giveConsent(TRUE);

		$this->assertFalse($this->hasEntered(), 'quatre prix en cours et un périmé n\'ouvrent rien');

		$this->createPrices(1);

		SubmissionLib::enter($this->eStructure);

		$this->assertTrue($this->hasEntered(), 'le cinquième prix en cours fait entrer la ferme');

	}

	/** Le suivi automatique d'une cotation écrit ses prix sans passer par la grille : il n'ouvre pas pour autant à moins. */
	public function testTrackingNeedsTheSameConditions(): void {

		$this->resetContribution();

		$this->giveConsent(TRUE);

		$this->createPrices(QuotationSetting::MINIMUM_PRICES - 3);

		$eQuotation = $this->getQuotationProduct()['quotation'];

		TrackingLib::setTracked($this->eStructure, $eQuotation, TRUE);
		SuggestionLib::applyTracking($this->eStructure, $eQuotation);

		$prices = Suggestion::model()->whereStructure($this->eStructure)->count();

		$this->assertEquals(QuotationSetting::MINIMUM_PRICES - 1, $prices, 'le suivi a écrit un prix par circuit');
		$this->assertFalse($this->hasEntered(), 'le suivi qui porte la ferme à quatre prix n\'ouvre rien');

		$this->createPrices(1);

		// Le prix suivi n'a pas bougé : la nuit le prolonge
		SuggestionLib::applyTracking($this->eStructure, $eQuotation);

		$this->assertTrue($this->hasEntered(), 'la nuit qui suit le cinquième prix fait entrer la ferme');

	}

	/** F1 telle qu'une ferme qui n'a jamais rien déclaré ni consenti. */
	private function resetContribution(): void {

		foreach(Suggestion::model()->select(['id'])->whereStructure($this->eStructure)->getCollection() as $eSuggestion) {
			SuggestionLib::delete($eSuggestion);
		}

		\structure\FeatureLib::updateFeature($this->eStructure, 'hasQuotation', FALSE);

		// Sans build() : NULL n'est pas un choix que le formulaire propose
		\structure\Structure::model()->update($this->eStructure, ['consentData' => NULL]);

	}

	private function createPrices(int $number, ?string $endsAt = NULL): void {

		for($i = 0; $i < $number; $i++) {

			SuggestionLib::create(new Suggestion([
				'structure' => $this->eStructure,
				'quotation' => $this->createQuotationBase('zzTest cotation donnée au réseau '.(++$this->quotations), range(1, 12), Sector::VEGETABLE),
				'type' => Suggestion::PRIVATE,
				'price' => 3.0,
				'startsAt' => date('Y-m-d', \Clock::shift('-10 days')),
				'endsAt' => $endsAt ?? SuggestionLib::getValidUntil(),
			]));

		}

	}

	/** Par l'écriture de l'interrupteur (`doUpdateConsentData`). */
	private function giveConsent(bool $consent): void {
		\structure\StructureLib::update(new \structure\Structure(['id' => self::STRUCTURE, 'consentData' => $consent]), ['consentData']);
	}

	/** Relu en base : la valeur mémoïsée de la fonctionnalité serait celle d'avant l'accord. */
	private function hasEntered(): bool {
		return \structure\Feature::model()->whereStructure($this->eStructure)->whereHasQuotation(TRUE)->exists();
	}

}
?>
