<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les groupes de clients au téléphone : chaque rang de la liste ouvre et modifie son propre groupe, et la page d'un groupe
 * porte les deux gestes que la roue de sa tête offrait.
 *
 * Les groupes sont semés dans la transaction de la méthode, annulée au `tearDown()`.
 *
 * Lancement : dev/test package=selling file=PhoneCustomerGroup
 */
class PhoneCustomerGroupTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerGroupModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		// Les adhésions de ce test disparaissent avec sa transaction, pas du cache du processus
		\structure\MemberLib::clearCache();

	}

	/** Un rang qui ouvrirait ou modifierait le groupe voisin changerait le mauvais groupe, sans rien à l'écran pour le voir. */
	public function testEachRowLeadsToItsOwnGroup(): void {

		$eCustomerGroupPro = $this->createGroup('zzRangPro', CustomerGroup::PRO);
		$eCustomerGroupPrivate = $this->createGroup('zzRangParticulier', CustomerGroup::PRIVATE);

		$document = $this->getRendered('manage', ['structure' => (string)$this->eStructure['id']]);

		foreach([$eCustomerGroupPro, $eCustomerGroupPrivate] as $eCustomerGroup) {

			$opened = '/selling/customerGroup:get?id='.$eCustomerGroup['id'];
			$updated = '/selling/customerGroup:update?id='.$eCustomerGroup['id'];

			$link = $document->querySelector('tr a[href="'.$opened.'"]');

			if($this->assertTrue($link !== NULL, $eCustomerGroup['name'].' a son rang') === FALSE) {
				continue;
			}

			$hrefs = [];

			foreach($link->closest('tr')->querySelectorAll('a[href]') as $a) {
				$hrefs[] = $a->getAttribute('href');
			}

			sort($hrefs);

			$this->assertEquals([$opened, $opened, $updated, $updated], $hrefs, $eCustomerGroup['name'].' : le nom et le chevron ouvrent le groupe, le glissé et la roue le modifient');

		}

	}

	/** La tête de la page n'a plus de roue : sans ces deux gestes, un groupe ne se modifierait ni ne se supprimerait plus d'ici. */
	public function testAGroupPageModifiesAndDeletesTheGroup(): void {

		$eCustomerGroup = $this->createGroup('zzPage', CustomerGroup::PRO);

		$document = $this->getRendered('get', ['id' => (string)$eCustomerGroup['id']]);

		$this->assertEquals(1, $document->querySelectorAll('a[href="/selling/customerGroup:update?id='.$eCustomerGroup['id'].'"]')->length, 'la page modifie le groupe');

		$delete = $document->querySelectorAll('a[data-ajax="/selling/customerGroup:doDelete"]');

		if($this->assertEquals(1, $delete->length, 'la page supprime le groupe') === FALSE) {
			return;
		}

		$this->assertEquals((string)$eCustomerGroup['id'], $delete->item(0)->getAttribute('post-id'), 'ce groupe et non un autre');
		$this->assertTrue((string)$delete->item(0)->getAttribute('data-confirm') !== '', 'après une confirmation');

	}

	/** Ces gestes sont ceux de qui gère la structure : un membre qui vend n'ouvre ni la liste ni la page. */
	public function testMemberWithoutManageOpensNeither(): void {

		$eCustomerGroup = $this->createGroup('zzRefus', CustomerGroup::PRO);
		$eUser = $this->createSeller();

		foreach([
			'manage' => ['structure' => (string)$this->eStructure['id']],
			'get' => ['id' => (string)$eCustomerGroup['id']],
		] as $name => $input) {

			$thrown = $this->replayPage('selling/customerGroup', $name, 'GET', $eUser, $input);

			$this->assertTrue($thrown instanceof \NotAllowedAction, $name.' est refusée : '.$this->describeThrown($thrown));

		}

	}

	private function getRendered(string $name, array $input): \Dom\HTMLDocument {

		$thrown = $this->replayPage('selling/customerGroup', $name, 'GET', $this->getAdmin(), $input);

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception($name.' ne s\'ouvre pas : '.$this->describeThrown($thrown));
		}

		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$this->renderReplayed($thrown, 'selling/customerGroup', $name), LIBXML_NOERROR);

	}

	private function createGroup(string $name, string $type): CustomerGroup {

		// Sans build() : il vérifierait la saisie du groupe, que ce test n'éprouve pas
		$eCustomerGroup = new CustomerGroup([
			'structure' => $this->eStructure,
			'name' => $name,
			'color' => '#336699',
			'type' => $type,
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
