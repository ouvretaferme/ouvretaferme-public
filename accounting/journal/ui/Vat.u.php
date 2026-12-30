<?php
namespace journal;

Class VatUi {

	public function __construct() {
		\Asset::css('journal', 'vat.css');
		\Asset::css('company', 'company.css');
	}

	/**
	 * @param array $totals les totaux de chaque compte, mois par mois et sur la période (OperationLib::getVatJournalTotals())
	 */
	public function getTableContainer(
		\structure\Structure $eStructure,
		\Collection $cccOperation,
		array $totals,
		\Search $search = new \Search(),
	): string {

		// L'appelant qui n'a rien à montrer sans recherche rend getEmpty() à la place du tableau
		if($cccOperation->empty() === TRUE) {
			return new JournalUi()->getNoResult();
		}

		$h = '';

		foreach($cccOperation as $accountLabel => $ccOperation) {

			$hasBase = $ccOperation->linearize()->contains(fn(Operation $eOperation) => $eOperation['operation']->notEmpty());

			$h .= '<div class="vat-account-title">';
				$h .= '<div class="label"><span class="badge badge-reference">'.encode((string)$accountLabel).'</span> '.encode($ccOperation->first()->first()['account?']()->fetch($eStructure)['description']).'</div>';
			$h .= '</div>';

			$h .= '<div class="stick-sm">';
				$h .= '<table class="tbody-hover util-table-stack util-list-cards util-list-cards-surface">';

					$h .= '<thead class="thead-sticky">';
						$h .= '<tr class="tr-border-bottom">';
							$h .= '<th>'.$search->linkSort('date', s("Date")).'</th>';
							$h .= '<th>'.$search->linkSort('document', s("Pièce comptable")).'</th>';
							$h .= '<th>'.$search->linkSort('description', s("Libellé")).'</th>';
							$h .= '<th>'.s("Tiers").'</th>';

							if($hasBase) {
								$h .= '<th class="td-min-content text-end rowspaned-center">'.s("Taux TVA").'</th>';
								$h .= '<th class="text-end td-min-content rowspaned-center">'.s("Montant TTC").'</th>';
								$h .= '<th class="text-end td-min-content rowspaned-center">'.s("Montant HT").'</th>';
							}

							$h .= '<th class="text-end td-min-content rowspaned-center">'.s("TVA").'</th>';
						$h .= '</tr>';
					$h .= '</thead>';

					foreach($totals[$accountLabel]['months'] as $month => $monthTotals) {

						foreach($ccOperation[$month] as $eOperation) {
							$h .= '<tbody>'.$this->getLine($eStructure, $eOperation, $hasBase).'</tbody>';
						}

						$label = s("Mois {month}", ['month' => \entry\IntentionUi::of(\util\DateUi::textual($month.'-01', \util\DateUi::MONTH_YEAR))]);

						// Au téléphone, le total d'un seul mois répéterait celui de la période
						$h .= $this->getTotalLine($label, $monthTotals, $hasBase, count($totals[$accountLabel]['months']) === 1 ? 'util-table-stack-table-only' : '');

					}

					$h .= $this->getTotalLine(s("Total de la période"), $totals[$accountLabel]['period'], $hasBase);

				$h .= '</table>';
			$h .= '</div>';

		}

		return $h;

	}

	public function getEmpty(): string {
		return \main\DesignUi::getBlockEmpty(s("Il n'y a aucune écriture de TVA sur cet exercice"));
	}

	/**
	 * Une ligne de TVA, dite par l'écriture qu'elle taxe. Au téléphone, le hors taxe et la TVA disent le TTC : la ligne ne
	 * le montre que s'il ne s'en déduit pas, à la place du tiers. Sans pièce, le tiers reste : lui seul dit alors à qui
	 * demander la facture.
	 */
	private function getLine(\structure\Structure $eStructure, Operation $eOperation, bool $hasBase): string {

		$isTaxed = $eOperation['operation']->notEmpty();
		// Sans écriture d'origine, la TVA n'a ni TTC ni HT à montrer (OperationLib::getVatJournalTotals())
		$eOperationShown = $isTaxed ? $eOperation['operation'] : $eOperation;

		$hasDocument = ($eOperationShown['document'] !== NULL);
		$hasThirdParty = $eOperationShown['thirdParty']->exists();

		// Ce que la carte dit avant le tiers
		$mentions = [];

		if($hasDocument === FALSE) {
			$mentions[] = s("pièce non renseignée");
		}

		if($eOperation['isVatAutoLiquidation']) {
			$mentions[] = s("TVA autoliquidée");
		} else if($eOperation['isVatPartial']) {
			$mentions[] = s("TTC {value}", \util\TextUi::money($eOperation['vatJournal']['amountIncludingVat']));
		}

		$isThirdPartyShown = ($hasThirdParty and ($hasDocument === FALSE or $mentions === []));
		$isDetailShown = ($mentions !== [] or $isThirdPartyShown);

		$document = $hasDocument ?
			'<a href="'.new JournalUi()->getBaseUrl($eStructure, $eOperationShown['financialYear']).'&document='.urlencode($eOperationShown['document']).'">'.encode($eOperationShown['document']).'</a>' :
			'';

		$h = '<tr>';

			$h .= '<td class="util-table-stack-muted'.($isDetailShown ? ' util-table-stack-dot' : '').'">'.\util\DateUi::numeric($eOperationShown['date']).'</td>';

			$h .= '<td class="util-table-stack-table-only"><div class="operation-info">'.($hasDocument ? $document : IncomeBookUi::getDocument($eOperationShown)).'</div></td>';

			$h .= '<td class="td-description util-list-subject">'.self::getDescription($eOperationShown, $document).'</td>';

			$h .= '<td class="'.($isDetailShown ? 'util-table-stack-second-fill util-table-stack-muted' : 'util-table-stack-table-only').'">';
				if($mentions !== []) {
					$h .= '<span class="util-table-stack-card-only">'.implode(' · ', $mentions).($isThirdPartyShown ? ' · ' : '').'</span>';
				}
				$thirdParty = $hasThirdParty ? encode($eOperationShown['thirdParty']['name']) : \util\TextUi::none();
				$h .= $isThirdPartyShown ? $thirdParty : '<span class="util-table-stack-table-only">'.$thirdParty.'</span>';
			$h .= '</td>';

			if($isTaxed) {

				$vatJournal = $eOperation['vatJournal'];
				$vatRate = $eOperation['isVatPartial'] ? $vatJournal['vatRate'] : $eOperationShown['vatRate'];

				$h .= '<td class="td-min-content text-end util-table-stack-table-only">'.$eOperationShown['vatRate'].'</td>';

				$h .= '<td class="text-end td-min-content t-highlight td-vertical-align-top util-table-stack-table-only">'.\util\TextUi::money($vatJournal['amountIncludingVat']).'</td>';

				$h .= '<td class="text-end td-min-content t-highlight td-vertical-align-top util-table-stack-second-end util-table-stack-muted">';
					$h .= '<span class="util-table-stack-card-only">'.s("{value} de", \util\TextUi::pc($vatRate, 2)).' </span>'.\util\TextUi::money($vatJournal['amountExcludingVat']);
				$h .= '</td>';

			} else if($hasBase) {

				// Saisie sans son écriture d'origine, la TVA n'en connaît ni le taux ni la base
				$h .= '<td class="text-end util-table-stack-table-only">'.\util\TextUi::none().'</td>'; // Taux TVA
				$h .= '<td class="text-end t-highlight util-table-stack-table-only">'.\util\TextUi::none().'</td>'; // Montant TTC
				$h .= '<td class="text-end t-highlight util-table-stack-table-only">'.\util\TextUi::none().'</td>'; // Montant HT

			}

			$h .= '<td class="text-end td-min-content t-highlight td-vertical-align-top util-table-stack-action util-table-stack-action-text" data-label="'.s("TVA").'">'.\util\TextUi::money($eOperation['amount']).'</td>';

		$h .= '</tr>';

		return $h;

	}

	/** Le libellé, que la pièce et son lien finissent au téléphone. Un libellé qui la cite déjà à la fin ne la redit pas. */
	private static function getDescription(Operation $eOperation, string $document): string {

		$description = $eOperation['description'];

		if($document === '') {
			return encode($description);
		}

		$start = mb_substr($description, 0, -1 * mb_strlen($eOperation['document']));

		if(str_ends_with($description, $eOperation['document']) and ($start === '' or str_ends_with($start, ' '))) {
			return encode($start).'<span class="util-table-stack-table-only">'.encode($eOperation['document']).'</span><span class="util-table-stack-card-only">'.$document.'</span>';
		}

		return encode($description).'<span class="util-table-stack-card-only"> · '.$document.'</span>';

	}

	private function getTotalLine(string $label, array $totals, bool $hasBase, string $class = ''): string {

		$h = '<tbody>';
			$h .= '<tr class="tr-bold util-table-stack-total '.$class.'">';

				$h .= '<td colspan="2" class="util-table-stack-table-only">'.s("Total TVA").'</td>';
				$h .= '<td class="util-list-subject">'.$label.'</td>';
				$h .= '<td></td>';

				if($hasBase) {
					$h .= '<td></td>';
					$h .= $this->getTotalCell(s("TTC"), $totals['withVat'], 'util-table-stack-below');
					$h .= $this->getTotalCell(s("HT"), $totals['withoutVat'], 'util-table-stack-block');
				}

				$h .= '<td class="text-end t-highlight util-table-stack-action util-table-stack-action-text" data-label="'.s("TVA").'">'.\util\TextUi::money($totals['vat']).'</td>';

			$h .= '</tr>';
		$h .= '</tbody>';

		return $h;

	}

	/** Au téléphone, un total prend une rangée entière, son nom à gauche et son montant sous celui de la TVA. */
	private function getTotalCell(string $label, float $amount, string $class): string {

		$h = '<td class="text-end t-highlight '.$class.'">';
			$h .= '<span class="util-table-stack-table-only">'.\util\TextUi::money($amount).'</span>';
			$h .= '<div class="util-table-stack-card-only flex-justify-space-between"><span class="util-annotation">'.$label.'</span> <span>'.\util\TextUi::money($amount).'</span></div>';
		$h .= '</td>';

		return $h;

	}

}
