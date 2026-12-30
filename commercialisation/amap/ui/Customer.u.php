<?php
namespace amap;

/**
 * Les adhérents d'une AMAP, vus du bureau.
 *
 * Un adhérent est un `selling\Customer` de l'AMAP : cette classe ne fait que le présenter dans le
 * vocabulaire du collectif. Les formulaires reprennent le describer de `selling\CustomerUi`, pour que
 * les libellés et les contrôles d'un champ restent ceux du client partout.
 */
class CustomerUi {

	public static function url(\selling\Customer $eCustomer): string {
		return '/adherent/'.$eCustomer['id'];
	}

	public static function urlCreate(\structure\Structure $eStructure): string {
		return '/amap/customer:create?structure='.$eStructure['id'];
	}

	public static function urlUpdate(\selling\Customer $eCustomer): string {
		return '/amap/customer:update?id='.$eCustomer['id'];
	}

	public static function urlRetire(\selling\Customer $eCustomer, string $origin): string {
		return '/amap/customer:retire?id='.$eCustomer['id'].'&origin='.$origin;
	}

	public static function urlRestore(\selling\Customer $eCustomer, string $origin): string {
		return '/amap/customer:restore?id='.$eCustomer['id'].'&origin='.$origin;
	}

	public static function urlInvite(\selling\Customer $eCustomer): string {
		return '/selling/customerInvite:create?customer='.$eCustomer['id'];
	}

	public static function urlListByStatus(\structure\Structure $eStructure, string $status): string {
		return \structure\StructureUi::urlAmapCustomers($eStructure).($status === \selling\Customer::ACTIVE ? '' : '?status='.$status);
	}

	/**
	 * Le titre de la liste et ses gestes. Les exports des adhérents vivent ici, sous un seul menu :
	 * la liste, le bilan par adhérent et les livraisons de chaque mois de la saison, que `$months`
	 * porte et dont le mois en cours est marqué.
	 *
	 * Le titre est le nom du menu Adhérents, qu'il ait une page ou plusieurs : la page ouverte se lit
	 * dans les onglets de tête. Son nombre est celui des adhérents que la liste montre
	 * (`$customersFound`), jetons et nom cherché compris. La page ne le pose pas (`NULL`) quand l'onglet
	 * « Dans l'AMAP » dit déjà le même nombre.
	 */
	public function getTitle(\structure\Structure $eStructure, array $counts, ?int $customersFound, string $status, array $months, string $monthCurrent, int $level = 1, bool $help = FALSE, string $omnibox = ''): string {

		$title = s("Adhérents");

		if($counts[\selling\Customer::ACTIVE] === 0) {
			return \main\DesignUi::getPageHeader($title, tools: HelpUi::getButton('customers', $help), level: $level);
		}

		$tools = HelpUi::getButton('customers', $help);

		// La garde est celle des routes d'export (`page/csv.p.php`) : un lien offert à qui la route
		// refuse ne mènerait qu'à un refus.
		if($eStructure->canPersonalData()) {
			$tools .= '<a data-dropdown="bottom-end" class="btn btn-outline-secondary dropdown-toggle">'.\main\DesignUi::getGestureLabel('download', s("Exporter")).'</a>';
			// Les mois d'une saison sur deux colonnes : en une seule, la liste sort de l'écran.
			$tools .= '<div class="dropdown-list dropdown-list-2">';
				$tools .= '<a href="/amap/csv:exportCustomers?id='.$eStructure['id'].'" data-ajax-download data-waiter class="dropdown-item dropdown-item-full">'.s("Les adhérents").'</a>';
				$tools .= '<a href="/amap/csv:exportBalance?id='.$eStructure['id'].'" data-ajax-download data-waiter class="dropdown-item dropdown-item-full">'.s("Le bilan par adhérent").'</a>';
				if($months !== []) {
					$tools .= '<div class="dropdown-title">'.s("Les livraisons du mois").'</div>';
					foreach($months as $month) {
						$tools .= '<a href="/amap/csv:exportDeliveries?id='.$eStructure['id'].'&month='.$month.'" data-ajax-download data-waiter class="dropdown-item'.($month === $monthCurrent ? ' selected' : '').'">'.mb_ucfirst(\util\DateUi::textual($month.'-01', \util\DateUi::MONTH_YEAR)).'</a>';
					}
				}
			$tools .= '</div>';
		}

		return \main\DesignUi::getPageHeader(
			$title.(($customersFound !== NULL) ? ' '.\main\DesignUi::getCounter($customersFound) : ''),
			tools: $tools,
			create: new \selling\Customer(['structure' => $eStructure])->acceptAmapCreate() ? \main\DesignUi::getCreateButton(self::urlCreate($eStructure), s("Ajouter un adhérent"), 'person-plus') : '',
			search: $omnibox,
			level: $level
		);

	}

	/**
	 * Ce qui reste à encaisser sur les cotisations dues de l'AMAP (`MembershipLib::getDueAmountByAmap()`),
	 * que la vue pose dans la tête (`mainFigures`). Il ouvre le jeton « Cotisation à régler », dont la
	 * colonne Reste dû fait la somme, et le dit choisi sous lui ; les autres jetons choisis restent posés.
	 * Ce que doivent les anciens adhérents (`$amountRetired`) y est compris : il se dit à côté, et ouvre
	 * leur onglet, où cette part se lit. Rien sans la fonctionnalité des adhésions (`NULL`), ni quand
	 * tout est encaissé.
	 */
	public function getFigures(\structure\Structure $eStructure, ?float $amount, float $amountRetired, \Search $search): string {

		if($amount === NULL or $amount === 0.0) {
			return '';
		}

		$selected = $search->get('membershipDue');

		$figures = [
			\main\DesignUi::getFiguresLineItem(\util\TextUi::money($amount), s("de cotisations à encaisser"), self::urlWithout($eStructure, $search, 'membershipDue'), $selected ? 'selected' : '')
		];

		if($amountRetired > 0.0) {
			$figures[] = \main\DesignUi::getFiguresLineItem(\util\TextUi::money($amountRetired), s("dont anciens adhérents"), self::urlListByStatus($eStructure, \selling\Customer::INACTIVE));
		}

		return \main\DesignUi::getFiguresLine($figures, layout: 'card');

	}

	/**
	 * Les deux états de la liste, sur la forme de `SubscriptionPaymentUi::getAmapFilters()`, que la vue pose en
	 * tête de l'écran (`mainFilter`), ou la chaîne vide tant que personne n'est parti.
	 */
	public function getFilters(\structure\Structure $eStructure, array $counts, string $status): string {

		if($counts[\selling\Customer::INACTIVE] === 0) {
			return '';
		}

		$h = '';

		foreach([\selling\Customer::ACTIVE => s("Dans l'AMAP"), \selling\Customer::INACTIVE => s("Anciens adhérents")] as $key => $label) {
			$h .= \main\DesignUi::getFilterOption($label, ['href' => self::urlListByStatus($eStructure, $key)], $status === $key, (string)$counts[$key]);
		}

		return \main\DesignUi::getFilterOptions($h);

	}

	/**
	 * La recherche de « Dans l'AMAP », dans la tête, sur la forme de la liste des clients
	 * (`selling\CustomerUi::getOmnibox()`). Les jetons choisis (`getWithout()`) restent posés sous le nom
	 * cherché, y compris quand on l'efface : l'adresse de la liste les porte.
	 */
	public function getOmnibox(\structure\Structure $eStructure, array $counts, string $status, \Search $search): string {

		if(
			$status === \selling\Customer::INACTIVE or
			$counts[\selling\Customer::ACTIVE] === 0
		) {
			return '';
		}

		return \main\OmniboxUi::getFromSearch(
			new \Search(['name' => $search->get('name')]),
			[
				['name' => 'name', 'group' => s("Nom"), 'text' => s("Adhérents nommés {value}", '{value}')]
			],
			self::urlFilters($eStructure, $search),
			placeholder: s("Nom")
		);

	}

	/**
	 * Les jetons de « Dans l'AMAP », sur la forme de la rangée des natures des aides
	 * (`aid\AidUi::getNatures()`) : chacun garde les adhérents à qui manque ce qu'il nomme, et
	 * `$without` dit, dans l'ordre de la rangée, combien ils sont parmi tous ceux de l'AMAP
	 * (`CustomerLib::countWithout()`), sans ceux des adhésions quand l'AMAP n'en tient pas. Un
	 * même adhérent peut manquer de deux choses, donc les nombres se recoupent et la rangée n'a pas de
	 * total. Les jetons se cumulent : un clic ajoute ou retire le sien, sans toucher aux autres ni au
	 * nom cherché, et le nombre d'un jeton reste celui de son filtre seul ; la liste dit dans son titre
	 * combien d'adhérents elle montre. Les jetons choisis passent en tête : au téléphone, la rangée glisse, et
	 * un jeton choisi hors de l'écran laisserait la liste filtrée sans que rien ne le dise. « Tout afficher »
	 * retire tout, nom compris. Un jeton qui ne trouve
	 * personne reste caché tant qu'il n'est pas choisi : la réponse d'une adresse écrite dans la liste le
	 * montre ou le cache avec son nombre (`doUpdateEmail`).
	 */
	public function getWithout(\structure\Structure $eStructure, array $counts, string $status, \Search $search, array $without): string {

		if(
			$status === \selling\Customer::INACTIVE or
			$counts[\selling\Customer::ACTIVE] === 0
		) {
			return '';
		}

		$labels = [
			'membershipDue' => s("Cotisation à régler"),
			'withoutMembership' => s("Sans adhésion"),
			'withoutContract' => s("Sans contrat en cours"),
			'withoutAccount' => s("Compte non rattaché"),
			'withoutEmail' => s("Sans adresse e-mail")
		];

		$withoutShown = array_filter($without, fn(int $count, string $filter) => ($count > 0 or $search->get($filter)), ARRAY_FILTER_USE_BOTH);

		$h = ($withoutShown === []) ? '' : '<span class="util-annotation hide-md-down">'.p("Parmi {value} adhérent", "Parmi les {value} adhérents", $counts[\selling\Customer::ACTIVE]).'</span>';

		$selected = array_filter(array_keys($without), fn(string $filter) => $search->get($filter));

		foreach([...$selected, ...array_diff(array_keys($without), $selected)] as $filter) {
			$h .= \main\DesignUi::getChip('a', $labels[$filter].' '.\main\DesignUi::getCounter($without[$filter]), $search->get($filter), ['link'], class: array_key_exists($filter, $withoutShown) ? '' : 'hide', attributes: ['href' => self::urlWithout($eStructure, $search, $filter), 'id' => self::getWithoutId($filter)]);
		}

		if($search->empty(['name', 'status']) === FALSE) {
			$h .= '<a href="'.\structure\StructureUi::urlAmapCustomers($eStructure).'">'.s("Tout afficher").'</a>';
		}

		return \main\DesignUi::getChips($h, layout: 'scroll', class: 'mb-1');

	}

	/** L'adresse de la liste sous les seuls jetons choisis, sans le nom cherché. */
	private static function urlFilters(\structure\Structure $eStructure, \Search $search): string {

		$query = array_fill_keys(array_filter(CustomerLib::WITHOUT, fn(string $filter) => $search->get($filter)), 1);

		return \structure\StructureUi::urlAmapCustomers($eStructure).($query === [] ? '' : '?'.http_build_query($query));

	}

	/**
	 * L'adresse de la liste quand on clique le jeton `$filter` : il s'ajoute aux jetons choisis, ou s'en
	 * retire s'il l'était, et le nom cherché reste.
	 */
	public static function urlWithout(\structure\Structure $eStructure, \Search $search, string $filter): string {

		$query = [];

		if($search->get('name')) {
			$query['name'] = $search->get('name');
		}

		foreach(CustomerLib::WITHOUT as $without) {
			if(($search->get($without)) xor ($without === $filter)) {
				$query[$without] = 1;
			}
		}

		return \structure\StructureUi::urlAmapCustomers($eStructure).($query === [] ? '' : '?'.http_build_query($query));

	}

	/**
	 * Ce que dit la liste vide sous une recherche : sous un seul jeton qui ne trouve personne, ce
	 * qu'ont tous les adhérents, puisque aucun ne manque de ce qu'il nomme ; avec un nom cherché,
	 * plusieurs jetons, ou sur une page au-delà de la dernière (`$found` compte toute la recherche),
	 * la recherche.
	 */
	public static function getEmptySearch(\Search $search, int $found): string {

		$filters = array_values(array_filter(CustomerLib::WITHOUT, fn(string $filter) => (bool)$search->get($filter)));

		if(
			$found === 0 and
			count($filters) === 1 and
			$search->empty(['status', ...CustomerLib::WITHOUT])
		) {
			return match($filters[0]) {
				'membershipDue' => s("Tous les adhérents ont réglé leur cotisation"),
				'withoutMembership' => s("Tous les adhérents ont une adhésion"),
				'withoutContract' => s("Tous les adhérents ont un contrat en cours"),
				'withoutAccount' => s("Tous les adhérents ont un compte rattaché"),
				'withoutEmail' => s("Tous les adhérents ont une adresse e-mail")
			};
		}

		return s("Aucun adhérent ne correspond à votre recherche");

	}

	/**
	 * La liste du bureau : pour chaque adhérent, son adhésion, le règlement de sa cotisation, ses
	 * contrats, sa prochaine permanence et ses absences à venir. Un compte rattaché se lit au disque qui
	 * suit le nom ; sans compte, une invitation en cours prend la place de l'adresse (`getName()`).
	 *
	 * `$columns` liste les colonnes facultatives qu'une ligne de la page remplit
	 * (`CustomerLib::getColumnsFilled()`) : chacune se pose par une classe, que la feuille traduit en
	 * piste, et une colonne que personne ne remplit ne s'affiche pas. Le règlement en pose trois,
	 * Règlement, Moyen et Reste dû (`MembershipLib::fillPaymentForCustomers()`) : au téléphone, le reste
	 * dû se lit en face du nom, la période, l'état et le moyen sur la seconde rangée, et chaque repère
	 * qui a une valeur sur sa propre rangée dessous (`util-table-stack-block`).
	 *
	 * Les anciens adhérents ont la même liste, sans autre colonne facultative que celles du règlement
	 * quand l'un d'eux doit encore sa cotisation : leur nom, et « Réintégrer » à côté des gestes de
	 * règlement. Au téléphone, la carte ouvre la fiche, où « Réintégrer » est le geste de tête.
	 *
	 * `$membershipCreate` ouvre aussi le renouvellement : renouveler et enregistrer sont deux gestes
	 * d'une même permission (`MembershipLib::isCreatable()`).
	 *
	 * `$list` dit la liste « Dans l'AMAP », la seule dont la barre propose la sortie de l'AMAP
	 * (`getBatchRetire()`), les gestes de règlement, sous les moyens de `$eConfiguration`
	 * (`MembershipLib::getPayConfiguration()`), et l'adhésion de ceux qui n'en ont pas.
	 */
	public function getList(\structure\Structure $eStructure, \Collection $cCustomer, array $counts, string $status, int $page, array $columns, bool $membershipCreate, \Search $search = new \Search(), bool $list = FALSE, Configuration $eConfiguration = new Configuration()): string {

		$retired = ($status === \selling\Customer::INACTIVE);

		if($retired === FALSE) {

			if($counts[\selling\Customer::ACTIVE] === 0) {
				return $this->getEmpty($eStructure);
			}

			if($cCustomer->empty()) {
				return \main\DesignUi::getBlockEmpty(self::getEmptySearch($search, $cCustomer->getFound()));
			}

		}

		\Asset::css('amap', 'customer.css');
		\Asset::js('amap', 'customer.js');

		// Les anciens adhérents ne sortent pas une seconde fois.
		$list = ($list and $retired === FALSE);

		// Le règlement n'est lu que pour la liste « Dans l'AMAP », qui reçoit alors la configuration de ses gestes.
		$payment = ($list and $eConfiguration->notEmpty());

		$batches = $cCustomer->makeArray(fn(\selling\Customer $eCustomer) => self::getBatchAccepted($eCustomer, $membershipCreate, $list, $payment), preserveKeys: TRUE);

		// La colonne de sélection ne paraît que si une ligne de la page porte sa case : une case
		// « tout cocher » au-dessus de lignes qui n'en ont aucune ne coche rien.
		$select = (array_filter($batches) !== []);

		$classes = [
			'membership' => 'amap-customers-membership',
			'payment' => 'amap-customers-payment',
			'method' => 'amap-customers-method',
			'remaining' => 'amap-customers-remaining',
			'contracts' => 'amap-customers-contracts',
			'duties' => 'amap-customers-duties',
			'absences' => 'amap-customers-absences'
		];

		$has = fn(string $column) => in_array($column, $columns, TRUE);

		$class = 'util-table util-table-even amap-customers'.($select ? ' amap-customers-batch' : '');
		foreach($classes as $column => $columnClass) {
			$class .= $has($column) ? ' '.$columnClass : '';
		}

		$h = '<div class="'.$class.' util-table-stack util-table-stack-compact util-list-cards util-table-middle" data-batch="#batch-amap-customer">';

			$h .= '<div class="util-table-head">';
				if($select) {
					$h .= '<div>';
						$h .= \main\DesignUi::getCheckbox('label', new \util\FormUi()->inputCheckbox(NULL, '1', [
							'id' => 'amap-customers-batch-all',
							'class' => 'batch-all',
							'oninput' => 'AmapCustomer.toggleSelection(this)'
						]));
						// Le libellé n'a pas de jumeau : au bureau, la case se lit en tête de la colonne des cases, et au
						// téléphone la tête ne garde qu'elle (`util-table-stack-compact`), seule au-dessus des cartes.
						// Le CSS ne sait pas écrire un texte que le balisage ne porte pas. Il se pose à côté de la zone
						// de la case et non dedans, pour que la case reste au milieu de sa zone, au-dessus de celles des cartes.
						$h .= '<label for="amap-customers-batch-all" class="hide-md-up">'.s("Tout sélectionner").'</label>';
					$h .= '</div>';
				}
				$h .= '<div>'.s("Adhérent").'</div>';
				if($has('membership')) {
					$h .= '<div>'.s("Adhésion").'</div>';
				}
				if($has('payment')) {
					$h .= '<div>'.s("Règlement").'</div>';
				}
				if($has('method')) {
					$h .= '<div>'.s("Moyen").'</div>';
				}
				if($has('remaining')) {
					$h .= '<div class="text-end">'.s("Reste dû").'</div>';
				}
				if($has('contracts')) {
					$h .= '<div>'.s("Contrats").'</div>';
				}
				if($has('duties')) {
					$h .= '<div>'.s("Permanence").'</div>';
				}
				if($has('absences')) {
					$h .= '<div class="amap-customers-absent">'.s("Absences à venir").'</div>';
				}
				$h .= '<div></div>';
			$h .= '</div>';

			foreach($cCustomer as $key => $eCustomer) {

				$batch = $batches[$key];

				// La cotisation réglée et son moyen sont l'état attendu : au téléphone ils se lisent sur la fiche, et le
				// rang ne dit que ce qui reste à faire (skill ui, règle 4).
				$pending = ($has('payment') and ($eCustomer['membershipPayment'] === Membership::PAYMENT_DUE or $eCustomer['membershipOverpaid'] !== NULL));
				$settled = $pending ? '' : ' class="hide-sm-down"';

				$h .= '<div class="util-table-row util-table-row-open">';
					if($select) {
						$h .= self::getSelectCell($eCustomer, $batch);
					}
					$h .= $this->getNameCell($eCustomer, 'list');
					// Au téléphone, `util-table-stack-compact` range les cellules de la seconde rangée dans l'ordre du
					// balisage : la période, l'état du règlement et le moyen, parce que la cotisation à régler est ce
					// qui attend le bureau ; une cellule sans contenu reste vide, et la carte la retire.
					if($has('membership')) {
						$h .= '<div>'.self::getPeriod($eCustomer['eMembership'], $eCustomer['eMembershipNext']).'</div>';
					}
					if($has('payment')) {
						$h .= '<div'.$settled.'>';
							$h .= self::getPayment($eCustomer['membershipPayment']);
							if($eCustomer['membershipOverpaid'] !== NULL) {
								$h .= '<div class="util-annotation">'.s("{value} de trop", \util\TextUi::money($eCustomer['membershipOverpaid'])).'</div>';
							}
						$h .= '</div>';
					}
					if($has('method')) {
						$h .= '<div'.$settled.'>'.implode(', ', $eCustomer['cMembershipMethod']->makeArray(fn(\payment\Method $eMethod) => \payment\MethodUi::getName($eMethod))).'</div>';
					}
					// Le reste dû se lit en face du nom au téléphone (`util-table-stack-action`).
					if($has('remaining')) {
						$h .= '<div class="text-end util-table-stack-action">'.self::getRemaining($eCustomer).'</div>';
					}
					// Avec le règlement, chaque repère qui a une valeur prend sa propre rangée au téléphone, sous la
					// période et l'état (`util-table-stack-block`) ; un repère vide n'en prend pas. Les contrats suivent
					// la période sur sa rangée quand rien n'y dit le règlement.
					$landmark = function(string $value, string $label = '', bool $block = TRUE, string $class = '') use($has): string {

						$classes = array_filter([($block and $has('payment') and $value !== '') ? 'util-table-stack-block' : '', $class]);

						return '<div'.($classes === [] ? '' : ' class="'.implode(' ', $classes).'"').($label === '' ? '' : ' data-label="'.$label.'"').'>'.$value.'</div>';

					};
					if($has('contracts')) {
						$h .= $landmark($this->getContracts($eCustomer['cProducer'], $eCustomer['contracts']), block: $pending);
					}
					if($has('duties')) {
						$h .= $landmark($this->getVolunteerNext($eCustomer['eVolunteerNext']), s("Permanence"));
					}
					if($has('absences')) {
						$h .= $landmark($this->getAbsentDates($eCustomer['cDistributionAbsent']), s("Absent"), class: 'amap-customers-absent');
					}
					// Le chevron n'a pas de jumeau : au bureau, le nom ouvre la même fiche. Le CSS ne peut pas le tirer de ce lien,
					// `util-table-row-open` couvre le rang depuis `.util-table-stack-action > a`, et un `a` ne peut pas envelopper la case.
					// Il précède la roue pour que celle-ci reste la dernière cellule, qui porte la marge de bord du tableau. Quand le
					// reste dû tient le bout de la première rangée, il passe au bout de la seconde.
					$h .= '<div class="hide-md-up util-table-stack-action'.($has('remaining') ? ' util-table-stack-action-below' : '').'"><a href="'.self::url($eCustomer).'">'.\Asset::icon('chevron-right').'</a></div>';
					$h .= '<div class="text-end hide-sm-down">';
						if($retired === FALSE) {
							$h .= $this->getUpdate($eCustomer, $membershipCreate, $payment ? $eConfiguration : new Configuration());
						} else if($eCustomer->assertUpdate() and $eCustomer->acceptAmapRestore()) {
							$h .= $this->getRestore($eCustomer, 'list', 'btn-outline-primary', $eConfiguration->empty() ? 0.0 : $eCustomer['membershipDropped']);
							$h .= $eConfiguration->empty() ? '' : ' '.$this->getUpdateRetired($eCustomer, $eConfiguration);
						}
					$h .= '</div>';
					$h .= \main\DesignUi::getListSwipe($this->getSwipe($eCustomer, $eConfiguration->notEmpty()), 'div');
				$h .= '</div>';

			}

		$h .= '</div>';

		$h .= $this->getBatch($eStructure, $membershipCreate, $list, $eConfiguration);

		$h .= \util\TextUi::pagination($page, $cCustomer->getFound() / \selling\CustomerLib::NUMBER);

		return $h;

	}

	/**
	 * La période de l'adhésion retenue, par son mot : jusqu'à quand elle court, à partir de quand elle
	 * commence, ou quand elle a expiré, et dessous le renouvellement déjà enregistré.
	 */
	private static function getPeriod(Membership $eMembership, Membership $eMembershipNext): string {

		if($eMembership->empty()) {
			return '';
		}

		$date = fn(string $date) => \util\DateUi::numeric($date, \util\DateUi::DATE);

		if($eMembership->isEnded()) {
			return '<span class="color-muted">'.s("expirée le {date}", ['date' => $date($eMembership['endAt'])]).'</span>';
		}

		if($eMembership->isUpcoming()) {
			return s("à partir du {date}", ['date' => $date($eMembership['startAt'])]).'<div class="util-annotation">'.s("jusqu'au {date}", ['date' => $date($eMembership['endAt'])]).'</div>';
		}

		$h = s("jusqu'au {date}", ['date' => $date($eMembership['endAt'])]);

		if($eMembershipNext->notEmpty()) {
			$h .= '<div class="util-annotation">'.s("renouvelée jusqu'au {date}", ['date' => $date($eMembershipNext['endAt'])]).'</div>';
		}

		return $h;

	}

	/**
	 * L'état du règlement, celui de la colonne Règlement. Une cotisation à régler attend le bureau et reste
	 * une pastille ; une cotisation réglée se lit en texte au téléphone.
	 */
	private static function getPayment(?string $payment): string {

		return match($payment) {
			Membership::PAYMENT_DUE => '<span class="badge badge-dot badge-warning">'.s("À régler").'</span>',
			Membership::PAYMENT_PAID => '<span class="badge badge-dot badge-success badge-text-sm-down">'.s("Réglée").'</span>',
			Membership::PAYMENT_NONE => '<span class="color-muted">'.s("Sans cotisation").'</span>',
			NULL => ''
		};

	}

	/** Le même état en tête de la fiche, où aucune colonne ne dit que c'est celui de la cotisation. */
	private static function getPaymentNamed(string $payment): string {

		return match($payment) {
			Membership::PAYMENT_DUE => '<span class="badge badge-dot badge-warning">'.s("Cotisation à régler").'</span>',
			Membership::PAYMENT_PAID => '<span class="badge badge-dot badge-success badge-text-sm-down">'.s("Cotisation réglée").'</span>',
			Membership::PAYMENT_NONE => self::getPayment($payment)
		};

	}

	/**
	 * Ce qui reste dû, et dessous ce qui le compose : le nombre de cotisations quand l'adhésion en cours
	 * et son renouvellement sont dues ensemble, le renouvellement quand il est seul dû, ou le prix d'une
	 * cotisation réglée en partie.
	 */
	private static function getRemaining(\selling\Customer $eCustomer): string {

		$cMembershipDue = $eCustomer['cMembershipDue'];

		if($cMembershipDue->empty()) {
			return '';
		}

		$eMembershipDue = $cMembershipDue->first();

		$h = '<strong>'.\util\TextUi::money($eCustomer['membershipRemaining']).'</strong>';

		if($cMembershipDue->count() > 1) {
			$h .= '<div class="util-annotation">'.p("{value} cotisation", "{value} cotisations", $cMembershipDue->count()).'</div>';
		} else if($eMembershipDue->is($eCustomer['eMembership']) === FALSE) {
			$h .= '<div class="util-annotation">'.s("renouvellement").'</div>';
		} else if($eMembershipDue['partial']) {
			$h .= '<div class="util-annotation">'.s("sur {value}", \util\TextUi::money($eMembershipDue['sale']['priceIncludingVat'])).'</div>';
		}

		return $h;

	}

	/**
	 * La cellule de la case d'un rang, que la réponse à l'adresse écrite dans la liste retrouve par son
	 * identifiant. Elle se pose même sans case : au bureau, la grille place les cellules dans l'ordre, et
	 * le nom glisserait sinon dans la piste des cases ; au téléphone, `util-table-stack` retire une
	 * cellule vide de la rangée.
	 */
	private static function getSelectCell(\selling\Customer $eCustomer, array $batch): string {

		$h = '<div class="amap-customers-select" id="'.self::getSelectId($eCustomer).'">';
			if($batch !== []) {
				$h .= \main\DesignUi::getCheckbox('label', new \util\FormUi()->inputCheckbox('batch[]', $eCustomer['id'], [
					'oninput' => 'AmapCustomer.changeSelection()',
					'data-batch' => implode(' ', $batch)
				]));
			}
		$h .= '</div>';

		return $h;

	}

	public static function getSelectId(\selling\Customer $eCustomer): string {
		return 'amap-customer-select-'.$eCustomer['id'];
	}

	/**
	 * La cellule du nom d'un rang, que la réponse à l'adresse écrite dans la liste remplace. La marque de
	 * l'invitation l'envoie ou la renvoie, ce qu'un ancien adhérent n'accepte pas (`acceptAmapInvite()`).
	 * `$origin` est l'écran que la réponse retrouve : la liste, ou la fiche.
	 */
	public function getNameCell(\selling\Customer $eCustomer, string $origin): string {
		return '<div class="amap-customers-name" id="'.self::getNameId($eCustomer).'">'.$this->getName($eCustomer, $eCustomer['status'] === \selling\Customer::ACTIVE, $origin).'</div>';
	}

	public static function getNameId(\selling\Customer $eCustomer): string {
		return 'amap-customer-name-'.$eCustomer['id'];
	}

	public static function getWithoutId(string $filter): string {
		return 'amap-customer-'.$filter;
	}

	/**
	 * Les gestes de la barre de sélection que l'adhérent accepte : l'invitation
	 * (`selling\Customer::acceptAmapInvite()`), le renouvellement de l'adhésion qui arrive à son
	 * terme (`selling\Customer::acceptAmapRenew()`) tant que l'AMAP en enregistre, et la première
	 * adhésion, sur des adhérents qui n'en ont pas.
	 *
	 * `$payment` dit que la page a lu le règlement (`MembershipLib::fillPaymentForCustomers()`) : il
	 * ouvre les gestes de règlement et la première adhésion de la liste « Dans l'AMAP ».
	 *
	 * `$list` dit la liste « Dans l'AMAP », la seule qui propose la sortie de l'AMAP. Elle se lit sur
	 * la règle de la colonne Contrats (`contracts`, `CustomerLib::fillForList()`), la même que le
	 * panneau et l'écriture (`CustomerLib::prepareRetireCollection()`). Un adhérent qui a un contrat en
	 * cours porte `not-retire` : sa case reste, la barre le compte parmi ceux qui restent.
	 *
	 * Le même drapeau ouvre l'e-mail (`accept-email`) aux adhérents actifs qui ont une adresse : il ne
	 * part, lui aussi, que de la liste « Dans l'AMAP ». L'adhérent dont l'adhésion a expiré (`lapsed`,
	 * `CampaignLib::fillLapsed()`) n'y entre pas : la sélection ne lui écrit pas, la famille des adhésions
	 * non renouvelées le reprend, et le nombre du geste compte ainsi ceux qui recevront l'e-mail.
	 */
	public static function getBatchAccepted(\selling\Customer $eCustomer, bool $membershipCreate, bool $list = FALSE, bool $payment = FALSE): array {

		$batch = [];

		if($list) {
			$batch[] = ($eCustomer['contracts'] === 0) ? 'accept-retire' : 'not-retire';
		}

		if($eCustomer->acceptAmapInvite()) {
			$batch[] = 'accept-invite';
		}

		if(
			$membershipCreate and
			$eCustomer->acceptAmapRenew()
		) {
			$batch[] = 'accept-renew';
		}

		// La liste « Dans l'AMAP » propose l'adhésion à qui n'en a pas qui couvre le jour ni commence après.
		if($payment and $membershipCreate and $eCustomer['membershipPayment'] === NULL) {
			$batch[] = 'accept-create';
		}

		// Les gestes de règlement portent sur toutes les cotisations dues de l'adhérent, comme la colonne
		// Reste dû (`customer:doPayMembershipCollection`).
		if($payment and self::acceptMembershipPay($eCustomer)) {
			$batch[] = 'accept-pay';
		}

		if($payment and self::asksMembershipMethod($eCustomer)) {
			$batch[] = 'ask-method';
		}

		if($payment and self::acceptMembershipMethod($eCustomer)) {
			$batch[] = 'accept-method';
		}

		if(
			$list and
			$eCustomer['status'] === \selling\Customer::ACTIVE and
			$eCustomer['email'] !== NULL and
			$eCustomer['lapsed'] === FALSE
		) {
			$batch[] = 'accept-email';
		}

		return $batch;

	}

	/**
	 * « Marquer réglées » sur un adhérent : chacune de ses cotisations dues se marque réglée d'ici
	 * (`Membership::acceptPay()`), ou le fait avec un moyen à choisir (`Membership::acceptPayMethod()`), sinon l'écriture refuserait le lot. Lu sur ce que la liste a préparé
	 * (`MembershipLib::fillPaymentForCustomers()`), que seule la liste « Dans l'AMAP » lit.
	 */
	private static function acceptMembershipPay(\selling\Customer $eCustomer): bool {

		return (
			$eCustomer['cMembershipDue']->notEmpty() and
			$eCustomer['cMembershipDue']->contains(fn(Membership $eMembership) => (
				$eMembership->acceptPay() === FALSE and
				($eMembership->acceptPayMethod() === FALSE or $eMembership['eConfiguration']->getMethodsPay()->empty())
			)) === FALSE
		);

	}

	/**
	 * L'adhérent doit une cotisation sans moyen connu : « Marquer réglée » le demande, ou, dans une AMAP qui n'en
	 * accepte aucun, laisse la place au chemin de ses réglages.
	 */
	private static function asksMembershipMethod(\selling\Customer $eCustomer): bool {

		return $eCustomer['cMembershipDue']->contains(fn(Membership $eMembership) => (
			$eMembership->acceptPayMethod() and
			(self::acceptMembershipPay($eCustomer) or $eMembership['eConfiguration']->hasMethodManual() === FALSE)
		));

	}

	/** « Changer le moyen de règlement » sur un adhérent, sous la même règle (`Membership::acceptUpdateMethod()`). */
	private static function acceptMembershipMethod(\selling\Customer $eCustomer): bool {

		return (
			$eCustomer['cMembershipDue']->notEmpty() and
			$eCustomer['cMembershipDue']->contains(fn(Membership $eMembership) => $eMembership->acceptUpdateMethod() === FALSE) === FALSE
		);

	}

	/**
	 * Sous 576 px, le libellé d'un geste de la barre passe à la ligne à son premier blanc, et son nombre
	 * dessous : les gestes tiennent alors dans la largeur d'un téléphone, sans faire défiler la barre.
	 */
	private static function getBatchLabel(string $label, string $count): string {

		// Le saut n'a pas de jumeau : il coupe le libellé lui-même, qui reste un seul texte au bureau comme au
		// téléphone. Le CSS ne sait pas faire passer à la ligne entre deux mots choisis sans balise.
		$break = '<br class="hide-sm-up"/> ';

		return '<span>'.preg_replace('/ /', $break, $label, 1).$break.$count.'</span>';

	}

	private function getBatch(\structure\Structure $eStructure, bool $membershipCreate, bool $list, Configuration $eConfiguration): string {

		$count = fn(string $test) => ' '.\main\DesignUi::getCounter('', class: 'batch-item-count', attributes: ['data-batch-test' => $test, 'data-batch-contains' => 'count', 'data-batch-only' => 'hide']);

		$payment = ($list and $eConfiguration->notEmpty());

		$menu = $payment ? $this->getBatchPay($eConfiguration, $count) : '';

		$menu .= $list ? $this->getBatchEmail($eStructure, $count('accept-email')) : '';

		$menu .= '<a data-ajax="/amap/customer:doInviteCollection" data-confirm="'.s("Envoyer l'invitation aux adhérents sélectionnés ? Chacun reçoit un e-mail pour créer son compte.").'" data-batch-test="accept-invite" data-batch-contains="post" data-batch-not-contains="hide" class="batch-item">';
			$menu .= \Asset::icon('envelope');
			$menu .= self::getBatchLabel(s("Envoyer l'invitation"), $count('accept-invite'));
		$menu .= '</a>';

		if($membershipCreate) {
			$menu .= '<a data-ajax="/amap/customer:doRenewCollection" data-confirm="'.s("Renouveler l'adhésion des adhérents sélectionnés ? Chacun aura une cotisation à régler, au tarif de sa précédente adhésion.").'" data-batch-test="accept-renew" data-batch-contains="post" data-batch-not-contains="hide" class="batch-item">';
				$menu .= \Asset::icon('arrow-repeat');
				$menu .= self::getBatchLabel(s("Renouveler l'adhésion"), $count('accept-renew'));
			$menu .= '</a>';
		}

		if($payment and $membershipCreate) {
			$menu .= $this->getBatchCreate($count('accept-create'));
		}

		// La sortie ouvre son panneau (`retireCollection()`) sur toute la sélection et non sur ceux qui
		// l'acceptent : le panneau dit aussi qui reste, et pourquoi.
		$danger = $list ? $this->getBatchRetire($count('accept-retire')) : NULL;

		return \util\BatchUi::group('batch-amap-customer', $menu, $danger, title: s("Pour les adhérents sélectionnés"), hide: 'AmapCustomer.hideSelection()');

	}

	/**
	 * Les gestes de règlement de la barre. « Marquer réglées » règle aujourd'hui toutes les cotisations
	 * dues des adhérents cochés, sous le moyen que chaque ligne montre (`Membership::getPayMethod()`). Dès
	 * qu'une cotisation cochée n'en a pas, le même geste s'ouvre sur les moyens à choisir
	 * (`AmapCustomer.changeSelection()` montre une forme ou l'autre), et une AMAP qui n'en accepte aucun lit le
	 * chemin de ses réglages.
	 * « Changer le moyen de règlement » n'a rien à proposer sans un moyen qui se pose à la main.
	 */
	private function getBatchPay(Configuration $eConfiguration, \Closure $count): string {

		$h = '<a data-ajax="/amap/customer:doPayMembershipCollection" data-confirm="'.s("Marquer réglées aujourd'hui les cotisations des adhérents sélectionnés, chacune avec son moyen de règlement ?").'" data-batch-test="accept-pay" data-batch-contains="post" data-batch-not-contains="hide" data-pay-method="known" class="batch-item">';
			$h .= \Asset::icon('check-lg');
			$h .= self::getBatchLabel(s("Marquer réglées"), $count('accept-pay'));
		$h .= '</a>';

		if($eConfiguration->hasMethodManual() === FALSE) {

			$h .= '<a href="'.ConfigurationUi::urlMembership($eConfiguration['amap']).'" data-batch-test="ask-method" data-batch-not-contains="hide" class="batch-item">';
				$h .= \Asset::icon('gear-fill');
				$h .= '<span>'.s("Choisir les moyens de règlement acceptés").'</span>';
			$h .= '</a>';

		} else {

			$h .= '<a data-dropdown="top-start" data-batch-test="accept-pay" data-batch-not-contains="hide" data-pay-method="ask" class="batch-item">';
				$h .= \Asset::icon('check-lg');
				$h .= self::getBatchLabel(s("Marquer réglées"), $count('accept-pay'));
			$h .= '</a>';

			$h .= '<div class="dropdown-list">';
				$h .= '<div class="dropdown-title">'.s("Moyen de règlement reçu").'</div>';
				foreach($eConfiguration->getMethodsPay() as $eMethod) {
					$h .= '<a data-ajax="/amap/customer:doPayMembershipCollection" data-batch-test="accept-pay" data-batch-contains="post" post-method="'.$eMethod['id'].'" data-confirm="'.s("Marquer réglées aujourd'hui les cotisations des adhérents sélectionnés ? Celles qui ont déjà un moyen de règlement le gardent.").'" class="dropdown-item">'.\payment\MethodUi::getName($eMethod).'</a>';
				}
			$h .= '</div>';

		}

		if($eConfiguration->hasMethodManual()) {

			$h .= '<a data-dropdown="top-start" data-batch-test="accept-method" data-batch-not-contains="hide" class="batch-item">';
				$h .= \Asset::icon('cash-coin');
				$h .= self::getBatchLabel(s("Changer le moyen de règlement"), $count('accept-method'));
			$h .= '</a>';

			$h .= '<div class="dropdown-list">';
				$h .= '<div class="dropdown-title">'.s("Changer le moyen de règlement").'</div>';
				foreach($eConfiguration['cMethodAccepted'] as $eMethod) {
					$h .= '<a data-ajax="/amap/customer:doUpdateMembershipMethodCollection" data-batch-test="accept-method" data-batch-contains="post" post-method="'.$eMethod['id'].'" class="dropdown-item">'.\payment\MethodUi::getName($eMethod).'</a>';
				}
			$h .= '</div>';

		}

		return $h;

	}

	/**
	 * « Écrire un e-mail » ouvre la page d'écriture d'une campagne aux adhérents cochés qui ont une
	 * adresse (`selling\Campaign::AMAP_SELECTION`). C'est une page entière et non un panneau :
	 * `Ajax.Navigation` la charge et pose son adresse dans l'historique.
	 */
	private function getBatchEmail(\structure\Structure $eStructure, string $count): string {

		$eCampaign = new \selling\Campaign([
			'structure' => $eStructure,
			'source' => \selling\Campaign::AMAP_SELECTION
		]);

		if($eCampaign->assertCreate() === FALSE) {
			return '';
		}

		$h = '<a data-ajax="'.\selling\CampaignUi::urlCreate($eCampaign).'" data-ajax-method="get" data-ajax-class="Ajax.Navigation" data-batch-test="accept-email" data-batch-contains="get" data-batch-not-contains="hide" class="batch-item">';
			$h .= \Asset::icon('send');
			$h .= self::getBatchLabel(s("Écrire un e-mail"), $count);
		$h .= '</a>';

		return $h;

	}

	/**
	 * « Enregistrer l'adhésion » ouvre le panneau du lot (`MembershipUi::createCollection()`), sur la
	 * forme de « Modifier le créneau » des distributions : la période, le tarif, le moyen et « Réglée »
	 * s'y choisissent pour toute la sélection.
	 */
	private function getBatchCreate(string $count): string {

		$h = '<a data-ajax="/amap/customer:createMembershipCollection" data-ajax-method="get" data-batch-test="accept-create" data-batch-contains="get" data-batch-not-contains="hide" class="batch-item">';
			$h .= \Asset::icon('plus-circle');
			$h .= self::getBatchLabel(s("Enregistrer l'adhésion"), $count);
		$h .= '</a>';

		return $h;

	}

	/**
	 * « Sortir de l'AMAP » soumet le formulaire de la barre, qui porte toute la sélection
	 * (`data-ajax-submit`, forme de `accounting/journal/ui/Journal.u.php:1105`), et se cache quand aucun
	 * adhérent coché ne l'accepte.
	 */
	private function getBatchRetire(string $count): string {

		$h = '<a data-ajax-submit="/amap/customer:retireCollection" data-ajax-method="get" data-batch-test="accept-retire" data-batch-not-contains="hide" class="batch-item">';
			$h .= \Asset::icon('box-arrow-right');
			$h .= self::getBatchLabel(s("Sortir de l'AMAP"), $count);
		$h .= '</a>';

		return $h;

	}

	/**
	 * Les producteurs dont l'adhérent tient un contrat, par leur logo, et combien de contrats. Leurs
	 * noms s'écrivent sur la fiche, dans l'onglet Contrats : la cellule n'a pas la largeur de les
	 * écrire tous, et une info-bulle ne se voit pas au doigt. Sous 1200 px, les logos se retirent et le
	 * nombre reste : la liste n'a plus la largeur de ses colonnes de règlement à côté d'eux.
	 */
	protected function getContracts(\Collection $cProducer, int $contracts): string {

		if($contracts === 0) {
			return '';
		}

		$h = '<div class="amap-customers-producers hide-lg-down">';
			foreach($cProducer as $eProducer) {
				$h .= ProducerUi::getLogo($eProducer['producer']);
			}
		$h .= '</div>';
		$h .= '<div class="util-annotation">'.p("{value} contrat", "{value} contrats", $contracts).'</div>';

		return $h;

	}

	protected function getVolunteerNext(Volunteer $eVolunteer): string {

		if($eVolunteer->empty()) {
			return '';
		}

		$h = SubscriptionUi::getMemberDate($eVolunteer['duty']['distribution']);
		$h .= '<div class="util-annotation amap-customers-duty">'.encode($eVolunteer['duty']['name']).'</div>';

		return $h;

	}

	/**
	 * La prochaine absence et le nombre des suivantes, qui se lisent toutes sur la fiche : la colonne
	 * tient sur une ligne. Sous 1200 px, la date perd son jour de la semaine.
	 */
	protected function getAbsentDates(\Collection $cDistribution): string {

		if($cDistribution->empty()) {
			return '';
		}

		$h = SubscriptionUi::getMemberDate($cDistribution->first(), 'hide-lg-down');

		if($cDistribution->count() > 1) {
			$h .= ' <strong>+'.($cDistribution->count() - 1).'</strong>';
		}

		return $h;

	}

	/**
	 * Le nom d'un adhérent, suivi du disque de Ouvretaferme quand un compte est rattaché à sa fiche, sur
	 * la liste des adhérents et dans la complétion des référents. Le disque se lit sur le rattachement et
	 * jamais sur l'adresse : il ne dit pas qu'une adresse saisie par le bureau a un compte.
	 */
	public static function getNameWithLogo(\selling\Customer $eCustomer): string {

		$name = encode($eCustomer->getName());

		return $eCustomer['user']->empty() ? $name : \main\DesignUi::getOtfName($name);

	}

	/**
	 * Le nom suivi du disque quand un compte est rattaché (`getNameWithLogo()`), puis l'adresse, sur une
	 * ligne coupée par des points de suspension. Une invitation en cours prend la place de l'adresse, à
	 * qui elle est partie (`getInviteBadge()`). L'adresse entière se lit sur la fiche, sans info-bulle,
	 * qui ne se voit pas au doigt. Sous 576 px, la ligne ne reste que pour l'invitation.
	 *
	 * Sans adresse, « sans adresse e-mail » ouvre le champ sur place (`getEmailField()`) quand le bureau
	 * peut écrire la fiche d'un adhérent actif.
	 */
	protected function getName(\selling\Customer $eCustomer, bool $withInvite, string $origin): string {

		$invite = $withInvite ? $this->getInviteBadge($eCustomer) : '';

		$h = '<a href="'.self::url($eCustomer).'" class="util-list-subject">'.self::getNameWithLogo($eCustomer).'</a>';

		if($invite !== '') {
			$h .= '<div class="util-annotation">'.$invite.'</div>';
		} else if($eCustomer['email'] !== NULL) {
			$h .= '<div class="util-annotation hide-xs-down util-text-ellipsis">'.encode($eCustomer['email']).'</div>';
		} else if($withInvite and $eCustomer->assertUpdate()) {
			$h .= '<div class="util-annotation hide-xs-down">'.$this->getEmailField($eCustomer, $origin).'</div>';
		} else {
			$h .= '<div class="util-annotation hide-xs-down">'.s("sans adresse e-mail").'</div>';
		}

		return $h;

	}

	/**
	 * L'adresse écrite sur place (`customer:doUpdateEmail`) : la sortie du champ enregistre comme Entrée,
	 * Échap abandonne, et le champ prend la largeur de la colonne, une adresse étant plus longue qu'un
	 * nombre. Dans une liste, le champ ne s'ouvre que sur un adhérent sans adresse, et la réponse remplace
	 * la cellule du nom. Sur la fiche (`$origin` à `customer`), l'adresse saisie s'ouvre au clic comme
	 * l'adresse absente.
	 */
	public function getEmailField(\selling\Customer $eCustomer, string $origin): string {

		$form = new \util\FormUi();

		$field = '<div data-wrapper="email">'.$form->dynamicField($eCustomer, 'email').'</div>';

		if($origin === 'customer') {
			$view = ($eCustomer['email'] === NULL)
				? \main\QuickInlineUi::action(s("Ajouter une adresse e-mail"))
				: \main\QuickInlineUi::open('<span class="text-break">'.encode($eCustomer['email']).'</span>');
		} else {
			$view = \main\QuickInlineUi::action(s("Ajouter une adresse e-mail"));
		}

		return \main\QuickInlineUi::get(
			self::getFieldId($eCustomer, 'email'),
			$view,
			'/amap/customer:doUpdateEmail',
			['id' => $eCustomer['id'], 'origin' => $origin],
			$field,
			submitOnBlur: TRUE,
			class: 'util-quick-inline-fill'
		);

	}

	/**
	 * Le téléphone écrit sur la fiche (`customer:doUpdatePhone`), sous la forme de l'adresse, le champ à
	 * la largeur de la colonne : la réponse remplace la boite, rien d'autre de la fiche ne lisant le numéro.
	 */
	public function getPhoneField(\selling\Customer $eCustomer): string {

		$form = new \util\FormUi();

		return \main\QuickInlineUi::get(
			self::getFieldId($eCustomer, 'phone'),
			($eCustomer['phone'] === NULL) ? \main\QuickInlineUi::action(s("Ajouter un numéro")) : \main\QuickInlineUi::open(encode($eCustomer['phone'])),
			'/amap/customer:doUpdatePhone',
			['id' => $eCustomer['id']],
			'<div data-wrapper="phone">'.$form->dynamicField($eCustomer, 'phone').'</div>',
			submitOnBlur: TRUE,
			class: 'util-quick-inline-fill'
		);

	}

	public static function getFieldId(\selling\Customer $eCustomer, string $property): string {
		return 'amap-customer-'.$property.'-'.$eCustomer['id'];
	}

	/**
	 * `origin` dit à l'action d'où part le geste : réintégrer le dernier retiré depuis l'onglet des
	 * retirés mène à la liste, depuis la fiche la recharge.
	 *
	 * Avec une adresse e-mail, le geste passe par le panneau qui demande s'il faut prévenir l'adhérent (`restore()`).
	 * Sans adresse, il ne se confirme que s'il abandonne une cotisation (`$dropped`) : le montant quitte « à encaisser »
	 * avec lui, et plus aucun écran ne le demande.
	 */
	protected function getRestore(\selling\Customer $eCustomer, string $origin, string $btn, float $dropped): string {

		if($eCustomer['email'] !== NULL) {
			return '<a href="'.self::urlRestore($eCustomer, $origin).'" class="btn '.$btn.'">'.s("Réintégrer").'</a>';
		}

		$confirm = ($dropped > 0.0) ? ' data-confirm="'.s("Réintégrer {name} ? Sa cotisation, qui reste à régler pour {amount}, ne sera plus demandée.", [
			'name' => encode($eCustomer->getName()),
			'amount' => \util\TextUi::money($dropped)
		]).'"' : '';

		return '<a data-ajax="/amap/customer:doRestore" post-id="'.$eCustomer['id'].'" post-origin="'.$origin.'"'.$confirm.' class="btn '.$btn.'">'.s("Réintégrer").'</a>';

	}

	/**
	 * L'état du compte sur la fiche : l'invitation de la liste (`getInviteBadge()`), avec sa date, et son
	 * adresse quand elle n'est plus celle de la fiche. Le compte rattaché, la liste le dit par le disque
	 * qui suit le nom (`getName()`), la fiche par « Rattaché ». Une invitation expirée se lit sur la
	 * fiche, et « Inviter » revient avec elle dans la roue.
	 *
	 * Rien ne dit « sans compte » : le bureau ne sait pas si l'adresse a déjà un compte, et ne doit pas
	 * l'apprendre. Seule la personne rattache son compte, en acceptant l'invitation.
	 */
	protected function getAccount(\selling\Customer $eCustomer): string {

		if($eCustomer['user']->notEmpty()) {
			return s("Rattaché");
		}

		$eInvite = $eCustomer['invite'];

		if($eInvite->empty()) {
			return '';
		}

		$date = \util\DateUi::numeric($eInvite['expiresAt']);

		if($eInvite->acceptExpired() === FALSE) {
			return s("Invitation expirée le {date}", ['date' => $date]);
		}

		$h = '<span class="badge badge-outline badge-info">'.s("Invitation envoyée").'</span>';

		if(
			$eInvite['email'] === NULL or
			($eCustomer['email'] !== NULL and $eInvite->acceptEmail($eCustomer['email']))
		) {
			$h .= ' · '.s("valable jusqu'au {date}", ['date' => $date]);
		} else {
			$h .= ' · '.s("envoyée à {email}, valable jusqu'au {date}", ['email' => encode($eInvite['email']), 'date' => $date]);
		}

		return $h;

	}

	/**
	 * Dans la liste, l'invitation en cours, à la place de l'adresse. Elle porte le geste que la roue
	 * nomme « Renvoyer l'invitation », vers le même panneau, qui remplace l'invitation en cours ; sans
	 * adresse ou sans droit, elle ne se clique pas mais garde la forme d'un bouton. Un adhérent sans
	 * invitation s'invite par la roue, ou à plusieurs par la barre de sélection.
	 */
	private function getInviteBadge(\selling\Customer $eCustomer): string {

		$eInvite = $eCustomer['invite'];

		if(
			$eCustomer['user']->notEmpty() or
			$eInvite->empty() or
			$eInvite->acceptExpired() === FALSE
		) {
			return '';
		}

		if($eCustomer->assertUpdate() and $eCustomer->acceptAmapInvite()) {
			return '<a href="'.self::urlInvite($eCustomer).'" class="btn btn-badge btn-sm badge badge-outline badge-info">'.s("Invitation envoyée").'</a>';
		}

		return '<span class="btn btn-badge btn-sm btn-readonly badge badge-outline badge-info">'.s("Invitation envoyée").'</span>';

	}

	/**
	 * Inviter et renvoyer sont un même geste (`selling\Customer::acceptAmapInvite()`), que l'invitation
	 * en cours nomme : sans elle, ou expirée, c'est « Inviter ».
	 */
	public static function isInvitable(\selling\Customer $eCustomer): bool {

		return (
			$eCustomer->acceptAmapInvite() and
			($eCustomer['invite']->empty() or $eCustomer['invite']->acceptExpired() === FALSE)
		);

	}

	/**
	 * Une invitation en cours se renvoie : `InviteLib::create()` la remplace par une nouvelle, à
	 * l'adresse de la fiche. Expirée, c'est « Inviter » qui revient.
	 */
	public static function isResendable(\selling\Customer $eCustomer): bool {

		return (
			$eCustomer->acceptAmapInvite() and
			$eCustomer['invite']->notEmpty() and
			$eCustomer['invite']->acceptExpired()
		);

	}

	/**
	 * Le plateau du glissé, au téléphone, où la roue est cachée : les deux gestes que la liste sert à relancer,
	 * la cotisation notée réglée quand son moyen est connu et l'invitation à ouvrir le compte, sous les gardes
	 * de la roue. Les autres restent sur la fiche. Un ancien adhérent garde le premier tant qu'il doit sa
	 * cotisation (`getUpdateRetired()`), et `isInvitable()` lui ferme le second.
	 */
	private function getSwipe(\selling\Customer $eCustomer, bool $payment): string {

		if($eCustomer->assertUpdate() === FALSE) {
			return '';
		}

		$h = '';

		if($payment and self::asksMembershipMethod($eCustomer) === FALSE and self::acceptMembershipPay($eCustomer)) {
			$h .= \main\DesignUi::getListSwipeAction('check-lg', s("Marquer réglée"), 'success', self::getPayAttributes($eCustomer));
		}

		if(self::isInvitable($eCustomer)) {
			$h .= \main\DesignUi::getListSwipeAction('envelope', s("Inviter"), 'secondary', attr('href', self::urlInvite($eCustomer)));
		} else if(self::isResendable($eCustomer)) {
			$h .= \main\DesignUi::getListSwipeAction('envelope', s("Renvoyer l'invitation"), 'secondary', attr('href', self::urlInvite($eCustomer)));
		}

		return $h;

	}

	/** « Marquer réglée » sur les cotisations dues d'un adhérent dont le moyen est connu, à la date du jour. */
	private static function getPayAttributes(\selling\Customer $eCustomer): string {

		$confirm = p("Noter la cotisation réglée aujourd'hui ?", "Noter les {value} cotisations réglées aujourd'hui ?", $eCustomer['cMembershipDue']->count());

		return 'data-ajax="/amap/customer:doPayMembershipCollection" post-ids="'.$eCustomer['id'].'" data-confirm="'.$confirm.'"';

	}

	/**
	 * La roue d'une ligne, forme de `selling\CustomerUi::getUpdate()` ; la fiche a les mêmes gestes en disques
	 * (`getActions()`). Ses entrées ouvrent des actions gardées comme la modification de la fiche.
	 * L'invitation y est quand l'adhérent peut la recevoir ; plusieurs adhérents s'invitent depuis la barre
	 * de sélection.
	 *
	 * Quand la liste a lu le règlement, `$eConfiguration` (`MembershipLib::getPayConfiguration()`)
	 * ouvre les gestes de l'adhésion retenue : marquer réglées ses cotisations dues, en changer le moyen,
	 * modifier ou supprimer l'adhésion. Un geste fermé par l'état de l'adhésion reste une entrée
	 * désactivée qui dit pourquoi, comme sur la roue de chaque adhésion de la fiche
	 * (`MembershipUi::getHistory()`).
	 */
	protected function getUpdate(\selling\Customer $eCustomer, bool $membershipCreate, Configuration $eConfiguration): string {

		if($eCustomer->assertUpdate() === FALSE) {
			return '';
		}

		$items = '<a href="'.self::urlUpdate($eCustomer).'" class="dropdown-item">'.s("Modifier ses coordonnées").'</a>';
		if(self::isInvitable($eCustomer)) {
			$items .= '<a href="'.self::urlInvite($eCustomer).'" class="dropdown-item">'.s("Inviter à ouvrir son compte").'</a>';
		} else if(self::isResendable($eCustomer)) {
			$items .= '<a href="'.self::urlInvite($eCustomer).'" class="dropdown-item">'.s("Renvoyer l'invitation").'</a>';
		}
		if($membershipCreate) {
			$items .= '<a href="'.MembershipUi::urlCreateForCustomer($eCustomer).'" class="dropdown-item">'.s("Enregistrer une adhésion").'</a>';
		}
		$items .= self::getDutyItem($eCustomer);

		$payment = $eConfiguration->notEmpty();

		if($payment) {
			$items .= $this->getUpdatePayment($eCustomer, $eConfiguration);
		}

		$items .= '<div class="dropdown-divider"></div>';
		$items .= '<div class="dropdown-subtitle">'.\Asset::icon('exclamation-circle').'  '.s("Zone de danger").'  '.\Asset::icon('exclamation-circle').'</div>';
		if(
			$payment and
			$eCustomer['eMembership']->notEmpty() and
			$eCustomer['eMembership']->canUpdate()
		) {
			$items .= MembershipUi::getDeleteItem($eCustomer['eMembership'], $eCustomer, self::hasSeveralMemberships($eCustomer));
		}
		$items .= '<a href="'.self::urlRetire($eCustomer, 'list').'" class="dropdown-item">'.s("Sortir de l'AMAP").'</a>';

		return \main\DesignUi::getGear($items, encode($eCustomer->getName()));

	}

	/**
	 * Les gestes de la fiche, en disques, sur la forme de la fiche d'un client
	 * (`selling\CustomerUi::getActions()`) et sous les gardes de la roue d'une ligne (`getUpdate()`). Rien sur
	 * une fiche retirée, qui n'a que son retour, en tête.
	 */
	protected function getActions(\selling\Customer $eCustomer, bool $membershipCreate): string {

		if(
			$eCustomer['status'] === \selling\Customer::INACTIVE or
			$eCustomer->assertUpdate() === FALSE
		) {
			return '';
		}

		$h = \main\DesignUi::getDiscLink(s("Modifier ses coordonnées"), 'pencil', ['href' => self::urlUpdate($eCustomer)]);

		if(self::isInvitable($eCustomer)) {
			$h .= \main\DesignUi::getDiscLink(s("Inviter à ouvrir son compte"), 'envelope', ['href' => self::urlInvite($eCustomer)]);
		} else if(self::isResendable($eCustomer)) {
			$h .= \main\DesignUi::getDiscLink(s("Renvoyer l'invitation"), 'envelope', ['href' => self::urlInvite($eCustomer)]);
		}

		if($membershipCreate) {
			$h .= \main\DesignUi::getDiscLink(s("Enregistrer une adhésion"), 'person-vcard', ['href' => MembershipUi::urlCreateForCustomer($eCustomer)]);
		}

		$h .= \main\DesignUi::getDiscMore(
			self::getDutyItem($eCustomer),
			'<a href="'.self::urlRetire($eCustomer, 'customer').'" class="dropdown-item">'.s("Sortir de l'AMAP").'</a>'
		);

		return '<div class="util-record-actions util-discs">'.$h.'</div>';

	}

	/**
	 * « Dispenser des permanences » ou son retour. `dutyExempt` est NULL quand l'AMAP ne tient pas les
	 * permanences : rien à dispenser.
	 */
	private static function getDutyItem(\selling\Customer $eCustomer): string {

		return match($eCustomer['dutyExempt']) {
			NULL => '',
			TRUE => '<a data-ajax="/amap/customer:doUnexemptDuties" post-id="'.$eCustomer['id'].'" class="dropdown-item">'.s("Retirer la dispense des permanences").'</a>',
			FALSE => '<a data-ajax="/amap/customer:doExemptDuties" post-id="'.$eCustomer['id'].'" class="dropdown-item">'.s("Dispenser des permanences").'</a>'
		};

	}

	/**
	 * Les gestes de règlement de la roue d'une ligne : la modification de l'adhésion retenue, « Marquer
	 * réglée » sur toutes les cotisations dues de l'adhérent, confirmé comme le règlement d'une échéance
	 * (`SubscriptionPaymentUi`), puis les moyens à poser sur les cotisations dues, sous leur titre.
	 */
	private function getUpdatePayment(\selling\Customer $eCustomer, Configuration $eConfiguration): string {

		$eMembership = $eCustomer['eMembership'];

		$h = '';

		if(
			$eMembership->notEmpty() and
			$eMembership->canUpdate()
		) {
			$h .= MembershipUi::getUpdateItem($eMembership, self::hasSeveralMemberships($eCustomer));
		}

		$h .= $this->getPayItem($eCustomer, $eConfiguration);
		$h .= $this->getMethodItems($eCustomer, $eConfiguration);

		return ($h === '') ? '' : '<div class="dropdown-divider"></div>'.$h;

	}

	/**
	 * L'adhérent a-t-il une autre adhésion que celle de sa ligne, à venir ou encore due : les gestes de la roue ne
	 * touchent alors pas tous la même, et chacun dit sa période.
	 */
	private static function hasSeveralMemberships(\selling\Customer $eCustomer): bool {

		return (
			$eCustomer['eMembershipNext']->notEmpty() or
			$eCustomer['cMembershipDue']->contains(fn(Membership $eMembership) => $eMembership->is($eCustomer['eMembership']) === FALSE)
		);

	}

	/** Le titre des moyens d'un geste de la roue et, dessous, les périodes qu'il touche. */
	private static function getMethodTitle(string $label, \selling\Customer $eCustomer): string {

		$periods = self::getDuePeriods($eCustomer);

		$h = '<div class="dropdown-subtitle">'.$label;
			if($periods !== '') {
				$h .= '<div class="util-item-more amap-customers-period">'.$periods.'</div>';
			}
		$h .= '</div>';

		return $h;

	}

	/** La période de chaque cotisation que l'adhérent doit, que « Marquer réglée » et le changement de moyen touchent ensemble. */
	private static function getDuePeriods(\selling\Customer $eCustomer): string {

		if(self::hasSeveralMemberships($eCustomer) === FALSE) {
			return '';
		}

		return implode('<br/>', $eCustomer['cMembershipDue']->makeArray(fn(Membership $eMembership) => MembershipUi::getPeriod($eMembership)));

	}

	/** La roue d'un ancien adhérent, qui n'a que les gestes de la cotisation qu'il doit encore. */
	private function getUpdateRetired(\selling\Customer $eCustomer, Configuration $eConfiguration): string {

		$items = $this->getPayItem($eCustomer, $eConfiguration).$this->getMethodItems($eCustomer, $eConfiguration);

		return ($items === '') ? '' : \main\DesignUi::getGear($items, encode($eCustomer->getName()));

	}

	private function getPayItem(\selling\Customer $eCustomer, Configuration $eConfiguration): string {

		$ask = self::asksMembershipMethod($eCustomer);

		if($ask and $eConfiguration->hasMethodManual() === FALSE) {
			return '<a href="'.ConfigurationUi::urlMembership($eConfiguration['amap']).'" class="dropdown-item">'.s("Choisir les moyens de règlement acceptés").'</a>';
		}

		if(self::acceptMembershipPay($eCustomer) === FALSE) {
			return '';
		}

		if($ask === FALSE) {
			return '<a '.self::getPayAttributes($eCustomer).' class="dropdown-item">'.MembershipUi::getItem(s("Marquer réglée"), self::getDuePeriods($eCustomer)).'</a>';
		}

		$count = $eCustomer['cMembershipDue']->count();

		$h = self::getMethodTitle(s("Marquer réglée avec"), $eCustomer);
		foreach($eConfiguration->getMethodsPay() as $eMethod) {

			$confirm = p("Noter la cotisation réglée aujourd'hui par {method} ?", "Noter les {value} cotisations réglées aujourd'hui par {method} ?", $count, ['method' => \payment\MethodUi::getNameInSentence($eMethod)]);

			$h .= '<a data-ajax="/amap/customer:doPayMembershipCollection" post-ids="'.$eCustomer['id'].'" post-method="'.$eMethod['id'].'" post-replace="1" data-confirm="'.$confirm.'" class="dropdown-item">'.\payment\MethodUi::getName($eMethod).'</a>';

		}

		return $h;

	}

	private function getMethodItems(\selling\Customer $eCustomer, Configuration $eConfiguration): string {

		if(
			$eConfiguration->hasMethodManual() === FALSE or
			self::acceptMembershipMethod($eCustomer) === FALSE
		) {
			return '';
		}

		$h = self::getMethodTitle(s("Changer le moyen de règlement"), $eCustomer);
		foreach($eConfiguration['cMethodAccepted'] as $eMethod) {
			$h .= '<a data-ajax="/amap/customer:doUpdateMembershipMethodCollection" post-ids="'.$eCustomer['id'].'" post-method="'.$eMethod['id'].'" class="dropdown-item">'.\payment\MethodUi::getName($eMethod).'</a>';
		}

		return $h;

	}

	protected function getEmpty(\structure\Structure $eStructure): string {

		$buttons = '';

		$create = new \selling\Customer(['structure' => $eStructure])->acceptAmapCreate();

		if($create) {
			$buttons .= '<a href="'.self::urlCreate($eStructure).'" class="btn btn-primary">'.\Asset::icon('person-plus').' '.s("Ajouter un adhérent").'</a>';
			$buttons .= CustomerLinkUi::getButton($eStructure, 'btn btn-outline-primary');
			$buttons .= '<a href="/selling/csv:importCustomers?id='.$eStructure['id'].'" class="btn btn-outline-primary">'.s("Importer un tableur").'</a>';
		}

		// Sans adhérent actif, l'étape des adhérents reste à faire (`StartLib::getDone()`) : le bloc
		// de la mise en route est toujours sur le tableau de bord.
		$buttons .= '<a href="'.\structure\StructureUi::urlAmapDashboard($eStructure).'" class="btn btn-outline-primary">'.s("Reprendre la mise en route").'</a>';

		// La mise en route seule est une sortie : le bloc n'invite que là où l'ajout est ouvert
		return \main\DesignUi::getBlockEmpty(
			s("Aucun adhérent pour l'instant"),
			s("Chacun peut recevoir une invitation à ouvrir son compte, dès qu'il a une adresse e-mail."),
			$buttons,
			cta: $create
		);

	}

	/**
	 * La fiche saisie est toujours neuve, donc un foyer de plus : il se pèse contre la capacité comme
	 * à l'acceptation d'une demande, avant d'enregistrer, et rien n'empêche le bureau de dépasser.
	 */
	public function create(\selling\Customer $eCustomer, Configuration $eConfiguration, int $households): \Panel {

		\Asset::js('amap', 'customer.js');

		$eStructure = $eCustomer['structure'];

		$form = new \util\FormUi();

		$h = $form->openAjax('/amap/customer:doCreate');

			$consequences = MembershipRequestUi::getCapacityConsequences($eConfiguration, $households + 1);

			if($consequences !== []) {
				$h .= \main\DesignUi::getWeigh('info', 'person-plus', NULL, NULL, $consequences, [], NULL);
			}

			$links = [
				'import' => '<a href="/selling/csv:importCustomers?id='.$eStructure['id'].'">',
				'link' => '<a href="'.CustomerLinkUi::urlCreate($eStructure).'">'
			];

			$h .= \main\DesignUi::getCallout(
				'info',
				CustomerLinkUi::hasButton($eStructure) ?
					s("Plusieurs adhérents à ajouter ? <import>Importer un tableur</import> ou <link>ajouter depuis mes clients</link>", $links) :
					s("Plusieurs adhérents à ajouter ? <import>Importer un tableur</import>", $links),
				'mb-1'
			);

			$h .= $form->asteriskInfo();

			$h .= $form->hidden('structure', $eStructure);

			$h .= $form->dynamicGroups($eCustomer, ['firstName', 'lastName*']);
			$h .= $form->dynamicGroup($eCustomer, 'email', function(\PropertyDescriber $d) {
				$d->attributes = ['oninput' => 'AmapCustomer.toggleInvite(this)'];
			});
			$h .= $form->dynamicGroup($eCustomer, 'phone');

			$h .= $form->group(
				content: $form->checkbox('invite', 1, [
					'disabled' => 'disabled',
					'callbackLabel' => fn($input) => $input.' '.s("Lui envoyer une invitation à ouvrir son compte")
				])
			);

			// Un formulaire ajax ne poste pas le bouton cliqué (`Element.prototype.form()`, `lime.js`) : le
			// second bouton porte `next` par `data-ajax-submit`, et le premier passe par le même chemin pour
			// retirer le `next` qu'un essai refusé du second laisserait dans le formulaire. Les deux sont des
			// boutons d'envoi, pour que le liseré d'un refus (`.form-error [type="submit"]`, `form.css`) marque
			// aussi celui qu'on a cliqué ; Entrée reste sur « Ajouter », premier bouton d'envoi du formulaire.
			$h .= $form->group(
				content: $form->submit(s("Ajouter"), ['data-ajax-submit' => '/amap/customer:doCreate']).' '.
					$form->submit(s("Ajouter et saisir le suivant"), ['data-ajax-submit' => '/amap/customer:doCreate', 'post-next' => 1, 'class' => 'btn btn-outline-primary'])
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-amap-customer-create',
			title: s("Ajouter un adhérent"),
			subTitle: \structure\StructureUi::getPanelHeader($eStructure),
			body: $h
		);

	}

	/**
	 * La tête de la fiche ramène à la liste d'où l'adhérent se lit, celle de son état. Un retiré n'a
	 * qu'un geste, le réintégrer ; un adhérent s'inscrit à un contrat ouvert, et ses autres gestes
	 * sont les disques de la fiche (`getActions()`).
	 *
	 * L'adhésion n'y porte que son état, en entier : rien autour ne dit qu'il s'agit d'elle. Ses dates
	 * sont la période de « Adhésions », sur le même écran (`MembershipUi::getHistory()`), et ne se
	 * lisent pas deux fois.
	 */
	public function getOneTitle(\selling\Customer $eCustomer, bool $membership, int $level = 1): string {

		$retired = ($eCustomer['status'] === \selling\Customer::INACTIVE);

		$create = '';

		if($retired) {
			if($eCustomer->assertUpdate() and $eCustomer->acceptAmapRestore()) {
				$create = $this->getRestore($eCustomer, 'customer', 'btn-secondary', $membership ? $eCustomer['membershipDropped'] : 0.0);
			}
		} else {
			$create = $this->getEnroll($eCustomer);
		}

		// L'état de l'adhésion est celui de la colonne Règlement de la liste, et une adhésion échue, que la
		// liste dit dans sa période, le dit ici en pastille. Un ancien adhérent n'en a un que tant qu'il doit
		// sa cotisation.
		if($retired) {
			$state = self::getRetiredBadge();
			if($membership and $eCustomer['membershipPayment'] !== NULL) {
				$state .= ' '.self::getPaymentNamed($eCustomer['membershipPayment']);
			}
		} else if($membership === FALSE or $eCustomer['eMembership']->empty()) {
			$state = '';
		} else if($eCustomer['membershipPayment'] === NULL) {
			$state = '<span class="badge badge-neutral">'.s("Adhésion expirée").'</span>';
		} else {
			$state = self::getPaymentNamed($eCustomer['membershipPayment']);
		}

		return \main\DesignUi::getPageHeader(
			encode($eCustomer->getName()),
			state: $state,
			back: self::urlListByStatus($eCustomer['structure'], $eCustomer['status']),
			create: $create,
			backLabel: s("Adhérents"),
			level: $level
		);

	}

	/**
	 * Les contrats où l'adhérent peut être inscrit ce jour-là (`cContractEnroll`, posé par la page),
	 * vers l'écran d'inscription du collectif qui le trouve déjà choisi. Rien sans contrat ouvert.
	 */
	protected function getEnroll(\selling\Customer $eCustomer): string {

		if($eCustomer['cContractEnroll']->empty()) {
			return '';
		}

		$h = '<a data-dropdown="bottom-end" class="btn btn-secondary dropdown-toggle">'.\main\DesignUi::getActionLabel('person-plus', s("Inscrire à un contrat")).'</a>';
		$h .= '<div class="dropdown-list">';
			$h .= '<div class="dropdown-title">'.s("Ouverts à la souscription").'</div>';
			foreach($eCustomer['cContractEnroll'] as $eContract) {
				$h .= '<a href="'.SubscriptionUi::urlEnrollForCustomer($eContract, $eCustomer).'" class="dropdown-item">'.encode($eContract['name']).'</a>';
			}
		$h .= '</div>';

		return $h;

	}

	/**
	 * La tête de la fiche d'un adhérent : ses coordonnées et son appartenance à l'AMAP. Ses
	 * souscriptions, ses permanences et ses absences suivent en onglets (`getOneTabs()`).
	 *
	 * Elle s'ouvre sur ce qu'un bureau cherche d'abord au téléphone : les contrats en cours, et les
	 * permanences, qui se taisent quand l'AMAP ne les tient pas (`$duties`). Quand la charte fixe un
	 * nombre de permanences, le compte se lit contre lui sur la saison. Un ancien adhérent n'a ni l'un
	 * ni l'autre.
	 *
	 * L'adresse et le téléphone d'un adhérent que le bureau peut modifier sont toujours là, saisis ou à
	 * ajouter, et s'écrivent sur place ; ailleurs, ils ne paraissent que saisis.
	 *
	 * Ses gestes (`getActions()`) sont dans la colonne de côté, sous la fiche quand l'écran est étroit. Sans aucun
	 * geste, la fiche prend toute la largeur.
	 */
	public function getOne(\selling\Customer $eCustomer, bool $duties, bool $membershipCreate): string {

		$pair = fn(string $label, string $value) => \main\DesignUi::getRecordItem($label, $value);

		$h = '';

		if($eCustomer['status'] === \selling\Customer::INACTIVE) {
			$h .= \main\DesignUi::getCallout('info', s("{value} ne fait plus partie de l'AMAP. Sa fiche et ses coordonnées restent.", encode($eCustomer->getName())));
		} else if($eCustomer['email'] === NULL) {
			$h .= \main\DesignUi::getCallout('todo', '<p><b>'.s("Aucune adresse e-mail.").'</b> '.s("Sans elle, vous ne pouvez pas inviter cet adhérent à ouvrir son compte.").'</p>');
		}

		$items = '';

		if($eCustomer['status'] === \selling\Customer::ACTIVE) {
			$items .= $pair(s("Contrats en cours"), $eCustomer['running']);
		}
		if($eCustomer['late'] > 0.0) {
			$items .= $pair(s("En retard"), '<span class="color-warning">'.\util\TextUi::money($eCustomer['late']).'</span>');
		}
		if($eCustomer['status'] === \selling\Customer::ACTIVE) {
			if($duties) {
				$items .= $pair(s("Permanences"), $this->getDuties($eCustomer));
			}
		}
		if($eCustomer['status'] === \selling\Customer::ACTIVE and $eCustomer->assertUpdate()) {
			$items .= $pair(s("Adresse e-mail"), $this->getEmailField($eCustomer, 'customer'));
			$items .= $pair(s("Téléphone"), $this->getPhoneField($eCustomer));
		} else {
			if($eCustomer['email'] !== NULL) {
				$items .= $pair(s("Adresse e-mail"), '<span class="text-break">'.encode($eCustomer['email']).'</span>');
			}
			if($eCustomer['phone'] !== NULL) {
				$items .= $pair(s("Téléphone"), encode($eCustomer['phone']));
			}
		}
		$account = $this->getAccount($eCustomer);
		if($account !== '') {
			$items .= $pair(s("Compte"), $account);
		}
		if($eCustomer['cReferent']->notEmpty()) {
			$items .= $pair(s("Référent de"), implode(', ', $eCustomer['cReferent']->makeArray(fn(\amap\Referent $eReferent) => '<a href="'.ProducerUi::urlSheet($eReferent['producer']).'">'.encode($eReferent['producer']['producer']['name']).'</a>')));
		}
		$items .= $pair(match($eCustomer['status']) {
			\selling\Customer::ACTIVE => s("Dans l'AMAP depuis le"),
			\selling\Customer::INACTIVE => s("Ajouté à l'AMAP le")
		}, \util\DateUi::numeric($eCustomer['createdAt'], \util\DateUi::DATE));

		$record = \main\DesignUi::getRecord('<ul class="util-record-list">'.$items.'</ul>');
		$actions = $this->getActions($eCustomer, $membershipCreate);

		if($actions === '') {
			return $h.'<div class="mb-2">'.$record.'</div>';
		}

		return $h.\main\DesignUi::getLayoutAside($record, $actions, 'md', attributes: ['class' => 'mb-2']);

	}

	/**
	 * Un adhérent que le bureau dispense porte sa pastille devant le compte, qui se lit alors comme dans une
	 * AMAP sans nombre exigé (`dutiesRequired` à NULL, posé par la page).
	 */
	protected function getDuties(\selling\Customer $eCustomer): string {

		if($eCustomer['dutyExempt']) {
			return VolunteerUi::getExemptBadge().' '.$this->getDutiesKept($eCustomer);
		}

		if($eCustomer['dutiesRequired'] !== NULL) {
			return implode(' ', VolunteerUi::getDutiesShare($eCustomer['dutiesPast'] + $eCustomer['dutiesUpcoming'], $eCustomer['dutiesRequired'], $eCustomer['dutiesUpcoming'], $eCustomer['dutiesOver']));
		}

		return $this->getDutiesKept($eCustomer);

	}

	protected function getDutiesKept(\selling\Customer $eCustomer): string {

		$h = p("{value} assurée", "{value} assurées", $eCustomer['dutiesPast']);

		if($eCustomer['dutiesUpcoming'] > 0) {
			$h .= ', '.p("{value} à venir", "{value} à venir", $eCustomer['dutiesUpcoming']);
		}

		return $h;

	}

	/**
	 * Les onglets de la fiche, sur la forme de la fiche d'un client côté producteur
	 * (`selling\CustomerUi::getTabs()`). Ils se replient en menu quand la rangée déborde, à partir
	 * de 768 px, et défilent sur une ligne sous cette largeur (`tabs-h-fold`). Les permanences n'ont pas
	 * d'onglet quand l'AMAP ne les tient pas, et un compteur à zéro ne s'écrit pas : l'onglet ouvert
	 * le dit mieux.
	 */
	public function getOneTabs(\selling\Customer $eCustomer, bool $duties): string {

		$tabs = [
			['subscriptions', s("Contrats"), $eCustomer['cSubscription']->count()]
		];

		if($duties) {
			$tabs[] = ['duties', s("Permanences"), $eCustomer['cVolunteer']->count()];
		}

		$tabs[] = ['absences', s("Absences"), $eCustomer['cSubscriptionDistribution']->count()];

		\Asset::css('amap', 'customer.css');

		$h = '<div class="tabs tabs-h tabs-h-fold mb-2" id="amap-customer-tabs" onrender="'.encode('Lime.Tab.restore(this, "subscriptions")').'">';

			$h .= '<div class="tabs-item">';
				foreach($tabs as [$tab, $label, $count]) {
					if($count > 0) {
						$label .= ' '.\main\DesignUi::getCounter($count, 'solid');
					}
					$h .= \main\DesignUi::getTabItem($tab, $label);
				}
			$h .= '</div>';

			$h .= '<div>';

				$h .= '<div data-tab="subscriptions" class="tab-panel">';
					$h .= $this->getSubscriptions($eCustomer);
				$h .= '</div>';

				if($duties) {
					$h .= '<div data-tab="duties" class="tab-panel">';
						$h .= $this->getVolunteers($eCustomer['cVolunteer']);
					$h .= '</div>';
				}

				$h .= '<div data-tab="absences" class="tab-panel">';
					$h .= $this->getAbsences($eCustomer);
				$h .= '</div>';

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/** La cellule « En retard » d'une souscription (`PaymentDueLib::fillLate()`), vide quand rien ne l'est. */
	protected function getSubscriptionLate(Subscription $eSubscription): string {

		if($eSubscription['late'] === NULL) {
			return '<div></div>';
		}

		$h = '<div class="amap-customer-subscriptions-late util-table-stack-block" data-label="'.s("En retard").'">';
			$h .= '<b class="color-warning">'.\util\TextUi::money($eSubscription['late']['amount']).'</b> ';
			$h .= '<span class="util-annotation amap-customer-subscriptions-since">'.s("depuis le {value}", \util\DateUi::textual($eSubscription['late']['since'], $eSubscription['late']['withYear'] ? \util\DateUi::DATE : \util\DateUi::DAY_MONTH)).'</span>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Les paniers non retirés se disent sous ceux livrés, sur la ligne du contrat dont le producteur
	 * les a gardés, et seulement quand il y en a (arbitrage, direction B).
	 */
	protected function getSubscriptions(\selling\Customer $eCustomer): string {

		$cSubscription = $eCustomer['cSubscription'];

		if($cSubscription->empty()) {
			return \main\DesignUi::getBlockEmpty(s("Aucune souscription"));
		}

		$withLate = ($eCustomer['late'] > 0.0);

		$h = '<div class="util-table util-table-middle amap-customer-subscriptions '.($withLate ? 'is-late ' : '').'util-table-stack util-table-stack-md-down util-table-stack-compact util-list-cards">';

			$h .= '<div class="util-table-head">';
				$h .= '<div>'.s("Contrat").'</div>';
				$h .= '<div>'.s("Produit").'</div>';
				$h .= '<div>'.s("Période").'</div>';
				$h .= '<div>'.s("Règlement").'</div>';
				$h .= '<div>'.s("Livré").'</div>';
				if($withLate) {
					$h .= '<div>'.s("En retard").'</div>';
				}
				$h .= '<div>'.s("État").'</div>';
			$h .= '</div>';

			foreach($cSubscription as $eSubscription) {

				$formula = $this->getSubscriptionFormula($eSubscription);
				$period = $eSubscription->isCanceledBeforeStart()
					? s("Résiliée le {value}", \util\DateUi::numeric($eSubscription['canceledAt'], \util\DateUi::DATE))
					: s("du {start} au {end}", [
						'start' => \util\DateUi::numeric($eSubscription['startAt'], \util\DateUi::DAY_MONTH),
						'end' => \util\DateUi::numeric($eSubscription['endAt'], \util\DateUi::DATE)
					]);
				$payment = $this->getSubscriptionPayment($eSubscription);
				$delivered = $this->getSubscriptionDelivered($eSubscription);
				$notCollected = ($eSubscription['notCollected'] > 0) ? p("dont {value} non retiré", "dont {value} non retirés", $eSubscription['notCollected']) : NULL;

				$h .= '<div class="util-table-row util-table-row-open">';
					$h .= '<div>';
						$h .= $this->getContract($eCustomer, $eSubscription, '<div class="util-annotation">'.encode($eSubscription['contract']['producer']['producer']['name']).'</div>');
					$h .= '</div>';
					$h .= '<div>'.$formula.'</div>';
					$h .= '<div>'.$period.'</div>';
					// Le mode de règlement est celui du contrat : au téléphone, il se lit sur la fiche de la souscription.
					$h .= '<div class="hide-sm-down">'.$payment.'</div>';
					$h .= '<div>';
						$h .= $delivered;
						if($notCollected !== NULL) {
							$h .= '<div class="util-annotation">'.$notCollected.'</div>';
						}
					$h .= '</div>';
					if($withLate) {
						$h .= $this->getSubscriptionLate($eSubscription);
					}
					// « Signée » est l'état attendu : en carte, seuls les autres se lisent (skill ui, règle 4).
					$expected = ($eSubscription['status'] === Subscription::SIGNED and SubscriptionUi::isCancelWaiting($eSubscription) === FALSE);
					$h .= '<div class="'.($expected ? 'hide-md-down' : 'util-table-stack-action').'">'.SubscriptionUi::getStatusBadge($eSubscription, withProducer: FALSE).'</div>';
					// Le chevron n'a pas de jumeau : au bureau, le nom du contrat ouvre la même fiche (`getList()`).
					$h .= '<div class="hide-lg-up util-table-stack-action'.($expected ? '' : ' util-table-stack-action-below').'"><a href="'.SubscriptionUi::urlCollectiveForCustomer($eSubscription, $eCustomer).'">'.\Asset::icon('chevron-right').'</a></div>';
				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/** La pastille d'une personne qui a quitté l'AMAP, à côté de son nom. */
	public static function getRetiredBadge(): string {
		return '<span class="badge badge-neutral">'.s("ancien adhérent").'</span>';
	}

	/**
	 * La formule et le montant de la saison. Une commande par date n'a pas de formule : ce qu'elle
	 * prend à chaque date est dans sa grille.
	 */
	protected function getSubscriptionFormula(Subscription $eSubscription): string {

		$formula = match($eSubscription['contract']['profile']) {
			Contract::SEASON_BASKET => SubscriptionUi::getFormula($eSubscription),
			Contract::ORDER_BY_DATE => ContractUi::getProfiles()[Contract::ORDER_BY_DATE]
		};

		return $formula.' · '.\util\TextUi::money($eSubscription['amountShown']);

	}

	protected function getSubscriptionPayment(Subscription $eSubscription): string {
		return mb_ucfirst(SubscriptionUi::getPaymentModeLabel($eSubscription['paymentModeEffective'], $eSubscription['invoicingEffective']));
	}

	/** Un contrat à livraisons régulières se compte en livraisons faites, une commande par date en dates livrées, comme sur la fiche de la souscription. */
	protected function getSubscriptionDelivered(Subscription $eSubscription): string {

		if($eSubscription['delivered'] === 0) {
			return match($eSubscription['contract']['profile']) {
				Contract::SEASON_BASKET => s("aucune livraison faite"),
				Contract::ORDER_BY_DATE => s("aucune date livrée")
			};
		}

		$delivered = match($eSubscription['contract']['profile']) {
			Contract::SEASON_BASKET => p("{value} livraison faite", "{value} livraisons faites", $eSubscription['delivered']),
			Contract::ORDER_BY_DATE => p("{value} date livrée", "{value} dates livrées", $eSubscription['delivered'])
		};

		return $delivered.', '.\util\TextUi::money($eSubscription['deliveredAmount']);

	}

	/** Le contrat d'une souscription, par le logo de sa ferme et son nom, qui mène à la souscription. */
	protected function getContract(\selling\Customer $eCustomer, Subscription $eSubscription, string $more): string {

		$content = '<a href="'.SubscriptionUi::urlCollectiveForCustomer($eSubscription, $eCustomer).'">'.encode($eSubscription['contract']['name']).'</a>';
		$content .= $more;

		return \main\DesignUi::getVignette('div', ProducerUi::getLogo($eSubscription['contract']['producer']['producer']), '<div>'.$content.'</div>');

	}

	/** Une permanence passée se lit en gris sous celles qui viennent. */
	protected function getVolunteers(\Collection $cVolunteer): string {

		if($cVolunteer->empty()) {
			return \main\DesignUi::getBlockEmpty(s("Aucune permanence"));
		}

		$h = '<div class="util-table util-table-even amap-customer-duties util-table-stack util-list-cards">';

			$h .= '<div class="util-table-head">';
				$h .= '<div>'.s("Distribution").'</div>';
				$h .= '<div>'.s("Poste").'</div>';
			$h .= '</div>';

			foreach($cVolunteer as $eVolunteer) {

				$muted = $eVolunteer['past'] ? ' class="color-muted"' : '';

				$h .= '<div class="util-table-row">';
					$h .= '<div'.$muted.'>'.DistributionUi::getDistributionTitle($eVolunteer['duty']['distribution']).'</div>';
					$h .= '<div'.$muted.' data-label="'.s("Poste").'">'.encode($eVolunteer['duty']['name']).'</div>';
				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/** Une ligne par date et par contrat, et ce que devient le panier de ce jour-là. */
	protected function getAbsences(\selling\Customer $eCustomer): string {

		$cSubscriptionDistribution = $eCustomer['cSubscriptionDistribution'];

		if($cSubscriptionDistribution->empty()) {
			return \main\DesignUi::getBlockEmpty(s("Aucune absence posée"));
		}

		$h = '<div class="util-table util-table-even util-table-middle amap-customer-absences util-table-stack util-list-cards">';

			$h .= '<div class="util-table-head">';
				$h .= '<div>'.s("Distribution").'</div>';
				$h .= '<div>'.s("Contrat").'</div>';
			$h .= '</div>';

			foreach($cSubscriptionDistribution as $eSubscriptionDistribution) {

				$muted = $eSubscriptionDistribution['past'] ? ' class="color-muted"' : '';

				$h .= '<div class="util-table-row">';
					$h .= '<div'.$muted.'>'.DistributionUi::getDistributionTitle($eSubscriptionDistribution['distribution']).'</div>';
					$h .= '<div'.$muted.' data-label="'.s("Contrat").'">'.$this->getContract($eCustomer, $eSubscriptionDistribution['subscription'], '<div class="util-annotation">'.$this->getAbsenceBasket($eSubscriptionDistribution).'</div>').'</div>';
				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	protected function getAbsenceBasket(SubscriptionDistribution $eSubscriptionDistribution): string {

		$eContract = $eSubscriptionDistribution['subscription']['contract'];

		if($eContract['profile'] === Contract::ORDER_BY_DATE) {
			return s("pas de commande ce jour-là");
		}

		if($eSubscriptionDistribution['postponedTo']->notEmpty()) {
			$day = lcfirst(DistributionUi::getDistributionTitle($eSubscriptionDistribution['postponedTo']));
			if($eSubscriptionDistribution['advanced']) {
				return match($eSubscriptionDistribution['status']) {
					SubscriptionDistribution::ABSENT => s("livraison avancée au {value}", $day),
					SubscriptionDistribution::DEDUCTED => s("livraison avancée au {value} puis déduite", $day)
				};
			}

			return match($eSubscriptionDistribution['status']) {
				SubscriptionDistribution::ABSENT => s("livraison reportée au {value}", $day),
				SubscriptionDistribution::DEDUCTED => s("livraison reportée au {value} puis déduite", $day)
			};
		}

		return match($eContract['absence']) {
			Contract::POSTPONE => s("livraison non reportée"),
			Contract::DEDUCT => s("livraison déduite du montant du contrat")
		};

	}

	public function update(\selling\Customer $eCustomer): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/amap/customer:doUpdate');

			$h .= $form->hidden('id', $eCustomer);

			$h .= '<div class="util-block mb-2">';
				$h .= $form->dynamicGroups($eCustomer, ['firstName', 'lastName*']);
				$h .= $form->dynamicGroups($eCustomer, ['email', 'phone']);
			$h .= '</div>';

			$h .= $form->group(
				content: $form->submit(s("Enregistrer"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-amap-customer-update',
			title: s("Modifier ses coordonnées"),
			subTitle: encode($eCustomer->getName()),
			body: $h
		);

	}

	/**
	 * Le retrait (planche glacon-9, thème 15). Quitter l'AMAP et quitter un contrat sont deux
	 * décisions : le panneau pèse ce que la sortie termine et ce qu'elle laisse, puis demande pour
	 * chaque souscription signée ce qu'elle devient, avec son compte au jour du retrait. Ce que le
	 * bloc et les champs montrent a été posé par `CustomerLib::prepareRetire()`, et `$referents`
	 * compte les producteurs qui livrent encore l'AMAP et que l'adhérent suit. Les notes de tête
	 * valent pour la sortie entière : ce qu'une annulation devient se lit sous le choix « Annuler » de
	 * la souscription qu'elle touche (`SubscriptionRequestUi::getCancelOutcome()`).
	 *
	 * Même panneau que le retrait d'un producteur (`ProducerUi::archive()`), pour le même fait vu de
	 * l'autre côté : quelqu'un sort de l'AMAP. La réintégration défait la sortie
	 * (`CustomerLib::restore()`), d'où `reversible`.
	 */
	public function retire(\selling\Customer $eCustomer, int $referents = 0): \Panel {

		\Asset::css('amap', 'customer.css');

		$name = encode($eCustomer->getName());

		$eMembership = $eCustomer['eMembershipCurrent'];
		$cVolunteerUpcoming = $eCustomer['cVolunteerUpcoming'];
		$cSubscriptionRunning = $eCustomer['cSubscriptionRunning'];

		$goes = [
			s("<b>{name}</b> ne fera plus partie de l'AMAP, et ne pourra plus y souscrire de contrat.", ['name' => $name])
		];

		if($eMembership->notEmpty()) {
			$goes[] = s("Son adhésion prendra fin aujourd'hui.");
		}

		foreach($eCustomer['cMembershipDelete'] as $eMembershipDelete) {
			$goes[] = s("Son adhésion du {startAt} au {endAt}, qui n'est pas réglée, sera supprimée.", self::getRetirePeriod($eMembershipDelete));
		}

		if($cVolunteerUpcoming->notEmpty()) {
			$announced = $cVolunteerUpcoming->find(fn(Volunteer $eVolunteer) => $eVolunteer['announced'])->count();
			$goes[] = p("Sa permanence du {date} repassera à pourvoir", "Ses {value} permanences à venir, la première le {date}, repasseront à pourvoir", $cVolunteerUpcoming->count(), ['date' => \util\DateUi::numeric($cVolunteerUpcoming->first()['deliveryDate'])]).self::getWithdrawalAnnounce($announced, $cVolunteerUpcoming->count());
		}

		if($referents > 0) {
			$goes[] = p("{name} ne sera plus la personne référente de {value} producteur.", "{name} ne sera plus la personne référente de {value} producteurs.", $referents, ['name' => $name]);
		}

		$stays = [s("Sa fiche reste parmi les anciens adhérents, avec ses coordonnées.")];

		if($eCustomer['user']->notEmpty()) {
			$stays[] = s("Son compte reste ouvert.");
		}

		foreach($eCustomer['cMembershipKeep'] as $eMembershipKeep) {
			$stays[] = s("Son adhésion du {startAt} au {endAt} reste enregistrée.", self::getRetirePeriod($eMembershipKeep));
		}

		if($eCustomer['membershipRemaining'] > 0.0) {
			$stays[] = s("Sa cotisation reste à régler à l'AMAP, pour {value}.", '<b>'.\util\TextUi::money($eCustomer['membershipRemaining']).'</b>');
		}

		foreach($eCustomer['cCustomerWallet'] as $eCustomerWallet) {
			if($eCustomerWallet['balanceFree'] > 0.0) {
				$stays[] = s("Il reste {value} sur sa cagnotte chez {producer}.", ['value' => '<b>'.\util\TextUi::money($eCustomerWallet['balanceFree']).'</b>', 'producer' => encode($eCustomerWallet['structure']['name'])]);
			} else if($eCustomerWallet['balanceFree'] < 0.0) {
				$stays[] = s("Il manque {value} sur sa cagnotte chez {producer}.", ['value' => '<b>'.\util\TextUi::money(abs($eCustomerWallet['balanceFree'])).'</b>', 'producer' => encode($eCustomerWallet['structure']['name'])]);
			}
		}

		if($cSubscriptionRunning->notEmpty()) {
			$stays[] = s("Le producteur livre une souscription gardée jusqu'à sa fin.");
		}

		$notes = [s("Vous pourrez réintégrer {name} par la suite.", ['name' => $name])];

		if($eMembership->notEmpty() and $cVolunteerUpcoming->notEmpty()) {
			$notes[] = p("Une réintégration ne rend ni l'adhésion ni la permanence.", "Une réintégration ne rend ni l'adhésion ni les permanences.", $cVolunteerUpcoming->count());
		} else if($eMembership->notEmpty()) {
			$notes[] = s("Une réintégration ne rend pas l'adhésion.");
		} else if($cVolunteerUpcoming->notEmpty()) {
			$notes[] = p("Une réintégration ne rend pas la permanence.", "Une réintégration ne rend pas les permanences.", $cVolunteerUpcoming->count());
		}

		// Les champs à libellé sont les souscriptions en cours et l'e-mail de l'adhérent. Sans eux, sur
		// deux colonnes, le bouton tomberait au tiers de la largeur, derrière une cellule de libellé vide.
		$form = new \util\FormUi(['columns' => ($cSubscriptionRunning->empty() and $eCustomer['email'] === NULL) ? 1 : 2]);

		$h = $form->openAjax('/amap/customer:doRetire');

			$h .= $form->hidden('id', $eCustomer);

			if($eCustomer['origin'] !== NULL) {
				$h .= $form->hidden('origin', $eCustomer['origin']);
			}

			if($cSubscriptionRunning->notEmpty()) {

				$h .= '<h3 class="mt-2">'.p("{value} souscription en cours", "{value} souscriptions en cours", $cSubscriptionRunning->count()).'</h3>';

				foreach($cSubscriptionRunning as $eSubscription) {
					$h .= $this->getRetireSubscription($form, $eSubscription);
				}

			}

			if($eCustomer['email'] !== NULL) {
				$h .= $form->group(
					s("Prévenir {value} par e-mail", $name),
					$form->yesNo('notify', TRUE)
				);
			}

			$h .= $form->group(
				content: $form->submit(s("Sortir de l'AMAP"), ['class' => 'btn btn-danger', 'data-confirm' => s("Sortir {customer} de l'AMAP ?", ['customer' => $eCustomer->getName()])])
			);

		$h .= $form->close();

		return \main\DesignUi::getDeletePanel(
			'panel-amap-customer-retire',
			s("Sortir de l'AMAP"),
			$name,
			$goes,
			$stays,
			implode(' ', $notes),
			'',
			fields: $h,
			reversible: TRUE
		);

	}

	/**
	 * La réintégration d'un adhérent qui a une adresse e-mail : la question de sa sortie (`retire()`), avec la même
	 * réponse d'avance, et la cotisation abandonnée. `$alone` dit la page entière, qui ne recouvre aucun écran à recharger.
	 */
	public function restore(\selling\Customer $eCustomer, string $origin, bool $alone): \Panel {

		$name = encode($eCustomer->getName());

		$form = new \util\FormUi(['columns' => ($eCustomer['email'] === NULL) ? 1 : 2]);

		$h = $form->openAjax('/amap/customer:doRestore');

			$h .= $form->hidden('id', $eCustomer);
			$h .= $form->hidden('origin', $origin);

			if($alone) {
				$h .= $form->hidden('alone', TRUE);
			}

			if($eCustomer['membershipDropped'] > 0.0) {
				$h .= '<p>'.s("Sa cotisation, qui reste à régler pour {value}, ne sera plus demandée.", \util\TextUi::money($eCustomer['membershipDropped'])).'</p>';
			}

			if($eCustomer['email'] !== NULL) {
				$h .= $form->group(
					s("Prévenir {value} par e-mail", $name),
					$form->yesNo('notify', TRUE)
				);
			}

			$h .= $form->group(content: $form->submit(s("Réintégrer")));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-amap-customer-restore',
			title: s("Réintégrer dans l'AMAP"),
			subTitle: $name,
			body: $h
		);

	}

	/**
	 * La sortie de plusieurs adhérents, depuis la barre de sélection de la liste. Ceux qui n'ont aucun
	 * contrat en cours sortent (`$cCustomerRetire`, préparés par `CustomerLib::prepareRetireCollection()`) ;
	 * les autres restent (`$cCustomerStay`), et sortent depuis leur fiche, où chaque souscription se garde
	 * ou s'annule. Le panneau ne porte pas la marque « Annulable » : réintégrer coute un geste par
	 * personne, depuis les anciens adhérents. `$referents` porte les comptes sortants qui suivent un
	 * producteur de l'AMAP (`ReferentLib::getUserIdsByAmapAndUsers()`).
	 *
	 * Une liste de noms ou de permanences s'écrit sous sa ligne jusqu'à cinq, et se replie au-delà sous
	 * la ligne qui les compte : le bouton reste à l'écran quelle que soit la sélection.
	 */
	public function retireCollection(\Collection $cCustomerRetire, \Collection $cCustomerStay, array $referents): \Panel {

		\Asset::css('amap', 'customer.css');

		$retire = $cCustomerRetire->count();
		$selected = $retire + $cCustomerStay->count();

		$title = s("Sortir de l'AMAP");
		$subTitle = $cCustomerStay->empty() ? p("{value} adhérent", "{value} adhérents", $retire) : s("{value} des {selected} adhérents sélectionnés", ['value' => $retire, 'selected' => $selected]);

		if($retire === 0) {
			return \main\DesignUi::getDeletePanel('panel-amap-customer-retire-collection', $title, '', [], [], '', '', refusal: s("Chacun des adhérents sélectionnés a un contrat en cours.").' '.self::getRetireCollectionStay());
		}

		$names = fn(\Collection $cCustomer) => implode(', ', $cCustomer->makeArray(fn(\selling\Customer $eCustomer) => encode($eCustomer->getName())));

		$line = function(string $icon, string $text, \Collection $cCustomer = new \Collection(), bool $same = FALSE) use ($names): array {

			$line = [
				'icon' => $icon,
				'attributes' => $same ? ['class' => 'util-weigh-same'] : []
			];

			if($cCustomer->count() > 5) {
				$line['title'] = $text;
				$line['text'] = '<div class="util-annotation">'.$names($cCustomer).'</div>';
			} else if($cCustomer->notEmpty()) {
				$line['text'] = $text.'<div class="util-annotation">'.$names($cCustomer).'</div>';
			} else {
				$line['text'] = $text;
			}

			return $line;

		};

		$cCustomerMembership = $cCustomerRetire->find(fn(\selling\Customer $eCustomer) => $eCustomer['eMembershipCurrent']->notEmpty());
		$cCustomerReferent = $cCustomerRetire->find(fn(\selling\Customer $eCustomer) => $eCustomer['user']->notEmpty() and in_array($eCustomer['user']['id'], $referents, TRUE));
		$cCustomerEmail = $cCustomerRetire->find(fn(\selling\Customer $eCustomer) => $eCustomer['email'] !== NULL);

		$volunteers = [];

		foreach($cCustomerRetire as $eCustomer) {
			foreach($eCustomer['cVolunteerUpcoming'] as $eVolunteer) {
				$volunteers[] = ['date' => $eVolunteer['deliveryDate'], 'name' => $eCustomer->getName(), 'announced' => $eVolunteer['announced']];
			}
		}

		usort($volunteers, fn(array $a, array $b) => strcmp($a['date'], $b['date']));

		$consequences = [
			$line('x-lg', p("<b>{value} adhérent</b> ne fera plus partie de l'AMAP, et ne pourra plus y souscrire de contrat.", "<b>{value} adhérents</b> ne feront plus partie de l'AMAP, et ne pourront plus y souscrire de contrat.", $retire), $cCustomerRetire)
		];

		if($cCustomerMembership->count() === $retire) {
			$consequences[] = $line('x-lg', p("Son adhésion prendra fin aujourd'hui.", "Leur adhésion prendra fin aujourd'hui.", $retire));
		} else if($cCustomerMembership->notEmpty()) {
			$consequences[] = $line('x-lg', p("<b>{value} adhésion</b> prendra fin aujourd'hui.", "<b>{value} adhésions</b> prendront fin aujourd'hui.", $cCustomerMembership->count()), $cCustomerMembership);
		}

		$cCustomerDelete = $cCustomerRetire->find(fn(\selling\Customer $eCustomer) => $eCustomer['cMembershipDelete']->notEmpty());

		if($cCustomerDelete->notEmpty()) {
			$consequences[] = $line('x-lg', p("<b>{value} adhésion</b> à venir, qui n'est pas réglée, sera supprimée.", "<b>{value} adhésions</b> à venir, qui ne sont pas réglées, seront supprimées.", $cCustomerDelete->sum(fn(\selling\Customer $eCustomer) => $eCustomer['cMembershipDelete']->count())), $cCustomerDelete);
		}

		if($volunteers !== []) {
			$announced = count(array_filter($volunteers, fn(array $volunteer) => $volunteer['announced']));
			$text = p("<b>{value} permanence</b> à venir repassera à pourvoir", "<b>{value} permanences</b> à venir repasseront à pourvoir", count($volunteers)).self::getWithdrawalAnnounce($announced, count($volunteers));
			$list = '<div class="util-annotation">'.implode('<br/>', array_map(fn(array $volunteer) => \util\DateUi::numeric($volunteer['date']).', '.encode($volunteer['name']), $volunteers)).'</div>';

			$consequences[] = count($volunteers) > 5
				? ['icon' => 'x-lg', 'title' => $text, 'text' => $list]
				: ['icon' => 'x-lg', 'text' => $text.$list];
		}

		if($cCustomerReferent->notEmpty()) {
			$consequences[] = $line('x-lg', p("<b>{value} adhérent</b> ne suivra plus de producteur comme référent.", "<b>{value} adhérents</b> ne suivront plus de producteur comme référents.", $cCustomerReferent->count()), $cCustomerReferent);
		}

		$consequences[] = $line('check-lg', p("Sa fiche reste parmi les anciens adhérents, avec ses coordonnées.", "Leur fiche reste parmi les anciens adhérents, avec leurs coordonnées.", $retire), same: TRUE);

		$accounts = $cCustomerRetire->find(fn(\selling\Customer $eCustomer) => $eCustomer['user']->notEmpty())->count();

		if($accounts > 0) {
			$consequences[] = $line('check-lg', p("{value} compte reste ouvert.", "{value} comptes restent ouverts.", $accounts), same: TRUE);
		}

		$cCustomerRemaining = $cCustomerRetire->find(fn(\selling\Customer $eCustomer) => $eCustomer['membershipRemaining'] > 0.0);

		if($cCustomerRemaining->notEmpty()) {
			$consequences[] = $line('check-lg', p("<b>{value} adhérent</b> doit encore sa cotisation à l'AMAP, pour {amount}.", "<b>{value} adhérents</b> doivent encore leur cotisation à l'AMAP, pour {amount}.", $cCustomerRemaining->count(), ['amount' => \util\TextUi::money($cCustomerRemaining->sum('membershipRemaining'))]), $cCustomerRemaining, same: TRUE);
		}

		if($cCustomerStay->notEmpty()) {
			$consequences[] = $line('check-lg', p("<b>{value} adhérent</b> reste dans l'AMAP, il a un contrat en cours.", "<b>{value} adhérents</b> restent dans l'AMAP, ils ont un contrat en cours.", $cCustomerStay->count()), $cCustomerStay, same: TRUE);
		}

		$intro = p("Vous pourrez le réintégrer par la suite.", "Vous pourrez réintégrer chacun par la suite, un par un.", $retire);

		if($cCustomerMembership->notEmpty() and $volunteers !== []) {
			$intro .= ' '.s("Une réintégration ne rend ni l'adhésion ni la permanence.");
		} else if($cCustomerMembership->notEmpty()) {
			$intro .= ' '.s("Une réintégration ne rend pas l'adhésion.");
		} else if($volunteers !== []) {
			$intro .= ' '.s("Une réintégration ne rend pas la permanence.");
		}

		$h = \main\DesignUi::getWeigh('danger', 'box-arrow-right', NULL, $intro, $consequences, [], NULL);

		if($cCustomerStay->notEmpty()) {
			$h .= \main\DesignUi::getCallout('info', self::getRetireCollectionStay(), 'mb-1');
		}

		$form = new \util\FormUi();

		$h .= $form->openAjax('/amap/customer:doRetireCollection');

			foreach($cCustomerRetire as $eCustomer) {
				$h .= $form->hidden('ids[]', $eCustomer);
			}

			if($cCustomerEmail->notEmpty()) {

				$muted = $retire - $cCustomerEmail->count();

				$annotation = ($cCustomerEmail->count() <= 5) ? $names($cCustomerEmail).'.' : '';

				if($muted > 0) {
					$annotation .= ' '.p("L'autre n'a pas d'adresse e-mail, il ne recevra aucun e-mail.", "Les {value} autres n'ont pas d'adresse e-mail, ils ne recevront aucun e-mail.", $muted);
				}

				$h .= $form->group(
					p("Prévenir par e-mail l'adhérent qui a une adresse", "Prévenir par e-mail les {value} adhérents qui ont une adresse", $cCustomerEmail->count()),
					$form->yesNo('notify', TRUE).($annotation !== '' ? '<div class="util-annotation">'.trim($annotation).'</div>' : '')
				);

			}

			$h .= $form->group(
				content: $form->submit(p("Sortir {value} adhérent de l'AMAP", "Sortir {value} adhérents de l'AMAP", $retire), [
					'class' => 'btn btn-danger',
					'data-confirm' => p("Sortir cet adhérent de l'AMAP ?", "Sortir ces {value} adhérents de l'AMAP ?", $retire)
				])
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-amap-customer-retire-collection',
			title: $title,
			subTitle: $subTitle,
			body: $h
		);

	}

	/**
	 * Le panneau que l'écriture rend quand aucun sortant ne sort plus, chacun ayant pris un contrat depuis
	 * l'ouverture du panneau : rien n'a changé, le message est une information (`getDeletePanel()`).
	 */
	public function retireCollectionNone(\Collection $cCustomerStay): \Panel {

		$stay = $cCustomerStay->makeArray(fn(\selling\Customer $eCustomer) => $eCustomer->getName());

		return \main\DesignUi::getDeletePanel('panel-amap-customer-retire-collection', s("Sortir de l'AMAP"), '', [], [], '', '', refusal: AlertUi::getRetiredCollection(['count' => 0, 'stay' => $stay]).' '.self::getRetireCollectionStay());

	}

	/**
	 * La fin de la ligne des permanences libérées. Seules partent en annonce aux adhérents celles dont les
	 * inscriptions sont closes (`VolunteerLib::isWithdrawalAnnounced()`), donc les plus proches.
	 */
	private static function getWithdrawalAnnounce(int $announced, int $count): string {

		if($announced === 0) {
			return '.';
		} else if($announced === $count) {
			return p(", annoncée aux adhérents.", ", annoncées aux adhérents.", $count);
		} else {
			return s(", les plus proches annoncées aux adhérents.");
		}

	}

	private static function getRetireCollectionStay(): string {
		return s("Un adhérent qui a un contrat en cours sort depuis sa fiche, où vous gardez ou annulez chacun de ses contrats.");
	}

	/** La période d'une adhésion à venir, telle que la fenêtre de sortie la nomme. */
	private static function getRetirePeriod(Membership $eMembership): array {
		return [
			'startAt' => \util\DateUi::numeric($eMembership['startAt'], \util\DateUi::DATE),
			'endAt' => \util\DateUi::numeric($eMembership['endAt'], \util\DateUi::DATE)
		];
	}

	/**
	 * Une souscription du retrait : son compte au jour du retrait, les paniers ou les dates livrés,
	 * puis ce qu'elle devient.
	 */
	protected function getRetireSubscription(\util\FormUi $form, Subscription $eSubscription): string {

		$eContract = $eSubscription['contract'];

		$title = match($eContract['profile']) {
			Contract::SEASON_BASKET => s("{contract}, {formula}", ['contract' => encode($eContract['name']), 'formula' => SubscriptionUi::getFormula($eSubscription)]),
			Contract::ORDER_BY_DATE => encode($eContract['name'])
		};

		// Le compte et le choix forment un seul champ sous le nom du contrat : en colonnes, ils
		// s'alignent ainsi sur la colonne des valeurs, comme la case « Prévenir » qui suit.
		$h = '<div class="util-table util-table-even amap-customer-leave mb-1">';

			$h .= '<div class="util-table-head">';
				$h .= '<div>'.s("Au {value}", \util\DateUi::numeric(\Clock::date())).'</div>';
				$h .= '<div class="text-end">'.match($eContract['profile']) {
					Contract::SEASON_BASKET => s("Livraisons"),
					Contract::ORDER_BY_DATE => s("Dates")
				}.'</div>';
				$h .= '<div class="text-end">'.s("Montant").'</div>';
			$h .= '</div>';

			$h .= '<div class="util-table-row">';
				$h .= '<div>'.s("Livré").'</div>';
				$h .= '<div class="text-end">'.match($eContract['profile']) {
					Contract::SEASON_BASKET => $eSubscription['deliveredCalculationShown'] ? s("{number}&nbsp;×&nbsp;{price}", ['number' => $eSubscription['delivered'], 'price' => \util\TextUi::money($eSubscription['amountDistributionShown'])]) : $eSubscription['delivered'],
					Contract::ORDER_BY_DATE => $eSubscription['delivered']
				}.'</div>';
				$h .= '<div class="text-end">'.\util\TextUi::money($eSubscription['deliveredAmount']).'</div>';
			$h .= '</div>';

			if($eSubscription['cSubscriptionPaymentDue']->notEmpty()) {
				$h .= '<div class="util-table-row">';
					$h .= '<div>'.p("{value} échéance à régler", "{value} échéances à régler", $eSubscription['cSubscriptionPaymentDue']->count()).'</div>';
					$h .= '<div></div>';
					$h .= '<div class="text-end">'.\util\TextUi::money($eSubscription['cSubscriptionPaymentDue']->sum('amount')).'</div>';
				$h .= '</div>';
			}

		$h .= '</div>';

		$h .= $form->dynamicField($eSubscription, 'leave['.$eSubscription['id'].']');

		return $form->group(
			label: $title,
			content: $h,
			attributes: ['data-wrapper' => 'leave['.$eSubscription['id'].']']
		);

	}

	/**
	 * L'accueil d'un adhérent qui vient d'accepter son invitation : il entre désormais dans l'AMAP.
	 * Sans adhésion, il l'apprend ici, dans les mots du bloc qui l'attend à la place de « Souscrire »
	 * (`SubscriptionUi::getMembershipMissing()`).
	 */
	public function getInviteWelcome(\structure\Structure $eStructureAmap, bool $membershipMissing): string {

		$lines = [s("Vous y retrouverez vos contrats et vos distributions.")];

		if($membershipMissing) {
			$lines[] = s("Votre adhésion n'est pas encore enregistrée.").' '.s("Demandez-la au bureau pour souscrire.");
		}

		return \structure\InviteUi::getCard(
			$eStructureAmap,
			encode($eStructureAmap['name']),
			s("Vous avez rejoint l'AMAP."),
			$lines,
			'<a href="'.HomeUi::url($eStructureAmap).'" class="btn btn-primary btn-lg">'.s("Entrer dans l'AMAP").'</a>',
			celebrate: TRUE
		);

	}

	/**
	 * Le courriel que reçoit l'adhérent qui vient d'accepter son invitation : il mène au même endroit
	 * que l'accueil qui suit l'acceptation (`getInviteWelcome()`).
	 */
	public function getInviteAcceptMail(\structure\Structure $eStructureAmap): array {

		$content = '<p>'.s("Bonjour,").'</p>';
		$content .= '<p>'.s("Vous avez rejoint <b>{structure}</b> sur {siteName}.", ['structure' => encode($eStructureAmap['name'])]).'</p>';
		$content .= '<p>'.s("Vous y retrouverez vos contrats et vos distributions.").'</p>';

		return \main\MailSoftwareUi::format(
			s("Vous avez rejoint {value}", $eStructureAmap['name']),
			$content,
			buttonLabel: s("Entrer dans l'AMAP"),
			buttonUrl: \Lime::getUrl().HomeUi::url($eStructureAmap),
			footer: FALSE
		);

	}

}
?>
