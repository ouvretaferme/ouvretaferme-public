<?php
namespace preaccounting;

class AlertUi {

	public static function getError(string $fqn): mixed {

		// Ces refus parlent de l'année que l'écran affiche : la tenue se lit sur l'année que
		// StructureLib::load() pose sur la structure connectée.
		return match($fqn) {

			'Import::overpaidAllocationChanged' => s("Le choix du trop-perçu vient de changer sur la pièce de ce règlement, et rien n'a été importé. Relancez l'import."),
			'Import::cashflowEntryChanged' => s("Les écritures rattachées à l'opération bancaire de ce règlement viennent de changer, et le règlement n'a pas été importé. Relancez l'import."),
			'Cashflow::importAccountNumber.check' => s("Ce compte ne peut pas être choisi à l'import. Choisissez un autre compte, ou créez l'écriture depuis l'opération bancaire."),
			'Cashflow::importAccountNumber.notExists' => s("Ce compte n'existe pas dans le plan comptable. Choisissez un autre compte."),
			'Cashflow::importAccountNumber.breakdown' => s("Au plan comptable agricole, choisissez un compte de 7011 à 7014 ou une de leurs subdivisions plutôt que 701."),
			'Cashflow::importAccountNumber.accrual' => s("À l'engagement, une vente ou une immobilisation est enregistrée à la date de sa facture. Enregistrez d'abord la facture, puis attribuez l'opération au compte du client ou du fournisseur."),
			'Cashflow::importAccountNumber.autoLiquidation' => s("La TVA de cet achat est peut-être à autoliquider. Créez l'écriture depuis l'opération bancaire."),
			'Import::importNotBelongsToFinancialYear' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("Les dates des paiements ne correspondent pas à l'année.") :
				s("Les dates des paiements ne correspondent pas à l'exercice comptable."),
			'Import::accountGone' => s("Cette opération a changé ou a déjà été importée. Rechargez la page pour la voir à jour."),
			'Import::importUnknownType' => s("Ce type d'import n'existe pas."),
			'Import::importNoFinancialYear' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("Il n'y a pas d'année dans laquelle importer les paiements.") :
				s("Il n'y a pas d'exercice comptable dans lequel importer les paiements."),
			'Import::importCannotWriteInFinancialYear' => \structure\Structure::getConnected()['eFinancialYear']->isCashReceipts() ?
				s("Il n'est plus possible de créer des écritures dans cette année.") :
				s("Il n'est plus possible de créer des écritures dans cet exercice comptable."),

			'Purchase::proposalGone' => s("Ce compte n'est plus proposé pour cet article : rechargez la page pour voir la proposition à jour."),
			'Purchase::accountNumber.empty', 'Cashflow::importAccountNumber.empty' => s("Choisissez un numéro de compte."),
			'Purchase::rowGone' => s("Cet article a déjà reçu un compte : rechargez la page pour voir la liste à jour."),
			'Purchase::setChanged' => s("Ce groupe a changé depuis l'affichage, rechargez la page pour voir la liste à jour."),
			'Purchase::goodsChanged' => s("Les biens de cette facture ont changé depuis l'affichage, rechargez la page pour voir la liste à jour."),
			'Sale::cashGone' => s("Cette opération a déjà reçu un compte. Rechargez la page pour voir la liste à jour."),
			'Sale::rowGone' => s("Cet article a déjà reçu un compte : rechargez la page pour voir la liste à jour."),
			'Sale::paymentMethod.empty' => s("Choisissez un mode de règlement."),
			'Sale::paymentMethod.split' => s("Choisissez deux modes de règlement et un premier montant inférieur à celui de la vente."),
			'Sale::accountNumber.empty' => s("Choisissez un numéro de compte."),
			'Sale::accountNumber.class' => s("Ce numéro de compte ne convient pas à un article vendu. Les classes possibles sont : {value}.", implode(', ', \preaccounting\SaleAccountLib::getAccountClasses())),

			'Suggestion::paymentMethod.check', 'Suggestion::paymentMethod.owned' => s("Ce mode de règlement n'existe plus."),
			'Suggestion::paymentMethod.purchase' => s("Pour un achat, choisissez carte bancaire, espèces, chèque, virement, prélèvement ou effet de commerce."),
			'Suggestion::paymentMethod.sale' => s("Choisissez un mode de règlement dont l'argent arrive sur le compte bancaire."),
			'Suggestion::paymentMethod.online' => s("Rapprochez un versement Stripe depuis le cahier de caisse Stripe, pas depuis une vente ou une facture."),
			'Suggestion::bankLine' => fn(Suggestion $eSuggestion, \journal\Operation $eOperation) => s("Une écriture de {amount} du {date}, « {description} », est déjà au journal, et sa ligne de banque n'est rattachée à aucune opération du même compte bancaire. <link>Rapprochez l'opération vous-même</link> pour rattacher ou supprimer cette écriture, ou pour indiquer qu'elle correspond à une autre opération.", [
				'amount' => \util\TextUi::money($eOperation['amount']),
				'date' => \util\DateUi::numeric($eOperation['date']),
				'description' => encode($eOperation['description']),
				'link' => AlertUi::getReconciliationLink($eSuggestion),
			]),
			'Suggestion::suggestions.bankLine' => function(array $writingAlerts) {

				$cashflows = [];

				foreach($writingAlerts as ['eCashflow' => $eCashflow]) {
					$cashflows[$eCashflow['id']] = s("du {date} ({amount})", ['date' => \util\DateUi::numeric($eCashflow['date']), 'amount' => \util\TextUi::money(abs($eCashflow->getReconciliationMissing()))]);
				}

				return p(
					"Décochez l'opération bancaire {list}. Une écriture de ce montant est déjà au journal, et sa ligne de banque n'est rattachée à aucune opération du même compte bancaire.",
					"Décochez les opérations bancaires {list}. Pour chacune, une écriture de ce montant est déjà au journal, et sa ligne de banque n'est rattachée à aucune opération du même compte bancaire.",
					count($cashflows),
					['list' => implode(', ', $cashflows)]
				);

			},
			'Suggestion::suggestions.check' => s("Les documents cochés ont déjà été rapprochés ou ignorés, rechargez la page pour voir la liste à jour."),

			default => null

		};

	}

	/**
	 * Le panneau de rapprochement de l'opération, ouvert sur la pièce que la proposition montrait. Publique, et jamais
	 * appelée par `self` : `FailWatch::getMessage()` écrit les phrases de getError() depuis sa propre classe.
	 */
	public static function getReconciliationLink(Suggestion $eSuggestion, string $class = ''): string {

		$url = \structure\StructureUi::urlConnected('/bank/reconciliation:create').'&cashflow='.$eSuggestion['cashflow']['id'];

		if($eSuggestion['payment']->notEmpty()) {
			$url .= '&payment='.$eSuggestion['payment']['id'];
		} else if($eSuggestion['invoicing']->notEmpty()) {
			$url .= '&invoicing='.$eSuggestion['invoicing']['id'];
		} else {
			$url .= '&customer='.$eSuggestion['invoice']['customer']['id'];
		}

		return '<a href="'.$url.'"'.(($class === '') ? '' : ' class="'.$class.'"').'>';

	}

	public static function getSuccess(string $fqn, array $options = []): ?string {

		return match($fqn) {

			'Reconciliation::reconciliate' => s("Le rapprochement sélectionné a bien été réalisé."),
			'Reconciliation::reconciliateSeveral' => s("Les rapprochements sélectionnés ont bien été réalisés."),
			'Reconciliation::reconciliateSeveralWaiting' => s("Les rapprochements sélectionnés ont bien été réalisés.").' '.\invoicing\AlertUi::getSuccess('Event::cashedWaitingSeveral'),
			'Reconciliation::reconciliatePartial' => s("Une partie seulement de votre sélection a été rapprochée. Les autres opérations ou documents ont changé depuis l'affichage de la page."),
			'Reconciliation::ignored' => s("Le rapprochement sélectionné a bien été ignoré."),
			'Reconciliation::ignoredSeveral' => s("Les rapprochements sélectionnés ont bien été ignorés."),
			'Reconciliation::cancelled' => s("Le rapprochement sélectionné a bien été annulé."),

			'Suggestion::paymentMethod.updated' => s("Le mode de règlement a bien été enregistré."),
			'Suggestion::recalculated' => s("Les suggestions de rapprochement bancaire ont bien été recalculées."),

			'Payment::ignored' => s("Ce paiement a bien été ignoré et ne sera ni proposé à l'import à l'avenir, ni importé."),
			'Payment::accountingIgnored' => s("Ce règlement a été ignoré : il ne vous sera plus proposé."),
			'Payment::accountingIgnoredAll' => s("Ces règlements ont été ignorés : ils ne vous seront plus proposés."),
			'Sale::paid' => s("La vente est réglée."),
			'Sale::paidSeveral' => s("Les ventes sont réglées."),
			'Sale::accountingIgnored' => s("Cette vente a été ignorée : elle ne vous sera plus proposée."),
			'Sale::accountingIgnoredAll' => s("Ces ventes ont été ignorées : elles ne vous seront plus proposées."),
			'Preaccounting::accountingIgnoredAll' => s("Ces ventes et ces règlements ont été ignorés : ils ne vous seront plus proposés."),
			'Customer::accountingIgnored' => s("Ce client a été ignoré : ni ses ventes ni ses règlements ne vous seront plus proposés."),

			'Line::accountsAccepted' => s("Les comptes proposés ont bien été affectés."),
			'Line::accountUpdated' => s("Le numéro de compte a bien été enregistré."),
			'Preaccounting::accountsChosen' => s("Vos choix sont enregistrés."),
			'Sale::accountUpdated' => s("Le numéro de compte a bien été enregistré."),
			'Sale::accountRemoved' => s("Le numéro de compte a bien été retiré. Cet article ne pourra pas être importé en comptabilité tant qu'il n'en aura pas."),

			'Import::accountsSaved' => implode(' ', array_filter([
				($options['changed'] > 0) ? p("{value} compte a été modifié.", "{value} comptes ont été modifiés.", $options['changed']) : '',
				($options['declined'] > 0) ? p("{value} opération ne sera pas importée.", "{value} opérations ne seront pas importées.", $options['declined']) : '',
			])),
			'Preaccounting::imported' => s("L'import a bien été réalisé."),
			'Preaccounting::importedCount' => p("{value} opération a été importée.", "{value} opérations ont été importées.", $options['count']),
			'Preaccounting::importedWithIgnored' => s("L'import a bien été réalisé. Attention, toutes les opérations n'ont pas été importées. Corrigez les points listés sur la page d'import pour le finaliser."),

			default => null

		};


	}

}
?>
