<?php
namespace structure;

class AlertUi {

	public static function getError(string $fqn, array $options): mixed {

		return match($fqn) {

			'Configuration::hasVat.required' => s("Indiquez si la structure est redevable de la TVA."),
			'Configuration::hasVat.futureUnanswered' => s("Indiquez d'abord si la structure est redevable de la TVA aujourd'hui, puis programmez le changement à venir."),
			'Configuration::hasVat.historyConfirmed', 'Configuration::vatChargeability.historyConfirmed' => s("Cochez la case pour confirmer."),
			'Configuration::vatNumber.check' => fn() => \structure\AlertUi::getErrorVatNumber($options[0]),
			'Configuration::vatNumber.key' => \structure\AlertUi::getErrorVatNumberKey(),
			'Configuration::vatNumber.country' => s("Vous ne pouvez pas saisir de numéro de TVA intracommunautaire si votre structure n'est ni en France, ni en Belgique."),
			'Configuration::vatDebitsOption.checkConsistency' => s("L'option du paiement de TVA d'après les débits n'est disponible que pour une exigibilité de la TVA sur les débits."),

			'ConfigurationHistory::salesIgnoredAt.check' => s("Votre choix n'est pas enregistré, parce que les ventes à corriger ont changé depuis l'affichage de la page. Rechargez la page pour voir les ventes encore signalées."),

			'Feature::production.producer' => s("Seul un producteur peut activer la production."),
			'Feature::time.production' => s("Activez d'abord la production pour activer le temps de travail."),
			'Feature::sequence.production' => s("Activez d'abord la production pour activer les itinéraires techniques."),
			'Feature::hasHr.production' => s("Activez d'abord la production pour activer la RH."),
			'Feature::hasHr.offer' => s("La RH est accessible à partir de l'offre Gestion."),
			'Feature::hasContracts.open' => s("Les abonnements ne sont pas ouverts à votre structure."),
			'Feature::hasContracts.offer' => s("Les abonnements sont accessibles à partir de l'offre Gestion."),
			'Feature::hasContracts.accrual' => fn(string $saleLock) => \pass\OfferUi::getSaleLock($saleLock),
			'Feature::hasContracts.active' => s("Vous pourrez désactiver les abonnements une fois chaque abonnement en cours terminé."),
			'Feature::betaDashboard.producer' => s("Seul un producteur peut activer une fonctionnalité en bêta."),
			'Feature::betaDashboard.offer' => s("Les fonctionnalités en bêta sont ouvertes aux structures ayant souscrit un abonnement à l'offre Gestion ou Pilotage."),
			'Configuration::timePeriodDay.check' => s("Choisissez un jour entre le 1er et le 28 du mois."),
			'Feature::hasCommunityLearning.enrolled' => fn(\Collection $cDate) => s("Des personnes sont inscrites ou attendent une réponse à leur demande pour {value}. Annulez ces dates ou attendez qu'elles soient passées pour désactiver les formations.", \structure\AlertUi::getLearningDates($cDate)),

			'Production::fqn.check' => s("Ce type d'atelier n'existe pas."),
			'Production::fqn.duplicate' => s("Vous avez déjà un atelier de ce type."),
			'Production::area.unavailable', 'Production::areaGreenhouse.unavailable' => s("Avec ce type d'atelier, envoyez null."),
			'Production::createCollectionError' => s("Corrigez les erreurs sur vos ateliers."),
			'Production::general.createCollectionEmpty' => s("Cochez au moins une production."),
			'Production::createEmpty' => s("Indiquez au moins une production."),

			'Structure::disabled' => s("Vous avez désactivé cette fonctionnalité sur votre structure."),
			'Structure::demo.delete' => s("Vous ne pouvez pas supprimer la démo."),
			'Structure::legalEmail.empty' => s("Indiquez une adresse e-mail."),
			'Structure::legalEmail.check' => s("Cette adresse e-mail n'est pas valide."),
			'Structure::phone.check', 'Structure::phone.format' => s("Le numéro de téléphone est invalide."),
			'Structure::legalCountry.check', 'Structure::legalCountry.legal' => s("Choisissez un pays dans la liste. Vous ne pourrez plus le modifier une fois vérifié."),
			'Affiliation::structureCommunity.check' => fn(Structure $eStructure) => s("{This} ne permet pas de partager une ferme.", ['This' => mb_ucfirst(StructureUi::getText($eStructure, 'this'))]),
			'Affiliation::structureCommunity.notMember' => fn(Structure $eStructure) => s("Vous n'êtes pas membre {of}.", ['of' => StructureUi::getText($eStructure, 'of')]),
			'Affiliation::structureProducer.notMember' => s("Vous n'êtes plus membre de cette ferme, vous ne pouvez pas la partager."),
			'Affiliation::structureProducer.duplicate' => fn(Structure $eStructure) => s("Vous partagez déjà cette ferme avec {this}.", ['this' => StructureUi::getText($eStructure, 'this')]),
			'Affiliation::structureProducer.check' => s("Choisissez une ferme à partager."),
			'Affiliation::structureCommunity.remove' => s("Ce rattachement ne peut pas être retiré."),
			'Affiliation::structureProducer.remove' => fn(Structure $eStructure) => s("Cette ferme ne peut pas être retirée {of}.", ['of' => StructureUi::getText($eStructure, 'of')]),
			'Structure::charter.accepted' => s("Acceptez les règles pour partager une ferme."),
			'Affiliation::structureProducer.notAdmin' => fn(Structure $eStructure) => s("Seul un administrateur de cette ferme peut la partager avec {the}.", ['the' => StructureUi::getText($eStructure, 'the')]),
			'Community::quotationResponseMinimum.check' => s("Le nombre minimal de prix doit être compris entre {min} et {max}.", ['min' => Community::model()->getPropertyRange('quotationResponseMinimum')[0], 'max' => Community::model()->getPropertyRange('quotationResponseMinimum')[1]]),
			'Community::quotationMinimum.check' => s("Le nombre de fermes requis doit être compris entre {min} et {max}.", ['min' => Community::model()->getPropertyRange('quotationMinimum')[0], 'max' => Community::model()->getPropertyRange('quotationMinimum')[1]]),

			'Community::quotationTrimLow.check' => s("La part écartée en bas doit être comprise entre {min} et {max} %.", ['min' => Community::model()->getPropertyRange('quotationTrimLow')[0], 'max' => Community::model()->getPropertyRange('quotationTrimLow')[1]]),
			'Community::quotationTrimHigh.check' => s("La part écartée en haut doit être comprise entre {min} et {max} %.", ['min' => Community::model()->getPropertyRange('quotationTrimHigh')[0], 'max' => Community::model()->getPropertyRange('quotationTrimHigh')[1]]),
			// Un message par facteur, et chacun nomme le sien : les deux fails visent le même
			// groupe de champs, et une phrase commune s'y imprimerait deux fois de suite sans
			// que le lecteur sache laquelle des deux valeurs reprendre.
			'Community::quotationRatioHigh.check' => s("Le facteur au-dessus de la moyenne doit être compris entre {min} et {max}.", ['min' => \util\TextUi::number(Community::model()->getPropertyRange('quotationRatioHigh')[0]), 'max' => \util\TextUi::number(Community::model()->getPropertyRange('quotationRatioHigh')[1])]),
			'Community::quotationRatioLow.check' => s("Le facteur en dessous de la moyenne doit être compris entre {min} et {max}.", ['min' => \util\TextUi::number(Community::model()->getPropertyRange('quotationRatioLow')[0]), 'max' => \util\TextUi::number(Community::model()->getPropertyRange('quotationRatioLow')[1])]),
			'Community::quotationRegion.check' => s("Cette région n'est pas couverte par les relevés de prix."),
			'Community::quotationRatioHigh.paired',
			'Community::quotationRatioLow.paired' => s("Renseignez les deux facteurs, ou décochez le filtre."),
			'Community::fqn.check', 'Community::fqn.format' => s("L'adresse ne peut contenir que des chiffres, des lettres ou des tirets."),
			'Community::fqn.reserved' => s("Cette adresse est réservée, choisissez-en une autre."),
			'Community::fqn.duplicate' => s("Cette adresse est déjà prise, choisissez-en une autre."),
			'Community::departments.check', 'Community::departments.unknown' => s("Ce département est introuvable."),

			// Les deux seuls refus possibles sur un périmètre sont un public inconnu et une valeur
			// hors du masque : l'écran ne propose que les deux publics du groupe, donc seul un POST
			// forgé passe par ici. Le message reste utile, faute de quoi le refus n'apparaît pas.
			'Community::shareProduction.check', 'Community::shareProductionExport.check',
			'Affiliation::shareProduction.check', 'Affiliation::shareProductionExport.check' => s("Ce public n'est pas proposé."),
			'Affiliation::structureProducer.left' => fn(Structure $eStructureCommunity) => s("Cette ferme n'est plus dans {the}. Rechargez la page.", ['the' => StructureUi::getText($eStructureCommunity, 'the')]),
			'Affiliation::shareProduction.granted' => s("Cette ferme partage déjà ses données de production."),
			'Affiliation::productionInvitedAt.count' => fn(int $count) => p("{value} ferme serait maintenant prévenue par e-mail. Rechargez la page pour confirmer votre demande.", "{value} fermes seraient maintenant prévenues par e-mail. Rechargez la page pour confirmer votre demande.", $count),
			'Affiliation::productionInvitedAt.tooEarly' => p("Cette ferme a reçu une invitation il y a moins de {value} jour, attendez avant de l'inviter de nouveau.", "Cette ferme a reçu une invitation il y a moins de {value} jours, attendez avant de l'inviter de nouveau.", Affiliation::PRODUCTION_INVITATION_DAYS),
			'Affiliation::contributesQuotation.check' => s("Répondez par oui ou par non."),
			'Community::learningOnlineConfirm.check' => s("Ce choix d'inscription n'existe pas."),
			'Community::learningConditions.check' => s("Vos conditions de participation sont trop longues, raccourcissez-les à {value} caractères au plus.", Community::model()->getPropertyRange('learningConditions')[1]),
			'Community::learningSurveyIntro.check' => s("Votre texte d'introduction est trop long, raccourcissez-le à {value} caractères au plus.", Community::model()->getPropertyRange('learningSurveyIntro')[1]),
			'Community::learningVat.check' => s("Choisissez un taux de TVA proposé par la liste."),
			'Community::rules.check' => s("Vos règles sont trop longues, raccourcissez-les à {value} caractères au plus.", Community::model()->getPropertyRange('rules')[1]),
			'Member::leaveLastAdmin' => fn(Structure $eStructure) => StructureUi::getText($eStructure, 'leaveLastAdmin'),
			'Member::leaveNotCommunity' => s("Ce geste ne vaut que pour un réseau ou un groupe."),
			'Structure::communityType.check', 'Structure::communityType.type' => s("Ce type de groupe ne peut pas être créé ici."),
			'Structure::producerType.check', 'Structure::producerType.type' => s("Cette catégorie ne peut pas être choisie."),
			'Structure::producerType.chosen' => s("Indiquez la catégorie de votre structure."),
			'Structure::name.check' => s("Indiquez un nom."),
			'Structure::profileVisibility.check' => s("Choisissez qui lit la fiche de la ferme."),
			'Structure::name.format' => s("Ce nom contient un caractère illisible, saisissez-le à nouveau."),
			'Structure::organic.check', 'Structure::organic.required' => s("Indiquez votre statut vis-à-vis de l'agriculture biologique."),
			'Structure::siret.empty' => s("Un numéro de SIRET à 14 chiffres est obligatoire pour utiliser le module de vente."),
			'Structure::siret.check' => self::getErrorSiret(),
			'Structure::legalCategory.check', 'Structure::legalCategory.known' => s("Choisissez la forme juridique de votre structure dans la liste."),
			'Structure::legalName.empty' => s("Indiquez la raison sociale de votre structure."),
			'Structure::legalCity.empty' => s("Indiquez la commune de votre structure."),
			'Structure::legalStreet1.empty' => s("Indiquez l'adresse de votre structure."),
			'Structure::legalPostcode.empty' => s("Indiquez le code postal de votre structure."),
			'Structure::startedAt.check' => s("Indiquez une année de création de {min} à {max}.", ['min' => Structure::model()->getPropertyRange('startedAt')[0], 'max' => Structure::model()->getPropertyRange('startedAt')[1]]),
			'Structure::notLegal' => '<p>'.s("Complétez les informations légales de votre structure pour continuer.").'</p><a href="/structure/structure:updateLegal?id='.$options['structure']['id'].'" class="btn '.($options['btn'] ?? 'btn-transparent').'">'.s("Compléter mes informations").'</a>',
			'Configuration::vatChargeability.check', 'Configuration::vatChargeability.required' => s("Indiquez l'exigibilité de votre TVA."),
			'Structure::notInstalled' => match($options['producerType']) {
				Structure::TEST => s("Une ferme de test ne peut pas envoyer de documents à valeur légale."),
				Structure::LEARNER => s("Une ferme d'étudiant ne peut pas envoyer de documents à valeur légale."),
				Structure::INSTALLATION => s("Un projet d'installation ne peut pas envoyer de documents à valeur légale."),
				Structure::PROJECT => s("Une ferme projet d'un réseau ne peut pas envoyer de documents à valeur légale."),
				Structure::SCHOOL => s("Une ferme école ne peut pas envoyer de documents à valeur légale."),
				Structure::TRAINING => s("Une structure de formation ne peut pas envoyer de documents à valeur légale."),
			},
			'Structure::notVerified' => '<p>'.s("Vous devez vérifier le pays de votre structure pour continuer.").'</p>',

			'System::totalArea.check' => s("La SAU ne peut pas dépasser {value} ha.", \structure\System::model()->getPropertyRange('totalArea')[1]),
			'System::place.check' => s("Choisissez une commune dans la liste proposée"),
			'System::placeLngLat.check' => s("Indiquez la longitude puis la latitude du lieu de production, par exemple [4.84, 45.76]"),
			'System::placeLngLat.unavailable' => s("Avec place à null, envoyez null."),
			'System::productionsList.duplicate' => s("Vous ne pouvez pas renseigner deux fois la même production"),
			'System::sellingLong.repartition' => s("La répartition de vos ventes doit totaliser 100 %"),

			'Terms::terms.check' => s("Acceptez les conditions générales de vente pour continuer."),
			'Terms::terms.external' => s("Seul l'administrateur peut accepter les conditions générales de vente, depuis son propre compte."),

			'Member::viewCommunity.check' => s("Choisissez une vue."),
			'Member::viewSeriesHidden.displays' => s("Cette vue du plan de culture n'existe pas."),
			'Member::viewCommunityClimate.check' => s("Ce climat n'existe pas."),
			'Member::user.check' => s("Vous n'avez pas sélectionné d'utilisateur."),
			'Member::email.check' => s("Cette adresse e-mail est invalide."),
			'Member::deleteGhost' => s("Vous ne pouvez pas retirer le rôle d'une personne sans compte."),
			'Member::deleteGhostTeammate' => s("Vous ne pouvez pas supprimer une personne sans compte qui fait partie de l'équipe."),
			'Member::ghostGone' => s("La personne sans compte que cette invitation désignait ne fait plus partie de l'équipe. Demandez une nouvelle invitation à la structure qui vous l'a envoyée."),
			'Member::ghostConflict' => s("Votre compte a déjà du temps de travail ou des présences dans cette équipe, et ne peut pas reprendre celui d'une personne sans compte. Demandez à la structure de corriger l'équipe à la main."),
			// Le même refus sert les équipes de ferme et les groupes : la phrase ne nomme donc
			// aucun des deux.
			'Member::deleteItself' => s("Vous ne pouvez pas vous retirer vous-même."),
			'Member::gone' => fn(Structure $eStructure) => s("Cette personne ne fait plus partie {of}.", ['of' => StructureUi::getText($eStructure, 'of')]),
			'Member::role.check', 'Member::role.known' => s("Ce rôle ne peut pas être attribué à ce membre."),
			'Member::notifications.check', 'Member::notifications.type' => s("Ce réglage de notifications n'a pas pu être enregistré."),
			'Member::favorite.check' => s("Cette structure n'a pas pu être retenue comme votre structure préférée."),
			'Member::viewPlanningOrder.check', 'Member::viewPlanningOrder.actions' => s("L'ordre des interventions n'a pas pu être enregistré."),
			'Member::viewDashboardActions.check', 'Member::viewDashboardActions.actions', 'Member::viewSeriesActions.check', 'Member::viewSeriesActions.actions' => s("Le choix des interventions n'a pas pu être enregistré."),
			'Member::viewSeriesActions.max' => s("Vous pouvez montrer {value} interventions au plus sur la frise.", \structure\Member::SERIES_ACTIONS_MAX),
			'Member::viewPlanningOrder.inactive' => s("Cette intervention a été désactivée, la liste a été rétablie."),
			'Member::viewPlanningDensity.check' => s("Cette densité n'existe pas."),
			'Member::viewPlanningSalesDays.check', 'Member::viewPlanningSalesDays.days' => s("Ce nombre de jours ne peut pas être choisi."),
			'Member::viewPlanningSearch.check', 'Member::viewPlanningSearch.tokens' => s("Cette recherche n'a pas pu être retenue."),
			'Member::viewSeriesColumns.check', 'Member::viewSeriesColumns.columns', 'Member::viewSeriesTables.check', 'Member::viewSeriesTables.tables' => s("Ces colonnes ne peuvent pas être affichées."),
			'Member::viewToolboxFavorites.check', 'Member::viewToolboxFavorites.tools' => s("Cet outil n'existe pas."),
			'Member::viewToolboxFavorites.closed' => s("Cet outil ne vous est pas ouvert."),
			'Member::viewToolboxFavorites.tooMany' => s("Vous avez déjà {value} outils dans le menu, retirez-en un avant d'en ajouter un autre.", \toolbox\ToolboxSetting::FAVORITES_MAX),

			'Section::name.duplicate' => s("Ce nom est déjà pris, choisissez-en un autre."),
			'Section::name.check' => fn(Section $eSection) => s("Donnez un nom à {sectionThis}.", ['sectionThis' => StructureUi::getText($eSection['structure'], 'sectionThis')]),
			'Section::name.first' => s("Nommez votre première promotion."),
			'Section::disabled', 'Feature::disabled' => s("Cette fonctionnalité est désactivée."),
			'Section::deleteCollect' => s("Une collecte de prix est destinée à ce sous-groupe. Clôturez-le plutôt que de le supprimer."),

			'Role::deleteUsed' => s("Retirez d'abord ce rôle à ses membres pour le supprimer."),
			'Role::name.duplicate' => s("Il y a déjà un rôle qui porte ce nom"),

			'Invite::email.check' => fn(Invite $eInvite, mixed $email) => is_string($email) ? s("L'adresse {value} n'est pas valide.", encode($email)) : s("Cette adresse e-mail n'est pas valide."),
			'Invite::emails.empty' => s("Indiquez au moins une adresse e-mail."),
			'Invite::emails.limit' => s("Vous pouvez inviter {value} personnes à la fois, envoyez les adresses suivantes dans un second temps.", StructureSetting::INVITE_START_LIMIT),
			// Les deux nomment l'adresse : la mise en route d'un groupe en juge plusieurs d'un envoi, sous un seul champ.
			'Invite::email.duplicate' => fn(Invite $eInvite, string $email) => s("Une invitation a déjà été lancée pour l'adresse {value}.", encode($email)),
			'Invite::resendThrottled' => s("Cette invitation a déjà été renvoyée plusieurs fois. Réessayez dans une heure."),
			'Invite::email.duplicateMember' => fn(Invite $eInvite, string $email) => $eInvite['structure']->isNetwork()
				? s("Il y a déjà un membre avec l'adresse {value} dans votre réseau.", encode($email))
				: s("Il y a déjà un membre avec l'adresse {value} dans votre équipe.", encode($email)),
			'Invite::email.duplicateCustomer' => s("Cette adresse e-mail est déjà utilisée pour un autre de vos clients."),
			'Invite::email.required' => s("Indiquez l'adresse e-mail de la personne à inviter."),
			'Invite::email.duplicateTeammate' => s("Le compte de cette adresse e-mail a déjà du temps de travail ou des présences dans votre équipe, il ne peut pas reprendre ceux de cette personne."),
			'Invite::member.check' => s("Cette personne sans compte ne fait pas partie de votre équipe."),
			'Invite::member.duplicate' => s("Une invitation est déjà en attente pour cette personne."),
			'Invite::email.admin', 'Invite::memberRole.admin' => fn(Invite $e) => $e['structure']->isCommunity()
				? StructureUi::getText($e['structure'], 'inviteAdminEmailRequired')
				: s("Indiquez l'adresse e-mail du nouvel administrateur."),
			'Invite::memberSection.check' => fn(Invite $e) => s("{SectionThis} n'appartient pas à {this}.", ['SectionThis' => mb_ucfirst(StructureUi::getText($e['structure'], 'sectionThis')), 'this' => StructureUi::getText($e['structure'], 'this')]),
			'Invite::memberSection.staff', 'Member::role.staff' => fn(Invite|Member $e) => StructureUi::getText($e['structure'], 'sectionStaff'),
			'Invite::memberSection.required' => fn(Invite $e) => s("Choisissez {sectionThe} de cette personne, sans quoi elle ne verra rien.", ['sectionThe' => StructureUi::getText($e['structure'], 'sectionThe')]),
			'Invite::limit.unavailable' => s("Avec une adresse e-mail, une invitation sert une seule fois. Envoyez null."),
			'Invite::limit.used' => fn(Invite $e) => ($e['used'] === 0)
				? s("Indiquez au moins une utilisation.")
				: p("Une personne est déjà arrivée par ce lien, indiquez un nombre plus grand.", "{value} personnes sont déjà arrivées par ce lien, indiquez un nombre plus grand.", $e['used']),
			'Invite::expiresAt.past' => s("Une invitation ne peut pas expirer dans le passé"),
			'Invite::duplicateKey' => s("Le code d'invitation n'a pas pu être créé, réessayez."),
			'Invite::invalidKey' => s("Le code d'invitation que vous avez saisi n'est pas reconnu ou a expiré."),
			'Invite::structureProducer.check' => s("Choisissez la structure avec laquelle vous rejoignez la boutique."),
			'Invite::invalidLimit' => fn(Structure $eStructure) => $eStructure->isNetwork()
				? s("Cette invitation a déjà servi. Si vous venez de l'accepter, il n'y a plus rien à faire. Sinon, demandez-en une nouvelle au réseau qui vous l'a envoyée.")
				: s("Cette invitation a déjà servi. Si vous venez de l'accepter, il n'y a plus rien à faire. Sinon, demandez-en une nouvelle à la structure qui vous l'a envoyée."),
			'Invite::invalidExpired' => fn(Structure $eStructure) => $eStructure->isNetwork()
				? s("Cette invitation a expiré. Demandez-en une nouvelle au réseau qui vous l'a envoyée.")
				: s("Cette invitation a expiré. Demandez-en une nouvelle à la structure qui vous l'a envoyée."),
			'Invite::amapClosed' => s("L'AMAP est fermée et n'accepte plus cette invitation."),
			'Invite::structureClosed' => fn(Structure $eStructure) => $eStructure->isNetwork()
				? s("Ce réseau est fermé, vous ne pouvez plus le rejoindre.")
				: s("Cette structure est fermée, vous ne pouvez plus la rejoindre."),
			'Invite::closed' => fn(Structure $eStructure) => match($eStructure['type']) {
				Structure::AMAP => s("L'AMAP est fermée et n'invite plus personne."),
				Structure::COMMUNITY => $eStructure->isNetwork()
					? s("Ce réseau est fermé et n'invite plus personne.")
					: s("Cette structure est fermée et n'invite plus personne."),
				Structure::PRODUCER, Structure::SHOP => s("Cette structure est fermée et n'invite plus personne.")
			},
			'Invite::invalidEmail' => s("Le code d'invitation que vous avez saisi n'est pas associé à cette adresse e-mail."),
			'Invite::alreadyJoined' => fn($eStructure) => s("Vous êtes déjà membre {of} {value}.", ['of' => StructureUi::getText($eStructure, 'of'), 'value' => encode($eStructure['name'])]),
			'Invite::invalidUnknown' => s("Ce code d'invitation n'est plus valable. Demandez-en un nouveau à la structure qui vous l'a envoyé."),
			'Invite::customerLinked' => fn($eStructure) => s("Vous retrouvez déjà vos commandes chez {value} dans votre compte.", encode($eStructure['name'])),

			'ProducerSurvey::network.check', 'ProducerSurvey::network.required' => s("Répondez par oui ou par non."),
			'ProducerSurvey::accounting.check', 'ProducerSurvey::accounting.required' => s("Indiquez comment vous tenez votre comptabilité."),

			'Survey::structure.duplicate' => s("Vous avez déjà répondu pour cette structure"),
			'Survey::structure.subscribed' => s("L'enquête est réservée aux abonnés. Abonnez-vous, puis renvoyez votre réponse."),
			'Survey::production.check', 'Survey::commercialisation.check', 'Survey::accounting.check' => s("Indiquez à quelle fréquence vous utilisez cet univers."),
			'Survey::missing.check' => s("Écrivez ce qui manque au logiciel, un besoin par ligne."),
			'Survey::missing.empty' => s("Indiquez au moins une chose qui manque au logiciel."),
			'Survey::missing.max' => s("Gardez au plus {value} lignes, les plus importantes.", Survey::MISSING_MAX),
			'Survey::missing.length' => s("Une ligne dépasse {value} caractères, raccourcissez-la.", Survey::MISSING_LENGTH),
			'Survey::productionMissing.check', 'Survey::commercialisationMissing.check', 'Survey::accountingMissing.check', 'Survey::useful.check', 'Survey::otherSoftware.check', 'Survey::comment.check' => s("Votre réponse est trop longue, raccourcissez-la à {value} caractères au plus.", Survey::model()->getPropertyRange(strstr(substr($fqn, strlen('Survey::')), '.', TRUE))[1]),

			default => NULL

		};

	}

	public static function getErrorSiret(): string {
		return s("Le numéro de SIRET doit contenir exactement 14 chiffres.");
	}

	/**
	 * checkVatNumber() refuse la forme et donne le pays, dont elle dépend. Le schéma refuse avant lui une valeur qui n'est pas un
	 * texte, et donne l'élément, comme pour toute propriété (Data::build()).
	 */
	public static function getErrorVatNumber(\Element|string $country): string {

		if($country instanceof \Element) {
			return s("Indiquez le numéro de TVA intracommunautaire sous forme de texte.");
		}

		return match($country) {
			'FR' => s("Le numéro de TVA intracommunautaire d'une entité française commence par FR, suivi de sa clé de 2 caractères et des 9 chiffres du SIREN, par exemple FR32123456789."),
			'BE' => s("Le numéro de TVA intracommunautaire d'une entité belge commence par BE, suivi de 10 chiffres."),
		};

	}

	public static function getErrorVatNumberKey(): string {
		return s("Le numéro de TVA intracommunautaire n'est pas valide, corrigez-le.");
	}

	/**
	 * « Nom » le 12 octobre, « Nom » le 14 octobre et « Nom » le 3 novembre : les dates qui
	 * empêchent d'éteindre les formations d'un groupe. Publique, et appelée par son nom complet : le
	 * message est une closure que `FailWatch` exécute liée à lui-même, où `self` le désignerait.
	 */
	public static function getLearningDates(\Collection $cDate): string {

		$dates = [];

		foreach($cDate as $eDate) {
			$dates[] = s("« {course} » le {day}", [
				'course' => encode($eDate['course']['name']),
				'day' => \util\DateUi::textual($eDate['startAt'], \util\DateUi::DAY_MONTH)
			]);
		}

		$last = array_pop($dates);

		return ($dates === []) ? $last : s("{list} et {last}", ['list' => implode(', ', $dates), 'last' => $last]);

	}

	public static function getSuccess(string $fqn): ?string {

		return match($fqn) {

			'ApiKey::agentRevoked' => s("Votre IA n'a plus accès à la structure."),
			'Affiliation::created' => s("La ferme est maintenant partagée."),
			'Affiliation::rightsUpdated' => s("Les autorisations de cette ferme ont été enregistrées."),
			'Affiliation::deleted' => s("La ferme a été retirée."),
			'Affiliation::deletedByStructure' => s("Le rattachement de votre structure a été retiré."),

			'Community::updated' => s("Les réglages sont enregistrés."),

			'Member::left' => s("Votre départ est enregistré."),

			'Configuration::updated' => s("La configuration est enregistrée."),
			'Configuration::updatedEmail' => s("Les réglages des e-mails sont enregistrés."),

			'ConfigurationHistory::deleted' => s("Le changement est supprimé."),
			'ConfigurationHistory::salesIgnored' => s("Cette vente ne vous sera plus signalée."),
			'ConfigurationHistory::salesIgnoredAll' => s("Ces ventes ne vous seront plus signalées."),

			'Feature::disabledProduction' => s("Le module de production est désactivé, et vous pourrez le réactiver à tout moment."),
			'Feature::enabledProduction' => s("Le module de production est activé."),
			'Feature::disabledTime' => s("Le temps de travail est désactivé, et vous pourrez le réactiver à tout moment."),
			'Feature::enabledTime' => s("Le temps de travail est activé."),
			'Feature::disabledSequence' => s("Les itinéraires techniques sont désactivés, et vous pourrez les réactiver à tout moment."),
			'Feature::enabledSequence' => s("Les itinéraires techniques sont activés."),
			'Feature::disabledWallet' => s("Les cagnottes sont désactivées, et vous pourrez les réactiver à tout moment."),
			'Feature::enabledWallet' => s("Les cagnottes sont activées."),
			'Feature::disabledHr' => s("Le suivi RH est désactivé, et vous pourrez le réactiver à tout moment."),
			'Feature::enabledHr' => s("Le suivi RH est activé."),
			'Feature::disabledContracts' => s("Les abonnements sont désactivés."),
			'Feature::enabledContracts' => s("Les abonnements sont activés."),
			'Feature::disabledBeta' => s("La fonctionnalité est désactivée."),
			'Feature::enabledBeta' => s("La fonctionnalité est activée."),
			'Feature::marketMobileRevoked' => s("Le téléphone est déconnecté."),

			'Structure::updated' => s("Les modifications sont enregistrées."),
			'Structure::updatedInfo' => s("Les informations de votre structure sont enregistrées."),
			'Structure::updatedConsentData' => s("Votre choix est enregistré."),
			'Structure::updatedLegal' => s("Votre structure est désormais enregistrée comme ayant une existence juridique, vous pouvez terminer le paramétrage."),
			'Structure::closed' => s("La structure est supprimée."),
			'Structure::finishedAmap' => s("L'AMAP est fermée, et ne figure plus dans votre espace."),
			'Structure::closedAmap' => s("L'AMAP est fermée. Le producteur livre les souscriptions déjà signées jusqu'au terme de leur contrat."),
			'Structure::requalified' => s("La catégorie est enregistrée."),

			'Member::userUpdated' => s("La personne sans compte est enregistrée."),
			'Member::userDeleted' => s("La personne sans compte est supprimée."),
			'Member::updated' => s("Les modifications sont enregistrées."),
			'Member::deleted' => s("Cette personne ne fait plus partie de votre équipe."),
			'Member::deletedAmap' => s("Cette personne ne fait plus partie du bureau."),
			'Member::deletedRole' => s("Cette personne n'a plus de rôle."),

			'Section::created' => s("L'ajout est enregistré."),
			'Section::updated' => s("Les modifications sont enregistrées."),
			'Section::deleted' => s("La suppression est enregistrée."),

			'Role::created' => s("Le rôle est créé, vous pouvez l'attribuer à vos membres."),
			'Role::deleted' => s("Le rôle est supprimé."),
			'Role::updated' => s("Le rôle est enregistré."),

			'Invite::created' => s("L'invitation est créée."),
			'Invite::createdLink' => s("L'invitation est créée. Transmettez son lien vous-même."),
			'Invite::createdCollection' => s("Les invitations sont envoyées."),
			'Invite::resent' => s("L'invitation est renvoyée."),
			'Invite::updatedRole' => s("Le rôle de l'invitation est modifié."),
			'Invite::updatedLimits' => s("La durée et le nombre d'utilisations sont modifiés."),
			'Invite::joinedNetwork' => s("Vous avez rejoint le réseau."),
			'Invite::alreadyMember' => s("Vous êtes déjà membre du réseau."),
			'Invite::refused' => s("L'invitation est refusée."),
			'Invite::notification' => s("Vos préférences de notification ont été mises à jour"),

			'ProducerSurvey::updated' => s("Merci pour vos réponses."),
			'ProducerSurvey::answered' => s("Vous avez déjà répondu au questionnaire, merci."),

			'System::updated' => s("Votre système de production est enregistré."),
			'System::updatedPlace' => s("Le lieu de production est enregistré."),

			default => null

		};


	}

}
?>
