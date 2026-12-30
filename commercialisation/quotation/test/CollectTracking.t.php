<?php
namespace quotation;

/**
 * Une ferme qui suit une cotation répond aux collectes de son réseau sans rien saisir : la nuit confirme son prix
 * (`SuggestionLib::applyTracking()`), même quand il n'a pas bougé.
 *
 * Pour qui gère la ferme, une collecte est répondue quand un de ses prix a été donné ou confirmé depuis son ouverture
 * (`CollectLib::getAnswersReader()`). Un prix suivi plus ancien que la collecte garde sa ligne et son montant : seule sa
 * date de confirmation dit que la nuit est passée. Sans elle, la ferme lirait une collecte à remplir que son suivi remplit
 * chaque nuit.
 *
 * Décor : F1, son produit rattaché à une cotation de base, et le réseau G3 qu'elle alimente.
 *
 * Lancement : dev/test package=quotation file=CollectTracking
 */
class CollectTrackingTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new QuotationModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		$this->forgetProductions();

		\structure\FeatureLib::forgetAll();

	}

	/** Les ateliers sont gardés par processus et un jour dans Redis : ceux du test survivraient à son annulation. */
	private function forgetProductions(): void {

		new \ReflectionProperty(\structure\Structure::class, 'cProduction')->setValue(NULL, []);

		\structure\ProductionLib::deleteCache($this->eStructure);

	}

	public function testTheNightAnswers(): void {

		if($this->requireQuotation() === FALSE) {
			return;
		}

		$now = \Clock::datetime();

		foreach(Suggestion::model()->select(['id'])->whereStructure($this->eStructure)->getCollection() as $eSuggestion) {
			SuggestionLib::delete($eSuggestion);
		}

		if($this->eStructure->acceptQuotation() === FALSE) {

			$eProduction = new \structure\Production(['structure' => $this->eStructure]);
			$eProduction->build(\structure\ProductionLib::getPropertiesCreate(), ['fqn' => 'maraichage', 'organic' => \structure\Production::NO], new \PropertyList('create'));

			\structure\ProductionLib::create($eProduction);

			$this->forgetProductions();

		}

		$eStructureNetwork = \structure\StructureLib::getById(\structure\FixtureLib::G3);

		\structure\FeatureLib::updateFeature($eStructureNetwork, 'hasQuotation', TRUE);
		\structure\AffiliationLib::setContribution($this->eStructure, $eStructureNetwork, TRUE);

		$eStructureNetwork = \structure\StructureLib::getById(\structure\FixtureLib::G3);
		$eQuotation = $this->getQuotationProduct()['quotation'];

		$this->setClock(date('Y-m-d', \Clock::shift('-20 days')).' 03:00:00');

		TrackingLib::setTracked($this->eStructure, $eQuotation, TRUE);
		SuggestionLib::applyTracking($this->eStructure, $eQuotation);

		$prices = $this->getPrices();

		$this->assertTrue($prices !== [], 'le suivi a écrit un prix, il y a vingt jours');

		$this->setClock($now);

		// La cotation suivie peut être hors saison : la collecte en demande au moins une de ce mois
		$this->getQuotationBaseInSeason((int)\Clock::format('n'));

		$eCollect = CollectLib::open($eStructureNetwork, [
			'name' => 'zzTest suivi '.uniqid(),
			'endsAt' => date('Y-m-d', \Clock::shift('+10 days')),
			'organic' => Collect::ALL,
			'sectors' => SectorLib::getByCommunity($eStructureNetwork)->getIds(),
		]);

		$this->assertFalse($this->isAnswered($eStructureNetwork, $eCollect), 'ouverte depuis, la collecte n\'a pas de réponse');

		$this->setClock(date('Y-m-d', \Clock::shift('+1 day')).' 03:00:00');

		SuggestionLib::applyTracking($this->eStructure, $eQuotation);

		$this->assertEquals($prices, $this->getPrices(), 'la nuit ne change ni les lignes ni les montants');
		$this->assertTrue($this->isAnswered($eStructureNetwork, $eCollect), 'et la ferme a répondu');

	}

	/** Les prix de F1, ligne par ligne. */
	private function getPrices(): array {

		return Suggestion::model()
			->select(['id', 'price'])
			->whereStructure($this->eStructure)
			->getCollection(index: 'id')
			->getColumn('price');

	}

	/** Lu par la carte de sa page de prix : aucune collecte ne l'attend plus. */
	private function isAnswered(\structure\Structure $eStructureNetwork, Collect $eCollect): bool {

		$cStructureCommunity = \structure\AffiliationLib::getCommunityStates($this->eStructure);

		$this->assertTrue($cStructureCommunity[$eStructureNetwork['id']]['contributes'], 'F1 transmet ses prix au réseau');

		CollectLib::fillAwaited($this->eStructure, $cStructureCommunity, SuggestionLib::getByStructure($this->eStructure));

		$eCollectAwaited = $cStructureCommunity[$eStructureNetwork['id']]['eCollectAwaited'];

		return ($eCollectAwaited->empty() or $eCollectAwaited->is($eCollect) === FALSE);

	}

}
?>
