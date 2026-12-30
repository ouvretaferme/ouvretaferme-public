<?php
namespace pass;

/**
 * Un règlement noté à tort sur la finale soldée d'un abonnement se corrige (`\selling\Invoice::acceptCorrectPayment()`) :
 * son panneau et l'API en changent la date, le moyen et le montant, ou le retirent. Rien ne s'y ajoute, un remboursement
 * compris (`Payment::passSettled`), et « Ne sera pas payée », la suppression de tous les règlements d'un coup et le moyen
 * attendu y restent refusés. La finale dont tous les règlements sont tenus par la banque, la caisse, la comptabilité ou un
 * prestataire reste fermée, comme celle qui n'a pas de règlement à elle (`FinalSettledPayment.t.php`). La banque et la
 * caisse y notent encore l'argent reçu.
 *
 * La finale à trop-perçu dit ce trop-perçu dans son panneau, qui ne s'ouvre que sur un règlement à elle, et ne reçoit pas de
 * moyen attendu. Une facture hors abonnement garde son panneau, ses boutons et ses lectures.
 *
 * L'offre : 30 € pour six livraisons à la demande, 5 € par livraison, en trois échéances de 10 €.
 *
 * Lancement : dev/test package=pass file=FinalSettledCorrect
 */
class FinalSettledCorrectTest extends PassFixtureTest {

	const REFUSAL = [['Payment::passSettled', 'Cette facture est soldée, vous ne pouvez plus y ajouter de règlement.']];

	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		// Les écrans et leurs liens demandent qui écrit dans les ventes de la structure
		$this->eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline(\user\User::model()->select('id')->whereEmail(\structure\FixtureLib::AUTHOR)->get());
		\structure\MemberLib::clearCache();

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);
		\structure\MemberLib::clearCache();

		parent::tearDown();

	}

	/** Résilié, 10 € d'acompte et 5 € notés par « Payé » pour 15 € dus : le panneau montre ces 5 €, et n'attend rien de plus. */
	public function testPanelProposesNothingMore(): void {

		$html = $this->renderInvoicePanel($this->createMarkedPaid());

		$this->assertEquals([5.0, 5.0], $this->readPanelAmounts($html), 'le règlement noté, que ses règlements ne doivent pas dépasser');
		$this->assertTrue(str_contains($html, \util\TextUi::money(15.0).' réglés, '.\util\TextUi::money(15.0).' déduits par'), 'ce qui solde la finale');
		$this->assertFalse(str_contains($html, 'Net à payer'), 'et non le net de la facture');
		$this->assertEquals([FALSE, FALSE], $this->readPanelButtons($html), 'ni ligne à ajouter, ni « Ne sera pas payée »');

	}

	/** Le règlement repassé « Non payé » rend les 5 € dus, que « Payé » note de nouveau. */
	public function testNotPaidThenPaidAgain(): void {

		$eInvoice = $this->createMarkedPaid();

		$input = $this->openPanel($eInvoice);
		$input['status'][0] = \payment\Payment::NOT_PAID;

		$this->assertSaved($this->postPanel($input), '« Non payé »');
		$this->assertEquals([[\payment\Payment::NOT_PAID, NULL]], $this->readElementPayments($eInvoice), 'le virement attend de nouveau');
		$this->assertEquals([FALSE, 5.0], [$this->isSettled($eInvoice), $this->readOwed($eInvoice)], 'la finale réclame ses 5 €');

		$this->assertSaved($this->markPaid('selling/invoice', [$eInvoice['id']]), '« Payé »');
		$this->assertEquals([[\payment\Payment::PAID, 5.0]], $this->readElementPayments($eInvoice), 'les 5 € sont notés de nouveau');
		$this->assertTrue($this->isSettled($eInvoice), 'et la finale soldée');

	}

	/** La date et le moyen se corrigent sans que la finale change d'état. Le montant baissé à 3 € fait réclamer les 2 € qui manquent. */
	public function testDateMethodAndAmountChange(): void {

		$this->setClock(\Clock::datetime());

		$eInvoice = $this->createMarkedPaid();
		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CHECK);

		if($this->assertDecorPresent($eMethod->notEmpty(), 'la structure accepte les chèques') === FALSE) {
			return;
		}

		$yesterday = date('Y-m-d', \Clock::shift('-1 day'));

		$input = $this->openPanel($eInvoice);
		$this->assertDiffer((string)$eMethod['id'], $input['method'][0], 'témoin : le règlement noté n\'est pas un chèque');

		$input['method'][0] = (string)$eMethod['id'];
		$input['paidAt'][0] = $yesterday;

		$this->assertSaved($this->postPanel($input), 'un chèque de la veille');

		$this->assertEquals([[$eMethod['id'], \payment\Payment::PAID, 5.0, $yesterday]], \payment\PaymentTransactionLib::getAll($eInvoice)->makeArray(fn(\payment\Payment $ePayment) => [
			$ePayment['method']['id'], $ePayment['status'], $ePayment['amountIncludingVat'], $ePayment['paidAt']
		]), 'le règlement change de moyen et de date');
		$this->assertTrue($this->isSettled($eInvoice), 'la finale reste soldée');

		$input = $this->openPanel($eInvoice);
		$input['amountIncludingVat'][0] = '3';

		$this->assertSaved($this->postPanel($input), '3 € au lieu de 5 €');
		$this->assertEquals([[\payment\Payment::PAID, 3.0]], $this->readElementPayments($eInvoice), 'le règlement ne vaut plus que 3 €');
		$this->assertEquals([FALSE, 2.0], [$this->isSettled($eInvoice), $this->readOwed($eInvoice)], 'la finale réclame les 2 € qui manquent');

		$html = $this->renderInvoicePanel($eInvoice);

		$this->assertEquals([3.0, 5.0], $this->readPanelAmounts($html), 'son panneau vise de nouveau 5 €');
		$this->assertTrue($this->readPanelButtons($html)[0], 'et permet d\'y ajouter un règlement');

	}

	/**
	 * Un remboursement de 5 € laisserait 10 € réglés pour 15 € dus, que la garde des montants accepte : le panneau et l'API
	 * le refusent quand même, sans rien écrire. L'API corrige le règlement renvoyé seul avec son identifiant.
	 */
	public function testNoRefundAdded(): void {

		$eInvoice = $this->createMarkedPaid();

		$this->assertTrue(PaymentLib::acceptPaidAmount($this->getSaleInvoiced($eInvoice), 10.0), 'témoin : la garde des montants accepte 10 € réglés');

		$this->assertEquals(self::REFUSAL, $this->readPanelRefusal($this->postPanel($this->addLine($this->openPanel($eInvoice), -5.0))), 'le panneau');

		$payments = $this->getApiPayments($eInvoice);
		$refund = ['method' => $this->getTransfer()['id'], 'amountIncludingVat' => -5.0, 'status' => \payment\Payment::PAID, 'paidAt' => \Clock::date()];

		$this->assertEquals([400, self::REFUSAL], $this->patchInvoice('payments', $eInvoice, ['payments' => [...$payments, $refund]]), 'l\'API');
		$this->assertEquals([[\payment\Payment::PAID, 5.0]], $this->readElementPayments($eInvoice), 'rien n\'est écrit');

		$payments[0]['amountIncludingVat'] = 3.0;

		$this->assertEquals([200, []], $this->patchInvoice('payments', $eInvoice, ['payments' => $payments]), 'l\'API corrige le règlement');
		$this->assertEquals([[\payment\Payment::PAID, 3.0]], $this->readElementPayments($eInvoice), 'qui ne vaut plus que 3 €');

	}

	/**
	 * En cours, 25 € réglés pour 25 € dus : 5 € de plus atteindraient le prix, que la garde des montants accepte sur un
	 * abonnement en cours. Le panneau et l'API les refusent.
	 */
	public function testRunningNothingAdded(): void {

		$eInvoice = $this->createSettledRunning();

		$this->assertTrue(PaymentLib::acceptPaidAmount($this->getSaleInvoiced($eInvoice), 30.0), 'témoin : la garde des montants accepte le prix');

		$this->assertEquals(self::REFUSAL, $this->readPanelRefusal($this->postPanel($this->addLine($this->openPanel($eInvoice), 5.0))), 'le panneau');

		$added = ['method' => $this->getTransfer()['id'], 'amountIncludingVat' => 5.0, 'status' => \payment\Payment::PAID, 'paidAt' => \Clock::date()];

		$this->assertEquals([400, self::REFUSAL], $this->patchInvoice('payments', $eInvoice, ['payments' => [...$this->getApiPayments($eInvoice), $added]]), 'l\'API');
		$this->assertEquals([[\payment\Payment::PAID, 30.0], [\payment\Payment::PAID, -5.0]], $this->readElementPayments($eInvoice), 'rien n\'est écrit');

	}

	/**
	 * L'identifiant d'un règlement d'une autre facture, envoyé avec 5 € que la garde des montants accepte. Le panneau compte ce
	 * règlement comme ajouté à la finale et l'API ne le trouve pas parmi les siens : les deux le refusent, et l'autre facture
	 * garde le sien.
	 */
	public function testOtherInvoicePaymentRefused(): void {

		$eInvoiceOther = $this->createOrdinaryInvoice();
		$this->pay($eInvoiceOther, 12.0);

		$ePaymentOther = \payment\PaymentTransactionLib::getAll($eInvoiceOther)->first();
		$eInvoice = $this->createSettledRunning();

		$input = $this->addLine($this->openPanel($eInvoice), 5.0);
		$input['payment'][2] = (string)$ePaymentOther['id'];

		$this->assertEquals([3, '', '5'], [array_key_last($input['payment']), $input['payment'][3], $input['amountIncludingVat'][2]], 'témoin : la ligne ajoutée porte l\'identifiant, avant la ligne modèle');
		$this->assertEquals(self::REFUSAL, $this->readPanelRefusal($this->postPanel($input)), 'le panneau');

		$other = ['id' => $ePaymentOther['id'], 'method' => $this->getTransfer()['id'], 'amountIncludingVat' => 5.0, 'status' => \payment\Payment::PAID, 'paidAt' => \Clock::date()];

		[$status, $errors] = $this->patchInvoice('payments', $eInvoice, ['payments' => [...$this->getApiPayments($eInvoice), $other]]);
		$this->assertEquals([400, ['Payment::payments.unknown']], [$status, array_column($errors, 0)], 'l\'API');

		$this->assertEquals([[\payment\Payment::PAID, 30.0], [\payment\Payment::PAID, -5.0]], $this->readElementPayments($eInvoice), 'rien n\'est écrit sur la finale');
		$this->assertEquals([[\payment\Payment::PAID, 12.0]], $this->readElementPayments($eInvoiceOther), 'l\'autre facture garde son règlement');

	}

	/**
	 * En cours, le client qui a viré 35 € et non 30 se corrige sur la ligne : 35 € reçus, moins 5 € rendus, pour les 25 € que
	 * l'avoir de la livraison annulée laisse sur les 30, soit 5 € de trop. Résilié, la même hausse de 5 € dépasse ce que le
	 * client doit, et se refuse.
	 */
	public function testAmountRaised(): void {

		$eInvoice = $this->createSettledRunning();
		$input = $this->openPanel($eInvoice);

		$this->assertEquals('30.00', $input['amountIncludingVat'][0], 'témoin : la première ligne porte les 30 €');

		$input['amountIncludingVat'][0] = '35';

		$this->assertSaved($this->postPanel($input), 'en cours, 35 € au lieu de 30 €');
		$this->assertEquals([[\payment\Payment::PAID, 35.0], [\payment\Payment::PAID, -5.0]], $this->readElementPayments($eInvoice), 'le règlement vaut 35 €');
		$this->assertEquals([FALSE, 5.0], [$this->isSettled($eInvoice), $this->readOverpaid($eInvoice)], 'la finale passe à trop-perçu de 5 €');

		$eInvoiceCanceled = $this->createMarkedPaid();
		$input = $this->openPanel($eInvoiceCanceled);
		$input['amountIncludingVat'][0] = '10';

		$this->assertEquals([[
			'Payment::passTooHigh',
			'Le client ne doit que '.\util\TextUi::money(15.0).' en tout pour cet abonnement. Avec ces règlements, il aurait payé '.\util\TextUi::money(20.0).'.'
		]], $this->readPanelRefusal($this->postPanel($input)), 'résilié, 10 € au lieu de 5 €');
		$this->assertEquals([[\payment\Payment::PAID, 5.0]], $this->readElementPayments($eInvoiceCanceled), 'le règlement garde ses 5 €');

	}

	/**
	 * Un règlement en attente, à côté de ceux qui soldent la finale, ne s'y note pas payé : 5 € de plus atteindraient le prix,
	 * que la garde des montants accepte sur un abonnement en cours.
	 */
	public function testPendingPaymentNotPaidIn(): void {

		$eInvoice = $this->createSettledRunning();

		$ePayment = $this->getPayment(5.0);
		$ePayment->merge(['status' => \payment\Payment::NOT_PAID, 'amountIncludingVat' => NULL, 'paidAt' => NULL]);
		\payment\PaymentTransactionLib::createForTransaction($eInvoice, $ePayment);

		$expected = [[\payment\Payment::PAID, 30.0], [\payment\Payment::PAID, -5.0], [\payment\Payment::NOT_PAID, NULL]];

		$this->assertEquals([TRUE, $expected], [$this->isSettled($eInvoice), $this->readElementPayments($eInvoice)], 'témoin : soldée, avec un règlement en attente');

		$input = $this->openPanel($eInvoice);
		$input['status'][2] = \payment\Payment::PAID;
		$input['amountIncludingVat'][2] = '5';
		$input['paidAt'][2] = \Clock::date();

		$this->assertEquals(self::REFUSAL, $this->readPanelRefusal($this->postPanel($input)), 'le passer payé se refuse');
		$this->assertEquals($expected, $this->readElementPayments($eInvoice), 'rien n\'est écrit');

	}

	/**
	 * Le panneau ouvert quand la finale devait encore 10 €, et enregistré après l'annulation des deux livraisons qui les
	 * déduit : le règlement qu'il ajoute se refuse, bien que le panneau l'ait proposé.
	 */
	public function testPanelOpenedBeforeCancellation(): void {

		$ePass = $this->createRunning(0);
		$eInvoice = $this->getFinalGenerated($ePass);
		$this->pay($eInvoice, -10.0);

		$this->assertEquals([FALSE, 10.0], [$this->isSettled($eInvoice), $this->readOwed($eInvoice)], 'témoin : la finale réclame 10 €');

		$input = $this->addLine($this->openPanel($eInvoice), 10.0);

		$this->cancelDelivery($ePass, 6);
		$this->cancelDelivery($ePass, 5);

		$this->assertTrue($this->isSettled($eInvoice), 'témoin : les deux livraisons annulées la soldent');
		$this->assertTrue(PaymentLib::acceptPaidAmount($this->getSaleInvoiced($eInvoice), 30.0), 'témoin : la garde des montants accepte le prix');

		$this->assertEquals(self::REFUSAL, $this->readPanelRefusal($this->postPanel($input)), 'le règlement ajouté se refuse');
		$this->assertEquals([[\payment\Payment::PAID, 30.0], [\payment\Payment::PAID, -10.0]], $this->readElementPayments($eInvoice), 'rien n\'est écrit');

	}

	/** Le remboursement de 5 € noté à tort sur un abonnement en cours se retire : 30 € réglés pour 25 € dus, à trop-perçu. */
	public function testRunningRefundWithdrawn(): void {

		$eInvoice = $this->createSettledRunning();
		$input = $this->openPanel($eInvoice);

		$this->assertEquals(['30.00', '-5.00'], array_slice($input['amountIncludingVat'], 0, 2), 'témoin : les deux règlements sont dans le panneau');

		foreach(self::FIELDS as $property) {
			unset($input[$property][1]);
		}

		$this->assertSaved($this->postPanel($input), 'le remboursement retiré');
		$this->assertEquals([[\payment\Payment::PAID, 30.0]], $this->readElementPayments($eInvoice), 'seuls les 30 € restent');
		$this->assertEquals(5.0, $this->readOverpaid($eInvoice), 'la finale est à trop-perçu de 5 €');

	}

	/**
	 * Le règlement de la finale, tenu ailleurs, ne se corrige pas ici : ni lien sur les écrans qui montrent la finale, ni
	 * panneau, ni API.
	 */
	public function testHeldPayment(): void {

		$eInvoice = $this->createMarkedPaid();
		$ePayment = \payment\PaymentTransactionLib::getAll($eInvoice)->first();
		$eMethodCard = \payment\MethodLib::getByFqn($this->eStructure, \payment\MethodLib::CARD);

		if($this->assertDecorPresent($eMethodCard->notEmpty(), 'la structure accepte les cartes bancaires') === FALSE) {
			return;
		}

		$free = [
			'method' => $ePayment['method'],
			'updatable' => TRUE,
			'locked' => FALSE,
			'closed' => FALSE,
			'externalId' => NULL,
		];

		// Dans la liste des ventes, la ligne de l'abonnement n'ouvre pas de panneau
		$screens = fn(bool $isOpen) => [
			'la page de la facture' => $isOpen,
			'la liste des factures' => $isOpen,
			'la liste des ventes' => FALSE,
			'la page de la vente ou la fiche' => $isOpen,
		];

		foreach([
			'rapproché en banque' => ['updatable' => FALSE],
			'au cahier de caisse' => ['locked' => TRUE],
			'importé en comptabilité' => ['closed' => TRUE],
			'une carte pointée' => ['method' => $eMethodCard, 'externalId' => 'zzFinalSettledCorrect'.$ePayment['id']],
		] as $case => $held) {

			$this->assertEquals($screens(TRUE), $this->readPaymentLinks($eInvoice), $case.' : témoin, avant, chaque écran ouvre le panneau, sauf la liste des ventes');

			// Sans build() : la banque, la caisse, la comptabilité et le prestataire posent ces propriétés, que le formulaire n'écrit pas
			\payment\Payment::model()->update($ePayment, $held);

			$this->assertTrue($this->isSettled($eInvoice), $case.' : témoin, la finale reste soldée');
			$this->assertEquals($screens(FALSE), $this->readPaymentLinks($eInvoice), $case.' : aucun écran n\'ouvre le panneau');
			$this->assertTrue($this->openPanelAction($eInvoice) instanceof \NotExpectedAction, $case.' : le panneau se refuse');

			[$status, $errors] = $this->patchInvoice('payments', $eInvoice, ['payments' => $this->getApiPayments($eInvoice)]);
			$this->assertEquals([412, ['accept_update_payment']], [$status, array_column($errors, 0)], $case.' : l\'API se refuse');

			// Sans build() : la même raison
			\payment\Payment::model()->update($ePayment, $free);

		}

	}

	/**
	 * Sans règlement à elle, une finale couverte n'a rien à corriger : l'acompte que la vente lit avec sa facture n'ouvre pas
	 * le panneau de la finale. À trop-perçu, elle ne l'ouvre pas non plus depuis la fiche de l'abonnement, sauf pour un règlement
	 * à elle. Une vente ordinaire non réglée garde son bouton, facturée ou non, dans la liste des ventes et sur sa page.
	 */
	public function testLinksWithoutOwnPayment(): void {

		$sales = fn(\selling\Invoice $eInvoice) => array_intersect_key($this->readPaymentLinks($eInvoice), ['la liste des ventes' => TRUE, 'la page de la vente ou la fiche' => TRUE]);
		$open = ['la liste des ventes' => TRUE, 'la page de la vente ou la fiche' => TRUE];
		$closed = ['la liste des ventes' => FALSE, 'la page de la vente ou la fiche' => FALSE];

		$eInvoiceSettled = $this->createCanceledFinal(2);

		$this->assertEquals([TRUE, 1], [$this->isSettled($eInvoiceSettled), $this->getSaleInvoiced($eInvoiceSettled)['invoice']['cPayment']->count()], 'témoin : soldée, sa vente lit le règlement de l\'acompte');
		$this->assertEquals(['la page de la facture' => FALSE, 'la liste des factures' => FALSE] + $closed, $this->readPaymentLinks($eInvoiceSettled), 'soldée sans règlement à elle');

		$eInvoiceOverpaid = $this->createCanceledFinal(1);

		$this->assertEquals([5.0, []], [$this->readOverpaid($eInvoiceOverpaid), $this->readElementPayments($eInvoiceOverpaid)], 'témoin : à trop-perçu, sans règlement à elle');
		$this->assertEquals(['la page de la facture' => FALSE, 'la liste des factures' => FALSE] + $closed, $this->readPaymentLinks($eInvoiceOverpaid), 'à trop-perçu sans règlement à elle');

		$this->assertEquals(['la liste des ventes' => FALSE, 'la page de la vente ou la fiche' => TRUE], $sales($this->createOverpaid()), 'à trop-perçu, avec un règlement à elle');
		$this->assertEquals($open, $sales($this->createOrdinaryInvoice()), 'une vente ordinaire facturée, non réglée');

		$eSale = $this->createOrdinarySale();

		$this->assertEquals($open, array_map(fn(string $html) => $this->hasPaymentLink($html, 'sale', $eSale['id']), $this->renderSale($eSale['id'])), 'une vente ordinaire sans facture, non réglée');

	}

	/**
	 * Envoyée à la plateforme, une facture se règle par sa facture électronique. La ligne de l'abonnement, dans la liste des
	 * ventes, en compte les règlements sans ouvrir de panneau : la prochaine échéance de celui qui doit encore, puis les 5 €
	 * à rembourser d'un trop-perçu, et 7 une fois 2 € notés sur la facture électronique.
	 */
	public function testSentFinalInSalesList(): void {

		$eInvoiceOwing = $this->createCanceledFinal(3);
		$eInvoicingOwing = $this->sendToPlatform($eInvoiceOwing);

		$this->assertEquals([FALSE, FALSE, TRUE], $this->readSentCell($eInvoiceOwing, $eInvoicingOwing, 'Prochaine échéance le '), 'celle qui doit encore');

		$eInvoice = $this->createCanceledFinal(1);
		$eInvoicing = $this->sendToPlatform($eInvoice);

		$this->assertEquals([5.0, 0], [$this->readOverpaid($eInvoice), \payment\Payment::model()->whereStructure($this->eStructure)->whereInvoicing($eInvoicing)->count()], 'témoin : à trop-perçu, sans règlement à elle');
		$this->assertEquals([FALSE, FALSE, TRUE], $this->readSentCell($eInvoice, $eInvoicing, '5,00 € à rembourser'), 'à trop-perçu, sans règlement');

		// Sans build() ni `PaymentTransactionLib`, qui déclare l'encaissement à la plateforme : le règlement porte la facture et
		// sa vente, comme l'écrit le panneau de la facture électronique
		$ePayment = $this->getPayment(2.0);
		$ePayment->merge([
			'source' => \payment\Payment::INVOICING,
			'sale' => $this->getSaleInvoiced($eInvoice),
			'invoice' => $eInvoice,
			'invoicing' => $eInvoicing,
			'customer' => $eInvoice['customer'],
			'methodName' => $ePayment['method']['name'],
		]);
		\payment\Payment::model()->insert($ePayment);

		$this->assertEquals([FALSE, FALSE, TRUE], $this->readSentCell($eInvoice, $eInvoicing, '7,00 € à rembourser'), 'à trop-perçu, avec un règlement');

	}

	/**
	 * Un règlement de 5 € et son remboursement laissent la finale soldée et non payée : la garde ordinaire laisserait passer
	 * « Ne sera pas payée », la suppression de tous ses règlements d'un coup et le moyen attendu, qui effaceraient les deux
	 * lignes. Le règlement qu'elle porte ouvre son panneau, pas ces gestes.
	 */
	public function testOtherGesturesStayRefused(): void {

		$eInvoice = $this->createCanceledFinal(2);
		$this->pay($eInvoice, 5.0, -5.0);

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

		$this->assertEquals([TRUE, TRUE, TRUE, TRUE], [
			$this->isSettled($eInvoice), $eInvoice->acceptCorrectPayment(), $eInvoice->acceptNeverPaid(), $eInvoice->acceptReplacePayment()
		], 'témoin : soldée, un règlement à corriger, et la garde ordinaire laisse passer');

		$html = $this->renderInvoicePanel($eInvoice);

		$this->assertEquals([FALSE, FALSE], $this->readPanelButtons($html), 'son panneau ne propose ni ligne, ni « Ne sera pas payée »');
		$this->assertEquals([5.0, 0.0], $this->readPanelAmounts($html), 'ses deux règlements s\'annulent');
		$this->assertTrue(str_contains($html, 'data-balanced="1"'), 'et leur total ne passe pas pour incomplet');

		$concurrent = [\FailAction::class, ['Payment::concurrent']];

		$this->assertEquals($concurrent, $this->describeAction($this->runInvoice('doUpdateNeverPaid', ['id' => (string)$eInvoice['id']])), '« Ne sera pas payée »');
		$this->assertEquals($concurrent, $this->describeAction($this->runInvoice('doDeletePaymentCollection', ['id' => (string)$eInvoice['id']])), 'la suppression de tous ses règlements');
		$this->assertEquals($this->getNothingOwed($eInvoice), $this->readPanelRefusal($this->postMethodAwaited($eInvoice)), 'le moyen attendu');

		[$status, $errors] = $this->patchInvoice('neverPaid', $eInvoice);
		$this->assertEquals([412, ['accept_never_paid']], [$status, array_column($errors, 0)], '« Ne sera pas payée » par l\'API');

		$this->assertEquals([[\payment\Payment::PAID, 5.0], [\payment\Payment::PAID, -5.0]], $this->readElementPayments($eInvoice), 'les deux règlements restent');

	}

	/**
	 * Le rapprochement bancaire et le cahier de caisse notent l'argent reçu, sans écran ni API : 5 € de plus sur une finale
	 * soldée d'un abonnement en cours, ajoutés à ses règlements ou à leur place, s'enregistrent comme avant.
	 */
	public function testBankAndRegisterStillRecord(): void {

		$eInvoice = $this->createSettledRunning();
		$this->pay($eInvoice, 5.0);

		$this->assertEquals([[\payment\Payment::PAID, 30.0], [\payment\Payment::PAID, -5.0], [\payment\Payment::PAID, 5.0]], $this->readElementPayments($eInvoice), 'un règlement ajouté');

		$eInvoice = $this->createSettledRunning();
		$fw = new \FailWatch();

		\payment\PaymentTransactionLib::replaceCollection($eInvoice, new \Collection([$this->getPayment(30.0)]));

		$this->assertEquals([], $fw->format(), 'un règlement à la place des siens est accepté');
		$this->assertEquals([[\payment\Payment::PAID, 30.0]], $this->readElementPayments($eInvoice), 'et enregistré');

	}

	/**
	 * Résilié à la troisième livraison, sa finale réglée de son net de 20 € : 30 € réglés pour 15 € dus. Le panneau dit les
	 * 15 € de trop et ce que l'avoir déduit, et non le net. Il ne vise que ce que la finale a reçu, comme sur un abonnement en
	 * cours qui a reçu 20 € pour 15 € dus et une facture de 30 €.
	 */
	public function testOverpaidPanel(): void {

		$html = $this->renderInvoicePanel($this->createOverpaid());

		$this->assertTrue(str_contains($html, s("Trop-perçu {value}", \util\TextUi::money(15.0))), 'le trop-perçu');
		$this->assertTrue(str_contains($html, \util\TextUi::money(15.0).' déduits par'), 'ce que l\'avoir déduit');
		$this->assertFalse(str_contains($html, 'Net à payer'), 'et non le net de la facture');
		$this->assertEquals([20.0, 20.0], $this->readPanelAmounts($html), 'les 20 € reçus, sans rien de plus à atteindre');
		$this->assertTrue($this->readPanelButtons($html)[0], 'un remboursement s\'y ajoute encore');

		$ePass = $this->createRunning(3);
		$eInvoice = $this->getFinalGenerated($ePass);
		$this->pay($eInvoice, -10.0);

		$this->assertEquals(5.0, $this->readOverpaid($eInvoice), 'témoin : en cours, 5 € de trop');
		$this->assertEquals([30.0, 20.0], $this->readPanelAmounts($this->renderInvoicePanel($eInvoice)), 'ses règlements ne doivent pas atteindre les 30 € de la facture');

	}

	/**
	 * Sans règlement à elle, la finale à trop-perçu n'ouvre pas son panneau, qui n'y proposerait que 0 €. Seule l'API y inscrit
	 * le remboursement des 5 € de trop, que le panneau corrige ensuite. Le panneau s'ouvre encore sur la finale dont le
	 * règlement est rapproché en banque, et sur celle qui ne sera pas payée, qui revient par lui sur ce choix.
	 */
	public function testOverpaidWithoutPayment(): void {

		$eInvoice = $this->createCanceledFinal(1);

		$this->assertEquals([5.0, []], [$this->readOverpaid($eInvoice), $this->readElementPayments($eInvoice)], 'témoin : à trop-perçu de 5 €, sans règlement à elle');
		$this->assertEquals([\NotExpectedAction::class], $this->describeAction($this->openPanelAction($eInvoice)), 'le panneau se refuse');

		$refund = ['method' => $this->getTransfer()['id'], 'amountIncludingVat' => -5.0, 'status' => \payment\Payment::PAID, 'paidAt' => \Clock::date()];

		$this->assertEquals([200, []], $this->patchInvoice('payments', $eInvoice, ['payments' => [$refund]]), 'l\'API inscrit le remboursement');
		$this->assertEquals([[\payment\Payment::PAID, -5.0]], $this->readElementPayments($eInvoice), 'sur la finale');
		$this->assertEquals([\ViewAction::class], $this->describeAction($this->openPanelAction($eInvoice)), 'le panneau s\'ouvre pour le corriger');

		$eInvoiceHeld = $this->createOverpaid();

		// Sans build() : le rapprochement bancaire pose cette propriété, que le formulaire n'écrit pas
		\payment\Payment::model()->update(\payment\PaymentTransactionLib::getAll($eInvoiceHeld)->first(), ['updatable' => FALSE]);

		$this->assertFalse(\selling\InvoiceLib::getById($eInvoiceHeld['id'])->acceptCorrectPayment(), 'témoin : aucun règlement à corriger');
		$this->assertEquals([\ViewAction::class], $this->describeAction($this->openPanelAction($eInvoiceHeld)), 'à trop-perçu, un règlement rapproché en banque');

		$eInvoiceNeverPaid = $this->createCanceledFinal(1);

		$this->assertSaved($this->runInvoice('doUpdateNeverPaid', ['id' => (string)$eInvoiceNeverPaid['id']]), 'décor : « Ne sera pas payée »');
		$this->assertEquals([\ViewAction::class], $this->describeAction($this->openPanelAction($eInvoiceNeverPaid)), 'celle qui ne sera pas payée');

	}

	/**
	 * Le geste groupé qui choisit un mode de règlement poserait un règlement attendu sur une finale à trop-perçu, que rien ne
	 * réglerait : il se refuse. L'abonnement qui court encore le montre, ses 20 € réglés étant la somme de deux échéances, que
	 * la garde des montants accepte. La finale qui doit encore reçoit ce règlement, et celle qui ne sera pas payée revient par
	 * lui sur ce choix.
	 */
	public function testOverpaidMethodAwaited(): void {

		$eInvoiceRunning = $this->createOverpaidRunning();

		$this->assertTrue(PaymentLib::acceptPaidAmount($this->getSaleInvoiced($eInvoiceRunning), 20.0), 'témoin : la garde des montants accepte les 20 € réglés');
		$this->assertEquals($this->getNothingOwed($eInvoiceRunning), $this->readPanelRefusal($this->postMethodAwaited($eInvoiceRunning)), 'en cours, à trop-perçu : le geste se refuse');
		$this->assertEquals([], $this->readElementPayments($eInvoiceRunning), 'en cours : rien n\'est écrit');

		$eInvoice = $this->createCanceledFinal(1);

		$this->assertEquals($this->getNothingOwed($eInvoice), $this->readPanelRefusal($this->postMethodAwaited($eInvoice)), 'résilié, à trop-perçu : le geste se refuse');
		$this->assertEquals([], $this->readElementPayments($eInvoice), 'résilié : rien n\'est écrit');

		$this->assertSaved($this->runInvoice('doUpdateNeverPaid', ['id' => (string)$eInvoice['id']]), '« Ne sera pas payée »');
		$this->assertEquals(\selling\Invoice::NEVER_PAID, \selling\InvoiceLib::getById($eInvoice['id'])['paymentStatus'], 'témoin : elle ne sera pas payée');

		$this->assertSaved($this->postMethodAwaited($eInvoice), 'le geste revient sur ce choix');
		$this->assertEquals(NULL, \selling\InvoiceLib::getById($eInvoice['id'])['paymentStatus'], 'que la finale ne porte plus');

		$eInvoiceOwing = $this->createCanceledFinal(3);

		$this->assertSaved($this->postMethodAwaited($eInvoiceOwing), 'la finale qui doit encore');
		$this->assertEquals([[\payment\Payment::NOT_PAID, NULL]], $this->readElementPayments($eInvoiceOwing), 'attend un virement');

	}

	/**
	 * La préparation de la comptabilité liste ensemble toutes les factures sans mode de règlement, et permet de les cocher
	 * toutes. La finale que ses avoirs couvrent se refuse seule, nommée, et les autres reçoivent leur mode. Elle est entre
	 * deux factures hors abonnement, pour que l'une d'elles passe après le refus quel que soit l'ordre lu.
	 */
	public function testMethodAwaitedCollection(): void {

		foreach(['soldée' => 2, 'à trop-perçu' => 1] as $case => $done) {

			$eInvoiceFirst = $this->createOrdinaryInvoice();
			$eInvoiceCovered = $this->createCanceledFinal($done);
			$eInvoiceLast = $this->createOrdinaryInvoice();

			$this->assertEquals([$case === 'soldée', $case === 'à trop-perçu'], [$this->isSettled($eInvoiceCovered), $this->readOverpaid($eInvoiceCovered) !== NULL], $case.' : témoin, l\'état de la finale');

			$this->assertEquals(
				$this->getNothingOwed($eInvoiceCovered),
				$this->readPanelRefusal($this->postMethodAwaited($eInvoiceFirst, $eInvoiceCovered, $eInvoiceLast)),
				$case.' : un seul refus, qui nomme la finale'
			);
			$this->assertEquals([
				[[\payment\Payment::NOT_PAID, NULL]],
				[],
				[[\payment\Payment::NOT_PAID, NULL]]
			], array_map($this->readElementPayments(...), [$eInvoiceFirst, $eInvoiceCovered, $eInvoiceLast]), $case.' : les deux autres attendent un virement, et rien n\'est écrit sur la finale');

		}

	}

	/**
	 * Une facture hors abonnement garde son panneau et ses boutons, reçoit un règlement puis un remboursement, et ne coûte
	 * aucune lecture de finale d'abonnement à l'enregistrement.
	 */
	public function testOrdinaryInvoiceUnchanged(): void {

		$eInvoice = $this->createOrdinaryInvoice();
		$html = $this->renderInvoicePanel($eInvoice);

		$this->assertEquals([12.0, 12.0], $this->readPanelAmounts($html), 'le panneau propose les 12 € de la facture');
		$this->assertEquals([TRUE, TRUE], $this->readPanelButtons($html), 'une ligne à ajouter, et « Ne sera pas payée »');

		$input = $this->readPanelForm($html);
		$input['method'][0] = (string)$this->getTransfer()['id'];
		$input['status'][0] = \payment\Payment::PAID;

		$this->assertSaved($this->postPanel($input), '12 € payés');
		$this->assertSaved($this->postPanel($this->addLine($this->openPanel($eInvoice), -2.0)), '2 € rendus');
		$this->assertEquals([[\payment\Payment::PAID, 12.0], [\payment\Payment::PAID, -2.0]], $this->readElementPayments($eInvoice), 'les deux règlements sont notés');

		$this->assertTrue($this->countFinalReads($this->createCanceledFinal(3), 5.0) > 0, 'témoin : un règlement ajouté à une finale demande si elle est soldée');
		$this->assertEquals(0, $this->countFinalReads($this->createOrdinaryInvoice(), 12.0), 'une facture hors abonnement ne le demande pas');

	}

	/** Résilié après trois livraisons, 10 € d'acompte réglés pour 15 € dus, puis « Payé » depuis la liste : 5 € notés sur la finale, soldée. */
	private function createMarkedPaid(): \selling\Invoice {

		$eInvoice = $this->createCanceledFinal(3);

		$this->awaitTransfer('selling/invoice', [$eInvoice['id']]);
		$this->assertSaved($this->markPaid('selling/invoice', [$eInvoice['id']]), 'décor : « Payé »');

		$this->assertDecorPresent($this->readElementPayments($eInvoice) === [[\payment\Payment::PAID, 5.0]] and $this->isSettled($eInvoice), 'une finale soldée par un règlement de 5 € à elle');

		return $eInvoice;

	}

	/** En cours, 30 € réglés, une livraison annulée, puis 5 € notés rendus sur la finale : 25 € réglés pour 25 € dus. */
	private function createSettledRunning(): \selling\Invoice {

		$eInvoice = $this->getFinalGenerated($this->createRunning(1));
		$this->pay($eInvoice, -5.0);

		$this->assertDecorPresent($this->readElementPayments($eInvoice) === [[\payment\Payment::PAID, 30.0], [\payment\Payment::PAID, -5.0]] and $this->isSettled($eInvoice), 'une finale soldée par deux règlements à elle, l\'abonnement en cours');

		return $eInvoice;

	}

	/**
	 * Résilié à la troisième livraison, une seule faite : la finale émise au net de 20 €, l'acompte de 10 € déduit, est réglée
	 * de ce net. 30 € réglés pour 15 € dus.
	 */
	private function createOverpaid(): \selling\Invoice {

		$eInvoice = $this->cancelAtThird($this->subscribeCount($this->getPaid(\Clock::date())));
		$this->pay($eInvoice, 20.0);

		$this->assertDecorPresent($this->readOverpaid($eInvoice) === 15.0, 'une finale à trop-perçu de 15 €');

		return $eInvoice;

	}

	/**
	 * La même résiliation, 20 € réglés avant elle : 20 € pour 15 € dus, sans règlement à la finale. L'abonnement court
	 * jusqu'à la troisième livraison.
	 */
	private function createOverpaidRunning(): \selling\Invoice {

		$ePass = $this->subscribeCount();
		$this->pay(\selling\SaleLib::getById($ePass['sale']['id']), 20.0);

		$eInvoice = $this->cancelAtThird($ePass);

		$this->assertDecorPresent(
			PassLib::getById($ePass['id'])['status'] === Pass::ACTIVE and
			$this->readOverpaid($eInvoice) === 5.0 and
			$this->readElementPayments($eInvoice) === [],
			'un abonnement en cours, sa finale à trop-perçu de 5 € sans règlement à elle'
		);

		return $eInvoice;

	}

	// La première livraison faite, l'abonnement résilié à la troisième, et sa finale générée
	private function cancelAtThird(Pass $ePass): \selling\Invoice {

		$cDelivery = $this->getDeliveries($ePass);

		$this->assertTrue(DeliveryLib::done($cDelivery->find(fn(Delivery $e) => $e['position'] === 1)->first()), 'décor : la première livraison faite');
		$this->assertTrue(PassLib::cancel(new Pass([
			'id' => $ePass['id'],
			'canceledReason' => 'Déménagement',
			'cancelEnd' => $cDelivery->find(fn(Delivery $e) => $e['position'] === 3)->first()['id']
		])), 'décor : résilié à la troisième');

		return $this->getFinalGenerated($ePass);

	}

	/** En cours, 30 € réglés d'un coup, ce qui émet la finale, puis les `$canceled` dernières livraisons annulées. */
	private function createRunning(int $canceled): Pass {

		$ePass = $this->subscribeCount();
		$this->pay(\selling\SaleLib::getById($ePass['sale']['id']), 30.0);

		for($position = 6; $position > 6 - $canceled; $position--) {
			$this->cancelDelivery($ePass, $position);
		}

		return $ePass;

	}

	private function subscribeCount(array $input = []): Pass {
		return $this->subscribe($this->createOffer(['type' => Offer::COUNT, 'deliveries' => 6]), ['startAt' => NULL, 'payments' => 3] + $input);
	}

	private function cancelDelivery(Pass $ePass, int $position): void {
		$this->assertTrue(DeliveryLib::cancel($this->getDeliveries($ePass)->find(fn(Delivery $e) => $e['position'] === $position)->first()), 'décor : la livraison '.$position.' annulée');
	}

	/** La finale, générée quand la passe des factures ne l'a pas prise ici : son panneau de règlement l'attend. */
	private function getFinalGenerated(Pass $ePass): \selling\Invoice {

		$eInvoice = \selling\InvoiceLib::getById(\selling\SaleLib::getById($ePass['sale']['id'])['invoice']['id']);

		if($eInvoice['status'] === \selling\Invoice::CONFIRMED) {
			self::setGenerated($eInvoice);
		}

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	// Des règlements notés d'un coup, comme le rapprochement bancaire et le cahier de caisse les créent
	private function pay(\selling\Sale|\selling\Invoice $eElement, float ...$amounts): void {
		self::runDepositsWithoutPdf($this->eStructure, fn() => \payment\PaymentTransactionLib::addCollection($eElement, new \Collection(array_map($this->getPayment(...), $amounts))));
	}

	private function getPayment(float $amount): \payment\Payment {

		return new \payment\Payment([
			'structure' => $this->eStructure,
			'method' => $this->getTransfer(),
			'amountIncludingVat' => $amount,
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		]);

	}

	private function getSaleInvoiced(\selling\Invoice $eInvoice): \selling\Sale {
		return \selling\SaleLib::getById(first($eInvoice['sales']));
	}

	private function isSettled(\selling\Invoice $eInvoice): bool {
		return ($this->readFinal($eInvoice)['settled'] !== []);
	}

	// Ce que la finale réclame encore, NULL quand elle ne réclame rien
	private function readOwed(\selling\Invoice $eInvoice): ?float {
		return $this->readFinal($eInvoice)['owed'][$eInvoice['id']]['remaining'] ?? NULL;
	}

	private function readOverpaid(\selling\Invoice $eInvoice): ?float {
		return $this->readFinal($eInvoice)['overpaid'][$eInvoice['id']]['overpaid'] ?? NULL;
	}

	private function readFinal(\selling\Invoice $eInvoice): array {
		return \selling\InvoiceLib::getFinalsShown(new \Collection([$eInvoice['id'] => \selling\InvoiceLib::getById($eInvoice['id'])]));
	}

	private function renderInvoicePanel(\selling\Invoice $eInvoice): string {
		return $this->renderPanel('selling/invoice', 'updatePayment', ['id' => (string)$eInvoice['id']]);
	}

	private function openPanelAction(\selling\Invoice $eInvoice): \Action {
		return $this->runOpen(fn() => $this->runPage('selling/invoice', 'updatePayment', 'GET', ['id' => (string)$eInvoice['id']]));
	}

	// Si le panneau rendu propose « Ajouter un autre paiement », puis « Ne sera pas payée »
	private function readPanelButtons(string $html): array {
		return [str_contains($html, 'onclick="Payment.add()"'), str_contains($html, 'data-ajax="/selling/invoice:doUpdateNeverPaid"')];
	}

	private function openPanel(\selling\Invoice $eInvoice): array {
		return $this->readPanelForm($this->renderInvoicePanel($eInvoice));
	}

	private function postPanel(array $input): \Action {
		return $this->runInvoice('doUpdatePaymentCollection', $input);
	}

	private function runInvoice(string $action, array $input): \Action {
		return $this->runOpen(fn() => $this->runPage('selling/invoice', $action, 'POST', $input));
	}

	// Le geste groupé qui choisit un mode de règlement, depuis la liste des factures et la préparation de la comptabilité
	private function postMethodAwaited(\selling\Invoice ...$invoices): \Action {
		return $this->runInvoice('doUpdatePaymentNotPaidCollection', ['ids' => array_map(fn(\selling\Invoice $eInvoice) => (string)$eInvoice['id'], $invoices), 'paymentMethod' => (string)$this->getTransfer()['id']]);
	}

	// Le refus d'un geste groupé sur une finale que ses avoirs couvrent, qui la nomme
	private function getNothingOwed(\selling\Invoice $eInvoice): array {
		return [['Payment::passNothingOwed', 'Il ne reste rien à régler sur la facture '.$eInvoice['number'].'. Rechargez la page pour voir son état.']];
	}

	/**
	 * Si chacun des écrans qui montrent le règlement de la facture ouvre le panneau de cette facture.
	 *
	 * @return array<string, bool>
	 */
	private function readPaymentLinks(\selling\Invoice $eInvoice): array {

		$dataList = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/factures', 'GET', ['id' => (string)$this->eStructure['id'], 'ids' => (string)$eInvoice['id']])));

		$this->assertEquals([$eInvoice['id']], $dataList->cInvoice->getIds(), 'témoin : la liste des factures porte la facture');

		return array_map(fn(string $html) => $this->hasPaymentLink($html, 'invoice', $eInvoice['id']), [
			'la page de la facture' => $this->renderView('selling/invoice', '/facture/{id}', ['id' => (string)$eInvoice['id']])[1],
			'la liste des factures' => $this->runOpen(fn() => new \selling\InvoiceUi()->getList($dataList->cInvoice, $dataList->cPaymentMethod)),
		] + $this->renderSale(first($eInvoice['sales'])));

	}

	/**
	 * Ce que rendent de la vente la liste des ventes, puis sa page, ou la fiche de l'abonnement pour une souscription.
	 *
	 * @return array<string, string>
	 */
	private function renderSale(int $id): array {

		$eSale = \selling\SaleLib::getById($id);

		if($eSale->isPassSubscription()) {
			$html = $this->renderView('pass/pass', '/abonnement/{id}', ['id' => (string)$eSale['pass']['id']])[1];
		} else {
			$data = $this->getViewData($this->runPageAs('http', 'selling/sale', '/vente/{id}', 'GET', ['id' => (string)$id]));
			$html = $this->runOpen(fn() => new \selling\SaleUi()->getPresentation($data->e, $data->ccPdf));
		}

		return [
			'la liste des ventes' => $this->renderSaleList($id),
			'la page de la vente ou la fiche' => $html,
		];

	}

	private function renderSaleList(int $id): string {

		$data = $this->getViewData($this->runOpen(fn() => $this->runPage('selling/index', '/ferme/{id}/ventes', 'GET', ['id' => (string)$this->eStructure['id'], 'ids' => (string)$id])));

		$this->assertEquals([$id], $data->cSale->getIds(), 'témoin : la liste des ventes porte la vente');

		return $this->runOpen(fn() => new \selling\SaleUi()->getListSales($data->eStructure, $data->cSale, $data->search, hide: ['items'], show: ['readerCheckout'], page: $data->page, cPaymentMethod: $data->cPaymentMethod));

	}

	/**
	 * Ce que dit la case Règlement de la liste des ventes, pour une facture envoyée à la plateforme : si elle ouvre le panneau
	 * de la facture électronique, si elle propose « Choisir », et si elle commence par `$payment`.
	 *
	 * @return array{0: bool, 1: bool, 2: bool}
	 */
	private function readSentCell(\selling\Invoice $eInvoice, \invoicing\Invoicing $eInvoicing, string $payment): array {

		$document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><html><body>'.$this->renderSaleList(first($eInvoice['sales'])).'</body></html>', LIBXML_NOERROR);
		$cells = $document->querySelectorAll('td.sale-item-payment-type');

		$this->assertDecorPresent($cells->length === 1, 'une case Règlement dans la liste des ventes');

		$cell = $cells->item(0)?->innerHTML ?? '';

		return [
			str_contains($cell, '/invoicing/invoicing:updatePayment?id='.$eInvoicing['id']),
			str_contains($cell, '>Choisir<'),
			str_starts_with(self::readRendered($cell), $payment),
		];

	}

	// Le lien qui ouvre le panneau de règlement de la vente ou de la facture
	private function hasPaymentLink(string $html, string $element, int $id): bool {
		return (preg_match('/href="\/selling\/'.$element.':updatePayment\?id='.$id.'["&]/', $html) === 1);
	}

	/**
	 * Le nombre de lectures de la finale d'un abonnement (`\selling\InvoiceLib::getFinalsShown()`) que coûte un règlement
	 * ajouté, enregistré comme l'écran et l'API le font.
	 */
	private function countFinalReads(\selling\Invoice $eInvoice, float $amount): int {

		$state = \payment\PaymentTransactionLib::getState($eInvoice);
		$queries = \Database::capture(fn() => \payment\PaymentTransactionLib::replaceCollection($eInvoice, new \Collection([$this->getPayment($amount)]), [], $state));

		$this->assertEquals([[\payment\Payment::PAID, $amount]], $this->readElementPayments($eInvoice), 'témoin : le règlement est enregistré');

		return count(array_filter($queries, fn(string $query) => preg_match('/pass`? IS NOT NULL.*duplicateOf`? IS NULL/s', $query) === 1));

	}

}
?>
