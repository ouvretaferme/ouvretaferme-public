<?php
namespace quotation;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Terminer une collecte dont aucun prix ne sortira : le panneau le dit avant (décidé le 2026-12-24).
 *
 * Il compare au seuil du réseau le nombre de fermes du produit le mieux couvert, circuit par circuit
 * (`ReferenceLib::countBestCovered()`), sur ce que la nuit retiendrait d'une collecte finie ce jour :
 * 1. les prix déclarés et les réponses sans compte, le tarif repris d'une ferme qui n'a rien saisi, et rien d'une cotation
 *    en pause, masquée par le réseau ou archivée ;
 * 2. les seules fermes du périmètre, et celles hors réseau quand le réseau les compte ;
 * 3. les seules fermes en bio d'une collecte en bio ;
 * 4. sous le seuil, le panneau propose l'e-mail qui peut encore partir, la demande puis la relance, avant de terminer ;
 *    au seuil, il ne prévient pas ;
 * 5. les fermes sans réponse qu'il annonce sont celles de la page, adresses invitées comprises.
 *
 * Tout se lit par la route du panneau. Décor : `CommunityDecorTest`, une transaction par méthode.
 *
 * Lancement : dev/test package=quotation file=CollectCovered
 */
class CollectCoveredTest extends CommunityDecorTest {

	use \structure\PageReplayFixture;

	/** Une ferme et un produit hors de toute base réelle : aucune lecture de ce calcul n'ouvre leur fiche. */
	const STRUCTURE_OUTSIDE = 999641;
	const PRODUCT = 999642;

	/** Une date sans aucun arrêté réel, comme dans `CollectFreezeTest` : les prix des fermes de la dev n'entrent pas dans le compte. */
	const NOW = '2020-02-13 10:00:00';

	private Quotation $eQuotation;
	private Collect $eCollect;
	private int $minimum;
	private int $responses = 0;

	public function setUp(): void {

		parent::setUp();
		ReferenceLib::forgetCommunities();

		if($this->seedFailure !== NULL) {
			return;
		}

		$this->setClock(self::NOW);

		$this->eQuotation = $this->createQuotationBase('zzTest couverte', range(1, 12));
		$this->eCollect = $this->seedCollect(date('Y-m-d', \Clock::shift('+10 days')), TRUE, 'zzTest collecte couverte');
		$this->minimum = \structure\CommunityLib::getByStructure($this->eStructureNetwork)['quotationMinimum'];
		$this->responses = 0;

	}

	public function tearDown(): void {
		parent::tearDown();
		ReferenceLib::forgetCommunities();
	}

	/** Autant de réponses sans compte, chacune avec un prix de cette cotation. */
	private function respond(int $count, Quotation $eQuotation = new Quotation(), string $type = Suggestion::PRIVATE, string $organic = Response::YES): void {

		$eCountry = \user\Country::model()->select(['id', 'code'])->whereCode('FR')->get();

		for($rank = 0; $rank < $count; $rank++) {

			$this->responses++;

			// Sans build(), dispense des .t.php : le décor veut exactement ces valeurs.
			$eResponse = new Response([
				'community' => $this->eStructureNetwork,
				'name' => 'zzTest couverte '.$this->responses,
				'email' => 'zztest.couverte.'.$this->responses.'@example.org',
				'legalPostcode' => '69003',
				'legalCountry' => $eCountry,
				'organic' => $organic,
			]);

			ResponseLib::create($eResponse);

			// Sans build() : il jugerait un prix saisi, que le test fixe à une valeur valide
			SuggestionLib::create(new Suggestion([
				'response' => $eResponse,
				'quotation' => $eQuotation->notEmpty() ? $eQuotation : $this->eQuotation,
				'type' => $type,
				'price' => 3.0,
				'startsAt' => \Clock::date(),
				'endsAt' => SuggestionLib::getValidUntil(),
			]));

		}

	}

	/** Le panneau, tel que sa route le prépare. */
	private function open(): \stdClass {

		$this->forgetMemoization();

		$data = new \stdClass();
		$action = $this->replayPage('quotation/community:closeCollect', NULL, 'GET', $this->eUserAdmin, ['id' => (string)$this->eStructureNetwork['id'], 'collect' => (string)$this->eCollect['id']], data: $data, rethrow: TRUE);

		$this->forgetMemoization();

		$this->assertTrue($action instanceof \ViewAction, 'le panneau s\'ouvre : '.$this->describeThrown($action));

		return $data;

	}

	private function getCovered(): int {
		return $this->open()->covered;
	}

	private function getBody(\stdClass $data): string {
		return new CollectUi()->closeCollect($data->eStructure, $data->eCollect, $data->answers, $data->covered, $data->minimum, $data->remindable)->body;
	}

	/** La ferme partage ses données avec Ouvretaferme, sans quoi ses tarifs ne se lisent pas, et vend ce produit rattaché. */
	private function sellAtCatalogPrice(\structure\Structure $eStructure): void {

		// Sans build(), dispense des .t.php : l'accord est l'état du cas, pas le geste éprouvé
		\structure\Structure::model()->whereId($eStructure)->update(['consentData' => TRUE]);

		// Sans build() : il jugerait un produit posté, et le prix catalogue s'écrit la nuit
		ProductLib::create(new Product([
			'structure' => $eStructure,
			'product' => new \product\Product(['id' => self::PRODUCT]),
			'quotation' => $this->eQuotation,
			'status' => Product::ACCEPTED,
			'catalogPricePrivate' => 2.5,
			'catalogPricePro' => NULL,
		]));

	}

	public function testTheBestCoveredProductIsWhatTheNightWouldKeep(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$first = $this->producers[self::NAME_PRODUCER_FIRST];

		$this->assertEquals(0, $this->getCovered(), 'aucun prix');

		$this->respond($this->minimum - 1);
		$this->assertEquals($this->minimum - 1, $this->getCovered(), 'des réponses sans compte, une de moins que le seuil');

		$this->respond(1, type: Suggestion::PRO);
		$this->createPrice($first, $this->createQuotationBase('zzTest autre couverte', range(1, 12)));
		$this->assertEquals($this->minimum - 1, $this->getCovered(), 'l\'autre circuit et un autre produit n\'y ajoutent rien');

		$this->sellAtCatalogPrice($first);
		$this->assertEquals($this->minimum, $this->getCovered(), 'le tarif repris d\'une ferme qui n\'a rien saisi pour ce produit compte');

		PauseLib::setPaused($first, $this->eQuotation, TRUE);
		$this->assertEquals($this->minimum - 1, $this->getCovered(), 'pas d\'une cotation qu\'elle a mise en pause');

	}

	public function testAHiddenOrArchivedQuotationPublishesNothing(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$this->respond($this->minimum);
		$this->assertEquals($this->minimum, $this->getCovered(), 'le cas : assez de prix pour ce produit');

		CommunityLib::updateExclusion($this->eStructureNetwork, ['quotation' => $this->eQuotation['id']], FALSE);
		$this->assertEquals(0, $this->getCovered(), 'masqué par le réseau, il ne publiera rien');

		CommunityLib::updateExclusion($this->eStructureNetwork, ['quotation' => $this->eQuotation['id']], TRUE);
		$this->assertEquals($this->minimum, $this->getCovered(), 'rendu, il compte de nouveau');

		// Sans build(), dispense des .t.php : l'état d'une cotation que l'administration a archivée
		Quotation::model()->whereId($this->eQuotation)->update(['status' => Quotation::INACTIVE]);
		$this->assertEquals(0, $this->getCovered(), 'archivé non plus');

	}

	/** Une ferme du réseau que le périmètre laisse dehors ne compte pas, même si elle a donné un prix. */
	public function testAFarmOutsideTheScopeDoesNotCount(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$this->respond(1);
		$this->createPrice($this->producers[self::NAME_PRODUCER_FIRST], $this->eQuotation);

		$this->assertEquals(2, $this->getCovered(), 'le cas : une ferme du réseau, dont l\'atelier n\'est pas en bio, et une réponse en bio');

		// Sans build(), dispense des .t.php : le périmètre d'une collecte ouverte ne se modifie pas dans le produit
		Collect::model()->update($this->eCollect, ['organic' => Collect::YES]);

		$this->assertEquals(1, $this->getCovered(), 'une collecte en bio ne garde que la réponse');

	}

	public function testOnlyTheFarmsOfTheCollectCount(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$this->respond(2);
		$this->respond(1, organic: Response::NO);
		$this->assertEquals(3, $this->getCovered(), 'le cas : trois fermes du Rhône');

		// Sans build(), dispense des .t.php : le périmètre d'une collecte ouverte ne se modifie pas dans le produit
		$scope = fn(array $values) => Collect::model()->update($this->eCollect, $values);

		$scope(['organic' => Collect::YES]);
		$this->assertEquals(2, $this->getCovered(), 'une collecte en bio ne compte que les fermes en bio');

		$scope(['organic' => Collect::ALL, 'departments' => ['42']]);
		$this->assertEquals(0, $this->getCovered(), 'une collecte de la Loire n\'en compte aucune');

		$scope(['departments' => ['69']]);

		// Le produit écrit cette table par insertion de collection, jamais par build() : le prix d'une ferme du dehors, au
		// dernier arrêté
		ReferenceDailyLib::create(new ReferenceDaily([
			'date' => ReferenceLib::getLastDate(),
			'structure' => new \structure\Structure(['id' => self::STRUCTURE_OUTSIDE]),
			'response' => new Response(),
			'quotation' => $this->eQuotation,
			'type' => ReferenceDaily::PRIVATE,
			'level' => ReferenceDaily::DEPARTMENT,
			'area' => '69',
			'organic' => ReferenceDaily::YES,
			'productPrice' => 3.0,
		]));

		$outside = function(bool $value): void {
			// Sans build(), dispense des .t.php : le réglage est l'état du cas
			\structure\Community::model()->whereStructure($this->eStructureNetwork)->update(['quotationOutside' => $value]);
			ReferenceLib::forgetCommunities();
		};

		$outside(FALSE);
		$this->assertEquals(3, $this->getCovered(), 'une ferme hors réseau ne compte pas');

		$outside(TRUE);
		$this->assertEquals(4, $this->getCovered(), 'sauf si le réseau les compte');

	}

	public function testThePanelWarnsBelowTheMinimum(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$this->respond($this->minimum - 1);
		InvitationLib::create(new Invitation(['community' => $this->eStructureNetwork, 'email' => 'zztest.couverte.invitee@example.org']));

		$data = $this->open();

		$this->assertEquals($this->minimum, $data->minimum, 'le seuil est celui du réseau');

		$page = $this->callRoute($this->eUserAdmin, $this->getPath().'/collecte/'.$this->eCollect['id'])->eCollect;

		$this->assertEquals([$page['counts']['pending'], $page['remindable']], [$data->answers['pending'], $data->remindable], 'le panneau annonce les fermes sans réponse et à relancer de la page');
		$this->assertEquals([TRUE, $this->minimum - 1], [$data->remindable > 0, $data->answers['reused']], 'le cas : des fermes à relancer, et des prix donnés avant la collecte');

		$body = $this->getBody($data);

		$this->assertEquals([TRUE, TRUE], [str_contains($body, '/quotation/community:remindCollect?id='), str_contains($body, 'data-ajax="/quotation/community:doCloseCollect"')], 'sous le seuil, le panneau propose de relancer, et de terminer quand même');

		$this->respond(1);

		$body = $this->getBody($this->open());

		$this->assertEquals([FALSE, TRUE], [str_contains($body, '/quotation/community:remindCollect?id='), str_contains($body, 'data-ajax="/quotation/community:doCloseCollect"')], 'au seuil, il n\'a plus qu\'à terminer');

	}

	public function testThePanelAsksFirstWhenNoEmailWasSent(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		// Sans build(), dispense des .t.php : la collecte du cas, dont l'e-mail n'est jamais parti
		Collect::model()->update($this->eCollect, ['requestedAt' => NULL]);

		$getMails = function(): array {
			$body = $this->getBody($this->open());
			return [str_contains($body, '/quotation/community:requestCollect?id='), str_contains($body, '/quotation/community:remindCollect?id=')];
		};

		$this->assertEquals([TRUE, FALSE], $getMails(), 'aucun prix ne sortira et les fermes n\'ont rien reçu : le panneau propose de leur écrire');

		$this->respond($this->minimum);

		$this->assertEquals([FALSE, FALSE], $getMails(), 'des prix sortiront : il n\'a plus qu\'à terminer');

	}

}
?>
