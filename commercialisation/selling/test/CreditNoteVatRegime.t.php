<?php
namespace selling;

/**
 * La structure change de réglage de TVA entre une facture et son avoir, ou entre une vente et sa facture. Ce qui est
 * éprouvé, dans les deux sens :
 * - la facture de l'avoir a le régime et le taux de la facture qu'il corrige, et non ceux du réglage du jour ;
 * - elle a la mention « TVA non applicable, art. 293 B du CGI » quand la facture corrigée l'avait, et quand la structure en
 *   franchise l'a cochée depuis (`InvoiceLib::isArticle293()`) ;
 * - une livraison dans l'Union, facturée après la sortie de la TVA, n'a pas la mention de la franchise, et son avoir non
 *   plus ;
 * - une vente en franchise facturée après l'entrée reste sans TVA, et sa mention suit le réglage du jour.
 *
 * Aucun historique ne date ici le réglage : la vente livrée avant ou après un changement daté, et la vente enregistrée avec
 * TVA dont les articles sont à 0 %, sont éprouvées dans `InvoiceArticle293`.
 *
 * Les documents eux-mêmes, UBL, CII et PDF, sont lus dans `accounting/invoicing/test/VatRegimeChanged.t.php`.
 *
 * Isolation : une transaction par méthode, annulée en tearDown(), et la configuration relue en base ensuite.
 *
 * Lancement : dev/test package=selling file=CreditNoteVatRegime
 */
class CreditNoteVatRegimeTest extends \catalog\CatalogFixtureTest {

	protected function getTransactionModel(): \ModuleModel {
		return new InvoiceModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		ConfigurationLib::forget($this->eStructure);
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** Sortie de la TVA : l'avoir rend la TVA facturée, sans la mention que la structure a cochée en sortant. */
	public function testACreditNoteAfterTheExitKeepsTheVat(): void {

		$this->setRegime(TRUE, FALSE);

		$eSale = $this->createSaleWithItem();
		$eInvoice = $this->createInvoice($eSale);

		$this->assertEquals([TRUE, 20.0, 1.04, FALSE], $this->getRegime($eInvoice), 'prémisse : la facture a de la TVA');

		$this->setRegime(FALSE, TRUE);

		$this->assertEquals([TRUE, -10.0, -0.52, FALSE], $this->getRegime($this->createInvoice($this->createCreditNote($eSale))), 'la facture de l\'avoir');

		$this->assertEquals([FALSE, 20.0, 0.0, TRUE], $this->getRegime($this->createInvoice($this->createSaleWithItem())), 'témoin : une vente d\'après la sortie est en franchise');

	}

	/** Entrée dans la TVA : l'avoir reste en franchise, avec la mention que la structure a décochée en entrant. */
	public function testACreditNoteAfterTheEntryKeepsTheExemption(): void {

		$this->setRegime(FALSE, TRUE);

		$eSale = $this->createSaleWithItem();
		$eInvoice = $this->createInvoice($eSale);

		$this->assertEquals([FALSE, 20.0, 0.0, TRUE], $this->getRegime($eInvoice), 'prémisse : la facture est en franchise');

		$this->setRegime(TRUE, FALSE);

		$this->assertEquals([FALSE, -10.0, 0.0, TRUE], $this->getRegime($this->createInvoice($this->createCreditNote($eSale))), 'la facture de l\'avoir');

		$this->assertEquals([TRUE, 20.0, 1.04, FALSE], $this->getRegime($this->createInvoice($this->createSaleWithItem())), 'témoin : une vente d\'après l\'entrée a de la TVA');

	}

	/** La facture en franchise n'a pas la mention, cochée depuis : l'avoir l'a, sans reprendre l'omission. */
	public function testACreditNoteTakesTheMentionCheckedSince(): void {

		foreach([TRUE, FALSE] as $isChecked) {

			$this->setRegime(FALSE, FALSE);

			$eSale = $this->createSaleWithItem();

			$this->assertEquals([FALSE, 20.0, 0.0, FALSE], $this->getRegime($this->createInvoice($eSale)), 'prémisse : la facture est sans la mention');

			$this->setRegime(FALSE, $isChecked);

			$this->assertEquals([FALSE, -10.0, 0.0, $isChecked], $this->getRegime($this->createInvoice($this->createCreditNote($eSale))), 'mention cochée le jour de l\'avoir : '.json_encode($isChecked));

		}

	}

	/** Sans facture à corriger, l'avoir lit le réglage du jour, comme toute facture. */
	public function testACreditNoteWithoutInvoiceReadsTheSetting(): void {

		$this->setRegime(FALSE, FALSE);

		$eSaleCredit = $this->createCreditNote($this->createSaleWithItem());

		$this->setRegime(FALSE, TRUE);

		$this->assertEquals([FALSE, -10.0, 0.0, TRUE], $this->getRegime($this->createInvoice($eSaleCredit)), 'la facture de l\'avoir');

	}

	/**
	 * Une vente en franchise, facturée après l'entrée dans la TVA, reste sans TVA. La mention suit le réglage du jour : une
	 * structure au remboursement forfaitaire, sans TVA elle aussi, ne relève pas de l'article 293 B et ne la coche pas.
	 */
	public function testASaleInvoicedAfterTheEntryHasNoVat(): void {

		foreach([TRUE, FALSE] as $isChecked) {

			$this->setRegime(FALSE, TRUE);
			$eSale = $this->createSaleWithItem();

			$this->setRegime(TRUE, $isChecked);

			$this->assertEquals([FALSE, 20.0, 0.0, $isChecked], $this->getRegime($this->createInvoice($eSale)), 'mention cochée le jour de la facture : '.json_encode($isChecked));

		}

	}

	/** Une livraison dans l'Union est d'un redevable : facturée après sa sortie de la TVA, elle n'est pas en franchise. */
	public function testADeliveryInTheUnionIsNotAnExemption(): void {

		$this->setRegime(TRUE, FALSE);

		$eCountry = \user\CountryLib::getByCode('DE');

		// Sans build(), qui demanderait un numéro de TVA vérifié auprès de l'administration du pays
		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRO,
			'destination' => Customer::COLLECTIVE,
			'name' => 'Client étranger du décor '.uniqid(),
			'email' => 'credit-note-vat-regime-'.uniqid().'@example.org',
			'invoiceCountry' => $eCountry,
			'deliveryCountry' => $eCountry,
			'vatApplication' => Customer::INTRACOM,
		]);

		CustomerLib::create($eCustomer);

		$eSale = $this->createSaleWithItem(CustomerLib::getById($eCustomer['id']), Sale::EXCLUDING);

		$this->assertEquals([FALSE, Sale::INTRACOM], [$eSale['hasVat'], $eSale['vatApplication']], 'prémisse : la vente est sans TVA, dans l\'Union');

		$this->setRegime(FALSE, TRUE);

		$this->assertEquals([FALSE, 20.0, 0.0, FALSE], $this->getRegime($this->createInvoice($eSale)), 'la facture');
		$this->assertEquals([FALSE, -10.0, 0.0, FALSE], $this->getRegime($this->createInvoice($this->createCreditNote($eSale))), 'son avoir');

	}

	/**
	 * Le réglage de la structure : redevable de la TVA ou non, et la mention de la franchise cochée ou non. Sans build() : il
	 * demanderait la date d'effet du changement, qu'aucun historique ne garde ici.
	 */
	private function setRegime(bool $hasVat, bool $invoiceVatArticle293): void {

		\structure\ConfigurationLib::updateProperty($this->eStructure, 'hasVat', $hasVat);

		\structure\ConfigurationHistory::model()
			->whereStructure($this->eStructure)
			->whereField('hasVat')
			->delete();

		ConfigurationLib::updateProperty($this->eStructure, 'invoiceVatArticle293', $invoiceVatArticle293);

	}

	/** Deux unités à 10 €. */
	private function createSaleWithItem(Customer $eCustomer = new Customer(), string $taxes = Sale::INCLUDING): Sale {

		$eSale = $this->createSale($eCustomer, ['taxes' => $taxes]);
		$this->createItem($eSale, number: 2.0, unitPrice: 10.0);

		return SaleLib::getById($eSale['id']);

	}

	/** L'avoir d'une unité, comme le panneau de l'avoir le poste. */
	private function createCreditNote(Sale $eSale): Sale {

		$eSale = SaleLib::getById($eSale['id']);
		$eSale['cItem'] = ItemLib::getBySaleForCreditNote($eSale);

		$eItem = $eSale['cItem']->first();

		$input = [
			'deliveredAt' => \Clock::date(),
			'preparationStatus' => Sale::DELIVERED,
		];

		foreach([
			'product' => '',
			'nature' => $eItem['nature'],
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => $eItem['name'],
			'packaging' => '',
			'locked' => Item::PRICE,
			'unit' => '',
			'unitPrice' => $eItem['unitPrice'],
			'unitPriceDiscount' => '',
			'number' => 1.0,
			'price' => '',
			'vatRate' => $eItem['vatRate'],
		] as $property => $value) {
			$input[$property][$eItem['id']] = $value;
		}

		$fw = new \FailWatch();

		$eSaleCredit = SaleLib::buildCreditNote($eSale, $input);
		SaleLib::creditNote($eSaleCredit);

		$this->assertTrue($fw->ok(), 'l\'avoir s\'écrit : '.json_encode($fw->get()));

		return SaleLib::getById($eSaleCredit['id']);

	}

	private function createInvoice(Sale $eSale): Invoice {

		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::FINAL);

		// Sans build(), qui demanderait une date d'après la dernière facture de la structure ; les ventes se lisent comme lui
		$eInvoice->merge([
			'customer' => $eSale['customer'],
			'status' => Invoice::CONFIRMED,
			'cSale' => SaleLib::getAcceptedForInvoice($eSale['customer'], [$eSale['id']]),
			'sales' => [$eSale['id']],
			'date' => \Clock::date(),
			'generation' => NULL,
		]);

		$fw = new \FailWatch();

		InvoiceLib::create($eInvoice);

		$this->assertTrue($fw->ok(), 'la facture se crée : '.json_encode($fw->get()));

		return InvoiceLib::getById($eInvoice['id']);

	}

	/**
	 * Ce que la facture dit de son régime.
	 *
	 * @return array{bool, float, float, bool} avec TVA ou non, montant TTC, TVA, mention de l'article 293 B
	 */
	private function getRegime(Invoice $eInvoice): array {
		return array_values($eInvoice->extracts(['hasVat', 'priceIncludingVat', 'vat', 'mentionArticle293']));
	}

}
?>
