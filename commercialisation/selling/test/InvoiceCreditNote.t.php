<?php
namespace selling;

/**
 * Le geste « Créer un avoir » de la fiche d'une facture (portage, avoir-par-vente, décidé le 27/11) : il mène à la
 * page d'avoir d'une vente, et chaque vente dit ce qui la ferme à un avoir (`SaleLib::fillItemsForInvoice()`).
 * Ce qui est éprouvé :
 * - les ventes d'une facture ouvertes à l'avoir n'ont aucune raison de refus ;
 * - une vente que ses avoirs couvrent déjà se dit couverte, les autres restent ouvertes, et un avoir rangé dans la
 *   facture se dit avoir ;
 * - une facture annulée, ou un membre qui n'a que le rôle comptabilité, ferment toutes les ventes ;
 * - une facture fermée par son envoi sur la plateforme agréée part encore par e-mail, un acompte fermé par sa facture
 *   finale non.
 *
 * Isolation : une transaction par méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=selling file=InvoiceCreditNote
 */
class InvoiceCreditNoteTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	private function createSaleWithItem(float $number, float $unitPrice): Sale {

		$eSale = $this->createSale();
		$this->createItem($eSale, number: $number, unitPrice: $unitPrice);

		return SaleLib::getById($eSale['id']);

	}

	/**
	 * Une facture de deux ventes, telle que la lit la fiche : son état et ses ventes.
	 *
	 * @return array{Invoice, Sale, Sale}
	 */
	private function createInvoice(string $status = Invoice::GENERATED): array {

		$eSaleFirst = $this->createSaleWithItem(2.0, 10.0);
		$eSaleSecond = $this->createSaleWithItem(1.0, 6.0);

		return [$this->getInvoice($status, $eSaleFirst, $eSaleSecond), $eSaleFirst, $eSaleSecond];

	}

	private function getInvoice(string $status, Sale ...$sales): Invoice {

		// En mémoire, sans build() : la fiche lit son état et ses ventes, que le test choisit ; la facture n'est pas écrite
		$eInvoice = new Invoice([
			'structure' => $this->eStructure,
			'profile' => Invoice::FINAL,
			'status' => $status,
			'passSubscription' => FALSE,
			'passDeposit' => FALSE,
			'cSale' => SaleLib::getByIds(array_map(fn(Sale $eSale) => $eSale['id'], $sales), index: 'id'),
		]);

		SaleLib::fillItemsForInvoice($eInvoice);

		return $eInvoice;

	}

	/** @return array<int, ?string> la raison de refus de chaque vente, par vente */
	private function getCreditNoteRefusals(Invoice $eInvoice): array {

		$refusals = [];

		foreach($eInvoice['cSale'] as $eSale) {
			$refusals[$eSale['id']] = $eSale['creditNoteRefusal'];
		}

		return $refusals;

	}

	/** Ce que le panneau poste pour un article coché, la quantité choisie à la place de celle vendue. */
	private function getInputItem(Item $eItem, float $number): array {

		return [
			'product' => [$eItem['id'] => ''],
			'nature' => [$eItem['id'] => $eItem['nature']],
			'organic' => [$eItem['id'] => \product\Product::NO],
			'qualities' => [$eItem['id'] => []],
			'name' => [$eItem['id'] => $eItem['name']],
			'packaging' => [$eItem['id'] => ''],
			'locked' => [$eItem['id'] => Item::PRICE],
			'unit' => [$eItem['id'] => ''],
			'unitPrice' => [$eItem['id'] => $eItem['unitPrice']],
			'unitPriceDiscount' => [$eItem['id'] => ''],
			'number' => [$eItem['id'] => $number],
			'price' => [$eItem['id'] => ''],
			'vatRate' => [$eItem['id'] => $eItem['vatRate']],
		];

	}

	private function getInput(array ...$inputs): array {

		$input = [
			'deliveredAt' => \Clock::date(),
			'preparationStatus' => Sale::DELIVERED,
		];

		foreach($inputs as $inputItem) {
			$input = array_replace_recursive($input, $inputItem);
		}

		return $input;

	}

	public function testEachSaleIsOffered(): void {

		[$eInvoice, $eSaleFirst, $eSaleSecond] = $this->createInvoice();

		$this->assertEquals([$eSaleFirst['id'] => NULL, $eSaleSecond['id'] => NULL], $this->getCreditNoteRefusals($eInvoice), 'les deux ventes de la facture prennent un avoir');

	}

	public function testCoveredSaleIsRefused(): void {

		[, $eSaleFirst, $eSaleSecond] = $this->createInvoice();

		// Un avoir rend le seul article de la seconde vente : il couvre tout son montant
		$eSaleSecond['cItem'] = ItemLib::getBySaleForCreditNote($eSaleSecond);

		$fw = new \FailWatch();

		$eSaleNew = SaleLib::buildCreditNote($eSaleSecond, $this->getInput($this->getInputItem($eSaleSecond['cItem']->first(), 1.0)));
		SaleLib::creditNote($eSaleNew);

		$this->assertTrue($fw->ok(), 'l\'avoir de toute la seconde vente s\'écrit : '.json_encode($fw->get()));

		// La facture range aussi cet avoir, que le geste ne propose pas comme une vente
		$eInvoice = $this->getInvoice(Invoice::GENERATED, $eSaleFirst, $eSaleSecond, $eSaleNew);

		$this->assertEquals([$eSaleFirst['id'] => NULL, $eSaleSecond['id'] => 'covered', $eSaleNew['id'] => 'creditNote'], $this->getCreditNoteRefusals($eInvoice), 'la seconde vente se dit couverte, la première reste ouverte, l\'avoir se dit avoir');

	}

	public function testCanceledInvoiceOffersNoCreditNote(): void {

		// En mémoire, sans build() : `acceptCreditNote()` ne lit que ces trois valeurs
		$this->assertTrue(new Invoice(['status' => Invoice::GENERATED, 'passSubscription' => FALSE, 'passDeposit' => FALSE])->acceptCreditNote(), 'une facture générée propose un avoir');
		$this->assertTrue(new Invoice(['status' => Invoice::CONFIRMED, 'passSubscription' => FALSE, 'passDeposit' => FALSE])->acceptCreditNote(), 'une facture confirmée aussi');
		$this->assertFalse(new Invoice(['status' => Invoice::DRAFT, 'passSubscription' => FALSE, 'passDeposit' => FALSE])->acceptCreditNote(), 'un proforma n\'en propose pas, il n\'a pas de valeur légale');
		$this->assertFalse(new Invoice(['status' => Invoice::CANCELED, 'passSubscription' => FALSE, 'passDeposit' => FALSE])->acceptCreditNote(), 'une facture annulée n\'en propose pas, l\'avoir se crée depuis chaque vente');

		[$eInvoice, $eSaleFirst, $eSaleSecond] = $this->createInvoice(Invoice::CANCELED);

		$this->assertEquals([$eSaleFirst['id'] => 'refused', $eSaleSecond['id'] => 'refused'], $this->getCreditNoteRefusals($eInvoice), 'et ferme toutes ses ventes');

	}

	public function testAccountingRoleAloneIsRefused(): void {

		[, $eSaleFirst, $eSaleSecond] = $this->createInvoice();

		$this->assertEquals([$eSaleFirst['id'] => NULL, $eSaleSecond['id'] => NULL], $this->getCreditNoteRefusals($this->getInvoice(Invoice::GENERATED, $eSaleFirst, $eSaleSecond)), 'l\'administrateur crée un avoir sur les deux ventes de cette facture');

		$eRole = new \structure\Role([
			'structure' => $this->eStructure,
			// Vingt caractères au plus (`structure.yml`), uniques dans la structure
			'name' => 'Compta '.substr(uniqid(), -8),
			'fqn' => NULL,
			'admin' => FALSE,
			'selling' => FALSE,
			'accounting' => \structure\Role::FULL,
		]);

		// Sans build() : il jugerait le nom et les droits que saisit le gérant ; le test pose le seul droit qu'il éprouve
		\structure\RoleLib::create($eRole);

		$eUser = $this->getUser();

		// Sans build() : un membre vient d'une invitation acceptée, dont le test n'éprouve rien
		\structure\MemberLib::create(new \structure\Member([
			'user' => $eUser,
			'structure' => $this->eStructure,
			'role' => $eRole,
			'status' => \structure\Member::IN,
		]));

		\user\ConnectionLib::setOnline(\user\UserLib::getById($eUser['id']));

		try {
			$eInvoice = $this->getInvoice(Invoice::GENERATED, $eSaleFirst, $eSaleSecond);
			$this->assertEquals([$eSaleFirst['id'] => 'refused', $eSaleSecond['id'] => 'refused'], $this->getCreditNoteRefusals($eInvoice), 'un membre qui n\'a que le rôle comptabilité ne crée d\'avoir sur aucune vente');
		} finally {
			$this->setAdminOnline();
		}

	}

	public function testSendEmailAfterPlatform(): void {

		// En mémoire, sans build() : `acceptSendEmail()` ne lit que ces valeurs, que l'envoi et la plateforme posent d'ordinaire
		$eInvoice = new Invoice([
			'status' => Invoice::GENERATED,
			'emailedAt' => NULL,
			'createdAt' => \Clock::now(),
			'generation' => Invoice::SUCCESS,
			'closed' => TRUE,
			'invoicing' => new \invoicing\Invoicing(['id' => 1]),
		]);

		$this->assertTrue($eInvoice->acceptSendEmail(), 'une facture fermée par son envoi sur la plateforme part encore par e-mail');

		$eInvoice['invoicing'] = new \invoicing\Invoicing();

		$this->assertFalse($eInvoice->acceptSendEmail(), 'un acompte fermé par sa facture finale ne part plus');

		$eInvoice['closed'] = FALSE;

		$this->assertTrue($eInvoice->acceptSendEmail(), 'une facture ouverte part');

		$eInvoice['emailedAt'] = \Clock::now();

		$this->assertFalse($eInvoice->acceptSendEmail(), 'une facture déjà envoyée ne repart pas');

	}

}
?>
