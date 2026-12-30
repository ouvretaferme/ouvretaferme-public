<?php
namespace pass;

class OfferUi {

	public function __construct() {

		\Asset::css('pass', 'pass.css');

	}

	// `$eProduct` : le produit que l'offre aura déjà choisi, s'il peut y entrer (`OfferLib::getProduct()`)
	public static function urlCreate(\structure\Structure $eStructure, \product\Product $eProduct = new \product\Product()): string {
		return '/pass/offer:create?structure='.$eStructure['id'].($eProduct->empty() ? '' : '&product='.$eProduct['id']);
	}

	public static function urlUpdate(Offer $eOffer): string {
		return '/pass/offer:update?id='.$eOffer['id'];
	}

	/**
	 * L'onglet « Abonnés » avec ce que `$search` y cherche (`PassLib::getSearch()`), les abonnements en cours sans aucun
	 * critère. Avec `$date`, « Reste dû » se borne aux abonnés de cette date, sur une page à elle.
	 */
	public static function urlConsole(\structure\Structure $eStructure, \Search $search, ?string $date = NULL): string {
		return \structure\StructureUi::urlSellingPasses($eStructure).'?'.http_build_query(['tab' => 'passes'] + PassSetting::getCriteria($search) + ['date' => $date]);
	}

	// Un onglet de la console, `deliveries`, `passes` ou `offers`
	public static function urlTab(\structure\Structure $eStructure, string $tab): string {
		return \structure\StructureUi::urlSellingPasses($eStructure).'?tab='.$tab;
	}

	// « Reste dû » de l'onglet des abonnés, borné aux abonnés de la date `$date` quand la page d'une date y mène
	public static function urlOwed(\structure\Structure $eStructure, ?string $date = NULL): string {
		return self::urlConsole($eStructure, new \Search(['due' => 'owed']), $date);
	}

	// La page d'une offre
	public static function url(Offer $eOffer): string {
		return \structure\StructureUi::urlSellingPasses($eOffer['structure']).'/offre/'.$eOffer['id'];
	}

	// La fiche d'un abonnement ouverte depuis la console, où son retour ramène à la même recherche
	protected static function urlPass(Pass $ePass, \Search $search, ?string $date = NULL): string {
		return PassUi::url($ePass).'?'.http_build_query(['origin' => 'console'] + PassSetting::getCriteria($search) + ['date' => $date]);
	}

	protected static function urlCloseDate(Offer $eOffer): string {
		return '/pass/delivery:closeDate?structure='.$eOffer['structure']['id'].'&offer='.$eOffer['id'];
	}

	protected static function urlReopenDate(Offer $eOffer): string {
		return '/pass/delivery:reopenDate?structure='.$eOffer['structure']['id'].'&offer='.$eOffer['id'];
	}

	public static function getConsoleTitle(\structure\Structure $eStructure, bool $canCreate): string {

		$create = $canCreate ?
			'<a href="'.self::urlCreate($eStructure).'" class="btn btn-secondary">'.\Asset::icon('plus-circle').' '.s("Nouvelle offre").'</a>' :
			'';

		return \main\DesignUi::getPageHeader(s("Abonnements"), create: $create);

	}

	/**
	 * Les trois onglets de la console. Le nombre des livraisons en retard est sur le sien, pour se lire depuis les autres.
	 * « Abonnés » et « Offres » comptent les lignes de leur liste : les abonnements en cours, et les offres, avec les archivées
	 * qui ont un abonné en cours.
	 */
	public static function getTabs(\structure\Structure $eStructure, string $tab, int $late, int $passes, int $offers): string {

		$getTab = function(string $value, string $name, string $end) use($eStructure, $tab): string {
			return '<a href="'.self::urlTab($eStructure, $value).'" class="tab-item'.($value === $tab ? ' selected' : '').'"><div><span class="tab-item-name">'.$name.'</span>'.($end === '' ? '' : ' '.$end).'</div></a>';
		};

		return \main\DesignUi::getPageTabs(
			$getTab('deliveries', s("Livraisons"), ($late > 0) ? PassUi::getPaymentTodo(s("{value} en retard", $late)) : '').
			$getTab('passes', s("Abonnés"), \main\DesignUi::getCounter($passes)).
			$getTab('offers', s("Offres"), \main\DesignUi::getCounter($offers))
		);

	}

	/**
	 * L'onglet « Livraisons », une date par ligne : les dates passées qui ont encore une livraison à faire, celles où il ne
	 * reste qu'à décaler ou à annuler, celles jusqu'à la fin du mois où tombe le dernier des `PassSetting::DATES_DAYS`
	 * prochains jours, puis un pli fermé par mois. Chaque bloc compte ce qui reste à livrer. La barre
	 * des dates cochées (`getDatesBatch()`) les prend d'un bloc à l'autre.
	 *
	 * @param array<string, array{open: int, done: int, closed: int}> $dates Les dates de `DeliveryLib::getLateDates()` et de `DeliveryLib::getNextDates()`
	 * @param array<string, array{move: int, cancel: int}> $closedDates Les livraisons restées sur une date fermée (`PassLib::fillNextClosed()`)
	 * @param array<string, array<int, array{ePassProduct: PassProduct, total: float}>> $summaries Ce qu'il faut préparer à chaque date (`DeliveryLib::getSummaries()`)
	 * @param array<string, float> $turnovers Ce que les abonnés paient pour chaque date (`DeliveryLib::getTurnovers()`)
	 * @param array<string, array<string, array{count: int, ids: string, unsold: int}>> $states Les livraisons de chaque date par état (`DeliveryLib::getStates()`)
	 * @param list<string> $datesWrite Les dates dont l'état se change ici, parmi elles `$datesDue`, déjà venues, et `$datesUndo`, dont une livrée repasse à Confirmé
	 */
	public function getDates(\structure\Structure $eStructure, array $dates, array $closedDates, array $summaries, array $turnovers, array $states, array $datesWrite, array $datesDue, array $datesUndo): string {

		if($dates === []) {
			return \main\DesignUi::getBlockEmpty('', s("Aucune date de livraison à venir."));
		}

		$today = \Clock::date();
		$limit = date('Y-m-t', strtotime($today.' + '.PassSetting::DATES_DAYS.' days'));

		$late = [];
		$closed = [];
		$near = [];
		$months = [];

		foreach($dates as $date => $deliveries) {

			if($date < $today) {

				if($deliveries['open'] > 0) {
					$late[$date] = $deliveries;
				} else {
					$closed[$date] = $deliveries;
				}

			} else if($date <= $limit) {
				$near[$date] = $deliveries;
			} else {
				$months[substr($date, 0, 7)][$date] = $deliveries;
			}

		}

		$getList = function(array $dates) use($eStructure, $closedDates, $summaries, $turnovers, $states, $datesWrite, $datesDue, $datesUndo): string {

			$rows = '';
			$withCheckbox = FALSE;

			foreach($dates as $date => $deliveries) {

				$isWrite = in_array($date, $datesWrite, TRUE);
				$isDue = in_array($date, $datesDue, TRUE);

				// Une date où il ne reste qu'à décaler ou à annuler n'a rien à livrer ni à imprimer
				if($states[$date] === []) {
					$checkbox = '';
				} else {
					$checkbox = self::getDateCheckbox($date, $isWrite ? $states[$date] : [], $isDue, $turnovers[$date] ?? 0.0);
					$withCheckbox = TRUE;
				}

				$status = self::getDateStates($eStructure, $date, $states[$date], $isWrite, $isDue, in_array($date, $datesUndo, TRUE));

				$rows .= self::getDateRow($eStructure, $date, $deliveries, $closedDates[$date] ?? [], $summaries[$date], $turnovers[$date] ?? NULL, $checkbox, $status);

			}

			// La case de tête coche celles de sa liste, et chaque bloc a la sienne
			return self::getDateList($withCheckbox ? self::getDatesCheckbox('pass-dates-'.array_key_first($dates)) : '', $rows);

		};

		$h = '<div class="util-stack">';

			if($late !== []) {
				$h .= '<div>';
					$h .= \main\DesignUi::getTitle('h3', '<span class="util-text-state util-deck-accent-warning">'.s("En retard").self::getOpenCounter($late).'</span>');
					$h .= $getList($late);
				$h .= '</div>';
			}

			if($closed !== []) {
				$h .= '<div>';
					$h .= \main\DesignUi::getTitle('h3', p("Date fermée", "Dates fermées", count($closed)));
					$h .= $getList($closed);
				$h .= '</div>';
			}

			if($near !== []) {
				$h .= '<div>';
					$h .= \main\DesignUi::getTitle('h3', s("Jusqu'au {value}", \util\DateUi::textual($limit, PassUi::getDateFormat($limit))).self::getOpenCounter($near));
					$h .= $getList($near);
				$h .= '</div>';
			}

			foreach($months as $month => $datesMonth) {

				$name = mb_ucfirst(\util\DateUi::textual($month.'-01', \util\DateUi::MONTH_YEAR));

				$h .= \main\DesignUi::getFold(
					\main\DesignUi::getTitle('h3', \main\DesignUi::getFoldHead('<span>'.$name.self::getOpenCounter($datesMonth).'</span>')),
					$getList($datesMonth)
				);

			}

		$h .= '</div>';

		$h .= self::getDatesBatch($eStructure);

		return $h;

	}

	// Ce qui reste à livrer sur les dates d'un bloc. Des dates où il ne reste qu'à décaler ou à annuler n'ont pas de nombre
	protected static function getOpenCounter(array $dates): string {

		$open = array_sum(array_column($dates, 'open'));

		return ($open === 0) ? '' : ' '.\main\DesignUi::getCounter($open);

	}

	protected static function getDateList(string $checkboxAll, string $rows): string {

		$heads = '<div>'.$checkboxAll.'</div>';
		$heads .= '<div>'.s("Date").'</div>';
		$heads .= '<div class="text-end">'.s("À livrer").'</div>';
		$heads .= '<div class="text-end">'.s("Montant").'</div>';
		$heads .= '<div>'.s("À préparer").'</div>';
		$heads .= '<div></div>';
		$heads .= '<div></div>';

		return self::getList('pass-dates', $heads, $rows, '#batch-pass-date');

	}

	// La case de tête d'une liste de dates, que la carte du téléphone nomme
	protected static function getDatesCheckbox(string $id): string {

		$h = \main\DesignUi::getCheckbox('label', new \util\FormUi()->inputCheckbox(NULL, '1', ['id' => $id, 'class' => 'batch-all', 'oninput' => 'PassDate.toggleSelection(this)']));
		$h .= '<label for="'.$id.'" class="util-table-stack-card-only">'.s("Tout sélectionner").'</label>';

		return $h;

	}

	/**
	 * La case d'une date : son montant, que la barre additionne, et de chaque état qui se change ici le nombre de ses livraisons,
	 * leurs identifiants et combien attendent leur vente. `PassDate` les additionne d'une date à l'autre et renvoie les
	 * identifiants sans les lire (`DeliveryLib::encodeIds()`). Les livrées n'y sont pas : la barre ne les touche jamais.
	 */
	protected static function getDateCheckbox(string $date, array $states, bool $isDue, float $turnover): string {

		$confirmed = $states[\selling\Sale::CONFIRMED] ?? NULL;
		$prepared = $states[\selling\Sale::PREPARED] ?? NULL;

		$batch = ['accept-export'];

		if($confirmed !== NULL) {
			$batch[] = 'accept-'.\selling\Sale::PREPARED;
		}

		if($prepared !== NULL) {
			$batch[] = 'accept-'.\selling\Sale::CONFIRMED;
		}

		if($isDue and ($confirmed !== NULL or $prepared !== NULL)) {
			$batch[] = 'accept-'.\selling\Sale::DELIVERED;
		}

		if(count($batch) > 1) {
			$batch[] = 'accept-status';
		}

		$attributes = [
			'oninput' => 'PassDate.changeSelection()',
			'data-batch' => implode(' ', $batch),
			'data-date' => PassUi::getDate($date),
			'data-amount' => $turnover,
		];

		foreach([\selling\Sale::CONFIRMED => $confirmed, \selling\Sale::PREPARED => $prepared] as $status => $state) {
			if($state !== NULL) {
				$attributes['data-'.$status] = $state['count'];
				$attributes['data-'.$status.'-ids'] = $state['ids'];
				$attributes['data-'.$status.'-unsold'] = $state['unsold'];
			}
		}

		return \main\DesignUi::getCheckbox('label', new \util\FormUi()->inputCheckbox('batch[]', $date, $attributes));

	}

	/**
	 * Les pastilles d'une date, une par état où elle a des livraisons. Chacune en dit le nombre, et son menu n'agit que sur
	 * elles : la liste part avec le geste, et `from`, l'état d'où elles viennent.
	 */
	protected static function getDateStates(\structure\Structure $eStructure, string $date, array $states, bool $isWrite, bool $isDue, bool $isUndo): string {

		$menus = [];

		foreach([\selling\Sale::CONFIRMED, \selling\Sale::PREPARED, \selling\Sale::DELIVERED] as $from) {

			if(isset($states[$from]) === FALSE) {
				continue;
			}

			$count = $states[$from]['count'];
			$label = \selling\SaleUi::p('preparationStatus')->values[$from].' · '.\util\TextUi::number($count);

			if($isWrite === FALSE) {
				$menus[] = $eStructure->canWriteSelling() ?
					\selling\SaleUi::getPreparationStatusLocked($from, $label) :
					\selling\SaleUi::getPreparationStatusReadonly($from, $label);
				continue;
			}

			$post = 'post-structure="'.$eStructure['id'].'" post-origin="dates" '.attrAjaxBody([['deliveries['.$date.']', $states[$from]['ids']], ['from', $from]]);

			$getEntry = function(string $status) use($eStructure, $date, $states, $from, $count, $post): string {

				$target = 'data-ajax="/pass/delivery:doUpdate'.ucfirst($status).'Collection" '.$post.' '.attr('data-confirm', DeliveryUi::getStatusConfirm($status, $date, $count, $states[$from]['unsold'])).' data-waiter="'.s("Enregistrement en cours...").'"';

				return DeliveryUi::getStatusEntry($status, ($status === \selling\Sale::DELIVERED) ? DeliveryUi::getDoneTarget($eStructure, $target) : $target);

			};

			$entries = '';

			if($from === \selling\Sale::DELIVERED) {

				if($isUndo) {
					$entries .= DeliveryUi::getStatusEntry(\selling\Sale::CONFIRMED, 'data-ajax="/pass/delivery:undoCollection" '.$post);
				}

			} else {

				if($from === \selling\Sale::CONFIRMED) {
					$entries .= $getEntry(\selling\Sale::PREPARED);
				}

				if($isDue) {
					$entries .= $getEntry(\selling\Sale::DELIVERED);
				}

				if($from === \selling\Sale::PREPARED) {
					$entries .= $getEntry(\selling\Sale::CONFIRMED);
				}

				if($eStructure->canManage()) {
					$entries .= '<div class="dropdown-divider"></div>';
					$entries .= DeliveryUi::getStatusEntry(\selling\Sale::CANCELED, 'data-ajax="/pass/delivery:cancelCollection" '.$post);
				}

			}

			$menus[] = \selling\SaleUi::getPreparationStatusMenu('pass-date-'.$date.'-'.$from, $from, $label, $entries);

		}

		return implode(' ', $menus);

	}

	/**
	 * La barre des dates cochées : la synthèse sous leur montant, comme celle des ventes, « État », et la feuille de
	 * distribution, que seul ouvre un compte qui écrit les ventes.
	 */
	protected static function getDatesBatch(\structure\Structure $eStructure): string {

		\Asset::js('pass', 'pass.js');

		$menu = '<a data-url="/pass/delivery:summary?structure='.$eStructure['id'].'" class="batch-amount batch-item">';
			$menu .= '<span>';
				$menu .= '<span class="batch-item-number"></span>';
				$menu .= ' <span class="batch-item-taxes">'.\selling\SaleUi::getTaxes(\selling\Sale::INCLUDING).'</span>';
			$menu .= '</span>';
			$menu .= '<span>'.s("Synthèse").'</span>';
		$menu .= '</a>';

		if($eStructure->canWriteSelling()) {

			$menu .= DeliveryUi::getBatchStatus($eStructure, 'dates');

			$menu .= '<a data-ajax="/pass/delivery:pdfDates?structure='.$eStructure['id'].'" data-ajax-method="get" data-ajax-download="" data-waiter="'.s("Export en cours").'" data-dates class="batch-item">';
				$menu .= \Asset::icon('file-pdf');
				$menu .= '<span>'.s("Feuille de distribution").'</span>';
			$menu .= '</a>';

		}

		return \util\BatchUi::group('batch-pass-date', $menu, title: s("Pour les dates sélectionnées"));

	}

	/**
	 * Une date, qui mène à sa page : sa case, son nombre à livrer, son montant, au bout de la date sur la carte du téléphone, ce
	 * qu'il faut préparer, puis ses pastilles (`getDateStates()`) et le reste de ce qu'elle attend
	 * (`DeliveryUi::getDateWaiting()`).
	 */
	protected static function getDateRow(\structure\Structure $eStructure, string $date, array $deliveries, array $closed, array $products, ?float $turnover, string $checkbox, string $status): string {

		$open = ($deliveries['open'] > 0) ? self::getNumber($deliveries['open'], $date < \Clock::date()) : '';
		$details = array_map(fn(array $detail) => PassUi::getPaymentTodo($detail[0].' '.$detail[1]), DeliveryUi::getDateWaiting($closed));

		if($status !== '') {
			array_unshift($details, $status);
		}

		$url = DeliveryUi::getDateUrl($eStructure, $date);

		$amount = ($turnover === NULL) ? '' : '<b>'.\util\TextUi::money($turnover).'</b> <span class="util-annotation">'.\selling\SaleUi::getTaxes(\selling\Sale::INCLUDING).'</span>';

		$h = '<div class="util-table-row'.(($url === NULL) ? '' : ' util-table-row-open').'">';
			$h .= '<div>'.$checkbox.'</div>';
			$h .= '<div><b>'.(($date === \Clock::date()) ? s("Aujourd'hui") : PassUi::getShortDate($date)).'</b></div>';
			$h .= '<div class="text-end util-table-unit" data-unit="'.s("à livrer").'">'.$open.'</div>';
			$h .= '<div class="text-end util-table-stack-action util-table-stack-action-text">'.$amount.'</div>';
			$h .= '<div>'.(($products === []) ? '' : DeliveryUi::getPreparation($products)).'</div>';
			$h .= '<div>'.implode(' ', $details).'</div>';
			$h .= ($url === NULL) ? '<div></div>' : '<div class="util-table-stack-action"><a href="'.$url.'">'.\Asset::icon('chevron-right').'</a></div>';
		$h .= '</div>';

		return $h;

	}

	// Le nombre qu'une ligne donne à lire en premier, à l'encre d'alerte sur une date passée
	protected static function getNumber(int $number, bool $late = FALSE): string {
		return '<b class="font-xl '.($late ? 'util-text-state util-deck-accent-warning' : 'color-secondary').'">'.\util\TextUi::number($number).'</b>';
	}

	// Les états que la recherche des abonnés propose (`PassSetting::FILTERS`)
	protected static function getStates(): array {

		return [
			'running' => s("En cours"),
			'renew' => s("À renouveler"),
			'closed' => s("Terminés"),
			'canceled' => s("Résiliés"),
		];

	}

	// Ce qui s'y cherche du règlement (`PassSetting::DUES`)
	protected static function getDues(): array {

		return [
			'owed' => s("Reste dû"),
			'overpaid' => s("À rembourser"),
			'debits' => s("Débits à confirmer"),
		];

	}

	/**
	 * Les tuiles de l'onglet « Abonnés », qui comptent toute la structure quoi que cherche `$search`. Chacune porte en grand
	 * son montant quand elle en a un, et le nombre de ses abonnements dessous. « Reste dû » passe à l'encre d'alerte dès
	 * qu'une échéance est en retard, « À rembourser » dès qu'une somme est à rendre, et la tuile marquée garde cette encre.
	 * « À rembourser » et « Débits à confirmer » ne sont là que quand il y en a.
	 *
	 * Une tuile pose son état ou son règlement à la place de ceux qui sont cherchés, et garde l'offre et le nom. Elle est
	 * marquée quand elle est seule à dire la liste, jamais quand un état et un règlement sont cherchés ensemble.
	 */
	public function getFilters(\structure\Structure $eStructure, \Search $search, int $passes, array $owed, \Collection $cPassRenew, \Collection $cPassOverpaid, \Collection $cPassDebit): string {

		$selection = (PassSetting::getCriteria($search) === []) ? ['filter' => 'running'] : PassSetting::getCriteria($search, ['search', 'offers']);

		$getFigure = function(string $name, string $value, string $label, int $number, ?float $amount = NULL, bool $warning = FALSE) use($eStructure, $search, $selection): string {

			$selected = ($selection === [$name => $value]);

			$unit = p("abonnement", "abonnements", $number);

			if($amount !== NULL) {
				$unit = $number.' '.$unit;
			}

			if($number === 0) {
				$tone = $selected ? 'selected' : 'muted';
			} else if($warning) {
				$tone = 'warning';
			} else {
				$tone = $selected ? 'selected' : '';
			}

			return \main\DesignUi::getFigure(
				($amount === NULL) ? (string)$number : \util\TextUi::money($amount),
				$label,
				self::urlConsole($eStructure, new \Search([$name => $value] + PassSetting::getCriteria($search, ['filter', 'due']))),
				tone: $tone,
				labelTop: TRUE,
				// Le zéro d'une tuile vide se passe de légende
				sublabel: ($number === 0) ? '' : $unit,
				// Les tuiles se touchent au milieu de la page, qui garde sa position
				attributes: ['data-ajax-keep-scroll' => ''],
				selected: ($selected and $tone === 'warning')
			);

		};

		$states = self::getStates();
		$dues = self::getDues();

		$figures = [
			$getFigure('filter', 'running', $states['running'], $passes),
			$getFigure('due', 'owed', $dues['owed'], $owed['passes'], $owed['total'], $owed['totalLate'] > 0.0),
			$getFigure('filter', 'renew', $states['renew'], $cPassRenew->count()),
		];

		if($cPassOverpaid->notEmpty()) {
			$figures[] = $getFigure('due', 'overpaid', $dues['overpaid'], $cPassOverpaid->count(), round($cPassOverpaid->sum('overpaid'), 2), TRUE);
		}

		if($cPassDebit->notEmpty()) {

			// Une somme que rien ne dit plus (`Payment::getCardAmount()`) manque au total, et le nombre passe en grand si toutes manquent
			$amounts = array_filter($cPassDebit->makeArray(fn(Pass $e) => $e['ePaymentToConfirm']->getCardAmount()), fn(?float $amount) => $amount !== NULL);

			$figures[] = $getFigure('due', 'debits', $dues['debits'], $cPassDebit->count(), ($amounts === []) ? NULL : round(array_sum($amounts), 2));

		}

		return \main\DesignUi::getFigures($figures, 'mb-1');

	}

	/**
	 * La recherche des abonnés, par le nom du client, l'état, le règlement et l'offre, avec le nombre d'abonnements trouvés.
	 *
	 * @param list<string> $dues Les règlements proposés, parmi `PassSetting::DUES`
	 */
	public function getOmnibox(\structure\Structure $eStructure, \Search $search, array $dues, \Collection $cOffer, int $count): string {

		$offers = $cOffer->makeArray(function(Offer $eOffer, ?int &$key) {
			$key = $eOffer['id'];
			return $eOffer['name'];
		});

		return \main\OmniboxUi::getFromSearch(
			new \Search(PassSetting::getCriteria($search)),
			[
				['name' => 'search', 'group' => s("Client"), 'text' => s("Clients nommés {value}", '{value}')],
				['name' => 'filter', 'group' => s("État"), 'values' => self::getStates(), 'chips' => TRUE, 'exact' => TRUE],
				['name' => 'due', 'group' => s("Règlement"), 'values' => array_intersect_key(self::getDues(), array_flip($dues)), 'chips' => TRUE, 'exact' => TRUE],
				['name' => 'offers', 'group' => s("Offre"), 'values' => $offers],
			],
			self::urlTab($eStructure, 'passes'),
			placeholder: s("Client, état, offre..."),
			count: p("{value} abonnement", "{value} abonnements", $count),
			folded: FALSE,
			class: 'mb-1'
		);

	}

	protected static function getHorizon(): string {

		$date = PassSetting::getHorizon();
		return \util\DateUi::textual($date, PassUi::getDateFormat($date));

	}

	// La tête de « Nouvelle offre », ouverte ou non depuis un produit : la flèche ramène d'où l'on vient
	public static function getCreateTitle(\structure\Structure $eStructure, \product\Product $eProduct): string {

		if($eProduct->notEmpty()) {
			return self::getProductTitle(s("Nouvelle offre"), $eProduct);
		}

		return \main\DesignUi::getPageHeader(s("Nouvelle offre"), back: self::urlTab($eStructure, 'offers'));

	}

	// La flèche ramène au produit d'où l'on vient, sinon aux offres quand `$hasConsole` dit que la structure a une console
	// (`OfferLib::hasAny()`) : sans console, elle ramènerait au même écran
	public static function getArrivalTitle(\structure\Structure $eStructure, \product\Product $eProduct = new \product\Product(), bool $hasConsole = FALSE): string {

		if($eProduct->notEmpty()) {
			return self::getProductTitle(s("Abonnements"), $eProduct);
		}

		return \main\DesignUi::getPageHeader(s("Abonnements"), back: $hasConsole ? self::urlTab($eStructure, 'offers') : '');

	}

	protected static function getProductTitle(string $title, \product\Product $eProduct): string {

		return \main\DesignUi::getPageHeader(
			$title,
			context: encode($eProduct->getName()),
			back: \product\ProductUi::url($eProduct),
			logo: \product\ProductUi::getVignette($eProduct, '3rem')
		);

	}

	/**
	 * Ce qu'une structure sans abonnement lit tant qu'elle ne peut pas créer d'offre : celle de Ouvretaferme à prendre, que
	 * `$featureOffer` porte (`OfferLib::getFeatureOffer()`), ou l'activation quand elle la tient. Le produit d'où l'on vient
	 * suit jusqu'à la création. Qui n'administre pas la structure lit qui peut le faire. Sous le verrou de la comptabilité (`$saleLock`),
	 * que ni l'offre ni l'activation ne lèvent, il n'y a que sa raison.
	 */
	public function getArrival(\structure\Structure $eStructure, \product\Product $eProduct, array $featureOffer, ?string $saleLock): string {

		if($saleLock !== NULL) {
			return self::getPoster(self::getSaleLock($saleLock));
		}

		$offer = self::getArrivalOffer($eStructure, $featureOffer);

		if($eStructure->canManage() === FALSE) {
			return self::getPoster(self::getArrivalRefusal($featureOffer, $offer));
		}

		if($featureOffer === []) {
			return self::getPoster(buttons: self::getActivateButton($eStructure, $eProduct));
		}

		return self::getPoster(($offer === []) ? self::getArrivalReserved() : '', offer: $offer);

	}

	/**
	 * L'affiche des abonnements, la même tant que la structure n'a pas d'offre en cours, posée sur la forme de l'onglet
	 * « Livraisons ». Seul change ce qui l'en sépare : l'offre de Ouvretaferme au pied (`$offer`), « Activer les abonnements »
	 * ou « Nouvelle offre » (`$buttons`), ou, sous la phrase qui les présente, la raison pour laquelle rien ne se propose
	 * (`$refusal`).
	 */
	protected static function getPoster(string $refusal = '', string $buttons = '', array $offer = []): string {

		$content = '<p>'.s("Vos clients s'abonnent pour plusieurs livraisons. Vous suivez ce qu'il reste à livrer et à régler.").'</p>';

		if($refusal !== '') {
			$content .= '<p class="mt-1">'.$refusal.'</p>';
		}

		$poster = \main\DesignUi::getStartPoster(
			title: s("Vos livraisons vendues à l'avance"),
			word: s("à l'avance"),
			content: $content,
			buttons: $buttons,
			friend: 'panier-dates',
			offer: $offer,
			offerLast: TRUE,
			offerFriendBesideName: TRUE,
			friendAbove: TRUE
		);

		return '<div class="pass-offer-locked">'.\main\DesignUi::getLockedPoster(self::getPosterShapes(), $poster).'</div>';

	}

	/**
	 * Les onglets de la console, puis des dates, chacune avec ce qu'il y a à livrer, le montant, ce qu'il y a à préparer et sa
	 * pastille. Une rangée est plus longue que la page, même sur un grand écran : ses barres se resserrent en gardant leurs
	 * proportions, et les pastilles tiennent le bord droit.
	 */
	protected static function getPosterShapes(): string {

		$h = '<div class="util-locked-legend mb-1">'.implode('', array_map(\main\DesignUi::getLockedTitle(...), [5, 4, 3])).'</div>';

		$dates = implode('', array_map(\main\DesignUi::getLockedLegend(...), [[14, 4, 8, 120, 10], [12, 4, 6, 124, 10], [16, 4, 8, 118, 10], [12, 4, 8, 122, 10]]));

		// Sans titre, les premières dates se lisent entières au-dessus de l'affiche
		$h .= $dates;
		// Six fois : le fond doit descendre au-delà du point où le fondu s'éteint, à toute largeur et avec ou sans pied d'offre
		$h .= str_repeat(\main\DesignUi::getLockedTitle(6).$dates, 6);

		return $h;

	}

	// L'offre de Ouvretaferme qui ouvre les abonnements, ou rien quand la structure la tient ou que les offres ne se prennent pas
	protected static function getArrivalOffer(\structure\Structure $eStructure, array $featureOffer): array {

		if($featureOffer === [] or $featureOffer['software'] === NULL) {
			return [];
		}

		return \structure\StructureUi::getObserverEntries(
			'getFeaturePosterOffers',
			$eStructure,
			\structure\Structure::FEATURE_CONTRACTS,
			$featureOffer,
			'',
			fn(string $offer) => s("Les abonnements font partie de l'offre {offer}.", ['offer' => $offer])
		)[0];

	}

	// Pourquoi la comptabilité de la structure ne permet pas encore de vendre un abonnement (`OfferLib::getSaleLock()`)
	public static function getSaleLock(string $saleLock): string {

		return match($saleLock) {
			Offer::LOCK_ACCRUAL => s("Les abonnements ne sont pas encore disponibles avec votre comptabilité à l'engagement."),
			Offer::LOCK_UNREAD => s("Les abonnements ne sont pas disponibles pour le moment."),
		};

	}

	protected static function getArrivalReserved(): string {
		return s("Les abonnements sont accessibles à partir de l'offre Gestion.");
	}

	protected static function getArrivalRefusal(array $featureOffer, array $offer): string {

		if($featureOffer === []) {
			return s("Seul un administrateur de la structure peut activer les abonnements.");
		}

		if($offer === []) {
			return self::getArrivalReserved();
		}

		return $offer['text'].' '.s("Seul un administrateur de la structure peut changer d'offre.");

	}

	protected static function getActivateButton(\structure\Structure $eStructure, \product\Product $eProduct): string {

		$attributes = [
			'data-ajax' => '/pass/offer:doActivate',
			'post-structure' => $eStructure['id'],
			'class' => 'btn btn-xl btn-primary',
		];

		if($eProduct->notEmpty()) {
			$attributes['post-product'] = $eProduct['id'];
		}

		return '<a '.attrs($attributes).'>'.s("Activer les abonnements").'</a>';

	}

	// La console d'une structure qui n'a pas d'offre en cours
	protected function getStart(\structure\Structure $eStructure, bool $canCreate, ?string $saleLock): string {

		if($saleLock !== NULL) {
			return self::getPoster(self::getSaleLock($saleLock));
		}

		if($canCreate === FALSE) {
			return self::getPoster(s("Seul un administrateur de la structure peut créer une offre."));
		}

		return self::getPoster(
			buttons: '<a href="'.self::urlCreate($eStructure).'" class="btn btn-xl btn-primary">'.\Asset::icon('plus-circle').' '.s("Nouvelle offre").'</a>'
		);

	}

	/**
	 * Une liste de la console, dont chaque rang est une carte au téléphone. `$class` porte ses colonnes (`pass.css`), et
	 * `$heads` leurs têtes, l'une après l'autre.
	 */
	protected static function getList(string $class, string $heads, string $rows, ?string $batch = NULL): string {

		$h = '<div class="util-table util-table-hover util-table-middle util-table-stack util-table-stack-compact util-list-cards '.$class.'"'.(($batch === NULL) ? '' : ' data-batch="'.$batch.'"').'>';
			$h .= '<div class="util-table-head">'.$heads.'</div>';
			$h .= $rows;
		$h .= '</div>';

		return $h;

	}

	// Une ligne d'abonnement, qui ouvre sa fiche : `$cells` ses cellules avant la flèche, et le nom que la recherche compare
	protected static function getPassRow(Pass $ePass, string $url, string $cells): string {

		$h = '<div class="util-table-row util-table-row-open" data-name="'.encode($ePass['customer']->getName()).'">';
			$h .= $cells;
			$h .= '<div class="util-table-stack-action"><a href="'.$url.'">'.\Asset::icon('chevron-right').'</a></div>';
		$h .= '</div>';

		return $h;

	}

	// Le nom du client, le premier de sa ligne, puis son état quand l'abonnement n'est pas en cours
	protected static function getCustomer(Pass $ePass): string {
		return '<b>'.encode($ePass['customer']->getName()).'</b>'.PassUi::getCustomerState($ePass);
	}

	/**
	 * Les abonnements que la recherche `$search` laisse, ou ceux en cours de la page d'une offre (`$isOffer`), qui n'y répète
	 * pas son nom. Les colonnes suivent le règlement cherché, sinon l'état : « Reste dû » dit l'échéance sous la somme, au jour
	 * `$date` quand la page est celle d'une date, et « À rembourser » ne garde du règlement que la somme à rendre ; sur la carte
	 * du téléphone, la somme de ces deux-là est au bout du nom. « Terminés » et « Résiliés » ont une colonne pour la fin de
	 * leurs lignes, qui tient ailleurs la place de la prochaine livraison. Une ligne qui dit sa fin laisse le nom seul, et un
	 * résilié qui a encore des livraisons à recevoir porte son état derrière son nom.
	 */
	protected static function getPasses(\Collection $cPass, \Search $search = new \Search(), ?string $date = NULL, bool $isOffer = FALSE): string {

		$filter = $search->get('filter');
		$due = $search->get('due');

		$isEnded = ($due === NULL and in_array($filter, ['closed', 'canceled'], TRUE));
		$withPlanned = ($due !== NULL or $filter !== 'closed');

		$heads = '<div>'.s("Client").'</div>';
		$heads .= $withPlanned ? '<div class="text-end">'.s("À livrer").'</div>' : '';
		$heads .= $isOffer ? '' : '<div>'.s("Offre").'</div>';
		$heads .= '<div>'.match($isEnded ? $filter : NULL) {
			'closed' => s("Fin"),
			'canceled' => s("Résiliation"),
			NULL => s("Prochaine livraison"),
		}.'</div>';
		$heads .= '<div>'.(($due === 'overpaid') ? s("À rembourser") : s("Règlement")).'</div>';
		$heads .= '<div></div>';

		$rows = '';

		foreach($cPass as $ePass) {

			$withEnd = ($isEnded or $ePass['status'] !== Pass::ACTIVE);

			$cells = '<div>'.($withEnd ? '<b>'.encode($ePass['customer']->getName()).'</b>' : self::getCustomer($ePass)).'</div>';
			$cells .= $withPlanned ? self::getPlannedCell($ePass) : '';
			$cells .= $isOffer ? '' : self::getOfferCell($ePass);
			$cells .= $withEnd ? '<div class="color-muted">'.self::getEnd($ePass, isShort: $isEnded === FALSE).'</div>' : '<div>'.self::getNext($ePass).'</div>';

			$cells .= match($due) {
				'owed' => '<div class="util-table-stack-action">'.PassUi::getPaymentCell($ePass, $date).'<div class="util-annotation">'.PassUi::getPaymentDeadline($ePass['paymentLate'] ?? $ePass->getPaymentDue($date)).'</div></div>',
				'overpaid' => '<div class="util-table-stack-action util-table-stack-action-strong"><b>'.\util\TextUi::money($ePass['overpaid']).'</b></div>',
				NULL => PassUi::getPaymentListCell($ePass),
			};

			$rows .= self::getPassRow($ePass, $isOffer ? PassUi::url($ePass).'?origin=offer' : self::urlPass($ePass, $search, $date), $cells);

		}

		return self::getList($isOffer ? 'pass-subscribers' : 'pass-found'.($withPlanned ? '' : ' pass-found-ended'), $heads, $rows);

	}

	protected static function getOfferCell(Pass $ePass): string {
		return '<div class="color-muted">'.encode($ePass['offer']['name']).'</div>';
	}

	// Ce qui reste à livrer, que la carte du téléphone nomme à côté du nombre. Une livraison restée sur une date fermée n'en
	// est pas, elle est à décaler ou à annuler (`getNext()`)
	protected static function getPlannedCell(Pass $ePass): string {

		$number = ($ePass['planned'] === 0) ? 0 : $ePass['planned'] - $ePass['plannedClosed'];

		return ($number === 0) ? '<div></div>' : '<div class="text-end util-table-unit" data-unit="'.s("à livrer").'">'.self::getNumber($number).'</div>';

	}

	// Une livraison restée sur une date fermée passe avant la prochaine, et une livraison sans date est celle d'un carnet
	protected static function getNext(Pass $ePass): string {

		if($ePass['planned'] === 0) {
			return '';
		}

		if($ePass['nextClosed'] !== NULL) {
			$date = PassUi::getShortDate($ePass['nextClosed']);
			return PassUi::getPaymentTodo($ePass['nextClosedMove'] ? s("{value} à décaler", $date) : s("{value} à annuler", $date));
		}

		if($ePass['next'] === NULL) {
			return s("À la demande");
		}

		$date = PassUi::getShortDate($ePass['next']);

		// La carte du téléphone n'a pas de tête de colonne pour dire de quelle livraison est la date, ni ce qui est en retard
		if($ePass->isNextLate()) {

			$h = '<span class="util-table-stack-table-only">'.PassUi::getPaymentTodo(s("{value} en retard", $date)).'</span>';
			$h .= '<span class="util-table-stack-card-only">'.PassUi::getPaymentTodo(s("Livraison du {value} en retard", mb_lcfirst($date))).'</span>';

			return $h;

		}

		return '<span class="util-table-stack-table-only">'.$date.'</span><span class="util-table-stack-card-only mr-1">'.s("prochaine livraison le {value}", mb_lcfirst($date)).'</span>';

	}

	/**
	 * La liste des abonnés que la recherche laisse (`PassLib::getBySearch()`), dans les colonnes du règlement cherché, sinon
	 * dans celles de l'état.
	 */
	public function getFound(\Search $search, \Collection $cPass, array $owed): string {

		if($search->get('due') === 'owed') {
			return $this->getOwedView($search, $cPass, $owed);
		}

		if($cPass->empty()) {
			return self::getFoundEmpty($search);
		}

		if($search->get('due') === 'debits') {
			return $this->getDebitsView($search, $cPass);
		}

		if($search->get('due') === NULL and $search->get('filter') === 'renew') {
			return $this->getRenewView($search, $cPass);
		}

		return self::getPasses($cPass, $search);

	}

	protected static function getFoundEmpty(\Search $search): string {

		// La tuile « En cours » cherche ce que la page montre sans critère
		$isRunning = in_array(PassSetting::getCriteria($search), [[], ['filter' => 'running']], TRUE);

		return \main\DesignUi::getBlockEmpty($isRunning ? s("Aucun abonnement en cours") : s("Aucun abonnement pour cette recherche"));

	}

	/**
	 * « Reste dû », les abonnements en retard puis ceux à régler. Cherché seul, les échéances à venir dans l'horizon de la
	 * console les suivent, repliées tant qu'autre chose est dû : elles sont celles de toute la structure, quel que soit l'état
	 * de l'abonnement, son offre ou son client.
	 */
	protected function getOwedView(\Search $search, \Collection $cPass, array $owed): string {

		$withNext = (PassSetting::getCriteria($search, ['due']) === [] and $owed['cPaymentNext']->notEmpty());

		if($cPass->empty() and $withNext === FALSE) {
			return self::getFoundEmpty($search);
		}

		$h = $cPass->empty() ? '' : self::getPasses($cPass, $search);

		if($withNext) {
			$h .= '<div class="mt-2">'.self::getNextPayments($search, $owed['cPaymentNext'], $owed['totalNext'], $cPass->empty()).'</div>';
		}

		return $h;

	}

	// Les échéances à venir de « Reste dû », avec leur nombre et leur total
	protected static function getNextPayments(\Search $search, \Collection $cPayment, float $total, bool $open): string {

		$heads = '<div>'.s("Client").'</div>';
		$heads .= '<div>'.s("Offre").'</div>';
		$heads .= '<div>'.s("Échéance").'</div>';
		$heads .= '<div class="text-end">'.s("Montant").'</div>';

		$rows = '';

		foreach($cPayment as $ePayment) {

			$ePass = $ePayment['pass'];
			$debit = $ePayment->isCardHeld() ? PassUi::getPaymentDebit($ePayment) : '';

			$rows .= '<a href="'.self::urlPass($ePass, $search).'" class="util-table-row">';
				$rows .= '<div>'.PassUi::getCustomer($ePass).'</div>';
				$rows .= '<div>'.encode($ePass['offer']['name']).'</div>';
				$rows .= '<div>';
					// Le débit d'une échéance retenue derrière un autre n'a pas de jour, et la date de l'échéance en laisserait lire un
					if($ePayment['cardRetained']) {
						$rows .= $debit;
					} else {
						$date = PassUi::getDate($ePayment['dueAt']);
						$rows .= '<span class="util-table-stack-table-only">'.mb_ucfirst($date).'</span>';
						$rows .= '<span class="util-table-stack-card-only mr-1">'.s("échéance du {value}", $date).'</span>';
						$rows .= ($debit === '') ? '' : '<div class="util-annotation">'.$debit.'</div>';
					}
				$rows .= '</div>';
				$rows .= '<div class="text-end util-table-stack-action util-table-stack-action-strong">'.\util\TextUi::money($ePayment['missing']).'</div>';
			$rows .= '</a>';

		}

		$label = '<span>'.s("Échéances d'ici le {value}", self::getHorizon()).' '.\main\DesignUi::getCounter($cPayment->count()).'</span>';

		return \main\DesignUi::getFold(
			\main\DesignUi::getTitle('h3', \main\DesignUi::getFoldHead($label), '<b>'.\util\TextUi::money($total).'</b>'),
			self::getList('pass-dues', $heads, $rows),
			$open
		);

	}

	// La tête de « Reste dû » d'une date, dont le retour ramène à la page de la date, ou aux livraisons pour qui n'y entre pas
	public static function getOwedDateTitle(\structure\Structure $eStructure, string $date): string {

		return \main\DesignUi::getPageHeader(
			s("Reste dû le {value}", PassUi::getDate($date)),
			back: DeliveryUi::getDateUrl($eStructure, $date) ?? self::urlTab($eStructure, 'deliveries')
		);

	}

	/**
	 * « Reste dû » d'une date, ouvert depuis sa page : les seuls abonnements livrés ce jour-là qui devront une somme ce jour-là
	 * (`PassLib::getOwed()`), sans les onglets ni les tuiles, qui comptent toute la structure.
	 */
	public function getOwedDate(array $owed, string $date, string $search): string {

		// D'autres abonnés peuvent devoir hors de cette date : le constat la nomme
		if($owed['passes'] === 0) {
			return \main\DesignUi::getEmpty([s("Aucun abonné avec une livraison le {value} n'a de reste dû.", PassUi::getDate($date))]);
		}

		$h = DeliveryUi::getSearch($search, 'mb-1');
		$h .= DeliveryUi::getSearchEmpty(s("Aucun reste dû à ce nom à cette date."));
		$h .= '<div class="pass-search-section mt-2">'.self::getPasses($owed['cPass'], new \Search(['due' => 'owed']), $date).'</div>';

		return $h;

	}

	/**
	 * « À renouveler » (`PassLib::getRenewDue()`) : chaque ligne dit sa dernière livraison, ou le jour où l'abonnement s'est
	 * terminé, et porte le geste, sans quitter la liste. Elle ouvre aussi la fiche.
	 */
	protected function getRenewView(\Search $search, \Collection $cPass): string {

		$heads = '<div>'.s("Client").'</div>';
		$heads .= '<div class="text-end">'.s("À livrer").'</div>';
		$heads .= '<div>'.s("Offre").'</div>';
		$heads .= '<div>'.s("Dernière livraison").'</div>';
		$heads .= '<div>'.s("Règlement").'</div>';
		$heads .= '<div></div>';
		$heads .= '<div></div>';

		$rows = '';

		foreach($cPass as $ePass) {

			$cells = '<div><b>'.encode($ePass['customer']->getName()).'</b></div>';
			$cells .= self::getPlannedCell($ePass);
			$cells .= self::getOfferCell($ePass);
			$cells .= '<div>'.self::getLast($ePass).'</div>';
			$cells .= PassUi::getPaymentListCell($ePass);
			$cells .= '<div class="util-table-stack-answer">'.($ePass->canWrite() ? '<a href="'.PassUi::urlRenew($ePass).'" class="btn btn-sm btn-outline-primary">'.s("Renouveler l'abonnement").'</a>' : '').'</div>';

			$rows .= self::getPassRow($ePass, self::urlPass($ePass, $search), $cells);

		}

		return self::getList('pass-renew', $heads, $rows);

	}

	// La fin d'un abonnement à renouveler : le jour où il s'est terminé, sinon sa dernière livraison, qu'un carnet n'a pas
	protected static function getLast(Pass $ePass): string {

		if($ePass['status'] === Pass::CLOSED) {
			return self::getEnd($ePass);
		}

		if($ePass['offer']->isCount()) {
			return s("À la demande");
		}

		$date = PassUi::getShortDate($ePass['lastDate']);

		return '<span class="util-table-stack-table-only">'.$date.'</span><span class="util-table-stack-card-only mr-1">'.s("dernière livraison le {value}", mb_lcfirst($date)).'</span>';

	}

	// Quand un abonnement a pris fin : sa résiliation, sinon sa dernière livraison, absente quand toutes sont annulées. Avec
	// `$isShort`, « Terminé le 12 déc. », et l'année quand elle n'est pas celle en cours
	protected static function getEnd(Pass $ePass, bool $isShort = FALSE): string {

		$date = ($ePass['canceledAt'] === NULL) ? $ePass['lastDate'] : substr($ePass['canceledAt'], 0, 10);

		if($date === NULL) {
			return s("Terminé");
		}

		if($isShort) {
			$year = substr($date, 0, 4);
			$text = \util\DateUi::dayMonthShort($date).(($year === (string)\Clock::year()) ? '' : '&nbsp;'.$year);
		} else {
			$text = \util\DateUi::numeric($date);
		}

		return ($ePass['canceledAt'] === NULL) ? s("Terminé le {value}", $text) : s("Résilié le {value}", $text);

	}

	// « Débits à confirmer » (`PassLib::getDebitsToConfirm()`), chacun au jour où il est parti, avec la somme demandée à la
	// carte. Celle que rien ne dit plus (`Payment::getCardAmount()`) manque à sa ligne
	protected function getDebitsView(\Search $search, \Collection $cPass): string {

		$heads = '<div>'.s("Client").'</div>';
		$heads .= '<div>'.s("Offre").'</div>';
		$heads .= '<div>'.s("Débit").'</div>';
		$heads .= '<div class="text-end">'.s("Montant").'</div>';

		$rows = '';

		foreach($cPass as $ePass) {

			$ePayment = $ePass['ePaymentToConfirm'];
			$amount = $ePayment->getCardAmount();

			$rows .= '<a href="'.self::urlPass($ePass, $search).'" class="util-table-row">';
				$rows .= '<div>'.self::getCustomer($ePass).'</div>';
				$rows .= self::getOfferCell($ePass);
				$rows .= '<div>'.mb_ucfirst(PassUi::getDate(substr($ePayment['cardAt'], 0, 10))).'</div>';
				$rows .= '<div class="text-end util-table-stack-action util-table-stack-action-strong">'.(($amount === NULL) ? '' : \util\TextUi::money($amount)).'</div>';
			$rows .= '</a>';

		}

		return self::getList('pass-debits', $heads, $rows);

	}

	// Les terminés et les résiliés de la page d'une offre, avec le jour de leur fin : aucun n'a plus de livraison à recevoir
	protected static function getEnded(\Collection $cPass): string {

		$heads = '<div>'.s("Client").'</div>';
		$heads .= '<div>'.s("Fin").'</div>';
		$heads .= '<div>'.s("Règlement").'</div>';
		$heads .= '<div></div>';

		$rows = '';

		foreach($cPass as $ePass) {

			$cells = '<div><b>'.encode($ePass['customer']->getName()).'</b></div>';
			$cells .= '<div class="color-muted">'.self::getEnd($ePass).'</div>';
			$cells .= PassUi::getPaymentListCell($ePass);

			$rows .= self::getPassRow($ePass, PassUi::url($ePass).'?origin=offer', $cells);

		}

		return self::getList('pass-subscribers pass-subscribers-ended', $heads, $rows);

	}

	/**
	 * L'onglet « Offres » : les offres en cours et les archivées qui ont encore des abonnés, une par ligne, puis le pli des
	 * autres archivées. Sous le verrou de la comptabilité (`$saleLock`), sa raison se lit au-dessus, là où « Nouvelle offre » n'est plus.
	 */
	public function getOffers(\structure\Structure $eStructure, \Collection $cOffer, \Collection $ccPass, \Collection $cOfferArchived, \Collection $cShop, bool $canCreate, ?string $saleLock): string {

		if($cOffer->empty()) {
			$h = $this->getStart($eStructure, $canCreate, $saleLock);
		} else {
			$h = ($saleLock === NULL) ? '' : '<p class="color-muted">'.self::getSaleLock($saleLock).'</p>';
			$h .= self::getOfferList($cOffer, $ccPass, $cShop, $saleLock);
		}

		if($cOfferArchived->notEmpty()) {
			$h .= self::getArchived($cOfferArchived);
		}

		return $h;

	}

	protected static function getOfferList(\Collection $cOffer, \Collection $ccPass, \Collection $cShop, ?string $saleLock): string {

		$heads = '<div>'.s("Offre").'</div>';
		$heads .= '<div class="text-end">'.s("Abonnés").'</div>';
		$heads .= '<div>'.s("Livraisons").'</div>';
		$heads .= '<div>'.self::p('sales')->label.'</div>';
		$heads .= '<div></div>';
		$heads .= '<div></div>';

		$rows = '';

		foreach($cOffer as $eOffer) {

			$customers = self::countCustomers($ccPass[$eOffer['id']] ?? new \Collection());
			$cShopSelling = self::getShopsSelling($eOffer, $cShop);

			$rows .= '<div class="util-table-row util-table-row-open">';
				$rows .= '<div>';
					$rows .= '<b class="font-lg">'.encode($eOffer['name']).'</b>';
					if($cShopSelling->notEmpty()) {
						$rows .= '<div class="util-annotation">'.implode(', ', $cShopSelling->makeArray(fn(\shop\Shop $e) => encode($e['name']))).'</div>';
					}
				$rows .= '</div>';
				$rows .= ($customers === 0) ? '<div></div>' : '<div class="text-end util-table-unit util-table-stack-action util-table-stack-action-text" data-unit="'.p("abonné", "abonnés", $customers).'">'.self::getNumber($customers).'</div>';
				$rows .= '<div>'.self::getDeliveriesPrice($eOffer, bold: TRUE).'<div class="util-annotation">'.self::getRhythm($eOffer).' · '.s("règlement {mode}", ['mode' => lcfirst(self::getPaymentMode($eOffer))]).'</div></div>';
				$rows .= self::getSalesCell($eOffer, $saleLock);
				$rows .= '<div class="hide-sm-down">'.self::getMenu($eOffer, $customers).'</div>';
				$rows .= '<div class="util-table-stack-action"><a href="'.self::url($eOffer).'">'.\Asset::icon('chevron-right').'</a></div>';
				$rows .= \main\DesignUi::getListSwipe(self::getSwipe($eOffer), 'div');
			$rows .= '</div>';

		}

		return self::getList('pass-offers-list', $heads, $rows);

	}

	// Les abonnés d'une offre, un client qui a plusieurs abonnements n'en étant qu'un
	protected static function countCustomers(\Collection $cPass): int {
		return $cPass->getColumnCollection('customer', 'customer')->count();
	}

	/**
	 * Où en sont les ventes d'une offre, et l'interrupteur qui les ouvre ou les ferme tant que le producteur en décide. Sans
	 * première livraison à proposer, elles sont terminées, cagnotte comprise, comme pour « Partager le lien d'abonnement ». Le
	 * verrou de la comptabilité (`$saleLock`) les ferme sans interrupteur : l'état choisi par le producteur reste, et vaut de nouveau
	 * une fois le verrou levé.
	 */
	protected static function getSales(Offer $eOffer, ?string $saleLock): string {

		if($eOffer['status'] === Offer::ARCHIVED) {
			return s("Archivée");
		}

		if($eOffer->hasPublicStart() === FALSE) {
			return s("Terminées");
		}

		if($saleLock !== NULL) {
			return s("Fermées");
		}

		if($eOffer->isWallet()) {
			return s("Sans vente en ligne");
		}

		$isOpen = ($eOffer['sales'] === Offer::OPEN);

		// L'état voulu et non son contraire : un double toucher ne rouvre pas ce que le premier a fermé
		return \util\TextUi::switch([
			'class' => 'field-switch-sm',
			'disabled' => $eOffer->canUpdate() === FALSE,
			'data-ajax' => '/pass/offer:doUpdateSales',
			'post-id' => $eOffer['id'],
			'post-sales' => $isOpen ? Offer::CLOSED : Offer::OPEN,
		], $isOpen).' '.($isOpen ? s("Ouvertes") : s("Fermées"));

	}

	/**
	 * L'état des ventes dans la liste. Au téléphone, où la colonne n'a pas de tête, il dit de quoi il parle : le libellé précède
	 * l'interrupteur, et sans interrupteur les deux mots font une phrase, « Ventes fermées ».
	 */
	protected static function getSalesCell(Offer $eOffer, ?string $saleLock): string {

		$label = '';
		$sales = self::getSales($eOffer, $saleLock);

		if($eOffer['status'] === Offer::ACTIVE) {

			$isEnded = ($eOffer->hasPublicStart() === FALSE);

			if($isEnded or $saleLock !== NULL) {
				$sales = '<span class="util-table-stack-table-only">'.$sales.'</span>';
				$sales .= '<span class="util-table-stack-card-only">'.($isEnded ? s("Ventes terminées") : s("Ventes fermées")).'</span>';
			} else if($eOffer->isWallet() === FALSE) {
				$label = ' data-label="'.self::p('sales')->label.'"';
			}

		}

		return '<div class="util-list-state color-muted"'.$label.'>'.$sales.'</div>';

	}

	// Les livraisons et leur prix, dans une rangée dont le libellé dit déjà « Livraisons »
	protected static function getPrice(Offer $eOffer): string {
		return s("{value} pour {price}", ['value' => $eOffer['deliveries'], 'price' => \util\TextUi::money($eOffer['price'])]);
	}

	protected static function getPaymentMode(Offer $eOffer): string {
		return $eOffer->isWallet() ? self::p('paymentMode')->values[Offer::WALLET] : self::getPaymentsLabel($eOffer['payments']);
	}

	// Les boutiques choisies pour l'offre, dont `passRefused` dit celles qui ne la vendent plus (`OfferLib::getShops()`)
	protected static function getShops(Offer $eOffer, \Collection $cShop): \Collection {
		return $cShop->find(fn(\shop\Shop $e) => in_array($e['id'], $eOffer['shops'], TRUE));
	}

	protected static function getShopsSelling(Offer $eOffer, \Collection $cShop): \Collection {
		return self::getShops($eOffer, $cShop)->find(fn(\shop\Shop $e) => $e['passRefused'] === NULL);
	}

	// « Partager le lien d'abonnement » : un clic crée le lien et le montre, que des boutiques vendent aussi l'offre ou non
	protected static function getShareAttributes(Offer $eOffer): ?array {

		if($eOffer->assertOpenShare() === FALSE) {
			return NULL;
		}

		return [
			'data-ajax' => '/pass/offer:doUpdateKey',
			'post-id' => $eOffer['id'],
		];

	}

	// La roue d'une offre. Au téléphone, sa ligne n'en a pas : elle glisse sur un geste (`getSwipe()`), et la page de l'offre
	// les porte tous (`getActions()`)
	protected static function getMenu(Offer $eOffer, int $customers): string {

		$items = '';

		if($eOffer->assertSubscribe()) {
			$items .= '<a href="'.PassUi::urlCreate($eOffer).'" class="dropdown-item">'.\Asset::icon('plus-circle').' '.s("Ajouter un abonné").'</a>';
		}

		$share = self::getShareAttributes($eOffer);

		if($share !== NULL) {
			$items .= '<a '.attrs($share).' class="dropdown-item">'.\Asset::icon('link-45deg').' '.s("Partager le lien d'abonnement").'</a>';
		}

		if($eOffer->assertReactivate()) {
			$items .= '<a '.attrs(self::getReactivateAttributes($eOffer)).' class="dropdown-item">'.\Asset::icon('arrow-clockwise').' '.s("Réactiver").'</a>';
		}

		if($eOffer->assertCloseDate()) {

			$items .= '<a href="'.self::urlCloseDate($eOffer).'" class="dropdown-item">'.\Asset::icon('calendar-x').' '.s("Fermer une date").'</a>';

			if($eOffer->getClosedDatesNext() !== []) {
				$items .= '<a href="'.self::urlReopenDate($eOffer).'" class="dropdown-item">'.\Asset::icon('calendar-check').' '.s("Rouvrir une date").'</a>';
			}

		}

		if($eOffer->assertUpdate()) {
			$items .= self::getUpdateItem($eOffer);
			$items .= '<div class="dropdown-divider"></div>';
			$items .= self::getArchiveItem($eOffer, $customers);
		}

		return ($items === '') ? '' : \main\DesignUi::getGear($items, encode($eOffer['name']), 'btn-sm');

	}

	// Ce que le glissé d'une ligne découvre au téléphone : un abonné à ajouter, ou l'offre archivée à réactiver
	protected static function getSwipe(Offer $eOffer): string {

		if($eOffer->assertSubscribe()) {
			return \main\DesignUi::getListSwipeAction('plus-circle', s("Ajouter un abonné"), 'secondary', 'href="'.PassUi::urlCreate($eOffer).'"');
		}

		if($eOffer->assertReactivate()) {
			return \main\DesignUi::getListSwipeAction('arrow-clockwise', s("Réactiver"), 'success', attrs(self::getReactivateAttributes($eOffer)));
		}

		return '';

	}

	protected static function getUpdateItem(Offer $eOffer): string {
		return '<a href="'.self::urlUpdate($eOffer).'" class="dropdown-item">'.\Asset::icon('pencil').' '.s("Modifier").'</a>';
	}

	protected static function getArchiveItem(Offer $eOffer, int $customers): string {
		return '<a '.attrs(self::getArchiveAttributes($eOffer, $customers)).' class="dropdown-item">'.\Asset::icon('archive').' '.s("Archiver").'</a>';
	}

	// Le pli des offres archivées sans abonné en cours, comme « Contrats archivés » d'une AMAP
	protected static function getArchived(\Collection $cOffer): string {

		$rows = '';

		foreach($cOffer as $eOffer) {

			$rows .= '<div class="util-deck-row">';
				$rows .= '<div class="util-deck-row-name"><a href="'.self::url($eOffer).'">'.encode($eOffer['name']).'</a><div class="util-annotation">'.self::getDetail($eOffer).'</div></div>';
				if($eOffer->assertReactivate()) {
					$rows .= '<div class="util-deck-gestures"><a '.attrs(self::getReactivateAttributes($eOffer)).' class="btn btn-sm btn-outline-primary">'.s("Réactiver").'</a></div>';
				}
			$rows .= '</div>';

		}

		// Le pli compte ses rangées, comme « Contrats archivés » ; une archivée encore livrée est plus haut, parmi les offres en cours
		return '<div class="mt-3">'.\amap\DistributionUi::getDeckGroup(s("Offres archivées"), p("{value} offre sans abonné en cours", "{value} offres sans abonné en cours", $cOffer->count()), $cOffer->count(), $rows, FALSE).'</div>';

	}

	public static function getOfferTitle(Offer $eOffer): string {

		return \main\DesignUi::getPageHeader(
			encode($eOffer['name']),
			context: ($eOffer['status'] === Offer::ARCHIVED) ? s("Archivée") : '',
			back: self::urlTab($eOffer['structure'], 'offers')
		);

	}

	/**
	 * La page d'une offre, dans la forme de la fiche d'un abonnement (`PassUi::getOne()`) : ses rangées et ses gestes, ses
	 * abonnements en cours, puis les terminés et les résiliés, repliés.
	 */
	public function getOffer(Offer $eOffer, \Collection $cPass, \Collection $cPassEnded, \Collection $cShop, ?string $saleLock): string {

		$h = '<div class="util-stack">';

			$h .= \main\DesignUi::getLayoutAside(
				\main\DesignUi::getRecord('<ul class="util-record-list">'.self::getRecord($eOffer, $cShop, $saleLock).'</ul>'),
				self::getActions($eOffer, self::countCustomers($cPass)),
				'md',
				optional: TRUE
			);

			$h .= '<div>';
				$h .= \main\DesignUi::getTitle('h3', s("Abonnements").($cPass->empty() ? '' : ' '.\main\DesignUi::getCounter($cPass->count())));
				$h .= $cPass->empty() ? self::getOfferEmpty($eOffer) : self::getPasses($cPass, isOffer: TRUE);
			$h .= '</div>';

			if($cPassEnded->notEmpty()) {

				$label = '<span>'.s("Terminés et résiliés").' '.\main\DesignUi::getCounter($cPassEnded->count()).'</span>';

				$h .= \main\DesignUi::getFold(
					\main\DesignUi::getTitle('h3', \main\DesignUi::getFoldHead($label)),
					self::getEnded($cPassEnded)
				);

			}

		$h .= '</div>';

		return $h;

	}

	// Une offre sans abonnement en cours, et les gestes de ses disques (`getActions()`) qui lui amènent un abonné
	protected static function getOfferEmpty(Offer $eOffer): string {

		$buttons = '';

		if($eOffer->assertSubscribe()) {
			$buttons .= '<a href="'.PassUi::urlCreate($eOffer).'" class="btn btn-primary">'.s("Ajouter un abonné").'</a>';
		}

		$share = self::getShareAttributes($eOffer);

		if($share !== NULL) {
			$buttons .= '<a '.attrs($share).' class="btn btn-outline-primary">'.s("Partager le lien d'abonnement").'</a>';
		}

		return \main\DesignUi::getBlockEmpty(s("Aucun abonnement en cours"), buttons: $buttons);

	}

	/**
	 * Les gestes d'une offre en disques légendés sur sa page, ceux de sa roue (`getMenu()`). Une offre archivée n'a que
	 * « Réactiver ».
	 */
	protected static function getActions(Offer $eOffer, int $customers): string {

		$h = '';

		if($eOffer->assertSubscribe()) {
			$h .= \main\DesignUi::getDiscLink(s("Ajouter un abonné"), 'plus-circle', ['href' => PassUi::urlCreate($eOffer)]);
		}

		$share = self::getShareAttributes($eOffer);

		if($share !== NULL) {
			$h .= \main\DesignUi::getDiscLink(s("Partager le lien d'abonnement"), 'link-45deg', $share);
		}

		if($eOffer->assertReactivate()) {
			$h .= \main\DesignUi::getDiscLink(s("Réactiver"), 'arrow-clockwise', self::getReactivateAttributes($eOffer));
		}

		if($eOffer->assertCloseDate()) {

			$h .= \main\DesignUi::getDiscLink(s("Fermer une date"), 'calendar-x', ['href' => self::urlCloseDate($eOffer)]);

			if($eOffer->getClosedDatesNext() !== []) {
				$h .= \main\DesignUi::getDiscLink(s("Rouvrir une date"), 'calendar-check', ['href' => self::urlReopenDate($eOffer)]);
			}

		}

		if($eOffer->assertUpdate()) {
			$h .= \main\DesignUi::getDiscMore(self::getUpdateItem($eOffer), self::getArchiveItem($eOffer, $customers));
		}

		return ($h === '') ? '' : '<div class="util-record-actions util-discs">'.$h.'</div>';

	}

	// Les rangées d'une offre. Une rangée qui n'a rien à dire ne s'écrit pas
	protected static function getRecord(Offer $eOffer, \Collection $cShop, ?string $saleLock): string {

		$h = \main\DesignUi::getRecordItem(s("Livraisons"), self::getPrice($eOffer).'<div class="util-annotation">'.self::getRhythm($eOffer).'</div>');

		// Archivée, l'offre le dit sous son nom
		if($eOffer['status'] === Offer::ACTIVE) {
			$h .= \main\DesignUi::getRecordItem(self::p('sales')->label, self::getSales($eOffer, $saleLock).(($saleLock === NULL) ? '' : '<div class="util-annotation">'.self::getSaleLock($saleLock).'</div>'));
		}

		$starts = self::getStartsPeriod($eOffer);

		if($starts !== NULL) {
			$h .= \main\DesignUi::getRecordItem(s("Première livraison"), $starts);
		}

		if($eOffer['cOfferProduct']->notEmpty()) {
			$h .= \main\DesignUi::getRecordItem(s("Contenu"), self::getProducts($eOffer).'<div class="util-annotation">'.s("par livraison").'</div>');
		}

		if($eOffer['description'] !== NULL) {
			$h .= \main\DesignUi::getRecordItem(self::p('description')->label, new \editor\EditorUi()->value($eOffer['description']));
		}

		$h .= \main\DesignUi::getRecordItem(self::p('paymentMode')->label, self::getPaymentMode($eOffer));

		$cShopOffer = self::getShops($eOffer, $cShop);
		$cShopSelling = self::getShopsSelling($eOffer, $cShop);
		$cShopRefused = $cShopOffer->find(fn(\shop\Shop $e) => $e['passRefused'] !== NULL);

		// Une boutique par ligne : une fiche à branches met en ligne les blocs d'une valeur (`component.css`)
		$getNames = fn(\Collection $cShop): string => implode('<br/>', $cShop->makeArray(fn(\shop\Shop $e) => encode($e['name'])));

		if($cShopSelling->notEmpty()) {
			$h .= \main\DesignUi::getRecordItem(p("Boutique", "Boutiques", $cShopSelling->count()), $getNames($cShopSelling));
		}

		if($cShopRefused->notEmpty()) {
			$h .= \main\DesignUi::getRecordItem(p("Ne vend plus l'offre", "Ne vendent plus l'offre", $cShopRefused->count()), $getNames($cShopRefused));
		}

		$closedDates = $eOffer->getClosedDatesNext();

		if($closedDates !== []) {

			$dates = array_map(function(string $date) use($eOffer): string {

				$url = DeliveryUi::getDateUrl($eOffer['structure'], $date);
				$label = mb_ucfirst(PassUi::getDate($date));

				return ($url === NULL) ? $label : '<a href="'.$url.'">'.$label.'</a>';

			}, $closedDates);

			$h .= \main\DesignUi::getRecordItem(p("Date fermée", "Dates fermées", count($closedDates)), implode(', ', $dates));

		}

		return $h;

	}

	// Le contenu d'une livraison, chaque produit avec sa quantité
	public static function getProducts(Offer $eOffer): string {

		$products = $eOffer['cOfferProduct']->makeArray(fn(OfferProduct $e) => encode($e['product']->getName()).' '.\product\UnitUi::getValue($e['number'], $e['product']['unit'], TRUE));

		return implode(', ', $products);

	}

	protected static function getReactivateAttributes(Offer $eOffer): array {

		return [
			'data-ajax' => '/pass/offer:doUpdateStatus',
			'post-id' => $eOffer['id'],
			'post-status' => Offer::ACTIVE,
		];

	}

	// « Archiver », au menu de l'offre et au pied de « Modifier l'offre » : la confirmation dit combien d'abonnés restent livrés
	protected static function getArchiveAttributes(Offer $eOffer, int $customers): array {

		return [
			'data-ajax' => '/pass/offer:doUpdateStatus',
			'post-id' => $eOffer['id'],
			'post-status' => Offer::ARCHIVED,
			'data-confirm' => ($customers > 0) ?
				p("Plus personne ne pourra s'abonner ni renouveler. Vous livrez l'abonné en cours jusqu'à sa dernière livraison. Archiver ?", "Plus personne ne pourra s'abonner ni renouveler. Vous livrez les {value} abonnés en cours jusqu'à leur dernière livraison. Archiver ?", $customers) :
				s("Plus personne ne pourra s'abonner ni renouveler. Archiver ?"),
		];

	}

	// La période où peut tomber la première livraison d'un abonné, sur une offre à rythme qui en a une.
	protected static function getStartsPeriod(Offer $eOffer): ?string {

		if($eOffer->isRhythm() === FALSE) {
			return NULL;
		}

		$start = ($eOffer['startsStartAt'] === NULL) ? NULL : \util\DateUi::textual($eOffer['startsStartAt'], PassUi::getDateFormat($eOffer['startsStartAt']));
		$end = ($eOffer['startsEndAt'] === NULL) ? NULL : \util\DateUi::textual($eOffer['startsEndAt'], PassUi::getDateFormat($eOffer['startsEndAt']));

		if($start !== NULL and $end !== NULL) {
			return s("Entre le {start} et le {end}", ['start' => $start, 'end' => $end]);
		} else if($start !== NULL) {
			return s("À partir du {value}", $start);
		} else if($end !== NULL) {
			return s("Jusqu'au {value}", $end);
		} else {
			return NULL;
		}

	}

	// Les livraisons de l'offre et leur rythme, avec son prix, ou sans lui pour les livraisons figées du panneau « Modifier ».
	protected static function getDetail(Offer $eOffer, bool $withPrice = TRUE): string {

		$price = $withPrice ?
			self::getDeliveriesPrice($eOffer) :
			p("{value} livraison", "{value} livraisons", $eOffer['deliveries']);

		return s("{price}, {rhythm}", ['price' => $price, 'rhythm' => self::getRhythm($eOffer)]);

	}

	public static function getDeliveriesPrice(Offer $eOffer, bool $bold = FALSE): string {

		$price = \util\TextUi::money($eOffer['price']);

		return p("{value} livraison pour {price}", "{value} livraisons pour {price}", $eOffer['deliveries'], ['price' => $bold ? '<b>'.$price.'</b>' : $price]);

	}

	// Quand l'offre livre : sans date fixée, à ses dates ou à son rythme
	public static function getRhythm(Offer $eOffer): string {

		if($eOffer->isCount()) {
			return s("sans date fixée");
		}

		if($eOffer->isList()) {

			$start = $eOffer['dates'][0];
			$end = $eOffer['dates'][count($eOffer['dates']) - 1];

			if($start === $end) {
				return s("le {value}", PassUi::getDate($start));
			}

			return s("du {start} au {end}", PassUi::getPeriod($start, $end));

		}

		$day = mb_strtolower(\util\DateUi::getDayName($eOffer['weekday']));

		return match($eOffer['frequency']) {
			Offer::W1 => s("chaque {value}", $day),
			Offer::W2, Offer::W3, Offer::W4 => s("un {day} toutes les {weeks} semaines", ['day' => $day, 'weeks' => substr($eOffer['frequency'], 1)]),
			Offer::M1 => s("chaque mois, un {value}", $day),
		};

	}

	/**
	 * « Nouvelle offre », deux marches d'un même formulaire (`PassOfferTunnel`, `offer.js`) : les livraisons, puis le
	 * contenu et le prix. La grille des dates de « Personnaliser » et la valeur du contenu se calculent dans la page, à
	 * partir des champs, sans aller-retour.
	 */
	public function create(Offer $eOffer, \Collection $cProduct, int $products): string {

		$eStructure = $eOffer['structure'];

		// Les marches se chargent après `onboarding.js`, dont elles héritent.
		\Asset::css('main', 'onboarding.css');
		\Asset::js('main', 'onboarding.js');
		\Asset::js('pass', 'offer.js');

		$form = new \util\FormUi();

		// Pas de lien « Annuler » dans le tunnel : la flèche de retour du titre de la page (`offer.v.php`) ramène à la console
		// depuis la première marche, et à la marche d'avant depuis la seconde (`offer.js`)
		$h = '<div class="onboarding pass-tunnel" data-step="1" onrender="PassOfferTunnel.start(this)">';

			$h .= $form->openAjax('/pass/offer:doCreate', ['id' => 'pass-offer-create']);

				$h .= $form->hidden('structure', $eStructure);

				$h .= '<div class="util-card onboarding-panel onboarding-panel-plain">';
					$h .= '<div class="onboarding-steps">';

						$h .= self::getProgress([1 => s("Les livraisons"), 2 => s("Le contenu")]);

						$h .= '<section class="onboarding-step is-current" data-step="1">';
							$h .= '<h2>'.s("Quelles livraisons ?").'</h2>';
							$h .= $this->getDeliveriesFields($form, $eOffer);
							$h .= '<div class="onboarding-footer">';
								$h .= '<div class="onboarding-footer-main"><a class="btn btn-primary" data-onboarding-next>'.s("Continuer").' '.\Asset::icon('arrow-right').'</a></div>';
							$h .= '</div>';
						$h .= '</section>';

						$h .= '<section class="onboarding-step" data-step="2">';
							$h .= '<h2>'.s("Que contient chaque livraison ?").'</h2>';
							$h .= $this->getContentFields($form, $eOffer, $cProduct, $products);
							$h .= '<div class="onboarding-footer">';
								$h .= '<div class="onboarding-footer-main">'.$form->submit(s("Créer l'offre")).'</div>';
							$h .= '</div>';
						$h .= '</section>';

					$h .= '</div>';
				$h .= '</div>';

			$h .= $form->close();

		$h .= '</div>';

		return $h;

	}

	protected static function getProgress(array $steps): string {

		$h = '<div class="onboarding-progress">';

			$h .= '<div class="onboarding-stepper">';
				foreach($steps as $step => $name) {
					$h .= '<span data-step="'.$step.'"'.($step === 1 ? ' class="is-current"' : '').'></span>';
				}
			$h .= '</div>';

			$h .= '<div class="onboarding-progress-label onboarding-progress-names">';
				foreach($steps as $step => $name) {
					$h .= '<span data-onboarding-name="'.$step.'"'.($step === 1 ? ' class="is-current"' : '').'>'.$name.'</span>';
				}
			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les livraisons de la création, reprises par le panneau « Modifier » d'une offre jamais souscrite (`$panel`), qui
	 * pose le nom en tête et range la forme dans la colonne des libellés comme ses autres champs. `$period` ouvre
	 * « Personnaliser » sur les dates d'une liste, et vaut aujourd'hui et les six semaines qui suivent sinon.
	 */
	protected function getDeliveriesFields(\util\FormUi $form, Offer $eOffer, ?array $period = NULL, bool $panel = FALSE): string {

		$period ??= [
			'start' => \Clock::date(),
			'end' => date('Y-m-d', strtotime(\Clock::date().' + 41 days')),
			'weekdays' => [$eOffer['weekday']],
		];

		// Les deux formes en tuiles, comme la première question du tunnel « Ouvrir un contrat » de l'AMAP
		// (`ContractUi::getProfileField()`) : `nested` les soustrait aux deux colonnes, elles tiennent la largeur.
		// `required` évite l'option « Aucun » que `radios()` ajoute d'office. Chaque option porte sa clé pour libellé :
		// `callbackRadioContent` ne reçoit que le libellé, et c'est la clé qui désigne la tuile.
		$cards = '<div class="onboarding-tiles">';
			$cards .= $form->radios('type', [Offer::DATES => Offer::DATES, Offer::COUNT => Offer::COUNT], $eOffer['type'], [
				'required' => TRUE,
				'callbackRadioContent' => fn(string $type) => \main\DesignUi::getOnboardingTile(self::p('type')->values[$type], match($type) {
					Offer::DATES => s("Les livraisons suivent un rythme ou des dates choisies."),
					Offer::COUNT => s("Sans date fixée, chaque livraison est décomptée quand elle est faite."),
				})
			]);
		$cards .= '</div>';

		if($panel) {
			$h = $form->group(self::p('type')->label, $cards, ['data-wrapper' => 'type']);
		} else {
			$h = $form->group(content: $cards, attributes: ['data-wrapper' => 'type'], nested: TRUE);
			// `required` arrête « Continuer » sur un nom vide (`PassOfferTunnel.next()`), que l'envoi refuserait une marche plus loin
			$h .= $form->dynamicGroup($eOffer, 'name*', function(\PropertyDescriber $d) {
				$d->attributes = ['required' => TRUE];
			});
		}

		$h .= $form->dynamicGroup($eOffer, 'deliveries');

		$h .= '<div class="pass-tunnel-dates">';

			$h .= $form->group(
				self::p('frequency')->label,
				$form->select('frequency', self::p('frequency')->values, $eOffer['frequency'] ?? '', ['required' => TRUE]).
				'<div class="pass-tunnel-weekday"><div class="util-filter-options-field mt-1">'.$form->radios('weekday', self::getWeekdays(), $eOffer['weekday'], ['required' => TRUE]).'</div></div>',
				['data-wrapper' => 'frequency weekday']
			);

			$h .= '<div class="pass-tunnel-starts" data-order-error="'.encode(AlertUi::getError('Offer::startsEndAt.order')).'">'.self::getStartsField($form, $eOffer).'</div>';

			$h .= '<div class="pass-tunnel-custom">';

				$h .= $form->group(
					s("Période"),
					$form->inputGroup(
						$form->addon(s("Du")).
						$form->date('periodStart', $period['start']).
						$form->addon(s("au")).
						$form->date('periodEnd', $period['end'])
					).
					'<div class="util-filter-options-field mt-1">'.$form->checkboxes('periodWeekdays[]', self::getWeekdays(), $period['weekdays'], ['all' => FALSE]).'</div>'
				);

				// Le refus des dates s'écrit dans le premier `.form-control-label` du groupe (`Lime.Alert.showErrors()`), au-dessus
				// de la grille qu'une longue période fait dépasser de l'écran, et `Lime.Alert.revealError()` le ramène à l'écran.
				// Sans ce libellé vide, il s'écrirait sous la grille.
				$h .= '<div data-wrapper="dates" data-count-error="'.encode(AlertUi::getError('Offer::dates.count')).'">';
					$h .= '<div class="form-control-label"></div>';
					$h .= \main\DesignUi::getTitle(NULL, '<h4 class="pass-tunnel-dates-count" data-format-one="'.encode(s("{value} date choisie sur {total}", ['value' => '{value}', 'total' => '{total}'])).'" data-format-many="'.encode(s("{value} dates choisies sur {total}", ['value' => '{value}', 'total' => '{total}'])).'"></h4>', class: 'mt-2');
					$h .= '<div class="util-dates pass-tunnel-dates-grid" data-checked="'.encode(json_encode($eOffer['dates'] ?? [])).'"></div>';
				$h .= '</div>';

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	// Les jours de la semaine, du lundi au dimanche
	protected static function getWeekdays(): array {

		$weekdays = [];

		for($weekday = 1; $weekday <= 7; $weekday++) {
			$weekdays[$weekday] = \util\DateUi::getDayNameShort($weekday);
		}

		return $weekdays;

	}

	protected function getContentFields(\util\FormUi $form, Offer $eOffer, \Collection $cProduct, int $products): string {

		if($products === 0) {
			return '<div class="util-empty"><p>'.s("Pour composer une offre, ajoutez un produit actif avec un prix pour les particuliers.").'</p></div>';
		}

		$h = $this->getContentTable($form, $eOffer, $eOffer['cOfferProduct'], $cProduct, $products);

		$h .= '<div class="mt-2">';
			$h .= $form->dynamicGroup($eOffer, 'description', function(\PropertyDescriber $d) use($eOffer) {
				$d->options = ['draftIn' => $eOffer['structure']] + ($d->options ?? []);
			});
			$h .= self::getPriceField($form, NULL);
			$h .= self::getPaymentModeFields($form, $eOffer);
			$h .= self::getShopsField($form, $eOffer);
		$h .= '</div>';

		return $h;

	}

	protected static function getPriceField(\util\FormUi $form, ?float $price): string {

		return $form->group(
			self::p('price')->label,
			$form->inputGroup($form->number('price', $price, ['step' => 0.01, 'min' => 0.01]).$form->unit('€')).
			'<div class="form-info pass-tunnel-value hide" data-format="'.encode(s("Le contenu vaut {value} pour les {deliveries} livraisons.", ['value' => '{value}', 'deliveries' => '{deliveries}'])).'"></div>',
			['data-wrapper' => 'price']
		);

	}

	/**
	 * Le mode de règlement en tuiles, comme la forme, puis ce que le mode choisi demande (`PassOfferForm.render()`) : les
	 * échéances, ou la recharge de la cagnotte, dans les mots de l'AMAP (`\amap\ContractUi::getPaymentWalletOnline()`). Le
	 * lien n'est montré qu'à qui gère la structure, le réglage des cagnottes étant le sien. La recharge ouverte sans
	 * prestataire pour l'encaisser le dit (`OfferLib::fillWalletOnline()`).
	 */
	protected static function getPaymentModeFields(\util\FormUi $form, Offer $eOffer): string {

		$eOffer->expects(['paymentMode', 'structure', 'walletOnline', 'walletPartnerMissing']);

		$eStructure = $eOffer['structure'];

		$cards = '<div class="onboarding-tiles">';
			$cards .= $form->radios('paymentMode', [Offer::SUBSCRIPTION => Offer::SUBSCRIPTION, Offer::WALLET => Offer::WALLET], $eOffer['paymentMode'], [
				'required' => TRUE,
				'callbackRadioContent' => fn(string $mode) => \main\DesignUi::getOnboardingTile(self::p('paymentMode')->values[$mode], match($mode) {
					Offer::SUBSCRIPTION => NULL,
					Offer::WALLET => s("La cagnotte du client est débitée à chaque livraison faite."),
				})
			]);
		$cards .= '</div>';

		$h = $form->group(self::p('paymentMode')->label, $cards, ['data-wrapper' => 'paymentMode']);
		$h .= self::getPaymentsField($form, $eOffer);

		$online = '<p class="mb-0">';

			if($eOffer['walletOnline']) {
				$online .= s("Vos clients rechargent leur cagnotte par carte.");
			} else if($eOffer['walletPartnerMissing']) {
				$online .= s("La recharge par carte n'est pas possible, aucun prestataire de paiement ne peut l'encaisser.");
			} else {
				$online .= s("Vos clients rechargent leur cagnotte au retrait, la recharge par carte n'est pas ouverte.");
			}

			// Dans un autre onglet, comme le lien vers les paramètres d'une boutique : quitter le formulaire en perdrait la saisie
			if($eStructure->canManage()) {
				$online .= ' <a href="/selling/configuration:updateWallet?id='.$eStructure['id'].'" target="_blank">'.(($eOffer['walletOnline'] or $eOffer['walletPartnerMissing']) ? s("Paramétrer la recharge par carte") : s("Ouvrir la recharge par carte")).' '.\Asset::icon('box-arrow-up-right').'</a>';
			}

		$online .= '</p>';

		$h .= $form->group(s("Recharge de la cagnotte"), $online, [
			'data-wrapper' => 'walletOnline',
			'for' => FALSE,
			'class' => $eOffer->isWallet() ? '' : 'hide'
		]);

		return $h;

	}

	// Le nombre d'échéances, dans les mêmes mots sur la page de l'offre, dans son formulaire et à l'ajout d'un abonné
	public static function getPaymentsLabel(int $payments): string {
		return ($payments === 1) ? s("En une fois") : s("En {value} fois", $payments);
	}

	/**
	 * Le nombre d'échéances proposé à un nouvel abonné. `PassOfferForm.renderPayments()` retire les nombres que les
	 * livraisons ou le prix ne permettent pas, et écrit dessous ce que chaque échéance vaut et quand elle tombe, les dates
	 * dépendant du jour où l'abonné commence.
	 */
	protected static function getPaymentsField(\util\FormUi $form, Offer $eOffer): string {

		$eOffer->expects(['payments']);

		$payments = [];

		for($number = 1; $number <= Offer::model()->getPropertyRange('payments')[1]; $number++) {
			$payments[$number] = self::getPaymentsLabel($number);
		}

		$formats = [
			'once' => s("{amount} à la 1re livraison.", ['amount' => '{amount}']),
			'equal' => s("{number} échéances de {amount}, {ranks} et {last} livraison.", ['number' => '{number}', 'amount' => '{amount}', 'ranks' => '{ranks}', 'last' => '{last}']),
			'about' => s("{number} échéances d'environ {amount}, {ranks} et {last} livraison.", ['number' => '{number}', 'amount' => '{amount}', 'ranks' => '{ranks}', 'last' => '{last}']),
			'rankFirst' => s("à la 1re"),
			'rank' => s("à la {rank}e", ['rank' => '{rank}']),
			'monthlyEqual' => s("{number} échéances de {amount}, une par mois à partir de la souscription.", ['number' => '{number}', 'amount' => '{amount}']),
			'monthlyAbout' => s("{number} échéances d'environ {amount}, une par mois à partir de la souscription.", ['number' => '{number}', 'amount' => '{amount}']),
		];

		return $form->group(
			self::p('payments')->label,
			$form->select('payments', $payments, $eOffer['payments'], ['required' => TRUE]).
			'<div class="form-info pass-tunnel-payments hide" data-formats="'.encode(json_encode($formats)).'"></div>',
			[
				'data-wrapper' => 'payments',
				'class' => $eOffer->isWallet() ? 'hide' : ''
			]
		);

	}

	// Le contenu de l'offre, coché avec ses quantités, puis les autres produits qui peuvent y entrer
	protected function getContentTable(\util\FormUi $form, Offer $eOffer, \Collection $cOfferProduct, \Collection $cProduct, int $products): string {

		// Le tableau des produits de la marche d'un contrat d'AMAP (`ContractProductUi::createTunnel()`), sa quantité
		// dite par livraison. Trop nombreux, les produits ne s'y listent pas : la recherche ajoute chaque produit choisi
		// (`getContentSearch()`), dont le rang est rendu par le serveur.
		$h = '<div data-wrapper="products">';

			$h .= '<div class="util-table util-table-even pass-tunnel-products util-table-stack util-table-stack-compact util-list-cards">';

				$h .= '<div class="util-table-head">';
					$h .= '<div></div>';
					$h .= '<div>'.s("Produit").'</div>';
					$h .= '<div class="text-end">'.s("Prix").'</div>';
					$h .= '<div>'.s("Quantité par livraison").'</div>';
					$h .= '<div></div>';
				$h .= '</div>';

				foreach($cOfferProduct as $eOfferProduct) {
					$h .= $this->getContentProduct($form, $eOfferProduct['product'], TRUE, $eOfferProduct['number']);
				}

				foreach($cProduct as $eProduct) {
					$h .= $this->getContentProduct($form, $eProduct, FALSE);
				}

				if($products > Offer::PRODUCTS_LISTED) {
					$h .= $this->getContentSearch($form, $eOffer);
				}

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	// Le rang d'un produit du contenu, coché quand la recherche vient de le choisir (`offer:addProduct`) ou qu'il est déjà dans l'offre, avec sa quantité.
	// Un produit de l'offre sorti du catalogue peut ne plus avoir de prix particulier : il ne compte pas dans la valeur du contenu.
	public function getContentProduct(\util\FormUi $form, \product\Product $eProduct, bool $checked, ?float $number = NULL): string {

		$unit = \product\UnitUi::getSingular($eProduct['unit'], short: TRUE);

		$h = '<div class="util-table-row pass-tunnel-product" data-product="'.$eProduct['id'].'">';
			$h .= \main\DesignUi::getCheckbox('div', '<label>'.$form->inputCheckbox('products[]', $eProduct['id'], ['checked' => $checked]).'</label>');
			$h .= '<div>';
				$h .= '<div class="pass-tunnel-product-name">';
					$h .= \product\ProductUi::getProfileIcon($eProduct['profile'], '1.5rem');
					$h .= '<b>'.encode($eProduct->getName()).'</b>';
				$h .= '</div>';
				// Un produit sorti du catalogue reste au contenu jusqu'à ce que le producteur le décoche, et dit pourquoi,
				// comme la composition de l'étal : un abonnement se vend aux particuliers
				$h .= \selling\ItemUi::getProductState(new \selling\Sale(['type' => \selling\Customer::PRIVATE]), $eProduct);
			$h .= '</div>';
			$h .= '<div class="text-end util-table-stack-block" data-label="'.s("Prix").'">'.(($eProduct['privatePrice'] === NULL) ? '' : \util\TextUi::money($eProduct['privatePrice']).\product\UnitUi::getBy($eProduct['unit'])).'</div>';
			$h .= '<div class="pass-tunnel-quantity" data-label="'.s("Quantité par livraison").'">';
				$h .= $form->group(
					content: $form->inputGroup(
						$form->number('number['.$eProduct['id'].']', $number, [
							'class' => 'form-number-short',
							'step' => 0.01,
							'min' => 0.01,
							'disabled' => $checked ? NULL : TRUE,
							'data-price' => $eProduct['privatePrice'],
						]).
						($unit === '' ? '' : $form->unit($unit))
					),
					attributes: ['data-wrapper' => 'number['.$eProduct['id'].']'],
					nested: TRUE
				);
			$h .= '</div>';
			$h .= '<div></div>';
		$h .= '</div>';

		return $h;

	}

	// La recherche qui ajoute un produit au contenu, sous ses rangs, comme celle d'un contrat d'AMAP (`ContractProductUi::getTunnelSearch()`).
	protected function getContentSearch(\util\FormUi $form, Offer $eOffer): string {

		[
			'query' => $query,
			'results' => $results
		] = $form->autocomplete('productAdded', '/pass/offer:queryProduct', [
			'structure' => $eOffer['structure']['id'],
		] + ($eOffer->exists() ? ['id' => $eOffer['id']] : []), NULL, [], FALSE, FALSE, [
			'id' => 'pass-tunnel-product',
			'placeholder' => s("Tapez un nom de produit")
		]);

		$h = '<div class="util-table-row util-table-add-entry" id="pass-tunnel-search">';
			$h .= '<div></div>';
			$h .= '<div class="pass-tunnel-add">'.$form->inputGroup($form->addon(\Asset::icon('box')).$query).$results.'</div>';
			$h .= str_repeat('<div></div>', 3);
		$h .= '</div>';

		return $h;

	}

	/**
	 * Les deux dates entre lesquelles la première livraison se choisit et le délai qui la sépare de la souscription, sous
	 * un seul libellé : les trois champs bornent la même date, que le producteur choisit en ajoutant ou en renouvelant un
	 * abonné, et le client en souscrivant en ligne. Chacun est facultatif, d'où un libellé juste sans les deux autres.
	 * D'une offre déjà souscrite, ils ne changent rien aux abonnés en place, et le libellé nomme ceux qui viendront.
	 *
	 * Le groupe porte le nom des trois champs, et chacun un nom vide : une fin avant le début se dit une fois, et
	 * s'efface en changeant l'une ou l'autre date.
	 */
	protected static function getStartsField(\util\FormUi $form, Offer $eOffer, bool $subscribed = FALSE): string {

		$fields = $form->group(s("Au choix à partir du"), $form->date('startsStartAt', $eOffer['startsStartAt']), ['data-wrapper' => ''], nested: TRUE);
		$fields .= $form->group(s("Jusqu'au"), $form->date('startsEndAt', $eOffer['startsEndAt']), ['data-wrapper' => ''], nested: TRUE);
		$fields .= $form->group(
			s("Délai minimum après la souscription"),
			$form->inputGroup(
				$form->number('startsDelay', $eOffer['startsDelay'], ['class' => 'form-number-short', 'step' => 1, 'min' => 0]).
				$form->unit(s("jours"))
			),
			['data-wrapper' => ''],
			nested: TRUE
		);

		return $form->group(
			$subscribed ? s("Première livraison des prochains abonnés") : s("Première livraison"),
			'<div class="util-fields util-fields-fill">'.$fields.'</div>'.
			\util\FormUi::info(s("Laissez vide pour ne pas limiter la date de la première livraison. En ligne, elle a lieu au plus tôt le lendemain de la souscription.")),
			['class' => 'form-group-row', 'data-wrapper' => 'startsStartAt startsEndAt startsDelay', 'for' => FALSE]
		);

	}

	/**
	 * Les boutiques pour particuliers de la structure, où le client souscrit, chacune avec les règlements qu'elle propose.
	 * Une boutique qui ne peut pas vendre l'offre reste dans la liste avec sa raison et le lien vers ses paramètres, sa case
	 * éteinte, sauf si l'offre la porte déjà : elle la garde, se décoche encore, et l'offre y revient avec un règlement. Un
	 * règlement par la cagnotte, figé dès le premier abonné (`$wallet`), ne laisse que sa raison, sans case. Une boutique
	 * cochée qui propose le virement, sur des factures sans coordonnées bancaires, le dit dessous
	 * (`PassOfferForm.renderShops()`).
	 */
	protected static function getShopsField(\util\FormUi $form, Offer $eOffer, bool $wallet = FALSE): string {

		$eOffer->expects(['structure', 'payments', 'shops', 'cShop']);

		$walletRefused = s("En ligne, le client ne règle pas son abonnement par sa cagnotte.");

		// Une offre en cagnotte ne se vend dans aucune boutique : la rangée le dit, sans case, et poste une liste vide
		if($wallet) {

			$content = $form->hidden('shops[]', '');
			$content .= '<p class="mb-0">'.$walletRefused.'</p>';

			return $form->group(self::p('shops')->label, $content, ['data-wrapper' => 'shops', 'for' => FALSE]);

		}

		$cShop = $eOffer['cShop'];

		if($cShop->empty()) {

			$content = '<p class="mb-0">'.s("Vous n'avez pas de boutique pour particuliers.").' <a href="/shop/:create?structure='.$eOffer['structure']['id'].'">'.s("Nouvelle boutique").'</a></p>';

			return $form->group(self::p('shops')->label, $content, ['for' => FALSE]);

		}

		$content = $form->checkboxes('shops[]', $cShop, $eOffer['shops'], [
			'all' => FALSE,
			'postEmpty' => TRUE,
			'callbackCheckboxContent' => function(\shop\Shop $eShop) use($eOffer): string {

				if(in_array($eShop['id'], $eOffer['shops'], TRUE)) {
					$reason = match($eShop['passRefused']) {
						NULL => '',
						Offer::REFUSED_CARD => s("Ne peut pas encaisser la carte et ne propose plus cette offre"),
						Offer::REFUSED_PARTNER => s("Encaisse la carte par SumUp et ne propose plus cette offre"),
						Offer::REFUSED_WALLET => s("N'accepte que la cagnotte et ne propose plus cette offre"),
						Offer::REFUSED_METHOD => s("N'a plus de mode de règlement et ne propose plus cette offre"),
					};
				} else {
					$reason = match($eShop['passRefused']) {
						NULL => '',
						Offer::REFUSED_CARD => s("Ne peut pas encaisser la carte ni proposer cette offre"),
						Offer::REFUSED_PARTNER => s("Encaisse la carte par SumUp et ne peut pas proposer cette offre"),
						Offer::REFUSED_WALLET => s("N'accepte que la cagnotte et ne peut pas proposer cette offre"),
						Offer::REFUSED_METHOD => s("N'a pas de mode de règlement"),
					};
				}

				// Dans un autre onglet, sur les modes de règlement de la boutique : quitter le formulaire en perdrait la saisie
				if($reason !== '') {
					$reason .= ' · <a href="/shop/configuration:update?id='.$eShop['id'].'&tab=payment" target="_blank">'.s("Paramétrer la boutique").' '.\Asset::icon('box-arrow-up-right').'</a>';
				} else {
					$reason = self::getShopPayments($eShop, $eOffer['payments']);
				}

				return \util\FormUi::radioOption(encode($eShop['name']), $reason);

			},
			'callbackCheckboxAttributes' => fn(\shop\Shop $eShop) => ((
				$eShop['passRefused'] === NULL or
				in_array($eShop['id'], $eOffer['shops'], TRUE)
			) ? [] : ['disabled' => 'disabled']) + (in_array(\payment\MethodLib::TRANSFER, $eShop['passPayments'], TRUE) ? ['data-transfer' => '1'] : []),
		]);

		// La cagnotte choisie à l'écran cache les cases, qui ne postent plus rien, et dit pourquoi, avant que l'envoi ne
		// le refuse (`Offer::shops.wallet`)
		$content = '<div class="pass-tunnel-shops">'.$content.'</div>';
		$content .= '<p class="mb-0 pass-tunnel-shops-wallet hide">'.$walletRefused.'</p>';

		$h = $form->group(self::p('shops')->label, $content, ['data-wrapper' => 'shops', 'for' => FALSE]);

		$eStructure = $eOffer['structure'];

		if($eStructure->conf(\selling\Configuration::class)['paymentMode'] === NULL) {

			$account = '<p class="mb-0">'.s("Vos clients n'auront pas vos coordonnées bancaires, elles ne figurent pas sur vos factures.");

				// Dans un autre onglet, comme le lien vers les paramètres d'une boutique
				if($eStructure->canManage()) {
					$account .= ' <a href="/selling/configuration:updateDocuments?id='.$eStructure['id'].'" target="_blank">'.s("Les ajouter").' '.\Asset::icon('box-arrow-up-right').'</a>';
				}

			$account .= '</p>';

			$h .= $form->group(self::getWayLabel(\payment\MethodLib::TRANSFER), $account, [
				'data-wrapper' => 'transferAccount',
				'for' => FALSE,
				'class' => 'hide'
			]);

		}

		return $h;

	}

	// Les règlements qu'une boutique propose pour l'offre (`OfferLib::getShops()`). La carte paie tout l'abonnement d'un
	// coup, même quand l'offre propose plusieurs échéances : `PassOfferForm.renderPayments()` le dit alors à côté d'elle.
	protected static function getShopPayments(\shop\Shop $eShop, int $payments): string {

		$labels = [];

		foreach($eShop['passPayments'] as $way) {

			$label = ($labels === []) ? self::getWayLabel($way) : lcfirst(self::getWayLabel($way));

			if($way === \payment\MethodLib::ONLINE_CARD) {
				$label .= '<span class="pass-tunnel-card-several'.(($payments > 1) ? '' : ' hide').'"> '.lcfirst(self::getPaymentsLabel(1)).'</span>';
			}

			$labels[] = $label;

		}

		return implode(', ', $labels);

	}

	// Les modes de règlement d'une souscription en boutique, tels que le producteur les lit
	public static function getWayLabel(string $way): string {

		return match($way) {
			Offer::DIRECT => s("Auprès de vous"),
			\payment\MethodLib::TRANSFER => s("Virement bancaire"),
			\payment\MethodLib::ONLINE_CARD => s("Carte bancaire"),
		};

	}

	/**
	 * « Modifier l'offre » : les champs de la création, préremplis. Les livraisons ne se modifient que sur une
	 * offre jamais souscrite, et sont dites en texte sinon ; le démarrage n'existe que sur un rythme. « Archiver » est
	 * au pied, sa confirmation dit combien d'abonnés restent livrés.
	 */
	public function update(Offer $eOffer, \Collection $cProduct, int $products, ?array $period): \Panel {

		$eOffer->expects(['subscribed', 'customersActive', 'cOfferProduct']);

		$deliveries = $eOffer->acceptUpdateDeliveries();

		\Asset::css('main', 'onboarding.css');
		\Asset::js('main', 'onboarding.js');
		\Asset::js('pass', 'offer.js');

		$form = new \util\FormUi();

		$h = $form->openAjax('/pass/offer:doUpdate', [
			'class' => 'pass-offer-update',
			'data-type' => $eOffer['type'],
			'data-deliveries' => $eOffer['deliveries'],
			'onrender' => 'PassOfferForm.render(this, false)',
		]);

			$h .= $form->hidden('id', $eOffer);
			$h .= $form->hidden('structure', $eOffer['structure']);

			$h .= $form->dynamicGroup($eOffer, 'name*');

			if($deliveries) {
				$h .= $this->getDeliveriesFields($form, $eOffer, $period, TRUE);
			} else {

				$h .= $form->group(s("Livraisons"), '<div class="form-info-ancestor"><b>'.self::getDetail($eOffer, FALSE).'</b></div>'.\util\FormUi::info(s("Un client a déjà souscrit cette offre, vous ne pouvez plus modifier les livraisons.")));

				if($eOffer->isRhythm()) {
					$h .= self::getStartsField($form, $eOffer, subscribed: TRUE);
				}

			}

			$h .= $form->group(s("Contenu de chaque livraison"), $this->getContentTable($form, $eOffer, $eOffer['cOfferProduct'], $cProduct, $products));
			$h .= $form->dynamicGroup($eOffer, 'description');
			$h .= self::getPriceField($form, $eOffer['price']);

			// Comme les livraisons, le mode de règlement se lit en texte dès le premier abonné. Le nombre d'échéances change
			// encore, comme le prix
			if($eOffer->acceptUpdatePaymentMode()) {
				$h .= self::getPaymentModeFields($form, $eOffer);
			} else {

				$h .= $form->group(self::p('paymentMode')->label, '<div class="form-info-ancestor"><b>'.self::p('paymentMode')->values[$eOffer['paymentMode']].'</b></div>'.\util\FormUi::info(s("Un client a déjà souscrit cette offre, vous ne pouvez plus modifier le mode de règlement.")));

				if($eOffer->isWallet() === FALSE) {
					$h .= self::getPaymentsField($form, $eOffer);
				}

			}

			$h .= self::getShopsField($form, $eOffer, wallet: ($eOffer['paymentMode'] === Offer::WALLET and $eOffer->acceptUpdatePaymentMode() === FALSE));

			$h .= $form->group(
				content: self::getSubscribersRule($eOffer).\main\DesignUi::getActionBar($form->submit(s("Enregistrer")), '<a '.attrs(self::getArchiveAttributes($eOffer, $eOffer['customersActive'])).' class="btn btn-outline-primary">'.s("Archiver").'</a>')
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-pass-offer-update',
			title: s("Modifier l'offre"),
			body: $h
		);

	}

	// Ce que les abonnés en cours gardent d'une offre modifiée. Réglés par la cagnotte, ils n'ont pas d'échéances
	protected static function getSubscribersRule(Offer $eOffer): string {

		if($eOffer['customersActive'] === 0) {
			return '';
		}

		$rule = $eOffer->isWallet() ?
			p("L'abonné en cours garde son prix et son contenu. Le changement vaut pour les prochains abonnés et les renouvellements.", "Les {value} abonnés en cours gardent leur prix et leur contenu. Le changement vaut pour les prochains abonnés et les renouvellements.", $eOffer['customersActive']) :
			p("L'abonné en cours garde son prix, son contenu et ses échéances. Le changement vaut pour les prochains abonnés et les renouvellements.", "Les {value} abonnés en cours gardent leur prix, leur contenu et leurs échéances. Le changement vaut pour les prochains abonnés et les renouvellements.", $eOffer['customersActive']);

		return '<div class="util-block-info mt-1 mb-1">'.$rule.'</div>';

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Offer::model()->describer($property, [
			'name' => s("Nom de l'offre"),
			'description' => s("Description"),
			'type' => s("Livraisons"),
			'deliveries' => s("Nombre de livraisons"),
			'frequency' => s("Rythme"),
			'weekday' => s("Jour"),
			'dates' => s("Dates"),
			'price' => s("Prix de l'offre"),
			'paymentMode' => s("Règlement"),
			'payments' => s("Échéances"),
			'shops' => s("Boutiques en ligne"),
			'sales' => s("Ventes"),
		]);

		switch($property) {

			case 'type' :
				$d->values = [
					Offer::DATES => s("À dates fixes"),
					Offer::COUNT => s("Un nombre de livraisons"),
				];
				break;

			case 'paymentMode' :
				$d->values = [
					Offer::SUBSCRIPTION => s("En une ou plusieurs fois"),
					Offer::WALLET => s("Par la cagnotte du client"),
				];
				break;

			case 'frequency' :
				$d->values = [
					Offer::W1 => s("Chaque semaine"),
					Offer::W2 => s("Toutes les 2 semaines"),
					Offer::W3 => s("Toutes les 3 semaines"),
					Offer::W4 => s("Toutes les 4 semaines"),
					Offer::M1 => s("Chaque mois"),
					'' => s("Personnaliser"),
				];
				break;

		}

		return $d;

	}

}
?>
