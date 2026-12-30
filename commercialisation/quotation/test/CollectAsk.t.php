<?php
namespace quotation;

/**
 * Une collecte n'écrit aux fermes que lorsqu'elle a un prix à leur demander.
 *
 * Ce qui s'y prouve :
 * 1. sans aucun prix à demander, ni la demande, ni la relance, ni l'invitation ne part, et rien ne s'écrit :
 *    toutes les filières désactivées, aucune cotation de saison, toutes les cotations désactivées, filière sans
 *    cotation. La cause levée, les trois partent ;
 * 2. la page de la collecte dit la cause, n'ouvre plus aucun des trois envois, et les rend une fois la cause
 *    levée ;
 * 3. les panneaux et les actions refusent de même, et un membre du réseau est refusé sur son droit, quel que
 *    soit l'état de la collecte ;
 * 4. la saison annonce le premier mois où une cotation revient, d'une année sur l'autre comprise, et c'est
 *    celle que le réseau a donnée à la cotation ;
 * 5. une collecte qui nomme ses filières les demande encore une fois désactivées : ce qui lui manque ensuite, ce
 *    sont des cotations ;
 * 6. un réseau sans filière active n'ouvre pas de collecte, ni par le panneau, ni à l'envoi d'un formulaire
 *    resté ouvert, ni à partir d'une collecte passée.
 *
 * Décor : `CommunityDecorTest`. Aucun message ne part : les adresses sont en example.org, que
 * `MailSetting::$devSendOnly` ne laisse pas sortir en dev.
 *
 * Lancement : dev/test package=quotation file=CollectAsk
 */
class CollectAskTest extends CommunityDecorTest {

	const EMAIL_INVITED = 'zztest.demande@example.org';

	/**
	 * 1. Les trois envois, pour chaque cause.
	 */
	public function testNothingLeavesWithoutAPriceToAsk(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		foreach($this->getCauses() as $label => $seedCause) {

			[$missing, $phrase, $eSector, $close, $open] = $seedCause();

			$eCollect = $this->seedCollectAsk($eSector);
			$eCollectRequested = $this->seedCollectAsk($eSector, requested: TRUE);

			$close();

			$this->assertEquals('Collect::missing', $this->getRefusal(fn() => CollectLib::request($this->eStructureNetwork, $eCollect)), $label.' : la demande est refusée');
			$this->assertEquals(NULL, $this->read($eCollect)['requestedAt'], $label.' : la collecte reste à demander');
			$this->assertEquals($missing, $eCollect['missing'], $label.' : la cause est la bonne');

			$this->assertEquals('Collect::missing', $this->getRefusal(fn() => CommunityLib::remindQuotation($this->eStructureNetwork, $eCollectRequested)), $label.' : la relance est refusée');
			$this->assertEquals('Collect::missing', $this->getRefusal(fn() => InvitationLib::inviteCommunity($this->eStructureNetwork, self::EMAIL_INVITED, $eCollect)), $label.' : l\'invitation est refusée');

			$this->assertEquals(0, $this->countMails($eCollect) + $this->countMails($eCollectRequested), $label.' : aucun message n\'est écrit');
			$this->assertEquals(0, InvitationLib::getByCommunity($this->eStructureNetwork)->count(), $label.' : aucune invitation non plus');

			$open();

			$this->assertEquals(NULL, $this->getRefusal(fn() => CollectLib::request($this->eStructureNetwork, $eCollect)), $label.' levée : la demande part');
			$this->assertTrue($this->read($eCollect)['requestedAt'] !== NULL, $label.' levée : et marque la collecte');
			$this->assertTrue($this->countMails($eCollect) > 0, $label.' levée : avec ses messages');

			$this->assertEquals(NULL, $this->getRefusal(fn() => CommunityLib::remindQuotation($this->eStructureNetwork, $eCollectRequested)), $label.' levée : la relance part');

			$this->assertEquals(NULL, $this->getRefusal(fn() => InvitationLib::inviteCommunity($this->eStructureNetwork, self::EMAIL_INVITED, $eCollect)), $label.' levée : l\'invitation part');
			$this->assertEquals([self::EMAIL_INVITED], InvitationLib::getByCommunity($this->eStructureNetwork)->getColumn('email'), $label.' levée : et s\'écrit');

			$this->startAgain();

		}

	}

	/**
	 * 2. Ce que la page de la collecte dit et ouvre.
	 */
	public function testPageSaysTheCauseAndClosesTheSends(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		foreach($this->getCauses() as $label => $seedCause) {

			[$missing, $phrase, $eSector, $close, $open] = $seedCause();

			$eCollect = $this->seedCollectAsk($eSector);
			$eCollectRequested = $this->seedCollectAsk($eSector, requested: TRUE);

			$close();

			$page = $this->render($eCollect).$this->render($eCollectRequested);

			$this->assertEquals(2, substr_count($page, $phrase), $label.' : chaque page dit la cause une fois');
			$this->assertEquals([], $this->getSends($page), $label.' : aucun envoi ne s\'ouvre');

			$open();

			$page = $this->render($eCollect).$this->render($eCollectRequested);

			$this->assertFalse(str_contains($page, $phrase), $label.' levée : la cause n\'est plus dite');
			$this->assertEquals(['inviteCollect', 'remindCollect', 'requestCollect'], $this->getSends($page), $label.' levée : les trois envois s\'ouvrent');

			$this->startAgain();

		}

	}

	/**
	 * 3. Les panneaux et les actions, le droit avant l'état.
	 */
	public function testPanelsAndActionsRefuse(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eCollect = $this->seedCollectAsk();
		$eCollectRequested = $this->seedCollectAsk(requested: TRUE);

		$plays = [
			['GET', 'requestCollect', $eCollect],
			['GET', 'remindCollect', $eCollectRequested],
			['GET', 'inviteCollect', $eCollect],
			['POST', 'doRemind', $eCollectRequested],
			['POST', 'doInvite', $eCollect],
			['POST', 'doRequestCollect', $eCollect],
		];

		$this->disableSectors();

		foreach($plays as [$method, $page, $eCollectPlayed]) {
			$this->assertEquals(\NotAllowedAction::class, $this->play($method, $this->eUserMember, $page, ['collect' => $eCollectPlayed['id'], 'emails' => self::EMAIL_INVITED]), $page.' : un membre est refusé sur son droit');
			$this->assertEquals('Collect::missing', $this->play($method, $this->eUserAdmin, $page, ['collect' => $eCollectPlayed['id'], 'emails' => self::EMAIL_INVITED]), $page.' : l\'administrateur, sur l\'état de la collecte');
		}

		$this->enableSectors();

		foreach($plays as [$method, $page, $eCollectPlayed]) {
			$this->assertEquals(($method === 'GET') ? \ViewAction::class : \ReloadAction::class, $this->play($method, $this->eUserAdmin, $page, ['collect' => $eCollectPlayed['id'], 'emails' => self::EMAIL_INVITED]), $page.' : une filière réactivée, il passe');
		}

	}

	/**
	 * 4. Le mois du retour.
	 */
	public function testSeasonNamesTheMonthOfReturn(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eSector = $this->seedSector();
		$this->seedQuotation($eSector, 'zzTest printemps', [3, 4]);
		$this->seedQuotation($eSector, 'zzTest rentrée', [9]);

		$eCollect = $this->seedCollectAsk($eSector);

		$getMissing = function(string $date) use($eCollect): array {

			$this->setClock($date.' 10:00:00');

			ResponseLib::fillMissing($this->eStructureNetwork, $eCollect);

			return [$eCollect['missing'], $eCollect['missingUntil']];

		};

		$this->assertEquals([NULL, NULL], $getMissing('2026-04-30'), 'en avril, une cotation est de saison');
		$this->assertEquals([Collect::MISSING_SEASON, 9], $getMissing('2026-05-01'), 'en mai, la prochaine revient en septembre');
		$this->assertEquals([NULL, NULL], $getMissing('2026-09-01'), 'en septembre, elle est là');
		$this->assertEquals([Collect::MISSING_SEASON, 3], $getMissing('2026-12-10'), 'en décembre, la prochaine revient en mars de l\'année suivante');
		$this->assertTrue(str_contains(CollectUi::getMissing($eCollect), 'avant mars'), 'et la phrase nomme le mois');

		// La saison que le réseau a donnée à une cotation générale vaut pour sa collecte.
		$eQuotation = $this->createQuotationBase('zzTest saison du réseau', range(1, 12), Sector::VEGETABLE);

		$eSectorVegetable = $this->getSectorBase(Sector::VEGETABLE);
		$eCollectVegetable = $this->seedCollectAsk($eSectorVegetable);

		foreach($this->getQuotationsGeneral($eSectorVegetable) as $eQuotationGeneral) {

			if($eQuotationGeneral->is($eQuotation) === FALSE) {
				CommunityLib::updateExclusion($this->eStructureNetwork, ['quotation' => $eQuotationGeneral['id']], FALSE);
			}

		}

		ResponseLib::fillMissing($this->eStructureNetwork, $eCollectVegetable);

		$this->assertEquals([NULL, NULL], [$eCollectVegetable['missing'], $eCollectVegetable['missingUntil']], 'une cotation générale de toute l\'année se demande en décembre');

		CommunityLib::updateSeason($this->eStructureNetwork, ['quotation' => $eQuotation['id'], 'seasonMonths' => ['6', '7']]);

		ResponseLib::fillMissing($this->eStructureNetwork, $eCollectVegetable);

		$this->assertEquals([Collect::MISSING_SEASON, 6], [$eCollectVegetable['missing'], $eCollectVegetable['missingUntil']], 'le réseau l\'a mise de saison en juin');

	}

	/**
	 * 5. La filière nommée, désactivée après l'ouverture.
	 */
	public function testANamedSectorIsStillAskedOnceDisabled(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$this->createQuotationBase('zzTest toute l\'année', range(1, 12), Sector::VEGETABLE);

		$eSector = $this->getSectorBase(Sector::VEGETABLE);
		$eCollect = $this->seedCollectAsk($eSector);

		$this->disableSectors();

		ResponseLib::fillMissing($this->eStructureNetwork, $eCollect);

		$this->assertEquals(NULL, $eCollect['missing'], 'la collecte demande encore ses prix');

		$this->enableSectors();

		$eCollectAll = $this->seedCollectAsk();

		foreach(SectorLib::getByCommunity($this->eStructureNetwork) as $eSectorEnabled) {

			foreach($this->getQuotationsGeneral($eSectorEnabled) as $eQuotation) {
				CommunityLib::updateExclusion($this->eStructureNetwork, ['quotation' => $eQuotation['id']], FALSE);
			}

		}

		ResponseLib::fillMissing($this->eStructureNetwork, $eCollectAll);

		$this->assertEquals(Collect::MISSING_QUOTATION, $eCollectAll['missing'], 'sur toutes les filières, actives, ce sont les cotations qui manquent');

		$this->disableSectors();

		ResponseLib::fillMissing($this->eStructureNetwork, $eCollect);
		ResponseLib::fillMissing($this->eStructureNetwork, $eCollectAll);

		$this->assertEquals([Collect::MISSING_QUOTATION, Collect::MISSING_SECTOR], [$eCollect['missing'], $eCollectAll['missing']], 'les filières désactivées à leur tour, c\'est la cause de la seule collecte ouverte sur toutes');

	}

	/**
	 * 6. L'ouverture.
	 */
	public function testNoCollectOpensWithoutAnActiveSector(): void {

		if($this->assertSeed() === FALSE) {
			return;
		}

		$eCollectPast = $this->seedCollect(date('Y-m-d', \Clock::shift('-3 days')), FALSE, 'zzTest collecte passée');
		$eCollectOpen = $this->seedCollectAsk();

		$input = [
			'name' => 'zzTest collecte postée',
			'endsAt' => date('Y-m-d', \Clock::shift('+3 days')),
			'scope' => CollectLib::SCOPE_ALL,
			'sectors' => SectorLib::getByCommunity($this->eStructureNetwork)->getIds(),
		];

		$getPage = fn(): \stdClass => $this->callRoute($this->eUserAdmin, $this->getPath());

		$this->assertTrue($getPage()->hasSector, 'le réseau a des filières actives');

		$this->disableSectors();

		$data = $getPage();

		$this->assertFalse($data->hasSector, 'il n\'en a plus');

		foreach([
			'une collecte en cours' => [$data->cCollectOpen, $data->cCollectClosed],
			'aucune en cours' => [new \Collection(), $data->cCollectClosed],
			'aucune collecte' => [new \Collection(), new \Collection()],
		] as $label => [$cCollectOpen, $cCollectClosed]) {

			$h = $this->renderList($data, $cCollectOpen, $cCollectClosed);

			$this->assertEquals(0, substr_count($h, 'community:openCollect?id='.$this->eStructureNetwork['id'].'"'), $label.' : aucun bouton n\'ouvre une collecte');
			$this->assertEquals(1, substr_count($h, 'Toutes les filières sont désactivées. Réactivez-en au moins une pour ouvrir une collecte.'), $label.' : l\'écran dit ce qui manque, une fois');
			$this->assertTrue(str_contains($h, 'href="'.CommunityUi::urlTab($this->eStructureNetwork, 'sectors').'"'), $label.' : et mène aux filières');

		}

		$this->assertEquals(\NotAllowedAction::class, $this->play('GET', $this->eUserMember, 'openCollect'), 'un membre est refusé sur son droit');
		$this->assertEquals('Collect::sectorsDisabled', $this->play('GET', $this->eUserAdmin, 'openCollect'), 'le panneau ne s\'ouvre pas');
		$this->assertEquals('Collect::sectorsDisabled', $this->play('GET', $this->eUserAdmin, 'openCollect', ['from' => $eCollectPast['id']]), 'ni à partir d\'une collecte passée');
		$this->assertEquals('Collect::sectorsDisabled', $this->play('POST', $this->eUserAdmin, 'doOpenCollect', $input), 'le formulaire resté ouvert est refusé');
		$this->assertEquals([$eCollectPast['id'], $eCollectOpen['id']], $this->sorted(CollectLib::getByCommunity($this->eStructureNetwork)->getIds()), 'et n\'ouvre rien');

		$this->enableSectors();

		$data = $getPage();

		$this->assertEquals(1, substr_count($this->renderList($data, $data->cCollectOpen, $data->cCollectClosed), 'community:openCollect?id='.$this->eStructureNetwork['id'].'"'), 'les filières réactivées, le bouton ouvre de nouveau');
		$this->assertEquals(\ViewAction::class, $this->play('GET', $this->eUserAdmin, 'openCollect'), 'le panneau aussi');
		$this->assertEquals(\ReloadAction::class, $this->play('POST', $this->eUserAdmin, 'doOpenCollect', $input), 'et le même formulaire passe');
		$this->assertEquals(3, CollectLib::getByCommunity($this->eStructureNetwork)->count(), 'une collecte de plus');

	}

	/**
	 * Chaque cause, à poser à son tour : sa phrase, la filière que la collecte demande (vide pour toutes), le geste
	 * qui la crée et celui qui la lève.
	 */
	private function getCauses(): array {

		$month = (int)\Clock::format('n');
		$monthReturn = ($month + 1) % 12 + 1;

		$disable = fn(Quotation $eQuotation) => fn() => CommunityLib::updateExclusion($this->eStructureNetwork, ['quotation' => $eQuotation['id']], FALSE);
		$enable = fn(Quotation $eQuotation) => fn() => CommunityLib::updateExclusion($this->eStructureNetwork, ['quotation' => $eQuotation['id']], TRUE);

		return [
			'filières désactivées' => fn() => [
				Collect::MISSING_SECTOR,
				'Toutes les filières sont désactivées. Réactivez-en au moins une pour demander des prix aux fermes.',
				new Sector(),
				$this->disableSectors(...),
				$this->enableSectors(...),
			],
			'hors saison' => function() use($month, $monthReturn, $disable, $enable): array {

				$eSector = $this->seedSector();
				$eQuotation = $this->seedQuotation($eSector, 'zzTest de saison', [$month]);
				$this->seedQuotation($eSector, 'zzTest de saison plus tard', [$monthReturn]);

				return [
					Collect::MISSING_SEASON,
					'Aucune cotation de cette collecte n\'est de saison avant '.\util\DateUi::getMonthName($monthReturn).'.',
					$eSector,
					$disable($eQuotation),
					$enable($eQuotation),
				];

			},
			'cotations désactivées' => function() use($disable, $enable): array {

				$eSector = $this->seedSector();
				$eQuotation = $this->seedQuotation($eSector, 'zzTest désactivée', range(1, 12));

				return [
					Collect::MISSING_QUOTATION,
					'Aucune cotation n\'est active dans cette collecte.',
					$eSector,
					$disable($eQuotation),
					$enable($eQuotation),
				];

			},
			'filière sans cotation' => function(): array {

				$eSector = $this->seedSector();

				return [
					Collect::MISSING_QUOTATION,
					'Aucune cotation n\'est active dans cette collecte.',
					$eSector,
					fn() => NULL,
					fn() => $this->seedQuotation($eSector, 'zzTest ajoutée', range(1, 12)),
				];

			},
		];

	}

	/** Ce qu'une cause a écrit part avant la suivante : les filières et les messages de l'une fausseraient l'autre. */
	private function startAgain(): void {
		$this->tearDown();
		$this->setUp();
	}

	private function disableSectors(): void {

		foreach(SectorLib::getByCommunity($this->eStructureNetwork) as $eSector) {
			SectorLib::disable($this->eStructureNetwork, $eSector);
		}

	}

	private function enableSectors(): void {

		foreach(SectorLib::getByCommunity($this->eStructureNetwork, withDisabled: TRUE) as $eSector) {
			SectorLib::enable($this->eStructureNetwork, $eSector);
		}

	}

	/** Une filière du réseau, sans cotation. */
	private function seedSector(): Sector {

		$eSector = new Sector([
			'community' => $this->eStructureNetwork,
			'sector' => NULL,
			'name' => 'zzTest filière',
			'production' => new \reference\Production(),
		]);

		// Sans build() : il jugerait le nom saisi, que le test fixe à une valeur valide
		SectorLib::create($eSector);

		return $eSector;

	}

	/** Une cotation du réseau, par le geste de l'onglet Cotations. */
	private function seedQuotation(Sector $eSector, string $name, array $months): Quotation {

		CommunityLib::createQuotation($this->eStructureNetwork, [
			'name' => $name,
			'unit' => CommunityLib::getUnits()->first()['id'],
			'sector' => $eSector['id'],
			'seasonMonths' => array_map(strval(...), $months),
		]);

		return Quotation::model()
			->select(['id'])
			->whereCommunity($this->eStructureNetwork)
			->whereSector($eSector)
			->whereName($name)
			->get();

	}

	private function getQuotationsGeneral(Sector $eSector): \Collection {

		return Quotation::model()
			->select(['id'])
			->whereCommunity(NULL)
			->whereSector($eSector)
			->whereStatus(Quotation::ACTIVE)
			->getCollection();

	}

	/**
	 * Une collecte ouverte par le geste du réseau, bornée à une filière ou sur toutes. La demande se pose sur la
	 * ligne et non par `CollectLib::request()`, dont les messages retiendraient la relance.
	 */
	private function seedCollectAsk(Sector $eSector = new Sector(), bool $requested = FALSE): Collect {

		$eCollect = CollectLib::open($this->eStructureNetwork, [
			'name' => 'zzTest collecte à demander',
			'endsAt' => date('Y-m-d', \Clock::shift('+3 days')),
			'scope' => CollectLib::SCOPE_ALL,
			'sectors' => $eSector->empty() ? SectorLib::getByCommunity($this->eStructureNetwork)->getIds() : [$eSector['id']],
		]);

		if($requested) {
			Collect::model()->update($eCollect, ['requestedAt' => \Clock::datetime()]);
		}

		return CollectLib::getByIdForCommunity($this->eStructureNetwork, $eCollect['id']);

	}

	private function read(Collect $eCollect): Collect {
		return CollectLib::getByIdForCommunity($this->eStructureNetwork, $eCollect['id']);
	}

	private function countMails(Collect $eCollect): int {
		return CommunityMail::model()->whereCollect($eCollect)->count();
	}

	/** Le nom du refus que lève `$call`, ou NULL s'il passe. */
	private function getRefusal(\Closure $call): ?string {

		try {
			$call();
			return NULL;
		} catch(\FailAction $action) {
			return $action->getFailWatch()->format()[0][0];
		}

	}

	/** La page d'une collecte telle que sa route la prépare et que sa vue la compose. */
	private function render(Collect $eCollect): string {

		$data = $this->callRoute($this->eUserAdmin, $this->getPath().'/collecte/'.$eCollect['id']);

		$h = new CollectUi()->getPageTitle($data->eStructure, $data->eCollect);
		$h .= new CollectUi()->getPage($data->eStructure, $data->eCommunity, $data->eCollect);

		return $h;

	}

	/** L'onglet des collectes, sa bande comprise, tel que sa vue le compose. */
	private function renderList(\stdClass $data, \Collection $cCollectOpen, \Collection $cCollectClosed): string {

		$ui = new CommunityUi();

		$h = $ui->getTitle($data->eStructure, $ui->getMembersCreate($data->eStructure, $cCollectOpen, $data->hasSector), $ui->getMembersContext($data->eStructure, $cCollectOpen, $data->hasSector));
		$h .= $ui->getMembers($data->eStructure, $cCollectOpen, $cCollectClosed, $data->hasSector);

		return $h;

	}

	/** Les panneaux d'envoi que des liens de la page ouvrent, triés. */
	private function getSends(string $h): array {

		preg_match_all('#href="/quotation/community:(requestCollect|remindCollect|inviteCollect)\?#', $h, $matches);

		return $this->sorted(array_unique($matches[1]));

	}

	/**
	 * Un panneau ou une action joués par leur page, par le lecteur donné. Rend le nom du refus, ou la classe de
	 * l'action levée.
	 */
	private function play(string $method, \user\User $eUser, string $page, array $input = []): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		\user\ConnectionLib::setOnline($eUser);
		$this->forgetMemoization();

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, $method);

		$input['id'] = $this->eStructureNetwork['id'];

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = ($method === 'GET') ? [$input, [], $input] : [[], $input, $input];

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, 'quotation/community:'.$page), new \stdClass());
			return 'aucune action';
		} catch(\FailAction $action) {
			return $action->getFailWatch()->format()[0][0];
		} catch(\Action $action) {
			return get_class($action);
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
			\user\ConnectionLib::setOnline($this->eUserInitial);
			$this->forgetMemoization();
		}

	}

}
?>
