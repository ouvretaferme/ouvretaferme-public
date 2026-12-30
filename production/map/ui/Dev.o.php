<?php
namespace map;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			'map' => [
				'title' => s('Plan des parcelles'),
				'description' => s('Le plan de votre ferme, du plus large au plus fin : les parcelles, les jardins qui les découpent et les planches de culture.')
			],
			'map\Zone' => [
				'title' => s('Parcelles'),
				'plural' => s('parcelles'),
				'singular' => s('parcelle'),
				'gender' => 'f',
				'description' => s('Les parcelles qui composent le plan, chacune délimitée par un polygone et découpée en jardins. Une parcelle dessinée a la surface de son polygone, qui change donc avec lui, et l\'API refuse une autre surface.')
			],
			'map\Plot' => [
				'title' => s('Jardins'),
				'plural' => s('jardins'),
				'singular' => s('jardin'),
				'gender' => 'm',
				'description' => s('Les jardins d\'une parcelle, en plein champ ou couverts par un abri. La surface d\'un jardin couvert est calculée sur les dimensions de son abri. Dessiné dans une parcelle elle-même dessinée, un jardin prend les dimensions de son polygone, qui change avec la parcelle, et l\'API refuse d\'autres dimensions. Pour effacer ce polygone, envoyez aussi les dimensions de l\'abri. Un nouveau polygone trop étroit pour un abri est refusé. Un jardin en plein champ n\'a ni longueur ni largeur, et dessiné, il a la surface de son polygone, qui change donc avec lui. Le jardin des planches posées à même la parcelle est en lecture seule et suit sa parcelle. La parcelle d\'un jardin est choisie à sa création et ne change plus. L\'API ne permet pas de couvrir ou de découvrir un jardin.')
			],
			'map\Bed' => [
				'title' => s('Planches'),
				'plural' => s('planches'),
				'singular' => s('planche'),
				'gender' => 'f',
				'description' => s('Les planches de culture d\'un jardin, avec leurs dimensions. Les planches de remplissage, créées par le produit pour porter une culture posée sur un jardin entier, n\'apparaissent pas ici. Comme à l\'écran, vous pouvez supprimer une planche occupée par une série. Elle sort alors du plan et des listes, et les séries qui l\'ont cultivée gardent leur emplacement dans leur historique. Pour la garder sur le plan des saisons passées, modifiez plutôt sa dernière saison, seasonLast. L\'API refuse de déplacer une planche vers un jardin avec lequel elle n\'a aucune saison commune. Envoyez alors aussi ses nouvelles saisons.')
			]
		];

	}

	/**
	 * Le contour d'un jardin ou d'une parcelle. La colonne est un polygon, que le framework rend
	 * décodé : sans cette déclaration le schéma annoncerait la chaîne stockée et non la liste de
	 * points effectivement échangée, dans un sens comme dans l'autre.
	 */
	public static function apiFields(): array {

		$coordinates = [
			'type' => 'array',
			'nullable' => TRUE,
			'description' => s("Contour, en points [longitude, latitude]"),
			'items' => [
				'type' => 'array',
				'minItems' => 2,
				'maxItems' => 2,
				'items' => ['type' => 'number'],
			],
		];

		$season = fn(string $description) => ['type' => 'integer', 'nullable' => TRUE, 'example' => 2026, 'description' => $description];

		return [
			'map\Zone' => [
				'coordinates' => $coordinates,
				'area' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'example' => 1,
					'description' => s("Surface de la parcelle. Celle d'une parcelle tracée est calculée sur son contour. Envoyez alors null, cette surface ou celle que vous avez lue, car l'API refuse toute autre valeur. Sans contour, indiquez la surface.")
				],
				'seasonFirst' => $season(s("Première saison d'exploitation de la parcelle, parmi les saisons ouvertes dans le plan de culture de la structure, ou null si la parcelle n'en a pas. L'API la refuse si un jardin ou une planche de la parcelle finit plus tôt. Vous pouvez aussi renvoyer celle que vous avez lue, même hors de ces limites.")),
				'seasonLast' => $season(s("Dernière saison d'exploitation de la parcelle, parmi les saisons ouvertes dans le plan de culture de la structure, ou null si la parcelle n'en a pas. L'API la refuse si un jardin ou une planche de la parcelle commence plus tard. Cette valeur, null compris, est aussi donnée aux jardins et aux planches qui finissaient la même saison que la parcelle, ou qui finiraient plus tard. Vous pouvez aussi renvoyer celle que vous avez lue, même hors de ces limites."))
			],
			'map\Plot' => [
				'coordinates' => $coordinates,
				// L'exemple d'un abri de 1,5 m sur 1,5 m : une autre surface que celle de ses dimensions est refusée (Plot::area.unavailable)
				'area' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'example' => 2,
					'description' => s("Surface du jardin. Celle d'un abri est calculée sur sa longueur et sa largeur, et celle d'un jardin tracé sur son contour. Envoyez alors null, cette surface ou celle que vous avez lue, car l'API refuse toute autre valeur.")
				],
				'seasonFirst' => $season(s("Première saison d'exploitation du jardin, parmi les saisons ouvertes dans le plan de culture de la structure, ou null si le jardin n'en a pas. Cette saison est comprise entre la première et la dernière saison de la parcelle. L'API la refuse si une planche du jardin finit plus tôt. Vous pouvez aussi renvoyer celle que vous avez lue, même hors de ces limites.")),
				'seasonLast' => $season(s("Dernière saison d'exploitation du jardin, parmi les saisons ouvertes dans le plan de culture de la structure, ou null si le jardin n'en a pas. Cette saison est comprise entre la première et la dernière saison de la parcelle. L'API la refuse si une planche du jardin commence plus tard. Cette valeur, null compris, est aussi donnée aux planches qui finissaient la même saison que le jardin, ou qui finiraient plus tard. Vous pouvez aussi renvoyer celle que vous avez lue, même hors de ces limites."))
			],
			'map\Bed' => [
				'seasonFirst' => $season(s("Première saison d'exploitation de la planche, parmi les saisons ouvertes dans le plan de culture de la structure, ou null si la planche n'en a pas. Cette saison est comprise entre la première et la dernière saison du jardin. Vous pouvez aussi renvoyer celle que vous avez lue, même hors de ces limites, tant que la planche reste dans le même jardin.")),
				'seasonLast' => $season(s("Dernière saison d'exploitation de la planche, parmi les saisons ouvertes dans le plan de culture de la structure, ou null si la planche n'en a pas. Cette saison est comprise entre la première et la dernière saison du jardin. Vous pouvez aussi renvoyer celle que vous avez lue, même hors de ces limites, tant que la planche reste dans le même jardin."))
			],
		];

	}

	public static function apiRoutes(): array {

		return [
			'PUT plot/{id}' => [
				'precondition' => [
					'accept_update' => s("Ce jardin correspond aux planches posées à même la parcelle. Modifiez la parcelle."),
				],
			],
			'DELETE plot/{id}' => [
				'precondition' => [
					'accept_delete' => s("Ce jardin correspond aux planches posées à même la parcelle. Vous ne pouvez le supprimer qu'avec elle."),
				],
			],
		];

	}

}
?>
