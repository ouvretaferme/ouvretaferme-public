<?php
namespace network;

/**
 * La fiche d'une ferme dans un réseau (`/groupe/{id}/ferme/{producer}`) : l'équipe lit les ateliers et les surfaces de
 * toutes les fermes rattachées, un autre membre ceux des fermes qui lui ouvrent leur profil
 * (`Producer::canReadProfile()`, `ProducerLib::fillSystem()`).
 *
 * La colonne des fermes et l'annonce d'une ferme qui rejoint suivent la même règle
 * (`\structure\CommunityRightLib::readsSystem()`) : le cas qui les réunit rougit si l'une des trois s'en écarte.
 *
 * Décor : celui de `ProducerDecorTest`, où F2 reçoit un système et un atelier.
 *
 * Lancement : dev/test package=network file=ProducerSheet
 */
class ProducerSheetTest extends ProducerDecorTest {

	const POSTCODE = '98765';

	public function setUp(): void {

		parent::setUp();

		$eStructure = new \structure\Structure(['id' => \structure\FixtureLib::F2]);

		\structure\ProductionLib::deleteCache($eStructure);

		// Hors build() : le décor pose un atelier et une surface connus, sans rien valider d'une saisie.
		\structure\ProductionLib::replaceCollection($eStructure, new \Collection([
			new \structure\Production([
				'structure' => $eStructure,
				'fqn' => 'maraichage',
				'area' => 1.5,
				'organic' => \structure\Production::NO
			])
		]));

		$eSystem = \structure\SystemLib::getByStructure($eStructure);
		$eSystem['totalArea'] = 4.5;
		\structure\SystemLib::update($eSystem, ['totalArea']);

	}

	/** Les ateliers d'une ferme vivent 24 h dans Redis, que l'annulation de la transaction n'atteint pas. */
	public function tearDown(): void {

		parent::tearDown();

		\structure\ProductionLib::deleteCache(new \structure\Structure(['id' => \structure\FixtureLib::F2]));

	}

	public function testStaffReadsAFarmThatSharesNothing(): void {

		$eProducer = $this->getProducer(\structure\FixtureLib::F2);

		[$action, $data] = $this->open($eProducer, $this->getUser(self::ADVISOR));

		$this->assertEquals(\CommunityAction::class, $action, 'le conseiller ouvre la fiche');
		$this->assertFalse($data->eProducer['sharesProduction'], 'le cas : F2 ne partage pas sa production');
		$this->assertEquals(4.5, $data->eProducer['eSystem']['totalArea'], 'il en lit la surface');
		$this->assertEquals(['maraichage'], $data->eProducer['cProduction']->getColumn('fqn'), 'et l\'atelier');
		$this->assertTrue($data->eProducer['cPerson']->notEmpty(), 'et les personnes');

		$html = $this->render($data->eProducer, $this->getUser(self::ADVISOR));

		$this->assertTrue(str_contains($html, '4,5 ha'), 'la surface s\'écrit avec une virgule');
		$this->assertFalse(str_contains($html, '/ferme/'.\structure\FixtureLib::F2.'/'), 'le plan de culture reste fermé, son lien ne se pose pas');

		[, $dataShared] = $this->open($this->getProducer(\structure\FixtureLib::F1), $this->getUser(self::ADVISOR));

		$this->assertTrue(str_contains($this->render($dataShared->eProducer, $this->getUser(self::ADVISOR)), 'href="/ferme/'.\structure\FixtureLib::F1.'/'), 'le témoin : le lien se pose sur F1, qui partage le sien');

	}

	/** « Plan de culture » mène au plan de culture, aussi pour qui gère la ferme et travaille d'habitude sur sa semaine. */
	public function testPlanLinkOpensTheSeriesOfWhoManagesTheFarm(): void {

		$eUser = $this->getUser(self::FARMER);

		[$action, $data] = $this->open($this->getProducer(\structure\FixtureLib::F1), $eUser);

		if($this->assertEquals(\CommunityAction::class, $action, 'le producteur ouvre la fiche de sa ferme') === FALSE) {
			return;
		}

		$this->assertTrue($this->under($eUser, fn() => $data->eProducer['structureProducer']->canManage()), 'le cas : il gère F1');
		$this->assertTrue(str_contains($this->render($data->eProducer, $eUser), 'href="/ferme/'.\structure\FixtureLib::F1.'/series'), 'le bouton ouvre les séries de F1');

	}

	/**
	 * Un producteur du réseau et un encadrant ne lisent que les fermes qui leur ouvrent leur profil, sans les personnes
	 * ni le code postal. Une ferme fermée répond comme une ferme absente.
	 */
	public function testOthersReadOpenProfilesOnly(): void {

		$eProducer = $this->getProducer(\structure\FixtureLib::F2);

		$readers = [
			'un producteur' => $this->getUser(self::FARMER),
			'un encadrant' => $this->createMember('supervisor', new \Collection([$this->eStructureNetwork])),
		];

		foreach($readers as $label => $eUser) {

			$this->setProfile(\structure\Structure::NONE);
			$this->assertEquals(\NotExistsAction::class, $this->open($eProducer, $eUser)[0], $label.' : le profil fermé ne s\'ouvre pas');

			$this->setProfile(\structure\Structure::MEMBERS);
			[$action, $data] = $this->open($eProducer, $eUser);

			$this->assertEquals(\CommunityAction::class, $action, $label.' : le profil ouvert aux groupes s\'ouvre');
			$this->assertEquals(4.5, $data->eProducer['eSystem']['totalArea'], $label.' : avec la surface');
			$this->assertEquals(['maraichage'], $data->eProducer['cProduction']->getColumn('fqn'), $label.' : et l\'atelier');
			$this->assertFalse($data->eProducer->offsetExists('cPerson'), $label.' : les personnes ne se chargent pas');

			$html = $this->render($data->eProducer, $eUser);

			$this->assertTrue(str_contains($html, '4,5 ha'), $label.' : le témoin, la surface est à l\'écran');
			$this->assertFalse(str_contains($html, self::POSTCODE), $label.' : le code postal n\'y est pas');
			$this->assertFalse(str_contains($html, 'data-ajax='), $label.' : ni aucun geste');

		}

		$this->assertTrue(str_contains($this->render($this->open($eProducer, $this->getUser(self::ADVISOR))[1]->eProducer, $this->getUser(self::ADVISOR)), self::POSTCODE), 'le témoin : le conseiller lit le code postal');

	}

	/** Une ferme que le réseau suit sans qu'elle soit rattachée n'a ni profil ni ateliers à ouvrir. */
	public function testFarmWithoutAccount(): void {

		$eProducer = new Producer([
			'community' => $this->eStructureNetwork,
			'name' => 'zzTest Sans compte',
			'postcode' => self::POSTCODE
		]);

		// Hors build() : le test veut une fiche sans structure, que le formulaire crée de même.
		ProducerLib::create($eProducer);

		$this->assertEquals(\NotExistsAction::class, $this->open($eProducer, $this->getUser(self::FARMER))[0], 'un producteur ne l\'ouvre pas');

		[$action, $data] = $this->open($eProducer, $this->getUser(self::ADVISOR));

		$this->assertEquals(\CommunityAction::class, $action, 'le conseiller l\'ouvre');
		$this->assertTrue($data->eProducer['eSystem']->empty() and $data->eProducer['cProduction']->empty(), 'sans atelier');
		$this->assertTrue(str_contains($this->render($data->eProducer, $this->getUser(self::ADVISOR)), self::POSTCODE), 'avec le code postal que le réseau a saisi');

	}

	/**
	 * Le rattachement tombé, la fiche garde sa structure et n'en rend plus rien, à personne. Une fiche d'un autre réseau
	 * ne s'ouvre pas par l'adresse de celui-ci.
	 */
	public function testDetachedAndForeignFarm(): void {

		$this->setProfile(\structure\Structure::MEMBERS);

		$eProducer = $this->getProducer(\structure\FixtureLib::F2);

		$eStructureOther = \structure\StructureLib::getById(\structure\FixtureLib::G7);
		$eProducerForeign = new Producer(['community' => $eStructureOther, 'name' => 'zzTest Autre réseau']);

		// Hors build() : la fiche appartient à un réseau que le lecteur ne tient pas.
		ProducerLib::create($eProducerForeign);

		$eUserBoth = $this->createMember('advisor', new \Collection([$this->eStructureNetwork, $eStructureOther]));

		$this->assertEquals(\NotExistsAction::class, $this->open($eProducerForeign, $eUserBoth)[0], 'la fiche d\'un autre réseau, même pour qui conseille les deux');
		$this->assertEquals(\CommunityAction::class, $this->open($eProducerForeign, $eUserBoth, $eStructureOther)[0], 'le témoin : à l\'adresse de son réseau, elle s\'ouvre');
		$this->assertEquals(\CommunityAction::class, $this->open($eProducer, $this->getUser(self::FARMER))[0], 'le témoin : rattachée, F2 s\'ouvre');

		\structure\AffiliationLib::deleteByStructures(new \structure\Structure(['id' => \structure\FixtureLib::F2]), $this->eStructureNetwork);

		$this->assertEquals(\NotExistsAction::class, $this->open($eProducer, $this->getUser(self::FARMER))[0], 'détachée, un producteur ne l\'ouvre plus');

		[$action, $data] = $this->open($eProducer, $this->getUser(self::ADVISOR));

		$this->assertEquals([\CommunityAction::class, \structure\FixtureLib::F2], [$action, $data->eProducer['structureProducer']['id']], 'le conseiller garde la fiche, qui cite encore la structure');
		$this->assertTrue($data->eProducer['eSystem']->empty() and $data->eProducer['cProduction']->empty(), 'sans rien lire de la ferme');

	}

	/** Les trois lecteurs de la règle rendent le même verdict sur F2, et le contraire pour un producteur dans la colonne. */
	public function testSheetRailAndAnnouncementAgree(): void {

		$eUserAdvisor = $this->getUser(self::ADVISOR);

		$sheet = $this->open($this->getProducer(\structure\FixtureLib::F2), $eUserAdvisor)[1]->eProducer['cProduction']->getColumn('fqn');
		$announcement = \structure\NotificationLib::describe(\structure\NotificationLib::PRODUCER_JOINED, $this->eStructureNetwork, \structure\FixtureLib::F2)['content']['productions'];

		$this->assertEquals([['maraichage'], ['maraichage'], ['maraichage']], [$sheet, $this->getRail($eUserAdvisor), $announcement], 'la fiche, la colonne des fermes et l\'annonce, pour l\'équipe');
		$this->assertEquals([], $this->getRail($this->getUser(self::FARMER)), 'la colonne d\'un producteur ne montre pas les ateliers d\'une ferme qui ne les partage pas');

	}

	/** Les ateliers de F2 dans la colonne des fermes, telle que le gabarit d'un groupe la prépare. */
	private function getRail(\user\User $eUser): array {

		return $this->under($eUser, function() {

			$ccStructure = \structure\AffiliationLib::groupStructuresByUser(\structure\AffiliationLib::getByCommunity($this->eStructureNetwork));

			\structure\ProfileLib::prepareRailProductions($ccStructure, $this->eStructureNetwork);

			$fqns = NULL;

			foreach($ccStructure as $cStructure) {

				if($cStructure->offsetExists(\structure\FixtureLib::F2)) {
					$fqns = $cStructure[\structure\FixtureLib::F2]['cProduction']->getColumn('fqn');
				}

			}

			$this->assertDecorPresent($fqns !== NULL, 'F2 dans la colonne des fermes de G3');

			return $fqns ?? [];

		});

	}

	private function setProfile(string $visibility): void {

		// Écriture directe de deux colonnes du décor, sans l'empreinte ni le cache que pose `StructureLib::update()` :
		// la fiche lit F2 par ses rattachements.
		\structure\Structure::model()
			->whereId(\structure\FixtureLib::F2)
			->update(['profileVisibility' => $visibility, 'legalPostcode' => self::POSTCODE]);

	}

	private function render(Producer $eProducer, \user\User $eUser): string {

		return $this->under($eUser, fn() => new ProducerUi()->getTitle($eProducer).new ProducerUi()->getOne($eProducer));

	}

	/** La fiche lue sous `$eUser`, à l'adresse de G3 par défaut : la classe de ce qu'elle lève, et ce qu'elle a préparé. */
	private function open(Producer $eProducer, \user\User $eUser, \structure\Structure $eStructure = new \structure\Structure()): array {

		$structure = $eStructure->empty() ? $this->eStructureNetwork['id'] : $eStructure['id'];

		[$action, $data] = $this->openPage('groupe/'.$structure.'/ferme/'.$eProducer['id'], ['id' => (string)$structure, 'producer' => (string)$eProducer['id']], $eUser);

		return [get_class($action), $data];

	}

}
?>
