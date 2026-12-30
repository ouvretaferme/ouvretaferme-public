<?php
namespace financialYear;

/** La réponse que l'écran d'ouverture demande pour chaque écriture de `OpeningReversalLib::getEntriesToAnswer()`. */
class OpeningReversalUi {

	/** @param array $entries celles de ce journal */
	public function getQuestion(\util\FormUi $form, \journal\JournalCode $eJournalCode, array $entries, FinancialYear $eFinancialYearPrevious, FinancialYear $eFinancialYear): string {

		if($entries === []) {
			return '';
		}

		// Dans un autre onglet, comme le libellé d'une écriture : quitter l'écran perdrait les réponses déjà données
		$h = '<p>'.s("Une écriture provisoire est ou sera abandonnée ou remplacée par une autre, par exemple celle de la facture ou d'un règlement enregistré en charge ou en produit. Elle sera extournée au {value}. Une écriture définitive reste telle quelle. <link>En savoir plus</link>", [
			'value' => \util\DateUi::numeric($eFinancialYear['startDate'], \util\DateUi::DATE),
			'link' => \learning\HelpUi::getLinkOpening(\learning\HelpUi::url('cloture-ouverture').'#section-provisoire-definitive', blank: TRUE),
		]).'</p>';
		$h .= $this->getTable($form, $entries, $eFinancialYearPrevious);

		return \main\DesignUi::getAccentCard('todo', NULL, p("Que devient cette écriture ?", "Que deviennent ces écritures ?", count($entries)), $h, attributes: ['data-reversal-journal' => $eJournalCode['id']]);

	}

	/** Aucune réponse n'est cochée d'avance : extourner à tort ne compte rien, garder à tort compte deux fois, et rien ne le signale ensuite. */
	private function getTable(\util\FormUi $form, array $entries, FinancialYear $eFinancialYearPrevious): string {

		$answers = [
			0 => s("Provisoire"),
			1 => s("Définitive"),
		];

		$h = '<table class="util-table-stack financial-year-reversal">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Date").'</th>';
					$h .= '<th>'.s("Pièce").'</th>';
					$h .= '<th>'.s("Libellé").'</th>';
					$h .= '<th class="text-end">'.s("Montant").'</th>';
					foreach($answers as $label) {
						$h .= '<th class="text-center">'.$label.'</th>';
					}
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				foreach($entries as $hash => ['eOperation' => $eOperation, 'amount' => $amount]) {

					$name = 'kept['.$hash.']';

					$h .= '<tr>';
						$h .= '<td data-label="'.s("Date").'">'.\util\DateUi::numeric($eOperation['date'], \util\DateUi::DATE).'</td>';
						$h .= '<td class="td-min-content" data-label="'.s("Pièce").'">'.encode($eOperation['document'] ?? '').'</td>';
						// Le refus se lit sous le libellé : les deux réponses ont chacune leur cellule, et il paraîtrait dans les deux
						$h .= '<td data-label="'.s("Libellé").'" data-wrapper="'.$name.'"><a href="'.\proof\ProofUi::urlOperationGroup($eFinancialYearPrevious, $hash).'" target="_blank">'.encode($eOperation['description']).'</a></td>';
						$h .= '<td class="text-end util-table-stack-block" data-label="'.s("Montant").'">'.\util\TextUi::money($amount).'</td>';
						foreach($answers as $value => $label) {
							$h .= '<td class="text-center util-table-stack-answer financial-year-reversal-answer">';
								$h .= '<label class="financial-year-reversal-choice">'.$form->inputRadio($name, $value).' <span class="util-table-stack-card-only">'.$label.'</span></label>';
							$h .= '</td>';
						}
					$h .= '</tr>';

				}

			$h .= '</tbody>';

		$h .= '</table>';

		return $h;

	}

}
