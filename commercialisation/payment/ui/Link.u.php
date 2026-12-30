<?php
namespace payment;

class LinkUi {

	// `$isNarrow` tient les liens sur une colonne, là où deux n'ont pas la place
	public static function getList(\selling\Sale|\selling\Invoice $eElement, bool $isNarrow = FALSE): string {

		if($eElement['cLink']->empty()) {
			return '';
		}

		$h = '<h3>';
			$h .= s("Liens de paiement").'  '.\main\DesignUi::getCounter($eElement['cLink']->count());
		$h .= '</h3>';
		$h .= new LinkUi()->showExistingLinks($eElement['cLink'], $isNarrow);

		return $h;

	}

	public static function sentLinkToClient(Link $eLink): array {

		if($eLink['source'] === Link::SALE) {

			$eElement = $eLink['sale'];
			$name = \selling\SaleUi::getName($eElement);

		} else if($eLink['source'] === Link::INVOICE) {

			$eElement = $eLink['invoice'];
			$name = \selling\InvoiceUi::getName($eElement);

		}

		$eStructure = $eElement['structure'];

		$arguments = [
			'structureName' => encode($eStructure['name']),
			'amount' => \util\TextUi::money($eLink['amountIncludingVat']),
			'name' => $name,
			'url' => $eLink['url'],
		];

		$title = s("{value} vous envoie un lien pour régler votre commande", $eStructure['name']);

		$before = s("Bonjour,")."\n\n".s("{structureName} vous envoie un lien pour régler votre commande.", $arguments);
		$after = s("Merci et à bientôt,")."\n".$arguments['structureName'];

		$items = [
			[s("Référence"), $arguments['name']],
			[s("Montant"), $arguments['amount']],
		];

		$text = \main\MailStructureUi::toText($before)."\n\n";
		$text .= \main\MailStructureUi::getItemsText($items)."\n";
		$text .= s("Lien de paiement :")."\n".$arguments['url']."\n\n";
		$text .= \main\MailStructureUi::toText($after);

		$rows = \main\MailStructureUi::getText(nl2br($before));
		$rows .= \main\MailStructureUi::getItems($items);
		$rows .= \main\MailStructureUi::getAction(s("Régler ma commande"), $eLink['url']);
		$rows .= \main\MailStructureUi::getText(nl2br($after));

		return \main\MailStructureUi::formatRows($eStructure, $title, $text, $rows);

	}

	public static function getPaymentReceivedEmail(Link $eLink): array {

		if($eLink['source'] === Link::SALE) {

			$eElement = $eLink['sale'];
			$name = \selling\SaleUi::getName($eElement);
			$url = \Lime::getUrl().'/vente/'.$eElement['id'];
			$label = s("Voir la vente");

		} else if($eLink['source'] === Link::INVOICE) {

			$eElement = $eLink['invoice'];
			$name = \selling\InvoiceUi::getName($eElement);
			$url = \Lime::getUrl().'/ferme/'.$eLink['structure']['id'].'/factures/?name='.$eElement['number'];
			$label = s("Voir la facture");

		}

		$content = '<p>'.s("Bonjour,").'</p>';
		$content .= '<p>'.s("Un règlement a été effectué depuis un lien de paiement {partner}.", ['partner' => self::p('partner')->values[$eLink['partner']]]).'</p>';

		return \main\MailSoftwareUi::format(
			s("Paiement de {value} depuis un lien de paiement", $eElement['customer']->getName()),
			$content,
			facts: [
				s("Référence") => encode($name),
				s("Client") => encode($eElement['customer']->getName()),
				s("Montant payé") => \util\TextUi::money($eLink['amountIncludingVat']),
			],
			buttonLabel: $label,
			buttonUrl: $url,
			footer: FALSE
		);

	}

	public static function getPaymentConfirmationEmail(Link $eLink): array {

		if($eLink['source'] === Link::SALE) {

			$eElement = $eLink['sale'];
			$reference = s("commande {value}", $eElement['document']);
			$item = [s("Commande"), s("n°{id}", ['id' => $eElement['document']])];

		} else if($eLink['source'] === Link::INVOICE) {

			$eElement = $eLink['invoice'];
			$reference = s("facture {value}", $eElement['number']);
			$item = [s("Facture"), encode($eElement['number'])];

		}

		$title = s("Confirmation de paiement pour la {value}", $reference);

		$before = s("Bonjour,")."\n\n".s("Nous vous confirmons que votre paiement a bien été enregistré.");

		$items = [
			$item,
			[s("Montant réglé"), \util\TextUi::money($eLink['amountIncludingVat'])],
		];

		$after = s("Merci et à bientôt,")."\n".encode($eElement['structure']['name']);

		return \main\MailStructureUi::formatRows(
			$eElement['structure'],
			$title,
			self::getConfirmationText($before, $items, $after),
			\main\MailStructureUi::getText(nl2br($before)).\main\MailStructureUi::getItems($items).\main\MailStructureUi::getText(nl2br($after))
		);

	}

	protected static function getConfirmationText(string $before, array $items, string $after): string {

		return \main\MailStructureUi::toText($before)."\n\n"
			.\main\MailStructureUi::getItemsText($items)."\n"
			.\main\MailStructureUi::toText($after);

	}

	public static function getWalletRefillEmail(Link $eLink): array {

		$content = '<p>'.s("Bonjour,").'</p>';
		$content .= '<p>'.s("Une cagnotte a été créditée par carte bancaire avec {partner}.", ['partner' => self::p('partner')->values[$eLink['partner']]]).'</p>';

		return \main\MailSoftwareUi::format(
			s("Cagnotte créditée par {value}", $eLink['customer']->getName()),
			$content,
			facts: [
				s("Client") => encode($eLink['customer']->getName()),
				s("Montant payé") => \util\TextUi::money($eLink['amountIncludingVat']),
			],
			footer: FALSE
		);

	}

	public static function getWalletSecondRefillEmail(Link $eLink, bool $isDebitAutomatic): array {

		$partner = self::p('partner')->values[$eLink['partner']];

		$content = '<p>'.s("Bonjour,").'</p>';
		$content .= '<p>'.s("Votre client a payé deux fois la même recharge de cagnotte par carte bancaire avec {partner}. Les deux paiements ont été crédités sur sa cagnotte.", ['partner' => $partner]).'</p>';

		if($isDebitAutomatic) {
			$content .= '<p>'.s("Si votre client ne voulait payer qu'une fois, remboursez un des deux paiements depuis votre compte {partner}. La cagnotte de votre client sera débitée du même montant dans l'heure qui suit le remboursement.", ['partner' => $partner]).'</p>';
		} else {
			$content .= '<p>'.s("Si votre client ne voulait payer qu'une fois, remboursez un des deux paiements depuis votre compte {partner}. Débitez ensuite la cagnotte de votre client du même montant, en choisissant « {operation} ». Le remboursement seul ne la débite pas.", ['partner' => $partner, 'operation' => WalletUi::getText(Wallet::OUT_PAYMENT)]).'</p>';
		}

		return \main\MailSoftwareUi::format(
			s("Recharge de cagnotte payée deux fois par {value}", $eLink['customer']->getName()),
			$content,
			facts: [
				s("Client") => encode($eLink['customer']->getName()),
				s("Montant de chaque paiement") => \util\TextUi::money($eLink['amountIncludingVat']),
			],
			buttonLabel: s("Voir la cagnotte"),
			buttonUrl: \Lime::getUrl().\selling\CustomerUi::url($eLink['customer']).'?tab=wallet',
			footer: FALSE
		);

	}

	public static function getWalletRefillConfirmationEmail(Link $eLink): array {

		$title = s("Confirmation de paiement par carte bancaire");

		$before = s("Bonjour,")."\n\n".s("Nous vous confirmons que votre cagnotte a bien été créditée.");

		$items = [
			[s("Montant réglé"), \util\TextUi::money($eLink['amountIncludingVat'])],
		];

		$after = s("Merci et à bientôt,")."\n".encode($eLink['customer']['structure']['name']);

		return \main\MailStructureUi::formatRows(
			$eLink['customer']['structure'],
			$title,
			self::getConfirmationText($before, $items, $after),
			\main\MailStructureUi::getText(nl2br($before)).\main\MailStructureUi::getItems($items).\main\MailStructureUi::getText(nl2br($after))
		);

	}

	/**
	 * Le retour sur un lien qui n'est pas payé (`/paiement`) : l'attente de l'avis du prestataire. L'adresse s'ouvre à
	 * qui la tient, payé ou non : ni l'objet du lien, ni son montant, ni la structure ne s'y lisent.
	 */
	public function getUnpaid(Link $eLink): string {

		$h = '<div class="util-page-public util-stack mt-4">';

			$h .= $this->getPending(
				$eLink,
				s("Votre paiement n'est pas encore confirmé"),
				s("La confirmation peut prendre quelques minutes. Ne retentez pas un paiement pour le moment."),
				s("Actualisez la page dans quelques minutes et ne retentez pas un paiement pour le moment. Si votre paiement n'est toujours pas confirmé, contactez votre vendeur.")
			);

		$h .= '</div>';

		return $h;

	}

	/**
	 * L'attente de l'avis du prestataire : l'état se relit (`urlStatus`, `PaymentLink.watch()`) jusqu'à ce que l'attente
	 * finisse, puis la page se recharge. Passé le délai, elle montre `$late` à la place de `$waiting` et relit l'état une dernière fois.
	 */
	public function getPending(Link $eLink, string $title, string $waiting, string $late): string {

		$eLink->expects(['urlPublic', 'urlStatus']);

		\Asset::js('payment', 'link.js');

		$h = '<div class="text-center" onrender="PaymentLink.watch(this)" data-url="'.encode($eLink['urlStatus']).'">';
			$h .= '<h2>'.\Asset::icon('hourglass-split').' '.$title.'</h2>';
			$h .= '<p data-watch="waiting">'.$waiting.'</p>';
			$h .= '<div data-watch="late" hidden>';
				$h .= '<p>'.$late.'</p>';
				$h .= '<a href="'.encode($eLink['urlPublic']).'" class="btn btn-outline-primary">'.s("Actualiser la page").'</a>';
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	// `$origin`, `pass` depuis la fiche d'un abonnement, où le lien créé ramène
	public function create(\selling\Invoice|\selling\Sale $eElement, \Collection $cLink, array $partners, bool $sumupReconnect, bool $sumupLinkPayable, ?string $origin = NULL): \Panel {

		if($eElement instanceof \selling\Invoice) {
			$source = Link::INVOICE;
		} else if($eElement instanceof \selling\Sale) {
			$source = Link::SALE;
		} else {
			throw new \UnsupportedException();
		}

		if(
			$eElement instanceof \selling\Sale and
			$eElement['shop']->notEmpty() and
			$eElement->isPassSubscription() === FALSE
		) {

			$h = '<div class="util-block-info">';
				$h .= '<h3>'.s("Il n'est pas possible de créer de lien de paiement pour les ventes des boutiques en ligne").'</h3>';
				$h .= '<p>'.s("Dissociez d'abord la vente de la boutique pour pouvoir créer un lien de paiement.").'</p>';
			$h .= '</div>';

		} else if($partners === []) {

			$h = '<div class="util-block-info">';
				$h .= '<p>'.self::getSumupReconnectText($eElement['structure']).'</p>';
				if($eElement['structure']->canManage()) {
					$h .= PartnerUi::getConnectButton($eElement['structure'], Link::SUMUP, s("Reconnecter mon compte SumUp"));
				}
			$h .= '</div>';

		} else {

			$form = new \util\FormUi();

			$h = $form->openAjax('/payment/link:doCreate');

			if($origin !== NULL) {
				$h .= $form->hidden('origin', $origin);
			}

			$h .= new LinkUi()->showExistingLinks($cLink);

			if($cLink->notEmpty()) {
				$h .= '<h3 class="mt-2">'.s("Créer un autre lien de paiement").'</h3>';
			}

			// Le reste se lit dans le montant de la pièce quand rien n'est réglé, sauf si le champ ne propose qu'une échéance
			if(
				$eElement['remaining'] > 0 and
				(
					$eElement['remaining'] < $eElement['priceIncludingVat'] or
					$eElement['linkAmount'] < $eElement['remaining']
				)
			) {
				$remaining = PaymentTransactionUi::getRemaining($eElement, $eElement['remaining']);
			} else {
				$remaining = '';
			}

			if($eElement instanceof \selling\Invoice) {

				$h .= $form->group(
					s("Facture"),
					\selling\InvoiceUi::link($eElement)
				);

				if($eElement['priceIncludingVat'] !== NULL) {
					$h .= $form->group(
						s("Montant de la facture"),
						\util\TextUi::money($eElement['priceIncludingVat']).$remaining
					);
				}

			} else if($eElement instanceof \selling\Sale) {

				$isSubscription = $eElement->isPassSubscription();

				$h .= $form->group(
					$isSubscription ? s("Abonnement") : s("Vente"),
					\selling\SaleUi::link($eElement)
				);

				if($eElement['priceIncludingVat'] !== NULL) {
					$h .= $form->group(
						$isSubscription ? s("Montant de l'abonnement") : s("Montant de la vente"),
						\util\TextUi::money($eElement['priceIncludingVat']).$remaining
					);
				}

			}

			$h .= $form->hidden('structure', $eElement['structure']['id']);
			$h .= $form->hidden('customer', $eElement['customer']['id']);
			$h .= $form->hidden('source', $source);
			if($eElement instanceof \selling\Invoice) {
				$h .= $form->hidden('invoice', $eElement['id']);
			} else if($eElement instanceof \selling\Sale) {
				$h .= $form->hidden('sale', $eElement['id']);
			}

			// Un compte SumUp sans le droit de paiement reste proposé à côté de Stripe, pour qu'on voie ce qui manque
			if(
				count($partners) > 1 or
				$sumupReconnect
			) {
				$h .= $form->dynamicGroup(new Link(), 'partner*', function(\PropertyDescriber $d) use($partners, $sumupLinkPayable, $eElement) {
					$d->required = TRUE;
					$d->values = [
						Link::STRIPE => self::getPartner(Link::STRIPE),
						$sumupLinkPayable ?
							[
								'value' => Link::SUMUP,
								'label' => self::getPartner(Link::SUMUP)
							] :
							[
								'value' => Link::SUMUP,
								'label' => self::getPartner(Link::SUMUP).\util\FormUi::info(self::getSumupReconnect($eElement['structure'])),
								'attributes' => ['disabled' => 'disabled']
							]
					];
					$d->default = $partners[0];
				});
			} else {
				$h .= $form->hidden('partner', $partners[0]);
			}

			$h .= $form->dynamicGroups(new Link(), ['validUntil*', 'amountIncludingVat*'], ['validUntil*' => function($d) use($form, $eElement) {
				$d->default = date('Y-m-d', \Clock::shift('now + 5 days'));
				$d->attributes = ['min' => date('Y-m-d', \Clock::shift('now + 1 day'))];
			},'amountIncludingVat*' => function($d) use($form, $eElement) {
				$d->default = $eElement['linkAmount'];
			}]);

			$h .= $form->group(
				content: $form->submit(s("Créer le lien de paiement"), ['data-waiter' => s("Création en cours")])
			);

			$h .= $form->close();

		}

		// Sans prestataire utilisable, le panneau ne s'ouvre que pour reconnecter SumUp (Sale::acceptDisplayPaymentLink())
		if($partners === []) {
			$title = s("Créer un lien de paiement par carte bancaire en ligne avec {partner}", ['partner' => self::getPartner(Link::SUMUP)]);
		} else if(
			count($partners) === 1 and
			$sumupReconnect === FALSE
		) {
			$title = s("Créer un lien de paiement par carte bancaire en ligne avec {partner}", ['partner' => self::getPartner($partners[0])]);
		} else {
			$title = s("Créer un lien de paiement par carte bancaire en ligne");
		}

		return new \Panel(
			id: 'panel-'.$source.'-update',
			title: $title,
			body: $h
		);

	}

	// Seul qui gère la structure reconnecte le compte (`PartnerUi::getConnectButton()`), l'autre lecteur lit l'état
	private static function getSumupReconnectText(\structure\Structure $eStructure): string {

		return $eStructure->canManage()
			? s("Reconnectez votre compte SumUp pour créer des liens de paiement.")
			: s("Le compte SumUp de la structure est à reconnecter pour créer des liens de paiement.");

	}

	private static function getSumupReconnect(\structure\Structure $eStructure): string {

		$reconnect = self::getSumupReconnectText($eStructure);

		if($eStructure->canManage()) {
			$reconnect .= ' '.PartnerUi::getConnectButton($eStructure, Link::SUMUP, s("Reconnecter mon compte SumUp"), '');
		}

		return $reconnect;

	}

	protected static function getPartner(string $partner): string {

		return PartnerUi::getLogo($partner).' '.self::p('partner')->values[$partner];

	}

	public function showExistingPaymentLinksBlock(\Collection $cLink): string {

		if($cLink->empty()) {
			return '';
		}

		$h = '<div class="util-block-optional">';
			$h .= '<h3>'.p("Vous avez un lien de paiement actif", "Vous avez {value} liens de paiement actifs", $cLink->count()).'</h3>';
			$h .= new LinkUi()->showExistingLinks($cLink);
		$h .= '</div>';

		return $h;
	}

	public function showExistingLinks(\Collection $cLink, bool $isNarrow = FALSE): string {

		if($cLink->empty()) {
			return '';
		}

		// Avant SumUp, tous les liens passaient par Stripe : le prestataire ne se montre que lorsqu'il change
		$showPartner = in_array(Link::SUMUP, $cLink->getColumn('partner'));

		\Asset::css('payment', 'payment.css');

		$h = '<div class="util-cards '.($isNarrow ? 'util-cards-1' : 'util-cards-2').' mb-2">';

			foreach($cLink as $eLink) {

				$actions = $this->getActions($eLink);

				$title = \util\TextUi::money($eLink['amountIncludingVat']);
				$title .= '<span class="badge '.match($eLink['status']) {
					Link::ACTIVE => 'badge-info',
					Link::PAID => 'badge-success',
					Link::EXPIRED, Link::INACTIVE => 'badge-off',
				}.'">'.self::p('status')->values[$eLink['status']].'</span>';

				$text = [s("Valable jusqu'au {value}", \util\DateUi::numeric($eLink['validUntil']))];

				if($showPartner) {
					$text[] = self::getPartner($eLink['partner']);
				}

				$more = '';

				if($eLink['sentToClientAt'] !== NULL) {
					$more .= '<p class="color-success">'.\Asset::icon('check-circle').' '.s("Envoyé par e-mail").'</p>';
				}

				$more .= '<p><a href="'.$eLink['url'].'" id="payment-url-'.$eLink['id'].'" class="payment-link-url">'.$eLink['url'].'</a></p>';

				$h .= '<div class="util-deck">';

					$h .= \main\DesignUi::getDeckHeadVisual('', $title, $text, aside: $actions ?: NULL, more: $more);

					if($eLink['status'] !== Link::PAID) {
						$h .= '<div class="util-deck-band util-deck-band-doors">';
							$h .= \util\TextUi::copy('#payment-url-'.$eLink['id'], s("Lien copié"), s("Copier le lien"), 'btn btn-sm btn-commercialisation-light');
						$h .= '</div>';
					}

				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;
	}

	public function getActions(Link $eLink): string {

		if($eLink['status'] === Link::PAID) {
			return '';
		}

		$primaryList = '';

		if($eLink->acceptSend()) {
			$primaryList .= '<a data-ajax="/payment/link:doSend" post-id="'.$eLink['id'].'" class="dropdown-item">'.s("Envoyer au client par e-mail").'</a>';
		}

		$secondaryList = '';

		if($eLink->acceptDelete()) {
			$secondaryList .= '<a data-ajax="/payment/link:doDelete" post-id="'.$eLink['id'].'" data-confirm="'.s("Supprimer ce lien de paiement ? Votre client ne pourra plus l'utiliser pour payer.").'" class="dropdown-item">'.s("Supprimer").'</a>';
		}

		if($primaryList === '' and $secondaryList === '') {
			return '';
		}

		$items = $primaryList;

		if($secondaryList) {
			$items .= '<div class="dropdown-divider"></div>';
			$items .= $secondaryList;
		}

		return \main\DesignUi::getGear($items, s("Lien de paiement de {value}", \util\TextUi::money($eLink['amountIncludingVat'])));

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Link::model()->describer($property, [
			'validUntil' => s("Date limite de validité du lien"),
			'url' => s("Lien à communiquer au client"),
			'amountIncludingVat' => s("Montant du paiement demandé au client"),
			'status' => s("Statut du lien"),
			'partner' => s("Paiement par"),
		]);

		switch($property) {

			case 'amountIncludingVat':
				$d->unit = s("€ TTC");
				break;

			case 'partner':
				$d->field = 'radio';
				$d->values = [
					Link::STRIPE => s("Stripe"),
					Link::SUMUP => s("SumUp"),
				];
				break;

			case 'status':
				$d->values = [
					Link::ACTIVE => s("En attente de paiement"),
					Link::PAID => s("Payé"),
					Link::EXPIRED => s("Expiré"),
					Link::INACTIVE => s("Désactivé"),
				];
				break;

		}

		return $d;

	}

}
