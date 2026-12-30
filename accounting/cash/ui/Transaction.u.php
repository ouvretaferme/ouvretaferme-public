<?php
namespace cash;

class TransactionUi {

	public function __construct() {

		\Asset::css('cash', 'transaction.css');

	}

	/**
	 * Libellé d'une transaction que le partenaire ne décrit pas lui-même : versements, transferts et
	 * remboursements n'ont pas de description côté API, elle est portée ici et non stockée en base.
	 */
	public static function getText(Transaction $eTransaction): string {

		if($eTransaction->isPaidByAccount()) {
			return s("Remboursement payé par le Compte pro");
		} else if($eTransaction->isPayout()) {
			return match($eTransaction['partner']) {
				Transaction::STRIPE => s("Versement Stripe"),
				Transaction::SUMUP => s("Versement SumUp"),
			};
		} else if($eTransaction->isTransfer()) {
			return match($eTransaction['type']) {
				Transaction::DEBIT => s("Transfert Stripe"),
				Transaction::CREDIT => s("Reprise de transfert Stripe"),
			};
		} else if($eTransaction->isRefund()) {
			return match($eTransaction['partner']) {
				Transaction::STRIPE => s("Remboursement Stripe"),
				Transaction::SUMUP => s("Remboursement SumUp"),
			};
		} else {
			return match($eTransaction['partner']) {
				Transaction::STRIPE => s("Transaction Stripe"),
				Transaction::SUMUP => s("Transaction SumUp"),
			};
		}

	}

	public static function getPartnerLabel(string $partner): string {

		return self::getPartnerIcon($partner).' '.self::getPartnerName($partner);

	}

	public static function getPartnerName(string $partner): string {

		return match($partner) {
			Transaction::STRIPE => s("Stripe"),
			Transaction::SUMUP => s("SumUp"),
		};

	}

	public static function getPartnerIcon(string $partner, ?string $class = NULL): string {

		return match($partner) {
			Transaction::STRIPE => \Asset::icon('stripe', $class === NULL ? [] : ['class' => $class]),
			Transaction::SUMUP => PartnerUi::getLogo(Import::SUMUP, $class),
		};

	}

	/**
	 * Le versement SumUp se nomme par le jour de sa ligne au cahier, celle que les frais accompagnent : SumUp peut dater
	 * un versement du lendemain du virement que la banque a reçu (446,15 € reçus le 07/12/2026, datés du 08/12 par
	 * SumUp), et deux versements prendraient alors le même nom.
	 */
	public static function getFeeText(Transaction $eTransaction, ?string $description, string $date): string {

		return match($eTransaction['partner']) {
			Transaction::STRIPE => $description !== NULL ? s("Frais Stripe {value}", $description) : s("Frais Stripe"),
			Transaction::SUMUP => s("Frais SumUp · versement du {value}", \util\DateUi::numeric($date)),
		};

	}

	public static function getCardFeeText(string $date): string {

		return s("Commission de la remise carte du {value}", \util\DateUi::numeric($date));

	}

	public static function getGapText(?string $description): string {

		return ($description !== NULL) ?
			s("Écart de règlement · {value}", $description) :
			s("Écart de règlement");

	}

	public static function getLedgerFeeText(Transaction $eTransaction): string {

		return ($eTransaction['description'] !== NULL) ?
			s("Frais Stripe · {value}", $eTransaction['description']) :
			s("Frais Stripe");

	}

	public static function getDisputeText(Transaction $eTransaction, \selling\Sale $eSale): string {

		if($eSale->empty()) {
			return match($eTransaction['type']) {
				Transaction::DEBIT => s("Fonds retenus par Stripe pour un litige"),
				Transaction::CREDIT => s("Fonds rendus par Stripe après un litige"),
			};
		}

		$sale = lcfirst(\selling\SaleUi::getName($eSale));

		return match($eTransaction['type']) {
			Transaction::DEBIT => s("Fonds retenus par Stripe pour un litige sur la {sale}", ['sale' => $sale]),
			Transaction::CREDIT => s("Fonds rendus par Stripe après un litige sur la {sale}", ['sale' => $sale]),
		};

	}

	public static function getDisputeBadge(Transaction $eTransaction): string {

		$status = match($eTransaction['type']) {
			Transaction::DEBIT => $eTransaction['disputeStatus'],
			Transaction::CREDIT => Transaction::WON,
		};

		$class = match($status) {
			Transaction::OPEN => 'badge-info',
			Transaction::WON => 'badge-success',
			Transaction::LOST => 'badge-neutral',
		};

		return '<span class="badge '.$class.' ml-1">'.self::p('disputeStatus')->values[$status].'</span>';

	}

	public static function getDisputeFeeText(Transaction $eTransaction, \selling\Sale $eSale): string {

		if($eSale->empty()) {
			return ($eTransaction['fee'] > 0) ? s("Frais de litige Stripe") : s("Frais de litige Stripe rendus");
		}

		$sale = lcfirst(\selling\SaleUi::getName($eSale));

		return ($eTransaction['fee'] > 0) ?
			s("Frais de litige Stripe, {sale}", ['sale' => $sale]) :
			s("Frais de litige Stripe rendus, {sale}", ['sale' => $sale]);

	}

	/**
	 * Le rapprochement manuel d'un paiement. `$ePayment` choisit la vente à l'ouverture, celle que la file lui propose.
	 */
	public static function urlReconciliate(Transaction $eTransaction, ?string $origin = NULL, \payment\Payment $ePayment = new \payment\Payment()): string {

		$eTransaction->expects(['reconciliablePartial']);

		return \structure\StructureUi::urlConnected('/cash/transaction:reconciliate').'&id='.$eTransaction['id'].($eTransaction['reconciliablePartial'] ? '&partial=1' : '').($ePayment->empty() ? '' : '&payment='.$ePayment['id']).($origin === NULL ? '' : '&origin='.$origin);

	}

	public static function urlReconciliateCashflow(Transaction $eTransaction, ?string $origin = NULL): string {
		return \structure\StructureUi::urlConnected('/cash/transaction:reconciliateCashflow').'&id='.$eTransaction['id'].($origin === NULL ? '' : '&origin='.$origin);
	}

	public static function getCancelReconciliationConfirm(Transaction $eTransaction, Cash $eCash): string {

		$document = $eCash['sale']->notEmpty() ?
			\selling\SaleUi::getName($eCash['sale']) :
			\selling\InvoiceUi::getName($eCash['invoice']);

		if($eTransaction['reconciliation'] === Transaction::GROUP) {

			return s("Vous allez annuler le rapprochement de la {sale} avec toutes les transactions {partner} du {date} qui paient ensemble son règlement. Elles redeviennent à rapprocher. Continuer ?", [
				'sale' => lcfirst($document),
				'partner' => self::getPartnerName($eTransaction['partner']),
				'date' => \util\DateUi::numeric($eTransaction['date'], \util\DateUi::DATE)
			]);

		}

		if($eTransaction['reconciliation'] === Transaction::SUM) {

			return s("Vous allez annuler le rapprochement de la {sale} avec toutes les transactions {partner} du {date} entre lesquelles son règlement a été découpé. La vente retrouvera un seul règlement. Continuer ?", [
				'sale' => lcfirst($document),
				'partner' => self::getPartnerName($eTransaction['partner']),
				'date' => \util\DateUi::numeric($eTransaction['date'], \util\DateUi::DATE)
			]);

		}

		return s("Vous allez annuler le rapprochement de la {sale} avec la transaction {partner} de {time}. Continuer ?", [
			'sale' => lcfirst($document),
			'partner' => self::getPartnerName($eTransaction['partner']),
			'time' => \util\DateUi::numeric($eTransaction['date'], \util\DateUi::TIME_HOUR_MINUTE)
		]);

	}

	/**
	 * Le rattrapage d'un rapprochement que l'import n'a pas su faire : un règlement en ligne sans
	 * identifiant Stripe enregistré, ou un document du montant exact sur lequel aucun règlement n'a
	 * encore été posé. Le cahier n'y mène que s'il y a au moins un candidat.
	 *
	 * Une ligne de la file « À traiter » ouvre ce panneau, sans autre geste à elle : il porte donc aussi les deux autres
	 * issues du paiement, plusieurs transactions pour une vente et la saisie manuelle.
	 *
	 * Le montant exact vient toujours en premier. Avec `$partial`, le paiement partiel s'ouvre dans son cadre, sous le
	 * premier, qui garde sa place et la vente proposée.
	 */
	public function reconciliate(Transaction $eTransaction, \Collection $cPayment, \Collection $cElement, bool $partial, float $gapMax, bool $isCashReceipts, \payment\Payment $ePaymentSelected = new \payment\Payment(), ?string $origin = NULL, bool $groupable = FALSE, int $shared = 0, ?int $payment = NULL, \Collection $cElementPartial = new \Collection()): \Panel {

		$notice = '';

		if($shared > 0) {

			$values = ['sale' => ucfirst(self::getSaleText($ePaymentSelected['sale']))];

			$notice = '<p class="mt-1">'.($ePaymentSelected['sale']->isCreditNote() ?
				p("{sale} est aussi proposé à un autre remboursement.", "{sale} est aussi proposé à {value} autres remboursements.", $shared, $values) :
				p("{sale} est aussi proposée à un autre paiement.", "{sale} est aussi proposée à {value} autres paiements.", $shared, $values)).'</p>';

		}

		$buttons = $groupable ? '<a href="'.self::urlReconciliateGroup($eTransaction, $origin).'" class="btn btn-wrap btn-outline-primary">'.self::getReconciliateGroupLabel().'</a>' : '';

		$hasDocument = ($cPayment->notEmpty() or $cElement->notEmpty() or $cElementPartial->notEmpty());
		$create = $eTransaction->acceptCreateCash() ? self::getCreateCash($eTransaction, $hasDocument ? 'btn-outline-primary' : 'btn-primary') : '';

		if($eTransaction->acceptPartial()) {

			$h = '<div class="util-block-optional">';
				$h .= '<h3>'.s("Rapprocher un paiement entier").'</h3>';
				$h .= $notice;
				$h .= $this->getReconciliateForm($eTransaction, $cPayment, $cElement, FALSE, $gapMax, $isCashReceipts, $ePaymentSelected, $origin, $buttons);
			$h .= '</div>';

			$h .= '<div class="util-block-optional">';
				$h .= '<h3>'.s("... ou rapprocher un paiement partiel").'</h3>';
				$h .= $partial ?
					$this->getReconciliateForm($eTransaction, new \Collection(), $cElementPartial, TRUE, $gapMax, $isCashReceipts, new \payment\Payment(), $origin) :
					$this->getReconciliatePartialLink($eTransaction, $origin, $payment);
			$h .= '</div>';

			if($create !== '') {
				$h .= '<div class="flex-buttons">'.$create.'</div>';
			}

		} else {
			$h = $notice.$this->getReconciliateForm($eTransaction, $cPayment, $cElement, FALSE, $gapMax, $isCashReceipts, $ePaymentSelected, $origin, $buttons.$create);
		}

		// Un remboursement se rapproche d'un avoir, jamais d'une vente
		if($eTransaction->isRefund()) {
			$title = $ePaymentSelected->notEmpty() ? s("Confirmer l'avoir") : s("Choisir l'avoir");
		} else {
			$title = $ePaymentSelected->notEmpty() ? s("Confirmer la vente") : TodoUi::getGroupLabel(TodoLib::GROUP_SALE);
		}

		return new \Panel(
			id: 'panel-transaction-reconciliate',
			title: $title,
			subTitle: self::getReconciliateSubTitle($eTransaction),
			width: \Panel::RECORD,
			body: $h,
		);

	}

	/**
	 * Les documents d'un seul rapprochement, du montant exact ou en paiement partiel, et de quoi en choisir un. `$buttons`
	 * suit le bouton qui rapproche.
	 */
	private function getReconciliateForm(Transaction $eTransaction, \Collection $cPayment, \Collection $cElement, bool $partial, float $gapMax, bool $isCashReceipts, \payment\Payment $ePaymentSelected, ?string $origin, string $buttons = ''): string {

		$h = '';

		if($cPayment->empty() and $cElement->empty()) {

			$h .= '<div class="util-block-info mb-0">';
				$h .= match(TRUE) {
					$partial => s("Aucun document avec un solde suffisant n'a été trouvé sur les {value} mois entourant cette transaction.", CashSetting::PARTNER_DELAY_RECONCILIATION),
					$eTransaction->isRefund() => s("Aucun avoir du même montant n'a été trouvé sur les {value} mois entourant ce remboursement.", CashSetting::PARTNER_DELAY_RECONCILIATION),
					default => s("Aucun règlement ni vente ou facture du même montant n'a été trouvé sur les {value} mois entourant cette transaction.", CashSetting::PARTNER_DELAY_RECONCILIATION),
				};
			$h .= '</div>';

		} else {

			$form = new \util\FormUi();
			$formId = $partial ? 'transaction-reconciliate-partial' : 'transaction-reconciliate';
			$warning = $ePaymentSelected->notEmpty() ? self::getGapWarning($ePaymentSelected['gap'], $ePaymentSelected['gapBeyond'], $gapMax, $isCashReceipts) : '';

			if($partial) {
				$h .= \util\FormUi::info(s("Seuls les documents dont il reste au moins {value} à régler sont proposés.", \util\TextUi::money($eTransaction['amount'])));
			}

			$h .= $form->openAjax(\structure\StructureUi::urlConnected('/cash/transaction:doReconciliateManually'), ['id' => $formId]);

				$h .= $form->hidden('id', $eTransaction['id']);
				$h .= $form->hidden('partial', $partial ? 1 : 0);
				$h .= $form->hidden('source', '');

				if($origin !== NULL) {
					$h .= $form->hidden('origin', $origin);
				}

				$h .= $this->getReconciliateTable($form, $eTransaction, $cPayment, $cElement, $gapMax, $isCashReceipts, $ePaymentSelected);
				$h .= '<div class="'.self::getGapWarningClass($isCashReceipts).' transaction-gap-warning mt-1"'.($warning === '' ? ' hidden' : '').'>'.$warning.'</div>';

			$h .= $form->close();

			$buttons = $form->submit($ePaymentSelected->notEmpty() ? s("Confirmer") : s("Rapprocher"), [
				'form' => $formId,
				'class' => 'btn btn-wrap btn-primary',
				'data-waiter' => s("Rapprochement en cours..."),
			]).$buttons;

		}

		if($buttons !== '') {
			$h .= '<div class="flex-buttons mt-2">'.$buttons.'</div>';
		}

		return $h;

	}

	/**
	 * Le lien qui ouvre le paiement partiel dans son cadre. `$payment` le suit : la vente proposée à l'ouverture reste choisie
	 * au-dessus.
	 */
	private function getReconciliatePartialLink(Transaction $eTransaction, ?string $origin, ?int $payment): string {

		$url = \structure\StructureUi::urlConnected('/cash/transaction:reconciliate').'&id='.$eTransaction['id'].'&partial=1'.($payment === NULL ? '' : '&payment='.$payment).($origin === NULL ? '' : '&origin='.$origin);

		return '<a data-ajax="'.$url.'" data-ajax-method="get" class="btn btn-wrap btn-outline-primary">'.s("Voir les ventes et factures à régler").'</a>';

	}

	/** « Saisir dans le cahier », l'issue de toute transaction sans document (`Transaction::acceptCreateCash()`). */
	public static function getCreateCash(Transaction $eTransaction, string $class, ?string $label = NULL): string {
		return '<a href="'.CashUi::urlCreateTransaction($eTransaction).'" class="btn btn-wrap '.$class.'">'.($label ?? TodoUi::getGroupLabel(TodoLib::GROUP_ENTER)).'</a>';
	}

	/** Le rapprochement d'une transaction dont la fenêtre propose d'abord un autre geste. */
	public static function getReconciliateDocument(Transaction $eTransaction): string {

		$label = $eTransaction->isRefund() ? s("Rapprocher avec un avoir") : s("Rapprocher avec une vente ou une facture");

		return '<a href="'.self::urlReconciliate($eTransaction, 'panel').'" class="btn btn-wrap btn-outline-primary">'.$label.'</a>';

	}

	/** Les autres issues d'un remboursement, dans la fenêtre qui en crée l'avoir (`\selling\SaleUi::creditNote()`), pour qui tient le cahier. */
	public static function getWithoutCreditNote(Transaction $eTransaction): string {

		if($eTransaction['register']->assertTodo() === FALSE) {
			return '';
		}

		$h = $eTransaction['reconciliable'] ? self::getReconciliateDocument($eTransaction) : '';

		if($eTransaction->acceptCreateCash()) {
			$h .= self::getCreateCash($eTransaction, 'btn-outline-primary');
		}

		return $h;

	}

	/** Une vente dans une phrase, son article compris. */
	public static function getSaleText(\selling\Sale $eSale): string {
		return $eSale->isCreditNote() ? s("l'avoir n°{value}", $eSale['document']) : s("la vente n°{value}", $eSale['document']);
	}

	private function getReconciliateTable(\util\FormUi $form, Transaction $eTransaction, \Collection $cPayment, \Collection $cElement, float $gapMax, bool $isCashReceipts, \payment\Payment $ePaymentSelected): string {

		\Asset::css('payment', 'payment.css');

		$showWarning = 'var w = this.form.querySelector(\'.transaction-gap-warning\'); w.textContent = this.dataset.gapWarning || \'\'; w.hidden = (w.textContent === \'\');';
		// Le bouton est hors du formulaire, qu'il désigne par son attribut `form`, et `form.id` rendrait le champ caché `id`. Seule une facture morte demande une confirmation : le panneau est déjà celle des autres
		$showConfirm = 'var s = document.querySelector(\'[type=submit][form="\' + this.form.getAttribute(\'id\') + \'"]\'); if(this.dataset.confirmDead) { s.dataset.confirm = this.dataset.confirmDead; } else { delete s.dataset.confirm; }';

		// Un règlement et un document sont deux champs, dont le navigateur garderait chacun un choix : l'envoi prendrait toujours le règlement
		$uncheck = fn(string $name) => 'for(var i of this.form.querySelectorAll(\'[name='.$name.']\')) { i.checked = false; } ';

		$h = '<table class="tr-even">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th></th>';
					$h .= '<th>'.s("Document").'</th>';
					$h .= '<th>'.s("Client").'</th>';
					$h .= '<th class="hide-sm-down">'.s("Date").'</th>';
					$h .= '<th class="text-end">'.s("Montant").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				foreach($cPayment as $ePayment) {

					$eSale = $ePayment['sale'];

					$h .= $this->getReconciliateRow(
						$form->inputRadio('payment', $ePayment['id'], selectedValue: $ePaymentSelected->empty() ? NULL : $ePaymentSelected['id'], attributes: ['data-gap-warning' => self::getGapWarning($ePayment['gap'], $ePayment['gapBeyond'], $gapMax, $isCashReceipts), 'onclick' => $uncheck('element').$showWarning.' '.$showConfirm]),
						$eSale->notEmpty() ? \selling\SaleUi::link($eSale, newTab: TRUE, content: 'name', size: 'btn-xs') : '',
						$eSale->notEmpty() ? encode(self::getSaleCustomer($eSale)->getName()) : '',
						self::getPaymentDate($eTransaction, $ePayment),
						$ePayment['amountIncludingVat'],
						$this->getReconciliateNote($eTransaction['register'], $ePayment),
						$ePayment['gap']
					);

				}

				foreach($cElement as $eElement) {

					[$source, $link, $counterparty, $date, $amount] = match(TRUE) {

						$eElement instanceof \selling\Sale => [
							Cash::SELL_SALE,
							\selling\SaleUi::link($eElement, newTab: TRUE, content: 'name', size: 'btn-xs'),
							encode(self::getSaleCustomer($eElement)->getName()),
							\util\DateUi::numeric($eElement['deliveredAt']),
							$eElement['priceIncludingVat'],
						],

						$eElement instanceof \selling\Invoice => [
							Cash::SELL_INVOICE,
							\selling\InvoiceUi::link($eElement, newTab: TRUE),
							encode($eElement['customer']->getName()),
							\util\DateUi::numeric($eElement['date']),
							$eElement['netPriceIncludingVat'],
						],

						$eElement instanceof \invoicing\Invoicing => [
							Cash::INVOICING,
							\invoicing\InvoicingUi::link($eElement, newTab: TRUE, icon: TRUE),
							encode(\invoicing\InvoicingUi::getThirdPartyCounterpart($eElement)['name'] ?? ''),
							\util\DateUi::numeric($eElement['date']),
							$eElement->getRequiredAmount(),
						],

					};

					$eInvoicingDead = ($eElement instanceof \invoicing\Invoicing and $eElement->isDead()) ? $eElement : new \invoicing\Invoicing();

					if($eInvoicingDead->notEmpty()) {
						$link .= '<div class="mt-1">'.new \invoicing\InvoicingUi()->getStatusUpdate($eInvoicingDead, readonly: TRUE).'</div>';
					}

					$h .= $this->getReconciliateRow(
						$form->inputRadio('element', $eElement['id'], attributes: [
							'data-confirm-dead' => $eInvoicingDead->notEmpty() ? new \invoicing\InvoicingUi()->getDeadReconciliationText($eInvoicingDead).' '.s("Rapprocher cette facture ?") : NULL,
							'onclick' => $uncheck('payment').'this.form.querySelector(\'[name=source]\').value = "'.$source.'"; '.$showWarning.' '.$showConfirm,
						]),
						$link,
						$counterparty,
						$date,
						$amount,
						s("Aucun règlement enregistré")
					);

				}

			$h .= '</tbody>';

		$h .= '</table>';

		return $h;

	}

	/** Sans `$canReconciliate`, les transactions se lisent sans se choisir, et la vente peut encore être écartée. */
	public function reconciliateTransaction(Register $eRegister, \payment\Payment $eSuggestion, \Collection $cTransaction, float $gapMax, ?string $origin = NULL, bool $canReconciliate = TRUE): \Panel {

		$partner = $eRegister->getPartner();

		$form = new \util\FormUi();

		$h = $form->openAjax(\structure\StructureUi::urlConnected('/cash/transaction:doReconciliateManually'));

			if($origin !== NULL) {
				$h .= $form->hidden('origin', $origin);
			}

			if($cTransaction->empty()) {

				$h .= '<div class="util-block-info">'.s("Aucune transaction {partner} en attente ne correspond à cette vente.", ['partner' => self::getPartnerName($partner)]).'</div>';

			} else {

				if($canReconciliate) {
					$h .= $form->hidden('payment', $eSuggestion['reference']);
				} else {
					$h .= '<div class="util-block-info">'.s("Seul un administrateur de votre structure peut rapprocher cette vente.").'</div>';
				}

				// Chaque transaction porte le régime de sa propre date : le bloc partagé prend la classe de celle qu'on coche
				$showWarning = 'var w = this.form.querySelector(\'.transaction-gap-warning\'); w.classList.remove(\'util-info\', \'util-warning\'); w.classList.add(this.dataset.gapWarningClass); w.textContent = this.dataset.gapWarning || \'\'; w.hidden = (w.textContent === \'\');';

				$table = '<table class="tr-even">';

					$table .= '<thead>';
						$table .= '<tr>';
							$table .= '<th></th>';
							$table .= '<th>'.s("Transaction").'</th>';
							$table .= '<th>'.s("Date").'</th>';
							$table .= '<th class="text-end">'.s("Montant").'</th>';
						$table .= '</tr>';
					$table .= '</thead>';

					$table .= '<tbody>';

						foreach($cTransaction as $eTransaction) {

							$table .= $this->getReconciliateRow(
								$canReconciliate === FALSE ? '' : $form->inputRadio('id', $eTransaction['id'], attributes: ['required' => TRUE, 'data-gap-warning' => self::getGapWarning($eTransaction['gap'], $eTransaction['gapBeyond'], $gapMax, $eTransaction['isCashReceipts']), 'data-gap-warning-class' => self::getGapWarningClass($eTransaction['isCashReceipts']), 'onclick' => $showWarning]),
								$eTransaction->isRefund() ? s("Remboursement") : s("Paiement"),
								NULL,
								self::getDate($eTransaction),
								$eTransaction->getSignedAmount(),
								gap: $eTransaction['gap']
							);

						}

					$table .= '</tbody>';

				$table .= '</table>';

				$h .= $table.'<div class="transaction-gap-warning mt-1" hidden></div>';

			}

			$buttons = ($cTransaction->empty() or $canReconciliate === FALSE) ? '' : $form->submit(s("Rapprocher"), ['class' => 'btn btn-wrap btn-primary', 'data-waiter' => s("Rapprochement en cours...")]);

			if($eSuggestion->notEmpty()) {
				$buttons .= TodoUi::getIgnore($eRegister, $eSuggestion['source'], $eSuggestion['reference'], 'btn-outline-primary');
			}

			if($buttons !== '') {
				$h .= '<div class="flex-buttons mt-2">'.$buttons.'</div>';
			}

		$h .= $form->close();

		return new \Panel(
			id: 'panel-transaction-reconciliate-transaction',
			title: match($partner) {
				Transaction::STRIPE => s("Choisir la transaction {icon} Stripe", ['icon' => self::getPartnerIcon(Transaction::STRIPE)]),
				Transaction::SUMUP => s("Choisir la transaction {icon} SumUp", ['icon' => self::getPartnerIcon(Transaction::SUMUP)]),
			},
			subTitle: $eSuggestion->empty() ? NULL : TodoUi::getSaleSubTitle($eSuggestion, \selling\SaleUi::getTitle($eSuggestion['sale'])),
			width: \Panel::RECORD,
			body: $h,
		);

	}

	/**
	 * `$payment` choisit la vente à l'ouverture, depuis la ligne de cette vente dans la file « À traiter ».
	 */
	public static function urlReconciliateGroup(Transaction $eTransaction, ?string $origin = NULL, ?int $payment = NULL): string {
		return \structure\StructureUi::urlConnected('/cash/transaction:reconciliateGroup').'&id='.$eTransaction['id'].($payment === NULL ? '' : '&payment='.$payment).($origin === NULL ? '' : '&origin='.$origin);
	}

	public static function getReconciliateGroupLabel(): string {
		return s("Rapprocher plusieurs transactions d'une vente");
	}

	/**
	 * Plusieurs transactions du même jour qui paient ensemble une vente, simple ou de caisse d'un marché clos : le
	 * terminal a passé une transaction par client, la structure a saisi une vente pour tout le marché. Chaque case cochée et le choix de la
	 * vente rechargent le panneau, qui dit le total coché et l'écart avant le rapprochement.
	 *
	 * Dans la file « À traiter », ces transactions n'ont pas de ligne à elles, celle de la vente les dit toutes : la seule
	 * cochée (`$eTransactionAlone`) peut donc aussi être rapprochée d'une autre vente ou saisie, et la vente
	 * (`$eSuggestion`) être écartée.
	 */
	public function reconciliateGroup(Transaction $eTransaction, \Collection $cPayment, \Collection $cTransaction, \payment\Payment $ePaymentSelected, array $group, float $gapMax, bool $isCashReceipts, ?string $origin = NULL, Transaction $eTransactionAlone = new Transaction(), \payment\Payment $eSuggestion = new \payment\Payment()): \Panel {

		\Asset::css('payment', 'payment.css');

		$partner = self::getPartnerName($eTransaction['partner']);
		$day = \util\DateUi::numeric(substr($eTransaction['date'], 0, 10));

		if($cPayment->empty()) {

			$h = \main\DesignUi::getCallout('info', s("Aucune vente livrée le {date} ne peut être rapprochée de cette transaction et d'autres transactions {partner} en attente du même jour.", ['date' => $day, 'partner' => $partner]));

		} else {

			$submit = 'this.form.dispatchEvent(new CustomEvent("submit"));';

			$formChoice = new \util\FormUi();

			$h = $formChoice->openAjax(\structure\StructureUi::urlConnected('/cash/transaction:reconciliateGroup'), ['method' => 'get']);

				$h .= $formChoice->hidden('id', $eTransaction);
				// Sans case cochée, le formulaire ne poste aucune transaction : ce champ le distingue de l'ouverture du panneau
				$h .= $formChoice->hidden('chosen', 1);

				if($origin !== NULL) {
					$h .= $formChoice->hidden('origin', $origin);
				}

				// Les ventes candidates sont du jour des transactions, que le titre du second tableau donne : sans colonne de
				// date, le tableau tient sur un téléphone sans défiler
				$table = '<table class="tr-even">';
					$table .= '<thead>';
						$table .= '<tr>';
							$table .= '<th></th>';
							$table .= '<th>'.s("Vente").'</th>';
							$table .= '<th>'.s("Client").'</th>';
							$table .= '<th class="text-end">'.s("Montant").'</th>';
						$table .= '</tr>';
					$table .= '</thead>';
					$table .= '<tbody>';

						foreach($cPayment as $ePayment) {

							$note = $this->getReconciliateNote($eTransaction['register'], $ePayment);

							$table .= '<tr>';
								$table .= '<td class="td-min-content">'.$formChoice->inputRadio('payment', $ePayment['id'], selectedValue: $ePaymentSelected->empty() ? NULL : $ePaymentSelected['id'], attributes: ['onclick' => $submit]).'</td>';
								$table .= '<td class="td-min-content">'.\selling\SaleUi::link($ePayment['sale'], newTab: TRUE, content: 'name', size: 'btn-xs').'</td>';
								$table .= '<td>';
									$table .= encode(self::getSaleCustomer($ePayment['sale'])->getName());
									if($note !== NULL) {
										$table .= '<br/><small class="color-muted">'.$note.'</small>';
									}
								$table .= '</td>';
								$table .= '<td class="text-end">'.\util\TextUi::money($ePayment['amountIncludingVat']).'</td>';
							$table .= '</tr>';

						}

					$table .= '</tbody>';
				$table .= '</table>';

				$h .= $table;

				$checkedAll = ($group['count'] === $cTransaction->count());

				$table = '<table class="tr-even">';
					$table .= '<thead>';
						$table .= '<tr>';
							$table .= '<th class="td-min-content">'.$formChoice->inputCheckbox(NULL, '1', ['checked' => $checkedAll, 'title' => $checkedAll ? s("Tout décocher") : s("Tout cocher"), 'oninput' => 'CheckboxField.all(this.form, this.checked, \'[name="transactions[]"]\'); '.$submit]).'</th>';
							$table .= '<th>'.s("Transaction").'</th>';
							$table .= '<th class="text-end">'.s("Montant").'</th>';
						$table .= '</tr>';
					$table .= '</thead>';
					$table .= '<tbody>';

						foreach($cTransaction as $eTransactionGroup) {

							$table .= '<tr>';
								$table .= '<td class="td-min-content">'.$formChoice->inputCheckbox('transactions[]', $eTransactionGroup['id'], ['checked' => $eTransactionGroup['checked'], 'onclick' => $submit]).'</td>';
								$table .= '<td>'.self::getDate($eTransactionGroup).'</td>';
								$table .= '<td class="text-end">'.\util\TextUi::money($eTransactionGroup['amount']).'</td>';
							$table .= '</tr>';

						}

					$table .= '</tbody>';
					$table .= '<tfoot>';
						$table .= '<tr>';
							$table .= '<td></td>';
							$table .= '<td>'.p("{value} transaction cochée", "{value} transactions cochées", $group['count']).'</td>';
							$table .= '<td class="text-end">'.\util\TextUi::money($group['sum']).'</td>';
						$table .= '</tr>';
					$table .= '</tfoot>';
				$table .= '</table>';

				$h .= $table;

			$h .= $formChoice->close();

			$h .= $this->getReconciliateGroupSubmit($eTransaction, $cTransaction, $ePaymentSelected, $group, $gapMax, $isCashReceipts, $origin, $eTransactionAlone, $eSuggestion);

		}

		return new \Panel(
			id: 'panel-transaction-reconciliate-group',
			title: TodoUi::getGroupLabel(TodoLib::GROUP_TRANSACTIONS),
			subTitle: s("Transactions {icon} {partner} du {date}", ['icon' => self::getPartnerIcon($eTransaction['partner']), 'partner' => $partner, 'date' => $day]),
			width: \Panel::RECORD,
			body: $h,
		);

	}

	/**
	 * L'écart et le bouton, sous le choix : le formulaire qui poste ne reprend que ce que le panneau affiche.
	 */
	private function getReconciliateGroupSubmit(Transaction $eTransaction, \Collection $cTransaction, \payment\Payment $ePaymentSelected, array $group, float $gapMax, bool $isCashReceipts, ?string $origin, Transaction $eTransactionAlone, \payment\Payment $eSuggestion): string {

		$buttons = '';

		if($eTransactionAlone->notEmpty()) {

			if($eTransactionAlone['reconciliable']) {
				$buttons .= '<a href="'.self::urlReconciliate($eTransactionAlone, $origin).'" class="btn btn-wrap btn-outline-primary">'.TodoUi::getGroupLabel(TodoLib::GROUP_SALE).'</a>';
			}

			if($eTransactionAlone->acceptCreateCash()) {
				$buttons .= self::getCreateCash($eTransactionAlone, 'btn-outline-primary');
			}

		}

		if($eSuggestion->notEmpty()) {
			$buttons .= TodoUi::getIgnore($eTransaction['register'], $eSuggestion['source'], $eSuggestion['reference'], 'btn-outline-primary');
		}

		if($ePaymentSelected->empty()) {
			return \main\DesignUi::getCallout('info', s("Choisissez la vente de ces transactions.")).($buttons === '' ? '' : '<div class="flex-buttons mt-2">'.$buttons.'</div>');
		}

		$h = '';

		if($group['count'] === 0) {
			$h .= \main\DesignUi::getCallout('info', s("Cochez les transactions de cette vente."));
		} else if($group['count'] === 1) {
			$h .= \main\DesignUi::getCallout('info', s("Cochez les autres transactions de cette vente."));
		} else if($group['gapRefused']) {
			$h .= \main\DesignUi::getCallout('danger', s("L'écart de {gap} dépasse l'écart maximum de {max} réglé pour votre structure. Cochez les autres transactions de cette vente.", ['gap' => \util\TextUi::money(abs($group['gap'])), 'max' => \util\TextUi::money($gapMax)]));
		} else if($group['accepted'] === FALSE) {
			$h .= \main\DesignUi::getCallout('danger', s("Les transactions cochées dépassent la vente de plus de {value}.", \util\TextUi::money(CashSetting::PARTNER_MANUAL_GAP_MAX)));
		} else if($group['gap'] !== 0.0) {

			$h .= '<div class="mb-1">'.\bank\ReconciliationUi::getAccountingGap(\structure\Structure::getConnected(), $group['gap'], $gapMax).'</div>';

			$warning = self::getGapWarning($group['gap'], $group['gapBeyond'], $gapMax, $isCashReceipts);

			if($warning !== '') {
				$h .= '<div class="'.self::getGapWarningClass($isCashReceipts).' mb-1">'.$warning.'</div>';
			}

		}

		$form = new \util\FormUi();

		$h .= $form->openAjax(\structure\StructureUi::urlConnected('/cash/transaction:doReconciliateGroup'));

			$eTransactionHead = new Transaction();

			foreach($cTransaction as $eTransactionGroup) {

				if($eTransactionGroup['checked']) {

					$h .= $form->hidden('transactions[]', $eTransactionGroup);

					if($eTransactionHead->empty()) {
						$eTransactionHead = $eTransactionGroup;
					}

				}

			}

			// Le rapprochement part d'une transaction cochée, dont les droits et l'état sont jugés
			$h .= $form->hidden('id', $eTransactionHead->empty() ? $eTransaction : $eTransactionHead);
			$h .= $form->hidden('payment', $ePaymentSelected);

			if($origin !== NULL) {
				$h .= $form->hidden('origin', $origin);
			}

			$confirm = ($group['gap'] === 0.0) ?
				p("Rapprocher {value} transaction de {sale} ?", "Rapprocher {value} transactions de {sale} ?", $group['count'], ['sale' => self::getSaleText($ePaymentSelected['sale'])]) :
				p("Rapprocher {value} transaction de {sale}, avec un écart de {gap} ?", "Rapprocher {value} transactions de {sale}, avec un écart de {gap} ?", $group['count'], ['sale' => self::getSaleText($ePaymentSelected['sale']), 'gap' => \util\TextUi::money(abs($group['gap']))]);

			$attributes = [
				'class' => 'btn btn-wrap btn-primary',
				'data-confirm' => $confirm,
				'data-waiter' => s("Rapprochement en cours..."),
			];

			if($group['accepted'] === FALSE) {
				$attributes['disabled'] = TRUE;
			}

			$h .= '<div class="flex-buttons mt-2">'.$form->submit(s("Rapprocher"), $attributes).$buttons.'</div>';

		$h .= $form->close();

		return $h;

	}

	/** Au livre des recettes, l'écart ne laisse rien à régulariser : il s'annonce comme une information, pas comme un risque. */
	private static function getGapWarningClass(bool $isCashReceipts): string {
		return $isCashReceipts ? 'util-info' : 'util-warning';
	}

	private static function getGapWarning(float $gap, bool $gapBeyond, float $gapMax, bool $isCashReceipts): string {

		if($gapBeyond === FALSE) {
			return '';
		}

		// Au livre des recettes, le maximum ne change pas où va l'écart (`AccountLib::getGapAccountNumber()`) : le texte ne le cite pas
		if($isCashReceipts) {
			return ($gap > 0) ?
				s("L'écart de {value} sera porté en recette.", \util\TextUi::money(abs($gap))) :
				s("L'écart de {value} sera porté en dépense.", \util\TextUi::money(abs($gap)));
		}

		$values = ['amount' => \util\TextUi::money(abs($gap)), 'max' => \util\TextUi::money($gapMax)];

		return s("L'écart de {amount} dépasse l'écart maximum de {max} réglé pour votre structure : il sera porté sur le compte d'attente 471, à régulariser dans votre comptabilité.", $values);

	}

	/**
	 * Une vente de caisse n'a le plus souvent pas de client : c'est toujours le marché qui la porte qui la nomme.
	 */
	public static function getSaleCustomer(\selling\Sale $eSale): \selling\Customer {

		if($eSale->isMarketSale()) {
			return $eSale['marketParent']['customer'];
		} else {
			return $eSale['customer'];
		}

	}

	/**
	 * Un paiement SumUp ne porte aucune référence à sa vente : deux ventes du même montant le même jour
	 * ne se départagent qu'à l'heure. `paidAt` n'en a pas, l'heure est celle de la saisie du règlement
	 * quand elle a eu lieu le jour même, ce qui est le cas d'une vente de caisse réglée au terminal.
	 */
	private static function getPaymentDate(Transaction $eTransaction, \payment\Payment $ePayment): ?string {

		$date = self::getPaymentDay($ePayment);

		if(self::hasPaymentTime($eTransaction, $ePayment)) {
			return \util\DateUi::numeric($ePayment['createdAt'], \util\DateUi::DATE_HOUR_MINUTE);
		}

		return ($date === NULL) ? NULL : \util\DateUi::numeric($date);

	}

	public static function getPaymentDay(\payment\Payment $ePayment): ?string {

		return $ePayment['paidAt'] ?? ($ePayment['sale']->notEmpty() ? $ePayment['sale']['deliveredAt'] : NULL);

	}

	public static function hasPaymentTime(Transaction $eTransaction, \payment\Payment $ePayment): bool {

		$date = self::getPaymentDay($ePayment);

		return (
			$eTransaction['partner'] === Transaction::SUMUP and
			$date !== NULL and
			substr($ePayment['createdAt'], 0, 10) === $date
		);

	}

	private function getReconciliateNote(Register $eRegister, \payment\Payment $ePayment): ?string {

		$notes = [];

		if($eRegister->isCardFallback($ePayment)) {
			$notes[] = \payment\MethodUi::getName($ePayment['method']);
		}

		if($ePayment['status'] === \payment\Payment::NOT_PAID) {
			$notes[] = s("Règlement non payé");
		}

		return ($notes === []) ? NULL : implode(' · ', $notes);

	}

	/** Au téléphone, la date passe sous le tiers, d'une cellule du tableau à une autre, ce que le CSS ne sait pas faire. */
	private function getReconciliateRow(string $input, string $link, ?string $counterparty, ?string $date, ?float $amount, ?string $note = NULL, float $gap = 0.0): string {

		$noteHtml = ($note === NULL) ? '' : '<div class="util-annotation">'.$note.'</div>';

		$h = '<tr>';

			$h .= '<td class="td-min-content">'.$input.'</td>';
			$h .= '<td class="td-min-content">'.$link.'</td>';

			if($counterparty === NULL) {
				$h .= '<td>'.$date.$noteHtml.'</td>';
			} else {
				$h .= '<td>'.$counterparty.'<div class="util-annotation hide-md-up">'.$date.'</div>'.$noteHtml.'</td>';
				$h .= '<td class="hide-sm-down">'.$date.'</td>';
			}

			$h .= '<td class="text-end">';
				$h .= \util\TextUi::money($amount);
				if($gap !== 0.0) {
					$h .= '<div class="util-annotation">'.s("écart de {value}", \util\TextUi::money(abs($gap))).'</div>';
				}
			$h .= '</td>';

		$h .= '</tr>';

		return $h;

	}

	/**
	 * Un versement se rapproche du crédit bancaire correspondant, et non d'un document de vente.
	 * Les mouvements de tous les comptes bancaires sont proposés : Stripe ne permet pas d'identifier
	 * de façon fiable le compte destinataire, c'est donc à l'utilisateur de désigner le bon.
	 *
	 * Sous les mouvements proposés, la saisie manuelle inscrit le versement au cahier quand aucun ne lui
	 * correspond, arrivé sur un compte que la banque ne suit pas : sans elle, le solde du cahier s'écarterait
	 * durablement de celui du compte. Un mouvement que la banque a déjà traité se dit avant elle, qui le compterait
	 * une seconde fois.
	 */
	public function reconciliateCashflow(Transaction $eTransaction, \Collection $cCashflow, \Collection $cCashflowTaken, ?string $origin = NULL): \Panel {

		$cCashflowElsewhere = $cCashflowTaken->find(fn($eCashflow) => $eCashflow['taken']['gesture'] !== TransactionLib::TAKEN_TRANSFER);

		$h = '';

		if($cCashflow->notEmpty()) {

			$title = $eTransaction->isPaidByAccount() ? s("Rattacher l'opération bancaire") : TodoUi::getGroupLabel(TodoLib::GROUP_ATTACH);

			$form = new \util\FormUi();

			$h .= $form->openAjax(\structure\StructureUi::urlConnected('/cash/transaction:doReconciliateCashflow'));

				$h .= $form->hidden('id', $eTransaction['id']);

				if($origin !== NULL) {
					$h .= $form->hidden('origin', $origin);
				}

				$h .= $this->getReconciliateCashflowTable($form, $cCashflow);

				$h .= '<div class="flex-buttons mt-2">';
					$h .= $form->submit(s("Rattacher"), ['class' => 'btn btn-wrap btn-primary', 'data-waiter' => s("Rapprochement en cours...")]);
					$h .= self::getCreateCash($eTransaction, 'btn-outline-primary');
				$h .= '</div>';

			$h .= $form->close();

			if($cCashflowElsewhere->notEmpty()) {
				$h .= '<h3 class="mt-2">'.TodoUi::getGroupLabel(TodoLib::GROUP_TAKEN).'</h3>';
				$h .= $this->getCashflowsTaken($eTransaction, $cCashflowElsewhere, $origin);
			}

		} else if($cCashflowElsewhere->notEmpty()) {

			$title = TodoUi::getGroupLabel(TodoLib::GROUP_TAKEN);

			$h .= $this->getCashflowsTaken($eTransaction, $cCashflowElsewhere, $origin, withCreate: TRUE);

		} else if($cCashflowTaken->notEmpty()) {

			$title = TodoUi::getGroupLabel(TodoLib::GROUP_ENTER);

			$h .= self::getCashflowsTransfer($eTransaction, $cCashflowTaken);
			$h .= '<div class="flex-buttons mt-2">'.self::getCreateCash($eTransaction, 'btn-primary').'</div>';

		} else {

			if($eTransaction->isPayoutRecent()) {

				if($eTransaction->isPaidByAccount()) {
					$title = s("Remboursement en attente");
					$text = s("Si une seule opération de ce montant est débitée en banque, elle sera rattachée automatiquement à ce remboursement. Si elle est débitée sur un compte bancaire qui n'est pas suivi sur Ouvretaferme, saisissez le remboursement dans le cahier.");
				} else {
					$title = s("Versement en attente");
					$text = s("Si un seul virement de ce montant arrive en banque, il sera rattaché automatiquement à ce versement. S'il est arrivé sur un compte bancaire qui n'est pas suivi sur Ouvretaferme, saisissez le versement dans le cahier.");
				}

			} else {

				$values = [
					'amount' => \util\TextUi::money($eTransaction['amount']),
					'date' => \util\DateUi::numeric($eTransaction->getPayoutBankFrom()),
				];

				if($eTransaction->isPaidByAccount()) {
					$title = TodoUi::getGroupLabel(TodoLib::GROUP_ENTER);
					$text = s("Aucune opération bancaire de {amount} depuis le {date}. Si ce remboursement a été débité sur un compte bancaire qui n'est pas suivi sur Ouvretaferme, saisissez-le dans le cahier.", $values);
				} else {
					$title = TodoUi::getGroupLabel(TodoLib::GROUP_ATTACH);
					$text = s("Aucune opération bancaire de {amount} depuis le {date}. Si ce versement est arrivé sur un compte bancaire qui n'est pas suivi sur Ouvretaferme, saisissez-le dans le cahier.", $values);
				}

			}

			$h .= '<p>'.$text.'</p>';
			$h .= '<div class="flex-buttons mt-2">'.self::getCreateCash($eTransaction, 'btn-outline-primary').'</div>';

		}

		return new \Panel(
			id: 'panel-transaction-reconciliate-cashflow',
			title: $title,
			subTitle: self::getReconciliateSubTitle($eTransaction),
			width: \Panel::RECORD,
			body: $h,
		);

	}

	/**
	 * Les virements du même montant que la banque a déjà traités (`TransactionLib::getCashflowsTaken()`) : où chacun est
	 * enregistré, et le geste qui l'en libère. La saisie manuelle, qui compterait le même argent deux fois s'il s'agissait
	 * de l'un d'eux, dit ce qu'elle suppose.
	 */
	private function getCashflowsTaken(Transaction $eTransaction, \Collection $cCashflow, ?string $origin, bool $withCreate = FALSE): string {

		$isAlone = ($cCashflow->count() === 1);

		$h = '';

		foreach($cCashflow as $eCashflow) {

			$h .= self::getTakenTable($eCashflow);
			$h .= '<p class="mt-1">'.self::getTakenText($eTransaction, $eCashflow).' '.s("Si vous le saisissez aussi dans le cahier, il sera compté deux fois.").'</p>';

			$h .= '<div class="flex-buttons mt-2'.($isAlone ? '' : ' mb-2').'">';
				$h .= self::getTakenRelease($eTransaction, $eCashflow, $origin);
				$h .= '<a href="'.\bank\CashflowUi::url($eCashflow).'" class="btn btn-wrap '.(in_array($eCashflow['taken']['gesture'], [TransactionLib::TAKEN_ALLOCATION_RECONCILIATION, TransactionLib::TAKEN_RECONCILIATIONS], TRUE) ? 'btn-primary' : 'btn-outline-primary').'">'.s("Voir l'opération bancaire").'</a>';
				if($withCreate and $isAlone) {
					$h .= self::getCreateCash($eTransaction, 'btn-outline-primary', s("Ce n'est pas ce virement"));
				}
			$h .= '</div>';

		}

		if($withCreate and $isAlone === FALSE) {
			$h .= '<div class="flex-buttons mt-2">'.self::getCreateCash($eTransaction, 'btn-outline-primary', s("Ce n'est aucun de ces virements")).'</div>';
		}

		return $h;

	}

	/** Les virements dont l'argent attend aux virements internes : la saisie du versement les y solde, elle ne les compte pas deux fois. */
	public static function getCashflowsTransfer(Transaction $eTransaction, \Collection $cCashflow): string {

		if($cCashflow->empty()) {
			return '';
		}

		$count = $cCashflow->count();

		$h = '<p class="mb-2">';

			foreach($cCashflow as $eCashflow) {

				$h .= s("Un virement de {amount} est enregistré le {date} au compte {account}.", [
					'amount' => \util\TextUi::money(abs($eCashflow['amount'])),
					'date' => \util\DateUi::numeric($eCashflow['date']),
					'account' => self::getTakenAccountName($eCashflow['taken']['cOperationAccount']->first()),
				]).' ';

			}

			$h .= p("Si c'est {operation}, saisissez-le à ce compte. Sinon, saisissez-le à celui de votre banque.", "Si l'un d'eux est {operation}, saisissez-le au compte de ce virement. Sinon, saisissez-le à celui de votre banque.", $count, ['operation' => self::getPayoutText($eTransaction)]);

		$h .= '</p>';

		return $h;

	}

	private static function getTakenTable(\bank\Cashflow $eCashflow): string {

		$date = \util\DateUi::numeric($eCashflow['date']);

		if(self::isTakenByReconciliation($eCashflow)) {
			$label = s("Rapproché de");
			$place = ($eCashflow['taken']['reconciliations'] > 1) ? s("{value} documents", $eCashflow['taken']['reconciliations']) : self::getReconciliationLink($eCashflow['taken']['eReconciliation']);
		} else if($eCashflow['taken']['isAccounted'] and $eCashflow['taken']['isCashReceipts'] === FALSE and count($eCashflow['taken']['accountLabels']) === 1) {
			$label = s("Compte");
			$place = self::getTakenAccountName($eCashflow['taken']['cOperationAccount']->first());
		} else {
			$label = s("Enregistré dans");
			$place = self::getTakenAccount($eCashflow);
		}

		$h = '<table class="tr-even">';
			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Opération bancaire").'</th>';
					$h .= '<th class="hide-sm-down">'.s("Date").'</th>';
					$h .= '<th>'.$label.'</th>';
					$h .= '<th class="text-end">'.s("Montant").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';
			$h .= '<tbody>';
				$h .= '<tr>';
					// Au téléphone, la date passe sous le libellé, d'une cellule du tableau à une autre, ce que le CSS ne sait pas faire
					$h .= '<td><span class="text-break">'.encode($eCashflow->getMemo()).'</span><div class="util-annotation hide-md-up">'.$date.'</div></td>';
					$h .= '<td class="hide-sm-down">'.$date.'</td>';
					$h .= '<td>'.$place.'</td>';
					$h .= '<td class="text-end">'.\util\TextUi::money($eCashflow['amount']).'</td>';
				$h .= '</tr>';
			$h .= '</tbody>';
		$h .= '</table>';

		return $h;

	}

	/** Un virement rapproché que la comptabilité ne porte pas encore : c'est le rapprochement qui le prend, pas un compte. */
	private static function isTakenByReconciliation(\bank\Cashflow $eCashflow): bool {

		['isAccounted' => $isAccounted, 'eRegister' => $eRegister, 'reconciliations' => $reconciliations] = $eCashflow['taken'];

		return ($isAccounted === FALSE and ($eRegister->empty() or $reconciliations > 1));

	}

	private static function getReconciliationLink(\bank\Reconciliation $eReconciliation): string {

		return match($eReconciliation['source']) {
			\bank\Reconciliation::SALE => \selling\SaleUi::link($eReconciliation['sale'], newTab: TRUE, content: 'name', size: 'btn-xs'),
			\bank\Reconciliation::INVOICE, \bank\Reconciliation::INVOICING, \bank\Reconciliation::WALLET => '<a href="'.\bank\ReconciliationUi::url($eReconciliation).'" target="_blank">'.\bank\ReconciliationUi::getName($eReconciliation).'</a>',
		};

	}

	/** Le document d'un rapprochement dans une phrase, son article compris. */
	private static function getReconciliationText(\bank\Reconciliation $eReconciliation): string {

		return match($eReconciliation['source']) {
			\bank\Reconciliation::SALE => self::getSaleText($eReconciliation['sale']),
			\bank\Reconciliation::INVOICE => s("la facture {value}", \selling\InvoiceUi::getNumber($eReconciliation['invoice'])),
			\bank\Reconciliation::INVOICING => s("la facture électronique {value}", \invoicing\InvoicingUi::getNumber($eReconciliation['invoicing'])),
			\bank\Reconciliation::WALLET => s("la cagnotte d'un client"),
		};

	}

	/** Où la banque a enregistré un virement déjà traité (`taken`, `TransactionLib::fillTaken()`), et ce qui l'y fige. */
	public static function getTakenPlace(\bank\Cashflow $eCashflow): string {

		$h = self::isTakenByReconciliation($eCashflow) ?
			s("Virement rapproché de {document}", ['document' => ($eCashflow['taken']['reconciliations'] > 1) ? s("{value} documents", $eCashflow['taken']['reconciliations']) : self::getReconciliationText($eCashflow['taken']['eReconciliation'])]) :
			self::getTakenAccount($eCashflow);

		if($eCashflow['taken']['gesture'] === TransactionLib::TAKEN_LOCKED) {
			$h .= '<div class="util-annotation">'.self::getLockedLabel($eCashflow).'</div>';
		}

		return $h;

	}

	/** Le cahier, le livre des recettes ou les comptes qui portent un virement. */
	private static function getTakenAccount(\bank\Cashflow $eCashflow): string {

		['isAccounted' => $isAccounted, 'isCashReceipts' => $isCashReceipts, 'eRegister' => $eRegister, 'cOperationAccount' => $cOperationAccount, 'accountLabels' => $accountLabels] = $eCashflow['taken'];

		if($isAccounted === FALSE) {
			return s("Cahier de caisse n°{value}", $eRegister['id']);
		} else if($isCashReceipts) {
			return s("Livre des recettes");
		} else if($accountLabels === []) {
			return s("Comptabilité");
		} else if(count($accountLabels) > 1) {
			return s("Comptes {value}", encode(implode(', ', $accountLabels)));
		} else {
			return s("Compte {value}", self::getTakenAccountName($cOperationAccount->first()));
		}

	}

	/** Le compte d'une écriture par sa classe et son nom, son numéro seul quand le plan de comptes de l'exercice ne l'a pas. */
	private static function getTakenAccountName(\journal\Operation $eOperation): string {

		$eAccount = $eOperation['account?']()->fetch(\structure\Structure::getConnected(), $eOperation['financialYear']);

		return $eAccount->empty() ? encode($eOperation['accountLabel']) : encode($eAccount['class'].' '.$eAccount['description']);

	}

	/** Ce qui fige un virement déjà traité, en quelques mots sous l'endroit où il est enregistré. */
	private static function getLockedLabel(\bank\Cashflow $eCashflow): string {

		if($eCashflow['taken']['cOperation']->empty()) {
			return s("Rapprochement qui ne peut plus être annulé");
		}

		return match($eCashflow['taken']['refusal']) {
			'validated' => s("Écritures validées, qui ne peuvent plus être supprimées"),
			'vatDeclaration' => s("Écritures d'une déclaration de TVA, qui ne peuvent plus être supprimées"),
			'closing', 'retained', 'fecImport', 'financialYear' => s("Écritures d'un exercice clos, qui ne peuvent plus être supprimées"),
			NULL => s("Écritures qui ne peuvent plus être supprimées"),
		};

	}

	/** Le versement d'un cahier relié, ou le remboursement que son compte a payé, dans une phrase. */
	private static function getPayoutText(Transaction $eTransaction): string {
		return $eTransaction->isPaidByAccount() ? s("ce remboursement") : s("ce versement");
	}

	private static function getTakenText(Transaction $eTransaction, \bank\Cashflow $eCashflow): string {

		['gesture' => $gesture, 'eRegister' => $eRegister, 'cOperation' => $cOperation, 'refusal' => $refusal, 'reconciliations' => $reconciliations] = $eCashflow['taken'];

		$values = ['operation' => self::getPayoutText($eTransaction)];

		switch($gesture) {

			case TransactionLib::TAKEN_ALLOCATION :
				return s("S'il s'agit bien de {operation}, supprimez les écritures de ce virement, puis rattachez-le au cahier.", $values);

			case TransactionLib::TAKEN_ALLOCATION_RECONCILIATION :
				return p("S'il s'agit bien de {operation}, supprimez les écritures de ce virement et annulez son rapprochement depuis l'opération bancaire, puis rattachez-le au cahier.", "S'il s'agit bien de {operation}, supprimez les écritures de ce virement et annulez ses rapprochements depuis l'opération bancaire, puis rattachez-le au cahier.", $reconciliations, $values);

			case TransactionLib::TAKEN_RECONCILIATION :
				return s("S'il s'agit bien de {operation}, annulez ce rapprochement, puis rattachez le virement au cahier.", $values);

			case TransactionLib::TAKEN_RECONCILIATIONS :
				return s("S'il s'agit bien de {operation}, annulez les rapprochements de ce virement depuis l'opération bancaire, puis rattachez-le au cahier.", $values);

			case TransactionLib::TAKEN_REGISTER :
				return s("S'il s'agit bien de {operation}, supprimez cette opération du cahier n°{other}, puis rattachez le virement au cahier n°{register}.", $values + ['other' => $eRegister['id'], 'register' => $eTransaction['register']['id']]);

			case TransactionLib::TAKEN_LOCKED :

				if($cOperation->empty()) {
					$locked = s("Le rapprochement de ce virement ne peut plus être annulé.");
				} else {
					$locked = match($refusal) {
						'validated' => s("Les écritures de ce virement sont validées et ne peuvent plus être supprimées."),
						'vatDeclaration' => s("Les écritures de ce virement sont dans une déclaration de TVA et ne peuvent plus être supprimées."),
						'closing', 'retained', 'fecImport', 'financialYear' => s("Les écritures de ce virement sont dans un exercice clos et ne peuvent plus être supprimées."),
						NULL => s("Les écritures de ce virement ne peuvent plus être supprimées."),
					};
				}

				return $locked.' '.s("S'il s'agit bien de {operation}, contactez l'équipe de Ouvretaferme.", $values);

		}

	}

	/** Le geste qui libère un virement déjà traité, par la route de l'écran qui l'a enregistré. `origin` ramène à la file. */
	private static function getTakenRelease(Transaction $eTransaction, \bank\Cashflow $eCashflow, ?string $origin): string {

		['gesture' => $gesture, 'eReconciliation' => $eReconciliation, 'eRegister' => $eRegister, 'eCash' => $eCash] = $eCashflow['taken'];

		$back = ($origin === 'panel') ? ' post-origin="panel" post-register="'.$eTransaction['register']['id'].'"' : '';
		$after = s("Le virement sera de nouveau à traiter en banque et {operation} passera dans « Rattacher le virement ».", ['operation' => self::getPayoutText($eTransaction)]);

		switch($gesture) {

			case TransactionLib::TAKEN_ALLOCATION :
				return '<a data-ajax="'.\structure\StructureUi::urlConnected('/bank/cashflow:doDeallocate').'" post-id="'.$eCashflow['id'].'" post-action="delete"'.$back.' class="btn btn-wrap btn-outline-danger" data-confirm="'.self::getDeallocateConfirm($eCashflow).' '.$after.' '.s("Supprimer les écritures ?").'">'.s("Supprimer les écritures").'</a>';

			case TransactionLib::TAKEN_RECONCILIATION :
				return '<a data-ajax="'.\structure\StructureUi::urlConnected('/bank/reconciliation:doDelete').'" post-id="'.$eReconciliation['id'].'"'.$back.' class="btn btn-wrap btn-outline-primary" data-confirm="'.self::getReconciliationConfirm($eReconciliation).' '.$after.' '.s("Annuler le rapprochement ?").'">'.s("Annuler le rapprochement").'</a>';

			case TransactionLib::TAKEN_REGISTER :
				return '<a data-ajax="'.\structure\StructureUi::urlConnected('/cash/cash:doDelete').'" post-id="'.$eCash['id'].'"'.$back.' class="btn btn-wrap btn-outline-danger" data-confirm="'.s("L'opération de {amount} sera supprimée du cahier de caisse n°{register}.", ['amount' => \util\TextUi::money($eCash['amountIncludingVat']), 'register' => $eRegister['id']]).' '.$after.' '.s("Supprimer cette opération ?").'">'.s("Supprimer du cahier n°{value}", $eRegister['id']).'</a>';

			case TransactionLib::TAKEN_LOCKED :
				return '<a href="'.\main\MainSetting::URL_ASSOCIATION.'/nous-contacter" target="_blank" class="btn btn-wrap btn-outline-primary">'.s("Contacter l'équipe de Ouvretaferme").'</a>';

			// Plusieurs gestes à la suite, que la page de l'opération bancaire porte tous
			case TransactionLib::TAKEN_ALLOCATION_RECONCILIATION :
			case TransactionLib::TAKEN_RECONCILIATIONS :
				return '';

		}

	}

	private static function getDeallocateConfirm(\bank\Cashflow $eCashflow): string {

		$values = ['amount' => \util\TextUi::money(abs($eCashflow['amount']))];
		$number = $eCashflow['taken']['cOperation']->count();

		$h = $eCashflow['taken']['isCashReceipts'] ?
			p("L'écriture du virement de {amount} sera supprimée de votre livre des recettes.", "Les {value} écritures du virement de {amount} seront supprimées de votre livre des recettes.", $number, $values) :
			p("L'écriture du virement de {amount} sera supprimée de votre comptabilité.", "Les {value} écritures du virement de {amount} seront supprimées de votre comptabilité.", $number, $values);

		// Un groupe réglé en plusieurs fois disparaît en entier (`OperationLib::getCashflowsForUnlink()`)
		if($eCashflow['cCashflowUnlinked']->notEmpty()) {
			$h .= ' '.p("{value} autre opération bancaire enregistrée avec ces écritures sera aussi de nouveau à traiter.", "{value} autres opérations bancaires enregistrées avec ces écritures seront aussi de nouveau à traiter.", $eCashflow['cCashflowUnlinked']->count());
		}

		return $h;

	}

	/** Ce que l'annulation défait (`ReconciliationLib::releasePayment()`) : le lien, et le règlement quand il ne tenait qu'au rapprochement. */
	private static function getReconciliationConfirm(\bank\Reconciliation $eReconciliation): string {

		$values = [
			'document' => self::getReconciliationText($eReconciliation),
			'amount' => \util\TextUi::money($eReconciliation['payment']['amountIncludingVat']),
		];

		$h = $eReconciliation->acceptDeletePayment() ?
			s("Le lien entre {document} et l'opération bancaire sera supprimé, ainsi que son règlement de {amount}.", $values) :
			s("Le lien entre {document} et l'opération bancaire sera supprimé.", $values);

		if(
			$eReconciliation['source'] === \bank\Reconciliation::INVOICE and
			$eReconciliation['invoice']['invoicing']->notEmpty() and
			$eReconciliation['invoice']['invoicing']->isDead() === FALSE
		) {
			$h .= ' '.s("L'information de décaissement du montant sera envoyée sur la plateforme agréée.");
		}

		return $h;

	}

	private function getReconciliateCashflowTable(\util\FormUi $form, \Collection $cCashflow): string {

		$h = '<table class="tr-even">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th></th>';
					$h .= '<th>'.s("Compte bancaire").'</th>';
					$h .= '<th>'.s("Libellé").'</th>';
					$h .= '<th class="hide-sm-down">'.s("Date").'</th>';
					$h .= '<th class="text-end">'.s("Montant").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				foreach($cCashflow as $eCashflow) {

					$h .= $this->getReconciliateRow(
						$form->inputRadio('cashflow', $eCashflow['id']),
						encode($eCashflow['account']['description']),
						encode($eCashflow['memo'] ?? $eCashflow['name'] ?? ''),
						\util\DateUi::numeric($eCashflow['date']),
						$eCashflow['amount']
					);

				}

			$h .= '</tbody>';

		$h .= '</table>';

		return $h;

	}

	private static function getReconciliateSubTitle(Transaction $eTransaction): string {

		$values = [
			'icon' => self::getPartnerIcon($eTransaction['partner']),
			'partner' => self::getPartnerName($eTransaction['partner']),
			'amount' => \util\TextUi::money($eTransaction['amount']),
			'date' => \util\DateUi::numeric($eTransaction['date'], \util\DateUi::DATE),
			'time' => \util\DateUi::numeric($eTransaction['date'], \util\DateUi::TIME_HOUR_MINUTE),
		];

		if($eTransaction->isPaidByAccount()) {
			return s("Remboursement {icon} {partner} de {amount} payé par le Compte pro le {date}", $values);
		} else if($eTransaction->isPayout()) {
			return s("Versement {icon} {partner} de {amount} le {date}", $values);
		} else if($eTransaction->isRefund()) {
			return s("Remboursement {icon} {partner} de {amount} le {date} à {time}", $values);
		} else {
			return s("Paiement {icon} {partner} de {amount} le {date} à {time}", $values);
		}

	}

	private static function getDate(Transaction $eTransaction): string {

		return \util\DateUi::numeric($eTransaction['date'], $eTransaction->isPayout() ? \util\DateUi::DATE : \util\DateUi::DATE_HOUR_MINUTE);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Transaction::model()->describer($property);

		switch($property) {

			case 'disputeStatus' :
				$d->values = [
					Transaction::OPEN => s("Litige en cours"),
					Transaction::WON => s("Litige gagné"),
					Transaction::LOST => s("Litige perdu"),
				];
				break;

		}

		return $d;

	}

}
?>
