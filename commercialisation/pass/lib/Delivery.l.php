<?php
namespace pass;

/**
 * Le seul chemin qui fait entrer une vente d'abonnement dans Livré ou l'en fait sortir : la vente refuse ces deux
 * passages par ses propres routes (`Sale::acceptStatusDelivered()`, `acceptStatusConfirmed()`), et chaque geste
 * prend le verrou de l'abonnement, puis celui de la vente. Un geste qui lit les dates fermées d'une offre prend le
 * sien avant les deux (`move()`, `closeDate()`, `reopenDate()`, et `PassLib::subscribe()`). Un seul ordre de verrous,
 * offre, abonnement, vente, donc pas d'interblocage.
 */
class DeliveryLib extends DeliveryCrud {

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['date'];
	}

	// Une livraison d'une date passée est en retard
	public static function isLate(string $date): bool {
		return ($date < \Clock::date());
	}

	// Une livraison du jour ou d'une date passée est à faire : on peut la marquer livrée
	public static function isDue(string $date): bool {
		return ($date <= \Clock::date());
	}

	/**
	 * Le nombre de livraisons faites au plus tard à une date, pour chacun des abonnements de la structure : la seule
	 * définition de « livrée » que lit la comptabilité, la date de la livraison étant celle où son produit est acquis
	 * (CGI, art. 38, 2 bis). Une livraison annulée ou encore prévue ne compte pas.
	 *
	 * @param list<int> $passIds
	 * @return array<int, int> Sous l'identifiant de l'abonnement, ceux sans livraison faite étant absents
	 */
	public static function getDelivered(\structure\Structure $eStructure, array $passIds, string $date): array {

		if($passIds === []) {
			return [];
		}

		$delivered = [];

		foreach(Delivery::model()
			->select([
				'pass',
				'delivered' => new \Sql('COUNT(*)', 'int'),
			])
			->whereStructure($eStructure)
			->wherePass('IN', $passIds)
			->whereStatus(Delivery::DONE)
			->whereDate('<=', $date)
			->group('pass')
			->getCollection() as $eDelivery) {
			$delivered[$eDelivery['pass']['id']] = $eDelivery['delivered'];
		}

		return $delivered;

	}

	/**
	 * Le nombre de livraisons annulées de chaque abonnement dont l'avoir est facturé au plus tard le `$date` : la
	 * clôture ne les reporte plus (`financialYear\ClosingDeferralLib`), leur part étant rendue au client.
	 *
	 * @param list<int> $passIds
	 * @return array<int, int> Sous l'identifiant de l'abonnement, ceux sans livraison annulée étant absents
	 */
	public static function getCanceled(\structure\Structure $eStructure, array $passIds, string $date): array {

		if($passIds === []) {
			return [];
		}

		$canceled = [];

		foreach(Delivery::model()
			->select([
				'pass',
				'canceled' => new \Sql('COUNT(*)', 'int'),
			])
			->whereStructure($eStructure)
			->wherePass('IN', $passIds)
			->whereStatus(Delivery::CANCELED)
			->whereCreditNote('IN', new \selling\SaleModel()
				->select('id')
				->whereStructure($eStructure)
				->whereInvoice('IN', new \selling\InvoiceModel()
					->select('id')
					->whereStructure($eStructure)
					->whereDate('<=', $date)
					->getSql('t'))
				->getSql())
			->group('pass')
			->getCollection() as $eDelivery) {
			$canceled[$eDelivery['pass']['id']] = $eDelivery['canceled'];
		}

		return $canceled;

	}

	/**
	 * Une date de livraison figée : elle tombe dans un exercice clos, quel que soit son régime. À l'engagement, la clôture
	 * a compté les livraisons faites à cette date pour la part de la souscription restée au 487 ou constatée en FAE
	 * (`financialYear\ClosingDeferralLib`, `ClosingAccrualLib`) ; en trésorerie, elle a lu la part livrée non réglée,
	 * que le bilan d'entrée reprend. Faire, défaire ou redater une telle livraison changerait après coup ce que
	 * l'exercice clos a écrit. Au livre des recettes, rien n'est lu, mais la règle reste la même pour tous les régimes.
	 *
	 * Les exercices se lisent dans la base de la structure, que seule la structure connectée ouvre
	 * (`FinancialYearLib::getAll()`, mémoïsé par structure) : hors d'elle, la date est dite figée et le geste refusé.
	 *
	 * Une structure sans comptabilité n'a plus d'exercice à protéger : aucune date n'y est figée, même quand elle a clos
	 * un exercice avant de couper sa comptabilité. Si elle la rouvre, l'exercice clos garde ses
	 * écritures, et seul le compte des livraisons restantes à la clôture suivante peut bouger.
	 */
	public static function isFrozen(\structure\Structure $eStructure, string $date): bool {

		if($eStructure->hasAccounting() === FALSE) {
			return FALSE;
		}

		if(\structure\Structure::isConnected($eStructure) === FALSE) {
			return TRUE;
		}

		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($date, \financialYear\FinancialYearLib::getAll());

		return (
			$eFinancialYear->notEmpty() and
			$eFinancialYear->isClosed()
		);

	}

	// La date corrigée d'une livraison faite : pas après aujourd'hui, pas avant la souscription, qui est livrée le jour même.
	public static function isDeliveredDate(Pass $ePass, ?string $date): bool {

		$ePass->expects(['sale' => ['deliveredAt']]);

		return (
			$date !== NULL and
			$date <= \Clock::date() and
			($ePass['sale']->empty() or $ePass['sale']['deliveredAt'] === NULL or $date >= $ePass['sale']['deliveredAt'])
		);

	}

	/**
	 * Une date corrigée autre que `$date` est permise (`isDeliveredDate()`). La plus proche est aujourd'hui quand la
	 * livraison n'en est pas, la veille sinon : la souscription bornant seule le bas, une date plus ancienne que la veille
	 * n'est jamais permise quand la veille ne l'est pas. Livrée le jour de la souscription, une livraison faite le même
	 * jour n'a donc aucune autre date.
	 */
	public static function hasOtherDeliveredDate(Pass $ePass, string $date): bool {

		$other = ($date === \Clock::date()) ? date('Y-m-d', \Clock::shift('-1 day')) : \Clock::date();

		return self::isDeliveredDate($ePass, $other);

	}

	/**
	 * Les livraisons d'un abonné dans l'ordre des dates, chacune avec son rang `rank` dans cet ordre : après un
	 * décalage, le rang suit la date et non la position de la souscription. Une livraison décalée sur le jour d'une
	 * autre passe après elle, et celles d'un nombre de livraisons sans date viennent à la fin, dans l'ordre de leur
	 * position. Avec `$canceled`, les livraisons annulées gardent leur rang, avec leur avoir. Sans `$rankCanceled`, elles
	 * restent sans rang et les autres se comptent sans elles, comme le décompte de l'espace client (`PassLib::fillNext()`).
	 */
	public static function getByPass(Pass $ePass, bool $canceled = FALSE, bool $rankCanceled = TRUE): \Collection {

		$cDelivery = Delivery::model()
			->select(Delivery::getSelection() + ($canceled ? ['creditNote' => ['document', 'priceIncludingVat', 'preparationStatus']] : []))
			->wherePass($ePass)
			->whereStatus('!=', Delivery::CANCELED, if: $canceled === FALSE)
			->sort(self::getDateOrder())
			->getCollection(index: 'id');

		$rank = 0;

		// Chaque livraison lit son abonnement pour dire ses gestes (`Delivery::acceptUndo()`)
		foreach($cDelivery as $eDelivery) {
			$eDelivery['rank'] = ($rankCanceled or $eDelivery['status'] !== Delivery::CANCELED) ? ++$rank : NULL;
			$eDelivery['pass'] = $ePass;
		}

		return $cDelivery;

	}

	private static function getDateOrder(): array {

		return [
			new \Sql('date IS NULL'),
			'date' => SORT_ASC,
			new \Sql('dateInitial IS NOT NULL AND dateInitial != date'),
			'position' => SORT_ASC,
		];

	}

	// Le rang `rank` de chaque livraison parmi celles de son abonné, compté comme sur la commande du client
	// (`getByPass()`) : une livraison annulée n'en a pas, et `ranksTotal` dit le nombre de livraisons non annulées de
	// l'abonné. `isLast` dit qu'aucune ne la suit : la feuille et l'export disent « Dernière livraison ».
	private static function fillRanks(\Collection $cDelivery): void {

		if($cDelivery->empty()) {
			return;
		}

		$cDeliveryAll = Delivery::model()
			->select(['id', 'pass'])
			->wherePass('IN', $cDelivery->getColumnCollection('pass'))
			->whereStatus('!=', Delivery::CANCELED)
			->sort(self::getDateOrder())
			->getCollection();

		$ranks = [];
		$byPass = [];

		foreach($cDeliveryAll as $eDeliveryAll) {

			$passId = $eDeliveryAll['pass']['id'];

			$byPass[$passId] = ($byPass[$passId] ?? 0) + 1;
			$ranks[$eDeliveryAll['id']] = $byPass[$passId];

		}

		foreach($cDelivery as $eDelivery) {

			$passId = $eDelivery['pass']['id'];

			$eDelivery['rank'] = $ranks[$eDelivery['id']] ?? NULL;
			$eDelivery['ranksTotal'] = $byPass[$passId] ?? 0;
			// Un abonné dont toutes les livraisons sont annulées n'en a aucune qui suive
			$eDelivery['isLast'] = ($eDelivery['rank'] !== NULL and $eDelivery['rank'] === $eDelivery['ranksTotal']);

		}

	}

	// La livraison d'une vente d'abonnement avec son abonnement et son rang, pour la page de la vente
	public static function getForSale(\selling\Sale $eSale): Delivery {

		$eDelivery = self::getBySale($eSale);

		if($eDelivery->notEmpty()) {
			$eDelivery['pass'] = PassLib::getById($eDelivery['pass']['id'], Pass::getSelection());
			PassLib::fillRenew($eDelivery['pass']);
			self::fillRanks(new \Collection([$eDelivery]));
		}

		return $eDelivery;

	}

	/**
	 * La livraison d'une vente d'abonnement, pour la commande de son client : l'abonnement mène à sa souscription, et le
	 * rang se compte sans les livraisons annulées, comme sur la carte de son espace client (`PassLib::fillNext()`).
	 * `leftOthers` reprend le reste à livrer de cette carte, livraisons en retard comprises, sans celle de la commande
	 * quand elle reste à faire. Un abonnement qui n'est pas celui du client de la vente ne se montre pas.
	 */
	public static function getForCustomerSale(\selling\Sale $eSale): Delivery {

		$eDelivery = self::getBySale($eSale);

		if($eDelivery->empty()) {
			return $eDelivery;
		}

		$ePass = PassLib::getById($eDelivery['pass']['id'], PassLib::getCustomerSelection());

		if($ePass->empty() or $ePass['customer']->is($eSale['customer']) === FALSE) {
			return new Delivery();
		}

		$eDelivery['pass'] = $ePass;

		self::fillRanks(new \Collection([$eDelivery]));
		PassLib::fillNext(new \Collection([$ePass['id'] => $ePass]));

		$eDelivery['leftOthers'] = $ePass['left'] - match($eDelivery['status']) {
			Delivery::PLANNED => 1,
			Delivery::DONE, Delivery::CANCELED => 0
		};

		return $eDelivery;

	}

	/**
	 * Pour le panneau « Remettre à livrer », ouvert depuis l'abonnement comme depuis la liste des ventes : sur un abonnement
	 * réglé par la cagnotte, la part que `undo()` rend à la cagnotte (`walletRefunded`), ce qu'elle a réglé au-delà des
	 * autres livraisons faites.
	 */
	public static function fillWalletRefunded(Delivery $eDelivery): void {
		self::fillWalletRefundedByPasses(new \Collection([$eDelivery['id'] => $eDelivery]));
	}

	/**
	 * Ce que `fillWalletRefunded()` pose pour une livraison, pour les livraisons `$cDelivery` remises à livrer ensemble :
	 * deux livraisons d'un même abonnement rendent ce que la cagnotte a réglé au-delà de toutes les autres, `undo()`
	 * rendant les deux parts l'une après l'autre. Deux requêtes pour toute la sélection, aucune sans cagnotte.
	 */
	public static function fillWalletRefundedByPasses(\Collection $cDelivery): void {

		$cDeliveryWallet = $cDelivery->find(fn(Delivery $e) => $e['pass']['offer']->isWallet(), clone: FALSE);

		if($cDeliveryWallet->empty()) {
			return;
		}

		$cPass = $cDeliveryWallet->getColumnCollection('pass', 'pass');

		$cDeliveryDoneOther = Delivery::model()
			->select(['pass', 'position'])
			->wherePass('IN', $cPass)
			->whereStatus(Delivery::DONE)
			->whereId('NOT IN', $cDeliveryWallet)
			->getCollection();

		$positions = [];

		foreach($cDeliveryDoneOther as $eDeliveryDoneOther) {
			$positions[$eDeliveryDoneOther['pass']['id']][] = $eDeliveryDoneOther['position'];
		}

		// Les règlements de la souscription seuls, ceux que relit `PassLib::refundWallet()` : en cagnotte, elle n'a pas d'avoir
		$paid = \payment\Payment::model()
			->select(['sale', 'total' => new \Sql('SUM(amountIncludingVat)', 'float')])
			->whereStructure($cPass->first()['structure'])
			->whereSale('IN', $cPass->getColumnCollection('sale'))
			->whereStatus(\payment\Payment::PAID)
			->group('sale')
			->getCollection(index: 'sale')
			->makeArray(fn(\payment\Payment $ePayment) => round($ePayment['total'], 2), preserveKeys: TRUE);

		foreach($cDeliveryWallet as $eDelivery) {

			$ePass = $eDelivery['pass'];

			$ePass['walletRefunded'] = PassLib::getWalletOverpaid($ePass, $positions[$ePass['id']] ?? [], $paid[$ePass['sale']['id']] ?? 0.0);

		}

	}

	public static function getBySale(\selling\Sale $eSale): Delivery {

		if($eSale->empty()) {
			return new Delivery();
		}

		return Delivery::model()
			->select(Delivery::getSelection())
			->whereStructure($eSale['structure'])
			->whereSale($eSale)
			->get();

	}

	/**
	 * Les identifiants que porte l'adresse de la feuille de distribution : aucun quand la sélection vaut toute la date,
	 * que la route distante relit alors seule, pour que l'adresse ne grossisse pas d'un numéro par livraison.
	 */
	public static function getSheetIds(\Collection $cDeliverySelected, \Collection $cDeliveryDate): array {
		return ($cDeliverySelected->count() === $cDeliveryDate->count()) ? [] : $cDeliverySelected->getIds();
	}

	/**
	 * Les livraisons d'une date, une par abonné et par livraison, avec ce que la liste de préparation lit : le client,
	 * l'offre et le contenu figé. `$ids` n'en lit que quelques-unes : un geste sur un seul client ne relit pas toute la date.
	 */
	public static function getByDate(\structure\Structure $eStructure, string $date, ?array $ids = NULL): \Collection {

		$cDelivery = Delivery::model()
			->select(Delivery::getSelection() + [
				'pass' => Pass::getSelection() + ['cPassProduct' => self::getContent()],
			])
			->whereStructure($eStructure)
			->whereDate($date)
			->whereId('IN', $ids, if: $ids !== NULL)
			->whereStatus('!=', Delivery::CANCELED)
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'id');

		// La liste, la feuille et l'export disent le rang que le client lit sur sa commande
		self::fillRanks($cDelivery);

		// Une livraison restée sur une date fermée s'annule depuis la liste et depuis « Fermer la date »
		PassLib::fillDepositInvoiced($cDelivery);

		return $cDelivery;

	}

	// Le contenu figé d'un abonnement, avec la vignette et l'unité de chaque produit, pour ce qu'il faut préparer en tout, et
	// `$product`, ce que l'appelant lit en plus de chacun
	private static function getContent(array $product = []): PassProductModel {

		$selection = PassProduct::getSelection();
		$selection['product'] = array_merge(['vignette', 'profile', 'unit' => \product\Unit::getSelection()], $product);

		// Dans l'ordre de `PassLib::getProducts()`, dont dépend la part de chaque produit (`getTotals()`)
		return PassProduct::model()
			->select($selection)
			->sort(['id' => SORT_ASC])
			->delegateCollection('pass', 'id');

	}

	/**
	 * Les livraisons d'une date par client, pour la feuille de distribution et son export : le client vient une fois
	 * et repart avec tous ses abonnements du jour. Les clients sont rangés par `compareCustomer()`, et chacun garde ses
	 * livraisons dans l'ordre de `getByDate()`.
	 *
	 * @return \Collection<int, \Collection> Une collection de livraisons par client, indexée par client
	 */
	public static function groupByCustomer(\Collection $cDelivery): \Collection {

		$ccDelivery = new \Collection()->setDepth(2);

		foreach($cDelivery as $eDelivery) {

			$customerId = $eDelivery['pass']['customer']['id'];

			if($ccDelivery->offsetExists($customerId) === FALSE) {
				$ccDelivery[$customerId] = new \Collection();
			}

			$ccDelivery[$customerId][$eDelivery['id']] = $eDelivery;

		}

		$ccDelivery->sort(fn(\Collection $c1, \Collection $c2) => self::compareCustomer($c1->first()['pass']['customer'], $c2->first()['pass']['customer']));

		return $ccDelivery;

	}

	/**
	 * Les livraisons de plusieurs dates pour leur synthèse, livrées et à faire comme le montant de `getTurnovers()`, avec leur
	 * client et leur contenu. Le nombre de requêtes ne dépend ni des dates ni des livraisons.
	 *
	 * @param list<string> $dates
	 */
	public static function getByDates(\structure\Structure $eStructure, array $dates, \Collection $cOffer): \Collection {

		$content = self::getContent(['name', 'variety', 'frozen', 'variants', 'additional', 'variantOf' => ['name']]);

		return Delivery::model()
			->select(['id', 'date', 'status', 'pass' => ['customer' => \selling\CustomerElement::getSelection(), 'cPassProduct' => $content]])
			->whereStructure($eStructure)
			->whereDate('IN', $dates)
			->where('m1.status = '.Delivery::model()->format(Delivery::DONE).' OR ('.self::getOpenCondition($cOffer).')')
			->getCollection(index: 'id');

	}

	/**
	 * Les livraisons de `getByDates()` par date, de la plus ancienne à la plus récente : à livrer, puis livrées.
	 *
	 * @return array<string, array{open: int, done: int}>
	 */
	public static function countByDates(\Collection $cDelivery): array {

		$dates = [];

		foreach($cDelivery as $eDelivery) {
			$dates[$eDelivery['date']] ??= ['open' => 0, 'done' => 0];
			$dates[$eDelivery['date']][($eDelivery['status'] === Delivery::DONE) ? 'done' : 'open']++;
		}

		ksort($dates);

		return $dates;

	}

	/**
	 * Le contenu de ces livraisons par produit, dans la forme que lit la synthèse des ventes
	 * (`\selling\ItemUi::getItemsBySummary()`) : un article en mémoire par client, ses quantités additionnées. Les produits
	 * sont rangés par nom, les clients par `compareCustomer()`, et deux clients du même nom restent deux articles.
	 *
	 * @return \Collection<int, \Collection> Une collection d'articles par produit
	 */
	public static function getItemsByProduct(\Collection $cDelivery): \Collection {

		$items = [];

		foreach($cDelivery as $eDelivery) {

			$eCustomer = $eDelivery['pass']['customer'];

			foreach($eDelivery['pass']['cPassProduct'] as $ePassProduct) {

				$eProduct = $ePassProduct['product'];

				$items[$eProduct['id']][$eCustomer['id']] ??= new \selling\Item([
					'product' => $eProduct,
					'unit' => $eProduct['unit'],
					'packaging' => NULL,
					'number' => 0.0,
					'customer' => $eCustomer,
				]);

				$items[$eProduct['id']][$eCustomer['id']]['number'] += $ePassProduct['number'];

			}

		}

		return self::groupItems(
			array_values($items),
			fn(\selling\Item $e1, \selling\Item $e2) => \L::getCollator()->compare($e1['product']['name'], $e2['product']['name']),
			fn(\selling\Item $e1, \selling\Item $e2) => self::compareCustomer($e1['customer'], $e2['customer'])
		);

	}

	/**
	 * Les articles de `getItemsByProduct()` par client, dans le même ordre des produits et des clients.
	 *
	 * @return \Collection<int, \Collection> Une collection d'articles par client
	 */
	public static function getItemsByCustomer(\Collection $ccItemProduct): \Collection {

		$items = [];

		foreach($ccItemProduct as $cItem) {
			foreach($cItem as $eItem) {
				$items[$eItem['customer']['id']][] = $eItem;
			}
		}

		return self::groupItems(array_values($items), fn(\selling\Item $e1, \selling\Item $e2) => self::compareCustomer($e1['customer'], $e2['customer']));

	}

	// Des groupes d'articles, rangés par `$compareGroups` sur le premier de chacun, et par `$compareItems` dans le groupe
	private static function groupItems(array $groups, \Closure $compareGroups, ?\Closure $compareItems = NULL): \Collection {

		$groups = array_map(array_values(...), $groups);

		usort($groups, fn(array $items1, array $items2) => $compareGroups($items1[0], $items2[0]));

		$ccItem = new \Collection()->setDepth(2);

		foreach($groups as $items) {

			if($compareItems !== NULL) {
				usort($items, $compareItems);
			}

			$ccItem[] = new \Collection($items);

		}

		return $ccItem;

	}

	/**
	 * Les livraisons rangées par offre, pour les panneaux « Fermer la date » et « Créer les ventes » : par nom d'offre,
	 * puis, dans chaque offre, par client comme la feuille de distribution (`compareCustomer()`), puis par rang.
	 */
	public static function sortByOffer(\Collection $cDelivery): \Collection {

		return $cDelivery->sort(fn(Delivery $e1, Delivery $e2) => (
			[$e1['pass']['offer']['name'], $e1['pass']['offer']['id']] <=> [$e2['pass']['offer']['name'], $e2['pass']['offer']['id']]
				?: self::compareCustomer($e1['pass']['customer'], $e2['pass']['customer'])
				?: $e1['rank'] <=> $e2['rank']
		));

	}

	/**
	 * L'ordre des clients d'une date, celui de la liste des clients (`CustomerLib::getByStructure()`) : par nom de
	 * famille, celui d'un client qui n'en a pas étant son nom, puis par prénom, comparés comme le français les range
	 * (Éric avant Lucie).
	 */
	private static function compareCustomer(\selling\Customer $eCustomer1, \selling\Customer $eCustomer2): int {

		return \L::getCollator()->compare($eCustomer1['lastName'] ?? $eCustomer1['name'] ?? '', $eCustomer2['lastName'] ?? $eCustomer2['name'] ?? '')
			?: \L::getCollator()->compare($eCustomer1['firstName'] ?? '', $eCustomer2['firstName'] ?? '')
			?: $eCustomer1['id'] <=> $eCustomer2['id'];

	}

	/**
	 * Ce qu'il faut préparer en tout pour des livraisons, par produit : la première ligne d'abonnement du produit, qui
	 * porte son nom, sa vignette et son unité, et la somme des quantités.
	 *
	 * @return array<int, array{ePassProduct: PassProduct, total: float}>
	 */
	public static function getSummary(\Collection $cDelivery): array {

		$products = [];

		foreach($cDelivery as $eDelivery) {
			foreach($eDelivery['pass']['cPassProduct'] as $ePassProduct) {
				$key = $ePassProduct['product']['id'];
				$products[$key] ??= ['ePassProduct' => $ePassProduct, 'total' => 0.0];
				$products[$key]['total'] += $ePassProduct['number'];
			}
		}

		return $products;

	}

	/**
	 * « À préparer » de chacune des dates (`getSummary()`), celui de leur page : les livraisons à faire, sans les préparées ni
	 * celles restées sur une date que leur offre a fermée, `$cOffer` portant les offres de la structure. Le nombre de requêtes
	 * ne dépend ni des dates ni des livraisons, et il n'y en a aucune sans date.
	 *
	 * @param list<string> $dates
	 * @return array<string, array<int, array{ePassProduct: PassProduct, total: float}>>
	 */
	public static function getSummaries(\structure\Structure $eStructure, array $dates, \Collection $cOffer): array {

		if($dates === []) {
			return [];
		}

		$ccDelivery = Delivery::model()
			->select(['id', 'date', 'pass' => ['cPassProduct' => self::getContent()]])
			->whereStructure($eStructure)
			->whereDate('IN', $dates)
			->where(self::getOpenCondition($cOffer))
			->where('m1.sale IS NULL OR m1.sale NOT IN '.self::getSalePreparedSql($eStructure))
			->sort(['id' => SORT_ASC])
			->getCollection(NULL, NULL, ['date', 'id']);

		$summaries = [];

		foreach($dates as $date) {
			$summaries[$date] = self::getSummary($ccDelivery[$date] ?? new \Collection());
		}

		return $summaries;

	}

	/**
	 * Les livraisons de chacune des dates par état (`Delivery::getSaleStatus()`), en une requête quel que soit le nombre de dates
	 * et de livraisons : leur nombre, leurs identifiants en une valeur (`encodeIds()`), et `unsold`, combien de celles à faire
	 * n'ont pas encore de vente. Un état sans livraison est absent.
	 *
	 * @param list<string> $dates
	 * @return array<string, array<string, array{count: int, ids: string, unsold: int}>>
	 */
	public static function getStates(\structure\Structure $eStructure, array $dates, \Collection $cOffer): array {

		if($dates === []) {
			return [];
		}

		// Sans tri : MySQL laisserait l'index de la structure et de la date pour lire toute la table (`encodeIds()` trie)
		$cDelivery = Delivery::model()
			->select([
				'id', 'date', 'status',
				'sold' => new \Sql('m1.sale IS NOT NULL', 'bool'),
				'prepared' => new \Sql('m1.sale IS NOT NULL AND m1.sale IN '.self::getSalePreparedSql($eStructure), 'bool'),
			])
			->whereStructure($eStructure)
			->whereDate('IN', $dates)
			->where('m1.status = '.Delivery::model()->format(Delivery::DONE).' OR ('.self::getOpenCondition($cOffer).')')
			->getCollection();

		$states = array_fill_keys($dates, []);

		foreach($cDelivery as $eDelivery) {

			if($eDelivery['status'] === Delivery::DONE) {
				$status = \selling\Sale::DELIVERED;
			} else {
				$status = $eDelivery['prepared'] ? \selling\Sale::PREPARED : \selling\Sale::CONFIRMED;
			}

			$states[$eDelivery['date']][$status] ??= ['ids' => [], 'unsold' => 0];
			$states[$eDelivery['date']][$status]['ids'][] = $eDelivery['id'];

			if(
				$status !== \selling\Sale::DELIVERED and
				$eDelivery['sold'] === FALSE
			) {
				$states[$eDelivery['date']][$status]['unsold']++;
			}

		}

		return array_map(fn(array $statuses) => array_map(fn(array $state) => [
			'count' => count($state['ids']),
			'ids' => self::encodeIds($state['ids']),
			'unsold' => $state['unsold'],
		], $statuses), $states);

	}

	// Les ventes de livraison préparées de la structure, entre parenthèses
	private static function getSalePreparedSql(\structure\Structure $eStructure): \Sql {

		return new \selling\SaleModel()
			->select('id')
			->whereStructure($eStructure)
			->whereProfile(\selling\Sale::PASS)
			->wherePreparationStatus(\selling\Sale::PREPARED)
			->getSql();

	}

	/**
	 * Si une seule feuille de distribution peut porter les livraisons de ces dates.
	 *
	 * @param array<string, array<string, array{count: int, ids: string, unsold: int}>> $states Les dates et leurs états (`getStates()`)
	 */
	public static function acceptSheet(array $states): bool {
		return array_sum(array_map(fn(array $statuses) => array_sum(array_column($statuses, 'count')), $states)) <= PassSetting::SHEET_MAX;
	}

	/**
	 * Parmi ces dates, celles dont une livrée au moins repasse à Confirmé (`Delivery::acceptUndo()`) : les autres n'offrent pas le
	 * geste. Une date peut avoir plus de mille livrées, et les dernières souscrites suffisent presque toujours à répondre : les
	 * autres ne se lisent que si aucune de celles-là ne convient.
	 *
	 * @param array<string, array<string, array{count: int, ids: string, unsold: int}>> $states Les dates et leurs états (`getStates()`)
	 * @return list<string>
	 */
	public static function getUndoableDates(\structure\Structure $eStructure, array $states): array {

		$ids = [];

		foreach($states as $date => $statuses) {
			if(isset($statuses[\selling\Sale::DELIVERED])) {
				$ids[$date] = self::decodeIds($statuses[\selling\Sale::DELIVERED]['ids']) ?? [];
			}
		}

		$dates = self::readUndoableDates($eStructure, array_map(fn(array $idsDate) => array_slice($idsDate, -PassSetting::UNDO_SAMPLE), $ids));

		$idsLeft = array_map(fn(array $idsDate) => array_slice($idsDate, 0, -PassSetting::UNDO_SAMPLE), array_diff_key($ids, array_flip($dates)));

		return [...$dates, ...self::readUndoableDates($eStructure, $idsLeft)];

	}

	/** @param array<string, list<int>> $ids Des livraisons livrées, par date */
	private static function readUndoableDates(\structure\Structure $eStructure, array $ids): array {

		$ids = array_merge(...array_values($ids));

		if($ids === []) {
			return [];
		}

		$cDelivery = Delivery::model()
			->select(Delivery::getSelection() + ['pass' => Pass::getSelection()])
			->whereStructure($eStructure)
			->whereId('IN', $ids)
			->whereStatus(Delivery::DONE)
			->getCollection();

		self::fillRenewed($cDelivery);

		return array_values(array_unique($cDelivery->find(fn(Delivery $e) => $e->acceptUndo())->getColumn('date')));

	}

	/** Chaque livraison lit son abonnement dans sa propre copie : toutes prennent celui que la lecture groupée a rempli. */
	public static function fillRenewed(\Collection $cDelivery): void {

		$cPass = $cDelivery->getColumnCollection('pass', 'pass');
		PassLib::fillRenewedByPasses($cPass);

		foreach($cDelivery as $eDelivery) {
			$eDelivery['pass'] = $cPass[$eDelivery['pass']['id']];
		}

	}

	/**
	 * Des identifiants en une seule valeur, que la page porte et renvoie : le premier, puis l'écart de chacun avec le précédent.
	 * Une valeur et non un tableau, que PHP couperait à `max_input_vars`, et des écarts, quatre fois plus courts que les
	 * identifiants sur les 6 867 livraisons d'une structure.
	 */
	public static function encodeIds(array $ids): string {

		sort($ids);

		$previous = 0;
		$gaps = [];

		foreach($ids as $id) {
			$gaps[] = $id - $previous;
			$previous = $id;
		}

		return implode(',', $gaps);

	}

	/**
	 * Les identifiants de `encodeIds()`, ou de plusieurs de ses valeurs à la suite, séparées par `;`. `NULL` quand la valeur n'en
	 * est pas une, ou qu'elle dépasse `PassSetting::IDS_MAX`.
	 *
	 * @return list<int>|null
	 */
	public static function decodeIds(string $value): ?array {

		$ids = [];

		// Bornée avant d'être découpée : une valeur de plusieurs Mo épuiserait la mémoire
		if(strlen($value) > PassSetting::IDS_MAX * 11) {
			return NULL;
		}

		foreach(explode(';', $value) as $list) {

			$id = 0;

			foreach(explode(',', $list) as $gap) {

				if(preg_match('/^[1-9][0-9]{0,9}$/D', $gap) !== 1) {
					return NULL;
				}

				$id += (int)$gap;
				$ids[$id] = $id;

			}

		}

		return (count($ids) > PassSetting::IDS_MAX) ? NULL : array_values($ids);

	}

	/**
	 * Ce que les abonnés paient, toutes taxes comprises, pour les livraisons de chacune des dates : les livrées et celles à
	 * faire, sans les annulées ni celles restées sur une date que leur offre a fermée, `$cOffer` portant les offres de la
	 * structure. La vente d'une livraison dit son montant quand elle en a une, sinon sa part dans le prix de l'abonnement
	 * (`getCumulatedByPositions()`), que sa vente portera. Une date sans livraison qui compte est absente. Deux requêtes, quel
	 * que soit le nombre de dates et de livraisons, et aucune sans date.
	 *
	 * @param list<string> $dates
	 * @return array<string, float>
	 */
	public static function getTurnovers(\structure\Structure $eStructure, array $dates, \Collection $cOffer): array {

		if($dates === []) {
			return [];
		}

		$cDeliverySold = Delivery::model()
			->select([
				'date',
				'amount' => new \Sql('SUM(m2.priceIncludingVat)', 'float'),
			])
			->join(\selling\Sale::model(), 'm2.id = m1.sale')
			->where('m1.structure', $eStructure)
			->where('m1.date', 'IN', $dates)
			->where('m1.status = '.Delivery::model()->format(Delivery::DONE).' OR ('.self::getOpenCondition($cOffer).')')
			->group(new \Sql('m1.date'))
			->getCollection();

		// Les livraisons d'un même prix, au même rang d'autant de livraisons, ont la même part : elles se comptent ensemble
		$cDeliveryUnsold = Delivery::model()
			->select([
				'date', 'position',
				'passPrice' => new \Sql('m2.price', 'float'),
				'passDeliveries' => new \Sql('m2.deliveries', 'int'),
				'number' => new \Sql('COUNT(*)', 'int'),
			])
			->join(Pass::model(), 'm2.id = m1.pass')
			->where('m1.structure', $eStructure)
			->where('m1.date', 'IN', $dates)
			->where('m1.sale', NULL)
			->where(self::getOpenCondition($cOffer))
			->group(new \Sql('m1.date, m1.position, m2.price, m2.deliveries'))
			->getCollection();

		$turnovers = [];

		foreach($cDeliverySold as $eDelivery) {
			$turnovers[$eDelivery['date']] = $eDelivery['amount'];
		}

		foreach($cDeliveryUnsold as $eDelivery) {

			$ePass = new Pass([
				'price' => $eDelivery['passPrice'],
				'deliveries' => $eDelivery['passDeliveries'],
			]);

			$turnovers[$eDelivery['date']] = ($turnovers[$eDelivery['date']] ?? 0.0) + $eDelivery['number'] * self::getCumulatedByPositions($ePass, [$eDelivery['position']]);

		}

		return array_map(fn(float $turnover) => round($turnover, 2), $turnovers);

	}

	/**
	 * Les dates à venir qui gardent une livraison à faire, à décaler ou à annuler, avec ce que la liste de préparation de la
	 * date montre : `open` les livraisons à faire, `done` les livrées, et `closed` celles restées sur une date que leur
	 * offre a fermée, à décaler ou à annuler (`PassLib::fillNextClosed()` les départage). La console montre la date tant
	 * qu'elle porte l'une ou l'autre (décidé le 2026-12-08) : sans elle, seule la ligne de l'abonné dirait une livraison restée.
	 *
	 * @return array<string, array{open: int, done: int, closed: int}>
	 */
	public static function getNextDates(\structure\Structure $eStructure, \Collection $cOffer): array {
		return self::getDates($eStructure, $cOffer, '>=');
	}

	/**
	 * Les dates passées qui gardent une livraison à marquer, à décaler ou à annuler, avec les mêmes comptes : la date
	 * passée reste sur la console tant qu'elle porte l'une ou l'autre (décidé le 2026-12-09).
	 *
	 * @return array<string, array{open: int, done: int, closed: int}>
	 */
	public static function getLateDates(\structure\Structure $eStructure, \Collection $cOffer): array {
		return self::getDates($eStructure, $cOffer, '<');
	}

	/**
	 * Les dates d'un côté d'aujourd'hui qui gardent une livraison à faire, à décaler ou à annuler, en une requête : `lines`
	 * compte les livraisons non annulées de la date, que la liste de préparation montre, `planned` celles qui ne sont pas
	 * livrées, et `open` celles qui restent à faire (`getOpenCondition()`). Une livraison restée sur une date que son offre a
	 * fermée est à décaler ou à annuler, au choix de `Delivery::isToMove()` : elle est une ligne de la liste sans être à faire.
	 *
	 * @return array<string, array{open: int, done: int, closed: int}>
	 */
	private static function getDates(\structure\Structure $eStructure, \Collection $cOffer, string $side): array {

		$cDelivery = Delivery::model()
			->select([
				'date',
				'lines' => new \Sql('COUNT(*)', 'int'),
				'planned' => new \Sql('SUM(m1.status = '.Delivery::model()->format(Delivery::PLANNED).')', 'int'),
				'open' => new \Sql('SUM('.self::getOpenCondition($cOffer).')', 'int'),
			])
			->whereStructure($eStructure)
			->whereStatus('!=', Delivery::CANCELED)
			->whereDate($side, \Clock::date())
			->group('date')
			->having('planned > 0')
			->sort(['date' => SORT_ASC])
			->getCollection();

		$dates = [];

		foreach($cDelivery as $eDelivery) {
			$dates[$eDelivery['date']] = [
				'open' => $eDelivery['open'],
				'done' => $eDelivery['lines'] - $eDelivery['planned'],
				'closed' => $eDelivery['planned'] - $eDelivery['open'],
			];
		}

		return $dates;

	}

	// Une livraison `m1` reste à faire à sa date : ni livrée, ni annulée, ni restée sur une date que son offre a fermée
	// (`Delivery::isOnClosedDate()`, écrite ici en SQL)
	private static function getOpenCondition(\Collection $cOffer): string {

		$condition = 'm1.status = '.Delivery::model()->format(Delivery::PLANNED);

		foreach($cOffer as $eOffer) {

			$closedDates = $eOffer->getClosedDates();

			if($closedDates !== []) {
				$condition .= ' AND NOT (m1.pass IN '.new PassModel()->select('id')->whereOffer($eOffer)->getSql().' AND m1.date IN ('.implode(', ', array_map(fn(string $date) => Delivery::model()->format($date), $closedDates)).'))';
			}

		}

		return $condition;

	}

	/**
	 * L'état de chaque jour du calendrier d'un abonné, par date `Y-m-d` et dans l'ordre : `done` livrée, `late` à faire
	 * avant aujourd'hui, `next` celle du jour ou la prochaine, `replacement` une autre date qui en remplace une autre,
	 * `planned` les autres à venir, `moved` la date qu'une livraison décalée a quittée. Deux livraisons le même jour : celle
	 * qui attend l'emporte.
	 */
	public static function getCalendar(\Collection $cDelivery): array {

		$today = \Clock::date();
		$next = NULL;
		$states = [];

		foreach($cDelivery as $eDelivery) {

			if($eDelivery['date'] === NULL) {
				continue;
			}

			if(
				$eDelivery['status'] === Delivery::PLANNED and
				$eDelivery['date'] >= $today and
				($next === NULL or $eDelivery['date'] < $next)
			) {
				$next = $eDelivery['date'];
			}

		}

		foreach($cDelivery as $eDelivery) {

			if($eDelivery['date'] === NULL) {
				continue;
			}

			$moved = ($eDelivery['dateInitial'] !== NULL and $eDelivery['dateInitial'] !== $eDelivery['date']);

			if($moved) {
				$states[$eDelivery['dateInitial']] ??= 'moved';
			}

			// Une date de remplacement en retard ou prochaine se montre comme telle : ce qui reste à faire passe avant
			if($eDelivery['status'] === Delivery::DONE) {
				$state = 'done';
			} else if(self::isLate($eDelivery['date'])) {
				$state = 'late';
			} else if($eDelivery['date'] === $next) {
				$state = 'next';
			} else if($moved) {
				$state = 'replacement';
			} else {
				$state = 'planned';
			}

			if(
				isset($states[$eDelivery['date']]) === FALSE or
				in_array($states[$eDelivery['date']], ['done', 'moved'], TRUE)
			) {
				$states[$eDelivery['date']] = $state;
			}

		}

		ksort($states);

		return $states;

	}

	/**
	 * Les dates qu'une livraison peut prendre, jamais avant aujourd'hui ni fermées : une date de la liste de l'offre,
	 * deux livraisons le même jour comprises ; sur un rythme, une date que l'abonné n'a pas encore, jusqu'à quatre
	 * écarts après la fin de sa suite. Renouvelé, l'abonnement garde avant le début du suivant ses livraisons du jour et à
	 * venir (`isReachingNext()`). `$taken` porte les dates de l'abonné quand l'appelant les a déjà lues
	 * (`getTakenDates()`), et `$nextStarts` le début des abonnements suivants (`PassLib::getNextStarts()`), `NULL` les
	 * relit.
	 */
	public static function getMoveDates(Delivery $e, ?array $taken = NULL, ?array $nextStarts = NULL): array {

		$e->expects(['date', 'pass' => ['offer', 'customer', 'startAt']]);

		$eOffer = $e['pass']['offer'];

		if($eOffer->isCount()) {
			return [];
		}

		// Jamais avant la première livraison de l'abonné, ni dans le passé
		$from = max(\Clock::date(), $e['pass']['startAt']);

		$nextStarts ??= PassLib::getNextStarts(new \Collection([$e['pass']]));
		$nextStart = $nextStarts[$e['pass']['id']] ?? NULL;

		if($eOffer->isList()) {
			return OfferLib::filterOpen($eOffer, array_filter(
				$eOffer['dates'],
				fn(string $date) => $date >= $from and $date !== $e['date'] and self::isReachingNext($e['date'], $date, $nextStart) === FALSE
			));
		}

		$taken ??= self::getTakenDates(new \Collection([$e['pass']]))[$e['pass']['id']] ?? [];

		$end = max($taken);
		$gap = ($eOffer['frequency'] === Offer::M1) ? 31 : 7 * (int)substr($eOffer['frequency'], 1);
		$limit = date('Y-m-d', strtotime($end.' + '.($gap * 4).' days'));

		// Le rythme se compte depuis la première livraison de l'abonné, jamais depuis aujourd'hui : une quinzaine ou un
		// mois partis d'aujourd'hui tomberaient hors de sa suite
		$number = intdiv((int)new \DateTimeImmutable($e['pass']['startAt'])->diff(new \DateTimeImmutable($limit))->days, $gap) + 2;

		return array_values(array_filter(
			OfferLib::filterOpen($eOffer, OfferLib::getRhythmDates($eOffer, $e['pass']['startAt'], $number)),
			fn(string $date) => $date >= $from and $date <= $limit and in_array($date, $taken, TRUE) === FALSE and self::isReachingNext($e['date'], $date, $nextStart) === FALSE
		));

	}

	/**
	 * Ce qui ferme « Décaler une livraison » quand aucune livraison à faire de `$cDelivery` n'a de date où aller
	 * (`moveDates`, posées par l'appelant) : 'renewed' si l'une d'elles en aurait une sans le nouvel abonnement, qui
	 * borne alors son décalage, 'offer' si l'offre n'en a plus. NULL quand une livraison peut passer à une autre date, et
	 * quand aucune ne se décale. `$taken` porte les dates de l'abonné.
	 */
	public static function getMoveRefused(\Collection $cDelivery, array $taken): ?string {

		$cDeliveryMove = $cDelivery->find(fn(Delivery $e) => $e->acceptMove());

		if(
			$cDeliveryMove->empty() or
			$cDeliveryMove->contains(fn(Delivery $e) => $e['moveDates'] !== [])
		) {
			return NULL;
		}

		return $cDeliveryMove->contains(fn(Delivery $e) => self::getMoveDates($e, $taken, []) !== []) ? 'renewed' : 'offer';

	}

	/**
	 * À livrer avant le début `$nextStart` de l'abonnement suivant, la livraison du `$dateCurrent` l'atteint en passant au
	 * `$date`, et le client reçoit les deux abonnements à la fois. Elle garde toutes ses dates quand elle est déjà placée ce
	 * jour-là ou après, les deux abonnements se chevauchant déjà, et quand sa date est passée : elle reste due au client,
	 * et le suivant a pu commencer.
	 */
	private static function isReachingNext(string $dateCurrent, string $date, ?string $nextStart): bool {

		return (
			$nextStart !== NULL and
			$dateCurrent >= \Clock::date() and
			$dateCurrent < $nextStart and
			$date >= $nextStart
		);

	}

	/**
	 * Les dates où peut passer chaque livraison de `$cDelivery` restée sur une date fermée (`moveDates`), que lit
	 * `Delivery::isToMove()` : aucune pour une autre livraison, ni pour celle d'un abonnement résilié. Deux requêtes au
	 * plus, quel que soit le nombre de livraisons, et aucune quand il n'en reste pas à décaler : le début des abonnements
	 * suivants, et les dates prises des offres à rythme.
	 */
	public static function fillMoveDates(\Collection $cDelivery): void {

		foreach($cDelivery as $eDelivery) {
			$eDelivery['moveDates'] = [];
		}

		$cDeliveryMove = $cDelivery->find(fn(Delivery $e) => ($e->isOnClosedDate() and $e->acceptMove()), clone: FALSE);
		$cDeliveryRhythm = $cDeliveryMove->find(fn(Delivery $e) => $e['pass']['offer']->isList() === FALSE);

		$taken = self::getTakenDates($cDeliveryRhythm->getColumnCollection('pass'));
		$nextStarts = PassLib::getNextStarts($cDeliveryMove->getColumnCollection('pass'));

		foreach($cDeliveryMove as $eDelivery) {
			$eDelivery['moveDates'] = self::getMoveDates($eDelivery, $taken[$eDelivery['pass']['id']] ?? [], $nextStarts);
		}

	}

	/**
	 * Les livraisons faites `$cDelivery` telles que « Remettre à livrer » les laisserait, à livrer à la même date, avec les
	 * dates où elles pourraient passer (`fillMoveDates()`) : le panneau dit avant le geste celles qui tomberaient sur une
	 * date fermée. Un nombre de livraisons n'a pas de date fermée, et la date que `undo()` lui retire n'y change rien.
	 */
	public static function getUndone(\Collection $cDelivery): \Collection {

		$cDeliveryUndone = new \Collection();

		foreach($cDelivery as $eDelivery) {

			$eDeliveryUndone = clone $eDelivery;
			$eDeliveryUndone['status'] = Delivery::PLANNED;

			$cDeliveryUndone[$eDelivery['id']] = $eDeliveryUndone;

		}

		self::fillMoveDates($cDeliveryUndone);

		return $cDeliveryUndone;

	}

	/**
	 * Les dates où chaque abonnement de `$cPass` a une livraison, en une lecture.
	 *
	 * @return array<int, string[]>
	 */
	public static function getTakenDates(\Collection $cPass): array {

		if($cPass->empty()) {
			return [];
		}

		$cDelivery = Delivery::model()
			->select(['pass', 'date'])
			->wherePass('IN', $cPass)
			->whereStatus('!=', Delivery::CANCELED)
			->whereDate('!=', NULL)
			->getCollection();

		$taken = [];

		foreach($cDelivery as $eDelivery) {
			$taken[$eDelivery['pass']['id']][] = $eDelivery['date'];
		}

		return $taken;

	}

	/**
	 * La date où passe une livraison de la date fermée `$dateClosed`, jamais avant aujourd'hui ni fermée
	 * (`OfferLib::getTargetFrom()`). Sur une liste, celle de `OfferLib::getListTarget()`, que lit aussi
	 * `OfferLib::getClosable()` ; sur un rythme, une date de la suite de l'abonné absente de `$taken`, les dates où il
	 * a déjà une livraison (`getTakenDates()`). NULL quand aucune date ne suit.
	 */
	public static function getTarget(Delivery $e, string $dateClosed, array $taken): ?string {

		$e->expects(['pass' => ['offer', 'startAt']]);

		$eOffer = $e['pass']['offer'];

		if($eOffer->isList()) {
			return OfferLib::getListTarget($eOffer, $dateClosed);
		}

		$from = OfferLib::getTargetFrom($dateClosed);

		// Assez de dates de la suite pour dépasser `$from`, les dates prises et les dates fermées : un mois compte au moins 28 jours
		$gap = ($eOffer['frequency'] === Offer::M1) ? 28 : 7 * (int)substr($eOffer['frequency'], 1);
		$number = intdiv((int)new \DateTimeImmutable($e['pass']['startAt'])->diff(new \DateTimeImmutable($from))->days, $gap) + count($taken) + count($eOffer->getClosedDates()) + 2;

		$dates = array_filter(
			OfferLib::filterOpen($eOffer, OfferLib::getRhythmDates($eOffer, $e['pass']['startAt'], $number)),
			fn(string $date) => $date >= $from and in_array($date, $taken, TRUE) === FALSE
		);

		return array_values($dates)[0] ?? NULL;

	}

	/**
	 * Ce que la fermeture de `$date` ferait aux livraisons des offres `$cOffer`, qui peuvent la fermer
	 * (`OfferLib::getClosable()`) : parmi `$cDeliveryDate`, les livraisons de la date (`getByDate()`), celles des offres,
	 * livrées comprises, dans l'ordre du panneau, chacune à reporter avec sa date d'arrivée `dateTarget`, qu'une date
	 * fermable donne toujours, et ce que son client y recevra (`fillReceived()`). Comme `closeDate()`, la livraison d'un
	 * abonnement résilié ne se reporte pas (`Delivery::acceptMove()`).
	 */
	public static function getCloseReport(\Collection $cDeliveryDate, \Collection $cOffer, string $date): \Collection {

		$cDelivery = self::sortByOffer($cDeliveryDate->find(fn(Delivery $e) => $cOffer->offsetExists($e['pass']['offer']['id'])));

		$cDeliveryMove = $cDelivery->find(fn(Delivery $e) => $e->acceptMove(), clone: FALSE);
		$taken = self::getTakenDates($cDeliveryMove->getColumnCollection('pass'));

		// Dans l'ordre de `closeDate()` : deux livraisons d'un même abonnement à rythme ne passent pas à la même date
		foreach($cDeliveryMove->sort(['id' => SORT_ASC]) as $eDelivery) {

			$passId = $eDelivery['pass']['id'];

			$eDelivery['dateTarget'] = self::getTarget($eDelivery, $date, $taken[$passId] ?? []);
			$taken[$passId][] = $eDelivery['dateTarget'];

		}

		self::fillReceived($cDeliveryMove, $cOffer);

		return $cDelivery;

	}

	/**
	 * Ce que le client de chaque livraison reportée `$cDelivery` recevra des offres `$cOffer` le jour où elle passe, tous
	 * ses abonnements confondus, un client renouvelé en ayant deux : `received`, les livraisons qu'il y a déjà et celles
	 * qui y passent, et `taken`, vrai quand il y en a déjà une. Une liste passe à sa date suivante, prise ou non, et un
	 * rythme ne regarde que les dates de l'abonnement (`getTarget()`).
	 */
	private static function fillReceived(\Collection $cDelivery, \Collection $cOffer): void {

		if($cDelivery->empty()) {
			return;
		}

		$cDeliveryTaken = Delivery::model()
			->select([
				'date',
				'customer' => new \Sql('m2.customer', 'int'),
			])
			->join(Pass::model(), 'm1.pass = m2.id')
			->where('m1.structure', $cDelivery->first()['structure'])
			->where('m1.date', 'IN', array_unique($cDelivery->getColumn('dateTarget')))
			->where('m1.status', '!=', Delivery::CANCELED)
			->where('m2.offer', 'IN', $cOffer)
			->where('m2.customer', 'IN', $cDelivery->getColumnCollection('pass')->getColumnCollection('customer', 'customer'))
			->getCollection();

		$taken = [];

		foreach($cDeliveryTaken as $eDeliveryTaken) {

			$customerId = $eDeliveryTaken['customer'];
			$date = $eDeliveryTaken['date'];

			$taken[$customerId][$date] = ($taken[$customerId][$date] ?? 0) + 1;

		}

		$received = $taken;

		foreach($cDelivery as $eDelivery) {

			$customerId = $eDelivery['pass']['customer']['id'];
			$date = $eDelivery['dateTarget'];

			$received[$customerId][$date] = ($received[$customerId][$date] ?? 0) + 1;

		}

		foreach($cDelivery as $eDelivery) {

			$customerId = $eDelivery['pass']['customer']['id'];
			$date = $eDelivery['dateTarget'];

			$eDelivery['received'] = $received[$customerId][$date];
			$eDelivery['taken'] = isset($taken[$customerId][$date]);

		}

	}

	/**
	 * Les dates où sont les livraisons à faire qu'a reportées la fermeture de chacune des dates `$dates`, par offre puis par
	 * date fermée, pour la confirmation de « Rouvrir ». Celles d'un abonnement résilié depuis ne reviennent pas
	 * (`reopenDate()`). Une requête quel que soit le nombre de dates, aucune sans offre ou sans date.
	 *
	 * @return array<int, array<string, string[]>> Chaque offre a toutes les dates demandées, vides quand rien n'en est parti
	 */
	public static function getReopenDates(\structure\Structure $eStructure, \Collection $cOffer, array $dates): array {

		$reopenDates = [];

		foreach($cOffer as $eOffer) {
			$reopenDates[$eOffer['id']] = array_fill_keys($dates, []);
		}

		if($cOffer->empty() or $dates === []) {
			return $reopenDates;
		}

		$cDelivery = Delivery::model()
			->select([
				'date', 'dateClosed',
				'offer' => new \Sql('m2.offer', 'int'),
			])
			->join(Pass::model(), 'm1.pass = m2.id')
			->where('m1.structure', $eStructure)
			->where('m1.dateClosed', 'IN', $dates)
			->where('m1.status', Delivery::PLANNED)
			->where('m2.offer', 'IN', $cOffer)
			->where('m2.canceledAt IS NULL')
			->getCollection();

		foreach($cDelivery as $eDelivery) {
			$reopenDates[$eDelivery['offer']][$eDelivery['dateClosed']][] = $eDelivery['date'];
		}

		return $reopenDates;

	}

	/**
	 * Les lignes de la vente d'une livraison, une par produit du contenu figé, à la part de chaque produit dans le prix
	 * de la livraison (`getShares()`). Le TTC des N ventes refait celui de la souscription, produit par produit ; le
	 * HT, que chaque vente arrondit, peut s'en écarter d'un centime.
	 */
	public static function buildSale(Delivery $e, string $preparationStatus, string $date): \selling\Sale {

		$e->expects(['position', 'pass' => ['structure', 'customer', 'price', 'deliveries']]);

		$ePass = $e['pass'];
		$eStructure = \structure\StructureLib::getById($ePass['structure']['id']);

		$cPassProduct = PassLib::getProducts($ePass);
		$totals = PassLib::getTotals($ePass, $cPassProduct);

		$eSale = new \selling\Sale([
			'structure' => $eStructure,
			'customer' => $ePass['customer'],
			'profile' => \selling\Sale::PASS,
		]);

		$fw = new \FailWatch();

		$eSale->build(\selling\SaleLib::getPropertiesCreate()($eSale), [
			'customer' => $ePass['customer']['id'],
			'deliveredAt' => $date,
			'preparationStatus' => $preparationStatus,
		], new \PropertyList('create'));

		$fw->validate();

		// Le prix vient de la souscription, que la remise du client ne touche pas (`PassLib::buildSale()`)
		$eSale['discountPercent'] = 0;

		$eSale['cItemCreate'] = new \Collection();

		$shares = self::getShares($e, $totals);

		foreach(array_values($cPassProduct->getArrayCopy()) as $position => $ePassProduct) {

			$price = $shares[$position];

			$eSale['cItemCreate'][] = new \selling\Item([
				'sale' => $eSale,
				'structure' => $eStructure,
				'name' => $ePassProduct['name'],
				'product' => $ePassProduct['product'],
				'price' => $price,
				'unitPrice' => round($price / $ePassProduct['number'], 4),
				'unitPriceInitial' => NULL,
				'number' => $ePassProduct['number'],
				'vatRate' => $ePassProduct['vatRate'],
				'locked' => \selling\Item::UNIT_PRICE,
				'packaging' => NULL,
			]);

		}

		return $eSale;

	}

	/**
	 * Le prix des `$number` premières livraisons de l'abonnement : la part d'une livraison est le prix divisé par le nombre
	 * de livraisons, au centime inférieur, et la dernière prend le reste. La part d'une livraison se lit par sa position
	 * (`getCumulatedByPositions()`), qui part de ces cumuls.
	 */
	public static function getCumulated(Pass $ePass, int $number): float {

		$ePass->expects(['price', 'deliveries']);

		$price = $ePass['price'];
		$deliveries = $ePass['deliveries'];

		if($number >= $deliveries) {
			return $price;
		}

		$each = floor(round($price * 100 / $deliveries, 6)) / 100;

		return round($each * max(0, $number), 2);

	}

	/**
	 * Le prix des livraisons de l'abonnement aux positions données : la somme de leurs parts, chacune ce que
	 * `getCumulated()` ajoute à sa position, la dernière prenant le reste. C'est la seule lecture de la part d'une
	 * livraison : la vente d'une livraison (`getShares()`) et la clôture (`getSharesAt()`) en partent, et sur une offre
	 * réglée par la cagnotte le débit (`PassLib::debitWallet()`), les paliers (`PaymentLib::getStepsByPass()`) et ce qui
	 * reste dû aussi. Une livraison annulée entre deux autres ne décale donc la part d'aucune, et les positions de 1 à n
	 * font `getCumulated(n)`.
	 *
	 * @param list<int> $positions
	 */
	public static function getCumulatedByPositions(Pass $ePass, array $positions): float {

		$amount = 0.0;

		foreach($positions as $position) {
			$amount += self::getCumulated($ePass, $position) - self::getCumulated($ePass, $position - 1);
		}

		return round($amount, 2);

	}

	/**
	 * Les positions des livraisons faites, sur la dernière version validée, l'abonnement déjà tenu par l'appelant.
	 *
	 * Les livraisons se verrouillent par leur identifiant. Par leur abonnement, le verrou tiendrait aussi l'intervalle de
	 * l'index où une souscription voisine insère les siennes, en tenant déjà la signature que le débit de la cagnotte
	 * attend : les deux s'interbloqueraient.
	 *
	 * Les identifiants se lisent dans la vue de la transaction, et aucun n'y manque, même à la demande : toutes les
	 * livraisons naissent avec l'abonnement, dans sa transaction (`PassLib::createOnSale()`), et aucune ne s'ajoute
	 * ensuite. Leur état, lui, se juge sous le verrou : la vue peut dater d'avant une livraison faite.
	 *
	 * @return list<int>
	 */
	public static function getPositionsDoneForUpdate(Pass $ePass): array {

		$ids = Delivery::model()
			->wherePass($ePass)
			->getColumn('id');

		return Delivery::model()
			->whereId('IN', $ids)
			->whereStatus(Delivery::DONE)
			->sort(['position' => SORT_ASC])
			->option('index-force', ['id'])
			->option('for-update')
			->getColumn('position');

	}

	/**
	 * La part de chaque produit dans la vente d'une livraison, dans l'ordre de `$totals` (`PassLib::getTotals()`). Le
	 * prix de la livraison est arrondi une seule fois, depuis celui de l'abonnement : le prix divisé par le nombre de
	 * livraisons au centime inférieur, comme une échéance (`PaymentLib::build()`), la dernière livraison prenant le
	 * reste. 60 € en 6 livraisons font 10 € chacune, quel que soit le nombre de produits.
	 *
	 * Dans une livraison, les centimes se répartissent entre produits au plus fort reste. Ce qui revient à chaque produit
	 * est ce qui le sépare encore de son prorata au cumul des livraisons jusqu'à elle, ramené à zéro quand un arrondi
	 * d'avant l'a dépassé, les autres réduits d'autant au prorata. Chacun prend le centime inférieur, et les centimes qui
	 * restent vont aux plus forts restes, au premier produit à égalité. Aucune part n'est négative, la livraison fait son
	 * prix au centime, et à la dernière livraison chaque produit reçoit exactement ce qui lui manque : les N ventes
	 * refont la souscription produit par produit, donc taux par taux, quelles que soient les livraisons qu'un avoir
	 * rend (`PassLib::refund()`). Les parts d'une livraison dépendent de celles d'avant, recalculées depuis la première.
	 */
	public static function getShares(Delivery $e, array $totals): array {

		$e->expects(['position', 'pass' => ['price', 'deliveries']]);

		$price = $e['pass']['price'];

		$getCumulated = fn(int $number) => self::getCumulated($e['pass'], $number);

		$totals = array_values($totals);

		// En centimes, ce que chaque produit a reçu des livraisons déjà réparties
		$received = array_fill(0, count($totals), 0);

		for($position = 1; $position <= $e['position']; $position++) {

			$cumulated = $getCumulated($position);
			$amount = (int)round(self::getCumulatedByPositions($e['pass'], [$position]) * 100);

			$quotas = [];

			foreach($totals as $index => $total) {
				$quotas[$index] = ($price > 0.0) ? max(0.0, round($total * $cumulated * 100 / $price, 6) - $received[$index]) : 0.0;
			}

			$sum = array_sum($quotas);

			$cents = [];
			$remainders = [];

			foreach($quotas as $index => $quota) {

				$quota = ($sum > 0.0) ? round($quota * $amount / $sum, 6) : 0.0;

				$cents[$index] = (int)floor($quota);
				$remainders[$index] = round($quota - $cents[$index], 6);

			}

			// Le tri est stable : à égalité de reste, le premier produit passe avant
			arsort($remainders);

			foreach(array_slice(array_keys($remainders), 0, $amount - array_sum($cents)) as $index) {
				$cents[$index]++;
			}

			foreach($cents as $index => $cent) {
				$received[$index] += $cent;
			}

		}

		return array_map(fn(int $cent) => round($cent / 100, 2), $cents);

	}

	/**
	 * La part de chaque produit qu'une livraison rend quand elle est annulée (`PassLib::refund()`), dans l'ordre de
	 * `$totals` : celle que porte déjà sa vente, née de « Créer les ventes », quand elle en a une, et sinon celle de
	 * `getShares()`. Une vente créée avant que le prix d'une livraison soit arrondi une seule fois garde ainsi son
	 * partage, dont aucune route de la vente ne change les lignes (`\selling\Item::acceptWrite()`).
	 */
	public static function getSharesSold(Delivery $e, array $totals): array {

		$e->expects(['sale']);

		$prices = $e['sale']->notEmpty() ?
			\selling\Item::model()
				->select(['price'])
				->whereSale($e['sale'])
				->sort(['id' => SORT_ASC])
				->getColumn('price') :
			[];

		return self::getSharesFromPrices($e, $totals, $prices);

	}

	// Les prix des lignes de la vente de la livraison quand il y en a une par produit, sinon les parts de `getShares()`.
	private static function getSharesFromPrices(Delivery $e, array $totals, array $prices): array {

		if($prices !== [] and count($prices) === count($totals)) {
			return array_map(fn($price) => (float)$price, array_values($prices));
		}

		return self::getShares($e, $totals);

	}

	/**
	 * Ce que valent à une date les livraisons faites et celles qui restent de chaque abonnement de la structure, mesuré
	 * par les parts de chaque livraison (`getSharesSold()`) : les lignes de sa vente quand elle en a une, sinon
	 * `getShares()`. La clôture en tire la part livrée et la part qui reste de la souscription, à l'engagement comme en
	 * trésorerie, sans le prorata du nombre de livraisons, que les parts arrondies d'un prix non divisible démentent.
	 *
	 * Une livraison est livrée comme dans `getDelivered()` : faite, à une date au plus tard le `$date`. Toute autre
	 * livraison reste, décalée ou non, sauf celle qui est annulée par un avoir facturé au plus tard le `$date`, dont
	 * la part est rendue au client, comme dans `getCanceled()`. Une livraison annulée sans avoir, ou par un avoir
	 * facturé après le `$date`, reste donc.
	 *
	 * Le hors taxe se tire des parts TTC de chaque taux, l'abonné étant un particulier dont la vente est toutes taxes
	 * comprises (étape `private` du client, `Pass.e.php`), au taux sous lequel la vente de souscription porte chaque
	 * produit (`PassLib::getProductVatRates()`), arrondi une fois par taux comme la ligne de ce taux dans la
	 * vente de souscription (`PassLib::buildSale()`). Le livré et le restant, arrondis chacun de leur côté, ne refont
	 * donc pas la vente au centime : 3,59 € et 3,58 € de courgettes pour une ligne de 7,18 €. La clôture lit l'une des
	 * deux parts et tient l'autre pour le complément du produit comptabilisé, jamais leur somme. Trois requêtes, quel que
	 * soit le nombre d'abonnements.
	 *
	 * @param list<int> $passIds
	 * @return array<int, array{deliveredTtc: float, delivered: array<string, float>, remaining: array<string, float>}>
	 *   Sous l'identifiant de l'abonnement, le TTC livré et le hors taxe livré et restant sous chaque taux, un taux
	 *   n'étant dans `remaining` que si une livraison qui reste le porte. Un abonnement sans livraison lue est absent.
	 */
	public static function getSharesAt(\structure\Structure $eStructure, array $passIds, string $date): array {

		if($passIds === []) {
			return [];
		}

		$cDelivery = Delivery::model()
			->select([
				'id', 'pass', 'position', 'date', 'status', 'sale',
				'passPrice' => new \Sql('m2.price', 'float'),
				'passDeliveries' => new \Sql('m2.deliveries', 'int'),
				'passHasVat' => new \Sql('m3.hasVat', 'bool'),
			])
			->join(Pass::model(), 'm2.id = m1.pass')
			->join(\selling\Sale::model(), 'm3.id = m2.sale')
			->where('m1.structure', $eStructure)
			->where('m1.pass', 'IN', $passIds)
			->or(
				fn() => $this->where('m1.status', '!=', Delivery::CANCELED),
				fn() => $this->where('m1.creditNote', NULL),
				fn() => $this->where('m1.creditNote', 'NOT IN', new \selling\SaleModel()
					->select('id')
					->whereStructure($eStructure)
					->whereInvoice('IN', new \selling\InvoiceModel()
						->select('id')
						->whereStructure($eStructure)
						->whereDate('<=', $date)
						->getSql('t'))
					->getSql()),
			)
			->getCollection();

		if($cDelivery->empty()) {
			return [];
		}

		$products = [];

		foreach(PassProduct::model()
			->select(['pass', 'unitPrice', 'number', 'vatRate'])
			->whereStructure($eStructure)
			->wherePass('IN', $passIds)
			->sort(['id' => SORT_ASC])
			->getCollection() as $ePassProduct) {
			$products[$ePassProduct['pass']['id']][] = $ePassProduct;
		}

		$saleIds = [];

		foreach($cDelivery as $eDelivery) {
			if($eDelivery['sale']->notEmpty()) {
				$saleIds[] = $eDelivery['sale']['id'];
			}
		}

		$prices = [];

		if($saleIds !== []) {

			foreach(\selling\Item::model()
				->select(['sale', 'price'])
				->whereStructure($eStructure)
				->whereSale('IN', $saleIds)
				->sort(['id' => SORT_ASC])
				->getCollection() as $eItem) {
				$prices[$eItem['sale']['id']][] = $eItem['price'];
			}

		}

		$sharesTtc = [];

		foreach($cDelivery as $eDelivery) {

			$passId = $eDelivery['pass']['id'];
			$cPassProduct = new \Collection($products[$passId] ?? []);

			$eDelivery['pass'] = new Pass([
				'id' => $passId,
				'price' => $eDelivery['passPrice'],
				'deliveries' => $eDelivery['passDeliveries'],
			]);

			$totals = PassLib::getTotals($eDelivery['pass'], $cPassProduct);
			$vatRates = PassLib::getProductVatRates($eDelivery['passHasVat'], $cPassProduct);

			$shares = self::getSharesFromPrices($eDelivery, $totals, $eDelivery['sale']->notEmpty() ? ($prices[$eDelivery['sale']['id']] ?? []) : []);

			$isDelivered = ($eDelivery['status'] === Delivery::DONE and $eDelivery['date'] !== NULL and $eDelivery['date'] <= $date);
			$part = $isDelivered ? 'delivered' : 'remaining';

			$sharesTtc[$passId] ??= ['delivered' => [], 'remaining' => []];

			foreach(array_values($shares) as $position => $share) {
				$rate = (string)$vatRates[$position];
				$sharesTtc[$passId][$part][$rate] = ($sharesTtc[$passId][$part][$rate] ?? 0.0) + $share;
			}

		}

		$sharesAt = [];

		foreach($sharesTtc as $passId => $parts) {

			$sharesAt[$passId] = ['deliveredTtc' => round(array_sum($parts['delivered']), 2)];

			foreach(['delivered', 'remaining'] as $part) {

				$sharesAt[$passId][$part] = [];

				foreach($parts[$part] as $rate => $ttc) {
					$sharesAt[$passId][$part][(string)$rate] = \util\AmountUi::fromIncluding(round($ttc, 2), (float)$rate);
				}

			}

		}

		return $sharesAt;

	}

	// Le montant de la vente de chaque livraison, `amount`, pour le panneau « Créer les ventes ».
	public static function fillAmounts(\Collection $cDelivery): void {

		foreach($cDelivery as $eDelivery) {

			$ePass = $eDelivery['pass'];
			$totals = PassLib::getTotals($ePass, $ePass['cPassProduct']);

			$eDelivery['amount'] = round(array_sum(self::getSharesSold($eDelivery, $totals)), 2);

		}

	}

	// Ce que l'avoir d'une livraison annulée rend au client (`PassLib::refund()`)
	public static function getAmount(Delivery $e): float {

		$e->expects(['pass']);

		self::fillRefunds(new \Collection([$e]));

		return $e['amount'];

	}

	/**
	 * Ce que l'avoir de chaque livraison porterait si elle était annulée, `amount`, pour le panneau « Annuler une
	 * livraison », et ce que la fiche dirait alors du client : `overpaid`, ce qu'il aurait réglé en trop, avoirs déjà faits
	 * compris, ou `remaining`, ce qu'il devrait encore, et `remainingBefore`, ce qu'il doit avant (`getAdvanceEffects()`).
	 */
	public static function fillRefunds(\Collection $cDelivery): void {

		$gaps = [];
		$advances = [];

		foreach($cDelivery as $eDelivery) {

			$ePass = $eDelivery['pass'];
			$gaps[$ePass['id']] ??= PassLib::getRefundGap($ePass);
			$advances[$ePass['id']] ??= PaymentLib::getAdvance($ePass);

			[$amount] = PassLib::getRefundNext($ePass, $eDelivery, $gaps[$ePass['id']]);

			$eDelivery->merge(['amount' => $amount] + self::getAdvanceEffects($advances[$ePass['id']], $amount));

		}

	}

	/**
	 * Ce que la fiche dirait d'un client d'avance `$advance` (`PaymentLib::getAdvance()`) une fois `$amount` rendu par avoir :
	 * ce qu'il aurait réglé en trop et ce qu'il devrait encore, chacun avec ce qu'elle en dit avant.
	 *
	 * @return array{overpaid: float, overpaidBefore: float, remaining: float, remainingBefore: float}
	 */
	private static function getAdvanceEffects(float $advance, float $amount): array {

		$advanceAfter = round($advance + $amount, 2);

		return [
			'overpaid' => max(0.0, $advanceAfter),
			'overpaidBefore' => max(0.0, $advance),
			'remaining' => max(0.0, -$advanceAfter),
			'remainingBefore' => max(0.0, -$advance),
		];

	}

	/**
	 * Ce qui empêche d'annuler chaque livraison à faire d'une date, `cancelRefusal` : `deposit`, un acompte facturé que la finale
	 * n'a pas repris, `terminal`, un paiement qui attend au TPE, ou `NULL`. L'envoi au TPE se lit en base : le prestataire répond
	 * une livraison à la fois, et l'annulation le relit (`cancelCollection()`).
	 */
	public static function fillCancelRefusals(\Collection $cDelivery): void {

		PassLib::fillDepositInvoiced($cDelivery, all: TRUE);

		$cSale = $cDelivery->getColumnCollection('pass')->getColumnCollection('sale', 'sale');
		$sales = \payment\TerminalLib::getSalesSent($cSale);

		// Une vente facturée peut attendre au TPE par sa facture, que la lecture groupée ne voit pas
		foreach($cSale->find(fn(\selling\Sale $e) => $e['invoice']->notEmpty()) as $eSale) {
			if(\payment\TerminalLib::isSentBySale($eSale)) {
				$sales[] = $eSale['id'];
			}
		}

		foreach($cDelivery as $eDelivery) {

			if($eDelivery['pass']->isDepositInvoiced()) {
				$eDelivery['cancelRefusal'] = 'deposit';
			} else if(in_array($eDelivery['pass']['sale']['id'], $sales, TRUE)) {
				$eDelivery['cancelRefusal'] = 'terminal';
			} else {
				$eDelivery['cancelRefusal'] = NULL;
			}

		}

	}

	/**
	 * Ce que `Pass::assertInvoice()` lit sur l'abonnement de chaque livraison refusée, comme sa fiche le pose : le panneau ne
	 * renvoie à « Facturer », qui reprend l'acompte, que s'il y est ouvert. Deux lectures pour toutes.
	 */
	public static function fillInvoiceable(\Collection $cDelivery): void {

		$cSale = $cDelivery->getColumnCollection('pass')->getColumnCollection('sale', 'sale');

		$refusals = PassLib::getInvoiceRefusals($cSale);
		$sales = \payment\TerminalLib::getSalesSent($cSale);

		foreach($cDelivery as $eDelivery) {

			$ePass = $eDelivery['pass'];

			// Sans facture, la pièce qui reçoit les règlements est la vente (`PassLib::fillPaymentElement()`)
			$ePass['sale']['isReaderSent'] = in_array($ePass['sale']['id'], $sales, TRUE);
			$ePass['ePaymentElement'] = $ePass['sale'];
			$ePass['invoiceRefusal'] = $refusals[$ePass['sale']['id']] ?? NULL;

		}

	}

	/**
	 * Ce qu'annuler ensemble les livraisons d'une date changerait (`cancelCollection()`) :
	 * - `creditNotes`, le nombre d'avoirs, `amount`, leur somme, et `invoices`, combien auront leur facture d'avoir ;
	 * - `overpaid`, ce que ces avoirs ajoutent au trop-perçu des clients, sans celui d'avant le geste ;
	 * - `less`, le reste de ces avoirs, que les clients devraient de moins, sans ceux que la structure ne fera pas payer ;
	 * - `wallet`, les livraisons réglées par la cagnotte, sans avoir, et `walletPaid`, l'un de leurs abonnements a déjà réglé
	 *   au-delà de ses livraisons faites, ce que l'annulation lui rend (`PassLib::refundWallet()`) ;
	 * - `canceled`, les abonnements dont c'était la dernière livraison, et `walletSales`, ceux que la cagnotte règle, dont la
	 *   vente s'annule alors, l'abonnement déjà résilié ou non (`cancel()`) ;
	 * - `sales`, les ventes déjà créées ;
	 * - `postponed`, les abonnements dont l'échéance encore due passe à la livraison suivante (`PaymentLib::followFirstDelivery()`) ;
	 * - `customers`, les clients, chacun une fois : tous (`all`), et ceux de chaque effet qui les nomme.
	 *
	 * Deux livraisons d'un même abonnement se lisent l'une après l'autre, chaque avoir changeant l'écart que lit le suivant
	 * (`PassLib::getRefundGap()`), et leur abonnement une seule fois. En cagnotte, le nombre de requêtes ne dépend pas de celui
	 * des livraisons ; les autres se chiffrent abonnement par abonnement, comme `fillRefunds()`.
	 *
	 * @return array{creditNotes: int, amount: float, invoices: int, overpaid: float, less: float, wallet: int, walletPaid: bool, canceled: int, walletSales: int, sales: int, postponed: int, customers: array<string, int>}
	 */
	public static function getCancelEffects(\Collection $cDelivery): array {

		$cPass = $cDelivery->getColumnCollection('pass', 'pass');
		$cDeliverySale = $cDelivery->find(fn(Delivery $e) => $e['pass']['offer']->isWallet() === FALSE, clone: FALSE);

		$creditNotes = 0;
		$invoices = 0;
		$gaps = [];
		$amounts = [];

		foreach($cDeliverySale as $eDelivery) {

			$ePass = $eDelivery['pass'];

			$gaps[$ePass['id']] ??= PassLib::getRefundGap($ePass);
			$amounts[$ePass['id']] ??= 0.0;

			[$amount, $gaps[$ePass['id']]] = PassLib::getRefundNext($ePass, $eDelivery, $gaps[$ePass['id']]);

			if($amount > 0.0) {
				$creditNotes++;
				$amounts[$ePass['id']] = round($amounts[$ePass['id']] + $amount, 2);

				if($ePass['sale']['invoice']->notEmpty()) {
					$invoices++;
				}

			}

		}

		$overpaid = 0.0;
		$less = 0.0;
		$cPassOverpaid = new \Collection();
		$cPassLess = new \Collection();
		$cPassOwing = new \Collection();

		foreach($amounts as $passId => $amount) {

			$ePass = $cPass[$passId];

			$effects = self::getAdvanceEffects(PaymentLib::getAdvance($ePass), $amount);

			$overpaidAdded = round($effects['overpaid'] - $effects['overpaidBefore'], 2);

			if($overpaidAdded > 0.0) {
				$overpaid += $overpaidAdded;
				$cPassOverpaid[$passId] = $ePass;
			}

			if($ePass->isNeverPaid() === FALSE) {

				$lessAdded = round($effects['remainingBefore'] - $effects['remaining'], 2);

				if($lessAdded > 0.0) {
					$less += $lessAdded;
					$cPassLess[$passId] = $ePass;
				}

				if($effects['remaining'] > 0.0) {
					$cPassOwing[$passId] = $ePass;
				}

			}

		}

		$dates = self::getFirstDatesLeft($cDelivery, $cPass);

		self::fillWalletRefundedByPasses($cDelivery);

		$cPassWallet = $cPass->find(fn(Pass $e) => $e['offer']->isWallet());
		$cPassLast = $cPass->find(fn(Pass $e) => array_key_exists($e['id'], $dates) === FALSE);
		$cPassPostponed = PaymentLib::getPostponed($cPassOwing, $dates);

		return [
			'creditNotes' => $creditNotes,
			'amount' => round(array_sum($amounts), 2),
			'invoices' => $invoices,
			'overpaid' => round($overpaid, 2),
			'less' => round($less, 2),
			'wallet' => $cDelivery->count() - $cDeliverySale->count(),
			'walletPaid' => $cPassWallet->contains(fn(Pass $e) => $e['walletRefunded'] > 0.0),
			'canceled' => $cPassLast->find(fn(Pass $e) => $e['canceledAt'] === NULL)->count(),
			'walletSales' => $cPassLast->find(fn(Pass $e) => $e['offer']->isWallet())->count(),
			'sales' => $cDelivery->find(fn(Delivery $e) => $e['sale']->notEmpty())->count(),
			'postponed' => $cPassPostponed->count(),
			'customers' => array_map(fn(\Collection $cPassCustomer) => $cPassCustomer->getColumnCollection('customer', 'customer')->count(), [
				'all' => $cPass,
				'overpaid' => $cPassOverpaid,
				'less' => $cPassLess,
				'wallet' => $cPassWallet,
				'postponed' => $cPassPostponed,
			]),
		];

	}

	/**
	 * La première livraison faite ou à faire de chaque abonnement sans celles de `$cDelivery`. Un abonnement qui n'en a pas
	 * d'autre est absent : les annuler le résilie (`isLastTaken()`).
	 *
	 * @return array<int, ?string>
	 */
	private static function getFirstDatesLeft(\Collection $cDelivery, \Collection $cPass): array {

		$cDeliveryLeft = Delivery::model()
			->select([
				'pass',
				'first' => new \Sql('MIN(date)'),
			])
			->wherePass('IN', $cPass)
			->whereId('NOT IN', $cDelivery)
			->whereStatus('IN', [Delivery::PLANNED, Delivery::DONE])
			->group('pass')
			->getCollection();

		$dates = [];

		foreach($cDeliveryLeft as $eDelivery) {
			$dates[$eDelivery['pass']['id']] = $eDelivery['first'];
		}

		return $dates;

	}

	/**
	 * Les avoirs de livraisons annulées, relus en base : leur nombre et leur somme, en positif.
	 *
	 * @return array{0: int, 1: float}
	 */
	public static function getCreditNotes(\Collection $cDelivery): array {

		if($cDelivery->empty()) {
			return [0, 0.0];
		}

		$cSale = Delivery::model()
			->select(['creditNote' => ['priceIncludingVat']])
			->whereId('IN', $cDelivery)
			->whereCreditNote('!=', NULL)
			->getCollection()
			->getColumnCollection('creditNote');

		return [$cSale->count(), round(-$cSale->sum('priceIncludingVat'), 2)];

	}

	// L'offre relue sous son verrou, avec ses dates fermées. Ses seules propriétés : lire aussi sa structure et son produit,
	// sans verrou, fixerait l'instantané de la transaction avant que l'appelant ait pris l'abonnement
	private static function lockOffer(Offer $e): Offer {

		return Offer::model()
			->select(OfferElement::getSelection())
			->whereId($e)
			->getForUpdate();

	}

	/**
	 * La livraison relue sous le verrou de son abonnement. L'état de l'abonnement est celui que lit ce verrou : la
	 * sélection de la livraison le relit sans verrou, dans l'instantané de la transaction, que fermer ou rouvrir une date
	 * fixe avant de prendre ses abonnements, et une résiliation validée entre les deux n'y serait pas.
	 */
	private static function lock(Delivery $e): Delivery {

		$ePassLocked = Pass::model()
			->select(['status', 'canceledAt'])
			->whereId($e['pass'])
			->getForUpdate();

		$eDelivery = Delivery::model()
			->select(Delivery::getSelection() + [
				'pass' => Pass::getSelection(),
			])
			->whereId($e)
			->getForUpdate();

		$eDelivery['pass']->merge($ePassLocked->extracts(['status', 'canceledAt']));

		return $eDelivery;

	}

	/**
	 * La livraison relue sous les verrous de « Marquer livrée » : la fiche du client avant l'abonnement, l'ordre du
	 * crédit de la cagnotte, que le débit de la part reprend (`\payment\WalletLib::create()`, `PassLib::debitWallet()`).
	 */
	private static function lockDone(Delivery $e): Delivery {

		if($e['pass']['offer']->isWallet()) {

			\selling\Customer::model()->lockForUpdate($e['pass']['customer']);

		}

		return self::lock($e);

	}

	private static function lockSale(\selling\Sale $eSale): \selling\Sale {

		return \selling\Sale::model()
			->select(\selling\Sale::getSelection())
			->whereId($eSale)
			->getForUpdate();

	}

	/**
	 * « Marquer livrée ». La vente de la livraison passe à Livré, ou naît livrée quand « Créer les ventes » ne l'a pas
	 * faite. Un nombre de livraisons prend la date du jour, et réglé en une fois, son échéance avec la première
	 * (`PaymentLib::followFirstDelivery()`). Sur une offre réglée par la cagnotte, la part des livraisons faites se débite
	 * (`PassLib::debitWallet()`). Rend FALSE quand la livraison n'est plus à faire, ou n'est plus à la date lue : décalée
	 * entre la lecture et le verrou, elle reviendrait à l'ancienne date, et son échéance resterait à la nouvelle.
	 */
	public static function done(Delivery $e): bool {

		$e->expects(['date', 'pass' => ['offer']]);

		$date = $e['pass']['offer']->isCount() ? \Clock::date() : $e['date'];

		// La vente se construit avant la transaction : un refus de son `build()` lève avant toute écriture
		$eSaleNew = $e['sale']->empty() ? self::buildSale($e, \selling\Sale::DELIVERED, $date) : new \selling\Sale();

		$isWallet = $e['pass']['offer']->isWallet();

		Pass::model()->beginTransaction();

			$eDelivery = self::lockDone($e);

			if(
				$eDelivery->acceptDone() === FALSE or
				$eDelivery['date'] !== $e['date']
			) {
				Pass::model()->commit();
				return FALSE;
			}

			// « Créer les ventes » a pu faire naître la vente entre la lecture et le verrou : la livraison passe alors par
			// elle, et celle construite avant le verrou ne s'écrit pas
			if($eDelivery['sale']->empty()) {

				\selling\SaleLib::create($eSaleNew);
				$eDelivery['sale'] = $eSaleNew;

			} else {

				$eSale = self::lockSale($eDelivery['sale']);

				if($eSale['deliveredAt'] !== $date) {
					$eSale['deliveredAt'] = $date;
					\selling\SaleLib::update($eSale, ['deliveredAt']);
				}

				\selling\SaleLib::updatePreparationStatus($eSale, \selling\Sale::DELIVERED);

			}

			$eDelivery->merge([
				'date' => $date,
				'status' => Delivery::DONE,
				'doneAt' => new \Sql('NOW()'),
				'doneBy' => \user\ConnectionLib::getOnline(),
			]);

			Delivery::model()
				->select(['date', 'status', 'doneAt', 'doneBy', 'sale'])
				->update($eDelivery);

			// Une offre à dates garde la sienne, seul un nombre de livraisons en prend une ici
			if($eDelivery['pass']['offer']->isCount()) {
				PaymentLib::followFirstDelivery($eDelivery['pass']);
			}

			PassLib::updateStatus($eDelivery['pass']);

			if($isWallet) {
				PassLib::debitWallet($eDelivery['pass']);
			}

		Pass::model()->commit();

		return TRUE;

	}

	/**
	 * « Marquer livrée » rejouable : TRUE quand la livraison est faite à la sortie, par ce geste ou avant lui. Un second
	 * toucher, une fiche ouverte dans deux onglets ou une réponse perdue puis rejouée retrouvent la livraison faite et
	 * n'écrivent rien. Quand `done()` refuse, `$e` reçoit l'état relu après lui : l'appelant choisit son refus sur cet
	 * état (`Delivery::getDoneRefusal()`), et une livraison annulée, faite ou décalée par un autre geste entre la lecture
	 * et le verrou ne se dit pas comme celle qu'il avait lue. Une annulée ne passe pas par `done()`, dont la vente se
	 * construirait pour rien : rien ne la rend de nouveau à livrer (`undo()` part d'une faite).
	 */
	public static function doneOnce(Delivery $e): bool {

		$e->expects(['status']);

		if($e['status'] === Delivery::DONE) {
			return TRUE;
		}

		if($e['status'] === Delivery::CANCELED) {
			return FALSE;
		}

		if(self::done($e)) {
			return TRUE;
		}

		$eDelivery = Delivery::model()
			->select(['status', 'date', 'sale'])
			->whereId($e)
			->get();

		$e->merge($eDelivery->extracts(['status', 'date', 'sale']));

		return ($e['status'] === Delivery::DONE);

	}

	/**
	 * « Annuler la livraison » : l'avoir de sa part, daté du jour (`PassLib::refund()`), puis la livraison annulée, sa
	 * vente avec elle, et le lien de paiement de la facture finale, ou de la vente qui n'en a pas, retiré s'il demande plus
	 * que ce qui reste dû. Sans avoir sur un abonnement réglé par la cagnotte, qui récupère ce qu'elle a réglé au-delà des
	 * livraisons faites (`PassLib::refundWallet()`).
	 *
	 * Verrous dans l'ordre de « Résilier » (`PassLib::cancel()`) : la fiche en cagnotte, l'abonnement, la livraison, puis
	 * la vente. Rend FALSE, le refus levé, quand la livraison n'est plus à annuler, n'est plus à la date lue ou qu'un paiement
	 * attend au TPE. Avec `$from`, l'état de la pastille touchée (`Delivery::getSaleStatus()`), aussi quand elle n'y est plus.
	 * L'appelant relit d'abord l'envoi chez le prestataire, hors de cette transaction
	 * (`\payment\TerminalLib::synchronizeBySale()`).
	 */
	public static function cancel(Delivery $e, ?string $from = NULL): bool {

		$e->expects(['date', 'pass']);

		// Le mode se lit sans verrou, il ne change plus une fois l'offre souscrite
		$ePassWallet = Pass::model()
			->select(['customer', 'offer' => ['paymentMode']])
			->whereId($e['pass'])
			->get();

		Pass::model()->beginTransaction();

			// La fiche avant l'abonnement, l'ordre du débit (`done()`) : le recrédit d'une livraison remise à livrer l'écrit
			if($ePassWallet['offer']->isWallet()) {

				\selling\Customer::model()->lockForUpdate($ePassWallet['customer']);

			}

			$eDelivery = self::lock($e);

			if($eDelivery->acceptCancel() === FALSE) {
				Pass::model()->commit();
				Delivery::fail($eDelivery->isFrozen() ? 'frozen' : 'cancel');
				return FALSE;
			}

			$eSale = self::lockSale($eDelivery['pass']['sale']);

			// L'état de sa vente se relit sous son verrou, comme dans `updateSaleStatus()`
			if($from !== NULL and $eDelivery['sale']->notEmpty()) {
				$eDelivery['sale'] = self::lockSale($eDelivery['sale']);
			}

			// Décalée ou passée à un autre état depuis la lecture, elle n'est plus celle que l'écran montrait
			if(
				$eDelivery['date'] !== $e['date'] or
				($from !== NULL and $eDelivery->getSaleStatus() !== $from)
			) {
				Pass::model()->commit();
				Delivery::fail('selection');
				return FALSE;
			}

			// La carte passée après l'annulation réglerait la finale au montant d'avant son avoir, ou en cagnotte la vente
			// que la dernière livraison annule
			if(PassLib::checkNotSentToTerminal($eSale) === FALSE) {
				Pass::model()->commit();
				return FALSE;
			}

			// Réglée par la cagnotte, la livraison n'a rien coûté avant d'être faite : ni avoir ni échéance, et elle sort
			// seulement du décompte des parts, comme à la résiliation (`PassLib::cancel()`)
			$isWallet = $eDelivery['pass']['offer']->isWallet();

			if($isWallet) {
				$eSaleCreditNote = new \selling\Sale();
			} else {
				$eSaleCreditNote = PassLib::refund($eDelivery['pass'], new \Collection([$eDelivery]), \Clock::date());
			}

			self::cancelPlanned($eDelivery, $eSaleCreditNote);

			// Plus rien à faire et rien de fait : l'abonnement est résilié, comme à la résiliation, et non terminé. Résilié
			// à une livraison à venir, il garde la date de sa résiliation
			$last = self::isLastTaken($eDelivery);

			if(
				$last and
				$eDelivery['pass']['canceledAt'] === NULL
			) {
				PassLib::updateCanceled($eDelivery['pass']);
			}

			PassLib::updateStatus($eDelivery['pass']);

			// L'argent suit la résiliation : en cagnotte, la souscription qui n'a rien vendu s'annule ; sinon, elle reste,
			// corrigée par l'avoir de la livraison
			if($isWallet) {

				if($last) {
					\selling\SaleLib::updatePreparationStatus($eSale, \selling\Sale::CANCELED);
				}

			} else {

				$eSaleDue = \selling\Sale::model()
					->select(['id', 'invoice', 'priceIncludingVat'])
					->whereId($eDelivery['pass']['sale'])
					->get();

				PaymentLib::followFirstDelivery($eDelivery['pass']);
				PaymentLib::truncate($eDelivery['pass'], PaymentLib::getDue($eDelivery['pass'], $eSaleDue));

				// Un lien créé avant l'avoir ferait payer la livraison annulée ; celui d'une échéance encore due reste
				\payment\LinkLib::deleteOverpaidByElement($eSaleDue['invoice']->notEmpty() ? $eSaleDue['invoice'] : $eSale);

			}

			// En cagnotte, ce qu'elle a réglé au-delà des livraisons faites revient (`PassLib::refundWallet()`), après
			// l'annulation de la vente, qui réécrirait l'état de règlement lu avant le recrédit
			if($isWallet) {
				PassLib::refundWallet($eDelivery['pass']);
			}

		Pass::model()->commit();

		return TRUE;

	}

	/**
	 * L'abonnement n'a aucune autre livraison à faire ni faite : annuler celle-ci (`cancel()`) le résilie et, réglé par la
	 * cagnotte, annule sa vente, ce que le panneau dit avant le geste.
	 */
	public static function isLastTaken(Delivery $e): bool {

		$e->expects(['pass']);

		return (
			Delivery::model()
				->wherePass($e['pass'])
				->whereId('!=', $e)
				->whereStatus('IN', [Delivery::PLANNED, Delivery::DONE])
				->exists() === FALSE
		);

	}

	/**
	 * Une livraison à faire annulée avec l'avoir qui rend sa part, vide quand la résiliation annule la vente de
	 * l'abonnement (`PassLib::cancel()`). Sa vente, née de « Créer les ventes », est annulée avec elle. Sous le verrou de
	 * l'abonnement.
	 */
	public static function cancelPlanned(Delivery $e, \selling\Sale $eSaleCreditNote): void {

		$e->merge([
			'status' => Delivery::CANCELED,
			'creditNote' => $eSaleCreditNote,
		]);

		Delivery::model()
			->select(['status', 'creditNote'])
			->update($e);

		if($e['sale']->notEmpty()) {
			\selling\SaleLib::updatePreparationStatus(self::lockSale($e['sale']), \selling\Sale::CANCELED);
		}

	}

	/**
	 * « Remettre à livrer ». La vente revient à Confirmé et garde ses lignes ; un nombre de livraisons perd sa date,
	 * que la prochaine « Marquer livrée » reposera, et réglé en une fois, l'échéance avec elle quand c'était la première
	 * (`PaymentLib::followFirstDelivery()`). En cagnotte, la part de la livraison revient à la cagnotte. Rend FALSE quand la
	 * livraison ne se remet plus à livrer, `$e` portant alors l'état relu sous le verrou.
	 */
	public static function undo(Delivery $e): bool {

		$e->expects(['pass' => ['offer']]);

		Pass::model()->beginTransaction();

			// Le verrou de l'offre d'abord, celui que prend la souscription (`PassLib::subscribe()`) : le carnet suivant
			// pris entre-temps se voit dans `renewed`
			$eOffer = self::lockOffer($e['pass']['offer']);

			// Puis la fiche, dans l'ordre de la souscription : la cagnotte que lit `Delivery::acceptUndoWallet()` ne se
			// désactive pas entre-temps (`\payment\WalletLib::disable()`)
			if($eOffer->isWallet()) {
				\selling\Customer::model()->lockForUpdate($e['pass']['customer']);
			}

			$eDelivery = self::lock($e);

			PassLib::fillRenew($eDelivery['pass']);

			if($eDelivery->acceptUndo() === FALSE) {

				Pass::model()->commit();

				// La page dit le refus d'après l'état relu (`Delivery::getUndoRefusal()`)
				$e->merge($eDelivery->extracts(['status', 'date', 'doneAt', 'sale', 'pass']));

				return FALSE;

			}

			if($eDelivery['sale']->notEmpty()) {
				\selling\SaleLib::updatePreparationStatus(self::lockSale($eDelivery['sale']), \selling\Sale::CONFIRMED);
			}

			$eDelivery->merge([
				'date' => $eDelivery['pass']['offer']->isCount() ? NULL : $eDelivery['date'],
				'status' => Delivery::PLANNED,
				'doneAt' => NULL,
				'doneBy' => new \user\User(),
			]);

			Delivery::model()
				->select(['date', 'status', 'doneAt', 'doneBy'])
				->update($eDelivery);

			// Comme `done()`, seul un nombre de livraisons perd une date ici
			if($eOffer->isCount()) {
				PaymentLib::followFirstDelivery($eDelivery['pass']);
			}

			PassLib::updateStatus($eDelivery['pass'], undo: TRUE);

			// En cagnotte, la part de la livraison revient tout de suite, et `done()` la redébite quand la livraison est
			// refaite : le réglé reste égal aux parts des livraisons faites
			if($eOffer->isWallet()) {
				PassLib::refundWallet($eDelivery['pass']);
			}

		Pass::model()->commit();

		return TRUE;

	}

	/**
	 * « Remettre à livrer » rejouable, comme `doneOnce()` : TRUE quand la livraison est à livrer à la sortie, par ce geste
	 * ou avant lui. Remise à livrer par un autre geste entre la lecture et le verrou, elle ne s'écrit pas deux fois.
	 */
	public static function undoOnce(Delivery $e): bool {

		$e->expects(['status']);

		if($e['status'] === Delivery::PLANNED) {
			return TRUE;
		}

		// Refusée, la livraison porte l'état relu sous le verrou
		return (self::undo($e) or $e['status'] === Delivery::PLANNED);

	}

	/**
	 * « Décaler une livraison ». La date d'origine reste dans `dateInitial`, et la vente suit sa livraison tant
	 * qu'elle n'est pas livrée. Une livraison qu'une fermeture avait reportée ne revient plus quand on rouvre la date :
	 * on l'a placée soi-même. Rend FALSE quand la livraison n'est plus à faire, que la date a été fermée entre-temps,
	 * qu'une autre livraison de l'abonné vient de la prendre sur un rythme (`getMoveDates()`), ou qu'elle ferait atteindre à
	 * la livraison le début d'un abonnement pris entre-temps (`isReachingNext()`).
	 */
	public static function move(Delivery $e): bool {

		$e->expects(['date', 'pass' => ['offer']]);

		Pass::model()->beginTransaction();

			$eOffer = self::lockOffer($e['pass']['offer']);
			$eDelivery = self::lock($e);

			$cPass = new \Collection([$eDelivery['pass']]);
			$nextStarts = PassLib::getNextStarts($cPass);
			$taken = $eOffer->isRhythm() ? (self::getTakenDates($cPass)[$eDelivery['pass']['id']] ?? []) : [];

			if(
				$eDelivery->acceptMove() === FALSE or
				$eOffer->isClosedDate($e['date']) or
				($e['date'] !== $eDelivery['date'] and in_array($e['date'], $taken, TRUE)) or
				self::isReachingNext($eDelivery['date'], $e['date'], $nextStarts[$eDelivery['pass']['id']] ?? NULL)
			) {
				Pass::model()->commit();
				return FALSE;
			}

			self::moveLocked($eDelivery, $e['date'], NULL);

			PaymentLib::followFirstDelivery($eDelivery['pass']);

		Pass::model()->commit();

		return TRUE;

	}

	/**
	 * Corriger la date d'une livraison faite, quand « Marquer livrée » ne l'a pas datée du jour de la remise. Sa vente
	 * prend la même date. L'ancienne date et la nouvelle se relisent sous le verrou : ni l'une ni l'autre dans un
	 * exercice clos. Rend FALSE quand la livraison ne peut plus être redatée.
	 */
	public static function updateDate(Delivery $e): bool {

		$e->expects(['date', 'pass' => ['offer']]);

		Pass::model()->beginTransaction();

			// Le verrou de l'offre d'abord, comme `undo()`, dont la règle s'applique : le carnet suivant pris entre-temps se
			// voit dans `renewed`
			self::lockOffer($e['pass']['offer']);

			$eDelivery = self::lock($e);

			PassLib::fillRenew($eDelivery['pass']);

			if(
				$eDelivery->acceptUpdateDate() === FALSE or
				self::isDeliveredDate($eDelivery['pass'], $e['date']) === FALSE or
				self::isFrozen($eDelivery['structure'], $e['date'])
			) {
				Pass::model()->commit();
				return FALSE;
			}

			if($eDelivery['date'] !== $e['date']) {

				self::moveLocked($eDelivery, $e['date'], $eDelivery['dateClosed']);

				PaymentLib::followFirstDelivery($eDelivery['pass']);

			}

		Pass::model()->commit();

		return TRUE;

	}

	/**
	 * « Créer les ventes du <date> » : une vente confirmée par livraison à faire qui n'en a pas. Une livraison déjà
	 * pourvue sous le verrou est passée, ce qui rend le geste rejouable sans doublon. Rend le nombre de ventes créées.
	 */
	public static function createSales(\structure\Structure $eStructure, string $date, \Collection $cDeliverySkipped = new \Collection()): int {

		$cDelivery = self::getByDate($eStructure, $date)->find(fn(Delivery $e) => $e->acceptCreateSale());

		$created = 0;

		foreach($cDelivery as $eDelivery) {

			if($eDelivery->isCustomerInactive()) {
				$cDeliverySkipped[$eDelivery['id']] = $eDelivery;
				continue;
			}

			try {
				$eSale = self::buildSale($eDelivery, \selling\Sale::CONFIRMED, $date);
			} catch(\FailAction $action) {

				if(self::isInactiveRefusal($action) === FALSE) {
					throw $action;
				}

				$cDeliverySkipped[$eDelivery['id']] = $eDelivery;
				continue;

			}

			Pass::model()->beginTransaction();

				$eDeliveryLocked = self::lock($eDelivery);

				if(
					$eDeliveryLocked->acceptCreateSale() and
					$eDeliveryLocked['date'] === $date
				) {

					self::attachSale($eDeliveryLocked, $eSale);
					$created++;

				}

			Pass::model()->commit();

		}

		return $created;

	}

	// Le client vient d'être désactivé : `buildSale()` le refuse avant toute écriture
	private static function isInactiveRefusal(\FailAction $action): bool {
		return $action->getFailWatch()->has('Sale::customer.required');
	}

	// La vente d'une livraison nait avec elle, sous le verrou de l'appelant (`lock()`)
	private static function attachSale(Delivery $e, \selling\Sale $eSale): void {

		\selling\SaleLib::create($eSale);

		$e['sale'] = $eSale;

		Delivery::model()
			->select(['sale'])
			->update($e);

	}

	/**
	 * Passe ces livraisons à Livré, à Préparé ou à Confirmé, chacune dans sa transaction, comme la liste des ventes
	 * (`\selling\SaleLib::updatePreparationStatusCollection()`). Une livraison qu'une autre main a changée depuis la lecture, ou
	 * dont le client vient d'être désactivé, s'ajoute à `$cDeliverySkipped` et les autres passent. À Confirmé, une livrée revient
	 * par `undo()`.
	 */
	public static function updateStatusCollection(\Collection $cDelivery, string $status, \Collection $cDeliverySkipped): void {

		foreach($cDelivery as $eDelivery) {

			try {

				if($status === \selling\Sale::DELIVERED) {
					$isUpdated = self::done($eDelivery);
				} else if($eDelivery['status'] === Delivery::DONE) {
					$isUpdated = self::undo($eDelivery);
				} else {
					$isUpdated = self::updateSaleStatus($eDelivery, $status);
				}

			} catch(\FailAction $action) {

				if(self::isInactiveRefusal($action) === FALSE) {
					throw $action;
				}

				$isUpdated = FALSE;

			}

			if($isUpdated === FALSE) {
				$cDeliverySkipped[$eDelivery['id']] = $eDelivery;
			}

		}

	}

	/**
	 * Annule ces livraisons de l'état `$from`, chacune dans sa transaction (`cancel()`), et passe à la suivante quand l'une se
	 * refuse. Celle qui a changé depuis la lecture s'ajoute à `$cDeliverySkipped`. Celle qu'un paiement au TPE retient, relu chez le
	 * prestataire hors de cette transaction, ou dont l'avoir ou sa facture se refuse, s'ajoute à `$cDeliveryFailed`, son refus dans
	 * `cancelFails` (`FailWatch::get()`). Une erreur imprévue arrête le geste, et celles déjà annulées le restent.
	 */
	public static function cancelCollection(\Collection $cDelivery, string $from, \Collection $cDeliverySkipped, \Collection $cDeliveryFailed): void {

		foreach($cDelivery as $eDelivery) {

			try {
				self::cancelOrFail($eDelivery, $from);
			} catch(\FailAction $action) {

				$fw = $action->getFailWatch();

				if(self::isChangedRefusal($fw)) {
					$cDeliverySkipped[$eDelivery['id']] = $eDelivery;
				} else {
					// Une copie : gardée ouverte, la surveillance compterait aussi les refus des livraisons suivantes
					$eDelivery['cancelFails'] = $fw->get();
					$cDeliveryFailed[$eDelivery['id']] = $eDelivery;
				}

			}

		}

	}

	// Une livraison de `cancelCollection()`. Son refus se lève sa transaction défaite : laissée ouverte, elle retiendrait celles des
	// livraisons suivantes sans jamais les valider
	private static function cancelOrFail(Delivery $e, string $from): void {

		$fw = new \FailWatch();

		try {

			// Une carte encaissée que cette relecture n'a pas pu enregistrer retient sa livraison, comme « Annuler la livraison »
			\payment\TerminalLib::synchronizeBySale($e['pass']['sale']);
			$fw->validate();

			if(self::cancel($e, $from) === FALSE) {
				$fw->validate();
			}

		} catch(\FailAction $action) {

			Pass::model()->rollBack();

			throw $action;

		}

	}

	// La livraison ou son abonnement n'est plus tel que l'écran le montrait (`cancel()`)
	private static function isChangedRefusal(\FailWatch $fw): bool {
		return ($fw->has('Delivery::selection') or $fw->has('Delivery::cancel') or $fw->has('Delivery::frozen'));
	}

	/**
	 * « Préparé » ou « Confirmé » une livraison à faire, par l'état de sa vente. Préparée, celle qui n'en a pas encore la reçoit,
	 * déjà préparée ; de retour à Confirmé, elle la garde. Rend FALSE quand la livraison n'est plus à faire, n'est plus à la date
	 * lue, ou que sa vente n'est plus dans l'état d'où elle part : rejouer le geste ne crée aucune seconde vente.
	 */
	public static function updateSaleStatus(Delivery $e, string $status): bool {

		$e->expects(['date', 'sale']);

		// Construite avant la transaction : un refus de son `build()` lève avant toute écriture
		$eSaleNew = ($status === \selling\Sale::PREPARED and $e['sale']->empty()) ?
			self::buildSale($e, $status, $e['date']) :
			new \selling\Sale();

		Pass::model()->beginTransaction();

			$eDelivery = self::lock($e);

			// L'état de la vente se relit sous son verrou, la liste des ventes le changeant sans prendre celui de la livraison
			if($eDelivery['sale']->notEmpty()) {
				$eDelivery['sale'] = self::lockSale($eDelivery['sale']);
			}

			$accepted = (
				$eDelivery['date'] === $e['date'] and
				$eDelivery->acceptSaleStatus($status)
			);

			if($accepted) {

				if($eDelivery['sale']->empty()) {
					self::attachSale($eDelivery, $eSaleNew);
				} else {

					$accepted = match($status) {
						\selling\Sale::PREPARED => $eDelivery['sale']->acceptStatusPrepared(),
						\selling\Sale::CONFIRMED => $eDelivery['sale']->acceptStatusConfirmed(),
					};

					if($accepted) {
						\selling\SaleLib::updatePreparationStatus($eDelivery['sale'], $status);
					}

				}

			}

		Pass::model()->commit();

		return $accepted;

	}

	/**
	 * « Fermer le <date> » pour les offres `$cOffer`, d'une même structure : chaque livraison à faire de la date passe
	 * à sa date d'arrivée (`getTarget()`), garde sa date d'origine `dateInitial` et retient la date fermée dans
	 * `dateClosed`, et sa vente la suit. Les livraisons faites restent, comme celles d'un abonnement résilié. Une transaction pour toutes les offres : le
	 * geste se fait en entier ou pas du tout. Rend FALSE, l'erreur posée, quand une offre a déjà fermé la date ou ne
	 * peut plus la fermer ; lève l'échec (`FailAction`) quand une livraison n'a plus de date où passer, après avoir
	 * défait les reports déjà écrits.
	 */
	public static function closeDate(\Collection $cOffer, string $date): bool {

		$cOffer->sort(['id' => SORT_ASC]);

		Pass::model()->beginTransaction();

			$cOfferLocked = new \Collection();

			// Toutes les offres se prennent avant la première lecture sans verrou, qui fixe l'instantané : la livraison d'un
			// abonné ajouté pendant l'attente de l'offre suivante n'y serait pas, et resterait sur la date fermée
			foreach($cOffer as $eOffer) {
				$cOfferLocked[$eOffer['id']] = self::lockOffer($eOffer);
			}

			foreach($cOfferLocked as $eOfferLocked) {

				// Rien n'est encore écrit : la transaction se referme sans défaire celle de l'appelant
				if($eOfferLocked->isClosedDate($date)) {
					Pass::model()->commit();
					Offer::fail('closedDates.closed');
					return FALSE;
				}

				if($eOfferLocked->acceptCloseDate() === FALSE) {
					Pass::model()->commit();
					Offer::fail('closedDates.refused');
					return FALSE;
				}

				if(array_key_exists($date, OfferLib::getClosable($eOfferLocked)) === FALSE) {
					Pass::model()->commit();
					Offer::fail('closedDates.next', ['date' => $date]);
					return FALSE;
				}

			}

			$cDelivery = Delivery::model()
				->select(['id', 'pass'])
				->join(Pass::model(), 'm1.pass = m2.id')
				->where('m1.structure', $cOffer->first()['structure'])
				->where('m1.date', $date)
				->where('m1.status', Delivery::PLANNED)
				->where('m2.offer', 'IN', $cOffer)
				->sort(['m1.pass' => SORT_ASC, 'm1.id' => SORT_ASC])
				->getCollection();

			$cPassMoved = new \Collection();

			foreach($cDelivery as $eDelivery) {

				$eDeliveryLocked = self::lock($eDelivery);

				// Livrée ou décalée entre la lecture et le verrou, elle n'est plus de la date. Résilié, l'abonnement a réglé
				// son compte sur ses livraisons restantes (`Delivery::acceptMove()`) : elles restent où elles sont
				if(
					$eDeliveryLocked->acceptMove() === FALSE or
					$eDeliveryLocked['date'] !== $date
				) {
					continue;
				}

				$eDeliveryLocked['pass']['offer'] = $cOfferLocked[$eDeliveryLocked['pass']['offer']['id']];

				// Les dates prises relues sous le verrou de l'abonnement comptent ses livraisons déjà reportées par cette fermeture
				$taken = self::getTakenDates(new \Collection([$eDeliveryLocked['pass']]))[$eDeliveryLocked['pass']['id']] ?? [];
				$dateTarget = self::getTarget($eDeliveryLocked, $date, $taken);

				// Des livraisons sont déjà reportées : tout le geste se défait, et le refus remonte par la chaîne d'erreur
				if($dateTarget === NULL) {
					$fw = new \FailWatch();
					Offer::fail('closedDates.next', ['date' => $date]);
					$fw->validate(onKo: fn() => Pass::model()->rollBack());
				}

				self::moveLocked($eDeliveryLocked, $dateTarget, $date);

				$cPassMoved[$eDeliveryLocked['pass']['id']] = $eDeliveryLocked['pass'];

			}

			PaymentLib::followFirstDeliveries($cPassMoved);

			foreach($cOfferLocked as $eOfferLocked) {

				$closedDates = $eOfferLocked->getClosedDates();
				$closedDates[] = $date;
				sort($closedDates);

				$eOfferLocked['closedDates'] = $closedDates;

				OfferLib::update($eOfferLocked, ['closedDates']);

			}

		Pass::model()->commit();

		return TRUE;

	}

	/**
	 * « Rouvrir » la date fermée `$date` d'une offre : les livraisons à faire qu'elle avait reportées y reviennent,
	 * avec leur vente ; une livraison faite entre-temps, ou dont l'abonnement a été résilié, reste où elle est, et plus
	 * aucune ne retient la date. Rend FALSE et dit le refus, sans rien écrire, quand la date n'est plus fermée ou que les
	 * dates de l'offre ne changent plus.
	 */
	public static function reopenDate(Offer $e, string $date): bool {

		Pass::model()->beginTransaction();

			$eOffer = self::lockOffer($e);

			if($eOffer->acceptCloseDate() === FALSE) {
				Pass::model()->commit();
				Offer::fail('closedDates.refused');
				return FALSE;
			}

			if($eOffer->acceptReopenDate($date) === FALSE) {
				Pass::model()->commit();
				Offer::fail('closedDates.reopen');
				return FALSE;
			}

			$cDelivery = Delivery::model()
				->select(['id', 'pass'])
				->join(Pass::model(), 'm1.pass = m2.id')
				->where('m1.structure', $eOffer['structure'])
				->where('m1.dateClosed', $date)
				->where('m2.offer', $eOffer)
				->sort(['m1.pass' => SORT_ASC, 'm1.id' => SORT_ASC])
				->getCollection();

			$cPassMoved = new \Collection();

			foreach($cDelivery as $eDelivery) {

				$eDeliveryLocked = self::lock($eDelivery);

				if($eDeliveryLocked['dateClosed'] !== $date) {
					continue;
				}

				// Comme à la fermeture, une livraison d'un abonnement résilié ne revient pas
				if($eDeliveryLocked->acceptMove()) {

					self::moveLocked($eDeliveryLocked, $date, NULL);

					$cPassMoved[$eDeliveryLocked['pass']['id']] = $eDeliveryLocked['pass'];

				} else {

					$eDeliveryLocked['dateClosed'] = NULL;

					Delivery::model()
						->select(['dateClosed'])
						->update($eDeliveryLocked);

				}

			}

			PaymentLib::followFirstDeliveries($cPassMoved);

			$closedDates = array_values(array_diff($eOffer->getClosedDates(), [$date]));
			$eOffer['closedDates'] = ($closedDates === []) ? NULL : $closedDates;

			OfferLib::update($eOffer, ['closedDates']);

		Pass::model()->commit();

		return TRUE;

	}

	// Une livraison relue sous verrou passe à `$date`, sa vente avec elle, et retient la date fermée `$dateClosed` qu'elle quitte.
	// L'appelant fait suivre l'échéance de l'abonnement, une fois pour tous ceux qu'il déplace
	// (`PaymentLib::followFirstDeliveries()`).
	private static function moveLocked(Delivery $eDelivery, string $date, ?string $dateClosed): void {

		$eDelivery['date'] = $date;
		$eDelivery['dateClosed'] = $dateClosed;

		Delivery::model()
			->select(['date', 'dateClosed'])
			->update($eDelivery);

		if($eDelivery['sale']->notEmpty()) {

			$eSale = self::lockSale($eDelivery['sale']);
			$eSale['deliveredAt'] = $date;

			\selling\SaleLib::update($eSale, ['deliveredAt']);

		}

	}

}
?>
