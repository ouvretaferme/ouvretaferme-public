<?php
namespace preaccounting;

/**
 * La page d'un mois avant son import, une ligne par source que le bouton
 * prend, chacune dépliable sur ce qu'il en écrira, et le bouton en bas. Le panneau réunit tous les mois prêts.
 */
class ImportUi {

	public function __construct() {
		\Asset::css('preaccounting', 'preaccounting.css');
	}

	/** Le libellé de la pièce propre d'une reprise d'acomptes (FecTakeoverLib::getDescription()). */
	public static function getDepositTakeoverDescription(string $number, string $date, array $deposits, bool $isExcess = FALSE): string {

		if($isExcess) {
			return p(
				"Correction de la reprise de l'acompte {deposits} par la facture {number} du {date}",
				"Correction de la reprise des acomptes {deposits} par la facture {number} du {date}",
				count($deposits),
				['deposits' => implode(', ', $deposits), 'number' => $number, 'date' => \util\DateUi::numeric($date)]
			);
		}

		return p(
			"Reprise de l'acompte {deposits} par la facture {number} du {date}",
			"Reprise des acomptes {deposits} par la facture {number} du {date}",
			count($deposits),
			['deposits' => implode(', ', $deposits), 'number' => $number, 'date' => \util\DateUi::numeric($date)]
		);

	}

	/** Une facture, par son numéro ou par sa date quand la plateforme n'en a pas rendu, après « la facture ». */
	public static function getDocumentName(\selling\Invoice|\invoicing\Invoicing $eDocument): string {
		return $eDocument['number'] ?? s("du {value}", \util\DateUi::numeric($eDocument['date']));
	}

	/** Sans `$eFinancialYear`, l'écran s'ouvre dans l'exercice consulté. */
	public static function url(\structure\Structure $eStructure, string $month, \financialYear\FinancialYear $eFinancialYear = new \financialYear\FinancialYear()): string {

		// L'exercice affiché, sans lequel la page prendrait celui qu'un autre onglet vient d'ouvrir
		if($eFinancialYear->empty()) {
			$eFinancialYear = $eStructure['eFinancialYear'];
		}

		return \structure\StructureUi::urlFinancialYear($eFinancialYear, $eStructure).'/import/importer?from='.$month.'-01';

	}

	/**
	 * Les factures dont la reprise des acomptes reste à importer (`ClosingLib::getTakeoversToImport()`), avec leur montant et
	 * le geste de chacune : le mois à importer, précédé du compte d'une ligne quand il manque.
	 */
	public function getTakeovers(\structure\Structure $eStructure, \Collection $cDocument): string {

		$h = '<ul class="mt-1">';

			foreach($cDocument as $eDocument) {

				$month = substr($eDocument['date'], 0, 7);

				$h .= '<li>';
					$h .= s("Facture <b>{number}</b> du {date}, {amount} d'acompte à reprendre", [
						'number' => encode($eDocument['number']),
						'date' => \util\DateUi::numeric($eDocument['date'], \util\DateUi::DATE),
						'amount' => '<b>'.\util\TextUi::money($eDocument['takeover']['amount']).'</b>',
					]);
					$h .= '<br/>'.$this->getTakeoverAction($eStructure, $eDocument, $month);
				$h .= '</li>';

			}

		$h .= '</ul>';

		return $h;

	}

	/**
	 * Les factures dont un règlement d'un exercice suivant a porté la reprise des acomptes (`FecTakeoverLib::getCarriedAfter()`),
	 * et les gestes de chacune, dans leur ordre.
	 */
	public function getTakeoverPayments(\structure\Structure $eStructure, \Collection $cDocument): string {

		$h = '<ul class="mt-1">';

			foreach($cDocument as $eDocument) {
				foreach($eDocument['takeoverPayments'] as $ePayment) {

					$date = $ePayment['takeoverDate'];

					$h .= '<li>';
						$h .= s("Facture <b>{number}</b> du {date}", [
							'number' => encode($eDocument['number']),
							'date' => \util\DateUi::numeric($eDocument['date'], \util\DateUi::DATE),
						]);
						$h .= '<br/>'.s("<operation>Supprimez les écritures du règlement du {date}</operation>, puis <final>importez {monthFinal}</final> et <payment>{monthPayment}</payment>", [
							'operation' => '<a href="'.\structure\StructureUi::urlJournal($eStructure, $ePayment['takeoverFinancialYear']).'/livre-journal?hash='.encode($ePayment['accountingHash']).'">',
							'date' => \util\DateUi::numeric($date, \util\DateUi::DATE),
							'final' => '<a href="'.self::url($eStructure, substr($eDocument['date'], 0, 7), $eDocument['takeoverFinancialYear']).'">',
							'monthFinal' => new PreaccountingUi()->getMonthName(substr($eDocument['date'], 0, 7), ucfirst: FALSE),
							'payment' => '<a href="'.self::url($eStructure, substr($date, 0, 7), $ePayment['takeoverFinancialYear']).'">',
							'monthPayment' => new PreaccountingUi()->getMonthName(substr($date, 0, 7), ucfirst: FALSE),
						]);
					$h .= '</li>';

				}
			}

		$h .= '</ul>';

		return $h;

	}

	private function getTakeoverAction(\structure\Structure $eStructure, \selling\Invoice|\invoicing\Invoicing $eDocument, string $month): string {

		if($eDocument['takeover']['isAwaited']) {
			return s("En attente du retour de la plateforme agréée, <link>voir la facture</link>", ['link' => '<a href="'.\invoicing\InvoicingUi::url($eDocument).'">']);
		}

		$arguments = [
			'month' => new PreaccountingUi()->getMonthName($month, ucfirst: FALSE),
			'import' => '<a href="'.self::url($eStructure, $month, $eDocument['takeover']['eFinancialYear']).'">',
		];

		if($eDocument['takeover']['isIncomplete']) {

			$arguments['source'] = '<a href="'.PreaccountingUi::urlSource($eStructure, $month, ['type' => $eDocument['takeover']['source'], 'eRegister' => new \cash\Register()], $eDocument['takeover']['eFinancialYear']).'">';

			return s("<source>Choisissez le compte manquant</source>, puis <import>importez {month}</import>", $arguments);

		}

		return s("<import>Importer {month}</import>", $arguments);

	}

	/** L'exercice affiché, comme url() */
	public static function urlAll(\structure\Structure $eStructure): string {

		return \structure\StructureUi::urlConnected('/preaccounting/import:all', $eStructure).'&financialYear='.$eStructure['eFinancialYear']['id'];

	}

	/**
	 * Tout ce qui est prêt, mois par mois dans l'ordre de la grille, chaque mois menant à la page de ses opérations.
	 *
	 * @param array $summary ResumeLib::getImportSummary()
	 * @param array $grid ResumeLib::getImportGrid()
	 */
	public function getAll(\structure\Structure $eStructure, array $summary, array $grid): \Panel {

		$h = '<table class="tr-even">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Période").'</th>';
					$h .= '<th class="text-end">'.s("Opérations à importer").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				foreach(array_reverse($grid['monthsReady']) as $month) {
					$h .= '<tr>';
						$h .= '<td><a href="'.self::url($eStructure, $month).'">'.new PreaccountingUi()->getMonthName($month).'</a></td>';
						$h .= '<td class="text-end">'.$summary['months'][$month]['ready'].'</td>';
					$h .= '</tr>';
				}

			$h .= '</tbody>';

		$h .= '</table>';

		$h .= '<a '.attrs([
			'class' => 'btn btn-primary',
			'data-ajax' => \structure\StructureUi::urlConnected('/preaccounting/sale:doImportAll', $eStructure).'&financialYear='.$eStructure['eFinancialYear']['id'],
			'data-waiter' => s("Import en cours..."),
		]).'>'.\Asset::icon('magic').' '.s("Tout importer").'</a>';

		return new \Panel(
			id: 'panel-import-all',
			title: s("Tout importer"),
			body: $h,
			width: \Panel::RECORD,
		);

	}

	public function getHeader(\structure\Structure $eStructure, string $month): string {

		return \main\DesignUi::getPageHeader(
			s("Importer {value}", new PreaccountingUi()->getMonthName($month, ucfirst: FALSE)),
			back: PreaccountingUi::urlMonth($eStructure, $month)
		);

	}

	/**
	 * Les sources du mois et son bouton, que doImportMonth repeint quand une source échoue après
	 * que d'autres sont entrées.
	 *
	 * @param array $sources ImportLib::getMonth()
	 */
	public function getContent(\structure\Structure $eStructure, string $month, array $sources, int $count): string {

		$form = new \util\FormUi();

		$slots = array_fill_keys(ResumeLib::GRID_SOURCES, '');

		foreach($sources as $source) {
			$slots[$source['source']['type']] .= $this->getSource($form, $eStructure, $month, $source, count($sources) === 1);
		}

		$h = $form->openAjax(\structure\StructureUi::urlConnected('/preaccounting/sale:doImportMonth'), ['id' => 'preaccounting-import-month']);

			$h .= $form->hidden('month', $month);

			$h .= '<div class="util-deck util-deck-open">';
				$h .= \main\DesignUi::getDeckHeadVisual('', '<span '.attrs([
					'class' => 'preaccounting-import-count',
					'data-count' => $count,
					'data-text-none' => s("Aucune opération à importer"),
					'data-text-one' => p("{value} opération à importer", "{value} opérations à importer", 1),
					'data-text-many' => p("{value} opération à importer", "{value} opérations à importer", 2, ['value' => '#']),
				]).'>'.(($count > 0) ? p("{value} opération à importer", "{value} opérations à importer", $count) : s("Aucune opération à importer")).'</span>');
				$h .= '<div class="util-deck-fold">'.implode('', $slots).'</div>';
			$h .= '</div>';

			if($count > 0) {

				$h .= '<div class="hide-sm-down flex-buttons mt-2">'.$this->getSubmits($form, 'btn-xl').'</div>';

				// Au téléphone, les listes dépliées éloignent le bouton : la barre le garde sous la main, comme sur l'écran de source
				$h .= '<div class="util-basket-bar hide-md-up">';
					$h .= '<div class="preaccounting-import-bar-month">';
						$h .= new PreaccountingUi()->getMonthName($month);
					$h .= '</div>';
					$h .= '<div class="flex-buttons">'.$this->getSubmits($form).'</div>';
				$h .= '</div>';

			}

		$h .= $form->close();

		return $h;

	}

	/** Le second bouton n'a de sens qu'avec un compte changé, et parait avec lui (PreaccountingImport.refreshAccounts()). */
	private function getSubmits(\util\FormUi $form, string $class = ''): string {

		$h = $form->submit(\Asset::icon('magic').' '.s("Importer"), ['class' => 'btn btn-primary '.$class, 'data-import-submit' => TRUE, 'data-waiter' => s("Import en cours...")]);

		$h .= '<a '.attrs([
			'class' => 'btn btn-outline-primary hide '.$class,
			'data-import-save' => TRUE,
			'data-ajax-submit' => \structure\StructureUi::urlConnected('/preaccounting/import:doSaveAccounts'),
		]).'>'.s("Enregistrer sans importer").'</a>';

		return $h;

	}

	/**
	 * Une source, en ligne qui se déplie sur place, dépliée d'office quand elle tient en quelques opérations. Seule, elle
	 * n'a rien à replier.
	 */
	private function getSource(\util\FormUi $form, \structure\Structure $eStructure, string $month, array $source, bool $isSingle): string {

		$visual = '<div class="util-icon util-icon-sm util-icon-round util-icon-accounting">'.ImportGridUi::getSourceIcon($source['source']['type']).'</div>';
		$todo = ($source['count'] > 0) ? \main\DesignUi::getCounter($source['count']) : '';

		$h = '<div class="util-deck-slot'.($source['isOpen'] ? ' util-deck-open' : '').'">';

			if($isSingle) {
				$h .= \main\DesignUi::getDeckHeadVisual($visual, new PreaccountingUi()->getSourceName($source['source']), $this->getSourceDetail($source), aside: $todo);
			} else {
				$h .= \main\DesignUi::getDeckHeadVisual($visual, new PreaccountingUi()->getSourceName($source['source']), $this->getSourceDetail($source), aside: $todo, toggle: \main\DesignUi::getDeckToggle('util-deck-slot'));
			}

			$h .= '<div class="util-deck-fold">';
				if($source['count'] > 0) {
					$h .= $this->getOperations($form, $eStructure, $source);
					$h .= $this->getMore($eStructure, $month, $source);
				}
				$h .= $this->getNotReady($eStructure, $month, $source);
			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce que la source importe sous son nom, à l'engagement, comme dans la synthèse : ses documents
	 * puis ses règlements. En trésorerie, le compteur suffit.
	 */
	private function getSourceDetail(array $source): string {

		if($source['source']['documents'] === NULL or $source['count'] === 0) {
			return '';
		}

		$parts = [];

		if($source['cDocument']->notEmpty()) {
			$parts[] = match($source['source']['type']) {
				'invoice', ResumeLib::SOURCE_PURCHASE => p("{value} facture", "{value} factures", $source['cDocument']->count()),
				'sale' => p("{value} vente", "{value} ventes", $source['cDocument']->count()),
			};
		}

		if($source['cOperation']->notEmpty()) {
			$parts[] = p("{value} règlement", "{value} règlements", $source['cOperation']->count());
		}

		return '<span class="preaccounting-import-source-detail">'.implode(' · ', $parts).'</span>';

	}

	/**
	 * Les opérations que le bouton importera, avec les écritures qu'elles donneront, dans la liste de l'écran
	 * de la source. À l'engagement, les documents du mois précèdent leurs règlements, comme sur cet écran,
	 * chacun sous son intertitre quand les deux sont là.
	 */
	private function getOperations(\util\FormUi $form, \structure\Structure $eStructure, array $source): string {

		if($source['source']['type'] === 'bank') {
			return '<div class="util-deck-content"><div class="util-deck-bleed">'.new SaleUi()->getTableGroups($eStructure, ['' => $source['cOperationShown']], $source['direction'], hasPaymentMethod: FALSE, form: $form).'</div></div>';
		}

		if($source['cDocumentShown']->notEmpty() and $source['cOperationShown']->notEmpty()) {

			$groups = [
				match($source['source']['type']) {
					'invoice' => s("Les factures du mois"),
					ResumeLib::SOURCE_PURCHASE => s("Les factures reçues du mois"),
					'sale' => s("Les ventes du mois"),
				} => $source['cDocumentShown'],
				s("Les règlements rapprochés") => $source['cOperationShown'],
			];

		} else if($source['cDocumentShown']->notEmpty()) {
			$groups = ['' => $source['cDocumentShown']];
		} else {
			$groups = ['' => $source['cOperationShown']];
		}

		$h = '<div class="util-deck-content">';
			$h .= '<div class="util-deck-bleed">';
				$h .= new SaleUi()->getTableGroups($eStructure, $groups, $source['direction'], hasPaymentMethod: TRUE, form: $form);
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	// La liste s'arrête avant la fin : la suite se lit sur l'écran de la source
	private function getMore(\structure\Structure $eStructure, string $month, array $source): string {

		if($source['hasMore'] === FALSE) {
			return '';
		}

		$text = match($source['source']['type']) {
			'cash' => s("Les {value} opérations du cahier", $source['count']),
			'invoice' => s("Les {value} opérations des factures émises", $source['count']),
			ResumeLib::SOURCE_PURCHASE => s("Les {value} opérations des factures reçues", $source['count']),
			'sale' => s("Les {value} opérations des ventes sans facture", $source['count']),
			'wallet' => s("Les {value} opérations de la cagnotte", $source['count']),
			'bank' => s("Les {value} opérations bancaires", $source['count']),
		};

		$h = '<a href="'.PreaccountingUi::urlSource($eStructure, $month, $source['source']).'" class="util-deck-row">';
			$h .= '<span class="util-deck-row-name">'.$text.'</span>';
			$h .= '<span class="util-deck-arrow">'.\Asset::icon('chevron-right').'</span>';
		$h .= '</a>';

		return $h;

	}

	/**
	 * Ce que le bouton laissera sans que la synthèse l'ait annoncé, parce que cela ne se voit qu'à la génération des
	 * écritures. Ce que la synthèse annonce ne se répète pas ici : la page ne montre que ce qui sera importé.
	 */
	private function getNotReady(\structure\Structure $eStructure, string $month, array $source): string {

		if($source['notReady'] === 0) {
			return '';
		}

		$h = '<a href="'.ImportTaskUi::urlBlocked($eStructure, $month).'" class="util-deck-row">';
			$h .= '<span class="util-deck-row-name">'.p("{value} opération bloquée", "{value} opérations bloquées", $source['notReady']).'</span>';
			$h .= '<span class="util-deck-arrow">'.\Asset::icon('chevron-right').'</span>';
		$h .= '</a>';

		return $h;

	}

	/**
	 * Le bouton qui importe un mois. Sans confirmation : supprimer les écritures rend leurs opérations à l'import, tant
	 * que rien ne les retient (validation, déclaration de TVA, immobilisation, acompte repris).
	 *
	 * @param array $attributes `post-origin` à `grid` quand le bouton est dans la synthèse, que l'échec repeint
	 */
	public static function getButton(string $month, string $label, string $class, array $attributes = []): string {

		return '<a '.attrs([
			'class' => $class,
			'data-ajax' => \structure\StructureUi::urlConnected('/preaccounting/sale:doImportMonth'),
			'post-month' => $month,
			'data-waiter' => s("Import en cours..."),
		] + $attributes).'>'.\Asset::icon('magic').' '.$label.'</a>';

	}

}
?>
