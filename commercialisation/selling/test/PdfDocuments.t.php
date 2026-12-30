<?php
namespace selling;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/../../../base/structure/test/StructureConnectionFixture.php';

/**
 * Ce que le client lit sur un devis, un bon de livraison, une facture et une étiquette. Le devis et le bon se génèrent
 * par `sale:doGenerateDocument`, puis chaque document se lit sur la page que Chrome imprime (`selling/pdf`), par son
 * adresse signée :
 * - l'identité de la structure, ses coordonnées cochées, son organisme certificateur, et le client ;
 * - les lignes, la TVA par taux et les totaux, écrits à la main ;
 * - les dates, les conditions et les textes de chaque document ;
 * - les étiquettes : colis entamé, planches de douze, ordre de découpe, vente d'une autre structure, structure sans
 *   données légales.
 *
 * Non joués : le fichier PDF lui-même, que Chrome fabrique par une autre connexion, et les avoirs (`CreditNoteBottom`,
 * `CreditNoteReference`).
 *
 * Décor : F1 et F2 du décor commun, un client et ses ventes le temps d'une méthode. Une transaction par méthode,
 * annulée en tearDown(), et l'heure figée ; le contenu vide de chaque document quitte le stockage en tearDown().
 *
 * Lancement : php framework/lime.php -e dev dev/test package=selling file=PdfDocuments
 */
class PdfDocumentsTest extends \dev\TransactionTest {

	use \structure\PageReplayFixture;
	use \structure\StructureConnectionFixture;

	const NOW = '2027-03-15 10:00:00';

	const USER = 'decor.f1.admin@example.org';
	const USER_WITHOUT_LEGAL = 'decor.f2.admin@example.org';

	private \structure\Structure $eStructure;
	private \structure\Structure $eStructureOther;
	private \user\User $eUser;

	/** Les clients de la méthode en cours, sous leur structure et leurs propriétés. */
	private array $customers = [];

	private array $hashes = [];

	protected function getTransactionModel(): \ModuleModel {
		return Sale::model();
	}

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);
		$this->customers = [];
		\main\PdfLib::setBlank(TRUE);

		$this->eUser = \user\UserLib::getByEmail(self::USER);
		$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);
		$this->eStructureOther = \structure\StructureLib::getById(\structure\FixtureLib::F2);

		if($this->assertDecorPresent(
			$this->eUser->notEmpty() and $this->eStructure->notEmpty() and $this->eStructureOther->notEmpty() and
			$this->eStructure['legalName'] === 'EARL des Quatre Saisons' and $this->eStructure->conf()['hasVat'] and $this->eStructureOther['legalName'] === NULL,
			'F1 et ses données légales, F2 sans les siennes, '.self::USER
		) === FALSE) {
			return;
		}

		$this->openStructure($this->eStructure);

		\structure\FixtureLib::lockRegimeRows($this->eStructure);

		$this->configure([
			'documentTarget' => Configuration::PRO,
			'documentContacts' => new \Set(0),
			'pdfNaturalOrder' => FALSE,
			'paymentMode' => NULL,
		]);

	}

	public function tearDown(): void {

		\main\PdfLib::setBlank(FALSE);

		// Le contenu d'un document s'écrit dans le stockage, que l'annulation de la transaction ne vide pas
		foreach($this->hashes as $hash) {
			\media\MediaSetting::$mediaDriver->delete(new \media\PdfContentUi()->getBasenameByHash($hash));
		}

		$this->hashes = [];

		parent::tearDown();

		foreach([$this->eStructure, $this->eStructureOther] as $eStructure) {
			ConfigurationLib::forget($eStructure);
			\structure\ConfigurationLib::forget($eStructure);
		}

	}

	public function testOrderFormNamesTheVendorAndTheCustomer(): void {

		$eSale = $this->createSale([['name' => 'Carottes']]);

		$document = $this->generate(Pdf::ORDER_FORM, $eSale);

		$this->assertEquals(['Devis'], $this->read($document, 'pdf-document-title'));
		$this->assertEquals(['EARL des Quatre Saisons'], $this->read($document, 'pdf-document-vendor-name'));
		$this->assertTrue(str_contains($this->read($document, 'pdf-document-vendor-stack')[0] ?? '', '1 rue du Décor, 63450 Saint-Amant-Tallende, France'), 'l\'adresse de la structure : '.json_encode($this->read($document, 'pdf-document-vendor-stack')));
		$this->assertTrue(str_contains($this->read($document, 'pdf-document-vendor-registrations')[0] ?? '', '00000003400017'), 'le SIRET de la structure');

		$this->assertEquals(['Épicerie du décor'], $this->read($document, 'pdf-document-customer-name'));
		$this->assertEquals(['5 rue de la Facture, 63000 Clermont-Ferrand, France'], $this->read($document, 'pdf-document-customer-address'), 'un devis porte l\'adresse de facturation');
		$this->assertEquals(['epicerie.decor@example.org'], $this->read($document, 'pdf-document-customer-email'));

	}

	/** 3 × 1,15 = 3,45 à 5,5 %, 2,5 × 4,30 = 10,75 à 20 % : 14,20 HT, 0,19 + 2,15 de TVA, 16,54 TTC. */
	public function testOrderFormLinesAndTotals(): void {

		$eSale = $this->createSale([
			['name' => 'Carottes', 'number' => 3, 'unitPrice' => 1.15, 'vatRate' => 5.5],
			['name' => 'Savons', 'number' => 2.5, 'unitPrice' => 4.30, 'vatRate' => 20.0],
		]);

		$document = $this->generate(Pdf::ORDER_FORM, $eSale);

		$this->assertEquals(['Carottes', 'Savons'], $this->read($document, 'pdf-document-product'));
		$this->assertEquals(['Quantité', '3', '2,5'], $this->read($document, 'pdf-document-number'));
		$this->assertEquals(['1,15 €', '4,30 €'], array_slice($this->read($document, 'pdf-document-unit-price'), 1));
		$this->assertEquals(['3,45 €', '10,75 €'], array_slice($this->read($document, 'pdf-document-price'), 1));
		$this->assertEquals(['Total HT', 'Total TVA', 'Total TTC'], $this->read($document, 'pdf-document-total-label'));
		$this->assertEquals(['14,20 €', '2,34 €', '16,54 €'], $this->read($document, 'pdf-document-total-value'));
		$this->assertEquals(['Taux TVATotal HTTVA5,5 %3,45 €0,19 €20 %10,75 €2,15 €'], $this->read($document, 'pdf-document-vat-rates'), 'la TVA par taux');

	}

	/** Le document est en français : son taux s'écrit à la virgule, comme ses montants et son tableau par taux. */
	public function testVatRateOfALineIsWrittenInFrench(): void {

		$document = $this->generate(Pdf::ORDER_FORM, $this->createSale([['name' => 'Carottes', 'vatRate' => 5.5]]));

		$this->assertEquals(['TVA', '5,5 %'], $this->read($document, 'pdf-document-vat'));

	}

	public function testOrderFormPrintsWhatWasTyped(): void {

		ConfigurationLib::updateProperty($this->eStructure, 'paymentMode', $this->getRich('Virement du décor'));

		$document = $this->generate(Pdf::ORDER_FORM, $this->createSale([['name' => 'Carottes']]), [
			'orderFormValidUntil' => '2027-04-10',
			'orderFormPaymentCondition' => '<p>Acompte à la commande</p>',
			'orderFormHeader' => '<p>Bonjour du décor</p>',
			'orderFormFooter' => '<p>Merci du décor</p>',
		]);

		$this->assertTrue(str_contains($this->read($document, 'pdf-document-details')[0] ?? '', 'Date d\'émission15/03/2027Date d\'échéance10/04/2027'), json_encode($this->read($document, 'pdf-document-details')));
		$this->assertEquals(['Bonjour du décor'], $this->read($document, 'pdf-document-custom-top'));
		$this->assertEquals(['Merci du décor'], $this->read($document, 'pdf-document-custom-bottom'));
		$this->assertEquals(['Conditions de paiementAcompte à la commande', 'Modes de règlementVirement du décor'], $this->read($document, 'pdf-document-payment'));

	}

	public function testContactsFollowTheSetting(): void {

		$eSale = $this->createSale([['name' => 'Carottes']]);

		$this->assertEquals([], $this->read($this->generate(Pdf::ORDER_FORM, $eSale), 'pdf-document-vendor-line'), 'rien de coché, rien d\'imprimé');

		ConfigurationLib::updateProperty($this->eStructure, 'documentContacts', new \Set(Configuration::EMAIL));

		$this->assertEquals(['decor.f1@example.org'], $this->read($this->generate(Pdf::ORDER_FORM, $eSale), 'pdf-document-vendor-line'), 'l\'e-mail coché s\'imprime');

	}

	public function testDeliveryNote(): void {

		$eSale = $this->createSale([
			['name' => 'Carottes', 'number' => 3, 'unitPrice' => 2.0],
			['name' => 'Transport du décor', 'nature' => Item::SERVICE, 'unitPrice' => 10.0],
		]);

		$document = $this->generate(Pdf::DELIVERY_NOTE, $eSale, ['deliveryNoteDate' => '2027-03-12']);

		$this->assertEquals(['Bon de livraison'], $this->read($document, 'pdf-document-title'));
		$this->assertTrue(str_contains($this->read($document, 'pdf-document-details')[0] ?? '', 'Date de livraison12/03/2027'), 'la date saisie, et non celle de la vente');
		$this->assertEquals(['Carottes'], $this->read($document, 'pdf-document-product'), 'un bon de livraison ne porte que les biens');
		$this->assertEquals(['8 quai de la Livraison, 69000 Lyon, France'], $this->read($document, 'pdf-document-customer-address'), 'l\'adresse de livraison du client');
		$this->assertEquals(['6,00 €'], $this->getTotalAmounts($document), 'le total des seuls biens listés, et non les 16 € de la vente');

		$this->assertEquals(16.0, SaleLib::getById($eSale['id'])['priceExcludingVat'], 'la vente garde son total');

	}

	/** La copie d'une vente et son avoir ont leur propre livraison : leur bon en propose la date, et non celle du bon de la vente. */
	public function testDeliveryNoteOfACopyIsDatedOfItsOwnDelivery(): void {

		$eSale = $this->createSale([['name' => 'Carottes', 'number' => 3, 'unitPrice' => 2.0]]);

		$this->generate(Pdf::DELIVERY_NOTE, $eSale, ['deliveryNoteDate' => '2027-03-12']);
		$this->assertEquals('2027-03-12', SaleLib::getById($eSale['id'])['deliveryNoteDate'], 'prémisse, la vente garde la date de son bon');

		foreach([
			'doDuplicate' => ItemLib::getBySaleForDuplicate($eSale),
			'doCreditNote' => ItemLib::getBySaleForCreditNote($eSale),
		] as $action => $cItem) {

			$eItem = $cItem->first();

			$input = ['id' => $eSale['id'], 'deliveredAt' => '2027-03-20', 'preparationStatus' => Sale::CONFIRMED, 'source' => 'sale-direct'];

			foreach([
				'product' => '', 'nature' => $eItem['nature'], 'organic' => \product\Product::NO, 'qualities' => [], 'name' => $eItem['name'],
				'packaging' => '', 'locked' => Item::PRICE, 'unit' => '', 'unitPrice' => $eItem['unitPrice'], 'unitPriceDiscount' => '',
				'number' => 1, 'price' => '', 'vatRate' => $eItem['vatRate'],
			] as $property => $value) {
				$input[$property][$eItem['id']] = $value;
			}

			$thrown = $this->replayPage('selling/sale', $action, 'POST', $this->eUser, $input);
			$this->assertTrue($thrown instanceof \RedirectAction, $action.' : '.$this->describeThrown($thrown));

			$eSaleNew = Sale::model()
				->select(Sale::getSelection())
				->whereDuplicateOf($eSale)
				->sort(['id' => SORT_DESC])
				->get();

			$this->assertEquals('2027-03-20', $eSaleNew['deliveredAt'], $action.' : la livraison choisie');
			$this->assertEquals(NULL, $eSaleNew['deliveryNoteDate'], $action.' : aucun bon n\'est encore daté');

			$thrown = $this->replayPage('selling/sale', 'generateDeliveryNote', 'GET', $this->eUser, ['id' => $eSaleNew['id']]);

			if($this->assertTrue($thrown instanceof \ViewAction, $action.' : '.$this->describeThrown($thrown))) {
				$this->assertEquals(
					'2027-03-20',
					new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown)->e['deliveryNoteDate'],
					$action.' : le bon propose la date de cette livraison'
				);
			}

		}

	}

	/** Le total du bon compte les lignes qu'il liste, remise comprise, et ses lignes « Remise » s'additionnent jusqu'à lui. */
	public function testDeliveryNoteTotalsItsOwnLines(): void {

		$goods = [
			['name' => 'Carottes', 'number' => 3, 'unitPrice' => 2.0],
			['name' => 'Panais', 'number' => 2, 'unitPrice' => 7.0],
		];

		$service = ['name' => 'Transport du décor', 'nature' => Item::SERVICE, 'unitPrice' => 10.0];

		foreach([
			// [lignes, remise, montants du total du bon : avant remise, chaque remise, total]
			'sans ligne écartée' => [$goods, [], ['20,00 €']],
			'sans ligne écartée, remisé' => [$goods, ['discountPercent' => 10], ['20,00 €', '-2,00 €', '18,00 €']],
			'une remise en pourcentage' => [[...$goods, $service], ['discountPercent' => 10], ['20,00 €', '-2,00 €', '18,00 €']],
			// 6 € sur les 30 € de la vente, soit 4 € sur les 20 € listés
			'une remise en euros' => [[...$goods, $service], ['discountValue' => 6.0], ['20,00 €', '-4,00 €', '16,00 €']],
			// 3 € puis 6 € sur les 30 € de la vente, soit 2 € puis 4 € sur les 20 € listés
			'les deux remises' => [[...$goods, $service], ['discountPercent' => 10, 'discountValue' => 6.0], ['20,00 €', '-2,00 €', '-4,00 €', '14,00 €']],
		] as $case => [$lines, $discount, $amounts]) {

			$eSale = $this->createSale($lines, sale: $discount);

			$this->assertEquals($amounts, $this->getTotalAmounts($this->generate(Pdf::DELIVERY_NOTE, $eSale)), $case);

		}

	}

	/** Une vente en TTC totalise ses lignes en TTC, et une structure sans TVA n'imprime qu'un total HT. */
	public function testDeliveryNoteTotalsFollowTheTaxes(): void {

		$lines = fn(float $vatRate) => [
			['name' => 'Carottes', 'number' => 3, 'unitPrice' => 2.0, 'vatRate' => $vatRate],
			['name' => 'Transport du décor', 'nature' => Item::SERVICE, 'unitPrice' => 10.0, 'vatRate' => $vatRate],
		];

		$document = $this->generate(Pdf::DELIVERY_NOTE, $this->createSale($lines(5.5), sale: ['taxes' => Sale::INCLUDING]));

		$this->assertEquals(['Total TTC'], $this->read($document, 'pdf-document-total-label'));
		$this->assertEquals(['6,00 €'], $this->getTotalAmounts($document), 'une vente en TTC');

		\structure\ConfigurationLib::updateProperty($this->eStructure, 'hasVat', FALSE);

		$document = $this->generate(Pdf::DELIVERY_NOTE, $this->createSale($lines(0.0)));

		$this->assertEquals(['Total HT'], $this->read($document, 'pdf-document-total-label'));
		$this->assertEquals(['6,00 €'], $this->getTotalAmounts($document), 'une structure sans TVA');

	}

	/** Les frais de livraison d'une vente ne figurent pas parmi les lignes du bon, et le devis les liste. */
	public function testDeliveryNoteLeavesTheShippingOut(): void {

		$eSale = $this->createSale([['name' => 'Carottes', 'number' => 3, 'unitPrice' => 2.0]]);

		$eSale['shipping'] = 5.0;
		SaleLib::update($eSale, ['shipping']);

		$eSale = SaleLib::getById($eSale['id']);
		$this->assertEquals(11.0, $eSale['priceExcludingVat'], 'précondition : les frais de livraison comptent dans la vente');

		$this->assertEquals(['6,00 €'], $this->getTotalAmounts($this->generate(Pdf::DELIVERY_NOTE, $eSale)));
		$this->assertTrue(in_array('11,00 €', $this->getTotalAmounts($this->generate(Pdf::ORDER_FORM, $eSale))), 'le devis totalise toute la vente');

	}

	/** L'adresse saisie sur la vente est celle où la commande part, quand elle n'est pas celle de la fiche du client. */
	public function testDeliveryNotePrintsTheAddressOfTheSale(): void {

		$eSale = $this->createSale([['name' => 'Carottes']]);

		$this->assertTrue($eSale->acceptUpdateDeliveryAddress(), 'précondition : l\'adresse de livraison se saisit sur cette vente');

		$eSale['deliveryStreet1'] = '22 chemin de la Vente';
		$eSale['deliveryPostcode'] = '42000';
		$eSale['deliveryCity'] = 'Saint-Étienne';
		$eSale['deliveryCountry'] = \user\CountryLib::getByCode('FR');

		Sale::model()
			->select(['deliveryStreet1', 'deliveryPostcode', 'deliveryCity', 'deliveryCountry'])
			->update($eSale);

		$document = $this->generate(Pdf::DELIVERY_NOTE, SaleLib::getById($eSale['id']));

		$this->assertEquals(['22 chemin de la Vente, 42000 Saint-Étienne, France'], $this->read($document, 'pdf-document-customer-address'));

	}

	public function testInvoice(): void {

		$this->configure([
			'invoiceCollection' => 'Indemnité du décor',
			'invoiceLateFees' => 'Pénalités du décor',
			'invoiceDiscount' => 'Escompte du décor',
			'paymentMode' => $this->getRich('Virement du décor'),
		]);

		\structure\ConfigurationLib::updateProperty($this->eStructure, 'vatNumber', 'FR32000000034');

		$eSale = $this->createSale([['name' => 'Carottes', 'number' => 3, 'unitPrice' => 1.15]]);
		$this->generate(Pdf::ORDER_FORM, $eSale);

		$eInvoice = $this->createInvoice([$eSale], ['dueDate' => '2027-04-14', 'paymentCondition' => '<p>Trente jours</p>', 'header' => '<p>Objet du décor</p>']);

		$document = $this->readInvoice($eInvoice);

		$this->assertTrue($eInvoice['number'] !== NULL, 'précondition : la facture est numérotée');
		$this->assertEquals(['Facture'], $this->read($document, 'pdf-document-title'));
		$this->assertEquals(['Numéro'.$eInvoice['number'].'Date de facturation15/03/2027Date d\'échéance14/04/2027'], $this->read($document, 'pdf-document-details'));
		$this->assertTrue(str_contains($this->read($document, 'pdf-document-vendor-registrations')[0] ?? '', 'FR32000000034'), 'le numéro de TVA de la structure');
		$this->assertEquals([
			'Adresse de facturation5 rue de la Facture 63000 Clermont-Ferrand France',
			'Adresse de livraison8 quai de la Livraison 69000 Lyon France',
		], $this->read($document, 'pdf-document-customer-address'), 'les deux adresses du client');
		$this->assertEquals(['Livraison du 14/03/2027 / Devis '.$eSale->getOrderForm($this->eStructure)], $this->read($document, 'pdf-document-callback'));
		$this->assertEquals(['Objet du décor'], $this->read($document, 'pdf-document-custom-top'));
		$this->assertEquals(['3,45 €', '0,19 €', '3,64 €'], $this->read($document, 'pdf-document-total-value'));
		$this->assertEquals(['Indemnité du décorPénalités du décorEscompte du décor'], $this->read($document, 'pdf-document-mentions'));
		$this->assertEquals(['Conditions de paiementTrente jours', 'Modes de règlementVirement du décor'], $this->read($document, 'pdf-document-payment'));

	}

	/**
	 * La date de la livraison est due sur une facture qui n'est pas du même jour (CGI, ann. II, art. 242 nonies A, I-10°).
	 * La facture de plusieurs ventes la porte toujours, et celle d'une vente qui a eu un devis aussi.
	 */
	public function testInvoiceOfASaleWithoutOrderFormTellsItsDelivery(): void {

		$document = $this->readInvoice($this->createInvoice([$this->createSale([['name' => 'Carottes']])]));

		$this->assertEquals(['Carottes'], $this->read($document, 'pdf-document-product'), 'témoin : la facture est rendue');
		$this->assertTrue(str_contains($this->clean($document->document->textContent), '14/03/2027'), 'la date de livraison');

	}

	/** La date de la prestation est due comme celle de la livraison, et une vente qui a des deux garde « Livraison ». */
	public function testInvoiceOfAServiceTellsItsDate(): void {

		$goods = ['name' => 'Carottes', 'number' => 2, 'unitPrice' => 3.0];
		$service = ['name' => 'Préparation du décor', 'nature' => Item::SERVICE, 'unitPrice' => 10.0];

		$callback = fn(array $lines) => $this->read($this->readInvoice($this->createInvoice([$this->createSale($lines)])), 'pdf-document-callback');

		$this->assertEquals(['Prestation du 14/03/2027'], $callback([$service]));
		$this->assertEquals(['Livraison du 14/03/2027'], $callback([$goods, $service]), 'un bien et une prestation');

		$eSale = $this->createSale([$service], deliveredAt: '2027-03-10');

		$eSale['discountPercent'] = 10;
		SaleLib::update($eSale, ['discountPercent']);

		$document = $this->readInvoice($this->createInvoice([SaleLib::getById($eSale['id']), $this->createSale([$goods])]));

		$this->assertEquals(['Livraison du 14/03/2027', 'Prestation du 10/03/2027'], $this->sort($this->read($document, 'pdf-document-product-header')), 'deux ventes');
		$this->assertEquals([
			'Remise - 10 %-1,00 €',
			'Total de la livraison6,00 €',
			'Total de la prestation avant remise10,00 €',
			'Total de la prestation9,00 €',
		], $this->sort($this->read($document, 'pdf-document-item-subtotal')), 'le total de chacune');

	}

	/** 3,45 à 5,5 % et 8,60 à 20 %, puis 4,00 à 5,5 % : 16,05 HT, 0,41 + 1,72 de TVA, 18,18 TTC. */
	public function testInvoiceOfTwoSales(): void {

		$eInvoice = $this->createInvoice([
			$this->createSale([
				['name' => 'Carottes', 'number' => 3, 'unitPrice' => 1.15, 'vatRate' => 5.5],
				['name' => 'Savons', 'number' => 2, 'unitPrice' => 4.30, 'vatRate' => 20.0],
			], deliveredAt: '2027-03-10'),
			$this->createSale([
				['name' => 'Navets', 'number' => 2, 'unitPrice' => 2.0, 'vatRate' => 5.5],
			]),
		]);

		$document = $this->readInvoice($eInvoice);

		$this->assertEquals(['Livraison du 10/03/2027', 'Livraison du 14/03/2027'], $this->sort($this->read($document, 'pdf-document-product-header')));

		$lines = array_map(fn(\DOMElement $row) => $this->clean($row->firstChild->textContent).' '.$this->clean($row->childNodes->item(4)->textContent), iterator_to_array($this->query($document, 'pdf-document-item-detail')));

		$this->assertEquals(['Carottes 3,45 €', 'Navets 4,00 €', 'Savons 8,60 €'], $this->sort($lines), 'chaque article, une fois');
		$this->assertEquals(['Total de la livraison12,05 €', 'Total de la livraison4,00 €'], $this->sort($this->read($document, 'pdf-document-item-subtotal')));
		$this->assertEquals(['16,05 €', '2,13 €', '18,18 €'], $this->read($document, 'pdf-document-total-value'));

	}

	/** Deux articles et une prestation entre eux : la facture dit les deux, quel que soit l'ordre de saisie. */
	public function testInvoiceNatureNamesGoodsAndServices(): void {

		$goods = ['name' => 'Carottes'];
		$service = ['name' => 'Transport du décor', 'nature' => Item::SERVICE];

		$nature = fn(array $lines) => $this->read($this->readInvoice($this->createInvoice([$this->createSale($lines)])), 'pdf-document-nature');

		$this->assertEquals(['Cette facture est constituée de livraison de biens et de prestations de services.'], $nature([$goods, $service]), 'témoin : un bien, une prestation');
		$this->assertEquals(['Cette facture est constituée de livraison de biens et de prestations de services.'], $nature([$goods, $service, $goods]), 'un bien, une prestation, un bien');

	}

	/** Le numéro de TVA se prépare avant l'affichage : chaque document qui nomme la structure l'imprime, exemples compris. */
	public function testEveryDocumentPrintsTheVatNumber(): void {

		\structure\ConfigurationLib::updateProperty($this->eStructure, 'vatNumber', 'FR32000000034');

		$eSale = $this->createSale([['name' => 'Carottes']]);
		$eSaleMarket = $this->createSale([['name' => 'Navets']], sale: ['profile' => Sale::MARKET, 'taxes' => Sale::INCLUDING]);

		foreach([
			'devis' => $this->generate(Pdf::ORDER_FORM, $eSale),
			'bon de livraison' => $this->generate(Pdf::DELIVERY_NOTE, $eSale),
			'facture' => $this->readInvoice($this->createInvoice([$eSale])),
			'récapitulatif d\'un marché' => $this->readRemote('getProof', 'id='.$eSaleMarket['id']),
		] as $label => $document) {
			$this->assertEquals(1, substr_count($document->document->textContent, 'FR32000000034'), $label);
		}

		$html = new ConfigurationUi()->updateDocuments(
			ConfigurationLib::readByStructure($this->eStructure),
			SaleLib::getExample($this->eStructure, Customer::PRO),
			\mail\CustomizeLib::getByStructure($this->eStructure),
			'all'
		);

		$this->assertEquals(3, substr_count($html, 'FR32000000034'), 'le devis, le bon et la facture d\'exemple de la configuration');

	}

	/** Chez F2, sortie de la TVA avant ses ventes : la mention suit le régime de leur livraison, que l'historique date. */
	public function testInvoiceWithoutVat(): void {

		$eStructure = $this->eStructureOther;

		\structure\FixtureLib::lockRegimeRows($eStructure);

		$document = $this->inStructure($eStructure, function() use($eStructure) {

			\structure\ConfigurationLib::updateProperty($eStructure, 'hasVat', FALSE);
			\structure\ConfigurationHistoryLib::createForPeriod($eStructure, 'hasVat', FALSE, '2027-01-01');
			ConfigurationLib::updateProperty($eStructure, 'invoiceVatArticle293', TRUE);

			return $this->readInvoice($this->createInvoice([
				$this->createSale([['name' => 'Carottes', 'number' => 3, 'unitPrice' => 1.15, 'vatRate' => 0.0]], eStructure: $eStructure),
				$this->createSale([['name' => 'Navets', 'number' => 2, 'unitPrice' => 2.0, 'vatRate' => 0.0]], eStructure: $eStructure),
			], eStructure: $eStructure));

		});

		$this->assertTrue(str_starts_with($this->read($document, 'pdf-document-mentions')[0] ?? '', 'TVA non applicable, art. 293 B du CGI.'), json_encode($this->read($document, 'pdf-document-mentions')));
		$this->assertEquals(['Total HT'], $this->read($document, 'pdf-document-total-label'), 'ni TVA ni TTC');
		$this->assertEquals(['7,45 €'], $this->read($document, 'pdf-document-total-value'));
		$this->assertEquals([], $this->read($document, 'pdf-document-vat'), 'aucune colonne de TVA');
		$this->assertEquals(2, $this->query($document, 'pdf-document-item-detail')->length, 'les articles restent imprimés');

	}

	/** Un nom qui porte un chevron ou une esperluette s'imprime tel qu'il est saisi. */
	public function testNamesArePrintedAsTyped(): void {

		$eSale = $this->createSale([['name' => 'Chou <b>rouge</b> & blanc']], ['commercialName' => 'Dupont <i>& Fils</i>']);

		$document = $this->generate(Pdf::ORDER_FORM, $eSale);

		$this->assertEquals(['Chou <b>rouge</b> & blanc'], $this->read($document, 'pdf-document-product'));
		$this->assertEquals(['Dupont <i>& Fils</i>'], $this->read($document, 'pdf-document-customer-name'));

	}

	public function testCertifierIsPrintedAsTyped(): void {

		$eSale = $this->createSale([['name' => 'Carottes', 'organic' => \product\Product::YES]]);

		\structure\ConfigurationLib::updateProperty($this->eStructure, 'organicCertifier', 'FR-BIO-01');

		$this->assertEquals(['Produits issus de l’agriculture biologique certifiés par FR-BIO-01'], $this->read($this->generate(Pdf::ORDER_FORM, $eSale), 'pdf-document-quality'), 'témoin');

		\structure\ConfigurationLib::updateProperty($this->eStructure, 'organicCertifier', 'FR <b>& Co</b>');

		$this->assertEquals(['Produits issus de l’agriculture biologique certifiés par FR <b>& Co</b>'], $this->read($this->generate(Pdf::ORDER_FORM, $eSale), 'pdf-document-quality'));

	}

	/** Sans organisme saisi, la phrase ne s'arrête pas sur « certifiés par ». */
	public function testCertifierMissing(): void {

		\structure\ConfigurationLib::updateProperty($this->eStructure, 'organicCertifier', NULL);

		$document = $this->generate(Pdf::ORDER_FORM, $this->createSale([['name' => 'Carottes', 'organic' => \product\Product::YES]]));

		$this->assertEquals(['Carottes'], $this->read($document, 'pdf-document-product'), 'témoin : le devis est rendu');

		foreach($this->read($document, 'pdf-document-quality') as $quality) {
			$this->assertFalse(str_ends_with($quality, 'certifiés par'), 'phrase sans fin : '.$quality);
		}

	}

	/** Deux colis et demi de 3 kg font trois étiquettes, la dernière sur ce qui reste. */
	public function testLabels(): void {

		$eSale = $this->createSale([
			['name' => 'Carottes', 'product' => $this->createProduct('Carottes'), 'packaging' => 3, 'number' => 2.5],
			['name' => 'Navets', 'product' => $this->createProduct('Navets'), 'number' => 4.25],
		]);

		$document = $this->readLabels($this->eStructure, [$eSale]);

		$this->assertEquals(array_fill(0, 4, 'Épicerie du décor'), $this->read($document, 'pdf-label-customer'));
		$this->assertEquals(12, $this->query($document, 'pdf-label-item')->length, 'la planche est complète');
		$this->assertEquals(['Carottes 3 kg', 'Carottes 3 kg', 'Carottes 1,5 kg', 'Navets 4,25 kg'], $this->getLabels($document));
		$this->assertEquals(array_fill(0, 12, 'EARL des Quatre Saisons1 rue du Décor 63450 Saint-Amant-Tallende France'), $this->read($document, 'pdf-label-address'), 'la structure sur chaque étiquette, vierge comprise');

	}

	/** Treize étiquettes tiennent sur deux planches ; en ordre de découpe, la deuxième est derrière la première. */
	public function testLabelsOverTwoPages(): void {

		$names = array_map(fn(int $position) => sprintf('Lot %02d', $position), range(1, 13));

		$eSale = $this->createSale(array_map(fn(string $name) => ['name' => $name, 'product' => $this->createProduct($name), 'number' => 1], $names));

		$expected = array_map(fn(string $name) => $name.' 1 kg', $names);

		$document = $this->readLabels($this->eStructure, [$eSale]);

		$this->assertEquals(2, $this->query($document, 'pdf-label-wrapper')->length, 'deux planches');
		$this->assertEquals(24, $this->query($document, 'pdf-label-item')->length, 'complètes');
		$this->assertEquals($expected, $this->getLabels($document), 'dans l\'ordre de lecture');

		ConfigurationLib::updateProperty($this->eStructure, 'pdfNaturalOrder', TRUE);

		$document = $this->readLabels($this->eStructure, [$eSale]);

		$this->assertEquals(24, $this->query($document, 'pdf-label-item')->length, 'deux planches complètes');
		$this->assertEquals($expected, $this->sort($this->getLabels($document)), 'chaque étiquette, une fois');

		$pages = array_map(fn(\DOMElement $page) => $this->clean($page->firstChild->textContent), iterator_to_array($this->query($document, 'pdf-label-wrapper')));

		$this->assertTrue(str_contains($pages[0], 'Lot 01') and str_contains($pages[1], 'Lot 02'), 'en découpant la pile, la deuxième suit la première : '.json_encode($pages));

	}

	public function testLabelsLeaveOutTheSaleOfAnotherStructure(): void {

		$eSale = $this->createSale([['name' => 'Carottes', 'product' => $this->createProduct('Carottes')]]);
		$eSaleOther = $this->createSaleOther();

		$this->assertEquals(['Carottes 1 kg'], $this->getLabels($this->readLabels($this->eStructure, [$eSale, $eSaleOther])));
		$this->assertEquals(['Panais d\'ailleurs 1 kg'], $this->getLabels($this->readLabels($this->eStructureOther, [$eSaleOther])), 'témoin : sa structure l\'imprime');

		$thrown = $this->replayPage('selling/sale', 'downloadLabels', 'POST', $this->eUser, ['id' => $this->eStructure['id'], 'checkSales' => 1, 'sales' => [$eSaleOther['id']]]);

		$this->assertTrue($thrown instanceof \RedirectAction, 'aucun fichier : '.$this->describeThrown($thrown));

		$thrown = $this->replayPage('selling/sale', 'downloadLabels', 'POST', $this->eUser, ['id' => $this->eStructure['id'], 'checkSales' => 1, 'sales' => [$eSale['id']]]);

		$this->assertTrue($thrown instanceof \PdfAction, 'témoin : sa propre vente se télécharge, '.$this->describeThrown($thrown));

	}

	/** F2 n'a saisi aucune donnée légale : ses étiquettes sortent quand même, son devis est refusé. */
	public function testStructureWithoutLegalInfo(): void {

		$eSale = $this->createSaleOther();

		$warnings = [];

		set_error_handler(function(int $code, string $message, string $file, int $line) use(&$warnings): bool {
			$warnings[] = $message.' ('.basename($file).':'.$line.')';
			return TRUE;
		});

		try {
			$labels = $this->getLabels($this->readLabels($this->eStructureOther, [$eSale]));
		} finally {
			restore_error_handler();
		}

		$this->assertEquals([], $warnings);
		$this->assertEquals(['Panais d\'ailleurs 1 kg'], $labels);

		$this->inStructure($this->eStructureOther, fn() => ConfigurationLib::updateProperty($this->eStructureOther, 'documentTarget', Configuration::ALL));

		$thrown = $this->replayPage('selling/sale', 'doGenerateDocument', 'POST', \user\UserLib::getByEmail(self::USER_WITHOUT_LEGAL), ['id' => $eSale['id'], 'type' => Pdf::ORDER_FORM, 'orderFormValidUntil' => '2027-04-10']);

		$this->assertTrue($thrown instanceof \FailAction and str_contains($this->describeThrown($thrown), '(structure\Structure::notLegal)'), $this->describeThrown($thrown));
		$this->assertEquals(0, Pdf::model()->whereSale($eSale)->count(), 'aucun devis écrit');

	}

	private function configure(array $properties): void {

		// Une seule écriture : les autres tests qui tournent au même moment verrouillent aussi la ligne de F1
		Configuration::model()
			->whereStructure($this->eStructure)
			->update($properties);

		ConfigurationLib::forget($this->eStructure);

	}

	/** Le document que la page génère, tel que Chrome le lit. */
	private function generate(string $type, Sale $eSale, array $input = []): \DOMXPath {

		$thrown = $this->replayPage('selling/sale', 'doGenerateDocument', 'POST', $this->eUser, $input + ['id' => $eSale['id'], 'type' => $type] + match($type) {
			Pdf::ORDER_FORM => ['orderFormValidUntil' => '2027-04-10', 'orderFormPaymentCondition' => '', 'orderFormHeader' => '', 'orderFormFooter' => ''],
			Pdf::DELIVERY_NOTE => ['deliveryNoteDate' => $eSale['deliveredAt'], 'deliveryNoteHeader' => '', 'deliveryNoteFooter' => ''],
		});

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception('document non généré : '.$this->describeThrown($thrown));
		}

		$ePdf = PdfLib::getOne($eSale, $type);

		PdfContent::model()
			->select('hash')
			->get($ePdf['content']);

		$this->hashes[] = $ePdf['content']['hash'];

		return $this->readRemote('getDocument', 'id='.$ePdf['id'].'&type='.$type);

	}

	private function readInvoice(Invoice $eInvoice): \DOMXPath {
		return $this->readRemote('getInvoice', 'id='.$eInvoice['id']);
	}

	private function readLabels(\structure\Structure $eStructure, array $sales): \DOMXPath {
		return $this->readRemote('getLabels', 'id='.$eStructure['id'].'&'.implode('&', array_map(fn(Sale $eSale) => 'sales[]='.$eSale['id'], $sales)));
	}

	/** La page distante par son adresse signée, comme `\main\PdfLib::build()` la donne à Chrome, puis sa vue rendue. */
	private function readRemote(string $name, string $query): \DOMXPath {

		$url = \Lime::signRemote('selling', '/selling/pdf:'.$name.'?'.$query);

		$get = [];
		parse_str(parse_url($url, PHP_URL_QUERY), $get);

		$thrown = $this->replayPage('selling/pdf', $name, 'GET', new \user\User(), $get, server: ['REQUEST_URI' => $url]);

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception('document non rendu : '.$this->describeThrown($thrown));
		}

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);
		$html = new \ReflectionMethod(\View::class, 'getOutput')->invoke($this->getView('selling/pdf', $name), $data, NULL);

		$document = new \DOMDocument();
		@$document->loadHTML('<?xml encoding="utf-8"?>'.preg_replace('#<script\b.*?</script>#s', '', $html));

		return new \DOMXPath($document);

	}

	private function query(\DOMXPath $document, string $class): \DOMNodeList {
		return $document->query('//*[contains(concat(" ", normalize-space(@class), " "), " '.$class.' ")]');
	}

	/** Le texte de chaque élément de la classe, dans l'ordre du document. */
	private function read(\DOMXPath $document, string $class): array {
		return array_map(fn(\DOMElement $element) => $this->clean($element->textContent), iterator_to_array($this->query($document, $class), FALSE));
	}

	/** Le produit et la quantité de chaque étiquette remplie. */
	private function getLabels(\DOMXPath $document): array {

		$labels = [];

		foreach($this->query($document, 'pdf-label-item') as $label) {

			$values = $document->query('.//div[@class="pdf-label-content"]/div[position() > 1]/div[@class="pdf-label-value"]', $label);
			$text = $this->clean($values->item(0)->textContent.' '.$values->item(1)->textContent);

			if($text !== '') {
				$labels[] = $text;
			}

		}

		return $labels;

	}

	/** Les montants du total d'un document, dans l'ordre où il les imprime. */
	private function getTotalAmounts(\DOMXPath $document): array {
		return $this->read($document, 'pdf-document-total-value');
	}

	private function clean(string $text): string {
		return trim(preg_replace('/[\s\x{00A0}\x{202F}\x{2060}]+/u', ' ', $text));
	}

	private function sort(array $values): array {
		sort($values);
		return $values;
	}

	/** Un texte tel que l'éditeur l'enregistre. */
	private function getRich(string $text): string {
		return new \editor\XmlLib()->fromHtml('<p>'.$text.'</p>');
	}

	private function createCustomer(\structure\Structure $eStructure, array $properties = []): Customer {

		$eCustomer = new Customer($properties + [
			'structure' => $eStructure,
			'type' => Customer::PRO,
			'destination' => Customer::INDIVIDUAL,
			'commercialName' => 'Épicerie du décor',
			'email' => 'epicerie.decor@example.org',
			'invoiceStreet1' => '5 rue de la Facture',
			'invoicePostcode' => '63000',
			'invoiceCity' => 'Clermont-Ferrand',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryStreet1' => '8 quai de la Livraison',
			'deliveryPostcode' => '69000',
			'deliveryCity' => 'Lyon',
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		CustomerLib::create($eCustomer);

		return CustomerLib::getById($eCustomer['id']);

	}

	private function createProduct(string $name, \structure\Structure $eStructure = new \structure\Structure()): \product\Product {

		if($eStructure->empty()) {
			$eStructure = $this->eStructure;
		}

		$eProduct = new \product\Product([
			'structure' => $eStructure, 'status' => \product\Product::ACTIVE, 'profile' => \product\Product::PLANT, 'name' => $name,
			'unit' => $this->getUnitKg($eStructure), 'plant' => new \plant\Plant(), 'duplicateOf' => new \product\Product(), 'distribution' => \product\Product::PRODUCTION,
			'vat' => 2, 'organic' => \product\Product::NO, 'qualities' => new \Set(), 'private' => TRUE, 'privatePrice' => 3.0, 'pro' => TRUE, 'proPrice' => 2.0,
		]);

		\product\ProductLib::create($eProduct);

		return $eProduct;

	}

	private function getUnitKg(\structure\Structure $eStructure): \product\Unit {

		$eUnit = \product\UnitLib::getOneByStructure($eStructure, 'kg');

		$this->assertDecorPresent($eUnit->notEmpty(), 'l\'unité kg de la structure '.$eStructure['id']);

		return $eUnit;

	}

	/**
	 * Une vente confirmée à un professionnel, ses lignes construites comme le formulaire les poste. Sans `build()` sur la
	 * vente, qui naîtrait en brouillon et sans ses lignes.
	 */
	private function createSale(array $lines, array $customer = [], string $deliveredAt = '2027-03-14', \structure\Structure $eStructure = new \structure\Structure(), array $sale = []): Sale {

		if($eStructure->empty()) {
			$eStructure = $this->eStructure;
		}

		// Les ventes d'une même facture ont le même client
		$key = $eStructure['id'].json_encode($customer);
		$eCustomer = $this->customers[$key] ??= $this->createCustomer($eStructure, $customer);

		$eSale = new Sale($sale + [
			'structure' => $eStructure,
			'profile' => Sale::SALE,
			'customer' => $eCustomer,
			'type' => $eCustomer['type'],
			'taxes' => Sale::EXCLUDING,
			'preparationStatus' => Sale::CONFIRMED,
			'deliveredAt' => $deliveredAt,
			'shop' => new \shop\Shop(),
			'shopDate' => new \shop\Date(),
			'shopPoint' => new \shop\Point(),
			'discountPercent' => 0,
			'discountValue' => 0,
		]);

		SaleLib::fillVat($eSale);
		SaleLib::create($eSale);

		$input = [];

		foreach($lines as $position => $line) {

			$line['product'] = isset($line['product']) ? $line['product']['id'] : '';

			$line += ['nature' => Item::GOOD, 'organic' => \product\Product::NO, 'qualities' => [], 'packaging' => '', 'locked' => Item::PRICE, 'unit' => '', 'unitPrice' => 3.0, 'unitPriceDiscount' => '', 'number' => 1, 'price' => '', 'vatRate' => 5.5];

			foreach($line as $property => $value) {
				$input[$property][$position] = $value;
			}

		}

		$fw = new \FailWatch();
		$cItem = ItemLib::buildFromInput($eSale, $input, TRUE);
		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('lignes refusées : '.json_encode($fw->get())));

		ItemLib::createCollection($eSale, $cItem);

		return SaleLib::getById($eSale['id']);

	}

	private function createSaleOther(): Sale {

		return $this->inStructure($this->eStructureOther, fn() => $this->createSale([
			['name' => 'Panais d\'ailleurs', 'product' => $this->createProduct('Panais d\'ailleurs', $this->eStructureOther), 'vatRate' => 0.0],
		], eStructure: $this->eStructureOther));

	}

	/** La facture comme la construit `invoice:doCreate`, puis numérotée comme à sa génération. */
	private function createInvoice(array $sales, array $input = [], \structure\Structure $eStructure = new \structure\Structure()): Invoice {

		if($eStructure->empty()) {
			$eStructure = $this->eStructure;
		}

		// Une vente se facture une fois livrée
		Sale::model()
			->whereId('IN', array_map(fn(Sale $eSale) => $eSale['id'], $sales))
			->update(['preparationStatus' => Sale::DELIVERED]);

		$eInvoice = InvoiceLib::getNew($eStructure, Invoice::FINAL)->merge([
			'id' => NULL,
			'customer' => CustomerLib::getById($sales[0]['customer']['id']),
		]);

		$fw = new \FailWatch();

		$eInvoice->build(InvoiceLib::getPropertiesCreate()($eInvoice), $input + [
			'sales' => array_map(fn(Sale $eSale) => $eSale['id'], $sales),
			'date' => \Clock::date(),
			'dueDate' => '2027-04-14',
			'paymentCondition' => '',
			'header' => '',
			'footer' => '',
			'status' => Invoice::CONFIRMED,
		], new \PropertyList('create'));

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('facture refusée : '.json_encode($fw->get())));

		InvoiceLib::create($eInvoice);
		InvoiceLib::associateDocument($eInvoice);

		return $eInvoice;

	}

}
?>
