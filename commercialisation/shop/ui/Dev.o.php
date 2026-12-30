<?php
namespace shop;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			// Deux sujets plutôt qu'un : la boutique et ce qui la fait tourner d'un côté, ce qui ne vaut
			// que pour une boutique collective de l'autre. Les rayons et les producteurs n'ont aucun
			// sens sur une boutique personnelle, et les regrouper évite de les proposer à tout le monde.
			'shop' => [
				'title' => s('Boutique en ligne'),
				'menu' => s('Boutiques'),
				'description' => s("Ce que propose votre boutique en ligne, quand vos clients commandent et où ils retirent leur commande.")
			],
			'shop:shared' => [
				'title' => s('Boutique collective'),
				'description' => s("Les producteurs qui vendent sur une boutique collective, et les rayons qui regroupent leurs produits.")
			],
			'shop\Shop' => [
				'title' => s('Boutiques'),
				'plural' => s('boutiques'),
				'singular' => s('boutique'),
				'gender' => 'f',
				'description' => s("Vos boutiques en ligne, celles que vous tenez comme celles que vous avez rejointes. Le champ role vaut owner pour une boutique que vous tenez et paramétrez, participant pour une boutique où vous vendez sans la modifier. Une boutique collective (shared) réunit les produits de plusieurs producteurs. Les e-mails de suivi et les clients autorisés (emailNewSale, emailEndDate, limitCustomers, limitGroups) ne sont rendus qu'au propriétaire, comme le groupage des produits et les étiquettes d'une boutique collective (sharedGroup, sharedExport).")
			],
			// Le module s'appelle Date, le produit dit "vente" : c'est le vocabulaire de l'écran qui est
			// repris, en le qualifiant pour ne pas le confondre avec une vente de selling\Sale.
			'shop\Date' => [
				'title' => s('Ventes de boutique'),
				'menu' => s('Ventes'),
				'plural' => s('ventes de boutique'),
				'singular' => s('vente de boutique'),
				'gender' => 'f',
				'description' => s("Les périodes pendant lesquelles vos clients commandent, et la date à laquelle ils sont livrés. Une boutique ouverte en permanence n'en a qu'une ; une boutique à fréquence en a autant que d'ouvertures. Sur une boutique collective, elles appartiennent à qui la tient.")
			],
			'shop\Point' => [
				'title' => s('Points de retrait'),
				'menu' => s('Points de retrait'),
				'plural' => s('points de retrait'),
				'singular' => s('point de retrait'),
				'gender' => 'm',
				'description' => s("Les lieux de retrait, tournées de livraison et expéditions par lesquels vos clients récupèrent leur commande. Ils appartiennent à votre structure, vous les utilisez dans toutes vos boutiques et choisissez pour chaque vente ceux que vous y proposez.")
			],
			'shop\Range' => [
				'title' => s('Catalogues en boutique'),
				'menu' => s('Catalogues'),
				'plural' => s('catalogues en boutique'),
				'singular' => s('catalogue en boutique'),
				'gender' => 'm',
				'description' => s("Vos catalogues rattachés à une boutique collective, pour y vendre vos produits. Un rattachement automatique vaut pour toutes les ventes à venir, un rattachement manuel pour celles que vous choisissez.")
			],
			'shop\Department' => [
				'title' => s('Rayons'),
				'group' => 'shop:shared',
				'plural' => s('rayons'),
				'singular' => s('rayon'),
				'gender' => 'm',
				'description' => s("Les rayons d'une boutique collective, qui regroupent les catalogues de plusieurs producteurs sous un même intitulé. Réservés à qui tient la boutique.")
			],
			'shop\Share' => [
				'title' => s('Producteurs'),
				'group' => 'shop:shared',
				'plural' => s('producteurs'),
				'singular' => s('producteur'),
				'gender' => 'm',
				'description' => s("Les producteurs qui vendent sur une boutique collective. La structure qui tient la boutique les voit tous et choisit le libellé de chacun ; un producteur ne voit que lui-même et choisit son mode de règlement (paymentMethod), un champ rendu à lui seul. Un producteur rejoint une boutique avec un code d'invitation, hors API.")
			]
		];

	}

	public static function apiRoutes(): array {

		return [
			'GET shop/{id}/datesList' => ['resource' => 'shop\Date', 'label' => s("Lister les ventes d'une boutique")],
			'GET shop/{id}/rangesList' => ['resource' => 'shop\Range', 'label' => s("Lister les catalogues rattachés à une boutique")],
			'GET shop/{id}/departmentsList' => ['resource' => 'shop\Department', 'label' => s("Lister les rayons d'une boutique collective")],
			'GET shop/{id}/sharesList' => ['resource' => 'shop\Share', 'label' => s("Lister les producteurs d'une boutique collective")],
			'POST shopDate' => [
				'precondition' => [
					'source_not_allowed' => s("Par l'API, vous ne pouvez créer une vente de boutique qu'à partir d'un ou plusieurs catalogues."),
				],
			],
			'PUT shopDate/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez plus modifier une vente de boutique terminée."),
				],
			],
			'POST shopDepartment' => [
				'precondition' => [
					'accept_create' => s("Vous ne pouvez créer un rayon que dans une boutique collective."),
				],
			],
			'POST point' => [
				'precondition' => [
					'accept_create' => s("Indiquez un mode de livraison pour une livraison à domicile, et aucun pour un point de retrait. Une AMAP ne propose que des points de retrait."),
				],
			],
			'DELETE point/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne pouvez pas supprimer un point de retrait où des distributions sont encore prévues."),
				],
			],
			'POST shopRange' => [
				'precondition' => [
					'accept_create' => s("Vous ne pouvez plus associer de catalogue à la boutique d'une AMAP où vous n'êtes plus producteur."),
				],
			],
			'PUT shopShare/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez plus modifier vos réglages de producteur sur une boutique supprimée."),
				],
			],
		];

	}

	public static function apiFields(): array {

		// Lue dans le corps à la création (Department_0_1betaApi::load(), Range_0_1betaApi::load(), Date_0_1betaApi::load())
		$shop = [
			'type' => 'integer',
			'format' => 'int64',
			'gestures' => ['create'],
			'required' => TRUE,
			'example' => 1,
		];

		// Un rayon se pose dans une boutique que la structure tient, une gamme dans une boutique collective où elle vend
		// (`Range_0_1betaApi::load()`)
		return [
			'shop\Department' => [
				'shop' => $shop + [
					'description' => s("Référence d'une boutique que vous tenez. Vous ne pouvez plus la changer une fois le rayon créé."),
				]
			],
			'shop\Range' => [
				'shop' => $shop + [
					'description' => s("Référence d'une boutique collective où vous vendez. Vous ne pouvez plus la changer une fois le catalogue rattaché."),
				],
				'datesList' => [
					'type' => 'array',
					'items' => ['type' => 'integer', 'format' => 'int64'],
					'example' => [],
					'description' => s("Ventes de la boutique où proposer le catalogue, une liste vide pour aucune. Une vente fermée, ou dont les commandes sont terminées, est refusée. Identifiants d'éléments `{value}`.", 'ShopDate'),
				]
			],
			'shop\Shop' => [
				'role' => [
					'type' => 'string',
					'enum' => ['owner', 'participant'],
					'description' => s("Votre position sur cette boutique : owner si elle vous appartient, participant si vous l'avez rejointe")
				],
				'logo' => [
					'type' => 'string',
					'format' => 'uri',
					'nullable' => TRUE,
					'description' => s("Adresse du logo, ou null si la boutique n'en a pas")
				],
				'banner' => [
					'type' => 'string',
					'format' => 'uri',
					'nullable' => TRUE,
					'description' => s("Adresse de la bannière, ou null si la boutique n'en a pas")
				],
				'commentCaption' => [
					'type' => 'string',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Instructions à communiquer à vos clients pour remplir le commentaire. Envoyez null quand comment est à false.")
				],
				'limitCustomers' => [
					'type' => 'array',
					'items' => ['type' => 'integer', 'format' => 'int64'],
					'example' => [],
					'description' => s("Clients à qui la boutique est réservée. Identifiants d'éléments `{value}` de votre structure. Avec limitCustomers et limitGroups vides, la boutique est ouverte à tous.", 'Customer')
				],
				'limitGroups' => [
					'type' => 'array',
					'items' => ['type' => 'integer', 'format' => 'int64'],
					'example' => [],
					'description' => s("Groupes de clients à qui la boutique est réservée. Identifiants d'éléments `{value}` de votre structure, du type de clients de la boutique. Avec limitCustomers et limitGroups vides, la boutique est ouverte à tous.", 'CustomerGroup')
				]
			],
			'shop\Date' => [
				'shop' => $shop + [
					'description' => s("Référence d'une boutique que vous tenez. Vous ne pouvez plus la changer une fois la vente créée."),
				],
				'continuous' => [
					'type' => 'boolean',
					'writeOnly' => TRUE,
					'gestures' => ['create'],
					'example' => FALSE,
					'description' => s("Ouvre une vente en continu, qui n'a pas de dates. Vous ne pouvez alors envoyer ni orderStartAt, ni orderEndAt, ni deliveryDate, et pas non plus catalogs sur une boutique collective.")
				],
				'source' => [
					'type' => 'string',
					'enum' => [Date_0_1betaApi::SOURCE_CATALOG],
					'example' => Date_0_1betaApi::SOURCE_CATALOG,
					'description' => s("Facultatif. Par l'API, une vente est toujours créée à partir de catalogues.")
				],
				'catalogs' => [
					'type' => 'array',
					'items' => ['type' => 'integer', 'format' => 'int64'],
					'nullable' => TRUE,
					'example' => [],
					'description' => s("Catalogues proposés à la vente. Envoyez-en au moins un à la création, sauf pour une vente en continu d'une boutique collective, qui n'en reçoit pas. Identifiants d'éléments `{value}`. À la modification, null ou une liste vide les retire tous. Sur une boutique collective, vous ne pouvez plus les modifier une fois la vente créée.", 'Catalog')
				],
				'points' => [
					'type' => 'array',
					'items' => ['type' => 'integer', 'format' => 'int64'],
					'example' => [],
					'description' => s("Modes de livraison proposés, au moins un, pour une boutique qui en a seulement. Identifiants d'éléments `{value}` de votre structure. Vous ne pouvez plus les modifier une fois les commandes fermées.", 'Point')
				],
				'isOrderable' => [
					'type' => 'boolean',
					'description' => s('Indique si les commandes sont ouvertes en ce moment')
				]
			],
			'shop\Point' => [
				// Lus dans le corps à la création (Point_0_1betaApi::load()), dont ils décident les champs
				'type' => [
					'type' => 'string',
					'enum' => [Point::PLACE, Point::HOME],
					'gestures' => ['create'],
					'required' => TRUE,
					'example' => Point::PLACE,
					'description' => s("Type du point, place pour un point de retrait et home pour une livraison à domicile. Obligatoire à la création, où il décide avec mode des champs acceptés. Vous ne pouvez plus le changer ensuite.")
				],
				'mode' => [
					'type' => 'string',
					'enum' => [Point::TOUR, Point::SHIPPING],
					'nullable' => TRUE,
					'gestures' => ['create'],
					'example' => NULL,
					'description' => s("Mode de la livraison à domicile, tour pour une tournée et shipping pour une expédition. Obligatoire à la création d'une livraison à domicile, et null pour un point de retrait. Vous ne pouvez plus le changer ensuite.")
				],
				// Sans exemple : celui de la création est un point de retrait, qui refuse une zone
				'zone' => [
					'type' => 'string',
					'minLength' => 1,
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Zones de livraison d'une tournée, null pour les autres points")
				],
				'paymentCard' => [
					'type' => 'boolean',
					'nullable' => TRUE,
					'example' => FALSE,
					'description' => s("Paiement en ligne par carte bancaire, ou null pour reprendre le choix de la boutique. À la modification, obligatoire si votre structure est reliée à un prestataire de paiement par carte, facultatif sinon. Vous ne pouvez pas passer la carte à true si votre structure n'a aucun prestataire, ou si elle a choisi de n'en utiliser aucun.")
				]
			],
			'shop\Share' => [
				'structureName' => [
					'type' => 'string',
					'description' => s("Nom du producteur, tel que la boutique l'affiche")
				]
			]
		];

	}

}
?>
