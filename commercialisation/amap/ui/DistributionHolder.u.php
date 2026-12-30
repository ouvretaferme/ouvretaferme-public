<?php
namespace amap;

/**
 * Le producteur annule ou reporte sa livraison (G9-21, planche glacon-9 thème 7, planche « Reporter
 * une livraison » du 25/11) : les panneaux ouverts depuis la roue de sa distribution dépliée.
 */
class DistributionHolderUi {

	public function __construct() {
		\Asset::js('amap', 'distribution.js');
	}

	public static function urlCancel(Producer $eProducer, Distribution $eDistribution): string {
		return '/amap/index:cancelDelivery?id='.$eProducer['producer']['id'].'&producer='.$eProducer['id'].'&distribution='.$eDistribution['id'];
	}

	/**
	 * Le corps commun de l'annulation, celui du bureau (`DistributionUi::getCancelForm()`) : le
	 * producteur lit ce que chaque souscription perd avant de cliquer, et où partent les paniers
	 * reportés sur la date, qui restent dus (G11-05). Lui seul écrit un mot aux adhérents, et lit qui
	 * reçoit l'e-mail, là où le bureau choisit de prévenir. Le titre nomme le geste, et la tête ne
	 * dit que ce qu'il a de définitif : la colonne « Déduit » et son total disent déjà la déduction.
	 */
	public function cancel(DistributionHolder $eDistributionHolder, bool $help = FALSE): \Panel {

		$eDistribution = $eDistributionHolder['distribution'];
		$eProducer = $eDistributionHolder['producer'];

		$title = HelpUi::getTitle(s("Annuler ma livraison du {value}", lcfirst(DistributionUi::getDistributionTitle($eDistribution))), 'holder-cancel', $help);
		$subTitle = DistributionUi::getCancelSubtitle($eDistributionHolder['contracts'], $eDistributionHolder['customers']);

		if($eDistributionHolder['cSaleBlocking']->notEmpty()) {

			return new \Panel(
				id: 'panel-amap-distribution-holder-cancel',
				title: $title,
				subTitle: $subTitle,
				body: '<p>'.s("Cette livraison ne peut pas être annulée.").' '.AlertUi::getSalesByCustomer($eDistributionHolder['cSaleBlocking'], regularize: TRUE, link: TRUE).'</p>'
			);

		}

		$form = new \util\FormUi();

		$head = $form->hidden('id', $eProducer['producer']);
		$head .= $form->hidden('producer', $eProducer);
		$head .= $form->hidden('distribution', $eDistribution);

		if($eDistributionHolder['contracts'] === []) {
			$head .= '<p>'.s("Aucun adhérent n'est engagé sur cette date.").'</p>';
		}

		$head .= '<p>'.s("Une livraison annulée ne peut pas être rétablie.").'</p>';

		$notify = self::getOrdersWithdrawn($eDistributionHolder);
		$notify .= $form->dynamicGroup($eDistributionHolder, 'message');
		$notify .= '<p class="util-helper">'.self::getNotified($eDistributionHolder).'</p>';

		$h = new DistributionUi()->getCancelForm($form, '/amap/index:doCancelDelivery', $head, $eDistributionHolder['cSubscriptionDistributionDeducted'], $eDistributionHolder['amountDeducted'], $eDistributionHolder['cSubscriptionDistributionFollowing'], new \Collection(), $notify, s("Annuler ma livraison"), withContract: $eDistributionHolder['withContract'], side: Contract::PRODUCER);

		return new \Panel(
			id: 'panel-amap-distribution-holder-cancel',
			title: $title,
			subTitle: $subTitle,
			body: $h
		);

	}

	public static function urlPostpone(Producer $eProducer, Distribution $eDistribution): string {
		return '/amap/index:postponeDelivery?id='.$eProducer['producer']['id'].'&producer='.$eProducer['id'].'&distribution='.$eDistribution['id'];
	}

	/**
	 * Le producteur reporte sa livraison (planche « Reporter une livraison », validée le 25/11) : le
	 * corps de l'annulation (`DistributionUi::getCancelForm()`), où la liste des dates et ce que chaque
	 * adhérent reçoit le jour choisi (`getPostponeHead()`) prennent la place du tableau des déductions.
	 * Le mot aux adhérents et les destinataires sont ceux de l'annulation : le bureau est en copie.
	 */
	public function postpone(DistributionHolder $eDistributionHolder, bool $help = FALSE): \Panel {

		$eDistribution = $eDistributionHolder['distribution'];
		$eProducer = $eDistributionHolder['producer'];

		$form = new \util\FormUi();

		$head = $form->hidden('id', $eProducer['producer']);
		$head .= $form->hidden('producer', $eProducer);
		$head .= $form->hidden('distribution', $eDistribution);

		return new \Panel(
			id: 'panel-amap-distribution-holder-postpone',
			title: HelpUi::getTitle(s("Reporter ma livraison du {value}", lcfirst(DistributionUi::getDistributionTitle($eDistribution))), 'holder-postpone', $help),
			subTitle: DistributionUi::getCancelSubtitle($eDistributionHolder['contracts'], $eDistributionHolder['customers']),
			body: self::getPostponeForm($form, '/amap/index:doPostponeDelivery', $head, $eDistributionHolder, s("Vos distributions"), self::urlPostpone($eProducer, $eDistribution), self::getNotified($eDistributionHolder), s("Reporter ma livraison"), regularize: TRUE, side: Contract::PRODUCER)
		);

	}

	/**
	 * Le corps du report, le même chez le producteur et au bureau (`DistributionUi::postpone()`) :
	 * `$head` porte les champs cachés de la route et ce qui précède, `$groupHeld` nomme les dates que
	 * le producteur tient, `$url` le panneau à rouvrir sur la date choisie, et `$notified` qui reçoit
	 * l'e-mail. Une livraison qui ne peut pas être reportée le dit, sans bouton, sous `$head`, qui garde
	 * au bureau le choix d'un autre producteur de la date ; quand c'est une vente de la date choisie qui
	 * retient le report, les autres dates restent proposées. Seul le producteur lit de régulariser ses
	 * ventes (`$regularize`). Faute de date où la reporter, `$urlDates`, que
	 * seul le bureau passe, mène à la pose de nouvelles dates ; le producteur lit l'état seul.
	 */
	public static function getPostponeForm(\util\FormUi $form, string $page, string $head, DistributionHolder $eDistributionHolder, string $groupHeld, string $url, string $notified, string $submit, ?string $urlDates = NULL, bool $regularize = FALSE, string $side = Contract::AMAP): string {

		// Le panneau sans date ni bouton garde dans un champ caché le mot déjà écrit, que le choix d'un autre
		// producteur ou d'une autre date reporte dans le panneau suivant (`AmapDistribution.refreshPostpone()`).
		$getRefused = fn(string $head, string $refused) => $form->openAjax($page).$head.$form->hidden('message', '').'<p>'.$refused.'</p>'.$form->close();

		if($eDistributionHolder['ordered'] or $eDistributionHolder['cSaleBlocking']->notEmpty() or $eDistributionHolder['cDistributionHost']->empty()) {

			if($eDistributionHolder['ordered']) {
				$refused = s("Une livraison de commandes par date ne peut pas être reportée, ses produits sont ceux du jour.");
			} else if($eDistributionHolder['cSaleBlocking']->notEmpty()) {
				$refused = s("Cette livraison ne peut pas être reportée.").' '.AlertUi::getSalesByCustomer($eDistributionHolder['cSaleBlocking'], regularize: $regularize, link: $regularize);
			} else if($urlDates !== NULL) {
				$refused = s("<link>Posez de nouvelles dates</link> pour pouvoir reporter cette livraison.", ['link' => '<a href="'.$urlDates.'">']);
			} else {
				$refused = s("Vous ne pouvez reporter cette livraison sur aucune distribution à venir.");
			}

			return $getRefused($head, $refused);

		}

		$head .= self::getPostponeHead($form, $eDistributionHolder, $groupHeld, $url, $side);

		if($eDistributionHolder['cSaleHostBlocking']->notEmpty()) {
			return $getRefused($head, s("Cette livraison ne peut pas être reportée sur cette distribution.").' '.AlertUi::getSalesByCustomer($eDistributionHolder['cSaleHostBlocking'], regularize: $regularize, link: $regularize));
		}

		$notify = self::getOrdersWithdrawn($eDistributionHolder);
		$notify .= $form->dynamicGroup($eDistributionHolder, 'message');
		$notify .= '<p class="util-helper">'.$notified.'</p>';

		return new DistributionUi()->getCancelForm($form, $page, $head, new \Collection(), 0.0, new \Collection(), new \Collection(), $notify, $submit);

	}

	/**
	 * La phrase de tête, la liste des dates, celles que le producteur tient d'abord, et, la date
	 * choisie, ce que chaque adhérent y reçoit. Aucune date n'est choisie d'office : le panneau se
	 * rouvre sur celle que l'on choisit (`AmapDistribution.refreshPostpone()`). Une date choisie dont une
	 * vente retient le report n'annonce rien : la liste reste seule, et le refus la suit.
	 */
	protected static function getPostponeHead(\util\FormUi $form, DistributionHolder $eDistributionHolder, string $groupHeld, string $url, string $side): string {

		$h = '';

		if($eDistributionHolder['cSubscriptionDistributionEngaged']->empty()) {
			$h .= '<p>'.s("Aucun adhérent n'est engagé sur cette date.").'</p>';
		} else if($eDistributionHolder['cSaleHostBlocking']->empty()) {

			$h .= '<p>';
				$h .= s("Chaque adhérent reçoit le panier reporté le jour choisi, au même prix.");
				if($eDistributionHolder['sales'] > 0) {
					$h .= ' '.p("La vente déjà créée est annulée, et son panier passe aux ventes du jour choisi.", "Les {value} ventes déjà créées sont annulées, et leurs paniers passent aux ventes du jour choisi.", $eDistributionHolder['sales']);
				}
			$h .= '</p>';

		}

		if($eDistributionHolder['cSaleHostBlocking']->empty()) {
			$h .= '<p>'.s("Une livraison reportée ne peut pas être rétablie.").'</p>';
		}

		$groups = [
			['label' => $groupHeld, 'values' => []],
			['label' => s("Autres distributions de l'AMAP"), 'values' => []]
		];

		foreach($eDistributionHolder['cDistributionHost'] as $distributionId => $eDistributionHost) {
			$groups[$eDistributionHost['held'] ? 0 : 1]['values'][$distributionId] = DistributionUi::getDistributionTitle($eDistributionHost);
		}

		$groups = array_values(array_filter($groups, fn(array $group) => $group['values'] !== []));

		$h .= $form->group(
			s("Reporter la livraison sur"),
			$form->select('postponedTo', $groups, $eDistributionHolder['eDistributionHost']->empty() ? NULL : $eDistributionHolder['eDistributionHost']['id'], [
				'group' => TRUE,
				'onchange' => 'AmapDistribution.refreshPostpone(this)',
				'data-url' => $url
			])
		);

		if($eDistributionHolder['received'] !== [] and $eDistributionHolder['cSaleHostBlocking']->empty()) {
			$h .= self::getPostponeReceived($eDistributionHolder['received'], $eDistributionHolder['eDistributionHost'], $eDistributionHolder['withContract'], $side);
		}

		return $h;

	}

	/**
	 * Ce que chaque adhérent reçoit le jour choisi, ses paniers des deux dates, dans le tableau des
	 * déductions de l'annulation (`DistributionUi::getCancelDeducted()`) : deux écrans du même
	 * panneau ne disent pas la même chose de deux façons. Le contrat se tait comme dans ce tableau.
	 *
	 * @param array<int, array{subscription: Subscription, number: float}> $received
	 */
	protected static function getPostponeReceived(array $received, Distribution $eDistributionHost, bool $withContract, string $side): string {

		$h = '<div class="util-table util-table-even amap-cancel-subscriptions mb-2">';

			$h .= '<div class="util-table-head">';
				$h .= '<div>'.s("Adhérent").'</div>';
				$h .= '<div class="text-end">'.s("Reçoit le {value}", lcfirst(DistributionUi::getDistributionTitle($eDistributionHost))).'</div>';
			$h .= '</div>';

			foreach($received as ['subscription' => $eSubscription, 'number' => $number]) {

				$h .= '<div class="util-table-row">';
					$h .= '<div>';
						$h .= encode($eSubscription->getCustomerNamed($side)->getName());
						if($withContract) {
							$h .= '<div class="util-annotation">'.encode($eSubscription['contract']['name']).'</div>';
						}
					$h .= '</div>';
					$h .= '<div class="text-end">'.ContractProductUi::getNameQuantity($eSubscription['product'], $number).'</div>';
				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Qui reçoit l'e-mail du geste : les adhérents prévenus, les clients dont la commande est annulée,
	 * puis le bureau en copie, et ceux qu'il n'atteint pas faute d'adresse, nommés pour que le
	 * producteur les prévienne autrement. Plusieurs adhérents se comptent quand le tableau des
	 * déductions les nomme déjà (`notifiedAreDeducted`), et se nomment sinon.
	 */
	protected static function getNotified(DistributionHolder $eDistributionHolder): string {

		$unreachable = DistributionUi::getUnreachable($eDistributionHolder['cCustomerUnreachable'], $eDistributionHolder['cCustomerOrderUnreachable']);

		$recipients = DistributionUi::getRecipients($eDistributionHolder['cCustomerNotified'], $eDistributionHolder['cCustomerOrderNotified'], $eDistributionHolder['cCustomerSecond'], named: $eDistributionHolder['notifiedAreDeducted'] === FALSE);
		$recipients[] = $recipients ? s("le bureau de l'AMAP") : s("Le bureau de l'AMAP");

		return DistributionUi::getNotified($recipients).(($unreachable === '') ? '' : ' '.$unreachable);

	}

	/** Les commandes de la boutique que l'annulation ou le report annule, rien quand il n'y en a pas. */
	protected static function getOrdersWithdrawn(DistributionHolder $eDistributionHolder): string {

		return DistributionUi::getWithdrawnPresentation(
			($eDistributionHolder['orders'] > 0) ? DistributionUi::getOrdersWithdrawn($eDistributionHolder['orders']) : ''
		);

	}

	public static function p(string $property): \PropertyDescriber {

		$d = DistributionHolder::model()->describer($property, [
			'message' => s("Message"),
			'contentQuantities' => s("Montrer les quantités aux adhérents")
		]);

		switch($property) {

			case 'message' :
				$d->field = 'textarea';
				$d->attributes = ['rows' => 3];
				break;

		}

		return $d;

	}

}
?>
