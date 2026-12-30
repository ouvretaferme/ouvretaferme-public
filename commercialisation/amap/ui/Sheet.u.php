<?php
namespace amap;

/**
 * La feuille de distribution, à l'écran et en PDF.
 *
 * Deux portes l'ouvrent, et la feuille sait laquelle par `$eProducer` : vide, c'est le bureau, qui
 * voit tous les producteurs de la date ; posé, c'est le producteur, qui ne voit que ses rangs. Les
 * gestes que l'écran propose arrivent de la page (`$gestures`), décidés par les mêmes droits que les
 * actions qui les reçoivent.
 */
class SheetUi {

	public function __construct() {

		\Asset::css('amap', 'sheet.css');

	}

	public static function url(Distribution $eDistribution, Producer $eProducer = new Producer()): string {

		if($eProducer->empty()) {
			return '/ferme/'.$eDistribution['amap']['id'].'/distributions/'.$eDistribution['id'].'/feuille';
		}

		return '/ferme/'.$eProducer['producer']['id'].'/amap/'.$eProducer['id'].'/distributions/'.$eDistribution['id'].'/feuille';

	}

	/**
	 * Le document de la feuille. `$eProducerSelected` borne celui du bureau à un producteur de la date,
	 * sous un autre nom que `producer`, qui dit sur l'adresse que la feuille est celle du producteur.
	 */
	public static function urlPdf(Distribution $eDistribution, Producer $eProducer = new Producer(), Producer $eProducerSelected = new Producer()): string {

		if($eProducer->empty()) {
			return '/amap/sheet:pdf?id='.$eDistribution['amap']['id'].'&distribution='.$eDistribution['id'].($eProducerSelected->empty() ? '' : '&producerSelected='.$eProducerSelected['id']);
		}

		return '/amap/sheet:pdf?id='.$eProducer['producer']['id'].'&producer='.$eProducer['id'].'&distribution='.$eDistribution['id'];

	}

	/** La feuille d'émargement du bureau, qui réunit les adhérents de tous les producteurs de la date. */
	public static function urlPdfSigning(Distribution $eDistribution): string {
		return '/amap/sheet:pdf?id='.$eDistribution['amap']['id'].'&distribution='.$eDistribution['id'].'&signing=1';
	}

	/** Le jour d'une feuille, à l'écran comme imprimée. Passée, elle se rouvre d'une année sur l'autre : elle porte la sienne. */
	public static function getDate(Distribution $eDistribution): string {
		return DistributionUi::getDayTitle($eDistribution['shopDate']['deliveryDate'], $eDistribution['withYear'] or $eDistribution['shopDate']->isPast());
	}

	public static function getPdfFilename(Distribution $eDistribution, Producer $eProducerSelected = new Producer(), bool $signing = FALSE): string {

		$date = $eDistribution['shopDate']['deliveryDate'];

		if($signing) {
			return s("emargement-{value}", $date).'.pdf';
		}

		if($eProducerSelected->empty()) {
			return s("feuille-{value}", $date).'.pdf';
		}

		return s("feuille-{date}-{producer}", ['date' => $date, 'producer' => toFqn($eProducerSelected['producer']['name'])]).'.pdf';

	}

	public static function getPaymentId(Subscription $eSubscription): string {
		return 'amap-sheet-payment-'.$eSubscription['id'];
	}

	public static function getCollectId(Subscription $eSubscription): string {
		return 'amap-sheet-collect-'.$eSubscription['id'];
	}

	/** « Tout émarger », sous le nom de la personne : son premier rang la désigne. */
	public static function getCollectAllId(\Collection $cSubscription): string {
		return 'amap-sheet-all-'.$cSubscription->first()['id'];
	}

	/** Le compte des émargés d'un point, ou celui d'un de ses producteurs. */
	public static function getCollectedId(\shop\Point $ePoint, ?int $producerId = NULL): string {
		return 'amap-sheet-collected-'.$ePoint['id'].($producerId === NULL ? '' : '-'.$producerId);
	}

	/**
	 * Le jour que la date a quitté, ou qu'elle est annulée. Au bureau, une date annulée a son bloc
	 * (`getCanceled()`), et un badge le dirait deux fois.
	 */
	private static function getState(Distribution $eDistribution, Producer $eProducer): string {

		if($eDistribution['status'] === Distribution::CANCELED) {
			return $eProducer->empty() ? '' : DistributionUi::getCanceledBadge();
		}

		return DistributionUi::getMovedBadge($eDistribution);

	}

	/**
	 * La tête de la feuille : la date et son état (`getState()`). Chez le producteur, le collectif, puis
	 * le lieu et son créneau, puisqu'il
	 * livre peut-être plusieurs AMAP le même jour ; chez le collectif, le lieu et son créneau ouvrent
	 * la feuille (`getRecord()`), comme sur toute fiche d'un groupe. Une feuille de plusieurs points
	 * nomme chacun en tête de sa section (`getSection()`), et sa tête n'en nomme aucun. Le retour mène
	 * à l'écran d'où la porte s'ouvre.
	 */
	public function getHeader(Distribution $eDistribution, Producer $eProducer, \Collection $cProducerServing, int $level = 1, bool $help = FALSE): string {

		$context = [];

		if($eProducer->notEmpty()) {

			$context[] = encode($eProducer['amap']['name']);

			if($eDistribution['cPointSheet']->count() === 1) {
				$context = array_merge($context, self::getPointContext($eDistribution, $eDistribution['cPointSheet']->first()));
			}

		}

		return \main\DesignUi::getPageHeader(
			title: self::getDate($eDistribution),
			context: implode(' · ', $context),
			state: self::getState($eDistribution, $eProducer),
			back: $eProducer->empty() ? '/ferme/'.$eDistribution['amap']['id'].'/distributions' : ListUi::urlAmap($eProducer['producer'], $eProducer),
			tools: self::getPrint($eDistribution, $eProducer, $cProducerServing).HelpUi::getButton($eProducer->empty() ? 'sheet' : 'sheet-producer', $help),
			settings: $eProducer->empty() ? self::getGear($eDistribution) : '',
			backLabel: $eProducer->empty() ? s("Distributions") : '',
			level: $level
		);

	}

	/**
	 * « Imprimer ». Le producteur n'imprime que la sienne. Le bureau choisit entre la feuille
	 * entière, en tête parce que c'est le geste qu'il connait, la feuille d'émargement, et, quand
	 * plusieurs producteurs servent ce jour-là, la feuille d'un seul, qu'il remet à sa table.
	 * `$cProducerServing` arrive de la page, vide chez le producteur.
	 */
	protected static function getPrint(Distribution $eDistribution, Producer $eProducer, \Collection $cProducerServing): string {

		$label = \Asset::icon('file-pdf').' '.s("Imprimer");

		if($eProducer->notEmpty()) {
			return '<a href="'.self::urlPdf($eDistribution, $eProducer).'" data-ajax-download data-waiter class="btn btn-outline-secondary">'.$label.'</a>';
		}

		$h = '<a data-dropdown="bottom-end" class="btn btn-outline-secondary dropdown-toggle">'.$label.'</a>';
		$h .= '<div class="dropdown-list">';
			$h .= '<a href="'.self::urlPdf($eDistribution).'" data-ajax-download data-waiter class="dropdown-item">'.s("Toute la feuille").'</a>';
			$h .= '<a href="'.self::urlPdfSigning($eDistribution).'" data-ajax-download data-waiter class="dropdown-item">'.s("Feuille d'émargement").'</a>';
			if($cProducerServing->count() > 1) {
				foreach($cProducerServing as $eProducerServing) {
					$h .= '<a href="'.self::urlPdf($eDistribution, eProducerSelected: $eProducerServing).'" data-ajax-download data-waiter class="dropdown-item">'.encode($eProducerServing['producer']['name']).'</a>';
				}
			}
		$h .= '</div>';

		return $h;

	}

	/**
	 * La roue du bureau, qui ouvre le panneau de la date et l'annule comme ses disques sur la page des
	 * distributions (`DistributionUi::getRecordDiscs()`), sous les mêmes gardes : un jour du calendrier mène
	 * ici, et la date se règle sans y retourner. Le producteur n'en a pas, régler une date étant le
	 * geste du bureau (`Distribution::canWrite()`).
	 */
	protected static function getGear(Distribution $eDistribution): string {

		$items = '';

		if($eDistribution->assertUpdate()) {
			$items .= '<a href="'.DistributionUi::urlUpdate($eDistribution).'" class="dropdown-item">'.s("Modifier la distribution").'</a>';
		}

		if($eDistribution->assertRemove()) {
			$items .= DistributionUi::getRemoveLink($eDistribution, 'dropdown-item');
		}

		if($items === '') {
			return '';
		}

		return \main\DesignUi::getGear($items);

	}

	/**
	 * Sous la tête de la feuille du bureau d'une date annulée, son état et « Rétablir », le bloc du
	 * panneau de la date, sous les gardes de sa roue sur la page des distributions. Le badge de la tête
	 * suffit au producteur, qui ne rétablit pas une date.
	 */
	public function getCanceled(Distribution $eDistribution, Producer $eProducer): string {

		if($eProducer->notEmpty() or $eDistribution['status'] !== Distribution::CANCELED) {
			return '';
		}

		return DistributionUi::getCanceledBlock($eDistribution, ($eDistribution->assertRestore() and $eDistribution->acceptContractsOpen()));

	}

	/**
	 * Le lieu de la feuille d'un seul point et son créneau, en tête de la feuille du collectif. Le
	 * créneau, celui que la distribution pose ou à défaut celui du point, se tait quand aucun des deux
	 * n'en porte.
	 */
	protected function getRecord(Distribution $eDistribution, \shop\Point $ePoint): string {

		$slot = DistributionUi::getPointSlotValue($eDistribution, $ePoint);

		$items = \main\DesignUi::getRecordItem(s("Point de retrait"), DistributionUi::getPointLine($ePoint), class: 'util-record-item-wide');
		if($slot !== NULL) {
			$items .= \main\DesignUi::getRecordItem(s("Créneau"), mb_ucfirst($slot));
		}

		return \main\DesignUi::getRecord('<ul class="util-record-list">'.$items.'</ul>', class: 'mb-2');

	}

	/** Le lieu d'une section et son créneau, celui que la distribution pose ou à défaut le sien. */
	protected static function getPointContext(Distribution $eDistribution, \shop\Point $ePoint): array {

		return array_filter([
			DistributionUi::getPointLine($ePoint),
			DistributionUi::getPointSlotValue($eDistribution, $ePoint)
		]);

	}

	/**
	 * La feuille rangée par point de retrait (`SheetLib::fillPointsSheet()`), puisque c'est à un point
	 * que se tient chaque feuille : une section par point, chacune avec ses postes de permanence. Une
	 * date d'un seul point n'a qu'une section, que nomment déjà la tête chez le producteur et la fiche
	 * en haut de la feuille chez le collectif, et ses postes en tête.
	 *
	 * @param array{collect: bool, credit: bool, pay: bool} $gestures
	 */
	public function get(Distribution $eDistribution, \Collection $cProducer, Producer $eProducer, array $gestures): string {

		$cPointSheet = $eDistribution['cPointSheet'];

		if($cPointSheet->count() === 1) {

			$ePoint = $cPointSheet->first();

			$h = $eProducer->empty() ? $this->getRecord($eDistribution, $ePoint) : '';

			$h .= self::getHolderOff($eDistribution, $eProducer);
			$h .= $this->getFigures($this->getDuties($ePoint['cDuty'], $eProducer->notEmpty()));
			$h .= $this->getOrdersBlock($cProducer, $eProducer->notEmpty());

			return $h.$this->getSectionBody($eDistribution, $ePoint, $cProducer, $eProducer->notEmpty(), $gestures, TRUE);

		}

		$h = self::getHolderOff($eDistribution, $eProducer);
		$h .= $this->getOrdersBlock($cProducer, $eProducer->notEmpty());

		foreach($cPointSheet as $ePoint) {
			$h .= $this->getSection($eDistribution, $ePoint, $cProducer, $eProducer->notEmpty(), $gestures);
		}

		return $h;

	}

	/** Les producteurs qui ont annulé ou reporté leur livraison ce jour-là, dits au bureau comme sur la fiche de la date. */
	protected static function getHolderOff(Distribution $eDistribution, Producer $eProducer): string {

		if($eProducer->notEmpty() or $eDistribution['cDistributionHolderOff']->empty()) {
			return '';
		}

		return '<p class="mb-1">'.DistributionUi::getHolderOff($eDistribution['cDistributionHolderOff']).'</p>';

	}

	protected function getOrdersBlock(\Collection $cProducer, bool $forProducer): string {

		$orders = self::getOrders($cProducer, $forProducer);

		return ($orders === '') ? '' : '<div class="util-block-info">'.$orders.'</div>';

	}

	/**
	 * Les commandes de la boutique à remettre ce jour-là, en nombre (`SheetLib::fill()`). Elles se disent
	 * une fois pour la date et non sous un point, où ne se rangent que les paniers des adhérents.
	 */
	protected static function getOrders(\Collection $cProducer, bool $forProducer): string {

		$h = '';

		foreach($cProducer as $eProducer) {

			if($eProducer['orders'] === 0) {
				continue;
			}

			if($forProducer) {
				$h .= '<p>'.p("{value} commande de la boutique à remettre ce jour-là", "{value} commandes de la boutique à remettre ce jour-là", $eProducer['orders']).'</p>';
			} else {
				$h .= '<p>'.p("{value} commande de la boutique passée chez {producer}, à remettre ce jour-là", "{value} commandes de la boutique passées chez {producer}, à remettre ce jour-là", $eProducer['orders'], ['producer' => encode($eProducer['producer']['name'])]).'</p>';
			}

		}

		return $h;

	}

	/**
	 * Un point où aucun panier ne se retire. Une commande de la boutique peut s'y remettre : la phrase ne
	 * dit alors rien de qui y passe.
	 */
	protected static function getPointEmpty(\Collection $cProducer): string {
		return ($cProducer->sum('orders') > 0) ? s("Aucun panier à ce point de retrait ce jour-là.") : s("Personne ne retire de produits à ce point de retrait ce jour-là.");
	}

	/** La section d'un point, quand la date en a plusieurs : son nom et son créneau, ses postes, puis ses paniers. */
	protected function getSection(Distribution $eDistribution, \shop\Point $ePoint, \Collection $cProducer, bool $forProducer, array $gestures): string {

		$slot = DistributionUi::getPointSlotValue($eDistribution, $ePoint);

		$h = '<section class="amap-sheet-point">';

			$h .= '<h2>'.encode($ePoint['name']).'</h2>';

			if($slot !== NULL) {
				$h .= '<p class="color-muted">'.mb_ucfirst($slot).'</p>';
			}

			$h .= $this->getFigures($this->getDuties($ePoint['cDuty'], $forProducer));

			// Un point où personne ne retire rien se dit en une ligne, et non par un bloc vide par producteur.
			if($ePoint['subscriptions'] === 0 and $ePoint['cSubscriptionDistributionAbsent']->empty()) {
				$h .= '<div class="util-empty mb-2">'.self::getPointEmpty($cProducer).'</div>';
			} else {
				// Une date de plusieurs points sert ailleurs ceux qu'un point ne sert pas.
				$h .= $this->getSectionBody($eDistribution, $ePoint, $cProducer, $forProducer, $gestures, FALSE);
			}

		$h .= '</section>';

		return $h;

	}

	/**
	 * Ce qui est à remettre, un rang par producteur, puis les adhérents, un rang par personne avec ses
	 * paniers de tous les producteurs. Les producteurs qui ne servent personne se nomment ensemble en une
	 * ligne ; celui qui n'a que des commandes de la boutique à remettre n'en est pas, `getOrders()` l'a
	 * déjà nommé.
	 *
	 * `$singlePoint` dit que la date n'a qu'un point de retrait : les phrases parlent alors du jour, le
	 * point n'ayant pas à être distingué d'un autre.
	 */
	protected function getSectionBody(Distribution $eDistribution, \shop\Point $ePoint, \Collection $cProducer, bool $forProducer, array $gestures, bool $singlePoint): string {

		if($cProducer->empty()) {
			return ($eDistribution['status'] === Distribution::CANCELED) ? '' : '<div class="util-empty">'.s("Aucun producteur ne livre cette distribution.").'</div>';
		}

		$h = '';
		$tag = $singlePoint ? 'h2' : 'h3';

		if($ePoint['subscriptions'] > 0) {
			$h .= $this->getTotals($ePoint, $cProducer, $forProducer, $eDistribution['isUpcoming'], $tag);
			$h .= $this->getMembers($eDistribution, $ePoint, $forProducer, $gestures, $tag);
		} else if($forProducer and $cProducer->sum('orders') === 0) {
			$h .= \main\DesignUi::getBlockEmpty($singlePoint ? s("Aucun adhérent à servir ce jour-là") : s("Aucun adhérent à servir à ce point de retrait"));
		}

		if($forProducer === FALSE) {

			$cProducerIdle = $cProducer->find(fn(Producer $eProducer) => $ePoint['ccSubscription'][$eProducer['id']]->empty() and $eProducer['orders'] === 0);

			if($cProducerIdle->notEmpty()) {
				$values = ['producers' => SubscriptionPaymentUi::getList(array_values($cProducerIdle->makeArray(fn(Producer $eProducer) => encode($eProducer['producer']['name']))))];
				$h .= '<p class="color-muted">'.($singlePoint ? s("Personne à servir ce jour-là chez {producers}.", $values) : s("Personne à servir à ce point de retrait chez {producers}.", $values)).'</p>';
			}

		}

		$h .= $this->getAbsents($ePoint, $forProducer);

		return $h;

	}

	/** « À remettre » : les produits de chaque producteur, le contenu de ses formules, et combien de personnes ont émargé chez lui. */
	protected function getTotals(\shop\Point $ePoint, \Collection $cProducer, bool $forProducer, bool $isUpcoming, string $tag): string {

		$rows = '';

		foreach($cProducer as $producerId => $eProducer) {

			['baskets' => $baskets, 'members' => $members] = $ePoint['totals'][$producerId];

			if($baskets === []) {
				continue;
			}

			$rows .= '<div class="util-table-row amap-sheet-total">';

				if($forProducer === FALSE) {
					$rows .= '<div class="amap-sheet-total-name">'.encode($eProducer['producer']['name']).'</div>';
				}

				$rows .= '<div class="amap-sheet-total-content">';
					$rows .= '<div class="amap-sheet-total-products">';
						foreach($baskets as $basket) {
							$rows .= '<span>'.self::getProduct($basket['eProduct'], $basket['number']).'</span>';
						}
					$rows .= '</div>';
					foreach($eProducer['cContractProductContent'] as $eContractProduct) {
						$rows .= '<div class="util-annotation">'.self::getContentLine($eContractProduct).'</div>';
					}
				$rows .= '</div>';

				if($forProducer === FALSE) {
					$rows .= '<div class="amap-sheet-total-members color-muted" id="'.self::getCollectedId($ePoint, $producerId).'">'.($isUpcoming ? p("{value} adhérent", "{value} adhérents", $members['number']) : self::getCollected($members)).'</div>';
				}

			$rows .= '</div>';

		}

		$h = '<div class="util-table util-table-middle amap-sheet-totals'.($forProducer ? ' amap-sheet-totals-producer' : '').'">'.$rows.'</div>';

		if($forProducer === FALSE) {
			$count = count(array_filter($ePoint['totals'], fn(array $total) => $total['baskets'] !== []));
			$h = \main\DesignUi::getFold(\main\DesignUi::getFoldHead(p("{value} producteur", "{value} producteurs", $count)), $h, class: 'util-fold-sm-down');
		}

		return '<'.$tag.'>'.s("À remettre").'</'.$tag.'><div class="mb-2">'.$h.'</div>';

	}

	/** « 3 × 6 œufs » ou « 1,5 kg Tomme », le nombre en gras. */
	protected static function getProduct(\product\Product $eProduct, float $number): string {
		return '<b>'.ContractProductUi::getQuantity($eProduct, $number).'</b> '.($eProduct['unit']->empty() ? '× ' : '').encode($eProduct['name']);
	}

	/** @param array{number: int, collected: int} $members `SheetLib::countMembers()` */
	public static function getCollected(array $members): string {
		return p("{collected} émargé sur {number}", "{collected} émargés sur {number}", $members['collected'], $members);
	}

	/**
	 * Les adhérents du point, chacun une fois, avec une recherche par nom : la file ne se présente pas dans
	 * l'ordre de la feuille. Avant le jour, la feuille se lit et s'imprime sans interrupteur, puisqu'un
	 * panier ne s'émarge qu'une fois servi.
	 */
	protected function getMembers(Distribution $eDistribution, \shop\Point $ePoint, bool $forProducer, array $gestures, string $tag): string {

		\Asset::js('amap', 'sheet.js');

		$h = '<div class="amap-sheet-members">';

			$h .= '<div class="amap-sheet-search">';
				$h .= '<'.$tag.' class="amap-sheet-search-title">'.s("Adhérents").' '.\main\DesignUi::getCounter($ePoint['members']['number']).'</'.$tag.'>';
				$h .= '<div class="amap-sheet-search-field">'.new \util\FormUi()->text('search', attributes: ['prepend' => \Asset::icon('search'), 'placeholder' => s("Nom de l'adhérent"), 'autocomplete' => 'off', 'clearable' => TRUE, 'oninput' => 'AmapSheet.search(this)']).'</div>';
			$h .= '</div>';

			if($eDistribution['isUpcoming']) {
				$h .= '<p class="color-muted">'.s("Vous pourrez émarger à partir du {value}.", lcfirst(DistributionUi::getDistributionTitle($eDistribution))).'</p>';
			} else {
				$h .= '<p class="color-muted" id="'.self::getCollectedId($ePoint).'">'.self::getCollected($ePoint['members']).'</p>';
			}

			$h .= '<div class="util-table amap-sheet mb-2">';

				$h .= '<div class="util-table-head amap-sheet-head">';
					$h .= '<div>'.s("Adhérent").'</div>';
					$h .= '<div>'.s("Produits").'</div>';
					$h .= '<div>'.s("Règlement").'</div>';
					$h .= '<div>'.($eDistribution['isUpcoming'] ? '' : s("Émargement")).'</div>';
				$h .= '</div>';

				foreach($ePoint['ccSubscriptionPickup'] as $cSubscription) {
					$h .= self::getMember($eDistribution, $cSubscription, $forProducer, $gestures);
				}

			$h .= '</div>';

			$h .= '<div class="util-empty amap-sheet-none hide">'.s("Aucun adhérent à ce nom.").'</div>';

		$h .= '</div>';

		return $h;

	}

	protected function getFigures(string $figures): string {

		if($figures === '') {
			return '';
		}

		return '<div class="util-deck-figures mb-2">'.$figures.'</div>';

	}

	/**
	 * Les postes d'un point et qui les tient. Le producteur ne les voit pas : ce sont ceux du
	 * collectif, et il n'y a rien à faire.
	 */
	protected function getDuties(\Collection $cDuty, bool $forProducer): string {

		if($forProducer) {
			return '';
		}

		$figures = '';

		foreach($cDuty as $eDuty) {
			$figures .= \main\DesignUi::getDeckFigure(encode($eDuty['name']), DutyUi::getDeckRowVolunteers($eDuty));
		}

		return $figures;

	}

	/** Les paniers à remettre au point, sur une ligne : « 2 Petit panier · 1,5 kg Tomme ». */
	protected static function getBasketsLine(\shop\Point $ePoint): string {
		return implode(' · ', array_map(fn(array $basket) => ContractProductUi::getQuantity($basket['eProduct'], $basket['number']).' '.encode($basket['eProduct']['name']), $ePoint['baskets']));
	}

	/**
	 * Une ligne de contenu, nommée par sa formule, et par son contrat quand un autre contrat du même
	 * producteur livre le même produit ce jour avec un autre contenu (`sharedProduct`) : sans lui, les
	 * deux lignes porteraient le même nom. Une formule composée lit sa composition, avec ses quantités même cachée
	 * aux adhérents, sinon le texte écrit pour la date, sinon « contenu à annoncer ».
	 */
	protected static function getContentLine(ContractProduct $eContractProduct): string {

		$name = encode($eContractProduct['product']['name']);

		if($eContractProduct['sharedProduct']) {
			$name .= ' · '.encode($eContractProduct['contract']['name']);
		}

		if($eContractProduct['product']['cItemIngredient']->notEmpty()) {
			$content = encode(ContractProductUi::getCompositionText($eContractProduct['product']['cItemIngredient']));
		} else if($eContractProduct['eDistributionContent']->notEmpty()) {
			$content = \util\TextUi::multiline($eContractProduct['eDistributionContent']['content']);
		} else {
			$content = s("contenu à annoncer");
		}

		return '<b>'.$name.'</b> '.$content;

	}

	/**
	 * Qui retire le panier ce jour-là (`SheetLib::fillPickup()`) : un nom, ou les deux pour « l'un ou
	 * l'autre ».
	 */
	protected static function getPickup(Subscription $eSubscription, bool $forProducer): string {

		return self::getPickupNames($eSubscription['cCustomerPickup']->makeArray(fn(\selling\Customer $eCustomer) => self::getName($eSubscription, $eCustomer, $forProducer)));

	}

	private static function getName(Subscription $eSubscription, \selling\Customer $eCustomer, bool $forProducer): string {
		return encode($eSubscription->getCustomerNamed($forProducer ? Contract::PRODUCER : Contract::AMAP, $eCustomer)->getName());
	}

	private static function getPickupNames(array $names): string {

		return match(count($names)) {
			1 => $names[0],
			2 => s("{first} ou {second}", ['first' => $names[0], 'second' => $names[1]])
		};

	}

	/** La date manquée dont le panier arrive ce jour-là, avancé ou reporté (`SheetLib::fillProducer()`). */
	protected static function getPostponedFrom(Distribution $eDistributionPostponed): string {

		$origin = lcfirst(DistributionUi::getDistributionTitle($eDistributionPostponed));

		return $eDistributionPostponed['advanced'] ? s("Avancé du {value}", $origin) : s("Reporté du {value}", $origin);

	}

	/**
	 * Le titulaire, quand son second adhérent retire seul le panier : la feuille le cherche aussi sous
	 * ce nom, celui de la cagnotte et des règlements.
	 */
	protected static function getPickupHolder(Subscription $eSubscription, bool $forProducer, string $tag, string $class): string {

		if($eSubscription['eCustomerHolder']->empty()) {
			return '';
		}

		return '<'.$tag.' class="'.$class.'">'.s("Souscription du titulaire {value}", self::getName($eSubscription, $eSubscription['eCustomerHolder'], $forProducer)).'</'.$tag.'>';

	}

	/** Les noms de qui retire, chacun lié à sa fiche. Chez le producteur, seul le titulaire a la sienne. */
	protected static function getPickupLinks(Subscription $eSubscription, bool $forProducer): string {

		$names = $eSubscription['cCustomerPickup']->makeArray(function(\selling\Customer $eCustomer) use($eSubscription, $forProducer) {

			$name = self::getName($eSubscription, $eCustomer, $forProducer);

			if($forProducer === FALSE) {
				return '<a href="'.CustomerUi::url($eCustomer).'">'.$name.'</a>';
			}

			return $eCustomer->is($eSubscription['customer']) ? '<a href="'.\selling\CustomerUi::url($eSubscription['customerProducer']).'">'.$name.'</a>' : $name;

		});

		return self::getPickupNames($names);

	}

	/** Une personne et ses paniers de tous les producteurs montrés, un rang par souscription. */
	protected static function getMember(Distribution $eDistribution, \Collection $cSubscription, bool $forProducer, array $gestures): string {

		$eSubscriptionFirst = $cSubscription->first();

		$h = '<div class="util-table-row amap-sheet-member">';

			$h .= '<div class="amap-sheet-name">';
				$h .= '<div class="amap-sheet-person">';
					$h .= '<b>'.self::getPickupLinks($eSubscriptionFirst, $forProducer).'</b>';
					$h .= self::getPickupHolder($eSubscriptionFirst, $forProducer, 'div', 'util-annotation');
				$h .= '</div>';
				$h .= '<div id="'.self::getCollectAllId($cSubscription).'">'.self::getCollectAll($eDistribution, $cSubscription, $forProducer, $gestures['collect']).'</div>';
			$h .= '</div>';

			$h .= '<div class="amap-sheet-lines">';

				foreach($cSubscription as $eSubscription) {

					$h .= '<div class="amap-sheet-line">';

						$h .= '<div>';
							foreach($eSubscription['cSubscriptionLine'] as $eSubscriptionLine) {
								$h .= '<div>'.self::getProduct($eSubscriptionLine['product'], $eSubscriptionLine['numberDistribution']).'</div>';
							}
							if($forProducer === FALSE) {
								$h .= '<div class="util-annotation">'.encode($eSubscription['eProducer']['producer']['name']).'</div>';
							}
							foreach($eSubscription['cDistributionPostponed'] as $eDistributionPostponed) {
								$h .= '<div class="util-annotation">'.self::getPostponedFrom($eDistributionPostponed).'</div>';
							}
						$h .= '</div>';

						$h .= '<div class="amap-sheet-payment" id="'.self::getPaymentId($eSubscription).'">'.self::getPayment($eDistribution, $eSubscription['eProducer'], $eSubscription, $forProducer, $gestures).'</div>';
						$h .= '<div class="amap-sheet-collect" id="'.self::getCollectId($eSubscription).'">'.($eDistribution['isUpcoming'] ? '' : self::getCollect($eDistribution, $eSubscription, $forProducer, $gestures['collect'])).'</div>';

					$h .= '</div>';

				}

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce que tout geste de la feuille envoie, pour que l'action relise le même rang que l'écran : en
	 * attributs d'un lien (`getPost()`), en adresse du panneau de « Créditer », ou en champs cachés de
	 * son formulaire (`WalletUi::credit()`).
	 */
	public static function getRowInput(Distribution $eDistribution, Producer $eProducer, Subscription $eSubscription, bool $forProducer): array {

		return [
			'id' => $forProducer ? $eProducer['producer']['id'] : $eDistribution['amap']['id'],
			'origin' => $forProducer ? 'producer' : 'amap',
			'producer' => $eProducer['id'],
			'distribution' => $eDistribution['id'],
			'subscription' => $eSubscription['id']
		];

	}

	protected static function getPost(Distribution $eDistribution, Producer $eProducer, Subscription $eSubscription, bool $forProducer): array {

		$post = [];

		foreach(self::getRowInput($eDistribution, $eProducer, $eSubscription, $forProducer) as $name => $value) {
			$post['post-'.$name] = $value;
		}

		return $post;

	}

	/**
	 * Le règlement d'un rang, rendu par la page comme par la réponse d'un geste, qui le remplace.
	 *
	 * @param array{cPayment: \Collection, key: string}|null $paid L'encaissement que ce rang vient de recevoir, qu'il dit et
	 *   propose d'annuler. Rien n'en est gardé : la feuille rechargée montre la vente réglée.
	 */
	public static function getPayment(Distribution $eDistribution, Producer $eProducer, Subscription $eSubscription, bool $forProducer, array $gestures, ?array $paid = NULL): string {

		return match($eSubscription['paymentMode']) {
			Contract::WALLET => self::getWallet($eDistribution, $eProducer, $eSubscription, $forProducer, $gestures['credit']),
			Contract::SALE => ($paid === NULL)
				? self::getSales($eDistribution, $eProducer, $eSubscription, $forProducer, $gestures['pay'])
				: self::getPaid($eDistribution, $eProducer, $eSubscription, $forProducer, $paid),
			Contract::INVOICE, Contract::SCHEDULE => '<span class="color-muted">'.mb_ucfirst(ContractUi::p('paymentMode')->values[$eSubscription['paymentMode']]).'</span>'
		};

	}

	protected static function getPaid(Distribution $eDistribution, Producer $eProducer, Subscription $eSubscription, bool $forProducer, array $paid): string {

		['cPayment' => $cPayment, 'key' => $key] = $paid;

		$eSale = $eSubscription['eSale'];
		$amount = \util\TextUi::money($cPayment->sum('amountIncludingVat'));

		$today = ($eSale->notEmpty() and $cPayment->contains(fn(\payment\Payment $ePayment) => $ePayment['sale']->is($eSale)));
		$late = $cPayment->count() - ($today ? 1 : 0);

		$h = '<div class="amap-sheet-payment-value">';

			$h .= '<div>'.\Asset::icon('check-lg', ['class' => 'color-success']).' '.s("<b>{amount}</b> reçus, {method}", ['amount' => $amount, 'method' => \payment\MethodUi::getNameInSentence($cPayment->first()['method'])]).'</div>';

			if($late > 0) {
				$h .= '<div class="util-annotation">'.($today ?
					p("Ce jour et {value} autre livraison", "Ce jour et {value} autres livraisons", $late) :
					p("{value} livraison", "{value} livraisons", $late)).'</div>';
			}

			if($eSale->empty()) {
				$h .= self::getExpected($eSubscription, $forProducer);
			}

		$h .= '</div>';

		$attributes = self::getPost($eDistribution, $eProducer, $eSubscription, $forProducer) + [
			'data-ajax' => '/amap/sheet:doPayCancel',
			'post-key' => $key,
			'data-confirm' => p("Annuler le règlement de {amount} ? La livraison sera de nouveau à régler.", "Annuler le règlement de {amount} ? Les {value} livraisons seront de nouveau à régler.", $cPayment->count(), ['amount' => $amount])
		];

		$h .= '<a '.attrs($attributes).' class="btn btn-sm btn-outline-secondary">'.s("Annuler ce règlement").'</a>';

		return $h;

	}

	/** Une vente du jour pas encore créée : ce qu'elle vaudra, celui d'un panier de saison (`SheetLib::getAmountExpected()`), qui n'est pas dû. */
	protected static function getExpected(Subscription $eSubscription, bool $forProducer): string {

		if($eSubscription['amountExpected'] === NULL) {
			$value = $forProducer ? s("Vente pas encore créée") : s("Montant pas encore connu");
		} else {
			$value = s("{value} ce jour-là", \util\TextUi::money($eSubscription['amountExpected']));
		}

		return '<div class="color-muted">'.$value.'</div>';

	}

	/**
	 * Le solde de la cagnotte, et ce qui lui manque pour régler le panier du jour avec tout ce qui le
	 * précède (`SheetLib::fillWallets()`), à recueillir à la distribution. « Créditer » ouvre le
	 * panneau du crédit, que la feuille referme en redessinant les rangs de la fiche.
	 */
	protected static function getWallet(Distribution $eDistribution, Producer $eProducer, Subscription $eSubscription, bool $forProducer, bool $credit): string {

		$eCustomer = $eSubscription['eCustomerWallet'];

		$h = '<div class="amap-sheet-payment-value">';

			if($eCustomer['missingAt'] > 0.0) {
				$h .= '<span class="badge badge-warning">'.s("{value} à recharger", \util\TextUi::money($eCustomer['missingAt'])).'</span>';
				if(WalletUi::hasBalance($eCustomer)) {
					$h .= '<div class="util-annotation">'.s("Solde {value}", \util\TextUi::money($eCustomer['balanceFree'])).'</div>';
				}
			} else {
				$h .= s("Solde {value}", \util\TextUi::money($eCustomer['balanceFree']));
			}

			$h .= WalletUi::getReserved($eCustomer);

		$h .= '</div>';

		if(
			$credit and
			$eProducer->assertCredit()
		) {
			$h .= '<div><a href="/amap/sheet:credit?'.http_build_query(self::getRowInput($eDistribution, $eProducer, $eSubscription, $forProducer)).'" class="btn btn-sm btn-outline-primary">'.\Asset::icon('plus-circle').' '.s("Créditer").'</a></div>';
		}

		return $h;

	}

	/** Ce que le document imprimé dit d'une cagnotte : qu'elle est à recharger, sans montant. */
	protected static function getPdfWallet(Subscription $eSubscription): string {

		if($eSubscription['eCustomerWallet']['missingAt'] > 0.0) {
			return '<span class="badge badge-warning">'.s("À recharger").'</span>';
		} else {
			return '';
		}

	}

	/**
	 * La vente du jour, puis en un montant et un compte ce qui reste dû des distributions passées, dont les
	 * dates se lisent en le dépliant, et « Encaisser », qui dit ce qu'il pointe par le moyen choisi. Une vente
	 * que porte un autre rang de la même fiche n'affiche que ce rang (`SheetLib::fillSalesOnce()`). Une vente
	 * du jour expirée dit son état, que le producteur lève en la confirmant de nouveau. Une vente du rang
	 * qu'un envoi attend au TPE ferme « Encaisser », que l'action refuserait, et le rang le dit à sa place.
	 */
	protected static function getSales(Distribution $eDistribution, Producer $eProducer, Subscription $eSubscription, bool $forProducer, bool $pay): string {

		$canPay = ($pay and $eSubscription['cSaleSent']->empty() and $eSubscription['cSalePayable']->notEmpty() and $eSubscription['cMethod']->notEmpty());

		$h = '<div class="amap-sheet-payment-value">';

			$h .= self::getSale($eSubscription, $forProducer, $canPay);

			if($eSubscription['cSaleForgotten']->notEmpty()) {
				$h .= self::getLate($eSubscription['cSaleForgotten']);
			}

			$h .= self::getSent($eSubscription);

		$h .= '</div>';

		if($canPay) {

			$h .= '<div>';
				$h .= self::getPayMethods(
					s("Encaisser {value}", \util\TextUi::money($eSubscription['amountPayable'])),
					['data-ajax' => '/amap/sheet:doPay'] + self::getPost($eDistribution, $eProducer, $eSubscription, $forProducer),
					$eSubscription['cMethod']
				);
			$h .= '</div>';

		}

		return $h;

	}

	/** « Encaisser », au moyen que la personne choisit parmi ceux du payeur (`SaleLib::fillPayableMethods()`). */
	public static function getPayMethods(string $label, array $attributes, \Collection $cMethod): string {

		$h = '<a data-dropdown="bottom-end" class="btn btn-sm btn-outline-primary dropdown-toggle">'.$label.'</a>';
		$h .= '<div class="dropdown-list">';
			foreach($cMethod as $eMethod) {
				$h .= '<a '.attrs($attributes + ['post-method' => $eMethod['id']]).' class="dropdown-item">'.encode($eMethod['name']).'</a>';
			}
		$h .= '</div>';

		return $h;

	}

	public static function getSent(Subscription|\selling\Customer $e): string {

		if($e['cSaleSent']->empty()) {
			return '';
		}

		return '<div class="font-sm color-todo">'.\Asset::icon('hourglass-split').' '.p("Un paiement en cours sur le TPE", "{value} paiements en cours sur le TPE", $e['cSaleSent']->count()).'</div>';

	}

	/** Ce que le document imprimé dit d'une vente du jour et des livraisons passées, chacune avec sa date : le papier ne se déplie pas. */
	protected static function getPdfSales(Subscription $eSubscription, bool $forProducer): string {

		if($eSubscription['eSale']->notEmpty()) {
			$h = self::getSale($eSubscription, $forProducer, FALSE);
		} else if($eSubscription['amountExpected'] === NULL) {
			$h = '<span class="color-muted">'.s("Montant pas encore connu").'</span>';
		} else {
			$h = \util\TextUi::money($eSubscription['amountExpected']).'<div class="util-annotation">'.s("Vente pas encore créée").'</div>';
		}

		foreach($eSubscription['cSaleForgotten'] as $eSaleForgotten) {
			$h .= ' <span class="badge badge-warning">'.s("+ {amount} non réglé du {date}", ['amount' => \util\TextUi::money($eSaleForgotten['owed']), 'date' => \util\DateUi::numeric($eSaleForgotten['shopDate']['deliveryDate'], $eSaleForgotten['withYear'] ? \util\DateUi::DATE : \util\DateUi::DAY_MONTH)]).'</span>';
		}

		return $h.self::getSent($eSubscription);

	}

	protected static function getSale(Subscription $eSubscription, bool $forProducer, bool $canPay): string {

		$eSale = $eSubscription['eSale'];

		if($eSale->empty()) {
			return self::getExpected($eSubscription, $forProducer);
		}

		$amount = \util\TextUi::money($eSale['amountOutside']);

		if($eSubscription['eSubscriptionSale']->notEmpty()) {

			// Dans le bloc de la même personne, deux contrats peuvent livrer le même produit : seule la somme désigne l'autre rang.
			$pickup = self::getPickup($eSubscription['eSubscriptionSale'], $forProducer);

			return '<div class="color-muted">'.(($pickup === self::getPickup($eSubscription, $forProducer)) ? s("Compté dans les {value}", $amount) : s("Compté avec {value}", $pickup)).'</div>';

		}

		$status = '';

		if($eSale['preparationStatus'] === \selling\Sale::EXPIRED) {
			$status .= '<div>'.\selling\SaleUi::getStatusBadge($eSale).'</div>';
		}

		// Un avoir n'a rien à régler, et rien n'y a été réglé non plus.
		if($eSale->isCreditNote()) {
			return '<div>'.$amount.'</div>'.$status;
		}

		if($eSubscription['salePaid']) {

			// Une vente soldée après un règlement partiel porte deux règlements, souvent du même moyen : chacun ne se nomme qu'une fois.
			$methods = array_unique($eSale['cPaymentPaid']->makeArray(fn(\payment\Payment $ePayment) => \payment\MethodUi::getNameInSentence($ePayment['method'])));

			return '<div>'.$amount.' <span class="font-sm color-success">'.\Asset::icon('check-lg').' '.($methods === [] ? s("réglé") : s("réglé, {value}", implode(', ', $methods))).'</span></div>'.$status;

		}

		if($eSale['paymentStatus'] === \selling\Sale::NEVER_PAID) {
			return '<div>'.$amount.' '.\payment\PaymentTransactionUi::getPaymentStatusBadge($eSale).'</div>'.$status;
		}

		if($eSale['isOwed'] === FALSE) {
			return '<div>'.$amount.'</div>'.$status;
		}

		if($eSale['owed'] < $eSale['amountOutside']) {
			return '<div>'.$amount.' <span class="badge badge-neutral">'.s("Réglé en partie, reste {value}", \util\TextUi::money($eSale['owed'])).'</span></div>'.$status;
		}

		// Sans le bouton, le montant seul se lirait comme un solde.
		if($canPay === FALSE) {
			return '<div>'.$amount.'</div>'.$status.'<div class="util-annotation">'.s("À régler").'</div>';
		}

		return '<div>'.s("<b>{value}</b> ce jour", $amount).'</div>'.$status;

	}

	protected static function getLate(\Collection $cSaleForgotten): string {

		$list = '<ul class="amap-sheet-late-list">';
			foreach($cSaleForgotten as $eSaleForgotten) {
				$list .= '<li><span class="amap-sheet-late-date">'.\util\DateUi::numeric($eSaleForgotten['shopDate']['deliveryDate'], $eSaleForgotten['withYear'] ? \util\DateUi::DATE : \util\DateUi::DAY_MONTH).'</span> '.\util\TextUi::money($eSaleForgotten['owed']).'</li>';
			}
		$list .= '</ul>';

		$amount = \util\TextUi::money(round($cSaleForgotten->sum('owed'), 2));

		// La feuille d'une date à venir porte aussi les ventes d'avant elle qui ne sont pas encore livrées.
		$label = $cSaleForgotten->contains(fn(\selling\Sale $eSaleForgotten) => $eSaleForgotten['isLate'] === FALSE) ?
			'<span class="amap-sheet-late-part">'.s("<b>{value}</b> non réglé", $amount).'</span>' :
			'<span class="amap-sheet-late-part color-warning">'.s("<b>{value}</b> en retard", $amount).'</span>';

		$label = '<span>'.$label.' <span class="amap-sheet-late-part util-annotation">'.p("{value} livraison", "{value} livraisons", $cSaleForgotten->count()).'</span></span>';

		return \main\DesignUi::getFold(\main\DesignUi::getFoldHead($label, class: 'amap-sheet-late-head'), $list, class: 'amap-sheet-late', contentClass: 'amap-sheet-late-content');

	}

	/** L'émargement d'un rang, enregistré au geste. Une distribution annulée ne sert rien, et sa feuille reste ouverte par son adresse. */
	public static function getCollect(Distribution $eDistribution, Subscription $eSubscription, bool $forProducer, bool $collect): string {

		$isDisabled = ($collect === FALSE or ($eSubscription['collected'] === FALSE and $eSubscription['collectable'] === FALSE));

		$attributes = self::getPost($eDistribution, $eSubscription['eProducer'], $eSubscription, $forProducer) + [
			'data-ajax' => $eSubscription['collected'] ? '/amap/sheet:doCollectCancel' : '/amap/sheet:doCollect',
			'disabled' => $isDisabled
		];

		return \util\TextUi::switch($attributes, $eSubscription['collected'], textOn: s("Émargé"), textOff: $isDisabled ? s("Non émargé") : s("Émarger"));

	}

	/** « Tout émarger », tant qu'il reste plus d'un panier de la personne à émarger. */
	public static function getCollectAll(Distribution $eDistribution, \Collection $cSubscription, bool $forProducer, bool $collect): string {

		if(
			$collect === FALSE or
			$cSubscription->find(fn(Subscription $eSubscription) => $eSubscription['collected'] === FALSE and $eSubscription['collectable'])->count() < 2
		) {
			return '';
		}

		$eSubscription = $cSubscription->first();

		$attributes = self::getPost($eDistribution, $eSubscription['eProducer'], $eSubscription, $forProducer) + [
			'data-ajax' => '/amap/sheet:doCollect',
			'post-all' => 1
		];

		return '<a '.attrs($attributes).' class="btn btn-sm btn-outline-primary">'.s("Tout émarger").'</a>';

	}

	/**
	 * Les absents du point, chacun avec son producteur quand la feuille en montre plusieurs, et la date
	 * où son panier est reporté quand il l'est.
	 */
	protected function getAbsents(\shop\Point $ePoint, bool $forProducer): string {

		// Sans absent, rien ne se dit : un titre suivi d'une phrase qui annonce qu'il n'y a rien occupe
		// autant de place qu'une liste, pour une information que l'absence de liste donne déjà.
		if($ePoint['cSubscriptionDistributionAbsent']->empty()) {
			return '';
		}

		$h = '<h3>'.s("Absents").'</h3>';

		$h .= '<ul class="amap-sheet-absents">';

			foreach($ePoint['cSubscriptionDistributionAbsent'] as $eSubscriptionDistribution) {

				$h .= '<li>';
					$h .= self::getPickup($eSubscriptionDistribution['subscription'], $forProducer);
					$h .= self::getPickupHolder($eSubscriptionDistribution['subscription'], $forProducer, 'span', 'color-muted ml-1');

					if($forProducer === FALSE) {
						$h .= ' <span class="color-muted">'.encode($eSubscriptionDistribution['eProducer']['producer']['name']).' · '.encode($eSubscriptionDistribution['subscription']['contract']['name']).'</span>';
					} else {
						$h .= ' <span class="color-muted">'.encode($eSubscriptionDistribution['subscription']['contract']['name']).'</span>';
					}

					if($eSubscriptionDistribution['postponedTo']->notEmpty()) {
						$day = lcfirst(DistributionUi::getDistributionTitle($eSubscriptionDistribution['postponedTo']));
						$label = $eSubscriptionDistribution['advanced']
							? match($eSubscriptionDistribution['status']) {
								SubscriptionDistribution::ABSENT => s("avancé au {value}", $day),
								SubscriptionDistribution::DEDUCTED => s("avancé au {value} puis déduit", $day)
							}
							: match($eSubscriptionDistribution['status']) {
								SubscriptionDistribution::ABSENT => s("reporté au {value}", $day),
								SubscriptionDistribution::DEDUCTED => s("reporté au {value} puis déduit", $day)
							};
						$h .= ' <span class="color-muted">· '.$label.'</span>';
					}
				$h .= '</li>';

			}

		$h .= '</ul>';

		return $h;

	}

	/**
	 * La feuille imprimée. Pour le bureau, une page de récapitulatif en tête (`getPdfSummary()`), puis
	 * une page par producteur et par point où il sert quelqu'un : une page vide partirait vers un point
	 * ou un producteur que personne n'attend, et le récapitulatif dit déjà qui ne sert rien. Le
	 * producteur imprime ses seules pages, et garde la sienne quand elle est vide : c'est ce qu'il est
	 * venu lire. La feuille que le bureau borne à un producteur (`$eProducerSelected`) est la même que
	 * la sienne, sans récapitulatif.
	 *
	 * Sur chaque page, ses rangs dans le même ordre que l'écran, et une colonne à signer à la place de
	 * la case, même pour un panier déjà émargé à l'écran. Un panier reporté y nomme sa date d'origine,
	 * qui seule explique sa quantité.
	 */
	public function getPdf(Distribution $eDistribution, \Collection $cProducer, Producer $eProducer = new Producer(), Producer $eProducerSelected = new Producer()): string {

		$cPointSheet = $eDistribution['cPointSheet'];

		// Les pages retenues se choisissent avant d'en construire aucune, chacune lisant toutes ses
		// souscriptions pour rien si elle part ensuite au rebut.
		$retained = [];

		foreach($cPointSheet as $ePoint) {

			foreach($cProducer as $producerId => $eProducerPage) {

				if($ePoint['ccSubscription'][$producerId]->notEmpty()) {
					$retained[] = [$ePoint, $producerId];
				}

			}

		}

		$eProducerAlone = $eProducer->notEmpty() ? $eProducer : $eProducerSelected;

		if($retained === [] and $eProducerAlone->notEmpty()) {
			$retained[] = [$cPointSheet->first(), $eProducerAlone['id']];
		}

		$h = \main\PdfUi::getPage();

		if($eProducerAlone->empty()) {
			$h .= $this->getPdfSummary($eDistribution, $cProducer);
		}

		$producersPrinted = [];

		// Un producteur a une page par point, et ses commandes de la boutique ne se disent que sur la première.
		foreach($retained as [$ePoint, $producerId]) {

			$eProducerPage = $cProducer[$producerId];
			$orders = in_array($producerId, $producersPrinted, TRUE) ? '' : self::getOrders(new \Collection([$eProducerPage]), TRUE);

			$h .= $this->getPdfPage($eDistribution, $ePoint, $eProducerPage, $ePoint['ccSubscription'][$producerId], $orders, $eProducer->notEmpty());

			$producersPrinted[] = $producerId;

		}

		return $h;

	}

	/**
	 * Le récapitulatif du bureau, ce que le permanencier lit avant d'ouvrir : qui tient quel poste, puis
	 * par point ce que chaque producteur sert, les paniers à remettre et les absents. Un producteur qui
	 * ne sert personne à un point s'y dit en une ligne, sans page à lui.
	 */
	protected function getPdfSummary(Distribution $eDistribution, \Collection $cProducer): string {

		$cPointSheet = $eDistribution['cPointSheet'];
		$singlePoint = ($cPointSheet->count() === 1);

		$h = '<div class="amap-sheet-pdf amap-sheet-pdf-summary">';

			$h .= $this->getPdfHead(
				$eDistribution['amap'],
				self::getDate($eDistribution),
				implode(' · ', array_merge([s("Récapitulatif")], $singlePoint ? self::getPointContext($eDistribution, $cPointSheet->first()) : []))
			);

			if($singlePoint) {
				$h .= $this->getPdfDuties($cPointSheet->first()['cDuty'], 'h3');
			}

			$h .= self::getOrders($cProducer, FALSE);

			foreach($cPointSheet as $ePoint) {

				// Une date d'un seul point le nomme dans la tête du document, comme l'écran.
				if($singlePoint) {
					$h .= '<h3>'.s("Producteurs").'</h3>';
				} else {

					$slot = DistributionUi::getPointSlotValue($eDistribution, $ePoint);

					$h .= '<h3>'.encode($ePoint['name']).'</h3>';

					if($slot !== NULL) {
						$h .= '<p>'.mb_ucfirst($slot).'</p>';
					}

					$h .= $this->getPdfDuties($ePoint['cDuty'], 'h4');

				}

				$h .= $this->getPdfSummaryPoint($ePoint, $cProducer);
				$h .= $this->getAbsents($ePoint, FALSE);

			}

			$h .= \main\PdfUi::getFooter($eDistribution['amap'], s("Feuille de distribution"));

		$h .= '</div>';

		return $h;

	}

	/**
	 * Qui tient quel poste, sous son titre. Une date de plusieurs points les range sous le titre de
	 * chaque point, d'où le niveau du titre en paramètre.
	 */
	protected function getPdfDuties(\Collection $cDuty, string $tag): string {

		if($cDuty->empty()) {
			return '';
		}

		$h = '<'.$tag.'>'.s("Permanences").'</'.$tag.'>';

		$h .= '<table class="tr-even td-vertical-align-top amap-sheet-pdf-table">';
			$h .= '<tbody>';
				foreach($cDuty as $eDuty) {
					$h .= '<tr>';
						$h .= '<td class="amap-sheet-pdf-summary-name">'.encode($eDuty['name']).'</td>';
						$h .= '<td>'.DutyUi::getDeckRowVolunteers($eDuty).'</td>';
					$h .= '</tr>';
				}
			$h .= '</tbody>';
		$h .= '</table>';

		return $h;

	}

	/** Une ligne par producteur qui sert quelqu'un à ce point, le compte des paniers, et ceux qui ne servent personne. */
	protected function getPdfSummaryPoint(\shop\Point $ePoint, \Collection $cProducer): string {

		$serving = [];
		$idle = [];

		foreach($cProducer as $producerId => $eProducer) {

			$members = $ePoint['totals'][$producerId]['members']['number'];

			if($members > 0) {
				$serving[] = [$eProducer, $members];
			} else if($eProducer['orders'] === 0) {
				$idle[] = encode($eProducer['producer']['name']);
			}

		}

		if($serving === []) {
			return '<p>'.self::getPointEmpty($cProducer).'</p>';
		}

		$h = '<table class="tr-even td-vertical-align-top amap-sheet-pdf-table">';
			$h .= '<tbody>';
				foreach($serving as [$eProducer, $members]) {
					$h .= '<tr>';
						$h .= '<td class="amap-sheet-pdf-summary-name">'.encode($eProducer['producer']['name']).'</td>';
						$h .= '<td>'.p("{value} adhérent à servir", "{value} adhérents à servir", $members).'</td>';
					$h .= '</tr>';
				}
			$h .= '</tbody>';
		$h .= '</table>';

		if($ePoint['baskets'] !== []) {
			$h .= '<p>'.self::getBasketsLine($ePoint).'</p>';
		}

		if($idle !== []) {
			$h .= '<p>'.s("Personne à servir chez {producers}.", ['producers' => SubscriptionPaymentUi::getList($idle)]).'</p>';
		}

		return $h;

	}

	/**
	 * La tête de chaque page, en bande : la marque à gauche, la structure, la date et le lieu au centre, le
	 * logo à droite. Les morceaux sont ceux de la charte (`\main\PdfUi`), la bande est rangée par
	 * `sheet.css` : une page d'adhérents garde ainsi sa hauteur pour la liste.
	 */
	protected function getPdfHead(\structure\Structure $eStructure, string $title, string $meta): string {

		$h = '<div class="amap-sheet-pdf-head">';
			$h .= \main\PdfUi::getHeader();
			$h .= \main\PdfUi::getStructure($eStructure, $title, $meta);
		$h .= '</div>';

		return $h;

	}

	/**
	 * Une page d'un producteur à un point. Chaque adhérent tient son `tbody`, que l'impression ne coupe pas
	 * d'une page à l'autre, avec un produit par ligne : le nom, le règlement et la case à signer couvrent
	 * toutes ses lignes. Une quantité de 1 est la règle et s'efface, une autre se lit d'abord.
	 */
	protected function getPdfPage(Distribution $eDistribution, \shop\Point $ePoint, Producer $eProducer, \Collection $cSubscription, string $orders, bool $forProducer): string {

		$h = '<div class="amap-sheet-pdf">';

			$h .= $this->getPdfHead(
				$eProducer['producer'],
				self::getDate($eDistribution),
				implode(' · ', array_merge([encode($eDistribution['amap']['name'])], self::getPointContext($eDistribution, $ePoint)))
			);

			if($eProducer['legalNameDistinct']) {
				$h .= '<h3>'.encode($eProducer['producer']['name']).'</h3>';
			}

			$h .= $orders;

			if($cSubscription->empty()) {
				$h .= ($orders === '') ? '<p>'.s("Aucun adhérent à servir ce jour-là.").'</p>' : '';
			} else {

				$h .= '<table class="tbody-even amap-sheet-pdf-table">';

					$h .= '<thead class="amap-sheet-pdf-thead"><tr>';
						$h .= '<th>'.s("Adhérent").'</th>';
						$h .= '<th class="amap-sheet-pdf-product">'.s("Produits").'</th>';
						$h .= '<th class="amap-sheet-pdf-quantity">'.s("Quantité").'</th>';
						$h .= '<th class="td-min-content">'.s("Règlement").'</th>';
						$h .= '<th class="amap-sheet-pdf-signature">'.s("Signature").'</th>';
					$h .= '</tr></thead>';

					foreach($cSubscription as $eSubscription) {
						$h .= $this->getPdfMember($eDistribution, $eProducer, $eSubscription, $forProducer);
					}

				$h .= '</table>';

			}

			$h .= \main\PdfUi::getFooter($eProducer['producer'], s("Feuille de distribution"));

		$h .= '</div>';

		return $h;

	}

	protected function getPdfMember(Distribution $eDistribution, Producer $eProducer, Subscription $eSubscription, bool $forProducer): string {

		$cSubscriptionLine = $eSubscription['cSubscriptionLine'];
		$rowspan = ($cSubscriptionLine->count() > 1) ? ' rowspan="'.$cSubscriptionLine->count().'"' : '';

		$h = '<tbody class="amap-sheet-pdf-member">';

			$first = TRUE;

			foreach($cSubscriptionLine as $eSubscriptionLine) {

				$h .= '<tr>';

					if($first) {
						$h .= '<td'.$rowspan.'>';
							$h .= '<b class="amap-sheet-pdf-name">'.self::getPickup($eSubscription, $forProducer).'</b>';
							$h .= self::getPickupHolder($eSubscription, $forProducer, 'div', 'util-annotation');
							foreach($eSubscription['cDistributionPostponed'] as $eDistributionPostponed) {
								$h .= '<div class="util-annotation">'.self::getPostponedFrom($eDistributionPostponed).'</div>';
							}
						$h .= '</td>';
					}

					$number = ContractProductUi::getQuantity($eSubscriptionLine['product'], $eSubscriptionLine['numberDistribution']);

					$h .= '<td>'.encode($eSubscriptionLine['product']['name']).'</td>';
					$h .= '<td class="amap-sheet-pdf-quantity">'.(($eSubscriptionLine['numberDistribution'] === 1.0) ? '<span class="color-muted">'.$number.'</span>' : '<b class="font-xl">'.$number.'</b>').'</td>';

					if($first) {
						// Le document se tient au point de distribution, sous les yeux de tous : une cagnotte
						// n'y dit aucun montant (architecture 2.3), quand la vente du jour garde le sien, que
						// le permanencier encaisse.
						$h .= '<td class="td-min-content font-sm"'.$rowspan.'>'.match($eSubscription['paymentMode']) {
							Contract::WALLET => self::getPdfWallet($eSubscription),
							Contract::SALE => self::getPdfSales($eSubscription, $forProducer),
							Contract::INVOICE, Contract::SCHEDULE => self::getPayment($eDistribution, $eProducer, $eSubscription, FALSE, ['credit' => FALSE, 'pay' => FALSE])
						}.'</td>';
						$h .= '<td class="amap-sheet-pdf-signature"'.$rowspan.'></td>';
					}

				$h .= '</tr>';

				$first = FALSE;

			}

		$h .= '</tbody>';

		return $h;

	}

	/**
	 * La feuille d'émargement du bureau, posée sur la table du point de distribution, où chaque adhérent
	 * la lit en signant : une ligne par personne qui retire (`SheetLib::fillPointsPickup()`), ses
	 * contrats du jour par leur nom, et une case à signer. Elle ne dit ni produit, ni quantité, ni
	 * règlement, que la feuille de chaque producteur garde. Une suite de pages par point de retrait, et
	 * une date où personne ne retire rien garde sa page, qui le dit.
	 */
	public function getPdfSigning(Distribution $eDistribution, \Collection $cProducer): string {

		$cPointSheet = $eDistribution['cPointSheet'];

		$cPointRetained = $cPointSheet->find(fn(\shop\Point $ePoint) => $ePoint['ccSubscriptionPickup']->notEmpty());

		if($cPointRetained->empty()) {
			$cPointRetained = new \Collection([$cPointSheet->first()]);
		}

		$h = \main\PdfUi::getPage();

		$orders = self::getOrders($cProducer, FALSE);

		foreach($cPointRetained as $ePoint) {
			$h .= $this->getPdfSigningPage($eDistribution, $ePoint, $orders);
			$orders = '';
		}

		return $h;

	}

	protected function getPdfSigningPage(Distribution $eDistribution, \shop\Point $ePoint, string $orders): string {

		$h = '<div class="amap-sheet-pdf">';

			$h .= $this->getPdfHead(
				$eDistribution['amap'],
				self::getDate($eDistribution),
				implode(' · ', array_merge([s("Feuille d'émargement")], self::getPointContext($eDistribution, $ePoint)))
			);

			$h .= $orders;

			if($ePoint['ccSubscriptionPickup']->empty()) {
				$h .= ($orders === '') ? '<p>'.s("Aucun adhérent à servir ce jour-là.").'</p>' : '';
			} else {

				$h .= '<table class="tbody-even amap-sheet-pdf-table amap-sheet-pdf-signing">';

					$h .= '<thead class="amap-sheet-pdf-thead"><tr>';
						$h .= '<th class="amap-sheet-pdf-signing-member">'.s("Adhérent").'</th>';
						$h .= '<th>'.s("Contrats").'</th>';
						$h .= '<th class="amap-sheet-pdf-signature">'.s("Signature").'</th>';
					$h .= '</tr></thead>';

					foreach($ePoint['ccSubscriptionPickup'] as $cSubscription) {
						$h .= $this->getPdfSigningMember($cSubscription);
					}

				$h .= '</table>';

			}

			$h .= \main\PdfUi::getFooter($eDistribution['amap'], s("Feuille d'émargement"));

		$h .= '</div>';

		return $h;

	}

	/**
	 * Une personne qui retire et ses contrats, un par ligne : son nom et la case à signer couvrent toutes
	 * ses lignes. Un contrat dont plusieurs paniers arrivent ce jour-là, par un report, en dit le nombre
	 * et la date d'origine. Un contrat qui porte le nom de celui d'un autre producteur se nomme avec lui.
	 */
	protected function getPdfSigningMember(\Collection $cSubscription): string {

		$eSubscriptionFirst = $cSubscription->first();
		$rowspan = ($cSubscription->count() > 1) ? ' rowspan="'.$cSubscription->count().'"' : '';

		$h = '<tbody class="amap-sheet-pdf-member">';

			$first = TRUE;

			foreach($cSubscription as $eSubscription) {

				$baskets = $eSubscription['cSubscriptionDistributionServed']->count();

				$h .= '<tr>';

					if($first) {
						$h .= '<td'.$rowspan.'>';
							$h .= '<b class="amap-sheet-pdf-name">'.self::getPickup($eSubscriptionFirst, FALSE).'</b>';
							$h .= self::getPickupHolder($eSubscriptionFirst, FALSE, 'div', 'util-annotation');
						$h .= '</td>';
					}

					$h .= '<td>';
						$h .= encode($eSubscription['contract']['name']);
						if($eSubscription['eProducerHomonym']->notEmpty()) {
							$h .= ' <span class="color-muted">· '.encode($eSubscription['eProducerHomonym']['producer']['name']).'</span>';
						}
						if($baskets > 1) {
							$h .= ' <b>×&nbsp;'.$baskets.'</b>';
						}
						foreach($eSubscription['cDistributionPostponed'] as $eDistributionPostponed) {
							$h .= '<div class="util-annotation">'.self::getPostponedFrom($eDistributionPostponed).'</div>';
						}
					$h .= '</td>';

					if($first) {
						$h .= '<td class="amap-sheet-pdf-signature"'.$rowspan.'></td>';
					}

				$h .= '</tr>';

				$first = FALSE;

			}

		$h .= '</tbody>';

		return $h;

	}

}
?>
