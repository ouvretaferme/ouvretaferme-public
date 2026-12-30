<?php
namespace payment;

/**
 * Les ventes d'une inscription à une date de formation payée en ligne, par la connexion Stripe du
 * réseau. La vente d'une place tenue naît confirmée avec son lien de paiement. Celle d'une ligne partie payer naît en
 * brouillon et se confirme au premier règlement reçu. Les deux passent livrées au paiement reçu par le lien. La ligne
 * d'inscription ne lit jamais la vente : elle reçoit le verdict (`synchronize()`).
 */
class DateEnrollmentSaleLib extends DateEnrollmentSaleCrud {

	use \Notifiable;

	/** L'adresse que l'inscription demande, sans le pays, sous les mêmes noms sur la fiche client. */
	private const PROPERTIES_ADDRESS = ['deliveryStreet1', 'deliveryStreet2', 'deliveryPostcode', 'deliveryCity'];

	/**
	 * Une place se paie en ligne par la connexion Stripe de son vendeur (`getSeller()`), et elle seule
	 * (décidé le 2026-11-05). La plateforme n'encaisse jamais pour le compte d'un réseau, donc aucune
	 * commission n'est retenue sur une place. `LinkLib::createStripe()` crée le lien sur cette connexion.
	 */
	public static function acceptOnlinePayment(\structure\Structure $eStructureCommunity): bool {

		return PartnerLib::isPayable(self::getSeller($eStructureCommunity), Link::STRIPE);

	}

	/**
	 * La connexion Stripe du vendeur est faite et active, qu'elle encaisse ou non : Stripe n'autorise un
	 * compte à encaisser qu'une fois son dossier validé.
	 */
	public static function isOnlinePaymentLinked(\structure\Structure $eStructureCommunity): bool {

		return PartnerLib::getLinkedIds(new \Collection([self::getSeller($eStructureCommunity)]), Link::STRIPE) !== [];

	}

	/**
	 * La structure qui vend les places d'un réseau : celle que `LearningSetting::$sellers` lui donne, le
	 * réseau lui-même sinon. La vente, son client et sa facture sont chez elle.
	 */
	public static function getSeller(\structure\Structure $eStructureCommunity): \structure\Structure {

		if(array_key_exists($eStructureCommunity['id'], \learning\LearningSetting::$sellers) === FALSE) {
			return $eStructureCommunity;
		}

		return \structure\StructureLib::getById(\learning\LearningSetting::$sellers[$eStructureCommunity['id']]);

	}

	/**
	 * Le taux de TVA d'une place, celui de son vendeur. Un réseau qui vend ses places règle le sien
	 * (`structure\CommunityLib::getLearningVatRate()`). Un vendeur désigné tient le sien sur son
	 * produit `SELLER_PRODUCT`, lu par la grille de la structure, qui rend 0 % hors TVA : l'exonération
	 * d'une formation tient à l'attestation du vendeur (CGI, art. 261, 4, 4°, a, jusqu'au 31/12/2026 ;
	 * CIBS, art. L213-93 à partir du 01/01/2027), et sa situation se règle par sa donnée. Sans ce
	 * produit, la place reste exonérée comme sur un réseau sans réglage, et l'équipe en est avertie.
	 */
	public static function getVatRate(\structure\Structure $eStructureCommunity): float {

		$eStructureSeller = self::getSeller($eStructureCommunity);

		if($eStructureSeller->is($eStructureCommunity)) {
			return \structure\CommunityLib::getLearningVatRate($eStructureCommunity);
		}

		return self::getSellerVatRate($eStructureSeller, self::getSellerProduct($eStructureSeller));

	}

	/**
	 * Le taux de TVA qui s'ajoute au prix d'une place quand un vendeur la facture hors taxes (`getAmountDue()`). NULL
	 * quand le réseau vend ses places ou que le vendeur vend sans TVA : le prix est alors ce que paie le stagiaire.
	 */
	public static function getVatRateExcluded(\structure\Structure $eStructureCommunity): ?float {

		if(self::getSeller($eStructureCommunity)->is($eStructureCommunity)) {
			return NULL;
		}

		$vatRate = self::getVatRate($eStructureCommunity);

		return ($vatRate > 0.0) ? $vatRate : NULL;

	}

	private static function getSellerVatRate(\structure\Structure $eStructureSeller, \product\Product $eProduct): float {

		// Un vendeur qui n'est pas redevable, réglage vide compris, vend sans TVA, comme la vente le décidera (`\selling\SaleLib::fillVat()`)
		if(
			$eProduct->empty() or
			$eStructureSeller->conf()['hasVat'] !== TRUE
		) {
			return 0.0;
		}

		return \product\ProductSetting::getVatRate($eStructureSeller, $eProduct['vat']);

	}

	/**
	 * Le produit qui porte l'article d'une place chez un vendeur désigné. Un vendeur sans ce produit
	 * vend quand même : la personne qui paie n'y peut rien, et l'équipe en est avertie.
	 */
	private static function getSellerProduct(\structure\Structure $eStructureSeller): \product\Product {

		$eProduct = \product\Product::model()
			->select(\product\Product::getSelectionWithoutPlant())
			->whereStructure($eStructureSeller)
			->whereReference(\learning\LearningSetting::SELLER_PRODUCT)
			->whereStatus(\product\Product::ACTIVE)
			->get();

		if($eProduct->empty()) {
			trigger_error('Missing product '.\learning\LearningSetting::SELLER_PRODUCT.' in seller structure #'.$eStructureSeller['id'].', learning seat sold without product', E_USER_WARNING);
		}

		return $eProduct;

	}

	/**
	 * Une structure qui vend des places : un réseau, ou le vendeur désigné d'un réseau. Seules leurs
	 * ventes peuvent porter une place.
	 */
	public static function isSeller(\structure\Structure $eStructure): bool {

		return (
			$eStructure->isCommunity() or
			in_array($eStructure['id'], \learning\LearningSetting::$sellers, TRUE)
		);

	}

	/**
	 * Les ventes d'une place. Un rattachement peut être resté sans sa vente, supprimée avant que `deleteBySale()` n'existe :
	 * il n'est lu ni ici, ni par `fillPaidSale()` ou `fillRefunded()`, et part à la purge (`deleteWithoutSale()`).
	 */
	public static function getByDateEnrollment(\learning\DateEnrollment $eDateEnrollment): \Collection {

		return DateEnrollmentSale::model()
			->select(DateEnrollmentSale::getSelection() + [
				'sale' => ['structure', 'preparationStatus', 'paymentStatus', 'paymentAmount', 'taxes', 'priceExcludingVat', 'priceIncludingVat', 'customer']
			])
			->join(\selling\Sale::model(), 'm1.sale = m2.id')
			->where('m1.dateEnrollment', $eDateEnrollment)
			->getCollection();

	}

	/**
	 * Le lien où la personne paie sa place. La ligne se relit sous verrou : deux clics rendent le même
	 * lien. Un lien actif au même montant et vers la même page se reprend, sinon les liens de la ligne
	 * se retirent et une vente neuve se crée, l'ancienne restant pour un paiement tardif. Une ligne
	 * partie payer ne reçoit pas de lien sur une date dont les places sont prises. Seule une ligne qui
	 * doit son prix en reçoit un (`isOwing()`), donc jamais une place en attente, ni une place qu'une
	 * vente a déjà payée sans la payer (`getPaymentState()`). NULL quand rien ne peut encaisser, ou
	 * que Stripe refuse.
	 *
	 * La place que vend une autre structure que le réseau passe d'abord par l'étape « Facturation »
	 * (`DateEnrollmentSaleUi::urlBilling()`), qui revient ici avec `$billed` et le client choisi : la
	 * personne elle-même quand `$eCustomerBilling` est vide, sinon l'entreprise qu'elle a nommée.
	 */
	public static function getPaymentUrl(\learning\DateEnrollment $eDateEnrollment, ?string $redirectUrl, bool $billed = FALSE, \selling\Customer $eCustomerBilling = new \selling\Customer()): ?string {

		// Lue avant la transaction, sous laquelle le compte n'est pas relu : un dossier validé depuis chez Stripe laisserait le paiement fermé
		$acceptOnlinePayment = self::acceptOnlinePayment(\structure\StructureLib::getById($eDateEnrollment['date']['course']['community']));

		\learning\DateEnrollment::model()->beginTransaction();

			$eDateEnrollmentLocked = \learning\DateEnrollment::model()
				->select(\learning\DateEnrollment::getSelection() + [
					'date' => ['seats', 'startAt', 'course' => ['name', 'community']]
				])
				->whereId($eDateEnrollment)
				->getForUpdate();

			if(
				$eDateEnrollmentLocked->empty() or
				$eDateEnrollmentLocked->isOwing() === FALSE
			) {
				\learning\DateEnrollment::model()->commit();
				return NULL;
			}

			// Une place qu'une vente a déjà payée sans la payer, en partie ou à un autre prix, se règle
			// sur cette vente : une vente neuve au prix entier la ferait payer deux fois, quel que soit
			// l'appelant.
			if(\learning\DateEnrollmentLib::getPaymentState($eDateEnrollmentLocked) === 'paid') {
				\learning\DateEnrollment::model()->commit();
				return NULL;
			}

			$eStructureCommunity = \structure\StructureLib::getById($eDateEnrollmentLocked['date']['course']['community']);

			if($acceptOnlinePayment === FALSE) {
				\learning\DateEnrollment::model()->commit();
				return NULL;
			}

			$eLinkActive = self::getActiveLink($eDateEnrollmentLocked);

			if(
				$eLinkActive->notEmpty() and
				// Le prix de la place se compare à celui de sa vente, hors taxes chez un vendeur, et non au montant du lien : la TVA qu'y
				// ajoute la vente dépend de son client et du régime du vendeur, que la place ne connaît pas
				round(self::getSalePrice($eLinkActive['sale']), 2) === round($eDateEnrollmentLocked['price'], 2) and
				$eLinkActive['redirectUrl'] === $redirectUrl and
				self::isBilledTo($eLinkActive['sale'], $billed, $eCustomerBilling)
			) {
				\learning\DateEnrollment::model()->commit();
				return $eLinkActive['url'];
			}

			if($eDateEnrollmentLocked->isPaying()) {

				$eDate = $eDateEnrollmentLocked['date'];

				\learning\DateEnrollmentLib::fillCounts(new \Collection([$eDate]));

				if(
					$eDate['seats'] !== NULL and
					$eDate['taken'] >= $eDate['seats']
				) {
					\learning\DateEnrollment::model()->commit();
					return NULL;
				}

			}

			if(
				$billed === FALSE and
				self::getSeller($eStructureCommunity)->is($eStructureCommunity) === FALSE
			) {
				\learning\DateEnrollment::model()->commit();
				return \Lime::getUrl().DateEnrollmentSaleUi::urlBilling($eDateEnrollmentLocked, $redirectUrl);
			}

			self::deactivateLinks($eDateEnrollmentLocked);

			$eSale = self::createSale($eDateEnrollmentLocked, $eStructureCommunity, $eCustomerBilling);

		\learning\DateEnrollment::model()->commit();

		// Le lien se crée après le commit de la vente : un refus de Stripe laisse une vente sans lien,
		// que la purge efface avec la ligne, et ne défait rien de ce que l'appelant a écrit.
		$eSale = \selling\SaleLib::getById($eSale['id']);

		$eLink = new Link([
			'source' => Link::SALE,
			'partner' => Link::STRIPE,
			'sale' => $eSale,
			'amountIncludingVat' => $eSale['priceIncludingVat'],
			'validUntil' => date('Y-m-d', \Clock::shift('NOW + '.\learning\LearningSetting::PAYING_KEEP_DAYS.' DAYS')),
			'redirectUrl' => $redirectUrl
		]);

		try {
			LinkLib::create($eLink);
		}
		catch(\Exception $exception) {
			trigger_error('Payment link not created for learning date enrollment #'.$eDateEnrollment['id'].': '.$exception->getMessage(), E_USER_WARNING);
			return NULL;
		}

		return $eLink['url'];

	}

	/**
	 * La place que l'étape « Facturation » reçoit par son jeton : une place qui doit son prix, vendue par une autre
	 * structure que son réseau. Le jeton d'une place partie payer arrive ici avant l'accusé de son paiement, dans
	 * l'adresse où la personne est renvoyée depuis le formulaire (`getPaymentUrl()`) : l'étape ne montre que ce
	 * que la personne a saisi et la fiche légale de la structure au nom de laquelle elle s'inscrit.
	 */
	public static function getForBilling(string $token): \learning\DateEnrollment {

		if(strlen($token) !== 30 or ctype_xdigit($token) === FALSE) {
			return new \learning\DateEnrollment();
		}

		$select = \learning\DateEnrollment::getSelection();
		$select['structure'] = ['name', 'legalName', 'siret', 'legalStreet1', 'legalStreet2', 'legalPostcode', 'legalCity'];
		$select['date'] = ['startAt', 'endAt', 'course' => ['name', 'community' => ['name']]];

		$eDateEnrollment = \learning\DateEnrollment::model()
			->select($select)
			->whereToken($token)
			->get();

		if(
			$eDateEnrollment->empty() or
			$eDateEnrollment->isOwing() === FALSE or
			self::getSeller($eDateEnrollment['date']['course']['community'])->is($eDateEnrollment['date']['course']['community'])
		) {
			return new \learning\DateEnrollment();
		}

		return $eDateEnrollment;

	}

	/**
	 * La fiche que l'étape « Facturation » propose pour une entreprise : celle que le vendeur tient déjà au SIRET
	 * de la structure au nom de laquelle la personne s'inscrit, sinon une fiche neuve remplie de sa fiche légale.
	 * L'adresse que l'annuaire donne pour son SIRET se propose sous `electronicAddressDirectory`, comme sur la fiche
	 * d'un client (`selling/customer`).
	 */
	public static function getBillingCustomer(\learning\DateEnrollment $eDateEnrollment): \selling\Customer {

		$eStructureSeller = self::getSeller($eDateEnrollment['date']['course']['community']);

		$eCustomer = self::getBillingCustomerByStructure($eStructureSeller, $eDateEnrollment);
		$eCustomer['electronicAddressDirectory'] = self::getDirectoryElectronicAddress($eStructureSeller, $eCustomer);

		return $eCustomer;

	}

	private static function getBillingCustomerByStructure(\structure\Structure $eStructureSeller, \learning\DateEnrollment $eDateEnrollment): \selling\Customer {

		$eStructure = $eDateEnrollment['structure'];

		if($eStructure->empty()) {
			return new \selling\Customer([
				'structure' => $eStructureSeller,
				'type' => \selling\Customer::PRO,
				'invoiceCountry' => $eStructureSeller['legalCountry'],
				'commercialName' => $eDateEnrollment['structureName'],
				'siret' => NULL,
				'invoiceStreet1' => NULL,
				'invoiceStreet2' => NULL,
				'invoicePostcode' => NULL,
				'invoiceCity' => NULL,
				'electronicAddress' => NULL,
			]);
		}

		$eCustomer = self::getCustomerBySiret($eStructureSeller, $eStructure['siret']);

		if($eCustomer->notEmpty()) {
			return $eCustomer;
		}

		return new \selling\Customer([
			'structure' => $eStructureSeller,
			'type' => \selling\Customer::PRO,
			'invoiceCountry' => $eStructureSeller['legalCountry'],
			'commercialName' => $eStructure['legalName'] ?? $eStructure['name'],
			'siret' => $eStructure['siret'],
			'invoiceStreet1' => $eStructure['legalStreet1'],
			'invoiceStreet2' => $eStructure['legalStreet2'],
			'invoicePostcode' => $eStructure['legalPostcode'],
			'invoiceCity' => $eStructure['legalCity'],
			'electronicAddress' => NULL,
		]);

	}

	/**
	 * L'adresse que l'annuaire donne pour le SIREN d'une fiche qui n'en a pas, lue avec le partenaire du vendeur, qui
	 * émet la facture, dans sa base : la connexion d'avant est rendue à la page. NULL hors de France, sans SIRET, pour
	 * un vendeur sans facturation électronique, et pour une plateforme muette (`invoicing\PlatformLib::getDefaultForSiren()`).
	 */
	private static function getDirectoryElectronicAddress(\structure\Structure $eStructureSeller, \selling\Customer $eCustomer): ?string {

		if(
			$eCustomer['electronicAddress'] !== NULL or
			$eCustomer['siret'] === NULL or
			$eCustomer['invoiceCountry']->isFrance() === FALSE or
			$eStructureSeller->conf(\structure\Feature::class)['hasPdp'] === FALSE
		) {
			return NULL;
		}

		return \structure\StructureLib::keepConnection(function() use($eStructureSeller, $eCustomer) {

			\structure\StructureLib::connectDatabase($eStructureSeller);

			return \invoicing\PlatformLib::getDefaultForSiren($eCustomer->siren());

		});

	}

	/**
	 * La fiche que le vendeur tient à ce SIRET, hors des fiches nées d'une place (`DateEnrollmentSale::customerCreated`) :
	 * l'étape « Facturation » en crée une avec ce que la personne saisit, et un tiers qui tape le SIRET d'une
	 * autre structure poserait sinon son nom, son adresse et son e-mail sur la facture des membres de celle-ci.
	 */
	private static function getCustomerBySiret(\structure\Structure $eStructureSeller, ?string $siret): \selling\Customer {

		if($siret === NULL) {
			return new \selling\Customer();
		}

		return \selling\Customer::model()
			->select(\selling\Customer::getSelection())
			->whereStructure($eStructureSeller)
			->whereType(\selling\Customer::PRO)
			->whereSiret($siret)
			->whereStatus(\selling\Customer::ACTIVE)
			->whereId('NOT IN', new \selling\SaleModel()
				->select('customer')
				->whereStructure($eStructureSeller)
				->whereCustomer('!=', NULL)
				->whereId('IN', new DateEnrollmentSaleModel()->select('sale')->whereCustomerCreated(TRUE)->getSql('t'))
				->getSql())
			->sort(['id' => SORT_ASC])
			->get();

	}

	/**
	 * L'étape « Facturation » envoyée : la personne elle-même, ou l'entreprise qu'elle nomme, dont le SIRET et
	 * l'adresse sont exigés, une facture électronique ne partant pas sans eux. Rend l'adresse du paiement (`getPaymentUrl()`), NULL avec un fail.
	 */
	public static function bill(\learning\DateEnrollment $eDateEnrollment, array $input, ?string $redirectUrl): ?string {

		$eStructureSeller = self::getSeller($eDateEnrollment['date']['course']['community']);

		$fw = new \FailWatch();

		$eCustomerBilling = (($input['category'] ?? NULL) === \selling\Customer::PRO)
			? self::buildBillingCustomer($eStructureSeller, $eDateEnrollment, $input, $fw)
			: new \selling\Customer();

		if($fw->ok() === FALSE) {
			return NULL;
		}

		$paymentUrl = self::getPaymentUrl($eDateEnrollment, $redirectUrl, TRUE, $eCustomerBilling);

		if($paymentUrl === NULL) {
			DateEnrollmentSale::fail('billing');
		}

		return $paymentUrl;

	}

	/**
	 * La fiche de l'entreprise que la personne nomme. Les refus de la fiche vont à `$fw`.
	 *
	 * La fiche que le vendeur tient déjà à ce SIRET ne se reprend que pour la structure au nom de laquelle la
	 * personne s'inscrit, dont elle est membre (`DateEnrollment::structure`, étape `owned`) : la facture part en
	 * PDF à l'adresse de l'inscription avec la raison sociale et l'adresse de la fiche, et un SIRET quelconque
	 * ouvrirait celles d'un autre client. Ailleurs, une fiche neuve porte ce que la personne a saisi.
	 */
	private static function buildBillingCustomer(\structure\Structure $eStructureSeller, \learning\DateEnrollment $eDateEnrollment, array $input, \FailWatch $fw): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => $eStructureSeller,
			'user' => new \user\User(),
		]);

		// La raison sociale saisie nomme aussi la fiche, que la liste des clients du vendeur affiche
		$input['legalName'] = $input['commercialName'] ?? NULL;
		$input['deliveryCountry'] = $input['invoiceCountry'] ?? NULL;
		$input['email'] = $eDateEnrollment->getEmail();

		$properties = ['category', 'commercialName', 'legalName', 'deliveryCountry', 'invoiceCountry', 'invoiceStreet1', 'invoiceStreet2', 'invoicePostcode', 'invoiceCity', 'siret', 'email'];

		// Une raison sociale vide se refuse par le message de l'étape : celui de la fiche d'un client s'adresse au vendeur
		if(
			is_string($input['legalName']) === FALSE or
			trim($input['legalName']) === ''
		) {
			DateEnrollmentSale::fail('commercialName', wrapper: 'commercialName');
			$properties = array_values(array_diff($properties, ['commercialName', 'legalName']));
		}

		$eCustomer->build($properties, $input, new \PropertyList('create'));

		// Le SIRET est facultatif sur la fiche d'un client, et exigé ici
		if(
			$fw->has('Customer::siret.check') === FALSE and
			$eCustomer['siret'] === NULL
		) {
			DateEnrollmentSale::fail('siret', wrapper: 'siret');
		}

		self::buildBillingElectronicAddress($eCustomer, $input);

		// L'adresse de facturation aussi : la fiche d'un client refuse une adresse incomplète (`Customer::invoiceAddress.empty`), mais accepte une adresse vide.
		// Une ligne refusée par sa longueur n'est pas posée sur la fiche, d'où le `?? NULL`
		if(
			$fw->has('Customer::invoiceAddress.empty') === FALSE and
			($eCustomer['invoiceStreet1'] ?? NULL) === NULL and
			($eCustomer['invoicePostcode'] ?? NULL) === NULL and
			($eCustomer['invoiceCity'] ?? NULL) === NULL
		) {
			DateEnrollmentSale::fail('invoiceAddress', wrapper: 'invoiceAddress');
		}

		if(
			$eCustomer['siret'] === NULL or
			$eDateEnrollment['structure']->empty() or
			$eDateEnrollment['structure']['siret'] !== $eCustomer['siret']
		) {
			return $eCustomer;
		}

		$eCustomerExisting = self::getCustomerBySiret($eStructureSeller, $eCustomer['siret']);

		return $eCustomerExisting->empty() ? $eCustomer : $eCustomerExisting;

	}

	/**
	 * L'adresse de facturation électronique, après le SIRET : le champ arrive pré-rempli par l'annuaire au SIRET
	 * proposé (`getBillingCustomer()`), et reste tel quand la personne change ou vide le SIRET. Sans SIRET, son refus
	 * suffit. Une adresse d'un autre SIREN se refuse par le message de l'étape, celui de la fiche d'un client
	 * s'adressant au vendeur ; le reste des étapes de la fiche (annuaire, adresse active) s'applique tel quel.
	 */
	private static function buildBillingElectronicAddress(\selling\Customer $eCustomer, array $input): void {

		// Un SIRET refusé par `Customer::siret.check` n'est pas posé sur la fiche, d'où le `?? NULL`
		if(($eCustomer['siret'] ?? NULL) === NULL) {
			$eCustomer['electronicAddress'] = NULL;
			return;
		}

		$electronicAddress = $input['electronicAddress'] ?? NULL;

		if(
			is_string($electronicAddress) and
			trim($electronicAddress) !== '' and
			\invoicing\ElectronicAddressLib::checkValue(trim($electronicAddress), $eCustomer['siret']) === FALSE
		) {
			DateEnrollmentSale::fail('electronicAddress', wrapper: 'electronicAddress');
			return;
		}

		$eCustomer->build(['electronicAddress'], $input, new \PropertyList('create'));

	}

	/**
	 * Le lien actif d'une place se reprend au retour de l'étape « Facturation » quand sa vente est adressée au
	 * client choisi : une personne qui revient en arrière et change de choix paie une vente neuve.
	 */
	private static function isBilledTo(\selling\Sale $eSale, bool $billed, \selling\Customer $eCustomerBilling): bool {

		if($billed === FALSE) {
			return TRUE;
		}

		$eCustomer = \selling\CustomerLib::getById(\selling\SaleLib::getById($eSale['id'])['customer']['id']);

		return $eCustomerBilling->empty()
			? ($eCustomer['type'] === \selling\Customer::PRIVATE)
			: $eCustomerBilling->is($eCustomer);

	}

	private static function getActiveLink(\learning\DateEnrollment $eDateEnrollment): Link {

		return Link::model()
			->select(Link::getSelection())
			->whereSale('IN', new DateEnrollmentSaleModel()
				->select('sale')
				->whereDateEnrollment($eDateEnrollment)
				->getSql())
			->whereStatus(Link::ACTIVE)
			->sort(['id' => SORT_DESC])
			->get();

	}

	private static function deactivateLinks(\learning\DateEnrollment $eDateEnrollment): void {

		$cDateEnrollmentSale = self::getByDateEnrollment($eDateEnrollment);

		foreach($cDateEnrollmentSale as $eDateEnrollmentSale) {
			LinkLib::deleteByElement($eDateEnrollmentSale['sale']);
		}

	}

	/**
	 * La vente d'une place, chez son vendeur (`getSeller()`) : un article au nom de la formation, au
	 * prix de la ligne, au taux du vendeur (`getVatRate()`), sans produit chez un réseau qui vend ses
	 * places, sur le produit `SELLER_PRODUCT` chez un vendeur désigné. Le client est celui du compte,
	 * ou de l'adresse, chez le vendeur, sinon il se crée, et ne part avec la vente que dans ce cas.
	 *
	 * Le prix de la ligne est ce que `isPaid()` compare au total (`getSalePrice()`) : la vente se tient
	 * donc dans les taxes de ce prix, toutes taxes comprises chez un réseau, hors taxes chez un vendeur
	 * désigné, quel que soit le client, et sans la remise du client. Le lien encaisse son total toutes
	 * taxes comprises.
	 * Hors taxes, un prix ne se retrouve pas toujours au centime après la TVA : à 20 %,
	 * 25,02 € donnent 30,02 € et 25,03 € donnent 30,04 €.
	 */
	private static function createSale(\learning\DateEnrollment $eDateEnrollment, \structure\Structure $eStructureCommunity, \selling\Customer $eCustomerBilling = new \selling\Customer()): \selling\Sale {

		$eStructure = self::getSeller($eStructureCommunity);

		if($eStructure->is($eStructureCommunity)) {
			$eProduct = new \product\Product();
			$vatRate = \structure\CommunityLib::getLearningVatRate($eStructureCommunity);
			$taxes = \selling\Sale::INCLUDING;
		} else {
			$eProduct = self::getSellerProduct($eStructure);
			$vatRate = self::getSellerVatRate($eStructure, $eProduct);
			$taxes = \selling\Sale::EXCLUDING;
		}

		if($eCustomerBilling->empty()) {
			[$eCustomer, $customerCreated] = self::getCustomer($eDateEnrollment, $eStructure);
		} else if($eCustomerBilling->exists()) {
			[$eCustomer, $customerCreated] = [$eCustomerBilling, FALSE];
		} else {
			\selling\CustomerLib::create($eCustomerBilling);
			[$eCustomer, $customerCreated] = [$eCustomerBilling, TRUE];
		}

		$eSale = new \selling\Sale([
			'structure' => $eStructure,
			'customer' => $eCustomer,
			'profile' => \selling\Sale::SALE,
		]);

		$fw = new \FailWatch();

		$eSale->build(\selling\SaleLib::getPropertiesCreate()($eSale), [
			'customer' => $eCustomer['id'],
			'deliveredAt' => substr($eDateEnrollment['date']['startAt'], 0, 10),
			// Partie payer, la personne n'est pas inscrite : sa vente ne compte pas avant un règlement (`synchronize()`)
			'preparationStatus' => $eDateEnrollment->isPaying() ? \selling\Sale::DRAFT : \selling\Sale::CONFIRMED,
		], new \PropertyList('create'));

		$fw->validate();

		$eSale['taxes'] = $taxes;
		$eSale['discountPercent'] = 0;

		$eSale['cItemCreate'] = new \Collection([
			new \selling\Item([
				'sale' => $eSale,
				'structure' => $eStructure,
				'name' => $eDateEnrollment['date']['course']['name'],
				'product' => $eProduct,
				'unitPrice' => $eDateEnrollment['price'],
				'unitPriceInitial' => NULL,
				'number' => 1,
				'nature' => \selling\Item::SERVICE,
				'vatRate' => $vatRate,
				'organic' => \selling\Item::NO,
				'qualities' => new \Set(),
				'locked' => \selling\Item::PRICE,
				'packaging' => NULL,
			])
		]);

		\selling\SaleLib::create($eSale);

		self::nameItems($eSale, $eDateEnrollment['date']['course']['name']);

		self::create(new DateEnrollmentSale([
			'structure' => $eStructure,
			'dateEnrollment' => $eDateEnrollment,
			'sale' => $eSale,
			'customerCreated' => $customerCreated,
		]));

		return $eSale;

	}

	/**
	 * Le client d'une ligne et s'il a été créé par ce chemin : trouvé, il compte comme créé quand
	 * une autre vente de place de ce client porte la case, ce qui le laisse partir avec la dernière.
	 *
	 * @return array{0: \selling\Customer, 1: bool}
	 */
	private static function getCustomer(\learning\DateEnrollment $eDateEnrollment, \structure\Structure $eStructure): array {

		$eCustomer = \selling\CustomerLib::getByUserAndStructure($eDateEnrollment['user'], $eStructure);

		// Trouvée par la seule adresse e-mail, que n'importe qui peut taper, la fiche ne prend rien de la ligne.
		if($eCustomer->notEmpty()) {
			self::fillCustomerAddress($eCustomer, $eDateEnrollment, $eStructure);
		} else {
			$eCustomer = \selling\CustomerLib::getByEmailAndStructureKept($eDateEnrollment->getEmail() ?? '', $eStructure);
		}

		if($eCustomer->notEmpty()) {

			$customerCreated = DateEnrollmentSale::model()
				->whereStructure($eStructure)
				->whereCustomerCreated(TRUE)
				->whereSale('IN', \selling\Sale::model()
					->select('id')
					->whereCustomer($eCustomer)
					->getSql())
				->exists();

			return [$eCustomer, $customerCreated];

		}

		$eUser = $eDateEnrollment['user']->notEmpty()
			? \user\UserLib::getById($eDateEnrollment['user'])
			: new \user\User([
				'type' => \user\User::PRIVATE,
				'email' => $eDateEnrollment['email'],
				'phone' => $eDateEnrollment['phone'],
				'firstName' => $eDateEnrollment['firstName'],
				'lastName' => $eDateEnrollment['lastName'],
				'deliveryStreet1' => $eDateEnrollment['deliveryStreet1'],
				'deliveryStreet2' => $eDateEnrollment['deliveryStreet2'],
				'deliveryPostcode' => $eDateEnrollment['deliveryPostcode'],
				'deliveryCity' => $eDateEnrollment['deliveryCity'],
				'deliveryCountry' => new \user\Country(),
			]);

		// Un compte peut ne pas porter l'adresse de la ligne : sans pays, il ne la reçoit pas
		// (`\learning\DateEnrollmentLib::updateUser()`), et une ligne rattachée n'écrit rien sur lui. Elle
		// ne va qu'à la fiche du réseau qui vend, jamais au compte, qui la recopierait sur ses fiches
		// chez les autres structures.
		if($eUser->hasDeliveryAddress() === FALSE) {
			$eUser->merge($eDateEnrollment->extracts(self::PROPERTIES_ADDRESS));
		}

		// La fiche client exige un pays, et `createFromUser()` prend celui de la structure à défaut
		// de celui du compte.
		return [\selling\CustomerLib::createFromUser($eUser, \structure\Community::getLearningStructure($eStructure)), TRUE];

	}

	/**
	 * La fiche que le réseau tient déjà pour le compte de la ligne prend son adresse quand elle n'en
	 * porte aucune, ni de livraison ni de facturation, même incomplète. Rien ne distingue une adresse que
	 * le réseau a saisie de celle d'une inscription précédente : une fiche qui en porte une la garde.
	 *
	 * L'inscription ne demande pas le pays : c'est celui du compte, sinon celui des places du réseau,
	 * comme pour une fiche neuve. Une fiche d'un autre pays ne prend rien, la facture lirait une ville
	 * dans le mauvais pays.
	 */
	private static function fillCustomerAddress(\selling\Customer $eCustomer, \learning\DateEnrollment $eDateEnrollment, \structure\Structure $eStructure): void {

		if($eDateEnrollment['deliveryCity'] === NULL) {
			return;
		}

		$eCountry = \user\UserLib::getById($eDateEnrollment['user'])['deliveryCountry'];

		if($eCountry->empty()) {
			$eCountry = \structure\Community::getLearningStructure($eStructure)['legalCountry'];
		}

		// Relue sous verrou, dans la transaction de la vente : le réseau a pu écrire l'adresse entre-temps.
		$eCustomerLocked = \selling\Customer::model()
			->select(\selling\Customer::getSelection())
			->whereId($eCustomer)
			->getForUpdate();

		$address = $eCustomerLocked->extracts(array_merge(self::PROPERTIES_ADDRESS, ['invoiceStreet1', 'invoiceStreet2', 'invoicePostcode', 'invoiceCity']));

		if(
			$eCustomerLocked['deliveryCountry']->is($eCountry) === FALSE or
			array_filter($address, fn(?string $value) => $value !== NULL) !== []
		) {
			return;
		}

		$eCustomerLocked->merge($eDateEnrollment->extracts(self::PROPERTIES_ADDRESS));

		\selling\CustomerLib::update($eCustomerLocked, self::PROPERTIES_ADDRESS);

	}

	/**
	 * Une vente de la ligne porte un paiement : ni la ligne ni la vente ne s'effacent.
	 */
	public static function hasPaidSale(\learning\DateEnrollment $eDateEnrollment): bool {

		$cDateEnrollmentSale = self::getByDateEnrollment($eDateEnrollment);

		foreach($cDateEnrollmentSale as $eDateEnrollmentSale) {

			if($eDateEnrollmentSale['sale']->acceptDeletePaymentStatus() === FALSE) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/**
	 * `hasPaidSale()` pour toute une liste, en une requête : `paidSale` passe à TRUE sur chaque ligne
	 * qu'une vente payée retient, `cSalePaid` porte ces ventes et `paymentReceived` la somme qu'elles
	 * ont reçue. `\learning\CommunityLib::fillPaidSale()` a déjà posé FALSE et 0 partout.
	 *
	 * Pose aussi `eSaleSettle` sur chaque ligne lue : la vente dont l'équipe change le règlement pour
	 * solder la place, vide sinon. C'est la seule vente payée de la ligne, à son prix, pas encore
	 * réglée en entier, que la personne connectée peut régler (`canWrite()`, `acceptUpdatePayment()`).
	 * Une vente à un autre prix que la place, ou une place réglée par deux ventes, ne se soldent pas
	 * par ce geste : régler une vente à son montant ne paierait pas la place.
	 */
	public static function fillPaidSale(\Collection $cDateEnrollment): void {

		if($cDateEnrollment->empty()) {
			return;
		}

		$cDateEnrollmentIndexed = $cDateEnrollment->find(indexByKey: 'id', clone: FALSE);
		$cDateEnrollmentIndexed->setColumn('eSaleSettle', new \selling\Sale());
		// Une collection par ligne : une valeur seule serait la même instance sur toutes.
		$cDateEnrollmentIndexed->setColumn('cSalePaid', fn() => new \Collection());

		$cDateEnrollmentSale = DateEnrollmentSale::model()
			->select([
				'dateEnrollment',
				'sale' => ['document', 'structure', 'profile', 'preparationStatus', 'closed', 'invoice', 'paymentStatus', 'paymentAmount', 'taxes', 'priceExcludingVat', 'priceIncludingVat']
			])
			->join(\selling\Sale::model(), 'm1.sale = m2.id')
			->where('m1.dateEnrollment', 'IN', $cDateEnrollmentIndexed)
			->sort(['m1.sale' => SORT_ASC])
			->getCollection();

		$cDateEnrollmentPaid = new \Collection();

		foreach($cDateEnrollmentSale as $eDateEnrollmentSale) {

			$eSale = $eDateEnrollmentSale['sale'];

			if($eSale->acceptDeletePaymentStatus()) {
				continue;
			}

			$eDateEnrollment = $cDateEnrollmentIndexed[$eDateEnrollmentSale['dateEnrollment']['id']];

			if($eDateEnrollment['paidSale'] === FALSE) {
				$eDateEnrollment['paidSale'] = TRUE;
				$cDateEnrollmentPaid[$eDateEnrollment['id']] = $eDateEnrollment;
			}

			// `paymentAmount` admet le vide sur une vente payée, qui ne compte alors aucun montant reçu.
			$eDateEnrollment['paymentReceived'] = round($eDateEnrollment['paymentReceived'] + ($eSale['paymentAmount'] ?? 0.0), 2);
			$eDateEnrollment['cSalePaid'][$eSale['id']] = $eSale;

		}

		$cSaleSettle = new \Collection();

		foreach($cDateEnrollmentPaid as $eDateEnrollment) {

			$eSale = $eDateEnrollment['cSalePaid']->first();

			$eDateEnrollment['paymentExpected'] = self::getExpected($eDateEnrollment, $eSale);

			if(
				$eDateEnrollment['cSalePaid']->count() === 1 and
				$eDateEnrollment['price'] !== NULL and
				round(self::getSalePrice($eSale), 2) === round($eDateEnrollment['price'], 2) and
				$eSale['paymentStatus'] !== \selling\Sale::PAID and
				$eSale->canWrite()
			) {
				$eSale['cPayment'] = new \Collection();
				$cSaleSettle[$eSale['id']] = $eSale;
				$eDateEnrollment['eSaleSettle'] = $eSale;
			}

		}

		if($cSaleSettle->empty()) {
			return;
		}

		// Ce que lit `acceptUpdatePayment()` des règlements : un remboursement Stripe déjà envoyé.
		$cPayment = Payment::model()
			->select(['sale', 'onlineCheckoutId'])
			->whereSale('IN', $cSaleSettle)
			->getCollection();

		foreach($cPayment as $ePayment) {
			$cSaleSettle[$ePayment['sale']['id']]['cPayment']->append($ePayment);
		}

		foreach($cDateEnrollmentPaid as $eDateEnrollment) {

			if(
				$eDateEnrollment['eSaleSettle']->notEmpty() and
				$eDateEnrollment['eSaleSettle']->acceptUpdatePayment() === FALSE
			) {
				$eDateEnrollment['eSaleSettle'] = new \selling\Sale();
			}

		}

	}

	/**
	 * Le lien de la ligne ne se paie plus. Avec `$delete`, sur une ligne partie payer, ses ventes sans
	 * paiement partent avec leur client créé pour elles, s'il n'a plus d'autre vente. Un retrait que
	 * Stripe refuse se signale sans bloquer : un paiement tardif arriverait encore sur la ligne.
	 */
	public static function cancelPayment(\learning\DateEnrollment $eDateEnrollment, bool $delete): void {

		$cDateEnrollmentSale = self::getByDateEnrollment($eDateEnrollment);

		foreach($cDateEnrollmentSale as $eDateEnrollmentSale) {

			$eSale = $eDateEnrollmentSale['sale'];

			try {
				LinkLib::deleteByElement($eSale);
			}
			catch(\Exception $exception) {
				trigger_error('Payment link of sale #'.$eSale['id'].' still active after learning cancel: '.$exception->getMessage(), E_USER_WARNING);
			}

			if(
				$delete === FALSE or
				$eSale->acceptDeletePaymentStatus() === FALSE
			) {
				continue;
			}

			self::deleteSale($eDateEnrollmentSale);

		}

		if($delete) {
			self::deleteWithoutSale($eDateEnrollment);
		}

	}

	private static function deleteWithoutSale(\learning\DateEnrollment $eDateEnrollment): void {

		$cDateEnrollmentSale = DateEnrollmentSale::model()
			->select('id')
			->join(\selling\Sale::model(), 'm1.sale = m2.id', 'LEFT')
			->where('m1.dateEnrollment', $eDateEnrollment)
			->where('m2.id IS NULL')
			->getCollection();

		foreach($cDateEnrollmentSale as $eDateEnrollmentSale) {
			self::delete($eDateEnrollmentSale);
		}

	}

	/**
	 * La vente que son vendeur supprime (`\selling\SaleLib::delete()`) emporte son rattachement : la personne qui revient
	 * payer reçoit une vente neuve, et la purge efface une inscription abandonnée.
	 */
	public static function deleteBySale(\selling\Sale $eSale): void {

		$eDateEnrollmentSale = DateEnrollmentSale::model()
			->select('id')
			->whereSale($eSale)
			->get();

		if($eDateEnrollmentSale->notEmpty()) {
			self::delete($eDateEnrollmentSale);
		}

	}

	private static function deleteSale(DateEnrollmentSale $eDateEnrollmentSale): void {

		$eSale = \selling\SaleLib::getById($eDateEnrollmentSale['sale']['id']);
		$eCustomer = $eSale['customer'];

		DateEnrollmentSale::model()->beginTransaction();
		\selling\Sale::model()->beginTransaction();

			// Une vente payée depuis que cancelPayment() l'a lue garde sa ligne : sans elle, le paiement n'aurait plus d'inscription
			if(
				\selling\Sale::model()->reloadForUpdate($eSale, ['paymentStatus']) === FALSE or
				$eSale->acceptDeletePaymentStatus() === FALSE
			) {
				\selling\Sale::model()->commit();
				DateEnrollmentSale::model()->commit();
				return;
			}

			self::delete($eDateEnrollmentSale);

			\selling\SaleLib::delete($eSale);

			if(
				$eDateEnrollmentSale['customerCreated'] and
				\selling\Sale::model()->whereCustomer($eCustomer)->exists() === FALSE
			) {
				\selling\CustomerLib::delete(\selling\CustomerLib::getById($eCustomer['id']));
			}

		\selling\Sale::model()->commit();
		DateEnrollmentSale::model()->commit();

	}

	/**
	 * Au rattachement d'une ligne à un compte, ses ventes suivent la ligne gardée.
	 */
	public static function moveEnrollment(\learning\DateEnrollment $eDateEnrollmentFrom, \learning\DateEnrollment $eDateEnrollmentTo): void {

		// Toutes les ventes de la ligne écartée à la fois : un tableau, `select()` n'écrivant qu'une ligne.
		DateEnrollmentSale::model()
			->whereDateEnrollment($eDateEnrollmentFrom)
			->update(['dateEnrollment' => $eDateEnrollmentTo]);

	}

	/**
	 * Le paiement d'une vente de place a changé (`SaleLib::update()`, remboursement ou contestation
	 * Stripe) : la ligne reçoit le verdict. Elle est payée quand la vente est réglée, du montant de son
	 * prix, même en trop pour une ligne partie payer (`isPaid()`), et que Stripe n'en a pas rendu ou
	 * perdu le tout (`stripe\Charge::getLost()`). Un paiement
	 * que la règle ne prend pas, sur une ligne qui n'est pas payée, se signale une fois au réseau, sans
	 * rien changer : à la liste des inscrits, ou à la vente pour une ligne partie payer, qui ne paraît
	 * dans aucune liste. Une ligne payée que son verdict laisse partie payer (`synchronizePaid()`, date
	 * passée) est signalée de même, à la vente. Un remboursement ou une contestation (`$fromRefund`)
	 * ne change pas l'état de la vente et ne connait pas celui d'avant : il ne se signale jamais comme
	 * un paiement reçu, sans quoi chaque montant remboursé renverrait l'e-mail. `$paymentStatusOld` ne
	 * suffit pas à le dire, une vente de place naissant sans état de paiement (NULL). Sous la
	 * transaction de la vente.
	 *
	 * Le premier règlement reçu, même partiel et quelle que soit la voie qui l'écrit, confirme la vente en brouillon :
	 * elle compte alors comme une vente. Celle que son vendeur a remise en brouillon après un règlement y reste.
	 *
	 * Un paiement reçu est annoncé à l'équipe, qu'il règle la place ou non (`announce()`).
	 */
	public static function synchronize(\selling\Sale $eSale, ?string $paymentStatusOld, bool $fromRefund = FALSE): void {

		$eDateEnrollmentSale = DateEnrollmentSale::model()
			->select(DateEnrollmentSale::getSelection())
			->whereSale($eSale)
			->get();

		if($eDateEnrollmentSale->empty()) {
			return;
		}

		$eSaleLocked = \selling\Sale::model()
			->select(['id', 'preparationStatus', 'paymentStatus', 'paymentAmount', 'taxes', 'priceExcludingVat', 'priceIncludingVat'])
			->whereId($eSale)
			->getForUpdate();

		$eDateEnrollment = \learning\DateEnrollment::model()
			->select(\learning\DateEnrollment::getSelection())
			->whereId($eDateEnrollmentSale['dateEnrollment'])
			->getForUpdate();

		$received = [\selling\Sale::PAID, \selling\Sale::PARTIAL_PAID, \selling\Sale::OVERPAID];

		$isReceived = (
			$fromRefund === FALSE and
			in_array($eSaleLocked['paymentStatus'], $received, TRUE) and
			in_array($paymentStatusOld, $received, TRUE) === FALSE
		);

		if(
			$isReceived and
			$eSaleLocked['preparationStatus'] === \selling\Sale::DRAFT
		) {
			// Relue : l'élément de l'appelant ne contient pas toujours ce que l'historique et la signature lisent
			$eSaleConfirmed = \selling\SaleLib::getById($eSale['id']);
			$eSaleConfirmed['preparationStatus'] = \selling\Sale::CONFIRMED;
			\selling\SaleLib::update($eSaleConfirmed, ['preparationStatus'], keepLinks: TRUE);

			// `SaleLib::update()`, qui appelle ici, peut encore signer la vente depuis l'élément de l'appelant
			$eSale['preparationStatus'] = \selling\Sale::CONFIRMED;
		}

		if($eDateEnrollment->empty()) {
			return;
		}

		// Une place payée à son prix, puis réglée en trop, est à vérifier. Celle qu'un trop-perçu a confirmée reste payée
		$isOverpaidSince = (
			$eDateEnrollment->isPaid() and
			$paymentStatusOld === \selling\Sale::PAID and
			$eSaleLocked['paymentStatus'] === \selling\Sale::OVERPAID
		);

		if(
			$isOverpaidSince === FALSE and
			self::isPaid($eSaleLocked, $eDateEnrollment)
		) {

			if($eDateEnrollment->isPaid() === FALSE) {

				// Restée partie payer, sur une date passée, la ligne ne paraît dans aucune liste
				if(\learning\DateEnrollmentLib::synchronizePaid($eDateEnrollment, TRUE) === 'payingUnmatched') {
					self::sendPayingUnmatched($eDateEnrollment, $eSale);
				}

				if($fromRefund === FALSE) {
					self::announce($eDateEnrollment, $eSale);
				}

			}

			return;

		}

		if($eDateEnrollment->isPaid()) {

			if(self::isPaidByOther($eDateEnrollment, $eSale) === FALSE) {
				\learning\DateEnrollmentLib::synchronizePaid($eDateEnrollment, FALSE);
			}

			return;

		}

		if($isReceived) {

			if($eDateEnrollment->isPaying()) {
				self::sendPayingUnmatched($eDateEnrollment, $eSale);
			} else {
				\learning\DateEnrollmentLib::sendPaymentUnmatched($eDateEnrollment);
			}

			self::announce($eDateEnrollment, $eSale);

		}

	}

	/**
	 * Un paiement reçu, dans le salon des formations de l'équipe, pour les réseaux de
	 * `LearningSetting::$structuresPaymentAnnounced`. Après le commit : un paiement que sa transaction annule n'est pas
	 * annoncé, et l'envoi ne retient aucun verrou. Une fois par vente et par transaction, sur son dernier état.
	 *
	 * Une exception du rappel ferait lever `commit()` sur un paiement enregistré, un 500 au webhook de Stripe ou une
	 * erreur à l'équipe : elle s'enregistre, et le paiement reste un succès.
	 */
	private static function announce(\learning\DateEnrollment $eDateEnrollment, \selling\Sale $eSale): void {

		$paid = $eDateEnrollment->isPaid();
		$taken = $eDateEnrollment->isTaken();

		\selling\Sale::model()->afterCommit('learning-payment-'.$eSale['id'], function() use($eDateEnrollment, $eSale, $paid, $taken): void {

			try {

				$eDate = \learning\DateLib::getById($eDateEnrollment['date']['id']);

				// Le réseau de la formation, et non la structure de la vente, qui peut en vendre les places (`getSeller()`)
				if(in_array($eDate['course']['community']['id'], \learning\LearningSetting::$structuresPaymentAnnounced, TRUE) === FALSE) {
					return;
				}

				[$content, $embeds] = DateEnrollmentSaleUi::getPaymentAnnounce($eDate, \selling\SaleLib::getById($eSale['id']), $paid, $taken);

				// Le webhook de Stripe ne répond qu'après ce rappel : cinq secondes au plus, pas les trente du porteur
				\communication\TeamChannelLib::send($content, $embeds, \communication\TeamChannelLib::TRAINING, 5);

			} catch(\Throwable $throwable) {
				\dev\ErrorPhpLib::handleException($throwable);
			}

		});

	}

	/**
	 * Au réseau, un paiement arrivé pour une ligne partie payer, qu'il ne fait pas entrer : elle ne
	 * paraît dans aucune liste, et l'e-mail mène à la vente.
	 */
	private static function sendPayingUnmatched(\learning\DateEnrollment $eDateEnrollment, \selling\Sale $eSale): void {

		$eDateEnrollment['date'] = \learning\DateLib::getById($eDateEnrollment['date']['id']);

		$eStructureCommunity = \structure\StructureLib::getById($eDateEnrollment['date']['course']['community'], ['legalEmail']);

		\learning\DateEnrollmentLib::send([['to' => $eStructureCommunity['legalEmail'], 'content' => DateEnrollmentSaleUi::getPayingUnmatchedMail($eDateEnrollment, $eSale)]]);

	}

	/**
	 * Pose sur chaque ligne ce que Stripe a rendu ou perdu sur la vente qui l'a réglée à son prix, par
	 * un remboursement ou une contestation perdue : `refunded`, le montant, `refundedAt`, le jour du
	 * dernier, et `disputeLost`, vrai quand une contestation perdue en fait partie.
	 * `\learning\CommunityLib::fillRefunded()` a déjà posé 0, NULL et FALSE partout.
	 *
	 * Sur une ligne due, seule une vente rendue en entier compte : la place reste prise, seul le
	 * paiement est tombé (`synchronize()`), et la ligne n'est plus à payer. Un prix changé depuis rend
	 * la ligne due de nouveau, la vente n'étant plus réglée à son prix. Sur une ligne payée, seule
	 * compte la vente qui la paie encore (`isPaid()`), rendue en partie : une autre vente rendue en
	 * entier ne paie plus la place. Une ligne gratuite n'a rien à rendre.
	 *
	 * `stripe\Charge::isRefundedFully()` ne sert pas : il juge une charge contre son propre montant, et
	 * non une vente contre le prix de la place.
	 */
	public static function fillRefunded(\Collection $cDateEnrollment): void {

		$cDateEnrollmentRead = $cDateEnrollment->find(fn(\learning\DateEnrollment $eDateEnrollment) => ($eDateEnrollment->isDue() or $eDateEnrollment->isPaid()), indexByKey: 'id', clone: FALSE);

		if($cDateEnrollmentRead->empty()) {
			return;
		}

		$cDateEnrollmentSale = DateEnrollmentSale::model()
			->select([
				'dateEnrollment',
				'sale' => ['paymentStatus', 'paymentAmount', 'taxes', 'priceExcludingVat', 'priceIncludingVat'],
			])
			->join(\selling\Sale::model(), 'm1.sale = m2.id')
			->where('m1.dateEnrollment', 'IN', $cDateEnrollmentRead)
			->getCollection();

		$cSale = $cDateEnrollmentSale->getColumnCollection('sale')->find(fn(\selling\Sale $eSale) => in_array($eSale['paymentStatus'], [\selling\Sale::PAID, \selling\Sale::OVERPAID], TRUE));

		if($cSale->empty()) {
			return;
		}

		$losses = self::getPriceLostBySales($cSale);

		foreach($cDateEnrollmentSale as $eDateEnrollmentSale) {

			$eSale = $eDateEnrollmentSale['sale'];
			$eDateEnrollment = $cDateEnrollmentRead[$eDateEnrollmentSale['dateEnrollment']['id']];

			if(
				isset($losses[$eSale['id']]) === FALSE or
				self::isPaidAtPrice($eSale, $eDateEnrollment['price']) === FALSE
			) {
				continue;
			}

			$isRefundedFully = self::isRefundedFully($losses[$eSale['id']]['lost'], $eSale);

			$counts = $eDateEnrollment->isPaid()
				? ($isRefundedFully === FALSE)
				: $isRefundedFully;

			if($counts === FALSE) {
				continue;
			}

			$eDateEnrollment['refunded'] = $losses[$eSale['id']]['lost'];
			$eDateEnrollment['refundedAt'] = max($eDateEnrollment['refundedAt'], $losses[$eSale['id']]['lostAt']);
			$eDateEnrollment['disputeLost'] = $losses[$eSale['id']]['disputeLost'];

		}

	}

	/**
	 * Réglée en trop, la vente fait entrer une ligne partie payer, et la place ainsi payée le reste. Une place qui doit son prix
	 * ne le devient pas : son règlement est à vérifier (`\learning\DateEnrollment::isPaymentUnmatched()`).
	 */
	private static function isPaid(\selling\Sale $eSale, \learning\DateEnrollment $eDateEnrollment): bool {

		if(self::isPaidAtPrice($eSale, $eDateEnrollment['price']) === FALSE) {
			return FALSE;
		}

		if(
			$eSale['paymentStatus'] === \selling\Sale::OVERPAID and
			$eDateEnrollment->isPaying() === FALSE and
			$eDateEnrollment->isPaid() === FALSE
		) {
			return FALSE;
		}

		$lost = self::getPriceLostBySales(new \Collection([$eSale['id'] => $eSale]))[$eSale['id']]['lost'] ?? 0.0;

		return (self::isRefundedFully($lost, $eSale) === FALSE);

	}

	/**
	 * `OnlineRefundLib::getLostBySales()`, sans ce qui a rendu le trop-perçu que la vente porte encore : la place garde
	 * alors son prix.
	 */
	private static function getPriceLostBySales(\Collection $cSale): array {

		$losses = OnlineRefundLib::getLostBySales($cSale);

		foreach($cSale as $eSale) {

			if(
				$eSale['paymentStatus'] !== \selling\Sale::OVERPAID or
				isset($losses[$eSale['id']]) === FALSE
			) {
				continue;
			}

			$losses[$eSale['id']]['lost'] = round($losses[$eSale['id']]['lost'] - ($eSale['paymentAmount'] - $eSale['priceIncludingVat']), 2);

			if($losses[$eSale['id']]['lost'] <= 0.0) {
				unset($losses[$eSale['id']]);
			}

		}

		return $losses;

	}

	/**
	 * La vente est réglée, même en trop, et du montant du prix de la place : la seule qui la paie (`isPaid()`) ou que
	 * son remboursement libère (`fillRefunded()`).
	 */
	private static function isPaidAtPrice(\selling\Sale $eSale, ?float $price): bool {

		return (
			$price !== NULL and
			in_array($eSale['paymentStatus'], [\selling\Sale::PAID, \selling\Sale::OVERPAID], TRUE) and
			round(self::getSalePrice($eSale), 2) === round($price, 2)
		);

	}

	/**
	 * Ce qu'une place attend toutes taxes comprises, à comparer à ce que ses ventes ont reçu. Une vente
	 * hors taxes, celle d'un vendeur (`getSeller()`), porte la place à son prix hors taxes : la TVA s'y
	 * ajoute au taux effectif de la vente, que son client et le régime du vendeur décident. Une place
	 * réglée par plusieurs ventes garde son prix, aucune ne disant seule le taux.
	 */
	private static function getExpected(\learning\DateEnrollment $eDateEnrollment, \selling\Sale $eSale): float {

		$price = (float)$eDateEnrollment['price'];

		if(
			$eDateEnrollment['cSalePaid']->count() > 1 or
			$eSale['taxes'] === \selling\Sale::INCLUDING or
			(float)$eSale['priceExcludingVat'] === 0.0
		) {
			return $price;
		}

		return round($price * $eSale['priceIncludingVat'] / $eSale['priceExcludingVat'], 2);

	}

	/**
	 * L'article d'un produit prend le nom du produit à sa création (`Item::fillFromProduct()`) : celui d'une place
	 * vendue par un vendeur reprend le nom de la formation, que sa facture et son avoir doivent nommer. Un article
	 * sans produit, celui d'un réseau qui vend ses places, porte déjà ce nom.
	 */
	private static function nameItems(\selling\Sale $eSale, string $name): void {

		$cItem = \selling\Item::model()
			->select(\selling\Item::getSelection())
			->whereSale($eSale)
			->whereProduct('!=', NULL)
			->getCollection();

		foreach($cItem as $eItem) {

			if($eItem['name'] !== $name) {
				$eItem['name'] = $name;
				\selling\ItemLib::update($eItem, ['name']);
			}

		}

	}

	/**
	 * L'avoir d'une place vendue par un vendeur nomme la formation, comme sa facture (`nameItems()`). Il se lit après
	 * sa création (`\selling\SaleLib::creditNote()`), qui a repris le nom du produit sur ses articles.
	 */
	public static function nameCreditNote(\selling\Sale $eSaleCreditNote): void {

		$eDateEnrollmentSale = DateEnrollmentSale::model()
			->select([
				'dateEnrollment' => ['date' => ['course' => ['name']]]
			])
			->whereSale($eSaleCreditNote['duplicateOf'])
			->get();

		if($eDateEnrollmentSale->notEmpty()) {
			self::nameItems($eSaleCreditNote, $eDateEnrollmentSale['dateEnrollment']['date']['course']['name']);
		}

	}

	/**
	 * Le prix d'une vente de place, dans les taxes où la place porte le sien : toutes taxes comprises
	 * chez un réseau qui vend ses places, hors taxes chez un vendeur désigné, qui facture la TVA en
	 * plus du prix de la date (décidé le 2026-12-16).
	 */
	private static function getSalePrice(\selling\Sale $eSale): float {

		return match($eSale['taxes']) {
			\selling\Sale::INCLUDING => $eSale['priceIncludingVat'],
			\selling\Sale::EXCLUDING => $eSale['priceExcludingVat'],
		};

	}

	// Stripe rend ce que la personne a payé, toutes taxes comprises
	private static function isRefundedFully(float $refunded, \selling\Sale $eSale): bool {
		return ($refunded >= round($eSale['priceIncludingVat'], 2));
	}

	/**
	 * Ce que la personne paie pour une place au prix `$price` : ce prix chez un réseau qui vend ses
	 * places, toutes taxes comprises, et ce prix augmenté de la TVA du vendeur chez un vendeur désigné,
	 * qui le tient hors taxes. Arrondi au centime comme l'article de la vente.
	 */
	public static function getAmountDue(\structure\Structure $eStructureCommunity, float $price): float {

		if(self::getSeller($eStructureCommunity)->is($eStructureCommunity)) {
			return $price;
		}

		return round($price * (1 + self::getVatRate($eStructureCommunity) / 100), 2);

	}

	private static function isPaidByOther(\learning\DateEnrollment $eDateEnrollment, \selling\Sale $eSale): bool {

		$cDateEnrollmentSale = self::getByDateEnrollment($eDateEnrollment);

		foreach($cDateEnrollmentSale as $eDateEnrollmentSale) {

			if(
				$eDateEnrollmentSale['sale']->is($eSale) === FALSE and
				self::isPaid($eDateEnrollmentSale['sale'], $eDateEnrollment)
			) {
				return TRUE;
			}

		}

		return FALSE;

	}

	/**
	 * Ce que la page de paiement de Stripe et la page de retour lisent d'une place : la formation, la
	 * date, ses séances et leur lieu, le statut de la ligne, si l'accusé est parti et l'adresse où il
	 * part (`getEmail()`). Jamais le jeton, le lien de visio ni la date de son envoi. Vide pour une
	 * vente qui n'est pas une place.
	 */
	public static function getForPublic(\selling\Sale $eSale): DateEnrollmentSale {

		return DateEnrollmentSale::model()
			->select([
				'id',
				'dateEnrollment' => [
					'status', 'mailedAt', 'email',
					'user' => ['email'],
					'date' => [
						'status', 'startAt', 'endAt',
						'course' => ['name', 'community' => ['name']],
						'cDateSequence' => \learning\Date::getSelection()['cDateSequence']
					]
				]
			])
			->whereSale($eSale)
			->get();

	}

	/**
	 * La formation et la date dont une vente porte la place, que la fiche de la vente montre au réseau.
	 * Vide pour une vente qui n'est pas une place.
	 */
	public static function getBySale(\selling\Sale $eSale): DateEnrollmentSale {

		return DateEnrollmentSale::model()
			->select([
				'dateEnrollment' => [
					'date' => ['startAt', 'endAt', 'course' => ['name']]
				]
			])
			->whereSale($eSale)
			->get();

	}

	/**
	 * La ligne de la place que porte chaque vente des commandes d'un client, vide pour une vente qui n'en est pas une,
	 * pour qu'il lise l'état d'une place payée comme le réseau sur sa fiche (`\selling\SaleUi::getDeliveredName()`).
	 * Seul un vendeur de places en vend une (`isSeller()`) : une liste sans vente d'un vendeur ne lit rien.
	 */
	public static function fillBySales(\Collection $cSale): void {

		$cSaleSeller = $cSale->find(fn(\selling\Sale $eSale) => self::isSeller($eSale['structure']));

		$cDateEnrollmentSale = $cSaleSeller->empty() ? new \Collection() : DateEnrollmentSale::model()
			->select(['sale'])
			->whereSale('IN', $cSaleSeller)
			->getCollection(index: 'sale');

		foreach($cSale as $eSale) {
			$eSale['eDateEnrollmentSale'] = $cDateEnrollmentSale[$eSale['id']] ?? new DateEnrollmentSale();
		}

	}

	/**
	 * La ligne dont une vente vient de régler la place, après le commit du paiement : elle tient une
	 * place, et c'est cette vente qui la paie, selon la règle de `synchronize()`. Vide pour une ligne
	 * annulée ou en attente, et pour un second paiement d'une place qu'une autre vente a déjà réglée :
	 * le réseau reçoit alors l'e-mail d'un paiement ordinaire (`LinkLib::getStructureEmail()`).
	 */
	public static function getPaidBySale(\selling\Sale $eSale): \learning\DateEnrollment {

		$eDateEnrollmentSale = DateEnrollmentSale::model()
			->select([
				'dateEnrollment' => \learning\DateEnrollment::getSelection(),
				'sale' => ['paymentStatus', 'paymentAmount', 'taxes', 'priceExcludingVat', 'priceIncludingVat'],
			])
			->whereSale($eSale)
			->get();

		if($eDateEnrollmentSale->empty()) {
			return new \learning\DateEnrollment();
		}

		$eDateEnrollment = $eDateEnrollmentSale['dateEnrollment'];

		if(
			$eDateEnrollment->isTaken() === FALSE or
			$eDateEnrollment->isPaid() === FALSE or
			self::isPaid($eDateEnrollmentSale['sale'], $eDateEnrollment) === FALSE or
			self::isPaidByOther($eDateEnrollment, $eDateEnrollmentSale['sale'])
		) {
			return new \learning\DateEnrollment();
		}

		$eDateEnrollment['date'] = \learning\DateLib::getById($eDateEnrollment['date']['id']);

		return $eDateEnrollment;

	}

	/**
	 * La ligne dont une vente porte la place, réduite à son statut, lue sans verrou avant le paiement
	 * (`LinkLib::paymentSucceed()`), pour que l'e-mail au réseau dise d'où elle revient. Vide hors place.
	 */
	public static function getDateEnrollmentBySale(\selling\Sale $eSale): \learning\DateEnrollment {

		$eDateEnrollmentSale = DateEnrollmentSale::model()
			->select([
				'dateEnrollment' => ['status'],
			])
			->whereSale($eSale)
			->get();

		if($eDateEnrollmentSale->empty()) {
			return new \learning\DateEnrollment();
		}

		return $eDateEnrollmentSale['dateEnrollment'];

	}

	/**
	 * Le réseau de la formation dont une vente porte la place, avec son adresse, vide pour une vente
	 * qui n'en porte pas. La vente ne le désigne pas quand une autre structure vend ses places.
	 */
	public static function getCommunityBySale(\selling\Sale $eSale): \structure\Structure {

		$eDateEnrollmentSale = DateEnrollmentSale::model()
			->select([
				'dateEnrollment' => ['date' => ['course' => ['community']]],
			])
			->whereSale($eSale)
			->get();

		if($eDateEnrollmentSale->empty()) {
			return new \structure\Structure();
		}

		return \structure\StructureLib::getById($eDateEnrollmentSale['dateEnrollment']['date']['course']['community']['id'], ['id', 'legalEmail']);

	}

	public static function isDateEnrollmentSale(\selling\Sale $eSale): bool {

		return DateEnrollmentSale::model()
			->whereSale($eSale)
			->exists();

	}

	/**
	 * Après le commit du paiement reçu : la vente passe livrée, et une date dont les places sont
	 * prises retire les liens des lignes parties payer (`DateEnrollmentLib::cancelPayingIfComplete()`).
	 */
	public static function postPaymentSucceed(\selling\Sale $eSale): void {

		$eDateEnrollmentSale = DateEnrollmentSale::model()
			->select(['dateEnrollment' => ['date' => ['course' => ['community']]]])
			->whereSale($eSale)
			->get();

		if($eDateEnrollmentSale->empty()) {
			return;
		}

		\selling\Sale::model()->beginTransaction();

			// Relue entière sous son verrou : une annulation passée depuis le commit reste, et le recalcul compte un règlement
			// noté depuis
			$eSaleDelivered = \selling\Sale::model()
				->select(\selling\Sale::getSelection())
				->whereId($eSale)
				->getForUpdate();

			// En brouillon, la vente que son vendeur y a remise après un premier règlement : le suivant ne la confirme plus (`synchronize()`)
			if(in_array($eSaleDelivered['preparationStatus'], [\selling\Sale::DRAFT, \selling\Sale::CONFIRMED], TRUE)) {
				$eSaleDelivered['preparationStatus'] = \selling\Sale::DELIVERED;
				\selling\SaleLib::update($eSaleDelivered, ['preparationStatus']);
			}

		\selling\Sale::model()->commit();

		\learning\DateEnrollmentLib::cancelPayingIfComplete($eDateEnrollmentSale['dateEnrollment']['date']);

		// La place que vend une autre structure que le réseau se facture chez elle, ce qu'un package fermé peut faire (`subscription\LearningInvoiceLib`)
		// Annulée, avant l'avis ou pendant, la vente ne se facture pas (`\selling\SaleLib::getAcceptedForInvoice()`)
		if(
			$eSale['structure']->is($eDateEnrollmentSale['dateEnrollment']['date']['course']['community']) === FALSE and
			$eSaleDelivered['preparationStatus'] !== \selling\Sale::CANCELED
		) {
			self::notify('dateEnrollmentSalePaid', $eSaleDelivered);
		}

	}

}
?>
