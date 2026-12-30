<?php
namespace planning;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			'planning' => [
				'title' => s('Planning'),
				'description' => s('Le planning de la semaine, et son pense-bête partagé par toute l\'équipe.')
			],
			'planning\Reminder' => [
				'title' => s('Pense-bête'),
				'plural' => s('rappels'),
				'singular' => s('rappel'),
				'gender' => 'm',
				'description' => s('Un rappel du pense-bête est une ligne de texte rattachée à une semaine, avec un jour en option, que vous cochez une fois fait. Vous ne pouvez pas créer de rappel dans une semaine passée, ni modifier ou effacer un rappel coché dans une semaine passée. La liste renvoie chaque rappel une seule fois, avec sa semaine, même s\'il reste à faire les semaines suivantes.')
			]
		];

	}

	public static function apiFields(): array {

		return [
			'planning\Reminder' => [
				'week' => [
					'type' => 'string',
					'example' => '2026-W16',
					'gestures' => ['create'],
					'required' => FALSE,
					'description' => s("Semaine ISO du rappel, au format AAAA-Wss. À la création, envoyez-la avec date à null pour un rappel sans jour, ou avec un jour de cette semaine. Sans elle, la semaine du rappel est celle de date. En modification, elle n'est pas enregistrée et la semaine suit le jour, mais un jour qui ne tombe pas dans la semaine envoyée est refusé."),
				],
				'date' => [
					'type' => 'string',
					'format' => 'date',
					'nullable' => TRUE,
					'example' => '2026-04-15',
					'description' => s("Jour du rappel dans sa semaine, au format AAAA-MM-JJ, ou null pour un rappel sans jour. Envoyé sans week, il fixe la semaine du rappel. En modification, un jour d'une autre semaine déplace le rappel dans celle-ci. Vous ne pouvez pas placer un rappel dans une semaine passée, et un rappel coché ne change de jour que dans sa semaine."),
				],
			],
		];

	}

	/** Sans ces libellés, la référence affiche un résumé fabriqué depuis le nom de la route. */
	public static function apiRoutes(): array {

		return [
			'PUT reminder/{id}' => [
				'precondition' => [
					'accept_update' => s("Vous ne pouvez plus modifier un rappel coché dans une semaine passée."),
				],
			],
			'DELETE reminder/{id}' => [
				'precondition' => [
					'accept_delete' => s("Vous ne pouvez plus effacer un rappel coché dans une semaine passée."),
				],
			],
			'PATCH reminder/{id}/check' => [
				'label' => s("Cocher un rappel"),
				'body' => FALSE,
				'precondition' => [
					'accept_check' => s("Ce rappel est déjà coché."),
				],
			],
			'PATCH reminder/{id}/uncheck' => [
				'label' => s("Décocher un rappel"),
				'body' => FALSE,
				'precondition' => [
					'accept_uncheck' => s("Ce rappel n'est pas coché."),
				],
			],
		];

	}

}
?>
