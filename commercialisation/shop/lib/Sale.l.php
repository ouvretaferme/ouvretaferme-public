<?php
namespace shop;

/**
 * Shop sales management
 */
class SaleLib {

	use \Notifiable;

	/** Un jour : le client dont la réponse s'est perdue valide de nouveau dans la foulée, ou en rouvrant sa page le soir */
	const SENT_TIMEOUT = 86400;

	/**
	 * L'adresse où la structure apprend une commande de sa boutique, sa modification ou son annulation, et une
	 * souscription en ligne : celle de la structure de la vente sur une boutique partagée, où l'adresse de la boutique
	 * est celle de l'organisatrice, sinon celle de la boutique, à défaut l'adresse légale.
	 */
	public static function getStructureEmail(\selling\Sale $eSale): ?string {

		$eSale->expects([
			'shop' => ['shared', 'email'],
			'structure' => ['legalEmail'],
		]);

		if($eSale['shop']['shared']) {
			return $eSale['structure']['legalEmail'];
		} else {
			return $eSale['shop']['email'] ?? $eSale['structure']['legalEmail'];
		}

	}

	/**
	 * Une vente de boutique est livrée à la date de son créneau (étape `shop` de `deliveredAt`,
	 * `selling/module/Sale.e.php`) : quand le créneau change de date de livraison, ses ventes le suivent.
	 * Une vente livrée, facturée ou close garde la sienne, qui est celle de ses pièces, et une vente
	 * annulée ou expirée n'a plus de livraison à déplacer.
	 */
	public static function updateDeliveredAtByDate(Date $eDate): void {

		$eDate->expects(['deliveryDate']);

		$cSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShopDate($eDate)
			->wherePreparationStatus('IN', [\selling\Sale::BASKET, \selling\Sale::CONFIRMED, \selling\Sale::PREPARED])
			->whereInvoice(NULL)
			->whereClosed(FALSE)
			->whereDeliveredAt('!=', $eDate['deliveryDate'])
			->getCollection();

		foreach($cSale as $eSale) {

			$eSale['deliveredAt'] = $eDate['deliveryDate'];

			\selling\SaleLib::update($eSale, ['deliveredAt']);

		}

	}

	/**
	 * Récupère la liste des produits déjà réservés / vendus pour une date donnée.
	 *
	 * @param Date $eDate
	 * @return \Collection Collection de produits / quantités vendues
	 */
	public static function getProductsByDate(Date $eDate, \Collection $cSaleExclude = new \Collection()): \Collection {

		if($cSaleExclude->notEmpty()) {
			\selling\Sale::model()->whereId('NOT IN', $cSaleExclude);
		}

		$cSale = \selling\Sale::model()
			->select(['id'])
			->whereShopDate($eDate)
			->wherePreparationStatus('NOT IN', [\selling\Sale::CANCELED, \selling\Sale::EXPIRED])
			->getCollection();

		return \selling\Item::model()
			->select([
				'product',
				'quantity'=> new \Sql('SUM(number)', 'float'),
			])
			->whereSale('in', $cSale)
			->whereIngredientOf(NULL)
			->group('product')
			->getCollection(NULL, NULL, 'product');

	}

	public static function getDiscounts(\Collection $cSale, \Collection $cCustomer): array {

		$structures = [];

		foreach($cSale as $eSale) {
			$structures += [
				$eSale['structure']['id'] => $eSale['discountPercent']
			];
		}

		foreach($cCustomer as $eCustomer) {
			if($eCustomer->notEmpty()) {
				$structures += [
					$eCustomer['structure']['id'] => $eCustomer['discount']
				];
			}
		}

		return $structures;

	}

	public static function getValidStatuses(): array {
		return [\selling\Sale::BASKET, \selling\Sale::CONFIRMED, \selling\Sale::PREPARED, \selling\Sale::DELIVERED];
	}

	/**
	 * La référence d'une commande, qui circule dans l'URL publique de la boutique et dans les courriels.
	 *
	 * Signée et non chiffrée : `CryptLib::encrypt()` est un AES-CBC sans authentification dont l'IV voyage
	 * en clair, donc un client qui connaît le clair de sa propre référence réécrit celle de n'importe
	 * quelle autre commande et ouvre le panier d'un autre. Le préfixe borne la référence à cet usage, le
	 * secret `user` servant aussi au lien de vérification d'adresse.
	 */
	public static function getReference(\selling\Sale $eSaleReference): string {

		return \main\CryptLib::sign('shopSale:'.$eSaleReference['id'], 'user');

	}

	public static function getSaleReference(): ?string {

		if(get_exists('reference')) {
			$reference = GET('reference');
			return self::readReference($reference) ? $reference : NULL;
		} else {
			return NULL;
		}

	}

	/** Faux pour une adresse dont la référence n'est pas signée par la boutique, comme dans un e-mail trop ancien. */
	public static function acceptReference(): bool {
		return (get_exists('reference') === FALSE or self::parseReference(GET('reference')) !== NULL);
	}

	protected static function readReference(string $reference): int {
		return self::parseReference($reference) ?? throw new \NotExpectedAction();
	}

	private static function parseReference(string $reference): ?int {

		$data = \main\CryptLib::verify($reference, 'user');

		if($data === NULL) {
			return NULL;
		}

		$parts = explode(':', $data);

		return (count($parts) === 2 and $parts[0] === 'shopSale' and ctype_digit($parts[1])) ? (int)$parts[1] : NULL;

	}

	public static function getWriteSaleForDate(Shop $eShop, Date $eDate, ?string $saleReference): array {

		if($saleReference === NULL) {

			return [
				new \selling\Sale(),
				new \Collection()
			];

		}

		$saleReferenceId = self::readReference($saleReference);

		$eSaleReference = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShop($eShop)
			->whereShopDate($eDate)
			->whereId($saleReferenceId)
			->wherePreparationStatus('IN', self::getValidStatuses())
			->get();

		return self::getOutputSaleForDate($eShop, $eDate, $eSaleReference);

	}

	/**
	 * La commande annulée par la structure qui garde une page de carte, payée ou ouverte : le client qui l'a payée,
	 * avant ou après l'annulation (`paymentSucceededKept()`), apprend qu'elle est annulée plutôt qu'aucune commande.
	 * L'état de la page est dans `checkoutStatus`.
	 */
	public static function getCanceledByCheckoutForDate(Shop $eShop, Date $eDate, ?string $saleReference): \selling\Sale {

		if($saleReference === NULL) {
			return new \selling\Sale();
		}

		$eSale = \selling\Sale::model()
			->select(['id'])
			->whereShop($eShop)
			->whereShopDate($eDate)
			->whereId(self::readReference($saleReference))
			->wherePreparationStatus(\selling\Sale::CANCELED)
			->get();

		if($eSale->empty()) {
			return new \selling\Sale();
		}

		$eSale['checkoutStatus'] = \payment\PaymentOnlineLib::getCheckoutStatusBySale($eSale);

		return ($eSale['checkoutStatus'] === NULL) ? new \selling\Sale() : $eSale;

	}

	public static function existsCurrentSaleForDate(Shop $eShop, Date $eDate, \selling\Customer $eCustomer): bool {

		return self::getCurrentSaleModel($eShop, $eDate, $eCustomer)->exists();

	}

	private static function getCurrentSaleModel(Shop $eShop, Date $eDate, \selling\Customer $eCustomer): \selling\SaleModel {

		return \selling\Sale::model()
			->whereShop($eShop)
			->whereShopDate($eDate)
			->whereCustomer($eCustomer)
			->whereProfile($eShop->isShared() ? \selling\Sale::SHARED : \selling\Sale::SALE)
			->wherePreparationStatus('IN', self::getValidStatuses());

	}

	/**
	 * La commande qu'un panier a déjà enregistrée, reconnue à la clé que le navigateur lui tire au premier envoi
	 * (`BasketManage.getSentKey()`). Elle seule reconnait le panier d'une personne sans compte : l'adresse saisie désigne une
	 * fiche, et rendrait la commande à qui connait l'adresse. Un panier sans clé, ou dont la commande est annulée, ne rend rien.
	 */
	public static function getSent(Shop $eShop, Date $eDate, ?string $basketKey): \selling\Sale {

		if(self::isBasketKey($basketKey) === FALSE) {
			return new \selling\Sale();
		}

		$sale = \Cache::redis()->get(self::getSentCacheKey($basketKey));

		if($sale === FALSE) {
			return new \selling\Sale();
		}

		return \selling\Sale::model()
			->select('id')
			->whereId($sale)
			->whereShop($eShop)
			->whereShopDate($eDate)
			->wherePreparationStatus('IN', self::getValidStatuses())
			->get();

	}

	private static function setSent(\selling\Sale $eSale, ?string $basketKey): void {

		if(self::isBasketKey($basketKey)) {
			\Cache::redis()->set(self::getSentCacheKey($basketKey), $eSale['id'], self::SENT_TIMEOUT);
		}

	}

	private static function isBasketKey(?string $basketKey): bool {
		return ($basketKey !== NULL and preg_match('/^[0-9a-f]{32}$/D', $basketKey) === 1);
	}

	public static function getSentCacheKey(string $basketKey): string {
		return 'shop-basket-sent-'.$basketKey;
	}

	public static function getCurrentSalesForDate(Shop $eShop, Date $eDate, \user\User $eUser, \selling\Customer $eCustomer, \Collection $cCustomerExisting): \Collection {

		if(
			$eUser->exists() === FALSE or
			$eDate['deliveryDate'] === NULL
		) {
			return new \Collection();
		}

		if($eShop->isShared()) {
			$cSale = self::getCurrentSalesForDateShared($eShop, $eDate, $eUser, $eCustomer, $cCustomerExisting);
		} else {
			$cSale = self::getCurrentSalesForDateNotShared($eShop, $eDate, $eCustomer);
		}

		// Les lignes de toutes les ventes de la commande, que `acceptCancelByCustomer()` lit pour y chercher une part due.
		// Elles se posent après la boucle : une vente d'une boutique non partagée est sa propre fille.
		foreach($cSale as $eSale) {

			$cItem = new \Collection();

			foreach($eSale['cSale'] as $eSaleChild) {
				$cItem->mergeCollection($eSaleChild['cItem']);
			}

			$eSale['cItem'] = $cItem;

		}

		return $cSale;

	}

	public static function getCurrentSalesForDateShared(Shop $eShop, Date $eDate, \user\User $eUser, \selling\Customer $eCustomer, \Collection $cCustomerExisting): \Collection {

		if(self::getSalesNotAffected($eShop, $eDate, $cCustomerExisting)->notEmpty()) {
			$cSale = self::attachSalesNotAffected($eShop, $eDate, $eUser, $eCustomer, $cCustomerExisting);
		} else {
			$cSale = self::getSharedForCustomer($eShop, $eDate, $eCustomer);
		}

		if($cSale->empty()) {
			return $cSale;
		}

		\selling\Sale::model()
			->select([
				'cSale' => \selling\Sale::model()
					->select(\selling\Sale::getSelection() + [
						'cItem' => \selling\Item::model()
							->select(\selling\Item::getSelection())
							->whereIngredientOf(NULL)
							->sort(['name' => SORT_ASC])
							->delegateCollection('sale')
						])
					->whereShop($eShop)
					->whereShopDate($eDate)
					->delegateCollection('sharedParent', index: 'structure')
			])
			->get($cSale);

		return $cSale;

	}

	/**
	 * Une commande passée avant que la boutique ne devienne collective garde son régime : la rattacher
	 * à une mère la rendrait de nouveau modifiable par son client, et la compterait deux fois.
	 * Une vente annulée ou expirée ne se rattache pas : elle rouvrirait dans le panier.
	 */
	private static function getSalesNotAffected(Shop $eShop, Date $eDate, \Collection $cCustomerExisting): \Collection {

		return \selling\Sale::model()
			->select('id')
			->whereCustomer('IN', $cCustomerExisting)
			->whereShop($eShop)
			->whereShopDate($eDate)
			->whereProfile(\selling\Sale::SALE)
			->whereShopShared(TRUE)
			->whereSharedParent(NULL)
			->wherePreparationStatus('IN', self::getValidStatuses())
			->getCollection();

	}

	private static function getSharedForCustomer(Shop $eShop, Date $eDate, \selling\Customer $eCustomer): \Collection {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShop($eShop)
			->whereShopDate($eDate)
			->whereCustomer($eCustomer)
			->whereProfile(\selling\Sale::SHARED)
			->wherePreparationStatus('IN', self::getValidStatuses())
			->sort([
				'createdAt' => SORT_DESC
			])
			->getCollection();

	}

	/**
	 * La page de la date rattache à une commande commune les ventes de son client qui n'en ont pas, et la crée au
	 * besoin. Deux ouvertures simultanées de la page en créeraient chacune une : les ventes se relisent sous le
	 * verrou de la date, que la commande prend aussi (`createForShop()`). Rend les commandes communes du client.
	 */
	private static function attachSalesNotAffected(Shop $eShop, Date $eDate, \user\User $eUser, \selling\Customer $eCustomer, \Collection $cCustomerExisting): \Collection {

		\selling\Sale::model()->beginTransaction();

			if(Date::model()->reloadForUpdate($eDate, ['status']) === FALSE) {
				\selling\Sale::model()->commit();
				throw new \NotExistsAction('shop\Date #'.$eDate['id']);
			}

			$cSaleNotAffected = self::getSalesNotAffected($eShop, $eDate, $cCustomerExisting);
			$cSale = self::getSharedForCustomer($eShop, $eDate, $eCustomer);

			if($cSaleNotAffected->empty()) {
				\selling\Sale::model()->commit();
				return $cSale;
			}

			if($cSale->empty()) {

				$eSaleCreate = new \selling\Sale([
					'shop' => $eShop,
					'shopDate' => $eDate,
					'shopPoint' => PointLib::getDefaultSelected($eShop['ccPoint']),
					'type' => $eDate['type'],
				]);
				$eSaleCreate['taxes'] = $eSaleCreate->getTaxesFromType();

				// `$eCustomer` vient d'une simple lecture : le client peut n'avoir encore aucune fiche
				// sur la structure qui porte la boutique partagée
				// Elle nait confirmée, pour réunir des ventes déjà confirmées : sa création l'annonce reçue
				$cSale = new \Collection([self::createSharedByShop($eShop, ShopLib::getOrAutocreateCustomer($eUser, $eShop['structure']), $eSaleCreate)]);

			}

			// On attribue arbitrairement les ventes non affectées à la première de la liste
			$eSaleShared = $cSale->first();

			\selling\Sale::model()
				->whereId('IN', $cSaleNotAffected)
				->update([
					'sharedParent' => $eSaleShared
				]);

			self::recalculateShared($eSaleShared, self::getValidByShared($eSaleShared));

		\selling\Sale::model()->commit();

		return $cSale;

	}

	public static function getCurrentSalesForDateNotShared(Shop $eShop, Date $eDate, \selling\Customer $eCustomer): \Collection {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection() + [
				'cSale' => function(\selling\Sale $e) {

					$e['cItem'] = \selling\ItemLib::getBySale($e);
					return new \Collection([$e]);

				}
			])
			->whereShop($eShop)
			->whereShopDate($eDate)
			->whereCustomer($eCustomer)
			->whereProfile(\selling\Sale::SALE)
			->wherePreparationStatus('IN', self::getValidStatuses())
			->getCollection();

	}

	protected static function getOutputSaleForDate(Shop $eShop, Date $eDate, \selling\Sale $eSaleReference): array {

		if($eSaleReference->empty()) {

			return [
				new \selling\Sale(),
				new \Collection()
			];

		} else {

			// La commande est lue sous le régime qui était le sien le jour où elle a été passée, et non
			// sous celui de la boutique : une boutique change de régime, ses commandes non. Une commande
			// collective ne porte ses articles que sur ses filles.
			if($eSaleReference->isShared()) {

				return [
					$eSaleReference,
					self::getSalesByReference($eShop, $eDate, $eSaleReference)
				];

			}

			// Une fille prise pour référence reste une incohérence : elle n'a ni ses sœurs ni le total
			// que la boutique collective affiche
			if($eSaleReference->isSharedRegime()) {
				throw new \UnsupportedException();
			}

			return [
				$eSaleReference,
				new \Collection([$eSaleReference['structure']['id'] => $eSaleReference])
			];

		}


	}

	protected static function getSalesByReference(Shop $eShop, Date $eDate, \selling\Sale $eSaleReference): \Collection {

		if($eSaleReference->empty()) {
			return new \Collection();
		}

		// Bornées par la commande, lue chez la structure qui tient la boutique, et non par les participations : un producteur parti garde ses ventes
		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereShop($eShop)
			->whereShopDate($eDate)
			->whereSharedParent($eSaleReference)
			->wherePreparationStatus('IN', \shop\SaleLib::getValidStatuses())
			->getCollection(index: 'structure');

	}

	public static function hasExpired(Shop $eShop, Date $eDate, \Collection $cCustomer): bool {

		if($cCustomer->empty()) {
			return FALSE;
		}

		return \selling\Sale::model()
			->whereShop($eShop)
			->whereShopDate($eDate)
			->whereCustomer('IN', $cCustomer)
			->wherePreparationStatus(\selling\Sale::EXPIRED)
			->exists();

	}

	public static function createForShop(\selling\Sale $eSaleCreate, \user\User $eUser, array $discounts, ?string $basketKey = NULL): ?string {

		$eSaleCreate->expects([
			'shop' => [
				'cStructure',
				'structure' => ['name'],
				'shared',
				'hasPayment', 'openingFrequencySeveral'
			],
			'shopDate' => ['deliveryDate'],
			'shopPoint',
			'basket'
		]);

		$eShop = $eSaleCreate['shop'];
		$eDate = $eSaleCreate['shopDate'];
		$cStructure = $eShop['cStructure'];

		$eSaleCreate['preparationStatus'] = \selling\Sale::BASKET;

		self::buildReference($eSaleCreate, $eUser);

		// Le type de la date, que chaque vente remplace par celui de son client (`Sale::getTypeForCustomer()`). Il se
		// pose ici et non dans `buildReference()` : une commande modifiée garde les taxes de sa création, et la référence
		// de `updateForShop()` est la vente elle-même dans une boutique personnelle, la commande commune dans une collective
		$eSaleCreate['type'] = $eDate['type'];
		$eSaleCreate['taxes'] = $eSaleCreate->getTaxesFromType();

		// Création des produits
		$total = 0.0;
		$ccItem = self::buildItems($cStructure, $eSaleCreate['basket'], $total);

		self::applyShopOrderMin($eSaleCreate, $total);

		if($eShop->isPersonal()) {
			self::applyShopShipping($eSaleCreate, $total);
		}

		$cStructureServed = $cStructure->find(fn($eStructure) => $ccItem->offsetExists($eStructure['id']));

		// La ferme à l'origine d'une boutique partagée porte la vente qui réunit les autres
		if($eShop->isShared()) {
			$cStructureServed[$eShop['structure']['id']] = $eShop['structure'];
		}

		$cCustomer = self::getOrAutocreateCustomers($eShop, $cStructureServed, $eUser);

		// Une commande que la carte peut payer reste au panier, sans règlement ni courriel, jusqu'au choix du client
		$sharedCard = (
			$eShop->isShared() and
			SharedPaymentLib::isCardOffered($eShop)
		);

		\selling\Sale::model()->beginTransaction();

		// La date se tient avant les offres, dans l'ordre de `DateLib::delete()`, qui la verrouille avant de compter ses
		// ventes puis d'effacer ses offres : une suppression en cours se termine d'abord, et la commande trouve la date
		// disparue au lieu d'écrire une vente qui ne désignerait plus rien
		if(Date::model()->reloadForUpdate($eDate, ['status', 'orderStartAt', 'orderEndAt', 'catalogs']) === FALSE) {
			\selling\Sale::model()->commit();
			throw new \NotExistsAction('shop\Date #'.$eDate['id']);
		}

		// La règle de `Sale::canBasket()`, rejugée derrière le verrou de la date : le même panier envoyé deux fois, ou
		// depuis deux onglets, passe deux fois celle de la page. Le second envoi rend la commande du premier, sans rien
		// écrire. La lecture est nue : sous verrou, elle tiendrait l'intervalle où une autre date insère sa commande.
		$eSaleCurrent = self::getSent($eShop, $eDate, $basketKey);

		if(
			$eSaleCurrent->empty() and
			$eUser->exists() and
			$eDate['deliveryDate'] !== NULL and
			$eShop['openingFrequencySeveral'] === FALSE
		) {

			$eSaleCurrent = self::getCurrentSaleModel($eShop, $eDate, $cCustomer[$eShop['structure']['id']])
				->select('id')
				->sort(['id' => SORT_DESC])
				->get();

		}

		if($eSaleCurrent->notEmpty()) {
			\selling\Sale::model()->commit();
			return ShopUi::paymentUrl($eShop, $eDate, $eSaleCurrent);
		}

		// La page a jugé la date et son panier avant ce verrou : une livraison annulée ou fermée depuis ne prend plus de commande
		if($eDate->acceptOrder() === FALSE) {
			\selling\Sale::model()->commit();
			Date::fail('order.closed');
			return NULL;
		}

		if(
			BasketLib::checkAvailableLocked($eSaleCreate['basket'], new \Collection()) === FALSE or
			self::isBasketOnSale($eDate, $eSaleCreate['basket']) === FALSE
		) {
			self::refuseBasket();
			return NULL;
		}

		if($eShop->isShared()) {
			// Sans carte, la commande collective nait confirmée, et sa création l'annonce reçue
			$eSaleShared = self::createSharedByShop($eShop, $cCustomer[$eShop['structure']['id']], $eSaleCreate, $sharedCard ? \selling\Sale::BASKET : \selling\Sale::CONFIRMED);
		} else {
			$eSaleShared = new \selling\Sale();
		}

		$eSaleCreate['sharedParent'] = $eSaleShared;

		[$basketByStructure] = BasketLib::reorganizeByStructure($eShop, $eSaleCreate['basket'], $discounts);

		$cSale = new \Collection();

		foreach($ccItem as $structure => $cItem) {

			$eStructure = $cStructure[$structure];
			$eCustomer = $cCustomer[$structure];

			$eSale = (clone $eSaleCreate)->merge([
				'structure' => $eStructure,
				'customer' => $eCustomer,
				'discountPercent' => $discounts[$structure] ?? 0,
				'cItem' => $cItem
			]);

			$eSale['type'] = $eSale->getTypeForCustomer($eCustomer);
			$eSale['taxes'] = $eSale->getTaxesFromType();

			\selling\SaleLib::fillVat($eSale);

			$priceDisplayed = self::getPriceDisplayed($eSale, $basketByStructure[$structure]);
			$excessMax = self::convertForCustomer($eSale, $eDate, $cItem);

			$cItem->setColumn('sale', $eSale);
			$cItem->setColumn('customer', $eCustomer);

			\selling\SaleLib::create($eSale);
			\selling\ItemLib::createCollection($eSale, $cItem);

			if($excessMax !== NULL) {
				\selling\SaleLib::absorbExcess($eSale, $priceDisplayed, $excessMax);
			}

			// Récupération du montant de la commande à jour après l'ajout des produits
			\selling\Sale::model()
				->select(['priceIncludingVat', 'priceExcludingVat', 'vat'])
				->get($eSale);

			if($sharedCard === FALSE) {
				self::autoCreatePayment($eStructure, $eShop, $eSale);
			}

			$cSale[] = $eSale;

		}

		$eSaleReference = $eShop->isShared() ? $eSaleShared : $cSale->first();

		// Avant la validation, qui libère la date : le second envoi du même panier, qui l'attend, y trouve la commande
		self::setSent($eSaleReference, $basketKey);

		if($eShop->isShared()) {

			self::recalculateShared($eSaleShared, $cSale);

			if(
				$sharedCard and
				SharedPaymentLib::isCardPayable($eShop, $cSale)
			) {
				\selling\Sale::model()->commit();
				return ShopUi::paymentUrl($eShop, $eDate, $eSaleReference);
			}

			// Une part sous le minimum de Stripe, ou un producteur sans moyen Carte bancaire : la commande se confirme
			// comme dans une boutique sans carte
			if($sharedCard) {

				foreach($cSale as $eSale) {
					self::autoCreatePayment($eSale['structure'], $eShop, $eSale);
				}

				$eSaleShared['preparationStatus'] = \selling\Sale::CONFIRMED;
				\selling\SaleLib::update($eSaleShared, ['preparationStatus']);

			}

			$cItemLinearized = $ccItem->linearize();
			$group = TRUE;

			self::notify('saleConfirmed', $eSaleShared, $cItemLinearized, $group);

		}

		\selling\Sale::model()->commit();

		if($eShop['hasPayment'] === FALSE) {
			return ShopUi::confirmationUrl($eShop, $eDate, $eSaleReference);
		} else {
			return ShopUi::paymentUrl($eShop, $eDate, $eSaleReference);
		}

	}

	/**
	 * Ferme les pages de paiement que la commande attend, chez Stripe et chez SumUp, avant de la modifier ou de
	 * l'annuler, et rend les règlements lus. Une page payée dont l'avis n'est pas arrivé refuse : l'avis paierait une commande
	 * annulée, ou serait écarté sur une commande dont le montant a changé. Son paiement s'enregistre alors quand le
	 * prestataire le permet. Une page dont le prestataire ne dit rien refuse de même. Le refus se pose par `fail()` sous
	 * la clé `$fail`, et rend NULL.
	 *
	 * Les requêtes partent hors de toute transaction, pour ne pas tenir le verrou de la commande pendant leur durée :
	 * l'appelant relit ensuite sous verrou ce qu'elles ont pu laisser changer (`hasCheckoutOpenedSince()`).
	 */
	private static function closeCheckoutsWaiting(\selling\Sale $eSaleReference, string $fail): ?\Collection {

		$cPayment = \payment\PaymentTransactionLib::getAll($eSaleReference);

		try {
			$closed = self::expireCheckouts($eSaleReference, $cPayment);
		} catch(\payment\PartnerCheckoutUnknownException) {
			$closed = NULL;
		} catch(\Exception $e) {
			\dev\ErrorPhpLib::handle($e);
			$closed = NULL;
		}

		// Relue : la commande de l'appelant porte déjà le point de retrait demandé, que le courriel du paiement citerait
		if($closed === FALSE) {
			self::settleWaiting(\selling\SaleLib::getById($eSaleReference['id']));
		}

		if($closed !== TRUE) {
			\selling\Sale::fail($fail);
			return NULL;
		}

		return $cPayment;

	}

	/**
	 * Sous le verrou de la commande, une page de paiement encore payable que `closeCheckoutsWaiting()` n'a pas lue : un
	 * choix de la carte l'a ouverte pendant la fermeture des autres.
	 */
	private static function hasCheckoutOpenedSince(\selling\Sale $eSale, \Collection $cPaymentRead): bool {

		$checkoutsRead = $cPaymentRead->getColumn('onlineCheckoutId');

		return \payment\PaymentTransactionLib::getAll($eSale)->contains(fn(\payment\Payment $ePayment) => (
			$ePayment['onlineCheckoutId'] !== NULL and
			in_array($ePayment['status'], [\payment\Payment::NOT_PAID, \payment\Payment::FAILED], TRUE) and
			in_array($ePayment['onlineCheckoutId'], $checkoutsRead, TRUE) === FALSE
		));

	}

	/**
	 * Enregistre le paiement d'une page qui attend l'avis de son prestataire, s'il a eu lieu, et rend TRUE quand la
	 * commande est payée par elle. Un prestataire qui ne répond pas (`\payment\PartnerProviderLib::settleWaiting()`) et un échec
	 * de l'enregistrement, qui part au journal, rendent TRUE aussi : le client a peut-être payé, il va à sa confirmation,
	 * qui relit la page. Une action du cadriciel se relance.
	 */
	public static function settleWaiting(\selling\Sale $eSale): bool {

		try {
			return \payment\PartnerLib::settleWaiting($eSale);
		} catch(\Action $e) {
			throw $e;
		} catch(\Throwable $e) {
			\dev\ErrorPhpLib::handle($e);
			return TRUE;
		}

	}

	/**
	 * Les produits du panier sont-ils encore en vente à cette date : l'offre active, posée sur la date ou dans un de ses
	 * catalogues, comme les lit la page (`\catalog\OfferLib::getByDate()`). Sous le verrou que
	 * `BasketLib::checkAvailableLocked()` vient de prendre sur les mêmes offres, qu'une lecture nue ne verrait pas à jour.
	 */
	private static function isBasketOnSale(Date $eDate, array $basket): bool {

		if($basket === []) {
			return TRUE;
		}

		$cOffer = \catalog\Offer::model()
			->select('id', 'status', 'date', 'catalog')
			->whereId('IN', array_map(fn(array $product) => $product['offer']['id'], array_values($basket)))
			->sort(['id' => SORT_ASC])
			->option('for-update')
			->getCollection();

		$cOfferOnSale = $cOffer->find(fn(\catalog\Offer $eOffer) => (
			$eOffer['status'] === \catalog\Offer::ACTIVE and
			(
				$eOffer['date']->is($eDate) or
				($eDate->hasCatalog() and $eOffer['catalog']->notEmpty() and in_array($eOffer['catalog']['id'], $eDate['catalogs']))
			)
		));

		return ($cOfferOnSale->count() === count($basket));

	}

	/**
	 * Le panier que la disponibilité relue sous verrou ne laisse plus commander. Le client retourne au panier
	 * avec le refus que `build()` rend sur le même défaut.
	 *
	 * `commit()` et non `rollBack()` : rien de la vente n'est écrit, et `rollBack()` remet la pile de
	 * transactions du cadriciel à zéro, transaction d'un appelant comprise. La fiche client et le compte, créés
	 * avant la transaction, restent.
	 */
	private static function refuseBasket(): void {

		\selling\Sale::model()->commit();

		\selling\Sale::fail('productsBasket.check');

	}

	/**
	 * Les fiches client d'une commande, une par structure servie. Un client désactivé par l'une d'elles est refusé. Les
	 * ventes qu'une commande porte déjà n'y passent pas : elles se modifient, se règlent et s'annulent après la désactivation.
	 *
	 * ⚠️ À appeler avant d'ouvrir la transaction. Deux commandes simultanées du même client sur la
	 * même structure créent la même fiche, et `UNIQUE(structure, user)` arrête la seconde : elle
	 * relit alors la fiche écrite par la première. Dans une transaction déjà ouverte, cette relecture
	 * ne la voit pas — l'instantané est figé au premier SELECT en REPEATABLE READ (mesuré le
	 * 12/09/2026) — et la commande partirait sans client.
	 */
	protected static function getOrAutocreateCustomers(Shop $eShop, \Collection $cStructure, \user\User $eUser): \Collection {

		// Toutes les structures d'abord : un refus ne laisse pas de fiche neuve chez les autres producteurs du panier
		foreach($cStructure as $eStructure) {

			if(\selling\CustomerLib::acceptShopOrder($eUser, $eStructure) === FALSE) {
				throw new \FailAction('shop\Sale::customer.refused', ['structure' => $eStructure, 'shop' => $eShop]);
			}

		}

		$cCustomer = new \Collection();

		foreach($cStructure as $eStructure) {
			$cCustomer[$eStructure['id']] = ShopLib::getOrAutocreateCustomer($eUser, $eStructure);
		}

		return $cCustomer;

	}

	protected static function createSharedByShop(Shop $eShop, \selling\Customer $eCustomer, \selling\Sale $eSaleSource, string $preparationStatus = \selling\Sale::CONFIRMED): \selling\Sale {

		$eSaleSource->expects([
			'shop',
			'shopDate' => ['deliveryDate'],
			'shopPoint', 'type', 'taxes'
		]);

		$eSaleSource['sharedCustomer'] = $eCustomer;

		$eSaleShared = new \selling\Sale([
			'shop' => $eSaleSource['shop'],
			'shopDate' => $eSaleSource['shopDate'],
			'shopPoint' => $eSaleSource['shopPoint'],
			'type' => $eSaleSource['type'],
			'taxes' => $eSaleSource['taxes'],
			'deliveredAt' => $eSaleSource['shopDate']['deliveryDate'] ?? \Clock::date(),
			'preparationStatus' => $preparationStatus,
			'profile' => \selling\Sale::SHARED,
			'structure' => $eShop['structure'],
			'customer' => $eCustomer,
			'discountPercent' => 0,
			'discountValue' => 0,
		]);

		\selling\SaleLib::fillVat($eSaleShared);

		\selling\SaleLib::create($eSaleShared);

		return $eSaleShared;

	}

	/** Les ventes qu'une commande collective compte dans son nombre et son total. */
	private static function getValidByShared(\selling\Sale $eSaleShared): \Collection {

		return \selling\Sale::model()
			->select(['id', 'structure', 'priceIncludingVat', 'priceExcludingVat'])
			->whereSharedParent($eSaleShared)
			->wherePreparationStatus('IN', self::getValidStatuses())
			->getCollection();

	}

	protected static function recalculateShared(\selling\Sale $eSaleShared, \Collection $cSale, array $updateProperties = []): void {

		$eSaleShared['sharedSales'] = $cSale->count();
		$eSaleShared['priceIncludingVat'] = round($cSale->sum('priceIncludingVat'), 2);
		$eSaleShared['priceExcludingVat'] = round($cSale->sum('priceExcludingVat'), 2);

		\selling\Sale::model()
			->select([...$updateProperties, 'sharedSales', 'priceIncludingVat', 'priceExcludingVat'])
			->update($eSaleShared);

	}

	/**
	 * Réaligne une commande collective sur les ventes qui lui restent, quand l'une d'elles part hors du
	 * panier du client : un producteur qui supprime ou annule la sienne.
	 *
	 * Une commande sans vente ne porte plus aucun article, et le client ne peut ni la modifier ni
	 * l'annuler, ces deux gestes passant par ses ventes : elle s'annule ici, ce qui lui rend la commande.
	 * Une commande déjà annulée ou expirée garde ses montants, ceux de ce que le client avait commandé.
	 *
	 * La commande appartient à la structure qui tient la boutique, et ses ventes aux participants, présents ou
	 * partis : `$eSale` est la vente qui part, lue en base par l'appelant, et la commande est la sienne.
	 *
	 * `$reopen` sert la vente qui revient dans la commande : annulée ou expirée en son absence, la commande se rouvre,
	 * confirmée, puisque le producteur prépare et livre de nouveau.
	 */
	public static function synchronizeShared(\selling\Sale $eSale, bool $reopen = FALSE): void {

		// La boutique est celle de la commande : l'avoir d'une vente fille, et sa copie livrée le même jour, gardent sa commande sans boutique
		$eSaleShared = \selling\Sale::model()
			->select(['id', 'structure', 'shop'])
			->whereId($eSale['sharedParent'])
			->get();

		if($eSaleShared->empty()) {
			return;
		}

		$eShop = ShopLib::getById($eSaleShared['shop']);

		$eSaleShared = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId($eSaleShared['id'])
			->whereShop($eShop)
			->get();

		if($eSaleShared->empty()) {
			return;
		}

		$closed = (in_array($eSaleShared['preparationStatus'], self::getValidStatuses()) === FALSE);

		if($closed and $reopen === FALSE) {
			return;
		}

		// Bornées par la commande, lue chez la structure qui tient la boutique, et non par les participations : un producteur parti garde ses ventes
		$cSale = self::getValidByShared($eSaleShared);

		self::recalculateShared($eSaleShared, $cSale);

		if($cSale->empty()) {
			\selling\SaleLib::updatePreparationStatus($eSaleShared, \selling\Sale::CANCELED);
		} else if($closed) {
			\selling\SaleLib::updatePreparationStatus($eSaleShared, \selling\Sale::CONFIRMED);
		}

	}

	/**
	 * Émet vers les abonnements aux webhooks ce qu'un changement d'état dit d'une commande de boutique : reçue
	 * quand elle entre dans l'état confirmé, annulée quand elle entre dans l'état annulé après avoir été reçue.
	 * `$eSale` est la vente relue en base avant l'écriture, `$preparationStatus` l'état qu'elle prend. Appelée
	 * dans la transaction de `\selling\SaleLib::update()`, avant l'historique du passage.
	 *
	 * Avec `emitByCreation()` et `emitByAssociation()`, qui annoncent les commandes confirmées sans passage
	 * d'état, aucune annulation n'est annoncée sans réception pour une commande née après l'abonnement. Deux
	 * bornes : une commande confirmée avant la création de l'abonnement peut être annoncée annulée sans avoir
	 * été annoncée reçue, et une commande reçue puis retirée de sa boutique (`dissociateShop()`) n'émet plus
	 * rien, son annulation comprise. Rattachée de nouveau à une date, elle est reçue une seconde fois. Une vente
	 * née préparée ou livrée sur une date reste muette, son annulation comprise.
	 *
	 * Ce que l'abonné sait de la commande est le dernier de ces deux faits dans son historique. Une commande
	 * confirmée, remise au panier par un changement de règlement (`changePaymentForShop()`), au brouillon ou
	 * dont la préparation est défaite, puis confirmée de nouveau, n'est pas reçue une seconde fois. Annulée
	 * puis confirmée de nouveau, elle l'est. Un panier annulé reste muet, et sa confirmation par le producteur
	 * est reçue, comme celle d'une vente qu'il a saisie en brouillon sur une date de la boutique.
	 *
	 * Une commande déjà reçue que le client a modifiée pendant qu'elle était au panier, où un changement de
	 * règlement l'avait remise, est annoncée modifiée quand elle est confirmée de nouveau, par le règlement sur
	 * place, le virement, la cagnotte ou la carte, et pas avant (`emitByCustomerUpdate()`). Le fait lu est le
	 * dernier de son entrée au panier et de sa modification : un second changement de règlement sans
	 * modification n'annonce rien. Il en va de même quand ce panier a expiré avant qu'un paiement par carte
	 * tardif le confirme : l'expiration n'a rien annoncé, l'abonné sait toujours la commande reçue, et il
	 * l'apprend modifiée sans la recevoir une seconde fois.
	 *
	 * La structure est celle de la vente, jamais la structure connectée : la commande collective porte celle
	 * qui tient la boutique, chaque vente celle de son producteur. Une vente hors de toute boutique n'émet rien.
	 */
	public static function emitByStatus(\selling\Sale $eSale, string $preparationStatus): void {

		$eSale->expects(['id', 'structure', 'shop', 'profile', 'preparationStatus']);

		if(
			$eSale['shop']->empty() or
			in_array($eSale['profile'], [\selling\Sale::SALE, \selling\Sale::SHARED]) === FALSE or
			in_array($preparationStatus, [\selling\Sale::CONFIRMED, \selling\Sale::CANCELED]) === FALSE
		) {
			return;
		}

		$received = self::isReceived($eSale);

		if($preparationStatus === \selling\Sale::CONFIRMED) {

			if($received === FALSE) {
				self::emitReceived($eSale);
			} else if(
				in_array($eSale['preparationStatus'], [\selling\Sale::BASKET, \selling\Sale::EXPIRED]) and
				\selling\HistoryLib::getLastFqnBySale($eSale, ['sale-basket', 'sale-updated-customer']) === 'sale-updated-customer'
			) {
				self::emitUpdated($eSale);
			}

		} else if($received) {

			\api\WebhookEventLib::emit(...match($eSale['profile']) {
				\selling\Sale::SALE => [$eSale['structure']['id'], ApiObserverLib::WEBHOOK_SALE_CANCELED, 'sale', $eSale['id']],
				\selling\Sale::SHARED => [$eSale['structure']['id'], ApiObserverLib::WEBHOOK_SHARED_SALE_CANCELED, 'sharedSale', $eSale['id']],
			});

		}

	}

	/**
	 * La commande qui revient reprend au disponible des boutiques ce que sa fermeture lui avait rendu. Elle revient même
	 * quand le stock ne suffit plus : le vendeur l'a voulu, ou le client vient de la payer.
	 *
	 * `$eSale` est la vente relue en base avant l'écriture, `$preparationStatus` l'état qu'elle prend. Appelée dans la
	 * transaction de `\selling\SaleLib::update()`, avant l'historique du passage.
	 */
	public static function takeAvailableBack(\selling\Sale $eSale, string $preparationStatus): void {

		$eSale->expects(['id', 'shop', 'profile', 'preparationStatus']);

		if(
			$eSale['shop']->empty() or
			$eSale['profile'] !== \selling\Sale::SALE or
			in_array($preparationStatus, [\selling\Sale::EXPIRED, \selling\Sale::CANCELED]) or
			self::hasReturnedAvailable($eSale) === FALSE
		) {
			return;
		}

		\catalog\OfferLib::removeAvailable(\selling\ItemLib::getBySale($eSale), zeroIfNegative: TRUE);

	}

	/**
	 * Si la fermeture de la vente a rendu ses articles au disponible : expirée, fermée après son expiration avec sa
	 * livraison (`DateLib::close()`), ou annulée par son client. Le vendeur qui annule laisse le disponible en l'état.
	 */
	private static function hasReturnedAvailable(\selling\Sale $eSale): bool {

		if($eSale['preparationStatus'] !== \selling\Sale::CANCELED) {
			return ($eSale['preparationStatus'] === \selling\Sale::EXPIRED);
		}

		$statusBefore = \selling\HistoryLib::getLastFqnBySale($eSale, ['sale-basket', 'sale-draft', 'sale-confirmed', 'sale-prepared', 'sale-delivered', 'sale-expired']);

		if($statusBefore === 'sale-expired') {
			return TRUE;
		}

		return \selling\HistoryLib::isCanceledByCustomer(
			\selling\Sale::model()
				->select(['id', 'customer' => ['user']])
				->whereId($eSale)
				->get()
		);

	}

	/**
	 * Une vente qui nait confirmée sur une boutique est une commande reçue, quelle que soit la main qui la
	 * crée : la commande collective passée sans carte, la vente d'un producteur qui rejoint une commande, celle
	 * que le producteur saisit lui-même sur une date. Appelée dans la transaction de
	 * `\selling\SaleLib::create()`, après l'historique de la naissance.
	 */
	public static function emitByCreation(\selling\Sale $eSale): void {

		$eSale->expects(['id', 'structure', 'profile', 'preparationStatus', 'shop']);

		if(
			in_array($eSale['profile'], [\selling\Sale::SALE, \selling\Sale::SHARED]) and
			$eSale['preparationStatus'] === \selling\Sale::CONFIRMED and
			$eSale['shop']->notEmpty()
		) {
			self::emitReceived($eSale);
		}

	}

	/**
	 * Une vente déjà confirmée que le producteur rattache à une date de boutique y devient une commande reçue.
	 * Appelée dans la transaction de `\selling\SaleLib::associateShop()`, après l'écriture de la boutique.
	 */
	public static function emitByAssociation(\selling\Sale $eSale): void {

		$eSale->expects(['id', 'structure', 'profile', 'shop']);

		if(
			$eSale['shop']->notEmpty() and
			in_array($eSale['profile'], [\selling\Sale::SALE, \selling\Sale::SHARED]) and
			self::isReceived($eSale)
		) {
			self::emitReceived($eSale);
		}

	}

	/**
	 * Le client vient de modifier sa commande (`updateForShop()`) : articles, quantités, point de retrait ou
	 * commentaire. Annoncée modifiée si l'abonné la sait reçue et si elle n'attend pas son règlement au panier,
	 * auquel cas sa confirmation l'annoncera (`emitByStatus()`). Appelée dans la transaction de la
	 * modification, après son historique, sur la vente telle qu'elle vient d'être écrite. Une commande jamais
	 * confirmée reste muette, comme celle que la même modification vient d'annuler.
	 *
	 * Les modifications de la structure (articles, remise, date de livraison, client) n'annoncent rien.
	 */
	public static function emitByCustomerUpdate(\selling\Sale $eSale): void {

		$eSale->expects(['id', 'structure', 'profile', 'shop', 'preparationStatus']);

		if(
			$eSale['shop']->notEmpty() and
			in_array($eSale['profile'], [\selling\Sale::SALE, \selling\Sale::SHARED]) and
			$eSale['preparationStatus'] !== \selling\Sale::BASKET and
			self::isReceived($eSale)
		) {
			self::emitUpdated($eSale);
		}

	}

	/**
	 * Ce que l'abonné sait d'une commande : reçue quand le dernier de ses faits de confirmation et d'annulation
	 * est une confirmation.
	 */
	private static function isReceived(\selling\Sale $eSale): bool {
		return (\selling\HistoryLib::getLastFqnBySale($eSale, ['sale-confirmed', 'sale-canceled']) === 'sale-confirmed');
	}

	private static function emitReceived(\selling\Sale $eSale): void {

		$eSale->expects(['id', 'structure', 'profile']);

		\api\WebhookEventLib::emit(...match($eSale['profile']) {
			\selling\Sale::SALE => [$eSale['structure']['id'], ApiObserverLib::WEBHOOK_SALE_RECEIVED, 'sale', $eSale['id']],
			\selling\Sale::SHARED => [$eSale['structure']['id'], ApiObserverLib::WEBHOOK_SHARED_SALE_RECEIVED, 'sharedSale', $eSale['id']],
		});

	}

	private static function emitUpdated(\selling\Sale $eSale): void {

		$eSale->expects(['id', 'structure', 'profile']);

		\api\WebhookEventLib::emit(...match($eSale['profile']) {
			\selling\Sale::SALE => [$eSale['structure']['id'], ApiObserverLib::WEBHOOK_SALE_UPDATED, 'sale', $eSale['id']],
			\selling\Sale::SHARED => [$eSale['structure']['id'], ApiObserverLib::WEBHOOK_SHARED_SALE_UPDATED, 'sharedSale', $eSale['id']],
		});

	}

	public static function autoCreatePayment(\structure\Structure $eStructure, Shop $eShop, \selling\Sale $eSale): void {

		$eSale->expects([
			'customer' => ['defaultPaymentMethod']
		]);

		if($eShop['hasPayment'] === FALSE) {

			$eMethod = \payment\MethodLib::getDefaultForCustomer($eSale['customer']);

			if($eMethod->empty()) {

				if($eShop->isShared()) {
					$eMethod = \payment\MethodLib::getById($eShop['cShare'][$eStructure['id']]['paymentMethod']);
				} else {
					$eMethod = \payment\MethodLib::getById($eShop['paymentMethod']);
				}

			}

			if($eMethod->notEmpty()) {

				if($eMethod['fqn'] === \payment\MethodLib::WALLET) {

					$eCustomer = $eSale['customer'];

					if($eCustomer->canSpendWalletFromShop() === FALSE) {
						$eMethod = new \payment\Method();
					} else if($eCustomer->acceptWallet()) {

					} else if(
						$eCustomer->acceptHasWallet() and
						$eStructure->conf(\selling\Configuration::class)['walletShopAutoCreate']
					) {
						\payment\WalletLib::enable($eCustomer, 0);
					} else {
						$eMethod = new \payment\Method();
					}

				} else {

					if($eMethod->acceptCustomer($eSale['customer']) === FALSE) {
						$eMethod = new \payment\Method();
					}

				}

			}

			// Une commande d'une boutique sans compte n'est pas réglée par la cagnotte de la fiche à laquelle son adresse e-mail
			// la rattache : elle se confirme sans règlement, et le producteur choisit comment l'encaisser
			if(
				$eMethod->notEmpty() and
				$eMethod['fqn'] === \payment\MethodLib::WALLET and
				$eSale['customer']->canSpendWalletFromShop() === FALSE
			) {
				$eMethod = new \payment\Method();
			}

			if(
				$eMethod->notEmpty() and
				$eMethod['fqn'] === \payment\MethodLib::WALLET
			) {
				self::createWalletPayment($eSale);
			} else {
				self::createDirectPayment($eMethod, $eSale);
			}

		}

	}

	public static function buildReference(\selling\Sale $eSaleReference, \user\User $eUser, array &$properties = []): void {

		// Un créneau sans date de livraison date la vente du jour de sa création. Une commande modifiée garde la sienne :
		// elle sert ici de référence aux lignes qu'elle recrée, qui doivent porter la date de la vente
		$referenceDate = $eSaleReference['shopDate']['deliveryDate'] ?? ($eSaleReference->exists() ? $eSaleReference['deliveredAt'] : \Clock::date());

		$eSaleReference->merge([
			'profile' => \selling\Sale::SALE,
			'deliveredAt' => $referenceDate,
			'shopPoint' => PointLib::getById($eSaleReference['shopPoint'])
		]);

		if(
			$eSaleReference['shopPoint']->notEmpty() and
			$eSaleReference['shopPoint']['type'] === Point::HOME
		) {
			$eUser->copyDeliveryAddress($eSaleReference, $properties);
		}

	}

	/**
	 * La somme que la boutique a affichée pour la vente d'une structure, remise du client comprise
	 * (`BasketLib::reorganizeByStructure()`), avec la livraison d'une boutique personnelle, la seule qui en facture.
	 */
	private static function getPriceDisplayed(\selling\Sale $eSale, array $basketStructure): float {

		if($eSale['shop']->isPersonal()) {
			return round($basketStructure['price'] + ($eSale['shipping'] ?? 0.0), 2);
		} else {
			return $basketStructure['price'];
		}

	}

	/**
	 * Un client professionnel achète hors taxes, même sur une date pour les particuliers (`Sale::getTypeForCustomer()`),
	 * dont la boutique affiche et pose les prix toutes taxes comprises : chaque ligne posée au prix de l'offre passe hors
	 * taxes à son taux, comme la livraison. Une ligne reprise à son ancien prix (`buildItems()`) porte déjà les taxes de
	 * sa vente, et une vente sans TVA garde ses prix, qu'aucune taxe ne grève.
	 *
	 * Rend le dépassement du total que `\selling\SaleLib::absorbExcess()` peut absorber, un centime par prix converti
	 * plus un pour l'arrondi de la TVA, ou NULL quand rien ne change de taxes.
	 */
	private static function convertForCustomer(\selling\Sale $eSale, Date $eDate, \Collection $cItem): ?float {

		$eSale->expects(['taxes', 'hasVat', 'shop' => ['shared']]);

		if(
			$eDate['type'] !== Date::PRIVATE or
			$eSale['taxes'] !== \selling\Sale::EXCLUDING or
			$eSale['hasVat'] === FALSE
		) {
			return NULL;
		}

		$converted = 0;

		foreach($cItem as $eItem) {

			if($eItem['customerControl'] !== \selling\Item::FREE) {
				continue;
			}

			$eItem['unitPrice'] = $eItem->calcUnitPriceExcludingVat($eItem['unitPrice']);
			$eItem['unitPriceInitial'] = $eItem->calcUnitPriceExcludingVat($eItem['unitPriceInitial']);

			$converted++;

		}

		if(
			$eSale['shop']->isPersonal() and
			$eSale['shipping'] !== NULL
		) {

			$eSale['shipping'] = excluding_from_including($eSale['shipping'], \selling\SaleLib::getShippingVatRate($eSale, $cItem));

			$converted++;

		}

		return round(($converted + 1) / 100, 2);

	}

	public static function buildItems(\Collection $cStructure, array $basket, float &$total, \Collection $cItemControlled = new \Collection()): \Collection {

		$ccItem = new \Collection()->setDepth(2);

		foreach($basket as ['offer' => $eOffer, 'number' => $number]) {

			$eProduct = $eOffer['product'];
			$eStructure = $cStructure[$eProduct['structure']['id']];

			// Le palier se choisit sur la quantité commandée, et le prix qui en sort est figé sur la
			// ligne : une commande passée ne change pas de prix quand les paliers du produit changent.
			// `unitPriceInitial` porte le prix barré jusqu'à la confirmation et à la facture, comme
			// pour une remise — sans lui, la réduction disparaît à l'instant où le client s'engage.
			// Une ligne que le client ne contrôle pas entièrement a été posée par le producteur :
			// elle est recréée à son prix d'origine, pas au prix courant de l'offre.
			$eItemControlled = $cItemControlled->find(fn(\selling\Item $eItem) => $eItem['product']->is($eProduct), limit: 1, default: new \selling\Item());

			if($eItemControlled->notEmpty()) {
				$unitPrice = $eItemControlled['unitPrice'];
				$unitPriceInitial = $eItemControlled['unitPriceInitial'];
				$customerControl = $eItemControlled['customerControl'];
			} else {
				$unitPrice = $eOffer->getPriceForNumber($number);
				$unitPriceInitial = $eOffer->getPriceInitialForNumber($number);
				$customerControl = \selling\Item::FREE;
			}

			$eItem = new \selling\Item([
				'product' => $eProduct,
				'structure' => $eStructure,
				'catalog' => $eOffer['catalog'],
				'offer' => $eOffer['catalog']->empty() ? $eOffer : new \catalog\Offer(),
				'packaging' => $eOffer['packaging'],
				'locked' => \selling\Item::PRICE,
				'unitPrice' => $unitPrice,
				'unitPriceInitial' => $unitPriceInitial,
				'vatRate' => \product\ProductSetting::getVatRate($eStructure, $eProduct['vat']),
				'number' => $number,
				'customerControl' => $customerControl,
			]);

			$total += $number * ($eOffer['packaging'] ?? 1) * $unitPrice;

			$ccItem[$eStructure['id']] ??= new \Collection();
			$ccItem[$eStructure['id']]->append($eItem);

		}

		$total = round($total, 2);

		return $ccItem;

	}

	/** Les lignes de souscription d'une vente, parmi celles que `updateForShop()` garde. */
	private static function getSubscriptionItems(\Collection $cItemSubscription, \selling\Sale $eSale): \Collection {

		return $cItemSubscription->find(fn(\selling\Item $eItem) => $eItem['sale']->is($eSale));

	}

	private static function checkControlled(array $basket, \Collection $cItemControlled): void {

		foreach($cItemControlled as $eItem) {

			$number = $basket[$eItem['product']['id']]['number'] ?? 0.0;

			if($number === 0.0) {
				throw new \FailAction('selling\Item::customerControl.removed', [$eItem['name']]);
			}

			if(
				$eItem['customerControl'] === \selling\Item::LOCKED and
				round($number, 4) !== round($eItem['number'], 4)
			) {
				throw new \FailAction('selling\Item::customerControl.locked', [$eItem['name']]);
			}

		}

	}

	private static function applyShopOrderMin(\selling\Sale $eSale, float $price): void {

		$orderMin = $eSale['shopPoint']['orderMin'] ?? $eSale['shop']['orderMin'];

		if($orderMin > 0 and $price < $orderMin) {

			if($eSale['shopPoint']->empty()) {
				throw new \FailAction('selling\Sale::orderMin.shop', [$orderMin]);
			} else {
				throw new \FailAction('selling\Sale::orderMin.check');
			}

		}

	}

	private static function applyShopShipping(\selling\Sale $eSale, float $price) {

		$shipping = $eSale['shopPoint']['shipping'] ?? $eSale['shop']['shipping'];
		$shippingUntil = $eSale['shopPoint']['shippingUntil'] ?? $eSale['shop']['shippingUntil'];

		if(
			$shipping > 0 and
			($shippingUntil === NULL or $price < $shippingUntil)
		) {
			$eSale['shipping'] = $shipping;
		} else {
			$eSale['shipping'] = NULL;
		}

	}

	public static function canUpdateForShop(\selling\Sale $eSale): bool {

		return in_array($eSale['paymentStatus'], [NULL, \selling\Sale::NOT_PAID]);

	}

	public static function changePaymentForShop(\selling\Sale $eSale): void {

		$eSale['preparationStatus'] = \selling\Sale::BASKET;
		\selling\SaleLib::update($eSale, ['preparationStatus']);

		\selling\HistoryLib::createByElement($eSale, 'sale-update-payment');

	}

	/**
	 * Remet au panier une commande confirmée dont le client veut changer le moyen de paiement. L'état se relit sous
	 * verrou : la structure a pu annuler ou préparer la commande, ou un avis la marquer payée, depuis que la page l'a lue.
	 *
	 * @return bool FALSE si la commande ne l'accepte plus, rien n'étant alors écrit
	 */
	public static function changePaymentByCustomer(\selling\Sale $eSale): bool {

		\selling\Sale::model()->beginTransaction();

		if(
			\selling\Sale::model()->reloadForUpdate($eSale, ['preparationStatus', 'paymentStatus', 'invoice']) === FALSE or
			$eSale->acceptUpdatePaymentByCustomer() === FALSE
		) {
			\selling\Sale::model()->commit();
			return FALSE;
		}

		self::changePaymentForShop($eSale);

		\selling\Sale::model()->commit();

		return TRUE;

	}

	public static function updateForShop(\selling\Sale $eSaleReference, \Collection $cSaleExisting, \user\User $eUser, array $discounts): ?string {

		// La suite décide par le régime de la boutique : sur une commande passée sous l'autre régime,
		// elle fabriquerait une mère à une commande qui n'en a pas, ou recalculerait une mère absente
		if($eSaleReference->hasShopRegime() === FALSE) {
			throw new \Exception('Shop regime security');
		}

		$eSaleReference->expects([
			'shop' => [
				'shared',
			],
			'basket'
		]);

		if(self::canUpdateForShop($eSaleReference) === FALSE) {
			throw new \Exception('Payment security');
		}

		$eShop = $eSaleReference['shop'];
		$eDate = $eSaleReference['shopDate'];
		$cStructure = $eShop['cStructure'];

		$properties = ['preparationStatus', 'shopPoint', 'shopUpdated', 'shipping'];

		if($eShop['comment']) {
			$properties[] = 'shopComment';
		}

		self::buildReference($eSaleReference, $eUser, $properties);

		// La part due d'une souscription d'AMAP ne se supprime ni ne se modifie par la boutique. Elle
		// reste hors du panier, qui ne la porte pas, hors de la reconstruction des lignes, et garde la
		// vente qui la porte quand le panier de sa structure se vide. Le même produit, commandé en plus,
		// est une ligne libre à côté d'elle.
		$cItemControlled = \selling\ItemLib::getControlledBySales($cSaleExisting);
		$cItemSubscription = $cItemControlled->find(fn(\selling\Item $eItem) => $eItem['subscription']->notEmpty());
		$cItemControlled = $cItemControlled->find(fn(\selling\Item $eItem) => $eItem['subscription']->empty());

		self::checkControlled($eSaleReference['basket'], $cItemControlled);

		// Ajout des produits
		$total = 0.0;
		$ccItem = self::buildItems($cStructure, $eSaleReference['basket'], $total, $cItemControlled);

		if(
			$eSaleReference['basket'] !== [] or
			$cItemSubscription->empty()
		) {
			self::applyShopOrderMin($eSaleReference, $total);
		}

		if($eShop->isPersonal()) {
			self::applyShopShipping($eSaleReference, $total);
		}

		// Une structure qui rejoint une commande partagée en cours de route n'a pas encore de vente,
		// donc pas forcément de fiche client
		$cCustomer = self::getOrAutocreateCustomers(
			$eShop,
			$cStructure->find(fn($eStructure) => (
				$ccItem->offsetExists($eStructure['id']) and
				$cSaleExisting->offsetExists($eStructure['id']) === FALSE
			)),
			$eUser
		);

		// Les connexions mises en cache hors transaction : `SharedPaymentLib::closeAttempt()` les relit telles quelles,
		// et un refus du prestataire se marque sur une connexion lue avant la transaction
		if($eShop->isShared()) {
			SharedCardLib::readConnections($eSaleReference);
		}

		$cPaymentRead = self::closeCheckoutsWaiting($eSaleReference, 'updateByCustomer.cardCheckout');

		if($cPaymentRead === NULL) {
			return NULL;
		}

		\selling\Sale::model()->beginTransaction();

			// Les ventes d'abord, les offres ensuite : c'est l'ordre du producteur qui ajoute une ligne
			// (`ItemLib::createCollection()`), et deux ordres contraires s'interbloquent. Les lignes se lisent après
			// l'attente : un envoi répété relit celles que le précédent vient d'écrire, et ne recrédite pas deux fois
			// les lignes qu'il a déjà remplacées. La commande commune d'une boutique collective en est, à son rang
			// d'identifiant, comme dans `cancelForShop()` et `SharedPaymentLib::lock()`. Dans une boutique personnelle, c'est
			// la vente elle-même. L'état relu garde ce qui suit
			$cSaleLocked = \selling\Sale::model()
				->select(['id', 'preparationStatus', 'paymentStatus'])
				->whereId('IN', array_unique([$eSaleReference['id'], ...$cSaleExisting->getIds()]))
				->sort(['id' => SORT_ASC])
				->option('for-update')
				->getCollection(index: 'id');

			// Les pages se sont fermées hors du verrou : un avis a pu payer la commande pendant ce temps, un choix de la
			// carte en ouvrir une autre, la structure la préparer ou l'annuler. Rien ne s'écrit alors : `preparationStatus`,
			// qui vient de la mémoire de l'appelant, rouvrirait une commande annulée. Dans une boutique collective,
			// `closeAttempt()` juge plus bas la carte et le paiement
			$eSaleLocked = $cSaleLocked[$eSaleReference['id']];

			if($eShop->isPersonal()) {

				if(self::canUpdateForShop($eSaleLocked) === FALSE) {
					\selling\Sale::model()->commit();
					\Fail::log('shop\Sale::update.payment');
					return NULL;
				}

				if(self::hasCheckoutOpenedSince($eSaleReference, $cPaymentRead)) {
					\selling\Sale::model()->commit();
					\selling\Sale::fail('updateByCustomer.cardCheckout');
					return NULL;
				}

			}

			if(in_array($eSaleLocked['preparationStatus'], [\selling\Sale::DRAFT, \selling\Sale::BASKET, \selling\Sale::CONFIRMED], TRUE) === FALSE) {
				\selling\Sale::model()->commit();
				return ShopUi::confirmationUrl($eShop, $eDate, $eSaleReference);
			}

			// Un producteur d'une boutique collective annule ou prépare sa vente sans que la commande commune change d'état :
			// le client revoit alors son panier
			if($cSaleExisting->contains(fn(\selling\Sale $eSale) => $cSaleLocked[$eSale['id']]['preparationStatus'] !== $eSale['preparationStatus'])) {
				self::refuseBasket();
				return NULL;
			}

			if(
				$eShop->isShared() and
				SharedPaymentLib::closeAttempt($eSaleReference) === FALSE
			) {
				\selling\Sale::model()->commit();
				\selling\Sale::fail('updateByCustomer.cardCheckout');
				return NULL;
			}

			// Lue après l'attente du verrou des ventes, et sans verrou : la date passe avant elles dans l'ordre des verrous
			$eDateCatalogs = Date::model()
				->select('id', 'catalogs')
				->whereId($eDate)
				->get();

			if(
				BasketLib::checkAvailableLocked($eSaleReference['basket'], \selling\ItemLib::getBySales($cSaleExisting)) === FALSE or
				self::isBasketOnSale($eDateCatalogs, $eSaleReference['basket']) === FALSE
			) {
				self::refuseBasket();
				return NULL;
			}

			$cSaleNew = new \Collection();
			$cSaleCanceled = new \Collection();

			[$basketByStructure] = BasketLib::reorganizeByStructure($eShop, $eSaleReference['basket'], $discounts);

			foreach($cStructure as $eStructure) {

				$eSaleExisting = $cSaleExisting[$eStructure['id']] ?? new \selling\Sale();

				if($ccItem->offsetExists($eStructure['id'])) {

					$cItem = $ccItem[$eStructure['id']];

					if($eSaleExisting->notEmpty()) {

						$cItemKept = self::getSubscriptionItems($cItemSubscription, $eSaleExisting);

						// La part due se distribue au point de la souscription : le point choisi pour le
						// panier ne déplace pas la vente qui la porte.
						$propertiesSale = $cItemKept->empty() ? $properties : array_values(array_diff($properties, ['shopPoint']));

						$eSaleExisting->merge([
							'shopUpdated' => TRUE,
							'cItem' => $cItem,
						] + $eSaleReference->extracts($propertiesSale));

						$priceDisplayed = self::getPriceDisplayed($eSaleExisting, $basketByStructure[$eStructure['id']]);
						$excessMax = self::convertForCustomer($eSaleExisting, $eDate, $cItem);

						$cItem->setColumn('sale', $eSaleExisting);
						$cItem->setColumn('customer', $eSaleExisting['customer']);

						\selling\SaleLib::update($eSaleExisting, $propertiesSale);
						\selling\ItemLib::createCollection($eSaleExisting, $cItem, replace: TRUE, cItemKept: $cItemKept);

						if($excessMax !== NULL) {
							\selling\SaleLib::absorbExcess($eSaleExisting, $priceDisplayed, $excessMax);
						}

						\selling\HistoryLib::createByElement($eSaleExisting, 'sale-updated-customer');

						self::emitByCustomerUpdate($eSaleExisting);

						$cSaleNew[] = $eSaleExisting;

					} else {

						if($eShop->isShared() === FALSE) {
							throw new \UnsupportedException();
						}

						$eCustomer = $cCustomer[$eStructure['id']];

						$eSaleNew = (clone $eSaleReference)->merge([
							'id' => NULL,
							'structure' => $eStructure,
							'customer' => $eCustomer,
							'discountPercent' => $discounts[$eStructure['id']] ?? 0,
							'discountValue' => 0,
							'cItem' => $cItem,
							'sharedParent' => $eSaleReference
						]);

						$eSaleNew['type'] = $eSaleNew->getTypeForCustomer($eCustomer);
						$eSaleNew['taxes'] = $eSaleNew->getTaxesFromType();

						\selling\SaleLib::fillVat($eSaleNew);

						$priceDisplayed = self::getPriceDisplayed($eSaleNew, $basketByStructure[$eStructure['id']]);
						$excessMax = self::convertForCustomer($eSaleNew, $eDate, $cItem);

						$cItem->setColumn('sale', $eSaleNew);
						$cItem->setColumn('customer', $eCustomer);

						\selling\SaleLib::create($eSaleNew);
						\selling\ItemLib::createCollection($eSaleNew, $cItem);

						if($excessMax !== NULL) {
							\selling\SaleLib::absorbExcess($eSaleNew, $priceDisplayed, $excessMax);
						}

						// Une commande au panier attend le choix du client, sur la page du règlement. Hors du panier, la
						// vente du producteur qui rejoint la commande nait dans l'état de celle-ci, et sa création
						// l'annonce reçue
						if($eSaleNew['preparationStatus'] !== \selling\Sale::BASKET) {
							self::autoCreatePayment($eStructure, $eShop, $eSaleNew);
						}

						$cSaleNew[] = $eSaleNew;

					}

				} else {

					if($eSaleExisting->notEmpty()) {

						if($eShop->isShared() === FALSE) {
							throw new \UnsupportedException();
						}

						$cItemKept = self::getSubscriptionItems($cItemSubscription, $eSaleExisting);

						if($cItemKept->empty()) {
							$cSaleCanceled[] = $eSaleExisting;
						} else {

							\selling\ItemLib::deleteCollection($eSaleExisting, \selling\ItemLib::getReplaced($eSaleExisting, $cItemKept));

							$cSaleNew[] = $eSaleExisting;

						}

					}

				}

			}

			// Après les ventes créées : une vente annulée réaligne la commande sur celles qui restent
			// (`synchronizeShared()`), qui l'annulerait si les nouvelles n'existaient pas encore
			if($cSaleCanceled->notEmpty()) {
				\selling\SaleLib::updatePreparationStatusCollection($cSaleCanceled, \selling\Sale::CANCELED);

				// Comme la commande entière que le client annule (`Shop.o.php`, `saleCanceled()`)
				foreach($cSaleCanceled as $eSaleCanceled) {
					\catalog\OfferLib::addAvailable(\selling\ItemLib::getBySale($eSaleCanceled));
				}

			}

			// Dans la transaction : l'événement de la commande collective y est écrit après son recalcul, et
			// l'abonné qui la relit n'en reçoit jamais l'ancien total. Aucun fait d'historique sur elle : une
			// commande collective reçue ne revient pas au panier (`Sale::acceptUpdatePaymentByCustomer()`), sa
			// confirmation n'a donc jamais de modification en attente à relire (`emitByStatus()`)
			if($eShop->isShared()) {

				self::recalculateShared($eSaleReference, $cSaleNew, $properties);

				// Relue : `buildReference()` a posé sur la commande en mémoire le profil des ventes qu'elle engendre
				$eSaleShared = \selling\Sale::model()
					->select('id', 'structure', 'profile', 'shop', 'preparationStatus')
					->whereId($eSaleReference)
					->get();

				self::emitByCustomerUpdate($eSaleShared);

			}

		\selling\Sale::model()->commit();

		if($eSaleReference['preparationStatus'] === \selling\Sale::BASKET) {

			// La commande modifiée ne se paie plus par carte : elle se confirme comme une commande passée sans carte
			if(
				$eShop->isShared() and
				SharedPaymentLib::isCardPayable($eShop, self::getSalesByReference($eShop, $eDate, $eSaleReference)) === FALSE and
				SharedPaymentLib::confirmDirect($eShop, $eDate, $eSaleReference, \selling\ItemLib::getBySales($cSaleNew))
			) {
				return ShopUi::confirmationUrl($eShop, $eDate, $eSaleReference).'&success=shop\\Shop::sharedCardWithdrawn';
			}

			return ShopUi::paymentUrl($eShop, $eDate, $eSaleReference);

		} else {

			$cItemLinearized = $ccItem->linearize();
			$group = $eShop->isShared();
			self::notify('saleUpdated', $eSaleReference, $cItemLinearized, $group);

			if($group) {
				NotificationLib::sharedSaleUpdated($cSaleExisting, $cSaleNew);
			}

			return ShopUi::confirmationUrl($eShop, $eDate, $eSaleReference);

		}

	}

	/**
	 * Le plus petit paiement par carte que ce prestataire accepte, ou NULL sans prestataire de la carte. Il prend le
	 * prestataire déjà lu (`ConfigurationLib::getCardPartner()`), dont chaque lecture interroge les connexions.
	 */
	public static function getCardAmountMin(?string $cardPartner): ?float {

		return match($cardPartner) {
			\payment\Configuration::STRIPE => \payment\PartnerLib::getCardMinimum(\payment\Link::STRIPE),
			\payment\Configuration::SUMUP => \payment\PartnerLib::getCardMinimum(\payment\Link::SUMUP),
			NULL => NULL
		};

	}

	/**
	 * Le prestataire de la carte refuse un paiement sous son minimum (`getCardAmountMin()`) : la carte d'une commande
	 * de ce montant n'est ni proposée ni ouverte.
	 */
	public static function isCardBelowMinimum(\selling\Sale $eSale, ?float $amountMin): bool {

		$eSale->expects(['priceIncludingVat']);

		return (
			$amountMin !== NULL and
			$eSale['priceIncludingVat'] < $amountMin
		);

	}

	public static function createPayment(?string $payment, \selling\Sale $eSaleReference): string {

		// La page ne propose pas la carte sous ce montant, mais le POST se contourne. Le refus précède toute lecture
		// chez le prestataire, qui fermerait la page d'une tentative précédente pour n'en ouvrir aucune.
		if($payment === \payment\MethodLib::ONLINE_CARD) {

			$amountMin = self::getCardAmountMin(\payment\ConfigurationLib::getCardPartner($eSaleReference['structure']));

			if(self::isCardBelowMinimum($eSaleReference, $amountMin)) {
				throw new \FailAction('shop\Shop::payment.cardMinimum', ['amount' => $amountMin]);
			}

		}

		return self::attemptPayment($payment, $eSaleReference);

	}

	/**
	 * Les requêtes au prestataire de la carte partent hors de toute transaction : la page de la tentative précédente se
	 * ferme, la neuve s'ouvre, puis elle ne s'inscrit sur la vente que si rien n'a changé pendant ces requêtes
	 * (`createPaymentLocked()`). Une page de trop peut s'ouvrir chez le prestataire, jamais être rendue au client.
	 *
	 * `$retry` borne à une la reprise de la requête qui trouve d'autres règlements que ceux qu'elle a lus : elle ferme
	 * alors la page de l'autre, et lève la seconde fois.
	 */
	private static function attemptPayment(?string $payment, \selling\Sale $eSaleReference, bool $retry = TRUE): string {

		$confirmationUrl = ShopUi::confirmationUrl($eSaleReference['shop'], $eSaleReference['shopDate'], $eSaleReference);

		$eSaleRead = \selling\Sale::model()
			->select(['preparationStatus', 'paymentStatus'])
			->whereId($eSaleReference)
			->get();

		if(self::isWaitingPayment($eSaleRead) === FALSE) {
			return $confirmationUrl;
		}

		$cPayment = \payment\PaymentTransactionLib::getAll($eSaleReference);

		if(self::expireCheckouts($eSaleReference, $cPayment) === FALSE) {

			// La confirmation montre la commande payée quand le prestataire laisse enregistrer le paiement sans son avis.
			// Un échec ne renvoie pas le client au choix du règlement : il a payé, et l'avis reste attendu
			self::settleWaiting($eSaleReference);

			return $confirmationUrl;

		}

		$partner = NULL;
		$checkout = NULL;

		if($payment === \payment\MethodLib::ONLINE_CARD) {

			$partner = match(\payment\ConfigurationLib::getCardPartner($eSaleReference['structure'])) {
				\payment\Configuration::STRIPE => \payment\Link::STRIPE,
				\payment\Configuration::SUMUP => \payment\Link::SUMUP,
				// La page a proposé la carte, et Stripe vient de refuser la connexion en fermant la page de la tentative
				// précédente (`payment\PaymentOnlineLib::expireCheckout()`)
				NULL => throw new \Exception('Stripe connection refused')
			};

			$checkout = \payment\PartnerLib::createSaleCheckout(
				$eSaleReference,
				$confirmationUrl,
				ShopUi::paymentUrl($eSaleReference['shop'], $eSaleReference['shopDate'], $eSaleReference),
				self::getCheckoutExpiresAt(),
				$partner
			);

		}

		try {
			$url = self::createPaymentLocked($payment, $eSaleReference, $cPayment, $checkout, $partner);
		} catch(\Throwable $e) {

			if($checkout !== NULL) {
				self::closeUnusedCheckout($eSaleReference, $checkout, $partner);
			}

			throw $e;

		}

		if($checkout !== NULL and $url !== $checkout['url']) {
			self::closeUnusedCheckout($eSaleReference, $checkout, $partner);
		}

		if($url !== NULL) {
			return $url;
		}

		if($retry === FALSE) {
			throw new \Exception('Payments of sale #'.$eSaleReference['id'].' changed twice while choosing a payment');
		}

		return self::attemptPayment($payment, $eSaleReference, retry: FALSE);

	}

	/**
	 * Remplace les règlements `$cPaymentRead` de la vente par celui du mode choisi, et rend l'adresse où envoyer le
	 * client : celle de la page `$checkout`, inscrite sur la vente, ou une autre quand elle ne l'est pas. NULL quand la
	 * vente porte d'autres règlements que `$cPaymentRead`, dont les pages n'ont pas été fermées.
	 */
	private static function createPaymentLocked(?string $payment, \selling\Sale $eSaleReference, \Collection $cPaymentRead, ?array $checkout, ?string $partner): ?string {

		\selling\Sale::model()->beginTransaction();

		try {

			// Un double envoi du formulaire fait courir deux requêtes sur la même vente : sans ce verrou, chacune
			// supprime les règlements qu'elle a lus puis crée le sien, et la vente en garde deux non payés. Il
			// précède toute lecture de la transaction, pour que les règlements relus derrière lui soient ceux
			// que l'autre requête a validés pendant l'attente.
			$eSaleLocked = \selling\Sale::model()
				->select(['preparationStatus', 'paymentStatus', 'priceIncludingVat'])
				->whereId($eSaleReference)
				->getForUpdate();

			// Le producteur a pu préparer ou annuler la vente, ou un règlement l'a payée, depuis la lecture de l'appelant
			if(self::isWaitingPayment($eSaleLocked) === FALSE) {
				\selling\Sale::model()->commit();
				return ShopUi::confirmationUrl($eSaleReference['shop'], $eSaleReference['shopDate'], $eSaleReference);
			}

			$eSaleReference['cPayment'] = \payment\PaymentTransactionLib::getAll($eSaleReference);

			if($eSaleReference['cPayment']->getIds() !== $cPaymentRead->getIds()) {
				\selling\Sale::model()->commit();
				return NULL;
			}

			// La page ou la cagnotte encaisserait l'ancien montant : le client revient au choix du règlement, qui affiche
			// le nouveau
			if($eSaleLocked['priceIncludingVat'] !== $eSaleReference['priceIncludingVat']) {
				\selling\Sale::model()->commit();
				return ShopUi::paymentUrl($eSaleReference['shop'], $eSaleReference['shopDate'], $eSaleReference);
			}

			self::deletePayments($eSaleReference);

			// On crée le paiement
			switch($payment) {

				case \payment\MethodLib::ONLINE_CARD :
					self::createCheckoutPayment($eSaleReference, $checkout, $partner);
					$url = $checkout['url'];
					break;

				case \payment\MethodLib::WALLET :
					self::createWalletPayment($eSaleReference);
					$url = ShopUi::confirmationUrl($eSaleReference['shop'], $eSaleReference['shopDate'], $eSaleReference);
					break;

				case \payment\MethodLib::TRANSFER :
					self::createDirectPayment(\payment\MethodLib::getByFqn($eSaleReference['structure'], \payment\MethodLib::TRANSFER), $eSaleReference);
					$url = ShopUi::confirmationUrl($eSaleReference['shop'], $eSaleReference['shopDate'], $eSaleReference);
					break;

				default :
					self::createDirectPayment(new \payment\Method(), $eSaleReference);
					$url = ShopUi::confirmationUrl($eSaleReference['shop'], $eSaleReference['shopDate'], $eSaleReference);
					break;

			}

		// Le portefeuille refuse par une action : la transaction qui porte le verrou ne doit pas lui survivre.
		} catch(\Throwable $e) {

			\selling\Sale::model()->rollBack();

			throw $e;

		}

		\selling\Sale::model()->commit();

		return $url;

	}

	// Le mode de règlement ne se choisit que sur une vente au panier, et jamais sur une vente payée
	private static function isWaitingPayment(\selling\Sale $eSale): bool {

		return (
			$eSale['preparationStatus'] === \selling\Sale::BASKET and
			$eSale['paymentStatus'] !== \selling\Sale::PAID
		);

	}

	/**
	 * Ferme chez leur prestataire les pages de paiement que portent les règlements en attente `$cPayment`, et rend FALSE
	 * quand l'une a été payée : son règlement attend l'avis du prestataire, et une autre page ferait payer deux fois.
	 * Lève quand le prestataire ne dit pas si la page a été payée.
	 */
	private static function expireCheckouts(\selling\Sale $eSale, \Collection $cPayment): bool {

		foreach($cPayment as $ePayment) {

			if($ePayment->isStripeCheckoutWaiting()) {
				$isExpired = \payment\PaymentOnlineLib::expireCheckout($ePayment);
			// Un compte SumUp délié ne relit plus ses pages : leur règlement se supprime sans les fermer, pour que le
			// client puisse choisir un autre mode
			} else if(
				$ePayment['status'] === \payment\Payment::NOT_PAID and
				$ePayment['onlineCheckoutId'] !== NULL and
				\payment\PartnerLib::isPayable($eSale['structure'], \payment\Link::SUMUP)
			) {
				$isExpired = \payment\PartnerLib::expireCheckout($ePayment, \payment\Link::SUMUP);
			} else {
				continue;
			}

			if($isExpired === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	/**
	 * Ferme la page neuve que la vente n'a pas reçue. Son adresse n'a été rendue à personne : un échec se signale, sans
	 * changer la réponse faite au client.
	 */
	private static function closeUnusedCheckout(\selling\Sale $eSale, array $checkout, string $partner): void {

		try {

			\payment\PartnerLib::expireCheckout(new \payment\Payment([
				'structure' => $eSale['structure'],
				'onlineCheckoutId' => $checkout['id']
			]), $partner);

		} catch(\Exception $e) {
			trigger_error('Checkout '.$checkout['id'].' opened for sale #'.$eSale['id'].' of structure #'.$eSale['structure']['id'].' not used but still open: '.$e->getMessage(), E_USER_WARNING);
		}

	}

	/**
	 * Défait, sous le verrou de la vente au panier que tient l'appelant, les tentatives de règlement qu'elle porte avant
	 * qu'une autre s'ouvre. FALSE quand une page Stripe a été payée : l'appelant renvoie le client à sa commande.
	 */
	public static function releasePayments(\selling\Sale $eSaleReference): bool {

		$eSaleReference['cPayment'] = \payment\PaymentTransactionLib::getAll($eSaleReference);

		// Une page Stripe payée dont l'avis n'est pas encore arrivé garde son règlement : supprimé, l'avis ne le
		// trouverait plus et le débit serait ignoré. Le client retrouve sa commande, que l'avis confirmera. Une page
		// SumUp se relit avant d'arriver ici (`payment\PartnerLib::settleWaiting()`), tout autre règlement en
		// ligne a été ouvert chez Stripe (`payment\PaymentOnlineLib::closeCheckout()`).
		$cPaymentStripe = $eSaleReference['cPayment']->find(fn($ePayment) => $ePayment->isStripeCheckoutWaiting());

		foreach($cPaymentStripe as $ePayment) {

			if(\payment\PaymentOnlineLib::expireCheckout($ePayment) === FALSE) {
				return FALSE;
			}

		}

		self::deletePayments($eSaleReference);

		return TRUE;

	}

	// Annule les précédentes tentatives de paiement de la vente, lues dans `cPayment` sous son verrou
	private static function deletePayments(\selling\Sale $eSaleReference): void {

		if($eSaleReference['cPayment']->notEmpty()) {

			SaleLib::changePaymentForShop($eSaleReference);

			\payment\PaymentTransactionLib::deleteAll($eSaleReference);

		}

	}

	/**
	 * La page de carte Stripe d'une vente sans date de la boutique, et son règlement en attente. `$type` dit quel package
	 * fait naître ce que la vente paie à l'avis de paiement (`salePaid`).
	 */
	public static function createCardCheckout(\selling\Sale $eSale, string $successUrl, string $cancelUrl, string $type): string {

		$eSale->expects(['structure', 'customer', 'cItem']);

		$checkout = \payment\PartnerLib::createSaleCheckout(
			$eSale,
			$successUrl,
			$cancelUrl,
			self::getCheckoutExpiresAt(),
			\payment\Link::STRIPE,
			$type
		);

		self::createCheckoutPayment($eSale, $checkout, \payment\Link::STRIPE);

		return $checkout['url'];

	}

	// La page expire avant la vente, prolongée d'une heure à son ouverture ; le prestataire juge l'échéance à son heure
	private static function getCheckoutExpiresAt(): int {

		return \Clock::machine() + 60 * 45;

	}

	/**
	 * Le règlement en attente de la page `$checkout` ouverte chez `$partner`, qui n'en donne l'identifiant qu'à sa
	 * création, et la vente prolongée d'une heure.
	 */
	private static function createCheckoutPayment(\selling\Sale $eSale, array $checkout, string $partner): void {

		$eSale->expects(['structure', 'preparationStatus']);

		\selling\Sale::model()->beginTransaction();

		if($eSale['preparationStatus'] === \selling\Sale::BASKET) {

			$eSale['expiresAt'] = new \Sql('NOW() + INTERVAL 1 HOUR');
			\selling\SaleLib::update($eSale, ['expiresAt']);

		}

		$ePayment = new \payment\Payment([
			'method' => match($partner) {
				\payment\Link::STRIPE => \payment\MethodLib::getByFqn($eSale['structure'], \payment\MethodLib::ONLINE_CARD),
				\payment\Link::SUMUP => \payment\MethodLib::getOrCreateSumup($eSale['structure'])['eMethod']
			},
			'status' => \payment\Payment::NOT_PAID,
			'onlineCheckoutId' => $checkout['id']
		]);

		\payment\PaymentTransactionLib::createForTransaction($eSale, $ePayment);

		$comment = match($partner) {
			\payment\Link::STRIPE => 'Stripe checkout id #'.$checkout['id'],
			\payment\Link::SUMUP => 'SumUp checkout #'.$checkout['id']
		};

		\selling\HistoryLib::createByElement($eSale, 'shop-payment-initiated', $comment, ePayment: $ePayment);

		\selling\Sale::model()->commit();

	}

	public static function createDirectPayment(\payment\Method $eMethod, \selling\Sale $eSale): void {

		$eSale->expects([
			'structure',
			'shopDate',
			'shop' => [
				'structure' => ['name']
			],
			'customer'
		]);

		\selling\Sale::model()->beginTransaction();

			$eSale['preparationStatus'] = \selling\Sale::CONFIRMED;
			\selling\SaleLib::update($eSale, ['preparationStatus']);

			if($eMethod->empty()) {
				\payment\PaymentTransactionLib::deleteAll($eSale);
			} else {

				$cPayment = new \Collection([
					new \payment\Payment([
						'method' => $eMethod,
						'amountIncludingVat' => NULL,
						'status' => \payment\Payment::NOT_PAID
					])
				]);

				\payment\PaymentTransactionLib::replaceCollection($eSale, $cPayment);

			}


			// On re-récupère la liste de modes de règlement à jour (pour le notify)
			$eSale['cPayment'] = \payment\PaymentTransactionLib::getAll($eSale);

			$group = FALSE;
			self::notify($eSale['shopUpdated'] ? 'saleUpdated' : 'saleConfirmed', $eSale, $eSale['cItem'], $group);

		\selling\Sale::model()->commit();

	}

	public static function createWalletPayment(\selling\Sale $eSale): void {

		$eSale->expects([
			'structure',
			'shopDate',
			'shop' => [
				'structure' => ['name']
			],
			'customer'
		]);

		if($eSale['customer']->canSpendWalletFromShop() === FALSE) {
			throw new \NotExpectedAction('Wallet of customer #'.$eSale['customer']['id'].' spent without its account');
		}

		\selling\Sale::model()->beginTransaction();

			// Le solde se juge sur la fiche tenue : lu avant, avec la vente, il laisserait deux commandes simultanées
			// le dépenser chacune en entier
			\selling\Customer::model()->reloadForUpdate($eSale['customer'], ['wallet']);

			if($eSale->acceptWalletPayment() === FALSE) {

				\selling\Sale::model()->commit();

				if($eSale['structure']->conf(\selling\Configuration::class)['walletOnline']) {

					if(\payment\LinkLib::getWalletPartner($eSale['structure']) !== NULL) {
						throw new \TemporaryRedirectAction('/payment/wallet:refill?id='.$eSale['customer']['id'].'&redirect='.urlencode(ShopUi::paymentUrl($eSale['shop'], $eSale['shopDate'], $eSale)));
					}

				}

				throw new \FailAction('shop\Sale::wallet.check', [$eSale['customer']]);

			}

			$eSale['preparationStatus'] = \selling\Sale::CONFIRMED;
			\selling\SaleLib::update($eSale, ['preparationStatus']);

			$eShop = $eSale['shop'];

			$ePayment = new \payment\Payment([
				'method' => \payment\MethodLib::getByFqn($eSale['structure'], 'wallet'),
			]);

			if($eShop->markWalletAsPaid()) {

				$ePayment->merge([
					'amountIncludingVat' => $eSale['priceIncludingVat'],
					'status' => \payment\Payment::PAID,
					'paidAt' => \Clock::date(),
				]);

			} else {

				$ePayment->merge([
					'amountIncludingVat' => NULL,
					'status' => \payment\Payment::NOT_PAID,
				]);

			}

			\payment\PaymentTransactionLib::addCollection($eSale, new \Collection([
				$ePayment
			]));

			// On re-récupère la liste de modes de règlement à jour (pour le notify)
			$eSale['cPayment'] = \payment\PaymentTransactionLib::getAll($eSale);

			$paymentType = 'shop';
			self::notify('salePaid', $paymentType, $eSale, $eSale['cItem']);

		\selling\Sale::model()->commit();

	}

	public static function cancelForShop(Shop $eShop, Date $eDate, \selling\Sale $eSaleReference, \Collection $cSale) {

		$cSale->validate('acceptUpdateByCustomer');

		$eSaleReference['cItem'] = \selling\ItemLib::getBySales($cSale);

		if($eSaleReference->acceptCancelByCustomer() === FALSE) {
			throw new \FailAction('selling\Sale::cancelByCustomer');
		}

		// La vente commune d'une boutique partagée s'annule avec celles des producteurs, et dans le même lot : il se refuse
		// entier sous le verrou de celles qui partent au TPE, et rien ne s'annonce d'une annulation qui n'a pas eu lieu.
		// Les ventes s'y rangent par identifiant, celles de la commande pouvant l'être par structure
		$cSaleUpdate = new \Collection();

		// La vente commune passe en tête : annulée la première, elle n'est pas réalignée sur ses ventes à mesure
		// qu'elles s'annulent (`synchronizeShared()`) et garde le montant que le client avait commandé
		if($eShop->isShared()) {
			$eSaleReference['shop']['structure'] = \structure\StructureLib::getById($eSaleReference['shop']['structure']);
			$cSaleUpdate[$eSaleReference['id']] = $eSaleReference;
		}

		foreach($cSale as $eSale) {
			$cSaleUpdate[$eSale['id']] = $eSale;
		}

		// Un paiement en cours au TPE refuse l'annulation de la vente (`\selling\SaleLib::updatePreparationStatus()`), et ce
		// refus se juge ici, avant la transaction, pour que le client le lise dans ses mots. Il se lève par `fail()` et non
		// par `throw` comme celui du dessus : la vente le relève sous son verrou de la même façon, si un envoi naît entre
		// les deux, et la page lit l'un et l'autre par son FailWatch
		if(\payment\TerminalLib::getSalesSent($cSaleUpdate) !== []) {
			\selling\Sale::fail('cancelByCustomer.readerCheckout');
			return;
		}

		// Les connexions mises en cache hors transaction : `SharedPaymentLib::closeAttempt()` les relit telles quelles,
		// et un refus du prestataire se marque sur une connexion lue avant la transaction
		if($eShop->isShared()) {
			SharedCardLib::readConnections($eSaleReference);
		}

		$cPaymentRead = self::closeCheckoutsWaiting($eSaleReference, 'cancelByCustomer.cardCheckout');

		if($cPaymentRead === NULL) {
			return;
		}

		\selling\Sale::model()->beginTransaction();

			// Le verrou de `updateForShop()`, dans le même ordre : une relance de paiement qui l'attend relit la commande
			// annulée sous le sien (`createPaymentLocked()`), et n'y inscrit pas sa page
			$properties = ['preparationStatus', 'paymentStatus', 'invoice'];

			$cSaleLocked = \selling\Sale::model()
				->select(['id', ...$properties])
				->whereId('IN', [$eSaleReference['id'], ...$cSaleUpdate->getIds()])
				->sort(['id' => SORT_ASC])
				->option('for-update')
				->getCollection(index: 'id');

			// L'état jugé avant la transaction se rejuge sur les lignes tenues : un second envoi de l'annulation, passé
			// derrière le premier, trouve les ventes déjà annulées, et n'annonce ni ne recrédite rien une seconde fois
			foreach([$eSaleReference, ...$cSaleUpdate] as $eSale) {
				$eSale->merge($cSaleLocked[$eSale['id']]->extracts($properties));
			}

			// Comme dans `updateForShop()` : un avis a pu payer la commande pendant la fermeture de ses pages, hors du
			// verrou, et un choix de la carte en ouvrir une autre. Payée, elle tomberait sinon sous le refus de la part
			// due d'AMAP
			if(
				$eShop->isPersonal() and
				(
					$eSaleReference['paymentStatus'] === \selling\Sale::PAID or
					self::hasCheckoutOpenedSince($eSaleReference, $cPaymentRead)
				)
			) {
				\selling\Sale::model()->commit();
				\selling\Sale::fail('cancelByCustomer.cardCheckout');
				return;
			}

			if(
				$eSaleReference->acceptCancelByCustomer() === FALSE or
				$cSale->contains(fn(\selling\Sale $eSale) => $eSale->acceptUpdateByCustomer() === FALSE)
			) {
				\selling\Sale::model()->commit();
				throw new \FailAction('selling\Sale::cancelByCustomer');
			}

			if(
				$eShop->isShared() and
				SharedPaymentLib::closeAttempt($eSaleReference) === FALSE
			) {
				\selling\Sale::model()->commit();
				\selling\Sale::fail('cancelByCustomer.cardCheckout');
				return;
			}

			$cSale->setColumn('shop', $eShop);
			$cSale->setColumn('shopDate', $eDate);

			if(\selling\SaleLib::updatePreparationStatusCollection($cSaleUpdate, \selling\Sale::CANCELED) === FALSE) {
				\selling\Sale::model()->commit();
				return;
			}

			foreach($cSale as $eSale) {
				$group = FALSE;
				self::notify('saleCanceled', $eSale, $group);
			}

			if($eShop->isShared()) {
				$group = TRUE;
				self::notify('saleCanceled', $eSaleReference, $group);
			}

		\selling\Sale::model()->commit();

	}

	public static function paymentFailed(\selling\Sale $eSale, array $event): void {

		$object = $event['data']['object'];
		$paymentType = $object['metadata']['type'] ?? NULL;

		$hasFailed = \payment\PaymentOnlineLib::failByPaymentIntentId($eSale, $object['id']);

		if($hasFailed) {

			\selling\HistoryLib::createByElement($eSale, 'shop-payment-failed', 'Stripe event id #'.$object['id'].' (event type '.$event['type'].')');
			self::notify('saleFailed', $paymentType, $eSale);

		}

	}

	/**
	 * Validation d'un paiement par carte bancaire
	 */
	public static function paymentSucceeded(\selling\Sale $eSale, array $event): void {

		$object = $event['data']['object'];

		$paymentType = $object['metadata']['type'] ?? NULL;
		$amountReceived = (int)$object['amount_received'];
		// Une vente sans article porte un prix NULL (selling\SaleLib::recalculate()).
		$price = $eSale['priceIncludingVat'] ?? 0.0;
		$amountExpected = (int)round($price * 100);

		if($amountReceived !== $amountExpected) {
			trigger_error('Amount received '.($object['amount_received'] / 100).' different from amount expected '.$price.' in sale #'.$eSale['id'].' of customer #'.$eSale['customer']['id'].' (event #'.$object['id'].')', E_USER_WARNING);
			return;
		}

		\selling\Sale::model()->beginTransaction();

		// Stripe peut livrer le même événement deux fois en même temps, et les deux livraisons liraient le règlement
		// encore impayé : le verrou fait attendre la seconde, dont la première lecture voit alors le règlement payé
		$eSaleLocked = \selling\Sale::model()
			->select(['preparationStatus'])
			->whereId($eSale)
			->getForUpdate();

		$hasSucceeded = \payment\PaymentOnlineLib::payByPaymentIntentId($eSale, $object['id'], $price);

		if(
			$hasSucceeded and
			self::isConfirmedByPayment($eSaleLocked, $paymentType) === FALSE
		) {
			self::paymentSucceededKept($eSale, $eSaleLocked, 'Stripe event #'.$object['id'], $paymentType);
		} else if($hasSucceeded) {

			$eSale['preparationStatus'] = \selling\Sale::CONFIRMED;
			\selling\SaleLib::update($eSale, ['preparationStatus']);

			\selling\HistoryLib::createByElement($eSale, 'shop-payment-succeeded', 'Stripe event #'.$object['id']);

			// Récupération des données actualisées
			$cItem = \selling\ItemLib::getBySale($eSale);
			$eSale['cPayment'] = \payment\PaymentTransactionLib::getAll($eSale);

			self::notify('salePaid', $paymentType, $eSale, $cItem);

		}

		\selling\Sale::model()->commit();

	}

	/**
	 * Le paiement d'une page de carte ne confirme que le panier qui l'attend, ou le panier expiré depuis, comme
	 * `paymentSucceededAbandoned()` et `SharedPaymentLib::settle()`. La page reste payable quand le vendeur a changé
	 * la vente entre-temps : il l'a annulée, remise en cours ou livrée. Confirmée, une vente annulée redeviendrait une
	 * commande que le vendeur a refusée, et la souscription d'un abonnement ferait naitre l'abonnement (`salePaid`) ;
	 * une vente livrée reviendrait à confirmée. La vente d'un abonnement au logiciel attend sa carte en brouillon
	 * (`\subscription\SubscriptionLib::createCheckout()`), et le paiement la confirme aussi.
	 */
	private static function isConfirmedByPayment(\selling\Sale $eSaleLocked, ?string $paymentType): bool {

		$statuses = ($paymentType === 'subscription') ?
			[\selling\Sale::BASKET, \selling\Sale::EXPIRED, \selling\Sale::DRAFT] :
			[\selling\Sale::BASKET, \selling\Sale::EXPIRED];

		return in_array($eSaleLocked['preparationStatus'], $statuses, TRUE);

	}

	/**
	 * Le paiement ne change pas l'état de la vente. Confirmée par le vendeur pendant que son client payait, la commande
	 * a lieu : le paiement prévient comme sur un panier (`salePaid`). Le client d'une boutique reçoit l'e-mail de sa
	 * commande payée, et la vente reste confirmée ; la souscription d'un abonnement, confirmée après son expiration, fait
	 * naitre l'abonnement et passe livrée (`\pass\PassLib::subscribeFromSale()`), comme l'abonnement au logiciel
	 * (`\subscription\SubscriptionLib::paymentSucceed()`). Annulée, remise en cours ou livrée, personne n'est prévenu,
	 * aucune commande ne nait, et le vendeur rend l'argent par un avoir s'il le faut.
	 */
	private static function paymentSucceededKept(\selling\Sale $eSale, \selling\Sale $eSaleLocked, string $comment, ?string $paymentType): void {

		\selling\HistoryLib::createByElement($eSale, 'shop-payment-succeeded', $comment.' on '.$eSaleLocked['preparationStatus'].' sale');

		if($eSaleLocked['preparationStatus'] === \selling\Sale::CONFIRMED) {

			// Les observateurs lisent l'état sur l'élément, que l'avis a lu avant le verrou
			$eSale['preparationStatus'] = \selling\Sale::CONFIRMED;

			$cItem = \selling\ItemLib::getBySale($eSale);
			$eSale['cPayment'] = \payment\PaymentTransactionLib::getAll($eSale);

			self::notify('salePaid', $paymentType, $eSale, $cItem);

		}

		self::checkPassCanceled($eSale, $eSaleLocked, $paymentType);

	}

	/**
	 * La souscription d'un abonnement que le vendeur a annulée et que la carte paie quand même se signale avec son client, comme
	 * toute carte payée sans abonnement né (`\pass\PassLib::subscribeFromSale()`).
	 */
	private static function checkPassCanceled(\selling\Sale $eSale, \selling\Sale $eSaleLocked, ?string $paymentType): void {

		if(
			$paymentType === 'pass' and
			$eSaleLocked['preparationStatus'] === \selling\Sale::CANCELED
		) {
			trigger_error('Sale #'.$eSale['id'].' of customer #'.$eSale['customer']['id'].' paid as a pass without a pass to create', E_USER_WARNING);
		}

	}

	/**
	 * Le client a payé la page Stripe d'un règlement que la structure a passé depuis à un autre mode
	 * (`\payment\PaymentOnlineLib::payAbandoned()`). Le montant reçu s'enregistre tel quel : il dit ce que Stripe a
	 * encaissé, et la vente a pu changer depuis. Seule une commande encore au panier se confirme et prévient le client,
	 * une vente que la structure a déjà traitée garde son statut.
	 */
	public static function paymentSucceededAbandoned(\selling\Sale $eSale, array $event, \payment\Payment $ePaymentAbandoned): void {

		$object = $event['data']['object'];

		$paymentType = $object['metadata']['type'] ?? NULL;
		$amount = round((int)$object['amount_received'] / 100, 2);

		\selling\Sale::model()->beginTransaction();

			// Le verrou de `paymentSucceeded()` : une seconde livraison du même avis attend la première, puis ne trouve plus
			// le règlement abandonné porteur de la page
			$eSaleLocked = \selling\Sale::model()
				->select(['preparationStatus'])
				->whereId($eSale)
				->getForUpdate();

			$hasSucceeded = \payment\PaymentOnlineLib::payAbandoned($eSale, $ePaymentAbandoned, $object['id'], $amount);

			if($hasSucceeded) {

				\selling\HistoryLib::createByElement($eSale, 'shop-payment-succeeded', 'Stripe event #'.$object['id'].' on payment #'.$ePaymentAbandoned['id'].' changed to another method');

				if($eSaleLocked['preparationStatus'] === \selling\Sale::BASKET) {

					$eSale['preparationStatus'] = \selling\Sale::CONFIRMED;
					\selling\SaleLib::update($eSale, ['preparationStatus']);

					// L'avis au client dit le paiement que Stripe a reçu, pas le règlement que la structure a gardé à côté
					$cItem = \selling\ItemLib::getBySale($eSale);
					$eSale['cPayment'] = \payment\PaymentTransactionLib::getAll($eSale)->find(fn(\payment\Payment $ePayment) => $ePayment['externalId'] === $object['id']);

					self::notify('salePaid', $paymentType, $eSale, $cItem);

				}

				self::checkPassCanceled($eSale, $eSaleLocked, $paymentType);

			}

		\selling\Sale::model()->commit();

	}

	/**
	 * Validation d'un paiement par une page de paiement SumUp, relue chez SumUp par `sumup\ShopLib::settle()`.
	 * La notification de SumUp et le retour du client arrivent dans un ordre que rien ne garantit : le second ne fait
	 * rien, et un paiement reçu n'est jamais écarté sans un avertissement.
	 */
	public static function sumupPaymentSucceeded(\selling\Sale $eSale, string $checkoutId, string $transactionId): void {

		$price = $eSale['priceIncludingVat'];

		// Lue hors de la transaction, où une lecture simple avant les verrous fixerait ce que liront les suivantes
		$ePayment = \payment\PaymentOnlineLib::getByCheckoutId($eSale, $checkoutId);

		\selling\Sale::model()->beginTransaction();

		try {

			// Une vente facturée depuis l'ouverture de la page se verrouille après sa facture électronique et sa facture, l'ordre
			// d'un lien payé (`\sumup\LinkLib::settle()`) : la vente prise d'abord, les deux s'interbloqueraient
			\payment\PaymentTransactionLib::getPassSale($ePayment->empty() ? $eSale : $ePayment->getElement(), forUpdate: TRUE);

			$eSaleLocked = \selling\Sale::model()
				->select(['preparationStatus'])
				->whereId($eSale)
				->getForUpdate();

			$hasSucceeded = \payment\PaymentOnlineLib::payByCheckoutId($eSale, $checkoutId, $transactionId, $price);

			if($hasSucceeded === FALSE) {

				\selling\Sale::model()->commit();

				if(\payment\PaymentOnlineLib::isPaidByCheckoutId($eSale, $checkoutId) === FALSE) {
					trigger_error('SumUp checkout #'.$checkoutId.' paid on sale #'.$eSale['id'].' without waiting payment, payment not recorded', E_USER_WARNING);
				}

				return;

			}

			if(self::isConfirmedByPayment($eSaleLocked, 'shop') === FALSE) {

				self::paymentSucceededKept($eSale, $eSaleLocked, 'SumUp transaction #'.$transactionId, 'shop');

				\selling\Sale::model()->commit();

				return;

			}

			$eSale['preparationStatus'] = \selling\Sale::CONFIRMED;
			\selling\SaleLib::update($eSale, ['preparationStatus']);

			\selling\HistoryLib::createByElement($eSale, 'shop-payment-succeeded', 'SumUp transaction #'.$transactionId);

			$cItem = \selling\ItemLib::getBySale($eSale);
			$eSale['cPayment'] = \payment\PaymentTransactionLib::getAll($eSale);

			// `notify()` passe ses arguments par référence : le type se pose dans une variable
			$paymentType = 'shop';

			self::notify('salePaid', $paymentType, $eSale, $cItem);

		} catch(\Throwable $e) {

			\selling\Sale::model()->rollBack();

			throw $e;

		}

		\selling\Sale::model()->commit();

	}

	/**
	 * Une tâche qui sort du panier les ventes qu'un client a abandonnées ne retire pas la part due d'une souscription
	 * d'AMAP : son panier reste servi à la distribution. Parmi les ventes passées, celle qui porte une ligne de
	 * souscription (`selling\Item.subscription`) ne garde que cette ligne. Ses achats en plus sont retirés et rendent
	 * leur disponibilité, comme quand le client vide le panier de cette structure (`updateForShop()`), puis elle est
	 * détachée de sa commande collective et revient confirmée. Une visite suivante de la boutique la rattache à une
	 * commande neuve (`getCurrentSalesForDateShared()`).
	 *
	 * Seule une vente que le verrou relit au panier est gardée : une vente expirée a déjà rendu sa disponibilité. Une
	 * vente passée au panier que le verrou ne relit plus au panier a été tranchée par une autre tâche, qui a pu la
	 * garder : elle n'est ni gardée une seconde fois ni rendue à l'appelant, qui l'annulerait. Une vente sans part due
	 * dans ce cas n'est pas rendue non plus : expirée par une autre tâche, elle reste expirée quand le créneau ferme,
	 * sa disponibilité déjà rendue, là où la fermeture l'annulait avant. Une vente dont un
	 * règlement de carte reste ouvert ou payé n'est pas gardée : détachée, sa commande ne lirait plus ce règlement
	 * (`SharedPaymentLib::getParts()`), et le client pourrait régler deux fois.
	 *
	 * @return array{0: \Collection, 1: \Collection} Les ventes que l'appelant sort du panier comme avant, et les ventes
	 * gardées, chacune avec les lignes qui lui ont été retirées (`cItemRemoved`)
	 */
	public static function keepSubscriptionDue(\Collection $cSale): array {

		$cSaleBasket = $cSale->find(fn(\selling\Sale $eSale) => $eSale['preparationStatus'] === \selling\Sale::BASKET);
		$cSaleLeft = $cSale->find(fn(\selling\Sale $eSale) => $eSale['preparationStatus'] !== \selling\Sale::BASKET);
		$cSaleKept = new \Collection();

		if($cSaleBasket->empty()) {
			return [$cSaleLeft, $cSaleKept];
		}

		\selling\Sale::model()->beginTransaction();

			// Les ventes avant les lignes, dans l'ordre de leur identifiant comme `updateForShop()`
			$basketSales = \selling\Sale::model()
				->select(['id', 'preparationStatus'])
				->whereId('IN', $cSaleBasket)
				->sort(['id' => SORT_ASC])
				->option('for-update')
				->getCollection()
				->find(fn(\selling\Sale $eSale) => $eSale['preparationStatus'] === \selling\Sale::BASKET)
				->getIds();

			$paid = \payment\Payment::model()
				->select('sale')
				->whereSale('IN', $basketSales)
				->whereExternalId('LIKE', 'pi\_%')
				->whereOnlineCheckoutId(NULL)
				->whereStatus('IN', [\payment\Payment::NOT_PAID, \payment\Payment::PAID])
				->getColumn('sale')
				->getIds();

			$candidates = array_values(array_diff($basketSales, $paid));

			$cItemSubscription = \selling\ItemLib::getControlledBySales($cSaleBasket->find(fn(\selling\Sale $eSale) => in_array($eSale['id'], $candidates, TRUE)))->find(fn(\selling\Item $eItem) => $eItem['subscription']->notEmpty());

			foreach($cSaleBasket as $eSale) {

				if(in_array($eSale['id'], $basketSales, TRUE) === FALSE) {
					continue;
				}

				$cItemKept = in_array($eSale['id'], $candidates, TRUE) ? self::getSubscriptionItems($cItemSubscription, $eSale) : new \Collection();

				if($cItemKept->empty()) {
					$cSaleLeft[] = $eSale;
					continue;
				}

				$eSale['cItemRemoved'] = \selling\ItemLib::getReplaced($eSale, $cItemKept);

				\selling\ItemLib::deleteCollection($eSale, $eSale['cItemRemoved']);

				// Détachée avant le changement d'état, que `selling\SaleLib::update()` écrit en relisant la commande
				// collective en base
				$eSale['sharedParent'] = new \selling\Sale();
				\selling\SaleLib::update($eSale, ['sharedParent']);

				\selling\SaleLib::updatePreparationStatus($eSale, \selling\Sale::CONFIRMED);

				$cSaleKept[] = $eSale;

			}

		\selling\Sale::model()->commit();

		return [$cSaleLeft, $cSaleKept];

	}

	public static function cancelExpired(): void {

		// Seule la liste se lit sur tout le parc, et chaque vente se relit puis expire sous sa structure
		// (`runInStructurePass()`)
		$cSaleExpired = \selling\Sale::model()
			->select(['id', 'structure'])
			->wherePreparationStatus(\selling\Sale::BASKET)
			->whereExpiresAt('<', new \Sql('NOW()'))
			->getCollection();

		$sharedExpired = [];

		foreach($cSaleExpired as $eSaleExpired) {
			\structure\StructureLib::runInStructurePass($eSaleExpired['structure'], 'shop/cron/clean:expired #'.$eSaleExpired['id'], migrate: FALSE, closure: function() use($eSaleExpired, &$sharedExpired) {
				self::cancelExpiredSale($eSaleExpired, $sharedExpired);
			});
		}

	}

	private static function cancelExpiredSale(\selling\Sale $eSaleExpired, array &$sharedExpired): void {

		$eSale = \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->wherePreparationStatus(\selling\Sale::BASKET)
			->whereExpiresAt('<', new \Sql('NOW()'))
			->whereId($eSaleExpired['id'])
			->get();

		if($eSale->empty()) {
			return;
		}

		// Une commande collective expire en une fois, sous le verrou de sa commande commune et de ses ventes, qui
		// libère d'abord la tentative de carte ouverte (`SharedPaymentLib::expire()`)
		if($eSale->isSharedRegime()) {

			$eSaleShared = $eSale->isShared() ? $eSale : $eSale['sharedParent'];

			if(
				$eSaleShared->notEmpty() and
				in_array($eSaleShared['id'], $sharedExpired, TRUE) === FALSE
			) {
				$sharedExpired[] = $eSaleShared['id'];
				SharedPaymentLib::expire($eSaleShared);
				return;
			}

			if($eSaleShared->notEmpty()) {
				return;
			}

		}

		// L'expiration s'écrit sous le verrou que `keepSubscriptionDue()` prend pour relire le panier : relâché avant, il
		// laisserait un règlement confirmer la vente entre la relecture et l'écriture, et une seconde passe la trouver
		// encore au panier, puis recréditer le stock une seconde fois
		\selling\Sale::model()->beginTransaction();

			// Gardée ici, ou tranchée par une autre tâche
			[$cSaleLeft] = self::keepSubscriptionDue(new \Collection([$eSale]));

			if($cSaleLeft->empty()) {
				\selling\Sale::model()->commit();
				return;
			}

			$cItem = \selling\ItemLib::getBySale($eSale);

			\selling\SaleLib::updatePreparationStatus($eSale, \selling\Sale::EXPIRED);

			\catalog\OfferLib::addAvailable($cItem);

		\selling\Sale::model()->commit();

	}

}
?>
