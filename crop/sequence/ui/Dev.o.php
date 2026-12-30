<?php
namespace sequence;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			'sequence' => [
				'title' => s('Itinéraires techniques'),
				'description' => s('Vos modèles de culture : les espèces menées ensemble, leur conduite, et les interventions à mener sur chacune. Vous pouvez créer des séries du plan de culture à partir d\'un itinéraire.')
			],
			'sequence\Sequence' => [
				'title' => s('Itinéraires'),
				'plural' => s('itinéraires techniques'),
				'singular' => s('itinéraire technique'),
				'gender' => 'm',
				'description' => s('Un modèle de culture, annuel ou pérenne, à partir duquel vous créez des séries. Envoyez ses espèces à la création de l\'itinéraire, puis modifiez chacune par la ressource sequenceCrop.')
			],
			'sequence\Crop' => [
				'title' => s('Espèces d\'un itinéraire'),
				'plural' => s('espèces d\'itinéraire'),
				'singular' => s('espèce d\'itinéraire'),
				'gender' => 'f',
				'description' => s('Une espèce dans un itinéraire technique, avec sa conduite (écartements ou densité, semis, rendement attendu) et la répartition des variétés qu\'on y met. Une même espèce n\'y figure qu\'une fois.')
			],
			'sequence\Flow' => [
				'title' => s('Interventions d\'un itinéraire'),
				'plural' => s('interventions d\'itinéraire'),
				'singular' => s('intervention d\'itinéraire'),
				'gender' => 'f',
				'description' => s('Une intervention modèle, datée en semaines relatives plutôt qu\'en dates : c\'est ce que le plan de culture déroule en interventions le jour où une série est créée depuis l\'itinéraire. Elle porte sur une espèce, ou sur tout l\'itinéraire. Une intervention unique est datée par weekOnly et yearOnly, les champs de début, de fin et de fréquence à null. Une intervention répétée est datée par weekStart, yearStart, weekStop, yearStop et frequency, weekOnly et yearOnly à null. Les semaines vont de 1 à 52, l\'année vaut -1 pour l\'année qui précède la série, 0 pour celle de la série et 1 pour la suivante. Dans un itinéraire pérenne, seasonOnly, ou seasonStart et seasonStop, disent la saison de la culture, et les années restent à null.')
			],
			'sequence\Slice' => [
				'title' => s('Variétés d\'une espèce d\'itinéraire'),
				'plural' => s('parts de variété'),
				'singular' => s('part de variété'),
				'gender' => 'f',
				'description' => s('La part d\'une variété dans une espèce d\'itinéraire, en pourcentage. Envoyez-la avec son espèce d\'itinéraire, sous varieties.')
			]
		];

	}

	/**
	 * Les collections embarquées, qu'aucune colonne du module ne porte, et les champs qu'une création
	 * lit dans le corps sans les construire (Crop_0_1betaApi::load(), Flow_0_1betaApi::load()).
	 */
	public static function apiFields(): array {

		$sequence = [
			'type' => 'integer',
			'format' => 'int64',
			'gestures' => ['create'],
			'required' => TRUE,
			'example' => 1,
		];

		$action = fn(string $description) => [
			'type' => 'object',
			'properties' => [
				'week' => ['type' => 'string', 'example' => '2026-W12', 'description' => s("Semaine au format AAAA-Wss, dont seul le numéro est retenu")],
				'year' => ['type' => 'integer', 'enum' => [-1, 0, 1], 'example' => 0, 'description' => s("Année de la semaine, -1 pour l'année qui précède la série, 0 pour celle de la série et 1 pour la suivante")],
			],
			'description' => $description,
		];

		return [
			'sequence\Sequence' => [
				'description' => [
					'type' => 'string',
					'nullable' => TRUE,
					'example' => '<p>Semis sous abri en mars, plantation en avril</p>',
					'description' => s("Description de l'itinéraire, en HTML, ou null."),
				],
				'bedWidth' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'minimum' => 1,
					'example' => 80,
					'description' => s("Largeur travaillée des planches en centimètres, refusée pour un itinéraire en surface libre (Sequence::bedWidth.unavailable), sauf null ou, en modification, la largeur déjà enregistrée."),
				],
				'alleyWidth' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'minimum' => 1,
					'example' => 40,
					'description' => s("Largeur des passe-pieds en centimètres, null sans passe-pieds, refusée pour un itinéraire en surface libre (Sequence::alleyWidth.unavailable), sauf null ou, en modification, la largeur déjà enregistrée."),
				],
				'perennialLifetime' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'minimum' => 2,
					'example' => NULL,
					'description' => s("Nombre de saisons pendant lesquelles une culture pérenne reste en place, ou null quand cette durée n'est pas connue. Pour un itinéraire annuel, envoyez null."),
				],
				'plantsList' => [
					'type' => 'array',
					'writeOnly' => TRUE,
					'gestures' => ['create'],
					'items' => ['type' => 'integer', 'format' => 'int64'],
					'example' => [1],
					'description' => s("Espèces que l'itinéraire réunit, au moins une. Une fois l'itinéraire créé, vous les modifiez par la ressource sequenceCrop. Chaque référence est l'identifiant d'un élément `Plant` de la structure."),
				],
			],
			'sequence\Crop' => [
				'sequence' => $sequence + [
					'description' => s("Référence de l'itinéraire technique. Vous ne pouvez plus la changer une fois l'espèce ajoutée. Identifiant d'un élément `Sequence`."),
				],
				'density' => [
					'type' => 'number',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Densité d'implantation, en plantes par m². Avec distance à spacing, elle est calculée d'après les rangs et les écartements. Envoyez alors null, ou la densité que vous avez lue."),
				],
				'rows' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'example' => 3,
					'description' => s("Nombre de rangs par planche. Avec distance à density, envoyez null."),
				],
				'plantSpacing' => [
					'type' => 'number',
					'nullable' => TRUE,
					'example' => 30,
					'description' => s("Espace sur le rang en centimètres. Avec distance à density, envoyez null."),
				],
				'rowSpacing' => [
					'type' => 'number',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Espace entre les rangs en centimètres. Avec distance à density, envoyez null."),
				],
				'seedlingSeeds' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'example' => 1,
					'description' => s("Nombre de graines, par trou pour un semis direct ou par plant pour un plant autoproduit. Avec une autre valeur de seedling, envoyez null."),
				],
				'varieties' => [
					'type' => 'array',
					'description' => s("Répartition des variétés de l'espèce, une part par variété. En écriture, chaque part donne variety, null pour une variété inconnue, et partPercent, qui accepte des décimales, et la liste remplace la répartition entière. L'appel est refusé, sans rien écrire, si varieties n'est pas une liste (Crop::varieties.list), si une part n'est pas un objet (Crop::varieties.object), si une de ses clés est inconnue (property_unknown) ou si variety manque ou est une chaine vide (Crop::varieties.variety)."),
					'items' => ['$ref' => '#/components/schemas/SequenceSlice'],
					'example' => [],
				],
				'actions' => [
					'type' => 'object',
					'writeOnly' => TRUE,
					'description' => s("Semaines d'implantation de l'espèce, une étape par clé, selon l'implantation choisie dans seedling, semis-direct pour un semis direct, semis-pepiniere et plantation pour un plant autoproduit, plantation pour un plant acheté. Une étape qui n'a pas encore d'intervention est créée, une étape qui en a déjà une est déplacée à la semaine envoyée. Quand le semis direct ou la plantation change de semaine, les interventions de l'espèce placées sur une seule semaine sont décalées d'autant, sauf le semis en pépinière et la récolte. Les interventions communes à l'itinéraire suivent la première espèce par ordre alphabétique. Une clé absente ou sans semaine ne change rien. Quand vous changez seedling, les interventions de l'implantation précédente restent dans l'itinéraire. Supprimez-les par la ressource sequenceFlow si vous n'en voulez plus. L'appel est refusé, sans rien écrire, si actions a une autre clé que semis-direct, semis-pepiniere et plantation, si une étape a une autre clé que week et year (property_unknown), si une étape avec une semaine ne correspond pas à seedling (Crop::actions.unavailable), si une étape à déplacer a plusieurs interventions, ou une intervention sur une période (Crop::actions.several), si le décalage dépasse 26 semaines (Flow::increment.check) ou s'il fait sortir une intervention de l'itinéraire (Flow::weekTooSoonAnnual ou Flow::weekTooLateAnnual, Flow::weekTooSoonPerennial ou Flow::weekTooLatePerennial pour un itinéraire pérenne). Dans un itinéraire pérenne, seules les interventions de la première saison sont déplacées."),
					'properties' => [
						ACTION_SEMIS_DIRECT => $action(s("Semis direct")),
						ACTION_SEMIS_PEPINIERE => $action(s("Semis en pépinière")),
						ACTION_PLANTATION => $action(s("Plantation")),
					],
					'example' => new \stdClass(),
				],
			],
			'sequence\Flow' => [
				'sequence' => $sequence + [
					'description' => s("Référence de l'itinéraire technique. Vous ne pouvez plus la changer une fois l'intervention créée. Identifiant d'un élément `Sequence`."),
				],
				'methods' => [
					'type' => 'array',
					'items' => ['type' => 'integer', 'format' => 'int64'],
					'example' => [],
					'description' => s("Références des méthodes de travail de l'action. Une référence d'une autre action ou d'une autre structure est refusée."),
				],
				'tools' => [
					'type' => 'array',
					'items' => ['type' => 'integer', 'format' => 'int64'],
					'example' => [],
					'description' => s("Références du matériel de la structure utilisé pour l'action. Un matériel d'une autre action ou d'une autre structure est refusé."),
				],
				'toolsQuantity' => [
					'type' => 'object',
					'nullable' => TRUE,
					'additionalProperties' => ['type' => 'integer', 'minimum' => 0],
					'example' => NULL,
					'description' => s("Nombre de chaque matériel de tools, avec la référence du matériel pour clé. Un matériel dont le nombre n'est pas saisi n'y figure pas, et 0 est un nombre saisi. En lecture seule."),
				],
				'toolsRemoved' => [
					'type' => 'array',
					'items' => ['type' => 'integer', 'format' => 'int64'],
					'example' => [],
					'description' => s("Références du matériel de tools retiré pendant l'intervention, et non posé. Sans nombre dans toolsQuantity, tout est retiré. En lecture seule."),
				],
				'products' => [
					'type' => 'array',
					'items' => ['type' => 'integer', 'format' => 'int64'],
					'example' => [],
					'description' => s("Références des produits de la structure, engrais pour une fertilisation, un seul produit phytosanitaire pour un traitement. Pour une autre action, envoyez une liste vide."),
				],
				'fertilizer' => [
					'type' => 'object',
					'nullable' => TRUE,
					'properties' => [
						'n' => ['type' => 'number', 'nullable' => TRUE, 'example' => 30],
						'p' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL],
						'k' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL],
						'mgo' => ['type' => 'number', 'nullable' => TRUE, 'example' => NULL],
					],
					'example' => NULL,
					'description' => s("Apports en N, P, K et MgO d'une fertilisation, en nombres positifs, avec un point pour les décimales. Un apport inférieur à 0,1 vaut null. Pour une autre action, envoyez null."),
				],
				'weekStart' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Première semaine d'une période, de 1 à 52. Avec weekOnly, envoyez null."),
				],
				'weekStop' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Dernière semaine d'une période, de 1 à 52. Avec weekOnly, envoyez null."),
				],
				'yearOnly' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'example' => 0,
					'description' => s("Année de weekOnly dans un itinéraire annuel, -1 pour l'année précédente, 0 pour celle de la saison, 1 pour la suivante. Sans weekOnly ou dans un itinéraire pérenne, envoyez null."),
				],
				'yearStart' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Année de weekStart dans un itinéraire annuel, avec les valeurs de yearOnly. Avec weekOnly ou dans un itinéraire pérenne, envoyez null."),
				],
				'yearStop' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Année de weekStop dans un itinéraire annuel, avec les valeurs de yearOnly. Avec weekOnly ou dans un itinéraire pérenne, envoyez null."),
				],
				'seasonOnly' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Saison unique de l'intervention dans un itinéraire pérenne. Dans un itinéraire annuel, envoyez null."),
				],
				'seasonStart' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Première saison de l'intervention dans un itinéraire pérenne. Avec seasonOnly ou dans un itinéraire annuel, envoyez null."),
				],
				'seasonStop' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Dernière saison de l'intervention dans un itinéraire pérenne. Avec seasonOnly ou dans un itinéraire annuel, envoyez null."),
				],
				'frequency' => [
					'type' => 'string',
					'enum' => Flow::model()->getPropertyEnum('frequency'),
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Fréquence de l'intervention, obligatoire pour une période, w1 à w4 pour une fois toutes les une à quatre semaines, m1 pour une fois par mois. Avec weekOnly, envoyez null."),
				],
			],
		];

	}

}
?>
