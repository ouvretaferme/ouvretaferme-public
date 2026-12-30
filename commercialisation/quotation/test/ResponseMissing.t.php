<?php
namespace quotation;

/**
 * Ce qu'une ferme n'a pas encore dit, son pays, son code postal et le mode de production d'un atelier à ouvrir, se
 * demande après ses prix, et l'envoi écrit tout ou rien. Un champ refusé garde les prix en attente. La collecte juge
 * la ferme sur ce qu'elle vient de dire. Un atelier ne s'ouvre que pour une filière commune où la ferme donne un prix,
 * et le mode de production ne se demande qu'à ce moment-là.
 *
 * Chaque envoi part du formulaire que la page rend. Le décor et le jeu des routes viennent de `ResponseRouteTest` : F2
 * est dans le réseau G3 sans pays confirmé, sans code postal et sans accord au partage de ses données, F1 y est avec une
 * identité complète. Ni l'une ni l'autre n'a d'atelier au départ de chaque cas.
 *
 * Lancement : dev/test package=quotation file=ResponseMissing
 */
class ResponseMissingTest extends ResponseRouteTest {

	const ADMIN_COMPLETE = 'decor.f1.admin@example.org';

	const ADMIN = 'decor.f2.admin@example.org';

	/** La cotation de la filière propre au réseau, sans atelier. */
	private Quotation $eQuotationNetwork;

	public function setUp(): void {

		parent::setUp();

		$this->seedGrid();
		$this->eQuotationNetwork = $this->createQuotationNetwork($this->getNetwork());

		foreach([\structure\FixtureLib::F1, \structure\FixtureLib::F2] as $structure) {
			$this->removeProductions($structure);
			$this->removePrices($structure);
		}

	}

	private function getKey(string $sector = Sector::VEGETABLE): string {
		return $this->getGrid()->find(fn(Quotation $eQuotation) => $eQuotation['sector']->is($this->getSectorBase($sector)), limit: 1)['id'].'_'.Suggestion::PRIVATE;
	}

	private function getKeyNetwork(): string {
		return $this->eQuotationNetwork['id'].'_'.Suggestion::PRIVATE;
	}

	/** Le mode et les départements se posent à l'ouverture : le test les change pour ne pas ouvrir une seconde collecte. */
	private function setScope(array $values): void {

		CollectLib::update(new Collect(['id' => $this->eCollect['id']] + $values), array_keys($values));
		$this->forgetMemoization();

	}

	/** Un prix en cours, comme la ferme l'a donné sur une grille. */
	private function addPrice(int $structure, string $key, string $price): void {

		$cQuotation = $this->getGrid();

		SuggestionLib::fillOpen($this->getFarm($structure), $cQuotation);
		SuggestionLib::updateGrid($this->getFarm($structure), $cQuotation, ['price' => [$key => $price]], minimum: 0);

		$this->forgetMemoization();

	}

	/** Tout ce que l'envoi peut écrire sur la ferme. */
	private function getState(int $structure): array {

		$eStructure = \structure\Structure::model()
			->select(['legalCountry', 'verifiedCountry', 'legalPostcode', 'consentData'])
			->whereId($structure)
			->get();

		return [
			'country' => $eStructure['legalCountry']['id'],
			'verified' => $eStructure['verifiedCountry'],
			'postcode' => $eStructure['legalPostcode'],
			'consent' => $eStructure['consentData'],
			'productions' => $this->getProductions($structure),
			'prices' => $this->getOpenPrices($structure),
		];

	}

	private function assertIncomplete(): bool {

		$state = $this->getState(\structure\FixtureLib::F2);

		return $this->assertDecorPresent(
			$state['verified'] === FALSE and $state['postcode'] === NULL and $state['consent'] !== TRUE and $state['productions'] === [],
			'F2 n\'a ni pays confirmé, ni code postal, ni accord, ni atelier'
		);

	}

	public function testWhatIsMissingIsAskedAfterThePrices(): void {

		if($this->assertIncomplete() === FALSE) {
			return;
		}

		$f2 = \structure\FixtureLib::F2;
		$key = $this->getKey();
		$before = $this->getState($f2);
		$sectors = array_keys(FollowLib::getByStructure($this->getFarm($f2)));

		[$action, $url] = $this->sendPrices(self::ADMIN, [$key => '4.5']);

		$this->assertEquals(\RedirectAction::class, $action, 'la grille mène à l\'étape suivante');
		$this->assertTrue(str_ends_with((string)$url, '/'.$this->eCollect['hash'].'?step=structure&structure='.$f2), 'celle de F2, lu : '.json_encode($url));
		$this->assertEquals([$before, [$key => '4.5']], [$this->getState($f2), ResponseLib::getPending($this->getNetwork())], 'rien n\'est écrit, et le prix attend');

		$page = $this->renderStep(self::ADMIN, $f2);
		$form = $this->getForm($page, 'doStructure');

		$this->assertEquals([(string)$f2, (string)\user\UserSetting::FR, ''], [$form['structure'] ?? NULL, $form['legalCountry'] ?? NULL, $form['legalPostcode'] ?? NULL], 'l\'étape propose le pays présumé et demande le code postal');
		// Le mode de production proposé est celui que la ferme a déclaré sur sa fiche, comme à l'ajout d'un atelier
		$this->assertEquals($this->getFarm($f2)['organic'], $form['organic'] ?? NULL, 'et le mode de production de sa fiche');

		$valid = ['legalCountry' => (string)\user\UserSetting::FR, 'legalPostcode' => '63450', 'organic' => \structure\Structure::YES];

		foreach([
			'sans pays' => [['legalCountry' => ''], 'legalCountry'],
			'un pays sans relevé' => [['legalCountry' => (string)$this->getCountry('DE')], 'Contribute::legalCountry.covered'],
			'sans code postal' => [['legalPostcode' => ''], 'postcodeRequired'],
			'un code postal qui ne désigne aucun département' => [['legalPostcode' => '99999'], 'postcodeUnknown'],
			'sans mode de production' => [['organic' => ''], 'Structure::organic.required'],
			'un mode de production inconnu' => [['organic' => 'zz'], 'Structure::organic.'],
		] as $case => [$values, $name]) {

			[$action, $fail] = $this->sendStep(self::ADMIN, $f2, $values + $valid);

			$this->assertEquals(\FailAction::class, $action, $case.' : refusé');
			$this->assertTrue(str_contains((string)$fail, $name), $case.' : par son nom, lu : '.json_encode($fail));
			$this->assertEquals([$before, [$key => '4.5']], [$this->getState($f2), ResponseLib::getPending($this->getNetwork())], $case.' : rien n\'est écrit, et le prix attend toujours');

		}

		$this->assertEquals(\ViewAction::class, $this->sendStep(self::ADMIN, $f2, $valid)[0], 'l\'étape remplie passe');

		$this->assertEquals([
			'country' => \user\UserSetting::FR,
			'verified' => TRUE,
			'postcode' => '63450',
			'consent' => $before['consent'],
			'productions' => ['maraichage' => \structure\Production::YES],
			'prices' => [$key => 4.5],
		], $this->getState($f2), 'le pays est confirmé, l\'atelier ouvert en bio, le prix en cours, et l\'accord n\'a pas bougé');

		$this->assertEquals([$this->getSectorBase(Sector::VEGETABLE)['id']], array_values(array_diff(array_keys(FollowLib::getByStructure($this->getFarm($f2))), $sectors)), 'la filière du prix est suivie, elle seule');
		$this->assertEquals([], ResponseLib::getPending($this->getNetwork()), 'plus aucun prix n\'attend');
		$this->assertTrue($this->isAnswered($this->getUser(self::ADMIN), $f2), 'et la collecte dit F2 répondue');

		$state = $this->getState($f2);

		// Le même formulaire, resté dans un autre onglet
		[$action, $url] = $this->callRoute('POST', $this->getPath(':doStructure'), $this->getUser(self::ADMIN), [], $valid + $form);

		$this->assertEquals(\RedirectAction::class, $action, 'un second envoi ramène à la grille');
		$this->assertTrue(str_contains((string)$url, '?step=prices&structure='.$f2), 'de F2, lu : '.json_encode($url));
		$this->assertEquals($state, $this->getState($f2), 'et n\'écrit rien');

	}

	private function getCountry(string $code): int {
		return \user\CountryLib::getAll()->find(fn(\user\Country $eCountry) => $eCountry['code'] === $code, limit: 1)['id'];
	}

	/** Hors de France, le code postal ne situe pas les prix : il ne se demande pas et ne s'écrit pas. */
	public function testAFarmOutsideFranceGivesNoPostcode(): void {

		if($this->assertIncomplete() === FALSE) {
			return;
		}

		$f2 = \structure\FixtureLib::F2;

		$this->sendPrices(self::ADMIN, [$this->getKey() => '4.5']);

		$this->assertEquals(\ViewAction::class, $this->sendStep(self::ADMIN, $f2, ['legalCountry' => (string)$this->getCountry('BE'), 'legalPostcode' => '', 'organic' => \structure\Structure::NO])[0], 'la réponse passe sans code postal');

		$state = $this->getState($f2);

		$this->assertEquals([$this->getCountry('BE'), TRUE, NULL, ['maraichage' => \structure\Production::NO]], [$state['country'], $state['verified'], $state['postcode'], $state['productions']], 'la ferme est en Belgique, son atelier en conventionnel');

	}

	/**
	 * La collecte ne vise qu'un département, ou que les fermes en bio : F2 la voit tant qu'elle n'a rien dit, et sa
	 * réponse la met dedans ou dehors.
	 */
	public function testTheCollectJudgesWhatTheFarmSays(): void {

		if($this->assertIncomplete() === FALSE) {
			return;
		}

		$f2 = \structure\FixtureLib::F2;
		$key = $this->getKey();
		$valid = ['legalCountry' => (string)\user\UserSetting::FR, 'legalPostcode' => '69003', 'organic' => \structure\Structure::YES];
		$before = $this->getState($f2);

		$this->setScope(['departments' => ['69'], 'organic' => Collect::YES]);

		$this->assertEquals(\RedirectAction::class, $this->sendPrices(self::ADMIN, [$key => '4.5'])[0], 'la collecte demande F2, qui n\'a encore rien dit');

		foreach(['hors du département' => ['legalPostcode' => '63450'], 'en conventionnel' => ['organic' => \structure\Structure::NO]] as $case => $values) {
			$this->assertEquals([\FailAction::class, 'Response::structureOutside'], $this->sendStep(self::ADMIN, $f2, $values + $valid), $case.' : la collecte ne demande pas cette ferme');
			$this->assertEquals([$before, [$key => '4.5']], [$this->getState($f2), ResponseLib::getPending($this->getNetwork())], $case.' : rien n\'est écrit, et le prix attend');
		}

		$this->assertEquals(\ViewAction::class, $this->sendStep(self::ADMIN, $f2, $valid)[0], 'dans le département et en bio, la réponse passe');
		$this->assertEquals([$key => 4.5], $this->getOpenPrices($f2), 'et le prix est en cours');

	}

	/** Un envoi que la page a préparé, et ce qu'il refuse quand `$meanwhile` a écrit avant que son tour vienne. */
	private function answerAfter(string $email, int $structure, \Closure $meanwhile, array $input): \FailWatch {

		$eUser = $this->getUser($email);
		$eCollect = CollectLib::getByIdForCommunity($this->getNetwork(), $this->eCollect['id']);
		$cQuotation = $this->getGrid();
		$eStructureProducer = CollectLib::getStructureResponse(CollectLib::getStructuresResponse($this->getNetwork(), $eUser, $eCollect)[0], $structure);
		SuggestionLib::fillOpen($eStructureProducer, $cQuotation);

		$meanwhile();
		$this->forgetMemoization();

		$eStructureCommunity = $this->getNetwork();
		$eStructureCommunity['community'] = \structure\CommunityLib::getByStructure($eStructureCommunity);

		$fw = new \FailWatch();

		try {
			ResponseLib::answerStructure($eStructureCommunity, $eUser, $eCollect, $eStructureProducer, $cQuotation, $input + ['sharing' => $eStructureProducer['sharing']]);
		} catch(\FailAction) {
		}

		return $fw;

	}

	/** Un associé a confirmé le pays pendant que l'envoi attendait son tour : ce qu'il a dit ne se réécrit pas. */
	public function testACountryConfirmedMeanwhileStays(): void {

		if($this->assertIncomplete() === FALSE) {
			return;
		}

		$f2 = \structure\FixtureLib::F2;
		$before = $this->getState($f2);

		$fw = $this->answerAfter(self::ADMIN, $f2, function() use($f2): void {

			// Sans build() : le test écrit ce que la page de paramétrage de la ferme aurait enregistré
			$eStructureConfirmed = $this->getFarm($f2);
			$eStructureConfirmed['verifiedCountry'] = TRUE;
			\structure\StructureLib::update($eStructureConfirmed, ['verifiedCountry']);

		}, [
			'price' => [$this->getKey() => '4.5'],
			'legalCountry' => (string)$this->getCountry('BE'),
			'organic' => \structure\Structure::NO,
		]);

		$this->assertTrue($fw->has('Response::structureChanged'), 'l\'envoi dit que la ferme a changé, lu : '.json_encode($fw->get()));
		$this->assertEquals(array_replace($before, ['verified' => TRUE]), $this->getState($f2), 'le pays confirmé reste, et rien d\'autre ne s\'écrit');

	}

	/**
	 * Le réseau réserve sa collecte au bio pendant que l'envoi d'une ferme qui n'a dit son mode nulle part attendait son
	 * tour : elle garde le bénéfice de ce qu'elle n'a pas dit à l'affichage, pas à l'enregistrement.
	 */
	public function testACollectRestrictedMeanwhileRefuses(): void {

		$f1 = \structure\FixtureLib::F1;
		$input = ['price' => [$this->getKeyNetwork() => '12']];
		$before = $this->getState($f1);

		$fw = $this->answerAfter(self::ADMIN_COMPLETE, $f1, fn() => $this->setScope(['organic' => Collect::YES]), $input);

		$this->assertTrue($fw->has('Response::structureOutside'), 'la collecte ne la demande plus, lu : '.json_encode($fw->get()));
		$this->assertEquals($before, $this->getState($f1), 'et rien n\'est écrit');

		$this->setScope(['organic' => Collect::ALL]);

		$fw = $this->answerAfter(self::ADMIN_COMPLETE, $f1, fn() => NULL, $input);

		$this->assertTrue($fw->ok(), 'rouverte à toutes, le même envoi passe, lu : '.json_encode($fw->get()));
		$this->assertEquals([$this->getKeyNetwork() => 12.0], $this->getOpenPrices($f1), 'et le prix est en cours');

	}

	/** Retirer ses prix ne demande rien, et vider une case parmi d'autres la retire au bout de l'étape. */
	public function testAnEmptiedCell(): void {

		if($this->assertIncomplete() === FALSE) {
			return;
		}

		$f2 = \structure\FixtureLib::F2;
		$key = $this->getKey();
		$keyFruit = $this->getKey(Sector::FRUIT);

		$this->addPrice($f2, $key, '4.5');

		$before = $this->getState($f2);

		if($this->assertDecorPresent($before['prices'] === [$key => 4.5], 'F2 a un prix en cours') === FALSE) {
			return;
		}

		$this->assertEquals(\RedirectAction::class, $this->sendPrices(self::ADMIN, [$key => '', $keyFruit => '2'])[0], 'une case vidée et une autre remplie mènent à l\'étape');
		$this->assertEquals($before, $this->getState($f2), 'où rien n\'est encore retiré');

		$this->assertEquals(\ViewAction::class, $this->sendPrices(self::ADMIN, [$key => '', $keyFruit => ''])[0], 'une grille vidée s\'envoie sans étape');
		$this->assertEquals(array_replace($before, ['prices' => []]), $this->getState($f2), 'le prix est retiré, et rien d\'autre ne s\'écrit');

		$this->addPrice($f2, $key, '4.5');

		$this->sendPrices(self::ADMIN, [$key => '', $keyFruit => '2']);
		$this->assertEquals(\ViewAction::class, $this->sendStep(self::ADMIN, $f2, ['legalPostcode' => '63450', 'organic' => \structure\Structure::NO])[0], 'l\'étape remplie passe');
		$this->assertEquals([[$keyFruit => 2.0], ['arboriculture' => \structure\Production::NO]], [$this->getOpenPrices($f2), $this->getProductions($f2)], 'la case vidée est retirée, l\'autre en cours, avec son seul atelier');

	}

	/**
	 * Une ferme sans atelier ne donne un prix qu'à la filière propre au réseau, qui n'en ouvre pas : une collecte en bio
	 * n'a nulle part où lire son mode, une collecte ouverte à toutes ne le lit pas.
	 */
	public function testANetworkSectorOpensNoProduction(): void {

		$f1 = \structure\FixtureLib::F1;
		$key = $this->getKeyNetwork();
		$before = $this->getState($f1);

		$this->setScope(['organic' => Collect::YES]);

		$this->assertEquals([\FailAction::class, 'Response::productionRequired'], $this->sendPrices(self::ADMIN_COMPLETE, [$key => '12']), 'la collecte en bio la refuse, sur ses prix');
		$this->assertEquals([$before, []], [$this->getState($f1), ResponseLib::getPending($this->getNetwork())], 'rien n\'est écrit ni en attente');
		$this->assertTrue(str_contains(AlertUi::getError('Response::productionRequired')($this->getFarm($f1)), \structure\StructureUi::urlSettingsProduction($this->getFarm($f1))), 'et le refus mène à ses ateliers');

		$this->setScope(['organic' => Collect::ALL]);

		$this->assertEquals(\RedirectAction::class, $this->sendPrices(self::ADMIN_COMPLETE, [$key => '12'])[0], 'la collecte ouverte à toutes la reçoit');
		$this->assertFalse(array_key_exists('organic', $this->getForm($this->renderStep(self::ADMIN_COMPLETE, $f1), 'doStructure')), 'sans lui demander un mode qui ne servirait à rien');
		$this->assertEquals(\ViewAction::class, $this->sendStep(self::ADMIN_COMPLETE, $f1, [])[0], 'et l\'enregistre');
		$this->assertEquals(array_replace($before, ['prices' => [$key => 12.0]]), $this->getState($f1), 'le prix est en cours, sans atelier');

	}

	/**
	 * Une ferme qui suit les légumes et répond aussi dans la filière propre au réseau, que sa page de saisie ne montre
	 * pas : la confirmation du jour compte ses deux prix.
	 */
	public function testTheConfirmationCountsThePricesOfTheNetwork(): void {

		if($this->assertIncomplete() === FALSE) {
			return;
		}

		$f2 = \structure\FixtureLib::F2;
		$key = $this->getKey();
		$keyNetwork = $this->getKeyNetwork();

		$this->sendPrices(self::ADMIN, [$key => '4.5', $keyNetwork => '12']);
		$this->assertEquals(\ViewAction::class, $this->sendStep(self::ADMIN, $f2, ['legalPostcode' => '63450', 'organic' => \structure\Structure::NO])[0], 'la réponse passe');
		$this->assertEquals([$key => 4.5, $keyNetwork => 12.0], $this->getOpenPrices($f2), 'les deux prix sont en cours');

		$this->assertFalse(SuggestionLib::getByStructure($this->getFarm($f2))->offsetExists($this->eQuotationNetwork['id']), 'la page de saisie de F2 ne montre pas la filière du réseau');

		$eSubmission = Submission::model()
			->select(['prices'])
			->whereStructure($f2)
			->whereConfirmedAt(\Clock::date())
			->whereQuotation(NULL)
			->get();

		$this->assertEquals(2, $eSubmission->empty() ? NULL : $eSubmission['prices'], 'la confirmation compte les deux prix');

	}

	/** Un élevage en bio, sans atelier coté : la collecte lit son mode sur l'atelier qu'il a. */
	public function testAnOrganicLivestockFarm(): void {

		$f1 = \structure\FixtureLib::F1;
		$key = $this->getKeyNetwork();

		$this->addProduction($f1, 'bovin', \structure\Production::YES);
		$this->setScope(['organic' => Collect::YES]);

		$this->assertEquals(\RedirectAction::class, $this->sendPrices(self::ADMIN_COMPLETE, [$key => '12'])[0], 'la collecte en bio reçoit ses prix');
		$this->assertFalse(array_key_exists('organic', $this->getForm($this->renderStep(self::ADMIN_COMPLETE, $f1), 'doStructure')), 'sans lui redemander son mode');
		$this->assertEquals(\ViewAction::class, $this->sendStep(self::ADMIN_COMPLETE, $f1, [])[0], 'et les enregistre');
		$this->assertEquals([[$key => 12.0], ['bovin' => \structure\Production::YES]], [$this->getOpenPrices($f1), $this->getProductions($f1)], 'le prix est en cours, sans autre atelier');

	}

	/** Un élevage conventionnel peut avoir ses légumes en bio : sa réponse porte sur l'atelier qui s'ouvre, elle seule. */
	public function testAConventionalLivestockFarmWithOrganicVegetables(): void {

		$f1 = \structure\FixtureLib::F1;
		$key = $this->getKey();

		$this->addProduction($f1, 'bovin', \structure\Production::NO);
		$this->setScope(['organic' => Collect::YES]);

		$before = $this->getState($f1);

		$this->sendPrices(self::ADMIN_COMPLETE, [$key => '3']);

		$page = $this->renderStep(self::ADMIN_COMPLETE, $f1);

		$this->assertTrue(str_contains($page, '<b>'.\structure\ProductionUi::get('maraichage').'</b>'), 'l\'étape nomme l\'atelier qui sera ajouté');
		$this->assertEquals([\FailAction::class, 'Response::structureOutside'], $this->sendStep(self::ADMIN_COMPLETE, $f1, ['organic' => \structure\Structure::NO]), 'des légumes en conventionnel : la collecte en bio ne la demande pas');
		$this->assertEquals($before, $this->getState($f1), 'et rien n\'est écrit');

		$this->assertEquals(\ViewAction::class, $this->sendStep(self::ADMIN_COMPLETE, $f1, ['organic' => \structure\Structure::YES])[0], 'des légumes en bio : la réponse passe');
		$this->assertEquals([[$key => 3.0], ['bovin' => \structure\Production::NO, 'maraichage' => \structure\Production::YES]], [$this->getOpenPrices($f1), $this->getProductions($f1)], 'l\'atelier de maraichage s\'ouvre en bio, l\'élevage reste en conventionnel');

	}

	/** L'étape d'une ferme, postée par l'administrateur d'une autre. */
	public function testAnotherFarmGetsNothing(): void {

		if($this->assertIncomplete() === FALSE) {
			return;
		}

		$before = $this->getState(\structure\FixtureLib::F2);

		$this->sendPrices(self::ADMIN_COMPLETE, [$this->getKey() => '3']);

		$this->assertEquals([\NotExpectedAction::class, NULL], $this->sendStep(self::ADMIN_COMPLETE, \structure\FixtureLib::F1, [
			'structure' => (string)\structure\FixtureLib::F2,
			'legalCountry' => (string)\user\UserSetting::FR,
			'legalPostcode' => '63450',
			'organic' => \structure\Structure::NO,
		]), 'l\'envoi est refusé');

		$this->assertEquals([$before, []], [$this->getState(\structure\FixtureLib::F2), $this->getOpenPrices()], 'et n\'écrit rien, ni sur F2 ni sur F1');

	}

}
?>
