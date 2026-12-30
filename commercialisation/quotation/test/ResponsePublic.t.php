<?php
namespace quotation;

require_once __DIR__.'/ResponseRoute.t.php';

/**
 * La page publique d'une collecte, pour une ferme du réseau et pour une réponse sans compte : la collecte qu'elle nomme et
 * la réponse qui y a été donnée, la raison d'une grille vide, et ce que dit l'écran d'un envoi.
 *
 * Le décor est celui de `ResponseRouteTest` : le réseau G3, que F1 alimente.
 *
 * Lancement : dev/test package=quotation file=ResponsePublic
 */
class ResponsePublicTest extends ResponseRouteTest {

	/** Administrateur de F1, membre de G3. */
	const MEMBER = 'decor.f1.admin@example.org';

	const IDENTITY = ['name' => 'zzTest ferme sans compte', 'email' => 'zztest.sans.compte@example.org', 'legalCountry' => '75', 'legalPostcode' => '63450', 'organic' => \structure\Structure::NO, 'consent' => '1'];

	public function setUp(): void {

		parent::setUp();

		$this->seedGrid();
		$this->addProduction();
		$this->addProduction(fqn: 'arboriculture');

	}

	/** Une collecte de cette filière, ouverte ce jour, que `getPath()` et `getGrid()` prennent pour la leur. */
	private function openCollectOf(string $sector): Collect {

		$this->eCollect = CollectLib::open($this->getNetwork(), [
			'name' => 'zzTest '.$sector.' '.uniqid(),
			'endsAt' => date('Y-m-d', \Clock::shift('+10 days')),
			'organic' => Collect::ALL,
			'sectors' => [$this->getSectorBase($sector)['id']],
		]);

		$this->forgetMemoization();

		return $this->eCollect;

	}

	private function closeCollect(): void {

		CollectLib::close($this->eCollect);
		$this->forgetMemoization();

	}

	/** Un prix sur chacune des premières cotations de la collecte, par case. */
	private function getPrices(int $number, string $price = '3.5'): array {

		$prices = [];

		foreach($this->getGrid()->slice(0, $number) as $eQuotation) {
			$prices[$eQuotation['id'].'_'.Suggestion::PRIVATE] = $price;
		}

		$this->assertEquals($number, count($prices), 'la grille porte '.$number.' cotations');

		return $prices;

	}

	/** Une réponse sans compte à la collecte, des prix à l'identité, telle que la page l'enregistre. */
	private function answer(array $prices): Response {

		$eUser = new \user\User();

		$this->callRoute('POST', $this->getPath(':doPrices'), $eUser, [], ['price' => $prices] + $this->getForm($this->renderPage($eUser), 'doPrices'));

		[$action, $url] = $this->callRoute('POST', $this->getPath(':doStructure'), $eUser, [], self::IDENTITY + $this->getForm($this->renderPage($eUser, ['step' => 'structure']), 'doStructure'));

		$this->assertEquals([\RedirectAction::class, ResponseLib::SENT_NEW], [$action, $this->getQuery((string)$url)['sent'] ?? NULL], 'la réponse sans compte s\'enregistre, dite nouvelle');

		return Response::model()
			->select(['id', 'token'])
			->whereCommunity($this->getNetwork())
			->whereEmail(self::IDENTITY['email'])
			->sort(['id' => SORT_DESC])
			->get();

	}

	private function getQuery(string $url): array {

		parse_str((string)parse_url($url, PHP_URL_QUERY), $get);

		return $get;

	}

	/** La page de cette réponse par son lien personnel, dans cette collecte, avec ce que la page a préparé. */
	private function openResponse(Response $eResponse, Collect $eCollect, array $get = [], \user\User $eUser = new \user\User()): array {
		return $this->openPublic($this->getPath('/reponse/'.$eResponse['token']), $eUser, ['collect' => $eCollect['hash']] + $get);
	}

	private function sendResponse(Response $eResponse, Collect $eCollect, array $prices): array {
		return $this->callRoute('POST', $this->getPath(':doPrices'), new \user\User(), [], ['price' => $prices] + $this->getForm($this->openResponse($eResponse, $eCollect)[1], 'doPrices'));
	}

	private function getDay(?string $date): ?string {
		return ($date === NULL) ? NULL : substr($date, 0, 10);
	}

	/** Le titre de la page, sous le bandeau du réseau qui porte le `h1`. */
	private function getTitle(string $page): string {
		return preg_match('/<h2>(.*?)<\/h2>/s', $page, $match) ? $match[1] : '';
	}

	/** Le lien qui rouvre la grille depuis l'écran « Envoyé ». */
	private function hasGridLink(string $page, Response $eResponse, Collect $eCollect): bool {
		return str_contains($page, 'href="'.ResponseUi::withCollect(ResponseUi::urlResponse(\structure\CommunityLib::getByStructure($this->getNetwork()), $eResponse['token']), $eCollect).'"');
	}

	private function hasSignUp(string $page): bool {
		return str_contains($page, 'href="'.\Lime::getUrl().'/inscription/producteur"');
	}

	public function testTheHeadSaysWhenTheFarmAnswered(): void {

		CollectLib::delete($this->eCollect);

		$eCollectFruit = $this->openCollectOf(Sector::FRUIT);
		$eCollectVegetable = $this->openCollectOf(Sector::VEGETABLE);

		[$data, $page] = $this->openPublic($this->getPath(), $this->getUser(self::MEMBER));

		$this->assertEquals([\structure\FixtureLib::F1, NULL, $eCollectVegetable['name']], [$data->eStructureProducer['id'] ?? NULL, $data->answeredAt, $this->getTitle($page)], 'F1 n\'a pas répondu, et la page nomme la collecte');

		[$action, $data] = $this->sendPrices(self::MEMBER, $this->getPrices(2));

		$this->assertEquals([\ViewAction::class, \Clock::date()], [$action, $this->getDay($data->answeredAt ?? NULL)], 'son envoi change la tête aussitôt');
		$this->assertEquals(\Clock::date(), $this->getDay($this->openPublic($this->getPath(), $this->getUser(self::MEMBER))[0]->answeredAt), 'et la page le redit ensuite');

		$this->eCollect = $eCollectFruit;

		[$data, $page] = $this->openPublic($this->getPath(), $this->getUser(self::MEMBER));

		$this->assertEquals([NULL, $eCollectFruit['name']], [$data->answeredAt, $this->getTitle($page)], 'la collecte des fruits attend encore');

		$this->eCollect = $eCollectVegetable;

		[, $data] = $this->sendPrices(self::MEMBER, array_map(fn() => '', $this->getPrices(2)));

		$this->assertEquals([0, NULL], [$data->pricesSent, $data->answeredAt], 'tous ses prix retirés, F1 n\'a plus répondu');

	}

	public function testTheHeadSaysWhenTheResponseAnswered(): void {

		CollectLib::delete($this->eCollect);

		$eCollectFruit = $this->openCollectOf(Sector::FRUIT);
		$eCollectBoth = $this->openCollectOf(Sector::VEGETABLE, Sector::FRUIT);
		$eCollectVegetable = $this->openCollectOf(Sector::VEGETABLE);

		$this->assertEquals(NULL, $this->openPublic($this->getPath(), new \user\User())[0]->answeredAt, 'un visiteur n\'a pas répondu');

		$prices = $this->getPrices(2);
		$eResponse = $this->answer($prices);

		[$data, $page] = $this->openResponse($eResponse, $eCollectVegetable);

		$this->assertEquals([\Clock::date(), $eCollectVegetable['name']], [$this->getDay($data->answeredAt), $this->getTitle($page)], 'son lien dit sa réponse aux légumes');

		[$data, $page] = $this->openResponse($eResponse, $eCollectFruit);

		$this->assertEquals([NULL, $eCollectFruit['name']], [$data->answeredAt, $this->getTitle($page)], 'et rien aux fruits');

		$data = $this->openResponse($eResponse, $eCollectBoth)[0];

		$this->assertEquals([2, NULL], [count($data->prices), $data->answeredAt], 'ni à la collecte qui demande les mêmes légumes, où elle n\'a pas été envoyée');

		$this->sendResponse($eResponse, $eCollectVegetable, array_map(fn() => '', $prices));

		$data = $this->openResponse($eResponse, $eCollectVegetable, ['step' => 'done'])[0];

		$this->assertEquals([[], NULL], [$data->prices, $data->answeredAt], 'tous ses prix retirés, la réponse n\'en est plus une');

	}

	public function testAnEndedCollectKeepsItsName(): void {

		$eCollect = $this->openCollectOf(Sector::VEGETABLE);

		$this->closeCollect();

		// Une autre collecte reste ouverte, celle du décor, que la page ne doit pas nommer
		[$data, $page] = $this->openPublic($this->getPath(), new \user\User());

		$this->assertEquals([TRUE, NULL, $eCollect['name']], [$data->collectClosed, $data->answeredAt, $this->getTitle($page)], 'terminée, la collecte du lien garde son nom');
		$this->assertFalse(str_contains($page, ':doPrices"'), 'sans formulaire');

	}

	public function testANetworkWithoutCollect(): void {

		CollectLib::delete($this->eCollect);
		$this->forgetMemoization();

		[$data, $page] = $this->openPublic(substr($this->getPath('/'), 0, -1), new \user\User());

		$this->assertEquals([TRUE, NULL, ''], [$data->eCollect->empty(), $data->answeredAt, $this->getTitle($page)], 'sans collecte ouverte, la page n\'en nomme aucune');
		$this->assertFalse(str_contains($page, ':doPrices"'), 'et n\'a pas de formulaire');

	}

	/** Les filières désactivées, troisième raison, se jouent dans `ResponseStructure`. */
	public function testWhyNothingIsAsked(): void {

		$eQuotation = $this->createQuotationNetwork($this->getNetwork());

		$this->eCollect = CollectLib::open($this->getNetwork(), [
			'name' => 'zzTest viande',
			'description' => 'zzTest consigne',
			'endsAt' => date('Y-m-d', \Clock::shift('+10 days')),
			'organic' => Collect::ALL,
			'sectors' => [$eQuotation['sector']['id']],
		]);

		$this->forgetMemoization();

		$readers = ['un visiteur' => new \user\User(), 'F1' => $this->getUser(self::MEMBER)];

		foreach($readers as $reader => $eUser) {

			[$data, $page] = $this->openPublic($this->getPath(), $eUser);

			$this->assertEquals([NULL, TRUE], [$data->eCollect['missing'], str_contains($page, ':doPrices"')], 'le témoin : la collecte demande des prix à '.$reader);

		}

		QuotationLib::update(new Quotation(['id' => $eQuotation['id'], 'seasonMonths' => [(int)date('n', \Clock::shift('first day of +2 months'))]]), ['seasonMonths']);

		$this->forgetMemoization();
		$this->checkNothingAsked($readers, Collect::MISSING_SEASON);

		CommunityLib::updateExclusion($this->getNetwork(), ['quotation' => $eQuotation['id']], FALSE);

		$this->forgetMemoization();
		$this->checkNothingAsked($readers, Collect::MISSING_QUOTATION);

	}

	private function checkNothingAsked(array $readers, string $missing): void {

		foreach($readers as $reader => $eUser) {

			[$data, $page] = $this->openPublic($this->getPath(), $eUser);

			$this->assertEquals([$missing, 0], [$data->eCollect['missing'], $data->cQuotation->count()], $reader.' : la page sait pourquoi la grille est vide');
			$this->assertTrue(str_contains($page, 'zzTest consigne'), $reader.' : la consigne du réseau reste');
			$this->assertFalse(str_contains($page, ':doPrices"'), $reader.' : sans formulaire');

		}

	}

	public function testWhatASendingSays(): void {

		$prices = $this->getPrices(2);
		$eResponse = $this->answer($prices);

		[$data, $page] = $this->openResponse($eResponse, $this->eCollect, ['step' => 'done', 'sent' => ResponseLib::SENT_NEW]);

		$this->assertEquals([ResponseLib::SENT_NEW, 2], [$data->sent, count($data->prices)], 'un premier envoi');
		$this->assertTrue($this->hasGridLink($page, $eResponse, $this->eCollect), 'que la personne peut revoir');
		$this->assertTrue($this->hasSignUp($page), 'et un compte lui est proposé');
		$this->assertFalse($this->hasSignUp($this->openResponse($eResponse, $this->eCollect, ['step' => 'done', 'sent' => ResponseLib::SENT_NEW], $this->getUser(self::MEMBER))[1]), 'sauf si elle est connectée');

		[$action, $url] = $this->sendResponse($eResponse, $this->eCollect, array_map(fn() => '4', $prices));

		$this->assertEquals([\RedirectAction::class, ResponseLib::SENT_CORRECTED], [$action, $this->getQuery((string)$url)['sent'] ?? NULL], 'le second envoi se dit une correction');

		[$data, $page] = $this->openResponse($eResponse, $this->eCollect, ['step' => 'done', 'sent' => ResponseLib::SENT_CORRECTED]);

		$this->assertEquals([ResponseLib::SENT_CORRECTED, FALSE], [$data->sent, $this->hasSignUp($page)], 'sans proposer de nouveau un compte');
		$this->assertEquals(ResponseLib::SENT_NEW, $this->openResponse($eResponse, $this->eCollect, ['step' => 'done', 'sent' => ResponseLib::SENT_SHARED])[0]->sent, 'une réponse sans compte ne se dit jamais partagée');

		$this->closeCollect();

		[$data, $page] = $this->openResponse($eResponse, $this->eCollect, ['step' => 'done']);

		$this->assertEquals([2, \Clock::date()], [count($data->prices), $this->getDay($data->answeredAt)], 'terminée, la collecte garde la réponse');
		$this->assertFalse($this->hasGridLink($page, $eResponse, $this->eCollect), 'que plus rien ne corrige');

	}

	/** Répondre à une seconde collecte est un premier envoi, même quand la réponse a déjà un lien. */
	public function testAFirstSendingInEachCollect(): void {

		CollectLib::delete($this->eCollect);

		$eCollectVegetable = $this->openCollectOf(Sector::VEGETABLE);
		$eResponse = $this->answer($this->getPrices(2));

		$eCollectFruit = $this->openCollectOf(Sector::FRUIT);

		$url = (string)$this->sendResponse($eResponse, $eCollectFruit, $this->getPrices(1))[1];

		$this->assertEquals([ResponseLib::SENT_NEW, $eCollectFruit['hash']], [$this->getQuery($url)['sent'] ?? NULL, $this->getQuery($url)['collect'] ?? NULL], 'les fruits reçoivent une réponse nouvelle');
		$this->assertEquals(ResponseLib::SENT_CORRECTED, $this->getQuery((string)$this->sendResponse($eResponse, $eCollectFruit, $this->getPrices(1, '5'))[1])['sent'] ?? NULL, 'puis une correction');
		$this->assertTrue($this->openResponse($eResponse, $eCollectVegetable)[0]->answeredAt !== NULL, 'et les légumes gardent la leur');

	}

	public function testTheNameOfTheCollectIsEscaped(): void {

		CollectLib::update(new Collect(['id' => $this->eCollect['id'], 'name' => 'zzTest <b>nom</b>']), ['name']);

		$this->assertEquals('zzTest &lt;b&gt;nom&lt;/b&gt;', $this->getTitle($this->openPublic($this->getPath(), new \user\User())[1]), 'le nom de la collecte s\'affiche tel quel');

	}

}
?>
