<?php
namespace pass;

class DeliveryUi {

	public function __construct() {

		\Asset::css('pass', 'pass.css');
		\Asset::js('pass', 'pass.js');

	}

	// La page d'une date, filtrée sur le nom cherché quand la fiche d'un abonnement y ramène
	public static function urlDate(\structure\Structure $eStructure, string $date, string $search = ''): string {
		return \structure\StructureUi::urlSellingPasses($eStructure).'/livraisons/'.$date.($search === '' ? '' : '?search='.urlencode($search));
	}

	// La même page depuis un écran, NULL pour qui ne tient pas les ventes et n'y entre pas
	public static function getDateUrl(\structure\Structure $eStructure, string $date): ?string {
		return $eStructure->canWriteSelling() ? self::urlDate($eStructure, $date) : NULL;
	}

	// La rangée Abonnement de la page d'une vente de livraison (`SaleUi::getPresentation()`). Le règlement se lit sur la fiche
	public static function getSalePresentation(Delivery $eDelivery): string {

		$ePass = $eDelivery['pass'];

		$h = '<dt>'.s("Abonnement").'</dt>';
		$h .= '<dd>';
			$h .= PassUi::getSaleLink($ePass);
			$h .= '<div class="util-annotation">'.encode($ePass['offer']['name']).'</div>';
			// Une livraison annulée n'a pas de rang, les autres se comptant sans elle (`DeliveryLib::getForSale()`)
			if($eDelivery['rank'] !== NULL) {
				$h .= '<div class="util-annotation">'.self::getSaleRank($eDelivery).'</div>';
			}
		$h .= '</dd>';

		return $h;

	}

	// Une livraison à la demande n'a de date qu'une fois faite (`DeliveryLib::done()`), et sa vente reste quand elle est remise
	// à livrer
	private static function getSaleRank(Delivery $eDelivery): string {

		$values = ['rank' => PassUi::getRank($eDelivery['rank']), 'total' => $eDelivery['ranksTotal']];

		return ($eDelivery['date'] === NULL) ?
			s("{rank} sur {total}", $values) :
			s("{rank} sur {total}, du {date}", $values + ['date' => PassUi::getDate($eDelivery['date'])]);

	}

	// La rangée Abonnement de la commande d'une livraison, chez son client : son rang parmi les livraisons non annulées,
	// comme sur la carte de son espace client, puis les autres livraisons à faire de l'abonnement
	// (`DeliveryLib::getForCustomerSale()`). Une livraison annulée n'a pas de rang : elle dit ce qui reste à l'abonnement
	public static function getCustomerPresentation(Delivery $eDelivery): string {

		if($eDelivery['rank'] === NULL) {
			$left = $eDelivery['pass']['left'];
			$annotation = ($left > 0) ? p("Il vous reste {value} livraison", "Il vous reste {value} livraisons", $left) : '';
		} else {

			$annotation = s("{rank} sur {total}", ['rank' => PassUi::getRank($eDelivery['rank']), 'total' => $eDelivery['ranksTotal']]);

			if($eDelivery['leftOthers'] > 0) {
				$annotation .= ' · '.s("il vous en reste {value}", $eDelivery['leftOthers']);
			}

		}

		return PassUi::getCustomerOfferLine($eDelivery['pass'], $annotation);

	}

	public static function urlCorrect(Delivery $eDelivery): string {
		return '/pass/delivery:correct?id='.$eDelivery['id'];
	}

	// Le règlement d'une vente de livraison dans la liste des ventes est celui de son abonnement, que sa ligne nomme sans en
	// dire l'état : le retard d'un seul abonnement s'y lirait sur chacune de ses livraisons
	public static function getSalePayment(Pass $ePass): string {
		return '<div>'.PassUi::getSaleLink($ePass).'</div>';
	}

	/**
	 * La tête de la page d'une date : le retour à l'onglet des livraisons, et « Fermée » quand une offre a fermé la date et
	 * que plus rien n'y est à livrer. Le retard se lit sur la rangée « À livrer » (`getRecord()`).
	 */
	public static function getDateTitle(\structure\Structure $eStructure, string $date, \Collection $cDelivery, \Collection $cOfferClosed): string {

		$isClosed = (
			$cOfferClosed->notEmpty() and
			self::getToDeliver($cDelivery)->empty()
		);

		return \main\DesignUi::getPageHeader(
			s("Livraisons du {value}", PassUi::getDate($date)),
			state: $isClosed ? '<span class="badge badge-canceled badge-dot">'.s("Fermée").'</span>' : '',
			back: OfferUi::urlTab($eStructure, 'deliveries')
		);

	}

	// Les livraisons à faire ce jour-là, sans celles restées sur une date que leur offre a fermée
	private static function getToDeliver(\Collection $cDelivery): \Collection {
		return $cDelivery->find(fn(Delivery $e) => $e['status'] === Delivery::PLANNED and $e->isOnClosedDate() === FALSE);
	}

	/**
	 * La page d'une date, dans la forme de la fiche d'un abonnement (`PassUi::getOne()`) : ses rangées et ses gestes en
	 * disques côte à côte, puis la liste des livraisons. Chacune se coche, et la barre de sélection porte les gestes
	 * sur les livraisons cochées.
	 */
	public function getDate(\structure\Structure $eStructure, string $date, bool $due, \Collection $cDelivery, array $products, \Collection $cOfferClosed, int $owed, int $creatable, bool $closable, string $search): string {

		if(
			$cDelivery->empty() and
			$cOfferClosed->empty()
		) {
			return '<div class="util-empty"><p>'.s("Aucune livraison à cette date.").'</p></div>';
		}

		$h = '<div class="util-stack">';

			$h .= \main\DesignUi::getLayoutAside(
				\main\DesignUi::getRecord('<ul class="util-record-list">'.self::getRecord($eStructure, $date, $cDelivery, $products, $cOfferClosed, $owed).'</ul>'),
				self::getActions($eStructure, $date, $cDelivery, $creatable, $closable),
				'md',
				optional: TRUE
			);

			if($cDelivery->notEmpty()) {
				$h .= '<div class="pass-search-scope">';
					$h .= \main\DesignUi::getTitle('h3', s("Livraisons").' '.self::getSearchCounter($cDelivery->count()));
					$h .= self::getSearch($search, 'mb-1');
					$h .= self::getSearchEmpty(s("Aucune livraison à ce nom à cette date."));
					$h .= self::getList($date, $due, $cDelivery);
				$h .= '</div>';
			}

		$h .= '</div>';

		if($cDelivery->notEmpty()) {
			$h .= self::getBatch($eStructure, $date);
		}

		return $h;

	}

	/**
	 * Les rangées d'une date : ce qu'elle attend (`getDateWaiting()`, `getDateTone()`, `getDateDetails()`), ou ses livraisons
	 * faites quand elle n'attend plus rien, ce qu'il faut préparer, les offres qui ont fermé la date, puis les `$owed`
	 * abonnements qui ont un reste dû, avec la page « Reste dû » de la date. Une rangée qui n'a rien à dire ne s'écrit pas.
	 * « À livrer » garde son nom sur une date passée, « En retard » à côté du nombre.
	 */
	protected static function getRecord(\structure\Structure $eStructure, string $date, \Collection $cDelivery, array $products, \Collection $cOfferClosed, int $owed): string {

		$counts = self::countDeliveries($cDelivery);
		$waiting = self::getDateWaiting($counts);

		$h = '';

		if(
			$counts['open'] > 0 or
			$waiting !== []
		) {

			[$number, $label] = ($counts['open'] > 0) ? [$counts['open'], s("À livrer")] : array_shift($waiting);
			$tone = self::getDateTone($date, $counts['open']);
			$late = self::isDateLate($date, $counts['open']) ? ' '.PassUi::getPaymentTodo(s("En retard")) : '';

			$h .= \main\DesignUi::getRecordItem(
				mb_ucfirst($label),
				PassUi::getLead((string)$number, $tone === 'warning').$late.PassUi::getPrecision([self::getDateDetails($date, $counts, $waiting)]),
				class: match($tone) {
					'warning' => 'util-record-item-todo util-deck-accent-warning',
					'todo' => 'util-record-item-todo',
					'' => '',
				}
			);

		} else if($counts['done'] > 0) {
			$h .= \main\DesignUi::getRecordItem(s("Livrées"), PassUi::getLead((string)$counts['done']));
		}

		if($products !== []) {
			$h .= \main\DesignUi::getRecordItem(s("À préparer"), self::getPreparation($products));
		}

		foreach($cOfferClosed as $eOffer) {

			[$moved, $confirm] = self::getClosedMoved($date, $eOffer['reopenDates']);

			$h .= \main\DesignUi::getRecordItem(
				s("Date fermée"),
				encode($eOffer['name']).'<div class="util-annotation">'.$moved.'</div>',
				self::getReopen($eStructure, $eOffer, $date, $confirm)
			);

		}

		if($owed > 0) {

			$url = OfferUi::urlOwed($eStructure, $date);

			// Le lien de la valeur donne son encre, comme le nom du client sur la fiche d'un abonnement, et celui du chevron
			// couvre la rangée, qui s'ouvre entière
			$h .= \main\DesignUi::getRecordItem(
				s("Reste dû"),
				'<a href="'.$url.'">'.p("{value} abonnement", "{value} abonnements", $owed).'</a>',
				'<a href="'.$url.'">'.\Asset::icon('chevron-right').'</a>',
				'util-record-item-open'
			);

		}

		return $h;

	}

	/**
	 * Les gestes de la date en disques légendés, toujours dans le même ordre. Le fichier porte le contact des clients, il
	 * n'est offert qu'à qui la route `csv` l'ouvre, et ni lui ni la feuille ne sortent une livraison restée sur une date
	 * fermée : sans aucune autre, les deux gestes s'en vont.
	 */
	protected static function getActions(\structure\Structure $eStructure, string $date, \Collection $cDelivery, int $creatable, bool $closable): string {

		$query = '?structure='.$eStructure['id'].'&date='.$date;
		$actions = '';

		if($cDelivery->find(fn(Delivery $e) => $e->isOnClosedDate() === FALSE)->notEmpty()) {

			$actions .= \main\DesignUi::getDiscLink(s("Feuille de distribution"), 'file-pdf', ['data-ajax' => '/pass/delivery:pdf'.$query, 'data-ajax-method' => 'get', 'data-ajax-download' => '', 'data-waiter' => s("Export en cours")]);

			if($eStructure->canPersonalData()) {
				$actions .= \main\DesignUi::getDiscLink(s("Exporter en CSV"), 'filetype-csv', ['data-ajax' => '/pass/delivery:csv'.$query, 'data-ajax-method' => 'get', 'data-ajax-download' => '']);
			}

		}

		if($creatable > 0) {
			$actions .= \main\DesignUi::getDiscLink(p("Créer la vente", "Créer les ventes", $creatable), 'cart3', ['href' => '/pass/delivery:createSales'.$query]);
		}

		if($closable) {
			$actions .= \main\DesignUi::getDiscLink(s("Fermer la date"), 'calendar-x', ['href' => '/pass/delivery:closeDate'.$query]);
		}

		return ($actions === '') ? '' : '<div class="util-record-actions util-discs">'.$actions.'</div>';

	}

	/**
	 * Ce qu'il faut préparer pour la date, la quantité de chaque produit en gras. La liste est un `<span>` : une fiche à
	 * branches met en ligne le `<div>` que porte une valeur (`component.css`), et les produits s'y empileraient.
	 */
	public static function getPreparation(array $products): string {

		$h = '<span class="util-vignettes">';

			foreach($products as ['ePassProduct' => $ePassProduct, 'total' => $total]) {

				$eProduct = $ePassProduct['product'];

				$h .= \main\DesignUi::getVignette(
					'span',
					\product\ProductUi::getVignette($eProduct, '1.5rem'),
					'<span>'.encode($ePassProduct['name']).' <b>'.\product\UnitUi::getValue($total, $eProduct['unit'], TRUE).'</b></span>'
				);

			}

		$h .= '</span>';

		return $h;

	}

	// Ce qui est resté sur une date fermée n'y sera plus livré : seule une des `$open` livraisons à livrer met la date en retard
	protected static function isDateLate(string $date, int $open): bool {
		return ($open > 0 and $date < \Clock::date());
	}

	/**
	 * La teinte d'une date qui attend quelque chose, sur sa page, avec ses `$open` livraisons à livrer. Une date où il ne reste
	 * qu'à décaler ou à annuler attend un geste, la même teinte une fois passée.
	 *
	 * @return string `warning`, `todo`, ou vide sans teinte
	 */
	protected static function getDateTone(string $date, int $open): string {

		if(self::isDateLate($date, $open)) {
			return 'warning';
		}

		return ($open === 0) ? 'todo' : '';

	}

	/**
	 * Ce qui est resté sur une date que son offre a fermée, chaque nombre avec le geste attendu. La liste des dates et la page
	 * d'une date le lisent ici, l'une sur les comptes des dates, l'autre sur ceux de ses livraisons (`countDeliveries()`), et
	 * chacune nomme elle-même ce qui est à livrer.
	 *
	 * @param array{move?: int, cancel?: int} $closed La date dans `PassLib::fillNextClosed()`
	 * @return array<int, array{0: int, 1: string}>
	 */
	public static function getDateWaiting(array $closed): array {

		$move = $closed['move'] ?? 0;
		$cancel = $closed['cancel'] ?? 0;

		$waiting = [];

		if($move > 0) {
			$waiting[] = [$move, s("à décaler")];
		}

		if($cancel > 0) {
			$waiting[] = [$cancel, s("à annuler")];
		}

		return $waiting;

	}

	/**
	 * Ce qui se dit à côté du nombre d'une date, sur sa page : ce qui y est déjà livré, tu sur une date passée, puis
	 * `$waiting`, ce qu'elle attend et que le nombre ne dit pas.
	 *
	 * @param array{done: int} $deliveries Les comptes de `countDeliveries()`
	 * @param array<int, array{0: int, 1: string}> $waiting
	 */
	protected static function getDateDetails(string $date, array $deliveries, array $waiting): string {

		$details = [];

		if(
			$deliveries['done'] > 0 and
			$date >= \Clock::date()
		) {
			$details[] = p("{value} livrée", "{value} livrées", $deliveries['done']);
		}

		foreach($waiting as [$number, $label]) {
			$details[] = $number.' '.$label;
		}

		return implode(', ', $details);

	}

	/**
	 * Les livraisons d'une date dans les comptes que lisent `getDateWaiting()` et `getDateDetails()` : à livrer, faites, ou
	 * restées sur une date que leur offre a fermée, à décaler ou à annuler (`Delivery::isToMove()`).
	 *
	 * @return array{open: int, done: int, move: int, cancel: int}
	 */
	protected static function countDeliveries(\Collection $cDelivery): array {

		$cDeliveryClosed = $cDelivery->find(fn(Delivery $e) => $e->isOnClosedDate());
		$move = $cDeliveryClosed->find(fn(Delivery $e) => $e->isToMove())->count();

		return [
			'open' => self::getToDeliver($cDelivery)->count(),
			'done' => $cDelivery->find(fn(Delivery $e) => $e['status'] === Delivery::DONE)->count(),
			'move' => $move,
			'cancel' => $cDeliveryClosed->count() - $move,
		];

	}

	/**
	 * Le champ qui retrouve un abonné par son nom, comme celui du sélecteur de structure (`\structure\SelectorUi`) :
	 * `PassSearch` (`pass.js`) filtre la liste sur place et garde la saisie dans l'adresse du calque, que « Marquer
	 * livrée » relit, d'où `$search` rendu dans le champ et appliqué à l'affichage.
	 */
	public static function getSearch(string $search, string $class = ''): string {

		// « Reste dû » d'une date l'appelle sans `DeliveryUi`, dont le constructeur charge pass.js
		\Asset::js('pass', 'pass.js');

		$h = '<div class="pass-search'.($class === '' ? '' : ' '.$class).'" onrender="PassSearch.filter(this.qs(\'input\'))">';
			$h .= new \util\FormUi()->text('search', $search, ['placeholder' => s("Nom du client…"), 'clearable' => TRUE, 'autocomplete' => 'off']);
		$h .= '</div>';

		return $h;

	}

	// Ce que l'écran dit quand la recherche ne garde rien
	public static function getSearchEmpty(string $text): string {
		return \main\DesignUi::getEmpty([$text], attributes: ['class' => 'pass-search-empty hide']);
	}

	// Le nombre de lignes d'une liste, que `PassSearch` remplace par celui des lignes trouvées pendant une recherche
	public static function getSearchCounter(int $number): string {
		return \main\DesignUi::getCounter('<span class="pass-search-count" data-total="'.$number.'">'.$number.'</span>');
	}

	/**
	 * Les livraisons de la date, celles à faire puis les livrées, d'une seule suite au bureau comme au téléphone (décidé le
	 * 2026-12-24) : une livrée le dit à la suite du nom, et rien ne se replie. La sélection reprend celle des adhérents d'une
	 * AMAP (`\amap\CustomerUi`) : une case par livraison, une case de tête, et la barre de `getBatch()`.
	 */
	protected static function getList(string $date, bool $due, \Collection $cDelivery): string {

		$h = '<div class="util-table util-table-hover util-table-middle util-table-stack util-table-stack-compact util-list-cards pass-delivery-list" data-batch="#batch-pass-delivery" data-date="'.$date.'">';

			$h .= '<div class="util-table-head">';
				$h .= '<div>';
					$h .= \main\DesignUi::getCheckbox('label', new \util\FormUi()->inputCheckbox(NULL, '1', ['id' => 'pass-delivery-all', 'class' => 'batch-all', 'oninput' => 'PassDelivery.toggleSelection(this)']));
					$h .= '<label for="pass-delivery-all" class="util-table-stack-card-only">'.s("Tout sélectionner").'</label>';
				$h .= '</div>';
				$h .= '<div>'.s("Client").'</div>';
				$h .= '<div>'.s("Contenu").'</div>';
				$h .= '<div>'.s("Règlement").'</div>';
				$h .= '<div>'.s("Offre").'</div>';
				$h .= '<div>'.s("Vente").'</div>';
				$h .= '<div></div>';
				$h .= '<div></div>';
			$h .= '</div>';

			foreach([Delivery::PLANNED, Delivery::DONE] as $status) {

				foreach($cDelivery->find(fn(Delivery $e) => $e['status'] === $status) as $eDelivery) {
					$h .= self::getListRow($date, $due, $eDelivery);
				}

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Une livraison de la date. La ligne ouvre la fiche de l'abonnement, qui y ramène (`PassUi::getTitle()`), et le
	 * règlement, celui de l'abonnement, s'y lit une fois (`paymentShown`).
	 */
	protected static function getListRow(string $date, bool $due, Delivery $eDelivery): string {

		$ePass = $eDelivery['pass'];
		$isLeft = ($eDelivery['status'] === Delivery::PLANNED and $eDelivery->isOnClosedDate());

		// Ce que chaque geste de la barre accepte, que `Batch.updateMenu()` compte sur la sélection. Une livraison restée sur une
		// date fermée se décale ou s'annule seule : sa case est éteinte
		$batch = [];

		if($isLeft === FALSE) {

			$batch[] = 'accept-export';

			if($eDelivery->canWrite()) {
				array_push($batch, ...self::getBatchStatuses($due, $eDelivery));
			}

		}

		$attributes = ['oninput' => 'PassDelivery.changeSelection()', 'data-batch' => implode(' ', $batch)];

		if($isLeft) {
			$attributes['disabled'] = 'disabled';
		}

		// Ce que « Préparé » annonce : cette livraison attend encore sa vente (`PassDelivery`)
		if(
			$eDelivery['status'] === Delivery::PLANNED and
			$eDelivery['sale']->empty()
		) {
			$attributes['data-unsold'] = '1';
		}

		$h = '<div class="util-table-row util-table-row-open" data-name="'.encode($ePass['customer']->getName()).'">';

			$h .= '<div>'.\main\DesignUi::getCheckbox('label', new \util\FormUi()->inputCheckbox('batch[]', $eDelivery['id'], $attributes)).'</div>';

			$h .= '<div>'.PassUi::getCustomer($ePass).'</div>';

			$h .= '<div>'.self::getContent($ePass['cPassProduct']).'</div>';
			$h .= $eDelivery['paymentShown'] ? PassUi::getPaymentListCell($ePass, $date) : '<div class="util-table-stack-action"></div>';

			$h .= '<div class="hide-sm-down">';
				$h .= encode($ePass['offer']['name']);
				$h .= '<div class="util-annotation">'.s("{rank} sur {total}", ['rank' => PassUi::getRank($eDelivery['rank']), 'total' => $eDelivery['ranksTotal']]).'</div>';
			$h .= '</div>';

			// Une livraison n'a de vente qu'une fois livrée ou par « Créer les ventes »
			$h .= '<div class="hide-sm-down">'.($eDelivery['sale']->empty() ? '' : \selling\SaleUi::link($eDelivery['sale'])).'</div>';

			$h .= '<div class="util-table-stack-answer">'.self::getListAnswer($date, $due, $eDelivery).'</div>';
			// Au téléphone, la flèche tient sur la rangée du nom : sur la seconde (`util-table-stack-action-below`), elle
			// passerait seule dessous dès que le contenu et le bouton la remplissent
			$h .= '<div class="util-table-stack-action"><a href="'.PassUi::url($ePass).'?origin=delivery&date='.$date.'">'.\Asset::icon('chevron-right').'</a></div>';
			$h .= \main\DesignUi::getListSwipe(self::getSwipe($date, $eDelivery), 'div');

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les états que la barre peut donner à cette livraison : `accept-<état>` pour chacun, `accept-status` quand il y en a un, et
	 * `accept-undo` pour une livrée, dont le retour à Confirmé passe par un panneau.
	 *
	 * @return list<string>
	 */
	protected static function getBatchStatuses(bool $due, Delivery $eDelivery): array {

		$batch = [];

		if($eDelivery['status'] === Delivery::DONE) {

			if($eDelivery->acceptUndo()) {
				$batch = ['accept-'.\selling\Sale::CONFIRMED, 'accept-undo'];
			}

		} else {

			if($due and $eDelivery->acceptDone()) {
				$batch[] = 'accept-'.\selling\Sale::DELIVERED;
			}

			foreach([\selling\Sale::CONFIRMED, \selling\Sale::PREPARED] as $status) {
				if($eDelivery->acceptSaleStatus($status)) {
					$batch[] = 'accept-'.$status;
				}
			}

		}

		return ($batch === []) ? [] : ['accept-status', ...$batch];

	}

	/**
	 * L'état d'une livraison et ceux où elle peut aller, par le menu d'une vente (`\selling\SaleUi::getPreparationStatusMenu()`),
	 * qu'elle ait déjà la sienne ou non. Celle restée sur une date que son offre a fermée dit ce qu'elle attend.
	 */
	protected static function getListAnswer(string $date, bool $due, Delivery $eDelivery): string {

		$status = $eDelivery->getSaleStatus();

		if($status === NULL) {

			$state = $eDelivery->isToMove() ? s("À décaler, date fermée") : s("À annuler, date fermée");

			return '<div>'.PassUi::getPaymentTodo($state).'</div>'.self::getClosedGesture($eDelivery);

		}

		$label = \selling\SaleUi::p('preparationStatus')->values[$status];

		if($eDelivery->canWrite() === FALSE) {
			return \selling\SaleUi::getPreparationStatusReadonly($status, $label);
		}

		if($eDelivery->isFrozen()) {
			return \selling\SaleUi::getPreparationStatusLocked($status, $label);
		}

		$post = self::getRowPost($date, $eDelivery);
		$entries = '';

		if($status === \selling\Sale::DELIVERED) {

			if($eDelivery->acceptUndo()) {
				$entries .= self::getStatusEntry(\selling\Sale::CONFIRMED, 'data-ajax="/pass/delivery:undoCollection" '.$post);
			}

		} else {

			if($due) {
				$entries .= self::getStatusEntry(\selling\Sale::DELIVERED, self::getDoneTarget($eDelivery['structure'], 'data-ajax="/pass/delivery:doUpdateDeliveredCollection" '.$post));
			}

			$entries .= ($status === \selling\Sale::PREPARED) ?
				self::getStatusEntry(\selling\Sale::CONFIRMED, 'data-ajax="/pass/delivery:doUpdateConfirmedCollection" post-from="'.\selling\Sale::PREPARED.'" '.$post) :
				self::getStatusEntry(\selling\Sale::PREPARED, 'data-ajax="/pass/delivery:doUpdatePreparedCollection" '.$post);

			if($eDelivery->assertCancel()) {
				$entries .= '<div class="dropdown-divider"></div>';
				$entries .= self::getStatusEntry(\selling\Sale::CANCELED, 'href="/pass/delivery:cancel?id='.$eDelivery['id'].'"');
			}

		}

		return \selling\SaleUi::getPreparationStatusMenu('pass-delivery-'.$eDelivery['id'], $status, $label, $entries);

	}

	// Une seule livraison de la date, dans la forme qu'une sélection envoie
	private static function getRowPost(string $date, Delivery $eDelivery): string {
		return 'post-structure="'.$eDelivery['structure']['id'].'" '.attrAjaxBody([['deliveries['.$date.']', (string)$eDelivery['id']]]);
	}

	public static function getStatusEntry(string $status, string $target): string {
		return \selling\SaleUi::getPreparationStatusEntry($status, $target.' class="dropdown-item"');
	}

	/** Ce que fait « Livré » : `$target`, ou le formulaire des informations légales, que la route demande avant d'écrire. */
	public static function getDoneTarget(\structure\Structure $eStructure, string $target): string {
		return $eStructure->isLegalInfo() ? $target : 'href="/structure/structure:updateLegal?id='.$eStructure['id'].'"';
	}

	/**
	 * Les morceaux de la question que pose un changement d'état sur plusieurs livraisons, chacun avec ses valeurs entre
	 * accolades. La pastille d'une date les assemble ici (`getStatusConfirm()`), et la barre selon ce qui est coché
	 * (`PassStatus.getConfirm()`, `pass.js`).
	 *
	 * @return array<string, string>
	 */
	public static function getStatusTexts(): array {

		$raw = ['date' => '{date}', 'dates' => '{dates}', 'count' => '{count}', 'sales' => '{sales}', 'deliveries' => '{deliveries}'];

		return [
			'delivery' => s("la livraison"),
			'deliveryDate' => s("la livraison du {date}", $raw),
			'deliveries' => s("les {count} livraisons", $raw),
			'deliveriesDate' => s("les {count} livraisons du {date}", $raw),
			'deliveriesDates' => s("les {count} livraisons de {dates} dates", $raw),
			'saleOwn' => s("sa vente"),
			'saleOne' => s("une vente"),
			'sales' => s("{sales} ventes", $raw),
			'delivered' => s("Marquer {deliveries} comme livrées ?", $raw),
			'deliveredOne' => s("Marquer {deliveries} comme livrée ?", $raw),
			'confirmed' => s("Repasser {deliveries} à Confirmé ?", $raw),
			'prepared' => s("Passer {deliveries} à Préparé ?", $raw),
			'preparedSales' => s("Passer {deliveries} à Préparé et créer {sales} ?", $raw),
		];

	}

	/** La question d'une pastille : `$count` livraisons de la date, dont `$unsold` attendent leur vente. */
	public static function getStatusConfirm(string $status, string $date, int $count, int $unsold): string {

		$texts = self::getStatusTexts();

		$deliveries = strtr($texts[($count === 1) ? 'deliveryDate' : 'deliveriesDate'], ['{count}' => \util\TextUi::number($count), '{date}' => PassUi::getDate($date)]);

		if($status === \selling\Sale::PREPARED and $unsold > 0) {

			if($unsold > 1) {
				$sales = strtr($texts['sales'], ['{sales}' => \util\TextUi::number($unsold)]);
			} else {
				$sales = $texts[($count === 1) ? 'saleOwn' : 'saleOne'];
			}

			return strtr($texts['preparedSales'], ['{deliveries}' => $deliveries, '{sales}' => $sales]);

		}

		return strtr($texts[($status === \selling\Sale::DELIVERED and $count === 1) ? 'deliveredOne' : $status], ['{deliveries}' => $deliveries]);

	}

	/**
	 * Le retour à Confirmé d'une livrée, au glissé du téléphone aussi. Refusé, le geste n'y est pas : la fiche que la ligne
	 * ouvre éteint « Corriger » sous la raison du refus, ou la dit dans le panneau qu'il ouvre (`getUndoRefusal()`).
	 */
	protected static function getSwipe(string $date, Delivery $eDelivery): string {

		if(
			$eDelivery['status'] !== Delivery::DONE or
			$eDelivery->canWrite() === FALSE or
			$eDelivery->acceptUndo() === FALSE
		) {
			return '';
		}

		return \main\DesignUi::getListSwipeAction('arrow-counterclockwise', s("Repasser à Confirmé"), 'secondary', 'data-ajax="/pass/delivery:undoCollection" '.self::getRowPost($date, $eDelivery));

	}

	// Le geste qu'attend une livraison à faire restée sur une date que son offre a fermée, dans cette liste et sur la fiche
	public static function getClosedGesture(Delivery $eDelivery): string {

		if($eDelivery->isToMove()) {
			return $eDelivery->canWrite() ? '<a href="/pass/delivery:move?id='.$eDelivery['id'].'" class="btn btn-sm btn-outline-primary">'.s("Décaler la livraison").'</a>' : '';
		}

		if($eDelivery->canManage() === FALSE) {
			return '';
		}

		if($eDelivery->acceptCancel()) {
			return '<a href="/pass/delivery:cancel?id='.$eDelivery['id'].'" class="btn btn-sm btn-outline-primary">'.s("Annuler la livraison").'</a>';
		}

		return self::getGestureRefused(s("Annuler la livraison"), $eDelivery->isFrozen() ? s("Exercice clos") : s("Acompte facturé"));

	}

	// Un geste que l'état de la livraison ou de son abonnement interdit, à sa place, éteint, sous sa cause, dans cette liste,
	// sur la fiche et dans « Corriger une livraison »
	public static function getGestureRefused(string $label, string $reason): string {
		return '<div class="util-annotation">'.$reason.'</div><a class="btn btn-sm btn-outline-primary disabled">'.$label.'</a>';
	}

	/**
	 * Pourquoi une livraison faite ne se remet pas à livrer (`Delivery::acceptUndo()`), en deux mots. La résiliation ne
	 * se dit que quand c'est elle qui ferme le geste : la livraison qui a clos un abonnement résilié se remet à livrer
	 * (`Delivery::acceptUndoCanceled()`), et c'est alors la cagnotte désactivée qui l'empêche.
	 */
	public static function getUndoRefusal(Delivery $eDelivery): string {

		$ePass = $eDelivery['pass'];

		if($eDelivery->isFrozen()) {
			return s("Exercice clos");
		}

		if(
			$ePass['status'] === Pass::CANCELED and
			$eDelivery->acceptUndoCanceled() === FALSE
		) {
			return s("Abonnement résilié");
		}

		// L'abonnement suivant pris, le geste reste ouvert, sauf quand c'est la seule livraison de l'abonnement
		if(
			$ePass['renewed'] and
			$ePass['planned'] === 0 and
			$ePass['done'] === 1
		) {
			return s("Abonnement renouvelé");
		}

		if($ePass['customer']->isPrivate() === FALSE) {
			return s("Client professionnel");
		}

		return s("Cagnotte désactivée");

	}

	/**
	 * La barre de la sélection (`\util\BatchUi::group()`), sur le modèle des adhérents d'une AMAP : « État », puis le fichier et
	 * la feuille, qui reprennent les routes `csv` et `pdf` de la date, bornées aux livraisons cochées ; le fichier porte le
	 * contact des clients, il n'est offert qu'à qui la route `csv` l'ouvre.
	 */
	protected static function getBatch(\structure\Structure $eStructure, string $date): string {

		$query = '?structure='.$eStructure['id'].'&date='.$date;

		$menu = self::getBatchStatus($eStructure, undo: TRUE);

		if($eStructure->canPersonalData()) {
			$menu .= '<a data-ajax="/pass/delivery:csv'.$query.'" data-ajax-method="get" data-ajax-download="" data-batch-test="accept-export" data-batch-contains="get" class="batch-item">';
				$menu .= \Asset::icon('filetype-csv');
				$menu .= '<span>'.s("Exporter en CSV").'</span>';
			$menu .= '</a>';
		}

		$menu .= '<a data-ajax="/pass/delivery:pdf'.$query.'" data-ajax-method="get" data-ajax-download="" data-waiter="'.s("Export en cours").'" data-batch-test="accept-export" data-batch-contains="get" class="batch-item">';
			$menu .= \Asset::icon('file-pdf');
			$menu .= '<span>'.s("Feuille de distribution").'</span>';
		$menu .= '</a>';

		return \util\BatchUi::group('batch-pass-delivery', $menu, title: s("Pour les livraisons sélectionnées"));

	}

	/**
	 * L'entrée « État » d'une barre, dans la forme de celle des ventes (`\selling\SaleUi::getBatch()`), dont la feuille porte les
	 * pastilles. Chaque état mène à sa route, dit combien de livraisons il touche et pose sa question :
	 * `PassStatus` (`pass.js`) les écrit à chaque sélection, avec ce qui part au serveur.
	 *
	 * `$origin` : `dates` depuis l'onglet des dates. `$undo` : la sélection peut porter des livrées. « Confirmé » s'écrit alors deux fois, chacun dans son enveloppe : le geste
	 * sur des préparées, et le panneau qui dit ce que rend une livrée dès qu'il y en a une.
	 */
	public static function getBatchStatus(\structure\Structure $eStructure, ?string $origin = NULL, bool $undo = FALSE): string {

		\Asset::css('selling', 'sale.css');

		// Chaque état et la classe de sa pastille
		$statuses = [
			\selling\Sale::CONFIRMED => 'sale-preparation-status-confirmed-button',
			\selling\Sale::PREPARED => 'sale-preparation-status-prepared-button',
			\selling\Sale::DELIVERED => 'sale-preparation-status-delivered-button',
		];
		$post = 'post-structure="'.$eStructure['id'].'"'.(($origin === NULL) ? '' : ' post-origin="'.$origin.'"');

		$getEntry = function(string $status, string $target, bool $panel = FALSE): string {

			$test = 'accept-'.$status;

			$h = '<div data-batch-test="'.$test.'" data-batch-not-contains="hide">';
				$h .= '<a '.$target.' data-status="'.$status.'"'.($panel ? ' data-panel' : '').' class="dropdown-item batch-'.$status.'">';
					$h .= '<span class="badge badge-'.$status.'">'.\selling\SaleUi::p('preparationStatus')->values[$status].'</span>';
					$h .= '  '.\main\DesignUi::getCounter('', attributes: ['data-count' => '']);
				$h .= '</a>';
			$h .= '</div>';

			return $h;

		};

		$waiter = ' data-waiter="'.s("Enregistrement en cours...").'"';

		$h = '<a data-dropdown="top-start" class="batch-preparation-status batch-item" data-batch-test="accept-status" data-batch-not-contains="hide">';
			$h .= '<div class="batch-preparation-status-list">';
				foreach($statuses as $status => $button) {
					$h .= '<span class="batch-'.$status.' '.$button.'" data-batch-test="accept-'.$status.'" data-batch-not-contains="not-visible"></span>';
				}
			$h .= '</div>';
			$h .= '<span>'.s("État").'</span>';
		$h .= '</a>';

		$h .= '<div class="dropdown-list" '.attr('data-texts', json_encode(self::getStatusTexts())).'>';

			$h .= '<div class="dropdown-title">'.s("Changer d'état").'</div>';

			foreach(array_keys($statuses) as $status) {

				$target = 'data-ajax="/pass/delivery:doUpdate'.ucfirst($status).'Collection" '.$post.$waiter;

				// Le geste direct ne reprend que des préparées
				if($status === \selling\Sale::CONFIRMED) {
					$target .= ' post-from="'.\selling\Sale::PREPARED.'"';
				}

				if($status === \selling\Sale::DELIVERED) {
					$target = self::getDoneTarget($eStructure, $target);
				}

				if($status === \selling\Sale::CONFIRMED and $undo) {
					$h .= '<div data-batch-test="accept-undo" data-batch-contains="hide">'.$getEntry($status, $target).'</div>';
					$h .= '<div data-batch-test="accept-undo" data-batch-not-contains="hide">'.$getEntry($status, 'data-ajax="/pass/delivery:undoCollection" '.$post, TRUE).'</div>';
				} else {
					$h .= $getEntry($status, $target);
				}

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Où sont parties les livraisons d'une date fermée d'une offre (`$reopenDates`, `DeliveryLib::getReopenDates()`), et ce
	 * que la rouvrir demande de confirmer, rien quand elle n'en ramène aucune.
	 *
	 * @return array{0: string, 1: string}
	 */
	protected static function getClosedMoved(string $date, array $reopenDates): array {

		// Sans le nom du jour, que le nom d'une offre porte souvent (« Panier du jeudi »), ici comme dans la confirmation
		$getDay = fn(string $date) => \util\DateUi::textual($date, PassUi::getDateFormat($date));

		$dates = array_unique($reopenDates);
		$number = count($reopenDates);

		if($number === 0) {
			return [s("Aucune livraison reportée"), ''];
		}

		if(count($dates) === 1) {

			$from = $getDay($dates[array_key_first($dates)]);

			return [
				p("{value} livraison reportée au {date}", "{value} livraisons reportées au {date}", $number, ['date' => $from]),
				p("La livraison reportée au {from} revient au {to}.", "Les {value} livraisons reportées au {from} reviennent au {to}.", $number, ['from' => $from, 'to' => $getDay($date)]),
			];

		}

		return [
			s("{value} livraisons reportées", $number),
			s("Les {value} livraisons reportées reviennent au {to}.", ['value' => $number, 'to' => $getDay($date)]),
		];

	}

	// « Rouvrir » une date qu'une offre a fermée, sur la page de la date et dans « Rouvrir une date »
	protected static function getReopen(\structure\Structure $eStructure, Offer $eOffer, string $date, string $confirm): string {

		if($eOffer->canCloseDate() === FALSE) {
			return '';
		}

		return '<a data-ajax="/pass/delivery:doReopenDate" post-structure="'.$eStructure['id'].'" post-offer="'.$eOffer['id'].'" post-date="'.$date.'"'.($confirm === '' ? '' : ' data-confirm="'.encode($confirm).'"').' class="btn btn-sm btn-outline-primary">'.s("Rouvrir").'</a>';

	}

	/**
	 * « Rouvrir une date », depuis la console : les dates fermées de l'offre à partir d'aujourd'hui, avec ce que chacune a
	 * reporté (`$reopenDates`, par date). Le rechargement qui suit le geste referme le panneau.
	 */
	public function reopenDate(\structure\Structure $eStructure, Offer $eOffer, array $reopenDates): \Panel {

		$rows = '';

		foreach($reopenDates as $date => $dates) {

			[$moved, $confirm] = self::getClosedMoved($date, $dates);
			$reopen = self::getReopen($eStructure, $eOffer, $date, $confirm);

			$rows .= '<div class="util-deck-row">';
				$rows .= '<div class="util-deck-row-name">';
					$rows .= mb_ucfirst(PassUi::getDate($date)).' <span class="badge badge-canceled badge-dot">'.s("Fermée").'</span>';
					$rows .= '<div class="util-annotation">'.$moved.'</div>';
				$rows .= '</div>';
				if($reopen !== '') {
					$rows .= '<div class="util-deck-gestures">'.$reopen.'</div>';
				}
			$rows .= '</div>';

		}

		return new \Panel(
			id: 'panel-pass-reopen-date',
			title: s("Rouvrir une date"),
			subTitle: encode($eOffer['name']),
			width: \Panel::SHORT,
			body: ($rows === '') ? \main\DesignUi::getEmpty([s("Aucune date à venir n'est fermée.")]) : '<div class="util-deck util-deck-flat">'.$rows.'</div>'
		);

	}

	/**
	 * « Fermer une date », pesé avant le geste comme « Créer les ventes » : chaque livraison à faire de la date passe à
	 * la première date libre de son abonnement après elle, ou à la date suivante d'une liste, même déjà prise, les livrées
	 * restent. Un client qui en recevra plusieurs le même jour se lit avant le geste (`getCloseReceived()`). Ouvert
	 * depuis la console, le panneau fait choisir la date et se repeint à chaque choix, sous le même id ; ouvert depuis
	 * la liste de préparation, il ferme sa date pour toutes les offres qui la livrent et le peuvent, l'inventaire rangé
	 * par offre. Une offre du jour qui ne le peut pas, `$cOfferRefused`, prend sa place parmi les autres, avec la raison
	 * du refus. `$done` compte les livraisons déjà faites qui restent à la date, et `$cOfferCount` les offres sans date
	 * fixée qui y livrent, que la fermeture ne touche pas.
	 */
	public function closeDate(\structure\Structure $eStructure, Offer $eOffer, ?string $date, bool $late, array $closableDates, \Collection $cDelivery, int $done, \Collection $cOfferRefused, \Collection $cOfferCount): \Panel {

		if($date === NULL) {

			return new \Panel(
				id: 'panel-pass-close-date',
				title: s("Fermer une date"),
				subTitle: encode($eOffer['name']),
				body: '<div class="util-empty"><p>'.s("Aucune date de cette offre ne peut être fermée.").'</p></div>'
			);

		}

		$h = '';

		if($eOffer->notEmpty()) {

			$form = new \util\FormUi();

			$values = [];

			foreach($closableDates as $closableDate => $customers) {
				$values[$closableDate] = mb_ucfirst(PassUi::getDate($closableDate)).($customers > 0 ? ', '.p("{value} abonné", "{value} abonnés", $customers) : '');
			}

			$h .= $form->openAjax('/pass/delivery:closeDate', ['method' => 'get', 'class' => 'form-columns form-columns-33 form-columns-xs mb-1']);
				$h .= $form->hidden('structure', $eStructure);
				$h .= $form->hidden('offer', $eOffer);
				$h .= $form->group(s("Date"), $form->select('date', $values, $date, ['required' => TRUE, 'onchange' => 'this.form.requestSubmit()']), ['data-wrapper' => 'date']);
			$h .= $form->close();

		}

		$day = PassUi::getDate($date);

		// Seules les livraisons qui se décalent sont reportées : celle d'un abonnement résilié reste, comme une livrée
		$cDeliveryPlanned = $cDelivery->find(fn(Delivery $e) => $e->acceptMove());
		$cDeliveryLeft = $cDelivery->find(fn(Delivery $e) => $e['status'] === Delivery::PLANNED and $e->acceptMove() === FALSE);
		// Un abonné est un client : il compte une fois pour deux abonnements reportés
		$customers = $cDeliveryPlanned->getColumnCollection('pass')->getColumnCollection('customer', 'customer')->count();
		$targets = array_unique($cDeliveryPlanned->getColumn('dateTarget'));
		$sales = $cDeliveryPlanned->find(fn(Delivery $e) => $e['sale']->notEmpty())->count();

		$intro = ($customers === 0) ?
			s("Vous fermez le {value}.", $day) :
			p("Vous fermez le {day} pour <b>{value} abonné</b>.", "Vous fermez le {day} pour <b>{value} abonnés</b>.", $customers, ['day' => $day]);

		$consequences = [];

		if($cDeliveryPlanned->notEmpty()) {

			$number = $cDeliveryPlanned->count();
			$cDeliverySeveral = $cDeliveryPlanned->find(fn(Delivery $e) => $e['received'] > 1);

			if($cDeliverySeveral->notEmpty()) {
				$text = self::getCloseReceived($number, $targets, $cDeliverySeveral, $late);
			} else if(count($targets) === 1) {

				$target = PassUi::getDate($targets[array_key_first($targets)]);

				$text = $late ?
					p("<b>{value} livraison</b> en retard est reportée au <b>{target}</b>, la première date libre de l'abonnement.", "<b>{value} livraisons</b> en retard sont reportées au <b>{target}</b>, la première date libre de chaque abonnement.", $number, ['target' => $target]) :
					p("<b>{value} livraison</b> est reportée au <b>{target}</b>, la première date libre de l'abonnement.", "<b>{value} livraisons</b> sont reportées au <b>{target}</b>, la première date libre de chaque abonnement.", $number, ['target' => $target]);

			} else {

				$text = $late ?
					p("<b>{value} livraison</b> en retard est reportée à la première date libre de l'abonnement.", "<b>{value} livraisons</b> en retard sont reportées à la première date libre de chaque abonnement.", $number) :
					p("<b>{value} livraison</b> est reportée à la première date libre de l'abonnement.", "<b>{value} livraisons</b> sont reportées à la première date libre de chaque abonnement.", $number);

			}

			$consequences[] = ['icon' => 'calendar-week', 'text' => $text];

		}

		if($sales > 0) {
			$consequences[] = ['icon' => 'cart3', 'text' => p("<b>{value} vente</b> déjà créée est reportée avec sa livraison.", "<b>{value} ventes</b> déjà créées sont reportées avec leur livraison.", $sales)];
		}

		// La livraison d'un abonnement résilié ne se décale pas, elle s'annule (`Delivery::acceptCancel()`)
		if($cDeliveryLeft->notEmpty()) {

			$line = p("<b>{value} livraison</b> d'un abonnement résilié reste au {day}.", "<b>{value} livraisons</b> d'abonnements résiliés restent au {day}.", $cDeliveryLeft->count(), ['day' => $day]);

			foreach($cDeliveryLeft as $eDelivery) {

				if($eDelivery->assertCancel()) {
					$line .= '<br/><a href="/pass/delivery:cancel?id='.$eDelivery['id'].'">'.s("Annuler la livraison {value}", \entry\IntentionUi::of(encode($eDelivery['pass']['customer']->getName()), lower: FALSE)).'</a>';
				}

			}

			$consequences[] = ['icon' => 'calendar-x', 'text' => $line];

		}

		if($late === FALSE) {
			$consequences[] = ['icon' => 'person-plus', 'text' => s("Les nouveaux abonnés n'ont pas de livraison ce jour-là.")];
		}

		$rest = [];

		if($done > 0) {
			$rest[] = p("<b>{value} livraison</b> déjà livrée reste au {day}, avec sa vente.", "<b>{value} livraisons</b> déjà livrées restent au {day}, avec leur vente.", $done, ['day' => $day]);
		}

		if($cOfferCount->notEmpty()) {
			$rest[] = s("Rien ne change pour {value}, sans date fixée.", \structure\ConfigurationUi::getEnumeration(array_map(encode(...), $cOfferCount->getColumn('name'))));
		}

		$rest[] = s("Le nombre de livraisons de chaque abonné ne change pas.");
		$rest[] = s("Les abonnés ne sont pas prévenus, aucun e-mail ne part.");

		// « Rouvrir », dans la liste de préparation de la date, ramène chaque livraison reportée
		$h .= \main\DesignUi::getWeigh('info', 'calendar-x', NULL, $intro, $consequences, $rest, TRUE);

		if(
			$cDeliveryPlanned->notEmpty() or
			$cOfferRefused->notEmpty()
		) {

			$h .= '<div class="util-table util-table-hover util-table-middle util-table-stack util-table-stack-compact util-list-cards pass-close mt-2">';

				$h .= '<div class="util-table-head">';
					$h .= '<div>'.s("Client").'</div>';
					$h .= '<div>'.s("Livraison").'</div>';
					$h .= '<div>'.s("Vente").'</div>';
					$h .= '<div>'.s("Passe au").'</div>';
				$h .= '</div>';

				// Lu avant la boucle, une collection n'ayant qu'un curseur
				$counts = array_count_values($cDeliveryPlanned->makeArray(fn(Delivery $e) => $e['pass']['offer']['id']));

				$eOfferCurrent = new Offer();
				$offersRefused = [];

				foreach($cOfferRefused as $eOfferRefused) {
					$offersRefused[] = $eOfferRefused;
				}

				foreach($cDeliveryPlanned as $eDelivery) {

					$ePass = $eDelivery['pass'];

					// Ouvert depuis l'offre, le panneau la nomme en sous-titre
					if($eOffer->empty() and $ePass['offer']->is($eOfferCurrent) === FALSE) {

						// Les offres refusées viennent à leur rang dans l'ordre des noms, celui de `getCloseReport()`
						while(
							$offersRefused !== [] and
							$offersRefused[0]['name'] < $ePass['offer']['name']
						) {
							$h .= self::getRefusedOffer(array_shift($offersRefused), $date);
						}

						$eOfferCurrent = $ePass['offer'];
						$h .= '<div class="util-table-title">'.encode($ePass['offer']['name']).' '.\main\DesignUi::getCounter($counts[$ePass['offer']['id']]).'</div>';

					}

					$target = PassUi::getDate($eDelivery['dateTarget']);

					$h .= '<a href="'.PassUi::url($ePass).'" class="util-table-row">';
						$h .= '<div>'.encode($ePass['customer']->getName()).'</div>';
						$h .= '<div>'.s("{rank} sur {total}", ['rank' => PassUi::getRank($eDelivery['rank']), 'total' => $eDelivery['ranksTotal']]).'</div>';
						// Le numéro seul : la ligne est déjà un lien
						$h .= '<div class="hide-sm-down">'.($eDelivery['sale']->empty() ? '' : $eDelivery['sale']['document']).'</div>';
						$h .= '<div>';
							// Sans la colonne qui la nomme, la date se dit en entier
							$h .= '<span class="util-table-stack-table-only">'.mb_ucfirst($target).'</span>';
							$h .= '<span class="util-table-stack-card-only">'.s("passe au {value}", $target).'</span>';
							if($eDelivery['taken']) {
								$h .= '<div class="util-annotation">'.s("déjà une livraison").'</div>';
							}
						$h .= '</div>';
					$h .= '</a>';

				}

				foreach($offersRefused as $eOfferRefused) {
					$h .= self::getRefusedOffer($eOfferRefused, $date);
				}

			$h .= '</div>';

		}

		$footer = '<div class="flex-buttons">';
			$footer .= '<a data-ajax="/pass/delivery:doCloseDate" post-structure="'.$eStructure['id'].'"'.($eOffer->notEmpty() ? ' post-offer="'.$eOffer['id'].'"' : '').' post-date="'.$date.'" class="btn btn-primary">'.\Asset::icon('calendar-x').' '.s("Fermer le {value}", $day).'</a>';
		$footer .= '</div>';

		return new \Panel(
			id: 'panel-pass-close-date',
			title: $eOffer->notEmpty() ? s("Fermer une date") : s("Fermer le {value}", $day),
			subTitle: $eOffer->notEmpty() ? encode($eOffer['name']) : NULL,
			body: $h,
			footer: $footer
		);

	}

	/**
	 * Le report de `$number` livraisons quand des clients en recevront plusieurs le jour où passe la leur,
	 * `$cDeliverySeveral` (`DeliveryLib::fillReceived()`) : combien, une phrase par nombre, et aucune date dite libre.
	 * Passées à des jours différents, `$targets`, les livraisons ont leur date dans l'inventaire seul.
	 */
	protected static function getCloseReceived(int $number, array $targets, \Collection $cDeliverySeveral, bool $late): string {

		if(count($targets) === 1) {

			$target = PassUi::getDate($targets[array_key_first($targets)]);

			$text = $late ?
				p("<b>{value} livraison</b> en retard est reportée au <b>{target}</b>.", "<b>{value} livraisons</b> en retard sont reportées au <b>{target}</b>.", $number, ['target' => $target]) :
				p("<b>{value} livraison</b> est reportée au <b>{target}</b>.", "<b>{value} livraisons</b> sont reportées au <b>{target}</b>.", $number, ['target' => $target]);

		} else {

			$text = $late ?
				p("<b>{value} livraison</b> en retard est reportée.", "<b>{value} livraisons</b> en retard sont reportées.", $number) :
				p("<b>{value} livraison</b> est reportée.", "<b>{value} livraisons</b> sont reportées.", $number);

		}

		$customers = [];

		foreach($cDeliverySeveral as $eDelivery) {
			$customers[$eDelivery['received']][$eDelivery['pass']['customer']['id']] = TRUE;
		}

		ksort($customers);

		$spell = new \NumberFormatter(\L::getLang(), \NumberFormatter::SPELLOUT);

		foreach($customers as $received => $customerIds) {

			$values = ['received' => $spell->format($received)];

			$text .= ' ';
			$text .= (count($targets) === 1) ?
				p("<b>{value} abonné</b> en recevra {received} ce jour-là.", "<b>{value} abonnés</b> en recevront {received} ce jour-là.", count($customerIds), $values) :
				p("<b>{value} abonné</b> en recevra {received} le même jour.", "<b>{value} abonnés</b> en recevront {received} le même jour.", count($customerIds), $values);

		}

		return $text;

	}

	// Une offre du jour que « Fermer la date » laisse livrer, avec sa raison (`closeRefused`, posée par la page)
	protected static function getRefusedOffer(Offer $eOffer, string $date): string {

		$h = '<div class="util-table-title">'.encode($eOffer['name']).'</div>';
		$h .= '<div class="util-table-row">';
			$h .= '<div class="util-table-full color-muted">';
				$h .= match($eOffer['closeRefused']) {
					'archived' => s("Cette offre est archivée, ses livraisons ne sont pas reportées."),
					'nothing' => AlertUi::getError('Offer::closedDates.nothing', ['date' => $date]),
					'next' => AlertUi::getError('Offer::closedDates.next', ['date' => $date])
				};
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * L'adresse que lit Puppeteer pour la feuille de distribution. La signature couvre `phone`, lu ici sur le droit de
	 * qui demande la feuille : la route distante, sans personne de connecté, n'a que lui pour savoir si le téléphone
	 * des clients s'imprime. Elle couvre aussi `ids`, les livraisons cochées, toute la date sans elles.
	 */
	public static function getPdfUrl(\structure\Structure $eStructure, string $date, array $ids = []): string {
		return '/pass/delivery:getPdf?'.http_build_query(['structure' => $eStructure['id'], 'date' => $date, 'ids' => $ids, 'phone' => ($eStructure->canPersonalData() ? 1 : 0)]);
	}

	/** La même adresse pour plusieurs dates, sans livraison citée : la route distante relit chacune. */
	public static function getPdfDatesUrl(\structure\Structure $eStructure, array $dates): string {
		return '/pass/delivery:getPdfDates?'.http_build_query(['structure' => $eStructure['id'], 'dates' => implode(',', $dates), 'phone' => ($eStructure->canPersonalData() ? 1 : 0)]);
	}

	public static function getPdfDatesFilename(array $dates): string {

		return (count($dates) === 1) ?
			self::getPdfFilename($dates[0]) :
			s("feuille-distribution-{from}-{to}", ['from' => $dates[0], 'to' => array_last($dates)]).'.pdf';

	}

	public static function getPdfFilename(string $date): string {
		return s("feuille-distribution-{value}", $date).'.pdf';
	}

	/**
	 * La feuille de distribution d'une date, à la charte des documents (`\main\PdfUi`) comme celle d'une AMAP : ce
	 * qu'il faut préparer, puis une ligne par client, rangés par nom, avec ce qu'il emporte, où il en est de ses
	 * livraisons, ce qu'il doit encore et une case à cocher quand il est passé. Le pied se répète sur chaque page,
	 * la feuille se tenant à la main pendant la distribution.
	 *
	 * @param \Collection $ccDelivery Les livraisons par client, de `DeliveryLib::groupByCustomer()`
	 */
	public function getPdf(\structure\Structure $eStructure, string $date, \Collection $ccDelivery, int $deliveries, int $unpaid, array $products, \Collection $cOfferClosed, bool $phone): string {

		$h = self::getSheet($eStructure, $date, $ccDelivery, $deliveries, $unpaid, $products, $cOfferClosed, $phone);

		return \main\PdfUi::getPage().\main\PdfUi::getPinned($h, \main\PdfUi::getFooter($eStructure, s("Feuille de distribution · {value}", self::getSheetDay($date))));

	}

	/**
	 * Les feuilles de plusieurs dates, chacune sur ses pages. Le pied, commun à tout le document, ne porte aucune date : elle se
	 * répète en tête du tableau de chaque page. Une seule date sort comme `getPdf()`.
	 *
	 * @param array<string, array{ccDelivery: \Collection, deliveries: int, unpaid: int, products: array, cOfferClosed: \Collection}> $sheets
	 */
	public function getPdfDates(\structure\Structure $eStructure, array $sheets, bool $phone): string {

		if(count($sheets) === 1) {
			return $this->getPdf($eStructure, array_key_first($sheets), ...$sheets[array_key_first($sheets)], phone: $phone);
		}

		$h = '';

		foreach($sheets as $date => $sheet) {
			$h .= '<div class="pass-sheet-pdf">'.self::getSheet($eStructure, $date, ...$sheet, phone: $phone, isRepeated: TRUE).'</div>';
		}

		return \main\PdfUi::getPage().\main\PdfUi::getPinned($h, \main\PdfUi::getFooter($eStructure, s("Feuille de distribution")));

	}

	private static function getSheetDay(string $date): string {
		return \util\DateUi::getDayName((int)date('N', strtotime($date))).' '.\util\DateUi::textual($date, \util\DateUi::DATE);
	}

	// `$isRepeated` : la date se lit aussi en tête du tableau, que Chrome répète à chaque page
	private static function getSheet(\structure\Structure $eStructure, string $date, \Collection $ccDelivery, int $deliveries, int $unpaid, array $products, \Collection $cOfferClosed, bool $phone, bool $isRepeated = FALSE): string {

		\Asset::css('pass', 'pdf.css');

		$day = self::getSheetDay($date);

		$figures = [
			[$ccDelivery->count(), p("client", "clients", $ccDelivery->count())],
			[$deliveries, p("livraison", "livraisons", $deliveries)],
		];

		if($unpaid > 0) {
			$figures[] = [$unpaid, p("abonnement à régler", "abonnements à régler", $unpaid)];
		}

		$h = \main\PdfUi::getHeader();
		$h .= \main\PdfUi::getStructure($eStructure, s("Feuille de distribution"), $day);
		$h .= \main\PdfUi::getFigures($figures);

		if($products !== []) {

			$totals = [];

			foreach($products as ['ePassProduct' => $ePassProduct, 'total' => $total]) {
				$totals[] = encode($ePassProduct['name']).' '.\product\UnitUi::getValue($total, $ePassProduct['product']['unit'], TRUE);
			}

			$h .= '<h3>'.s("À préparer").'</h3>';
			$h .= '<p>'.implode(' · ', $totals).'</p>';

		}

		// Sous ce qu'il faut préparer, que l'offre fermée ne compte pas
		foreach($cOfferClosed as $eOffer) {
			$h .= '<p class="util-annotation">'.s("Pas de livraison {offer} ce jour-là.", ['offer' => \entry\IntentionUi::of(encode($eOffer['name']), lower: FALSE)]).'</p>';
		}

		if($ccDelivery->notEmpty()) {

			$h .= '<h3>'.s("Abonnés").'</h3>';

			$h .= '<table class="tbody-even td-vertical-align-top">';
				$h .= '<thead>';
					if($isRepeated) {
						$h .= '<tr><th colspan="5">'.$day.'</th></tr>';
					}
					$h .= '<tr>';
						$h .= '<th>'.s("Client").'</th>';
						$h .= '<th>'.s("Contenu").'</th>';
						$h .= '<th>'.s("Livraison").'</th>';
						$h .= '<th>'.s("Règlement").'</th>';
						$h .= '<th class="pass-sheet-pdf-check">'.s("Livré").'</th>';
					$h .= '</tr>';
				$h .= '</thead>';

				foreach($ccDelivery as $cDelivery) {

					// Le nom et la case une fois par client, sur la ligne de son premier abonnement du jour
					$first = TRUE;

					$h .= '<tbody class="pass-sheet-pdf-client">';

						foreach($cDelivery as $eDelivery) {

							$ePass = $eDelivery['pass'];

							$h .= '<tr>';
								$h .= '<td>';
									if($first) {
										$h .= '<b>'.encode($ePass['customer']->getName()).'</b>';
										if($phone and $ePass['customer']['phone'] !== NULL) {
											$h .= '<div class="util-annotation">'.encode($ePass['customer']['phone']).'</div>';
										}
									}
								$h .= '</td>';
								$h .= '<td>';
									$h .= '<div class="util-annotation">'.encode($ePass['offer']['name']).'</div>';
									$h .= self::getContent($ePass['cPassProduct']);
								$h .= '</td>';
								$h .= '<td>'.self::getRankShort($eDelivery).'</td>';
								$h .= '<td>'.self::getSheetPayment($ePass, $date).'</td>';
								$h .= '<td class="pass-sheet-pdf-check">'.($first ? '<span class="pass-sheet-pdf-box"></span>' : '').'</td>';
							$h .= '</tr>';

							$first = FALSE;

						}

					$h .= '</tbody>';

				}

			$h .= '</table>';

		}

		return $h;

	}

	// Le règlement d'un abonnement sur la feuille : ce qu'il devra le jour de la date (`Pass::getOwedOn()`), la feuille se
	// sortant la veille pour des clients qui règlent en prenant leur panier
	protected static function getSheetPayment(Pass $ePass, string $date): string {

		$owed = $ePass->getOwedOn($date);

		return ($owed > 0.0) ? s("À régler {value}", \util\TextUi::money($owed)) : self::getSheetUpToDate($ePass);

	}

	// Rien à régler ce jour : l'état de la page de la date (`Pass::getPaymentStatus()`). Le jour de la livraison, un débit
	// à venir ou à confirmer ne demande rien au client, qui est à jour ; soldé, il a payé, et une cagnotte débitée à
	// chaque livraison n'est qu'à jour
	protected static function getSheetUpToDate(Pass $ePass): string {

		return match($ePass->getPaymentStatus()) {
			Pass::PAYMENT_NEVER_PAID => \payment\PaymentTransactionUi::getPaymentStatusLabel(\selling\Sale::NEVER_PAID, isRefund: FALSE),
			Pass::PAYMENT_OVERPAID => s("À rembourser"),
			Pass::PAYMENT_WALLET => $ePass['customer']->acceptWallet() ? s("Cagnotte à créditer") : s("Cagnotte désactivée"),
			Pass::PAYMENT_UNCONFIRMED, Pass::PAYMENT_DEBIT, Pass::PAYMENT_PAID, Pass::PAYMENT_UP_TO_DATE => ($ePass['offer']->isWallet() or $ePass['isSettled'] === FALSE) ? s("À jour") : s("Payé"),
		};

	}

	// Le rang d'une livraison sous l'intitulé Livraison de la feuille et de l'export, plus court que `PassUi::getRank()` :
	// « 5e sur 6 », ou « Dernière livraison » quand aucune livraison non annulée ne la suit (`DeliveryLib::fillRanks()`)
	protected static function getRankShort(Delivery $eDelivery): string {

		if($eDelivery['isLast']) {
			return s("Dernière livraison");
		}

		$total = $eDelivery['ranksTotal'];

		return ($eDelivery['rank'] === 1) ?
			s("1re sur {total}", ['total' => $total]) :
			s("{value}e sur {total}", ['value' => $eDelivery['rank'], 'total' => $total]);

	}

	/**
	 * La liste des livraisons d'une date, intitulés compris, comme les exports d'AMAP (`\amap\CsvUi`) : une ligne par
	 * client, abonnement et produit, les clients rangés comme sur la feuille. Le reste à régler d'un abonnement, celui de la
	 * date comme sur la feuille (`getSheetPayment()`), ne s'écrit que sur la première ligne d'une seule de ses livraisons du
	 * jour (`paymentShown`), pour qu'une somme de la colonne compte chaque abonnement une fois.
	 *
	 * @param \Collection $ccDelivery Les livraisons par client, de `DeliveryLib::groupByCustomer()`
	 */
	public function getExport(\Collection $ccDelivery, string $date): array {

		$export = [[s("Date"), s("Nom"), s("Prénom"), s("Téléphone"), s("E-mail"), s("Offre"), s("Produit"), s("Quantité"), s("Unité"), s("N° de livraison"), s("Règlement"), s("Reste à régler"), s("N° de vente")]];

		foreach($ccDelivery as $cDelivery) {

			foreach($cDelivery as $eDelivery) {

				$ePass = $eDelivery['pass'];
				$eCustomer = $ePass['customer'];
				$owed = $ePass->getOwedOn($date);
				$first = TRUE;

				foreach($ePass['cPassProduct'] as $ePassProduct) {

					$export[] = [
						$date,
						// Un particulier peut n'avoir qu'un nom, sans nom de famille ni prénom
						$eCustomer['lastName'] ?? $eCustomer['name'],
						$eCustomer['firstName'],
						$eCustomer['phone'],
						$eCustomer['email'],
						$ePass['offer']['name'],
						$ePassProduct['name'],
						\util\TextUi::csvNumber($ePassProduct['number']),
						\product\UnitUi::getSingular($ePassProduct['product']['unit'], TRUE, FALSE),
						self::getRankShort($eDelivery),
						($owed > 0.0) ? s("À régler") : self::getSheetUpToDate($ePass),
						($owed > 0.0 and $first and $eDelivery['paymentShown']) ? \util\TextUi::csvNumber($owed) : NULL,
						$eDelivery['sale']->empty() ? NULL : $eDelivery['sale']['document']
					];

					$first = FALSE;

				}

			}

		}

		return $export;

	}

	/**
	 * Le contenu d'une livraison avec ses quantités, à l'unité du produit comme ce qu'il faut préparer : « Poireau 1 kg,
	 * Ail frais 1 p. », sur la liste de préparation, la feuille de distribution et la fiche de l'abonnement.
	 */
	public static function getContent(\Collection $cPassProduct): string {

		$names = [];

		foreach($cPassProduct as $ePassProduct) {
			$names[] = encode($ePassProduct['name']).' '.self::getQuantity($ePassProduct);
		}

		return implode(', ', $names);

	}

	public static function getQuantity(PassProduct $ePassProduct): string {
		return \product\UnitUi::getValue($ePassProduct['number'], $ePassProduct['product']['unit'], TRUE);
	}

	/**
	 * La synthèse des dates cochées, dans la forme de celle des ventes (`\selling\ItemUi::getSummary()`) : ce qu'il faut préparer
	 * en tout, avec ce que chaque date livre, puis le détail par produit et par client.
	 *
	 * @param array<string, array{open: int, done: int}> $dates
	 * @param array<string, float> $turnovers
	 */
	public function getSummary(array $dates, array $turnovers, \Collection $ccItemProduct, \Collection $ccItemCustomer): \Panel {

		$ui = new \selling\ItemUi();

		if($dates === []) {
			$h = \main\DesignUi::getEmpty([s("Aucune livraison à ces dates.")]);
		} else {

			$h = '<div class="tabs tabs-h">';

				$h .= '<div class="tabs-item">';
					$h .= \main\DesignUi::getTabItem('summary', s("Synthèse"), TRUE);
					$h .= \main\DesignUi::getTabItem('product', s("Par produit"));
					$h .= \main\DesignUi::getTabItem('customer', s("Par client"));
				$h .= '</div>';

				$h .= '<div>';
					$h .= '<div data-tab="summary" class="tab-panel selected">';
						$h .= $ui->getItemsBySummary(new \Collection(), $ccItemProduct);
						$h .= \main\DesignUi::getTitle('h3', s("État des livraisons"));
						$h .= self::getSummaryDates($dates, $turnovers);
					$h .= '</div>';
					$h .= '<div data-tab="product" class="tab-panel">'.self::getSummaryProducts($ccItemProduct).'</div>';
					$h .= '<div data-tab="customer" class="tab-panel">'.self::getSummaryCustomers($ccItemCustomer).'</div>';
				$h .= '</div>';

			$h .= '</div>';

		}

		return new \Panel(
			id: 'panel-pass-summary',
			title: (count($dates) === 1) ? s("Livraisons du {value}", PassUi::getDate(array_key_first($dates))) : s("Livraisons sélectionnées"),
			body: $h
		);

	}

	protected static function getSummaryDates(array $dates, array $turnovers): string {

		$getRow = function(string $name, int $open, int $done, float $turnover): string {

			$h = '<tr>';
				$h .= '<td><b>'.$name.'</b></td>';
				$h .= '<td class="text-end">'.(($open === 0) ? '' : '<b>'.\util\TextUi::number($open).'</b>').'</td>';
				$h .= '<td class="text-end">'.(($done === 0) ? '' : \util\TextUi::number($done)).'</td>';
				$h .= '<td class="text-end"><b>'.\util\TextUi::money($turnover).'</b> <span class="util-annotation">'.\selling\SaleUi::getTaxes(\selling\Sale::INCLUDING).'</span></td>';
			$h .= '</tr>';

			return $h;

		};

		$h = '<table class="tr-even">';
			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Date").'</th>';
					$h .= '<th class="text-end">'.s("À livrer").'</th>';
					$h .= '<th class="text-end">'.s("Livrées").'</th>';
					$h .= '<th class="text-end">'.s("Montant").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';
			$h .= '<tbody>';

				foreach($dates as $date => ['open' => $open, 'done' => $done]) {
					$h .= $getRow(PassUi::getShortDate($date), $open, $done, $turnovers[$date] ?? 0.0);
				}

				if(count($dates) > 1) {
					$h .= $getRow(s("Total"), array_sum(array_column($dates, 'open')), array_sum(array_column($dates, 'done')), round(array_sum($turnovers), 2));
				}

			$h .= '</tbody>';
		$h .= '</table>';

		return $h;

	}

	protected static function getSummaryProducts(\Collection $ccItem): string {

		$h = '<div class="item-day-wrapper">';

		foreach($ccItem as $cItem) {

			$eProduct = $cItem->first()['product'];

			$product = \product\ProductUi::getVignette($eProduct, '3rem');
			$product .= '<div class="item-day-product-name">';
				$product .= encode($eProduct->getName(withPrincipal: TRUE)).'&nbsp;<span class="annotation color-order">'.\product\UnitUi::getValue($cItem->sum('number'), $eProduct['unit'], TRUE).'</span>';
			$product .= '</div>';

			$h .= self::getSummaryBlock($product, $cItem, fn(\selling\Item $e) => \selling\CustomerUi::link($e['customer']));

		}

		$h .= '</div>';

		return $h;

	}

	protected static function getSummaryCustomers(\Collection $ccItem): string {

		$h = '<div class="item-day-wrapper">';

		foreach($ccItem as $cItem) {
			$h .= self::getSummaryBlock('<b>'.\selling\CustomerUi::link($cItem->first()['customer']).'</b>', $cItem, fn(\selling\Item $e) => encode($e['product']->getName(withPrincipal: TRUE)));
		}

		$h .= '</div>';

		return $h;

	}

	// Un produit et ses clients, ou un client et ses produits, chaque ligne avec sa quantité
	private static function getSummaryBlock(string $title, \Collection $cItem, \Closure $getName): string {

		$h = '<div class="item-day-one">';
			$h .= '<div class="item-day-product">'.$title.'</div>';
			$h .= '<ul class="item-day-sales">';
				foreach($cItem as $eItem) {
					$h .= '<li><b>'.\product\UnitUi::getValue($eItem['number'], $eItem['unit'], TRUE).'</b> '.\Asset::icon('arrow-right').' '.$getName($eItem).'</li>';
				}
			$h .= '</ul>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * « Créer les ventes du <date> », pesé avant le geste comme celui d'une distribution d'AMAP
	 * (`\amap\DistributionUi::createSales()`) : une vente confirmée par livraison qui n'en a pas, sans e-mail ni
	 * facture, le prix venant de la souscription, puis l'inventaire par offre, fermé par son total. Les autres livraisons
	 * de la date, `$cDeliveryOther`, se replient sous le motif qui les laisse sans vente à créer. Le bouton va au pied du
	 * panneau, que l'inventaire fait défiler.
	 */
	public function createSales(\structure\Structure $eStructure, string $date, \Collection $cDelivery, \Collection $cDeliveryOther): \Panel {

		$day = PassUi::getDate($date);
		$title = p("Créer la vente du {value}", "Créer les ventes du {value}", max(1, $cDelivery->count()), ['value' => $day]);

		if($cDelivery->empty()) {

			return new \Panel(
				id: 'panel-pass-sales',
				title: $title,
				body: '<div class="util-block-info"><p>'.s("Aucune vente n'est à créer sur cette date.").'</p></div>'
			);

		}

		$amount = round($cDelivery->sum('amount'), 2);

		$consequences = [
			[
				'icon' => 'cart3',
				'text' => p("<b>{value} vente</b> sera créée, pour <b>{amount}</b>.", "<b>{value} ventes</b> seront créées, une par livraison, pour <b>{amount}</b>.", $cDelivery->count(), ['amount' => \util\TextUi::money($amount)]),
			],
			// La vente créée se prépare comme une commande (`\selling\Sale::acceptStatusPrepared()`), et `DeliveryLib::done()` crée
			// celle qui manque
			[
				'icon' => 'basket3',
				'text' => p("Vous préparez cette vente avec vos autres commandes. Si vous ne la créez pas ici, elle est créée quand vous marquez la livraison livrée.", "Vous préparez ces ventes avec vos autres commandes. Si vous ne les créez pas ici, chaque vente est créée quand vous marquez sa livraison livrée.", $cDelivery->count()),
			],
		];

		$rest = [
			s("Les abonnés ne sont pas prévenus, aucun e-mail ne part."),
			s("Aucune facture n'est créée, et ces ventes restent hors de la comptabilité."),
		];

		// Une vente qui naît prend un numéro de document que rien ne rend
		$h = \main\DesignUi::getWeigh('info', 'cart3', NULL, NULL, $consequences, $rest, FALSE);

		$h .= '<div class="util-table util-table-even pass-sales mt-2">';

			$h .= '<div class="util-table-head">';
				$h .= '<div>'.s("Abonné").'</div>';
				$h .= '<div>'.s("Livraison").'</div>';
				$h .= '<div class="text-end">'.s("Montant").'</div>';
			$h .= '</div>';

			$eOfferCurrent = new Offer();

			foreach($cDelivery as $eDelivery) {

				$ePass = $eDelivery['pass'];

				if($ePass['offer']->is($eOfferCurrent) === FALSE) {
					$eOfferCurrent = $ePass['offer'];
					$h .= '<div class="util-table-title">'.encode($ePass['offer']['name']).'</div>';
				}

				$h .= '<div class="util-table-row">';
					$h .= '<div>'.encode($ePass['customer']->getName()).'</div>';
					$h .= '<div data-label="'.s("Livraison").'">'.s("{rank} sur {total}", ['rank' => PassUi::getRank($eDelivery['rank']), 'total' => $eDelivery['ranksTotal']]).'</div>';
					$h .= '<div class="text-end">'.\util\TextUi::money($eDelivery['amount']).'</div>';
				$h .= '</div>';

			}

			$h .= '<div class="util-table-row">';
				$h .= '<div><b>'.s("Total").'</b></div>';
				$h .= '<div></div>';
				$h .= '<div class="text-end"><b>'.\util\TextUi::money($amount).'</b></div>';
			$h .= '</div>';

		$h .= '</div>';

		$h .= self::getSalesFold(s("Déjà livrées, avec leur vente"), $cDeliveryOther->find(fn(Delivery $e) => $e['status'] === Delivery::DONE));
		$h .= self::getSalesFold(s("Ventes déjà créées"), $cDeliveryOther->find(fn(Delivery $e) => $e['status'] === Delivery::PLANNED and $e['sale']->notEmpty() and $e->isOnClosedDate() === FALSE));
		$h .= self::getSalesFold(s("Client désactivé"), $cDeliveryOther->find(fn(Delivery $e) => ($e->acceptCreateSale() and $e->isCustomerInactive())));
		$h .= self::getSalesFold(s("Date fermée"), $cDeliveryOther->find(fn(Delivery $e) => $e->isOnClosedDate()));

		$footer = '<div class="flex-buttons">';
			$footer .= '<a data-ajax="/pass/delivery:doCreateSales" post-structure="'.$eStructure['id'].'" post-date="'.$date.'" class="btn btn-primary">'.\Asset::icon('cart3').' '.p("Créer la vente", "Créer les {value} ventes", $cDelivery->count()).'</a>';
		$footer .= '</div>';

		return new \Panel(
			id: 'panel-pass-sales',
			title: $title,
			body: $h,
			footer: $footer
		);

	}

	// Un motif des livraisons que « Créer les ventes » laisse, replié sous l'inventaire, avec la vente de chacune, et ce
	// qu'attend celle restée sur une date fermée (`Delivery::isToMove()`)
	protected static function getSalesFold(string $title, \Collection $cDelivery): string {

		if($cDelivery->empty()) {
			return '';
		}

		$h = '<div class="util-table util-table-even pass-sales mt-2">';

			$h .= \main\DesignUi::getStackGroup($title, $cDelivery->count(), open: FALSE, layout: 'title');

			foreach($cDelivery as $eDelivery) {

				if($eDelivery->isOnClosedDate()) {
					$answer = $eDelivery->isToMove() ? s("À décaler") : s("À annuler");
				} else {
					$answer = '';
				}

				$h .= '<div class="util-table-row util-table-group-sub hide">';
					$h .= '<div>'.encode($eDelivery['pass']['customer']->getName()).'</div>';
					$h .= '<div>'.$answer.'</div>';
					$h .= '<div class="text-end">'.($eDelivery['sale']->empty() ? '' : \selling\SaleUi::link($eDelivery['sale'])).'</div>';
				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * « Remettre à livrer » une livraison faite : ce que le geste change à sa date, à son abonnement, à sa vente et à la
	 * cagnotte. `$eDeliveryUndone` est la livraison après le geste (`DeliveryLib::getUndone()`).
	 */
	public function undo(Delivery $eDelivery, Delivery $eDeliveryUndone): \Panel {

		$form = new \util\FormUi();

		$replaced = ($eDelivery['dateInitial'] !== NULL and $eDelivery['dateInitial'] !== $eDelivery['date']) ? '<div class="form-info">'.s("à la place du {value}", PassUi::getDate($eDelivery['dateInitial'])).'</div>' : '';

		$h = $form->openAjax('/pass/delivery:doUndo');

			$h .= $form->hidden('id', $eDelivery);

			$h .= $form->group(s("Livraison"), '<b>'.mb_ucfirst(PassUi::getDate($eDelivery['date'])).'</b>'.$replaced.self::getUndoneDate($eDeliveryUndone));
			$h .= self::getUndoEffects($form, $eDelivery, $eDelivery['pass']['offer']->isWallet() ? $eDelivery['pass']['walletRefunded'] : 0.0);

			$h .= $form->group(content: $form->submit(s("Remettre à livrer")));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-pass-undo',
			title: mb_ucfirst(PassUi::getDate($eDelivery['date'])),
			subTitle: s("{value}, livrée", encode($eDelivery['pass']['customer']->getName())),
			body: $h
		);

	}

	// Remise à livrer, celle d'un nombre de livraisons perd la date où elle a été faite (`DeliveryLib::undo()`), et celle dont
	// l'offre a fermé la date depuis attendra un autre geste
	protected static function getUndoneDate(Delivery $eDeliveryUndone): string {

		if($eDeliveryUndone['pass']['offer']->isCount()) {
			return '<div class="form-info">'.s("La livraison n'aura plus de date.").'</div>';
		}

		if($eDeliveryUndone->isOnClosedDate() === FALSE) {
			return '';
		}

		return '<div class="form-info">'.($eDeliveryUndone->isToMove() ? s("La livraison sera à décaler, sa date est fermée.") : s("La livraison sera à annuler, sa date est fermée.")).'</div>';

	}

	// Ce que « Remettre à livrer » change à l'abonnement résilié, à la vente et à la cagnotte
	protected static function getUndoEffects(\util\FormUi $form, Delivery $eDelivery, float $walletRefunded): string {

		$h = '';

		if($eDelivery['pass']['status'] === Pass::CANCELED) {
			$h .= $form->group(s("Abonnement"), s("L'abonnement reprend jusqu'à cette livraison."));
		}

		if($eDelivery['sale']->notEmpty()) {
			$h .= $form->group(s("Vente"), \selling\SaleUi::link($eDelivery['sale']).'<div class="form-info">'.s("La vente repasse à l'état Confirmé.").'</div>');
		}

		if($walletRefunded > 0.0) {
			$h .= $form->group(s("Cagnotte"), s("La cagnotte du client récupère <b>{value}</b>.", \util\TextUi::money($walletRefunded)));
		}

		return $h;

	}

	/**
	 * « Corriger une livraison » : la livraison se choisit parmi celles qui ont un geste ouvert (`Delivery::acceptCorrect()`),
	 * puis sa date se corrige ou la livraison se remet à livrer. Chaque livraison a son bloc, que `pass.js` montre quand
	 * elle est choisie, avec les gestes que son état ouvre et ce que « Remettre à livrer » change. Celle qui ne se remet pas à
	 * livrer garde le bouton, éteint, sous la raison du refus, comme sur la page de sa date (`getUndoRefusal()`).
	 *
	 * @param \Collection $cDeliveryUndone Les mêmes livraisons remises à livrer, de `DeliveryLib::getUndone()`
	 */
	public function correct(Delivery $eDelivery, \Collection $cDelivery, \Collection $cDeliveryUndone): \Panel {

		$form = new \util\FormUi();

		$min = $eDelivery['pass']['sale']['deliveredAt'];
		$values = [];
		$blocks = '';

		foreach($cDelivery as $eDeliveryCorrect) {

			$values[$eDeliveryCorrect['id']] = mb_ucfirst(PassUi::getDate($eDeliveryCorrect['date'])).', '.PassUi::getRank($eDeliveryCorrect['rank']);

			$selected = $eDeliveryCorrect->is($eDelivery);

			$blocks .= '<div data-delivery="'.$eDeliveryCorrect['id'].'"'.($selected ? '' : ' class="hide"').'>';

				if($eDeliveryCorrect->acceptUpdateDate()) {
					// `disabled` se pose ou s'omet : rendu à FALSE, l'attribut resterait vide et désactiverait le champ
					$blocks .= $form->group(
						s("Date"),
						$form->date('date', $eDeliveryCorrect['date'], ['max' => \Clock::date()] + ($min === NULL ? [] : ['min' => $min]) + ($selected ? [] : ['disabled' => TRUE])),
						['data-wrapper' => 'date']
					);
					$blocks .= $form->group(content: $form->submit(s("Corriger la date"), ['data-ajax-submit' => '/pass/delivery:doUpdateDate']));
				}

				if($eDeliveryCorrect->acceptUndo()) {
					$blocks .= self::getUndoEffects($form, $eDeliveryCorrect, $eDeliveryCorrect['walletRefunded']);
					$blocks .= $form->group(content: self::getUndoneDate($cDeliveryUndone[$eDeliveryCorrect['id']]).'<a data-ajax-submit="/pass/delivery:doUndo" post-origin="correct" class="btn btn-outline-primary">'.s("Remettre à livrer").'</a>');
				} else {
					$blocks .= $form->group(content: self::getGestureRefused(s("Remettre à livrer"), self::getUndoRefusal($eDeliveryCorrect)));
				}

			$blocks .= '</div>';

		}

		$h = $form->openAjax('/pass/delivery:doUpdateDate', ['class' => 'pass-move']);
			$h .= $form->group(s("Livraison"), $form->select('id', $values, $eDelivery['id'], ['required' => TRUE]));
			$h .= $blocks;
		$h .= $form->close();

		return new \Panel(
			id: 'panel-pass-correct',
			title: s("Corriger une livraison"),
			subTitle: encode($eDelivery['pass']['customer']->getName()),
			body: $h,
			width: \Panel::SHORT
		);

	}

	/**
	 * « Repasser à Confirmé », sur la page d'une date ou depuis la pastille « Livré » d'une date de l'onglet (`$origin`).
	 * `$ids` sont les livraisons qu'il envoie. `$cDelivery` sont les livrées que le geste reprend : comme pour « Remettre à livrer » une seule (`undo()`), il dit
	 * celles qui perdent leur date et celles dont la date est fermée (`$cDeliveryUndone`), les abonnements qui reprennent, les
	 * ventes, et ce que chaque cagnotte récupère, une fois par abonnement (`DeliveryLib::fillWalletRefundedByPasses()`). Les
	 * préparées, `$cDeliveryPrepared`, n'y changent que leur vente. `$cDeliveryLeft`, celles qui restent livrées, se disent avec
	 * leur raison. Le panneau garde l'identifiant de l'autre, que `doUpdateConfirmedCollection` ferme de même.
	 */
	public function undoCollection(\structure\Structure $eStructure, string $date, string $ids, string $idsPrepared, ?string $origin, \Collection $cDelivery, \Collection $cDeliveryUndone, \Collection $cDeliveryPrepared, \Collection $cDeliveryLeft): \Panel {

		$form = new \util\FormUi();

		$cDeliveryAll = new \Collection()
			->mergeCollection($cDelivery, reindex: FALSE)
			->mergeCollection($cDeliveryPrepared, reindex: FALSE);

		$deliveries = self::getUndoNames($cDeliveryAll);

		$undated = $cDeliveryUndone->find(fn(Delivery $e) => $e['pass']['offer']->isCount())->count();

		if($undated > 0) {
			$deliveries .= '<div class="form-info">'.(($origin === 'dates') ?
				p("{value} livraison n'aura plus de date.", "{value} livraisons n'auront plus de date.", $undated) :
				p("{value} livraison n'aura plus de date et quittera cette page.", "{value} livraisons n'auront plus de date et quitteront cette page.", $undated)
			).'</div>';
		}

		$cDeliveryClosed = $cDeliveryUndone->find(fn(Delivery $e) => $e->isOnClosedDate());
		$move = $cDeliveryClosed->find(fn(Delivery $e) => $e->isToMove())->count();
		$cancel = $cDeliveryClosed->count() - $move;

		if($move > 0) {
			$deliveries .= '<div class="form-info">'.p("{value} livraison sera à décaler, sa date est fermée.", "{value} livraisons seront à décaler, leur date est fermée.", $move).'</div>';
		}

		if($cancel > 0) {
			$deliveries .= '<div class="form-info">'.p("{value} livraison sera à annuler, sa date est fermée.", "{value} livraisons seront à annuler, leur date est fermée.", $cancel).'</div>';
		}

		$cPass = $cDelivery->getColumnCollection('pass', 'pass');
		$canceled = $cPass->find(fn(Pass $e) => $e['status'] === Pass::CANCELED)->count();
		$sales = $cDeliveryAll->find(fn(Delivery $e) => $e['sale']->notEmpty())->count();

		$cPassWallet = $cPass->find(fn(Pass $e) => ($e['offer']->isWallet() and $e['walletRefunded'] > 0.0));
		$wallets = '';

		if($cPassWallet->count() > PassSetting::UNDO_NAMED) {
			$wallets = s("Les cagnottes de {count} clients récupèrent <b>{amount}</b>.", ['count' => \util\TextUi::number($cPassWallet->getColumnCollection('customer', 'customer')->count()), 'amount' => \util\TextUi::money(round($cPassWallet->sum('walletRefunded'), 2))]);
		} else {
			foreach($cPassWallet as $ePass) {
				$wallets .= '<div>'.s("La cagnotte {customer} récupère <b>{amount}</b>.", ['customer' => \entry\IntentionUi::of(encode($ePass['customer']->getName()), lower: FALSE), 'amount' => \util\TextUi::money($ePass['walletRefunded'])]).'</div>';
			}
		}

		$h = $form->openAjax('/pass/delivery:doUpdateConfirmedCollection');

			$h .= $form->hidden('structure', $eStructure);
			$h .= $form->hidden('deliveries['.$date.']', $ids);

			if($idsPrepared !== '') {
				$h .= $form->hidden('prepared', $idsPrepared);
			}

			if($origin !== NULL) {
				$h .= $form->hidden('origin', $origin);
			}

			$h .= $form->group(p("Livraison", "Livraisons", $cDeliveryAll->count()), $deliveries);

			if($canceled > 0) {
				$h .= $form->group(p("Abonnement", "Abonnements", $canceled), p("L'abonnement résilié reprend jusqu'à sa livraison.", "Les {value} abonnements résiliés reprennent jusqu'à leur livraison.", $canceled));
			}

			if($sales > 0) {
				$h .= $form->group(p("Vente", "Ventes", $sales), p("La vente repasse à l'état Confirmé.", "Les {value} ventes repassent à l'état Confirmé.", $sales));
			}

			if($wallets !== '') {
				$h .= $form->group(s("Cagnotte"), $wallets);
			}

			if($cDeliveryLeft->notEmpty()) {
				$h .= $form->group(p("Reste livrée", "Restent livrées", $cDeliveryLeft->count()), self::getUndoNames($cDeliveryLeft, self::getUndoRefusal(...)));
			}

			$h .= $form->group(content: $form->submit(s("Repasser à Confirmé"), ['data-waiter' => s("Enregistrement en cours...")]));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-pass-undo',
			title: s("Repasser à Confirmé"),
			subTitle: mb_ucfirst(PassUi::getDate($date)),
			body: $h,
			width: \Panel::SHORT
		);

	}

	/**
	 * Les livraisons d'un panneau, chacune par son client et son offre, ou comptées par offre au-delà de
	 * `PassSetting::UNDO_NAMED`. `$getReason` rend ce qui se dit sous chacune, ou sous chaque offre et chaque raison.
	 */
	protected static function getUndoNames(\Collection $cDelivery, ?\Closure $getReason = NULL): string {

		$isNamed = ($cDelivery->count() <= PassSetting::UNDO_NAMED);

		$lines = [];
		$counts = [];

		foreach($cDelivery as $eDelivery) {

			$offer = encode($eDelivery['pass']['offer']['name']);
			$reason = ($getReason === NULL) ? '' : '<div class="form-info">'.$getReason($eDelivery).'</div>';

			if($isNamed) {
				$lines[] = '<div><b>'.encode($eDelivery['pass']['customer']->getName()).'</b>, '.$offer.$reason.'</div>';
			} else {
				$counts[$offer.$reason] = ($counts[$offer.$reason] ?? 0) + 1;
			}

		}

		foreach($counts as $text => $count) {
			$lines[] = '<div><b>'.\util\TextUi::number($count).'</b> '.$text.'</div>';
		}

		return implode('', $lines);

	}

	/**
	 * « Annuler une livraison » : la livraison choisie parmi celles à faire, comme « Décaler une livraison », puis ce
	 * que son annulation change, un bloc par livraison dont pass.js montre celui de la livraison choisie. L'avoir de sa
	 * part est émis du jour (`DeliveryLib::cancel()`). `$last`, l'abonnement n'a aucune autre livraison à faire ni faite.
	 */
	public function cancel(Delivery $eDelivery, \Collection $cDelivery, int $planned, int $done, bool $last, string $origin = ''): \Panel {

		$form = new \util\FormUi();

		$values = [];

		foreach($cDelivery as $eDeliveryCancel) {
			$values[$eDeliveryCancel['id']] = mb_ucfirst(PassUi::getDeliveryLabel($eDeliveryCancel));
		}

		$isWallet = $eDelivery['pass']['offer']->isWallet();
		$hasInvoice = $eDelivery['pass']['sale']['invoice']->notEmpty();

		// Résilié à une livraison à venir, l'abonnement l'est déjà quand elle s'annule (`DeliveryLib::cancel()`)
		$isCanceling = ($last and $eDelivery['pass']['canceledAt'] === NULL);
		$canceling = ['icon' => 'x-circle', 'text' => s("Cette annulation résilie l'abonnement.")];

		$h = $form->openAjax('/pass/delivery:doCancel', ['class' => 'pass-delivery-cancel']);

			if($origin !== '') {
				$h .= $form->hidden('origin', $origin);
			}

			$h .= $form->group(s("Livraison"), $form->select('id', $values, $eDelivery['id'], ['required' => TRUE]));

			foreach($cDelivery as $eDeliveryCancel) {

				$title = ($eDeliveryCancel['date'] === NULL) ?
					s("La {value} ne sera pas faite", PassUi::getRank($eDeliveryCancel['rank'])) :
					s("La livraison du {value} ne sera pas faite", PassUi::getDate($eDeliveryCancel['date']));

				// Réglée par la cagnotte, la livraison n'est débitée qu'une fois faite : son annulation ne rend que ce que la
				// cagnotte a réglé au-delà des livraisons faites (`PassLib::refundWallet()`)
				if($isWallet) {

					$consequences = [
						($eDelivery['pass']['walletRefunded'] > 0.0) ?
							['icon' => 'piggy-bank', 'text' => s("Le client récupère <b>{value}</b> sur sa cagnotte.", \util\TextUi::money($eDelivery['pass']['walletRefunded']))] :
							['icon' => 'piggy-bank', 'text' => s("Cette livraison ne sera pas débitée de la cagnotte du client.")],
					];

					if($isCanceling) {
						$consequences[] = $canceling;
					}

					if($last) {
						$consequences[] = ['icon' => 'x-circle', 'text' => PassUi::getCancelSale()];
					}

				} else {

					if($isCanceling) {
						$consequences = [$canceling];
					} else {
						$consequences = [
							['icon' => 'calendar-x', 'text' => s("Elle sort du décompte, <b>{value}</b> au lieu de {planned}.", ['value' => p("{value} livraison à livrer", "{value} livraisons à livrer", $planned - 1), 'planned' => $planned])],
						];
					}

					// Aucun avoir quand un avoir ancien a déjà rendu sa part (`PassLib::refund()`)
					if($eDeliveryCancel['amount'] > 0.0) {
						$consequences[] = ['icon' => 'dash-circle', 'text' => s("<b>Un avoir de {value}</b>, le prix de cette livraison, est créé.", \util\TextUi::money($eDeliveryCancel['amount']))];
					}

					if($eDeliveryCancel['overpaid'] > 0.0) {
						$consequences[] = ['icon' => 'cash-coin', 'text' => PassUi::getCancelOverpaid($eDeliveryCancel['overpaid'])];
					} else if(
						$eDeliveryCancel['remaining'] > 0.0 and
						$eDeliveryCancel['remaining'] < $eDeliveryCancel['remainingBefore'] and
						$eDelivery['pass']->isNeverPaid() === FALSE
					) {
						$consequences[] = ['icon' => 'cash-coin', 'text' => s("Le client doit <b>{value}</b> au lieu de {before}.", ['value' => \util\TextUi::money($eDeliveryCancel['remaining']), 'before' => \util\TextUi::money($eDeliveryCancel['remainingBefore'])])];
					}

				}

				if($eDeliveryCancel['sale']->notEmpty()) {
					$consequences[] = ['icon' => 'x-circle', 'text' => s("La vente {value}, déjà préparée pour cette livraison, est annulée.", \selling\SaleUi::link($eDeliveryCancel['sale']))];
				}

				if($isWallet) {
					$footer = [];
				} else if($hasInvoice) {
					$footer = [($done > 0) ? s("La facture de l'abonnement et les livraisons faites ne changent pas.") : s("La facture de l'abonnement ne change pas.")];
				} else {
					$footer = ($done > 0) ? [PassUi::getCancelDone($done)] : [];
				}

				$h .= '<div data-delivery="'.$eDeliveryCancel['id'].'"'.($eDeliveryCancel->is($eDelivery) ? '' : ' class="hide"').'>';
					$h .= \main\DesignUi::getWeigh('info', 'calendar-x', $title, NULL, $consequences, $footer, NULL);
				$h .= '</div>';

			}

			$h .= $form->group(content: $form->submit(s("Annuler la livraison")));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-pass-delivery-cancel',
			title: s("Annuler une livraison"),
			subTitle: encode($eDelivery['pass']['customer']->getName()),
			body: $h
		);

	}

	/**
	 * « Annulé » sur les livraisons Confirmé ou Préparé d'une date (`$from`), qu'il envoie par `$ids` : combien, ce qui est à rembourser, puis ce que le geste
	 * change (`$effects`, `DeliveryLib::getCancelEffects()`) et ce qu'il laisse, `$left` comptant les livraisons de l'autre
	 * pastille. `$cDeliveryRefused` ne s'annulent pas : le panneau les nomme, et n'a que leurs raisons quand il n'y a qu'elles.
	 */
	public function cancelCollection(\structure\Structure $eStructure, string $date, string $from, string $ids, \Collection $cDelivery, \Collection $cDeliveryRefused, array $effects, int $left): \Panel {

		return new \Panel(
			id: 'panel-pass-delivery-cancel',
			title: s("Annuler les livraisons"),
			subTitle: mb_ucfirst(PassUi::getDate($date)),
			body: $cDelivery->empty() ? self::getCancelRefused($cDeliveryRefused) : self::getCancelForm($eStructure, $date, $from, $ids, $cDelivery, $cDeliveryRefused, $effects, $left)
		);

	}

	protected static function getCancelForm(\structure\Structure $eStructure, string $date, string $from, string $ids, \Collection $cDelivery, \Collection $cDeliveryRefused, array $effects, int $left): string {

		$form = new \util\FormUi();

		$count = $cDelivery->count();
		$number = \util\TextUi::number($count);
		$isWallet = ($effects['wallet'] === $count);

		$figures = [\main\DesignUi::getFigure($number, s("À annuler"), labelTop: TRUE, annotation: p("livraison", "livraisons", $count))];

		// Réglées par la cagnotte, ces livraisons n'ont rien à rembourser
		if($isWallet === FALSE) {

			if($effects['overpaid'] > 0.0) {
				$annotation = p("à {value} client", "à {value} clients", $effects['customers']['overpaid'], ['value' => \util\TextUi::number($effects['customers']['overpaid'])]);
			} else {
				$annotation = ($effects['creditNotes'] > 0) ? '' : s("aucun avoir");
			}

			$figures[] = \main\DesignUi::getFigure(\util\TextUi::money($effects['overpaid']), s("À rembourser"), labelTop: TRUE, annotation: $annotation);

		}

		$h = $form->openAjax('/pass/delivery:doUpdateCanceledCollection');

			$h .= $form->hidden('structure', $eStructure);
			$h .= $form->hidden('deliveries['.$date.']', $ids);
			$h .= $form->hidden('from', $from);

			$h .= \main\DesignUi::getFigures($figures);
			$h .= \main\DesignUi::getWeigh('warning', 'calendar-x', s("Une livraison annulée ne peut plus être remise à livrer"), NULL, self::getCancelConsequences($effects, $isWallet, $count), self::getCancelLeft($from, $left), NULL);

			if($cDeliveryRefused->notEmpty()) {

				$rows = '';

				foreach($cDeliveryRefused as $eDelivery) {
					$rows .= \main\DesignUi::getStackRow(encode($eDelivery['pass']['customer']->getName()), self::getCancelRefusal($eDelivery));
				}

				$h .= $form->group(s("Impossibles à annuler"), \main\DesignUi::getStack($rows));

			}

			$h .= $form->group(content: $form->submit(p("Annuler la livraison", "Annuler les {value} livraisons", $count, ['value' => $number]), ['data-waiter' => s("Annulation en cours...")]));

		$h .= $form->close();

		return $h;

	}

	/** @return list<array{icon: string, text: string}> */
	protected static function getCancelConsequences(array $effects, bool $isWallet, int $count): array {

		$consequences = [];
		$customers = $effects['customers'];

		if($effects['creditNotes'] > 0) {
			$consequences[] = ['icon' => 'dash-circle', 'text' => p("<b>Un avoir de {amount}</b> est créé.", "<b>{value} avoirs, {amount} en tout</b>, sont créés.", $effects['creditNotes'], ['value' => \util\TextUi::number($effects['creditNotes']), 'amount' => \util\TextUi::money($effects['amount'])])];
		}

		if($effects['less'] > 0.0) {
			$consequences[] = ['icon' => 'cash-coin', 'text' => p("Le client doit <b>{amount}</b> de moins.", "Les clients doivent <b>{amount}</b> de moins.", $customers['less'], ['amount' => \util\TextUi::money($effects['less'])])];
		}

		if($isWallet) {

			if($effects['walletPaid'] === FALSE) {
				$consequences[] = ['icon' => 'piggy-bank', 'text' => ($customers['wallet'] === 1) ?
					p("Le client n'a encore rien payé pour cette livraison, et sa cagnotte ne sera pas débitée.", "Le client n'a encore rien payé pour ces livraisons, et sa cagnotte ne sera pas débitée.", $effects['wallet']) :
					s("Les clients n'ont encore rien payé pour ces livraisons, et leur cagnotte ne sera pas débitée.")];
			}

		} else if($effects['wallet'] > 0) {

			$values = ['value' => \util\TextUi::number($effects['wallet'])];

			$consequences[] = ['icon' => 'piggy-bank', 'text' => ($customers['wallet'] === 1) ?
				p("<b>Une livraison</b> ne sera pas débitée de la cagnotte du client.", "<b>{value} livraisons</b> ne seront pas débitées de la cagnotte du client.", $effects['wallet'], $values) :
				s("<b>{value} livraisons</b> ne seront pas débitées de la cagnotte des clients.", $values)];

		}

		if($effects['canceled'] > 0) {
			$consequences[] = ['icon' => 'x-circle', 'text' => p("<b>Un abonnement</b> est résilié, c'était sa dernière livraison.", "<b>{value} abonnements</b> sont résiliés, c'était leur dernière livraison.", $effects['canceled'], ['value' => \util\TextUi::number($effects['canceled'])])];
		}

		// En cagnotte, la vente de l'abonnement s'annule avec sa dernière livraison ; sinon elle reste, corrigée par l'avoir
		if($effects['walletSales'] > 0) {
			$consequences[] = ['icon' => 'x-circle', 'text' => p("La vente d'un abonnement est annulée.", "Les ventes de {value} abonnements sont annulées.", $effects['walletSales'], ['value' => \util\TextUi::number($effects['walletSales'])])];
		}

		if($effects['sales'] > 0) {
			$consequences[] = ['icon' => 'x-circle', 'text' => ($count === 1) ?
				s("La vente déjà créée pour cette livraison est annulée.") :
				p("<b>Une vente</b>, déjà créée pour une de ces livraisons, est annulée.", "<b>{value} ventes</b>, déjà créées pour ces livraisons, sont annulées.", $effects['sales'], ['value' => \util\TextUi::number($effects['sales'])])];
		}

		$email = p("Aucun e-mail ne part au client maintenant.", "Aucun e-mail ne part aux clients maintenant.", $customers['all']);

		if($effects['invoices'] > 0) {
			$email .= ' '.p("Envoyez ensuite la facture d'avoir.", "Envoyez ensuite les factures d'avoir.", $effects['invoices']);
		}

		$consequences[] = ['icon' => 'envelope-slash', 'text' => $email];

		if($effects['postponed'] > 0) {

			$text = p("L'échéance d'<b>un abonnement</b> passe à sa livraison suivante.", "L'échéance de <b>{value} abonnements</b> passe à leur livraison suivante.", $effects['postponed'], ['value' => \util\TextUi::number($effects['postponed'])]);
			$text .= ' '.p("Le client en recevra l'e-mail à cette date, même s'il a déjà reçu le premier.", "Les clients en recevront l'e-mail à cette date, même s'ils ont déjà reçu le premier.", $customers['postponed']);

			$consequences[] = ['icon' => 'calendar-event', 'text' => $text];

		}

		return $consequences;

	}

	// Les livraisons de l'autre pastille que `$from`, que le geste laisse
	protected static function getCancelLeft(string $from, int $left): array {

		if($left === 0) {
			return [];
		}

		$values = ['value' => \util\TextUi::number($left)];

		return [($from === \selling\Sale::CONFIRMED) ?
			p("La livraison préparée ne change pas.", "Les {value} livraisons préparées ne changent pas.", $left, $values) :
			p("La livraison confirmée ne change pas.", "Les {value} livraisons confirmées ne changent pas.", $left, $values)];

	}

	protected static function getCancelRefusal(Delivery $eDelivery): string {

		return match($eDelivery['cancelRefusal']) {
			'deposit' => s("Acompte facturé"),
			'terminal' => s("Paiement en cours sur le TPE"),
		};

	}

	// Aucune ne s'annule : chacune dit sa raison, et le geste qui l'ouvrirait quand il est ouvert (`DeliveryLib::fillInvoiceable()`)
	protected static function getCancelRefused(\Collection $cDeliveryRefused): string {

		$count = $cDeliveryRefused->count();
		$consequences = [];

		foreach($cDeliveryRefused as $eDelivery) {

			$reason = self::getCancelRefusal($eDelivery);

			if($eDelivery['cancelRefusal'] === 'terminal') {
				$reason .= '. '.s("Attendez qu'il aboutisse ou annulez l'envoi.");
			} else if($eDelivery['pass']->assertInvoice()) {
				$reason .= '. '.s("Utilisez d'abord « Facturer » sur son abonnement.");
			}

			$consequences[] = [
				'icon' => ($eDelivery['cancelRefusal'] === 'terminal') ? 'credit-card' : 'receipt',
				'text' => '<b>'.encode($eDelivery['pass']['customer']->getName()).'</b><div class="form-info">'.$reason.'</div>',
			];

		}

		$title = p("Cette livraison ne peut pas être annulée", "Aucune de ces {value} livraisons ne peut être annulée", $count, ['value' => \util\TextUi::number($count)]);

		return \main\DesignUi::getWeigh('warning', 'calendar-x', $title, NULL, $consequences, [], NULL);

	}

	/**
	 * « Décaler une livraison » : la livraison choisie est celle qui part, et seule la liste de ses dates est
	 * active (le délégué de `form.pass-move`, `pass.js`).
	 */
	public function move(Delivery $eDelivery, \Collection $cDelivery, array $takenDates): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/pass/delivery:doMove', ['class' => 'pass-move']);

			$values = [];

			foreach($cDelivery as $eDeliveryMove) {
				$replaced = ($eDeliveryMove['dateInitial'] !== $eDeliveryMove['date']) ? ', '.s("à la place du {value}", PassUi::getDate($eDeliveryMove['dateInitial'])) : '';
				$values[$eDeliveryMove['id']] = mb_ucfirst(PassUi::getDate($eDeliveryMove['date'])).$replaced;
			}

			$h .= $form->group(s("Livraison"), $form->select('id', $values, $eDelivery['id'], ['required' => TRUE]));

			$dates = '';

			foreach($cDelivery as $eDeliveryMove) {

				$options = [];

				foreach($eDeliveryMove['moveDates'] as $date) {
					$options[$date] = mb_ucfirst(PassUi::getDate($date)).(in_array($date, $takenDates, TRUE) ? ', '.s("déjà une livraison") : '');
				}

				$selected = $eDeliveryMove->is($eDelivery);

				$dates .= '<div data-delivery="'.$eDeliveryMove['id'].'"'.($selected ? '' : ' class="hide"').'>';
					// `disabled` se pose ou s'omet : rendu à FALSE, l'attribut resterait vide et désactiverait la liste
					$dates .= $form->select('date', $options, NULL, $selected ? ['required' => TRUE] : ['required' => TRUE, 'disabled' => TRUE]);
					if($eDeliveryMove['sale']->notEmpty()) {
						$dates .= '<div class="form-info">'.s("La vente n°{value} passe à cette date.", $eDeliveryMove['sale']['document']).'</div>';
					}
				$dates .= '</div>';

			}

			$h .= $form->group(s("Nouvelle date"), $dates, ['data-wrapper' => 'date']);

			$h .= $form->group(content: $form->submit(s("Décaler la livraison")));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-pass-move',
			title: s("Décaler une livraison"),
			subTitle: encode($eDelivery['pass']['customer']->getName()),
			body: $h
		);

	}

}
?>
