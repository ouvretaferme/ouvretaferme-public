<?php
namespace payment;

/**
 * Ce que la fiche d'une vente ou d'une facture montre du trop-perçu (`OverpaidLib`) : le bouton qui ouvre le choix,
 * le panneau où il se fait, et la ligne du récapitulatif qui le dit une fois fait. La page pose ce qu'il faut sur la
 * pièce (`OverpaidLib::fill()`).
 */
class OverpaidUi {

	private static function getUrl(\selling\Sale|\selling\Invoice $e): string {
		return (($e instanceof \selling\Sale) ? '/selling/sale' : '/selling/invoice').':updateOverpaid?id='.$e['id'];
	}

	/** Le bouton sous la marque de règlement, tant que rien n'est choisi. */
	public static function getButton(\selling\Sale|\selling\Invoice $e): string {

		$e->expects(['overpaidAccept', 'overpaidAllocation']);

		if(
			$e['overpaidAccept'] === FALSE or
			$e['overpaidAllocation'] !== NULL
		) {
			return '';
		}

		return '<div class="mt-1"><a href="'.self::getUrl($e).'" class="btn btn-sm btn-outline-primary">'.self::getTitle($e->getOverpaid()).'</a></div>';

	}

	public function update(\selling\Sale|\selling\Invoice $e): \Panel {

		$e->expects(['overpaid', 'overpaidGap', 'overpaidGapAccount', 'overpaidAccountingSubscribed', 'walletEnabled', 'customer', 'overpaidAllocation', 'structure']);

		// Les radios et l'envoi sur toute la largeur du panneau : le titre dit déjà ce qu'on choisit
		$form = new \util\FormUi([
			'columns' => 1,
		]);

		if($e['customer']->empty()) {
			$walletClosed = ($e instanceof \selling\Sale) ? s("Vente sans client") : s("Facture sans client");
		} else if($e['walletEnabled'] === FALSE) {
			$walletClosed = s("Le client n'a pas de cagnotte ouverte");
		} else {
			$walletClosed = '';
		}

		$labels = \selling\SaleUi::p('overpaidAllocation')->values;

		$values = [
			\selling\Sale::TIP => \util\FormUi::radioOption($labels[\selling\Sale::TIP], annotation: s("gardé, soumis à la TVA de la vente")),
			\selling\Sale::WALLET => \util\FormUi::radioOption($labels[\selling\Sale::WALLET], reason: $walletClosed, annotation: s("déduit d'un prochain achat")),
			\selling\Sale::REFUND => \util\FormUi::radioOption($labels[\selling\Sale::REFUND], annotation: s("Enregistrez le remboursement de {value} avec les autres paiements quand il sera effectué, ou rapprochez-le de l'opération bancaire correspondante.", \util\TextUi::money($e['overpaid']))),
			\selling\Sale::GAP => \util\FormUi::radioOption($labels[\selling\Sale::GAP], reason: $e['overpaidGap'] ? '' : self::getGapClosed($e), annotation: self::getGapAccount($e)),
		];

		$h = $form->openAjax((($e instanceof \selling\Sale) ? '/selling/sale' : '/selling/invoice').':doUpdateOverpaid');

			$h .= $form->hidden('id', $e['id']);

			$h .= $form->group(
				content: $form->radios('overpaidAllocation', $values, $e['overpaidAllocation'], [
					'required' => TRUE,
					'callbackRadioAttributes' => fn($option, $value) => (
						($value === \selling\Sale::WALLET and $walletClosed !== '') or
						($value === \selling\Sale::GAP and $e['overpaidGap'] === FALSE)
					) ? ['disabled' => 'disabled'] : []
				])
			);

			$h .= $form->group(
				content: $form->submit(s("Enregistrer"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-overpaid-update',
			title: self::getTitle($e['overpaid']),
			body: $h
		);

	}

	/**
	 * Pourquoi l'écart est grisé, et le lien qui l'ouvre : l'activation de la comptabilité quand l'offre la permet déjà
	 * (le lien de démarrage du menu, base/structure/ui/Menu.u.php), sinon la page de l'offre Gestion (`getOfferUrlEntries`), comme les
	 * autres affiches d'offre. Sans le package des abonnements, aucune offre ne se nomme et le lien se retire.
	 */
	private static function getGapClosed(\selling\Sale|\selling\Invoice $e): string {

		$h = s("Option disponible avec le module de comptabilité");

		if($e['overpaidAccountingSubscribed']) {
			return $h.' <a href="/comptabilite/decouvrir?structure='.$e['structure']['id'].'">'.s("Activer la comptabilité").'</a>';
		}

		$offers = \structure\StructureUi::getObserverEntries('getOfferUrlEntries', $e['structure'], \structure\Structure::SOFTWARE_MANAGEMENT);

		if($offers !== []) {
			$h .= ' <a href="'.encode(first($offers)['url']).'">'.s("Voir les offres").'</a>';
		}

		return $h;

	}

	/**
	 * Le compte où l'écart sera écrit quand l'option est ouverte, tel que l'import le choisira : 758 pour un trop-perçu,
	 * 658 si le compte rendu le dit, et le compte d'attente (471) en partie double au-dessus du seuil de rapprochement.
	 */
	private static function getGapAccount(\selling\Sale|\selling\Invoice $e): string {

		return match($e['overpaidGapAccount']) {
			NULL => '',
			(string)\account\AccountSetting::WAITING_ACCOUNT_SUBCLASS => s("Une écriture en {value} sera créée, à rattacher ensuite au bon compte.", $e['overpaidGapAccount']),
			default => s("Une écriture en {value} sera créée pour gérer cet écart.", $e['overpaidGapAccount']),
		};

	}

	/** Le libellé du bouton et le titre du panneau qu'il ouvre. */
	private static function getTitle(float $overpaid): string {
		return s("Traiter les {value} payés en trop", \util\TextUi::money($overpaid));
	}

	/**
	 * Le récapitulatif du trop-perçu d'une facture, en table seule, et l'avertissement d'un choix défait. Celui d'une vente
	 * prend place dans la table de ses montants (`SaleUi::getSummary()`).
	 */
	public static function getSummary(\selling\Sale|\selling\Invoice $e): string {

		$rows = self::getSummaryRows($e);

		if($rows === '') {
			return '';
		}

		return '<table class="table-unstyled tr-bordered sale-summary">'.$rows.'</table>'.self::getSummaryWarning($e);

	}

	/**
	 * Les lignes du récapitulatif, sous les montants de la pièce : le pourboire avec sa TVA par taux, la cagnotte, ce
	 * qu'il reste à rendre au client ou l'écart.
	 */
	public static function getSummaryRows(\selling\Sale|\selling\Invoice $e): string {

		$e->expects(['overpaidAllocation', 'overpaidAllocationAmount', 'overpaidAccept', 'overpaidTipByVat', 'overpaidRefundLeft']);

		if($e['overpaidAllocation'] === NULL) {
			return '';
		}

		// Rendue en partie, la somme à rendre est ce qu'il en reste ; rendue en entier, elle ne se dit plus à rendre
		$isRefundLeft = ($e['overpaidRefundLeft'] > 0.0);
		$amount = $isRefundLeft ? $e['overpaidRefundLeft'] : (float)$e['overpaidAllocationAmount'];

		$label = match($e['overpaidAllocation']) {
			\selling\Sale::TIP => s("Pourboire"),
			\selling\Sale::WALLET => s("Versé dans la cagnotte"),
			\selling\Sale::REFUND => $isRefundLeft ? s("À rembourser au client") : s("Rendu au client"),
			\selling\Sale::GAP => s("Écart de règlement"),
		};

		if($e['overpaidAccept']) {
			$label .= '  <a href="'.self::getUrl($e).'" class="btn btn-xs btn-outline-primary">'.s("Modifier").'</a>';
		}

		// Dans la table des montants d'une vente, le total reste seul en avant
		$h = '<tr'.($isRefundLeft ? ' class="color-warning"' : '').'>';
			$h .= '<td>'.$label.'</td>';
			$h .= '<td class="sale-summary-value td-min-content">'.\util\TextUi::money($amount).'</td>';
		$h .= '</tr>';

		if(
			$e['overpaidAllocation'] === \selling\Sale::TIP and
			$e['hasVat']
		) {

			$excludingVat = 0.0;

			foreach($e['overpaidTipByVat'] as $tip) {

				$excludingVat += $tip['amountExcludingVat'];

				$h .= '<tr class="color-muted">';
					$h .= '<td class="pl-2">'.s("Dont TVA {value} %", \util\TextUi::number($tip['vatRate'], NULL)).'</td>';
					$h .= '<td class="sale-summary-value td-min-content">'.\util\TextUi::money($tip['vat']).'</td>';
				$h .= '</tr>';

			}

			$h .= '<tr class="color-muted">';
				$h .= '<td class="pl-2">'.s("Dont montant HT").'</td>';
				$h .= '<td class="sale-summary-value td-min-content">'.\util\TextUi::money($excludingVat).'</td>';
			$h .= '</tr>';

		}

		return $h;

	}

	/** Un choix que les règlements ont défait le dit, et figé, ce qu'une écriture à la main reprend. */
	public static function getSummaryWarning(\selling\Sale|\selling\Invoice $e): string {

		$e->expects(['overpaidAllocation', 'overpaidAllocationAmount', 'overpaidFrozen', 'overpaidUndone']);

		if(
			$e['overpaidAllocation'] === NULL or
			$e['overpaidUndone'] === FALSE
		) {
			return '';
		}

		return \main\DesignUi::getCallout('warning', self::getUndone($e, (float)$e['overpaidAllocationAmount']));

	}

	/** Le choix que les règlements ont défait, figé par la comptabilité : ce que la structure reprend à la main. */
	private static function getUndone(\selling\Sale|\selling\Invoice $e, float $amount): string {

		$money = \util\TextUi::money($amount);

		if($e['overpaidAllocation'] === \selling\Sale::TIP) {

			if($e['overpaidAccrual']) {
				return $e['hasVat'] ?
					s("Le trop-perçu n'est plus de {value}. À l'import du remboursement en comptabilité, le compte du client est débité, mais le pourboire et sa TVA restent enregistrés. Passez une écriture à la main qui crédite le compte du client et débite le produit et la TVA du pourboire.", $money) :
					s("Le trop-perçu n'est plus de {value}. À l'import du remboursement en comptabilité, le compte du client est débité, mais le pourboire reste enregistré. Passez une écriture à la main qui crédite le compte du client et débite le produit du pourboire.", $money);
			} else {
				return $e['hasVat'] ?
					s("Le trop-perçu n'est plus de {value}. À l'import du remboursement en comptabilité, la somme remboursée est déduite du pourboire et de sa TVA.", $money) :
					s("Le trop-perçu n'est plus de {value}. À l'import du remboursement en comptabilité, la somme remboursée est déduite du pourboire.", $money);
			}

		}

		return match($e['overpaidAllocation']) {
			\selling\Sale::WALLET => ($e['overpaidRefunded'] > 0.0) ?
				s("Le trop-perçu n'est plus de {value}. La somme remboursée a été retirée de la cagnotte du client.", $money) :
				s("Le trop-perçu n'est plus de {value}. La somme versée reste dans la cagnotte du client et dans votre comptabilité.", $money),
			\selling\Sale::REFUND => s("Le trop-perçu n'est plus de {value}. La somme à rembourser au client reste au compte 419. Annulez-la par une écriture à la main.", $money),
		};

	}

}
?>
