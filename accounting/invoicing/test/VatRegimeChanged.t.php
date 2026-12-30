<?php
namespace invoicing;

/**
 * La facture d'une vente enregistrée avant un changement de redevabilité de la TVA, produite après lui : son UBL, son CII
 * et le numéro de TVA que son PDF imprime disent le régime de la vente (`selling\VatRegimeLib`), et non le réglage du jour,
 * qui ne décide que d'une vente dont rien ne dit le régime.
 *
 * Le changement est au 01/01/2027, la vente du 15/12/2026, dans les deux sens. Une vente de janvier fait témoin : elle
 * suit le nouveau réglage. Sont joués la facture, l'avoir, la facture d'acompte, la livraison et la prestation dans
 * l'Union, l'exportation et le bon de livraison. Une facture finale se lit comme une facture ordinaire, et une facture renvoyée avec son CII
 * émis est éprouvée dans `UblIssued.t.php`.
 *
 * L'historique du réglage n'est lu que pour une vente enregistrée avec TVA dont aucun article n'en a : elle seule ne dit pas
 * son régime. Il manque quand la structure n'a jamais changé de réglage, et ne dit rien d'avant le premier changement quand
 * il commence par lui : le réglage du jour décide alors. Pour toute autre vente, les trois situations rendent la même facture.
 *
 * La facture, la vente et la structure sont en mémoire, sous un id qu'aucune structure n'a, et sans `build()`, qui
 * demanderait une fiche client et une structure en base. Le régime de la vente est écrit par `selling\SaleLib::fillVat()`
 * et la catégorie des lignes par `selling\Item::calcVatCodeWithoutVat()`, comme à l'enregistrement. Seul l'historique est
 * écrit en base, dans la transaction du test.
 *
 * Lancement : dev/test package=invoicing file=VatRegimeChanged
 */
class VatRegimeChangedTest extends \dev\TransactionTest {

	private const STRUCTURE = 999999905;

	private const VAT_NUMBER = 'FR11123456789';
	private const SIREN = '123456789';
	private const SIREN_SANDBOX = '000000001';

	/** Ce que dit la facture d'une vente à 5,5 % d'un redevable, 16,00 € HT. */
	private const LIABLE = [
		'lines' => ['S 5.5'],
		'category' => 'S 5.5',
		'vat' => 0.88,
		'reason' => NULL,
		'vatNumber' => self::VAT_NUMBER,
		'taxIdentifier' => NULL,
	];

	/** Ce que dit la même facture en franchise : BR-E-05 et BR-E-09 veulent un taux et une TVA à zéro. */
	private const EXEMPT = [
		'lines' => ['E 0'],
		'category' => 'E 0',
		'vat' => 0.0,
		'reason' => 'VATEX-FR-FRANCHISE',
		'vatNumber' => NULL,
		'taxIdentifier' => self::SIREN,
	];

	/** Ce que dit la facture d'une vente à 0 % d'un redevable. */
	private const LIABLE_ZERO = [
		'lines' => ['E 0'],
		'category' => 'E 0',
		'vat' => 0.0,
		'reason' => NULL,
		'vatNumber' => self::VAT_NUMBER,
		'taxIdentifier' => NULL,
	];

	protected function getTransactionModel(): \ModuleModel {
		return \structure\ConfigurationHistory::model();
	}

	public function tearDown(): void {

		foreach(self::getMemos() as $property) {
			$configurations = $property->getValue();
			unset($configurations[self::STRUCTURE]);
			$property->setValue(NULL, $configurations);
		}

		parent::tearDown();

	}

	/** Une structure qui n'est plus redevable en janvier facture sa vente de décembre avec sa TVA et son numéro. */
	public function testALeaverInvoicesDecemberWithVat(): void {

		$eStructure = $this->setConfiguration(TRUE);
		$eSaleDecember = $this->getSale($eStructure, '2026-12-15');

		$this->setConfiguration(FALSE);
		$eSaleJanuary = $this->getSale($eStructure, '2027-01-15');

		$this->assertDocuments(self::LIABLE, $this->getInvoice($eSaleDecember), 'vente de décembre');
		$this->assertDocuments(self::EXEMPT, $this->getInvoice($eSaleJanuary), 'vente de janvier');

	}

	/** Une structure qui devient redevable en janvier facture sa vente de décembre en franchise, sans le numéro reçu depuis. */
	public function testAnEntrantInvoicesDecemberWithoutVat(): void {

		$eStructure = $this->setConfiguration(FALSE, vatNumber: NULL);
		$eSaleDecember = $this->getSale($eStructure, '2026-12-15');

		$this->setConfiguration(TRUE);
		$eSaleJanuary = $this->getSale($eStructure, '2027-01-15');

		$this->assertDocuments(self::EXEMPT, $this->getInvoice($eSaleDecember), 'vente de décembre');
		$this->assertDocuments(self::LIABLE, $this->getInvoice($eSaleJanuary), 'vente de janvier');

	}

	/**
	 * Une structure qui n'avait pas répondu à la question de la TVA enregistrait ses ventes sans TVA : elles se facturent en
	 * franchise, comme le jour où elles ont été enregistrées, quelle que soit sa réponse.
	 */
	public function testASaleRecordedBeforeAnyAnswerHasNoVat(): void {

		$eStructure = $this->setConfiguration(NULL, vatNumber: NULL);
		$eSale = $this->getSale($eStructure, '2026-12-15');

		foreach([NULL, FALSE, TRUE] as $hasVat) {

			$this->setConfiguration($hasVat);
			$this->assertDocuments(self::EXEMPT, $this->getInvoice($eSale), 'réglage '.json_encode($hasVat));

		}

	}

	/**
	 * La structure qui change de réglage a un historique complet, un historique qui commence à ce changement, ou aucun.
	 * L'historique répond alors autre chose pour décembre, et la facture de décembre ne change pas.
	 */
	public function testTheHistoryDoesNotChangeTheInvoice(): void {

		foreach([[TRUE, self::LIABLE], [FALSE, self::EXEMPT]] as [$hasVatBefore, $expected]) {

			$hasVatAfter = ($hasVatBefore === FALSE);

			$eStructure = $this->setConfiguration($hasVatBefore);
			$eSale = $this->getSale($eStructure, '2026-12-15');

			$this->setConfiguration($hasVatAfter);

			$histories = [
				'historique complet' => [['2026-01-01' => $hasVatBefore, '2027-01-01' => $hasVatAfter], $hasVatBefore],
				'historique qui commence au changement' => [['2027-01-01' => $hasVatAfter], NULL],
				'aucun historique' => [[], $hasVatAfter],
			];

			foreach($histories as $situation => [$history, $hasVatRead]) {

				$label = $situation.', '.json_encode($hasVatBefore).' puis '.json_encode($hasVatAfter);

				$this->setHistory($eStructure, $history);

				// Le témoin : sans lui, les trois situations pourraient n'en être qu'une
				$this->assertEquals($hasVatRead, \structure\ConfigurationLib::getConfigurationForDate($eStructure, 'hasVat', '2026-12-15'), $label.' : ce que l\'historique dit de décembre');

				$this->assertDocuments($expected, $this->getInvoice($eSale), $label);

			}

		}

	}

	/** L'avoir de janvier d'une vente de décembre a la TVA de la vente qu'il corrige, dans un document en positif. */
	public function testACreditNoteOfJanuaryKeepsTheRegimeOfDecember(): void {

		foreach([[TRUE, self::LIABLE], [FALSE, self::EXEMPT]] as [$hasVatBefore, $expected]) {

			$eStructure = $this->setConfiguration($hasVatBefore);
			$eSale = $this->getSale($eStructure, '2026-12-15', sign: -1);

			$this->setConfiguration($hasVatBefore === FALSE);

			$eInvoice = $this->getInvoice($eSale);

			$this->assertTrue($eInvoice->isCreditNote(), 'le document est un avoir');
			$this->assertDocuments($expected, $eInvoice, 'avoir, '.json_encode($hasVatBefore).' avant');

		}

	}

	/** La facture d'acompte, dont la ligne ne vient pas d'un produit mais de la ventilation, lit la même vente. */
	public function testADepositKeepsTheRegimeOfDecember(): void {

		foreach([[TRUE, self::LIABLE], [FALSE, self::EXEMPT]] as [$hasVatBefore, $expected]) {

			$eStructure = $this->setConfiguration($hasVatBefore);
			$eSale = $this->getSale($eStructure, '2026-12-15');

			$this->setConfiguration($hasVatBefore === FALSE);

			$eInvoice = $this->getInvoice($eSale);
			$eInvoice['profile'] = \selling\Invoice::DEPOSIT;
			$eInvoice['paidAt'] = '2027-01-05';
			$eInvoice['vatByRate'] = [['amountExcludingVat' => 16.0] + $eInvoice['vatByRate'][0]];

			$this->assertDocuments($expected, $eInvoice, 'acompte, '.json_encode($hasVatBefore).' avant');

		}

	}

	/**
	 * Une vente enregistrée avec TVA dont aucun article n'en a ne dit pas son régime, et une structure en franchise en a aussi.
	 * Sans historique, le réglage du jour en décide. C'est une exonération chez un redevable, la franchise sinon.
	 */
	public function testASaleWithoutAnyVatFollowsTheSetting(): void {

		$eStructure = $this->setConfiguration(TRUE);
		$eSale = $this->getSale($eStructure, '2026-12-15', vatRate: 0.0);

		$this->assertEquals([TRUE, 0.0], [$eSale['hasVat'], $eSale['vat']], 'prémisse : enregistrée avec TVA, sans aucun montant de TVA');

		$this->assertDocuments(self::LIABLE_ZERO, $this->getInvoice($eSale), 'redevable le jour de la facture');

		$this->setConfiguration(FALSE);

		$this->assertDocuments(self::EXEMPT, $this->getInvoice($eSale), 'en franchise le jour de la facture');

	}

	/** La même vente, quand l'historique date le changement : elle a le régime de sa livraison, sur ses trois documents. */
	public function testASaleWithoutAnyVatFollowsTheHistory(): void {

		foreach([TRUE, FALSE] as $hasVatBefore) {

			$hasVatAfter = ($hasVatBefore === FALSE);

			$eStructure = $this->setConfiguration(TRUE);
			$eSaleDecember = $this->getSale($eStructure, '2026-12-15', vatRate: 0.0);
			$eSaleJanuary = $this->getSale($eStructure, '2027-01-02', vatRate: 0.0);

			$this->setConfiguration($hasVatAfter);
			$this->setHistory($eStructure, ['2026-01-01' => $hasVatBefore, '2027-01-01' => $hasVatAfter]);

			foreach([[$eSaleDecember, $hasVatBefore], [$eSaleJanuary, $hasVatAfter]] as [$eSale, $isLiable]) {

				$label = json_encode($hasVatBefore).' puis '.json_encode($hasVatAfter).', livrée le '.$eSale['deliveredAt'];

				$this->assertDocuments($isLiable ? self::LIABLE_ZERO : self::EXEMPT, $this->getInvoice($eSale), $label);
				$this->assertEquals($isLiable ? self::VAT_NUMBER : NULL, $this->getPrintedVatNumber($eStructure, $eSale), $label.' : numéro de TVA du bon de livraison');

			}

		}

	}

	/** La mention de la franchise, écrite sur la facture à sa création, l'emporte sur l'entrée dans la TVA, datée ou non. */
	public function testTheMentionOfTheInvoiceWins(): void {

		$eStructure = $this->setConfiguration(TRUE);

		$eInvoice = $this->getInvoice($this->getSale($eStructure, '2026-12-15', vatRate: 0.0));

		foreach([[], ['2026-01-01' => TRUE]] as $history) {

			$this->setHistory($eStructure, $history);

			$eInvoice['mentionArticle293'] = TRUE;
			$this->assertDocuments(self::EXEMPT, $eInvoice, 'avec la mention, '.json_encode($history));

			$eInvoice['mentionArticle293'] = FALSE;
			$this->assertDocuments(self::LIABLE_ZERO, $eInvoice, 'témoin sans la mention, '.json_encode($history));

		}

	}

	/**
	 * Une livraison ou une prestation dans l'Union et une exportation n'ont pas de TVA, et leur vente a `hasVat` à FALSE : le
	 * vendeur reste un redevable, dont le numéro est exigé sur les deux premières (BR-IC-02, BR-AE-02).
	 */
	public function testAForeignSaleKeepsTheNumberOfTheSeller(): void {

		$cases = [
			'livraison dans l\'Union' => [\selling\Sale::INTRACOM, 'BE', 'BE0123456749', \selling\Item::GOOD, 'K 0', 'VATEX-EU-IC'],
			'prestation autoliquidée' => [\selling\Sale::INTRACOM, 'BE', 'BE0123456749', \selling\Item::SERVICE, 'AE 0', 'VATEX-EU-AE'],
			'exportation' => [\selling\Sale::EXTRACOM, 'CH', NULL, \selling\Item::GOOD, 'G 0', 'VATEX-EU-G'],
		];

		foreach($cases as $label => [$vatApplication, $country, $customerVatNumber, $nature, $category, $reason]) {

			$eStructure = $this->setConfiguration(TRUE);
			$eSale = $this->getSale($eStructure, '2026-12-15', $this->getCustomer($vatApplication, $country, $customerVatNumber), nature: $nature);

			$this->assertFalse($eSale['hasVat'], $label.' : la vente est sans TVA');

			$this->setConfiguration(FALSE);

			$this->assertDocuments([
				'lines' => [$category],
				'category' => $category,
				'vat' => 0.0,
				'reason' => $reason,
				'vatNumber' => self::VAT_NUMBER,
				'taxIdentifier' => NULL,
			], $this->getInvoice($eSale), $label);

		}

	}

	/** Le bon de livraison et le bon de commande lisent la vente elle-même : le numéro y est imprimé selon son régime. */
	public function testASaleDocumentPrintsTheNumberOfItsRegime(): void {

		foreach([[TRUE, self::VAT_NUMBER], [FALSE, NULL]] as [$hasVatBefore, $expected]) {

			$eStructure = $this->setConfiguration($hasVatBefore);
			$eSale = $this->getSale($eStructure, '2026-12-15');

			$this->setConfiguration($hasVatBefore === FALSE);

			$this->assertEquals($expected, $this->getPrintedVatNumber($eStructure, $eSale), 'vente enregistrée avec '.json_encode($hasVatBefore));

		}

	}

	/** Les trois documents d'une facture, et l'absence de tout motif qui empêcherait d'écrire son CII dans le PDF. */
	private function assertDocuments(array $expected, \selling\Invoice $eInvoice, string $label): void {

		$eStructure = $this->getStructure();

		$expectedUbl = $expected;

		// En dev, le bac à sable de la plateforme écrase le SIREN du vendeur dans l'UBL seul (`UblBuilderLib::resolveParties()`)
		if($expected['taxIdentifier'] !== NULL and PlatformLib::getSandboxAddresses() !== NULL) {
			$expectedUbl['taxIdentifier'] = self::SIREN_SANDBOX;
		}

		$this->assertEquals($expectedUbl, $this->readUbl(new UblBuilderLib($eStructure, $eInvoice)->build()), $label.' : UBL');

		$builder = new CiiBuilderLib($eStructure, $eInvoice);

		$this->assertEquals([], $builder->getMissing(), $label.' : rien ne manque au CII');
		$this->assertEquals($expected, $this->readCii($builder->build()), $label.' : CII');

		$this->assertEquals($expected['vatNumber'], $this->getPrintedVatNumber($eStructure, $eInvoice), $label.' : numéro de TVA du PDF');

	}

	private function readUbl(string $xml): array {

		$xpath = $this->parse($xml, [
			'cac' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonAggregateComponents-2',
			'cbc' => 'urn:oasis:names:specification:ubl:schema:xsd:CommonBasicComponents-2',
		]);

		$seller = '/*/cac:AccountingSupplierParty/cac:Party/cac:PartyTaxScheme';

		return [
			'lines' => $this->getCategories($xpath, '//cac:ClassifiedTaxCategory', 'cbc:ID', 'cbc:Percent'),
			'category' => implode(', ', $this->getCategories($xpath, '/*/cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory', 'cbc:ID', 'cbc:Percent')),
			'vat' => (float)$this->getValue($xpath, '/*/cac:TaxTotal/cac:TaxSubtotal/cbc:TaxAmount'),
			'reason' => $this->getValue($xpath, '/*/cac:TaxTotal/cac:TaxSubtotal/cac:TaxCategory/cbc:TaxExemptionReasonCode'),
			'vatNumber' => $this->getValue($xpath, $seller.'[cac:TaxScheme/cbc:ID="VAT"]/cbc:CompanyID'),
			'taxIdentifier' => $this->getValue($xpath, $seller.'[cac:TaxScheme/cbc:ID="FC"]/cbc:CompanyID'),
		];

	}

	private function readCii(string $xml): array {

		$xpath = $this->parse($xml, [
			'ram' => 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100',
		]);

		$tax = '//ram:ApplicableHeaderTradeSettlement/ram:ApplicableTradeTax';
		$seller = '//ram:SellerTradeParty/ram:SpecifiedTaxRegistration/ram:ID';

		return [
			'lines' => $this->getCategories($xpath, '//ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax', 'ram:CategoryCode', 'ram:RateApplicablePercent'),
			'category' => implode(', ', $this->getCategories($xpath, $tax, 'ram:CategoryCode', 'ram:RateApplicablePercent')),
			'vat' => (float)$this->getValue($xpath, $tax.'/ram:CalculatedAmount'),
			'reason' => $this->getValue($xpath, $tax.'/ram:ExemptionReasonCode'),
			'vatNumber' => $this->getValue($xpath, $seller.'[@schemeID="VA"]'),
			'taxIdentifier' => $this->getValue($xpath, $seller.'[@schemeID="FC"]'),
		];

	}

	private function parse(string $xml, array $namespaces): \DOMXPath {

		$document = new \DOMDocument();
		$this->assertTrue($document->loadXML($xml), 'le document est un XML bien formé');

		$xpath = new \DOMXPath($document);

		foreach($namespaces as $prefix => $namespace) {
			$xpath->registerNamespace($prefix, $namespace);
		}

		return $xpath;

	}

	/** Chaque catégorie de TVA trouvée, avec son taux : « S 5.5 ». */
	private function getCategories(\DOMXPath $xpath, string $query, string $code, string $rate): array {

		$categories = [];

		foreach($xpath->query($query) as $node) {
			$categories[] = $xpath->evaluate('string('.$code.')', $node).' '.(float)$xpath->evaluate('string('.$rate.')', $node);
		}

		return $categories;

	}

	private function getValue(\DOMXPath $xpath, string $query): ?string {
		return $xpath->query($query)->item(0)?->textContent;
	}

	private function getPrintedVatNumber(\structure\Structure $eStructure, \Element $e): ?string {

		\selling\PdfLib::fillVatNumber($e);

		$registrations = [];

		$this->assertEquals(0, $this->countQueries(function() use(&$registrations, $eStructure, $e) {
			$registrations = new \ReflectionMethod(\selling\PdfUi::class, 'getVendorRegistrations')->invoke(new \selling\PdfUi(), $eStructure, $e);
		}), 'l\'affichage ne lit pas la base');

		return $registrations['vatNumber'] ?? NULL;

	}

	/** Les deux mémos où la configuration de la structure en mémoire se pose, indexés par id de structure. */
	private static function getMemos(): array {

		return [
			\structure\Configuration::class => new \ReflectionProperty(\structure\ConfigurationLib::class, 'cachedByStructure'),
			\selling\Configuration::class => new \ReflectionProperty(\selling\ConfigurationLib::class, 'cachedByStructure'),
		];

	}

	/** Le réglage du jour de la structure, qui remplace le précédent. */
	private function setConfiguration(?bool $hasVat, ?string $vatNumber = self::VAT_NUMBER): \structure\Structure {

		$eStructure = $this->getStructure();

		$configurations = [
			\structure\Configuration::class => new \structure\Configuration([
				'structure' => $eStructure,
				'hasVat' => $hasVat,
				'vatNumber' => $vatNumber,
				'vatChargeability' => \structure\Configuration::CASH,
				'vatDebitsOption' => FALSE,
				'organicCertifier' => NULL,
			]),
			\selling\Configuration::class => new \selling\Configuration([
				'structure' => $eStructure,
				'documentItemDetails' => new \Set(0),
				'defaultElectronicAddress' => self::SIREN.'_STD',
				'invoiceLateFees' => 'Pénalités de retard au taux légal',
				'invoiceCollection' => 'Indemnité forfaitaire de 40 € pour frais de recouvrement',
				'invoiceDiscount' => 'Pas d\'escompte',
			]),
		];

		foreach(self::getMemos() as $class => $property) {
			$property->setValue(NULL, [self::STRUCTURE => $configurations[$class]] + $property->getValue());
		}

		return $eStructure;

	}

	/** Sans Lib ni build(), qui refuseraient un historique écrit pour une structure sans ligne en base. */
	private function setHistory(\structure\Structure $eStructure, array $history): void {

		\structure\ConfigurationHistory::model()->whereStructure($eStructure)->delete();

		foreach($history as $effectiveAt => $hasVat) {

			$eConfigurationHistory = new \structure\ConfigurationHistory([
				'structure' => $eStructure,
				'field' => 'hasVat',
				'value' => ['hasVat' => $hasVat],
				'effectiveAt' => $effectiveAt,
			]);

			\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

		}

	}

	private function getStructure(): \structure\Structure {

		return new \structure\Structure([
			'id' => self::STRUCTURE,
			'siret' => self::SIREN.'00012',
			'name' => 'Les Jardins du Coteau',
			'legalName' => 'EARL du Coteau',
			'legalStreet1' => '1 chemin du Coteau',
			'legalStreet2' => NULL,
			'legalPostcode' => '26400',
			'legalCity' => 'Crest',
			'legalCountry' => new \user\Country(['id' => 1, 'code' => 'FR']),
		]);

	}

	private function getCustomer(string $vatApplication = \selling\Sale::NORMAL, string $country = 'FR', ?string $vatNumber = NULL): \selling\Customer {

		return new \selling\Customer([
			'id' => 1,
			'name' => 'Épicerie du Marché',
			'legalName' => NULL,
			'siret' => '00000002600013',
			'vatNumber' => $vatNumber,
			'vatApplication' => $vatApplication,
			'electronicAddress' => '000000026',
			'invoiceStreet1' => '3 place du Marché',
			'invoiceStreet2' => NULL,
			'invoicePostcode' => '26400',
			'invoiceCity' => 'Crest',
			'invoiceCountry' => new \user\Country(['id' => 2, 'code' => $country]),
			'deliveryStreet1' => NULL,
			'deliveryStreet2' => NULL,
			'deliveryPostcode' => NULL,
			'deliveryCity' => NULL,
			'deliveryCountry' => new \user\Country(['id' => 2, 'code' => $country]),
		]);

	}

	/**
	 * Une vente de 4 × 4,00 € HT, enregistrée sous le réglage du moment : `fillVat()` écrit son régime, et sa ligne en suit
	 * le taux et la catégorie. `$sign` à -1 en fait l'avoir.
	 */
	private function getSale(\structure\Structure $eStructure, string $deliveredAt, \selling\Customer $eCustomer = new \selling\Customer(), int $sign = 1, string $nature = \selling\Item::GOOD, float $vatRate = 5.5): \selling\Sale {

		$eSale = new \selling\Sale([
			'id' => 1,
			'structure' => $eStructure,
			'customer' => $eCustomer->empty() ? $this->getCustomer() : $eCustomer,
			'profile' => \selling\Sale::SALE,
			'taxes' => \selling\Sale::EXCLUDING,
			'vatApplication' => \selling\Sale::NORMAL,
			'deliveredAt' => $deliveredAt,
			'pass' => new \pass\Pass(),
			'duplicateOf' => new \selling\Sale(),
		]);

		\selling\SaleLib::fillVat($eSale);

		$eItem = new \selling\Item([
			'id' => 11,
			'sale' => $eSale,
			'nature' => $nature,
			'name' => 'Carottes',
			'reference' => NULL,
			'organic' => \selling\Item::NO,
			'unit' => new \product\Unit(['id' => 1, 'fqn' => 'kg']),
			'number' => $sign * 4.0,
			'packaging' => NULL,
			'unitPrice' => 4.0,
			'unitPriceInitial' => NULL,
			'netPriceExcludingVat' => $sign * 16.0,
			'vatRate' => $eSale['hasVat'] ? $vatRate : 0.0,
		]);

		if($eSale['hasVat'] === FALSE) {
			$eItem['vatCode'] = $eItem->calcVatCodeWithoutVat();
		} else {
			$eItem['vatCode'] = ($vatRate === 0.0) ? \selling\Item::E : \selling\Item::S;
		}

		$eSale['priceExcludingVat'] = $eItem['netPriceExcludingVat'];
		$eSale['vat'] = round($eItem['netPriceExcludingVat'] * $eItem['vatRate'] / 100, 2);

		$eSale['cItem'] = new \Collection([11 => $eItem]);

		return $eSale;

	}

	/** La facture de la vente, émise en janvier, avec les montants de sa ligne. */
	private function getInvoice(\selling\Sale $eSale): \selling\Invoice {

		$eItem = $eSale['cItem']->first();

		$priceExcludingVat = $eItem['netPriceExcludingVat'];
		$vat = round($priceExcludingVat * $eItem['vatRate'] / 100, 2);

		return new \selling\Invoice([
			'id' => 1,
			'number' => 'F2027-0001',
			'date' => '2027-01-05',
			'dueDate' => '2027-02-04',
			'paidAt' => NULL,
			'structure' => $eSale['structure'],
			'customer' => $eSale['customer'],
			'customerElectronicAddress' => '000000026_ACHATS',
			'structureElectronicAddress' => NULL,
			'profile' => \selling\Invoice::FINAL,
			'nature' => \selling\Invoice::GOOD,
			'taxes' => \selling\Invoice::EXCLUDING,
			'paymentStatus' => \selling\Invoice::NOT_PAID,
			'paymentDepositAmount' => NULL,
			'paymentAmount' => NULL,
			'deposits' => [],
			'sales' => [],
			'creditNoteOf' => new \selling\Invoice(),
			'organic' => FALSE,
			'conversion' => FALSE,
			'mentionArticle293' => FALSE,
			'mentionCashChargeability' => FALSE,
			'mentionDebitsOption' => FALSE,
			'hasVat' => $eSale['hasVat'],
			'priceExcludingVat' => $priceExcludingVat,
			'vat' => $vat,
			'priceIncludingVat' => $priceExcludingVat + $vat,
			'netPriceIncludingVat' => $priceExcludingVat + $vat,
			'vatByRate' => [['vatRate' => $eItem['vatRate'], 'amount' => $priceExcludingVat, 'vat' => $vat]],
			'cSale' => new \Collection([1 => $eSale]),
			'cPayment' => new \Collection(),
		]);

	}

}
?>
