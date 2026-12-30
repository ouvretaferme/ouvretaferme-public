<?php
namespace amap;

/**
 * Ce que contient le panier d'une formule à une date, écrit par le producteur qui tient la date et lu
 * par l'adhérent sur sa carte, puis par le collectif sur la feuille de distribution.
 *
 * Une ligne n'existe que si un contenu est écrit : un champ vidé la retire, et l'adhérent ne lit que
 * ce qui est écrit. Seules les formules d'un panier de saison en portent : une commande par date dit
 * déjà ce qu'elle apporte, produit par produit.
 *
 * Une ligne n'a ni `structure` ni `status` : la borne multi-tenant passe par la formule, dont le
 * contrat pointe le rattachement, et toutes les lectures d'ici partent d'un rattachement ou d'une
 * distribution déjà bornés par la page.
 */
class DistributionContentLib extends DistributionContentCrud {

	public static function getPropertiesCreate(?string $origin = NULL): array {
		return ['content'];
	}

	public static function getPropertiesUpdate(?string $origin = NULL): array {
		return ['content'];
	}

	/**
	 * Sur chaque distribution que le producteur tient, ce que le pli lit de son contenu :
	 * - `cContractProductContent`, les formules de ses paniers de saison à servir ce jour-là
	 *   (`getByDistributions()`), indexées par identifiant et rangées comme leur contrat, chacune avec
	 *   `contentWritable`, si son contenu s'écrit : celui d'une formule simple, et celui d'une formule
	 *   composée que rien ne couvre quand le producteur n'a aucun produit à y mettre. Le contenu d'une
	 *   autre formule composée est sa composition ;
	 * - `cProductWithoutComposition`, les produits composés de ces formules qui attendent leur
	 *   composition ce jour-là (`\selling\SaleLib::getHasIngredientsByDates()`) ;
	 * - `cDistributionContent`, le contenu écrit, indexé par formule, celui d'une formule composée
	 *   compris : l'adhérent le lit tant que la composition manque ;
	 * - `contentContracts`, le nombre de contrats de ces formules : à plus d'un, le panneau nomme le
	 *   contrat sous la formule, deux contrats pouvant reprendre le même produit ;
	 * - `contentWritable`, si le contenu de l'une des formules s'écrit ;
	 * - `contentUnwritten`, le nombre de ces formules sans contenu écrit ;
	 * - `contentWritten`, le nombre de formules que l'adhérent lit, ou lira à `contentReadFrom` : un
	 *   contenu écrit, ou une composition qui couvre la date ;
	 * - `contentReadFrom`, le jour à partir duquel l'adhérent le lit, tant qu'il est à venir : nul
	 *   une fois ce jour venu, ou quand le producteur n'a pas réglé de délai et que le contenu se lit
	 *   dès qu'il est écrit ;
	 * - `contentState`, ce que la bande du pli en dit (`DistributionContent::TO_ANNOUNCE`, `WRITTEN`
	 *   ou `ANNOUNCED`), nul sur une date qu'aucun panier de saison ne couvre. Une date reste à
	 *   annoncer tant qu'il manque un contenu à écrire ou une composition ; le texte d'une formule qui
	 *   attend sa composition n'y compte pas.
	 *
	 * Le nombre de requêtes ne dépend pas de celui des dates.
	 */
	public static function fillByProducer(Producer $eProducer, \Collection $cDistribution): void {

		$eProducer->expects(['contentAnnouncedDays']);

		$ccContractProduct = self::getByDistributions($eProducer, $cDistribution);

		$cContractProduct = new \Collection();

		foreach($ccContractProduct as $cContractProductDate) {
			$cContractProduct->mergeCollection($cContractProductDate, reindex: FALSE);
		}

		$cDistributionContent = ($cContractProduct->empty() or $cDistribution->empty()) ? new \Collection() : DistributionContent::model()
			->select(DistributionContent::getSelection())
			->whereDistribution('IN', $cDistribution)
			->whereContractProduct('IN', $cContractProduct)
			->getCollection();

		$ingredients = \selling\SaleLib::getHasIngredientsByDates(
			$cContractProduct->getColumnCollection('product')->find(fn(\product\Product $eProduct) => $eProduct->isComposed()),
			array_unique($cDistribution->makeArray(fn(Distribution $eDistribution) => $eDistribution['shopDate']['deliveryDate']))
		);

		$composable = self::getComposable($eProducer, $cContractProduct, $ingredients);

		foreach($cDistribution as $eDistribution) {

			$deliveryDate = $eDistribution['shopDate']['deliveryDate'];

			$eDistribution['cContractProductContent'] = $ccContractProduct[$eDistribution['id']];

			$eDistribution['cProductWithoutComposition'] = new \Collection();

			foreach($eDistribution['cContractProductContent'] as $eContractProduct) {

				$eProduct = $eContractProduct['product'];

				$uncovered = ($eProduct->isComposed() and $ingredients[$eProduct['id']][$deliveryDate] === FALSE);

				$eContractProduct['contentWritable'] = (
					$eProduct->isComposed() === FALSE or
					($uncovered and $composable[$eProduct['id']] === FALSE)
				);

				if($uncovered and $composable[$eProduct['id']]) {
					$eDistribution['cProductWithoutComposition'][$eProduct['id']] = $eProduct;
				}

			}

			$eDistribution['cDistributionContent'] = new \Collection();

			$eDistribution['contentContracts'] = count(array_unique($eDistribution['cContractProductContent']->getColumnCollection('contract')->getIds()));

			$eDistribution['contentWritable'] = $eDistribution['cContractProductContent']->contains(fn(ContractProduct $eContractProduct) => $eContractProduct['contentWritable']);

			$eDistribution['contentReadFrom'] = NULL;

			if($eProducer['contentAnnouncedDays'] !== NULL) {

				$readFrom = new \DateTimeImmutable($deliveryDate)->modify('-'.$eProducer['contentAnnouncedDays'].' days')->format('Y-m-d');

				if($readFrom > \Clock::date()) {
					$eDistribution['contentReadFrom'] = $readFrom;
				}

			}

		}

		// La pile vient de la page sans clé imposée : les dates se retrouvent ici par leur identifiant.
		$distributions = [];

		foreach($cDistribution as $eDistribution) {
			$distributions[$eDistribution['id']] = $eDistribution;
		}

		foreach($cDistributionContent as $eDistributionContent) {

			$eDistribution = $distributions[$eDistributionContent['distribution']['id']];

			// Une formule dont le contrat ne couvre plus la date garde sa ligne sans qu'elle se lise : le
			// contrat a été raccourci après coup, et la date n'est plus servie par lui.
			if($eDistribution['cContractProductContent']->offsetExists($eDistributionContent['contractProduct']['id'])) {
				$eDistribution['cDistributionContent'][$eDistributionContent['contractProduct']['id']] = $eDistributionContent;
			}

		}

		foreach($cDistribution as $eDistribution) {

			$cDistributionContentDate = $eDistribution['cDistributionContent'];

			$eDistribution['contentUnwritten'] = $eDistribution['cContractProductContent']->find(fn(ContractProduct $eContractProduct) => (
				$eContractProduct['contentWritable'] and
				$cDistributionContentDate->offsetExists($eContractProduct['id']) === FALSE
			))->count();

			$cProductWithoutComposition = $eDistribution['cProductWithoutComposition'];

			$eDistribution['contentWritten'] = $eDistribution['cContractProductContent']->find(fn(ContractProduct $eContractProduct) => (
				($eContractProduct['contentWritable'] === FALSE or $cDistributionContentDate->offsetExists($eContractProduct['id'])) and
				$cProductWithoutComposition->offsetExists($eContractProduct['product']['id']) === FALSE
			))->count();

			if($eDistribution['cContractProductContent']->empty()) {
				$eDistribution['contentState'] = NULL;
			} else if($eDistribution['contentUnwritten'] > 0 or $eDistribution['cProductWithoutComposition']->notEmpty()) {
				$eDistribution['contentState'] = DistributionContent::TO_ANNOUNCE;
			} else if($eDistribution['contentReadFrom'] !== NULL) {
				$eDistribution['contentState'] = DistributionContent::WRITTEN;
			} else {
				$eDistribution['contentState'] = DistributionContent::ANNOUNCED;
			}

		}

	}

	/**
	 * Les produits composés de ces formules, avec s'il existe un produit à y mettre : ceux que le formulaire de
	 * composition propose (`\selling\SaleLib::getForSale()`), selon que le panier se vend aux particuliers ou aux
	 * professionnels. La question ne se pose qu'à un produit auquel il manque une composition.
	 *
	 * @return array<int, bool> indexé par produit, vrai quand rien ne lui manque
	 */
	private static function getComposable(Producer $eProducer, \Collection $cContractProduct, array $ingredients): array {

		$composable = [];
		$types = [];

		foreach($cContractProduct as $eContractProduct) {

			$eProduct = $eContractProduct['product'];

			if($eProduct->isComposed() === FALSE) {
				continue;
			}

			if(in_array(FALSE, $ingredients[$eProduct['id']], TRUE) === FALSE) {
				$composable[$eProduct['id']] = TRUE;
				continue;
			}

			$type = $eProduct['private'] ? \selling\Sale::PRIVATE : \selling\Sale::PRO;

			$types[$type] ??= \selling\SaleLib::getForSale(new \selling\Sale([
				'structure' => $eProducer['producer'],
				'profile' => \selling\Sale::COMPOSITION,
				'type' => $type
			]), excludeComposition: TRUE)->notEmpty();

			$composable[$eProduct['id']] = $types[$type];

		}

		return $composable;

	}

	/**
	 * Ce dont le panneau part, sur une date déjà passée par `fillByProducer()` :
	 * - `eDistributionPrevious`, la dernière date d'avant où l'une des formules à écrire a un
	 *   contenu, vide s'il n'y en a pas, et c'est elle que « Repartir du » nomme ;
	 * - sur chaque formule à écrire, `eDistributionContentDraft`, le contenu qui remplit son champ :
	 *   celui de la date, à défaut celui de la date d'avant, vide sinon. `$fromPrevious` saute le
	 *   premier, c'est le geste « Repartir du » ;
	 * - sur le produit de chaque autre formule, la composition de la date (`cItemIngredient`) et
	 *   sa visibilité, celle que le producteur lit même cachée à ses adhérents ;
	 * - `cContractProductPanel`, les formules que le panneau liste : chacune à écrire a son champ, les
	 *   autres ne se répètent pas d'un contrat à l'autre (`getDistinct()`).
	 *
	 * Une date annulée ne compte pas : son contenu n'a été lu par personne.
	 */
	public static function fillDraft(Distribution $eDistribution, bool $fromPrevious): void {

		$eDistribution->expects(['shopDate' => ['deliveryDate'], 'cContractProductContent']);

		$deliveryDate = $eDistribution['shopDate']['deliveryDate'];

		// Sans clone : le brouillon et le partage se posent sur les formules de la date, que le panneau parcourt.
		$cContractProductComposition = $eDistribution['cContractProductContent']->find(fn(ContractProduct $eContractProduct) => $eContractProduct['contentWritable'] === FALSE, clone: FALSE);
		$cContractProductWritable = $eDistribution['cContractProductContent']->find(fn(ContractProduct $eContractProduct) => $eContractProduct['contentWritable'], clone: FALSE);

		$cDistributionContent = $cContractProductWritable->empty() ? new \Collection() : DistributionContent::model()
			->select([
				'contractProduct', 'content',
				'distribution' => ['status', 'shopDate' => ['deliveryDate']]
			])
			->whereContractProduct('IN', $cContractProductWritable)
			->whereDistribution('!=', $eDistribution)
			->getCollection();

		$eDistributionPrevious = new Distribution();

		foreach($cDistributionContent as $eDistributionContent) {

			$eDistributionContentDate = $eDistributionContent['distribution'];

			if(
				$eDistributionContentDate['status'] === Distribution::ACTIVE and
				$eDistributionContentDate['shopDate']['deliveryDate'] < $deliveryDate and
				($eDistributionPrevious->empty() or $eDistributionContentDate['shopDate']['deliveryDate'] > $eDistributionPrevious['shopDate']['deliveryDate'])
			) {
				$eDistributionPrevious = $eDistributionContentDate;
			}

		}

		$eDistribution['eDistributionPrevious'] = $eDistributionPrevious;

		$cDistributionContentPrevious = new \Collection();

		if($eDistributionPrevious->notEmpty()) {

			foreach($cDistributionContent as $eDistributionContent) {
				if($eDistributionContent['distribution']->is($eDistributionPrevious)) {
					$cDistributionContentPrevious[$eDistributionContent['contractProduct']['id']] = $eDistributionContent;
				}
			}

			DistributionLib::fillWithYear(new \Collection([$eDistributionPrevious['id'] => $eDistributionPrevious]));

		}

		foreach($cContractProductWritable as $contractProductId => $eContractProduct) {

			if($fromPrevious === FALSE and $eDistribution['cDistributionContent']->offsetExists($contractProductId)) {
				$eContractProduct['eDistributionContentDraft'] = $eDistribution['cDistributionContent'][$contractProductId];
			} else if($cDistributionContentPrevious->offsetExists($contractProductId)) {
				$eContractProduct['eDistributionContentDraft'] = $cDistributionContentPrevious[$contractProductId];
			} else {
				$eContractProduct['eDistributionContentDraft'] = new DistributionContent();
			}

		}

		ContractProductLib::fillIngredients($cContractProductComposition->getColumnCollection('product'), $deliveryDate, onlyPublic: FALSE);

		$cContractProductDistinct = self::getDistinct($cContractProductComposition, $eDistribution['cDistributionContent']);

		$eDistribution['cContractProductPanel'] = $eDistribution['cContractProductContent']->find(fn(ContractProduct $eContractProduct) => (
			$eContractProduct['contentWritable'] or
			$cContractProductDistinct->offsetExists($eContractProduct['id'])
		), clone: FALSE);

	}

	/**
	 * Ces formules, une seule fois quand deux contrats livrent le même produit avec le même contenu, sa composition
	 * ou le texte écrit. `sharedProduct` dit que le produit revient sous un autre contenu : les deux lignes
	 * porteraient le même nom, et l'écran nomme alors le contrat de chacune.
	 *
	 * @param \Collection $cDistributionContent les contenus écrits de la date, indexés par formule
	 */
	private static function getDistinct(\Collection $cContractProduct, \Collection $cDistributionContent): \Collection {

		$cContractProductDistinct = new \Collection();
		$contents = [];

		foreach($cContractProduct as $eContractProduct) {

			$key = self::getProductKey($eContractProduct);

			$content = (
				$eContractProduct['product']['cItemIngredient']->empty() and
				$cDistributionContent->offsetExists($eContractProduct['id'])
			) ? $cDistributionContent[$eContractProduct['id']]['content'] : NULL;

			$contents[$key] ??= [];

			if(in_array($content, $contents[$key], TRUE) === FALSE) {
				$contents[$key][] = $content;
				$cContractProductDistinct[$eContractProduct['id']] = $eContractProduct;
			}

		}

		foreach($cContractProductDistinct as $eContractProduct) {
			$eContractProduct['sharedProduct'] = (count($contents[self::getProductKey($eContractProduct)]) > 1);
		}

		return $cContractProductDistinct;

	}

	/**
	 * Les contenus postés, un champ `content[<formule>]` par formule de la date, construits sans rien
	 * écrire : la page valide, puis `saveByDistribution()` écrit.
	 *
	 * Une formule absente du POST garde son contenu : l'écran a pu s'ouvrir avant qu'elle soit ajoutée
	 * au contrat. Un champ vide retire la ligne, et il est écarté avant `buildIndex()`, dont la borne
	 * du schéma refuserait la chaîne vide ; la ligne à retirer revient avec un contenu nul.
	 *
	 * Une formule postée qui n'est pas de cette date, et de ce producteur, refuse tout le geste : le
	 * POST est contournable, et écrire les autres champs laisserait croire que tout est enregistré.
	 * Une formule composée aussi, sous son propre refus, quand son contenu est sa composition : elle a
	 * pu passer composée, ou recevoir un produit à y mettre, pendant que le panneau était ouvert.
	 */
	public static function buildByDistribution(Distribution $eDistribution, array $input): \Collection {

		$eDistribution->expects(['cContractProductContent', 'cDistributionContent']);

		$values = is_array($input['content'] ?? NULL) ? $input['content'] : [];

		if(array_diff(array_keys($values), $eDistribution['cContractProductContent']->getKeys()) !== []) {
			DistributionContent::fail('foreign');
			return new \Collection();
		}

		$cContractProductWritable = $eDistribution['cContractProductContent']->find(fn(ContractProduct $eContractProduct) => $eContractProduct['contentWritable']);

		if(array_diff(array_keys($values), $cContractProductWritable->getKeys()) !== []) {
			DistributionContent::fail('composition');
			return new \Collection();
		}

		$cDistributionContent = new \Collection();

		foreach($cContractProductWritable as $contractProductId => $eContractProduct) {

			if(array_key_exists($contractProductId, $values) === FALSE) {
				continue;
			}

			$eDistributionContent = $eDistribution['cDistributionContent']->offsetExists($contractProductId) ?
				$eDistribution['cDistributionContent'][$contractProductId] :
				new DistributionContent([
					'distribution' => $eDistribution,
					'contractProduct' => $eContractProduct
				]);

			if($values[$contractProductId] === '') {
				$eDistributionContent['content'] = NULL;
			} else {
				$eDistributionContent->buildIndex(['content'], $input, $contractProductId);
			}

			$cDistributionContent[$contractProductId] = $eDistributionContent;

		}

		return $cDistributionContent;

	}

	/**
	 * Écrit ce que `buildByDistribution()` a construit, dans une seule transaction : le producteur lit
	 * « enregistré » pour tout le panneau, jamais pour une partie.
	 */
	public static function saveByDistribution(\Collection $cDistributionContent): void {

		DistributionContent::model()->beginTransaction();

			foreach($cDistributionContent as $eDistributionContent) {

				if($eDistributionContent['content'] === NULL) {

					if($eDistributionContent->exists()) {
						self::delete($eDistributionContent);
					}

				} else if($eDistributionContent->exists()) {
					self::update($eDistributionContent, ['content']);
				} else {
					self::create($eDistributionContent);
				}

			}

		DistributionContent::model()->commit();

	}

	/**
	 * Le retrait d'une formule emporte ses contenus : ils ne se rattachent à rien d'autre, et une ligne
	 * restée pointerait une formule disparue.
	 */
	public static function deleteByContractProduct(ContractProduct $eContractProduct): void {

		$cDistributionContent = DistributionContent::model()
			->select(['id'])
			->whereContractProduct($eContractProduct)
			->getCollection();

		foreach($cDistributionContent as $eDistributionContent) {
			self::delete($eDistributionContent);
		}

	}

	/** Une distribution supprimée emporte les contenus écrits pour elle (`DistributionLib::deleteEmptyCollection()`). */
	public static function deleteByDistributions(\Collection $cDistribution): void {

		$cDistributionContent = DistributionContent::model()
			->select(['id'])
			->whereDistribution('IN', $cDistribution)
			->getCollection();

		foreach($cDistributionContent as $eDistributionContent) {
			self::delete($eDistributionContent);
		}

	}

	/**
	 * Sur chaque ligne de la carte de l'adhérent, ce qu'il lit du contenu de sa formule ce jour-là,
	 * rien tant que le jour d'annonce n'est pas venu : le producteur peut l'écrire tôt et le retoucher,
	 * l'adhérent ne lit que ce qui est annoncé.
	 * - `eDistributionContent`, le contenu écrit, vide s'il n'y en a pas ;
	 * - sur le produit, `cItemIngredient`, les lignes de la composition de la date pour une formule
	 *   composée, vides pour une formule simple ou quand le producteur cache la composition. Le texte écrit pour la date ne se lit
	 *   que si aucune composition ne la couvre : une composition cachée le tait aussi ;
	 * - `contentQuantities`, faux quand le producteur cache les quantités de ses compositions à cette
	 *   date (`DistributionHolder::$contentQuantities`) : l'adhérent lit les ingrédients sans elles.
	 *
	 * Une formule se reconnaît à son couple contrat et produit, que la souscription porte.
	 *
	 * Une ligne d'absence ou reportée reste sans contenu : ce panier n'est pas retiré ce jour-là, et
	 * ce que le producteur annonce pour la date ne dit rien de celui qui sera servi ailleurs.
	 */
	public static function fillHome(Distribution $eDistribution): void {

		$eDistribution->expects(['id', 'shopDate' => ['deliveryDate'], 'cSubscriptionDistribution']);

		$cDistributionContent = DistributionContent::model()
			->select([
				'content',
				'contractProduct' => ['product', 'contract']
			])
			->whereDistribution($eDistribution)
			->getCollection();

		$today = \Clock::date();
		$deliveryDate = $eDistribution['shopDate']['deliveryDate'];

		$contents = [];

		foreach($cDistributionContent as $eDistributionContent) {
			$eContractProduct = $eDistributionContent['contractProduct'];
			$contents[$eContractProduct['contract']['id'].'-'.$eContractProduct['product']['id']] = $eDistributionContent;
		}

		$cProductComposition = new \Collection();
		$cSubscriptionDistributionAnnounced = new \Collection();

		foreach($eDistribution['cSubscriptionDistribution'] as $eSubscriptionDistribution) {

			$eSubscription = $eSubscriptionDistribution['subscription'];

			$eSubscriptionDistribution['eDistributionContent'] = new DistributionContent();
			$eSubscription['product']['cItemIngredient'] = new \Collection();
			$eSubscriptionDistribution['contentQuantities'] = TRUE;

			$served = (
				$eSubscriptionDistribution['status'] !== SubscriptionDistribution::ABSENT and
				$eSubscriptionDistribution['postponedTo']->empty()
			);

			// Une commande par date n'a pas de formule : ses produits disent déjà ce qu'elle apporte.
			if($served === FALSE or $eSubscription['contract']['profile'] !== Contract::SEASON_BASKET) {
				continue;
			}

			$days = $eSubscription['contract']['producer']['contentAnnouncedDays'];

			if($days !== NULL and $today < new \DateTimeImmutable($deliveryDate)->modify('-'.$days.' days')->format('Y-m-d')) {
				continue;
			}

			$eSubscriptionDistribution['eDistributionContent'] = $contents[$eSubscription['contract']['id'].'-'.$eSubscription['product']['id']] ?? new DistributionContent();

			if($eSubscription['product']->isComposed()) {
				$cProductComposition[] = $eSubscription['product'];
				$cSubscriptionDistributionAnnounced[] = $eSubscriptionDistribution;
			}

		}

		if($cSubscriptionDistributionAnnounced->empty()) {
			return;
		}

		ContractProductLib::fillIngredients($cProductComposition, $deliveryDate, onlyPublic: FALSE);

		$hiddenQuantities = DistributionHolderLib::getHiddenQuantitiesProducers($eDistribution);

		foreach($cSubscriptionDistributionAnnounced as $eSubscriptionDistribution) {

			$eProduct = $eSubscriptionDistribution['subscription']['product'];

			$eSubscriptionDistribution['contentQuantities'] = in_array($eSubscriptionDistribution['subscription']['contract']['producer']['id'], $hiddenQuantities, TRUE) === FALSE;

			if($eProduct['cItemIngredient']->notEmpty()) {

				$eSubscriptionDistribution['eDistributionContent'] = new DistributionContent();

				if($eProduct['compositionVisibility'] !== \product\Product::PUBLIC) {
					$eProduct['cItemIngredient'] = new \Collection();
				}

			}

		}

	}

	/**
	 * Dans le bloc de chaque producteur de la feuille, le contenu de chaque formule de ses paniers de
	 * saison qui couvre la date (`cContractProductContent`), rangées comme le panneau du producteur
	 * (`compareByContract()`) : le collectif sait ce que chaque panier doit contenir au moment de les
	 * remettre. Aucun délai d'annonce ici, la feuille servant le jour même.
	 *
	 * Chaque formule porte le contenu écrit (`eDistributionContent`, vide s'il n'y en a pas), et le
	 * produit d'une formule composée sa composition de la date (`cItemIngredient`), même cachée aux
	 * adhérents : le collectif remet le panier. Seules restent les formules qui ont une ligne à lire,
	 * une formule simple dont le contenu est écrit et toute formule composée, que sa composition
	 * manquante fait lire « à annoncer ».
	 *
	 * Deux contrats du même producteur qui livrent le même contenu ne font qu'une ligne (`getDistinct()`).
	 */
	public static function fillSheet(Distribution $eDistribution, \Collection $cProducer): void {

		$deliveryDate = $eDistribution['shopDate']['deliveryDate'];

		// Un contrat archivé a pu livrer cette date : sa feuille se relit après coup.
		$cContractProduct = self::getSeasonBaskets($cProducer, [Contract::OPEN, Contract::ARCHIVED]);

		$excluded = ContractExclusionLib::getByContracts($cContractProduct->getColumnCollection('contract'));
		$served = self::getProductsServed($cContractProduct, new \Collection([$eDistribution]), fn(Contract $eContract) => $excluded[$eContract['id']] !== []);

		$cContractProduct = self::findByDistribution($cContractProduct, $eDistribution, $served, fn(Contract $eContract) => in_array($eDistribution['id'], $excluded[$eContract['id']], TRUE) === FALSE);

		$cDistributionContent = $cContractProduct->empty() ? new \Collection() : DistributionContent::model()
			->select(['contractProduct', 'content'])
			->whereDistribution($eDistribution)
			->whereContractProduct('IN', $cContractProduct)
			->getCollection(NULL, NULL, 'contractProduct');

		$cContractProduct = $cContractProduct->find(fn(ContractProduct $eContractProduct) => (
			$eContractProduct['product']->isComposed() or
			$cDistributionContent->offsetExists($eContractProduct['id'])
		));

		ContractProductLib::fillIngredients($cContractProduct->getColumnCollection('product'), $deliveryDate, onlyPublic: FALSE);

		$cContractProduct = self::getDistinct($cContractProduct, $cDistributionContent);

		foreach($cContractProduct as $eContractProduct) {
			$eContractProduct['eDistributionContent'] = $cDistributionContent[$eContractProduct['id']] ?? new DistributionContent();
		}

		foreach($cProducer as $eProducer) {
			$eProducer['cContractProductContent'] = $cContractProduct->find(fn(ContractProduct $eContractProduct) => $eContractProduct['contract']['producer']->is($eProducer));
		}

	}

	/**
	 * La livraison d'où ce producteur est parti ajouter la composition d'un produit
	 * (`DistributionContentUi::urlComposition()`), avec en `eContract` le contrat d'où il est parti, ou à
	 * défaut le premier de ses contrats qui sert ce produit à cette date. Vide sans origine, ou
	 * quand la date n'est pas l'une des siennes ou ne sert pas le produit : les deux identifiants viennent
	 * d'un formulaire et ne prouvent rien.
	 */
	public static function getOrigin(\product\Product $eProduct, ?int $distributionId, ?int $contractId): DistributionHolder {

		$eProduct->expects(['structure']);

		if($distributionId === NULL) {
			return new DistributionHolder();
		}

		$eDistributionHolder = DistributionHolder::model()
			->select([
				'producer' => ['producer', 'amap'],
				'distribution' => [
					'shopDate' => ['deliveryDate']
				]
			])
			->join(Producer::model(), 'm1.producer = m2.id')
			->where('m1.distribution', $distributionId)
			->where('m2.producer', $eProduct['structure'])
			->get();

		if($eDistributionHolder->empty()) {
			return new DistributionHolder();
		}

		$cContractProduct = self::getByDistributions(
			$eDistributionHolder['producer'],
			new \Collection([$eDistributionHolder['distribution']])
		)[$distributionId]->find(fn(ContractProduct $eContractProduct) => $eContractProduct['product']->is($eProduct));

		if($cContractProduct->empty()) {
			return new DistributionHolder();
		}

		$cContractProductLeft = $cContractProduct->find(fn(ContractProduct $eContractProduct) => $eContractProduct['contract']['id'] === $contractId);

		$eDistributionHolder['eContract'] = ($cContractProductLeft->empty() ? $cContractProduct : $cContractProductLeft)->first()['contract']->merge([
			'producer' => $eDistributionHolder['producer']
		]);

		return $eDistributionHolder;

	}

	/**
	 * Les formules des paniers de saison que ce producteur a à servir à chacune de ces dates, par
	 * distribution : celles de ses contrats publiés qui la couvrent sans l'écarter (`ContractExclusionLib`),
	 * et celles qu'un adhérent y attend, d'un contrat archivé ou reportées à une date que son contrat
	 * écarte ou qui suit sa fin. L'archivage n'arrête pas les livraisons, mais plus personne ne souscrit : une formule que
	 * personne n'attend n'a pas de contenu à annoncer.
	 */
	private static function getByDistributions(Producer $eProducer, \Collection $cDistribution): \Collection {

		$cContractProduct = self::getSeasonBaskets(new \Collection([$eProducer]), [Contract::OPEN, Contract::ARCHIVED]);

		$excluded = ContractExclusionLib::getByContracts($cContractProduct->getColumnCollection('contract'));

		$served = self::getProductsServed($cContractProduct, $cDistribution, fn(Contract $eContract) => (
			$eContract['status'] === Contract::ARCHIVED or
			$excluded[$eContract['id']] !== []
		));

		$ccContractProduct = new \Collection();

		foreach($cDistribution as $eDistribution) {

			$ccContractProduct[$eDistribution['id']] = self::findByDistribution($cContractProduct, $eDistribution, $served, fn(Contract $eContract) => (
				$eContract['status'] === Contract::OPEN and
				in_array($eDistribution['id'], $excluded[$eContract['id']], TRUE) === FALSE
			));

		}

		return $ccContractProduct;

	}

	/**
	 * Les paniers que ces dates servent, pour ceux des contrats de ces formules que `$match` retient ou qui finissent
	 * avant l'une d'elles : le producteur peut y reporter sa dernière livraison.
	 */
	private static function getProductsServed(\Collection $cContractProduct, \Collection $cDistribution, \Closure $match): array {

		$cContract = $cContractProduct->getColumnCollection('contract')->find(fn(Contract $eContract) => (
			$match($eContract) or
			$cDistribution->contains(fn(Distribution $eDistribution) => $eContract['endAt'] < $eDistribution['shopDate']['deliveryDate'])
		));

		return SubscriptionDistributionLib::getProductsServedByContracts($cContract, $cDistribution);

	}

	/**
	 * Les formules des paniers de saison de ces producteurs, dans ces états de contrat, indexées par
	 * identifiant et rangées comme leur contrat (`compareByContract()`).
	 */
	private static function getSeasonBaskets(\Collection $cProducer, array $statuses): \Collection {

		if($cProducer->empty()) {
			return new \Collection();
		}

		return ContractProduct::model()
			->select([
				'id',
				'product' => ['name', 'profile', 'private'],
				'contract' => ['name', 'producer', 'startAt', 'endAt', 'status']
			])
			->join(Contract::model(), 'm1.contract = m2.id')
			->where('m2.producer', 'IN', $cProducer)
			->where('m2.profile', Contract::SEASON_BASKET)
			->where('m2.status', 'IN', $statuses)
			->getCollection(NULL, NULL, 'id')
			->sort(fn(ContractProduct $eContractProduct1, ContractProduct $eContractProduct2) => self::compareByContract($eContractProduct1, $eContractProduct2));

	}

	/**
	 * Parmi ces formules, avec leur index, celles dont le contrat couvre la date et la livre toujours
	 * (`$isDelivered`), ou qui y sert un panier attendu, même après sa fin (`$served`, `getProductsServed()`).
	 */
	private static function findByDistribution(\Collection $cContractProduct, Distribution $eDistribution, array $served, \Closure $isDelivered): \Collection {

		$date = $eDistribution['shopDate']['deliveryDate'];

		return $cContractProduct->find(fn(ContractProduct $eContractProduct) => (
			$eContractProduct['contract']['startAt'] <= $date and
			(
				($date <= $eContractProduct['contract']['endAt'] and $isDelivered($eContractProduct['contract'])) or
				isset($served[$eDistribution['id']][$eContractProduct['contract']['id']][$eContractProduct['product']['id']])
			)
		));

	}

	/**
	 * Les formules d'un contrat dans l'ordre où le contrat les liste, celui de leur ajout
	 * (`ContractProductLib::fillContracts()`), et non par nom : « Grand panier » passerait devant
	 * « Petit panier ». Plusieurs contrats se suivent par nom, chacun gardant ses formules ensemble.
	 *
	 * Une closure et non un tableau de propriétés : un tableau ne suit qu'une branche par clé de tête,
	 * et le nom comme l'identifiant du contrat sont sous la même clé, `contract`.
	 */
	private static function compareByContract(ContractProduct $eContractProduct1, ContractProduct $eContractProduct2): int {

		return (
			\L::getCollator(TRUE)->compare($eContractProduct1['contract']['name'], $eContractProduct2['contract']['name']) ?:
			$eContractProduct1['contract']['id'] <=> $eContractProduct2['contract']['id'] ?:
			$eContractProduct1['id'] <=> $eContractProduct2['id']
		);

	}

	private static function getProductKey(ContractProduct $eContractProduct): string {
		return $eContractProduct['contract']['producer']['id'].'-'.$eContractProduct['product']['id'];
	}

}
?>
