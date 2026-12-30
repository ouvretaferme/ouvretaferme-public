<?php
namespace pass;

/**
 * Les e-mails d'une échéance au client : celui du jour de l'échéance, puis les deux relances que le producteur envoie
 * depuis la fiche. Les relances reprennent celles d'une facture (`\mail\Customize::SALE_REMINDER_PRIVATE` et
 * `SALE_REMINDER_SECOND_PRIVATE`), sans pièce jointe : la facture est celle de l'abonnement, pas d'une échéance.
 */
class MailUi {

	/**
	 * L'e-mail de l'échéance, avec la liste des échéances de l'abonnement, réglées ou non, puis ce qui reste à livrer. Il
	 * part le jour de l'échéance, ou plus tard quand il attendait l'issue du débit de la carte
	 * (`PaymentLib::emailCardResult()`). En une fois, il parle de l'abonnement et non d'une échéance (`getDueOnceMail()`,
	 * `getDueCountMail()`).
	 *
	 * @param Pass $ePass L'abonnement passé par `PaymentLib::fill()` et `PaymentLib::fillDue()`
	 */
	// `$debited` : le montant débité ce matin sur la carte de l'abonnement, qui peut être plus bas que l'échéance
	public static function getDueMail(Pass $ePass, Payment $ePayment, ?float $debited = NULL): array {

		$ePass->expects(['structure', 'offer' => ['name'], 'cPayment', 'total', 'left', 'paymentWay', 'transferAccount']);

		if($ePass->isPaidOnce()) {
			return $ePass['offer']->isCount() ? self::getDueCountMail($ePass, $ePayment) : self::getDueOnceMail($ePass, $ePayment);
		}

		$eStructure = $ePass['structure'];

		$items = [];

		foreach($ePass['cPayment'] as $ePaymentItem) {

			$today = ($ePaymentItem['dueAt'] === \Clock::date());

			$label = s("{rank}, {date}", [
				'rank' => PassUi::getPaymentRank($ePaymentItem['position']),
				'date' => $today ? s("aujourd'hui") : PassUi::getDate($ePaymentItem['dueAt'])
			]);

			if($ePaymentItem['paid']) {
				$value = s("{value} payés", \util\TextUi::money($ePaymentItem['amount']));
			} else if($ePaymentItem->is($ePayment)) {
				$value = $ePaymentItem->isCardUnconfirmed() ?
					s("{value}, débit à confirmer", \util\TextUi::money($ePaymentItem['amount'])) :
					s("{value} à régler", \util\TextUi::money($ePaymentItem['amount']));
			} else {
				$value = \util\TextUi::money($ePaymentItem['amount']);
			}

			$items[] = [$label, $value];

		}

		$title = s("Échéance de votre abonnement {value}", $ePass['offer']['name']);

		$due = ($ePayment['dueAt'] === \Clock::date()) ?
			s("La @rank de votre abonnement @offer tombe aujourd'hui, @day.") :
			s("La @rank de votre abonnement @offer tombait le @day.");

		if($debited !== NULL) {

			$template = s("Bonjour,

{due} Le débit de @debited sur la carte que vous avez enregistrée pour cet abonnement a abouti.
@items{left}

Cordialement,
@structure", ['due' => $due, 'left' => self::getLeftParagraph($ePass)]);

		} else if($ePayment->isCardUnconfirmed()) {

			// Le débit a pu aboutir : la régler au retrait la ferait payer deux fois
			$template = s("Bonjour,

{due} Son montant est de @amount.
{unconfirmed}
@items{left}

Cordialement,
@structure", ['due' => $due, 'unconfirmed' => PassUi::getCardUnconfirmed(), 'left' => self::getLeftParagraph($ePass)]);

		} else {

			$template = s("Bonjour,

{due} Son montant est de @amount.
{way}
@items{left}

Cordialement,
@structure", ['due' => $due, 'way' => self::getDueWay($ePass, "\n"), 'left' => self::getLeftParagraph($ePass)]);

		}

		$variables = self::getVariables($ePass, $ePayment) + [
			'day' => PassUi::getDate($ePayment['dueAt']),
			'debited' => ($debited === NULL) ? NULL : \util\TextUi::money($debited),
			'items' => rtrim(\main\MailStructureUi::getItemsText($items)),
			'left' => self::getLeft($ePass),
		];

		$blocks = [
			'items' => \main\MailStructureUi::getItems($items, s("Vos échéances")),
		];

		self::addTransfer($ePass, $variables, $blocks);

		return \main\MailStructureUi::formatTemplate($eStructure, $title, $template, $variables, $blocks);

	}

	/**
	 * L'e-mail de cagnotte basse d'un abonnement réglé par la cagnotte : ce qui manque, puis le solde quand la structure le
	 * montre à ses clients (`walletPublic`), les parts dues et les deux prochaines livraisons, et ce qui reste à livrer. Le bouton de recharge ne paraît que si le client peut
	 * recharger par carte depuis son compte, sinon une phrase renvoie au retrait du panier, comme l'e-mail d'échéance.
	 *
	 * @param Pass $ePass L'abonnement passé par `PaymentLib::fillWalletLow()` et `PassLib::fillNext()`
	 */
	public static function getWalletLowMail(Pass $ePass): array {

		$ePass->expects(['structure', 'offer' => ['name'], 'customer', 'cDeliveryWallet', 'walletBalance', 'walletPublic', 'walletMissing', 'walletRefill', 'total', 'left']);

		$eStructure = $ePass['structure'];

		$items = $ePass['walletPublic'] ?
			[[s("Solde"), \util\TextUi::money($ePass['walletBalance'])]] :
			[];

		foreach($ePass['cDeliveryWallet'] as $eDelivery) {

			$label = ($eDelivery['date'] === NULL) ?
				PassUi::getRank($eDelivery['rank']) :
				s("{rank}, {date}", ['rank' => PassUi::getRank($eDelivery['rank']), 'date' => PassUi::getDate($eDelivery['date'])]);

			$value = $eDelivery['walletDue'] ?
				s("{value} à régler", \util\TextUi::money($eDelivery['walletAmount'])) :
				\util\TextUi::money($eDelivery['walletAmount']);

			$items[] = [$label, $value];

		}

		$title = s("La cagnotte de votre abonnement {value}", $ePass['offer']['name']);

		$variables = [
			'offer' => encode($ePass['offer']['name']),
			'missing' => \util\TextUi::money($ePass['walletMissing']),
			'structure' => encode($eStructure['name']),
			'items' => rtrim(\main\MailStructureUi::getItemsText($items)),
			'left' => self::getLeft($ePass),
		];

		$blocks = [
			'items' => \main\MailStructureUi::getItems($items, s("Votre cagnotte")),
		];

		if($ePass['walletRefill']) {

			$url = \Lime::getUrl().'/payment/wallet:refill?id='.$ePass['customer']['id'];

			$template = s("Bonjour,

Votre cagnotte ne couvre plus vos prochaines livraisons de l'abonnement @offer. Il y manque @missing.
@items{left}
@refill

Cordialement,
@structure", ['left' => self::getLeftParagraph($ePass, "\n")]);

			$variables['refill'] = s("Recharger ma cagnotte")."\n".$url;
			$blocks['refill'] = \main\MailStructureUi::getAction(s("Recharger ma cagnotte"), $url);

		} else {

			$template = s("Bonjour,

Votre cagnotte ne couvre plus vos prochaines livraisons de l'abonnement @offer. Il y manque @missing.
Vous pouvez la recharger au retrait de votre panier.
@items{left}

Cordialement,
@structure", ['left' => self::getLeftParagraph($ePass)]);

		}

		return \main\MailStructureUi::formatTemplate($eStructure, $title, $template, $variables, $blocks);

	}

	/**
	 * L'e-mail du jour d'un abonnement réglé en une fois, sans la liste des échéances, qui n'en aurait qu'une. Il ne part que
	 * le jour même, la carte ne débitant pas ces abonnements. Réglé en partie, il dit ce qui reste. Un nombre de livraisons a
	 * le sien (`getDueCountMail()`).
	 */
	private static function getDueOnceMail(Pass $ePass, Payment $ePayment): array {

		$amount = ($ePayment['missing'] < $ePayment['amount']) ?
			s("Il vous reste @amount à régler.") :
			s("Son montant est de @amount.");

		$title = self::getDueOnceTitle($ePass);

		$template = s("Bonjour,

Votre abonnement @offer est à régler aujourd'hui, @day. {amount}
{way}{left}

Cordialement,
@structure", ['amount' => $amount, 'way' => self::getDueWay($ePass), 'left' => self::getLeftParagraph($ePass)]);

		$variables = self::getVariables($ePass, $ePayment) + [
			'day' => PassUi::getDate($ePayment['dueAt']),
			'left' => self::getLeft($ePass),
		];

		$blocks = [];

		self::addTransfer($ePass, $variables, $blocks);

		return \main\MailStructureUi::formatTemplate($ePass['structure'], $title, $template, $variables, $blocks);

	}

	/**
	 * L'e-mail d'un nombre de livraisons réglé en une fois, dont l'échéance nait avec la première livraison faite. Il part le
	 * jour où elle est marquée ou le lendemain (`PaymentLib::isCountEmailLate()`), et ne nomme aucun jour : la date
	 * enregistrée est celle du geste, pas toujours celle où le client a reçu son panier.
	 */
	private static function getDueCountMail(Pass $ePass, Payment $ePayment): array {

		$received = ($ePass['total'] === 1) ?
			s("Vous avez reçu la livraison de votre abonnement @offer.") :
			s("Vous avez reçu la première livraison de votre abonnement @offer.");

		$isPartial = ($ePayment['missing'] < $ePayment['amount']);

		$settle = ($ePass['paymentWay'] === \payment\MethodLib::TRANSFER) ?
			($isPartial ? s("Vous pouvez maintenant régler les @amount restants par virement bancaire.") : s("Vous pouvez maintenant régler cet abonnement de @amount par virement bancaire.")).self::getTransferParagraph($ePass) :
			($isPartial ? s("Vous pouvez maintenant régler les @amount restants, directement avec @structure.") : s("Vous pouvez maintenant régler cet abonnement de @amount, directement avec @structure."));

		$template = s("Bonjour,

{received} {settle}{left}

Cordialement,
@structure", ['received' => $received, 'settle' => $settle, 'left' => self::getLeftParagraph($ePass)]);

		$variables = self::getVariables($ePass, $ePayment) + [
			'left' => self::getLeft($ePass),
		];

		$blocks = [];

		self::addTransfer($ePass, $variables, $blocks);

		return \main\MailStructureUi::formatTemplate($ePass['structure'], self::getDueOnceTitle($ePass), $template, $variables, $blocks);

	}

	private static function getDueOnceTitle(Pass $ePass): string {
		return s("Règlement de votre abonnement {value}", $ePass['offer']['name']);
	}

	/**
	 * Comment régler l'échéance du jour, ou l'abonnement en une fois : le mode choisi en boutique, un virement avec ses
	 * coordonnées bancaires. Au retrait du panier quand le producteur a ajouté l'abonné lui-même (`paymentWay` NULL).
	 * `$after` sépare les coordonnées de la liste qui les suit dans la version texte.
	 */
	private static function getDueWay(Pass $ePass, string $after = ''): string {

		$isOnce = $ePass->isPaidOnce();

		return match($ePass['paymentWay']) {
			NULL => $isOnce ? s("Vous pouvez le régler au retrait de votre panier.") : s("Vous pouvez la régler au retrait de votre panier."),
			\payment\MethodLib::TRANSFER => ($isOnce ? s("Vous pouvez le régler par virement bancaire.") : s("Vous pouvez la régler par virement bancaire.")).self::getTransferParagraph($ePass, $after),
			default => $isOnce ? s("Vous pouvez le régler directement avec @structure.") : s("Vous pouvez la régler directement avec @structure."),
		};

	}

	// Sous la phrase d'un virement, la ligne `@transfer` des coordonnées bancaires (`addTransfer()`), rien quand elles manquent
	private static function getTransferParagraph(Pass $ePass, string $after = ''): string {
		return ($ePass['transferAccount'] === NULL) ? '' : "\n\n@transfer".$after;
	}

	/**
	 * Les coordonnées bancaires d'un virement attendu, que le producteur imprime sur ses factures. À poser après toutes les
	 * autres variables, dont le nom peut se lire dans les coordonnées, au milieu d'une adresse e-mail : le gabarit remplace
	 * chacune à son tour (`MailStructureUi::convertTemplate()`).
	 */
	private static function addTransfer(Pass $ePass, array &$variables, array &$blocks): void {

		if($ePass['transferAccount'] === NULL) {
			return;
		}

		$label = OfferUi::getWayLabel(\payment\MethodLib::TRANSFER);
		$account = new \editor\ReadorFormatterUi()->getFromXml($ePass['transferAccount'], ['isEmail' => TRUE]);

		$variables['transfer'] = $label."\n".rtrim($account);
		$blocks['transfer'] = \main\MailStructureUi::getPanel($label, $account);

	}

	/**
	 * La 1re ou la 2e relance d'une échéance passée et non réglée. En une fois, elle parle de l'abonnement et dit ce qui
	 * reste à régler, une partie ayant pu être encaissée (`getAmount()`).
	 */
	public static function getReminderMail(Pass $ePass, Payment $ePayment, string $reminder): array {

		$ePass->expects(['structure', 'offer' => ['name']]);

		$eStructure = $ePass['structure'];
		$isPaidOnce = $ePass->isPaidOnce();

		$variables = self::getVariables($ePass, $ePayment) + [
			'dueDate' => \util\DateUi::textual($ePayment['dueAt']),
		];

		switch($reminder) {

			case \selling\Invoice::REMINDER_FIRST :

				$title = s("Relance de paiement pour votre abonnement {value}", $ePass['offer']['name']);

				$template = $isPaidOnce ? s("Bonjour,

Votre abonnement @offer était à régler le @dueDate, et il vous reste @amount à régler.

Nous vous prions de bien vouloir régulariser la situation.
Si vous l'avez déjà réglé, vous pouvez ignorer cette relance.

Cordialement,
@structure") : s("Bonjour,

Nous sommes toujours en attente de paiement pour la @rank de votre abonnement @offer, d'un montant de @amount.
Cette échéance était fixée au @dueDate.

Nous vous prions de bien vouloir régulariser la situation.
Si vous avez déjà réglé cette échéance, vous pouvez ignorer cette relance.

Cordialement,
@structure");

				break;

			case \selling\Invoice::REMINDER_SECOND :

				$ePayment->expects(['remindedAt']);

				$title = s("Deuxième relance pour votre abonnement {value}", $ePass['offer']['name']);

				$template = $isPaidOnce ? s("Bonjour,

Nous vous avons envoyé une relance le @reminded pour votre abonnement @offer. Il était à régler le @dueDate, et il vous reste toujours @amount à régler.

Nous vous demandons de régler votre abonnement sans attendre.
Si vous l'avez réglé entre-temps, vous pouvez ignorer cette relance.

Cordialement,
@structure") : s("Bonjour,

Nous vous avons envoyé une relance le @reminded pour la @rank de votre abonnement @offer, d'un montant de @amount, et nous n'avons toujours pas reçu son règlement.
Cette échéance était fixée au @dueDate.

Nous vous demandons de régler cette échéance sans attendre.
Si vous avez réglé cette échéance entre-temps, vous pouvez ignorer cette relance.

Cordialement,
@structure");

				$variables['reminded'] = \util\DateUi::textual($ePayment['remindedAt']);

				break;

		}

		return \main\MailStructureUi::formatTemplate($eStructure, $title, $template, $variables);

	}

	/**
	 * L'e-mail que le producteur envoie depuis la fiche pour demander au client d'enregistrer sa carte, avec le lien
	 * vers la page de la carte, sous sa commande (`PassLib::requestCard()`), et ce qui se règle d'abord : les échéances
	 * que la carte ne prendra pas, et le lien de paiement actif de la vente ou de sa facture, qui retient tous les débits
	 * (`Payment::acceptCardDebit()`). Une échéance que ce lien couvre ne se règle pas aussi auprès de la structure.
	 */
	public static function getCardRequestMail(Pass $ePass): array {

		$ePass->expects(['structure', 'offer' => ['name'], 'cPaymentHeld', 'cardLink']);

		$url = \Lime::getUrl().PassUi::urlCard($ePass);

		$title = s("Régler votre abonnement {value} par carte", $ePass['offer']['name']);

		$lines = [
			s("Bonjour,"),
			'',
		];

		if($ePass['cardLink']->notEmpty()) {
			$lines[] = s("Réglez d'abord le paiement de @pending demandé pour votre abonnement @offer. Tant qu'il est en attente, aucune échéance n'est débitée sur votre carte. Pour le régler, ouvrez cette page :");
			$lines[] = '@settle';
			$lines[] = '';
		}

		$lines[] = s("Enregistrez votre carte pour régler les échéances à venir de votre abonnement @offer le matin de leur date. Pour l'enregistrer, ouvrez cette page :");
		$lines[] = '@link';
		$lines[] = '';

		if($ePass['cPaymentHeld']->notEmpty()) {
			$lines[] = p("L'échéance du @dates ne sera pas débitée sur votre carte. Réglez-la auprès de @structure pour que les suivantes soient débitées sur votre carte.", "Les échéances du @dates ne seront pas débitées sur votre carte. Réglez-les auprès de @structure pour que les suivantes soient débitées sur votre carte.", $ePass['cPaymentHeld']->count());
			$lines[] = '';
		}

		$lines[] = s("Cordialement,");
		$lines[] = '@structure';

		$template = implode("\n", $lines);

		$variables = [
			'dates' => implode(', ', $ePass['cPaymentHeld']->makeArray(fn(Payment $ePayment) => \util\DateUi::textual($ePayment['dueAt']))),
			'offer' => encode($ePass['offer']['name']),
			'structure' => encode($ePass['structure']['name']),
			'link' => $url,
		];

		$blocks = [
			'link' => \main\MailStructureUi::getAction(s("Enregistrer ma carte"), $url),
		];

		if($ePass['cardLink']->notEmpty()) {
			$variables['pending'] = \util\TextUi::money($ePass['cardLink']['amountIncludingVat']);
			$variables['settle'] = $ePass['cardLink']['url'];
			$blocks['settle'] = \main\MailStructureUi::getAction(s("Régler ce paiement"), $ePass['cardLink']['url']);
		}

		return \main\MailStructureUi::formatTemplate($ePass['structure'], $title, $template, $variables, $blocks);

	}

	/**
	 * L'e-mail d'un débit refusé sur la carte de l'abonnement, à la place de celui du jour de l'échéance : le lien de
	 * paiement de l'échéance quand la structure en propose, sinon le règlement auprès d'elle, et la carte retirée
	 * après le second refus de suite, sur un abonnement passé alors par `PassLib::fillCard()`. Le montant est ce qui manque
	 * à l'échéance (`PaymentLib::fill()`), que la carte a tenté de prendre et que le lien demande.
	 */
	public static function getCardFailedMail(Pass $ePass, Payment $ePayment, \payment\Link $eLink, bool $stopped): array {

		$ePass->expects(['structure', 'offer' => ['name']]);
		$ePayment->expects(['missing']);

		$eStructure = $ePass['structure'];

		$title = s("Échéance de votre abonnement {value} non débitée", $ePass['offer']['name']);

		$lines = [
			s("Bonjour,"),
			'',
			($ePayment['cardFailure'] === Payment::UNREACHABLE) ?
				s("Le débit de la @rank de votre abonnement @offer, de @amount, sur la carte que vous avez enregistrée n'a pas abouti. Aucune somme n'a quitté votre compte.") :
				s("Votre banque a refusé le débit de la @rank de votre abonnement @offer, de @amount, sur la carte que vous avez enregistrée. Aucune somme n'a quitté votre compte."),
		];

		if($eLink->notEmpty()) {
			$lines[] = s("Le lien ci-dessous vous permet de régler cette échéance en ligne jusqu'au @validUntil.");
			$lines[] = '@link';
		} else {
			$lines[] = s("Vous pouvez régler cette échéance directement auprès de @structure.");
		}

		if($stopped) {
			$lines[] = '';
			// Les échéances suivantes ne se disent que s'il en reste une à venir, l'e-mail de leur jour disant comment les régler
			// (`getDueMail()`), et une autre carte ne se propose que si la commande la propose (`SubscribeUi::getCardLink()`)
			if($ePass['cPaymentCard']->contains(fn(Payment $ePaymentCard) => $ePaymentCard->is($ePayment) === FALSE) === FALSE) {
				$lines[] = s("Après ce deuxième refus de suite, cette carte n'est plus utilisée pour votre abonnement.");
			} else if($ePass->acceptCard() and $ePass['cardRequestable']) {
				$lines[] = s("Après ce deuxième refus de suite, cette carte n'est plus utilisée pour votre abonnement. Vous réglez vous-même les échéances suivantes, ou vous enregistrez une autre carte depuis la page de votre abonnement.");
			} else {
				$lines[] = s("Après ce deuxième refus de suite, cette carte n'est plus utilisée pour votre abonnement. Vous réglez vous-même les échéances suivantes.");
			}
		}

		$lines[] = '';
		$lines[] = s("Cordialement,");
		$lines[] = '@structure';

		$template = implode("\n", $lines);

		$variables = self::getVariables($ePass, $ePayment);
		$variables['amount'] = \util\TextUi::money($ePayment['missing']);
		$blocks = [];

		if($eLink->notEmpty()) {
			$variables['validUntil'] = \util\DateUi::textual($eLink['validUntil']);
			$variables['link'] = $eLink['url'];
			$blocks['link'] = \main\MailStructureUi::getAction(s("Régler l'échéance"), $eLink['url']);
		}

		return \main\MailStructureUi::formatTemplate($eStructure, $title, $template, $variables, $blocks);

	}

	/**
	 * L'e-mail à la structure d'un abonnement souscrit en ligne, sur une boutique sous le réglage de ses commandes
	 * (`emailNewSale`), avec les faits de l'e-mail de commande (`shop\MailUi::getNewStructureSale()`). Une offre au nombre
	 * de livraisons n'a pas de première livraison.
	 *
	 * @param Pass $ePass L'abonnement avec ses échéances, passé par `PassLib::fillPaymentWay()`
	 * @param \selling\Sale $eSale La vente qui le porte, avec sa boutique, vide par un lien, et son point
	 */
	public static function getNewStructurePass(Pass $ePass, \selling\Sale $eSale): array {

		$ePass->expects(['offer' => ['name'], 'startAt', 'deliveries', 'price', 'payments', 'cPayment', 'paymentWay']);
		// Le point sans ses colonnes : une vente sans point en porte un vide
		$eSale->expects(['customer', 'shop', 'shopPoint']);

		$customer = $eSale['customer']->getName();

		$facts = [];

		if($eSale['shop']->notEmpty()) {
			$facts[s("Boutique")] = encode($eSale['shop']['name']);
		}

		if($ePass['startAt'] !== NULL) {
			$facts[s("Première livraison")] = PassUi::getDate($ePass['startAt']);
		}

		$facts[s("Nombre de livraisons")] = $ePass['deliveries'];

		if($eSale['shopPoint']->notEmpty()) {

			$label = match($eSale['shopPoint']['type']) {
				\shop\Point::PLACE => s("Point de retrait"),
				\shop\Point::HOME => s("Livraison à domicile")
			};

			$facts[$label] = encode($eSale['shopPoint']['name']);

		}

		$amount = \util\TextUi::money($ePass['price']);

		if($ePass['paymentWay'] === \payment\MethodLib::ONLINE_CARD) {
			$facts[s("Montant réglé")] = s("{amount} par carte bancaire", ['amount' => $amount]);
		} else {

			$isTransfer = ($ePass['paymentWay'] === \payment\MethodLib::TRANSFER);
			$text = $isTransfer ? s("{value} par virement bancaire", $amount) : s("{value} en direct", $amount);

			if($ePass['payments'] > 1) {

				$facts[s("Montant à régler")] = s("{amount}, {payments}", ['amount' => $text, 'payments' => lcfirst(OfferUi::getPaymentsLabel($ePass['payments']))]);

				foreach($ePass['cPayment'] as $ePayment) {
					$facts[PassUi::getPaymentRank($ePayment['position'])] = s("{amount} le {date}", ['amount' => \util\TextUi::money($ePayment['amount']), 'date' => PassUi::getDate($ePayment['dueAt'])]);
				}

			} else if($ePass['startAt'] === NULL) {
				$facts[s("Montant à régler")] = s("{value}, à la première livraison", $text);
			} else {
				$values = ['amount' => $text, 'date' => PassUi::getDate($ePass['startAt'])];
				$facts[s("Montant à régler")] = $isTransfer ? s("{amount}, au plus tard le {date}", $values) : s("{amount}, le {date}", $values);
			}

		}

		// Le sujet part en texte brut, le corps en HTML : les noms ne s'échappent que pour le second
		$title = s("{customer} s'abonne à {offer}", ['customer' => $customer, 'offer' => $ePass['offer']['name']]);

		$content = '<p>'.s("Bonjour,").'</p>';
		$content .= '<p>'.s("<b>{customer}</b> s'abonne à <b>{offer}</b>.", [
			'customer' => encode($customer),
			'offer' => encode($ePass['offer']['name'])
		]).'</p>';

		return \main\MailSoftwareUi::format(
			$title,
			$content,
			facts: $facts,
			buttonLabel: s("Voir l'abonnement"),
			buttonUrl: \Lime::getUrl().PassUi::url($ePass),
			footer: FALSE
		);

	}

	/**
	 * L'e-mail au client d'un abonnement souscrit en ligne, avec le point et le bouton de l'e-mail de commande
	 * (`\mail\CustomizeUi::getShopBlocks()`), sans en reprendre le modèle, qui lit la date de livraison de la boutique,
	 * absente d'une vente de souscription. Payé par carte, il dit la somme reçue ; sinon ce qui est à régler, comment, et
	 * où virer. Le client d'un lien, qui n'a pas vu de boutique, y garde les coordonnées du producteur.
	 *
	 * @param Pass $ePass L'abonnement avec ses échéances, passé par `PassLib::fillPaymentWay()`
	 * @param \selling\Sale $eSale La vente qui le porte, avec sa structure et son point relu en entier
	 */
	public static function getSubscribedMail(Pass $ePass, \selling\Sale $eSale): array {

		$ePass->expects(['offer' => ['name', 'cOfferProduct'], 'startAt', 'deliveries', 'price', 'payments', 'cPayment', 'paymentWay', 'transferAccount']);
		$eSale->expects(['structure' => ['name'], 'shop', 'shopPoint']);

		$eStructure = $eSale['structure'];

		$items = [
			[s("Contenu"), OfferUi::getProducts($ePass['offer']).' '.s("par livraison")]
		];

		if($ePass['startAt'] !== NULL) {
			$items[] = [s("Première livraison"), PassUi::getDate($ePass['startAt'])];
		}

		$items[] = [s("Nombre de livraisons"), $ePass['deliveries']];

		// Réglé en une fois, le montant à régler le dit déjà
		if($ePass['payments'] > 1) {
			$items[] = [s("Prix de l'abonnement"), \util\TextUi::money($ePass['price'])];
		}

		$isPaid = ($ePass['paymentWay'] === \payment\MethodLib::ONLINE_CARD);

		if($isPaid) {
			$items[] = [s("Montant réglé"), s("{amount} par carte bancaire", ['amount' => \util\TextUi::money($ePass['price'])])];
		} else if($ePass['payments'] > 1) {
			foreach($ePass['cPayment'] as $ePayment) {
				$items[] = [
					s("{rank}, {date}", ['rank' => PassUi::getPaymentRank($ePayment['position']), 'date' => PassUi::getDate($ePayment['dueAt'])]),
					\util\TextUi::money($ePayment['amount'])
				];
			}
		} else {
			$items[] = [s("Montant à régler"), \util\TextUi::money($ePass['price'])];
		}

		$url = \Lime::getUrl().\selling\OrderUi::url($eSale);
		$address = \mail\CustomizeUi::getShopAddress($eSale);

		// Toutes posées, vides comprises : une variable absente laisserait son nom dans l'e-mail
		$variables = [
			'offer' => encode($ePass['offer']['name']),
			'structure' => encode($eStructure['name']),
			// Déjà en texte, et le gabarit le convertit encore : un « < » saisi dans un nom y passerait pour une balise
			'items' => encode(rtrim(\main\MailStructureUi::getItemsText($items))),
			'address' => '',
			'link' => s("Voir mon abonnement")."\n".$url,
		];

		$blocks = [
			'items' => \main\MailStructureUi::getItems($items, s("Votre abonnement")),
			'link' => \main\MailStructureUi::getAction(s("Voir mon abonnement"), $url),
		];

		// Le libellé du point dans les deux versions, pour que le texte brut ne lise pas l'adresse comme la suite du montant
		if($address !== '') {

			[$label, $blocks['address']] = \mail\CustomizeUi::getShopAddressPanel($eSale);

			$variables['address'] = $label."\n".$address;

		}

		self::addTransfer($ePass, $variables, $blocks);

		// La dernière variable : la fin d'une adresse e-mail (`@link…`) se lirait comme le nom d'une variable qui la suit
		if($eSale['shop']->empty()) {

			$label = SubscribeUi::getCoordinatesTitle($eStructure);
			$coordinates = SubscribeUi::getCoordinates($eStructure);

			$variables['coordinates'] = $label."\n".implode("\n", $coordinates);
			$blocks['coordinates'] = \main\MailStructureUi::getPanel($label, implode('<br/>', $coordinates));

		}

		// Le sujet part en texte brut : le nom de l'offre ne s'y échappe pas
		$title = s("Abonnement à {offer} validé", ['offer' => $ePass['offer']['name']]);

		$received = $isPaid ?
			s("@structure a bien reçu votre abonnement à @offer et son règlement.") :
			s("@structure a bien reçu votre abonnement à @offer.");

		$way = $isPaid ? '' : "\n\n".PassUi::getWayText($ePass['paymentWay'] ?? Offer::DIRECT, $ePass['payments'], '@structure', $ePass['startAt']).self::getTransferParagraph($ePass);

		// La ligne `@address` n'est posée qu'avec un point : vide, elle laisserait une rangée blanche dans le HTML
		$template = s("Bonjour,

{received}

@items{way}{address}{coordinates}

@link

Merci et à bientôt,
@structure", ['received' => $received, 'way' => $way, 'address' => ($address === '') ? '' : "\n\n@address", 'coordinates' => $eSale['shop']->empty() ? "\n\n@coordinates" : '']);

		return \main\MailStructureUi::formatTemplate($eStructure, $title, $template, $variables, $blocks);

	}

	// Ce qui reste à livrer de l'abonnement (`PassLib::fillNext()`), que les e-mails d'échéance et de cagnotte basse ne
	// disent qu'en paragraphe à part, après la liste, et seulement s'il en reste
	private static function getLeft(Pass $ePass): ?string {

		return ($ePass['left'] > 0) ?
			p("Il vous reste {value} livraison sur {total}.", "Il vous reste {value} livraisons sur {total}.", $ePass['left'], ['total' => $ePass['total']]) :
			NULL;

	}

	// La ligne `@left` n'est posée qu'avec un reste : vide, elle laisserait une rangée blanche dans le HTML. `$after` la
	// sépare de ce qui la suit sans ligne vide dans le gabarit, le bouton de recharge
	private static function getLeftParagraph(Pass $ePass, string $after = ''): string {
		return ($ePass['left'] > 0) ? "\n\n@left".$after : '';
	}

	/**
	 * La somme que l'e-mail d'une échéance demande : son montant ou, en une fois, ce qui lui manque. Une somme encaissée par
	 * un prestataire peut régler une partie d'un abonnement en une fois, alors qu'en plusieurs fois chaque règlement couvre
	 * des échéances entières (`PaymentLib::getPaidAmountAccepted()`).
	 */
	public static function getAmount(Pass $ePass, Payment $ePayment): float {
		return $ePass->isPaidOnce() ? $ePayment['missing'] : $ePayment['amount'];
	}

	// Les valeurs communes aux trois e-mails ; les noms écrits par le producteur sont encodés, le gabarit insérant ses valeurs telles quelles (`MailStructureUi::convertTemplate()`)
	protected static function getVariables(Pass $ePass, Payment $ePayment): array {

		return [
			'rank' => PassUi::getPaymentRank($ePayment['position']),
			'offer' => encode($ePass['offer']['name']),
			'amount' => \util\TextUi::money(self::getAmount($ePass, $ePayment)),
			'structure' => encode($ePass['structure']['name']),
		];

	}

}
?>
