<?php
namespace preaccounting;

/**
 * Les fenêtres qu'ouvre la grille de l'import, une par ligne « à débloquer » : ce qui empêche d'importer une source ce
 * mois-ci, avec le geste qui le règle. Fermée, la fenêtre fait relire la grille.
 */
class ImportTaskUi {

	public function __construct() {
		\Asset::css('preaccounting', 'preaccounting.css');
		\Asset::js('preaccounting', 'preaccounting.js');
	}

	/** L'exercice affiché, comme ImportUi::url() */
	private static function url(\structure\Structure $eStructure, string $task, string $month, string $arguments = ''): string {

		return \structure\StructureUi::urlConnected('/preaccounting/task:'.$task, $eStructure).'&financialYear='.$eStructure['eFinancialYear']['id'].'&from='.$month.'-01'.$arguments;

	}

	public static function urlAccounts(\structure\Structure $eStructure, string $month, array $source): string {

		return self::url($eStructure, 'accounts', $month, '&type='.$source['type'].($source['eRegister']->notEmpty() ? '&register='.$source['eRegister']['id'] : ''));

	}

	public static function urlWalletAccounts(\structure\Structure $eStructure, string $month): string {
		return self::url($eStructure, 'walletAccounts', $month);
	}

	public static function urlPurchases(\structure\Structure $eStructure, string $month): string {
		return self::url($eStructure, 'purchases', $month);
	}

	public static function urlPayments(\structure\Structure $eStructure, string $month, string $type): string {
		return self::url($eStructure, 'payments', $month, '&type='.$type);
	}

	public static function urlSales(\structure\Structure $eStructure, string $month): string {
		return self::url($eStructure, 'sales', $month);
	}

	public static function urlBlocked(\structure\Structure $eStructure, string $month): string {
		return self::url($eStructure, 'blocked', $month);
	}

	public static function urlBank(\structure\Structure $eStructure, string $month): string {
		return self::url($eStructure, 'bank', $month);
	}

	private function getPanel(string $title, ?string $source, string $from, string $body): \Panel {

		$month = new PreaccountingUi()->getMonthName($from);

		return new \Panel(
			id: 'panel-import-task',
			title: $title,
			subTitle: ($source === NULL) ? $month : $source.' · '.$month,
			body: $body,
			close: 'reload',
		);

	}

	public function getAccounts(\structure\Structure $eStructure, string $from, string $type, \cash\Register $eRegister, \Collection $cItem, \Collection $cCash, int $count, bool $hasProducts): \Panel {

		$h = '';

		if($hasProducts) {
			$h .= '<div class="util-block-info">';
				$h .= '<div class="util-block-info-text">';
					$h .= '<div class="util-block-info-title">'.s("Le saviez-vous ?").'</div>';
					$h .= s("Quand vous choisissez un compte pour une catégorie de produits, il vaut pour tous les produits de cette catégorie qui n'ont pas leur propre compte.");
				$h .= '</div>';
				$h .= '<div class="util-block-info-actions">';
					$h .= '<a href="/company/configuration:updatePreaccounting?id='.$eStructure['id'].PreaccountingUi::getOriginArguments(NULL, $from).'" class="btn btn-outline-primary">'.s("Configurer les catégories").'</a>';
				$h .= '</div>';
			$h .= '</div>';
		}

		$h .= $this->getAccountsForm($eStructure, $from, $type, $eRegister, $cItem, $cCash, $hasProducts);

		$source = new PreaccountingUi()->getSourceName(['type' => $type, 'eRegister' => $eRegister]);

		if($type === 'cash') {
			$source = '<a href="'.\structure\StructureUi::urlCash($eRegister).'&month='.mb_substr($from, 0, 7).'">'.$source.'</a>';
		}

		return $this->getPanel(
			ImportGridUi::getAccountsGesture($type, $count),
			$source,
			$from,
			$h
		);

	}

	/** Un compte par article vendu, puis par opération de caisse sans article, tous enregistrés par le même bouton. */
	private function getAccountsForm(\structure\Structure $eStructure, string $from, string $type, \cash\Register $eRegister, \Collection $cItem, \Collection $cCash, bool $hasProducts): string {

		$form = new \util\FormUi();

		$h = $form->openAjax(\structure\StructureUi::urlConnected('/preaccounting/sale:doChooseAccounts', $eStructure), ['class' => 'import-task-accounts']);

			$h .= $form->hidden('from', $from);
			$h .= $form->hidden('type', $type);

			if($eRegister->notEmpty()) {
				$h .= $form->hidden('register', $eRegister);
			}

			$hasBoth = ($cItem->notEmpty() and $cCash->notEmpty());

			if($cItem->notEmpty()) {

				if($hasBoth) {
					$h .= '<h4>'.s("Articles vendus").'</h4>';
				}

				$h .= $this->getItems($form, $eStructure, $cItem, $hasProducts);

			}

			if($cCash->notEmpty()) {

				if($hasBoth) {
					$h .= '<h4 class="mt-2">'.s("Autres opérations").'</h4>';
				}

				$h .= $this->getCash($form, $eStructure, $cCash);
			}

			// Des opérations qui se complètent toutes sur leur fiche ne laissent rien à enregistrer ici
			if($cItem->notEmpty() or $cCash->contains(fn($eCash) => $eCash['isAccountChoosable'])) {

				$h .= '<div class="import-task-same" hidden>';
					$h .= '<a onclick="Preaccounting.copyTaskAccount(this)">'.s("Choisir aussi {account} pour {value} autres lignes", ['account' => '<span class="import-task-same-account"></span>', 'value' => '<span class="import-task-same-count"></span>']).'</a>';
				$h .= '</div>';

				$h .= '<div class="mt-2">'.$form->submit(s("Enregistrer")).'</div>';

			}

		$h .= $form->close();

		return $h;

	}

	private function getCash(\util\FormUi $form, \structure\Structure $eStructure, \Collection $cCash): string {

		$uiSale = new SaleUi();

		$h = '<table class="util-table-stack util-list-cards">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Date").'</th>';
					$h .= '<th>'.s("Opération").'</th>';
					$h .= '<th class="text-end">'.s("Montant").'</th>';
					$h .= '<th class="import-task-accounts-number">'.s("Numéro de compte").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				foreach($cCash as $eCash) {

					$description = ($eCash['description'] !== NULL) ? encode($eCash['description']) : \cash\CashUi::p('source')->values[$eCash['source']];

					$h .= '<tr>';
						$h .= '<td class="util-table-stack-muted">'.\util\DateUi::numeric($eCash['date']).'</td>';
						$h .= '<td class="util-list-subject"><a href="'.\cash\CashUi::getUrl($eCash).'" target="_blank">'.$description.'</a></td>';
						$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">'.\util\TextUi::money($eCash->getSignedAmountIncludingVat()).'</td>';

						if($eCash['isAccountChoosable']) {

							$property = 'accountNumber['.$eCash['id'].']';

							$field = $form->dynamicField($eCash, $property, function($d) use($eCash) {
								$d->attributes['name'] = 'accountQuery['.$eCash['id'].']';
								$d->placeholder = s("Numéro ou nom du compte…");
								// Une opération laissée sans compte reste à traiter et ne retient pas les autres
								$d->required = FALSE;
							});

							$h .= '<td class="util-table-stack-block" data-source="'.$eCash['source'].'">';
								$h .= '<label for="'.$form->getLastFieldId().'" class="form-control-label util-table-stack-card-only">'.s("Numéro de compte").'</label>';
								$h .= '<div class="sale-accounts-field" data-wrapper="'.$property.'">'.$field.'</div>';
							$h .= '</td>';

						} else {
							$h .= '<td class="util-table-stack-block">'.$uiSale->getIgnoredReasonText($eCash['ignoredReason'], $eCash, $eStructure, forImport: TRUE).'</td>';
						}

					$h .= '</tr>';

				}

			$h .= '</tbody>';

		$h .= '</table>';

		return $h;

	}

	private function getItems(\util\FormUi $form, \structure\Structure $eStructure, \Collection $cItem, bool $hasProducts): string {

		$uiPreaccounting = new PreaccountingUi();
		$uiSaleAccount = new SaleAccountUi();

		// Hors des factures électroniques, un rang réunit les articles de même libellé de tous les clients
		$hasThirdParty = $cItem->find(fn($eItem) => $eItem['eThirdParty']->notEmpty())->notEmpty();

		$h = '<table class="util-table-stack util-list-cards">';

			$h .= '<thead>';
				$h .= '<tr>';
					if($hasThirdParty) {
						$h .= '<th>'.s("Client").'</th>';
					}
					$h .= '<th>'.s("Article vendu").'</th>';
					if($hasProducts) {
						$h .= '<th>'.s("Catégorie").'</th>';
					}
					$h .= '<th>'.s("Vu dans").'</th>';
					$h .= '<th class="text-end">'.s("Montant HT").'</th>';
					$h .= '<th class="import-task-accounts-number">'.s("Numéro de compte").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				foreach($cItem as $eItem) {

					// La clé d'un de ses couples suffit au serveur pour retrouver le rang (`SaleAccountLib::getRows()`)
					$coupleKey = array_key_first($eItem['cLineCouple']->getArrayCopy());
					$property = 'privateAccountNumber['.$coupleKey.']';
					$field = $uiSaleAccount->getAccountAutocomplete($form, $eStructure, property: $property, queryName: 'privateAccountQuery['.$coupleKey.']');

					$h .= '<tr>';
						if($hasThirdParty) {
							$h .= '<td>'.($eItem['eThirdParty']->notEmpty() ? encode($eItem['eThirdParty']->getInvoiceName()) : '<span class="color-muted">'.s("Tous les clients").'</span>').'</td>';
						}
						$h .= '<td class="util-list-subject">'.($eItem instanceof \invoicing\Line ? \invoicing\LineUi::getName($eItem['invoicing'], $eItem) : encode($eItem['name'])).'</td>';
						if($hasProducts) {
							$h .= '<td class="util-table-stack-muted">'.join('<br/>', array_map(\account\ConfigurationUi::getProfileName(...), $eItem['profiles'])).'</td>';
						}
						$h .= '<td>'.$uiPreaccounting->getReferents($eItem['cReferent']).'</td>';
						$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">'.\util\TextUi::money(array_sum($eItem['cLineCouple']->getColumn('netPriceExcludingVat'))).'</td>';
						$h .= '<td class="util-table-stack-block">';
							$h .= '<label for="'.$form->getLastFieldId().'" class="form-control-label util-table-stack-card-only">'.s("Numéro de compte").'</label>';
							$h .= '<div class="sale-accounts-field" data-wrapper="'.$property.'">'.$field.'</div>';
						$h .= '</td>';
					$h .= '</tr>';

				}

			$h .= '</tbody>';

		$h .= '</table>';

		return $h;

	}

	public function getWalletAccounts(\structure\Structure $eStructure, string $from, \selling\Configuration $eConfiguration, bool $hasMissingConfiguration, array $propertiesProposed, \Collection $cWallet): \Panel {

		$h = '';

		if($hasMissingConfiguration) {
			$h .= new PreaccountingUi()->getWalletAccountsForm($eConfiguration, TRUE, $propertiesProposed);
		}

		if($cWallet->notEmpty()) {

			if($hasMissingConfiguration) {
				$h .= '<h4 class="mt-2">'.s("Autres opérations").'</h4>';
			}

			$h .= $this->getBlocked($eStructure, $cWallet);

		}

		return $this->getPanel(ImportGridUi::getWalletAccountsGesture(), NULL, $from, $h);

	}

	/**
	 * Des opérations qu'aucun article n'explique, chacune avec sa raison, qui porte le lien où elle se règle.
	 */
	private function getBlocked(\structure\Structure $eStructure, \Collection $cElement): string {

		$gapMax = (float)$eStructure->conf(\account\Configuration::class)['reconciliationDifferenceAmountMax'];
		$isCashReceipts = $eStructure['eFinancialYear']->isCashReceipts();
		$withCashflow = ($eStructure['eFinancialYear']->isAccrualEnabled() === FALSE);

		$uiSale = new SaleUi();

		$h = '<table class="util-table-stack util-list-cards">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Date").'</th>';
					$h .= '<th>'.s("Opération").'</th>';
					$h .= '<th class="text-end">'.s("Montant").'</th>';
					$h .= '<th></th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				foreach($cElement as $eElement) {

					[$reference, $amount, $date, $customer] = $uiSale->computeReferenceAmountDateCustomer($eElement, $gapMax, $isCashReceipts, $withCashflow);

					$h .= '<tr>';
						$h .= '<td class="util-table-stack-muted">'.\util\DateUi::numeric($date).'</td>';
						$h .= '<td class="util-list-subject">'.$customer.'<div>'.$reference.'</div></td>';
						$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">'.$amount.'</td>';
						$h .= '<td class="util-table-stack-block">'.$uiSale->getIgnoredReasonText($eElement['ignoredReason'], $eElement, $eStructure, forImport: TRUE).'</td>';
					$h .= '</tr>';

				}

			$h .= '</tbody>';

		$h .= '</table>';

		return $h;

	}

	public function getOperationsBlocked(\structure\Structure $eStructure, string $from, \Collection $cElement): \Panel {
		return $this->getPanel(ImportGridUi::getBlockedGesture($cElement->count()), NULL, $from, $this->getBlocked($eStructure, $cElement));
	}

	/** Un compte par article acheté, celui que l'article propose déjà rempli, tous enregistrés par le même bouton. */
	public function getPurchaseItems(\structure\Structure $eStructure, string $from, \Collection $cLine, array $accountLabels): string {

		$uiPreaccounting = new PreaccountingUi();
		$uiPurchase = new PurchaseUi();

		$form = new \util\FormUi();

		$h = $form->openAjax(\structure\StructureUi::urlConnected('/preaccounting/purchase:doChooseAccounts', $eStructure), ['class' => 'import-task-accounts']);

			$h .= $form->hidden('from', $from);

			$h .= '<table class="util-table-stack util-list-cards">';

				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th>'.s("Fournisseur").'</th>';
						$h .= '<th>'.s("Vu dans").'</th>';
						$h .= '<th>'.s("Article acheté").'</th>';
						$h .= '<th class="text-end">'.s("Montant HT").'</th>';
						$h .= '<th>'.s("Numéro de compte").'</th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

					foreach($cLine as $eLine) {

						$property = 'accountNumber['.$eLine['id'].']';

						$field = $uiPurchase->getAccountInput($form, $eStructure, new \invoicing\Line([
							'id' => $eLine['id'],
							'account' => new \account\Account(),
							'accountNumber' => $eLine['accountNumberPrefilled'],
						]), $accountLabels, [], $property, 'accountQuery['.$eLine['id'].']');

						$h .= '<tr>';
							$h .= '<td>'.encode($eLine['eThirdParty']->getInvoiceName()).'</td>';
							$h .= '<td>'.$uiPreaccounting->getReferents($eLine['cReferent']).'</td>';
							$h .= '<td class="util-list-subject">'.\invoicing\LineUi::getName($eLine['invoicing'], $eLine).'</td>';
							$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">'.\util\TextUi::money($eLine['amount']).'</td>';
							$h .= '<td class="util-table-stack-block">';
								$h .= '<label for="'.$form->getLastFieldId().'" class="form-control-label util-table-stack-card-only">'.s("Numéro de compte").'</label>';
								$h .= '<div class="purchase-accounts-field" data-wrapper="'.$property.'">'.$field.'</div>';
								if($eLine['accountNumberPrefilled'] !== NULL) {
									$h .= '<span class="import-task-proposed badge badge-accounting">'.s("Proposé").'</span>';
								}
							$h .= '</td>';
						$h .= '</tr>';

					}

				$h .= '</tbody>';

			$h .= '</table>';

			$h .= '<div class="mt-2">'.$form->submit(s("Enregistrer")).'</div>';

		$h .= $form->close();

		return $h;

	}

	public function getPurchases(string $from, int $count, string $body): \Panel {

		return $this->getPanel(ImportGridUi::getAccountsGesture(ResumeLib::SOURCE_PURCHASE, $count), NULL, $from, $body);

	}

	public function getPayments(\structure\Structure $eStructure, string $from, string $type, \Collection $cPayment, \Collection $cPaymentOther, \Collection $cRegister): \Panel {

		$h = '';

		if($cPayment->notEmpty()) {
			$h .= $this->getReconciliations($eStructure, $from, $type, $cPayment);
		}

		// Les espèces, les chèques et une carte SumUp passent par un cahier de caisse
		if($cPaymentOther->notEmpty()) {

			if($cPayment->notEmpty()) {
				$h .= '<h4 class="mt-2">'.s("Autres règlements").'</h4>';
			}

			$h .= new PreaccountingUi()->getPendingTable($eStructure, mb_substr($from, 0, 7), $cPaymentOther, new \Collection(), $cRegister, new \Collection(), $type, canIgnoreAll: $cPayment->empty());

		}

		return $this->getPanel(
			ImportGridUi::getPaymentsGesture($type, $cPayment->empty() ? $cPaymentOther->count() : $cPayment->count()),
			NULL,
			$from,
			$h
		);

	}

	/** Un règlement par ligne, l'opération bancaire se choisit à côté, et rien ne s'écrit avant « Enregistrer ». */
	private function getReconciliations(\structure\Structure $eStructure, string $from, string $type, \Collection $cPayment): string {

		$uiPreaccounting = new PreaccountingUi();
		$form = new \util\FormUi();
		$canSave = FALSE;

		$h = $form->openAjax(\structure\StructureUi::urlConnected('/preaccounting/task:doReconciliate', $eStructure), ['class' => 'import-task-payments', 'data-cancel' => s("Annuler"), 'onrender' => 'Preaccounting.refreshTaskPayments(this)']);

			$h .= $form->hidden('from', $from);
			$h .= $form->hidden('type', $type);

			$h .= '<table class="util-table-stack util-list-cards">';

				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th>'.s("Date").'</th>';
						$h .= '<th>'.match($type) {
							'invoice' => s("Facture"),
							'sale' => s("Vente"),
							'wallet' => s("Cagnotte"),
						}.'</th>';
						$h .= '<th>'.s("Client").'</th>';
						$h .= '<th class="text-end">'.s("Montant").'</th>';
						$h .= '<th>'.s("Opération bancaire").'</th>';
						$h .= '<th></th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

					foreach($cPayment as $ePayment) {

						[$reference, $eCustomer] = $uiPreaccounting->getPaymentReference($eStructure, $ePayment);
						$gear = $this->getPaymentGear($eStructure, $ePayment, $eCustomer);
						$canSave = ($canSave or $gear !== '' or $ePayment['cCashflow']->notEmpty());

						$h .= '<tr class="util-table-row-open" data-payment="'.$ePayment['id'].'" data-amount="'.abs($ePayment['amountIncludingVat']).'">';
							$h .= '<td class="util-table-stack-muted">'.\util\DateUi::numeric($ePayment['paidAt']).'</td>';
							$h .= '<td>'.$reference.'</td>';
							$h .= '<td class="util-list-subject text-break">'.($eCustomer->empty() ? '' : encode($eCustomer->getName())).'</td>';
							$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">'.\util\TextUi::money($ePayment['amountIncludingVat']).'</td>';
							$h .= '<td class="util-table-stack-block" data-wrapper="cashflow['.$ePayment['id'].']">';
								$h .= $this->getCashflowField($form, $ePayment);
							$h .= '</td>';
							$h .= '<td class="text-end td-min-content util-table-stack-action">'.$gear.'</td>';
						$h .= '</tr>';

					}

				$h .= '</tbody>';

			$h .= '</table>';

			// Sans aucun geste permis à qui la lit, la fenêtre n'a rien à enregistrer
			if($canSave) {
				$h .= '<div class="mt-2">'.$form->submit(s("Enregistrer")).'</div>';
			}

		$h .= $form->close();

		return $h;

	}

	private function getCashflowField(\util\FormUi $form, \payment\Payment $ePayment): string {

		if($ePayment['cCashflow']->empty()) {
			return '<span class="color-muted">'.s("Aucune opération bancaire correspondante").'</span>';
		}

		$values = [];

		foreach($ePayment['cCashflow'] as $eCashflow) {

			$missing = abs($eCashflow->getReconciliationMissing());

			$values[] = [
				'value' => $eCashflow['id'],
				'label' => implode(', ', [\util\DateUi::numeric($eCashflow['date']), \util\TextUi::money($missing), $eCashflow->getMemo()]),
				'attributes' => ['data-amount' => $missing],
			];

		}

		$field = $form->select('cashflow['.$ePayment['id'].'][]', $values, $ePayment['eCashflowProposed']->empty() ? NULL : $ePayment['eCashflowProposed']['id'], [
			'placeholder' => s("Opération bancaire"),
			'onchange' => 'Preaccounting.changeTaskCashflow(this)',
		]);

		$h = '<label for="'.$form->getLastFieldId().'" class="form-control-label util-table-stack-card-only">'.s("Opération bancaire").'</label>';
		$h .= '<div class="import-task-cashflow">'.$field.'</div>';

		if($ePayment['eCashflowProposed']->notEmpty()) {
			$h .= '<span class="import-task-proposed badge badge-accounting">'.s("Proposé").'</span>';
		}

		$h .= '<div class="import-task-several color-muted" hidden>'.s("{value} opérations bancaires correspondent à ce montant. Dans le doute, laissez le champ vide.", '<span></span>').'</div>';

		if($ePayment['isSplittable']) {
			$h .= '<div class="import-task-left" hidden>'.s("Reste {value} à rapprocher", '<span></span>').' <a onclick="Preaccounting.addTaskCashflow(this)">'.s("Ajouter une opération bancaire").'</a></div>';
		}

		return $h;

	}

	/** La roue prépare le geste, que « Annuler » retire et que « Enregistrer » écrit */
	private function getPaymentGear(\structure\Structure $eStructure, \payment\Payment $ePayment, \selling\Customer $eCustomer): string {

		$items = '';

		if($ePayment->canWrite() and $ePayment->acceptAccountingIgnore()) {
			$items .= '<a onclick="Preaccounting.ignoreTaskPayment(this)" data-payment="'.$ePayment['id'].'" data-ignore="payment" data-text="'.s("Ce règlement sera ignoré.").'" class="dropdown-item">'.s("Ignorer ce règlement").'</a>';
		}

		if($eCustomer->notEmpty() and $eStructure->canWriteSelling() and $eCustomer->acceptAccountingIgnore()) {
			$items .= '<a onclick="Preaccounting.ignoreTaskPayment(this)" data-payment="'.$ePayment['id'].'" data-ignore="customer" data-text="'.s("Les ventes et les règlements de ce client ne seront plus proposés.").'" class="dropdown-item">'.s("Toujours ignorer ce client").'</a>';
		}

		return ($items === '') ? '' : \main\DesignUi::getGear($items, class: 'btn-sm', rowMenu: TRUE);

	}

	/** Une vente par ligne, son règlement se choisit à côté, et rien ne s'écrit avant « Enregistrer ». */
	public function getSales(\structure\Structure $eStructure, string $from, \Collection $cSale, array $registersByMethod): \Panel {

		$form = new \util\FormUi();
		$canSave = FALSE;

		$h = $form->openAjax(\structure\StructureUi::urlConnected('/preaccounting/task:doPay', $eStructure), ['class' => 'import-task-payments', 'data-cancel' => s("Annuler")]);

			$h .= $form->hidden('from', $from);

			$h .= '<table class="util-table-stack util-list-cards">';

				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th>'.s("Date").'</th>';
						$h .= '<th>'.s("Vente").'</th>';
						$h .= '<th>'.s("Client").'</th>';
						$h .= '<th class="text-end">'.s("Montant").'</th>';
						$h .= '<th>'.s("Règlement").'</th>';
						$h .= '<th></th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

					foreach($cSale as $eSale) {

						$gear = $this->getSaleGear($eStructure, $eSale);
						$canSave = ($canSave or $gear !== '' or $eSale['cMethod']->notEmpty());

						$h .= '<tr class="util-table-row-open" data-payment="'.$eSale['id'].'" data-amount="'.$eSale['priceIncludingVat'].'">';
							$h .= '<td class="util-table-stack-muted">'.\util\DateUi::numeric($eSale['deliveredAt']).'</td>';
							$h .= '<td>'.($eStructure->canSelling() ? \selling\SaleUi::link($eSale) : $eSale['document']).'</td>';
							$h .= '<td class="util-list-subject text-break">'.encode($eSale['customer']->getName()).'</td>';
							$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">'.\util\TextUi::money($eSale['priceIncludingVat']).'</td>';
							$h .= '<td class="util-table-stack-block" data-wrapper="method['.$eSale['id'].']">';
								$h .= $this->getMethodField($form, $eStructure, $eSale, $registersByMethod);
							$h .= '</td>';
							$h .= '<td class="text-end td-min-content util-table-stack-action">'.$gear.'</td>';
						$h .= '</tr>';

					}

				$h .= '</tbody>';

			$h .= '</table>';

			// Sans aucun geste permis à qui la lit, la fenêtre n'a rien à enregistrer
			if($canSave) {
				$h .= '<div class="mt-2">'.$form->submit(s("Enregistrer")).'</div>';
			}

		$h .= $form->close();

		return $this->getPanel(ImportGridUi::getSalesGesture($cSale->count()), NULL, $from, $h);

	}

	private function getMethodField(\util\FormUi $form, \structure\Structure $eStructure, \selling\Sale $eSale, array $registersByMethod): string {

		if($eSale['cMethod']->empty()) {

			// La fiche de la vente dit pourquoi son règlement ne se change pas, ou à qui le demander
			return $eStructure->canSelling() ?
				'<a href="'.\selling\SaleUi::url($eSale).'" class="btn btn-sm btn-outline-primary">'.s("Voir la vente").'</a>' :
				'';

		}

		$values = [];

		foreach($eSale['cMethod'] as $eMethod) {

			$eRegister = $registersByMethod[$eMethod['id']] ?? new \cash\Register();

			$values[] = [
				'value' => $eMethod['id'],
				'label' => $eMethod['name'],
				'attributes' => ($eRegister->notEmpty() and $eRegister['closedAt'] !== NULL) ? [
					'data-closed-at' => $eRegister['closedAt'],
					'data-closed' => s("Le cahier {register} est validé jusqu'au {closed}. Une fois importé dans le cahier, ce règlement sera daté du {open}.", [
						'register' => ImportGridUi::getRegisterName($eRegister),
						'closed' => \util\DateUi::textual($eRegister['closedAt'], \util\DateUi::DATE),
						'open' => \util\DateUi::textual($eRegister->getFirstOpenDate(), \util\DateUi::DATE),
					])
				] : [],
			];

		}

		$select = fn(array $attributes = []) => $form->select('method['.$eSale['id'].'][]', $values, NULL, $attributes + [
			'placeholder' => s("Mode de règlement"),
			'onchange' => 'Preaccounting.changeTaskMethod(this)',
		]);

		$date = fn(array $attributes = []) => '<div class="import-task-date">'.$form->inputGroup(
			$form->addon(s("Reçu le")).
			$form->date('paidAt['.$eSale['id'].'][]', min($eSale['deliveredAt'], \Clock::date()), $attributes + [
				'max' => \Clock::date(),
				'onchange' => 'Preaccounting.changeTaskMethod(this)',
			])
		).'</div>';

		// Au téléphone, l'en-tête du tableau ne nomme plus les champs
		$getLabel = fn(string $label) => '<label for="'.$form->getLastFieldId().'" class="form-control-label util-table-stack-card-only">'.$label.'</label>';

		$field = $select();

		$h = '<div class="import-task-part">';
			$h .= '<div>'.$getLabel(s("Mode de règlement")).$field.'</div>';
			$field = $form->inputGroup($form->number('amount['.$eSale['id'].']', NULL, ['step' => 0.01, 'min' => 0, 'disabled', 'oninput' => 'Preaccounting.changeTaskAmount(this)']).$form->unit('€'));
			$h .= '<div data-split hidden>'.$getLabel(s("Montant")).$field.'</div>';
			$h .= $date();
		$h .= '</div>';
		$h .= '<div class="import-task-closed color-muted" hidden></div>';

		$h .= '<div class="import-task-part" data-split hidden>';
			$field = $select(['disabled']);
			$h .= '<div>'.$getLabel(s("Mode de règlement")).$field.'</div>';
			$h .= '<div class="import-task-rest text-end"></div>';
			$h .= $date(['disabled']);
		$h .= '</div>';
		$h .= '<div class="import-task-closed color-muted" hidden></div>';

		return $h;

	}

	/** La roue prépare le geste, que « Annuler » retire et que « Enregistrer » écrit */
	private function getSaleGear(\structure\Structure $eStructure, \selling\Sale $eSale): string {

		$items = '';

		if($eSale['cMethod']->notEmpty() and $eSale['priceIncludingVat'] > 0.0) {
			$items .= '<a onclick="Preaccounting.splitTaskPayment(this)" data-payment="'.$eSale['id'].'" data-text="'.s("Un seul règlement").'" class="dropdown-item">'.s("Répartir en deux règlements").'</a>';
		}

		if($eSale->canWrite()) {
			$items .= '<a onclick="Preaccounting.ignoreTaskPayment(this)" data-payment="'.$eSale['id'].'" data-ignore="sale" data-text="'.s("Cette vente sera ignorée.").'" class="dropdown-item">'.s("Ignorer cette vente").'</a>';
		}

		if($eSale['customer']->notEmpty() and $eStructure->canWriteSelling() and $eSale['customer']->acceptAccountingIgnore()) {
			$items .= '<a onclick="Preaccounting.ignoreTaskPayment(this)" data-payment="'.$eSale['id'].'" data-ignore="customer" data-text="'.s("Les ventes et les règlements de ce client ne seront plus proposés.").'" class="dropdown-item">'.s("Toujours ignorer ce client").'</a>';
		}

		return ($items === '') ? '' : \main\DesignUi::getGear($items, class: 'btn-sm', rowMenu: TRUE);

	}

	/**
	 * Une opération bancaire par ligne, son compte se choisit à côté, et rien ne s'écrit avant « Enregistrer ». Celle qui
	 * demande plus qu'un compte garde le lien de son panneau.
	 */
	public function getBank(\structure\Structure $eStructure, string $from, \Collection $cCashflow): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax(\structure\StructureUi::urlConnected('/preaccounting/bank:doChooseAccounts', $eStructure), ['class' => 'import-task-accounts']);

			$h .= $form->hidden('from', $from);

			$h .= '<table class="util-table-stack util-list-cards">';

				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th>'.s("Date").'</th>';
						$h .= '<th>'.s("Libellé").'</th>';
						$h .= '<th class="text-end">'.s("Montant").'</th>';
						$h .= '<th>'.s("Numéro de compte").'</th>';
					$h .= '</tr>';
				$h .= '</thead>';

				$h .= '<tbody>';

					foreach($cCashflow as $eCashflow) {

						$h .= '<tr>';
							$h .= '<td class="util-table-stack-muted">'.$form->hidden('cashflows[]', $eCashflow).\util\DateUi::numeric($eCashflow['date']).'</td>';
							$h .= '<td class="util-list-subject text-break"><a href="'.\bank\CashflowUi::url($eCashflow).'" target="_blank">'.encode($eCashflow->getMemo()).'</a></td>';
							$h .= '<td class="text-end util-table-stack-action util-table-stack-action-text">'.\util\TextUi::money($eCashflow['amount']).'</td>';
							$h .= '<td class="util-table-stack-block">'.($eCashflow['eSuggestion']->empty() ? $this->getBankAccount($form, $eStructure, $eCashflow) : $this->getBankSuggestion($form, $eStructure, $eCashflow)).'</td>';
						$h .= '</tr>';

					}

				$h .= '</tbody>';

			$h .= '</table>';

			$h .= '<div class="mt-2">'.$form->submit(s("Enregistrer")).'</div>';

		$h .= $form->close();

		$hasSuggestion = $cCashflow->contains(fn($eCashflow) => $eCashflow['eSuggestion']->notEmpty());

		return $this->getPanel(ImportGridUi::getBankGesture($cCashflow->count(), $hasSuggestion), NULL, $from, $h);

	}

	/** La facture d'abord, le compte seulement si l'opération n'en est pas le règlement. */
	private function getBankSuggestion(\util\FormUi $form, \structure\Structure $eStructure, \bank\Cashflow $eCashflow): string {

		$eSuggestion = $eCashflow['eSuggestion'];
		$property = 'suggestion['.$eSuggestion['id'].']';
		$parts = new ReconciliateUi()->getPreaccountingParts($eSuggestion);

		$h = '<div class="import-task-suggestion" data-wrapper="'.$property.'">';

			$h .= $form->hidden($property, '');

			$h .= '<div data-answer=" reconciliate">';
				$h .= '<a href="'.$parts['url'].'" target="_blank">'.$parts['name'].'</a> ';
				$h .= '<span class="util-annotation">'.encode($parts['customer']->getName()).' · '.\util\DateUi::numeric($parts['date']).' · '.\util\TextUi::money($eSuggestion['reconciliateAmount']).'</span>';
			$h .= '</div>';

			$h .= '<div data-answer="">';
				$h .= '<div>'.($parts['isCreditNote'] ? s("Est-ce le remboursement de cet avoir ?") : s("Est-ce le règlement de cette facture ?")).'</div>';
				$h .= '<div class="flex-buttons mt-1">';
					// Sans moyen de paiement, la facture ne se rapproche que depuis le panneau, qui le demande
					$h .= $eSuggestion->acceptReconciliate() ?
						'<a onclick="Preaccounting.answerTaskSuggestion(this, \'reconciliate\')" class="btn btn-sm btn-outline-primary">'.s("Oui, rapprocher").'</a>' :
						AlertUi::getReconciliationLink($eSuggestion, 'btn btn-sm btn-outline-primary').s("Oui, rapprocher").'</a>';
					$h .= '<a onclick="Preaccounting.answerTaskSuggestion(this, \'ignore\')" class="btn btn-sm btn-outline-primary">'.s("Non, choisir un compte").'</a>';
				$h .= '</div>';
			$h .= '</div>';

			$h .= '<div class="mt-1" data-answer="reconciliate" hidden>'.s("Cette opération sera rapprochée.").' <a onclick="Preaccounting.answerTaskSuggestion(this, \'\')">'.s("Annuler").'</a></div>';

			// Désactivé, le compte proposé n'est pas envoyé tant que la facture n'est pas écartée
			$h .= '<fieldset data-answer="ignore" hidden disabled>'.$this->getBankAccount($form, $eStructure, $eCashflow).'</fieldset>';

		$h .= '</div>';

		return $h;

	}

	private function getBankAccount(\util\FormUi $form, \structure\Structure $eStructure, \bank\Cashflow $eCashflow): string {

		$property = 'importAccountNumber['.$eCashflow['id'].']';

		if($eCashflow['isAccountChoosable'] === FALSE) {

			$h = '<a href="'.\structure\StructureUi::urlConnected('/bank/cashflow:allocate', $eStructure).'&id='.$eCashflow['id'].'&origin=bank-history" class="btn btn-sm btn-outline-primary">'.s("Attribuer").'</a>';
			$h .= '<div class="color-muted">';
				if($eCashflow['suggestedMethod']->empty()) {
					$h .= '<div>'.s("Mode de règlement non reconnu.").'</div>';
				}
				$h .= s("Cette opération ne sera pas importée.");
			$h .= '</div>';

			return $h;

		}

		$hasProposal = ($eCashflow['proposal'] !== NULL);

		$eCashflow['eAccountImport'] = $hasProposal ? $eCashflow['proposal']['eAccount'] : new \account\Account();

		// Le texte tapé est envoyé lui aussi : sans compte choisi dans la liste, l'opération serait écartée sans le dire
		$field = $form->dynamicField($eCashflow, $property, function($d) use($eCashflow) {
			$d->attributes['name'] = 'accountQuery['.$eCashflow['id'].']';
		});

		$h = '<label for="'.$form->getLastFieldId().'" class="form-control-label util-table-stack-card-only">'.s("Numéro de compte").'</label>';
		$h .= '<div class="sale-accounts-field" data-wrapper="'.$property.'">'.$field.'</div>';

		$h .= '<div class="import-task-state">';

			$h .= '<div class="import-task-chosen"'.($hasProposal ? '' : ' style="visibility: hidden"').'>';

				if($hasProposal) {
					$h .= '<span class="import-task-proposed badge badge-accounting">'.s("Proposé").'</span>';
				}

				if($eCashflow['importVat'] !== NULL) {
					$h .= $this->getBankVatRate($form, $eCashflow);
				}

			$h .= '</div>';

			$h .= '<div class="import-task-ignored color-muted"'.($hasProposal ? ' style="visibility: hidden"' : '').'>'.s("Cette opération ne sera pas importée.").'</div>';

		$h .= '</div>';

		return $h;

	}

	/** Le taux suit le compte choisi (Preaccounting.changeTaskVatRate()), et n'est pas envoyé sans compte. */
	private function getBankVatRate(\util\FormUi $form, \bank\Cashflow $eCashflow): string {

		$values = [];

		foreach($eCashflow['importVat']['rates'] as $vatRate) {
			$values[(string)$vatRate] = ($vatRate === 0.0) ? s("Sans TVA") : s("TVA {value} %", \util\TextUi::number($vatRate, NULL));
		}

		return $form->select('importVatRate['.$eCashflow['id'].']', $values, ($eCashflow['proposal'] === NULL) ? NULL : (string)$eCashflow['proposal']['vatRate'], [
			'class' => 'import-task-vat-rate',
			'required' => TRUE,
			'data-vat-rate' => $eCashflow['importVat']['rate'],
			'data-text' => s("TVA {value} %", '#'),
		] + ($eCashflow['proposal'] === NULL ? ['disabled' => 'disabled'] : []));

	}

}
?>
