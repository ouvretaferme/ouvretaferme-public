<?php
namespace toolbox;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			'toolbox' => [
				'title' => s('Boite à outils'),
				'description' => s('Les outils de la Boite à outils qui portent des données propres à votre structure. La pluviométrie, avec vos pluviomètres et leurs relevés, le carnet d\'entretien du matériel, avec les matériels suivis, les relevés de leur compteur, leurs entretiens planifiés et leur historique, et la consommation d\'eau, avec vos compteurs d\'eau et leurs relevés. On y trouve aussi le catalogue E-Phy des produits phytopharmaceutiques sur lequel repose le carnet de traitement, qui n\'est la donnée de personne en particulier, et le référentiel du calculateur des besoins en fertilisation, avec ses cultures, ses matières et leurs sources, commun à toutes les structures.')
			],
			'toolbox\Equipment' => [
				'title' => s('Matériels suivis'),
				'plural' => s('matériels suivis'),
				'singular' => s('matériel suivi'),
				'gender' => 'm',
				'description' => s('Les matériels suivis dans le carnet d\'entretien, avec un compteur d\'heures, de kilomètres, ou sans compteur. Suivre un matériel demande qu\'il existe déjà dans la ressource tool, et il n\'est suivi qu\'une fois. Il n\'y a pas de suppression. Ne plus suivre un matériel le passe au statut inactive et lui garde ses relevés et son historique. Pour une modification, indiquez dans properties ce qui change, ou envoyez toutes les propriétés, status compris. Renvoyez alors active pour garder le suivi, ou inactive pour y mettre fin. Un matériel inactif refuse ensuite toute modification, comme ses relevés, avec un code 412. POST equipment sur le même matériel le reprend avec son identifiant au lieu d\'en créer un second, et répond alors 200 au lieu de 201. Un matériel qui porte des valeurs de compteur ne change plus d\'unité. L\'immatriculation est facultative, tient en 20 caractères et est enregistrée en capitales.')
			],
			'toolbox\EquipmentReading' => [
				'title' => s('Relevés de compteur'),
				'plural' => s('relevés de compteur'),
				'singular' => s('relevé de compteur'),
				'gender' => 'm',
				'description' => s('Ce que le compteur d\'un matériel suivi affiche un jour donné, dans l\'unité du matériel. Il n\'y a qu\'un relevé par matériel et par jour : créer un relevé remplace celui du jour, et répond 200 avec le relevé du jour. Le premier relevé d\'un matériel fait repartir de sa valeur les entretiens réguliers au compteur dont plannedValue lui est inférieur ou égal, qui deviennent dus à cette valeur augmentée de everyValue, pour qu\'ils ne soient pas en retard dès la première saisie. Les relevés suivants ne changent aucune échéance. Un compteur ne recule pas. Un relevé inférieur à un relevé plus ancien, ou supérieur à un relevé plus récent, est refusé. Pour corriger une erreur, le même appel renvoyé avec "confirmed": true dans le corps est accepté. Une modification ne change que la valeur. Les relevés d\'un matériel inactif ne peuvent plus être créés, modifiés ni supprimés, ce que dit un code 412.')
			],
			'toolbox\Maintenance' => [
				'title' => s('Entretiens planifiés'),
				'plural' => s('entretiens planifiés'),
				'singular' => s('entretien planifié'),
				'gender' => 'm',
				'description' => s('Les entretiens à faire sur un matériel suivi, dus à une date, à une valeur du compteur, ou au premier des deux. Un entretien revient régulièrement quand il a une fréquence, au compteur ou en mois, et n\'est à faire qu\'une fois quand les deux fréquences sont à null. Les valeurs au compteur ne valent que pour un matériel à compteur. Il n\'y a pas de suppression, retirer un entretien le passe au statut deleted. Pour une modification, indiquez dans properties ce qui change, en envoyant ensemble les deux fréquences et les deux échéances, ou envoyez toutes les propriétés, status compris. Renvoyez alors active pour garder l\'entretien, ou deleted pour le retirer. Les entretiens retirés ne sont dans la liste qu\'avec ?status=deleted.')
			],
			'toolbox\MaintenanceDone' => [
				'title' => s('Entretiens faits'),
				'plural' => s('entretiens faits'),
				'singular' => s('entretien fait'),
				'gender' => 'm',
				'description' => s('L\'historique d\'un matériel suivi. Une ligne qui nomme un entretien planifié dit qu\'il a été fait ce jour-là. Elle fait repartir son échéance, ou le clôt s\'il n\'est à faire qu\'une fois. Son libellé est celui de l\'entretien. Envoyez name à null, à la création comme en modification. Avec maintenance à null, la ligne est un entretien non planifié, qui n\'entre qu\'à l\'historique sous le libellé donné dans name. L\'entretien nommé est un entretien encore actif du matériel donné. À la création, value à null prend le compteur dans les relevés du matériel. Quand le matériel n\'a aucun relevé, la ligne d\'un entretien dû au compteur seul doit donner value, et elle est refusée sans lui. Une valeur donnée devient aussi le relevé de ce jour et suit la règle d\'un relevé. Un compteur ne recule pas, et le même appel renvoyé avec "confirmed": true dans le corps est accepté. Une modification ne change ni le matériel, ni l\'entretien, et n\'accepte pas value. Quand la date d\'une ligne change, value est relu dans les relevés du matériel à la nouvelle date, et le relevé de l\'ancien jour reste. Sur un matériel dont le compteur a été retiré, la ligne déplacée garde value et l\'échéance au compteur de l\'entretien reste celle qu\'il portait. Un entretien fait pendant que le compteur est retiré ne fait pas repartir son échéance au compteur. Supprimer la ligne de la dernière fois où l\'entretien a été fait fait repartir son échéance de la fois d\'avant. Quand la ligne supprimée était la seule, l\'échéance d\'un entretien régulier reste celle qui avait été calculée, et vous la corrigez sur l\'entretien par plannedDate et plannedValue, donnés ensemble. Un jour à venir est refusé. Une ligne créée, déplacée ou supprimée avant la dernière fois où l\'entretien a été fait n\'entre qu\'à l\'historique et ne change pas son échéance. Quand l\'échéance repart d\'une ligne, un retard ignoré avant la date de cette ligne est oublié, et ignoredDate revient à null. Un compteur donné sur un matériel sans compteur est refusé, et value est rendu à null quand aucun relevé ne précède la date. Le relevé posé par une ligne reste quand la ligne est supprimée ou change de date. Un entretien à faire une seule fois redevient à faire quand sa ligne est supprimée. Deux créations identiques font deux lignes. Les lignes d\'un matériel inactif ne peuvent plus être modifiées ni supprimées, ce que dit un code 412. La photo d\'un entretien ne passe pas par l\'API.')
			],
			'toolbox\Gauge' => [
				'title' => s('Pluviomètres'),
				'plural' => s('pluviomètres'),
				'singular' => s('pluviomètre'),
				'gender' => 'm',
				'description' => s('Les emplacements où la pluie est relevée : une zone du parcellaire, ou la ferme entière quand la pluie n\'est pas relevée zone par zone. Un lieu ne reçoit qu\'un pluviomètre actif à la fois. Pour retirer un pluviomètre, passez son statut à inactive : il garde ses relevés, et il n\'y a pas de suppression.')
			],
			'toolbox\Rain' => [
				'title' => s('Relevés de pluie'),
				'plural' => s('relevés de pluie'),
				'singular' => s('relevé de pluie'),
				'gender' => 'm',
				'description' => s('Le total de pluie d\'un jour sur un pluviomètre, en mm. Il n\'y a qu\'un relevé par pluviomètre et par jour. Créer un relevé ajoute au jour au lieu de le remplacer, comme une seconde saisie dans l\'écran : envoyer deux fois 12 mm sur la même date laisse 24 mm. Pour fixer un total, modifiez le relevé du jour. Une quantité négative retire des mm à un jour qui en porte déjà autant, et le jour ramené à zéro perd son relevé. La création rend le jour tel qu\'il est après l\'ajout, avec son total, et non la seule quantité envoyée : elle répond 200, et un jour vidé rend un total de 0 sans identifiant.')
			],
			'toolbox\WaterMeter' => [
				'title' => s('Compteurs d\'eau'),
				'plural' => s('compteurs d\'eau'),
				'singular' => s('compteur d\'eau'),
				'gender' => 'm',
				'description' => s('Les compteurs d\'eau de la structure, chacun avec un nom et le nombre de chiffres qu\'il affiche pour les m³ entiers. Ce nombre de chiffres borne les relevés du compteur, et dit ce qu\'il a compté quand il repasse par zéro. Il ne descend pas sous le plus haut relevé du compteur en place, et un compteur remplacé dans l\'écran garde pour ses anciens relevés le nombre de chiffres qu\'il avait. Deux compteurs actifs ne portent pas le même nom. Il n\'y a pas de suppression. Supprimer un compteur le passe au statut inactive et lui garde ses relevés. Pour une modification, indiquez dans properties ce qui change, ou envoyez toutes les propriétés, status compris. Renvoyez alors active pour garder le compteur, ou inactive pour le supprimer. Un compteur inactif refuse ensuite toute modification, comme ses relevés, avec un code 412.')
			],
			'toolbox\WaterReading' => [
				'title' => s('Relevés de compteur d\'eau'),
				'plural' => s('relevés de compteur d\'eau'),
				'singular' => s('relevé de compteur d\'eau'),
				'gender' => 'm',
				'description' => s('Ce qu\'un compteur d\'eau affiche un jour donné, en m³, au dixième. Un relevé n\'est pas une consommation. La consommation est l\'écart entre deux relevés qui se suivent. Il n\'y a qu\'un relevé par compteur et par jour : créer un relevé remplace celui du jour, et répond 200 avec le relevé du jour. Un relevé plus bas que le précédent est accepté. Il dit que le compteur a fait le tour, et la consommation est alors comptée en passant par zéro, avec le nombre de chiffres du compteur. Un relevé reste sous ce que ce nombre de chiffres permet d\'afficher. Un jour à venir est refusé. Quand le compteur a été remplacé, le relevé du jour du changement porte changed, sa valeur est ce que le nouveau compteur affichait à sa pose, d\'où repartent les relevés suivants, et changedValue ce que l\'ancien affichait à sa dépose, vide s\'il n\'a pas été relevé. La consommation de ce jour-là est l\'écart entre le relevé précédent et changedValue, et vaut 0 sans lui. Ces deux champs sont en lecture seule, et vous déclarez un changement de compteur dans l\'écran. Une modification ne change que la valeur. Les relevés d\'un compteur inactif ne peuvent plus être créés, modifiés ni supprimés, ce que dit un code 412.')
			],
			// Les trois clés qui suivent sont des ressources d'API, exposées par toolbox. Leurs éléments sont dans reference.
			'toolbox\FertilizationCrop' => [
				'title' => s('Besoins en fertilisation des cultures'),
				'plural' => s('cultures du référentiel de fertilisation'),
				'singular' => s('culture du référentiel de fertilisation'),
				'gender' => 'f',
				'description' => s('Le référentiel des besoins en fertilisation des cultures, commun à toutes les structures et consultable uniquement, affiché par le calculateur des besoins en fertilisation. Pour chaque culture, plant donne l\'espèce de référence, la même que le champ reference d\'une espèce de la structure, et plantFqn et plantName la nomment. Les exportés donnent ce que la récolte emporte en azote (N), en phosphore (P2O5) et en potassium (K2O), en kg par tonne de produit frais, chacun avec le document qui le publie, et sont null quand aucun document ne le publie. Les rendements de référence sont dans yields, dans l\'ordre de l\'écran, chacun avec ce que la plante entière mobilise à ce rendement, en kg/ha, et la fiabilité affichée à l\'écran. L\'exporté à un rendement est l\'exporté par tonne multiplié par le rendement, en t/ha.')
			],
			'toolbox\FertilizationMaterial' => [
				'title' => s('Matières fertilisantes'),
				'plural' => s('matières fertilisantes'),
				'singular' => s('matière fertilisante'),
				'gender' => 'f',
				'description' => s('Les matières du calculateur des besoins en fertilisation, communes à toutes les structures et consultables uniquement. Les teneurs en azote (N), en phosphore (P2O5) et en potassium (K2O) sont en kg par tonne de produit brut, et une teneur null signifie que la matière n\'apporte pas l\'élément. availableNitrogen et availablePhosphate donnent la part de l\'élément disponible la première année, de 0 à 1. Une part de phosphore null compte pour 1, comme pour le potassium, entièrement disponible d\'après les documents retenus. La liste est triée par identifiant, et position donne l\'ordre de l\'écran.')
			],
			'toolbox\FertilizationSource' => [
				'title' => s('Sources du référentiel de fertilisation'),
				'plural' => s('sources du référentiel de fertilisation'),
				'singular' => s('source du référentiel de fertilisation'),
				'gender' => 'f',
				'description' => s('Les documents publiés dont le référentiel des besoins en fertilisation tire ses valeurs, avec le libellé court que l\'écran affiche et leur adresse. Les cultures, leurs rendements et les matières les désignent par leur identifiant.')
			],
		];

	}

	/**
	 * Le lieu d'un pluviomètre, dont une corrélation change la valeur en sortie comme en entrée,
	 * l'immatriculation d'un matériel, enregistrée en capitales (`Equipment::properties()`), l'échéance
	 * d'un entretien, que le carnet calcule (`MaintenanceLib::fill()`), et la confirmation
	 * d'un relevé ou du compteur d'un entretien fait, qui n'est pas une colonne et ne se lit donc que
	 * dans le corps. Le libellé d'un entretien fait dépend de l'entretien qu'il nomme : les deux exemples
	 * s'envoient ensemble.
	 */
	public static function apiFields(): array {

		return [
			'toolbox\FertilizationCrop' => [
				'plant' => [
					'type' => 'integer',
					'format' => 'int64',
					'description' => s("Référence de l'espèce du référentiel national, que rend plantListGlobal et que désigne le champ reference d'une espèce de plantList."),
				],
				'plantFqn' => ['type' => 'string', 'description' => s("Code de l'espèce du référentiel national, le fqn que rend plantListGlobal")],
				'plantName' => ['type' => 'string', 'description' => s("Nom de l'espèce du référentiel national")],
				'yields' => [
					'type' => 'array',
					'description' => s("Les rendements de référence de la culture, dans l'ordre de l'écran."),
					'items' => [
						'type' => 'object',
						'properties' => [
							'id' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Identifiant du rendement de référence")],
							'name' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Ce que le document distingue à ce rendement, une conduite ou un type de produit (plein champ, serre, en bottes), null quand il n'en distingue pas")],
							'yield' => ['type' => 'number', 'nullable' => TRUE, 'description' => s("Rendement en t/ha, null quand le document ne dit pas à quel rendement il a mesuré")],
							'nitrogen' => ['type' => 'number', 'description' => s("Azote (N) que la plante entière mobilise à ce rendement, en kg/ha")],
							'phosphate' => ['type' => 'number', 'nullable' => TRUE, 'description' => s("Phosphore (P2O5) que la plante entière mobilise à ce rendement, en kg/ha, null quand le document ne le publie pas")],
							'potash' => ['type' => 'number', 'nullable' => TRUE, 'description' => s("Potassium (K2O) que la plante entière mobilise à ce rendement, en kg/ha, null quand le document ne le publie pas")],
							'source' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Référence du document qui publie le mobilisé")],
							'confidence' => [
								'type' => 'object',
								'description' => s("La fiabilité que l'écran marque, de 1 (peu fiable) à 3 (assez fiable). Le niveau 3 demande plusieurs documents concordants pour une même valeur."),
								'properties' => [
									'mobilized' => ['type' => 'integer', 'description' => s("Fiabilité du mobilisé")],
									'exported' => ['type' => 'integer', 'nullable' => TRUE, 'description' => s("Fiabilité de l'exporté à ce rendement, qui tombe à 1 quand l'exporté dépasse le mobilisé pour au moins un élément. null quand l'exporté n'est calculable pour aucun élément, faute de document ou de rendement")],
									'exceeded' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => FertilizationLib::ELEMENTS], 'description' => s("Les éléments dont l'exporté dépasse le mobilisé, vide s'il n'y en a aucun")],
								],
							],
						],
					],
				],
			],
			'toolbox\Gauge' => [
				'zone' => [
					'type' => 'integer',
					'format' => 'int64',
					'nullable' => TRUE,
					'description' => s("Référence de la zone du parcellaire où la pluie est relevée, ou null pour le pluviomètre de la ferme entière."),
				],
			],
			'toolbox\Equipment' => [
				'registration' => [
					'type' => 'string',
					'minLength' => 1,
					'maxLength' => 20,
					'nullable' => TRUE,
					'example' => 'AB-123-CD',
					'description' => s("Immatriculation. Elle est enregistrée en capitales, et vous relisez AB-123-CD quand vous envoyez ab-123-cd."),
				],
			],
			'toolbox\EquipmentReading' => [
				'confirmed' => [
					'type' => 'boolean',
					'writeOnly' => TRUE,
					'nullable' => TRUE,
					// Le corps d'exemple reprend l'exemple de chaque champ : à true, il confirmerait d'office.
					'example' => FALSE,
					'description' => s("À true, accepte un relevé inférieur à un relevé plus ancien ou supérieur à un relevé plus récent, pour corriger une erreur. Absent des réponses."),
				],
			],
			'toolbox\MaintenanceDone' => [
				'maintenance' => [
					'type' => 'integer',
					'format' => 'int64',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Entretien planifié qui a été fait, ou null pour un entretien non planifié. Identifiant d'un élément `{value}`.", 'Maintenance'),
				],
				'name' => [
					'type' => 'string',
					'minLength' => 1,
					'maxLength' => 60,
					'nullable' => TRUE,
					'example' => s("Pneus"),
					'description' => s("Libellé d'un entretien non planifié. Avec un entretien planifié, envoyez null."),
				],
				'confirmed' => [
					'type' => 'boolean',
					'writeOnly' => TRUE,
					'nullable' => TRUE,
					// Le corps d'exemple reprend l'exemple de chaque champ : à true, il confirmerait d'office.
					'example' => FALSE,
					'gestures' => ['create'],
					'description' => s("À true, accepte un compteur inférieur à un relevé plus ancien ou supérieur à un relevé plus récent, pour corriger une erreur. Absent des réponses."),
				],
			],
			'toolbox\Maintenance' => [
				'due' => [
					'type' => 'string',
					'enum' => [MaintenanceLib::OVERDUE, MaintenanceLib::SOON],
					'nullable' => TRUE,
					'description' => s("État de l'échéance, tel que le carnet le montre : overdue pour un entretien en retard, soon à 60 jours ou moins, 50 heures ou moins, ou 1 000 kilomètres ou moins de l'échéance, null sinon. Toujours null sur un entretien qui n'est plus actif ou dont le matériel n'est plus suivi."),
				],
				'remainingDays' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'description' => s("Nombre de jours avant plannedDate, négatif une fois la date dépassée. null sans plannedDate, et sur un entretien qui n'est plus actif ou dont le matériel n'est plus suivi."),
				],
				'remainingValue' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'description' => s("Ce qui reste au compteur avant plannedValue, dans l'unité du matériel, négatif une fois la valeur dépassée. null sans plannedValue, sur un matériel sans compteur, tant que le matériel n'a aucun relevé, et sur un entretien qui n'est plus actif ou dont le matériel n'est plus suivi."),
				],
			],
		];

	}

	public static function apiRoutes(): array {

		return [
			'PUT equipment/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne suivez plus ce matériel. Suivez-le de nouveau pour pouvoir le modifier."),
				],
			],
			'PUT equipmentReading/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez modifier que les relevés d'un matériel à compteur que vous suivez."),
				],
			],
			'DELETE equipmentReading/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne suivez plus ce matériel. Suivez-le de nouveau pour pouvoir supprimer ses relevés."),
				],
			],
			'PUT gauge/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez pas modifier un pluviomètre supprimé. Posez-en un nouveau."),
				],
			],
			'PUT maintenance/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez modifier qu'un entretien encore à faire."),
				],
			],
			'PUT maintenanceDone/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne suivez plus ce matériel. Suivez-le de nouveau pour pouvoir modifier son historique."),
				],
			],
			'DELETE maintenanceDone/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne suivez plus ce matériel. Suivez-le de nouveau pour pouvoir retirer un entretien de son historique."),
				],
			],
			'PUT waterMeter/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez pas modifier un compteur supprimé. Créez-en un nouveau."),
				],
			],
			'PUT waterReading/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez plus modifier les relevés d'un compteur supprimé."),
				],
			],
			'DELETE waterReading/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne pouvez plus supprimer un relevé d'un compteur déjà supprimé."),
				],
			],
		];

	}

}
?>
