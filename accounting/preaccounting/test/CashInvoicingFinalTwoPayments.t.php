<?php
namespace preaccounting;

/**
 * Une facture électronique de vente finale qui reprend un acompte, réglée en deux fois : un virement et un
 * règlement mis au cahier de caisse. La ligne de caisse a sa TVA par `\payment\PaymentTransactionLib::getRatios()`,
 * qui passe les écritures de l'acompte à `RatioTransactionLib` : elle suit donc la règle de la finale, la part du
 * net qu'elle paie de la TVA que la finale garde après son acompte.
 *
 * Montants posés à la main. Acompte de 120,00 € à 20 % (100,00 et 20,00 de TVA), réglé par virement. Finale de
 * 360,00 € (300,00 et 60,00), net 240,00 €, TVA nette 60,00 − 20,00 = 40,00. Réglée 100,00 € par virement et
 * 140,00 € au cahier :
 * - virement puis cahier : 100 / 240 × 40 = 16,67, puis le reste 23,33 ;
 * - cahier puis virement : 140 / 240 × 40 = 23,33, puis le reste 16,67.
 * Le 44571 porte 20,00 + 40,00 = 60,00 au total. Sans `RatioTransactionLib::isVatNetOfDeposits()`, la ligne de caisse
 * passée la première prenait toute la TVA nette de la finale, 40,00, et le virement encore 24,44 : 84,44 au 44571.
 *
 * Lancement : dev/test package=preaccounting file=CashInvoicingFinalTwoPayments
 */
class CashInvoicingFinalTwoPaymentsTest extends FecFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	private const ORDERS = [
		'virement puis cahier' => [['bank', 100.00], ['cash', 140.00], ['bank' => 16.67, 'cash' => 23.33]],
		'cahier puis virement' => [['cash', 140.00], ['bank', 100.00], ['bank' => 16.67, 'cash' => 23.33]],
	];

	private array $configuration = [];

	public function setUp(): void {

		parent::setUp();

		$this->configuration = ['hasVat' => \structure\Structure::getConnected()->conf()['hasVat']];

	}

	public function tearDown(): void {

		parent::tearDown();

		\structure\Structure::getConnected()->conf()['hasVat'] = $this->configuration['hasVat'];

	}

	public function testFinalSettledInBankAndInCash(): void {

		if($this->requireFinancialYear() === FALSE or $this->requirePartner() === FALSE) {
			return;
		}

		foreach([
			'trésorerie' => \financialYear\FinancialYear::ACCOUNTING,
			'livre des recettes' => \financialYear\FinancialYear::CASH_RECEIPTS,
		] as $keeping => $accountingMode) {

			foreach(self::ORDERS as $order => [$first, $second, $expected]) {

				$label = $keeping.' / '.$order;

				$this->tearDown();
				$this->setUp();

				$this->setAccountingMode($accountingMode);
				$this->setAccountingType(\financialYear\FinancialYear::CASH);
				$this->setHasVat(TRUE);

				$eInvoicingDeposit = $this->createInvoicingOut(120.00, ['profile' => \invoicing\Invoicing::DEPOSIT]);
				$ePaymentDeposit = $this->createPaymentOnInvoicing($eInvoicingDeposit, 120.00, $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 120.00, 'Règlement de l\'acompte'));

				$eInvoicingFinal = $this->createInvoicingOut(360.00, [
					'deposits' => [$eInvoicingDeposit['id']],
					'netPriceIncludingVat' => 240.00,
					'paymentAmount' => 240.00,
				]);

				$ePaymentBank = NULL;
				$cCash = NULL;

				foreach([$first, $second] as [$way, $amount]) {

					if($way === 'bank') {
						$ePaymentBank = $this->createPaymentOnInvoicing($eInvoicingFinal, $amount, $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amount, 'Règlement de la finale'));
					} else {
						$cCash = $this->settleInRegister($eInvoicingFinal, $amount);
					}

				}

				$cPayment = ResumeLib::getPayments($this->getStructureAccounting(), 'invoicing', \Clock::date(), \Clock::date(), \invoicing\Invoicing::OUT);

				$bank = $cPayment->find(fn(\payment\Payment $e) => $e->is($ePaymentBank))->first()['operations'];
				$deposit = $cPayment->find(fn(\payment\Payment $e) => $e->is($ePaymentDeposit))->first()['operations'];

				$cash = [];
				$cashLine = 0.0;

				foreach($cCash as $eCash) {
					$cash = array_merge($cash, $this->generateCash($eCash));
					$cashLine += (float)$eCash['vat'];
				}

				$measure = [
					'acompte 44571' => $this->getVat($deposit),
					'virement 44571' => $this->getVat($bank),
					'virement 44587' => -$this->sumFromClass($this->aggregateFec($bank), \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS),
					'ligne de caisse, TVA' => round($cashLine, 2),
					'cahier 44571' => $this->getVat($cash),
					'cahier 44587' => -$this->sumFromClass($this->aggregateFec($cash), \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS),
				];

				$measure['total 44571'] = round($measure['acompte 44571'] + $measure['virement 44571'] + $measure['cahier 44571'], 2);

				$this->assertEquals($expected['bank'], $measure['virement 44571'], $label.' : la TVA du virement');
				$this->assertEquals($expected['cash'], $measure['ligne de caisse, TVA'], $label.' : la TVA de la ligne de caisse');
				$this->assertEquals($expected['cash'], $measure['cahier 44571'], $label.' : la TVA de la pièce du cahier');
				$this->assertEquals(60.00, $measure['total 44571'], $label.' : la TVA de la vente');
				$this->assertEquals(20.00, round($measure['virement 44587'] + $measure['cahier 44587'], 2), $label.' : la TVA de l\'acompte reprise une fois');

			}

		}

	}

	/** Le crédit moins le débit du 44571. */
	private function getVat(array $fec): float {
		return -$this->sumFromClass($this->aggregateFec($fec), \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT);
	}

	/** Une facture électronique émise à 20 %, vers le tiers du décor, ses lignes au compte de vente. */
	private function createInvoicingOut(float $amountIncludingVat, array $properties): \invoicing\Invoicing {

		$eInvoicing = $this->createInvoicingIn($amountIncludingVat, 20.0, $properties + [
			'direction' => \invoicing\Invoicing::OUT,
			'seller' => new \thirdParty\ThirdParty(),
			'buyer' => $this->getThirdParty(),
		]);

		\invoicing\Line::model()
			->whereInvoicing($eInvoicing)
			->update(['accountNumber' => self::ACCOUNT_SALE]);

		return $eInvoicing;

	}

	private function settleInRegister(\invoicing\Invoicing $eInvoicing, float $amount): \Collection {

		$eRegister = \cash\RegisterLib::getById($this->getRegister()['id']);

		$ePayment = $this->createPaymentOnInvoicing($eInvoicing, $amount, new \bank\Cashflow(), [
			'method' => $this->getMethod(),
			'methodName' => $this->getMethod()['name'],
		]);

		$this->setAdminOnline();

		\cash\SuggestionLib::import($eRegister, \cash\Cash::INVOICING, $ePayment['id']);
		\cash\CashLib::validateUntilDate($eRegister, \Clock::date());

		$cCash = new \Collection();

		foreach(\cash\Cash::model()->wherePayment($ePayment)->getColumn('id') as $id) {
			$date = \cash\Cash::model()->whereId($id)->getValue('date');
			$cCash[] = CashLib::getForAccountingCheck($this->eStructure, new \Search(['from' => $date, 'to' => $date]), FALSE)[$id];
		}

		return $cCash;

	}

	private function setHasVat(bool $hasVat): void {

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

	}

}
?>
