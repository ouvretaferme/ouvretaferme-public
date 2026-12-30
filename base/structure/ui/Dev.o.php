<?php
namespace structure;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			'structure' => [
				'title' => s('Structure'),
				'description' => s("Votre structure et son organisation : son identité, ses réglages, ses ateliers et son système de production, et l'équipe qui y accède avec ses rôles et ses invitations.")
			],
			'structure\Configuration' => [
				'title' => s('Configuration'),
				'plural' => s('configurations'),
				'singular' => s('configuration'),
				'gender' => 'f',
				'description' => s('Les réglages de votre structure : régime de TVA, notes de stock, et pour une structure de production les saisons du plan de culture, les dimensions de planche par défaut et la certification bio. Une seule fiche par structure, en lecture seule sauf les saisons du plan de culture, que vous pouvez étendre d\'une saison à la fois.')
			],
			'structure\Invite' => [
				'title' => s('Invitations'),
				'plural' => s('invitations'),
				'singular' => s('invitation'),
				'gender' => 'f',
				'description' => s('Les invitations à rejoindre l\'équipe de votre structure : rôle attribué à l\'arrivée, adresse e-mail destinataire, date d\'expiration et nombre d\'utilisations. Créer une invitation avec une adresse e-mail l\'envoie immédiatement.')
			],
			'structure\Member' => [
				'title' => s('Membres'),
				'plural' => s('membres'),
				'singular' => s('membre'),
				'gender' => 'm',
				'description' => s('Les membres de l\'équipe de votre structure et le rôle attribué à chacun, y compris les personnes sans compte, qui figurent au planning sans se connecter. Un membre rejoint la structure en acceptant une invitation : il ne peut pas être créé par l\'API.')
			],
			'structure\Production' => [
				'title' => s('Ateliers'),
				'plural' => s('ateliers'),
				'singular' => s('atelier'),
				'gender' => 'm',
				'description' => s('Les ateliers de production de votre structure (maraichage, arboriculture, apiculture…), avec leur surface, leur mécanisation et leur certification.')
			],
			'structure\Role' => [
				'title' => s('Rôles'),
				'plural' => s('rôles'),
				'singular' => s('rôle'),
				'gender' => 'm',
				'description' => s('Les rôles que vous attribuez aux membres de votre structure, et les droits que chacun ouvre sur la planification, la vente, les analyses et la comptabilité.')
			],
			'structure\System' => [
				'title' => s('Système de production'),
				'plural' => s('systèmes de production'),
				'singular' => s('système de production'),
				'gender' => 'm',
				'description' => s('Le système de production de votre structure : lieu, surface, sol, main d\'œuvre et répartition des circuits de vente. Une seule fiche par structure.')
			],
			'structure\Structure' => [
				'title' => s('Structure courante'),
				'plural' => s('structures'),
				'singular' => s('structure'),
				'gender' => 'f',
				'description' => s('La structure à laquelle votre clé d\'API est rattachée : identité, statut juridique et abonnement.')
			]
		];

	}

	public static function apiRoutes(): array {

		$seasons = fn(string $description) => [
			'description' => $description,
			'schema' => [
				'type' => 'object',
				'properties' => [
					'seasonFirst' => ['type' => 'integer', 'description' => s("Première saison du plan de culture")],
					'seasonLast' => ['type' => 'integer', 'description' => s("Dernière saison du plan de culture")],
				],
			],
		];

		return [
			'GET configuration' => [
				'precondition' => [],
			],
			'PATCH configuration/seasonFirst' => [
				'label' => s("Ouvrir la saison qui précède la première"),
				'precondition' => [],
				'body' => FALSE,
				'response' => $seasons(s("Les saisons du plan de culture après l'ouverture.")),
			],
			'PATCH configuration/seasonLast' => [
				'label' => s("Ouvrir la saison qui suit la dernière"),
				'precondition' => [],
				'body' => FALSE,
				'response' => $seasons(s("Les saisons du plan de culture après l'ouverture. Une saison plus de dix ans après l'année en cours est refusée en 400.")),
			],
			'GET me' => [
				'precondition' => [],
			],
			'GET system' => [
				'precondition' => [],
				'response' => [
					'description' => s("Le système de production de la structure."),
					'schema' => ['$ref' => '#/components/schemas/System'],
				],
			],
			// Fermer une structure ferme aussi l'accès de son équipe (MemberLib::synchronizeStructureStatus()), et
			// l'API refuse alors la clé en 403 avant la route (MemberLib::isAdmin()), comme pour une AMAP, qui n'a pas
			// l'API (Structure::acceptApi()) : la 412 n'est jamais levée, d'où []
			'POST invite' => [
				'precondition' => [],
			],
			'DELETE invite/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne pouvez plus supprimer une invitation dont la limite d'utilisations est atteinte."),
				],
			],
			// Member_0_1betaApi::load() ne refuse que PUT et DELETE : les deux lectures ne lèvent jamais ses 412, d'où []
			'GET memberList' => [
				'precondition' => [],
			],
			'GET member/{id}' => [
				'precondition' => [],
			],
			'PUT member/{id}' => [
				'precondition' => [
					'no_access_not_writable' => s("Cette personne n'a plus accès à votre structure. Pour lui redonner un accès, invitez-la de nouveau."),
					'admin_not_writable' => s("Vous ne pouvez changer le rôle d'un administrateur que dans Ouvretaferme."),
					'ghost_not_writable' => s("Vous ne pouvez donner un rôle à une personne sans compte qu'en l'invitant depuis Ouvretaferme."),
				],
			],
			'DELETE member/{id}' => [
				'precondition' => [
					'accept_delete' => s("Cette personne n'a déjà plus accès à votre structure."),
					'no_access_not_writable' => s("Cette personne n'a déjà plus accès à votre structure."),
					'admin_not_writable' => s("Vous ne pouvez retirer l'accès d'un administrateur que dans Ouvretaferme."),
					'ghost_not_writable' => s("Vous ne pouvez supprimer une personne sans compte que dans Ouvretaferme, une fois hors du planning."),
				],
			],
			'POST role' => [
				'precondition' => [
					'accept_create' => s("Les rôles de votre structure sont fixés à sa création, vous ne pouvez pas en ajouter."),
				],
			],
			'PUT role/{id}' => [
				'precondition' => [
					'accept_update' => s("Ce rôle est fixe, vous ne pouvez pas le modifier."),
				],
			],
			'DELETE role/{id}' => [
				'precondition' => [
					'accept_delete' => s("Ce rôle est fixe, vous ne pouvez pas le supprimer."),
				],
			],
		];

	}

	/**
	 * Le lien d'invitation, calculé et non stocké, les réglages de culture, lus dans map\Configuration, les notes de stock,
	 * lues dans product\Configuration, et la position du lieu. L'adresse, la limite et l'expiration d'une invitation et
	 * les surfaces d'un atelier disent quand une valeur est refusée, ce que la colonne ne dit pas.
	 */
	public static function apiFields(): array {

		return [
			'structure\Configuration' => [
				'seasonFirst' => ['type' => 'integer', 'minimum' => 0, 'description' => s("Première saison du plan de culture")],
				'seasonLast' => ['type' => 'integer', 'minimum' => 0, 'description' => s("Dernière saison du plan de culture")],
				'defaultBedLength' => ['type' => 'integer', 'minimum' => 1, 'nullable' => TRUE, 'description' => s("Longueur de planche par défaut, en mètres")],
				'defaultBedWidth' => ['type' => 'integer', 'minimum' => 1, 'nullable' => TRUE, 'description' => s("Largeur de planche par défaut, en centimètres")],
				'defaultAlleyWidth' => ['type' => 'integer', 'minimum' => 1, 'nullable' => TRUE, 'description' => s("Largeur de passe-pied par défaut, en centimètres")],
				'stockNotes' => ['type' => 'string', 'nullable' => TRUE, 'example' => 'exemple', 'description' => s("Notes de la page des stocks, null tant qu'elles sont désactivées")],
				'stockNotesUpdatedAt' => ['type' => 'string', 'pattern' => '^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$', 'nullable' => TRUE, 'example' => '2026-04-15 09:30:00', 'description' => s("Date et heure de la dernière modification des notes de stock, au format AAAA-MM-JJ HH:MM:SS")],
				'stockNotesUpdatedBy' => ['type' => 'integer', 'format' => 'int64', 'nullable' => TRUE, 'example' => 1, 'description' => s("Utilisateur qui a modifié les notes de stock en dernier. Identifiant d'un élément `User`.")],
			],
			'structure\Invite' => [
				'email' => ['type' => 'string', 'format' => 'email', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Adresse e-mail de la personne invitée, ou null pour un lien à transmettre. Obligatoire pour un conseiller de réseau.")],
				'limit' => ['type' => 'integer', 'minimum' => 0, 'nullable' => TRUE, 'example' => NULL, 'description' => s("Nombre de fois où l'invitation peut servir, ou null pour une invitation sans limite. Avec une adresse e-mail, l'invitation sert une seule fois. Envoyez null ou 1.")],
				'expiresAt' => ['type' => 'string', 'format' => 'date', 'nullable' => TRUE, 'example' => NULL, 'description' => s("Dernier jour où l'invitation peut servir, au format AAAA-MM-JJ, ou null pour une invitation sans date d'expiration. Le jour donné ne peut pas être passé.")],
				'link' => ['type' => 'string', 'format' => 'uri', 'nullable' => TRUE, 'description' => s("Lien à transmettre pour utiliser l'invitation sans e-mail, null sans l'accès general.team:write ou general:write")],
			],
			'structure\Production' => [
				'fqn' => ['type' => 'string', 'example' => 'maraichage', 'description' => s("Type de l'atelier, choisi à la création")],
				'production' => ['type' => 'integer', 'nullable' => TRUE, 'description' => s("Identifiant du type de l'atelier, à reprendre dans le critère productions de aidList")],
				'area' => ['type' => 'number', 'minimum' => 0, 'maximum' => 500, 'nullable' => TRUE, 'example' => 1.5, 'description' => s("Surface en plein champ, en hectares, pour un atelier de type {value}. Avec un autre type, envoyez null.", implode(', ', Production::getOptions('area')))],
				'areaGreenhouse' => ['type' => 'integer', 'minimum' => 50, 'nullable' => TRUE, 'example' => 200, 'description' => s("Surface sous tunnel, en m², pour un atelier de type {value}. Avec un autre type, envoyez null.", implode(', ', Production::getOptions('areaGreenhouse')))],
				'startedAt' => ['type' => 'integer', 'nullable' => TRUE, 'example' => 2020, 'description' => s("Année de démarrage de l'atelier")],
			],
			'structure\Structure' => [
				'logo' => [
					'type' => 'string',
					'format' => 'uri',
					'nullable' => TRUE,
					'description' => s("Adresse du logo, ou null si la structure n'en a pas"),
				],
			],
			// Un `point`, que la base rend en liste : sans cette déclaration la référence annoncerait un texte
			'structure\System' => [
				'placeLngLat' => [
					'type' => 'array',
					'nullable' => TRUE,
					'description' => s("Position du lieu de production, en [longitude, latitude]. Obligatoire quand place est renseigné. Avec place à null, envoyez null."),
					'minItems' => 2,
					'maxItems' => 2,
					'items' => ['type' => 'number'],
				],
			],
			'structure\Member' => [
				'user' => [
					'description' => s("Identité du membre"),
					'allOf' => [['$ref' => '#/components/schemas/User']],
				],
			],
		];

	}

}
?>
