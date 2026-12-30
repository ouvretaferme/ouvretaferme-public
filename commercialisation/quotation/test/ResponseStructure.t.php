<?php
namespace quotation;

/**
 * La page commune d'une collecte ouverte, ouverte par le compte d'une ferme que la collecte demande.
 *
 * La page lui rend la grille entière de la collecte, préremplie de ses prix en cours, et l'envoi les
 * enregistre sur la ferme, par le chemin de sa page de prix, sans créer de réponse sans compte qui la
 * compterait deux fois.
 *
 * Ce que le test tient : la grille est celle de la ferme et ne reprend pas un prix périmé, l'envoi
 * écrit sur la ferme et la dit répondue, une ferme postée que la page ne résout pas pour ce compte
 * n'obtient rien, et son gestionnaire lit pourquoi. Un visiteur sans compte, comme le compte d'une ferme
 * que la collecte n'attend pas, garde la saisie sans compte. Une filière que le réseau a désactivée n'est
 * demandée ni à la ferme ni au visiteur, et quand il les a toutes désactivées la page ne demande plus
 * rien. Sur sa page de prix, l'envoi de la ferme retire de la carte du réseau la collecte qui l'attendait.
 *
 * Le décor est celui de `ResponseRouteTest` : le réseau G3, que F1 alimente par le rattachement de
 * son administrateur. La production cotée de F1 se pose dans la transaction, et le cas qui veut F1 sans
 * elle retire dans la transaction celles que la base lui donne. La grille se pose aussi dans la
 * transaction : sept légumes et un fruit de saison toute l'année, au référentiel de Ouvretaferme
 * (`QuotationBaseFixture`), pour que la grille de F1 porte sept cotations quel que soit le mois.
 *
 * Lancement : dev/test package=quotation file=ResponseStructure
 */
class ResponseStructureTest extends ResponseRouteTest {

	/** Administrateur de F1, qui l'a rattachée à G3 en transmettant ses prix. */
	const MEMBER = 'decor.f1.admin@example.org';

	/** Administrateur de F4, que rien ne rattache à G3. */
	const OUTSIDER = 'decor.f4.admin@example.org';

	public function setUp(): void {

		parent::setUp();

		$this->seedGrid();

	}

	/**
	 * Six prix en cours sur la grille de la collecte, par la saisie de la page de la ferme, et un prix
	 * périmé sur la septième cotation. Rend [la grille, les prix en cours, la clé du prix périmé].
	 *
	 * @return array{0: \Collection, 1: array, 2: string}
	 */
	private function addPrices(): array {

		$eStructureProducer = $this->getFarm();
		$cQuotation = $this->getGrid();

		if($this->assertDecorPresent($cQuotation->count() >= 7, 'la grille de F1 sur la collecte porte au moins sept cotations') === FALSE) {
			return [$cQuotation, [], ''];
		}

		$prices = [];

		foreach($cQuotation->slice(0, 6) as $eQuotation) {
			$prices[$eQuotation['id'].'_'.Suggestion::PRIVATE] = '3.5';
		}

		SuggestionLib::updateFromInput($eStructureProducer, ['price' => $prices]);

		$eQuotationExpired = $cQuotation->slice(6, 1)->first();

		// Sans build() : un prix périmé ne se saisit pas, il le devient. La grille de la collecte ne le reprend pas, là où
		// la page de prix de la ferme le garde dans son champ.
		SuggestionLib::create(new Suggestion([
			'structure' => $eStructureProducer,
			'quotation' => $eQuotationExpired,
			'type' => Suggestion::PRIVATE,
			'price' => 4.0,
			'startsAt' => date('Y-m-d', \Clock::shift('-200 days')),
			'endsAt' => date('Y-m-d', \Clock::shift('-10 days')),
			// Un prix écrit après sa fin se lirait clos par une correction, pas périmé (`SuggestionLib::isClosedByCorrection()`)
			'updatedAt' => date('Y-m-d H:i:s', \Clock::shift('-200 days')),
		]));

		$this->forgetMemoization();

		return [$cQuotation, array_map(fn(string $price) => (float)$price, $prices), $eQuotationExpired['id'].'_'.Suggestion::PRIVATE];

	}

	public function testGridIsTheFarmPrefilled(): void {

		if($this->addProduction() === FALSE) {
			return;
		}

		[$cQuotation, $prices, $expired] = $this->addPrices();

		if($prices === []) {
			return;
		}

		[$action, $data] = $this->callRoute('GET', $this->getPath(), $this->getUser(self::MEMBER));

		if($this->assertEquals(\ViewAction::class, $action, 'la page s\'affiche') === FALSE) {
			return;
		}

		$this->assertEquals(\structure\FixtureLib::F1, $data->eStructureProducer['id'], 'la page saisit pour F1');
		$this->assertEquals($cQuotation->getIds(), $data->cQuotation->getIds(), 'la grille est celle de la collecte');
		$this->assertTrue(in_array($this->getSectorBase(Sector::FRUIT)['id'], $data->cQuotation->getColumnCollection('sector')->getIds(), TRUE), 'avec les fruits, dont F1 n\'a pas d\'atelier');

		ksort($prices);
		$shown = $data->prices;
		ksort($shown);

		$this->assertEquals($prices, $shown, 'les six prix en cours sont repris');
		$this->assertFalse(array_key_exists($expired, $data->prices), 'le prix périmé ne l\'est pas');
		$this->assertFalse($data->showJoin, 'aucune carte d\'adhésion');

	}

	public function testSendWritesTheFarm(): void {

		if($this->addProduction() === FALSE) {
			return;
		}

		[$cQuotation, $prices] = $this->addPrices();

		if($prices === []) {
			return;
		}

		$responses = $this->countResponses();

		$keys = array_keys($prices);

		$posted = [];

		foreach($cQuotation as $eQuotation) {
			$posted[$eQuotation['id'].'_'.Suggestion::PRIVATE] = $prices[$eQuotation['id'].'_'.Suggestion::PRIVATE] ?? '';
			$posted[$eQuotation['id'].'_'.Suggestion::PRO] = '';
		}

		// Une correction, un prix vidé, et un prix hors de la grille que la page ne doit pas écrire.
		$posted[$keys[0]] = '4.2';
		$posted[$keys[1]] = '';

		// Une cotation de base que la grille ne porte pas : de saison le seul mois suivant
		$eQuotationOutside = $this->createQuotationBase('zzTest cotation hors de la grille', [(int)\Clock::format('n') % 12 + 1]);

		$posted[$eQuotationOutside['id'].'_'.Suggestion::PRIVATE] = '9';

		[$action] = $this->callRoute('POST', $this->getPath(':doPrices'), $this->getUser(self::MEMBER), [], $this->getCollectPost() + [
			'structure' => \structure\FixtureLib::F1,
			'price' => $posted,
		]);

		$this->assertEquals(\ViewAction::class, $action, 'l\'envoi rend le message qui remplace la grille');

		$expected = $prices;
		$expected[$keys[0]] = 4.2;
		unset($expected[$keys[1]]);
		ksort($expected);

		$this->assertEquals($expected, $this->getOpenPrices(), 'les prix de F1 sont ceux de la grille, corrigé et vidé compris, et rien hors d\'elle');
		$this->assertEquals($responses, $this->countResponses(), 'aucune réponse sans compte n\'est créée');

		$eSubmission = Submission::model()
			->select(['confirmedBy'])
			->whereStructure(\structure\FixtureLib::F1)
			->whereConfirmedAt(\Clock::date())
			->whereQuotation(NULL)
			->get();

		$this->assertEquals($this->getUser(self::MEMBER)['id'], $eSubmission->empty() ? NULL : $eSubmission['confirmedBy']['id'], 'la confirmation de F1 est écrite par son administrateur');

		$cCollect = new \Collection([$this->eCollect['id'] => CollectLib::getByIdForCommunity($this->getNetwork(), $this->eCollect['id'])]);

		CollectLib::fillAnswersUser($cCollect, CollectLib::getStructuresUser($this->getNetwork(), $this->getUser(self::MEMBER)));

		$this->assertEquals(1, $cCollect->first()['userAnswers']['answered'], 'la collecte dit F1 répondue');

		[$action, $url] = $this->callRoute('POST', $this->getPath(':doStructure'), $this->getUser(self::MEMBER), [], $this->getCollectPost());

		$this->assertEquals(\RedirectAction::class, $action, 'l\'étape de l\'identité renvoie à la grille');
		$this->assertTrue(str_contains((string)$url, 'step=prices'), 'à la grille et non à l\'identité');
		$this->assertEquals($responses, $this->countResponses(), 'toujours aucune réponse');

	}

	/** La grille d'une collecte ne montre pas un prix périmé : la ferme n'a rien effacé en y laissant la case vide. */
	public function testSendLeavesTheExpiredPrice(): void {

		if($this->addProduction() === FALSE) {
			return;
		}

		[, $prices, $expired] = $this->addPrices();

		if($prices === []) {
			return;
		}

		$state = $this->getState($expired);

		if($this->assertEquals('expired', $state['state'] ?? NULL, 'la page de prix de F1 dit le prix périmé') === FALSE) {
			return;
		}

		$this->sendGrid($prices);

		$this->assertEquals($state, $this->getState($expired), 'elle le dit encore, au même montant et du même âge');

	}

	/** Donné puis effacé par la collecte le même jour, un prix se supprime : le périmé reviendrait sur la page de prix. */
	public function testPriceEmptiedTheSameDayDoesNotUncoverTheExpiredOne(): void {

		if($this->addProduction() === FALSE) {
			return;
		}

		[, $prices, $expired] = $this->addPrices();

		if($prices === []) {
			return;
		}

		$this->sendGrid([$expired => 4.2] + $prices);

		if($this->assertEquals('valid', $this->getState($expired)['state'] ?? NULL, 'le prix donné à la collecte est en cours') === FALSE) {
			return;
		}

		$this->sendGrid($prices);

		$this->assertEquals(NULL, $this->getState($expired), 'effacé, la page de prix de F1 n\'en dit plus rien');

		$this->sendGrid($prices);

		ksort($prices);

		$this->assertEquals($prices, $this->getOpenPrices(), 'un envoi de plus ne le rouvre pas');

	}

	/** Envoie la grille de la collecte, vide partout où `$prices` ne dit rien. */
	private function sendGrid(array $prices): void {

		$posted = array_map(fn(float $price) => (string)$price, $prices);

		foreach($this->getGrid() as $eQuotation) {
			$posted += [$eQuotation['id'].'_'.Suggestion::PRIVATE => '', $eQuotation['id'].'_'.Suggestion::PRO => ''];
		}

		[$action] = $this->callRoute('POST', $this->getPath(':doPrices'), $this->getUser(self::MEMBER), [], $this->getCollectPost() + [
			'structure' => \structure\FixtureLib::F1,
			'price' => $posted,
		]);

		$this->assertEquals(\ViewAction::class, $action, 'l\'envoi est reçu');

	}

	/** Ce que la page de prix de F1 dit d'une case. */
	private function getState(string $key): ?array {
		return SuggestionLib::getByStructure($this->getFarm())[(int)$key]['statePrivate'];
	}

	/**
	 * Le réseau demande deux prix : la ferme qui en donne deux est enregistrée, comme une réponse sans compte, et ne lit
	 * pas pour autant les prix des autres, qu'ouvrent cinq prix.
	 */
	public function testTheNetworkSetsTheMinimum(): void {

		if($this->addProduction() === FALSE) {
			return;
		}

		$this->removePrices();

		\structure\FeatureLib::updateFeature($this->getFarm(), 'hasQuotation', FALSE);

		$eCommunity = \structure\CommunityLib::getByStructure($this->getNetwork());
		$eCommunity['quotationResponseMinimum'] = 2;

		\structure\CommunityLib::update($eCommunity, ['quotationResponseMinimum']);

		$this->forgetMemoization();

		$cQuotation = $this->getGrid();

		if($this->assertDecorPresent($cQuotation->count() >= QuotationSetting::MINIMUM_PRICES, 'la grille de la collecte porte au moins cinq cotations') === FALSE) {
			return;
		}

		foreach([1 => FALSE, 2 => FALSE, QuotationSetting::MINIMUM_PRICES => TRUE] as $number => $entered) {

			$prices = [];

			foreach($cQuotation->slice(0, $number) as $eQuotation) {
				$prices[$eQuotation['id'].'_'.Suggestion::PRIVATE] = '3.5';
			}

			[$action, $detail] = $this->callRoute('POST', $this->getPath(':doPrices'), $this->getUser(self::MEMBER), [], $this->getCollectPost() + [
				'structure' => \structure\FixtureLib::F1,
				'price' => $prices,
			]);

			if($number === 1) {
				$this->assertEquals(\FailAction::class, $action, 'un seul prix : refusé');
				$this->assertTrue(str_contains(json_encode($detail), 'Response::prices.minimum'), 'par le minimum du réseau : '.json_encode($detail));
				$this->assertEquals([], $this->getOpenPrices(), 'et rien ne s\'écrit');
			} else {
				$this->assertEquals(\ViewAction::class, $action, $number.' prix : enregistrés');
				$this->assertEquals($number, count($this->getOpenPrices()), $number.' prix : en cours sur la ferme');
			}

			$this->assertEquals($entered, \structure\Feature::model()->whereStructure(\structure\FixtureLib::F1)->whereHasQuotation(TRUE)->exists(), $number.' prix : la ferme '.($entered ? 'entre' : 'n\'entre pas').' dans les relevés de prix');

			$this->forgetMemoization();

		}

	}

	/** Restée sans ses prix, la réponse se retrouverait au nouvel envoi, qui la dirait enregistrée. */
	public function testARefusedPriceLeavesNoResponse(): void {

		$cQuotation = ResponseLib::getQuotations($this->getNetwork(), new Response(), CollectLib::getByIdForCommunity($this->getNetwork(), $this->eCollect['id']));

		if($this->assertDecorPresent($cQuotation->notEmpty(), 'la grille de la collecte porte une cotation') === FALSE) {
			return;
		}

		$responses = $this->countResponses();
		$key = $cQuotation->first()['id'].'_'.Suggestion::PRIVATE;

		$post = $this->getCollectPost() + [
			'name' => 'zzTest réponse sans prix',
			'email' => 'zztest.sans.prix@example.org',
			'legalCountry' => \user\UserSetting::FR,
			'legalPostcode' => '63000',
			'organic' => \structure\Structure::NO,
			'consent' => 1,
		];

		ResponseLib::setPending($this->getNetwork(), $cQuotation, ['price' => [$key => 'abc']]);

		[$action] = $this->callRoute('POST', $this->getPath(':doStructure'), new \user\User(), [], $post);

		$this->assertEquals(\FailAction::class, $action, 'le prix en attente est refusé');
		$this->assertEquals($responses, $this->countResponses(), 'aucune réponse ne reste sans ses prix');

		ResponseLib::setPending($this->getNetwork(), $cQuotation, ['price' => [$key => '3.5']]);

		[$action, $url] = $this->callRoute('POST', $this->getPath(':doStructure'), new \user\User(), [], $post);

		$this->assertEquals(\RedirectAction::class, $action, 'le même envoi avec un prix lisible est accepté');
		$this->assertTrue(str_contains((string)$url, 'step=done'), 'et mène à la fin');
		$this->assertEquals($responses + 1, $this->countResponses(), 'avec sa réponse');

	}

	public function testForgedStructureDoesNothing(): void {

		if($this->addProduction() === FALSE) {
			return;
		}

		[$cQuotation, $prices] = $this->addPrices();

		if($prices === []) {
			return;
		}

		$before = $this->getOpenPrices();
		$responses = $this->countResponses();

		$posted = ['price' => [$cQuotation->first()['id'].'_'.Suggestion::PRIVATE => '7']] + $this->getCollectPost();

		foreach([
			'une ferme dont le compte n\'est pas membre' => [$this->getUser(self::MEMBER), \structure\FixtureLib::F2],
			'aucune ferme, pour un compte qui saisit pour F1' => [$this->getUser(self::MEMBER), NULL],
			'F1 postée sans compte' => [new \user\User(), \structure\FixtureLib::F1],
			'F1 postée par le compte d\'une autre ferme' => [$this->getUser(self::OUTSIDER), \structure\FixtureLib::F1],
		] as $case => [$eUser, $structure]) {

			[$action] = $this->callRoute('POST', $this->getPath(':doPrices'), $eUser, [], ($structure === NULL) ? $posted : $posted + ['structure' => $structure]);

			$this->assertEquals(\NotExpectedAction::class, $action, $case.' est refusée');

		}

		// Rien ne sépare en base une ferme qui n'a jamais été du réseau d'une ferme qui s'en est détachée : qui la gère
		// lit que son compte ne répond pas pour elle, et n'écrit rien.
		$this->assertEquals(
			[\FailAction::class, 'quotation\Response::structureChanged'],
			$this->callRoute('POST', $this->getPath(':doPrices'), $this->getUser(self::OUTSIDER), [], $posted + ['structure' => \structure\FixtureLib::F4]),
			'une ferme que rien ne rattache au réseau, postée par qui la gère'
		);

		$this->assertEquals($before, $this->getOpenPrices(), 'aucun prix de F1 n\'a changé');
		$this->assertEquals($responses, $this->countResponses(), 'aucune réponse n\'est créée');
		$this->assertEquals([], ResponseLib::getPending($this->getNetwork()), 'aucun prix n\'attend en session');

	}

	/**
	 * F1 est détachée du réseau pendant que sa grille est à l'écran : son administrateur lit que ses prix ne sont pas
	 * enregistrés, l'envoi ne la rattachant pas sans le lui avoir dit, et les autres comptes gardent l'erreur. La cause
	 * retirée, le même envoi s'enregistre.
	 */
	public function testFarmNoLongerAnswers(): void {

		if($this->addProduction() === FALSE) {
			return;
		}

		[, $prices] = $this->addPrices();

		if($prices === []) {
			return;
		}

		$key = array_key_first($prices);
		$posted = $this->getCollectPost() + ['structure' => \structure\FixtureLib::F1, 'sharing' => CollectLib::SHARING_ACTIVE, 'price' => [$key => '7.5'] + $prices];

		$play = fn(\user\User $eUser): array => $this->callRoute('POST', $this->getPath(':doPrices'), $eUser, [], $posted);

		$before = $this->getOpenPrices();
		$responses = $this->countResponses();

		\structure\AffiliationLib::deleteByStructures($this->getFarm(), $this->getNetwork());
		$this->forgetMemoization();

		$this->assertEquals([\FailAction::class, 'Response::structureChanged'], $play($this->getUser(self::MEMBER)), 'l\'envoi dit que la page ne répond plus pour F1');

		foreach(['un visiteur sans compte' => new \user\User(), 'le compte d\'une autre ferme' => $this->getUser(self::OUTSIDER)] as $who => $eUser) {
			$this->assertEquals([\NotExpectedAction::class, NULL], $play($eUser), $who.' garde l\'erreur');
		}

		$this->assertEquals($before, $this->getOpenPrices(), 'aucun prix de F1 n\'a changé');
		$this->assertEquals($responses, $this->countResponses(), 'aucune réponse n\'est créée');
		$this->assertFalse(\structure\AffiliationLib::isAffiliated($this->getFarm(), $this->getNetwork()), 'et F1 reste hors du réseau');

		\structure\AffiliationLib::create(new \structure\Affiliation([
			'user' => $this->getUser(self::MEMBER),
			'structureProducer' => $this->getFarm(),
			'structureCommunity' => $this->getNetwork(),
		]));

		$this->forgetMemoization();

		$this->assertTrue(AlertUi::getError('Response::structureChanged', []) !== NULL, 'le refus a son message');

		// L'accord au partage de ses données ne se demande plus à une ferme qui envoie ses prix elle-même
		$this->updateConsent(\structure\FixtureLib::F1, NULL);
		$this->forgetMemoization();

		$this->assertEquals(\ViewAction::class, $play($this->getUser(self::MEMBER))[0], 'F1 répond de nouveau, même sans partager ses données : le même envoi passe');
		$this->assertEquals(7.5, $this->getOpenPrices()[$key] ?? NULL, 'et s\'enregistre');

	}

	/**
	 * Le réseau éteint ses relevés pendant que la grille est à l'écran : l'envoi des prix le dit, à qui répond depuis une
	 * vraie collecte de ce réseau. Tout le reste de la page est introuvable, comme avant.
	 */
	public function testDisabledWhileTyping(): void {

		$cQuotation = ResponseLib::getQuotations($this->getNetwork(), new Response(), CollectLib::getByIdForCommunity($this->getNetwork(), $this->eCollect['id']));

		$prices = [];

		foreach($cQuotation as $eQuotation) {
			$prices[$eQuotation['id'].'_'.Suggestion::PRIVATE] = '3';
		}

		$play = fn(string $name, array $input): array => $this->callRoute('POST', $this->getPath(':'.$name), new \user\User(), [], $input);

		$responses = $this->countResponses();

		\structure\FeatureLib::updateFeature($this->getNetwork(), 'hasQuotation', FALSE);
		$this->forgetMemoization();

		$this->assertEquals([\FailAction::class, 'quotation\Response::disabled'], $play('doPrices', $this->getCollectPost() + ['price' => $prices]), 'l\'envoi des prix dit que les relevés sont désactivés');
		$this->assertTrue(AlertUi::getError('Response::disabled', []) !== NULL, 'le refus a son message');

		foreach([
			'une collecte inconnue' => ['doPrices', ['collect' => 'zzzzz', 'price' => $prices]],
			'aucune collecte' => ['doPrices', ['price' => $prices]],
			'l\'identité' => ['doStructure', $this->getCollectPost()],
			'l\'adhésion' => ['doJoin', $this->getCollectPost()],
		] as $case => [$name, $input]) {

			$action = $play($name, $input)[0];
			$this->assertEquals([\ViewAction::class, '/error:404'], [$action, $this->viewPath], $name.', '.$case.' : la page est introuvable');

		}

		$action = $this->callRoute('GET', $this->getPath(), new \user\User())[0];
		$this->assertEquals([\ViewAction::class, '/error:404'], [$action, $this->viewPath], 'le lien de la collecte aussi');

		$this->assertEquals($responses, $this->countResponses(), 'aucune réponse n\'est créée');
		$this->assertEquals([], ResponseLib::getPending($this->getNetwork()), 'aucun prix n\'attend en session');

		\structure\FeatureLib::updateFeature($this->getNetwork(), 'hasQuotation', TRUE);
		$this->forgetMemoization();

		[$action, $url] = $play('doPrices', $this->getCollectPost() + ['price' => $prices]);
		$this->assertEquals([\RedirectAction::class, TRUE], [$action, str_contains((string)$url, 'step=structure')], 'rallumés, le même envoi passe à l\'étape suivante');

	}

	/**
	 * F1 ne suit que les légumes et la collecte ne demande que des fruits : la grille est celle du réseau, et le prix
	 * que F1 y met la dit répondue.
	 */
	public function testSectorNotFollowedIsAsked(): void {

		if($this->addProduction() === FALSE) {
			return;
		}

		$eSectorFruit = $this->getSectorBase(Sector::FRUIT);

		SuggestionLib::updateSectors($this->getFarm(), ['sector' => [$this->getSectorBase(Sector::VEGETABLE)['id']]]);

		$fw = new \FailWatch();

		$eCollectSector = new CollectSector(['collect' => $this->eCollect]);
		$eCollectSector->build(CollectSectorLib::getPropertiesCreate(), ['sector' => $eSectorFruit['id']]);

		if($this->assertDecorPresent($fw->ok(), 'la collecte se borne aux fruits ('.json_encode($fw->get()).')') === FALSE) {
			return;
		}

		CollectSectorLib::create($eCollectSector);

		$this->forgetMemoization();

		if($this->assertDecorPresent(in_array($eSectorFruit['id'], array_keys(FollowLib::getByStructure($this->getFarm())), TRUE) === FALSE, 'F1 ne suit pas les fruits') === FALSE) {
			return;
		}

		$eUser = $this->getUser(self::MEMBER);
		$form = $this->getForm($this->renderPage($eUser), 'doPrices');

		$this->assertEquals([$eSectorFruit['id']], $this->getSectorsAsked($eUser), 'seuls les fruits sont demandés');
		$this->assertEquals((string)\structure\FixtureLib::F1, $form['structure'] ?? NULL, 'à F1');

		$key = $this->getGrid()->first()['id'].'_'.Suggestion::PRIVATE;

		[$action] = $this->callRoute('POST', $this->getPath(':doPrices'), $eUser, [], ['price' => [$key => '6']] + $form);

		$this->assertEquals(\ViewAction::class, $action, 'l\'envoi passe');
		$this->assertEquals([$key => 6.0], $this->getOpenPrices(), 'le prix du fruit est sur F1');

		$cCollect = new \Collection([$this->eCollect['id'] => CollectLib::getByIdForCommunity($this->getNetwork(), $this->eCollect['id'])]);

		CollectLib::fillAnswersUser($cCollect, CollectLib::getStructuresUser($this->getNetwork(), $eUser));

		$this->assertEquals(1, $cCollect->first()['userAnswers']['answered'], 'et la collecte dit F1 répondue');

	}

	/**
	 * Le compte de F1 rattache aussi F2, qu'il administre : la page commune vise la ferme de la carte
	 * de la collecte (`getStructureOwn()` puis `getStructureInput()`), et le lecteur en choisit une autre.
	 */
	public function testSeveralFarms(): void {

		if($this->addProduction() === FALSE or $this->addProduction(\structure\FixtureLib::F2) === FALSE) {
			return;
		}

		$eUser = $this->getUser(self::MEMBER);
		$eStructureSecond = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		\structure\RoleLib::deleteCache($eStructureSecond);

		\structure\MemberLib::create(new \structure\Member([
			'user' => $eUser,
			'structure' => $eStructureSecond,
			'role' => \structure\RoleLib::getOne($eStructureSecond, 'admin'),
			'status' => \structure\Member::IN,
		]));

		$fw = new \FailWatch();

		\structure\AffiliationLib::create(new \structure\Affiliation([
			'user' => $eUser,
			'structureProducer' => $eStructureSecond,
			'structureCommunity' => $this->getNetwork(),
			'contributesQuotation' => TRUE,
		]));

		if($this->assertDecorPresent($fw->ok(), 'F2 est rattachée par le compte de F1 ('.json_encode($fw->get()).')') === FALSE) {
			return;
		}

		$this->updateConsent(\structure\FixtureLib::F2, TRUE);

		$this->forgetMemoization();

		if($this->assertDecorPresent(
			strcmp($this->getFarm()['name'], \structure\StructureLib::getById(\structure\FixtureLib::F2)['name']) < 0,
			'F1 vient avant F2 par nom'
		) === FALSE) {
			return;
		}

		$this->assertEquals([\structure\FixtureLib::F1, \structure\FixtureLib::F1], $this->getResolved($eUser), 'sans réponse, la première par nom, comme la carte');

		SuggestionLib::updateGrid($eStructureSecond, $this->getGrid(), ['price' => [$this->getGrid()->first()['id'].'_'.Suggestion::PRIVATE => '3.5']], 1);
		SubmissionLib::confirm($eStructureSecond, SuggestionLib::getByStructure($eStructureSecond));

		$this->forgetMemoization();

		$this->assertEquals([\structure\FixtureLib::F2, \structure\FixtureLib::F2], $this->getResolved($eUser), 'la ferme qui a répondu d\'abord, comme la carte');

		$page = $this->renderPage($eUser, ['structure' => (string)\structure\FixtureLib::F1]);

		$this->assertEquals((string)\structure\FixtureLib::F1, $this->getForm($page, 'doPrices')['structure'] ?? NULL, 'le lecteur choisit F1');

		foreach([\structure\FixtureLib::F1, \structure\FixtureLib::F2] as $structure) {
			$this->assertTrue(str_contains($page, '?structure='.$structure.'"'), 'la page mène à la ferme '.$structure);
		}

		// La grille de F1 était à l'écran quand F2 a répondu : ses prix s'écrivent sur F1, et sur elle seule.
		$key = $this->getGrid()->first()['id'].'_'.Suggestion::PRIVATE;
		$pricesSecond = $this->getOpenPrices(\structure\FixtureLib::F2);

		[$action] = $this->callRoute('POST', $this->getPath(':doPrices'), $eUser, [], ['price' => [$key => '7']] + $this->getForm($page, 'doPrices'));

		$this->assertEquals(\ViewAction::class, $action, 'l\'envoi de la grille de F1 passe');
		$this->assertEquals([$key => 7.0], $this->getOpenPrices(), 'F1 a son prix');
		$this->assertEquals($pricesSecond, $this->getOpenPrices(\structure\FixtureLib::F2), 'et F2 garde les siens');

	}

	/**
	 * [la ferme que résout la page commune, celle de la carte de la collecte], calculée comme
	 * `community.p.php`.
	 */
	private function getResolved(\user\User $eUser): array {

		// `manageable` est le droit du compte connecté, lu sur ses adhésions (`getStructuresUser()`).
		\user\ConnectionLib::setOnline($eUser);
		$this->forgetMemoization();

		$eCollect = CollectLib::getByIdForCommunity($this->getNetwork(), $this->eCollect['id']);
		[$cStructureResponse] = CollectLib::getStructuresResponse($this->getNetwork(), $eUser, $eCollect);
		$eStructureResponse = CollectLib::getStructureResponse($cStructureResponse);

		$eCollectCard = CollectLib::getByIdForCommunity($this->getNetwork(), $this->eCollect['id']);
		$cCollect = new \Collection([$eCollectCard['id'] => $eCollectCard]);

		CollectLib::fillAnswersUser($cCollect, CollectLib::getStructuresUser($this->getNetwork(), $eUser, $cCollect));

		$eCollectCard['eStructureOwn'] = CollectLib::getStructureOwn($eCollectCard);

		return [$eStructureResponse->empty() ? NULL : $eStructureResponse['id'], CollectLib::getStructureInput($eCollectCard)['id'] ?? NULL];

	}

	/**
	 * La collecte du décor porte sur toutes les filières, donc n'en nomme aucune : seule l'exclusion du
	 * réseau dit que l'une d'elles est désactivée.
	 */
	public function testDisabledSectorIsNotAsked(): void {

		if($this->addProduction() === FALSE) {
			return;
		}

		$eSector = $this->getSectorBase(Sector::VEGETABLE);

		$readers = [
			'un visiteur sans compte' => new \user\User(),
			'l\'administrateur de F1' => $this->getUser(self::MEMBER),
		];

		foreach($readers as $reader => $eUser) {
			$this->assertTrue(in_array($eSector['id'], $this->getSectorsAsked($eUser), TRUE), 'le témoin : les légumes sont demandés à '.$reader);
		}

		SectorLib::disable($this->getNetwork(), $eSector);

		$sectors = $this->getSectorsAsked($readers['un visiteur sans compte']);

		$this->assertFalse(in_array($eSector['id'], $sectors, TRUE), 'désactivés par le réseau, ils ne sont plus demandés au visiteur');
		$this->assertTrue(in_array($this->getSectorBase(Sector::FRUIT)['id'], $sectors, TRUE), 'et les fruits le restent');
		$this->assertFalse(in_array($eSector['id'], $this->getSectorsAsked($readers['l\'administrateur de F1']), TRUE), 'ni à F1');

	}

	/**
	 * Le réseau désactive ses filières une à une pendant que sa collecte est ouverte. Tant qu'il en reste
	 * une, la page demande des prix. Après la dernière elle n'a plus de formulaire et sait pourquoi, pour
	 * un visiteur comme pour le compte de F1.
	 */
	public function testNoSectorLeftAsksNothing(): void {

		if($this->addProduction() === FALSE) {
			return;
		}

		$cSector = SectorLib::getEnabled(SectorLib::getByCommunity($this->getNetwork()));
		$eSectorLast = $this->getSectorBase(Sector::FRUIT);

		if($this->assertDecorPresent(
			$cSector->find(fn(Sector $eSector) => $eSector['community']->notEmpty())->empty() and $cSector->offsetExists($eSectorLast['id']),
			'le réseau n\'a que les filières de Ouvretaferme, fruits compris'
		) === FALSE) {
			return;
		}

		foreach($cSector as $eSector) {

			if($eSector->is($eSectorLast) === FALSE) {
				SectorLib::disable($this->getNetwork(), $eSector);
			}

		}

		// L'adresse est absolue, sur le domaine des réseaux.
		$form = '/data-ajax-form="[^"]*\/releves-de-prix:doPrices"/';

		$readers = [
			'un visiteur sans compte' => new \user\User(),
			'l\'administrateur de F1' => $this->getUser(self::MEMBER),
		];

		foreach($readers as $reader => $eUser) {

			[$data, $page] = $this->openPublic($this->getPath(), $eUser);

			$this->assertEquals([1, NULL], [preg_match($form, $page), $data->eCollect['missing']], 'le témoin : les fruits restent demandés à '.$reader);

		}

		SectorLib::disable($this->getNetwork(), $eSectorLast);

		foreach($readers as $reader => $eUser) {

			[$data, $page] = $this->openPublic($this->getPath(), $eUser);

			$this->assertEquals([0, Collect::MISSING_SECTOR], [preg_match($form, $page), $data->eCollect['missing']], 'sans filière, aucun formulaire pour '.$reader);

		}

	}

	/** Les filières des cotations que la page de la collecte demande à ce lecteur. */
	private function getSectorsAsked(\user\User $eUser): array {

		[$action, $data] = $this->callRoute('GET', $this->getPath(), $eUser);

		if($this->assertEquals(\ViewAction::class, $action, 'la page de la collecte s\'ouvre') === FALSE) {
			return [];
		}

		return array_values(array_unique($data->cQuotation->getColumnCollection('sector')->getIds()));

	}

	/**
	 * L'envoi de la page de prix d'une ferme répond à la collecte ouverte de son réseau. La réponse
	 * réécrit la carte du réseau, qui annonçait la collecte au-dessus du message de réussite.
	 */
	public function testSendClearsTheAwaitedCollect(): void {

		if($this->addProduction() === FALSE) {
			return;
		}

		// La page exige cinq prix : ceux de la grille, renvoyés tels quels.
		[, $prices] = $this->addPrices();

		if($prices === []) {
			return;
		}

		$awaited = $this->getAwaited(\structure\AffiliationLib::getCommunityStates($this->getFarm()));

		if($this->assertDecorPresent($awaited === [$this->eCollect['id']], 'la collecte du réseau attend F1') === FALSE) {
			return;
		}

		[$action, $data] = $this->callRoute('POST', 'quotation/suggestion:doUpdatePrices', $this->getUser(self::MEMBER), [], ['id' => \structure\FixtureLib::F1, 'price' => $prices]);

		if($this->assertEquals(\ViewAction::class, $action, 'l\'envoi passe') === FALSE) {
			return;
		}

		$view = $this->getView('quotation/suggestion', 'doUpdatePrices');

		$template = new \AjaxTemplate();
		$template->setData($data);

		new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $template->getData(), $template);

		$cards = NULL;

		foreach($template->formatInstructions() as $instruction) {

			if($instruction[1] === '#quotation-contributions') {
				$cards = $instruction[2][0][1][0];
			}

		}

		$network = encode($this->getNetwork()['name']);

		$this->assertTrue(str_contains((string)$cards, $network), 'la réponse réécrit la carte du réseau');
		$this->assertFalse(str_contains((string)$cards, '<b>'), 'sans la collecte qui attendait la ferme');

		$eCommunityAwaited = \structure\AffiliationLib::getCommunityStates($this->getFarm())[\structure\FixtureLib::G3];
		$eCommunityAwaited['eCollectAwaited'] = new Collect(['endsAt' => $this->eCollect['endsAt']]);

		$this->assertTrue(str_contains(new SuggestionUi()->getContribution($this->getFarm(), new \Collection([$eCommunityAwaited]), FALSE), '<b>'), 'le témoin : attendue, la collecte se lit dans la carte');

	}

	/** Les collectes qui attendent F1, une par groupe. */
	private function getAwaited(\Collection $cStructureCommunity): array {

		CollectLib::fillAwaited($this->getFarm(), $cStructureCommunity, SuggestionLib::getByStructure($this->getFarm()));

		$collects = [];

		foreach($cStructureCommunity as $eStructureCommunity) {

			if($eStructureCommunity['eCollectAwaited']->notEmpty()) {
				$collects[] = $eStructureCommunity['eCollectAwaited']['id'];
			}

		}

		return $collects;

	}

	/**
	 * Sans compte, comme pour le compte d'une ferme que la collecte n'attend pas, la page est celle
	 * d'aujourd'hui : la grille du réseau, puis l'identité.
	 */
	public function testAnonymousUnchanged(): void {

		$cQuotationNetwork = $this->getGrid();

		foreach([
			'un visiteur sans compte' => new \user\User(),
			'une ferme non rattachée' => $this->getUser(self::OUTSIDER),
		] as $case => $eUser) {

			[$action, $data] = $this->callRoute('GET', $this->getPath(), $eUser, ['rejoindre' => 'non']);

			if($this->assertEquals(\ViewAction::class, $action, $case.' : la page s\'affiche') === FALSE) {
				continue;
			}

			$this->assertTrue($data->eStructureProducer->empty(), $case.' : aucune ferme ne saisit');
			$this->assertEquals($cQuotationNetwork->getIds(), $data->cQuotation->getIds(), $case.' : la grille du réseau');

		}

		$minimum = max(1, min(ResponseLib::getPricesMinimum(\structure\CommunityLib::getByStructure($this->getNetwork())), $cQuotationNetwork->count() * 2));

		$posted = [];

		foreach($cQuotationNetwork->slice(0, $minimum) as $eQuotation) {
			$posted[$eQuotation['id'].'_'.Suggestion::PRIVATE] = '3';
		}

		[$action, $url] = $this->callRoute('POST', $this->getPath(':doPrices'), new \user\User(), [], $this->getCollectPost() + ['price' => $posted]);

		$this->assertEquals(\RedirectAction::class, $action, 'sans compte, l\'envoi passe à l\'étape suivante');
		$this->assertTrue(str_contains((string)$url, 'step=structure'), 'qui demande l\'identité');
		$this->assertEquals(count($posted), count(ResponseLib::getPending($this->getNetwork())), 'les prix attendent en session');

	}

}
?>
