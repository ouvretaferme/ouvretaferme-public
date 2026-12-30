<?php
namespace bank;

/**
 * Les propositions de rapprochement d'une facture électronique reçue qui déclare un acompte déjà réglé (BT-113) et
 * un reste dû (BT-115) se cherchent sur ce reste dû, comme la borne du rapprochement (`Reconciliation::getAmountDue()`).
 *
 * Une facture reçue de 1 000 € TTC, dont 300 € d'acompte déjà réglé, est soldée par un règlement de ses 700 € de reste
 * dû (`Invoicing::getRequiredAmount()`, en SQL `InvoicingLib::getRequiredAmountSql()`). Lisaient pourtant le net,
 * 1 000 € :
 * - la recherche des propositions (`SuggestionLib`, depuis l'opération et depuis la facture) et leur confiance ;
 * - le panneau par montant (`ReconciliationLib::getElementsByAmount()`) et la fiche de la facture
 *   (`getCashflowsForInvoicing()`) ;
 * - le geste d'une opération déjà écrite (`getInvoicingsForAccounted()`, `attachInvoicingAccounted()`,
 *   `getInvoicingLeft()`) ;
 * - la reprise d'un règlement en attente (`getPaymentNotReconciliated()`) ;
 * - le droit de recevoir un rapprochement (`Invoicing::acceptReconciliateCashflow()`).
 * Un prélèvement de 700 € n'y trouvait pas la facture, et la facture soldée restait ouverte au rapprochement.
 *
 * Décor : celui de `ReconciliationInvoicingDepositDue`, sur F1, dont l'exercice passe en trésorerie pour le geste d'une
 * opération déjà écrite, comme dans `ReconciliationAccounted`. La facture posée par le modèle comme la synchronisation la
 * recopie, la plateforme remplacée par une déclaration du test qui ne garde rien.
 *
 * Lancement : dev/test package=bank file=SuggestionInvoicingDepositDue
 */
class SuggestionInvoicingDepositDueTest extends BankFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F1;

	const TOTAL = 1000.00;
	const DEPOSIT = 300.00;
	const DUE = 700.00;

	public function init(): void {

		parent::init();

		// La recherche des propositions lit la structure connectée, dont la base de test ne charge que id et version
		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(static::STRUCTURE)
			->get();

		\structure\Structure::setConnected($this->eStructure);

	}

	public function setUp(): void {

		parent::setUp();

		$operations = array_fill_keys(\invoicing\PlatformLib::OPERATIONS, fn() => NULL);
		$operations['isConnectedPartner'] = fn(int $partner): bool => FALSE;

		new \ReflectionProperty(\invoicing\PlatformLib::class, 'platform')->setValue(NULL, $operations);

	}

	public function tearDown(): void {

		new \ReflectionProperty(\invoicing\PlatformLib::class, 'platform')->setValue(NULL, NULL);

		parent::tearDown();

		\structure\FeatureLib::forgetAll();

	}

	/** Depuis l'opération : un prélèvement du reste dû fait naître sa proposition, un prélèvement du net non. */
	public function testCashflowOfTheAmountDueIsSuggested(): void {

		$eInvoicing = $this->createInvoicing();

		$eCashflowDue = $this->createBankCashflow(Cashflow::DEBIT, -1 * self::DUE, 'PRLV SEPA FOURNISSEUR');
		$eCashflowTotal = $this->createBankCashflow(Cashflow::DEBIT, -1 * self::TOTAL, 'PRLV SEPA FOURNISSEUR');

		\preaccounting\SuggestionLib::calculateForCashflow($this->eStructure, $eCashflowDue);
		\preaccounting\SuggestionLib::calculateForCashflow($this->eStructure, $eCashflowTotal);

		$this->assertTrue($this->hasSuggestion($eCashflowDue, $eInvoicing), 'le prélèvement de 700 € propose la facture qui n\'attend que 700 €');
		$this->assertFalse($this->hasSuggestion($eCashflowTotal, $eInvoicing), 'le prélèvement de 1 000 € ne propose pas la facture qui n\'attend que 700 €');

	}

	/** Depuis la facture : la même règle, recalculée quand la facture change. */
	public function testElementFindsTheCashflowOfTheAmountDue(): void {

		$eInvoicing = $this->createInvoicing();

		$eCashflowDue = $this->createBankCashflow(Cashflow::DEBIT, -1 * self::DUE, 'PRLV SEPA FOURNISSEUR');
		$eCashflowTotal = $this->createBankCashflow(Cashflow::DEBIT, -1 * self::TOTAL, 'PRLV SEPA FOURNISSEUR');

		\preaccounting\SuggestionLib::calculateForElement($this->eStructure, $eInvoicing, [$eCashflowDue['id'], $eCashflowTotal['id']]);

		$this->assertTrue($this->hasSuggestion($eCashflowDue, $eInvoicing), 'la facture qui n\'attend que 700 € propose le prélèvement de 700 €');
		$this->assertFalse($this->hasSuggestion($eCashflowTotal, $eInvoicing), 'la facture qui n\'attend que 700 € ne propose pas le prélèvement de 1 000 €');

	}

	/** Réglée de son reste dû, la facture ne reçoit plus de rapprochement ; avant, elle en attend un. */
	public function testSettledInvoicingAcceptsNoMoreCashflow(): void {

		$eInvoicing = $this->createInvoicing();

		$this->assertTrue($this->readInvoicing($eInvoicing)->acceptReconciliateCashflow(), 'la facture qui attend 700 € accepte un rapprochement');
		$this->assertEquals(self::DUE, $this->getInvoicingLeft($eInvoicing), 'la facture d\'une opération déjà écrite attend son reste dû, 700 €');

		$eCashflowDue = $this->createBankCashflow(Cashflow::DEBIT, -1 * self::DUE, 'PRLV SEPA FOURNISSEUR');
		$eReconciliation = ReconciliationLib::createForSuggestion($this->suggest($eCashflowDue, $eInvoicing));

		$eInvoicingRead = $this->readInvoicing($eInvoicing);

		if($this->assertDecorPresent($eReconciliation->notEmpty() and $eInvoicingRead['paymentStatus'] === \invoicing\Invoicing::PAID, 'la proposition du prélèvement de 700 € solde la facture') === FALSE) {
			return;
		}

		$this->assertFalse($eInvoicingRead->acceptReconciliateCashflow(), 'la facture réglée de son reste dû n\'accepte plus de rapprochement');
		$this->assertEquals(0.0, $this->getInvoicingLeft($eInvoicing), 'la facture réglée de son reste dû n\'attend plus rien d\'une opération déjà écrite');

	}

	/**
	 * Une facture arrivée réglée, qui déclare réglé tout son net (BT-113) et un reste dû nul (BT-115), forme de 256 des
	 * 257 factures reçues à acompte de la dev le 21/12/2026 : elle n'est pas soldée par son reste dû, et le prélèvement
	 * de son net reste proposé.
	 */
	public function testPrepaidInvoicingIsSuggestedAtItsNet(): void {

		$eInvoicing = $this->createInvoicing(deposit: self::TOTAL, due: 0.0);

		$eCashflowTotal = $this->createBankCashflow(Cashflow::DEBIT, -1 * self::TOTAL, 'PRLV SEPA FOURNISSEUR');

		\preaccounting\SuggestionLib::calculateForCashflow($this->eStructure, $eCashflowTotal);

		$this->assertEquals(self::TOTAL, $this->readInvoicing($eInvoicing)->getRequiredAmount(), 'la facture arrivée réglée attend son net');
		$this->assertTrue($this->hasSuggestion($eCashflowTotal, $eInvoicing), 'le prélèvement de 1 000 € propose la facture arrivée réglée de 1 000 €');

	}

	/** Le panneau d'un prélèvement de 700 € liste la facture par son montant, celui d'un prélèvement de 1 000 € non. */
	public function testPanelByAmountListsTheInvoicingOfTheAmountDue(): void {

		$eInvoicing = $this->createInvoicing();

		$this->assertTrue($this->isListedByAmount(self::DUE, $eInvoicing), 'le panneau d\'un prélèvement de 700 € liste la facture qui n\'attend que 700 €');
		$this->assertFalse($this->isListedByAmount(self::TOTAL, $eInvoicing), 'le panneau d\'un prélèvement de 1 000 € ne liste pas la facture qui n\'attend que 700 €');

	}

	/** La fiche de la facture liste le prélèvement de 700 €, pas celui de 1 000 €. */
	public function testInvoicingPageListsTheCashflowOfTheAmountDue(): void {

		$eInvoicing = $this->createInvoicing();

		// Le numéro dans le libellé : la fiche n'écarte pas l'opération pour un indice de confiance trop bas
		$eCashflowDue = $this->createBankCashflow(Cashflow::DEBIT, -1 * self::DUE, 'Prélèvement '.$eInvoicing['number']);
		$eCashflowTotal = $this->createBankCashflow(Cashflow::DEBIT, -1 * self::TOTAL, 'Prélèvement '.$eInvoicing['number']);

		$listed = ReconciliationLib::getCashflowsForInvoicing(ReconciliationLib::getPendingInvoicing($eInvoicing['id']), \proof\ProofLib::getSearch(''), 0.0)->getIds();

		$this->assertTrue(in_array($eCashflowDue['id'], $listed, TRUE), 'la fiche de la facture qui n\'attend que 700 € liste le prélèvement de 700 €');
		$this->assertFalse(in_array($eCashflowTotal['id'], $listed, TRUE), 'la fiche de la facture qui n\'attend que 700 € ne liste pas le prélèvement de 1 000 €');

	}

	/**
	 * Une opération déjà écrite de 700 € reçoit la facture, depuis sa roue comme depuis la fiche de la facture ; une de
	 * 1 000 € ne la reçoit pas.
	 */
	public function testAccountedCashflowOfTheAmountDueReceivesTheInvoicing(): void {

		if(($this->requireAllocationDecor(-1 * self::DUE) and $this->requirePartner()) === FALSE) {
			return;
		}

		\structure\FeatureLib::updateFeature($this->eStructure, 'hasPdp', TRUE);
		\structure\FeatureLib::forgetAll();

		// Le geste ne s'ouvre qu'en trésorerie, comme dans ReconciliationAccounted
		$this->requalifyAsCash();

		$eInvoicing = $this->createInvoicing();

		$eCashflowDue = $this->createAllocatedCashflow(-1 * self::DUE);
		$eCashflowTotal = $this->createAllocatedCashflow(-1 * self::TOTAL);

		$this->assertTrue(ReconciliationLib::getInvoicingsForAccounted($eCashflowDue)->offsetExists($eInvoicing['id']), 'l\'opération écrite de 700 € reçoit la facture qui n\'attend que 700 €');
		$this->assertFalse(ReconciliationLib::getInvoicingsForAccounted($eCashflowTotal)->offsetExists($eInvoicing['id']), 'l\'opération écrite de 1 000 € ne reçoit pas la facture qui n\'attend que 700 €');

		$cCashflow = new \Collection([$eCashflowDue['id'] => CashflowLib::getById($eCashflowDue['id'])]);
		ReconciliationLib::attachInvoicingAccounted($cCashflow);

		$this->assertTrue($cCashflow->first()['hasInvoicingAccounted'], 'la roue de l\'opération écrite de 700 € porte le geste');

		// Par une recherche sur le libellé du décor, qui ne cite pas la facture : seul le montant attendu y décide du geste
		$listed = ReconciliationLib::getCashflowsForInvoicing(ReconciliationLib::getPendingInvoicing($eInvoicing['id']), \proof\ProofLib::getSearch('Virement du décor'), 0.0)->getIds();

		$this->assertTrue(in_array($eCashflowDue['id'], $listed, TRUE), 'la fiche de la facture propose l\'opération écrite de 700 €');
		$this->assertFalse(in_array($eCashflowTotal['id'], $listed, TRUE), 'la fiche de la facture ne propose pas l\'opération écrite de 1 000 €');

	}

	/** Réglée de ses 700 € par un règlement saisi et pas encore rapproché, la facture le reprend sur une opération d'un autre montant au lieu d'en écrire un second. */
	public function testPendingPaymentOfTheAmountDueIsReused(): void {

		$eInvoicing = $this->createInvoicing();

		$ePayment = new \payment\Payment([
			'source' => \payment\Payment::INVOICING,
			'invoicing' => $eInvoicing,
			'structure' => $this->eStructure,
			'amountIncludingVat' => self::DUE,
			'method' => $this->getMethod(),
			'methodName' => $this->getMethod()['name'],
			'status' => \payment\Payment::PAID,
			'paidAt' => \Clock::date(),
		]);

		// Sans build() : le règlement est le décor du cas, saisi comme la fiche de la facture l'écrit
		\payment\Payment::model()->insert($ePayment);
		\payment\PaymentTransactionLib::recalculate($eInvoicing);

		$eInvoicingRead = $this->readInvoicing($eInvoicing);

		if($this->assertDecorPresent(round((float)$eInvoicingRead['paymentAmount'], 2) === self::DUE, 'la facture porte le règlement de 700 € ('.$eInvoicingRead['paymentAmount'].')') === FALSE) {
			return;
		}

		$this->assertEquals($ePayment['id'], ReconciliationLib::getPaymentNotReconciliated($eInvoicingRead, 690.0)['id'], 'le règlement de 700 € qui solde la facture est repris');

	}

	/** Une facture reçue de 1 000 € TTC, par défaut 300 € d'acompte déjà réglé et 700 € de reste dû, rien de réglé ici. */
	private function createInvoicing(float $deposit = self::DEPOSIT, float $due = self::DUE): \invoicing\Invoicing {

		$partnerId = random_int(900000000, 999999999);

		$eInvoicing = new \invoicing\Invoicing([
			'partnerId' => $partnerId,
			'partner' => $this->getPartner(),
			'direction' => \invoicing\Invoicing::IN,
			'profile' => \invoicing\Invoicing::FINAL,
			'number' => 'AI-'.$partnerId,
			'type' => 380,
			'date' => \Clock::date(),
			'status' => \invoicing\Invoicing::SYNCHRONIZED,
			'seller' => $this->getThirdParty(),
			'buyer' => new \thirdParty\ThirdParty(),
			'invoice' => new \selling\Invoice(),
			'priceExcludingVat' => self::TOTAL,
			'priceIncludingVat' => self::TOTAL,
			'netPriceIncludingVat' => self::TOTAL,
			'paymentDepositAmount' => $deposit,
			'amountDueForPayment' => $due,
			'hasVat' => FALSE,
			'vat' => 0.0,
			'vatByRate' => [['vatRate' => 0.0, 'amount' => self::TOTAL, 'vat' => 0.0]],
			'pdpStatus' => \invoicing\InvoicingSetting::STATUS_APPROVED,
			'visible' => TRUE,
			'createdAt' => \Clock::datetime(),
		]);

		// Sans build() : une facture électronique est recopiée de la plateforme, jamais saisie
		\invoicing\InvoicingLib::create($eInvoicing);

		return \invoicing\InvoicingLib::getById($eInvoicing['id']);

	}

	/** La facture telle que le panneau d'une opération la lit (`ReconciliationLib::getPendingInvoicing()`). */
	private function readInvoicing(\invoicing\Invoicing $eInvoicing): \invoicing\Invoicing {

		return \invoicing\Invoicing::model()
			->select(\invoicing\InvoicingElement::getSelection() + ['cPayment' => \payment\PaymentTransactionLib::delegateByInvoicing()])
			->whereId($eInvoicing['id'])
			->get();

	}

	/**
	 * Le reste qu'une opération déjà écrite peut solder (`createForAccounted()`, `attachInvoicingAccounted()`), lu par
	 * la méthode privée qu'elles partagent : leurs chemins publics demandent une opération comptabilisée.
	 */
	private function getInvoicingLeft(\invoicing\Invoicing $eInvoicing): float {

		return new \ReflectionMethod(ReconciliationLib::class, 'getInvoicingLeft')->invoke(NULL, \invoicing\InvoicingLib::getById($eInvoicing['id']));

	}

	/** Le panneau d'un prélèvement du montant donné, ouvert sur les factures électroniques, comme `ReconciliationAmount` l'ouvre. */
	private function isListedByAmount(float $amount, \invoicing\Invoicing $eInvoicing): bool {

		$eReconciliation = new Reconciliation([
			'cashflow' => $this->buildCashflow(Cashflow::DEBIT, $amount),
			'amount' => $amount,
			'source' => Reconciliation::INVOICING,
		]);

		return ReconciliationLib::getElementsByAmount($eReconciliation, 0.0)
			->find(fn($eElement) => ($eElement instanceof \invoicing\Invoicing and $eElement->is($eInvoicing)))
			->notEmpty();

	}

	private function hasSuggestion(Cashflow $eCashflow, \invoicing\Invoicing $eInvoicing): bool {

		return \preaccounting\Suggestion::model()
			->whereCashflow($eCashflow)
			->whereInvoicing($eInvoicing)
			->whereStatus(\preaccounting\Suggestion::WAITING)
			->exists();

	}

	/** La proposition telle que la précomptabilité la garde, lue avant que la structure l'accepte. */
	private function suggest(Cashflow $eCashflow, \invoicing\Invoicing $eInvoicing): \preaccounting\Suggestion {

		return new \preaccounting\Suggestion([
			'cashflow' => $eCashflow,
			'source' => \preaccounting\Suggestion::INVOICING,
			'invoicing' => $eInvoicing,
			'invoice' => new \selling\Invoice(),
			'payment' => new \payment\Payment(),
			'paymentMethod' => $this->getMethod(),
		]);

	}

}
?>
