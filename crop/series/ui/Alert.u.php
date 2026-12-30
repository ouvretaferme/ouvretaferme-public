<?php
namespace series;

class AlertUi {

	/** Les séries qu'un refus nomme avant de compter les autres. */
	private const int SEASON_SERIES_LIMIT = 3;

	public static function getError(string $fqn, array $options = []): mixed {

		return match($fqn) {

			'csvVariety' => s("Dans votre fichier CSV, chaque colonne <i>variety_name</i> doit être suivie par une colonne <i>variety_part</i>."),

			'Series::plantsCheck' => s("Choisissez au moins une espèce."),
			'Series::plantsDuplicate' => s("Vous ne pouvez pas ajouter deux fois la même espèce à une série."),
			'Series::cropsCheck' => s("Indiquez la place de chaque espèce dans la succession."),
			'Series::plantsUnknown' => s("Une des espèces choisies n'existe pas sur votre ferme."),
			'Series::plantsSequence' => s("Choisissez un itinéraire ou des espèces, pas les deux. Une série tirée d'un itinéraire reprend ses espèces."),
			'Series::perennialLifetime.consistency' => s("Indiquez une durée de vie au moins égale au nombre d'années où la culture est déjà en place."),
			'Series::perennialLifetime.unavailable' => s("Une culture annuelle n'a pas de durée de vie. Envoyez null."),
			'Series::perennialSeason.check', 'Series::perennialSeason.lifetime' => s("Choisissez une année de production entre 1 et la durée de vie de la culture."),
			'Series::duplicatePerennial' => s("Dupliquez une culture pérenne depuis la page de sa série."),
			'Series::perennialStatus.continue' => s("Vous ne pouvez continuer qu'une culture pérenne en cours, vers une saison ouverte."),
			'Series::perennialStatus.finish' => s("Vous ne pouvez arrêter qu'une culture pérenne en cours."),
			'Series::duplicatePlaceConsistency' => s("Un emplacement de cette culture n'est pas utilisable cette saison. Changez-le dans votre plan d'assolement pour continuer la culture."),
			'Series::series.check' => s("Choisissez au moins une série."),
			'Series::name.check' => s("Indiquez un nom pour la série."),
			'Series::season.check' => s("Cette saison n'est pas ouverte sur votre ferme, vous pouvez l'ajouter depuis votre plan de culture."),
			'Series::season.future' => s("Vous pouvez planifier jusqu'à la saison {value}.", \map\Configuration::getSeasonMax()),
			'Series::season.tasks' => s("Des interventions de la série auraient lieu plus d'un an avant ou après la nouvelle saison. Décalez-les d'abord, ou dupliquez la série sur la nouvelle saison."),
			'Series::season.harvest' => s("Des récoltes prévues de la série auraient lieu plus d'un an avant ou après la nouvelle saison. Déplacez-les d'abord, ou dupliquez la série sur la nouvelle saison."),
			'Series::taskInterval.check' => s("Décalez une copie de {value} semaines au plus, ou dupliquez-la sur une autre saison.", \series\SeriesSetting::DUPLICATE_INTERVAL['max']),
			'Series::taskInterval.many' => s("Décalez plusieurs séries de {value} semaines au plus, ou dupliquez-les sur une autre saison.", \series\SeriesSetting::DUPLICATE_MANY_INTERVAL['max']),
			'Series::closed' => s("Rouvrez cette série pour modifier son assolement."),
			'Series::closed.increment' => s("Vous ne pouvez pas décaler une série clôturée, retirez-la de la sélection ou rouvrez-la d'abord."),
			'Series::outcome.check' => s("Ce dénouement n'existe pas."),
			'Series::outcome.closed' => s("Seule une série clôturée peut avoir un dénouement."),

			'Cultivation::plant.check', 'Cultivation::plant.owned' => s("Choisissez une espèce."),
			'Cultivation::plant.unused' => s("Cette espèce est déjà dans la série, choisissez-en une autre."),
			'Cultivation::plant.duplicate' => s("Vous avez déjà ajouté cette espèce à la série."),
			'Cultivation::crop.sequence' => s("Choisissez une espèce de l'itinéraire technique de la série."),
			'Cultivation::crop.unavailable' => fn(string $entry) => s("La série n'a pas d'itinéraire technique. Retirez {value}, ou indiquez un itinéraire dans sequence.", encode($entry)),
			'Cultivation::harvestMonthsExpected.type' => s("Indiquez les mois de récolte attendus au format AAAA-MM."),
			'Cultivation::harvestWeeksExpected.type' => s("Indiquez les semaines de récolte attendues au format AAAA-Wss."),
			'Cultivation::harvestMonthsExpected.months' => s("Indiquez des mois qui existent, au format AAAA-MM."),
			'Cultivation::harvestWeeksExpected.weeks' => s("Indiquez des semaines qui existent, au format AAAA-Wss."),
			'Cultivation::harvestMonthsExpected.season', 'Cultivation::harvestWeeksExpected.season', 'Cultivation::harvestPeriod.season' => s("Prévoyez la récolte pendant l'année de la saison de la série, l'année précédente ou l'année suivante."),
			'Cultivation::harvestMonthsExpected.span', 'Cultivation::harvestWeeksExpected.span' => s("Vous ne pouvez pas prévoir la récolte sur plus de deux ans."),
			'Cultivation::harvestMonthsExpected.unavailable' => s("Avec harvestPeriodExpected à week, les mois sont calculés d'après les semaines. Envoyez null, ou harvestPeriodExpected à month."),
			'Cultivation::harvestWeeksExpected.unavailable' => s("Avec harvestPeriodExpected à month, les semaines sont calculées d'après les mois. Envoyez null, ou harvestPeriodExpected à week."),
			'Cultivation::varieties.type' => s("Indiquez chaque variété de la répartition par sa référence, et sa part par un nombre."),
			'Cultivation::series.open' => s("Vous ne pouvez pas ajouter de culture à une série clôturée, rouvrez d'abord la série."),
			'Cultivation::canNotDelete' => s("Il doit rester au moins une production sur la série."),
			'Cultivation::series.listed' => s("Une production du formulaire n'est plus sur la série. Rechargez la page puis recommencez."),
			'Cultivation::cultivations.check' => s("Choisissez au moins une série."),
			'Cultivation::cultivations.listed' => s("Une série cochée n'est plus dans les récoltes de la semaine. Rechargez la page puis recommencez."),
			'Cultivation::cultivations.part' => s("Une variété ou un calibre coché n'est plus sur sa série. Rechargez la page puis recommencez."),
			'Cultivation::variety.duplicate' => s("Vous avez indiqué des variétés en doublon pour une culture."),
			'Cultivation::plantSpacing.check', 'Cultivation::rowSpacing.check' => s("Indiquez un espacement en centimètres, au-dessus de zéro."),
			'Cultivation::rows.check' => s("Indiquez au moins un rang."),
			'Cultivation::rows.unavailable', 'Cultivation::rowSpacing.unavailable', 'Cultivation::plantSpacing.unavailable' => s("Une culture conduite en densité n'a ni rangs ni écartements. Envoyez null, ou distance à spacing."),
			'Cultivation::density.unavailable' => s("Avec distance à spacing, la densité est calculée d'après les rangs et les écartements. Envoyez null, ou distance à density."),
			'Cultivation::yieldExpected.check' => s("Saisissez un rendement par m², à partir de zéro."),
			'Cultivation::varietiesUnit.check' => s("Les informations de la culture n'ont pas été transmises. Rechargez la page puis recommencez."),
			'Cultivation::seedling.check' => s("Choisissez l'implantation de la production."),
			'Cultivation::seedlingSeeds.unavailable' => s("Seuls un semis direct et un plant autoproduit ont un nombre de graines. Envoyez null."),
			'Cultivation::actions.check' => s("Choisissez une semaine qui existe pour chaque étape d'implantation, au format AAAA-Wss."),
			'Cultivation::actions.start' => s("Indiquez la semaine de semis direct ou de plantation de chaque production."),
			'Cultivation::actions.season' => self::getActionsSeason($options),
			'Cultivation::actionsTools.check' => s("Le matériel de la frise n'a pas été transmis. Rechargez la page puis recommencez."),
			'Cultivation::tools.create' => s("Vous ne pouvez pas créer de matériel pour cette structure."),
			'Cultivation::tools.product' => fn(string $name) => s("Un de vos produits porte déjà le nom « {value} », donnez un autre nom à ce matériel.", encode($name)),
			'Series::use.check' => s("Indiquez si la série est cultivée en planches ou en surface libre."),
			'Series::bedWidth.check', 'Series::bedWidth.required' => s("Indiquez la largeur des planches, en centimètres."),
			'Series::bedWidth.unavailable', 'Series::alleyWidth.unavailable' => s("Une série cultivée en surface libre n'a ni planches ni passe-pieds, indiquez seulement sa surface."),
			'Series::alleyWidth.check' => s("Indiquez la largeur des passe-pieds en centimètres, au-dessus de zéro."),
			'Series::alleyWidth.areaTotal' => s("Avec ces passe-pieds, la série dépasserait {value} m², choisissez des passe-pieds plus étroits.", \util\TextUi::number(Series::getAreaMax(), NULL)),
			'Series::startWeek.check' => s("Indiquez la semaine où commence l'itinéraire technique, entre 1 et 52, ou retirez ce champ pour garder ses semaines."),
			'Series::startYear.check' => s("Indiquez 0 si l'itinéraire technique commence l'année de la série, ou -1 s'il commence l'année d'avant."),
			'Series::lengthTarget.check' => s("Indiquez la longueur de planches en mètres, au-dessus de zéro."),
			'Series::areaTarget.check' => s("Indiquez la surface en m², au-dessus de zéro."),
			'Series::areaTarget.bed' => s("Indiquez la longueur de planches d'une série cultivée en planches, en mètres, et non une surface."),
			'Series::lengthTarget.block' => s("Indiquez la surface d'une série cultivée en surface libre, en m², et non une longueur de planches."),
			'Cultivation::harvestPeriod.check' => s("Choisissez une période de récolte qui finit après son début et dure au plus deux ans."),

			'Place::bedsDuplicate' => s("Vous avez sélectionné des emplacements en doublon."),
			'Place::bedsCheck' => s("Choisissez au moins un emplacement pour cette série."),
			'Place::bedsSize' => s("Indiquez sur chaque emplacement une taille au-dessus de zéro, qui ne dépasse pas l'emplacement."),
			'Place::bedsExceeded' => s("Vous avez choisi un linéaire supérieur à la longueur de la planche sur certains emplacements."),
			'Place::areaTotal' => s("Une série occupe au plus {value} m², réduisez la surface choisie.", \util\TextUi::number(Series::getAreaMax(), NULL)),
			'Place::bedsTotal' => s("Une série occupe au plus {value} m de planches, réduisez la longueur choisie.", \util\TextUi::number(Series::model()->getPropertyRange('length')[1], NULL)),
			'Place::bedsSwap' => fn(Series $eSeries, \map\Bed $eBed) => s("La série « {series} » ne tient pas sur la planche {bed}, choisissez une planche plus grande pour l'échange.", ['series' => encode($eSeries['name']), 'bed' => encode($eBed['name'])]),
			'Place::plotsPermutation' => s("Chaque jardin du groupe doit recevoir les séries d'un seul jardin."),

			'Repeat::stop.future' => s("La fin de répétition de l'intervention doit être dans le futur"),
			'Repeat::stop.season' => s("Vous devez indiquer une fin de répétition qui corresponde à l'année de la saison de la série, l'année précédente ou l'année suivante"),

			'Task::actions.check' => s("Choisissez des interventions identiques."),
			'Task::methods.type' => s("Les méthodes de travail sont désignées par leur référence."),
			'Task::methods.unavailable' => s("Au moins une des méthodes de travail envoyées n'est pas proposée pour cette action ou n'existe pas dans votre structure. Retirez-la de la liste."),
			'Task::tools.type' => s("Le matériel est désigné par sa référence."),
			'Task::tools.unavailable' => s("Au moins un des matériels envoyés n'est pas proposé pour cette action ou n'existe pas dans votre structure. Retirez-le de la liste."),
			'Task::tools.tray' => s("Ce plateau ne peut pas être choisi pour ce semis."),
			'Task::toolsRemoved.type' => s("Le matériel à retirer est désigné par sa référence."),
			'Task::toolsQuantity.type' => s("Pour chaque matériel, indiquez un nombre entier positif ou laissez le champ vide."),
			'Task::toolsQuantity.removed' => s("Indiquez au moins 1 pour un matériel à retirer, ou laissez le champ vide pour tout retirer."),
			'Task::products.type' => s("Les produits sont désignés par leur référence ou par leur numéro d'AMM."),
			'Task::products.unavailable' => s("Au moins un des produits envoyés n'est pas proposé pour cette action ou n'existe pas dans votre structure. Retirez-le de la liste. Un traitement n'a qu'un produit."),
			'Task::fertilizer.type' => s("Les apports en azote, phosphore, potassium et magnésie sont des nombres."),
			'Task::fertilizer.unavailable' => s("Seule une fertilisation a des apports, en nombres positifs, avec un point pour les décimales, sous les clés n, p, k et mgo. Pour une autre action, envoyez null."),
			'Task::treatment.type' => s("Le traitement est décrit par sa dose, son unité, le volume de bouillie et la surface traitée."),
			'Task::treatment.unavailable' => s("Dans un traitement, n'envoyez que les clés dose, unit et water, avec part dans une série ou area hors série. Pour une autre action, envoyez null."),
			'Task::status.check' => s("Choisissez si l'intervention est faite ou à faire."),
			'Task::category.check' => s("Choisissez la catégorie de l'intervention."),
			'Task::action.check', 'Task::action.owned', 'Task::action.usable' => s("Choisissez une intervention"),
			'Task::action.harvest' => s("Une intervention enregistrée ne peut pas devenir une récolte. Créez plutôt une intervention de récolte."),
			'Task::harvest.notHarvest' => s("Vous ne pouvez saisir une quantité récoltée que sur une intervention de récolte."),
			'Task::cultivation.check', 'Task::cultivation.series' => s("Vous n'avez pas saisi de production pour cette intervention"),
			'Task::cultivation.category' => s("Vous ne pouvez choisir une série que pour une intervention de culture."),
			'Task::plant.category' => s("Vous ne pouvez choisir une espèce que pour une intervention de culture."),
			'Task::cultivation.unknown' => s("Cette série n'existe plus, choisissez-en une autre"),
			'Task::cultivation.tooMany' => s("Choisissez au plus {value} séries ou espèces à la fois", SeriesSetting::TASK_CREATE_LIMIT),
			'Task::cultivation.harvest' => s("Cette intervention n'est pas une récolte de cette série"),
			'Task::done.check' => s("Indiquez une date de réalisation valable."),
			'Task::status.done' => s("Cette intervention est déjà faite"),
			'Task::status.todo' => s("Cette intervention est déjà à faire"),
			'Task::todo.closed' => fn(bool $canOpen = FALSE) => $canOpen ?
				s("La série de cette intervention est clôturée. Rouvrez-la pour remettre l'intervention à faire.") :
				s("Vous ne pouvez pas remettre cette intervention à faire tant que sa série est clôturée."),
			'Task::todo.closedSelection' => fn(bool $canOpen = FALSE) => $canOpen ?
				s("Retirez de la sélection les interventions d'une série clôturée, ou rouvrez d'abord leur série.") :
				s("Retirez de la sélection les interventions d'une série clôturée."),
			'Task::plannedUsers.absent' => s("Cette personne n'est pas dans l'équipe la semaine où l'une de ces interventions est planifiée"),
			'Task::done.day' => s("Choisissez le jour où l'intervention a été faite"),
			'Task::done.future' => s("Une intervention ne peut pas être faite un jour à venir"),
			'Task::done.treatmentDay' => s("Choisissez le jour du traitement"),
			'Task::done.treatmentDaySelection' => s("Cochez un traitement à la fois, pour choisir le jour où il a été fait."),
			// `FailWatch::getMessage()` appelle le message lié au `FailWatch` : `self::` n'y désignerait pas cette classe.
			'Task::done.treatmentIncomplete' => fn(array $missing = [], bool $series = FALSE) => AlertUi::getTreatmentIncomplete($missing, $series),
			'Task::done.treatmentArea' => s("Placez la série pour indiquer la surface traitée"),
			'Task::done.treatmentIncompleteSelection' => s("Cochez un traitement à la fois pour indiquer son produit de traitement, sa dose et sa surface traitée"),
			'Task::done.interval' => s("Vous ne pouvez pas saisir d'intervention plus de cinq ans dans le passé ou le futur"),
			'Task::planned.season' => self::getSeason($options),
			'Task::done.season' => self::getSeason($options).self::getSeasonDone($options),
			'Task::planned.started' => s("Cette intervention est commencée, vous ne pouvez plus changer son jour."),
			'Task::planned.interval' => s("Vous ne pouvez pas planifier d'intervention plus de cinq ans dans le passé ou le futur"),
			'Task::planned.check', 'Task::plannedDate.check' => s("Indiquez une date de planification valable."),
			'Task::timeExpected.check' => s("Indiquez un temps prévu positif"),
			'Task::harvest.check', 'Task::harvest.action' => s("La récolte ne peut pas être négative"),
			'Task::treatment.doseRequired' => s("Indiquez la dose"),
			'Task::treatment.dose' => s("La dose doit être un nombre positif"),
			'Task::treatment.unit' => s("Choisissez une unité"),
			'Task::treatment.water' => s("Le volume de bouillie doit être un nombre entier de litres par hectare"),
			'Task::treatment.part' => s("Indiquez une surface traitée entre 1 et 100 %."),
			'Task::treatment.area' => s("Indiquez une surface traitée en m²."),
			'Task::treatment.newProduct' => s("Indiquez la dose de ce produit, elle deviendra sa dose par défaut"),
			'Task::treatmentStart.check' => s("Indiquez une heure de début valide"),
			'Task::treatmentStop.check' => s("Indiquez une heure de fin valide"),
			'Task::treatmentStart.order' => s("L'heure de début doit venir avant l'heure de fin"),
			'Task::treatmentStop.order' => s("L'heure de fin doit venir après l'heure de début"),
			'Task::treatmentReentry.check' => s("Le délai de rentrée doit être un nombre entier d'heures"),
			'Task::treatmentBbch.check' => s("Le stade BBCH est un nombre entre 0 et 99"),
			'Task::treatmentStart.unavailable' => s("Seul un traitement a une heure de début. Envoyez null."),
			'Task::treatmentStop.unavailable' => s("Seul un traitement a une heure de fin. Envoyez null."),
			'Task::treatmentReentry.unavailable' => s("Seul un traitement a un délai de rentrée. Envoyez null."),
			'Task::treatmentBbch.unavailable' => s("Seul un traitement a un stade BBCH. Envoyez null."),
			'Task::products.action' => s("Ce produit n'est pas dans le catalogue E-Phy"),
			'Task::products.required' => s("Choisissez un produit"),
			'Task::products.unknown' => fn(Task $eTask, string $query) => s("« {value} » n'est pas dans vos produits, choisissez-le dans la liste pour le créer", encode($query)),
			'Task::harvestMore.negative' => s("La récolte totale ne peut pas être négative sur une intervention"),
			'Task::harvestMore.cast', 'Task::harvestDay.cast' => s("La quantité récoltée est un nombre, par exemple 12 ou 12,5"),
			'Task::harvestMore.day' => s("Vous ne pouvez pas retirer plus que la récolte de ce jour"),
			'Task::harvestMore.time' => s("Vous ne pouvez pas saisir de temps de travail sur un retrait, saisissez-le à part."),
			'Task::harvestMore.ventilated' => s("La récolte de ce jour est en partie répartie par variété ou par calibre, retirez-la part par part."),
			'Task::harvestMore.empty' => s("Indiquez une quantité récoltée ou un temps de travail"),
			'Task::harvestMore.missing' => s("Indiquez la quantité récoltée"),
			'Task::harvestMore.min' => s("Indiquez une quantité récoltée plus élevée"),
			'Task::harvestDay.negative' => s("Indiquez une quantité récoltée positive ou nulle"),
			'Task::harvestDay.concurrent' => s("La récolte de ce jour vient d'être modifiée par ailleurs. Rechargez la page avant de la saisir de nouveau."),
			'Task::harvestDay.ventilated' => s("La récolte de ce jour est en partie répartie par variété ou par calibre, remplacez-la part par part."),
			'Task::stock.check' => s("Ce produit n'a pas de suivi de stock, choisissez-en un autre."),
			'Task::harvestConsistency.plant' => s("Vous devez choisir une espèce pour saisir une récolte"),
			'Task::harvestConsistency.check' => s("Vous ne pouvez saisir une récolte partagée que sur des interventions de même espèce, variété, unité et calibre"),
			'Task::harvestConsistency.unspecified' => s("Vous ne pouvez pas récolter la série entière en même temps qu'une de ses variétés."),
			'Task::harvestDates.check' => s("Saisissez une date de récolte valable."),
			'Task::harvestDates.negative' => s("La récolte ne peut pas être négative sur une date donnée"),
			'Task::harvestDates.future' => s("Une récolte ne peut pas être datée d'un jour à venir"),
			'Task::harvestDates.season' => s("La récolte doit avoir lieu pendant l'année de la saison de la série, l'année précédente ou l'année suivante"),
			'Task::harvestDates.perennial' => fn(int $season) => s("Cette série de {season} est trop ancienne pour cette récolte. Elle n'a pas encore été continuée dans le plan de culture de {next}.", ['season' => $season, 'next' => $season + 1]),
			'Task::harvestDates.continued' => fn(int $season) => s("Cette série de {value} est trop ancienne pour cette récolte. Saisissez la récolte dans une saison plus récente.", $season),
			'Task::harvestDates.interval' => s("Une récolte hors série ne peut pas dater de plus de cinq ans"),
			'Task::harvestUnit.crate' => s("Vous ne pouvez saisir une récolte en caisses que pour une récolte en kilos, où elle est convertie."),
			'Task::harvestUnit.check' => s("Choisissez une unité de récolte."),
			'Task::harvestUnit.locked' => s("Cette intervention a déjà une unité de récolte, qui ne peut plus changer"),
			'Task::harvestUnit.couple' => s("Saisissez cette récolte dans l'unité de l'intervention, ou passez par le planning des récoltes pour une autre unité."),
			'Task::harvestUnit.quantity' => s("Saisissez une quantité pour récolter dans cette unité"),
			'Task::plant.action' => s("Vous devez choisir une espèce pour saisir une récolte"),
			'Task::plant.owned' => s("Cette espèce n'est pas une espèce de votre ferme"),
			'Task::harvestSize.action' => s("Ce calibre n'est pas proposé pour cette espèce"),
			'Task::harvestSize.unavailable' => s("Seule une récolte a un calibre. Envoyez null."),
			'Task::variety.check' => s("Cette variété n'est pas cultivée dans cette série"),
			'Task::repeatMaster.planned' => s("Une intervention non planifiée ne peut pas être répétée"),
			'Task::repeatMaster.consistency' => s("La date de fin de répétition de l'intervention doit être postérieure à la date de démarrage"),
			'Task::tasks.check' => s("Choisissez au moins une intervention."),
			'Task::tasks.tooMany' => s("Choisissez au plus {value} interventions à la fois", SeriesSetting::TASK_BATCH_LIMIT),
			'Task::tasks.unknown' => s("Une de ces interventions n'existe pas"),
			'Task::tasks.postpone' => s("Retirez de la sélection les interventions faites, sans semaine prévue ou d'une série clôturée."),
			'Task::tasks.todo' => s("Une de ces interventions est déjà faite"),
			'Task::planned.increment' => s("Indiquez un décalage en semaines, un nombre entier différent de zéro"),
			'Task::plannedUsers.member' => s("Cette personne n'est pas dans l'équipe"),
			'Task::plannedUsers.action' => s("Choisissez d'affecter ou de retirer cette personne"),
			'Task::tasks.unit' => s("Choisissez des interventions de même unité de récolte pour une récolte groupée."),
			'Task::tasks.area' => s("Assolez d'abord chaque série pour répartir par surface ou par nombre de plants."),
			'Task::tasks.density' => s("Indiquez la densité de chaque production pour répartir par nombre de plants."),
			'Task::tasks.notSeries' => s("Choisissez une autre répartition, certaines interventions ne sont liées à aucune série."),
			'Task::distribution.harvestZero' => s("Saisissez d'abord la récolte de ce jour pour choisir cette répartition."),
			'Task::distribution.areaZero' => s("Ces interventions n'ont pas de surface dans leur série, choisissez une autre répartition."),
			'Task::distribution.plantZero' => s("La densité de ces cultures est à zéro, choisissez une autre répartition."),
			'Task::position.check' => s("Les interventions de la semaine ont changé. Rechargez la page puis recommencez."),

			'Timesheet::user.check' => s("Vous ne pouvez pas gérer le temps de travail de cet utilisateur."),
			'Timesheet::time.negative' => s("Le temps de travail d'un utilisateur ne peut pas être négatif sur une journée"),
			'Timesheet::time.missing' => s("Indiquez le temps de travail de ce jour"),
			'Timesheet::time.zero' => s("Indiquez un temps de travail supérieur à zéro"),
			'Timesheet::time.tooLong' => s("Une journée ne peut pas dépasser 24 heures de travail"),
			'Timesheet::time.check' => s("Indiquez un temps de travail valable."),
			'Timesheet::time.untracked' => s("Le suivi du temps de travail n'est pas activé sur votre structure"),
			'Timesheet::time.harvestless' => s("Saisissez d'abord la récolte du jour"),
			'Timesheet::date.check' => s("Indiquez un jour de travail valable."),
			'Timesheet::date.future' => s("Vous ne pouvez pas saisir de travail dans le futur"),
			'Timesheet::date.week' => s("Choisissez un jour de la semaine affichée"),
			'Timesheet::duplicate' => s("Cet utilisateur a déjà été affecté à cette intervention"),
			default => NULL

		};


	}

	/**
	 * Le refus d'une semaine que la saison d'une série n'admet pas (`Task::acceptSeason()`). Le formulaire, qui montre la
	 * série, dit la règle. Un geste sur des interventions nomme les séries refusées (`cTask`), et ajoute que rien n'a changé
	 * quand il en portait plusieurs (`many`). L'API désigne une intervention par sa référence (`eTask`), sans le nom de la
	 * série, qu'un jeton limité aux interventions ne lit pas.
	 */
	private static function getSeason(array $options): string {

		if(isset($options['eTask'])) {

			$eTask = $options['eTask'];

			return s("L'intervention {id} doit avoir lieu en {before}, {season} ou {after}.", ['id' => $eTask['id']] + self::getSeasonYears($eTask['season']));

		}

		if(isset($options['cTask']) === FALSE) {
			return s("L'intervention doit avoir lieu pendant l'année de la saison de la série, l'année précédente ou l'année suivante");
		}

		$names = [];

		foreach($options['cTask'] as $eTask) {
			$names[$eTask['series']['id']] = s("« {value} »", encode($eTask['series']['name']));
		}

		$names = array_values($names);

		if(count($names) === 1) {
			$message = s("Les interventions de la série {name} doivent avoir lieu en {before}, {season} ou {after}.", ['name' => $names[0]] + self::getSeasonYears($options['cTask']->first()['season']));
		} else {

			$others = count($names) - self::SEASON_SERIES_LIMIT;

			$list = ($others > 0) ?
				p("{list} et {value} autre", "{list} et {value} autres", $others, ['list' => implode(', ', array_slice($names, 0, self::SEASON_SERIES_LIMIT))]) :
				s("{list} et {last}", ['list' => implode(', ', array_slice($names, 0, -1)), 'last' => last($names)]);

			$message = s("Les interventions des séries {value} doivent avoir lieu pendant l'année de la saison de leur série, l'année précédente ou l'année suivante.", $list);

		}

		return $message.($options['many'] ? ' '.s("Aucune intervention n'a changé.") : '');

	}

	/**
	 * « Fait » ne demande pas de semaine. La coche de la page d'une série vaut la semaine prévue : le refus y renvoie quand elle
	 * ferait à cette semaine chaque intervention refusée (`cTask`).
	 */
	private static function getSeasonDone(array $options): string {

		if(
			isset($options['cTask']) === FALSE or
			$options['cTask']->contains(fn(Task $eTask) => $eTask->acceptDonePlanned() === FALSE)
		) {
			return '';
		}

		return ' '.s("Cochez-les une par une dans la page de leur série, elles seront faites à leur semaine prévue.");

	}

	/**
	 * Le refus d'une semaine de semis direct ou de plantation, dans la fiche d'une série, qui entrainerait une
	 * intervention (`eTask`) hors de la saison, à la semaine `week`.
	 */
	private static function getActionsSeason(array $options): string {

		return s("Avec cette semaine, l'intervention « {action} » aurait lieu en semaine {week} de {year}. Elle doit avoir lieu en {before}, {season} ou {after}, choisissez une autre semaine.", [
			'action' => encode($options['eTask']['action']['name']),
			'week' => week_number($options['week']),
			'year' => week_year($options['week']),
		] + self::getSeasonYears($options['eTask']['season']));

	}

	private static function getSeasonYears(int $season): array {
		return ['before' => $season - 1, 'season' => $season, 'after' => $season + 1];
	}

	/**
	 * Le refus d'un traitement fait sans ce que le registre phytosanitaire exporte (`Task::getDoneMissing()`). Sans
	 * `$missing`, c'est la coche d'un traitement à faire, qui ne dit pas ce qui manque. Une série qui n'est pas placée
	 * n'a pas de surface traitée à saisir, il faut la placer.
	 */
	public static function getTreatmentIncomplete(array $missing, bool $series): string {

		if($missing === []) {
			return s("Indiquez le produit de traitement, la dose et la surface traitée avant de cocher ce traitement");
		}

		$fields = [];

		foreach($missing as $value) {

			$field = match($value) {
				'product' => s("le produit de traitement"),
				'dose' => s("la dose"),
				'area' => $series ? NULL : s("la surface traitée en m²"),
			};

			if($field !== NULL) {
				$fields[] = $field;
			}

		}

		$list = match(count($fields)) {
			0 => NULL,
			1 => $fields[0],
			2 => s("{first} et {second}", ['first' => $fields[0], 'second' => $fields[1]]),
		};

		$place = ($series and in_array('area', $missing));

		if($list === NULL) {
			return s("Placez la série pour indiquer la surface traitée");
		} else if($place) {
			return s("Indiquez {value}, puis placez la série pour consigner ce traitement", $list);
		} else {
			return s("Indiquez {value} pour consigner ce traitement", $list);
		}

	}

	public static function getSuccess(string $fqn, array $options = []): ?string {

		return match($fqn) {

			'Task::cultivationUpdated' => s("L'intervention est affectée à sa nouvelle série."),
			'Task::deleted' => s("L'intervention est supprimée."),
			'Task::treatmentUpdated' => s("Le traitement est enregistré."),

			'Place::plotsMoved' => s("Les séries de {list} et {last} ont changé de jardin.", ['list' => implode(', ', array_map(encode(...), array_slice($options, 0, -1))), 'last' => encode($options[array_key_last($options)])]),

			'Series::created' => s("La série est créée."),
			'Series::updatedSoil' => s("L'assolement est enregistré."),
			'Series::movedSoil' => s("La série est déplacée sur sa nouvelle planche."),
			'Series::updatedSeason' => s("La série a changé de saison."),
			'Series::updatedSeasonCollection' => s("Les séries ont changé de saison."),
			'Series::duplicated' => s("La série est dupliquée."),
			'Series::duplicatedCollection' => s("Les séries sont dupliquées."),
			'Series::deleted' => s("La série est supprimée."),
			'Series::deletedCollection' => s("Les séries sont supprimées."),
			'Series::closedCollection' => s("Les séries sont clôturées."),
			'Series::numberedCollection' => s("Les séries sont renommées."),
			'Series::plannedStretched' => s("La série est allongée depuis la même date de début, ses interventions suivantes sont espacées."),

			default => NULL

		};

	}

}
?>
