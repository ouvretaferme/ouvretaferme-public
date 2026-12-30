<?php
namespace payment;

class AlertUi {

	public static function getError(string $fqn, array $options = []): mixed {

		return match($fqn) {

			'Payment::unexpected' => s("Le format des règlements n'est pas reconnu"),
			'Payment::payments.missing' => s("Indiquez les règlements voulus, ou une liste vide pour tous les supprimer."),
			'Payment::payments.list' => s("Indiquez les règlements dans une liste, chacun avec son identifiant, ou sans identifiant pour un nouveau règlement."),
			'Payment::status.missing' => fn(string $property) => \api\AlertUi::getError('Api::property.missing', ['property' => $property]),
			'Payment::status.check' => s("Un règlement est payé ou non payé, et seul un règlement déjà en échec peut le rester."),
			'Payment::passPartial' => s("Un abonnement est réglé pour son montant entier, ou par échéances entières s'il est réglé en plusieurs fois."),
			'Payment::passRefundTooHigh' => s("Ce remboursement dépasse ce que le client a payé pour cet abonnement."),
			'Payment::passTooHigh' => fn(?float $due = NULL, ?float $paid = NULL) => AlertUi::getPassTooHighRefusal($due, $paid),
			'Payment::passNothingOwed' => fn() => AlertUi::getNothingOwedRefusal($options[0] ?? NULL),
			'Payment::depositInvoiced' => fn(\Collection $cInvoice, \selling\Sale $eSalePass) => AlertUi::getDepositInvoicedRefusal($cInvoice, $eSalePass),
			'Payment::depositAccounted' => s("L'acompte de cette vente est facturé, et la vente est déjà en comptabilité. Créez la facture de la vente, puis l'avoir de cette facture."),
			'Payment::passSettled' => s("Cette facture est soldée, vous ne pouvez plus y ajouter de règlement."),
			'Payment::passSaleSettled' => s("Cet abonnement est soldé, vous ne pouvez plus y ajouter de règlement."),
			'Payment::passRefundRecord' => s("Vous ne pouvez pas noter ce remboursement ici. Un administrateur de la structure peut le noter sur la fiche de l'abonnement."),
			'Payment::passReceivedNegative' => s("Un règlement reçu ne peut pas être négatif. Corrigez son montant, ou supprimez-le si vous ne l'avez pas reçu."),
			'Payment::passCreditNote' => s("Le remboursement noté sur l'avoir d'une livraison ne peut pas dépasser ce qui reste à rendre sur cet avoir."),
			'Payment::concurrent' => s("Les règlements, la vente ou la facture ont changé entre-temps, et rien n'a été enregistré. Rechargez-les avant de recommencer."),
			'Payment::overpaidAllocationFrozen' => s("Avec ces règlements, le trop-perçu serait plus petit que celui déjà enregistré en comptabilité. Vos modifications ne sont pas enregistrées."),
			'Payment::method.empty' => s("Veuillez choisir un mode de règlement"),
			'Payment::method.allowed' => s("Ce mode de règlement n'est pas proposé par cette structure"),
			'Payment::method.passWallet' => fn() => AlertUi::getPassWalletRefusal($options[0] ?? NULL),
			'Payment::method.passOrdinary' => fn() => AlertUi::getPassOrdinaryRefusal($options[0] ?? NULL),
			'Payment::method.walletMissing' => fn() => AlertUi::getWalletMissingRefusal($options[0]),
			'Payment::method.contract' => fn() => AlertUi::getContractMethodRefusal($options[0] ?? NULL),
			'Payment::method.customerType' => s("Ce mode de règlement n'est pas proposé à ce type de client"),
			'Payment::method.customerTypeBatch' => fn() => ($options[0]['customerType'] === Method::PRO) ?
				s("Vous ne proposez « {value} » qu'aux professionnels. Retirez les particuliers de votre sélection.", MethodUi::getName($options[0])) :
				s("Vous ne proposez « {value} » qu'aux particuliers. Retirez les professionnels de votre sélection.", MethodUi::getName($options[0])),
			'Payment::method.replaceTarget' => s("Ce mode de règlement n'est pas proposé par la caisse"),
			'Payment::method.replaceClosed' => s("Vous ne pouvez plus changer le mode de règlement de cette vente, car son ticket est imprimé, elle est corrigée ou le marché est clôturé."),
			'Payment::method.replaceUnknown' => s("Ce règlement n'existe plus dans la vente."),
			'Payment::method.replaceCard' => s("Un règlement par carte bancaire encaissé au TPE ou en ligne ne change pas de mode."),
			'Payment::method.replaceSumup' => s("Ce règlement est déjà repris par le cahier de caisse, la banque ou la comptabilité, vous ne pouvez plus le passer en carte bancaire par SumUp."),
			'Payment::method.replaceExists' => s("La vente a déjà un règlement dans ce mode."),
			'Payment::method.replaceWalletCredit' => s("Ce règlement recrédite la cagnotte du client, vous ne pouvez pas changer son mode."),
			'Payment::method.replaceWallet' => s("Vous ne pouvez passer un règlement en cagnotte que si la caisse est connectée à internet et si le client a une cagnotte."),
			'Payment::method.replaceWalletBalance' => fn() => s("La cagnotte du client a {value}, ce qui ne couvre pas ce règlement.", \util\TextUi::money($options[0])),
			'Payment::paidAt.empty' => s("Veuillez indiquer une date de paiement"),
			'Payment::paidAt.check' => s("Indiquez la date de paiement sous la forme d'un jour du calendrier."),
			'Payment::paidAt.future' => s("Vous ne pouvez pas indiquer une date de paiement dans le futur"),
			'Payment::future' => s("Vous ne pouvez pas indiquer une date de paiement dans le futur"),
			'Payment::payCollectionMonthsSale' => s("Les ventes sélectionnées ne sont pas toutes du même mois. Sélectionnez les ventes d'un seul mois pour indiquer leur date de paiement."),
			'Payment::payCollectionMonthsInvoice' => s("Les factures sélectionnées ne sont pas toutes du même mois. Sélectionnez les factures d'un seul mois pour indiquer leur date de paiement."),
			'Payment::paidAt.notUpdatable' => s("Vous ne pouvez plus changer la date de ce règlement."),
			'Payment::paidAt.pastWallet' => s("Vous ne pouvez pas indiquer une autre date qu'aujourd'hui pour un paiement avec la cagnotte"),
			'Payment::amountIncludingVat.empty' => s("Veuillez saisir un montant"),
			'Payment::amountIncludingVat.check' => s("Indiquez un montant en euros."),
			'Payment::externalId.notFound' => s("Aucun paiement SumUp de ce montant reçu ce jour-là n'est encore disponible. Vérifiez le montant et la date, ou laissez le règlement non payé."),
			'Payment::externalId.choose' => s("Plusieurs paiements de ce montant ont été reçus ce jour-là par SumUp. Choisissez celui de ce règlement."),
			'Payment::externalId.chooseApi' => s("Plusieurs paiements de ce montant ont été reçus ce jour-là par SumUp. Indiquez celui de ce règlement dans transaction, parmi {value}.", implode(', ', $options[0])),
			'Payment::externalId.unreachable' => s("SumUp ne répond pas pour le moment, le paiement par carte SumUp ne peut pas être vérifié. Réessayez dans quelques instants."),
			'Payment::method.online' => fn() => AlertUi::getOnlineRefusal($options[0] ?? NULL),
			'Payment::method.onlineWaiting' => s("Ce règlement par carte bancaire avec Stripe attend encore le paiement du client. Pour enregistrer un autre règlement, changez d'abord son mode ou supprimez-le."),
			'Payment::method.onlineRefund' => $options[0] ?
				s("Pour rembourser votre client sur Stripe, utilisez le bouton Rembourser de cet avoir.") :
				s("Pour enregistrer un remboursement Stripe, remboursez depuis votre compte Stripe et créez un avoir : son règlement sera enregistré au prochain import de votre compte"),

			'Configuration::cardPartner.check' => s("Ce moyen de paiement en ligne n'existe pas."),
			'Configuration::cardPartner.notPayable' => s("Ce prestataire ne peut pas encaisser les paiements en ligne pour le moment."),
			'Configuration::cardPartner.onlyPartner' => s("Ce prestataire est le seul relié à votre structure, il encaisse les paiements en ligne de vos boutiques."),
			'Configuration::cardPartner.notEffective' => s("Ce prestataire n'encaisse plus les paiements en ligne de vos boutiques. Rechargez la page pour voir celui qui les encaisse."),
			'Configuration::demo.write' => s("Vous ne pouvez pas configurer le paiement sur le site de démo."),
			'Configuration::yesterday.write' => s("Le paiement n'est pas disponible sur ce site, qui montre vos données telles qu'elles étaient hier. Configurez et encaissez vos paiements sur Ouvretaferme."),

			'Link::source.element' => s("Choisissez une vente ou une facture à faire payer par ce lien."),
			'Link::partner.check', 'Link::partner.connected' => s("Ce moyen de paiement n'est pas activé pour votre structure."),
			'Link::cardAwaited' => s("Un débit sur la carte du client n'est pas encore confirmé pour cet abonnement. Vous ne pouvez pas créer de lien de paiement tant que le résultat de ce débit n'est pas connu."),
			'Link::disabled' => s("Votre producteur n'a pas activé le paiement en ligne"),
			'Link::noCustomerEmail' => s("Vous n'avez pas renseigné d'adresse e-mail pour ce client."),
			'Link::amountIncludingVat.required' => s("Indiquez le montant à régler par ce lien."),
			'Link::amountIncludingVat.positive' => s("Le montant doit être supérieur à zéro."),
			'Link::amountIncludingVat.tooHigh' => s("Le montant ne peut pas dépasser le montant restant à régler."),
			'Link::amountIncludingVat.passPartial' => s("Le lien de paiement d'un abonnement porte tout le montant restant à régler, ou des échéances entières."),

			'Cb::error' => s("Une erreur est intervenue pendant la procédure, la commande n'a pas abouti."),

			'Method::limitCustomers.collection' => s("Les clients choisis n'existent pas ou plus dans votre structure. Choisissez-en d'autres, ou videz la liste pour ne plus réserver ce mode de règlement à certains clients."),
			'Method::limitGroups.collection' => s("Les groupes choisis n'existent pas ou plus dans votre structure. Choisissez-en d'autres, ou videz la liste pour ne plus réserver ce mode de règlement à certains groupes."),
			'Method::excludeCustomers.collection' => s("Les clients choisis n'existent pas ou plus dans votre structure. Choisissez-en d'autres, ou videz la liste pour ne plus interdire ce mode de règlement à certains clients."),
			'Method::excludeGroups.collection' => s("Les groupes choisis n'existent pas ou plus dans votre structure. Choisissez-en d'autres, ou videz la liste pour ne plus interdire ce mode de règlement à certains groupes."),
			'Method::excludeCustomers.consistency' => s("Vous ne pouvez pas à la fois autoriser et interdire un mode de règlement à certains clients."),
			'Method::deleteUsed' => s("Ce mode de règlement ne peut pas être supprimé car il est utilisée dans une vente."),
			'Method::cardProvider.check' => s("Choisissez un prestataire dans la liste."),
			'Method::cardProvider.duplicate' => s("Votre structure a déjà ce prestataire de carte bancaire. Activez son mode de règlement dans la liste plutôt que d'en créer un second."),
			'Method::cardProviderOther.required' => s("Indiquez le nom du prestataire."),
			'Method::cardProviderOther.check' => s("Le nom du prestataire ne dépasse pas 50 caractères."),
			'Method::cardProviderOther.reserved' => s("SumUp et Stripe ont déjà leur carte bancaire dans la liste des modes de règlement."),
			'Method::cardProviderOther.duplicate' => s("Votre structure a déjà une carte bancaire à ce nom. Donnez un autre nom au prestataire, ou activez la carte existante dans la liste."),
			'Method::phone.check', 'Method::phone.format', 'Method::phone.number' => s("Le numéro de téléphone est invalide."),
			'Method::deleteCashUsed' => s("Ce mode de règlement ne peut pas être supprimé car il est utilisé dans un cahier de caisse."),
			'Method::deleteOperationUsed' => s("Ce mode de règlement ne peut pas être supprimé car il est utilisé dans une écriture comptable. Vous pouvez le désactiver."),
			'Method::status.deleted' => s("Un mode de règlement fourni par Ouvretaferme ne peut être qu'activé ou désactivé, jamais supprimé"),
			'Method::status.wallet' => s("Vous ne pouvez pas désactiver ce mode de règlement car certains de vos clients ont une cagnotte active"),

			'Wallet::onlineAmount.check' => s("Veuillez indiquer un montant compris entre les bornes autorisées"),
			'Wallet::online.generic' => s("Vous n'avez pas de cagnotte enregistrée sur cette ferme."),
			'Wallet::amount.check', 'Wallet::amount.positive' => s("Vous devez indiquer un montant positif."),
			'Wallet::amount.bounds' => s("Avec ce montant, le solde de la cagnotte dépasserait ce qu'elle peut contenir."),
			'Wallet::description.check' => s("La description est trop longue."),
			'Wallet::accountNumber.account' =>s("Vous n'avez pas indiqué de numéro de compte"),
			'Wallet::balance.check' => s("Indiquez un solde en euros que la cagnotte peut contenir."),
			'Wallet::balance.bounds' => s("La cagnotte ne peut pas contenir un solde de cette taille."),
			'Wallet::balance.negative' => s("La cagnotte ne peut pas être négative"),
			'Wallet::balance.notNull' => s("La cagnotte doit être à {value} pour être désactivée.", \util\TextUi::money(0.0)),
			'Wallet::disable.pass' => s("Cette cagnotte règle encore un abonnement de ce client. Vous pourrez la désactiver quand toutes ses livraisons seront faites et réglées."),
			'Wallet::amount.cashflowTooMuch' => s("Le montant ne peut pas excéder le montant restant à rapprocher"),

			'Payment::sentToReader' => s("Ce règlement est parti au TPE, vous ne pouvez plus le modifier depuis la caisse."),
			'Payment::notUpdatable' => s("Ce règlement est déjà encaissé, vous ne pouvez plus modifier son montant ni son mode de règlement."),
			'Payment::notDeletable' => s("Vous ne pouvez plus supprimer ce règlement."),
			'Payment::updateLocked' => s("Vous ne pouvez plus modifier le montant de ce règlement."),
			'Payment::updateLockedApi' => s("Cette vente ou ce règlement a changé entre-temps et le montant n'est pas enregistré."),
			'Payment::updateMethodDeleted' => s("Ce règlement vient d'être supprimé, son mode de règlement n'a pas changé."),

			'DateEnrollmentSale::commercialName' => s("Indiquez la raison sociale de l'entreprise à facturer."),
			'DateEnrollmentSale::siret' => s("Indiquez le SIRET de l'entreprise à facturer."),
			'DateEnrollmentSale::electronicAddress' => s("Cette adresse de facturation électronique ne correspond pas au SIRET de l'entreprise : corrigez-la ou videz le champ."),
			'DateEnrollmentSale::invoiceAddress' => s("Indiquez la rue, le code postal et la ville de l'entreprise à facturer."),
			'DateEnrollmentSale::billing' => s("Le paiement en ligne ne répond pas. Réessayez dans quelques instants."),

			default => null

		};

	}

	public static function getSuccess(string $fqn): ?string {

		return match($fqn) {

			'Payment::deleted' => s("Le mode de règlement a bien été supprimé."),

			'Method::created' => s("Le mode de règlement a bien été créé."),
			'Method::updatedActive' => s("Le mode de règlement a bien été activé."),
			'Method::updatedInactive' => s("Le mode de règlement a bien été désactivé."),
			'Method::updated' => s("Le mode de règlement a bien été mis à jour."),
			'Method::deleted' => s("Le mode de règlement a bien été supprimé."),

			'Wallet::created' => s("La cagnotte a bien été mise à jour pour ce client."),
			'Wallet::enabled' => s("Le suivi de cagnotte a bien été activé pour ce client."),
			'Wallet::disabled' => s("Le suivi de cagnotte a bien été désactivé pour ce client."),

			'Link::created' => s("Le lien de paiement a bien été généré."),
			'Link::deleted' => s("Le lien de paiement a bien été supprimé."),
			'Link::sent' => s("Le lien de paiement a bien été envoyé."),


			default => null

		};


	}

	// Le refus nomme la pièce quand l'appelant la connaît : le geste groupé « Payé » en porte plusieurs
	public static function getOnlineRefusal(mixed $e): string {

		if($e instanceof \selling\Sale and $e['document'] !== NULL) {
			return s("Le règlement par carte bancaire avec Stripe de la vente n°{value} n'est enregistré que lorsque le client paie en ligne.", $e['document']);
		} else if($e instanceof \selling\Invoice) {
			return s("Le règlement par carte bancaire avec Stripe de la facture {value} n'est enregistré que lorsque le client paie en ligne.", \selling\InvoiceUi::getNumber($e));
		} else {
			return s("Un règlement par carte bancaire avec Stripe n'est enregistré que lorsque le client paie en ligne.");
		}

	}

	// Le cahier de caisse ne donne pas les montants (`PaymentTransactionLib::getPassFail()`)
	public static function getPassTooHighRefusal(?float $due, ?float $paid): string {

		if($due === NULL) {
			return s("Ce règlement dépasse ce que le client doit encore pour cet abonnement.");
		} else if($due === 0.0) {
			return s("Le client ne doit rien pour cet abonnement. Avec ces règlements, il aurait payé {value}.", \util\TextUi::money($paid));
		} else {
			return s("Le client ne doit que {due} en tout pour cet abonnement. Avec ces règlements, il aurait payé {paid}.", ['due' => \util\TextUi::money($due), 'paid' => \util\TextUi::money($paid)]);
		}

	}

	/**
	 * L'acompte facturé que des règlements reprendraient sans avoir. Celui d'une vente se rend depuis sa facture, que les
	 * liens ouvrent. Celui d'un abonnement ne se rend que par sa résiliation, depuis sa fiche.
	 */
	public static function getDepositInvoicedRefusal(\Collection $cInvoice, \selling\Sale $eSalePass): string {

		if($eSalePass->notEmpty()) {
			return s("Pour rendre une échéance facturée, résiliez l'abonnement depuis <link>sa fiche</link>.", ['link' => '<a href="'.\pass\PassUi::url($eSalePass['pass']).'">']);
		}

		// Une facture confirmée n'a pas encore son numéro
		if($cInvoice->empty()) {
			return s("L'acompte de cette vente est facturé, un règlement négatif ne peut pas le rendre.");
		}

		$invoices = $cInvoice->makeArray(fn(\selling\Invoice $eInvoice) => '<a href="'.\selling\InvoiceUi::url($eInvoice).'">'.\selling\InvoiceUi::getNumber($eInvoice).'</a>');

		return p("L'acompte de cette vente est facturé, seul un avoir de la facture {invoices} peut le rendre.", "Les acomptes de cette vente sont facturés, seuls des avoirs des factures {invoices} peuvent les rendre.", count($invoices), ['invoices' => implode(', ', $invoices)]);

	}

	// Nomme la pièce pour la même raison que `getOnlineRefusal()`
	public static function getNothingOwedRefusal(mixed $e): string {

		if($e instanceof \selling\Sale and $e['document'] !== NULL) {
			return $e->isCreditNote() ?
				s("Il ne reste rien à rembourser sur l'avoir n°{value}.", $e['document']) :
				s("Il ne reste rien à régler sur la vente n°{value}. Rechargez la page pour voir son état.", $e['document']);
		} else if($e instanceof \selling\Invoice) {
			return $e->isCreditNote() ?
				s("Il ne reste rien à rembourser sur l'avoir {value}.", \selling\InvoiceUi::getNumber($e)) :
				s("Il ne reste rien à régler sur la facture {value}. Rechargez la page pour voir son état.", \selling\InvoiceUi::getNumber($e));
		} else {
			return s("Il ne reste rien à régler sur cette vente. Rechargez la page pour voir son état.");
		}

	}

	// Nomme la vente pour la même raison que `getOnlineRefusal()`. Le panneau d'une seule vente, la caisse et l'API ne la donnent pas
	public static function getPassWalletRefusal(mixed $e): string {

		if($e instanceof \selling\Sale and $e['document'] !== NULL) {
			return s("Le client règle l'abonnement de la vente n°{value} par sa cagnotte, à chaque livraison faite.", $e['document']);
		} else {
			return s("Le client règle cet abonnement par sa cagnotte, à chaque livraison faite.");
		}

	}

	// Nomme la pièce pour la même raison que `getOnlineRefusal()`. Seul le geste groupé la donne, le panneau d'une seule pièce
	// ne proposant pas la cagnotte à un client qui n'en a pas (`MethodUi::getValuesByCustomer()`)
	public static function getWalletMissingRefusal(mixed $e): string {

		if($e instanceof \selling\Invoice) {
			return s("Choisissez un autre mode de règlement que la cagnotte pour la facture {value}, car le client n'a pas de cagnotte.", \selling\InvoiceUi::getNumber($e));
		} else {
			return s("Choisissez un autre mode de règlement que la cagnotte pour la vente n°{value}, car le client n'a pas de cagnotte.", $e['document']);
		}

	}

	// Nomme la vente pour la même raison que `getOnlineRefusal()`. Le panneau d'une seule vente et « Encaisser » de l'AMAP ne la donnent pas
	public static function getContractMethodRefusal(mixed $e): string {

		if($e instanceof \selling\Sale and $e['document'] !== NULL) {
			return s("Le contrat d'AMAP de la vente n°{value} n'accepte pas ce mode de règlement", $e['document']);
		} else {
			return s("Le contrat d'AMAP de cette vente n'accepte pas ce mode de règlement");
		}

	}

	// Nomme la pièce pour la même raison que `getOnlineRefusal()`. Le panneau d'une seule pièce ne la donne pas
	public static function getPassOrdinaryRefusal(mixed $e): string {

		if($e instanceof \selling\Sale and $e['document'] !== NULL) {
			return $e->isCreditNote() ?
				s("Choisissez un autre mode de règlement que la cagnotte pour rembourser l'avoir n°{value}.", $e['document']) :
				s("Choisissez un autre mode de règlement que la cagnotte pour l'abonnement de la vente n°{value}.", $e['document']);
		} else if($e instanceof \selling\Invoice) {
			return $e->isCreditNote() ?
				s("Choisissez un autre mode de règlement que la cagnotte pour rembourser l'avoir {value}.", \selling\InvoiceUi::getNumber($e)) :
				s("Choisissez un autre mode de règlement que la cagnotte pour l'abonnement de la facture {value}.", \selling\InvoiceUi::getNumber($e));
		} else {
			return s("Choisissez un autre mode de règlement que la cagnotte pour cet abonnement.");
		}

	}

}
?>
