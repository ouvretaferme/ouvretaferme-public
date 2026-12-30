<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * « Saisir une vente » dans une structure qui n'a pas dit si elle est redevable de la TVA : les pages qui ouvrent le
 * panneau posent la question à la place du formulaire, à qui gère la structure, et disent ce qui manque à qui vend sans
 * la gérer. Avant, elles refusaient sans un mot. L'envoi d'une vente reste refusé tant que la réponse manque, et les
 * refus qui ne tiennent pas à la TVA (droit de vendre, groupe) ne changent pas.
 *
 * Lancement : dev/test package=selling file=SaleCreateVat
 */
class SaleCreateVatTest extends \catalog\CatalogFixtureTest {

	use \structure\PageReplayFixture;

	/** Le titre du panneau et la question posée, pour chaque adresse qui saisit une vente. */
	const PANELS = [
		'une vente' => ['create', [], 'Nouvelle vente', 'pour saisir une vente'],
		'un marché' => ['create', ['market' => '1'], 'Nouvelle vente avec la caisse enregistreuse', 'pour saisir une vente'],
		'un achat' => ['create', ['purchase' => '1'], 'Nouvel achat', 'pour saisir un achat'],
		'une vente à plusieurs clients' => ['createCollection', [], 'Nouvelle vente', 'pour saisir une vente'],
		'un panier depuis un catalogue' => ['createComposition', [], 'Composer un panier', 'pour composer un panier'],
	];

	protected function getTransactionModel(): \ModuleModel {
		return \structure\Configuration::model();
	}

	public function tearDown(): void {

		parent::tearDown();

		// Propriétés de processus : la transaction ne les annule pas
		\structure\ConfigurationLib::forget($this->eStructure);
		\structure\MemberLib::clearCache();

	}

	public function testManagerIsAskedForVat(): void {

		$this->storeVat(NULL);

		$eUser = $this->getAdmin();

		foreach(self::PANELS as $label => [$name, $input, $title, $question]) {

			$panel = $this->getPanel($label, $name, $input, $eUser);

			$this->assertEquals('panel-sale-create', $panel->id, $label.' : le panneau garde son identifiant');
			$this->assertEquals($title, $panel->title, $label.' : le panneau garde son titre');
			$this->assertTrue(str_contains($panel->body, $question), $label.' : la question dit ce qu\'elle ouvre');
			$this->assertEquals(['/structure/configuration:doUpdateVat'], $this->getFormActions($panel->body), $label.' : le seul formulaire est celui de la TVA');

		}

	}

	public function testSellerReadsWhatIsMissing(): void {

		$this->storeVat(NULL);

		$eUser = $this->createMemberUser(['selling' => TRUE]);

		foreach(self::PANELS as $label => [$name, $input, , $question]) {

			$panel = $this->getPanel($label, $name, $input, $eUser);

			$this->assertEquals([], $this->getFormActions($panel->body), $label.' : aucun formulaire à qui ne peut pas répondre');
			$this->assertTrue(str_contains($panel->body, $question), $label.' : ce qui manque se lit');
			$this->assertTrue(str_contains($panel->body, 'Seule une personne qui gère la structure'), $label.' : et qui peut y répondre');

		}

	}

	/** Le droit de vendre se juge avant la TVA : qui ne l'a pas ne lit rien du réglage. */
	public function testMemberWithoutSellingIsRefused(): void {

		$this->storeVat(NULL);

		$eUser = $this->createMemberUser(['planning' => \structure\Role::FULL]);

		foreach(self::PANELS as $label => [$name, $input]) {

			$thrown = $this->open($name, $input, $eUser);

			$this->assertTrue($thrown instanceof \NotAction, $label.' est refusée ('.$this->describeThrown($thrown).')');

		}

	}

	public function testAnsweredVatOpensTheForm(): void {

		foreach(['redevable' => TRUE, 'non redevable' => FALSE] as $regime => $hasVat) {

			$this->storeVat($hasVat);

			foreach(['create', 'createCollection'] as $name) {

				$thrown = $this->open($name, [], $this->getAdmin());

				$this->assertTrue($thrown instanceof \ViewAction, $regime.', '.$name.' ('.$this->describeThrown($thrown).')');
				$this->assertEquals(NULL, new \ReflectionProperty(\ViewAction::class, 'path')->getValue($thrown), $regime.', '.$name.' : la page rend sa propre vue, le formulaire de vente');

			}

		}

	}

	public function testPostStaysRefusedWithoutVat(): void {

		// Avant la configuration des ventes, que les autres tests prennent après celle de la structure : dans l'ordre inverse,
		// deux tests s'interbloquent.
		\structure\FixtureLib::lockRegimeRows($this->eStructure);

		$input = ['structure' => (string)$this->eStructure['id'], 'customer' => (string)$this->getCustomer()['id'], 'deliveredAt' => \Clock::date()];

		foreach(['doCreate', 'doCreateCollection'] as $name) {

			$this->storeVat(NULL);

			$sales = $this->countSales();
			$thrown = $this->replayPage('selling/sale', $name, 'POST', $this->getAdmin(), $input + ['customers' => [$input['customer']]]);

			$this->assertTrue($thrown instanceof \NotAction, $name.' est refusé ('.$this->describeThrown($thrown).')');
			$this->assertTrue(str_contains((string)$this->getRefusedText($thrown), 'acceptCreate'), $name.' : par l\'état de la structure ('.$this->getRefusedText($thrown).')');
			$this->assertEquals($sales, $this->countSales(), $name.' : aucune vente écrite');

			// Témoin : le même envoi, la réponse donnée, n'est plus arrêté par ce contrôle
			$this->storeVat(TRUE);

			$thrown = $this->replayPage('selling/sale', $name, 'POST', $this->getAdmin(), $input + ['customers' => [$input['customer']]]);

			$this->assertFalse($thrown instanceof \NotAction, $name.' : témoin, l\'envoi passe le contrôle ('.$this->describeThrown($thrown).')');

		}

	}

	/** Un groupe et une structure sans statut juridique ne vendent pas : la question de la TVA ne prend pas la place de ce refus. */
	public function testOtherRefusalsStay(): void {

		$this->storeVat(NULL);

		$this->assertTrue(new Sale(['structure' => $this->eStructure])->acceptCreatePanel(), 'témoin : le panneau s\'ouvre dans une structure qui peut vendre');
		$this->assertFalse(new Sale(['structure' => $this->eStructure])->acceptCreate(), 'et la vente y reste refusée sans réponse');

		$eStructureGroup = \structure\StructureLib::getById(\structure\FixtureLib::G3);
		$this->assertTrue($eStructureGroup->isCommunity(), 'prémisse : la structure est un groupe');
		$this->assertFalse(new Sale(['structure' => $eStructureGroup])->acceptCreatePanel(), 'un groupe n\'ouvre pas le panneau');

		$eStructureIllegal = clone $this->eStructure;
		$eStructureIllegal['isLegal'] = FALSE;
		$this->assertFalse(new Sale(['structure' => $eStructureIllegal])->acceptCreatePanel(), 'une structure sans statut juridique non plus');

	}

	private function open(string $name, array $input, \user\User $eUser): \Throwable {
		return $this->replayPage('selling/sale', $name, 'GET', $eUser, ['structure' => (string)$this->eStructure['id']] + $input);
	}

	/** Le panneau que rend la vue de la question, pour la personne qui l'ouvre. */
	private function getPanel(string $label, string $name, array $input, \user\User $eUser): \Panel {

		$thrown = $this->open($name, $input, $eUser);

		$this->assertTrue($thrown instanceof \ViewAction, $label.' s\'ouvre ('.$this->describeThrown($thrown).')');
		$this->assertEquals(':createVat', new \ReflectionProperty(\ViewAction::class, 'path')->getValue($thrown), $label.' : la question à la place du formulaire');

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
		$view = $this->getView('selling/sale', 'createVat');
		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);

		// Le rejeu a rendu la main à la personne d'avant : le panneau se rend pour celle qui l'ouvre
		$eUserBefore = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUser);
		\structure\Structure::resetConnected();
		$this->openStructure($data->e['structure']);

		try {
			return new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
		} finally {
			\user\ConnectionLib::setOnline($eUserBefore);
			$this->openStructure($this->eStructure);
		}

	}

	private function getFormActions(string $html): array {

		preg_match_all('/<form[^>]*\sdata-ajax-form="([^"]*)"/', $html, $matches);

		return $matches[1];

	}

	/** Posée en base sans build() : l'état de départ, que les pages lisent ensuite. */
	private function storeVat(?bool $hasVat): void {

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	private function countSales(): int {

		return Sale::model()
			->whereStructure($this->eStructure)
			->count();

	}

	/** Une personne d'ailleurs, entrée dans la structure du test avec les seuls droits donnés. */
	private function createMemberUser(array $rights): \user\User {

		$eUser = \user\UserLib::getByEmail('decor.a1.referent@example.org');

		$eRole = new \structure\Role([
			'structure' => $this->eStructure,
			'name' => 'Vente '.substr(uniqid(), -8),
			'fqn' => NULL
		] + $rights);

		\structure\RoleLib::create($eRole);

		\structure\MemberLib::create(new \structure\Member([
			'user' => $eUser,
			'structure' => $this->eStructure,
			'role' => $eRole,
			'status' => \structure\Member::IN,
		]));

		\structure\MemberLib::clearCache();

		return $eUser;

	}

}
?>
