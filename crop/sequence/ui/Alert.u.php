<?php
namespace sequence;

class AlertUi {

	public static function getError(string $fqn): mixed {

		return match($fqn) {

			'Sequence::name.check' => s("Donnez un nom à l'itinéraire technique."),
			'Sequence::perennialLifetime.check' => s("La durée de vie d'une culture ne peut pas excéder 100 ans !"),
			'Sequence::perennialLifetime.unavailable' => s("Une culture annuelle n'a pas de durée de vie. Envoyez null."),
			'Sequence::bedWidth.check', 'Sequence::bedWidth.required' => s("Indiquez la largeur des planches, en centimètres."),
			'Sequence::bedWidth.unavailable', 'Sequence::alleyWidth.unavailable' => s("Un itinéraire technique en surface libre n'a ni planches ni passe-pieds, n'indiquez pas leur largeur."),
			'Sequence::plantsList.check' => s("Veuillez sélectionner au moins une espèce !"),
			'Sequence::plantsList.type' => s("Les espèces sont désignées par leur référence."),
			'Sequence::seriesYear' => fn(int $year) => s("Cette série a une intervention en {value}. Un itinéraire technique ne couvre que l'année précédente, la saison et l'année suivante. Corrigez la date de cette intervention pour créer l'itinéraire.", $year),

			'Crop::plant.check' => s("Vous n'avez pas choisi d'espèce !"),
			'Crop::plant.duplicate' => s("Cette espèce est déjà utilisée dans l'itinéraire technique !"),
			'Crop::deleteOnly' => s("Vous ne pouvez pas supprimer la seule production de l'itinéraire technique !"),
			'Crop::sequence.listed' => s("Une production du formulaire n'est plus sur l'itinéraire technique. Rechargez la page puis recommencez."),
			'Crop::seedling.check' => s("Choisissez l'implantation de la production."),
			'Crop::seedlingSeeds.unavailable' => s("Seuls un semis direct et un plant autoproduit ont un nombre de graines. Envoyez null."),
			'Crop::rows.unavailable', 'Crop::rowSpacing.unavailable', 'Crop::plantSpacing.unavailable' => s("Une culture conduite en densité n'a ni rangs ni écartements. Envoyez null, ou distance à spacing."),
			'Crop::density.unavailable' => s("Avec distance à spacing, la densité est calculée d'après les rangs et les écartements. Envoyez null, ou distance à density."),
			'Crop::actions.check' => s("Une semaine d'implantation sort des années que couvre l'itinéraire technique."),
			'Crop::actions.type' => s("Envoyez chaque étape d'implantation dans un objet, avec sa semaine dans week, au format AAAA-Wss. Dans year, 0 est l'année de la série, -1 la précédente et 1 la suivante."),
			'Crop::actions.unavailable' => fn(string $entry) => s("{value} ne correspond pas à seedling. Envoyez semis-direct pour sowing, semis-pepiniere et plantation pour young-plant, plantation pour young-plant-bought, et aucune étape pour null.", encode($entry)),
			'Crop::actions.several' => fn(string $entry) => s("L'espèce a plusieurs interventions pour {value}, ou une intervention sur une période. Modifiez avec sequenceFlow celle que vous voulez déplacer.", encode($entry)),
			'Crop::actions.start' => s("Indiquez la semaine de semis direct ou de plantation de chaque production."),
			'Crop::harvestWeeksExpected.check' => s("Une semaine de récolte sort des années que couvre l'itinéraire technique."),
			'Crop::plant.swap' => s("Vous ne pouvez pas échanger les espèces de deux productions d'un coup. Donnez d'abord une autre espèce à l'une d'elles, enregistrez, puis terminez l'échange."),
			'Crop::plant.removed' => s("Vous avez retiré une production et repris son espèce sur une autre. Gardez la production d'origine pour conserver ses interventions et ses séries."),

			'Crop::varieties.check' => s("Vous devez choisir au moins une variété."),
			'Crop::varieties.type' => s("Indiquez chaque variété de la répartition par sa référence, et sa part par un nombre."),
			'Crop::varieties.list' => fn(string $list) => s("{value} n'est pas une liste. Envoyez les variétés en liste, un objet par variété.", encode($list)),
			'Crop::varieties.object' => fn(string $entry) => s("{value} n'est pas un objet. Envoyez les variétés en liste, un objet par variété.", encode($entry)),
			'Crop::varieties.variety' => fn(string $property) => s("Indiquez dans {value} la référence d'une variété, ou null pour une variété inconnue.", encode($property)),
			'Crop::variety.createEmpty' => s("Vous devez indiquer un nom pour une variété que vous souhaitez ajouter."),
			'Crop::variety.createName' => s("Le nom de cette variété est trop long."),
			'Crop::variety.notExists' => s("La variété n'existe pas."),
			'Crop::variety.partZero' => s("Vous n'avez pas indiqué de répartition pour au moins une des variétés."),
			'Crop::variety.partInteger' => s("Au m², au mL, au plant ou à la graine, répartissez les variétés en nombres entiers. Seuls un pourcentage et un nombre de plateaux peuvent avoir une virgule."),
			'Crop::variety.duplicate' => s("Vous avez indiqué des variétés en doublon pour une culture."),
			'Crop::variety.concurrent' => s("Cette variété vient d'être créée par ailleurs, merci de recharger la page avant de recommencer."),

			'Flow::action.check' => s("Choisissez une intervention."),
			'Flow::action.usable' => s("Choisissez une intervention de votre structure."),
			'Flow::crop.empty' => s("Choisissez la production récoltée."),
			'Flow::crop.check', 'Flow::crop.harvest' => s("Choisissez une production de l'itinéraire technique."),
			'Flow::methods.type' => s("Les méthodes de travail sont désignées par leur référence."),
			'Flow::methods.unavailable' => s("Au moins une des méthodes de travail envoyées n'est pas proposée pour cette action ou n'existe pas dans votre structure. Retirez-la de la liste."),
			'Flow::tools.type' => s("Le matériel est désigné par sa référence."),
			'Flow::tools.unavailable' => s("Au moins un des matériels envoyés n'est pas proposé pour cette action ou n'existe pas dans votre structure. Retirez-le de la liste."),
			'Flow::toolsRemoved.type' => s("Le matériel à retirer est désigné par sa référence."),
			'Flow::toolsQuantity.type' => s("Pour chaque matériel, indiquez un nombre entier positif ou laissez le champ vide."),
			'Flow::toolsQuantity.removed' => s("Indiquez au moins 1 pour un matériel à retirer, ou laissez le champ vide pour tout retirer."),
			'Flow::products.type' => s("Les produits sont désignés par leur référence."),
			'Flow::products.unavailable' => s("Au moins un des produits envoyés n'est pas la référence d'un produit de votre structure pour cette action. Retirez-le de la liste. Un traitement n'a qu'un produit."),
			'Flow::fertilizer.type' => s("Les apports en azote, phosphore, potassium et magnésie sont des nombres."),
			'Flow::fertilizer.unavailable' => s("Seule une fertilisation a des apports, en nombres positifs, avec un point pour les décimales, sous les clés n, p, k et mgo. Pour une autre action, envoyez null."),
			'Flow::positions.check' => s("Le nouvel ordre des interventions n'est pas enregistré. Rechargez la page puis déplacez de nouveau l'intervention."),
			'Flow::seasonOnly.check', 'Flow::seasonStart.check', 'Flow::seasonStop.check' => s("Indiquez une saison de 1 à {value}.", Flow::model()->getPropertyRange('seasonOnly')[1]),
			'Flow::seasonOnly.empty' => s("Indiquez la saison."),
			'Flow::seasonStart.empty' => s("Indiquez la saison de début."),
			'Flow::seasonStop.consistency' => s("Indiquez une saison de fin après la saison de début."),
			'Flow::weekOnly.check', 'Flow::weekStart.check', 'Flow::weekStop.check' => s("Indiquez une semaine de 1 à {value}.", Flow::model()->getPropertyRange('weekOnly')[1]),
			'Flow::weekOnly.empty' => s("Indiquez la semaine."),
			'Flow::weekStart.empty' => s("Indiquez la semaine de début."),
			'Flow::weekStop.empty' => s("Indiquez la semaine de fin."),
			'Flow::yearOnly.empty' => s("Indiquez l'année."),
			'Flow::yearStart.empty' => s("Indiquez l'année de début."),
			'Flow::yearStop.empty' => s("Indiquez l'année de fin."),
			'Flow::weekStop.consistency' => s("Indiquez une semaine de fin après la semaine de début."),
			'Flow::weekOnly.consistency0', 'Flow::weekStart.consistency0', 'Flow::weekStop.consistency0' => s("Pour l'année N-1, indiquez une semaine de {min} à {max}.", ['min' => SequenceSetting::MIN_WEEK_MINUS_1, 'max' => Flow::model()->getPropertyRange('weekOnly')[1]]),
			'Flow::weekOnly.consistency2', 'Flow::weekStart.consistency2', 'Flow::weekStop.consistency2' => s("Pour l'année N+1, indiquez une semaine de {min} à {max}.", ['min' => Flow::model()->getPropertyRange('weekOnly')[0], 'max' => SequenceSetting::MIN_WEEK_PLUS_1]),
			'Flow::frequency.empty' => s("Indiquez la fréquence de l'intervention sur cette période."),
			'Flow::frequency.check' => s("Envoyez w1, w2, w3, w4 ou m1."),
			'Flow::weekStart.unavailable', 'Flow::weekStop.unavailable', 'Flow::frequency.unavailable' => s("Avec weekOnly, l'intervention n'a pas de période. Envoyez null, ou weekOnly à null."),
			'Flow::yearOnly.check', 'Flow::yearStart.check', 'Flow::yearStop.check',
			'Flow::yearOnly.unavailable', 'Flow::yearStart.unavailable', 'Flow::yearStop.unavailable' => s("Dans un itinéraire annuel, indiquez -1, 0 ou 1 dans yearOnly avec weekOnly, ou dans yearStart et yearStop pour une période. Dans les autres cas, envoyez null."),
			'Flow::seasonOnly.unavailable', 'Flow::seasonStart.unavailable', 'Flow::seasonStop.unavailable' => s("Dans un itinéraire annuel, envoyez null. Dans un itinéraire pérenne, indiquez seasonOnly seul, ou seasonStart et seasonStop."),
			'Flow::weekTooSoonPerennial' => s("Vous ne pouvez pas avancer davantage cette intervention !"),
			'Flow::weekTooLatePerennial' => s("Vous ne pouvez pas décaler davantage cette intervention !"),
			'Flow::weekTooSoonAnnual' => s("Une intervention ne peut pas démarrer plus tôt que la semaine {value} de l'année N - 1 !", SequenceSetting::MIN_WEEK_MINUS_1),
			'Flow::weekTooSoonAnnualNeutral' => fn($season) => s("Une série pour la saison {season} ne peut pas démarrer plus tôt que la semaine {week} de l'année précédente !", ['season' => $season, 'week' => SequenceSetting::MIN_WEEK_MINUS_1]),
			'Flow::weekTooLateAnnual' => s("Une intervention ne peut pas finir plus tard que la semaine {value} de l'année N + 1 !", SequenceSetting::MIN_WEEK_PLUS_1),
			'Flow::increment.check' => s("Vous ne pouvez pas décaler une intervention de plus de {value} semaines d'un coup", SequenceSetting::SHIFT_MAX),

			'Sequence::copyShift.check' => fn(Flow $eFlow, int $shift) => AlertUi::getCopyShift($eFlow, $shift),

			'Flow::flows.check' => s("Choisissez au moins une intervention."),

			default => NULL


		};


	}

	// L'intervention qu'un décalage de `$shift` semaines sort de sa saison, ou des années d'un itinéraire annuel, à sa
	// semaine dans l'original : la fin d'une période retardée, le début d'une période avancée. Publique, FailWatch
	// exécutant les messages de getError() dans sa propre portée (FailWatch::getMessage()).
	public static function getCopyShift(Flow $eFlow, int $shift): string {

		$bound = ($eFlow['weekOnly'] !== NULL) ? 'Only' : (($shift > 0) ? 'Stop' : 'Start');

		$values = [
			'action' => encode($eFlow['action']['name']),
			'week' => $eFlow['week'.$bound],
		];

		// Seule une pérenne a des saisons ; répétée, l'intervention se situe à la première des siennes
		$season = $eFlow['seasonOnly'] ?? $eFlow['seasonStart'];

		if($season !== NULL) {
			return s("Avec ce décalage, l'intervention {action} de la semaine {week} en saison {season} ne tient plus dans sa saison.", $values + ['season' => $season]);
		}

		$values['year'] = match($eFlow['year'.$bound]) {
			-1 => s("n-1"),
			0 => s("n"),
			1 => s("n+1"),
		};

		return ($shift > 0) ?
			s("Avec ce décalage, l'intervention {action} de la semaine {week} en année {year} finirait après la semaine {limit} de l'année n+1.", $values + ['limit' => SequenceSetting::MIN_WEEK_PLUS_1]) :
			s("Avec ce décalage, l'intervention {action} de la semaine {week} en année {year} démarrerait avant la semaine {limit} de l'année n-1.", $values + ['limit' => SequenceSetting::MIN_WEEK_MINUS_1]);

	}

	public static function getSuccess(string $fqn): ?string {

		return match($fqn) {

			'Sequence::created' => s("L'itinéraire technique a bien été créé."),
			'Sequence::createdFromSeries' => s("L'itinéraire technique a bien été créé à partir de la série."),
			'Sequence::updated' => s("L'itinéraire technique a bien été mis à jour."),
			'Sequence::duplicated' => s("L'itinéraire technique a bien été dupliqué ici !"),
			'Sequence::duplicatedCollection' => s("Vos copies de l'itinéraire technique figurent dans la liste."),
			'Sequence::deleted' => s("L'itinéraire technique a bien été supprimé."),
			default => NULL

		};

	}

}
?>
