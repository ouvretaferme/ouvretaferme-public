<?php
namespace quotation;

/**
 * Ce que l'envoi de ses prix change au partage d'une ferme avec le réseau : son entrée, la reprise d'une
 * contribution arrêtée, et rien d'autre. La page le dit avant le bouton, et un envoi parti d'un écran qui ne le
 * disait pas est refusé. Seul un administrateur de la ferme répond pour elle, et une ferme que la collecte ne demande
 * pas n'a pas de formulaire. Répondre au réseau n'ouvre les prix des autres qu'à une ferme qui partage ses données et
 * en donne cinq.
 *
 * Chaque envoi part du formulaire que la page rend. Le décor et le jeu des routes viennent de `ResponseRouteTest` : F1
 * alimente le réseau G3 par le rattachement de son administrateur, membre de G3.
 *
 * Lancement : dev/test package=quotation file=ResponseSharing
 */
class ResponseSharingTest extends ResponseRouteTest {

	const ADMIN = 'decor.f1.admin@example.org';

	/** Membre de F1 sans l'administrer, et hors du réseau. */
	const PLANNER = 'decor.f1.planning@example.org';

	public function setUp(): void {

		parent::setUp();

		$this->seedGrid();
		$this->removeProductions(\structure\FixtureLib::F1);

		$this->removePrices();

		$this->addProduction();

	}

	/** @return array<string, string> Les prix tapés sur les premières cotations de la grille, par case. */
	private function getPrices(int $number, string $price = '3.5'): array {

		$cQuotation = $this->getGrid();

		if($this->assertDecorPresent($cQuotation->count() >= $number, 'la grille porte '.$number.' cotations') === FALSE) {
			return [];
		}

		$prices = [];

		foreach($cQuotation->slice(0, $number) as $eQuotation) {
			$prices[$eQuotation['id'].'_'.Suggestion::PRIVATE] = $price;
		}

		return $prices;

	}

	private function send(array $form, array $prices, string $email = self::ADMIN): array {
		return $this->callRoute('POST', $this->getPath(':doPrices'), $this->getUser($email), [], ['price' => $prices] + $form);
	}

	/** Les publics de chaque droit et la contribution du rattachement, `NULL` pour une ferme hors du réseau. */
	private function getShares(): ?array {

		$eAffiliation = \structure\Affiliation::model()
			->select(['shareProduction', 'shareProductionExport', 'contributesQuotation'])
			->whereStructureProducer(\structure\FixtureLib::F1)
			->whereStructureCommunity($this->getNetwork())
			->get();

		return $eAffiliation->empty() ? NULL : [$eAffiliation['shareProduction']->get(), $eAffiliation['shareProductionExport']->get(), $eAffiliation['contributesQuotation']];

	}

	/**
	 * Le réseau demande la production de ses fermes : celle qui entre en envoyant ses prix ne la lui ouvre pas.
	 */
	public function testSendingEntersTheNetwork(): void {

		if($this->assertDecorPresent(\structure\CommunityLib::getByStructure($this->getNetwork())['shareProduction']->get() !== 0, 'le réseau demande la production') === FALSE) {
			return;
		}

		\structure\AffiliationLib::deleteByStructures($this->getFarm(), $this->getNetwork());
		$this->forgetMemoization();

		$page = $this->renderPage($this->getUser(self::ADMIN));
		$form = $this->getForm($page, 'doPrices');

		$this->assertTrue(str_contains($page, 'vous partagez '.encode($this->getFarm()['name']).' avec '), 'la page dit que l\'envoi partage la ferme');
		$this->assertEquals([(string)\structure\FixtureLib::F1, CollectLib::SHARING_NONE], [$form['structure'] ?? NULL, $form['sharing'] ?? NULL], 'et le formulaire le confirme');

		// Elle n'a rien donné au réseau qu'une grille vide pourrait retirer
		$this->assertEquals([\FailAction::class, 'Response::prices.minimum'], $this->send($form, []), 'une grille vide est refusée');
		$this->assertEquals(NULL, $this->getShares(), 'et la ferme n\'entre pas');

		$prices = $this->getPrices(1);

		$this->assertEquals(\ViewAction::class, $this->send($form, $prices)[0], 'les prix s\'envoient');
		$this->assertEquals([0, 0, TRUE], $this->getShares(), 'F1 est dans le réseau et lui transmet ses prix, sans lui ouvrir sa production');
		$this->assertEquals(array_map(floatval(...), $prices), $this->getOpenPrices(), 'son prix est en cours');
		$this->assertTrue($this->isAnswered($this->getUser(self::ADMIN), \structure\FixtureLib::F1), 'la collecte la dit répondue');

		$page = $this->renderPage($this->getUser(self::ADMIN));

		$this->assertEquals(CollectLib::SHARING_ACTIVE, $this->getForm($page, 'doPrices')['sharing'] ?? NULL, 'la page suivante la dit du réseau');
		$this->assertFalse(str_contains($page, 'vous partagez '), 'et n\'annonce plus rien');

	}

	public function testAStoppedContributionResumesOnlyWhenTold(): void {

		\structure\AffiliationLib::setContribution($this->getFarm(), $this->getNetwork(), FALSE);
		$this->forgetMemoization();

		$page = $this->renderPage($this->getUser(self::ADMIN));
		$form = $this->getForm($page, 'doPrices');
		$prices = $this->getPrices(1);
		$shares = $this->getShares();

		$this->assertTrue(str_contains($page, 'a arrêté de transmettre ses prix'), 'la page dit que l\'envoi reprend la transmission');
		$this->assertEquals(CollectLib::SHARING_STOPPED, $form['sharing'] ?? NULL, 'et le formulaire le confirme');

		// La grille était à l'écran avant qu'un associé arrête la contribution
		$this->assertEquals([\FailAction::class, 'Response::structureChanged'], $this->send(['sharing' => CollectLib::SHARING_ACTIVE] + $form, $prices), 'un écran qui ne le disait pas ne la rouvre pas');
		$this->assertEquals([$shares, []], [$this->getShares(), $this->getOpenPrices()], 'et rien ne s\'écrit');

		$this->assertEquals(\ViewAction::class, $this->send($form, $prices)[0], 'l\'écran qui le disait passe');
		$this->assertEquals([TRUE, array_map(floatval(...), $prices)], [$this->getShares()[2], $this->getOpenPrices()], 'F1 transmet de nouveau ses prix');

	}

	public function testOnlyAnAdministratorAnswers(): void {

		$responses = $this->countResponses();
		$form = $this->getForm($this->renderPage($this->getUser(self::ADMIN)), 'doPrices');
		$page = $this->renderPage($this->getUser(self::PLANNER));

		$this->assertFalse(str_contains($page, ':doPrices"'), 'le membre qui ne l\'administre pas n\'a pas de formulaire');
		$this->assertTrue(str_contains($page, 'Seul un administrateur de la ferme '.encode($this->getFarm()['name'])), 'et lit qui peut répondre');

		$this->assertEquals([\NotExpectedAction::class, NULL], $this->send($form, $this->getPrices(1), self::PLANNER), 'le formulaire de l\'administrateur, posté par lui, est refusé');
		$this->assertEquals([\FailAction::class, 'quotation\Response::structureChanged'], $this->send($this->getCollectPost(), $this->getPrices(1), self::PLANNER), 'comme celui d\'une réponse sans compte');
		$this->assertEquals([[], $responses, []], [$this->getOpenPrices(), $this->countResponses(), ResponseLib::getPending($this->getNetwork())], 'et rien ne s\'écrit');

		$this->assertEquals(\ViewAction::class, $this->send($form, $this->getPrices(1))[0], 'le même envoi passe pour l\'administrateur');

	}

	/**
	 * F1 est en conventionnel et la collecte ne demande que des fermes en bio.
	 */
	public function testAFarmNotAskedHasNoForm(): void {

		$form = $this->getForm($this->renderPage($this->getUser(self::ADMIN)), 'doPrices');

		// Le mode de la collecte se pose à l'ouverture : le test le change pour ne pas en ouvrir une seconde
		CollectLib::update(new Collect(['id' => $this->eCollect['id'], 'organic' => Collect::YES]), ['organic']);
		$this->forgetMemoization();

		$page = $this->renderPage($this->getUser(self::ADMIN));

		$this->assertFalse(str_contains($page, ':doPrices"'), 'F1 n\'a plus de formulaire');
		$this->assertTrue(str_contains($page, 'ne concerne pas votre ferme'), 'et la page le dit');
		$this->assertEquals([\FailAction::class, 'quotation\Response::structureChanged'], $this->send($form, $this->getPrices(1)), 'le formulaire resté à l\'écran est refusé');
		$this->assertEquals([], $this->getOpenPrices(), 'et rien ne s\'écrit');

	}

	/** La collecte se termine pendant que l'envoi attend son tour : la page l'avait lue ouverte. */
	public function testACollectClosedWhileSending(): void {

		$eUser = $this->getUser(self::ADMIN);
		$eCollect = CollectLib::getByIdForCommunity($this->getNetwork(), $this->eCollect['id']);
		$cQuotation = $this->getGrid();

		$eStructureProducer = CollectLib::getStructureResponse(CollectLib::getStructuresResponse($this->getNetwork(), $eUser, $eCollect)[0]);
		SuggestionLib::fillOpen($eStructureProducer, $cQuotation);

		CollectLib::close(CollectLib::getByIdForCommunity($this->getNetwork(), $this->eCollect['id']));
		$this->forgetMemoization();

		$eStructureCommunity = $this->getNetwork();
		$eStructureCommunity['community'] = \structure\CommunityLib::getByStructure($eStructureCommunity);

		$fw = new \FailWatch();

		try {
			ResponseLib::answerStructure($eStructureCommunity, $eUser, $eCollect, $eStructureProducer, $cQuotation, ['price' => $this->getPrices(1)]);
		} catch(\FailAction) {
		}

		$this->assertTrue($fw->has('Collect::closed'), 'l\'envoi dit la collecte terminée, lu : '.json_encode($fw->get()));
		$this->assertEquals([], $this->getOpenPrices(), 'et rien ne s\'écrit');

	}

	/**
	 * Répondre au réseau et partager ses données sont deux choses : les prix des autres ne s'ouvrent qu'à qui fait les
	 * deux, avec cinq prix.
	 */
	public function testAnsweringDoesNotOpenTheReferences(): void {

		$hasQuotation = fn(): bool => \structure\Feature::model()->whereStructure(\structure\FixtureLib::F1)->whereHasQuotation(TRUE)->exists();

		$cases = [
			'quatre prix et l\'accord' => [QuotationSetting::MINIMUM_PRICES - 1, TRUE, FALSE],
			'cinq prix sans l\'accord' => [QuotationSetting::MINIMUM_PRICES, NULL, FALSE],
			'cinq prix après un refus' => [QuotationSetting::MINIMUM_PRICES, FALSE, FALSE],
			'cinq prix et l\'accord' => [QuotationSetting::MINIMUM_PRICES, TRUE, TRUE],
		];

		foreach($cases as $case => [$number, $consent, $expected]) {

			// Sans prix : l'accord donné avec cinq prix en cours ouvrirait à lui seul ceux des autres
			$this->removePrices();
			$this->updateConsent(\structure\FixtureLib::F1, $consent);
			\structure\FeatureLib::updateFeature($this->getFarm(), 'hasQuotation', FALSE);

			$this->forgetMemoization();

			$form = $this->getForm($this->renderPage($this->getUser(self::ADMIN)), 'doPrices');

			$this->assertEquals([\ViewAction::class, $number], [$this->send($form, $this->getPrices($number))[0], count($this->getOpenPrices())], $case.' : l\'envoi passe');
			$this->assertEquals($expected, $hasQuotation(), $case.' : les prix des autres sont '.($expected ? 'ouverts' : 'fermés'));

		}

		$this->assertTrue(\structure\StructureLib::getById(\structure\FixtureLib::F1)['consentData'] === TRUE, 'la réponse ne change pas l\'accord');

	}

}
?>
