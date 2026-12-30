<?php
namespace cash;

/**
 * La file « À traiter » d'un cahier relié, une ligne par paiement, versement ou vente. Les lignes se rangent par groupe,
 * chacun nommé du geste qui les fait sortir de la file, et la ligne entière ouvre la fenêtre qui porte ce geste et les
 * autres issues (planche validée le 2026-12-24) : aucun bouton sur une ligne, un seul sur un titre de groupe.
 *
 * Quatre sortes de lignes, reconnues à leur élément (`TodoLib::getByRegister()`) : une transaction en
 * attente (`Transaction`), une vente sans transaction (`\payment\Payment`, suggestion de vente), le
 * règlement d'une vente que plusieurs transactions peuvent payer ensemble (`\payment\Payment`
 * hors suggestion) et un virement du partenaire vu au relevé bancaire sans versement en face (`\bank\Cashflow`).
 */
class TodoUi {

	public function __construct() {

		\Asset::css('cash', 'cash.css');

	}

	/**
	 * Le bouton du mois, qui ouvre le panneau borné à ce mois : le détail par groupe y est, il ne se redit pas ici. Qui ne
	 * peut pas écrire dans le cahier ouvre la même file sans rien y traiter.
	 */
	public static function getMonthLabel(Register $eRegister): string {

		$counts = $eRegister['todoGestures'];

		if($counts[TodoLib::HANDLE] === 0) {
			return p("Voir {value} opération en attente", "Voir {value} opérations en attente", $counts[TodoLib::WAIT]);
		}

		return $eRegister->assertTodo() ?
			p("Traiter {value} opération", "Traiter {value} opérations", $counts[TodoLib::HANDLE]) :
			p("Voir {value} opération à traiter", "Voir {value} opérations à traiter", $counts[TodoLib::HANDLE]);

	}

	/** Le geste d'un groupe, que la fenêtre de ses lignes et son bouton disent du même verbe. */
	public static function getGroupLabel(string $group): string {

		return match($group) {
			TodoLib::GROUP_CONFIRM => s("Confirmer la vente proposée"),
			TodoLib::GROUP_SALE => s("Choisir la vente"),
			TodoLib::GROUP_ENTER => s("Saisir dans le cahier"),
			TodoLib::GROUP_ATTACH => s("Rattacher le virement"),
			TodoLib::GROUP_TAKEN => s("Virement déjà enregistré ailleurs"),
			TodoLib::GROUP_CREDIT_NOTE => s("Créer un avoir"),
			TodoLib::GROUP_TRANSACTIONS => s("Choisir les transactions"),
			TodoLib::GROUP_PAYMENT => s("Corriger le règlement de la vente"),
			TodoLib::GROUP_IGNORE => s("Écarter la vente"),
			TodoLib::GROUP_WAIT => s("En attente"),
		};

	}

	public function get(Register $eRegister, array $groups, \Collection $cSaleIgnored = new \Collection()): string {

		// Un cahier désactivé n'accepte plus rien : la file s'y lit comme pour qui n'a pas le droit d'écrire
		$readonly = ($eRegister->assertTodo() === FALSE);

		$reprise = ($readonly === FALSE and $eRegister['reprise'] !== NULL) ? $this->getReprise($eRegister, $eRegister['reprise']) : '';
		$ignored = $this->getIgnored($eRegister, $cSaleIgnored, $readonly);

		// Une file vidée après un import n'a rien à montrer : la carte de synchronisation dit déjà la date du
		// dernier import. Une file jamais importée garde son appel à actualiser.
		if($groups !== []) {
			$list = $this->getList($eRegister, $groups, $readonly);
		} else if($eRegister['eImportLast']->empty() or $eRegister['eImportLast']['processedAt'] === NULL) {
			$list = $this->getImportMissing($eRegister, $readonly);
		} else {
			$list = '';
		}

		$h = $reprise.$list.$ignored;

		return ($h === '') ? '' : '<div id="cash-todo">'.$h.'</div>';

	}

	/**
	 * Le message de la reprise au propre (planche 1, scène c2), au-dessus de la file qu'il juge. Le texte est celui
	 * validé le 24/09/2026 ; il dit quoi faire sans lien vers le geste, qui vit dans la roue du cahier.
	 */
	private function getReprise(Register $eRegister, array $reprise): string {

		$values = [
			'partner' => TransactionUi::getPartnerName($eRegister->getPartner()),
			'date' => \util\DateUi::numeric($reprise['date']),
			'balance' => \util\TextUi::money($reprise['balance']),
		];

		$content = '';

		if($reprise['bank'] and $reprise['sales']) {
			$content .= s("Nous avons détecté que votre compte {partner} ne concorde ni avec votre relevé bancaire ni avec vos ventes.", $values);
		} else if($reprise['bank']) {
			$content .= s("Nous avons détecté que votre compte {partner} ne concorde pas avec votre relevé bancaire.", $values);
		} else {
			$content .= s("Nous avons détecté que votre compte {partner} ne concorde pas avec vos ventes.", $values);
		}

		$content .= ' '.s("Pour assainir la situation, désactivez ce cahier de caisse et recréez-en un à partir du {date} avec un solde de {balance}. Vous pourrez ainsi repartir de vos ventes à compter de cette date.", $values);

		$h = \main\DesignUi::getCallout('warning', $content);

		return $h;

	}

	private function getImportMissing(Register $eRegister, bool $readonly): string {

		$buttons = '';

		if($readonly === FALSE and $eRegister->canUpdate() and $eRegister->acceptPartnerImport()) {
			$buttons .= $this->getRefresh($eRegister);
		}

		return \main\DesignUi::getBlockEmpty(
			s("Aucune transaction {partner} importée", ['partner' => TransactionUi::getPartnerName($eRegister->getPartner())]),
			buttons: $buttons
		);

	}

	private function getList(Register $eRegister, array $groups, bool $readonly): string {

		$h = '<div class="util-table util-table-even util-table-hover util-table-middle util-link-cover-wide cash-todo-list stick-xs mb-2">';

			$h .= '<div class="util-table-head hide-sm-down">';
				$h .= '<div>'.s("Date").'</div>';
				$h .= '<div>'.TransactionUi::getPartnerLabel($eRegister->getPartner()).'</div>';
				$h .= '<div class="cash-todo-list-face">'.self::getFaceLabel($eRegister['todoFaces']).'</div>';
				$h .= '<div class="cash-todo-list-amount">'.s("Montant").'</div>';
				$h .= '<div></div>';
			$h .= '</div>';

			foreach($groups as $group => ['count' => $count, 'cElement' => $cElement, 'cElementMore' => $cElementMore]) {

				$h .= $this->getGroupTitle($eRegister, $group, $count, $readonly);
				$h .= $this->getRows($eRegister, $group, $cElement, $readonly);

				if($cElementMore->notEmpty()) {
					$h .= '<div id="'.self::getMoreId($group).'" class="util-table-row cash-todo-list-more">';
						$h .= '<div><a '.attr('data-ajax', \util\HttpUi::setArgument(LIME_REQUEST, 'list', $group)).' data-ajax-method="get">'.s("Afficher les {value} autres", $cElementMore->count()).'</a></div>';
					$h .= '</div>';
				}

			}

		$h .= '</div>';

		return $h;

	}

	/** La ligne « Afficher les autres » d'un groupe, que sa réponse remplace par les lignes. */
	public static function getMoreId(string $group): string {
		return 'cash-todo-more-'.$group;
	}

	public function getRows(Register $eRegister, string $group, \Collection $cElement, bool $readonly): string {

		$h = '';

		foreach($cElement as $eElement) {

			$url = $readonly ? NULL : self::getUrl($eRegister, $group, $eElement);

			if($eElement instanceof Transaction) {
				$h .= $this->getRow($eElement['date'], $this->getTransactionText($eElement), $this->getTransactionFace($group, $eElement), $eElement->getSignedAmount(), $url);
			} else if($eElement instanceof \payment\Payment) {
				$h .= $this->getRow($eElement['isGroup'] ? $eElement['groupDay'] : $eElement['date'], self::getMuted($this->getSaleText($eElement)), $eElement['isSuggestion'] ? self::getSuggestionLink($eElement) : self::getSaleLink($eElement['sale']), self::getSaleAmount($eElement), $url);
			} else {
				// Le virement crédite la banque parce qu'il débite la caisse : il se lit ici dans le sens du cahier
				$h .= $this->getRow($eElement['date'], self::getMuted(s("Aucun versement")), s("Virement {partner} en banque", ['partner' => TransactionUi::getPartnerName($eRegister->getPartner())]), -$eElement['amount'], $url);
			}

		}

		return $h;

	}

	/** `$url`, la fenêtre que la ligne ouvre, NULL quand elle n'offre aucun geste. */
	private function getRow(string $date, string $text, string $face, float $amount, ?string $url): string {

		$h = '<div class="util-table-row cash-todo-list-row">';
			$h .= '<div class="cash-todo-list-date">'.self::getDay($date).'</div>';
			$h .= '<div class="cash-todo-list-tx">'.$text.'</div>';
			$h .= '<div class="cash-todo-list-face">'.$face.'</div>';
			$h .= '<div class="cash-todo-list-amount">'.\util\TextUi::money($amount).'</div>';
			$h .= '<div class="cash-todo-list-open">'.($url === NULL ? '' : '<a href="'.$url.'" class="util-link-cover">'.\Asset::icon('chevron-right', ['class' => 'cash-todo-list-chevron']).'</a>').'</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * La fenêtre d'une ligne, celle du geste de son groupe. NULL quand rien ne s'y ferait : un paiement promis à une caisse
	 * enregistreuse ouverte se rapproche à sa clôture, et ne se saisit pas (`Transaction::acceptCreateCash()`).
	 */
	private static function getUrl(Register $eRegister, string $group, \Element $eElement): ?string {

		if($eElement instanceof \bank\Cashflow) {
			return \structure\StructureUi::urlConnected('/cash/suggestion:cashflow').'&id='.$eRegister['id'].'&cashflow='.$eElement['id'];
		}

		if($eElement instanceof \payment\Payment) {

			$payment = $eElement['isSuggestion'] ? $eElement['reference'] : $eElement['id'];

			if($group !== TodoLib::GROUP_TRANSACTIONS) {
				return self::urlSale($eRegister, $eElement);
			} else if($eElement['isGroup']) {
				return TransactionUi::urlReconciliateGroup($eElement['eTransactionGroup'], 'panel', $payment);
			} else {
				return \structure\StructureUi::urlConnected('/cash/transaction:reconciliateTransaction').'&id='.$eRegister['id'].'&payment='.$payment.'&origin=panel';
			}

		}

		switch($group) {

			case TodoLib::GROUP_CONFIRM :
			case TodoLib::GROUP_SALE :
				return TransactionUi::urlReconciliate($eElement, 'panel', $eElement['ePaymentFace']);

			// L'avoir demande le droit sur les ventes : qui ne tient que la comptabilité rapproche le remboursement ou le saisit
			case TodoLib::GROUP_CREDIT_NOTE :
				if(\structure\Structure::getConnected()->canWriteSelling() === FALSE) {
					return TransactionUi::urlReconciliate($eElement, 'panel');
				}
				return '/selling/sale:creditNote?id='.$eElement['eSaleWaitingCreditNote']['id'].'&transaction='.$eElement['id'];

			case TodoLib::GROUP_ENTER :
				return $eElement->acceptCreateCash() ? CashUi::urlCreateTransaction($eElement) : NULL;

			case TodoLib::GROUP_ATTACH :
			case TodoLib::GROUP_TAKEN :
				return TransactionUi::urlReconciliateCashflow($eElement, 'panel');

			case TodoLib::GROUP_WAIT :
				return $eElement->isPayout() ? TransactionUi::urlReconciliateCashflow($eElement, 'panel') : NULL;

		}

	}

	private static function urlSale(Register $eRegister, \payment\Payment $eSuggestion): string {
		return \structure\StructureUi::urlConnected('/cash/suggestion:sale').'&id='.$eRegister['id'].'&payment='.$eSuggestion['reference'];
	}

	/** La colonne d'en face porte la vente d'un paiement, et le mouvement bancaire d'un versement : son titre nomme ce que la file montre. */
	private static function getFaceLabel(array $faces): string {

		if($faces['bank'] and $faces['sale']) {
			return s("Vente ou virement");
		} else if($faces['bank']) {
			return s("Banque");
		} else {
			return s("Vente");
		}

	}

	private function getGroupTitle(Register $eRegister, string $group, int $count, bool $readonly): string {

		$actions = $readonly ? '' : match($group) {
			TodoLib::GROUP_CONFIRM => $this->getConfirm($eRegister),
			TodoLib::GROUP_WAIT => $this->getBank($eRegister),
			TodoLib::GROUP_SALE, TodoLib::GROUP_ENTER, TodoLib::GROUP_ATTACH, TodoLib::GROUP_TAKEN, TodoLib::GROUP_CREDIT_NOTE,
			TodoLib::GROUP_TRANSACTIONS, TodoLib::GROUP_PAYMENT, TodoLib::GROUP_IGNORE => '',
		};

		$h = '<div class="util-table-title">';
			$h .= '<div class="cash-todo-list-title">';
				$h .= '<span>'.self::getGroupLabel($group).'</span> '.\main\DesignUi::getCounter($count);
				if($actions !== '') {
					$h .= '<div class="cash-todo-list-title-actions">'.$actions.'</div>';
				}
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Le geste de masse, sur le titre des ventes proposées. Il ne prend que les propositions qui ne demandent aucun choix
	 * (`TodoLib::getConfirm()`), et sa confirmation dit pourquoi les autres restent.
	 */
	private function getConfirm(Register $eRegister): string {

		$confirm = $eRegister['todoConfirm'];

		if($confirm['count'] < CashSetting::RECONCILIATE_PROPOSED_MIN) {
			return '';
		}

		$until = ($confirm['until'] === NULL) ? '' : ' post-until="'.$confirm['until'].'"';

		return '<a data-ajax="'.\structure\StructureUi::urlConnected('/cash/transaction:doReconciliateProposed').'" data-ajax-origin="panel" post-id="'.$eRegister['id'].'"'.$until.' class="btn btn-outline-primary" data-confirm="'.self::getConfirmText($confirm).'" data-waiter="'.s("Rapprochement en cours...").'">'.s("Confirmer les {value}", $confirm['count']).'</a>';

	}

	private static function getConfirmText(array $confirm): string {

		$values = [
			'value' => $confirm['count'],
			'number' => count($confirm['gaps']),
			'gap' => ($confirm['gaps'] === []) ? '' : \util\TextUi::money(abs($confirm['gaps'][0])),
		];

		$texts = [
			match(count($confirm['gaps'])) {
				0 => s("Vous allez rapprocher {value} transactions de la vente qui leur est proposée.", $values),
				1 => s("Vous allez rapprocher {value} transactions de la vente qui leur est proposée, dont 1 avec un écart de {gap}.", $values),
				default => s("Vous allez rapprocher {value} transactions de la vente qui leur est proposée, dont {number} avec un écart.", $values),
			}
		];

		if($confirm['shared'] > 0) {
			$texts[] = p("{value} autre transaction reste à confirmer à part, sa vente est proposée à plusieurs transactions.", "{value} autres transactions restent à confirmer une par une, leur vente est proposée à plusieurs transactions.", $confirm['shared']);
		}

		if($confirm['beyond'] > 0) {
			$texts[] = p("{value} autre transaction reste à confirmer à part, son écart dépasse l'écart maximum réglé pour votre structure.", "{value} autres transactions restent à confirmer une par une, leur écart dépasse l'écart maximum réglé pour votre structure.", $confirm['beyond']);
		}

		if($confirm['canceled'] > 0) {
			$texts[] = p("{value} autre transaction reste à confirmer à part, son rapprochement a déjà été annulé.", "{value} autres transactions restent à confirmer une par une, leur rapprochement a déjà été annulé.", $confirm['canceled']);
		}

		$texts[] = s("Confirmer ces {value} rapprochements ?", $confirm['count']);

		return implode(' ', $texts);

	}

	/**
	 * Un versement récent attend le mouvement que la banque rapporte (`Transaction::isPayoutAwaited()`) : le titre du groupe
	 * porte le geste qui va le chercher (`TodoLib::getPayoutBank()`), actualiser la banque, en renouveler la connexion ou en
	 * importer le relevé. Il porte sur un compte entier, d'où un seul bouton, qui ouvre la liste des comptes quand il y en a
	 * plusieurs.
	 */
	private function getBank(Register $eRegister): string {

		['action' => $action, 'cBankAccount' => $cBankAccount] = $eRegister['payoutBank'];

		if($action === NULL) {
			return '';
		}

		$label = match($action) {
			TodoLib::BANK_REFRESH => s("Actualiser la banque"),
			TodoLib::BANK_RECONNECT => s("Reconnecter"),
			TodoLib::BANK_IMPORT => s("Importer un relevé"),
		};

		if($cBankAccount->count() === 1) {

			$eBankAccount = $cBankAccount->first();

			$h = ($action === TodoLib::BANK_REFRESH) ? '<span class="util-annotation cash-todo-list-sync">'.self::getBankSync($eBankAccount['eImportSync']).'</span>' : '';
			$h .= '<a '.self::getBankAttributes($action, $eBankAccount).' class="btn btn-outline-primary">'.$label.'</a>';

			return $h;

		}

		$h = '<a data-dropdown="bottom-end" class="btn btn-outline-primary dropdown-toggle">'.$label.'</a>';
		$h .= '<div class="dropdown-list">';

			foreach($cBankAccount as $eBankAccount) {
				$h .= '<a '.self::getBankAttributes($action, $eBankAccount).' class="dropdown-item">';
					$h .= encode(new \bank\BankAccountUi()->getName($eBankAccount));
					if($action === TodoLib::BANK_REFRESH) {
						$h .= '<div class="dropdown-info">'.self::getBankSync($eBankAccount['eImportSync']).'</div>';
					}
				$h .= '</a>';
			}

		$h .= '</div>';

		return $h;

	}

	private static function getBankAttributes(string $action, \bank\BankAccount $eBankAccount): string {

		$eStructure = \structure\Structure::getConnected();

		return match($action) {
			TodoLib::BANK_REFRESH => 'data-ajax="'.\bank\AggregatorUi::url($eStructure, \bank\AggregatorUi::REFRESH).'" data-ajax-origin="panel" post-id="'.$eBankAccount['id'].'" data-waiter="'.s("Actualisation en cours...").'"',
			TodoLib::BANK_RECONNECT => 'data-ajax="'.\bank\AggregatorUi::url($eStructure, \bank\AggregatorUi::RECONNECT).'" post-id="'.$eBankAccount['id'].'"',
			TodoLib::BANK_IMPORT => 'href="'.new \bank\ImportUi()->getDepositUrl($eStructure, $eBankAccount, 'operations').'"',
		};

	}

	/** La dernière synchronisation d'un compte, aux formes de date de l'écran des imports bancaires (`\bank\ImportUi::getUpToDate()`). */
	private static function getBankSync(\bank\Import $eImportSync): string {

		if($eImportSync->empty()) {
			return s("Aucune synchronisation");
		}

		$at = $eImportSync['processedAt'] ?? $eImportSync['createdAt'];

		$values = [
			'date' => \util\DateUi::numeric($at, \util\DateUi::DATE),
			'time' => \util\DateUi::numeric($at, \util\DateUi::TIME_HOUR_MINUTE),
		];

		return (substr($at, 0, 10) === \Clock::date()) ?
			s("Dernière synchronisation aujourd'hui à {time}", $values) :
			s("Dernière synchronisation le {date} à {time}", $values);

	}

	private function getTransactionText(Transaction $eTransaction): string {

		$time = \util\DateUi::numeric($eTransaction['date'], \util\DateUi::TIME_HOUR_MINUTE);

		if($eTransaction->isPaidByAccount()) {
			return s("Remboursement payé par le Compte pro");
		} else if($eTransaction->isPayout()) {
			return s("Versement");
		} else if($eTransaction->isTransfer()) {
			return match($eTransaction['type']) {
				Transaction::DEBIT => s("Transfert de {value}", $time),
				Transaction::CREDIT => s("Reprise de transfert de {value}", $time),
			};
		} else if($eTransaction->isRefund()) {
			return s("Remboursement de {value}", $time);
		} else if($eTransaction['source'] !== Transaction::UNCLASSIFIED) {
			return s("Paiement de {value}", $time);
		} else if($eTransaction['description'] === NULL) {
			return s("Mouvement de {value}", $time);
		} else {
			// Le libellé que Stripe donne au mouvement, en entier, puis son heure
			return '<span class="text-break">'.encode($eTransaction['description']).'</span> <span class="cash-todo-list-time">'.s("de {value}", $time).'</span>';
		}

	}

	/** Ce qu'une transaction a en face : la vente ou le virement qui lui répond, ou ce qui manque, en atténué. */
	private function getTransactionFace(string $group, Transaction $eTransaction): string {

		if($eTransaction->isPayout()) {

			if($eTransaction->hasPayoutCashflows()) {
				return self::getMuted(p("{value} virement du même montant", "{value} virements du même montant", $eTransaction['cCashflowPayout']->count()));
			} else if($eTransaction['cCashflowTaken']->count() > 1) {
				return self::getMuted(s("{value} virements déjà enregistrés", $eTransaction['cCashflowTaken']->count()));
			} else if($eTransaction->hasPayoutTaken()) {
				return TransactionUi::getTakenPlace($eTransaction['cCashflowTaken']->first());
			} else if($eTransaction->isPayoutAwaited()) {
				return self::getMuted(s("Pas encore arrivé en banque"));
			} else {
				return self::getMuted(s("Aucun virement du même montant"));
			}

		}

		if($eTransaction['eSaleWaitingCreditNote']->notEmpty()) {
			return self::getSaleLink($eTransaction['eSaleWaitingCreditNote']);
		} else if($eTransaction['ePaymentFace']->notEmpty()) {

			$ePaymentFace = $eTransaction['ePaymentFace'];

			$h = self::getSaleLink($ePaymentFace['sale']);

			if($ePaymentFace['gap'] !== 0.0) {
				$h .= ' '.self::getMuted(s("écart de {value}", \util\TextUi::money(abs($ePaymentFace['gap']))));
			}

			if($eTransaction['proposals'] > 1) {
				$h .= ' '.self::getMuted($eTransaction->isRefund() ?
					s("proposé à {value} remboursements", $eTransaction['proposals']) :
					s("proposée à {value} paiements", $eTransaction['proposals']));
			}

			return $h;

		} else if($eTransaction['ePaymentMarketOpen']->notEmpty()) {
			return self::getSaleLink($eTransaction['ePaymentMarketOpen']['sale']).' '.self::getMuted(s("caisse enregistreuse ouverte"));
		} else if($eTransaction['ePaymentMemorized']->notEmpty() and $eTransaction['ePaymentMemorized']['isAmountAwaited']) {
			return self::getDocumentLink($eTransaction['ePaymentMemorized']);
		} else if($eTransaction->isTransfer()) {
			return self::getMuted(s("Compte à choisir"));
		} else if($eTransaction['source'] === Transaction::UNCLASSIFIED) {
			return self::getMuted(s("Mouvement non reconnu"));
		} else if($eTransaction['salesSameDay'] > 0) {
			return self::getMuted($eTransaction->isRefund() ?
				p("{value} avoir ce jour", "{value} avoirs ce jour", $eTransaction['salesSameDay']) :
				p("{value} vente ce jour", "{value} ventes ce jour", $eTransaction['salesSameDay']));
		} else {
			return self::getMuted($eTransaction->isRefund() ? s("Aucun avoir identifié") : s("Aucune vente identifiée"));
		}

	}

	/** Ce qui manque en face d'une vente, du plus sûr au plus incertain, dans l'ordre de `TodoLib::getSaleGroup()`. */
	private function getSaleText(\payment\Payment $ePayment): string {

		if($ePayment['isSuggestion'] === FALSE) {
			return self::getTransactionsWithoutSale(count($ePayment['groupTransactions']));
		} else if($ePayment['isBeforePartner']) {
			return s("Avant la période importée");
		} else if($ePayment['nTransactionFacing'] > 0) {
			return self::getTransactionsWithoutSale($ePayment['nTransactionFacing']);
		} else if($ePayment['ePaymentReconciled']->notEmpty()) {
			return s("Transaction déjà rapprochée de {sale}", ['sale' => TransactionUi::getSaleText($ePayment['ePaymentReconciled']['sale'])]);
		} else if($ePayment['isGroup']) {
			return self::getTransactionsWithoutSale(count($ePayment['groupTransactions']));
		} else {
			return s("Aucune transaction");
		}

	}

	private static function getTransactionsWithoutSale(int $transactions): string {
		return p("{value} transaction sans vente", "{value} transactions sans vente", $transactions);
	}

	/** Le règlement d'une vente au signe de la transaction qui lui répondrait : une suggestion porte sa valeur absolue et son sens. */
	private static function getSaleAmount(\payment\Payment $ePayment): float {

		return ($ePayment['isSuggestion'] and $ePayment['type'] === Cash::DEBIT) ? -$ePayment['amountIncludingVat'] : $ePayment['amountIncludingVat'];

	}

	/**
	 * Les ventes écartées de la file, dans une pile qui ne se prépare que dépliée. Une vente écartée
	 * s'écarte de tous les cahiers, et la pile ne montre que celles que ce cahier aurait mises dans sa
	 * file : la fenêtre de chacune l'y remet.
	 */
	private function getIgnored(Register $eRegister, \Collection $cSaleIgnored, bool $readonly): string {

		if($cSaleIgnored->empty()) {
			return '';
		}

		$body = '<div class="util-table util-table-even util-table-hover util-table-middle util-link-cover-wide cash-todo-excluded">';

			$body .= '<div class="util-table-head">';
				$body .= '<div>'.s("Date").'</div>';
				$body .= '<div>'.s("Vente").'</div>';
				$body .= '<div class="cash-todo-list-amount">'.s("Montant").'</div>';
				$body .= '<div></div>';
			$body .= '</div>';

			foreach($cSaleIgnored as $eSuggestion) {

				$body .= '<div class="util-table-row">';
					$body .= '<div class="cash-todo-list-date">'.self::getDay($eSuggestion['date']).'</div>';
					$body .= '<div class="cash-todo-list-face">'.self::getSuggestionLink($eSuggestion).'</div>';
					$body .= '<div class="cash-todo-list-amount">'.\util\TextUi::money($eSuggestion['type'] === Cash::DEBIT ? -$eSuggestion['amountIncludingVat'] : $eSuggestion['amountIncludingVat']).'</div>';
					$body .= '<div class="cash-todo-list-open">'.($readonly ? '' : '<a href="'.self::urlSale($eRegister, $eSuggestion).'" class="util-link-cover">'.\Asset::icon('chevron-right', ['class' => 'cash-todo-list-chevron']).'</a>').'</div>';
				$body .= '</div>';

			}

		$body .= '</div>';

		$label = p("{value} vente écartée", "{value} ventes écartées", $cSaleIgnored->count());

		return HeaderUi::getSummaryStack('excluded', 'eye-slash', $label, $cSaleIgnored->count(), $body);

	}

	/**
	 * La fenêtre d'une vente sans transaction (`TodoLib::getSale()`) : son constat, le geste qui le corrige, et « Écarter ».
	 * Celle d'une vente écartée la remet dans la file. Vide quand la file ne la porte plus, prise entre-temps par une
	 * transaction ou par un autre onglet. La page de la vente ne s'ouvre pas à qui ne tient que la comptabilité : il lui
	 * reste le constat et « Écarter ».
	 */
	public function getSalePanel(Register $eRegister, \payment\Payment $eSuggestion): \Panel {

		if($eSuggestion->empty()) {

			return new \Panel(
				id: 'panel-cash-todo-sale',
				title: self::getGroupLabel(TodoLib::GROUP_PAYMENT),
				width: \Panel::RECORD,
				body: '<p>'.s("Cette vente n'est plus à traiter.").'</p>'
			);

		}

		$partner = TransactionUi::getPartnerName($eRegister->getPartner());
		$day = self::getDay($eSuggestion['date']);

		$ePaymentReconciled = $eSuggestion['ePaymentReconciled'];
		$canSelling = \structure\Structure::getConnected()->canWriteSelling();

		if($eSuggestion['isIgnored']) {

			$title = s("Vente écartée");
			$text = s("Cette vente a été écartée des opérations à traiter.");
			$buttons = '<a data-ajax="'.\structure\StructureUi::urlConnected('/cash/suggestion:doRestore').'" post-origin="panel" post-id="'.$eRegister['id'].'" post-reference="'.$eSuggestion['reference'].'" class="btn btn-wrap btn-primary">'.s("Reprendre").'</a>';

		} else if($eSuggestion['isBeforePartner']) {

			$title = self::getGroupLabel(TodoLib::GROUP_IGNORE);
			$text = s("Les transactions {partner} sont importées depuis le {date}. Aucune ne peut correspondre à cette vente, réglée avant.", ['date' => self::getDay($eSuggestion['partnerFrom']), 'partner' => $partner]);
			$buttons = self::getIgnore($eRegister, $eSuggestion['source'], $eSuggestion['reference'], 'btn-primary');

		} else if($ePaymentReconciled->notEmpty()) {

			$title = self::getGroupLabel(TodoLib::GROUP_PAYMENT);
			$text = s("La transaction {partner} de {amount} du {date} est déjà rapprochée de {sale}.", [
				'partner' => $partner,
				'amount' => \util\TextUi::money($eSuggestion['eTransactionReconciled']['amount']),
				'date' => self::getDay($eSuggestion['eTransactionReconciled']['date']),
				'sale' => TransactionUi::getSaleText($ePaymentReconciled['sale']),
			]);

			if($eSuggestion['eCashReconciled']->notEmpty()) {
				$check = CashUi::getUrl($eSuggestion['eCashReconciled']);
			} else {
				$check = $canSelling ? \selling\SaleUi::url($ePaymentReconciled['sale']) : NULL;
			}

			$buttons = ($check === NULL) ? '' : '<a href="'.$check.'" class="btn btn-wrap btn-primary">'.s("Vérifier le rapprochement").'</a>';
			$buttons .= self::getIgnore($eRegister, $eSuggestion['source'], $eSuggestion['reference'], 'btn-outline-primary');

		} else {

			$title = self::getGroupLabel(TodoLib::GROUP_PAYMENT);
			$text = s("Aucune transaction {partner} de ce montant n'a été trouvée le {date}.", ['partner' => $partner, 'date' => $day]);
			$buttons = '';

			if($canSelling) {
				$text .= ' '.s("Si la vente a été réglée autrement, corrigez le règlement sur sa page.");
				$buttons .= '<a href="'.\selling\SaleUi::url($eSuggestion['sale']).'" class="btn btn-wrap btn-primary">'.s("Corriger le règlement").'</a>';
			}

			$buttons .= self::getIgnore($eRegister, $eSuggestion['source'], $eSuggestion['reference'], 'btn-outline-primary');

		}

		$body = '<p>'.$text.'</p>';
		$body .= '<div class="flex-buttons mt-2">'.$buttons.'</div>';

		return new \Panel(
			id: 'panel-cash-todo-sale',
			title: $title,
			subTitle: self::getSaleSubTitle($eSuggestion, \selling\SaleUi::getName($eSuggestion['sale'])),
			width: \Panel::RECORD,
			body: $body
		);

	}

	/** Le sous-titre d'une fenêtre ouverte sur une vente. La date est celle du règlement, qui n'est pas toujours celle de la vente. */
	public static function getSaleSubTitle(\payment\Payment $eSuggestion, string $sale): string {

		$values = [
			'sale' => $sale,
			'amount' => \util\TextUi::money($eSuggestion['amountIncludingVat']),
			'date' => \util\DateUi::numeric(substr($eSuggestion['date'], 0, 10)),
		];

		return $eSuggestion['sale']->isCreditNote() ?
			s("{sale} de {amount}, remboursé le {date}", $values) :
			s("{sale} de {amount}, réglée le {date}", $values);

	}

	/**
	 * La fenêtre d'un virement vu au relevé bancaire sans versement en face. Le cahier est alimenté par le compte du
	 * partenaire, pas par la banque : le mouvement n'y entre qu'avec son versement, que la prochaine actualisation rapporte.
	 */
	public function getCashflowPanel(Register $eRegister, \bank\Cashflow $eCashflow): \Panel {

		$partner = TransactionUi::getPartnerName($eRegister->getPartner());

		$buttons = '';

		if($eRegister->canUpdate() and $eRegister->acceptPartnerImport()) {
			$buttons .= '<a data-ajax="'.\structure\StructureUi::urlConnected('/cash/transaction:doRefresh').'" post-origin="panel" post-id="'.$eRegister['id'].'" class="btn btn-wrap btn-primary" data-waiter="'.s("Actualisation en cours...").'">'.s("Actualiser le cahier").'</a>';
		}

		$buttons .= '<a href="'.\bank\CashflowUi::url($eCashflow).'" class="btn btn-wrap btn-outline-primary">'.s("Voir l'opération bancaire").'</a>';
		$buttons .= self::getIgnore($eRegister, Cash::BANK_CASHFLOW, $eCashflow['id'], 'btn-outline-primary', s("Ce mouvement bancaire ne vous sera plus signalé comme absent de ce cahier de caisse. Écarter ce virement ?"));

		$body = '<p>'.s("Aucun versement {partner} de ce montant n'est dans le cahier.", ['partner' => $partner]).'</p>';
		$body .= '<div class="flex-buttons mt-2">'.$buttons.'</div>';

		return new \Panel(
			id: 'panel-cash-todo-cashflow',
			title: s("Virement en attente"),
			subTitle: s("{memo}, {amount} le {date}", [
				'memo' => encode($eCashflow->getMemo()),
				'amount' => \util\TextUi::money($eCashflow['amount']),
				'date' => self::getDay($eCashflow['date']),
			]),
			width: \Panel::RECORD,
			body: $body
		);

	}

	/** « Écarter » depuis une fenêtre de la file, où `register` ramène (`suggestion.v.php`). */
	public static function getIgnore(Register $eRegister, string $source, int $reference, string $class, ?string $confirm = NULL): string {
		return '<a data-ajax="'.\structure\StructureUi::urlConnected('/cash/suggestion:doIgnore').'" post-origin="panel" post-register="'.$eRegister['id'].'" post-source="'.$source.'" post-reference="'.$reference.'" class="btn btn-wrap '.$class.'"'.($confirm === NULL ? '' : ' data-confirm="'.$confirm.'"').'>'.s("Écarter").'</a>';
	}

	private function getRefresh(Register $eRegister): string {

		return '<a data-ajax="'.\structure\StructureUi::urlConnected('/cash/transaction:doRefresh').'" data-ajax-origin="panel" post-id="'.$eRegister['id'].'" class="btn btn-primary" data-waiter="'.s("Actualisation en cours...").'">'.s("Actualiser").'</a>';

	}

	private static function getSaleLink(\selling\Sale $eSale): string {
		return self::getLinkNamed(\selling\SaleUi::link($eSale, content: 'name'), TransactionUi::getSaleCustomer($eSale));
	}

	private static function getDocumentLink(\payment\Payment $ePayment): string {

		return match($ePayment['source']) {
			\payment\Payment::SALE => self::getSaleLink($ePayment['sale']),
			\payment\Payment::INVOICE => self::getLinkNamed(\selling\InvoiceUi::link($ePayment['invoice']), $ePayment['invoice']['customer']),
			\payment\Payment::INVOICING => self::getLinkNamed(\invoicing\InvoicingUi::link($ePayment['invoicing']), $ePayment['invoice']['customer']),
			\payment\Payment::WALLET => encode($ePayment['methodName']),
		};

	}

	/** Une vente sans transaction porte son client à part, celui du marché pour une vente de caisse (`SuggestionLib::getForSaleWithoutTransaction()`). */
	private static function getSuggestionLink(\payment\Payment $eSuggestion): string {
		return self::getLinkNamed(\selling\SaleUi::link($eSuggestion['sale'], content: 'name'), $eSuggestion['customer']);
	}

	private static function getLinkNamed(string $link, \selling\Customer $eCustomer): string {

		$h = '<span class="cash-todo-list-sale">';
			$h .= $link;
			$h .= '<span>'.encode($eCustomer->getName()).'</span>';
		$h .= '</span>';

		return $h;

	}

	private static function getMuted(string $text): string {

		return '<span class="color-muted">'.$text.'</span>';

	}

	/**
	 * L'année s'écrit toujours : un cahier repris loin dans le passé mêle plusieurs années dans la même liste,
	 * et une date sans année s'y lirait comme celle des lignes qui l'entourent.
	 */
	private static function getDay(string $date): string {

		return \util\DateUi::numeric(substr($date, 0, 10), \util\DateUi::DATE);

	}

}
?>
