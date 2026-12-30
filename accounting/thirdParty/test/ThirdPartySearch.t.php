<?php
namespace thirdParty;

/**
 * `ThirdPartyLib::getAll()` : un numéro de compte trouve les tiers de ce compte, et la liste se borne aux clients ou
 * aux fournisseurs.
 *
 * Lancement : dev/test package=thirdParty file=ThirdPartySearch
 */
class ThirdPartySearchTest extends \account\AccountingTest {

	private string $token;

	public function setUp(): void {

		parent::setUp();

		$this->token = 'zzCherche '.uniqid();

	}

	public function tearDown(): void {

		parent::tearDown();

		\structure\FeatureLib::forget($this->eStructure);

	}

	public function testAccountFindsThirdPartiesOfItsOperations(): void {

		$customer = $this->createThirdParty('client');
		$supplier = $this->createThirdParty('fournisseur');
		$other = $this->createThirdParty('sans écriture');

		$this->createOperation($customer, '411', '41104000');
		$this->createOperation($supplier, '401', '40100000');

		$this->assertEquals([$customer['id']], $this->search(['name' => '411']), '411 trouve le client');
		$this->assertEquals([$customer['id']], $this->search(['name' => '41104']), 'un compte détaillé trouve le client');
		$this->assertEquals([], $this->search(['name' => '41199']), 'un autre compte de client ne trouve personne');
		$this->assertEquals([$supplier['id']], $this->search(['name' => '401']), '401 trouve le fournisseur');
		$this->assertEquals([$customer['id'], $supplier['id'], $other['id']], $this->search(['name' => $this->token]), 'le nom trouve toujours les trois');

	}

	public function testAccountFindsTheNumberOfTheThirdParty(): void {

		$customer = $this->createThirdParty('client', ['customerAccountNumber' => '411ZZCLI']);
		$supplier = $this->createThirdParty('fournisseur', ['supplierAccountNumber' => '401ZZFOU']);

		$this->assertEquals([$customer['id']], $this->search(['name' => '411zz']), 'le compte client de la fiche');
		$this->assertEquals([$supplier['id']], $this->search(['name' => '401zz']), 'le compte fournisseur de la fiche');

	}

	public function testRoleSplitsCustomersAndSuppliers(): void {

		$byRole = $this->createThirdParty('rôle client', ['roles' => ['customer' => 2]]);
		$byAccount = $this->createThirdParty('compte 411');
		$bySupplierRole = $this->createThirdParty('rôle fournisseur', ['roles' => ['supplier' => 1]]);
		$bySupplierNumber = $this->createThirdParty('numéro 401', ['supplierAccountNumber' => '401ZZFOU']);
		$both = $this->createThirdParty('les deux', ['roles' => ['customer' => 1, 'supplier' => 1]]);
		$this->createThirdParty('aucun');

		$this->createOperation($byAccount, '411', '41104000');

		$this->assertEquals([$byRole['id'], $byAccount['id'], $both['id']], $this->search(['name' => $this->token, 'role' => 'customer']), 'les clients');
		$this->assertEquals([$bySupplierRole['id'], $bySupplierNumber['id'], $both['id']], $this->search(['name' => $this->token, 'role' => 'supplier']), 'les fournisseurs');
		$this->assertEquals([$byAccount['id']], $this->search(['name' => '411', 'role' => 'customer']), 'le compte et le type se cumulent');

	}

	public function testWithoutAccountingTheOperationsAreNotRead(): void {

		$byRole = $this->createThirdParty('rôle client', ['roles' => ['customer' => 1]]);
		$byAccount = $this->createThirdParty('compte 411');
		$this->createOperation($byAccount, '411', '41104000');

		$this->assertEquals([$byRole['id'], $byAccount['id']], $this->search(['name' => $this->token, 'role' => 'customer']), 'avec la comptabilité');

		// Sans build() : la comptabilité ne se désactive par aucun formulaire, et la transaction rend le réglage
		\structure\Feature::model()
			->whereStructure($this->eStructure)
			->update(['hasAccounting' => FALSE]);
		\structure\FeatureLib::forget($this->eStructure);

		$this->assertEquals([$byRole['id']], $this->search(['name' => $this->token, 'role' => 'customer']), 'sans la comptabilité');

	}

	public function testTheAccountsThatMatchAreShown(): void {

		$customer = $this->createThirdParty('client', ['customerAccountNumber' => '411ZZCLI', 'supplierAccountNumber' => '401ZZFOU']);
		$many = $this->createThirdParty('plusieurs comptes');
		$named = $this->createThirdParty('GAEC 411');

		$this->createOperation($customer, '411', '41104000');
		$this->createOperation($customer, '411', '41104000');
		$this->createOperation($customer, '411', '411ZZCLI');
		$this->createOperation($customer, '401', '40100000');

		foreach(['41100005', '41100001', '41100002', '41100003', '41100004'] as $accountLabel) {
			$this->createOperation($many, '411', $accountLabel);
		}

		$cThirdParty = ThirdPartyLib::getAll(new \Search(['name' => '411'], 'name'));
		ThirdPartyLib::loadAccountsFound($cThirdParty, '411');

		$this->assertEquals(['411ZZCLI', '41104000'], $cThirdParty[$customer['id']]['accountsFound'], 'le compte de la fiche puis celui des écritures, sans doublon ni compte 401');
		$this->assertEquals(['41100001', '41100002', '41100003', '41100004', '41100005'], $cThirdParty[$many['id']]['accountsFound'], 'dans l\'ordre des comptes');
		$this->assertEquals([], $cThirdParty[$named['id']]['accountsFound'], 'un tiers trouvé par son nom n\'en a aucun');

		$this->assertTrue(str_contains(ThirdPartyUi::getAutocomplete($this->eStructure, $cThirdParty[$many['id']])['itemHtml'], '>41100001, 41100002, 41100003 et 2 autres<'), 'trois comptes, puis le nombre des autres');
		$this->assertEquals($named['name'], ThirdPartyUi::getAutocomplete($this->eStructure, $cThirdParty[$named['id']])['itemHtml'], 'le nom seul, sans ligne vide');

		$cThirdPartyByName = ThirdPartyLib::getAll(new \Search(['name' => $this->token], 'name'));
		ThirdPartyLib::loadAccountsFound($cThirdPartyByName, $this->token);

		$this->assertEquals($customer['name'], ThirdPartyUi::getAutocomplete($this->eStructure, $cThirdPartyByName[$customer['id']])['itemHtml'], 'une recherche par nom n\'affiche aucun compte');

	}

	/** Entrée prend la première proposition. */
	public function testTheTypedTextComesBeforeTheTypes(): void {

		$suggestions = new ThirdPartyUi()->getOmniboxSuggestions($this->eStructure, 'four', FALSE, '', NULL, 'name', new \Collection());

		$this->assertEquals(['name:four', 'role:supplier'], array_column($suggestions, 'value'), 'le nom, puis le type');

	}

	public function testATypeKeepsTheSearchAndTheSort(): void {

		$suggestions = new ThirdPartyUi()->getOmniboxSuggestions($this->eStructure, '', FALSE, '411', 'supplier', 'id', new \Collection());

		$this->assertEquals(['role:customer'], array_column($suggestions, 'value'), 'seul l\'autre type est proposé');

		parse_str((string)parse_url($suggestions[0]['url'], PHP_URL_QUERY), $query);

		$this->assertEquals('customer', $query['role'], 'le type choisi');
		$this->assertEquals('411', $query['name'], 'la recherche en cours');
		$this->assertEquals('id', $query['sort'], 'le tri en cours');

	}

	public function testOnlyAnAccountIsReadAsOne(): void {

		foreach(['411', '401', '41104000', '401DUPONT', '411amap'] as $query) {
			$this->assertTrue(ThirdPartyLib::isAccountQuery($query), $query.' est un compte');
		}

		foreach(['', '41', '512', '410 rue', 'GAEC 411', '4x11'] as $query) {
			$this->assertFalse(ThirdPartyLib::isAccountQuery($query), $query.' est un nom');
		}

	}

	/** Les tiers du test que la recherche rend, par identifiant : la base de dev porte d'autres tiers au 411. */
	private function search(array $search): array {

		$ids = [];

		foreach(ThirdPartyLib::getAll(new \Search($search, 'id')) as $eThirdParty) {
			if(str_starts_with($eThirdParty['name'], $this->token)) {
				$ids[] = $eThirdParty['id'];
			}
		}

		return $ids;

	}

	private function createThirdParty(string $name, array $values = []): ThirdParty {

		// Écrit sans build() : les rôles s'apprennent des écritures, aucun formulaire ne les envoie
		$eThirdParty = new ThirdParty(['name' => $this->token.' '.$name] + $values);

		// Le rapprochement avec les justificatifs, que ce test ne lit pas, parcourt ceux de toute la structure
		ThirdPartyLib::create($eThirdParty, match: FALSE);

		return $eThirdParty;

	}

	private function createOperation(ThirdParty $eThirdParty, string $accountNumber, string $accountLabel): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		// Écrite sans build() : la saisie exigerait une écriture équilibrée, la recherche ne lit que le compte et le tiers
		$eOperation = new \journal\Operation([
			'accountNumber' => $accountNumber,
			'accountLabel' => $accountLabel,
			'thirdParty' => $eThirdParty,
			'date' => $eFinancialYear['startDate'],
			'occurredAt' => $eFinancialYear['startDate'],
			'description' => 'Écriture du tiers',
			'amount' => 100.0,
			'type' => \journal\Operation::DEBIT,
			'financialYear' => $eFinancialYear,
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
			'journalCode' => \journal\JournalCodeLib::askByCode(\journal\JournalSetting::JOURNAL_CODE_OD),
		]);

		\journal\Operation::model()->insert($eOperation);

	}

}
