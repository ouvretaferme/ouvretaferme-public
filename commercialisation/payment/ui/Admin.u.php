<?php
namespace payment;

Class AdminUi {

	public function __construct() {
		\Asset::css('payment', 'admin.css');
	}

	public function getSearch(\Search $search, \Collection $cMethod, int $count): string {

		$methods = $cMethod->makeArray(function(Method $eMethod, &$key) {
			$key = $eMethod['fqn'];
			return $eMethod['name'];
		});
		$methods[AdminLib::METHOD_CUSTOM] = s("Moyen personnalisé");

		// Le tri de l'adresse, que `AdminLib::getPayments()` a remplacé quand la liste ne le connait pas
		$sort = GET('sort');
		$url = '/payment/admin/'.($sort === $search->getSort() ? '?'.http_build_query(['sort' => $sort]) : '');

		return \main\AdminUi::getSearch($search, [
			['name' => 'name', 'group' => s("Structure"), 'text' => s("Structure contenant {value}", '{value}'), 'pattern' => \main\AdminUi::TEXT],
			['name' => 'method', 'group' => s("Moyen de paiement"), 'values' => $methods, 'chips' => TRUE],
		], $url, s("Structure, moyen de paiement"), $count);

	}

	public function displayPayments(\Collection $cPayment, int $nPayment, int $page, \Search $search): string {

		if($nPayment === 0) {
			return \main\DesignUi::getBlockEmpty(s("Il n'y a aucun paiement à afficher"));
		}

		$h = '<div class="util-table util-table-hover util-table-stack util-table-stack-md-down util-table-stack-compact util-table-stack-headed util-list-cards util-list-cards-subject-md-up admin-list payment-admin-payments">';

			$h .= '<div class="util-table-head">';
				$h .= '<div class="text-center util-table-stack-table-only">'.$search->linkSort('m1_id', '#', SORT_DESC).'</div>';
				$h .= '<div class="util-table-stack-headed-subject">'.s("Structure").'</div>';
				$h .= '<div class="util-table-stack-table-only">'.s("Client").'</div>';
				$h .= '<div class="util-table-stack-table-only">'.s("Source").'</div>';
				$h .= '<div class="text-end">';
					$h .= s("Montant");
					// En carte, les dates n'ont pas de colonne : leurs tris suivent le montant. Celui du numéro part, il range comme
					// la création, l'ordre d'arrivée de la page
					$h .= '<span class="util-table-stack-card-only"> / '.$search->linkSort('m1_paidAt', s("Payé le")).' / '.$search->linkSort('m1_createdAt', s("Créé le")).'</span>';
				$h .= '</div>';
				$h .= '<div class="util-table-stack-table-only">'.s("Moyen de paiement").'</div>';
				$h .= '<div class="util-table-stack-table-only">'.s("Statut").'</div>';
				$h .= '<div class="util-table-stack-table-only">'.$search->linkSort('m1_paidAt', s("Date de paiement")).'</div>';
				$h .= '<div class="util-table-stack-table-only util-table-edge-end">'.$search->linkSort('m1_createdAt', s("Date de création")).'</div>';
				$h .= '<div class="util-table-stack-card-only"></div>';
			$h .= '</div>';

			foreach($cPayment as $ePayment) {

				$paid = ($ePayment['status'] === Payment::PAID);

				$h .= '<div class="util-table-row util-table-row-open">';

					$h .= '<div class="text-center util-table-stack-table-only">'.$ePayment['id'].'</div>';
					$h .= '<div class="util-list-subject payment-admin-structure"><a href="/structure/admin/?id='.$ePayment['structure']['id'].'" class="util-table-row-name">'.\structure\StructureUi::getAdminName($ePayment['structure']).'</a></div>';

					// Les espaces laissent la carte passer à la ligne entre deux valeurs
					$h .= '<div class="payment-admin-origin">';
						$h .= '<div>'.encode($ePayment['customer']->getName()).'</div> ';
						$h .= '<div class="util-table-stack-muted">'.$this->getSource($ePayment).'</div> ';
						$h .= '<div class="util-table-stack-muted">'.encode($ePayment['methodName']).'</div>';
					$h .= '</div>';

					$h .= '<div class="text-end util-table-stack-action util-table-stack-action-text">';
						if($ePayment['amountIncludingVat'] !== NULL) {
							$h .= \util\TextUi::money($ePayment['amountIncludingVat']);
						}
					$h .= '</div>';

					$h .= '<div class="util-list-state payment-admin-outcome">';
						$h .= '<div'.($paid ? ' class="hide-sm-down"' : '').'><span class="badge '.PaymentTransactionUi::getPaymentStatusTint($ePayment['status']).' badge-dot '.($paid ? 'badge-text-md-down' : 'badge-long').'">'.PaymentUi::p('status')->values[$ePayment['status']].'</span></div>';
						$h .= '<div>';
							if($ePayment['paidAt'] !== NULL) {
								$h .= \util\DateUi::numeric($ePayment['paidAt']);
							}
						$h .= '</div>';
					$h .= '</div>';

					$h .= '<div class="util-table-stack-table-only util-table-edge-end payment-admin-created util-unit">'.\util\DateUi::numeric($ePayment['createdAt'], \util\DateUi::DATE_HOUR_MINUTE).'</div>';
					$h .= '<div class="util-table-stack-action util-table-stack-card-only"><a href="/structure/admin/:get?id='.$ePayment['structure']['id'].'">'.\Asset::icon('chevron-right').'</a></div>';

				$h .= '</div>';

			}

		$h .= '</div>';

		return \main\AdminUi::getBlock($h).\util\TextUi::pagination($page, $nPayment / 100);

	}

	protected function getSource(Payment $ePayment): string {

		return match($ePayment['source']) {
			Payment::SALE => s("Vente n°{value}", $ePayment['sale']['document']),
			Payment::INVOICE => ($ePayment['invoice']['number'] === NULL) ? s("Facture") : s("Facture {value}", encode($ePayment['invoice']['number'])),
			Payment::INVOICING => s("Facture électronique"),
			Payment::WALLET => s("Cagnotte")
		};

	}

}
