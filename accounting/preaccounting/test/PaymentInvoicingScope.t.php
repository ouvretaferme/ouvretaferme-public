<?php
namespace preaccounting;

/**
 * Le sens et le statut d'une facture électronique appliqués aux règlements de la précomptabilité,
 * quand la facture et le règlement ne vivent pas dans la même base.
 *
 * `ResumeLib::filterPendingPayments()` et `filterPayments()` joignaient `payment` (base commune) à
 * `invoicing` (base de la structure) pour ne garder que les ventes, ou que les achats, et écarter
 * les achats approuvés partiellement. Une jointure entre les deux bases est interdite
 * (.claude/rules/code.md, Sécurité multi-tenant) : `InvoicingLib::getExcludedIds()` lit d'abord les factures à
 * écarter, et le règlement les écarte par liste.
 *
 * L'approbation partielle se lit dans l'événement que la plateforme a enregistré, et non dans le statut de la facture, qu'un
 * paiement transmis remplace (`\invoicing\InvoicingLib::whereApprovedPartially()`) : le décor pose donc les deux. Elle
 * n'écarte qu'un achat. Avant le 2026-12-28, elle écartait aussi la vente, dont le montant ne baisse que par un avoir.
 *
 * Chaque cas mesure un compteur avant et après avoir posé ses règlements : les données de la
 * structure de référence bougent, seule la différence est à nous.
 *
 * Lancement : dev/test package=preaccounting file=PaymentInvoicingScope
 */
class PaymentInvoicingScopeTest extends \bank\BankFixtureTest {

	private string $month;

	public function init(): void {

		parent::init();

		$this->month = date('Y-m', strtotime('first day of last month'));

	}

	private function createInvoicing(string $direction, string $pdpStatus = \invoicing\InvoicingSetting::STATUS_SENT): \invoicing\Invoicing {

		$partnerId = 990000000 + mt_rand(0, 9999999);

		$eInvoicing = new \invoicing\Invoicing([
			'partnerId' => $partnerId,
			'partner' => $this->getPartner(),
			'direction' => $direction,
			'profile' => \invoicing\Invoicing::FINAL,
			'number' => 'AI-'.$partnerId,
			'type' => 380,
			'date' => $this->month.'-10',
			'status' => \invoicing\Invoicing::SYNCHRONIZED,
			'invoice' => new \selling\Invoice(),
			'priceExcludingVat' => 100.0,
			'priceIncludingVat' => 120.0,
			'netPriceIncludingVat' => 120.0,
			'hasVat' => TRUE,
			'vat' => 20.0,
			'pdpStatus' => $pdpStatus,
			'createdAt' => date('Y-m-d H:i:s'),
		]);

		\invoicing\InvoicingLib::create($eInvoicing);

		return $eInvoicing;

	}

	/** Une facture approuvée partiellement, avec l'événement que la synchronisation enregistre : sans build(), rien ne le saisit. */
	private function createInvoicingPartial(string $direction): \invoicing\Invoicing {

		$eInvoicing = $this->createInvoicing($direction, \invoicing\InvoicingSetting::STATUS_APPROVED_PARTIALLY);

		\invoicing\EventLib::create(new \invoicing\Event([
			'partnerId' => $eInvoicing['partnerId'],
			'partner' => $eInvoicing['partner'],
			'invoicing' => $eInvoicing,
			'statusCode' => \invoicing\InvoicingSetting::STATUS_APPROVED_PARTIALLY,
			'statusText' => 'Approuvée partiellement',
			'createdAt' => \Clock::datetime(),
		]));

		return $eInvoicing;

	}

	/** Un règlement encaissé dans le mois, sans trace de caisse ni de cagnotte, relié ou non à un mouvement bancaire. */
	private function createPayment(\invoicing\Invoicing $eInvoicing, \bank\Cashflow $eCashflow = new \bank\Cashflow()): \payment\Payment {

		$ePayment = new \payment\Payment([
			'source' => $eInvoicing->empty() ? \payment\Payment::SALE : \payment\Payment::INVOICING,
			'sale' => new \selling\Sale(),
			'invoicing' => $eInvoicing,
			'structure' => $this->eStructure,
			'amountIncludingVat' => 120.0,
			'method' => $this->getMethod(),
			'methodName' => $this->getMethod()['name'],
			'status' => \payment\Payment::PAID,
			'paidAt' => $this->month.'-15',
			'cashflow' => $eCashflow,
		]);

		\payment\Payment::model()->insert($ePayment);

		return $ePayment;

	}

	private function createCashflowInMonth(): \bank\Cashflow {

		$eImport = $this->getImport();

		$eCashflow = new \bank\Cashflow([
			'date' => $this->month.'-15',
			'bookingDate' => $this->month.'-15',
			'type' => \bank\Cashflow::CREDIT,
			'amount' => 120.0,
			'fitid' => 'TEST-'.uniqid(),
			'name' => '',
			'memo' => 'Test sens des factures électroniques',
			'account' => $eImport['account'],
			'import' => $eImport,
			'status' => \bank\Cashflow::WAITING,
			'apiOrder' => 0,
		]);

		\bank\Cashflow::model()->insert($eCashflow);

		return $eCashflow;

	}

	private function countPending(): int {

		$cCount = ResumeLib::countPendingPayments($this->eStructure, [$this->month]);

		return $cCount->offsetExists($this->month) ? $cCount[$this->month]['count'] : 0;

	}

	private function countNotImported(string $type, ?string $direction): int {

		$cCount = ResumeLib::countNotImportedPayments($this->eStructure, [$this->month], $type, $direction);

		return $cCount->offsetExists($this->month) ? $cCount[$this->month]['count'] : 0;

	}

	private function isPending(\payment\Payment $ePayment): bool {

		return ResumeLib::getPendingPayments($this->eStructure, $this->month.'-01', date('Y-m-t', strtotime($this->month.'-01')))
			->find(fn($e) => $e->is($ePayment))
			->notEmpty();

	}

	/** Les listes à écarter, lues d'un côté seulement et bornées aux ids reçus : elles portent l'autre sens, et les achats approuvés en partie si demandé. */
	public function testExcludedIds(): void {

		$eInvoicingOut = $this->createInvoicing(\invoicing\Invoicing::OUT);
		$eInvoicingIn = $this->createInvoicing(\invoicing\Invoicing::IN);
		$eInvoicingPartial = $this->createInvoicingPartial(\invoicing\Invoicing::IN);
		$eInvoicingOutPartial = $this->createInvoicingPartial(\invoicing\Invoicing::OUT);
		$eInvoicingInElsewhere = $this->createInvoicing(\invoicing\Invoicing::IN);

		$ids = [$eInvoicingOut['id'], $eInvoicingIn['id'], $eInvoicingPartial['id'], $eInvoicingOutPartial['id']];

		$excludedFromSales = InvoicingLib::getExcludedIds($ids, \invoicing\Invoicing::OUT, FALSE);
		$this->assertFalse(in_array($eInvoicingInElsewhere['id'], $excludedFromSales, TRUE), 'un achat hors de la liste reçue n\'est pas lu : la liste est bornée par les règlements, pas par l\'historique');
		$this->assertTrue(in_array($eInvoicingIn['id'], $excludedFromSales, TRUE), 'un achat est écarté des ventes');
		$this->assertFalse(in_array($eInvoicingOut['id'], $excludedFromSales, TRUE), 'une vente n\'en est pas écartée');
		$this->assertFalse(in_array($eInvoicingOutPartial['id'], $excludedFromSales, TRUE), 'la vente approuvée en partie n\'en est pas écartée');
		$this->assertFalse(in_array($eInvoicingOutPartial['id'], InvoicingLib::getExcludedIds($ids, \invoicing\Invoicing::OUT, TRUE), TRUE), 'même quand l\'approbation partielle est demandée : elle ne réduit pas la vente');

		$excludedFromPurchases = InvoicingLib::getExcludedIds($ids, \invoicing\Invoicing::IN, TRUE);
		$this->assertTrue(in_array($eInvoicingOut['id'], $excludedFromPurchases, TRUE), 'une vente est écartée des achats');
		$this->assertTrue(in_array($eInvoicingPartial['id'], $excludedFromPurchases, TRUE), 'l\'achat approuvé en partie aussi');
		$this->assertFalse(in_array($eInvoicingIn['id'], $excludedFromPurchases, TRUE), 'un achat n\'en est pas écarté');

		$excludedPartial = InvoicingLib::getExcludedIds($ids, NULL, TRUE);
		$this->assertTrue(in_array($eInvoicingPartial['id'], $excludedPartial, TRUE), 'sans sens, seul l\'achat approuvé en partie est écarté');
		$this->assertFalse(in_array($eInvoicingOutPartial['id'], $excludedPartial, TRUE), 'la vente approuvée en partie reste');
		$this->assertFalse(in_array($eInvoicingPartial['id'], InvoicingLib::getExcludedIds($ids, \invoicing\Invoicing::IN, FALSE), TRUE), 'sans demande sur l\'approbation, l\'achat approuvé en partie reste');
		$this->assertFalse(in_array($eInvoicingOut['id'], $excludedPartial, TRUE), 'la vente reste');
		$this->assertFalse(in_array($eInvoicingIn['id'], $excludedPartial, TRUE), 'l\'achat reste');

		$this->assertEquals([], InvoicingLib::getExcludedIds($ids, NULL, FALSE), 'sans sens ni statut, rien n\'est écarté, sans requête');
		$this->assertEquals([], InvoicingLib::getExcludedIds([], \invoicing\Invoicing::OUT, TRUE), 'sans facture à examiner, rien n\'est écarté, sans requête');

	}

	/** Les règlements sans trace ne listent que les ventes : l'achat sort, la vente et le règlement sans facture restent. */
	public function testPendingPaymentsKeepSalesOnly(): void {

		$before = $this->countPending();

		$ePaymentOut = $this->createPayment($this->createInvoicing(\invoicing\Invoicing::OUT));
		$ePaymentIn = $this->createPayment($this->createInvoicing(\invoicing\Invoicing::IN));
		$ePaymentWithout = $this->createPayment(new \invoicing\Invoicing());

		$this->assertEquals($before + 2, $this->countPending(), 'deux règlements de plus sur le mois : la vente et celui sans facture');
		$this->assertTrue($this->isPending($ePaymentOut), 'le règlement de la vente est listé');
		$this->assertTrue($this->isPending($ePaymentWithout), 'le règlement sans facture électronique est listé');
		$this->assertFalse($this->isPending($ePaymentIn), 'le règlement de l\'achat ne l\'est pas');

	}

	/** L'import des ventes : les achats sortent, la vente entre, approuvée en partie ou non. */
	public function testImportSalesKeepOutInvoicings(): void {

		$before = $this->countNotImported('invoicing', \invoicing\Invoicing::OUT);

		$this->createPayment($this->createInvoicing(\invoicing\Invoicing::OUT), $this->createCashflowInMonth());
		$this->createPayment($this->createInvoicing(\invoicing\Invoicing::IN), $this->createCashflowInMonth());
		$this->createPayment($this->createInvoicingPartial(\invoicing\Invoicing::OUT), $this->createCashflowInMonth());

		$this->assertEquals($before + 2, $this->countNotImported('invoicing', \invoicing\Invoicing::OUT), 'les deux ventes comptent dans l\'import des ventes, pas l\'achat');

	}

	/** L'import des achats : la vente sort, et un règlement sans facture électronique n'est pas un achat. */
	public function testImportPurchasesKeepInInvoicings(): void {

		$before = $this->countNotImported('invoicing', \invoicing\Invoicing::IN);

		$this->createPayment($this->createInvoicing(\invoicing\Invoicing::OUT), $this->createCashflowInMonth());
		$this->createPayment($this->createInvoicing(\invoicing\Invoicing::IN), $this->createCashflowInMonth());
		$this->createPayment($this->createInvoicingPartial(\invoicing\Invoicing::IN), $this->createCashflowInMonth());

		$this->assertEquals($before + 1, $this->countNotImported('invoicing', \invoicing\Invoicing::IN), 'seul l\'achat compte dans l\'import des achats');

	}

	/** Le bandeau bancaire demande les deux sens : tout entre, sauf l'achat approuvé en partie. */
	public function testImportWithoutDirectionKeepsBoth(): void {

		$before = $this->countNotImported('cashflow', NULL);

		$this->createPayment($this->createInvoicing(\invoicing\Invoicing::OUT), $this->createCashflowInMonth());
		$this->createPayment($this->createInvoicing(\invoicing\Invoicing::IN), $this->createCashflowInMonth());
		$this->createPayment($this->createInvoicingPartial(\invoicing\Invoicing::IN), $this->createCashflowInMonth());
		$this->createPayment($this->createInvoicingPartial(\invoicing\Invoicing::OUT), $this->createCashflowInMonth());
		$this->createPayment(new \invoicing\Invoicing(), $this->createCashflowInMonth());

		$this->assertEquals($before + 4, $this->countNotImported('cashflow', NULL), 'les deux ventes, l\'achat et le règlement sans facture comptent, pas l\'achat approuvé en partie');

	}

}
?>
