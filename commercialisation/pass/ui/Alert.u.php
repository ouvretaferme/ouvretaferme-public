<?php
namespace pass;

class AlertUi {

	public static function getError(string $fqn, array $options = []): mixed {

		return match($fqn) {

			'Offer::name.check' => s("Indiquez le nom de l'offre."),
			'Offer::type.check' => s("Choisissez des dates fixes ou un nombre de livraisons."),
			'Offer::deliveries.check' => s("Indiquez un nombre de livraisons."),
			'Offer::frequency.check' => s("Choisissez un rythme dans la liste."),
			'Offer::weekday.check', 'Offer::weekday.expected' => s("Choisissez le jour de livraison."),
			'Offer::dates.check' => s("Choisissez les dates de livraison."),
			'Offer::dates.count' => s("Choisissez autant de dates que de livraisons."),
			'Offer::dates.future' => s("Choisissez des dates à partir d'aujourd'hui."),
			'Offer::shops.check', 'Offer::shops.owned' => s("Cochez une boutique pour particuliers qui encaisse en direct, par virement ou par carte bancaire."),
			'Offer::shops.wallet' => s("En ligne, le client ne règle pas son abonnement par sa cagnotte. Décochez les boutiques, ou choisissez le règlement « En une ou plusieurs fois »."),
			'Offer::startsStartAt.check', 'Offer::startsEndAt.check' => s("Indiquez une date, ou laissez le champ vide."),
			'Offer::startsEndAt.order' => s("Choisissez une seconde date à partir de la première."),
			'Offer::startsEndAt.weekday' => s("Aucun {day} ne tombe entre ces deux dates.", ['day' => mb_strtolower(\util\DateUi::getDayName($options[0]['weekday']))]),
			'Offer::startsDelay.check' => s("Indiquez un nombre de jours, ou laissez le champ vide."),
			'Offer::startsDelay.open' => s("Aucune première livraison n'est possible à ces dates."),
			'Offer::price.check' => s("Indiquez un prix."),
			'Offer::paymentMode.check' => s("Choisissez le mode de règlement."),
			'Offer::payments.check', 'Offer::payments.max' => s("Choisissez un nombre d'échéances dans la liste."),
			'Offer::subscribed' => s("Un client vient de souscrire cette offre, vous ne pouvez plus modifier ses livraisons ni son mode de règlement."),
			'Offer::products.check' => s("Choisissez au moins un produit."),
			'Offer::closedDates.nothing' => s("Aucune livraison du {value} n'est à reporter.", PassUi::getDate($options['date'])),
			'Offer::closedDates.next' => s("Aucune date à venir ne suit le {value}, ses livraisons ne peuvent pas être reportées.", PassUi::getDate($options['date'])),
			'Offer::closedDates.closed' => s("Cette date est déjà fermée."),
			'Offer::closedDates.refused' => s("Vous ne pouvez plus changer les dates de cette offre."),
			'Offer::closedDates.reopen' => s("Cette date est déjà rouverte."),
			'Offer::status.check', 'Offer::sales.check' => s("Choisissez un état dans la liste."),
			'Offer::status.reactivate' => s("Cette offre n'a plus de première livraison à venir, vous ne pouvez pas la réactiver."),
			'Offer::update.archived' => s("Cette offre est archivée, vous ne pouvez plus la modifier."),

			'OfferProduct::product.check', 'OfferProduct::product.owned' => s("Ce produit ne peut pas entrer dans une offre."),
			'OfferProduct::number.check' => s("Indiquez une quantité pour chaque produit coché."),

			'Pass::customer.check' => s("Choisissez un client."),
			'Pass::customer.owned' => s("Choisissez un client dans la liste."),
			'Pass::customer.private' => s("Choisissez un client particulier."),
			'Pass::customer.duplicate' => s("Ce client a déjà cet abonnement."),
			'Pass::customer.canceled' => s("L'abonnement résilié de ce client n'est pas terminé. Vers la fin de ses livraisons, réabonnez-le depuis cet abonnement."),
			'Pass::offer.paymentMode' => s("Le règlement de cet abonnement vient de changer, recommencez l'ajout."),
			'Pass::offer.unavailable' => s("Cet abonnement n'est plus en vente."),
			'Pass::offer.changed' => s("Cet abonnement vient de changer. Vérifiez-le avant de recommencer."),
			'Pass::offer.closed' => s("Cette offre n'accepte plus de nouvel abonné."),
			'Pass::from.renew' => s("Cet abonnement est déjà renouvelé, ou ne peut pas l'être pour le moment."),
			'Pass::from.resume' => s("Ce client est déjà réabonné, ou ne peut pas l'être pour le moment."),
			'Pass::payment.create' => s("La page de paiement par carte n'est pas disponible. Réessayez plus tard."),
			'Pass::basketCancel.unverified' => s("Le prestataire de paiement {value} n'a pas encore répondu. Votre souscription n'est pas encore abandonnée, réessayez dans quelques instants.", \payment\LinkUi::p('partner')->values[$options['partner']]),
			'Pass::basket.expired' => s("Vous n'avez pas confirmé votre abonnement dans les 45 minutes. Recommencez votre souscription."),
			'Pass::shopPoint.check' => s("Choisissez un point de livraison."),
			'Pass::customer.shopPrivate' => s("Seuls les particuliers peuvent souscrire cet abonnement, et votre compte client est professionnel."),
			'Pass::customer.linkRefused' => s("Vous ne pouvez pas vous abonner en ligne à cette offre."),
			'Pass::throttled' => s("Trop d'abonnements ont été souscrits depuis votre connexion. Réessayez dans une heure."),
			'Pass::customer.shopDuplicate' => s("Vous avez déjà cet abonnement en cours."),
			// La page de l'offre donne la date, l'envoi et la page de carte ne la lisent pas
			'Pass::customer.shopCanceled' => (($options['date'] ?? NULL) === NULL) ?
				s("Votre abonnement résilié n'est pas terminé. Vous pourrez souscrire de nouveau vers la fin de ses livraisons.") :
				s("Votre abonnement résilié n'est pas terminé. Vous pourrez souscrire de nouveau après la livraison du {value}.", PassUi::getDate($options['date'])),
			'Pass::customer.shopLast' => s("Votre abonnement continue jusqu'à la livraison du {value}. Aucun réabonnement n'est proposé après cette date pour le moment.", PassUi::getDate($options['date'])),
			'Pass::customer.renewed' => s("Ce client n'est pas celui de l'abonnement renouvelé."),
			'Pass::customersCollection' => fn(\selling\Customer $eCustomer) => s("{value} ne peut pas recevoir cet abonnement.", encode($eCustomer->getName())),
			'Pass::customers.check' => s("Choisissez au moins un client."),
			'Pass::startAt.check', 'Pass::startAt.offered' => s("Choisissez la première livraison dans la liste."),
			'Pass::startAt.closed' => s("La première livraison que vous avez choisie n'est plus possible. Choisissez-en une autre."),
			'Pass::price.check' => s("Indiquez un prix."),
			'Pass::price.empty' => s("Indiquez un prix supérieur à 0 €."),
			'Pass::price.fixed' => s("Vous ne pouvez pas changer le prix de cet abonnement."),
			'Pass::method.check' => s("Choisissez un mode de règlement."),
			'Pass::payments.check' => s("Choisissez un nombre d'échéances dans la liste."),
			'Pass::payments.changed' => s("Le nombre d'échéances de cet abonnement vient de changer. Vérifiez-le avant de choisir votre règlement."),
			'Pass::payment.removed' => s("Ce mode de règlement n'est plus proposé. Choisissez-en un autre."),
			'Pass::paidAt.check' => s("Indiquez la date de paiement, aujourd'hui ou avant."),

			'Delivery::date.check', 'Delivery::date.offered' => s("Choisissez une date dans la liste."),
			'Delivery::doneCanceled' => s("Cette livraison est annulée, il n'y a plus rien à livrer."),
			'Delivery::future' => s("Vous pourrez marquer cette livraison livrée à partir de sa date."),
			'Delivery::undo' => s("Cette livraison est déjà à livrer."),
			'Delivery::undo.refused' => s("Cette livraison ne peut plus être remise à livrer."),
			'Delivery::undo.wallet' => s("La cagnotte de ce client est désactivée. Réactivez-la pour remettre cette livraison à livrer."),
			'Delivery::move' => s("Cette livraison ne peut plus être décalée."),
			'Delivery::selection' => s("La liste a changé depuis son ouverture, rechargez la page."),
			'Delivery::sheet.max' => s("Une feuille de distribution ne peut pas dépasser {value} livraisons. Choisissez moins de dates.", \util\TextUi::number(PassSetting::SHEET_MAX)),
			'Delivery::date.delivered' => s("Choisissez une date entre la souscription et aujourd'hui."),
			'Delivery::date.frozen' => s("Cette date tombe dans un exercice clos, choisissez-en une autre."),
			'Delivery::frozenDate' => s("Le {value} tombe dans un exercice clos, ses livraisons ne peuvent plus changer.", PassUi::getDate($options['date'])),
			'Delivery::customerInactive' => s("La fiche {value} est désactivée. Réactivez-la pour changer l'état de sa livraison.", self::getCustomer($options['customer'])),
			'Delivery::customerInactive.date' => s("La fiche {customer} est désactivée. Réactivez-la, ou décochez le {date}.", ['customer' => self::getCustomer($options['customer']), 'date' => PassUi::getDate($options['date'])]),
			'Delivery::customerInactive.selected' => s("La fiche {value} est désactivée. Réactivez-la, ou décochez sa livraison.", self::getCustomer($options['customer'])),
			'Delivery::customerInactive.others' => s("La fiche {customer} est désactivée. Réactivez-la, ou changez l'état des autres livraisons sur la page du {date}.", ['customer' => self::getCustomer($options['customer']), 'date' => PassUi::getDate($options['date'])]),
			'Delivery::frozen' => s("Cette livraison tombe dans un exercice clos, elle ne peut plus changer."),
			'Delivery::pro' => s("Le client de cette livraison est devenu professionnel. Repassez sa fiche en client particulier pour la remettre à livrer."),
			'Delivery::updateDate' => s("La date de cette livraison ne peut plus être corrigée."),

			'Payment::noReminder' => s("Cette échéance n'est plus à relancer. Rechargez la page pour voir où elle en est."),
			'Pass::cancel.depositWaiting' => s("Une facture ou un avoir de cet abonnement est en cours de création. Réessayez dans quelques minutes."),
			'Pass::cancel' => s("Cet abonnement est déjà résilié, ou n'a plus de livraison à venir."),
			'Pass::cancelEnd.check' => s("Choisissez la dernière livraison prise dans la liste."),
			'Pass::cancel.refund' => s("Indiquez comment le client est remboursé."),
			'Pass::refund' => s("Il n'y a plus rien à rembourser sur cet abonnement."),
			'Pass::refund.changed' => fn() => AlertUi::getRefundChangedRefusal($options[0] ?? NULL),
			'Pass::refund.wallet' => s("Vous ne pouvez pas rembourser un abonnement par la cagnotte, choisissez un autre mode."),
			'Pass::card.create' => s("Le prestataire de paiement ne répond pas, réessayez dans quelques minutes."),
			'Pass::card.setup' => s("L'enregistrement de votre carte n'a pas abouti, saisissez-la de nouveau."),
			'Pass::card.refused' => s("L'enregistrement d'une carte n'est plus possible pour cet abonnement. Rechargez la page pour voir son état."),
			'Pass::cardRequested.refused' => s("Ce client a déjà enregistré sa carte, ou vous ne pouvez plus la lui demander."),
			'Pass::cardRequested.today' => s("Vous avez déjà demandé sa carte au client aujourd'hui."),
			'Pass::card.stopping' => s("Le retrait de votre carte précédente n'a pas abouti, réessayez dans quelques minutes."),
			'Pass::refund.paidAt' => s("Le remboursement ne peut pas précéder votre dernière facture, le {value}.", \util\DateUi::numeric($options['date'])),
			'Pass::refund.creditNote' => s("Le remboursement ne peut pas précéder le dernier avoir de cet abonnement, le {value}.", \util\DateUi::numeric($options['date'])),
			'Delivery::cancel' => s("Cette livraison ne peut plus être annulée."),
			'Delivery::notCanceledCollection' => $options['message'] ?? self::getNotCanceled($options['skipped'], $options['failed']),

			default => NULL

		};

	}

	public static function getSuccess(string $fqn, array $options = []): ?string {

		return match($fqn) {

			'Offer::created' => s("L'offre est créée."),
			'Offer::updated' => s("L'offre est modifiée."),
			'Offer::archived' => s("L'offre est archivée."),
			'Offer::reactivated' => s("L'offre est réactivée."),
			'Offer::reactivatedShared' => s("L'offre est réactivée, son lien d'abonnement aussi."),
			'Offer::keyCreated' => s("Lien d'abonnement créé"),
			'Offer::keyDeleted' => s("Lien d'abonnement désactivé"),
			'Pass::created' => s("L'abonné est ajouté."),
			'Pass::createdCollection' => s("Les abonnés sont ajoutés."),
			'Pass::renewed' => s("L'abonnement a été renouvelé."),
			'Delivery::done' => s("La livraison {value} est marquée livrée.", self::getCustomer($options['customer'])),
			'Delivery::statusCollection' => self::getStatusCollection($options['status'], $options['count'], $options['skipped'], $options['customer']),
			'Delivery::statusDates' => self::getStatusDates($options['status'], $options['count'], $options['skipped'], $options['structure'], $options['dates']),
			'Delivery::canceledCollection' => self::getCanceledCollection($options['date'], $options['count'], $options['skipped'], $options['failed'], $options['creditNotes'], $options['amount']),
			'Delivery::undo' => s("La livraison {value} est de nouveau à livrer.", self::getCustomer($options['customer'])),
			'Delivery::moved' => s("La livraison a bien été décalée."),
			'Delivery::dateUpdated' => s("La date de la livraison a bien été corrigée."),
			'Delivery::salesCreated' => self::getSalesCreated($options['count'], $options['skipped'], $options['customers']),
			// Sans nom, toute la date ferme ou rouvre
			'Delivery::dateClosed' => ($options['offers'] === []) ?
				s("Le {value} est fermé.", PassUi::getDate($options['date'])) :
				s("Le {date} est fermé pour {offer}.", ['date' => PassUi::getDate($options['date']), 'offer' => \structure\ConfigurationUi::getEnumeration(array_map(encode(...), $options['offers']))]),
			'Delivery::dateReopened' => ($options['offers'] === []) ?
				s("Le {value} est rouvert.", PassUi::getDate($options['date'])) :
				s("Le {date} est rouvert pour {offer}.", ['date' => PassUi::getDate($options['date']), 'offer' => \structure\ConfigurationUi::getEnumeration(array_map(encode(...), $options['offers']))]),
			'Payment::reminded' => s("La relance a bien été envoyée par e-mail au client."),
			'Pass::cardSaved' => s("Les échéances de votre abonnement seront débitées sur votre carte."),
			'Pass::cardRequested' => s("Le client a reçu votre demande de carte par e-mail."),
			'Pass::cardStopped' => s("Les échéances de l'abonnement ne sont plus débitées sur la carte."),
			'Pass::basketCanceled' => s("Vous avez abandonné la souscription."),
			'Pass::canceled' => s("L'abonnement est résilié."),
			'Pass::refunded' => s("Le remboursement est noté."),
			// Lu dans l'adresse, le message n'a pas d'options : la fiche ouverte dit déjà de qui il parle
			'Delivery::canceled' => ($options === []) ?
				s("La livraison est annulée et son avoir créé.") :
				s("La livraison {value} est annulée et son avoir créé.", self::getCustomer($options['customer'])),
			'Delivery::canceledWallet' => ($options === []) ?
				s("La livraison est annulée.") :
				s("La livraison {value} est annulée.", self::getCustomer($options['customer'])),

			default => NULL

		};

	}

	// Le refus nomme l'avoir quand l'appelant le donne : le geste groupé « Payé » en porte plusieurs
	public static function getRefundChangedRefusal(mixed $e): string {

		if($e instanceof \selling\Sale and $e['document'] !== NULL) {
			return s("Le montant à rembourser sur l'avoir n°{value} a changé entre-temps. Rechargez la page et recommencez.", $e['document']);
		} else if($e instanceof \selling\Invoice) {
			return s("Le montant à rembourser sur l'avoir {value} a changé entre-temps. Rechargez la page et recommencez.", \selling\InvoiceUi::getNumber($e));
		} else {
			return s("Le montant à rembourser a changé entre-temps. Rechargez la page et recommencez.");
		}

	}

	/**
	 * Ce que dit un changement d'état sur la page d'une date. Préparé, le bouton le montre déjà ; Livré et le retour à Confirmé
	 * nomment le client quand ils n'en touchent qu'un.
	 */
	private static function getStatusCollection(string $status, int $count, int $skipped, ?string $customer): string {

		if($count === 0 or $status === \selling\Sale::PREPARED) {
			$h = '';
		} else if($status === \selling\Sale::DELIVERED) {
			$h = ($count === 1) ?
				s("La livraison {value} est marquée livrée.", self::getCustomer($customer)) :
				s("Les {value} livraisons sont marquées livrées.", \util\TextUi::number($count));
		} else {
			$h = ($count === 1) ?
				s("La livraison {value} est repassée à Confirmé.", self::getCustomer($customer)) :
				s("Les {value} livraisons sont repassées à Confirmé.", \util\TextUi::number($count));
		}

		return trim($h.' '.self::getSkipped($skipped));

	}

	/**
	 * Le même depuis l'onglet des dates. Une date entièrement livrée quitte la liste d'où part le geste : chacune se lit ici en
	 * lien vers sa page, où il se défait.
	 */
	private static function getStatusDates(string $status, int $count, int $skipped, \structure\Structure $eStructure, array $dates): string {

		if($count === 0 or $status === \selling\Sale::PREPARED) {
			return self::getSkipped($skipped);
		}

		$getLink = fn(string $date, string $text): string => '<a href="'.DeliveryUi::urlDate($eStructure, $date).'">'.$text.'</a>';
		$number = \util\TextUi::number($count);
		$isDelivered = ($status === \selling\Sale::DELIVERED);

		if(count($dates) === 1) {

			$date = reset($dates);
			$values = ['value' => $number, 'date' => $getLink($date, PassUi::getDate($date))];

			$h = $isDelivered ?
				p("La livraison du {date} est marquée livrée.", "Les {value} livraisons du {date} sont marquées livrées.", $count, $values) :
				p("La livraison du {date} est repassée à Confirmé.", "Les {value} livraisons du {date} sont repassées à Confirmé.", $count, $values);

		} else {

			$links = array_map(fn(string $date) => $getLink($date, \util\DateUi::textual($date, PassUi::getDateFormat($date))), $dates);
			$values = ['value' => $number, 'dates' => \structure\ConfigurationUi::getEnumeration($links)];

			$h = $isDelivered ?
				s("Les {value} livraisons des {dates} sont marquées livrées.", $values) :
				s("Les {value} livraisons des {dates} sont repassées à Confirmé.", $values);

		}

		return trim($h.' '.self::getSkipped($skipped));

	}

	// « Annulé » sur les livraisons d'une date, avec les avoirs créés, puis ce qui n'est pas annulé
	private static function getCanceledCollection(string $date, int $count, int $skipped, int $failed, int $creditNotes, float $amount): string {

		$left = self::getNotCanceled($skipped, $failed);

		$values = ['value' => \util\TextUi::number($count), 'date' => PassUi::getDate($date)];

		if($left !== '') {
			$h = p("La livraison du {date} est annulée", "{value} livraisons du {date} sont annulées", $count, $values);
		} else {
			$h = p("La livraison du {date} est annulée", "Les {value} livraisons du {date} sont annulées", $count, $values);
		}

		if($creditNotes > 0) {
			$h .= ' '.p("et un avoir de {amount} est créé.", "et {value} avoirs sont créés, {amount} en tout.", $creditNotes, ['value' => \util\TextUi::number($creditNotes), 'amount' => \util\TextUi::money($amount)]);
		} else {
			$h .= '.';
		}

		return trim($h.' '.$left);

	}

	// `$skipped` : les livraisons qui ont changé depuis l'ouverture. `$failed` : celles qu'un paiement au TPE, ou le refus de leur
	// avoir, a retenues
	private static function getNotCanceled(int $skipped, int $failed): string {

		$h = self::getSkipped($skipped);

		if($failed > 0) {
			$h .= ' '.p("Une livraison n'a pas pu être annulée.", "{value} livraisons n'ont pas pu être annulées.", $failed, ['value' => \util\TextUi::number($failed)]);
		}

		return trim($h);

	}

	// La phrase de la liste des ventes (`selling\Sale::statusSkippedCollection`), vide quand rien ne s'est écarté
	private static function getSkipped(int $skipped): string {
		return ($skipped === 0) ? '' : p("Une livraison a changé entre-temps et n'a pas été modifiée.", "{value} livraisons ont changé entre-temps et n'ont pas été modifiées.", $skipped, ['value' => \util\TextUi::number($skipped)]);
	}

	// `$skipped` : les livraisons dont le client est désactivé, et `$customers` ces clients, chacun une fois
	private static function getSalesCreated(int $count, int $skipped, array $customers): string {

		$h = ($count === 0) ? '' : p("La vente a bien été créée.", "Les {value} ventes ont bien été créées.", $count, ['value' => \util\TextUi::number($count)]);

		if($skipped > 0) {

			$names = \structure\ConfigurationUi::getEnumeration(array_map(self::getCustomer(...), $customers));

			if(count($customers) === 1) {
				$h .= ' '.p("La vente {customer} n'a pas été créée, ce client est désactivé.", "Les ventes {customer} n'ont pas été créées, ce client est désactivé.", $skipped, ['customer' => $names]);
			} else {
				$h .= ' '.s("Les ventes {customers} n'ont pas été créées, ces clients sont désactivés.", ['customers' => $names]);
			}

		}

		return ($h === '') ? s("Aucune vente n'est à créer sur cette date.") : trim($h);

	}

	// « de Rémi CERNAY », « d'Anne BARDIN » : un geste d'une liste dit laquelle de ses lignes il vient d'écrire
	private static function getCustomer(string $name): string {
		return \entry\IntentionUi::of(encode($name), lower: FALSE);
	}

}
?>
