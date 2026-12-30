<?php
namespace payment;

class PaymentPageLib {

	public static function updatePayment(): \Closure {

		return function($data) {

			$data->e['paymentState'] = PaymentTransactionLib::getState($data->e);
			$data->e['owedShown'] = NULL;
			$data->e['refundLeftShown'] = PaymentPageLib::getRefundLeft($data->e);

			// Par-dessus la fiche d'un abonnement, le panneau ne poste pas d'origine : la fiche se recharge avec son adresse, qui
			// porte la vue et la recherche où son retour ramène. Rendu seul, il poste celle de l'adresse, pour mener à la fiche
			$data->e['origin'] = (\Route::getRequestedWith() === 'ajax') ? '' : GET('origin');

			// Par-dessus une fenêtre de l'import en comptabilité, il poste la sienne, pour y rendre la main
			if(GET('origin') === 'import') {
				$data->e['origin'] = 'import';
			}

			if(Payment::acceptRefundPanel($data->e) === FALSE) {
				throw new \FailAction('payment\Payment::passNothingOwed', [($data->e instanceof \invoicing\Invoicing) ? $data->e['invoice'] : $data->e]);
			}

			if($data->e instanceof \invoicing\Invoicing) {

				$eStructure = $data->eStructure;

				if($data->e['invoice']->notEmpty()) {
					$eCustomer = $data->e['invoice']['customer'];
					$data->cInvoiceDeposit = \selling\InvoiceLib::getDepositsByInvoice($data->e['invoice']);
					$data->e['owedShown'] = PaymentPageLib::getOwedDeducted($data->e['invoice']);
				} else {
					$data->cInvoiceDeposit = new \Collection();
					$cCustomer = \thirdParty\ThirdPartyLib::getCustomersByThirdParty($data->e['buyer']);
					if($cCustomer->notEmpty()) {
						$eCustomer = $cCustomer->first();
					} else {
						$eCustomer = new \selling\Customer();
					}
				}

			} else if($data->e instanceof \selling\Invoice) {

				if(TerminalLib::isSentByElement($data->e)) {
					throw new \FailAction('selling\Invoice::readerCheckoutSent', [$data->e]);
				}

				$eStructure = $data->e['structure'];
				$eCustomer = $data->e['customer'];

				$data->cInvoiceDeposit = \selling\InvoiceLib::getDepositsByInvoice($data->e);
				PaymentPageLib::fillFinalShown($data->e);

				// Les ventes d'où se crée l'avoir d'un remboursement ou d'une contestation perdue. En entier, comme sur la fiche de la
				// facture : leur garde (`Sale::assertCreditNote()`) gagne des colonnes, qu'une liste écrite ici ne suivrait pas
				$isCreditNoteOwed = (array_filter(array_column(OnlineRefundLib::getOwedByElement($data->e), 'owed')) !== []);
				$data->e['cSale'] = $isCreditNoteOwed ? \selling\SaleLib::getByIds($data->e['sales'], sort: ['deliveredAt' => SORT_ASC]) : new \Collection();

				// La finale d'une souscription, qu'une résiliation émet, se règle depuis la fiche de l'abonnement au montant de
				// l'échéance due (`\pass\PassUi::getSettle()`), et non au net de la facture, dont l'avoir déduit une part.
				// Sans les marches de la vente : elles cumulent ses règlements, quand le panneau ne liste que ceux de la facture
				$eSaleInvoiced = (count($data->e['sales']) === 1) ? \selling\SaleLib::getById(first($data->e['sales'])) : new \selling\Sale();

				$ePassPayment = $eSaleInvoiced->empty() ? new \pass\Payment() : \pass\PaymentLib::getNextPayment($eSaleInvoiced);

				$data->paymentNext = $ePassPayment->empty() ? NULL : $ePassPayment['amountLeft'];
				// Toutes les échéances réglées, le reste de la facture est la part que l'avoir a déduite : aucune ligne à noter
				$data->paymentNew = (
					GET('new', 'bool') and
					($eSaleInvoiced->notEmpty() and $eSaleInvoiced->hasPass() and $data->paymentNext === NULL) === FALSE
				);
				$data->ePassPayment = $data->paymentNew ? $ePassPayment : new \pass\Payment();

			} else if($data->e instanceof \selling\Sale) {

				if(TerminalLib::isSentByElement($data->e)) {
					throw new \FailAction('selling\Sale::readerCheckoutSent', [$data->e]);
				}

				$eStructure = $data->e['structure'];
				$eCustomer = $data->e['customer'];

				$ePassPayment = \pass\PaymentLib::getNextPayment($data->e);

				$data->paymentNext = $ePassPayment->empty() ? NULL : $ePassPayment['amountLeft'];
				$data->paymentSteps = \pass\PaymentLib::getSteps($data->e);
				PaymentPageLib::fillFinalShown($data->e);

				// « Noter le règlement » de la fiche d'un abonnement ouvre le panneau sur une ligne neuve à Payé, au nom de
				// l'échéance qu'il note
				$data->paymentNew = GET('new', 'bool');
				$data->ePassPayment = $data->paymentNew ? $ePassPayment : new \pass\Payment();

				// Seule une AMAP vend des cotisations : une ferme n'a pas à interroger les adhésions.
				if($eStructure->isAmap()) {
					\amap\MembershipLib::fillBySales(new \Collection([$data->e['id'] => $data->e]));
				} else {
					$data->e['isAmapMembership'] = FALSE;
				}

				// Les acomptes sont intégrés à la liste des paiements
				$cInvoiceDeposit = $data->e['cPayment']
					->find(fn($ePayment) => $ePayment['invoiceProfile'] === Payment::DEPOSIT)
					->getColumnCollection('invoice');

				if($cInvoiceDeposit->notEmpty()) {

					\selling\Invoice::model()
						->select(\selling\InvoiceElement::getSelection())
						->get($cInvoiceDeposit);

				}

				$data->cInvoiceDeposit = new \Collection();

			}

			$data->e['cPaymentMethod'] = \payment\MethodLib::getForManualPayment($eStructure, $eCustomer);

			$hasWallet = $data->e['cPaymentMethod']->contains(fn(Method $eMethod) => $eMethod['fqn'] === MethodLib::WALLET);

			if(
				$hasWallet and
				\pass\PaymentLib::acceptWallet(PaymentTransactionLib::getPassSale($data->e)) === FALSE
			) {
				$data->e['cPaymentMethod'] = $data->e['cPaymentMethod']->find(fn(Method $eMethod) => $eMethod['fqn'] !== MethodLib::WALLET);
			}

			if($data->e instanceof \selling\Sale) {

				$methodsContract = \amap\SaleLib::getPaymentMethodsAccepted($data->e);

				if($methodsContract !== NULL) {
					$data->e['cPaymentMethod'] = $data->e['cPaymentMethod']->find(fn(Method $eMethod) => in_array($eMethod['id'], $methodsContract, TRUE));
				}

			}

			// Un règlement saisi d'avance se date du jour de sa saisie, `Payment::paidAt.future`
			// refusant une date à venir.
			$referenceDate = $data->e->getReferenceDate();
			$data->e['paidAtDefault'] = ($referenceDate === NULL) ? NULL : min($referenceDate, \Clock::date());
			$data->e['cLink'] = \payment\LinkLib::getByElement($data->e);

			if(
				$eStructure->hasAccounting() and
				($data->e instanceof \invoicing\Invoicing or $data->e instanceof \selling\Invoice)
			) {
				\structure\StructureLib::connectDatabase($eStructure);
				$data->e['nSuggestion'] = \preaccounting\SuggestionLib::countWaitingByElement($data->e);
			} else {
				$data->e['nSuggestion'] = 0;
			}

			throw new \ViewAction($data);

		};

	}

	/**
	 * Ce que le panneau de règlement dit de la finale d'un abonnement que ses avoirs rectifient, à la place du net de la
	 * facture, qui ne les compte pas : ce qui la solde (`settledShown`), son trop-perçu et ce que les avoirs déduisent
	 * (`overpaidShown`, `deductedShown`), ou son reste (`owedShown`), sous les mêmes noms que la page de la facture
	 * (`\selling\InvoiceLib::fillPaymentStatusShown()`). Celle qui ne sera pas payée y garde son reste, que sa page tait : le
	 * panneau revient sur ce choix. Toute autre facture n'en a aucun, et ses règlements visent son net.
	 *
	 * La vente d'un abonnement pas encore facturé qu'un avoir corrige se lit de même, son prix ne comptant pas l'avoir. Toute
	 * autre vente ne coûte aucune lecture.
	 */
	public static function fillFinalShown(\selling\Sale|\selling\Invoice $e): void {

		if(
			$e instanceof \selling\Sale and
			$e->isPassSubscription() === FALSE
		) {
			return;
		}

		['settled' => $settled, 'overpaid' => $overpaid, 'owed' => $owed] = ($e instanceof \selling\Sale) ?
			\pass\PaymentLib::getCoverageBySale($e) :
			\selling\InvoiceLib::getFinalsShown(new \Collection([$e['id'] => $e]));

		$overpaidFinal = $overpaid[$e['id']] ?? NULL;
		$owedFinal = $owed[$e['id']] ?? NULL;

		$e['settledShown'] = $settled[$e['id']] ?? NULL;
		$e['overpaidShown'] = $overpaidFinal['overpaid'] ?? NULL;
		$e['deductedShown'] = (($overpaidFinal['deducted'] ?? 0.0) > 0.0) ? $overpaidFinal : NULL;
		$e['owedShown'] = (($owedFinal['deducted'] ?? 0.0) > 0.0) ? $owedFinal : NULL;

	}

	/**
	 * Ce qui reste à rendre au client sur l'avoir d'une livraison d'abonnement (`\pass\PaymentLib::getCreditNotesParts()`), que
	 * la pièce soit sa vente, sa facture ou sa facture électronique : le panneau vise ce reste, comme « Payé », et non le
	 * montant de l'avoir, dont une part est déduite de ce que doit l'abonnement. 0 quand il est déduit en entier ou déjà
	 * rendu, `NULL` pour toute autre pièce, qui ne coûte aucune lecture si elle n'est pas un avoir.
	 */
	public static function getRefundLeft(\selling\Sale|\selling\Invoice|\invoicing\Invoicing $e): ?float {

		$isCreditNote = (
			($e instanceof \selling\Sale and $e->isPassCreditNote()) or
			($e instanceof \selling\Invoice and $e->isCreditNote()) or
			($e instanceof \invoicing\Invoicing and $e['invoice']->notEmpty() and $e['invoice']->isCreditNote())
		);

		if($isCreditNote === FALSE) {
			return NULL;
		}

		$eSale = PaymentTransactionLib::getPassSale($e);

		if($eSale->empty() or $eSale->isPassCreditNote() === FALSE) {
			return NULL;
		}

		return \pass\PaymentLib::getCreditNotesParts(new \Collection([$eSale]))[$eSale['id']]['refund'] ?? 0.0;

	}

	/**
	 * Ce que doit encore la finale d'un abonnement dont un avoir déduit une part (`\selling\InvoiceLib::getOwed()`) : le
	 * panneau de sa facture électronique vise ce reste, comme le sien (`fillFinalShown()`), que son net ne dit pas. `NULL`
	 * pour toute autre facture, dont les règlements visent le net.
	 */
	public static function getOwedDeducted(\selling\Invoice $eInvoice): ?array {

		$owed = \selling\InvoiceLib::getOwed($eInvoice);

		return ($owed !== NULL and $owed['deducted'] > 0.0) ? $owed : NULL;

	}

	/**
	 * Le panneau qui crédite une cagnotte par un règlement lit les moyens de paiement de la structure. Celui d'un
	 * encaissement lit aussi ce qu'il lui faut pour envoyer le montant au TPE et suivre l'envoi
	 * (`TerminalLib::applyToWallet()`), dont celui du geste qui vient d'avoir lieu (`$eElementCheckout`).
	 */
	public static function prepareWalletPayment(Wallet $eWallet, \Element $eElementCheckout = new \AnonymousElement()): void {

		$eWallet['payment'] = new Payment([
			'source' => Payment::WALLET,
			'wallet' => $eWallet,
			'customer' => $eWallet['customer'],
			'status' => Payment::PAID,
			'paidAt' => \Clock::date(),
			'method' => new Method(),
			'cMethod' => MethodLib::getForWallet($eWallet['structure'])
		]);

		if($eWallet['source'] === Wallet::IN_PAYMENT) {
			TerminalLib::applyToWallet($eWallet, $eElementCheckout);
		}

	}

	/**
	 * Le même geste sert la vente, la facture client et la facture reçue. `$after` reçoit les
	 * règlements écrits avant que l'action ne rende la main, pour ce que seul l'un de ces trois
	 * documents a à en faire.
	 *
	 * Une carte SumUp déclarée payée qui trouve plusieurs transactions SumUp libres rend sur sa ligne le choix entre
	 * elles (`transactions`), et l'utilisateur enregistre de nouveau.
	 *
	 * Le formulaire n'envoie rien au TPE : la fiche de la vente ou de la facture l'encaisse par son panneau
	 * (`\sumup\ReaderCheckoutUi::getPanel()`).
	 */
	public static function doUpdatePaymentCollection(?\Closure $after = NULL): \Closure {

		return function($data) use($after) {

			// Le formulaire ne s'ouvre pas pendant un envoi (`updatePayment()`), qu'un écran resté ouvert ne contourne pas
			if(
				$data->e instanceof \invoicing\Invoicing === FALSE and
				TerminalLib::isSentByElement($data->e)
			) {
				throw new \FailAction($data->e->getModule().'::readerCheckoutSent', [$data->e]);
			}

			if($data->e instanceof \invoicing\Invoicing === FALSE) {
				PaymentPageLib::validateState($data->e, 'acceptUpdatePayment', 'acceptUpdatePaymentOrCorrect');
			}

			// Celle que le panneau a prise à son ouverture : un règlement ajouté depuis par une autre personne n'y figure pas, et
			// s'effacerait. À défaut, lue avant `prepare()`, comme par l'API, pour le second de deux enregistrements simultanés
			$state = POST('paymentState', '?string') ?? PaymentTransactionLib::getState($data->e);

			$fw = new \FailWatch();

			$cPayment = \payment\PaymentTransactionLib::prepare($data->e, $_POST, 'form');

			$fw->validate(onKo: fn() => PaymentPageLib::respondTransactions($data, $cPayment, $fw));

			\payment\PaymentTransactionLib::replaceCollection($data->e, $cPayment, ['externalId'], $state);

			$fw->validate();

			// La facture reçue n'a pas de lien de paiement
			if($data->e instanceof \invoicing\Invoicing === FALSE) {
				LinkLib::deleteOverpaidByElement($data->e);
			}

			if($after !== NULL) {
				$after($data, $cPayment);
			}

			[$package, $element] = explode('\\', $data->e->getModule());

			// Ouvert depuis une fenêtre de l'import en comptabilité, le panneau y rend la main
			if(POST('origin') === 'import') {
				throw new \BackAction($package, $element.'::updatedPayment');
			}

			// Rendu seul (adresse directe, F5) à l'adresse d'un geste de la fiche (`origin`, `updatePayment()`), le panneau mène à la
			// fiche de l'abonnement, que le règlement soit noté sur la vente ou sur sa facture : il se rechargerait comme une
			// couche (`ajax.js`, `ajaxReload`) et ouvrirait une ligne de plus, vide, sous le règlement qui vient d'être noté
			if(
				$data->e instanceof \invoicing\Invoicing === FALSE and
				POST('origin') === 'pass'
			) {

				$ePass = PaymentPageLib::getPass($data->e);

				if($ePass->notEmpty()) {
					throw new \RedirectAction(\pass\PassUi::url($ePass).'?success='.$package.'\\'.$element.'::updatedPayment', httpStatus: 'HTTP/1.1 302 Found');
				}

			}

			throw new \ReloadAction($package, $element.'::updatedPayment');

		};

	}

	/**
	 * L'abonnement dont la fiche a ouvert un panneau de règlement de la vente ou de la facture (`origin`), et où ce panneau
	 * ramène. Vide quand la pièce n'a pas de fiche à ouvrir, une vente ordinaire, une facture de plusieurs ventes ou une
	 * structure fermée aux abonnements : l'appelant garde alors la page de la pièce.
	 */
	public static function getPass(\selling\Sale|\selling\Invoice $e): \pass\Pass {

		if(
			\pass\PassSetting::isActive($e['structure']) === FALSE or
			$e['structure']->canSelling() === FALSE
		) {
			return new \pass\Pass();
		}

		return \pass\PassLib::getBySale(PaymentTransactionLib::getSaleSettled($e));

	}

	/**
	 * Les lignes qui ont trouvé plusieurs transactions SumUp libres reçoivent leur choix, avec le message de chacune.
	 * Les autres refus passent par la chaîne d'erreur.
	 */
	public static function respondTransactions(\stdClass $data, \Collection $cPayment, \FailWatch $fw): void {

		$data->cPayment = $cPayment->find(fn(Payment $ePayment) => $ePayment['transactions'] !== []);

		if($data->cPayment->empty()) {
			return;
		}

		$data->fw = $fw;

		throw new \ViewAction($data, 'payment/payment:transactions');

	}

	public static function updateOverpaid(): \Closure {

		return function($data) {

			$data->e['overpaid'] = $data->e->getOverpaid();
			$data->e['tipByVat'] = OverpaidLib::getTipByVat($data->e, $data->e['overpaid']);
			$data->e['overpaidGap'] = OverpaidLib::acceptGap($data->e);
			$data->e['overpaidGapAccount'] = $data->e['overpaidGap'] ? OverpaidLib::getGapAccountNumber($data->e['overpaid']) : NULL;
			// Sans comptabilité, l'écart grisé mène à son activation quand l'offre Gestion la permet déjà
			// (`Structure::acceptSoftware()`, comme les justificatifs), sinon aux offres
			$data->e['overpaidAccountingSubscribed'] = (
				$data->e['overpaidGap'] === FALSE and
				$data->e['structure']->acceptSoftware(\structure\Structure::SOFTWARE_MANAGEMENT)
			);
			// Ce que le panneau montre ; le choix rejuge la cagnotte sous le verrou de la fiche (`OverpaidLib::update()`)
			$data->e['walletEnabled'] = (
				$data->e['customer']->notEmpty() and
				\selling\CustomerLib::getById($data->e['customer']['id'])->acceptWallet()
			);

			throw new \ViewAction($data);

		};

	}

	public static function doUpdateOverpaid(): \Closure {

		return function($data) {

			$fw = new \FailWatch();

			$data->e->build(['overpaidAllocation'], $_POST);

			$fw->validate();

			OverpaidLib::update($data->e, $data->e['overpaidAllocation']);

			$fw->validate();

			throw new \ReloadAction('selling', ($data->e instanceof \selling\Sale) ? 'Sale::updatedOverpaid' : 'Invoice::updatedOverpaid');

		};

	}

	public static function doUpdateNeverPaid(): \Closure {

		return function($data) {

			PaymentPageLib::validateState($data->e, 'acceptNeverPaid');

			$fw = new \FailWatch();

			\payment\PaymentTransactionLib::updateNeverPaid($data->e, checkReplace: TRUE);

			$fw->validate();

			throw new \ReloadAction();

		};

	}

	/**
	 * Un écran resté ouvert sur une vente ou une facture qui n'admet plus le geste reçoit une alerte qui dit de recharger, là où
	 * une garde de la route rendrait une page introuvable. Le Lib rejuge ensuite l'état sous verrou.
	 *
	 * @param string $acceptSettled La garde d'une facture que la finale soldée d'un abonnement ne passe pas, sauf pour y
	 * corriger un règlement (`\selling\Invoice::acceptUpdatePaymentOrCorrect()`).
	 */
	public static function validateState(\selling\Sale|\selling\Invoice $e, string $accept, string $acceptSettled = 'acceptUpdatePaymentUnsettled'): void {

		$onFail = fn() => throw new \FailAction('payment\Payment::concurrent');

		$e->validate($accept, onFail: $onFail);

		if($e instanceof \selling\Invoice) {
			$e->validate($acceptSettled, onFail: $onFail);
		}

	}

	public static function doDeletePaymentCollection(): \Closure {

		return function($data) {

			PaymentPageLib::validateState($data->e, 'acceptReplacePayment');

			$fw = new \FailWatch();

			\payment\PaymentTransactionLib::deleteAll($data->e, checkReplace: TRUE);

			$fw->validate();

			throw new \ReloadLayerAction();

		};

	}

	public static function doUpdatePaymentNotPaidCollection(): \Closure {

		return function($data) {

			$data->c->validate('canUpdatePayment', 'acceptUpdatePayment');

			self::fillFinals($data->c);

			$eMethod = \payment\MethodLib::getById(POST('paymentMethod'));

			if($eMethod->notEmpty()) {
				$eMethod
					->validateProperty('structure', $data->eStructure)
					->validate('canUse', 'acceptManualUpdate');

				// Le menu liste tous les modes de la structure : un seul client à qui celui-ci n'est pas ouvert, et rien n'est écrit
				if($data->c->contains(fn($e) => $eMethod->acceptCustomerType($e['customer']) === FALSE)) {
					throw new \FailAction('payment\Payment::method.customerTypeBatch', [$eMethod]);
				}

			}

			// Une vente de distribution ne prend qu'un moyen de ses contrats, comme dans son panneau de règlement
			$methodsContract = ($eMethod->notEmpty() and $data->c->first() instanceof \selling\Sale) ?
				\amap\SaleLib::getPaymentMethodsAcceptedBySales($data->c) :
				[];

			$fw = new \FailWatch();

			foreach($data->c as $e) {

				if(
					isset($methodsContract[$e['id']]) and
					in_array($eMethod['id'], $methodsContract[$e['id']]) === FALSE
				) {
					Payment::fail('method.contract', [$e], wrapper: 'ids');
					continue;
				}

				// Le mode attendu suffirait à « Payé » pour noter tout l'abonnement, livraisons à faire comprises. La liste des ventes
				// ne propose pas le geste (`\selling\SaleUi::getBatchList()`)
				if(self::acceptManualPayment($e) === FALSE) {
					Payment::fail('method.passWallet', [$e], wrapper: 'ids');
					continue;
				}

				// Une finale soldée ou à trop-perçu n'attend plus de règlement : le moyen attendu n'y changerait rien. La liste des
				// factures ne propose pas le geste (`\selling\InvoiceUi::getListBatch()`), la préparation de la comptabilité permet
				// de tout cocher. Celle qui ne sera pas payée le reçoit encore, et revient sur ce choix. Une vente se lit de même
				if($e['finalCovered'] and $e['paymentStatus'] !== \selling\Invoice::NEVER_PAID) {
					Payment::fail('passNothingOwed', [$e], wrapper: 'ids');
					continue;
				}

				// La préparation de la comptabilité propose tous les modes de la structure, quand le panneau retire la cagnotte à un
				// abonnement que son offre ne fait pas régler par elle (`updatePayment()`)
				if(
					$eMethod->notEmpty() and
					$eMethod['fqn'] === MethodLib::WALLET and
					\pass\PaymentLib::acceptWallet(PaymentTransactionLib::getPassSale($e)) === FALSE
				) {
					Payment::fail('method.passOrdinary', [$e], wrapper: 'ids');
					continue;
				}

				// Le menu propose la cagnotte dès que la structure l'utilise, et tous ses clients n'en ont pas
				if(
					$eMethod->notEmpty() and
					$eMethod->acceptCustomer($e['customer']) === FALSE
				) {
					Payment::fail('method.walletMissing', [$e], wrapper: 'ids');
					continue;
				}

				\payment\PaymentTransactionLib::updateNotPaidMethod($e, $eMethod);

			}

			$fw->validate();

			[$package, $element] = explode('\\', $e->getModule());
			throw new \ReloadAction($package, $element.'::paymentMethodUpdated');

		};

	}

	/**
	 * Le geste groupé « Payé » ne porte que sur des pièces d'un même mois : une seule date de paiement pour des pièces de
	 * mois différents en ferait compter certaines dans un mois, voire un exercice, qui n'est pas le leur.
	 */
	public static function getPayCollectionMonths(\Collection $c): int {

		$months = [];

		foreach($c as $e) {
			$months[substr($e->getReferenceDate(), 0, 7)] = TRUE;
		}

		return count($months);

	}

	private static function checkPayCollectionMonths(\Collection $c): void {

		if(self::getPayCollectionMonths($c) > 1) {
			throw new \FailAction($c->first() instanceof \selling\Invoice ? 'payment\Payment::payCollectionMonthsInvoice' : 'payment\Payment::payCollectionMonthsSale');
		}

	}

	/**
	 * Ce que les gestes groupés lisent de chaque pièce : la finale d'un abonnement que ses avoirs couvrent (`finalCovered`)
	 * n'attend plus d'argent, et celle qui doit encore ne doit que son reste (`owedShown`), que « Payé » noterait. La vente
	 * d'un abonnement sans facture se lit de même (`\pass\PaymentLib::fillCoverageBySales()`), et l'avoir d'une de ses
	 * livraisons, sur sa vente ou sur sa facture, pour ce qui en reste à rendre au client (`refundLeftShown`). Le mode de
	 * règlement de l'offre dit si la vente en reçoit un à la main (`acceptManualPayment()`). Demandé une fois pour toute la
	 * sélection, sans rien lire pour une autre vente.
	 */
	private static function fillFinals(\Collection $c): void {

		if($c->first() instanceof \selling\Invoice) {
			\selling\InvoiceLib::fillPaymentStatusShown($c);
		} else {
			\pass\PaymentLib::fillCoverageBySales($c);
			\pass\PaymentLib::fillPaymentMode($c);
		}

	}

	/**
	 * La souscription d'un abonnement réglé par la cagnotte ne reçoit que les débits de ses livraisons faites
	 * (`\selling\Sale::acceptManualPayment()`). Un tel abonnement n'a pas de facture.
	 */
	private static function acceptManualPayment(\Element $e): bool {
		return ($e instanceof \selling\Sale === FALSE or $e->acceptManualPayment());
	}

	/**
	 * « Payé » n'a rien à noter sur une pièce couverte (`finalCovered`), ni sur la facture d'un avoir qui n'a rien à rendre
	 * au client. Celle-ci garde le choix de son mode, que la préparation de la comptabilité demande à chaque facture.
	 */
	private static function isNothingOwed(\Element $e): bool {
		return ($e['finalCovered'] or $e['refundLeftShown'] === 0.0);
	}

	// Ce qui ferme « Payé » à une pièce, par la clé de son refus, ou NULL
	private static function getPaidRefusal(\Element $e): ?string {

		if(self::acceptManualPayment($e) === FALSE) {
			return 'method.passWallet';
		}

		return self::isNothingOwed($e) ? 'passNothingOwed' : NULL;

	}

	/**
	 * Le panneau ne propose que les pièces qui attendent un règlement noté à la main. La liste des factures n'y envoie une
	 * finale couverte ou un avoir sans rien à rendre (`\selling\InvoiceUi::getListBatch()`) que si elle est ouverte depuis avant
	 * l'annulation des livraisons, celle des ventes y envoie encore l'avoir. Une sélection qui n'a que des pièces refusées
	 * n'ouvre rien, et chaque refus nomme la sienne.
	 */
	public static function getPaymentStatusCollection(): \Closure {

		return function($data) {

			$data->c->validate('canUpdatePayment', 'acceptPayPayment');

			self::fillFinals($data->c);

			$cElementAwaiting = $data->c->find(fn(\Element $e) => self::getPaidRefusal($e) === NULL);

			if($cElementAwaiting->empty()) {

				$fw = new \FailWatch();

				foreach($data->c as $e) {
					Payment::fail(self::getPaidRefusal($e), [$e]);
				}

				$fw->validate();

			}

			$data->c = $cElementAwaiting;

			self::checkPayCollectionMonths($data->c);

			throw new \ViewAction($data);

		};

	}

	/**
	 * La date de paiement vient du panneau (`getPaymentStatusCollection()`), comme ce qu'il annonçait rendre sur chaque avoir de
	 * livraisons (`amounts`), que `updatePaid()` compare sous verrou. Une annonce absente ou illisible vaut 0, et se refuse
	 * comme à « Noter le remboursement ».
	 */
	public static function doUpdatePaymentStatusCollection(): \Closure {

		return function($data) {

			$data->c->validate('canUpdatePayment', 'acceptPayPayment');

			self::fillFinals($data->c);
			self::checkPayCollectionMonths($data->c);

			$fw = new \FailWatch();

			$amounts = POST('amounts', 'array');
			$paidAt = POST('paidAt');

			if(\Filter::check('date', $paidAt) === FALSE) {
				Payment::fail('paidAt.empty');
			} else if($paidAt > \Clock::date()) {
				Payment::fail('paidAt.future');
			}

			$fw->validate();

			// SumUp se lit avant toute transaction SQL (`searchPaid()`), et un refus n'arrête pas les autres éléments
			foreach($data->c as $e) {

				// Une pièce couverte l'est depuis que le panneau est ouvert, et `updatePaid()` ne refuse que celle qui porte un
				// règlement attendu. Il ne refuse pas l'abonnement réglé par la cagnotte
				$refusal = self::getPaidRefusal($e);

				if($refusal !== NULL) {
					Payment::fail($refusal, [$e], wrapper: 'ids');
					continue;
				}

				$ePayment = \payment\PaymentTransactionLib::getNotPaid($e);

				if(
					$ePayment->notEmpty() and
					$ePayment['method']->notEmpty() and
					$ePayment['method']['fqn'] === MethodLib::WALLET
				) {

					// La cagnotte ne règle pas un abonnement que son offre ne fait pas régler par elle : « Payé » la débiterait ou la
					// créditerait. Ni la naissance d'une vente (`\pass\PaymentLib::getDefaultMethod()`) ni un geste ne la pose, et la
					// réponse ne change donc pas avant l'écriture
					if(\pass\PaymentLib::acceptWallet(PaymentTransactionLib::getPassSale($e)) === FALSE) {
						Payment::fail('method.passOrdinary', [$e], wrapper: 'ids');
						continue;
					}

					// La cagnotte n'est débitée que du jour, comme dans le formulaire des règlements (`Payment::paidAt.pastWallet`)
					if($paidAt !== \Clock::date()) {
						Payment::fail('paidAt.pastWallet');
						continue;
					}

				}

				$transaction = \payment\PaymentTransactionLib::searchPaid($e, $paidAt);

				if($transaction !== NULL) {
					\payment\PaymentTransactionLib::updatePaid($e, $transaction, $paidAt, ($e['refundLeftShown'] === NULL) ? NULL : var_filter($amounts[$e['id']] ?? NULL, 'int'));
					LinkLib::deleteOverpaidByElement($e);
				}

			}

			$fw->validate();

			[$package, $element] = explode('\\', $e->getModule());
			throw new \ReloadAction($package, $element.'::paymentStatusUpdated');

		};

	}

}
?>
