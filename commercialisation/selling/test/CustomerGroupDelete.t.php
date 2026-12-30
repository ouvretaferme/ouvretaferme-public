<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Supprimer un groupe de clients (`selling/customerGroup:doDelete`) mène à la liste des groupes. Le geste part aussi de la
 * page du groupe : la recharger demandait un groupe qui n'existe plus, et rendait une erreur 404.
 *
 * Les groupes sont semés dans la transaction de la méthode, annulée au `tearDown()`.
 *
 * Lancement : dev/test package=selling file=CustomerGroupDelete
 */
class CustomerGroupDeleteTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerGroupModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		// Les adhésions de ce test disparaissent avec sa transaction, pas du cache du processus
		\structure\MemberLib::clearCache();

	}

	public function testDeletedGroupLeadsToTheList(): void {

		$eCustomerGroup = $this->createGroup('zzDeleteGone');
		$eCustomerGroupKept = $this->createGroup('zzDeleteKept');

		$thrown = $this->replayPost('/selling/customerGroup:doDelete', ['id' => (string)$eCustomerGroup['id']]);

		if($this->assertTrue($thrown instanceof \RedirectAction, 'la suppression mène à une autre page : '.$this->describeThrown($thrown)) === FALSE) {
			return;
		}

		$this->assertEquals(
			'/selling/customerGroup:manage?structure='.$this->eStructure['id'].'&success=selling\\CustomerGroup::deleted',
			new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($thrown),
			'celle de la liste des groupes de la structure, avec le message de la suppression'
		);
		$this->assertEquals('replace', new \ReflectionProperty(\RedirectAction::class, 'mode')->getValue($thrown), 'à la place de la page du groupe dans l\'historique');

		$this->assertFalse($this->isGroup($eCustomerGroup), 'le groupe est supprimé');
		$this->assertTrue($this->isGroup($eCustomerGroupKept), 'l\'autre groupe reste');

		$ids = $this->getListed();

		$this->assertTrue(in_array($eCustomerGroupKept['id'], $ids, TRUE), 'témoin : la liste montre l\'autre groupe');
		$this->assertFalse(in_array($eCustomerGroup['id'], $ids, TRUE), 'la liste ne montre plus le groupe supprimé');

	}

	/** Un membre qui vend sans administrer la structure garde le refus d'avant, et le groupe. */
	public function testMemberWithoutManageDeletesNothing(): void {

		$eCustomerGroup = $this->createGroup('zzDeleteRefused');

		$thrown = $this->replayPage('selling/customerGroup', 'doDelete', 'POST', $this->createSeller(), ['id' => (string)$eCustomerGroup['id']]);

		$this->assertTrue($thrown instanceof \NotAllowedAction, 'la suppression est refusée : '.$this->describeThrown($thrown));
		$this->assertTrue($this->isGroup($eCustomerGroup), 'le groupe reste');

	}

	/** Les groupes que rend la page où mène la suppression. */
	private function getListed(): array {

		$thrown = $this->replayPage('selling/customerGroup', 'manage', 'GET', $this->getAdmin(), ['structure' => (string)$this->eStructure['id']]);

		if($this->assertTrue($thrown instanceof \ViewAction, 'la liste s\'ouvre : '.$this->describeThrown($thrown)) === FALSE) {
			return [];
		}

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown)->cCustomerGroup->getIds();

	}

	private function isGroup(CustomerGroup $eCustomerGroup): bool {

		return CustomerGroup::model()
			->whereId($eCustomerGroup['id'])
			->exists();

	}

	private function createGroup(string $name): CustomerGroup {

		// Sans build() : il vérifierait la saisie du groupe, que ce test n'éprouve pas
		$eCustomerGroup = new CustomerGroup([
			'structure' => $this->eStructure,
			'name' => $name,
			'color' => '#336699',
			'type' => CustomerGroup::PRO,
		]);

		CustomerGroupLib::create($eCustomerGroup);

		return $eCustomerGroup;

	}

	/** Le compte d'un membre qui a le rôle de vente, et lui seul. */
	private function createSeller(): \user\User {

		$eRole = new \structure\Role([
			'structure' => $this->eStructure,
			// Vingt caractères au plus (`structure.yml`), uniques dans la structure
			'name' => 'Vend '.substr(uniqid(), -8),
			'fqn' => NULL,
			'admin' => FALSE,
			'selling' => TRUE,
			'accounting' => \structure\Role::DENIED,
		]);

		// Sans build() : il jugerait le nom et les droits que saisit le gérant ; le test pose les seuls droits qu'il éprouve
		\structure\RoleLib::create($eRole);

		$eUser = $this->getUser();

		// Sans build() : un membre vient d'une invitation acceptée, dont le test n'éprouve rien
		\structure\MemberLib::create(new \structure\Member([
			'user' => $eUser,
			'structure' => $this->eStructure,
			'role' => $eRole,
			'status' => \structure\Member::IN,
		]));

		\structure\MemberLib::clearCache();

		return \user\UserLib::getById($eUser['id']);

	}

}
?>
