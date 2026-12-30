<?php
namespace work;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			'work' => [
				'title' => s('Actions et matériel'),
				'description' => s('De quoi décrire le travail aux champs : les actions réalisables sur vos cultures, leurs catégories et leurs méthodes, le matériel qui les outille et vos fournisseurs de semences et plants.')
			],
			'work\Action' => [
				'title' => s('Actions'),
				'plural' => s('actions'),
				'singular' => s('action'),
				'gender' => 'f',
				'description' => s('Les actions réalisables sur vos cultures (semis, désherbage, récolte…). Chaque intervention du planning est une occurrence d\'une action. Quand le fqn d\'une action est un nom (plantation, recolte…), vous ne pouvez modifier ni categories ni soil, et vous pouvez envoyer pace sans ces deux champs.')
			],
			'work\Category' => [
				'title' => s('Catégories d\'action'),
				'plural' => s('catégories d\'action'),
				'singular' => s('catégorie d\'action'),
				'gender' => 'f',
				'description' => s('Les catégories utilisées pour regrouper vos actions.')
			],
			'work\Method' => [
				'title' => s('Méthodes de travail'),
				'plural' => s('méthodes de travail'),
				'singular' => s('méthode de travail'),
				'gender' => 'f',
				'description' => s('Les méthodes de travail associées à une action (ex. techniques ou outils spécifiques utilisés pour la réaliser).')
			],
			'work\Supplier' => [
				'title' => s('Fournisseurs de semences et plants'),
				'plural' => s('fournisseurs de semences et plants'),
				'singular' => s('fournisseur de semences et plants'),
				'gender' => 'm',
				'description' => s('Les fournisseurs de semences et de plants utilisés pour vos variétés.')
			],
			// La clé est la ressource d'API, exposée par work. La doc la range avec le carnet de traitement qu'elle sert.
			'work\PhytoProduct' => [
				'group' => 'toolbox',
				'title' => s('Catalogue E-Phy'),
				'plural' => s('produits du catalogue E-Phy'),
				'singular' => s('produit du catalogue E-Phy'),
				'gender' => 'm',
				'description' => s('Les produits phytopharmaceutiques du catalogue E-Phy de l\'ANSES, rechargé chaque semaine : les produits autorisés, et les produits retirés dont un usage reste utilisable. Ce catalogue est commun à toutes les structures, en lecture seule. Un produit de votre structure est enregistré comme un matériel, avec le seul numéro d\'AMM.')
			],
			'work\PhytoUsage' => [
				'group' => 'toolbox',
				'title' => s('Usages du catalogue E-Phy'),
				'plural' => s('usages du catalogue E-Phy'),
				'singular' => s('usage du catalogue E-Phy'),
				'gender' => 'm',
				'description' => s('Ce qu\'un produit du catalogue E-Phy est autorisé à traiter : la culture, la cible, la dose et le délai avant récolte. Le catalogue publie une ligne par cible, par mode de traitement et par délai, et un même produit a donc souvent plusieurs usages sur une même culture.')
			],
			'work\Tool' => [
				'title' => s('Matériel'),
				'plural' => s('matériel'),
				'singular' => s('matériel'),
				'gender' => 'm',
				'description' => s('Le matériel utilisé pour réaliser vos interventions (outils, équipements…). La liste exclut les matériels supprimés, sauf avec ?status=deleted. Supprimer un matériel que cite une intervention, un itinéraire ou le carnet d\'entretien ne l\'efface pas : il passe au statut deleted et n\'est plus suivi au carnet d\'entretien. Si vous passez routineName de null à phyto et que vous avez déjà un produit avec le même amm, ce produit remplace le matériel dans vos interventions et vos itinéraires, et le matériel est supprimé. Le produit reste tel qu\'il était, et la réponse le rend avec son identifiant.')
			]
		];

	}

	/** Les modes d'exécution rattachés à une action, rendus par leurs seuls identifiants. */
	/** Sans ces libellés, la référence affiche un résumé fabriqué depuis le nom de la route. */
	public static function apiRoutes(): array {

		return [
			'PUT tool/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez plus modifier un matériel supprimé."),
				],
			],
			'PUT tool/{id}/vignette' => [
				'label' => s("Déposer la vignette d'un matériel"),
				'precondition' => [],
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
			'DELETE tool/{id}/vignette' => [
				'label' => s("Retirer la vignette d'un matériel"),
				'body' => FALSE,
				'precondition' => [],
			],
		];

	}

	public static function apiFields(): array {

		return [
			'work\Tool' => [
				'vignette' => [
					'type' => 'string',
					'format' => 'uri',
					'nullable' => TRUE,
					'description' => s("Adresse de la vignette, ou null si l'outil n'en a pas"),
				],
				'routineName' => [
					'type' => 'string',
					'enum' => array_keys(RoutineLib::list()),
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Type de matériel, prévu pour une seule action. Envoyez fertilizer pour un intrant avec l'action {fertilizer}, tray pour un plateau de semis avec l'action {tray}, phyto pour un produit phytosanitaire ou sprayer pour un pulvérisateur avec l'action {phyto}, et null pour tout autre matériel. L'action est nommée ici par son fqn.", ['fertilizer' => ACTION_FERTILISATION, 'tray' => ACTION_SEMIS_PEPINIERE, 'phyto' => ACTION_TRAITEMENT]),
				],
				'routineValue' => [
					'type' => 'object',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Réglage du matériel, avec les seules clés de son type. Il est remplacé en entier à chaque modification. Avec routineName à null, envoyez null."),
					'properties' => [
						'n' => ['type' => 'number', 'nullable' => TRUE, 'description' => s("Pour fertilizer, la teneur en N, en pourcentage. Une teneur inférieure à 0,1 vaut null, pour N comme pour P, K et MgO.")],
						'p' => ['type' => 'number', 'nullable' => TRUE, 'description' => s("Pour fertilizer, la teneur en P, en pourcentage")],
						'k' => ['type' => 'number', 'nullable' => TRUE, 'description' => s("Pour fertilizer, la teneur en K, en pourcentage")],
						'mgo' => ['type' => 'number', 'nullable' => TRUE, 'description' => s("Pour fertilizer, la teneur en MgO, en pourcentage")],
						'value' => ['type' => 'integer', 'minimum' => 1, 'description' => s("Pour tray, le nombre de mottes, toujours demandé")],
						'length' => ['type' => 'integer', 'nullable' => TRUE, 'minimum' => 1, 'maximum' => Tool::TRAY_SIZE_MAX, 'description' => s("Pour tray, la longueur en centimètres, à donner avec width. Sans les deux, le plateau mesure {length} sur {width} centimètres.", ['length' => Tool::TRAY_LENGTH_DEFAULT, 'width' => Tool::TRAY_WIDTH_DEFAULT])],
						'width' => ['type' => 'integer', 'nullable' => TRUE, 'minimum' => 1, 'maximum' => Tool::TRAY_SIZE_MAX, 'description' => s("Pour tray, la largeur en centimètres, à donner avec length")],
						'amm' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Pour phyto, le numéro d'AMM du produit au catalogue E-Phy, ou null pour un produit absent du catalogue")],
						'dose' => ['type' => 'number', 'minimum' => 0.001, 'description' => s("Pour phyto, la dose par défaut, à l'hectare, toujours demandée")],
						'unit' => ['type' => 'string', 'enum' => RoutineLib::PHYTO_UNITS, 'description' => s("Pour phyto, l'unité de la dose, toujours demandée")],
						'water' => ['type' => 'integer', 'nullable' => TRUE, 'minimum' => 1, 'description' => s("Pour phyto, le volume de bouillie par défaut, en litres par hectare. Avec un produit prêt à l'emploi, envoyez null.")],
						'functions' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Pour phyto, les fonctions du produit, lues au catalogue. La valeur envoyée est ignorée.")],
						'formulation' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Pour phyto, la formulation du produit, lue au catalogue. La valeur envoyée est ignorée.")],
						'organic' => ['type' => 'boolean', 'description' => s("Pour phyto, à true pour un produit utilisable en agriculture biologique, selon le catalogue. La valeur envoyée est ignorée.")],
						'readyToUse' => ['type' => 'boolean', 'description' => s("Pour phyto, à true pour un produit prêt à l'emploi, selon le catalogue. La valeur envoyée est ignorée.")],
						'capacity' => ['type' => 'number', 'minimum' => 0.1, 'description' => s("Pour sprayer, la contenance de la cuve en litres, toujours demandée")],
					],
				],
			],
			'work\PhytoProduct' => [
				'otherNames' => [
					'type' => 'array',
					'description' => s("Les autres noms commerciaux du produit dans le catalogue"),
					'items' => ['type' => 'string'],
				],
				'substances' => [
					'type' => 'array',
					'description' => s("Les substances actives du produit, chacune sous son nom international et le nom français le plus court que le catalogue lui donne"),
					'items' => [
						'type' => 'object',
						'properties' => [
							'international' => ['type' => 'string'],
							'name' => ['type' => 'string'],
						],
					],
				],
			],
			'work\PhytoUsage' => [
				'plants' => [
					'type' => 'array',
					'description' => s("Références des espèces du référentiel partagé que désigne la culture de cet usage, vide tant que le catalogue ne rattache pas cette culture à des espèces"),
					'items' => ['type' => 'integer', 'format' => 'int64'],
				],
			],
			'work\Action' => [
				'categories' => [
					'type' => 'array',
					'example' => [1],
					'description' => s("Catégories de l'action, une au moins. La catégorie Culture est celle dont le fqn est {value}.", CATEGORIE_CULTURE),
					'items' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Identifiant d'un élément `{value}`.", 'WorkCategory')],
				],
				'pace' => [
					'type' => 'string',
					'enum' => [Action::BY_HARVEST, Action::BY_AREA, Action::BY_PLANT],
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Calcul de la productivité de l'action, by-harvest en fonction de la quantité récoltée, by-area en fonction de la surface cultivée, by-plant en fonction du nombre de plants, ou null si elle n'est pas calculée. Avec une action hors de la catégorie Culture, envoyez null."),
				],
				'soil' => [
					'type' => 'boolean',
					'example' => FALSE,
					'description' => s("À true, l'action compte pour calculer le début ou la fin de l'assolement des séries. Avec une action hors de la catégorie Culture, envoyez false."),
				],
				'methods' => [
					'type' => 'array',
					'description' => s("Références des modes d'exécution proposés pour cette action"),
					'items' => ['type' => 'integer', 'format' => 'int64'],
				],
			],
		];

	}

}
?>
