<?php
namespace structure;

/**
 * La mise en route d'un groupe ne tient que l'accueil (lot MR2 du chantier e-learning).
 *
 * Cinq contrats :
 * - le parcours s'ouvre sur la seule route qui le déclare (`startApply`), les autres écrans d'un
 *   groupe en mise en route ne portent aucun guide, et le bandeau de fin se pose là où la fin ramène ;
 * - l'écran d'où l'on part voyage par `origin`, borné par `CommunityStartUi::ORIGINS`, jusqu'à la
 *   fin du parcours, qui y ramène ;
 * - un numéro d'étape que la suite du groupe ne porte pas rouvre la première étape qui manque ;
 * - un réglage qui s'applique sur place recharge l'écran sans quitter l'étape ni la place dans la
 *   page (glaçon de la vie du groupe du 23/12) ;
 * - le lien d'invitation se crée sans vider les adresses tapées au-dessus.
 *
 * Décor : le groupe partageant G4, administré par le lecteur principal, dont `hasStart` est rallumé
 * dans la transaction de `CommunityRouteTest`. Le cas du réseau prend G3, le seul du décor, le
 * temps de sa méthode.
 *
 * Lancement : dev/test package=structure file=CommunityStartRoute
 */
class CommunityStartRouteTest extends CommunityRouteTest {

	public function setUp(): void {

		parent::setUp();

		if($this->hasDecor()) {
			FeatureLib::updateFeature($this->getStructure($this->communitySharing), 'hasStart', TRUE);
			$this->forgetStatics();
		}

	}

	public function testStartHoldsOnlyHome(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$data = $this->run('', $this->user);

		$this->assertTrue($data->start !== NULL, 'l\'accueil ouvre le parcours');

		foreach(['fermes', 'membres'] as $path) {

			$data = $this->run($path, $this->user);

			$this->assertTrue($data->start === NULL, $path.' : le parcours ne s\'y ouvre pas');

		}

		// L'écran des fermes déclare l'appel à l'action, qui proposerait les gestes du parcours.
		$data = $this->run('fermes', $this->user);

		$this->assertEquals(StructureCommunityLib::NOTHING, $data->onboarding['state'], 'fermes : l\'appel à l\'action se tait pendant la mise en route');

		FeatureLib::updateFeature($this->getStructure($this->communitySharing), 'hasStart', FALSE);
		$this->forgetStatics();

		$data = $this->run('fermes', $this->user);

		$this->assertFalse($data->startPending, 'une mise en route finie ne tait plus rien');

	}

	public function testWelcomeWhereTheEndLeads(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$data = $this->run('fermes', $this->user, ['demarrage' => 'fini']);

		$this->assertTrue($data->startWelcome, 'le bandeau de fin se pose sur l\'écran où la fin ramène');

	}

	public function testUnknownStepOpensFirstMissing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$data = $this->run('', $this->user);
		$first = CommunityStartUi::getFirstMissing($data->eStructure, $data->cSection, $data->startCounts);

		$this->assertEquals($first, $data->start, 'sans numéro, la première étape qui manque');

		foreach(['9', '0'] as $step) {
			$data = $this->run('', $this->user, ['demarrage' => $step]);
			$this->assertEquals($first, $data->start, '?demarrage='.$step.' n\'est pas une étape du groupe : la première qui manque');
		}

	}

	public function testOriginLeadsBack(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$data = $this->run('', $this->user, ['origin' => 'learning']);

		$this->assertEquals('learning', $data->startOrigin, 'l\'origine connue est lue');

		$html = CommunityStartUi::getStartSteps($data->eStructure, $data->cSection, $data->startCounts, $data->eInviteLink, $data->start, $data->startOrigin);

		$this->assertTrue(str_contains($html, '<a href="'.StructureUi::urlCommunityLearning($data->eStructure).'" class="onboarding-header-skip">'), 'le parcours ouvert depuis les formations y ramène');

		$data = $this->run('', $this->user, ['origin' => 'forgee']);

		$this->assertEquals(CommunityStartUi::ORIGIN_HOME, $data->startOrigin, 'une origine inconnue est l\'accueil');

		$html = CommunityStartUi::getStartSteps($data->eStructure, $data->cSection, $data->startCounts, $data->eInviteLink, $data->start, $data->startOrigin);

		$this->assertFalse(str_contains($html, 'onboarding-header-skip'), 'et le parcours ouvert depuis l\'accueil n\'a pas de lien de retour');

	}

	public function testActionsKeepOrigin(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$url = StructureUi::urlCommunity($eStructure);
		$step = CommunityStartUi::getStepNumber($eStructure, 'feature');

		$input = ['id' => (string)$eStructure['id'], 'description' => '<p>zzTest présentation</p>'];

		$this->assertEquals([\RedirectAction::class, $url.'?demarrage='.$step], $this->post('structure/community:doStartDescription', $input + ['origin' => 'start']), 'une étape enregistrée ouvre la suivante');
		$this->assertEquals([\RedirectAction::class, $url.'?demarrage='.$step.'&origin=learning'], $this->post('structure/community:doStartDescription', $input + ['origin' => 'learning']), 'et garde l\'écran d\'où l\'on est parti');

		$input = ['id' => (string)$eStructure->conf(Feature::class)['id'], 'hasStart' => '0'];

		$this->assertEquals([\RedirectAction::class, StructureUi::urlCommunityLearning($eStructure).'?demarrage=fini'], $this->post('structure/feature:doUpdateStart', $input + ['origin' => 'learning']), 'la fin ramène aux formations');
		$this->assertEquals([\RedirectAction::class, $url.'?demarrage=fini'], $this->post('structure/feature:doUpdateStart', $input + ['origin' => 'start']), 'ou à l\'accueil');
		$this->assertEquals([\NotExpectedAction::class, NULL], $this->post('structure/feature:doUpdateStart', $input + ['origin' => 'forgee']), 'une origine inconnue est refusée');

	}

	/**
	 * Une fonctionnalité ou un partage s'appliquent sur place : l'écran se recharge où il est, comme dans le
	 * paramétrage. Une redirection le rouvrirait en haut, l'interrupteur suivant hors de vue.
	 */
	public function testSettingsReloadInPlace(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$id = ['id' => (string)$eStructure['id']];

		$feature = $eStructure->getCommunityFeatures()[0];
		$on = $eStructure->conf(Feature::class)[$feature];

		$this->assertEquals([\ReloadAction::class, NULL], $this->post('structure/community:doUpdateFeature', $id + ['feature' => $feature, 'value' => $on ? '0' : '1', 'origin' => 'start']), 'une fonctionnalité recharge');
		$this->forgetStatics();
		$this->assertEquals($on === FALSE, $this->getStructure($this->communitySharing)->conf(Feature::class)[$feature], 'et la bascule est écrite');

		$right = array_find($eStructure->getCommunityAudienceRights(), fn(string $right) => $eStructure->imposesCommunityRight($right) === FALSE);

		if($this->assertDecorPresent($right !== NULL, 'le groupe a un droit au choix')) {
			$this->assertEquals([\ReloadAction::class, NULL], $this->post('structure/community:doUpdateShare', $id + ['right' => $right, 'audience' => (string)$eStructure->getCommunityRightAudiences($right)[0], 'value' => '0', 'origin' => 'start']), 'un partage recharge');
		}

	}

	/**
	 * Le lien se crée à côté du champ des adresses : l'action ne rend que le bloc du lien, un rechargement viderait ce qui
	 * est déjà tapé.
	 */
	public function testLinkKeepsTypedAddresses(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);

		$this->assertDecorPresent(InviteLib::getLinkByStructure($eStructure)->empty(), 'un groupe sans lien');

		[$class, $data] = $this->post('structure/community:doStartLink', ['id' => (string)$eStructure['id'], 'origin' => 'start']);

		if($this->assertEquals(\ViewAction::class, $class, 'l\'action rend un morceau de l\'écran, sans le recharger') === FALSE) {
			return;
		}

		$eInviteLink = InviteLib::getLinkByStructure($eStructure);

		$this->assertTrue($eInviteLink->notEmpty(), 'le lien est créé');
		$this->assertTrue(str_contains(CommunityStartUi::getLink($eStructure, $data->eInviteLink), '>'.encode($eInviteLink->getLink()).'<'), 'et le bloc rendu le porte');

	}

	/**
	 * L'autre moitié du même contrat, côté navigateur : l'adresse rechargée ne porte plus l'étape, et le serveur rend alors
	 * la première qui manque. `communityStart.js` et `onboarding.js` tournent sous node, sur un écran simulé.
	 */
	public function testReloadKeepsStepAndPlace(): void {

		$sources = [];

		foreach([
			'main/main/static/js/onboarding.js' => 'class MainOnboarding {',
			'base/structure/static/js/communityStart.js' => 'class StructureCommunityStart extends MainOnboarding {',
		] as $file => $declaration) {

			$source = file_get_contents(LIME_DIRECTORY.'/'.$file);

			if($this->assertDecorPresent(str_starts_with($source, $declaration), $file.' commence par sa classe') === FALSE) {
				return;
			}

			$sources[] = $source;

		}

		$shown = $this->evalNode('
			const vm = require("vm");

			const context = vm.createContext({
				URLSearchParams,
				parseInt,
				parseFloat,
				getComputedStyle: () => ({scrollMarginTop: "72px"}),
				MutationObserver: class { observe() {} },
				location: {search: ""},
				history: {removeArgument: () => { context.location.search = ""; }},
				Lime: {History: {currentTimestamp: 0}},
				document: {delegateEventListener: () => null}
			});

			vm.runInContext('.json_encode(implode("\n", $sources)).' + "\nglobalThis.StructureCommunityStart = StructureCommunityStart;", context);

			const start = context.StructureCommunityStart;

			// Le haut de l\'étape est passé sous l\'en-tête : un changement d\'étape remonte au parcours, un rechargement non
			const render = (step, search = "") => {

				const scrolled = [];

				context.location.search = search;

				start.start({
					dataset: {step: String(step)},
					isConnected: true,
					scrollIntoView: () => scrolled.push("root"),
					qs: selector => (selector === ".onboarding-step.is-current") ? {getBoundingClientRect: () => ({top: -300})} : null,
					qsa: () => [],
					querySelectorAll: () => [{}, {}, {}, {}]
				});

				return [start.step, scrolled.length];

			};

			const shown = {};

			shown.arrival = render(1);

			const scrolled = [];
			start.root.scrollIntoView = () => scrolled.push("root");
			start.goTo(2);
			shown.next = [start.step, scrolled.length];

			shown.reload = render(3);

			context.Lime.History.currentTimestamp = 1;
			shown.otherPage = render(3);

			context.Lime.History.currentTimestamp = 2;
			start.opened = null;
			shown.asked = render(2, "?demarrage=2");

			process.stdout.write(JSON.stringify(shown));
		');

		if($shown === NULL) {
			return;
		}

		$this->assertEquals([1, 0], $shown['arrival'], 'l\'arrivée ouvre l\'étape du serveur, en haut de la page');
		$this->assertEquals([2, 1], $shown['next'], '« Continuer » remonte au haut du parcours');
		$this->assertEquals([2, 0], $shown['reload'], 'le rechargement garde l\'étape ouverte et la place dans la page, quand le serveur ouvrirait la suivante');
		$this->assertEquals([3, 0], $shown['otherPage'], 'une autre visite reprend l\'étape du serveur');
		$this->assertEquals([2, 1], $shown['asked'], 'l\'étape demandée par l\'adresse s\'ouvre à l\'écran, sous l\'introduction');

	}

	/**
	 * Un réseau ne voit l'étape de partage que si Maraîchage est allumé, et elle paraît ou
	 * disparaît au rechargement que l'interrupteur de l'étape 2 provoque (lot MR3).
	 */
	public function testNetworkSharesOnlyWithVegetable(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		// L'instance sert toutes les méthodes : G3 ne doit pas survivre à celle-ci
		$communitySharingBefore = $this->communitySharing;

		try {

			if($this->startNetwork() === FALSE) {
				return;
			}

			$eStructure = $this->getStructure($this->communitySharing);

			FeatureLib::updateFeature($eStructure, 'hasCommunityVegetable', FALSE);
			$this->forgetStatics();

			$data = $this->run('', $this->user);

			$this->assertTrue($data->start !== NULL, 'l\'administrateur posé ouvre le parcours de G3');
			$this->assertEquals(0, CommunityStartUi::getStepNumber($data->eStructure, 'share'), 'Maraîchage éteint : pas d\'étape de partage');

			$step = CommunityStartUi::getStepNumber($data->eStructure, 'feature');
			$input = ['id' => (string)$eStructure['id'], 'feature' => 'hasCommunityVegetable'];

			$this->post('structure/community:doUpdateFeature', $input + ['value' => '1']);

			$data = $this->run('', $this->user, ['demarrage' => (string)$step]);

			$this->assertEquals(3, CommunityStartUi::getStepNumber($data->eStructure, 'share'), 'Maraîchage allumé : le partage en troisième');
			$this->assertEquals(4, CommunityStartUi::getStepNumber($data->eStructure, 'invite'), 'les invitations en quatrième');

			// L'interrupteur du partage est celui du paramétrage (`CommunityAskProduction`) : il fait confirmer le même nombre
			$this->post('structure/community:doUpdateShare', ['id' => (string)$eStructure['id'], 'right' => 'shareProduction', 'audience' => (string)Community::STAFF, 'value' => '0', 'origin' => 'start']);

			$data = $this->run('', $this->user, ['demarrage' => '3']);

			$html = CommunityStartUi::getStartSteps($data->eStructure, $data->cSection, $data->startCounts, $data->eInviteLink, $data->start, $data->startOrigin);

			$this->assertTrue(str_contains($html, 'post-structures="1"'), 'l\'étape du partage compte la ferme F2, la seule à prévenir');

			$this->post('structure/community:doUpdateFeature', $input + ['value' => '0']);

			$data = $this->run('', $this->user, ['demarrage' => '4']);

			$this->assertEquals(0, CommunityStartUi::getStepNumber($data->eStructure, 'share'), 'Maraîchage éteint de nouveau : l\'étape disparaît');
			$this->assertEquals(CommunityStartUi::getFirstMissing($data->eStructure, $data->cSection, $data->startCounts), $data->start, 'et le numéro qu\'elle laissait rouvre la première étape qui manque');

		} finally {
			$this->communitySharing = $communitySharingBefore;
		}

	}

	/**
	 * Le bandeau de fin d'un réseau reçoit le compte de ses formations, et ne compte parties que les
	 * invitations envoyées par adresse (lot MR4).
	 *
	 * Les invitations et les formations de G3 ne sont pas supposées nulles : le test compare à ce
	 * qu'il lit avant d'agir.
	 */
	public function testNetworkWelcome(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$communitySharingBefore = $this->communitySharing;

		try {

			if($this->startNetwork() === FALSE) {
				return;
			}

			$eStructure = $this->getStructure($this->communitySharing);

			foreach(['hasCommunityVegetable' => FALSE, 'hasQuotation' => FALSE, 'hasCommunitySections' => FALSE, 'hasCommunityLearning' => TRUE] as $feature => $value) {
				FeatureLib::updateFeature($eStructure, $feature, $value);
			}

			$this->forgetStatics();

			$data = $this->run('', $this->user, ['demarrage' => 'fini']);
			$sent = $data->startCounts['invitesSent'];

			$this->assertEquals(\learning\CourseLib::countByCommunity($data->eStructure), $data->startCounts['courses'], 'le bandeau reçoit le compte des formations');

			// Le lien n'est envoyé à personne
			$this->post('structure/community:doStartLink', ['id' => (string)$eStructure['id'], 'origin' => CommunityStartUi::ORIGIN_HOME]);

			$data = $this->run('', $this->user, ['demarrage' => 'fini']);

			$this->assertTrue(InviteLib::getLinkByStructure($data->eStructure)->notEmpty(), 'le lien du réseau existe');
			$this->assertEquals($sent, $data->startCounts['invitesSent'], 'le lien ne compte pas comme une invitation partie');

			$this->assertEquals(
				[\RedirectAction::class, CommunityStartUi::urlFinish($eStructure, CommunityStartUi::ORIGIN_HOME)],
				$this->post('structure/community:doStartInvites', ['id' => (string)$eStructure['id'], 'origin' => CommunityStartUi::ORIGIN_HOME, 'audience' => 'member', 'emails' => 'zztest.mr4.invite@example.org']),
				'l\'invitation par adresse termine le parcours'
			);

			$data = $this->run('', $this->user, ['demarrage' => 'fini']);

			$this->assertEquals($sent + 1, $data->startCounts['invitesSent'], 'l\'invitation par adresse compte');

		} finally {
			$this->communitySharing = $communitySharingBefore;
		}

	}

	/**
	 * Les invitations de la dernière étape, envoyées par une seule zone de texte (lot G150) : une
	 * adresse refusée se dit sous ce champ, `emails`, et non sous `email`, que le formulaire n'a pas.
	 * Tout ou rien : l'adresse valide de la même liste ne part pas, et une adresse écrite deux fois
	 * n'en fait qu'une.
	 */
	public function testInvitesRefusedUnderTheirField(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$audience = array_key_first($eStructure->getAudienceRoles());

		$input = ['id' => (string)$eStructure['id'], 'origin' => CommunityStartUi::ORIGIN_HOME, 'audience' => $audience];

		$countInvites = fn(string $email): int => Invite::model()
			->whereStructure($eStructure)
			->whereEmail($email)
			->count();

		$this->assertEquals(
			[\FailAction::class, [['Invite::email.check', 'L\'adresse pas-une-adresse n\'est pas valide.', 'emails']]],
			$this->post('structure/community:doStartInvites', $input + ['emails' => 'zztest.g150.valide@example.org, pas-une-adresse']),
			'l\'adresse refusée se dit, nommée, sous la zone de texte'
		);

		$this->assertEquals(0, $countInvites('zztest.g150.valide@example.org'), 'l\'adresse valide de la même liste ne part pas');

		$this->assertEquals(
			[\RedirectAction::class, CommunityStartUi::urlFinish($eStructure, CommunityStartUi::ORIGIN_HOME)],
			$this->post('structure/community:doStartInvites', $input + ['emails' => "zztest.g150.valide@example.org\nZZtest.G150.valide@example.org"]),
			'la liste corrigée part'
		);

		$this->assertEquals(1, $countInvites('zztest.g150.valide@example.org'), 'une adresse écrite deux fois n\'en fait qu\'une');

		$this->assertEquals(
			[\FailAction::class, [['Invite::email.duplicate', 'Une invitation a déjà été lancée pour l\'adresse zztest.g150.valide@example.org.', 'emails']]],
			$this->post('structure/community:doStartInvites', $input + ['emails' => 'zztest.g150.autre@example.org, zztest.g150.valide@example.org']),
			'une adresse déjà invitée se nomme sous la zone de texte, la liste entière refusée avec elle'
		);

		$this->assertEquals(0, $countInvites('zztest.g150.autre@example.org'), 'sa voisine ne part pas');

	}

	/**
	 * Au-delà de `StructureSetting::INVITE_START_LIMIT` adresses, la liste est refusée sous la zone de
	 * texte avant toute lecture, et aucune ne part. À la borne, elle part entière.
	 */
	public function testInvitesCappedUnderTheirField(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);
		$audience = array_key_first($eStructure->getAudienceRoles());

		$input = ['id' => (string)$eStructure['id'], 'origin' => CommunityStartUi::ORIGIN_HOME, 'audience' => $audience];

		$emails = fn(int $count): string => implode("\n", array_map(fn(int $position): string => 'zztest.g150.plafond'.$position.'@example.org', range(1, $count)));

		$countInvites = fn(): int => Invite::model()
			->whereStructure($eStructure)
			->whereEmail('LIKE', 'zztest.g150.plafond%')
			->count();

		$this->assertEquals(
			[\FailAction::class, [['Invite::emails.limit', 'Vous pouvez inviter '.StructureSetting::INVITE_START_LIMIT.' personnes à la fois, envoyez les adresses suivantes dans un second temps.', 'emails']]],
			$this->post('structure/community:doStartInvites', $input + ['emails' => $emails(StructureSetting::INVITE_START_LIMIT + 1)]),
			'une adresse de trop refuse la liste sous la zone de texte'
		);

		$this->assertEquals(0, $countInvites(), 'aucune adresse de la liste refusée ne part');

		$this->assertEquals(
			[\RedirectAction::class, CommunityStartUi::urlFinish($eStructure, CommunityStartUi::ORIGIN_HOME)],
			$this->post('structure/community:doStartInvites', $input + ['emails' => $emails(StructureSetting::INVITE_START_LIMIT)]),
			'à la borne, la liste part'
		);

		$this->assertEquals(StructureSetting::INVITE_START_LIMIT, $countInvites(), 'toutes les adresses de la borne sont invitées');

	}

	/**
	 * Le refus d'une adresse qui n'est pas du texte (`email[]=` posté à `structure/invite:doCreate`,
	 * `"email": []` à l'API) reçoit la valeur brute : il se dit sans la nommer, au lieu d'une erreur
	 * de type au moment d'écrire le message.
	 */
	public function testInviteEmailNotStringRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$fw = new \FailWatch();

		new Invite([
			'structure' => $this->getStructure($this->communitySharing),
			'type' => Invite::MEMBER
		])->build(['email'], ['email' => ['zztest.g150.tableau@example.org']]);

		try {
			$fails = $fw->format();
		} catch(\TypeError $e) {
			$this->assertFail('le message d\'une adresse en tableau lève une erreur de type : '.$e->getMessage());
			return;
		}

		$this->assertEquals([['Invite::email.check', 'Cette adresse e-mail n\'est pas valide.', 'email']], $fails, 'une adresse en tableau est refusée sous son champ, sans être nommée');

	}

	/**
	 * Une promotion postée en tableau (`name[1][]=`) n'est pas du texte : elle se jette comme une ligne
	 * vide, au lieu d'une erreur de type dans le filtre des lignes.
	 */
	public function testSectionNotStringIgnored(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);

		try {
			$result = $this->post('structure/community:doStartSections', ['id' => (string)$eStructure['id'], 'origin' => CommunityStartUi::ORIGIN_HOME, 'name' => [1 => ['Promotion en tableau']]]);
		} catch(\TypeError $e) {
			$this->assertFail('une promotion en tableau lève une erreur de type : '.$e->getMessage());
			return;
		}

		$this->assertEquals(0, Section::model()->whereStructure($eStructure)->whereName('Promotion en tableau')->count(), 'la promotion en tableau ne se crée pas');
		$this->assertTrue(in_array($result[0], [\FailAction::class, \RedirectAction::class], TRUE), 'l\'action répond par un refus ou une redirection');

	}

	/**
	 * Les promotions de la deuxième étape, en tout ou rien : une ligne refusée n'en laisse écrire aucune,
	 * sous son champ, et la liste corrigée se renvoie entière. Un nom écrit deux fois, à la casse près,
	 * n'en fait qu'une.
	 *
	 * Le doublon d'une même liste se joue en dernier : sans le dédoublonnage, l'unicité de la base le
	 * refuserait après l'écriture des précédentes.
	 */
	public function testSectionsAllOrNothing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);

		$input = ['id' => (string)$eStructure['id'], 'origin' => CommunityStartUi::ORIGIN_HOME];

		$countSections = fn(): int => Section::model()
			->whereStructure($eStructure)
			->whereName('LIKE', 'zzTest G217%')
			->count();

		$result = $this->post('structure/community:doStartSections', $input + ['name' => [1 => 'zzTest G217 BPREA', 2 => 'zzTest G217 CS', 3 => str_repeat('x', 300)]]);

		$this->assertEquals([\FailAction::class, 'name[3]'], [$result[0], $result[1][0][2] ?? NULL], 'la ligne refusée se dit sous son champ');
		$this->assertEquals(0, $countSections(), 'aucune promotion de la liste refusée ne s\'écrit');

		$result = $this->post('structure/community:doStartSections', $input + ['name' => [1 => 'zzTest G217 BPREA', 2 => 'zzTest G217 CS', 3 => 'ZZTEST G217 bprea', 4 => 'zzTest G217 BPREA']]);

		$this->assertEquals(\RedirectAction::class, $result[0], 'la liste corrigée part');
		$this->assertEquals(2, $countSections(), 'un nom écrit deux fois n\'en fait qu\'une');

	}

	/**
	 * L'action jouée comme un formulaire : la classe de l'action levée, l'adresse d'une
	 * redirection, et pour un refus chaque échec avec son message et le champ qui le porte.
	 */
	private function post(string $path, array $input): array {

		\user\ConnectionLib::setOnline(\user\UserLib::getById($this->user));

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, 'POST');

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		[$getBefore, $postBefore, $requestBefore] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [[], $input, $input];

		try {
			\Page::execute(new \ReflectionMethod(\Page::class, 'getPages')->invoke(NULL, $path), new \stdClass());
			return ['aucune action', NULL];
		} catch(\RedirectAction $action) {
			return [\RedirectAction::class, new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action)];
		} catch(\FailAction $action) {
			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);
			return [\FailAction::class, is_string($fail) ? $fail : $fail->format()];
		} catch(\ViewAction $action) {
			return [\ViewAction::class, new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)];
		} catch(\Action $action) {
			return [get_class($action), NULL];
		} finally {
			[$_GET, $_POST, $_REQUEST] = [$getBefore, $postBefore, $requestBefore];
			$method->setValue(NULL, $methodBefore);
			\user\ConnectionLib::setOnline(new \user\User());
			$this->forgetStatics();
		}

	}

}
?>
