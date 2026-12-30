<?php
namespace amap;

/**
 * Le bloc « Mise en route de l'AMAP » du tableau de bord (`amap-start`) : les étapes, leur état et
 * leurs rangées, en tête de la bande AMAP et sur tout son rang, et rien hors d'une AMAP.
 *
 * Ce qui s'y prouve :
 *
 * 1. une structure qui n'est pas une AMAP n'a pas le bloc, une AMAP fermée non plus ;
 * 2. le bloc est déclaré le premier de la section, sur tout le rang ;
 * 3. une AMAP qui n'a rien fait reçoit ses six étapes à faire. Elle se prouve sur
 *    l'AMAP sans adhérent (`seedAmapBlank()`) : les étapes comptent toute l'AMAP, et aucune méthode
 *    ne touche une fiche qu'elle n'a pas posée ;
 * 4. une AMAP en route sans site garde le bloc jusqu'à ce que le site soit remis à plus tard, et le
 *    bloc revient quand le second administrateur part, jusqu'à ce que le bureau soit remis à son tour ;
 * 5. l'accueil du bureau est le tableau de bord, sans renvoi vers une autre page ;
 * 6. l'étape des distributions est faite dès qu'une date existe, annulée ou passée comprise : elle
 *    ne se rouvre pas quand la dernière est passée, et l'écran des distributions compte comme le
 *    tableau de bord. Elle n'annonce que les distributions tenues à venir ;
 * 7. l'affiche de bienvenue paraît au-dessus du bloc tant que l'AMAP n'a aucun point de retrait.
 *
 * Les autres combinaisons d'étapes se tiennent à `StartLib::isDone()`, que
 * `StartTest` éprouve sur des tableaux. Le quatrième cas se monte en vrai, parce que c'est
 * `StartLib::getByAmap()` qui rend `NULL` que le bloc suit.
 *
 * Le décor des distributions apporte la saison, et sa transaction défait ce que chaque méthode écrit.
 *
 * Lancement : dev/test package=amap file=DashboardStart
 */
class DashboardStartTest extends DistributionFixtureTest {

	public function init(): void {

		parent::init();

		$this->seedAmapBlank();

	}

	public function testOnlyAnAmapHasTheBlock(): void {

		// La garde est dans la déclaration du bloc, que le moteur lit avant d'appeler `load()`
		// (`\dashboard\DashboardLib::isAllowed()`).
		$this->assertTrue(in_array('acceptAmap', \dashboard\DashboardLib::getBlocks()['amap-start']['accept'], TRUE), 'le bloc ne se garde pas sur une AMAP');
		$this->assertFalse(\structure\StructureLib::getById(\structure\FixtureLib::F1)->acceptAmap(), 'une ferme');

	}

	/**
	 * Une AMAP fermée n'a plus de mise en route, même inachevée, et avec elle plus de « Ajouter un point
	 * de retrait ». L'éprouve le moteur du tableau de bord, qui lit la déclaration du bloc.
	 */
	public function testAClosedAmapHasNoBlock(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		$eStructure = $this->getStructure($this->amapBlank);

		$this->assertDiffer(NULL, \dashboard\DashboardLib::loadBlock($eStructure, 'amap-start'), 'témoin : l\'AMAP neuve et ouverte a sa mise en route à faire');

		// En direct, comme `MembershipRequestTest` : fermer une structure est le geste d'un écran qui ne
		// se joue pas dans la transaction d'un test, et `build()` n'aurait rien à vérifier sur un statut
		// voulu exactement.
		\structure\Structure::model()->update($eStructure, ['status' => \structure\Structure::CLOSED]);

		$this->assertEquals(NULL, \dashboard\DashboardLib::loadBlock($this->getStructure($this->amapBlank), 'amap-start'), 'AMAP fermée : ni étape ni point de retrait proposé');

	}

	public function testTheBlockComesFirstOnItsOwnRow(): void {

		$blocks = array_keys(array_filter(\dashboard\DashboardLib::getBlocks(), fn(array $declaration) => $declaration['section'] === 'amap'));

		$this->assertEquals('amap-start', $blocks[0], 'la mise en route est le premier bloc de la bande AMAP');
		$this->assertEquals(\dashboard\DashboardSetting::WIDE, \dashboard\DashboardLib::getBlocks()['amap-start']['shape'], 'sur tout le rang, avant la grille');

		// La réponse de « Plus tard » retire le rang large de la bande avec la mise en route (`dashboard.v.php`,
		// `doPostponeStart`) : un second bloc large de la bande partirait avec elle.
		$blocksWide = array_keys(array_filter(\dashboard\DashboardLib::getBlocks(), fn(array $declaration) => ($declaration['section'] === 'amap' and $declaration['shape'] === \dashboard\DashboardSetting::WIDE)));

		$this->assertEquals(['amap-start'], $blocksWide, 'un autre bloc partage le rang large de la bande AMAP');

	}

	public function testABlankAmapGetsItsSixSteps(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->amapBlank);

		// Une AMAP qui n'a rien fait n'a aucun point de retrait. L'AMAP semée vit dans la base de dev, où
		// un essai à la main peut lui en laisser un : il se retire dans la transaction, par le geste du
		// produit, au lieu de rendre le cas faux.
		foreach(DistributionLib::getCollectionPoints($eStructure) as $ePoint) {
			$ePoint['status'] = \shop\Point::DELETED;
			\shop\PointLib::update($ePoint, ['status']);
		}

		$start = DashboardLib::load('amap-start', $eStructure);

		$this->assertEquals(['place' => FALSE, 'distributions' => FALSE, 'admin' => FALSE, 'website' => FALSE, 'producer' => FALSE, 'customer' => FALSE], $start['done'], 'une AMAP qui n\'a rien fait a toutes ses étapes à faire, le site compris');

	}

	/**
	 * Une AMAP en route sans site garde le bloc tant que le site n'est pas remis à plus tard, et le
	 * bloc revient quand une étape remise ne l'est pas : le second administrateur parti, l'étape du
	 * bureau redevient à faire.
	 */
	public function testAnAmapUnderWayKeepsTheBlockUntilPostponed(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		$eStructure = $this->getStructure($this->amap);

		$this->configure($eStructure);
		$this->season($eStructure);

		$this->createProducer(new Producer([
			'amap' => $eStructure,
			'producer' => $this->getStructure($this->structureFirst),
			'user' => $this->getUser($this->userProducer)
		]), $this->getUser($this->userProducer));

		$eMember = new \structure\Member([
			'user' => $this->getUser($this->userEmployee),
			'structure' => $eStructure,
			'role' => \structure\RoleLib::getOne($eStructure, 'admin'),
			'status' => \structure\Member::IN
		]);

		\structure\MemberLib::create($eMember);

		$this->createCustomer($eStructure);

		$this->forgetSeed();

		$start = DashboardLib::load('amap-start', $eStructure);

		$this->assertEquals(['place' => TRUE, 'distributions' => TRUE, 'admin' => TRUE, 'website' => FALSE, 'producer' => TRUE, 'customer' => TRUE], $start['done'] ?? NULL, 'toutes les étapes sont faites, sauf le site, et le bloc reste pour lui');

		ConfigurationLib::postponeStart(ConfigurationLib::readByStructure($eStructure), ['step' => 'website']);

		$this->assertEquals(NULL, DashboardLib::load('amap-start', $eStructure), 'le site remis à plus tard, le bloc part');

		\structure\MemberLib::delete($eMember);

		$this->forgetSeed();

		$start = DashboardLib::load('amap-start', $eStructure);

		$this->assertEquals(['admin', 'website'], array_keys(array_filter($start['done'] ?? [], fn(bool $isDone) => $isDone === FALSE)), 'le second administrateur parti, le bloc revient : le bureau et le site restent à faire');
		$this->assertEquals(['website'], $start['postponed'] ?? NULL, 'et seul le site y reste remis');

		ConfigurationLib::postponeStart(ConfigurationLib::readByStructure($eStructure), ['step' => 'admin']);

		$this->assertEquals(NULL, DashboardLib::load('amap-start', $eStructure), 'le bureau et le site remis, le bloc part');

	}

	/**
	 * La pose des dates de l'étape ne dit la fin des commandes qu'à une AMAP qui règle sa fenêtre
	 * (`Configuration::acceptUpdateWindow()`), ici par sa boutique en ligne, la commande par date ayant
	 * ses cas dans `ConfigurationCalendarTest::testWindowGate`. La donnée se lit
	 * par la méthode que `getByAmap()` n'appelle qu'avant la première date, que l'AMAP du décor a déjà.
	 */
	public function testTheCollectionTellsTheOrderEndWithTheShop(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure);
		$this->point($eStructure);

		$collection = fn() => new \ReflectionMethod(StartLib::class, 'getCollection')->invoke(NULL, $eStructure, ConfigurationLib::readByStructure($eStructure));

		// Sans `build()` : le cas pose l'option telle quelle, l'interrupteur et ses refus ayant leur cas
		// (`AmapShopOptionTest`).
		$eConfiguration = ConfigurationLib::readByStructure($eStructure);
		$eConfiguration['features'] = array_values(array_diff($eConfiguration['features'], ['shop']));
		ConfigurationLib::update($eConfiguration, ['features']);
		$this->forgetSeed();

		$this->assertFalse($collection()['window'], 'la pose des dates dit la fin des commandes à une AMAP sans boutique en ligne ni commande par date');

		$this->enableShop($eStructure);

		$this->assertTrue($collection()['window'], 'la pose des dates tait la fin des commandes à une AMAP qui a allumé sa boutique en ligne');

	}

	/**
	 * L'étape des distributions compte les dates posées, annulées comprises, et reste faite quand la
	 * dernière est passée : sa réouverture sur les dates à venir attend la prolongation des dates
	 * (décidé le 2026-11-21).
	 */
	public function testTheDistributionsStepKeepsPastDates(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		// La saison du décor part 30 jours plus tard : huit jeudis, du 1er octobre au 19 novembre 2026.
		$this->setClock('2026-09-01 10:00:00');
		$this->connect(self::USER);

		$eStructure = $this->getStructure($this->amap);
		$this->configure($eStructure);

		$cDistribution = $this->season($eStructure, 8);
		$eDistributionFirst = $cDistribution->first();

		$this->cancelAll(new \Collection([$eDistributionFirst['id'] => $eDistributionFirst]));

		$this->forgetSeed();
		$counts = StartLib::getCounts($eStructure, ConfigurationLib::readByStructure($eStructure));

		$this->assertEquals(8, $counts['distributions'], 'l\'étape ne compte pas la distribution annulée');
		$this->assertEquals(7, $counts['distributionsUpcoming'], 'l\'étape annonce à venir la distribution annulée');
		$this->assertTrue(StartLib::getDone($counts)['distributions'], 'des dates posées ne font pas l\'étape');

		// Le jour de la quatrième date : elle est encore à venir, les deux tenues avant elle ne le sont plus.
		$this->setClock($cDistribution->slice(3, 1)->first()['shopDate']['deliveryDate'].' 23:00:00');

		$this->assertEquals(5, StartLib::getCounts($eStructure, ConfigurationLib::readByStructure($eStructure))['distributionsUpcoming'], 'l\'étape annonce à venir une distribution passée, ou oublie celle du jour');

		// Toutes les dates passées : le lieu et les distributions restent faits.
		$this->setClock('2026-12-01 10:00:00');

		$counts = StartLib::getCounts($eStructure, ConfigurationLib::readByStructure($eStructure));
		$done = StartLib::getDone($counts);

		$this->assertEquals(8, $counts['distributions'], 'l\'étape ne compte pas les distributions passées');
		$this->assertEquals(0, $counts['distributionsUpcoming'], 'l\'étape annonce à venir des distributions toutes passées');
		$this->assertEquals([TRUE, TRUE], [$done['place'], $done['distributions']], 'des dates toutes passées défont l\'étape des distributions, ou celle du lieu');

	}

	/**
	 * L'accueil du bureau (`Structure::getAmapUrl()`) est le tableau de bord, qui porte la mise en
	 * route : plus de détour par une autre page, même sans saison.
	 */
	public function testTheHomeIsTheDashboard(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		$eStructure = $this->getStructure($this->amapBlank);
		$dashboard = 'ferme/'.$this->amapBlank.'/tableau-de-bord';

		$this->assertEquals(\structure\StructureUi::urlAmapDashboard($eStructure), $eStructure->getAmapUrl(), 'l\'accueil du bureau est le tableau de bord');
		$this->assertDiffer(NULL, DashboardLib::load('amap-start', $eStructure), 'témoin : l\'AMAP neuve a sa mise en route à faire');
		$this->assertEquals([\AmapAction::class, NULL], $this->executePage($dashboard, ['origin' => 'home'], 'GET'), 'sans saison, le tableau de bord ne renvoie nulle part');

	}

	/**
	 * L'affiche de bienvenue tient tant que l'AMAP n'a aucun point de retrait, et la fermeture l'emporte avec la mise
	 * en route.
	 */
	public function testTheWelcomeEndsWithTheFirstPoint(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->connect(self::USER);

		$eStructure = $this->getStructure($this->amapBlank);

		// En direct : `PointLib::delete()` garde la ligne au statut supprimé, et `build()` jugerait un lieu que
		// le compte seul regarde ici. La fermeture, plus bas, comme dans `testAClosedAmapHasNoBlock()`.
		\shop\Point::model()->whereStructure($eStructure)->delete();

		$this->assertTrue($this->hasWelcome(), 'sans point de retrait, l\'affiche manque');
		$this->assertTrue(str_contains(new StartUi()->getWelcome(), 'util-start-'), 'l\'affiche ne se rend pas');

		$ePoint = new \shop\Point([
			'structure' => $eStructure,
			'type' => \shop\Point::PLACE,
			'name' => 'zzTest bienvenue',
			'description' => 'zzTest bienvenue',
			'place' => 'zzTest',
			'address' => '1 rue du Test'
		]);

		\shop\Point::model()->insert($ePoint);

		$this->assertFalse($this->hasWelcome(), 'un point de retrait actif, l\'affiche reste');

		\shop\Point::model()->whereStructure($eStructure)->delete();
		\structure\Structure::model()->update($eStructure, ['status' => \structure\Structure::CLOSED]);

		$this->assertFalse($this->hasWelcome(), 'une AMAP fermée invite à ajouter un point de retrait');

	}

	/** Le bandeau d'aide paraît et part avec la mise en route, et ne nomme le salon qu'au compte qui peut y écrire. */
	public function testTheHelpLivesWithTheStart(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		// Sans réseau des tutoriels, le lien de l'aide mène à celle de la production : l'installation en sert une
		$structureTutorialInitial = \learning\LearningSetting::$structureTutorial;
		\learning\LearningSetting::$structureTutorial = \structure\FixtureLib::G7;

		try {
			$this->assertHelpWithTheStart();
		} finally {
			\learning\LearningSetting::$structureTutorial = $structureTutorialInitial;
		}

	}

	private function assertHelpWithTheStart(): void {

		$this->connect(self::USER);

		$eStructure = $this->getStructure($this->amapBlank);

		$read = fn(): \stdClass => new \ReflectionProperty(\ViewAction::class, 'data')->getValue($this->executePageAction('ferme/'.$this->amapBlank.'/tableau-de-bord', [], 'GET'));

		$this->assertTrue($read()->startHelp, 'une AMAP neuve n\'a pas le bandeau d\'aide');

		$this->assertTrue(str_contains(new StartUi()->getHelp('/salon-des-retours'), 'href="/salon-des-retours" target="_blank"'), 'le salon des retours manque à qui peut y écrire');
		$this->assertFalse(str_contains(new StartUi()->getHelp(NULL), 'salon'), 'le bandeau nomme un salon où le compte n\'écrit pas');

		// Sous circuitscourts.fr, les deux liens emportent le compte : le passage ne prend qu'un chemin de www
		$host = \Lime::getSessionHosts()[0] ?? NULL;

		if($this->assertDecorPresent($host !== NULL, 'un hôte déclaré pour ce mode')) {

			$serverName = $_SERVER['SERVER_NAME'] ?? NULL;
			$_SERVER['SERVER_NAME'] = $host;

			try {
				$h = new StartUi()->getHelp(\Lime::getUrl().'/salon-des-retours');
			} finally {
				$_SERVER['SERVER_NAME'] = $serverName;
			}

			$this->assertEquals(2, substr_count($h, ' data-ajax-navigation="never"'), 'un lien suit la navigation ajax vers une autre origine');
			$this->assertTrue(str_contains($h, 'href="/user/passage?target='.urlencode('/salon-des-retours').'"'), 'le lien du salon n\'emporte pas le compte');
			$this->assertTrue(str_contains($h, 'href="/user/passage?target='.urlencode('/aide/amap').'"'), 'le lien de l\'aide n\'emporte pas le compte');

		}

		\structure\Structure::model()->update($eStructure, ['status' => \structure\Structure::CLOSED]);

		$this->assertFalse($read()->startHelp, 'le bandeau reste sans la mise en route');

	}

	private function hasWelcome(): bool {

		$action = $this->executePageAction('ferme/'.$this->amapBlank.'/tableau-de-bord', [], 'GET');

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action)->welcome;

	}

	private function createCustomer(\structure\Structure $eStructure): void {

		$eCustomer = new \selling\Customer([
			'structure' => $eStructure,
			'user' => new \user\User()
		]);

		$fw = new \FailWatch();

		$eCustomer->build(['category', 'firstName', 'lastName', 'email', 'deliveryCountry', 'invoiceCountry'], [
			'category' => \selling\Customer::PRIVATE,
			'firstName' => 'Camille',
			'lastName' => 'zzTest mise en route',
			'email' => 'zztest.mise-en-route@example.org',
			'deliveryCountry' => $eStructure['legalCountry']['id'],
			'invoiceCountry' => $eStructure['legalCountry']['id']
		], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('adhérent refusé : '.json_encode($fw->get())));

		\selling\CustomerLib::create($eCustomer);

	}

}
?>
