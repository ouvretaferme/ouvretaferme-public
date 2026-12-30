<?php
namespace selling;

/**
 * Code de TVA d'une ligne de vente, à sa création (`ItemLib::prepareCreate()`) puis à sa modification
 * (étapes de `vatCode`, `Item.e.php`). La facture choisit ses mentions d'après lui.
 *
 * Dans une vente sans TVA, le code suit le régime de la vente et la nature de la ligne, et l'écran ne le montre pas.
 * La modification le remettait à « exempté » quel que soit le régime : la facture d'une vente à un autre pays perdait
 * alors la mention de son exonération (relevé le 2026-12-22). Par l'API, voir `ItemVatCodeApi`.
 *
 * Dans une vente avec TVA, le code suit le taux.
 *
 * `vatCode` est absent de getPropertiesCreate() : il n'est jamais construit depuis le POST, et
 * une ligne créée sans lui gardait le défaut de schéma `S` quel que soit son taux. Une structure
 * assujettie qui vend un produit paramétré à 0 % produisait donc le couple (S, 0), que la norme
 * EN 16931 rejette (BR-S-05 : un code « Standard rated » exige un taux strictement positif). Le
 * refus ne se voyait qu'à l'envoi de la facture au PDP, des mois plus tard, sur une facture déjà
 * remise au client. 14 177 lignes portaient l'incohérence dans la base de dev au 01/09/2026.
 *
 * La déduction est faite à la préparation et non par un contrôle de build() parce que le
 * formulaire de création n'expose pas le code : seule l'édition d'une ligne existante le propose,
 * dans une vente avec TVA, et là les étapes vatCode.zero / vatCode.notZero (Item.e.php) tiennent déjà la cohérence.
 *
 * Le code retenu pour un taux nul est `E`, exonéré, et non `O`, hors du champ d'application de la
 * taxe : `O` décrit une opération que la TVA n'atteint pas, et la norme en tire trois conséquences
 * incompatibles avec une vente ordinaire d'un assujetti — la ligne ne doit porter aucun taux
 * (BR-O-05) alors que le générateur en émet toujours un, la facture ne doit pas porter le numéro de
 * TVA du vendeur (BR-O-02) alors qu'un assujetti l'affiche, et aucune autre catégorie de TVA ne
 * peut coexister sur la facture (BR-O-11, BR-O-12), ce qui exclut toute facture mixte. `E` exige au
 * contraire le numéro de TVA du vendeur (BR-E-02), demande un taux nul (BR-E-05) et se mélange aux
 * autres catégories.
 *
 * Lancement : dev/test package=selling file=ItemVatCode
 */
class ItemVatCodeTest extends \catalog\CatalogFixtureTest {

	const VAT_MENTIONS = ['mentionArticle293', 'mentionArticle262', 'mentionArticle262Ter', 'mentionArticle259', 'mentionAutoliquidation'];

	/** Les documents écrits dans le stockage par le cas, que l'annulation de la transaction ne retire pas. */
	private array $hashes = [];

	protected function getTransactionModel(): \ModuleModel {
		return new ItemModel();
	}

	public function tearDown(): void {

		\main\PdfLib::setBlank(FALSE);

		foreach($this->hashes as $hash) {
			\media\MediaSetting::$mediaDriver->delete(new \media\PdfContentUi()->getBasenameByHash($hash));
		}

		$this->hashes = [];

		parent::tearDown();

		ConfigurationLib::forget($this->eStructure);

	}

	/**
	 * Une ligne de vente à 0 %, exonérée, telle que la redresse `perso/fixItemVatCodeAi`.
	 *
	 * Le taux et le code se posent après la création : `ItemLib::prepareCreate()` déduit le code du
	 * taux, et c'est justement cette déduction que les deux cas d'édition ne veulent pas éprouver —
	 * ils portent sur ce que l'édition d'une ligne déjà à 0 % accepte ensuite.
	 */
	private function createItemZeroRated(): Item {

		$eSale = $this->createSale();

		$cItem = $this->createItem($eSale, $this->getProduct());

		$eItem = ItemLib::getById($cItem->first()['id']);
		$eItem['vatRate'] = 0.0;
		$eItem['vatCode'] = Item::E;

		ItemLib::update($eItem, ['vatRate', 'vatCode']);

		return ItemLib::getById($eItem['id']);

	}

	/** Le cas de production : produit à « 0 % - Pas de TVA » vendu par une structure assujettie. */
	public function testZeroRateIsExempt(): void {

		$eItem = $this->prepare(hasVat: TRUE, vatRate: 0.0);

		$this->assertEquals(Item::E, $eItem['vatCode'], 'taux nul chez un assujetti : exonéré, jamais S');

	}

	/**
	 * `O` interdit le taux sur la ligne (BR-O-05), le numéro de TVA du vendeur (BR-O-02) et toute
	 * autre catégorie sur la facture (BR-O-11) : le poser ici échangerait un rejet contre un autre.
	 */
	public function testZeroRateIsNeverOutOfScope(): void {

		$this->assertTrue($this->prepare(hasVat: TRUE, vatRate: 0.0)['vatCode'] !== Item::O, 'un assujetti ne sort jamais du champ de la taxe');

	}

	public function testPositiveRateIsStandard(): void {

		foreach([2.1, 5.5, 10.0, 20.0] as $vatRate) {
			$this->assertEquals(Item::S, $this->prepare(hasVat: TRUE, vatRate: $vatRate)['vatCode'], $vatRate.' % : code standard');
		}

	}

	/**
	 * Aucun couple sorti de la préparation ne doit pouvoir être refusé par la norme : un code
	 * exonérant (Z, E, O) exige un taux nul, tout autre code un taux strictement positif.
	 */
	public function testEveryPreparedPairIsValid(): void {

		foreach([0.0, 2.1, 5.5, 10.0, 20.0] as $vatRate) {

			$eItem = $this->prepare(hasVat: TRUE, vatRate: $vatRate);
			$isExempting = in_array($eItem['vatCode'], [Item::Z, Item::E, Item::O]);

			$this->assertEquals($vatRate === 0.0, $isExempting, $vatRate.' % : le code exonérant et le taux nul vont ensemble');

		}

	}

	/** La structure non assujettie garde sa déduction, qui tient déjà compte de l'application de TVA. */
	public function testNonLiableStructureKeepsItsOwnRule(): void {

		$eItem = $this->prepare(hasVat: FALSE, vatRate: 5.5);

		$this->assertEquals(0.0, $eItem['vatRate'], 'non assujetti : le taux est ramené à zéro');
		$this->assertEquals(Item::E, $eItem['vatCode'], 'non assujetti en vente française : exempté');

	}

	/**
	 * L'édition d'une ligne à 0 % doit rester possible : le select de Item.u.php masquait `E` aux
	 * structures assujetties, si bien qu'une ligne préparée avec ce code n'aurait pas retrouvé sa
	 * valeur dans la liste, et que son enregistrement aurait buté sur vatCode.zero.
	 */
	public function testExemptCodeSurvivesAnEdit(): void {

		$eItem = $this->createItemZeroRated();

		$fw = new \FailWatch();

		$eItem->build(ItemLib::getPropertiesUpdate()($eItem), $this->getPost($eItem, Item::E), new \PropertyList('update'));

		$this->assertTrue($fw->ok(), 'un code exonérant sur une ligne à 0 % passe la validation');
		$this->assertEquals(Item::E, $eItem['vatCode'], 'le code posté est bien retenu');

	}

	/** Le garde-fou qui reste dû : le code standard sur cette même ligne doit être refusé. */
	public function testStandardCodeIsRefusedOnAZeroRatedLine(): void {

		$eItem = $this->createItemZeroRated();

		$fw = new \FailWatch();

		$eItem->build(ItemLib::getPropertiesUpdate()($eItem), $this->getPost($eItem, Item::S), new \PropertyList('update'));

		$this->assertTrue($fw->ko(), 'le code standard sur une ligne à 0 % est refusé');
		$this->assertEquals('selling\Item::vatCode.zero', $fw->getLast(), 'refusé par vatCode.zero');

	}

	/**
	 * `O` choisi à l'édition est refusé, pour la raison qui écarte déjà la préparation de ce code
	 * (testZeroRateIsNeverOutOfScope). Le formulaire le proposait : la facture #34497 de la structure
	 * 266 a été refusée le 30/09/2026 en BR-O-01, BR-O-02 et BR-O-05 sur une cagette à 0 € rangée en O.
	 */
	public function testOutOfScopeCodeIsRefusedOnALiableSale(): void {

		$eItem = $this->createItemZeroRated();

		$fw = new \FailWatch();

		$eItem->build(ItemLib::getPropertiesUpdate()($eItem), $this->getPost($eItem, Item::O), new \PropertyList('update'));

		$this->assertTrue($fw->ko(), 'le code hors champ est refusé dans une vente assujettie');
		$this->assertEquals('selling\Item::vatCode.outOfScope', $fw->getLast(), 'refusé par vatCode.outOfScope');

	}

	/**
	 * Les trois régimes d'une vente sans TVA, pour chaque nature : exemptée en France, livraison ou prestation dans
	 * l'Union, exportation.
	 */
	public function testCodeWithoutVatFollowsRegimeAndNature(): void {

		$codes = [];

		foreach([Sale::NORMAL, Sale::INTRACOM, Sale::EXTRACOM] as $vatApplication) {
			foreach([Item::GOOD, Item::SILENT, Item::SERVICE] as $nature) {
				$codes[$vatApplication][$nature] = $this->prepare(hasVat: FALSE, vatRate: 5.5, vatApplication: $vatApplication, nature: $nature)['vatCode'];
			}
		}

		$this->assertEquals([
			Sale::NORMAL => [Item::GOOD => Item::E, Item::SILENT => Item::E, Item::SERVICE => Item::E],
			Sale::INTRACOM => [Item::GOOD => Item::K, Item::SILENT => Item::K, Item::SERVICE => Item::AE],
			Sale::EXTRACOM => [Item::GOOD => Item::G, Item::SILENT => Item::G, Item::SERVICE => Item::G],
		], $codes);

	}

	/** Le défaut signalé : changer la quantité d'un article d'une vente à l'exportation le passait de « export » à « exempté ». */
	public function testEditKeepsTheCodeOfASaleAbroad(): void {

		foreach([
			'exportation, bien' => [Sale::EXTRACOM, Item::GOOD, Item::G],
			'exportation, service' => [Sale::EXTRACOM, Item::SERVICE, Item::G],
			'Union européenne, bien' => [Sale::INTRACOM, Item::GOOD, Item::K],
			'Union européenne, service' => [Sale::INTRACOM, Item::SERVICE, Item::AE],
		] as $case => [$vatApplication, $nature, $vatCode]) {

			$eItem = $this->createItemAbroad($this->createSaleAbroad($vatApplication), $nature);

			$this->assertEquals([FALSE, $vatApplication, $vatCode], [$eItem['sale']['hasVat'], $eItem['sale']['vatApplication'], $eItem['vatCode']], $case.' : la ligne créée');

			$eItem = $this->updateByScreen($eItem, ['number' => 3.0]);

			$this->assertEquals([3.0, $vatCode], [$eItem['number'], $eItem['vatCode']], $case.' : la ligne modifiée');

		}

	}

	/** Une structure sans TVA garde « exempté », que sa facture explique par l'article 293 B du CGI. */
	public function testEditKeepsExemptInAStructureWithoutVat(): void {

		$hasVat = $this->eStructure->conf()['hasVat'];

		$this->eStructure->conf()['hasVat'] = FALSE;

		try {
			$eSale = $this->createSale($this->getCustomerPro(), ['taxes' => Sale::EXCLUDING, 'preparationStatus' => Sale::CONFIRMED]);
		} finally {
			$this->eStructure->conf()['hasVat'] = $hasVat;
		}

		$eItem = $this->createItemAbroad($eSale, Item::GOOD);

		$this->assertEquals([FALSE, Sale::NORMAL, Item::E], [$eItem['sale']['hasVat'], $eItem['sale']['vatApplication'], $eItem['vatCode']], 'la ligne créée');

		$eItem = $this->updateByScreen($eItem, ['number' => 3.0]);

		$this->assertEquals([3.0, Item::E], [$eItem['number'], $eItem['vatCode']], 'la ligne modifiée');

	}

	/** Une ligne que l'ancienne modification a laissée à « exempté » reprend le code de sa vente dès qu'on l'enregistre. */
	public function testEditRepairsTheCodeOfASaleAbroad(): void {

		$eItem = $this->createItemAbroad($this->createSaleAbroad(Sale::EXTRACOM), Item::GOOD);

		// Sans build(), qui poserait le bon code : l'état voulu est celui que l'ancienne étape écrivait
		$eItem['vatCode'] = Item::E;
		ItemLib::update($eItem, ['vatCode']);

		$this->assertEquals(Item::E, ItemLib::getById($eItem['id'])['vatCode'], 'témoin : la ligne abimée');

		$this->assertEquals(Item::G, $this->updateByScreen($eItem, ['number' => 3.0])['vatCode']);

	}

	/** Le régime est celui de la vente : le client repassé en France depuis ne change pas une vente déjà faite. */
	public function testEditIgnoresTheRegimeTheCustomerTookSince(): void {

		$eSale = $this->createSaleAbroad(Sale::EXTRACOM);
		$eItem = $this->createItemAbroad($eSale, Item::GOOD);

		// Sans build(), qui demanderait l'adresse et les numéros d'un client français : seul son régime compte ici
		$eCustomer = $eSale['customer'];
		$eCustomer['vatApplication'] = Customer::NORMAL;
		CustomerLib::update($eCustomer, ['vatApplication']);

		$this->assertEquals(Customer::NORMAL, CustomerLib::getById($eCustomer['id'])['vatApplication'], 'témoin : le client a changé de régime');

		$this->assertEquals(Item::G, $this->updateByScreen($eItem, ['number' => 3.0])['vatCode']);

	}

	/** Les produits d'un panier se recréent d'après sa ligne quand elle change : ils en prennent le code. */
	public function testEditKeepsTheCodeOfBasketIngredients(): void {

		$eProductBasket = $this->createProduct('Panier du décor', [
			'profile' => \product\Product::COMPOSITION,
			'compositionVisibility' => \product\Product::PRIVATE,
			'distribution' => NULL,
			'plant' => new \plant\Plant(),
			'unit' => new \product\Unit(),
			'private' => FALSE,
			'privatePrice' => NULL,
			'proPrice' => 20.0,
		]);

		$composition = $this->callApi('POST', 'composition', body: [
			'product' => $eProductBasket['id'],
			'deliveredAt' => \Clock::date(),
			'productsList' => array_map(fn(\product\Product $eProduct) => [
				'product' => $eProduct['id'],
				'nature' => Item::GOOD,
				'organic' => Item::NO,
				'qualities' => [],
				'name' => NULL,
				'packaging' => NULL,
				'locked' => Item::PRICE,
				'unit' => NULL,
				'unitPrice' => $eProduct['proPrice'],
				'unitPriceInitial' => NULL,
				'number' => 1.0,
				'price' => NULL,
				'vatRate' => 5.5,
			], [$this->getProduct(), $this->getProductOther()]),
		]);

		$this->assertEquals(201, $composition['status'], json_encode($composition['body']));

		$eSale = $this->createSaleAbroad(Sale::EXTRACOM);
		$eItem = ItemLib::getById($this->createItem($eSale, $eProductBasket, unitPrice: 20.0)->first()['id']);

		$readIngredients = fn(): array => array_values(Item::model()
			->select(['id', 'number', 'vatCode'])
			->whereIngredientOf($eItem)
			->getCollection()
			->makeArray(fn(Item $eItemIngredient) => [$eItemIngredient['number'], $eItemIngredient['vatCode']]));

		$this->assertEquals([[1.0, Item::G], [1.0, Item::G]], $readIngredients(), 'le panier créé');

		$eItem = $this->updateByScreen($eItem, ['number' => 3.0]);

		$this->assertEquals([3.0, Item::G], [$eItem['number'], $eItem['vatCode']], 'le panier modifié');
		$this->assertEquals([[3.0, Item::G], [3.0, Item::G]], $readIngredients(), 'ses produits');

	}

	/**
	 * Ce que le client lit : la facture d'une vente à un autre pays nomme son régime, et lui seul. Hors de l'Union,
	 * article 262 I du CGI pour un bien, 259 du même code pour un service. Dans l'Union, article 262 ter, I du CGI pour
	 * un bien, « Autoliquidation » pour un service, et les deux quand elle a des biens et des services. Un article
	 * modifié avant la facture la laissait sans aucune mention.
	 */
	public function testInvoiceKeepsItsMentionAfterAnEdit(): void {

		// Seul un redevable vend sans TVA à un autre pays : la mention de l'article 293 B, cochée, n'en remplace aucune
		ConfigurationLib::updateProperty($this->eStructure, 'invoiceVatArticle293', TRUE);

		foreach([
			'exportation, bien' => [Sale::EXTRACOM, [Item::GOOD], ['mentionArticle262']],
			'exportation, service' => [Sale::EXTRACOM, [Item::SERVICE], ['mentionArticle259']],
			'Union européenne, bien' => [Sale::INTRACOM, [Item::GOOD], ['mentionArticle262Ter']],
			'Union européenne, service' => [Sale::INTRACOM, [Item::SERVICE], ['mentionAutoliquidation']],
			'Union européenne, bien et service' => [Sale::INTRACOM, [Item::GOOD, Item::SERVICE], ['mentionArticle262Ter', 'mentionAutoliquidation']],
		] as $case => [$vatApplication, $natures, $mentions]) {

			$eSale = $this->createSaleAbroad($vatApplication);

			foreach($natures as $nature) {
				$this->updateByScreen($this->createItemAbroad($eSale, $nature), ['number' => 3.0]);
			}

			$eInvoice = $this->createInvoice(SaleLib::getById($eSale['id']));

			$this->assertEquals($mentions, $this->getMentions($eInvoice), $case);

		}

	}

	/** L'avoir d'une facture d'acompte ne relit pas les articles : il reprend la mention de l'acompte qu'il annule. */
	public function testDepositCreditNoteHasTheMentionOfItsDeposit(): void {

		\structure\FixtureLib::lockRegimeRows($this->eStructure);

		// La mention de l'article 293 B, cochée, ne s'ajoute pas à celle d'une vente à un autre pays, même quand aucun historique
		// ne dit la structure redevable
		ConfigurationLib::updateProperty($this->eStructure, 'invoiceVatArticle293', TRUE);
		\structure\ConfigurationHistory::model()
			->whereStructure($this->eStructure)
			->whereField('hasVat')
			->delete();

		// Un avoir n'est jamais daté avant la dernière facture de la structure
		$this->setClock(max(\Clock::date(), InvoiceLib::getLastDate($this->eStructure) ?? \Clock::date()));

		$eSale = $this->createSaleAbroad(Sale::INTRACOM);
		$this->createItemAbroad($eSale, Item::GOOD);
		$eSale = SaleLib::getById($eSale['id']);

		$eMethod = \payment\MethodLib::getForManualPayment($this->eStructure, new Customer())->first();

		\payment\PaymentTransactionLib::addCollection($eSale, new \Collection([new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => $eMethod,
			'methodName' => $eMethod['name'],
			'amountIncludingVat' => 5.0,
			'status' => \payment\Payment::PAID,
			'updatable' => FALSE,
			'paidAt' => \Clock::date(),
		])]));

		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::DEPOSIT)->merge([
			'customer' => $eSale['customer'],
			'status' => Invoice::CONFIRMED,
			'depositSale' => $eSale,
			'depositPayment' => \payment\Payment::model()
				->select(\payment\Payment::getSelection())
				->whereSale($eSale)
				->get(),
		]);

		InvoiceLib::create($eInvoice);

		$eInvoice = InvoiceLib::getById($eInvoice['id'], Invoice::getSelection());

		$this->assertEquals([Invoice::DEPOSIT, 5.0, ['mentionArticle262Ter']], [$eInvoice['profile'], $eInvoice['priceIncludingVat'], $this->getMentions($eInvoice)], 'la facture d\'acompte');

		InvoiceLib::createDepositCreditNote($eInvoice, new \payment\Payment([
			'method' => $eMethod,
			'paidAt' => \Clock::date(),
		]), \Clock::date());

		$eInvoiceCredit = Invoice::model()
			->select(Invoice::getSelection())
			->whereCreditNoteOf($eInvoice)
			->get();

		$this->assertTrue($eInvoiceCredit->notEmpty(), 'l\'avoir est créé');
		$this->assertEquals([-5.0, ['mentionArticle262Ter']], [$eInvoiceCredit['priceIncludingVat'], $this->getMentions($eInvoiceCredit)], 'l\'avoir de l\'acompte');

	}

	/**
	 * « Modifier la facture » refait le PDF d'une facture émise. Celle qui disait « Autoliquidation » pour des biens, avant
	 * que l'exonération ait sa mention, continue de le dire : son client a déjà reçu ce document.
	 */
	public function testIssuedInvoiceKeepsItsMentionWhenItsPdfIsRemade(): void {

		// Le rendu du PDF passe par une adresse de www.dev, qui ne voit pas la transaction du test
		\main\PdfLib::setBlank(TRUE);

		$eSale = $this->createSaleAbroad(Sale::INTRACOM);
		$this->createItemAbroad($eSale, Item::GOOD);

		$eInvoice = $this->createInvoice(SaleLib::getById($eSale['id']));
		$eInvoice['cSale'] = SaleLib::getByIds($eInvoice['sales']);

		InvoiceLib::generate($eInvoice);

		$eInvoice = $this->readInvoiceWithContent($eInvoice);
		$contentId = $eInvoice['content']['id'];

		$this->assertEquals([Invoice::GENERATED, ['mentionArticle262Ter']], [$eInvoice['status'], $this->getMentions($eInvoice)], 'prémisse : la facture est émise');

		// Sans build() : aucun formulaire ne pose une mention, et la création ne pose plus celle-ci sur un bien
		Invoice::model()->update($eInvoice, [
			'mentionArticle262Ter' => FALSE,
			'mentionAutoliquidation' => TRUE,
		]);

		$eInvoice = InvoiceLib::getById($eInvoice['id']);
		$eInvoice['cSale'] = SaleLib::getByIds($eInvoice['sales']);

		InvoiceLib::regenerate($eInvoice);

		$eInvoiceRemade = $this->readInvoiceWithContent($eInvoice);

		$this->assertDiffer($contentId, $eInvoiceRemade['content']['id'], 'témoin : le PDF est refait');
		$this->assertEquals(['mentionAutoliquidation'], $this->getMentions($eInvoiceRemade), 'la mention enregistrée');

		// Chargée comme `selling/pdf:getInvoice` la charge
		$eInvoiceRemade['customer']['user'] = \user\UserLib::getById($eInvoiceRemade['customer']['user']);
		SaleLib::fillForInvoice($eInvoiceRemade);

		$html = new PdfUi()->getInvoice($eInvoiceRemade, $this->eStructure);

		$this->assertEquals([TRUE, FALSE], [str_contains($html, 'Autoliquidation.'), str_contains($html, '262 ter')], 'la mention imprimée');

	}

	/** Les mentions de TVA que porte la facture, dans l'ordre de `VAT_MENTIONS`. */
	private function getMentions(Invoice $eInvoice): array {
		return array_keys(array_filter($eInvoice->extracts(self::VAT_MENTIONS)));
	}

	/** La facture générée, dont le fichier est retiré du stockage à la fin du cas. */
	private function readInvoiceWithContent(Invoice $eInvoice): Invoice {

		$eInvoice = InvoiceLib::getById($eInvoice['id']);

		$this->hashes[] = PdfContent::model()
			->whereId($eInvoice['content']['id'])
			->getValue('hash');

		return $eInvoice;

	}

	/** Avec TVA, rien ne remplace le code : celui que l'écran poste s'enregistre avec le taux qui lui va. */
	public function testEditKeepsThePostedCodeWithVat(): void {

		$eSale = $this->createSale(properties: ['preparationStatus' => Sale::CONFIRMED]);
		$eItem = ItemLib::getById($this->createItem($eSale, $this->getProduct())->first()['id']);

		$this->assertEquals([TRUE, 5.5, Item::S], [$eItem['sale']['hasVat'], $eItem['vatRate'], $eItem['vatCode']], 'la ligne créée');

		$eItem = $this->updateByScreen($eItem, ['number' => 3.0, 'vatCode' => Item::S]);

		$this->assertEquals([3.0, 5.5, Item::S], [$eItem['number'], $eItem['vatRate'], $eItem['vatCode']], 'taux réduit');

		$eItem = $this->updateByScreen($eItem, ['vatRate' => 0.0, 'vatCode' => Item::E]);

		$this->assertEquals([0.0, Item::E], [$eItem['vatRate'], $eItem['vatCode']], 'taux nul');

	}

	/** Une vente à un client professionnel d'un autre pays, sans TVA par le régime de ce client, pas encore livrée : ses articles se modifient. */
	private function createSaleAbroad(string $vatApplication): Sale {

		$eCountry = \user\CountryLib::getByCode(match($vatApplication) {
			Sale::INTRACOM => 'DE',
			Sale::EXTRACOM => 'CH',
		});

		// Sans build(), qui demanderait un numéro de TVA vérifié auprès de l'administration du pays
		$eCustomer = new Customer([
			'structure' => $this->eStructure,
			'type' => Customer::PRO,
			'destination' => Customer::COLLECTIVE,
			'name' => 'Client étranger du décor '.uniqid(),
			'email' => 'item-vat-code-'.uniqid().'@example.org',
			'invoiceCountry' => $eCountry,
			'deliveryCountry' => $eCountry,
			'vatApplication' => $vatApplication,
		]);

		CustomerLib::create($eCustomer);

		return $this->createSale(CustomerLib::getById($eCustomer['id']), ['taxes' => Sale::EXCLUDING, 'preparationStatus' => Sale::CONFIRMED]);

	}

	/** Un article vendu 10 €, tiré d'un produit pour un service : la ligne prend la nature de sa fiche. */
	private function createItemAbroad(Sale $eSale, string $nature): Item {

		$eProduct = match($nature) {
			Item::GOOD => $this->getProduct(),
			Item::SERVICE => $this->once('productService', fn() => $this->createProduct('Livraison du décor', [
				'profile' => \product\Product::SERVICE,
				'distribution' => NULL,
				'plant' => new \plant\Plant(),
				'unit' => $this->getUnitPiece(),
			])),
		};

		$eItem = ItemLib::getById($this->createItem($eSale, $eProduct, unitPrice: 10.0)->first()['id']);

		$this->assertEquals($nature, $eItem['nature'], 'prémisse : la nature de la ligne');

		return $eItem;

	}

	/** « Modifier l'article », comme `item.p.php` doUpdate : le formulaire ne porte pas de code quand la vente est sans TVA. */
	private function updateByScreen(Item $eItem, array $input): Item {

		$eItem = ItemLib::getById($eItem['id']);

		$post = $input + $this->getPost($eItem, $eItem['vatCode']);

		if($eItem['sale']['hasVat'] === FALSE) {
			unset($post['vatCode'], $post['vatRate']);
		}

		$properties = ItemLib::getPropertiesUpdate()($eItem);

		$fw = new \FailWatch();

		$eItem->build($properties, $post, new \PropertyList('update'));

		if($fw->ok()) {
			ItemLib::updateUnderLock($eItem, $properties);
		}

		$this->assertTrue($fw->ok(), 'la modification s\'enregistre : '.json_encode($fw->get()));

		return ItemLib::getById($eItem['id']);

	}

	/** La vente livrée puis facturée. La facture s'arrête à `create()` : son PDF validerait la transaction du test. */
	private function createInvoice(Sale $eSale): Invoice {

		$eSale['preparationStatus'] = Sale::DELIVERED;
		SaleLib::update($eSale, ['preparationStatus']);

		$eInvoice = InvoiceLib::getNew($this->eStructure, Invoice::FINAL);

		$eInvoice->merge([
			'customer' => $eSale['customer'],
			'status' => Invoice::CONFIRMED,
			'cSale' => new \Collection([$eSale]),
			'sales' => [$eSale['id']],
			'date' => $eSale['deliveredAt'],
		]);

		$fw = new \FailWatch();

		InvoiceLib::create($eInvoice);

		$this->assertTrue($fw->ok(), 'prémisse : la facture se crée : '.json_encode($fw->get()));

		return InvoiceLib::getById($eInvoice['id']);

	}

	private function getPost(Item $eItem, string $vatCode): array {

		return [
			'id' => $eItem['id'],
			'name' => $eItem['name'],
			'additional' => $eItem['additional'],
			'locked' => $eItem['locked'],
			'origin' => $eItem['origin'],
			'organic' => $eItem['organic'],
			'qualities' => $eItem['qualities']->values(),
			'packaging' => $eItem['packaging'],
			'number' => $eItem['number'],
			'unitPrice' => $eItem['unitPrice'],
			'price' => $eItem['price'],
			'vatRate' => $eItem['vatRate'],
			'vatCode' => $vatCode,
			'accountNumber' => $eItem['accountNumber'],
		];

	}

	/**
	 * Une ligne sans taux dans une vente avec TVA compterait comme exonérée sans que personne l'ait dit :
	 * la préparation refuse, chaque chemin de vente l'ayant écartée avant (`Product::acceptVatRate()`).
	 * Sans TVA, le taux est nul et la ligne passe.
	 */
	public function testNoRateUnderVatIsRefused(): void {

		try {
			$this->prepare(hasVat: TRUE, vatRate: NULL);
			$this->assertTrue(FALSE, 'une ligne sans taux sous TVA ne se prépare pas');
		} catch(\Exception $e) {
			$this->assertEquals('Item without VAT rate in a sale with VAT', $e->getMessage());
		}

		$this->assertEquals(0.0, $this->prepare(hasVat: FALSE, vatRate: NULL)['vatRate'], 'sans TVA, le taux est nul');

	}

	private function prepare(bool $hasVat, ?float $vatRate, string $vatApplication = Sale::NORMAL, string $nature = Item::GOOD): Item {

		$eSale = new Sale([
			'structure' => new \structure\Structure(['id' => 1]),
			'customer' => new Customer(),
			'profile' => Sale::SALE,
			'type' => Sale::PRO,
			'taxes' => Sale::EXCLUDING,
			'hasVat' => $hasVat,
			'vatApplication' => $vatApplication,
			'preparationStatus' => Sale::DRAFT,
			'deliveredAt' => \Clock::date(),
			'shop' => new \shop\Shop(),
			'shopDate' => new \shop\Date(),
		]);

		$eItem = new Item([
			'sale' => $eSale,
			'product' => new \product\Product(),
			'nature' => $nature,
			'locked' => Item::PRICE,
			'unitPrice' => 10.0,
			'unitPriceInitial' => NULL,
			'number' => 1.0,
			'packaging' => NULL,
			'vatRate' => $vatRate,
		]);

		ItemLib::prepareCreate($eItem);

		return $eItem;

	}

}
?>
