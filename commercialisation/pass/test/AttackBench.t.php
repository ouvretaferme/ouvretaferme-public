<?php
namespace pass;

require_once __DIR__.'/../../../base/structure/test/AttackBenchFixture.php';
require_once __DIR__.'/../../../base/structure/test/AttackBenchSecondFixture.php';
require_once __DIR__.'/CardProviderFixture.php';
require_once __DIR__.'/../../payment/test/PartnerProviderFixture.php';

/**
 * Le banc d'attaque des abonnements (`structure\AttackBenchFixture`, qui dit ce que le banc joue et juge) : chaque
 * route d'écriture de `pass` qui désigne un élément, contre un élément de F1 joué par l'administrateur de F2.
 *
 * Le package ne s'ouvre qu'aux structures de `PassSetting::$structures` : le banc y met F1 et F2, pour que le refus
 * jugé soit celui de l'élément et non celui du package fermé à B.
 *
 * Les prestataires d'encaissement sont celui des tests (`payment\PartnerProviderFixture`), qui ne parle à personne : le
 * banc joue ici comme dans la copie publique, qui n'emporte aucun connecteur. Le connecteur de Stripe rejoue le même
 * banc avec les prestataires de l'installation et sa propre carte, dans une classe qui étend celle-ci et ne remplace
 * que `installPartners()` et `linkCardPartner()`.
 *
 * Lancement : dev/test package=pass file=AttackBench
 */
class AttackBenchTest extends PassFixtureTest {

	// Le banc surcharge getInput() pour ses saisies propres et rend la main au trait pour les autres
	use \structure\AttackBenchFixture {
		getInput as getInputOfBench;
	}
	use \structure\AttackBenchSecondFixture;

	const PAGES = ['commercialisation/pass/page'];

	const MODULES = [
		Delivery::class,
		Offer::class,
		Pass::class,
		Payment::class,
	];

	const UNCOVERED = [];

	/**
	 * La remise à livrer et la correction portent sur une livraison faite, le changement de date sur une livraison faite qu'une autre date peut
	 * recevoir, l'annulation sur une livraison à faire d'un abonnement facturé, le remboursement sur un trop-perçu.
	 */
	const ELEMENTS = [
		'pass/delivery:undo' => 'deliveryDone',
		'pass/delivery:correct' => 'deliveryDone',
		'pass/delivery:cancel' => 'deliveryCancelable',
		'pass/pass:refund' => 'passOverpaid',
		'pass/pass:doStopCard' => 'passCard',
		'pass/pass:doRequestCard' => 'passCardRequest',
		'pass/delivery:doUndo' => 'deliveryDone',
		'pass/delivery:doUpdateDate' => 'deliveryDatable',
	];

	/**
	 * Les routes de date lisent la date d'une livraison, que le banc prend dans les livraisons de l'abonnement. La
	 * création d'une offre poste une offre complète, que la composition du contenu lit avant toute erreur de saisie. La
	 * souscription en ligne poste un téléphone, que le compte du témoin n'a pas et qu'elle demande.
	 */
	const INPUTS = [
		'pass/delivery:doCloseDate' => ['date' => 'date'],
		'pass/delivery:doReopenDate' => ['date' => 'date'],
		'pass/delivery:doMove' => ['date' => 'date'],
		'pass/delivery:doUpdateDate' => ['date' => 'dateBefore'],
		'pass/offer:addProduct' => ['product' => 'product'],
		'pass/offer:addProduct (création)' => ['product' => 'product'],
		'pass/offer:doCreate' => ['name' => 'Offre du banc', 'type' => Offer::DATES, 'deliveries' => '6', 'frequency' => Offer::W1, 'weekday' => '2', 'price' => '30'],
		'pass/pass:payments' => ['startAt' => 'start'],
		'pass/delivery:doCreateSales' => ['date' => 'deliveryDate'],
		'pass/delivery:doUpdateDeliveredCollection' => ['deliveries' => 'deliveryDates'],
		'pass/delivery:doUpdatePreparedCollection' => ['deliveries' => 'deliveryDates'],
		'pass/delivery:summary' => ['dates' => 'deliveryDate'],
		'pass/delivery:pdfDates' => ['dates' => 'deliveryDate'],
		'pass/delivery:undoCollection' => ['deliveries' => 'deliveryDates'],
		'pass/delivery:doUpdateConfirmedCollection' => ['deliveries' => 'deliveryDates'],
		'pass/delivery:cancelCollection' => ['deliveries' => 'deliveryDates', 'from' => \selling\Sale::CONFIRMED],
		'pass/delivery:doUpdateCanceledCollection' => ['deliveries' => 'deliveryDates', 'from' => \selling\Sale::CONFIRMED],
		'pass/delivery:/ferme/{id}/abonnements/livraisons/{date}' => ['date' => 'deliveryDate'],
		'pass/index:/ferme/{id}/abonnements/offre/{offer}' => ['offer' => Offer::class],
		'pass/delivery:closeDate' => ['date' => 'date'],
		'pass/delivery:pdf' => ['date' => 'deliveryDate'],
		'pass/delivery:csv' => ['date' => 'deliveryDate'],
		'pass/delivery:createSales' => ['date' => 'deliveryDate'],
		'pass/public:/shop/public/{fqn}/abonnement/{offer}' => ['fqn' => 'reservedFqn'],
		'pass/public:/shop/public/{fqn}/abonnement/{offer}/paiement' => ['fqn' => 'reservedFqn'],
		'pass/public:/shop/public/{fqn}/abonnement/{offer}/confirmation' => ['fqn' => 'reservedFqn'],
		'pass/public:/shop/public/{fqn}/abonnement/{offer}:doCreate' => ['fqn' => 'reservedFqn', 'startAt' => 'reservedStart', 'phone' => '0639980000'],
		'pass/public:/shop/public/{fqn}/abonnement/{offer}:doCreatePayment' => ['fqn' => 'reservedFqn', 'payment' => Offer::DIRECT, 'payments' => '1', 'sale' => 'reservedSale'],
		'pass/public:/shop/public/{fqn}/abonnement/{offer}:doCancel' => ['fqn' => 'reservedFqn'],
		'pass/card:/commande/{id}/carte/:doSaveCard' => ['setupIntent' => 'seti_banc_temoin'],
	];

	/**
	 * Les routes `->post()` rejouées : la fermeture et la réouverture d'une date désignent l'offre dans `offer`, la
	 * livraison d'une vente la vente dans `sale`, la modification, la composition et la recherche du contenu d'une offre
	 * l'offre dans `id`. L'ajout d'un ou de plusieurs abonnés et le calcul de leurs échéances désignent l'offre dans
	 * `offer`, la création d'une offre et l'activation des abonnements la structure postée. Sans `id`, la recherche et la composition du contenu servent
	 * le tunnel de création, rejouées par `getCreateRoutes()`. Les gestes de la souscription en ligne lisent la boutique
	 * et l'offre dans leur adresse (`getAddressInputs()`), sur une boutique réservée, sous `canCustomerRead()`. Les gestes
	 * de la carte d'un abonnement désignent sa vente de souscription dans leur adresse, et seul son client y passe
	 * (`Pass::canCustomer()`) : le témoin, administrateur de A, y est le client de l'abonnement. L'abandon d'une
	 * souscription en attente de paiement désigne sa vente au panier dans `id`, relue parmi celles du compte connecté
	 * (`PassLib::getBasketByUser()`) : le témoin en est le client.
	 */
	const POSTS = [
		'pass/delivery:doCloseDate' => [Offer::class, 'offer'],
		'pass/delivery:doReopenDate' => [Offer::class, 'offer'],
		'pass/delivery:doDoneSale' => ['deliverySale', 'sale'],
		'pass/offer:doUpdate' => [Offer::class, 'id'],
		'pass/offer:addProduct' => [Offer::class, 'id'],
		'pass/offer:queryProduct' => [Offer::class, 'id'],
		'pass/delivery:doCreateSales' => [Delivery::class, 'date'],
		'pass/delivery:doUpdateDeliveredCollection' => [Delivery::class, 'deliveries'],
		'pass/delivery:doUpdatePreparedCollection' => [Delivery::class, 'deliveries'],
		'pass/delivery:undoCollection' => ['deliveryDone', 'deliveries'],
		'pass/delivery:doUpdateConfirmedCollection' => ['deliveryDone', 'deliveries'],
		'pass/delivery:cancelCollection' => [Delivery::class, 'deliveries'],
		'pass/delivery:doUpdateCanceledCollection' => [Delivery::class, 'deliveries'],
		'pass/offer:doActivate' => ['structureA', 'structure'],
		'pass/offer:doCreate' => ['structureA', 'structure'],
		'pass/pass:doCreate' => [Offer::class, 'offer'],
		'pass/pass:doCreateCollection' => [Offer::class, 'offer'],
		'pass/pass:payments' => [Offer::class, 'offer'],
		'pass/public:/shop/public/{fqn}/abonnement/{offer}:doCreate' => ['offerReserved', 'offer'],
		'pass/public:/shop/public/{fqn}/abonnement/{offer}:doCreatePayment' => ['offerReserved', 'offer'],
		'pass/public:/shop/public/{fqn}/abonnement/{offer}:doCancel' => ['offerReserved', 'offer'],
		'pass/card:/commande/{id}/carte/:doCreateSetup' => ['passCardCustomer', 'id'],
		'pass/card:/commande/{id}/carte/:doSaveCard' => ['passCardCustomer', 'id'],
		'pass/card:/commande/{id}/carte/:doStopCard' => ['passCardCustomerSaved', 'id'],
		'pass/basket:doCancel' => ['basketCustomer', 'id'],
	];

	/**
	 * La préparation d'une date écrit les livraisons de la structure postée à cette date, et la liste, la feuille, le
	 * fichier et le panneau de la date les lisent : avec `structure` à B, B lit ou prépare ses propres livraisons. Une
	 * offre se crée dans la structure postée : avec `structure` à B, B crée chez lui. Le rang d'un produit choisi pour
	 * une offre neuve y désigne aussi le produit de A : `getStructureFields()` l'attaque sur la structure de B.
	 */
	const ATTACK_A_ONLY = [
		'pass/delivery:doCreateSales' => 'les livraisons se lisent sur la structure postée et la date, que canWriteSelling borne',
		'pass/delivery:doUpdateDeliveredCollection' => 'les livraisons se lisent sur la structure postée et la date, que canWriteSelling borne',
		'pass/delivery:doUpdatePreparedCollection' => 'les livraisons se lisent sur la structure postée et la date, que canWriteSelling borne',
		'pass/delivery:summary' => 'les livraisons se lisent sur la structure postée et les dates, que canSelling borne',
		'pass/delivery:pdfDates' => 'les livraisons se lisent sur la structure postée et les dates, que canWriteSelling borne',
		'pass/delivery:undoCollection' => 'les livraisons se lisent sur la structure postée et la date, que canWriteSelling borne',
		'pass/delivery:doUpdateConfirmedCollection' => 'les livraisons se lisent sur la structure postée et la date, que canWriteSelling borne',
		'pass/delivery:cancelCollection' => 'les livraisons se lisent sur la structure postée et la date, que canManage borne',
		'pass/delivery:doUpdateCanceledCollection' => 'les livraisons se lisent sur la structure postée et la date, que canManage borne',
		'pass/delivery:pdf' => 'les livraisons se lisent sur la structure postée et la date, que canWriteSelling borne',
		'pass/delivery:csv' => 'les livraisons se lisent sur la structure postée et la date, que canWriteSelling et canPersonalData bornent',
		'pass/delivery:createSales' => 'les livraisons se lisent sur la structure postée et la date, que canWriteSelling borne',
		'pass/offer:doActivate' => 'les abonnements s\'activent dans la structure postée, que canUpdate de sa fonctionnalité borne',
		'pass/offer:doCreate' => 'l\'offre se crée dans la structure postée, que canCreate borne',
		'pass/offer:create' => 'l\'offre se crée dans la structure postée, que canCreate borne',
		'pass/offer:queryProduct (création)' => 'l\'offre se crée dans la structure postée, que canCreate borne',
	];

	const EXCEPTIONS = [
		'pass/link:/s-abonner/{key}/embed.js' => 'jeton : le bloc qu\'un site internet pose pour une offre la désigne par le jeton de son lien (OfferLib::getByKey()) ; la frontière est le secret, que tout porteur passe, et la réponse, la même pour tous, ne porte que ce que la page du lien montre. Avec target dans l\'adresse, le banc enverrait le jeton de B et la cible de A, et lirait comme une brèche le bloc que B reçoit à bon droit',
	];

	const OUTSIDE = [];

	const BREACHES = [];

	const UNJUDGED = [];

	private array $structuresBefore = [];

	/** La date de la dernière livraison fabriquée, que les routes de date désignent avec la structure. */
	private ?string $deliveryDate = NULL;

	/**
	 * La même livraison, cochée dans la liste de sa date. Sa date est aujourd'hui le jour où l'offre du décor livre, et
	 * toujours pour une livraison faite.
	 */
	private ?int $deliveryId = NULL;

	/** L'adresse de la boutique réservée et l'offre qu'elle vend, fabriquées en dernier, que la souscription en ligne lit. */
	private ?string $reservedFqn = NULL;

	private Offer $eOfferReserved;

	/** La fabrique pose les offres de B et leur lien (`setOwnElement()`). */
	private bool $linkOwn = FALSE;

	protected static function replaysReads(): bool {
		return TRUE;
	}

	/**
	 * Les routes `->get()` rejouées : la feuille, le fichier et le panneau de préparation d'une date, la feuille et la
	 * synthèse de plusieurs dates, désignés par la livraison dont `INPUTS` poste la date, le panneau de
	 * fermeture d'une date et celui des dates fermées par l'offre, comme `doCloseDate`, le panneau « Confirmé » d'une vente
	 * livrée par sa vente, comme `doDoneSale`, la console de F1, la page d'une date et celle d'une offre par leur structure.
	 * La console, la page d'une date et le panneau « Confirmé » ne lisent pas `structure` : leur attaque (b) rejoue (a).
	 */
	protected static function getGetRoutes(): array {
		return [
			'pass/delivery:/ferme/{id}/abonnements/livraisons/{date}' => ['structureA', 'id'],
			'pass/delivery:closeDate' => [Offer::class, 'offer'],
			'pass/delivery:reopenDate' => [Offer::class, 'offer'],
			'pass/delivery:pdf' => [Delivery::class, 'date'],
			'pass/delivery:csv' => [Delivery::class, 'date'],
			'pass/delivery:createSales' => [Delivery::class, 'date'],
			'pass/delivery:summary' => [Delivery::class, 'dates'],
			'pass/delivery:pdfDates' => [Delivery::class, 'dates'],
			'pass/delivery:undoSale' => ['deliverySaleDone', 'sale'],
			'pass/index:/ferme/{id}/abonnements' => ['structureA', 'id'],
			'pass/index:/ferme/{id}/abonnements/offre/{offer}' => ['structureA', 'id'],
			'pass/public:/shop/public/{fqn}/abonnement/{offer}' => ['offerReserved', 'offer'],
			'pass/public:/shop/public/{fqn}/abonnement/{offer}/paiement' => ['offerReserved', 'offer'],
			'pass/public:/shop/public/{fqn}/abonnement/{offer}/confirmation' => ['offerReserved', 'offer'],
			'pass/card:/commande/{id}/carte' => ['passCardCustomerSaved', 'id'],
		];
	}

	/** Les gestes de la souscription en ligne lisent la boutique et l'offre dans leur adresse, ceux de la carte la vente. */
	protected static function getAddressInputs(): array {
		return [
			'pass/public:/shop/public/{fqn}/abonnement/{offer}:doCreate' => ['fqn', 'offer'],
			'pass/public:/shop/public/{fqn}/abonnement/{offer}:doCreatePayment' => ['fqn', 'offer'],
			'pass/public:/shop/public/{fqn}/abonnement/{offer}:doCancel' => ['fqn', 'offer'],
			'pass/card:/commande/{id}/carte/:doCreateSetup' => ['id'],
			'pass/card:/commande/{id}/carte/:doSaveCard' => ['id'],
			'pass/card:/commande/{id}/carte/:doStopCard' => ['id'],
		];
	}

	/**
	 * Les créations rejouées : le formulaire d'une offre et les branches sans `id` de la recherche et de la composition
	 * de son contenu, sur la structure postée ; les formulaires d'un ou de plusieurs abonnés, sur l'offre.
	 */
	protected static function getCreateRoutes(): array {
		return [
			'pass/offer:create' => ['structureA', 'structure'],
			'pass/offer:queryProduct' => ['structureA', 'structure'],
			'pass/offer:addProduct' => ['structureA', 'structure'],
			'pass/pass:create' => [Offer::class, 'offer'],
			'pass/pass:createCollection' => [Offer::class, 'offer'],
		];
	}

	public function setUp(): void {

		parent::setUp();

		$this->structuresBefore = PassSetting::$structures;
		PassSetting::$structures = [\structure\FixtureLib::F1, \structure\FixtureLib::F2];

		// Ordre des verrous : le client du décor avant la fonctionnalité, comme `setContracts()`
		$this->getCustomer();

		// La fonctionnalité Abonnements de F1, que les créations exigent du témoin (`Offer::acceptCreate()`), ouverte à F1 par `PassSetting::$structures` ci-dessus
		$fw = new \FailWatch();

		$eFeature = \structure\FeatureLib::readByStructure($this->eStructure);
		$eFeature->build(['hasContracts'], ['hasContracts' => '1']);

		$fw->validate();

		\structure\FeatureLib::update($eFeature, ['hasContracts']);

		$this->setUpAttackers();

		// Le retrait d'une carte se fait chez le prestataire de test, sans aucun appel au connecteur
		CardProviderFixture::install();

		$this->installPartners();

	}

	/** Le prestataire des tests, sous Stripe, à la place de ceux de l'installation jusqu'au `tearDown()`. */
	protected function installPartners(): void {

		\payment\PartnerProviderFixture::install(\payment\Link::STRIPE);
		\payment\PartnerLib::clearCache();

	}

	/** La carte par Stripe reliée à A, sans laquelle une boutique ne vend pas d'offre en ligne (`OfferLib::getShops()`). */
	protected function linkCardPartner(): void {

		\payment\PartnerProviderFixture::link($this->eStructure);

	}

	public function tearDown(): void {

		$this->assertEquals([], \payment\PartnerProviderFixture::getRefused(), 'le banc n\'appelle le prestataire que pour ce qu\'il sait faire sans lui');
		\payment\PartnerProviderFixture::uninstall();

		CardProviderFixture::uninstall();

		PassSetting::$structures = $this->structuresBefore;

		parent::tearDown();

	}

	public function testInventory(): void {
		$this->assertInventory();
	}

	public function testDelivery(): void {
		$this->attackModule(Delivery::class);
	}

	public function testOffer(): void {
		$this->attackModule(Offer::class);
	}

	public function testPass(): void {
		$this->attackModule(Pass::class);
	}

	public function testPayment(): void {
		$this->attackModule(Payment::class);
	}

	public function testPosts(): void {
		$this->attackPosts();
	}

	/**
	 * Une date où l'offre livre (la deuxième livraison de l'offre à rythme par défaut, dans le futur), la première date
	 * où cette offre commence, la date de la livraison que la route désigne, le produit de A qu'une offre peut prendre, et
	 * l'adresse de la boutique réservée avec la première livraison de l'offre qu'elle vend et le panier du témoin, qu'il
	 * confirme sans carte.
	 */
	protected function getInput(string $name, mixed $value): mixed {

		if($value === 'date') {
			return $this->getDeliveries($this->subscribe($this->createOffer()))->offsetGet(1)['date'];
		}

		// La souscription d'une livraison datable, la veille de sa livraison (`createDeliveryDatable()`)
		if($value === 'dateBefore') {
			return date('Y-m-d', \Clock::shift('-1 day'));
		}

		if($value === 'start') {
			return OfferLib::getStarts($this->createOffer())[0];
		}

		if($value === 'deliveryDate') {
			return $this->deliveryDate;
		}

		// Comme l'onglet « Livraisons » l'écrit sur la case de la date
		if($value === 'deliveryDates') {
			return [$this->deliveryDate => DeliveryLib::encodeIds([$this->deliveryId])];
		}

		if($value === 'product') {
			return $this->getProduct()['id'];
		}

		if($value === 'reservedFqn') {
			return $this->reservedFqn;
		}

		if($value === 'reservedStart') {
			return OfferLib::getPublicStarts($this->eOfferReserved)[0];
		}

		if($value === 'reservedSale') {
			return $this->fabricate('basketReserved')['id'];
		}

		return $this->getInputOfBench($name, $value);

	}

	/** L'état des livraisons d'une vente, que la livraison d'une vente écrit sans toucher la vente. */
	protected function getTrace(\Element $eElement): array {

		if($eElement instanceof \selling\Sale) {
			// Les valeurs, un élément ne se rendant pas en JSON
			return Delivery::model()
				->select(['id', 'status', 'date'])
				->whereSale($eElement)
				->getCollection()
				->makeArray(fn(Delivery $eDelivery) => [$eDelivery['id'], $eDelivery['status'], $eDelivery['date']]);
		}

		return [];

	}

	/**
	 * Le rang d'un produit de A, ajouté à une offre neuve de F2, la structure de B : la page cherche le produit parmi ceux
	 * de la structure postée qui peuvent entrer dans un abonnement. La page d'une offre de A, sous l'adresse de F2.
	 */
	protected static function getStructureFields(): array {
		return [
			'pass/index:/ferme/{id}/abonnements/offre/{offer}' => 'id',
			'pass/offer:addProduct (création)' => 'structure',
		];
	}

	/**
	 * B ouvre une offre neuve sur F2 quand sa structure a la fonctionnalité Abonnements, comme le témoin sur F1
	 * (`setUp()`) : sans elle, la page refuserait F2 avant de chercher le produit de A. F2 la rend ensuite comme le décor
	 * la pose, pour les routes qui suivent dans la transaction.
	 */
	protected function replayAimed(string $key, array $input, array $address, \Closure $replay): array {

		$eFeature = \structure\FeatureLib::readByStructure(\structure\StructureLib::getById(\structure\FixtureLib::F2));
		$hasContracts = $eFeature['hasContracts'];

		$this->updateContracts($eFeature, TRUE);

		try {
			return $replay($input, $address);
		} finally {
			$this->updateContracts($eFeature, $hasContracts);
		}

	}

	private function updateContracts(\structure\Feature $eFeature, bool $hasContracts): void {

		$fw = new \FailWatch();

		$eFeature->build(['hasContracts'], ['hasContracts' => $hasContracts ? '1' : '0']);

		$fw->validate();

		\structure\FeatureLib::update($eFeature, ['hasContracts']);

	}

	/** Le produit de A n'est pas parmi ceux de la structure postée, et la page le refuse sans le nommer. */
	protected function isRefusedAimedResponse(string $key, \Throwable $thrown): bool {
		return (
			$thrown instanceof \NotExistsAction and
			$this->isThrownAt($thrown, 'commercialisation/pass/page/offer.p.php', 'if($data->eProduct->empty())', 1)
		);
	}

	/**
	 * Les pages d'un lien d'abonnement s'ouvrent à qui tient son jeton, et rien d'autre ne désigne l'offre : ni la session du
	 * producteur, ni un identifiant posté.
	 */
	protected static function getAddressRoutes(): array {
		return [
			'pass/link:/s-abonner/{key}' => ['offerLink', 'key', NULL],
			'pass/link:/s-abonner/{key}/paiement' => ['offerLink', 'key', NULL],
			'pass/link:/s-abonner/{key}:doCreate' => ['offerLink', 'key', NULL],
			'pass/link:/s-abonner/{key}/confirmation' => ['offerLinkSubscribed', 'key', NULL],
		];
	}

	protected function getAddress(string $key, \Element $eElement): array {
		return ['key' => $eElement['key']];
	}

	protected function setOwnElement(bool $own): void {
		$this->linkOwn = $own;
	}

	/** La page 404 d'un lien dont le jeton n'ouvre rien. */
	protected function isRefusedResponse(\Throwable $thrown): bool {
		return (
			$thrown instanceof \ViewAction and
			new \ReflectionProperty(\ViewAction::class, 'path')->getValue($thrown) === ':dead'
		);
	}

	/** L'abonnement que l'ajout renouvelle est de l'offre postée, que B a le droit de vendre : celui de A n'en est pas. */
	protected static function getSecondElements(): array {
		return [
			'pass/pass:doCreateCollection' => ['customers' => 'Pass::customer.owned'],
			'pass/pass:create' => ['from' => 'property offer'],
			'pass/pass:doCreate' => ['from' => 'property offer'],
		];
	}

	/**
	 * L'ajout d'un client de la structure à une offre neuve, sans règlement. Pour `from`, le client a déjà un abonnement de
	 * l'offre, à une livraison de sa fin.
	 */
	protected function createSecondInput(string $key, string $field): array {

		$this->openSubscription();

		if($field === 'from') {

			$eOffer = $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 2]);
			$ePass = $this->subscribe($eOffer, ['startAt' => NULL]);

			// Le rejeu précédent a pu connecter la base de B : une livraison hors de la base connectée se lit gelée
			$this->assertTrue($this->inStructure($this->eStructure, fn() => DeliveryLib::done($this->getDeliveries($ePass)->first())), 'la première livraison du banc faite');

			return [
				'offer' => $eOffer,
				'from' => $ePass,
				'customer' => $this->getCustomer(),
				'price' => $eOffer['price'],
			];

		}

		$eOffer = $this->createOffer();

		return [
			'offer' => $eOffer,
			'customers' => [$this->getCustomer()],
			'startAt' => OfferLib::getStarts($eOffer)[0],
			'price' => $eOffer['price'],
		];

	}

	/**
	 * La fonctionnalité Abonnements ouverte comme dans `setUp()`, et les coordonnées que la page demande à la structure, que
	 * la copie de production porte ou non : une souscription facture son client, et un lien dit avec qui il s'engage.
	 */
	private function openSubscription(): void {

		// En direct : le formulaire jugerait un SIRET réel
		\structure\Structure::model()->update($this->eStructure, [
			'legalName' => 'Structure du banc',
			'legalCity' => 'Clermont-Ferrand',
			'siret' => '00000005000017',
			'phone' => '0639980000',
		]);

		$this->updateContracts(\structure\FeatureLib::readByStructure($this->eStructure), TRUE);

	}

	/** Les abonnements du client, ou de celui de l'abonnement renouvelé. */
	protected function getSecondTrace(string $key, string $field, \Element $eElement): array {
		return [Pass::model()->whereCustomer(($field === 'from') ? $eElement['customer'] : $eElement)->count()];
	}

	protected function createElement(string $element): \Element {

		return match($element) {
			Offer::class => $this->createOffer(),
			Pass::class => $this->subscribe($this->createOffer()),
			Delivery::class => $this->createDelivery(),
			Payment::class => $this->createPayment(),
			'deliveryDone' => $this->createDeliveryDone(),
			'deliveryDatable' => $this->createDeliveryDatable(),
			'deliverySale' => $this->createDeliverySale(),
			'deliverySaleDone' => $this->createDeliverySaleDone(),
			'structureA' => $this->eStructure,
			'deliveryCancelable' => $this->createDeliveryCancelable(),
			'passOverpaid' => $this->createPassOverpaid(),
			'offerReserved' => $this->createOfferReserved(),
			'offerLink' => $this->createOfferLink(FALSE),
			'offerLinkSubscribed' => $this->createOfferLink(TRUE),
			'passCard' => $this->createPassCard(),
			'passCardRequest' => $this->createPassCardCustomer(FALSE),
			'passCardCustomer' => $this->createPassCardCustomer(FALSE)['sale'],
			'passCardCustomerSaved' => $this->createPassCardCustomer(TRUE)['sale'],
			'basketCustomer' => $this->createBasketCustomer(),
			'basketReserved' => $this->createBasketWitness($this->eOfferReserved, $this->loadShop($this->eOfferReserved['shops'][0])),
		};

	}

	/**
	 * Un abonnement de A dont le client a enregistré sa carte. Sans `build()` ni prestataire : la carte s'enregistre par
	 * le formulaire du prestataire, que le banc ne joue pas, et seules comptent les deux colonnes que le retrait lit.
	 */
	private function createPassCard(): Pass {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 2]);

		Pass::model()->update($ePass, ['cardExternalId' => 'seti_banc', 'cardConsentAt' => \Clock::datetime()]);

		return $ePass;

	}

	/**
	 * Un abonnement de A dont le témoin est le client, la carte posée ou non : les gestes de la carte ne s'ouvrent qu'au
	 * client de l'abonnement. Le client s'écrit sans `build()`, le banc ne jugeant pas la fiche client, et la carte comme
	 * dans `createPassCard()`.
	 */
	private function createPassCardCustomer(bool $saved): Pass {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 2], $this->getCustomerWitness());

		if($saved) {
			Pass::model()->update($ePass, ['cardExternalId' => 'seti_banc', 'cardConsentAt' => \Clock::datetime()]);
		}

		return PassLib::getById($ePass['id'], Pass::getSelection());

	}

	/**
	 * La souscription en ligne d'une offre de A dont le témoin est le client, au panier comme après l'envoi du formulaire
	 * de la boutique, sans page de carte ouverte : son abandon n'appelle aucun prestataire.
	 */
	private function createBasketCustomer(): \selling\Sale {
		return $this->createBasketWitness($this->createOffer(), $this->getShop());
	}

	private function createBasketWitness(Offer $eOffer, \shop\Shop $eShop): \selling\Sale {

		$eOffer = $this->loadOffer($eOffer);

		// Sans build() : la première livraison est la première que la boutique propose, que le formulaire jugerait pareil
		$ePass = new Pass([
			'structure' => $this->eStructure,
			'offer' => $eOffer,
			'customer' => $this->getCustomerWitness(),
			'startAt' => OfferLib::getPublicStarts($eOffer)[0],
		]);

		$eUserWitness = \user\User::model()->select(\user\User::getSelection())->whereEmail(self::$witness)->get();

		return PassLib::createBasket($ePass, $eShop, new \shop\Point(), $eUserWitness);

	}

	/**
	 * La fiche client du témoin dans A, ou de B dans sa structure (`$linkOwn`), écrite sans `build()` : le banc ne juge pas la
	 * fiche client.
	 */
	private function getCustomerWitness(): \selling\Customer {

		$email = $this->linkOwn ? self::$attacker : self::$witness;

		$eUserWitness = \user\User::model()->select('id')->whereEmail($email)->get();

		$eCustomer = \selling\Customer::model()
			->select('id')
			->whereStructure($this->eStructure)
			->whereUser($eUserWitness)
			->get();

		if($eCustomer->empty()) {

			$eCustomer = new \selling\Customer([
				'structure' => $this->eStructure,
				'type' => \selling\Customer::PRIVATE,
				'destination' => \selling\Customer::INDIVIDUAL,
				'user' => $eUserWitness,
				'firstName' => 'Témoin',
				'lastName' => 'Banc',
				'email' => $email,
				'invoiceCountry' => \user\CountryLib::getByCode('FR'),
				'deliveryCountry' => \user\CountryLib::getByCode('FR'),
			]);

			\selling\CustomerLib::create($eCustomer);

		}

		return \selling\CustomerLib::getById($eCustomer['id']);

	}

	/**
	 * Une offre de A vendue par une boutique de A réservée à un client qui n'existe pas : seuls ceux qui vendent pour A
	 * la lisent (`Shop::canCustomerRead()`), comme `shop\AttackBenchTest::createShopReserved()`.
	 */
	private function createOfferReserved(): Offer {

		$this->linkCardPartner();

		$eShop = $this->createShop('Boutique réservée du banc '.uniqid(), ['limitCustomers' => [PHP_INT_MAX], 'hasPoint' => FALSE]);
		$this->reservedFqn = $eShop['fqn'];

		// Sans mode de règlement, le témoin des souscriptions en ligne finirait sur un refus que le banc ne compte pas pour un
		// arrêt
		$this->assertEquals([Offer::DIRECT, \payment\MethodLib::ONLINE_CARD], OfferLib::getShops($this->eStructure)[$eShop['id']]['passPayments'], 'la boutique réservée vend l\'offre en ligne, en direct et par la carte que A a reliée');

		$eOffer = $this->createOffer();

		// Sans build() : l'étape `owned` de `shops` n'est pas le sujet du banc (OfferShop l'éprouve)
		$eOffer['shops'] = [$eShop['id']];
		OfferLib::update($eOffer, ['shops']);

		$this->eOfferReserved = OfferLib::getById($eOffer['id']);

		return $this->eOfferReserved;

	}

	/**
	 * Une offre au nombre de A et son lien, ou de B sur sa structure (`$linkOwn`), abonnée ou non par le compte qui joue la
	 * page : sans première livraison à poster, il va jusqu'aux conditions de l'offre, qu'il ne poste pas.
	 */
	private function createOfferLink(bool $subscribed): Offer {

		$eStructure = $this->eStructure;

		if($this->linkOwn) {
			$this->eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F2);
		}

		try {

			return $this->inStructure($this->eStructure, function() use($subscribed): Offer {

				$this->openSubscription();

				$eOffer = $this->createOffer(['type' => Offer::COUNT, 'deliveries' => 4]);

				// Le jeton que crée le geste du producteur (`OfferLib::createKey()`), qu'un compte membre de la structure peut seul faire
				$eOffer['key'] = Offer::getNewKey();
				OfferLib::update($eOffer, ['key']);

				if($subscribed) {
					$this->subscribe($eOffer, ['startAt' => NULL], $this->getCustomerWitness());
				}

				return $eOffer;

			});

		} finally {
			$this->eStructure = $eStructure;
		}

	}

	private function createDelivery(): Delivery {

		$eDelivery = $this->getDeliveries($this->subscribe($this->createOffer()))->first();
		$this->deliveryDate = $eDelivery['date'];
		$this->deliveryId = $eDelivery['id'];

		return $eDelivery;

	}

	private function createPayment(): Payment {

		$ePass = $this->subscribe($this->createOffer(), ['payments' => 3]);

		return Payment::model()
			->select(Payment::getSelection())
			->wherePass($ePass)
			->sort(['position' => SORT_ASC])
			->get();

	}

	private function createDeliveryDone(): Delivery {

		// Une offre au carnet, dont la livraison se fait le jour où on la marque
		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 4]), ['startAt' => NULL]);
		$eDelivery = $this->getDeliveries($ePass)->first();

		// Le rejeu précédent a pu connecter la base de B : une livraison hors de la base connectée se lit gelée
		$this->assertTrue($this->inStructure($this->eStructure, fn() => DeliveryLib::done($eDelivery)), 'la livraison du banc faite');

		$eDelivery = DeliveryLib::getById($eDelivery['id']);

		$this->deliveryDate = $eDelivery['date'];
		$this->deliveryId = $eDelivery['id'];

		return $eDelivery;

	}

	/**
	 * Une livraison faite aujourd'hui d'un abonnement souscrit la veille, que sa date corrigée peut rejoindre : souscrite et
	 * faite le même jour, elle n'en a aucune autre (`DeliveryLib::hasOtherDeliveredDate()`).
	 */
	private function createDeliveryDatable(): Delivery {

		$today = \Clock::datetime();

		$this->setClock(date('Y-m-d H:i:s', \Clock::shift('-1 day')));
		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 4]), ['startAt' => NULL]);

		$this->setClock($today);

		$eDelivery = $this->getDeliveries($ePass)->first();

		// Le rejeu précédent a pu connecter la base de B : une livraison hors de la base connectée se lit gelée
		$this->assertTrue($this->inStructure($this->eStructure, fn() => DeliveryLib::done($eDelivery)), 'la livraison du banc faite');

		return DeliveryLib::getById($eDelivery['id']);

	}

	/** Une livraison à faire d'un abonnement au carnet facturé et réglé, comme celle de CancelDelivery. */
	private function createDeliveryCancelable(): Delivery {

		$ePass = $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL] + $this->getPaid(\Clock::date()));

		return $this->getDeliveries($ePass)->find(fn(Delivery $eDelivery) => $eDelivery['position'] === 3)->first();

	}

	/** Le même abonnement, dont une livraison réglée d'avance est annulée : sa part est un trop-perçu. */
	private function createPassOverpaid(): Pass {

		$eDelivery = $this->createDeliveryCancelable();

		// Le rejeu précédent a pu connecter la base de B : une livraison hors de la base connectée se lit gelée
		$this->assertTrue($this->inStructure($this->eStructure, fn() => DeliveryLib::cancel(DeliveryLib::getById($eDelivery['id']))), 'la livraison du banc annulée');

		return PassLib::getById($eDelivery['pass']['id']);

	}

	/** La vente d'une livraison faite, que « Livré » crée avec elle : celle que « Confirmé » remet à livrer. */
	private function createDeliverySaleDone(): \selling\Sale {

		$eDelivery = $this->createDeliveryDone();

		return \selling\SaleLib::getById($eDelivery['sale']['id']);

	}

	/** La vente d'une livraison, créée comme la liste de préparation la crée. */
	private function createDeliverySale(): \selling\Sale {

		$eDelivery = $this->getDeliveries($this->subscribe($this->createOffer()))->first();

		DeliveryLib::createSales($this->eStructure, $eDelivery['date']);

		$eDelivery = DeliveryLib::getById($eDelivery['id']);

		return \selling\SaleLib::getById($eDelivery['sale']['id']);

	}

}
?>
