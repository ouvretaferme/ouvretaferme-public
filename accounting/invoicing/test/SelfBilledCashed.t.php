<?php
namespace invoicing;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * L'autofacture que la structure émet est un achat : la régler ne déclare aucun encaissement à la plateforme (fr:212), et son
 * règlement s'enregistre comme les autres. La facture de vente (380), payée, corrigée et supprimée par les mêmes gestes, déclare
 * le sien : la plateforme du cas reçoit donc bien ce qui part.
 *
 * Avant le 2026-12-29, ce règlement se déclarait. Ce qui est déjà parti ne se corrige ni ne se retire, et ce qui attendait en
 * file ne part plus. Le cas fabrique cet état par le produit : la facture est payée en 380, puis change de type.
 *
 * La plateforme est une déclaration du test, qui garde ce qu'on lui envoie : aucun appel à Super PDP. Le cahier de caisse ne
 * propose pas une autofacture émise ; la déclaration qu'il partage avec le lien de paiement et le paiement en ligne est
 * appelée seule.
 *
 * Lancement : dev/test package=invoicing file=SelfBilledCashed
 */
class SelfBilledCashedTest extends \bank\BankFixtureTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F2;

	const EMAIL_ADMIN = 'decor.f2.admin@example.org';

	const AMOUNT = 120.0;

	/** Un règlement partiel : une facture réglée en entier n'ouvre plus son panneau (`Invoicing::acceptUpdatePayment()`). */
	const AMOUNT_PARTIAL = 50.0;

	const AMOUNT_CORRECTED = 80.0;

	/** Ce que la plateforme du cas a reçu, dans l'ordre : le statut et le montant. */
	private array $sent = [];

	private int $partnerConnected;

	/** La connexion à la plateforme est-elle valide ? Expirée, ce qui est à déclarer attend en file. */
	private bool $isConnected = TRUE;

	public function init(): void {

		parent::init();

		// Le rapprochement et la plateforme lisent la structure connectée
		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(static::STRUCTURE)
			->get();

		\structure\Structure::setConnected($this->eStructure);

	}

	public function setUp(): void {

		parent::setUp();

		// Une structure sans facturation électronique ne retire aucun encaissement (`PaymentObserverLib::paymentsRemoved()`)
		\structure\FeatureLib::updateFeature($this->eStructure, 'hasPdp', TRUE);
		\structure\FeatureLib::forgetAll();

		$this->sent = [];
		$this->isConnected = TRUE;
		$this->partnerConnected = random_int(900000000, 999999999);

		$operations = array_fill_keys(PlatformLib::OPERATIONS, fn() => NULL);
		$operations['getValidPartner'] = fn(): ?int => $this->isConnected ? $this->partnerConnected : NULL;
		$operations['isConnectedPartner'] = fn(int $partner): bool => ($partner === $this->partnerConnected);
		$operations['sendEvent'] = function(int $partnerId, string $status, array $options): array {
			$this->sent[] = [$status, round(array_sum(array_column($options['reported_data'], 'amount')), 2)];
			return ['id' => 970000000 + count($this->sent)];
		};

		new \ReflectionProperty(PlatformLib::class, 'platform')->setValue(NULL, $operations);

	}

	public function tearDown(): void {

		new \ReflectionProperty(PlatformLib::class, 'platform')->setValue(NULL, NULL);

		parent::tearDown();

		// `Structure::conf()` garde ce que `setUp()` a posé dans la transaction
		\structure\FeatureLib::forgetAll();

	}

	/** Un débit rapproché de l'autofacture depuis la page de la banque, puis un crédit rapproché de la facture de vente. */
	public function testReconcilingFromTheBankDeclaresNothing(): void {

		foreach([
			'autofacture' => [389, \bank\Cashflow::DEBIT, []],
			'autofacture d\'affacturage' => [501, \bank\Cashflow::DEBIT, []],
			'facture de vente' => [380, \bank\Cashflow::CREDIT, [[InvoicingSetting::STATUS_CASHED, self::AMOUNT]]],
		] as $case => [$type, $flow, $expected]) {

			$eInvoicing = $this->createInvoicing($type);
			$eCashflow = $this->createBankCashflow($flow, self::AMOUNT, 'Virement');

			$this->sent = [];

			$thrown = $this->replayPage('bank/reconciliation', 'doCreate', 'POST', \user\UserLib::getByEmail(self::EMAIL_ADMIN), [
				'structure' => (string)$this->eStructure['id'],
				'cashflow' => (string)$eCashflow['id'],
				'thirdParty' => (string)$this->getThirdParty()['id'],
				'documents' => ['invoicing-'.$eInvoicing['id']],
				'document' => ['invoicing-'.$eInvoicing['id']],
				'source' => 'invoicing',
				'invoicing' => (string)$eInvoicing['id'],
				'paymentMethod' => (string)$this->getMethod()['id'],
				'amount' => (string)self::AMOUNT,
			]);

			$this->assertPaid($eInvoicing, self::AMOUNT, $case.' ('.$this->describeThrown($thrown).')');
			$this->assertEquals(1, \bank\Reconciliation::model()->whereCashflow($eCashflow)->whereInvoicing($eInvoicing)->count(), $case.' : l\'opération est rapprochée');
			$this->assertEquals($expected, $this->sent, $case.' : ce que la plateforme reçoit');

		}

	}

	/** Le règlement noté à la main sur la fiche, pour chaque type d'autofacture et pour chaque autre type. */
	public function testPayingByHandDeclaresOnlyASale(): void {

		foreach([261, 389, 471, 473, 500, 501, 502] as $type) {

			$eInvoicing = $this->createInvoicing($type);
			$this->pay($eInvoicing, self::AMOUNT);

			$this->assertPaid($eInvoicing, self::AMOUNT, 'autofacture '.$type);
			$this->assertEquals([[], 0], [$this->sent, $this->getEvents($eInvoicing)->count()], 'autofacture '.$type.' : rien ne part ni n\'attend');

		}

		// 999 n'est pas un type de la norme
		foreach([380, 381, 386, 999, NULL] as $type) {

			$eInvoicing = $this->createInvoicing($type);
			$this->sent = [];
			$this->pay($eInvoicing, self::AMOUNT);

			$this->assertPaid($eInvoicing, self::AMOUNT, 'type '.var_export($type, TRUE));
			$this->assertEquals([[InvoicingSetting::STATUS_CASHED, self::AMOUNT]], $this->sent, 'type '.var_export($type, TRUE).' : l\'encaissement se déclare');

		}

	}

	/** Un règlement que la plateforme n'a jamais reçu : le corriger le déclare sur une vente, jamais sur une autofacture. */
	public function testCorrectingAPaymentNeverDeclared(): void {

		foreach([389 => [], 380 => [[InvoicingSetting::STATUS_CASHED, self::AMOUNT_CORRECTED]]] as $type => $expected) {

			$eInvoicing = $this->createInvoicing($type);
			$this->pay($eInvoicing, self::AMOUNT_PARTIAL);

			// Sans Lib : le règlement d'une vente que rien n'a déclaré, comme ceux d'avant la file
			OutgoingEvent::model()->whereInvoicing($eInvoicing)->delete();
			\payment\Payment::model()->update($this->getPayment($eInvoicing), ['partnerId' => NULL]);

			$this->sent = [];
			$this->pay($eInvoicing, self::AMOUNT_CORRECTED, $this->getPayment($eInvoicing));

			$this->assertPaid($eInvoicing, self::AMOUNT_CORRECTED, $type.' corrigée');
			$this->assertEquals($expected, $this->sent, $type.' : ce que la correction déclare');

		}

	}

	/** L'encaissement parti à tort avant le 2026-12-29 : le règlement se corrige sans rien envoyer. */
	public function testAPaymentDeclaredBeforeIsCorrectedSilently(): void {

		$eInvoicing = $this->createDeclared(389, 'corrigée');

		$this->pay($eInvoicing, self::AMOUNT_CORRECTED, $this->getPayment($eInvoicing));

		$this->assertPaid($eInvoicing, self::AMOUNT_CORRECTED, 'corrigée');
		$this->assertEquals([], $this->sent, 'la correction n\'envoie rien');

		$this->deleteFromPage($eInvoicing);

		$this->assertEquals([0, []], [$this->getPayments($eInvoicing)->count(), $this->sent], 'la suppression du règlement corrigé non plus');

	}

	/** Le même se supprime sans retrait, par le bouton de suppression comme par le panneau vidé. Une vente retire le sien. */
	public function testAPaymentDeclaredBeforeIsDeletedSilently(): void {

		foreach(['suppression' => $this->deleteFromPage(...), 'panneau vidé' => $this->removeFromPage(...)] as $gesture => $remove) {

			foreach([389 => [], 380 => [[InvoicingSetting::STATUS_CASHED, -1 * self::AMOUNT_PARTIAL]]] as $type => $expected) {

				$case = $type.', '.$gesture;

				$eInvoicing = $this->createDeclared($type, $case);

				$remove($eInvoicing);

				$this->assertEquals(0, $this->getPayments($eInvoicing)->count(), $case.' : le règlement est supprimé');
				$this->assertEquals($expected, $this->sent, $case.' : ce que la suppression envoie');

			}

		}

	}

	/** L'encaissement qu'une autofacture avait en file ne part pas à la reconnexion, et la liste des ventes ne l'attend plus. */
	public function testAWaitingCashedEventIsDropped(): void {

		foreach([389 => [NULL, [], OutgoingEvent::IGNORED], 380 => [1, [[InvoicingSetting::STATUS_CASHED, self::AMOUNT]], OutgoingEvent::SENT]] as $type => [$waiting, $expected, $status]) {

			$eInvoicing = $this->createInvoicing(380);

			$this->connect(FALSE);
			$this->pay($eInvoicing, self::AMOUNT);

			$this->assertEquals([OutgoingEvent::WAITING], array_values($this->getEvents($eInvoicing)->getColumn('status')), $type.' : témoin, l\'encaissement attend');

			$this->setType($eInvoicing, $type);

			$this->assertEquals($waiting, OutgoingEventLib::getWaitingConnection($this->eStructure)['cashed'] ?? NULL, $type.' : ce que la liste des ventes attend');

			$this->sent = [];
			$this->retry();

			$this->assertEquals($expected, $this->sent, $type.' : ce qui part à la reconnexion');
			$this->assertEquals([$status], array_values($this->getEvents($eInvoicing)->getColumn('status')), $type.' : l\'état de l\'envoi');
			$this->assertPaid($eInvoicing, self::AMOUNT, $type.', après la reconnexion');

		}

	}

	/**
	 * Un règlement noté à la main pendant que la connexion est expirée, puis rapproché depuis la banque : la page n'annonce
	 * l'envoi que pour une vente, celui d'une autofacture étant classé sans suite.
	 */
	public function testReconcilingAWaitingPaymentAnnouncesOnlyASale(): void {

		foreach([
			389 => [\bank\Cashflow::DEBIT, ['bank', 'Reconciliation::created']],
			380 => [\bank\Cashflow::CREDIT, ['invoicing', 'Event::cashedWaiting']],
		] as $type => [$flow, $expected]) {

			$eInvoicing = $this->createInvoicing(380);

			$this->connect(FALSE);
			$this->pay($eInvoicing, self::AMOUNT);

			$this->assertEquals([OutgoingEvent::WAITING], array_values($this->getEvents($eInvoicing)->getColumn('status')), $type.' : témoin, l\'encaissement attend');

			$this->setType($eInvoicing, $type);

			$eCashflow = $this->createBankCashflow($flow, self::AMOUNT, 'Virement');

			$thrown = $this->replayPage('bank/reconciliation', 'doCreate', 'POST', \user\UserLib::getByEmail(self::EMAIL_ADMIN), [
				'structure' => (string)$this->eStructure['id'],
				'cashflow' => (string)$eCashflow['id'],
				'source' => 'invoicing',
				'payment' => (string)$this->getPayment($eInvoicing)['id'],
				'paymentMethod' => (string)$this->getMethod()['id'],
				'amount' => (string)self::AMOUNT,
			]);

			$this->assertTrue($thrown instanceof \ReloadAction, $type.' : la page enregistre : '.$this->describeThrown($thrown));
			$this->assertEquals($expected, array_map(fn(string $property) => new \ReflectionProperty(\ReloadAction::class, $property)->getValue($thrown), ['package', 'fqn']), $type.' : le message affiché');
			$this->assertEquals(1, \bank\Reconciliation::model()->whereCashflow($eCashflow)->whereInvoicing($eInvoicing)->count(), $type.' : l\'opération est rapprochée');
			$this->assertPaid($eInvoicing, self::AMOUNT, $type.', rapprochée');

		}

	}

	/** Le retrait qu'une autofacture avait en file ne part pas non plus. */
	public function testAWaitingWithdrawalIsDropped(): void {

		foreach([389 => [NULL, [], OutgoingEvent::IGNORED], 380 => [1, [[InvoicingSetting::STATUS_CASHED, -1 * self::AMOUNT_PARTIAL]], OutgoingEvent::SENT]] as $type => [$waiting, $expected, $status]) {

			$eInvoicing = $this->createInvoicing(380);
			$this->pay($eInvoicing, self::AMOUNT_PARTIAL);

			$this->connect(FALSE);
			$this->deleteFromPage($eInvoicing);

			$this->assertEquals([OutgoingEvent::SENT, OutgoingEvent::WAITING], array_values($this->getEvents($eInvoicing)->getColumn('status')), $type.' : témoin, le retrait attend');

			$this->setType($eInvoicing, $type);

			$this->assertEquals($waiting, OutgoingEventLib::getWaitingConnection($this->eStructure)['canceled'] ?? NULL, $type.' : ce que la liste des ventes attend');

			$this->sent = [];
			$this->retry();

			$this->assertEquals($expected, $this->sent, $type.' : ce qui part à la reconnexion');
			$this->assertEquals([OutgoingEvent::SENT, $status], array_values($this->getEvents($eInvoicing)->getColumn('status')), $type.' : l\'état des envois');

		}

	}

	/** Le paiement transmis qu'une facture reçue a en file (fr:211) part toujours : la structure y est l'acheteur aussi. */
	public function testAWaitingPaymentSentStillLeaves(): void {

		$eInvoicing = $this->createInvoicing(380, Invoicing::IN);

		// Le montant seul, que la plateforme du cas garde
		OutgoingEventLib::save($eInvoicing, InvoicingSetting::STATUS_PAYMENT_SENT, ['reported_data' => [['amount' => self::AMOUNT]]]);

		$this->retry();

		$this->assertEquals([[InvoicingSetting::STATUS_PAYMENT_SENT, self::AMOUNT]], $this->sent);

	}

	/** Ce qu'appellent le cahier de caisse, le lien de paiement et le paiement en ligne une fois l'argent enregistré. */
	public function testTheOtherPathsDeclareOnlyASale(): void {

		foreach([389 => [], 380 => [[InvoicingSetting::STATUS_CASHED, self::AMOUNT]]] as $type => $expected) {

			$eInvoicing = $this->createInvoicing($type);

			$ePayment = new \payment\Payment([
				'structure' => $this->eStructure,
				'method' => $this->getMethod(),
				'amountIncludingVat' => self::AMOUNT,
				'status' => \payment\Payment::PAID,
				'paidAt' => \Clock::date(),
				'invoicing' => $eInvoicing,
				'invoice' => $eInvoicing['invoice'],
			]);

			\payment\PaymentTransactionLib::addCollection($eInvoicing, new \Collection([$ePayment]));

			$this->sent = [];
			EventLib::addCashEventByPaymentWithoutFail($ePayment, $eInvoicing);

			$this->assertPaid($eInvoicing, self::AMOUNT, (string)$type);
			$this->assertEquals($expected, $this->sent, $type.' : ce que la plateforme reçoit');

		}

	}

	private function assertPaid(Invoicing $eInvoicing, float $amount, string $case): void {

		$eInvoicingPaid = InvoicingLib::getById($eInvoicing['id']);

		$this->assertEquals([1, $amount], [$this->getPayments($eInvoicing)->count(), round($this->getPayments($eInvoicing)->sum('amountIncludingVat'), 2)], $case.' : un règlement est enregistré');
		$this->assertEquals([($amount === self::AMOUNT) ? Invoicing::PAID : Invoicing::PARTIAL_PAID, $amount], [$eInvoicingPaid['paymentStatus'], round($eInvoicingPaid['paymentAmount'], 2)], $case.' : l\'état de paiement de la facture');

	}

	/** Le panneau des règlements de la fiche, posté avec un règlement, neuf ou corrigé. */
	private function pay(Invoicing $eInvoicing, float $amount, \payment\Payment $ePayment = new \payment\Payment()): void {

		$this->postPayments($eInvoicing, [
			'payment' => [$ePayment->empty() ? '' : (string)$ePayment['id'], ''],
			'method' => [(string)$this->getMethod()['id'], ''],
			'status' => [\payment\Payment::PAID, ''],
			'amountIncludingVat' => [(string)$amount, ''],
			'paidAt' => [\Clock::date(), ''],
		]);

	}

	/** Le même panneau, posté sans aucun règlement. */
	private function removeFromPage(Invoicing $eInvoicing): void {
		$this->postPayments($eInvoicing, array_fill_keys(['payment', 'method', 'status', 'amountIncludingVat', 'paidAt'], ['']));
	}

	private function postPayments(Invoicing $eInvoicing, array $input): void {

		$thrown = $this->replayPage('invoicing/invoicing', '/@/invoicing/invoicing:doUpdatePaymentCollection', 'POST', \user\UserLib::getByEmail(self::EMAIL_ADMIN), $input + [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eInvoicing['id'],
		]);

		$this->assertTrue($thrown instanceof \ReloadAction, 'le panneau enregistre : '.$this->describeThrown($thrown));

	}

	/** Le bouton de suppression du règlement, dans le panneau. */
	private function deleteFromPage(Invoicing $eInvoicing): void {

		$thrown = $this->replayPage('payment/payment', 'doDelete', 'POST', \user\UserLib::getByEmail(self::EMAIL_ADMIN), [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$this->getPayment($eInvoicing)['id'],
		]);

		$this->assertTrue($thrown instanceof \ReloadAction, 'le règlement se supprime : '.$this->describeThrown($thrown));

	}

	/** Une facture dont l'encaissement est parti quand le produit le déclarait encore pour ce type. */
	private function createDeclared(int $type, string $case): Invoicing {

		$eInvoicing = $this->createInvoicing(380);

		$this->sent = [];
		$this->pay($eInvoicing, self::AMOUNT_PARTIAL);

		$this->assertEquals([[InvoicingSetting::STATUS_CASHED, self::AMOUNT_PARTIAL]], $this->sent, $case.' : témoin, l\'encaissement est parti');
		$this->assertTrue($this->getPayment($eInvoicing)['partnerId'] !== NULL, $case.' : témoin, le règlement porte l\'identifiant de sa déclaration');

		$this->setType($eInvoicing, $type);
		$this->sent = [];

		return $eInvoicing;

	}

	private function getPayments(Invoicing $eInvoicing): \Collection {
		return \payment\PaymentTransactionLib::getAll(InvoicingLib::getById($eInvoicing['id']));
	}

	private function getPayment(Invoicing $eInvoicing): \payment\Payment {
		return $this->getPayments($eInvoicing)->first();
	}

	/** Les encaissements et les retraits de la facture, dans l'ordre où ils sont nés. */
	private function getEvents(Invoicing $eInvoicing): \Collection {

		return OutgoingEvent::model()
			->select(['id', 'status'])
			->whereInvoicing($eInvoicing)
			->whereStatusCode(InvoicingSetting::STATUS_CASHED)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	private function connect(bool $isConnected): void {

		$this->isConnected = $isConnected;
		PlatformLib::forget($this->eStructure);

	}

	/** La connexion revient, et la tâche de la file passe. */
	private function retry(): void {

		$this->connect(TRUE);
		OutgoingEventLib::releaseWaitingConnection($this->eStructure);
		OutgoingEventLib::retryByTask(new \queue\Task(['reference' => $this->eStructure['id']]));

	}

	/** Sans Lib : aucun geste du produit ne change le type d'une facture. */
	private function setType(Invoicing $eInvoicing, int $type): void {
		Invoicing::model()->update($eInvoicing, ['type' => $type]);
	}

	/** Sans build() : une facture électronique est recopiée de la plateforme, jamais saisie. */
	private function createInvoicing(?int $type, string $direction = Invoicing::OUT): Invoicing {

		$partnerId = random_int(900000000, 999999999);
		$isSeller = new Invoicing(['direction' => $direction, 'type' => $type])->isSeller();

		$eInvoicing = new Invoicing([
			'partnerId' => $partnerId,
			'partner' => $this->partnerConnected,
			'direction' => $direction,
			'processingRule' => InvoicingSetting::PROCESSING_RULE_B2B,
			'profile' => Invoicing::FINAL,
			'number' => 'AI-'.$partnerId,
			'type' => $type,
			'date' => \Clock::date(),
			'status' => Invoicing::SYNCHRONIZED,
			'seller' => $isSeller ? new \thirdParty\ThirdParty() : $this->getThirdParty(),
			'buyer' => $isSeller ? $this->getThirdParty() : new \thirdParty\ThirdParty(),
			'invoice' => new \selling\Invoice(),
			'priceExcludingVat' => self::AMOUNT,
			'priceIncludingVat' => self::AMOUNT,
			'netPriceIncludingVat' => self::AMOUNT,
			'amountDueForPayment' => self::AMOUNT,
			'hasVat' => FALSE,
			'vat' => 0.0,
			'vatByRate' => [['vatRate' => 0.0, 'amount' => self::AMOUNT, 'vat' => 0.0]],
			'pdpStatus' => InvoicingSetting::STATUS_RECEIVED,
			'visible' => TRUE,
			'createdAt' => \Clock::datetime(),
		]);

		InvoicingLib::create($eInvoicing);

		return InvoicingLib::getById($eInvoicing['id']);

	}

}
?>
