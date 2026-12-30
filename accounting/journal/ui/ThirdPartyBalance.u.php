<?php
namespace journal;

/**
 * L'écran des comptes de tiers (bout 21 de l'étude de l'engagement), arbitré sur sa planche :
 * deux onglets, Clients et Fournisseurs, deux lectures par onglet, « Soldes » d'abord puis
 * « Ancienneté », et une recherche en champ unique.
 *
 * Le grand livre des tiers (lot C, planche « engagement-grand-livre-tiers ») est
 * une troisième lecture du même écran, mais il se range sous le grand livre et non sous les balances
 * (arbitrage du 09/10/2026, sur le rangement par document des logiciels comptables) : il a son entrée
 * de menu, ses pages voisines et pas d'onglet, le côté se choisissant dans les pages.
 *
 * Le nom d'un tiers ouvre ses écritures, sur le modèle du grand livre avec l'échéance et la lettre en
 * plus (demande du 20/09/2026, pour les fournisseurs qui n'ont pas de fiche ailleurs). La
 * pièce d'une écriture née d'une vente ou d'une facture mène à ce document, et la vue d'un client
 * mène à ses factures côté vente, là où se font les relances.
 */
class ThirdPartyBalanceUi {

	const PAGE_BALANCE = 'balance';
	const PAGE_THIRD_PARTY = 'thirdParty';
	const PAGE_BOOK = 'book';

	public static function url(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear = new \financialYear\FinancialYear()): string {
		// urlJournal() ne retombe sur l'exercice affiché que pour NULL : un exercice vide y mènerait hors exercice.
		return \structure\StructureUi::urlJournal($eStructure, $eFinancialYear->empty() ? NULL : $eFinancialYear).'/comptes-de-tiers';
	}

	/**
	 * Les pages voisines des deux écrans que l'entrée « Balances » du menu réunit : elles mènent de
	 * l'un à l'autre, comme sur les comptes bancaires ou les cahiers de caisse.
	 */
	public static function getPages(\structure\Structure $eStructure, string $selected): array {

		return [
			[
				'url' => \structure\StructureUi::urlJournal($eStructure).'/balance',
				'label' => s("La balance"),
				'selected' => ($selected === self::PAGE_BALANCE),
			],
			[
				'url' => self::url($eStructure),
				'label' => s("Les comptes de tiers"),
				'selected' => ($selected === self::PAGE_THIRD_PARTY),
			],
		];

	}

	/**
	 * Les pages voisines de l'entrée « Grand livre » du menu : le grand livre général, puis celui de
	 * chaque côté (`$selected` vaut `PAGE_BOOK` ou le côté).
	 */
	public static function getBookPages(\structure\Structure $eStructure, string $selected): array {

		return [
			[
				'url' => \structure\StructureUi::urlJournal($eStructure).'/grand-livre',
				'label' => s("Le grand livre"),
				'selected' => ($selected === self::PAGE_BOOK),
			],
			[
				'url' => self::urlFiltered($eStructure, ThirdPartyBalanceLib::CUSTOMER, ThirdPartyBalanceLib::VIEW_BOOK, []),
				'label' => s("Le grand livre des clients"),
				'selected' => ($selected === ThirdPartyBalanceLib::CUSTOMER),
			],
			[
				'url' => self::urlFiltered($eStructure, ThirdPartyBalanceLib::SUPPLIER, ThirdPartyBalanceLib::VIEW_BOOK, []),
				'label' => s("Le grand livre des fournisseurs"),
				'selected' => ($selected === ThirdPartyBalanceLib::SUPPLIER),
			],
		];

	}

	/** Le PDF imprime l'onglet et la lecture ouverts, avec ce que la recherche a posé (arbitrage du 09/10/2026). */
	public function getTitle(\structure\Structure $eStructure, string $side, string $view, array $filters, bool $hasContent, string $search = ''): string {

		if($view === ThirdPartyBalanceLib::VIEW_BOOK) {

			$title = match($side) {
				ThirdPartyBalanceLib::CUSTOMER => s("Le grand livre des clients"),
				ThirdPartyBalanceLib::SUPPLIER => s("Le grand livre des fournisseurs"),
			};

			$pages = self::getBookPages($eStructure, $side);

		} else {
			$title = s("Les comptes de tiers");
			$pages = self::getPages($eStructure, self::PAGE_THIRD_PARTY);
		}

		return \main\DesignUi::getPageHeader(
			$title.\financialYear\FinancialYearUi::getAccrualBeta(),
			context: \structure\StructureUi::getSelectedFinancialYear($eStructure),
			pages: new \main\DesignUi()->getPages($pages),
			tools: $hasContent ? $this->getPdf($eStructure, $side, $view, $filters) : '',
			search: $search
		);

	}

	/**
	 * Le titre du PDF, le côté d'abord (arbitrage du 09/10/2026) : « Grand-livre des clients, écritures
	 * non lettrées au 31/12/2025 ». La date d'arrêté ne s'écrit pas quand c'est la fin de l'exercice,
	 * comme au grand livre (`BookUi::getPdfTitle()`), sauf au grand livre sans les écritures lettrées,
	 * qui ne se lit qu'à une date. « Provisoire » tant que l'exercice est ouvert.
	 */
	public static function getPdfTitle(\financialYear\FinancialYear $eFinancialYear, string $side, string $view, string $date, bool $withLettered, array $row): string {

		$isTemporary = ($eFinancialYear->isClosed() === FALSE);

		if($row !== []) {

			if($row['name'] === NULL) {
				$accounts = encode(implode(', ', $row['accounts']));
				$title = $isTemporary ? s("Grand-livre provisoire du compte {value}", $accounts) : s("Grand-livre du compte {value}", $accounts);
			} else {
				$name = encode($row['name']);
				$title = $isTemporary ? s("Grand-livre provisoire du tiers {value}", $name) : s("Grand-livre du tiers {value}", $name);
			}

		} else {

			$title = match($view) {
				ThirdPartyBalanceLib::VIEW_BALANCE => match($side) {
					ThirdPartyBalanceLib::CUSTOMER => $isTemporary ? s("Balance provisoire des clients") : s("Balance des clients"),
					ThirdPartyBalanceLib::SUPPLIER => $isTemporary ? s("Balance provisoire des fournisseurs") : s("Balance des fournisseurs"),
				},
				ThirdPartyBalanceLib::VIEW_AGED => match($side) {
					ThirdPartyBalanceLib::CUSTOMER => $isTemporary ? s("Balance âgée provisoire des clients") : s("Balance âgée des clients"),
					ThirdPartyBalanceLib::SUPPLIER => $isTemporary ? s("Balance âgée provisoire des fournisseurs") : s("Balance âgée des fournisseurs"),
				},
				ThirdPartyBalanceLib::VIEW_BOOK => match($side) {
					ThirdPartyBalanceLib::CUSTOMER => $isTemporary ? s("Grand-livre provisoire des clients") : s("Grand-livre des clients"),
					ThirdPartyBalanceLib::SUPPLIER => $isTemporary ? s("Grand-livre provisoire des fournisseurs") : s("Grand-livre des fournisseurs"),
				},
			};

		}

		$values = ['title' => $title, 'date' => \util\DateUi::numeric($date)];

		if($view === ThirdPartyBalanceLib::VIEW_BOOK and $withLettered === FALSE) {
			return s("{title}, écritures non lettrées au {date}", $values);
		}

		return ($date === $eFinancialYear['endDate']) ? $title : s("{title} au {date}", $values);

	}

	/**
	 * Le bouton PDF, sur le modèle du grand livre : le document se génère à la volée, et ses filtres
	 * voyagent dans son type jusqu'à la page qui le rend (`\overview\PdfLib::generateDocument()`).
	 */
	protected function getPdf(\structure\Structure $eStructure, string $side, string $view, array $filters): string {

		$type = \financialYear\DocumentLib::THIRD_PARTY.'&'.http_build_query(['side' => $side, 'view' => $view] + $filters);

		return new \financialYear\DocumentUi()->getPdfButton($eStructure['eFinancialYear'], $type);

	}

	/**
	 * Le titre de la vue d'un tiers : son nom, le retour à la liste d'où l'on vient, et ses factures
	 * côté vente s'il y est client. Ouvrir les factures n'est pas une création : le bouton est en
	 * contour.
	 */
	public function getThirdPartyTitle(\structure\Structure $eStructure, string $side, string $view, array $filters, array $row, \Collection $cCustomer, string $search): string {

		$filtersBack = array_intersect_key($filters, ['date' => NULL]);

		if($row['eThirdParty']->notEmpty() and $cCustomer->offsetExists($row['eThirdParty']['id'])) {
			$tools = '<a href="'.\selling\CustomerUi::url($cCustomer[$row['eThirdParty']['id']]).'?tab=invoices" class="btn btn-outline-secondary">'.\Asset::icon('receipt').' '.s("Factures de vente").'</a> ';
		} else {
			$tools = '';
		}

		// Le PDF d'un tiers est son grand livre, quelle que soit la lecture d'où l'on vient.
		$tools .= $this->getPdf($eStructure, $side, ThirdPartyBalanceLib::VIEW_BOOK, ['thirdParty' => $row['key']] + $filters);

		return \main\DesignUi::getPageHeader(
			self::getRowName($row).\financialYear\FinancialYearUi::getAccrualBeta(),
			context: \structure\StructureUi::getSelectedFinancialYear($eStructure),
			back: self::urlFiltered($eStructure, $side, $view, $filtersBack),
			tools: $tools,
			search: $search
		);

	}

	/**
	 * Les onglets et les sous-onglets des deux lectures des balances sont des liens : chaque lecture a
	 * son adresse, et passer de l'une à l'autre garde ce que la recherche a posé. Le grand livre des
	 * tiers n'en a pas, son côté se choisit dans ses pages voisines.
	 */
	public function getTabs(\structure\Structure $eStructure, string $side, string $view, array $filters): string {

		$sides = [
			ThirdPartyBalanceLib::CUSTOMER => s("Clients"),
			ThirdPartyBalanceLib::SUPPLIER => s("Fournisseurs"),
		];

		$views = [
			ThirdPartyBalanceLib::VIEW_BALANCE => s("Soldes"),
			ThirdPartyBalanceLib::VIEW_AGED => s("Ancienneté"),
		];

		// Les tiers soldés ne se lisent que dans les soldes : tant qu'ils sont affichés, l'ancienneté
		// ne se propose pas, plutôt que d'y mener en perdant ce que la recherche a posé.
		if(array_key_exists('settled', $filters)) {
			unset($views[ThirdPartyBalanceLib::VIEW_AGED]);
		}

		$tabs = '';

		foreach($sides as $sideCurrent => $label) {

			$tabs .= '<a href="'.self::urlFiltered($eStructure, $sideCurrent, $view, $filters).'" class="tab-item '.($sideCurrent === $side ? 'selected' : '').'">';
				$tabs .= '<div class="text-center">';
					$tabs .= $label;
					$tabs .= '<br /><small><span style="font-weight: lighter" class="opacity-75">('.implode(', ', ThirdPartyBalanceLib::ACCOUNT_CLASSES[$sideCurrent]).')</span></small>';
				$tabs .= '</div>';
			$tabs .= '</a>';

		}

		$panels = '';

		// Une lecture seule ne se choisit pas : sa rangée ne s'affiche pas.
		if(count($views) > 1) {

			$panels .= '<div class="tab-panel selected">';
				$panels .= '<div class="tabs">';
					$panels .= '<div class="tabs-item tabs-sub">';

						foreach($views as $viewCurrent => $label) {
							$panels .= '<a href="'.self::urlFiltered($eStructure, $side, $viewCurrent, $filters).'" class="tab-item '.($viewCurrent === $view ? 'selected' : '').'">'.$label.'</a>';
						}

					$panels .= '</div>';
				$panels .= '</div>';
			$panels .= '</div>';

		}

		return \main\DesignUi::getPageTabs($tabs, panels: $panels);

	}

	/**
	 * La recherche : un champ unique où l'on désigne un tiers, une date d'arrêté, et selon l'écran
	 * l'affichage des tiers soldés ou des écritures lettrées. En navigation et non en local, parce
	 * qu'une date d'arrêté change les montants eux-mêmes : la page recalcule.
	 *
	 * Désigner un tiers ouvre ses écritures. Il se pose en jeton bien que le titre le nomme : retirer
	 * le jeton ramène à la liste sans perdre la date d'arrêté ni les autres critères posés, là où le
	 * retour du titre ne garde que la date.
	 */
	public function getOmnibox(
		\structure\Structure $eStructure,
		string $side,
		string $view,
		array $rowsAll,
		array $situationChoices,
		?string $key,
		bool $hasSettled,
		bool $hasLettered,
		array $filters,
		int $count
	): string {

		// Le côté et la lecture sont l'écran, pas des critères : ils restent dans l'adresse de la liste.
		return \main\OmniboxUi::getFromSearch(
			new \Search(['thirdParty' => $key] + $filters),
			self::getSearchFields($rowsAll, $situationChoices, $hasSettled, $hasLettered, $filters),
			self::urlFiltered($eStructure, $side, $view, []),
			placeholder: s("Tiers, date d'arrêté..."),
			count: ($key === NULL) ? s("{value} tiers", $count) : p("{value} écriture", "{value} écritures", $count)
		);

	}

	/**
	 * L'ordre est celui du déroulant. Un tiers se trouve en tapant son nom ; l'arrêté, les tiers soldés et les
	 * écritures lettrées ne se devinent pas, ils passent donc devant une famille qui peut compter des centaines
	 * d'entrées et dont le composant ne montre que les premières.
	 */
	public static function getSearchFields(array $rowsAll, array $situationChoices, bool $hasSettled, bool $hasLettered, array $filters): array {

		$fields = [];

		if($hasSettled) {
			$fields[] = [
				'name' => 'settled',
				'group' => s("Tiers soldés"),
				'values' => ['1' => s("Afficher les tiers soldés")],
				'tokens' => ['1' => s("Avec les tiers soldés")],
			];
		}

		if($hasLettered) {
			$fields[] = [
				'name' => 'lettered',
				'group' => s("Écritures lettrées"),
				'values' => ['1' => s("Afficher les écritures lettrées")],
				'tokens' => ['1' => s("Avec les écritures lettrées")],
			];
		}

		$dates = [];

		foreach($situationChoices as $date) {
			$dates[$date] = \util\DateUi::numeric($date);
		}

		// Une date d'arrêté posée à la main dans l'adresse est admise par la page : son jeton doit
		// pouvoir se nommer même si elle n'est pas une fin de mois.
		if(array_key_exists('date', $filters)) {
			$dates[$filters['date']] ??= \util\DateUi::numeric($filters['date']);
		}

		$fields[] = [
			'name' => 'date',
			'group' => s("Arrêté au"),
			'values' => $dates,
			'tokens' => array_map(fn(string $date) => s("Au {value}", $date), $dates),
		];

		$thirdParties = [];
		$thirdPartiesToken = [];

		foreach($rowsAll as $row) {
			$thirdParties[$row['key']] = ($row['name'] === NULL) ? implode(', ', $row['accounts']) : $row['name'].' '.implode(', ', $row['accounts']);
			$thirdPartiesToken[$row['key']] = $row['name'] ?? implode(', ', $row['accounts']);
		}

		$fields[] = [
			'name' => 'thirdParty',
			'group' => s("Tiers"),
			'values' => $thirdParties,
			'tokens' => $thirdPartiesToken,
		];

		return $fields;

	}

	public function getList(
		\structure\Structure $eStructure,
		string $side,
		string $view,
		string $situationDate,
		array $rows,
		array $rowsAll,
		array $books,
		array $totals,
		array $filters
	): string {

		if($rowsAll === []) {

			return \main\DesignUi::getBlockEmpty(match($side) {
				ThirdPartyBalanceLib::CUSTOMER => s("Aucune écriture sur les comptes clients au {value}", \util\DateUi::numeric($situationDate)),
				ThirdPartyBalanceLib::SUPPLIER => s("Aucune écriture sur les comptes fournisseurs au {value}", \util\DateUi::numeric($situationDate)),
			});

		}

		if($view === ThirdPartyBalanceLib::VIEW_BOOK) {
			return $this->getBook($eStructure, $side, $situationDate, $rowsAll, $books, $totals, $filters);
		}

		if($rows === []) {

			// Le constat et le geste qui en sort tiennent dans le même bloc : sans lui, l'écran est une impasse.
			// Les tiers soldés ne se lisent que dans les soldes : depuis l'ancienneté, le geste y mène.
			return \main\DesignUi::getBlockEmpty(
				match($side) {
					ThirdPartyBalanceLib::CUSTOMER => s("Tous les clients sont soldés au {value}", \util\DateUi::numeric($situationDate)),
					ThirdPartyBalanceLib::SUPPLIER => s("Tous les fournisseurs sont soldés au {value}", \util\DateUi::numeric($situationDate)),
				},
				buttons: '<a href="'.self::urlFiltered($eStructure, $side, ThirdPartyBalanceLib::VIEW_BALANCE, $filters + ['settled' => '1']).'" class="btn btn-primary">'.s("Afficher les tiers soldés").'</a>'
			);

		}

		return match($view) {
			ThirdPartyBalanceLib::VIEW_BALANCE => $this->getBalance($eStructure, $side, $situationDate, $rows, $totals, $filters),
			ThirdPartyBalanceLib::VIEW_AGED => $this->getAged($eStructure, $side, $situationDate, $rows, $totals, $filters),
		};

	}

	/**
	 * Les mouvements et le solde de chaque tiers, colonne pour colonne comme la balance générale. Le
	 * sens du solde se lit à sa colonne au bureau, et devant le montant au téléphone, qui n'a plus de colonnes.
	 */
	protected function getBalance(\structure\Structure $eStructure, string $side, string $situationDate, array $rows, array $totals, array $filters): string {

		$h = '<div class="stick-sm">';

			$h .= '<table class="tr-hover util-table-stack util-table-stack-bands util-table-stack-headed util-list-cards util-list-cards-surface">';

				$h .= '<thead class="thead-sticky">';
					$h .= '<tr class="util-table-stack-table-only">';
						$h .= '<th rowspan="2" class="td-vertical-align-middle">'.s("Tiers").'</th>';
						$h .= '<th rowspan="2" class="td-vertical-align-middle">'.s("Compte").'</th>';
						$h .= '<th colspan="2" class="text-center">'.s("Totaux").'</th>';
						$h .= '<th colspan="2" class="text-center">'.s("Soldes au {value}", \util\DateUi::numeric($situationDate)).'</th>';
					$h .= '</tr>';
					// La carte ne garde que le dernier rang de la tête : les deux noms qu'elle montre s'y lisent, le bureau les tient au-dessus.
					$h .= '<tr>';
						$h .= '<th class="util-table-stack-headed-subject util-table-stack-card-only">'.s("Tiers").'</th>';
						$h .= '<th class="util-table-stack-card-only">'.s("Soldes au {value}", \util\DateUi::numeric($situationDate)).'</th>';
						$h .= '<th class="text-end util-table-stack-table-only">'.s("Débit").'</th>';
						$h .= '<th class="text-end util-table-stack-table-only">'.s("Crédit").'</th>';
						$h .= '<th class="text-end util-table-stack-table-only">'.s("Débit").'</th>';
						$h .= '<th class="text-end util-table-stack-table-only">'.s("Crédit").'</th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

					foreach($rows as $row) {

						[$balanceDebit, $balanceCredit] = self::getBalanceAmounts($row);

						$h .= '<tr>';
							$h .= '<td class="util-list-subject">'.$this->getName($eStructure, $side, ThirdPartyBalanceLib::VIEW_BALANCE, $filters, $row).'</td>';
							$h .= '<td>'.$this->getAccounts($eStructure, $row).'</td>';
							// De 576 à 767 px, la seconde rangée de la carte a la place des mouvements ; plus étroite, elle ne garde que le compte.
							$h .= '<td class="text-end t-highlight hide-xs-down util-table-stack-muted util-table-stack-dot" data-label="'.s("débit").'">'.\util\TextUi::money($row['debit']).'</td>';
							$h .= '<td class="text-end t-highlight hide-xs-down util-table-stack-muted" data-label="'.s("crédit").'">'.\util\TextUi::money($row['credit']).'</td>';
							// Un tiers soldé écrit son zéro au débit, sans être débiteur.
							$h .= '<td class="text-end t-highlight util-table-stack-action util-table-stack-action-text"'.($row['balance'] === 0.0 ? '' : ' data-label="'.s("débiteur").'"').'>'.$balanceDebit.'</td>';
							$h .= '<td class="text-end t-highlight util-table-stack-action util-table-stack-action-text" data-label="'.s("créditeur").'">'.$balanceCredit.'</td>';
						$h .= '</tr>';

					}

					// La carte ne montre que les soldes qui ont un montant, le créditeur sous le débiteur quand il y a les deux, puis les mouvements.
					$hasDebit = ($totals['balanceDebit'] !== 0.0);
					$hasCredit = ($totals['balanceCredit'] !== 0.0);

					$h .= '<tr class="tr-bold util-table-stack-total">';
						$h .= '<td class="util-list-subject">'.s("Total").'</td>';
						$h .= '<td></td>';
						$h .= '<td class="text-end t-highlight util-table-stack-action util-table-stack-action-text util-table-stack-below" data-label="'.s("débit").'">'.\util\TextUi::money($totals['debit']).'</td>';
						$h .= '<td class="text-end t-highlight util-table-stack-action util-table-stack-action-text util-table-stack-below" data-label="'.s("crédit").'">'.\util\TextUi::money($totals['credit']).'</td>';
						$h .= '<td class="text-end t-highlight '.(($hasDebit or $hasCredit === FALSE) ? 'util-table-stack-action util-table-stack-action-text' : 'util-table-stack-table-only').'"'.($hasDebit ? ' data-label="'.s("débiteur").'"' : '').'>'.\util\TextUi::money($totals['balanceDebit']).'</td>';
						$h .= '<td class="text-end t-highlight '.($hasCredit ? 'util-table-stack-action util-table-stack-action-text'.($hasDebit ? ' util-table-stack-block' : '') : 'util-table-stack-table-only').'" data-label="'.s("créditeur").'">'.\util\TextUi::money($totals['balanceCredit']).'</td>';
					$h .= '</tr>';

				$h .= '</tbody>';

			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce qui reste dû par tranche de retard. Au téléphone, chaque tranche se nomme devant son montant sous le nom du
	 * tiers, et une tranche vide ne se lit pas.
	 */
	protected function getAged(\structure\Structure $eStructure, string $side, string $situationDate, array $rows, array $totals, array $filters): string {

		$ages = [
			s("Non échu"),
			s("1 à 30 j"),
			s("31 à 60 j"),
			s("61 à 90 j"),
			s("Plus de 90 j"),
		];

		$reverse = match($side) {
			ThirdPartyBalanceLib::CUSTOMER => s("Solde créditeur"),
			ThirdPartyBalanceLib::SUPPLIER => s("Solde débiteur"),
		};

		$h = '<div class="stick-sm">';

			$h .= '<table class="tr-hover util-table-stack util-table-stack-bands util-table-stack-headed util-list-cards util-list-cards-surface util-list-cards-value-regular">';

				$h .= '<thead class="thead-sticky">';
					$h .= '<tr>';
						$h .= '<th class="util-table-stack-headed-subject">'.s("Tiers").'</th>';
						$h .= '<th class="util-table-stack-table-only">'.s("Compte").'</th>';
						foreach($ages as $age) {
							$h .= '<th class="text-end util-table-stack-table-only">'.$age.'</th>';
						}
						$h .= '<th class="text-end">'.s("Solde au {value}", \util\DateUi::numeric($situationDate)).'</th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

					foreach($rows as $row) {

						$h .= '<tr>';
							$h .= '<td class="util-list-subject">';
								$h .= $this->getName($eStructure, $side, ThirdPartyBalanceLib::VIEW_AGED, $filters, $row);
								if($row['balance'] < 0) {
									$h .= ' <span class="badge badge-neutral util-table-stack-table-only">'.$reverse.'</span>';
								}
							$h .= '</td>';
							$h .= '<td'.(array_any($row['ages'], fn(float $value) => $value !== 0.0) ? ' class="util-table-stack-dot"' : '').'>'.$this->getAccounts($eStructure, $row).'</td>';
							$h .= $this->getAges($side, $row['ages'], $row['balance']);
							$h .= '<td class="text-end t-highlight util-table-stack-action util-table-stack-action-text" data-label="'.self::getSense($side, $row['balance']).'"><b>'.self::getSensedAmount($row['balance']).'</b></td>';
						$h .= '</tr>';

					}

					$h .= '<tr class="tr-bold util-table-stack-total">';
						$h .= '<td class="util-list-subject">'.s("Total").'</td>';
						$h .= '<td></td>';
						$h .= $this->getAges($side, $totals['ages'], $totals['balance']);
						$h .= '<td class="text-end t-highlight util-table-stack-action util-table-stack-action-text" data-label="'.self::getSense($side, $totals['balance']).'">'.self::getSensedAmount($totals['balance']).'</td>';
					$h .= '</tr>';

				$h .= '</tbody>';

			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	/** Les tranches de retard d'un rang : la carte écarte celles qui sont vides et sépare les autres par un point. */
	protected function getAges(string $side, array $values, float $balance): string {

		$labels = [
			s("non échu"),
			s("1 à 30 j"),
			s("31 à 60 j"),
			s("61 à 90 j"),
			s("plus de 90 j"),
		];

		$positionLast = array_key_last(array_filter($values, fn(float $value) => $value !== 0.0));

		$h = '';

		foreach($values as $position => $value) {

			if($value === 0.0) {
				$class = ' util-table-stack-table-only';
			} else {
				$class = ($position === $positionLast) ? '' : ' util-table-stack-dot';
			}

			// Sans signe au téléphone, une tranche du sens contraire à celui du solde doit dire le sien, comme chaque tranche d'un solde nul.
			$sense = self::getSense($side, $value);
			$label = ($sense === '' or $sense === self::getSense($side, $balance)) ? $labels[$position] : s("{age}, {sense}", ['age' => $labels[$position], 'sense' => $sense]);

			$h .= '<td class="text-end'.$class.'" data-label="'.$label.'">'.self::getSensedAmount($value).'</td>';

		}

		return $h;

	}

	/** Le mot qui dit au téléphone le sens d'un solde, positif quand il va dans le sens normal de son côté. */
	protected static function getSense(string $side, float $balance): string {

		if($balance === 0.0) {
			return '';
		}

		$isNormal = ($balance > 0);

		return match($side) {
			ThirdPartyBalanceLib::CUSTOMER => $isNormal ? s("débiteur") : s("créditeur"),
			ThirdPartyBalanceLib::SUPPLIER => $isNormal ? s("créditeur") : s("débiteur"),
		};

	}

	/** Un solde, signé au bureau. Au téléphone, `getSense()` dit son sens devant lui : le signe moins y dirait le contraire. */
	protected static function getSensedAmount(float $balance): string {

		if($balance >= 0) {
			return \util\TextUi::money($balance);
		}

		return '<span class="util-table-stack-table-only">'.\util\TextUi::money($balance).'</span><span class="util-table-stack-card-only">'.\util\TextUi::money(-1 * $balance).'</span>';

	}

	/**
	 * Le nom ouvre les écritures du tiers, à la même date d'arrêté, et avec les écritures lettrées
	 * quand le grand livre les montre. Un compte sans fiche s'ouvre aussi, c'est le seul moyen de lire
	 * ce qu'il porte.
	 */
	protected function getName(\structure\Structure $eStructure, string $side, string $view, array $filters, array $row): string {

		$filtersThirdParty = ['thirdParty' => $row['key']] + array_intersect_key($filters, ['date' => NULL, 'lettered' => NULL]);

		return '<a href="'.self::urlFiltered($eStructure, $side, $view, $filtersThirdParty).'">'.self::getRowName($row).'</a>';

	}

	/**
	 * Le point de clôture des tiers anciens (bout 38), tel que ClosingLib::getChecks() le pose : les lignes
	 * que ThirdPartyBalanceLib::getOverdue() a rendues et le seuil en jours. Chaque ligne mène à
	 * l'ancienneté de son tiers, du côté où il se trouve et arrêtée au dernier jour de l'exercice, la date
	 * où la clôture l'a lu : arrêté au jour même, l'onglet rangerait ses lignes dans d'autres tranches que
	 * celles que le point annonce.
	 */
	public function listOverdueForClosing(\structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear, array $check): string {

		$h = '<div class="mt-1">';

			$h .= '<table class="tr-even tr-hover">';

				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th>'.s("Tiers").'</th>';
						$h .= '<th></th>';
						$h .= '<th>'.s("Numéro de compte").'</th>';
						$h .= '<th class="text-end">'.s("Solde").'</th>';
						$h .= '<th class="text-end">'.s("Plus de {value} jours", $check['overdueDays']).'</th>';
						$h .= '<th></th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

				foreach($check['overdueThirdParties'] as $row) {

					$url = self::urlFiltered($eStructure, $row['side'], ThirdPartyBalanceLib::VIEW_AGED, ['thirdParty' => $row['key'], 'date' => $eFinancialYear['endDate']]);

					$h .= '<tr>';
						$h .= '<td>'.self::getRowName($row).'</td>';
						$h .= '<td>'.self::getSideName($row['side']).'</td>';
						$h .= '<td>'.encode(implode(', ', $row['accounts'])).'</td>';
						$h .= '<td class="text-end">'.\util\TextUi::money($row['balance']).'</td>';
						$h .= '<td class="text-end t-highlight">'.\util\TextUi::money($row['overdue']).'</td>';
						$h .= '<td class="text-center td-min-content"><a class="btn btn-xs btn-outline-primary" href="'.$url.'">'.s("Voir").'</a></td>';
					$h .= '</tr>';

				}

				$h .= '</tbody>';

			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le point de clôture des sommes d'un exercice précédent encore dues, tel que ClosingLib::getChecks() le pose. Une
	 * ligne par somme et non par tiers : chacune a son écriture, donc sa date et sa pièce à rapprocher d'un paiement.
	 */
	public function listPreviousForClosing(array $check): string {

		$h = '<table class="tr-hover util-table-stack">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Tiers").'</th>';
					$h .= '<th></th>';
					$h .= '<th>'.s("Numéro de compte").'</th>';
					$h .= '<th class="text-end">'.s("Reste dû").'</th>';
					$h .= '<th></th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				foreach($check['previousThirdParties'] as $row) {

					$details = array_filter([
						\util\DateUi::numeric($row['eOperation']['date']),
						self::getDocumentUnsaid($row['eOperation']),
						$row['eOperation']['description'],
					], fn(?string $detail) => ($detail ?? '') !== '');

					$h .= '<tr>';
						$h .= '<td class="util-list-subject">';
							$h .= self::getRowName($row);
							$h .= '<div class="util-annotation">'.encode(implode(' · ', $details)).'</div>';
						$h .= '</td>';
						$h .= '<td class="util-table-stack-muted">'.self::getSideName($row['side']).'</td>';
						$h .= '<td class="util-table-stack-muted" data-label="'.s("Numéro de compte").'">'.encode(implode(', ', $row['accounts'])).'</td>';
						$h .= '<td class="text-end t-highlight util-table-stack-action util-table-stack-action-text" data-label="'.s("Reste dû").'">'.\util\TextUi::money($row['total']).'</td>';
						$h .= '<td class="text-center td-min-content util-table-stack-block"><a class="btn btn-xs btn-outline-primary" href="'.OperationUi::url($row['eOperation']).'">'.s("Voir").'</a></td>';
					$h .= '</tr>';

				}

			$h .= '</tbody>';

		$h .= '</table>';

		return $h;

	}

	/** La pièce d'une écriture, NULL quand son libellé la cite déjà en entier : « Facture 2012 » ne cite pas la pièce « 12 ». */
	protected static function getDocumentUnsaid(Operation $eOperation): ?string {

		if(
			$eOperation['document'] !== NULL and
			preg_match('/(?<![\p{L}\d])'.preg_quote($eOperation['document'], '/').'(?![\p{L}\d])/iu', $eOperation['description']) === 1
		) {
			return NULL;
		}

		return $eOperation['document'];

	}

	protected static function getSideName(string $side): string {

		return match($side) {
			ThirdPartyBalanceLib::CUSTOMER => s("Client"),
			ThirdPartyBalanceLib::SUPPLIER => s("Fournisseur"),
		};

	}

	/** Le nom d'un tiers, que les PDF reprennent : un compte sans fiche se nomme par son numéro. */
	public static function getRowName(array $row): string {

		if($row['name'] === NULL) {
			return s("Compte {value}", encode(implode(', ', $row['accounts'])));
		}

		return encode($row['name']);

	}

	/**
	 * Les écritures d'un tiers, sur le modèle du grand livre : l'échéance en plus, le tiers en moins.
	 * La pièce d'une écriture née d'un document mène à ce document, les autres au livre journal comme
	 * au grand livre.
	 *
	 * La colonne « Lettre » n'existe qu'avec les écritures lettrées, ou dès qu'une écriture ouverte porte
	 * la lettre d'un groupe partiel : sans elles, aucune ligne affichée n'en porte. `$canLetter`
	 * (bout 22) pose les cases du lettrage manuel sur les écritures ouvertes et fait de chaque lettre un
	 * menu qui délettre ; sans lui la lettre reste un repère. La case d'une écriture d'un groupe partiel
	 * coche tout son groupe (`data-lettering`).
	 */
	public function getOperations(\structure\Structure $eStructure, string $side, string $view, string $situationDate, array $filters, array $row, array $book, bool $canLetter): string {

		$withLettering = (array_key_exists('lettered', $filters) or $book['hasPartial']);
		$columnsLettering = $withLettering ? 1 : 0;

		// Un tiers dont tout est lettré n'a rien à cocher : la colonne des cases et la barre s'effacent.
		$withBoxes = ($canLetter and $book['hasOpen']);

		if($book['count'] === 0) {

			// Un tiers ne figure dans la liste que par ses écritures : un livre vide ici n'a que des lignes lettrées.
			$filtersLettered = ['thirdParty' => $row['key']] + $filters + ['lettered' => '1'];

			return \main\DesignUi::getBlockEmpty(
				s("Toutes les écritures de ce tiers sont lettrées au {value}", \util\DateUi::numeric($situationDate)),
				buttons: '<a href="'.self::urlFiltered($eStructure, $side, $view, $filtersLettered).'" class="btn btn-primary">'.s("Afficher les écritures lettrées").'</a>'
			);

		}

		if($withBoxes) {
			\Asset::css('journal', 'thirdPartyBalance.css');
			\Asset::js('journal', 'thirdPartyBalance.js');
		}

		$form = new \util\FormUi();

		$posts = 'post-side="'.$side.'" post-view="'.$view.'" post-third-party="'.encode($row['key']).'"';

		$h = '<div class="stick-sm">';

			$h .= '<table class="tr-hover util-table-stack util-table-stack-bands util-list-cards util-list-cards-surface"'.($withBoxes ? ' id="journal-third-party-lettering" data-batch="#batch-lettering" onrender="JournalThirdPartyLettering.update()"' : '').'>';

				$h .= '<thead class="thead-sticky">';
					$h .= $this->getHeadLine($withLettering, $withBoxes);
				$h .= '</thead>';

				$h .= '<tbody'.($withBoxes ? ' '.\main\DesignUi::getListPress() : '').'>';

					foreach($book['accounts'] as $account) {

						if($withBoxes) {

							$box = '';

							if($account['hasOpen']) {
								$box .= '<label class="util-list-press-all">';
									$box .= $form->inputCheckbox(NULL, '1', [
										'class' => 'batch-all',
										'data-account' => $account['accountLabel'],
										'oninput' => 'JournalThirdPartyLettering.changeAccount(this)',
									]);
								$box .= '</label>';
							}

						} else {
							$box = NULL;
						}

						$h .= $this->getTitleLine($this->getAccountTitle($account), $columnsLettering, $box);

						foreach($account['lines'] as $line) {

							if($withBoxes) {

								$box = '';

								// La lettre portée par la ligne décide, et non celle que la date d'arrêté laisse voir.
								if($line['eOperation']['letteredAt'] === NULL) {
									$box .= '<label>';
										$box .= $form->inputCheckbox('batch[]', $line['eOperation']['id'], [
											'data-batch' => 'accept-letter',
											'data-batch-amount' => $line['amount'],
											'data-account' => $account['accountLabel'],
											'data-lettering' => $line['eOperation']['lettering'] ?? '',
											'oninput' => 'JournalThirdPartyLettering.changeLine(this)',
										]);
									$box .= '</label>';
								}

							} else {
								$box = NULL;
							}

							$h .= $this->getLine($eStructure, $side, $line, $book, $withLettering, $posts, $canLetter, $box);

						}

					}

					$h .= $this->getTotalLine($this->getBalanceLabel($book), '', $book, $columnsLettering, $withBoxes, 'tr-bold');

				$h .= '</tbody>';

			$h .= '</table>';

		$h .= '</div>';

		if($withBoxes) {
			$h .= $this->getBatch($eStructure, $posts);
		}

		return $h;

	}

	/**
	 * Le grand livre des tiers (lot C) : la vue d'un tiers étendue à tous ceux du côté, sans les cases
	 * du lettrage, qui se fait tiers par tiers. Un bloc par tiers, ouvert par son nom, qui mène à sa
	 * vue, et fermé par son solde, puis le total du côté. Les tiers sans fiche passent devant, dans
	 * l'ordre de la liste.
	 *
	 * Un tiers qui porte plusieurs comptes (401 et 404) les reprend un par un, chacun avec son solde
	 * progressif, comme dans sa vue.
	 */
	protected function getBook(\structure\Structure $eStructure, string $side, string $situationDate, array $rowsAll, array $books, array $totals, array $filters): string {

		if($books === []) {

			// Un tiers ne figure dans la liste que par ses écritures : sans livre affiché, il n'y a que des lignes lettrées.
			return \main\DesignUi::getBlockEmpty(
				match($side) {
					ThirdPartyBalanceLib::CUSTOMER => s("Toutes les écritures des clients sont lettrées au {value}", \util\DateUi::numeric($situationDate)),
					ThirdPartyBalanceLib::SUPPLIER => s("Toutes les écritures des fournisseurs sont lettrées au {value}", \util\DateUi::numeric($situationDate)),
				},
				buttons: '<a href="'.self::urlFiltered($eStructure, $side, ThirdPartyBalanceLib::VIEW_BOOK, $filters + ['lettered' => '1']).'" class="btn btn-primary">'.s("Afficher les écritures lettrées").'</a>'
			);

		}

		$withLettering = (array_key_exists('lettered', $filters) or array_any($books, fn(array $book) => $book['hasPartial']));
		$columnsLettering = $withLettering ? 1 : 0;

		$h = '<div class="stick-sm">';

			$h .= '<table class="tr-hover util-table-stack util-table-stack-bands util-list-cards util-list-cards-surface">';

				$h .= '<thead class="thead-sticky">';
					$h .= $this->getHeadLine($withLettering, FALSE);
				$h .= '</thead>';

				$h .= '<tbody>';

					foreach($books as $key => $book) {

						$row = $rowsAll[$key];

						$title = $this->getName($eStructure, $side, ThirdPartyBalanceLib::VIEW_BOOK, $filters, $row);

						if($row['name'] !== NULL) {
							$title .= ' '.implode(' ', array_map($this->getAccountBadge(...), $row['accounts']));
						}

						$h .= $this->getTitleLine($title, $columnsLettering, NULL);

						foreach($book['accounts'] as $account) {

							if(count($book['accounts']) > 1) {
								$h .= $this->getTitleLine($this->getAccountTitle($account), $columnsLettering, NULL);
							}

							foreach($account['lines'] as $line) {
								$h .= $this->getLine($eStructure, $side, $line, $book, $withLettering, '', FALSE, NULL);
							}

						}

						$h .= $this->getTotalLine($this->getBalanceLabel($book), '', $book, $columnsLettering, FALSE, 'tr-bold');

					}

					$label = match($side) {
						ThirdPartyBalanceLib::CUSTOMER => s("Total des clients"),
						ThirdPartyBalanceLib::SUPPLIER => s("Total des fournisseurs"),
					};

					// En capitales dans le tableau, comme le total général du bilan : il se distingue des soldes de chaque tiers, en gras eux
					// aussi. Au téléphone, il s'écrit comme le total des soldes.
					$label = '<span class="util-table-stack-table-only text-upper">'.$label.'</span><span class="util-table-stack-card-only">'.$label.'</span>';

					$h .= $this->getTotalLine($label, self::getSense($side, $totals['balance']), $totals, $columnsLettering, FALSE, 'tr-bold');

				$h .= '</tbody>';

			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	/** L'intitulé des colonnes des écritures, que la vue d'un tiers et le grand livre des tiers partagent. */
	protected function getHeadLine(bool $withLettering, bool $withBoxes): string {

		$h = '<tr>';
			if($withBoxes) {
				$h .= '<th class="td-min-content"></th>';
			}
			$h .= '<th>'.s("Date").'</th>';
			$h .= '<th>'.s("Pièce").'</th>';
			$h .= '<th>'.s("Description").'</th>';
			$h .= '<th>'.s("Échéance").'</th>';
			if($withLettering) {
				$h .= '<th>'.s("Lettre").'</th>';
			}
			$h .= '<th class="text-end">'.s("Débit (D)").'</th>';
			$h .= '<th class="text-end">'.s("Crédit (C)").'</th>';
			$h .= '<th class="text-end">'.s("Solde progressif").'</th>';
			$h .= '<th class="td-min-content"></th>';
		$h .= '</tr>';

		return $h;

	}

	protected function getAccountBadge(string $accountLabel): string {
		return '<span class="badge badge-reference">'.encode($accountLabel).'</span>';
	}

	protected function getAccountTitle(array $account): string {

		$badge = $this->getAccountBadge($account['accountLabel']);

		return ($account['name'] === NULL) ? $badge : $badge.' '.encode($account['name']);

	}

	/** Un intertitre. `$box` est le contenu de la cellule des cases, NULL quand la table n'en a pas. */
	protected function getTitleLine(string $title, int $columnsLettering, ?string $box): string {

		// La case qui coche le compte a besoin, au téléphone, que les autres cellules de son rang se disent.
		$class = (($box ?? '') === '') ? '' : ' util-list-press-title';

		$h = '<tr class="tr-title">';
			if($box !== NULL) {
				$h .= '<td class="td-min-content td-checkbox batch-checkbox'.($box === '' ? ' util-table-stack-table-only' : '').'">'.$box.'</td>';
			}
			$h .= '<td class="util-table-stack-table-only'.$class.'"></td>';
			$h .= '<td colspan="'.(3 + $columnsLettering).'" class="'.trim($class).'">'.$title.'</td>';
			$h .= '<td class="t-highlight util-table-stack-table-only'.$class.'"></td>';
			$h .= '<td class="t-highlight util-table-stack-table-only'.$class.'"></td>';
			$h .= '<td class="t-highlight util-table-stack-table-only'.$class.'"></td>';
			$h .= '<td class="util-table-stack-table-only'.$class.'"></td>';
		$h .= '</tr>';

		return $h;

	}

	/**
	 * Une écriture. `$box` est le contenu de la cellule des cases, NULL quand la table n'en a pas. Au téléphone, la date,
	 * la pièce, l'échéance et la lettre se suivent sous le libellé, séparées par un point, puis le solde progressif.
	 */
	protected function getLine(\structure\Structure $eStructure, string $side, array $line, array $book, bool $withLettering, string $posts, bool $canLetter, ?string $box): string {

		$eOperation = $line['eOperation'];

		$hasDocument = ($eOperation['document'] !== NULL);
		// Une écriture peut reprendre le numéro de sa pièce pour libellé : le téléphone, qui les range l'un sous l'autre, ne l'écrit qu'une fois.
		$isSameDocument = ($hasDocument and $eOperation['document'] === $eOperation['description']);
		$hasDueDate = ($line['dueDate'] !== NULL);
		$hasLettering = ($line['lettering'] !== NULL);

		$dot = fn(bool $isFollowed) => $isFollowed ? ' util-table-stack-dot' : '';

		$actions = $this->getActions($eStructure, $line);
		$sense = self::getSense($side, $line['balance']);

		$classes = ['tr-border-bottom'];

		if($actions !== '') {
			$classes[] = 'util-table-row-open';
		}

		if($box === '') {
			$classes[] = \main\DesignUi::getListPressIdle($box);
		}

		$h = '<tr class="'.implode(' ', $classes).'">';
			if($box !== NULL) {
				$h .= '<td class="td-min-content td-checkbox batch-checkbox">'.$box.'</td>';
			}
			$h .= '<td class="td-vertical-align-top util-table-stack-muted'.$dot(($hasDocument and $isSameDocument === FALSE) or $hasDueDate or $hasLettering).'">'.\util\DateUi::numeric($eOperation['date']).'</td>';
			// La pièce mène au groupe d'écritures de la ligne au livre journal, là où menait le rouage
			// (retour du 21/09/2026, qui revient sur la retouche du 20/09 où la pièce était du texte).
			if($hasDocument) {
				$document = '<a href="'.\structure\StructureUi::urlJournal($eStructure).'/livre-journal?hash='.$eOperation['hash'].'">'.encode($eOperation['document']).'</a>';
				$h .= '<td class="td-vertical-align-top'.($isSameDocument ? ' util-table-stack-table-only' : $dot($hasDueDate or $hasLettering)).'">'.$document.'</td>';
			} else {
				$h .= '<td class="td-vertical-align-top util-table-stack-table-only">'.IncomeBookUi::getDocument($eOperation).'</td>';
			}
			if($isSameDocument and $actions === '') {
				// Sans menu, le libellé garde au téléphone le lien de la pièce. Avec un menu, son premier geste mène au même endroit.
				$h .= '<td class="util-list-subject"><span class="util-table-stack-table-only">'.encode($eOperation['description']).'</span><span class="util-table-stack-card-only">'.$document.'</span></td>';
			} else {
				$h .= '<td class="util-list-subject">'.encode($eOperation['description']).'</td>';
			}
			$h .= '<td class="util-table-stack-muted'.$dot($hasDueDate and $hasLettering).'" data-label="'.s("échéance").'">'.($hasDueDate ? \util\DateUi::numeric($line['dueDate']) : '').'</td>';
			if($withLettering) {
				$h .= '<td>';
					if($hasLettering) {
						$h .= $this->getLettering($eStructure, $line['lettering'], $book['letterings'][$line['lettering']], $posts, $canLetter);
					}
				$h .= '</td>';
			}
			$h .= '<td class="text-end t-highlight util-table-stack-action util-table-stack-action-text" data-label="'.s("débit").'">'.($line['debit'] === NULL ? '' : \util\TextUi::money($line['debit'])).'</td>';
			$h .= '<td class="text-end t-highlight util-table-stack-action util-table-stack-action-text" data-label="'.s("crédit").'">'.($line['credit'] === NULL ? '' : \util\TextUi::money($line['credit'])).'</td>';
			$h .= '<td class="text-end t-highlight util-annotation util-table-stack-below-end" data-label="'.($sense === '' ? s("solde") : s("solde {value}", $sense)).'"><i>'.self::getSensedAmount($line['balance']).'</i></td>';
			$h .= '<td class="td-vertical-align-top td-min-content util-table-stack-action">'.($actions === '' ? $this->getChevronPlaceholder() : $actions).'</td>';
		$h .= '</tr>';

		return $h;

	}

	/** Un pied : les mouvements et le solde d'un tiers, ou du côté entier. `$sense` nomme le sens que `$label` ne dit pas. */
	protected function getTotalLine(string $label, string $sense, array $totals, int $columnsLettering, bool $withBoxes, string $class): string {

		$h = '<tr class="util-table-stack-total '.$class.($withBoxes ? ' '.\main\DesignUi::getListPressIdle('') : '').'">';
			if($withBoxes) {
				$h .= '<td></td>';
			}
			$h .= '<td></td>';
			$h .= '<td colspan="'.(3 + $columnsLettering).'" class="text-end util-list-subject">'.$label.'</td>';
			$h .= '<td class="text-end t-highlight util-table-stack-table-only">'.\util\TextUi::money($totals['debit']).'</td>';
			$h .= '<td class="text-end t-highlight util-table-stack-table-only">'.\util\TextUi::money($totals['credit']).'</td>';
			$h .= '<td class="text-end t-highlight util-table-stack-action util-table-stack-action-text"'.($sense === '' ? '' : ' data-label="'.$sense.'"').'>'.self::getSensedAmount($totals['balance']).'</td>';
			$h .= '<td class="util-table-stack-action">'.$this->getChevronPlaceholder().'</td>';
		$h .= '</tr>';

		return $h;

	}

	/** La place du chevron sur un rang qui n'a pas de menu : au téléphone, les montants tombent sous ceux des autres rangs. */
	protected function getChevronPlaceholder(): string {
		return '<span class="util-table-stack-card-only not-visible">'.\Asset::icon('chevron-right').'</span>';
	}

	protected function getBalanceLabel(array $book): string {

		if($book['balanceDebit'] > 0) {
			return s("Solde débiteur");
		} else if($book['balanceCredit'] > 0) {
			return s("Solde créditeur");
		} else {
			return s("Soldé");
		}

	}

	/**
	 * La lettre d'une écriture. Avec le droit de délettrer, elle ouvre un menu, et le chevron du
	 * bouton dit qu'elle s'ouvre (arbitrage du 20/09/2026) ; sans lui, elle reste un repère. Le menu
	 * d'un groupe partiel dit ce qui en reste à régler ou ce qui a été réglé en trop, la barre du
	 * lettrage n'en donnant pas le sens (arbitrage du 04/10/2026).
	 */
	protected function getLettering(\structure\Structure $eStructure, string $lettering, array $group, string $posts, bool $canLetter): string {

		if($canLetter === FALSE) {
			return '<span class="badge badge-reference">'.encode($lettering).'</span>';
		}

		$confirm = p(
			"Délettrer cette écriture ? Elle redeviendra à lettrer.",
			"Délettrer ces {value} écritures ? Elles redeviendront à lettrer.",
			$group['count']
		);

		$h = '<a class="btn btn-badge btn-xs badge badge-reference dropdown-toggle" data-dropdown="bottom-start">'.encode($lettering).'</a>';
		$h .= '<div class="dropdown-list">';
			$h .= '<div class="dropdown-title">'.self::getLetteringTitle($lettering, $group).'</div>';
			$h .= '<div class="dropdown-block">'.self::getLetteringGroup($group).'</div>';
			$h .= '<a data-ajax="'.self::url($eStructure).':doUnletter" '.$posts.' post-lettering="'.encode($lettering).'" data-confirm="'.$confirm.'" class="dropdown-item">';
				$h .= p("Délettrer cette écriture", "Délettrer ces {value} écritures", $group['count']);
			$h .= '</a>';
		$h .= '</div>';

		return $h;

	}

	/** Le titre du menu d'une lettre, que la liste des opérations bancaires reprend. */
	public static function getLetteringTitle(string $lettering, array $group): string {

		if($group['letteredAt'] === NULL) {
			return s("Lettrage partiel {value}", encode($lettering));
		}

		return s("Lettrage {value}", encode($lettering));

	}

	/** Ce que le menu d'une lettre dit de son groupe, que la liste des opérations bancaires reprend. */
	public static function getLetteringGroup(array $group): string {

		if($group['letteredAt'] !== NULL) {
			return p("{value} écriture, soldée le {date}", "{value} écritures, soldées le {date}", $group['count'], ['date' => \util\DateUi::numeric($group['letteredAt'])]);
		}

		if($group['due'] > 0) {
			return p("{value} écriture, {amount} restent à régler", "{value} écritures, {amount} restent à régler", $group['count'], ['amount' => \util\TextUi::money($group['due'])]);
		}

		return p("{value} écriture, {amount} réglés en trop", "{value} écritures, {amount} réglés en trop", $group['count'], ['amount' => \util\TextUi::money(-1 * $group['due'])]);

	}

	/**
	 * La barre du lettrage manuel : l'écart des écritures cochées, et le geste, que
	 * `JournalThirdPartyLettering.update()` allume sur au moins deux écritures qui ne sont pas déjà
	 * exactement un groupe partiel, et lit « Lettrer partiellement » tant qu'il reste à régler. Un
	 * trop-perçu se lettre en entier, le dernier règlement étant coupé (`LetteringLib`). Le serveur
	 * refuse le reste de toute façon (`LetteringLib::letter()`).
	 */
	protected function getBatch(\structure\Structure $eStructure, string $posts): string {

		$menu = '<div class="batch-amount batch-item">';
			$menu .= '<span><span class="batch-item-number"></span></span>';
			$menu .= '<span>'.s("Écart").'</span>';
		$menu .= '</div>';

		$menu .= '<a data-ajax="'.self::url($eStructure).':doLetter" '.$posts.' data-batch-test="accept-letter" data-batch-contains="post" class="batch-item disabled" id="batch-lettering-letter" data-label-settled="'.s("Lettrer").'" data-label-partial="'.s("Lettrer partiellement").'">';
			$menu .= \Asset::icon('link-45deg');
			$menu .= '<span>'.s("Lettrer").'</span>';
		$menu .= '</a>';

		return \util\BatchUi::group('batch-lettering', $menu, title: s("Pour les écritures sélectionnées"), hide: 'JournalThirdPartyLettering.hide()');

	}

	/**
	 * Le rouage d'une écriture : son groupe d'écritures au livre journal, et le document dont elle est
	 * la pièce ou le règlement, quand il y en a un. Depuis le 21/09/2026 la pièce de la ligne mène
	 * elle-même au livre journal, et le rouage disparaît quand il n'aurait que cela à proposer
	 * (retour de recette) ; il reste sur une écriture sans pièce, seule voie vers ses écritures.
	 */
	protected function getActions(\structure\Structure $eStructure, array $line): string {

		if($line['eOperation']['document'] !== NULL and $line['eInvoice']->empty() and $line['eSale']->empty() and $line['eInvoicing']->empty()) {
			return '';
		}

		$items = '<a href="'.\structure\StructureUi::urlJournal($eStructure).'/livre-journal?hash='.$line['eOperation']['hash'].'" class="dropdown-item">'.s("Voir les écritures comptables").'</a>';

		if($line['eInvoice']->notEmpty()) {
			$items .= '<a href="'.\selling\InvoiceUi::url($line['eInvoice']).'" class="dropdown-item">'.s("Voir la facture").'</a>';
		} else if($line['eSale']->notEmpty()) {
			$items .= '<a href="'.\selling\SaleUi::url($line['eSale']).'" class="dropdown-item">'.s("Voir la vente").'</a>';
		} else if($line['eInvoicing']->notEmpty()) {
			$items .= '<a href="'.\invoicing\InvoicingUi::url($line['eInvoicing']).'" class="dropdown-item">'.s("Voir la facture électronique").'</a>';
		}

		return \main\DesignUi::getGear($items, encode($line['eOperation']['document'] ?? $line['eOperation']['description']), 'btn-xs', rowMenu: TRUE);

	}

	protected function getAccounts(\structure\Structure $eStructure, array $row): string {

		$links = [];

		foreach($row['accounts'] as $accountLabel) {

			$arguments = ['accountLabel' => $accountLabel];

			if($row['eThirdParty']->notEmpty()) {
				$arguments['thirdParty'] = $row['eThirdParty']['id'];
			}

			$links[] = '<a href="'.\structure\StructureUi::urlJournal($eStructure).'/grand-livre?'.http_build_query($arguments).'" class="btn btn-badge btn-xs badge badge-reference">'.encode($accountLabel).'</a>';

		}

		return implode(' ', $links);

	}

	/**
	 * Le solde d'un tiers en deux cellules, débiteur puis créditeur : un seul sens porte le montant, la cellule de l'autre sens reste
	 * vide. Un tiers soldé n'a pas de sens : il écrit 0 une seule fois, au débit. L'écran et le PDF des soldes l'appellent tous deux.
	 */
	public static function getBalanceAmounts(array $row): array {

		if($row['balance'] === 0.0) {
			return [\util\TextUi::money(0.0), ''];
		}

		return [
			($row['balanceDebit'] !== 0.0) ? \util\TextUi::money($row['balanceDebit']) : '',
			($row['balanceCredit'] !== 0.0) ? \util\TextUi::money($row['balanceCredit']) : '',
		];

	}

	public static function urlFiltered(\structure\Structure $eStructure, string $side, string $view, array $filters, \financialYear\FinancialYear $eFinancialYear = new \financialYear\FinancialYear()): string {

		$arguments = [];

		// Le côté et la lecture par défaut ne s'écrivent pas dans l'adresse.
		if($side !== ThirdPartyBalanceLib::CUSTOMER) {
			$arguments['side'] = $side;
		}

		if($view !== ThirdPartyBalanceLib::VIEW_BALANCE) {
			$arguments['view'] = $view;
		}

		$arguments += $filters;

		if($arguments === []) {
			return self::url($eStructure, $eFinancialYear);
		}

		return self::url($eStructure, $eFinancialYear).'?'.http_build_query($arguments);

	}

}
?>
