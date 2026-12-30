<?php
namespace selling;

class OrderUi {

	public function __construct() {

		\Asset::css('selling', 'order.css');
		\Asset::css('selling', 'sale.css');

	}

	public static function url(Sale $eSale): string {

		$eSale->expects(['id']);

		return '/commande/'.$eSale['id'];

	}

	public function getStructureHeader(\structure\Structure $eStructure, Customer $eCustomer, string $back = ''): string {

		$content = '<h1>'.encode($eStructure['name']).'</h1>';

		$content .= '<dl class="util-presentation util-presentation-1">';

			// Le numéro de la fiche client, celui que la structure imprime sur ses factures
			if($eCustomer['number'] !== NULL) {
				$content .= '<dt>'.s("Numéro de client").'</dt>';
				$content .= '<dd>'.encode($eCustomer['number']).'</dd>';
			}

			$content .= '<dt>'.s("Compte client").'</dt>';
			$content .= '<dd>'.encode($eCustomer->getName()).'</dd>';

		$content .= '</dl>';
		$content .= '<br/>';
		$content .= $back;

		return \main\DesignUi::getVignette('div', $this->getSellerLogo($eStructure, '10rem'), '<div>'.$content.'</div>');

	}

	public function getPro(\Collection $cCustomer): string {

		// Au téléphone, plusieurs producteurs se lisent en rangs d'une même liste ; un seul n'en fait pas une et reste une carte
		$h = '<div class="util-cards util-cards-3'.($cCustomer->count() > 1 ? ' util-cards-rows-sm-down' : '').' mt-2 mb-2">';

			foreach($cCustomer as $eCustomer) {

				$details = ['<span class="color-text">'.encode($eCustomer->getName()).'</span>'];

				if($eCustomer['nSale'] > 0) {
					$details[] = \util\TextUi::nonBreaking(p("{value} commande", "{value} commandes", $eCustomer['nSale']));
				}

				// Sans logo, le nom part du bord à toute largeur : d'une carte à l'autre, rien ne s'aligne sur lui
				$logo = ($eCustomer['structure']['logo'] === NULL) ? '' : \structure\StructureUi::getRealLogo($eCustomer['structure'], '6rem');

				$h .= '<a href="/commandes/professionnels/'.$eCustomer['structure']['id'].'" class="util-deck">';
					$h .= \main\DesignUi::getDeckHeadVisual($logo, encode($eCustomer['structure']['name']), implode('&nbsp;· ', $details), 'chevron-right');
				$h .= '</a>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Au téléphone, chaque rang ouvre sa commande. Qui vend en est le sujet, ou la date quand la liste n'a qu'un vendeur,
	 * nommé une fois en tête (décidé le 2026-12-27).
	 */
	public function getSales(\Collection $cSale, string $type, array $sellerTypes): string {

		if($cSale->empty()) {
			return \main\DesignUi::getBlockEmpty(s("Aucune commande"));
		}

		$hasSeveralSellers = $this->hasSeveralSellers($cSale, $type);

		$h = '<table class="util-table-stack util-table-stack-bands util-list-cards">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Numéro").'</th>';
					if($type === Customer::PRIVATE) {
						$h .= '<th>'.self::getSellerHeader($sellerTypes).'</th>';
					}
					$h .= '<th>'.s("Livraison").'</th>';
					$h .= '<th>'.s("Statut").'</th>';
					$h .= '<th class="text-center">'.s("Produits").'</th>';
					$h .= '<th class="text-end">'.s("Montant").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				if($type === Customer::PRIVATE and $hasSeveralSellers === FALSE) {
					$h .= $this->getSellerTitle($cSale->first()['structure'], columns: 6);
				}

				foreach($cSale as $eSale) {

					$url = self::url($eSale);

					if($eSale['isAmapMembership']) {
						$badge = s("Cotisation");
						$number = $badge;
					} else {
						$badge = $eSale['document'];
						$number = s("n° {number}", ['number' => $eSale['document']]);
					}

					$h .= '<tr'.($eSale['preparationStatus'] === Sale::CANCELED ? ' class="color-muted"' : '').'>';

						$h .= $this->getRowHead(
							$eSale['structure'], $type, $hasSeveralSellers, 'td-min-content text-center',
							'<a href="'.$url.'" class="btn btn-sm '.($eSale['deliveredAt'] === \Clock::date() ? 'btn-number' : 'btn-outline-number').' util-table-stack-table-only">'.$badge.'</a>',
							$number, self::getDeliveredAt($eSale)
						);

						if($eSale['isAmapMembership']) {
							$h .= '<td class="sale-item-status">'.self::getMembershipPayment($eSale).'</td>';
						} else {
							$h .= self::getStatusCell($eSale, 'td', 'sale-item-status', $eSale->getOwedForCustomer());
						}

						$h .= '<td class="text-center util-table-stack-table-only">'.$eSale['items'].'</td>';

						// Le glissé avant le montant, et le chevron dans sa cellule : au bureau, qui cache l'un et l'autre, le montant
						// reste la dernière cellule du rang, celle qui tient le retrait du bord
						if($type === Customer::PRIVATE) {
							$h .= $this->getSellerSwipe($eSale['structure']);
						}

						$h .= '<td class="sale-item-price text-end util-table-stack-action util-table-stack-action-text">';
							$h .= self::getTotal($eSale);
							$h .= ' <a href="'.$url.'" class="util-link-cover util-table-stack-card-only">'.\Asset::icon('chevron-right', ['class' => 'color-muted']).'<span class="util-icon-name">'.s("Voir la commande").'</span></a>';
						$h .= '</td>';

					$h .= '</tr>';

				}

			$h .= '</tbody>';

		$h .= '</table>';

		return $h;

	}

	// Un professionnel lit les commandes d'un seul producteur, que le titre de sa page nomme
	private function hasSeveralSellers(\Collection $c, string $type): bool {

		return (
			$type === Customer::PRIVATE and
			count(array_unique($c->getColumnCollection('structure')->getIds())) > 1
		);

	}

	private function getSellerTitle(\structure\Structure $eStructure, int $columns): string {
		return '<tr class="tr-title util-table-stack-card-only"><td colspan="'.$columns.'">'.\main\DesignUi::getVignette('span', $this->getSellerLogo($eStructure), '<span>'.encode($eStructure['name']).'</span>').'</td></tr>';
	}

	// Sans logo, le carré vide du bureau décalerait le nom au téléphone, où rien ne s'aligne sur lui
	private function getSellerLogo(\structure\Structure $eStructure, string $size = '2rem'): string {
		return \structure\StructureUi::getRealLogo($eStructure, $size, ($eStructure['logo'] === NULL) ? 'hide-sm-down' : '');
	}

	/**
	 * Les trois cellules qu'une commande et une facture ont en commun : le numéro, `$badge` au bureau et `$number` en texte au
	 * téléphone, qui vend, et la date. Sans vendeur au rang ni date, comme un avoir, le numéro en est le sujet.
	 */
	private function getRowHead(\structure\Structure $eStructure, string $type, bool $hasSeveralSellers, string $class, string $badge, string $number, string $date): string {

		// « n° 58 · 30/12/2026 » se lit d'un trait sous le vendeur : la cellule de la date porte alors le numéro
		if($hasSeveralSellers and $date !== '') {
			$h = '<td class="'.$class.' util-table-stack-table-only">'.$badge.'</td>';
		} else {
			$class .= ($hasSeveralSellers === FALSE and $date === '') ? ' util-list-subject' : ' util-table-stack-muted';
			$h = '<td class="'.$class.'">'.$badge.'<span class="util-table-stack-card-only">'.$number.'</span></td>';
		}

		if($type === Customer::PRIVATE) {
			$h .= '<td class="'.($hasSeveralSellers ? 'util-list-subject' : 'util-table-stack-table-only').'">';
				$h .= \main\DesignUi::getVignette('span', $this->getSellerLogo($eStructure), '<span>'.\structure\StructureUi::websiteLink($eStructure, class: 'util-table-row-name').'</span>');
			$h .= '</td>';
		}

		if($date === '') {
			$h .= '<td></td>';
		} else if($hasSeveralSellers) {
			$h .= '<td class="util-table-stack-muted" data-label="'.s("{number} ·", ['number' => $number]).'">'.$date.'</td>';
		} else {
			$h .= '<td class="util-list-subject">'.$date.'</td>';
		}

		return $h;

	}

	// Au téléphone, où le nom de qui vend n'est plus un lien, le glissé du rang mène à son site
	private function getSellerSwipe(\structure\Structure $eStructure): string {

		if($eStructure['url'] === NULL) {
			return '';
		}

		return \main\DesignUi::getListSwipe(\main\DesignUi::getListSwipeAction('shop', self::getSellerHeader([$eStructure['type']]), 'secondary', attr('href', $eStructure['url']).' target="_blank"'));

	}

	/**
	 * La cellule d'état d'une commande dans la liste que lit son client, sur www comme dans son espace de circuitscourts.fr.
	 * « Livré » ne se lit pas au téléphone quand la date de livraison est arrivée : la date le dit déjà. Une commande se
	 * marque livrée aussi avant sa date, ou sans date, et le mot se lit alors. Il en décide et non l'état en base, que
	 * partagent la place d'une formation, payée, et l'abonnement qu'un avoir corrige.
	 *
	 * Ce qui reste à régler, `$owed`, suit l'état et se lit à toutes les largeurs. Seul www le donne : l'espace de
	 * circuitscourts.fr tait le règlement d'une commande (décidé le 2026-10-25).
	 */
	public static function getStatusCell(Sale $eSale, string $tag, string $class, ?float $owed = NULL): string {

		$isToldByDate = (
			$eSale['deliveredAt'] !== NULL and
			$eSale['deliveredAt'] <= \Clock::date() and
			$eSale->isCreditNote() === FALSE and
			SaleUi::getPreparationStatusShown($eSale)[0] === SaleUi::p('preparationStatus')->values[Sale::DELIVERED]
		);

		// Annulé garde sa pastille au téléphone, où les autres états s'écrivent en texte
		$badgeClass = ($eSale['preparationStatus'] === Sale::CANCELED) ? '' : 'badge-text-sm-down';

		$status = self::getStatusForCustomer($eSale, $eSale['ePassStatus'], $badgeClass);

		if($owed !== NULL) {

			if($isToldByDate) {
				$status = '<span class="util-table-stack-table-only">'.$status.'</span>';
			}

			$status .= ' <span class="badge badge-warning badge-dot">'.s("Reste {value} à régler", self::getOwed($eSale, $owed)).'</span>';

			return '<'.$tag.' class="'.$class.'">'.$status.'</'.$tag.'>';

		}

		return '<'.$tag.' class="'.$class.($isToldByDate ? ' util-table-stack-table-only' : '').'">'.$status.'</'.$tag.'>';

	}

	// Ce qui reste à régler est TTC, et le dit à côté d'un montant hors taxes
	private static function getOwed(Sale $eSale, float $owed): string {

		$money = \util\TextUi::money($owed);

		return ($eSale['taxes'] === Sale::EXCLUDING and $eSale['hasVat']) ?
			$money.' '.SaleUi::getTaxes(Sale::INCLUDING) :
			$money;

	}

	/**
	 * L'état d'une commande que lit son client, sur www comme dans son espace de circuitscourts.fr : pour une souscription,
	 * celui de son abonnement (`\pass\PassLib::fillStatusBySales()`), que `$ePass` porte quand la structure est ouverte aux
	 * abonnements, et sinon celui de la vente. `$class` s'ajoute à la pastille de la vente, et jamais à celle d'un
	 * abonnement, la même partout où il se lit.
	 */
	public static function getStatusForCustomer(Sale $eSale, \pass\Pass $ePass, string $class = ''): string {

		if($ePass->notEmpty()) {
			return \pass\PassUi::getStatus($ePass);
		}

		return SaleUi::getPreparationStatusForCustomer($eSale, $class);

	}

	/**
	 * La souscription d'un abonnement est livrée le jour où elle est prise, date que lisent sa facture et sa
	 * comptabilité, alors qu'aucun panier n'est remis ce jour-là : le client n'y lit aucune date de livraison.
	 */
	public static function getDeliveredAt(Sale $eSale): string {

		// Un avoir ne se livre pas : sa date se lirait comme celle d'une livraison
		if($eSale->isPassSubscription() or $eSale->isCreditNote()) {
			return '';
		}

		if($eSale['preparationStatus'] === Sale::DELIVERED) {
			return \util\DateUi::numeric($eSale['deliveredAt']);
		} else if($eSale['deliveredAt'] !== NULL) {
			return \util\DateUi::numeric($eSale['deliveredAt']);
		} else {
			return s("Non planifiée");
		}

	}

	/**
	 * Au téléphone, toucher un rang télécharge la facture, et celle qui ne se télécharge pas encore n'ouvre rien.
	 */
	public function getInvoices(\Collection $cInvoice, string $type, array $sellerTypes): string {

		if($cInvoice->empty()) {
			return \main\DesignUi::getBlockEmpty(s("Aucune facture"));
		}

		$hasSeveralSellers = $this->hasSeveralSellers($cInvoice, $type);

		$h = '<table class="util-table-stack util-table-stack-bands util-list-cards">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Numéro").'</th>';
					if($type === Customer::PRIVATE) {
						$h .= '<th>'.self::getSellerHeader($sellerTypes).'</th>';
					}
					$h .= '<th>'.s("Date").'</th>';
					$h .= '<th class="text-end">'.s("Montant").'</th>';
					$h .= '<th></th>';
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= '<tbody>';

				if($type === Customer::PRIVATE and $hasSeveralSellers === FALSE) {
					$h .= $this->getSellerTitle($cInvoice->first()['structure'], columns: 5);
				}

				foreach($cInvoice as $eInvoice) {

					$number = InvoiceUi::getNumber($eInvoice);

					$h .= '<tr>';

						$h .= $this->getRowHead(
							$eInvoice['structure'], $type, $hasSeveralSellers, 'td-min-content',
							'<span class="badge badge-reference util-table-stack-table-only">'.$number.'</span>',
							$number, \util\DateUi::numeric($eInvoice['date'])
						);

						$h .= '<td class="text-end td-min-content util-table-stack-action util-table-stack-action-text">';
							$h .= SaleUi::getTotal($eInvoice, displayIncludingTaxes: FALSE);
							// Le client d'un producteur paie TTC, et l'écran étroit ne le redit pas ; HT s'y lit toujours
							if($eInvoice['taxes'] === Invoice::INCLUDING) {
								$h .= ' <span class="util-annotation util-table-stack-table-only">'.$eInvoice->getTaxes().'</span>';
							}
						$h .= '</td>';

						if($type === Customer::PRIVATE) {
							$h .= $this->getSellerSwipe($eInvoice['structure']);
						}

						$h .= '<td class="text-end util-table-stack-action">';

							if($eInvoice->acceptDownload()) {
								$download = 'href="'.InvoiceUi::customerDownloadUrl($eInvoice).'" data-ajax-download data-waiter';
								$h .= '<a '.$download.' class="btn btn-outline-primary util-table-stack-table-only">'.\Asset::icon('download').' '.s("Télécharger").'</a>';
								$h .= '<a '.$download.' class="util-link-cover util-table-stack-card-only">'.\Asset::icon('download').'<span class="util-icon-name">'.s("Télécharger").'</span></a>';
							}

						$h .= '</td>';

					$h .= '</tr>';

				}

			$h .= '</tbody>';

		$h .= '</table>';

		return $h;

	}

	public function getForPro(Customer $eCustomer, \Collection $cSale, \Collection $cInvoice): string {

		$h = '<div class="tabs tabs-h" id="order-pro" onrender="'.encode('Lime.Tab.restore(this, "order")').'">';

			$h .= '<div class="tabs-item">';
				$h .= \main\DesignUi::getTabItem('order', s("Ventes"), TRUE);
				$h .= \main\DesignUi::getTabItem('invoice', s("Factures"));
				$h .= \main\DesignUi::getTabItem('info', s("Coordonnées"));
			$h .= '</div>';

			$h .= '<div class="tab-panel selected" data-tab="order">';
				$h .= $this->getSales($cSale, Customer::PRO, []);
			$h .= '</div>';

			$h .= '<div class="tab-panel" data-tab="invoice">';
				$h .= $this->getInvoices($cInvoice, Customer::PRO, []);
			$h .= '</div>';

			$h .= '<div class="tab-panel" data-tab="info">';
				$h .= $this->getInfosForPro($eCustomer);
			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	protected function getInfosForPro(Customer $eCustomer): string {

		$h = '<h3>'.s("Facturation").'</h3>';

		$h .= '<div class="util-block stick-xs">';
			$h .= '<dl class="util-presentation util-presentation-1">';

				$h .= '<dt>'.s("Nom").'</dt>';
				$h .= '<dd>'.encode($eCustomer->getLegalName()).'</dd>';

				$h .= '<dt>'.s("Adresse").'</dt>';
				$h .= '<dd>'.($eCustomer->getInvoiceAddress('html') ?? '/').'</dd>';

				$h .= '<dt>'.s("E-mail").'</dt>';
				$h .= '<dd>'.encode($eCustomer['email'] ?? '/').'</dd>';

			$h .= '</dl>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * L'en-tête d'une commande. Celle qui souscrit un abonnement dit l'état de l'abonnement `$ePass`, que la page lit
	 * pour son client, et non celui de la vente, livrée à la souscription. La livraison d'un abonnement
	 * `$ePassDelivery` et l'avoir d'un abonnement `$ePassCredited` mènent à la souscription. Un avoir dit son montant
	 * sans signe, que son titre nomme déjà, et n'a pas d'état, puisqu'il ne se livre pas, sauf annulé. Le remboursement,
	 * qui peut rester à faire, se lit dans son règlement. `$own` dit que c'est le client qui lit, et non un membre de la
	 * structure (`Sale::canAccess()`), à qui l'abonnement ne parle pas comme au client.
	 */
	public function displaySale(Sale $eSale, bool $own, \pass\Pass $ePass = new \pass\Pass(), \pass\Delivery $ePassDelivery = new \pass\Delivery(), \pass\Pass $ePassCredited = new \pass\Pass()): string {

		$creditNote = $eSale->isCreditNote();

		$h = '';

		if($eSale['shop']->notEmpty()) {
			$h .= '<h3 class="mb-1">'.\shop\ShopUi::link($eSale['shop']).'</h3>';
		}

		$order = s("{order} du {date}", ['order' => OrderUi::getName($eSale), 'date' => \util\DateUi::numeric($eSale['createdAt'], \util\DateUi::DATE)]);

		// La souscription d'un abonnement porte le nom de son offre, que le client cherche, et garde son numéro dessous
		if($ePass->notEmpty()) {
			$h .= '<h2 class="mb-0">'.encode(OrderUi::getName($eSale, $ePass)).'</h2>';
			$h .= '<p class="util-annotation">'.$order.'</p>';
		} else {
			$h .= '<h2>'.$order.'</h2>';
		}

		$owed = $own ? $eSale->getOwedForCustomer() : NULL;

		$items = '';

		// Une seule somme se lit en grand, en tête : ce qui reste à régler quand le client doit encore, le montant sinon
		if($owed !== NULL) {
			$items .= \main\DesignUi::getRecordItem(s("Reste à régler"), '<span class="util-record-lead">'.self::getOwed($eSale, $owed).'</span>');
		}

		// Résilié, l'abonnement doit son prix moins l'avoir des livraisons retirées, comme le dit la tête de sa fiche
		// (`\pass\PaymentLib::fillSettledByPasses()`), et le prix passe en précision. Le libellé le dit : les articles
		// commandés, plus bas, gardent leur total d'avant la résiliation
		if(
			$ePass->notEmpty() and
			$ePass['canceledAt'] !== NULL and
			$ePass['credited'] and
			$ePass['due'] !== $eSale['priceIncludingVat']
		) {
			$items .= \main\DesignUi::getRecordItem(s("Montant après la résiliation"),
				'<span class="util-record-lead">'.\util\TextUi::money($ePass['due']).'</span>'.
				'<div class="util-annotation">'.s("{value} avant la résiliation", \util\TextUi::money($eSale['priceIncludingVat'])).'</div>'
			);
		} else {
			$items .= \main\DesignUi::getRecordItem(
				$creditNote ? s("Montant de l'avoir") : s("Montant"),
				$this->getRecordTotal($eSale, isLead: $owed === NULL)
			);
		}

		if($eSale['isAmapMembership']) {

			$items .= \main\DesignUi::getRecordItem(s("Règlement"), $this->getRecordPayment($eSale, self::getMembershipPayment($eSale)));

		} else {

			if($ePass->notEmpty()) {
				$items .= \main\DesignUi::getRecordItem(s("État de l'abonnement"), \pass\PassUi::getStatus($ePass).\pass\PassUi::getCustomerCanceled($ePass, $own));
			} else if(
				$creditNote === FALSE or
				$eSale['preparationStatus'] === Sale::CANCELED
			) {
				$items .= \main\DesignUi::getRecordItem(s("État de la commande"), SaleUi::getPreparationStatusForCustomer($eSale));
			}

			if($ePassDelivery->notEmpty()) {
				$items .= \pass\DeliveryUi::getCustomerPresentation($ePassDelivery);
			} else if($ePassCredited->notEmpty()) {
				$items .= \pass\PassUi::getCustomerOfferLine($ePassCredited);
			}

			// L'état que la page a pu décider à la place de celui de la vente (`SaleLib::fillPaymentStatusShown()`)
			$paymentStatusShown = $eSale['paymentStatusShown'] ?? NULL;

			// Une vente qui ne sera pas payée n'a pas de règlement à dire au client, ni l'abonnement dont la carte prendra
			// toutes les échéances : sa ligne attend encore le moyen d'avant la carte
			$hasPayment = (
				$eSale['cPayment']->notEmpty() and
				$eSale->getPaymentStatusShown() !== Sale::NEVER_PAID and
				(
					$ePass->empty() or
					$ePass->hasCard() === FALSE or
					($eSale->getPaymentStatusShown() ?? Sale::NOT_PAID) !== Sale::NOT_PAID
				)
			);

			// Les échéances d'un abonnement, sous la commande, disent ce qui reste à régler et quand. À la demande et en une
			// fois, il n'en a aucune avant sa première livraison, ni une fois résilié sans rien devoir
			$isPaymentShown = (
				$ePass->empty() or
				($ePass['cPayment']->empty() and $ePass['status'] !== \pass\Pass::CANCELED)
			);

			$eMethodAwaited = $eSale['eMethodAwaited'];

			// L'avoir d'un abonnement déduit de ce que doit la souscription n'a ni règlement ni remboursement : la ligne dit
			// où il est passé, et pour une part déjà rendue, ce que la structure a rendu
			if($paymentStatusShown === Sale::DEDUCTED) {
				$items .= \main\DesignUi::getRecordItem(s("Règlement"), $own ? s("Déduit de votre abonnement") : s("Déduit de l'abonnement du client"));
			} else if(($eSale['refundedShown'] ?? NULL) !== NULL) {
				$values = ['structure' => encode($eSale['structure']['name']), 'value' => \util\TextUi::money($eSale['refundedShown'])];
				$items .= \main\DesignUi::getRecordItem(s("Règlement"), $own ?
					s("{structure} vous a remboursé {value} et a déduit le reste de votre abonnement.", $values) :
					s("{structure} a remboursé {value} au client et a déduit le reste de son abonnement.", $values)
				);
			} else if(
				$ePass->notEmpty() and
				$ePass['offer']->isWallet() and
				$ePass['status'] === \pass\Pass::ACTIVE
			) {
				// La souscription d'un abonnement en cours réglé par la cagnotte dit ce que la cagnotte règle, puis ses
				// règlements notés. Terminé ou résilié, la cagnotte ne règle plus rien : il garde ses seuls règlements
				$items .= \pass\PassUi::getCustomerWallet($ePass, $hasPayment ?
					$this->getRecordPayment($eSale, self::getPaymentStatusBadge($eSale)) :
					'',
					$own
				);
			} else if($hasPayment or $paymentStatusShown !== NULL) {

				$isBadgeShown = (
					$isPaymentShown or
					($eSale->getPaymentStatusShown() ?? Sale::NOT_PAID) !== Sale::NOT_PAID
				);

				// La souscription d'un abonnement que ses avoirs soldent dit ce que la structure lit sur sa facture :
				// ce que le client a réglé, et ce que les avoirs déduisent
				$settled = ($paymentStatusShown === Sale::SETTLED) ? \payment\PaymentTransactionUi::getSettledDetail($eSale['settledShown']) : '';

				$items .= \main\DesignUi::getRecordItem(s("Mode de règlement"), $this->getRecordPayment($eSale, $isBadgeShown ? self::getPaymentStatusBadge($eSale) : '', $settled));

			} else if($eMethodAwaited->notEmpty()) {
				// Sans règlement, seule la zone de règlement sait nommer le moyen attendu, sous la forme d'un règlement noté non payé
				$items .= \main\DesignUi::getRecordItem(s("Mode de règlement"), \payment\PaymentTransactionUi::getPaymentBox($eSale, optimize: TRUE, manual: FALSE, methodAwaited: $eMethodAwaited));
			} else if(
				$ePass->notEmpty() and
				$ePass['paymentWay'] === \pass\Offer::DIRECT and
				$eSale->getPaymentStatusShown() !== Sale::NEVER_PAID
			) {
				// Un abonnement souscrit en boutique et réglé avec le producteur n'a pas de règlement avant le premier reçu
				$items .= \main\DesignUi::getRecordItem(s("Mode de règlement"), s("Direct avec le producteur").($isPaymentShown ? ' '.self::getPaymentStatusBadge($eSale) : ''));
			}

		}

		$paymentStatus = $eSale->isPaymentOnline() ? SaleUi::getPaymentStatusForCustomer($eSale) : '';

		if($paymentStatus !== '') {
			$items .= \main\DesignUi::getRecordItem(s("État du paiement"), $paymentStatus);
		}

		if(
			$eSale['shopDate']->notEmpty() and
			$eSale['shopDate']['deliveryDate'] !== NULL
		) {
			$items .= \main\DesignUi::getRecordItem(s("Livraison"), $eSale['preparationStatus'] === Sale::DELIVERED ?
				\util\DateUi::numeric($eSale['shopDate']['deliveryDate'], \util\DateUi::DATE) :
				s("Planifiée le {value}", \util\DateUi::numeric($eSale['shopDate']['deliveryDate'], \util\DateUi::DATE)));
		}

		if($eSale['eDistribution']->notEmpty()) {
			$items .= \main\DesignUi::getRecordItem(s("Distribution"), \amap\DistributionUi::getDayTitle($eSale['shopDate']['deliveryDate']));
		}

		$h .= \main\DesignUi::getRecord('<ul class="util-record-list">'.$items.'</ul>', fit: 'wide', class: 'mb-2');

		if(
			$eSale['hasVat'] and
			$eSale['items'] > 0 and
			$eSale['type'] === Sale::PRO
		) {

			$h .= '<ul class="util-summarize">';
				$h .= '<li>';
					$h .= '<h5>'.s("Montant HT").'</h5>';
					$h .= \util\TextUi::money($eSale['priceExcludingVat']);
				$h .= '</li>';
				$h .= '<li>';
					$h .= '<h5>'.s("TVA").'</h5>';
					$h .= \util\TextUi::money($eSale['vat']);
				$h .= '</li>';
				$h .= '<li>';
					$h .= '<h5>'.s("Montant TTC").'</h5>';
					$h .= \util\TextUi::money($eSale['priceIncludingVat']);
				$h .= '</li>';
			$h .= '</ul>';

		}

		if(
			$eSale['shop']->notEmpty() and
			$eSale['shopPoint']->notEmpty() and
			// Une souscription, livrée le jour où elle naît, garde son point pour les livraisons de l'abonnement en cours
			($eSale->isLocked() === FALSE or ($ePass->notEmpty() and $ePass['status'] === \pass\Pass::ACTIVE))
		) {
			$h .= $this->getPointBySale($eSale);
			$h .= '<br/>';
		}

		return $h;

	}

	// Le montant de la fiche, en grand quand aucune autre somme ne l'est, HT avec lui : au téléphone, une précision prend sa
	// ligne. Compris dans l'abonnement, il n'est pas une somme et garde le corps du texte
	private function getRecordTotal(Sale $eSale, bool $isLead): string {

		if($eSale->isPass()) {
			return self::getTotal($eSale);
		}

		if($eSale['price'] === NULL) {
			return '';
		}

		$total = \util\TextUi::money($eSale->isCreditNote() ? abs($eSale['price']) : $eSale['price']);

		if($eSale['taxes'] === Sale::EXCLUDING and $eSale['hasVat']) {
			$total .= ' '.$eSale->getTaxes();
		}

		return $isLead ? '<span class="util-record-lead">'.$total.'</span>' : $total;

	}

	/**
	 * Le règlement de la fiche, tenu ensemble : chaque moyen et ce qu'il a réglé, l'état `$badge` et sa date à la suite d'un
	 * moyen seul, sous eux quand il y en a plusieurs, puis la précision `$detail`. Une enveloppe garde ces lignes l'une
	 * sous l'autre, la fiche mettant en ligne les div posées à même la valeur.
	 */
	private function getRecordPayment(Sale $eSale, string $badge, string $detail = ''): string {

		$lines = \payment\PaymentTransactionUi::getPaymentMethodNames($eSale, withDeposit: FALSE);

		if($badge !== '') {

			if(count($lines) === 1) {
				$lines[0] .= ' '.$badge;
			} else {
				$lines[] = $badge;
			}

		}

		$h = '<div>';

			foreach($lines as $line) {
				$h .= '<div>'.$line.'</div>';
			}

			if($detail !== '') {
				$h .= '<div class="util-annotation">'.$detail.'</div>';
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * La boutique passe ici sa propre classe de bloc : ses thèmes redéfinissent
	 * shop-block et jamais les composants partagés de l'application, qu'ils
	 * n'ont pas à suivre (cf. l'en-tête de shop.css).
	 */
	public function getPointBySale(Sale $eSale, string $class = 'util-card') {

		$h = '';

		switch($eSale['shopPoint']['type']) {

			case \shop\Point::HOME :
				$h .= '<p>'.s("Vous avez choisi la livraison à domicile à l'adresse suivante :").'</p>';
				$h .= '<div class="'.$class.'" style="max-width: 30rem">';
					$h .= '<dl class="util-presentation util-presentation-1">';
						$h .= '<dt>'.s("Nom").'</dt>';
						$h .= '<dd>'.encode($eSale['customer']->getName()).'</dd>';
						$h .= '<dt>'.s("Adresse").'</dt>';
						$h .= '<dd style="line-height: 1.2">'.$eSale->getDeliveryAddress('html', $eSale['structure']).'</dd>';
						if($eSale['customer']['phone'] !== NULL) {
							$h .= '<dt>'.s("Téléphone").'</dt>';
							$h .= '<dd>'.encode($eSale['customer']['phone']).'</dd>';
						}
					$h .= '</dl>';
				$h .= '</div>';
				break;

			case \shop\Point::PLACE :
				$h .= '<p>'.s("Votre commande sera à retirer au point de retrait suivant :").'</p>';
				$h .= '<div class="'.$class.'" style="max-width: 30rem">';
					$h .= new \shop\PointUi()->getPoint('read', $eSale['structure'], $eSale['shop'], $eSale['shopPoint']);
				$h .= '</div>';
				break;

		}

		return $h;

	}

	public function getItemsBySale(Sale $eSale, \Collection $cItem, bool $withApproximate = FALSE, \Collection $cSubscription = new \Collection()) {

		\Asset::css('selling', 'item.css');

		$withPackaging = $cItem->reduce(fn($eItem, $n) => $n + (int)($eItem['packaging'] !== NULL), 0);
		$columns = 0;

		// Le montant d'une livraison d'abonnement est compris dans la souscription (`getTotal()`) : aucun prix ne le
		// contredit, et les deux colonnes restent, vides, parce que la composition d'un produit s'aligne sur leur nombre
		$withPrice = ($eSale->isPass() === FALSE);

		$withVat = ($eSale['hasVat'] and $eSale['type'] === Customer::PRO);

		// Au téléphone, la commande se lit en liste : le taux que partagent tous les articles se lit une fois, en tête, avec HT
		// ou TTC, et chaque article ne porte le sien que lorsqu'ils diffèrent. Sans montant ni taux commun, elle n'a pas de tête
		$vatRates = $withVat ? array_unique($cItem->getColumn('vatRate')) : [];
		$withVatRate = (count($vatRates) > 1);
		$withHead = ($withVat and ($withPrice or count($vatRates) === 1));

		$h = '<table class="table-unstyled util-table-stack util-list-cards'.($withHead ? ' util-table-stack-headed' : '').' order-items">';

			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th class="util-table-stack-table-only"></th>';

					$columns++;
					$h .= '<th class="util-table-stack-table-only">'.ItemUi::p('name')->label.'</th>';

					$columns++;
					$h .= '<th class="util-table-stack-table-only"></th>';

					if($withPackaging) {
						$columns++;
						$h .= '<th class="text-end util-table-stack-table-only">'.s("Colisage").'</th>';
					}

					$columns += 3;
					$h .= '<th class="text-end util-table-stack-table-only">'.s("Quantité").'</th>';
					$h .= '<th class="text-end util-table-stack-table-only">';
						if($withPrice) {
							$h .= ItemUi::p('unitPrice')->label;
						}
					$h .= '</th>';
					$h .= '<th class="text-end'.($withPrice ? '' : ' util-table-stack-table-only').'">';
						if($withPrice) {
							$h .= ItemUi::p('price')->label;
							if($withVat) {
								$h .= '<span class="util-table-stack-card-only"> '.$eSale->getTaxes().'</span>';
							}
						}
					$h .= '</th>';

					if($withVat) {
						$columns++;
						$h .= '<th class="item-item-vat text-center util-table-stack-headed-subject">';
							if(count($vatRates) === 1) {
								$h .= s("TVA").'<span class="util-table-stack-card-only"> '.s('{value} %', \util\TextUi::number(array_first($vatRates), NULL)).'</span>';
							} else {
								$h .= '<span class="util-table-stack-table-only">'.s("TVA").'</span>';
							}
						$h .= '</th>';
					}
				$h .= '</tr>';
			$h .= '</thead>';

			$h .= $this->getItemsBody($eSale, $cItem, $columns, $withPackaging, $withApproximate, $withPrice, $withVat, $withVatRate, $cSubscription);

			if($withPrice) {

				$h .= '<tbody>';

					if(
						($eSale['discountPercent'] > 0 or
						$eSale['discountValue'] > 0 or
						$eSale->hasCreditNoteDiscount()) and
						$eSale['price'] !== NULL
					) {

						$h .= $this->getItemTotal($withVat, $withPackaging, s("Total avant remise"), \util\TextUi::money($eSale['priceInitial']));

						if($eSale->hasCreditNoteDiscount()) {
							$h .= $this->getItemTotal($withVat, $withPackaging, s("Remise"), \util\TextUi::money(-1 * $eSale->getDiscountPercentValue()));
						} else if($eSale['discountPercent'] > 0) {
							$discountAmount = -1 * $eSale->getDiscountPercentValue();
							$h .= $this->getItemTotal($withVat, $withPackaging, s("Remise <i>- {value} %</i>", $eSale['discountPercent']), \util\TextUi::money($discountAmount));
						}

						if($eSale['discountValue'] > 0) {
							$h .= $this->getItemTotal($withVat, $withPackaging, s("Remise"), \util\TextUi::money(-1 * $eSale['discountValue']));
						}
					}

					$h .= $this->getItemTotal($withVat, $withPackaging, s("Total"), \util\TextUi::money($eSale['price'] ?? 0.0));

				$h .= '</tbody>';

			}

		$h .= '</table>';

		return $h;

	}

	protected function getItemTotal(bool $withVat, bool $withPackaging, string $label, string $value): string {

		$h = '<tr class="order-summary-total">';

		$h .= '<td></td>';
			$h .= '<td class="item-item-name util-list-subject">';
				$h .= '<b>'.$label.'</b>';
			$h .= '</td>';

			if($withPackaging) {
				$h .= '<td></td>';
			}

			$h .= '<td colspan="3"></td>';

			$h .= '<td class="item-item-price text-end util-table-stack-action util-table-stack-action-text">';
				$h .= $value;
			$h .= '</td>';

			if($withVat) {
				$h .= '<td class="item-item-vat text-center"></td>';
			}

		$h .= '</tr>';

		return $h;

	}

	/**
	 * Une quantité et son unité. « u. », l'unité du référentiel, ne dit rien que le nombre ne dise déjà : la liste du
	 * téléphone la tait. Celle qu'un producteur abrège lui-même en « u. » (« x 230 g ») garde son sigle.
	 */
	protected function getItemQuantity(?float $number, \product\Unit $eUnit): string {

		if($this->isUnitImplied($eUnit) === FALSE) {
			return ItemUi::getQuantity($number, $eUnit);
		}

		return ItemUi::getQuantity($number, new \product\Unit()).'<span class="util-table-stack-table-only">'.\util\TextUi::nonBreaking(' '.\product\UnitUi::getSingular($eUnit, short: TRUE)).'</span>';

	}

	protected function isUnitImplied(\product\Unit $eUnit): bool {
		return (
			$eUnit->notEmpty() and
			$eUnit['fqn'] === 'unit'
		);
	}

	protected function getItemsBody(Sale $eSale, \Collection $cItem, int $columns, bool $withPackaging, bool $withApproximate, bool $withPrice, bool $withVat, bool $withVatRate, \Collection $cSubscription): string {

		$h = '';

		foreach($cItem as $position => $eItem) {

			$description = [];

			if($eItem['organic'] !== Item::NO) {
				$description[] = \product\ProductUi::getOrganicLogo($eItem['organic'], '1.5rem');
			}

			// « En conversion » est un texte, que le téléphone range avec les autres mentions, et non un logo à côté du nom
			$isConversion = ($eItem['organic'] === Item::CONVERSION);

			// Les frais de livraison n'ont ni quantité ni prix unitaire
			$isShipping = (
				$eItem['product']->notEmpty() and
				$eItem['product']['profile'] === \product\Product::SHIPPING
			);

			$h .= '<tbody>';

				$h .= '<tr class="util-table-stack-lead order-items-article'.($isShipping ? ' order-items-shipping' : '').'">';

					$h .= '<td class="item-item-vignette">';
						if($eItem['product']->notEmpty()) {
							$h .= \product\ProductUi::getVignette($eItem['product'], '2rem', public: TRUE);
						}
					$h .= '</td>';

					$h .= '<td class="item-item-name util-list-subject">';
						$h .= encode($eItem['name']);
						// La marque de la vente, sous le nom : à côté, elle élargirait la désignation au téléphone
						if($eItem['customized'] and $eItem['composition']->notEmpty()) {
							$h .= '<div><span class="badge badge-outline">'.s("Personnalisé").'</span></div>';
						}
						if(
							$eItem['subscription']->notEmpty() and
							$cSubscription->offsetExists($eItem['subscription']['id'])
						) {
							$eSubscription = $cSubscription[$eItem['subscription']['id']];
							$url = \amap\SubscriptionUi::urlSubscription($eSubscription['contract']['producer']['amap'], $eSubscription);
							// Au téléphone, le nom d'un contrat est un lien sous celui de l'article, qui passe à la ligne : la marque du
							// bureau ne se coupe pas, et un contrat au nom long sortirait de l'écran.
							$h .= '<span class="hide-sm-down"> '.ItemUi::getSubscription($eSubscription, $url).'</span>';
							$h .= '<div class="hide-md-up util-annotation"><a href="'.$url.'">'.encode($eSubscription['contract']['name']).'</a></div>';
						}
					$h .= '</td>';
					$h .= '<td class="item-item-organic'.($isConversion ? ' order-items-conversion' : ' util-table-stack-action util-table-stack-action-text').'">';
						if($isConversion) {
							$h .= '<span class="util-table-stack-card-only">· </span>';
						}
						$h .= implode('  ', $description);
					$h .= '</td>';

					if($withPackaging) {

						$h .= '<td class="item-item-packaging text-end">';
							if($eItem['packaging']) {
								$h .= '<span class="util-table-stack-card-only">· '.s("colis de").' </span>';
								$h .= $this->getItemQuantity($eItem['packaging'], $eItem['unit']);
							}
						$h .= '</td>';

					}

					$h .= '<td class="item-item-number text-end">';

						if($isShipping === FALSE) {
							if($eItem['packaging']) {
								$h .= $this->getItemQuantity($eItem['number'] * $eItem['packaging'], $eItem['unit']);
							} else {
								$h .= $this->getItemQuantity($eItem['number'], $eItem['unit']);
							}
						}
					$h .= '</td>';

					$h .= '<td class="item-item-unit-price text-end">';

						if(
							$withPrice and
							$isShipping === FALSE
						) {

							if($eItem['unit']) {
								$unit = '<span class="util-annotation'.($this->isUnitImplied($eItem['unit']) ? ' util-table-stack-table-only' : '').'">'.\product\UnitUi::getBy($eItem['unit'], short: TRUE).'</span>';
							} else {
								$unit = '';
							}
							if($withVat) {
								$unit = '<span class="util-table-stack-table-only">'.$eSale->getTaxes().' </span>'.$unit;
							}
							$h .= '<span class="util-table-stack-card-only">× </span>';
							if($eItem['unitPriceInitial'] !== NULL) {
								$h .= new \product\PriceUi()->priceWithoutDiscount($eItem['unitPriceInitial'], unit: '<span class="util-table-stack-table-only">'.$unit.'</span>');
							}
							$h .= \util\TextUi::money($eItem['unitPrice']);
							$h .= ' '.$unit;

						}

					$h .= '</td>';

					$h .= '<td class="item-item-price text-end util-table-stack-action util-table-stack-action-text">';
						if($withPrice) {
							if(
								$withApproximate and
								$eItem['unit']->notEmpty() and
								$eItem['unit']['approximate']
							) {
								$h .= s("environ").' ';
							}
							$h .= \util\TextUi::money($eItem['price']);
							if($withVat) {
								$h .= '<span class="util-table-stack-table-only"> '.$eSale->getTaxes().'</span>';
							}
						}
					$h .= '</td>';

					if($withVat) {

						$h .= '<td class="item-item-vat text-center'.($withVatRate ? '' : ' util-table-stack-table-only').'">';
							$h .= '<span class="util-table-stack-card-only">'.($isShipping ? '' : '· ').s("TVA").' </span>';
							$h .= s('{value} %', \util\TextUi::number($eItem['vatRate'], NULL));
						$h .= '</td>';

					}

				$h .= '</tr>';

				$h .= new ItemUi()->getComposition($eSale, $eItem, $columns, 2 + (int)$withPackaging);

			$h .= '</tbody>';

		}

		return $h;

	}

	/**
	 * Le règlement d'une cotisation, qui n'a ni préparation ni livraison à suivre, sauf quand elle est
	 * annulée avec son adhésion. Une vente sans règlement enregistré n'a pas d'état de paiement, et pour
	 * l'adhérent elle reste à payer, comme le bureau la compte (`amap\MembershipLib::whereDue()`).
	 */
	private static function getMembershipPayment(Sale $eSale): string {

		if($eSale['preparationStatus'] === Sale::CANCELED) {
			return SaleUi::getPreparationStatusForCustomer($eSale);
		}

		if($eSale['paymentStatus'] === NULL) {
			return \payment\PaymentTransactionUi::getPaymentStatusBadge(new Sale(['paymentStatus' => Sale::NOT_PAID, 'paidAt' => NULL]));
		}

		return \payment\PaymentTransactionUi::getPaymentStatusBadge($eSale);

	}

	/**
	 * Un particulier qui adhère à une AMAP lit sa cotisation parmi ses commandes et ses factures, vendue
	 * par l'AMAP et non par un producteur : la colonne nomme qui vend selon les types des structures
	 * des lignes, que la page relève. Un professionnel n'achète qu'à des producteurs et n'a pas cette
	 * colonne.
	 */
	public static function getSellerHeader(array $sellerTypes): string {

		if(in_array(\structure\Structure::AMAP, $sellerTypes, TRUE) === FALSE) {
			return s("Producteur");
		}

		return (count($sellerTypes) > 1) ?
			s("Producteur ou AMAP") :
			s("AMAP");

	}

	/**
	 * L'état de règlement que lit le client, daté par la pièce qui se règle. Sans état, elle reste à payer. La finale d'un
	 * abonnement que ses avoirs soldent, « Soldée » chez la structure, lui dit qu'il n'a rien à régler, sans date : le
	 * jour où elle l'est devenue ne lui apprend rien.
	 */
	private static function getPaymentStatusBadge(Sale $eSale): string {

		// L'état se lit avec le moyen : au téléphone, il s'écrit en texte sous lui, et non en pastille
		$class = 'badge-text-sm-down';

		$paymentStatus = $eSale->getPaymentStatusShown() ?? Sale::NOT_PAID;

		if($paymentStatus === Sale::SETTLED) {
			return \payment\PaymentTransactionUi::getPaymentStatusBadgeLabel(Sale::SETTLED, s("Rien à régler"), $class);
		}

		return \payment\PaymentTransactionUi::getPaymentStatusBadge($eSale->getPaymentDocument(), paymentStatus: $paymentStatus, class: $class);

	}

	/**
	 * La vente d'une livraison d'abonnement est réglée par la souscription : son montant seul ferait lire au client une
	 * somme de plus à régler, et additionné à la souscription dans son historique, un abonnement payé deux fois.
	 */
	public static function getTotal(Sale $eSale, bool $absolute = FALSE): string {

		return $eSale->isPass() ?
			s("Compris dans l'abonnement") :
			SaleUi::getTotal($eSale, displayIncludingTaxes: FALSE, absolute: $absolute);

	}

	/**
	 * Le nom d'une commande pour son client, en texte : la page l'encode. `$ePass`, l'abonnement que la commande
	 * souscrit, lui donne le nom de son offre.
	 */
	public static function getName(Sale $eSale, \pass\Pass $ePass = new \pass\Pass()): string {

		$eSale->expects(['id', 'isAmapMembership', 'priceExcludingVat']);

		if($eSale['isAmapMembership']) {
			return s("Cotisation");
		}

		if($ePass->notEmpty()) {
			return s("Abonnement {value}", $ePass['offer']['name']);
		}

		return $eSale->isCreditNote() ?
			s("Avoir #{value}", $eSale['document']) :
			s("Commande #{value}", $eSale['document']);

	}

}
?>
