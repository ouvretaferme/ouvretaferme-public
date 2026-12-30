<?php
namespace selling;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			// Le package couvre six sujets que la référence sépare, faute de quoi ses treize modules
			// s'entassent sous une même entrée : les clients (groupe par défaut du package), la caisse
			// enregistreuse, les ventes, les paniers, la facturation et la boutique collective. Les
			// libellés de menu sont courts parce que leur groupe les resitue ("Caisse enregistreuse >
			// Ventes"), là où le nom du tag, lui, reste complet et unique — il sert d'identifiant
			// OpenAPI et de titre de schéma.
			'selling' => [
				'title' => s('Clientèle'),
				'menu' => s('Clients'),
				'description' => s('Vos clients, leurs groupes et les prix que vous leur réservez.')
			],
			'selling:composition' => [
				'title' => s('Paniers'),
				'description' => s('Le contenu de vos paniers, composition après composition, avec les produits de chacune.')
			],
			// Groupes à une seule ressource : buildTagTree() les supprime et remonte la ressource
			// directement sous le scope, au même niveau que les ventes et la caisse.
			'selling:invoice' => [
				'title' => s('Facturation')
			],
			'selling:shared' => [
				'title' => s('Commandes collectives')
			],
			'selling:market' => [
				'title' => s('Caisse enregistreuse'),
				'description' => s("La vente directe, journée par journée, avec le marché, les articles proposés à l'étal ce jour-là et les ventes encaissées.")
			],
			'selling:sale' => [
				'title' => s('Ventes et articles'),
				'menu' => s('Ventes'),
				'description' => s("Vos ventes et le détail de leurs articles.")
			],
			'selling\Composition' => [
				'title' => s('Compositions'),
				'group' => 'selling:composition',
				'plural' => s('compositions'),
				'singular' => s('composition'),
				'gender' => 'f',
				'description' => s("Ce que contient un panier à partir d'une date donnée. Les compositions d'un même panier se succèdent sans se chevaucher, et la date de fin de chacune découle de la suivante. Modifier une composition change le contenu des ventes déjà livrées et non facturées sur la période qu'elle couvre, ce qui n'est plus possible passé trente jours.")
			],
			'selling\CompositionItem' => [
				'title' => s('Ingrédients de panier'),
				'menu' => s('Ingrédients'),
				'group' => 'selling:composition',
				'plural' => s('ingrédients de panier'),
				'singular' => s('ingrédient de panier'),
				'gender' => 'm',
				'description' => s("Un produit de votre catalogue dans une composition, avec sa quantité et le prix qu'il représente dans le panier. Quand le panier est vendu, ces produits sont copiés dans le champ ingredients de la ligne de vente, et le prix payé est réparti entre eux.")
			],
			'selling\Customer' => [
				'title' => s('Clients'),
				'plural' => s('clients'),
				'singular' => s('client'),
				'gender' => 'm',
				'description' => s('Vos clients particuliers, professionnels et points de vente. La catégorie détermine les champs attendus : coordonnées de facturation et numéro de TVA pour un professionnel, identité seule pour un point de vente.')
			],
			'selling\Item' => [
				'title' => s('Articles de vente'),
				'menu' => s('Articles'),
				'group' => 'selling:sale',
				'plural' => s('articles de vente'),
				'singular' => s('article de vente'),
				'gender' => 'm',
				'description' => s("Les articles d'une vente. Un article est un produit de votre catalogue, ou une désignation libre dont vous fixez la nature et le prix. Son prix reste celui retenu au moment de la vente.")
			],
			'selling\History' => [
				'title' => s('Événements de vente'),
				'menu' => s('Événements'),
				'group' => 'selling:sale',
				'plural' => s('événements'),
				'singular' => s('événement'),
				'gender' => 'm',
				'description' => s("Les changements d'état d'une vente ou d'une facture, de sa création à son règlement. Chaque événement est donné par un identifiant stable (sale-created, sale-delivered), pas par son libellé traduit. Les événements figurent dans le champ events d'une vente ou d'une facture.")
			],
			'selling\Sale' => [
				'title' => s('Ventes'),
				'group' => 'selling:sale',
				'plural' => s('ventes'),
				'singular' => s('vente'),
				'gender' => 'f',
				'description' => s("Vos ventes, avec leurs articles et leur historique. Les montants d'une vente sont recalculés à chaque changement d'article, et ses changements d'état (confirmer, livrer, annuler…) passent par ses actions.")
			],
			'selling\Market' => [
				'title' => s('Marchés'),
				'menu' => s('Caisse'),
				'group' => 'selling:market',
				'plural' => s('marchés'),
				'singular' => s('marché'),
				'gender' => 'm',
				'description' => s("Une journée de vente directe (marché, vente à la ferme, tournée), avec les articles proposés ce jour-là et leur prix. Ses totaux sont l'agrégat des ventes encaissées, pas la somme de ses articles.")
			],
			'selling\MarketSale' => [
				'title' => s('Ventes en caisse'),
				'menu' => s('Ventes'),
				'group' => 'selling:market',
				'plural' => s('ventes en caisse'),
				'singular' => s('vente en caisse'),
				'gender' => 'f',
				'description' => s("Les ventes encaissées sur un marché, le plus souvent anonymes. Elles reprennent les articles proposés par le marché et n'entrent dans ses totaux qu'une fois payées. Un appareil de caisse qui a encaissé sans réseau envoie sa vente avec sa clé et son numéro sur l'appareil. Une vente renvoyée n'est pas créée une seconde fois, et la réponse rend la vente déjà créée avec le code 200 au lieu de 201. Pour un numéro déjà reçu, renvoyé avec une autre empreinte (marketChainHash), la réponse rend aussi la première vente avec le code 200, sans créer la seconde, et le gérant en est averti. Quand l'un des deux envois n'a pas d'empreinte, les deux envois sont comparés sur l'heure de vente que l'appareil a envoyée. Sans empreinte ni heure de vente, un numéro qui a servi deux fois passe inaperçu. Un appareil envoie ses ventes sous un service pris sur le marché. Sur un marché clos, terminé, facturé ou annulé, ou après le rendu du service, l'envoi ne devient pas une vente et la réponse est 202. Seul l'en-tête de la vente (clé, numéro, empreinte et heure de vente) est alors enregistré, hors des totaux, et l'appareil conserve ses articles et ses règlements jusqu'à ce que l'API les reçoive. Une réponse 409 veut dire que la vente n'est pas enregistrée. Renvoyez-la telle quelle, après une attente et jamais aussitôt. Une ferme école n'encaisse pas, et la réponse est alors le code 412 avec l'erreur market_school.")
			],
			'selling\MarketDevice' => [
				'title' => s('Services des appareils de caisse'),
				'menu' => s('Appareils'),
				'group' => 'selling:market',
				'plural' => s('services d\'appareil de caisse'),
				'singular' => s('service d\'appareil de caisse'),
				'gender' => 'm',
				'description' => s("Le service d'un appareil de caisse sur un marché, pris avant sa première vente et rendu quand il n'a plus rien à envoyer. La clé, un uuid v4 tiré par l'appareil, vaut pour un seul service. Un service rendu ne peut pas être repris, l'appareil en prend un nouveau avec une nouvelle clé. Un marché accepte au plus 10 services en même temps et 30 en tout. Une réponse 409 veut dire que rien n'est enregistré. Renvoyez alors la demande telle quelle, après une attente et jamais aussitôt.")
			],
			'selling\MarketSaleUnsealed' => [
				'title' => s('Ventes déclarées sans sceau'),
				'menu' => s('Ventes sans sceau'),
				'group' => 'selling:market',
				'plural' => s('ventes déclarées sans sceau'),
				'singular' => s('vente déclarée sans sceau'),
				'gender' => 'f',
				'description' => s("Une vente qu'un appareil de caisse a encaissée sans pouvoir la sceller, parce qu'il ne reconnait plus son service ou que la prise de son service n'a jamais été reçue. L'appareil la déclare sous une clé qu'il a tirée pour elle, et le serveur la garde telle qu'elle est envoyée, hors du marché et de ses totaux, jusqu'à ce que le gérant l'ajoute au marché ou la laisse en dehors. La ressource est désignée par cette clé. La même vente renvoyée sous sa clé rend celle déjà déclarée et répond 200 au lieu de 201. Une vente scellée qui cite la clé en unsealedKey sur POST marketSale prend la place de la vente déclarée. Une réponse 409 market_device_retry dit que rien n'a été enregistré : l'appareil renvoie la demande telle quelle, après une attente et jamais aussitôt.")
			],
			'selling\MarketSaleItem' => [
				'title' => s('Articles de caisse'),
				'menu' => s('Articles'),
				'group' => 'selling:market',
				'plural' => s('articles de caisse'),
				'singular' => s('article de caisse'),
				'gender' => 'm',
				'description' => s("Les articles d'une vente encaissée en caisse. Chacun reprend un article proposé par le marché, dont il garde le nom, et prend le prix affiché à l'étal quand unitPrice est nul.")
			],
			'selling\Invoice' => [
				'title' => s('Factures'),
				'group' => 'selling:invoice',
				'plural' => s('factures'),
				'singular' => s('facture'),
				'gender' => 'f',
				'description' => s("Vos factures. Une facture de solde regroupe des ventes livrées d'un même client ; une facture d'acompte s'adosse à un règlement encaissé d'avance. Une fois émise, une facture n'est plus modifiable : vous pouvez la confirmer, l'envoyer, la relancer ou la régénérer.")
			],
			'selling\SharedSale' => [
				'title' => s('Commandes de boutique collective'),
				'group' => 'selling:shared',
				'plural' => s('commandes de boutique collective'),
				'singular' => s('commande de boutique collective'),
				'gender' => 'f',
				'description' => s("Les commandes passées sur une boutique collective, tenue pour plusieurs producteurs, vues par la structure qui la tient. Une commande n'a pas d'articles à elle : son contenu est réparti en autant de ventes que de producteurs concernés, et ses totaux en sont la somme.")
			],
			'selling\Grid' => [
				'title' => s('Prix personnalisés'),
				'plural' => s('prix personnalisés'),
				'singular' => s('prix personnalisé'),
				'gender' => 'm',
				'description' => s("Les prix que vous appliquez à un client ou à un groupe de clients sur un produit, en remplacement du prix du catalogue. Le prix de base ne sert qu'à afficher un prix barré.")
			],
			'selling\CustomerGroup' => [
				'title' => s('Groupes de clients'),
				'plural' => s('groupes de clients'),
				'singular' => s('groupe de clients'),
				'gender' => 'm',
				'description' => s('Les groupes utilisés pour segmenter vos clients (tarifs, restrictions de vente).')
			],
			'selling\Configuration' => [
				'title' => s('Configuration des ventes'),
				'plural' => s('configurations des ventes'),
				'singular' => s('configuration des ventes'),
				'gender' => 'f',
				'description' => s('Les réglages des ventes de votre structure : taux de TVA proposés par défaut, adresse de facturation électronique, et les réglages de la caisse. Une seule fiche par structure. Seuls les six réglages de la caisse sont modifiables, par qui gère la structure, comme sur la page Réglages de la caisse. Une structure dont le pays n\'est pas vérifié est refusée.')
			]
		];

	}

	/**
	 * Le résumé des routes dont le motif ne dit pas ce qu'elles font : les gestes du cycle de vente
	 * et de la caisse, qu'un dernier segment anglais nomme à peine ('draft', 'dissociate'), et les
	 * sous-listes, qui listent autre chose que la ressource qui les porte — celles-ci ajoutent le
	 * module qu'elles rendent, faute de quoi la doc les décrirait sous le schéma de leur parent.
	 */
	/**
	 * Les champs qu'aucune colonne ne porte : compteurs, collections embarquées et valeurs
	 * recalculées par les corrélations de *_0_1beta.a.php.
	 */
	public static function apiFields(): array {

		$itemsCount = ['type' => 'integer', 'description' => s("Nombre de lignes")];

		// Les règlements d'une transaction sortent à plat, dans la forme que leur remplacement reçoit
		// (Sale_0_1betaApi::getPayments()), et non sous le schéma de la ressource payment
		$payment = fn(array $properties) => [
			'type' => 'array',
			'description' => s("Règlements enregistrés"),
			'items' => ['type' => 'object', 'properties' => $properties],
		];

		$paymentId = ['type' => 'integer', 'format' => 'int64'];
		$paymentMethod = ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'description' => s("Référence du mode de règlement")];
		$paymentMethodName = ['type' => 'string'];
		$paymentAmount = ['type' => 'number'];
		$paymentStatus = ['type' => 'string', 'enum' => [\payment\Payment::NOT_PAID, \payment\Payment::PAID, \payment\Payment::FAILED]];
		$paymentPaidAt = ['type' => 'string', 'format' => 'date', 'nullable' => TRUE];
		$paymentLockedCause = s("Vrai quand le règlement ne peut plus être modifié, parce qu'il a été rapproché d'une opération bancaire, inscrit au journal de caisse, clôturé, ou encaissé par Stripe ou par SumUp.");
		$paymentLocked = ['type' => 'boolean', 'description' => $paymentLockedCause.' '.s("Renvoyé dans un remplacement des règlements, il fait refuser l'appel. Absent du corps, il est gardé tel quel.")];
		$vatByRate = fn(string $description): array => [
			'type' => 'array',
			'description' => $description,
			'items' => [
				'type' => 'object',
				'properties' => [
					'vatRate' => ['type' => 'number'],
					'amount' => ['type' => 'number'],
					'amountExcludingVat' => ['type' => 'number'],
					'amountIncludingVat' => ['type' => 'number'],
					'vat' => ['type' => 'number'],
				],
			],
		];
		$paymentLockedMarket = ['type' => 'boolean', 'description' => $paymentLockedCause.' '.s("Un nouveau montant envoyé sur son mode de règlement (`{value}`) est alors refusé.", 'marketSale/{id}/payment')];

		// Les champs qui disent pourquoi une écriture sur la vente sera refusée, rendus tels que la base les porte
		$secured = fn(string $element) => ['type' => 'boolean', 'description' => s("Vrai quand l'enregistrement {element} a été rendu inaltérable, signé et chaîné, comme l'administration fiscale le demande à un logiciel de caisse (BOI-TVA-DECLA-30-10-30). La suppression est alors refusée.", ['element' => $element])];
		$readerCheckoutSent = fn(string $description) => ['type' => 'boolean', 'description' => $description];

		$events = ['type' => 'array', 'description' => s("Historique des changements d'état"), 'items' => ['$ref' => '#/components/schemas/History']];

		// La colonne items compte les lignes ; la corrélation rend la liste complète. Sans cette
		// déclaration le schéma annoncerait l'entier de la colonne pour un tableau d'objets.
		$items = fn(string $schema) => [
			'type' => 'array',
			'description' => s("Lignes de la vente"),
			'items' => ['$ref' => '#/components/schemas/'.$schema],
		];
		$vatCodes = \selling\ItemUi::p('vatCode')->values;
		$vatCode = [
			'type' => 'string',
			'enum' => array_keys($vatCodes),
			'nullable' => TRUE,
			'example' => \selling\Item::S,
			'description' => s("Code de TVA. Valeurs : {values}. Dans une vente sans TVA, il dépend du régime de TVA de la vente et de la nature de la ligne. Envoyez alors null, ou la valeur que vous avez lue.", ['values' => implode(', ', array_map(fn(string $value, string $label) => '`'.$value.'` ('.$label.')', array_keys($vatCodes), $vatCodes))]),
		];
		$unitPriceDeduced = ['type' => 'number', 'nullable' => TRUE, 'example' => 1.5, 'description' => s("Prix unitaire. Envoyez null avec locked à {value} pour qu'il soit calculé d'après le montant, la quantité et le colisage, ou envoyez ce prix à un centime près. L'API refuse null avec une autre valeur de locked.", \selling\Item::UNIT_PRICE)];
		$ingredients = ['type' => 'array', 'description' => s("Lignes qui composent le panier"), 'items' => ['$ref' => '#/components/schemas/Item']];

		$itemWrite = self::getItemWrite();

		// `silent` se lit, et ne s'envoie pas : il vient du type du produit
		$nature = $itemWrite['nature'] + ['writeDoc' => ['gestures' => ['create'], 'enum' => [\selling\Item::GOOD, \selling\Item::SERVICE]]];

		// Une ligne lue rend la valeur calculée, que sa modification exige ; les articles d'une vente à créer ne font que l'envoyer
		$lockedRead = array_diff_key($itemWrite['locked'], ['writeOnly' => TRUE]);

		// Le générateur le tire de la liste de création, qui ne le construit que sur une vente de caisse
		$parentIgnored = ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'writeOnly' => TRUE, 'gestures' => ['create'], 'example' => NULL, 'description' => s("Ignoré, quelle que soit la valeur envoyée. Seul un article de caisse (`marketSaleItem`) désigne un article du marché.")];

		$documentEmails = fn(string $description) => [
			'type' => 'string',
			'nullable' => TRUE,
			'description' => $description.'. '.s("Une ou plusieurs adresses séparées par des virgules, {value} au plus, chacune recevant son propre message.", \selling\SellingSetting::CUSTOMER_DOCUMENT_EMAILS),
			'example' => 'compta@example.org, direction@example.org',
		];

		return [
			'selling\Sale' => [
				'productsList' => self::getProductsList(),
				// `POST sale` ne crée pas de marché et n'écrit ni l'un ni l'autre : la sonde du générateur les tire de la
				// branche du marché de `SaleLib::getPropertiesCreate()`, que seule `POST market` atteint
				'source' => ['writeDoc' => ['gestures' => []]],
				'catalogs' => ['writeDoc' => ['gestures' => []]],
				'shopDate' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'description' => s("Identifiant de la date de livraison de boutique dont la vente est une commande, ou null pour une vente hors boutique")],
				'structureName' => ['type' => 'string', 'description' => s("Nom du producteur, rendu seulement sur la vente d'un producteur d'une commande groupée")],
				'shopPoint' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'description' => s("Mode de livraison d'une commande de boutique, un point de retrait ou une livraison à domicile, null pour aucun. Identifiant d'un élément `{value}`. Si vous passez à une livraison à domicile, l'adresse de livraison envoyée dans le même appel est enregistrée. Si vous n'en envoyez aucune et que votre client a un compte, l'adresse de la commande est remplacée par celle de ce compte, ou effacée si le compte n'en a pas. Si la commande avait un point de retrait, envoyez l'adresse dans un second appel, une fois la livraison à domicile enregistrée. Si vous passez à un point de retrait, l'adresse de livraison est effacée.", 'Point')],
				'paymentStatus' => [
					'type' => 'string',
					'enum' => array_values(Sale::model()->getPropertyEnum('paymentStatus')),
					'example' => Sale::NOT_PAID,
					'description' => s("État du paiement. Valeurs : {values}. Vous lisez `{notPaid}` tant que vous n'avez enregistré aucun règlement. Pour une vente facturée, c'est l'état de sa facture, alors que `paymentAmount`, `paidAt` et `payments` restent ceux de la vente. En cherchant `{overpaid}`, vous trouvez aussi, sous un autre état, les ventes annulées que votre client a réglées en partie et les abonnements pour lesquels vous avez un remboursement à faire. Vous ne trouvez sous aucun état la vente d'un abonnement que vos avoirs ont soldé, sauf sous `{paid}` si sa facture est payée.", [
						'values' => implode(', ', array_map(fn(string $value, string $label): string => '`'.$value.'` ('.$label.')', array_keys(SaleUi::p('paymentStatus')->values), SaleUi::p('paymentStatus')->values)),
						'notPaid' => Sale::NOT_PAID,
						'overpaid' => Sale::OVERPAID,
						'paid' => Sale::PAID
					])
				],
				'itemsCount' => $itemsCount,
				'items' => $items('Item'),
				'events' => $events,
				'payments' => $payment([
					'id' => $paymentId,
					'method' => $paymentMethod,
					'methodName' => $paymentMethodName,
					'amountIncludingVat' => $paymentAmount,
					'status' => $paymentStatus,
					'paidAt' => $paymentPaidAt,
					'locked' => $paymentLocked,
				]),
				'closed' => ['type' => 'boolean', 'description' => s("Vrai quand la vente est clôturée. Ses règlements, son client, son statut et sa date ne peuvent plus être modifiés.")],
				'secured' => $secured(s("de la vente")),
				'shopShared' => ['type' => 'boolean', 'description' => s("Vrai pour une vente passée sur une boutique collective. Son client, ses frais de livraison et son adresse de livraison ne peuvent pas être modifiés.")],
				'stripeRefundSent' => ['type' => 'boolean', 'description' => s("Vrai quand un remboursement a été demandé à Stripe pour cette vente. Ses règlements, son client et son statut ne peuvent plus être modifiés, et elle ne peut plus être supprimée. Rendu sur une vente désignée, jamais dans une liste.")],
				'readerCheckoutSent' => $readerCheckoutSent(s("Vrai quand un paiement de la vente est en cours sur le TPE. Tant qu'il est en cours, ses règlements ne peuvent pas être modifiés, et elle ne peut être ni annulée, ni remise en brouillon, ni supprimée. Rendu sur une vente désignée, jamais dans une liste.")),
			],
			'selling\Invoice' => [
				'paymentStatus' => [
					'type' => 'string',
					'enum' => array_values(Invoice::model()->getPropertyEnum('paymentStatus')),
					'example' => Invoice::NOT_PAID,
					'description' => s("État du paiement. Valeurs : {values}. Vous lisez `{notPaid}` tant que vous n'avez enregistré aucun règlement. En cherchant `{notPaid}`, vous trouvez aussi les factures annulées, les brouillons et les avoirs : pour relancer vos clients, cherchez aussi `status` à `{generated}` et ne gardez que les montants positifs. En cherchant `{overpaid}`, vous trouvez aussi, sous un autre état, les factures d'abonnement pour lesquelles vous avez un remboursement à faire. Vous ne trouvez ni sous `{notPaid}` ni sous `{partialPaid}` la facture d'un abonnement que vos avoirs ont soldé.", [
						'values' => implode(', ', array_map(fn(string $value, string $label): string => '`'.$value.'` ('.$label.')', array_keys(InvoiceUi::p('paymentStatus')->values), InvoiceUi::p('paymentStatus')->values)),
						'notPaid' => Invoice::NOT_PAID,
						'generated' => Invoice::GENERATED,
						'overpaid' => Invoice::OVERPAID,
						'partialPaid' => Invoice::PARTIAL_PAID
					])
				],
				'events' => $events,
				// amount reprend le montant du taux dans le sens de la facture : hors taxes quand
				// taxes vaut excluding, toutes taxes quand il vaut including.
				'vatByRate' => $vatByRate(s("Ventilation par taux de TVA")),
				'payments' => $payment([
					'id' => $paymentId,
					'method' => $paymentMethod,
					'methodName' => $paymentMethodName,
					'amountIncludingVat' => $paymentAmount,
					'status' => $paymentStatus,
					'paidAt' => $paymentPaidAt,
					'locked' => $paymentLocked,
				]),
			],
			'selling\Market' => [
				'productsList' => self::getProductsList(),
				'source' => ['type' => 'string', 'enum' => ['sale-direct', 'sale-catalog'], 'example' => 'sale-direct', 'description' => s("D'où viennent les articles du marché, `sale-direct` pour ceux de productsList ou `sale-catalog` pour les produits des catalogues envoyés dans catalogs. Avec `sale-direct`, envoyez null dans catalogs. Avec `sale-catalog`, envoyez une liste vide ou null dans productsList.")],
				'catalogs' => [
					'type' => 'array',
					'items' => ['type' => 'integer', 'format' => 'int64'],
					'nullable' => TRUE,
					'writeOnly' => TRUE,
					'example' => NULL,
					'description' => s("Catalogues dont les produits deviennent les articles du marché, au moins un avec `sale-catalog` et null avec `sale-direct`. Identifiants d'éléments `{value}`.", 'Catalog'),
				],
				'customerName' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Nom du point de vente du marché")],
				'secured' => $secured(s("du marché")),
				'readerCheckoutSent' => $readerCheckoutSent(s("Vrai quand un paiement est en cours sur le TPE, pour une vente du marché ou pour un service d'appareil. Tant qu'il est en cours, le marché ne peut pas être clôturé. Rendu sur un marché désigné, jamais dans une liste.")),
				'itemsCount' => $itemsCount,
				'items' => $items('Item'),
			],
			'selling\MarketDevice' => [
				'market' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du marché")],
				'key' => ['type' => 'string', 'format' => 'uuid', 'minLength' => 36, 'maxLength' => 36, 'example' => '3f6c2a91-8d4e-4b7a-9c15-6e2d8a4f1b03', 'description' => s("Clé du service, tirée par l'appareil. Absente du service d'une autre personne, sauf pour un administrateur de la structure")],
				'chainHash' => ['type' => 'string', 'minLength' => 64, 'maxLength' => 64, 'nullable' => TRUE, 'example' => '882e0dabc11b4d2126c3efed0c975557c1df881bc91a96663bf59b19b874ffee', 'description' => s("Dernière empreinte de vente reçue du service, 64 caractères hexadécimaux, null tant que le serveur n'en a reçu aucune. Absente du service d'une autre personne, sauf pour un administrateur de la structure")],
				'pending' => ['type' => 'integer', 'example' => 1, 'description' => s("Nombre de ventes que l'appareil gardait à envoyer à son dernier envoi. Absent du service d'une autre personne, sauf pour un administrateur de la structure")],
				'takenAt' => ['type' => 'string', 'description' => s("Heure de la prise du service, au format AAAA-MM-JJ HH:MM:SS")],
				'lost' => ['type' => 'boolean', 'description' => s("Vrai si le service a été déclaré perdu")],
				'lostAt' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Heure à laquelle le service a été déclaré perdu, au format AAAA-MM-JJ HH:MM:SS, null sinon")],
			],
			'selling\MarketSaleUnsealed' => [
				'key' => ['type' => 'string', 'description' => s("Clé de la vente déclarée, 32 caractères hexadécimaux minuscules tirés par l'appareil")],
				'outcome' => ['type' => 'string', 'enum' => ['pending', 'resumed', 'dismissed'], 'description' => s("pending tant que le gérant ne l'a ni ajoutée au marché ni laissée en dehors, resumed une fois ajoutée, dismissed une fois laissée en dehors")],
				'sale' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'description' => s("Référence de la vente créée à son ajout au marché, null sinon")],
			],
			'selling\MarketSale' => [
				'itemsCount' => $itemsCount,
				'items' => $items('MarketSaleItem'),
				'market' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'description' => s("Référence du marché")],
				'createdAt' => ['type' => 'string', 'format' => 'date-time', 'description' => s("Heure où le vendeur a commencé la vente, à l'écran de la caisse ou sur l'appareil qui l'a envoyée. Quand l'appareil ne l'envoie pas, elle reprend l'heure du paiement, ou celle où la vente est arrivée sur le serveur si personne ne l'a payée.")],
				// La caisse ne rend ni l'identifiant du règlement ni sa date : la vente porte déjà paidAt
				'payments' => $payment([
					'method' => $paymentMethod,
					'methodName' => $paymentMethodName,
					'amountIncludingVat' => $paymentAmount,
					'status' => $paymentStatus,
					'locked' => $paymentLockedMarket,
				]),
				'secured' => $secured(s("de la vente")),
				'marketDevice' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'description' => s("Identifiant d'un élément `MarketDevice`, le service d'appareil qui a envoyé la vente, ou null pour une vente saisie à l'écran. Une vente envoyée par un appareil ne peut pas être supprimée, seulement annulée.")],
				'readerCheckoutSent' => $readerCheckoutSent(s("Vrai quand un paiement de la vente est en cours sur le TPE. Tant qu'il est en cours, ses règlements ne peuvent pas être modifiés, et elle ne peut être ni encaissée, ni sortie de la caisse, ni supprimée. Rendu sur une vente désignée, jamais dans une liste.")),
				'correction' => [
					'type' => 'object',
					'nullable' => TRUE,
					'description' => s("Ce qu'un avoir doit reprendre pour annuler la vente, dans les unités de sa forme scellée, ou null si elle ne peut pas être annulée, par exemple une vente payée par carte bancaire, facturée, qui a déjà un avoir ou dont le marché n'est plus en vente. Rendu par {value} seulement.", 'GET marketSale/{id}'),
					'properties' => [
						'sequence' => ['type' => 'integer', 'description' => s("Numéro de la vente sur le service qui l'a envoyée")],
						'seal' => ['type' => 'string', 'description' => s("Sceau de la vente, 64 caractères hexadécimaux minuscules")],
						'customer' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'description' => s("Référence du client de la vente, null sans client")],
						'discountPercent' => ['type' => 'integer', 'description' => s("Remise de la vente en pourcentage, 0 sans remise")],
						'discountValue' => ['type' => 'integer', 'description' => s("Remise de la vente en centimes, toujours 0")],
						'round' => ['type' => 'boolean', 'description' => s("Arrondi de caisse, toujours faux")],
						'items' => ['type' => 'array', 'description' => s("Les lignes de la vente, dans l'ordre de sa forme scellée"), 'items' => self::getMarketSaleItem()],
						'payments' => ['type' => 'array', 'description' => s("Les règlements enregistrés, avec leur mode actuel s'il a été remplacé depuis la vente"), 'items' => self::getMarketSalePayment()],
					],
				],
				'correctedSale' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'description' => s("Référence de la vente que cet avoir annule, pour un avoir envoyé par un service d'appareil, null pour toute autre vente. Identifiant d'un élément `{element}`. Rendu par {value} et {list} seulement.", ['element' => 'MarketSale', 'value' => 'GET marketSale/{id}', 'list' => 'GET market/{id}/salesList'])],
				'correctedBy' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'description' => s("Référence de l'avoir envoyé par un service d'appareil qui annule cette vente, null si aucun ne l'annule. Un avoir fait sur le site n'y figure pas. Identifiant d'un élément `{element}`. Rendu par {value} et {list} seulement.", ['element' => 'MarketSale', 'value' => 'GET marketSale/{id}', 'list' => 'GET market/{id}/salesList'])],
				'credited' => ['type' => 'number', 'description' => s("Montant que les avoirs de la vente ont déjà rendu, ceux du site compris, 0 sans avoir. Taxe comprise ou non selon le champ taxes de la vente. Rendu par {value} seulement.", ['value' => 'GET marketSale/{id}'])],
				'document' => ['type' => 'integer', 'nullable' => TRUE, 'description' => s("Numéro du document, à imprimer sous « Ticket n° ». Rendu par {value} seulement.", 'GET marketSale/{id}')],
				'soldAt' => ['type' => 'string', 'format' => 'date-time', 'nullable' => TRUE, 'description' => s("Heure de la vente sur le ticket, celle du paiement sur l'appareil ou celle où le serveur a enregistré le paiement d'une vente saisie à l'écran. Null pour une vente en cours ou annulée et pour l'avoir d'un appareil, qui n'ont pas de ticket. N'imprimez rien sans cette heure. Rendu par {value} seulement.", 'GET marketSale/{id}')],
				'marketSequence' => ['type' => 'integer', 'nullable' => TRUE, 'description' => s("Numéro de la vente sur le service d'appareil, à imprimer avec celui du service (`marketDevice`). Null pour une vente saisie à l'écran. Rendu par {value} seulement.", 'GET marketSale/{id}')],
				'vatByRate' => $vatByRate(s("TVA de la vente par taux, remise déduite. Liste vide quand la vente n'a pas la TVA (hasVat à false). N'imprimez alors ni montant hors taxes, ni TVA. Rendu par {value} seulement.", 'GET marketSale/{id}')),
			],
			'selling\SharedSale' => [
				'salesCount' => ['type' => 'integer', 'description' => s("Nombre de ventes regroupées")],
			],
			'selling\Composition' => [
				'itemsCount' => $itemsCount,
				'items' => $items('CompositionItem'),
				'product' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'description' => s("Référence du produit composé")],
				'deliveredAt' => ['gestures' => ['update']] + self::getCompositionDate(),
				'endAt' => ['type' => 'string', 'format' => 'date', 'nullable' => TRUE, 'description' => s("Fin de validité de la composition")],
			],
			'selling\CompositionItem' => [
				...$itemWrite,
				'nature' => $nature,
				'locked' => $lockedRead,
				'unitPrice' => $unitPriceDeduced,
				'composition' => ['type' => 'integer', 'format' => 'int64', 'writeOnly' => TRUE, 'gestures' => ['create'], 'required' => TRUE, 'example' => 1, 'description' => s("Composition de l'ingrédient, à envoyer à la création. Identifiant d'un élément `{value}`.", 'Composition')],
				'parent' => $parentIgnored,
				'vatCode' => $vatCode,
			],
			'selling\Item' => [
				...$itemWrite,
				'nature' => $nature,
				'locked' => ['description' => s("La valeur calculée d'après les deux autres, parmi le prix unitaire, la quantité et le montant. Absent des articles d'un marché ou d'une autre structure, et des ingrédients d'un panier.")] + $lockedRead,
				'parent' => $parentIgnored,
				'ingredients' => $ingredients,
				'unitType' => ['type' => 'string', 'enum' => [\product\Unit::INTEGER, \product\Unit::DECIMAL], 'nullable' => TRUE, 'description' => s("Quantité vendue par nombre entier ou décimal dans l'unité de l'article, ou null pour un article sans unité")],
				'unitApproximate' => ['type' => 'boolean', 'nullable' => TRUE, 'description' => s("Vrai pour une unité de poids, sans boutons +/- en caisse et saisie par le prix quand marketSaleDefaultDecimal vaut price, ou null pour un article sans unité")],
				'discountable' => ['type' => 'boolean', 'description' => s("Vrai si l'article reçoit la remise de sa vente. Sur un marché, c'est la remise du produit, que reçoit chaque vente encaissée. Celle d'un ingrédient est sans effet, la remise portant sur l'article qui le contient. Absent des articles d'une autre structure")],
				'vatCode' => $vatCode,
				'sale' => ['type' => 'integer', 'format' => 'int64', 'gestures' => ['create'], 'required' => TRUE, 'example' => 1, 'description' => s("Vente de l'article, à envoyer à la création. Identifiant d'un élément `{value}`. En lecture, seules les listes d'articles d'une commande groupée et d'une date de vente la rendent, sur les articles d'une autre structure.", 'Sale')],
				'structure' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du producteur, rendue seulement par les listes d'articles d'une commande groupée et d'une date de vente, sur les articles d'une autre structure")],
				'structureName' => ['type' => 'string', 'description' => s("Nom du producteur, rendu avec sa référence")],
				'unitLabels' => [
					'type' => 'object',
					'nullable' => TRUE,
					'description' => s("Libellés de l'unité, rendus avec la référence du producteur, ou null pour un article sans unité"),
					'properties' => [
						'singular' => ['type' => 'string'],
						'plural' => ['type' => 'string'],
						'short' => ['type' => 'string'],
					],
				],
				'accountNumber' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Numéro de compte comptable de l'article, absent des articles d'une autre structure")],
			],
			'selling\MarketSaleItem' => [
				'sale' => ['type' => 'integer', 'format' => 'int64', 'gestures' => ['create'], 'required' => TRUE, 'example' => 1, 'description' => s("Vente de caisse de l'article, à envoyer à la création. Identifiant d'un élément `{value}`.", 'MarketSale')],
				'parent' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'gestures' => ['create'], 'required' => TRUE, 'example' => 1, 'description' => s("Article vendu, l'un de ceux de `{route}`. Identifiant d'un élément `{value}`.", ['route' => 'market/{id}/itemsList', 'value' => 'Item'])],
				'ingredients' => $ingredients,
				'locked' => $itemWrite['locked'],
				'number' => $itemWrite['number'],
				'unitPrice' => ['type' => 'number', 'nullable' => TRUE, 'example' => 1.5, 'description' => s("Prix unitaire. Envoyez null pour reprendre le prix affiché à l'étal.")],
				'unitPriceInitial' => ['description' => s("Prix unitaire avant remise, ou null sans remise. Il doit être supérieur à unitPrice. Si unitPrice est négatif, envoyez null ou une valeur négative. Quand unitPrice est null, il est repris de l'article du marché, quelle que soit la valeur envoyée.")] + $itemWrite['unitPriceInitial'],
				'price' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Montant. Avec locked à {value}, il est calculé d'après le prix unitaire, la quantité et le colisage, quelle que soit la valeur envoyée. Avec une autre valeur de locked, indiquez-le.", \selling\Item::PRICE)],
			],
			'selling\History' => [
				'event' => ['type' => 'string', 'description' => s("Nom de l'événement, sous sa forme lisible")],
			],
			'selling\Customer' => [
				// L'exemple de chaque champ passe la construction du client : le texte générique d'un champ libre y serait
				// refusé, le client d'exemple est un professionnel, qui n'a ni prénom, ni nom, ni nom de point de vente, et son
				// pays de facturation n'admet ni SIRET ni numéro de TVA
				'category' => [
					'type' => 'string',
					'enum' => [\selling\Customer::PRO, \selling\Customer::PRIVATE, \selling\Customer::COLLECTIVE],
					'example' => \selling\Customer::PRO,
					'description' => s("Catégorie du client, qui commande les champs acceptés en écriture. Dans chaque champ que cette catégorie n'a pas, envoyez null à la création (normal dans vatApplication) et la valeur que vous avez lue à la modification."),
				],
				'name' => ['type' => 'string', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Nom affiché du client. Envoyez-le pour un point de vente seulement, et laissez-le vide pour un particulier (firstName et lastName) ou un professionnel (commercialName).")],
				'firstName' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 30, 'nullable' => TRUE, 'example' => NULL, 'description' => s("Prénom, pour un particulier seulement")],
				'lastName' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 30, 'nullable' => TRUE, 'example' => NULL, 'description' => s("Nom de famille, pour un particulier seulement")],
				'commercialName' => ['type' => 'string', 'nullable' => TRUE, 'example' => 'Épicerie du centre', 'description' => s("Nom commercial, pour un professionnel seulement")],
				'contactName' => ['type' => 'string', 'nullable' => TRUE, 'example' => 'Jeanne Martin', 'description' => s("Nom de la personne à contacter, pour un professionnel seulement")],
				'siret' => ['type' => 'string', 'minLength' => 1, 'nullable' => TRUE, 'example' => NULL, 'description' => s("Numéro SIRET, pour un professionnel facturé en France seulement")],
				'phone' => ['type' => 'string', 'nullable' => TRUE, 'example' => '01 23 45 67 89', 'description' => s("Numéro de téléphone, écrit en chiffres, espaces et +")],
				'vatNumber' => ['type' => 'string', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Numéro de TVA intracommunautaire, pour un professionnel facturé dans l'Union européenne seulement")],
				'vatApplication' => [
					'type' => 'string',
					'enum' => [\selling\Customer::NORMAL, \selling\Customer::INTRACOM, \selling\Customer::EXTRACOM],
					'example' => \selling\Customer::NORMAL,
					'description' => s("TVA appliquée, à choisir pour un professionnel seulement (normal pour la TVA standard, intracom pour l'autoliquidation intracommunautaire, extracom pour l'exonération à l'exportation hors de l'Union européenne). Envoyez normal pour un particulier ou un point de vente."),
				],
				// La liste du Lib ne la porte que pour une structure qui facture, ce que le générateur ne lit pas
				'electronicAddress' => [
					'writeDoc' => ['gestures' => ['create', 'update'], 'example' => NULL, 'description' => s("Adresse de facturation électronique, pour un professionnel facturé en France seulement, avec son siret. Facultative, elle reste telle quelle quand le corps ne la contient pas.")],
				],
				'groups' => [
					'type' => 'array',
					'items' => ['type' => 'integer', 'format' => 'int64'],
					'example' => [],
					'description' => s("Groupes du client, pour un particulier ou un professionnel seulement. Identifiants d'éléments `{value}`, tous de la catégorie du client. Une liste vide le retire de tous ses groupes.", 'CustomerGroup'),
				],
				'walletEnabled' => ['type' => 'boolean', 'nullable' => TRUE, 'example' => FALSE, 'description' => s("Vrai pour ouvrir la cagnotte d'un particulier en le créant, faux ou null sinon. Lisez wallet dans la réponse pour savoir si elle est ouverte, null si elle ne l'est pas.")],
				'orderFormEmail' => $documentEmails(s("Adresses e-mail où partent les devis, à défaut email")),
				'deliveryNoteEmail' => $documentEmails(s("Adresses e-mail où partent les bons de livraison, à défaut email")),
				'invoiceEmail' => $documentEmails(s("Adresses e-mail où partent les factures, leurs relances et les liens de paiement, à défaut email")),
			],
		];

	}

	public static function apiRoutes(): array {

		// Une action qui ne lit pas le corps de la requête. Sans cette mention, la référence publie le
		// schéma d'écriture de la ressource, et annonce sept champs de facture à qui veut seulement
		// confirmer une facture.
		$sansCorps = fn(string $label) => ['label' => $label, 'body' => FALSE];

		$corps = fn(string $label, array $properties, array $required = []) => [
			'label' => $label,
			'body' => ['type' => 'object', 'properties' => $properties] + ($required === [] ? [] : ['required' => $required]),
		];

		$pdf = fn(string $label, string $description) => [
			'label' => $label,
			'response' => [
				'description' => $description,
				'contentType' => 'application/pdf',
				'schema' => ['type' => 'string', 'format' => 'binary'],
			],
		];

		$generated = fn(string $download) => [
			'description' => s("Le document généré."),
			'schema' => [
				'type' => 'object',
				'properties' => [
					'id' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du document")],
					'type' => ['type' => 'string', 'enum' => [\selling\Pdf::DELIVERY_NOTE, \selling\Pdf::ORDER_FORM]],
					'url' => ['type' => 'string', 'description' => s("Lien du document sur le site, qui demande d'y être connecté. Avec une clé d'API, téléchargez le PDF par {value}.", $download)],
				],
			],
		];

		$customer = ['customer' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'description' => s("Référence du client, ou null pour le retirer")]];

		$marketSaleItem = self::getMarketSaleItem();
		$marketSalePayment = self::getMarketSalePayment();
		$ticketSeal = s("Sceau du ticket, HMAC-SHA256 en minuscules de {value} sous le secret du service. key est la clé du service, sequence le numéro de la vente.", '{"action":"ticket","key":"…","sequence":1}');

		// PaymentTransactionLib::prepare() lit une liste sous la clé payments, et remplace l'état
		// complet : ce qui n'y figure plus est supprimé. Un règlement sans id est créé.
		$payments = ['payments' => [
			'type' => 'array',
			'description' => s("Liste complète des règlements voulus. Un règlement absent de la liste est supprimé, sauf s'il ne peut plus être modifié (`locked`). Envoyez une liste vide pour supprimer tous les règlements encore modifiables. Une liste qui reprend tous les règlements encore modifiables tels qu'ils sont enregistrés, sans en ajouter, ne change rien. L'appel est refusé, sans rien écrire, si une référence n'est pas celle d'un règlement de la vente ou de la facture (Payment::payments.unknown), si elle est envoyée deux fois (Payment::payments.repeated), si une clé est inconnue (property_unknown), si le statut d'un règlement manque (Payment::status.missing) ou si un règlement payé n'a pas de montant (Payment::amountIncludingVat.empty). Pour un abonnement en cours, il est refusé si le total réglé est inférieur au prix sans correspondre ni à des échéances entières, ni à ce que le client doit après l'annulation d'une livraison. Le code est Payment::passTooHigh si ce total dépasse ce que le client doit, et Payment::passPartial sinon. Pour un abonnement résilié, il est refusé si les règlements que vous ajoutez portent le total réglé au-dessus de ce que le client doit en tout (Payment::passTooHigh). Il est aussi refusé (Payment::concurrent) si les règlements changent pendant le traitement, par un autre remplacement ou par un paiement reçu d'un prestataire, ou si la vente ou la facture n'accepte plus de règlement. Un règlement ajouté entre votre dernière lecture et votre envoi n'est pas signalé, et il est supprimé s'il ne figure pas dans la liste."),
			'example' => [],
			'items' => [
				'type' => 'object',
				'required' => ['method', 'status'],
				'properties' => [
					'id' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'description' => s("Référence du règlement à modifier, parmi ceux de la vente ou de la facture, absente pour en créer un")],
					'method' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du mode de règlement")],
					'status' => ['type' => 'string', 'enum' => [\payment\Payment::NOT_PAID, \payment\Payment::PAID, \payment\Payment::FAILED], 'description' => s("Seul un règlement déjà en échec peut garder le statut failed, et il garde alors son montant enregistré, quel que soit le montant envoyé. Avec plusieurs règlements, en comptant ceux qui ne peuvent plus être modifiés, tous les autres sont payés, y compris un règlement en échec renvoyé avec un autre statut.")],
					'amountIncludingVat' => ['type' => 'number', 'nullable' => TRUE, 'description' => s("Montant TTC, obligatoire pour un règlement payé. Un nouveau règlement envoyé à 0 n'est pas enregistré.")],
					'paidAt' => ['type' => 'string', 'format' => 'date', 'nullable' => TRUE, 'description' => s("Date du règlement, obligatoire quand il est payé")],
					'transaction' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Avec un compte SumUp relié, un règlement par carte SumUp payé est rattaché au paiement SumUp du même montant et de la même date. S'il y en a plusieurs, la réponse est un refus qui liste leurs références. Renvoyez alors la requête avec celle du bon paiement dans ce champ.")],
				],
			],
		]];

		$productsList = ['productsList' => self::getProductsList()];

		// La facture et l'acompte lisent ces champs sous les mêmes règles
		$invoiceText = fn(string $property, string $description, string $example) => [
			$property => ['type' => 'string', 'minLength' => 1, 'maxLength' => \selling\Invoice::model()->getPropertyRange($property)[1], 'nullable' => TRUE, 'example' => $example, 'description' => $description]
		];

		$invoiceDate = ['date' => ['type' => 'string', 'format' => 'date', 'example' => '2026-04-15', 'description' => s("Date de facturation, au plus tard aujourd'hui et jamais avant celle de votre dernière facture")]];

		$invoiceDocument = [
			...$invoiceText('header', s("Texte affiché en haut de la facture, en HTML, null pour aucun"), '<p>Merci de votre confiance</p>'),
			...$invoiceText('footer', s("Texte affiché en bas de la facture, en HTML, null pour aucun"), '<p>Merci de votre confiance</p>'),
			'status' => ['type' => 'string', 'enum' => [\selling\Invoice::DRAFT, \selling\Invoice::CONFIRMED], 'description' => s("Une facture créée confirmée est numérotée et son document est généré aussitôt")],
		];

		return [

			'GET sellingConfiguration' => ['precondition' => []],
			'POST sale' => [
				'precondition' => [
					'accept_create' => s("Activez la structure juridique et configurez la TVA de votre structure pour créer une vente."),
				],
			],
			'PUT sale/{id}' => [
				'precondition' => [
					'accept_update' => s("Une ferme école ne peut pas modifier de vente."),
				],
			],
			'DELETE sale/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne pouvez supprimer une vente que tant qu'elle n'est ni livrée, ni réglée, ni facturée, même pour un acompte."),
				],
			],
			'POST saleItem' => [
				'precondition' => [
					'accept_create' => s("Vous ne pouvez changer ni les frais de port, ni les articles d'une vente livrée, annulée ou facturée."),
				],
			],
			'PUT saleItem/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez changer ni les frais de port, ni les articles d'une vente livrée, annulée ou facturée."),
				],
			],
			'DELETE saleItem/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne pouvez changer ni les frais de port, ni les articles d'une vente livrée, annulée ou facturée."),
				],
			],
			'POST customer' => [
				'precondition' => [
					'accept_create' => s("Une ferme école ou une AMAP fermée ne peut pas ajouter de client."),
				],
			],
			'PUT customer/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez pas modifier un client fusionné dans un autre, ni les clients d'une ferme école."),
				],
			],
			'DELETE customer/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne pouvez supprimer ni un client fusionné dans un autre, ni un client qui a eu une cagnotte, ni un client d'une ferme école."),
				],
			],
			// Le schéma que le générateur tire de la liste de création ne dit aucun champ obligatoire, et `status` et `sales`
			// y ont le type de la lecture, qui rend plus d'états
			'POST invoice' => [
				'body' => [
					'type' => 'object',
					'description' => s("La route lit les deux adresses de facturation électronique quand votre structure est établie en France et que le client est un professionnel facturé en France, et les autres champs dans tous les cas."),
					'required' => ['customer', 'sales', 'date', 'dueDate', 'paymentCondition', 'header', 'footer', 'status'],
					'properties' => [
						'customer' => ['type' => 'integer', 'format' => 'int64', 'example' => 1, 'description' => s("Client à facturer. Identifiant d'un élément `{value}`.", 'Customer')],
						'sales' => ['type' => 'array', 'minItems' => 1, 'items' => ['type' => 'integer', 'format' => 'int64'], 'example' => [1], 'description' => s("Références des ventes du client à facturer, livrées le même mois et, si vous en envoyez plusieurs, sans aucun règlement. Vous pouvez aussi facturer, seule, une vente confirmée ou préparée et payée en entier. Vous ne pouvez facturer un abonnement ou son avoir que seul, et jamais en brouillon.")],
						...$invoiceDate,
						'dueDate' => ['type' => 'string', 'format' => 'date', 'nullable' => TRUE, 'example' => '2026-04-15', 'description' => s("Date d'échéance, au plus tôt la date de facturation. Seul un avoir accepte null")],
						...self::getElectronicAddresses(),
						...$invoiceText('paymentCondition', s("Conditions de paiement, en HTML, null pour aucune"), '<p>Paiement à réception de la facture</p>'),
						...$invoiceDocument,
					],
				],
				'precondition' => [
					'structure_not_legal' => s("Complétez les informations légales de votre structure pour pouvoir facturer."),
					'accept_invoice' => s("Vous ne pouvez pas facturer un point de vente."),
				],
			],
			'PUT invoice/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez modifier qu'une facture en brouillon ou générée, tant qu'elle n'est pas envoyée."),
				],
			],
			'DELETE invoice/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne pouvez supprimer qu'une facture en brouillon."),
				],
			],

			'GET sale/{id}/itemsList' => ['resource' => 'selling\Item', 'label' => s("Lister les articles d'une vente")],
			'GET saleItemStats' => [
				'label' => s("Cumuler les ventes par produit sur une période"),
				'precondition' => [],
				'response' => [
					'description' => s("Les ventes livrées entre dateFrom et dateTo, deux jours compris et {max} jours au plus, cumulées par produit et par unité comme l'onglet Produits de l'analyse des ventes, la ligne la plus vendue en tête. Comptent les articles livrés des ventes, des marchés clos et des livraisons d'abonnement, sans les achats ni la souscription d'un abonnement, et un panier compte comme un panier, sans ses ingrédients. La route cumule les variantes d'un produit sur le produit principal. Un seul filtre à la fois : shop pour les ventes d'une boutique, comme l'onglet Boutiques, ce qui demande de gérer la structure ; market pour un marché ; profile = sale pour tout ce qui ne passe pas par la caisse, livraisons d'abonnement comprises, profile = market pour les seuls marchés. Sur une boutique collective, la route ne rend que les articles de la structure qui appelle. Sans le scope commercialisation.market:read, la route laisse les marchés hors du cumul et refuse les filtres market et profile = market. product garde un seul produit, et une variante passée compte pour son produit principal ; plant garde les produits d'une espèce. Vous pouvez combiner ces deux filtres entre eux et avec les autres. step découpe le cumul par mois (month) ou par semaine (week), une ligne par produit, unité et pas, rangées du plus ancien pas au plus récent, chacune avec le premier jour de son pas (date) : pour une évolution dans le temps, un seul appel sur toute la période remplace un appel par mois. Le premier pas peut commencer avant dateFrom, et ne compte alors que les ventes livrées à partir de dateFrom. Découpé, le cumul rend {lines} lignes au plus, et la route refuse au-delà : choisissez alors un produit ou une espèce, passez au mois ou raccourcissez la période.", ['max' => \selling\SellingSetting::PRODUCTS_PERIOD_MAX, 'lines' => \selling\SellingSetting::$productsStepLines]),
					'schema' => [
						'type' => 'object',
						'properties' => [
							'list' => [
								'type' => 'array',
								'items' => [
									'type' => 'object',
									'properties' => [
										'product' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du produit, principal pour une variante")],
										'productName' => ['type' => 'string'],
										'unit' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'description' => s("Référence de l'unité, null pour un produit vendu sans unité")],
										'unitShort' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Abréviation de l'unité")],
										'quantity' => ['type' => 'number', 'description' => s("Quantité vendue dans cette unité, colis déployés")],
										'priceExcludingVat' => ['type' => 'number', 'description' => s("Montant vendu hors taxes, remises déduites")],
										'average' => ['type' => 'number', 'nullable' => TRUE, 'description' => s("Prix moyen hors taxes de l'unité, null quand les retours annulent la quantité vendue")],
										'date' => ['type' => 'string', 'format' => 'date', 'description' => s("Premier jour du pas, le 1er du mois ou le lundi de la semaine, rendu seulement avec step")],
									],
								],
							],
						],
					],
				],
			],
			'GET saleItemSummary' => [
				'label' => s("Cumuler les produits à livrer sur une période"),
				'precondition' => [],
				'response' => [
					'description' => s("Les articles des commandes confirmées ou préparées dont la livraison tombe entre dateFrom et dateTo, deux jours compris et {max} jours au plus, cumulés par produit et par unité comme la synthèse des ventes d'un jour, par nom de produit. Comptent les commandes des boutiques, les ventes directes aux professionnels et aux particuliers et les livraisons d'abonnement. Un brouillon, un panier en cours, une commande annulée, expirée ou déjà livrée n'en sont pas, ni un marché, dont les ventes passent par la caisse le jour même, ni une ligne sans produit du catalogue. preparationStatus garde l'un des deux états, type les commandes des professionnels (pro) ou des particuliers (private). Par défaut, un panier compte comme un panier (composition = composition) ; composition = ingredient le remplace par les produits qu'il contient, comme le total à récolter du site. Un produit commandé dans deux unités a deux lignes. Sur une boutique collective, la route ne rend que les articles de la structure qui appelle.", ['max' => \selling\SellingSetting::PRODUCTS_PERIOD_MAX]),
					'schema' => [
						'type' => 'object',
						'properties' => [
							'list' => [
								'type' => 'array',
								'items' => [
									'type' => 'object',
									'properties' => [
										'product' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du produit")],
										'productLabel' => ['type' => 'string', 'description' => s("Nom du produit tel que la synthèse l'affiche, avec sa variété, et précédé du nom de son produit principal pour une variante")],
										'unit' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'description' => s("Référence de l'unité, null pour un produit vendu sans unité")],
										'unitShort' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Abréviation de l'unité")],
										'quantity' => ['type' => 'number', 'description' => s("Quantité à livrer dans cette unité, colis déployés")],
									],
								],
							],
						],
					],
				],
			],
			'PATCH sale/{id}/customer' => $corps(s("Modifier le client d'une vente"), ['customer' => ['nullable' => FALSE, 'description' => s("Référence du client. Si vous changez le client d'une commande de boutique sans livraison à domicile, l'adresse de livraison de la commande est effacée.")] + $customer['customer']]) + [
				'precondition' => [
					'accept_update_customer' => s("Vous ne pouvez plus changer le client d'une vente facturée, même pour un acompte, ni celui d'une vente clôturée ou liée à une boutique collective, un abonnement ou une cagnotte."),
				],
			],
			'PATCH sale/{id}/draft' => $sansCorps(s("Repasser une vente en brouillon")) + [
				'precondition' => [
					'accept_status' => s("Vous ne pouvez repasser en brouillon qu'une vente confirmée, livrée ou annulée, et pas encore facturée."),
				],
			],
			'PATCH sale/{id}/confirm' => $sansCorps(s("Confirmer une vente")) + [
				'precondition' => [
					'accept_status' => s("Vous ne pouvez confirmer qu'une vente qui n'est ni déjà confirmée ni clôturée."),
				],
			],
			'PATCH sale/{id}/prepare' => $sansCorps(s("Marquer une vente comme préparée")) + [
				'precondition' => [
					'accept_status' => s("Vous ne pouvez marquer comme préparée qu'une vente en brouillon ou confirmée."),
				],
			],
			'PATCH sale/{id}/deliver' => $sansCorps(s("Marquer une vente comme livrée")) + [
				'precondition' => [
					'accept_status' => s("Vous ne pouvez marquer comme livrée qu'une vente en brouillon, confirmée ou préparée."),
				],
			],
			'PATCH sale/{id}/cancel' => $sansCorps(s("Annuler une vente")) + [
				'precondition' => [
					'accept_status' => s("Vous ne pouvez annuler qu'une vente confirmée, préparée ou livrée, et pas encore facturée. Supprimez plutôt une vente en brouillon."),
				],
			],
			'PATCH sale/{id}/payments' => $corps(s("Remplacer les règlements d'une vente"), $payments, ['payments']) + [
				'precondition' => [
					'accept_update_payment' => s("Vous ne pouvez plus changer les règlements d'une vente annulée, clôturée ou facturée. Pour une vente facturée, changez ceux de sa facture."),
				],
			],
			'PATCH sale/{id}/neverPaid' => $sansCorps(s("Classer une vente en jamais réglée")) + [
				'precondition' => [
					'accept_never_paid' => s("Vous ne pouvez classer en jamais réglée qu'une vente sans règlement, qui n'est ni annulée, ni clôturée, ni facturée, ni déjà classée ainsi, ni celle d'un abonnement réglé par la cagnotte."),
				],
			],
			'PATCH sale/{id}/deliveryNote' => $corps(s("Générer le bon de livraison d'une vente"), [
				'deliveryNoteDate' => ['type' => 'string', 'format' => 'date', 'nullable' => TRUE, 'description' => s("Le bon prend la date de livraison de la vente si ce champ est absent ou null")],
				'deliveryNoteHeader' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Texte affiché en haut du bon, en HTML. Si ce champ est absent, l'en-tête configuré sur la structure est utilisé. Envoyez null pour un bon sans en-tête"), 'example' => '<p>Merci de votre confiance</p>'],
				'deliveryNoteFooter' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Texte affiché en bas du bon, en HTML. Si ce champ est absent, le pied configuré sur la structure est utilisé. Envoyez null pour un bon sans pied"), 'example' => '<p>Merci de votre confiance</p>'],
			]) + [
				'response' => $generated('GET sale/{id}/deliveryNote'),
				'precondition' => [],
			],
			'GET sale/{id}/deliveryNote' => $pdf(s("Télécharger le bon de livraison d'une vente"), s("Le PDF du bon de livraison, tel qu'il a été généré en dernier.")) + [
				'precondition' => [
					'no_document' => s("Générez d'abord le bon de livraison de cette vente."),
				],
			],
			'PATCH sale/{id}/sendDeliveryNote' => $sansCorps(s("Envoyer le bon de livraison d'une vente")) + [
				'precondition' => [],
			],
			'PATCH sale/{id}/orderForm' => $corps(s("Générer le bon de commande d'une vente"), [
				'orderFormValidUntil' => ['type' => 'string', 'format' => 'date', 'nullable' => TRUE],
				'orderFormPaymentCondition' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Conditions de paiement, en HTML. Si ce champ est absent, celles configurées sur la structure sont utilisées. Envoyez null pour un bon sans conditions de paiement"), 'example' => '<p>Paiement à la livraison</p>'],
				'orderFormHeader' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Texte affiché en haut du bon, en HTML. Si ce champ est absent, l'en-tête configuré sur la structure est utilisé. Envoyez null pour un bon sans en-tête"), 'example' => '<p>Merci de votre confiance</p>'],
				'orderFormFooter' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Texte affiché en bas du bon, en HTML. Si ce champ est absent, le pied configuré sur la structure est utilisé. Envoyez null pour un bon sans pied"), 'example' => '<p>Merci de votre confiance</p>'],
			]) + [
				'response' => $generated('GET sale/{id}/orderForm'),
				'precondition' => [],
			],
			'GET sale/{id}/orderForm' => $pdf(s("Télécharger le bon de commande d'une vente"), s("Le PDF de la dernière version générée du bon de commande.")) + [
				'precondition' => [
					'no_document' => s("Générez d'abord le bon de commande de cette vente."),
				],
			],
			'PATCH sale/{id}/sendOrderForm' => $sansCorps(s("Envoyer le bon de commande d'une vente")) + [
				'precondition' => [],
			],
			'PATCH sale/{id}/addProducts' => $corps(s("Ajouter des produits à une vente"), $productsList, ['productsList']) + [
				'precondition' => [
					'accept_create_items' => s("Vous ne pouvez plus ajouter de produits à une vente livrée, annulée ou facturée."),
				],
			],

			'GET marketStructureList' => [
				'label' => s("Lister les structures où la personne connectée à la caisse mobile encaisse"),
				'precondition' => [],
				'response' => [
					'description' => s("Réservé à l'application Caisse mobile, dont le jeton sert une personne et non une structure. Les structures où elle gère les ventes, avec leurs marchés en cours de vente. L'appel ne porte pas d'en-tête X-Structure."),
					'schema' => [
						'type' => 'object',
						'properties' => [
							'user' => [
								'type' => 'object',
								'description' => s("La personne connectée à la caisse mobile"),
								'properties' => [
									'firstName' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Prénom, ou null si le compte n'en a pas")],
									'lastName' => ['type' => 'string', 'description' => s("Nom de famille")],
								],
							],
							'list' => [
								'type' => 'array',
								'items' => [
									'type' => 'object',
									'properties' => [
										'id' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence de la structure, à poser dans l'en-tête X-Structure des appels suivants")],
										'name' => ['type' => 'string'],
										'logo' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Lien du logo de la structure")],
										'subscription' => ['type' => 'boolean', 'description' => s("Vrai si l'offre de la structure ouvre la caisse mobile. Sinon, les appels qui nomment la structure répondent 403 avec l'erreur subscription_required.")],
										'rights' => [
											'type' => 'object',
											'description' => s("Les gestes de la caisse que la personne peut faire dans la structure. Un geste refusé ici est refusé par le serveur."),
											'properties' => [
												'settings' => ['type' => 'boolean', 'description' => s("Modifier les réglages de la caisse")],
												'close' => ['type' => 'boolean', 'description' => s("Clôturer un marché")],
												'draftRecord' => ['type' => 'boolean', 'description' => s("Enregistrer la vente restée sur un poste de caisse qui ne répond plus")],
												'deviceReturnOthers' => ['type' => 'boolean', 'description' => s("Rendre le poste de caisse pris par une autre personne")],
												'deviceDeclareLost' => ['type' => 'boolean', 'description' => s("Déclarer perdu un poste de caisse qui n'a pas été rendu")],
												'setAside' => ['type' => 'boolean', 'description' => s("Reprendre ou écarter une vente mise de côté")],
												'paymentTerminal' => ['type' => 'boolean', 'description' => s("Connecter un terminal de paiement")],
											],
										],
										'markets' => ['type' => 'array', 'description' => s("Marchés en cours de vente"), 'items' => ['$ref' => '#/components/schemas/Market']],
									],
								],
							],
						],
					],
				],
			],
			'GET marketConfiguration' => [
				'label' => s("Lire les réglages de la caisse d'une structure"),
				'precondition' => [],
				'response' => [
					'description' => s("Ce que la caisse mobile lit à l'ouverture, pour la structure de l'en-tête X-Structure : les réglages de la caisse, les mentions de la structure à imprimer sur un ticket, les moyens de paiement qu'elle propose et les marchés en cours de vente. Relisez-la avant d'imprimer, et ne gardez pas les mentions d'une structure pour une autre."),
					'schema' => [
						'type' => 'object',
						'properties' => [
							'marketSaleClosing' => ['type' => 'integer', 'description' => s("Nombre de jours après la vente au bout duquel la caisse est clôturée automatiquement")],
							'marketSalePaymentMethod' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'description' => s("Référence du moyen de paiement proposé par défaut")],
							'marketSaleDefaultDecimal' => ['type' => 'string', 'enum' => [\selling\Configuration::NUMBER, \selling\Configuration::PRICE], 'description' => s("Valeur saisie par défaut pour un produit vendu au poids, la quantité ou le prix")],
							'marketSaleGroup' => ['type' => 'string', 'enum' => [\selling\Configuration::CATEGORY], 'nullable' => TRUE, 'description' => s("Groupage des produits dans la caisse, par catégorie ou null pour aucun")],
							'marketReceiptRollSize' => ['type' => 'string', 'enum' => [\selling\Configuration::SIZE_57, \selling\Configuration::SIZE_80], 'description' => s("Largeur du ticket de caisse imprimé")],
							'marketRound' => ['type' => 'boolean', 'description' => s("Vrai si une vente peut être arrondie aux 10 centimes inférieurs")],
							'marketRoundAuto' => ['type' => 'boolean', 'description' => s("Vrai si chaque vente est arrondie aux 10 centimes inférieurs, sans le bouton Arrondir. Ne peut être vrai que si marketRound l'est aussi : pour couper l'arrondi, envoyez les deux à faux")],
							'name' => ['type' => 'string', 'description' => s("Nom de la structure sur le ticket, son nom légal, ou son nom d'usage quand le nom légal manque")],
							'address' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Adresse légale de la structure sur le ticket, une ligne d'adresse par ligne de texte, ou null si elle n'est pas renseignée")],
							'siret' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("SIRET de la structure, ou null s'il n'est pas renseigné")],
							'vatNumber' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Numéro de TVA de la structure, ou null s'il n'est pas renseigné. Imprimez-le seulement sur une vente qui a la TVA (hasVat).")],
							'notReal' => ['type' => 'boolean', 'description' => s("Vrai pour une structure qui n'est pas réelle, par exemple une structure de test ou de formation. Imprimez alors « Document sans valeur » sur le ticket.")],
							'cutOff' => ['type' => 'boolean', 'description' => s("Vrai quand le site répond depuis une instance de démonstration ou d'essai. Imprimez alors « SANS VALEUR LÉGALE » sur le ticket, et cette mention seule, même si notReal est vrai.")],
							'paymentMethods' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/PaymentMethod']],
							'markets' => ['type' => 'array', 'description' => s("Marchés en cours de vente"), 'items' => ['$ref' => '#/components/schemas/Market']],
						],
					],
				],
			],
			'GET market/{id}/itemsList' => ['resource' => 'selling\Item', 'label' => s("Lister les articles proposés sur un marché")],
			'GET market/{id}/salesList' => ['resource' => 'selling\MarketSale', 'label' => s("Lister les ventes encaissées sur un marché")],
			'GET market/{id}/devicesList' => [
				'label' => s("Lister les services d'appareil ouverts sur un marché"),
				'precondition' => [],
				'response' => [
					'description' => s("Les services ouverts sur le marché, à lister dans marketDevices à la clôture. Un service déclaré perdu en fait partie tant que personne ne l'a rendu. La clé, l'empreinte et les ventes en attente d'un service ne figurent pas dans la réponse."),
					'schema' => [
						'type' => 'object',
						'properties' => [
							'count' => ['type' => 'integer'],
							'list' => [
								'type' => 'array',
								'items' => [
									'type' => 'object',
									'properties' => [
										'id' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du service")],
										'user' => [
											'type' => 'object',
											'description' => s("La personne qui a pris le service, sans nom quand son compte est fermé"),
											'properties' => [
												'id' => ['type' => 'integer', 'format' => 'int64'],
												'firstName' => ['type' => 'string', 'nullable' => TRUE],
												'lastName' => ['type' => 'string', 'nullable' => TRUE],
											],
										],
										'status' => ['type' => 'string', 'enum' => [\selling\MarketDevice::OPEN], 'description' => s("Toujours open, un service rendu ne figurant pas dans la liste")],
										'sequence' => ['type' => 'integer', 'description' => s("Dernier numéro de vente reçu du service")],
										'sales' => ['type' => 'integer', 'description' => s("Nombre de ventes que le service a fait entrer dans le marché")],
										'takenAt' => ['type' => 'string', 'format' => 'date-time', 'description' => s("Heure de la prise du service")],
										'lastSeenAt' => ['type' => 'string', 'format' => 'date-time', 'description' => s("Heure du dernier envoi reçu du service, ou de sa prise avant le premier envoi")],
										'lost' => ['type' => 'boolean', 'description' => s("Vrai si le service a été déclaré perdu")],
										'lostAt' => ['type' => 'string', 'format' => 'date-time', 'nullable' => TRUE, 'description' => s("Heure à laquelle le service a été déclaré perdu")],
									],
								],
							],
						],
					],
				],
			],
			'GET market/{id}/stats' => [
				'label' => s("Lire les chiffres d'un marché"),
				'precondition' => [],
				'response' => [
					'description' => s("Les chiffres de la page des ventes de la caisse, sur un marché ouvert comme clos. Les règlements par mode sont calculés sur les ventes payées tant que le marché n'est pas clos, puis ceux que la clôture a enregistrés. Les cumuls par article sont rendus par la liste des articles du marché."),
					'schema' => [
						'type' => 'object',
						'properties' => [
							'sales' => ['type' => 'integer', 'description' => s("Nombre de ventes payées")],
							'priceIncludingVat' => ['type' => 'number', 'nullable' => TRUE, 'description' => s("Montant TTC des ventes payées, null sur un marché qui n'a jamais ouvert")],
							'averageBasket' => ['type' => 'number', 'nullable' => TRUE, 'description' => s("Montant moyen d'une vente payée, avoirs exclus, null sous deux ventes")],
							'hours' => [
								'type' => 'array',
								'description' => s("Les ventes payées par heure de vente, de la première heure à la dernière, une heure sans vente comprise"),
								'items' => [
									'type' => 'object',
									'properties' => [
										'hour' => ['type' => 'string', 'description' => s("Heure, sur deux chiffres")],
										'sales' => ['type' => 'integer'],
										'turnover' => ['type' => 'number', 'description' => s("Montant TTC")],
									],
								],
							],
							'methods' => [
								'type' => 'array',
								'description' => s("Les règlements par mode"),
								'items' => [
									'type' => 'object',
									'properties' => [
										'method' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du moyen de paiement")],
										'methodName' => ['type' => 'string'],
										'sales' => ['type' => 'integer', 'description' => s("Nombre de ventes payées par ce mode, une vente réglée en deux modes comptant dans chacun")],
										'amountIncludingVat' => ['type' => 'number', 'description' => s("Montant encaissé par ce mode")],
									],
								],
							],
						],
					],
				],
			],
			'PATCH market/{id}/confirm' => $sansCorps(s("Confirmer un marché")) + [
				'precondition' => [
					'accept_status_confirmed' => s("Ce marché est déjà confirmé, ouvert à la vente ou clôturé."),
				],
			],
			'PATCH market/{id}/draft' => $sansCorps(s("Repasser un marché en brouillon")) + [
				'precondition' => [
					'accept_status_draft' => s("Ce marché est déjà en brouillon, ouvert à la vente ou clôturé."),
				],
			],
			'PATCH market/{id}/open' => $sansCorps(s("Ouvrir la caisse d'un marché")) + [
				'precondition' => [
					'accept_status_selling' => s("Vous ne pouvez ouvrir à la vente qu'un marché confirmé, ou terminé sans être clôturé, à partir du jour du marché."),
					'market_school' => s("Une ferme école ne peut pas ouvrir de marché à la vente."),
				],
			],
			'PATCH market/{id}/close' => $corps(s("Clôturer un marché, ce qui est refusé tant qu'une vente en cours a un montant différent de zéro"), [
				'marketDevices' => [
					'type' => 'array',
					'items' => ['type' => 'integer', 'format' => 'int64'],
					'example' => [],
					'description' => s("Références des services d'appareil ouverts sur le marché, rendues par `{value}`. La clôture est refusée (Market::deviceOpen) si l'un d'eux manque. Vous pouvez omettre ce champ quand aucun service n'est ouvert.", 'market/{id}/devicesList'),
				],
			]) + [
				'precondition' => [
					'market_not_selling' => s("Vous ne pouvez clôturer qu'un marché ouvert à la vente."),
					'market_school' => s("Une ferme école ne peut pas clôturer de marché."),
				],
			],
			'PATCH market/{id}/addProducts' => $corps(s("Ajouter des articles à un marché"), ['productsList' => self::getProductsListMarket()], ['productsList']) + [
				'precondition' => [
					'accept_create_items' => s("Vous ne pouvez ajouter des articles qu'à un marché en préparation ou ouvert à la vente."),
				],
				'response' => [
					'description' => s("Le marché, avec tous ses articles dans items. Un produit que le marché propose déjà n'est pas ajouté une seconde fois. Son article reste tel quel, même si vous envoyez un autre prix, et la réponse contient son id et son prix enregistré. Il en va de même d'un article sans produit dont le nom est déjà pris, sans tenir compte des majuscules ni des accents. Vous pouvez donc renvoyer un appel resté sans réponse. Pour changer un prix, utilisez `{value}`.", 'PATCH market/{id}/prices'),
					'schema' => ['$ref' => '#/components/schemas/Market'],
				],
			],
			'PATCH market/{id}/prices' => $corps(s("Modifier les prix affichés sur un marché"), [
				'prices' => [
					'type' => 'array',
					'description' => s("Un article sans prix est laissé tel quel, la liste peut donc porter tous les articles du marché. L'appel est refusé, sans rien écrire, si une clé est inconnue (property_unknown)."),
					'example' => [['item' => 1, 'unitPrice' => 2.5]],
					'items' => [
						'type' => 'object',
						'properties' => [
							'item' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Article du marché, l'un de ceux de `{route}`. Identifiant d'un élément `{value}`.", ['route' => 'market/{id}/itemsList', 'value' => 'Item'])],
							'unitPrice' => ['type' => 'number', 'nullable' => TRUE, 'description' => s("Prix unitaire affiché à l'étal")],
						],
						'required' => ['item'],
					],
				],
			], ['prices']) + [
				'precondition' => [
					'market_not_selling' => s("Vous ne pouvez changer les prix que d'un marché ouvert à la vente."),
				],
			],

			'POST invoice/deposit' => $corps(s("Facturer un acompte encaissé"), [
				'payment' => ['type' => 'integer', 'format' => 'int64', 'example' => 1, 'description' => s("Règlement encaissé d'avance sur une vente. La facture est au montant de ce règlement et au nom du client de la vente. Identifiant d'un élément `{value}`.", 'Payment')],
				...$invoiceDate,
				...self::getElectronicAddresses(),
				...$invoiceDocument,
			], ['payment', 'date', 'header', 'footer', 'status']) + [
				'precondition' => [
					'structure_not_legal' => s("Complétez les informations légales de votre structure pour pouvoir facturer."),
					'accept_deposit' => s("Vous ne pouvez facturer en acompte qu'un règlement payé d'une vente."),
					'accept_generate_deposit' => s("Vous ne pouvez facturer un acompte que sur une vente confirmée ou préparée, partiellement réglée et pas encore en comptabilité."),
				],
			],
			'GET invoice/{id}/download' => $pdf(s("Télécharger une facture"), s("Le PDF de la facture. Celui d'un brouillon est construit à la demande.")) + [
				'precondition' => [
					'no_document' => s("Le document de cette facture n'est pas disponible. Pour une facture confirmée, il le sera à la fin de sa génération."),
				],
			],
			'PATCH invoice/{id}/confirm' => $sansCorps(s("Confirmer une facture")) + [
				'precondition' => [
					'accept_status_confirmed' => s("Vous ne pouvez confirmer qu'une facture en brouillon."),
				],
			],
			'PATCH invoice/{id}/cancel' => $sansCorps(s("Annuler une facture")) + [
				'precondition' => [
					'accept_status_canceled' => s("Vous ne pouvez annuler qu'une facture générée, tant qu'elle n'est ni envoyée ni en comptabilité."),
				],
			],
			'PATCH invoice/{id}/regenerate' => $corps(s("Régénérer le document d'une facture"), [
				'dueDate' => ['type' => 'string', 'format' => 'date', 'nullable' => TRUE, 'example' => '2026-04-15', 'description' => s("La facture garde son échéance si ce champ est absent. Il ne peut être null que sur une facture d'avoir")],
				'paymentCondition' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Conditions de paiement, en HTML, null pour aucune. Absentes, elles restent telles quelles.")],
				'header' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Texte affiché en haut de la facture, en HTML, null pour aucun. Absent, il reste tel quel.")],
				'footer' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Texte affiché en bas de la facture, en HTML, null pour aucun. Absent, il reste tel quel.")],
			]) + [
				'precondition' => [
					'accept_regenerate' => s("Vous ne pouvez régénérer qu'une facture en brouillon ou générée, tant qu'elle n'est pas envoyée."),
				],
			],
			'PATCH invoice/{id}/send' => $sansCorps(s("Envoyer une facture par email")) + [
				'precondition' => [
					'accept_send_email' => s("Vous ne pouvez envoyer une facture qu'une fois, quand son document est généré."),
				],
			],
			'PATCH invoice/{id}/remind' => $sansCorps(s("Relancer une facture impayée")) + [
				'precondition' => [
					'accept_reminder' => s("Vous ne pouvez relancer qu'une facture impayée dont l'échéance est passée, ou la facture d'un abonnement, même réglée en partie, dont une échéance est en retard. Une deuxième relance demande que vous l'ayez permise, et que le délai choisi soit écoulé depuis la première. Vous ne pouvez pas relancer la facture d'un abonnement dont un avoir déduit la totalité."),
				],
			],
			'PATCH invoice/{id}/payments' => $corps(s("Remplacer les règlements d'une facture"), $payments, ['payments']) + [
				'precondition' => [
					'accept_update_payment' => s("Vous ne pouvez changer les règlements que d'une facture générée, qui n'est ni un acompte ni transmise par la facturation électronique."),
				],
			],
			'PATCH invoice/{id}/neverPaid' => $sansCorps(s("Classer une facture en jamais réglée")) + [
				'precondition' => [
					'accept_never_paid' => s("Vous ne pouvez classer en jamais réglée qu'une facture générée sans règlement, qui n'est ni un acompte, ni transmise par la facturation électronique, ni déjà classée ainsi."),
				],
			],

			'GET sharedSale/{id}/salesList' => ['resource' => 'selling\Sale', 'label' => s("Lister les ventes des producteurs d'une commande groupée")],
			'GET sharedSale/{id}/itemsList' => ['resource' => 'selling\Item', 'label' => s("Lister les articles des ventes des producteurs d'une commande groupée")],

			'GET shopDate/{id}/salesList' => ['resource' => 'selling\Sale', 'label' => s("Lister toutes les ventes d'une date de vente, y compris celles saisies par les producteurs")],
			'GET shopDate/{id}/itemsList' => ['resource' => 'selling\Item', 'label' => s("Lister les articles de toutes les ventes d'une date de vente")],

			// Le schéma que le générateur tire de la liste de création réunit les champs d'une vente, d'un marché et d'une
			// composition, et la route lit `product` hors de cette liste
			'POST composition' => [
				'body' => [
					'type' => 'object',
					'required' => ['product', 'deliveredAt', 'productsList'],
					'properties' => [
						'product' => ['type' => 'integer', 'format' => 'int64', 'example' => 1, 'description' => s("Produit à composer, de type `composition` ou `basket`. Identifiant d'un élément `{value}`.", 'Product')],
						'deliveredAt' => self::getCompositionDate(),
						...$productsList,
					],
				],
			],
			'GET composition/{id}/itemsList' => ['resource' => 'selling\CompositionItem', 'label' => s("Lister les ingrédients d'une composition")],
			'PATCH composition/{id}/addProducts' => $corps(s("Ajouter des produits à une composition"), $productsList, ['productsList']) + [
				'precondition' => [
					'accept_create_items' => AlertUi::getError('Sale::deliveredAt.compositionTooLate', []),
				],
			],

			'POST marketDevice' => $corps(s("Prendre le service d'un appareil de caisse sur un marché"), [
				'market' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du marché en cours de vente")],
				'key' => ['type' => 'string', 'format' => 'uuid', 'description' => s("Identifiant du service, un uuid v4 en minuscules tiré par l'appareil pour ce service seul")],
				'secret' => ['type' => 'string', 'description' => s("Secret du service, 32 octets aléatoires en 64 caractères hexadécimaux minuscules tirés par l'appareil pour ce service seul. Il scelle chaque vente envoyée et n'est jamais rendu.")],
			], ['market', 'key', 'secret']) + [
				'precondition' => [
					'market_not_selling' => s("Vous ne pouvez ouvrir un poste de caisse que sur un marché ouvert à la vente."),
					'market_school' => s("Une ferme école ne peut pas ouvrir de poste de caisse."),
					'market_online' => AlertUi::getError('MarketDevice::market.online', []),
					'market_device_limit' => s("Le nombre maximal de postes de caisse est atteint sur ce marché."),
					'market_device_key_taken' => s("Cette clé est déjà prise par un autre poste de caisse."),
					'market_device_key_returned' => AlertUi::getError('MarketDevice::key.returned', []),
				],
			],
			'PATCH marketDevice/{id}/return' => $corps(s("Rendre le service d'un appareil de caisse"), [
				'sequence' => ['type' => 'integer', 'description' => s("Numéro de la dernière vente envoyée par l'appareil sur ce service, 0 s'il n'en a envoyé aucune")],
				'pending' => ['type' => 'integer', 'description' => s("Nombre de ventes que l'appareil garde encore à envoyer, qui doit être 0")],
			], ['sequence', 'pending']) + [
				'precondition' => [
					'market_device_pending' => AlertUi::getError('MarketDevice::pending.notEmpty', []),
				],
			],
			// Refusé en 400 par MarketDevice::lost, jamais en 412
			'PATCH marketDevice/{id}/lost' => $sansCorps(s("Déclarer perdu un appareil de caisse resté ouvert à la clôture du marché")) + [
				'precondition' => [],
			],
			'PATCH marketDevice/{id}/ticket' => $corps(s("Dire que le ticket d'une vente envoyée par un appareil de caisse est sorti"), [
				'sequence' => ['type' => 'integer', 'example' => 1, 'description' => s("Numéro de la vente, envoyée par ce service, même rendu")],
				'ticketSeal' => ['type' => 'string', 'example' => '9f2c4b7e1a6d8035c9e4f7b2a1d6083e5c7f9b2d4a6e8013f5c7b9d1e3a5f708', 'description' => $ticketSeal],
			], ['sequence', 'ticketSeal']) + [
				'response' => [
					'description' => s("Le service. Une réponse 200 dit que la vente est fermée, ou qu'elle le sera si vous la reprenez d'une mise de côté. Une vente annulée sur le site et un avoir reçoivent aussi 200, sans changer : ils n'ont pas de ticket. Tout ticket suivant est un duplicata, et le mode de règlement ne change plus. Envoyez la vente, puis cette requête, puis un avoir ou une demande d'e-mail. Trois refus sont définitifs, et vous cessez alors de renvoyer la requête. Ce sont unknown_sale, en 404, ticket_seal et ticket_corrected, en 412. Un refus 400 dit que la requête est mal formée. Corrigez-la avant de la renvoyer. Pour tout autre refus, renvoyez-la telle quelle."),
					'schema' => ['$ref' => '#/components/schemas/MarketDevice'],
				],
				'precondition' => [
					'ticket_seal' => AlertUi::getError('MarketDevice::ticketSeal', []),
					'ticket_corrected' => AlertUi::getError('Sale::marketCorrected', []),
				],
			],
			'PATCH marketDevice/{id}/replacePayment' => $corps(s("Remplacer le mode d'un règlement d'une vente envoyée par un appareil de caisse"), [
				'sale' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Référence d'une vente du marché, encaissée par ce service ou par un autre, sous un service ouvert. Absente ou nulle quand la vente est désignée par sequence.")],
				'sequence' => ['type' => 'integer', 'nullable' => TRUE, 'example' => 1, 'description' => s("Numéro d'une vente envoyée par ce service, même rendu. Absent ou nul quand la vente est désignée par sale.")],
				'from' => ['type' => 'integer', 'format' => 'int64', 'example' => 3, 'description' => s("Référence du mode que porte le règlement à remplacer")],
				'to' => ['type' => 'integer', 'format' => 'int64', 'example' => 4, 'description' => s("Référence du mode qui le remplace, parmi ceux de la caisse, cagnotte exceptée")],
				'replacedAt' => ['type' => 'string', 'example' => '2026-04-15 09:30:00', 'description' => s("Heure locale du geste sur l'appareil, au format AAAA-MM-JJ HH:MM:SS")],
				'replaceSeal' => ['type' => 'string', 'example' => '3d8a1f6c5b2e9074d1c8f3a6b9e2057d4c7f1a8b6e3d9052c4f7a1b8d6e30952', 'description' => s("Sceau du remplacement, HMAC-SHA256 en minuscules de sa forme scellée sous le secret du service")],
			], ['from', 'to', 'replacedAt', 'replaceSeal']) + [
				'response' => [
					'description' => s("La vente, avec ses règlements après le remplacement. Renvoyer le même remplacement donne la même réponse. Quand la vente a été retrouvée et le sceau accepté, un refus contient aussi, dans data.payments, les règlements enregistrés pour cette vente, au format du champ payments. Une erreur d'interblocage (market_device_retry) n'en contient pas."),
					'schema' => ['$ref' => '#/components/schemas/MarketSale'],
				],
				'precondition' => [
					'market_device_returned' => AlertUi::getError('MarketDevice::replaceService', []),
					'replace_seal' => s("Ce changement de mode de règlement ne vient pas de l'appareil qui a ouvert ce poste de caisse."),
					'replace_wallet' => s("Passez ce règlement en cagnotte depuis la caisse, devant le client."),
					'replace_closed' => s("Le mode de règlement de cette vente ne peut plus changer."),
					'replace_target' => s("Ce mode de règlement n'est pas proposé par la caisse."),
					'replace_exists' => s("La vente a déjà un règlement dans ce mode."),
					'replace_not_updatable' => s("Ce règlement ne peut plus changer de mode, car il est déjà encaissé ou réglé par carte bancaire."),
					'replace_sumup' => s("Ce règlement est déjà repris par le cahier de caisse, la banque ou la comptabilité. Il ne peut plus passer en carte bancaire par SumUp."),
				],
			],

			'POST marketSale' => $corps(s("Ouvrir une vente en caisse sur un marché"), [
				'market' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du marché en cours de vente")],
				'key' => ['type' => 'string', 'format' => 'uuid', 'description' => s("Identifiant du service de l'appareil de caisse sur ce marché, celui de sa prise de service")],
				'pending' => ['type' => 'integer', 'description' => s("Nombre de ventes que l'appareil garde encore à envoyer")],
				'marketSequence' => ['type' => 'integer', 'description' => s("Numéro de la vente sur l'appareil, entier compté à partir de 1 sur chaque marché, obligatoire avec une clé")],
				'marketChainHash' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Empreinte sha256 en minuscules de la vente, chaînée sur celle de la vente précédente de l'appareil")],
				'soldAt' => ['type' => 'string', 'description' => s("Heure locale de la vente sur l'appareil, au format AAAA-MM-JJ HH:MM:SS, obligatoire avec une clé. Antérieure au jour du marché ou postérieure à l'envoi, elle est remplacée par l'heure d'envoi.")],
				'discountPercent' => ['type' => 'integer', 'description' => s("Remise de la vente en pourcentage, 0 sans remise, obligatoire avec une clé")],
				'discountValue' => ['type' => 'integer', 'description' => s("Remise de la vente en centimes, 0 sans remise, obligatoire avec une clé")],
				'round' => ['type' => 'boolean', 'description' => s("Arrondi de caisse aux 10 centimes inférieurs, obligatoire avec une clé")],
				'customer' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du client de la vente, un particulier de la structure. Absent pour une vente sans client, jamais null. Un client désactivé, supprimé ou qui n'est pas un particulier fait enregistrer la vente sans client ; un client absorbé par une fusion, sous le client conservé.")],
				'items' => [
					'type' => 'array',
					'description' => s("Les lignes de la vente, de 1 à {value}, obligatoires avec une clé. Un article du marché n'y figure qu'une fois.", \selling\SellingSetting::MARKET_SALE_ITEMS),
					'items' => $marketSaleItem,
				],
				'payments' => [
					'type' => 'array',
					'description' => s("Les règlements de la vente, de 1 à {value}, obligatoires avec une clé. Ils soldent la vente au centime. Un règlement en cagnotte débite celle du client, sous zéro quand son solde ne suffit pas. Montrez le solde au vendeur avant, par le champ wallet de {route}. La cagnotte est réservée à l'application de caisse de Ouvretaferme. Avec une clé personnelle ou une autre application, une vente réglée par la cagnotte est gardée hors des totaux et la réponse est 202.", ['value' => \selling\SellingSetting::MARKET_SALE_PAYMENTS, 'route' => 'GET customer/{id}']),
					'items' => $marketSalePayment,
				],
				'corrects' => [
					'type' => 'object',
					'description' => s("Présent sur un avoir seulement. Le numéro et le sceau de la vente payée qu'il annule, encaissée par ce service ou par un autre du même marché. L'avoir est l'opposé exact du champ correction de {value} : mêmes lignes dans le même ordre avec number et price opposés, unitPrice inchangé, règlements opposés, même client, même remise en pourcentage. Ne rendez l'argent au client qu'après une réponse 201, ou 200 au renvoi. Après une réponse 202, cet avoir n'annule rien. Refusé avec unsealedKey.", 'GET marketSale/{id}'),
					'properties' => self::getMarketSaleLink(),
				],
				'creditNote' => [
					'type' => 'object',
					'description' => s("Présent sur la vente qui remplace une vente annulée. Le numéro et le sceau de l'avoir, envoyé avant elle par le même service. Reçue avant son avoir, elle est gardée hors des totaux et la réponse est 202. Refusé avec corrects ou unsealedKey."),
					'properties' => self::getMarketSaleLink(),
				],
				'marketSeal' => ['type' => 'string', 'description' => s("Sceau de la vente, HMAC-SHA256 en minuscules de sa forme scellée sous le secret du service, obligatoire avec une clé")],
				'ticketSeal' => ['type' => 'string', 'description' => s("Présent quand l'appareil a déjà imprimé le ticket de la vente. La même valeur que pour {value}. La réponse contient alors ticket, vrai quand le serveur a pris l'information, en 200, 201 et 202. S'il est faux, renvoyez-la par {value}. Une valeur fausse ne fait pas refuser la vente.", 'PATCH marketDevice/{id}/ticket')],
				'unsealedKey' => ['type' => 'string', 'description' => s("Clé sous laquelle l'appareil avait déclaré cette vente sans sceau, de la même forme que key sur POST marketSaleUnsealed. Encore en attente, la vente déclarée est remplacée par celle-ci. Déjà ajoutée au marché ou laissée en dehors, celle-ci est gardée hors des totaux et la réponse est 202. Une clé d'un autre marché ou d'une autre personne est ignorée.")],
			], ['market']) + [
				'precondition' => [
					'market_not_selling' => s("Vous ne pouvez encaisser une vente que sur un marché ouvert à la vente."),
					'market_school' => AlertUi::getError('Sale::market.write', []),
					'market_device_no_service' => AlertUi::getError('MarketDevice::service.required', []),
					'market_device_unsealed' => AlertUi::getError('MarketDevice::unsealed', []),
					'market_device_set_aside_limit' => AlertUi::getError('MarketDeviceSetAside::limitReached', []),
				],
			],

			'POST marketSaleUnsealed' => $corps(s("Déclarer une vente encaissée sans sceau"), [
				'key' => ['type' => 'string', 'description' => s("Clé de la vente, 32 caractères hexadécimaux minuscules tirés par l'appareil pour elle seule")],
				'market' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du marché, en vente ou clôturé")],
				'marketDevice' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du service que l'appareil avait pris, s'il en connait un. Un service qui n'est pas un service de ce marché pris par la personne de la clé d'API est ignoré.")],
				'reason' => ['type' => 'string', 'enum' => [\selling\MarketDeviceSetAside::SECRET_MISSING, \selling\MarketDeviceSetAside::SERVICE_UNANSWERED], 'description' => s("secret-missing quand l'appareil ne reconnait plus son service, service-unanswered quand la prise du service n'a jamais été reçue")],
				'soldAt' => ['type' => 'string', 'description' => s("Heure locale de la vente sur l'appareil, au format AAAA-MM-JJ HH:MM:SS")],
				'discountPercent' => ['type' => 'integer', 'description' => s("Remise de la vente en pourcentage, 0 sans remise")],
				'discountValue' => ['type' => 'integer', 'description' => s("Remise de la vente en centimes, 0 sans remise")],
				'round' => ['type' => 'boolean', 'description' => s("Arrondi de caisse aux 10 centimes inférieurs")],
				'customer' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du client de la vente, absente pour une vente sans client. Un client d'une autre structure est refusé.")],
				'items' => [
					'type' => 'array',
					'description' => s("Les lignes de la vente, de 1 à {value}, gardées telles qu'elles sont envoyées. Un article d'une autre structure est refusé.", \selling\SellingSetting::MARKET_SALE_ITEMS),
					'items' => $marketSaleItem,
				],
				'payments' => [
					'type' => 'array',
					'description' => s("Les règlements de la vente, de 0 à {value}, sans paiement par carte passé au terminal. Un mode de règlement d'une autre structure est refusé.", \selling\SellingSetting::MARKET_SALE_PAYMENTS),
					'items' => $marketSalePayment,
				],
				'total' => ['type' => 'integer', 'description' => s("Total que le vendeur a vu, en centimes, négatif pour une consigne rendue")],
			], ['key', 'market', 'reason', 'soldAt', 'discountPercent', 'discountValue', 'round', 'items', 'payments', 'total']) + [
				'precondition' => [
					'market_school' => AlertUi::getError('Sale::market.write', []),
					'unsealed_limit' => s("Le nombre maximal de ventes déclarées en attente sur ce marché est atteint. La vente reste sur l'appareil de caisse."),
				],
			],
			'POST marketSale/notPaid' => $corps(s("Mettre en paiement différé une vente de caisse"), [
				'market' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du marché en cours de vente. Identifiant d'un élément `Market`.")],
				'key' => ['type' => 'string', 'format' => 'uuid', 'description' => s("Identifiant du service que la personne connectée a pris sur ce marché, ouvert")],
				'customer' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du client, un particulier actif de la structure. Absent, désactivé, absorbé par une fusion, professionnel ou d'une autre structure, il est refusé. Identifiant d'un élément `Customer`.")],
				'createdAt' => ['type' => 'string', 'description' => s("Heure locale où la vente a été commencée sur l'appareil, au format AAAA-MM-JJ HH:MM:SS, facultative. Antérieure au jour du marché ou postérieure à l'envoi, elle est remplacée par l'heure d'envoi.")],
				'discountPercent' => ['type' => 'integer', 'description' => s("Remise de la vente en pourcentage, 0 sans remise")],
				'discountValue' => ['type' => 'integer', 'description' => s("Remise de la vente en centimes, 0 sans remise")],
				'round' => ['type' => 'boolean', 'description' => s("Arrondi de caisse aux 10 centimes inférieurs, refusé si la caisse n'arrondit pas")],
				'items' => [
					'type' => 'array',
					'description' => s("Les lignes de la vente, de 1 à {value}. Un article du marché n'y figure qu'une fois.", \selling\SellingSetting::MARKET_SALE_ITEMS),
					'items' => $marketSaleItem,
				],
				'total' => ['type' => 'integer', 'description' => s("Total que le vendeur a vu, en centimes. Il doit être égal au centime près au total calculé par le serveur.")],
				'notPaidKey' => ['type' => 'string', 'description' => s("Clé de l'envoi, facultative, 32 caractères hexadécimaux minuscules tirés par un générateur cryptographique pour cet envoi seul. Le même envoi renvoyé sous la même clé par la même personne rend la vente du premier, en 200. La même clé sous un autre contenu, sur un autre marché, par une autre personne ou pour une autre structure est refusée en 409 key_conflict.")],
			], ['market', 'key', 'customer', 'discountPercent', 'discountValue', 'round', 'items', 'total']) + [
				'response' => [
					'description' => s("La vente est créée livrée, sans règlement, au nom du client, hors du marché et de ses totaux, en 201. Vous la lisez ensuite par {value}. Un refus n'écrit rien. Le même envoi renvoyé sous la même clé rend 200 et la même réponse, sans seconde vente ; sans clé, il crée une seconde vente.", 'sale/{id}'),
					'schema' => [
						'type' => 'object',
						'properties' => [
							'id' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence de la vente")],
							'notPaidKey' => ['type' => 'string', 'description' => s("La clé de l'envoi, présente quand l'envoi en portait une")],
						],
					],
				],
				'precondition' => [
					'market_not_selling' => s("Vous ne pouvez mettre une vente en paiement différé que sur un marché ouvert à la vente."),
					'market_school' => AlertUi::getError('Sale::market.write', []),
					'market_device_no_service' => AlertUi::getError('MarketDevice::service.required', []),
				],
			],
			'POST marketSaleUnsealed/{id}/manual' => $sansCorps(s("Dire qu'une vente déclarée a été refaite autrement")) + [
				'precondition' => [],
			],
			'GET marketSale/{id}/itemsList' => ['resource' => 'selling\MarketSaleItem', 'label' => s("Lister les articles d'une vente en caisse")],
			'PATCH marketSale/{id}/payment' => $corps(s("Poser un mode de règlement sur une vente en caisse"), [
				'method' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du mode de règlement")],
				'amount' => ['type' => 'number', 'description' => s("Montant réglé par ce moyen. Absent, il solde la vente.")],
			], ['method']) + [
				'precondition' => [
					'accept_market_sale_update' => s("Vous ne pouvez changer les règlements que d'une vente en cours."),
				],
			],
			'DELETE marketSale/{id}/payment' => $sansCorps(s("Retirer un mode de règlement d'une vente en caisse")) + [
				'precondition' => [
					'accept_market_sale_update' => s("Vous ne pouvez changer les règlements que d'une vente en cours."),
				],
			],
			'PATCH marketSale/{id}/discount' => $corps(s("Appliquer une remise à une vente en caisse"), [
				'discountValue' => ['type' => 'number', 'nullable' => TRUE, 'description' => s("Remise du vendeur en euros, sans l'arrondi de caisse, null pour la retirer")],
				'discountPercent' => ['type' => 'number', 'nullable' => TRUE, 'description' => s("Remise en pourcentage, null pour la retirer")],
			]) + [
				'precondition' => [
					'accept_market_discount' => s("Vous ne pouvez plus changer la remise d'une vente réglée ou clôturée."),
				],
			],
			'PATCH marketSale/{id}/round' => $sansCorps(s("Arrondir une vente en caisse")) + [
				'precondition' => [
					'sale_not_open' => s("Vous ne pouvez arrondir qu'une vente en cours."),
					'market_round_disabled' => s("L'arrondi des ventes aux 10 centimes n'est pas activé dans les réglages de la caisse."),
				],
			],
			'PATCH marketSale/{id}/pay' => $sansCorps(s("Encaisser une vente en caisse")) + [
				'precondition' => [
					'accept_market_sale_update' => s("Vous ne pouvez encaisser qu'une vente en cours."),
				],
			],
			'PATCH marketSale/{id}/customer' => $corps(s("Attribuer un client à une vente en caisse"), $customer) + [
				'precondition' => [
					'accept_update_customer' => s("Vous ne pouvez plus changer le client de cette vente."),
				],
			],
			'PATCH marketSale/{id}/ticket' => $corps(s("Envoyer le ticket de caisse d'une vente"), [
				'email' => ['type' => 'string', 'format' => 'email', 'description' => s("Adresse du destinataire")],
				'requestedAt' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Instant de la demande sur l'appareil, en millisecondes depuis le 1er janvier 1970. La même demande renvoyée rend la vente sans second e-mail, une demande à un autre instant envoie un duplicata.")],
			], ['email', 'requestedAt']) + [
				'response' => [
					'description' => s("La vente, que l'envoi ferme. Une réponse 200 dit que l'e-mail part, ou que la même demande l'a déjà fait partir. Le serveur refuse en 400, sans fermer la vente ni rien envoyer, quand la structure n'est pas installée (Structure::notInstalled), quand la vente porte un avoir (Sale::marketCorrected) et sur une installation qui n'envoie pas d'e-mail (Mail::closed). Une fois la structure installée ou l'e-mail rouvert, vous pouvez renvoyer la même demande."),
					'schema' => ['$ref' => '#/components/schemas/MarketSale'],
				],
				'precondition' => [
					'accept_send_ticket' => s("Vous ne pouvez envoyer le ticket que d'une vente terminée."),
				],
			],
			'PATCH marketSale/{id}/closeTicket' => $corps(s("Imprimer le ticket d'une vente encaissée par un autre appareil"), [
				'ticketKey' => ['type' => 'string', 'example' => '4b1f0c92d7e8a3650f9b2c4d6e8a1057', 'description' => s("Clé de l'impression, 32 caractères hexadécimaux minuscules tirés par un générateur cryptographique pour cette impression seule. La même requête renvoyée par la même personne reçoit la même réponse pendant deux jours.")],
			], ['ticketKey']) + [
				'response' => [
					'description' => s("La vente, désormais fermée, avec deux champs de plus. Aucun e-mail ne part. Attendez cette réponse avant d'imprimer. Pour une vente encaissée par l'appareil qui imprime, utilisez {value}.", 'PATCH marketDevice/{id}/ticket'),
					'schema' => [
						'allOf' => [
							['$ref' => '#/components/schemas/MarketSale'],
							[
								'type' => 'object',
								'properties' => [
									'ticket' => ['type' => 'string', 'enum' => [MarketLib::TICKET_ORIGINAL, MarketLib::TICKET_DUPLICATE], 'description' => s("original si cette requête a fermé la vente. duplicate si elle l'était déjà, et vous écrivez alors « Duplicata » sur le ticket.")],
									'document' => ['type' => 'integer', 'description' => s("Numéro du document, à imprimer sous « Ticket n° »")],
								],
							],
						],
					],
				],
				'precondition' => [
					'accept_ticket' => s("Vous ne pouvez imprimer le ticket que d'une vente terminée, et jamais celui d'un avoir."),
					'ticket_corrected' => AlertUi::getError('Sale::marketCorrected', []),
				],
			],
			'PATCH marketSale/{id}/dissociate' => $sansCorps(s("Mettre en paiement différé une vente en cours")) + [
				'precondition' => [
					'accept_market_sale_update' => s("Vous ne pouvez mettre en paiement différé qu'une vente en cours."),
					'missing_customer' => s("Attribuez un client à cette vente pour pouvoir la mettre en paiement différé."),
				],
			],

		];

	}

	/**
	 * Les champs d'un article à sa création, seul (`POST saleItem`) ou dans une liste (`productsList`), ceux que construit
	 * `ItemLib::getPropertiesCreate()`. Les exemples forment un article que la création accepte : le montant se calcule, le prix
	 * n'a pas de remise, et le taux est l'un de ceux du pays.
	 */
	private static function getItemWrite(): array {

		$values = fn(string $property): string => implode(', ', array_map(
			fn(string|int $value, string $label): string => '`'.$value.'` ('.$label.')',
			array_keys(\selling\ItemUi::p($property)->values),
			\selling\ItemUi::p($property)->values
		));

		return [
			'product' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'example' => 1, 'description' => s("Produit. Identifiant d'un élément `{value}`.", 'Product')],
			'name' => ['type' => 'string', 'minLength' => 1, 'example' => 'exemple', 'description' => s("Désignation. À la création d'une ligne qui a un produit, le nom enregistré est celui du produit, quelle que soit la valeur envoyée.")],
			'nature' => [
				'type' => 'string',
				'enum' => [\selling\Item::GOOD, \selling\Item::SERVICE, \selling\Item::SILENT],
				'example' => \selling\Item::GOOD,
				'description' => s("Nature de la ligne. Envoyez `good` pour une livraison de bien ou `service` pour une prestation de service. Pour une ligne qui a un produit, la nature enregistrée vient du type du produit, quelle que soit la valeur envoyée."),
			],
			'organic' => [
				'type' => 'string',
				'enum' => array_values(\selling\Item::model()->getPropertyEnum('organic')),
				'example' => \selling\Item::NO,
				'description' => s("Agriculture biologique. Valeurs : {values}. À la création d'une ligne qui a un produit, la valeur enregistrée est celle du produit. Pour un service sans produit, envoyez no ou null.", ['values' => $values('organic')]),
			],
			'qualities' => [
				'type' => 'array',
				'items' => ['type' => 'integer', 'enum' => array_keys(\selling\ItemUi::p('qualities')->values)],
				'example' => [],
				'description' => s("Labels. Valeurs : {values}. À la création d'une ligne qui a un produit, les labels enregistrés sont ceux du produit. Pour un service sans produit, envoyez une liste vide ou null.", ['values' => $values('qualities')]),
			],
			'unit' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'example' => 1, 'description' => s("Unité de vente, identifiant d'un élément `{value}`. Pour une ligne qui a un produit, l'unité enregistrée est celle du produit.", 'Unit')],
			'packaging' => ['type' => 'number', 'nullable' => TRUE, 'example' => 1.5, 'description' => s("Colisage. Pour un service, envoyez null.")],
			'locked' => ['type' => 'string', 'enum' => array_values(\selling\Item::model()->getPropertyEnum('locked')), 'writeOnly' => TRUE, 'example' => \selling\Item::PRICE, 'description' => s("La valeur calculée d'après les deux autres, parmi le prix unitaire, la quantité et le montant")],
			'number' => ['type' => 'number', 'nullable' => TRUE, 'example' => 1.5, 'description' => s("Quantité. Avec locked à {value}, elle est calculée d'après le montant, le prix unitaire et le colisage. Envoyez alors null, ou cette quantité à un centième près.", \selling\Item::NUMBER)],
			'unitPrice' => ['type' => 'number', 'nullable' => TRUE, 'example' => 1.5, 'description' => s("Prix unitaire. Envoyez null avec locked à {value} pour qu'il soit calculé d'après le montant, la quantité et le colisage, ou envoyez ce prix à un centime près. L'API refuse null avec une autre valeur de locked. Sur un marché, indiquez toujours le prix.", \selling\Item::UNIT_PRICE)],
			'unitPriceInitial' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Prix unitaire avant remise, ou null sans remise. Il doit être supérieur à unitPrice, sauf si unitPrice est négatif.")],
			'price' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Montant. Avec locked à {value}, il est calculé d'après le prix unitaire, la quantité et le colisage. Envoyez alors null, ou ce montant à un centime près. Avec une autre valeur de locked, indiquez-le. Un marché n'a pas de montant par ligne.", \selling\Item::PRICE)],
			'vatRate' => ['type' => 'number', 'nullable' => TRUE, 'example' => 5.5, 'description' => s("Taux de TVA, obligatoire pour une vente avec TVA. Pour une vente sans TVA, il est toujours enregistré à 0, quelle que soit la valeur envoyée.")],
		];

	}

	/**
	 * La liste que lit `ItemLib::buildFromInput()`, chaque entrée portant les champs d'un article. Il n'a pas de champ `sale`,
	 * la route désignant la vente ou la composition qui le reçoit.
	 */
	private static function getProductsList(): array {

		$itemWrite = self::getItemWrite();

		// `silent` vient du type du produit : sans produit, il est refusé (étape `check` de `Item::nature`)
		$itemWrite['nature']['enum'] = [\selling\Item::GOOD, \selling\Item::SERVICE];

		return [
			'type' => 'array',
			'example' => [array_map(fn(array $property): mixed => $property['example'], $itemWrite)],
			'description' => s("Articles à ajouter, un objet par article. Envoyez product dans chaque article, null s'il n'a pas de produit. L'appel est refusé, sans rien écrire, si product manque (Sale::productsList.product), si une clé est inconnue (property_unknown) ou si cette requête ne l'écrit pas, comme additional (property_not_written). Une clé de trop est refusée même à null."),
			'items' => ['type' => 'object', 'properties' => $itemWrite, 'required' => ['product', 'locked']],
		];

	}

	/**
	 * Les articles ajoutés à un marché déjà créé (`market/{id}/addProducts`), que l'API juge comme l'écran : le prix s'indique
	 * toujours, et un marché ouvert n'a pas de quantité à recevoir.
	 */
	private static function getProductsListMarket(): array {

		$productsList = self::getProductsList();

		$productsList['example'][0]['number'] = NULL;
		$productsList['description'] = s("Articles à ajouter, un objet par article. Ils sont tous ajoutés, ou aucun si l'un d'eux est refusé. Après les erreurs d'un article, Sale::productsList.refused donne sa position dans la liste. L'appel est aussi refusé si un article figure deux fois dans la liste (Sale::productsList.repeated), si product manque (Sale::productsList.product), si une clé est inconnue (property_unknown) ou si cette requête ne l'écrit pas, comme additional (property_not_written).");
		$productsList['items']['required'] = ['product', 'locked', 'unitPrice'];
		$productsList['items']['properties']['product']['description'] = s("Produit, null pour un article sans produit. Le produit est actif et proposé à la clientèle du marché, sinon il est refusé (Item::product.offerable). Identifiant d'un élément `{value}`.", 'Product');
		$productsList['items']['properties']['locked']['description'] = s("Envoyez price, la seule valeur acceptée (Item::locked.market). Le montant d'un article de marché est celui de vos ventes.");
		$productsList['items']['properties']['organic']['nullable'] = TRUE;
		$productsList['items']['properties']['organic']['description'] .= ' '.s("Pour un article qui a un produit, vous pouvez envoyer null. Pour un bien sans produit, organic est obligatoire.");
		$productsList['items']['properties']['number'] = ['example' => NULL, 'description' => s("Quantité prévue, pour un marché en préparation. Pour un marché ouvert, c'est celle de vos ventes, et vous envoyez null.")] + $productsList['items']['properties']['number'];
		$productsList['items']['properties']['unitPrice'] = ['nullable' => FALSE, 'description' => s("Prix unitaire proposé sur ce marché. Il ne change pas celui du produit. L'API refuse null (Item::unitPrice.locked). Pour vendre au prix du produit, envoyez ce prix.")] + $productsList['items']['properties']['unitPrice'];
		$productsList['items']['properties']['price'] = ['description' => s("Montant de vos ventes de cet article. Envoyez null.")] + $productsList['items']['properties']['price'];

		return $productsList;

	}

	/** Une ligne d'une vente de caisse sous les unités de sa forme scellée, envoyée par un appareil ou lue pour la corriger. */
	private static function getMarketSaleItem(): array {

		return [
			'type' => 'object',
			'properties' => [
				'parent' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence de l'article du marché")],
				'locked' => ['type' => 'string', 'enum' => [\selling\Item::PRICE, \selling\Item::NUMBER, \selling\Item::UNIT_PRICE], 'description' => s("La valeur calculée d'après les deux autres")],
				'number' => ['type' => 'integer', 'description' => s("Quantité en dix-millièmes")],
				'unitPrice' => ['type' => 'integer', 'description' => s("Prix unitaire en dix-millièmes")],
				'unitPriceInitial' => ['type' => 'integer', 'nullable' => TRUE, 'description' => s("Prix unitaire avant remise en dix-millièmes, null sans remise")],
				'price' => ['type' => 'integer', 'description' => s("Montant de la ligne en centimes")],
				'packaging' => ['type' => 'integer', 'nullable' => TRUE, 'description' => s("Conditionnement en dix-millièmes, null sans conditionnement")],
			],
		];

	}

	/** La vente du marché qu'un avoir annule, ou l'avoir qu'une vente neuve suit. */
	private static function getMarketSaleLink(): array {

		return [
			'sequence' => ['type' => 'integer', 'description' => s("Numéro de la vente sur le service qui l'a envoyée")],
			'seal' => ['type' => 'string', 'description' => s("Sceau de la vente, 64 caractères hexadécimaux minuscules")],
		];

	}

	/** Un règlement d'une vente de caisse sous les unités de sa forme scellée. */
	private static function getMarketSalePayment(): array {

		return [
			'type' => 'object',
			'properties' => [
				'method' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du mode de règlement")],
				'amount' => ['type' => 'integer', 'description' => s("Montant réglé en centimes")],
			],
		];

	}

	private static function getCompositionDate(): array {
		return ['type' => 'string', 'format' => 'date', 'example' => '2026-04-15', 'description' => s("Début de validité de la composition. L'API refuse une date antérieure de plus de {value} jours à celle du jour, et la date d'une autre composition du même produit.", \selling\SellingSetting::COMPOSITION_LOCKED)];
	}

	/**
	 * Les deux adresses de facturation électronique, que la facture et l'acompte lisent à leur création. La liste du Lib ne
	 * les contient que pour un professionnel en France (`Invoice::getElectronicAddressProperties()`).
	 */
	private static function getElectronicAddresses(): array {

		$electronicAddress = fn(string $description, string $example) => [
			'type' => 'string',
			'nullable' => TRUE,
			'writeOnly' => TRUE,
			'description' => $description.' '.s("À envoyer quand votre structure est établie en France et que le client est un professionnel facturé en France, ignorée sinon. Elle ne peut plus être null à partir du {value}.", \util\DateUi::textual(\selling\SellingSetting::ELECTRONIC_ADDRESS_MANDATORY)),
			'example' => $example,
		];

		return [
			'customerElectronicAddress' => $electronicAddress(s("Adresse de facturation électronique du client, qui contient son SIREN."), '0225:123456789'),
			'structureElectronicAddress' => $electronicAddress(s("Votre adresse de facturation électronique, qui contient votre SIREN."), '0225:987654321'),
		];

	}

}
?>
