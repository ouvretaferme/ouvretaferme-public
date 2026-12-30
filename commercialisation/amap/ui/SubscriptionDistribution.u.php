<?php
namespace amap;

/**
 * Les panneaux de l'absence (G3) : la poser sur une date retenue, l'annuler sur une date
 * d'absence. Les deux fiches de la souscription, celle de l'adhérent et celle du producteur, les
 * ouvrent depuis le jour de la date (`SubscriptionUi::getRecordDay()`) ou sa ligne
 * (`SubscriptionUi::getMemberGesture()`), et la pose aussi depuis le bouton au-dessus du calendrier,
 * qui demande d'abord la date manquée.
 */
class SubscriptionDistributionUi {

	/**
	 * `$side` est la fiche qui ouvre le panneau, `NULL` pour celle de l'adhérent : un panneau qu'un
	 * geste a fermé y ramène (`subscriptionDistribution.p.php`).
	 */
	public static function urlAbsent(SubscriptionDistribution $eSubscriptionDistribution, ?string $side = NULL): string {
		return '/amap/subscriptionDistribution:absent?id='.$eSubscriptionDistribution['id'].self::getOrigin($side);
	}

	public static function urlAbsentNew(Subscription $eSubscription, ?string $side = NULL): string {
		return '/amap/subscriptionDistribution:absentNew?id='.$eSubscription['id'].self::getOrigin($side);
	}

	public static function urlKeep(SubscriptionDistribution $eSubscriptionDistribution, ?string $side = NULL): string {
		return '/amap/subscriptionDistribution:keep?id='.$eSubscriptionDistribution['id'].self::getOrigin($side);
	}

	protected static function getOrigin(?string $side): string {
		return ($side === NULL) ? '' : '&origin='.$side;
	}

	/**
	 * Ce qui a sorti la date de la souscription, pour le badge de sa ligne chez l'adhérent, sur sa
	 * fiche et dans son document, et pour la fiche du producteur : la vente que le producteur a annulée ou supprimée quand rien d'autre
	 * n'a sorti la date, sinon l'annulation (`DistributionUi::getWithdrawnBy()`).
	 */
	public static function getWithdrawnBy(SubscriptionDistribution $eSubscriptionDistribution, bool $forProducer = FALSE): string {

		if($eSubscriptionDistribution['unserved'] and $eSubscriptionDistribution->isCanceled() === FALSE) {
			return s("Non servie");
		}

		return DistributionUi::getWithdrawnBy($eSubscriptionDistribution['distribution'], $forProducer);

	}

	/**
	 * Poser l'absence depuis le jeton d'une date. Le panneau ne propose pas un envoi que le geste
	 * refuserait : une date qui accueille un panier reporté, les absences déjà toutes posées, une vente
	 * qui ne change plus, ou un report sans date pour l'accueillir, remplacent le formulaire par leur raison.
	 *
	 * `$absencesLeft` vaut `NULL` quand le contrat ne pose pas de minimum, donc rien à compter.
	 */
	public function absent(SubscriptionDistribution $eSubscriptionDistribution, ?int $absencesAllowed, ?int $absencesLeft, ?float $amountDeducted, bool $forOther, string $dutyMode, ?string $side = NULL): \Panel {

		$eContract = $eSubscriptionDistribution['subscription']['contract'];

		if($eSubscriptionDistribution['cSaleBlocking']->notEmpty()) {
			$h = '<div class="util-block-info">'.($eContract['producer']['producer']->canManage()
				? self::getSalesToRegularize($eSubscriptionDistribution['cSaleBlocking'])
				: self::getDateBlocking($eSubscriptionDistribution['cSaleBlocking'])
			).'</div>';
		} else if($eSubscriptionDistribution->acceptRelease() === FALSE) {
			$h = '<div class="util-block-info">'.self::getHosted($eSubscriptionDistribution['cSubscriptionDistributionHosted']).'</div>';
		} else if($absencesLeft === 0) {
			$h = '<div class="util-block-info">'.self::getExhausted($eContract, $absencesAllowed).'</div>';
		} else if(
			$eContract['absence'] === Contract::POSTPONE and
			$eSubscriptionDistribution['cDistributionHost']->empty()
		) {
			$h = '<div class="util-block-info">'.self::getNoHost().'</div>';
		} else {

			// Suit le match de getAbsentFields(). En retenue, le panneau n'a que des phrases : sur deux
			// colonnes, le bouton tomberait au tiers de la largeur, sous des lignes qui la prennent toute.
			// En report, il s'aligne sous le champ de la date d'accueil.
			$form = new \util\FormUi([
				'columns' => match($eContract['absence']) {
					Contract::POSTPONE => 2,
					Contract::DEDUCT => 1
				}
			]);

			$h = $form->openAjax('/amap/subscriptionDistribution:doAbsent');
				$h .= $form->hidden('id', $eSubscriptionDistribution);
				$h .= $this->getAbsentFields($form, $eSubscriptionDistribution, $amountDeducted, $absencesLeft, $forOther, $dutyMode, $side);
			$h .= $form->close();

		}

		return new \Panel(
			id: 'panel-subscription-distribution-absent',
			title: s("Poser une absence"),
			subTitle: self::getSubTitle($eSubscriptionDistribution, $side),
			body: $h
		);

	}

	/** Ce que lit la personne référente à qui le producteur ne laisse pas les absences avant le délai (`Producer::absenceBy`). */
	private static function getAbsentByOthers(Contract $eContract): string {

		$byCustomer = $eContract['producer']['absenceBy']->value(Producer::CUSTOMER);

		if($eContract['absenceDelay'] === 0) {
			return $byCustomer
				? s("Le producteur et l'adhérent posent les absences de ce contrat.")
				: s("Le producteur pose lui-même les absences de ce contrat.");
		}

		return $byCustomer
			? p(
				"Le producteur et l'adhérent posent les absences jusqu'à la veille de la distribution. Vous pourrez en poser une le jour même.",
				"Le producteur et l'adhérent posent les absences jusqu'à {value} jours avant la distribution. Vous pourrez ensuite en poser une.",
				$eContract['absenceDelay']
			)
			: p(
				"Le producteur pose lui-même les absences jusqu'à la veille de la distribution. Vous pourrez en poser une le jour même.",
				"Le producteur pose lui-même les absences jusqu'à {value} jours avant la distribution. Vous pourrez ensuite en poser une.",
				$eContract['absenceDelay']
			);

	}

	/**
	 * Poser l'absence depuis le bouton de la fiche : la même pose, la date manquée en premier, que
	 * rien ne choisit d'office. Quand aucune date ne l'accepte, le panneau en donne la raison
	 * (`SubscriptionDistributionLib::getNewAbsentRefusal()`) au lieu d'un formulaire voué au refus.
	 */
	public function absentNew(SubscriptionDistribution $eSubscriptionDistribution, ?string $refusal, ?int $absencesAllowed, ?int $absencesLeft, bool $forOther, string $dutyMode, ?string $side = NULL): \Panel {

		$eSubscription = $eSubscriptionDistribution['subscription'];

		if($refusal !== NULL) {

			$reason = match($refusal) {
				'exhausted' => self::getExhausted($eSubscription['contract'], $absencesAllowed),
				'none' => s("Cette souscription n'a aucune distribution à venir."),
				'delay' => p(
					"Les distributions à venir sont toutes à moins de {value} jour, le délai de prévenance de ce contrat. Passé ce délai, seul le producteur peut encore poser l'absence.",
					"Les distributions à venir sont toutes à moins de {value} jours, le délai de prévenance de ce contrat. Passé ce délai, seul le producteur peut encore poser l'absence.",
					$eSubscription['contract']['absenceDelay']
				),
				'referent' => self::getAbsentByOthers($eSubscription['contract']),
				'hosted' => s("Un panier reporté est déjà prévu à chaque distribution à venir qui accepte encore une absence. Pour en poser une à l'une de ces dates, annulez d'abord l'absence dont le panier y est reporté."),
				'sales' => self::getSalesBlocking($eSubscriptionDistribution['cSaleBlocking'], $eSubscription['contract']['producer']['producer']->canManage()),
				'host' => self::getNoHost()
			};

			$h = '<div class="util-block-info">'.$reason.'</div>';

		} else {

			$form = new \util\FormUi();

			$h = $form->openAjax('/amap/subscriptionDistribution:doAbsentNew');
				$h .= $form->hidden('id', $eSubscription);
				$h .= $form->dynamicGroup($eSubscriptionDistribution, 'distribution');
				$h .= $this->getAbsentFields($form, $eSubscriptionDistribution, NULL, $absencesLeft, $forOther, $dutyMode, $side);
			$h .= $form->close();

		}

		$subTitle = encode($eSubscription->getCustomerNamed($side)->getName());

		return new \Panel(
			id: 'panel-subscription-distribution-absent',
			title: s("Poser une absence"),
			subTitle: $subTitle,
			body: $h
		);

	}

	/**
	 * Ce que les deux panneaux de pose ont en commun après la date manquée. `$amountDeducted`, ce que
	 * la saison perd (`SubscriptionDistributionLib::getAmountDeducted()`), vaut `NULL` en report, qui
	 * ne retire rien, et quand la date n'est pas encore choisie.
	 *
	 * Les permanences tenues ces jours-là se disent juste au-dessus du bouton, au moment de l'envoyer.
	 */
	protected function getAbsentFields(\util\FormUi $form, SubscriptionDistribution $eSubscriptionDistribution, ?float $amountDeducted, ?int $absencesLeft, bool $forOther, string $dutyMode, ?string $side): string {

		$h = self::getShared($eSubscriptionDistribution, $side);

		$h .= match($eSubscriptionDistribution['subscription']['contract']['absence']) {
			Contract::POSTPONE => $form->dynamicGroup($eSubscriptionDistribution, 'postponedTo'),
			Contract::DEDUCT => '<p>'.(($amountDeducted === NULL)
				? s("Le panier n'est pas reporté, et le montant du contrat baisse d'autant.")
				: s("Le panier n'est pas reporté, et le montant du contrat baisse de {value}.", \util\TextUi::money($amountDeducted))
			).'</p>'
		};

		if($absencesLeft !== NULL) {
			$h .= '<p>'.self::getLeftAfter($absencesLeft - 1, $forOther).'</p>';
		}

		$h .= $this->getDuties($eSubscriptionDistribution, $dutyMode);

		$h .= self::getNotified($eSubscriptionDistribution, $side);

		$h .= $form->group(content: $form->submit(s("Poser l'absence")));

		return $h;

	}

	/** Ceux que le geste prévient d'une absence sur un panier partagé, avec le bouton qui les prévient. */
	private static function getNotified(SubscriptionDistribution $eSubscriptionDistribution, ?string $side): string {

		if($eSubscriptionDistribution['cCustomerNotified']->empty()) {
			return '';
		}

		$recipients = array_values($eSubscriptionDistribution['cCustomerNotified']->makeArray(fn(\selling\Customer $eCustomer) => encode($eSubscriptionDistribution['subscription']->getCustomerNamed($side, $eCustomer)->getName())));

		return '<p class="util-helper">'.DistributionUi::getNotified($recipients).'</p>';

	}

	/**
	 * L'autre personne que l'absence prive d'un panier partagé : celle qui pouvait le retirer aussi ce jour-là, ou
	 * celle dont c'est le tour, que le sous-titre ne nomme pas. Le panneau du bouton n'a pas encore de date : seul
	 * « l'un ou l'autre » y vaut pour toutes, et celles d'une alternance disent à qui elles reviennent
	 * (`getPickup()`).
	 */
	private static function getShared(SubscriptionDistribution $eSubscriptionDistribution, ?string $side): string {

		$eSubscription = $eSubscriptionDistribution['subscription'];
		$eCustomer = $eSubscription['customer'];
		$eCustomerSecond = $eSubscription['customerSecond'];

		if($eCustomerSecond->empty()) {
			return '';
		}

		if($eSubscription['secondPickup'] === Subscription::EITHER) {

			if(
				$eCustomer->canPublic() === FALSE and
				$eCustomerSecond->canPublic() === FALSE
			) {
				return '<p>'.s("{holder} partage ce panier avec {second}, qui ne pourra pas non plus le retirer ce jour-là.", ['holder' => encode($eSubscription->getCustomerNamed($side)->getName()), 'second' => encode($eCustomerSecond->getName())]).'</p>';
			}

			$eCustomerPartner = $eCustomer->canPublic() ? $eCustomerSecond : $eCustomer;

			return '<p>'.s("Vous partagez ce panier avec {value}, qui ne pourra pas non plus le retirer ce jour-là.", encode($eCustomerPartner->getName())).'</p>';

		}

		if($eSubscriptionDistribution['distribution']->empty()) {
			return '';
		}

		$eCustomerPickup = $eSubscription->getPickupCustomers($eSubscriptionDistribution['distribution']['shopDate']['deliveryDate'])->first();

		if(
			$eCustomerPickup->is($eCustomer) or
			$eCustomerPickup->canPublic()
		) {
			return '';
		}

		return '<p>'.s("Ce jour-là, c'est à {value} de retirer le panier.", encode($eSubscription->getCustomerNamed($side, $eCustomerPickup)->getName())).'</p>';

	}

	/**
	 * Celui des deux adhérents qui retire le panier d'une date, quand chacun retire une distribution sur deux. Rien
	 * pour « l'un ou l'autre », que le partage dit une fois (`SubscriptionUi::getShare()`). Le nom n'est pas échappé,
	 * une option de liste l'étant par le formulaire.
	 */
	public static function getPickup(Subscription $eSubscription, Distribution $eDistribution): ?string {

		if(
			$eSubscription['customerSecond']->empty() or
			$eSubscription['secondPickup'] !== Subscription::ALTERNATE
		) {
			return NULL;
		}

		$eCustomer = $eSubscription->getPickupCustomers($eDistribution['shopDate']['deliveryDate'])->first();

		return $eCustomer->canPublic() ? s("pour vous") : s("pour {value}", $eCustomer->getName());

	}

	/** Une date d'une liste, suivie de celui qui la retire quand deux adhérents alternent. */
	public static function getOption(Subscription $eSubscription, Distribution $eDistribution): string {

		$pickup = self::getPickup($eSubscription, $eDistribution);

		return DistributionUi::getDistributionTitle($eDistribution).(($pickup === NULL) ? '' : ' · '.$pickup);

	}

	/**
	 * Les permanences tenues aux dates de l'absence (`VolunteerLib::getByCustomersAndDistributions()`) :
	 * l'absence n'annule pas l'inscription, et le bloc dit quoi faire de la permanence. Une personne par
	 * paire de paragraphes, le connecté d'abord, à qui il parle à la deuxième personne.
	 *
	 * Le panneau d'un jeton a déjà sa date sous le titre et dit « ce jour-là » ; celui du bouton, dont la
	 * distribution n'est pas encore choisie, nomme les dates tenues.
	 */
	protected function getDuties(SubscriptionDistribution $eSubscriptionDistribution, string $dutyMode): string {

		if($eSubscriptionDistribution['ccVolunteer']->empty()) {
			return '';
		}

		$day = $eSubscriptionDistribution['distribution']->notEmpty();

		$h = '<div class="util-block-info mt-2">';

			foreach($eSubscriptionDistribution['ccVolunteer'] as $cVolunteer) {

				$eVolunteerFirst = $cVolunteer->first();

				$dates = [];
				$duties = [];

				foreach($cVolunteer as $eVolunteer) {
					$dates[$eVolunteer['duty']['distribution']['id']] = s("le {value}", lcfirst(DistributionUi::getDistributionTitle($eVolunteer['duty']['distribution'])));
					$duties[] = encode($eVolunteer['duty']['name']);
				}

				$several = (count($dates) > 1);

				$h .= '<p><b>'.self::getDutiesWho($eVolunteerFirst, $day ? s("ce jour-là") : \structure\ConfigurationUi::getEnumeration(array_values($dates))).'</b>';

				if($several === FALSE) {
					$h .= ', '.p("au poste {list}", "aux postes {list}", count($duties), ['list' => \structure\ConfigurationUi::getEnumeration($duties)]);
				}

				$h .= '.</p>';

				$h .= '<p>'.self::getDutiesKept($eVolunteerFirst, $cVolunteer->count(), $day, $several, $dutyMode).'</p>';

			}

		$h .= '</div>';

		return $h;

	}

	/** Qui tient la permanence : le connecté, ou une autre fiche que son droit lui laisse lire. */
	protected static function getDutiesWho(Volunteer $eVolunteer, string $when): string {

		if($eVolunteer['mine']) {
			return s("Vous êtes de permanence {when}", ['when' => $when]);
		}

		return s("{name} est de permanence {when}", ['name' => encode(VolunteerUi::getCustomerName($eVolunteer['customer'])), 'when' => $when]);

	}

	/**
	 * Ce que l'absence laisse, et ce que la personne peut en faire. Une seule inscription garde la règle de
	 * l'onglet Permanences : le lien quand « Me désinscrire » s'y rend (`assertDelete()`), la règle du
	 * collectif sinon (`VolunteerUi::getWithoutDelete()`). Plusieurs renvoient à l'onglet Permanences, où
	 * chacune porte la sienne. Sur autrui, le panneau dit seulement que l'inscription tient.
	 */
	protected static function getDutiesKept(Volunteer $eVolunteerFirst, int $volunteers, bool $day, bool $several, string $dutyMode): string {

		if($day) {
			$kept = match($eVolunteerFirst['mine']) {
				TRUE => p("L'absence n'annule pas votre inscription à la permanence.", "L'absence n'annule pas vos inscriptions aux permanences.", $volunteers),
				FALSE => p("L'absence n'annule pas son inscription à la permanence.", "L'absence n'annule pas ses inscriptions aux permanences.", $volunteers)
			};
		} else if($several) {
			$kept = match($eVolunteerFirst['mine']) {
				TRUE => s("Une absence ces jours-là n'annule pas vos inscriptions aux permanences."),
				FALSE => s("Une absence ces jours-là n'annule pas ses inscriptions aux permanences.")
			};
		} else {
			$kept = match($eVolunteerFirst['mine']) {
				TRUE => p("Une absence ce jour-là n'annule pas votre inscription à la permanence.", "Une absence ce jour-là n'annule pas vos inscriptions aux permanences.", $volunteers),
				FALSE => p("Une absence ce jour-là n'annule pas son inscription à la permanence.", "Une absence ce jour-là n'annule pas ses inscriptions aux permanences.", $volunteers)
			};
		}

		if($eVolunteerFirst['mine'] === FALSE) {
			return $kept;
		}

		$link = '<a href="'.VolunteerUi::url($eVolunteerFirst['duty']['distribution']['amap']).'">';

		if($volunteers > 1) {
			return $kept.' '.s("<link>Voir mes permanences</link>", ['link' => $link]);
		}

		if($eVolunteerFirst->assertDelete()) {
			return $kept.' '.s("Vous pouvez vous désinscrire depuis l'onglet <link>Permanences</link>.", ['link' => $link]);
		}

		return $kept.' '.VolunteerUi::getWithoutDelete($dutyMode, $eVolunteerFirst, $eVolunteerFirst['duty']['distribution']['withYear']);

	}

	/**
	 * Annuler l'absence. Le panneau dit ce que la date retrouve, et d'où revient le panier quand il
	 * avait été reporté : c'est la date d'accueil qui perd quelque chose, et elle n'est pas sur le
	 * jeton qu'on vient de toucher.
	 */
	public function keep(SubscriptionDistribution $eSubscriptionDistribution, ?string $side = NULL): \Panel {

		// Une seule colonne : le panneau n'a aucun champ à nommer, et le bouton se range sous la phrase.
		$form = new \util\FormUi(['columns' => 1]);

		$date = lcfirst(DistributionUi::getDistributionTitle($eSubscriptionDistribution['distribution']));

		// Une date d'accueil que le producteur n'a pas encore acceptée ne se nomme pas (G9-21 T2).
		if(
			$eSubscriptionDistribution['postponedTo']->notEmpty() and
			$eSubscriptionDistribution->isPostponedToProposed()
		) {
			$sentence = s("Le panier revient au {value}.", $date);
		} else if($eSubscriptionDistribution['postponedTo']->notEmpty()) {
			$arguments = [
				'host' => lcfirst(DistributionUi::getDistributionTitle($eSubscriptionDistribution['postponedTo'])),
				'date' => $date
			];
			$sentence = $eSubscriptionDistribution['advanced']
				? s("Le panier avancé au {host} revient au {date}.", $arguments)
				: s("Le panier reporté au {host} revient au {date}.", $arguments);
		} else if($eSubscriptionDistribution['subscription']['contract']['absence'] === Contract::DEDUCT) {
			$sentence = s("La distribution du {value} est de nouveau retenue, et revient dans le montant du contrat.", $date);
		} else {
			$sentence = s("La distribution du {value} est de nouveau retenue.", $date);
		}

		if($eSubscriptionDistribution['cSaleBlocking']->notEmpty()) {

			$h = '<div class="util-block-info">'.self::getKeepBlocking($eSubscriptionDistribution['cSaleBlocking'], $eSubscriptionDistribution['subscription']['contract']['producer']['producer']->canManage()).'</div>';

		} else {

			$h = $form->openAjax('/amap/subscriptionDistribution:doKeep');

				$h .= $form->hidden('id', $eSubscriptionDistribution);

				$h .= '<p>'.$sentence.'</p>';

				$h .= self::getNotified($eSubscriptionDistribution, $side);

				$h .= $form->group(content: $form->submit(s("Annuler l'absence")));

			$h .= $form->close();

		}

		return new \Panel(
			id: 'panel-subscription-distribution-keep',
			title: s("Annuler l'absence"),
			subTitle: self::getSubTitle($eSubscriptionDistribution, $side),
			body: $h
		);

	}

	/**
	 * L'adhérent, le contrat et la date, sous le titre des deux panneaux. Le contrat se nomme même quand
	 * l'adhérent n'en a qu'un : le panneau s'ouvre aussi de la grille des dates et du côté du producteur,
	 * où rien autour ne dit lequel. La formule le suit quand le même jour en porte une autre du contrat.
	 */
	protected static function getSubTitle(SubscriptionDistribution $eSubscriptionDistribution, ?string $side): string {

		$eSubscription = $eSubscriptionDistribution['subscription'];

		$contract = encode($eSubscription['contract']['name']);

		if($eSubscriptionDistribution['formulaShared']) {
			$contract .= ' · '.encode($eSubscription['product']['name']);
		}

		return encode($eSubscription->getCustomerNamed($side)->getName()).' · '.$contract.' · '.DistributionUi::getDistributionTitle($eSubscriptionDistribution['distribution']);

	}

	/**
	 * Le refus du compte, au même endroit que son message d'erreur : le panneau le montre avant
	 * l'envoi, le geste le lève si on l'envoie quand même.
	 *
	 * Sur une saison, le nombre dit est le maximum d'absences du contrat : les dates qu'un adhérent a
	 * laissées à la souscription en sont déjà (`SubscriptionLib::getAbsencesAllowed()`), et la phrase
	 * les compte avec celles qu'il a posées depuis. Une commande par date compte ses absences sur les
	 * dates signées, `$absencesAllowed`.
	 */
	public static function getExhausted(Contract $eContract, int $absencesAllowed): string {

		$eContract->expects(['profile', 'absencesMax']);

		$absences = match($eContract['profile']) {
			Contract::SEASON_BASKET => $eContract['absencesMax'],
			Contract::ORDER_BY_DATE => $absencesAllowed
		};

		if($absences === 0) {
			return s("Ce contrat ne permet aucune absence.");
		}

		return p(
			"La seule absence que permet ce contrat est déjà posée.",
			"Les {value} absences que permet ce contrat sont déjà posées.",
			$absences
		);

	}

	/**
	 * Le refus d'une date qui accueille un ou plusieurs paniers reportés, au même endroit que son
	 * message d'erreur, comme `getExhausted()`. Plusieurs absences s'annulent toutes avant d'en poser
	 * une ici : le refus les nomme ensemble. Un panier reporté par le producteur ou par le bureau n'a
	 * pas d'absence à annuler, et le refus n'en propose pas, comme pour une absence que le lecteur ne peut plus
	 * annuler, passé son délai ou au tour de l'autre adhérent.
	 */
	public static function getHosted(\Collection $cSubscriptionDistributionHosted): string {

		$eSubscriptionDistributionPlanned = $cSubscriptionDistributionHosted->find(fn(SubscriptionDistribution $eSubscriptionDistribution) => $eSubscriptionDistribution->assertKeep() === FALSE, limit: 1, default: new SubscriptionDistribution());

		if($eSubscriptionDistributionPlanned->notEmpty()) {
			return s("Le panier du {value} est déjà prévu à cette date, aucune absence ne peut y être posée.", lcfirst(DistributionUi::getDistributionTitle($eSubscriptionDistributionPlanned['distribution'])));
		}

		if($cSubscriptionDistributionHosted->count() > 1) {

			$origins = $cSubscriptionDistributionHosted->makeArray(fn(SubscriptionDistribution $eSubscriptionDistribution) => s("du {value}", lcfirst(DistributionUi::getDistributionTitle($eSubscriptionDistribution['distribution']))));

			return s("Les paniers {value} sont déjà prévus à cette date. Annulez d'abord les absences {value} pour pouvoir en poser une.", SubscriptionPaymentUi::getList($origins));

		}

		$eSubscriptionDistributionHosted = $cSubscriptionDistributionHosted->first();
		$origin = lcfirst(DistributionUi::getDistributionTitle($eSubscriptionDistributionHosted['distribution']));

		return $eSubscriptionDistributionHosted['advanced']
			? s("Le panier du {value} est avancé à cette date. Annulez d'abord l'absence du {value} pour pouvoir en poser une.", $origin)
			: s("Le panier du {value} est reporté à cette date. Annulez d'abord l'absence du {value} pour pouvoir en poser une.", $origin);

	}

	/**
	 * Les ventes qui refusent l'absence : le producteur lit les siennes et ce qu'il a à faire (`$regularize`), l'adhérent
	 * et le bureau lisent leurs paniers.
	 */
	public static function getSalesBlocking(\Collection $cSale, bool $regularize): string {

		return $regularize
			? self::getSalesToRegularize($cSale)
			: AlertUi::getBasketsByDate($cSale, p(
				"Vous ne pouvez plus poser d'absence à cette date.",
				"Vous ne pouvez plus poser d'absence à ces dates.",
				$cSale->count()
			));

	}

	/** La même raison sur l'écran d'une date, pour un ou plusieurs contrats de l'adhérent. */
	public static function getDateBlocking(\Collection $cSale, int $baskets = 1): string {
		return AlertUi::getBasketsOfDate($cSale, $baskets, s("Vous ne pouvez plus poser d'absence."));
	}

	/** Pourquoi une absence ne s'annule plus, par lecteur comme `getSalesBlocking()`. */
	public static function getKeepBlocking(\Collection $cSale, bool $regularize): string {

		return $regularize
			? self::getKeepToRegularize($cSale)
			: AlertUi::getBasketsByDate($cSale, s("L'absence ne peut plus être annulée."));

	}

	public static function getKeepToRegularize(\Collection $cSale): string {

		return AlertUi::getSalesByDate($cSale, p(
			"Régularisez-la d'abord pour annuler l'absence.",
			"Régularisez-les d'abord pour annuler l'absence.",
			$cSale->count()
		));

	}

	public static function getSalesToRegularize(\Collection $cSale): string {

		return AlertUi::getSalesByDate($cSale, p(
			"Régularisez-la d'abord pour poser l'absence.",
			"Régularisez-les d'abord pour poser l'absence.",
			$cSale->count()
		));

	}

	protected static function getNoHost(): string {
		return s("Aucune autre date à venir de cette souscription ne peut accueillir le panier.");
	}

	protected static function getLeftAfter(int $left, bool $forOther): string {

		if($left === 0) {
			return s("C'est la dernière absence que permet ce contrat.");
		}

		return $forOther
			? p("Après celle-ci, il lui restera {value} absence possible.", "Après celle-ci, il lui restera {value} absences possibles.", $left)
			: p("Après celle-ci, il vous restera {value} absence possible.", "Après celle-ci, il vous restera {value} absences possibles.", $left);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = SubscriptionDistribution::model()->describer($property, [
			'distribution' => s("Distribution manquée"),
			'postponedTo' => s("Reporter le panier au")
		]);

		switch($property) {

			case 'distribution' :

				// Les dates sont celles que la page a posées, celles que le panneau d'un jeton
				// accepterait. Aucune n'est choisie d'office, l'adhérent la désigne lui-même, et le
				// schéma refuse l'envoi sans choix.
				$d->field = function(\util\FormUi $form, SubscriptionDistribution $e) {

					$values = [];

					foreach($e['cSubscriptionDistributionAbsentable'] as $distributionId => $eSubscriptionDistributionAbsentable) {
						$values[$distributionId] = SubscriptionDistributionUi::getOption($e['subscription'], $eSubscriptionDistributionAbsentable['distribution']);
					}

					return $form->select('distribution', $values, NULL);

				};

				break;

			case 'postponedTo' :

				// Les dates d'accueil sont celles que la page a posées, celles qu'accepte
				// `SubscriptionDistribution::acceptHost()`. Une liste déroulante et non des boutons
				// radio : une saison hebdomadaire en propose plus de quarante, comme la dernière
				// distribution de la résiliation (`SubscriptionUi::cancel()`).
				// Aucune date n'est choisie d'office : la première proposée peut précéder la date
				// quittée, et l'étape `missing` refuse l'envoi sans choix.
				$d->field = function(\util\FormUi $form, SubscriptionDistribution $e) {

					$values = [];

					foreach($e['cDistributionHost'] as $eDistribution) {
						$values[$eDistribution['id']] = SubscriptionDistributionUi::getOption($e['subscription'], $eDistribution);
					}

					return $form->select('postponedTo', $values, NULL);

				};

				break;

		}

		return $d;

	}

}
?>
