<?php
namespace bank;

/**
 * Le reste à rapprocher d'une facture électronique reçue qui déclare un acompte déjà réglé (BT-113) et un reste dû
 * (BT-115).
 *
 * Une facture reçue de 1 000 € TTC, dont 300 € d'acompte déjà réglé, est soldée par un règlement de ses 700 € de reste
 * dû (`Invoicing::getRequiredAmount()`, décision du 30/11/2026), contre quoi `PaymentTransactionLib::recalculate()`
 * juge son état. Le rapprochement bancaire lisait pourtant le reste sur le net de la facture, 1 000 € :
 * - la borne du rapprochement (`Reconciliation::amount`, étape `tooHigh`, `Reconciliation::getAmountDue()`) acceptait
 *   un prélèvement de 1 000 €, puis, la facture réglée de ses 700 €, un second de 300 € ;
 * - la proposition de la précomptabilité (`ReconciliationLib::createForSuggestion()`), acceptée sur un second
 *   prélèvement de 300 € après le règlement des 700 €, écrivait un second règlement de 300 €.
 *
 * Décor : F2, la facture posée par le modèle comme la synchronisation la recopie, la plateforme remplacée par une
 * déclaration du test qui ne garde rien : aucun appel à Super PDP.
 *
 * Lancement : dev/test package=bank file=ReconciliationInvoicingDepositDue
 */
class ReconciliationInvoicingDepositDueTest extends BankFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	const TOTAL = 1000.00;
	const DEPOSIT = 300.00;
	const DUE = 700.00;

	public function init(): void {

		parent::init();

		// Le rapprochement lit la structure connectée, dont la base de test ne charge que id et version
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

	}

	/** Avant tout règlement, la facture n'attend que ses 700 € : un prélèvement de 1 000 € est refusé. */
	public function testReconciliationIsBoundedByTheAmountDue(): void {

		$eInvoicing = $this->createInvoicing();
		$eCashflow = $this->createBankCashflow(Cashflow::DEBIT, -1 * self::TOTAL, 'Prélèvement '.$eInvoicing['number']);

		$this->assertTrue($this->build($eCashflow, $eInvoicing, self::TOTAL)->has('Reconciliation::amount.tooHigh'), 'un rapprochement de 1 000 € sur une facture qui n\'attend que 700 € est refusé');

		$fw = $this->build($eCashflow, $eInvoicing, self::DUE);
		$this->assertTrue($fw->ok(), 'un rapprochement de 700 € est accepté : '.json_encode($fw->get()));

	}

	/** Réglée de son reste dû, la facture ne reçoit plus rien : ni par le panneau, ni par une proposition acceptée. */
	public function testNothingLeftAfterTheAmountDue(): void {

		$eInvoicing = $this->createInvoicing();

		$eCashflowDue = $this->createBankCashflow(Cashflow::DEBIT, -1 * self::DUE, 'Prélèvement '.$eInvoicing['number']);
		$eReconciliation = ReconciliationLib::createForSuggestion($this->suggest($eCashflowDue, $eInvoicing));

		$eInvoicing = \invoicing\InvoicingLib::getById($eInvoicing['id']);

		$decor = (
			$eReconciliation->notEmpty() and
			round((float)$eInvoicing['paymentAmount'], 2) === self::DUE and
			$eInvoicing['paymentStatus'] === \invoicing\Invoicing::PAID
		);

		if($this->assertDecorPresent($decor, 'la proposition du prélèvement de 700 € solde la facture ('.json_encode([$eReconciliation->notEmpty(), $eInvoicing['paymentAmount'], $eInvoicing['paymentStatus']]).')') === FALSE) {
			return;
		}

		$this->assertEquals(0.0, Reconciliation::getAmountLeft($eInvoicing), 'la facture réglée de son reste dû n\'a plus rien à recevoir');

		$eCashflowMore = $this->createBankCashflow(Cashflow::DEBIT, -1 * self::DEPOSIT, 'Prélèvement '.$eInvoicing['number']);

		$this->assertTrue($this->build($eCashflowMore, $eInvoicing, self::DEPOSIT)->has('Reconciliation::amount.tooHigh'), 'un second rapprochement de 300 € sur la facture soldée est refusé');

		$eReconciliationMore = ReconciliationLib::createForSuggestion($this->suggest($eCashflowMore, $eInvoicing));

		$this->assertTrue($eReconciliationMore->empty(), 'la proposition d\'un second prélèvement de 300 € ne rapproche rien');
		$this->assertEquals([self::DUE], $this->getPayments($eInvoicing), 'la facture ne porte que le règlement de son reste dû');
		$this->assertEquals(self::DUE, round((float)\invoicing\InvoicingLib::getById($eInvoicing['id'])['paymentAmount'], 2), 'la facture reste réglée de 700 €');

	}

	/** Une facture reçue de 1 000 € TTC, 300 € d'acompte déjà réglé, 700 € de reste dû, rien de réglé ici. */
	private function createInvoicing(): \invoicing\Invoicing {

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
			'paymentDepositAmount' => self::DEPOSIT,
			'amountDueForPayment' => self::DUE,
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

	/** Le rapprochement tel que le panneau le poste, sans règlement repris, rendu par son `FailWatch`. */
	private function build(Cashflow $eCashflow, \invoicing\Invoicing $eInvoicing, float $amount): \FailWatch {

		$fw = new \FailWatch();

		$eReconciliation = new Reconciliation(['source' => Reconciliation::INVOICING]);

		$eReconciliation->build(ReconciliationLib::getPropertiesCreate(), [
			'source' => Reconciliation::INVOICING,
			'cashflow' => $eCashflow['id'],
			'invoicing' => $eInvoicing['id'],
			'paymentMethod' => $this->getMethod()['id'],
			'amount' => $amount,
		]);

		return $fw;

	}

	/** Les montants des règlements encaissés de la facture. */
	private function getPayments(\invoicing\Invoicing $eInvoicing): array {

		return array_values(\payment\Payment::model()
			->select(['id', 'amountIncludingVat'])
			->whereInvoicing($eInvoicing)
			->whereStatus(\payment\Payment::PAID)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn($ePayment) => round((float)$ePayment['amountIncludingVat'], 2)));

	}

}
?>
