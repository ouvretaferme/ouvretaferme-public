<?php
namespace product;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			'product' => [
				'title' => s('Catalogue produits'),
				'menu' => s('Produits'),
				'description' => s('Ce que vous vendez : vos produits, et les unités et les catégories qui les décrivent.')
			],
			'product\Unit' => [
				'title' => s('Unités'),
				'plural' => s('unités'),
				'singular' => s('unité'),
				'gender' => 'f',
				'description' => s("Les unités de mesure utilisées pour vendre vos produits (kg, botte, barquette...). Seules les unités propres à votre structure sont rendues, pas le catalogue d'unités proposé par défaut à la création d'une structure.")
			],
			'product\Product' => [
				'title' => s('Produits'),
				'plural' => s('produits'),
				'singular' => s('produit'),
				'gender' => 'm',
				'description' => s('Les produits proposés à la vente par votre structure.')
			],
			'product\Category' => [
				'title' => s('Catégories de produits'),
				'menu' => s('Catégories'),
				'plural' => s('catégories de produits'),
				'singular' => s('catégorie de produits'),
				'gender' => 'f',
				'description' => s('Les catégories utilisées pour regrouper vos produits sur votre page d\'administration et vos boutiques en ligne.')
			],
			'product\Stock' => [
				'title' => s('Mouvements de stock'),
				'plural' => s('mouvements de stock'),
				'singular' => s('mouvement de stock'),
				'gender' => 'm',
				'description' => s("L'historique du stock d'un produit, avec ce qui a été posé ou ajouté et le solde qui en résulte. Le filtre par produit est obligatoire. Les mouvements sont créés par les routes de stock du produit, qui recalculent le solde, et le dernier est rendu avec le produit dans stockLast.")
			]
		];

	}

	/** La vignette sort en adresse, pas sous la forme stockée en base. */
	/** Sans ces libellés, la référence affiche un résumé fabriqué depuis le nom de la route. */
	public   static function apiRoutes(): array {

		return [
			'POST product' => [
				'precondition' => [
					'accept_create' => s("Indiquez l'adresse de votre structure pour pouvoir créer un produit."),
				],
			],
			'PUT product/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez modifier qu'un produit activé ou désactivé."),
				],
			],
			'DELETE product/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne pouvez supprimer qu'un produit activé ou désactivé, et jamais la dernière variante d'une famille."),
				],
			],
			// Un produit qui ne suit pas son stock est refusé en 400 par Product::stock.inactive, jamais en 412
			'PATCH product/{id}/stock' => [
				'label' => s("Poser ou faire varier le stock d'un produit"),
				'precondition' => [],
				'body' => [
					'type' => 'object',
					'required' => ['quantity'],
					'properties' => [
						'quantity' => [
							'type' => 'number',
							'nullable' => TRUE,
							'description' => s("Sans signe, la quantité devient le solde ; avec un signe, elle s'y ajoute ou s'en retire. Nulle et sans signe, elle efface le solde sans fermer le suivi."),
						],
						'sign' => [
							'type' => 'string',
							'enum' => ['+', '-'],
							'description' => s("Absent pour poser un solde, présent pour le faire varier"),
						],
						'comment' => [
							'type' => 'string',
							'nullable' => TRUE,
							'description' => s("Commentaire libre du mouvement"),
						],
					],
				],
			],
			'PATCH product/{id}/enableStock' => [
				'label' => s("Suivre le stock d'un produit"),
				'body' => FALSE,
				'precondition' => [
					'accept_enablestock' => s("Le stock de ce produit est déjà suivi."),
				],
			],
			'PATCH product/{id}/disableStock' => [
				'label' => s("Cesser de suivre le stock d'un produit"),
				'body' => FALSE,
				'precondition' => [
					'accept_disablestock' => s("Le stock de ce produit n'est pas suivi."),
				],
			],
			'PUT product/{id}/vignette' => [
				'label' => s("Déposer la vignette d'un produit"),
				'precondition' => [
					'accept_update' => s("Vous ne pouvez changer la vignette que d'un produit activé ou désactivé."),
				],
				'body' => [
					'type' => 'object',
					'required' => ['content'],
					'properties' => [
						'content' => [
							'type' => 'string',
							'format' => 'byte',
							'description' => s("Le fichier encodé en base64, 10 Mo au plus. Le format est établi en décodant le contenu : jpeg, png, gif, bmp, webp et svg sont acceptés en entrée."),
						],
					],
				],
			],
			'DELETE product/{id}/vignette' => [
				'label' => s("Retirer la vignette d'un produit"),
				'body' => FALSE,
				'precondition' => [
					'accept_update' => s("Vous ne pouvez retirer la vignette que d'un produit activé ou désactivé."),
				],
			],
			'PUT unit/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez pas modifier une unité proposée par défaut. Créez plutôt votre propre unité."),
				],
			],
			'DELETE unit/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne pouvez pas supprimer une unité proposée par défaut."),
				],
			],
		];

	}

	public static function apiFields(): array {

		// L'enum se lit dans le modèle, comme `ApiDocLib::enumSchema()` : une valeur que le describer ne nomme
		// pas encore sort quand même, sans libellé
		$profiles = array_values(\product\Product::model()->getPropertyEnum('profile'));
		$profileLabels = ProductUi::p('profile')->values;
		$visibilities = array_values(\product\Product::model()->getPropertyEnum('compositionVisibility'));
		$visibilityLabels = ProductUi::p('compositionVisibility')->values;

		$describeValues = fn(array $values, array $labels) => implode(', ', array_map(fn(string $value) => '`'.$value.'`'.(isset($labels[$value]) ? ' ('.trim(strip_tags($labels[$value])).')' : ''), $values));

		// Les types qui portent un champ se lisent là où l'étape `profile` les lit, pour ne pas diverger d'elle
		$describeProfiles = fn(string $property): string => implode(', ', array_map(fn(string $profile) => '`'.$profile.'`', Product::getProfiles($property)));

		$distributions = array_values(Product::model()->getPropertyEnum('distribution'));
		$organics = array_values(Product::model()->getPropertyEnum('organic'));

		// Une valeur prend le taux de la grille de la structure : `FR_VAT_NORMAL` vaut 20 % en métropole et 8,5 % dans les DOM
		$vats = ProductSetting::getVatApi();
		$vatRates = array_map(ProductSetting::getVatRatesByZone(...), [ProductSetting::VAT_ZONE_FR, ProductSetting::VAT_ZONE_DOM, ProductSetting::VAT_ZONE_BE]);
		$vatLabels = [$vats[ProductSetting::VAT_UNKNOWN] => s("à paramétrer, ou 0 % pour une adresse hors de France et de Belgique")];

		foreach(array_diff_key($vats, [ProductSetting::VAT_UNKNOWN => TRUE]) as $vat => $value) {
			$rates = array_unique(array_column($vatRates, $vat));
			$vatLabels[$value] = implode(' '.s("ou").' ', array_map(fn(int|float $rate) => s("{value} %", \util\TextUi::number($rate, NULL)), $rates));
		}

		$priceSteps = [
			'type' => 'array',
			'items' => [
				'type' => 'object',
				'properties' => [
					'from' => ['type' => 'number', 'description' => s("Quantité à partir de laquelle vous vendez à ce prix")],
					'price' => ['type' => 'number', 'description' => s("Prix unitaire à partir de cette quantité")],
				],
			],
			'example' => [],
			'description' => s("Remise sur volume, un prix par quantité, dans l'ordre des quantités. En lecture seule."),
		];

		return [
			'product\Product' => [
				// L'exemple d'une création n'envoie que des champs de son type, que l'étape `unavailable` de Product refuse
				// sinon : le type d'exemple est un produit alimentaire, sans espèce, variété ni composition
				'profile' => [
					'type' => 'string',
					'enum' => $profiles,
					'example' => \product\Product::FOOD,
					'description' => s("Type. Valeurs : {values}. Laissez vide chaque champ que ce type n'a pas, ou renvoyez la valeur que vous avez lue.", ['values' => $describeValues($profiles, $profileLabels)]),
				],
				'plant' => [
					'type' => 'integer',
					'format' => 'int64',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Espèce, pour un produit de type {types} seulement. Identifiant d'un élément `Plant`.", ['types' => $describeProfiles('plant')]),
				],
				'variety' => [
					'type' => 'string',
					'minLength' => 1,
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Variété, pour un produit de type {types} seulement.", ['types' => $describeProfiles('variety')]),
				],
				'compositionVisibility' => [
					'type' => 'string',
					'enum' => $visibilities,
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Affichage de la composition aux clients, pour un produit de type {types} seulement. Valeurs : {values}.", ['types' => $describeProfiles('compositionVisibility'), 'values' => $describeValues($visibilities, $visibilityLabels)]),
				],
				'distribution' => [
					'type' => 'string',
					'enum' => $distributions,
					'nullable' => TRUE,
					'example' => Product::PRODUCTION,
					'description' => s("Distribution, pour un produit de type {types} seulement. Valeurs : {values}.", ['types' => $describeProfiles('distribution'), 'values' => $describeValues($distributions, ProductUi::p('distribution')->values)]),
				],
				'origin' => [
					'type' => 'string',
					'minLength' => 1,
					'nullable' => TRUE,
					'example' => 'exemple',
					'description' => s("Origine, pour un produit de type {types} seulement.", ['types' => $describeProfiles('origin')]),
				],
				'ingredients' => [
					'type' => 'string',
					'minLength' => 1,
					'nullable' => TRUE,
					'example' => 'exemple',
					'description' => s("Composition, pour un produit de type {types} seulement.", ['types' => $describeProfiles('ingredients')]),
				],
				'allergens' => [
					'type' => 'string',
					'minLength' => 1,
					'nullable' => TRUE,
					'example' => 'exemple',
					'description' => s("Allergènes, pour un produit de type {types} seulement.", ['types' => $describeProfiles('allergens')]),
				],
				'packaging' => [
					'type' => 'string',
					'minLength' => 1,
					'nullable' => TRUE,
					'example' => 'exemple',
					'description' => s("Conditionnement, pour un produit de type {types} seulement.", ['types' => $describeProfiles('packaging')]),
				],
				'frozen' => [
					'type' => 'boolean',
					'nullable' => TRUE,
					'example' => FALSE,
					'description' => s("Surgelé, pour un produit de type {types} seulement.", ['types' => $describeProfiles('frozen')]),
				],
				'organic' => [
					'type' => 'string',
					'enum' => $organics,
					'example' => Product::NO,
					'description' => s("Agriculture biologique, pour un produit de type {types} seulement. Valeurs : {values}.", ['types' => $describeProfiles('marks'), 'values' => $describeValues($organics, ProductUi::p('organic')->values)]),
				],
				// L'API échange le nom du taux, la colonne garde son numéro
				'vat' => [
					'type' => 'string',
					'enum' => array_values($vats),
					'example' => 'FR_VAT_REDUIT',
					'description' => s("Taux de TVA, parmi ceux en vigueur à l'adresse de la structure. Valeurs : {values}.", ['values' => $describeValues(array_values($vats), $vatLabels)]),
				],
				// Une structure en recettes et dépenses (`isCashReceipts()`) refuse tout numéro : l'exemple reste null
				'privateAccountNumber' => ['type' => 'string', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Numéro du compte comptable des ventes aux particuliers, ou null")],
				'proAccountNumber' => ['type' => 'string', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Numéro du compte comptable des ventes aux professionnels, ou null")],
				// Le produit d'exemple se vend aux particuliers seulement : un prix sur un canal fermé est refusé
				'private' => ['type' => 'boolean', 'example' => TRUE, 'description' => s("Vente aux clients particuliers")],
				'privatePrice' => ['type' => 'number', 'nullable' => TRUE, 'example' => 1.5, 'description' => s("Prix particulier. Envoyez null quand private est à false.")],
				'privatePriceDiscount' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Prix particulier remisé, inférieur à privatePrice, ou null sans remise. Vous le lisez ensuite dans privatePrice, et le prix que vous avez envoyé dans privatePrice devient le prix avant remise (privatePriceInitial). Envoyez null quand private est à false.")],
				'privatePriceSteps' => $priceSteps,
				'discountable' => ['type' => 'boolean', 'example' => TRUE, 'description' => s("Vrai si le produit reçoit les remises de vos clients et de vos ventes")],
				'proPrice' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Prix professionnel. Envoyez null quand pro est à false.")],
				'proPriceDiscount' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Prix professionnel remisé, inférieur à proPrice, ou null sans remise. Vous le lisez ensuite dans proPrice, et le prix que vous avez envoyé dans proPrice devient le prix avant remise (proPriceInitial). Envoyez null quand pro est à false.")],
				'proPriceSteps' => $priceSteps,
				'proPackaging' => [
					'type' => 'number',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Colis de base, pour un produit de type {types} seulement.", ['types' => $describeProfiles('proPackaging')]),
				],
				// Product::checkReference() n'admet que des capitales : la référence se relit autrement qu'elle s'envoie
				'reference' => [
					'type' => 'string',
					'minLength' => 1,
					'nullable' => TRUE,
					'example' => 'exemple',
					'description' => s("Référence du produit, différente pour chaque produit de la structure, faite de lettres, de chiffres, de tirets et de tirets bas. Elle est enregistrée en capitales, et vous relisez AB-12 quand vous envoyez ab-12."),
				],
				// La corrélation rend le mouvement entier, pas la référence que porte la colonne
				'stockLast' => [
					'nullable' => TRUE,
					'description' => s("Dernier mouvement de stock, ou null si le produit n'en a pas"),
					'allOf' => [['$ref' => '#/components/schemas/Stock']],
				],
				'vignette' => [
					'type' => 'string',
					'format' => 'uri',
					'nullable' => TRUE,
					'description' => s("Adresse de la vignette, ou null si le produit n'en a pas"),
				],
				'variantOf' => [
					'type' => 'integer',
					'format' => 'int64',
					'nullable' => TRUE,
					'description' => s("Identifiant du produit principal de la famille dont ce produit est une variante, ou null hors famille. L'API ne rend pas le produit principal"),
				],
				'variantOfName' => [
					'type' => 'string',
					'nullable' => TRUE,
					'description' => s("Nom du produit principal de la famille, ou null hors famille"),
				],
				'variantOfVignette' => [
					'type' => 'string',
					'format' => 'uri',
					'nullable' => TRUE,
					'description' => s("Adresse de la vignette du produit principal de la famille, ou null s'il n'en a pas ou hors famille"),
				],
				// La corrélation lit le régime du principal : la colonne de la variante ne porte rien
				'priceMode' => [
					'type' => 'string',
					'enum' => [\product\Product::SHARED, \product\Product::VARIANT],
					'nullable' => TRUE,
					'description' => s("Régime de prix de la famille, ou null hors famille. Avec shared, les variantes partagent le prix du produit principal, et pro, private, proPrice, proPriceInitial, proPackaging, proStep, privatePrice, privatePriceInitial, privateStep et discountable ne sont pas modifiables sur une variante. Avec variant, chaque variante a son propre prix"),
				],
			],
		];

	}

}
?>
