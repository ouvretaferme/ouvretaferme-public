<?php
namespace preaccounting;

/**
 * Le fichier de précomptabilité d'une finale qui reprend ses acomptes porte ce que l'import écrit au journal, dans chaque
 * tenue, et ne change pas le mois de l'acompte, déjà exporté. La vente a 165,50 TTC à 5,5 % à l'acompte, et sa finale 105,50
 * à 5,5 % et 60,00 à 20 %.
 *
 * Lancement : dev/test package=preaccounting file=TakeoverExport
 */
class TakeoverExportTest extends TakeoverFixtureTest {

	/** Soldée par son acompte, la finale n'a aucun règlement qui porterait sa reprise : le fichier la porte à sa date. */
	public function testTheDepositCoversTheFinal(): void {

		$this->eachVatKeeping(function(string $label) {
			foreach([FALSE, TRUE] as $isElectronic) {

				$name = $label.($isElectronic ? ', électronique' : ', papier');
				$this->restart();

				$may = [];
				$this->playRateChanged(165.50, isElectronic: $isElectronic, beforeFinal: function() use(&$may) {
					$may = $this->getExport('2026-05');
				});
				$this->import('2026-12-01');

				$this->assertEquals(['2026-05-10 advance' => 165.50, '2026-05-10 vat' => 8.63, '2026-05-10 vatAdvance' => -8.63], $may, $name.' : l\'acompte, au mois de mai');
				$this->assertEquals($may, $this->getExport('2026-05'), $name.' : mai exporté de nouveau après la finale');

				$this->assertEquals([
					'2026-12-20 advance' => -165.50,
					'2026-12-20 sold 20' => 50.00,
					'2026-12-20 sold 5.5' => 100.00,
					'2026-12-20 vat' => 6.87,
					'2026-12-20 vatAdvance' => 8.63,
				], $this->getExport('2026-12'), $name.' : la reprise et la taxe qui manque, au mois de la finale');

				$this->assertEquals($this->getJournal('2026-12'), $this->getExport('2026-12'), $name.' : le fichier et le journal');

			}
		});

	}

	/** Le reste réglé porte la reprise, dans le fichier comme au journal. */
	public function testTheRestIsPaid(): void {

		$this->eachVatKeeping(function(string $label) {
			foreach([FALSE, TRUE] as $isElectronic) {

				$name = $label.($isElectronic ? ', électronique' : ', papier');
				$this->restart();

				$may = [];
				$eDocumentFinal = $this->playRateChanged(100.00, isElectronic: $isElectronic, beforeFinal: function() use(&$may) {
					$may = $this->getExport('2026-05');
				});
				$isElectronic ? $this->payFinal($eDocumentFinal, 65.50) : $this->payPaperFinal($eDocumentFinal, 65.50);
				$this->import('2026-12-01');

				$this->assertEquals($may, $this->getExport('2026-05'), $name.' : mai exporté de nouveau après la finale');
				$this->assertEquals($this->getJournal('2026-12'), $this->getExport('2026-12'), $name.' : le fichier et le journal');
				$this->assertEquals(self::balances(vat: 15.50, sold: 150.00), $this->getBalances(self::CLASSES), $name.' : la finale entière');

			}
		});

	}

	/**
	 * Hors engagement, une finale encore due n'est au fichier qu'avec son règlement, qui porte sa reprise : la reprise exportée
	 * seule y serait une seconde fois avec lui. L'import, qui sait ce qu'il a écrit, la passe au mois de la finale.
	 */
	public function testTheRestIsStillDue(): void {

		$this->eachVatKeeping(function(string $label, bool $isAccrual) {
			foreach([FALSE, TRUE] as $isElectronic) {

				$name = $label.($isElectronic ? ', électronique' : ', papier');
				$this->restart();
				$this->playRateChanged(100.00, isElectronic: $isElectronic);
				$this->import('2026-12-01');

				$this->assertEquals($isAccrual ? $this->getJournal('2026-12') : [], $this->getExport('2026-12'), $name.' : le fichier de décembre');

			}
		});

	}

	/** Le fichier d'un moyen de paiement n'ajoute aucune taxe à la reprise, que le règlement du reste soit importé ou non. */
	public function testTheExportOfAMethod(): void {

		$this->eachVatKeeping(function(string $label) {
			foreach([FALSE, TRUE] as $isElectronic) {
				foreach([99.30, 165.50] as $deposit) {

					$name = $label.($isElectronic ? ', électronique' : ', papier').', acompte de '.$deposit;
					$this->restart();
					$eDocumentFinal = $this->playRateChanged($deposit, isElectronic: $isElectronic);

					if($deposit === 99.30) {
						$isElectronic ? $this->payFinal($eDocumentFinal, 66.20) : $this->payPaperFinal($eDocumentFinal, 66.20);
					}

					$before = $this->getExport('2026-12', $this->getMethodTransfer());
					$this->import('2026-12-01');
					$after = $this->getExport('2026-12', $this->getMethodTransfer());

					$this->assertEquals($before, $after, $name.' : le même fichier une fois importé');

				}
			}
		});

	}

	/** De 20 % vers 5,5 %, l'acompte garde la taxe qu'il a facturée et son taux : le fichier n'en rend aucune, avec ou sans reste réglé. */
	public function testTheDepositKeepsItsVat(): void {

		$this->eachVatKeeping(function(string $label) {
			foreach([FALSE, TRUE] as $isElectronic) {
				foreach([165.50, 100.00] as $deposit) {

					$name = $label.($isElectronic ? ', électronique' : ', papier').', acompte de '.$deposit;
					$this->restart();
					$eDocumentFinal = $this->playRateChanged($deposit, vatRate: 20.0, isElectronic: $isElectronic);

					if($deposit === 100.00) {
						$isElectronic ? $this->payFinal($eDocumentFinal, 65.50) : $this->payPaperFinal($eDocumentFinal, 65.50);
					}

					$this->import('2026-12-01');

					$export = $this->getExport('2026-12');
					$this->assertEquals($this->getJournal('2026-12'), $export, $name.' : le fichier et le journal');
					$this->assertEquals(($deposit === 100.00) ? 6.14 : 0.0, $export['2026-12-20 vat'] ?? 0.0, $name.' : la taxe du reste, et aucune à rendre');

				}
			}
		});

	}

	/** Sans changement de taux, une finale soldée par son acompte n'a que sa reprise à exporter, et aucune taxe. */
	public function testTheRatesAreKept(): void {

		$this->eachKeeping(function(string $label, bool $hasVat) {
			foreach([FALSE, TRUE] as $isElectronic) {

				$name = $label.($isElectronic ? ', électronique' : ', papier');
				$this->restart();
				$this->play($hasVat, [$isElectronic, $isElectronic], $isElectronic, self::COVERED);
				$this->import('2026-12-01');

				$export = $this->getExport('2026-12');

				$this->assertEquals($this->getJournal('2026-12'), $export, $name.' : le fichier et le journal');
				$this->assertEquals(-165.50, $export['2026-12-20 advance'] ?? NULL, $name.' : l\'avance reprise');
				$this->assertFalse(array_key_exists('2026-12-20 vat', $export), $name.' : aucune taxe');

			}
		});

	}

	/** L'avoir d'une finale soldée ne cite aucun acompte : il reprend la vente et toute sa taxe, sans rien rouvrir au 4191. */
	public function testTheCreditNoteOfTheFinal(): void {

		$this->eachVatKeeping(function(string $label) {
			foreach([FALSE, TRUE] as $isElectronic) {

				$name = $label.($isElectronic ? ', électronique' : ', papier');
				$this->restart();

				$eDocumentFinal = $this->playRateChanged(165.50, isElectronic: $isElectronic);
				$this->import('2026-12-01');

				$eInvoiceCreditNote = $this->createSaleCreditNote(\selling\InvoiceLib::getById($isElectronic ? $eDocumentFinal['invoice']['id'] : $eDocumentFinal['id']));
				$this->assertEquals([-165.50, []], [$eInvoiceCreditNote['priceIncludingVat'], $eInvoiceCreditNote['deposits']], $name.' : témoin, un avoir de toute la finale, sans acompte');

				if($isElectronic) {
					$this->refundInvoicing($this->createInvoicingCreditNote($eInvoiceCreditNote), 165.50);
				} else {
					$this->reconcilePayment($eInvoiceCreditNote, $this->createPayment($eInvoiceCreditNote, -165.50, $this->getMethodTransfer()), -165.50);
				}

				$this->import('2026-12-01');

				$this->assertEquals(self::balances(), $this->getBalances(self::CLASSES), $name.' : plus de vente, plus de taxe, plus d\'avance');

			}
		});

	}

	/** L'avoir de toute la vente d'une finale, facturé. */
	private function createSaleCreditNote(\selling\Invoice $eInvoice): \selling\Invoice {

		$eSale = \selling\SaleLib::getById(first($eInvoice['sales']));
		$eSale['cItem'] = \selling\ItemLib::getBySaleForCreditNote($eSale);

		$input = [
			'deliveredAt' => $eSale['deliveredAt'],
			'preparationStatus' => \selling\Sale::DELIVERED,
		];

		foreach($eSale['cItem'] as $eItem) {
			foreach([
				'product' => '',
				'nature' => $eItem['nature'],
				'organic' => \product\Product::NO,
				'qualities' => [],
				'name' => $eItem['name'],
				'packaging' => '',
				'locked' => \selling\Item::PRICE,
				'unit' => '',
				'unitPrice' => $eItem['unitPrice'],
				'unitPriceDiscount' => '',
				'number' => 1.0,
				'price' => '',
				'vatRate' => $eItem['vatRate'],
			] as $property => $value) {
				$input[$property][$eItem['id']] = $value;
			}
		}

		$fw = new \FailWatch();

		$eSaleCredit = \selling\SaleLib::buildCreditNote($eSale, $input);
		\selling\SaleLib::creditNote($eSaleCredit);

		$this->assertTrue($fw->ok(), 'l\'avoir s\'écrit : '.json_encode($fw->get()));

		// Le panneau de l'avoir ne poste pas le compte de vente, que l'import lit sur l'article
		foreach(\selling\ItemLib::getBySale($eSaleCredit) as $eItemCredit) {
			$eItemCredit['sale'] = $eSaleCredit;
			$eItemCredit['accountNumber'] = self::ACCOUNT_SALE;
			\selling\ItemLib::update($eItemCredit, ['accountNumber']);
		}

		return $this->setInvoiceGenerated($this->createInvoice(\selling\SaleLib::getById($eSaleCredit['id'])));

	}

	/** Ce que le fichier d'un mois crédite pour les documents du décor, par date et par compte, le produit au taux de sa ligne. */
	private function getExport(string $month, \payment\Method $eMethod = new \payment\Method()): array {

		$numbers = array_merge(
			\selling\Invoice::model()->whereStructure($this->eStructure)->whereCustomer($this->getCustomer())->getColumn('number'),
			\invoicing\Invoicing::model()->whereBuyer($this->getThirdParty())->getColumn('number'),
		);

		$search = new \Search(['from' => $month.'-01', 'to' => date('Y-m-t', strtotime($month.'-01')), 'accountNumber' => NULL]);
		$lines = [];

		foreach(FecLib::getExport($this->structure(), $search, $eMethod->empty() ? NULL : $eMethod['id'], 0)['operations'] as $line) {
			if(in_array($line[FecLib::FEC_COLUMN_DOCUMENT], $numbers, TRUE)) {
				$lines[] = [
					date('Y-m-d', strtotime($line[FecLib::FEC_COLUMN_DATE])),
					$line[FecLib::FEC_COLUMN_ACCOUNT_LABEL],
					(float)$line[FecLib::EXTRA_FEC_COLUMN_VAT_RATE],
					(float)$line[FecLib::FEC_COLUMN_CREDIT] - (float)$line[FecLib::FEC_COLUMN_DEBIT],
				];
			}
		}

		return self::sumLines($lines);

	}

	/** La même lecture au journal. */
	private function getJournal(string $month): array {

		$lines = [];

		foreach(\journal\Operation::model()
			->select(['date', 'accountLabel', 'vatRate', 'type', 'amount'])
			->whereId('>', $this->operationLast)
			->whereDate('LIKE', $month.'%')
			->getCollection() as $eOperation) {
			$lines[] = [$eOperation['date'], $eOperation['accountLabel'], (float)$eOperation['vatRate'], (($eOperation['type'] === \journal\Operation::CREDIT) ? 1 : -1) * $eOperation['amount']];
		}

		return self::sumLines($lines);

	}

	private static function sumLines(array $lines): array {

		$amounts = [];

		foreach($lines as [$date, $accountLabel, $vatRate, $amount]) {
			foreach(self::CLASSES as $name => $class) {
				if(\account\AccountLabelLib::isFromClass($accountLabel, (string)$class)) {
					$key = $date.' '.$name.(($name === 'sold') ? ' '.$vatRate : '');
					$amounts[$key] = round(($amounts[$key] ?? 0.0) + $amount, 2);
				}
			}
		}

		ksort($amounts);

		return array_filter($amounts, fn(float $amount) => $amount !== 0.0);

	}

}
?>
