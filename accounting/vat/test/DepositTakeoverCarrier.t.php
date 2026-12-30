<?php
namespace vat;

/**
 * La reprise des acomptes d'une finale s'écrit une fois, et toujours, quel que soit le moment où ses règlements sont
 * entrés en comptabilité (\preaccounting\FecLib::isDepositTakeoverPayment(), \preaccounting\FecTakeoverLib).
 *
 * Une vente de 211,00 € à 5,5 % : 200,00 € de base et 11,00 € de taxe (211 ÷ 1,055 = 200). Ses règlements sont pris
 * pour tomber juste à chaque taux : 63,30 € (60,00 € et 3,30 €), 42,20 € (40,00 € et 2,20 €), 105,50 € (100,00 € et
 * 5,50 €). Une fois tout importé, le 4191 et le 44587 sont soldés, le 70 porte la base de la vente et le 44571 sa taxe,
 * dans chaque tenue, et aucun montant ne compte deux fois.
 *
 * La pièce propre (\preaccounting\FecTakeoverLib) écrit ce qu'écrirait la reprise portée par un règlement : les soldes
 * et les cases de la déclaration sont les mêmes par l'un ou l'autre chemin (testOwnPieceMatchesCarried()).
 */
class DepositTakeoverCarrierTest extends \preaccounting\FecFixtureTest {

	/** Une structure du décor sans emprunt à la production, jamais F1, 3994 ni 7. */
	const STRUCTURE = \structure\FixtureLib::F5;

	private const ACCOUNT = '701';

	private const BALANCES = ['4191' => 0.0, '44587' => 0.0, '44571' => 0.0, '70' => 0.0];

	/** Les soldes attendus de la vente entière, au crédit : 4191, 44587, 44571, 70. */
	private const EXPECTED_VAT = ['4191' => 0.0, '44587' => 0.0, '44571' => 11.0, '70' => 200.0];
	private const EXPECTED_NO_VAT = ['4191' => 0.0, '44587' => 0.0, '44571' => 0.0, '70' => 211.0];

	private bool $hasVat;

	public function setUp(): void {
		parent::setUp();
		$this->hasVat = \structure\Structure::getConnected()->conf()['hasVat'];
	}

	public function tearDown(): void {
		parent::tearDown();
		\structure\Structure::getConnected()->conf()['hasVat'] = $this->hasVat;
	}

	/** Les tenues d'un régime : `[type de comptabilité, exigibilité de la TVA]`. */
	private function getKeepings(string $accountingMode): array {

		return match($accountingMode) {
			\financialYear\FinancialYear::ACCOUNTING => [
				'engagement, débits' => [\financialYear\FinancialYear::ACCRUAL, \structure\Configuration::DEBIT],
				'engagement, encaissements' => [\financialYear\FinancialYear::ACCRUAL, \structure\Configuration::CASH],
				'trésorerie' => [\financialYear\FinancialYear::CASH, \structure\Configuration::CASH],
			],
			\financialYear\FinancialYear::CASH_RECEIPTS => [
				'livre des recettes' => [\financialYear\FinancialYear::CASH, \structure\Configuration::CASH],
			],
		};

	}

	/**
	 * Trois règlements, le premier importé depuis la vente avant que la finale existe, le deuxième par sa facture
	 * d'acompte, le troisième après la finale. Le premier passe à la finale avec son empreinte : il ne porte pas la
	 * reprise, que le troisième écrit.
	 */
	public function testFirstImportedBeforeFinal(): void {

		$this->eachKeeping(function(string $label) {

			$operationLast = $this->getOperationLast();

			$eSale = $this->createSaleWithItems($this->getItems([[211.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);

			$this->paySale($eSale, 63.30);
			$this->import('sale');

			$this->payDeposit($eSale, 42.20);
			$this->import('invoice');

			$eInvoiceFinal = $this->createFinal($eSale);
			$this->payFinal($eInvoiceFinal, 105.50);
			$this->import('invoice');

			$this->assertEquals($this->getExpected(), $this->getBalances($operationLast), $label.' : soldes');

		});

	}

	/**
	 * Un abonnement de 100,00 € à 5,5 % réglé en trois virements, 33,33 €, 33,33 € et 33,34 €. Le premier est importé
	 * depuis la vente avant toute facture, le deuxième par sa facture d'acompte, le troisième après la finale.
	 *
	 * Calcul posé à la main :
	 * - la TVA de la facture est 100,00 − 100,00 / 1,055 = 5,21 ;
	 * - le premier règlement en écrit sa part de la vente entière, 5,21 × 33,33 / 100,00 = 1,74 ;
	 * - l'acompte en écrit 1,74 ;
	 * - le dernier règlement prend le reste de la TVA de la finale, 3,47, moins ce que le premier a écrit, soit 1,73.
	 *
	 * Le 44571 porte 5,21 et le 70 94,79. Avant, le dernier recalculait la part du premier sur le net, 1,73, et
	 * écrivait 1,74 : 5,22 au 44571.
	 */
	public function testThreePaymentsCent(): void {

		$this->eachKeeping(function(string $label) {

			$operationLast = $this->getOperationLast();

			$eSale = $this->createSaleWithItems($this->getItems([[100.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);

			$this->paySale($eSale, 33.33);
			$this->import('sale');

			$this->payDeposit($eSale, 33.33);
			$this->import('invoice');

			$eInvoiceFinal = $this->createFinal($eSale);
			$this->payFinal($eInvoiceFinal, 33.34);
			$this->import('invoice');

			$expected = \structure\Structure::getConnected()->conf()['hasVat'] ?
				['4191' => 0.0, '44587' => 0.0, '44571' => 5.21, '70' => 94.79] :
				['4191' => 0.0, '44587' => 0.0, '44571' => 0.0, '70' => 100.0];

			$this->assertEquals($expected, $this->getBalances($operationLast), $label.' : soldes, la TVA collectée égale celle de la facture');

		});

	}

	/**
	 * Le même abonnement, le premier tiers réglé par deux virements de 20,00 € et 13,33 € réunis sous une empreinte. La
	 * pièce porte la TVA des deux, qui ne dit pas celle de chacun : la finale garde leurs parts calculées, et le 44571
	 * porte la TVA de la facture, 5,21.
	 */
	public function testSharedHashCent(): void {

		$this->eachKeeping(function(string $label) {

			// À l'engagement, les règlements d'une vente ne s'importent pas avant sa facture : le cas n'y existe pas
			if(str_contains($label, 'engagement')) {
				return;
			}

			$operationLast = $this->getOperationLast();

			$eSale = $this->createSaleWithItems($this->getItems([[100.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);

			$ePaymentA = $this->paySale($eSale, 20.00);
			$ePaymentB = $this->paySale($eSale, 13.33);
			$this->import('sale');

			$cPayment = \payment\Payment::model()->select(['id', 'accountingHash'])->whereId('IN', [$ePaymentA['id'], $ePaymentB['id']])->getCollection(index: 'id');
			$hashA = $cPayment[$ePaymentA['id']]['accountingHash'];
			$hashB = $cPayment[$ePaymentB['id']]['accountingHash'];

			if($this->assertDecorPresent($hashA !== NULL and $hashB !== NULL, 'les deux virements importés depuis la vente') === FALSE) {
				return;
			}

			// Décor : les deux pièces réunies sous une empreinte, comme des empreintes partagées de la dev
			if($hashA !== $hashB) {
				\journal\Operation::model()->whereHash($hashB)->update(['hash' => $hashA]);
				\payment\Payment::model()->whereId($ePaymentB['id'])->update(['accountingHash' => $hashA]);
			}

			$this->payDeposit($eSale, 33.33);
			$this->import('invoice');

			$eInvoiceFinal = $this->createFinal($eSale);
			$this->payFinal($eInvoiceFinal, 33.34);
			$this->import('invoice');

			$balances = $this->getBalances($operationLast);
			$hasVat = \structure\Structure::getConnected()->conf()['hasVat'];

			$this->assertEquals(['4191' => 0.0, '44587' => 0.0, '44571' => $hasVat ? 5.21 : 0.0], array_intersect_key($balances, ['4191' => TRUE, '44587' => TRUE, '44571' => TRUE]), $label.' : soldes, la TVA collectée égale celle de la facture');

		});

	}

	/**
	 * Deux acomptes soldent la vente, la finale n'a aucun règlement à elle, comme la résiliation d'un abonnement après
	 * deux règlements : aucun règlement ne peut porter la reprise, la pièce propre l'écrit à la date de la finale.
	 */
	public function testFinalWithoutPayment(): void {

		$this->eachKeeping(function(string $label, string $accountingType) {

			$operationLast = $this->getOperationLast();

			$eSale = $this->createSaleWithItems($this->getItems([[211.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);

			$this->payDeposit($eSale, 105.50);
			$this->payDeposit($eSale, 105.50);
			$this->import('invoice');

			$this->setClock('2026-06-20 12:00:00');
			$eInvoiceFinal = $this->createFinal($eSale);
			$this->import('invoice');

			$this->assertEquals($this->getExpected(), $this->getBalances($operationLast), $label.' : soldes');
			// À l'engagement, la pièce de la finale porte la reprise, seule ligne d'une finale soldée par ses acomptes
			$this->assertPiece($eInvoiceFinal, $accountingType !== \financialYear\FinancialYear::ACCRUAL, '2026-06-20', '2026-06-20', $label);

			// Un second import n'écrit pas la pièce deux fois
			$this->import('invoice');
			$this->assertEquals($this->getExpected(), $this->getBalances($operationLast), $label.' : soldes après un second import');

		});

	}

	/** Tous les règlements entrent depuis la vente avant la finale : la pièce propre écrit la reprise. */
	public function testAllImportedBeforeFinal(): void {

		$this->eachKeeping(function(string $label, string $accountingType) {

			$operationLast = $this->getOperationLast();

			$eSale = $this->createSaleWithItems($this->getItems([[211.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);

			$this->payDeposit($eSale, 105.50);
			$this->import('invoice');

			$this->paySale($eSale, 105.50);
			$this->import('sale');

			$eInvoiceFinal = $this->createFinal($eSale);
			$this->import('invoice');

			$this->assertEquals($this->getExpected(), $this->getBalances($operationLast), $label.' : soldes');
			// À l'engagement aussi : le règlement passé depuis la vente a soldé la finale, dont la pièce n'entrera jamais
			$this->assertPiece($eInvoiceFinal, TRUE, '2026-06-10', '2026-06-10', $label);

		});

	}

	/**
	 * La même vente par deux chemins : la reprise portée par le règlement de la finale, ou par la pièce propre quand ce
	 * règlement est entré depuis la vente avant elle. Le 4191 et le 44587 de la reprise sont les mêmes lignes, les soldes
	 * du 4191, du 44587, du 44571 et du 70 les mêmes, et la déclaration de la période les mêmes cases, en CA3 comme en
	 * CA12A.
	 */
	public function testOwnPieceMatchesCarried(): void {

		$this->eachKeeping(function(string $label, string $accountingType) {

			$results = [];

			foreach(['carried', 'own'] as $variant) {

				$this->tearDown();
				$this->setUp();
				$this->setClock('2026-06-10 12:00:00');
				$this->prepare(...$this->keeping);

				$hasVat = \structure\Structure::getConnected()->conf()['hasVat'];
				$before = $hasVat ? $this->getDeclarations() : [];
				$operationLast = $this->getOperationLast();

				$eSale = $this->createSaleWithItems($this->getItems([[211.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);

				$this->payDeposit($eSale, 105.50);
				$this->import('invoice');

				if($variant === 'own') {
					$this->paySale($eSale, 105.50);
					$this->import('sale');
				}

				$eInvoiceFinal = $this->createFinal($eSale);

				if($variant === 'carried') {
					$this->payFinal($eInvoiceFinal, 105.50);
				}

				$this->import('invoice');

				$results[$variant] = [
					'balances' => $this->getBalances($operationLast),
					'takeover' => $this->getTakeoverLines($operationLast),
					'declarations' => $hasVat ? $this->getDeclarationsDelta($before, $this->getDeclarations()) : [],
				];

			}

			$this->assertEquals($this->getExpected(), $results['carried']['balances'], $label.' : soldes de la reprise portée par un règlement');
			$this->assertEquals($results['carried']['balances'], $results['own']['balances'], $label.' : mêmes soldes 4191, 44587, 44571, 70');
			$this->assertEquals($results['carried']['takeover'], $results['own']['takeover'], $label.' : mêmes lignes de reprise au 4191 et au 44587');
			$this->assertEquals($results['carried']['declarations'], $results['own']['declarations'], $label.' : mêmes cases déclarées');

		});

	}

	/**
	 * La réparation d'une finale importée avant ce lot, dont la reprise manque, dans un exercice ouvert. La vente est
	 * réglée par un acompte et par un règlement passé depuis la vente avant la finale, ce qui laisse la reprise sans
	 * porteur ; le décor retire la pièce propre que l'import vient d'écrire, l'état qu'un import d'avant laissait.
	 *
	 * La pièce est à la date de la finale, que sa période soit déclarée ou non, et que la finale ait le taux de l'acompte ou
	 * deux taux. La période déclarée ne change pas : la suivante prend la pièce (DepositTakeoverCaughtUpTest).
	 */
	public function testRepairOpenYear(): void {

		$scenes = [
			'non déclarée' => [FALSE, []],
			'déclarée, un taux' => [TRUE, []],
			'déclarée, deux taux' => [TRUE, [[105.50, 5.5], [105.50, 20.0]]],
		];

		$this->eachKeeping(function(string $label) use($scenes) {

			if(\structure\Structure::getConnected()->conf()['hasVat'] === FALSE) {
				return;
			}

			foreach($scenes as $scene => [$isDeclared, $itemsFinal]) {

				$this->tearDown();
				$this->setUp();
				$this->setClock('2026-06-10 12:00:00');
				$this->prepare(...$this->keeping);
				$this->setVatSettings(\financialYear\FinancialYear::REEL_NORMAL, \financialYear\FinancialYear::MONTHLY);

				$operationLast = $this->getOperationLast();

				$eInvoiceFinal = $this->playWithoutCarrier($itemsFinal);
				$this->removePiece($eInvoiceFinal);

				$this->assertEquals(105.50, $this->getBalances($operationLast)['4191'], $label.', '.$scene.' : décor, la reprise manque');

				if($isDeclared) {
					$this->declare('2026-06-01', '2026-06-30');
				}

				$before = $this->getDeclaration();

				$this->setClock('2026-07-15 12:00:00');
				$written = \preaccounting\FecTakeoverLib::writeMissing($this->getStructureAccounting(), '2026-06-10', '2026-06-10');

				$this->setClock('2026-06-10 12:00:00');
				$after = $this->getDeclaration();

				$this->assertEquals(1, count($written), $label.', '.$scene.' : une pièce écrite');
				$this->assertPiece($eInvoiceFinal, TRUE, '2026-06-10', '2026-06-10', $label.', '.$scene);
				$this->assertEquals(['4191' => 0.0, '44587' => 0.0], array_intersect_key($this->getBalances($operationLast), ['4191' => 0, '44587' => 0]), $label.', '.$scene.' : 4191 et 44587 soldés');

				$this->assertEquals([], $this->getDeclarationsDelta(['CA3' => $before], ['CA3' => $after]), $label.', '.$scene.' : aucune case de juin ne change');

				$this->assertEquals([], \preaccounting\FecTakeoverLib::writeMissing($this->getStructureAccounting(), '2026-06-10', '2026-06-10'), $label.', '.$scene.' : réparée, la finale n\'attend plus rien');

				// Un second import qui a lu la reprise manquante avant que le premier l'écrive
				$this->assertEquals(NULL, \preaccounting\FecTakeoverLib::write(
					$this->getStructureAccounting(), \selling\InvoiceLib::getById($eInvoiceFinal['id']), \financialYear\FinancialYearLib::getAll(),
					\payment\MethodLib::getByStructure($this->getStructureAccounting(), NULL, FALSE)
				), $label.', '.$scene.' : la pièce déjà écrite ne l\'est pas deux fois');

			}

		});

	}

	/**
	 * La réparation d'une finale d'un exercice clos : la pièce passe au premier jour de l'exercice ouvert, avec la date
	 * de la finale pour survenance (PCG, art. 1031-4), qui apparaît dans le libellé du FEC (\financialYear\FecLib).
	 * L'exercice 2025 du décor est ouvert le temps d'y importer la vente, puis refermé.
	 */
	public function testRepairClosedYear(): void {

		$this->eachKeeping(function(string $label) {

			$eFinancialYear2025 = \financialYear\FinancialYear::model()->select(\financialYear\FinancialYear::getSelection())->whereStartDate('2025-01-01')->get();

			if($this->assertDecorPresent($eFinancialYear2025->notEmpty(), 'l\'exercice 2025 de la structure du décor') === FALSE) {
				return;
			}

			// Sans build() : le décor rouvre un exercice clos le temps d'y écrire la vente, que le produit refuse
			\financialYear\FinancialYear::model()->update($eFinancialYear2025, ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->setClock('2025-06-10 12:00:00');
			$this->prepare(...$this->keeping);

			$operationLast = $this->getOperationLast();

			$eInvoiceFinal = $this->playWithoutCarrier([]);
			$this->removePiece($eInvoiceFinal);

			\financialYear\FinancialYear::model()->update($eFinancialYear2025, ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2026-03-01']);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->setClock('2026-07-15 12:00:00');
			$written = \preaccounting\FecTakeoverLib::writeMissing($this->getStructureAccounting(), '2025-06-10', '2025-06-10');

			$this->assertEquals(1, count($written), $label.' : une pièce écrite');
			$this->assertPiece($eInvoiceFinal, TRUE, '2026-01-01', '2025-06-10', $label);
			$this->assertEquals(['4191' => 0.0, '44587' => 0.0], array_intersect_key($this->getBalances($operationLast), ['4191' => 0, '44587' => 0]), $label.' : 4191 et 44587 soldés, exercices confondus');

		});

	}

	/**
	 * Une vente de 211,00 € dont 105,50 € sont réglés au cahier comme une vente, puis facturés en acompte ; l'acompte et
	 * la finale sont transmis en facture électronique, la finale réglée de 105,50 € par virement. La ligne de caisse
	 * écrit le règlement en vente, au 70 et au 44571, et non au 4191 : la reprise de la finale électronique ne le reprend
	 * pas (\preaccounting\FecLib::generateInvoicingDepositTakeover()), sans quoi elle débitait le 4191 de 105,50 € que
	 * rien n'a crédité et comptait deux fois la base de l'acompte au 70. La ligne de caisse est importée avant la finale,
	 * puis après.
	 */
	public function testInvoicingFinalWithDepositInRegister(): void {

		$this->eachKeeping(function(string $label) {

			if($this->requirePartner() === FALSE) {
				return;
			}

			foreach(['ligne de caisse importée avant la finale' => TRUE, 'ligne de caisse importée après la finale' => FALSE] as $order => $isBefore) {

				$this->tearDown();
				$this->setUp();
				$this->setClock('2026-06-10 12:00:00');
				$this->prepare(...$this->keeping);

				$operationLast = $this->getOperationLast();

				$this->playInvoicingFinal($isBefore);

				$this->assertEquals($this->getExpected(), $this->getBalances($operationLast), $label.', '.$order.' : soldes');

			}

		});

	}

	/**
	 * Un acompte de 105,50 € réglé par la cagnotte, que la structure tient au 4191, puis la finale réglée par virement,
	 * l'acompte et la finale transmis en facture électronique, comme la souscription d'un abonnement qui accepte un
	 * règlement par la cagnotte (\vat\DepositTakeoverDeclarationTest::testDepositByWallet()). La reprise de la finale
	 * électronique n'inverse que l'avance de l'acompte (\preaccounting\FecLib::generateInvoicingDepositTakeover()), pas
	 * la cagnotte qui l'a réglé, et la vente entière arrive au 70.
	 */
	public function testInvoicingDepositByWallet(): void {

		$this->eachKeeping(function(string $label) {

			if($this->requirePartner() === FALSE) {
				return;
			}

			$this->setWalletCustomerAccountNumber('4191');

			$operationLast = $this->getOperationLast();

			$eSale = $this->createSaleWithItems($this->getItems([[211.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);
			\payment\WalletLib::enable(\selling\CustomerLib::getById($eSale['customer']['id']), 500.00);

			$eSaleFull = \selling\SaleLib::getById($eSale['id']);
			$eSaleFull['customer'] = \selling\CustomerLib::getById($eSale['customer']['id']);
			$ePayment = $this->createPayment($eSaleFull, 105.50, $this->getMethodWallet());

			$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, \payment\PaymentLib::getById($ePayment['id'])));
			$eInvoicingDeposit = $this->transmit($eInvoiceDeposit, \invoicing\Invoicing::DEPOSIT, []);

			$this->import('invoicing');
			$this->import('wallet');

			$eInvoiceFinal = $this->createFinal($eSale);
			$eInvoicingFinal = $this->transmit($eInvoiceFinal, \invoicing\Invoicing::FINAL, [$eInvoicingDeposit['id']]);

			$this->createPaymentOnInvoicing($eInvoicingFinal, 105.50, $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 105.50, 'Virement du décor'));

			$this->import('invoicing');

			$hasVat = \structure\Structure::getConnected()->conf()['hasVat'];
			$balances = $this->getBalances($operationLast);

			$this->assertEquals($hasVat ? 200.00 : 211.00, $balances['70'], $label.' : la vente entière au 70');
			$this->assertEquals($hasVat ? 11.00 : 0.0, $balances['44571'], $label.' : la taxe de la vente au 44571');
			$this->assertEquals(0.0, $balances['44587'], $label.' : rien au 44587');
			// L'avance se solde. Reste au 4191 le débit de la cagnotte dépensée, dont la recharge n'est pas de la scène ; le
			// livre des recettes n'écrit pas la cagnotte
			$this->assertEquals(str_contains($label, 'livre des recettes') ? 0.0 : -105.50, $balances['4191'], $label.' : au 4191, l\'avance soldée et la seule cagnotte dépensée');

		});

	}

	/**
	 * La réparation d'une finale électronique dont la reprise débitait le 4191 de l'acompte réglé au cahier sur la vente
	 * (testInvoicingFinalWithDepositInRegister()) : la lecture la trouve, `reprise en trop`, la contre-passation la solde,
	 * datée de la finale quand la période n'est pas déclarée, et elle sort de la lecture. La pièce fausse se pose en
	 * décor, à l'inverse de la contre-passation, sous un autre numéro, comme l'écrivait le règlement de la finale.
	 */
	public function testRepairExcess(): void {

		$this->eachKeeping(function(string $label) {

			if($this->requirePartner() === FALSE) {
				return;
			}

			$this->setClock('2026-06-10 12:00:00');

			$operationLast = $this->getOperationLast();

			$eInvoicingFinal = $this->playInvoicingFinal(TRUE);
			$hasVat = \structure\Structure::getConnected()->conf()['hasVat'];

			$this->writeWrongPiece($eInvoicingFinal);

			$report = array_values(array_filter(\preaccounting\FecTakeoverLib::getReport(), fn(array $line) => $line['type'] === 'invoicing' and $line['id'] === $eInvoicingFinal['id']));

			$this->assertEquals([['reprise en trop', -105.50, $hasVat ? -5.50 : 0.0]], array_map(fn(array $line) => [$line['mechanism'], $line['advance'], $line['vat']], $report), $label.' : la lecture trouve la reprise en trop');

			$written = \preaccounting\FecTakeoverLib::writeExcess($this->getStructureAccounting());

			$this->assertEquals([['2026-06-10', '2026-06-10']], array_map(fn(array $piece) => [$piece['date'], $piece['occurredAt']], $written), $label.' : une contre-passation, datée de la finale');
			$this->assertEquals($this->getExpected(), $this->getBalances($operationLast), $label.' : soldes après la contre-passation');
			$this->assertEquals([], array_values(array_filter(\preaccounting\FecTakeoverLib::getReport(), fn(array $line) => $line['type'] === 'invoicing' and $line['id'] === $eInvoicingFinal['id'])), $label.' : réparée, la finale sort de la lecture');
			$this->assertEquals([], \preaccounting\FecTakeoverLib::writeExcess($this->getStructureAccounting()), $label.' : relancée, la réparation n\'écrit plus rien');

		});

	}

	/** La pièce fausse d'avant la correction : l'inverse de sa contre-passation, sous le numéro de la finale. */
	private function writeWrongPiece(\invoicing\Invoicing $eInvoicingFinal): void {

		$eStructure = $this->getStructureAccounting();
		$eFinancialYear = \financialYear\FinancialYearLib::getFinancialYearForDate($eInvoicingFinal['date'], \financialYear\FinancialYearLib::getAll());

		$items = new \preaccounting\FecTakeoverLib(\account\AccountLib::deferred($eStructure, $eFinancialYear))->generateExcess($eInvoicingFinal, $eInvoicingFinal['date'], 'Décor');

		foreach($items as $key => $item) {
			[$items[$key][\preaccounting\FecLib::FEC_COLUMN_DEBIT], $items[$key][\preaccounting\FecLib::FEC_COLUMN_CREDIT]] = [$item[\preaccounting\FecLib::FEC_COLUMN_CREDIT], $item[\preaccounting\FecLib::FEC_COLUMN_DEBIT]];
			$items[$key][\preaccounting\FecLib::FEC_COLUMN_DEVISE_AMOUNT] = -$item[\preaccounting\FecLib::FEC_COLUMN_DEVISE_AMOUNT];
			$items[$key][\preaccounting\FecLib::FEC_COLUMN_DOCUMENT] = $eInvoicingFinal['number'];
		}

		$this->assertTrue(\preaccounting\ImportLib::importDepositTakeover($eFinancialYear, $eInvoicingFinal, $items, \account\AccountLib::deferred($eStructure, $eFinancialYear), \payment\MethodLib::getByStructure($eStructure, NULL, FALSE), $eInvoicingFinal['date']), 'décor : la pièce fausse s\'écrit');

		// La reprise fausse s'écrivait dans la pièce de la finale à l'engagement, dans celle de son règlement sinon
		$hash = \invoicing\Invoicing::model()->whereId($eInvoicingFinal['id'])->getValue('accountingHash') ?? \payment\Payment::model()
			->whereInvoicing($eInvoicingFinal)
			->whereAccountingHash('!=', NULL)
			->getValue('accountingHash');

		$this->assertTrue($hash !== NULL, 'décor : la pièce de la finale est au journal');

		\journal\Operation::model()
			->whereDocument($eInvoicingFinal['number'])
			->whereDescription('Décor')
			->update(['hash' => $hash]);

	}

	/**
	 * Une vente de 211,00 € dont 105,50 € réglés au cahier comme une vente puis facturés en acompte, l'acompte et la
	 * finale transmis en facture électronique, la finale réglée de 105,50 € par virement et importée.
	 */
	private function playInvoicingFinal(bool $isBefore): \invoicing\Invoicing {

		$eRegister = $this->getRegister();

		$eSale = $this->createSaleWithItems($this->getItems([[211.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);
		$ePaymentDeposit = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 105.50, $eRegister['paymentMethod']);

		$eCash = new \cash\Cash([
			'register' => \cash\RegisterLib::getById($eRegister['id']),
			'date' => \Clock::date(),
			'source' => \cash\Cash::SELL_SALE,
			'type' => \cash\Cash::CREDIT,
			'amountIncludingVat' => 105.50,
			'amountExcludingVat' => \structure\Structure::getConnected()->conf()['hasVat'] ? 100.00 : 105.50,
			'vat' => \structure\Structure::getConnected()->conf()['hasVat'] ? 5.50 : 0.0,
			'vatRate' => \structure\Structure::getConnected()->conf()['hasVat'] ? 5.5 : 0.0,
			'hasVat' => \structure\Structure::getConnected()->conf()['hasVat'],
			'description' => 'Ligne du décor',
			'sale' => \selling\SaleLib::getById($eSale['id']),
			'payment' => $ePaymentDeposit,
			'customer' => \selling\SaleLib::getById($eSale['id'])['customer'],
		]);

		\cash\SuggestionLib::importCreate($eCash);
		\cash\CashLib::validateUntilDate($eCash['register'], \Clock::date());

		$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, \payment\PaymentLib::getById($ePaymentDeposit['id'])));
		$eInvoicingDeposit = $this->transmit($eInvoiceDeposit, \invoicing\Invoicing::DEPOSIT, []);

		if($isBefore) {
			$this->importCash();
		}

		$eInvoiceFinal = $this->createFinal($eSale);
		$eInvoicingFinal = $this->transmit($eInvoiceFinal, \invoicing\Invoicing::FINAL, [$eInvoicingDeposit['id']]);

		$this->createPaymentOnInvoicing($eInvoicingFinal, 105.50, $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, 105.50, 'Virement du décor'));

		$this->import('invoicing');

		if($isBefore === FALSE) {
			$this->importCash();
			$this->import('invoicing');
		}

		return $eInvoicingFinal;

	}

	/** La facture transmise en facture électronique, avec son profil et ses acomptes électroniques. */
	private function transmit(\selling\Invoice $eInvoice, string $profile, array $deposits): \invoicing\Invoicing {

		$eInvoicing = $this->createInvoicing(\selling\InvoiceLib::getById($eInvoice['id']));

		// Sans build() : le décor pose ce que la synchronisation de la plateforme écrit
		\invoicing\Invoicing::model()->update($eInvoicing, ['profile' => $profile, 'deposits' => $deposits]);

		return \invoicing\Invoicing::model()->select(\invoicing\Invoicing::getSelection())->whereId($eInvoicing['id'])->get();

	}

	/**
	 * Une finale qui reste à payer quand le mois s'importe reçoit sa pièce propre, ses règlements étant tous importés sans
	 * reprise ; le règlement qui arrive ensuite ne la porte plus, et la reprise s'écrit une fois. Acompte de 63,30 €,
	 * 42,20 € passés depuis la vente, finale importée, puis 105,50 € réglés.
	 */
	public function testLatePayment(): void {

		$this->eachKeeping(function(string $label) {

			$operationLast = $this->getOperationLast();

			$eSale = $this->createSaleWithItems($this->getItems([[211.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);

			$this->payDeposit($eSale, 63.30);
			$this->import('invoice');

			$this->paySale($eSale, 42.20);
			$this->import('sale');

			$eInvoiceFinal = $this->createFinal($eSale);
			$this->import('invoice');

			$this->payFinal($eInvoiceFinal, 105.50);
			$this->import('invoice');

			$this->assertEquals($this->getExpected(), $this->getBalances($operationLast), $label.' : soldes, la reprise écrite une fois');

		});

	}

	/**
	 * Une finale réglée par la cagnotte, que la structure tient au 4191, ne sort pas de la lecture : le règlement débite
	 * le compte de la cagnotte de son montant, ce n'est pas une reprise. Acompte de 105,50 €, reste réglé par la cagnotte.
	 */
	public function testReportWallet(): void {

		$this->eachKeeping(function(string $label) {

			$this->setWalletCustomerAccountNumber('4191');

			$eSale = $this->createSaleWithItems($this->getItems([[211.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);
			\payment\WalletLib::enable(\selling\CustomerLib::getById($eSale['customer']['id']), 500.00);

			$this->payDeposit($eSale, 105.50);
			$this->import('invoice');

			$eInvoiceFinal = $this->createFinal($eSale);
			$eInvoiceFinal = \selling\InvoiceLib::getById($eInvoiceFinal['id']);
			$eInvoiceFinal['customer'] = \selling\CustomerLib::getById($eInvoiceFinal['customer']['id']);
			$this->createPayment($eInvoiceFinal, 105.50, $this->getMethodWallet());

			$this->import('invoice');
			$this->import('wallet');

			$this->assertEquals([], $this->getReportLines($eInvoiceFinal), $label.' : la cagnotte au 4191 n\'est pas une reprise en trop');

		});

	}

	/**
	 * Un acompte de 211,00 € réglé par la cagnotte, que la structure tient au 4191, et la finale soldée par lui, sans
	 * règlement à elle. Hors engagement, aucun règlement ne porte la reprise : sa pièce propre s'écrit à l'import, et
	 * n'inverse que l'avance de l'acompte, pas la cagnotte qui l'a réglé. La vente entière arrive au 70, la lecture ne
	 * garde pas la finale, et la réparation n'écrit plus rien.
	 */
	public function testReportDepositByWallet(): void {

		$this->eachKeeping(function(string $label) {

			$this->setWalletCustomerAccountNumber('4191');

			$operationLast = $this->getOperationLast();

			$eSale = $this->createSaleWithItems($this->getItems([[211.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);
			\payment\WalletLib::enable(\selling\CustomerLib::getById($eSale['customer']['id']), 500.00);

			$eSaleFull = \selling\SaleLib::getById($eSale['id']);
			$eSaleFull['customer'] = \selling\CustomerLib::getById($eSale['customer']['id']);
			$ePayment = $this->createPayment($eSaleFull, 211.00, $this->getMethodWallet());
			$this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));
			$this->import('invoice');
			$this->import('wallet');

			$eInvoiceFinal = $this->createFinal($eSale);
			$this->import('invoice');

			$hasVat = \structure\Structure::getConnected()->conf()['hasVat'];
			$balances = $this->getBalances($operationLast);

			$this->assertEquals(str_contains($label, 'engagement') === FALSE, \preaccounting\FecTakeoverLib::hasPiece(\selling\InvoiceLib::getById($eInvoiceFinal['id'])), $label.' : la pièce propre hors engagement seulement');
			$this->assertEquals($hasVat ? 200.00 : 211.00, $balances['70'], $label.' : la vente entière au 70');
			$this->assertEquals($hasVat ? 11.00 : 0.0, $balances['44571'], $label.' : la taxe de la vente au 44571');
			$this->assertEquals(0.0, $balances['44587'], $label.' : rien au 44587');
			// L'avance se solde. Reste au 4191 le débit de la cagnotte dépensée, dont la recharge n'est pas de la scène ; le
			// livre des recettes n'écrit pas la cagnotte
			$this->assertEquals(str_contains($label, 'livre des recettes') ? 0.0 : -211.00, $balances['4191'], $label.' : au 4191, l\'avance soldée et la seule cagnotte dépensée');

			$this->assertEquals([], $this->getReportLines($eInvoiceFinal), $label.' : la lecture ne garde pas la finale');
			$this->assertEquals([], \preaccounting\FecTakeoverLib::writeMissing($this->getStructureAccounting(), '2026-06-10', '2026-06-10'), $label.' : la réparation n\'écrit plus rien');

		});

	}

	/**
	 * Exercice clos, deux taux, et le mois de janvier de l'exercice ouvert déclaré : la pièce de la finale de 2025 ne
	 * se date pas du 1er janvier 2026, qui changerait une case déclarée, mais du jour, avec la finale pour survenance.
	 */
	public function testRepairClosedDeclared(): void {

		$this->eachKeeping(function(string $label) {

			if(\structure\Structure::getConnected()->conf()['hasVat'] === FALSE) {
				return;
			}

			$eFinancialYear2025 = \financialYear\FinancialYear::model()->select(\financialYear\FinancialYear::getSelection())->whereStartDate('2025-01-01')->get();

			if($this->assertDecorPresent($eFinancialYear2025->notEmpty(), 'exercice 2025') === FALSE) {
				return;
			}

			// Décor : 2025 se rouvre le temps d'y jouer la finale, puis se referme
			\financialYear\FinancialYear::model()->update($eFinancialYear2025, ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->setClock('2025-06-10 12:00:00');
			$this->prepare(...$this->keeping);
			$this->setVatSettings(\financialYear\FinancialYear::REEL_NORMAL, \financialYear\FinancialYear::MONTHLY);

			$eInvoiceFinal = $this->playWithoutCarrier([[105.50, 5.5], [105.50, 20.0]]);
			$this->removePiece($eInvoiceFinal);

			\financialYear\FinancialYear::model()->update($eFinancialYear2025, ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => '2026-03-01']);
			\financialYear\FinancialYearLib::deleteCache($this->eStructure);

			$this->declare('2026-01-01', '2026-01-31');

			$this->setClock('2026-07-15 12:00:00');
			$written = \preaccounting\FecTakeoverLib::writeMissing($this->getStructureAccounting(), '2025-06-10', '2025-06-10');

			$this->assertEquals(1, count($written), $label.' : une pièce écrite');
			$this->assertPiece($eInvoiceFinal, TRUE, '2026-07-15', '2025-06-10', $label);

		});

	}

	/**
	 * La lecture de comptage (`preaccounting/configure/depositTakeoverMissing`, FecTakeoverLib::getReport()) sort chaque
	 * finale dont la reprise manque, avec son mécanisme et ce qui reste ouvert, puis plus rien une fois la pièce écrite.
	 */
	public function testReport(): void {

		$this->eachKeeping(function(string $label) {

			$hasVat = \structure\Structure::getConnected()->conf()['hasVat'];

			foreach(['porteur importé', 'sans règlement'] as $mechanism) {

				$this->tearDown();
				$this->setUp();
				$this->setClock('2026-06-10 12:00:00');
				$this->prepare(...$this->keeping);

				if($mechanism === 'porteur importé') {
					$eInvoiceFinal = $this->playWithoutCarrier([]);
					[$advance, $vat] = [105.50, $hasVat ? 5.50 : 0.0];
				} else {
					$eSale = $this->createSaleWithItems($this->getItems([[211.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);
					$this->payDeposit($eSale, 105.50);
					$this->payDeposit($eSale, 105.50);
					$this->import('invoice');
					$eInvoiceFinal = $this->createFinal($eSale);
					$this->import('invoice');
					[$advance, $vat] = [211.00, $hasVat ? 11.00 : 0.0];
				}

				// À l'engagement, la finale soldée par ses acomptes porte la reprise dans sa pièce, qui n'a pas de pièce propre
				$isOwn = \preaccounting\FecTakeoverLib::hasPiece(\selling\InvoiceLib::getById($eInvoiceFinal['id']));

				if($isOwn === FALSE) {
					$this->assertEquals([], $this->getReportLines($eInvoiceFinal), $label.', '.$mechanism.' : rien à reprendre quand la pièce de la finale porte la reprise');
					continue;
				}

				$this->removePiece($eInvoiceFinal);

				$this->assertEquals([[
					'type' => 'invoice',
					'id' => $eInvoiceFinal['id'],
					'mechanism' => $mechanism,
					'advance' => $advance,
					'vat' => $vat,
					'date' => '2026-06-10',
					'declared' => FALSE,
					'closed' => FALSE,
				]], $this->getReportLines($eInvoiceFinal), $label.', '.$mechanism.' : la lecture trouve la finale');

				$this->assertEquals(1, count(\preaccounting\FecTakeoverLib::writeMissing($this->getStructureAccounting(), '2026-06-10', '2026-06-10')), $label.', '.$mechanism.' : la réparation écrit la pièce');

				$this->assertEquals([], $this->getReportLines($eInvoiceFinal), $label.', '.$mechanism.' : réparée, la finale sort de la lecture');

			}

		});

	}

	/** Les lignes de la lecture pour cette finale, sans la tenue, que la scène pose. */
	private function getReportLines(\selling\Invoice $eInvoiceFinal): array {

		$lines = array_filter(\preaccounting\FecTakeoverLib::getReport(), fn(array $line) => $line['type'] === 'invoice' and $line['id'] === $eInvoiceFinal['id']);

		return array_values(array_map(function(array $line) {
			unset($line['keeping']);
			return $line;
		}, $lines));

	}

	/**
	 * Une vente de 211,00 € réglée par un acompte de 105,50 €, puis par 105,50 € passés depuis la vente avant la finale,
	 * le 10/06/2026 : aucun règlement ne porte la reprise. `$itemsFinal` remplace les articles avant la finale.
	 */
	private function playWithoutCarrier(array $itemsFinal): \selling\Invoice {

		$eSale = $this->createSaleWithItems($this->getItems([[211.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);

		$this->payDeposit($eSale, 105.50);
		$this->import('invoice');

		$this->paySale($eSale, 105.50);
		$this->import('sale');

		if($itemsFinal !== []) {

			$cItemBefore = \selling\Item::model()->select(\selling\Item::getSelection())->whereSale($eSale)->getCollection();
			$this->createItems(\selling\SaleLib::getById($eSale['id']), $this->getItems($itemsFinal));

			foreach($cItemBefore as $eItem) {
				\selling\ItemLib::delete($eItem);
			}

		}

		$eInvoiceFinal = $this->createFinal($eSale);
		$this->import('invoice');

		return $eInvoiceFinal;

	}

	/** Sans build() : le décor remet le journal dans l'état qu'un import d'avant ce lot laissait, sans pièce propre. */
	private function removePiece(\selling\Invoice $eInvoiceFinal): void {

		\journal\Operation::model()
			->whereDocument(\preaccounting\FecTakeoverLib::getDocument(\selling\InvoiceLib::getById($eInvoiceFinal['id'])))
			->delete();

	}

	/** Une déclaration mensuelle déposée sur la période. */
	private function declare(string $from, string $to): void {

		$eDeclaration = new \vat\Declaration([
			'from' => $from,
			'to' => $to,
			'limit' => date('Y-m-19', strtotime($to.' + 1 DAY')),
			'status' => \vat\Declaration::DECLARED,
			'declaredAt' => $to.' 10:00:00',
			'cerfa' => \vat\Declaration::CA3,
			'cerfaYear' => (int)substr($from, 0, 4),
			'financialYear' => $this->getFinancialYear(),
			'data' => [],
		]);

		\vat\Declaration::model()->insert($eDeclaration);

	}

	/** La pièce propre de la finale, quand `$isOwn`, à sa date et sa survenance, sinon son absence. */
	private function assertPiece(\selling\Invoice $eInvoiceFinal, bool $isOwn, string $date, string $occurredAt, string $label): void {

		$cOperation = \journal\Operation::model()
			->select(['date', 'occurredAt', 'description', 'hash'])
			->whereDocument(\preaccounting\FecTakeoverLib::getDocument(\selling\InvoiceLib::getById($eInvoiceFinal['id'])))
			->getCollection();

		if($isOwn === FALSE) {
			$this->assertTrue($cOperation->empty(), $label.' : la pièce de la finale porte la reprise');
			return;
		}

		$this->assertTrue($cOperation->notEmpty(), $label.' : la pièce propre est au journal');
		$this->assertEquals([$date], array_values(array_unique($cOperation->getColumn('date'))), $label.' : date de la pièce');
		$this->assertEquals([$occurredAt], array_values(array_unique($cOperation->getColumn('occurredAt'))), $label.' : survenance de la pièce');
		$this->assertEquals(1, count(array_unique($cOperation->getColumn('hash'))), $label.' : une seule pièce');
		$this->assertTrue(str_contains($cOperation->first()['description'], (string)\selling\InvoiceLib::getById($eInvoiceFinal['id'])['number']), $label.' : le libellé cite la finale');

	}

	/** Les lignes de la reprise au 4191 et au 44587 écrites depuis `$operationLast` : compte, sens, montant, taux. */
	private function getTakeoverLines(int $operationLast): array {

		return \journal\Operation::model()
			->select(['accountLabel', 'type', 'amount', 'vatRate'])
			->whereId('>', $operationLast)
			->or(
				fn() => $this->whereAccountLabel('LIKE', \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS.'%')->whereType(\journal\Operation::DEBIT),
				fn() => $this->whereAccountLabel('LIKE', \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS.'%')->whereType(\journal\Operation::CREDIT),
			)
			->sort(['accountLabel' => SORT_ASC, 'amount' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => $eOperation['accountLabel'].' '.$eOperation['type'].' '.$eOperation['amount'].' taux '.(float)$eOperation['vatRate']);

	}

	/** Les deux formulaires lus sur le même journal, la mensuelle au réel normal et l'annuelle au simplifié agricole. */
	private function getDeclarations(): array {

		$declarations = [];

		foreach([
			'CA3' => [\financialYear\FinancialYear::REEL_NORMAL, \financialYear\FinancialYear::MONTHLY],
			'CA12A' => [\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::ANNUALLY],
		] as $cerfa => [$vatSystem, $vatFrequency]) {

			$this->setVatSettings($vatSystem, $vatFrequency);
			$declarations[$cerfa] = $this->getDeclaration();

		}

		return $declarations;

	}

	/** Ce que la scène a fait bouger, case par case. */
	private function getDeclarationsDelta(array $before, array $after): array {

		$delta = [];

		foreach($after as $cerfa => $fields) {
			foreach($fields as $field => $value) {
				if(is_numeric($value)) {
					$moved = round((float)$value - (float)($before[$cerfa][$field] ?? 0.0), 2);
					if($moved !== 0.0) {
						$delta[$cerfa][$field] = $moved;
					}
				}
			}
		}

		return $delta;

	}

	/** La déclaration de la période du jour, par les appels de l'écran. */
	private function getDeclaration(): array {

		$eStructure = $this->getStructureAccounting();

		$allPeriods = VatLib::getAllPeriodForDeclaration($eStructure, $eStructure['eFinancialYear']);
		$period = array_find($allPeriods, fn(array $period) => $period['from'] <= \Clock::date() and $period['to'] >= \Clock::date());

		if($period === NULL) {
			throw new \Exception('No period for today, '.count($allPeriods).' found');
		}

		$vatParameters = VatLib::extractCurrentPeriod($allPeriods, $period['from']);
		$search = VatLib::getSearchForPeriod($vatParameters['from'], $vatParameters['to']);

		return VatLib::getVatDataDeclaration($eStructure, $vatParameters['financialYear'], $search, precision: 2, eFinancialYearCerfa: VatLib::getFinancialYearForCerfa($vatParameters));

	}

	/** Le régime de TVA de l'exercice du jour, écrit en base comme `setAccountingMode()`. */
	private function setVatSettings(string $vatSystem, string $vatFrequency): void {

		// Sans build() : le décor pose deux constantes du module, il n'y a ni saisie ni borne à valider
		\financialYear\FinancialYear::model()
			->whereStartDate('<=', \Clock::date())
			->whereEndDate('>=', \Clock::date())
			->update(['vatSystem' => $vatSystem, 'vatFrequency' => $vatFrequency]);

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** La tenue de la scène en cours, que testOwnPieceMatchesCarried() repose pour chaque variante. */
	private array $keeping = [];

	/** Parcourt les quatre tenues des deux assujettissements, chacune dans sa transaction. */
	private function eachKeeping(\Closure $scene): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($scene) {

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				$this->tearDown();
				$this->setUp();

				$this->keeping = [$accountingMode, $accountingType, $vatChargeability, $hasVat];
				$this->setClock('2026-06-10 12:00:00');

				if($this->prepare(...$this->keeping) === FALSE) {
					return;
				}

				$scene($accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', '.$keeping, $accountingType);

			}

		});

	}

	private function getExpected(): array {
		return \structure\Structure::getConnected()->conf()['hasVat'] ? self::EXPECTED_VAT : self::EXPECTED_NO_VAT;
	}

	/** La tenue posée sur l'exercice du jour, que l'horloge désigne. */
	private function prepare(string $accountingMode, string $accountingType, string $vatChargeability, bool $hasVat): bool {

		if($this->requireFinancialYear() === FALSE) {
			return FALSE;
		}

		$this->setAccountingMode($accountingMode);
		$this->setAccountingType($accountingType);
		$this->openAccount(self::ACCOUNT, 'Produits du décor');

		$this->setAdminOnline();
		$this->setHasVat($hasVat);
		$this->setVatChargeability($vatChargeability);

		return TRUE;

	}

	/** Un virement rapproché de la vente, sans facture : le règlement reste en source vente jusqu'à la finale. */
	private function paySale(\selling\Sale $eSale, float $amount): \payment\Payment {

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

	/** Un acompte réglé, sa facture d'acompte générée et rapprochée. */
	private function payDeposit(\selling\Sale $eSale, float $amount): \selling\Invoice {

		$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), $amount, $this->getMethodTransfer());
		$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));
		$this->reconcile($eInvoiceDeposit, $ePayment, $amount);

		return $eInvoiceDeposit;

	}

	private function createFinal(\selling\Sale $eSale): \selling\Invoice {
		return $this->setInvoiceGenerated($this->createInvoice($eSale));
	}

	private function payFinal(\selling\Invoice $eInvoiceFinal, float $amount): \payment\Payment {

		$ePayment = $this->createPayment($eInvoiceFinal, $amount, $this->getMethodTransfer());
		$this->reconcile($eInvoiceFinal, $ePayment, $amount);

		return $ePayment;

	}

	private function reconcile(\selling\Invoice $eInvoice, \payment\Payment $ePayment, float $amount): void {

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount(\bank\Cashflow::CREDIT, $amount, 'Virement du décor'),
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])->find(fn(\payment\Payment $e) => $e->is($ePayment), limit: 1, default: new \payment\Payment()),
			'invoice' => \selling\InvoiceLib::getById($eInvoice['id']),
			'amount' => $amount,
		]));

	}

	/** L'import du mois, comme le bouton de la source. */
	private function import(string $type): void {
		\preaccounting\ImportLib::do($this->getStructureAccounting(), $type, substr(\Clock::date(), 0, 7).'-01', new \cash\Register(), \invoicing\Invoicing::OUT);
	}

	private function getOperationLast(): int {
		return (int)(\journal\Operation::model()->select(['last' => new \Sql('MAX(id)', 'int')])->get()['last'] ?? 0);
	}

	/** Les soldes des écritures écrites depuis `$operationLast`, au crédit. */
	private function getBalances(int $operationLast): array {

		$balances = self::BALANCES;

		foreach(\journal\Operation::model()
			->select(['accountLabel', 'type', 'amount'])
			->whereId('>', $operationLast)
			->getCollection() as $eOperation) {

			foreach(array_keys($balances) as $class) {
				if(str_starts_with($eOperation['accountLabel'], (string)$class)) {
					$balances[$class] = round($balances[$class] + ($eOperation['type'] === \journal\Operation::CREDIT ? $eOperation['amount'] : -$eOperation['amount']), 2);
				}
			}

		}

		return $balances;

	}

	/** Une structure non assujettie vend sans TVA : sa vente le porte, ses articles n'ont pas de taux. */
	private function getSaleProperties(): array {
		return ['hasVat' => \structure\Structure::getConnected()->conf()['hasVat']];
	}

	private function getItems(array $items): array {

		$hasVat = \structure\Structure::getConnected()->conf()['hasVat'];

		return array_map(function(array $item) use($hasVat) {

			[$amount, $vatRate] = $item;

			$eProduct = $this->createProduct('Produit '.uniqid());
			$eProduct['privateAccountNumber'] = self::ACCOUNT;
			$eProduct['proAccountNumber'] = self::ACCOUNT;
			\product\ProductLib::update($eProduct, ['privateAccountNumber', 'proAccountNumber']);

			return [$amount, $hasVat ? $vatRate : 0.0, $eProduct];

		}, $items);

	}

	/** L'assujettissement de la structure, écrit en base et relu par la structure connectée, qui le mémoïse. */
	private function setHasVat(bool $hasVat): void {

		// Sans build() : le décor pose un booléen déjà typé, il n'y a ni saisie ni borne à valider
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

	}

}
?>
