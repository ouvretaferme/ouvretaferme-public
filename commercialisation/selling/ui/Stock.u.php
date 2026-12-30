<?php
namespace selling;

/**
 * La liste des stocks, avec ce qui a été vendu et ce qui reste à livrer.
 */
class StockUi {

	public function __construct() {

		\Asset::css('product', 'stock.css');

	}

	// La vente qui a causé un mouvement, dans l'historique du stock d'un produit (StockSaleLib::fillSales()).
	public static function getHistorySale(\product\Stock $eStock): string {

		if($eStock['eSale']->empty()) {
			return '';
		}

		return '<a href="'.SaleUi::url($eStock['eSale']).'" class="btn btn-outline-number btn-sm">'.SaleUi::getTitle($eStock['eSale']).'</a>';

	}

	public function getList(\Collection $cProduct, \Collection $cStockBookmark, \Collection $ccItemPast, \Collection $cItemFuture, \Search $search): string {

		\Asset::css('product', 'product.css');

		// La carte ne montre la date que dans la liste qu'elle trie, où elle dit l'ordre des lignes
		$dated = $this->isDated($search);
		$homonyms = $this->getHomonyms($cProduct);

		$h = '<table class="stock-item-table util-table-stack util-table-stack-headed util-list-cards" style="--table-stack-value-width: calc(2 * var(--touch-target) + 5.75rem)">';

			$h .= '<thead>';

				$h .= '<tr>';

					$h .= '<th class="util-table-stack-table-only"></th>';
					$h .= '<th class="util-table-stack-headed-subject">'.$search->linkSort('name', s("Produit")).($dated ? \main\DesignUi::getHeadBelow($search->linkSort('stockUpdatedAt', s("Mis à jour"), SORT_DESC)) : '').'</th>';
					$h .= '<th class="text-center">'.s("Stock").'</th>';
					$h .= '<th class="util-table-stack-table-only"></th>';
					$h .= '<th class="util-table-stack-table-only" colspan="2">'.$search->linkSort('stockUpdatedAt', s("Mis à jour"), SORT_DESC).'</th>';
					if($ccItemPast->notEmpty()) {
						$h .= '<th class="text-end util-table-stack-table-only">'.s("Vendu<br/>aujourd'hui").'</th>';
						$h .= '<th class="text-end util-table-stack-table-only">'.s("Vendu<br/>hier").'</th>';
					}
					if($cItemFuture->notEmpty()) {
						$h .= '<th class="text-end util-table-stack-table-only">'.s("Ventes<br/>à venir").'</th>';
					}
					$h .= '<th class="util-table-stack-table-only"></th>';
				$h .= '</tr>';

			$h .= '</thead>';

			// Les mêmes tbody que la liste des produits : product.css y dessine le cadre d'une famille,
			// la tête dans le sien et ses variantes ensemble dans le suivant.
			$inFamily = FALSE;

			foreach($cProduct as $eProduct) {

				$row = $this->getRow($eProduct, $cStockBookmark, $ccItemPast, $cItemFuture, $dated, isset($homonyms[$eProduct['id']]));

				if($inFamily and $eProduct['familyRole'] !== 'member') {
					$h .= '</tbody>';
					$inFamily = FALSE;
				}

				if($eProduct['familyRole'] === 'head') {
					$h .= '<tbody class="product-family tbody-group tbody-group-head">';
						$h .= $row;
					$h .= '</tbody>';
					$h .= '<tbody class="product-family-variants tbody-group-sub">';
					$inFamily = TRUE;
				} else if($inFamily) {
					$h .= $row;
				} else {
					$h .= '<tbody>';
						$h .= $row;
					$h .= '</tbody>';
				}

			}

			if($inFamily) {
				$h .= '</tbody>';
			}

		$h .= '</table>';

		return $h;

	}

	protected function isDated(\Search $search): bool {
		return in_array($search->getSort(), ['stockUpdatedAt', 'stockUpdatedAt-'], TRUE);
	}

	/**
	 * Le tri par date dans la roue de la page, au téléphone, tant que la tête de la liste ne porte pas cette colonne.
	 */
	public function getSortItem(\Search $search): string {

		if($this->isDated($search)) {
			return '';
		}

		// Le CSS ne fait pas d'une tête de colonne une entrée de la roue
		return '<a '.attr('href', \util\HttpUi::setArgument(LIME_REQUEST, 'sort', 'stockUpdatedAt-')).' class="dropdown-item hide-md-up">'.s("Trier par date de mise à jour").'</a>';

	}

	/**
	 * Les produits que leur nom, leur variété et leur unité ne suffisent pas à séparer, indexés par leur identifiant : eux
	 * seuls gardent au téléphone la référence, le complément et l'achat-revente. Une variante se lit sous le nom de sa
	 * famille, et ne se confond donc qu'avec ses sœurs ; une tête, dont le rang n'a ni stock ni unité, qu'avec une autre tête.
	 */
	protected function getHomonyms(\Collection $cProduct): array {

		$ids = [];

		foreach($cProduct as $eProduct) {

			$group = ($eProduct['familyRole'] === 'member') ? $eProduct['variantOf']['id'] : $eProduct['familyRole'];
			$unit = ($eProduct['familyRole'] === 'head') ? '' : \product\UnitUi::getSingular($eProduct['unit'], short: TRUE);

			$ids[$group.'|'.mb_strtolower($eProduct->getName()).'|'.$unit][] = $eProduct['id'];

		}

		return array_flip(array_merge(...array_values(array_filter($ids, fn($same) => count($same) > 1))));

	}

	protected function getRow(\product\Product $eProduct, \Collection $cStockBookmark, \Collection $ccItemPast, \Collection $cItemFuture, bool $dated, bool $homonym): string {

		$today = \Clock::date();
		$yesterday = date('Y-m-d', \Clock::shift('yesterday'));

		$eUnit = $eProduct['unit'];
		$unit = \product\UnitUi::getSingular($eUnit, short: TRUE);
		$eStock = $eProduct['stockLast'];

		$cItemPast = $ccItemPast[$eProduct['id']] ?? new \Collection();

		// Qui lit les ventes sans les écrire, comme le visiteur d'une structure école, lit la liste sans ses gestes
		$canStock = $eProduct->canStock();
		$bookmarks = ($canStock and $cStockBookmark->offsetExists($eProduct['id'])) ? $cStockBookmark[$eProduct['id']]['number'] : 0;

		// Même convention que la liste des produits : la ligne de tête d'une famille et ses
		// variantes en dessous, posées par product\StockLib::getProductsByStructure().
		$class = match($eProduct['familyRole']) {
			'head' => 'tr-title util-table-stack-title-inline util-table-stack-title-check',
			'member' => 'tr-sub util-table-stack-lead',
			'alone' => 'util-table-stack-lead'
		};

		if($homonym) {
			$class .= ' stock-item-homonym';
		}

		$h = '<tr class="'.$class.'">';

			$h .= '<td class="td-min-content util-table-stack-lead-cell">';
				// Pas de vignette sur une variante : elle répète celle de sa famille, juste
				// au-dessus, et la répétition n'apprend rien.
				if($eProduct['familyRole'] !== 'member') {
					$h .= \product\ProductUi::getVignette($eProduct, '2.5rem');
				}
			$h .= '</td>';

			$h .= '<td class="stock-item-name">';

				$h .= \product\ProductUi::getInfos($eProduct, includeQuality: FALSE);

				if($bookmarks > 0) {
					$h .= '  <a href="/product/stock:bookmarks?id='.$eProduct['id'].'" class="util-table-stack-table-only" style="opacity: 0.33">'.\Asset::icon('star-fill').'</a>';
				}

				// La date de la colonne « Mis à jour » : le CSS ne passe pas un contenu d'une cellule d'un tableau à une autre
				if($dated and $eProduct['familyRole'] !== 'head' and $eStock->notEmpty()) {
					$h .= '<div class="util-annotation util-table-stack-card-only">'.\util\DateUi::smart($eStock['createdAt']).'</div>';
				}

			$h .= '</td>';

			// Une ligne de tête ne porte que le nom de la famille : elle rassemble, elle ne détient
			// rien. Toute autre colonne y afficherait une valeur du contenant sans rapport avec ce
			// que ses variantes détiennent — sa propre date de mise à jour, notamment.
			if($eProduct['familyRole'] === 'head') {

				$columns = 5 + ($ccItemPast->notEmpty() ? 2 : 0) + ($cItemFuture->notEmpty() ? 1 : 0);

				$h .= '<td colspan="'.$columns.'" class="util-table-stack-table-only"></td>';
				$h .= '</tr>';

				return $h;

			}

			$update = 'href="/product/stock:update?id='.$eProduct['id'].'"';

			$h .= '<td class="td-min-content t-highlight util-table-stack-action util-table-stack-action-text">';

				if($canStock === FALSE) {

					$value = \product\StockUi::value($eProduct, 0);
					$h .= '<div class="text-center font-lg"><span class="util-table-unit" data-unit="'.$unit.'">'.($eProduct['stock'] === NULL ? $value : '<b>'.$value.'</b>').'</span></div>';

				} else if($eProduct['stock'] === NULL) {
					$h .= '<div class="text-center"><a '.$update.' class="btn btn-outline-primary util-link-cover"><span class="util-table-unit" data-unit="'.$unit.'">'.\product\StockUi::value($eProduct).'</span></a></div>';
				} else {

					$h .= \main\DesignUi::getPlusMinus(
						\product\StockUi::value($eProduct, 0),
						$update,
						minus: ($eProduct['stock'] > 0.0) ? 'href="/product/stock:decrement?id='.$eProduct['id'].'"' : '',
						plus: 'href="/product/stock:increment?id='.$eProduct['id'].'"',
						unit: $unit,
						empty: ($eProduct['stock'] <= 0.0),
						class: 'util-link-cover'
					);

				}

			$h .= '</td>';

			$h .= '<td class="td-min-content t-highlight stock-unit util-table-stack-table-only">'.$unit.'</td>';

			if($eStock->notEmpty()) {

				$h .= '<td class="td-min-content util-table-stack-table-only">';
					if($eStock['createdBy']->notEmpty()) {
						$h .= \user\UserUi::getVignette($eStock['createdBy'], '1.5rem');
					}
				$h .= '</td>';
				$h .= '<td class="stock-item-stock-updated util-table-stack-table-only">';

					$updated = \util\DateUi::smart($eStock['createdAt']);

					if($eStock['quantity'] !== 0.0 and $eStock['quantity'] !== NULL) {
						$updated .= ', <b>'.($eStock['quantity'] > 0 ? '+' : '').\product\UnitUi::getValue($eStock['quantity'], NULL).'</b>';
					}

					$h .= $canStock ? '<a '.$update.' class="color-text">'.$updated.'</a>' : $updated;

					if($eProduct['stockExpired']) {
						$h .= '<div class="stock-item-stock-updated-comment">'.\Asset::icon('alarm').' '.s("Il y a plus d'une semaine").'</div>';
					} else {

						if($eStock['comment']) {
							$h .= '<div class="stock-item-stock-updated-comment">'.encode($eStock['comment']).'</div>';
						}

					}

				$h .= '</td>';

			} else {
				$h .= '<td colspan="2" class="util-table-stack-table-only">';
					$h .= '/';
				$h .= '</td>';
			}

			if($ccItemPast->notEmpty()) {

				$h .= '<td class="text-end util-table-stack-table-only">';

					if($cItemPast->offsetExists($today)) {

						$value = round($cItemPast[$today]['quantity'], 4);

						if($value !== 0.0) {

							$h .= '<div class="stock-item-main">';
								$h .= \product\UnitUi::getValue($value, $eUnit, short: TRUE);
							$h .= '</div>';

						}

					}

					foreach($eProduct['cProductSiblings'] ?? new \Collection() as $eProductSibling) {
						$h .= $this->getProductQuantity($ccItemPast[$eProductSibling['id']][$today] ?? new Item(), $eProductSibling, 'sibling');
					}

				$h .= '</td>';

				$h .= '<td class="text-end util-table-stack-table-only">';

					if($cItemPast->offsetExists($yesterday)) {

						$value = round($cItemPast[$yesterday]['quantity'], 4);

						if($value !== 0.0) {

							$h .= '<div class="stock-item-main">';
								$h .= \product\UnitUi::getValue($value, $eUnit, short: TRUE);
							$h .= '</div>';

						}
					}

					foreach($eProduct['cProductSiblings'] ?? new \Collection() as $eProductSibling) {
						$h .= $this->getProductQuantity($ccItemPast[$eProductSibling['id']][$yesterday] ?? new Item(), $eProductSibling, 'sibling');
					}

				$h .= '</td>';

			}

			if($cItemFuture->notEmpty()) {

				$h .= '<td class="t-highlight text-end util-table-stack-table-only">';

					$h .= $this->getProductQuantity($cItemFuture[$eProduct['id']] ?? new Item(), $eProduct, 'main');

					foreach($eProduct['cProductSiblings'] ?? new \Collection() as $eProductSibling) {
						$h .= $this->getProductQuantity($cItemFuture[$eProductSibling['id']] ?? new Item(), $eProductSibling, 'sibling');
					}

				$h .= '</td>';

			}

			$items = '';
			$swipe = '';

			if($canStock and $eProduct->acceptStock()) {

				$items .= '<a '.$update.' class="dropdown-item">'.s("Modifier le stock").'</a>';

				if($bookmarks > 0) {
					$href = 'href="/product/stock:bookmarks?id='.$eProduct['id'].'"';
					$items .= '<a '.$href.' class="dropdown-item">'.s("Voir les récoltes en mémoire").'</a>';
					$swipe .= \main\DesignUi::getListSwipeAction('star-fill', s("Récoltes"), 'secondary', $href);
				}

				if($eProduct->acceptDisableStock()) {
					$disable = 'data-ajax="/product/stock:doDisableStock" post-id="'.$eProduct['id'].'" data-confirm="'.encode(s("Confirmer la désactivation du suivi de stock pour ce produit ?")).'"';
					$items .= '<div class="dropdown-divider"></div>';
					$items .= '<a '.$disable.' class="dropdown-item">'.\Asset::icon('box').'  '.s("Désactiver le suivi du stock").'</a>';
					$swipe .= \main\DesignUi::getListSwipeAction('box', s("Désactiver le suivi"), 'primary', $disable);
				}

			}

			$h .= \main\DesignUi::getListSwipe($swipe);

			$h .= '<td class="stock-item-actions util-table-stack-table-only">';
				if($items !== '') {
					$h .= \main\DesignUi::getGear($items, encode($eProduct->getName()));
				}
			$h .= '</td>';

		$h .= '</tr>';

		return $h;

	}

	protected function getProductQuantity(Item $eItem, \product\Product $eProduct, string $class): string {

		if($eItem->empty()) {
			return '';
		}

		return '<div class="stock-item-'.$class.'">'.\product\UnitUi::getValue($eItem['quantity'], $eProduct['unit'], short: TRUE).'</div>';

	}

}
?>
