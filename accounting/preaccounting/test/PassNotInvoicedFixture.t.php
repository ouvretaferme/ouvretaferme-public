<?php
namespace preaccounting;

/**
 * Le décor d'un abonnement réglé sans facture, de sa souscription à la déclaration de TVA, l'import au milieu : 240,00 €
 * en 24 paniers à 5,5 % et trois échéances de 80,00 €. La structure tient une comptabilité de trésorerie, sa TVA à
 * l'encaissement, sauf à un cas d'en poser une autre.
 *
 * L'abonnement est celui de `createPassSale()`, avec l'échéancier que lit la garde des règlements. Tout ce qui suit est joué
 * par les gestes du produit : le règlement noté, la résiliation, la livraison annulée, le remboursement, la facture, le
 * rapprochement, l'écriture au cahier de caisse et l'import d'un mois.
 *
 * Chaque mois d'une scène est préparé avant elle (`prepare()`) : une autre vente y est réglée, et ce que la structure avait
 * à importer l'est. Les soldes de la scène sont alors ceux de toutes les écritures nées après, une pièce entrée deux fois
 * s'y voit, et l'autre vente laisse à la déclaration une ligne positive, qu'elle ne porte jamais négative.
 */
abstract class PassNotInvoicedFixtureTest extends FecFixtureTest {

	/** Ses exercices 2026 et 2027 sont ouverts, et leur plan porte les comptes lus. */
	const STRUCTURE = \structure\FixtureLib::F5;

	protected const int DELIVERIES = 24;
	protected const float PRICE = 240.00;
	protected const float INSTALLMENT = 80.00;
	protected const float VAT_RATE = 5.5;

	/** L'autre vente d'un mois, 1 000,00 € hors taxes. */
	private const float OTHER_SALE = 1055.00;

	/** Les comptes lus, par début de numéro. Le 5113 est la caisse du cahier du décor. */
	private const array ACCOUNTS = ['70', '44571', '44587', '44588', '4191', '411', '512', '5113'];

	/** La base et la taxe à 5,5 % de la CA3. */
	private const array FIELDS = ['0105-base', '0105'];

	/** Une échéance reçue, débit moins crédit : 12,51 € de TVA sur 240,00 €, donc 4,17 € sur 80,00 €. */
	protected const array RECEIVED = ['70' => -75.83, '44571' => -4.17, '512' => 80.00];

	private int $operationLast = 0;

	/** @var array<string, array<float>> La base et la taxe déclarées avant la scène, par mois. */
	private array $declared = [];

	/**
	 * Le régime d'une scène sur les deux exercices, dans sa propre transaction, et les mois qu'elle traverse. Rend FALSE sans
	 * les exercices attendus, que le décor a alors signalés.
	 */
	protected function prepare(array $months, string $accountingMode = \financialYear\FinancialYear::ACCOUNTING, bool $hasVat = TRUE, string $accountingType = \financialYear\FinancialYear::CASH): bool {

		$this->tearDown();
		$this->setUp();

		$this->setClock($months[0].'-01 10:00:00');

		$cFinancialYear = \financialYear\FinancialYearLib::getAll()->find(fn(\financialYear\FinancialYear $eFinancialYear) => (
			in_array($eFinancialYear['startDate'], ['2026-01-01', '2027-01-01'], TRUE) and
			$eFinancialYear['status'] === \financialYear\FinancialYear::OPEN
		));

		if($this->assertDecorPresent($cFinancialYear->count() === 2, 'les exercices 2026 et 2027 ouverts de la structure '.static::STRUCTURE) === FALSE) {
			return FALSE;
		}

		// Sans build() : la CA3 mensuelle, que l'écran d'un exercice refuserait de changer une fois commencé
		\financialYear\FinancialYear::model()
			->whereId('IN', $cFinancialYear->getIds())
			->update(['vatSystem' => \financialYear\FinancialYear::REEL_NORMAL, 'vatFrequency' => \financialYear\FinancialYear::MONTHLY]);

		foreach($cFinancialYear as $eFinancialYear) {
			$this->applyRegime($eFinancialYear, $accountingMode, $hasVat, $accountingType);
		}

		$this->setVatChargeability(\structure\Configuration::CASH);

		// Le compte de la caisse, avant le premier import : le plan de comptes ne se relit pas après lui
		$this->getRegister();

		// L'offre, l'abonnement et l'avoir portent `createdBy`
		$this->setAdminOnline();

		foreach($months as $month) {

			$this->setClock($month.'-02 10:00:00');

			$eSale = $this->createSaleWithItems([[self::OTHER_SALE, $hasVat ? self::VAT_RATE : 0.0]], ['hasVat' => $hasVat], eMethod: $this->getMethodTransfer());
			$this->reconcile($eSale);

			$this->import('sale', $month);
			$this->import('invoice', $month);

		}

		$this->operationLast = $this->getOperationLast();
		$this->declared = [];

		if($hasVat and $accountingMode === \financialYear\FinancialYear::ACCOUNTING) {

			foreach($months as $month) {
				$this->declared[$month] = $this->readDeclared($month);
			}

		}

		return TRUE;

	}

	/** Une souscription du jour donné, ses `$done` premiers paniers livrés ce jour, et ses trois échéances. */
	protected function subscribe(int $done, string $date, bool $hasVat = TRUE, array $dueAt = []): \selling\Sale {

		$this->setClock($date.' 10:00:00');

		$eSale = $this->createPassSale(self::DELIVERIES, $done, $hasVat, [[self::PRICE, self::VAT_RATE]]);

		if($dueAt === []) {
			$dueAt = array_map(fn(int $months) => date('Y-m-d', strtotime($date.' + '.$months.' MONTH')), [0, 2, 4]);
		}

		// Sans build() : l'échéancier que `\pass\PassLib::subscribe()` écrit, aux dates du cas
		\pass\Pass::model()->update($eSale['pass'], ['payments' => count($dueAt)]);

		foreach($dueAt as $index => $date) {

			$ePayment = new \pass\Payment([
				'pass' => $eSale['pass'],
				'structure' => $this->eStructure,
				'position' => $index + 1,
				'dueAt' => $date,
				'amount' => self::INSTALLMENT,
			]);

			// Sans build() : même raison
			\pass\Payment::model()->insert($ePayment);

		}

		return \selling\SaleLib::getById($eSale['id']);

	}

	/** Un règlement noté le jour donné sur la vente ou la facture, par virement sans mode donné, reçu ou rendu. */
	protected function note(\selling\Sale|\selling\Invoice $eElement, float $amount, string $date, \payment\Method $eMethod = new \payment\Method()): \payment\Payment {

		$this->setClock($date.' 10:00:00');

		$ePayment = new \payment\Payment([
			'structure' => $this->getStructureFull(),
			'method' => $eMethod->notEmpty() ? $eMethod : $this->getMethodTransfer(),
			'status' => \payment\Payment::PAID,
			'amountIncludingVat' => $amount,
			'paidAt' => $date,
		]);

		\payment\PaymentTransactionLib::addCollection($this->reload($eElement), new \Collection([$ePayment]));

		return \payment\PaymentLib::getById($ePayment['id']);

	}

	/** Un règlement noté le jour donné, et rapproché du mouvement de banque du même jour. */
	protected function receive(\selling\Sale|\selling\Invoice $eElement, float $amount, string $date): \payment\Payment {

		$this->note($eElement, $amount, $date);

		return $this->reconcile($eElement);

	}

	/**
	 * « Résilier » le jour donné, après le dernier panier livré : l'avoir de la vente, sans facture. Rien de livré, l'argent
	 * reçu est rendu du même geste, par virement sans mode donné.
	 */
	protected function cancel(\selling\Sale $eSale, string $date, \payment\Method $eMethod = new \payment\Method()): \selling\Sale {

		$this->setClock($date.' 10:00:00');

		$cDeliveryDone = \pass\DeliveryLib::getByPass($eSale['pass'])->find(fn(\pass\Delivery $eDelivery) => $eDelivery['status'] === \pass\Delivery::DONE);

		$this->play(fn() => \pass\PassLib::cancel(new \pass\Pass([
			'id' => $eSale['pass']['id'],
			'canceledReason' => NULL,
			'cancelEnd' => $cDeliveryDone->empty() ? 0 : $cDeliveryDone->last()['id'],
		]), $this->getRefund($date, $eMethod)), 'l\'abonnement se résilie');

		$eSaleCanceled = $this->reload($eSale);
		$eSaleCredit = $this->getCreditNote($eSale);

		$this->assertEquals([\selling\Sale::DELIVERED, TRUE, TRUE], [
			$eSaleCanceled['preparationStatus'],
			$eSaleCanceled['invoice']->empty(),
			$eSaleCredit['invoice']->empty(),
		], 'la vente reste livrée, et ni elle ni son avoir n\'a de facture');

		return $eSaleCredit;

	}

	/** « Noter le remboursement » de ce que l'abonnement a reçu en trop, le jour donné. */
	protected function refund(\selling\Sale $eSale, string $date, \payment\Method $eMethod = new \payment\Method()): void {

		$this->setClock($date.' 10:00:00');

		$this->play(fn() => \pass\PassLib::refundOverpaid($eSale['pass'], $this->getRefund($date, $eMethod)), 'le trop-perçu se rembourse');

	}

	private function getRefund(string $date, \payment\Method $eMethod): \payment\Payment {

		return new \payment\Payment([
			'method' => $eMethod->notEmpty() ? $eMethod : $this->getMethodTransfer(),
			'paidAt' => $date,
		]);

	}

	/** La facture de l'abonnement le jour donné, puis celle de ses avoirs, et la génération qui la numérote, sans son PDF. */
	protected function invoice(\selling\Sale $eSale, string $date): \selling\Invoice {

		$this->setClock($date.' 10:00:00');

		\pass\PassFixtureTest::createInvoices($eSale);

		$eInvoice = \selling\InvoiceLib::getById($this->reload($eSale)['invoice']['id']);

		\pass\PassFixtureTest::setGenerated($eInvoice);

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	/** Un geste du produit, qui réussit sans refus. */
	protected function play(\Closure $gesture, string $label): void {

		$fw = new \FailWatch();

		$this->assertTrue($gesture(), 'décor : '.$label.' ; refus '.json_encode($fw->get()));

	}

	/** Le dernier avoir de la souscription. */
	protected function getCreditNote(\selling\Sale $eSale): \selling\Sale {

		$ids = \selling\Sale::model()
			->whereDuplicateOf($eSale)
			->sort(['id' => SORT_DESC])
			->getColumn('id');

		if($ids === []) {
			throw new \Exception('Souscription #'.$eSale['id'].' sans avoir');
		}

		return \selling\SaleLib::getById($ids[0]);

	}

	protected function reload(\selling\Sale|\selling\Invoice $eElement): \selling\Sale|\selling\Invoice {

		return ($eElement instanceof \selling\Sale) ?
			\selling\SaleLib::getById($eElement['id']) :
			\selling\InvoiceLib::getById($eElement['id']);

	}

	/** Le seul règlement de la pièce qui attend la banque, rapproché d'un virement du même montant et du même jour. */
	protected function reconcile(\selling\Sale|\selling\Invoice $eElement): \payment\Payment {

		$eElement = $this->reload($eElement);

		// Le règlement se lit avec sa pièce entière, que le rapprochement recalcule
		[$source, $selection] = ($eElement instanceof \selling\Sale) ?
			[\bank\Reconciliation::SALE, \selling\Sale::getSelection()] :
			[\bank\Reconciliation::INVOICE, \selling\Invoice::getSelection()];

		$cPayment = \payment\PaymentTransactionLib::getAll($eElement, \payment\Payment::getSelection() + [$source => $selection])
			->find(fn(\payment\Payment $ePayment) => $ePayment['status'] === \payment\Payment::PAID and $ePayment['cashflow']->empty());

		if($cPayment->count() !== 1) {
			throw new \Exception($cPayment->count().' règlements à rapprocher, un attendu');
		}

		$ePayment = $cPayment->first();

		// Sans build() : le cas veut ce rapprochement-là, que le formulaire écrit à l'identique
		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createTransfer($ePayment['amountIncludingVat'], $ePayment['paidAt']),
			'source' => $source,
			'payment' => $ePayment,
			$source => $eElement,
			'amount' => $ePayment['amountIncludingVat'],
		]));

		return \payment\PaymentLib::getById($ePayment['id']);

	}

	/** Un virement du jour donné, reçu, ou envoyé pour un montant négatif. */
	protected function createTransfer(float $amount, string $date): \bank\Cashflow {
		return $this->createCashflowOnBankAccount($amount < 0.0 ? \bank\Cashflow::DEBIT : \bank\Cashflow::CREDIT, abs($amount), 'Virement du décor', $date);
	}

	/**
	 * Le geste de l'écran d'import pour un mois, une fois ce mois échu, dans l'exercice qui le porte. Une opération laissée de
	 * côté, un compte manquant par exemple, se lirait ensuite comme un solde à zéro.
	 */
	protected function import(string $type, string $month, \cash\Register $eRegister = new \cash\Register()): void {

		$eStructure = $this->getStructureAfter($month);
		$this->setAdminOnline();

		$fw = new \FailWatch();

		$hasIgnored = ImportLib::do($eStructure, $type, $month.'-01', $eRegister, \invoicing\Invoicing::OUT);

		$this->assertTrue($fw->ok(), 'l\'import '.$type.' de '.$month.' passe ; refus '.json_encode($fw->get()));
		$this->assertFalse($hasIgnored, 'l\'import '.$type.' de '.$month.' n\'écarte aucune opération');

	}

	/** La structure telle que les écrans d'un mois échu la lisent, son exercice étant celui du mois et non du jour. */
	private function getStructureAfter(string $month): \structure\Structure {

		$this->setClock(date('Y-m-d', strtotime($month.'-01 + 1 MONTH')).' 10:00:00');

		$eStructure = $this->getStructureAccounting();
		$eStructure['eFinancialYear'] = \financialYear\FinancialYearLib::getFinancialYearForDate($month.'-01', $eStructure['cFinancialYear']);

		return $eStructure;

	}

	/** La dernière écriture du journal : ce qu'une scène écrit vient après elle, quelle que soit sa date. */
	protected function getOperationLast(): int {

		return \journal\Operation::model()
			->select(['last' => new \Sql('MAX(id)', 'int')])
			->get()['last'] ?? 0;

	}

	/** Les soldes de tout ce que la scène a écrit entre deux dates, débit moins crédit. Un compte absent est à zéro. */
	protected function assertBalances(array $expected, string $label, string $from = '2026-01-01', string $to = '2027-12-31'): void {

		$balances = array_fill_keys(self::ACCOUNTS, 0.0) + ['autres' => 0.0];

		$cOperation = \journal\Operation::model()
			->select(['accountLabel', 'type', 'amount'])
			->whereId('>', $this->operationLast)
			->whereDate('>=', $from)
			->whereDate('<=', $to)
			->getCollection();

		foreach($cOperation as $eOperation) {

			$account = array_find(self::ACCOUNTS, fn(string $account) => str_starts_with($eOperation['accountLabel'], $account)) ?? 'autres';
			$balances[$account] += ($eOperation['type'] === \journal\Operation::DEBIT) ? $eOperation['amount'] : -$eOperation['amount'];

		}

		// Le zéro ajouté ôte son signe à un solde arrondi à -0
		$balances = array_map(fn(float $balance) => round($balance, 2) + 0.0, $balances);

		foreach($balances as $account => $balance) {
			$this->assertEquals($expected[$account] ?? 0.0, $balance, $label.', compte '.$account.' ; soldes lus '.json_encode($balances));
		}

	}

	/** Ce que la scène ajoute à la base et à la taxe de la CA3 de chaque mois préparé. Un mois absent n'a pas changé. */
	protected function assertDeclared(array $expected, string $label): void {

		foreach($this->declared as $month => [$base, $tax]) {

			[$baseAfter, $taxAfter] = $this->readDeclared($month);

			$this->assertEquals(
				$expected[$month] ?? [0.0, 0.0],
				[round($baseAfter - $base, 2) + 0.0, round($taxAfter - $tax, 2) + 0.0],
				$label.' : la base et la taxe déclarées en '.$month
			);

		}

	}

	/** La base et la taxe à 5,5 % de la déclaration d'un mois, au centime, par le chemin de son écran. */
	private function readDeclared(string $month): array {

		$this->setClock($month.'-15 10:00:00');

		$eStructure = $this->getStructureAccounting();
		$allPeriods = \vat\VatLib::getAllPeriodForDeclaration($eStructure, $eStructure['eFinancialYear']);
		$period = array_find($allPeriods, fn(array $period) => $period['from'] <= \Clock::date() and $period['to'] >= \Clock::date());

		if($period === NULL) {
			throw new \Exception('Aucune déclaration pour '.$month);
		}

		$vatParameters = \vat\VatLib::extractCurrentPeriod($allPeriods, $period['from']);

		$data = \vat\VatLib::getVatDataDeclaration(
			$eStructure,
			$vatParameters['financialYear'],
			\vat\VatLib::getSearchForPeriod($vatParameters['from'], $vatParameters['to']),
			precision: 2,
			eFinancialYearCerfa: \vat\VatLib::getFinancialYearForCerfa($vatParameters)
		);

		return array_map(fn(string $field) => (float)($data[$field] ?? 0.0), self::FIELDS);

	}

	/**
	 * Ce que les écrans d'import d'un mois proposent des ventes données et de leurs factures : aucune pièce à importer, les
	 * règlements à importer `$payments`, et ceux qu'aucune banque ni aucun cahier ne porte encore `$pending`.
	 */
	protected function assertProposed(string $month, array $sales, array $payments, array $pending, string $label): void {

		$eStructure = $this->getStructureAfter($month);
		$ids = array_map(fn(\selling\Sale $eSale) => $eSale['id'], $sales);

		$from = $month.'-01';
		$to = date('Y-m-t', strtotime($from));

		$filter = fn(\Collection $cPayment) => array_values($cPayment
			->find(fn(\payment\Payment $ePayment) => $ePayment['sale']->notEmpty() and in_array($ePayment['sale']['id'], $ids, TRUE))
			->getColumn('amountIncludingVat'));

		$proposed = [];

		foreach(['sale', 'invoice'] as $type) {

			$cDocument = ResumeLib::getMonthDocuments($eStructure, $type, $from, $to, \invoicing\Invoicing::OUT);
			$proposed = array_merge($proposed, $filter(ResumeLib::getMonthPayments($eStructure, $type, $cDocument, $from, $to, \invoicing\Invoicing::OUT)));

		}

		$this->assertEquals($payments, $proposed, $label.' : les règlements à importer en '.$month);
		$this->assertEquals($pending, $filter(ResumeLib::getPendingPayments($eStructure, $from, $to)), $label.' : les règlements sans trace en '.$month);

	}

}
?>
