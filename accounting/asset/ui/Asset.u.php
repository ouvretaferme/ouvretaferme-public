<?php
namespace asset;

Class AssetUi {

	public function __construct() {
		\Asset::css('company', 'company.css');
		\Asset::css('asset', 'asset.css');
	}

	const TAB_PLAN = 'plan';
	const TAB_OPERATION = 'operation';
	const TAB_EXPENSE = 'expense';
	const TAB_HISTORY = 'history';
	const TAB_PROOF = 'proof';

	/**
	 * L'onglet à afficher : celui demandé s'il existe pour cette fiche, le premier disponible sinon.
	 * Une immobilisation non amortissable n'a pas de plan, une fiche sans révision pas d'historique —
	 * une URL qui les désigne quand même ne doit pas rendre une page vide.
	 */
	public static function getTab(Asset $eAsset, string $tab): string {

		$tabs = self::getTabs($eAsset);

		if($tabs === []) {
			return self::TAB_PLAN;
		}

		return in_array($tab, $tabs) ? $tab : $tabs[0];

	}

	/** Les onglets de la fiche, dans l'ordre d'affichage. */
	public static function getTabs(Asset $eAsset): array {

		$tabs = [];

		// Un mode d'amortissement ne suffit pas : une fiche reprise après la fin de son plan n'a aucune
		// période à montrer, et l'onglet n'afficherait qu'un tableau vide.
		if($eAsset['economicMode'] !== Asset::WITHOUT and ($eAsset['table'] ?? []) !== []) {
			$tabs[] = self::TAB_PLAN;
		}

		// Un onglet ne s'affiche que s'il a quelque chose à montrer. Une immobilisation saisie sans
		// écriture rattachée, une fiche jamais modifiée : l'onglet vide poserait la question de ce
		// qu'on a raté.
		if($eAsset['cOperationAsset']->notEmpty()) {
			$tabs[] = self::TAB_OPERATION;
		}

		if($eAsset['nExpense'] > 0) {
			$tabs[] = self::TAB_EXPENSE;
		}

		if(($eAsset['cRevision'] ?? new \Collection())->notEmpty()) {
			$tabs[] = self::TAB_HISTORY;
		}

		if($eAsset['canProof']) {
			$tabs[] = self::TAB_PROOF;
		}

		return $tabs;

	}

	private function getTabLabel(string $tab, int $nOperation, Asset $eAsset): string {

		return match($tab) {
			self::TAB_PLAN => s("Plan d'amortissement"),
			self::TAB_OPERATION => p("Écriture comptable", "Écritures comptables", $nOperation),
			self::TAB_EXPENSE => s("Frais").' '.\main\DesignUi::getCounter($eAsset['nExpense']),
			self::TAB_HISTORY => s("Historique"),
			self::TAB_PROOF => s("Justificatifs").' '.\main\DesignUi::getCounter($eAsset['cProofAsset']->count()),
		};

	}

	public function view(\structure\Structure $eStructure, Asset $eAsset, string $tab = self::TAB_PLAN, int $nOperation = 0): string {

		$h = '';

		if($eAsset['status'] === Asset::SOLD and $eAsset['disposalReason'] === Asset::SALE) {
			$h .= $this->getSaleCard($eStructure, $eAsset);
		}

		$h .= $this->getRecord($eStructure, $eAsset);
		$h .= $this->getFiscalDisposal($eStructure, $eAsset, $eAsset['disposalExemption']);
		$h .= $this->getReintegratedNotDeducted($eAsset);

		$h .= new AllocationUi()->getAllocations($eStructure, $eAsset, $eAsset['cAllocation'] ?? new \Collection());

		$tabItems = self::getTabs($eAsset);

		// Une immobilisation sans amortissement, sans écriture et sans historique n'a rien à montrer
		// sous le résumé : le châssis d'onglets serait un cadre autour du vide.
		if($tabItems === []) {
			return $h;
		}

		$tabs = '';

		foreach($tabItems as $tabItem) {
			$tabs .= '<a href="'.\structure\StructureUi::urlConnected('/immobilisation/'.$eAsset['id'], $eStructure).'&tab='.$tabItem.'" data-ajax-navigation="never"';
			$tabs .= ' class="tab-item'.($tabItem === $tab ? ' selected' : '').'">';
			$tabs .= $this->getTabLabel($tabItem, $nOperation, $eAsset);
			$tabs .= '</a>';
		}

		$h .= \main\DesignUi::getPageTabs(
			$tabs,
			tools: ($tab === self::TAB_PROOF) ? new \proof\AssetUi()->getAdd($eAsset) : '',
			panels: '<div class="tab-panel selected">'.$this->getTabContent($eStructure, $eAsset, $tab).'</div>',
			attributes: ['id' => 'asset-view', 'class' => 'mt-2'],
			fold: TRUE
		);

		return $h;

	}

	private function getSaleCard(\structure\Structure $eStructure, Asset $eAsset): string {

		if($eAsset->isSoldWithoutProduct() === FALSE) {
			return '';
		}

		// La vente de titres est exonérée de TVA (`AssetLib::isSaleTaxable()`) : son prix n'est pas hors taxe
		$soldValues = [
			'date' => \util\DateUi::numeric($eAsset['endedDate']),
			'amount' => \util\TextUi::money($eAsset['amountSold']),
		];

		$sold = $eAsset->isFinancial()
			? s("Vendue le {date} pour {amount}.", $soldValues)
			: s("Vendue le {date} pour {amount} HT.", $soldValues);

		$title = s("Le produit de cette vente n'est pas au journal");

		if($eAsset->assertSale()) {

			$content = '<p>'.$sold.' '.($eAsset['isSaleTaxable']
				? s("À la date de la cession, le prix est enregistré au compte {product}, la TVA collectée au {vat} et la créance sur l'acquéreur au {receivable}.", [
					'product' => $eAsset->getDisposalProductClass(),
					'vat' => $eAsset['saleVatAccount'],
					'receivable' => \account\AccountSetting::RECEIVABLES_ON_ASSET_DISPOSAL_CLASS,
				])
				: s("À la date de la cession, le prix est enregistré au compte {product} et la créance sur l'acquéreur au {receivable}.", [
					'product' => $eAsset->getDisposalProductClass(),
					'receivable' => \account\AccountSetting::RECEIVABLES_ON_ASSET_DISPOSAL_CLASS,
				])
			).'</p>';
			$content .= '<a href="'.\structure\StructureUi::urlConnected('/asset/:sale', $eStructure).'&id='.$eAsset['id'].'" class="btn btn-primary">'.s("Créer l'écriture de vente").'</a>';

			return \main\DesignUi::getAccentCard('todo', NULL, $title, $content);

		} else if($eAsset['eFinancialYearSale']->isClosed()) {

			$content = '<p>'.$sold.' '.s("L'exercice {year} étant clos, l'écriture de vente ne peut plus être créée, ni à la date de la cession ni sur l'exercice en cours.", [
				'year' => \financialYear\FinancialYearUi::getYear($eAsset['eFinancialYearSale']),
			]).'</p>';

			return \main\DesignUi::getAccentCard('info', NULL, $title, $content);

		} else {
			return '';
		}

	}

	private function getTabContent(\structure\Structure $eStructure, Asset $eAsset, string $tab): string {

		return match($tab) {
			self::TAB_PLAN => $this->getPlan($eAsset),
			self::TAB_OPERATION => $this->getOperations($eStructure, $eAsset),
			self::TAB_EXPENSE => new ExpenseUi()->getList($eAsset, $eAsset['expenses']),
			self::TAB_HISTORY => $this->getHistory($eAsset),
			self::TAB_PROOF => new \proof\AssetUi()->getProofs($eAsset, $eAsset['cProofAsset']),
		};

	}

	/**
	 * Le taux affiché ne dépasse jamais 100 %. Le moteur, lui, en calcule de plus élevés à dessein :
	 * sur un segment plus court qu'un an — les derniers mois d'un plan, ou ce qui suit une révision —
	 * le taux est ANNUEL, donc « 150 % » signifie « la base entière en huit mois ». Le calcul en
	 * dépend, notamment pour proratiser un exercice court, mais un taux au-dessus de 100 % ne veut
	 * rien dire pour qui lit un plan d'amortissement.
	 */
	private static function displayRate(float $rate): string {

		return \util\TextUi::pc(min($rate, 100), 2);

	}

	private function getPlan(Asset $eAsset): string {

		$h = $this->getRealPassage($eAsset);

		if($eAsset['economicMode'] !== Asset::WITHOUT) {

			$columns = $this->getPlanColumns($eAsset);

			// L'amortissement fiscal, le dérogatoire et les deux excédents ajoutent jusqu'à six colonnes, qui ne
			// tiennent pas toujours dans la largeur du bureau : le plan défile donc à toute largeur
			$h .= '<div class="stick-sm util-overflow">';

				$h .= '<table class="tr-hover util-table-stack util-list-cards util-table-stack-bands">';

					$h .= '<thead>';

						$h .= '<tr>';
							$h .= '<th class="text-center">'.s("Exercice").'</th>';
							foreach($columns as ['label' => $label, 'class' => $class]) {
								$h .= '<th class="'.(str_starts_with($class, 'text-center') ? 'text-center' : 'text-end').'">'.$label.'</th>';
							}
						$h .= '</tr>';

					$h .= '</thead>';

					$h .= '<tbody>';

						foreach($eAsset['table'] as $period) {

							$isFuture = ($period['financialYear']['endDate'] >= \Clock::date() and $eAsset['endedDate'] === NULL);

							$h .= '<tr'.($isFuture ? ' class="asset-line-future"' : '').'>';

								$h .= '<td class="text-center util-list-subject">'.$period['financialYear']->getLabel().'</td>';

								foreach($columns as ['name' => $name, 'class' => $class, 'phone' => $phone, 'isEmpty' => $isEmpty, 'value' => $value]) {
									$h .= '<td class="'.$class.' '.($isEmpty($period) ? 'util-table-stack-table-only' : $phone).'" '.attr('data-label', $name).'>'.$value($period).'</td>';
								}

							$h .= '</tr>';

						}

						// La reprise du 145 que la sortie écrit après la période (`AmortizationLib::getExcessRecoveredOnDisposal()`),
						// sur sa ligne, comme le journal l'écrit à part
						if($eAsset->isExcessDotationPossible() and $eAsset['excessRecoveredOnDisposal'] > 0.0) {

							$h .= '<tr>';
								$h .= '<td class="text-center util-list-subject">'.s("Sortie du {date}", ['date' => \util\DateUi::numeric($eAsset['endedDate'], \util\DateUi::DATE)]).'</td>';
								$h .= '<td colspan="'.(($eAsset['economicMode'] === Asset::DEGRESSIVE) ? 9 : 7).'" class="util-table-stack-table-only"></td>';
								$h .= '<td class="text-end t-highlight util-table-stack-pair" '.attr('data-label', s("Reprise dérogatoire")).'>'.\util\TextUi::money($eAsset['excessRecoveredOnDisposal']).'</td>';
								$h .= '<td colspan="'.(1 + (int)$eAsset['hasReintegrated'] + (int)$eAsset['hasReintegratedDeducted']).'" class="util-table-stack-table-only"></td>';
							$h .= '</tr>';

						}

					$h .= '</tbody>';

				$h .= '</table>';

			$h .= '</div>';
		}

		return $h;

	}

	/**
	 * Les colonnes du plan après l'exercice : leur nom, celui de la carte du téléphone, leur classe, leur place dans cette carte et leur valeur.
	 * La carte lit la valeur nette au bout de l'exercice, la base et les taux dessous, puis un montant par rangée. Un
	 * dérogatoire ou un excédent nul n'y a pas la sienne.
	 */
	private function getPlanColumns(Asset $eAsset): array {

		$getAmount = fn(string $label, string $key, string $phone = 'util-table-stack-pair', bool $isOptional = FALSE, ?string $name = NULL) => [
			'label' => $label,
			'name' => $name ?? $label,
			'class' => 'text-end t-highlight',
			'phone' => $phone,
			'isEmpty' => fn(array $period) => ($isOptional and round((float)($period[$key] ?? 0), 2) === 0.0),
			'value' => fn(array $period) => \util\TextUi::money($period[$key] ?? 0),
		];

		$getRate = fn(string $label, string $key, bool $isLast = FALSE) => [
			'label' => $label,
			'name' => mb_strtolower($label),
			'class' => 'text-center td-min-content',
			'phone' => $isLast ? '' : 'util-table-stack-dot',
			'isEmpty' => fn(array $period) => FALSE,
			'value' => fn(array $period) => self::displayRate((float)$period[$key]),
		];

		$columns = [$getAmount(AssetUi::getValueLabel($eAsset, 'amortizableBase'), 'base', 'util-table-stack-dot', name: s("base"))];

		if($eAsset['economicMode'] === Asset::DEGRESSIVE) {
			$columns[] = $getRate(s("Taux linéaire"), 'linearRate');
			$columns[] = $getRate(s("Taux dégressif"), 'degressiveRate');
			$columns[] = $getRate(s("Taux retenu"), 'rate', TRUE);
		} else {
			$columns[] = $getRate(s("Taux"), 'rate', TRUE);
		}

		$columns[] = $getAmount(s("Amortissement éco"), 'amortizationValue');
		$columns[] = $getAmount(s("Cumul d'amortissement éco"), 'amortizationValueCumulated');

		if($eAsset['isExcess']) {
			$columns[] = $getAmount(s("Amortissement fiscal"), 'fiscalAmortizationValue');
			$columns[] = $getAmount(s("Cumul d'amortissement fiscal"), 'fiscalAmortizationValueCumulated');
		}

		if($eAsset->isExcessDotationPossible()) {
			$columns[] = $getAmount(s("Amortissement dérogatoire"), 'excessDotation', isOptional: TRUE);
			$columns[] = $getAmount(s("Reprise dérogatoire"), 'excessRecovery', isOptional: TRUE);
		}

		if($eAsset['hasReintegrated']) {
			$columns[] = $getAmount(s("Excédent non déductible"), 'reintegrated', isOptional: TRUE);
		}

		if($eAsset['hasReintegratedDeducted']) {
			$columns[] = $getAmount(s("Excédent déduit"), 'reintegratedDeducted', isOptional: TRUE);
		}

		$columns[] = $getAmount(s("VNC fin"), 'netValue', 'util-table-stack-action util-table-stack-action-text');

		return $columns;

	}

	/**
	 * Le passage du micro-BA au réel que traverse le plan fiscal (`AssetLib::getRealPassage()`) : les deux valeurs du
	 * bien à cette date, sans conclure sur leur écart. L'hypothèse sur laquelle le plan fiscal repose ne se dit que sur
	 * une fiche qui a un plan fiscal distinct (`isExcess`, qui ouvre aussi les colonnes fiscales du plan).
	 */
	private function getRealPassage(Asset $eAsset): string {

		$passage = $eAsset['realPassage'];

		if($passage === []) {
			return '';
		}

		$h = '<div class="util-block-info">';
			$h .= '<h4>'.s("Passage au réel").'</h4>';
			$h .= '<p>'.s("Votre structure est passée du micro-BA au réel le {date}.", ['date' => \util\DateUi::numeric($passage['date'], \util\DateUi::DATE)]).'</p>';
			$h .= '<dl class="util-presentation util-presentation-2 mb-1">';
				$h .= '<dt>'.s("Valeur nette de votre plan au passage").'</dt>';
				$h .= '<dd>'.\util\TextUi::money($passage['netValue']).'</dd>';
				$h .= '<dt>'.s("Valeur au bilan d'ouverture du réel").'</dt>';
				$h .= '<dd>'.\util\TextUi::money($passage['entryValue']).'</dd>';
			$h .= '</dl>';

			// Le plafond du III de l'article 38 sexdecies L de l'annexe III au CGI, que la fiche ne peut pas calculer
			$h .= '<p>'.s("Si votre bien valait moins, au passage au réel, que sa valeur au bilan d'ouverture, la loi retient sa valeur de réalisation à la place. Ce plan n'en tient pas compte.").'</p>';

			if($eAsset['isExcess']) {

				$duration = p("{value} mois", "{value} mois", $eAsset['fiscalDuration']);

				if($passage['isDegressive']) {
					$h .= '<p>'.s("Ce plan fiscal est calculé sur la durée fiscale de la fiche, {duration}, avec le taux dégressif de cette durée. Si vous avez retenu au passage au réel une autre durée restante que celle de ce plan, votre taux dégressif et vos amortissements fiscaux sont différents.", ['duration' => $duration]).'</p>';
				} else {
					$h .= '<p>'.s("Ce plan fiscal est calculé sur la durée fiscale de la fiche, {duration}. Si vous avez retenu au passage au réel une autre durée restante que celle de ce plan, vos amortissements fiscaux sont différents.", ['duration' => $duration]).'</p>';
				}

			} else {

				$h .= '<p>'.s("La valeur au bilan d'ouverture du réel suppose que vous avez retenu au passage au réel la durée restante de la fiche.").'</p>';

				// Au réel, l'amortissement part de la valeur au bilan d'ouverture, répartie sur la durée restante (article
				// 38 sexdecies M de l'annexe III au CGI), quand le plan dégressif de la fiche continue depuis sa valeur nette au passage
				if($eAsset['economicMode'] === Asset::DEGRESSIVE) {
					$h .= '<p>'.s("Au réel, vous amortissez cette valeur sur la durée restante, alors que ce plan est calculé en poursuivant votre plan dégressif depuis sa valeur nette au passage.").'</p>';
				}

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les changements de durée, du plus ancien au plus récent. Chacun ouvre un segment : à partir de
	 * sa date, le plan repart de la base indiquée sur la durée qui reste. Ce que le tableau du plan
	 * montre en creux — un changement de base et de taux en cours de route — se lit ici avec sa date,
	 * sa cause et sa justification.
	 */
	private function getHistory(Asset $eAsset): string {

		$h = '<div class="stick-sm">';

			$h .= '<table class="tr-hover util-table-stack util-list-cards util-table-stack-bands util-table-compare">';

				$h .= '<thead>';
					$h .= \main\DesignUi::getCompareHead(s("Nature"), s("Nouvelle base"), s("Prise d'effet · durée"), s("Montant"));
					$h .= '<tr>';
						$h .= '<th>'.s("Prise d'effet").'</th>';
						$h .= '<th>'.s("Nature").'</th>';
						$h .= '<th class="text-center">'.s("Durée").'</th>';
						$h .= '<th class="text-end">'.s("Montant").'</th>';
						$h .= '<th class="text-end">'.s("Nouvelle base").'</th>';
						$h .= '<th>'.s("Motif").'</th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

					foreach($eAsset['cRevision'] as $eRevision) {

						$h .= '<tr>';

							// Une dépréciation et sa reprise ouvrent le même type de segment : c'est le sens du
							// mouvement, porté par la dépréciation, qui les distingue à la lecture. La scission
							// d'une cession partielle en ouvre un aussi, sans avoir constaté de perte.
							$eDepreciation = $eRevision['depreciation'];

							if($eRevision->isPartialDisposal()) {
								$nature = s("Cession partielle");
							} else if($eDepreciation->notEmpty()) {
								$nature = DepreciationUi::p('way')->values[$eDepreciation['way']];
							} else {
								$nature = RevisionUi::p('type')->values[$eRevision['type']];
							}

							// Seul un changement de durée en porte une : les autres types n'y touchent pas et
							// laissent la colonne vide, plutôt que d'afficher « 36 → 36 mois » là où rien n'a bougé.
							$duration = match($eRevision['type']) {

								Revision::DURATION => s("{old} → {new} mois", ['old' => $eRevision['durationOld'], 'new' => $eRevision['durationNew']]),

								Revision::VALUE,
								Revision::RESIDUAL_VALUE,
								Revision::DEPRECIATION => '',

							};

							$date = \util\DateUi::numeric($eRevision['date'], \util\DateUi::DATE);

							$h .= '<td class="util-table-stack-table-only">'.$date.'</td>';
							$h .= '<td>'.\main\DesignUi::getCompareSubject($nature, $date.($duration === '' ? '' : ' · '.$duration)).'</td>';
							$h .= '<td class="text-center util-table-stack-table-only">'.$duration.'</td>';

							$h .= '<td class="text-end util-table-compare-before">';
								// Ce que le bien a perdu, ou regagné : la nouvelle base seule ne dit pas de combien
								// on est parti.
								if($eDepreciation->notEmpty()) {

									$h .= match($eDepreciation['way']) {
										Depreciation::DOTATION => \util\TextUi::money(-$eDepreciation['amount']),
										Depreciation::RECOVERY => '+'.\util\TextUi::money($eDepreciation['amount']),
									};

								} else if($eRevision['type'] !== Revision::DURATION) {
									// Une révision de durée ne change pas la base : elle n'a pas de montant, celui des autres types manque
									$h .= \util\TextUi::none();
								}
							$h .= '</td>';

							$h .= '<td class="text-end t-highlight util-table-stack-action util-table-stack-action-text">'.\util\TextUi::money($eRevision['amortizableBase']).'</td>';

							$h .= '<td class="util-table-row-detail">';
								// La scission n'a pas de motif à saisir : c'est la cession qui la porte.
								if($eRevision['reason'] !== NULL) {
									$h .= encode($eRevision['reason']);
								} else if($eRevision->isPartialDisposal() === FALSE) {
									$h .= '<span class="color-muted">'.s("Non précisé").'</span>';
								}
							$h .= '</td>';

						$h .= '</tr>';

					}

				$h .= '</tbody>';

			$h .= '</table>';

		$h .= '</div>';

		return $h;

	}

	private function getOperations(\structure\Structure $eStructure, Asset $eAsset): string {

		if($eAsset['cOperation']->empty()) {
			return '<p class="util-empty">'.s("Aucune écriture comptable n'est rattachée à cette immobilisation.").'</p>';
		}

		return '<div class="bg-background">'
			.new \journal\JournalUi()->list($eStructure, NULL, $eAsset['cOperation'], $eStructure['eFinancialYear'], readonly: TRUE, eAssetReference: $eAsset, proofTags: $eAsset['canProof'])
			.'</div>';

	}

	public static function getIcon(Asset $eAsset): string {

		\Asset::css('asset', 'asset.css');

		$h = '<a href="'.\structure\StructureUi::urlConnected('/immobilisation/'.$eAsset['id']).'" data-dropdown="bottom-end" data-dropdown-hover="true" data-dropdown-offset-x="0">'.\Asset::icon('house-door').'</a>';
		$h .= '<div class="operation-asset-dropdown dropdown-list dropdown-list-unstyled">';
			$h .= s("Voir l'immobilisation {value}", '<b>'.encode($eAsset['description']).'</b>');
		$h .= '</div>';

		return $h;

	}

	/**
	 * Les gestes d'une écriture qui attend sa fiche, au journal filtré et dans la synthèse des achats. Le rattachement
	 * accompagne la création, parce qu'une fiche saisie à part attend parfois cette écriture, et la créer de nouveau en
	 * ferait un doublon. Un avoir n'a que le rattachement (`Operation::acceptCreateAsset()`). Au livre des recettes, les
	 * mêmes gestes sont des entrées de la roue de la ligne (`$menu`), qui nomment la fiche en entier : hors de la
	 * ligne qui attend sa fiche, « la fiche » ne dirait pas laquelle.
	 *
	 * @param bool $isAttachable FALSE quand aucune fiche ne peut recevoir l'écriture (`AssetLib::fillPurchases()`) : la liste
	 * du rattachement serait vide
	 */
	public static function getOperationActions(\structure\Structure $eStructure, \journal\Operation $eOperation, bool $menu = FALSE, bool $isAttachable = TRUE): string {

		$h = '';

		if($eOperation->assertCreateAsset()) {
			$h .= '<a href="'.\structure\StructureUi::urlConnected('/asset/:create', $eStructure).'&operation='.$eOperation['id'].'" class="'.($menu ? 'dropdown-item' : 'btn btn-xs btn-outline-primary').'">'.($menu ? s("Créer la fiche d'immobilisation") : \Asset::icon('plus-circle').' '.s("Créer la fiche")).'</a>';
		}

		if($isAttachable and $eOperation->assertAttachAsset()) {
			$h .= '<a href="'.\structure\StructureUi::urlConnected('/asset/:attach', $eStructure).'&id='.$eOperation['id'].'" class="'.($menu ? 'dropdown-item' : 'btn btn-xs btn-outline-primary').'">'.($menu ? s("Rattacher à une fiche d'immobilisation") : \Asset::icon('link-45deg').' '.s("Rattacher à une fiche")).'</a>';
		}

		return $h;

	}

	/** Le lien vers une fiche liée : son libellé, avec son compte en second. */
	private static function getAssetLink(Asset $eAsset): string {

		$h = '<a href="'.\structure\StructureUi::urlConnected('/immobilisation/'.$eAsset['id'], \structure\Structure::getConnected()).'">';
			$h .= encode($eAsset['description']);
			$h .= ' - <span class="font-sm" style="font-weight: normal;">'.\util\TextUi::money($eAsset['value']).'</span>';
		$h .= '</a>';

		return $h;

	}

	/** Le résumé que les panneaux d'une cession posent sous leur formulaire. */
	public static function getSummary(\structure\Structure $eStructure, Asset $eAsset): string {

		$h = self::getSplit($eAsset);

		$h .= '<div class="util-block stick-xs">';
			$h .= '<dl class="util-presentation util-presentation-2">';
				$h .= '<dt>'.s("Numéro de compte").'</dt>';
				$h .= '<dd>'.encode($eAsset['accountLabel']).' - <span class="font-sm" style="font-weight: normal;">'.encode($eAsset['account?']()->fetch()['description']).'</span></dd>';

				if(($eAsset['splitFrom'] ?? new Asset())->notEmpty()) {

					$h .= '<dt>'.s("Issue de la cession partielle de").'</dt>';
					$h .= '<dd>'.self::getAssetLink($eAsset['splitFrom']).'</dd>';

				}

				if(($eAsset['eAssetKept'] ?? new Asset())->notEmpty()) {

					$h .= '<dt>'.s("Part conservée").'</dt>';
					$h .= '<dd>'.self::getAssetLink($eAsset['eAssetKept']).'</dd>';

				}

				if($eAsset['assetInProgress']->notEmpty()) {

					$h .= '<dt>'.s("Immobilisation en cours (d'origine)").'</dt>';
					$h .= '<dd>';
						$h .= '<a href="'.\structure\StructureUi::urlConnected('/immobilisation/'.$eAsset['assetInProgress']['id'], \structure\Structure::getConnected()).'">';
							$h .= encode($eAsset['assetInProgress']['accountLabel']);
							$h .= ' - <span class="font-sm" style="font-weight: normal;">';
								$h .= encode($eAsset['assetInProgress']['description']);
							$h .= '</span>';
						$h .= '</a>';
					$h .= '</dd>';

				} else if(($eAsset['asset'] ?? new Asset())->notEmpty()) {

					$h .= '<dt>'.s("Immobilisation liée").'</dt>';
					$h .= '<dd>';
						$h .= '<a href="'.\structure\StructureUi::urlConnected('/immobilisation/'.$eAsset['asset']['id'], \structure\Structure::getConnected()).'">';
							$h .= encode($eAsset['asset']['accountLabel']);
							$h .= ' - <span class="font-sm" style="font-weight: normal;">';
								$h .= encode($eAsset['asset']['description']);
							$h .= '</span>';
						$h .= '</a>';
					$h .= '</dd>';

				}

				$h .= '<dt>'.AssetUi::p('description')->label.'</dt>';
				$h .= '<dd>';
					if($eAsset->assertUpdate()) {

						$eAsset->setQuickAttribute('structure', $eStructure['id']);
						$eAsset->setQuickAttribute('property', 'description');
						$h .= $eAsset->quick('description', encode($eAsset['description']));

					} else {

						$h .= encode($eAsset['description']);

					}
				$h .= '</dd>';

				if($eAsset->isInProgress() === FALSE) {

					$h .= '<dt>'.self::getAcquisitionDateLabel($eAsset).'</dt>';
					$h .= '<dd>'.\util\DateUi::numeric($eAsset['acquisitionDate'], \util\DateUi::DATE).'</dd>';

					// Vue de ses titres, la contrepartie d'un apport est le bien apporté. Vue du bien, ce sont les titres, cités sous son statut.
					if(($eAsset['eAssetCounterpart'] ?? new Asset())->notEmpty() and $eAsset['disposalReason'] !== Asset::CONTRIBUTION) {
						$h .= '<dt>'.s("Bien apporté").'</dt>';
						$h .= '<dd>'.self::getAssetLink($eAsset['eAssetCounterpart']).'</dd>';
					}

					if($eAsset['resumeDate'] !== NULL) {
						$h .= '<dt>'.AssetUi::p('resumeDate')->label.'</dt>';
						$h .= '<dd>'.\util\DateUi::numeric($eAsset['resumeDate'], \util\DateUi::DATE).'</dd>';
					}

					if($eAsset['reintegratedAmortization'] > 0) {
						$h .= '<dt>'.AssetUi::p('reintegratedAmortization')->label.'</dt>';
						$h .= '<dd>'.\util\TextUi::money($eAsset['reintegratedAmortization']).'</dd>';
					}

				}
				$h .= '<dt>'.AssetUi::getValueLabel($eAsset, 'value').'</dt>';
				$h .= '<dd>';
					$h .= \util\TextUi::money($eAsset['value']);

					$h .= self::getDisposedValue($eAsset);

				$h .= '</dd>';

				if($eAsset->isInProgress() === FALSE) {

					$h .= '<dt>'.AssetUi::p('startDate')->label.'</dt>';
					$h .= '<dd>'.(self::getStartDate($eStructure, $eAsset) ?? s("n/a")).'</dd>';

				}
				$isCashReceipts = $eStructure['eFinancialYear']->isCashReceipts();
				$acquisitionVat = self::getAcquisitionVat($eAsset);

				if($acquisitionVat !== NULL) {
					$h .= '<dt>'.AssetUi::p('acquisitionVat')->label.'</dt>';
					$h .= '<dd>'.$acquisitionVat.'</dd>';
				}

				if($eAsset['economicMode'] !== Asset::WITHOUT) {
					$h .= '<dt>'.AssetUi::getValueLabel($eAsset, 'amortizableBase').'</dt>';
					$h .= '<dd>'.\util\TextUi::money($eAsset['value']).'</dd>';
				}
				// Au livre, le mode économique vaut toujours « Sans » et la valeur résiduelle zéro (`Asset::economicMode.forced`)
				if($eAsset->isInProgress() === FALSE and $isCashReceipts === FALSE) {

					$h .= '<dt>'.AssetUi::p('economicMode')->label.'</dt>';
					$h .= '<dd>';
						$h .= AssetUi::p('economicMode')->values[$eAsset['economicMode']];
						if($eAsset->isExcessDotationPossible()) {
							$h .= ' ('.s("avec amortissement dérogatoire").')';
						}
					$h .= '</dd>';

						$h .= '<dt>'.AssetUi::p('residualValue')->label.'</dt>';
					$h .= '<dd>'.\util\TextUi::money($eAsset['residualValue']).'</dd>';

				}
				$duration = self::getDurationProperty($eAsset);

				if($eAsset[$duration]) {
					$h .= '<dt>'.AssetUi::p($duration)->label.'</dt>';
					$h .= '<dd>'.self::getDuration($eAsset[$duration]).'</dd>';
				}

				$h .= '<dt>'.AssetUi::p('status')->label.'</dt>';
				$h .= '<dd>'.self::getStatus($eAsset).'</dd>';

				if(($eAsset['eAssetCounterpart'] ?? new Asset())->notEmpty() and $eAsset['disposalReason'] === Asset::CONTRIBUTION) {
					$h .= '<dt>'.s("Titres reçus").'</dt>';
					$h .= '<dd>'.self::getAssetLink($eAsset['eAssetCounterpart']).'</dd>';
				}

				if($eAsset['thirdParty']->notEmpty()) {
					$h .= '<dt>'.AssetUi::p('thirdParty')->label.'</dt>';
					$h .= '<dd>'.encode($eAsset['thirdParty']['name']).'</dd>';
				}

				$amountSold = self::getAmountSold($eAsset);

				if($amountSold !== NULL) {
					$h .= '<dt>'.self::getSummaryAmountSoldLabel($eAsset).'</dt>';
					$h .= '<dd>'.$amountSold.'</dd>';
				}

				$netValueDate = self::getNetValueDate($eAsset);
				$vncVal = '<dd>'.\util\TextUi::money($eAsset['netValue']).'</dd>';
				if($eAsset['endedDate'] !== NULL) {
					// Le livre des recettes n'amortit pas : la valeur nette d'un bien sorti y serait sa valeur
					// entière, et le résultat de cession se compterait contre elle. La règle tient aussi pour le
					// résultat, plus bas.
					if($eAsset['isDisposedAtCashReceipts'] === FALSE) {
						$h .= '<dt>'.s("Valeur nette comptable au {value} (fin)", \util\DateUi::numeric($eAsset['endedDate'])).'</dt>';
						$h .= $vncVal;
					}
				} elseif($netValueDate !== NULL) {
					$h .= '<dt>'.s("Valeur nette comptable au {value}", \util\DateUi::numeric($netValueDate)).'</dt>';
					$h .= $vncVal;
				} else if($eAsset['resumeDate'] !== NULL) {
					$h .= '<dt>'.s("Valeur nette comptable <br />au {value} (reprise)", \util\DateUi::numeric($eAsset['resumeDate'])).'</dt>';
					$h .= $vncVal;
				}

				// Après la valeur nette qui le fonde, et absent du livre des recettes comme elle
				if($eAsset['disposalResult'] !== NULL and $eAsset['isDisposedAtCashReceipts'] === FALSE) {
					$h .= self::getDisposalResultPresentation($eAsset['disposalResult']);
				}

				if($eAsset['expenseCost'] !== NULL) {
					$h .= new ExpenseUi()->getCostPresentation($eAsset['expenseCost'], $eStructure['eFinancialYear']);
				}

				if($eAsset['hasAncillary'] ?? FALSE) {

					$h .= '<dt>'.self::getAncillaryLabel($eStructure).'</dt>';
					$h .= '<dd>'.self::getAncillary($eStructure, $eAsset).'</dd>';

				}

			$h .= '</dl>';
		$h .= '</div>';

		return $h;

	}

	/** La fiche, la ligne du bien au registre de l'exercice, et ses gestes à côté. */
	private function getRecord(\structure\Structure $eStructure, Asset $eAsset): string {

		$content = \main\DesignUi::getRecord('<ul class="util-record-list">'.$this->getRecordItems($eStructure, $eAsset).'</ul>', fit: 'wide');
		$content .= $this->getRegister($eStructure['eFinancialYear'], $eAsset);

		// asset-record donne aux deux cartes la même colonne : celle du libellé le plus long, « Date de la décision d'attribution »,
		// et au téléphone une largeur qui ne pousse pas les valeurs sous leur libellé
		return self::getSplit($eAsset).\main\DesignUi::getLayoutAside($content, $this->getUpdate($eAsset), 'md', optional: TRUE, attributes: ['class' => 'asset-record mb-2']);

	}

	private function getRecordItems(\structure\Structure $eStructure, Asset $eAsset): string {

		$isInProgress = $eAsset->isInProgress();
		$isCashReceipts = $eStructure['eFinancialYear']->isCashReceipts();

		$h = \main\DesignUi::getRecordItem(
			s("Compte"),
			// Dans une seule boite, le nom passe à la ligne sans quitter son numéro
			'<span><span class="badge badge-reference">'.encode($eAsset['accountLabel']).'</span>'.($eAsset['accountInYear']->empty() ? '' : ' '.encode($eAsset['accountInYear']['description'])).'</span>'
		);

		if(($eAsset['splitFrom'] ?? new Asset())->notEmpty()) {
			$h .= \main\DesignUi::getRecordItem(s("Issue de la cession partielle de"), self::getAssetLink($eAsset['splitFrom']));
		}

		if(($eAsset['eAssetKept'] ?? new Asset())->notEmpty()) {
			$h .= \main\DesignUi::getRecordItem(s("Part conservée"), self::getAssetLink($eAsset['eAssetKept']));
		}

		if($eAsset['assetInProgress']->notEmpty()) {
			$h .= \main\DesignUi::getRecordItem(s("Immobilisation en cours"), self::getAssetLink($eAsset['assetInProgress']).self::getRecordAnnotation(encode($eAsset['assetInProgress']['accountLabel'])));
		} else if(($eAsset['asset'] ?? new Asset())->notEmpty()) {
			$h .= \main\DesignUi::getRecordItem(s("Immobilisation liée"), self::getAssetLink($eAsset['asset']).self::getRecordAnnotation(encode($eAsset['asset']['accountLabel'])));
		}

		if($isInProgress === FALSE) {

			$startDate = self::getStartDate($eStructure, $eAsset);

			$h .= \main\DesignUi::getRecordItem(
				self::getAcquisitionDateLabel($eAsset),
				\util\DateUi::numeric($eAsset['acquisitionDate'], \util\DateUi::DATE).self::getRecordAnnotation($startDate === NULL ? s("mise en service non renseignée") : s("mise en service le {value}", $startDate))
			);

			// Vue de ses titres, la contrepartie d'un apport est le bien apporté. Vue du bien, ce sont les titres, cités sous son statut.
			if(($eAsset['eAssetCounterpart'] ?? new Asset())->notEmpty() and $eAsset['disposalReason'] !== Asset::CONTRIBUTION) {
				$h .= \main\DesignUi::getRecordItem(s("Bien apporté"), self::getAssetLink($eAsset['eAssetCounterpart']));
			}

			if($eAsset['resumeDate'] !== NULL) {
				$h .= \main\DesignUi::getRecordItem(
					s("Date de reprise"),
					\util\DateUi::numeric($eAsset['resumeDate'], \util\DateUi::DATE).self::getRecordAnnotation(self::getNetValueDate($eAsset) === NULL ? s("valeur nette comptable {value}", \util\TextUi::money($eAsset['netValue'])) : '')
				);
			}

			if($eAsset['reintegratedAmortization'] > 0) {
				$h .= \main\DesignUi::getRecordItem(self::p('reintegratedAmortization')->label, \util\TextUi::money($eAsset['reintegratedAmortization']));
			}

		}

		$h .= \main\DesignUi::getRecordItem(self::p('value')->label, self::getValue($eAsset).self::getDisposedValue($eAsset));

		$acquisitionVat = self::getAcquisitionVat($eAsset);

		if($acquisitionVat !== NULL) {
			$h .= \main\DesignUi::getRecordItem(s("TVA déduite"), $acquisitionVat);
		}

		$hasPlan = ($isInProgress === FALSE and $isCashReceipts === FALSE);
		$residualValue = $hasPlan ? s("valeur résiduelle {value}", \util\TextUi::money($eAsset['residualValue'])) : '';

		if($eAsset['economicMode'] !== Asset::WITHOUT) {
			$h .= \main\DesignUi::getRecordItem(self::p('amortizableBase')->label, self::getValue($eAsset).self::getRecordAnnotation($residualValue));
		} else if($hasPlan and round((float)$eAsset['residualValue'], 2) !== 0.0) {
			$h .= \main\DesignUi::getRecordItem(self::p('residualValue')->label, \util\TextUi::money($eAsset['residualValue']));
		}

		// Au livre, le mode économique vaut toujours « Sans » (`Asset::economicMode.forced`)
		if($hasPlan) {

			$h .= \main\DesignUi::getRecordItem(
				self::p('economicMode')->label,
				self::p('economicMode')->values[$eAsset['economicMode']].self::getRecordAnnotation(
					$eAsset['economicDuration'] ? self::getDuration($eAsset['economicDuration']) : '',
					$eAsset->isExcessDotationPossible() ? s("avec amortissement dérogatoire") : ''
				)
			);

			$h .= \main\DesignUi::getRecordItem(
				self::p('fiscalMode')->label,
				self::p('fiscalMode')->values[$eAsset['fiscalMode']].self::getRecordAnnotation(
					($eAsset['fiscalDuration'] and $eAsset['fiscalDuration'] !== $eAsset['economicDuration']) ? self::getDuration($eAsset['fiscalDuration']) : ''
				)
			);

		} else {

			$duration = self::getDurationProperty($eAsset);

			if($eAsset[$duration]) {
				$h .= \main\DesignUi::getRecordItem(self::p($duration)->label, self::getDuration($eAsset[$duration]));
			}

		}

		$h .= \main\DesignUi::getRecordItem(self::p('status')->label, self::getStatus($eAsset));

		if(($eAsset['eAssetCounterpart'] ?? new Asset())->notEmpty() and $eAsset['disposalReason'] === Asset::CONTRIBUTION) {
			$h .= \main\DesignUi::getRecordItem(s("Titres reçus"), self::getAssetLink($eAsset['eAssetCounterpart']));
		}

		if($eAsset['thirdParty']->notEmpty()) {
			$h .= \main\DesignUi::getRecordItem(self::p('thirdParty')->label, encode($eAsset['thirdParty']['name']));
		}

		$amountSold = self::getAmountSold($eAsset);

		if($amountSold !== NULL) {
			$h .= \main\DesignUi::getRecordItem(self::getSummaryAmountSoldLabel($eAsset), $amountSold === '' ? \util\TextUi::none() : $amountSold);
		}

		// Le livre des recettes n'amortit pas : la valeur nette d'un bien sorti y serait sa valeur entière, et le
		// résultat de cession se compterait contre elle
		if($eAsset['endedDate'] === NULL or $eAsset['isDisposedAtCashReceipts'] === FALSE) {

			$netValueDate = self::getNetValueDate($eAsset);
			$isRegisterDate = ($eAsset['register'] !== [] and $eAsset['endedDate'] === NULL and $netValueDate === $eStructure['eFinancialYear']['endDate']);

			// À la date du registre, c'est lui qui la porte
			if($netValueDate !== NULL and $isRegisterDate === FALSE) {
				$h .= \main\DesignUi::getRecordItem(
					s("Valeur nette comptable"),
					\util\TextUi::money($eAsset['netValue']).self::getRecordAnnotation(s("au {value}", \util\DateUi::numeric($netValueDate)))
				);
			}

			if($eAsset['disposalResult'] !== NULL) {
				$h .= \main\DesignUi::getRecordItem(...self::getDisposalResult($eAsset['disposalResult']));
			}

		}

		if($eAsset['expenseCost'] !== NULL) {

			[$label, $total, $detail] = new ExpenseUi()->getCost($eAsset['expenseCost'], $eStructure['eFinancialYear']);

			$h .= \main\DesignUi::getRecordItem($label, $total.$detail);

		}

		if($eAsset['hasAncillary'] ?? FALSE) {
			$h .= \main\DesignUi::getRecordItem(self::getAncillaryLabel($eStructure), self::getAncillary($eStructure, $eAsset));
		}

		return $h;

	}

	/** Les précisions d'une valeur de la fiche, à côté d'elle ou dessous quand la place manque. */
	private static function getRecordAnnotation(string ...$details): string {

		$details = array_filter($details, fn(string $detail) => $detail !== '');

		return ($details === []) ? '' : '<div class="util-annotation">'.implode(' · ', $details).'</div>';

	}

	/** La ligne du bien au registre de l'exercice (`AmortizationLib::getByAsset()`), un montant par rangée. */
	private function getRegister(\financialYear\FinancialYear $eFinancialYear, Asset $eAsset): string {

		$register = $eAsset['register'];

		if($register === []) {
			return '';
		}

		$isValueAtStart = AmortizationUi::isValueAtStart($register, $eFinancialYear);
		$date = self::getRecordAnnotation(s("au {value}", \util\DateUi::numeric($eFinancialYear['endDate'])));

		$items = '';

		foreach(AmortizationUi::getAmounts($register, $isValueAtStart ? $register['acquisitionValue'] : 0.0, $isValueAtStart ? 0.0 : $register['acquisitionValue']) as $key => [$label, $amount]) {
			$items .= \main\DesignUi::getRecordItem($label, \util\TextUi::money($amount).(in_array($key, ['net', 'fiscalNet']) ? $date : ''));
		}

		$h = '<div class="mt-2" style="order: var(--util-layout-aside-rank-content)">';

			$h .= '<div class="util-label">'.s("Registre de l'exercice {value}", \financialYear\FinancialYearUi::getYear($eFinancialYear)).'</div>';

			if($eFinancialYear['status'] !== \financialYear\FinancialYear::CLOSE) {
				$h .= '<div class="util-annotation">'.s("Montants estimés à la date de clôture").'</div>';
			}

			$h .= \main\DesignUi::getRecord('<ul class="util-record-list">'.$items.'</ul>', fit: 'wide', class: 'mt-1');

		$h .= '</div>';

		return $h;

	}

	/** Les deux parts d'une cession partielle, chacune menant à l'autre. */
	private static function getSplit(Asset $eAsset): string {

		$h = '';

		// eAssetKept est posé sur la fiche d'origine et désigne la part restée au bilan : le message
		// décrivait la fille alors qu'il s'affiche sur la mère.
		if(($eAsset['eAssetKept'] ?? new Asset())->notEmpty()) {

			$h .= '<div class="util-block-info">';
			$h .= '<h4>'.s("Cession partielle").'</h4>';
				$h .= s("Une part de cette immobilisation a été cédée. Le solde reste au bilan sur l'immobilisation {name}.", [
					'name' => self::getAssetLink($eAsset['eAssetKept']),
				]);
			$h .= '</div>';

		}

		if(($eAsset['splitFrom'] ?? new Asset())->notEmpty()) {

			$h .= '<div class="util-block-info">';
			$h .= '<h4>'.s("Part conservée").'</h4>';
				$h .= s("Cette immobilisation est la part restée au bilan après la cession partielle de l'immobilisation {name}.", [
					'name' => self::getAssetLink($eAsset['splitFrom']),
				]);
			$h .= '</div>';

		}

		return $h;

	}

	/** La date de la valeur nette comptable de la fiche : sa sortie, ou la fin du dernier exercice doté, NULL sans aucun des deux. */
	private static function getNetValueDate(Asset $eAsset): ?string {

		if($eAsset['endedDate'] !== NULL) {
			return $eAsset['endedDate'];
		}

		$date = NULL;

		foreach($eAsset['cAmortization'] as $eAmortization) {

			if($eAmortization['financialYear']->notEmpty()) {
				$date = max($date, $eAmortization['financialYear']['endDate']);
			}

		}

		return $date;

	}

	/** La date de mise en service, modifiable sur place tant que la fiche l'accepte, NULL sans date. */
	private static function getStartDate(\structure\Structure $eStructure, Asset $eAsset): ?string {

		if($eAsset['startDate'] === NULL) {
			return NULL;
		}

		$date = \util\DateUi::numeric($eAsset['startDate'], \util\DateUi::DATE);

		if($eAsset->acceptUpdateStartDate() === FALSE) {
			return $date;
		}

		$eAsset->setQuickAttribute('structure', $eStructure['id']);
		$eAsset->setQuickAttribute('property', 'startDate');

		return $eAsset->quick('startDate', $date);

	}

	/** La valeur d'acquisition, qui dit à sa suite si elle comprend la TVA quand la page l'a préparé (`AssetLib::prepareValueVat()`). */
	private static function getValue(Asset $eAsset): string {

		$value = \util\TextUi::money($eAsset['value']);

		return '<span class="util-unit">'.match($eAsset['isValueExcludingVat'] ?? NULL) {
			TRUE => s("{value} HT", $value),
			FALSE => s("{value} TTC", $value),
			NULL => $value,
		}.'</span>';

	}

	/**
	 * La part cédée d'une cession partielle. La fiche garde la valeur du bien entier, celle qui vaut pour les exercices
	 * antérieurs à la cession. Sans ce rappel, elle contredirait le registre de l'exercice de sortie, qui ne compte plus
	 * que la part cédée.
	 */
	private static function getDisposedValue(Asset $eAsset): string {

		if(($eAsset['disposedValue'] ?? NULL) === NULL) {
			return '';
		}

		return '<div class="util-annotation">'.s("dont {value} cédés, le solde étant porté par la part conservée", \util\TextUi::money($eAsset['disposedValue'])).'</div>';

	}

	/**
	 * Le champ « TVA déduite » dans un état de `Asset::getAcquisitionVatState()`, avec l'aide de cet état. `$reason` dit pourquoi la
	 * réponse est connue, ou ce que l'origine de la fiche apprend sur elle quand la question est posée.
	 */
	public static function getAcquisitionVatField(\util\FormUi $form, Asset $eAsset, string $state, string $reason = ''): string {

		$values = self::p('acquisitionVat')->values;

		$getRadios = fn(array $values): string => $form->radios('acquisitionVat', $values, $eAsset['acquisitionVat'], ['required' => TRUE]);
		$getAnswer = fn(bool $answer): string => $form->hidden('acquisitionVat', $answer ? '1' : '0').'<div class="form-info-ancestor"><b>'.$values[$answer].'</b></div>';

		$resale = \util\FormUi::info(s("Lorsque la TVA a été déduite lors de l'acquisition, vous devrez la collecter si vous revendez l'immobilisation."));
		$notSubject = \util\FormUi::info(s("À la date d'acquisition de l'immobilisation, votre structure n'était pas redevable de la TVA."));

		return match($state) {
			Asset::ACQUISITION_VAT_ASKED => $getRadios($values).$reason.$resale,
			Asset::ACQUISITION_VAT_STORED => $getRadios(array_intersect_key($values, [FALSE => TRUE, $eAsset['acquisitionVat'] ?? '' => TRUE])).$notSubject,
			Asset::ACQUISITION_VAT_NOT_SUBJECT => $getAnswer(FALSE).$notSubject,
			Asset::ACQUISITION_VAT_KNOWN => $getAnswer($eAsset['acquisitionVat']).$reason.($eAsset['acquisitionVat'] ? $resale : ''),
		};

	}

	/**
	 * La réponse à « TVA déduite », modifiable sur place tant que la fiche l'accepte. NULL quand la fiche ne
	 * la montre pas (`Asset::getAcquisitionVatState()`).
	 */
	private static function getAcquisitionVat(Asset $eAsset): ?string {

		if($eAsset->getAcquisitionVatState() === Asset::ACQUISITION_VAT_HIDDEN) {
			return NULL;
		}

		$value = self::p('acquisitionVat')->values[$eAsset['acquisitionVat'] ?? ''];

		if($eAsset->acceptUpdateAcquisitionVat() === FALSE) {
			return $value;
		}

		$eAsset->setQuickAttribute('structure', \structure\Structure::getConnected()['id']);
		$eAsset->setQuickAttribute('property', 'acquisitionVat');

		return $eAsset->quick('acquisitionVat', $value);

	}

	/**
	 * La durée qu'une fiche montre seule. Sans plan économique, c'est la durée fiscale, celle des amortissements réputés
	 * du livre des recettes (`Asset::fiscalMode.forced`).
	 */
	private static function getDurationProperty(Asset $eAsset): string {
		return $eAsset['economicDuration'] ? 'economicDuration' : 'fiscalDuration';
	}

	private static function getDuration(int $duration): string {
		return p("{value} mois", "{value} mois", $duration).($duration > 12 ? ' ('.s("soit {value}", self::getDurationInYears($duration)).')' : '');
	}

	/**
	 * Le motif dit ce que le statut ne distingue pas : un apport et un retrait sont tous deux SOLD. Les fiches sorties
	 * avant le champ n'en ont pas, d'où le statut.
	 */
	public static function getStatus(Asset $eAsset): string {

		$status = ($eAsset['disposalReason'] !== NULL)
			? self::getDisposalReasonLabel($eAsset, $eAsset['disposalReason'])
			: self::p('status')->values[$eAsset['status']];

		if($eAsset['endedDate'] !== NULL) {
			$status .= ' '.s("le {value}", \util\DateUi::numeric($eAsset['endedDate']));
		}

		return $status;

	}

	/**
	 * Le prix dont part le résultat de cession : celui d'une vente, d'un apport ou d'un retrait, et l'indemnité d'un
	 * sinistre. NULL pour un bien détenu et pour un rebut, qui n'en portent pas.
	 */
	private static function getAmountSold(Asset $eAsset): ?string {

		if(
			$eAsset['status'] !== Asset::SOLD and
			($eAsset['status'] !== Asset::SCRAPPED or $eAsset['amountSold'] === NULL)
		) {
			return NULL;
		}

		if($eAsset['isPriceMissing']) {
			return \util\TextUi::money(0.0).' <span class="color-muted">'.s("prix non saisi").'</span>';
		}

		return $eAsset['amountSold'] ? \util\TextUi::money($eAsset['amountSold']) : '';

	}

	/** Le libellé du panneau Céder (décision 17), le mot « cession » restant aux plus et moins-values, où il vaut au sens fiscal pour les trois motifs. */
	private static function getSummaryAmountSoldLabel(Asset $eAsset): string {

		return match($eAsset['disposalReason']) {
			Asset::CONTRIBUTION, Asset::WITHDRAWAL => new RegisterUi()->getDisposalAmountLabel($eAsset, $eAsset['disposalReason']),
			Asset::SALE, Asset::SCRAPPING, Asset::LOSS, NULL => self::getAmountSoldLabel($eAsset),
		};

	}

	private static function getAncillaryLabel(\structure\Structure $eStructure): string {
		return s("Activité annexe sur l'exercice {value}", \financialYear\FinancialYearUi::getYear($eStructure['eFinancialYear'])).\account\AncillaryUi::getBetaStamp();
	}

	private static function getAncillary(\structure\Structure $eStructure, Asset $eAsset): string {

		$value = AncillaryUi::getValue($eAsset['eAncillary'], $eStructure['eFinancialYear']);

		return $eAsset['canUpdateAncillary'] ? '<a href="'.AncillaryUi::url($eStructure, $eAsset).'" class="util-quick">'.$value.'</a>' : $value;

	}

	/**
	 * La plus-value ou la moins-value fiscale de la fiche sortie, sous son résumé (`AssetLib::prepareSummary()`).
	 */
	public function getFiscalDisposal(\structure\Structure $eStructure, Asset $eAsset, array $exemption): string {

		$disposal = $eAsset['disposalFiscal'];

		if($this->hasFiscalDisposal($disposal) === FALSE) {
			return '';
		}

		$h = '<h3 class="mt-2">'.$this->getFiscalDisposalTitle($disposal).'</h3>';
		$h .= $this->getFiscalDisposalValues($eStructure, $eAsset, $disposal, $eAsset['fiscalNetValue'], $eAsset['fiscalNetValueCalculation']);
		$h .= $this->getFiscalExemption($eStructure, $exemption, TRUE);

		return $h;

	}

	/**
	 * Le réintégré non déduit d'une fiche sortie pendant un exercice au micro : aucune liasse de cet exercice ne porte
	 * la déduction que la sortie en fait au réel (`\taxReturn\FixedAssetLib::getExcessReintegration()`), et la règle
	 * qui le déduirait reste à fixer (décidé le 2026-12-02). Le montant est celui que le cadre E retranche de la valeur
	 * nette fiscale.
	 */
	public function getReintegratedNotDeducted(Asset $eAsset): string {

		$eFinancialYear = $eAsset['eFinancialYearDisposal'];
		$disposal = $eAsset['disposalFiscal'];

		if(
			$eFinancialYear->empty() or
			$eFinancialYear->isMicro() === FALSE or
			$disposal === [] or
			$disposal['reintegrated'] <= 0.0
		) {
			return '';
		}

		$h = '<div class="util-block-info mt-1">';
			$h .= match($eFinancialYear['taxSystem']) {
				\financialYear\FinancialYear::MICRO_BA => s("Ce bien est sorti pendant un exercice au micro-BA, et son excédent réintégré de {value} n'est déduit sur aucune liasse.", \util\TextUi::money($disposal['reintegrated'])),
				\financialYear\FinancialYear::MICRO_ENTREPRISE => s("Ce bien est sorti pendant un exercice au régime micro-entreprise, et son excédent réintégré de {value} n'est déduit sur aucune liasse.", \util\TextUi::money($disposal['reintegrated'])),
			};
		$h .= '</div>';

		return $h;

	}

	/**
	 * L'exonération de la plus-value (`AssetLib::getFiscalExemption()`), en une phrase sous ses tuiles : en vert
	 * dès qu'une part est exonérée, en bleu sinon, puisque rien n'y est une erreur. Les boutons de saisie ne
	 * s'offrent que sur la fiche : au panneau, la cession n'est pas encore enregistrée.
	 */
	public function getFiscalExemption(\structure\Structure $eStructure, array $exemption, bool $hasButtons): string {

		if($exemption === []) {
			return '';
		}

		$link = ($exemption['url'] === NULL) ? '<span>' : '<a href="'.encode($exemption['url']).'" target="_blank">';

		if($exemption['rate'] !== NULL and $exemption['rate'] > 0.0) {
			return '<div class="util-block-success mt-1">'.$this->getFiscalExemptionShare($exemption, $link).'</div>';
		}

		$years = $this->getFiscalExemptionYears($exemption['years']);
		$amount = ($exemption['receipts'] === NULL) ? NULL : \util\TextUi::money($exemption['receipts'], precision: 0);

		$text = match($exemption['reason']) {
			\taxReturn\ExemptionLib::ACTIVITY => s("Cette plus-value n'est pas exonérée. L'<link>article 151 septies du CGI</link> demande cinq ans d'activité, et la vôtre a commencé en {year}.", ['link' => $link, 'year' => $exemption['startedAt']]),
			\taxReturn\ExemptionLib::RECEIPTS => s("Cette plus-value n'est pas exonérée. L'<link>article 151 septies du CGI</link> demande des recettes inférieures à {limit} en moyenne, et les vôtres sont de {amount} en moyenne en {years}.", ['link' => $link, 'limit' => \util\TextUi::money(\taxReturn\ExemptionLib::PARTIAL_LIMIT, precision: 0), 'amount' => $amount, 'years' => $years]),
			\taxReturn\ExemptionLib::RECEIPTS_MISSING => $this->getFiscalExemptionReceiptsMissing($exemption, $link, $hasButtons),
			\taxReturn\ExemptionLib::STARTED_AT_MISSING => s("L'exonération prévue à l'<link>article 151 septies du CGI</link> suppose au moins cinq ans d'activité. Il manque l'année de création de votre structure pour en tenir compte.", ['link' => $link]),
			\taxReturn\ExemptionLib::ACTIVITY_UNDECIDED => s("L'exonération (<link>article 151 septies du CGI</link>) demande cinq ans d'activité à la clôture de l'exercice, le {endDate}. Votre structure, créée en {year}, les atteint si son activité a commencé au plus tard le {limitDate}. Sinon, cette plus-value n'est pas exonérée.", ['link' => $link, 'endDate' => \util\DateUi::numeric($exemption['endDate'], \util\DateUi::DATE), 'year' => $exemption['startedAt'], 'limitDate' => \util\DateUi::numeric($exemption['limitDate'], \util\DateUi::DATE)]),
			\taxReturn\ExemptionLib::ANCILLARY => s("L'exonération (<link>article 151 septies du CGI</link>) dépend de vos recettes de {years}, qui ne sont pas calculées à cause de votre activité annexe (article 75 du CGI).", ['link' => $link, 'years' => $years]).$this->getFiscalExemptionTaxReturn($exemption),
			\taxReturn\ExemptionLib::DEP => s("Cette plus-value n'est peut-être pas exonérée (<link>article 151 septies du CGI</link>). Une déduction pour épargne de précaution, pour investissement ou pour aléas a été réintégrée sur l'exercice d'acquisition de ce bien. Si c'est une déduction pour épargne de précaution, un matériel roulant cédé dans les deux ans est exclu de l'exonération (article 73 du CGI, II, 4), sauf départ à la retraite, transmission à titre gratuit, apport de l'exploitation ou d'une branche complète d'activité à une société, dissolution ou décès.", ['link' => $link]).$this->getFiscalExemptionTaxReturn($exemption),
			\taxReturn\ExemptionLib::DEP_UNREAD => s("Cette plus-value n'est peut-être pas exonérée (<link>article 151 septies du CGI</link>). Ce bien a été acquis sur un exercice qui n'est pas dans {siteName}, et un matériel roulant cédé dans les deux ans de son acquisition est exclu de l'exonération si une déduction pour épargne de précaution a été réintégrée sur cet exercice (article 73 du CGI, II, 4), sauf départ à la retraite, transmission à titre gratuit, apport de l'exploitation ou d'une branche complète d'activité à une société, dissolution ou décès.", ['link' => $link]).$this->getFiscalExemptionTaxReturn($exemption),
		};

		$buttons = '';

		if($exemption['reason'] === \taxReturn\ExemptionLib::STARTED_AT_MISSING) {

			if($hasButtons and $exemption['canWriteStartedAt']) {
				$buttons .= '<a href="'.\structure\StructureUi::urlStructureGeneral($eStructure).'" class="btn btn-outline-primary btn-sm">'.s("Renseigner l'année de création").'</a>';
			} else if($exemption['canWriteStartedAt']) {
				$text .= ' '.s("Vous pourrez la renseigner depuis la fiche de l'immobilisation, une fois la cession enregistrée.");
			} else if($exemption['isStructureManager'] === FALSE) {
				$text .= ' '.s("Seule une personne qui gère la structure peut la renseigner.");
			}

		} else if($hasButtons and $exemption['reason'] === \taxReturn\ExemptionLib::RECEIPTS_MISSING) {

			foreach($exemption['yearsWritable'] as $year) {
				$buttons .= '<a href="'.\financialYear\IncomeUi::url($year).'" class="btn btn-outline-primary btn-sm">'.s("Saisir les recettes de {year}", ['year' => $year]).'</a> ';
			}

		}

		if($hasButtons and $exemption['canTaxReturn']) {
			$buttons .= '<a href="'.\taxReturn\TaxReturnUi::url($eStructure, $exemption['eFinancialYear']).'" class="btn btn-outline-primary btn-sm">'.s("Ouvrir la liasse fiscale").'</a>';
		}

		$h = '<div class="util-block-info mt-1">';
			$h .= $text;
			if($buttons !== '') {
				$h .= '<div class="mt-1">'.$buttons.'</div>';
			}
		$h .= '</div>';

		return $h;

	}

	/**
	 * La part exonérée, avec sa raison. Une part entre les deux seuils se lit avec les recettes qui la fixent, et
	 * s'arrondit vers le bas : « 100 % » ne sort que d'une exonération totale.
	 */
	private function getFiscalExemptionShare(array $exemption, string $link): string {

		$years = $this->getFiscalExemptionYears($exemption['years']);
		$amount = ($exemption['receipts'] === NULL) ? NULL : \util\TextUi::money($exemption['receipts'], precision: 0);

		if($exemption['rate'] === 1.0) {

			if($exemption['isLand']) {
				return s("Cette plus-value est exonérée d'impôt sur le revenu en totalité (<link>article 151 septies du CGI</link>), sauf si cette parcelle est un terrain à bâtir.", ['link' => $link]);
			} else if($exemption['reason'] === \taxReturn\ExemptionLib::LOSS) {
				return s("Cette plus-value est exonérée d'impôt sur le revenu en totalité (<link>article 151 septies du CGI</link>), un sinistre n'exigeant pas cinq ans d'activité.", ['link' => $link]);
			} else if($exemption['reason'] === \taxReturn\ExemptionLib::RECEIPTS) {
				return s("Cette plus-value est exonérée d'impôt sur le revenu en totalité (<link>article 151 septies du CGI</link>), votre activité ayant au moins cinq ans et vos recettes de {years} étant de {amount} en moyenne.", ['link' => $link, 'years' => $years, 'amount' => $amount]);
			} else {
				return s("Cette plus-value est exonérée d'impôt sur le revenu en totalité (<link>article 151 septies du CGI</link>), votre activité ayant au moins cinq ans.", ['link' => $link]);
			}

		}

		// Le taux porte quatre décimales, donc deux une fois en pourcentage : l'arrondi à deux retire l'erreur du
		// calcul flottant (0,29 * 100 vaut 28,999…) avant l'arrondi vers le bas. Sous 1 %, cet arrondi écrirait le zéro
		// d'une exonération qui s'applique.
		$percent = round($exemption['rate'] * 100, 2);

		$arguments = [
			'link' => $link,
			'rate' => ($percent < 1) ? '&lt;&nbsp;'.\util\TextUi::pc(1) : \util\TextUi::pc(floor($percent)),
			'years' => $years,
			'amount' => $amount,
			'total' => \util\TextUi::money(\taxReturn\ExemptionLib::TOTAL_LIMIT, precision: 0),
			'partial' => \util\TextUi::money(\taxReturn\ExemptionLib::PARTIAL_LIMIT, precision: 0),
		];

		if($exemption['rate'] === 0.5) {

			if($exemption['isLand']) {
				return s("La moitié de cette plus-value est exonérée d'impôt sur le revenu (<link>article 151 septies du CGI</link>), vos recettes de {years} étant de {amount} en moyenne, entre {total} et {partial}, sauf si cette parcelle est un terrain à bâtir.", $arguments);
			} else if($exemption['reason'] === \taxReturn\ExemptionLib::LOSS) {
				return s("La moitié de cette plus-value est exonérée d'impôt sur le revenu (<link>article 151 septies du CGI</link>), un sinistre n'exigeant pas cinq ans d'activité, et vos recettes de {years} étant de {amount} en moyenne, entre {total} et {partial}.", $arguments);
			} else {
				return s("La moitié de cette plus-value est exonérée d'impôt sur le revenu (<link>article 151 septies du CGI</link>), vos recettes de {years} étant de {amount} en moyenne, entre {total} et {partial}.", $arguments);
			}

		}

		if($exemption['isLand']) {
			return s("{rate} de cette plus-value est exonérée d'impôt sur le revenu (<link>article 151 septies du CGI</link>), vos recettes de {years} étant de {amount} en moyenne, entre {total} et {partial}, sauf si cette parcelle est un terrain à bâtir.", $arguments);
		} else if($exemption['reason'] === \taxReturn\ExemptionLib::LOSS) {
			return s("{rate} de cette plus-value est exonérée d'impôt sur le revenu (<link>article 151 septies du CGI</link>), un sinistre n'exigeant pas cinq ans d'activité, et vos recettes de {years} étant de {amount} en moyenne, entre {total} et {partial}.", $arguments);
		} else {
			return s("{rate} de cette plus-value est exonérée d'impôt sur le revenu (<link>article 151 septies du CGI</link>), vos recettes de {years} étant de {amount} en moyenne, entre {total} et {partial}.", $arguments);
		}

	}

	/**
	 * Une année civile sans exercice se saisit, depuis la fiche seulement, et par qui peut saisir les recettes
	 * de l'année (`yearsWritable`) ; les autres (`yearsUnwritable`) laissent la part exonérée à la déclaration. Un
	 * exercice décalé qui manque ne se remplace par aucune saisie, qui porte sur une année civile. Une seule année
	 * manquante se nomme après les deux, dont la moyenne dépend.
	 */
	private function getFiscalExemptionReceiptsMissing(array $exemption, string $link, bool $hasButtons): string {

		if($exemption['yearsMissing'] === []) {
			return s("L'exonération (<link>article 151 septies du CGI</link>) dépend des recettes de vos exercices clos en {years}, et certains de ces exercices ne sont pas dans {siteName}.", ['link' => $link, 'years' => $this->getFiscalExemptionYears($exemption['years'])]).$this->getFiscalExemptionTaxReturn($exemption);
		}

		if($exemption['yearsMissing'] === $exemption['years']) {
			$h = s("L'exonération (<link>article 151 septies du CGI</link>) dépend de vos recettes de {years}, qui ne sont pas dans {siteName}.", ['link' => $link, 'years' => $this->getFiscalExemptionYears($exemption['years'])]);
		} else {
			$h = s("L'exonération (<link>article 151 septies du CGI</link>) dépend de vos recettes de {years}, et celles de {missing} ne sont pas dans {siteName}.", ['link' => $link, 'years' => $this->getFiscalExemptionYears($exemption['years']), 'missing' => $this->getFiscalExemptionYears($exemption['yearsMissing'])]);
		}

		if($exemption['yearsWritable'] === []) {
			$h .= $this->getFiscalExemptionTaxReturn($exemption);
		} else if($hasButtons === FALSE and $exemption['yearsWritable'] === $exemption['yearsMissing']) {
			$h .= ' '.s("Vous pourrez les saisir depuis la fiche de l'immobilisation, une fois la cession enregistrée.");
		} else if($hasButtons === FALSE) {
			$h .= ' '.s("Vous pourrez saisir celles de {written} depuis la fiche de l'immobilisation, une fois la cession enregistrée. Celles de {other} ne peuvent pas être saisies dans {siteName}.", ['written' => $this->getFiscalExemptionYears($exemption['yearsWritable']), 'other' => $this->getFiscalExemptionYears($exemption['yearsUnwritable'])]).$this->getFiscalExemptionTaxReturn($exemption);
		} else if($exemption['yearsWritable'] === $exemption['yearsMissing']) {
			$h .= ' '.s("Saisissez-les.");
		} else {
			$h .= ' '.s("Saisissez celles de {written}. Celles de {other} ne peuvent pas être saisies dans {siteName}.", ['written' => $this->getFiscalExemptionYears($exemption['yearsWritable']), 'other' => $this->getFiscalExemptionYears($exemption['yearsUnwritable'])]).$this->getFiscalExemptionTaxReturn($exemption);
		}

		return $h;

	}

	/**
	 * Ce que Ouvretaferme ne tranche pas laisse la part exonérée à la déclaration de résultats de l'exercice de la
	 * cession (`ExemptionLib::applyLinks()`). Quand les cases de sa liasse s'écrivent par qui consulte, ses deux
	 * cases d'exonération, pré-calculées, acceptent une saisie à la main.
	 */
	private function getFiscalExemptionTaxReturn(array $exemption): string {

		if($exemption['canTaxReturn']) {
			return ' '.s("Saisissez la part exonérée dans la liasse fiscale.");
		} else if($exemption['isLeftToTaxReturn']) {
			return ' '.s("Indiquez la part exonérée sur votre déclaration de résultats.");
		} else {
			return '';
		}

	}

	private function getFiscalExemptionYears(array $years): string {

		return match(count($years)) {
			1 => (string)$years[0],
			2 => s("{first} et {second}", ['first' => $years[0], 'second' => $years[1]]),
		};

	}

	/**
	 * Une cession à résultat nul n'a rien à déclarer, sauf la reprise de provision d'un titre
	 * (`\taxReturn\FixedAssetLib::classifyAsset()`).
	 */
	public function hasFiscalDisposal(array $disposal): bool {

		return (
			$disposal !== [] and
			$disposal['hasToDeclare']
		);

	}

	/** Le sens du résultat, reprise de la provision d'un titre comprise (`\taxReturn\FixedAssetLib::getProvisions()`). */
	public function getFiscalDisposalTitle(array $disposal): string {

		if($disposal['isClassified'] === FALSE) {
			return s("Plus-value ou moins-value fiscale");
		} else if($disposal['resultWithRecovery'] < 0) {
			return s("Moins-value fiscale");
		} else {
			return s("Plus-value fiscale");
		}

	}

	/**
	 * Une tuile par part non nulle, la valeur nette fiscale au-dessus quand elle diffère de la valeur
	 * nette comptable, avec ce qui la donne quand la sortie est au livre des recettes
	 * (`AssetLib::getFiscalNetValueCalculation()`). Une cession que la règle ne classe pas dit ce qui
	 * manque à la fiche.
	 */
	public function getFiscalDisposalValues(\structure\Structure $eStructure, Asset $eAsset, array $disposal, ?float $fiscalNetValue, ?array $fiscalNetValueCalculation = NULL): string {

		if($disposal['isClassified'] === FALSE) {
			return $this->getFiscalDisposalUnclassified($eStructure, $eAsset, $disposal);
		}

		$h = '';

		if($fiscalNetValueCalculation !== NULL) {
			$h .= '<dl class="util-presentation util-presentation-1 mb-1">';
				$h .= '<dt>'.s("Valeur d'acquisition").'</dt>';
				$h .= '<dd>'.\util\TextUi::money($fiscalNetValueCalculation['value']).'</dd>';
				$h .= '<dt>'.s("Amortissements linéaires réputés").'</dt>';
				$h .= '<dd>'.\util\TextUi::money($fiscalNetValueCalculation['reputed']).'</dd>';
				$h .= '<dt>'.s("Valeur nette fiscale").'</dt>';
				$h .= '<dd>'.\util\TextUi::money($fiscalNetValueCalculation['netValue']).'</dd>';
			$h .= '</dl>';
		} else if($fiscalNetValue !== NULL) {
			$h .= '<dl class="util-presentation util-presentation-2 mb-1">';
				$h .= '<dt>'.s("Valeur nette fiscale").'</dt>';
				$h .= '<dd>'.\util\TextUi::money($fiscalNetValue).'</dd>';
			$h .= '</dl>';
		}

		$figures = [];

		foreach($disposal['amounts'] as $key => $amount) {

			if($amount === 0.0) {
				continue;
			}

			$figures[] = \main\DesignUi::getFigure(\util\TextUi::money($amount), $this->getFiscalDisposalLabel($key), labelTop: TRUE);

		}

		if($disposal['provisionRecovery'] > 0.0) {
			$figures[] = \main\DesignUi::getFigure(\util\TextUi::money($disposal['provisionRecovery']), s("Reprise de provision à long terme"), labelTop: TRUE);
		}

		$h .= \main\DesignUi::getFigures($figures, 'mb-0', '2');

		return $h;

	}

	private function getFiscalDisposalLabel(string $key): string {

		return match($key) {
			\taxReturn\FixedAssetLib::SHORT_GAIN => s("Plus-value à court terme"),
			\taxReturn\FixedAssetLib::LONG_GAIN => s("Plus-value à long terme"),
			\taxReturn\FixedAssetLib::SHORT_LOSS => s("Moins-value à court terme"),
			\taxReturn\FixedAssetLib::LONG_LOSS => s("Moins-value à long terme"),
		};

	}

	/**
	 * Les trois motifs de la liasse (`\taxReturn\FixedAssetUi`), dans son ordre, pour que la fiche et le
	 * cadre E disent la même chose d'un même bien (décision 6) : la durée fiscale quand les amortissements
	 * réputés ne se calculent pas, puis le prix, puis la date d'entrée, sans laquelle la durée de détention
	 * ne se calcule pas.
	 */
	private function getFiscalDisposalUnclassified(\structure\Structure $eStructure, Asset $eAsset, array $disposal): string {

		// La modification de la fiche reprend la durée fiscale et les deux dates, pas le prix d'un bien
		// sorti, qui ne se saisit qu'à sa cession.
		if($disposal['isReputedDurationMissing']) {
			$reason = s("durée fiscale absente");
			$message = s("Ce bien a été détenu pendant un exercice au micro ou au livre des recettes, où ses amortissements sont réputés linéaires sur sa durée fiscale. Sans cette durée, sa plus-value ou sa moins-value n'est pas calculable.").' '.(
				// Au livre, le mode fiscal est linéaire d'office et ne se choisit pas (`Asset::fiscalMode.forced`)
				$eStructure['eFinancialYear']->isCashReceipts() ?
					s("Saisissez sa durée fiscale sur la fiche.") :
					s("Choisissez le mode fiscal « Linéaire » et une durée fiscale sur la fiche.")
			);
			$isUpdate = TRUE;
		} else if($disposal['price'] === NULL) {
			$reason = s("prix de cession absent");
			$message = s("Aucun prix de cession n'est saisi pour ce bien, et sa plus-value ou sa moins-value n'est pas calculable sans lui.");
			$isUpdate = FALSE;
		} else {
			$reason = s("date d'entrée absente");
			$message = s("Ni la date d'acquisition ni la date de mise en service de ce bien ne sont saisies sur sa fiche. Sa durée de détention, qui décide du court ou du long terme, n'est pas calculable sans elles.");
			$isUpdate = TRUE;
		}

		$h = '<p><span class="util-not-auto">'.s("À classer").'</span> <span class="color-muted">'.$reason.'</span></p>';

		$h .= '<div class="util-block-info">';
			$h .= $message;
			if($isUpdate and $eAsset->assertUpdateFiscal()) {
				$h .= ' <a href="'.\structure\StructureUi::urlConnected('/asset/:updateFiscal', $eStructure).'&id='.$eAsset['id'].'">'.s("Modifier l'immobilisation").'</a>';
			}
		$h .= '</div>';

		return $h;

	}

	public function title(Asset $eAsset, bool $showName = TRUE): string {

		if($eAsset->isInProgress()) {
			if($showName) {
				return s("Fiche de l'immobilisation en cours {value}", $this->getTitleName($eAsset));
			}
			return s("Fiche de l'immobilisation en cours");
		}

		if(\asset\AssetLib::isGrant($eAsset['accountLabel'])) {
			if($showName) {
				return s("Fiche de la subvention {value}", $this->getTitleName($eAsset));
			}
			return s("Fiche de la subvention");
		}

		if($showName) {
			return s("Fiche de l'immobilisation {value}", $this->getTitleName($eAsset));
		}

		return s("Fiche de l'immobilisation");
	}

	protected function getTitleName(Asset $eAsset): string {
		return '<b>'.encode($eAsset['description']).'</b>';
	}

	public function getDocumentTitle(Asset $eAsset): string {

		if($eAsset->isInProgress()) {
			return s("Fiche de l'immobilisation en cours {value}", $eAsset['description']);
		}

		if(\asset\AssetLib::isGrant($eAsset['accountLabel'])) {
			return s("Fiche de la subvention {value}", $eAsset['description']);
		}

		return s("Fiche de l'immobilisation {value}", $eAsset['description']);

	}


	/**
	 * Une subvention d'équipement se date de la décision qui l'attribue (BOI-BIC-PDSTK-10-30-10-20 § 90), et non
	 * d'un achat : c'est cette date qui la range dans un exercice, et au micro-BA quand cet exercice l'est.
	 * Le describer garde le libellé d'un bien, que la référence de l'API lit sans élément : chaque
	 * formulaire de \asset\RegisterUi pose celui-ci par le rappel de son champ.
	 */
	public static function getAcquisitionDateLabel(Asset $eAsset): string {

		$eAsset->expects(['isGrant']);

		return match($eAsset['isGrant']) {
			TRUE => s("Date de la décision d'attribution"),
			FALSE => s("Date d'acquisition"),
		};

	}

	public function getHeader(Asset $eAsset): string {

		$name = encode($eAsset['description']);

		if($eAsset->assertUpdate()) {

			$eAsset->setQuickAttribute('structure', \structure\Structure::getConnected()['id']);
			$eAsset->setQuickAttribute('property', 'description');
			$name = '<a class="util-quick" '.$eAsset->getQuickAttributes('description').'>'.$name.'</a>';

		}

		return \main\DesignUi::getPageHeader(
			'<b>'.$name.'</b>',
			context: $this->title($eAsset, FALSE),
			back: NULL
		);

	}

	/** Les gestes de la fiche, les courants en disques et les autres sous « Plus d'actions ». */
	public function getUpdate(Asset $eAsset): string {

		$eStructure = \structure\Structure::getConnected();
		$discs = '';
		$items = '';
		$danger = '';

		// Les questions de la route `update` : une fiche sortie s'y refuse (acceptUpdate()), une fiche dotée ou dépréciée aussi
		// (acceptUpdateReopened()). Une fiche que seul un bilan clos fige garde l'entrée, qui dit comment la corriger.
		if($eAsset->assertUpdate() and $eAsset->acceptUpdateReopened()) {

			$cFinancialYearClosed = $eAsset->getClosedBalanceFinancialYears();

			// La clé numérique pose l'attribut tel quel : son message est déjà du HTML
			$attributes = $cFinancialYearClosed->notEmpty()
				? ['data-alert="'.$this->getClosedBalance($eAsset, $cFinancialYearClosed).'"']
				: ['href' => \structure\StructureUi::urlConnected('/asset/:update', $eStructure).'&id='.$eAsset['id']];

			if($eAsset->isInProgress()) {
				$items .= '<a '.attrs($attributes + ['class' => 'dropdown-item']).'>'.s("Modifier l'immobilisation en cours").'</a>';
			} else {
				$discs .= \main\DesignUi::getDiscLink(s("Modifier l'immobilisation"), 'pencil', $attributes);
			}

		}

		if($eAsset['canExpense']) {
			$discs .= new ExpenseUi()->getCreateDisc($eAsset);
		}

		if($eAsset->canWrite() and $eAsset->acceptDispose()) {
			$discs .= \main\DesignUi::getDiscLink(s("Céder l'immobilisation"), 'box-arrow-right', ['href' => \structure\StructureUi::urlConnected('/asset/:dispose', $eStructure).'&id='.$eAsset['id']]);
		}

		// Un bien dont le plan est terminé reste au bilan pour sa valeur résiduelle : il se déprécie et
		// se reprend encore, comme un bien en service (`Asset::acceptDepreciate()`).
		$depreciations = '';

		if($eAsset['canDepreciate']) {

			$depreciate = '<a href="'.\structure\StructureUi::urlConnected('/asset/depreciation:create', $eStructure).'&asset='.$eAsset['id'].'" class="dropdown-item">';
				$depreciate .= s("Constater une dépréciation");
			$depreciate .= '</a>';

			$depreciations .= $depreciate;

		}

		if($eAsset['canRecover']) {

			$recover = '<a href="'.\structure\StructureUi::urlConnected('/asset/recovery:create', $eStructure).'&asset='.$eAsset['id'].'" class="dropdown-item">';
				$recover .= s("Reprendre une dépréciation");
			$recover .= '</a>';

			$depreciations .= $recover;

		}

		$ancillary = '';

		if($eAsset['canUpdateAncillary'] ?? FALSE) {
			$ancillary = '<a href="'.AncillaryUi::url($eStructure, $eAsset).'" class="dropdown-item">'.AncillaryUi::getMenuEntry($eAsset['eAncillary']).\account\AncillaryUi::getBetaStamp().'</a>';
		}

		if($eAsset['status'] === Asset::ONGOING or ($eAsset->isInProgress() /*and $eAsset['status'] === Asset::WAITING*/)) {

			if($eAsset->isInProgress() and $eAsset->acceptUpdateAll()) {

				$transform = '<a href="'.\structure\StructureUi::urlConnected('/asset/:create', $eStructure).'&assetInProgress='.$eAsset['id'].'" class="dropdown-item">';
					$transform .= s("Mettre en service");
				$transform .= '</a>';
				$items .= $transform;

			}

			if($eAsset['canRevise']) {

				$revise = '<a href="'.\structure\StructureUi::urlConnected('/asset/revision:create', $eStructure).'&asset='.$eAsset['id'].'" class="dropdown-item">';
					$revise .= s("Modifier la durée d'amortissement");
				$revise .= '</a>';

				$items .= $revise;

			}

			$items .= $ancillary;

			if($eAsset['canAllocate']) {
				$discs .= \main\DesignUi::getDiscLink(s("Rattacher à une immobilisation"), 'link-45deg', ['href' => \structure\StructureUi::urlConnected('/asset/allocation:create', $eStructure).'&grant='.$eAsset['id']]);
			}

			$items .= $depreciations;

			if($eAsset['canDelete']) {

				$delete = '<a data-ajax="'.\structure\StructureUi::urlConnected('/asset/:doDelete', $eStructure).'" post-id="'.$eAsset['id'].'" post-origin="asset" class="dropdown-item" data-confirm="'.$this->getDeleteConfirm($eAsset).'">';
					if($eAsset->isInProgress()) {
						$delete .= s("Supprimer l'immobilisation en cours");
					} else {
						$delete .= s("Supprimer l'immobilisation");
					}
				$delete .= '</a>';

				$danger = '<div class="dropdown-subtitle">'.s("Zone de danger").'</div>'.$delete;

			}

		} else {

			$items .= $ancillary;

			$items .= $depreciations;

		}

		$discs .= \main\DesignUi::getDiscMore($items, $danger);

		return $discs === '' ? '' : '<div class="util-record-actions util-discs">'.$discs.'</div>';

	}

	/**
	 * Pourquoi la fiche ne se modifie plus et le geste qui reste. Rouvrir ne libère la fiche que si un seul exercice clos
	 * la fige : le plus ancien de deux ne se rouvre plus. L'erreur d'une part conservée est dans la vente, que
	 * rouvrir ne corrige pas. Le rattachement n'est proposé qu'à un bien sans amortissement : la
	 * base d'un bien amorti ne se dote plus, et il prend une subvention à contresens. La mise en service se corrige sur la
	 * fiche, sans rouvrir l'exercice dont le bilan est juste (`Asset::acceptUpdateStartDate()`).
	 */
	private function getClosedBalance(Asset $eAsset, \Collection $cFinancialYearClosed): string {

		$h = $eAsset['isGrant'] ?
			s("Cette subvention figure au bilan d'un exercice clôturé.") :
			s("Cette immobilisation figure au bilan d'un exercice clôturé.");
		$h .= ' ';

		if($eAsset->acceptUpdateStartDate()) {
			$h .= s("Vous pouvez encore changer sa date de mise en service.").' ';
		}

		if($eAsset['splitFrom']->empty() and $cFinancialYearClosed->count() === 1 and $cFinancialYearClosed->first()->acceptReOpen()) {
			return $h.s("Pour corriger la fiche, rouvrez l'exercice {year}.", ['year' => \financialYear\FinancialYearUi::getYear($cFinancialYearClosed->first())]);
		}

		if($eAsset['isGrant'] === FALSE and $eAsset['economicMode'] === Asset::WITHOUT) {
			return $h.s("Enregistrez la correction dans l'exercice en cours et rattachez cette écriture à la fiche en dépense complémentaire.");
		}

		return $h.s("Enregistrez la correction dans l'exercice en cours. La fiche gardera ses montants.");

	}

	/**
	 * La confirmation de suppression d'une fiche, la même depuis la fiche et depuis le registre des
	 * immobilisations en cours. La fiche doit porter ses écritures liées et son immobilisation en cours
	 * d'origine, que `Asset::getSelection()` charge.
	 */
	public function getDeleteConfirm(Asset $eAsset): string {

		// La phrase sur l'immobilisation en cours s'écrit deux fois : « De plus » ne suit que la phrase sur les écritures liées
		if($eAsset['cOperationAsset']->empty()) {

			$confirm = s("Confirmez-vous la suppression ?");

			if($eAsset['assetInProgress']->notEmpty()) {
				$confirm .= ' '.s("L'immobilisation en cours à l'origine de cette immobilisation sera à nouveau en cours.");
			}

		} else {

			$confirm = p(
				"Confirmez-vous la suppression ? L'écriture comptable liée n'aura plus de fiche d'immobilisation.",
				"Confirmez-vous la suppression ? Les écritures comptables liées n'auront plus de fiche d'immobilisation.",
				$eAsset['cOperationAsset']->count()
			);

			if($eAsset['assetInProgress']->notEmpty()) {
				$confirm .= ' '.s("De plus, l'immobilisation en cours à l'origine de cette immobilisation sera à nouveau en cours.");
			}

		}

		return $confirm;

	}

	public static function getAutocomplete(\structure\Structure $eStructure, Asset $eAsset, \Search $search = new \Search()): array {

		\Asset::css('media', 'media.css');

		$cumulatedAmortization = $eAsset->sumAmortizations();
		$itemHtml = '<div>';
			$itemHtml .= encode($eAsset['accountLabel'].' ' .$eAsset['description']);
			if(AssetLib::isInProgress($eAsset['accountLabel']) === FALSE) {
				$itemHtml .= '<div class="ml-1 util-annotation color-muted">'.s("Date d'acquisition : {value}", \util\DateUi::numeric($eAsset['acquisitionDate'])).'</div>';
			}
			if($eAsset['endedDate'] !== NULL) {
				$itemHtml .= '<div class="ml-1 util-annotation color-muted">'.s("Fin d'amortissement : {value}", \util\DateUi::numeric($eAsset['endedDate'])).'</div>';
			}
			$itemHtml .= '<div class="ml-1 util-annotation color-muted">'.s("Val. : {value} / Base amortissable : {base} / Amort. cumulés : {cumulated}", ['value' => \util\TextUi::money($eAsset['value']), 'base' => \util\TextUi::money(AssetLib::getAmortizableBase($eAsset, 'economic')), 'cumulated' => \util\TextUi::money($cumulatedAmortization)]).'</div>';
		$itemHtml .= '</div>';

		return [
			'value' => $eAsset['id'],
			'description' => $eAsset['description'],
			'structure' => $eStructure['id'],
			'itemHtml' => $itemHtml,
			'itemText' => $eAsset['accountLabel'].' '.$eAsset['description']
		];

	}

	/**
	 * Une cession dont la TVA attend son règlement, proposée sur la ligne 462 d'une affectation. Le tiers
	 * n'est pas redit, il est celui de la ligne, et le reste n'est montré que s'il diffère du prix.
	 */
	public static function getSettlementAutocomplete(\structure\Structure $eStructure, Asset $eAsset): array {

		$itemHtml = '<div>';
			$itemHtml .= encode($eAsset['accountLabel'].' '.$eAsset['description']);
			$sold = ['date' => \util\DateUi::numeric($eAsset['endedDate']), 'amount' => \util\TextUi::money($eAsset['amountIncludingVat'])];
			$itemHtml .= '<div class="ml-1 util-annotation color-muted">';
				if($eAsset['eFinancialYearSale']->isClosed()) {
					$itemHtml .= s("Vendue le {date} pour {amount} TTC, sur l'exercice {year} clos", $sold + ['year' => \financialYear\FinancialYearUi::getYear($eAsset['eFinancialYearSale'])]);
				} else {
					$itemHtml .= s("Vendue le {date} pour {amount} TTC", $sold);
				}
			$itemHtml .= '</div>';
			if($eAsset['amountLeft'] < $eAsset['amountIncludingVat']) {
				$itemHtml .= '<div class="ml-1 util-annotation color-muted">'.s("{amount} restent à régler", ['amount' => \util\TextUi::money($eAsset['amountLeft'])]).'</div>';
			}
		$itemHtml .= '</div>';

		return [
			'value' => $eAsset['id'],
			'description' => $eAsset['description'],
			'structure' => $eStructure['id'],
			'itemHtml' => $itemHtml,
			'itemText' => $eAsset['accountLabel'].' '.$eAsset['description']
		];

	}

	public function query(\PropertyDescriber $d, \structure\Structure $eStructure, bool $multiple = FALSE, array $query = [], ?string $action = NULL, \journal\Operation $eOperation = new \journal\Operation()): void {

		$d->prepend = \Asset::icon('house');
		$d->field = 'autocomplete';

		if($eOperation->empty() or AssetLib::isAsset($eOperation['accountLabel'])) {
			$d->placeholder ??= s("Commencez à saisir l'immobilisation...");
		} else {
			$d->placeholder ??= s("Commencez à saisir la subvention...");
		}
		$d->multiple = $multiple;

		$args = http_build_query($query);
		if($action !== NULL) {
			$args .= '&action='.urlencode($action);
		}
		if($eOperation->notEmpty()) {
			$args .= '&operation='.$eOperation['id'];
		}

		$d->autocompleteUrl = \structure\StructureUi::urlConnected('/asset/:query', $eStructure).'&'.$args;
		$d->autocompleteResults = function(Asset $e) use ($eStructure) {
			return self::getAutocomplete($eStructure, $e);
		};

	}

	/** Des titres ne se mettent pas au rebut : leur sortie sans prix est une annulation, à la liquidation de la société ou par une réduction de son capital à zéro. */
	public static function getDisposalReasonLabel(Asset $eAsset, string $disposalReason): string {

		if($disposalReason === Asset::SCRAPPING and $eAsset->isFinancial()) {
			return s("Titres annulés");
		}

		return self::p('disposalReason')->values[$disposalReason];

	}

	/** La vente de titres est exonérée de TVA (`AssetLib::isSaleTaxable()`) : son montant n'est pas hors taxe. */
	public static function getAmountSoldLabel(Asset $eAsset): string {

		return $eAsset->isFinancial() ? s("Montant de cession") : self::p('amountSold')->label;

	}

	/** Le résultat d'une cession, en plus-value, en moins-value, ou nul quand le prix égale la valeur nette comptable. */
	public static function getDisposalResultPresentation(float $result): string {

		[$label, $value] = self::getDisposalResult($result);

		return '<dt>'.$label.'</dt><dd>'.$value.'</dd>';

	}

	private static function getDisposalResult(float $result): array {

		if($result === 0.0) {
			return [s("Résultat de cession"), s("Nul")];
		}

		return [
			($result < 0) ? s("Moins-value de cession") : s("Plus-value de cession"),
			\util\TextUi::money(abs($result)),
		];

	}

	/** Le libellé de la fiche des titres reçus en échange d'un apport (`AssetLib::buildTitles()`). */
	public function getTitlesDescription(Asset $eAsset): string {

		return s("Titres reçus pour l'apport de {value}", $eAsset['description']);

	}

	public function getTranslation(string|int $class): string {

		return match($class) {
			'amortization' => s("Amortissement"),
			'asset' => s("Immobilisation"),
			'depreciation-asset' => s("Dépréciation des immobilisations"),
			'recovery-depreciation-asset' => s("Reprises sur dépréciations des immobilisations"),
			'recovery-depreciation-exceptional' => s("Reprises sur dépréciations exceptionnelles"),
			'depreciation-financial' => s("Dépréciation des titres"),
			'recovery-depreciation-financial' => s("Reprise sur dépréciation des titres"),
			\account\AccountSetting::INTANGIBLE_ASSETS_AMORTIZATION_CHARGE_CLASS => s("Dotation aux amortissements"),
			\account\AccountSetting::TANGIBLE_ASSETS_AMORTIZATION_CHARGE_CLASS => s("Dotation aux amortissements"),
			\account\AccountSetting::ASSETS_AMORTIZATION_CHARGE_CLASS => s("Dotation aux amortissements"),
			\account\AccountSetting::CHARGE_ASSET_NET_VALUE_CLASS => s("VNC d'immobilisation"),
			\account\AccountSetting::CHARGE_FINANCIAL_ASSET_NET_VALUE_CLASS => s("Valeur comptable des titres cédés"),
			\account\AccountSetting::EXCESS_AMORTIZATION_CHARGE_CLASS => s("Dotation aux amortissements dérogatoires"),
			\account\AccountSetting::EXCESS_AMORTIZATION_CLASS => s("Amortissements dérogatoires"),
			\account\AccountSetting::EXCESS_AMORTIZATION_RECOVERY_CLASS => s("Reprise sur amortissements dérogatoires"),
			\account\AccountSetting::DEPRECIATION_TRANSFER_CHARGE_CLASS => s("Dotation aux amortissements exceptionnels"),
			'depreciation-transfer' => s("Transfert de la dépréciation aux amortissements"),
			Asset::SCRAPPED => s("Mise au rebut"),
			Asset::SOLD => s("Vente"),
			Asset::SALE => s("Vente"),
			Asset::CONTRIBUTION => s("Apport en société"),
			Asset::WITHDRAWAL => s("Retrait dans le patrimoine privé"),
			Asset::SCRAPPING => s("Mise au rebut"),
			Asset::LOSS => s("Sinistre ou vol"),
			'in-progress-activation' => s("Mise en service"),
			'grant-recovery' => s("Quote-part de subvention virée au résultat"),
			'vat-reversal' => s("TVA antérieurement déduite à reverser"),
		};

	}

	/** Le libellé de la pièce d'un prix de cession : l'indemnité qu'un sinistre reçoit de l'assureur n'est pas une vente. */
	public function getSaleDocument(string $disposalReason): string {

		return match($disposalReason) {
			Asset::LOSS => s("Indemnité d'assurance"),
			Asset::SALE, Asset::CONTRIBUTION, Asset::WITHDRAWAL => $this->getTranslation($disposalReason),
		};

	}

	private static function getDurationInYears(int $duration): string {

		$years = floor($duration / 12);
		$months = ($duration % 12);

		if($months === 0) {
			return p("{years} an", "{years} ans", $years, ['years' => $years]);
		}
		return p("{years} an et {months} mois", "{years} ans et {months} mois", $years, ['years' => $years, 'months' => $months]);

	}

	/**
	 * Le libellé d'un montant compté en valeur d'acquisition, qui dit s'il comprend la TVA quand la page l'a
	 * préparé (`AssetLib::prepareValueVat()`). Un tableau qui réunit plusieurs fiches garde le libellé sans mention,
	 * comme le formulaire, où la déduction de la TVA se choisit sous le montant et peut encore changer.
	 */
	public static function getValueLabel(Asset $eAsset, string $property): string {

		return match($eAsset['isValueExcludingVat'] ?? NULL) {
			TRUE => match($property) {
				'value' => s("Valeur d'acquisition (HT)"),
				'amortizableBase' => s("Base amortissable (HT)"),
				'disposedValue' => s("Part de la valeur d'acquisition cédée (HT)"),
			},
			FALSE => match($property) {
				'value' => s("Valeur d'acquisition (TTC)"),
				'amortizableBase' => s("Base amortissable (TTC)"),
				'disposedValue' => s("Part de la valeur d'acquisition cédée (TTC)"),
			},
			NULL => match($property) {
				'value', 'amortizableBase' => self::p($property)->label,
				'disposedValue' => s("Part de la valeur d'acquisition cédée"),
			},
		};

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Asset::model()->describer($property, [
			'accountNumber' => s("Compte"),
			'accountLabel' => s("Numéro de compte"),
			'value' => s("Valeur d'acquisition"),
			'amortizableBase' => s("Base amortissable"),
			'type' => s("Type d'amortissement"),
			'economicMode' => s("Mode économique"),
			'economicDuration' => s("Durée économique"),
			'economicAmortization' => s("Montant déjà amorti à la reprise"),
			'excessAmortization' => s("Solde des amortissements dérogatoires à la reprise"),
			'reintegratedAmortization' => s("Excédent réintégré restant à déduire"),
			'fiscalMode' => s("Mode fiscal"),
			'fiscalDuration' => s("Durée fiscale"),
			'mode' => s("Mode"),
			'acquisitionDate' => s("Date d'acquisition"),
			'startDate' => s("Date de mise en service"),
			'duration' => s("Durée"),
			'status' => s("Statut d'amortissement"),
			'endDate' => s('Date de fin'),
			'resumeDate' => s('Date de reprise sur {siteName}'),
			'fiscalAmortizationBefore' => s("Cumul déduit"),
			'reputedFrom' => s("Réputé à partir du"),
			'description' => s('Libellé'),
			'residualValue' => s('Valeur résiduelle'),
			'resumeFinancialYear' => s("Exercice de reprise sur {siteName}"),
			'amountSold' => s("Montant de cession (HT)"),
			'indemnityDate' => s("Date d'accord de l'assureur"),
			'vatRate' => s("Taux de TVA de la vente"),
			'vatReversal' => s("TVA antérieurement déduite à reverser"),
			'acquisitionVat' => s("TVA déduite lors de l'acquisition ?"),
			'disposalReason' => s("Motif de sortie"),
			'thirdParty' => s("Tiers acquéreur"),
		]);

		switch($property) {

			case 'description':
				$d->quickTitle = s("Libellé de l'immobilisation");
				$d->quickTitleIsLabel = TRUE;
				break;

			case 'disposalReason':
				$d->values = [
					Asset::SALE => s("Vente"),
					Asset::CONTRIBUTION => s("Apport en société"),
					Asset::WITHDRAWAL => s("Retrait dans le patrimoine privé"),
					Asset::SCRAPPING => s("Mise au rebut"),
					Asset::LOSS => s("Sinistre ou vol"),
					// Proposé aux seules sociétés, à la place du retrait (`AssetLib::getDisposalReasons()`), et enregistré comme une vente
					Asset::ASSOCIATE => s("Reprise par un associé"),
				];
				break;

			case 'thirdParty':
				new \thirdParty\ThirdPartyUi()->query($d, GET('structure', 'structure\Structure'));
				break;

			case 'accountNumber':
				$d->wrapper = 'accountNumber';
				$d->autocompleteDefault = fn(Asset $e) => ($e->exists() ? $e['account?']()->fetch() : new \account\Account());
				$d->autocompleteBody = [
					'classPrefixes' => [\account\AccountSetting::ASSET_GENERAL_CLASS, \account\AccountSetting::GRANT_ASSET_CLASS],
					'classPrefixExclude' => \account\AccountSetting::IN_PROGRESS_ASSETS_CLASS,
				];
				new \account\AccountUi()->query($d, GET('structure', 'structure\Structure'));
				break;

			case 'accountLabel':
				$d->autocompleteBody = function(\util\FormUi $form, Asset $e) {
					return [
					];
				};
				$d->wrapper = 'accountLabel';
				$d->after = \util\FormUi::info(s("Rempli d'après le compte choisi ; à changer seulement si vous tenez un sous-compte plus détaillé."));
				new \account\AccountUi()->queryLabel($d, GET('structure', 'structure\Structure'), query: GET('query'));
				break;

			case 'acquisitionDate' :
			case 'startDate' :
			case 'reputedFrom' :
				$d->prepend = \Asset::icon('calendar-date');
				break;

			case 'value':
				$d->field = 'calculation';
				$d->unit = s("€");
				break;

			case 'economicAmortization':
				$d->unit = s("€");
				$d->after = \util\FormUi::info(s("Ce qui a déjà été amorti au premier jour de l'exercice de reprise, hors de {siteName}."));
				break;

			case 'fiscalAmortizationBefore':
				$d->unit = s("€");
				$d->after = \util\FormUi::info(s("Le total des amortissements déduits fiscalement pour ce bien avant le régime réputé."));
				break;

			case 'excessAmortization':
				$d->unit = s("€");
				$d->after = \util\FormUi::info(s("Le solde du compte 145 pour ce bien au premier jour de l'exercice de reprise : dotations dérogatoires moins reprises déjà constatées hors de {siteName}. C'est lui que les prochaines clôtures viendront reprendre."));
				break;

			case 'type':
			case 'economicMode':
			case 'fiscalMode':
				$d->values = [
					AssetElement::LINEAR => s("Linéaire"),
					AssetElement::DEGRESSIVE => s("Dégressif"),
					AssetElement::WITHOUT => s("Sans"),
				];
				break;

			case 'residualValue':
				$d->field = 'calculation';
				$d->unit = s("€");
				$d->after = \util\FormUi::info(s("La valeur résiduelle n'est prise en compte que dans l'amortissement économique et donnera lieu à des amortissements dérogatoires."));
				break;

			case 'status':
				$d->values = [
					AssetElement::WAITING => s("En attente"),
					AssetElement::ONGOING => s("En cours"),
					AssetElement::SCRAPPED => s("Mis au rebut"),
					AssetElement::SOLD => s("Vendu"),
					AssetElement::ENDED => s("Terminé"),
				];
				break;

			case 'acquisitionVat':
				$d->values = [
					TRUE => s("Oui"),
					FALSE => s("Non"),
					'' => s("Je ne sais pas"),
				];
				$d->field = fn(\util\FormUi $form, Asset $e) => AssetUi::getAcquisitionVatField($form, $e, $e->getAcquisitionVatState());
				$d->quickTitle = fn(Asset $e) => $e['description'];
				break;

		}

		return $d;

	}
}
?>
