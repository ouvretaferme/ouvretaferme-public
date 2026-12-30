<?php
namespace thirdParty;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';

/**
 * Les tiers au téléphone : le rang de la liste ouvre la fiche, le glissé mène aux écritures, et une adresse ou un client
 * lié se retire depuis le menu de son rang. Les gestes du bureau restent servis. S'y ajoutent les deux panneaux de la
 * fiche, qui ne rappellent que les valeurs renseignées et les deux comptes du tiers.
 *
 * Les éléments sont posés en mémoire, sur F5 et ses droits : rien n'est écrit en base. Le rendu à 360 px se juge dans Chrome.
 *
 * Lancement : dev/test package=thirdParty file=PhoneThirdParty
 */
class PhoneThirdPartyTest extends \Test {

	use \main\PhoneFixture;

	const ACCOUNTANT = 'decor.f5.admin@example.org';

	// Membre de F5 sans la comptabilité : il ne peut pas modifier un tiers
	const READER = 'decor.f4.admin@example.org';

	// La place des deux listes dans la fiche
	const ADDRESSES = 0;
	const CUSTOMERS = 1;

	const YEAR_BEFORE = 91;
	const YEAR = 92;

	const ADDRESS = '0225:812345678';
	const ADDRESS_BILLED = '0225:812345678_81234567800015';

	private \structure\Structure $eStructure;
	private \user\User $eUserInitial;

	public function init(): void {

		$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F5);

		\structure\StructureLib::connectDatabase($this->eStructure, migrate: FALSE);

		$this->eStructure['cFinancialYear'] = new \Collection([
			self::YEAR => new \financialYear\FinancialYear(['id' => self::YEAR, 'startDate' => '2025-07-01', 'endDate' => '2026-06-30']),
			self::YEAR_BEFORE => new \financialYear\FinancialYear(['id' => self::YEAR_BEFORE, 'startDate' => '2024-07-01', 'endDate' => '2025-06-30']),
		]);

	}

	public function setUp(): void {

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->connect(self::ACCOUNTANT);

	}

	public function tearDown(): void {
		\user\ConnectionLib::setOnline($this->eUserInitial);
	}

	public function testTheRowOpensItsThirdParty(): void {

		$html = $this->getList();
		$rows = $this->getRows($this->getPhoneDocument($html));

		$this->assertEquals(['11'], $this->getParameters($rows[0], 'a.util-link-cover', 'id'), 'le premier rang ouvre la fiche du premier tiers');
		$this->assertEquals(['12'], $this->getParameters($rows[1], 'a.util-link-cover', 'id'), 'le second, celle du second');

		$this->assertEquals(['11'], $this->getParameters($rows[0], '.util-list-swipe a', 'thirdParty'), 'le glissé mène aux écritures de ce tiers');
		$this->assertEquals([], $this->getParameters($rows[1], '.util-list-swipe a', 'thirdParty'), 'et un tiers sans écriture ne propose rien au glissé');

		$desk = $this->getRows($this->getServedDocument($html));

		$this->assertEquals(['11'], $this->getParameters($desk[0]->lastElementChild, 'a', 'thirdParty'), 'au bureau, « Tous » mène aux écritures de ce tiers');
		$this->assertEquals(['0'], $this->getParameters($desk[0]->lastElementChild, 'a', 'financialYearReset'), 'dans tous les exercices');
		$this->assertEquals([], $this->getValues($desk[1]->lastElementChild, 'a', 'href'), 'et un tiers sans écriture n\'y a pas de lien');

	}

	public function testTheCardKeepsWhatTheTableTells(): void {

		$rows = $this->getRows($this->getPhoneDocument($this->getList()));

		$this->assertEquals('Coopérative du Val', $this->getPhoneText($rows[0]->querySelector('.util-list-subject')), 'le nom est le sujet du rang');
		$this->assertEquals('#11 · COOPERATIVE AGRICOLE DU VAL', $this->getPhoneText($rows[0]->querySelector('.util-annotation')), 'puis le numéro et la raison sociale');
		$this->assertEquals('7', $this->getPhoneText($rows[0]->querySelector('.util-table-stack-action-text')), 'puis les écritures de tous les exercices');
		$this->assertEquals(['11'], $this->getParameters($rows[0]->querySelector('.util-table-stack-action-text'), 'a', 'thirdParty'), 'dont le nombre ouvre celles de ce tiers');
		$this->assertEquals(['0'], $this->getParameters($rows[0]->querySelector('.util-table-stack-action-text'), 'a', 'financialYearReset'), 'dans tous les exercices');
		$this->assertTrue($rows[0]->querySelector('.util-table-stack-action-text a.btn') !== NULL, 'et en bouton : un lien simple passe sous celui du rang, qui recevrait le toucher');

		$this->assertEquals('#12', $this->getPhoneText($rows[1]->querySelector('.util-annotation')), 'sans raison sociale, le numéro seul');
		$this->assertEquals('', $this->getPhoneText($rows[1]->querySelector('.util-table-stack-action-text')), 'et aucun zéro');

	}

	/**
	 * La carte range le nombre d'écritures puis le chevron, dans l'ordre du document. Le bureau finit par sa propre
	 * cellule, qui porte le retrait du bord (`tr > *:last-child`, reboot.css).
	 */
	public function testTheChevronEndsTheRow(): void {

		foreach([
			'avec exercices' => [$this->getList(), ['7', 'chevron'], 'Tous', '7'],
			'sans exercice' => [$this->getStartingList(), ['chevron'], 'Écritures comptables', ''],
			'sans comptabilité' => [$this->getStartingList(hasAccounting: FALSE), ['chevron'], 'Nom', 'Coopérative du Val'],
		] as $case => [$html, $end, $title, $value]) {

			$actions = [];

			foreach($this->getRows($this->getPhoneDocument($html))[0]->querySelectorAll('.util-table-stack-action') as $cell) {
				$actions[] = ($cell->querySelector('a.util-link-cover') === NULL) ? $this->getPhoneText($cell) : 'chevron';
			}

			$this->assertEquals($end, array_values(array_filter($actions, fn(string $action) => $action !== '')), $case.' : au téléphone, le chevron ferme le rang');

			$desk = $this->getServedDocument($html);

			foreach([[$desk->querySelector('thead > tr:last-child')->lastElementChild, $title], [$this->getRows($desk)[0]->lastElementChild, $value]] as [$cell, $text]) {
				$this->assertFalse($cell->classList->contains('util-table-stack-card-only'), $case.' : le bureau montre sa dernière cellule');
				$this->assertEquals($text, $this->getPhoneText($cell), $case.' : et c\'est la sienne');
			}

			$columns = $this->getDeskColumns($desk);

			$this->assertEquals(array_fill(0, count($columns), $columns[0]), $columns, $case.' : au bureau, chaque rangée occupe les colonnes de l\'en-tête');

		}

	}

	/** Une structure sans exercice n'a qu'une rangée d'en-tête : la carte garde ses intitulés dans les deux cas. */
	public function testTheHeadNamesTheRowAndSorts(): void {

		foreach([
			'avec exercices' => [$this->getList(), ['Nom / Numéro', 'Écritures']],
			'sans exercice' => [$this->getStartingList(), ['Nom / Numéro', 'Écritures']],
			'sans comptabilité' => [$this->getStartingList(hasAccounting: FALSE), ['Nom / Numéro']],
		] as $case => [$html, $head]) {

			$phone = $this->getPhoneDocument($html);

			$this->assertEquals($head, $this->getPhoneHead($phone), $case.' : au téléphone, le nom puis les écritures');
			$this->assertEquals(['name-', 'id'], $this->getParameters($phone->body, 'thead a', 'sort'), $case.' : le tri en cours s\'inverse, l\'autre se prend');

			$sorts = array_map(fn(?string $sort) => rtrim($sort ?? '', '-'), $this->getParameters($this->getServedDocument($html)->body, 'thead th:not(.util-table-stack-card-only) a', 'sort'));

			$this->assertEquals(['id', 'legalName', 'name'], $sorts, $case.' : au bureau, les trois tris');

		}

	}

	public function testTheTableKeepsItsQuickEditions(): void {

		foreach($this->getRows($this->getServedDocument($this->getList())) as $position => $row) {
			$this->assertEquals(['legalName', 'name'], $this->getValues($row, 'td:not(.util-table-stack-card-only) [post-property]', 'post-property'), 'le nom et la raison sociale du rang '.$position.' se modifient au bureau');
		}

	}

	public function testAnAddressIsRemovedFromTheMenuOfItsRow(): void {

		$html = $this->getPage($this->getThirdParty());

		$phone = $this->getRows($this->getPhoneDocument($html), self::ADDRESSES);
		$served = $this->getRows($this->getServedDocument($html), self::ADDRESSES);

		foreach([self::ADDRESS, self::ADDRESS_BILLED] as $position => $address) {

			$this->assertEquals([$address], $this->getValues($phone[$position], '.dropdown-list [data-ajax]', 'post-address'), $address.' : le menu du rang supprime cette adresse');
			$this->assertEquals([$address], $this->getValues($phone[$position], '[data-ajax]', 'post-address'), $address.' : et rien d\'autre ne la supprime au téléphone');
			$this->assertEquals([$address], $this->getValues($served[$position], '.util-table-stack-table-only [data-ajax]', 'post-address'), $address.' : le bureau garde son bouton');
			$this->assertTrue(($phone[$position]->querySelector('.dropdown-list [data-ajax]')?->getAttribute('data-confirm') ?? '') !== '', $address.' : la suppression se confirme');

		}

		$this->assertFalse(str_contains($this->getPhoneText($phone[0]), 'facture'), 'une adresse sans facture n\'en annonce aucune');
		$this->assertTrue(str_contains($this->getPhoneText($phone[1]->querySelector('.util-annotation')), '3 factures d\'achat · 1 facture de vente'), 'les factures de l\'autre se comptent sous elle');

		$links = [];

		foreach($phone[1]->querySelectorAll('.util-annotation a') as $link) {
			parse_str(parse_url($link->getAttribute('href'), PHP_URL_QUERY) ?? '', $query);
			$links[$this->getPhoneText($link)] = $query;
		}

		$this->assertEquals(['3 factures d\'achat' => ['sellerElectronicAddress' => self::ADDRESS_BILLED], '1 facture de vente' => ['buyerElectronicAddress' => self::ADDRESS_BILLED]], $links, 'et chaque nombre ouvre les siennes');

	}

	public function testACustomerIsDetachedFromTheMenuOfItsRow(): void {

		$html = $this->getPage($this->getThirdParty());

		$phone = $this->getRows($this->getPhoneDocument($html), self::CUSTOMERS);
		$served = $this->getRows($this->getServedDocument($html), self::CUSTOMERS);

		foreach(['31', '32'] as $position => $id) {

			$this->assertEquals([$id], $this->getValues($phone[$position], '.dropdown-list [data-ajax]', 'post-id'), $id.' : le menu du rang détache ce client');
			$this->assertEquals([$id], $this->getValues($phone[$position], '[data-ajax]', 'post-id'), $id.' : et rien d\'autre ne le détache au téléphone');
			$this->assertEquals(['/client/'.$id], $this->getValues($phone[$position], '.dropdown-list a[href]', 'href'), $id.' : le menu mène au client');
			$this->assertEquals([$id], $this->getValues($served[$position], '.util-table-stack-table-only [data-ajax]', 'post-id'), $id.' : le bureau garde son bouton');
			$this->assertEquals([''], $this->getValues($phone[$position], '.dropdown-list [data-ajax]', 'post-third-party'), $id.' : le client n\'a plus de tiers');
			$this->assertTrue(($phone[$position]->querySelector('.dropdown-list [data-ajax]')?->getAttribute('data-confirm') ?? '') !== '', $id.' : le détachement se confirme');

		}

		$this->assertEquals('C31', $this->getPhoneText($phone[0]->firstElementChild), 'le numéro du client se lit dans son rang');
		$this->assertEquals(['/client/31'], $this->getValues($phone[0]->firstElementChild, 'a', 'href'), 'et mène à lui');
		$this->assertEquals('Client 31', $this->getPhoneText($phone[0]->querySelector('.util-list-subject')), 'dont le nom est le sujet');
		$this->assertEquals(1, substr_count($this->getPhoneText($phone[0]), 'C31'), 'sans se répéter');

	}

	/**
	 * Les deux sections de la fiche : un champ rempli a sa rangée, un champ vide son nom dans « Non renseigné », et chacun
	 * se modifie là où il se lit. Qui n'a pas le droit lit les mêmes rangées sans rien pouvoir y modifier.
	 */
	public function testEachFieldIsEditedWhereItIsRead(): void {

		$items = function(ThirdParty $eThirdParty): array {

			$found = [];

			foreach($this->getServedDocument($this->getPage($eThirdParty))->querySelectorAll('[style*="rank-record"] .util-record-item') as $item) {

				$label = $this->getPhoneText($item->querySelector('.util-record-label'));
				$value = $item->querySelector('.util-record-value');

				// « Non renseigné » a une rangée dans chaque section.
				$found[$label][0] = $this->getPhoneText($value);
				$found[$label][1] = array_merge($found[$label][1] ?? [], $this->getValues($value, '[post-property]', 'post-property'));

			}

			return $found;

		};

		$known = $items($this->getThirdParty());

		$this->assertEquals(['Coopérative du Val', ['name']], $known['Nom'] ?? NULL, 'le nom');
		$this->assertEquals(['DécorPrénoms Alix', ['lastName', 'firstNames']], $known['Nom de famille'] ?? NULL, 'le nom de famille et les prénoms');
		$this->assertEquals(['40100000', ['supplierAccountNumber']], $known['Compte fournisseur'] ?? NULL, 'le compte fournisseur');
		$this->assertEquals(['41100000', ['customerAccountNumber']], $known['Compte client'] ?? NULL, 'le compte client');
		$this->assertEquals(['Non', ['hasSupplierVatOnPayment']], $known['TVA sur les encaissements'] ?? NULL, 'la TVA');

		$unknown = array_map(fn(array $item) => $item[1], $items($this->getThirdParty(known: FALSE)));

		$this->assertEquals(['Nom', 'Non renseigné', 'TVA sur les encaissements'], array_keys($unknown), 'un tiers dont on ne sait que le nom : les deux sections, sans rangée vide');
		$this->assertEquals(['type', 'siren', 'siret', 'legalName', 'profession', 'country', 'vatNumber', 'contactName', 'contactEmail', 'contactPhone', 'supplierAccountNumber', 'customerAccountNumber'], $unknown['Non renseigné'], 'et chaque champ vide se remplit d\'un clic');
		$this->assertEquals([2, 0], array_map(fn(string $selector) => $this->getServedDocument($this->getPage($this->getThirdParty(known: FALSE)))->querySelectorAll('[style*="rank-record"] .util-record-value > .util-empty'.$selector)->length, ['.color-text', ':not(.color-text)']), 'à l\'encre du texte, puisqu\'il se touche');

		$this->connect(self::READER);

		$read = $items($this->getThirdParty());

		$this->assertEquals('40100000', $read['Compte fournisseur'][0] ?? NULL, 'qui ne modifie pas lit le compte');
		$this->assertEquals([], array_merge(...array_column($read, 1)), 'et ne modifie rien');

	}

	/** Un tiers qui a des écritures sur le compte général y mène, et le compte dit qu'il est général. */
	public function testTheAccountOpensItsOperations(): void {

		$eStructure = clone $this->eStructure;
		$eStructure['eFinancialYear'] = $this->eStructure['cFinancialYear'][self::YEAR];

		$html = new ThirdPartyUi()->getView($eStructure, $this->getThirdParty(known: FALSE), [\journal\ThirdPartyBalanceLib::SUPPLIER => 'thirdParty-11']);

		$items = array_values(array_filter(
			iterator_to_array($this->getServedDocument($html)->querySelectorAll('[style*="rank-record"] .util-record-item')),
			fn(\Dom\Element $item) => $this->getPhoneText($item->querySelector('.util-record-label')) === 'Compte fournisseur'
		));

		$this->assertEquals(1, count($items), 'le compte fournisseur a sa rangée');
		$this->assertEquals('401Compte général des fournisseurs Voir le compte', $this->getPhoneText($items[0]->querySelector('.util-record-value')), 'le compte général, et son lien sous lui dans la valeur');
		$this->assertEquals(['thirdParty-11'], $this->getParameters($items[0], '.util-record-value a[href*="comptes-de-tiers"]', 'thirdParty'), '« Voir le compte » ouvre ce tiers');
		$this->assertEquals(['supplier'], $this->getParameters($items[0], '.util-record-value a[href*="comptes-de-tiers"]', 'side'), 'du côté des fournisseurs');

	}

	/** Au téléphone, les gestes d'un tiers viennent après sa fiche entière, comme sur les autres fiches. */
	public function testTheActionsFollowTheWholeRecord(): void {

		foreach(['fiche remplie' => TRUE, 'fiche à remplir' => FALSE] as $case => $known) {

			$page = $this->getServedDocument($this->getPage($this->getThirdParty(known: $known)));
			$sections = $page->querySelector('.util-layout-aside-merge-md-down > :first-child > [style]');

			$this->assertEquals(['Identité', 'Comptabilité'], array_map($this->getPhoneText(...), iterator_to_array($sections?->querySelectorAll('h3') ?? [])), $case.' : les deux sections sont dans le contenu');
			$this->assertEquals(0, $page->querySelectorAll('.util-split')->length, $case.' : l\'une sous l\'autre, une demi-largeur à côté des gestes couperait les valeurs');
			$this->assertEquals('order: var(--util-layout-aside-rank-record)', $sections?->getAttribute('style'), $case.' : au rang de la fiche, avant celui des gestes');
			$this->assertEquals(1, $page->querySelectorAll('.util-layout-aside-merge-md-down > .util-layout-aside-side > .util-record-actions.util-discs')->length, $case.' : les gestes sont à même la colonne de côté, qui leur donne leur rang');

		}

		$this->connect(self::READER);

		$this->assertEquals(1, $this->getServedDocument($this->getPage($this->getThirdParty()))->querySelectorAll('.util-layout-aside-optional > .util-layout-aside-side:empty')->length, 'sans le droit de modifier, la colonne des gestes est vide et ne garde pas sa place');

	}

	public function testAReaderRemovesNothing(): void {

		$this->connect(self::READER);

		$eThirdParty = $this->getThirdParty();

		$this->assertFalse($eThirdParty->canUpdate(), 'contrôle du décor : ce membre ne modifie pas un tiers');

		$document = $this->getServedDocument($this->getPage($eThirdParty));

		$addresses = $this->getRows($document, self::ADDRESSES);
		$customers = $this->getRows($document, self::CUSTOMERS);

		$this->assertEquals([2, 2], [count($addresses), count($customers)], 'il lit les deux adresses et les deux clients');
		$this->assertEquals([], $this->getValues($document->body, '[data-ajax]', 'data-ajax'), 'sans rien pouvoir retirer');
		$this->assertEquals([], $this->getValues($addresses[0], '.dropdown-list', 'class'), 'le rang d\'une adresse sans facture n\'ouvre pas de menu vide');
		$this->assertEquals(['/client/31'], $this->getValues($customers[0], '.util-table-stack-card-only a', 'href'), 'et le rang d\'un client mène à lui');

	}

	/**
	 * Le panneau ne demande rien : une valeur absente n'y a pas de ligne, une valeur renseignée y est, et se modifie. Les
	 * comptes fournisseur et client font exception : ils s'y lisent « Non renseigné » et s'y saisissent.
	 */
	public function testThePanelRecallsOnlyWhatIsKnown(): void {

		$recall = fn(ThirdParty $eThirdParty) => $this->getValues($this->getServedDocument(new ThirdPartyUi()->getPresentation($this->eStructure, $eThirdParty))->body, '[post-property]', 'post-property');

		$this->assertEquals(['name', 'hasSupplierVatOnPayment', 'supplierAccountNumber', 'customerAccountNumber'], $recall($this->getThirdParty(known: FALSE)), 'un tiers dont on ne sait que le nom');

		$panel = $this->getServedDocument(new ThirdPartyUi()->getPresentation($this->eStructure, $this->getThirdParty(known: FALSE)));

		foreach(['supplierAccountNumber' => 'Compte fournisseur', 'customerAccountNumber' => 'Compte client'] as $property => $label) {

			$item = $panel->querySelector('.util-record-item:has([post-property="'.$property.'"])');

			$this->assertEquals([$label, 'Non renseigné'], [$this->getPhoneText($item?->querySelector('.util-record-label')), $this->getPhoneText($item?->querySelector('.util-record-value'))], $property.' : le compte absent se dit sous son nom');

		}

		$this->assertEquals(
			['name', 'legalName', 'siren', 'siret', 'type', 'lastName', 'firstNames', 'country', 'vatNumber', 'hasSupplierVatOnPayment', 'supplierAccountNumber', 'customerAccountNumber', 'user', 'contactName', 'contactEmail', 'contactPhone'],
			$recall($this->getThirdParty()),
			'un tiers dont tout est renseigné'
		);

	}

	public function testTheAddressPanelAsksForWhatItsButtonNeeds(): void {

		$country = new \user\Country(['id' => 75, 'name' => 'France', 'code' => 'FR']);

		foreach([
			'le pays et le SIREN manquent' => [['country' => new \user\Country(), 'siren' => NULL], ['country', 'siren']],
			'le pays manque' => [['country' => new \user\Country(), 'siren' => '812345678'], ['country']],
			'le SIREN manque' => [['country' => $country, 'siren' => NULL], ['siren']],
			'rien ne manque' => [['country' => $country, 'siren' => '812345678'], []],
		] as $case => [$values, $asked]) {

			$eThirdParty = $this->getThirdParty(known: FALSE);
			$eThirdParty->merge($values);

			$panel = $this->getServedDocument(new ThirdPartyUi()->addAddress($this->eStructure, $eThirdParty)->body);
			$submit = $panel->querySelector('button[type="submit"]');

			$this->assertEquals($asked, $this->getValues($panel->body, 'form [post-property]', 'post-property'), $case.' : l\'encart demande ce qui manque, et rien d\'autre');
			$this->assertEquals($asked !== [], $submit?->hasAttribute('disabled'), $case.' : le bouton attend ces valeurs');
			$this->assertEquals('Ajouter l\'adresse', $this->getPhoneText($submit), $case.' : le bouton dit ce qu\'il fait');

		}

	}

	private function connect(string $email): void {
		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail($email)->get());
	}

	private function getPage(ThirdParty $eThirdParty): string {
		return new ThirdPartyUi()->getView($this->eStructure, $eThirdParty, []);
	}

	private function getList(): string {

		$eThirdPartyQuiet = $this->getThirdParty(known: FALSE);
		$eThirdPartyQuiet['id'] = 12;
		$eThirdPartyQuiet['operations'] = [self::YEAR => 0, self::YEAR_BEFORE => 0, 'all' => 0];

		return ThirdPartyUi::list($this->eStructure, new \Collection([$this->getThirdParty(), $eThirdPartyQuiet]), new \Search([], 'name'));

	}

	/** La liste d'une structure sans exercice, avec la comptabilité ou sans elle. */
	private function getStartingList(bool $hasAccounting = TRUE): string {

		$eStructure = clone $this->eStructure;
		$eStructure['cFinancialYear'] = new \Collection();

		$eThirdParty = $this->getThirdParty();
		$eThirdParty['operations'] = ['all' => 0];

		$eFeature = $eStructure->conf(\structure\Feature::class);
		$initial = $eFeature['hasAccounting'];
		$eFeature['hasAccounting'] = $hasAccounting;

		try {
			return ThirdPartyUi::list($eStructure, new \Collection([$eThirdParty]), new \Search([], 'name'));
		} finally {
			$eFeature['hasAccounting'] = $initial;
		}

	}

	private function getThirdParty(bool $known = TRUE): ThirdParty {

		$eThirdParty = new ThirdParty([
			'id' => 11,
			'name' => 'Coopérative du Val',
			'hasSupplierVatOnPayment' => FALSE,
			'electronicAddresses' => [self::ADDRESS, self::ADDRESS_BILLED],
			'cInvoicing' => [self::ADDRESS_BILLED => [\invoicing\Invoicing::IN => ['count' => 3], \invoicing\Invoicing::OUT => ['count' => 1]]],
			'operations' => [self::YEAR => 4, self::YEAR_BEFORE => 3, 'all' => 7],
			'country' => new \user\Country(),
			'user' => new \user\User(),
			'legalStreet1' => NULL,
			'legalStreet2' => NULL,
			'legalPostcode' => NULL,
			'legalCity' => NULL,
			'legalCityCode' => NULL,
			'profession' => NULL,
			'cAccount' => new \Collection(),
			'cCustomer' => new \Collection(array_map(fn(int $id) => new \selling\Customer([
				'id' => $id,
				'number' => 'C'.$id,
				'name' => 'Client '.$id,
				'type' => \selling\Customer::PRO,
				'destination' => NULL,
				'color' => NULL,
			]), [31, 32])),
		]);

		$values = [
			'legalName' => 'COOPERATIVE AGRICOLE DU VAL',
			'siren' => '812345678',
			'siret' => '81234567800015',
			'type' => ThirdParty::NATURAL,
			'lastName' => 'Décor',
			'firstNames' => 'Alix',
			'vatNumber' => 'FR32812345678',
			'supplierAccountNumber' => '40100000',
			'customerAccountNumber' => '41100000',
			'contactName' => 'Alix Décor',
			'contactEmail' => 'alix@example.org',
			'contactPhone' => '0400000000',
		];

		$eThirdParty->merge($known ? $values : array_fill_keys(array_keys($values), NULL));

		if($known) {
			$eThirdParty['country'] = new \user\Country(['id' => 75, 'name' => 'France', 'code' => 'FR']);
			$eThirdParty['user'] = new \user\User(['id' => 1, 'firstName' => 'Alix', 'lastName' => 'Décor']);
		}

		return $eThirdParty;

	}

	/** Les rangs d'une liste de la page, dans leur ordre. */
	private function getRows(\Dom\HTMLDocument $document, int $position = 0): array {
		return iterator_to_array($document->querySelectorAll('table')[$position]->querySelectorAll('tbody > tr'));
	}

	/** Le nombre de colonnes que chaque rangée occupe au bureau, l'en-tête d'abord : un intitulé sur deux rangées compte dans les deux. */
	private function getDeskColumns(\Dom\HTMLDocument $document): array {

		$rows = iterator_to_array($document->querySelector('table')->querySelectorAll('tr'));
		$columns = array_fill(0, count($rows), 0);

		foreach($rows as $position => $row) {
			foreach($row->querySelectorAll(':is(th, td):not(.util-table-stack-card-only, .util-list-swipe)') as $cell) {
				for($covered = 0; $covered < (int)($cell->getAttribute('rowspan') ?? 1); $covered++) {
					$columns[$position + $covered] += (int)($cell->getAttribute('colspan') ?? 1);
				}
			}
		}

		return $columns;

	}

	private function getValues(\Dom\Element $element, string $selector, string $attribute): array {

		$values = [];

		foreach($element->querySelectorAll($selector) as $node) {
			$values[] = $node->getAttribute($attribute);
		}

		return $values;

	}

	private function getParameters(\Dom\Element $element, string $selector, string $parameter): array {

		return array_map(function(string $href) use($parameter): ?string {
			parse_str(parse_url($href, PHP_URL_QUERY) ?? '', $query);
			return $query[$parameter] ?? NULL;
		}, $this->getValues($element, $selector, 'href'));

	}

}
?>
