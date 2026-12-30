<?php
namespace plant;

require_once __DIR__.'/../../../base/structure/test/CommunityFixture.t.php';
require_once __DIR__.'/../../../base/structure/test/CommunityRoute.t.php';
require_once __DIR__.'/../../../internal/aggregate/test/ClimateStructuresFixture.php';

/**
 * La bibliothèque de cultures d'un réseau, réservée à son équipe (décidé le 2026-12-16) : qui l'ouvre, quelles
 * fermes elle lit, et la borne que `\aggregate\CultivationFloorLib` pose à chaque lecture de l'agrégat quand les
 * planchers d'anonymat tombent.
 *
 * Les routes s'exécutent pour de vrai (`CommunityRouteTest::run()`), jusqu'à `CommunityAction::prepareLibrary()` :
 * seule leur suite prouve qu'un lecteur refusé ne déclenche aucune lecture et que la population est celle de
 * l'écran. Le décor est le groupe partageant G4 ; ses fermes consentent à l'agrégat dans la transaction.
 *
 * Lancement : dev/test package=plant file=CommunityNetwork
 */
class CommunityNetworkTest extends \structure\CommunityRouteTest {

	use \aggregate\ClimateStructuresFixture;

	// Hors du référentiel, pour ne se mêler à aucune ligne de la copie de production.
	private const PLANT = 90000101;

	// Les tableaux d'un réseau se mettent en cache hors de la transaction, sous la population lue : chaque clé écrite
	// pendant un test s'efface à sa fin.
	private array $networkKeys = [];

	public function setUp(): void {

		parent::setUp();

		\aggregate\Cultivation::model()->beginTransaction();

	}

	public function tearDown(): void {

		\aggregate\Cultivation::model()->rollBack();

		foreach($this->networkKeys as $key) {
			\Cache::redis()->delete($key);
		}

		$this->networkKeys = [];

		parent::tearDown();

	}

	protected function run(string $path, int $user, array $get = []): \stdClass|string {

		$data = parent::run($path, $user, $get);

		// `population` n'existe que sur les routes de la bibliothèque, pas sur l'onglet Cultures.
		if($data instanceof \stdClass and property_exists($data, 'population') and $data->population['cStructure']->notEmpty()) {
			$this->networkKeys[] = $this->getNetworkKey($data->population['cStructure']->getIds());
		}

		return $data;

	}

	private function setVegetable(bool $value): void {
		\structure\FeatureLib::updateFeature($this->getStructure($this->communitySharing), 'hasCommunityVegetable', $value);
		$this->forgetStatics();
	}

	/**
	 * Sans build() : le consentement est le décor du test, et la colonne ne s'écrit dans le produit que par le
	 * formulaire de la structure, qui ne pose rien d'autre que cette valeur.
	 */
	private function setConsent(array $structures, ?bool $consent): void {

		\structure\Structure::model()
			->whereId('IN', $structures)
			->update(['consentData' => $consent]);

		$this->forgetStatics();

	}

	private function getSharing(): array {

		$data = $this->run('comparer', $this->user);

		return $data->cStructureFarm->getIds();

	}

	/**
	 * Une ligne de l'agrégat par ferme, écrite directement : l'agrégat n'a pas de chemin d'écriture du produit
	 * hors de la projection, donc pas de build() qui l'aurait vérifiée.
	 */
	private function seed(array $structures, int $month = 3): void {

		foreach($structures as $structure) {

			$eCultivation = new \aggregate\Cultivation([
				'plant' => new \reference\Plant(['id' => self::PLANT]),
				'seriesCultivation' => 1,
				'structure' => new \structure\Structure(['id' => $structure]),
				'season' => 2026,
				'startAction' => \series\Cultivation::PLANTING,
				'seedling' => \series\Cultivation::YOUNG_PLANT,
				'mode' => \series\Series::OPEN_FIELD,
				'altitude' => NULL,
				'use' => \series\Series::BED,
				'startWeek' => 10,
				'month' => $month,
				'harvestPeriod' => \series\Cultivation::WEEK,
				'harvestWeeks' => [],
				'structureSeries' => 11,
				'online' => TRUE,
			]);

			\aggregate\Cultivation::model()->insert($eCultivation);

		}

	}

	public function testStaffReadsTheLibraryOfItsSharingFarms(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->setVegetable(TRUE);

		$sharing = $this->getSharing();

		$this->assertTrue($sharing !== [], 'le témoin : des fermes du réseau partagent leur production avec l\'équipe');

		$this->setConsent($sharing, FALSE);

		$data = $this->run('bibliotheque', $this->user, ['reseau' => '1']);

		$this->assertTrue($data instanceof \stdClass, 'l\'onglet s\'ouvre à l\'équipe');
		$this->assertEquals([], $data->population['cStructure']->getIds(), 'sans consentement à l\'agrégat, aucune ferme ne se lit');
		$this->assertEquals(NULL, $data->library, 'et rien ne se lit de l\'agrégat');
		$this->assertEquals(count($sharing), $data->population['structuresSharing'], 'elles se comptent parmi celles qui partagent : la page ne dit pas le contraire');

		$this->setConsent($sharing, TRUE);

		$data = $this->run('bibliotheque', $this->user, ['reseau' => '1']);

		$this->assertEquals([], $data->population['cStructure']->getIds(), 'sans aucune culture dans l\'agrégat, aucune ferme ne se lit ni ne se compte');
		$this->assertEquals(count($sharing), $data->population['structuresSharing'], 'et toutes partagent encore');

		$this->seed($sharing);

		$data = $this->run('bibliotheque', $this->user, ['reseau' => '1']);

		$this->assertEquals($sharing, $data->population['cStructure']->getIds(), 'les fermes qui partagent, consentent et ont des cultures, celles de l\'onglet Cultures');
		$this->assertEquals(count($sharing), $data->population['structuresAll'], 'tout le réseau compte ces fermes');
		$this->assertTrue($data->population['network'], 'le témoin : la portée du réseau');
		$this->assertTrue(is_array($data->library['home']), 'l\'accueil se lit');
		$this->assertFalse(\aggregate\CultivationFloorLib::get()->isLifted(), 'la lecture finie, les planchers du parc reviennent');

		$this->setConsent([$sharing[0]], FALSE);

		$data = $this->run('bibliotheque', $this->user, ['reseau' => '1']);

		$this->assertFalse(in_array($sharing[0], $data->population['cStructure']->getIds(), TRUE), 'une ferme qui retire son consentement sort de la population à la requête suivante');

	}

	public function testFarmNotSharingIsLeftOut(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->setVegetable(TRUE);

		$data = $this->run('comparer', $this->user);
		$all = $data->cStructureCommunity->getIds();
		$sharing = $data->cStructureFarm->getIds();

		$this->setConsent($all, TRUE);
		$this->seed($all);

		$population = $this->run('bibliotheque', $this->user)->population['cStructure']->getIds();

		$this->assertTrue(array_diff($all, $sharing) !== [], 'le témoin : une ferme rattachée ne partage pas sa production');
		$this->assertEquals([], array_values(array_diff($population, $sharing)), 'aucune ferme qui ne partage pas ne se lit, même consentante');

		// Un sous-groupe sans personne n'a aucune ferme : le compte suit la sélection, pas le réseau.
		$eSection = new \structure\Section([
			'structure' => $this->getStructure($this->communitySharing),
			'name' => 'Sous-groupe sans ferme',
			'status' => \structure\Section::OPEN
		]);

		\structure\SectionLib::create($eSection);
		$this->forgetStatics();

		$data = $this->run('bibliotheque', $this->user, ['section' => (string)$eSection['id']]);

		$this->assertTrue($data->eSection->is($eSection), 'le témoin : le sous-groupe se regarde');
		$this->assertEquals(0, $data->population['structuresSharing'], 'aucune ferme de ce sous-groupe ne partage');

		// Sans build() : le partage est le décor du test, que la ferme n'accorde dans le produit que depuis sa fiche.
		\structure\Affiliation::model()
			->whereStructureCommunity($this->getStructure($this->communitySharing))
			->update(['shareProduction' => new \Set()]);

		$this->forgetStatics();

		$this->assertEquals(0, $this->run('bibliotheque', $this->user)->population['structuresSharing'], 'plus aucune ne partage');

	}

	/**
	 * Le geste d'un écran sans ferme à lire, la bibliothèque comme la comparaison : la liste des fermes du réseau, d'où
	 * chacune s'invite, pour le seul lecteur qui peut les inviter et tant que le réseau demande ces données.
	 */
	public function testProductionInviteButton(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$link = 'href="'.\network\ProducerUi::urlList($this->getStructure($this->communitySharing)).'"';

		$get = function(int $user, int $structures = 2) use($link): bool {

			\user\ConnectionLib::setOnline(\user\UserLib::getById($user, \user\User::getSelection()));
			$this->forgetStatics();

			$button = \network\ProducerUi::getProductionInviteButton($this->getStructure($this->communitySharing), $structures);

			\user\ConnectionLib::setOnline(new \user\User());
			$this->forgetStatics();

			$this->assertTrue($button === '' or str_contains($button, $link), 'le bouton mène à la liste des fermes, lu : '.$button);

			return ($button !== '');

		};

		$this->assertTrue($get($this->user), 'l\'administrateur du réseau a le geste');

		// Un conseiller du réseau dans le décor : il lit ses données sans administrer.
		$eUserAdvisor = \user\UserLib::getByEmail('decor.f2.admin@example.org');
		$this->assertTrue($this->getStructure($this->communitySharing)->getMemberBy($eUserAdvisor)->notEmpty(), 'le témoin : le conseiller est de l\'équipe du réseau');
		$this->assertFalse($get($eUserAdvisor['id']), 'un conseiller, qui n\'administre pas le réseau, ne l\'a pas');

		$this->assertFalse($get($this->user, 0), 'sans ferme rattachée, il n\'y a personne à inviter');

		$eCommunity = \structure\CommunityLib::getByStructure($this->getStructure($this->communitySharing));
		$eCommunity['shareProduction'] = new \Set();

		// Sans build() : la demande du réseau est le décor du test, que l'écran de partage n'écrit qu'avec les autres droits.
		\structure\Community::model()
			->select(['shareProduction'])
			->update($eCommunity);

		$this->assertFalse($get($this->user), 'un réseau qui ne demande pas ces données n\'invite pas à les partager');

	}

	/**
	 * Le bouton ne vient que lorsque c'est le partage qui manque : un réseau dont une ferme partage sans avoir de culture
	 * n'a personne à relancer pour cette raison.
	 */
	public function testInviteOnlyWhenNoneShares(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->setVegetable(TRUE);

		// Sans consentement à l'agrégat, les fermes qui partagent n'ont aucune culture à lire.
		$this->setConsent($this->getSharing(), FALSE);

		$link = 'href="'.\network\ProducerUi::urlList($this->getStructure($this->communitySharing)).'"';

		$this->assertTrue($this->run('bibliotheque', $this->user)->population['structuresSharing'] > 0, 'le témoin : une ferme partage');
		$this->assertFalse(str_contains($this->renderLibrary(), $link), 'la bibliothèque sans culture n\'invite pas à partager');

		\user\ConnectionLib::setOnline(\user\UserLib::getById($this->user, \user\User::getSelection()));
		$eStructure = $this->getStructure($this->communitySharing);

		$this->assertTrue(str_contains(new \series\CompareUi()->getNoCultivation($eStructure, FALSE, 2), $link), 'la comparaison sans ferme qui partage invite');
		$this->assertFalse(str_contains(new \series\CompareUi()->getNoCultivation($eStructure, TRUE, 2), $link), 'la comparaison sans culture n\'invite pas');

		\user\ConnectionLib::setOnline(new \user\User());

		// Sans build() : le partage est le décor du test, que la ferme n'accorde dans le produit que depuis sa fiche.
		\structure\Affiliation::model()
			->whereStructureCommunity($this->getStructure($this->communitySharing))
			->update(['shareProduction' => new \Set()]);

		$this->forgetStatics();

		$this->assertTrue(str_contains($this->renderLibrary(), $link), 'sans ferme qui partage, la bibliothèque invite');

	}

	/**
	 * La vue de la bibliothèque, chargée comme `ViewAction::run()` la charge, par `require_once`.
	 */
	private function renderLibrary(): string {

		require_once __DIR__.'/../view/community.v.php';

		$data = $this->run('bibliotheque', $this->user);

		$this->assertEquals(NULL, $data->library, 'le cas : la bibliothèque n\'a rien à lire');

		\user\ConnectionLib::setOnline(\user\UserLib::getById($this->user, \user\User::getSelection()));

		$view = \View::get('/groupe/{id}/bibliotheque', new \ViewAction());
		$template = new \ReflectionClass(\CommunityTemplate::class)->newInstanceWithoutConstructor();

		ob_start();

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
			return ob_get_contents();
		} finally {
			ob_end_clean();
			\user\ConnectionLib::setOnline(new \user\User());
			$this->forgetStatics();
		}

	}

	public function testRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->setVegetable(FALSE);

		$this->assertEquals('NotAllowedAction', $this->run('bibliotheque', $this->user), 'un réseau qui n\'a pas allumé le maraîchage refuse');

		$this->setVegetable(TRUE);

		$this->assertTrue($this->run('bibliotheque', $this->userOther) instanceof \stdClass, 'le témoin : administrateur, le second lecteur ouvre l\'onglet');

		$eStructure = $this->getStructure($this->communitySharing);

		// Même écriture que `CommunityVegetableTest::setOtherAsMember()` : un état de test, le produit ne retire pas
		// son rôle à un administrateur par cette voie.
		\structure\Member::model()
			->whereStructure($eStructure)
			->whereUser($this->userOther)
			->update(['role' => \structure\RoleLib::getOne($eStructure, 'member')]);

		$this->forgetStatics();

		$this->assertEquals('NotAllowedAction', $this->run('bibliotheque', $this->userOther), 'le simple membre est refusé');
		$this->assertEquals('NotAllowedAction', $this->run('bibliotheque/variete/1', $this->userOther), 'sur le panneau d\'une variété aussi');

	}

	public function testOtherNetworkAndSchoolRefused(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->setVegetable(TRUE);

		$communitySharing = $this->communitySharing;

		try {

			// Un réseau dont le lecteur n'est pas membre : la structure ne se lit pas.
			$this->communitySharing = \structure\FixtureLib::G3;
			$this->assertTrue(is_string($this->run('bibliotheque', $this->userOther)), 'un autre réseau ne s\'ouvre pas');

			// Un groupe de formation n'a pas l'onglet, même pour son équipe.
			$this->communitySharing = \structure\FixtureLib::G2;
			$this->assertTrue(is_string($this->run('bibliotheque', $this->user)), 'un groupe de formation refuse');

		} finally {
			$this->communitySharing = $communitySharing;
		}

	}

	public function testSectionOfAnotherGroupIgnored(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->setVegetable(TRUE);
		$this->setConsent($this->getSharing(), TRUE);
		$this->seed($this->getSharing());

		$eSectionOther = new \structure\Section([
			'structure' => $this->getStructure($this->communitySharingBis),
			'name' => 'Sous-groupe d\'un autre réseau',
			'status' => \structure\Section::OPEN
		]);

		\structure\SectionLib::create($eSectionOther);
		$this->forgetStatics();

		$dataAll = $this->run('bibliotheque', $this->user);
		$data = $this->run('bibliotheque', $this->user, ['section' => (string)$eSectionOther['id']]);

		$this->assertTrue($data->eSection->empty(), 'le sous-groupe d\'un autre réseau ne se regarde pas');
		$this->assertFalse($data->population['network'], 'et ne choisit pas le réseau : la page lit le parc');
		$this->assertEquals($dataAll->population['cStructure']->getIds(), $data->population['cStructure']->getIds(), 'la population reste celle du réseau entier');

	}

	public function testDepartmentOutsideThePopulationIgnored(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->setVegetable(TRUE);

		$sharing = $this->getSharing();
		$this->setConsent($sharing, TRUE);
		$this->seed($sharing);

		$dataAll = $this->run('bibliotheque', $this->user);
		$departments = $dataAll->population['departments'];

		$outside = array_values(array_diff(array_keys(\structure\SchoolLib::DEPARTMENTS), array_keys($departments)))[0];

		foreach([$outside, '2A\' OR 1=1', ''] as $department) {

			$data = $this->run('bibliotheque', $this->user, ['departement' => $department]);

			$this->assertEquals(NULL, $data->population['department'], 'un département sans ferme de la population ne filtre rien : '.$department);
			$this->assertEquals($dataAll->population['cStructure']->getIds(), $data->population['cStructure']->getIds(), 'la population reste entière : '.$department);

		}

		if($this->assertDecorPresent($departments !== [], 'un département porté par une ferme de la population') === FALSE) {
			return;
		}

		$department = (string)array_key_first($departments);

		$data = $this->run('bibliotheque', $this->user, ['departement' => $department]);

		$this->assertEquals($department, $data->population['department'], 'un département de la population se regarde');
		$this->assertEquals($departments[$department], $data->population['cStructure']->count(), 'sur ses seules fermes');

		// Un département que porte une ferme muette ne s'offre pas : il ne compte que la population.
		$this->setConsent($sharing, FALSE);

		$this->assertEquals([], $this->run('bibliotheque', $this->user)->population['departments'], 'sans ferme lue, aucun département');

	}

	/**
	 * Sans portée dans l'adresse, l'onglet lit toute la bibliothèque (décidé le 2026-12-17) : le parc sous ses planchers,
	 * comme une ferme, sans le tableau d'un réseau ni la frise de ses fermes. `reseau=1` ou une cible le borne au réseau.
	 */
	public function testLibraryScopeByDefault(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->setVegetable(TRUE);

		$sharing = $this->getSharing();
		$this->setConsent($sharing, TRUE);
		$this->seed($sharing);

		$key = $this->getNetworkKey($sharing);
		\Cache::redis()->delete($key);

		$data = $this->run('bibliotheque', $this->user);

		$this->assertEquals($sharing, $data->population['cStructure']->getIds(), 'la population du réseau se calcule toujours, elle ouvre l\'onglet');
		$this->assertFalse($data->population['network'], 'sans portée, toute la bibliothèque');
		$this->assertEquals(NULL, $data->library['filters']['reseau'], 'et ses liens n\'en portent pas');
		$this->assertEquals(\aggregate\CultivationMonthLib::get()['structures'], $data->population['structuresLibrary'], 'compteur : les fermes du parc');
		$this->assertFalse(\Cache::redis()->exists($key), 'l\'accueil ne lit pas le tableau du réseau');

		$data = $this->run('bibliotheque', $this->user, ['reseau' => '1']);

		$this->assertTrue($data->population['network'], 'reseau=1 borne au réseau');
		$this->assertEquals(1, $data->library['filters']['reseau']);
		$this->assertTrue(\Cache::redis()->exists($key), 'l\'accueil lit le tableau de sa population');

		$data = $this->run('bibliotheque/tomate', $this->user, ['plant' => 'tomate']);

		$this->assertEquals([], $data->library['series'], 'sous toute la bibliothèque, aucune série ne se lit');

		$data = $this->run('bibliotheque/tomate', $this->user, ['plant' => 'tomate', 'reseau' => '1']);

		$this->assertTrue(array_key_exists('months', $data->library['series']), 'sous le réseau, la frise se lit');

		// Une adresse forgée ne choisit qu'entre le parc et le réseau : `reseau` ne vaut que 1.
		foreach(['2', 'abc'] as $network) {
			$this->assertFalse($this->run('bibliotheque', $this->user, ['reseau' => $network])->population['network'], 'reseau='.$network.' lit le parc');
		}

		$ePlantVariety = \reference\PlantVariety::model()
			->select('id')
			->wherePlant(\structure\CommunityFixtureTest::PLANT_REFERENCE)
			->get();

		if($this->assertDecorPresent($ePlantVariety->notEmpty(), 'une variété de référence de la tomate')) {

			$path = 'bibliotheque/variete/'.$ePlantVariety['id'];
			$get = ['reference' => (string)$ePlantVariety['id']];

			// La route du panneau rend sa vue sans la donnée : la portée se lit sur ce qu'elle appelle.
			$eUser = \user\UserLib::getById($this->user);

			$this->assertEquals('ViewAction', $this->run($path, $this->user, $get), 'le panneau s\'ouvre sans portée');
			$this->assertEquals('ViewAction', $this->run($path, $this->user, $get + ['reseau' => '1']), 'et sous reseau=1');
			\user\ConnectionLib::setOnline($eUser);
			$this->forgetStatics();

			$this->assertFalse(CommunityNetworkLib::getPopulationOfPanel($this->getStructure($this->communitySharing), $eUser, NULL, NULL, NULL)['network'], 'sans portée, il lit le parc');
			$this->assertTrue(CommunityNetworkLib::getPopulationOfPanel($this->getStructure($this->communitySharing), $eUser, 1, NULL, NULL)['network'], 'sous reseau=1, le réseau');

			\user\ConnectionLib::setOnline(new \user\User());

			// Sans ferme qui partage et consent, l'onglet reste fermé sous les deux portées.
			$this->setConsent($sharing, FALSE);

			foreach([[], ['reseau' => '1']] as $scope) {
				$this->assertEquals(NULL, $this->run('bibliotheque', $this->user, $scope)->library, 'aucune lecture sans population : '.json_encode($scope));
				$this->assertEquals('NotExpectedAction', $this->run($path, $this->user, $get + $scope), 'ni le panneau : '.json_encode($scope));
			}

		}

		$eSection = new \structure\Section(['id' => 1]);

		$this->assertTrue(CommunityNetworkLib::isNetworkScope(NULL, $eSection, NULL), 'un sous-groupe validé vaut le réseau');
		$this->assertTrue(CommunityNetworkLib::isNetworkScope(NULL, new \structure\Section(), '63'), 'un département demandé aussi');
		$this->assertFalse(CommunityNetworkLib::isNetworkScope(2, new \structure\Section(), NULL), 'une autre valeur de reseau ne vaut rien');

	}

	public function testFloorLiftedOnlyWithAPopulation(): void {

		$this->assertFalse(\aggregate\CultivationFloorLib::get()->isLifted(), 'hors d\'un réseau, les planchers du parc');
		$this->assertEquals(\aggregate\CultivationSetting::SLOT_STRUCTURES_MIN, \aggregate\CultivationFloorLib::get()->slotStructures, 'à leurs valeurs');
		$this->assertEquals(\aggregate\CultivationSetting::VARIETY_STRUCTURES_MIN, \aggregate\CultivationFloorLib::get()->varietyStructures);

		try {
			\aggregate\CultivationFloorLib::withNetwork([], fn() => NULL);
			$this->assertFail('un plancher levé sans population est refusé');
		} catch(\Exception $e) {
			$this->assertEquals('Floor lifted without population', $e->getMessage());
		}

		try {
			\aggregate\CultivationFloorLib::withNetwork([1], fn() => \aggregate\CultivationFloorLib::withNetwork([2], fn() => NULL));
			$this->assertFail('un plancher levé dans un autre est refusé');
		} catch(\Exception $e) {
			$this->assertEquals('Floor already lifted', $e->getMessage());
		}

		try {
			\aggregate\CultivationFloorLib::withNetwork([1], fn() => throw new \Exception('sortie'));
		} catch(\Exception) {
		}

		$this->assertFalse(\aggregate\CultivationFloorLib::get()->isLifted(), 'une exception rend les planchers du parc');

	}

	/**
	 * Chaque lecture de l'agrégat sous un plancher levé ne voit que la population : une ferme hors d'elle ne compte
	 * nulle part, et deux fermes passent le plancher d'un créneau que le parc tient à SLOT_STRUCTURES_MIN.
	 */
	public function testReadsAreBoundedToThePopulation(): void {

		$structures = $this->getStructuresOfClimate(\aggregate\Calendar::OCEANIC, 3 + \aggregate\CultivationSetting::SLOT_STRUCTURES_MIN);
		$inside = array_slice($structures, 0, 2);
		$outside = array_slice($structures, 2);

		$this->seed($inside);
		$this->seed($outside);

		$ePlant = new \reference\Plant(['id' => self::PLANT]);

		$this->assertEquals(count($inside) + count($outside), \aggregate\CultivationLib::getByPlant($ePlant, NULL)->count(), 'le témoin : le parc lit toutes les fermes');

		[$cultivations, $table] = \aggregate\CultivationFloorLib::withNetwork($inside, fn() => [
			\aggregate\CultivationLib::getByPlant($ePlant, NULL)->getColumnCollection('structure')->getIds(),
			\aggregate\CultivationMonthLib::compute()[''],
		]);

		sort($cultivations);

		$this->assertEquals($inside, $cultivations, 'sous le plancher levé, les seules fermes de la population');
		$this->assertEquals(count($inside), $table['structures'], 'le tableau de l\'accueil ne compte qu\'elles');
		$this->assertEquals(count($inside), $table['plants'][self::PLANT][3] ?? 0, 'et montre leur mois sous le plancher du parc');

		$tablePark = \aggregate\CultivationMonthLib::compute()[''];

		$this->assertEquals(count($outside) + count($inside), $tablePark['plants'][self::PLANT][3], 'le témoin : le parc compte tout le monde');

	}

	/**
	 * Le tableau de l'accueil d'un réseau se met en cache sous sa population : une ferme qui sort de la population
	 * ne se lit plus dès la requête suivante, sans attendre l'expiration.
	 */
	public function testCacheFollowsThePopulation(): void {

		$structures = $this->getStructuresOfClimate(\aggregate\Calendar::OCEANIC, 2);

		$this->seed($structures);

		$this->networkKeys[] = $this->getNetworkKey($structures);
		$this->networkKeys[] = $this->getNetworkKey([$structures[0]]);

		$before = \aggregate\CultivationFloorLib::withNetwork($structures, fn() => \aggregate\CultivationMonthLib::get());
		$after = \aggregate\CultivationFloorLib::withNetwork([$structures[0]], fn() => \aggregate\CultivationMonthLib::get());

		$this->assertEquals(2, $before['structures'], 'le témoin : deux fermes');
		$this->assertEquals(1, $after['structures'], 'la ferme sortie ne se lit plus, cache compris');

	}

	/**
	 * Les séries de la page d'une espèce se lisent dans la base de chaque ferme de la population, et d'aucune autre
	 * (décidé le 2026-12-16) : F7, qui partage aussi sa production avec l'équipe, n'y paraît pas tant qu'elle n'est pas
	 * dans la population passée. Une culture se range au mois de sa semaine d'implantation, sous l'implantation, le mode,
	 * le climat et l'altitude que les filtres retiennent, comme dans le calendrier.
	 */
	public function testSeriesReadOnlyThePopulation(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$inside = $this->createCultivation(self::STRUCTURE_SHARED);
		$outside = $this->createCultivation(self::STRUCTURE_SHARING_ONLY);

		// Sans build() : l'implantation se calcule des interventions de la série, que le décor ne pose pas, et le test
		// veut une semaine qu'il choisit.
		foreach([$inside, $outside] as $eCultivation) {
			\structure\StructureLib::connectDatabase($eCultivation['structure'], migrate: FALSE);
			\series\Cultivation::model()->update($eCultivation, ['startWeek' => 10, 'startAction' => \series\Cultivation::SOWING]);
		}

		\user\ConnectionLib::setOnline(\user\UserLib::getById($this->user));

		$ePlant = new \reference\Plant(['id' => self::PLANT_REFERENCE]);
		$cStructure = new \Collection([self::STRUCTURE_SHARED => $this->getStructure(self::STRUCTURE_SHARED)]);
		$month = \aggregate\CultivationProjectionLib::getMonth(10);

		$filters = ['action' => \series\Cultivation::SOWING, 'mode' => NULL, 'climate' => NULL, 'climateFallback' => FALSE, 'altitude' => NULL];

		$series = CommunityNetworkLib::getSeries($cStructure, $ePlant, $filters);

		$this->assertEquals(\Clock::year(), $series['season'], 'la saison de la culture posée, l\'année en cours');
		$this->assertEquals([$month], array_keys($series['months']), 'un seul mois, celui de la semaine 10');
		$this->assertEquals([self::STRUCTURE_SHARED], array_keys($series['months'][$month]), 'la seule ferme de la population, F7 n\'y est pas');
		$this->assertEquals([$inside['id']], $series['months'][$month][self::STRUCTURE_SHARED]->getIds(), 'sa culture');

		$this->assertEquals([], CommunityNetworkLib::getSeries($cStructure, $ePlant, ['action' => \series\Cultivation::PLANTING] + $filters)['months'], 'une culture semée ne paraît pas sous la plantation');
		$this->assertEquals([], CommunityNetworkLib::getSeries($cStructure, $ePlant, ['mode' => \series\Series::GREENHOUSE] + $filters)['months'], 'ni une série de plein champ sous l\'abri');
		$this->assertEquals([$month], array_keys(CommunityNetworkLib::getSeries($cStructure, $ePlant, ['action' => NULL] + $filters)['months']), 'une espèce sans implantation retenue les lit toutes');

		// Le climat et l'altitude gardent les fermes que le calendrier garde.
		$climate = \aggregate\CalendarLib::getClimateByStructures([self::STRUCTURE_SHARED])[self::STRUCTURE_SHARED] ?? NULL;
		$climateOther = current(array_diff(\aggregate\CultivationSetting::CLIMATES, [$climate]));

		$this->assertEquals([], CommunityNetworkLib::getSeries($cStructure, $ePlant, ['climate' => $climateOther] + $filters)['months'], 'une ferme d\'un autre climat ne paraît pas');
		$this->assertEquals([$month], array_keys(CommunityNetworkLib::getSeries($cStructure, $ePlant, ['climate' => $climateOther, 'climateFallback' => TRUE] + $filters)['months']), 'le repli du calendrier sur tous les climats la reprend');

		if($climate !== NULL) {
			$this->assertEquals([$month], array_keys(CommunityNetworkLib::getSeries($cStructure, $ePlant, ['climate' => $climate] + $filters)['months']), 'la ferme de ce climat paraît');
		}

		$eSystem = \structure\SystemLib::getByStructures($cStructure)[self::STRUCTURE_SHARED];
		$altitude = $eSystem['altitude'];

		// Sans build() : le test veut une altitude qu'il choisit, et la remet après.
		\structure\System::model()->update($eSystem, ['altitude' => 200]);

		$this->assertEquals([$month], array_keys(CommunityNetworkLib::getSeries($cStructure, $ePlant, ['altitude' => '0-400'] + $filters)['months']), 'la ferme à 200 m paraît sous le palier 0-400');
		$this->assertEquals([], CommunityNetworkLib::getSeries($cStructure, $ePlant, ['altitude' => '400-700'] + $filters)['months'], 'et pas sous le palier 400-700');

		\structure\System::model()->update($eSystem, ['altitude' => $altitude]);

		// Sans build() : le cycle d'une série ne se change pas une fois ses cultures posées, et le test veut une pérenne.
		\structure\StructureLib::connectDatabase($inside['structure'], migrate: FALSE);
		\series\Series::model()->update($inside['series'], ['cycle' => \series\Series::PERENNIAL]);

		$this->assertEquals([], CommunityNetworkLib::getSeries($cStructure, $ePlant, ['action' => NULL] + $filters)['months'], 'une série pérenne ne paraît pas, comme dans le calendrier');

		\user\ConnectionLib::setOnline(new \user\User());

	}

	/**
	 * La clé porte les fermes triées par identifiant, comme `CultivationFloorLib::withNetwork()` les pose, et non
	 * dans l'ordre où la population les rend.
	 *
	 * @param int[] $structures
	 */
	private function getNetworkKey(array $structures): string {

		sort($structures);

		$class = new \ReflectionClass(\aggregate\CultivationMonthLib::class);

		return $class->getConstant('CACHE_KEY_NETWORK').'-'.(int)\Cache::redis()->get($class->getConstant('CACHE_KEY_GENERATION')).'-'.sha1(implode(',', $structures));

	}

	/**
	 * Un réseau n'a pas de `map\Configuration` : les filtres d'une espèce ne la lisent pas.
	 */
	public function testFiltersOfANetworkWithoutConfiguration(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructure = $this->getStructure($this->communitySharing);

		$this->assertTrue(CommunityLib::getConfiguration($eStructure)->empty(), 'un réseau n\'a pas de configuration de ferme');

		$ePlant = \reference\Plant::model()
			->select(\reference\Plant::getSelection())
			->whereId(\structure\CommunityFixtureTest::PLANT_REFERENCE)
			->get();

		$filters = CommunityLib::getFilters($eStructure, $ePlant, ['seasonCreate' => '2026']);

		$this->assertEquals(NULL, $filters['seasonCreate'], 'pas de saison de création sur un réseau');
		$this->assertEquals(NULL, $filters['bedWidth'], 'ni de largeur de planche de ferme');

	}

}
?>
