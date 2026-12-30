<?php
namespace pass;

/**
 * Le côté client de l'abonnement : la souscription en ligne, sur la page publique de la boutique (`page/public.p.php`) ou
 * par le lien de l'offre (`page/link.p.php`), dans les composants du panier de la boutique (le bloc « Abonnements », « Mon
 * abonnement », le règlement et la confirmation), puis les abonnements de son espace client.
 */
class SubscribeUi {

	public function __construct() {
		\Asset::js('pass', 'subscribe.js');
	}

	public static function url(\shop\Shop $eShop, Offer $eOffer, string $suffix = ''): string {
		return \shop\ShopUi::url($eShop).'/abonnement/'.$eOffer['id'].$suffix;
	}

	// Le bloc « Abonnements » de la page de la boutique, une carte par offre en vente (`OfferLib::getPublicByShop()`)
	public function getList(\shop\Shop $eShop, \Collection $cOffer): string {

		if($cOffer->empty()) {
			return '';
		}

		$h = \main\DesignUi::getTitle('h3', \Asset::icon('arrow-repeat').' '.s("Abonnements"));

		$h .= '<div class="util-cards util-cards-2 mb-2">';

			foreach($cOffer as $eOffer) {

				$h .= '<a href="'.self::url($eShop, $eOffer).'" class="util-deck">';

					$h .= \main\DesignUi::getDeckHeadVisual(
						\product\ProductUi::getVignette($eOffer['cOfferProduct']->first()['product'], '2.5rem', public: TRUE),
						encode($eOffer['name']),
						['<span class="color-text">'.self::getContentNames($eOffer).'</span>', self::getDescriptionExcerpt($eOffer)],
						'chevron-right'
					);

					$h .= '<div class="util-deck-band">';
						$h .= '<div class="util-deck-figures">';
							$h .= \main\DesignUi::getDeckFigure(s("Livraisons"), self::getDeliveries($eOffer));
							$h .= \main\DesignUi::getDeckFigure(s("Prix de l'abonnement"), \util\TextUi::money($eOffer['publicPrice']));
						$h .= '</div>';
					$h .= '</div>';

				$h .= '</a>';

			}

		$h .= '</div>';

		return $h;

	}

	// Les livraisons d'une liste de dates à partir d'une première livraison, que le choix de la page reprend (`getStarts()`)
	private static function getListDeliveries(array $dates): string {

		if(count($dates) === 1) {
			return s("Une seule livraison, le {value}", PassUi::getDate($dates[0]));
		}

		return s("{value} livraisons, du {start} au {end}", ['value' => count($dates)] + PassUi::getPeriod($dates[0], last($dates)));

	}

	// Le contenu d'une livraison, au rappel de l'abonnement que le client engage
	private static function getContentLine(Offer $eOffer): string {
		return OfferUi::getProducts($eOffer).' <span class="util-annotation">'.s("par livraison").'</span>';
	}

	// Le bouton qui engage le client à payer dit le total de l'abonnement
	private static function getCommit(float $price): string {
		return s("M'abonner et m'engager à payer {value}", \util\TextUi::money($price));
	}

	// La description sur la carte de l'offre, en texte seul : la carte entière est un lien, qui mène au texte complet
	private static function getDescriptionExcerpt(Offer $eOffer): string {

		if($eOffer['description'] === NULL) {
			return '';
		}

		$excerpt = \catalog\OfferUi::getDescriptionExcerpt($eOffer['description']);
		$text = ($excerpt === NULL) ? \catalog\OfferUi::getDescriptionText($eOffer['description']) : $excerpt.'…';

		return '<span class="util-text-clamp util-text-clamp-2">'.encode($text).'</span>';

	}

	private static function getContentNames(Offer $eOffer): string {
		return implode(', ', $eOffer['cOfferProduct']->makeArray(fn(OfferProduct $eOfferProduct) => encode($eOfferProduct['product']->getName())));
	}

	// Le nombre de livraisons que la première date proposée donne, et leur rythme
	public static function getDeliveries(Offer $eOffer): string {

		$deliveries = $eOffer['publicDeliveries'];

		if($eOffer->isCount()) {
			return p("Une seule livraison, sans date fixée", "{value} livraisons, sans date fixée", $deliveries);
		}

		if($eOffer->isList()) {
			return self::getListDeliveries($eOffer['publicDates']);
		}

		$day = mb_strtolower(\util\DateUi::getDayName($eOffer['weekday']));

		return match($eOffer['frequency']) {
			Offer::W1 => p("Une seule livraison, un {day}", "{value} livraisons, une chaque {day}", $deliveries, ['day' => $day]),
			Offer::W2 => p("Une seule livraison, un {day}", "{value} livraisons, un {day} sur deux", $deliveries, ['day' => $day]),
			Offer::W3, Offer::W4 => p("Une seule livraison, un {day}", "{value} livraisons, un {day} toutes les {weeks} semaines", $deliveries, ['day' => $day, 'weeks' => substr($eOffer['frequency'], 1)]),
			Offer::M1 => p("Une seule livraison, un {day}", "{value} livraisons, un {day} par mois", $deliveries, ['day' => $day]),
		};

	}

	/**
	 * Comment l'offre se règle sur la boutique (`publicPayments`), en `$number` échéances, la carte payant toujours tout en
	 * une fois. Le point choisi ou la fiche du client peut encore fermer un mode, que la page de règlement ne propose alors
	 * plus (`PassLib::getShopPayments()`).
	 */
	private static function getPaymentsText(Offer $eOffer, int $number): string {

		$isCard = in_array(\payment\MethodLib::ONLINE_CARD, $eOffer['publicPayments'], TRUE);
		$others = [];

		if(in_array(\payment\MethodLib::TRANSFER, $eOffer['publicPayments'], TRUE)) {
			$others[] = s("par virement bancaire");
		}

		if(in_array(Offer::DIRECT, $eOffer['publicPayments'], TRUE)) {
			$others[] = s("avec le producteur");
		}

		if($others === []) {
			return ($eOffer['payments'] === 1) ? s("Par carte bancaire") : s("En une fois par carte bancaire");
		}

		if($number > 1) {

			$text = OfferUi::getPaymentsLabel($number).' '.implode(' '.s("ou").' ', $others);

			return $isCard ? s("{value}, en une fois par carte bancaire", $text) : $text;

		}

		$ways = $isCard ? [s("par carte bancaire"), ...$others] : $others;
		$last = array_pop($ways);

		return ucfirst(($ways === []) ? $last : s("{list} ou {last}", ['list' => implode(', ', $ways), 'last' => $last]));

	}

	// Un client à qui la souscription se refuse n'a pas à lire comment la régler (`$withPayments`), ni celui à qui l'offre
	// n'a plus de date à proposer des livraisons et un prix qu'il ne peut pas prendre (`$withSummary`)
	private function getTitle(Offer $eOffer, bool $withPayments = TRUE, bool $withSummary = TRUE): string {

		$h = '<h2'.(($withSummary or $eOffer['description'] !== NULL) ? '' : ' class="mb-2"').'>'.encode($eOffer['name']).'</h2>';

		if($eOffer['description'] !== NULL) {
			$h .= new \editor\EditorUi()->value($eOffer['description'], attributes: ['class' => 'mb-2']);
		}

		if($withSummary === FALSE) {
			return $h;
		}

		$h .= '<div class="mb-2">';
			$h .= '<dl class="shop-summary shop-summary-2">';
				$h .= '<dt>'.s("Livraisons").'</dt>';
				// Les livraisons et le prix suivent la première livraison choisie (`PassSubscribe.changeStart()`)
				$h .= '<dd id="pass-subscribe-deliveries">'.self::getDeliveries($eOffer).'</dd>';
				$h .= '<dt>'.s("Prix de l'abonnement").'</dt>';
				$h .= '<dd class="pass-subscribe-price">'.\util\TextUi::money($eOffer['publicPrice']).'</dd>';
				if($withPayments) {
					$h .= '<dt>'.s("Règlement").'</dt>';
					$h .= '<dd id="pass-subscribe-payments">'.self::getPaymentsText($eOffer, $eOffer['publicNumber']).'</dd>';
				}
			$h .= '</dl>';
		$h .= '</div>';

		return $h;

	}

	// Sans compte, la souscription demande d'abord la connexion : l'abonnement se retrouve dans l'espace client
	public function getAuthenticate(Offer $eOffer, \user\User $eUser): string {
		return $this->getTitle($eOffer).$this->getIdentification($eUser);
	}

	private function getIdentification(\user\User $eUser): string {

		$h = '<div class="shop-block">';
			$h .= '<p class="mb-0">'.s("Seuls les particuliers peuvent s'abonner. Connectez-vous à votre compte client pour continuer.").'</p>';
		$h .= '</div>';

		$h .= '<div class="shop-identification">';
			$h .= '<div>';
				$h .= '<h2>'.s("Déjà inscrit ?").'</h2>';
				$h .= new \user\UserUi()->logInBasic();
			$h .= '</div>';
			$h .= '<div>';
				$h .= '<h2>'.s("Nouveau client ?").'</h2>';
				$h .= new \user\UserUi()->signUp('/inscription/client', $eUser, new \structure\Invite(), LIME_REQUEST, origin: 'shop');
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	public function getUnavailable(\shop\Shop $eShop): string {

		$h = '<div class="shop-block">';
			$h .= '<p>'.s("Cet abonnement n'est plus en vente.").'</p>';
			$h .= '<a href="'.\shop\ShopUi::url($eShop).'" class="btn btn-outline-secondary">'.encode($eShop['name']).'</a>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * « Mon abonnement » : le contenu, la première livraison, le téléphone que le compte n'a pas, le point ou l'adresse,
	 * le compte, puis la validation. Un client que la boutique n'abonne pas (`$customerRefusal`, `PassLib::getShopCustomer()`),
	 * ou que son abonnement `$ePassRunning` empêche d'en prendre un autre (`$refusal`, `PassLib::fillPublicByCustomer()`), lit le
	 * contenu, puis le refus de la souscription à la place du formulaire. Le client qui revient modifier son panier retrouve
	 * sa première livraison (`OfferLib::fillPublicStart()`) et son point `$ePointSelected`.
	 */
	public function getCreate(\shop\Shop $eShop, Offer $eOffer, \Collection $ccPoint, \shop\Point $ePointSelected, \user\User $eUser, ?string $customerRefusal, ?string $refusal, Pass $ePassRunning = new Pass()): string {

		$isRefused = ($customerRefusal !== NULL or $refusal !== NULL);

		$h = $this->getTitle($eOffer, $isRefused === FALSE, $refusal !== 'last');
		$h .= $this->getContent($eOffer);

		if($isRefused) {

			$message = ($customerRefusal === 'shop\Sale::customer.refused') ?
				\shop\SaleUi::getCustomerRefused($eShop, $eShop['structure']) :
				self::getRefusalText($customerRefusal, $refusal, $ePassRunning);

			return $h.$this->getRefusal($message, $ePassRunning, '<a href="'.\shop\ShopUi::url($eShop).'" class="btn btn-outline-secondary">'.encode($eShop['name']).'</a>');

		}

		$form = new \util\FormUi();

		$h .= $form->openAjax(self::url($eShop, $eOffer, ':doCreate'));

			$h .= $this->getStarts($form, $eOffer);
			$h .= $this->getPhone($form, $eUser);

			if($ccPoint->notEmpty()) {
				$h .= $this->getPoint($eShop, $ccPoint, $ePointSelected, $eUser);
			} else if($eUser['phone'] !== NULL or $eUser->hasDeliveryAddress()) {
				$h .= new \shop\BasketUi()->getAddress($eUser);
			}

			$h .= new \shop\BasketUi()->getAccount($eUser);

			$h .= $this->getValidate($form, $eOffer, '<div>'.new \shop\BasketUi()->getTermsBasket($eShop).'</div>');

		$h .= $form->close();

		return $h;

	}

	private function getValidate(\util\FormUi $form, Offer $eOffer, string $terms = ''): string {

		$h = \main\DesignUi::getTitle('h2', s("Valider mon abonnement de <span>{value}</span>", ['span' => '<span class="pass-subscribe-price">', 'value' => \util\TextUi::money($eOffer['publicPrice'])]));
		$h .= $terms;
		$h .= $form->submit(s("Valider mon abonnement").' '.\Asset::icon('chevron-right'), ['class' => 'btn btn-lg btn-secondary']);

		return $h;

	}

	private function getContent(Offer $eOffer): string {

		$h = \main\DesignUi::getTitle('h2', s("Contenu de chaque livraison"));
		$h .= '<div class="mb-2">';
			$h .= '<table class="table-unstyled stick-xs tr-bordered">';
				$h .= '<thead>';
					$h .= '<tr>';
						$h .= '<th colspan="2">'.s("Produit").'</th>';
						$h .= '<th class="text-end">'.s("Quantité").'</th>';
					$h .= '</tr>';
				$h .= '</thead>';
				$h .= '<tbody>';
					foreach($eOffer['cOfferProduct'] as $eOfferProduct) {
						$h .= '<tr>';
							$h .= '<td class="td-min-content">'.\product\ProductUi::getVignette($eOfferProduct['product'], '2rem', public: TRUE).'</td>';
							$h .= '<td class="basket-summary-product">'.encode($eOfferProduct['product']->getName()).'</td>';
							$h .= '<td class="text-end">'.\product\UnitUi::getValue($eOfferProduct['number'], $eOfferProduct['product']['unit'], TRUE).'</td>';
						$h .= '</tr>';
					}
				$h .= '</tbody>';
			$h .= '</table>';
		$h .= '</div>';

		return $h;

	}

	private static function getRefusalText(?string $customerRefusal, ?string $refusal, Pass $ePassRunning): string {

		return match($customerRefusal) {
			'pass\Pass::customer.shopPrivate' => AlertUi::getError('Pass::customer.shopPrivate'),
			'pass\Pass::customer.linkRefused' => AlertUi::getError('Pass::customer.linkRefused'),
			NULL => AlertUi::getError('Pass::'.Pass::getShopRefusal($refusal), ['date' => $ePassRunning['subscribeAfter']]),
		};

	}

	/**
	 * Le refus d'une souscription, à la place du formulaire, suivi du retour `$back`. L'abonnement du client s'ouvre par sa
	 * commande, comme dans l'espace client (`getHome()`), et seulement pour son client : une fiche trouvée par la seule
	 * adresse e-mail n'est pas rattachée au compte, et sa commande lui serait refusée. Le lien mène à www, et non à l'hôte
	 * qui sert la page : le domaine des boutiques lit tout chemin comme le nom d'une boutique.
	 */
	private function getRefusal(string $message, Pass $ePassRunning, string $back = ''): string {

		$buttons = '';

		if(
			$ePassRunning->notEmpty() and
			$ePassRunning->canCustomer()
		) {
			$buttons .= '<a href="'.\user\PassageUi::url(\selling\OrderUi::url($ePassRunning['sale'])).'"'.\user\PassageUi::getNavigation().' class="btn btn-secondary">'.s("Voir mon abonnement").'</a>';
		}

		$buttons .= $back;

		$h = '<div class="shop-block">';

			$h .= '<p>'.$message.'</p>';

			if($buttons !== '') {
				$h .= '<div class="basket-buttons">'.$buttons.'</div>';
			}

		$h .= '</div>';

		return $h;

	}

	// Le téléphone que le compte n'a pas, dans les mots de la commande de la boutique (`\shop\BasketUi::getPhoneForm()`),
	// dont le formulaire ne peut pas entrer dans celui de la souscription
	private function getPhone(\util\FormUi $form, \user\User $eUser): string {

		if($eUser['phone'] !== NULL) {
			return '';
		}

		$h = '<h2>'.s("Mon numéro de téléphone").'</h2>';
		$h .= '<p class="shop-info">';
			$h .= s("Un numéro de téléphone est nécessaire pour que le producteur puisse vous contacter en cas de besoin à propos de votre commande.");
		$h .= '</p>';
		$h .= '<div class="mb-3" data-wrapper="phone">';
			$h .= $form->dynamicField($eUser, 'phone');
		$h .= '</div>';

		return $h;

	}

	/**
	 * Le choix du point de la boutique, et l'adresse du client tant qu'un point à domicile est coché
	 * (`PassSubscribe.toggleAddress()`). Les identifiants ne sont pas ceux du panier de la boutique : `basket.js`, chargé
	 * avec lui, y attache le calcul d'un panier que cette page n'a pas. Le minimum et les frais d'un point ne valent que
	 * pour une commande.
	 */
	private function getPoint(\shop\Shop $eShop, \Collection $ccPoint, \shop\Point $ePointSelected, \user\User $eUser): string {

		$h = '<div id="pass-subscribe-point">';
			$h .= new \shop\PointUi()->getField($eShop, $ccPoint, $ePointSelected, withConditions: FALSE);
		$h .= '</div>';

		if($ccPoint->offsetExists(\shop\Point::HOME)) {

			$home = ($ePointSelected->notEmpty() and $ePointSelected['type'] === \shop\Point::HOME);

			$h .= '<div id="pass-subscribe-address" class="'.($home ? '' : 'hide').'">';
				$h .= $eUser->hasDeliveryAddress() ?
					new \shop\BasketUi()->getAddress($eUser) :
					new \shop\BasketUi()->getAddressForm($eShop, new \shop\Date(), $eUser, withForm: FALSE);
			$h .= '</div>';

		}

		return $h;

	}

	// Le choix de la première livraison, dans la forme du choix du point de la même page (`\shop\PointUi::getPoints()`)
	private function getStarts(\util\FormUi $form, Offer $eOffer): string {

		if($eOffer->isCount()) {
			return '';
		}

		// Le balisage est celui du choix du point, dont seul le constructeur de `\shop\PointUi` charge la feuille
		\Asset::css('shop', 'point.css');

		$starts = $eOffer['publicStarts'];

		if(
			count($starts) === 1 and
			count($starts[array_key_first($starts)]['dates']) === 1
		) {

			$date = array_key_first($starts);

			$h = $form->hidden('startAt', $date);
			$h .= '<div class="shop-block mb-2">';
				$h .= '<p class="mb-0">'.s("Il ne reste qu'une livraison, le {date}.", ['date' => PassUi::getDate($date)]).'</p>';
			$h .= '</div>';

			return $h;

		}

		$h = \main\DesignUi::getTitle('h2', s("Choisissez votre première livraison"));
		$h .= '<div class="shop-block point-place-wrapper mb-3" data-wrapper="startAt">';
			$h .= '<div class="point-list point-list-update">';

				foreach($starts as $start => $public) {

					$dates = $public['dates'];

					$h .= '<label class="point-element">';
						$h .= '<div class="point-name">';
							$h .= '<div class="point-update">';
								// Le prix suit la première livraison d'une liste, au prorata des livraisons qui restent, et le résumé de la page avec lui
								$h .= '<input type="radio" name="startAt" value="'.$start.'" '.($start === $eOffer['publicStart'] ? 'checked' : '').' data-price="'.encode(\util\TextUi::money($public['price'])).'" '.($eOffer->isList() ? 'data-deliveries="'.encode(self::getListDeliveries($dates)).'" data-payments="'.encode(self::getPaymentsText($eOffer, $public['number'])).'"' : '').' onchange="PassSubscribe.changeStart(this)"/>';
								$h .= '<div class="point-update-content">'.\Asset::icon('check-lg').'</div>';
							$h .= '</div>';
							$h .= '<div class="text-break">';
								$h .= '<h4>'.ucfirst(PassUi::getDate($start)).'</h4>';
								// Une liste finit à la même date pour toutes les lignes, que le résumé de la page dit déjà
								if($eOffer->isList() === FALSE) {
									$h .= '<div class="point-address">'.s("Dernière livraison le {date}", ['date' => PassUi::getDate(last($dates))]).'</div>';
								}
							$h .= '</div>';
							// La troisième colonne de `.point-name`, vide comme celle d'un point en lecture (`PointUi`)
							$h .= '<div></div>';
						$h .= '</div>';
					$h .= '</label>';

				}

			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Le choix du règlement, qui confirme la souscription, dans la forme de celui d'une commande
	 * (`\shop\BasketUi::getPayment()`). Chaque bloc poste la vente et le nombre d'échéances que le client lit, que
	 * `PassLib::confirmBasket()` compare aux siens.
	 *
	 * @param array $payments Les modes que le client peut prendre, et `$cardMinimum` celui de la carte retirée pour le
	 * montant (`PassLib::getShopPayments()`)
	 * @param \Collection $cPayment L'échéancier du virement et du règlement avec le producteur, vide sur un carnet réglé en
	 * une fois
	 */
	public function getPayment(\shop\Shop $eShop, Offer $eOffer, \selling\Sale $eSale, array $payments, ?float $cardMinimum, \Collection $cPayment): string {

		$isCardOnly = ($payments === [\payment\MethodLib::ONLINE_CARD]);

		$h = \main\DesignUi::getTitle('h2', encode($eOffer['name']), '<a href="'.self::url($eShop, $eOffer).'" class="btn btn-outline-primary">'.\Asset::icon('chevron-left').' '.s("Modifier l'abonnement").'</a>');
		$h .= '<div class="mb-2">';
			$h .= '<dl class="shop-summary shop-summary-2">';
				$h .= '<dt>'.s("Contenu").'</dt>';
				$h .= '<dd>'.self::getContentLine($eOffer).'</dd>';
				$h .= '<dt>'.s("Livraisons").'</dt>';
				$h .= '<dd>'.self::getDeliveries($eOffer).'</dd>';
				if($eOffer->isCount() === FALSE) {
					$h .= '<dt>'.s("Première livraison").'</dt>';
					$h .= '<dd>'.ucfirst(PassUi::getDate($eSale['deliveredAt'])).'</dd>';
				}
				if($eSale['shopPoint']->notEmpty()) {
					$h .= '<dt>'.s("Point de livraison").'</dt>';
					$h .= '<dd>'.encode($eSale['shopPoint']['name']).'</dd>';
				}
				$h .= '<dt>'.s("Montant à régler").'</dt>';
				$h .= '<dd>'.\util\TextUi::money($eSale['priceIncludingVat']).'</dd>';
			$h .= '</dl>';
		$h .= '</div>';

		$h .= '<div class="shop-block mb-2">';

			if($eSale['paymentStatus'] === \selling\Sale::FAILED) {
				$h .= '<h3>'.\Asset::icon('exclamation-triangle-fill').' '.s("Le paiement de votre abonnement a échoué").'</h3>';
				$h .= '<p class="mb-0">'.s("Le paiement par carte n'a pas abouti. Vous n'avez rien payé, et votre abonnement n'est pas encore confirmé.").'</p>';
			} else if($payments === []) {
				$h .= '<h3>'.s("Votre abonnement n'est pas encore confirmé").'</h3>';
				$h .= '<p class="mb-0">'.s("Aucun mode de règlement n'est proposé pour cet abonnement.").'</p>';
			} else {
				// 45 minutes, l'échéance de la page de carte (`\shop\SaleLib::getCheckoutExpiresAt()`), avant celle de la vente
				$h .= '<h3>'.s("Votre abonnement n'est pas encore confirmé").'</h3>';
				$h .= '<p class="mb-0">';
					if($isCardOnly) {
						$h .= s("Vous avez 45 minutes pour payer votre abonnement par carte bancaire.");
					} else {
						$h .= (count($payments) > 1) ?
							s("Vous avez 45 minutes pour choisir votre mode de règlement et confirmer votre abonnement.") :
							s("Vous avez 45 minutes pour confirmer votre abonnement.");
						$h .= ' '.s("Vous ne pourrez ensuite plus l'annuler ni le modifier.");
					}
				$h .= '</p>';
			}

		$h .= '</div>';

		if($payments !== []) {

			$h .= '<h2>'.s("Mon mode de règlement").'</h2>';

			// Sans la phrase propre à la carte seule, un bloc n'a que deux des trois rangs de la grille
			$attributes = 'data-ajax="'.self::url($eShop, $eOffer, ':doCreatePayment').'" post-sale="'.$eSale['id'].'" post-payments="'.max(1, $cPayment->count()).'" class="shop-block shop-payment"'.($isCardOnly ? '' : ' style="grid-row: span 2"');

			$h .= '<div class="shop-payments">';

				foreach($payments as $payment) {
					$h .= '<a '.$attributes.' post-payment="'.$payment.'">';
						$h .= ($payment === \payment\MethodLib::ONLINE_CARD) ?
							$this->getCardBlock($eSale, $isCardOnly) :
							$this->getWayBlock($eShop, $payment, $eSale, $cPayment);
					$h .= '</a>';
				}

			$h .= '</div>';

		}

		if($cardMinimum !== NULL) {
			$h .= '<p class="shop-info">'.\shop\BasketUi::getCardMinimum($cardMinimum).'</p>';
		}

		$h .= '<div class="shop-block mt-3">';
			$h .= '<h4>'.s("Vous ne souhaitez plus vous abonner ?").'</h4>';
			$h .= '<a data-ajax="'.self::url($eShop, $eOffer, ':doCancel').'" class="btn btn-outline-secondary" data-confirm="'.s("Abandonner cette souscription ? Vous n'avez rien payé.").'">'.s("Abandonner").'</a>';
		$h .= '</div>';

		return $h;

	}

	// Le serveur fixe le prestataire (`PassLib::createCardPayment()`). À côté d'un autre mode, le délai dit déjà qu'un
	// abonnement confirmé ne change plus
	private function getCardBlock(\selling\Sale $eSale, bool $isCardOnly): string {

		$h = '<div>';
			$h .= '<h4>'.s("Carte Bancaire").'</h4>';
			$h .= '<p class="shop-payment-description">'.s("Payez maintenant votre abonnement en ligne avec votre carte bancaire.").'</p>';
		$h .= '</div>';

		if($isCardOnly) {
			$h .= '<div>'.s("Après le paiement, vous ne pouvez plus annuler ni modifier cet abonnement.").'</div>';
		}

		$h .= '<div class="shop-payment-submit">';
			$h .= '<span class="btn btn-secondary">'.($eSale['paymentStatus'] === \selling\Sale::FAILED ?
				s("Retenter un paiement") :
				s("Payer {value} par carte bancaire", \util\TextUi::money($eSale['priceIncludingVat']))
			).'</span>';
		$h .= '</div>';

		return $h;

	}

	// Le virement ou le règlement avec le producteur, sous les titres d'une commande
	private function getWayBlock(\shop\Shop $eShop, string $way, \selling\Sale $eSale, \Collection $cPayment): string {

		$title = match($way) {
			\payment\MethodLib::TRANSFER => s("Virement Bancaire"),
			Offer::DIRECT => s("Paiement avec le producteur"),
		};

		$text = PassUi::getWayText($way, $cPayment->count(), encode($eShop['structure']['name']), $cPayment->empty() ? NULL : $cPayment->first()['dueAt']);

		$h = '<div>';
			$h .= '<h4>'.$title.'</h4>';
			if($cPayment->count() > 1) {
				$h .= '<p class="shop-payment-description">'.PassUi::getScheduleText($cPayment).'</p>';
				$h .= '<p class="mb-0 mt-1">'.$text.'</p>';
			} else {
				$h .= '<p class="shop-payment-description">'.$text.'</p>';
			}
		$h .= '</div>';

		$h .= '<div class="shop-payment-submit">';
			$h .= '<span class="btn btn-secondary">'.self::getCommit($eSale['priceIncludingVat']).'</span>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * Sur la commande d'une souscription, ce que la carte de l'abonnement dit au client et le lien vers sa page : la
	 * carte qui débite les échéances, celle retirée après deux refus, ou l'invitation à en enregistrer une, que ne lit pas
	 * le client qui a choisi son règlement en boutique (décidé le 2026-12-24) : le producteur la lui demande. Rien quand
	 * l'abonnement ne peut pas recevoir de carte, ou qu'elle n'aurait rien à régler (`PassLib::fillCard()`). Un débit
	 * refusé d'une échéance encore à régler vient en tête, avec le lien de paiement de la vente ou de sa facture. Un
	 * membre de la structure (`$own` faux) lit ce que la carte fait pour le client, sans les gestes du client : la page de
	 * la carte ne s'ouvre qu'à lui (`Pass::canCustomer()`). Sur un abonnement marqué « Ne sera pas payé »
	 * (`Pass::isNeverPaid()`), la carte enregistrée ne débite plus rien : le client garde le lien vers sa page, où il la
	 * retire.
	 */
	public function getCardEntry(Pass $ePass, bool $own): string {

		return $this->getCardRefused($ePass, $own).$this->getCardLink($ePass, $own);

	}

	protected function getCardRefused(Pass $ePass, bool $own): string {

		$ePayment = $ePass['cardRefused'];

		if($ePayment->empty()) {
			return '';
		}

		$values = [
			'date' => \util\DateUi::textual($ePayment['dueAt']),
			// Ce que la carte a tenté de prendre, comme dans l'e-mail du refus (`MailUi::getCardFailedMail()`)
			'amount' => \util\TextUi::money($ePayment['missing'])
		];

		$h = '<div class="util-block-warning mb-2">';

			// Un débit qui n'a rien pris (`fillCard()`), une phrase par cas : l'échéancier ne la répète pas
			// (`PassUi::getPaymentCard()`). La validation qu'une banque demande ne se rattrape pas, le débit part sans le
			// client : la phrase dit ce qui a manqué, pas un geste à faire sur ce débit (décidé le 2026-12-09)
			if($own === FALSE) {

				// La structure note le règlement de l'échéance depuis la fiche de l'abonnement : sous un membre, ni lien ni geste
				$h .= '<p class="mb-0">'.match($ePayment['cardFailure']) {
					Payment::DECLINED, Payment::OTHER => s("La banque du client a refusé le débit de l'échéance du {date}, de {amount}.", $values),
					Payment::EXPIRED => s("La carte du client a expiré avant le débit de l'échéance du {date}, de {amount}.", $values),
					Payment::INSUFFICIENT => s("La banque du client a refusé le débit de l'échéance du {date}, de {amount}, faute de fonds suffisants.", $values),
					Payment::AUTHENTICATION => s("La banque du client a refusé le débit de {amount} pour l'échéance du {date}, faute de validation par le client.", $values),
					Payment::UNREACHABLE => s("Le débit de l'échéance du {date}, de {amount}, n'a pas abouti.", $values),
				}.' '.s("Aucune somme n'a quitté le compte du client.").'</p>';

			} else {

				$h .= '<p>'.match($ePayment['cardFailure']) {
					Payment::DECLINED, Payment::OTHER => s("Votre banque a refusé le débit de l'échéance du {date}, de {amount}.", $values),
					Payment::EXPIRED => s("Votre carte a expiré avant le débit de l'échéance du {date}, de {amount}.", $values),
					Payment::INSUFFICIENT => s("Votre banque a refusé le débit de l'échéance du {date}, de {amount}, faute de fonds suffisants.", $values),
					Payment::AUTHENTICATION => s("Votre banque a refusé le débit de l'échéance du {date}, de {amount}, faute de votre validation.", $values),
					Payment::UNREACHABLE => s("Le débit de l'échéance du {date}, de {amount}, n'a pas abouti.", $values),
				}.' '.s("Aucune somme n'a quitté votre compte.").'</p>';

				if($ePass['cardLink']->notEmpty()) {
					$h .= '<p>'.s("Vous pouvez la régler en ligne jusqu'au {value}.", \util\DateUi::textual($ePass['cardLink']['validUntil'])).'</p>';
					$h .= '<a href="'.encode($ePass['cardLink']['url']).'" class="btn btn-primary">'.s("Régler l'échéance").'</a>';
				} else {
					$h .= '<p class="mb-0">'.s("Vous pouvez la régler directement auprès de {value}.", encode($ePass['structure']['name'])).'</p>';
				}

			}

		$h .= '</div>';

		return $h;

	}

	protected function getCardLink(Pass $ePass, bool $own): string {

		if($own === FALSE) {

			if($ePass->hasCard()) {
				$text = $ePass->isNeverPaid() ?
					s("Cet abonnement est marqué « Ne sera pas payé », la carte du client n'est plus débitée.") :
					s("La carte que le client a enregistrée règle ses échéances, le matin de chacune.");
			} else if($ePass->acceptCard() and $ePass['cardStoppedFailed']) {
				$text = s("Après deux refus de suite, la carte du client n'est plus utilisée pour cet abonnement.");
			} else {
				return '';
			}

			return '<div class="util-block mb-2"><p class="mb-0">'.$text.'</p></div>';

		}

		if($ePass->hasCard()) {
			$text = $ePass->isNeverPaid() ?
				s("Votre carte n'est plus débitée par {value} pour cet abonnement.", encode($ePass['structure']['name'])) :
				s("La carte que vous avez enregistrée règle vos échéances, le matin de chacune.");
			$button = s("Gérer la carte");
		} else if(
			$ePass->acceptCard() and
			$ePass['cardRequestable'] and
			($ePass['cardStoppedFailed'] or $ePass['sale']['shop']->empty())
		) {
			$text = $ePass['cardStoppedFailed'] ?
				s("Après deux refus de suite, votre carte n'est plus utilisée pour cet abonnement. Vous pouvez en enregistrer une autre pour régler les échéances suivantes.") :
				s("Enregistrez votre carte pour régler vos échéances à venir le matin de leur date.");
			$button = s("Enregistrer ma carte");
		} else if($ePass->acceptCard() and $ePass['cardStoppedFailed']) {
			// Le retrait se dit encore quand une autre carte n'aurait rien à régler
			return '<div class="util-block mb-2"><p class="mb-0">'.s("Après deux refus de suite, votre carte n'est plus utilisée pour cet abonnement.").'</p></div>';
		} else {
			return '';
		}

		$h = '<div class="util-block mb-2">';
			$h .= '<p>'.$text.'</p>';
			$h .= '<a href="'.PassUi::urlCard($ePass).'" class="btn btn-secondary">'.\Asset::icon('credit-card').' '.$button.'</a>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * La page de la carte de l'abonnement : la carte enregistrée, les échéances qu'elle débite et son retrait, ou l'accord
	 * et le formulaire du prestataire, ou ce qui empêche d'en enregistrer une. Un débit sans réponse du prestataire se dit
	 * en tête, que la carte soit encore enregistrée ou non.
	 */
	public function getCard(Pass $ePass): string {

		$h = '<h2>'.encode($ePass['offer']['name']).'</h2>';
		$h .= $this->getCardUnconfirmed($ePass);

		if($ePass->hasCard()) {
			$h .= $ePass->isNeverPaid() ? $this->getCardNeverPaid($ePass) : $this->getCardSaved($ePass);
		} else if($ePass->acceptCard() and $ePass['cardRequestable']) {
			$h .= $this->getCardConsent($ePass);
		} else if($ePass->hasCardStopping()) {

			// Le retrait chez le prestataire se reprend chaque nuit (`PassLib::forgetCards()`)
			$h .= '<div class="util-block">';
				$h .= '<p>'.s("Votre ancienne carte ne sert plus à cet abonnement.").'</p>';
			$h .= '</div>';

		} else if($ePass->acceptCard() and $ePass['cardStoppedFailed']) {

			// Comme la commande (`getCardLink()`), quand une autre carte n'aurait rien à régler
			$h .= '<div class="util-block">';
				$h .= '<p>'.s("Après deux refus de suite, votre carte n'est plus utilisée pour cet abonnement.").'</p>';
			$h .= '</div>';

		} else if($ePass['cPaymentUnconfirmed']->empty()) {

			$h .= '<div class="util-block">';
				$h .= '<p>'.s("Cet abonnement n'a plus d'échéance à venir que votre carte pourrait régler.").'</p>';
			$h .= '</div>';

		}

		return $h;

	}

	// Chaque échéance dont le débit a pu aboutir, nommée : le client ne la règle pas une seconde fois
	protected function getCardUnconfirmed(Pass $ePass): string {

		if($ePass['cPaymentUnconfirmed']->empty()) {
			return '';
		}

		$h = '<div class="util-block-warning mb-2">';

			foreach($ePass['cPaymentUnconfirmed'] as $ePayment) {
				$h .= '<p>'.s("Le débit de l'échéance du {date}, de {amount}, n'est pas encore confirmé. Ne réglez pas cette échéance autrement pour le moment.", [
					'date' => \util\DateUi::textual($ePayment['dueAt']),
					'amount' => \util\TextUi::money($ePayment['amount'])
				]).'</p>';
			}

		$h .= '</div>';

		return $h;

	}

	protected function getCardSaved(Pass $ePass): string {

		$h = '<div class="util-block">';

			$h .= '<h3>'.s("Votre carte règle vos échéances").'</h3>';
			$h .= '<p>'.s("Vous avez enregistré cette carte le {value}. Le débit a lieu le matin de chaque échéance.", \util\DateUi::textual(substr($ePass['cardConsentAt'], 0, 10))).'</p>';

			if($ePass['cardNextAt'] !== NULL) {
				$h .= '<p>'.s("Le prochain débit aura lieu le {value}.", \util\DateUi::textual($ePass['cardNextAt'])).'</p>';
			}

			if($ePass['cPaymentCard']->notEmpty()) {
				$h .= $this->getCardPayments($ePass);
			}

			$h .= '<p>'.s("Une fois la carte retirée, vous réglez vous-même les échéances suivantes.").'</p>';

			$h .= '<a data-ajax="'.PassUi::urlCard($ePass).'/:doStopCard" class="btn btn-outline-primary" data-confirm="'.s("Retirer la carte ? Les échéances de cet abonnement ne seront plus débitées sur cette carte.").'">'.s("Retirer la carte").'</a>';

		$h .= '</div>';

		return $h;

	}

	// La carte d'un abonnement marqué « Ne sera pas payé » : ni débit à venir ni échéance à régler, seulement son retrait
	protected function getCardNeverPaid(Pass $ePass): string {

		$h = '<div class="util-block">';

			$h .= '<h3>'.s("Votre carte est enregistrée").'</h3>';
			$h .= '<p>'.s("Vous avez enregistré cette carte le {date}. Elle n'est plus débitée par {structure} pour cet abonnement.", [
				'date' => \util\DateUi::textual(substr($ePass['cardConsentAt'], 0, 10)),
				'structure' => encode($ePass['structure']['name'])
			]).'</p>';

			$h .= '<a data-ajax="'.PassUi::urlCard($ePass).'/:doStopCard" class="btn btn-outline-primary" data-confirm="'.s("Retirer la carte de cet abonnement ?").'">'.s("Retirer la carte").'</a>';

		$h .= '</div>';

		return $h;

	}

	// L'accord du client, au-dessus du formulaire du prestataire, dans les mots validés pour le débit des échéances
	protected function getCardConsent(Pass $ePass): string {

		$values = [
			'structure' => encode($ePass['structure']['name']),
			'offer' => encode($ePass['offer']['name']),
			'provider' => encode(PassCardUi::getName())
		];

		$h = '';

		// Revenu d'un refus à l'enregistrement (`stripeIntent.js`)
		if($ePass['cardDeclined']) {
			$h .= '<div class="util-block-warning mb-2">'.s("Votre banque a refusé cette carte. Aucune somme n'a quitté votre compte, vous pouvez saisir une autre carte.").'</div>';
		} else if($ePass['cardStoppedFailed']) {
			$h .= '<div class="util-block-warning mb-2">'.s("Après deux refus de suite, votre carte précédente n'est plus utilisée pour cet abonnement.").'</div>';
		}

		$content = '<h3>'.s("Régler vos échéances par carte").'</h3>';
		$content .= '<p>'.s("En enregistrant cette carte, vous autorisez {structure} à la débiter pour votre abonnement {offer}, aux dates et aux montants ci-dessous.", $values).'</p>';
		$content .= $this->getCardPayments($ePass);
		$content .= '<p>'.s("Le débit a lieu le matin de chaque échéance. Il ne dépasse jamais le montant affiché ici, et l'e-mail du jour vous dit le montant débité.").'</p>';
		$content .= '<p>'.s("Si un débit échoue, un e-mail vous le dit et vous indique comment régler l'échéance. Après deux refus de suite, cette carte n'est plus utilisée pour votre abonnement.").'</p>';
		$content .= '<p>'.s("Vous pouvez retirer la carte à tout moment depuis cette page. Vous réglez alors vous-même les échéances suivantes.").'</p>';
		$content .= '<p>'.s("{provider}, le prestataire de paiement de {structure}, conserve la carte. {structure} n'en voit jamais le numéro, et cette carte ne sert qu'à cet abonnement.", $values).'</p>';
		$content .= '<button type="submit" class="btn btn-lg btn-secondary" data-waiter="'.s("Enregistrement en cours...").'">'.s("Enregistrer la carte").'</button>';

		$url = PassUi::urlCard($ePass);

		$h .= '<div class="util-block">';
			$h .= PassCardUi::getForm([
				'setupUrl' => $url.'/:doCreateSetup',
				'saveUrl' => $url.'/:doSaveCard',
				'returnUrl' => \Lime::getUrl().$url,
				'declinedUrl' => $url.'?declined=1',
				'declined' => s("Votre banque a refusé cette carte. Aucune somme n'a quitté votre compte, vous pouvez saisir une autre carte."),
				'failed' => s("Votre banque n'a pas répondu. Aucune somme n'a quitté votre compte, vous pouvez réessayer dans quelques minutes."),
				'setupFailed' => s("L'enregistrement de votre carte n'a pas abouti, réessayez dans quelques minutes."),
				'saveFailed' => '<p>'.s("Votre carte a peut-être été enregistrée. Vérifiez-le avant de la saisir de nouveau.").'</p><a href="'.$url.'" class="btn btn-transparent">'.s("Vérifier ma carte").'</a>'
			], $content);
		$h .= '</div>';

		return $h;

	}

	// Les échéances que la carte débitera, à leur date et à leur montant
	protected function getCardPayments(Pass $ePass): string {

		$h = '<table>';
			$h .= '<thead>';
				$h .= '<tr>';
					$h .= '<th>'.s("Débit le").'</th>';
					$h .= '<th class="text-end">'.s("Montant").'</th>';
				$h .= '</tr>';
			$h .= '</thead>';
			$h .= '<tbody>';
				// Chaque échéance non réglée : le jour où la carte la débitera, ou, quand la carte ne la prend pas (déjà
				// réclamée par e-mail, en retard, déjà refusée), qu'elle reste à régler
				foreach($ePass['cPayment']->find(fn(Payment $ePayment) => $ePayment['paid'] === FALSE) as $ePayment) {
					if($ePayment['cardDebitAt'] !== NULL) {
						$debit = \util\DateUi::numeric($ePayment['cardDebitAt'], \util\DateUi::DATE);
					} else if($ePayment['card'] === Payment::PROCESSING) {
						$debit = s("Débit en cours");
					} else if($ePayment->isCardUnconfirmed()) {
						$debit = s("Débit à confirmer");
					} else if($ePayment['cardRetained']) {
						$debit = s("Après la confirmation du débit précédent");
					} else {
						$debit = s("À régler");
					}

					$h .= '<tr>';
						$h .= '<td>'.$debit.'</td>';
						$h .= '<td class="text-end">'.\util\TextUi::money($ePayment['amount']).'</td>';
					$h .= '</tr>';
				}
			$h .= '</tbody>';
		$h .= '</table>';

		return $h;

	}

	/**
	 * Hors de l'application, dans l'espace client : le logo que la structure a déposé, sinon l'icône de l'abonnement, à
	 * la même taille, comme l'AMAP (`\amap\ListUi::getRealLogo()`).
	 */
	public static function getRealLogo(\structure\Structure $eStructure): string {

		if($eStructure['logo'] === NULL) {
			return '<div class="util-icon util-icon-round util-icon-commercialisation">'.\Asset::icon('arrow-repeat').'</div>';
		}

		return \structure\StructureUi::getRealLogo($eStructure, '2.5rem', 'util-icon-round');

	}

	/**
	 * L'abonnement né du paiement ou du choix du client, avec ce qu'il lui reste à régler, ou le paiement dont l'avis n'est
	 * pas encore arrivé, sans abonnement `$ePass` : le client revient de la page de carte avant lui. Quand Stripe ne dit pas
	 * si la page a été payée, la consigne est celle de la boutique (`\shop\BasketUi::getCheckoutUnverifiedStatus()`), dont
	 * le titre diffère : elle l'affiche aussi pour une page que SumUp dit en attente.
	 */
	public function getConfirmation(\selling\Sale $eSale, Pass $ePass, \Collection $cDelivery, ?string $checkoutWaiting): string {

		$due = $ePass->empty() ? '' : $this->getConfirmationDue($ePass);

		$h = '<div class="basket-flow">';

			if($checkoutWaiting === \payment\PaymentOnlineLib::CHECKOUT_UNVERIFIED) {

				$h .= '<h2>'.\Asset::icon('exclamation-circle').' '.s("Le prestataire de paiement n'a pas encore répondu").'</h2>';
				$h .= '<p>'.s("Attendez l'e-mail de confirmation ou vérifiez de nouveau dans quelques minutes. Ne retentez pas un paiement pour le moment.").'</p>';

			} else if($checkoutWaiting === \payment\PaymentOnlineLib::CHECKOUT_PAID) {

				$h .= '<h2>'.\Asset::icon('hourglass-split').' '.s("Votre paiement est en cours de validation").'</h2>';
				$h .= '<p>'.s("Votre abonnement sera confirmé dans quelques minutes. Vous n'avez rien à faire de plus.").'</p>';

			} else {

				$h .= '<h2>'.\Asset::icon('check').' '.(($ePass['paymentWay'] === \payment\MethodLib::ONLINE_CARD and $due === '') ?
					s("Votre abonnement est confirmé et payé") :
					s("Votre abonnement est confirmé")
				).'</h2>';

				$date = $cDelivery->empty() ? NULL : $cDelivery->first()['date'];

				if($date !== NULL) {

					$h .= '<p>';
						if($eSale['shopPoint']->notEmpty()) {
							$h .= s("Première livraison le {date}, à {point}.", ['date' => PassUi::getDate($date), 'point' => encode($eSale['shopPoint']['name'])]);
						} else {
							$h .= s("Première livraison le {date}.", ['date' => PassUi::getDate($date)]);
						}
					$h .= '</p>';

				}

				// Vers www, comme le refus d'un second abonnement (`getRefusal()`)
				$h .= '<a href="'.\user\PassageUi::url(\selling\OrderUi::url($eSale)).'"'.\user\PassageUi::getNavigation().' class="btn btn-transparent">'.s("Voir mon abonnement").'</a>';

			}

		$h .= '</div>';

		return $h.$due;

	}

	/**
	 * Ce que le client a encore à régler, et comment : la somme et sa date en titre, les échéances quand il en reste
	 * plusieurs, puis les coordonnées bancaires d'un virement. Rien une fois l'abonnement réglé ou résilié : l'adresse de la
	 * confirmation reste ouverte. Ce qui reste dû après une carte, un remboursement ou une autre échéance, se règle avec le
	 * producteur. La carte enregistrée prend les échéances : la somme et les dates suffisent.
	 */
	private function getConfirmationDue(Pass $ePass): string {

		if(
			$ePass['canceledAt'] !== NULL or
			$ePass->isNeverPaid() or
			$ePass->getSettledRemaining() === 0.0
		) {
			return '';
		}

		return $this->getDue(
			$ePass,
			$ePass->getSettledRemaining(),
			$ePass['cPayment']->find(fn(Payment $ePayment) => $ePayment['paid'] === FALSE),
			($ePass['paymentWay'] === \payment\MethodLib::TRANSFER) ? \payment\MethodLib::TRANSFER : Offer::DIRECT,
			$ePass->hasCard()
		);

	}

	// `$remaining` à régler en `$cPaymentDue`, chaque échéance avec ce qui lui manque (`missing`)
	private function getDue(Pass $ePass, float $remaining, \Collection $cPaymentDue, string $way, bool $hasCard = FALSE, string $class = 'shop-block'): string {

		$amount = \util\TextUi::money($remaining);

		if($cPaymentDue->empty()) {
			$title = s("{value} à régler", $amount);
		} else if($cPaymentDue->count() > 1) {
			$title = s("{amount} à régler {payments}", ['amount' => $amount, 'payments' => lcfirst(OfferUi::getPaymentsLabel($cPaymentDue->count()))]);
		} else {
			$values = ['amount' => $amount, 'date' => PassUi::getDate($cPaymentDue->first()['dueAt'])];
			$title = ($way === \payment\MethodLib::TRANSFER) ?
				s("{amount} à régler au plus tard le {date}", $values) :
				s("{amount} à régler le {date}", $values);
		}

		$h = '<h2>'.$title.'</h2>';

		$hasSchedule = ($cPaymentDue->count() > 1);

		if($hasSchedule === FALSE and $hasCard) {
			return $h;
		}

		$h .= '<div class="'.$class.'">';

			if($hasSchedule) {
				$h .= '<dl class="shop-summary shop-summary-1">';
					foreach($cPaymentDue as $ePayment) {
						$h .= '<dt>'.ucfirst(PassUi::getDate($ePayment['dueAt'])).'</dt>';
						$h .= '<dd>'.\util\TextUi::money($ePayment['missing']).'</dd>';
					}
				$h .= '</dl>';
			}

			if($hasCard === FALSE) {

				$text = PassUi::getWayText($way, $ePass['payments'], encode($ePass['structure']['name']), $ePass['startAt'], withDue: $ePass['cPayment']->empty());

				$h .= '<p class="mb-0'.($hasSchedule ? ' mt-1' : '').'">'.$text.'</p>';
				$h .= PassUi::getTransferAccount($ePass);

			}

		$h .= '</div>';

		return $h;

	}

	// Les coordonnées de la structure que lit le client d'un lien, sur ses pages et dans son e-mail, et avant lui le producteur
	// qui le partage. Jamais celles d'un membre
	public static function getCoordinates(\structure\Structure $eStructure): array {

		return [
			s("Nom") => encode($eStructure['legalName']),
			s("Adresse") => $eStructure->getLegalAddress('html'),
			s("Adresse e-mail") => encode($eStructure['legalEmail']),
			s("Téléphone") => encode($eStructure['phone']),
		];

	}

	public static function getCoordinatesTitle(\structure\Structure $eStructure): string {
		return s("Coordonnées {value}", \entry\IntentionUi::of(encode($eStructure['name']), lower: FALSE));
	}

	private function getCoordinatesSummary(\structure\Structure $eStructure): string {

		$h = '<dl class="shop-summary shop-summary-1">';
			foreach(self::getCoordinates($eStructure) as $label => $value) {
				$h .= '<dt>'.$label.'</dt>';
				$h .= '<dd>'.$value.'</dd>';
			}
		$h .= '</dl>';

		return $h;

	}

	// Au pied des pages d'un lien, un menu dont le contenu est déjà dans la page
	private function getCoordinatesLink(\structure\Structure $eStructure): string {
		return '<div class="mt-3"><a data-dropdown="top-start">'.self::getCoordinatesTitle($eStructure).'</a><div class="dropdown-list"><div class="dropdown-text">'.$this->getCoordinatesSummary($eStructure).'</div></div></div>';
	}

	// Vrai d'un lien désactivé comme d'un lien mal recopié, que la page ne distingue pas
	public static function getDeadTitle(): string {
		return s("Ce lien ne permet pas de s'abonner.");
	}

	// La tête des pages d'un lien, au nom du producteur, avec les feuilles des composants de la boutique
	public function getLinkHeader(\structure\Structure $eStructure): string {

		\Asset::css('shop', 'shop.css');
		\Asset::css('shop', 'basket.css');

		return \main\DesignUi::getPageHeader(encode($eStructure['name']));

	}

	// Sans compte : le contenu avant la connexion, qu'aucune boutique n'a montré à celui qui ouvre le lien
	public function getLinkAuthenticate(Offer $eOffer, \user\User $eUser): string {
		return $this->getTitle($eOffer).$this->getContent($eOffer).$this->getIdentification($eUser).$this->getCoordinatesLink($eOffer['structure']);
	}

	/**
	 * « Mon abonnement » d'un lien, comme celui de la boutique (`getCreate()`) : ce que le compte n'a pas se demande au
	 * règlement. Seule la première livraison passe dans l'adresse.
	 */
	public function getLinkCreate(Offer $eOffer, ?string $customerRefusal, ?string $refusal, Pass $ePassRunning): string {

		$isRefused = ($customerRefusal !== NULL or $refusal !== NULL);

		$h = $this->getTitle($eOffer, $isRefused === FALSE, $refusal !== 'last');
		$h .= $this->getContent($eOffer);

		if($isRefused) {
			$h .= $this->getRefusal(self::getRefusalText($customerRefusal, $refusal, $ePassRunning), $ePassRunning);
		} else {

			$form = new \util\FormUi();

			$h .= $form->openUrl(OfferShareUi::url($eOffer).'/paiement', ['method' => 'get']);
				$h .= $this->getStarts($form, $eOffer);
				$h .= $this->getValidate($form, $eOffer);
			$h .= $form->close();

		}

		return $h.$this->getCoordinatesLink($eOffer['structure']);

	}

	/**
	 * Le règlement d'un lien, dont l'envoi fait naitre l'abonnement : les échéances de `$ePass`, construit comme l'envoi
	 * l'écrira, le producteur, ce que le compte n'a pas, puis ce que le client engage juste avant le bouton. Ce qu'il lit se
	 * poste pour être comparé à ce que l'offre donne à l'envoi (`PassLib::checkLink()`).
	 */
	public function getLinkPayment(Pass $ePass, \user\User $eUser): string {

		$eOffer = $ePass['offer'];
		$eStructure = $eOffer['structure'];
		$dates = $eOffer['publicDates'];

		$h = $this->getDue($ePass, $ePass['price'], $ePass['cPayment'], Offer::DIRECT, class: 'shop-block mb-2');

		$h .= '<h2>'.self::getCoordinatesTitle($eStructure).'</h2>';
		$h .= '<div class="shop-block mb-2">'.$this->getCoordinatesSummary($eStructure).'</div>';

		$form = new \util\FormUi();

		$h .= $form->openAjax(OfferShareUi::url($eOffer).':doCreate');

			$h .= $this->getLinkUser($form, $eUser);

			$h .= \main\DesignUi::getTitle('h2', encode($eOffer['name']), '<a href="'.OfferShareUi::url($eOffer, $ePass['startAt']).'" class="btn btn-outline-primary">'.\Asset::icon('chevron-left').' '.s("Modifier l'abonnement").'</a>');
			$h .= '<div class="shop-block mb-2">';
				$h .= '<dl class="shop-summary shop-summary-1">';
					$h .= '<dt>'.s("Contenu").'</dt>';
					$h .= '<dd>'.self::getContentLine($eOffer).'</dd>';
					$h .= '<dt>'.s("Livraisons").'</dt>';
					$h .= '<dd>'.self::getDeliveries($eOffer).'</dd>';
					if($dates !== []) {
						$h .= '<dt>'.s("Première livraison").'</dt>';
						$h .= '<dd>'.ucfirst(PassUi::getDate($dates[0])).'</dd>';
						$h .= '<dt>'.s("Dernière livraison").'</dt>';
						$h .= '<dd>'.ucfirst(PassUi::getDate(last($dates))).'</dd>';
					}
					$h .= '<dt>'.s("Prix de l'abonnement").'</dt>';
					$h .= '<dd>'.\util\TextUi::money($ePass['price']).'</dd>';
				$h .= '</dl>';
			$h .= '</div>';

			// Une offre au nombre de livraisons n'en a pas
			if($ePass['startAt'] !== NULL) {
				$h .= $form->hidden('startAt', $ePass['startAt']);
			}

			$h .= $form->hiddens($ePass['conditions']);

			$h .= $form->submit(self::getCommit($ePass['price']), ['class' => 'btn btn-lg btn-secondary']);

		$h .= $form->close();

		return $h;

	}

	// Le téléphone et l'adresse, seulement quand le compte ne les a pas
	private function getLinkUser(\util\FormUi $form, \user\User $eUser): string {

		$fields = '';

		if($eUser['phone'] === NULL) {
			$fields .= $form->group(s("Téléphone"), $form->dynamicField($eUser, 'phone'), nested: TRUE);
		}

		if($eUser->hasDeliveryAddress() === FALSE) {
			$fields .= '<div class="form-control-block" data-wrapper="deliveryAddress deliveryAddressMandatory">'.$form->address('delivery', $eUser).'</div>';
		}

		return ($fields === '') ? '' : '<h2>'.s("Mes coordonnées de livraison").'</h2><div class="shop-block mb-2">'.$fields.'</div>';

	}

	public function getLinkConfirmation(\selling\Sale $eSale, Pass $ePass, \Collection $cDelivery): string {
		return $this->getConfirmation($eSale, $ePass, $cDelivery, NULL).$this->getCoordinatesLink($ePass['structure']);
	}

	/**
	 * Le décompte d'un abonnement côté client (`PassLib::fillNext()`), sur sa carte de l'espace client et sur sa commande.
	 * Tant qu'une livraison reste à faire, quel que soit l'état de l'abonnement, ce qui reste se lit sous la prochaine
	 * livraison, ou sous « Livraisons » quand aucune date à venir ne la donne (un carnet, des livraisons dues à des dates
	 * passées). Quand il ne reste rien, les livraisons faites d'un abonnement résilié. Puis la dernière livraison.
	 */
	public static function getFigures(Pass $ePass): array {

		$figures = [];

		if($ePass['left'] === 0) {

			if($ePass['status'] === Pass::CANCELED and $ePass['total'] > 0) {
				$figures[] = \main\DesignUi::getDeckFigure(s("Livraisons"), s("{value} sur {total}", ['value' => $ePass['done'], 'total' => $ePass['total']]));
			}

		} else if($ePass['nextRank'] !== NULL and $ePass['nextDate'] !== NULL) {

			// La prochaine est la dernière par son rang, deux livraisons pouvant tomber le même jour
			if($ePass['nextRank'] === $ePass['total']) {
				return [\main\DesignUi::getDeckFigure(s("Dernière livraison"), ucfirst(PassUi::getDate($ePass['lastDate'])), [self::getLeft($ePass)])];
			}

			$figures[] = \main\DesignUi::getDeckFigure(s("Prochaine livraison"), ucfirst(PassUi::getDate($ePass['nextDate'])), [self::getLeft($ePass)]);

		} else {
			$figures[] = \main\DesignUi::getDeckFigure(s("Livraisons"), self::getLeft($ePass));
		}

		if($ePass['lastDate'] !== NULL) {
			$figures[] = \main\DesignUi::getDeckFigure(s("Dernière livraison"), ucfirst(PassUi::getDate($ePass['lastDate'])));
		}

		return $figures;

	}

	// Ce qui reste à livrer, et combien de ces livraisons tombent à une date passée sans que le producteur les ait marquées
	// livrées (`Delivery::isLate()`) : le client a pu recevoir son panier, la phrase ne dit que la date. Quand c'est tout le
	// reste, un « dont » compterait le reste comme une part de lui-même
	private static function getLeft(Pass $ePass): string {

		$h = p("{value} restante sur {total}", "{value} restantes sur {total}", $ePass['left'], ['total' => $ePass['total']]);

		if($ePass['late'] === $ePass['left']) {
			$h .= ', '.p("à une date passée", "à des dates passées", $ePass['late']);
		} else if($ePass['late'] > 0) {
			$h .= ', '.p("dont {value} à une date passée", "dont {value} à des dates passées", $ePass['late']);
		}

		return $h;

	}

	/**
	 * Les abonnements de l'espace client, avant les boutiques (`\main\HomeUi::getCustomerSpace()`), dans la forme de
	 * « Mon AMAP ». Chaque carte ouvre la commande de souscription, que le client voit déjà (`Sale::canCustomer()`).
	 * Les souscriptions en ligne que le client n'a pas confirmées (`PassLib::getBasketsByUser()`) viennent en tête.
	 */
	public function getHome(\Collection $cPass, \Collection $cSaleBasket): string {

		if($cPass->empty() and $cSaleBasket->empty()) {
			return '';
		}

		$h = '<h2>'.p("Mon abonnement", "Mes abonnements", $cPass->count() + $cSaleBasket->count()).'</h2>';

		$h .= '<div class="util-cards util-cards-2 mb-2">';

			foreach($cSaleBasket as $eSale) {
				$h .= $this->getHomeBasket($eSale);
			}

			foreach($cPass as $ePass) {

				$figures = self::getFigures($ePass);

				// La carte d'un abonnement en cours ne porte pas d'état, sauf résilié
				$aside = ($ePass->getStatusShown() === Pass::ACTIVE) ? NULL : PassUi::getStatus($ePass);

				$h .= '<a href="/commande/'.$ePass['sale']['id'].'" class="util-deck util-deck-aside-below-xs-down">';

					$h .= \main\DesignUi::getDeckHeadVisual(
						self::getRealLogo($ePass['structure']),
						encode($ePass['offer']['name']),
						encode($ePass['structure']['name']),
						'chevron-right',
						$aside
					);

					if($figures !== []) {
						$h .= '<div class="util-deck-band">';
							$h .= '<div class="util-deck-figures">'.implode('', $figures).'</div>';
						$h .= '</div>';
					}

				$h .= '</a>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * La souscription à confirmer, dans la forme d'une demande d'adhésion de l'espace client
	 * (`\amap\HomeUi::getRequests()`) : elle se reprend au choix du règlement, sur la page de la boutique, et l'abandon
	 * annule la vente au panier. Un carnet n'a pas de date de livraison avant la première.
	 */
	protected function getHomeBasket(\selling\Sale $eSale): string {

		$eOffer = $eSale['eOffer'];

		$amount = '<b>'.\util\TextUi::money($eSale['priceIncludingVat']).'</b>';

		$text = [
			encode($eSale['structure']['name']),
			$eOffer->isCount() ?
				s("{amount} à régler", ['amount' => $amount]) :
				s("{amount} à régler, première livraison le {date}", ['amount' => $amount, 'date' => PassUi::getDate($eSale['deliveredAt'])])
		];

		$h = '<div class="util-deck util-deck-aside-below-xs-down">';

			$h .= \main\DesignUi::getDeckHeadVisual(
				self::getRealLogo($eSale['structure']),
				encode($eOffer['name']),
				$text,
				'',
				'<span class="badge badge-neutral badge-dot">'.s("À confirmer").'</span>'
			);

			$h .= '<div class="util-deck-band util-deck-band-doors">';
				$h .= '<a href="'.self::url($eSale['shop'], $eOffer, '/paiement').'" class="btn btn-sm btn-commercialisation">'.s("Confirmer mon abonnement").'</a>';
				$h .= '<a data-ajax="/pass/basket:doCancel" post-id="'.$eSale['id'].'" data-confirm="'.s("Abandonner cette souscription ? Vous n'avez rien payé.").'">'.s("Abandonner").'</a>';
			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

}
?>
