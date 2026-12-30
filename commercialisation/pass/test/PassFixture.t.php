<?php
namespace pass;

/**
 * Décor des tests d'abonnement : la structure du décor du catalogue, deux produits du contenu à 2,70 € et 4,00 €
 * aux particuliers, une offre à rythme, une offre à liste de dates et un nombre de livraisons, et la souscription
 * d'un client par `PassLib::subscribe()`, comme le panneau « Ajouter un abonné ».
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 */
abstract class PassFixtureTest extends ConsoleFixtureTest {

	// Les champs que chaque ligne du panneau de règlement envoie, rangés par position
	const FIELDS = ['payment', 'method', 'status', 'amountIncludingVat', 'paidAt'];

	// Les fichiers des factures que le test génère par leur écran ou par l'API (`postInvoice()`, `postInvoiceByApi()`)
	private array $documents = [];

	private ?array $cardStructuresBefore;
	private bool $isAccrualRegisterClosedBefore;

	protected function getTransactionModel(): \ModuleModel {
		return new PassModel();
	}

	/**
	 * Une facture que le produit génère pendant un test garde son état, son numéro et generationAt. Seul son PDF devient
	 * une page blanche : son rendu passerait par www.dev, qui ne voit pas la transaction du test. Un test qui jugerait le
	 * PDF lui-même appelle d'abord `\main\PdfLib::setBlank(FALSE)`.
	 *
	 * Le package, ouvert partout, est fermé hors de `runOpen()` : une passe ne parcourt que la structure du décor, et un cas
	 * compare un écran avec et sans les abonnements. La carte s'y enregistre partout : la liste du produit
	 * (`PassSetting::$cardStructures`) est à `CardClosed`. L'engagement, que tiennent les exercices du décor, n'y ferme pas les
	 * ventes (`PassSetting::$isAccrualRegisterClosed`) : `SellAnyAccounting`, `SaleLock` et `SaleLockUnread` remettent la règle.
	 */
	public function setUp(): void {

		parent::setUp();

		PassSetting::$structures = [];
		$this->cardStructuresBefore = PassSetting::$cardStructures;
		PassSetting::$cardStructures = NULL;
		$this->isAccrualRegisterClosedBefore = PassSetting::$isAccrualRegisterClosed;
		PassSetting::$isAccrualRegisterClosed = FALSE;
		\main\PdfLib::setBlank(TRUE);

	}

	public function tearDown(): void {

		PassSetting::$structures = NULL;
		PassSetting::$cardStructures = $this->cardStructuresBefore;
		PassSetting::$isAccrualRegisterClosed = $this->isAccrualRegisterClosedBefore;
		\main\PdfLib::setBlank(FALSE);

		// Écrits dans le stockage, que l'annulation de la transaction ne vide pas
		foreach(array_unique($this->documents) as $hash) {
			\media\MediaSetting::$mediaDriver->delete(new \media\PdfContentUi()->getBasenameByHash($hash));
		}

		$this->documents = [];

		// Les réglages de la structure se gardent par processus, au-delà de la transaction
		\selling\ConfigurationLib::forget($this->eStructure);
		\payment\ConfigurationLib::forget($this->eStructure);

		parent::tearDown();

	}

	// Les coordonnées bancaires que les factures de la structure portent, dans la forme que l'éditeur enregistre, ou aucune
	protected function setTransferAccount(?string $html): void {
		\selling\ConfigurationLib::updateProperty($this->eStructure, 'paymentMode', ($html === NULL) ? NULL : new \editor\XmlLib()->fromHtml('<p>'.$html.'</p>'));
	}

	/**
	 * La fonctionnalité Abonnements de la structure du décor, que la souscription et l'ajout d'un abonné exigent
	 * (`Structure::acceptContracts()`). Écrite sans build() : l'interrupteur refuse une structure où le package est fermé
	 * (`Feature::hasContracts.open`), et d'éteindre les abonnements tant qu'un abonnement court,
	 * refus qui ne sont pas le sujet ; la transaction de la méthode la défait.
	 */
	protected function setContracts(bool $value = TRUE): void {

		// Ordre des verrous : la création d'un client verrouille la configuration de la structure
		// (`ConfigurationLib::getNextDocumentCustomers()`), à prendre avant la fonctionnalité, sans quoi deux tests s'interbloquent
		$this->getCustomer();

		$eFeature = \structure\FeatureLib::readByStructure($this->eStructure);
		$eFeature['hasContracts'] = $value;
		\structure\FeatureLib::update($eFeature, ['hasContracts']);

	}

	protected function getProductContent(): \product\Product {

		return $this->once('product-content', fn() => $this->createProduct('Salade du décor', [
			'privatePrice' => 4.0,
			'vat' => $this->getVat(20.0),
		]));

	}

	/**
	 * Une offre construite comme le tunnel la poste. `$input` l'emporte sur l'offre à rythme par défaut : six
	 * livraisons le mardi chaque semaine, 30 €, une courgette et deux salades par livraison.
	 */
	protected function createOffer(array $input = [], ?array $numbers = NULL): Offer {

		$eProduct = $this->getProduct();
		$eProductContent = $this->getProductContent();

		$numbers ??= [
			$eProduct['id'] => 1,
			$eProductContent['id'] => 2,
		];

		$eOffer = new Offer([
			'structure' => $this->eStructure,
		]);

		$fw = new \FailWatch();

		$eOffer->build(OfferLib::getPropertiesCreate(), $input + [
			'name' => 'Panier du décor',
			'type' => Offer::DATES,
			'deliveries' => 6,
			'frequency' => Offer::W1,
			'weekday' => 2,
			'dates' => NULL,
			'price' => 30.0,
			'paymentMode' => Offer::SUBSCRIPTION,
		], new \PropertyList('create'));

		$eOffer['cOfferProduct'] = OfferLib::buildProducts($eOffer, array_keys($numbers), $numbers);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Offre refusée : '.json_encode($fw->get())));

		OfferLib::create($eOffer);

		return $this->loadOffer($eOffer);

	}

	protected function loadOffer(Offer $eOffer): Offer {

		$eOffer = OfferLib::getById($eOffer['id']);
		$eOffer['cOfferProduct'] = OfferProduct::model()
			->select(OfferProduct::getSelection())
			->whereOffer($eOffer)
			->getCollection(index: 'id');

		return $eOffer;

	}

	/** Un second client à abonner, sans compte : celui du décor du catalogue est un point de vente, qui ne s'abonne pas. */
	#[\Override]
	protected function getCustomerOther(): \selling\Customer {

		return $this->once('customer-individual-other', function() {

			$eCustomer = new \selling\Customer([
				'structure' => $this->eStructure,
				'type' => \selling\Customer::PRIVATE,
				'destination' => \selling\Customer::INDIVIDUAL,
				// Son prénom et son nom viennent après ceux du premier client, qu'il suit dans toute liste, triée par nom affiché ou
				// par nom de famille
				'firstName' => 'Nadine',
				'lastName' => 'Voisin du décor',
				'email' => 'pass-fixture-other-'.uniqid().'@example.org',
				'invoiceCountry' => \user\CountryLib::getByCode('FR'),
				'deliveryCountry' => \user\CountryLib::getByCode('FR'),
			]);

			\selling\CustomerLib::create($eCustomer);

			return \selling\CustomerLib::getById($eCustomer['id']);

		});

	}

	protected function getCustomerCollective(): \selling\Customer {
		return parent::getCustomerOther();
	}

	// Une autre cliente, fictive, en `example.org`
	protected function createUserOther(): \user\User {

		$eUser = new \user\User([
			'type' => \user\User::PRIVATE,
			'firstName' => 'Autre',
			'lastName' => 'Cliente',
			'email' => 'pass-other-'.uniqid().'@example.org',
			'visibility' => \user\User::PRIVATE,
			'roleCustomer' => TRUE,
		]);

		\user\UserLib::create($eUser);

		return \user\UserLib::getById($eUser['id']);

	}

	/**
	 * La souscription du client du décor, comme le panneau « Ajouter un abonné » la poste. Réglée, elle reçoit ensuite les
	 * factures du décor (`invoicePaid()`), que le produit ne crée pas ; `$invoiced` à FALSE la laisse telle qu'il l'écrit.
	 */
	protected function subscribe(Offer $eOffer, array $input = [], \selling\Customer $eCustomer = new \selling\Customer(), \selling\Customer $eCustomerSubscribed = new \selling\Customer(), bool $invoiced = TRUE): Pass {

		if($eCustomer->empty()) {
			$eCustomer = $this->getCustomer();
		}

		$starts = OfferLib::getStarts($eOffer);

		$ePass = new Pass([
			'structure' => $this->eStructure,
			'offer' => $eOffer,
		]);

		$fw = new \FailWatch();

		$ePass->build(PassLib::getPropertiesCreate(), $input + [
			'customer' => $eCustomer['id'],
			'startAt' => $starts[0] ?? NULL,
			'price' => $eOffer['price'],
		], new \PropertyList('create'));

		PassLib::buildPayment($ePass, $input);

		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Souscription refusée : '.json_encode($fw->get())));

		// Sans build() : l'étape `private` de `Pass::customer` refuserait ce client, professionnel ou point de vente
		if($eCustomerSubscribed->notEmpty()) {
			$ePass['customer'] = $eCustomerSubscribed;
		}

		if($invoiced) {
			self::runDepositsWithoutPdf($this->eStructure, fn() => PassLib::subscribe($ePass));
		} else {
			PassLib::subscribe($ePass);
		}

		return PassLib::getById($ePass['id']);

	}

	/**
	 * La souscription du client professionnel du décor (`getCustomerPro()`), dont la vente est hors taxes. L'étape `private`
	 * de `Pass::customer` la refuse tant que l'abonnement n'est pas ouvert aux professionnels : la souscription se construit
	 * pour le client particulier, puis passe au client professionnel sans build(), pour éprouver ce que ses avoirs et leurs
	 * factures écrivent.
	 */
	protected function subscribePro(Offer $eOffer, array $input = []): Pass {
		return $this->subscribe($eOffer, $input, eCustomerSubscribed: $this->getCustomerPro());
	}

	// Un règlement noté à l'ajout, par le premier mode que le panneau propose, à la date donnée
	protected function getPaid(string $paidAt): array {

		$cMethod = \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer());

		return [
			'method' => $cMethod->first()['id'],
			'paidAt' => $paidAt,
		];

	}

	// Le remboursement que « Résilier » ou « Noter le remboursement » poste : le mode, la date, et `$amount`, annoncé en centimes
	protected function getRefundPosted(float $amount): array {
		return $this->getPaid(\Clock::date()) + ['amount' => (string)(int)round($amount * 100)];
	}

	protected function getDeliveries(Pass $ePass): \Collection {

		return Delivery::model()
			->select(Delivery::getSelection() + ['pass' => Pass::getSelection()])
			->wherePass($ePass)
			->sort(['position' => SORT_ASC])
			->getCollection();

	}

	/**
	 * L'échéancier que la fiche et le client lisent (`PaymentLib::fill()`) : le montant de chaque échéance encore demandée,
	 * et si le reçu de la souscription la couvre.
	 *
	 * @return list<array{0: float, 1: bool}>
	 */
	protected function readPayments(Pass $ePass): array {

		$ePassRead = PassLib::getById($ePass['id']);

		PaymentLib::fill($ePassRead);

		return $ePassRead['cPayment']->makeArray(fn(Payment $ePayment) => [$ePayment['amount'], $ePayment['paid']]);

	}

	/**
	 * Le montant des échéances écrites en base, lues ou non par la fiche.
	 *
	 * @return list<float>
	 */
	protected function readPaymentsWritten(Pass $ePass): array {
		return array_values(PaymentLib::getByPass($ePass)->getColumn('amount'));
	}

	// Le dernier règlement noté sur la souscription, supprimé comme un rapprochement défait
	protected function deleteLastPayment(Pass $ePass): void {

		\payment\PaymentLib::delete(\payment\Payment::model()
			->select(\payment\Payment::getSelection())
			->whereSale($ePass['sale'])
			->sort(['id' => SORT_DESC])
			->get());

	}

	protected function getItems(\selling\Sale $eSale): \Collection {

		return \selling\Item::model()
			->select(['name', 'price', 'netPriceIncludingVat', 'netPriceExcludingVat', 'number', 'vatRate', 'product', 'profile'])
			->whereSale($eSale)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	/**
	 * La facture passée à l'état généré sans construire son PDF, que les tests ne lisent pas : ce qu'écrit
	 * `\selling\InvoiceLib::generate()`, forme de `accounting/preaccounting/test/FecFixture.t.php`. La finale ne reprend
	 * qu'un acompte généré. Publique et statique pour les tests d'abonnement qui n'héritent pas de ce décor
	 * (`PassScheduleTest`).
	 */
	public static function setGenerated(\selling\Invoice $eInvoice): void {

		\selling\InvoiceLib::associateDocument($eInvoice);

		$eInvoice['oldStatus'] = $eInvoice['status'];
		$eInvoice['status'] = \selling\Invoice::GENERATED;
		$eInvoice['generation'] = \selling\Invoice::SUCCESS;
		$eInvoice['generationAt'] = \Clock::datetime();

		\selling\InvoiceLib::update($eInvoice, ['status', 'generation', 'generationAt']);

	}

	/**
	 * Un geste qui règle des souscriptions, puis les factures du décor sur celles qu'il a réglées (`invoicePaid()`) : le
	 * produit n'en crée aucune. Un test qui juge ce que le règlement écrit lui-même joue le geste sans cette méthode.
	 */
	public static function runDepositsWithoutPdf(\structure\Structure $eStructure, \Closure $gesture): mixed {

		$getPaid = fn(): array => \payment\Payment::model()
			->select(['id', 'sale'])
			->whereStructure($eStructure)
			->whereSource(\payment\Payment::SALE)
			->whereStatus(\payment\Payment::PAID)
			->whereAmountIncludingVat('>', 0.0)
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'id')
			->getArrayCopy();

		$paidBefore = $getPaid();

		$result = $gesture();

		$sales = [];

		foreach(array_diff_key($getPaid(), $paidBefore) as $ePayment) {
			$sales[$ePayment['sale']['id']] = $ePayment['sale'];
		}

		foreach($sales as $eSale) {
			self::invoicePaid($eSale);
		}

		return $result;

	}

	/**
	 * Les factures d'une souscription réglée, que les tests d'abonnement attendent toutes faites : l'acompte de chacun de
	 * ses règlements tant qu'elle n'est pas réglée en entier, puis la facture de l'abonnement (`createInvoices()`), datée du
	 * règlement qui la solde ou de la dernière facture de la structure. Le producteur ne crée plus d'acompte d'abonnement :
	 * ceux-ci sont ceux que portent les abonnements réglés avant le 2026-12-24.
	 *
	 * Sans effet sur une vente qui n'est pas une souscription, réglée par la cagnotte, déjà facturée ou reprise en
	 * comptabilité, ou dont l'abonnement est résilié, ni quand le produit refuse sa facture, un acompte en attente par
	 * exemple : `generateDeposits()` le génère, puis la crée.
	 */
	public static function invoicePaid(\selling\Sale $eSale): void {

		$ePass = PassLib::getBySale($eSale);

		if($ePass->empty()) {
			return;
		}

		$ePass = PassLib::getById($ePass['id']);
		$eSaleRead = \selling\SaleLib::getById($eSale['id']);

		if(
			$eSaleRead->isPassSubscription() === FALSE or
			$eSaleRead['invoice']->notEmpty() or
			$eSaleRead['accountingHash'] !== NULL or
			$ePass['offer']->isWallet() or
			$ePass['status'] === Pass::CANCELED
		) {
			return;
		}

		switch($eSaleRead['paymentStatus']) {

			case \selling\Sale::PARTIAL_PAID :
				self::createDeposits($eSaleRead);
				break;

			case \selling\Sale::PAID :
			case \selling\Sale::OVERPAID :

				if(
					PassLib::getInvoiceRefusal($eSaleRead) === NULL and
					PassLib::hasDepositWaiting($eSaleRead) === FALSE and
					\payment\TerminalLib::isSentByElement($eSaleRead) === FALSE
				) {
					self::createInvoices($eSaleRead, self::getInvoiceDate($eSaleRead, $eSaleRead['paidAt'] ?? \Clock::date()));
				}

				break;

		}

	}

	/**
	 * L'acompte de chaque règlement payé que la souscription n'a pas encore facturé, daté de ce règlement ou de la dernière
	 * facture de la structure. Généré sans son PDF, sauf avec `$generated` à FALSE, qui le laisse en attente.
	 */
	public static function createDeposits(\selling\Sale $eSale, bool $generated = TRUE): void {

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$cPayment = \payment\Payment::model()
			->select(['id', 'source', 'status', 'amountIncludingVat', 'paidAt', 'accountingHash'])
			->whereSale($eSale)
			->whereSource(\payment\Payment::SALE)
			->whereStatus(\payment\Payment::PAID)
			->whereAccountingHash(NULL)
			->sort(['paidAt' => SORT_ASC, 'id' => SORT_ASC])
			->getCollection();

		foreach($cPayment as $ePayment) {

			if($ePayment->acceptDeposit() === FALSE) {
				continue;
			}

			$eInvoice = \selling\InvoiceLib::getNew(\structure\StructureLib::getById($eSale['structure']['id']), \selling\Invoice::DEPOSIT)->merge([
				'customer' => \selling\CustomerLib::getById($eSale['customer']['id']),
				'generation' => \selling\Invoice::WAITING,
				'depositSale' => $eSale,
				'depositPayment' => $ePayment,
			]);

			$fw = new \FailWatch();

			$eInvoice->build(array_values(array_diff(\selling\InvoiceLib::getPropertiesCreate()($eInvoice), ['header', 'footer'])), [
				'date' => self::getInvoiceDate($eSale, $ePayment['paidAt']),
				'status' => \selling\Invoice::CONFIRMED,
			]);

			$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Acompte du décor refusé : '.json_encode($fw->get())));

			\selling\InvoiceLib::create($eInvoice);

			if($generated) {
				self::setGenerated(\selling\InvoiceLib::getById($eInvoice['id'], \selling\Invoice::getSelection()));
			}

		}

	}

	/**
	 * La facture de l'abonnement, puis la facture d'avoir de chacun de ses avoirs qui n'en a pas : celles que le producteur
	 * crée une par une depuis `/selling/invoice:create`, avec les refus et l'échéance de cet écran, datées du jour ou de
	 * `$date`. Elles attendent leur génération, comme celles que la résiliation laisse à la passe : un test qui les lit
	 * générées appelle `setGenerated()`. La création par l'écran lui-même est `postInvoice()`.
	 */
	public static function createInvoices(\selling\Sale $eSale, ?string $date = NULL): void {

		$date ??= \Clock::date();

		self::createInvoiceAt($eSale, $date);

		foreach(PaymentLib::getCreditNotes($eSale) as $eSaleCredit) {
			if($eSaleCredit['invoice']->empty()) {
				self::createInvoiceAt($eSaleCredit, $date);
			}
		}

	}

	private static function createInvoiceAt(\selling\Sale $eSale, string $date): void {

		$eInvoice = self::buildInvoiceAt($eSale, $date);

		$fw = new \FailWatch();

		\selling\InvoiceLib::create($eInvoice);

		self::validateInvoice($fw);

	}

	// La même facture, acceptée et pas encore écrite
	protected static function buildInvoiceAt(\selling\Sale $eSale, string $date): \selling\Invoice {

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$eInvoice = \selling\InvoiceLib::getNew(\structure\StructureLib::getById($eSale['structure']['id']), \selling\Invoice::FINAL)->merge([
			'customer' => \selling\CustomerLib::getById($eSale['customer']['id']),
			'generation' => \selling\Invoice::WAITING,
		]);

		if($eSale->isPassCreditNote()) {
			$dueAt = NULL;
		} else if($eSale->isPassSubscription()) {
			$dueAt = PaymentLib::getFinalDueAt($eSale['pass'], $eSale) ?? $date;
		} else {
			$dueAt = $date;
		}

		$fw = new \FailWatch();

		$eInvoice->build(array_values(array_diff(\selling\InvoiceLib::getPropertiesCreate()($eInvoice), ['paymentCondition', 'header', 'footer'])), [
			'sales' => [$eSale['id']],
			'date' => $date,
			'dueDate' => $dueAt,
			'status' => \selling\Invoice::CONFIRMED,
		], new \PropertyList('create'));

		// Les conditions de la configuration demandent un paiement, que l'écran ne propose pas sur un avoir
		if($eSale->isPassCreditNote()) {
			$eInvoice['paymentCondition'] = NULL;
		}

		self::validateInvoice($fw);

		return $eInvoice;

	}

	private static function validateInvoice(\FailWatch $fw): void {
		$fw->validate(onKo: fn(\FailWatch $fw) => throw new \Exception('Facture du décor refusée : '.json_encode($fw->get())));
	}

	/**
	 * La facture électronique d'une facture, comme la plateforme l'écrit à son premier envoi (`RefundCashedFixtureTest::send()`),
	 * posée synchronisée : la liste des ventes ne la redemande pas à la plateforme.
	 */
	protected function sendToPlatform(\selling\Invoice $eInvoice): \invoicing\Invoicing {

		// Sans build() : la facture électronique vient de la réponse de la plateforme, qu'aucun formulaire ne poste
		$eInvoicing = new \invoicing\Invoicing([
			'partnerId' => 990000000 + mt_rand(1000, 9999999),
			'partner' => 1,
			'direction' => \invoicing\Invoicing::OUT,
			'processingRule' => \invoicing\InvoicingSetting::PROCESSING_RULE_B2B,
			'profile' => \invoicing\Invoicing::FINAL,
			'number' => $eInvoice['number'],
			'type' => 380,
			'date' => $eInvoice['date'],
			'status' => \invoicing\Invoicing::SYNCHRONIZED,
			'seller' => new \thirdParty\ThirdParty(),
			'buyer' => new \thirdParty\ThirdParty(),
			'invoice' => $eInvoice,
			'priceExcludingVat' => $eInvoice['priceExcludingVat'],
			'priceIncludingVat' => $eInvoice['priceIncludingVat'],
			'netPriceIncludingVat' => $eInvoice['priceIncludingVat'],
			'amountDueForPayment' => $eInvoice['priceIncludingVat'],
			'hasVat' => $eInvoice['hasVat'],
			'vat' => $eInvoice['vat'],
			'pdpStatus' => \invoicing\InvoicingSetting::STATUS_RECEIVED,
			'createdAt' => \Clock::datetime(),
		]);

		// La création lie la facture à sa facture électronique (`\selling\InvoiceLib::associateInvoicing()`)
		\invoicing\InvoicingLib::create($eInvoicing);

		return $eInvoicing;

	}

	/**
	 * La carte du client sur un abonnement facturé, pour éprouver le débit d'une carte déjà enregistrée. Écrite sans
	 * `PassLib::saveCard()` : le produit refuse cet état tant que ce débit s'écrit sur la vente et non sur la facture
	 * (`Pass::acceptCard()`, `\selling\InvoiceLib::create()`). Ce refus levé, les décors reviennent à `saveCard()`.
	 */
	protected function putCardInvoiced(Pass $ePass, ?string $externalId = NULL): void {

		Pass::model()->update($ePass, [
			'cardExternalId' => $externalId ?? 'seti_carte'.$ePass['id'],
			'cardConsentAt' => \Clock::datetime(),
			'cardStoppedAt' => NULL,
		]);

	}

	// L'écran de création de la facture d'une vente, ou de la facture d'avoir d'un avoir
	protected function openInvoice(\selling\Sale $eSale): \Action {

		$eSale = \selling\SaleLib::getById($eSale['id']);

		return $this->runOpen(fn() => $this->runPage('selling/invoice', 'create', 'GET', ['customer' => (string)$eSale['customer']['id'], 'sale' => (string)$eSale['id']]));

	}

	/**
	 * La facture d'une vente, ou la facture d'avoir d'un avoir, telle que son écran la poste (`/selling/invoice:doCreate`),
	 * `$input` l'emportant sur ses champs : datée du jour et à régler ce jour, l'avoir sans échéance. Elle se génère aussitôt.
	 */
	protected function postInvoice(\selling\Sale $eSale, array $input = []): \Action {

		$eSale = \selling\SaleLib::getById($eSale['id']);

		$action = $this->runOpen(fn() => $this->runPage('selling/invoice', 'doCreate', 'POST', $input + [
			'customer' => (string)$eSale['customer']['id'],
			'sales' => [(string)$eSale['id']],
			'date' => \Clock::date(),
			'dueDate' => $eSale->isCreditNote() ? '' : \Clock::date(),
			'paymentCondition' => '',
			'header' => '',
			'footer' => '',
			'status' => \selling\Invoice::CONFIRMED,
		]));

		$this->keepDocument($eSale);

		return $action;

	}

	/**
	 * La même facture créée par l'API, `$body` l'emportant sur ses champs.
	 *
	 * @return array{0: int, 1: list<string>} Le statut, puis le code de chaque refus
	 */
	protected function postInvoiceByApi(\selling\Sale $eSale, array $body = []): array {

		$eSale = \selling\SaleLib::getById($eSale['id']);
		$eUserOnline = \user\ConnectionLib::getOnline();

		try {
			$response = $this->callApi('POST', 'invoice', body: $body + [
				'customer' => $eSale['customer']['id'],
				'sales' => [$eSale['id']],
				'date' => \Clock::date(),
				'dueDate' => $eSale->isCreditNote() ? NULL : \Clock::date(),
				'paymentCondition' => NULL,
				'header' => NULL,
				'footer' => NULL,
				'status' => \selling\Invoice::CONFIRMED,
			]);
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
			\structure\MemberLib::clearCache();
		}

		$this->keepDocument($eSale);

		return [$response['status'], ($response['status'] === 201) ? [] : array_column($response['body'], 'code')];

	}

	/** La facture d'une vente ou d'un avoir, que son écran crée (`postInvoice()`) avant de mener à sa page. */
	protected function assertInvoiced(\selling\Sale $eSale, string $label, array $input = []): \selling\Invoice {

		$action = $this->postInvoice($eSale, $input);
		$eInvoice = \selling\SaleLib::getById($eSale['id'])['invoice'];

		if($eInvoice->empty()) {
			throw new \Exception($label.', refusée : '.json_encode($this->describeAction($action)));
		}

		$this->assertEquals([\RedirectAction::class, 'facture/'.$eInvoice['id'].'?success=selling\\Invoice::created', 'HTTP/1.1 301 Moved Permanently'], $this->describeAction($action), $label);

		return \selling\InvoiceLib::getById($eInvoice['id'], \selling\Invoice::getSelection());

	}

	// Le fichier de la facture que cette vente vient de recevoir, à retirer du stockage au `tearDown()`
	private function keepDocument(\selling\Sale $eSale): void {

		$eInvoice = \selling\SaleLib::getById($eSale['id'])['invoice'];

		if($eInvoice->empty()) {
			return;
		}

		$ePdfContent = \selling\InvoiceLib::getById($eInvoice['id'], ['content' => ['hash']])['content'];

		if($ePdfContent->notEmpty()) {
			$this->documents[] = $ePdfContent['hash'];
		}

	}

	/**
	 * Le premier acompte rendu par son avoir, au moyen de son règlement, l'abonnement continuant. Aucun geste ne l'écrit,
	 * « Résilier » rendant tous les acomptes ensemble : le cas se lit sur un abonnement qui a déjà un tel avoir.
	 */
	protected function creditFirstDeposit(Pass $ePass): void {

		$selection = \selling\Invoice::getSelection();
		$selection['depositPayment'] = ['method' => ['fqn', 'name']];

		$eInvoiceDeposit = \selling\Invoice::model()
			->select($selection)
			->whereDepositSale($ePass['sale'])
			->whereCreditNoteOf(NULL)
			->sort(['id' => SORT_ASC])
			->get();

		\selling\InvoiceLib::createDepositCreditNote($eInvoiceDeposit, new \payment\Payment([
			'method' => $eInvoiceDeposit['depositPayment']['method'],
			'paidAt' => \Clock::date(),
		]), \Clock::date());

	}

	// « Résilier » sans livraison prise, ce que le client a réglé rendu le jour même : chaque acompte a son avoir
	protected function cancelUndelivered(Pass $ePass): void {

		$this->assertTrue(PassLib::cancel(new Pass(['id' => $ePass['id'], 'canceledReason' => NULL, 'cancelEnd' => 0]), new \payment\Payment([
			'method' => \payment\MethodLib::getForManualPayment($this->eStructure, new \selling\Customer())->first(),
			'paidAt' => \Clock::date(),
		])), 'décor : résilié sans livraison prise');

	}

	private static function getInvoiceDate(\selling\Sale $eSale, string $paidAt): string {
		return max($paidAt, \selling\InvoiceLib::getLastDate($eSale['structure']) ?? $paidAt);
	}

	/**
	 * Ce que fait la passe des factures pour les acomptes en attente d'une vente (`\selling\InvoiceLib::generateWaiting()`),
	 * sans construire leur PDF, puis les factures du décor qui manquent à la vente (`invoicePaid()`).
	 */
	protected function generateDeposits(\selling\Sale $eSale): void {

		$cInvoice = \selling\Invoice::model()
			->select(\selling\Invoice::getSelection())
			->whereDepositSale($eSale)
			->whereStatus(\selling\Invoice::CONFIRMED)
			->whereGeneration(\selling\Invoice::WAITING)
			->getCollection();

		foreach($cInvoice as $eInvoice) {
			self::setGenerated($eInvoice);
		}

		self::invoicePaid($eSale);

	}

	/**
	 * Joue `$run` avec l'adresse du client dans la liste de dev et les requêtes HTTP fermées : l'e-mail s'enregistre sans
	 * sortir de la machine. Seul l'avertissement que la fermeture fait lever est retenu : tout autre, un interblocage par
	 * exemple, va au gestionnaire du lanceur, qui fait rougir le cas en le nommant. Une adresse hors de la liste ne
	 * s'enregistre pas (`\main\MailLib::send()`).
	 */
	protected function runListened(string $email, \Closure $run): void {

		$devSendOnly = \mail\MailSetting::$devSendOnly;

		\mail\MailSetting::$devSendOnly = [$email];
		\util\CurlLib::setLocked(TRUE);

		$previous = set_error_handler(function(int $code, string $message, string $file, int $line) use(&$previous) {

			if(str_contains($message, 'HTTP requests are locked')) {
				return TRUE;
			}

			return ($previous === NULL) ? FALSE : $previous($code, $message, $file, $line);

		});

		try {
			$run();
		} finally {
			restore_error_handler();
			\util\CurlLib::setLocked(FALSE);
			\mail\MailSetting::$devSendOnly = $devSendOnly;
		}

	}

	/**
	 * Un membre du décor qui n'administre pas la structure, passé au rôle salarié (vente et planning) et connecté le
	 * temps de `$run`. Le décor n'a pas de salarié : son rôle s'écrit sans `MemberLib::update()`, qui exige
	 * l'administrateur connecté et n'est pas le sujet, et la transaction de la méthode le défait.
	 */
	protected function runAsSeller(\Closure $run): void {

		$eRole = \structure\Role::model()
			->select('id')
			->whereStructure($this->eStructure)
			->whereAdmin(FALSE)
			->whereSelling(TRUE)
			->wherePlanning(\structure\Role::FULL)
			->get();

		$this->assertTrue($eRole->notEmpty(), 'décor : la structure a un rôle salarié');

		$this->runAsRole($eRole, $run);

	}

	// Le même membre, passé au rôle `$eRole`
	protected function runAsRole(\structure\Role $eRole, \Closure $run): void {

		$eUser = \user\User::model()->select(\user\User::getSelection())->whereEmail('decor.f1.planning@example.org')->get();

		\structure\Member::model()
			->whereStructure($this->eStructure)
			->whereUser($eUser)
			->update(['role' => $eRole]);

		$eUserOnline = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($eUser);
		\structure\MemberLib::clearCache();

		try {
			$run();
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
			\structure\MemberLib::clearCache();
		}

	}

	/**
	 * Un compte qui n'est pas membre de la structure, connecté le temps de `$run`. La catégorie d'une structure est retenue
	 * par processus (`Structure::producerType()`), hors de la transaction : elle s'oublie avant comme après.
	 */
	protected function runAsReader(\Closure $run): void {

		$producerType = new \ReflectionProperty(\structure\Structure::class, 'producerType');
		$eUserOnline = \user\ConnectionLib::getOnline();

		\user\ConnectionLib::setOnline($this->getUser());
		\structure\MemberLib::clearCache();
		$producerType->setValue(NULL, []);

		try {
			$run();
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
			\structure\MemberLib::clearCache();
			$producerType->setValue(NULL, []);
		}

	}

	// Une route jouée sur la structure du décor ouverte au package, la liste remise ensuite
	protected function runOpen(\Closure $run): mixed {

		$structures = PassSetting::$structures;
		PassSetting::$structures = [$this->eStructure['id']];

		try {
			return $run();
		} finally {
			PassSetting::$structures = $structures;
		}

	}

	// L'abonnement tel que sa fiche le prépare pour la vue
	protected function getRecordData(Pass $ePass): Pass {
		return $this->getViewData($this->runOpen(fn() => $this->runPage('pass/pass', '/abonnement/{id}', 'GET', ['id' => (string)$ePass['id']])))->e;
	}

	// Ce que la page des abonnements prépare pour sa vue, dans l'onglet « Abonnés » si `$input` n'en nomme pas un autre
	protected function getConsoleData(array $input = []): \stdClass {
		return $this->getViewData($this->runOpen(fn() => $this->runPage('pass/index', '/ferme/{id}/abonnements', 'GET', ['id' => (string)$this->eStructure['id']] + $input + ['tab' => 'passes'])));
	}

	// Les abonnements qui doivent dans ce que rend `PassLib::getOwed()`
	protected function getOwedPasses(array $owed): \Collection {
		return $owed['cPass'];
	}

	/**
	 * Ce que la page prépare pour le compte connecté, et le corps que sa vue en rend, comme
	 * `AmapFixtureTest::renderView()` : la vue se lit par `getView()`, et le gabarit n'est pas construit. Un test juge
	 * la donnée ; le rendu prouve que la vue passe, et n'est lu que pour un attribut qui porte un geste. Le gabarit suit,
	 * pour ce que la vue y pose hors du corps, comme le titre (`mainTitle`).
	 *
	 * @return array{0: \stdClass, 1: string, 2: \Template}
	 */
	protected function renderView(string $page, string $name, array $input): array {
		return $this->withRequest('GET', $input, fn() => $this->renderAction($this->runOpen(fn() => $this->runPage($page, $name, 'GET', $input)), $page, $name));
	}

	/**
	 * Ce que la vue `$name` rend de ce que la page `$page` a préparé avant de lever `$action`, comme `renderView()`.
	 *
	 * @return array{0: \stdClass, 1: string, 2: \Template}
	 */
	protected function renderAction(\Action $action, string $page, string $name): array {

		$data = $this->getViewData($action);

		$view = $this->getView($page, $name);

		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$template->setData($data);

		$level = ob_get_level();
		ob_start();

		try {
			$this->runOpen(fn() => new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template));
		} finally {

			$body = '';

			while(ob_get_level() > $level) {
				$body = ob_get_clean().$body;
			}

		}

		return [$data, $body, $template];

	}

	/**
	 * La commande de la souscription telle que son client l'ouvre : l'abonnement que la page prépare, et ce que sa vue en
	 * rend.
	 *
	 * @return array{0: Pass, 1: string}
	 */
	protected function renderCustomer(Pass $ePass): array {

		$eUserOnline = \user\ConnectionLib::getOnline();

		try {
			\user\ConnectionLib::setOnline($this->getUser());
			[$data, $html] = $this->renderView('selling/order', '/commande/{id}', ['id' => (string)$ePass['sale']['id']]);
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
		}

		return [$data->ePass, $html];

	}

	// Le corps du panneau que la vue rend en page entière, comme `renderView()` pour une page, ou par-dessus un écran (`ajax`)
	protected function renderPanel(string $page, string $action, array $get, string $requestedWith = 'http'): string {
		return $this->buildPanel($page, $action, $get, $requestedWith)->body;
	}

	// Le même panneau, avec son titre
	/** Le panneau « Repasser à Confirmé », que sa route pousse en réponse à un envoi (`delivery:undoCollection`). */
	protected function renderUndoPanel(array $input): string {

		$action = $this->runOpen(fn() => $this->runPage('pass/delivery', 'undoCollection', 'POST', $input));

		return array_first($this->renderAction($action, 'pass/delivery', 'undoCollection')[2]->getInstructions())->body;

	}

	protected function buildPanel(string $page, string $action, array $get, string $requestedWith = 'http'): \Panel {

		$data = $this->getViewData($this->runPageAs($requestedWith, $page, $action, 'GET', $get));

		$view = $this->getView($page, $action);
		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);

		// La vue lit aussi la requête (`GET('origin')` dans `\selling\SaleUi::updatePayment()`)
		return $this->withRequest('GET', $get, fn() => $this->runOpen(fn() => new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template)));

	}

	/**
	 * Ce que le panneau de règlement rendu propose : le montant de sa première ligne, et celui que ses lignes doivent
	 * atteindre ensemble (`data-target`, que lit `Payment.recalculate()`).
	 *
	 * @return array{0: ?float, 1: ?float}
	 */
	protected function readPanelAmounts(string $html): array {

		$amount = (preg_match('/ name="amountIncludingVat\[0\]"[^>]* value="([^"]*)"/', $html, $matches) === 1) ? (float)$matches[1] : NULL;
		$target = (preg_match('/ id="payment-update-total"[^>]* data-target="([^"]*)"/', $html, $matches) === 1) ? (float)$matches[1] : NULL;

		return [$amount, $target];

	}

	// Ce que la page a préparé pour la vue
	protected function getViewData(\Action $action): \stdClass {

		$this->assertTrue($action instanceof \ViewAction, get_class($action));

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

	}

	/**
	 * La page exécutée pour de vrai (\Page::execute), avec la requête qu'un navigateur aurait posée. Les champs de l'adresse
	 * d'un POST (`{id}`) vont à la page comme le routeur les donne, dans `$_GET` et `$_REQUEST`, jamais dans `$_POST` : une
	 * page qui les lirait dans l'envoi ne les trouve pas.
	 */
	protected function runPage(string $page, string $action, string $method, array $input): \Action {

		$address = ($method === 'POST') ? self::getRouteAddress($action, $input) : [];
		$input = array_diff_key($input, $address);

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		return $this->withRequest($method, $input, function() use($page, $action, $address): \Action {

			try {
				// La connexion, que `\main\PageLib::common()` pose sur la page d'une vraie requête
				\Page::execute([[$page, $action, $address, NULL]], (object)['isLogged' => \user\ConnectionLib::isLogged(), 'eUserOnline' => \user\ConnectionLib::getOnline()]);
			} catch(\Action $thrown) {
				return $thrown;
			}

			throw new \Exception($page.':'.$action.' n\'a levé aucune action');

		});

	}

	// Ce que `$run` lit de la requête (`GET()`, `POST()`, `INPUT()`), une page comme la vue qui la suit, l'état d'avant remis ensuite
	protected function withRequest(string $method, array $input, \Closure $run): mixed {

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$methodBefore = $requestMethod->getValue();
		$requestMethod->setValue(NULL, $method);

		$postBefore = $_POST;
		$getBefore = $_GET;
		$requestBefore = $_REQUEST;

		if($method === 'POST') {
			$_POST = $input;
		} else {
			$_GET = $input;
		}

		$_REQUEST = $input;

		try {
			return $run();
		} finally {
			$_POST = $postBefore;
			$_GET = $getBefore;
			$_REQUEST = $requestBefore;
			$requestMethod->setValue(NULL, $methodBefore);
		}

	}

	// Les champs que l'adresse d'une route porte, donnés dans la saisie ou déjà posés dans `$_GET`
	private static function getRouteAddress(string $action, array $input): array {

		preg_match_all('/\{([^}@]+)/', $action, $matches);

		$address = array_intersect_key($input + $_GET, array_flip($matches[1]));
		$missing = array_diff($matches[1], array_keys($address));

		if($missing !== []) {
			throw new \Exception('L\'adresse '.$action.' attend '.implode(', ', $missing).', que le test ne donne pas');
		}

		return $address;

	}

	// L'élément de la page rendue que `$selector` désigne
	protected function findRendered(string $html, string $selector): \Dom\Element {

		return self::parseRendered($html)->querySelector($selector) ??
			throw new \Exception('La page rendue n\'a aucun élément '.$selector);

	}

	/**
	 * Les champs de « Première livraison », de la création comme de « Modifier l'offre », par leur libellé : le nom posté,
	 * la valeur, puis l'unité.
	 *
	 * @return array<string, list<string>>
	 */
	protected function getStartsFields(string $html): array {

		$fields = [];

		foreach($this->findRendered($html, '[data-wrapper~="startsDelay"]')->querySelectorAll('.form-group-nested') as $field) {

			$input = $field->querySelector('input');

			$fields[(string)$field->querySelector('label')?->textContent] = [
				(string)$input?->getAttribute('name'),
				(string)$input?->getAttribute('value'),
				(string)$field->querySelector('.input-group-unit')?->textContent,
			];

		}

		return $fields;

	}

	/**
	 * Un bouton de la page rendue, envoyé comme `ajax.js` le fait au clic : à l'adresse de son `data-ajax`, avec ses attributs
	 * `post-*` pour seule saisie.
	 */
	protected function clickRendered(\Dom\Element $button): \Action {

		$input = [];

		foreach($button->attributes as $attribute) {
			if(str_starts_with($attribute->name, 'post-')) {
				$input[lcfirst(str_replace('-', '', ucwords(substr($attribute->name, 5), '-')))] = $attribute->value;
			}
		}

		return $this->postRendered($button->getAttribute('data-ajax'), $input);

	}

	// Un envoi à une adresse lue dans la page rendue
	protected function postRendered(string $url, array $input): \Action {
		return $this->runAddress($url, 'POST', $input);
	}

	/**
	 * Une adresse lue dans la page rendue, que le routeur traduit en page, en action et en champs : par sa route, ou par son
	 * chemin quand aucune route ne la déclare.
	 */
	protected function runAddress(string $url, string $method, array $input): \Action {

		$request = ltrim($url, '/');

		[$page, $action, $address] = array_first(\Route::getCompatiblePages($request, method: $method)) ?? [...\Page::resolve($request, $method), []];

		if($page === 'error') {
			throw new \Exception('Aucune page en '.$method.' pour '.$url);
		}

		return $this->runOpen(fn() => $this->runPage($page, $action, $method, $address + $input));

	}

	/**
	 * La route jouée sur la structure du décor dans le mode de requête que le routeur pose : `ajax` pour un panneau
	 * ouvert par-dessus la fiche ou rechargé sur son adresse, `http` pour la page entière. Le mode se rend en
	 * `finally`, sans quoi la méthode suivante se croirait dans un panneau.
	 */
	protected function runPageAs(string $requestedWith, string $page, string $action, string $method, array $input): \Action {

		$property = new \ReflectionProperty(\Route::class, 'requestedWith');
		$initial = $property->getValue();

		// Hors ligne de commande, `\main\PageLib::common()` relit dans la session ce que la connexion y pose, comme
		// `LearningFixtureTest::readOutcome()` le prépare
		\session\SessionLib::set('userDeletedAt', NULL);
		$this->refreshFeature();
		$property->setValue(NULL, $requestedWith);

		try {
			return $this->runOpen(fn() => $this->runPage($page, $action, $method, $input));
		} finally {
			$property->setValue(NULL, $initial);
		}

	}

	/**
	 * Les fonctionnalités de la structure du décor relues dans la liste des structures du compte, qui se garde pour la durée
	 * du processus (`StructureLib::getOnline()`) et que `\main\PageLib::common()` range dans le mémo : une page lirait
	 * sinon celles de la première classe jouée, et non celles que `setContracts()` vient de poser.
	 */
	private function refreshFeature(): void {

		if(\user\ConnectionLib::isLogged() === FALSE) {
			return;
		}

		foreach(\structure\StructureLib::getOnline() as $cStructure) {

			if($cStructure->offsetExists($this->eStructure['id'])) {
				$cStructure[$this->eStructure['id']]['feature'] = \structure\FeatureLib::readByStructure($this->eStructure);
			}

		}

	}

	/**
	 * Ce que dit une action levée : sa classe, suivie de l'adresse et du statut d'une redirection, du message d'un
	 * rechargement, ou des noms de l'échec.
	 */
	protected function describeAction(\Action $action): array {

		return match($action::class) {
			\RedirectAction::class => [\RedirectAction::class, new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($action), new \ReflectionProperty(\RedirectAction::class, 'httpStatus')->getValue($action)],
			\ReloadAction::class => [\ReloadAction::class, new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($action)],
			\FailAction::class => [\FailAction::class, array_column($action->getFailWatch()->get(), 1)],
			default => [$action::class]
		};

	}

	// Un virement attendu, sans montant, tel que les listes des ventes et des factures le postent
	protected function awaitTransfer(string $page, array $ids): void {

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);

		$action = $this->runOpen(fn() => $this->runPage($page, 'doUpdatePaymentNotPaidCollection', 'POST', ['ids' => array_map(strval(...), $ids), 'paymentMethod' => (string)$eMethod['id']]));
		$this->assertTrue($action instanceof \ReloadAction, 'décor : le virement est attendu : '.json_encode($this->describeAction($action)));

	}

	// « Payé » à la date du jour, dont l'action est rendue, tel que les mêmes listes le postent
	protected function markPaid(string $page, array $ids): \Action {
		return $this->runOpen(fn() => $this->runPage($page, 'doUpdatePaymentStatusCollection', 'POST', ['ids' => array_map(strval(...), $ids), 'paidAt' => \Clock::date()]));
	}

	// Les montants que dit le panneau de « Payé », tel que les mêmes listes l'ouvrent : son total, puis celui de chaque ligne
	protected function readPaidPanel(string $page, array $ids): array {

		preg_match_all('/\d+,\d{2}/', $this->renderPanel($page, 'updatePaymentStatusCollection', ['ids' => $ids]), $matches);

		return $matches[0];

	}

	protected function assertSaved(\Action $action, string $case): void {
		$this->assertTrue($action instanceof \ReloadAction, $case.' s\'enregistre : '.json_encode($this->describeAction($action)));
	}

	// Le code et le texte de chaque refus, ou l'action levée quand elle n'en est pas un
	protected function readPanelRefusal(\Action $action): array {
		return ($action instanceof \FailAction) ? array_map(fn(array $fail) => [$fail[0], $fail[1]], $action->getFailWatch()->format()) : $this->describeAction($action);
	}

	protected function getTransfer(): \payment\Method {
		return \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::TRANSFER);
	}

	// Une vente de 12 €, hors abonnement
	protected function createOrdinarySale(): \selling\Sale {

		$eSale = $this->createSale();
		$this->createItem($eSale, unitPrice: 12.0);

		return \selling\SaleLib::getById($eSale['id']);

	}

	// L'avoir d'une vente d'un seul article, tel que le panneau « Créer un avoir » le poste
	protected function createCreditNoteOf(\selling\Sale $eSale): \selling\Sale {

		$eSale['cItem'] = \selling\ItemLib::getBySaleForCreditNote($eSale);
		$eItem = $eSale['cItem']->first();

		$input = [
			'deliveredAt' => \Clock::date(),
			'preparationStatus' => \selling\Sale::DELIVERED,
		];

		$properties = [
			'product' => '',
			'nature' => $eItem['nature'],
			'organic' => \product\Product::NO,
			'qualities' => [],
			'name' => $eItem['name'],
			'packaging' => '',
			'locked' => \selling\Item::PRICE,
			'unit' => '',
			'unitPrice' => $eItem['unitPrice'],
			'unitPriceDiscount' => '',
			'number' => 1.0,
			'price' => '',
			'vatRate' => $eItem['vatRate'],
		];

		foreach($properties as $property => $value) {
			$input[$property][$eItem['id']] = $value;
		}

		$fw = new \FailWatch();

		$eSaleCredit = \selling\SaleLib::buildCreditNote($eSale, $input);
		$this->assertTrue($fw->ok(), 'décor : avoir ordinaire refusé, '.json_encode($fw->get()));

		\selling\SaleLib::creditNote($eSaleCredit);

		return \selling\SaleLib::getById($eSaleCredit['id']);

	}

	// Une vente ou un avoir hors abonnement, facturé seul, généré et non réglé : la vente de 12 € sans en donner une
	protected function createOrdinaryInvoice(\selling\Sale $eSale = new \selling\Sale()): \selling\Invoice {

		if($eSale->empty()) {
			$eSale = $this->createOrdinarySale();
		}

		$eInvoice = \selling\InvoiceLib::getNew($this->eStructure, \selling\Invoice::FINAL);

		$eInvoice->merge([
			'customer' => $eSale['customer'],
			'status' => \selling\Invoice::CONFIRMED,
			'cSale' => new \Collection([$eSale]),
			'sales' => [$eSale['id']],
			'dueDate' => \Clock::date(),
		]);

		\selling\InvoiceLib::create($eInvoice);

		self::setGenerated(\selling\InvoiceLib::getById($eInvoice['id'], \selling\Invoice::getSelection()));

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	/**
	 * Un crédit de la cagnotte, comme le menu « Créditer » l'écrit, qui notifie `walletCreated` et rattrape les parts
	 * dues sur la structure ouverte.
	 */
	protected function credit(float $amount, \selling\Customer $eCustomer = new \selling\Customer()): void {

		if($eCustomer->empty()) {
			$eCustomer = $this->getCustomer();
		}

		// Sans `build()`, qui vérifierait le montant positif et le libellé du formulaire de crédit : le décor veut un
		// solde exact, et le crédit n'est pas ce que ces tests éprouvent. `create()` ouvre la cagnotte à sa première ligne.
		$this->runOpen(fn() => \payment\WalletLib::create(new \payment\Wallet([
			'customer' => $eCustomer,
			'structure' => $this->eStructure,
			'source' => \payment\Wallet::IN_MANUAL,
			'amount' => round($amount, 2),
			'description' => 'Crédit du décor',
			'createdAt' => \Clock::datetime()
		])));

	}

	protected function balance(\selling\Customer $eCustomer = new \selling\Customer()): float {

		if($eCustomer->empty()) {
			$eCustomer = $this->getCustomer();
		}

		return round((float)\selling\Customer::model()
			->select('wallet')
			->whereId($eCustomer)
			->get()['wallet'], 2);

	}

	// Les règlements portés par la vente ou la facture elle-même, leur état et leur montant
	protected function readElementPayments(\selling\Sale|\selling\Invoice $e): array {
		return \payment\PaymentTransactionLib::getAll($e)->makeArray(fn(\payment\Payment $ePayment) => [$ePayment['status'], $ePayment['amountIncludingVat']]);
	}

	/**
	 * Les champs que le panneau rendu envoie, dans leur forme de `$_POST` : ses règlements modifiables, puis la ligne modèle,
	 * à la dernière position.
	 */
	protected function readPanelForm(string $html): array {

		$dom = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$html.'</body></html>', LIBXML_NOERROR);
		$fields = [];

		foreach($dom->querySelectorAll('form input[name], form select[name]') as $node) {

			$value = ($node->localName === 'select') ?
				($node->querySelector('option[selected]') ?? $node->querySelector('option'))?->getAttribute('value') :
				$node->getAttribute('value');

			$fields[] = urlencode($node->getAttribute('name')).'='.urlencode($value ?? '');

		}

		parse_str(implode('&', $fields), $input);

		$this->assertDecorPresent(array_diff([...self::FIELDS, 'id', 'paymentState'], array_keys($input)) === [] and array_last($input['payment']) === '', 'les champs du panneau, sa ligne modèle en dernier');

		return $input;

	}

	// Le panneau de règlement d'une vente, tel que sa vue le rend
	protected function renderSalePanel(\selling\Sale $eSale, array $get = []): string {
		return $this->renderPanel('selling/sale', 'updatePayment', ['id' => (string)$eSale['id']] + $get);
	}

	protected function postSalePanel(array $input): \Action {
		return $this->runOpen(fn() => $this->runPage('selling/sale', 'doUpdatePaymentCollection', 'POST', $input));
	}

	// La première ligne du panneau rendu, payée par un virement de `$amount`
	protected function payFirstLine(array $input, float $amount): array {

		$input['method'][0] = (string)$this->getTransfer()['id'];
		$input['status'][0] = \payment\Payment::PAID;
		$input['amountIncludingVat'][0] = (string)$amount;

		return $input;

	}

	// « Ajouter un autre paiement » : la ligne modèle recopiée, payée du jour, à un virement de `$amount`
	protected function addLine(array $input, float $amount): array {

		$position = array_key_last($input['payment']);

		foreach(self::FIELDS as $property) {
			$input[$property][$position + 1] = $input[$property][$position];
		}

		$input['method'][$position] = (string)$this->getTransfer()['id'];
		$input['amountIncludingVat'][$position] = (string)$amount;

		return $input;

	}

	// Les règlements de la vente ou de la facture, tels que l'API les reçoit pour les garder
	protected function getApiPayments(\selling\Sale|\selling\Invoice $e): array {

		return \payment\PaymentTransactionLib::getAll($e)->makeArray(fn(\payment\Payment $ePayment) => [
			'id' => $ePayment['id'],
			'method' => $ePayment['method']['id'],
			'amountIncludingVat' => $ePayment['amountIncludingVat'],
			'status' => $ePayment['status'],
			'paidAt' => $ePayment['paidAt'],
		]);

	}

	protected function patchInvoice(string $gesture, \selling\Invoice $eInvoice, array $body = []): array {
		return $this->patchApi('invoice/{id}/'.$gesture, $eInvoice['id'], $body);
	}

	/**
	 * Une écriture par l'API, qui connecte le porteur du jeton : le compte d'avant est remis ensuite.
	 *
	 * @return array{0: int, 1: list<array{0: string, 1: string}>} Le statut, puis le code et le texte de chaque refus
	 */
	protected function patchApi(string $route, int $id, array $body): array {

		$eUserOnline = \user\ConnectionLib::getOnline();

		try {
			$response = $this->callApi('PATCH', $route, body: $body, get: ['id' => $id]);
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
			\structure\MemberLib::clearCache();
		}

		return [$response['status'], ($response['status'] === 200) ? [] : array_map(fn(array $error) => [$error['code'], $error['message']], $response['body'])];

	}

	/**
	 * La finale d'un abonnement souscrit en trois échéances, la première réglée, résilié après `$done` livraisons faites,
	 * sa facture et celle de son avoir posées générées, comme dans `FinalSettled.t.php`. Soldée après deux livraisons
	 * faites, à trop-perçu après une, elle doit encore après trois (`FinalSettledPayment.t.php`).
	 */
	protected function createCanceledFinal(int $done): \selling\Invoice {

		$eSale = $this->cancelDelivered($this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 3] + $this->getPaid(\Clock::date())), $done);

		$eSaleCredit = \selling\Sale::model()
			->select(['id', 'invoice'])
			->whereDuplicateOf($eSale)
			->get();

		self::setGenerated(\selling\InvoiceLib::getById($eSale['invoice']['id'], \selling\Invoice::getSelection()));
		self::setGenerated(\selling\InvoiceLib::getById($eSaleCredit['invoice']['id'], \selling\Invoice::getSelection()));

		return \selling\InvoiceLib::getById($eSale['invoice']['id']);

	}

	// Les `$done` premières livraisons faites, puis l'abonnement résilié après elles : rend la vente de la souscription
	protected function cancelDelivered(Pass $ePass, int $done): \selling\Sale {

		foreach($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] <= $done) as $eDelivery) {
			$this->assertTrue(DeliveryLib::done($eDelivery), 'décor : livraison faite');
		}

		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => DeliveryLib::getByPass($ePass)->find(fn(Delivery $e) => $e['status'] === Delivery::DONE)->last()['id']
		])), 'décor : résilié');

		return \selling\SaleLib::getById($ePass['sale']['id']);

	}

}
?>
