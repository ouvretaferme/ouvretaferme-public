<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Qui cherche un client ou un groupe de clients par son nom (`selling/customer:query`, `selling/customerGroup:query`).
 *
 * Les clients se lisent avec le rôle de vente, et avec la comptabilité, dont la fiche d'un tiers porte le champ client.
 * Les groupes ne servent qu'aux écrans de vente. Un membre qui n'a ni l'un ni l'autre ne reçoit rien.
 *
 * Lancement : dev/test package=selling file=CustomerSearchRight
 */
class CustomerSearchRightTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new CustomerModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		// Les adhésions de ce test disparaissent avec sa transaction, pas du cache du processus
		\structure\MemberLib::clearCache();

	}

	/** Le compte d'un membre de la structure qui n'a que les droits passés. */
	private function createMember(array $rights): \user\User {

		$eRole = new \structure\Role($rights + [
			'structure' => $this->eStructure,
			// Vingt caractères au plus (`structure.yml`), uniques dans la structure
			'name' => 'Cherche '.substr(uniqid(), -8),
			'fqn' => NULL,
			'admin' => FALSE,
			'selling' => FALSE,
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

	private function createCustomerNamed(string $name): Customer {

		$eCountry = \user\CountryLib::getByCode('FR');

		// Sans build() : il vérifierait la saisie de la fiche, dont seul le nom compte ici
		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRO,
			'destination' => NULL,
			'commercialName' => $name,
			'email' => 'catalog-fixture-ai-search-'.uniqid().'@example.org',
			'invoiceCountry' => $eCountry,
			'deliveryCountry' => $eCountry,
		]);

		CustomerLib::create($eCustomer);

		return $eCustomer;

	}

	private function createCustomerGroupNamed(string $name): CustomerGroup {

		// Sans build() : il vérifierait la saisie du groupe, dont seul le nom compte ici
		$eCustomerGroup = new CustomerGroup([
			'structure' => $this->eStructure,
			'name' => $name,
			'type' => CustomerGroup::PRO,
		]);

		CustomerGroupLib::create($eCustomerGroup);

		return $eCustomerGroup;

	}

	/** Les identifiants trouvés, NULL quand la recherche est refusée faute de droit. */
	private function search(string $request, \user\User $eUser, string $query, \Closure $read): ?array {

		$thrown = $this->replayPage($request, 'query', 'POST', $eUser, [
			'structure' => (string)$this->eStructure['id'],
			'query' => $query,
		] + (($request === 'selling/customerGroup') ? ['type' => CustomerGroup::PRO] : []));

		if($thrown instanceof \NotAllowedAction) {
			return NULL;
		}

		$this->assertTrue($thrown instanceof \ViewAction, $request.' rend ses résultats ('.$this->describeThrown($thrown).')');

		return $read(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown))->getIds();

	}

	private function searchCustomer(\user\User $eUser, string $query): ?array {
		return $this->search('selling/customer', $eUser, $query, fn(\stdClass $data) => $data->cCustomer);
	}

	private function searchCustomerGroup(\user\User $eUser, string $query): ?array {
		return $this->search('selling/customerGroup', $eUser, $query, fn(\stdClass $data) => $data->cCustomerGroup);
	}

	/** Un membre qui n'a ni la vente ni la comptabilité, comme un saisonnier, ne lit ni les clients ni les groupes. */
	public function testMemberWithoutSellingFindsNothing(): void {

		$name = 'Cherche '.uniqid();
		$eCustomer = $this->createCustomerNamed($name);
		$eCustomerGroup = $this->createCustomerGroupNamed($name);

		// Le témoin : la même recherche trouve la fiche et le groupe pour un administrateur
		$this->assertEquals([$eCustomer['id']], $this->searchCustomer($this->getAdmin(), $name), 'un administrateur trouve le client');
		$this->assertEquals([$eCustomerGroup['id']], $this->searchCustomerGroup($this->getAdmin(), $name), 'un administrateur trouve le groupe');

		$eUser = $this->createMember([]);

		$this->assertEquals(NULL, $this->searchCustomer($eUser, $name), 'un membre sans la vente ne cherche pas dans les clients');
		$this->assertEquals(NULL, $this->searchCustomerGroup($eUser, $name), 'un membre sans la vente ne cherche pas dans les groupes');

	}

	public function testSellerFindsCustomersAndGroups(): void {

		$name = 'Cherche '.uniqid();
		$eCustomer = $this->createCustomerNamed($name);
		$eCustomerGroup = $this->createCustomerGroupNamed($name);

		$eUser = $this->createMember(['selling' => TRUE]);

		$this->assertEquals([$eCustomer['id']], $this->searchCustomer($eUser, $name), 'un vendeur trouve le client');
		$this->assertEquals([$eCustomerGroup['id']], $this->searchCustomerGroup($eUser, $name), 'un vendeur trouve le groupe');

	}

	/** La fiche d'un tiers se rattache à un client : la comptabilité cherche donc dans les clients, sans la vente. */
	public function testAccountantFindsCustomersOnly(): void {

		$name = 'Cherche '.uniqid();
		$eCustomer = $this->createCustomerNamed($name);
		$this->createCustomerGroupNamed($name);

		$eUser = $this->createMember(['accounting' => \structure\Role::FULL]);

		$this->assertEquals([$eCustomer['id']], $this->searchCustomer($eUser, $name), 'la comptabilité trouve le client');
		$this->assertEquals(NULL, $this->searchCustomerGroup($eUser, $name), 'la comptabilité ne cherche pas dans les groupes');

	}

}
?>
