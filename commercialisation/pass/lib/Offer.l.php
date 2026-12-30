<?php
namespace pass;

class OfferLib extends OfferCrud {

	// Ce que `getSaleLock()` a lu, par structure et par date
	private static array $saleLockByStructure = [];

	/**
	 * Le nombre avant les dates, que l'étape `dates.count` compare, le type avant le rythme, qu'il efface sur un
	 * nombre de livraisons, et la période et le délai après les dates, que `startsDelay.open` lit par `getStarts()`. Le
	 * nombre d'échéances après les livraisons, le prix et le mode de règlement, qui le bornent.
	 */
	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['name', 'description', 'type', 'deliveries', 'frequency', 'weekday', 'dates', 'startsStartAt', 'startsEndAt', 'startsDelay', 'price', 'paymentMode', 'payments', 'shops'];
	}

	/**
	 * « Modifier l'offre », dans l'ordre de la création : les abonnés en cours gardent leur prix, leur contenu et leurs
	 * échéances, figés à la souscription, et les livraisons comme le mode de règlement ne changent que sur une offre
	 * jamais souscrite (`Offer::acceptUpdateDeliveries()`, `Offer::acceptUpdatePaymentMode()`).
	 */
	public static function getPropertiesUpdate(?string $origin = NULL): \Closure {

		return function(Offer $e): array {

			$properties = ['name', 'description'];

			if($e->acceptUpdateDeliveries()) {
				$properties = array_merge($properties, ['type', 'deliveries', 'frequency', 'weekday', 'dates']);
			}

			$properties = array_merge($properties, ['startsStartAt', 'startsEndAt', 'startsDelay', 'price']);

			if($e->acceptUpdatePaymentMode()) {
				$properties[] = 'paymentMode';
			}

			// Après le mode de règlement, que `payments.form` et `shops.wallet` lisent
			return array_merge($properties, ['payments', 'shops']);

		};

	}

	/**
	 * `subscribed` : un abonnement de l'offre existe, résilié ou terminé compris ; `customersActive` : le nombre
	 * d'abonnés en cours, que le panneau et la confirmation d'« Archiver » disent. Un client qui a pris l'abonnement
	 * suivant avant la fin du sien n'est qu'un abonné.
	 */
	public static function fillPasses(Offer $e): void {

		$e['subscribed'] = Pass::model()
			->whereOffer($e)
			->exists();

		$e['customersActive'] = Pass::model()
			->whereOffer($e)
			->whereStatus(Pass::ACTIVE)
			->getValue(new \Sql('COUNT(DISTINCT customer)', 'int'));

	}

	/**
	 * Pourquoi la structure ne peut pas vendre d'abonnement à cette date, ou NULL quand elle le peut : à l'engagement, avec un
	 * cahier actif, la comptabilité ne prend pas encore en charge un abonnement (`readSaleLock()`, décidé le 2026-12-29).
	 *
	 * Seules la création d'une offre et la souscription le lisent (`\structure\Structure::acceptContracts()`) : un abonnement en
	 * cours se sert, se règle, se facture et se résilie sans lui, et `Offer.sales` ne change pas.
	 */
	public static function getSaleLock(\structure\Structure $eStructure, ?string $date = NULL): ?string {

		$date ??= \Clock::date();

		if(array_key_exists($date, self::$saleLockByStructure[$eStructure['id']] ?? []) === FALSE) {
			\structure\ConfigurationLib::addForget(self::class, self::forgetSaleLocks(...));
			self::$saleLockByStructure[$eStructure['id']][$date] = self::readSaleLock($eStructure, $date);
		}

		return self::$saleLockByStructure[$eStructure['id']][$date];

	}

	public static function forgetSaleLocks(): void {
		self::$saleLockByStructure = [];
	}

	/**
	 * L'exercice de la vente ou le suivant est tenu à l'engagement et un cahier est actif, de tout type : une facture dont un
	 * règlement a sa ligne au cahier n'entre plus en entier au journal (`PassSetting::$isAccrualRegisterClosed`). Hors de l'engagement
	 * (`Structure::acceptAccrual()`), une structure tient en trésorerie, quoi que dise son exercice.
	 *
	 * Le lien d'abonnement et le script d'une offre jugent l'offre sans que rien ait ouvert la base de la structure : elle
	 * s'ouvre alors le temps de la lecture. Quand elle ne s'ouvre pas, ce que le journal garde, l'offre ne se propose pas, sans
	 * erreur pour le client ni pour le site qui porte le script.
	 */
	private static function readSaleLock(\structure\Structure $eStructure, string $date): ?string {

		if(
			PassSetting::$isAccrualRegisterClosed === FALSE or
			$eStructure->hasAccounting() === FALSE or
			$eStructure->acceptAccrual() === FALSE
		) {
			return NULL;
		}

		if(\structure\Structure::isConnected($eStructure)) {
			return self::isAccrualWithRegister($date) ? Offer::LOCK_ACCRUAL : NULL;
		}

		$saleLock = Offer::LOCK_UNREAD;

		\structure\StructureLib::runIsolated('pass: structure '.$eStructure['id'], function() use($eStructure, $date, &$saleLock): void {
			$saleLock = \structure\StructureLib::runInStructure($eStructure, TRUE, fn() => self::isAccrualWithRegister($date)) ? Offer::LOCK_ACCRUAL : NULL;
		});

		return $saleLock;

	}

	// Dans la base de la structure
	private static function isAccrualWithRegister(string $date): bool {

		return (
			self::getSaleFinancialYears(\financialYear\FinancialYearLib::getAll(), $date)->contains(fn(\financialYear\FinancialYear $e) => $e->isAccrualAccounting()) and
			\cash\Register::model()
				->whereStatus(\cash\Register::ACTIVE)
				->exists()
		);

	}

	/**
	 * Les exercices qu'une vente de cette date concerne : le sien (`\selling\InvoiceLib::getFinancialYearForVat()`) et le
	 * suivant quand il est créé, où l'abonnement se livre et se règle encore. Avant le premier exercice, le premier à venir.
	 */
	private static function getSaleFinancialYears(\Collection $cFinancialYear, string $date): \Collection {

		$eFinancialYear = \selling\InvoiceLib::getFinancialYearForVat($date, $cFinancialYear);

		$cFinancialYearNext = $cFinancialYear->find(fn(\financialYear\FinancialYear $e) => $e['startDate'] > ($eFinancialYear->empty() ? $date : $eFinancialYear['startDate']));

		$cFinancialYearSale = new \Collection();

		if($eFinancialYear->notEmpty()) {
			$cFinancialYearSale[] = $eFinancialYear;
		}

		// Du plus récent au plus ancien (`FinancialYearLib::getAll()`) : le dernier est le premier à venir
		if($cFinancialYearNext->notEmpty()) {
			$cFinancialYearSale[] = $cFinancialYearNext->last();
		}

		return $cFinancialYearSale;

	}

	public static function getByStructure(\structure\Structure $eStructure): \Collection {

		return Offer::model()
			->select(Offer::getSelection())
			->whereStructure($eStructure)
			->whereStatus(Offer::ACTIVE)
			->sort(['createdAt' => SORT_ASC])
			->getCollection(index: 'id');

	}

	/**
	 * Pose sur l'offre ce que le choix du règlement dit de la recharge par carte de la cagnotte : `walletOnline` quand le
	 * client peut recharger la sienne, sous les conditions de `\selling\Customer::acceptPublicWalletOnline()`, et
	 * `walletPartnerMissing` quand la structure a ouvert la recharge sans prestataire pour l'encaisser.
	 */
	public static function fillWalletOnline(Offer $e): void {

		$e->expects(['structure']);

		$open = $e['structure']->conf(\selling\Configuration::class)['walletOnline'];

		$e['walletOnline'] = ($open and \payment\LinkLib::getWalletPartner($e['structure']) !== NULL);
		$e['walletPartnerMissing'] = ($open and $e['walletOnline'] === FALSE);

	}

	/**
	 * Les boutiques où une offre de la structure peut se vendre en ligne : ses boutiques pour particuliers, hors
	 * boutiques collectives, où le client ne paie qu'une structure. `passPayments` dit par quels modes elle fait régler un
	 * abonnement (`getShopPayments()`), et `passRefused` pourquoi elle n'en a aucun : une carte sans prestataire, une
	 * carte encaissée par SumUp, que l'abonnement ne sait pas payer, la cagnotte seule, ou aucun mode coché.
	 */
	public static function getShops(\structure\Structure $eStructure): \Collection {

		$cShop = \shop\Shop::model()
			->select(['id', 'name', 'fqn', 'hasPayment', 'paymentCard', 'paymentTransfer', 'paymentOffline', 'paymentWallet'])
			->whereStructure($eStructure)
			->whereType(\shop\Shop::PRIVATE)
			->whereShared(FALSE)
			->whereStatus('!=', \shop\Shop::DELETED)
			->sort(['name' => SORT_ASC])
			->getCollection(index: 'id');

		$cardPartner = $cShop->empty() ? NULL : \payment\ConfigurationLib::getCardPartner($eStructure);

		foreach($cShop as $eShop) {

			$eShop['passPayments'] = self::getShopPayments($eShop, $cardPartner);

			if($eShop['passPayments'] !== []) {
				$eShop['passRefused'] = NULL;
			} else if($eShop['paymentCard']) {
				$eShop['passRefused'] = ($cardPartner === NULL) ? Offer::REFUSED_CARD : Offer::REFUSED_PARTNER;
			} else if($eShop['paymentWallet']) {
				$eShop['passRefused'] = Offer::REFUSED_WALLET;
			} else {
				$eShop['passRefused'] = Offer::REFUSED_METHOD;
			}

		}

		return $cShop;

	}

	/**
	 * Les modes par lesquels la boutique fait régler un abonnement, avant qu'un client ou un point les change
	 * (`PassLib::getShopPayments()`) : la carte de Stripe seule, et jamais la cagnotte. Une boutique qui ne demande pas le
	 * règlement à la commande laisse le client régler le producteur.
	 */
	private static function getShopPayments(\shop\Shop $eShop, ?string $cardPartner): array {

		$eShop->expects(['hasPayment', 'paymentCard', 'paymentTransfer', 'paymentOffline']);

		if($eShop['hasPayment'] === FALSE) {
			return [Offer::DIRECT];
		}

		$payments = [];

		if($eShop['paymentOffline']) {
			$payments[] = Offer::DIRECT;
		}

		if($eShop['paymentTransfer']) {
			$payments[] = \payment\MethodLib::TRANSFER;
		}

		if($eShop['paymentCard'] and $cardPartner === \payment\Configuration::STRIPE) {
			$payments[] = \payment\MethodLib::ONLINE_CARD;
		}

		return $payments;

	}

	/**
	 * Les offres qu'une boutique vend en ligne, avec leur contenu, celles que le client peut souscrire aujourd'hui. La
	 * boutique est celle de la page, jamais une valeur postée : la liste des boutiques est relue à l'écriture.
	 */
	public static function getByShop(\shop\Shop $eShop): \Collection {

		$eShop->expects(['id', 'structure']);

		// L'unité s'ajoute au produit que la sélection de la ligne porte déjà : `+` garderait le produit sans elle
		$selectionOfferProduct = OfferProduct::getSelection();
		$selectionOfferProduct['product']['unit'] = \product\Unit::getSelection();

		// La structure des offres est celle de la boutique (`whereStructure()`) : elles reçoivent la sienne
		$selectionOffer = Offer::getSelection();
		unset($selectionOffer['structure']);

		$cOffer = Offer::model()
			->select($selectionOffer + [
				'cOfferProduct' => OfferProduct::model()
					->select($selectionOfferProduct)
					->delegateCollection('offer', 'id')
			])
			->whereStructure($eShop['structure'])
			->whereStatus(Offer::ACTIVE)
			->whereSales(Offer::OPEN)
			->wherePaymentMode(Offer::SUBSCRIPTION)
			->where(fn() => 'JSON_CONTAINS(shops, \''.(int)$eShop['id'].'\')')
			->sort(['createdAt' => SORT_ASC])
			->getCollection(index: 'id');

		foreach($cOffer as $eOffer) {
			$eOffer['structure'] = $eShop['structure'];
		}

		return $cOffer->find(fn(Offer $eOffer) => $eOffer->acceptSubscribe());

	}

	/**
	 * Les offres que la boutique vend en ligne, chacune avec ce que la souscription propose (`fillPublic()`), sans celles
	 * qui n'ont plus de livraison à proposer. Rien quand la boutique n'a aucun mode pour les faire régler : la liste de
	 * l'offre l'en écarte à l'écriture, et la boutique a pu perdre les siens depuis. `publicPayments` dit ceux qu'elle a.
	 */
	public static function getPublicByShop(\shop\Shop $eShop): \Collection {

		$eShop->expects(['id', 'structure']);

		if(PassSetting::isProducerActive($eShop['structure']) === FALSE) {
			return new \Collection();
		}

		$cOffer = self::getByShop($eShop);

		// La page de chaque boutique passe ici, presque toujours sans offre : ce qui suit ne se lit pas pour elle
		if($cOffer->empty()) {
			return $cOffer;
		}

		// Les boutiques pour particuliers, non partagées : une autre n'en fait pas partie
		$cShop = self::getShops($eShop['structure']);

		if(
			$cShop->offsetExists($eShop['id']) === FALSE or
			$cShop[$eShop['id']]['passRefused'] !== NULL
		) {
			return new \Collection();
		}

		foreach($cOffer as $eOffer) {
			self::fillPublic($eOffer);
			$eOffer['publicPayments'] = $cShop[$eShop['id']]['passPayments'];
		}

		return $cOffer->find(fn(Offer $eOffer) => $eOffer['publicDeliveries'] > 0);

	}

	/**
	 * Ce que la souscription en ligne propose de l'offre : les `PassSetting::STARTS_NEXT` prochaines de ses premières
	 * livraisons possibles (`getPublicStarts()`), chacune étant une tuile de la page, avec le nombre de livraisons qui en
	 * suivent, la dernière, le prix au prorata (`getProratedPrice()`) et le nombre d'échéances (`PaymentLib::getNumber()`),
	 * puis ce que donne la première (`publicStart`). Un carnet n'a pas de date : ses livraisons et son prix sont ceux de
	 * l'offre. `$after` est la dernière livraison d'un client que l'offre a déjà abonné (`PassLib::fillPublicByCustomer()`).
	 */
	public static function fillPublic(Offer $e, ?string $after = NULL): void {

		$e['publicStarts'] = [];
		$e['publicStart'] = NULL;

		if($e->isCount()) {

			$e['publicDeliveries'] = $e['deliveries'];
			$e['publicPrice'] = $e['price'];
			$e['publicNumber'] = PaymentLib::getNumber($e, $e['deliveries'], $e['price']);
			$e['publicDates'] = [];

			return;

		}

		foreach(array_slice(self::getPublicStarts($e, $after), 0, PassSetting::STARTS_NEXT) as $start) {

			$dates = self::getDates($e, $start);
			$price = self::getProratedPrice($e, count($dates));

			$e['publicStarts'][$start] = [
				'dates' => $dates,
				'price' => $price,
				'number' => PaymentLib::getNumber($e, count($dates), $price),
			];

		}

		self::fillPublicStart($e, NULL);

	}

	/**
	 * La première livraison que la page de souscription coche, avec ses livraisons et son prix : `$start`, celle du
	 * panier que le client revient modifier (`PassLib::createBasket()` la garde dans `deliveredAt`) ou celle que porte
	 * l'adresse d'un lien, tant que l'offre la propose encore, et la première proposée sinon. Un carnet n'a pas de date :
	 * il garde ce que `fillPublic()` a posé.
	 */
	public static function fillPublicStart(Offer $e, ?string $start): void {

		$e->expects(['type', 'price', 'publicStarts']);

		if($e->isCount()) {
			return;
		}

		if(
			$start === NULL or
			array_key_exists($start, $e['publicStarts']) === FALSE
		) {
			$start = array_key_first($e['publicStarts']);
		}

		$e['publicStart'] = $start;
		$e['publicDates'] = ($start === NULL) ? [] : $e['publicStarts'][$start]['dates'];
		$e['publicDeliveries'] = count($e['publicDates']);
		$e['publicPrice'] = ($start === NULL) ? $e['price'] : $e['publicStarts'][$start]['price'];
		$e['publicNumber'] = ($start === NULL) ? 1 : $e['publicStarts'][$start]['number'];

	}

	/**
	 * L'offre qu'ouvre un lien d'abonnement, avec son contenu et ce que la souscription en propose (`fillPublic()`), ou une
	 * offre vide. Un lien se règle avec le producteur, sans prestataire.
	 */
	public static function getByKey(string $key): Offer {

		$eOffer = self::getUnjudgedByKey($key);

		if($eOffer->empty() or $eOffer->acceptLink() === FALSE) {
			return new Offer();
		}

		$eOffer['cOfferProduct'] = OfferProductLib::getByOffer($eOffer);

		self::fillPublic($eOffer);
		$eOffer['publicPayments'] = [Offer::DIRECT];

		return $eOffer;

	}

	/**
	 * L'offre qui porte ce jeton, que son lien s'ouvre encore au client ou non : la confirmation d'un abonnement souscrit
	 * survit aux ventes. Un jeton qui n'a pas la forme de `Offer::getNewKey()` ne va pas jusqu'à la base.
	 */
	public static function getUnjudgedByKey(string $key): Offer {

		if(strlen($key) !== 30 or ctype_xdigit($key) === FALSE) {
			return new Offer();
		}

		return Offer::model()
			->select([...Offer::getSelection(), 'key'])
			->whereKey($key)
			->get();

	}

	/**
	 * Parmi les offres `$ids` de la structure, celles dont le lien s'ouvre, avec ce que `getByKey()` lit de chacune pour le
	 * bloc d'un site internet. Leur nombre ne change pas celui des lectures.
	 */
	public static function getLinkedByIds(\structure\Structure $eStructure, array $ids): \Collection {

		if($ids === []) {
			return new \Collection();
		}

		$cOffer = Offer::model()
			->select([...Offer::getSelection(), 'key'])
			->whereId('IN', $ids)
			->whereStructure($eStructure)
			->getCollection(index: 'id')
			->find(fn(Offer $eOffer) => $eOffer->acceptLink());

		OfferProductLib::fillByOffers($cOffer);

		foreach($cOffer as $eOffer) {
			self::fillPublic($eOffer);
		}

		return $cOffer;

	}

	// Le jeton que la sélection des offres ne lit pas (`Offer::getSelection()`), pour le panneau du producteur
	public static function fillKey(Offer $e): void {

		$e['key'] = Offer::model()
			->whereId($e)
			->getValue('key');

	}

	// L'offre a un lien, et il s'ouvre au client. L'offre et sa structure se relisent : un geste vient de changer l'offre
	public static function isShared(Offer $e): bool {

		$eOffer = self::getById($e['id']);
		self::fillKey($eOffer);

		return $eOffer->acceptLink();

	}

	/**
	 * Le lien se crée sous le verrou de l'offre : de deux créations croisées, la seconde reprend le jeton que la première a
	 * peut-être déjà donné au lieu de le remplacer, et une offre archivée, passée à la cagnotte ou aux ventes fermées
	 * entretemps n'en reçoit pas.
	 *
	 * @return bool TRUE si le lien vient d'être créé
	 */
	public static function createKey(Offer $e): bool {

		Offer::model()->beginTransaction();

			Offer::model()->reloadForUpdate($e, ['status', 'sales', 'paymentMode', 'closedDates', 'key']);

			$create = ($e['key'] === NULL and $e->assertShare());

			if($create) {
				$e['key'] = Offer::getNewKey();
				parent::update($e, ['key']);
			}

		Offer::model()->commit();

		return $create;

	}

	public static function deleteKey(Offer $e): void {

		$e['key'] = NULL;

		parent::update($e, ['key']);

	}

	/**
	 * Une boutique supprimée sort de la liste des offres qui la nomment (`\shop\ShopLib::delete()`). Les identifiants
	 * vivent dans du json qu'aucune clé étrangère ne protège : sans cette reprise, une boutique qui reprendrait un jour
	 * le même identifiant hériterait des offres. Seules les boutiques de la structure de l'offre y entrent
	 * (`getShops()`), d'où la borne.
	 */
	public static function dissociateShop(\shop\Shop $eShop): void {

		$eShop->expects(['id', 'structure']);

		// Une écriture de masse garde un tableau de valeurs : `update()` sur un élément porteur d'un id ajouterait
		// `AND id = <id>` et ne toucherait qu'une ligne.
		Offer::model()
			->whereStructure($eShop['structure'])
			->where('JSON_CONTAINS('.Offer::model()->field('shops').', \''.(int)$eShop['id'].'\')')
			->update([
				'shops' => new \Sql(Offer::model()->pdo()->api->jsonRemove('shops', $eShop['id']))
			]);

	}

	// Les offres archivées, que la console range sous les actives quand des abonnés y sont en cours, dans un pli sinon.
	public static function getArchivedByStructure(\structure\Structure $eStructure): \Collection {

		return Offer::model()
			->select(Offer::getSelection())
			->whereStructure($eStructure)
			->whereStatus(Offer::ARCHIVED)
			->sort(['createdAt' => SORT_ASC])
			->getCollection(index: 'id');

	}

	// L'offre avec son contenu, que la souscription fige.
	public static function getWithProducts(int $id): Offer {

		return Offer::model()
			->select(Offer::getSelection() + [
				'cOfferProduct' => OfferProduct::model()
					->select(OfferProduct::getSelection())
					->delegateCollection('offer', 'id')
			])
			->whereId($id)
			->get();

	}

	/**
	 * Les produits qu'une offre peut contenir : ceux que la structure vend aux particuliers à un prix, hors frais de
	 * livraison, cotisation et autre abonnement, dans l'ordre du catalogue.
	 */
	public static function getProducts(\structure\Structure $eStructure): \Collection {

		return self::filterProducts(\product\Product::model(), $eStructure)
			->select(\product\Product::getSelectionWithoutPlant())
			->sort(['name' => SORT_ASC])
			->getCollection(index: 'id');

	}

	public static function countProducts(\structure\Structure $eStructure): int {

		return self::filterProducts(\product\Product::model(), $eStructure)->count();

	}

	// Les produits qui peuvent entrer dans une offre, par leur identifiant : la recherche du contenu s'y borne, jusque
	// dans sa lecture des variantes, que des conditions posées sur le modèle n'atteindraient pas
	public static function getProductIds(\structure\Structure $eStructure): array {

		return self::filterProducts(\product\Product::model(), $eStructure)
			->select('id')
			->getColumn('id');

	}

	// Un produit que la recherche du contenu ajoute, s'il peut entrer dans une offre
	public static function getProduct(\structure\Structure $eStructure, int $id): \product\Product {

		return self::filterProducts(\product\Product::model(), $eStructure)
			->select(\product\Product::getSelectionWithoutPlant())
			->whereId($id)
			->get();

	}

	// La structure a au moins une offre, en cours ou archivée. Une offre ne se supprime pas : sans elle, aucun abonnement non plus
	public static function hasAny(\structure\Structure $eStructure): bool {

		return Offer::model()
			->whereStructure($eStructure)
			->exists();

	}

	/**
	 * L'offre de Ouvretaferme à prendre pour ouvrir les abonnements, vide quand la structure la tient déjà : il ne lui reste
	 * qu'à les activer.
	 */
	public static function getFeatureOffer(\structure\Structure $eStructure): array {

		if($eStructure->acceptFeature(\structure\Structure::FEATURE_CONTRACTS)) {
			return [];
		}

		return \structure\StructureLib::getFeatureOffer($eStructure, \structure\Structure::FEATURE_CONTRACTS);

	}

	// Le produit d'une offre, celui du contenu d'une offre et celui figé dans un abonnement
	public static function isProductUsed(\product\Product $eProduct): bool {

		return (
			Offer::model()
				->whereProduct($eProduct)
				->exists() or
			OfferProduct::model()
				->whereProduct($eProduct)
				->exists() or
			PassProduct::model()
				->whereProduct($eProduct)
				->exists()
		);

	}

	// Un bien que la structure vend aux particuliers à un prix : ni service, ni frais de livraison, ni abonnement. La même
	// règle que `Offer::acceptProduct()`, sur un produit déjà lu.
	public static function filterProducts(\product\ProductModel $mProduct, \structure\Structure $eStructure): \product\ProductModel {

		return $mProduct
			->whereStructure($eStructure)
			->whereStatus(\product\Product::ACTIVE)
			->whereVariants(0)
			->whereProfile('NOT IN', Offer::PROFILES_EXCLUDED)
			->wherePrivate(TRUE)
			->wherePrivatePrice('!=', NULL);

	}

	/**
	 * Le contenu coché, chaque produit avec sa quantité par livraison : `$products` est la liste des produits cochés,
	 * `$numbers` la quantité de chacun, par identifiant. Un produit qui n'est pas de la structure ou ne se vend pas est
	 * refusé par l'étape `owned`, sauf s'il est déjà dans le contenu de l'offre.
	 */
	public static function buildProducts(Offer $e, array $products, array $numbers): \Collection {

		$e->expects(['structure']);

		$cOfferProduct = new \Collection();

		foreach(array_unique(array_map(intval(...), $products)) as $productId) {

			// L'offre vide à la création : l'étape `owned` ne relit le contenu que d'une offre en base
			$eOfferProduct = new OfferProduct([
				'structure' => $e['structure'],
				'offer' => $e->exists() ? $e : new Offer(),
			]);

			$eOfferProduct->buildIndex(['product', 'number'], [
				'product' => [$productId => $productId],
				'number' => [$productId => $numbers[$productId] ?? NULL],
			], $productId);

			// Le produit relu par l'étape `owned`, avec son prix et son taux
			if(($eOfferProduct['product'] ?? new \product\Product())->notEmpty()) {
				$eOfferProduct['product'] = \product\ProductLib::getById($productId, \product\Product::getSelection());
			}

			$cOfferProduct[$productId] = $eOfferProduct;

		}

		if($cOfferProduct->empty()) {
			Offer::fail('products.check');
		}

		return $cOfferProduct;

	}

	/**
	 * Le produit `PASS` de l'offre, `SPECIAL` comme la cotisation d'une AMAP : il ne se modifie pas depuis le
	 * catalogue et ne se vend que par la souscription. Son taux est celui du premier produit du contenu ; chaque ligne
	 * de la souscription porte le taux de ses produits (`PassLib::buildSale()`).
	 */
	public static function create(Offer $e): void {

		$e->expects(['structure', 'name', 'cOfferProduct']);

		$eProductFirst = $e['cOfferProduct']->first()['product'];

		Offer::model()->beginTransaction();

			$eProduct = new \product\Product([
				'name' => $e['name'],
				'structure' => $e['structure'],
				'profile' => \product\Product::PASS,
				'unit' => NULL,
				'private' => TRUE,
				'pro' => FALSE,
				'vat' => $eProductFirst['vat'],
				'organic' => \product\Product::NO,
				'qualities' => new \Set(),
				'status' => \product\Product::SPECIAL,
				'discountable' => FALSE,
				'duplicateOf' => new \product\Product()
			]);

			\product\ProductLib::create($eProduct);

			$e['product'] = $eProduct;

			parent::create($e);

			foreach($e['cOfferProduct'] as $eOfferProduct) {
				$eOfferProduct['offer'] = $e;
				OfferProductLib::create($eOfferProduct);
			}

		Offer::model()->commit();

	}

	/**
	 * Renommer l'offre renomme son produit d'abonnement, que la souscription et l'avoir lisent : une vente, une facture
	 * ou un avoir déjà émis gardent le nom copié sur leurs lignes. `cOfferProduct` dans `$properties` remplace le
	 * contenu, que les abonnés en cours ont figé dans le leur (`PassProduct`).
	 */
	public static function update(Offer $e, array $properties): void {

		$content = array_delete($properties, 'cOfferProduct');

		Offer::model()->beginTransaction();

			// Le verrou que prend la souscription (`PassLib::subscribe()`) : un abonnement souscrit pendant la saisie
			// se relit après lui, et les livraisons comme le mode de règlement d'une offre souscrite ne changent plus
			$eOfferLocked = Offer::model()
				->select(['id', 'closedDates'])
				->whereId($e['id'])
				->getForUpdate();

			if(array_intersect($properties, ['type', 'deliveries', 'frequency', 'weekday', 'dates', 'paymentMode']) !== []) {

				self::fillPasses($e);

				if($e['subscribed']) {
					Offer::model()->commit();
					Offer::fail('subscribed');
					return;
				}

			}

			// Une offre jamais souscrite dont les livraisons changent ne garde que les dates fermées qui restent des dates
			// de livraison : la console nommerait les autres sous l'offre. Celles que lit le verrou, une date ayant pu se
			// fermer pendant la saisie (`DeliveryLib::closeDate()`)
			if(in_array('type', $properties, TRUE)) {

				$closedDates = $eOfferLocked->getClosedDates();

				if($e->isCount()) {
					$closedDates = [];
				} else if($e->isList()) {
					$closedDates = array_values(array_intersect($closedDates, $e['dates']));
				} else {
					$closedDates = array_values(array_filter($closedDates, fn(string $date) => ((int)date('N', strtotime($date)) === $e['weekday'])));
				}

				$e['closedDates'] = ($closedDates === []) ? NULL : $closedDates;
				$properties[] = 'closedDates';

			}

			// Une offre réglée par la cagnotte perd son lien : rendue aux échéances, elle redeviendrait partageable, et l'ancien
			// lien s'ouvrirait sans que personne l'ait voulu
			if(in_array('paymentMode', $properties, TRUE) and $e->isWallet()) {
				$e['key'] = NULL;
				$properties[] = 'key';
			}

			parent::update($e, $properties);

			if(in_array('name', $properties, TRUE)) {

				$e->expects(['product']);

				$eProduct = \product\ProductLib::getById($e['product']['id'], ['id', 'name', 'variantOf', 'variants']);
				$eProduct['name'] = $e['name'];

				\product\ProductLib::update($eProduct, ['name']);

			}

			if($content) {

				$e->expects(['cOfferProduct']);

				$cOfferProductOld = OfferProduct::model()
					->select(['id'])
					->whereOffer($e)
					->getCollection();

				foreach($cOfferProductOld as $eOfferProductOld) {
					OfferProductLib::delete($eOfferProductOld);
				}

				foreach($e['cOfferProduct'] as $eOfferProduct) {
					$eOfferProduct['offer'] = $e;
					OfferProductLib::create($eOfferProduct);
				}

			}

		Offer::model()->commit();

	}

	/**
	 * Les dates d'un rythme à partir de `$from`, `$number` au plus et aucune après `$end`, l'une des deux bornes au moins :
	 * le premier jour de la semaine de l'offre, puis le rythme de la boutique (`\shop\DateLib::isOnRhythm()`), dont les
	 * fréquences sont celles de l'offre.
	 */
	public static function getRhythmDates(Offer $e, string $from, ?int $number, ?string $end = NULL): array {

		$e->expects(['frequency', 'weekday']);

		$dayFirst = new \DateTimeImmutable($from);

		while((int)$dayFirst->format('N') !== $e['weekday']) {
			$dayFirst = $dayFirst->modify('+1 day');
		}

		$dates = [];

		for(
			$day = $dayFirst;
			($number === NULL or count($dates) < $number) and
			($end === NULL or $day->format('Y-m-d') <= $end);
			$day = $day->modify('+7 days')
		) {

			if(\shop\DateLib::isOnRhythm($dayFirst, $day, $e['frequency'])) {
				$dates[] = $day->format('Y-m-d');
			}

		}

		return $dates;

	}

	/**
	 * Les dates d'un abonné qui commence à `$startAt` : le nombre de l'offre sur son rythme, les dates fermées sautées,
	 * ou les dates restantes de sa liste. Un nombre de livraisons n'en a aucune.
	 */
	public static function getDates(Offer $e, string $startAt): array {

		$e->expects(['type', 'frequency', 'deliveries', 'dates', 'closedDates']);

		$closedDates = $e->getClosedDates();

		if($e->isCount()) {
			return [];
		} else if($e->isList()) {

			$dates = array_values(array_filter($e['dates'], fn(string $date) => $date >= $startAt));
			$datesOpen = array_values(array_diff($dates, $closedDates));

			// Une date fermée d'une liste passe à la première date ouverte qui la suit, que la fermeture garde toujours
			// (`getClosable()`) : l'abonné reçoit autant de livraisons, deux le même jour s'il le faut.
			return array_map(
				fn(string $date) => in_array($date, $closedDates, TRUE) ?
					current(array_filter($datesOpen, fn(string $dateOpen) => $dateOpen > $date)) :
					$date,
				$dates
			);

		} else {
			return array_slice(self::filterOpen($e, self::getRhythmDates($e, $startAt, $e['deliveries'] + count($closedDates))), 0, $e['deliveries']);
		}

	}

	// Les dates qui ne sont pas fermées, dans leur ordre
	public static function filterOpen(Offer $e, array $dates): array {
		return array_values(array_diff($dates, $e->getClosedDates()));
	}

	// La première date où une livraison de la date fermée `$dateClosed` peut passer : le lendemain, jamais avant aujourd'hui, pour qu'une vente ne prenne pas une date passée
	public static function getTargetFrom(string $dateClosed): string {
		return max(\Clock::date(), date('Y-m-d', strtotime($dateClosed.' + 1 day')));
	}

	/**
	 * Sur une liste, la date où passent les livraisons de la date fermée `$dateClosed` : la première date de la liste
	 * à partir de `getTargetFrom()` qui n'est pas fermée, même si l'abonné y a déjà une livraison. NULL quand aucune
	 * ne suit, et la date ne peut alors pas être fermée (`getClosable()`).
	 */
	public static function getListTarget(Offer $e, string $dateClosed): ?string {

		$e->expects(['dates', 'closedDates']);

		$from = self::getTargetFrom($dateClosed);

		return self::filterOpen($e, array_filter($e['dates'], fn(string $date) => $date >= $from))[0] ?? NULL;

	}

	/**
	 * Les dates qu'on peut fermer, chacune avec le nombre de clients qui ont une livraison à faire ce jour-là : celles
	 * d'une livraison à faire, passées comprises, puis le jour de l'offre chaque semaine pendant six mois, ou les dates
	 * à venir de sa liste. Un rythme de plusieurs semaines se compte depuis la première livraison de chaque abonné,
	 * d'où chaque semaine. Une date fermée ne l'est pas deux fois, et une date d'une liste reste ouverte quand aucune
	 * date ouverte et à venir de la liste ne la suit, où ses livraisons passeraient (`getListTarget()`).
	 *
	 * @return array<string, int>
	 */
	public static function getClosable(Offer $e): array {

		$e->expects(['type', 'frequency', 'weekday', 'dates', 'closedDates']);

		if($e->isCount()) {
			return [];
		}

		$cDelivery = Delivery::model()
			->select([
				'date',
				// Un client qui se réabonne avant sa dernière livraison a deux abonnements à livrer le même jour : il compte une fois
				'customers' => new \Sql('COUNT(DISTINCT m2.customer)', 'int'),
			])
			->join(Pass::model(), 'm1.pass = m2.id')
			->where('m1.structure', $e['structure'])
			->where('m2.offer', $e)
			// Comme la fermeture, qui ne reporte pas la livraison d'un abonnement résilié (`Delivery::acceptMove()`)
			->where('m2.canceledAt IS NULL')
			->where('m1.status', Delivery::PLANNED)
			->where('m1.date IS NOT NULL')
			->group(new \Sql('m1.date'))
			->getCollection();

		$dates = [];

		foreach($cDelivery as $eDelivery) {
			$dates[$eDelivery['date']] = $eDelivery['customers'];
		}

		if($e->isList()) {
			$calendar = array_filter($e['dates'], fn(string $date) => $date >= \Clock::date());
		} else {
			// Le jour de l'offre chaque semaine, quel que soit son rythme
			$calendar = self::getRhythmDates(new Offer(['frequency' => Offer::W1, 'weekday' => $e['weekday']]), \Clock::date(), 26);
		}

		foreach($calendar as $date) {
			$dates[$date] ??= 0;
		}

		foreach($e->getClosedDates() as $date) {
			unset($dates[$date]);
		}

		if($e->isList()) {
			$dates = array_filter($dates, fn(string $date) => self::getListTarget($e, $date) !== NULL, ARRAY_FILTER_USE_KEY);
		}

		ksort($dates);

		return $dates;

	}

	/**
	 * Les premières livraisons qu'un abonné neuf peut choisir, à partir d'aujourd'hui. Sur un rythme, le délai les
	 * repousse et la période les borne : la première au plus tôt aujourd'hui plus le délai et au plus tôt le début,
	 * aucune après la fin. Une date fermée n'est jamais proposée. Le renouvellement d'un abonnement passe `$after`, sa
	 * dernière livraison : le carnet neuf commence après elle.
	 *
	 * Une offre qui a une date de fin les propose toutes, dans les `PassSetting::STARTS_MONTHS` mois qui suivent ce
	 * premier jour possible : la période que sa fiche annonce est celle où l'on choisit. Sans date de fin, comme sur une
	 * liste de dates, les `PassSetting::STARTS_NEXT` prochaines.
	 */
	public static function getStarts(Offer $e, ?string $after = NULL): array {

		$e->expects(['type', 'frequency', 'dates', 'closedDates', 'startsStartAt', 'startsEndAt', 'startsDelay']);

		if($e->isCount()) {
			return [];
		} else if($e->isList()) {
			return array_slice(self::filterOpen($e, array_filter($e['dates'], fn(string $date) => (
				$date >= \Clock::date() and
				($after === NULL or $date > $after)
			))), 0, PassSetting::STARTS_NEXT);
		} else {

			$from = date('Y-m-d', strtotime(\Clock::date().' + '.($e['startsDelay'] ?? 0).' days'));

			if($e['startsStartAt'] !== NULL and $e['startsStartAt'] > $from) {
				$from = $e['startsStartAt'];
			}

			if($after !== NULL and $after >= $from) {
				$from = date('Y-m-d', strtotime($after.' + 1 day'));
			}

			if($e['startsEndAt'] === NULL) {
				return array_slice(self::filterOpen($e, self::getRhythmDates($e, $from, PassSetting::STARTS_NEXT + count($e->getClosedDates()))), 0, PassSetting::STARTS_NEXT);
			}

			$end = min($e['startsEndAt'], date('Y-m-d', strtotime($from.' + '.PassSetting::STARTS_MONTHS.' months')));

			return self::filterOpen($e, self::getRhythmDates($e, $from, NULL, $end));

		}

	}

	/**
	 * Les premières livraisons qu'un client peut choisir sur une boutique : au plus tôt le lendemain, la livraison du jour
	 * se préparant déjà (décidé le 2026-12-24). La page de l'offre, l'envoi, l'ouverture de la page de carte et la
	 * confirmation lisent toutes cette liste. Le producteur garde le jour même dans son panneau (`getStarts()`).
	 *
	 * Un client déjà abonné à l'offre commence après `$after`, sa dernière livraison (`PassLib::getLastDateByCustomer()`),
	 * comme au renouvellement (décidé le 2026-12-28).
	 */
	public static function getPublicStarts(Offer $e, ?string $after = NULL): array {
		return self::getStarts($e, max(\Clock::date(), $after));
	}

	/**
	 * Le prix d'un abonné qui reçoit `$deliveries` des livraisons de l'offre : celui de l'offre, au prorata sur une
	 * liste de dates qu'il prend en cours, à l'euro comme la maquette le propose.
	 */
	public static function getProratedPrice(Offer $e, int $deliveries): float {

		$e->expects(['type', 'frequency', 'deliveries', 'price']);

		if($e->isList() === FALSE or $deliveries === $e['deliveries']) {
			return $e['price'];
		}

		return (float)round($e['price'] * $deliveries / $e['deliveries']);

	}

}
?>
