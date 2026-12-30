<?php
namespace financialYear;

/**
 * La porte qui redemande l'assujettissement à la TVA d'un exercice non renseigné (lot I16, planche
 * validée le 2026-09-28) : chaque écran qui lit la TVA pour écrire ou déclarer s'arrête sur elle
 * tant que l'exercice ne dit pas si la structure était redevable.
 *
 * Même forme que la porte de la liasse (`\taxReturn\TaxReturnUi::getGate()`) : la raison propre à
 * l'écran dans un util-block-info, puis la question au début de l'exercice. Le geste nomme l'écran,
 * et c'est lui qui choisit la raison, le bouton et, pour un panneau, son titre.
 */
class HasVatUi {

	/**
	 * Le cahier de caisse n'est passé que par les gestes de caisse, dont le titre porte son badge comme
	 * celui du panneau de saisie que la porte remplace.
	 */
	public function getPanel(\structure\Structure $eStructure, FinancialYear $eFinancialYear, \structure\Configuration $eConfiguration, string $gesture, bool $isWritable, \cash\Register $eRegister = new \cash\Register()): \Panel {

		// L'identifiant est celui du panneau que la porte remplace : la réponse recharge le calque, et
		// le panneau qui revient doit prendre la place de la porte au lieu de s'empiler dessus
		[$id, $title] = match($gesture) {
			'operationCreate' => ['panel-journal-operation-create', \journal\JournalUi::getCreateLabel($eFinancialYear)],
			'operationUpdate' => ['panel-journal-operation-update', s("Modifier une écriture")],
			'cashflowAllocate' => ['panel-bank-cashflow-allocate', s("Créer des écritures pour une opération bancaire")],
			'cashCredit' => ['panel-cash-create', $eFinancialYear->isCashReceipts() ? s("Entrée dans la caisse {value}", \cash\RegisterUi::getBadge($eRegister)) : s("Créditer le cahier de caisse {value}", \cash\RegisterUi::getBadge($eRegister))],
			'cashDebit' => ['panel-cash-create', $eFinancialYear->isCashReceipts() ? s("Sortie de la caisse {value}", \cash\RegisterUi::getBadge($eRegister)) : s("Débiter le cahier de caisse {value}", \cash\RegisterUi::getBadge($eRegister))],
			'cashUpdate' => ['panel-cash-update', s("Modifier une opération")],
			'disposal' => ['panel-asset-dispose', s("Cession d'une immobilisation")],
			'vatSettings' => ['panel-account-financialYear-updateVat', $eFinancialYear->hasVatSettings() ? s("Modifier le régime et la fréquence de TVA") : s("Ouvrir ma première déclaration")],
		};

		return new \Panel(
			id: $id,
			title: $title,
			body: $this->getGate($eStructure, $eFinancialYear, $eConfiguration, $gesture, $isWritable),
		);

	}

	public function getGate(\structure\Structure $eStructure, FinancialYear $eFinancialYear, \structure\Configuration $eConfiguration, string $gesture, bool $isWritable): string {

		[$reason, $button] = match($gesture) {
			'operationCreate' => $eFinancialYear->isCashReceipts() ?
				[s("Une recette ou une dépense comprend de la TVA quand la structure en est redevable."), s("Enregistrer et ajouter l'écriture")] :
				[s("Une écriture comprend de la TVA quand la structure en est redevable."), s("Enregistrer et saisir l'écriture")],
			'operationUpdate' => [s("Une écriture comprend de la TVA quand la structure en est redevable."), s("Enregistrer et modifier l'écriture")],
			'cashflowAllocate' => [s("Une écriture comprend de la TVA quand la structure en est redevable."), s("Enregistrer et créer les écritures")],
			'saleImport' => [s("Vos ventes entrent en comptabilité avec leur TVA quand la structure en est redevable."), s("Enregistrer et voir l'import")],
			'import' => [s("Vos ventes et vos achats entrent en comptabilité avec leur TVA quand la structure en est redevable."), s("Enregistrer")],
			'purchaseImport' => [s("La structure récupère la TVA d'un achat quand elle en est redevable, sinon la TVA entre dans la charge."), s("Enregistrer et voir l'import")],
			'bankImport' => [s("Une opération bancaire entre en comptabilité avec sa TVA quand la structure en est redevable."), s("Enregistrer et voir l'import")],
			'fecImport' => [s("Chaque écriture du fichier reçoit sa règle de TVA selon que la structure est redevable de la TVA ou non."), s("Enregistrer et importer le fichier")],
			'cashCredit', 'cashDebit' => [s("Une opération de caisse comprend de la TVA quand la structure en est redevable."), s("Enregistrer et saisir l'opération")],
			'cashUpdate' => [s("Une opération de caisse comprend de la TVA quand la structure en est redevable."), s("Enregistrer et modifier l'opération")],
			'cashImport' => [s("La structure récupère la TVA d'une facture reçue quand elle en est redevable, sinon la TVA entre dans la charge."), s("Enregistrer et voir l'import")],
			'vat', 'vatSettings' => [s("Les déclarations de TVA ne concernent que les structures redevables."), s("Enregistrer et continuer")],
			'closing' => [$eFinancialYear->isCashReceipts() ? s("La clôture contrôle la TVA de l'année quand la structure en est redevable.") : s("La clôture contrôle la TVA de l'exercice quand la structure en est redevable."), s("Enregistrer et accéder à la clôture")],
			'disposal' => [s("Une cession peut être soumise à la TVA quand la structure en est redevable."), s("Enregistrer et poursuivre la cession")],
		};

		$h = '<div class="util-block-info">';

		if($isWritable === FALSE) {

				$h .= '<p>'.$reason.'</p>';
				$h .= '<p>'.s("Vous n'avez pas les droits pour compléter ces informations, demandez à une personne qui gère la structure de le faire.").'</p>';

			$h .= '</div>';

			return $h;

		}

			if($eFinancialYear->isEnded()) {
				$ask = $eFinancialYear->isCashReceipts() ?
					s("Indiquez si votre structure était redevable de la TVA pendant l'année {value}.", $eFinancialYear->getLabel()) :
					s("Indiquez si votre structure était redevable de la TVA pendant l'exercice {value}.", $eFinancialYear->getLabel());
			} else {
				$ask = $eFinancialYear->isCashReceipts() ?
					s("Indiquez si votre structure est redevable de la TVA pendant l'année {value}.", $eFinancialYear->getLabel()) :
					s("Indiquez si votre structure est redevable de la TVA pendant l'exercice {value}.", $eFinancialYear->getLabel());
			}

			$h .= '<p>'.$reason.' '.$ask.'</p>';

		$h .= '</div>';

		$form = new \util\FormUi();

		$h .= $form->openAjax(\structure\StructureUi::urlConnected('/financialYear/hasVat:doUpdate', $eStructure), ['autocomplete' => 'off']);

			$h .= $form->hidden('id', $eFinancialYear);

			// Le describer de la configuration parle des ventes à venir : la porte demande l'état au
			// début de l'exercice, comme celle de la liasse
			$h .= $form->dynamicGroup($eConfiguration, 'hasVat*', function(\PropertyDescriber $d) use($eFinancialYear) {
				$d->label = s("La structure était-elle redevable de la TVA au {value} ?", \util\DateUi::numeric($eFinancialYear['startDate'], \util\DateUi::DATE));
				$d->after = NULL;
			});

			$h .= $form->group(
				content: $form->submit($button)
			);

		$h .= $form->close();

		return $h;

	}

}
?>
