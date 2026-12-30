<?php
namespace structure;

/**
 * Les cartes de l'onglet Fermes d'un groupe et leurs cases, qui ouvrent le bandeau « Pour les fermes
 * sélectionnées ». Elles se cochent dans un groupe de formation : l'équipe d'un réseau a la liste de ses
 * fermes et ses cases dans leur onglet (`network\ProducerUi::getList()`, `network/test/ProducerList.t.php`),
 * et un producteur ne compare pas.
 *
 * Une case ne se pose que sur une ferme de membre : une ferme projet appartient au groupe et ne lui
 * partage rien, il n'y a rien à y comparer. C'est la raison pour laquelle la case est
 * passée en `aside` par l'appelant et non posée dans `getGroupPanel()`, que les deux natures
 * partagent : descendre la case dans le panneau commun la donnerait aussi aux fermes projet, et ce
 * test le dit.
 *
 * La page est exécutée pour de vrai (`Page::execute()`), puis la vue rendue avec ce que la page a
 * préparé : c'est la préparation de la page qui pose `sharing`, et une UI appelée avec
 * une donnée montée à la main prouverait seulement que le test sait la monter.
 *
 * La carte d'une ferme qui ne partage pas son plan de culture le dit à qui l'a apportée, qui en décide, et
 * n'en dit rien aux autres membres.
 *
 * Chaque absence attendue est précédée de sa présence : la ferme projet est bien préparée par la
 * page, et la ferme de membre porte bien sa case.
 *
 * Décor : le groupe partageant G4, sa ferme projet P1, F6 qui lui partage son plan de culture et F9
 * qui ne le partage pas. G4 passe en formation le temps d'une transaction.
 *
 * Lancement : dev/test package=structure file=FarmsBatch
 */
class FarmsBatchTest extends CommunityRouteTest {

	/** Le parent ne vide pas les rattachements, que la page mémoïse pour le groupe passé en formation. */
	public function tearDown(): void {

		parent::tearDown();

		$this->forgetMemoized();

	}

	/**
	 * Le rendu de l'onglet Fermes du groupe partageant, lu par le lecteur principal : les cases,
	 * indexées par ferme, avec leurs marques `data-batch`.
	 */
	private function getBatch(): array {

		$data = $this->runFarmsRoute($this->user);
		$html = $this->getHtml($data);

		$document = new \DOMDocument();
		// Le HTML5 du produit (`svg`, `use`, `&` nus dans les adresses) fait parler libxml, qui ne connaît
		// que HTML 4 : ses remarques sont écartées, un vrai avertissement restant visible ailleurs.
		$errors = libxml_use_internal_errors(TRUE);
		$document->loadHTML('<?xml encoding="utf-8"?><body>'.$html.'</body>');
		libxml_clear_errors();
		libxml_use_internal_errors($errors);

		$boxes = [];

		foreach($document->getElementsByTagName('input') as $node) {
			if($node->getAttribute('name') === 'batch[]') {
				$boxes[(int)$node->getAttribute('value')] = explode(' ', $node->getAttribute('data-batch'));
			}
		}

		return [
			'data' => $data,
			'html' => $html,
			'boxes' => $boxes,
			'menu' => ($document->getElementById('batch-farm') !== NULL)
		];

	}

	private function getHtml(\stdClass $data): string {

		$class = StructureUi::getClass($data->e);

		return new $class()->getStructures(
			$data->e,
			$data->eCommunity,
			$data->cStructureMine,
			$data->cStructureProject,
			$data->cStructureMember,
			$data->e->canManage(),
			$data->hasShareable,
			$data->hasProducer,
			$data->eSection
		);

	}

	/** Le décor ne donne aux deux lecteurs que le rôle d'administrateur : `$role` prête l'autre, en mémoire. */
	private function runFarmsRoute(int $user, ?string $role = NULL): \stdClass {

		\user\ConnectionLib::setOnline(\user\UserLib::getById($user));

		if($role !== NULL) {
			$eStructure = StructureLib::getById($this->communitySharing);
			$eStructure->getMemberReal()['role'] = RoleLib::getOne($eStructure, $role);
		}

		$method = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $method->getValue();
		$method->setValue(NULL, 'GET');

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$getBefore = $_GET;
		$_GET = ['id' => (string)$this->communitySharing];
		$data = new \stdClass();

		// Ce que le démarrage de l'application pose avant toute page (`main/Lime.s.php`),
		// et que `Page::execute()` ne rejoue pas : le lecteur, et aucun sous-groupe choisi.
		$data->eUserOnline = \user\ConnectionLib::getOnline();
		$data->eSection = new Section();

		try {
			\Page::execute(\Route::getCompatiblePages('groupe/'.$this->communitySharing.'/fermes'), $data);
			$this->assertFail('l\'onglet Fermes n\'a levé aucune action');
		} catch(\ViewAction) {
			return $data;
		} finally {
			$_GET = $getBefore;
			$method->setValue(NULL, $methodBefore);
		}

		return $data;

	}

	public function testProjectFarmHasNoBox(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->placeEducation();

		['data' => $data, 'boxes' => $boxes] = $this->getBatch();

		$this->assertTrue($data->e->isEducation(), 'le cas : un groupe de formation');
		$this->assertTrue(in_array($this->structureProject, $data->cStructureProject->getIds()), 'la ferme projet est préparée par la page');

		$this->assertTrue(isset($boxes[self::STRUCTURE_SHARED]), 'une ferme de membre porte sa case');
		$this->assertFalse(isset($boxes[$this->structureProject]), 'la ferme projet ne porte pas de case');

	}

	/** Une formation lit le plan de culture de toute ferme apportée, quoi que porte son rattachement. */
	public function testBoxCarriesSharing(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$this->placeEducation();

		['boxes' => $boxes, 'menu' => $menu] = $this->getBatch();

		$this->assertTrue($menu, 'le bandeau des fermes cochées est rendu');

		foreach([self::STRUCTURE_SHARED, $this->structureSharedWithoutProduction] as $structure) {
			$this->assertEquals([TRUE, TRUE], [in_array('accept-system', $boxes[$structure] ?? [], TRUE), in_array('accept-cultures', $boxes[$structure] ?? [], TRUE)], 'la ferme '.$structure.' accepte la comparaison des systèmes et des cultures');
		}

	}

	/** L'équipe d'un réseau coche ses fermes dans leur liste, et ne trouve ici que ses fermes projet. */
	public function testNetworkTeamHasNoCard(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		['data' => $data, 'html' => $html, 'boxes' => $boxes, 'menu' => $menu] = $this->getBatch();

		$this->assertEquals([TRUE, TRUE], [$data->e->isNetwork(), $data->e->canManage()], 'le cas : l\'équipe d\'un réseau');
		$this->assertEquals([[], FALSE], [$boxes, $menu], 'ni case ni bandeau');
		$this->assertTrue(str_contains($html, encode(self::NAME_STRUCTURE_PROJECT)), 'la ferme projet du réseau y est');
		$this->assertFalse(str_contains($html, encode(self::NAME_STRUCTURE_SHARED_WITHOUT_PRODUCTION)), 'et les fermes des membres n\'y sont pas');

	}

	/** La ferme que son producteur n'a pas ouverte : lui le lit, un autre producteur ne lit rien. */
	public function testRefusedShareIsSaidToItsProducerOnly(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$refused = 'Plan de culture non partagé';

		$data = $this->runFarmsRoute($this->user, 'member');
		$html = $this->getHtml($data);

		$this->assertEquals([FALSE, TRUE], [$data->e->canManage(), $data->cStructureMine->offsetExists($this->structureSharedWithoutProduction)], 'le témoin : le lecteur est producteur, et la ferme est la sienne');
		$this->assertEquals(1, substr_count($html, $refused), 'il lit que sa ferme ne partage pas son plan de culture, sur elle seule');
		$this->assertFalse(str_contains($html, 'badge-outline color-muted'), 'en texte, sans le cadre d\'un bouton');

		$this->forgetMemoized();

		$data = $this->runFarmsRoute($this->userOther, 'member');
		$html = $this->getHtml($data);

		$this->assertEquals([FALSE, TRUE], [$data->e->canManage(), str_contains($html, self::NAME_STRUCTURE_SHARED_WITHOUT_PRODUCTION)], 'le témoin : un producteur voit la carte de cette ferme');
		$this->assertFalse(str_contains($html, $refused), 'et n\'y lit rien d\'un partage qui ne le regarde pas');

	}

}
