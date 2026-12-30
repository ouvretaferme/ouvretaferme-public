<?php
namespace payment;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Ajouter ou changer un règlement sur une vente ou une facture qui en porte déjà, quel que soit l'état des règlements
 * déjà là.
 *
 * Chaque cas ouvre le panneau « Changer le règlement » par sa page, lit les champs que le navigateur posterait, gabarit
 * caché compris, y fait le geste, puis l'envoie à `doUpdatePaymentCollection`. Ce qui est écrit se relit en base :
 * - à côté d'un règlement payé, sur une vente et sur une facture, sans toucher une vente voisine ;
 * - le changement du moyen, du montant et de la date d'un règlement payé, et un règlement attendu qui devient payé,
 *   seul ou à côté d'un autre ;
 * - à côté d'un règlement figé : rapproché en banque, clos, encaissé en ligne ;
 * - à côté d'une carte en ligne que le client n'a pas payée, puis d'une carte en ligne en échec ;
 * - l'état de paiement au centime près, en partie, en entier et en trop ;
 * - le panneau enregistré sans rien toucher, qui garde un règlement non payé avec son montant et un règlement payé à 0 €,
 *   et qui remet l'état de paiement d'accord avec les règlements ;
 * - le règlement ajouté ou figé par quelqu'un d'autre entre l'ouverture et l'envoi, et le même envoi deux fois ;
 * - les refus : date à venir, vente annulée ou facturée, facture annulée ou d'acompte, compte d'une autre structure,
 *   règlement d'une autre vente ;
 * - « Ne sera pas payée », la suppression des règlements et le choix du trop-perçu envoyés par un écran resté ouvert.
 *
 * Ne sont pas joués ici : l'API (`selling/SaleApi`), le TPE (`sumup/SumupReaderCheckout`), la souscription d'un abonnement
 * (`pass/PaymentPanel`), la facture électronique (`invoicing/GuardRefusedState`) et le JavaScript du panneau, dont `addLine()` reprend le seul effet sur les champs.
 *
 * Décor : une vente ou une facture de 100 € de F2, créée dans la transaction de chaque méthode.
 *
 * Lancement : dev/test package=payment file=PaymentChange
 */
class PaymentChangeTest extends \dev\TransactionTest {

	use \structure\PageReplayFixture;

	private const STRUCTURE = \structure\FixtureLib::F2;
	private const EMAIL_SELLER = 'decor.f2.admin@example.org';
	private const EMAIL_OUTSIDE = 'decor.f1.admin@example.org';

	private const TODAY = '2026-06-15';
	private const BEFORE = '2026-06-10';

	private const FIELDS = ['payment', 'method', 'status', 'amountIncludingVat', 'paidAt'];

	private \user\User $eUserInitial;

	protected function getTransactionModel(): \ModuleModel {
		return Payment::model();
	}

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::TODAY.' 10:00:00');

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		\user\ConnectionLib::setOnline($this->getUser(self::EMAIL_SELLER));

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

	}

	public function testAddBesideAPaidPaymentOfASale(): void {

		$eSale = $this->createSale();
		$eSaleOther = $this->createSale();

		$eCheck = $this->createPayment($eSale, MethodLib::CHECK, 40.0);
		$this->createPayment($eSaleOther, MethodLib::CHECK, 25.0);

		$this->assertSaved($this->send($eSale, $this->addLine($this->openPanel($eSale), MethodLib::TRANSFER, '60')));

		$this->assertPayments([
			[MethodLib::CHECK, Payment::PAID, 40.0, self::BEFORE],
			[MethodLib::TRANSFER, Payment::PAID, 60.0, self::TODAY],
		], $eSale, 'le virement ajouté à côté du chèque');
		$this->assertEquals($eCheck['id'], $this->getPayments($eSale)->first()['id'], 'le chèque est recréé au lieu d\'être gardé');
		$this->assertState(\selling\Sale::PAID, 100.0, $eSale);

		$this->assertPayments([[MethodLib::CHECK, Payment::PAID, 25.0, self::BEFORE]], $eSaleOther, 'la vente voisine');
		$this->assertState(\selling\Sale::PARTIAL_PAID, 25.0, $eSaleOther);

	}

	public function testAddBesideAPaidPaymentOfAnInvoice(): void {

		$eInvoice = $this->createInvoice();
		$this->createPayment($eInvoice, MethodLib::CHECK, 40.0);

		$this->assertSaved($this->send($eInvoice, $this->addLine($this->openPanel($eInvoice), MethodLib::TRANSFER, '35')));

		$this->assertPayments([
			[MethodLib::CHECK, Payment::PAID, 40.0, self::BEFORE],
			[MethodLib::TRANSFER, Payment::PAID, 35.0, self::TODAY],
		], $eInvoice, 'le virement ajouté sur la facture');
		$this->assertState(\selling\Invoice::PARTIAL_PAID, 75.0, $eInvoice);

	}

	public function testChangeAPaidPayment(): void {

		$eSale = $this->createSale();
		$eCheck = $this->createPayment($eSale, MethodLib::CHECK, 40.0);
		$this->createPayment($eSale, MethodLib::TRANSFER, 10.0);

		$post = $this->openPanel($eSale);
		$post['method'][0] = (string)$this->getMethod(MethodLib::CASH)['id'];
		$post['amountIncludingVat'][0] = '45.55';
		$post['paidAt'][0] = '2026-06-12';

		$this->assertSaved($this->send($eSale, $post));

		$this->assertPayments([
			[MethodLib::CASH, Payment::PAID, 45.55, '2026-06-12'],
			[MethodLib::TRANSFER, Payment::PAID, 10.0, self::BEFORE],
		], $eSale, 'le chèque changé en espèces');

		$ePayment = $this->getPayments($eSale)->first();

		$this->assertEquals([$eCheck['id'], $this->getMethod(MethodLib::CASH)['name']], [$ePayment['id'], $ePayment['methodName']], 'le règlement changé garde son identifiant et prend le nom de son nouveau moyen');
		$this->assertState(\selling\Sale::PARTIAL_PAID, 55.55, $eSale);

	}

	public function testAnAwaitedPaymentBecomesPaid(): void {

		$eSale = $this->createSale();
		$this->createPayment($eSale, MethodLib::CHECK, NULL, Payment::NOT_PAID);

		$post = $this->openPanel($eSale);

		$this->assertEquals([Payment::NOT_PAID, '100.00'], [$post['status'][0], $post['amountIncludingVat'][0]], 'le règlement attendu se propose non payé, au prix de la vente');

		$post['status'][0] = Payment::PAID;
		$post['amountIncludingVat'][0] = '70';
		$post['paidAt'][0] = self::TODAY;

		$this->assertSaved($this->send($eSale, $post));

		$this->assertPayments([[MethodLib::CHECK, Payment::PAID, 70.0, self::TODAY]], $eSale, 'le chèque attendu, reçu');
		$this->assertState(\selling\Sale::PARTIAL_PAID, 70.0, $eSale);

	}

	/** À deux lignes, le panneau cache l'interrupteur et le total compte les deux : les deux sont payées. */
	public function testAddBesideAnAwaitedPayment(): void {

		$eSale = $this->createSale();
		$this->createPayment($eSale, MethodLib::CHECK, NULL, Payment::NOT_PAID);

		$post = $this->openPanel($eSale);
		$post['amountIncludingVat'][0] = '30';
		$post['paidAt'][0] = self::TODAY;

		$this->assertSaved($this->send($eSale, $this->addLine($post, MethodLib::TRANSFER, '70')));

		$this->assertPayments([
			[MethodLib::CHECK, Payment::PAID, 30.0, self::TODAY],
			[MethodLib::TRANSFER, Payment::PAID, 70.0, self::TODAY],
		], $eSale, 'le virement ajouté à côté du chèque attendu');
		$this->assertState(\selling\Sale::PAID, 100.0, $eSale);

	}

	public function testAddBesideAReconciledPayment(): void {

		$eSale = $this->createSale();
		$ePaymentTransfer = $this->createPayment($eSale, MethodLib::TRANSFER, 40.0);
		$this->reconcile($ePaymentTransfer);

		$post = $this->openPanel($eSale);

		$this->assertFalse(isset($post['payment'][0]), 'le règlement rapproché se poste comme s\'il se modifiait');

		$this->assertSaved($this->send($eSale, $this->addLine($post, MethodLib::CHECK, '60')));

		$this->assertPayments([
			[MethodLib::TRANSFER, Payment::PAID, 40.0, self::BEFORE],
			[MethodLib::CHECK, Payment::PAID, 60.0, self::TODAY],
		], $eSale, 'le chèque ajouté à côté du virement rapproché');
		$this->assertEquals(self::getCashflow()['id'], $this->getPayments($eSale)->first()['cashflow']['id'] ?? NULL, 'le virement perd son rapprochement bancaire');
		$this->assertState(\selling\Sale::PAID, 100.0, $eSale);

	}

	/**
	 * Un règlement attendu à côté d'un règlement figé : le panneau montre deux lignes, sans interrupteur, et un total qui
	 * compte les deux. Le montant saisi doit donc s'enregistrer, que le premier règlement soit clos ou rapproché.
	 */
	public function testAnAwaitedPaymentBecomesPaidBesideAFrozenOne(): void {

		foreach([
			'clos' => fn(Payment $ePayment) => PaymentLib::close($ePayment),
			'rapproché' => fn(Payment $ePayment) => $this->reconcile($ePayment),
		] as $case => $freeze) {

			$eSale = $this->createSale();
			$ePaymentTransfer = $this->createPayment($eSale, MethodLib::TRANSFER, 40.0);
			$freeze($ePaymentTransfer);
			$this->createPayment($eSale, MethodLib::CHECK, NULL, Payment::NOT_PAID);

			$post = $this->openPanel($eSale);
			$post['amountIncludingVat'][1] = '60';
			$post['paidAt'][1] = self::TODAY;

			$this->assertSaved($this->send($eSale, $post), $case);

			$this->assertPayments([
				[MethodLib::TRANSFER, Payment::PAID, 40.0, self::BEFORE],
				[MethodLib::CHECK, Payment::PAID, 60.0, self::TODAY],
			], $eSale, 'premier règlement '.$case.' : le chèque attendu, saisi à 60 €');
			$this->assertState(\selling\Sale::PAID, 100.0, $eSale, $case);

		}

	}

	public function testAddBesideAnOnlinePaidPayment(): void {

		$eSale = $this->createSale();
		$this->createPayment($eSale, MethodLib::ONLINE_CARD, 40.0, Payment::PAID, ['onlineCheckoutId' => 'cs_zztest_'.uniqid(), 'externalId' => 'pi_zztest_paid']);

		$this->assertSaved($this->send($eSale, $this->addLine($this->openPanel($eSale), MethodLib::CASH, '60')));

		$this->assertPayments([
			[MethodLib::ONLINE_CARD, Payment::PAID, 40.0, self::BEFORE],
			[MethodLib::CASH, Payment::PAID, 60.0, self::TODAY],
		], $eSale, 'les espèces ajoutées à côté de la carte en ligne payée');
		$this->assertEquals('pi_zztest_paid', $this->getPayments($eSale)->first()['externalId'], 'la carte en ligne perd son paiement Stripe');
		$this->assertState(\selling\Sale::PAID, 100.0, $eSale);

	}

	/** Le refus dit quoi faire, et ce qu'il dit de faire marche. */
	public function testAddBesideAnOnlinePaymentNotPaidYet(): void {

		$eSale = $this->createSale();
		$this->createPayment($eSale, MethodLib::ONLINE_CARD, NULL, Payment::NOT_PAID, ['onlineCheckoutId' => 'cs_zztest_'.uniqid()]);

		$post = $this->addLine($this->openPanel($eSale), MethodLib::CASH, '60');

		$this->assertRefused('Payment::method.onlineWaiting', $this->send($eSale, $post));
		$this->assertPayments([[MethodLib::ONLINE_CARD, Payment::NOT_PAID, NULL, NULL]], $eSale, 'après le refus');

		$post['method'][0] = (string)$this->getMethod(MethodLib::CHECK)['id'];
		$post['amountIncludingVat'][0] = '40';
		$post['paidAt'][0] = self::TODAY;

		$this->assertSaved($this->send($eSale, $post));

		$this->assertPayments([
			[MethodLib::CHECK, Payment::PAID, 40.0, self::TODAY],
			[MethodLib::CASH, Payment::PAID, 60.0, self::TODAY],
		], $eSale, 'la carte en ligne changée en chèque');

	}

	/** Une carte en ligne en échec ne laisse au panneau que sa suppression, après laquelle la vente se règle autrement. */
	public function testAnOnlineFailureIsReplaced(): void {

		$eSale = $this->createSale();
		$this->createPayment($eSale, MethodLib::ONLINE_CARD, NULL, Payment::NOT_PAID, ['onlineCheckoutId' => 'cs_zztest_'.uniqid(), 'externalId' => 'pi_zztest_failed']);

		$this->assertTrue(PaymentOnlineLib::failByPaymentIntentId(\selling\SaleLib::getById($eSale['id']), 'pi_zztest_failed'), 'le décor ne met pas la carte en échec');
		$this->assertState(\selling\Sale::FAILED, NULL, $eSale);

		$this->assertTrue($this->replayPage('selling/sale', 'doDeletePaymentCollection', 'POST', \user\ConnectionLib::getOnline(), ['id' => (string)$eSale['id']]) instanceof \ReloadAction, 'la carte en échec ne se supprime pas');
		$this->assertPayments([], $eSale, 'après la suppression');

		$post = $this->openPanel($eSale);
		$post['method'][0] = (string)$this->getMethod(MethodLib::CHECK)['id'];
		$post['status'][0] = Payment::PAID;
		$post['amountIncludingVat'][0] = '100';
		$post['paidAt'][0] = self::TODAY;

		$this->assertSaved($this->send($eSale, $post));

		$this->assertPayments([[MethodLib::CHECK, Payment::PAID, 100.0, self::TODAY]], $eSale, 'le chèque qui remplace la carte en échec');
		$this->assertState(\selling\Sale::PAID, 100.0, $eSale);

	}

	/**
	 * Une carte refusée en ligne, réglée ensuite par un autre moyen par l'API, garde l'identifiant du refus. Ce règlement
	 * se corrige encore, et celui que le prestataire a encaissé reste figé.
	 */
	public function testAnOnlineFailurePaidOtherwiseStaysCorrectable(): void {

		foreach([
			[MethodLib::CASH, TRUE, TRUE],
			[MethodLib::CARD, TRUE, TRUE],
			[MethodLib::CARD, FALSE, FALSE],
			[MethodLib::ONLINE_CARD, TRUE, FALSE],
		] as [$fqn, $hasPage, $isCorrectable]) {

			$case = $fqn.($hasPage ? ' avec page' : ' sans page');

			$eSale = $this->createSale();
			$ePayment = $this->createPayment($eSale, $fqn, 100.0, Payment::PAID, [
				'onlineCheckoutId' => $hasPage ? 'cs_zztest_'.uniqid() : NULL,
				'externalId' => 'pi_zztest_'.uniqid(),
			]);

			$ePaymentRead = PaymentLib::getById($ePayment['id']);

			$this->assertEquals($isCorrectable, $ePaymentRead->acceptUpdate(), $case.' : modification');
			$this->assertEquals($isCorrectable, $ePaymentRead->acceptDelete(), $case.' : suppression');

			if($isCorrectable) {

				$post = $this->openPanel($eSale);
				$post['amountIncludingVat'][0] = '60';

				$this->assertSaved($this->send($eSale, $post), $case);
				$this->assertPayments([[$fqn, Payment::PAID, 60.0, $ePaymentRead['paidAt']]], $eSale, $case);

			}

		}

	}

	public function testTheStateIsRightToTheCent(): void {

		foreach([
			'33.33' => [\selling\Sale::PARTIAL_PAID, 99.99],
			'33.34' => [\selling\Sale::PAID, 100.0],
			'33.35' => [\selling\Sale::OVERPAID, 100.01],
		] as $amount => [$status, $total]) {

			$eSale = $this->createSale();
			$this->createPayment($eSale, MethodLib::CHECK, 33.33);
			$this->createPayment($eSale, MethodLib::TRANSFER, 33.33);

			$this->assertSaved($this->send($eSale, $this->addLine($this->openPanel($eSale), MethodLib::CASH, (string)$amount)));
			$this->assertState($status, $total, $eSale, 'troisième règlement de '.$amount.' €');

		}

	}

	/** Ouvrir le panneau et enregistrer sans rien toucher ne perd ni un règlement ni son montant. */
	public function testThePanelSavedUntouchedKeepsThePayment(): void {

		foreach([fn(float $price) => $this->createSale(price: $price), fn(float $price) => $this->createInvoice($price)] as $create) {

			$eElement = $create(100.0);
			$case = $eElement->getModule();

			$ePayment = $this->createPayment($eElement, MethodLib::TRANSFER, 40.0, Payment::NOT_PAID);

			$this->assertSaved($this->send($eElement, $this->openPanel($eElement)), $case.', non payé');
			$this->assertPayments([[MethodLib::TRANSFER, Payment::NOT_PAID, 40.0, NULL]], $eElement, $case.', non payé avec un montant');
			$this->assertEquals([$ePayment['id']], $this->getPayments($eElement)->getIds(), $case.', non payé : le règlement est recréé');
			$this->assertState($eElement::NOT_PAID, NULL, $eElement, $case.', non payé');

			// Une pièce à 0 € dite payée par « Payé », qui date du jour son règlement attendu
			$eElement = $create(0.0);
			$this->createPayment($eElement, MethodLib::CASH, NULL, Payment::NOT_PAID);
			PaymentTransactionLib::updatePaid(($eElement instanceof \selling\Invoice) ? \selling\InvoiceLib::getById($eElement['id']) : \selling\SaleLib::getById($eElement['id']));
			$this->assertPayments([[MethodLib::CASH, Payment::PAID, 0.0, self::TODAY]], $eElement, $case.', décor à 0 €');

			$ids = $this->getPayments($eElement)->getIds();

			$this->assertSaved($this->send($eElement, $this->openPanel($eElement)), $case.', payé à 0 €');
			$this->assertPayments([[MethodLib::CASH, Payment::PAID, 0.0, self::TODAY]], $eElement, $case.', payé à 0 €');
			$this->assertEquals($ids, $this->getPayments($eElement)->getIds(), $case.', payé à 0 € : le règlement est recréé');
			$this->assertState($eElement::PAID, 0.0, $eElement, $case.', payé à 0 €');

		}

	}

	/** Un état de paiement qui ne suit plus les règlements se corrige en enregistrant le panneau sans rien toucher. */
	public function testThePanelSavedUntouchedRecalculatesTheState(): void {

		foreach([
			'payé' => [Payment::PAID, 100.0, self::BEFORE, \selling\Sale::PAID, 100.0],
			'non payé avec un montant' => [Payment::NOT_PAID, 40.0, NULL, \selling\Sale::NOT_PAID, NULL],
			'payé à 0 €, la vente en vaut 100' => [Payment::PAID, 0.0, self::BEFORE, \selling\Sale::NOT_PAID, NULL],
		] as $case => [$status, $amount, $paidAt, $state, $paid]) {

			$eSale = $this->createSale();
			$this->createPayment($eSale, MethodLib::CHECK, $amount, $status);

			// Par le modèle : le produit recalcule l'état à chaque règlement, et le cas veut celui qui ne le suit plus
			\selling\Sale::model()->update($eSale, ['paymentStatus' => \selling\Sale::PARTIAL_PAID, 'paymentAmount' => 60.0]);
			$this->assertState(\selling\Sale::PARTIAL_PAID, 60.0, $eSale, $case.', décor');

			$this->assertSaved($this->send($eSale, $this->openPanel($eSale)), $case);
			$this->assertPayments([[MethodLib::CHECK, $status, $amount, $paidAt]], $eSale, $case);
			$this->assertState($state, $paid, $eSale, $case);

		}

	}

	/** Une vente offerte puis complétée : son règlement à 0 € reste à côté de celui qui la règle. */
	public function testAddBesideAPaymentAtZero(): void {

		$eSale = $this->createSale();
		$this->createPayment($eSale, MethodLib::CASH, 0.0);

		$this->assertSaved($this->send($eSale, $this->addLine($this->openPanel($eSale), MethodLib::CHECK, '100')));

		$this->assertPayments([
			[MethodLib::CASH, Payment::PAID, 0.0, self::BEFORE],
			[MethodLib::CHECK, Payment::PAID, 100.0, self::TODAY],
		], $eSale, 'le chèque ajouté à côté du règlement à 0 €');
		$this->assertState(\selling\Sale::PAID, 100.0, $eSale);

	}

	/** Deux personnes ouvrent le panneau et ajoutent chacune un règlement : aucun des deux ne doit disparaitre sans un mot. */
	public function testAPaymentAddedSinceThePanelOpenedIsNotErased(): void {

		$eSale = $this->createSale();
		$this->createPayment($eSale, MethodLib::CHECK, 40.0);

		$post = $this->openPanel($eSale);

		$this->assertSaved($this->send($eSale, $this->addLine($this->openPanel($eSale), MethodLib::TRANSFER, '20')));

		$this->assertRefused('Payment::concurrent', $this->send($eSale, $this->addLine($post, MethodLib::CASH, '30')));

		$amounts = $this->getPayments($eSale)->getColumn('amountIncludingVat');

		$this->assertTrue(in_array(20.0, array_map(floatval(...), $amounts), TRUE), 'le virement de 20 € ajouté par une autre personne est effacé par l\'envoi d\'un panneau ouvert avant lui, règlements restants : '.json_encode(array_values($amounts)));

	}

	public function testAPaymentReconciledSinceThePanelOpenedIsRefused(): void {

		$eSale = $this->createSale();
		$ePaymentTransfer = $this->createPayment($eSale, MethodLib::TRANSFER, 40.0);

		$post = $this->openPanel($eSale);
		$post['amountIncludingVat'][0] = '50';

		$this->reconcile($ePaymentTransfer);

		$this->assertRefused('Payment::notUpdatable', $this->send($eSale, $this->addLine($post, MethodLib::CASH, '30')));
		$this->assertPayments([[MethodLib::TRANSFER, Payment::PAID, 40.0, self::BEFORE]], $eSale, 'après le refus');

		$this->assertSaved($this->send($eSale, $this->addLine($this->openPanel($eSale), MethodLib::CASH, '30')));
		$this->assertState(\selling\Sale::PARTIAL_PAID, 70.0, $eSale, 'panneau rouvert');

	}

	public function testTheSameSendTwiceWritesOnce(): void {

		$eSale = $this->createSale();
		$this->createPayment($eSale, MethodLib::CHECK, 40.0);

		$post = $this->addLine($this->openPanel($eSale), MethodLib::TRANSFER, '60');

		$this->assertSaved($this->send($eSale, $post));
		$this->assertRefused('Payment::concurrent', $this->send($eSale, $post));

		$this->assertPayments([
			[MethodLib::CHECK, Payment::PAID, 40.0, self::BEFORE],
			[MethodLib::TRANSFER, Payment::PAID, 60.0, self::TODAY],
		], $eSale, 'le même envoi deux fois');
		$this->assertState(\selling\Sale::PAID, 100.0, $eSale);

	}

	public function testAFutureDateIsRefused(): void {

		$eSale = $this->createSale();
		$this->createPayment($eSale, MethodLib::CHECK, 40.0);

		$post = $this->addLine($this->openPanel($eSale), MethodLib::TRANSFER, '60');
		$post['amountIncludingVat'][0] = '10';
		$post['paidAt'][1] = '2026-06-16';

		$this->assertRefused('Payment::future', $this->send($eSale, $post));
		$this->assertPayments([[MethodLib::CHECK, Payment::PAID, 40.0, self::BEFORE]], $eSale, 'après le refus');

		$post['paidAt'][1] = self::TODAY;

		$this->assertSaved($this->send($eSale, $post));
		$this->assertState(\selling\Sale::PARTIAL_PAID, 70.0, $eSale, 'le même envoi daté du jour');

	}

	/** La vente annulée ou facturée depuis l'ouverture du panneau ne reçoit plus de règlement. */
	public function testAClosedSaleIsRefused(): void {

		foreach([
			'annulée' => [['preparationStatus' => \selling\Sale::CANCELED], ['preparationStatus' => \selling\Sale::DELIVERED]],
			'facturée' => [['invoice' => $this->createInvoice()], ['invoice' => new \selling\Invoice()]],
		] as $case => [$close, $open]) {

			$eSale = $this->createSale();
			$this->createPayment($eSale, MethodLib::CHECK, 40.0);

			$post = $this->addLine($this->openPanel($eSale), MethodLib::TRANSFER, '60');

			// Par le modèle : l'annulation et la facturation déplaceraient aussi les règlements, et le cas n'éprouve que la garde
			\selling\Sale::model()->update($eSale, $close);

			$thrown = $this->send($eSale, $post);

			$this->assertRefused('Payment::concurrent', $thrown);
			$this->assertPayments([[MethodLib::CHECK, Payment::PAID, 40.0, self::BEFORE]], $eSale, 'vente '.$case);

			\selling\Sale::model()->update($eSale, $open);

			$this->assertSaved($this->send($eSale, $post), 'témoin, vente qui n\'est plus '.$case);

		}

	}

	/** La facture annulée depuis l'ouverture du panneau, ou d'acompte, ne reçoit pas de règlement par ce panneau. */
	public function testAClosedInvoiceIsRefused(): void {

		foreach([
			'annulée' => [['status' => \selling\Invoice::CANCELED], ['status' => \selling\Invoice::GENERATED]],
			'd\'acompte' => [['profile' => \selling\Invoice::DEPOSIT], ['profile' => \selling\Invoice::FINAL]],
		] as $case => [$close, $open]) {

			$eInvoice = $this->createInvoice();
			$this->createPayment($eInvoice, MethodLib::CHECK, 40.0);

			$post = $this->addLine($this->openPanel($eInvoice), MethodLib::TRANSFER, '60');

			// Par le modèle : l'annulation déplacerait aussi les règlements, et le cas n'éprouve que la garde
			\selling\Invoice::model()->update($eInvoice, $close);

			$this->assertRefused('Payment::concurrent', $this->send($eInvoice, $post));
			$this->assertPayments([[MethodLib::CHECK, Payment::PAID, 40.0, self::BEFORE]], $eInvoice, 'facture '.$case);

			\selling\Invoice::model()->update($eInvoice, $open);

			$this->assertSaved($this->send($eInvoice, $post), 'témoin, facture qui n\'est plus '.$case);

		}

	}

	/** Le règlement noté par quelqu'un d'autre ferme « Ne sera pas payée » et la suppression, que l'écran resté ouvert propose encore. */
	public function testALateGestureIsRefused(): void {

		foreach(['doUpdateNeverPaid', 'doDeletePaymentCollection'] as $route) {

			foreach([$this->createSale(), $this->createInvoice()] as $eElement) {

				$case = $route.', '.$eElement->getModule();

				$this->createPayment($eElement, MethodLib::CHECK, 40.0);

				$this->assertRefused('Payment::concurrent', $this->sendGesture($eElement, $route));
				$this->assertPayments([[MethodLib::CHECK, Payment::PAID, 40.0, self::BEFORE]], $eElement, $case);
				$this->assertState($eElement::PARTIAL_PAID, 40.0, $eElement, $case);

			}

			foreach([$this->createSale(), $this->createInvoice()] as $eElement) {

				$case = 'témoin, '.$route.', '.$eElement->getModule();

				$this->createPayment($eElement, MethodLib::TRANSFER, NULL, Payment::NOT_PAID);

				$this->assertTrue($this->sendGesture($eElement, $route, self::EMAIL_OUTSIDE) instanceof \NotAllowedAction, $case.', compte d\'une autre structure');
				$this->assertEquals(1, $this->getPayments($eElement)->count(), $case.', après le refus');

				$this->assertSaved($this->sendGesture($eElement, $route), $case);
				$this->assertEquals(0, $this->getPayments($eElement)->count(), $case);

			}

		}

	}

	/** Le second envoi de « Ne sera pas payée » n'a plus rien à noter. */
	public function testNeverPaidSentTwiceIsRefused(): void {

		foreach([$this->createSale(), $this->createInvoice()] as $eElement) {

			$this->assertSaved($this->sendGesture($eElement, 'doUpdateNeverPaid'), 'le premier envoi');
			$this->assertState($eElement::NEVER_PAID, NULL, $eElement, 'le premier envoi');

			$this->assertRefused('Payment::concurrent', $this->sendGesture($eElement, 'doUpdateNeverPaid'));
			$this->assertState($eElement::NEVER_PAID, NULL, $eElement, 'le second envoi');

		}

	}

	/** Le trop-perçu disparu depuis l'ouverture du panneau ne reçoit plus de choix. */
	public function testALateOverpaidChoiceIsRefused(): void {

		foreach([$this->createSale(), $this->createInvoice()] as $eElement) {

			$module = $eElement->getModule();
			$name = ($eElement instanceof \selling\Sale) ? 'Sale' : 'Invoice';

			$this->createPayment($eElement, MethodLib::CHECK, 100.0);

			$this->assertRefused($name.'::overpaidAllocation.locked', $this->sendGesture($eElement, 'doUpdateOverpaid', input: ['overpaidAllocation' => $eElement::REFUND]));
			$this->assertEquals(NULL, $this->getOverpaidAllocation($eElement), $module.', réglée au montant juste');

			$this->createPayment($eElement, MethodLib::CHECK, 20.0);

			$this->assertSaved($this->sendGesture($eElement, 'doUpdateOverpaid', input: ['overpaidAllocation' => $eElement::REFUND]), 'témoin, '.$module.', réglée en trop');
			$this->assertEquals($eElement::REFUND, $this->getOverpaidAllocation($eElement), 'témoin, '.$module.', réglée en trop');

		}

	}

	public function testAnotherStructureIsRefused(): void {

		foreach(['sale' => $this->createSale(), 'invoice' => $this->createInvoice()] as $page => $eElement) {

			$this->createPayment($eElement, MethodLib::CHECK, 40.0);

			$post = $this->addLine($this->openPanel($eElement), MethodLib::TRANSFER, '60');

			$thrown = $this->send($eElement, $post, self::EMAIL_OUTSIDE);

			$this->assertTrue($thrown instanceof \NotAllowedAction, $page.', compte d\'une autre structure : '.$this->describeThrown($thrown));
			$this->assertPayments([[MethodLib::CHECK, Payment::PAID, 40.0, self::BEFORE]], $eElement, $page.', après le refus');

			$this->assertSaved($this->send($eElement, $post), $page.', témoin, compte de la structure');

		}

	}

	public function testThePaymentOfAnotherSaleIsNotChanged(): void {

		$eSale = $this->createSale();
		$eSaleOther = $this->createSale();

		$this->createPayment($eSale, MethodLib::CHECK, 40.0);
		$ePaymentOther = $this->createPayment($eSaleOther, MethodLib::CHECK, 25.0);

		$post = $this->openPanel($eSale);
		$post['payment'][0] = (string)$ePaymentOther['id'];
		$post['amountIncludingVat'][0] = '99';

		$this->send($eSale, $post);

		$this->assertPayments([[MethodLib::CHECK, Payment::PAID, 25.0, self::BEFORE]], $eSaleOther, 'la vente dont le règlement est posté sous une autre');
		$this->assertEquals($ePaymentOther['id'], $this->getPayments($eSaleOther)->first()['id'] ?? NULL, 'son règlement est remplacé');
		$this->assertState(\selling\Sale::PARTIAL_PAID, 25.0, $eSaleOther);

	}

	/**
	 * Les champs du panneau tels que le navigateur les posterait, rangés par nom puis par position. Le gabarit caché de
	 * « Ajouter un autre paiement » en est séparé sous `new`, et `send()` le remet en dernier.
	 */
	private function openPanel(\selling\Sale|\selling\Invoice $eElement): array {

		$thrown = $this->replayPage(self::getPage($eElement), 'updatePayment', 'GET', \user\ConnectionLib::getOnline(), ['id' => (string)$eElement['id']]);

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception('Le panneau ne s\'ouvre pas : '.$this->describeThrown($thrown));
		}

		$e = $this->getElementReplayed();

		$document = new \DOMDocument();

		$errors = libxml_use_internal_errors(TRUE);
		$document->loadHTML('<?xml encoding="UTF-8">'.new PaymentTransactionUi()->getPaymentForm($e, new \Collection()));
		libxml_clear_errors();
		libxml_use_internal_errors($errors);

		$post = array_fill_keys(self::FIELDS, []) + ['new' => []];

		foreach(new \DOMXPath($document)->query('//input[@name] | //select[@name]') as $field) {

			// L'empreinte des règlements à l'ouverture, que le navigateur renvoie telle quelle
			if($field->getAttribute('name') === 'paymentState') {
				$post['paymentState'] = $field->getAttribute('value');
				continue;
			}

			if(preg_match('/^(\w+)\[(\d*)\]$/', $field->getAttribute('name'), $match) === 0) {
				continue;
			}

			$value = ($field->nodeName === 'select') ? self::getSelected($field) : $field->getAttribute('value');

			if($match[2] === '') {
				$post['new'][$match[1]] = $value;
			} else {
				$post[$match[1]][(int)$match[2]] = $value;
			}

		}

		if(array_diff(self::FIELDS, array_keys($post['new'])) !== []) {
			throw new \Exception('Le gabarit du panneau n\'a plus ses champs : '.json_encode($post['new']));
		}

		return $post;

	}

	private static function getSelected(\DOMElement $select): string {

		$options = $select->getElementsByTagName('option');

		foreach($options as $option) {
			if($option->hasAttribute('selected')) {
				return $option->getAttribute('value');
			}
		}

		return ($options->length > 0) ? $options->item(0)->getAttribute('value') : '';

	}

	/** « Ajouter un autre paiement » (`Payment.add()`) : le gabarit recopié en dernière ligne, puis le moyen, le montant et « Aujourd'hui ». */
	private function addLine(array $post, string $fqn, string $amount): array {

		$position = max([-1, ...array_keys($post['amountIncludingVat'])]) + 1;

		foreach($post['new'] as $name => $value) {
			$post[$name][$position] = $value;
		}

		$post['method'][$position] = (string)$this->getMethod($fqn)['id'];
		$post['amountIncludingVat'][$position] = $amount;
		$post['paidAt'][$position] = self::TODAY;

		return $post;

	}

	private function send(\selling\Sale|\selling\Invoice $eElement, array $post, string $email = self::EMAIL_SELLER): \Throwable {

		$input = ['id' => (string)$eElement['id'], 'origin' => '', 'paymentState' => $post['paymentState']];

		foreach($post['new'] as $name => $value) {
			$input[$name] = $post[$name];
			$input[$name][] = $value;
		}

		return $this->replayPage(self::getPage($eElement), 'doUpdatePaymentCollection', 'POST', $this->getUser($email), $input);

	}

	/** Un geste sans panneau, posté avec le seul identifiant de la vente ou de la facture. */
	private function sendGesture(\selling\Sale|\selling\Invoice $eElement, string $route, string $email = self::EMAIL_SELLER, array $input = []): \Throwable {
		return $this->replayPage(self::getPage($eElement), $route, 'POST', $this->getUser($email), ['id' => (string)$eElement['id']] + $input);
	}

	private function getOverpaidAllocation(\selling\Sale|\selling\Invoice $eElement): ?string {

		return $eElement->model()
			->select('overpaidAllocation')
			->whereId($eElement['id'])
			->get()['overpaidAllocation'];

	}

	private static function getPage(\selling\Sale|\selling\Invoice $eElement): string {
		return ($eElement instanceof \selling\Invoice) ? 'selling/invoice' : 'selling/sale';
	}

	private function assertSaved(\Throwable $thrown, string $case = ''): void {
		$this->assertTrue($thrown instanceof \ReloadAction, $case.' l\'envoi n\'est pas enregistré : '.$this->describeThrown($thrown));
	}

	private function assertRefused(string $failName, \Throwable $thrown): void {

		$fails = ($thrown instanceof \FailAction) ? array_map(fn(array $fail) => $fail[1], $thrown->getFailWatch()->get()) : [];

		$this->assertEquals([$failName], array_values($fails), 'le refus attendu est '.$failName.', reçu : '.$this->describeThrown($thrown));

	}

	/** @param array $expected Le moyen, l'état, le montant et la date de chaque règlement, dans l'ordre de leur création */
	private function assertPayments(array $expected, \selling\Sale|\selling\Invoice $eElement, string $case): void {

		$payments = [];

		foreach($this->getPayments($eElement) as $ePayment) {
			$payments[] = [
				$ePayment['method']['fqn'],
				$ePayment['status'],
				($ePayment['amountIncludingVat'] === NULL) ? NULL : (float)$ePayment['amountIncludingVat'],
				$ePayment['paidAt'],
			];
		}

		$this->assertEquals($expected, $payments, $case.' : '.json_encode($payments));

	}

	private function assertState(string $status, ?float $amount, \selling\Sale|\selling\Invoice $eElement, string $case = ''): void {

		$e = $eElement->model()
			->select(['paymentStatus', 'paymentAmount'])
			->whereId($eElement['id'])
			->get();

		$state = [$e['paymentStatus'], ($e['paymentAmount'] === NULL) ? NULL : (float)$e['paymentAmount']];

		$this->assertEquals([$status, $amount], $state, $case.' état et montant réglé : '.json_encode($state));

	}

	private function getPayments(\selling\Sale|\selling\Invoice $eElement): \Collection {

		return Payment::model()
			->select(['id', 'method' => ['fqn'], 'methodName', 'status', 'amountIncludingVat', 'paidAt', 'cashflow', 'externalId'])
			->whereSale($eElement, if: $eElement instanceof \selling\Sale)
			->whereInvoice($eElement, if: $eElement instanceof \selling\Invoice)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	private function createPayment(\selling\Sale|\selling\Invoice $eElement, string $fqn, ?float $amount, string $status = Payment::PAID, array $properties = []): Payment {

		$ePayment = new Payment([
			'method' => $this->getMethod($fqn),
			'status' => $status,
			'amountIncludingVat' => $amount,
			'paidAt' => ($status === Payment::PAID) ? self::BEFORE : NULL,
		] + $properties);

		PaymentTransactionLib::createForTransaction(
			($eElement instanceof \selling\Invoice) ? \selling\InvoiceLib::getById($eElement['id']) : \selling\SaleLib::getById($eElement['id']),
			$ePayment
		);

		return $ePayment;

	}

	/** Le rapprochement bancaire écrit par le produit, sur une ligne de banque que rien ne relit ici. */
	private function reconcile(Payment $ePayment): void {

		$ePaymentRead = PaymentLib::getById($ePayment['id']);
		$ePaymentRead['sale'] = \selling\SaleLib::getById($ePaymentRead['sale']['id']);

		PaymentTransactionLib::updateCashflow($ePaymentRead, self::getCashflow());

	}

	private static function getCashflow(): \bank\Cashflow {
		return new \bank\Cashflow(['id' => 4000000001, 'date' => self::BEFORE]);
	}

	private function getStructure(): \structure\Structure {
		return \structure\StructureLib::getById(self::STRUCTURE);
	}

	private function getUser(string $email): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get();

	}

	private function getMethod(string $fqn): Method {

		$eMethod = MethodLib::getByFqn($this->getStructure(), $fqn);

		if($eMethod->notEmpty()) {
			return $eMethod;
		}

		$eMethod = new Method([
			'structure' => $this->getStructure(),
			'fqn' => $fqn,
			'name' => 'Moyen du décor '.$fqn,
			'online' => ($fqn === MethodLib::ONLINE_CARD),
			'status' => Method::ACTIVE,
		]);

		MethodLib::create($eMethod);

		return $eMethod;

	}

	private function createCustomer(): \selling\Customer {

		$eCustomer = new \selling\Customer([
			'structure' => $this->getStructure(),
			'type' => \selling\Customer::PRIVATE,
			'destination' => \selling\Customer::INDIVIDUAL,
			'name' => 'Client du règlement changé '.uniqid(),
			'firstName' => 'Décor',
			'lastName' => 'Règlement',
			'email' => '',
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		// Sans build() : le décor veut un client tel quel, sans formulaire à valider
		\selling\CustomerLib::create($eCustomer);

		return \selling\CustomerLib::getById($eCustomer['id']);

	}

	/** Une vente livrée d'un seul article. */
	private function createSale(\selling\Customer $eCustomer = new \selling\Customer(), float $price = 100.0): \selling\Sale {

		if($eCustomer->empty()) {
			$eCustomer = $this->createCustomer();
		}

		$eSale = new \selling\Sale([
			'structure' => $this->getStructure(),
			'profile' => \selling\Sale::SALE,
			'customer' => $eCustomer,
			'type' => $eCustomer['type'],
			'taxes' => \selling\Sale::INCLUDING,
			'hasVat' => TRUE,
			'vatApplication' => \selling\Sale::NORMAL,
			'preparationStatus' => \selling\Sale::DELIVERED,
			'deliveredAt' => self::BEFORE,
			'shop' => new \shop\Shop(),
			'shopDate' => new \shop\Date(),
		]);

		\selling\SaleLib::create($eSale);

		$input = [];

		foreach(['product' => '', 'nature' => \selling\Item::GOOD, 'organic' => \product\Product::NO, 'qualities' => [], 'name' => 'Panier du décor', 'packaging' => '', 'locked' => \selling\Item::PRICE, 'unit' => '', 'unitPrice' => $price, 'unitPriceDiscount' => '', 'number' => 1, 'price' => '', 'vatRate' => 5.5] as $property => $value) {
			$input[$property][0] = $value;
		}

		$eSale = \selling\SaleLib::getById($eSale['id']);

		\selling\ItemLib::createCollection($eSale, \selling\ItemLib::buildFromInput($eSale, $input, TRUE));

		$eSale = \selling\SaleLib::getById($eSale['id']);

		if((float)$eSale['priceIncludingVat'] !== $price) {
			throw new \Exception('La vente du décor ne coute pas '.$price.' € : '.$eSale['priceIncludingVat']);
		}

		return $eSale;

	}

	private function createInvoice(float $price = 100.0): \selling\Invoice {

		$eCustomer = $this->createCustomer();
		$eSale = $this->createSale($eCustomer, $price);

		$eInvoice = new \selling\Invoice([
			'structure' => $this->getStructure(),
			'customer' => $eCustomer,
			'number' => 'DECOR-'.uniqid(),
			'profile' => \selling\Invoice::FINAL,
			'sales' => [$eSale['id']],
			'taxes' => \selling\Invoice::INCLUDING,
			'hasVat' => FALSE,
			'vatByRate' => [],
			'vat' => 0.0,
			'priceExcludingVat' => $price,
			'priceIncludingVat' => $price,
			'netPriceIncludingVat' => $price,
			'paymentCondition' => 'Conditions du décor',
			'header' => 'En-tête du décor',
			'footer' => 'Pied du décor',
			'status' => \selling\Invoice::GENERATED,
			'date' => self::BEFORE,
		]);

		// Par le modèle : `InvoiceLib::createFinal()` fabriquerait aussi le PDF et le numéro, qui n'ont rien à voir ici
		\selling\Invoice::model()->insert($eInvoice);
		\selling\Sale::model()->update($eSale, ['invoice' => $eInvoice]);

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

}
?>
