<?php
namespace external;

class LineUi {

	public function __construct() {

		\Asset::css('external', 'document.css');
		\Asset::css('selling', 'item.css');

	}

	/**
	 * Les lignes d'un document lu, comme les articles d'une vente, chacune avec son état (Q,
	 * `LineLib::fillStates()`) et son produit, qui se choisit dans la ligne même (F1). Ce qui retient
	 * l'import passe en tête, chaque état dans l'ordre du document. Au téléphone, chaque état a son titre, à la place
	 * de la colonne d'état du bureau.
	 */
	public function getTable(Document $eDocument): string {

		if($eDocument['cLine']->empty()) {
			return '';
		}

		$withNumber = self::hasNumber($eDocument['cLine']);

		$h = $this->getTitle($eDocument);

		$h .= '<div class="stick-xs">';
			$h .= '<table class="tr-even util-table-stack util-list-cards external-line-table">';
				$h .= $this->getHead($eDocument);
				// Rangées par état à l'ouverture, les lignes gardent ensuite leur place d'un geste à l'autre au bureau (`ExternalLine.restore()`)
				$h .= '<tbody id="external-lines" onrender="ExternalLine.restore(this)">';
					foreach(self::getGroups() as $group => $label) {

						$cLineGroup = $eDocument['cLine']->find(fn(Line $eLine) => self::getGroup($eLine) === $group);

						// Un groupe vide garde son titre, masqué : une ligne qu'une quantité saisie complète y passe sans recharger la page (`ExternalLine.arrange()`)
						$h .= '<tr class="tr-title util-table-stack-card-only'.($cLineGroup->empty() ? ' hide' : '').'" data-external-title="'.$group.'"><td colspan="6">'.$label.' '.\main\DesignUi::getCounter($cLineGroup->count()).'</td></tr>';

						foreach($cLineGroup as $eLine) {
							$h .= $this->getRow($eDocument, $eLine, $withNumber);
						}
					}
				$h .= '</tbody>';
			$h .= '</table>';
		$h .= '</div>';

		return $h;

	}

	// Les états dans l'ordre du tableau. Une quantité à saisir passe avant l'état de la ligne
	protected static function getGroups(): array {

		return [
			'error' => s("À corriger"),
			'todo' => s("À associer"),
			'quantityMissing' => s("À compléter"),
			'suggested' => s("Suggérés"),
			'done' => s("Associés"),
			'deducted' => s("Déjà importés"),
		];

	}

	public static function getGroup(Line $eLine): string {
		return $eLine['quantityMissing'] ? 'quantityMissing' : $eLine['state'];
	}

	// Les lignes d'un document importé, chacune avec le produit qu'elle a vendu, sans aucun geste
	public function getImported(Document $eDocument): string {

		$withNumber = self::hasNumber($eDocument['cLine']);

		$h = $this->getTitle($eDocument);

		$h .= '<div class="stick-xs">';
			$h .= '<table class="tr-even util-table-stack util-list-cards external-line-table">';
				$h .= $this->getHead($eDocument, FALSE);
				$h .= '<tbody>';
					foreach($eDocument['cLine'] as $eLine) {
						$h .= $this->getRowImported($eDocument, $eLine, $withNumber);
					}
				$h .= '</tbody>';
			$h .= '</table>';
		$h .= '</div>';

		return $h;

	}

	protected function getTitle(Document $eDocument): string {

		$h = \main\DesignUi::getTitle('h3', s("Articles").'  '.\main\DesignUi::getCounter($eDocument['cLine']->count()), class: 'mt-2');

		return $h;

	}

	// Le produit d'un import passé se dit tel qu'il a été choisi, même désactivé depuis
	protected function getRowImported(Document $eDocument, Line $eLine, bool $withNumber): string {

		$eProduct = $eLine['product']->notEmpty() ? $eLine['product'] : $eLine['eProductDisabled'];

		// Des frais de livraison n'ont pas de quantité : ils vont aux frais de livraison de la vente, pas à un article
		$isShipping = ($eProduct->notEmpty() and $eProduct['profile'] === \product\Product::SHIPPING);

		$quantity = $eDocument->isOrder() ? self::getOrdered($eLine) : self::getQuantity($eLine);

		$h = '<tr>';

			$h .= $this->getName($eDocument, $eLine, ($eDocument['type'] === Document::INVOICE and $isShipping === FALSE) ? self::getQuantityInvoice($quantity) : '', $withNumber);
			$h .= self::getCard([
				self::getNumber($eLine),
				($isShipping and $eDocument->isOrder() === FALSE) ? '' : $quantity,
				$eLine['free'] ? s("Sans référence de produit") : encode($eProduct->getName())
			]);

			if($eDocument['type'] !== Document::INVOICE) {
				$h .= '<td class="text-end external-line-figure util-table-stack-table-only">'.$quantity.'</td>';
			}

			if($eDocument->isOrder() === FALSE) {
				$h .= '<td class="text-end external-line-figure util-table-stack-action util-table-stack-action-text">'.self::getAmount($eDocument, $eLine).'</td>';
			}

			$h .= '<td class="external-line-product util-table-stack-table-only">';
				if($eLine['free']) {
					$h .= \Asset::icon('dash-circle').' '.s("Sans référence de produit");
				} else {
					$h .= \main\DesignUi::getVignette('span', \product\ProductUi::getVignette($eProduct, '2rem'), '<span>'.encode($eProduct->getName()).'</span>');
				}
			$h .= '</td>';

		$h .= '</tr>';

		return $h;

	}

	// Un ticket qui n'imprime aucun numéro d'article n'a pas leur colonne, qui décalerait ses libellés de l'en-tête
	protected static function hasNumber(\Collection $cLine): bool {
		return $cLine->contains(fn(Line $eLine) => $eLine['number'] !== NULL);
	}

	/**
	 * Le numéro d'une ligne de ticket a sa colonne, pour que libellé et quantité s'alignent d'une ligne à l'autre, avec ou
	 * sans numéro. `$details` suit le libellé au bureau et descend au pied de la carte au téléphone (`getDetail()`), où le
	 * numéro se lit sous le libellé (`getCard()`).
	 */
	protected function getName(Document $eDocument, Line $eLine, string $details, bool $withNumber): string {

		$label = '<span class="util-list-subject">'.encode($eLine['label']).'</span>';

		if(
			$eDocument['type'] === Document::INVOICE or
			$eDocument->isOrder() or
			$withNumber === FALSE
		) {

			$number = ($eLine['number'] === NULL) ? '' : '<span class="external-line-number util-table-stack-table-only">'.encode($eLine['number']).'</span> ';

			return '<td class="util-table-stack-parts">'.$number.$label.$details.'</td>';

		}

		$h = '<td class="util-table-stack-parts">';
			$h .= '<div class="external-line-ticket util-table-stack-parts">';
				$h .= '<span class="external-line-number util-table-stack-table-only">'.(($eLine['number'] === NULL) ? '' : encode($eLine['number'])).'</span>';
				$h .= '<span class="util-table-stack-parts">'.$label.$details.'</span>';
			$h .= '</div>';
		$h .= '</td>';

		return $h;

	}

	// Une ligne sous le libellé au bureau, au pied de la carte au téléphone, sous le champ du produit dont elle parle
	protected static function getDetail(string $content, string $tone = 'muted'): string {

		return '<span class="'.match($tone) {
			'muted' => 'external-line-detail',
			'text' => 'external-line-reason',
			'danger' => 'external-line-reason external-line-blocked',
		}.' util-table-stack-below">'.$content.'</span>';

	}

	/**
	 * Ce que la carte du téléphone écrit sous le libellé, sur une ligne, à la place des colonnes du bureau : le numéro, la
	 * quantité et le produit d'une ligne faite.
	 *
	 * @param string[] $values du HTML, les valeurs vides écartées
	 */
	protected static function getCard(array $values, string $class = ''): string {
		return '<td class="util-table-stack-card-only util-table-stack-muted'.($class === '' ? '' : ' '.$class).'">'.implode(' · ', array_filter($values, fn(string $value) => $value !== '')).'</td>';
	}

	protected static function getNumber(Line $eLine): string {
		return ($eLine['number'] === NULL) ? '' : s("n°{value}", encode($eLine['number']));
	}

	// Les colonnes du tableau, pour qu'on ne prenne pas le produit pour un texte du ticket
	protected function getHead(Document $eDocument, bool $editable = TRUE): string {

		$h = '<thead>';
			$h .= '<tr>';
				$h .= '<th>'.match($eDocument['type']) {
					Document::INVOICE => s("Sur la facture"),
					Document::BALANCE, Document::RECEIPT => s("Sur le ticket"),
					Document::ORDER => $eDocument->isSheet() ? s("Sur la feuille") : s("Sur la commande"),
					Document::OTHER => s("Sur le document"),
				}.'</th>';
				if($eDocument['type'] !== Document::INVOICE) {
					$h .= '<th class="text-end util-table-stack-table-only">'.s("Quantité").'</th>';
				}
				if($eDocument->isOrder() === FALSE) {
					$h .= '<th class="text-end">'.s("Montant");
						if($eDocument['taxes'] === Document::EXCLUDING) {
							$h .= ' <span class="util-annotation">'.s("HT").'</span>';
						}
					$h .= '</th>';
				}
				if($editable and $eDocument->isOrder()) {
					$h .= '<th class="text-end">'.\selling\ItemUi::p('unitPrice')->label.'</th>';
				}
				$h .= '<th>'.s("Produit").'</th>';
				if($editable) {
					$h .= '<th>'.s("État").'</th>';
				}
				if($editable) {
					$h .= '<th></th>';
				}
			$h .= '</tr>';
		$h .= '</thead>';

		return $h;

	}

	/**
	 * Une ligne, dans l'ordre d'un article de vente : son libellé et ce qui la retient, sa quantité, son
	 * montant, son produit, qui se choisit dans la ligne (F1), son état, puis la roue qui ouvre sa
	 * correction (c2). Au téléphone, la carte ouvre cette correction et une ligne faite n'est que du texte. Le document
	 * imprimé hors taxes se lit hors taxes, avec le prix unitaire et le taux (R-45).
	 */
	protected function getRow(Document $eDocument, Line $eLine, bool $withNumber): string {

		if($eDocument->isOrder()) {
			return $this->getRowOrder($eDocument, $eLine);
		}

		$invoice = ($eDocument['type'] === Document::INVOICE);
		$details = '';

		// Une suggestion s'importe sans confirmation (`ImportLib::prepare()`) : la ligne suggérée part aux frais
		// de livraison comme la ligne associée, sans la quantité qu'une ligne d'article porterait
		$eProductShown = self::getProductShown($eLine);
		$isShipping = ($eProductShown->notEmpty() and $eProductShown['profile'] === \product\Product::SHIPPING);

		$quantityDoubt = $this->getFigureDoubt($eLine, 'quantity');

		$quantity = $quantityDoubt.match($eDocument['taxes']) {
			Document::EXCLUDING => self::getQuantityExcludingVat($eLine),
			Document::INCLUDING => self::getQuantityRead($eLine),
		};

		if($invoice and $isShipping === FALSE) {
			$details .= self::getQuantityInvoice(($quantityDoubt === '') ? $quantity : '<span class="external-line-figure">'.$quantity.'</span>');
		}

		if($eLine['vatUnprinted'] === FALSE and $eLine['rateApparent'] !== NULL) {
			$details .= self::getRateApparent($eLine);
		}

		if($eLine['unitIncompatible']) {
			$details .= self::getDetail(self::getIncompatible($eLine, $eLine['product']), 'danger');
		}

		if(self::isUnitDoubt($eLine)) {
			$details .= self::getDetail(self::getUnitDoubt($eLine), 'text');
		}

		if(self::isPriceDoubt($eLine)) {
			$details .= self::getDetail(self::getPriceDoubt($eLine), 'text');
		}

		if(array_key_exists('number', $eLine['figures'])) {
			$details .= self::getDetail($this->getFigureDoubt($eLine, 'number').s("Numéro lu après le {value}", $eLine['figures']['number']['previous']));
		}

		if($isShipping) {
			$details .= self::getDetail(s("Ajouté aux frais de livraison de la vente."));
		}

		if($eLine['eProductDisabled']->notEmpty()) {
			$details .= self::getDetail(s("{value}, associé jusqu'ici, est désactivé.", encode($eLine['eProductDisabled']->getName())));
		} else if($eLine['eProductIncompatible']->notEmpty()) {
			$details .= self::getDetail(self::getIncompatible($eLine, $eLine['eProductIncompatible']));
		}

		$h = $this->openRow($eLine);

			$h .= $this->getName($eDocument, $eLine, $details, $withNumber);
			$h .= self::getCard([
				self::getNumber($eLine),
				$isShipping ? '' : $quantity,
				self::isFieldInCard($eLine) ? '' : self::getProductDone($eLine)
			], $invoice ? 'util-table-stack-block' : '');

			if($invoice === FALSE) {
				$h .= '<td class="text-end external-line-figure util-table-stack-table-only">'.$quantityDoubt.self::getQuantityRead($eLine).'</td>';
			}

			$h .= '<td class="text-end external-line-figure util-table-stack-action util-table-stack-action-text">'.$this->getFigureDoubt($eLine, 'amount').self::getAmount($eDocument, $eLine).'</td>';

			// Le détail d'une ligne de facture, prix unitaire et taux, prend sa rangée au téléphone, et le champ la sienne
			$h .= self::openProduct($eLine, $invoice ? 'util-table-stack-block' : 'util-table-stack-field').$this->getProductField($eLine).'</td>';

			$h .= $this->getState($eLine, $isShipping);
			$h .= $this->getGestures($eLine);

		$h .= '</tr>';

		return $h;

	}

	protected function getRowOrder(Document $eDocument, Line $eLine): string {
		return $this->openRow($eLine).$this->getRowOrderCells($eDocument, $eLine).'</tr>';
	}

	// Une réponse remplace les cellules du rang, le navigateur ne lisant pas un <tr> hors de son tableau
	public function getRowOrderCells(Document $eDocument, Line $eLine): string {

		$ordered = self::getOrdered($eLine);
		$details = '';
		$quantityDoubt = '';

		if(self::isUnitDoubt($eLine)) {
			$quantityDoubt = $this->getFigureDoubt($eLine, 'quantity');
			$details .= self::getDetail(self::getUnitDoubt($eLine), 'text');
		}

		if($eLine['vatUnprinted'] === FALSE and $eLine['rateApparent'] !== NULL) {
			$details .= self::getRateApparent($eLine);
		}

		$packaging = ($eLine['packaging'] !== NULL and $eLine->isContentPrinted() === FALSE) ?
			s("Poids d'une pièce {value}", \product\UnitUi::getValue($eLine['packaging'], $eLine['unit'], TRUE)) :
			'';

		$isFieldInCard = self::isFieldInCard($eLine);

		$h = $this->getName($eDocument, $eLine, $details, FALSE);
		$h .= self::getCard([
			self::getNumber($eLine),
			$quantityDoubt.$ordered,
			$isFieldInCard ? '' : $packaging,
			$isFieldInCard ? '' : self::getProductDone($eLine)
		]);

		$h .= '<td class="text-end external-line-figure util-table-stack-table-only">'.$quantityDoubt.$ordered.'</td>';

		// À la place du montant d'un ticket, sur la première rangée de la carte au téléphone
		$h .= '<td class="text-end external-line-figure util-table-stack-action util-table-stack-action-text">'.self::getUnitPrice($eLine).'</td>';

		// Le champ d'une ligne sans produit dit une phrase, qui prend sa rangée
		$h .= self::openProduct($eLine, $eLine['free'] ? 'util-table-stack-block' : 'util-table-stack-field');
			$h .= $this->getProductField($eLine);
			if($packaging !== '') {
				$h .= '<span class="external-line-detail">'.$packaging.'</span>';
			}
		$h .= '</td>';

		$h .= $this->getState($eLine, FALSE);
		$h .= $this->getGestures($eLine);

		return $h;

	}

	/**
	 * Le prix unitaire d'une ligne de commande. Au téléphone, où la colonne n'a plus d'intitulé, il dit son unité, que la
	 * quantité imprimée dans un conditionnement nomme elle-même (`getOrdered()`).
	 */
	protected static function getUnitPrice(Line $eLine): string {

		if($eLine['unitPriceShown'] === NULL) {
			return '-';
		}

		$h = \util\TextUi::money($eLine['unitPriceShown']);

		if($eLine['unitPriceTaxes'] !== NULL) {
			$h .= ' <span class="util-annotation">'.\selling\SaleUi::p('taxes')->values[$eLine['unitPriceTaxes']].'</span>';
		}

		if($eLine['unitPrinted'] === NULL and $eLine['packaging'] === NULL) {
			$h .= '<span class="util-annotation util-table-stack-card-only">'.\product\UnitUi::getBy($eLine['unit'], short: TRUE).'</span>';
		}

		return $h;

	}

	protected function openRow(Line $eLine): string {
		return '<tr class="external-line'.(self::getUrlUpdate($eLine) === NULL ? '' : ' util-table-row-open').'" data-external-row="'.$eLine['id'].'" data-external-group="'.self::getGroup($eLine).'">';
	}

	// La cellule du champ de produit, que la carte ne montre que sur une ligne où il se remplit
	protected static function openProduct(Line $eLine, string $class): string {
		return '<td class="external-line-product '.(self::isFieldInCard($eLine) ? $class : 'util-table-stack-table-only').'">';
	}

	/**
	 * Une ligne faite n'a pas de champ sur sa carte : elle s'ouvre, et son produit se change dans sa correction
	 * (`update()`). Une ligne qui n'en a pas, d'une feuille importée par adhérent ou d'une commande sans montant, le garde.
	 */
	protected static function isFieldInCard(Line $eLine): bool {

		return (
			in_array(self::getGroup($eLine), ['error', 'todo', 'quantityMissing'], TRUE) or
			$eLine->acceptUpdateLine() === FALSE
		);

	}

	// Le produit de la ligne, ou celui qu'on lui suggère
	protected static function getProductShown(Line $eLine): \product\Product {
		return ($eLine['state'] === 'suggested') ? $eLine['eProductSuggested'] : $eLine['product'];
	}

	// Le produit d'une ligne faite, écrit sur sa carte. Une ligne déjà importée n'en a pas
	protected static function getProductDone(Line $eLine): string {

		if($eLine['free']) {
			return s("Sans référence de produit");
		}

		$eProduct = self::getProductShown($eLine);

		return $eProduct->empty() ? '' : encode(self::getProductText($eProduct));

	}

	/**
	 * Où se corrige une ligne : son formulaire ou, sur une feuille importée par adhérent, la saisie de la TVA d'une ligne
	 * sans produit (`Line::acceptUpdateVat()`). NULL sur une ligne qui n'a ni l'un ni l'autre.
	 */
	protected static function getUrlUpdate(Line $eLine): ?string {

		if($eLine->acceptUpdateLine()) {
			return DocumentUi::route('/external/line:update', $eLine);
		} else if($eLine->acceptUpdateVat()) {
			return DocumentUi::route('/external/line:updateVat', $eLine);
		}

		return NULL;

	}

	/**
	 * Les gestes d'une ligne : la roue au bureau ; au téléphone, le crayon qui ouvre la carte et « Sans produit » au
	 * glissé.
	 */
	protected function getGestures(Line $eLine): string {

		$urlUpdate = self::getUrlUpdate($eLine);

		$h = '';

		if($urlUpdate !== NULL) {
			$h .= '<td class="util-table-stack-action util-table-stack-card-only"><a href="'.$urlUpdate.'">'.\Asset::icon('pencil').'</a></td>';
		}

		$h .= \main\DesignUi::getListSwipe($eLine->acceptUpdateFree() ?
			\main\DesignUi::getListSwipeAction('slash-circle', s("Sans produit"), 'secondary', 'data-external-free="'.$eLine['id'].'"') :
			'');

		// La dernière, pour garder au bureau la marge du bord du tableau
		$h .= '<td class="td-min-content util-table-stack-table-only">'.$this->getGear($eLine, $urlUpdate).'</td>';

		return $h;

	}

	// Sur une feuille importée par adhérent, la roue d'une ligne n'ouvre que l'article sans produit
	// (`Line::acceptUpdateFree()`) et, une fois sans produit, la saisie de sa TVA (`acceptUpdateVat()`)
	protected function getGear(Line $eLine, ?string $urlUpdate): string {

		$items = [];
		$update = '';

		if($urlUpdate !== NULL) {
			$update .= '<a href="'.$urlUpdate.'" class="dropdown-item">'.s("Modifier la ligne").'</a>';
		}

		if($eLine->acceptUpdateFree()) {
			$update .= '<a data-external-free="'.$eLine['id'].'" class="dropdown-item">'.s("En faire un article sans référence de produit").'</a>';
		}

		if($update !== '') {
			$items[] = $update;
		}

		if($eLine->acceptDelete()) {
			$items[] = '<a data-ajax="'.DocumentUi::route('/external/line:doDelete').'" post-id="'.$eLine['id'].'" data-confirm="'.s("Supprimer la ligne {value} ?", encode($eLine['label'])).'" class="dropdown-item">'.s("Supprimer la ligne").'</a>';
		}

		if($items === []) {
			return '';
		}

		return \main\DesignUi::getGear(implode('<div class="dropdown-divider"></div>', $items), class: 'btn-sm');

	}

	/**
	 * La pastille de l'état d'une ligne, et sous « À corriger » le geste qui lève chacune de ses erreurs
	 * (`LineLib::fillStates()`). La carte du téléphone a le titre du groupe à la place de la pastille, et garde du geste
	 * ce que ni le motif au-dessus ni le champ ne disent.
	 */
	protected function getState(Line $eLine, bool $isShipping): string {

		$badge = match(self::getGroup($eLine)) {
			'error' => '<span class="badge badge-danger util-table-stack-table-only">'.s("À corriger").'</span>',
			'todo' => '<span class="badge badge-info util-table-stack-table-only">'.s("À associer").'</span>',
			'quantityMissing' => '<span class="badge badge-info util-table-stack-table-only">'.s("À compléter").'</span>',
			'suggested' => '<span class="badge external-state-suggested util-table-stack-table-only">'.s("Suggéré").'</span>',
			'done' => '<span class="badge badge-success util-table-stack-table-only">'.s("Associé").'</span>',
			'deducted' => '<span class="badge badge-neutral util-table-stack-table-only">'.s("Déjà importé").'</span>',
		};

		$vat = $this->getVatGesture($eLine, $isShipping);

		$h = '<td class="'.($vat === '' ? 'util-table-stack-table-only' : 'util-table-stack-below').'">';

			$h .= $badge;

			if($vat !== '') {
				$h .= '<div class="util-annotation color-danger-on-light">'.$vat.'</div>';
			}

			if(self::getGroup($eLine) === 'error' and $eLine['unitIncompatible']) {
				$h .= '<div class="util-annotation color-danger-on-light util-table-stack-table-only">'.s("Modifiez la ligne ou associez un autre produit.").'</div>';
			}

		$h .= '</td>';

		return $h;

	}

	// Le geste qui lève l'erreur de TVA d'une ligne, vide hors de l'état `error`
	protected function getVatGesture(Line $eLine, bool $isShipping): string {

		if(self::getGroup($eLine) !== 'error') {
			return '';
		}

		if($eLine['vatUnprinted']) {

			// Une ligne de livraison n'a pas de TVA quand la structure n'a pas choisi de TVA de livraison, la seule
			// que lui donne son produit (`DocumentLib::getVat()`), et un autre produit la sortirait des frais de
			// livraison : elle n'a, comme une ligne de commande, que sa TVA à saisir.
			return ($eLine->isOrder() or $isShipping) ?
				s("Modifiez la ligne et saisissez sa TVA.") :
				s("Associez un produit avec un taux de TVA ou modifiez la ligne et saisissez sa TVA.");

		}

		return $eLine['rateUnknown'] ? s("Modifiez la ligne et corrigez sa TVA.") : '';

	}

	protected static function getRateApparent(Line $eLine): string {

		return self::getDetail(s("La TVA lue, {amount}, correspond à {rate} % : aucun de vos taux ne s'en approche.", [
			'amount' => \util\TextUi::money($eLine['vatAmount']),
			'rate' => \util\TextUi::number($eLine['rateApparent'], 1)
		]), 'danger');

	}

	public static function getOrdered(Line $eLine): string {

		if($eLine['quantity'] === NULL) {
			return encode($eLine['unitPrinted']);
		}

		if($eLine['unitPrinted'] === NULL) {

			$quantity = \util\TextUi::number($eLine['quantity'], NULL);

			return ($eLine['packaging'] === NULL and $eLine['unit']->notEmpty()) ? $quantity.' '.encode($eLine['unit']['short']) : $quantity;

		}

		return s("{quantity} × {unit}", [
			'quantity' => \util\TextUi::number($eLine['quantity'], NULL),
			'unit' => encode($eLine['unitPrinted'])
		]);

	}

	public function getSaleOrder(Document $eDocument, \selling\Sale $eSaleOrder, \Collection $cLine): string {

		if($eSaleOrder['cItem']->empty()) {
			return '';
		}

		// Au téléphone, sans intitulé de colonne, le titre dit une fois les taxes de chaque prix
		$h = \main\DesignUi::getTitle('h3', s("Vente").' <span class="util-annotation hide-md-up">'.$eSaleOrder->getTaxes().'</span>', $eDocument->acceptUpdatePricing() ? $this->getPricing($eDocument) : '', 'mt-2');

		$h .= '<div class="stick-xs">';
			$h .= $this->getSaleOrderTable($eSaleOrder, $cLine);
		$h .= '</div>';

		return $h;

	}

	protected function getPricing(Document $eDocument): string {

		$form = new \util\FormUi();

		$h = $form->openAjax(DocumentUi::route('/external/document:doUpdatePricing'));
			$h .= $form->hidden('id', $eDocument);
			$h .= $form->dynamicField($eDocument, 'pricing', function(\PropertyDescriber $d) {
				$d->attributes['onchange'] = 'this.form.requestSubmit()';
			});
		$h .= $form->close();

		return $h;

	}

	public function getSaleOrderTable(\selling\Sale $eSaleOrder, \Collection $cLine): string {

		$h = '<table id="external-order-table" class="tbody-even util-table-stack util-list-cards item-item-wrapper external-order-table">';
			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th><span class="hide-xs-down">'.\selling\ItemUi::p('name')->label.'</span></th>';
					$h .= '<th class="text-end">'.s("Quantité").'</th>';
					$h .= '<th class="text-end">'.\selling\ItemUi::p('unitPrice')->label.' <span class="util-annotation">'.$eSaleOrder->getTaxes().'</span></th>';
					$h .= '<th class="text-end">'.\selling\ItemUi::p('price')->label.' <span class="util-annotation">'.$eSaleOrder->getTaxes().'</span></th>';
					if($eSaleOrder['hasVat']) {
						$h .= '<th class="item-item-vat text-center util-table-stack-table-only">'.s("TVA").'</th>';
					}
				$h .= '</tr>';
			$h .= '</thead>';
			foreach($eSaleOrder['cItem'] as $lineId => $eItem) {
				$h .= '<tbody id="external-order-item-'.$lineId.'">';
					$h .= $this->getSaleOrderItem($eSaleOrder, $cLine->find(fn(Line $eLine) => $eLine['id'] === $lineId)->first(), $eItem);
				$h .= '</tbody>';
			}
		$h .= '</table>';

		return $h;

	}

	public function getSaleOrderItem(\selling\Sale $eSaleOrder, Line $eLine, \selling\Item $eItem): string {

		$number = ($eItem['packaging'] === NULL or $eItem['number'] === NULL) ? $eItem['number'] : $eItem['number'] * $eItem['packaging'];

		$details = [];

		if($eSaleOrder['discountPercent'] > 0 and $eItem->isInDiscountBase() === FALSE) {
			$details[] = s("Pas de remise");
		}

		if($eItem['priceGap'] !== 0.0) {
			$details[] = s("Montant lu {value}", \util\TextUi::money($eItem['priceRead']));
		}

		if($eItem['isPriceCatalog']) {
			$details[] = s("Prix du catalogue");
		} else if($eItem['unitPriceCatalog'] !== NULL) {
			$details[] = s("Catalogue {value}", \util\TextUi::money($eItem['unitPriceCatalog']));
		}

		// Sous le nom et non dans le champ de quantité, qui ne tient pas une marque de plus au téléphone
		if(self::isUnitDoubt($eLine)) {
			$details[] = $this->getDoubt().'&nbsp;'.s("Quantité à vérifier");
		}

		$form = new \util\FormUi();

		$h = '<tr>';
			$h .= '<td class="util-list-subject">';
				$h .= encode($eItem['product']->empty() ? $eItem['name'] : $eItem['product']->getName());
				if($details) {
					$h .= '<div class="item-item-product-description">'.implode(' | ', $details).'</div>';
				}
			$h .= '</td>';

			$field = $form->dynamicField($eLine, 'quantitySale', function(\PropertyDescriber $d) use($eItem, $number) {
				$d->default = fn() => $number;
				$d->unit = $eItem['unit']->empty() ? NULL : \product\UnitUi::getSingular($eItem['unit'], short: TRUE);
				$d->attributes['onchange'] = 'this.form.requestSubmit()';
			});

			$h .= '<td class="item-item-number text-end util-table-stack-field">';
				$h .= self::getFieldLabel($form, s("Quantité"));
				$h .= $form->openAjax(DocumentUi::route('/external/line:doUpdateQuantity'));
					$h .= $form->hidden('id', $eLine);
					$h .= $field;
				$h .= $form->close();
			$h .= '</td>';

			$field = $form->dynamicField($eLine, 'unitPrice', function(\PropertyDescriber $d) use($eItem) {
				$d->default = fn() => $eItem['unitPrice'];
				$d->unit = s("€").\product\UnitUi::getBy($eItem['unit'], short: TRUE);
				$d->attributes['onchange'] = 'this.form.requestSubmit()';
			});

			$h .= '<td class="item-item-unit-price text-end util-table-stack-field">';
				$h .= self::getFieldLabel($form, \selling\ItemUi::p('unitPrice')->label);
				if($eItem['unitPriceInitial'] !== NULL) {
					$h .= new \product\PriceUi()->priceWithoutDiscount($eItem['unitPriceInitial']);
				}
				$h .= $form->openAjax(DocumentUi::route('/external/line:doUpdatePrice'));
					$h .= $form->hidden('id', $eLine);
					$h .= $field;
				$h .= $form->close();
			$h .= '</td>';
			$h .= '<td class="item-item-price text-end util-table-stack-action util-table-stack-action-text">'.(($eItem['price'] === NULL) ? '?' : \util\TextUi::money($eItem['price'])).'</td>';
			if($eSaleOrder['hasVat']) {
				$h .= '<td class="item-item-vat text-center util-table-stack-table-only">'.(($eItem['vatRate'] === NULL) ? '?' : s('{value} %', \util\TextUi::number($eItem['vatRate'], NULL))).'</td>';
			}
		$h .= '</tr>';

		return $h;

	}

	// Au téléphone, chaque champ dit ce qu'il attend juste au-dessus de lui (décidé le 2026-12-26). Le bureau a ses têtes de colonne
	protected static function getFieldLabel(\util\FormUi $form, string $label): string {
		return '<label for="'.$form->getLastFieldId().'" class="form-control-label util-table-stack-card-only">'.$label.'</label>';
	}

	/**
	 * Le produit de la ligne, ou celui qu'on lui suggère, dans un champ qui associe dès qu'on y choisit
	 * un produit (`ExternalLine`, `document.js`). Le champ vidé fait de la ligne un article sans produit,
	 * ce qu'il dit en attente de saisie.
	 */
	protected function getProductField(Line $eLine): string {

		$eProduct = self::getProductShown($eLine);

		return new \util\FormUi()->dynamicField($eLine, 'product', function(\PropertyDescriber $d) use($eLine, $eProduct) {

			$this->fillProduct($d, $eLine, $eProduct);

			$d->name = 'product-'.$eLine['id'];

			$d->attributes['data-external-line'] = $eLine['id'];
			$d->attributes['data-product'] = $eProduct->empty() ? '' : $eProduct['id'];
			$d->attributes['data-url'] = DocumentUi::route('/external/line:doAssociate');

		});

	}

	protected function fillProduct(\PropertyDescriber $d, Line $eLine, \product\Product $eProduct): void {

		$d->autocompleteDefault = $eProduct;

		if($eProduct->notEmpty()) {
			$d->prepend = \product\ProductUi::getVignette($eProduct, '1.5rem');
		}

		if($eLine['free']) {
			$d->placeholder = s("Article sans référence de produit");
		}

	}

	// Le nom d'un produit et son unité, pour qu'une ligne en kilos ne se lise pas comme une ligne en pièces
	public static function getProductText(\product\Product $eProduct): string {

		$unit = \product\UnitUi::getSingular($eProduct['unit'], noWrap: FALSE);

		return ($unit === '') ? $eProduct->getName() : s("{product} ({unit})", ['product' => $eProduct->getName(), 'unit' => $unit]);

	}

	/**
	 * Les résultats de la recherche de produit d'une ligne, chacun avec son unité une fois choisi, puis les produits que
	 * leur unité écarte, visibles sans pouvoir être choisis.
	 */
	public static function getAutocompleteResults(\Collection $cProduct, \Collection $cProductOtherUnit): array {

		$results = [];

		foreach($cProduct as $eProduct) {
			$results[] = ['itemText' => self::getProductText($eProduct)] + \product\ProductUi::getAutocomplete($eProduct);
		}

		if($cProductOtherUnit->notEmpty()) {

			$results[] = \product\ProductUi::getAutocompleteTitle(s("Produits dont l'unité ne correspond pas à cette ligne"));

			foreach($cProductOtherUnit as $eProduct) {
				$results[] = ['type' => 'disabled'] + \product\ProductUi::getAutocomplete($eProduct);
			}

		}

		return $results;

	}

	/**
	 * Le libellé d'une ligne créée depuis la ventilation de TVA d'un document qui n'imprime aucun article,
	 * repris tel quel comme nom de l'article de la vente importée.
	 */
	// Le taux ne se nomme que pour distinguer plusieurs « Divers » du même document
	public function getLabelRemainder(?float $rate): string {

		if($rate === NULL) {
			return s("Divers");
		}

		return s("Divers à {value} %", \util\TextUi::number($rate, NULL));

	}

	/**
	 * Le libellé d'une ligne que le document imprime sans libellé, une balance pouvant vendre sous un numéro seul.
	 */
	public function getLabelEmpty(): string {
		return s("Article sans libellé");
	}

	/**
	 * Le « ! » orange d'un chiffre dont la lecture fait douter (`LineLib::fillStates()`, `figures`). Il se
	 * pose devant le chiffre, sans retour à la ligne avant lui : les chiffres d'une colonne alignée à
	 * droite restent alignés, et la marque ne se détache pas de son chiffre dans la colonne étroite du
	 * téléphone. Le numéro, dont la colonne ne laisse pas de place à la marque, la porte sur une ligne
	 * sous le libellé. Vide quand le chiffre n'est pas en doute.
	 */
	protected function getFigureDoubt(Line $eLine, string $figure): string {

		if(array_key_exists($figure, $eLine['figures']) === FALSE) {
			return '';
		}

		return $this->getDoubt().'&nbsp;';

	}

	public function getDoubt(): string {
		return '<span class="color-warning">'.\Asset::icon('exclamation-triangle-fill').'</span>';
	}

	// Une facture n'a pas de colonne de quantité : elle l'écrit sous le libellé au bureau, et comme les autres documents au téléphone (`getCard()`)
	protected static function getQuantityInvoice(string $quantity): string {
		return '<span class="external-line-detail util-table-stack-table-only">'.$quantity.'</span>';
	}

	public static function getAmount(Document $eDocument, Line $eLine): string {

		return \util\TextUi::money(match($eDocument['taxes']) {
			Document::EXCLUDING => $eLine['amountExcludingVat'],
			Document::INCLUDING => $eLine['amountIncludingVat'],
		});

	}

	/**
	 * La quantité dans l'unité de la ligne, ou dans l'unité imprimée quand le document en porte une
	 * qu'aucune unité de la structure ne reconnaît (R-55b).
	 */
	public static function getQuantity(Line $eLine): string {

		if($eLine['quantity'] === NULL) {
			return '';
		}

		$eUnit = $eLine['unit'];

		if($eUnit->notEmpty()) {
			return \util\TextUi::number($eLine['quantity'], ($eUnit['type'] === \product\Unit::INTEGER) ? NULL : 3).' '.encode($eUnit['short']);
		}

		$quantity = \util\TextUi::number($eLine['quantity'], NULL);

		if($eLine['unitPrinted'] === NULL) {
			return $quantity;
		}

		return $quantity.' '.encode($eLine['unitPrinted']);

	}

	/**
	 * La quantité d'une ligne de document, ou le nombre de passages sur la balance quand le prix du
	 * produit ne dit pas que ce sont ses pièces (`LineLib::fillStates()`, `figures`, décidé le
	 * 2026-11-04). Une ligne à 0 passage garde son chiffre seul, comme l'a voulu le même arbitrage.
	 */
	protected static function getQuantityRead(Line $eLine): string {

		if(
			array_key_exists('quantity', $eLine['figures']) and
			$eLine['figures']['quantity']['doubt'] === 'passages' and
			$eLine['quantity'] > 0.0
		) {
			return p("{value} passage", "{value} passages", $eLine['quantity'], ['value' => \util\TextUi::number($eLine['quantity'], NULL)]);
		}

		return self::getQuantity($eLine);

	}

	/**
	 * « 1 × 140,00 € HT · TVA 20 % », comme une facture imprime sa ligne. Le taux n'est dit que s'il
	 * désigne un taux de la structure ; sinon la raison de la ligne en erreur le cite.
	 */
	public static function getQuantityExcludingVat(Line $eLine): string {

		$h = self::getQuantityRead($eLine);

		if($eLine['unitPriceExcludingVat'] !== NULL) {
			$h .= ' × '.s("{value} HT", \util\TextUi::money($eLine['unitPriceExcludingVat']));
		}

		if($eLine['rate'] !== NULL) {
			$h .= ' · '.s("TVA {value} %", \util\TextUi::number($eLine['rate'], NULL));
		}

		return $h;

	}

	/**
	 * Le produit d'une ligne qui ne se vend pas dans son unité (R-16) : celui qu'elle porte encore, ou
	 * celui que sa correspondance retenait et qu'elle a dû écarter. L'unité se dit par le nom que la
	 * structure lui donne, faute de forme « à la botte » dans `UnitUi`.
	 */
	public static function getIncompatible(Line $eLine, \product\Product $eProduct): string {

		$arguments = ['product' => encode($eProduct->getName())];

		if($eProduct['unit']->empty()) {
			return s("Le produit {product}, associé jusqu'ici, est vendu sans unité.", $arguments);
		}

		return s("Le produit {product}, associé jusqu'ici, est vendu par {unit}.", $arguments + [
			'unit' => \product\UnitUi::getSingular($eProduct['unit'])
		]);

	}

	// Le doute de `LineLib::getFigureUnit()`, seul des doutes de quantité que dit une ligne de commande
	protected static function isUnitDoubt(Line $eLine): bool {

		return (
			array_key_exists('quantity', $eLine['figures']) and
			$eLine['figures']['quantity']['doubt'] === 'unit'
		);

	}

	/**
	 * La quantité qu'une ligne vendrait dans un produit qui se compte en nombre entier, ou l'unité de
	 * poids ou de volume qu'elle imprime, et le geste qui la corrige : la quantité vendue d'une commande
	 * se saisit dans « Vente », celle d'un ticket dans la ligne.
	 */
	protected static function getUnitDoubt(Line $eLine): string {

		$figure = $eLine['figures']['quantity'];

		$arguments = [
			'product' => encode($figure['product']->getName()),
			'unit' => \product\UnitUi::getSingular($figure['product']['unit'])
		];

		if($figure['number'] === NULL) {
			$h = s("Le produit {product} est vendu par {unit} et la quantité lue est en {unitLine}.", $arguments + [
				'unitLine' => encode($eLine['unit']['short'])
			]);
		} else {
			$h = s("Le produit {product} est vendu par {unit}, et {quantity} n'est pas un nombre entier.", $arguments + [
				'quantity' => \util\TextUi::number($figure['number'], NULL)
			]);
		}

		$h .= ' '.($eLine->isOrder() ?
			s("Saisissez la quantité vendue ou associez un autre produit.") :
			s("Modifiez la ligne ou associez un autre produit."));

		return $h;

	}

	protected static function isPriceDoubt(Line $eLine): bool {

		return (
			array_key_exists('quantity', $eLine['figures']) and
			$eLine['figures']['quantity']['doubt'] === 'price'
		);

	}

	/**
	 * Le prix unitaire que donnent la quantité et le montant lus, loin du prix habituel du produit associé
	 * ou du numéro (`LineLib::isPriceUnusual()`, `by`), et le geste qui corrige la ligne : la quantité et le montant se
	 * relisent sur le ticket, et une ligne associée par la mémoire des correspondances peut avoir pris le
	 * produit de l'article voisin.
	 */
	protected static function getPriceDoubt(Line $eLine): string {

		$figure = $eLine['figures']['quantity'];

		// Le prix se lit dans l'unité de la quantité lue, à défaut dans celle du produit associé
		$eUnit = $eLine['unit']->notEmpty() ? $eLine['unit'] : ($eLine['product']->notEmpty() ? $eLine['product']['unit'] : new \product\Unit());

		$arguments = [
			'price' => \util\TextUi::money($figure['price']).\product\UnitUi::getBy($eUnit),
			'usual' => \util\TextUi::money($figure['usual']).\product\UnitUi::getBy($eUnit),
		];

		if($figure['by'] === 'product') {
			return s("La ligne lue donne un prix de {price}, quand le prix habituel de {product} est {usual}.", $arguments + ['product' => encode($eLine['product']->getName())]).' '.
				s("Vérifiez la quantité et le montant sur le ticket, ou associez un autre produit.");
		}

		return s("La ligne lue donne un prix de {price}, quand le prix habituel de l'article {number} est {usual}.", $arguments + ['number' => encode($eLine['number'])]).' '.
			($eLine['product']->notEmpty() ?
				s("Vérifiez la quantité et le montant sur le ticket, ou associez un autre produit.") :
				s("Vérifiez la quantité et le montant sur le ticket."));

	}

	/**
	 * c2 vide, ouvert par « Ajouter un article » (R-08) : la ligne se range après celles du ticket.
	 */
	public function create(Line $eLine): \Panel {

		$form = new \util\FormUi();

		$h = $form->hidden('structure', \structure\Structure::getConnected()['id']);
		$h .= $form->hidden('document', $eLine['document']);

		// L'article qui comble l'écart au total naît comme ceux que la lecture ajoute elle-même : nommé « Divers », sans produit
		if($eLine['remainder']) {
			$eLine['label'] = $this->getLabelRemainder(NULL);
			$h .= $form->hidden('free', TRUE);
		}

		$h .= $this->getFields($form, $eLine);

		$h .= $form->group(content: $form->submit(s("Ajouter l'article")));

		return new \Panel(
			id: 'panel-line-create',
			title: s("Ajouter un article au ticket"),
			dialogOpen: $form->openAjax('/external/line:doCreate', ['class' => 'panel-dialog']),
			dialogClose: $form->close(),
			body: $h
		);

	}

	/**
	 * c2 : la ligne telle que la balance l'a imprimée, corrigée à la main (R-33), et son produit, enregistrés ensemble.
	 */
	public function update(Line $eLine): \Panel {

		$form = new \util\FormUi();

		$h = $form->hidden('structure', \structure\Structure::getConnected()['id']);
		$h .= $form->hidden('id', $eLine);

		$h .= $form->dynamicGroup($eLine, 'product', fn(\PropertyDescriber $d) => $this->fillProduct($d, $eLine, $eLine['product']));
		$h .= $this->getFields($form, $eLine, $eLine['rateProduct']);

		$free = $eLine->acceptUpdateFree() ? '<a data-external-free="'.$eLine['id'].'" class="btn btn-outline-primary">'.s("En faire un article sans référence de produit").'</a>' : '';
		$delete = '<a data-ajax="'.DocumentUi::route('/external/line:doDelete').'" post-id="'.$eLine['id'].'" data-confirm="'.s("Supprimer la ligne {value} ?", encode($eLine['label'])).'" class="btn btn-outline-primary">'.\Asset::icon('trash').' '.s("Supprimer la ligne").'</a>';

		$h .= $form->group(content: '<div class="flex-buttons">'.$form->submit(s("Enregistrer")).$free.$delete.'</div>');

		return new \Panel(
			id: 'panel-line-update',
			title: match($eLine['document']['type']) {
				Document::INVOICE => s("Modifier une ligne de la facture"),
				Document::BALANCE, Document::RECEIPT => s("Modifier une ligne du ticket"),
				Document::ORDER => $eLine['document']->isSheet() ? s("Modifier une ligne de la feuille") : s("Modifier une ligne de la commande"),
				Document::OTHER => s("Modifier une ligne du document"),
			},
			dialogOpen: $form->openAjax('/external/line:doUpdate', ['class' => 'panel-dialog']),
			dialogClose: $form->close(),
			body: $h
		);

	}

	/**
	 * La TVA d'une ligne sans produit d'une feuille importée par adhérent, seule valeur que la ligne y change
	 * (`Line::acceptUpdateVat()`). Son montant, que la feuille ne montre pas à l'écran, dit de quoi elle fait partie.
	 */
	public function updateVat(Line $eLine): \Panel {

		$form = new \util\FormUi();

		$h = $form->hidden('structure', \structure\Structure::getConnected()['id']);
		$h .= $form->hidden('id', $eLine);

		$h .= $form->group(self::p('label')->label, '<b>'.encode($eLine['label']).'</b>', ['for' => FALSE]);
		$h .= $form->group(self::p('amountIncludingVat')->label, '<b>'.\util\TextUi::money($eLine['amountIncludingVat']).'</b>', ['for' => FALSE]);
		$h .= $form->dynamicGroup($eLine, 'vatAmount');

		$h .= $form->group(content: $form->submit(s("Enregistrer")));

		return new \Panel(
			id: 'panel-line-update-vat',
			title: s("Modifier une ligne de la feuille"),
			dialogOpen: $form->openAjax('/external/line:doUpdateVat', ['class' => 'panel-dialog']),
			dialogClose: $form->close(),
			body: $h
		);

	}

	/**
	 * `$rateProduct` : le taux du produit qui donne la TVA montrée, quand la ligne ne l'imprime pas
	 * (`LineLib::getControlled()`).
	 */
	protected function getFields(\util\FormUi $form, Line $eLine, ?float $rateProduct = NULL): string {

		// Vidée sur une ligne existante, la TVA revient au calcul (`LineLib::update()`) ; une ligne neuve la calcule
		// ou l'attend quand le document n'en imprime pas pour elle (`LineLib::acceptCreateWithoutVat()`)
		$vatAmount = ($eLine->exists() or $eLine['vatOptional']) ? 'vatAmount' : 'vatAmount*';

		$properties = ($eLine['document']['type'] === Document::BALANCE or $eLine['number'] !== NULL) ? ['label*', 'number', 'quantity*', 'amountIncludingVat*', $vatAmount] : ['label*', 'quantity*', 'amountIncludingVat*', $vatAmount];

		$dsCallback = [];

		if($rateProduct !== NULL) {
			$dsCallback[$vatAmount] = function(\PropertyDescriber $d) use($rateProduct) {
				$d->labelAfter = \util\FormUi::info(s("Calculée au taux de {value} % du produit", \util\TextUi::number($rateProduct, NULL)));
			};
		}

		if($eLine->exists() === FALSE and $eLine['vatOptional'] and \structure\Structure::getConnected()->hasVat()) {

			if($eLine['vatOptionalAmount'] !== NULL) {
				$info = s("La TVA du document est déjà répartie entre les autres articles. Pour un article de {value}, vous pouvez laisser ce champ vide et saisir la TVA avant d'importer.", \util\TextUi::money($eLine['vatOptionalAmount']));
			} else if($eLine['document']['vatPrinted']) {
				$info = s("La TVA du document est déjà répartie entre les autres articles. Vous pouvez ajouter cet article sans sa TVA et la saisir avant d'importer.");
			} else if($eLine['document']['taxes'] === Document::INCLUDING) {
				$info = s("Laissez ce champ vide pour calculer la TVA au taux du produit que vous associez à l'article. Saisissez 0 si l'article est vendu sans TVA.");
			} else {
				$info = s("Vous pouvez ajouter cet article sans sa TVA et la saisir avant d'importer. Saisissez 0 si l'article est vendu sans TVA.");
			}

			$dsCallback[$vatAmount] = function(\PropertyDescriber $d) use($info) {
				$d->labelAfter = \util\FormUi::info($info);
			};

		} else if($eLine->exists() and $eLine['outOfBaseCandidate'] and $eLine['vatAmount'] === NULL) {

			$dsCallback[$vatAmount] = function(\PropertyDescriber $d) {
				$d->labelAfter = \util\FormUi::info(s("Laissez ce champ vide si l'article est déjà compté dans la TVA du document."));
			};

		}

		return $form->dynamicGroups($eLine, $properties, $dsCallback);

	}

	/**
	 * c1 : la création de produit de la gamme, pré-remplie depuis la ligne et postée vers `external`, qui
	 * associe le produit créé (R-17). La ligne voyage en `id`, que le formulaire de produit ne poste
	 * jamais pour un produit sans variante ; le choix du profil, qui précède le formulaire, n'a pas de
	 * formulaire où la porter.
	 */
	public function createProduct(Line $eLine, \product\Product $eProduct): \Panel {

		$urlCreate = DocumentUi::route('/external/line:createProduct', $eLine);

		$panel = new \product\ProductUi()->create($eProduct, $urlCreate, '/external/line:doCreateProduct', MappingLib::PROFILES_EXCLUDED);

		// Le libellé seul entre guillemets, le numéro devant : la phrase dit où s'arrête un libellé brut
		// (« CHOU VERT BIO pièce » de la commande), et un numéro à treize chiffres n'y entre pas
		$label = s("« {value} »", encode($eLine['label']));

		if($eLine['number'] !== NULL) {
			$label = '<span class="external-line-number">'.encode($eLine['number']).'</span> '.$label;
		}

		if($eLine['document']['date'] === NULL) {
			$subTitle = match($eLine['document']['type']) {
				Document::BALANCE => s("Ligne {value} du ticket de balance", $label),
				Document::RECEIPT => s("Ligne {value} du ticket de caisse", $label),
				Document::INVOICE => s("Ligne {value} de la facture", $label),
				Document::ORDER => $eLine['document']->isSheet() ? s("Ligne {value} de la feuille", $label) : s("Ligne {value} de la commande", $label),
				Document::OTHER => s("Ligne {value} du document", $label),
			};
		} else {
			$values = [
				'line' => $label,
				'date' => \util\DateUi::numeric($eLine['document']['date'], \util\DateUi::DATE)
			];
			$subTitle = match($eLine['document']['type']) {
				Document::BALANCE => s("Ligne {line} du ticket de balance du {date}", $values),
				Document::RECEIPT => s("Ligne {line} du ticket de caisse du {date}", $values),
				Document::INVOICE => s("Ligne {line} de la facture du {date}", $values),
				Document::ORDER => $eLine['document']->isSheet() ? s("Ligne {line} de la feuille du {date}", $values) : s("Ligne {line} de la commande du {date}", $values),
				Document::OTHER => s("Ligne {line} du document du {date}", $values),
			};
		}

		$panel->subTitle = $subTitle;

		if($eProduct['profile'] !== NULL) {
			$panel->body = new \util\FormUi()->hidden('id', $eLine).$panel->body;
		}

		return $panel;

	}

	public static function getAutocompleteCreate(Line $eLine): array {

		$item = \Asset::icon('plus-circle');
		$item .= '<div>'.s("Ajouter un nouveau produit").'</div>';

		return [
			'type' => 'link',
			'link' => DocumentUi::route('/external/line:createProduct', $eLine),
			'itemHtml' => $item
		];

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Line::model()->describer($property, [
			'label' => s("Libellé"),
			'number' => s("Numéro sur la balance"),
			'quantity' => s("Quantité"),
			'unit' => s("Unité"),
			'amountIncludingVat' => s("Montant TTC"),
			'vatAmount' => s("Dont TVA"),
			'packaging' => s("Poids d'une pièce"),
			'unitPrice' => s("Prix unitaire"),
			'product' => s("Produit"),
		]);

		switch($property) {

			case 'label' :
				$d->labelAfter = \util\FormUi::info(s("Tel qu'imprimé sur le document, il nomme l'article si la ligne reste sans référence de produit."));
				break;

			case 'quantity' :
				// Sans wrapper explicite, le groupe prend celui du dernier champ rendu, ici l'unité de l'append,
				// et le refus de la quantité ne trouve plus son champ
				$d->wrapper = 'quantity unit';
				$d->append = fn(\util\FormUi $form, Line $e) => $form->dynamicField($e, 'unit');
				break;

			case 'packaging' :
				$d->wrapper = 'packaging unit';
				$d->append = fn(\util\FormUi $form, Line $e) => $form->dynamicField($e, 'unit');
				break;

			case 'unit' :
				$d->values = fn(Line $e) => \product\UnitUi::getField($e['cUnit']);
				$d->attributes = [
					'group' => TRUE,
					'class' => 'external-unit'
				];
				$d->placeholder = s("Sans unité");
				break;

			case 'amountIncludingVat' :
			case 'vatAmount' :
				$d->unit = s("€");
				break;

			case 'product' :
				$d->placeholder = s("Choisir un produit");
				new \product\ProductUi()->query($d);
				// Le champ rempli ne montre que le texte du produit, que `getProductText()` lit sur la seule sélection des lignes
				$d->autocompleteResults = fn(\product\Product $e) => [
					'value' => $e['id'],
					'itemHtml' => '',
					'itemText' => self::getProductText($e)
				];
				$d->autocompleteUrl = '/external/line:query';
				$d->autocompleteBody = fn(\util\FormUi $form, Line $e) => [
					'structure' => \structure\Structure::getConnected()['id'],
					'id' => $e['id']
				];
				break;

		}

		return $d;

	}

}
?>
