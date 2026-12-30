<?php
namespace preaccounting;

require_once __DIR__.'/../../../commercialisation/payment/test/PartnerProviderFixture.php';

/**
 * Le reste dû d'une facture finale à acomptes, net des acomptes, aux quatre endroits qui le lisaient sur son total TTC.
 *
 * Une vente de 1 000 € TTC reçoit un acompte de 300 €, facturé et réglé sur sa facture d'acompte : la finale vaut
 * 1 000 € TTC et ne doit plus que 700 € (`netPriceIncludingVat`, `InvoiceLib`), ce contre quoi
 * `PaymentTransactionLib::recalculate()` juge son état de paiement. Quatre endroits lisaient pourtant le reste sur le
 * total TTC (audit du 19/12/2026) :
 * - « Marquer payée » (`PaymentTransactionLib::updatePaid()`) écrivait le règlement à 1 000 €, la finale passant
 *   trop payée des 300 € d'acompte ;
 * - le lien de paiement (`Link::amountIncludingVat`, étape `tooHigh`) acceptait 1 000 € ;
 * - le rapprochement bancaire (`Reconciliation::amount`, étape `tooHigh`) acceptait un virement de 1 000 € sur la
 *   finale, l'écart de 300 € dépassant pourtant le trop-perçu que la structure tolère ;
 * - la suggestion de rapprochement (`ReconciliateLib::getSuggestionAmount()`) affichait 1 000 € devant un virement
 *   de 700 €, et le marquait d'un écart.
 * Un cinquième, relevé à l'audit suivant : le cahier relié cherchait la finale pour une transaction de 1 000 €.
 *
 * Les montants attendus se posent à la main : 1 000 € moins 300 € d'acompte. Le reste dû ne dépend ni du régime ni de
 * l'assujettissement, que chaque cas parcourt pour le montrer. L'assujettissement se lit sur la TVA de la finale, que le
 * produit calcule (`createFinal()`), et, pour la finale entrée au cahier, sur la règle de TVA de sa vente au journal.
 *
 * Décor : F2, la vente, l'acompte et la finale posés par les chemins du produit dans la transaction de la méthode. Le
 * lien de paiement passe par le prestataire des tests (`\payment\PartnerProviderFixture`), qui n'appelle personne.
 *
 * Lancement : dev/test package=preaccounting file=FinalDepositOwed
 */
class FinalDepositOwedTest extends FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F2;

	const TOTAL = 1000.00;
	const DEPOSIT = 300.00;
	const NET = 700.00;

	/** La TVA à 20 % comprise dans 1 000 €. */
	const VAT = 166.67;

	/** L'écart de rapprochement que la structure tolère, bien en deçà des 300 € d'acompte. */
	const GAP_MAX = 3.0;

	public function tearDown(): void {

		parent::tearDown();

		\payment\PartnerProviderFixture::uninstall();
		\payment\PartnerLib::clearCache();

	}

	public function testMarkPaidWritesTheNet(): void {

		$this->eachFinal(function(string $label, \selling\Invoice $eInvoice): void {

			$ePayment = new \payment\Payment([
				'method' => $this->getMethodTransfer(),
				'status' => \payment\Payment::NOT_PAID,
				'amountIncludingVat' => NULL,
				'paidAt' => NULL,
			]);

			\payment\PaymentTransactionLib::createForTransaction($eInvoice, $ePayment);

			\payment\PaymentTransactionLib::updatePaid(\selling\InvoiceLib::getById($eInvoice['id']), [], \Clock::date());

			$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

			$this->assertEquals(self::NET, (float)\payment\PaymentLib::getById($ePayment['id'])['amountIncludingVat'], $label.' : le règlement s\'écrit au net, 700 €');
			$this->assertEquals(self::NET, (float)$eInvoice['paymentAmount'], $label.' : la finale a reçu 700 €');
			$this->assertEquals(\selling\Invoice::PAID, $eInvoice['paymentStatus'], $label.' : la finale est payée, sans trop-perçu');

		});

	}

	public function testPaymentLinkIsBoundedByTheNet(): void {

		\payment\PartnerProviderFixture::install(\payment\Link::SUMUP);
		\payment\PartnerProviderFixture::link($this->getStructureFull());
		\payment\PartnerLib::clearCache();

		$this->eachFinal(function(string $label, \selling\Invoice $eInvoice): void {

			if($this->assertDecorPresent($eInvoice->acceptPaymentLink(), $label.' : une finale qui accepte un lien de paiement') === FALSE) {
				return;
			}

			$this->assertTrue($this->buildLink($eInvoice, self::TOTAL)->has('Link::amountIncludingVat.tooHigh'), $label.' : un lien de 1 000 € est refusé');
			$this->assertFalse($this->buildLink($eInvoice, self::NET)->has('Link::amountIncludingVat.tooHigh'), $label.' : un lien de 700 € est accepté');

		});

	}

	public function testReconciliationIsBoundedByTheNet(): void {

		$this->setReconciliationGapMax(self::GAP_MAX);

		$this->eachFinal(function(string $label, \selling\Invoice $eInvoice): void {

			$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, self::TOTAL, 'Virement de la finale');

			// Comme le panneau, qui lit la commission de l'opération avant de juger le trop-perçu
			\proof\CashflowLib::fillCommission(new \Collection([$eCashflow]));

			$this->assertFalse(\bank\ReconciliationLib::acceptOverpaid($eCashflow, $eInvoice), $label.' : 300 € de trop dépassent le seuil de 3 €');

			$fw = $this->buildReconciliation($eCashflow, $eInvoice, self::TOTAL);
			$this->assertTrue($fw->has('Reconciliation::amount.tooHigh'), $label.' : le rapprochement de 1 000 € sur la finale est refusé');

			$fw = $this->buildReconciliation($eCashflow, $eInvoice, self::NET);
			$this->assertTrue($fw->ok(), $label.' : le rapprochement de 700 € est accepté : '.json_encode($fw->get()));

		});

	}

	public function testSuggestionShowsTheNetWithoutGap(): void {

		$this->eachFinal(function(string $label, \selling\Invoice $eInvoice): void {

			$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, self::NET, 'Virement de la finale');

			$eSuggestion = new Suggestion([
				'cashflow' => $eCashflow,
				'invoice' => \selling\InvoiceLib::getById($eInvoice['id']),
				'invoicing' => new \invoicing\Invoicing(),
				'payment' => new \payment\Payment(),
				'source' => Suggestion::INVOICE,
				'reason' => new \Set(Suggestion::AMOUNT | Suggestion::THIRD_PARTY),
			]);

			$eSuggestion['reconciliateAmount'] = ReconciliateLib::getSuggestionAmount($eSuggestion);

			$this->assertEquals(self::NET, $eSuggestion['reconciliateAmount'], $label.' : la suggestion affiche 700 €');
			$this->assertFalse(ReconciliateLib::hasAmountGap($eSuggestion), $label.' : sans écart devant le virement de 700 €');

		});

	}

	/** La facture électronique d'une finale à acomptes porte le même net, que la suggestion affiche aussi. */
	public function testSuggestionOfAnElectronicFinalShowsTheNet(): void {

		$eSuggestion = new Suggestion([
			'invoice' => new \selling\Invoice(),
			'invoicing' => new \invoicing\Invoicing([
				'direction' => \invoicing\Invoicing::OUT,
				'type' => 380,
				'priceIncludingVat' => self::TOTAL,
				'netPriceIncludingVat' => self::NET,
				'amountDueForPayment' => self::NET,
				'paymentDepositAmount' => self::DEPOSIT,
				'paymentAmount' => 0.0,
			]),
			'payment' => new \payment\Payment(),
			'source' => \payment\Payment::INVOICING,
		]);

		$this->assertEquals(self::NET, ReconciliateLib::getSuggestionAmount($eSuggestion), 'la facture électronique se propose à 700 €');

	}

	/**
	 * La transaction de 700 € du cahier relié trouve la finale, la règle et entre au cahier pour 700 €, avec la TVA de
	 * ces 700 € (116,67 € à 20 %) quand la structure est assujettie. Celle de 1 000 € ne la trouve pas. Importée, sa vente
	 * porte la règle de TVA de la structure. L'engagement et le livre des recettes viennent de `eachFinal()`, la trésorerie
	 * de la seconde passe.
	 */
	public function testLinkedRegisterReceivesTheNet(): void {

		$this->setAdminOnline();

		$this->openAccount(self::ACCOUNT_REGISTER, 'Caisse du décor à l\'encaissement');
		$this->openAccount(self::ACCOUNT_REGISTER_BANK, 'Banque du décor');

		$eRegister = $this->createRegisterOpen(eMethod: $this->createMethod(), hasAccounts: TRUE);

		$scenario = function(string $label, \selling\Invoice $eInvoice, bool $hasVat) use($eRegister): void {

			if($eInvoice->empty()) {
				return;
			}

			$eTransactionTotal = $this->createTransaction($eRegister, self::TOTAL);
			$eTransaction = $this->createTransaction($eRegister, self::NET);

			$get = fn(\cash\Transaction $e): \Element => \cash\TransactionLib::getReconciliableElement($e, \cash\Cash::SELL_INVOICE, $eInvoice['id'], FALSE);

			$this->assertTrue($get($eTransactionTotal)->empty(), $label.' : une transaction de 1 000 € ne trouve pas la finale');

			if($this->assertTrue($get($eTransaction)->notEmpty(), $label.' : une transaction de 700 € la trouve') === FALSE) {
				return;
			}

			\cash\TransactionLib::reconciliateWithElement($eTransaction, \cash\Cash::SELL_INVOICE, $get($eTransaction));
			\cash\TransactionLib::importInCash(\cash\TransactionLib::getById($eTransaction['id']));

			$this->assertEquals(\selling\Invoice::PAID, \selling\InvoiceLib::getById($eInvoice['id'])['paymentStatus'], $label.' : la finale est payée, sans trop-perçu');

			$cCash = \cash\Cash::model()
				->select(['type', 'amountIncludingVat', 'vat'])
				->whereTransaction($eTransaction)
				->getCollection();

			$this->assertEquals([\cash\Cash::CREDIT], $cCash->getColumn('type'), $label.' : une seule ligne entre au cahier');
			$this->assertEquals(self::NET, round((float)$cCash->sum('amountIncludingVat'), 2), $label.' : de 700 €');
			$this->assertEquals($hasVat ? 116.67 : 0.0, round((float)$cCash->sum('vat'), 2), $label.' : avec la TVA de ces 700 €');
			$this->assertSaleVatRule($this->importFinal($eRegister, $eTransaction, $eInvoice), $hasVat, $label);

		};

		$this->eachFinal($scenario);

		foreach([TRUE, FALSE] as $hasVat) {

			$label = 'trésorerie / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->applyRegime($this->getFinancialYear(), \financialYear\FinancialYear::ACCOUNTING, $hasVat, \financialYear\FinancialYear::CASH);

			$scenario($label, $this->createFinal($label, $hasVat), $hasVat);

		}

	}

	/**
	 * L'empreinte de la pièce qui porte la vente, une fois la finale puis sa ligne de cahier importées : celle de la facture à
	 * l'engagement, celle de la ligne de cahier ailleurs.
	 */
	private function importFinal(\cash\Register $eRegister, \cash\Transaction $eTransaction, \selling\Invoice $eInvoice): string {

		$from = substr(\Clock::date(), 0, 7).'-01';

		\cash\CashLib::validateUntilDate($eRegister, \Clock::date());

		foreach(['invoice', 'cash'] as $type) {
			ImportLib::do($this->getStructureAccounting(), $type, $from, \cash\RegisterLib::getById($eRegister['id']));
		}

		return (string)(
			\selling\InvoiceLib::getById($eInvoice['id'])['accountingHash'] ??
			\cash\Cash::model()->whereTransaction($eTransaction)->getValue('accountingHash')
		);

	}

	/** Sans build() : une transaction vient du prestataire, qu'aucun test n'appelle. */
	private function createTransaction(\cash\Register $eRegister, float $amount): \cash\Transaction {

		$eImport = new \cash\Import([
			'register' => $eRegister,
			'partner' => \cash\Import::STRIPE,
			'startDate' => \Clock::datetime(),
			'endDate' => \Clock::datetime(),
			'result' => [],
			'status' => \cash\Import::PROCESSING,
		]);
		\cash\ImportLib::create($eImport);

		$eTransaction = new \cash\Transaction([
			'register' => $eRegister,
			'partner' => \cash\Transaction::STRIPE,
			'import' => $eImport,
			'externalId' => 'final_deposit_owed_ai_'.uniqid(),
			'date' => \Clock::datetime(),
			'amount' => $amount,
			'type' => \cash\Transaction::CREDIT,
			'status' => \cash\Transaction::WAITING,
		]);
		\cash\TransactionLib::create($eTransaction);

		return \cash\TransactionLib::getById($eTransaction['id']);

	}

	/**
	 * Le scénario sur une finale de 1 000 € TTC dont l'acompte de 300 € est réglé sur sa facture d'acompte, dans chacun
	 * des quatre régimes.
	 */
	private function eachFinal(\Closure $scenario): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($scenario): void {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->applyRegime($this->getFinancialYear(), $accountingMode, $hasVat);

			$eInvoice = $this->createFinal($label, $hasVat);

			if($eInvoice->empty()) {
				return;
			}

			$scenario($label, $eInvoice, $hasVat);

		});

	}

	/** La vente et sa finale, à 20 % dans tous les régimes : la structure en franchise, dont le produit lit le réglage, la vend sans TVA. */
	private function createFinal(string $label, bool $hasVat): \selling\Invoice {

		$eSale = $this->createSaleWithItems([[self::TOTAL, 20.0]], ['hasVat' => $this->getStructureFull()->conf()['hasVat']], withPayment: FALSE);

		$ePaymentDeposit = $this->createPayment($eSale, self::DEPOSIT, $this->getMethodTransfer());
		$this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePaymentDeposit));

		$eInvoice = $this->setInvoiceGenerated($this->createInvoice($eSale));

		$decor = (
			round((float)$eInvoice['priceIncludingVat'], 2) === self::TOTAL and
			round((float)$eInvoice['netPriceIncludingVat'], 2) === self::NET and
			round((float)$eInvoice['paymentDepositAmount'], 2) === self::DEPOSIT and
			round((float)$eInvoice['paymentAmount'], 2) === 0.0 and
			round((float)$eInvoice['vat'], 2) === ($hasVat ? self::VAT : 0.0)
		);

		if($this->assertDecorPresent($decor, $label.' : une finale de 1 000 € TTC, 300 € d\'acompte réglé, 700 € net, rien reçu, sa TVA selon la structure ('.json_encode([$eInvoice['priceIncludingVat'], $eInvoice['netPriceIncludingVat'], $eInvoice['paymentDepositAmount'], $eInvoice['paymentAmount'], $eInvoice['vat']]).')') === FALSE) {
			return new \selling\Invoice();
		}

		return $eInvoice;

	}

	/** Le lien tel que le formulaire le poste, rendu par son `FailWatch`, sans rien créer. */
	private function buildLink(\selling\Invoice $eInvoice, float $amount): \FailWatch {

		$eLink = new \payment\Link([
			'structure' => $this->getStructureFull(),
		]);

		$fw = new \FailWatch();

		$eLink->build(['source', 'invoice', 'amountIncludingVat'], [
			'source' => \payment\Link::INVOICE,
			'invoice' => $eInvoice['id'],
			'amountIncludingVat' => (string)$amount,
		], new \PropertyList('create'));

		return $fw;

	}

	/** Le rapprochement tel que le panneau le poste sur la finale, sans règlement repris, rendu par son `FailWatch`. */
	private function buildReconciliation(\bank\Cashflow $eCashflow, \selling\Invoice $eInvoice, float $amount): \FailWatch {

		$fw = new \FailWatch();

		$eReconciliation = new \bank\Reconciliation(['source' => \bank\Reconciliation::INVOICE]);

		$eReconciliation->build(\bank\ReconciliationLib::getPropertiesCreate(), [
			'source' => \bank\Reconciliation::INVOICE,
			'cashflow' => $eCashflow['id'],
			'invoice' => $eInvoice['id'],
			'paymentMethod' => $this->getMethodTransfer()['id'],
			'amount' => $amount,
		]);

		return $fw;

	}

}
?>
