<?php
namespace payment;

class WalletUi {

	public function __construct() {

		\Asset::js('payment', 'wallet.js');
		\Asset::css('payment', 'wallet.css');

	}

	public static function urlCustomer(\selling\Customer $eCustomer): string {
		return '/cagnotte/'.$eCustomer['id'];
	}

	public static function urlCustomerCredit(\structure\Structure $eStructure): string {
		return '/cagnotte/'.$eStructure['id'].'/crediter';
	}

	public function getTools(): string {

		$h = \learning\HelpUi::getButton(\learning\HelpUi::url('cagnottes-utiliser')).' ';
		$h .= '<a '.attr('onclick', 'Lime.Search.toggle("#wallet-search")').' class="btn btn-only-icon btn-outline-secondary">'.\Asset::icon('search').'</a>';

		return $h;

	}

	public function getCreate(\structure\Structure $eStructure): string {
		return \main\DesignUi::getCreateButton('/payment/wallet:enable?structure='.$eStructure['id'], s("Activer la cagnotte pour un client"));
	}

	public function getSettings(\structure\Structure $eStructure): string {

		return \main\DesignUi::getGear('<a href="/selling/configuration:updateWallet?id='.$eStructure['id'].'" class="dropdown-item">'.s("Paramétrer les cagnottes").'</a>');

	}

	public function getPublic(\Collection $cCustomer): string {

		$cCustomerWallet = $cCustomer->find(fn($eCustomer) => $eCustomer->acceptPublicWallet());

		if($cCustomerWallet->empty()) {
			return '';
		}

		$h = '<h2>';
			$h .= s("Mes cagnottes");
		$h .= '</h2>';

		$h .= '<div class="wallet-widget-wrapper">';

			foreach($cCustomerWallet as $eCustomer) {

				$h .= '<div class="wallet-widget '.($eCustomer['walletOnline'] ? 'wallet-widget-online' : '').'">';
					$h .= '<div class="wallet-widget-structure">';
						$h .= \structure\StructureUi::getRealLogo($eCustomer['structure'], '1.75rem').'';
						$h .= \structure\StructureUi::websiteLink($eCustomer['structure'], class: 'color-text');
					$h .= '</div>';
					$h .= '<div class="wallet-widget-details">';
						$h .= '<h2>'.\util\TextUi::money($eCustomer['wallet']).'</h2>';
						$h .= '<div class="wallet-widget-actions">';
							if($eCustomer['walletOnline']) {
								$h .= '<a href="/payment/wallet:refill?id='.$eCustomer['id'].'" class="btn btn-secondary">'.s("Recharger la cagnotte").'</a> ';
							}
							$h .= '<a href="'.WalletUi::urlCustomer($eCustomer).'" class="btn btn-outline-primary">'.s("Consulter l'historique").'</a>';
						$h .= '</div>';
					$h .= '</div>';
				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	public function getSearch(\Search $search): string {

		$h = '<div id="wallet-search" class="util-block-search '.($search->empty() ? 'hide' : '').'">';

			$form = new \util\FormUi();

			$h .= $form->openAjax(LIME_REQUEST_PATH, ['method' => 'get', 'class' => 'util-search']);

				$h .= $form->searchField($form->text('customerName', $search->get('customerName'), ['placeholder' => s("Client")]), s("Client"));

				$h .= $form->searchSubmit(LIME_REQUEST_PATH, TRUE);

			$h .= $form->close();

		$h .= '</div>';

		return $h;

	}

	public function getList(\Collection $cCustomer, \Search $search): string {

		if($cCustomer->empty()) {
			return \main\DesignUi::getBlockEmpty(s("Il n'y a aucune cagnotte à afficher"));
		}

		$h = '<table class="wallet-item-table util-table-stack util-table-stack-bands util-table-stack-md-down util-table-stack-headed util-list-cards" style="--table-stack-value-width: 6.75rem">';

			$h .= '<thead>';

				$h .= '<tr>';

					$h .= '<th class="util-table-stack-table-only"></th>';
					$h .= '<th class="util-table-stack-headed-subject">'.$search->linkSort('name', s("Client")).'</th>';
					$h .= '<th class="text-center" colspan="3" style="--table-stack-value-width: 11.5rem">';
						$h .= $search->linkSort('wallet', s("Cagnotte"));
					$h .= '</th>';
					$h .= '<th class="util-table-stack-table-only">'.$search->linkSort('walletLastCreditAt', s("Dernier crédit"), SORT_DESC).'</th>';
					$h .= '<th class="util-table-stack-table-only">'.$search->linkSort('walletLastDebitAt', s("Dernier débit"), SORT_DESC).'</th>';
					$h .= '<th class="util-table-stack-table-only"></th>';
				$h .= '</tr>';

			$h .= '</thead>';

			$h .= '<tbody>';

			foreach($cCustomer as $eCustomer) {

				$url = \selling\CustomerUi::url($eCustomer).'?tab=wallet';

				$h .= '<tr>';

					$h .= '<td class="td-min-content util-table-stack-table-only">';
						$h .= \selling\CustomerUi::getBadge($eCustomer);
					$h .= '</td>';
					$h .= '<td class="wallet-item-name util-list-subject">';
						$h .= '<a href="'.$url.'" class="util-link-cover">'.encode($eCustomer->getName()).'</a>';
						if($eCustomer['number'] !== NULL) {
							// En carte, la pastille du numéro prendrait sa propre rangée et allongerait le rang
							$h .= '<div class="util-annotation util-table-stack-card-only">'.encode($eCustomer['number']).'</div>';
						}
					$h .= '</td>';

					$h .= '<td class="td-min-content text-center t-highlight util-table-stack-action">';
						$h .= '<a data-dropdown="bottom-center" class="wallet-item-button">'.\Asset::icon('dash-circle-fill').'</a>';
						$h .= $this->getDeditDropdown($eCustomer);
					$h .= '</td>';

					$h .= '<td class="td-min-content wallet-item-value t-highlight util-table-stack-action util-table-stack-action-text">';
						$h .= \util\TextUi::money($eCustomer['wallet']);
					$h .= '</td>';

					$h .= '<td class="td-min-content text-center t-highlight util-table-stack-action">';
						$h .= '<a data-dropdown="bottom-center" class="wallet-item-button">'.\Asset::icon('plus-circle-fill').'</a>';
						$h .= $this->getCreditDropdown($eCustomer);
					$h .= '</td>';

					$h .= $this->getLast($eCustomer, 'walletLastCredit');
					$h .= $this->getLast($eCustomer, 'walletLastDebit');

					$h .= '<td class="wallet-item-actions util-table-stack-table-only">';

						if($eCustomer->canWrite()) {

							$items = '<a href="/selling/sale:create?structure='.$eCustomer['structure']['id'].'&customer='.$eCustomer['id'].'" class="dropdown-item">'.s("Saisir une vente").'</a>';
							$items .= '<a href="'.$url.'" class="dropdown-item">'.s("Voir l'évolution de la cagnotte").'</a>';

							if($eCustomer->acceptDisableWalletPass()) {
								$items .= '<div class="dropdown-divider"></div>';
								$items .= '<a data-ajax="/payment/wallet:doDisable" post-id="'.$eCustomer['id'].'" class="dropdown-item">'.s("Désactiver la cagnotte").'</a>';
							}

							$h .= \main\DesignUi::getGear($items, encode($eCustomer->getName()));

						}

					$h .= '</td>';

				$h .= '</tr>';

			}

			$h .= '</tbody>';

		$h .= '</table>';

		return $h;

	}

	protected function getLast(\selling\Customer $eCustomer, string $property): string {

		$eWallet = $eCustomer[$property];

		$h = '<td class="wallet-item-wallet-updated util-table-stack-table-only">';

			if($eWallet->empty()) {
				$h .= '-';
			} else {

				$h .= '<a href="'.\selling\CustomerUi::url($eCustomer).'?tab=wallet" class="color-text">';

					$h .= \util\DateUi::smart($eWallet['createdAt']);

					if($eWallet['amount'] !== 0.0 and $eWallet['amount'] !== NULL) {
						$h .= ', <b>'.($eWallet['amount'] > 0 ? '+' : '').\util\TextUi::money($eWallet['amount']).'</b>';
					}

				$h .= '</a>';

				$source = $this->getSource($eWallet);

				if($source) {
					$h .= '<div class="wallet-item-wallet-updated-description">'.$source.'</div>';
				}

			}

		$h .= '</td>';

		return $h;

	}

	protected function getCreditDropdown(\selling\Customer $eCustomer): string {

		$h = '<div class="dropdown-list">';
			$h .= '<div class="dropdown-title">'.s("Créditer la cagnotte").'</div>';
			foreach([Wallet::IN_PAYMENT, Wallet::IN_GIFT_VOUCHER, Wallet::IN_MANUAL] as $source) {
				$h .= '<a href="/payment/wallet:create?customer='.$eCustomer['id'].'&source='.$source.'" class="dropdown-item">'.self::getOperation($source).'</a>';
			}
		$h .= '</div>';

		return $h;

	}

	protected function getDeditDropdown(\selling\Customer $eCustomer): string {

		$h = '<div class="dropdown-list">';
			$h .= '<div class="dropdown-title">'.s("Débiter la cagnotte").'</div>';
			$h .= '<a href="/selling/sale:create?structure='.$eCustomer['structure']['id'].'&customer='.$eCustomer['id'].'" class="dropdown-item">'.\Asset::icon('wallet').'  '.s("Vente au client").'<div class="dropdown-info">'.s("Pour débiter la cagnotte, enregistrez une vente pour ce client puis choisissez la cagnotte comme mode de règlement.").'</div></a>';
			foreach([Wallet::OUT_PAYMENT, Wallet::OUT_MANUAL] as $source) {
				$h .= '<a href="/payment/wallet:create?customer='.$eCustomer['id'].'&source='.$source.'" class="dropdown-item">'.self::getOperation($source).'</a>';
			}
		$h .= '</div>';

		return $h;

	}

	/**
	 * L'historique de la cagnotte sur la fiche client, page `$page` de `WalletLib::getByCustomer()`. La
	 * pagination rouvre la fiche sur l'onglet Cagnotte.
	 */
	public function getHistory(\selling\Customer $eCustomer, \Collection $cWallet, int $page): string {

		if($cWallet->empty()) {
			$h = \main\DesignUi::getBlockEmpty(s("Aucun historique de cagnotte pour ce client"));
		} else {

			$h = '';

			if($eCustomer->acceptWallet()) {

				$h .= '<h3 class="text-center">'.s("Solde de la cagnotte").'</h3>';

				$h .= '<div class="wallet-summary">';
					$h .= '<a data-dropdown="bottom-center" class="wallet-item-button">'.\Asset::icon('dash-circle-fill').'</a>';
					$h .= $this->getDeditDropdown($eCustomer);

					$h .= \util\TextUi::money($eCustomer['wallet']);

					$h .= '<a data-dropdown="bottom-center" class="wallet-item-button">'.\Asset::icon('plus-circle-fill').'</a>';
					$h .= $this->getCreditDropdown($eCustomer);

				$h .= '</div>';

			} else {
				$h .= '<div class="util-block-info">';
					$h .= '<h3>'.s("La cagnotte est désactivée").'</h3>';
					$h .= '<p>'.s("Vous avez désactivé l'utilisation de la cagnotte pour ce client mais vous pouvez toujours consulter les transactions passées.").'</p>';
					$h .= '<a href="/payment/wallet:enable?structure='.$eCustomer['structure']['id'].'&customer='.$eCustomer['id'].'" class="btn btn-secondary">'.s("Réactiver la cagnotte").'</a>';
				$h .='</div>';
			}

			$rows = '';

			foreach($cWallet as $eWallet) {

				$rows .= $this->getHistoryRow(
					date: \util\DateUi::smart($eWallet['createdAt']),
					operation: $this->getSource($eWallet),
					details: $this->getDetailsList($eWallet),
					description: ($eWallet['description'] === NULL) ? '' : encode($eWallet['description']),
					amount: $eWallet['amount'],
					withBalance: TRUE,
					balance: $eWallet['balance'],
					withAuthor: TRUE,
					eElementAuthor: $eWallet['createdBy'],
					compact: FALSE
				);

			}

			$h .= $this->getHistoryTable($rows, withBalance: TRUE, withAuthor: TRUE, compact: FALSE);

			$h .= \util\TextUi::pagination($page, $cWallet->getFound() / WalletLib::NUMBER, \selling\CustomerUi::url($eCustomer).'?tab=wallet', argument: 'walletPage');

		}

		return $h;
	}

	/**
	 * La table d'un historique de cagnotte, dont les rangs viennent de `getHistoryRow()` : celle de la fiche
	 * client, et celle de l'historique des règlements d'un adhérent d'AMAP (`amap\PaymentHistoryUi`), qui
	 * ne pose Solde et Par que lorsqu'un rang en a un. Resserrée (`$compact`), elle reste un tableau au
	 * téléphone : Date et Par y partent, et le rang les redit sous l'opération. Sinon, elle s'y lit en cartes,
	 * Solde et Par repliés dans chacune.
	 */
	public function getHistoryTable(string $rows, bool $withBalance, bool $withAuthor, bool $compact): string {

		$hidden = $compact ? ' class="hide-sm-down"' : '';

		$h = '<table class="wallet-item-table'.($compact ? ' tr-even' : ' util-table-stack util-table-stack-bands util-list-cards" style="--table-row-detail-label: 6rem').'">';

			$h .= '<thead>';

				$h .= '<tr>';

					$h .= '<th'.$hidden.'>'.s("Date").'</th>';
					$h .= '<th></th>';
					$h .= '<th class="text-end">'.s("Montant").'</th>';
					if($compact === FALSE) {
						$h .= '<th class="util-table-stack-card-only"></th>';
					}
					if($withBalance) {
						$h .= '<th class="text-end">'.s("Solde").'</th>';
					}
					if($withAuthor) {
						$h .= '<th'.$hidden.'>'.s("Par").'</th>';
					}
				$h .= '</tr>';

			$h .= '</thead>';

			$h .= '<tbody>';
				$h .= $rows;
			$h .= '</tbody>';

		$h .= '</table>';

		return $compact ? '<div class="stick-xs">'.$h.'</div>' : $h;

	}

	/**
	 * Un rang de `getHistoryTable()`. `$operation` et `$details` arrivent rendus et échappés ; `$gear`, la
	 * roue des gestes du rang, se pose au bout de l'opération. Un montant nul laisse sa cellule vide, un
	 * solde `NULL` aussi : seule une ligne de la cagnotte en porte un. `$eElementAuthor` est la personne qui a
	 * noté la ligne, ou la structure qui la nomme à sa place, vide quand aucune personne n'était
	 * connectée (un avis de paiement, une tâche planifiée).
	 *
	 * Resserré (`$compact`), le rang redit sa date et son auteur sous l'opération, là où le téléphone
	 * cache leurs colonnes. Sinon, `$description`, rendue et échappée, suit les précisions au bureau et prend
	 * sa ligne au téléphone.
	 */
	public function getHistoryRow(string $date, string $operation, array $details, float $amount, bool $withBalance, ?float $balance, bool $withAuthor, \user\User|\structure\Structure $eElementAuthor, bool $compact, string $gear = '', bool $muted = FALSE, string $description = ''): string {

		$hidden = $compact ? ' hide-sm-down' : '';

		if($eElementAuthor->empty()) {
			$authorName = NULL;
			$authorCell = '';
		} else if($eElementAuthor instanceof \user\User) {
			$authorName = \user\UserUi::name($eElementAuthor);
			$authorCell = \user\UserUi::getPerson($eElementAuthor, '1.5rem');
		} else {
			$authorName = encode($eElementAuthor['name']);
			$authorCell = $authorName;
		}

		$annotation = implode(' | ', $details);

		if($compact === FALSE) {

			if($annotation !== '') {
				$annotation = '<span><span class="util-table-stack-card-only">·&nbsp;</span>'.$annotation.'</span>';
			}

			if($description !== '') {
				$annotation .= ($annotation === '' ? '' : '<span class="util-table-stack-table-only"> | </span>').'<span class="util-line-sm-down">'.$description.'</span>';
			}

		} else if($date !== '') {
			// Une cellule de table ne passe pas sous une autre par le CSS : la date et l'auteur se redisent
			// sous l'opération quand leurs colonnes partent, au téléphone (`DuplicateMarkupSentinel`).
			$annotation .= '<span class="hide-md-up">'.($annotation === '' ? '' : ' | ').$date.($authorName === NULL ? '' : ', '.$authorName).'</span>';
		}

		// En carte, l'opération et ses précisions se suivent sur la même ligne : chacune est une part du rang
		$cell = $compact ? $operation : '<span>'.$operation.'</span>';

		if($annotation !== '') {
			$cell .= '<div class="util-annotation'.($compact ? '' : ' util-table-stack-parts').'">'.$annotation.'</div>';
		}

		if($gear !== '') {
			$cell = '<div class="flex-justify-space-between"><div>'.$cell.'</div>'.$gear.'</div>';
		}

		$h = $compact ? '<tr>' : '<tr class="util-fold util-table-row-open util-table-row-fold">';

			$h .= '<td class="td-min-content'.($compact ? $hidden : ' util-list-subject').'">';
				$h .= $date;
			$h .= '</td>';

			$h .= $compact ? '<td>' : '<td class="util-table-stack-muted util-table-stack-parts">';
				$h .= $cell;
			$h .= '</td>';

			$h .= '<td class="'.($compact ? 'wallet-item-wallet-updated wallet-item-value t-highlight' : 'wallet-item-value t-highlight util-table-stack-action util-table-stack-action-text').($muted ? ' color-muted' : '').'">';
				if($amount !== 0.0) {
					$h .= ($amount > 0 ? '+' : '').\util\TextUi::money($amount);
				}
			$h .= '</td>';

			if($compact === FALSE) {
				$h .= '<td class="util-table-stack-action util-table-stack-card-only">'.\main\DesignUi::getFoldHead('').'</td>';
			}

			if($withBalance) {
				$h .= '<td class="td-min-content text-end color-muted t-highlight'.($compact ? '' : ' util-table-row-detail" data-label="'.s("Solde après")).'">';
					if($balance !== NULL) {
						$h .= \util\TextUi::money($balance);
					}
				$h .= '</td>';
			}

			if($withAuthor) {
				$h .= '<td class="wallet-item-name'.($compact ? $hidden : ' util-table-row-detail" data-label="'.s("Par")).'">';
					$h .= $authorCell;
				$h .= '</td>';
			}

		$h .= '</tr>';

		return $h;

	}

	/**
	 * Ce que l'annotation d'une ligne de cagnotte dit avant sa description : le moyen du règlement, le compte, et ce que
	 * devient l'argent d'un remboursement échoué.
	 */
	protected function getDetailsList(Wallet $eWallet): array {

		$list = [];

		if($eWallet['payment']->notEmpty()) {
			$list[] = encode($eWallet['payment']['methodName']);
		}

		if($eWallet['accountNumber'] !== NULL) {

			$eAccount = $eWallet['account?']()->fetch($eWallet['structure']);

			if($eAccount->notEmpty()) {
				$list[] = encode($eAccount['name']);
			}

		}

		if($eWallet->isRefundFailed()) {
			$list[] = s("Montant remis sur la cagnotte");
		}

		return $list;

	}

	/**
	 * L'historique de la cagnotte que le client lit, page `$page` de `WalletLib::getByCustomer()`.
	 */
	public function getPublicHistory(\Collection $cWallet, int $page): string {

		if($cWallet->empty()) {
			$h = '<div class="util-empty">'.s("Il n'y a aucun historique pour cette cagnotte.").'</div>';
		} else {

			$h = '<div class="stick-xs">';

			$h .= '<table class="wallet-item-table tr-even">';

				$h .= '<thead>';

					$h .= '<tr>';
						$h .= '<th>'.s("Date").'</th>';
						$h .= '<th></th>';
						$h .= '<th class="text-end">'.s("Montant").'</th>';
						$h .= '<th class="text-end">'.s("Solde").'</th>';
					$h .= '</tr>';

				$h .= '</thead>';

				$h .= '<tbody>';

				foreach($cWallet as $eWallet) {

					$h .= '<tr>';

						$h .= '<td class="td-min-content">';
							$h .= \util\DateUi::smart($eWallet['createdAt'], \util\DateUi::DATE);
						$h .= '</td>';

						$h .= '<td>';
							$h .= $this->getPublicSource($eWallet);
						$h .= '</td>';

						$h .= '<td class="wallet-item-wallet-updated wallet-item-value">';
							if($eWallet['amount'] !== 0.0) {
								$h .= ($eWallet['amount'] > 0 ? '+' : '').\util\TextUi::money($eWallet['amount']);
							}
						$h .= '</td>';

						$h .= '<td class="td-min-content color-muted text-end">';
							$h .= \util\TextUi::money($eWallet['balance']);
						$h .= '</td>';

					$h .= '</tr>';

				}

				$h .= '</tbody>';

			$h .= '</table>';

			$h .= '</div>';

			$h .= \util\TextUi::pagination($page, $cWallet->getFound() / WalletLib::NUMBER);

		}

		return $h;

	}

	protected function getSource(Wallet $eWallet): string {

		if($eWallet->isRefundFailed()) {
			return \Asset::icon('coin').'  '.s("Remboursement échoué");
		}

		$partner = $eWallet->getRefundPartner();

		if($partner !== NULL) {
			return \Asset::icon('coin').'  '.s("Remboursement depuis {value}", LinkUi::p('partner')->values[$partner]);
		}

		return self::getOperation($eWallet['source'], $eWallet);

	}

	protected function getPublicSource(Wallet $eWallet): string {

		$list = [];

		switch($eWallet['source']) {

			case Wallet::INITIAL :
				$h = s("Solde initial");
				break;

			case Wallet::OUT_SALE :
				$h = '<a href="/commande/'.$eWallet['sale']['id'].'" class="btn btn-outline-primary btn-xs">'.s("Commande n°{value}", $eWallet['sale']['document']).'</a>';
				break;

			case Wallet::OUT_INVOICE :
				$h = '<a href="'.\selling\InvoiceUi::customerDownloadUrl($eWallet['invoice']).'" data-ajax-download data-waiter class="btn btn-outline-primary btn-xs">'.s("Facture n°{value}", \selling\InvoiceUi::getNumber($eWallet['invoice'])).'</a>';
				break;

			case Wallet::IN_PAYMENT :
				$h = $eWallet->isRefundFailed() ? s("Remboursement échoué") : s("Cagnotte créditée");
				$list[] = encode($eWallet['payment']['methodName']);
				if($eWallet->isRefundFailed()) {
					$list[] = s("Montant remis sur la cagnotte");
				}
				break;

			case Wallet::OUT_PAYMENT :
				$h = ($eWallet->getRefundPartner() === NULL) ? s("Annulation de crédit") : s("Remboursement");
				$list[] = encode($eWallet['payment']['methodName']);
				break;

			case Wallet::IN_GIFT_VOUCHER :
				$h = s("Cadeau");
				break;

			case Wallet::IN_MANUAL :
			case Wallet::IN_OVERPAID :
				$h = s("Cagnotte créditée");
				break;

			case Wallet::OUT_MANUAL :
			case Wallet::OUT_OVERPAID :
				$h = s("Cagnotte débitée");
				break;

		}

		if($eWallet['description']) {
			$list[] = encode($eWallet['description']);
		}

		if($list) {
			$h .= '<div class="util-annotation">'.implode(' | ', $list).'</div>';
		}

		return $h;

	}

	public function enable(\selling\Customer $eCustomer, bool $allowBalance, string $origin): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/payment/wallet:doEnable', ['autocomplete' => 'off']);

			$h .= $form->hidden('origin', $origin);

			if($eCustomer['structure']->conf(\structure\Feature::class)['hasWallet'] === FALSE) {
				$h .= '<div class="util-block-info mb-2">';
					$h .= \Asset::icon('wallet', ['class' => 'util-block-icon']);
					$h .= '<h3>'.s("Pourquoi utiliser les cagnottes ?").'</h3>';
					$h .= '<p>'.s("En activant la cagnotte d'un client, vous pourrez enregistrer les règlements qu'il vous fait à l'avance, pour des ventes réalisées plus tard.").'</p>';
					$h .= '<p>'.s("Vous pourrez utiliser la cagnotte comme mode de règlement lorsque vous enregistrerez des ventes pour ce client. Si vous l'autorisez, votre client pourra aussi utiliser sa cagnotte lors de ses achats sur votre boutique en ligne et consulter son solde sur son espace client.").'</p>';
				$h .= '</div>';
			}

			$h .= $form->group(
				s("Client"),
				$form->dynamicField($eCustomer, 'id', function($d) use ($eCustomer) {
					$d->autocompleteDefault = $eCustomer;
					$d->autocompleteBody = function(\util\FormUi $form, \selling\Customer $e) {

						$e->expects(['structure']);

						return [
							'structure' => $e['structure']['id'],
							'wallet' => FALSE,
							'type' => \selling\Customer::PRIVATE,
							'destination' => \selling\Customer::INDIVIDUAL
						];

					};
				})
			);

			if($eCustomer->exists()) {

				if($allowBalance) {

					$h .= $form->group(
						s("Solde initial de la cagnotte"),
						$form->inputGroup(
							$form->number('balance', 0, ['onclick' => 'this.select();', 'step' => 0.01]).
							$form->unit('€')
						)
					);

				}

				$h .= $form->group(
					content: $form->submit(s("Activer la cagnotte"), ['data-confirm' => s("Vous allez ouvrir une cagnotte pour le {name}. Voulez-vous continuer ?", ['name' => $eCustomer->getName()])])
				);

			}

		$h .= $form->close();

		return new \Panel(
			id: 'panel-wallet-enable',
			title: s("Activer la cagnotte pour un client"),
			body: $h
		);

	}

	public function refill(\selling\Customer $eCustomer): \Panel {

		$eStructure = $eCustomer['structure'];

		$form = new \util\FormUi();

		$h = $form->openAjax('/payment/wallet:doRefill', ['autocomplete' => 'off']);

			$h .= $form->hidden('id', $eCustomer['id']);

			if(get_exists('redirect')) {
				$h .= $form->hidden('redirect', \util\HttpUi::setArgument(GET('redirect'), 'refilled'));
			}

			$h .= '<div class="util-block-info mb-2">';
				$h .= \Asset::icon('wallet', ['class' => 'util-block-icon']);
				$h .= '<p>'.s("<wide>Vous pouvez recharger votre cagnotte chez votre producteur avec un paiement sécurisé par carte bancaire.<br/></wide>Votre cagnotte sera créditée immédiatement après le règlement.", ['wide' => '<span class="hide-sm-down">']).'</p>';
			$h .= '</div>';

			$h .= $form->group(
				s("Vous êtes"),
				'<b>'.encode($eCustomer->getName()).'</b>'
			);

			$h .= $form->group(
				s("Votre producteur"),
				\main\DesignUi::getVignette('b', \structure\StructureUi::getRealLogo($eStructure, '1.75rem'), '<span>'.encode($eStructure['name']).'</span>')
			);

			// Le solde ne se montre au client que si la structure l'a choisi, comme sur son compte (`walletPublic`)
			if($eCustomer->acceptPublicWallet()) {
				$h .= $form->group(
					s("Solde actuel de votre cagnotte"),
					'<b>'.\util\TextUi::money($eCustomer['wallet']).'</b>'
				);
			}

			$submit = $form->submit(s("Paiement sécurisé par carte bancaire"), ['class' => 'btn btn-primary btn-lg', 'data-waiter' => s("Chargement en cours...")]);

			$refill = '<div class="util-block-optional">';

				if($eStructure->conf(\selling\Configuration::class)['walletOnlineMin'] === $eStructure->conf(\selling\Configuration::class)['walletOnlineMax']) {

					$refill .= '<h2>'.s("Recharger ma cagnotte de {value}", \util\TextUi::money($eStructure->conf(\selling\Configuration::class)['walletOnlineDefault'])).'</h2>';
					$refill .= $submit;
					$refill .= $form->hidden('amount', $eStructure->conf(\selling\Configuration::class)['walletOnlineDefault']);

				} else {

					$field = $form->inputGroup(
						$form->addon('+').
						$form->number('amount', $eStructure->conf(\selling\Configuration::class)['walletOnlineDefault'], [
							'min' => $eStructure->conf(\selling\Configuration::class)['walletOnlineMin'],
							'max' => $eStructure->conf(\selling\Configuration::class)['walletOnlineMax'],
						]).
						$form->unit('€'),
						['class' => 'input-group-lg']
					);

					$refill .= '<h2 class="hide-sm-down">'.s("Recharger ma cagnotte").'</h2>';
					// Au téléphone, où le titre du bureau redirait celui du panneau, le champ prend un libellé que le CSS ne tire pas
					// de ce titre (`DuplicateMarkupSentinel`)
					$refill .= '<div class="form-group form-group-nested hide-md-up"><label for="'.$form->getLastFieldId().'" class="form-control-label">'.s("Montant de la recharge").'</label></div>';
					$refill .= '<div class="wallet-refill-field">';
						$refill .= $field;
						$refill .= $submit;
					$refill .= '</div>';

				}
			$refill .= '</div>';

			$h .= $form->group(
				content: $refill
			);

		$h .= $form->close();

		return new \Panel(
			id: 'panel-wallet-refill',
			title: s("Recharger ma cagnotte"),
			body: $h
		);

	}

	public function create(Wallet $eWallet): \Panel {

		return new \Panel(
			id: 'panel-wallet-create',
			title: self::getOperation($eWallet['source']),
			subTitle: \selling\CustomerUi::getPanelHeader($eWallet['customer']),
			body: $this->getCreateBody($eWallet),
			close: 'reload'
		);

	}

	/**
	 * Le corps du panneau, que chaque réponse du TPE remplace quand le crédit est encaissé par lui. Un envoi qui attend
	 * la carte ou qui l'a encaissée prend la place des champs. Le formulaire garde son adresse d'enregistrement au
	 * rendu, par laquelle la caisse sur appareil reconnaît le panneau (`SellingMarketDevice.RELOADS_ABSORBED`), et
	 * `PaymentWalletReader.refresh()` lui donne celle de l'envoi quand le moyen choisi part au TPE.
	 */
	public function getCreateBody(Wallet $eWallet): string {

		$isReaderFollowed = (
			$eWallet['source'] === Wallet::IN_PAYMENT and
			($eWallet['isReaderSent'] or $eWallet['isReaderPaid'])
		);

		$form = new \util\FormUi();

		$h = '<div id="wallet-create-body">';

			$h .= $form->openAjax('/payment/wallet:doCreate');

				$h .= $form->hidden('customer', $eWallet['customer']);
				$h .= $form->hidden('source', $eWallet['source']);

				$h .= $form->group(
					s("Solde actuel"),
					'<b>'.\util\TextUi::money($eWallet['customer']['wallet']).'</b>'
				);

				if($eWallet['source'] === Wallet::IN_PAYMENT) {
					$h .= TerminalUi::getWalletCheckout($form, $eWallet);
				}

				if($isReaderFollowed === FALSE) {
					$h .= $this->getCreateFields($form, $eWallet);
				}

			$h .= $form->close();

		$h .= '</div>';

		return $h;

	}

	/**
	 * Quand le moyen choisi part au TPE, la date du paiement et l'enregistrement laissent la place à l'envoi
	 * (`payment-wallet-manual`, `TerminalUi::getWalletFields()`) : le crédit est écrit quand la carte est passée, au jour
	 * où le prestataire l'encaisse.
	 */
	protected function getCreateFields(\util\FormUi $form, Wallet $eWallet): string {

		$isReader = (
			$eWallet['source'] === Wallet::IN_PAYMENT and
			$eWallet['isReaderSendable'] and
			$eWallet['payment']['method']->is($eWallet['eMethodReader'])
		);

		$manual = ['class' => 'payment-wallet-manual'.($isReader ? ' hide' : '')];

		$h = '';

		if(in_array($eWallet['source'], WalletLib::REFUND_MANUAL_SOURCES, TRUE)) {
			$h .= $this->getRefundPartners($eWallet);
		}

		if($eWallet->requireAccount()) {
			$h .= $form->dynamicGroup($eWallet, 'accountNumber');
		}

		if($eWallet->requirePayment()) {
			$h .= $form->dynamicGroup($eWallet['payment'], 'method');
		}

		$h .= $form->dynamicGroup($eWallet, 'amount');

		if($eWallet->requirePayment()) {
			$h .= $form->dynamicGroup($eWallet['payment'], 'paidAt', function(\PropertyDescriber $d) use($manual) {
				$d->group = $manual;
			});
		}

		$h .= $form->dynamicGroup($eWallet, 'description');

		$h .= $form->group(
			content: $form->submit(s("Enregistrer")),
			attributes: $manual
		);

		if($eWallet['source'] === Wallet::IN_PAYMENT) {
			$h .= TerminalUi::getWalletFields($form, $eWallet, $isReader);
		}

		return $h;

	}

	/**
	 * Un débit saisi ici en plus de celui du remboursement débiterait deux fois la cagnotte.
	 *
	 * Le lien change le contenu du panneau sans l'empiler : ouvert par une navigation, le second aurait le même
	 * identifiant que le premier, et sa croix rouvrirait le premier au lieu de rendre la page.
	 */
	protected function getRefundPartners(Wallet $eWallet): string {

		if($eWallet['refundPartners'] === []) {
			return '';
		}

		$partner = implode(s(" ou "), array_map(fn(string $partner) => LinkUi::p('partner')->values[$partner], $eWallet['refundPartners']));
		$url = '/payment/wallet:create?customer='.$eWallet['customer']['id'].'&source='.Wallet::OUT_PAYMENT;

		$sentence = match($eWallet['source']) {
			Wallet::OUT_PAYMENT => s("Si vous avez remboursé une recharge depuis votre compte {partner}, n'enregistrez rien ici. La cagnotte est débitée automatiquement dans l'heure qui suit le remboursement. Si elle n'est toujours pas débitée une heure après, enregistrez ici un débit du même montant.", ['partner' => $partner]),
			Wallet::OUT_MANUAL => s("Si vous avez remboursé une recharge depuis votre compte {partner}, n'enregistrez rien ici. La cagnotte est débitée automatiquement dans l'heure qui suit le remboursement. Si elle n'est toujours pas débitée une heure après, débitez le même montant en cliquant sur « <link>{operation}</link> ».", ['partner' => $partner, 'operation' => self::getText(Wallet::OUT_PAYMENT), 'link' => '<a href="'.$url.'" data-ajax="'.$url.'" data-ajax-method="get">'])
		};

		return '<div class="util-block-info mt-1">'.$sentence.'</div>';

	}

	public static function getOperation(string $source, \Element $e = new Wallet()): string {

		return match($source) {

			Wallet::INITIAL => s("Solde initial"),

			Wallet::IN_PAYMENT => \Asset::icon('coin').'  '.self::getText($source),
			Wallet::IN_GIFT_VOUCHER => \Asset::icon('gift').'  '.self::getText($source),
			Wallet::IN_MANUAL => \Asset::icon('three-dots').'  '.self::getText($source),

			Wallet::OUT_PAYMENT => \Asset::icon('coin').'  '.self::getText($source),
			Wallet::OUT_MANUAL => \Asset::icon('three-dots').'  '.self::getText($source),
			Wallet::OUT_INVOICE => \Asset::icon('wallet').'  <a href="'.\selling\InvoiceUi::url($e['invoice']).'" class="btn btn-outline-primary btn-xs">'.\selling\InvoiceUi::getName($e['invoice']).'</a>',
			Wallet::OUT_SALE => \Asset::icon('wallet').'  <a href="'.\selling\SaleUi::url($e['sale']).'" class="btn btn-outline-primary btn-xs">'.\selling\SaleUi::getTitle($e['sale']).'</a>',
			Wallet::IN_OVERPAID, Wallet::OUT_OVERPAID => \Asset::icon('wallet').'  '.self::getText($source).' '.(
				$e['invoice']->notEmpty() ?
					'<a href="'.\selling\InvoiceUi::url($e['invoice']).'" class="btn btn-outline-primary btn-xs">'.\selling\InvoiceUi::getName($e['invoice']).'</a>' :
					'<a href="'.\selling\SaleUi::url($e['sale']).'" class="btn btn-outline-primary btn-xs">'.\selling\SaleUi::getTitle($e['sale']).'</a>'
			)

		};

	}

	public static function getOnline(): string {
		return s("Créditer la cagnotte");
	}

	public static function getText(string $source): string {

		return match($source) {

			Wallet::IN_PAYMENT => s("Encaissement d'un règlement"),
			Wallet::IN_GIFT_VOUCHER => s("Cadeau au client"),
			Wallet::IN_MANUAL => s("Autre opération créditrice"),

			Wallet::OUT_PAYMENT => s("Annulation d'un encaissement"),
			Wallet::OUT_MANUAL => s("Autre opération débitrice"),
			Wallet::OUT_SALE, Wallet::OUT_INVOICE => s("Vente au client"),
			Wallet::IN_OVERPAID => s("Versement d'un trop-perçu"),
			Wallet::OUT_OVERPAID => s("Reprise d'un trop-perçu"),

		};

	}

	public static function getWalletTranslation(): string {
		return s("Cagnotte");
	}

	public static function p(string $property): \PropertyDescriber {

		$d = Wallet::model()->describer($property, [
			'customer' => fn($eWallet) => match($eWallet->getType()) {
				Wallet::CREDIT => s("Client à créditer"),
				Wallet::DEBIT => s("Client à débiter"),
			},
			'description' => s("Commentaire"),
			'amount' => fn($eWallet) => match($eWallet->getType()) {
				Wallet::CREDIT => s("Montant à créditer sur la cagnotte"),
				Wallet::DEBIT => ($eWallet['source'] === Wallet::OUT_MANUAL) ? s("Montant à débiter de la cagnotte") : s("Montant à annuler et à débiter de la cagnotte"),
			},
			'accountNumber' => s("Numéro de compte")
		]);

		switch($property) {

			case 'customer' :
				$d->autocompleteBody = function(\util\FormUi $form, Wallet $e) {
					$e->expects(['structure']);
					return [
						'structure' => $e['structure']['id'],
						'wallet' => TRUE
					];
				};
				new \selling\CustomerUi()->query($d);
				break;

			case 'amount' :
				$d->unit = s("€");
				break;

			case 'description' :
				$d->placeholder = s("Tapez ici un commentaire facultatif");
				$d->labelAfter = \util\FormUi::info(s("Le commentaire que vous tapez ici sera visible par le client si vous lui permettez de consulter l'historique de sa cagnotte sur son compte client."));
				break;

			case 'accountNumber':
				$d->wrapper = 'accountNumber';
				$d->autocompleteDefault = fn(Wallet $e) => $e[$property] ?? NULL;

				new \account\AccountUi()->query($d, \structure\Structure::getConnected());
				break;

		}

		return $d;

	}

}
?>
