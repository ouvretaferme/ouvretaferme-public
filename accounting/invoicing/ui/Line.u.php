<?php
namespace invoicing;

Class LineUi {

	// Un prix unitaire non transmis (BT-146) sur une ligne dont le montant est nul vaut zéro ; sur une
	// ligne dont le montant ne l'est pas, il reste inconnu, et l'afficher serait l'inventer.
	public static function getUnitPrice(Line $eLine): string {

		$unitPrice = $eLine['unitPriceExcludingVat'];

		if(
			$unitPrice === NULL
			and $eLine['netPriceExcludingVat'] !== NULL
			and (float)$eLine['netPriceExcludingVat'] === 0.0
		) {
			$unitPrice = 0.0;
		}

		return ($unitPrice === NULL) ? '' : \util\TextUi::money($unitPrice);

	}

	public static function getName(Invoicing $eInvoicing, Line $eLine): string {

		if($eLine['isNotInRaw']) {
			return match($eInvoicing['profile']) {
				Invoicing::DEPOSIT => InvoicingUi::getDepositTranslation(),
				Invoicing::FINAL => s("Facture sans détail"),
			};
		}

		return encode($eLine['name']);

	}

	public static function getNumber(Line $eLine, ?string $unit): string {

		$quantity = $eLine->getQuantity();

		return ($quantity === NULL) ? '' : \product\UnitUi::getValue($quantity, $unit, TRUE);

	}

	/** Ce à quoi le prix unitaire s'applique, écrit à sa suite : « / kg », ou « pour 100 kg ». */
	public static function getPriceBase(Line $eLine, ?string $unit): string {

		$priceBase = $eLine->getPriceBase();

		if($priceBase !== 1.0) {
			return ' '.s("pour&nbsp;{value}", \product\UnitUi::getValue($priceBase, $unit, TRUE));
		}

		return ($unit === NULL) ? '' : \product\UnitUi::getBy($unit, short: TRUE);

	}

	/**
	 * Ce qui décrit l'article sous son nom : ses colis, sur une ligne qui les compte, puis la description de
	 * l'émetteur (BT-154), sauf quand elle répète le nom.
	 */
	public static function getDescriptions(Line $eLine, ?string $unit): array {

		$descriptions = [];

		if($eLine->isPackaged()) {
			$descriptions[] = self::getPackages($eLine['number'], $eLine['packaging'], $unit);
		}

		if(
			$eLine['description'] !== '' and
			mb_strtolower($eLine['description']) !== mb_strtolower($eLine['name'])
		) {
			$descriptions[] = \util\TextUi::multiline($eLine['description']);
		}

		return $descriptions;

	}

	/**
	 * Les colis d'un article vendu, écrits en description de sa ligne (BT-154) sur la facture électronique, dont la
	 * quantité est en unités (`UblBuilderLib::getQuantity()`). Le texte est déjà échappé.
	 */
	public static function getPackagingDescription(\selling\Item $eItem): ?string {

		if($eItem['packaging'] === NULL or $eItem['number'] === 0.0) {
			return NULL;
		}

		return self::getPackages($eItem['number'], $eItem['packaging'], $eItem['unit']);

	}

	// Le signe d'un retour ou d'un avoir est celui de la quantité, les colis se comptent en positif
	private static function getPackages(float $number, float $packaging, string|\product\Unit|null $unit): string {

		$number = abs($number);

		return p("{value} colis de {quantity}", "{value} colis de {quantity}", $number, [
			'value' => \product\UnitUi::getValue($number, NULL),
			'quantity' => \product\UnitUi::getValue($packaging, $unit, noWrap: FALSE),
		]);

	}

	public function getList(Invoicing $eInvoicing, \Collection $cLine, bool $withAccount = FALSE): string {

		if($cLine->empty()) {
			return '';
		}

		\Asset::css('selling', 'item.css');
		\Asset::css('invoicing', 'invoicing.css');

		$h = '<h3>';
			$h .= s("Articles").'  <span class="badge badge-primary">'.$cLine->count().'</span>';
		$h .= '</h3>';

		// Au téléphone, chaque article se lit en carte comme ceux d'une facture de vente (`\selling\InvoiceUi::getSalesItems()`) :
		// le nom sur la première rangée, les valeurs à parts égales sur la seconde, sous une seule tête posée au-dessus de la
		// première carte. Ses titres ne sont pas soulignés (util-table-stack-equal-head-plain, décidé le 2026-12-04).
		$h .= '<div class="mb-2">';

			$h .= '<table class="tr-even util-table-stack util-table-stack-equal util-table-stack-equal-head util-table-stack-equal-head-plain util-list-cards util-list-cards-plain">';

				$h .= '<thead>';
					$h .= '<tr class="util-table-stack-head util-table-stack-card-only">';
						$h .= '<th>'.s("Quantité").'</th>';
						$h .= '<th>'.s("Prix unitaire").'</th>';
						if($eInvoicing['hasVat']) {
							$h .= '<th>'.s("TVA").'</th>';
						}
						$h .= '<th>'.s("Montant");
							if($eInvoicing['hasVat']) {
								$h .= ' <span class="util-annotation">'.s("HT").'</span>';
							}
						$h .= '</th>';
						if($withAccount) {
							$h .= '<th>'.s("Compte").'</th>';
						}
					$h .= '</tr>';
					$h .= '<tr>';
						$h .= '<th class="td-min-content util-table-stack-table-only">'.s("N°").'</th>';
						$h .= '<th>'.s("Désignation").'</th>';
						$h .= '<th class="text-end">'.s("Quantité").'</th>';
						$h .= '<th class="text-end">'.s("Prix unitaire").'</th>';
						if($eInvoicing['hasVat']) {
							$h .= '<th class="text-center">'.s("TVA").'</th>';
						}
						$h .= '<th class="text-end">'.s("Montant");
							if($eInvoicing['hasVat']) {
								$h .= ' <span class="util-annotation">'.s("HT").'</span>';
							}
						$h .= '</th>';
						if($withAccount) {
							$h .= '<th>'.s("Compte").'</th>';
						}
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

					foreach($cLine as $eLine) {

						$unit = self::getFqnFromCode($eLine['unitCodeQuantity']);

						$h .= '<tr>';

							$h .= '<td class="td-min-content util-annotation util-table-stack-table-only">'.encode($eLine->getDocumentIdentifier()).'</td>';
							$h .= '<td class="util-list-subject">';
								$h .= self::getName($eInvoicing, $eLine);
								foreach(self::getDescriptions($eLine, $unit) as $description) {
									$h .= '<div class="item-item-product-description">'.$description.'</div>';
								}
								// Référence article du vendeur (BT-155), ou celle que nous lui avons donnée
								// (BT-156). La colonne de gauche numérote les lignes, elle ne les référence pas.
								$reference = $eLine['sellerIdentifier'] ?? $eLine['buyerIdentifier'];
								$details = [];
								if($reference !== NULL) {
									$details[] = s("Réf. {value}", encode($reference));
								}
								// Un attribut « Oui » (Agriculture biologique) se dit par son seul nom ; les
								// autres suivent leur nom comme la référence suit « Réf. », sans deux-points.
								foreach($eLine['attributes'] as $attribute) {
									$details[] = ($attribute['value'] === 'Oui') ?
										encode($attribute['name']) :
										encode($attribute['name']).' '.encode($attribute['value']);
								}
								if($details !== []) {
									$h .= '<div class="item-item-product-description">'.implode(' · ', $details).'</div>';
								}
							$h .= '</td>';

							$h .= '<td class="text-end" data-label="'.s("Quantité").'">';
								$h .= '<b>'.self::getNumber($eLine, $unit).'</b>';
							$h .= '</td>';
							$h .= '<td class="text-end" data-label="'.s("Prix unitaire").'">';
								$unitPrice = self::getUnitPrice($eLine);
								$h .= ($unitPrice === '') ? \util\TextUi::none() : $unitPrice;
								$h .= '<span class="util-annotation">'.self::getPriceBase($eLine, $unit).'</span>';
							$h .= '</td>';
							if($eInvoicing['hasVat']) {
								$h .= '<td class="text-center td-min-content" data-label="'.s("TVA").'">'.($eLine['vatRate'] === NULL ? \util\TextUi::none() : \util\TextUi::pc($eLine['vatRate'], 2)).'</td>';
							}
							$h .= '<td class="text-end" data-label="'.s("Montant").'">';
								$h .= ($eLine['netPriceExcludingVat'] === NULL ? \util\TextUi::none() : '<b>'.\util\TextUi::money($eLine['netPriceExcludingVat']).'</b>');
							$h .= '</td>';
							if($withAccount) {
								$h .= '<td class="invoicing-line-account" data-label="'.s("Compte").'">';
									if($eLine->acceptUpdateAccountNumber()) {
										$h .= $this->getAccountQuick($eLine);
									}
								$h .= '</td>';
							}

						$h .= '</tr>';

					}
				$h .= '</tbody>';

			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Le compte d'une ligne reçue, corrigeable sur place.
	 *
	 * Le même geste qu'à l'écran d'import, et le même point d'écriture : LineLib::update() apprend la
	 * règle quel que soit l'endroit d'où la correction part. Sans cela, corriger depuis la facture
	 * n'enseignerait rien à la bibliothèque.
	 */
	private function getAccountQuick(Line $eLine): string {

		$eStructure = \structure\Structure::getConnected();

		$html = '<div class="util-quick-value">'.(($eLine['accountNumber'] === NULL)
			? '<span class="util-annotation">'.s("à définir").'</span>'
			: encode($eLine['accountNumber'])).'</div>';

		$eLine->setQuickAttribute('structure', $eStructure['id']);
		$eLine->setQuickAttribute('property', 'accountNumber');

		$h = $eLine->quick('accountNumber', $html);

		if($eLine['accountNumber'] !== NULL and $eLine['accountNumberHistory'] !== NULL) {
			$h .= ' <span class="util-tooltip util-tooltip-end color-muted" data-tooltip="'.self::getHistoryTooltip($eLine['accountNumberHistory']).'">'.\Asset::icon('magic').'</span>';
		}

		// Les comptes de l'historique que rien n'écrit d'office (`LineLib::fillHistoryChoices()`) : un clic pose
		// le compte par la route du panneau, comme un compte saisi
		if($eLine['accountNumber'] === NULL and $eLine['historyChoices'] !== []) {

			$h .= '<div class="invoicing-line-account-choices">';

				foreach($eLine['historyChoices'] as $accountNumber => $count) {
					$h .= '<a data-ajax="'.\structure\StructureUi::urlConnected('/invoicing/line:doUpdateAccountNumberCollection', $eStructure).'" post-ids="'.$eLine['id'].'" post-account-number="'.encode($accountNumber).'" class="btn btn-xs btn-outline-primary util-tooltip util-tooltip-end" data-tooltip="'.self::getHistoryTooltip($count).'">'.\Asset::icon('magic').' '.encode($accountNumber).'</a>';
				}

			$h .= '</div>';

		}

		return $h;

	}

	public static function getHistoryTooltip(int $count): string {

		return p("Comme l'autre facture de ce fournisseur pour cet article", "Comme les {value} autres factures de ce fournisseur pour cet article", $count);

	}

	public function updateAccountNumber(\Collection $cLine): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax(\structure\StructureUi::urlConnected('/invoicing/line:doUpdateAccountNumberCollection', \structure\Structure::getConnected()), ['id' => 'line-update-account-number']);

		$h .= $form->group(
			s("Numéro de compte"),
			$form->dynamicField(new Line(['account' => new \account\Account(), 'accountNumber' => NULL]), 'accountNumber'),
		);

		foreach($cLine as $eLine) {
			$h .= $form->hidden('ids[]', $eLine['id']);
		}

		$h .= $form->submit(s("Enregistrer"));

		$h .= $form->close();

		if($cLine->count() > 1) {
			$title = s("Numéro de compte des articles sélectionnés");
		} else {
			$title = s("Numéro de compte de l'article {value}", self::getName($cLine->first()['invoicing'], $cLine->first()));
		}

		return new \Panel(
			id: 'panel-line-update-account-number',
			title: $title.'<h3><span class="badge badge-accounting">'.s("Comptabilité").'</span></h3>',
			body: $h
		);

	}

	public static function getFqnFromCode(?string $code): ?string {

		return match($code) {
			'XPU'         => 'tray',
			'BB'          => 'box',
			'XBH'         => 'bunch',
			'XBO'         => 'bottle',
			'CLT'         => 'centiliter',
			'XPC'         => 'parcel',
			'XPK'         => 'package',
			'GRM', 'CTG'  => 'gram',
			'HUR'         => 'hour',
			'KGM'         => 'kg',
			'LTR'         => 'liter',
			'MLT'         => 'milliliter',
			'C62'         => 'unit',
			'EA'          => 'unit',
			'XBG'         => 'bag',
			'TNE'         => 'ton',
			default       => NULL,
		};

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Line::model()->describer($property, [
			'accountNumber' => s("Numéro de compte"),
		]);

		switch($property) {

			case 'accountNumber':
				$d->wrapper = 'accountNumber';

				$d->autocompleteDefault = function(Line $e) use($property) {

					if($e->exists() === FALSE or $e['accountNumber'] === NULL) {

						return new \account\Account();

					} else {

						return new \account\Account(['class' => $e['accountNumber']])->fetch(\structure\Structure::getConnected());

					}
				};

				$body = [];

				foreach(Line::getAccountClassPrefixes() as $index => $classPrefix) {
					$body['classPrefixes['.$index.']'] = $classPrefix;
				}

				$d->autocompleteBody = $body;

				new \account\AccountUi()->query($d, REQUEST('structure', 'structure\Structure'));
				break;

		}


		return $d;

	}

}
