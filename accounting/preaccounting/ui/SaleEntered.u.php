<?php
namespace preaccounting;

class SaleEnteredUi {

	/**
	 * Le point de clôture des ventes importées que la structure avait peut-être déjà enregistrées, tel que
	 * ClosingLib::getChecks() le pose. Le geste dépend de la TVA de l'écriture saisie : une liste par geste, chacune sous son
	 * explication.
	 */
	public function listForClosing(array $sales, bool $acceptCheck): string {

		$salesByExplanation = [];

		foreach([
			SaleEnteredLib::GESTURE_DELETE, SaleEnteredLib::GESTURE_DELETE_PAYMENT, SaleEnteredLib::GESTURE_ASK,
			SaleEnteredLib::GESTURE_KEEP, SaleEnteredLib::GESTURE_KEEP_FROZEN, SaleEnteredLib::GESTURE_KEEP_PAYMENT, NULL,
		] as $gesture) {

			foreach($sales as $sale) {
				if($sale['gesture'] === $gesture) {
					$salesByExplanation[$this->getExplanationKey($sale)][] = $sale;
				}
			}

		}

		$h = '';

		foreach(array_values($salesByExplanation) as $position => $salesExplained) {
			$h .= '<div'.($position > 0 ? ' class="mt-3"' : '').'>';
				$h .= $this->getExplanation($salesExplained);
				$h .= $this->getTable($salesExplained);
			$h .= '</div>';
		}

		if($acceptCheck) {
			$h .= '<p class="mt-3">'.p("Si la vente n'est pas un doublon, cliquez sur «&nbsp;J'ai vérifié&nbsp;».", "Si les ventes encore dans la liste ne sont pas des doublons, cliquez sur «&nbsp;J'ai vérifié&nbsp;».", count($sales)).'</p>';
		}

		return $h;

	}

	/** Les ventes d'une même explication : le même geste, au même point et au même mois d'import, ou le même empêchement. */
	private function getExplanationKey(array $sale): string {

		return match($sale['gesture']) {
			NULL => match($sale['case']) {
				SaleEnteredLib::CASE_BANKED_TWICE, SaleEnteredLib::CASE_MEANS, SaleEnteredLib::CASE_VAT_AMOUNT, SaleEnteredLib::CASE_VAT_MONTH => $sale['case'],
				default => 'none',
			},
			SaleEnteredLib::GESTURE_KEEP_PAYMENT => $sale['gesture'].($this->isPaymentIgnored($sale) ? 'Ignored' : substr($sale['ePayment']['paidAt'], 0, 7)),
			SaleEnteredLib::GESTURE_DELETE_PAYMENT => $sale['gesture'].substr($sale['ePayment']['cashflow']['date'], 0, 7),
			// Une seule écriture pour plusieurs ventes : elle se supprime pour toutes ou pour aucune
			SaleEnteredLib::GESTURE_DELETE, SaleEnteredLib::GESTURE_ASK => $sale['gesture'].($sale['groupSize'] === NULL ? '' : $sale['eOperationEntered']['hash']),
			default => $sale['gesture'],
		};

	}

	private function isPaymentIgnored(array $sale): bool {
		return ($sale['ePayment']->notEmpty() and $sale['ePayment']['accountingIgnoredAt'] !== NULL);
	}

	private function getExplanation(array $sales): string {

		$gesture = $sales[0]['gesture'];
		$count = count($sales);

		$compare = p("Ouvrez les deux écritures comptables et vérifiez qu'il s'agit de la même vente.", "Pour chaque vente, ouvrez les deux écritures comptables et vérifiez qu'il s'agit de la même vente.", $count);

		if($gesture === NULL) {
			return '<p>'.$compare.'</p><p>'.$this->getObstacle($sales[0]['case'], $count).'</p>';
		}

		if($gesture === SaleEnteredLib::GESTURE_KEEP_PAYMENT) {
			return $this->getPaymentSteps($sales, $compare);
		}

		if($gesture === SaleEnteredLib::GESTURE_DELETE_PAYMENT) {

			$dates = array_unique(array_map(fn(array $sale) => \util\DateUi::numeric($sale['ePayment']['cashflow']['date']), $sales));

			$h = '<p>'.$compare.'</p>';
			$h .= '<p>'.s("Si oui, suivez ces deux étapes.").'</p>';
			$h .= '<ol>';
				$h .= '<li>'.p("Supprimez l'écriture comptable enregistrée manuellement.", "Supprimez les écritures comptables enregistrées manuellement.", $count).'</li>';
				$h .= '<li>'.p("À l'<link>import des ventes</link>, importez le règlement du {date}.", "À l'<link>import des ventes</link>, importez les règlements du {date}.", $count, [
					'link' => '<a href="'.ImportUi::url(\structure\Structure::getConnected(), substr($sales[0]['ePayment']['cashflow']['date'], 0, 7)).$this->getYearParameter($sales[0]).'">',
					'date' => implode(', ', $dates),
				]).'</li>';
			$h .= '</ol>';

			return $h;

		}

		$h = '';

		if($gesture === SaleEnteredLib::GESTURE_KEEP) {
			$h .= '<p>'.p("La TVA de l'écriture comptable enregistrée manuellement est déjà déclarée. Gardez cette écriture, même en cas de doublon.", "La TVA des écritures comptables enregistrées manuellement est déjà déclarée. Gardez ces écritures, même en cas de doublon.", $count).'</p>';
		}

		if($gesture === SaleEnteredLib::GESTURE_KEEP_FROZEN) {
			$h .= '<p>'.p("L'écriture comptable enregistrée manuellement ne peut plus être supprimée.", "Les écritures comptables enregistrées manuellement ne peuvent plus être supprimées.", $count).'</p>';
		}

		$isGroup = ($sales[0]['groupSize'] !== NULL);

		$h .= '<ol>';
			$h .= '<li>'.$compare.'</li>';
			$h .= '<li>';
				$h .= match($gesture) {
					SaleEnteredLib::GESTURE_DELETE => $isGroup ? s("Si toutes ces ventes sont en double, supprimez l'écriture comptable enregistrée manuellement.") : s("Si oui, supprimez l'écriture comptable enregistrée manuellement."),
					SaleEnteredLib::GESTURE_ASK => $isGroup ? s("Si toutes ces ventes sont en double, regardez si la TVA de l'écriture comptable enregistrée manuellement est dans une déclaration déjà envoyée.") : s("Si oui, regardez si la TVA de l'écriture comptable enregistrée manuellement est dans une déclaration déjà envoyée."),
					SaleEnteredLib::GESTURE_KEEP => s("Si oui, enregistrez l'écriture comptable qui annule l'écriture importée, avec le taux et le montant de TVA indiqués. La ligne de TVA est ajoutée automatiquement."),
					SaleEnteredLib::GESTURE_KEEP_FROZEN => s("Si oui, gardez l'écriture enregistrée manuellement et enregistrez l'écriture comptable qui annule l'écriture importée, avec le taux et le montant de TVA indiqués. La ligne de TVA est ajoutée automatiquement."),
				};

				if($gesture === SaleEnteredLib::GESTURE_ASK) {
					$h .= '<ul>';
						$h .= '<li>'.s("Si elle n'y est pas, supprimez cette écriture.").'</li>';
						$h .= '<li>'.s("Si elle y est, gardez cette écriture et enregistrez l'écriture comptable qui annule l'écriture importée, avec le taux et le montant de TVA indiqués. La ligne de TVA est ajoutée automatiquement.").'</li>';
					$h .= '</ul>';
				}

			$h .= '</li>';

			if($isGroup and in_array($gesture, [SaleEnteredLib::GESTURE_DELETE, SaleEnteredLib::GESTURE_ASK], TRUE)) {
				$h .= '<li>'.s("Sinon, ne supprimez aucune de ces écritures comptables, un paiement ou sa TVA pourraient manquer dans vos comptes. Aucune correction n'est proposée pour ce cas, qui reste dans la liste sans bloquer la clôture.").'</li>';
			}

		$h .= '</ol>';

		return $h;

	}

	/** Ce qui empêche de donner un geste, et ce qu'il ne faut pas faire. */
	private function getObstacle(string $case, int $count): string {

		return match($case) {
			SaleEnteredLib::CASE_BANKED_TWICE => p("Si oui, le même paiement est présent deux fois dans vos opérations bancaires. Ne supprimez aucune des deux écritures comptables. Aucune correction n'est proposée pour ce cas, qui reste dans la liste sans bloquer la clôture.", "Si oui, le même paiement est présent deux fois dans vos opérations bancaires. Ne supprimez aucune de ces écritures comptables. Aucune correction n'est proposée pour ce cas, qui reste dans la liste sans bloquer la clôture.", $count),
			SaleEnteredLib::CASE_MEANS => p("Le paiement est enregistré en banque dans une écriture et en caisse dans l'autre. Vérifiez comment la vente a été payée. S'il y a eu deux paiements, ce n'est pas un doublon. S'il n'y a eu qu'un paiement, la vente est comptée deux fois. Ne supprimez aucune des deux écritures comptables. Aucune correction n'est proposée pour ce cas, qui reste dans la liste sans bloquer la clôture.", "Le paiement est enregistré en banque dans une écriture et en caisse dans l'autre. Vérifiez comment la vente a été payée. S'il y a eu deux paiements, ce n'est pas un doublon. S'il n'y a eu qu'un paiement, la vente est comptée deux fois. Ne supprimez aucune de ces écritures comptables. Aucune correction n'est proposée pour ce cas, qui reste dans la liste sans bloquer la clôture.", $count),
			SaleEnteredLib::CASE_VAT_AMOUNT => p("Si oui, la vente est comptée deux fois, avec deux montants de TVA différents. Ne supprimez aucune des deux écritures comptables, le paiement ou sa TVA pourraient manquer dans vos comptes. Aucune correction n'est proposée pour ce cas, qui reste dans la liste sans bloquer la clôture.", "Si oui, la vente est comptée deux fois, avec deux montants de TVA différents. Ne supprimez aucune de ces écritures comptables, un paiement ou sa TVA pourraient manquer dans vos comptes. Aucune correction n'est proposée pour ce cas, qui reste dans la liste sans bloquer la clôture.", $count),
			SaleEnteredLib::CASE_VAT_MONTH => p("Si oui, la vente et sa TVA sont comptées deux fois. Ne supprimez aucune des deux écritures comptables, le paiement ou sa TVA pourraient manquer dans vos comptes. Aucune correction n'est proposée pour ce cas, qui reste dans la liste sans bloquer la clôture.", "Si oui, la vente et sa TVA sont comptées deux fois. Ne supprimez aucune de ces écritures comptables, un paiement ou sa TVA pourraient manquer dans vos comptes. Aucune correction n'est proposée pour ce cas, qui reste dans la liste sans bloquer la clôture.", $count),
			default => p("Si oui, la vente est comptée deux fois. Ne supprimez aucune des deux écritures comptables, le paiement ou sa TVA pourraient manquer dans vos comptes. Aucune correction n'est proposée pour ce cas, qui reste dans la liste sans bloquer la clôture.", "Si oui, la vente est comptée deux fois. Ne supprimez aucune de ces écritures comptables, un paiement ou sa TVA pourraient manquer dans vos comptes. Aucune correction n'est proposée pour ce cas, qui reste dans la liste sans bloquer la clôture.", $count),
		};

	}

	/** L'écriture d'abord : un règlement ignoré ne dit plus, à lui seul, que sa TVA est dans l'écriture saisie. */
	private function getPaymentSteps(array $sales, string $compare): string {

		$count = count($sales);
		$linesProduct = array_values(array_filter($sales[0]['reversal'], fn(array $line) => $line['vatRule'] !== NULL));
		$link = '<a href="'.$this->getCreateUrl($sales[0], $count === 1).'">';

		if($count === 1 and count($linesProduct) === 1) {
			$enter = s("<link>Saisissez</link> l'écriture ci-dessous, qui annule l'écriture importée. Elle est datée du jour du paiement. Choisissez un taux de TVA de 0&nbsp;% et la règle «&nbsp;Hors champ d'application de la TVA&nbsp;» sur la ligne du compte n°{class}.", ['link' => $link, 'class' => encode($linesProduct[0]['eAccount']['class'])]);
		} else {
			$enter = p("<link>Saisissez</link> l'écriture ci-dessous, qui annule l'écriture importée. Elle est datée du jour du paiement. Choisissez un taux de TVA de 0&nbsp;% et la règle «&nbsp;Hors champ d'application de la TVA&nbsp;» sur les lignes de vente.", "<link>Saisissez</link> les écritures ci-dessous, qui annulent les écritures importées. Elles sont datées du jour du paiement. Choisissez un taux de TVA de 0&nbsp;% et la règle «&nbsp;Hors champ d'application de la TVA&nbsp;» sur les lignes de vente.", $count, ['link' => $link]);
		}

		if($this->isPaymentIgnored($sales[0])) {
			return '<p>'.$compare.'</p><p>'.p("Si oui, gardez l'écriture comptable enregistrée manuellement.", "Si oui, gardez les écritures comptables enregistrées manuellement.", $count).' '.$enter.'</p>';
		}

		$dates = array_unique(array_map(fn(array $sale) => \util\DateUi::numeric($sale['ePayment']['paidAt']), $sales));

		$h = '<p>'.$compare.'</p>';
		$h .= '<p>'.p("Si oui, gardez l'écriture comptable enregistrée manuellement et suivez ces deux étapes.", "Si oui, gardez les écritures comptables enregistrées manuellement et suivez ces deux étapes.", $count).'</p>';
		$h .= '<ol>';
			$h .= '<li>'.$enter.'</li>';
			$month = substr($sales[0]['ePayment']['paidAt'], 0, 7);
			$values = [
				'link' => '<a href="'.PreaccountingUi::getPendingUrl(\structure\Structure::getConnected(), $month).$this->getYearParameter($sales[0]).'">',
				'from' => $this->getMonthAfter($month),
				'date' => implode(', ', $dates),
			];
			$h .= '<li>';
				$h .= $this->isMonthOver($month) ?
					p("À l'<link>import des ventes</link>, cliquez sur «&nbsp;Ignorer ce règlement&nbsp;» pour le règlement du {date}.", "À l'<link>import des ventes</link>, cliquez sur «&nbsp;Ignorer ce règlement&nbsp;» pour les règlements du {date}.", $count, $values) :
					p("À partir du {from}, à l'import des ventes, cliquez sur «&nbsp;Ignorer ce règlement&nbsp;» pour le règlement du {date}.", "À partir du {from}, à l'import des ventes, cliquez sur «&nbsp;Ignorer ce règlement&nbsp;» pour les règlements du {date}.", $count, $values);
			$h .= '</li>';
		$h .= '</ol>';

		return $h;

	}

	/** Le formulaire de saisie dans l'exercice de l'écriture enregistrée, à la date du paiement quand il n'y a qu'une écriture à saisir. */
	private function getCreateUrl(array $sale, bool $hasDate): string {

		$url = \structure\StructureUi::urlConnected('/journal/operation:create').$this->getYearParameter($sale);

		return $hasDate ? $url.'&date='.$sale['ePayment']['paidAt'] : $url;

	}

	/** Un règlement n'est à ignorer qu'une fois son mois fini : jusque-là, la page des règlements à traiter n'existe pas. */
	private function isMonthOver(string $month): bool {
		return ($month < \Clock::month());
	}

	private function getMonthAfter(string $month): string {
		return \util\DateUi::numeric(date('Y-m-d', strtotime($month.'-01 + 1 month')));
	}

	/** Sans lui, une page s'ouvre sur l'exercice regardé en dernier. */
	private function getYearParameter(array $sale): string {
		return '&financialYear='.$sale['eOperationEntered']['financialYear']['id'];
	}

	private function getTable(array $sales): string {

		$h = '<table class="tr-hover util-table-stack util-table-stack-inset">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Vente").'</th>';
					$h .= '<th>'.s("Écritures comptables à comparer").'</th>';
					$h .= '<th class="text-end">'.s("Montant").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				foreach($sales as $sale) {

					$details = array_filter([
						$sale['eCustomer']->empty() ? NULL : encode($sale['eCustomer']['name']),
						$this->getReason($sale['reason']),
					]);

					$h .= '<tr>';
						$h .= '<td class="util-list-subject">';
							$h .= $this->getName($sale['eDocument']);
							$h .= '<div class="util-annotation">'.implode(', ', $details).'</div>';
						$h .= '</td>';
						$h .= '<td class="util-table-stack-block">';
							$h .= '<div>';
								$h .= '<a href="'.\journal\OperationUi::url($sale['eOperationEntered']).'">'.($sale['isFec'] ?
									s("Écriture du {value} reprise de votre fichier FEC", \util\DateUi::numeric($sale['eOperationEntered']['date'])) :
									s("Écriture du {value} enregistrée manuellement", \util\DateUi::numeric($sale['eOperationEntered']['date']))).'</a>';
								if($sale['isUnpaid']) {
									$h .= '<div class="util-annotation">'.s("sans le paiement").'</div>';
								}
								// Celle d'une écriture de plusieurs ventes ne se compare pas à une seule
								if($sale['groupSize'] === NULL) {
									$h .= $this->getVat($sale, $sale['vatEntered']);
								}
							$h .= '</div>';
							$h .= '<div>';
								$h .= '<a href="'.\journal\OperationUi::url($sale['eOperationImported']).'">'.s("Écriture du {value} importée", \util\DateUi::numeric($sale['eOperationImported']['date'])).'</a>';
								if($sale['isUnpaid'] and $sale['isImportPaid']) {
									$h .= '<div class="util-annotation">'.s("avec le paiement").'</div>';
								}
								$h .= $this->getVat($sale, $sale['vatImported']);
							$h .= '</div>';
						$h .= '</td>';
						$h .= '<td class="text-end t-highlight util-table-stack-action util-table-stack-action-text">'.\util\TextUi::money($sale['amount']).'</td>';
					$h .= '</tr>';

					if($sale['reversal'] !== []) {
						$h .= '<tr><td colspan="3" class="util-table-stack-block">'.$this->getReversal($sale).'</td></tr>';
					}

				}

			$h .= '</tbody>';

		$h .= '</table>';

		return $h;

	}

	/** La TVA d'une des deux écritures, quand c'est elle qui empêche de donner un geste. */
	private function getVat(array $sale, array $vat): string {

		if(in_array($sale['case'], [SaleEnteredLib::CASE_VAT_AMOUNT, SaleEnteredLib::CASE_VAT_MONTH], TRUE) === FALSE) {
			return '';
		}

		$amount = \util\TextUi::money($vat['amount']);

		if($vat['rates'] === []) {
			$text = s("{value} de TVA", $amount);
		} else {
			$text = s("{amount} de TVA à {rates}", [
				'amount' => $amount,
				'rates' => implode(', ', array_map(fn(float $rate) => s("{value} %", \util\TextUi::number($rate, NULL)), $vat['rates'])),
			]);
		}

		return '<div class="util-annotation">'.$text.'</div>';

	}

	/** Le numéro de la vente, tel que la liste des ventes, celle des factures ou la facturation électronique le donne. */
	private function getName(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $eDocument): string {

		if($eDocument instanceof \selling\Sale) {
			return \selling\SaleUi::getName($eDocument);
		} else if($eDocument instanceof \selling\Invoice) {
			return \selling\InvoiceUi::getName($eDocument);
		} else {
			return \invoicing\InvoicingUi::getName($eDocument);
		}

	}

	private function getReason(string $reason): string {

		return match($reason) {
			SaleEnteredLib::REASON_BANK => s("même opération bancaire"),
			SaleEnteredLib::REASON_NUMBER_CUSTOMER => s("même numéro et même client"),
			SaleEnteredLib::REASON_NUMBER => s("même numéro et même montant"),
			SaleEnteredLib::REASON_CUSTOMER => s("même client et même montant"),
			SaleEnteredLib::REASON_DAY => s("même jour et même montant"),
			SaleEnteredLib::REASON_GROUPED => s("même jour, dans une écriture de plusieurs ventes"),
			SaleEnteredLib::REASON_PAYMENT => s("même montant, écriture datée du jour du paiement"),
		};

	}

	/** La pièce et le tiers de l'écriture importée, que celle qui l'annule reprend. */
	private function getPaymentReferences(array $sale): array {

		$eOperation = $sale['eOperationImported'];
		$eThirdParty = $eOperation['thirdParty']->empty() ? $sale['eCustomer'] : $eOperation['thirdParty'];

		return array_filter([
			($eOperation['document'] === NULL) ? NULL : s("Pièce comptable {value}", encode($eOperation['document'])),
			$eThirdParty->empty() ? NULL : s("tiers {value}", encode($eThirdParty['name'])),
		]);

	}

	/** L'écriture à enregistrer pour annuler celle de l'import, à la date de celle-ci ou du paiement : une ligne par compte de vente et par taux. */
	private function getReversal(array $sale): string {

		$isPayment = ($sale['gesture'] === SaleEnteredLib::GESTURE_KEEP_PAYMENT);
		$date = \util\DateUi::numeric($isPayment ? $sale['ePayment']['paidAt'] : $sale['eOperationImported']['date']);

		$title = match($sale['gesture']) {
			SaleEnteredLib::GESTURE_ASK => s("Si la TVA est déjà déclarée, écriture à enregistrer à la date du {value}", $date),
			SaleEnteredLib::GESTURE_KEEP, SaleEnteredLib::GESTURE_KEEP_FROZEN, SaleEnteredLib::GESTURE_KEEP_PAYMENT => s("Écriture du {value} qui annule l'écriture importée", $date),
		};

		$h = '<div class="util-stack util-stack-xs">';

		$h .= '<div>';
			$h .= '<b>'.$title.'</b>';
			if($isPayment) {
				$h .= '<div class="util-annotation">'.implode(', ', $this->getPaymentReferences($sale)).'</div>';
			}
		$h .= '</div>';

		$h .= '<table class="util-table-stack financial-year-reconciliation-operations mb-0">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Compte").'</th>';
					if($isPayment) {
						$h .= '<th>'.s("Règle de TVA").'</th>';
					} else {
						$h .= '<th>'.s("Taux de TVA").'</th>';
						$h .= '<th class="text-end">'.s("Montant de TVA").'</th>';
					}
					$h .= '<th class="text-end">'.s("Débit").'</th>';
					$h .= '<th class="text-end">'.s("Crédit").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				foreach($sale['reversal'] as $line) {

					$isDebit = ($line['type'] === \journal\Operation::DEBIT);

					$h .= '<tr>';
						$h .= '<td class="util-list-subject">'.s("n°{class} {description}", ['class' => encode($line['eAccount']['class']), 'description' => encode($line['eAccount']['description'])]).'</td>';
						if($isPayment) {
							$h .= '<td>'.(($line['vatRule'] === \journal\Operation::VAT_HC) ? s("Hors champ d'application de la TVA") : '').'</td>';
						} else {
							$h .= '<td>';
								if($isDebit and $line['vatRate'] > 0.0) {
									$h .= '<span class="util-table-stack-card-only">'.s("TVA").' </span>'.s("{value} %", \util\TextUi::number($line['vatRate'], NULL));
								}
							$h .= '</td>';
							$h .= '<td class="text-end" data-label="'.s("Montant de TVA").'">'.(($isDebit and $line['vatRate'] > 0.0) ? \util\TextUi::money($line['vat']) : '').'</td>';
						}
						$h .= '<td class="text-end financial-year-reconciliation-amount" data-label="'.s("Débit").'">'.($isDebit ? ($isPayment ? \util\TextUi::money($line['amount']) : s("{value} HT", \util\TextUi::money($line['amount']))) : '').'</td>';
						$h .= '<td class="text-end financial-year-reconciliation-amount" data-label="'.s("Crédit").'">'.($isDebit ? '' : \util\TextUi::money($line['amount'])).'</td>';
					$h .= '</tr>';

				}

			$h .= '</tbody>';

		$h .= '</table>';

		if($sale['gesture'] === SaleEnteredLib::GESTURE_KEEP and $sale['isDeclaredTwice']) {
			$h .= '<div>'.s("S'il s'agit de la même vente, sa TVA est déclarée deux fois. Une fois l'écriture enregistrée, le trop déclaré est retiré automatiquement de votre prochaine déclaration.").'</div>';
		}

		$h .= '</div>';

		return $h;

	}

}
?>
