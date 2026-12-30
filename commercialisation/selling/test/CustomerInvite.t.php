<?php
namespace selling;

/**
 * L'invitation d'un client : à qui elle s'adresse, et ce qu'elle laisse derrière elle quand elle ne
 * s'écrit pas.
 *
 * Le cadriciel compte les transactions imbriquées (`beginTransaction()`, `framework/core/Module.php`) :
 * une ouverture sans fermeture empêche le compteur de revenir à zéro, et tout ce que la requête écrit
 * ensuite part à l'annulation en fin de requête, sans erreur.
 *
 * Décor : un client de Ferme des Quatre Saisons (`FixtureLib::F1`), créé par le test et rattaché au
 * compte du décor qui n'est membre d'aucune structure (`FixtureLib::USERS`). Isolation : une
 * transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=CustomerInvite
 */
class CustomerInviteTest extends \dev\TransactionTest {

	/** Un compte qui n'est membre d'aucune structure : le test ne lui demande que d'exister. */
	const USER = 'decor.sans.structure@example.org';

	protected function getTransactionModel(): \ModuleModel {
		return new \structure\InviteModel();
	}

	/**
	 * Un client collectif ne reçoit pas d'invitation, et c'est l'état de la fiche qui le dit, donc
	 * acceptInvite(), que la page d'invitation demande avant tout.
	 */
	public function testCollectiveCustomerIsNotInvited(): void {

		$eCustomer = new Customer([
			'destination' => Customer::COLLECTIVE,
			'user' => new \user\User()
		]);

		$this->assertFalse($eCustomer->acceptInvite(), 'un client collectif accepte une invitation');

		$eCustomer['destination'] = Customer::INDIVIDUAL;

		$this->assertTrue($eCustomer->acceptInvite(), 'un client individuel sans compte refuse une invitation');

		$eCustomer['user'] = \user\UserLib::getByEmail(self::USER);

		if($this->assertDecorPresent($eCustomer['user']->notEmpty(), 'le compte '.self::USER.' du décor') === FALSE) {
			return;
		}

		$this->assertFalse($eCustomer->acceptInvite(), 'un client qui a déjà un compte accepte une invitation');

	}

	public function testCustomerWithUserLeavesNoTransactionOpen(): void {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);

		$eUser = \user\UserLib::getByEmail(self::USER);

		if($this->assertDecorPresent($eUser->notEmpty(), 'le compte '.self::USER.' du décor') === FALSE) {
			return;
		}

		$eCustomer = new Customer([
			'structure' => $eStructure,
			'type' => Customer::PRIVATE,
			'destination' => Customer::INDIVIDUAL,
			'firstName' => 'Décor',
			'lastName' => 'Invitation',
			'email' => 'customer-invite-ai@example.org',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		// Sans build() : le test veut la fiche telle que la page la poserait, sans repasser par le formulaire
		CustomerLib::create($eCustomer);

		// Sans CustomerLib : le rattachement à un compte ne se fait que par l'inscription du client, que le test n'a pas à rejouer
		Customer::model()->update($eCustomer, ['user' => $eUser]);

		$stackBefore = \structure\Invite::model()->getTransactionStates();

		\structure\InviteLib::create(new \structure\Invite([
			'structure' => $eStructure,
			'eCustomer' => $eCustomer,
			'type' => \structure\Invite::CUSTOMER,
			'email' => 'invite-transaction@example.org',
			'sendMail' => FALSE
		]));

		$this->assertEquals($stackBefore, \structure\Invite::model()->getTransactionStates(), 'l\'invitation d\'un client qui a un compte laisse une transaction ouverte');

		$this->assertFalse(CustomerInvite::model()->whereCustomer($eCustomer)->exists(), 'une invitation est créée pour un client qui a déjà un compte');

	}

	/**
	 * Un compte déjà rattaché à une autre fiche de la structure refuse l'invitation. `associateUser()` taisait le
	 * doublon : l'invitation partait consommée, avec l'e-mail « compte créé », et la fiche invitée restait sans
	 * compte.
	 */
	public function testLinkedAccountRefusesInvite(): void {

		[$eStructure, $eUser] = $this->getDecor();

		if($eUser->empty()) {
			return;
		}

		$eCustomerLinked = $this->createCustomer($eStructure, 'Lié', 'customer-invite-linked@example.org');

		// Sans CustomerLib : le rattachement à un compte ne se fait que par l'inscription du client, que le test n'a pas à rejouer
		Customer::model()->update($eCustomerLinked, ['user' => $eUser]);

		$eCustomer = $this->createCustomer($eStructure, 'Invité', $eUser['email']);
		$eInvite = $this->createInvite($eStructure, $eCustomer);

		// validateJoin() juge le compte en ligne, celui qui ouvre l'invitation
		$eUserOnlineInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUser);

		try {

			$fw = new \FailWatch();

			\structure\InviteLib::validateJoin($eInvite);

			$this->assertTrue($fw->has('Invite::customerLinked'), 'l\'invitation se laisse accepter par un compte rattaché à une autre fiche');

			// La page de l'invitation ne propose pas d'accepter, et ne parle pas des fiches au client
			\structure\InviteLib::prepareCustomer($eInvite, $eUser);

			$page = new \structure\InviteUi()->check($eInvite);

			$this->assertFalse(str_contains($page, 'invite:doJoin'), 'la page de l\'invitation propose d\'accepter à un compte rattaché à une autre fiche');
			$this->assertFalse(str_contains($page, 'fiche'), 'la page de l\'invitation parle des fiches au client');

			// L'accueil, où l'invitation attend, ne la propose pas non plus
			$cInvite = \structure\InviteLib::getValidByUser($eUser);

			$this->assertTrue(in_array($eInvite['id'], $cInvite->getIds()), 'l\'invitation ne reste pas en attente');
			$this->assertFalse(in_array($eInvite['id'], \structure\InviteLib::filterCustomerLinked($cInvite, $eUser)->getIds()), 'l\'accueil propose une invitation que le compte ne peut pas accepter');

		} finally {
			\user\ConnectionLib::setOnline($eUserOnlineInitial);
		}

	}

	/**
	 * La structure lit sur la fiche invitée celle qui porte déjà le compte, et ne la lit plus quand l'invitation
	 * peut aboutir : sans fiche rattachée, ou à une adresse sans compte.
	 */
	public function testStructureSeesTheLinkedCustomer(): void {

		[$eStructure, $eUser] = $this->getDecor();

		if($eUser->empty()) {
			return;
		}

		$eCustomer = $this->createCustomer($eStructure, 'Invité', $eUser['email']);
		$eInvite = $this->createInvite($eStructure, $eCustomer);
		$eCustomer = CustomerLib::getById($eCustomer['id']);

		$this->assertTrue(CustomerInviteLib::getCustomerLinked($eCustomer, $eInvite)->empty(), 'une fiche est annoncée alors que le compte n\'en a aucune');

		$eCustomerLinked = $this->createCustomer($eStructure, 'Lié', 'customer-invite-linked@example.org');

		// Sans CustomerLib : le rattachement à un compte ne se fait que par l'inscription du client, que le test n'a pas à rejouer
		Customer::model()->update($eCustomerLinked, ['user' => $eUser]);

		$this->assertTrue(CustomerInviteLib::getCustomerLinked($eCustomer, $eInvite)->is($eCustomerLinked), 'la fiche qui porte déjà le compte n\'est pas annoncée');

		$eInvite['email'] = 'customer-invite-unknown@example.org';

		$this->assertTrue(CustomerInviteLib::getCustomerLinked($eCustomer, $eInvite)->empty(), 'une fiche est annoncée pour une adresse sans compte');

	}

	/**
	 * La fiche invitée ouvre la fusion dans le sens qui peut aboutir : elle rejoint la fiche du compte, sauf si elle a
	 * porté une cagnotte, que la fusion refuse d'absorber (`merge.wallet`).
	 */
	public function testStructureMergesInThePossibleDirection(): void {

		[$eStructure, $eUser] = $this->getDecor();
		$eUserAdmin = \user\UserLib::getByEmail('decor.f1.admin@example.org');

		$this->assertDecorPresent($eUserAdmin->notEmpty(), 'le compte decor.f1.admin@example.org du décor');

		if($eUser->empty() or $eUserAdmin->empty()) {
			return;
		}

		$eCustomer = $this->createCustomer($eStructure, 'Invité', $eUser['email']);
		$eInvite = $this->createInvite($eStructure, $eCustomer);
		$eCustomerLinked = $this->createCustomer($eStructure, 'Lié', 'customer-invite-linked@example.org');

		// Sans CustomerLib : le rattachement à un compte ne se fait que par l'inscription du client, que le test n'a pas à rejouer
		Customer::model()->update($eCustomerLinked, ['user' => $eUser]);

		$eUserOnlineInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUserAdmin);

		try {

			foreach([FALSE, TRUE] as $usedWallet) {

				// Sans CustomerLib : la cagnotte servie se pose par un règlement, que le test n'a pas à rejouer
				Customer::model()->update($eCustomer, ['usedWallet' => $usedWallet]);

				// La fiche telle que sa page la prépare
				$e = CustomerLib::getById($eCustomer['id']);
				$e['invite'] = CustomerInviteLib::getByCustomer($e);
				$e['eCustomerLinked'] = CustomerInviteLib::getCustomerLinked($e, $e['invite']);
				$e['passWalletHeld'] = FALSE;
				$e['contact'] = \mail\ContactLib::getByCustomer($e, autoCreate: TRUE);

				[$eCustomerMerged, $eCustomerKept] = $usedWallet ? [$eCustomerLinked, $eCustomer] : [$eCustomer, $eCustomerLinked];

				$this->assertTrue(
					str_contains(new CustomerUi()->getOne($e, new \Collection()), 'customer:merge?id='.$eCustomerMerged['id'].'&kept='.$eCustomerKept['id'].'"'),
					($usedWallet ? 'avec' : 'sans').' cagnotte : la fusion ne s\'ouvre pas dans le sens qui aboutit'
				);

			}

			// Une AMAP rattache par ses propres gestes : la fiche ne propose pas de fusion
			$e['structure'] = clone $e['structure'];
			$e['structure']['type'] = \structure\Structure::AMAP;

			$this->assertTrue(CustomerInviteLib::getCustomerLinked($e, $eInvite)->empty(), 'une AMAP se voit annoncer la fiche qui porte le compte');

		} finally {
			\user\ConnectionLib::setOnline($eUserOnlineInitial);
		}

	}

	/**
	 * La fiche garde une invitation expirée, avec de quoi l'annuler, et n'écrit l'adresse de l'invitation ou du compte
	 * que si elle n'est pas la sienne, à la casse près.
	 */
	public function testRecordReadsTheInviteAndTheAccount(): void {

		[$eStructure, $eUser] = $this->getDecor();
		$eUserAdmin = \user\UserLib::getByEmail('decor.f1.admin@example.org');

		$this->assertDecorPresent($eUserAdmin->notEmpty(), 'le compte decor.f1.admin@example.org du décor');

		if($eUser->empty() or $eUserAdmin->empty()) {
			return;
		}

		$eCustomer = $this->createCustomer($eStructure, 'Invité', 'Customer.Invite.Record@Example.org');
		$eInvite = $this->createInvite($eStructure, $eCustomer);

		$this->assertEquals('customer.invite.record@example.org', $eInvite['email'], 'témoin : l\'invitation est en minuscules');

		$eUserOnlineInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUserAdmin);

		try {

			$record = $this->getRecordAccount($eCustomer);

			$this->assertTrue(str_contains($record, 'badge-info'), 'témoin : l\'invitation en cours');
			$this->assertFalse(str_contains($record, 'customer.invite.record@'), 'l\'adresse de la fiche n\'est pas répétée pour une majuscule');

			$eInvite['expiresAt'] = date('Y-m-d', \Clock::shift('- 1 day'));
			\structure\InviteLib::update($eInvite, ['expiresAt']);

			$record = $this->getRecordAccount($eCustomer);

			$this->assertTrue(str_contains($record, 'badge-neutral'), 'l\'invitation expirée reste sur la fiche');
			$this->assertTrue(str_contains($record, 'data-ajax="/structure/invite:doDelete" post-id="'.$eInvite['id'].'"'), 'avec de quoi l\'annuler');

			\structure\InviteLib::delete($eInvite);

			// Sans CustomerLib : le rattachement à un compte ne se fait que par l'inscription du client, que le test n'a pas à rejouer
			Customer::model()->update($eCustomer, ['user' => $eUser, 'email' => mb_strtoupper($eUser['email'])]);
			$this->assertFalse(str_contains($this->getRecordAccount($eCustomer), encode($eUser['email'])), 'l\'adresse du compte n\'est pas répétée pour une majuscule');

			Customer::model()->update($eCustomer, ['email' => 'customer-invite-autre@example.org']);
			$this->assertTrue(str_contains($this->getRecordAccount($eCustomer), encode($eUser['email'])), 'témoin : une autre adresse s\'écrit');

		} finally {
			\user\ConnectionLib::setOnline($eUserOnlineInitial);
		}

	}

	private function getRecordAccount(Customer $eCustomer): string {

		$e = CustomerLib::getById($eCustomer['id']);
		$e['invite'] = CustomerInviteLib::getByCustomer($e);
		$e['eCustomerLinked'] = CustomerInviteLib::getCustomerLinked($e, $e['invite']);

		return new \ReflectionMethod(CustomerUi::class, 'getRecordAccount')->invoke(new CustomerUi(), $e);

	}

	/**
	 * L'accueil garde l'invitation d'un compte sans autre fiche dans la structure.
	 */
	public function testHomeKeepsAcceptableInvite(): void {

		[$eStructure, $eUser] = $this->getDecor();

		if($eUser->empty()) {
			return;
		}

		$eCustomer = $this->createCustomer($eStructure, 'Invité', $eUser['email']);
		$eInvite = $this->createInvite($eStructure, $eCustomer);

		$cInvite = \structure\InviteLib::filterCustomerLinked(\structure\InviteLib::getValidByUser($eUser), $eUser);

		$this->assertTrue(in_array($eInvite['id'], $cInvite->getIds()), 'l\'accueil perd une invitation que le compte peut accepter');

	}

	/**
	 * La fusion apporte à la fiche conservée l'invitation en attente de la fiche absorbée : elle s'efface quand la
	 * fiche conservée a déjà un compte, et reste quand elle n'en a pas.
	 */
	public function testMergeDeletesInviteOfLinkedCustomer(): void {

		[$eStructure, $eUser] = $this->getDecor();

		if($eUser->empty()) {
			return;
		}

		$eCustomerFree = $this->createCustomer($eStructure, 'Libre', 'customer-invite-free@example.org');
		$eCustomer = $this->createCustomer($eStructure, 'Invité', $eUser['email']);
		$eInvite = $this->createInvite($eStructure, $eCustomer);

		CustomerMergeLib::merge(CustomerLib::getById($eCustomerFree['id'], CustomerMergeLib::getSelection()), CustomerLib::getById($eCustomer['id'], CustomerMergeLib::getSelection()));

		$this->assertTrue(CustomerInviteLib::getCustomerByInvite($eInvite)->is($eCustomerFree), 'l\'invitation ne suit pas la fiche conservée sans compte');

		$eCustomerLinked = $this->createCustomer($eStructure, 'Lié', 'customer-invite-linked@example.org');

		// Sans CustomerLib : le rattachement à un compte ne se fait que par l'inscription du client, que le test n'a pas à rejouer
		Customer::model()->update($eCustomerLinked, ['user' => $eUser]);

		CustomerMergeLib::merge(CustomerLib::getById($eCustomerLinked['id'], CustomerMergeLib::getSelection()), CustomerLib::getById($eCustomerFree['id'], CustomerMergeLib::getSelection()));

		$this->assertFalse(\structure\Invite::model()->exists($eInvite), 'l\'invitation reste en attente sur une fiche qui a déjà un compte');

	}

	/**
	 * Le compte accepte l'invitation de sa fiche, qui garde l'adresse que la structure lui a donnée depuis l'envoi.
	 */
	public function testAcceptKeepsCustomerEmail(): void {

		[$eStructure, $eUser] = $this->getDecor();

		if($eUser->empty()) {
			return;
		}

		$eCustomer = $this->createCustomer($eStructure, 'Invité', $eUser['email']);
		$eInvite = $this->createInvite($eStructure, $eCustomer);

		// Sans CustomerLib : l'adresse changée après l'envoi, telle que la fiche la porterait
		Customer::model()->update($eCustomer, ['email' => 'customer-invite-changed@example.org']);

		$this->assertTrue(\structure\InviteLib::accept($eInvite, $eUser), 'l\'invitation de la fiche est refusée');

		$eCustomer = Customer::model()->select('user', 'email')->whereId($eCustomer)->get();

		$this->assertTrue($eCustomer['user']->is($eUser), 'la fiche ne reçoit pas le compte');
		$this->assertEquals('customer-invite-changed@example.org', $eCustomer['email'], 'l\'adresse de la fiche est remplacée par celle du compte');

	}

	/**
	 * L'e-mail d'acceptation annonce un compte créé à l'inscription, et des commandes retrouvées à un compte déjà
	 * inscrit.
	 */
	public function testAcceptMailSaysWhetherTheAccountIsNew(): void {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);
		$eInvite = new \structure\Invite(['structure' => $eStructure]);
		$eUser = new \user\User();

		[$title] = \structure\InviteUi::getAcceptCustomerMail($eInvite, $eUser, TRUE);
		$this->assertTrue(str_contains($title, 'a été créé'), 'l\'inscription n\'annonce pas le compte créé : '.$title);

		[$title] = \structure\InviteUi::getAcceptCustomerMail($eInvite, $eUser, FALSE);
		$this->assertFalse(str_contains($title, 'a été créé'), 'un compte déjà inscrit reçoit l\'annonce d\'un compte créé : '.$title);
		$this->assertTrue(str_contains($title, 'Vous retrouvez vos commandes'), 'un compte déjà inscrit ne lit pas ses commandes retrouvées : '.$title);

	}

	private function getDecor(): array {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);
		$eUser = \user\UserLib::getByEmail(self::USER);

		$this->assertDecorPresent($eUser->notEmpty(), 'le compte '.self::USER.' du décor');

		return [$eStructure, $eUser];

	}

	private function createCustomer(\structure\Structure $eStructure, string $lastName, string $email): Customer {

		$eCustomer = new Customer([
			'structure' => $eStructure,
			'type' => Customer::PRIVATE,
			'destination' => Customer::INDIVIDUAL,
			'firstName' => 'Décor',
			'lastName' => $lastName,
			'email' => $email,
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		// Sans build() : le test veut la fiche telle que la page la poserait, sans repasser par le formulaire
		CustomerLib::create($eCustomer);

		return $eCustomer;

	}

	private function createInvite(\structure\Structure $eStructure, Customer $eCustomer): \structure\Invite {

		$eInvite = new \structure\Invite([
			'structure' => $eStructure,
			'eCustomer' => $eCustomer,
			'type' => \structure\Invite::CUSTOMER,
			'email' => $eCustomer['email'],
			'sendMail' => FALSE
		]);

		\structure\InviteLib::create($eInvite);

		return \structure\Invite::model()
			->select(\structure\Invite::getSelection())
			->whereId($eInvite)
			->get();

	}

}
?>
