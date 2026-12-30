<?php
namespace preaccounting;

/**
 * Le décor d'une vente facturée par acomptes sur la plateforme agréée : ses acomptes réglés par virement rapproché, sa
 * finale, le règlement de celle-ci, et ce que l'import en écrit.
 *
 * Les factures naissent par les gestes du produit. Leur passage par la plateforme est posé dans la forme que
 * `\pdp\SuperpdpBuilderLib` enregistre : la base hors taxe de chaque taux, et des lignes sans compte. Une ligne de finale
 * porte l'identifiant de l'article vendu, dont l'import lit le compte. Une ligne d'acompte porte son rang, une par taux.
 */
abstract class DepositInvoicingFixtureTest extends FecFixtureTest {

	/** Ses exercices 2026 et 2027 couvrent les dates des cas. */
	const STRUCTURE = \structure\FixtureLib::F5;

	/** @var array{string, string, string, bool} la tenue que restart() pose */
	protected array $keeping = [];

	protected int $operationLast = 0;

	/** L'assujettissement de la structure avant le cas, que la transaction ne rend pas à sa mémoire. */
	private bool $hasVat = FALSE;

	public function setUp(): void {

		parent::setUp();

		$this->hasVat = \structure\Structure::getConnected()->conf()['hasVat'];

	}

	public function tearDown(): void {

		parent::tearDown();

		\structure\Structure::getConnected()->conf()['hasVat'] = $this->hasVat;
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/**
	 * Les quatre régimes, et pour la comptabilité complète ses trois tenues : à l'engagement, la TVA aux débits puis aux
	 * encaissements, et en trésorerie. Le scénario reçoit ($label, $hasVat, $accountingMode, $accountingType,
	 * $vatChargeability) et appelle restart() avant chaque vente.
	 */
	protected function eachKeeping(\Closure $scenario): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($scenario) {

			$keepings = ($accountingMode === \financialYear\FinancialYear::ACCOUNTING) ? [
				'engagement, TVA sur les débits' => [\financialYear\FinancialYear::ACCRUAL, \structure\Configuration::DEBIT],
				'engagement, TVA à l\'encaissement' => [\financialYear\FinancialYear::ACCRUAL, \structure\Configuration::CASH],
				'trésorerie' => [\financialYear\FinancialYear::CASH, \structure\Configuration::CASH],
			] : [
				'livre des recettes' => [\financialYear\FinancialYear::CASH, \structure\Configuration::CASH],
			];

			foreach($keepings as $keeping => [$accountingType, $vatChargeability]) {

				$this->keeping = [$accountingMode, $accountingType, $vatChargeability, $hasVat];

				$scenario($keeping.($hasVat ? ', assujettie' : ', non assujettie'), $hasVat, $accountingMode, $accountingType, $vatChargeability);

			}

		});

	}

	/** Une transaction neuve et la tenue du cas, posée sur les deux exercices. */
	protected function restart(): void {

		$this->tearDown();
		$this->setUp();

		[$accountingMode, $accountingType, $vatChargeability, $hasVat] = $this->keeping;

		// Sans build() : le formulaire fige la tenue d'un exercice dès sa première écriture
		\financialYear\FinancialYear::model()
			->whereStartDate('IN', ['2026-01-01', '2027-01-01'])
			->update([
				'accountingMode' => $accountingMode,
				'accountingType' => $accountingType,
				'taxSystem' => ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) ? \financialYear\FinancialYear::MICRO_BA : \financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
				'status' => \financialYear\FinancialYear::OPEN,
				'closeDate' => NULL,
			]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['hasVat' => $hasVat]);
		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;
		$this->setVatChargeability($vatChargeability);
		\structure\ConfigurationLib::forget($this->eStructure);

		$this->setAdminOnline();

		$this->operationLast = (int)(\journal\Operation::model()->select(['last' => new \Sql('MAX(id)', 'int')])->get()['last'] ?? 0);

	}

	/** Un acompte réglé par virement rapproché, et sa facture. */
	protected function createDepositPaid(\selling\Sale $eSale, float $amount): \selling\Invoice {

		$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), $amount, $this->getMethodTransfer());
		$eInvoice = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));

		$this->reconcilePayment($eInvoice, $ePayment, $amount);

		return \selling\InvoiceLib::getById($eInvoice['id']);

	}

	/** La finale de la vente passée par la plateforme, qui cite ses acomptes qui y sont passés. */
	protected function createElectronicFinal(\selling\Sale $eSale): \invoicing\Invoicing {

		$eInvoice = $this->setInvoiceGenerated($this->createInvoice($eSale));

		$cInvoiceDeposit = \selling\Invoice::model()
			->select(['id', 'invoicing'])
			->whereId('IN', $eInvoice['deposits'])
			->whereInvoicing('!=', NULL)
			->sort(['id' => SORT_ASC])
			->getCollection();

		return $this->transmit($eInvoice, $cInvoiceDeposit->getColumnCollection('invoicing')->getIds());

	}

	/** La facture électronique d'une facture de vente, telle que la synchronisation l'enregistre. */
	protected function transmit(\selling\Invoice $eInvoice, array $deposits = []): \invoicing\Invoicing {

		$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);
		$eInvoicing = $this->createInvoicing($eInvoice);

		// Sans build() : la synchronisation écrit ce que la plateforme rend, aucun formulaire ne le saisit
		\invoicing\Invoicing::model()->update($eInvoicing, [
			'profile' => match($eInvoice['profile']) {
				\selling\Invoice::DEPOSIT => \invoicing\Invoicing::DEPOSIT,
				\selling\Invoice::FINAL => \invoicing\Invoicing::FINAL,
			},
			'deposits' => $deposits,
			'buyer' => $this->getThirdParty(),
			'vatByRate' => array_map(fn(array $vatByRate) => [
				'vatRate' => (float)$vatByRate['vatRate'],
				'amount' => round(\invoicing\UblBuilderLib::getTaxableAmount($eInvoice, $vatByRate), 2),
				'vat' => (float)$vatByRate['vat'],
			], $eInvoice['vatByRate']),
		]);

		$this->setPlatformLines($eInvoicing);

		return \invoicing\InvoicingLib::getById($eInvoicing['id']);

	}

	/** Les lignes que la plateforme rend, au signe de la facture de vente ou à l'inverse. */
	private function setPlatformLines(\invoicing\Invoicing $eInvoicing, int $sign = 1): void {

		\invoicing\Line::model()->whereInvoicing($eInvoicing)->delete();

		foreach($this->getPlatformLines($eInvoicing['invoice']) as [$identifier, $name, $netPriceExcludingVat, $vatRate]) {

			\invoicing\LineLib::createIgnore(new \invoicing\Line([
				'invoicing' => $eInvoicing,
				'identifier' => $identifier,
				'name' => $name,
				'description' => '',
				'netPriceExcludingVat' => $sign * $netPriceExcludingVat,
				'netPriceIncludingVat' => round($sign * $netPriceExcludingVat * (1 + $vatRate / 100), 2),
				'vatRate' => $vatRate,
				'accountNumber' => NULL,
			]));

		}

	}

	/** Une facture envoyée que la plateforme n'a pas encore rendue : sa facture électronique n'a ni date, ni type, ni ligne. */
	protected function send(\selling\Invoice $eInvoice): \invoicing\Invoicing {

		$eInvoicing = $this->transmit($eInvoice);

		// Sans build() : la forme du squelette que l'envoi enregistre (`\pdp\SuperpdpBuilderLib::buildInvoiceSkeleton()`)
		\invoicing\Invoicing::model()->update($eInvoicing, ['status' => \invoicing\Invoicing::WAITING, 'date' => NULL, 'type' => NULL, 'buyer' => NULL]);
		\invoicing\Line::model()->whereInvoicing($eInvoicing)->delete();

		return \invoicing\InvoicingLib::getById($eInvoicing['id']);

	}

	/** Un acompte envoyé (send()), tel que la synchronisation l'enregistre à son retour. */
	protected function returnDeposit(\invoicing\Invoicing $eInvoicing): \invoicing\Invoicing {

		// Sans build() : la synchronisation écrit ce que la plateforme rend, aucun formulaire ne le saisit
		\invoicing\Invoicing::model()->update($eInvoicing, [
			'status' => \invoicing\Invoicing::SYNCHRONIZED,
			'date' => $eInvoicing['invoice']['date'],
			'type' => 386,
			'buyer' => $this->getThirdParty(),
		]);

		$this->setPlatformLines($eInvoicing);

		return \invoicing\InvoicingLib::getById($eInvoicing['id']);

	}

	/** Un acompte envoyé (send()) que la plateforme rejette sans rendre son contenu : ni date ni ligne. */
	protected function rejectDeposit(\invoicing\Invoicing $eInvoicing): void {
		$this->returnStatus($eInvoicing, \invoicing\InvoicingSetting::STATUS_API_REJECTED);
	}

	/** Le statut d'une facture envoyée (send()), que la plateforme rend sans le contenu. */
	protected function returnStatus(\invoicing\Invoicing $eInvoicing, string $pdpStatus): void {

		// Sans build() : ce que la synchronisation écrit d'une réponse sans contenu (`\pdp\SuperpdpSynchronizerLib::afterSynchronize()`)
		\invoicing\Invoicing::model()->update($eInvoicing, [
			'status' => \invoicing\Invoicing::SYNCHRONIZED,
			'pdpStatus' => $pdpStatus,
		]);

	}

	/** L'avoir d'un acompte envoyé (transmit()), tel que la synchronisation l'enregistre : de type 503, ses montants positifs. */
	protected function returnCreditNote(\invoicing\Invoicing $eInvoicing): \invoicing\Invoicing {

		// Sans build() : la synchronisation écrit ce que la plateforme rend, et son test compare ces valeurs aux siennes
		\invoicing\Invoicing::model()->update($eInvoicing, [
			'status' => \invoicing\Invoicing::SYNCHRONIZED,
			'date' => $eInvoicing['invoice']['date'],
			'type' => 503,
			'buyer' => $this->getThirdParty(),
			'priceExcludingVat' => abs($eInvoicing['priceExcludingVat']),
			'priceIncludingVat' => abs($eInvoicing['priceIncludingVat']),
			'vat' => abs($eInvoicing['vat']),
			'vatByRate' => array_map(fn(array $vatByRate) => [
				'vatRate' => $vatByRate['vatRate'],
				'amount' => abs($vatByRate['amount']),
				'vat' => abs($vatByRate['vat']),
			], $eInvoicing['vatByRate']),
		]);

		$this->setPlatformLines($eInvoicing, -1);

		return \invoicing\InvoicingLib::getById($eInvoicing['id']);

	}

	/**
	 * Un acompte, ou son avoir, que la plateforme rend deux fois sous le même numéro : sa facture de vente désigne une de ses
	 * deux factures électroniques, qui a ses règlements, et l'autre est rejetée.
	 *
	 * @param int $designated Le rang de celle que la vente désigne
	 * @return \invoicing\Invoicing[] Les deux, dans l'ordre de leur création
	 */
	protected function transmitTwice(\selling\Invoice $eInvoice, int $designated): array {

		$invoicings = [];

		for($position = 0; $position < 2; $position++) {

			$eInvoicing = $this->transmit($eInvoice);

			if($eInvoice['creditNoteOf']->notEmpty()) {
				$eInvoicing = $this->returnCreditNote($eInvoicing);
			}

			if($position !== $designated) {
				$this->returnStatus($eInvoicing, \invoicing\InvoicingSetting::STATUS_REJECTED_BY_PLATFORM);
			}

			$invoicings[] = $eInvoicing;

		}

		if($designated === 0) {
			$this->giveBack(...$invoicings);
		}

		$eInvoicing = \selling\InvoiceLib::getById($eInvoice['id'])['invoicing'];
		$getPayments = fn(\invoicing\Invoicing $e) => \payment\PaymentTransactionLib::getAll($e)->notEmpty();
		$getReconciliations = fn(\invoicing\Invoicing $e) => \bank\Reconciliation::model()->whereInvoicing($e)->exists();

		$this->assertTrue($eInvoicing->is($invoicings[$designated]), 'décor : la vente désigne la facture électronique de rang '.$designated);
		$this->assertEquals([$designated === 0, $designated === 1], array_map($getPayments, $invoicings), 'décor : elle a les règlements, et l\'autre aucun');
		$this->assertEquals([$designated === 0, $designated === 1], array_map($getReconciliations, $invoicings), 'décor : elle a leurs rapprochements, et l\'autre aucun');
		$this->assertEquals(\invoicing\Invoicing::PAID, \invoicing\InvoicingLib::getById($invoicings[$designated]['id'])['paymentStatus'], 'décor : elle est payée');

		return $invoicings;

	}

	/**
	 * La première des deux reprend tout ce que la création de la seconde lui a pris (`\invoicing\InvoicingLib::afterCreate()`) :
	 * la vente, ses règlements et leurs rapprochements. Le statut de règlement des deux se recalcule ensuite.
	 */
	private function giveBack(\invoicing\Invoicing $eInvoicingFirst, \invoicing\Invoicing $eInvoicingSecond): void {

		\selling\InvoiceLib::associateInvoicing($eInvoicingFirst);
		\bank\ReconciliationLib::associateInvoicing($eInvoicingFirst);

		// Sans build() : le produit rend la vente à la première quand son envoi est rejoué (`\pdp\InvoiceLib::afterSend()`), un
		// geste qui la réécrit aussi sans son contenu
		\payment\Payment::model()
			->whereInvoice($eInvoicingFirst['invoice'])
			->update(['source' => \payment\Payment::INVOICING, 'invoicing' => $eInvoicingFirst]);

		\payment\PaymentTransactionLib::recalculate($eInvoicingSecond);
		\payment\PaymentTransactionLib::recalculate($eInvoicingFirst);

	}

	/**
	 * La finale électronique, dont la liste d'acomptes cite ces factures électroniques.
	 *
	 * @param \invoicing\Invoicing[] $invoicings
	 */
	protected function cite(\invoicing\Invoicing $eInvoicingFinal, array $invoicings): \invoicing\Invoicing {

		// Sans build() : l'envoi et la synchronisation écrivent cette liste
		\invoicing\Invoicing::model()->update($eInvoicingFinal, ['deposits' => array_map(fn(\invoicing\Invoicing $eInvoicing) => $eInvoicing['id'], $invoicings)]);

		return \invoicing\InvoicingLib::getById($eInvoicingFinal['id']);

	}

	/** @return list<array{string, string, float, float}> l'identifiant, le nom, le hors taxe et le taux de chaque ligne */
	private function getPlatformLines(\selling\Invoice $eInvoice): array {

		$lines = [];

		if($eInvoice['profile'] === \selling\Invoice::DEPOSIT) {

			foreach($eInvoice['vatByRate'] as $position => $vatByRate) {
				$lines[] = [(string)($position + 1), 'Acompte', (float)$vatByRate['amountExcludingVat'], (float)$vatByRate['vatRate']];
			}

			return $lines;

		}

		foreach($eInvoice['sales'] as $saleId) {
			foreach(\selling\ItemLib::getBySale(new \selling\Sale(['id' => $saleId])) as $eItem) {
				$lines[] = [(string)$eItem['id'], $eItem['name'], round($eItem['netPriceExcludingVat'], 2), (float)$eItem['vatRate']];
			}
		}

		return $lines;

	}

	/** Le règlement de la finale électronique par un virement rapproché. */
	protected function payFinal(\invoicing\Invoicing $eInvoicing, float $amount): \payment\Payment {
		return $this->createPaymentOnInvoicing($eInvoicing, $amount, $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amount, 'Virement du décor'));
	}

	/** Le règlement de la finale électronique en espèces, mis au cahier et validé. */
	protected function payFinalInRegister(\invoicing\Invoicing $eInvoicing, float $amount): void {

		$eMethod = $this->getMethod();

		$this->register(\cash\Cash::INVOICING, $this->createPaymentOnInvoicing($eInvoicing, $amount, new \bank\Cashflow(), ['method' => $eMethod, 'methodName' => $eMethod['name']]));

	}

	/** Un règlement en espèces mis au cahier par sa suggestion, puis validé. */
	protected function register(string $source, \payment\Payment $ePayment): void {

		$eRegister = \cash\RegisterLib::getById($this->getRegister()['id']);

		$this->setAdminOnline();

		\cash\SuggestionLib::import($eRegister, $source, $ePayment['id']);
		\cash\CashLib::validateUntilDate($eRegister, \Clock::date());

	}

	/** Un virement rapproché de la vente, qu'aucune facture ne porte encore. */
	protected function paySale(\selling\Sale $eSale, float $amount): \payment\Payment {

		$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), $amount, $this->getMethodTransfer());

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amount, 'Virement du décor'),
			'source' => \bank\Reconciliation::SALE,
			'payment' => \payment\Payment::model()->select(\payment\Payment::getSelection() + ['sale' => \selling\Sale::getSelection()])->whereId($ePayment['id'])->get(),
			'sale' => \selling\SaleLib::getById($eSale['id']),
			'amount' => $amount,
		]));

		return $ePayment;

	}

	protected function reconcilePayment(\selling\Invoice $eInvoice, \payment\Payment $ePayment, float $amount): void {

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(($amount < 0.0) ? \bank\Cashflow::DEBIT : \bank\Cashflow::CREDIT, $amount, 'Virement du décor'),
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])->find(fn(\payment\Payment $e) => $e->is($ePayment), limit: 1, default: new \payment\Payment()),
			'invoice' => \selling\InvoiceLib::getById($eInvoice['id']),
			'amount' => $amount,
		]));

	}

	/** L'import d'un mois, comme le bouton de la source. */
	protected function import(string $from, string $type = 'invoice'): void {
		ImportLib::do($this->getStructureAccounting(), $type, $from, new \cash\Register(), \invoicing\Invoicing::OUT);
	}

	/**
	 * Ce que le cas a écrit au journal sous chaque compte, au crédit, dans l'année donnée ou dans toutes.
	 *
	 * @param array<string, string|int> $classes la classe de compte de chaque solde, sous le nom que le cas lui donne
	 * @return array<string, float>
	 */
	protected function getBalances(array $classes, ?int $year = NULL): array {

		$balances = array_fill_keys(array_keys($classes), 0.0);

		foreach(\journal\Operation::model()
			->select(['accountLabel', 'type', 'amount'])
			->whereId('>', $this->operationLast)
			->whereDate('BETWEEN', [$year.'-01-01', $year.'-12-31'], if: $year !== NULL)
			->getCollection() as $eOperation) {

			foreach($classes as $name => $class) {
				if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], (string)$class)) {
					$balances[$name] = round($balances[$name] + (($eOperation['type'] === \journal\Operation::CREDIT) ? $eOperation['amount'] : -$eOperation['amount']), 2);
				}
			}

		}

		return $balances;

	}

}
?>
