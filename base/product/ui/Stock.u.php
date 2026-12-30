<?php
namespace product;

class StockUi {

	public function __construct() {

		\Asset::css('product', 'stock.css');

	}

	public static function link(Product $eProduct, string $class = '', bool $withExpired = FALSE): string {

		$h = '<a href="/product/stock:update?id='.$eProduct['id'].'" class="'.$class.'">';
			if($withExpired) {
				$h .= \product\StockUi::getExpired($eProduct);
			}
			$h .= self::value($eProduct);
		$h .= '</a>';

		return $h;
	}

	public static function value(Product $eProduct, int $precision = 2): string {
		return ($eProduct['stock'] !== NULL) ? UnitUi::getValue(round($eProduct['stock'], $precision), NULL) : s("Illimité");
	}

	public function getNotes(\structure\Structure $eStructure): string {

		$eConfiguration = $eStructure->conf(Configuration::class);

		if($eConfiguration['stockNotes'] === NULL) {
			return '';
		}

		$h = '<div class="stock-description '.($eConfiguration['stockNotes'] === '' ? 'stock-description-empty' : '').' util-block">';

			$h .= '<span class="stock-description-icon hide-sm-down">'.\Asset::icon('chat-right-text').'</span>';
			$h .= '<div>';
				if($eConfiguration['stockNotes'] !== '') {
					$h .= \main\DesignUi::getTitle('h4', '<span class="stock-description-date">'.\util\DateUi::smart($eConfiguration['stockNotesUpdatedAt']).'</span>', '<a href="/product/stock:updateNote?id='.$eConfiguration['id'].'" class="btn btn-outline-primary">'.s("Modifier").'</a>', 'stock-description-title');
				} else {
					$h .= \main\DesignUi::getTitle(NULL, '<div class="color-muted">'.s("Pas de notes de stock en ce moment").'</div>', '<a href="/product/stock:updateNote?id='.$eConfiguration['id'].'" class="btn btn-outline-primary">'.s("Ajouter").'</a>');
				}

				if($eConfiguration['stockNotes'] !== '') {
					$h .= '<div>'.\util\TextUi::multiline($eConfiguration['stockNotes']).'</div>';
				}

			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	public function getHistory(Product $eProduct, \Collection $cStock): string {

		if($cStock->empty()) {
			return '';
		}

		$unit = UnitUi::getSingular($eProduct['unit'], short: TRUE);

		$h = '<h3 class="mt-2">'.s("Évolution du stock").'</h3>';

		$h .= '<table class="stock-item-table util-table-stack util-table-stack-headed util-list-cards" style="--table-stack-head-end: 2rem">';

			$h .= '<thead>';

				$h .= '<tr>';

					$h .= '<th class="util-table-stack-headed-subject">'.s("Date").\main\DesignUi::getHeadBelow(s("Variation")).'</th>';
					$h .= '<th class="text-center" colspan="2">'.s("Stock").' <span class="util-annotation util-table-stack-card-only">'.$unit.'</span></th>';
					$h .= '<th class="text-end td-min-content util-table-stack-table-only">'.s("Variation").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Commentaire").'</th>';
					$h .= '<th class="util-table-stack-table-only">'.s("Par").'</th>';
					// La vignette de la personne n'a pas de titre au téléphone, une cellule vide garde sa largeur
					$h .= '<th class="util-table-stack-card-only"></th>';
				$h .= '</tr>';

			$h .= '</thead>';

			$h .= '<tbody>';

			foreach($cStock as $eStock) {

				$h .= '<tr>';

					$h .= '<td class="stock-item-name util-list-subject">';
						$h .= \util\DateUi::smart($eStock['createdAt']);
					$h .= '</td>';

					$h .= '<td class="td-min-content font-lg text-end util-table-stack-action util-table-stack-action-text">';
						$h .= '<b>'.(($eStock['balance'] === NULL) ? s("Illimité") : UnitUi::getValue($eStock['balance'], NULL)).'</b>';
					$h .= '</td>';

					$h .= '<td class="td-min-content stock-unit util-table-stack-table-only">';
						if($eStock['balance'] !== NULL) {
							$h .= $unit;
						}
					$h .= '</td>';

					$h .= '<td class="stock-item-stock-updated color-muted text-end">';
						if($eStock['quantity'] !== NULL and $eStock['quantity'] !== 0.0) {
							$h .= ($eStock['quantity'] > 0 ? '+' : '').UnitUi::getValue($eStock['quantity'], NULL);
						}
					$h .= '</td>';

					$h .= '<td class="stock-item-comment">';

						if($eStock['comment'] !== NULL) {
							$h .= encode($eStock['comment']);
						} else if(\structure\StructureSetting::hasCommercialisationApp()) {
							$h .= \selling\StockUi::getHistorySale($eStock);
						}

					$h .= '</td>';

					$h .= '<td class="stock-item-name util-table-stack-action">';
						if($eStock['createdBy']->notEmpty()) {
							$h .= \main\DesignUi::getVignette('span', \user\UserUi::getVignette($eStock['createdBy'], '2rem'), '<span class="util-table-stack-table-only">'.$eStock['createdBy']->getName().'</span>', 'stock-item-author');
						} else {
							// La carte retire une cellule vide : sans cette place, le stock d'un mouvement sans auteur sortirait de sa colonne
							$h .= '<div class="util-table-stack-card-only" style="width: 2rem"></div>';
						}
					$h .= '</td>';

				$h .= '</tr>';

			}

			$h .= '</tbody>';

		$h .= '</table>';

		return $h;

	}

	public function getBookmarks(Product $eProduct, \Collection $cBookmark): \Panel {

		if($cBookmark->empty()) {
			$h = \main\DesignUi::getBlockEmpty(s("Il n'y a aucune récolte en mémoire pour le stock de ce produit"));
			$footer = NULL;
		} else {

			$h = \main\DesignUi::getCallout('info', s("Les récoltes réalisées sur les espèces suivantes augmentent automatiquement le stock du produit {value}.", '<u>'.encode($eProduct['name']).'</u>'));

			$h .= '<div class="util-overflow-xs stick-xs">';

			$h .= '<table class="stock-item-table tr-even">';

				$h .= '<thead>';

					$h .= '<tr>';
						$h .= '<th>'.s("Espèce").'</th>';
						$h .= '<th>'.s("Variété").'</th>';
						$h .= '<th>'.s("Unité").'</th>';
						$h .= '<th>'.s("Par").'</th>';
						$h .= '<th></th>';
					$h .= '</tr>';

				$h .= '</thead>';

				$h .= '<tbody>';

				foreach($cBookmark as $eBookmark) {

					$h .= '<tr>';

						$h .= '<td>';
							$h .= \main\DesignUi::getVignette('span', \plant\PlantUi::getVignette($eBookmark['plant'], '2rem'), '<span>'.encode($eBookmark['plant']['name']).'</span>');
						$h .= '</td>';

						$h .= '<td>';
							if($eBookmark['variety']->notEmpty()) {
								$h .= encode($eBookmark['variety']['name']);
							} else {
								$h .= '<span class="color-muted">/</span>';
							}
						$h .= '</td>';

						$h .= '<td class="product-item-unit">';
							$h .= UnitUi::getSingular($eBookmark['unit'], short: TRUE);
						$h .= '</td>';

						$h .= '<td class="bookmark-item-name">';
							$h .= \user\UserUi::getPerson($eBookmark['createdBy'], '2rem');
						$h .= '</td>';

						$h .= '<td class="text-end">';
							$h .= '<a data-ajax="/product/stock:doDeleteBookmark" post-id="'.$eBookmark['id'].'" data-confirm="'.s("Ne plus garder en mémoire ?").'" class="btn btn-only-icon btn-outline-primary">'.\Asset::icon('trash').'</a>';
						$h .= '</td>';

					$h .= '</tr>';

				}

				$h .= '</tbody>';

			$h .= '</table>';

			$h .= '</div>';

			$footer = '<div class="text-end"><a data-ajax="/product/stock:doDeleteBookmarks" post-id="'.$eProduct['id'].'" class="btn btn-outline-primary" data-confirm="'.s("Les récoltes en mémoire pour ce stock seront effacées. Voulez-vous continuer ?").'">'.s("Tout supprimer").'</a></div>';

		}

		return new \Panel(
			id: 'panel-stock-bookmark',
			title: s("Récoltes en mémoire"),
			body: $h,
			subTitle: ProductUi::getPanelHeader($eProduct),
			footer: $footer
		);
	}

	public function add(\structure\Structure $eStructure): \Panel {

		$eProduct = new Product([
			'structure' => $eStructure
		]);

		$form = new \util\FormUi();

		$h = '';

		$h .= $form->openAjax('/product/stock:doEnableStock', ['autocomplete' => 'off']);

			$h .= $form->group(
				s("Produit"),
				$form->dynamicField($eProduct, 'id', function($d) use($eStructure) {
					$d->autocompleteBody = function(\util\FormUi $form, Product $e) {

						$e->expects(['structure']);

						return [
							'structure' => $e['structure']['id'],
							'stock' => 'enable'
						];

					};
				})
			);

			$h .= $form->group(
				content: $form->submit(s("Activer le suivi du stock"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-stock-add',
			title: s("Activer le suivi du stock pour un produit"),
			body: $h
		);

	}

	public static function getExpired(Product $eProduct): string {

		\Asset::css('product', 'product.css');

		if($eProduct['stockExpired']) {
			return '<span class="product-item-stock-expired">'.\Asset::icon('alarm').'</span>';
		} else {
			return '';
		}

	}

	/**
	 * `$sold` est la quantité vendue aujourd'hui, `NULL` quand la commercialisation n'est pas là pour la compter
	 * (`StockLib::getSoldToday()`).
	 */
	public function update(Product $eProduct, \Collection $cStock, ?float $sold): \Panel {

		$current = ($eProduct['stock'] === NULL) ? self::value($eProduct) : UnitUi::getValue($eProduct['stock'], $eProduct['unit'], short: TRUE);

		$figures = [\main\DesignUi::getFigure($current, s("Stock actuel"), labelTop: TRUE)];

		if($sold !== NULL and $sold !== 0.0) {
			$figures[] = \main\DesignUi::getFigure(UnitUi::getValue($sold, $eProduct['unit'], short: TRUE), s("Vendu aujourd'hui"), labelTop: TRUE);
		}

		// Le CSS ne fait pas une tuile de la ligne du formulaire que le bureau garde, ni ne la sort du formulaire
		$h = \main\DesignUi::getFigures($figures, 'mb-1 hide-md-up');

		$form = new \util\FormUi();

		$h .= $form->openAjax('/product/stock:doUpdate', ['class' => 'util-block']);

			$h .= $form->hidden('id', $eProduct['id']);
			// Le stock que le champ montre à l'ouverture : la page y compare la quantité envoyée
			$h .= $form->hidden('opening', $eProduct['stock']);

			$h .= $form->group(
				s("Stock actuel"),
				$current,
				['class' => 'hide-sm-down']
			);

			$h .= $form->group(
				s("Nouveau stock").\util\FormUi::info(s("Videz le champ pour définir un stock illimité.")),
				$form->inputGroup(
					// La quantité brute, que value() arrondirait
					$form->dynamicField(new Stock(['quantity' => $eProduct['stock']]), 'quantity', function(\PropertyDescriber $d) use($eProduct) {
						$d->placeholder = s("Illimité");
						$d->attributes['onfocus'] = 'this.select();';
						$d->attributes['onrender'] = 'this.focus();';
					}).
					$form->unit(UnitUi::getSingular($eProduct['unit']))
				)
			);

			$h .= $form->dynamicGroup(new Stock(), 'comment');

			$h .= $form->group(
				content: $form->submit(s("Enregistrer le stock"))
			);

		$h .= $form->close();

		$h .= $this->getHistory($eProduct, $cStock);

		if($eProduct->acceptDisableStock()) {
			$h .= '<h3 class="mt-2">'.s("Vous n'avez plus besoin de suivre le stock de ce produit ?").'</h3>';
			$h .= '<a data-ajax="/product/stock:doDisableStock" post-id="'.$eProduct['id'].'" class="btn btn-outline-primary" data-confirm="'.encode(s("Confirmer la désactivation du suivi de stock pour ce produit ?")).'">'.s("Désactiver le suivi du stock").'</a>';
		}

		return new \Panel(
			id: 'panel-stock-update',
			title: s("Stock"),
			body: $h,
			subTitle: ProductUi::getPanelHeader($eProduct)
		);

	}

	public function increment(Product $eProduct): \Panel {

		return self::crement(
			$eProduct,
			'+',
			s("Ajouter au stock"),
			s("Augmenter le stock")
		);

	}

	public function decrement(Product $eProduct): \Panel {

		return self::crement(
			$eProduct,
			'-',
			s("Retirer du stock"),
			s("Diminuer le stock")
		);

	}

	public function crement(Product $eProduct, string $sign, string $label, string $header): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/product/stock:doUpdate');

			$h .= $form->hidden('id', $eProduct['id']);
			$h .= $form->hidden('sign', $sign);

			$h .= $form->group(
				$label,
				$form->inputGroup(
					$form->addon($sign).
					$form->dynamicField(new Stock(), 'quantity', function(\PropertyDescriber $d) use($eProduct, $sign) {
						$d->attributes['onrender'] = 'this.focus();';
					}).
					$form->unit(UnitUi::getSingular($eProduct['unit']))
				)
			);

			$h .= $form->dynamicGroup(new Stock(), 'comment');

			$h .= $form->group(
				content: $form->submit(s("Valider"))
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-stock-crement',
			title: $header,
			body: $h,
			subTitle: ProductUi::getPanelHeader($eProduct)
		);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Stock::model()->describer($property, [
			'comment' => s("Commentaire")
		]);

		switch($property) {

			case 'comment' :
				$d->placeholder = s("Tapez ici un commentaire facultatif sur l'évolution du stock");
				break;

		}

		return $d;

	}

}
?>
