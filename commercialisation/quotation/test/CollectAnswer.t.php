<?php
namespace quotation;

/**
 * Les collectes d'un réseau pour un de ses membres : la liste qui dit lesquelles attendent quelque chose de lui, la page qui
 * recueille les prix de sa ferme, et la même page une fois la collecte terminée.
 *
 * Ce que le test tient :
 * 1. une collecte est à remplir tant qu'une ferme que le membre gère n'y a pas répondu, quel que soit l'associé qui l'a
 *    rattachée, et pour le membre sans ferme ou dont la ferme n'est pas du réseau ; elle ne l'est ni pour l'équipe du
 *    réseau, ni quand elle n'a aucun prix à demander ;
 * 2. la page saisit pour la ferme, l'envoi écrit sur elle seule, et ce qui lui manque se demande après ses prix ;
 * 3. une ferme d'un autre compte, une collecte d'un autre réseau ou terminée, un compte hors du réseau n'obtiennent rien ;
 * 4. un membre sans ferme répond sans que rien ne s'écrive avant l'étape « Votre ferme » ;
 * 5. qui gère une ferme trouve de quoi arrêter de transmettre ses prix, sur la liste sans aucune collecte comprise, et la
 *    page où elle répond n'arrête qu'elle ;
 * 6. une collecte terminée rend les prix de la ferme à la date de la collecte ;
 * 7. l'écran où une ferme retire son accord au partage de ses données dit que ses prix restent dans son réseau ;
 * 8. de deux collectes ouvertes, répondre à l'une ne ferme pas l'autre tant que la ferme n'y a donné ni confirmé aucun
 *    prix depuis son ouverture. Le réseau compte la même réponse que la ferme, tant que la collecte est ouverte comme une
 *    fois terminée (décidé le 2026-12-24) ;
 * 9. la page de prix d'une ferme n'annonce qu'une collecte à laquelle ses propres cotations peuvent répondre ;
 * 10. un membre sans ferme qui a répondu à l'adresse de son compte n'a plus rien à remplir dans cette collecte, ne peut pas y
 *    laisser une seconde réponse, et ne lit ni les prix ni le lien de la première.
 *
 * Les refus à chaque étape de l'écriture, deux envois simultanés et ce que l'entrée d'une ferme n'ouvre pas au réseau sont
 * dans `ResponseSharing` et `ResponseMissing`, l'e-mail d'une réponse sans ferme dans `Response` : la page du membre écrit
 * par les mêmes méthodes de `ResponseLib`. Le suivi de nuit, qui confirme sans que personne n'ouvre la page, est dans
 * `CollectTracking`.
 *
 * Le décor est celui de `ResponseRouteTest` : le réseau G3, que F1 et F2 alimentent. Les adhésions que le décor n'a pas se
 * posent dans la transaction.
 *
 * Lancement : dev/test package=quotation file=CollectAnswer
 */
class CollectAnswerTest extends ResponseRouteTest {

	/** Administrateur de F1, membre de G3. */
	const ADMIN = 'decor.f1.admin@example.org';

	/** Administrateur de F2, membre de G3, dont la fiche est incomplète. */
	const ADMIN_INCOMPLETE = 'decor.f2.admin@example.org';

	/** Membre de F1 sans l'administrer, et hors du réseau. */
	const PLANNER = 'decor.f1.planning@example.org';

	/** Administrateur de F5, que rien ne rattache à G3. */
	const OUTSIDER = 'decor.f5.admin@example.org';

	const WITHOUT_FARM = 'decor.sans.structure@example.org';

	/** Équipe de G3. */
	const ADVISOR = 'decor.g3.conseiller@example.org';

	public function setUp(): void {

		parent::setUp();

		$this->seedGrid();

		$this->removeProductions(\structure\FixtureLib::F1);
		$this->removePrices(\structure\FixtureLib::F1);
		$this->removePrices(\structure\FixtureLib::F2);

		$this->addProduction();

	}

	/** L'écran que ce compte lit dans le réseau, rendu, avec ce que la page a préparé. */
	private function openPage(string $email, string $path, string $view, array $get = []): array {

		[$action, $data] = $this->callRoute('GET', $path, $this->getUser($email), $get);

		if($this->assertEquals(\ViewAction::class, $action, 'la page s\'ouvre pour '.$email) === FALSE) {
			return [NULL, ''];
		}

		$template = new \NetworkTemplate();
		$template->setData($data);

		ob_start();

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($this->getView('quotation/community', $view))->call($this, $data, $template);
		} finally {
			$page = ob_get_clean();
		}

		return [$data, $template->mainTitle.$page];

	}

	private function openCollect(string $email, array $get = []): array {
		return $this->openPage($email, $this->getMemberPath('/collecte/'.$this->eCollect['id']), '/groupe/{id}/releves-de-prix/collecte/{collect}', $get);
	}

	private function openList(string $email): array {
		return $this->openPage($email, $this->getMemberPath(), '/groupe/{id}/releves-de-prix');
	}

	private function isToFill(string $email): bool {

		[, $data] = $this->callRoute('GET', $this->getMemberPath(), $this->getUser($email));

		return $data->cCollectOpen[$this->eCollect['id']]['toFill'];

	}

	/** Un prix sur chacune des premières cotations de la grille, par case. */
	private function getPrices(int $number, string $price = '3.5'): array {

		$prices = [];

		foreach($this->getGrid()->slice(0, $number) as $eQuotation) {
			$prices[$eQuotation['id'].'_'.Suggestion::PRIVATE] = $price;
		}

		$this->assertEquals($number, count($prices), 'la grille porte '.$number.' cotations');

		return $prices;

	}

	private function send(string $email, string $action, array $post): array {
		return $this->callRoute('POST', 'quotation/community:'.$action, $this->getUser($email), [], $post);
	}

	/** La grille rendue à ce compte puis envoyée avec ces prix. */
	private function sendGrid(string $email, array $prices, array $get = []): array {
		return $this->send($email, 'doAnswerCollect', ['price' => $prices] + $this->getForm($this->openCollect($email, $get)[1], 'doAnswerCollect'));
	}

	private function getUrlSent(int $structure, string $sent): string {
		return AnswerUi::urlMemberSent($this->getNetwork(), $this->eCollect, $this->getFarm($structure), $sent);
	}

	private function getUrlStructure(\structure\Structure $eStructureProducer = new \structure\Structure()): string {
		return AnswerUi::urlMemberStep($this->getNetwork(), $this->eCollect, $eStructureProducer, 'structure');
	}

	/**
	 * Terminée après avoir été demandée aux fermes, la collecte se lit aussi par qui n'y a pas répondu. La demande se pose
	 * sans son envoi, qui écrirait aux fermes du décor.
	 */
	private function closeRequested(): void {

		$this->eCollect['requestedAt'] = \Clock::datetime();

		CollectLib::update($this->eCollect, ['requestedAt']);
		CollectLib::close($this->eCollect);

		$this->forgetMemoization();

	}

	/** Une collecte de ces filières, ouverte ce jour, que la page de `openCollect()` prend pour la sienne. */
	private function openCollectOf(string ...$sectors): Collect {

		$this->eCollect = CollectLib::open($this->getNetwork(), [
			'name' => 'zzTest '.implode(' et ', $sectors).' '.uniqid(),
			'endsAt' => date('Y-m-d', \Clock::shift('+10 days')),
			'organic' => Collect::ALL,
			'sectors' => array_map(fn(string $sector) => $this->getSectorBase($sector)['id'], $sectors),
		]);

		$this->forgetMemoization();

		return $this->eCollect;

	}

	/** F1, qui fait aussi des fruits, a donné il y a vingt jours un prix sur chaque légume et chaque fruit de sa page. */
	private function seedOlderPrices(): array {

		$this->addProduction(fqn: 'arboriculture');

		$now = \Clock::datetime();

		$this->setClock(date('Y-m-d', \Clock::shift('-20 days')).' 10:00:00');

		$sectors = [$this->getSectorBase(Sector::VEGETABLE)['id'], $this->getSectorBase(Sector::FRUIT)['id']];
		$prices = [];

		foreach(SuggestionLib::getByStructure($this->getFarm()) as $eQuotation) {

			if(in_array($eQuotation['sector']['id'], $sectors, TRUE)) {
				$prices[$eQuotation['id'].'_'.Suggestion::PRIVATE] = '3.5';
			}

		}

		SuggestionLib::updateFromInput($this->getFarm(), ['price' => $prices]);

		$this->setClock($now);

		return $prices;

	}

	/** Une case de la grille de la collecte, dans cette filière. */
	private function getKey(string $sector): string {
		return $this->getGrid()->find(fn(Quotation $eQuotation) => $eQuotation['sector']->is($this->getSectorBase($sector)), limit: 1)['id'].'_'.Suggestion::PRIVATE;
	}

	/** Les collectes que la liste dit à remplir à l'administrateur de F1, dans l'ordre de `$collects`. */
	private function getToFill(Collect ...$collects): array {

		[, $data] = $this->callRoute('GET', $this->getMemberPath(), $this->getUser(self::ADMIN));

		return array_map(fn(Collect $eCollect) => $data->cCollectOpen[$eCollect['id']]['toFill'], $collects);

	}

	/** La collecte que la page de prix de F1 lui dit à remplir. */
	private function getAwaited(): ?int {

		$cStructureCommunity = \structure\AffiliationLib::getCommunityStates($this->getFarm());

		CollectLib::fillAwaited($this->getFarm(), $cStructureCommunity, SuggestionLib::getByStructure($this->getFarm()));

		return $cStructureCommunity[\structure\FixtureLib::G3]['eCollectAwaited']['id'] ?? NULL;

	}

	/** F1 choisit les filières de sa page de prix. */
	private function follow(string ...$sectors): void {

		SuggestionLib::updateSectors($this->getFarm(), ['sector' => array_map(fn(string $sector) => (string)$this->getSectorBase($sector)['id'], $sectors)]);

		$this->forgetMemoization();

	}

	/** Le membre sans ferme envoie un prix de 7,77 € dans la collecte de `openCollect()`, et laisse cette adresse. */
	private function answerWithoutFarm(string $email): Response {

		$this->sendGrid(self::WITHOUT_FARM, $this->getPrices(1, '7.77'));

		$form = $this->getForm($this->openCollect(self::WITHOUT_FARM, ['step' => 'structure'])[1], 'doAnswerStructure');

		$this->send(self::WITHOUT_FARM, 'doAnswerStructure', ['name' => 'zzTest ferme du membre', 'email' => $email, 'legalCountry' => (string)\user\UserSetting::FR, 'legalPostcode' => '63450', 'organic' => \structure\Structure::NO, 'consent' => '1'] + $form);

		// La clé de l'envoi déjà pris expire seule
		ResponseLib::releasePending($this->getNetwork());

		return Response::model()
			->select(Response::getSelection())
			->whereCommunity($this->getNetwork())
			->whereEmail($email)
			->sort(['id' => SORT_DESC])
			->get();

	}

	/**
	 * F1, rattachée au réseau par une personne qui n'administre plus la ferme : elle la lit encore parmi les siennes, sans
	 * pouvoir en disposer.
	 */
	private function attachBy(string $email): void {

		// Sans la Lib : elle rattache au nom de qui le demande, et ne fait changer un rattachement de main nulle part
		\structure\Affiliation::model()
			->whereStructureProducer(\structure\FixtureLib::F1)
			->whereStructureCommunity(\structure\FixtureLib::G3)
			->update(['user' => $this->getUser($email)]);

		$this->forgetMemoization();

	}

	private function hasStop(string $page): bool {
		return str_contains($page, 'data-ajax-form="/quotation/suggestion:doUpdateContribution"');
	}

	public function testACollectIsToFillUntilEveryFarmAnswers(): void {

		$this->assertTrue($this->isToFill(self::ADMIN), 'F1 n\'a pas répondu');
		$this->assertFalse($this->isToFill(self::ADVISOR), 'l\'équipe du réseau n\'a pas de prix à donner');

		$this->addMembership(self::PLANNER, \structure\FixtureLib::G3, 'member');

		$this->assertFalse($this->isToFill(self::PLANNER), 'qui n\'administre pas F1 ne peut pas répondre pour elle');

		$this->addMembership(self::WITHOUT_FARM, \structure\FixtureLib::G3, 'member');
		$this->addMembership(self::OUTSIDER, \structure\FixtureLib::G3, 'member');

		$this->assertTrue($this->isToFill(self::WITHOUT_FARM), 'un membre sans ferme peut répondre');
		$this->assertTrue($this->isToFill(self::OUTSIDER), 'comme celui dont la ferme n\'est pas encore du réseau');

		// F1, que son administrateur a rattachée, gérée aussi par celui de F2
		$this->addMembership(self::ADMIN_INCOMPLETE, \structure\FixtureLib::F1, 'admin');

		$this->assertEquals([\RedirectAction::class, $this->getUrlSent(\structure\FixtureLib::F1, ResponseLib::SENT_NEW)], $this->sendGrid(self::ADMIN, $this->getPrices(1)), 'F1 répond');
		$this->assertEquals([FALSE, TRUE], [$this->isToFill(self::ADMIN), $this->isToFill(self::ADMIN_INCOMPLETE)], 'F2 n\'a pas répondu : la collecte reste à remplir pour qui gère les deux');

		\structure\AffiliationLib::setContribution($this->getFarm(\structure\FixtureLib::F2), $this->getNetwork(), FALSE);

		$this->assertFalse($this->isToFill(self::ADMIN_INCOMPLETE), 'F2 a arrêté de transmettre, et F1, rattachée par un associé, a répondu');

	}

	public function testAnsweringACollectLeavesTheOthersToFill(): void {

		// La collecte du décor, sur toutes les filières, ferait la troisième
		CollectLib::delete($this->eCollect);

		$eCollectFruit = $this->openCollectOf(Sector::FRUIT);
		$eCollectBoth = $this->openCollectOf(Sector::VEGETABLE, Sector::FRUIT);
		$eCollectVegetable = $this->openCollectOf(Sector::VEGETABLE);

		$this->assertEquals([TRUE, TRUE, TRUE], $this->getToFill($eCollectVegetable, $eCollectBoth, $eCollectFruit), 'F1 n\'a répondu à aucune');

		$this->sendGrid(self::ADMIN, [$this->getKey(Sector::VEGETABLE) => '3.5']);

		$this->assertEquals([FALSE, FALSE, TRUE], $this->getToFill($eCollectVegetable, $eCollectBoth, $eCollectFruit), 'un prix de légume répond aux deux collectes qui en demandent, pas à celle des fruits');
		$this->assertEquals($eCollectFruit['id'], $this->getAwaited(), 'la page de prix de F1 dit la même');

		$data = $this->openCollect(self::ADMIN, ['sent' => ResponseLib::SENT_NEW])[0];

		$this->assertTrue($data->eCollectNext->is($eCollectFruit), 'une fois l\'envoi fait, la page mène à la collecte des fruits');

		$this->eCollect = $eCollectFruit;

		$this->assertFalse($this->openCollect(self::ADMIN)[0]->eStructureProducer['answered'], 'dont la page ne dit pas F1 répondue');

		// Le réseau lit ce que F1 lit : confirmer des légumes ne répond pas à la collecte des fruits
		$cStructure = new \Collection([\structure\FixtureLib::F1 => $this->getFarm()]);
		CollectLib::addAnswers(CollectLib::getByIdForCommunity($this->getNetwork(), $eCollectFruit['id']), $cStructure, new \Collection());

		$this->assertEquals([FALSE, 0], [$cStructure->first()['answered'], $cStructure->first()['pricesCollect']], 'le réseau ne compte pas F1 parmi les réponses de celle des fruits');

		$this->sendGrid(self::ADMIN, [$this->getKey(Sector::FRUIT) => '2']);

		$this->assertEquals([FALSE, FALSE, FALSE], $this->getToFill($eCollectVegetable, $eCollectBoth, $eCollectFruit), 'un prix de fruit y répond');
		$this->assertEquals(NULL, $this->getAwaited(), 'et plus rien n\'attend F1');

	}

	public function testTheFarmPageAnnouncesWhatItCanAnswer(): void {

		// La collecte du décor, sur toutes les filières, attendrait F1 quoi qu'elle suive
		CollectLib::delete($this->eCollect);

		$eCollectFruit = $this->openCollectOf(Sector::FRUIT);

		$this->follow(Sector::VEGETABLE, Sector::FRUIT);

		$this->assertEquals($eCollectFruit['id'], $this->getAwaited(), 'F1 suit les fruits : sa page annonce la collecte');

		$this->follow(Sector::VEGETABLE);

		$this->assertEquals([NULL, [TRUE]], [$this->getAwaited(), $this->getToFill($eCollectFruit)], 'sans les suivre, confirmer ses prix n\'y répondrait pas : elle ne se lit que dans la liste du réseau');

		$eCollectBoth = $this->openCollectOf(Sector::VEGETABLE, Sector::FRUIT);

		$this->assertEquals($eCollectBoth['id'], $this->getAwaited(), 'une collecte qui demande aussi des légumes s\'annonce, après celle qui ne la concerne pas');

		$this->updateConsent(\structure\FixtureLib::F1, TRUE);
		$this->forgetMemoization();

		[, $data] = $this->callRoute('GET', 'ferme/'.\structure\FixtureLib::F1.'/releves-de-prix', $this->getUser(self::ADMIN), ['automatic' => '1']);

		$this->assertEquals([0, $eCollectBoth['id']], [$data->cQuotation->count(), $data->cAffiliation[\structure\FixtureLib::G3]['eCollectAwaited']['id'] ?? NULL], 'réduite aux prix qui peuvent s\'actualiser, ici aucun, sa page l\'annonce encore');

	}

	public function testAnOlderPriceDoesNotAnswer(): void {

		CollectLib::delete($this->eCollect);

		$prices = $this->seedOlderPrices();

		$eCollectFruit = $this->openCollectOf(Sector::FRUIT);
		$fruit = $this->getKey(Sector::FRUIT);
		$eCollectVegetable = $this->openCollectOf(Sector::VEGETABLE);

		$this->assertEquals(3.5, $this->getOpenPrices()[$fruit], 'F1 a un prix de fruit en cours, plus ancien que la collecte');

		$this->sendGrid(self::ADMIN, [$this->getKey(Sector::VEGETABLE) => '3.5']);

		$this->assertEquals([FALSE, TRUE], $this->getToFill($eCollectVegetable, $eCollectFruit), 'il ne répond pas à la collecte des fruits');

		$this->updateConsent(\structure\FixtureLib::F1, TRUE);
		$this->forgetMemoization();

		$this->assertEquals(\ViewAction::class, $this->callRoute('POST', 'quotation/suggestion:doUpdatePrices', $this->getUser(self::ADMIN), [], ['id' => (string)\structure\FixtureLib::F1, 'price' => $prices])[0], 'F1 confirme tous ses prix depuis sa page, sans en changer un');

		$this->assertEquals([3.5, FALSE, FALSE], [$this->getOpenPrices()[$fruit], ...$this->getToFill($eCollectVegetable, $eCollectFruit)], 'le même prix, confirmé, y répond');

	}

	/**
	 * Terminée, une collecte garde les réponses qu'elle avait la veille, pour la ferme comme pour le réseau : un prix plus
	 * ancien qu'elle, qui n'y répondait pas, n'y répond pas davantage après sa fin.
	 */
	public function testAnEndedCollectKeepsItsAnswers(): void {

		CollectLib::delete($this->eCollect);

		$this->seedOlderPrices();
		$this->createQuotationBase('zzTest champignon de la grille', range(1, 12), Sector::MUSHROOM);

		$collects = [
			$this->openCollectOf(Sector::MUSHROOM),
			$this->openCollectOf(Sector::FRUIT),
			$this->openCollectOf(Sector::VEGETABLE),
		];

		$this->sendGrid(self::ADMIN, [$this->getKey(Sector::VEGETABLE) => '4']);

		$this->assertEquals([TRUE, TRUE, FALSE], $this->getToFill(...$collects), 'ouvertes, F1 n\'a répondu qu\'à celle des légumes');

		foreach($collects as $this->eCollect) {
			$this->closeRequested();
		}

		[, $data] = $this->callRoute('GET', $this->getMemberPath(), $this->getUser(self::ADMIN));

		$this->assertEquals([0, 0, 1], array_map(fn(Collect $eCollect) => $data->cCollectClosed[$eCollect['id']]['userAnswers']['answered'], $collects), 'terminées, F1 n\'a toujours répondu qu\'à celle des légumes');

		$answered = array_map(fn(Collect $eCollect) => array_map(
			fn(array $answer) => $answer['answeredAt'] !== NULL,
			array_intersect_key(CollectLib::getByIdForCommunity($this->getNetwork(), $eCollect['id'])['arrested'], [\structure\FixtureLib::F1 => TRUE])
		), $collects);

		$this->assertEquals([FALSE, FALSE, TRUE], array_merge(...$answered), 'et le réseau compte la même');

		$priced = array_map(function(Collect $eCollect): array {

			$this->eCollect = $eCollect;

			return $this->openCollect(self::ADMIN)[0]->eCollect['cStructurePriced']->getIds();

		}, $collects);

		$this->assertEquals([[], [\structure\FixtureLib::F1], [\structure\FixtureLib::F1]], $priced, 'sa page lui rend ses prix de fruit, que le relevé peut compter, et n\'a pas de tableau pour les champignons');

	}

	public function testAFarmLeftOutOfAnEndedCollectReadsNoPrice(): void {

		$this->sendGrid(self::ADMIN, $this->getPrices(1));

		CollectLib::exclude($this->eCollect, new \Collection([\structure\FixtureLib::F1 => $this->getFarm()]), new \Collection());

		$this->closeRequested();

		$eCollect = $this->openCollect(self::ADMIN)[0]->eCollect;

		$this->assertEquals([[], []], [$eCollect['cStructureConcerned']->getIds(), $eCollect['cStructurePriced']->getIds()], 'écartée de la collecte, F1 n\'y lit pas de prix, même ouvert');

	}

	public function testAnEmptiedGridIsToFillAgain(): void {

		$prices = $this->getPrices(2);

		$this->sendGrid(self::ADMIN, $prices);

		$this->assertFalse($this->isToFill(self::ADMIN), 'F1 a répondu');
		$this->assertEquals([\RedirectAction::class, $this->getUrlSent(\structure\FixtureLib::F1, ResponseLib::SENT_CORRECTED)], $this->sendGrid(self::ADMIN, array_map(fn() => '', $prices)), 'elle vide sa grille');

		$data = $this->openCollect(self::ADMIN, ['sent' => ResponseLib::SENT_CORRECTED])[0];

		$this->assertEquals([ResponseLib::SENT_CORRECTED, []], [$data->sent, $data->prices], 'la page dit ses prix retirés');
		$this->assertTrue($this->isToFill(self::ADMIN), 'et la collecte l\'attend de nouveau');

	}

	public function testNothingIsToFillWithoutAPriceToAsk(): void {

		$this->assertEquals([TRUE, $this->eCollect['id']], [$this->isToFill(self::ADMIN), $this->getAwaited()], 'la collecte demande des prix');

		foreach($this->getGrid() as $eQuotation) {
			QuotationLib::update(new Quotation(['id' => $eQuotation['id'], 'seasonMonths' => [(int)date('n', \Clock::shift('first day of +2 months'))]]), ['seasonMonths']);
		}

		$this->forgetMemoization();

		$this->assertEquals([FALSE, NULL], [$this->isToFill(self::ADMIN), $this->getAwaited()], 'hors saison, elle n\'attend rien');

		[$data, $page] = $this->openCollect(self::ADMIN);

		$this->assertEquals(Collect::MISSING_SEASON, $data->eCollect['missing'], 'la page en sait la raison');
		$this->assertFalse(str_contains($page, ':doAnswerCollect"'), 'et n\'a pas de formulaire');

	}

	public function testThePricesGoToTheFarm(): void {

		$prices = $this->getPrices(3);
		$responses = $this->countResponses();

		[$data, $page] = $this->openCollect(self::ADMIN);
		$form = $this->getForm($page, 'doAnswerCollect');

		$this->assertEquals([\structure\FixtureLib::F1, []], [$data->eStructureProducer['id'], $data->prices], 'la page saisit pour F1, qui n\'a aucun prix');
		$this->assertEquals([(string)\structure\FixtureLib::G3, (string)$this->eCollect['id'], (string)\structure\FixtureLib::F1], [$form['id'], $form['collect'], $form['structure']], 'le formulaire nomme le réseau, la collecte et la ferme');

		$this->assertEquals([\RedirectAction::class, $this->getUrlSent(\structure\FixtureLib::F1, ResponseLib::SENT_NEW)], $this->sendGrid(self::ADMIN, $prices), 'les prix s\'envoient');
		$this->assertEquals([array_map(floatval(...), $prices), []], [$this->getOpenPrices(), $this->getOpenPrices(\structure\FixtureLib::F2)], 'sur F1 seule');

		[$data, $page] = $this->openCollect(self::ADMIN, ['structure' => (string)\structure\FixtureLib::F1, 'sent' => ResponseLib::SENT_NEW]);

		$shown = $data->prices;
		ksort($shown);

		$this->assertEquals([ResponseLib::SENT_NEW, array_map(floatval(...), $prices)], [$data->sent, $shown], 'la page dit que c\'est fait et reprend ses prix');
		$this->assertTrue($data->eStructureProducer['answered'], 'F1 a répondu');

		$this->assertEquals([\RedirectAction::class, $this->getUrlSent(\structure\FixtureLib::F1, ResponseLib::SENT_CORRECTED)], $this->sendGrid(self::ADMIN, $prices), 'le second envoi identique est une correction');
		$this->assertEquals([array_map(floatval(...), $prices), 3], [$this->getOpenPrices(), Suggestion::model()->whereStructure(\structure\FixtureLib::F1)->count()], 'qui ne double rien');
		$this->assertEquals($responses, $this->countResponses(), 'et aucune réponse sans ferme ne la compterait deux fois');

		// L'adresse se recopie : elle ne dit rien d'un envoi qui n'a pas eu lieu
		$this->assertEquals(NULL, $this->openCollect(self::ADMIN_INCOMPLETE, ['sent' => ResponseLib::SENT_NEW])[0]->sent, 'une ferme qui n\'a pas répondu ne lit aucune confirmation');

	}

	public function testWhatIsMissingIsAskedAfterThePrices(): void {

		$eStructure = $this->getFarm(\structure\FixtureLib::F2);

		if($this->assertDecorPresent($eStructure['verifiedCountry'] === FALSE and $eStructure['legalPostcode'] === NULL and $this->getProductions(\structure\FixtureLib::F2) === [], 'F2 n\'a ni pays confirmé, ni code postal, ni atelier') === FALSE) {
			return;
		}

		$prices = $this->getPrices(2);
		$get = ['step' => 'structure', 'structure' => (string)\structure\FixtureLib::F2];

		$this->assertEquals([\RedirectAction::class, $this->getUrlStructure($eStructure)], $this->sendGrid(self::ADMIN_INCOMPLETE, $prices), 'l\'envoi mène à l\'étape « Votre ferme »');
		$this->assertEquals([], $this->getOpenPrices(\structure\FixtureLib::F2), 'sans rien écrire');

		$form = $this->getForm($this->openCollect(self::ADMIN_INCOMPLETE, $get)[1], 'doAnswerStructure');
		$input = ['legalCountry' => (string)\user\UserSetting::FR, 'legalPostcode' => '63450', 'organic' => \structure\Structure::NO];

		$this->assertEquals(\FailAction::class, $this->send(self::ADMIN_INCOMPLETE, 'doAnswerStructure', ['legalPostcode' => ''] + $input + $form)[0], 'une identité incomplète est refusée');
		$this->assertEquals([[], 2], [$this->getOpenPrices(\structure\FixtureLib::F2), ResponseLib::countPending($this->getNetwork())], 'et les prix attendent toujours');

		$this->assertEquals([\RedirectAction::class, $this->getUrlSent(\structure\FixtureLib::F2, ResponseLib::SENT_NEW)], $this->send(self::ADMIN_INCOMPLETE, 'doAnswerStructure', $input + $form), 'corrigée, elle passe');
		$this->assertEquals([array_map(floatval(...), $prices), '63450', 0], [$this->getOpenPrices(\structure\FixtureLib::F2), $this->getFarm(\structure\FixtureLib::F2)['legalPostcode'], ResponseLib::countPending($this->getNetwork())], 'les prix et le code postal sont écrits ensemble');

		$this->assertEquals([\RedirectAction::class, AnswerUi::urlMemberStep($this->getNetwork(), $this->eCollect, $eStructure, 'prices')], $this->send(self::ADMIN_INCOMPLETE, 'doAnswerStructure', $input + $form), 'un retour arrière ramène à la grille');

	}

	public function testWhatIsNotTheirsIsRefused(): void {

		$prices = $this->getPrices(1);
		$post = ['price' => $prices] + $this->getForm($this->openCollect(self::ADMIN)[1], 'doAnswerCollect');

		$this->assertEquals([\NotExpectedAction::class, NULL], $this->send(self::ADMIN, 'doAnswerCollect', ['structure' => (string)\structure\FixtureLib::F2] + $post), 'la ferme d\'un autre compte');
		$this->assertEquals([\NotAllowedAction::class, NULL], $this->send(self::OUTSIDER, 'doAnswerCollect', ['structure' => (string)\structure\FixtureLib::F5] + $post), 'un compte hors du réseau');
		$this->assertEquals([\NotAllowedAction::class, NULL], $this->send(self::OUTSIDER, 'doAnswerStructure', $post), 'à la seconde étape aussi');

		$eCollectOther = new Collect([
			'community' => new \structure\Structure(['id' => \structure\FixtureLib::G4]),
			'name' => 'zzTest collecte d\'un autre groupe',
			'endsAt' => date('Y-m-d', \Clock::shift('+10 days')),
		]);

		CollectLib::create($eCollectOther);

		foreach(['doAnswerCollect', 'doAnswerStructure'] as $action) {
			$this->assertEquals([\NotExpectedAction::class, NULL], $this->send(self::ADMIN, $action, ['collect' => (string)$eCollectOther['id']] + $post), 'la collecte d\'un autre groupe, par '.$action);
		}

		$this->assertEquals([[], []], [$this->getOpenPrices(), $this->getOpenPrices(\structure\FixtureLib::F2)], 'rien n\'est écrit');

		$this->assertEquals(\RedirectAction::class, $this->send(self::ADMIN, 'doAnswerCollect', $post)[0], 'le même envoi, à sa ferme et sa collecte, passe');

	}

	public function testACollectClosedMeanwhile(): void {

		$prices = $this->getPrices(1);
		$post = ['price' => $prices] + $this->getForm($this->openCollect(self::ADMIN)[1], 'doAnswerCollect');

		CollectLib::close($this->eCollect);
		$this->forgetMemoization();

		foreach(['doAnswerCollect', 'doAnswerStructure'] as $action) {
			$this->assertEquals([\FailAction::class, 'Collect::closed'], $this->send(self::ADMIN, $action, $post), $action.' dit que la collecte est terminée');
		}

		$this->assertEquals([], $this->getOpenPrices(), 'rien n\'est écrit');

	}

	public function testOnlyAnAdministratorAnswers(): void {

		$this->addMembership(self::PLANNER, \structure\FixtureLib::G3, 'member');

		$form = $this->getForm($this->openCollect(self::ADMIN)[1], 'doAnswerCollect');
		$responses = $this->countResponses();

		[, $page] = $this->openCollect(self::PLANNER);

		$this->assertFalse(str_contains($page, ':doAnswerCollect"'), 'qui n\'administre pas F1 n\'a pas de formulaire');
		$this->assertTrue(str_contains($page, 'Seul un administrateur de la ferme '.encode($this->getFarm()['name'])), 'et lit qui peut répondre');

		$post = ['price' => $this->getPrices(1)] + $form;

		$this->assertEquals([\NotExpectedAction::class, NULL], $this->send(self::PLANNER, 'doAnswerCollect', $post), 'son envoi pour F1 est refusé');

		unset($post['structure'], $post['sharing']);

		$this->assertEquals([\FailAction::class, 'quotation\Response::structureChanged'], $this->send(self::PLANNER, 'doAnswerCollect', $post), 'comme une réponse sans ferme');
		$this->assertEquals([[], $responses], [$this->getOpenPrices(), $this->countResponses()], 'rien n\'est écrit');

	}

	public function testAMemberWithoutFarm(): void {

		$this->addMembership(self::WITHOUT_FARM, \structure\FixtureLib::G3, 'member');

		$prices = $this->getPrices(2);
		$responses = $this->countResponses();

		$this->assertEquals([\RedirectAction::class, $this->getUrlStructure()], $this->sendGrid(self::WITHOUT_FARM, $prices), 'ses prix mènent à l\'étape « Votre ferme »');

		$form = $this->getForm($this->openCollect(self::WITHOUT_FARM, ['step' => 'structure'])[1], 'doAnswerStructure');

		$this->assertEquals(self::WITHOUT_FARM, $form['email'] ?? NULL, 'qui reprend l\'adresse de son compte');
		$this->assertEquals(\FailAction::class, $this->send(self::WITHOUT_FARM, 'doAnswerStructure', $form)[0], 'une ferme sans nom est refusée');
		$this->assertEquals([$responses, 2], [$this->countResponses(), ResponseLib::countPending($this->getNetwork())], 'aucune réponse, et les prix attendent');

		$input = ['name' => 'zzTest ferme du membre', 'legalCountry' => (string)\user\UserSetting::FR, 'legalPostcode' => '63450', 'organic' => \structure\Structure::NO, 'consent' => '1'];

		[$action, $url] = $this->send(self::WITHOUT_FARM, 'doAnswerStructure', $input + $form);

		if($this->assertEquals([\RedirectAction::class, $responses + 1], [$action, $this->countResponses()], 'nommée, elle répond, une fois') === FALSE) {
			return;
		}

		$eResponse = Response::model()
			->select(['id', 'token', 'name'])
			->whereCommunity($this->getNetwork())
			->sort(['id' => SORT_DESC])
			->get();

		$this->assertEquals(['zzTest ferme du membre', 2, 0], [$eResponse['name'], Suggestion::model()->whereResponse($eResponse)->count(), ResponseLib::countPending($this->getNetwork())], 'avec ses deux prix');
		$this->assertTrue(str_contains($url, $eResponse['token']), 'et le lien qui la retrouve');

		// La clé de l'envoi déjà pris expire seule : passé ce délai, il ne reste que l'absence de prix en attente
		ResponseLib::releasePending($this->getNetwork());

		$this->assertEquals([[\RedirectAction::class, AnswerUi::urlMemberStep($this->getNetwork(), $this->eCollect, new \structure\Structure(), 'prices')], $responses + 1], [$this->send(self::WITHOUT_FARM, 'doAnswerStructure', $input + $form), $this->countResponses()], 'un retour arrière n\'enregistre pas une seconde réponse');

	}

	/** Le réseau compterait la seconde réponse en plus de la première. */
	public function testAMemberWithoutFarmAnswersOnce(): void {

		$this->addMembership(self::WITHOUT_FARM, \structure\FixtureLib::G3, 'member');

		CollectLib::delete($this->eCollect);

		$eCollectFruit = $this->openCollectOf(Sector::FRUIT);
		$eCollectVegetable = $this->openCollectOf(Sector::VEGETABLE);

		$formBefore = $this->getForm($this->openCollect(self::WITHOUT_FARM)[1], 'doAnswerCollect');

		$this->assertTrue($this->answerWithoutFarm('zztest.autre@example.org')->notEmpty(), 'une réponse part à une autre adresse que celle du compte');
		$this->assertTrue($this->isToFill(self::WITHOUT_FARM), 'rien ne la rattache au membre : la collecte reste à remplir');

		$eResponse = $this->answerWithoutFarm(self::WITHOUT_FARM);

		if($this->assertTrue($eResponse->notEmpty(), 'une autre part à l\'adresse du compte') === FALSE) {
			return;
		}

		[$data, $list] = $this->openList(self::WITHOUT_FARM);

		$this->assertEquals([FALSE, TRUE], array_map(fn(Collect $eCollect) => $data->cCollectOpen[$eCollect['id']]['toFill'], [$eCollectVegetable, $eCollectFruit]), 'la collecte n\'est plus à remplir, l\'autre si');
		$this->assertTrue(str_contains($list, '>'.s("Répondu").'<'), 'et la liste le dit');

		$page = $this->openCollect(self::WITHOUT_FARM)[1];

		$this->assertEquals([FALSE, FALSE, FALSE], [str_contains($page, ':doAnswerCollect"'), str_contains($page, $eResponse['token']), str_contains($page, '7.77') or str_contains($page, '7,77')], 'sa page n\'a ni formulaire, ni lien, ni prix');

		$responses = $this->countResponses();
		$prices = $this->getPrices(1, '7.77');

		$this->assertEquals([[\FailAction::class, 'Response::answered'], 0], [$this->send(self::WITHOUT_FARM, 'doAnswerCollect', ['price' => $prices] + $formBefore), ResponseLib::countPending($this->getNetwork())], 'la grille restée ouverte dans un autre onglet est refusée');

		ResponseLib::setPending($this->getNetwork(), $this->getGrid(), ['price' => $prices]);

		$this->assertEquals([[\FailAction::class, 'Response::answered'], $responses], [$this->send(self::WITHOUT_FARM, 'doAnswerStructure', ['email' => self::WITHOUT_FARM] + $formBefore), $this->countResponses()], 'l\'étape « Votre ferme » aussi : aucune réponse de plus');

		ResponseLib::clearPending($this->getNetwork());
		CollectResponseLib::exclude($eCollectVegetable, $eResponse);

		$this->assertFalse($this->isToFill(self::WITHOUT_FARM), 'exclue par le réseau, sa réponse n\'en appelle pas une seconde');

		$now = \Clock::datetime();

		$this->setClock(date('Y-m-d H:i:s', \Clock::shift('+1 day')));

		$this->openCollectOf(Sector::VEGETABLE);
		CollectResponseLib::exclude($this->eCollect, $eResponse);

		$this->assertTrue($this->isToFill(self::WITHOUT_FARM), 'exclue d\'une collecte ouverte depuis, où elle n\'a rien envoyé, elle n\'y répond pas');

		$this->setClock($now);
		$this->eCollect = $eCollectVegetable;

		ResponseLib::delete($eResponse);

		$this->assertTrue($this->isToFill(self::WITHOUT_FARM), 'retirée des relevés, elle ne compte plus : la collecte est à remplir');
		$this->assertTrue(str_contains($this->openCollect(self::WITHOUT_FARM)[1], ':doAnswerCollect"'), 'et sa grille revient');

	}

	public function testStoppingIsAlwaysAtHand(): void {

		$this->addMembership(self::PLANNER, \structure\FixtureLib::G3, 'member');

		$this->attachBy(self::PLANNER);

		foreach(['la liste' => $this->openList(...), 'la collecte ouverte' => $this->openCollect(...)] as $screen => $open) {
			$this->assertEquals([TRUE, FALSE], [$this->hasStop($open(self::ADMIN)[1]), $this->hasStop($open(self::PLANNER)[1])], $screen.' le propose à qui gère F1, pas à qui l\'a rattachée sans la gérer');
		}

		$this->removeProductions(\structure\FixtureLib::F1);

		$this->assertTrue($this->hasStop($this->openCollect(self::ADMIN)[1]), 'une ferme sans atelier coté le garde');

		$this->closeRequested();

		$this->assertTrue($this->hasStop($this->openCollect(self::ADMIN)[1]), 'une collecte terminée aussi');

		foreach(CollectLib::getByCommunity($this->getNetwork()) as $eCollect) {
			CollectLib::delete($eCollect);
		}

		[$data, $page] = $this->openList(self::ADMIN);

		$this->assertEquals([0, 0, TRUE], [$data->cCollectOpen->count(), $data->cCollectClosed->count(), $this->hasStop($page)], 'et la liste d\'un réseau sans aucune collecte');

		$form = $this->getForm($page, 'doUpdateContribution');

		$this->assertEquals([(string)\structure\FixtureLib::F1, (string)\structure\FixtureLib::G3, '0'], [$form['id'], $form['community'], $form['contributes']], 'pour F1, dans ce réseau');
		$this->assertEquals(\ReloadAction::class, $this->callRoute('POST', 'quotation/suggestion:doUpdateContribution', $this->getUser(self::ADMIN), [], $form)[0], 'le geste passe');
		$this->assertFalse($this->hasStop($this->openList(self::ADMIN)[1]), 'une ferme qui ne transmet plus n\'a plus rien à arrêter');

	}

	public function testStoppingAimsAtTheFarmShown(): void {

		$this->addMembership(self::ADMIN, \structure\FixtureLib::F2, 'admin');
		$this->addMembership(self::ADMIN, \structure\FixtureLib::F5, 'admin');

		$count = fn(string $page): int => substr_count($page, 'data-ajax-form="/quotation/suggestion:doUpdateContribution"');

		$this->assertEquals(2, $count($this->openList(self::ADMIN)[1]), 'la liste porte les deux fermes qui transmettent');

		foreach([\structure\FixtureLib::F1, \structure\FixtureLib::F2] as $structure) {

			$page = $this->openCollect(self::ADMIN, ['structure' => (string)$structure])[1];

			$this->assertEquals([1, (string)$structure], [$count($page), $this->getForm($page, 'doUpdateContribution')['id']], 'la page ouverte pour la ferme '.$structure.' n\'arrête qu\'elle');

		}

		[$data, $page] = $this->openCollect(self::ADMIN, ['structure' => (string)\structure\FixtureLib::F5]);

		$this->assertEquals([\structure\FixtureLib::F5, 0], [$data->eStructureProducer['id'], $count($page)], 'F5, qui ne transmet rien, n\'a rien à arrêter');

	}

	public function testAnEndedCollectGivesBackThePricesOfTheFarm(): void {

		// Le nombre de prix que la page de la ferme exige, où ils changeront ensuite
		$prices = $this->getPrices(QuotationSetting::MINIMUM_PRICES);

		$this->sendGrid(self::ADMIN, $prices);

		$this->closeRequested();

		$this->setClock(date('Y-m-d', \Clock::shift('+3 days')).' 10:00:00');

		SuggestionLib::updateFromInput($this->getFarm(), ['price' => array_map(fn() => '9', $prices)]);
		$this->forgetMemoization();

		$this->assertEquals(array_fill(0, count($prices), 9.0), array_values($this->getOpenPrices()), 'F1 a changé ses prix depuis');

		$cStructurePriced = $this->openCollect(self::ADMIN)[0]->eCollect['cStructurePriced'];

		$this->assertEquals([\structure\FixtureLib::F1], $cStructurePriced->getIds(), 'F1 avait des prix dans la collecte');

		$cQuotationOwn = $cStructurePriced->first()['cQuotationOwn'];

		$this->assertEquals(
			[array_fill(0, count($prices), 3.5), array_fill(0, count($prices), NULL)],
			[$cQuotationOwn->makeArray(fn(Quotation $eQuotation) => $eQuotation['ownPrivate']), $cQuotationOwn->makeArray(fn(Quotation $eQuotation) => $eQuotation['ownPro'])],
			'la page rend ses prix à la date de la collecte'
		);

		$this->assertTrue($this->openCollect(self::ADMIN_INCOMPLETE)[0]->eCollect['cStructurePriced']->empty(), 'F2 n\'y avait aucun prix : pas de tableau');

		$this->addMembership(self::PLANNER, \structure\FixtureLib::G3, 'member');
		$this->attachBy(self::PLANNER);

		$eCollect = $this->openCollect(self::PLANNER)[0]->eCollect;

		$this->assertEquals([\structure\FixtureLib::F1], $eCollect['cStructureConcerned']->getIds(), 'qui a rattaché F1 sans la gérer lit qu\'elle a répondu');
		$this->assertTrue($eCollect['cStructurePriced']->empty(), 'mais pas ses prix');

	}

	public function testTheConsentScreenSaysWhatStays(): void {

		$this->updateConsent(\structure\FixtureLib::F1, TRUE);
		$this->forgetMemoization();

		$getScreen = function(): string {

			[, $data] = $this->callRoute('GET', 'structure/structure:update', $this->getUser(self::ADMIN), ['id' => (string)\structure\FixtureLib::F1]);

			return new \structure\StructureUi()->getUpdateAdministrative($data->e);

		};

		$sentence = 'les prix que vous transmettez à '.encode($this->getNetwork()['name']);
		$stop = 'data-ajax="/quotation/suggestion:doUpdateContribution"';

		$h = $getScreen();

		$this->assertEquals([TRUE, TRUE], [str_contains($h, $sentence), str_contains($h, $stop)], 'F1 transmet ses prix : l\'écran dit qu\'ils restent, et porte de quoi arrêter');

		\structure\AffiliationLib::setContribution($this->getFarm(), $this->getNetwork(), FALSE);
		$this->forgetMemoization();

		$h = $getScreen();

		$this->assertTrue(str_contains($h, encode($this->getNetwork()['name'])), 'le réseau y est toujours');
		$this->assertEquals([FALSE, FALSE], [str_contains($h, $sentence), str_contains($h, $stop)], 'F1 ne transmet plus rien : ni la phrase ni le geste');

	}

	public function testTheTextOfTheNetworkIsEscaped(): void {

		$eCollect = new Collect(['id' => $this->eCollect['id'], 'name' => 'zzTest <b>nom</b>', 'description' => 'Bonjour <script>alert(1)</script>']);
		CollectLib::update($eCollect, ['name', 'description']);

		$page = $this->openCollect(self::ADMIN)[1];

		$this->assertTrue(str_contains($page, 'zzTest &lt;b&gt;nom&lt;/b&gt;') and str_contains($page, 'Bonjour &lt;script&gt;'), 'le nom et le mot du réseau s\'affichent tels quels');
		$this->assertFalse(str_contains($page, '<b>nom</b>') or str_contains($page, '<script>alert(1)'), 'jamais en balises');

	}

}
?>
