<?php
namespace vat;

/**
 * Une vente réglée par un acompte puis par sa finale, importée au journal, déclare la base et la taxe de la vente,
 * taux par taux (CGI, art. 266, 1, a) : l'acompte entre pour son hors taxe, sa reprise par la finale l'en sort au même
 * taux, et le produit de la reprise entre aux taux de la finale (\preaccounting\ImportLib::getDepositVat(),
 * VatLib::getTurnoverOperations()). Rien ne part en opérations non imposables (case 0033, E2, de la CA3) que la vente
 * ne porte à 0 %.
 *
 * Le chemin est celui de l'écran (`accounting/vat/page/vat.p.php`, onglet `cerfa`) : période, exercice du formulaire,
 * recherche, puis `VatLib::getVatDataDeclaration()`, lu avant et après la scène, au centime. Chaque scène a sa
 * transaction : la CA12A liquide base × taux sur le cumul de la période, deux scènes d'une même période mêleraient
 * leurs arrondis.
 *
 * Les attendus sont posés à la main d'après la vente : 100 € TTC à 5,5 % font 100 ÷ 1,055 = 94,79 € de base et
 * 5,21 € de taxe ; 60 € à 5,5 % et 40 € à 20 % font 56,87 € et 3,13 €, puis 33,33 € et 6,67 € ; 33,32 € à 0 % et
 * 66,68 € à 5,5 % font 33,32 € en 0033, puis 63,20 € et 3,48 €. La CA12A déclare base × taux, qui donne ici la même
 * taxe (94,79 × 5,5 % = 5,21). L'acompte de 50 € porte la moitié de la taxe de la vente à chaque taux, celle que sa
 * facture mentionne : 2,61 € sur 47,39 € ; 1,57 € sur 28,43 € et 3,34 € sur 16,66 € ; 1,74 € sur 31,60 €. Un
 * acompte à 0 % sur une vente qui devient taxée en partie n'a pas de base taxée : la vente entière se déclare à la
 * finale.
 *
 * À l'engagement sur les encaissements, la base passe avec la taxe basculée, pour ce que la facture énonce à ce taux
 * (VatLib::getFlipBases()) : 1,57 € basculés font passer les 28,43 € de l'acompte, et non 1,57 ÷ 5,5 % = 28,55 €.
 */
class DepositTakeoverDeclarationTest extends \preaccounting\FecFixtureTest {

	private const ACCOUNTS = ['0' => '708', '5.5' => '701', '10' => '706', '20' => '707'];
	private const FIELDS = ['5.5' => '0105', '10' => '0151', '20' => '0207'];
	private const FIELD_EXEMPT = '0033';

	/** `[lignes de la vente à l'acompte, base et taxe attendues par taux, 0033 attendue, lignes de la vente à la finale]`. */
	private const SCENES = [
		'à 5,5 %' => [[[100.00, 5.5]], ['5.5' => [94.79, 5.21]], 0.00, []],
		'à 5,5 % et 20 %' => [[[60.00, 5.5], [40.00, 20.0]], ['5.5' => [56.87, 3.13], '20' => [33.33, 6.67]], 0.00, []],
		'à 0 % et 5,5 %' => [[[33.32, 0.0], [66.68, 5.5]], ['5.5' => [63.20, 3.48]], 33.32, []],
		'acompte à 0 %, vente à 0 % et 5,5 %' => [[[100.00, 0.0]], ['5.5' => [63.20, 3.48]], 33.32, [[33.32, 0.0], [66.68, 5.5]]],
	];

	/** La base et la taxe de l'acompte de 50 € par taux, la période de l'acompte. */
	private const DEPOSITS = [
		'à 5,5 %' => ['5.5' => [47.39, 2.61]],
		'à 5,5 % et 20 %' => ['5.5' => [28.43, 1.57], '20' => [16.66, 3.34]],
		'à 0 % et 5,5 %' => ['5.5' => [31.60, 1.74]],
		'acompte à 0 %, vente à 0 % et 5,5 %' => ['5.5' => [0.00, 0.00]],
	];

	/** Les deux formulaires sur deux périodes : régime, fréquence, jour de l'acompte, jour de la finale. */
	private const PERIODS = [
		'CA3' => [\financialYear\FinancialYear::REEL_NORMAL, \financialYear\FinancialYear::QUARTERLY, '2026-02-16', '2026-05-18'],
		'CA12A' => [\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::ANNUALLY, '2026-12-10', '2027-01-18'],
	];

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

	public function testOnePeriod(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				foreach(self::SCENES as $scene => [$items, $expected, $exempt, $itemsFinal]) {

					$this->tearDown();
					$this->setUp();

					$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', '.$keeping.', '.$scene;

					if($this->prepare($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
						return;
					}

					$before = $hasVat ? $this->getDeclarations() : $this->getTaxedSales();

					$this->playOnePeriod($items, $itemsFinal);

					if($hasVat === FALSE) {
						$this->assertEquals($before, $this->getTaxedSales(), $label.' : aucune base taxée');
						continue;
					}

					$after = $this->getDeclarations();

					foreach(['CA3', 'CA12A'] as $cerfa) {
						$this->assertDeclared($before[$cerfa], $after[$cerfa], $expected, $exempt, $cerfa, $label.', '.$cerfa);
					}

				}

			}

		});

	}

	/**
	 * L'onglet « Écritures de vente » du journal de TVA lit l'acompte de 50 € à 5,5 % pour ce que sa facture mentionne :
	 * 50,00 € TTC, 47,39 € HT et 2,61 € de TVA, au taux calculé de 5,5 sans écart. Le 4191 porte le TTC et la TVA lui
	 * est rattachée (\preaccounting\ImportLib::getDepositVat()) : le hors taxe est le TTC moins la taxe. La finale, dont
	 * le produit porte le hors taxe, garde sa lecture. Sans TVA, l'onglet n'a aucune ligne d'acompte. Le rendu est celui
	 * de l'onglet, la collection préparée comme la page (`accounting/vat/page/vat.p.php`).
	 */
	public function testJournal(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				$this->tearDown();
				$this->setUp();

				$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', '.$keeping;

				if($this->prepare($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
					return;
				}

				$operationLast = $this->getOperationLast();

				$this->playOnePeriod([[100.00, 5.5]], []);

				if($hasVat) {
					$this->setVatSettings(\financialYear\FinancialYear::REEL_NORMAL, \financialYear\FinancialYear::MONTHLY);
					[$vatParameters, $search] = $this->getPeriodSearch();
				} else {
					$search = VatLib::getSearchForPeriod(substr(\Clock::date(), 0, 7).'-01', date('Y-m-t', strtotime(\Clock::date())));
				}

				$search->validateSort(['date']);

				$cOperation = \journal\OperationLib::getAllForVatJournal('sell', $search, NULL)
					->find(fn(\journal\Operation $eOperation) => $eOperation['id'] > $operationLast);

				\journal\OperationLib::fillVatJournal($cOperation);

				$cOperationDeposit = $cOperation->find(fn(\journal\Operation $eOperation) => (
					$eOperation['operation']->notEmpty() and
					\account\AccountLabelLib::isFromClass($eOperation['operation']['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS)
				));

				if($hasVat === FALSE) {
					$this->assertEquals(0, $cOperationDeposit->count(), $label.' : aucune ligne d\'acompte');
					continue;
				}

				$html = new VatUi()->getOperationsTab($this->getStructureAccounting(), 'sell', $cOperation, $vatParameters);

				$this->assertFalse(str_contains($html, \util\TextUi::money(52.61)), $label.' : pas de TTC de 52,61 €');
				$this->assertFalse(str_contains($html, 'color-danger'), $label.' : aucun écart de taux');

				foreach($cOperationDeposit as $eOperation) {

					$this->assertEquals(
						['amountIncludingVat' => 50.00, 'amountExcludingVat' => 47.39, 'vat' => 2.61, 'vatRate' => 5.5, 'isVatRateGap' => FALSE],
						$eOperation['vatJournal'],
						$label.' : acompte de 50 € TTC'
					);

					$this->assertTrue(str_contains($html, \util\TextUi::money(47.39)), $label.' : HT de 47,39 € à l\'écran');

				}

				$cOperationProduct = $cOperation->find(fn(\journal\Operation $eOperation) => (
					$eOperation['operation']->notEmpty() and
					\account\AccountLabelLib::isFromClass($eOperation['operation']['accountLabel'], (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS)
				));

				// La finale porte le reste de la vente : 94,79 − 47,39 = 47,40 € de base et 5,21 − 2,61 = 2,60 € de taxe
				foreach($cOperationProduct as $eOperation) {
					$this->assertEquals(
						['amountIncludingVat' => 50.00, 'amountExcludingVat' => 47.40, 'vat' => 2.60, 'vatRate' => 5.5, 'isVatRateGap' => FALSE],
						$eOperation['vatJournal'],
						$label.' : finale de 50 € TTC'
					);
				}

				// Journal de TVA du livre journal, indexé par compte puis par mois, comme la page le lit. Ses totaux sur la
				// période : acompte 50,00 TTC dont 2,61 de TVA, finale 50,00 TTC dont 2,60, soit 100,00 TTC, 94,79 HT
				// (100,00 − 5,21) et 5,21 de TVA, taux 5,5 sur chaque ligne
				$totals = ['withVat' => 0.0, 'withoutVat' => 0.0, 'vat' => 0.0];

				foreach(\journal\OperationLib::getAllForVatJournal('sell', $search) as $ccOperation) {

					$ccOperationKept = new \Collection()->setDepth(2);

					foreach($ccOperation as $month => $cOperationMonth) {

						$cOperationKept = $cOperationMonth->find(fn(\journal\Operation $eOperation) => $eOperation['id'] > $operationLast);

						if($cOperationKept->notEmpty()) {
							\journal\OperationLib::fillVatJournal($cOperationKept);
							$ccOperationKept[$month] = $cOperationKept;
						}

					}

					foreach(\journal\OperationLib::getVatJournalTotals($ccOperationKept)['period'] as $key => $value) {
						$totals[$key] = round($totals[$key] + $value, 2);
					}

				}

				$isPending = ($accountingType === \financialYear\FinancialYear::ACCRUAL and $vatChargeability === \structure\Configuration::CASH);

				if($isPending) {
					// La TVA basculée au règlement n'a pas d'écriture d'origine : ni TTC ni HT au total
					$this->assertEquals(0.0, $totals['withVat'], $label.' : TTC du journal de TVA');
					$this->assertEquals(0.0, $totals['withoutVat'], $label.' : HT du journal de TVA');
				} else {
					$this->assertEquals(['withVat' => 100.00, 'withoutVat' => 94.79, 'vat' => 5.21], $totals, $label.' : totaux du journal de TVA');
				}

				// À l'engagement sur les encaissements, la TVA de l'acompte attend au 44588 : la bascule du règlement n'a pas
				// d'écriture d'origine, l'onglet n'a donc aucune ligne d'acompte ni de produit
				$this->assertEquals($isPending ? 0 : 1, $cOperationDeposit->count(), $label.' : lignes d\'acompte');
				$this->assertEquals($isPending ? 0 : 1, $cOperationProduct->count(), $label.' : lignes de produit');

			}

		});

	}

	/**
	 * L'acompte dans une période, la finale et son règlement dans la suivante : deux trimestres en CA3, deux exercices en
	 * CA12A. Aux débits, en trésorerie et au livre, la période de l'acompte porte sa base hors taxe et sa taxe, et la
	 * suivante le reste de la vente. La CA12A liquide chaque période en base × taux.
	 */
	public function testTwoPeriods(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			foreach(array_keys(self::PERIODS) as $cerfa) {

				foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

					foreach(self::SCENES as $scene => [$items, $expected, $exempt, $itemsFinal]) {

						$this->tearDown();
						$this->setUp();

						$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', '.$cerfa.', '.$keeping.', '.$scene;

						[$vatSystem, $vatFrequency, $dateDeposit, $dateFinal] = self::PERIODS[$cerfa];

						foreach([$dateDeposit, $dateFinal] as $date) {

							$this->setClock($date.' 12:00:00');

							if($this->prepare($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
								return;
							}

							$this->setVatSettings($vatSystem, $vatFrequency);

						}

						$before = $hasVat ? $this->getDeclarationsByDate([$dateDeposit, $dateFinal]) : $this->getTaxedSalesByDate([$dateDeposit, $dateFinal]);

						$this->playTwoPeriods($items, $itemsFinal, $dateDeposit, $dateFinal);

						if($hasVat === FALSE) {
							$this->assertEquals($before, $this->getTaxedSalesByDate([$dateDeposit, $dateFinal]), $label.' : aucune base taxée');
							continue;
						}

						$after = $this->getDeclarationsByDate([$dateDeposit, $dateFinal]);

						$expectedDeposit = self::DEPOSITS[$scene];
						$expectedFinal = [];

						foreach($expected as $vatRate => [$base, $tax]) {
							$expectedFinal[$vatRate] = [round($base - $expectedDeposit[$vatRate][0], 2), round($tax - $expectedDeposit[$vatRate][1], 2)];
						}

						$this->assertDeclared($before[$dateDeposit], $after[$dateDeposit], $expectedDeposit, 0.0, $cerfa, $label.', période de l\'acompte');
						$this->assertDeclared($before[$dateFinal], $after[$dateFinal], $expectedFinal, $exempt, $cerfa, $label.', période de la finale');

					}

				}

			}

		});

	}

	/**
	 * Une vente de production au livre des recettes, au simplifié agricole annuel, recopiée de ses écritures : 1 003,99 €
	 * TTC à 5,5 % et 7,31 € à 20 %, un acompte de 384,34 € le 9 janvier (381,56 € et 2,78 €, au prorata de la vente), la
	 * finale réglée 626,96 € le 5 juin. La CA12A 2026 déclare la vente : 1 003,99 ÷ 1,055 = 951,65 € de base à 5,5 %, soit
	 * 52,34 € de taxe, et 7,31 ÷ 1,2 = 6,09 € à 20 %, soit 1,22 €. Le 44571 porte 53,56 €. Supprimées au journal puis
	 * importées de nouveau mois par mois, les pièces sont celles d'un premier import.
	 */
	public function testCashReceiptsAnnual(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($accountingMode !== \financialYear\FinancialYear::CASH_RECEIPTS or $hasVat === FALSE) {
				return;
			}

			$this->tearDown();
			$this->setUp();

			foreach(['2026-01-09', '2026-06-05'] as $date) {

				$this->setClock($date.' 12:00:00');

				if($this->prepare($accountingMode, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, $hasVat) === FALSE) {
					return;
				}

				$this->setVatSettings(\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::ANNUALLY);

			}

			$before = $this->getDeclaration();
			$operationLast = $this->getOperationLast();

			$this->setClock('2026-01-09 12:00:00');

			$eSale = $this->createSaleWithItems($this->getItems([[1003.99, 5.5], [7.31, 20.0]]), $this->getSaleProperties() + ['deliveredAt' => '2026-06-05'], withPayment: FALSE);
			$ePaymentDeposit = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 384.34, $this->getMethodTransfer());
			$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePaymentDeposit));
			$this->reconcile($eInvoiceDeposit, $ePaymentDeposit, 384.34);
			$this->import();

			$this->setClock('2026-06-05 12:00:00');

			$eInvoiceFinal = $this->createInvoice($eSale);
			$ePaymentFinal = $this->createPayment($eInvoiceFinal, 626.96, $this->getMethodTransfer());
			$this->reconcile($eInvoiceFinal, $ePaymentFinal, 626.96);
			$this->import();

			$imported = $this->getOperations($operationLast);
			$expected = ['5.5' => [951.65, 52.34], '20' => [6.09, 1.22]];

			$this->assertDeclared($before, $this->getDeclaration(), $expected, 0.0, 'CA12A', 'livre des recettes, CA12A 2026');
			$this->assertEquals(53.56, $this->getVatCollected($operationLast), 'livre des recettes : le 44571 porte la taxe de la vente');

			// Le geste : la pièce de la finale supprimée au journal, puis celle de l'acompte, et l'import de janvier puis de juin
			foreach([$ePaymentFinal, $ePaymentDeposit] as $ePayment) {
				$hash = \payment\Payment::model()->select(['accountingHash'])->whereId($ePayment['id'])->get()['accountingHash'];
				\journal\OperationLib::delete(\journal\Operation::model()->select(['id', 'hash'])->whereHash($hash)->get());
			}

			$operationReimport = $this->getOperationLast();

			foreach(['2026-01-09', '2026-06-05'] as $date) {
				$this->setClock($date.' 12:00:00');
				$this->import();
			}

			$this->assertEquals(array_values($imported), array_values($this->getOperations($operationReimport)), 'livre des recettes : importées de nouveau, les pièces sont celles d\'un premier import');
			$this->assertDeclared($before, $this->getDeclaration(), $expected, 0.0, 'CA12A', 'livre des recettes, CA12A 2026 après le geste');

		});

	}

	/**
	 * La même vente, ses lignes laissées telles que l'import d'avant ce correctif les écrivait, et déclarée sans
	 * geste. Le 4191 de l'acompte porte ses taux, la reprise de la finale aucun : à 5,5 %, l'acompte entre pour
	 * 381,56 − 19,89 = 361,67 €, la finale pour 590,29 €, et son produit de reprise, au taux 0, n'en sort rien, soit
	 * 951,96 € de base et 951,96 × 5,5 % = 52,36 € de taxe ; à 20 %, 2,78 − 0,46 = 2,32 € et 3,46 €, soit 5,78 € et
	 * 1,16 €. La CA12A porte 53,52 €, 4 centimes de moins que les 53,56 € dus, et 1,18 € de moins que les 54,70 €
	 * qu'elle portait avant ce correctif.
	 */
	public function testCashReceiptsAnnualImportedBefore(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($accountingMode !== \financialYear\FinancialYear::CASH_RECEIPTS or $hasVat === FALSE) {
				return;
			}

			$this->tearDown();
			$this->setUp();

			foreach(['2026-01-09', '2026-06-05'] as $date) {

				$this->setClock($date.' 12:00:00');

				if($this->prepare($accountingMode, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, $hasVat) === FALSE) {
					return;
				}

				$this->setVatSettings(\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::ANNUALLY);

			}

			$before = $this->getDeclaration();
			$operationLast = $this->getOperationLast();

			$this->setClock('2026-01-09 12:00:00');

			$eSale = $this->createSaleWithItems($this->getItems([[1003.99, 5.5], [7.31, 20.0]]), $this->getSaleProperties() + ['deliveredAt' => '2026-06-05'], withPayment: FALSE);
			$ePaymentDeposit = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 384.34, $this->getMethodTransfer());
			$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePaymentDeposit));
			$this->reconcile($eInvoiceDeposit, $ePaymentDeposit, 384.34);
			$this->import();

			$this->setClock('2026-06-05 12:00:00');

			$eInvoiceFinal = $this->createInvoice($eSale);
			$ePaymentFinal = $this->createPayment($eInvoiceFinal, 626.96, $this->getMethodTransfer());
			$this->reconcile($eInvoiceFinal, $ePaymentFinal, 626.96);
			$this->import();

			$this->degrade($operationLast);

			// La finale de l'import d'avant retirait de son 44571 la TVA de l'acompte au prorata de ses taux, pas au taux de
			// l'acompte : ses propres lignes de produit et de TVA, relues sur origin/main
			$amountsBefore = [6 => 590.29, 7 => 32.14, 8 => 3.46, 9 => 1.07];
			$cOperation = \journal\Operation::model()->select(['id'])->whereId('>', $operationLast)->sort(['id' => SORT_ASC])->getCollection();

			foreach(array_values($cOperation->getIds()) as $position => $operationId) {
				if(isset($amountsBefore[$position])) {
					// Sans build() : le décor remet les montants qu'un import d'avant écrivait, que le produit n'écrit plus
					\journal\Operation::model()->update(new \journal\Operation(['id' => $operationId]), ['amount' => $amountsBefore[$position]]);
				}
			}

			// Les lignes que l'import d'avant écrivait pour cette vente, relues sur origin/main, les deux 512 du règlement
			// en moins : le décor rapproche le règlement sans écrire la banque dans ces pièces
			$this->assertEquals([
				'41910000 credit 381.56 taux 5.5 vat-std-collected 44571',
				'44571000 credit 19.89 taux 0 vat-std-collected sans compte',
				'44587000 debit 19.89 taux 0 vat-hc sans compte',
				'41910000 credit 2.78 taux 20 vat-std-collected 44571',
				'44571000 credit 0.46 taux 0 vat-std-collected sans compte',
				'44587000 debit 0.46 taux 0 vat-hc sans compte',
				'70000000 credit 590.29 taux 5.5 vat-std-collected 44571',
				'44571000 credit 32.14 taux 0 vat-std-collected sans compte',
				'70000000 credit 3.46 taux 20 vat-std-collected 44571',
				'44571000 credit 1.07 taux 0 vat-std-collected sans compte',
				'41910000 debit 381.56 taux 0 vat-std sans compte',
				'44587000 credit 19.89 taux 0 vat-hc sans compte',
				'41910000 debit 2.78 taux 0 vat-std sans compte',
				'44587000 credit 0.46 taux 0 vat-hc sans compte',
				'70000000 credit 361.67 taux 0 vat-std-collected sans compte',
				'70000000 credit 2.32 taux 0 vat-std-collected sans compte',
			], array_values($this->getOperations($operationLast)), 'livre des recettes : les lignes de l\'import d\'avant');

			// La reprise de l'acompte, 361,67 + 2,32 = 363,99 € au taux 0, n'est pas une « opération exonérée de TVA
			// constituant votre chiffre d'affaires » (notice 3517-AGR, ligne 02) : son chiffre d'affaires est déjà déclaré aux
			// taux de l'acompte. La vente n'a aucun produit à 0 %, la ligne 02 vaut 0
			$this->assertDeclared($before, $this->getDeclaration(), ['5.5' => [951.96, 52.36], '20' => [5.78, 1.16]], 0.0, 'CA12A', 'livre des recettes, CA12A 2026 sans geste');
			$this->assertEquals(53.56, $this->getVatCollected($operationLast), 'livre des recettes : le 44571 porte la taxe de la vente');

		});

	}

	/**
	 * Un acompte de 50 € à 20 % sur une vente de 100 € à 20 %, devenue ensuite 100 € à 0 %. La facture d'acompte porte
	 * 8,34 € de taxe, la moitié des 16,67 € de la vente d'alors, sur 41,66 € de base : cette taxe reste due du seul fait de sa
	 * facturation (CGI, art. 283, 3 ; repris au 1er janvier 2027 par CIBS, art. L212-9 ; CIBS, art. L215-11), et la finale,
	 * qui ne porte plus ce taux, ne la reprend pas. La CA3 la déclare par le 4457 ; la CA12A liquide base × taux, 41,66 ×
	 * 20 % = 8,33 €. Les opérations non imposables (0033 de la CA3, ligne 02 de la CA12A) ne portent que le chiffre
	 * d'affaires que l'acompte n'a pas déjà déclaré : 100 − 8,34 = 91,66 € hors taxe, dont 41,66 € déclarés à 20 %, soit
	 * 50,00 €.
	 */
	public function testRateDropped(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				$this->tearDown();
				$this->setUp();

				$label = $accountingMode.', '.$keeping.', taux disparu';

				if($this->prepare($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
					return;
				}

				$before = $this->getDeclarations();

				$this->playOnePeriod([[100.00, 20.0]], [[100.00, 0.0]]);

				$after = $this->getDeclarations();

				foreach(['CA3', 'CA12A'] as $cerfa) {
					$this->assertDeclared($before[$cerfa], $after[$cerfa], ['20' => [41.66, 8.34]], 50.00, $cerfa, $label.', '.$cerfa);
				}

			}

		});

	}

	/**
	 * Une vente de 60 € TTC à 5,5 % et 40 € à 20 %, un acompte de 50 € (30 € à 5,5 %, 28,43 € et 1,57 € ; 20 € à 20 %,
	 * 16,66 € et 3,34 €), puis une finale de 100 € tout à 5,5 %. La finale mentionne 94,79 € de base et 5,21 € de taxe à
	 * 5,5 %, et remplace les 1,57 € de l'acompte à ce taux ; les 3,34 € à 20 %, taux qu'elle ne porte pas, restent dus
	 * du seul fait de la facture d'acompte (CGI, art. 283, 3) : 8,55 € en tout. La base à 5,5 % est celle de la finale,
	 * 94,79 €, et non le produit de la reprise, 100 − 8,55 = 91,45 € ; à 20 %, l'acompte, 16,66 €. Rien n'est non
	 * imposable. La CA12A liquide 94,79 × 5,5 % = 5,21 € et 16,66 × 20 % = 3,33 €.
	 *
	 * Puis la structure retouche à la main le produit de la finale de 10,00 € : la déclaration lit le journal tel qu'il
	 * est, et la base à 5,5 % monte de 10,00 €.
	 */
	public function testRateDroppedPartly(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				$this->tearDown();
				$this->setUp();

				$label = $accountingMode.', '.$keeping.', un taux disparu sur deux';

				if($this->prepare($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
					return;
				}

				$before = $this->getDeclarations();
				$operationLast = $this->getOperationLast();

				$this->playOnePeriod([[60.00, 5.5], [40.00, 20.0]], [[100.00, 5.5]]);

				$after = $this->getDeclarations();

				foreach(['CA3', 'CA12A'] as $cerfa) {
					$this->assertDeclared($before[$cerfa], $after[$cerfa], ['5.5' => [94.79, 5.21], '20' => [16.66, 3.34]], 0.00, $cerfa, $label.', '.$cerfa);
				}

				$eOperation = \journal\Operation::model()
					->select(['id', 'amount'])
					->whereId('>', $operationLast)
					->whereAccountLabel('LIKE', \account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'%')
					->whereVatRate(5.5)
					->whereType(\journal\Operation::CREDIT)
					->sort(['id' => SORT_ASC])
					->get();

				// Sans build() : le décor retouche le montant d'une ligne comme la structure le ferait au journal
				\journal\Operation::model()->update($eOperation, ['amount' => round($eOperation['amount'] + 10.00, 2)]);

				$afterHand = $this->getDeclarations();

				foreach(['CA3', 'CA12A'] as $cerfa) {
					$baseDeclared = round(($afterHand[$cerfa]['centime']['0105-base'] ?? 0.0) - ($before[$cerfa]['centime']['0105-base'] ?? 0.0), 2);
					$this->assertEquals(104.79, $baseDeclared, $label.', '.$cerfa.' : la ligne retouchée se lit telle que le journal la porte');
				}

			}

		});

	}

	/**
	 * La scène du taux disparu en partie (testRateDroppedPartly), le 4191 sans plan de TVA (`vatClass` vide) : le 4191 du
	 * taux disparu reçoit la règle standard de l'import, et non celle de son compte, et la déclaration est la même.
	 */
	public function testRateDroppedPartlyWithoutVatClass(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				$this->tearDown();
				$this->setUp();

				$label = $accountingMode.', '.$keeping.', un taux disparu sur deux, 4191 sans plan de TVA';

				if($this->prepare($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
					return;
				}

				// Sans build() : le décor retire le plan de TVA du 4191, comme sur une base où il n'en a jamais eu
				\account\Account::model()
					->whereClass('LIKE', \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS.'%')
					->update(['vatClass' => NULL]);

				$eStructure = $this->getStructureAccounting();
				\account\AccountLib::emptyCache($eStructure, $eStructure['eFinancialYear']);

				$before = $this->getDeclarations();
				$operationLast = $this->getOperationLast();

				$this->playOnePeriod([[60.00, 5.5], [40.00, 20.0]], [[100.00, 5.5]]);

				$after = $this->getDeclarations();

				foreach(['CA3', 'CA12A'] as $cerfa) {
					$this->assertDeclared($before[$cerfa], $after[$cerfa], ['5.5' => [94.79, 5.21], '20' => [16.66, 3.34]], 0.00, $cerfa, $label.', '.$cerfa);
				}

				// Ligne à ligne : getColumn() écarte les NULL, et un 4191 sans règle ne s'y lirait pas
				$rules = \journal\Operation::model()
					->select(['vatRule'])
					->whereId('>', $operationLast)
					->whereAccountLabel('LIKE', \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS.'%')
					->whereVatRate(20.0)
					->whereType(\journal\Operation::DEBIT)
					->getCollection()
					->makeArray(fn(\journal\Operation $eOperation) => $eOperation['vatRule']);

				$this->assertEquals([\journal\Operation::VAT_STD], $rules, $label.' : le 4191 du taux disparu sous la règle standard');

			}

		});

	}

	/**
	 * Une déclaration déposée garde les montants enregistrés à son dépôt, que la lecture de la base sur la facture ne
	 * recalcule pas ; rouverte et réenregistrée, elle prend la base lue sur la facture (Declaration::acceptUpdate(),
	 * DeclarationLib::saveCerfa()). Aux encaissements, la déclaration de l'acompte de testDepositBaseOnInvoice(), CA3
	 * trimestrielle puis CA12A annuelle, est enregistrée puis déposée ; le décor y remet les cases et la photo de la
	 * comptabilité (`collectedData`) que le dépôt d'avant ce lot écrivait, la base déduite de la taxe basculée : 1,57 ÷ 5,5 %
	 * = 28,55 €, qui s'arrondit à l'euro au-dessus des 28,43 € de la facture.
	 *
	 * Déposée, cette photo se compare à la comptabilité relue selon sa propre règle (VatLib::getSearchForPhoto()) : aucun
	 * écart tant que le journal n'a pas bougé, une taxe basculée retouchée depuis le dépôt est signalée, un 4191 retouché,
	 * qui ne déplace que la base lue sur la facture, ne l'est pas, comme avant ce lot. Repassée en brouillon, elle se
	 * compare de même, le statut ne disant pas si elle a été déposée ; l'envoi la compare à la règle du jour. Une photo prise après ce lot se compare à la base de la facture : le 4191 retouché est
	 * signalé.
	 */
	public function testDepositBaseFiledThenReopened(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($accountingMode !== \financialYear\FinancialYear::ACCOUNTING or $hasVat === FALSE) {
				return;
			}

			foreach(self::PERIODS as $cerfa => [$vatSystem, $vatFrequency, $dateDeposit, $dateFinal]) {

				$this->tearDown();
				$this->setUp();

				$label = $accountingMode.', engagement, encaissements, '.$cerfa.', déclaration déposée puis rouverte';

				foreach([$dateDeposit, $dateFinal] as $date) {

					$this->setClock($date.' 12:00:00');

					if($this->prepare($accountingMode, \financialYear\FinancialYear::ACCRUAL, \structure\Configuration::CASH, $hasVat) === FALSE) {
						return;
					}

					$this->setVatSettings($vatSystem, $vatFrequency);

				}

				$before = $this->getDeclarationsByDate([$dateDeposit]);
				$operationLast = $this->getOperationLast();

				$this->playTwoPeriods([[60.00, 5.5], [40.00, 20.0]], [], $dateDeposit, $dateFinal);

				$this->setClock($dateDeposit.' 12:00:00');

				$eStructure = $this->getStructureAccounting();
				[$vatParameters, $search] = $this->getPeriodSearch();
				['from' => $from, 'to' => $to, 'financialYear' => $eFinancialYear] = $vatParameters;

				// Une déclaration s'enregistre une fois sa période finie (Declaration::isWritable())
				$this->setClock($dateFinal.' 12:00:00');

				$eDeclarationPrevious = DeclarationLib::getByDates($from, $to);

				if($eDeclarationPrevious->notEmpty()) {
					DeclarationLib::delete($eDeclarationPrevious);
				}

				$baseToday = round(($before[$dateDeposit]['centime']['0105-base'] ?? 0.0) + 28.43);
				$baseFiled = round(($before[$dateDeposit]['centime']['0105-base'] ?? 0.0) + 28.55);
				$this->assertDiffer($baseToday, $baseFiled, $label.' : la base d\'avant ce lot et celle de la facture s\'écartent à l\'euro');

				DeclarationLib::saveCerfa($eStructure, $eFinancialYear, $from, $to, VatLib::getVatDataToSave($eStructure, $eFinancialYear, $search, [], FALSE), $to);
				$eDeclaration = DeclarationLib::getByDates($from, $to);

				$this->assertEquals($baseToday, round((float)$eDeclaration['data']['0105-base']), $label.' : l\'enregistrement prend la base de la facture');

				DeclarationLib::declare($eDeclaration);

				$eDeclaration = DeclarationLib::getByDates($from, $to);
				$collectedAfter = $eDeclaration['collectedData'];

				$this->assertEquals($baseToday, round((float)$collectedAfter['0105-base']), $label.' : la photo du dépôt porte la base de la facture');
				$this->assertTrue($collectedAfter[VatLib::FLIP_BASE_KEY] ?? FALSE, $label.' : la photo du dépôt dit sa règle de la base');

				// Les cases et la photo que le dépôt d'avant ce lot écrivait : la comptabilité relue selon la base déduite de la
				// taxe, sans la clé de la règle, avec les factures reçues que l'enregistrement a comptées
				$searchDeduced = VatLib::getSearchForPeriod($from, $to);
				$searchDeduced->set('flipBaseDeduced', TRUE);

				$dataBefore = VatLib::getVatDataToSave($eStructure, $eFinancialYear, $searchDeduced, [], FALSE, $eDeclaration);
				$collectedBefore = VatLib::getCollectedData($eStructure, $eFinancialYear, $searchDeduced, precision: 0, eDeclaration: $eDeclaration)
					+ array_intersect_key($collectedAfter, [DeclarationPurchaseLib::COLLECTED_KEY => TRUE]);

				$this->assertEquals($baseFiled, round((float)$collectedBefore['0105-base']), $label.' : la photo d\'avant ce lot porte la base déduite de la taxe');

				// Sans build() : le décor remet les cases et la photo d'un dépôt d'avant ce lot, que le produit n'écrit plus
				Declaration::model()->update($eDeclaration, [
					'data' => $dataBefore,
					'collectedData' => $collectedBefore,
				]);

				$eDeclarationFiled = DeclarationLib::getByDates($from, $to);

				$this->assertDiffer(NULL, $eDeclarationFiled['declaredAt'], $label.' : déposée');
				$this->assertEquals($baseFiled, round((float)$eDeclarationFiled['data']['0105-base']), $label.' : déposée, elle garde la base enregistrée');
				$this->assertEquals($baseToday, round((float)VatLib::getVatDataDeclaration($eStructure, $eFinancialYear, VatLib::getSearchForPeriod($from, $to), precision: 0, eDeclaration: $eDeclarationFiled)['0105-base']), $label.' : la période déclare la base de la facture');
				$this->assertEquals([], VatLib::getAccountingChanges($eStructure, VatLib::getSearchForPeriod($from, $to), $eDeclarationFiled), $label.' : la règle de la base, et non le journal, a changé depuis le dépôt : aucun écart signalé');

				// Sans build() : le décor retouche la taxe basculée de l'acompte comme la structure le ferait au journal
				$eOperationFlip = \journal\Operation::model()
					->select(['id', 'amount'])
					->whereId('>', $operationLast)
					->whereAccountLabel('LIKE', \account\AccountSetting::VAT_SELL_CLASS_PREFIX.'%')
					->whereVatRate(5.5)
					->whereDate($dateDeposit)
					->get();

				\journal\Operation::model()->update($eOperationFlip, ['amount' => round($eOperationFlip['amount'] - 0.10, 2)]);

				$changes = VatLib::getAccountingChanges($eStructure, VatLib::getSearchForPeriod($from, $to), $eDeclarationFiled);
				$this->assertTrue(array_key_exists('0105-base', $changes), $label.' : une taxe basculée retouchée depuis un dépôt d\'avant ce lot est signalée');

				\journal\Operation::model()->update($eOperationFlip, ['amount' => $eOperationFlip['amount']]);

				$this->assertTrue(array_key_exists('0105-base', VatLib::getAccountingChanges($eStructure, VatLib::getSearchForPeriod($from, $to), $eDeclarationFiled, sending: TRUE)), $label.' : l\'envoi compare la photo d\'avant ce lot à la règle du jour');

				// Sans build() : le décor repasse la déclaration en brouillon, comme une déclaration déposée hors de l'application
				Declaration::model()->update($eDeclarationFiled, ['status' => Declaration::DRAFT]);
				$eDeclarationDraft = DeclarationLib::getByDates($from, $to);

				$this->assertEquals([], VatLib::getAccountingChanges($eStructure, VatLib::getSearchForPeriod($from, $to), $eDeclarationDraft), $label.' : en brouillon, la photo d\'avant ce lot se compare selon sa règle, aucun écart signalé');
				$this->assertTrue(array_key_exists('0105-base', VatLib::getAccountingChanges($eStructure, VatLib::getSearchForPeriod($from, $to), $eDeclarationDraft, sending: TRUE)), $label.' : en brouillon, l\'envoi compare la photo d\'avant ce lot à la règle du jour');

				Declaration::model()->update($eDeclarationFiled, ['status' => $eDeclarationFiled['status']]);

				$eOperationAdvance = \journal\Operation::model()
					->select(['id', 'amount'])
					->whereId('>', $operationLast)
					->whereAccountLabel('LIKE', \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS.'%')
					->whereVatRate(20.0)
					->whereVatAccountNumber('LIKE', \account\AccountSetting::VAT_SELL_PENDING_CLASS.'%')
					->whereDate($dateDeposit)
					->get();

				// Sans build() : le décor retouche le 4191 à 20 % de la facture d'acompte, qui ne déplace que la base lue sur elle
				\journal\Operation::model()->update($eOperationAdvance, ['amount' => round($eOperationAdvance['amount'] - 2.00, 2)]);

				$this->assertEquals([], VatLib::getAccountingChanges($eStructure, VatLib::getSearchForPeriod($from, $to), $eDeclarationFiled), $label.' : déposée avant ce lot, un 4191 retouché ne se voit pas selon la règle de sa photo');

				\journal\Operation::model()->update($eOperationAdvance, ['amount' => $eOperationAdvance['amount']]);

				// Sans build() : le décor remet la photo du dépôt fait avec ce lot
				Declaration::model()->update($eDeclarationFiled, ['collectedData' => $collectedAfter]);
				$eDeclarationAfter = DeclarationLib::getByDates($from, $to);

				$this->assertEquals([], VatLib::getAccountingChanges($eStructure, VatLib::getSearchForPeriod($from, $to), $eDeclarationAfter), $label.' : déposée avec ce lot, sans écriture depuis, aucun écart signalé');

				// Sans build() : le décor retouche de nouveau le même 4191
				\journal\Operation::model()->update($eOperationAdvance, ['amount' => round($eOperationAdvance['amount'] - 2.00, 2)]);

				$changes = VatLib::getAccountingChanges($eStructure, VatLib::getSearchForPeriod($from, $to), $eDeclarationAfter);
				$this->assertTrue(array_key_exists('0207-base', $changes), $label.' : un 4191 retouché depuis un dépôt fait avec ce lot est signalé');

				\journal\Operation::model()->update($eOperationAdvance, ['amount' => $eOperationAdvance['amount']]);

				// Sans build() : le décor remet la photo du dépôt d'avant ce lot, que le réenregistrement remplace
				Declaration::model()->update($eDeclarationFiled, ['collectedData' => $collectedBefore]);
				$eDeclarationFiled = DeclarationLib::getByDates($from, $to);

				// La recherche de la période relue après le dépôt, qui lit ses écritures par leur rattachement
				DeclarationLib::saveCerfa($eStructure, $eFinancialYear, $from, $to, VatLib::getVatDataToSave($eStructure, $eFinancialYear, VatLib::getSearchForPeriod($from, $to), [], FALSE, $eDeclarationFiled), $to, eDeclarationExisting: $eDeclarationFiled);
				$eDeclarationReopened = DeclarationLib::getByDates($from, $to);

				$this->assertEquals(Declaration::DRAFT, $eDeclarationReopened['status'], $label.' : réenregistrée, elle est rouverte');
				$this->assertEquals($baseToday, round((float)$eDeclarationReopened['data']['0105-base']), $label.' : rouverte, elle prend la base de la facture');
				$this->assertTrue($eDeclarationReopened['collectedData'][VatLib::FLIP_BASE_KEY] ?? FALSE, $label.' : rouverte, sa photo suit la base de la facture');

			}

		});

	}

	/**
	 * La base d'un acompte est le hors taxe que sa facture énonce par taux (CGI, art. 266, 1, a ; ann. II, art. 242 nonies
	 * A, I, 11°), et non sa taxe arrondie divisée par le taux. L'acompte de 50 € d'une vente de 60 € TTC à 5,5 % et 40 € à
	 * 20 % porte la moitié de la taxe de la vente à chaque taux : 3,13 ÷ 2 = 1,57 € sur 30 − 1,57 = 28,43 €, et
	 * 6,67 ÷ 2 = 3,34 € sur 20 − 3,34 = 16,66 €. La période de l'acompte déclare ces bases au centime dans toutes les
	 * tenues, aux encaissements comme ailleurs, où les déduire de la taxe donnerait 1,57 ÷ 5,5 % = 28,55 € et
	 * 3,34 ÷ 20 % = 16,70 €. La CA12A liquide base × taux : 28,43 × 5,5 % = 1,56 € et 16,66 × 20 % = 3,33 €.
	 */
	public function testDepositBaseOnInvoice(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach(array_keys(self::PERIODS) as $cerfa) {

				foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

					$this->tearDown();
					$this->setUp();

					$label = $accountingMode.', '.$cerfa.', '.$keeping.', base de l\'acompte sur sa facture';

					[$vatSystem, $vatFrequency, $dateDeposit, $dateFinal] = self::PERIODS[$cerfa];

					foreach([$dateDeposit, $dateFinal] as $date) {

						$this->setClock($date.' 12:00:00');

						if($this->prepare($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
							return;
						}

						$this->setVatSettings($vatSystem, $vatFrequency);

					}

					$before = $this->getDeclarationsByDate([$dateDeposit]);

					$this->playTwoPeriods([[60.00, 5.5], [40.00, 20.0]], [], $dateDeposit, $dateFinal);

					$after = $this->getDeclarationsByDate([$dateDeposit]);

					$this->assertDeclared($before[$dateDeposit], $after[$dateDeposit], ['5.5' => [28.43, 1.57], '20' => [16.66, 3.34]], 0.0, $cerfa, $label);

				}

			}

		});

	}

	/**
	 * Une finale qui garde un taux taxé et porte un produit à 0 % : vente de 60 € TTC à 5,5 % et 40 € à 20 %, acompte de
	 * 50 € (30 € à 5,5 % ; 20 € à 20 %), finale de 70 € à 5,5 % et 30 € à 0 %. L'acompte porte la moitié de la taxe de la
	 * vente à chaque taux : 3,13 ÷ 2 = 1,57 € sur 30 − 1,57 = 28,43 €, et 6,67 ÷ 2 = 3,34 € sur 16,66 €. Ses 4,91 € de taxe
	 * dépassent les 3,65 € de la finale (70 − 70 ÷ 1,055) : il les garde tant que sa facture n'est pas rectifiée (CGI,
	 * art. 283, 3 ; `\preaccounting\FecLib::isDepositVatKept()`). Le reste paie la moitié de la finale, dont la moitié de sa
	 * taxe : 3,65 ÷ 2 = 1,83 € sur 35 − 1,83 = 33,17 € à 5,5 %, et 15 € à 0 %. La déclaration a 28,43 + 33,17 = 61,60 € et
	 * 1,57 + 1,83 = 3,40 € à 5,5 %, l'acompte seul à 20 %, et 15,00 € d'opérations non imposables (0033 de la CA3, ligne 02
	 * de la CA12A).
	 */
	public function testRateDroppedWithExempt(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				$this->tearDown();
				$this->setUp();

				$label = $accountingMode.', '.$keeping.', taux taxé et produit à 0 %';

				if($this->prepare($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
					return;
				}

				$before = $this->getDeclarations();

				$this->playOnePeriod([[60.00, 5.5], [40.00, 20.0]], [[70.00, 5.5], [30.00, 0.0]]);

				$after = $this->getDeclarations();

				foreach(['CA3', 'CA12A'] as $cerfa) {
					$this->assertDeclared($before[$cerfa], $after[$cerfa], ['5.5' => [61.60, 3.40], '20' => [16.66, 3.34]], 15.00, $cerfa, $label.', '.$cerfa);
				}

			}

		});

	}

	/**
	 * La scène du taux disparu en partie (testRateDroppedPartly), l'acompte réglé d'un virement, la finale réglée au cahier
	 * de caisse pour son reste, 50 € à 5,5 %. Le cahier reprend l'acompte comme la banque, avec un produit de reprise aux
	 * taux de la finale (\preaccounting\FecLib::generateDepositTakeover()) : la déclaration est la même, 94,79 € et
	 * 5,21 € à 5,5 %, 16,66 € et 3,34 € à 20 %.
	 */
	public function testRegisterRateDropped(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				$this->tearDown();
				$this->setUp();

				$label = $accountingMode.', '.$keeping.', un taux disparu sur deux, finale au cahier';

				if($this->prepare($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
					return;
				}

				$before = $this->getDeclarations();

				$eSale = $this->createSaleWithItems($this->getItems([[60.00, 5.5], [40.00, 20.0]]), $this->getSaleProperties(), withPayment: FALSE);
				$this->playRegisterFinal($eSale, [[50.00, 5.5]], [[100.00, 5.5]]);

				$after = $this->getDeclarations();

				foreach(['CA3', 'CA12A'] as $cerfa) {
					$this->assertDeclared($before[$cerfa], $after[$cerfa], ['5.5' => [94.79, 5.21], '20' => [16.66, 3.34]], 0.00, $cerfa, $label.', '.$cerfa);
				}

			}

		});

	}

	/**
	 * Deux acomptes de production au livre des recettes, importés avant ce correctif, dont la finale vient après : 164,50 €
	 * à 10 % (149,55 € de base, 14,95 € de taxe), et 125,70 € à deux taux (81,00 € à 10 %, soit 73,63 € et 7,37 €, et
	 * 44,70 € à 20 %, soit 37,25 € et 7,45 €), sur une vente de 200,00 € et une vente du double. L'import d'avant écrivait la pièce de
	 * l'acompte comme celui-ci, le 44587 au taux 0 : la déclaration lit son taux sur le 4191 qui le précède, sans geste.
	 * La période de l'acompte le déclare pour son hors taxe, puis la vente entière se déclare une fois la finale importée :
	 * 200,00 ÷ 1,1 = 181,82 € et 18,18 € ; 162,00 ÷ 1,1 = 147,27 € et 14,73 €, 89,40 ÷ 1,2 = 74,50 € et 14,90 €.
	 */
	public function testDepositImportedBefore(): void {

		$scenes = [
			'acompte à 10 %' => [
				[[200.00, 10.0]], 164.50,
				['10' => [149.55, 14.95]],
				['10' => [181.82, 18.18]],
				['41910000 credit 164.5 taux 10 vat-std-collected 44571', '44571000 credit 14.95 taux 0 vat-std-collected sans compte', '44587000 debit 14.95 taux 0 vat-hc sans compte'],
			],
			'acompte à 10 % et 20 %' => [
				[[162.00, 10.0], [89.40, 20.0]], 125.70,
				['10' => [73.63, 7.37], '20' => [37.25, 7.45]],
				['10' => [147.27, 14.73], '20' => [74.50, 14.90]],
				['41910000 credit 81 taux 10 vat-std-collected 44571', '44571000 credit 7.37 taux 0 vat-std-collected sans compte', '44587000 debit 7.37 taux 0 vat-hc sans compte', '41910000 credit 44.7 taux 20 vat-std-collected 44571', '44571000 credit 7.45 taux 0 vat-std-collected sans compte', '44587000 debit 7.45 taux 0 vat-hc sans compte'],
			],
		];

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($scenes) {

			if($accountingMode !== \financialYear\FinancialYear::CASH_RECEIPTS or $hasVat === FALSE) {
				return;
			}

			foreach($scenes as $scene => [$items, $deposit, $expectedDeposit, $expected, $lines]) {

				foreach([
					'CA3' => [\financialYear\FinancialYear::REEL_NORMAL, \financialYear\FinancialYear::QUARTERLY],
					'CA12A' => [\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::ANNUALLY],
				] as $cerfa => [$vatSystem, $vatFrequency]) {

					$this->tearDown();
					$this->setUp();

					$label = 'livre des recettes, '.$cerfa.', '.$scene;
					$dateDeposit = '2026-07-23';
					$dateFinal = '2026-11-20';

					foreach([$dateDeposit, $dateFinal] as $date) {

						$this->setClock($date.' 12:00:00');

						if($this->prepare($accountingMode, \financialYear\FinancialYear::CASH, \structure\Configuration::CASH, $hasVat) === FALSE) {
							return;
						}

						$this->setVatSettings($vatSystem, $vatFrequency);

					}

					$before = $this->getDeclarationsByDate([$dateDeposit, $dateFinal]);
					$operationLast = $this->getOperationLast();

					$this->setClock($dateDeposit.' 12:00:00');

					$eSale = $this->createSaleWithItems($this->getItems($items), $this->getSaleProperties() + ['deliveredAt' => $dateFinal], withPayment: FALSE);
					$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), $deposit, $this->getMethodTransfer());
					$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));
					$this->reconcile($eInvoiceDeposit, $ePayment, $deposit);
					$this->import();

					$linesDeposit = array_values(array_filter($this->getOperations($operationLast), fn(string $line) => str_starts_with($line, '4')));
					$this->assertEquals($lines, $linesDeposit, $label.' : la pièce de l\'acompte, le 44587 au taux 0');

					$afterDeposit = $this->getDeclarationsByDate([$dateDeposit]);
					$this->assertDeclared($before[$dateDeposit], $afterDeposit[$dateDeposit], $expectedDeposit, 0.0, $cerfa, $label.', acompte seul');

					$this->setClock($dateFinal.' 12:00:00');

					$eInvoiceFinal = $this->createInvoice($eSale);
					$amount = round(array_sum(array_column($items, 0)) - $deposit, 2);
					$ePayment = $this->createPayment($eInvoiceFinal, $amount, $this->getMethodTransfer());
					$this->reconcile($eInvoiceFinal, $ePayment, $amount);
					$this->import();

					$after = $this->getDeclarationsByDate([$dateDeposit, $dateFinal]);

					if($cerfa === 'CA12A') {
						$this->assertDeclared($before[$dateFinal], $after[$dateFinal], $expected, 0.0, $cerfa, $label.', après la finale');
					} else {

						$expectedFinal = [];

						foreach($expected as $vatRate => [$base, $tax]) {
							$expectedFinal[$vatRate] = [round($base - $expectedDeposit[$vatRate][0], 2), round($tax - $expectedDeposit[$vatRate][1], 2)];
						}

						$this->assertDeclared($before[$dateDeposit], $after[$dateDeposit], $expectedDeposit, 0.0, $cerfa, $label.', période de l\'acompte après la finale');
						$this->assertDeclared($before[$dateFinal], $after[$dateFinal], $expectedFinal, 0.0, $cerfa, $label.', période de la finale');

					}

				}

			}

		});

	}

	/** Le solde créditeur du 44571 des écritures écrites depuis $operationLast. */
	private function getVatCollected(int $operationLast): float {

		return round((float)(\journal\Operation::model()
			->select(['amount' => new \Sql('SUM(IF(type = "credit", amount, -amount))', 'float')])
			->whereId('>', $operationLast)
			->whereAccountLabel('LIKE', \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT.'%')
			->get()['amount'] ?? 0.0), 2);

	}

	/**
	 * Les écritures importées avant ce correctif se reprennent par le geste de la structure : supprimées au journal, les
	 * pièces de la finale d'abord, celles de l'acompte ensuite, elles rendent leurs factures et leurs règlements à
	 * l'import, qui les écrit de nouveau avec leurs taux. Le décor remet les lignes dans l'état où l'import d'avant les laissait, l'import d'après
	 * les rend telles qu'un premier import les écrit, et la déclaration est celle de la vente.
	 */
	public function testReimport(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				foreach(self::SCENES as $scene => [$items, $expected, $exempt, $itemsFinal]) {

					$this->tearDown();
					$this->setUp();

					$label = $accountingMode.($hasVat ? ', assujettie' : ', non assujettie').', '.$keeping.', '.$scene;

					if($this->prepare($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
						return;
					}

					$before = $hasVat ? $this->getDeclarations() : [];

					$operationLast = $this->getOperationLast();
					[$ePaymentDeposit, $ePaymentFinal] = $this->playOnePeriod($items, $itemsFinal);

					$imported = $this->getOperations($operationLast);
					$this->degrade($operationLast);

					// La finale reprend l'acompte : ses pièces se suppriment d'abord, celles de l'acompte ensuite. À l'engagement,
					// la facture a sa pièce, que son règlement solde
					foreach([$ePaymentFinal, $ePaymentDeposit] as $ePayment) {

						$ePayment = \payment\Payment::model()->select(['id', 'accountingHash', 'invoice' => ['accountingHash']])->whereId($ePayment['id'])->get();

						foreach(array_unique(array_filter([$ePayment['accountingHash'], $ePayment['invoice']['accountingHash']])) as $hash) {
							\journal\OperationLib::delete(\journal\Operation::model()->select(['id', 'hash'])->whereHash($hash)->get());
						}

						$ePayment = \payment\Payment::model()->select(['accountingHash', 'invoice' => ['accountingHash']])->whereId($ePayment['id'])->get();
						$this->assertEquals([NULL, NULL], [$ePayment['accountingHash'], $ePayment['invoice']['accountingHash']], $label.' : supprimées, les écritures rendent la facture et son règlement à l\'import');

					}

					$this->import();

					$this->assertEquals($imported, $this->getOperations($operationLast), $label.' : importées de nouveau, les lignes sont celles d\'un premier import');

					if($hasVat) {

						$after = $this->getDeclarations();

						foreach(['CA3', 'CA12A'] as $cerfa) {
							$this->assertDeclared($before[$cerfa], $after[$cerfa], $expected, $exempt, $cerfa, $label.', '.$cerfa);
						}

					}

				}

			}

		});

	}

	/** Les ventes des scènes au cahier, à un taux et à deux taux, et ce que la déclaration en doit par taux, base et taxe. */
	private const REGISTER_SALES = [
		'un taux' => [[[100.00, 5.5]], ['5.5' => [94.79, 5.21]]],
		'deux taux' => [[[60.00, 5.5], [40.00, 20.0]], ['5.5' => [56.87, 3.13], '20' => [33.33, 6.67]]],
	];

	/**
	 * Les règlements des 50 € qui restent à payer sur la finale : jour, cahier ou virement, montant. L'acompte se règle
	 * par virement, sauf dans les scènes qui le disent réglé au cahier.
	 */
	private const REGISTER_SETTLEMENTS = [
		'au cahier' => [['2026-04-15', 'cahier', 50.00]],
		'par virement' => [['2026-04-15', 'virement', 50.00]],
		'au cahier puis par virement' => [['2026-04-15', 'cahier', 20.00], ['2026-05-15', 'virement', 30.00]],
		'par virement puis au cahier' => [['2026-04-15', 'virement', 30.00], ['2026-05-15', 'cahier', 20.00]],
		'deux fois au cahier' => [['2026-04-15', 'cahier', 20.00], ['2026-04-25', 'cahier', 30.00]],
		'trois virements' => [['2026-04-15', 'virement', 20.00], ['2026-05-15', 'virement', 15.00], ['2026-06-15', 'virement', 15.00]],
		'trois fois au cahier' => [['2026-04-15', 'cahier', 20.00], ['2026-04-20', 'cahier', 15.00], ['2026-04-25', 'cahier', 15.00]],
		'acompte au cahier, finale par virement' => [['2026-04-15', 'virement', 50.00]],
		'acompte au cahier, finale au cahier' => [['2026-04-15', 'cahier', 50.00]],
	];

	/** Les mois des scènes au cahier, de l'acompte au dernier règlement : leurs CA3 mensuelles s'additionnent. */
	private const REGISTER_MONTHS = ['2026-03-15', '2026-04-15', '2026-05-15', '2026-06-15'];

	/**
	 * Les lignes au journal d'une facture sans acompte réglée au cahier, et ce que ses déclarations de l'année en lisent
	 * (base et taxe à 5,5 % et à 20 %, 0033), relevées sur l'ancien code dans chaque tenue.
	 */
	private const REGISTER_WITHOUT_DEPOSIT = [
		'accounting, engagement, débits, deux taux' => [
			'7010 credit 56.87 5.5 vat-std-collected',
			'4457 credit 3.13 0 vat-std-collected',
			'5113 debit 60.00 0',
			'7070 credit 33.33 20 vat-std-collected',
			'4457 credit 6.67 0 vat-std-collected',
			'5113 debit 40.00 0',
			'CA3 56.87 3.13 33.33 6.67 0.00',
			'CA12A 56.87 3.13 33.33 6.67 0.00',
		],
		'accounting, engagement, débits, remise de 10 %' => [
			'7010 credit 51.18 5.5 vat-std-collected',
			'4457 credit 2.82 0 vat-std-collected',
			'5113 debit 54.00 0',
			'7070 credit 30.00 20 vat-std-collected',
			'4457 credit 6.00 0 vat-std-collected',
			'5113 debit 36.00 0',
			'CA3 51.18 2.82 30.00 6.00 0.00',
			'CA12A 51.18 2.81 30.00 6.00 0.00',
		],
		'accounting, engagement, encaissements, deux taux' => [
			'7010 credit 56.87 5.5 vat-std-collected',
			'4457 credit 3.13 0 vat-std-collected',
			'5113 debit 60.00 0',
			'7070 credit 33.33 20 vat-std-collected',
			'4457 credit 6.67 0 vat-std-collected',
			'5113 debit 40.00 0',
			'CA3 56.87 3.13 33.33 6.67 0.00',
			'CA12A 56.87 3.13 33.33 6.67 0.00',
		],
		'accounting, engagement, encaissements, remise de 10 %' => [
			'7010 credit 51.18 5.5 vat-std-collected',
			'4457 credit 2.82 0 vat-std-collected',
			'5113 debit 54.00 0',
			'7070 credit 30.00 20 vat-std-collected',
			'4457 credit 6.00 0 vat-std-collected',
			'5113 debit 36.00 0',
			'CA3 51.18 2.82 30.00 6.00 0.00',
			'CA12A 51.18 2.81 30.00 6.00 0.00',
		],
		'accounting, trésorerie, deux taux' => [
			'7010 credit 56.87 5.5 vat-std-collected',
			'4457 credit 3.13 0 vat-std-collected',
			'5113 debit 60.00 0',
			'7070 credit 33.33 20 vat-std-collected',
			'4457 credit 6.67 0 vat-std-collected',
			'5113 debit 40.00 0',
			'CA3 56.87 3.13 33.33 6.67 0.00',
			'CA12A 56.87 3.13 33.33 6.67 0.00',
		],
		'accounting, trésorerie, remise de 10 %' => [
			'7010 credit 51.18 5.5 vat-std-collected',
			'4457 credit 2.82 0 vat-std-collected',
			'5113 debit 54.00 0',
			'7070 credit 30.00 20 vat-std-collected',
			'4457 credit 6.00 0 vat-std-collected',
			'5113 debit 36.00 0',
			'CA3 51.18 2.82 30.00 6.00 0.00',
			'CA12A 51.18 2.81 30.00 6.00 0.00',
		],
		'cash-receipts, livre des recettes, deux taux' => [
			'7000 credit 56.87 5.5 vat-std-collected',
			'4457 credit 3.13 0 vat-std-collected',
			'7000 credit 33.33 20 vat-std-collected',
			'4457 credit 6.67 0 vat-std-collected',
			'CA3 56.87 3.13 33.33 6.67 0.00',
			'CA12A 56.87 3.13 33.33 6.67 0.00',
		],
		'cash-receipts, livre des recettes, remise de 10 %' => [
			'7000 credit 51.18 5.5 vat-std-collected',
			'4457 credit 2.82 0 vat-std-collected',
			'7000 credit 30.00 20 vat-std-collected',
			'4457 credit 6.00 0 vat-std-collected',
			'CA3 51.18 2.82 30.00 6.00 0.00',
			'CA12A 51.18 2.81 30.00 6.00 0.00',
		],
	];

	/**
	 * Une vente de 100 € TTC, un acompte de 50 € réglé par virement le 15 mars, puis le reste de la finale réglé au cahier
	 * de caisse, par virement, ou les deux. Les CA3 mensuelles de mars à juin additionnées et la CA12A de l'année
	 * déclarent ce que doit la vente, et chaque pièce du journal est équilibrée. Au cahier, une ligne de caisse par taux,
	 * au prorata du TTC de la vente.
	 */
	public function testRegisterSettlements(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				foreach(self::REGISTER_SALES as $sale => [$items, $expected]) {

					foreach(self::REGISTER_SETTLEMENTS as $settlement => $steps) {

						$label = $accountingMode.', '.$keeping.', '.$sale.', '.$settlement;

						if($this->prepareRegister($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
							return;
						}

						$before = $this->getYearDeclarations();
						$operationLast = $this->getOperationLast();

						$eInvoiceFinal = $this->playRegisterDeposit($items, str_starts_with($settlement, 'acompte au cahier') ? 'cahier' : 'virement');

						foreach($steps as [$date, $method, $amount]) {

							$this->setClock($date.' 12:00:00');
							$this->settleFinal(\selling\InvoiceLib::getById($eInvoiceFinal['id']), $method, $amount, $items);

						}

						$after = $this->getYearDeclarations();

						$this->assertRegisterDeclared($before, $after, $expected, NULL, $label);

						// Le livre des recettes n'écrit que la recette, sans contrepartie
						if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
							$this->assertEquals([], $this->getUnbalancedHashes($operationLast), $label.' : chaque pièce est équilibrée');
						}

					}

				}

			}

		});

	}

	/**
	 * Une facture sans acompte réglée au cahier, à deux taux, puis avec une remise de 10 % : le correctif ne touche pas
	 * sa pièce. Les lignes du journal sont celles que l'ancien code écrivait, dans chaque tenue, et la pièce est
	 * équilibrée.
	 */
	public function testRegisterWithoutDeposit(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				foreach(['deux taux' => [], 'remise de 10 %' => ['discountPercent' => 10]] as $sale => $properties) {

					$label = $accountingMode.', '.$keeping.', '.$sale;

					if($this->prepareRegister($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
						return;
					}

					$operationLast = $this->getOperationLast();
					$before = $this->getYearDeclarations();

					$this->setClock(self::REGISTER_MONTHS[1].' 12:00:00');

					$items = self::REGISTER_SALES['deux taux'][0];
					$eSale = $this->createSaleWithItems($this->getItems($items), $properties + $this->getSaleProperties(), withPayment: FALSE);
					$eInvoice = $this->createInvoice($eSale);
					$eInvoice = \selling\InvoiceLib::getById($eInvoice['id']);

					$this->settleFinal($eInvoice, 'cahier', $eInvoice['priceIncludingVat'], $items);

					$lines = [];

					foreach(\journal\Operation::model()->select(['accountLabel', 'type', 'amount', 'vatRate', 'vatRule'])->whereId('>', $operationLast)->sort('id')->getCollection() as $eOperation) {
						$lines[] = implode(' ', array_filter([substr($eOperation['accountLabel'], 0, 4), $eOperation['type'], number_format($eOperation['amount'], 2, '.', ''), $eOperation['vatRate'], $eOperation['vatRule']], fn($value) => $value !== NULL));
					}

					$after = $this->getYearDeclarations();

					foreach(['CA3', 'CA12A'] as $cerfa) {

						$values = [];

						foreach(['0105-base', '0105', '0207-base', '0207', self::FIELD_EXEMPT] as $field) {
							$values[] = number_format(round(($after[$cerfa]['centime'][$field] ?? 0.0) - ($before[$cerfa]['centime'][$field] ?? 0.0), 2), 2, '.', '');
						}

						$lines[] = $cerfa.' '.implode(' ', $values);

					}

					$this->assertEquals(self::REGISTER_WITHOUT_DEPOSIT[$label], $lines, $label.' : la pièce et les déclarations de l\'ancien code');

					if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
						$this->assertEquals([], $this->getUnbalancedHashes($operationLast), $label.' : la pièce est équilibrée');
					}

				}

			}

		});

	}

	/**
	 * La pièce de cahier d'une finale à acompte écrite par l'ancien code garde sa forme : le produit du reste à payer,
	 * toute la taxe de la finale, et la reprise de l'acompte sans son produit, si bien que la pièce est déséquilibrée.
	 * Déclarée après le correctif, la CA3 en lit toute la taxe de la finale en plus de celle de l'acompte, et une base
	 * qui manque la taxe de l'acompte. Valeurs du jour, le dû à côté.
	 */
	public function testRegisterImportedBefore(): void {

		// Produit et taxe de chaque ligne de caisse sous l'ancien code, base et taxe déclarées à 5,5 % et à 20 %, écart de la pièce au crédit
		$imported = [
			'un taux' => [[[44.79, 5.21]], ['CA3' => [92.18, 7.82, 0.00, 0.00], 'CA12A' => [92.18, 5.07, 0.00, 0.00]], -47.39],
			'deux taux' => [[[26.87, 3.13], [13.33, 6.67]], ['CA3' => [55.30, 4.70, 29.99, 10.01], 'CA12A' => [55.30, 3.04, 29.99, 6.00]], -45.09],
		];

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($imported) {

			if($hasVat === FALSE or $accountingMode !== \financialYear\FinancialYear::ACCOUNTING) {
				return;
			}

			[$accountingType, $vatChargeability] = $this->getKeepings($accountingMode)['engagement, débits'];

			foreach(self::REGISTER_SALES as $sale => [$items, $expected]) {

				[$lines, $today, $balance] = $imported[$sale];

				$label = 'pièce de cahier écrite avant, '.$sale;

				if($this->prepareRegister($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
					return;
				}

				$before = $this->getYearDeclarations();
				$operationLast = $this->getOperationLast();
				$unbalanced = $this->countUnbalancedPieces();

				$eInvoiceFinal = $this->playRegisterDeposit($items);

				$this->setClock('2026-04-15 12:00:00');
				$this->settleFinal(\selling\InvoiceLib::getById($eInvoiceFinal['id']), 'cahier', 50.00, $items);

				$hash = $this->ageRegisterPiece($operationLast, $lines);

				$after = $this->getYearDeclarations();

				$this->assertRegisterDeclared($before, $after, $expected, $today, $label);
				$this->assertEquals([$hash => $balance], $this->getUnbalancedHashes($operationLast), $label.' : la pièce reste déséquilibrée');

				// Le témoin de la lecture du parc (cash/configure/unbalancedPieces)
				$this->assertEquals(['unbalanced' => $unbalanced['unbalanced'] + 1, 'deposit' => $unbalanced['deposit'] + 1], $this->countUnbalancedPieces(), $label.' : comptée parmi les pièces de cahier déséquilibrées, avec un 4191');

				// Le geste de la structure : supprimer au journal l'écriture de chaque ligne de caisse de la finale, ce qui rend
				// la ligne au cahier, puis importer de nouveau le cahier depuis la précomptabilité
				$hashes = \journal\Operation::model()
					->select('hash')
					->whereId('>', $operationLast)
					->whereDocument('LIKE', 'Cahier%')
					->getCollection()
					->getColumn('hash');

				foreach(array_unique($hashes) as $hashRegister) {

					$eOperation = \journal\OperationLib::getByHash($hashRegister)->first();

					$this->assertTrue(\journal\OperationLib::getByIdWithElements($eOperation['id'])->acceptDelete(), $label.' : l\'écriture se supprime');
					\journal\OperationLib::delete($eOperation);

				}

				$this->setClock('2026-04-15 12:00:00');
				$this->importRegister();

				$this->assertRegisterDeclared($before, $this->getYearDeclarations(), $expected, NULL, $label.', supprimée et importée de nouveau');
				$this->assertEquals([], $this->getUnbalancedHashes($operationLast), $label.', supprimée et importée de nouveau : la pièce est équilibrée');
				$this->assertEquals($unbalanced, $this->countUnbalancedPieces(), $label.', supprimée et importée de nouveau : plus comptée');

			}

		});

	}

	/** `[lignes de la vente, base et taxe dues par taux]` : 100 € de vente, la moitié en acompte. */
	private const GRID_SALES = [
		'un taux' => [[[100.00, 5.5]], ['5.5' => [94.79, 5.21]]],
		'deux taux' => [[[60.00, 5.5], [40.00, 20.0]], ['5.5' => [56.87, 3.13], '20' => [33.33, 6.67]]],
	];

	/**
	 * Les règlements des acomptes, chacun avec sa facture d'acompte. `vente` : le règlement passe d'abord au cahier comme
	 * une vente, puis se facture en acompte, comme l'écran le permet (`Payment::acceptDeposit()`) ; `cahier` : le règlement
	 * est mis au cahier sur la facture d'acompte. Un acompte réglé moitié au cahier, moitié par virement n'existe pas : une
	 * facture d'acompte porte un seul règlement (`Invoice::$depositPayment`, `selling/module/Invoice.m.php:116`).
	 */
	private const GRID_DEPOSITS = [
		'vente au cahier puis acompte' => [['vente', 50.00]],
		'acompte au cahier' => [['cahier', 50.00]],
		'acompte par virement' => [['virement', 50.00]],
		'deux acomptes, vente au cahier et virement' => [['vente', 25.00], ['virement', 25.00]],
		'deux acomptes, au cahier et par virement' => [['cahier', 25.00], ['virement', 25.00]],
	];

	/** Les règlements de la finale, de son reste de 50 €. */
	private const GRID_FINALS = [
		'finale par virement' => [['virement', 50.00]],
		'finale au cahier' => [['cahier', 50.00]],
		'finale au cahier puis par virement' => [['cahier', 25.00], ['virement', 25.00]],
		'finale par virement puis au cahier' => [['virement', 25.00], ['cahier', 25.00]],
	];

	/** Le jour de l'acompte et celui de la finale : le même mois, importés en une fois, ou deux mois, importés chacun. */
	private const GRID_TIMES = [
		'même mois' => ['2026-03-15', '2026-03-20'],
		'deux mois' => ['2026-03-15', '2026-04-15'],
	];

	/**
	 * La grille des acomptes et des finales, dans chaque tenue : la déclaration de l'année vaut le dû, et le journal le
	 * porte aussi. Après la finale, les acomptes (4191, 44587) et le client (411) sont soldés, le 70 porte la base de la
	 * vente, la caisse et la banque l'argent reçu par chacune, et chaque pièce est équilibrée.
	 *
	 * Aux encaissements, la base d'une taxe basculée se lit sur la facture (VatLib::getFlipBases()) : elle vaut le dû,
	 * comme dans les autres tenues.
	 */
	public function testDepositGrid(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				$isCash = ($accountingType === \financialYear\FinancialYear::ACCRUAL and $vatChargeability === \structure\Configuration::CASH);

				foreach(self::GRID_SALES as $sale => [$items, $expected]) {
					foreach(self::GRID_DEPOSITS as $deposit => $depositSteps) {
						foreach(self::GRID_FINALS as $final => $finalSteps) {
							foreach(self::GRID_TIMES as $time => [$dateDeposit, $dateFinal]) {

								$label = $accountingMode.', '.$keeping.', '.$sale.', '.$deposit.', '.$final.', '.$time;

								if($this->prepareRegister($accountingMode, $accountingType, $vatChargeability, TRUE) === FALSE) {
									return;
								}

								$before = $this->getYearDeclarations();
								$operationLast = $this->getOperationLast();
								$isOnePass = ($time === 'même mois');

								$this->setClock($dateDeposit.' 12:00:00');
								$notTakenOver = \cash\CashLib::countDepositsNotTakenOver($this->eStructure);

								$eSale = $this->createSaleWithItems($this->getItems($items), $this->getSaleProperties(), withPayment: FALSE);

								foreach($depositSteps as [$method, $amount]) {
									$this->payGridDeposit($eSale, $method, $amount, $isOnePass === FALSE);
								}

								$this->setClock($dateFinal.' 12:00:00');
								$eInvoiceFinal = $this->createInvoice($eSale);

								foreach($finalSteps as [$method, $amount]) {
									$this->payGridFinal($eInvoiceFinal, $method, $amount, $isOnePass === FALSE);
								}

								if($isOnePass) {

									$this->importRegister();

									// La finale dont un acompte est une vente au cahier attend l'import du cahier, qui suit celui des
									// factures : elle passe à l'import suivant
									if(array_filter($depositSteps, fn(array $step) => $step[0] === 'vente') !== []) {
										$this->assertTrue($this->isNotImported($eInvoiceFinal), $label.' : la finale attend le cahier');
										$this->importRegister();
									}

								}

								$after = $this->getYearDeclarations();

								$isSplit = ($final === 'finale par virement puis au cahier');

								$this->assertGridDeclared($before, $after, $expected, $label, isSplit: $isSplit, isCash: $isCash);
								$this->assertGridBalances($operationLast, $expected, $depositSteps, $finalSteps, $accountingMode, $accountingType, $label, isSplit: $isSplit);

								// La lecture du jour du push compte la finale dont le 4191 garde une avance (unbalancedPieces) : une finale
								// réglée au cahier puis par virement, importée en une fois avec son acompte, a sa reprise depuis que le
								// règlement déjà importé ne la porte plus (FecLib::isDepositTakeoverPayment()) ou que sa pièce propre l'écrit
								$this->assertEquals($notTakenOver, \cash\CashLib::countDepositsNotTakenOver($this->eStructure), $label.' : pas comptée parmi les finales dont le 4191 garde l\'acompte');

							}
						}
					}
				}

			}

		});

	}

	/**
	 * Une vente de 36,38 € à 5,5 %, dont 18,19 € réglés au cahier comme une vente puis facturés en acompte, comme sur une
	 * structure réelle : la ligne de caisse et la facture d'acompte arrondissent l'une 17,24 et 0,95, l'autre 17,25 et 0,94,
	 * dans un sens puis dans l'autre, et la facture d'acompte peut aussi s'écarter de la ventilation de la vente. Sur un
	 * cahier d'espèces et un cahier de carte bancaire, la finale par virement puis au cahier, sur un mois, où la finale
	 * attend l'import de la ligne de caisse puis passe à l'import suivant, puis sur deux. La finale retire de sa taxe celle
	 * que la ligne de caisse a écrite au journal, la ventilation de la vente et non ses propres montants : la vente se
	 * déclare au dû, 34,48 et 1,90, et le 4191 reste à zéro.
	 */
	public function testRegisterSoldThenDeposit(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				foreach([
					'caisse à 17,24 et 0,95' => [17.24, 0.95, NULL],
					'caisse à 17,25 et 0,94' => [17.25, 0.94, NULL],
					'caisse à 17,24 et 0,95, facture d\'acompte à 17,25 et 0,94' => [17.24, 0.95, [17.25, 0.94]],
				] as $split => [$amountExcludingVat, $vat, $invoiceDeposit]) {
					foreach(['espèces' => \payment\MethodLib::CASH, 'carte bancaire' => \payment\MethodLib::CARD] as $register => $fqn) {
						foreach(['finale par virement' => 'virement', 'finale au cahier' => 'cahier'] as $final => $method) {
							foreach(self::GRID_TIMES as $time => [$dateDeposit, $dateFinal]) {

								$label = $accountingMode.', '.$keeping.', '.$split.', '.$register.', '.$final.', '.$time;

								if($this->prepareRegister($accountingMode, $accountingType, $vatChargeability, TRUE) === FALSE) {
									return;
								}

								$eRegister = $this->getGridRegister($fqn);

								$before = $this->getYearDeclarations();
								$operationLast = $this->getOperationLast();

								$this->setClock($dateDeposit.' 12:00:00');
								$eSale = $this->createSaleWithItems($this->getItems([[36.38, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);
								$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 18.19, $eRegister['paymentMethod']);

								$this->createCashOnRegister($eRegister, \selling\SaleLib::getById($eSale['id']), $ePayment, 18.19, 5.5, $amountExcludingVat, $vat);
								$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, \payment\PaymentLib::getById($ePayment['id'])));

								// La facture d'acompte d'une structure réelle arrondit autrement que la ventilation de la vente, que la
								// ligne de caisse écrira : posée en direct, puisque le produit calcule la facture sur cette ventilation
								if($invoiceDeposit !== NULL) {
									[$depositExcludingVat, $depositVat] = $invoiceDeposit;
									\selling\Invoice::model()->update($eInvoiceDeposit, [
										'vatByRate' => [['vatRate' => 5.5, 'amount' => $depositExcludingVat, 'vat' => $depositVat]],
										'priceExcludingVat' => $depositExcludingVat,
										'vat' => $depositVat,
									]);
								}

								if($time === 'deux mois') {
									$this->importRegister($eRegister);
								}

								$this->setClock($dateFinal.' 12:00:00');
								$eInvoiceFinal = $this->createInvoice($eSale);

								if($method === 'virement') {
									$ePaymentFinal = $this->createPayment($eInvoiceFinal, 18.19, $this->getMethodTransfer());
									$this->reconcile($eInvoiceFinal, $ePaymentFinal, 18.19);
								} else {
									$this->settleRegister($eInvoiceFinal, $this->createPayment($eInvoiceFinal, 18.19, $eRegister['paymentMethod']), $eRegister, import: FALSE);
								}

								$this->importRegister($eRegister);

								if($time === 'même mois') {
									$this->assertTrue($this->isNotImported($eInvoiceFinal), $label.' : la finale attend le cahier');
									$this->importRegister($eRegister);
								}

								$after = $this->getYearDeclarations();

								$this->assertGridDeclared($before, $after, ['5.5' => [34.48, 1.90]], $label);

								$balances = $this->getGridBalances($operationLast);

								$this->assertEquals(0.0, $balances['4191'], $label.' : 4191 soldé');
								$this->assertEquals(0.0, $balances['44587'], $label.' : 44587 soldé');
								$this->assertEquals(34.48, $balances['70'], $label.' : le 70 porte la vente une fois');

								if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
									$this->assertEquals([], $this->getUnbalancedHashes($operationLast), $label.' : chaque pièce est équilibrée');
								}

							}
						}
					}
				}

			}

		});

	}

	/** Un acompte de `$amount` réglé selon `$method` (GRID_DEPOSITS), sa facture d'acompte, et l'import quand on le demande. */
	private function payGridDeposit(\selling\Sale $eSale, string $method, float $amount, bool $import): void {

		$eRegister = $this->getRegister();

		if($method === 'virement') {

			$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), $amount, $this->getMethodTransfer());
			$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));
			$this->reconcile($eInvoiceDeposit, $ePayment, $amount);

		} else if($method === 'vente') {

			$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), $amount);

			$eSaleRatio = \selling\SaleLib::getById($eSale['id']);
			$eSaleRatio['cItem'] = \selling\ItemLib::getBySale($eSaleRatio);

			foreach(\payment\PaymentTransactionLib::getRatios($eSaleRatio, \payment\PaymentLib::getById($ePayment['id'])) as $ratio) {
				$this->createCashOnRegister($eRegister, $eSaleRatio, $ePayment, $ratio['amountIncludingVat'], $ratio['vatRate'], $ratio['amountExcludingVat'], $ratio['vat']);
			}

			$this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, \payment\PaymentLib::getById($ePayment['id'])));

		} else {

			$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), $amount);
			$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));
			$this->settleRegister(\selling\InvoiceLib::getById($eInvoiceDeposit['id']), $ePayment, $eRegister, import: FALSE);

		}

		if($import) {
			$this->importRegister();
		}

	}

	/** Un règlement de la finale de `$amount`, par virement ou au cahier, et l'import quand on le demande. */
	private function payGridFinal(\selling\Invoice $eInvoiceFinal, string $method, float $amount, bool $import): void {

		$eInvoiceFinal = \selling\InvoiceLib::getById($eInvoiceFinal['id']);

		if($method === 'virement') {
			$ePayment = $this->createPayment($eInvoiceFinal, $amount, $this->getMethodTransfer());
			$this->reconcile($eInvoiceFinal, $ePayment, $amount);
		} else {
			$this->settleRegister($eInvoiceFinal, $this->createPayment($eInvoiceFinal, $amount), $this->getRegister(), import: FALSE);
		}

		if($import) {
			$this->importRegister();
		}

	}

	/** Le cahier des espèces du décor, ou un cahier de carte bancaire, avec ses comptes. */
	private function getGridRegister(string $fqn): \cash\Register {

		if($fqn === \payment\MethodLib::CASH) {
			return $this->getRegister();
		}

		$this->getRegister();

		$eMethod = \payment\MethodLib::getByFqn($this->eStructure, $fqn);

		if($eMethod->empty()) {
			$eMethod = new \payment\Method([
				'structure' => $this->eStructure,
				'fqn' => $fqn,
				'name' => 'Carte bancaire',
				'online' => FALSE,
				'status' => \payment\Method::ACTIVE,
			]);
			\payment\MethodLib::create($eMethod);
		}

		return $this->createRegisterOpen(0.0, $eMethod, TRUE);

	}

	/**
	 * Une ligne de caisse aux montants donnés, comme l'écran de caisse la pose sur un règlement (createCashSelling()), sur
	 * le cahier donné.
	 */
	private function createCashOnRegister(\cash\Register $eRegister, \selling\Sale|\selling\Invoice $eDocument, \payment\Payment $ePayment, float $amountIncludingVat, float $vatRate, float $amountExcludingVat, float $vat, bool $validate = TRUE): void {

		$source = ($eDocument instanceof \selling\Sale) ? \cash\Cash::SELL_SALE : \cash\Cash::SELL_INVOICE;
		$field = ($eDocument instanceof \selling\Sale) ? 'sale' : 'invoice';

		$eCash = new \cash\Cash([
			'register' => \cash\RegisterLib::getById($eRegister['id']),
			'date' => \Clock::date(),
			'source' => $source,
			'type' => \cash\Cash::CREDIT,
			'amountIncludingVat' => $amountIncludingVat,
			'amountExcludingVat' => $amountExcludingVat,
			'vat' => $vat,
			'vatRate' => $vatRate,
			'hasVat' => ($vatRate > 0),
			'description' => 'Ligne du décor ('.$source.')',
			$field => $eDocument,
			'payment' => $ePayment,
			'customer' => $eDocument['customer'],
		]);

		\cash\SuggestionLib::importCreate($eCash);

		if($validate) {
			\cash\CashLib::validateUntilDate($eCash['register'], \Clock::date());
		}

	}

	/**
	 * Une vente de 100 € à 5,5 %, dont 50 € réglés au cahier comme une vente puis facturés en acompte. Tant que la ligne de
	 * caisse attend en brouillon sur un cahier actif, dans un exercice ouvert, la finale reste de côté, et dit de valider
	 * puis d'importer la vente au cahier. Elle en sort par deux gestes, qui mènent l'un et l'autre au dû, 94,79 et 5,21,
	 * 4191 et 44587 à zéro : valider et importer la ligne, ou retirer la vente du cahier, la rapprocher de la banque, et
	 * importer la finale. Sur un cahier désactivé ou hors de tout exercice, la ligne n'entrera pas : la finale s'importe sans
	 * l'attendre, et ne déclare que le reste de la vente, 47,40 et 2,60 (47,27 aux encaissements), comme celle d'un acompte
	 * réglé avant le premier exercice.
	 */
	public function testRegisterDepositAwaited(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				foreach(['ligne validée puis importée', 'vente retirée du cahier puis rapprochée', 'cahier désactivé', 'hors de tout exercice'] as $exit) {

					$label = $accountingMode.', '.$keeping.', '.$exit;

					if($this->prepareRegister($accountingMode, $accountingType, $vatChargeability, TRUE) === FALSE) {
						return;
					}

					$eRegister = $this->getRegister();

					$before = $this->getYearDeclarations();
					$operationLast = $this->getOperationLast();

					// Avant le premier exercice du décor, qui commence le 1er janvier 2024
					$this->setClock((($exit === 'hors de tout exercice') ? '2023-12-12' : '2026-03-15').' 12:00:00');

					$eSale = $this->createSaleWithItems($this->getItems([[100.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);
					$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 50.00);

					// La vente au cahier, laissée en brouillon
					$this->createCashOnRegister($eRegister, \selling\SaleLib::getById($eSale['id']), $ePayment, 50.00, 5.5, 47.39, 2.61, validate: FALSE);

					$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, \payment\PaymentLib::getById($ePayment['id'])));

					// Écrit sans RegisterLib::update(), qui supprime les brouillons du cahier qu'on désactive (CashLib::deleteWaiting()) :
					// la scène garde la ligne pour éprouver la seule chose que lit la finale, un cahier inactif
					if($exit === 'cahier désactivé') {
						\cash\Register::model()->update($eRegister, ['status' => \cash\Register::INACTIVE]);
					}

					$this->setClock('2026-04-15 12:00:00');

					$eInvoiceFinal = $this->createInvoice($eSale);
					$ePaymentFinal = $this->createPayment($eInvoiceFinal, 50.00, $this->getMethodTransfer());
					$this->reconcile($eInvoiceFinal, $ePaymentFinal, 50.00);

					$this->importRegister();

					$eInvoiceReason = \selling\InvoiceLib::getById($eInvoiceFinal['id']);
					$eInvoiceReason['operations'] = [];
					$eInvoiceReason['missing'] = ['reasons' => []];
					$reason = \preaccounting\ImportLib::getIgnoredReason($eInvoiceReason);

					// La ligne n'entrera pas en comptabilité : la finale ne l'attend pas, et ne déclare que le reste de la vente
					if(in_array($exit, ['cahier désactivé', 'hors de tout exercice'], TRUE)) {

						$this->assertDiffer(\preaccounting\ImportLib::IGNORED_DEPOSIT_REGISTER, $reason, $label.' : la finale n\'attend pas la ligne');
						$this->assertFalse($this->isNotImported($eInvoiceFinal), $label.' : la finale s\'importe');

						$after = $this->getYearDeclarations();
						$this->setClock('2026-04-15 12:00:00');

						$this->assertGridDeclared($before, $after, ['5.5' => [47.40, 2.60], 'CA12A' => ['5.5' => [47.40, 2.61]]], $label);

						$balances = $this->getGridBalances($operationLast);
						$this->assertEquals(0.0, $balances['4191'], $label.' : rien au 4191');
						$this->assertEquals(0.0, $balances['44587'], $label.' : rien au 44587');
						$this->assertEquals(47.40, $balances['70'], $label.' : le produit de la finale seule');
						continue;

					}

					$this->assertEquals(\preaccounting\ImportLib::IGNORED_DEPOSIT_REGISTER, $reason, $label.' : la finale attend la ligne');
					$this->assertTrue($this->isNotImported($eInvoiceFinal), $label.' : la finale reste de côté');
					$this->assertEquals(\cash\Cash::DRAFT, $eInvoiceReason['eCashAwaited']['status'], $label.' : la ligne attendue est en brouillon, le message dit de valider le cahier');

					$this->setClock('2026-03-15 12:00:00');

					if($exit === 'ligne validée puis importée') {

						\cash\CashLib::validateUntilDate($eRegister, '2026-03-15');

						$eInvoiceReason = \selling\InvoiceLib::getById($eInvoiceFinal['id']);
						$eInvoiceReason['operations'] = [];
						$eInvoiceReason['missing'] = ['reasons' => []];
						$reason = \preaccounting\ImportLib::getIgnoredReason($eInvoiceReason);

						$this->assertEquals(\preaccounting\ImportLib::IGNORED_DEPOSIT_REGISTER, $reason, $label.' : la finale attend la ligne validée');
						$this->assertEquals(\cash\Cash::VALID, $eInvoiceReason['eCashAwaited']['status'], $label.' : la ligne attendue est validée, le message dit de l\'importer');

						// Le lien mène à l'écran d'import du cahier au mois de la ligne, dans l'exercice de sa date
						\preaccounting\ImportLib::applyIgnoredReasons(new \Collection([$eInvoiceReason]));
						$text = new \preaccounting\SaleUi()->getIgnoredReasonText($reason, $eInvoiceReason, $this->eStructure);
						$url = \structure\StructureUi::urlFinancialYear(\financialYear\FinancialYearLib::getFinancialYearForDate('2026-03-15', new \Collection()), $this->eStructure).'/import/ventes?type=cash&from=2026-03-01&register='.$eRegister['id'];
						$this->assertTrue(str_contains($text, 'href="'.$url.'"'), $label.' : le lien mène à l\'import du cahier de mars');

						$this->importRegister();

					} else {
						foreach(\cash\Cash::model()->select(\cash\Cash::getSelection())->wherePayment($ePayment)->getCollection() as $eCash) {
							\cash\CashLib::delete($eCash);
						}
						// Le règlement change de moyen, comme la structure le corrige après avoir retiré la ligne du cahier :
						// écrit sans build(), dont le contrôle ne porte que sur un moyen saisi au formulaire
						\payment\Payment::model()->update($ePayment, ['method' => $this->getMethodTransfer(), 'methodName' => $this->getMethodTransfer()['name']]);
						$this->reconcile(\selling\InvoiceLib::getById($eInvoiceDeposit['id']), \payment\PaymentLib::getById($ePayment['id']), 50.00);
						$this->importRegister();
					}

					$this->setClock('2026-04-15 12:00:00');
					$this->importRegister();

					$this->assertFalse($this->isNotImported($eInvoiceFinal), $label.' : la finale s\'importe');

					$after = $this->getYearDeclarations();
					$this->setClock('2026-04-15 12:00:00');

					$this->assertGridDeclared($before, $after, ['5.5' => [94.79, 5.21]], $label);

					$balances = $this->getGridBalances($operationLast);
					$this->assertEquals(0.0, $balances['4191'], $label.' : 4191 soldé');
					$this->assertEquals(0.0, $balances['44587'], $label.' : 44587 soldé');

				}

			}

		});

	}

	/**
	 * L'export de précomptabilité ne passe pas par l'attente de la finale, qui n'existe qu'à l'import : il écrit la finale
	 * à côté de la ligne de caisse de son acompte, réglé comme une vente au cahier et pas encore importé. Validée, la ligne
	 * entre dans l'export avec sa vente, 47,39 et 2,61, et la finale ne pose que le reste : 94,79 au 70 et 5,21 de taxe
	 * pour la vente entière, comme une fois tout importé. En brouillon, la ligne n'entre pas dans l'export, que seules les
	 * lignes validées alimentent : la finale ne pose toujours que le reste, 47,40 et 2,60, et la ligne apporte sa part
	 * une fois validée.
	 */
	public function testRegisterDepositExport(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				foreach(['ligne validée' => [94.79, 5.21], 'ligne en brouillon' => [47.40, 2.60]] as $state => [$product, $vat]) {

					$label = $accountingMode.', '.$keeping.', export, '.$state;

					if($this->prepareRegister($accountingMode, $accountingType, $vatChargeability, TRUE) === FALSE) {
						return;
					}

					$eRegister = $this->getRegister();

					$this->setClock('2026-03-15 12:00:00');

					$eSale = $this->createSaleWithItems($this->getItems([[100.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);
					$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 50.00);
					$this->createCashOnRegister($eRegister, \selling\SaleLib::getById($eSale['id']), $ePayment, 50.00, 5.5, 47.39, 2.61, validate: ($state === 'ligne validée'));
					$this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, \payment\PaymentLib::getById($ePayment['id'])));

					$this->setClock('2026-04-15 12:00:00');

					$eInvoiceFinal = $this->createInvoice($eSale);
					$ePaymentFinal = $this->createPayment($eInvoiceFinal, 50.00, $this->getMethodTransfer());
					$this->reconcile($eInvoiceFinal, $ePaymentFinal, 50.00);

					$balances = $this->getExportBalances('2026-03-01', '2026-04-30');

					$this->assertEquals($product, $balances['70'], $label.' : produit de la vente au 70');
					$this->assertEquals($vat, $balances['4457'], $label.' : taxe de la vente');
					$this->assertEquals(0.0, $balances['4191'], $label.' : rien au 4191');
					// Le livre des recettes s'écrit en partie simple, sans contrepartie
					if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {
						$this->assertEquals(0.0, $balances['total'], $label.' : export équilibré');
					}

				}

			}

		});

	}

	/**
	 * Un acompte de 105,50 € réglé par la cagnotte, quand la structure tient la cagnotte au 4191, puis la finale réglée par
	 * virement. La reprise ne contre-passe que l'avance de l'acompte, pas la cagnotte qui l'a réglé, et la vente entière
	 * arrive au 70 : 200 € hors taxe, 211 € sans TVA. L'écran et l'API refusent de facturer un acompte sur une vente
	 * réglée par la cagnotte (`Sale::acceptGenerateCommonInvoice()`), mais pas la souscription d'un abonnement dont
	 * l'offre ne se règle pas par la cagnotte : elle en accepte un règlement (`Payment` étape `passWallet`), dont
	 * `PassLib::invoiceDeposits()` facture l'acompte sans en lire le moyen.
	 */
	public function testDepositByWallet(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				$label = $accountingMode.', '.$keeping.', '.($hasVat ? 'TVA' : 'sans TVA').', acompte par la cagnotte au 4191';

				if($this->prepareRegister($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
					return;
				}

				$this->setWalletCustomerAccountNumber('4191');

				$operationLast = $this->getOperationLast();

				$this->setClock('2026-03-15 12:00:00');

				$eSale = $this->createSaleWithItems($this->getItems([[211.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);
				\payment\WalletLib::enable(\selling\CustomerLib::getById($eSale['customer']['id']), 500.00);

				$eSaleFull = \selling\SaleLib::getById($eSale['id']);
				$eSaleFull['customer'] = \selling\CustomerLib::getById($eSale['customer']['id']);
				$ePayment = $this->createPayment($eSaleFull, 105.50, $this->getMethodWallet());
				$this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, \payment\PaymentLib::getById($ePayment['id'])));
				$this->importMonth();

				$this->setClock('2026-04-15 12:00:00');

				$eInvoiceFinal = $this->createInvoice($eSale);
				$ePaymentFinal = $this->createPayment($eInvoiceFinal, 105.50, $this->getMethodTransfer());
				$this->reconcile($eInvoiceFinal, $ePaymentFinal, 105.50);
				$this->importMonth();

				$balances = $this->getGridBalances($operationLast);

				$this->assertEquals($hasVat ? 200.00 : 211.00, $balances['70'], $label.' : la vente entière au 70');
				$this->assertEquals(0.0, $balances['44587'], $label.' : rien au 44587');
				// L'avance se solde. Reste au 4191 le débit de la cagnotte dépensée, dont la recharge n'est pas de la scène ; le
				// livre des recettes n'écrit pas la cagnotte
				$this->assertEquals(($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) ? 0.0 : -105.50, $balances['4191'], $label.' : au 4191, l\'avance soldée et la seule cagnotte dépensée');

			}

		});

	}

	/** Les factures, leurs règlements et les cagnottes du mois de l'horloge, au journal. */
	private function importMonth(): void {

		foreach(['invoice', 'wallet'] as $type) {
			\preaccounting\ImportLib::do($this->getStructureAccounting(), $type, substr(\Clock::date(), 0, 7).'-01', new \cash\Register(), \invoicing\Invoicing::OUT);
		}

	}

	/**
	 * Les soldes créditeurs de l'export de la période, par le chemin de la page d'export (FecLib::getExport()), pour le 70,
	 * le 4457 (taxe collectée, à payer ou en attente), le 4191 et l'ensemble.
	 */
	private function getExportBalances(string $from, string $to): array {

		$operations = \preaccounting\FecLib::getExport($this->getStructureAccounting(), new \Search(['from' => $from, 'to' => $to]), NULL, 0)['operations'];

		$balances = ['70' => 0.0, '4457' => 0.0, '4191' => 0.0, 'total' => 0.0];

		foreach($operations as $line) {

			$amount = (float)$line[\preaccounting\FecLib::FEC_COLUMN_CREDIT] - (float)$line[\preaccounting\FecLib::FEC_COLUMN_DEBIT];

			foreach(['70', '4457', '4191'] as $prefix) {
				if(str_starts_with((string)$line[\preaccounting\FecLib::FEC_COLUMN_ACCOUNT_LABEL], $prefix)) {
					$balances[$prefix] += $amount;
				}
			}

			$balances['total'] += $amount;

		}

		return array_map(fn(float $amount) => round($amount, 2), $balances);

	}

	/**
	 * Deux acomptes de 25 € réglés au cahier comme des ventes, le 10 et le 20 mars, laissés en brouillon. La finale attend
	 * le premier paiement, puis, une fois le cahier validé et importé jusqu'au 10 mars, le second, et s'importe au dû,
	 * 94,79 et 5,21, une fois les deux importés.
	 */
	public function testRegisterDepositAwaitedInTurn(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				$isCash = ($accountingType === \financialYear\FinancialYear::ACCRUAL and $vatChargeability === \structure\Configuration::CASH);
				$label = $accountingMode.', '.$keeping;

				if($this->prepareRegister($accountingMode, $accountingType, $vatChargeability, TRUE) === FALSE) {
					return;
				}

				$eRegister = $this->getRegister();

				$before = $this->getYearDeclarations();
				$operationLast = $this->getOperationLast();

				$this->setClock('2026-03-10 12:00:00');
				$eSale = $this->createSaleWithItems($this->getItems([[100.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);

				foreach(['2026-03-10', '2026-03-20'] as $date) {
					$this->setClock($date.' 12:00:00');
					$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 25.00);
					$this->createCashOnRegister($eRegister, \selling\SaleLib::getById($eSale['id']), $ePayment, 25.00, 5.5, 23.70, 1.30, validate: FALSE);
					$this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, \payment\PaymentLib::getById($ePayment['id'])));
				}

				$this->setClock('2026-04-15 12:00:00');

				$eInvoiceFinal = $this->createInvoice($eSale);
				$ePaymentFinal = $this->createPayment($eInvoiceFinal, 50.00, $this->getMethodTransfer());
				$this->reconcile($eInvoiceFinal, $ePaymentFinal, 50.00);

				$this->importRegister();

				$this->assertEquals('2026-03-10', \preaccounting\FecLib::getDepositCashAwaited($eInvoiceFinal)['date'], $label.' : la finale attend le premier paiement');

				$this->setClock('2026-03-10 12:00:00');
				\cash\CashLib::validateUntilDate($eRegister, '2026-03-10');
				$this->importRegister();

				$this->setClock('2026-04-15 12:00:00');
				$this->importRegister();

				$this->assertTrue($this->isNotImported($eInvoiceFinal), $label.' : la finale reste de côté');
				$this->assertEquals('2026-03-20', \preaccounting\FecLib::getDepositCashAwaited($eInvoiceFinal)['date'], $label.' : puis le second');

				$this->setClock('2026-03-20 12:00:00');
				\cash\CashLib::validateUntilDate($eRegister, '2026-03-20');
				$this->importRegister();

				$this->setClock('2026-04-15 12:00:00');
				$this->importRegister();

				$this->assertTrue(\preaccounting\FecLib::getDepositCashAwaited($eInvoiceFinal)->empty(), $label.' : plus rien n\'est attendu');
				$this->assertFalse($this->isNotImported($eInvoiceFinal), $label.' : la finale s\'importe');

				$after = $this->getYearDeclarations();
				$this->setClock('2026-04-15 12:00:00');

				$this->assertGridDeclared($before, $after, ['5.5' => [94.79, 5.21]], $label, isSplit: TRUE, isCash: $isCash);

				$balances = $this->getGridBalances($operationLast);
				$this->assertEquals(0.0, $balances['4191'], $label.' : 4191 soldé');
				$this->assertEquals(0.0, $balances['44587'], $label.' : 44587 soldé');

			}

		});

	}

	/**
	 * Limite connue jusqu'au 31/12 : un acompte de 50 € saisi comme acompte au cahier (sur la facture d'acompte) le
	 * 12/12/2023, avant le premier exercice, dont la ligne n'entrera donc jamais en comptabilité. La finale déclare le dû,
	 * 47,40 et 2,60 (47,27 aux encaissements), mais reprend une avance que rien n'a écrite : le 4191 reste débiteur de 50
	 * et le 44587 créditeur de 2,61, comme pour un virement réglé avant le premier exercice sans avance aux à-nouveaux.
	 * L'exercice 2026 se clôt ensuite sans que rien de déclaré ni ces deux soldes ne changent.
	 */
	public function testRegisterDepositBeforeFirstYearLimit(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			if($hasVat === FALSE) {
				return;
			}

			foreach($this->getKeepings($accountingMode) as $keeping => [$accountingType, $vatChargeability]) {

				$label = $accountingMode.', '.$keeping;

				if($this->prepareRegister($accountingMode, $accountingType, $vatChargeability, TRUE) === FALSE) {
					return;
				}

				$eRegister = $this->getRegister();

				$before = $this->getYearDeclarations();
				$operationLast = $this->getOperationLast();

				$this->setClock('2023-12-12 12:00:00');

				$eSale = $this->createSaleWithItems($this->getItems([[100.00, 5.5]]), $this->getSaleProperties(), withPayment: FALSE);
				$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 50.00);
				$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, \payment\PaymentLib::getById($ePayment['id'])));
				$this->createCashOnRegister($eRegister, \selling\InvoiceLib::getById($eInvoiceDeposit['id']), \payment\PaymentLib::getById($ePayment['id']), 50.00, 5.5, 47.39, 2.61);

				$this->setClock('2026-04-15 12:00:00');

				$eInvoiceFinal = $this->createInvoice($eSale);
				$ePaymentFinal = $this->createPayment($eInvoiceFinal, 50.00, $this->getMethodTransfer());
				$this->reconcile($eInvoiceFinal, $ePaymentFinal, 50.00);

				$this->importRegister();

				$this->assertFalse($this->isNotImported($eInvoiceFinal), $label.' : la finale s\'importe');

				$after = $this->getYearDeclarations();
				$this->setClock('2026-04-15 12:00:00');

				$this->assertGridDeclared($before, $after, ['5.5' => [47.40, 2.60], 'CA12A' => ['5.5' => [47.40, 2.61]]], $label);

				$balances = $this->getGridBalances($operationLast);
				$this->assertEquals(-50.0, $balances['4191'], $label.' : limite, le 4191 reste débiteur de 50');
				$this->assertEquals(2.61, $balances['44587'], $label.' : limite, le 44587 reste créditeur de 2,61');

				// La clôture de 2026 passe, et ne change rien de ce qui est déclaré ni des deux soldes
				$this->setClock('2027-02-01 10:00:00');

				foreach(\cash\Register::model()->select(\cash\Register::getSelection())->getCollection() as $eRegisterClosed) {
					\cash\CashLib::validateUntilDate($eRegisterClosed, '2026-12-31');
					\cash\RegisterLib::close($eRegisterClosed, '2026-12-31');
				}

				$this->importRegister();
				$this->setClock('2027-02-01 10:00:00');

				$eFinancialYear = \financialYear\FinancialYear::model()
					->select(\financialYear\FinancialYear::getSelection())
					->whereStartDate('2026-01-01')
					->get();

				\financialYear\FinancialYearLib::deleteCache($this->eStructure);

				$this->assertTrue(\financialYear\ClosingLib::closeFinancialYear($this->eStructure, \financialYear\FinancialYearLib::getById($eFinancialYear['id'])), $label.' : la clôture passe');

				// getYearDeclarations() règle la périodicité de l'exercice du jour : le jour revient en 2026
				$this->setClock('2026-04-15 12:00:00');
				$afterClosing = $this->getYearDeclarations();
				$this->setClock('2027-02-01 10:00:00');

				$this->assertGridDeclared($before, $afterClosing, ['5.5' => [47.40, 2.60], 'CA12A' => ['5.5' => [47.40, 2.61]]], $label.', après la clôture');

				$balancesClosed = $this->getGridBalances($operationLast);
				$this->assertEquals(-50.0, $balancesClosed['4191'], $label.' : après la clôture, le 4191 reste débiteur de 50');
				$this->assertEquals(2.61, $balancesClosed['44587'], $label.' : après la clôture, le 44587 reste créditeur de 2,61');

			}

		});

	}

	/**
	 * Base, taxe et 0033 de l'année face au dû. Une finale réglée par virement puis au cahier se lit à un centime près de
	 * base et de taxe : chaque règlement arrondit sa part, l'acompte réglé par virement comme au cahier, et l'ancien code
	 * s'en écartait autant ou plus. Aux encaissements, la base passe avec la taxe basculée, et un centime de taxe que ces
	 * arrondis laissent en attente la retient pour un centime divisé par le taux.
	 */
	// Une clé CA3 ou CA12A remplace l'attendu commun pour ce Cerfa : la CA12A déclare la taxe en base × taux
	private function assertGridDeclared(array $before, array $after, array $expected, string $label, bool $isSplit = FALSE, bool $isCash = FALSE): void {

		foreach(['CA3', 'CA12A'] as $cerfa) {

			foreach(['5.5', '20'] as $vatRate) {

				$field = self::FIELDS[$vatRate];
				[$base, $tax] = $expected[$cerfa][$vatRate] ?? $expected[$vatRate] ?? [0.0, 0.0];

				$baseDeclared = round(($after[$cerfa]['centime'][$field.'-base'] ?? 0.0) - ($before[$cerfa]['centime'][$field.'-base'] ?? 0.0), 2);
				$taxDeclared = round(($after[$cerfa]['centime'][$field] ?? 0.0) - ($before[$cerfa]['centime'][$field] ?? 0.0), 2);

				$this->logGrid($label.', '.$cerfa.', '.$vatRate.' %', $base, $baseDeclared, $tax, $taxDeclared);

				if($isSplit) {
					$this->assertTrue(abs($baseDeclared - $base) <= ($isCash ? round(1 / (float)$vatRate, 2) : 0.0) + 0.011, $label.', '.$cerfa.' : base à '.$vatRate.' %, '.$baseDeclared.' pour un dû de '.$base);
					$this->assertTrue(abs($taxDeclared - $tax) <= 0.011, $label.', '.$cerfa.' : taxe à '.$vatRate.' %, '.$taxDeclared.' pour un dû de '.$tax);
				} else {
					$this->assertEquals($base, $baseDeclared, $label.', '.$cerfa.' : base à '.$vatRate.' %');
					$this->assertEquals($tax, $taxDeclared, $label.', '.$cerfa.' : taxe à '.$vatRate.' %');
				}

			}

			$exempt = round(($after[$cerfa]['centime'][self::FIELD_EXEMPT] ?? 0.0) - ($before[$cerfa]['centime'][self::FIELD_EXEMPT] ?? 0.0), 2);
			$this->assertEquals(0.0, $exempt, $label.', '.$cerfa.' : rien en 0033');

		}

	}

	/** Après la finale : acomptes et client soldés, le 70 à la base de la vente, la caisse et la banque à l'argent reçu. */
	private function assertGridBalances(int $operationLast, array $expected, array $depositSteps, array $finalSteps, string $accountingMode, string $accountingType, string $label, bool $isSplit = FALSE): void {

		$balances = $this->getGridBalances($operationLast);

		$this->logGrid($label.', soldes', 0.0, $balances['4191'], 0.0, $balances['44587']);

		$this->assertEquals(0.0, $balances['4191'], $label.' : 4191 soldé');
		$this->assertEquals(0.0, $balances['44587'], $label.' : 44587 soldé');
		$sold = round(array_sum(array_column($expected, 0)), 2);
		$this->assertTrue(abs($balances['70'] - $sold) <= ($isSplit ? 0.011 : 0.001), $label.' : le 70 porte la vente une fois, '.$balances['70'].' pour '.$sold);

		// Le livre des recettes n'écrit que la recette, sans contrepartie
		if($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS) {
			return;
		}

		$received = ['cahier' => 0.0, 'virement' => 0.0];

		foreach(array_merge($depositSteps, $finalSteps) as [$method, $amount]) {
			$received[($method === 'virement') ? 'virement' : 'cahier'] += $amount;
		}

		$this->assertEquals(round($received['cahier'], 2), $balances['5113'], $label.' : la caisse porte l\'argent reçu au cahier');
		$this->assertEquals(round($received['virement'], 2), $balances['512'], $label.' : la banque porte l\'argent reçu par virement');

		if($accountingType === \financialYear\FinancialYear::ACCRUAL) {
			$this->assertEquals(0.0, $balances['411'], $label.' : le client est soldé');
		}

		$this->assertEquals([], $this->getUnbalancedHashes($operationLast), $label.' : chaque pièce est équilibrée');

	}

	/** Les soldes depuis `$operationLast`, au crédit pour 4191, 44587 et 70, au débit pour 411, 5113 et 512. */
	private function getGridBalances(int $operationLast): array {

		$balances = ['4191' => 0.0, '44587' => 0.0, '70' => 0.0, '411' => 0.0, '5113' => 0.0, '512' => 0.0];
		$credits = ['4191', '44587', '70'];

		foreach(\journal\Operation::model()->select(['accountLabel', 'type', 'amount'])->whereId('>', $operationLast)->getCollection() as $eOperation) {

			foreach($balances as $prefix => $balance) {

				// Une clé numérique de tableau devient un entier
				$prefix = (string)$prefix;

				if(str_starts_with($eOperation['accountLabel'], $prefix)) {
					$sign = (($eOperation['type'] === \journal\Operation::CREDIT) === in_array($prefix, $credits, TRUE)) ? 1 : -1;
					$balances[$prefix] = round($balance + $sign * $eOperation['amount'], 2);
				}

			}

		}

		return $balances;

	}

	/** Le relevé de la grille, sur demande (GRID_LOG=<fichier>), pour en tirer le tableau du dû, de main et d'après. */
	private function logGrid(string $label, float $base, float $baseDeclared, float $tax, float $taxDeclared): void {

		if(getenv('GRID_LOG') !== FALSE) {
			file_put_contents(getenv('GRID_LOG'), $label.'|'.$base.'|'.$baseDeclared.'|'.$tax.'|'.$taxDeclared."\n", FILE_APPEND);
		}

	}

	/** Les mois des scènes ouverts et la tenue posée, l'horloge au premier mois. */
	private function prepareRegister(string $accountingMode, string $accountingType, string $vatChargeability, bool $hasVat): bool {

		$this->tearDown();
		$this->setUp();

		foreach(self::REGISTER_MONTHS as $date) {

			$this->setClock($date.' 12:00:00');

			if($this->prepare($accountingMode, $accountingType, $vatChargeability, $hasVat) === FALSE) {
				return FALSE;
			}

		}

		return TRUE;

	}

	/**
	 * La vente, son acompte de 50 € réglé le 15 mars par virement ou au cahier, une ligne de caisse par taux, et importé,
	 * puis sa finale, créée le 15 avril.
	 *
	 * @return \selling\Invoice la finale
	 */
	private function playRegisterDeposit(array $items, string $method = 'virement'): \selling\Invoice {

		$this->setClock(self::REGISTER_MONTHS[0].' 12:00:00');

		$eSale = $this->createSaleWithItems($this->getItems($items), $this->getSaleProperties(), withPayment: FALSE);

		if($method === 'virement') {

			$ePaymentDeposit = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 50.00, $this->getMethodTransfer());
			$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePaymentDeposit));
			$this->reconcile($eInvoiceDeposit, $ePaymentDeposit, 50.00);
			$this->import();

		} else {

			$ePaymentDeposit = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 50.00);
			$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePaymentDeposit));
			$this->settleRegister(\selling\InvoiceLib::getById($eInvoiceDeposit['id']), $ePaymentDeposit);

		}

		$this->setClock(self::REGISTER_MONTHS[1].' 12:00:00');

		return $this->createInvoice($eSale);

	}

	/**
	 * Base, taxe et 0033 de l'année face au dû, ou face à leur valeur du jour quand elles s'en écartent, le dû dans le
	 * message.
	 *
	 * @param array<string, array{float, float}> $expected
	 * @param ?array{CA3: list<float>, CA12A: list<float>} $today
	 */
	private function assertRegisterDeclared(array $before, array $after, array $expected, ?array $today, string $label): void {

		foreach(['CA3', 'CA12A'] as $cerfa) {

			if($today === NULL) {
				$this->assertDeclared($before[$cerfa], $after[$cerfa], $expected, 0.0, $cerfa, $label.', '.$cerfa);
				continue;
			}

			$position = 0;

			foreach(['5.5', '20'] as $vatRate) {

				$field = self::FIELDS[$vatRate];

				foreach([$field.'-base' => 0, $field => 1] as $key => $index) {

					$due = $expected[$vatRate][$index] ?? 0.0;
					$declared = round(($after[$cerfa]['centime'][$key] ?? 0.0) - ($before[$cerfa]['centime'][$key] ?? 0.0), 2);

					$this->assertEquals($today[$cerfa][$position], $declared, $label.', '.$cerfa.' : '.$key.', '.$declared.' pour une valeur du jour de '.$today[$cerfa][$position].' et un dû de '.$due);
					$position++;

				}

			}

		}

	}

	/**
	 * Règle `$amount` de la finale au cahier, une ligne de caisse par taux au prorata du TTC de la vente, ou par
	 * virement, et l'importe.
	 */
	private function settleFinal(\selling\Invoice $eInvoiceFinal, string $method, float $amount, array $items): void {

		if($method === 'virement') {

			$ePayment = $this->createPayment($eInvoiceFinal, $amount, $this->getMethodTransfer());
			$this->reconcile($eInvoiceFinal, $ePayment, $amount);
			$this->import();

			return;

		}

		$this->settleRegister($eInvoiceFinal, $this->createPayment($eInvoiceFinal, $amount));

	}

	/**
	 * Le règlement d'une facture mis au cahier comme l'écran de caisse l'importe : une ligne par taux, aux montants de la
	 * ventilation du règlement (SuggestionLib::importCreateFromRatios()), puis l'import du mois.
	 */
	private function settleRegister(\selling\Invoice $eInvoice, \payment\Payment $ePayment, \cash\Register $eRegister = new \cash\Register(), bool $import = TRUE): void {

		$eInvoice = $this->getInvoiceForFec($eInvoice['id']);

		// La ventilation lit les articles des ventes de la facture, que l'écran de caisse rattache avant elle
		$cItem = new \Collection();

		foreach($eInvoice['cSale'] as $eSale) {
			$cItem->mergeCollection(\selling\ItemLib::getBySale($eSale));
		}

		$eInvoice['cItem'] = $cItem;

		foreach(\payment\PaymentTransactionLib::getRatios($eInvoice, \payment\PaymentLib::getById($ePayment['id'])) as $amount) {

			$this->createCashOnRegister($eRegister->empty() ? $this->getRegister() : $eRegister, \selling\InvoiceLib::getById($eInvoice['id']), $ePayment, $amount['amountIncludingVat'], $amount['vatRate'], $amount['amountExcludingVat'], $amount['vat']);

		}

		if($import) {
			$this->importRegister($eRegister);
		}

	}

	/**
	 * L'import des factures et du cahier du mois, comme l'écran de précomptabilité le lance : une requête par import, donc
	 * un plan comptable relu à chaque fois, quand le test enchaîne les mois dans un seul processus
	 * (AccountLib::deferred()).
	 */
	private function importRegister(\cash\Register $eRegister = new \cash\Register()): void {

		$eStructure = $this->getStructureAccounting();
		\account\AccountLib::emptyCache($eStructure, $eStructure['eFinancialYear']);

		$this->import();
		$this->importCash();

		if($eRegister->notEmpty() and $eRegister->is($this->getRegister()) === FALSE) {
			\preaccounting\ImportLib::do($eStructure, 'cash', substr(\Clock::date(), 0, 7).'-01', $eRegister);
		}

	}

	/**
	 * Rend à la pièce de cahier de la finale la forme que l'ancien code lui donnait : chaque ligne de caisse pose son
	 * produit et toute la taxe de la finale à son taux, le 4191 n'a ni taux ni règle de taxe collectée, et la reprise
	 * n'a pas de produit. Écrit en direct : la pièce se rejoue telle qu'elle est en base, ce que `build()` refuserait de
	 * produire.
	 *
	 * @param list<array{float, float}> $lines produit et taxe de chaque ligne de caisse, dans l'ordre des taux
	 * @return string la pièce
	 */
	private function ageRegisterPiece(int $operationLast, array $lines): string {

		$cOperation = \journal\Operation::model()
			->select(['id', 'hash', 'accountLabel', 'amount', 'vatRate', 'document'])
			->whereId('>', $operationLast)
			->whereDocument('LIKE', 'Cahier%')
			->sort('id')
			->getCollection();

		$hash = $cOperation->first()['hash'];
		$owned = [];
		$deposit = FALSE;
		$line = -1;

		foreach($cOperation as $eOperation) {

			$label = $eOperation['accountLabel'];

			if(str_starts_with($label, \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS)) {
				$deposit = TRUE;
				\journal\Operation::model()->update($eOperation, ['vatRate' => 0.0, 'vatRule' => \journal\Operation::VAT_STD]);
			} else if(str_starts_with($label, \account\AccountSetting::PRODUCT_ACCOUNT_CLASS)) {

				// Le produit de la reprise suit le 4191 de l'acompte dans la pièce : l'ancien code ne l'écrivait pas
				if($deposit and in_array($eOperation['document'], $owned, TRUE)) {
					\journal\Operation::model()->delete($eOperation);
					continue;
				}

				$line++;
				$deposit = FALSE;
				$owned[] = $eOperation['document'];
				\journal\Operation::model()->update($eOperation, ['amount' => $lines[$line][0]]);

			} else if(str_starts_with($label, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT)) {
				\journal\Operation::model()->update($eOperation, ['amount' => $lines[$line][1]]);
			}

		}

		return $hash;

	}

	/**
	 * Les CA3 mensuelles des mois des scènes additionnées, case par case, et la CA12A de l'année.
	 *
	 * @return array{CA3: array, CA12A: array}
	 */
	private function getYearDeclarations(): array {

		$declarationCa3 = ['classe' => '', 'centime' => []];

		$this->setVatSettings(\financialYear\FinancialYear::REEL_NORMAL, \financialYear\FinancialYear::MONTHLY);

		foreach(self::REGISTER_MONTHS as $date) {

			$this->setClock($date.' 12:00:00');
			$declaration = $this->getDeclaration();

			$declarationCa3['classe'] = $declaration['classe'];

			foreach($declaration['centime'] as $field => $value) {
				if(is_numeric($value)) {
					$declarationCa3['centime'][$field] = round(($declarationCa3['centime'][$field] ?? 0.0) + $value, 2);
				}
			}

		}

		$this->setVatSettings(\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::ANNUALLY);

		return [
			'CA3' => $declarationCa3,
			'CA12A' => $this->getDeclaration(),
		];

	}

	/** Rien de la finale n'est en comptabilité : ni la facture, ni ses règlements, ni ses lignes de caisse. */
	private function isNotImported(\selling\Invoice $eInvoiceFinal): bool {

		$cPayment = \payment\Payment::model()->select(['id', 'accountingHash'])->whereInvoice($eInvoiceFinal)->getCollection();

		return (
			\selling\Invoice::model()->whereId($eInvoiceFinal['id'])->where('accountingHash IS NOT NULL')->exists() === FALSE and
			$cPayment->find(fn($ePayment) => $ePayment['accountingHash'] !== NULL)->empty() and
			\cash\Cash::model()->whereInvoice($eInvoiceFinal)->where('accountingHash IS NOT NULL')->exists() === FALSE
		);

	}

	/** Les pièces de cahier déséquilibrées et, parmi elles, celles qui portent un 4191 (cash/configure/unbalancedPieces). */
	private function countUnbalancedPieces(): array {

		$pieces = \cash\CashLib::getUnbalancedPieces();

		return [
			'unbalanced' => count($pieces),
			'deposit' => count(array_filter($pieces, fn(array $piece) => $piece['hasDeposit'])),
		];

	}

	/** Les pièces écrites depuis `$operationLast` dont le débit ne vaut pas le crédit, avec leur écart au crédit. */
	private function getUnbalancedHashes(int $operationLast): array {

		$balances = [];

		foreach(\journal\Operation::model()->select(['hash', 'type', 'amount'])->whereId('>', $operationLast)->getCollection() as $eOperation) {
			$balances[$eOperation['hash']] = round(($balances[$eOperation['hash']] ?? 0.0) + (($eOperation['type'] === \journal\Operation::CREDIT) ? 1 : -1) * $eOperation['amount'], 2);
		}

		return array_filter($balances, fn(float $balance) => $balance !== 0.0);

	}

	private function prepare(string $accountingMode, string $accountingType, string $vatChargeability, bool $hasVat): bool {

		if($this->requireFinancialYear() === FALSE) {
			return FALSE;
		}

		$this->setAccountingMode($accountingMode);
		$this->setAccountingType($accountingType);

		foreach(self::ACCOUNTS as $account) {
			$this->openAccount($account, 'Produits '.$account.' du décor');
		}

		$this->setAdminOnline();
		$this->setHasVat($hasVat);
		$this->setVatChargeability($vatChargeability);

		return TRUE;

	}

	/**
	 * Base, taxe et opérations non imposables lues par différence avant et après la scène, face aux attendus. La taxe de la
	 * CA12A est base × taux, celle de la CA3 le 4457. Aux encaissements, la base est celle de la facture, au prorata de la
	 * taxe basculée (VatLib::getFlipBases()).
	 *
	 * @param array<string, array{float, float}> $expected
	 */
	private function assertDeclared(array $before, array $after, array $expected, ?float $exempt, string $cerfa, string $label): void {

		$this->assertTrue(str_starts_with($after['classe'], 'vat\\'.($cerfa === 'CA3' ? 'Ca3_' : 'Ca12a_')), $label.' : lue dans son formulaire, '.$after['classe']);

		foreach(self::FIELDS as $vatRate => $field) {

			[$base, $tax] = $expected[$vatRate] ?? [0.0, 0.0];

			$baseDeclared = round(($after['centime'][$field.'-base'] ?? 0.0) - ($before['centime'][$field.'-base'] ?? 0.0), 2);
			$taxDeclared = round(($after['centime'][$field] ?? 0.0) - ($before['centime'][$field] ?? 0.0), 2);

			$this->assertEquals($base, $baseDeclared, $label.' : base à '.$vatRate.' %');

			$taxExpected = ($cerfa === 'CA12A') ? round($base * (float)$vatRate / 100, 2) : $tax;
			$this->assertEquals($taxExpected, $taxDeclared, $label.' : taxe à '.$vatRate.' %');

		}

		// Le 0033 est la case E2 de la CA3 et la ligne 02 de la CA12A
		if($exempt !== NULL) {
			$exemptDeclared = round(($after['centime'][self::FIELD_EXEMPT] ?? 0.0) - ($before['centime'][self::FIELD_EXEMPT] ?? 0.0), 2);
			$this->assertEquals($exempt, $exemptDeclared, $label.' : opérations non imposables (0033)');
		}

	}

	/**
	 * Un acompte de 50 € réglé, puis la finale et son solde de 50 €, le même jour.
	 *
	 * @return array{\payment\Payment, \payment\Payment} les règlements de l'acompte et de la finale
	 */
	private function playOnePeriod(array $items, array $itemsFinal): array {

		$eSale = $this->createSaleWithItems($this->getItems($items), $this->getSaleProperties(), withPayment: FALSE);

		$ePaymentDeposit = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 50.00, $this->getMethodTransfer());
		$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePaymentDeposit));
		$this->reconcile($eInvoiceDeposit, $ePaymentDeposit, 50.00);

		$this->replaceItems($eSale, $itemsFinal);

		$eInvoiceFinal = $this->createInvoice($eSale);
		$ePaymentFinal = $this->createPayment($eInvoiceFinal, 50.00, $this->getMethodTransfer());
		$this->reconcile($eInvoiceFinal, $ePaymentFinal, 50.00);

		$this->import();

		return [$ePaymentDeposit, $ePaymentFinal];

	}

	/**
	 * Un acompte de 50 € réglé d'un virement et importé, puis la finale réglée au cahier de caisse, une ligne par taux
	 * (`$lines`, TTC et taux), et importée du cahier.
	 */
	private function playRegisterFinal(\selling\Sale $eSale, array $lines, array $itemsFinal): void {

		$ePaymentDeposit = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 50.00, $this->getMethodTransfer());
		$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePaymentDeposit));
		$this->reconcile($eInvoiceDeposit, $ePaymentDeposit, 50.00);
		$this->import();

		$this->replaceItems($eSale, $itemsFinal);

		$eInvoiceFinal = $this->createInvoice($eSale);
		$ePaymentFinal = $this->createPayment($eInvoiceFinal, round(array_sum(array_column($lines, 0)), 2));

		foreach($lines as [$amount, $vatRate]) {
			$this->createCashSelling(\selling\InvoiceLib::getById($eInvoiceFinal['id']), $ePaymentFinal, $amount, $vatRate);
		}

		$this->import();
		$this->importCash();

	}

	/** L'acompte de 50 € réglé et importé au jour de l'acompte, puis la finale et son solde au jour de la finale. */
	private function playTwoPeriods(array $items, array $itemsFinal, string $dateDeposit, string $dateFinal): void {

		$this->setClock($dateDeposit.' 12:00:00');

		$eSale = $this->createSaleWithItems($this->getItems($items), $this->getSaleProperties() + ['deliveredAt' => $dateFinal], withPayment: FALSE);
		$ePayment = $this->createPayment(\selling\SaleLib::getById($eSale['id']), 50.00, $this->getMethodTransfer());
		$eInvoiceDeposit = $this->setInvoiceGenerated($this->createInvoiceDeposit($eSale, $ePayment));
		$this->reconcile($eInvoiceDeposit, $ePayment, 50.00);
		$this->import();

		$this->setClock($dateFinal.' 12:00:00');

		$this->replaceItems($eSale, $itemsFinal);

		$eInvoiceFinal = $this->createInvoice($eSale);
		$ePayment = $this->createPayment($eInvoiceFinal, 50.00, $this->getMethodTransfer());
		$this->reconcile($eInvoiceFinal, $ePayment, 50.00);
		$this->import();

	}

	/** Les articles de la vente changent entre l'acompte et la finale ; une liste vide les garde. */
	private function replaceItems(\selling\Sale $eSale, array $items): void {

		if($items === []) {
			return;
		}

		$cItemBefore = \selling\Item::model()->select(\selling\Item::getSelection())->whereSale($eSale)->getCollection();

		$this->createItems(\selling\SaleLib::getById($eSale['id']), $this->getItems($items));

		foreach($cItemBefore as $eItem) {
			\selling\ItemLib::delete($eItem);
		}

	}

	private function import(): void {
		\preaccounting\ImportLib::do($this->getStructureAccounting(), 'invoice', substr(\Clock::date(), 0, 7).'-01', new \cash\Register(), \invoicing\Invoicing::OUT);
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

	/** La déclaration de la période de chaque jour, l'horloge posée sur ce jour. */
	private function getDeclarationsByDate(array $dates): array {

		$declarations = [];

		foreach($dates as $date) {
			$this->setClock($date.' 12:00:00');
			$declarations[$date] = $this->getDeclaration();
		}

		return $declarations;

	}

	/** La déclaration de la période du jour, par les appels de l'écran. */
	private function getDeclaration(): array {

		$eStructure = $this->getStructureAccounting();

		[$vatParameters, $search] = $this->getPeriodSearch();

		$eFinancialYearCerfa = VatLib::getFinancialYearForCerfa($vatParameters);

		return [
			'classe' => VatLib::resolveCerfaClass($eStructure, $eFinancialYearCerfa, $search),
			'centime' => VatLib::getVatDataDeclaration($eStructure, $vatParameters['financialYear'], $search, precision: 2, eFinancialYearCerfa: $eFinancialYearCerfa),
		];

	}

	/** La période de déclaration du jour et sa recherche, comme l'écran les pose. */
	private function getPeriodSearch(): array {

		$eStructure = $this->getStructureAccounting();

		$allPeriods = VatLib::getAllPeriodForDeclaration($eStructure, $eStructure['eFinancialYear']);
		$period = array_find($allPeriods, fn(array $period) => $period['from'] <= \Clock::date() and $period['to'] >= \Clock::date());

		if($period === NULL) {
			throw new \Exception('No period for today, '.count($allPeriods).' found');
		}

		$vatParameters = VatLib::extractCurrentPeriod($allPeriods, $period['from']);

		return [$vatParameters, VatLib::getSearchForPeriod($vatParameters['from'], $vatParameters['to'])];

	}

	/** Sans TVA, aucune déclaration : le chiffre d'affaires du contrôle, par taux taxé, du mois du jour. */
	private function getTaxedSales(): array {

		$search = VatLib::getSearchForPeriod(substr(\Clock::date(), 0, 7).'-01', date('Y-m-t', strtotime(\Clock::date())));

		$sales = [];

		foreach(VatLib::getForCheck($this->getStructureAccounting(), $search)['sales'] as $vatRate => $sale) {
			if((float)$vatRate > 0.0) {
				$sales[$vatRate] = round($sale['amount'], 2);
			}
		}

		return $sales;

	}

	private function getTaxedSalesByDate(array $dates): array {

		$sales = [];

		foreach($dates as $date) {
			$this->setClock($date.' 12:00:00');
			$sales[$date] = $this->getTaxedSales();
		}

		return $sales;

	}

	private function getOperationLast(): int {
		return (int)(\journal\Operation::model()->select(['last' => new \Sql('MAX(id)', 'int')])->get()['last'] ?? 0);
	}

	/** Le compte, le sens, le montant, le taux, la règle et le compte de TVA de chaque ligne écrite depuis $operationLast. */
	private function getOperations(int $operationLast): array {

		return \journal\Operation::model()
			->select(['id', 'accountLabel', 'type', 'amount', 'vatRate', 'vatRule', 'vatAccountNumber'])
			->whereId('>', $operationLast)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => $eOperation['accountLabel'].' '.$eOperation['type'].' '.$eOperation['amount'].' taux '.(float)$eOperation['vatRate'].' '.($eOperation['vatRule'] ?? 'sans règle').' '.($eOperation['vatAccountNumber'] ?? 'sans compte'));

	}

	/**
	 * Remet les lignes de la scène dans l'état où l'import d'avant les laissait : le 44587 au taux 0, le 4191 que rien ne
	 * rattache sans taux ni compte sous la règle que son compte lui donne, le produit que rien ne rattache au taux 0.
	 */
	private function degrade(int $operationLast): void {

		$cOperation = \journal\Operation::model()
			->select(['id', 'accountLabel', 'vatRate', 'operation'])
			->whereId('>', $operationLast)
			->getCollection();

		$linked = [];

		foreach($cOperation as $eOperation) {
			if($eOperation['operation']->notEmpty()) {
				$linked[] = $eOperation['operation']['id'];
			}
		}

		// La règle que l'import d'avant donnait au 4191 de la reprise, celle de son compte (AccountLib::getVatRuleByClass())
		$eFinancialYear = $this->getFinancialYear();
		$vatRuleAdvance = \account\AccountLib::getVatRuleByClass(\account\AccountLib::askByClass(\account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS, $eFinancialYear), $eFinancialYear);

		foreach($cOperation as $eOperation) {

			if(in_array($eOperation['id'], $linked) or (float)$eOperation['vatRate'] === 0.0) {
				continue;
			}

			if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::VAT_TO_REGULATE_DEPOSIT_CLASS)) {
				$values = ['vatRate' => 0.0];
			} else if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], \account\AccountSetting::THIRD_ACCOUNT_RECEIVED_DEPOSIT_CLASS)) {
				$values = ['vatRate' => 0.0, 'vatAccountNumber' => NULL, 'vatRule' => $vatRuleAdvance];
			} else if(\account\AccountLabelLib::isFromClass($eOperation['accountLabel'], (string)\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS)) {
				$values = ['vatRate' => 0.0, 'vatAccountNumber' => NULL];
			} else {
				$values = [];
			}

			if($values === []) {
				continue;
			}

			// Sans build() : le décor remet l'état qu'un import d'avant écrivait, que le produit n'écrit plus
			\journal\Operation::model()->update($eOperation, $values);

		}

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

	private function reconcile(\selling\Invoice $eInvoice, \payment\Payment $ePayment, float $amount): void {

		\bank\ReconciliationLib::create(new \bank\Reconciliation([
			'cashflow' => $this->createCashflowOnBankAccount($amount < 0.0 ? \bank\Cashflow::DEBIT : \bank\Cashflow::CREDIT, $amount, 'Virement du décor FEC'),
			'source' => \bank\Reconciliation::INVOICE,
			'payment' => \payment\PaymentTransactionLib::getAll($eInvoice, \payment\Payment::getSelection() + ['invoice' => \selling\Invoice::getSelection()])->find(fn(\payment\Payment $e) => $e->is($ePayment), limit: 1, default: new \payment\Payment()),
			'invoice' => \selling\InvoiceLib::getById($eInvoice['id']),
			'amount' => $amount,
		]));

	}

	/** Une structure non assujettie vend sans TVA : sa vente le porte, ses articles n'ont pas de taux. */
	private function getSaleProperties(): array {
		return ['hasVat' => \structure\Structure::getConnected()->conf()['hasVat']];
	}

	private function getItems(array $items): array {

		$hasVat = \structure\Structure::getConnected()->conf()['hasVat'];

		return array_map(function(array $item) use($hasVat) {

			[$amount, $vatRate] = $item;
			$vatRate = $hasVat ? $vatRate : 0.0;

			$eProduct = $this->createProduct('Produit '.uniqid());
			$eProduct['privateAccountNumber'] = self::ACCOUNTS[(string)$vatRate];
			$eProduct['proAccountNumber'] = self::ACCOUNTS[(string)$vatRate];
			\product\ProductLib::update($eProduct, ['privateAccountNumber', 'proAccountNumber']);

			return [$amount, $vatRate, $eProduct];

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
