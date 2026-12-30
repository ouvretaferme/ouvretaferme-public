<?php
namespace pass;

/**
 * Un abonnement ordinaire de 100,00 € à 5,5 % en trésorerie, réglé par trois virements rapprochés de 33,33 €, 33,33 € et
 * 33,34 €, importés en décembre. Les deux premiers ont leur facture d'acompte, qui crédite le 4191 de 33,33 € et débite
 * le 44587 de 1,74 € chacune ; le troisième reçoit la finale, et son règlement porte la reprise des deux acomptes
 * (\preaccounting\FecLib::isDepositTakeoverPayment()), qui solde le 4191 et le 44587 par le 70.
 *
 * Attendu, calculé à la main : TVA due 100,00 - 100,00 / 1,055 = 5,21 au 44571, produit 94,79 au 70, 4191 et 44587
 * soldés ; la déclaration de décembre porte 94,79 de base et 5,21 de taxe à 5,5 %, rien en non taxé.
 */
class DepositTakeoverThreeTimesTest extends \preaccounting\FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	const SUBSCRIBED = '2026-12-01';

	private array $warnings = [];

	public function setUp(): void {

		parent::setUp();

		PassSetting::$structures = [$this->eStructure['id']];
		\main\PdfLib::setBlank(TRUE);

		$this->warnings = [];

		// Une facture refusée hors d'un geste écrit une ligne au journal des erreurs
		set_error_handler(function(int $code, string $message): bool {
			$this->warnings[] = $message;
			return TRUE;
		}, E_USER_WARNING);

	}

	public function tearDown(): void {

		restore_error_handler();

		\main\PdfLib::setBlank(FALSE);
		PassSetting::$structures = NULL;

		PassLib::clearCache();

		parent::tearDown();

		// La configuration de la structure connectée reste en mémoire après l'annulation de la transaction
		\structure\Structure::setConnected(\structure\StructureLib::getById($this->eStructure['id']));

	}

	public function testDeclared(): void {

		$this->start();
		$this->setHistory(TRUE, '2020-01-01');
		$this->setVat(TRUE);

		$ePass = $this->subscribe(3);

		foreach(['2026-12-14', '2026-12-15'] as $date) {
			$this->setClock($date.' 10:00:00');
			$this->pay($ePass, 33.33);
			$this->import('invoice');
		}

		$this->assertEquals([[33.33, 1.74], [33.33, 1.74]], $this->getDeposits($ePass), 'décor : une facture d\'acompte par règlement');

		$this->setClock('2026-12-16 10:00:00');
		$this->pay($ePass, 33.34);
		$this->import('invoice');

		$balances = $this->getBalances($ePass);

		$this->assertEquals(['4191' => 0.0, '44587' => 0.0], array_intersect_key($balances, ['4191' => TRUE, '44587' => TRUE]), 'la reprise solde le 4191 et le 44587');
		$this->assertEquals(['44571' => -5.21, '70' => -94.79], array_intersect_key($balances, ['44571' => TRUE, '70' => TRUE]), 'produit et TVA au dû');
		$this->assertEquals(['base' => 94.79, 'taxe' => 5.21, 'non taxé' => 0.0], $this->getDeclared(), 'déclaration de décembre');

	}

	/** La déclaration de TVA de décembre : base et taxe de la ligne 5,5 %, et opérations non taxées (0033). */
	private function getDeclared(): array {

		$data = \vat\VatLib::getVatDataDeclaration($this->getStructureAccounting(), $this->getFinancialYear(), \vat\VatLib::getSearchForPeriod('2026-12-01', '2026-12-31'), 2);

		return ['base' => (float)($data['0105-base'] ?? 0.0), 'taxe' => (float)($data['0105'] ?? 0.0), 'non taxé' => (float)($data['0033'] ?? 0.0)];

	}

	// Une structure en trésorerie dont l'encaissement décide de la TVA
	private function start(string $mode = \financialYear\FinancialYear::ACCOUNTING, string $type = \financialYear\FinancialYear::CASH): void {

		$this->setClock(self::SUBSCRIBED.' 10:00:00');

		\financialYear\FinancialYear::model()
			->whereId('>', 0)
			->update([
				'accountingMode' => $mode,
				'accountingType' => $type,
				'taxSystem' => \financialYear\FinancialYear::MICRO_BA,
				'vatSystem' => \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE,
				'vatFrequency' => \financialYear\FinancialYear::MONTHLY,
			]);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['vatChargeability' => \structure\Configuration::CASH]);
		\structure\ConfigurationHistory::model()->whereStructure($this->eStructure)->whereField('hasVat')->delete();

		$this->setAdminOnline();

	}

	private function setHistory(bool $hasVat, string $from): void {
		\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', $hasVat, $from);
	}

	private function setVat(bool $hasVat): void {

		\structure\Configuration::model()->whereStructure($this->eStructure)->update(['hasVat' => $hasVat]);
		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;
		$this->eStructure->conf()['hasVat'] = $hasVat;

	}

	private function subscribe(int $payments = 2, ?string $paidAt = NULL): Pass {

		$eStructure = $this->getStructureFull();

		$eProduct = $this->createProduct('Courgette');
		$eProduct['privateAccountNumber'] = self::ACCOUNT_SALE;
		\product\ProductLib::update($eProduct, ['privateAccountNumber']);

		$eOffer = new Offer(['structure' => $eStructure]);
		$eOffer->build(OfferLib::getPropertiesCreate(), [
			'name' => 'Panier',
			'type' => Offer::DATES,
			'deliveries' => 6,
			'frequency' => Offer::W1,
			'weekday' => 2,
			'dates' => NULL,
			'price' => 100.0,
			'paymentMode' => Offer::SUBSCRIPTION,
		], new \PropertyList('create'));
		$eOffer['cOfferProduct'] = OfferLib::buildProducts($eOffer, [$eProduct['id']], [$eProduct['id'] => 1]);
		OfferLib::create($eOffer);

		$eOffer = OfferLib::getById($eOffer['id']);
		$eOffer['cOfferProduct'] = OfferProduct::model()->select(OfferProduct::getSelection())->whereOffer($eOffer)->getCollection(index: 'id');

		$ePass = new Pass(['structure' => $eStructure, 'offer' => $eOffer]);
		$ePass->build(PassLib::getPropertiesCreate(), [
			'customer' => $this->createCustomerWithThirdParty()['id'],
			'startAt' => OfferLib::getStarts($eOffer)[0],
			'price' => $eOffer['price'],
		], new \PropertyList('create'));
		PassLib::buildPayment($ePass, ($paidAt === NULL ? [] : ['method' => $this->getMethodCheck()['id'], 'paidAt' => $paidAt]) + ['payments' => $payments]);

		self::run($eStructure, fn() => PassLib::subscribe($ePass));

		return PassLib::getById($ePass['id']);

	}

	/** Le virement reçu, rapproché de la vente de l'abonnement. */
	private function pay(Pass $ePass, float $amount = 50.0): void {

		$eCashflow = $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amount, 'Virement de l\'abonnement', \Clock::date());

		$eReconciliation = new \bank\Reconciliation();
		$eReconciliation->build(\bank\ReconciliationLib::getPropertiesCreate(), [
			'source' => \bank\Reconciliation::SALE,
			'cashflow' => $eCashflow['id'],
			'sale' => $ePass['sale']['id'],
			'paymentMethod' => $this->getMethodTransfer()['id'],
			'amount' => $amount,
		]);

		self::run($this->getStructureFull(), fn() => \bank\ReconciliationLib::create($eReconciliation));

		// L'import ne prend qu'une facture générée
		$eInvoice = \selling\Sale::model()->whereId($ePass['sale'])->getValue('invoice');

		if($eInvoice->notEmpty()) {
			PassFixtureTest::setGenerated(\selling\InvoiceLib::getById($eInvoice['id']));
		}

	}

	private static function run(\structure\Structure $eStructure, \Closure $gesture): mixed {
		return PassFixtureTest::runDepositsWithoutPdf($eStructure, $gesture);
	}

	private function import(string $type): void {

		// Chaque import est un processus à lui
		PassLib::clearCache();
		$this->setAdminOnline();

		$eInvoice = \selling\Invoice::model()
			->select(['id'])
			->whereStructure($this->eStructure)
			->whereStatus(\selling\Invoice::CONFIRMED)
			->whereGeneration(\selling\Invoice::WAITING)
			->get();

		if($eInvoice->notEmpty()) {
			PassFixtureTest::setGenerated(\selling\InvoiceLib::getById($eInvoice['id']));
		}

		\preaccounting\ImportLib::do($this->getStructureAccounting(), $type, substr(\Clock::date(), 0, 7).'-01', $this->getRegister(), \invoicing\Invoicing::OUT);

	}

	private function getAccounted(Pass $ePass, int $position = 0): \payment\Payment {

		return \payment\Payment::model()
			->select(['id', 'accountingHash', 'amountIncludingVat'])
			->whereSale($ePass['sale'])
			->whereAccountingHash('!=', NULL)
			->sort(['id' => SORT_ASC])
			->getCollection($position, 1)
			->first();

	}

	private function getDeposits(Pass $ePass): array {

		return array_values(\selling\Invoice::model()
			->select(['priceIncludingVat', 'vat'])
			->whereDepositSale($ePass['sale'])
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\selling\Invoice $eInvoice) => [$eInvoice['priceIncludingVat'], $eInvoice['vat']]));

	}

	// Les soldes des écritures de l'abonnement, avoir compris, le débit en positif
	private function getBalances(Pass $ePass): array {

		$balances = ['4191' => 0.0, '44571' => 0.0, '44587' => 0.0, '70' => 0.0];

		foreach(\journal\Operation::model()
			->select(['accountLabel', 'type', 'amount'])
			->whereHash('IN', \payment\Payment::model()->whereSale('IN', \selling\Sale::model()->select('id')->wherePass($ePass)->getCollection())->whereAccountingHash('!=', NULL)->getColumn('accountingHash'))
			->getCollection() as $eOperation) {

			foreach($balances as $class => $balance) {
				if(str_starts_with($eOperation['accountLabel'], (string)$class)) {
					$balances[$class] = round($balance + ($eOperation['type'] === \journal\Operation::DEBIT ? $eOperation['amount'] : -$eOperation['amount']), 2);
				}
			}

		}

		return $balances;

	}

}
?>
