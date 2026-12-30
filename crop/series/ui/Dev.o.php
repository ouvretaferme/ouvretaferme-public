<?php
namespace series;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			'series' => [
				'title' => s('Plan de culture'),
				'description' => s('Votre plan de culture pour la saison : les séries, ce qui y est mis en culture, et les interventions planifiées avec leurs commentaires.')
			],
			'series\Comment' => [
				'title' => s('Commentaires d\'interventions'),
				'plural' => s('commentaires d\'interventions'),
				'singular' => s('commentaire d\'intervention'),
				'gender' => 'm',
				'description' => s('Les commentaires laissés sur une intervention du planning. Chaque commentaire est rattaché à une intervention, et hérite d\'elle sa série et sa mise en culture.')
			],
			'series\Cultivation' => [
				'title' => s('Mises en culture'),
				'plural' => s('mises en culture'),
				'singular' => s('mise en culture'),
				'gender' => 'f',
				'description' => s('La culture d\'une variété au sein d\'une série, sur une saison donnée (surface, densité, dates, itinéraire technique).')
			],
			'series\Series' => [
				'title' => s('Séries'),
				'plural' => s('séries'),
				'singular' => s('série'),
				'gender' => 'f',
				'description' => s('Les séries de votre plan de culture : un regroupement de cultures menées ensemble, sur les mêmes emplacements (planches), pour une saison donnée.')
			],
			'series\Place' => [
				'title' => s('Emplacements'),
				'plural' => s('emplacements'),
				'singular' => s('emplacement'),
				'gender' => 'm',
				'description' => s('L\'occupation des planches : une ligne par planche et par série, avec le linéaire et la surface qu\'elle y occupe. Une intervention posée hors série y figure aussi, sans dimensions. Vous modifiez l\'assolement par les actions de la ressource série.')
			],
			'series\Slice' => [
				'title' => s('Répartitions de culture'),
				'plural' => s('répartitions de culture'),
				'singular' => s('répartition de culture'),
				'gender' => 'f',
				'description' => s('La part (en %, m², mL, nombre de plants ou de plateaux) qu\'une variété occupe au sein d\'une mise en culture, sur les différentes planches d\'une série.')
			],
			'series\Task' => [
				'title' => s('Interventions'),
				'plural' => s('interventions'),
				'singular' => s('intervention'),
				'gender' => 'f',
				'description' => s('Les interventions planifiées dans le planning. Chaque intervention est une occurrence d\'une action (semis, désherbage, récolte...), liée à une culture et éventuellement à une série. Le filtre updatedAtFrom ne rend que les interventions créées ou modifiées à partir de l\'instant donné, borne comprise, pour relire ce qui a changé depuis un passage précédent. Relisez à partir du plus grand updatedAt reçu, moins une marge de quelques minutes : une modification enregistrée pendant votre lecture peut porter une date antérieure à celle-ci. Une intervention peut alors revenir deux fois. Une intervention supprimée n\'est pas rendue par ce filtre.')
			],
			'series\Harvest' => [
				'title' => s('Récoltes'),
				'plural' => s('récoltes'),
				'singular' => s('récolte'),
				'gender' => 'f',
				'description' => s('Ce qui a été récolté, jour par jour : une ligne par intervention de récolte et par date, avec sa quantité et son unité. Vous saisissez les récoltes sur l\'intervention, qui met à jour les cumuls de la mise en culture, et elles sont ici en lecture seule. La période est obligatoire.')
			],
			'series\Timesheet' => [
				'title' => s('Temps de travail par intervention'),
				'plural' => s('temps de travail'),
				'singular' => s('temps de travail'),
				'gender' => 'm',
				'description' => s('Le temps passé sur une intervention : une ligne par intervention, par personne et par date. Vous désignez l\'intervention à la création, et elle donne à la ligne sa série, sa mise en culture et son espèce. Vous ne modifiez ensuite que la durée. La période est obligatoire.')
			]
		];

	}

	/** Sans ces libellés, la référence affiche un résumé fabriqué depuis le nom de la route. */
	public static function apiRoutes(): array {

		$beds = ['beds' => [
			'type' => 'array',
			'items' => ['type' => 'integer', 'format' => 'int64'],
			'example' => [1],
			'description' => s("Planches de la série. Chaque référence est l'identifiant d'un élément `Bed` de la structure."),
		]];

		// La taille se lit selon l'utilisation de la série : en mètres linéaires pour une série en
		// planches, en m² pour une série en bloc (PlaceLib::buildFromBeds()).
		$size = ['size' => [
			'type' => 'integer',
			'example' => 10,
			'description' => s("Linéaire en mètres pour une série en planches, surface en m² pour une série en bloc"),
		]];

		$batch = [
			'type' => 'array',
			'items' => ['type' => 'integer', 'format' => 'int64'],
			'example' => [1],
			'description' => s("Interventions du lot, au plus {value}. Chaque référence est l'identifiant d'un élément `Task` de la structure, et l'API refuse tout le lot si une référence est inconnue (Task::tasks.unknown).", \series\SeriesSetting::TASK_BATCH_LIMIT),
		];

		$batchResponse = [
			'type' => 'object',
			'properties' => [
				'list' => [
					'type' => 'array',
					'items' => ['$ref' => '#/components/schemas/Task'],
				],
				'changed' => [
					'type' => 'array',
					'items' => ['type' => 'integer', 'format' => 'int64'],
				],
			],
		];

		return [
			'PUT series/{id}' => [
				'precondition' => [
					'accept_update' => s("Rouvrez cette série pour pouvoir la modifier."),
				],
			],
			'POST seriesCultivation' => [
				'precondition' => [
					'accept_create' => s("Une ferme école ne peut pas ajouter de culture."),
				],
			],
			'PUT seriesCultivation/{id}' => [
				'precondition' => [
					'accept_update' => s("Pour modifier cette culture, rouvrez d'abord sa série. Une ferme école ne peut pas modifier de culture."),
				],
			],
			'DELETE seriesCultivation/{id}' => [
				'precondition' => [
					'accept_delete' => s("Une ferme école ne peut pas supprimer de culture."),
				],
			],
			'DELETE timesheet/{id}' => [
				'precondition' => [
					'accept_delete' => s("Activez le temps de travail de votre ferme pour pouvoir supprimer ce temps."),
				],
			],
			'PATCH series/{id}/addBeds' => [
				'label' => s("Assoler une série sur des planches"),
				'precondition' => [
					'accept_update' => s("Rouvrez cette série pour pouvoir l'assoler."),
				],
				'body' => [
					'type' => 'object',
					'required' => ['beds'],
					'properties' => $beds + ['size' => $size['size'] + ['description' => s("Taille posée sur chaque planche ajoutée, ramenée à la longueur de la planche si elle la dépasse. Sans elle, la série prend ce que la planche a de libre.")]],
				],
			],
			'PATCH series/{id}/removeBeds' => [
				'label' => s("Retirer des planches d'une série"),
				'precondition' => [
					'accept_update' => s("Rouvrez cette série pour pouvoir retirer ses planches."),
				],
				'body' => [
					'type' => 'object',
					'required' => ['beds'],
					'properties' => $beds,
				],
			],
			'PATCH series/{id}/bedSize' => [
				'label' => s("Changer la taille occupée sur une planche"),
				'precondition' => [
					'accept_update' => s("Rouvrez cette série pour pouvoir régler sa longueur assolée."),
				],
				'body' => [
					'type' => 'object',
					'required' => ['bed', 'size'],
					'properties' => ['bed' => ['type' => 'integer', 'format' => 'int64', 'example' => 1, 'description' => s("Planche déjà occupée par la série. Identifiant d'un élément `Bed` de la structure.")]] + $size,
				],
			],
			'PATCH series/{id}/clearBeds' => [
				'label' => s("Désassoler entièrement une série"),
				'precondition' => [
					'accept_update' => s("Rouvrez cette série pour pouvoir retirer ses planches."),
				],
				'body' => FALSE,
			],
			'PATCH series/{id}/close' => [
				'label' => s("Clôturer une série"),
				'precondition' => [
					'accept_close' => s("Vous ne pouvez clôturer qu'une série annuelle encore ouverte. Pour une culture pérenne en cours, arrêtez-la."),
				],
				'body' => [
					'type' => 'object',
					'properties' => [
						'outcome' => [
							'type' => 'string',
							'nullable' => TRUE,
							'enum' => [Series::SUCCESS, Series::FAILURE, Series::CANCELED, Series::MIXED],
							'description' => s("Dénouement de la série. Absent, il reste tel quel."),
						],
						'comment' => ['type' => 'string', 'nullable' => TRUE, 'description' => s("Commentaire de la série, en HTML. Absent, il reste tel quel.")],
					],
				],
			],
			'PATCH series/{id}/open' => [
				'label' => s("Réouvrir une série clôturée"),
				'precondition' => [
					'accept_open' => s("Vous ne pouvez rouvrir qu'une série clôturée."),
				],
				'body' => FALSE,
			],
			'PATCH series/{id}/continue' => [
				'label' => s("Continuer une culture pérenne sur la saison suivante"),
				'precondition' => [],
				'body' => FALSE,
				'response' => [
					'description' => s("La série de la saison suivante, que la route crée avec ses cultures, ses interventions tirées de l'itinéraire technique et ses emplacements. Elle garde perennialFirst et prend perennialSeason + 1 ; la série continuée passe en perennialStatus continued. L'API refuse en 400 Series::perennialStatus.continue une série qui n'est pas pérenne, dont vous avez déjà continué ou arrêté la saison, ou dont la structure n'a pas ouvert la saison suivante, et Series::duplicatePlaceConsistency une série dont un emplacement n'existe plus la saison suivante."),
					'schema' => ['$ref' => '#/components/schemas/Series'],
				],
			],
			'PATCH series/{id}/finish' => [
				'label' => s("Arrêter une culture pérenne"),
				'precondition' => [],
				'body' => FALSE,
				'response' => [
					'description' => s("La série relue, en perennialStatus finished, sa durée de vie ramenée à sa saison. L'API refuse en 400 Series::perennialStatus.finish une série qui n'est pas pérenne, ou dont vous avez déjà continué ou arrêté la saison."),
					'schema' => ['$ref' => '#/components/schemas/Series'],
				],
			],
			'POST timesheet/distribution' => [
				'label' => s("Répartir un temps sur plusieurs interventions"),
				'precondition' => [],
				'body' => [
					'type' => 'object',
					'required' => ['tasks', 'user', 'date', 'time'],
					'properties' => [
						'tasks' => [
							'type' => 'array',
							'items' => ['type' => 'integer', 'format' => 'int64'],
							'description' => s("Références des interventions entre lesquelles répartir le temps, au plus {value}", \series\SeriesSetting::TASK_BATCH_LIMIT),
						],
						'user' => ['type' => 'integer', 'format' => 'int64', 'description' => s("Membre de l'équipe qui a travaillé")],
						'date' => ['type' => 'string', 'format' => 'date', 'description' => s("Jour travaillé, qui ne peut pas être dans le futur")],
						'time' => ['type' => 'number', 'description' => s("Temps à répartir, en heures")],
						'distribution' => [
							'type' => 'string',
							'enum' => \series\Timesheet_0_1betaApi::DISTRIBUTIONS,
							'description' => s("Clé de répartition : parts égales par défaut, sinon au prorata de la surface de la série, de ses plants, ou de ce qui a été récolté ce jour-là"),
						],
					],
				],
			],
			'PATCH task/{id}/harvest' => [
				'label' => s("Saisir une récolte sur une intervention"),
				'precondition' => [],
				'body' => [
					'type' => 'object',
					'required' => ['quantity', 'date'],
					'properties' => [
						'quantity' => [
							'type' => 'number',
							'description' => s("Quantité récoltée, ajoutée au total de l'intervention. Négative pour corriger une saisie de trop, tant que ni le total ni la journée ne deviennent négatifs."),
						],
						'date' => [
							'type' => 'string',
							'format' => 'date',
							'description' => s("Jour de la récolte, qui date la ligne du journal des récoltes. Une quantité ajoutée est datée d'aujourd'hui au plus tard. Dans une série, ce jour tombe pendant l'année de la saison de la série, l'année précédente ou l'année suivante. Hors série, il est à moins de cinq ans d'aujourd'hui. Une quantité négative est acceptée à toutes les dates."),
						],
						'unit' => [
							'type' => 'string',
							'enum' => [Task::KG, Task::UNIT, Task::BUNCH],
							'description' => s("Unité de récolte, posée une seule fois. Sur une intervention qui en a déjà une, l'API refuse toute autre unité."),
						],
					],
				],
			],
			'PATCH task/{id}/done' => [
				'label' => s("Marquer une intervention faite"),
				'precondition' => [],
				'body' => [
					'type' => 'object',
					'required' => ['done'],
					'properties' => [
						'done' => [
							'type' => 'object',
							'example' => ['date' => '2026-04-15'],
							'description' => s("Moment où l'intervention a été faite, au jour près par date, ou à la semaine près par week quand le jour n'est pas connu. date l'emporte si les deux sont envoyés et ne peut pas être un jour à venir. Un traitement avec produit demande date. Quand seul week est envoyé, la semaine écrite est la plus tardive de week, de la semaine prévue et de celle du dernier temps de travail, sans dépasser la semaine en cours. La semaine écrite doit tomber à un an au plus de la saison de la série. Seule une intervention à faire peut être marquée faite."),
							'properties' => [
								'date' => [
									'type' => 'string',
									'format' => 'date',
									'example' => '2026-04-15',
									'description' => s("Jour où l'intervention a été faite, au format AAAA-MM-JJ"),
								],
								'week' => [
									'type' => 'string',
									'example' => '2026-W16',
									'description' => s("Semaine ISO où l'intervention a été faite, au format AAAA-Wss, de W01 à W53"),
								],
							],
						],
					],
				],
			],
			'PATCH task/{id}/todo' => [
				'label' => s("Remettre une intervention à faire"),
				'precondition' => [],
				'body' => FALSE,
				'response' => [
					'description' => s("L'intervention relue, sans semaine ni jour faits. L'API refuse en 400 Task::status.todo une intervention déjà à faire, et Task::todo.closed une intervention d'une série clôturée, que vous rouvrez d'abord par l'action open de la série."),
					'schema' => ['$ref' => '#/components/schemas/Task'],
				],
			],
			'POST task/plannedIncrement' => [
				'label' => s("Décaler plusieurs interventions"),
				'precondition' => [],
				'body' => [
					'type' => 'object',
					'required' => ['tasks', 'increment'],
					'properties' => [
						'tasks' => $batch,
						'increment' => [
							'type' => 'integer',
							'example' => 1,
							'description' => s("Nombre de semaines du décalage, négatif pour avancer les interventions, entre -26 et 26 et différent de zéro. Le jour prévu suit la semaine, et les interventions perdent leur ordre dans la semaine."),
						],
					],
				],
				'response' => [
					'description' => s("Les interventions du lot relues (list), et les références de celles que l'appel a changées (changed), ici tout le lot. La route refuse le lot entier, sans rien écrire, si une intervention est faite, n'a pas de semaine prévue ou appartient à une série clôturée (Task::tasks.postpone), ou si le décalage la mène hors de l'année de la saison de sa série, de l'année précédente et de l'année suivante (Task::planned.season, une erreur par intervention refusée). Une intervention déjà hors de ces trois années peut être décalée vers elles, en plusieurs appels au besoin."),
					'schema' => $batchResponse,
				],
			],
			'POST task/plannedUsers' => [
				'label' => s("Affecter une personne à plusieurs interventions"),
				'precondition' => [],
				'body' => [
					'type' => 'object',
					'required' => ['tasks', 'user', 'action'],
					'properties' => [
						'tasks' => $batch,
						'user' => [
							'type' => 'integer',
							'format' => 'int64',
							'example' => 1,
							'description' => s("Membre de l'équipe à affecter ou à retirer. La route ne l'affecte que s'il est dans l'équipe chaque semaine où tombe l'une des interventions. Identifiant d'un élément `{value}`.", 'User'),
						],
						'action' => [
							'type' => 'string',
							'enum' => ['add', 'delete'],
							'description' => s("add affecte la personne aux interventions, delete la leur retire."),
						],
					],
				],
				'response' => [
					'description' => s("Les interventions du lot relues (list), et les références de celles que l'appel a changées (changed) : une intervention déjà affectée à la personne, ou qui ne l'est pas pour un retrait, ne change pas. La route refuse le lot entier, sans rien écrire, si une intervention est faite (Task::tasks.todo), et pour add si une intervention n'a pas de semaine prévue ou tombe une semaine où la personne n'est pas dans l'équipe (Task::plannedUsers.absent)."),
					'schema' => $batchResponse,
				],
			],
		];

	}

	/**
	 * Les collections embarquées, qu'aucune colonne du module ne porte, et les champs qu'une création
	 * lit dans le corps sans les construire (Task_0_1betaApi::load(), Timesheet_0_1betaApi::load()).
	 */
	public static function apiFields(): array {

		// L'élément désigné se nomme comme le générateur nomme les autres références, pour que le client
		// sache quelle liste lit ses identifiants
		$reference = fn(string $description, string $element, bool $nullable = FALSE) => [
			'type' => 'integer',
			'format' => 'int64',
			'nullable' => $nullable,
			'gestures' => ['create'],
			'required' => ($nullable === FALSE),
			'example' => $nullable ? NULL : 1,
			'description' => rtrim($description, '.').'. '.s("Identifiant d'un élément `{value}`.", $element),
		];

		return [
			'series\Task' => [
				'status' => [
					'type' => 'string',
					'enum' => [Task::TODO, Task::DONE],
					'gestures' => ['create'],
					'required' => TRUE,
					'description' => s("Statut de l'intervention, à faire ou faite. Il est choisi à la création et décide de la date attendue, planned pour une intervention à faire, done pour une intervention faite. Il change ensuite par les actions done et todo de l'intervention, jamais par une modification."),
				],
				'planned' => [
					'type' => 'object',
					'nullable' => TRUE,
					'writeOnly' => TRUE,
					'description' => s("Moment où l'intervention est prévue, pour le statut todo et ignoré pour une intervention faite. Vous le donnez au jour près par date, ou à la semaine près par week quand le jour n'est pas encore fixé, et date l'emporte si les deux sont envoyés. Null ou un objet vide laisse l'intervention sans date prévue. Vous le relisez dans plannedDate et plannedWeek, plannedDate restant null quand seule la semaine est donnée. La semaine doit tomber à un an au plus de la saison de la série, ou à moins de cinq ans d'aujourd'hui pour une intervention hors série."),
					'properties' => [
						'date' => [
							'type' => 'string',
							'format' => 'date',
							'example' => '2026-04-15',
							'description' => s("Jour où l'intervention est prévue, au format AAAA-MM-JJ"),
						],
						'week' => [
							'type' => 'string',
							'example' => '2026-W16',
							'description' => s("Semaine ISO où l'intervention est prévue, au format AAAA-Wss, de W01 à W53"),
						],
					],
				],
				'done' => [
					'type' => 'object',
					'writeOnly' => TRUE,
					'description' => s("Moment où l'intervention a été faite, à envoyer avec le statut done et ignoré pour une intervention à faire. Vous le donnez au jour près par date, ou à la semaine près par week quand le jour n'est pas connu, et date l'emporte si les deux sont envoyés. Vous le relisez dans doneDate et doneWeek, doneDate restant null quand seule la semaine est donnée. La semaine doit tomber à un an au plus de la saison de la série, ou à moins de cinq ans d'aujourd'hui pour une intervention hors série."),
					'properties' => [
						'date' => [
							'type' => 'string',
							'format' => 'date',
							'example' => '2026-04-15',
							'description' => s("Jour où l'intervention a été faite, au format AAAA-MM-JJ"),
						],
						'week' => [
							'type' => 'string',
							'example' => '2026-W16',
							'description' => s("Semaine ISO où l'intervention a été faite, au format AAAA-Wss, de W01 à W53"),
						],
					],
				],
				'updatedAt' => [
					'type' => 'string',
					'format' => 'date-time',
					'nullable' => FALSE,
					'description' => s("Date et heure de la dernière modification de l'intervention, ou de sa création si elle n'a jamais été modifiée. C'est la date que compare le filtre updatedAtFrom."),
				],
				'category' => $reference(s("Référence de la catégorie de travail, qui borne les interventions possibles"), 'WorkCategory'),
				'series' => $reference(s("Référence de la série, ou null pour une intervention hors série"), 'Series', TRUE),
				'cultivation' => $reference(s("Référence de la mise en culture dans la série, ou null pour une intervention qui vaut pour toute la série. Obligatoire pour un travail de culture sur une série d'une seule espèce."), 'Cultivation', TRUE),
				// Deux champs construits que les sondes du générateur n'atteignent pas : seule une intervention de
				// culture les lit, et getPropertiesCreate() décide sur la catégorie que porte l'élément.
				'plant' => ['required' => FALSE] + $reference(s("Référence de l'espèce, pour une intervention de culture hors série. Dans une série, elle vient de la mise en culture."), 'Plant', TRUE),
				'variety' => ['required' => FALSE] + $reference(s("Référence de la variété cultivée, pour une intervention de culture"), 'Variety', TRUE),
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
					'items' => ['anyOf' => [['type' => 'integer', 'format' => 'int64'], ['type' => 'string', 'pattern' => '^amm-[0-9]+$']]],
					'example' => [],
					'description' => s("Références des produits de la structure, engrais pour une fertilisation, un seul produit phytosanitaire pour un traitement. Vous pouvez indiquer son numéro d'AMM à la place de sa référence, sous la forme amm-2190018. Pour une autre action, envoyez une liste vide."),
				],
				'harvestSize' => [
					'type' => 'integer',
					'format' => 'int64',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Référence du calibre d'une récolte. Pour une autre action, envoyez null. Identifiant d'un élément `Size`."),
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
					'description' => s("Apports en N, P, K et MgO d'une intervention de fertilisation, en nombres positifs, avec un point pour les décimales. Un apport inférieur à 0,1 vaut null. Pour une autre action, envoyez null."),
				],
				'treatment' => [
					'type' => 'object',
					'nullable' => TRUE,
					'description' => s("Traitement d'une intervention de l'action Traitement. Pour une autre action, envoyez null. À la création, sans dose ni bouillie, celles du produit sont enregistrées. En modification, la valeur d'une clé absente reste inchangée. Envoyez une chaine vide pour effacer part ou area. Quand vous changez ou retirez le produit, la dose, l'unité et la bouillie sont effacées. Renvoyez-les avec le produit corrigé. Une dose sans unité est refusée. Pour effacer tout le traitement, envoyez treatment à null sans properties. Vous ne pouvez pas retirer le produit ni la dose d'un traitement fait, ni sa surface s'il est hors série. Pour changer une intervention faite en traitement, envoyez aussi le produit et la dose. Hors série, envoyez aussi la surface. Dans une série, la série doit déjà avoir une surface."),
					'properties' => [
						'dose' => ['type' => 'number', 'nullable' => TRUE, 'description' => s("Dose par hectare, dans l'unité de unit. Nulle ou vide, elle est effacée.")],
						'unit' => ['type' => 'string', 'nullable' => TRUE, 'enum' => \work\RoutineLib::PHYTO_UNITS, 'description' => s("Unité de la dose. Sans dose, envoyez null.")],
						'water' => ['type' => 'integer', 'nullable' => TRUE, 'description' => s("Volume de bouillie, en litres par hectare. Nul ou vide, il est effacé. Il remplit celui du produit quand le produit n'en a pas, sauf sur un produit prêt à l'emploi.")],
						'part' => ['type' => 'number', 'nullable' => TRUE, 'minimum' => 1, 'maximum' => 100, 'description' => s("Part de la série traitée, en %, au dixième. 100 vaut la série entière. Hors série, envoyez null.")],
						'area' => ['type' => 'number', 'nullable' => TRUE, 'minimum' => 0.1, 'description' => s("Surface traitée en m², pour une intervention hors série. Dans une série, envoyez null.")],
					],
				],
				'treatmentStart' => [
					'type' => 'string',
					'pattern' => '^[0-9]{2}:[0-9]{2}(:[0-9]{2})?$',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Heure de début d'un traitement, au format HH:MM. Pour une autre action, envoyez null."),
				],
				'treatmentStop' => [
					'type' => 'string',
					'pattern' => '^[0-9]{2}:[0-9]{2}(:[0-9]{2})?$',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Heure de fin d'un traitement, au format HH:MM. Pour une autre action, envoyez null."),
				],
				'treatmentReentry' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'minimum' => 1,
					'example' => NULL,
					'description' => s("Délai de rentrée d'un traitement, en heures. Pour une autre action, envoyez null."),
				],
				'treatmentBbch' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'minimum' => 0,
					'maximum' => 99,
					'example' => NULL,
					'description' => s("Stade BBCH de la culture le jour d'un traitement. Pour une autre action, envoyez null."),
				],
			],
			'series\Timesheet' => [
				'task' => $reference(s("Référence de l'intervention sur laquelle le temps a été passé. Elle donne à la ligne sa série, sa mise en culture et son espèce."), 'Task'),
			],
			'series\Series' => [
				'season' => [
					'type' => 'integer',
					'example' => 2026,
					'description' => s("Année de la saison de la série, parmi les saisons ouvertes dans le plan de culture de la structure. Changer de saison ne déplace ni les interventions de la série ni ses récoltes prévues, qui doivent tomber pendant l'année de la nouvelle saison, l'année précédente ou l'année suivante. Une récolte prévue déjà hors de ces limites pour la saison actuelle n'empêche pas de changer la saison."),
				],
				'sequence' => [
					'type' => 'integer',
					'format' => 'int64',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Itinéraire technique dont la série est tirée, ou null pour une série sans itinéraire. Avec un itinéraire, à la création comme à la modification, il faut une clé qui a le scope production.sequence:read, et à la création chaque culture de cultivations désigne son espèce de l'itinéraire par crop, obligatoire. Sans cultivations, la série prend une culture par espèce de l'itinéraire, avec sa conduite et ses variétés, le cycle et la durée de vie de l'itinéraire, et son nom, son utilisation du sol, son mode et ses largeurs quand le corps ne les donne pas. Identifiant d'un élément `Sequence`."),
				],
				'bedWidth' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'minimum' => 1,
					'example' => 80,
					'description' => s("Largeur travaillée des planches en centimètres, refusée pour une série en surface libre (Series::bedWidth.unavailable), sauf null ou, en modification, la largeur déjà enregistrée."),
				],
				'alleyWidth' => [
					'type' => 'integer',
					'nullable' => TRUE,
					'minimum' => 1,
					'example' => 40,
					'description' => s("Largeur des passe-pieds en centimètres, null sans passe-pieds, refusée pour une série en surface libre (Series::alleyWidth.unavailable), sauf null ou, en modification, la largeur déjà enregistrée."),
				],
				'plants' => [
					'type' => 'array',
					'writeOnly' => TRUE,
					'gestures' => ['create'],
					'items' => ['type' => 'integer', 'format' => 'int64'],
					'example' => [1, 2],
					'description' => s("Espèces de la structure à cultiver, sans cultivations ni itinéraire : la série prend une culture neuve par espèce, sans conduite ni récolte attendue, et sans nom le nom de ses espèces ; en planches, sans largeurs, celles du plan de culture. Une espèce répétée (Series::plantsDuplicate) ou que la structure n'a pas (Series::plantsUnknown), et plants posé avec un itinéraire (Series::plantsSequence), sont refusés. Ignorée avec cultivations. Identifiants d'éléments `Plant`."),
				],
				'cultivations' => [
					'type' => 'array',
					'gestures' => ['create'],
					'description' => s("Cultures de la série, une par espèce, rendues sur demande par withCultivations. Sans elles, la route compose la série depuis son itinéraire (sequence) ou ses espèces (plants). Avec elles et sans itinéraire, une série sans nom prend le nom de ses espèces, et en planches, sans largeurs, celles du plan de culture. Pour créer une série, vous pouvez envoyer ses cultures dans la même forme : chacune donne plant, varietiesUnit, varietiesTool, varieties, distance, density, rows, plantSpacing, rowSpacing, seedling, seedlingSeeds, mainUnit, yieldExpected, harvestPeriodExpected, harvestMonthsExpected et harvestWeeksExpected, actions, les semaines des interventions d'implantation à créer avec la culture (semis-direct, semis-pepiniere ou plantation selon seedling, au format AAAA-Wss), et crop quand la série est créée depuis un itinéraire, l'identifiant de l'espèce de cet itinéraire dont la culture est l'exemplaire. Vous pouvez aussi donner unitWeight, le poids d'une pièce en kg, et bunchWeight, celui d'une botte. Absent, un poids est enregistré à null. Avec un itinéraire, l'API refuse une culture sans crop (Cultivation::crop.missing), avec crop à null (Series::cropsCheck) ou avec l'espèce d'un autre itinéraire (Cultivation::crop.sequence). Pour une série créée depuis un itinéraire, les trois champs harvest* sont ignorés. Les autres champs que la culture rend en lecture sont ignorés. L'appel est refusé, sans rien écrire, si une culture a une autre clé ou si actions a une autre clé que semis-direct, semis-pepiniere et plantation (property_unknown), si une étape avec une semaine ne correspond pas à seedling (Crop::actions.unavailable), ou si une culture donne crop sans itinéraire (Cultivation::crop.unavailable). À la modification d'une série, l'API refuse des cultures différentes de celles que la série porte (property_not_written). Modifiez une culture par la ressource seriesCultivation."),
					'items' => ['$ref' => '#/components/schemas/Cultivation'],
					'example' => [[
						'plant' => 1,
						'varietiesUnit' => Cultivation::PERCENT,
						'varietiesTool' => NULL,
						'varieties' => [],
						'distance' => Cultivation::SPACING,
						'density' => NULL,
						'rows' => 3,
						'plantSpacing' => 30,
						'rowSpacing' => NULL,
						'seedling' => Cultivation::YOUNG_PLANT_BOUGHT,
						'seedlingSeeds' => NULL,
						'mainUnit' => Cultivation::KG,
						'yieldExpected' => 2.5,
						'harvestPeriodExpected' => Cultivation::MONTH,
						'harvestMonthsExpected' => ['2026-07', '2026-08'],
						'harvestWeeksExpected' => NULL,
					]],
				],
				// Construit à la création hors de getPropertiesCreate(), après les cultures (SeriesLib::prepareCreate())
				'perennialLifetime' => [
					'type' => 'integer',
					'gestures' => ['create'],
					'nullable' => TRUE,
					'minimum' => 2,
					'example' => NULL,
					'description' => s("Nombre de saisons pendant lesquelles une culture pérenne reste en place, ou null quand cette durée n'est pas connue. À la création d'une série annuelle, envoyez null. Avec un itinéraire annuel, aucune durée n'est enregistrée, quelle que soit la valeur envoyée. En modification, envoyez ce champ seulement pour une série pérenne qui n'a pas été reconduite sur une saison suivante."),
				],
				'startWeek' => [
					'type' => 'integer',
					'writeOnly' => TRUE,
					'gestures' => ['create'],
					'minimum' => 1,
					'maximum' => 52,
					'example' => 12,
					'description' => s("Semaine où commence l'itinéraire technique de la série, qui décale toutes ses interventions. Sans elle, l'itinéraire garde ses semaines. Ignorée sans itinéraire."),
				],
				'startYear' => [
					'type' => 'integer',
					'writeOnly' => TRUE,
					'gestures' => ['create'],
					'enum' => [-1, 0],
					'example' => 0,
					'description' => s("0 si l'itinéraire commence l'année de la série, -1 s'il commence l'année d'avant. Vaut 0 par défaut. Ignorée sans itinéraire."),
				],
			],
			'series\Cultivation' => [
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
				'varietiesTool' => [
					'type' => 'integer',
					'format' => 'int64',
					'nullable' => TRUE,
					'example' => NULL,
					'description' => s("Référence de l'élément `Tool`, un plateau de semis de la structure, quand varietiesUnit vaut tray, et null pour toute autre unité."),
				],
				'harvestPeriodExpected' => [
					'type' => 'string',
					'enum' => [Cultivation::WEEK, Cultivation::MONTH],
					'example' => Cultivation::MONTH,
					'description' => s("Façon de donner la récolte attendue, week par les semaines de harvestWeeksExpected ou month par les mois de harvestMonthsExpected. L'autre liste est calculée."),
				],
				'harvestMonthsExpected' => [
					'type' => 'array',
					'nullable' => TRUE,
					'items' => ['type' => 'string', 'example' => '2026-07'],
					'example' => ['2026-07', '2026-08'],
					'description' => s("Mois de récolte attendus, au format AAAA-MM, pendant l'année de la saison de la série, l'année précédente ou l'année suivante, et sur deux ans au plus. Avec harvestPeriodExpected à week, ils sont calculés d'après les semaines. Envoyez alors null. Vous pouvez toujours renvoyer les mois que vous avez lus, même hors de ces limites."),
				],
				'harvestWeeksExpected' => [
					'type' => 'array',
					'nullable' => TRUE,
					'items' => ['type' => 'string', 'example' => '2026-W28'],
					'example' => NULL,
					'description' => s("Semaines ISO de récolte attendues, au format AAAA-Wss, pendant l'année de la saison de la série, l'année précédente ou l'année suivante, et sur deux ans au plus. Avec harvestPeriodExpected à month, elles sont calculées d'après les mois. Envoyez alors null. Vous pouvez toujours renvoyer les semaines que vous avez lues, même hors de ces limites."),
				],
				'varieties' => [
					'type' => 'array',
					'description' => s("Répartition des variétés de la culture, une part par variété. En écriture, envoyez la répartition entière, avec pour chaque part variety, null pour une variété inconnue, et la valeur dans l'unité de varietiesUnit (partPercent, partArea, partLength, partPlant ou partTray). partPercent et partTray acceptent des décimales, partArea, partLength et partPlant sont des entiers. Avec une liste vide, varietiesUnit est enregistré à percent et varietiesTool à null. L'appel est refusé, sans rien écrire, si varieties n'est pas une liste (Crop::varieties.list), si une part n'est pas un objet (Crop::varieties.object), si une de ses clés est inconnue (property_unknown), si variety manque ou est une chaine vide (Crop::varieties.variety) ou si une surface, une longueur ou un nombre de plants a des décimales (Crop::variety.partInteger)."),
					'example' => [],
					// Deux modules portent le nom Slice depuis l'exposition de l'itinéraire technique :
					// le générateur les préfixe de leur paquet (ApiDocLib::buildUniqueNames()).
					'items' => ['$ref' => '#/components/schemas/SeriesSlice'],
				],
			],
		];

	}

}
?>
