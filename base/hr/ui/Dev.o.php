<?php
namespace hr;

class DevObserverUi {

	public static function apiLabels(): array {

		return [
			'hr' => [
				'title' => s('Équipe et temps de travail'),
				'description' => s("La vie de votre équipe au fil du temps : les périodes de présence de chaque membre, ses absences et les heures qu'il a travaillées.")
			],
			'hr\Absence' => [
				'title' => s('Absences'),
				'plural' => s('absences'),
				'singular' => s('absence'),
				'gender' => 'f',
				'description' => s('Les absences des membres de votre équipe : congés, RTT, récupération ou autre, avec leur durée.')
			],
			'hr\Contract' => [
				'title' => s('Contrats'),
				'plural' => s('contrats'),
				'singular' => s('contrat'),
				'gender' => 'm',
				'description' => s('Le contrat d\'une période de présence : son type, l\'horaire hebdomadaire et les jours travaillés. Une période a au plus un contrat. Les contrats sont en lecture seule dans l\'API, saisissez-les avec leur période dans l\'onglet Personnes.')
			],
			'hr\Presence' => [
				'title' => s('Présences'),
				'plural' => s('présences'),
				'singular' => s('présence'),
				'gender' => 'f',
				'description' => s('Les périodes de présence de chaque membre dans votre structure. Une présence sans date de fin est toujours en cours, et deux périodes ne peuvent pas se chevaucher pour un même utilisateur. Vous ne pouvez pas supprimer par l\'API la dernière présence d\'une personne, ce qui la ferait sortir de l\'équipe.')
			],
			'hr\Teammate' => [
				'title' => s('Équipe'),
				'plural' => s('personnes de l\'équipe'),
				'singular' => s('personne de l\'équipe'),
				'gender' => 'f',
				'description' => s('Les personnes qui travaillent dans votre structure, avec ou sans accès à Ouvretaferme. Vous ne pouvez ajouter une présence qu\'à une personne de l\'équipe.')
			],
			'hr\WorkingTime' => [
				'title' => s('Temps de travail par jour'),
				'plural' => s('temps de travail'),
				'singular' => s('temps de travail'),
				'gender' => 'm',
				'description' => s('Le temps travaillé par un membre de l\'équipe sur une journée. Une seule ligne par utilisateur et par date : renvoyer un temps pour une journée déjà saisie l\'écrase. Vous pouvez saisir ou corriger un temps depuis l\'API, pas le supprimer, et il ne peut pas être nul.')
			]
		];

	}

	/**
	 * Une journée se saisit par sa durée ou par ses horaires, selon le réglage de la structure (`Structure::hasTimeRange()`),
	 * que le générateur ne lit pas : il ne trouve que la durée. L'exemple est celui d'une structure qui saisit la durée.
	 */
	public static function apiFields(): array {

		$range = fn(string $description): array => [
			'writeDoc' => ['gestures' => ['create'], 'example' => NULL, 'description' => $description.' '.s("Envoyez-la si votre structure saisit les horaires de la journée, à la place de time, et n'envoyez rien ou null si elle saisit la durée.")],
		];

		return [
			'hr\WorkingTime' => [
				'time' => [
					'writeDoc' => ['gestures' => ['create'], 'description' => s("Temps travaillé, en heures. Envoyez-le si votre structure saisit la durée de la journée. Si elle saisit les horaires, l'API le calcule et refuse celui que vous envoyez.")],
				],
				'start' => $range(s("Heure d'arrivée.")),
				'end' => $range(s("Heure de départ, le même jour.")),
				'pause' => $range(s("Pause, en heures, null sans pause.")),
			],
		];

	}

	public static function apiRoutes(): array {

		// Le socle juge une absence par son acceptRead(), la RH allumée, qu'Absence_0_1betaApi::load() exige déjà en
		// refusant en 400 : sa 412 n'est jamais levée, d'où []
		return [
			'POST absence' => [
				'precondition' => [],
			],
			'PUT absence/{id}' => [
				'precondition' => [],
			],
			'DELETE absence/{id}' => [
				'precondition' => [],
			],
			// hr_closed ne se lève pas : l'API d'un producteur ou d'une boutique demande la même offre que la RH
			// (acceptFeature(FEATURE_API) dans Lime.s.php), et un groupe n'a aucune période de présence,
			// Teammate::acceptCreate() exigeant un producteur
			'DELETE presence/{id}' => [
				'precondition' => [
					'last_presence_not_deletable' => s("Vous ne pouvez supprimer la seule période de présence d'une personne que dans Ouvretaferme."),
				],
			],
			'POST teammate' => [
				'precondition' => [
					'accept_create' => s("Seule une ferme a un planning, vous ne pouvez pas y ajouter de personne."),
				],
			],
		];

	}

}
?>
