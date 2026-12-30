<?php
namespace preaccounting;

/**
 * La synthèse de l'import : la frise des mois de l'exercice, puis ceux où il reste quelque chose à faire, le plus récent
 * en tête, chacun avec ce qui l'arrête et le bouton qui l'importe.
 *
 * `$grid` est le tableau de ResumeLib::getImportGrid(), `$summary` celui de ResumeLib::getImportSummary() qui l'a produit.
 */
class ImportGridUi {

	public function __construct() {

		\Asset::css('preaccounting', 'preaccounting.css');
		\Asset::js('preaccounting', 'preaccounting.js');

	}

	/**
	 * @param ?string $month le mois où amener, NULL sans mois demandé
	 * @param ?string $refusal ce qui empêche d'importer quel que soit le mois (ResumeLib::getImportRefusal())
	 * @param ?int $imported 0 quand un import n'a rien écrit, le nombre d'opérations entrées avant un import interrompu
	 * @param bool $isInterrupted « Tout importer » s'est arrêté sur `$month`
	 * @param string $advice les comptes à paramétrer (PreaccountingUi::getMissingProfileAccounts()), entre la frise et les mois
	 */
	public function get(\structure\Structure $eStructure, array $summary, array $grid, ?string $month, ?string $refusal, ?int $imported = NULL, bool $isInterrupted = FALSE, string $advice = ''): string {

		$isClosed = ($refusal === ResumeLib::REFUSAL_CLOSED);
		$tasks = [];

		foreach(array_keys($grid['months']) as $date) {

			// Un exercice clos n'attend plus aucun geste
			$tasksMonth = $isClosed ? '' : $this->getTasks($eStructure, $summary['months'][$date]);

			if($tasksMonth !== '' or $grid['months'][$date]['ready'] > 0) {
				$tasks[$date] = $tasksMonth;
			}

		}

		// Le compte rendu d'un import est en tête de page : l'écran y reste
		$hasTarget = ($month !== NULL and $imported === NULL and array_key_exists($month, $tasks));

		$h = '<div id="preaccounting-import"'.($hasTarget ? ' data-month="'.self::getMonthAnchor($month).'"' : '').'>';

			if($isInterrupted) {
				$h .= $this->getInterrupted($month, $grid, $imported);
			} else if($imported === 0) {
				$h .= \main\DesignUi::getCallout('info', s("Aucune opération n'a été importée."));
			}

			if($isClosed) {
				$h .= $this->getClosed($eStructure['eFinancialYear']);
			} else if($refusal === ResumeLib::REFUSAL_RIGHT and $tasks !== []) {
				$h .= \main\DesignUi::getCallout('info', s("Seule une personne qui gère la comptabilité peut importer."));
			}

			$h .= $this->getTimeline($summary, $grid, $tasks);
			$h .= $advice;

			if($tasks !== []) {

				$h .= '<div class="preaccounting-import-months">';
					foreach($tasks as $date => $tasksMonth) {
						$h .= $this->getMonth($eStructure, $date, $tasksMonth, $grid['months'][$date]['ready'], $refusal);
					}
				$h .= '</div>';

			} else if($isClosed === FALSE) {
				$h .= $this->getUpToDate($summary);
			}

		$h .= '</div>';

		return $h;

	}

	/** Le titre de la page, avec le bouton qui importe tous les mois quand au moins deux ont de quoi importer. */
	public function getHeader(\structure\Structure $eStructure, array $grid, ?string $refusal): string {

		return \main\DesignUi::getPageHeader(
			PreaccountingUi::getImportTitle($eStructure),
			create: ($refusal === NULL and count($grid['monthsReady']) > 1) ?
				\main\DesignUi::getActionButton(s("Tout importer"), 'magic', ['href' => ImportUi::urlAll($eStructure)]) :
				''
		);

	}

	private function getInterrupted(string $month, array $grid, int $imported): string {

		$name = new PreaccountingUi()->getMonthName($month);

		$h = ($imported > 0) ? p("{value} opération a été importée.", "{value} opérations ont été importées.", $imported).' ' : '';

		$h .= (last($grid['monthsReady']) > $month) ?
			s("{value} n'a pas pu être importé en entier. Les mois suivants n'ont pas été importés.", $name) :
			s("{value} n'a pas pu être importé en entier.", $name);

		return \main\DesignUi::getCallout('warning', $h);

	}

	private function getClosed(\financialYear\FinancialYear $eFinancialYear): string {

		$year = \financialYear\FinancialYearUi::getYear($eFinancialYear);

		return \main\DesignUi::getCallout('info', $eFinancialYear->isCashReceipts() ?
			s("L'année {value} est clôturée, aucune écriture ne peut y être ajoutée.", $year) :
			s("L'exercice comptable {value} est clos, aucune écriture ne peut y être ajoutée.", $year));

	}

	private function getUpToDate(array $summary): string {

		// Ce qui attend son échéance ou un autre mois n'est pas encore importé
		$isUpToDate = (
			$summary['imported'] > 0 and
			array_any($summary['months'], fn($month) => $this->isWaiting($month)) === FALSE
		);

		return '<div class="preaccounting-import-empty">'.\Asset::icon('check-lg').' '.($isUpToDate ? s("Vous êtes à jour de vos imports en comptabilité !") : s("Rien à faire pour le moment")).'</div>';

	}

	private function isWaiting(array $summaryMonth): bool {
		return ($summaryMonth['later'] > 0 or $summaryMonth['waiting'] > 0);
	}

	/**
	 * Les mois de l'exercice : le nombre d'opérations prêtes de chacun, une coche quand tout y est importé. Un mois où il
	 * reste quelque chose à faire mène à son bloc.
	 *
	 * @param array<string, string> $tasks les mois listés sous la frise, avec ce qui les arrête
	 */
	private function getTimeline(array $summary, array $grid, array $tasks): string {

		$h = '<div class="util-card preaccounting-import-resume">';
			$h .= '<div class="util-timeline preaccounting-import-timeline">';

				foreach($summary['months'] as $date => $summaryMonth) {

					$content = '<small>'.ucfirst(\util\DateUi::getMonthName((int)mb_substr($date, 5, 2), 'short')).'</small>';

					if(array_key_exists($date, $tasks) === FALSE) {

						[$class, $mark] = ($summaryMonth['imported'] > 0 and $this->isWaiting($summaryMonth) === FALSE) ? ['done', \Asset::icon('check-lg')] : ['none', '–'];

						$h .= '<span class="util-timeline-month util-timeline-'.$class.'">'.$content.'<b>'.$mark.'</b></span>';

						continue;

					}

					$ready = $grid['months'][$date]['ready'];

					$content .= '<b>'.($ready > 0 ? $ready : \Asset::icon('journal-text')).'</b>';

					if($ready > 0 and $tasks[$date] !== '') {
						$content .= '<span class="preaccounting-import-timeline-incomplete">'.\Asset::icon('journal-text').'</span>';
					}

					$h .= '<a '.attr('onclick', 'Preaccounting.goToImportMonth("'.self::getMonthAnchor($date).'")').' class="util-timeline-month util-timeline-todo">'.$content.'</a>';

				}

			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	private static function getMonthAnchor(string $date): string {
		return 'preaccounting-import-'.$date;
	}

	/** L'icône d'une source, la même sur ses lignes et dans la fenêtre de tous les mois. Un cahier et la banque gardent celle du menu. */
	public static function getSourceIcon(string $type, string $class = ''): string {

		$icon = match($type) {
			'invoice' => 'receipt',
			'sale' => 'basket',
			ResumeLib::SOURCE_PURCHASE => 'inbox',
			'cash' => 'journal-text',
			'wallet' => 'piggy-bank',
			'bank' => 'bank',
		};

		return \Asset::icon($icon, ['class' => $class]);

	}

	private function getMonth(\structure\Structure $eStructure, string $date, string $tasks, int $ready, ?string $refusal): string {

		$h = '<div id="'.self::getMonthAnchor($date).'" class="util-deck util-deck-open" data-month="'.$date.'">';
			$h .= \main\DesignUi::getDeckHeadVisual('', new PreaccountingUi()->getMonthName($date));
			$h .= '<div class="util-deck-fold">';
				$h .= $tasks;
				$h .= $this->getReady($eStructure, $date, $ready, $refusal, $tasks !== '');
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce qui empêche d'importer une partie du mois, une ligne par geste. À qui ne peut pas le faire, la ligne nomme le
	 * problème au lieu du geste, sans bouton.
	 */
	private function getTasks(\structure\Structure $eStructure, array $summaryMonth): string {

		$date = $summaryMonth['date'];
		$isWritable = $eStructure->canManageAccounting();
		$tasks = array_fill_keys(ResumeLib::GRID_SOURCES, []);

		foreach($summaryMonth['sources'] as $source) {

			$type = $source['type'];

			if($source['blocked'] !== NULL) {
				$tasks[$type][] = $this->getTaskRegister($eStructure, $date, $source);
			} else if($source['incomplete']['operations'] > 0) {
				array_push($tasks[$type], ...$this->getTasksIncomplete($eStructure, $date, $source));
			}

			if($source['unproposed'] > 0) {
				$tasks[$type][] = [
					self::getBankGesture($source['unproposed'], $source['suggested'] > 0),
					($source['suggested'] > 0) ?
						p("{value} opération bancaire à traiter", "{value} opérations bancaires à traiter", $source['unproposed']) :
						p("{value} opération bancaire sans compte", "{value} opérations bancaires sans compte", $source['unproposed']),
					ImportTaskUi::urlBank($eStructure, $date),
				];
			}

		}

		// Une ligne pour toutes les sources : la fenêtre les réunit. Ce que seule la génération des écritures refuse se lit à
		// côté de ce qui sera importé (`ImportUi::getNotReady()`)
		if($summaryMonth['waiting'] > 0) {

			$type = array_find($summaryMonth['sources'], fn($source) => $source['payments'] !== NULL and $source['payments']['waiting'] > 0)['type'];

			$tasks[$type][] = [
				self::getBlockedGesture($summaryMonth['waiting']),
				p("{value} opération bloquée", "{value} opérations bloquées", $summaryMonth['waiting']),
				ImportTaskUi::urlBlocked($eStructure, $date),
			];

		}

		$registersShown = array_map(fn($source) => $source['eRegister']['id'], array_filter($summaryMonth['sources'], fn($source) => $source['type'] === 'cash' and $source['blocked'] !== NULL));

		foreach($summaryMonth['pending']['registers'] as ['eMethod' => $eMethod, 'eRegister' => $eRegister, 'payments' => $payments]) {

			if($eRegister->empty()) {
				$tasks['cash'][] = $this->getTaskRegisterCreate($eStructure, $eMethod, array_sum($payments));
			} else if(in_array($eRegister['id'], $registersShown, TRUE) === FALSE) {
				$tasks['cash'][] = $this->getTaskRegisterPending($eStructure, $date, $eRegister);
				$registersShown[] = $eRegister['id'];
			}

		}

		foreach($summaryMonth['pending']['payments'] as $type => $count) {

			$payments = $count - array_sum(array_map(fn($register) => $register['payments'][$type], $summaryMonth['pending']['registers']));

			if($payments === 0) {
				continue;
			}

			[$gesture, $problem] = match($type) {
				'invoice' => [
					self::getPaymentsGesture($type, $payments),
					p("{value} règlement de facture à rapprocher", "{value} règlements de factures à rapprocher", $payments),
				],
				'sale' => [
					self::getPaymentsGesture($type, $payments),
					p("{value} règlement de vente à rapprocher", "{value} règlements de ventes à rapprocher", $payments),
				],
				'wallet' => [
					self::getPaymentsGesture($type, $payments),
					p("{value} règlement de cagnotte à rapprocher", "{value} règlements de cagnottes à rapprocher", $payments),
				],
			};

			$tasks[$type][] = [$gesture, $problem, ImportTaskUi::urlPayments($eStructure, $date, $type)];

		}

		$sales = $summaryMonth['pending']['sales'];

		if($sales > 0) {
			$tasks['sale'][] = [
				self::getSalesGesture($sales),
				p("{value} vente sans règlement", "{value} ventes sans règlement", $sales),
				$eStructure->canSelling() ? ImportTaskUi::urlSales($eStructure, $date) : NULL,
			];
		}

		foreach($summaryMonth['operationsWithoutAsset'] as $eOperation) {
			$tasks[ResumeLib::SOURCE_PURCHASE][] = $this->getTaskAsset($eStructure, $eOperation);
		}

		$h = '';

		foreach($tasks as $type => $tasksSource) {

			$icon = self::getSourceIcon($type, 'util-text-state util-deck-accent-warning');

			foreach($tasksSource as $task) {

				[$gesture, $problem, $url] = $task;

				$h .= ($isWritable and $url !== NULL) ?
					$this->getRow($icon, $gesture, $task[4] ?? '', '<a href="'.$url.'" class="btn btn-outline-primary">'.($task[3] ?? s("Traiter")).'</a>') :
					$this->getRow($icon, $problem);

			}

		}

		return $h;

	}

	/**
	 * @return array{0: string, 1: string, 2: ?string, 3?: string} le geste, le problème qu'il règle, l'adresse où il se fait,
	 *   ou NULL quand la personne ne peut pas le faire, et le texte du bouton s'il n'est pas « Traiter »
	 */
	private function getTaskRegister(\structure\Structure $eStructure, string $date, array $source): array {

		$register = ['register' => self::getRegisterName($source['eRegister'])];
		$urlUpdate = \structure\StructureUi::urlConnected('/cash/register:update', $eStructure).'&id='.$source['eRegister']['id'].'&origin=preaccounting';

		return match($source['blocked']) {
			ResumeLib::BLOCKED_ACCOUNT_NUMBER => [
				s("Choisir le compte du cahier {register}", $register),
				s("Cahier {register} sans numéro de compte", $register),
				$urlUpdate,
			],
			ResumeLib::BLOCKED_ACCOUNTS => [
				s("Activer les numéros de compte du cahier {register}", $register),
				s("Numéros de compte non activés pour le cahier {register}", $register),
				$urlUpdate,
			],
			ResumeLib::BLOCKED_NOT_CLOSED => [
				s("Cahier {register} à valider", $register),
				s("Cahier {register} à valider", $register),
				\structure\StructureUi::urlCash($source['eRegister']).'&month='.$date.'&importOrigin='.$date,
				s("Aller au cahier"),
			],
		};

	}

	/**
	 * Des règlements restent à importer dans un cahier de caisse. Une période déjà validée n'en reçoit plus : le cahier
	 * s'ouvre alors au premier mois où ils peuvent entrer.
	 *
	 * @return array{0: string, 1: string, 2: string, 3?: string} comme getTaskRegister()
	 */
	private function getTaskRegisterPending(\structure\Structure $eStructure, string $date, \cash\Register $eRegister): array {

		$register = ['register' => self::getRegisterName($eRegister)];

		if($eRegister->isInitialized() === FALSE) {
			return [
				s("Saisir le solde initial du cahier {register}", $register),
				s("Cahier {register} sans solde initial", $register),
				\structure\StructureUi::urlCash($eRegister).'&month='.$date.'&importOrigin='.$date,
				s("Aller au cahier"),
			];
		}

		// Le mois peut déjà être validé : ce qui reste est l'import des règlements, pas la validation
		$label = s("Règlements à importer dans le cahier {register}", $register);

		return [
			$label,
			$label,
			\structure\StructureUi::urlCash($eRegister).'&month='.max($date, substr($eRegister->getFirstOpenDate() ?? $date, 0, 7)).'&importOrigin='.$date,
			s("Aller au cahier"),
		];

	}

	/** Le cahier tel qu'une phrase le nomme, derrière « cahier » */
	public static function getRegisterName(\cash\Register $eRegister): string {

		return s("n°{position} {method}", [
			'position' => $eRegister['id'],
			'method' => encode($eRegister['paymentMethod']['name'])
		]);

	}

	/**
	 * Un avoir ne crée pas de fiche : il baisse la valeur d'une fiche existante (`Operation::acceptCreateAsset()`). Un bien se
	 * rattache aussi, à la fiche qui aurait été saisie avant l'import de sa facture.
	 *
	 * @return array{0: string, 1: string, 2: string, 3?: string, 4?: string} comme getTaskRegister(), avec ce qui se lit sous le geste
	 */
	private function getTaskAsset(\structure\Structure $eStructure, \journal\Operation $eOperation): array {

		$asset = ['asset' => encode($eOperation['assetName'])];
		$urlAttach = \structure\StructureUi::urlConnected('/asset/:attach', $eStructure).'&id='.$eOperation['id'];

		if($eOperation->acceptCreateAsset()) {
			return [
				s("Créer la fiche du bien {asset}", $asset),
				s("Bien {asset} sans fiche d'immobilisation", $asset),
				\structure\StructureUi::urlConnected('/asset/:create', $eStructure).'&operation='.$eOperation['id'],
				s("Traiter"),
				$eOperation['isAttachable'] ? '<a href="'.$urlAttach.'">'.s("Rattacher à une fiche existante").'</a>' : NULL,
			];
		}

		return [
			s("Rattacher l'avoir « {asset} » à une immobilisation", $asset),
			s("Avoir « {asset} » sans immobilisation", $asset),
			$urlAttach,
		];

	}

	/** @return array{0: string, 1: string, 2: string} comme getTaskRegister() */
	private function getTaskRegisterCreate(\structure\Structure $eStructure, \payment\Method $eMethod, int $payments): array {

		[$gesture, $problem] = match($eMethod['fqn']) {
			\payment\MethodLib::CASH => [
				p("Créer un cahier de caisse pour un règlement en espèces", "Créer un cahier de caisse pour {value} règlements en espèces", $payments),
				p("{value} règlement en espèces sans cahier de caisse", "{value} règlements en espèces sans cahier de caisse", $payments),
			],
			\payment\MethodLib::CHECK => [
				p("Créer un cahier de caisse pour un règlement par chèque", "Créer un cahier de caisse pour {value} règlements par chèque", $payments),
				p("{value} règlement par chèque sans cahier de caisse", "{value} règlements par chèque sans cahier de caisse", $payments),
			],
			default => [
				s("Créer un cahier de caisse pour le mode de règlement {method}", ['method' => encode($eMethod['name'])]),
				s("Mode de règlement {method} sans cahier de caisse", ['method' => encode($eMethod['name'])]),
			],
		};

		return [$gesture, $problem, \structure\StructureUi::urlConnected('/cash/register:create', $eStructure).'&paymentMethod='.$eMethod['id']];

	}

	/**
	 * Ce qui manque se compte en documents, sauf pour les cagnottes et les cahiers, dont la source ne compte que des
	 * règlements ou des opérations. Une cagnotte a les deux : ses règlements prennent les comptes des articles d'une vente,
	 * ses opérations celui de ses réglages.
	 *
	 * @return array<array{0: string, 1: string, 2: ?string}> comme getTaskRegister()
	 */
	private function getTasksIncomplete(\structure\Structure $eStructure, string $date, array $source): array {

		['documents' => $documents, 'operations' => $operations, 'payments' => $payments] = $source['incomplete'];

		if($source['type'] === 'wallet') {

			$tasks = [];

			if($payments > 0) {
				$tasks[] = [
					self::getAccountsGesture($source['type'], $source['incomplete']['documentsPaid']),
					p("{value} règlement d'une vente dont un article n'a pas de compte", "{value} règlements de ventes dont un article n'a pas de compte", $payments),
					ImportTaskUi::urlAccounts($eStructure, $date, $source),
				];
			}

			if($operations > $payments) {
				$tasks[] = [
					self::getWalletAccountsGesture(),
					s("Cagnottes sans numéro de compte"),
					// Ces comptes sont un réglage de la structure
					$eStructure->canManage() ? ImportTaskUi::urlWalletAccounts($eStructure, $date) : NULL,
				];
			}

			return $tasks;

		}

		[$gesture, $problem] = match($source['type']) {
			'invoice' => [
				self::getAccountsGesture($source['type'], $documents),
				p("{value} facture dont un article n'a pas de compte", "{value} factures dont un article n'a pas de compte", $documents),
			],
			'sale' => [
				self::getAccountsGesture($source['type'], $documents),
				p("{value} vente sans compte", "{value} ventes sans compte", $documents),
			],
			'cash' => [
				self::getAccountsGesture($source['type'], $operations),
				p("{value} opération de caisse sans compte", "{value} opérations de caisse sans compte", $operations),
			],
			ResumeLib::SOURCE_PURCHASE => [
				self::getAccountsGesture($source['type'], $documents),
				p("{value} facture reçue sans compte", "{value} factures reçues sans compte", $documents),
			],
		};

		return [[
			$gesture,
			$problem,
			($source['type'] === ResumeLib::SOURCE_PURCHASE) ? ImportTaskUi::urlPurchases($eStructure, $date) : ImportTaskUi::urlAccounts($eStructure, $date, $source),
		]];

	}

	// Chaque geste est le libellé de sa ligne, puis le titre de la fenêtre qu'elle ouvre

	public static function getAccountsGesture(string $type, int $count): string {
		return match($type) {
			'invoice' => p("Choisir le compte d'une facture", "Choisir les comptes de {value} factures", $count),
			'sale' => p("Choisir le compte d'une vente", "Choisir les comptes de {value} ventes", $count),
			'cash' => p("Choisir le compte d'une opération de caisse", "Choisir les comptes de {value} opérations de caisse", $count),
			'wallet' => p("Choisir le compte d'une vente réglée par cagnotte", "Choisir les comptes de {value} ventes réglées par cagnotte", $count),
			ResumeLib::SOURCE_PURCHASE => p("Choisir le compte d'une facture reçue", "Choisir les comptes de {value} factures reçues", $count),
		};
	}

	public static function getWalletAccountsGesture(): string {
		return s("Choisir les comptes des cagnottes");
	}

	public static function getPaymentsGesture(string $type, int $count): string {
		return match($type) {
			'invoice' => p("Rapprocher le règlement d'une facture", "Rapprocher {value} règlements de factures", $count),
			'sale' => p("Rapprocher le règlement d'une vente", "Rapprocher {value} règlements de ventes", $count),
			'wallet' => p("Rapprocher le règlement d'une cagnotte", "Rapprocher {value} règlements de cagnottes", $count),
		};
	}

	public static function getSalesGesture(int $count): string {
		return p("Renseigner le règlement d'une vente", "Renseigner les règlements de {value} ventes", $count);
	}

	public static function getBlockedGesture(int $count): string {
		return p("Débloquer une opération", "Débloquer {value} opérations", $count);
	}

	public static function getBankGesture(int $count, bool $hasSuggestion): string {
		return $hasSuggestion ?
			p("Traiter une opération bancaire", "Traiter {value} opérations bancaires", $count) :
			p("Choisir le compte d'une opération bancaire", "Choisir les comptes de {value} opérations bancaires", $count);
	}

	/** Le bouton du mois importe sans confirmation, comme ImportUi::getButton(). */
	private function getReady(\structure\Structure $eStructure, string $date, int $ready, ?string $refusal, bool $hasTasks): string {

		if($ready === 0) {
			return '';
		}

		$icon = \Asset::icon('journal-bookmark', ['class' => 'color-muted']);
		$label = p("{value} opération prête", "{value} opérations prêtes", $ready);

		if($refusal !== NULL) {
			return $this->getRow($icon, $label);
		}

		return $this->getRow(
			$icon,
			$label,
			'<a href="'.ImportUi::url($eStructure, $date).'">'.s("Voir ce qui sera importé").'</a>',
			ImportUi::getButton($date, s("Importer"), $hasTasks ? 'btn btn-outline-primary' : 'btn btn-primary', ['post-origin' => 'grid'])
		);

	}

	private function getRow(string $icon, string $label, string $annotation = '', string $button = ''): string {

		$h = '<div class="util-deck-row preaccounting-import-row">';
			$h .= $icon;
			$h .= '<span class="util-deck-row-name">';
				$h .= $label;
				if($annotation !== '') {
					$h .= '<div class="util-annotation">'.$annotation.'</div>';
				}
			$h .= '</span>';
			$h .= $button;
		$h .= '</div>';

		return $h;

	}

}
?>
