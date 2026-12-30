<?php
namespace payment;

require_once __DIR__.'/../../../main/main/test/PhoneFixture.php';
require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les cagnottes au téléphone. Dans la liste, un rang ouvre la fiche sur l'onglet Cagnotte et garde les deux menus qui
 * débitent et créditent. Dans l'historique d'un client, il dit la date, le montant, l'opération et son moyen, laisse sa
 * ligne au commentaire, et nomme le solde et l'auteur qu'il replie. Le client lit un mot devant chaque mouvement. La
 * fiche offre « Désactiver la cagnotte » au gestionnaire, et pas au vendeur.
 *
 * Un cas ne lit que ce que le téléphone montre (`PhoneFixture`), sauf ce que le bureau garde. Le rendu à 360 px se juge
 * dans Chrome.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=payment file=PhoneWallet
 */
class PhoneWalletTest extends \catalog\CatalogFixtureTest {

	use \main\PhoneFixture;
	use \structure\PageReplayFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new WalletModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		\structure\MemberLib::clearCache();
		$this->setAdminOnline();

		// La transaction annulée n'efface pas la configuration gardée en mémoire
		\selling\ConfigurationLib::forgetAll();

	}

	/** Toucher la ligne ouvre l'onglet Cagnotte ; la ligne dit le nom, le numéro quand il y en a un, et le solde. */
	public function testRowOpensTheWalletTab(): void {

		[$eCustomerNumbered, $eCustomerPlain] = $this->getCustomers();

		$rows = $this->getListRows($this->getPhoneDocument($this->getList()));

		foreach([$eCustomerNumbered, $eCustomerPlain] as $eCustomer) {
			$this->assertEquals('/client/'.$eCustomer['id'].'?tab=wallet', $rows[$eCustomer['id']]->querySelector('a.util-link-cover')->getAttribute('href'));
		}

		$this->assertEquals([
			[$eCustomerNumbered['name'].'zzC27', $this->getMoney(-8.5)],
			[$eCustomerPlain['name'], $this->getMoney(120.0)],
		], array_map(fn(\selling\Customer $eCustomer) => [
			$this->getPhoneText($rows[$eCustomer['id']]->querySelector('.util-list-subject')),
			$this->getPhoneText($rows[$eCustomer['id']]->querySelector('.wallet-item-value')),
		], [$eCustomerNumbered, $eCustomerPlain]), 'le nom, le numéro et le solde, négatif compris');

	}

	/** Le moins et le plus gardent chacun son menu, dans cet ordre, et la roue du bureau n'est pas dans la ligne. */
	public function testRowKeepsBothMenus(): void {

		[$eCustomer] = $this->getCustomers();

		$menus = array_map(fn(\Dom\Element $button) => array_map(
			fn(\Dom\Element $link) => $link->getAttribute('href'),
			iterator_to_array($button->nextElementSibling->querySelectorAll('a'))
		), iterator_to_array($this->getListRows($this->getPhoneDocument($this->getList()))[$eCustomer['id']]->querySelectorAll('[data-dropdown]')));

		$create = '/payment/wallet:create?customer='.$eCustomer['id'].'&source=';

		$this->assertEquals([
			['/selling/sale:create?structure='.$this->eStructure['id'].'&customer='.$eCustomer['id'], $create.Wallet::OUT_PAYMENT, $create.Wallet::OUT_MANUAL],
			[$create.Wallet::IN_PAYMENT, $create.Wallet::IN_GIFT_VOUCHER, $create.Wallet::IN_MANUAL],
		], $menus, 'le débit, puis le crédit');

	}

	/** Le bureau garde ses intitulés, la pastille du numéro et la roue. */
	public function testDesktopKeepsItsColumns(): void {

		[$eCustomer] = $this->getCustomers();

		$document = $this->getDesktopDocument($this->getList());
		$row = $this->getListRows($document)[$eCustomer['id']];

		$this->assertEquals([s("Client"), s("Cagnotte"), s("Dernier crédit"), s("Dernier débit")], $this->getPhoneHead($document));
		$this->assertEquals(['zzC27', $eCustomer['name']], [
			$this->getPhoneText($row->querySelector('td:first-child')),
			$this->getPhoneText($row->querySelector('.util-list-subject a')),
		], 'le numéro dans sa colonne, puis le nom');
		$this->assertEquals([$eCustomer['id']], array_map(fn(\Dom\Element $link) => (int)$link->getAttribute('post-id'), iterator_to_array($row->querySelectorAll('td:last-child [data-ajax="/payment/wallet:doDisable"]'))), 'la roue désactive la cagnotte de sa ligne');

	}

	/** Un mouvement au téléphone : ce qui se lit d'emblée, puis ce que le toucher découvre, avec son nom. */
	public function testHistoryRowReads(): void {

		$rows = iterator_to_array($this->getPhoneDocument($this->getHistory())->querySelectorAll('tbody > tr'));

		$this->assertEquals([
			// La date, l'opération et son moyen, le commentaire, le montant
			[\util\DateUi::smart('2026-05-02 08:00:00'), 'Encaissement d\'un règlement· Espèces', 'Remis <b> au marché', '+'.$this->getMoney(50.0)],
			[\util\DateUi::smart('2026-05-01 08:00:00'), 'Autre opération débitrice', '', $this->getMoney(-8.5)],
		], array_map(function(\Dom\Element $row) {

			$operation = $row->querySelector('.util-table-stack-muted');
			$description = $this->getPhoneText($operation->querySelector('.util-line-sm-down'));

			return [
				$this->getPhoneText($row->querySelector('.util-list-subject')),
				trim(mb_substr($this->getPhoneText($operation), 0, -mb_strlen($description) ?: NULL)),
				$description,
				$this->getPhoneText($row->querySelector('.wallet-item-value')),
			];

		}, $rows));

		$this->assertEquals([
			[s("Solde après") => $this->getMoney(41.5), s("Par") => 'zzLéa zzMARTIN'],
			// Sans personne connectée, l'auteur manque et sa ligne ne se montre pas : la carte retire une cellule vide
			[s("Solde après") => $this->getMoney(-8.5), s("Par") => ''],
		], array_map(function(\Dom\Element $row) {

			$details = [];

			foreach($row->querySelectorAll('.util-table-row-detail') as $cell) {

				// Les initiales qui tiennent lieu de photo ne sont pas le nom
				$cell->querySelector('.media-vignette-default')?->remove();

				$details[$cell->getAttribute('data-label')] = $this->getPhoneText($cell);

			}

			return $details;

		}, $rows), 'ce que le toucher découvre');

		// Le chevron bascule le pli qui l'enveloppe (`DesignUi::getFoldHead()`), et le socle ne replie que ce rang-là
		$this->assertEquals([TRUE, TRUE], array_map(fn(\Dom\Element $row) => $row->querySelector('.util-table-stack-action > button')?->closest('.util-fold.util-table-row-open.util-table-row-fold') === $row, $rows), 'le chevron de chaque mouvement déplie son rang');

	}

	/** Le bureau écrit le moyen et le commentaire à la suite, séparés, et n'a rien à déplier. */
	public function testDesktopHistoryKeepsItsAnnotation(): void {

		$document = $this->getDesktopDocument($this->getHistory());

		$this->assertEquals('Espèces | Remis <b> au marché', $this->getPhoneText($document->querySelector('tbody .util-annotation')));
		$this->assertEquals([s("Date"), s("Montant"), s("Solde"), s("Par")], $this->getPhoneHead($document));
		$this->assertEquals(0, $document->querySelectorAll('tbody button')->length, 'aucun chevron');

	}

	/** L'historique d'un adhérent d'AMAP, resserré, redit la date et l'auteur sous l'opération et ne replie rien. */
	public function testCompactRowFoldsNothing(): void {

		$uiWallet = new WalletUi();

		$html = $uiWallet->getHistoryTable($uiWallet->getHistoryRow(
			date: 'zzLe 2 mai', operation: 'zzVersement', details: ['Paniers'], amount: 5.0, withBalance: TRUE, balance: 12.5,
			withAuthor: TRUE, eElementAuthor: new \structure\Structure(['id' => 1, 'name' => 'zzJardin']), compact: TRUE
		), withBalance: TRUE, withAuthor: TRUE, compact: TRUE);

		$row = $this->getPhoneDocument($html)->querySelector('tbody > tr');

		$this->assertEquals('zzVersementPaniers | zzLe 2 mai, zzJardin', $this->getPhoneText($row->querySelector('td')));
		$this->assertEquals(0, $row->querySelectorAll('button, [data-label]')->length);

	}

	/** Ce que le client lit de chaque mouvement, dans l'ordre des dix sources, avec le commentaire du producteur dessous. */
	public function testCustomerReadsAWordForEachSource(): void {

		$expected = [
			Wallet::INITIAL => 'Solde initial',
			Wallet::IN_MANUAL => 'Cagnotte créditée',
			Wallet::IN_GIFT_VOUCHER => 'Cadeau',
			Wallet::IN_PAYMENT => 'Cagnotte créditéeEspèces',
			Wallet::IN_OVERPAID => 'Cagnotte créditée',
			Wallet::OUT_SALE => 'Commande n°53',
			Wallet::OUT_INVOICE => 'Facture n°zzFA12',
			Wallet::OUT_MANUAL => 'Cagnotte débitée',
			Wallet::OUT_PAYMENT => 'Annulation de créditEspèces',
			Wallet::OUT_OVERPAID => 'Cagnotte débitée',
		];

		$sources = Wallet::model()->getPropertyEnum('source');

		$this->assertEquals([], array_diff($sources, array_keys($expected)), 'chaque source du schéma a son mot ici');

		foreach([NULL, 'zzConsigne'] as $description) {

			$cWallet = new \Collection();

			foreach(array_keys($expected) as $id => $source) {
				$cWallet[$id] = $this->getWallet($id, $source, 5.0, 5.0, $description);
			}

			$rows = iterator_to_array($this->getServedDocument(new WalletUi()->getPublicHistory($cWallet, 0))->querySelectorAll('tbody > tr'));

			$this->assertEquals(
				array_map(fn(string $text, string $source) => $text.($description === NULL ? '' : (in_array($source, [Wallet::IN_PAYMENT, Wallet::OUT_PAYMENT], TRUE) ? ' | ' : '').$description), $expected, array_keys($expected)),
				array_map(fn(\Dom\Element $row) => $this->getPhoneText($row->querySelector('td:nth-child(2)')), $rows)
			);

		}

	}

	/**
	 * La liste n'a plus la roue au téléphone : « Désactiver la cagnotte » se fait sur la fiche, que le rang ouvre. Un
	 * gestionnaire, seul à ouvrir la liste, l'y trouve et le serveur l'accepte ; un vendeur sans la gestion ne l'a pas.
	 */
	public function testDisableStaysOnTheCustomerPage(): void {

		$eCustomer = $this->getCustomer();
		WalletLib::enable($eCustomer, 0.0);

		foreach([FALSE, TRUE] as $admin) {

			$eUser = $this->getMember($admin);

			\user\ConnectionLib::setOnline($eUser);

			$eCustomerRead = \selling\CustomerLib::getById($eCustomer['id']);
			$eCustomerRead['passWalletHeld'] = FALSE;

			$document = $this->getServedDocument(new \selling\CustomerUi()->getActions($eCustomerRead));

			$this->assertEquals(1, $document->querySelectorAll('a[href="/selling/sale:create?structure='.$this->eStructure['id'].'&customer='.$eCustomer['id'].'"]')->length, 'témoin : les gestes de la fiche, « Saisir une vente » pour les deux');

			$this->assertEquals($admin ? [$eCustomer['id']] : [], array_map(
				fn(\Dom\Element $link) => (int)$link->getAttribute('post-id'),
				iterator_to_array($document->querySelectorAll('[data-ajax="/payment/wallet:doDisable"]'))
			), $admin ? 'le gestionnaire' : 'le vendeur');

		}

		$thrown = $this->replayPage('payment/wallet:doDisable', NULL, 'POST', $eUser, ['id' => (string)$eCustomer['id']]);

		$this->assertEquals(\ReloadAction::class, get_class($thrown), $this->describeThrown($thrown));
		$this->assertFalse(\selling\CustomerLib::getById($eCustomer['id'])->acceptWallet(), 'la cagnotte est désactivée');

	}

	/** Un membre qui écrit les ventes, gestionnaire ou non, par le cache du processus et sans rôle en base. */
	private function getMember(bool $admin): \user\User {

		$eUser = $this->getUser();

		\structure\MemberLib::clearCache();
		new \ReflectionProperty(\structure\MemberLib::class, 'cMemberOnline')->setValue(NULL, [$eUser['id'] => new \Collection([
			$this->eStructure['id'] => new \structure\Member([
				'user' => $eUser,
				'structure' => $this->eStructure,
				'status' => \structure\Member::IN,
				// Venu aujourd'hui : la page jouée ne date pas sa visite sur un membre qui n'est pas en base
				'visitedAt' => \Clock::datetime(),
				'role' => new \structure\Role([
					'admin' => $admin,
					'accounting' => \structure\Role::DENIED,
					'accountingProof' => FALSE,
					'accountingAnalyze' => FALSE,
					'selling' => TRUE,
					'planning' => \structure\Role::FULL,
					'productionAnalyze' => FALSE,
					'productionObserve' => TRUE,
					'commercialisationAnalyze' => FALSE,
				]),
			])
		])]);

		return $eUser;

	}

	/** Deux clients à cagnotte : l'un numéroté et débiteur, l'autre sans numéro. */
	private function getCustomers(): array {

		return $this->once('phoneWalletCustomers', function() {

			$customers = [];

			foreach([[$this->getCustomer(), 'zzC27', -8.5], [$this->getCustomerOther(), NULL, 120.0]] as [$eCustomer, $number, $balance]) {

				\selling\Customer::model()->update($eCustomer, ['number' => $number]);
				WalletLib::enable($eCustomer, $balance);

				$customers[] = \selling\CustomerLib::getById($eCustomer['id']);

			}

			return $customers;

		});

	}

	/** La liste, sur les clients du décor seuls. */
	private function getList(): string {

		$ids = array_map(fn(\selling\Customer $eCustomer) => $eCustomer['id'], $this->getCustomers());

		$search = new \Search([], 'name');

		$cCustomer = WalletLib::getCustomersByStructure($this->eStructure, $search)->find(fn(\selling\Customer $eCustomer) => in_array($eCustomer['id'], $ids, TRUE));
		\pass\PassLib::fillWalletHeld($cCustomer);

		return new WalletUi()->getList($cCustomer, $search);

	}

	/** Les rangs de la liste, par le client que leur nom ouvre. */
	private function getListRows(\Dom\HTMLDocument $document): array {

		$rows = [];

		foreach($document->querySelectorAll('tbody > tr') as $row) {
			$rows[(int)preg_replace('/^\/client\/([0-9]+).*$/', '$1', $row->querySelector('.util-list-subject a')->getAttribute('href'))] = $row;
		}

		$this->assertEquals(2, count($rows), 'un rang par cagnotte');

		return $rows;

	}

	/** Deux mouvements écrits à la main : l'un avec son moyen, son commentaire et son auteur, l'autre sans rien. */
	private function getHistory(): string {

		[$eCustomer] = $this->getCustomers();

		return new WalletUi()->getHistory($eCustomer, new \Collection([
			$this->getWallet(2, Wallet::IN_PAYMENT, 50.0, 41.5, 'Remis <b> au marché', new \user\User(['id' => 1, 'firstName' => 'zzLéa', 'lastName' => 'zzMARTIN', 'vignette' => NULL])),
			$this->getWallet(1, Wallet::OUT_MANUAL, -8.5, -8.5, NULL),
		]), 0);

	}

	private function getWallet(int $id, string $source, float $amount, float $balance, ?string $description, \user\User $eUser = new \user\User()): Wallet {

		return new Wallet([
			'id' => $id,
			'structure' => $this->eStructure,
			'source' => $source,
			'amount' => $amount,
			'balance' => $balance,
			'payment' => in_array($source, [Wallet::IN_PAYMENT, Wallet::OUT_PAYMENT], TRUE) ? new Payment(['id' => 1, 'method' => MethodLib::getByFqn($this->eStructure, MethodLib::CASH), 'methodName' => 'Espèces', 'externalId' => NULL]) : new Payment(),
			'sale' => new \selling\Sale(['id' => 1, 'document' => 53]),
			'invoice' => new \selling\Invoice(['id' => 1, 'number' => 'zzFA12']),
			'accountNumber' => NULL,
			'description' => $description,
			'createdAt' => '2026-05-0'.max(1, $id).' 08:00:00',
			'createdBy' => $eUser
		]);

	}

	private function getMoney(float $amount): string {
		return $this->getPhoneText($this->getServedDocument('<p>'.\util\TextUi::money($amount).'</p>')->querySelector('p'));
	}

}
?>
