<?php
namespace pass;

class PassUi {

	public function __construct() {

		\Asset::css('pass', 'pass.css');
		\Asset::js('pass', 'pass.js');

	}

	// La page de la carte, côté client, sous sa commande
	public static function urlCard(Pass $ePass): string {
		return \selling\OrderUi::url($ePass['sale']).'/carte';
	}

	public static function url(Pass $ePass): string {
		return '/abonnement/'.$ePass['id'];
	}

	public static function urlCreate(Offer $eOffer): string {
		return '/pass/pass:create?offer='.$eOffer['id'];
	}

	public static function urlRenew(Pass $ePass): string {
		return self::urlCreate($ePass['offer']).'&from='.$ePass['id'];
	}

	// « mardi 15 décembre », et « samedi 20 décembre 2025 » hors de l'année en cours
	public static function getDate(string $date): string {
		return \entry\DateComplementUi::getDate($date);
	}

	// L'année s'écrit dès que la date n'est pas dans l'année en cours : une livraison peut tomber dans l'année d'avant.
	// Le format seul, pour les dates sans nom de jour, comme `DateComplementUi::getDate()` le choisit.
	public static function getDateFormat(string $date): int {
		return (substr($date, 0, 4) === (string)\Clock::year()) ? \util\DateUi::DAY_MONTH : \util\DateUi::DATE;
	}

	/**
	 * Le début et la fin d'une période, en texte : l'année de la fin vaut pour les deux quand elle est la même.
	 *
	 * @return array{start: string, end: string}
	 */
	public static function getPeriod(string $start, string $end): array {

		$format = (substr($start, 0, 4) === substr($end, 0, 4)) ? \util\DateUi::DAY_MONTH : self::getDateFormat($start);

		return [
			'start' => \util\DateUi::textual($start, $format),
			'end' => \util\DateUi::textual($end, self::getDateFormat($end)),
		];

	}

	// « Mar. 15 déc. », pour une tuile ou une colonne
	public static function getShortDate(string $date): string {
		return \util\DateUi::getDayNameShort((int)date('N', strtotime($date))).' '.\util\DateUi::dayMonthShort($date);
	}

	// La pastille de l'état d'un abonnement, sur la carte de l'espace client et sur la commande du client
	public static function getStatus(Pass $ePass): string {

		$status = $ePass->getStatusShown();

		$color = match($status) {
			Pass::ACTIVE => 'badge-success',
			Pass::CLOSED => 'badge-expired',
			Pass::CANCELED => 'badge-canceled',
		};

		return '<span class="badge '.$color.' badge-dot">'.self::p('status')->values[$status].'</span>';

	}

	// Le client d'un abonnement sur son rang, dans les listes du producteur, puis son état (`getCustomerState()`)
	public static function getCustomer(Pass $ePass): string {
		return encode($ePass['customer']->getName()).self::getCustomerState($ePass);
	}

	// Un terminé ou un résilié le dit après le nom du client, atténué : il ne demande aucun geste
	public static function getCustomerState(Pass $ePass): string {

		$status = $ePass->getStatusShown();

		return ($status === Pass::ACTIVE) ? '' : ' <span class="color-muted">'.lcfirst(self::p('status')->values[$status]).'</span>';

	}

	/**
	 * Sous l'état d'un abonnement résilié, sur la commande de son client, le jour de la résiliation, celui que sa fiche dit
	 * sous son titre. Résilié à une livraison à venir, il court encore jusqu'à elle (`PassLib::cancel()`), et le client
	 * lit aussi quand il finit. Un carnet n'a pas de date : il dit ce qui reste à livrer. `$own` dit que c'est le client
	 * qui lit, et non un membre de la structure (`getCustomerPayments()`).
	 */
	public static function getCustomerCanceled(Pass $ePass, bool $own): string {

		$ePass->expects(['status', 'canceledAt', 'eDeliveryLast', 'cDeliveryPlanned']);

		if($ePass['canceledAt'] === NULL) {
			return '';
		}

		$canceled = \util\DateUi::numeric(substr($ePass['canceledAt'], 0, 10), \util\DateUi::DATE);

		if(
			$ePass['status'] !== Pass::ACTIVE or
			$ePass['eDeliveryLast']->empty()
		) {
			$text = s("Résilié le {value}", $canceled);
		} else if($ePass['eDeliveryLast']['date'] === NULL) {
			$text = $own ?
				p("Résilié le {date}, il vous reste {value} livraison", "Résilié le {date}, il vous reste {value} livraisons", $ePass['cDeliveryPlanned']->count(), ['date' => $canceled]) :
				p("Résilié le {date}, il reste {value} livraison au client", "Résilié le {date}, il reste {value} livraisons au client", $ePass['cDeliveryPlanned']->count(), ['date' => $canceled]);
		} else {
			$text = s("Résilié le {date}, dernière livraison le {last}", ['date' => $canceled, 'last' => \util\DateUi::numeric($ePass['eDeliveryLast']['date'], \util\DateUi::DATE)]);
		}

		return '<div class="util-annotation">'.$text.'</div>';

	}

	// La rangée Abonnement de la page d'un avoir d'abonnement, chez la structure (`\selling\SaleUi::getPresentation()`)
	public static function getCreditNotePresentation(Pass $ePass): string {

		$h = '<dt>'.s("Abonnement").'</dt>';
		$h .= '<dd>';
			$h .= self::getSaleLink($ePass);
			$h .= '<div class="util-annotation">'.encode($ePass['offer']['name']).'</div>';
		$h .= '</dd>';

		return $h;

	}

	// L'abonnement d'une vente de livraison ou d'un avoir, qui mène à sa fiche, dont il porte le titre (`getTitle()`)
	public static function getSaleLink(Pass $ePass): string {
		return '<a href="'.self::url($ePass).'">'.s("Abonnement n°{value}", $ePass['sale']['document']).'</a>';
	}

	// L'offre d'un abonnement sur la commande de son client, qui mène à la commande de sa souscription quand le client
	// l'ouvre (`\selling\Sale::acceptAccess()`), avec le rang de la livraison quand la commande en est une
	public static function getCustomerOfferLine(Pass $ePass, string $annotation = ''): string {

		$name = encode($ePass['offer']['name']);

		$value = $ePass['sale']->acceptAccess() ? '<a href="'.\selling\OrderUi::url($ePass['sale']).'">'.$name.'</a>' : $name;

		if($annotation !== '') {
			$value .= '<div class="util-annotation">'.$annotation.'</div>';
		}

		return \main\DesignUi::getRecordItem(s("Abonnement"), $value);

	}

	/**
	 * Le règlement que lit le client d'un abonnement en cours réglé par la cagnotte sur la commande de sa souscription
	 * (`PaymentLib::fillWalletCustomer()`) : ce que la cagnotte règle et où elle en est, en livraisons, puis les
	 * règlements déjà notés `$payment`. Le solde ne paraît que si la structure le montre à ses clients. `$own` dit que
	 * c'est le client qui lit, et non un membre de la structure (`getCustomerPayments()`).
	 */
	public static function getCustomerWallet(Pass $ePass, string $payment, bool $own): string {

		// Une enveloppe : la fiche met en ligne les div posées à même la valeur, et chaque ligne passe ici sous la précédente
		$value = '<div>';

			$value .= '<div>';
				if($ePass['walletShare'] === NULL) {
					$value .= $own ?
						s("Votre cagnotte est débitée à chaque livraison.") :
						s("La cagnotte du client est débitée à chaque livraison.");
				} else {
					$value .= $own ?
						s("À chaque livraison, votre cagnotte est débitée de {value}.", \util\TextUi::money($ePass['walletShare'])) :
						s("À chaque livraison, la cagnotte du client est débitée de {value}.", \util\TextUi::money($ePass['walletShare']));
				}
			$value .= '</div>';

			// Avant la première livraison faite, « 0 livraison réglée » se lirait comme une dette
			if($ePass['cDeliveryDone']->notEmpty()) {
				$value .= '<div class="util-annotation">'.p("{value} livraison réglée sur {total}", "{value} livraisons réglées sur {total}", $ePass['walletDone'], ['total' => $ePass['total']]).'</div>';
			}

			if($ePass['walletDue'] > 0) {
				$value .= self::getCustomerWalletDue($ePass, $own);
			}

			if($payment !== '') {
				$value .= '<div class="mt-1">'.$payment.'</div>';
			}

		$value .= '</div>';

		$h = \main\DesignUi::getRecordItem(s("Mode de règlement"), $value);

		if($ePass['walletBalance'] !== NULL) {
			$h .= \main\DesignUi::getRecordItem($own ? s("Solde de votre cagnotte") : s("Solde de la cagnotte du client"), \util\TextUi::money($ePass['walletBalance']));
		}

		return $h;

	}

	/**
	 * Les livraisons faites que la cagnotte n'a pas réglées : ce qu'elles demandent, la raison quand le solde libre ne
	 * les couvre pas, et le geste. Un crédit de la cagnotte les règle sans autre geste (`PassLib::debitWallet()`) : le
	 * client la recharge par carte depuis son compte quand la structure l'a ouvert, sinon au retrait de son panier,
	 * comme le dit l'e-mail de cagnotte basse (`MailUi::getWalletLowMail()`). Un membre de la structure lit ce qui est
	 * dû, sans la recharge, qui est un geste du client.
	 */
	protected static function getCustomerWalletDue(Pass $ePass, bool $own): string {

		$left = \util\TextUi::money($ePass['walletLeft']);

		if($own === FALSE) {

			$text = $ePass['walletShort'] ?
				p("La cagnotte du client ne couvre pas {value} livraison faite. Le client doit encore {left}.", "La cagnotte du client ne couvre pas {value} livraisons faites. Le client doit encore {left}.", $ePass['walletDue'], ['left' => $left]) :
				p("{value} livraison faite n'est pas encore réglée. Le client doit encore {left}.", "{value} livraisons faites ne sont pas encore réglées. Le client doit encore {left}.", $ePass['walletDue'], ['left' => $left]);

			$h = '<div class="mt-1"><b class="util-text-state util-deck-accent-warning">'.$text.'</b></div>';
			$h .= '<div class="util-annotation">'.s("Ce reste est débité de la cagnotte du client dès que son solde le couvre.").'</div>';

			return $h;

		}

		if($ePass['walletShort']) {
			$text = p("Votre cagnotte ne couvre pas {value} livraison faite. Il vous reste {left} à régler.", "Votre cagnotte ne couvre pas {value} livraisons faites. Il vous reste {left} à régler.", $ePass['walletDue'], ['left' => $left]);
		} else {
			$text = p("{value} livraison faite n'est pas encore réglée. Il vous reste {left} à régler.", "{value} livraisons faites ne sont pas encore réglées. Il vous reste {left} à régler.", $ePass['walletDue'], ['left' => $left]);
		}

		$h = '<div class="mt-1"><b class="util-text-state util-deck-accent-warning">'.$text.'</b></div>';

		if($ePass['walletRefill']) {

			// Le retour de la recharge est absolu, sur l'hôte qui sert la commande, où la session du client est ouverte
			$url = '/payment/wallet:refill?id='.$ePass['customer']['id'].'&redirect='.urlencode(\Lime::getHostUrl().\selling\OrderUi::url($ePass['sale']));

			$h .= '<div class="util-annotation">'.s("Ce reste est débité de votre cagnotte dès que son solde le couvre.").'</div>';
			$h .= '<a href="'.$url.'" class="btn btn-sm btn-primary mt-1">'.s("Recharger ma cagnotte").'</a>';

		} else {
			$h .= '<div class="util-annotation">'.s("Ce reste est débité de votre cagnotte dès que son solde le couvre. Vous pouvez la recharger au retrait de votre panier.").'</div>';
		}

		return $h;

	}

	/**
	 * Comment le client règle un abonnement souscrit en boutique sans carte, dans les mêmes mots quand il choisit, à sa
	 * confirmation et dans ses e-mails. `$date` est la première livraison d'un règlement en une fois, NULL à la demande, où
	 * elle n'est pas encore fixée. `$withDue` à FALSE quand un titre dit déjà la date, comme à la confirmation.
	 * `$structure`, le nom du producteur, encodé, ou sa variable dans un e-mail.
	 */
	public static function getWayText(string $way, int $payments, string $structure, ?string $date, bool $withDue = TRUE): string {

		if($payments > 1) {
			return match($way) {
				Offer::DIRECT => s("Vous réglez chaque échéance directement avec {value}.", $structure),
				\payment\MethodLib::TRANSFER => s("Vous réglez chaque échéance par virement bancaire."),
			};
		}

		if($withDue === FALSE) {
			return match($way) {
				Offer::DIRECT => s("Vous réglez votre abonnement directement avec {value}.", $structure),
				\payment\MethodLib::TRANSFER => s("Vous réglez votre abonnement par virement bancaire."),
			};
		}

		if($date === NULL) {
			return match($way) {
				Offer::DIRECT => s("Vous réglez votre abonnement directement avec {value}, à votre première livraison.", $structure),
				\payment\MethodLib::TRANSFER => s("Vous réglez votre abonnement par virement bancaire, au plus tard le jour de votre première livraison."),
			};
		}

		return match($way) {
			Offer::DIRECT => s("Vous réglez votre abonnement directement avec {structure}, le {date}, à votre première livraison.", ['structure' => $structure, 'date' => self::getDate($date)]),
			\payment\MethodLib::TRANSFER => s("Vous réglez votre abonnement par virement bancaire, au plus tard le {value}, jour de votre première livraison.", self::getDate($date)),
		};

	}

	// Les coordonnées bancaires où virer, telles que le producteur les imprime sur ses factures (`PassLib::fillPaymentWay()`).
	// Rien quand elles manquent : le client et le producteur se les donnent entre eux (décidé le 2026-12-24)
	public static function getTransferAccount(Pass $ePass): string {
		return ($ePass['transferAccount'] === NULL) ? '' : '<div class="mt-1">'.new \editor\EditorUi()->value($ePass['transferAccount']).'</div>';
	}

	// « 2 échéances de 40,00 €, le lundi 28 décembre et le lundi 11 janvier 2027. », la dernière prenant le reste du
	// découpage au centime
	public static function getScheduleText(\Collection $cPayment, bool $collection = FALSE): string {

		$dates = $cPayment->makeArray(fn(Payment $ePayment) => s("le {value}", self::getDate($ePayment['dueAt'])));
		$last = array_pop($dates);

		$amount = $cPayment->first()['amount'];
		$isEqual = ($amount === $cPayment->last()['amount']);

		$values = ['number' => $cPayment->count(), 'amount' => \util\TextUi::money($amount), 'dates' => implode(', ', $dates), 'last' => $last];

		if($collection) {
			return $isEqual ?
				s("Pour chaque abonnement, {number} échéances de {amount}, {dates} et {last}.", $values) :
				s("Pour chaque abonnement, {number} échéances d'environ {amount}, {dates} et {last}.", $values);
		}

		return $isEqual ?
			s("{number} échéances de {amount}, {dates} et {last}.", $values) :
			s("{number} échéances d'environ {amount}, {dates} et {last}.", $values);

	}

	// Le badge d'un article de livraison, qui mène à la fiche de l'abonné comme celui d'un contrat d'AMAP (`ItemUi::getSubscription()`).
	public static function getItemBadge(Pass $ePass): string {
		return '<a href="'.self::url($ePass).'" class="btn btn-badge btn-sm badge badge-outline badge-info">'.encode($ePass['offer']['name']).'</a>';
	}

	public static function getSubscriptionBadge(Pass $ePass): string {
		return '<a href="'.self::url($ePass).'" class="btn btn-badge btn-sm badge badge-outline badge-info">'.s("Abonnement").'</a>';
	}

	public static function getRank(int $position): string {
		return ($position === 1) ? s("1re livraison") : s("{value}e livraison", $position);
	}

	public static function getPaymentRank(int $position): string {
		return ($position === 1) ? s("1re échéance") : s("{value}e échéance", $position);
	}

	/**
	 * Le règlement d'un abonnement dans une liste : ce qui attend, sinon où il en est, atténué pour que ce qui attend
	 * ressorte d'une ligne à l'autre. Vide quand rien n'est dû en tout. La page d'une date passe la sienne, `$date` : ce qui
	 * tombe d'ici là est à régler (`Pass::getOwedOn()`).
	 */
	public static function getPaymentCell(Pass $ePass, ?string $date = NULL): string {

		$open = self::getPaymentOpen($ePass, $date);

		if(
			$open !== '' or
			$ePass['settledDue'] <= 0.0
		) {
			return $open;
		}

		$settled = self::getPaymentSettled($ePass);

		return ($settled === '') ? '' : '<span class="color-muted">'.$settled.'</span>';

	}

	/**
	 * La cellule Règlement d'une liste d'abonnés. Sur la carte du téléphone, ce qui attend est au bout du nom, et la phrase
	 * atténuée sur la seconde rangée : au bout du nom, elle le couperait.
	 */
	public static function getPaymentListCell(Pass $ePass, ?string $date = NULL): string {

		$isOpen = (self::getPaymentOpen($ePass, $date) !== '');

		return '<div'.($isOpen ? ' class="util-table-stack-action"' : '').'>'.self::getPaymentCell($ePass, $date).'</div>';

	}

	/**
	 * Le règlement d'un abonnement sur la ligne de la vente qui le souscrit, dans la liste des ventes. La phrase d'une
	 * échéance passe à la ligne : d'un seul tenant, elle pousserait la roue hors du tableau. `$refund` est la pastille d'un
	 * remboursement ou d'une contestation, dessous comme sur la fiche (`getRecordPayment()`).
	 */
	public static function getSalePayment(Pass $ePass, string $refund = ''): string {

		\Asset::css('pass', 'pass.css');

		$h = '<div class="pass-sale-payment">';

			$h .= self::getPaymentCell($ePass);

			if($refund !== '') {
				$h .= '<div>'.$refund.'</div>';
			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Ce qui attend dans le règlement d'un abonnement, vide quand rien n'attend. Une pastille demande un geste à la structure ;
	 * une somme à régler, un débit que la carte prendra et une vente qui ne sera pas payée n'en demandent aucun, et se lisent
	 * en texte nu.
	 */
	public static function getPaymentOpen(Pass $ePass, ?string $date = NULL): string {

		return match($ePass->getPaymentStatus($date)) {
			Pass::PAYMENT_NEVER_PAID => \payment\PaymentTransactionUi::getPaymentStatusLabel(\selling\Sale::NEVER_PAID, isRefund: FALSE),
			Pass::PAYMENT_LATE => self::getPaymentLate($ePass, $date),
			Pass::PAYMENT_OWED => self::getPaymentOwed($ePass, $date),
			Pass::PAYMENT_UNCONFIRMED => self::getPaymentTodo(s("Débit à confirmer")),
			Pass::PAYMENT_OVERPAID => self::getPaymentTodo(s("{value} à rembourser", \util\TextUi::money($ePass['overpaid']))),
			Pass::PAYMENT_DEBIT => self::getPaymentDebit($ePass->getPaymentDebit()),
			Pass::PAYMENT_WALLET => self::getWalletState($ePass),
			Pass::PAYMENT_PAID, Pass::PAYMENT_UP_TO_DATE => '',
		};

	}

	/**
	 * Où en est le règlement d'un abonnement dont rien n'attend (`getPaymentOpen()`). La cagnotte n'a pas d'échéances : elle
	 * se nomme tant que toutes les livraisons ne sont pas débitées. Vide quand il reste à payer sans échéance à venir.
	 */
	public static function getPaymentSettled(Pass $ePass): string {

		$ePass->expects(['isSettled', 'settledDue', 'paymentNext']);

		if(
			$ePass['isSettled'] and
			$ePass['settledDue'] > 0.0
		) {
			return s("Réglé en entier");
		}

		if($ePass['offer']->isWallet()) {
			return OfferUi::p('paymentMode')->values[Offer::WALLET];
		}

		if($ePass['isSettled']) {
			return s("Rien à régler");
		}

		return ($ePass['paymentNext'] === NULL) ? '' : s("Prochaine échéance le&nbsp;{value}", \util\DateUi::numeric($ePass['paymentNext']));

	}

	// L'échéance d'une somme due, qui n'en a pas toujours
	public static function getPaymentDeadline(?string $dueAt): string {
		return ($dueAt === NULL) ? s("sans échéance") : s("échéance du {value}", \util\DateUi::numeric($dueAt));
	}

	// La pastille de ce qui demande un geste, la même pour un règlement, une livraison en retard et une date fermée
	public static function getPaymentTodo(string $text): string {
		return '<span class="badge badge-warning badge-dot badge-text-sm-down">'.$text.'</span>';
	}

	protected static function getPaymentOwed(Pass $ePass, ?string $date): string {
		return s("{value} à régler", \util\TextUi::money($ePass->getOwedOn($date)));
	}

	// Un retard qui n'est qu'une part de ce qui est dû se lit sous le tout : la feuille, l'export et la vue « Reste dû »
	// disent la même somme
	protected static function getPaymentLate(Pass $ePass, ?string $date): string {

		$late = \util\TextUi::money($ePass['owedLate']);

		if($ePass->getOwedNotLate($date) > 0.0) {
			return self::getPaymentOwed($ePass, $date).'<div>'.self::getPaymentTodo(s("dont {value} en retard", $late)).'</div>';
		}

		return self::getPaymentTodo(s("{value} en retard", $late));

	}

	// La cagnotte du client ne règlera pas la prochaine livraison (`Pass::getWalletMissing()`)
	protected static function getWalletState(Pass $ePass): string {
		return self::getPaymentTodo($ePass['customer']->acceptWallet() ? s("Cagnotte à créditer") : s("Cagnotte désactivée"));
	}

	// Ce que la carte fait d'une échéance qu'elle tient (`Payment::isCardHeld()`), dans les mots de l'échéancier de la fiche :
	// le débit en cours, celui d'un jour connu, ou celui qui attend l'issue du précédent
	public static function getPaymentDebit(Payment $ePayment): string {

		if($ePayment['card'] === Payment::PROCESSING) {
			return s("Débit en cours sur la carte");
		}

		if($ePayment->isCardDebitPlanned()) {
			return s("Débit sur la carte le {value}", \util\DateUi::numeric($ePayment['cardDebitAt'], self::getDateFormat($ePayment['cardDebitAt'])));
		}

		return s("Après la confirmation du débit précédent");

	}

	/**
	 * « Ajouter un abonné » : le client, la première livraison, le prix et le règlement, facultatif. Le nombre de
	 * livraisons et le prix suivent la première livraison choisie (`PassCreate`, `pass.js`), d'après ce que la page a
	 * calculé pour chacune. Le panneau ouvert depuis un abonnement (`$ePassFrom`) garde son client, et ne propose que les
	 * premières livraisons d'après sa dernière : il le renouvelle ou, résilié, réabonne son client.
	 */
	public function create(Offer $eOffer, Pass $ePassFrom, array $starts, array $datesByStart, array $priceByStart, ?string $start, int $paymentsMax, \Collection $cPayment, \Collection $cMethod, \Collection $cCustomerGroup, float $walletShare): \Panel {

		$ePass = new Pass([
			'structure' => $eOffer['structure'],
			'offer' => $eOffer,
		]);

		if($ePassFrom->empty()) {
			$title = s("Ajouter un abonné");
			$submit = s("Ajouter l'abonné");
		} else {
			$title = ($ePassFrom['canceledAt'] !== NULL) ? s("Réabonner le client") : s("Renouveler l'abonnement");
			$submit = $title;
		}

		$form = new \util\FormUi();

		$h = $form->openAjax('/pass/pass:doCreate', ['class' => 'pass-create']);

			$h .= $form->hidden('offer', $eOffer);

			if($ePassFrom->notEmpty()) {

				$h .= $form->hidden('from', $ePassFrom);
				$h .= $form->hidden('customer', $ePassFrom['customer']);
				$h .= $form->group(s("Client"), '<a href="'.\selling\CustomerUi::url($ePassFrom['customer']).'">'.encode($ePassFrom['customer']->getName()).'</a>');

			} else {

				$h .= $form->dynamicGroup($ePass, 'customer*');

				if($cCustomerGroup->notEmpty()) {
					$h .= self::getGroups($eOffer, $cCustomerGroup);
				}

			}

			$h .= $this->getCommonFields($form, $eOffer, $starts, $datesByStart, $priceByStart, $start, $paymentsMax, $cPayment, $cMethod, $walletShare, FALSE);

			$h .= $form->group(content: $form->submit($submit));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-pass-create',
			title: $title,
			subTitle: encode($eOffer['name']),
			body: $h
		);

	}

	protected static function getGroups(Offer $eOffer, \Collection $cCustomerGroup): string {

		$h = '<div class="text-end">';
			$h .= '<a data-dropdown="bottom-end" class="dropdown-toggle">'.s("Ajouter les clients d'un groupe").'</a>';
			$h .= '<div class="dropdown-list">';
				foreach($cCustomerGroup as $eCustomerGroup) {
					$h .= '<a href="/pass/pass:createCollection?offer='.$eOffer['id'].'&group='.$eCustomerGroup['id'].'" class="dropdown-item"><span class="badge" style="'.\util\ColorUi::getBadgeStyle($eCustomerGroup['color']).'">'.encode($eCustomerGroup['name']).'</span></a>';
				}
			$h .= '</div>';
		$h .= '</div>';

		return $h;

	}

	/**
	 * « Ajouter des abonnés » : les clients d'un groupe, ceux déjà abonnés à l'offre écartés et annotés, comme les points
	 * de vente (`$cCustomerCollective`), puis les mêmes champs que pour un abonné.
	 */
	public function createCollection(Offer $eOffer, \Collection $cCustomer, \Collection $cCustomerSubscribed, \Collection $cCustomerCollective, array $starts, array $datesByStart, array $priceByStart, ?string $start, int $paymentsMax, \Collection $cPayment, \Collection $cMethod, float $walletShare): \Panel {

		$form = new \util\FormUi();

		$subscribed = $cCustomerSubscribed->getIds();

		$h = $form->openAjax('/pass/pass:doCreateCollection', ['class' => 'pass-create']);

			$h .= $form->hidden('offer', $eOffer);

			// Les clients du groupe, que l'on peut retirer ou compléter, sauf ceux déjà abonnés à l'offre
			$ePass = new Pass([
				'structure' => $eOffer['structure'],
				'offer' => $eOffer,
				'cCustomer' => $cCustomer->find(fn(\selling\Customer $eCustomer) => in_array($eCustomer['id'], $subscribed, TRUE) === FALSE),
			]);

			$getNames = fn(\Collection $cCustomerRunning) => $cCustomer
				->find(fn(\selling\Customer $eCustomer) => in_array($eCustomer['id'], $cCustomerRunning->getIds(), TRUE))
				->makeArray(fn(\selling\Customer $eCustomer) => encode($eCustomer->getName()));

			$names = $getNames($cCustomerSubscribed->find(fn(\selling\Customer $eCustomer) => $eCustomer['passCanceled'] === FALSE));
			$namesCanceled = $getNames($cCustomerSubscribed->find(fn(\selling\Customer $eCustomer) => $eCustomer['passCanceled']));

			$namesCollective = $cCustomerCollective->makeArray(fn(\selling\Customer $eCustomer) => encode($eCustomer->getName()));

			$h .= $form->dynamicGroup($ePass, 'customers', function(\PropertyDescriber $d) use($names, $namesCanceled, $namesCollective) {

				// Une seule mention, une phrase par ligne : la feuille de style ne met en forme que la première qui suit le champ
				$lines = [];

				if($names !== []) {
					$lines[] = p("{names} a déjà cet abonnement.", "{names} ont déjà cet abonnement.", count($names), ['names' => implode(', ', $names)]);
				}

				if($namesCanceled !== []) {
					$lines[] = p("{names} a un abonnement résilié qui n'est pas terminé. Vers la fin de ses livraisons, réabonnez ce client depuis cet abonnement.", "{names} ont un abonnement résilié qui n'est pas terminé. Vers la fin de leurs livraisons, réabonnez ces clients depuis leur abonnement.", count($namesCanceled), ['names' => implode(', ', $namesCanceled)]);
				}

				if($namesCollective !== []) {
					$lines[] = p("{names} est un point de vente et ne peut pas s'abonner.", "{names} sont des points de vente et ne peuvent pas s'abonner.", count($namesCollective), ['names' => implode(', ', $namesCollective)]);
				}

				if($lines !== []) {
					$d->after = \util\FormUi::info(implode('<br/>', $lines));
				}

			});

			$h .= $this->getCommonFields($form, $eOffer, $starts, $datesByStart, $priceByStart, $start, $paymentsMax, $cPayment, $cMethod, $walletShare, TRUE);

			$h .= $form->group(content: $form->submit(s("Ajouter les abonnés")));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-pass-create',
			title: s("Ajouter des abonnés"),
			subTitle: encode($eOffer['name']),
			body: $h
		);

	}

	// La rangée « Règlement » d'une offre réglée par la cagnotte, rendue de nouveau quand le prix ou la première livraison change
	public function getWalletGroup(\util\FormUi $form, float $walletShare): string {

		return $form->group(
			s("Règlement"),
			'<div class="form-info-ancestor"><b>'.OfferUi::p('paymentMode')->values[Offer::WALLET].'</b></div>'.
			'<div class="form-info">'.s("La cagnotte du client est débitée de {value} à chaque livraison faite.", \util\TextUi::money($walletShare)).'</div>',
			['data-wrapper' => 'paymentMode']
		);

	}

	/**
	 * Les champs communs aux deux panneaux d'ajout. Sur une offre réglée par la cagnotte, ni échéance, ni mode, ni date
	 * de paiement : la rangée « Règlement » dit le mode et la part que chaque livraison faite débitera (`$walletShare`).
	 */
	protected function getCommonFields(\util\FormUi $form, Offer $eOffer, array $starts, array $datesByStart, array $priceByStart, ?string $start, int $paymentsMax, \Collection $cPayment, \Collection $cMethod, float $walletShare, bool $collection): string {

		$h = '';

		if($eOffer->isCount() === FALSE) {

			$values = [];
			$infos = '';

			foreach($starts as $date) {

				$values[$date] = mb_ucfirst(self::getDate($date));

				$dates = $datesByStart[$date];
				$infos .= '<span data-start="'.$date.'" data-price="'.$priceByStart[$date].'"'.($date === $start ? '' : ' class="hide"').'>'.p("{value} livraison, le {date}.", "{value} livraisons, la dernière le {date}.", count($dates), [
					'date' => self::getDate($dates[count($dates) - 1]),
				]).'</span>';

			}

			// Une seule date possible s'écrit comme le prix d'une offre à rythme, sans choix à faire
			$field = (count($starts) === 1) ?
				'<b>'.mb_ucfirst(self::getDate($start)).'</b>'.$form->hidden('startAt', $start) :
				$form->select('startAt', $values, $start, ['required' => TRUE]);

			$h .= $form->group(
				s("Première livraison"),
				$field.'<div class="form-info">'.$infos.'</div>',
				['data-wrapper' => 'startAt']
			);

		}

		if($eOffer->isList()) {

			$h .= $form->group(
				s("Prix"),
				$form->inputGroup($form->number('price', $priceByStart[$start] ?? $eOffer['price'], ['step' => 0.01, 'min' => 0.01]).$form->unit('€')).
				\util\FormUi::info(s("Prix proposé au prorata des livraisons à recevoir.")),
				['data-wrapper' => 'price']
			);

		} else {

			$h .= $form->hidden('price', $eOffer['price']);
			$h .= $form->group(
				s("Prix"),
				'<div class="form-info-ancestor"><b>'.\util\TextUi::money($eOffer['price']).'</b></div>'.
				\util\FormUi::info(s("Chaque abonné reçoit toutes les livraisons, au prix de l'offre.")),
				['data-wrapper' => 'price']
			);

		}

		if($eOffer->isWallet()) {
			return $h.$this->getWalletGroup($form, $walletShare);
		}

		$h .= $this->getPaymentsGroup($form, $paymentsMax, $cPayment, $collection);

		$methods = [];

		foreach($cMethod as $eMethod) {
			$methods[$eMethod['id']] = $eMethod['name'];
		}

		if($collection) {
			$once = s("Si les clients ont déjà payé, indiquez comment. Leurs abonnements sont alors notés réglés.");
			$several = s("Si les clients ont déjà payé la 1<sup>re</sup> échéance, indiquez comment. Elle est alors notée réglée pour chacun.");
		} else {
			$once = s("Si le client a déjà payé, indiquez comment. L'abonnement est alors noté réglé.");
			$several = s("Si le client a déjà payé la 1<sup>re</sup> échéance, indiquez comment. Elle est alors notée réglée.");
		}

		// Le panneau s'ouvre sur le nombre d'échéances de l'offre : `PassCreate.render()` ne choisit la phrase qu'au changement
		$hasSeveral = ($cPayment->count() > 1);

		$h .= $form->group(
			s("Mode de règlement"),
			$form->select('method', $methods, NULL, ['placeholder' => '']).'<div class="form-info"><span class="pass-create-once'.($hasSeveral ? ' hide' : '').'">'.$once.'</span><span class="pass-create-several'.($hasSeveral ? '' : ' hide').'">'.$several.'</span></div>',
			['data-wrapper' => 'method']
		);

		$h .= '<div class="pass-create-paid hide">';
			$h .= $form->group(
				s("Date de paiement"),
				$form->date('paidAt', \Clock::date(), ['max' => \Clock::date()]),
				['data-wrapper' => 'paidAt']
			);
		$h .= '</div>';

		return $h;

	}

	/**
	 * Le nombre d'échéances, et sous lui ce qu'elles seront, sur le modèle de « 6 livraisons, la dernière le … » de la
	 * première livraison : rendu de nouveau par le serveur quand la première livraison, le prix ou le nombre change.
	 * Sur l'ajout de plusieurs abonnés (`$collection`), il dit que les échéances valent pour chacun. En une fois, le choix
	 * dit tout.
	 */
	public function getPaymentsGroup(\util\FormUi $form, int $paymentsMax, \Collection $cPayment, bool $collection): string {

		$payments = [];

		for($number = 1; $number <= max($paymentsMax, 1); $number++) {
			$payments[$number] = OfferUi::getPaymentsLabel($number);
		}

		$info = ($cPayment->count() > 1) ? '<div class="form-info">'.self::getScheduleText($cPayment, $collection).'</div>' : '';

		return $form->group(
			s("Règlement"),
			$form->select('payments', $payments, max($cPayment->count(), 1), ['required' => TRUE]).$info,
			['data-wrapper' => 'payments']
		);

	}

	// Le numéro de l'abonnement est celui de sa vente. `$back`, l'écran d'où la fiche a été ouverte, l'onglet des abonnés sinon
	public static function getTitle(Pass $ePass, ?string $back = NULL): string {

		$end = self::getEnd($ePass);

		return \main\DesignUi::getPageHeader(
			s("Abonnement n°{value}", $ePass['sale']['document']),
			context: ($end === '') ? '' : '<b>'.$end.'</b>',
			back: $back ?? OfferUi::urlTab($ePass['structure'], 'passes')
		);

	}

	// Le jour où l'abonnement a pris fin, vide tant qu'il court
	protected static function getEnd(Pass $ePass): string {

		if($ePass->getStatusShown() === Pass::ACTIVE) {
			return '';
		}

		if($ePass->getStatusShown() === Pass::CANCELED) {
			return s("Résilié le {value}", \util\DateUi::numeric(substr($ePass['canceledAt'], 0, 10)));
		}

		return $ePass['cDeliveryDone']->empty() ?
			self::p('status')->values[Pass::CLOSED] :
			s("Terminé le {value}", \util\DateUi::numeric($ePass['cDeliveryDone']->last()['date']));

	}

	/**
	 * La fiche d'un abonnement, dans la forme de la page d'une facture (`\selling\InvoiceUi::view()`) : ses rangées et ses
	 * livraisons, et à côté ses gestes en disques, ses règlements et son historique. Sous 992 px, les deux colonnes se
	 * fondent en une seule, où les règlements passent avant les gestes tant qu'ils en attendent un.
	 */
	public function getOne(Pass $ePass, \Collection $cPassProduct, \Collection $cDeliveryPlanned, \Collection $cHistory, bool $canWrite): string {

		$content = \main\DesignUi::getRecord('<ul class="util-record-list">'.$this->getRecord($ePass, $cPassProduct).'</ul>');
		$content .= $this->getRecordDeliveries($ePass, $canWrite);

		// La vente garde ses règlements une fois facturée, la contestation de l'un d'eux s'y lit toujours
		$alerts = \payment\OnlineRefundUi::getCardsBySale($ePass['sale']);

		$side = ($alerts === '') ? '' : '<div style="order: var(--util-layout-aside-rank-alert)">'.$alerts.'</div>';
		$side .= $this->getActions($ePass, $cDeliveryPlanned, $canWrite);
		$side .= $this->getRecordPayments($ePass);

		$links = \payment\LinkUi::getList($ePass['ePaymentElement'], isNarrow: TRUE);

		if($links !== '') {
			$side .= '<div style="order: var(--util-layout-aside-rank-actions)">'.$links.'</div>';
		}

		$side .= $this->getRecordHistory($ePass, $cHistory);

		return \main\DesignUi::getLayoutAside($content, $side, 'md', optional: TRUE);

	}

	/**
	 * Les livraisons d'un abonné (`PassLib::fillDeliveries()`) en rangées sur sa commande côté client, où les rangs ne
	 * comptent pas les annulées ; la fiche du producteur a sa liste (`getRecordDeliveries()`). Le client y lit le décompte
	 * de la carte de son espace (`SubscribeUi::getFigures()`), et n'y trouve ni geste, ni rappel de livraison en retard, ni
	 * lien vers un écran du producteur : une vente ou un avoir y ouvre sa commande, s'il la voit
	 * (`\selling\Sale::acceptAccess()`). `$canWrite` et `$customer`, que la page de la commande nomme, n'y changent rien.
	 */
	public function getDeliveries(Pass $ePass, array $calendar, bool $canWrite, bool $customer = FALSE): string {

		$h = '';

		$figures = SubscribeUi::getFigures($ePass);

		if($figures !== []) {
			$h .= '<div class="util-deck-figures mb-1">'.implode('', $figures).'</div>';
		}

		if($ePass['offer']->isCount()) {
			$deliveries = $this->getCountDeliveries($ePass);
		} else {
			$deliveries = $this->getDatesDeliveries($ePass);
		}

		if($deliveries !== '') {
			$h .= \main\DesignUi::getRecord('<ul class="util-record-list">'.$deliveries.'</ul>');
		}

		if($calendar !== []) {
			$h .= '<div class="hide-xs-down mt-2">';
				$h .= self::getCalendarLegend($calendar);
				$h .= \main\DesignUi::getCalendarSheets($calendar, fn(int $day, ?string $state) => self::getCalendarDay($state), spaced: TRUE);
			$h .= '</div>';
		}

		return $h;

	}

	/**
	 * Les gestes de l'abonnement en disques légendés, toujours dans le même ordre : relancer ou créditer, renouveler ou
	 * réabonner, décaler, facturer, puis « Plus d'actions ». Un geste que l'état de l'abonnement interdit garde sa place,
	 * éteint, avec sa cause. Une livraison faite se corrige sur sa ligne (`getDoneRow()`), et un règlement se note au pied
	 * des règlements (`getPaymentGestures()`). Résilié et clos, il reste « Réabonner le client », « Facturer » et « Plus
	 * d'actions », où un reste dû s'encaisse et un règlement se corrige encore.
	 */
	protected function getActions(Pass $ePass, \Collection $cDeliveryPlanned, bool $canWrite): string {

		$actions = ($ePass['status'] === Pass::CANCELED) ? '' : $this->getActionsPayment($ePass);

		if($ePass->canWrite()) {

			if($ePass->acceptRenew()) {
				$actions .= \main\DesignUi::getDiscLink(s("Renouveler l'abonnement"), 'arrow-repeat', ['href' => self::urlRenew($ePass)]);
			} else if($ePass->acceptResume()) {
				$actions .= \main\DesignUi::getDiscLink(s("Réabonner le client"), 'arrow-repeat', ['href' => self::urlRenew($ePass)]);
			} else if($ePass->isResumeArchived()) {
				$actions .= self::getDiscRefused(s("Réabonner le client"), 'arrow-repeat', s("Offre archivée"));
			}

		}

		if($canWrite) {
			$actions .= $this->getActionsDelivery($ePass, $cDeliveryPlanned);
		}

		$actions .= $this->getActionsInvoice($ePass);
		$actions .= $this->getActionsMore($ePass, $cDeliveryPlanned);

		if($actions === '') {
			return '';
		}

		return '<div class="util-record-actions util-discs">'.$actions.'</div>';

	}

	// Relancer la facture de l'abonnement, ou sans elle la première échéance qui le demande (`Payment::acceptRemind()`), ou
	// créditer la cagnotte qui règle l'abonnement
	protected function getActionsPayment(Pass $ePass): string {

		if($ePass['offer']->isWallet()) {

			$ePass->expects(['walletDue']);

			$eCustomer = $ePass['customer'];
			$eCustomer['structure'] = $ePass['structure'];

			return (
				$ePass->isNeverPaid() === FALSE and
				($ePass['status'] === Pass::ACTIVE or $ePass['walletDue'] > 0.0) and
				$eCustomer->acceptWallet() and
				$eCustomer->canWrite()
			) ? \main\DesignUi::getDiscLink(s("Créditer la cagnotte"), 'plus-circle', ['href' => self::urlCredit($eCustomer)]) : '';

		}

		$eInvoice = $ePass['eInvoiceFinal'];

		$eElement = $eInvoice->notEmpty() ?
			($eInvoice->acceptReminder() ? $eInvoice : new \selling\Invoice()) :
			$ePass['cPayment']->find(fn(Payment $ePayment) => $ePayment->acceptRemind(), limit: 1, default: new Payment());

		if(
			$eElement->empty() or
			$ePass->canWrite() === FALSE
		) {
			return '';
		}

		return \main\DesignUi::getDiscLink(self::getRemindLabel($eElement), 'bell', self::getRemindAttributes($ePass, $eElement));

	}

	// « Facturer » ouvre la création de la facture de la vente (`PassLib::getInvoiceRefusal()`), éteint tant que la carte du
	// client débite
	protected function getActionsInvoice(Pass $ePass): string {

		if($ePass->hasInvoiceAction() === FALSE) {
			return '';
		}

		if($ePass->assertInvoice()) {
			return \main\DesignUi::getDiscLink(s("Facturer"), 'file-earmark-text', ['href' => '/selling/invoice:create?customer='.$ePass['customer']['id'].'&sale='.$ePass['sale']['id']]);
		}

		return self::getDiscRefused(s("Facturer"), 'file-earmark-text', match($ePass['invoiceRefusal']) {
			// Le débit d'une échéance s'écrit sur la vente : à retirer quand il s'écrira sur la facture
			'passCard' => s("Carte du client à retirer d'abord"),
			// Le lendemain, la fiche dit ce débit à confirmer, comme la rangée de la carte (`getRecordCard()`)
			'passCardProcessing' => $ePass['ePaymentToConfirm']->empty() ? s("Débit en cours") : s("Débit à confirmer"),
		});

	}

	// Résilié à une livraison à venir, l'abonnement a réglé son compte à ses dates, elles ne se décalent plus
	// (`Delivery::acceptMove()`), et un nombre de livraisons n'en a pas
	protected function getActionsDelivery(Pass $ePass, \Collection $cDeliveryPlanned): string {

		if(
			$ePass['offer']->isCount() or
			$ePass->getStatusShown() !== Pass::ACTIVE
		) {
			return '';
		}

		$cDeliveryMove = $cDeliveryPlanned->find(fn(Delivery $e) => $e['moveDates'] !== []);

		if($cDeliveryMove->notEmpty()) {
			return \main\DesignUi::getDiscLink(s("Décaler une livraison"), 'arrow-left-right', ['href' => '/pass/delivery:move?id='.$cDeliveryMove->first()['id']]);
		}

		return self::getDiscRefused(s("Décaler une livraison"), 'arrow-left-right', match($ePass['moveRefused']) {
			'renewed' => s("Aucune date libre avant le début du nouvel abonnement"),
			'offer' => s("Aucune autre date possible"),
			NULL => s("Aucune n'est à livrer"),
		});

	}

	/**
	 * « Plus d'actions » : les gestes de règlement de la pièce (`PassLib::fillPaymentElement()`), commenter, annuler une
	 * livraison et, au pied, résilier, qu'une pièce en cours de création éteint le temps de la générer
	 * (`PassLib::hasDepositWaiting()`).
	 */
	protected function getActionsMore(Pass $ePass, \Collection $cDeliveryPlanned): string {

		$eSale = $ePass['sale'];
		$eElement = $ePass['ePaymentElement'];

		$page = \payment\PaymentTransactionUi::getPrefix($eElement);

		$items = '';

		if($ePass['paymentUpdatable']) {
			$items .= '<a href="'.$page.':updatePayment?id='.$eElement['id'].'&origin=pass" class="dropdown-item">'.\Asset::icon('arrow-left-right').' '.s("Changer le règlement").'</a>';
		}

		if($ePass['neverPayable']) {
			$items .= '<a data-ajax="'.$page.':doUpdateNeverPaid" post-id="'.$eElement['id'].'" class="dropdown-item" data-confirm="'.\payment\PaymentTransactionUi::getPassNeverPaidConfirm().'">'.\Asset::icon('slash-circle').' '.s("Ne sera pas payé").'</a>';
		}

		if($ePass['linkCreatable']) {
			$source = ($eElement instanceof \selling\Sale) ? 'sale' : 'invoice';
			$items .= '<a href="/payment/link:create?'.$source.'='.$eElement['id'].'&origin=pass" class="dropdown-item">'.\Asset::icon('link-45deg').' '.s("Créer un lien de paiement").'</a>';
		}

		if($eSale->assertUpdate()) {
			$items .= '<a href="/selling/sale:update?id='.$eSale['id'].'" class="dropdown-item">'.\Asset::icon('pencil').' '.s("Commenter l'abonnement").'</a>';
		}

		$cDeliveryCancel = $cDeliveryPlanned->find(fn(Delivery $e) => $e->assertCancel());

		if($cDeliveryCancel->notEmpty()) {
			$items .= '<a href="/pass/delivery:cancel?id='.$cDeliveryCancel->first()['id'].'" class="dropdown-item">'.\Asset::icon('calendar-x').' '.s("Annuler une livraison").'</a>';
		}

		$danger = '';

		if($ePass->assertCancel()) {
			$danger = $ePass['depositWaiting'] ?
				self::getItemRefused(s("Résilier l'abonnement"), 'x-lg', s("Une facture ou un avoir de cet abonnement est en cours de création.")) :
				'<a href="/pass/pass:cancel?id='.$ePass['id'].'" class="dropdown-item">'.\Asset::icon('x-lg').' '.s("Résilier l'abonnement").'</a>';
		}

		return \main\DesignUi::getDiscMore($items, $danger);

	}

	// Un geste que l'état de l'abonnement interdit, à sa place, éteint, avec sa cause
	protected static function getDiscRefused(string $label, string $icon, string $reason): string {
		return \main\DesignUi::getDiscLink($label.'<span class="util-annotation">'.$reason.'</span>', $icon, [], disabled: TRUE);
	}

	protected static function getItemRefused(string $label, string $icon, string $reason): string {
		return '<a class="dropdown-item disabled"><div class="util-item-label">'.\Asset::icon($icon).' '.$label.'</div><div class="util-item-more">'.$reason.'</div></a>';
	}

	/**
	 * Les rangées de la fiche : à qui et quoi, le règlement et le montant, les livraisons et leur contenu, la remise, les
	 * pièces, la carte ou la cagnotte et les abonnements voisins. Une rangée qui n'a rien à dire ne s'écrit pas.
	 */
	protected function getRecord(Pass $ePass, \Collection $cPassProduct): string {

		// Un abonnement se souscrit en particulier : une fiche passée pro ensuite perd « Remettre à livrer » et « Renouveler »
		$customer = \selling\CustomerUi::link($ePass['customer']);

		if($ePass['customer']->isPro()) {
			$customer .= '<div class="util-annotation">'.\selling\CustomerUi::getCategory($ePass['customer']).'</div>';
		}

		$h = \main\DesignUi::getRecordItem(s("Client"), $customer);
		$h .= \main\DesignUi::getRecordItem(
			s("Offre"),
			'<a href="'.OfferUi::url($ePass['offer']).'">'.encode($ePass['offer']['name']).'</a><div class="util-annotation">'.OfferUi::getRhythm($ePass['offer']).'</div>'
		);

		if($ePass['canceledReason'] !== NULL) {
			$h .= \main\DesignUi::getRecordItem(s("Motif de la résiliation"), encode($ePass['canceledReason']));
		}

		$h .= $this->getRecordPayment($ePass);
		$h .= $this->getRecordPrice($ePass);
		$h .= $this->getRecordCount($ePass);

		if($cPassProduct->notEmpty()) {
			$h .= \main\DesignUi::getRecordItem(s("Contenu"), self::getRecordContent($cPassProduct));
		}

		$h .= $this->getRecordShop($ePass['sale']);
		$h .= $this->getRecordDocuments($ePass);
		$h .= $ePass['offer']->isWallet() ? $this->getRecordWallet($ePass) : $this->getRecordCard($ePass);

		if($ePass['ePassNext']->notEmpty()) {
			$h .= self::getNeighbor(s("Nouvel abonnement"), $ePass['ePassNext']);
		}

		if($ePass['ePassPrevious']->notEmpty()) {
			$h .= self::getNeighbor(s("Abonnement précédent"), $ePass['ePassPrevious']);
		}

		return $h;

	}

	// Un seul produit dit sa quantité sous son nom, plusieurs la portent chacun
	protected static function getRecordContent(\Collection $cPassProduct): string {

		if($cPassProduct->count() === 1) {

			$ePassProduct = $cPassProduct->first();

			return encode($ePassProduct['name']).'<div class="util-annotation">'.s("{value} par livraison", DeliveryUi::getQuantity($ePassProduct)).'</div>';

		}

		return DeliveryUi::getContent($cPassProduct).'<div class="util-annotation">'.s("par livraison").'</div>';

	}

	// Les livraisons par état : celles à livrer en grand, celles qu'une date fermée laisse à décaler ou à annuler en pastille,
	// puis les livrées et les annulées
	protected function getRecordCount(Pass $ePass): string {

		$cDeliveryClosed = $ePass['cDeliveryPlanned']->find(fn(Delivery $e) => $e->isOnClosedDate());

		$move = $cDeliveryClosed->find(fn(Delivery $e) => $e->isToMove())->count();
		$cancel = $cDeliveryClosed->count() - $move;
		$planned = $ePass['cDeliveryPlanned']->count() - $cDeliveryClosed->count();

		$done = $ePass['cDeliveryDone']->count();
		$canceled = $ePass['cDelivery']->find(fn(Delivery $e) => $e['status'] === Delivery::CANCELED)->count();

		$waiting = array_filter([
			($planned > 0) ? self::getLead(s("{value} à livrer", $planned)) : '',
			($move > 0) ? self::getPaymentTodo(s("{value} à décaler", $move)) : '',
			($cancel > 0) ? self::getPaymentTodo(s("{value} à annuler", $cancel)) : '',
		], fn(string $text) => $text !== '');

		$ended = array_filter([
			($done > 0) ? p("{value} livrée", "{value} livrées", $done) : '',
			($canceled > 0) ? p("{value} annulée", "{value} annulées", $canceled) : '',
		], fn(string $text) => $text !== '');

		if($waiting === []) {
			return ($ended === []) ? '' : \main\DesignUi::getRecordItem(s("Livraisons"), implode(', ', $ended));
		}

		return \main\DesignUi::getRecordItem(s("Livraisons"), implode(' ', $waiting).self::getPrecision($ended));

	}

	// La valeur qui compte sur une rangée, à l'encre d'alerte pour un geste attendu, sur la fiche comme sur la page d'une date
	public static function getLead(string $value, bool $alert = FALSE): string {
		return '<span class="util-record-lead'.($alert ? ' util-text-state util-deck-accent-warning' : '').'">'.$value.'</span>';
	}

	/**
	 * Le règlement de l'abonnement : ce qui est dû ou à rendre, avec son échéance, ou la phrase qui dit que rien n'attend,
	 * puis son mode et ce qui est réglé (`getSettledDetails()`). Les règlements un par un et leurs gestes sont dans leur
	 * bloc (`getRecordPayments()`).
	 */
	protected function getRecordPayment(Pass $ePass): string {

		$status = $ePass->getPaymentStatus();
		$mode = self::getPaymentMode($ePass);

		$value = match($status) {
			Pass::PAYMENT_LATE => $this->getRecordLate($ePass),
			Pass::PAYMENT_OWED => self::getLead(s("{value} à régler", \util\TextUi::money($ePass->getOwedToDate()))).($ePass['offer']->isWallet() ? '' : self::getPrecision([self::getPaymentDeadline($ePass['paymentDue'])])),
			Pass::PAYMENT_OVERPAID => self::getLead(s("{value} à rembourser", \util\TextUi::money($ePass['overpaid'])), TRUE),
			Pass::PAYMENT_PAID, Pass::PAYMENT_UP_TO_DATE => self::getPaymentSettled($ePass),
			Pass::PAYMENT_NEVER_PAID, Pass::PAYMENT_UNCONFIRMED, Pass::PAYMENT_DEBIT, Pass::PAYMENT_WALLET => self::getPaymentOpen($ePass),
		};

		// À la demande et sans livraison faite, l'abonnement n'a encore aucune échéance à dire
		if($value === '') {
			$value = $mode;
		}

		$details = $this->getSettledDetails($ePass, $status);

		// Résilié ou réduit par un avoir, l'abonnement n'a plus les échéances de sa souscription
		if(
			$ePass['canceledAt'] === NULL and
			$ePass['cSaleCredit']->empty() and
			$value !== $mode
		) {
			array_unshift($details, $mode);
		}

		$value .= self::getLostToNote($ePass);

		if($details !== []) {
			$value .= self::getPrecision([mb_ucfirst(implode(', ', $details))]);
		}

		// La marque reste sur un abonnement qui a un trop-perçu à rendre, que la rangée dit d'abord (`Pass::getPaymentStatus()`)
		if(
			$ePass->isNeverPaid() and
			$status !== Pass::PAYMENT_NEVER_PAID
		) {
			$value .= self::getPrecision([\payment\PaymentTransactionUi::getPaymentStatusLabel(\selling\Sale::NEVER_PAID, isRefund: FALSE)]);
		}

		$eSale = $ePass['sale'];
		$eElement = $eSale['invoice']->empty() ? $eSale : $eSale['invoice'];

		// Remboursement noté, aucun avoir attendu : la pastille dit ce qui est rendu sans plus rien réclamer
		$isNoted = (
			$ePass['settledRefunded'] > 0.0 and
			$ePass['lostOwed'] === FALSE and
			$ePass['lostToNote'] === 0.0
		);

		$refund = \payment\OnlineRefundUi::getBadge($eElement, alert: $isNoted === FALSE).\payment\TerminalUi::getBadge($eElement);

		if($refund !== '') {
			$value .= '<div>'.$refund.'</div>';
		}

		return \main\DesignUi::getRecordItem(s("Règlement"), $value, class: match($status) {
			Pass::PAYMENT_LATE, Pass::PAYMENT_OVERPAID, Pass::PAYMENT_UNCONFIRMED => 'util-record-item-todo util-deck-accent-warning',
			Pass::PAYMENT_OWED => 'util-record-item-todo',
			Pass::PAYMENT_NEVER_PAID, Pass::PAYMENT_DEBIT, Pass::PAYMENT_WALLET, Pass::PAYMENT_PAID, Pass::PAYMENT_UP_TO_DATE => '',
		});

	}

	// Ce que le prestataire de la carte a déjà rendu de la somme à rembourser (`PaymentLib::fillLostToNote()`)
	private static function getLostToNote(Pass $ePass): string {

		$ePass->expects(['lostToNote', 'lostToNoteDispute']);

		return ($ePass['lostToNote'] > 0.0) ?
			'<div class="color-text">'.\payment\OnlineRefundUi::getLostToNoteText($ePass['lostToNote'], $ePass['lostToNoteDispute']).'</div>' :
			'';

	}

	// Le retard, la somme due quand il n'en est qu'une part, et la plus ancienne échéance passée
	protected function getRecordLate(Pass $ePass): string {

		$h = self::getLead(s("{value} en retard", \util\TextUi::money($ePass['owedLate'])), TRUE);

		if($ePass->getOwedNotLate() > 0.0) {
			$h .= ' '.s("sur {value} à régler", \util\TextUi::money($ePass->getOwedToDate()));
		}

		$h .= self::getPrecision([self::getPaymentDeadline($ePass['paymentLate'])]);

		return $h;

	}

	// Souscrit en boutique, l'abonnement dit aussi le mode que le client a choisi
	protected static function getPaymentMode(Pass $ePass): string {

		if($ePass['offer']->isWallet()) {
			return OfferUi::p('paymentMode')->values[Offer::WALLET];
		}

		$payments = OfferUi::getPaymentsLabel($ePass['payments']);

		return ($ePass['paymentWay'] === NULL) ?
			$payments :
			s("{way}, {payments}", ['way' => OfferUi::getWayLabel($ePass['paymentWay']), 'payments' => lcfirst($payments)]);

	}

	/**
	 * Ce qui est réglé, net des remboursements, sur ce que l'abonnement vaut (`PaymentLib::fillSettled()`). Avec un avoir, le
	 * prix ne compte plus : ce qui est dû après lui le remplace. Réglé en entier et sans avoir, la rangée a déjà tout dit.
	 * Rendu au-delà de ce qui est réglé, un chèque revenu impayé après le remboursement du trop-perçu, le net serait
	 * négatif : les deux sommes se disent à part (`PaymentLib::fillReceived()`).
	 *
	 * @return list<string>
	 */
	protected function getSettledDetails(Pass $ePass, string $status): array {

		[$paid, $due] = $ePass['offer']->isWallet() ? [$ePass['paid'], $ePass['walletTotal']] : [$ePass['settledPaid'], $ePass['settledDue']];

		$isPaid = ($status === Pass::PAYMENT_PAID);
		$credits = $ePass['cSaleCredit']->count();

		if($paid < 0.0) {

			$settled = [];

			if($ePass['settledReceived'] > 0.0) {
				$settled[] = s("{value} réglés", \util\TextUi::money($ePass['settledReceived']));
			}

			$settled[] = s("{value} remboursés", \util\TextUi::money($ePass['settledRefunded']));

		} else if($paid > 0.0) {
			$settled = [s("{value} réglés", \util\TextUi::money($paid))];
		} else {
			$settled = [s("rien de réglé")];
		}

		if($credits > 0) {

			// Tout annulé et tout rendu, la rangée dit déjà « Rien à régler »
			if($isPaid) {
				return ($due > 0.0) ? [p("{due} après l'avoir", "{due} après les avoirs", $credits, ['due' => \util\TextUi::money($due)])] : [];
			}

			return [
				($due > 0.0) ?
					p("{due} en tout après l'avoir", "{due} en tout après les avoirs", $credits, ['due' => \util\TextUi::money($due)]) :
					p("rien de dû après l'avoir", "rien de dû après les avoirs", $credits),
				...$settled
			];

		}

		if($isPaid) {
			return [];
		}

		if(
			$due > 0.0 and
			$paid > 0.0
		) {
			return [s("{paid} réglés sur {price}", ['paid' => \util\TextUi::money($paid), 'price' => \util\TextUi::money($due)])];
		}

		return ($due > 0.0 or $paid !== 0.0) ? $settled : [];

	}

	// Le prix, ce que les avoirs en déduisent, et la TVA qu'il contient
	protected function getRecordPrice(Pass $ePass): string {

		$eSale = $ePass['sale'];
		$deducted = abs($ePass['cSaleCredit']->sum('priceIncludingVat'));

		$value = \util\TextUi::money($eSale['priceIncludingVat']);

		if($deducted > 0.0) {
			$value .= '<div>'.\payment\PaymentTransactionUi::getDeductedDetail(['deducted' => $deducted, 'creditNotes' => []]).'</div>';
		}

		if($eSale['hasVat']) {
			$vat = array_map(fn(array $rate) => s("{value} de TVA à {rate} %", ['value' => \util\TextUi::money($rate['vat']), 'rate' => \util\TextUi::number($rate['vatRate'], NULL)]), $eSale['vatByRate']);
			$value .= self::getPrecision([s("{value} HT", \util\TextUi::money($eSale['priceExcludingVat'])), ...$vat]);
		}

		return \main\DesignUi::getRecordItem(s("Montant"), $value);

	}

	// Ce que la souscription dit de sa boutique, de la remise des livraisons et de son commentaire
	protected function getRecordShop(\selling\Sale $eSale): string {

		$h = '';

		if($eSale['shop']->notEmpty()) {
			$h .= \main\DesignUi::getRecordItem(s("Boutique"), '<a href="'.\shop\ShopUi::adminUrl($eSale['structure'], $eSale['shop']).'">'.encode($eSale['shop']['name']).'</a>');
		}

		$address = $eSale->hasDeliveryAddress() ?
			'<a href="'.$eSale->getDeliveryAddressLink().'" target="_blank">'.$eSale->getDeliveryAddress('html', $eSale['structure']).'</a>' :
			'';

		if($eSale['shopPoint']->notEmpty()) {
			$h .= \main\DesignUi::getRecordItem(
				s("Mode de livraison"),
				\shop\PointUi::p('type')->values[$eSale['shopPoint']['type']].self::getPrecision([($eSale['shopPoint']['type'] === \shop\Point::PLACE) ? encode($eSale['shopPoint']['name']) : $address])
			);
		} else if($address !== '') {
			$h .= \main\DesignUi::getRecordItem(s("Adresse de livraison"), $address);
		}

		if($eSale['comment'] !== NULL) {
			$h .= \main\DesignUi::getRecordItem(\selling\SaleUi::p('comment')->label, \util\TextUi::multiline($eSale['comment']));
		}

		return $h;

	}

	/**
	 * Les pièces de l'abonnement : sa facture, ou celles de ses acomptes tant qu'elle n'est pas créée et qu'aucun avoir ne
	 * les annule (`PassLib::getDepositsRefunded()`), puis ses avoirs. Une facture qui n'a pas encore son numéro n'a ni page
	 * ni PDF à ouvrir : elle dit sa création en cours, sans lien. Une création échouée se lit sous chaque pièce
	 * qu'elle touche, et les autres passent à la ligne.
	 */
	protected function getRecordDocuments(Pass $ePass): string {

		$eInvoice = $ePass['sale']['invoice'];
		$cSaleCredit = $ePass['cSaleCredit'];

		$documents = $ePass['cInvoiceDeposit']->makeArray(fn(\selling\Invoice $e) => '<a href="'.\selling\InvoiceUi::url($e).'">'.s("Facture d'acompte {value}", encode($e['number'])).'</a>');
		$lines = [];

		// Une pièce échouée prend sa ligne, après celles qui la précèdent
		$addFailed = function(string $document) use(&$documents, &$lines): void {

			if($documents !== []) {
				$lines[] = implode(', ', $documents);
				$documents = [];
			}

			$lines[] = $document.'<div class="util-annotation color-danger">'.s("Création échouée").'</div>';

		};

		if($eInvoice->notEmpty()) {

			$isFailed = $ePass['eInvoiceFinal']->isGenerationFailed();

			if($eInvoice['number'] === NULL) {
				$document = $isFailed ? s("Facture") : self::getDocumentWaiting(s("Facture"));
			} else {
				$document = '<a href="'.\selling\InvoiceUi::url($eInvoice).'">'.s("Facture {value}", encode($eInvoice['number'])).'</a>';
			}

			if($isFailed) {
				$addFailed($document);
			} else {
				$documents[] = $document;
			}

		}

		$creditsFailed = 0;
		$creditsWaiting = 0;

		foreach($cSaleCredit as $eSaleCredit) {

			if($eSaleCredit['invoice']->empty()) {
				continue;
			}

			if($eSaleCredit['invoice']->isGenerationFailed()) {
				$creditsFailed++;
			} else if($eSaleCredit['invoice']['number'] === NULL) {
				$creditsWaiting++;
			}

		}

		if($creditsFailed > 0) {
			$addFailed(p("Facture d'avoir", "{value} factures d'avoir", $creditsFailed));
		}

		if($creditsWaiting > 0) {
			$documents[] = self::getDocumentWaiting(p("Facture d'avoir", "{value} factures d'avoir", $creditsWaiting));
		}

		foreach($cSaleCredit as $eSaleCredit) {
			$documents[] = '<a href="'.\selling\SaleUi::url($eSaleCredit).'">'.(($cSaleCredit->count() === 1) ? s("Avoir n°{value}", $eSaleCredit['document']) : self::getCreditNoteLabel($eSaleCredit)).'</a>';
		}

		if($documents !== []) {
			$lines[] = implode(', ', $documents);
		}

		if($lines === []) {
			return '';
		}

		// Une enveloppe : la fiche met en ligne les div posées à même la valeur
		$value = (count($lines) === 1) ? $lines[0] : '<div><div>'.implode('</div><div>', $lines).'</div></div>';

		return \main\DesignUi::getRecordItem(s("Documents"), $value);

	}

	protected static function getDocumentWaiting(string $document): string {
		return $document.' <span class="color-muted">'.s("création en cours").'</span>';
	}

	protected static function getCreditNoteLabel(\selling\Sale $eSaleCredit): string {
		return s("Avoir n°{document} de {amount}", ['document' => $eSaleCredit['document'], 'amount' => \util\TextUi::money(abs($eSaleCredit['priceIncludingVat']))]);
	}

	/**
	 * La cagnotte qui règle l'abonnement : son solde, qui mène à elle, et ce qui lui manque pour la prochaine livraison
	 * (`Pass::getWalletMissing()`). Désactivée, elle n'a pas de solde et ne se crédite pas (`\selling\Customer::acceptWallet()`) :
	 * elle se réactive, comme depuis la fiche du client.
	 */
	protected function getRecordWallet(Pass $ePass): string {

		$ePass->expects(['walletDue']);

		$eCustomer = $ePass['customer'];

		// Le client est celui de la structure de l'abonnement, que la fiche porte entière : la garde d'« Activer la
		// cagnotte » est celle de la fiche du client (`\selling\CustomerUi`), qui lit `isLegal`
		$eCustomer['structure'] = $ePass['structure'];

		$url = \selling\CustomerUi::url($eCustomer).'?tab=wallet';

		if($eCustomer->acceptWallet() === FALSE) {

			$value = '<a href="'.$url.'">'.s("Désactivée").'</a>';

			// Elle ne règle plus les livraisons à venir : à réactiver tant qu'il en reste
			if($ePass['walletDue'] <= 0.0 and $ePass['status'] !== Pass::ACTIVE) {
				return \main\DesignUi::getRecordItem(s("Cagnotte"), $value);
			}

			$action = ($eCustomer->canWrite() and $eCustomer->canManage() and $eCustomer->acceptEnableWallet()) ?
				'<a href="/payment/wallet:enable?structure='.$eCustomer['structure']['id'].'&customer='.$eCustomer['id'].'" class="btn btn-sm btn-outline-primary">'.s("Activer la cagnotte").'</a>' :
				'';

			return \main\DesignUi::getRecordItem(s("Cagnotte"), $value, $action, 'util-record-item-todo');

		}

		$balance = '<a href="'.$url.'">'.\util\TextUi::money($eCustomer['wallet']).'</a>';

		if($ePass->getPaymentStatus() === Pass::PAYMENT_WALLET) {
			return \main\DesignUi::getRecordItem(
				s("Cagnotte"),
				self::getLead($balance, TRUE).self::getPrecision([s("Il manque {value} pour la prochaine livraison", \util\TextUi::money($ePass->getWalletMissing()))]),
				class: 'util-record-item-todo util-deck-accent-warning'
			);
		}

		// Résilié et clos, la fiche n'a plus de disque : le crédit qui règle ce qui reste dû se fait ici
		$action = (
			$ePass['status'] === Pass::CANCELED and
			$ePass['walletDue'] > 0.0 and
			$eCustomer->canWrite()
		) ? '<a href="'.self::urlCredit($eCustomer).'" class="btn btn-sm btn-outline-primary">'.s("Créditer").'</a>' : '';

		return \main\DesignUi::getRecordItem(s("Cagnotte"), $balance, $action);

	}

	protected static function urlCredit(\selling\Customer $eCustomer): string {
		return '/payment/wallet:create?customer='.$eCustomer['id'].'&source='.\payment\Wallet::IN_PAYMENT;
	}

	/**
	 * La carte du client qui débite les échéances (`PassLib::fillCard()`) : enregistrée, son retrait et son prochain débit,
	 * ou le lien de paiement actif qui le suspend, retirée, ou à demander au client par un e-mail du produit
	 * (`PassLib::requestCard()`), la page de la carte étant sous sa commande. La demande se montre à qui peut l'envoyer
	 * (`Pass::canWrite()`), et une fois envoyée dans la journée, la rangée le dit à sa place. Une structure dont la connexion
	 * ne débite pas une carte enregistrée lit ce qui la relie (`PassCardUi::getUnlinked()`). Rien en une fois, où la carte ne
	 * débite pas, ni sans carte sur une structure où elle ne s'enregistre pas (`PassSetting::isCardActive()`).
	 */
	protected function getRecordCard(Pass $ePass): string {

		if(
			$ePass->isPaidOnce() or
			$ePass['cPayment']->empty()
		) {
			return '';
		}

		$action = '';

		if($ePass->hasCard()) {

			$value = s("Enregistrée");

			// Le lendemain, la fiche dit ce débit à confirmer
			if($ePass['cardProcessing'] and $ePass['ePaymentToConfirm']->empty()) {
				$value .= '<div class="util-annotation">'.s("Débit en cours").'</div>';
			} else if($ePass['cardNextAt'] !== NULL) {
				$value .= '<div class="util-annotation">'.s("Prochain débit le {value}", self::getDate($ePass['cardNextAt'])).'</div>';
			} else if($ePass['cardSuspended']) {
				$value .= '<div class="util-annotation">'.s("Débit suspendu, un lien de paiement est actif").'</div>';
			}

			if($ePass->assertStopCard()) {
				$action = '<a data-ajax="/pass/pass:doStopCard" post-id="'.$ePass['id'].'" class="btn btn-sm btn-outline-primary" data-confirm="'.s("Retirer la carte du client ? Les échéances de cet abonnement ne seront plus débitées sur cette carte.").'">'.s("Retirer").'</a>';
			}

		} else if($ePass['cardStoppedFailed']) {
			$value = s("Retirée après deux refus");
		} else if($ePass->hasCardStopping()) {
			$value = s("Retirée");
		} else if(
			$ePass->canWrite() and
			PassSetting::isCardActive($ePass['structure']) and
			$ePass['cardUnlinked'] and
			$ePass['status'] === Pass::ACTIVE and
			// À retirer avec la même condition de `Pass::acceptCard()`
			$ePass['sale']['invoice']->empty() and
			$ePass['cPaymentCard']->notEmpty()
		) {
			$value = PassCardUi::getUnlinked($ePass['structure']);
		} else if($ePass->acceptCard()) {

			$value = \main\DesignUi::getEmptyValue(s("Aucune carte enregistrée"));

			if($ePass->canWrite()) {

				// Le client enregistre sa carte depuis son compte, que l'invitation lui fait ouvrir
				if($ePass['cardRequested']) {
					$value .= '<div class="util-annotation">'.s("Demandée le {value}", \util\DateUi::numeric(\Clock::date(), \util\DateUi::DAY_MONTH)).'</div>';
				} else if($ePass['customer']['user']->empty()) {

					$value .= '<div class="util-annotation">'.s("Pas de compte client").'</div>';

					// Une invitation encore valable attend le client, une expirée se renvoie
					if($ePass['customerInvite']->notEmpty() and $ePass['customerInvite']->acceptExpired()) {
						$value .= '<div class="util-annotation">'.s("Invitation envoyée le {value}", \util\DateUi::numeric($ePass['customerInvite']['createdAt'], \util\DateUi::DATE)).'</div>';
					} else if($ePass['customer']->canManage() and $ePass['customer']->acceptInvite()) {
						$action = '<a href="/selling/customerInvite:create?customer='.$ePass['customer']['id'].'" class="btn btn-sm btn-outline-primary">'.\Asset::icon('envelope').' '.s("Inviter à créer un compte client").'</a>';
					}

				} else if($ePass['customer']->getDocumentEmails(\selling\Pdf::INVOICE) === []) {
					$value .= '<div class="util-annotation">'.s("Le client n'a pas d'adresse e-mail").'</div>';
					$action = '<a href="/selling/customer:update?id='.$ePass['customer']['id'].'" class="btn btn-sm btn-outline-primary">'.s("Ajouter son adresse").'</a>';
				} else if($ePass->acceptRequestCard()) {
					$action = '<a data-ajax="/pass/pass:doRequestCard" post-id="'.$ePass['id'].'" class="btn btn-sm btn-outline-primary" '.attr('data-confirm', s("Envoyer à {value} un e-mail qui lui demande d'enregistrer sa carte ?", $ePass['customer']->getName())).'>'.s("Demander la carte").'</a>';
				}

			}

		} else {
			return '';
		}

		return \main\DesignUi::getRecordItem(s("Carte"), $value, $action);

	}

	// L'abonnement d'avant ou d'après du même client sur l'offre (`PassLib::fillRenew()`), que son chevron ouvre
	protected static function getNeighbor(string $label, Pass $ePass): string {

		$date = substr($ePass['createdAt'], 0, 10);

		$state = match($ePass->getStatusShown()) {
			Pass::ACTIVE => p("{value} livraison à livrer", "{value} livraisons à livrer", $ePass['planned']),
			Pass::CLOSED => s("terminé"),
			Pass::CANCELED => s("résilié"),
		};

		return \main\DesignUi::getRecordItem(
			$label,
			s("du {value}", \util\DateUi::textual($date, self::getDateFormat($date))).'<div class="util-annotation">'.$state.'</div>',
			'<a href="'.self::url($ePass).'">'.\Asset::icon('chevron-right').'</a>',
			'util-record-item-open'
		);

	}

	/**
	 * Les livraisons de l'abonnement à la suite, chacune à sa date (`DeliveryLib::getByPass()`), qui ouvre la page de cette
	 * date. La colonne de la vente n'est là que si une livraison en a une. D'un nombre de livraisons, celles à venir n'ont
	 * pas de date : une seule ligne, dont le geste marque la prochaine.
	 */
	protected function getRecordDeliveries(Pass $ePass, bool $canWrite): string {

		$isCount = $ePass['offer']->isCount();
		$withSale = $ePass['cDelivery']->contains(fn(Delivery $e) => $e['status'] !== Delivery::CANCELED and $e['sale']->notEmpty());

		$cDeliveryShown = $ePass['cDelivery']->find(fn(Delivery $e) => $isCount === FALSE or $e['status'] !== Delivery::PLANNED);

		$list = '';

		foreach($cDeliveryShown as $eDelivery) {
			$list .= match($eDelivery['status']) {
				// Les dates où elle peut passer sont posées sur la copie de `cDeliveryPlanned`
				Delivery::PLANNED => $this->getPlannedRow($ePass, $ePass['cDeliveryPlanned'][$eDelivery['id']], $canWrite, $withSale),
				Delivery::DONE => $this->getDoneRow($ePass, $eDelivery, $canWrite, $withSale),
				Delivery::CANCELED => $this->getCanceledDeliveryRow($eDelivery, $withSale),
			};
		}

		if(
			$isCount and
			$ePass['cDeliveryPlanned']->notEmpty()
		) {
			$list .= $this->getCountRow($ePass, $canWrite, $withSale);
		}

		if($list === '') {
			return '';
		}

		$h = '<div style="order: var(--util-layout-aside-rank-content)">';

			$h .= \main\DesignUi::getTitle('h3', s("Livraisons"));

			$h .= '<div class="util-table util-table-hover util-table-middle util-table-stack util-table-stack-compact util-list-cards pass-record-deliveries'.($withSale ? '' : ' pass-record-deliveries-unsold').'">';

				$h .= '<div class="util-table-head">';
					$h .= '<div>'.s("Date").'</div>';
					$h .= '<div>'.s("Livraison").'</div>';
					$h .= $withSale ? '<div>'.s("Vente").'</div>' : '';
					$h .= '<div></div>';
					$h .= '<div></div>';
				$h .= '</div>';

				$h .= $list;

			$h .= '</div>';

		$h .= '</div>';

		return $h;

	}

	// Une ligne de la liste des livraisons, qui s'ouvre sur `$url`, l'adresse de sa date, quand elle en a une. `$sale` vaut
	// NULL quand la liste n'a pas de colonne de vente
	protected function getRecordRow(string $date, string $rank, ?string $sale, string $gesture = '', ?string $url = NULL): string {

		$h = '<div class="util-table-row'.($url === NULL ? '' : ' util-table-row-open').'">';
			$h .= '<div>'.$date.'</div>';
			$h .= '<div class="hide-sm-down">'.$rank.'</div>';
			$h .= ($sale === NULL) ? '' : '<div>'.$sale.'</div>';
			$h .= '<div class="util-table-stack-answer">'.$gesture.'</div>';
			$h .= '<div class="util-table-stack-action">'.($url === NULL ? '' : '<a href="'.$url.'">'.\Asset::icon('chevron-right').'</a>').'</div>';
		$h .= '</div>';

		return $h;

	}

	// Restée sur une date fermée, une livraison dit ce qu'elle attend et son geste, comme la page de sa date
	// (`Delivery::isToMove()`, `DeliveryUi::getClosedGesture()`)
	protected function getPlannedRow(Pass $ePass, Delivery $eDelivery, bool $canWrite, bool $withSale): string {

		$date = mb_ucfirst(self::getDate($eDelivery['date']));

		if($eDelivery->isOnClosedDate()) {
			$date .= ' '.self::getPaymentTodo($eDelivery->isToMove() ? s("À décaler, date fermée") : s("À annuler, date fermée"));
			$gesture = $canWrite ? DeliveryUi::getClosedGesture($eDelivery) : '';
		} else {
			$date .= $eDelivery->isLate() ? ' '.self::getPaymentTodo(s("En retard")) : '';
			$gesture = ($canWrite and $eDelivery->isDue()) ? self::getDoneGesture($eDelivery) : '';
		}

		return $this->getRecordRow(
			$date.self::getReplaced($eDelivery),
			self::getRank($eDelivery['rank']),
			$withSale ? self::getRecordSale($eDelivery) : NULL,
			$gesture,
			DeliveryUi::getDateUrl($ePass['structure'], $eDelivery['date'])
		);

	}

	// « Marquer livrée », éteint avec sa cause dans un exercice clos, comme sur la page d'une date
	protected static function getDoneGesture(Delivery $eDelivery): string {
		return $eDelivery->acceptDone() ? self::getDoneButton($eDelivery) : DeliveryUi::getGestureRefused(s("Marquer livrée"), s("Exercice clos"));
	}

	protected function getCountRow(Pass $ePass, bool $canWrite, bool $withSale): string {

		$cDeliveryPlanned = $ePass['cDeliveryPlanned'];
		$eDeliveryNext = $ePass['eDeliveryNext'];

		$first = $eDeliveryNext['rank'];
		$last = $first + $cDeliveryPlanned->count() - 1;

		$rank = ($first === $last) ?
			self::getRank($first) :
			s("{first} à {last}", ['first' => ($first === 1) ? s("1re") : s("{value}e", $first), 'last' => self::getRank($last)]);

		return $this->getRecordRow(
			s("À la demande"),
			$rank,
			$withSale ? self::getRecordSale($eDeliveryNext) : NULL,
			$canWrite ? self::getDoneGesture($eDeliveryNext) : ''
		);

	}

	// Une livrée se corrige, sa date ou la livraison remise à livrer (`DeliveryUi::correct()`) ; refusé, le geste reste à sa
	// place, éteint, avec sa cause
	protected function getDoneRow(Pass $ePass, Delivery $eDelivery, bool $canWrite, bool $withSale): string {

		if($canWrite === FALSE) {
			$gesture = '';
		} else if($eDelivery->acceptCorrect()) {
			$gesture = '<a href="'.DeliveryUi::urlCorrect($eDelivery).'" class="btn btn-sm btn-outline-primary">'.s("Corriger").'</a>';
		} else {
			$gesture = DeliveryUi::getGestureRefused(s("Corriger"), DeliveryUi::getUndoRefusal($eDelivery));
		}

		return $this->getRecordRow(
			mb_ucfirst(self::getDate($eDelivery['date'])).' <span class="color-muted">'.s("livrée").'</span>'.self::getReplaced($eDelivery),
			self::getRank($eDelivery['rank']),
			$withSale ? self::getRecordSale($eDelivery) : NULL,
			$gesture,
			DeliveryUi::getDateUrl($ePass['structure'], $eDelivery['date'])
		);

	}

	// Une annulée n'a pas de rang, les autres se comptant sans elle, et son avoir se lit avec les pièces (`getRecordDocuments()`)
	protected function getCanceledDeliveryRow(Delivery $eDelivery, bool $withSale): string {

		$date = ($eDelivery['date'] === NULL) ? s("À la demande") : mb_ucfirst(self::getDate($eDelivery['date']));

		return $this->getRecordRow(
			$date.' <span class="color-muted">'.s("annulée").'</span>',
			'',
			$withSale ? '' : NULL
		);

	}

	protected static function getReplaced(Delivery $eDelivery): string {

		return ($eDelivery['dateInitial'] === NULL or $eDelivery['dateInitial'] === $eDelivery['date']) ?
			'' :
			'<div class="util-annotation">'.s("à la place du {value}", self::getDate($eDelivery['dateInitial'])).'</div>';

	}

	protected static function getRecordSale(Delivery $eDelivery): string {

		$eSale = $eDelivery['sale'];

		return $eSale->empty() ? '' : '<a href="'.\selling\SaleUi::url($eSale).'">'.s("Vente n°{value}", $eSale['document']).'</a>';

	}

	/**
	 * Les règlements de l'abonnement, dans la forme de l'historique : chacun avec son montant, son jour et son mode, puis ce
	 * qui reste à payer. Réglé moins remboursé retombe sur le réglé de la rangée « Règlement ». Une colonne fondue range le
	 * bloc avant les disques tant qu'il attend un geste.
	 */
	protected function getRecordPayments(Pass $ePass): string {

		// Marqué « Ne sera pas payé », l'abonnement ne réclame plus ses échéances
		$cPaymentLeft = $ePass->isNeverPaid() ? new \Collection() : $ePass['cPayment']->find(fn(Payment $e) => $e->isSettled() === FALSE);

		$steps = '';

		foreach($ePass['cPaymentReal'] as $ePaymentReal) {
			$steps .= $this->getReceivedStep($ePass, $ePaymentReal);
		}

		foreach($cPaymentLeft as $ePayment) {
			$steps .= $this->getPaymentStep($ePass, $ePayment);
		}

		$gestures = $this->getPaymentGestures($ePass, $cPaymentLeft);

		if(
			$steps === '' and
			$gestures === ''
		) {
			return '';
		}

		$order = in_array($ePass->getPaymentStatus(), [Pass::PAYMENT_LATE, Pass::PAYMENT_OWED, Pass::PAYMENT_UNCONFIRMED, Pass::PAYMENT_OVERPAID], TRUE) ?
			'order: var(--util-layout-aside-rank-alert)' :
			'order: var(--util-layout-aside-rank-note)';

		$h = '<div class="util-block bg-secondary-tint" style="'.$order.'">';
			$h .= '<h3>'.s("Règlements").'</h3>';
			$h .= ($steps === '') ? '' : \main\DesignUi::getProcedure($steps, 'dots', class: 'mb-0');
			$h .= $gestures;
		$h .= '</div>';

		return $h;

	}

	// Un règlement reçu ou rendu (`PaymentLib::getReceived()`), que son panneau date mais dont la colonne peut être vide. La
	// cagnotte ne rend pas l'argent au client, elle se recrédite
	protected function getReceivedStep(Pass $ePass, \payment\Payment $ePayment): string {

		$amount = $ePayment['amountIncludingVat'];
		$date = ($ePayment['paidAt'] === NULL) ? NULL : \util\DateUi::numeric($ePayment['paidAt']);

		if($amount >= 0.0) {
			$text = ($date === NULL) ? s("réglé") : s("réglé le {value}", $date);
		} else if($ePass['offer']->isWallet()) {
			$text = ($date === NULL) ? s("recrédité") : s("recrédité le {value}", $date);
		} else {
			$text = ($date === NULL) ? s("remboursé") : s("remboursé le {value}", $date);
		}

		return \main\DesignUi::getProcedureStep(
			'<div><b>'.\util\TextUi::money(abs($amount)).'</b></div><div class="util-annotation">'.$text.' · '.encode($ePayment['method']['name']).'</div>',
			tint: ($amount >= 0.0) ? 'var(--success)' : NULL
		);

	}

	/**
	 * Une échéance qui reste à payer, par ce qui lui manque : son jour ou ce que la carte en fait, la relance envoyée et le
	 * débit refusé. Un débit qui attend sa confirmation a pu aboutir, il se vérifie avant de faire régler l'échéance
	 * autrement.
	 */
	protected function getPaymentStep(Pass $ePass, Payment $ePayment): string {

		$amount = $ePayment->getCardAmount();
		$todo = '';

		if($ePayment->isCardToConfirm()) {
			$todo = s("Débit à confirmer");
			$details = [s("débit du {value}, à vérifier chez le prestataire", self::getDate(substr($ePayment['cardAt'], 0, 10)))];
		} else if($ePayment->isCardHeld()) {
			$details = [lcfirst(self::getPaymentDebit($ePayment))];
		} else {

			$details = [self::getPaymentDeadline($ePayment['dueAt'])];

			if($ePayment['dueAt'] < \Clock::date()) {

				$todo = s("En retard");

				// Une relance de la facture partie avant cette échéance n'en réclamait rien
				$eInvoice = $ePass['eInvoiceFinal'];
				$eElement = ($eInvoice->notEmpty() and $eInvoice['remindedAt'] !== NULL and $eInvoice['remindedAt'] > $ePayment['dueAt']) ? $eInvoice : $ePayment;

				if($eElement['secondRemindedAt'] !== NULL) {
					$details[] = s("2e relance envoyée le {value}", \util\DateUi::numeric($eElement['secondRemindedAt']));
				} else if($eElement['remindedAt'] !== NULL) {
					$details[] = s("relance envoyée le {value}", \util\DateUi::numeric($eElement['remindedAt']));
				}

			}

		}

		$h = '<div>'.(($amount === NULL) ? '' : '<b>'.\util\TextUi::money($amount).'</b> ').(($todo === '') ? '' : self::getPaymentTodo($todo)).'</div>';
		$h .= self::getPrecision($details);

		if($ePayment['card'] === Payment::FAILED) {
			$h .= $this->getCardFailure($ePass, $ePayment, FALSE);
		}

		return \main\DesignUi::getProcedureStep($h, tint: ($todo === '') ? NULL : 'var(--warning)');

	}

	/**
	 * Au pied des règlements, « Noter le règlement » et « Noter le remboursement » d'un trop-perçu (`Pass::assertRefund()`),
	 * puis le TPE (`getReader()`). Un débit en cours sur la carte ne se fait pas régler autrement, sauf quand une autre
	 * échéance est déjà due, et un envoi au TPE pas davantage.
	 */
	protected function getPaymentGestures(Pass $ePass, \Collection $cPaymentLeft): string {

		$isCardProcessing = (
			$ePass->isUnsettled() === FALSE and
			$cPaymentLeft->notEmpty() and
			$cPaymentLeft->first()['card'] === Payment::PROCESSING
		);

		$settle = ($isCardProcessing or $ePass['ePaymentElement']['isReaderSent']) ? '' : self::getSettle($ePass);
		$gestures = $settle;

		if(
			$ePass->isOverpaid() and
			$ePass->assertRefund()
		) {
			$gestures .= '<a href="/pass/pass:refund?id='.$ePass['id'].'" class="btn btn-sm btn-outline-primary">'.s("Noter le remboursement").'</a>';
		}

		$reader = $this->getReader($ePass);

		if($reader !== '') {
			$reader = '<div class="mt-1">'.$reader.'</div>';
		}

		if($gestures === '') {
			return $reader;
		}

		$h = ($settle === '') ? '' : self::getSettleRefusal($ePass);
		$h .= '<div class="flex-buttons mt-1">'.$gestures.'</div>';
		$h .= $reader;

		return $h;

	}

	/**
	 * Encaisser au TPE ce qui reste à régler, et suivre l'envoi qui attend la carte, à qui écrit la pièce : l'écran du
	 * prestataire ne juge pas ce droit. La pièce y passe sans ses règlements, dont ceux payés au TPE auraient chacun leur
	 * rangée sous une liste qui les dit déjà. L'envoi parti se suit jusqu'à son issue, quoi que l'abonnement doive encore.
	 */
	protected function getReader(Pass $ePass): string {

		$eElement = $ePass['ePaymentElement'];

		if(
			$eElement->canWrite() === FALSE or
			(
				$eElement['isReaderSent'] === FALSE and
				$ePass->getSettledRemaining() <= 0.0
			)
		) {
			return '';
		}

		return \payment\TerminalUi::getReader((clone $eElement)->merge(['cPayment' => new \Collection()]), 'pass');

	}

	/**
	 * Ce qui est arrivé à l'abonnement : l'historique de sa vente, ses avoirs et sa résiliation. La souscription y tient en
	 * une ligne, la création de la vente, sa confirmation et son entrée dans Livré étant le même instant, et la vente que
	 * la résiliation annule ne se dit pas deux fois. Une facture refusée au règlement n'attend plus rien : depuis le
	 * 2026-12-24, seul le producteur crée la facture d'un abonnement.
	 */
	protected function getRecordHistory(Pass $ePass, \Collection $cHistory): string {

		$events = [];

		foreach($ePass['cSaleCredit'] as $eSaleCredit) {
			$events[] = self::getHistoryEvent($eSaleCredit['createdAt'], self::getCreditNoteLabel($eSaleCredit), $eSaleCredit['createdBy']);
		}

		if($ePass['canceledAt'] !== NULL) {
			$events[] = self::getHistoryEvent($ePass['canceledAt'], self::p('status')->values[Pass::CANCELED], $ePass['canceledBy']);
		}

		foreach($cHistory as $eHistory) {

			if($eHistory['event']['fqn'] === 'sale-delivered') {
				$events[] = self::getHistoryEvent($eHistory['date'], s("Souscrit"), $eHistory['user']);
			} else if(in_array($eHistory['event']['fqn'], ['sale-created', 'sale-basket', 'sale-confirmed', 'sale-delivered-cancel', 'sale-canceled', 'pass-invoice-missing', 'pass-invoice-vat'], TRUE) === FALSE) {
				$events[] = $eHistory;
			}

		}

		if($events === []) {
			return '';
		}

		usort($events, fn(\selling\History $a, \selling\History $b) => $b['date'] <=> $a['date']);

		$h = '<div class="util-block bg-secondary-tint" style="order: var(--util-layout-aside-rank-history)">';
			$h .= '<h3>'.s("Historique").'</h3>';
			$h .= new \selling\HistoryUi()->getRows(new \Collection($events));
		$h .= '</div>';

		return $h;

	}

	// Un fait de l'abonnement que l'historique de sa vente ne porte pas, dans la forme de ses lignes
	protected static function getHistoryEvent(string $date, string $name, \user\User $eUser): \selling\History {

		return new \selling\History([
			'date' => $date,
			'event' => new \selling\Event(['fqn' => 'pass', 'name' => $name]),
			'user' => $eUser,
			'comment' => NULL
		]);

	}

	protected static function getPaymentsTitle(Pass $ePass): string {
		return ($ePass['cPayment']->count() > 1) ? s("Échéances") : s("Échéance");
	}

	protected static function getRemindLabel(Payment|\selling\Invoice $e): string {

		return match($e->getPendingReminder()) {
			\selling\Invoice::REMINDER_FIRST => s("Envoyer la 1<sup>re</sup> relance"),
			\selling\Invoice::REMINDER_SECOND => s("Envoyer la 2<sup>e</sup> relance"),
		};

	}

	protected static function getRemindAttributes(Pass $ePass, Payment|\selling\Invoice $e): array {

		return ($e instanceof \selling\Invoice) ? \selling\InvoiceUi::getReminderAttributes($e) : [
			'data-ajax' => '/pass/payment:doRemind',
			'post-id' => $e['id'],
			'data-confirm' => self::getRemindConfirm($e->getPendingReminder(), $ePass['customer'], MailUi::getAmount($ePass, $e), $ePass->isPaidOnce() ? NULL : $e['position']),
		];

	}

	/**
	 * La question posée avant une relance, avec la somme que l'e-mail réclame. Elle nomme l'échéance par son rang, sauf en
	 * une fois, où elle est seule, et sur une facture (`\selling\InvoiceUi::getReminderAttributes()`), où plusieurs peuvent
	 * être en retard.
	 */
	public static function getRemindConfirm(string $reminder, \selling\Customer $eCustomer, float $amount, ?int $position = NULL): string {

		$values = [
			'customer' => $eCustomer->getName(),
			'rank' => ($position === NULL) ? NULL : self::getPaymentRank($position),
			'amount' => \util\TextUi::money($amount),
		];

		return match($reminder) {
			\selling\Invoice::REMINDER_FIRST => ($position !== NULL) ?
				s("Envoyer à {customer} une première relance par e-mail pour la {rank} de {amount} ?", $values) :
				s("Envoyer à {customer} une première relance par e-mail pour {amount} ?", $values),
			\selling\Invoice::REMINDER_SECOND => ($position !== NULL) ?
				s("Envoyer à {customer} une deuxième relance par e-mail pour la {rank} de {amount} ?", $values) :
				s("Envoyer à {customer} une deuxième relance par e-mail pour {amount} ?", $values),
		};

	}

	/**
	 * « Noter le règlement ». Facturée, la souscription se règle sur sa facture finale
	 * (`\selling\Sale::acceptUpdatePayment()`) ; celle qui attend sa génération n'en reçoit pas encore, et le bouton reste
	 * éteint (`getSettleRefusal()`). Marqué « Ne sera pas payé », l'abonnement garde le bouton : un règlement noté lève la
	 * marque. Une cagnotte se crédite, et un abonnement qui n'a plus rien à régler n'a pas le bouton : tout montant y
	 * serait refusé (`PaymentLib::getPaidAmountAccepted()`).
	 */
	protected static function getSettle(Pass $ePass): string {

		$eSale = $ePass['sale'];
		$eInvoice = $eSale['invoice'];

		if($ePass['offer']->isWallet()) {
			return '';
		}

		if($ePass->getSettledRemaining() <= 0.0) {
			return '';
		}

		if($eInvoice->empty()) {
			return self::getNoteLink($eSale);
		}

		if($ePass->isInvoiceWaiting()) {
			return $eInvoice->canUpdatePayment() ? '<a class="btn btn-sm btn-outline-primary disabled">'.s("Noter le règlement").'</a>' : '';
		}

		if($eInvoice['invoicing']->empty()) {
			return self::getNoteLink($eInvoice);
		}

		// Une facture électronique porte ses règlements, sauf quand elle ne sera pas payée. Leur remboursement se lit déjà sur
		// la rangée du règlement (`getRecordPayment()`)
		return $ePass->isNeverPaid() ?
			'' :
			\payment\PaymentTransactionUi::getPaymentBox($eInvoice['invoicing'], optimize: TRUE, withNotPaid: ($ePass['finalCovered'] === FALSE), paymentStatus: $ePass['settledStatus'], withOverpaid: FALSE, chooseLabel: s("Noter le règlement"), origin: 'pass', withRefundBadge: FALSE);

	}

	// Pourquoi le bouton de `getSettle()` est éteint, vide quand il est ouvert ou absent
	protected static function getSettleRefusal(Pass $ePass): string {

		if($ePass->isInvoiceWaiting() === FALSE or self::getSettle($ePass) === '') {
			return '';
		}

		return $ePass['eInvoiceFinal']->isGenerationFailed() ?
			'<div class="util-annotation color-danger mt-1">'.s("Création de la facture échouée").'</div>' :
			'<div class="util-annotation mt-1">'.s("Facture en cours de création").'</div>';

	}

	/**
	 * « Noter le règlement » : le panneau de règlement de la pièce, ouvert sur une ligne neuve à Payé (`new`), et qui, rendu
	 * seul par son adresse, mène à la fiche (`origin`). Rien sur une pièce qui ne reçoit pas de règlement.
	 */
	protected static function getNoteLink(\selling\Sale|\selling\Invoice $e): string {

		if(
			$e->canUpdatePayment() === FALSE or
			$e->acceptUpdatePayment() === FALSE
		) {
			return '';
		}

		return '<a href="'.\payment\PaymentTransactionUi::getPrefix($e).':updatePayment?id='.$e['id'].'&new=1&origin=pass" class="btn btn-sm btn-outline-primary">'.s("Noter le règlement").'</a>';

	}

	/**
	 * L'échéancier que lit le client sur la commande de sa souscription, avec son titre : celui de la fiche, sans les gestes
	 * ni les relances de la structure, puis ce qui lui reste à régler. En une fois, la ligne dit déjà ce reste, sauf quand
	 * une partie est réglée. Un membre de la structure ouvre aussi cette commande (`\selling\Sale::canAccess()`) : `$own` dit
	 * que c'est le client qui lit, et la carte est alors la sienne.
	 *
	 * Sans échéancier sur un règlement en une fois marqué « Ne sera pas payé » : l'échéance se lirait en retard, alors que
	 * la structure ne la réclame plus. Le client qui règle par virement lit dessous les coordonnées bancaires quand la
	 * structure les a remplies, et dans tous les cas quand virer sur un carnet qui n'a pas encore d'échéance.
	 */
	public function getCustomerPayments(Pass $ePass, bool $own): string {

		$isPaidOnce = $ePass->isPaidOnce();

		$isTransfer = ($own and $ePass['transferAwaited']);
		$transfer = $isTransfer ? self::getTransferAccount($ePass) : '';

		if(
			$ePass['cPayment']->empty() or
			($isPaidOnce and $ePass->isNeverPaid())
		) {

			if($isTransfer === FALSE) {
				return '';
			}

			$h = '<div class="mb-2">';
				$h .= \main\DesignUi::getTitle('h3', OfferUi::getWayLabel(\payment\MethodLib::TRANSFER));
				$h .= '<p class="mt-1 mb-0">'.self::getWayText(\payment\MethodLib::TRANSFER, $ePass['payments'], encode($ePass['structure']['name']), $ePass['startAt']).'</p>';
				$h .= $transfer;
			$h .= '</div>';

			return $h;

		}

		$h = '<div class="mb-2">';

			$h .= \main\DesignUi::getTitle('h3', self::getPaymentsTitle($ePass));
			$h .= $this->getPaymentsTable($ePass, $own);

			if(
				$ePass['paymentLeft'] > 0.0 and
				($isPaidOnce === FALSE or $ePass['paymentPaid'] > 0.0)
			) {
				$h .= '<p>'.($own ?
					s("Il vous reste {value} à régler.", \util\TextUi::money($ePass['paymentLeft'])) :
					s("Le client doit encore {value}.", \util\TextUi::money($ePass['paymentLeft']))
				).'</p>';
			}

			$h .= $transfer;

		$h .= '</div>';

		return $h;

	}

	/**
	 * Les rangs de l'échéancier sur la commande du client, qui vient lire ce qu'il doit : la colonne dit l'état de chaque
	 * échéance, et le montant de la première non réglée ressort quand elle est à venir. En retard, c'est son état qui
	 * ressort. Une échéance que sa carte débitera le dit à la place de « À venir » et de « À régler », sans la date du débit,
	 * qui est celle de l'échéance sauf pour une carte enregistrée après le débit du matin. Un débit sans réponse se dit au
	 * client à la place de « À régler » et de « En retard ». Une échéance ramenée à rien pendant son débit
	 * (`PaymentLib::fill()`) n'est ni réglée ni à régler : elle ne dit que ce débit.
	 */
	protected function getPaymentsTable(Pass $ePass, bool $own): string {

		$cPaymentDue = $ePass['cPayment']->find(fn(Payment $ePayment) => $ePayment['paid'] === FALSE);
		$ePaymentNext = $cPaymentDue->notEmpty() ? $cPaymentDue->first() : new Payment();

		$h = '<div class="util-table util-table-middle pass-payments">';

			$h .= '<div class="util-table-head">';
				$h .= '<div>'.s("Date").'</div>';
				$h .= '<div class="text-end">'.s("Montant").'</div>';
				$h .= '<div>'.s("État").'</div>';
			$h .= '</div>';

			foreach($ePass['cPayment'] as $ePayment) {

				$amount = \util\TextUi::money($ePayment['amount']);
				$isSettled = $ePayment->isSettled();

				$h .= '<div class="util-table-row'.($isSettled ? ' util-table-row-state util-deck-accent-success' : '').'">';
					$h .= '<div>'.\util\DateUi::numeric($ePayment['dueAt'], \util\DateUi::DATE).'</div>';
					$h .= '<div class="text-end">'.(($ePayment->is($ePaymentNext) and $ePayment['late'] === FALSE) ? '<b>'.$amount.'</b>' : $amount).'</div>';
					$h .= '<div>';
						if($isSettled) {
							$h .= \Asset::icon('check-lg').' '.(($ePayment['paidAt'] === NULL) ? s("Réglée") : s("Réglée le {value}", '<span class="pass-payment-on">'.\util\DateUi::numeric($ePayment['paidAt'], \util\DateUi::DATE).'</span>'));
						} else if($own and $ePayment->isCardUnconfirmed()) {
							$h .= s("Débit à confirmer");
						} else if($own and $ePayment['cardRetained']) {
							$h .= s("Après la confirmation du débit précédent");
						} else if($ePayment['late']) {
							$h .= '<b class="util-text-state util-deck-accent-warning">'.s("En retard").'</b>';
						} else if($ePayment->isCardDebitPlanned()) {
							$h .= $own ? s("Débit prévu sur votre carte") : s("Débit prévu sur la carte du client");
						} else if($ePayment['paid'] === FALSE) {
							$h .= ($ePayment['dueAt'] > \Clock::date()) ? s("À venir") : s("À régler");
						}
						$h .= $this->getPaymentCard($ePass, $ePayment, $own);
					$h .= '</div>';
				$h .= '</div>';

			}

		$h .= '</div>';

		return $h;

	}

	/**
	 * Sur la commande du client, le débit de l'échéance sur sa carte, s'il n'a pas abouti ou n'est pas tranché. Le refus que
	 * le bandeau de la carte dit déjà avec son repli (`SubscribeUi::getCardRefused()`) ne se répète pas sous son échéance,
	 * et un débit sans réponse attend sa confirmation : le vérifier chez le prestataire est le geste de la structure, et le
	 * client (`$own`) est mis en garde contre un second règlement. Sous une échéance ramenée à rien, qu'il n'a plus à
	 * régler, il ne lit que ce débit.
	 */
	protected function getPaymentCard(Pass $ePass, Payment $ePayment, bool $own): string {

		if($ePayment->isSettled()) {
			return '';
		}

		if(
			$ePayment['card'] === Payment::FAILED and
			$ePayment->is($ePass['cardRefused'])
		) {
			return '';
		}

		if($own === FALSE) {
			$unconfirmed = s("Le débit n'est pas encore confirmé.");
		} else if($ePayment['amount'] > 0.0) {
			$unconfirmed = self::getCardUnconfirmed();
		} else {
			$unconfirmed = s("Un débit de votre carte n'est pas encore confirmé.");
		}

		return match($ePayment['card']) {
			Payment::PROCESSING => '<div class="util-annotation">'.s("Débit en cours sur la carte").'</div>',
			Payment::FAILED => $this->getCardFailure($ePass, $ePayment, TRUE),
			Payment::UNKNOWN => '<div class="util-annotation">'.$unconfirmed.'</div>',
			Payment::PAID, NULL => ''
		};

	}

	// Le refus du débit d'une échéance, pour la structure ou, avec `$customer`, pour son client
	protected function getCardFailure(Pass $ePass, Payment $ePayment, bool $customer): string {

		return '<div class="util-annotation">'.match($ePayment['cardFailure']) {
			Payment::UNREACHABLE => $this->getPaymentUnreachable($ePass, $customer),
			Payment::DECLINED, Payment::EXPIRED, Payment::INSUFFICIENT, Payment::AUTHENTICATION, Payment::OTHER => s("Débit refusé, {value}", mb_strtolower(PaymentUi::p('cardFailure')->values[$ePayment['cardFailure']]))
		}.'</div>';

	}

	// Un débit resté sans réponse a pu aboutir : la commande et l'e-mail d'échéance le disent au client
	public static function getCardUnconfirmed(): string {
		return s("Un débit de votre carte n'est pas encore confirmé. Ne réglez pas cette échéance autrement pour le moment.");
	}

	/**
	 * Un débit qui n'a pas joint le prestataire. Quand le prestataire n'autorise pas la structure à encaisser, c'est son
	 * dossier qui bloque le débit, et seule la structure peut le finir : le client n'en lit rien.
	 */
	protected function getPaymentUnreachable(Pass $ePass, bool $customer): string {

		if($ePass['cardChargesPending'] === NULL) {
			return s("Débit non abouti, prestataire de paiement injoignable");
		}

		return $customer ?
			s("Débit non abouti") :
			s("Débit non abouti, {provider} n'autorise pas votre compte à encaisser. Finissez votre dossier chez {provider}.", ['provider' => encode($ePass['cardChargesPending'])]);

	}

	// Le numéro d'une vente ou d'un avoir côté client, dans la pastille de `\selling\SaleUi::link()`, qui ouvre sa commande
	// quand le client la voit, et seulement là
	protected static function getCustomerLink(\selling\Sale $eSale): string {

		if($eSale->acceptAccess() === FALSE) {
			return encode($eSale['document']);
		}

		return '<a href="'.\selling\OrderUi::url($eSale).'" class="btn btn-sm btn-outline-number">'.encode($eSale['document']).'</a>';

	}

	public static function getPrecision(array $parts): string {

		$parts = array_filter($parts, fn(string $part) => $part !== '');

		return ($parts === []) ? '' : '<div class="util-annotation">'.implode(', ', $parts).'</div>';

	}

	public static function getDoneButton(Delivery $eDelivery): string {
		return '<a data-ajax="/pass/delivery:doDone" post-id="'.$eDelivery['id'].'" class="btn btn-sm btn-outline-primary">'.s("Marquer livrée").'</a>';
	}

	/**
	 * Côté client, une livraison annulée reste à son rang, marquée, avec l'avoir qui ne porte qu'elle, celui d'« Annuler une
	 * livraison ». L'avoir d'une résiliation, qui porte toutes les livraisons annulées, est dit à la résiliation
	 * (`PaymentLib::fillCreditNotes()`).
	 */
	protected static function getCanceledDelivery(Delivery $eDelivery): string {

		$badge = '<span class="badge badge-neutral badge-dot">'.s("Annulée").'</span>';
		$creditNote = (
			$eDelivery['creditNote']->notEmpty() and
			$eDelivery['creditNote']['shared'] === FALSE
		) ? self::getCreditNote($eDelivery['creditNote']) : '';

		// L'annulée n'a pas de rang, les autres se comptant sans elle (`DeliveryLib::getByPass()`) : son badge en tient la
		// place, et sa date se lit en retrait
		$value = ($eDelivery['date'] === NULL) ? '' : '<span class="color-muted">'.mb_ucfirst(self::getDate($eDelivery['date'])).'</span>';

		return \main\DesignUi::getRecordItem($badge, $value.$creditNote);

	}

	/**
	 * Côté client, les livraisons qu'une résiliation annule ensemble, en une rangée sur le modèle de « Faites »
	 * (`getDoneDeliveries()`), qui porte l'avoir de la résiliation quand elle en a un (`PassLib::getCanceledWithPass()`).
	 */
	protected static function getCanceledDeliveries(\Collection $cDeliveryShared): string {

		$first = $cDeliveryShared->first()['date'];
		$last = $cDeliveryShared->last()['date'];

		$value = '<span class="color-muted">'.p("{value} livraison", "{value} livraisons", $cDeliveryShared->count()).'</span>';

		if($first !== NULL and $last !== NULL) {
			$dates = ($first === $last) ?
				s("le {value}", self::getDate($first)) :
				s("du {start} au {end}", self::getPeriod($first, $last));
			$value .= '<div class="util-annotation">'.$dates.'</div>';
		}

		$eSaleCreditNote = $cDeliveryShared->first()['creditNote'];

		if($eSaleCreditNote->notEmpty()) {
			$value .= self::getCreditNote($eSaleCreditNote);
		}

		return \main\DesignUi::getRecordItem('<span class="badge badge-neutral badge-dot">'.p("Annulée", "Annulées", $cDeliveryShared->count()).'</span>', $value);

	}

	// Une annulée à son rang, ou la rangée qui réunit celles d'une résiliation à la place de la première
	protected static function getCanceledRow(Delivery $eDelivery, \Collection $cDeliveryShared): string {

		if($cDeliveryShared->offsetExists($eDelivery['id'])) {
			return $cDeliveryShared->first()->is($eDelivery) ? self::getCanceledDeliveries($cDeliveryShared) : '';
		}

		return self::getCanceledDelivery($eDelivery);

	}

	// L'avoir, son montant, et ce que le client s'en est vu rembourser
	protected static function getCreditNote(\selling\Sale $eSaleCreditNote): string {

		$amount = abs($eSaleCreditNote['priceIncludingVat']);

		$h = '<div class="util-annotation">';
			$h .= s("Avoir {number} de {amount}", ['number' => self::getCustomerLink($eSaleCreditNote), 'amount' => \util\TextUi::money($amount)]);
		$h .= '</div>';

		if($eSaleCreditNote['refunded'] >= $amount) {
			$h .= '<div class="util-annotation">'.s("Remboursé").'</div>';
		} else if($eSaleCreditNote['refunded'] > 0.0) {
			$h .= '<div class="util-annotation">'.s("{value} remboursés", \util\TextUi::money($eSaleCreditNote['refunded'])).'</div>';
		}

		return $h;

	}

	// Les livraisons à faire et les annulées dans l'ordre des dates, puis les faites repliées
	protected function getDatesDeliveries(Pass $ePass): string {

		$h = '';

		foreach($ePass['cDelivery'] as $eDelivery) {

			if($eDelivery['status'] === Delivery::DONE) {
				continue;
			}

			if($eDelivery['status'] === Delivery::CANCELED) {
				$h .= self::getCanceledRow($eDelivery, $ePass['cDeliveryCanceledWithPass']);
			} else {
				$h .= \main\DesignUi::getRecordItem(
					self::getRank($eDelivery['rank']),
					mb_ucfirst(self::getDate($eDelivery['date'])).self::getDeliveryPrecision($eDelivery)
				);
			}

		}

		if($ePass['cDeliveryDone']->notEmpty()) {
			$h .= $this->getDoneDeliveries($ePass['cDeliveryDone']);
		}

		return $h;

	}

	// La date que la livraison a quittée et la commande où son client la lit
	protected static function getDeliveryPrecision(Delivery $eDelivery): string {

		return self::getPrecision([
			($eDelivery['dateInitial'] !== NULL and $eDelivery['dateInitial'] !== $eDelivery['date']) ? s("à la place du {value}", self::getDate($eDelivery['dateInitial'])) : '',
			$eDelivery['sale']->empty() ? '' : self::getCustomerLink($eDelivery['sale'])
		]);

	}

	/**
	 * La rangée « Faites », repliée sur le nombre de livraisons faites et leurs dates, qui déplie chacune avec sa commande,
	 * dans le pli d'une rangée de fiche (`util-record-item-fold`).
	 */
	protected function getDoneDeliveries(\Collection $cDeliveryDone): string {

		$first = $cDeliveryDone->first()['date'];
		$last = $cDeliveryDone->last()['date'];

		$dates = ($cDeliveryDone->count() === 1) ?
			s("le {value}", self::getDate($first)) :
			s("du {start} au {end}", self::getPeriod($first, $last));

		$value = p("{value} livraison", "{value} livraisons", $cDeliveryDone->count());
		$value .= '<div class="util-annotation">'.$dates.'</div>';

		$value .= '<div class="util-fold-content">';

			foreach($cDeliveryDone as $eDelivery) {
				$value .= '<div class="mt-1">'.self::getRank($eDelivery['rank']).', '.self::getDate($eDelivery['date']).self::getDeliveryPrecision($eDelivery).'</div>';
			}

		$value .= '</div>';

		return \main\DesignUi::getRecordItem(s("Faites"), $value, fold: TRUE);

	}

	protected function getCountDeliveries(Pass $ePass): string {

		$cDeliveryPlanned = $ePass['cDeliveryPlanned'];
		$eDeliveryNext = $ePass['eDeliveryNext'];

		$delivered = '<span class="badge badge-success badge-dot">'.s("Livrée").'</span>';

		$h = '';

		$rank = 0;

		foreach($ePass['cDeliveryDone'] as $eDelivery) {

			$sale = $eDelivery['sale']->empty() ? '' : ' '.self::getCustomerLink($eDelivery['sale']);

			$h .= \main\DesignUi::getRecordItem(
				self::getRank(++$rank),
				mb_ucfirst(self::getDate($eDelivery['date'])).self::getPrecision([$delivered.$sale])
			);

		}

		// Les livraisons à la demande tiennent en une rangée
		if($cDeliveryPlanned->notEmpty()) {

			// Une livraison remise à livrer garde sa vente, revenue à Confirmé, jusqu'à la prochaine « Marquer livrée ».
			$waiting = ($eDeliveryNext->notEmpty() and $eDeliveryNext['sale']->notEmpty()) ? s("{value} à livrer", self::getCustomerLink($eDeliveryNext['sale'])) : '';

			$h .= \main\DesignUi::getRecordItem(
				s("À livrer"),
				p("{value} livraison", "{value} livraisons", $cDeliveryPlanned->count()).self::getPrecision([$waiting])
			);

		}

		foreach($ePass['cDelivery']->find(fn(Delivery $e) => $e['status'] === Delivery::CANCELED) as $eDelivery) {
			$h .= self::getCanceledRow($eDelivery, $ePass['cDeliveryCanceledWithPass']);
		}

		return $h;

	}

	protected static function getCalendarLegend(array $calendar): string {

		$moved = FALSE;

		foreach($calendar as $sheet) {
			if(in_array('moved', $sheet['days'], TRUE)) {
				$moved = TRUE;
			}
		}

		if($moved === FALSE) {
			return '';
		}

		$h = \main\DesignUi::getLegend([
			\main\DesignUi::getLegendItem(s("Livraison décalée"), \main\DesignUi::getCalendarSheetMark('out')),
			\main\DesignUi::getLegendItem(s("Nouvelle date"), \main\DesignUi::getCalendarSheetMark('postponed')),
		], class: 'mb-1');

		return $h;

	}

	/**
	 * Livrée au neutre comme une date passée, la prochaine pleine, les autres à venir en chiffre seul, une date quittée en
	 * contour comme une absence, la date qui la remplace hachurée. Une livraison en retard est un rappel pour le
	 * producteur : le client la lit comme une livraison prévue.
	 */
	protected static function getCalendarDay(?string $state): ?array {

		return match($state) {
			NULL => NULL,
			'done' => ['state' => 'muted'],
			'next' => ['state' => 'held'],
			'planned', 'late' => ['state' => 'plain'],
			'moved' => ['state' => 'out'],
			'replacement' => ['state' => 'postponed'],
		};

	}

	/**
	 * « Résilier l'abonnement » : la « Dernière livraison prise » d'abord, comme « Dernière distribution prise » d'une
	 * souscription d'AMAP, puis ce que la résiliation ferait après elle, un bloc par livraison proposée dont pass.js
	 * montre celui de la livraison choisie (`PassLib::fillCancel()`), le motif et le bouton.
	 */
	public function cancel(Pass $ePass, \Collection $cMethod, string $origin = ''): \Panel {

		$form = new \util\FormUi();

		$values = [];

		foreach($ePass['cCancelEnd'] as $id => $eDelivery) {
			$values[$id] = ($id === 0) ? s("Aucune livraison") : self::getDeliveryLabel($eDelivery);
		}

		$h = $form->openAjax('/pass/pass:doCancel', ['class' => 'pass-cancel']);

			$h .= $form->hidden('id', $ePass);

			if($origin !== '') {
				$h .= $form->hidden('origin', $origin);
			}

			$h .= $form->group(s("Dernière livraison prise"), $form->select('end', $values, $ePass['cancelEnd'], ['required' => TRUE]), ['data-wrapper' => 'end']);

			foreach($ePass['cCancelEnd'] as $id => $eDelivery) {

				$selected = ($id === $ePass['cancelEnd']);

				$h .= '<div data-end="'.$id.'"'.($selected ? '' : ' class="hide"').'>';
					$h .= $this->getCancelWeigh($ePass, $eDelivery['effects']);
					if(
						$eDelivery['effects']['taken'] === FALSE and
						$ePass['refunded'] > 0.0
					) {
						$h .= $this->getRefundFields($form, $cMethod, $ePass['refunded'], dated: FALSE);
					}
				$h .= '</div>';

			}

			$h .= $form->group(s("Motif"), $form->text('canceledReason', NULL, ['placeholder' => s("Facultatif")]), ['data-wrapper' => 'canceledReason']);

			$h .= $form->group(content: $form->submit(s("Résilier"), ['class' => 'btn btn-danger']));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-pass-cancel',
			title: s("Résilier l'abonnement"),
			subTitle: encode($ePass['customer']->getName()),
			body: $h
		);

	}

	// « 3e livraison, jeudi 26 novembre », ou le rang seul d'une livraison sans date d'un nombre de livraisons
	public static function getDeliveryLabel(Delivery $eDelivery): string {

		return ($eDelivery['date'] === NULL) ?
			self::getRank($eDelivery['rank']) :
			self::getRank($eDelivery['rank']).', '.self::getDate($eDelivery['date']);

	}

	protected function getCancelWeigh(Pass $ePass, array $effects): string {

		$consequences = [];

		$cDeliveryCanceled = $effects['cDeliveryCanceled'];

		$numbers = array_values($cDeliveryCanceled->getColumn('rank'));
		$ranks = array_map(fn(int $rank) => ($rank === 1) ? s("1re") : s("{value}e", $rank), $numbers);
		$following = ($numbers === range($numbers[0], $numbers[0] + count($numbers) - 1));

		if($cDeliveryCanceled->count() === $ePass['planned'] + $ePass['done']) {
			$canceled = p("<b>La livraison</b> ne sera pas faite.", "<b>Les {value} livraisons</b> ne seront pas faites.", count($ranks));
		} else if(count($ranks) === 1) {
			$canceled = s("<b>La {value} livraison</b> ne sera pas faite.", $ranks[0]);
		} else if($following and count($ranks) > 3) {
			$canceled = s("<b>Les {first} à {last} livraisons</b> ne seront pas faites.", ['first' => $ranks[0], 'last' => $ranks[count($ranks) - 1]]);
		} else {
			$last = array_pop($ranks);
			$canceled = s("<b>Les {list} et {last} livraisons</b> ne seront pas faites.", ['list' => implode(', ', $ranks), 'last' => $last]);
		}

		$consequences[] = ['icon' => 'calendar-x', 'text' => $canceled];

		// La finale porte tout l'abonnement, et l'avoir qui la suit en déduit les livraisons annulées (`PassLib::cancel()`)
		if($effects['final'] > 0.0) {
			$consequences[] = ['icon' => 'receipt', 'text' => s("<b>Une facture de {value}</b>, le prix de l'abonnement, est émise aujourd'hui.", \util\TextUi::money($effects['final']))];
		}

		if($effects['taken'] === FALSE) {
			foreach($ePass['cInvoiceRefunded'] as $eInvoice) {
				$consequences[] = ['icon' => 'dash-circle', 'text' => self::getDepositCreditNote($eInvoice)];
			}
		}

		if($effects['credit'] > 0.0) {
			$consequences[] = ['icon' => 'dash-circle', 'text' => p(
				"<b>Un avoir de {amount}</b>, le prix de cette livraison, est créé.",
				"<b>Un avoir de {amount}</b>, le prix de ces livraisons, est créé.",
				$cDeliveryCanceled->count(),
				['amount' => \util\TextUi::money($effects['credit'])]
			)];
		}

		if($effects['overpaid'] > 0.0) {
			$consequences[] = ['icon' => 'cash-coin', 'text' => self::getCancelOverpaid($effects['overpaid'])];
		} else if(
			$effects['taken'] === FALSE and
			$ePass['refunded'] > 0.0
		) {
			$consequences[] = ['icon' => 'cash-coin', 'text' => s("<b>{value} reçus</b> sont à rendre au client, et leur remboursement est noté aujourd'hui.", \util\TextUi::money($ePass['refunded']))];
		} else if(
			$effects['remaining'] > 0.0 and
			$ePass->isNeverPaid() === FALSE
		) {
			$consequences[] = ['icon' => 'cash-coin', 'text' => s("Le client doit encore <b>{value}</b>.", \util\TextUi::money($effects['remaining']))];
		}

		// Marqué « Ne sera pas payé », l'abonnement n'est plus débité, même au prochain crédit (`\payment\WalletLib::debitSale()`)
		if(
			$ePass['offer']->isWallet() and
			$ePass->isNeverPaid() === FALSE
		) {

			if($effects['walletRefunded'] > 0.0) {
				$consequences[] = ['icon' => 'piggy-bank', 'text' => s("<b>{value}</b> déjà débités pour des livraisons qui ne sont plus marquées livrées sont recrédités sur la cagnotte du client.", \util\TextUi::money($effects['walletRefunded']))];
			}

			if($effects['walletDue'] > 0.0) {
				$consequences[] = ['icon' => 'wallet', 'text' => s("Au prochain crédit de la cagnotte du client, {amount} seront débités pour les livraisons déjà faites. Le client ne paie plus rien ensuite.", ['amount' => '<b>'.\util\TextUi::money($effects['walletDue']).'</b>'])];
			} else if($ePass['done'] > 0) {
				$consequences[] = ['icon' => 'wallet', 'text' => s("La cagnotte du client a déjà réglé les livraisons faites. Le client ne paie plus rien ensuite.")];
			}

		}

		$cPaymentRemoved = $effects['cPaymentRemoved'];

		// L'avoir, et ce que le client doit encore, disent déjà ce que deviennent ses échéances
		if(
			$effects['credit'] === 0.0 and
			$effects['paymentsReduced'] === FALSE and
			$cPaymentRemoved->notEmpty()
		) {
			$consequences[] = ['icon' => 'bell-slash', 'text' => p(
				"<b>{value} échéance</b> pas encore payée, {amount}, n'est plus demandée.",
				"<b>Les {value} échéances</b> pas encore payées, {amount}, ne sont plus demandées.",
				$cPaymentRemoved->count(),
				['amount' => \util\TextUi::money($effects['paymentsRemoved'])]
			)];
		}

		foreach($cDeliveryCanceled as $eDelivery) {
			if($eDelivery['sale']->notEmpty()) {
				$prepared = ($eDelivery['date'] === NULL) ?
					s("La vente {sale}, déjà préparée pour la {rank}, est annulée.", ['sale' => \selling\SaleUi::link($eDelivery['sale']), 'rank' => self::getRank($eDelivery['rank'])]) :
					s("La vente {sale}, déjà préparée pour la livraison du {date}, est annulée.", ['sale' => \selling\SaleUi::link($eDelivery['sale']), 'date' => self::getDate($eDelivery['date'])]);
				$consequences[] = ['icon' => 'x-circle', 'text' => $prepared];
			}
		}

		// Sans livraison prise, rien de réglé ni d'entré en comptabilité, ou réglé par la cagnotte (`PassLib::cancel()`)
		if(
			$effects['taken'] === FALSE and
			$ePass['saleKept'] === FALSE
		) {
			$consequences[] = ['icon' => 'x-circle', 'text' => self::getCancelSale()];
		}

		$rest = [];

		if($ePass['done'] > 0) {
			$rest[] = self::getCancelDone($ePass['done']);
		}

		if($effects['kept'] > 0) {
			$rest[] = p("La livraison prise d'ici là reste à faire.", "Les {value} livraisons prises d'ici là restent à faire.", $effects['kept']);
		}

		$title = ($effects['kept'] > 0) ?
			p("L'abonnement prendra fin après la livraison prise", "L'abonnement prendra fin après les livraisons prises", $effects['kept']) :
			s("L'abonnement prendra fin aujourd'hui");

		return \main\DesignUi::getWeigh('info', 'slash-circle', $title, NULL, $consequences, $rest, NULL);

	}

	// Ce que « Résilier » et « Annuler une livraison » disent tous deux : le trop-perçu, que « Noter le remboursement » rend
	public static function getCancelOverpaid(float $overpaid): string {
		return s("<b>{value} réglés en trop</b> sont à rembourser au client.", \util\TextUi::money($overpaid));
	}

	// La vente de souscription, que la dernière livraison annulée en cagnotte annule aussi (`DeliveryLib::cancel()`)
	public static function getCancelSale(): string {
		return s("La vente de l'abonnement est annulée.");
	}

	public static function getCancelDone(int $done): string {
		return p("La livraison faite ne change pas.", "Les {value} livraisons faites ne changent pas.", $done);
	}

	// L'avoir qui rend une facture d'acompte, que crée une résiliation sans livraison prise
	protected static function getDepositCreditNote(\selling\Invoice $eInvoice): string {

		return s("<b>Un avoir de {amount}</b> corrige la facture d'acompte {number}.", [
			'amount' => \util\TextUi::money($eInvoice['priceIncludingVat']),
			'number' => encode($eInvoice['number']),
		]);

	}

	// « Noter le remboursement » du trop-perçu, abonnement résilié ou en cours, d'un montant relu par le serveur et refusé
	// s'il n'est plus celui-ci (`PassLib::refundOverpaid()`)
	public function refund(Pass $ePass, \Collection $cMethod, \payment\Method $eMethodProposed, string $origin = ''): \Panel {

		$form = new \util\FormUi();

		$h = $form->openAjax('/pass/pass:doRefund');

			$h .= $form->hidden('id', $ePass);

			if($origin !== '') {
				$h .= $form->hidden('origin', $origin);
			}

			$h .= $form->group(s("Montant"), \util\TextUi::money($ePass['overpaid']).self::getLostToNote($ePass));

			$h .= $this->getRefundFields($form, $cMethod, $ePass['overpaid'], dated: TRUE, eMethodProposed: $eMethodProposed);

			$h .= $form->group(content: $form->submit(s("Noter le remboursement")));

		$h .= $form->close();

		return new \Panel(
			id: 'panel-pass-refund',
			title: s("Noter le remboursement"),
			subTitle: encode($ePass['customer']->getName()),
			body: $h
		);

	}

	/**
	 * Le mode du remboursement, et sa date quand elle se choisit : celui d'une résiliation est noté le jour même.
	 * Le montant annoncé part en centimes avec eux, et le geste le refuse s'il a changé (`PassLib::isRefundChanged()`).
	 * `$eMethodProposed`, vide quand rien ne le désigne, est choisi à l'ouverture et se change.
	 */
	protected function getRefundFields(\util\FormUi $form, \Collection $cMethod, float $amount, bool $dated, \payment\Method $eMethodProposed = new \payment\Method()): string {

		$methods = [];

		foreach($cMethod as $eMethod) {
			$methods[$eMethod['id']] = $eMethod['name'];
		}

		$h = $form->hidden('amount', (int)round($amount * 100));

		$h .= $form->group(
			s("Remboursé par"),
			$form->select('method', $methods, $eMethodProposed, ['placeholder' => '']),
			['data-wrapper' => 'method']
		);

		if($dated) {
			$h .= $form->group(
				s("Date du remboursement"),
				$form->date('paidAt', \Clock::date(), ['max' => \Clock::date()]),
				['data-wrapper' => 'paidAt']
			);
		}

		return $h;

	}

	// La recherche des clients d'un panneau d'ajout : ceux qui peuvent s'abonner (`Pass::acceptCustomer()`). L'étape `private`
	// de la souscription refuse encore un point de vente saisi par un autre chemin
	public static function getCustomerQuery(Pass $e): array {

		$e->expects(['structure']);

		return [
			'structure' => $e['structure']['id'],
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'new' => TRUE,
			'origin' => 'field'
		];

	}

	public static function p(string $property): \PropertyDescriber {

		$d = Pass::model()->describer($property, [
			'customer' => s("Client"),
			'customers' => s("Clients"),
			'startAt' => s("Première livraison"),
			'price' => s("Prix"),
			'canceledReason' => s("Motif"),
		]);

		switch($property) {

			case 'status' :
				$d->values = [
					Pass::ACTIVE => s("En cours"),
					Pass::CLOSED => s("Terminé"),
					Pass::CANCELED => s("Résilié"),
				];
				break;

			case 'customer' :
				$d->placeholder = s("Tapez le nom d'un client particulier");
				new \selling\CustomerUi()->query($d);
				// Le rang « Ajouter un nouveau client » ouvre le panneau du client, qui crée un particulier et le pose dans ce champ
				$d->autocompleteBody = fn(\util\FormUi $form, Pass $e) => PassUi::getCustomerQuery($e);
				break;

			case 'customers' :
				$d->placeholder = s("Tapez le nom d'un client particulier");
				new \selling\CustomerUi()->query($d, multiple: TRUE);
				$d->autocompleteDefault = fn(Pass $e) => $e['cCustomer'];
				// Le même rang, qui ajoute le client créé à la liste
				$d->autocompleteBody = fn(\util\FormUi $form, Pass $e) => PassUi::getCustomerQuery($e);
				break;

		}

		return $d;

	}

}
?>
