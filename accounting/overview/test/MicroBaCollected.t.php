<?php
namespace overview;

/**
 * Le seuil du micro-BA compte une vente portée au compte d'un client l'année civile où elle est payée (article 69 du CGI,
 * I ; BOI-BA-REG-10-20-10 § 1 et § 80), et une année sans aucune vente payée manque au lieu de compter pour zéro.
 *
 * Le décor est F1 sur ses exercices civils de 2024 à 2027. Les montants attendus sont calculés à la main : une vente de
 * 120,00 vaut 100,00 hors taxes chez un assujetti à 20 %, et 120,00 sinon. Le livre des recettes n'a pas de compte de
 * client : le décor y écrit la vente à chacun de ses paiements, et le seuil doit en compter autant.
 *
 * Lancement : dev/test package=overview file=MicroBaCollected
 */
class MicroBaCollectedTest extends \journal\MicroBookFixtureTest {

	const DESCRIPTION = 'Recette du décor des ventes payées au seuil';

	const CLASS_AGRICULTURAL = '70111';
	const CLASS_ANCILLARY = '70791';

	/** Une aide que le seuil retient : le 741 du plan agricole porte le remboursement forfaitaire de TVA, qui en sort */
	const CLASS_GRANT = '748';

	/** L'exercice du tour est tenu au livre des recettes */
	private bool $isBook = FALSE;

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2027-11-15 10:00:00');

	}

	/** Payée l'année suivante, une vente compte l'année du paiement, pour des exercices civils comme de juillet à juin. */
	public function testInvoicePaidNextYear(): void {

		foreach([FALSE, TRUE] as $isShifted) {

			$this->eachCollectedRegime(function(string $label, bool $hasVat) use ($isShifted) {

				$label .= $isShifted ? ', de juillet à juin' : ', exercices civils';

				$this->shift($isShifted);

				$eFinancialYearSale = $this->financialYearByYear('2026');
				$eFinancialYearPayment = $isShifted ? $eFinancialYearSale : $this->financialYearByYear('2027');

				$eThirdParty = $this->createThirdParty();

				$this->sell($eFinancialYearSale, '2026-12-15', 120.0, $hasVat, $eThirdParty);
				$this->pay($eFinancialYearPayment, '2027-01-10', 120.0, $eThirdParty);

				$reading = $this->read([2026, 2027]);

				$this->assertEquals([2026 => 0.0, 2027 => $hasVat ? 100.0 : 120.0], $this->getReceipts($reading), $label.' : la vente compte en 2027');
				$this->assertEquals([2026], $reading['yearsUnpaid'], $label.' : 2026 n\'a aucune vente payée');

				if($isShifted === FALSE) {
					$acquired = $this->isBook ? [0.0, $hasVat ? 100.0 : 120.0] : [$hasVat ? 100.0 : 120.0, 0.0];
					$this->assertEquals($acquired, [$this->getAcquired('2026'), $this->getAcquired('2027')], $label.' : le réel normal garde la créance acquise (article 69, V), que seul le livre n\'écrit pas');
				}

			});

		}

		$this->shift(FALSE);

	}

	/** Jamais payée, payée en deux fois, payée comptant. */
	public function testSettlements(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			$getExpected = fn(float $amount) => $hasVat ? $amount : round($amount * 1.2, 2);

			$this->sell($this->financialYearByYear('2026'), '2026-12-15', 120.0, $hasVat, $this->createThirdParty());

			$this->assertEquals([2026 => 0.0, 2027 => 0.0], $this->getReceipts($this->read([2026, 2027])), $label.' : jamais payée, elle ne compte pas');

			$this->clean();

			$eThirdParty = $this->createThirdParty();

			$this->sell($this->financialYearByYear('2026'), '2026-06-15', 120.0, $hasVat, $eThirdParty);
			$this->pay($this->financialYearByYear('2026'), '2026-12-20', 60.0, $eThirdParty);
			$this->pay($this->financialYearByYear('2027'), '2027-01-10', 60.0, $eThirdParty);

			$this->assertEquals([2026 => $getExpected(50.0), 2027 => $getExpected(50.0)], $this->getReceipts($this->read([2026, 2027])), $label.' : chaque paiement compte son année');

			$this->clean();

			$this->sellInCash($this->financialYearByYear('2026'), '2026-12-15', 120.0, $hasVat);

			$this->assertEquals([2026 => $getExpected(100.0), 2027 => 0.0], $this->getReceipts($this->read([2026, 2027])), $label.' : au comptant, elle compte à sa date');

		});

	}

	/** Le port refacturé au 7084 suit la vente : le seuil ne le compte pas, au paiement non plus. */
	public function testShippingStaysOutOfTheThreshold(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			$eThirdParty = $this->createThirdParty();
			$total = $hasVat ? 132.0 : 110.0;

			$income = [
				['701', \journal\Operation::CREDIT, 100.0],
				['7084', \journal\Operation::CREDIT, 10.0],
				...($hasVat ? [['44571', \journal\Operation::CREDIT, 22.0]] : []),
			];

			if($this->isBook) {
				$this->write($this->financialYearByYear('2027'), '2027-01-10', $income, $eThirdParty);
			} else {
				$this->write($this->financialYearByYear('2026'), '2026-12-15', [['411', \journal\Operation::DEBIT, $total], ...$income], $eThirdParty);
				$this->pay($this->financialYearByYear('2027'), '2027-01-10', $total, $eThirdParty);
			}

			$this->assertEquals([2026 => 0.0, 2027 => 100.0], $this->getReceipts($this->read([2026, 2027])), $label.' : la vente seule, 10 de port exclus');

		});

	}

	/** Sans aucun compte de client, chaque vente compte à sa date, et aucune année n'est dite sans vente payée. */
	public function testCashSalesOnly(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			foreach([2025, 2026, 2027] as $year) {
				$this->sellInCash($this->financialYearByYear((string)$year), $year.'-06-01', 120.0, $hasVat);
			}

			$reading = $this->read([2025, 2026, 2027]);

			$this->assertEquals(array_fill_keys([2025, 2026, 2027], $hasVat ? 100.0 : 120.0), $this->getReceipts($reading), $label.' : inchangé');
			$this->assertEquals([], $reading['yearsUnpaid'], $label.' : aucune année sans vente payée');

		});

	}

	/**
	 * Une aide constatée à la clôture dans un journal extournable, extournée à l'ouverture, puis versée : elle compte
	 * l'année du versement.
	 */
	public function testAidOfAReversableJournal(): void {

		$this->eachCollectedRegime(function(string $label) {

			// Le livre des recettes n'a pas de journal extournable
			if($this->isBook) {
				return;
			}

			$this->write($this->financialYearByYear('2025'), '2025-12-31', [
				['441', \journal\Operation::DEBIT, 1423.75],
				[self::CLASS_GRANT, \journal\Operation::CREDIT, 1423.75],
			], isReversable: TRUE);
			$this->reverse('2025', '2026');
			$this->write($this->financialYearByYear('2026'), '2026-03-18', [
				['512', \journal\Operation::DEBIT, 1423.75],
				[self::CLASS_GRANT, \journal\Operation::CREDIT, 1423.75],
			]);

			$this->assertEquals([2025 => 0.0, 2026 => 1423.75], $this->getReceipts($this->read([2025, 2026])), $label.' : l\'aide compte à son versement');

		});

	}

	/**
	 * Une vente encaissée dont une part est reportée à la main dans un journal extournable : l'encaissement compte en
	 * entier.
	 */
	public function testDeferredPartOfACashSale(): void {

		$this->eachCollectedRegime(function(string $label) {

			// Le livre des recettes n'a pas de journal extournable
			if($this->isBook) {
				return;
			}

			$this->write($this->financialYearByYear('2026'), '2026-06-01', [
				['512', \journal\Operation::DEBIT, 1000.0],
				['701', \journal\Operation::CREDIT, 1000.0],
			]);
			$this->write($this->financialYearByYear('2026'), '2026-12-31', [
				['701', \journal\Operation::DEBIT, 400.0],
				['487', \journal\Operation::CREDIT, 400.0],
			], isReversable: TRUE);
			$this->reverse('2026', '2027');

			$this->assertEquals([2026 => 1000.0, 2027 => 0.0], $this->getReceipts($this->read([2026, 2027])), $label.' : le report ne change pas l\'encaissement');

		});

	}

	/**
	 * Une vente au compte du client dans un journal extournable, extournée à l'ouverture, puis payée au même compte : elle
	 * compte l'année de ses paiements, mais TVA comprise, et le règlement est dit à vérifier. Le bon montant est hors taxes,
	 * 100,00 pour 120,00 reçus : `CollectedIncomeLib` ne retrouve pas la vente que l'ouverture a contre-passée.
	 */
	public function testSaleOfAReversableJournal(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			// Le livre des recettes n'a pas de journal extournable
			if($this->isBook) {
				return;
			}

			foreach([[120.0, 'payée en entier'], [60.0, 'payée pour moitié'], [0.0, 'jamais payée']] as [$paid, $settlement]) {

				$this->clean();

				$eThirdParty = $this->createThirdParty();

				$this->sellReversed($hasVat, $eThirdParty);

				if($paid > 0.0) {
					$this->pay($this->financialYearByYear('2027'), '2027-01-10', $paid, $eThirdParty);
				}

				$this->assertEquals([2026 => 0.0, 2027 => $paid], $this->getReceipts($this->read([2026, 2027])), $label.' : '.$settlement);

				$lines = \journal\CollectedIncomeLib::getLines(new \Collection([$this->financialYearByYear('2026'), $this->financialYearByYear('2027')]));

				$this->assertEquals(
					($hasVat and $paid > 0.0) ? [['2027-01-10', $paid]] : [],
					array_map(fn(array $line) => [$line['date'], $line['amount']], $lines['toCheckCounted']),
					$label.' : '.$settlement.', le montant TVA comprise est à vérifier'
				);

			}

		});

	}

	/**
	 * Une vente au compte du client en comptabilité, payée l'année suivante tenue au livre des recettes, qui écrit le
	 * règlement en recette : elle compte une fois, l'année du règlement.
	 */
	public function testPaidUnderTheBook(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			// La tenue du tour est celle de 2027 : le livre, après une année en comptabilité
			if($this->isBook === FALSE) {
				return;
			}

			$this->applyRegime($this->financialYearByYear('2026'), \financialYear\FinancialYear::ACCOUNTING, $hasVat, \financialYear\FinancialYear::CASH);
			$this->forget();

			$eThirdParty = $this->createThirdParty();

			$this->isBook = FALSE;
			$this->sell($this->financialYearByYear('2026'), '2026-12-15', 120.0, $hasVat, $eThirdParty);
			$this->isBook = TRUE;
			$this->pay($this->financialYearByYear('2027'), '2027-01-10', 120.0, $eThirdParty);

			$reading = $this->read([2026, 2027]);

			$this->assertEquals([2026 => 0.0, 2027 => $hasVat ? 100.0 : 120.0], $this->getReceipts($reading), $label.' : la vente compte une fois, au livre');
			$this->assertEquals([2026], $reading['yearsUnpaid'], $label.' : 2026 n\'a aucune vente payée');

		});

	}

	/**
	 * Trois années encaissées de 128 000, 129 000 et 130 000, et 6 000 de 2026 qu'un client doit encore :
	 * 387 000 / 3 = 129 000, sous 129 200. Comptée à sa date, la vente porterait la moyenne à 131 000.
	 */
	public function testUnpaidSaleKeepsTheAverageUnderTheLimit(): void {

		$this->eachCollectedRegime(function(string $label) {

			$this->createReceipts([2024 => 128000.0, 2025 => 129000.0, 2026 => 130000.0]);
			$this->sell($this->financialYearByYear('2026'), '2026-12-15', 6000.0, FALSE, $this->createThirdParty());

			$threshold = $this->getThreshold('2027');

			$this->assertEquals(129000.0, $threshold['lines'][0]['amount'], $label.' : la moyenne des ventes payées');
			$this->assertEquals(ThresholdLib::UNDER, $threshold['state'], $label.' : sous la limite');

		});

	}

	/** Une année couverte sans vente payée manque, à la carte comme au dossier de gestion ; saisie à zéro, elle compte à la carte. */
	public function testYearWithoutAPaidSale(): void {

		$this->eachCollectedRegime(function(string $label) {

			$this->createReceipts([2024 => 60000.0, 2026 => 60000.0]);
			$this->sell($this->financialYearByYear('2025'), '2025-06-15', 1200.0, FALSE, $this->createThirdParty());

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([[2025], [2025], []], [$threshold['missing'], $threshold['unpaid'], $threshold['partial']], $label.' : 2025 manque, faute de vente payée');
			$this->assertEquals(ThresholdLib::INCOMPLETE, $threshold['state'], $label.' : sans moyenne');
			$this->assertEquals([2024 => 60000.0, 2025 => NULL, 2026 => 60000.0], $threshold['receipts'], $label.' : les deux autres se lisent');

			$this->enter(2025, 0.0);

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([[], [], [2025]], [$threshold['missing'], $threshold['unpaid'], $threshold['entered']], $label.' : 2025 se lit à sa saisie');
			$this->assertEquals([], $threshold['replaced'], $label.' : l\'exercice ne remplace pas la saisie');
			$this->assertEquals(40000.0, $threshold['lines'][0]['amount'], $label.' : 120 000 sur trois ans');

			$threshold = ManagementFileLib::computeMicroThreshold($this->close('2026'));

			$this->assertEquals([[2025], [2025], [], NULL], [$threshold['missing'], $threshold['unpaid'], $threshold['partial'], $threshold['conditional']], $label.' : le dossier de gestion ne lit pas la saisie');

			\financialYear\Income::model()->whereYear(2025)->delete();
			$this->updateFinancialYear($this->financialYearByYear('2026'), ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);

		});

	}

	/**
	 * Ce qui fait lire 2025 entre 2024 et 2026 : une vente payée que le seuil retient, ou à défaut des ventes payées qu'il
	 * ne retient pas, ici l'achat-revente du 707, quand aucune vente agricole de l'année n'attend son paiement.
	 */
	public function testWhatMakesAYearRead(): void {

		$getSales = fn(float $amount, string $class) => [['512', \journal\Operation::DEBIT, $amount], [$class, \journal\Operation::CREDIT, $amount]];
		$refund = [['701', \journal\Operation::DEBIT, 50.0], ['512', \journal\Operation::CREDIT, 50.0]];

		$this->eachCollectedRegime(function(string $label, bool $hasVat) use ($getSales, $refund) {

			foreach([
				// Le livre des recettes n'écrit pas la vente que le client doit encore : le 707 seul n'y fait jamais lire l'année
				['140 000 dus et 4 000 d\'aide', TRUE, [$getSales(4000.0, self::CLASS_GRANT)], NULL, NULL],
				['140 000 dus, 4 000 d\'aide et 20 000 au 707', TRUE, [$getSales(4000.0, self::CLASS_GRANT), $getSales(20000.0, '707')], NULL, NULL],
				['140 000 dus et 20 000 au 707', TRUE, [$getSales(20000.0, '707')], NULL, NULL],
				['20 000 au 707', FALSE, [$getSales(20000.0, '707')], 0.0, NULL],
				['4 000 d\'aide', FALSE, [$getSales(4000.0, self::CLASS_GRANT)], NULL, NULL],
				['50 rendus', FALSE, [$refund], NULL, NULL],
				['30 vendus et 50 rendus', FALSE, [$getSales(30.0, '701'), $refund], NULL, NULL],
				['50 rendus et 20 000 au 707', FALSE, [$refund, $getSales(20000.0, '707')], NULL, NULL],
				['80 vendus et 50 rendus', FALSE, [$getSales(80.0, '701'), $refund], 30.0, 30.0],
			] as [$case, $isDue, $groups, $receipts, $receiptsBook]) {

				$this->clean();
				$this->createReceipts([2024 => 140000.0, 2026 => 140000.0]);

				if($isDue) {
					$this->sell($this->financialYearByYear('2025'), '2025-06-15', 140000.0, $hasVat, $this->createThirdParty());
				}

				foreach($groups as $lines) {
					$this->write($this->financialYearByYear('2025'), '2025-06-20', $lines);
				}

				$expected = $this->isBook ? $receiptsBook : $receipts;
				$unpaid = ($expected === NULL) ? [2025] : [];

				$threshold = $this->getThreshold('2027');

				$this->assertEquals([$unpaid, $expected], [$threshold['unpaid'], $threshold['receipts'][2025]], $label.' : '.$case);

				$threshold = ManagementFileLib::computeMicroThreshold($this->close('2026'));

				$this->assertEquals([$unpaid, $expected], [$threshold['unpaid'], $threshold['receipts'][2025]], $label.' : '.$case.', au dossier de gestion');

				$this->updateFinancialYear($this->financialYearByYear('2026'), ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);

			}

		});

	}

	/**
	 * 2026 n'a que des ventes du 707 payées. Une vente agricole de 2025 encore due la fait manquer, celle de 2024 non. Au livre
	 * des recettes, qui n'écrit pas ce qui est dû, elle manque toujours.
	 */
	public function testAnUnpaidSaleOfTheYearBeforeHoldsTheYear(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			foreach([2025 => [2026], 2024 => []] as $yearSold => $unpaid) {

				$this->clean();
				$this->createReceipts([2024 => 60000.0, 2025 => 60000.0]);
				$this->sell($this->financialYearByYear((string)$yearSold), $yearSold.'-12-15', 1200.0, $hasVat, $this->createThirdParty());
				$this->write($this->financialYearByYear('2026'), '2026-06-20', [
					['512', \journal\Operation::DEBIT, 20000.0],
					['707', \journal\Operation::CREDIT, 20000.0],
				]);

				$threshold = $this->getThreshold('2027');
				$unpaid = $this->isBook ? [2026] : $unpaid;

				$this->assertEquals([$unpaid, $unpaid === [] ? 0.0 : NULL], [$threshold['unpaid'], $threshold['receipts'][2026]], $label.' : vente de '.$yearSold.' encore due');

			}

		});

	}

	/** Ce qui reste dû au 31 décembre, et la part des ventes de l'année et de la précédente. */
	public function testTheRecentPartOfWhatIsDue(): void {

		$this->eachCollectedRegime(function(string $label) {

			if($this->isBook) {
				return;
			}

			foreach([2024 => 30.0, 2025 => 200.0, 2026 => 1000.0] as $year => $amount) {
				$this->sell($this->financialYearByYear((string)$year), $year.'-06-15', $amount, FALSE, $this->createThirdParty());
			}

			$cFinancialYear = new \Collection();

			foreach(['2024', '2025', '2026'] as $year) {
				$cFinancialYear[$this->financialYearByYear($year)['id']] = $this->financialYearByYear($year);
			}

			$unpaid = array_map(fn(array $line) => [$line['year'], $line['amount'], $line['recent']], \journal\CollectedIncomeLib::getLines($cFinancialYear)['unpaid']);

			$this->assertEquals([[2024, 30.0, 30.0], [2025, 230.0, 230.0], [2026, 1230.0, 1200.0]], $unpaid, $label.' : '.json_encode($unpaid));

		});

	}

	/**
	 * Avec le 707 seul payé, l'écran dit qu'aucune vente agricole n'est payée, et demande les ventes agricoles et les aides au
	 * lieu des recettes. Saisie à zéro, l'année se lit. À côté d'une année sans aucune vente payée, chacune garde sa phrase.
	 */
	public function testPaidSalesOutsideTheThresholdAreNotDenied(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			$this->createReceipts([2024 => 60000.0, 2026 => 60000.0]);
			$this->sell($this->financialYearByYear('2025'), '2025-06-15', 1200.0, $hasVat, $this->createThirdParty());

			$hasPhrase = fn(string $phrase) => str_contains(new ThresholdUi(isCashReceipts: $this->isBook)->getList([$this->getThreshold('2027')], TRUE), $phrase);

			$zero = \util\TextUi::money(0.0, precision: 0);
			$getInvites = fn(int $year) => [
				$hasPhrase('Enregistrez les paiements reçus en '.$year.', ou saisissez vos recettes de '.$year.'. Si vous n\'avez rien encaissé cette année-là, saisissez '.$zero.'.'),
				$hasPhrase('Enregistrez les paiements reçus en '.$year.', ou saisissez les ventes agricoles et les aides payées en '.$year.'. Si vous n\'en avez encaissé aucune, saisissez '.$zero.'.'),
			];
			$agricultural = 'Aucune vente agricole de 2025 n\'est enregistrée comme payée.';

			$this->assertEquals([TRUE, FALSE], [$hasPhrase('Aucune vente payée'), $hasPhrase($agricultural)], $label.' : aucune vente n\'est payée');
			$this->assertEquals([TRUE, FALSE], $getInvites(2025), $label.' : la carte demande les recettes');

			$this->write($this->financialYearByYear('2025'), '2025-06-20', [
				['512', \journal\Operation::DEBIT, 20000.0],
				['707', \journal\Operation::CREDIT, 20000.0],
			]);

			$this->assertEquals([[2025], [2025]], [$this->getThreshold('2027')['unpaid'], $this->getThreshold('2027')['unpaidOutside']], $label.' : elle manque');
			$this->assertEquals([FALSE, TRUE], [$hasPhrase('Aucune vente payée'), $hasPhrase($agricultural)], $label.' : des ventes du 707 sont payées');
			$this->assertEquals([FALSE, TRUE], $getInvites(2025), $label.' : la carte demande les ventes agricoles et les aides');

			$this->enter(2025, 0.0);

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([[], [2025], 0.0], [$threshold['unpaid'], $threshold['entered'], $threshold['receipts'][2025]], $label.' : saisie à zéro, elle se lit');

			\financialYear\Income::model()->whereYear(2025)->delete();

			$this->clean();
			$this->createReceipts([2026 => 60000.0]);
			$this->sell($this->financialYearByYear('2025'), '2025-06-15', 1200.0, $hasVat, $this->createThirdParty());
			$this->write($this->financialYearByYear('2025'), '2025-06-20', [
				['512', \journal\Operation::DEBIT, 20000.0],
				['707', \journal\Operation::CREDIT, 20000.0],
			]);

			$this->assertEquals([[2024, 2025], [2025]], [$this->getThreshold('2027')['unpaid'], $this->getThreshold('2027')['unpaidOutside']], $label.' : deux années manquent, une seule a des ventes du 707 payées');
			$this->assertEquals([[TRUE, FALSE], [FALSE, TRUE]], [$getInvites(2024), $getInvites(2025)], $label.' : une phrase pour chacune');

		});

	}

	/**
	 * 2025 n'a que des ventes d'un compte rangé en annexe : payées dans l'année, elles la font lire pour zéro, comme celles du
	 * 707. Facturées seulement, ou payées l'année d'après, elles ne prouvent rien et l'année manque.
	 */
	public function testOnlyPaidAncillarySalesReadTheYear(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			$this->setAncillaryActivity(TRUE);

			// À rebours : un compte créé se recopie sur les exercices suivants qui ne l'ont pas encore
			foreach(['2027', '2026', '2025', '2024'] as $year) {
				$this->createAccount(self::CLASS_ANCILLARY, $this->financialYearByYear($year), \financialYear\Income::COMMERCIAL_SALES);
			}

			foreach([
				// Le cas, s'il est vendu au comptant, le jour du paiement, si une vente agricole est due, s'il est lu, s'il a des ventes payées
				['au comptant', TRUE, NULL, FALSE, TRUE, TRUE],
				['facturées et impayées', FALSE, NULL, FALSE, FALSE, FALSE],
				['facturées et payées en 2025', FALSE, '2025-09-10', FALSE, TRUE, TRUE],
				['facturées en 2025 et payées en 2026', FALSE, '2026-01-10', FALSE, FALSE, FALSE],
				['au comptant, une vente agricole due', TRUE, NULL, TRUE, FALSE, TRUE],
			] as [$case, $isCash, $datePaid, $isDue, $isRead, $isOutside]) {

				$this->clean();
				$this->createReceipts([2024 => 60000.0, 2026 => 60000.0]);

				$eThirdParty = $this->createThirdParty();

				if($isCash) {
					$this->write($this->financialYearByYear('2025'), '2025-06-20', [
						['512', \journal\Operation::DEBIT, 24000.0],
						[self::CLASS_ANCILLARY, \journal\Operation::CREDIT, 24000.0],
					]);
				} else {
					$this->sell($this->financialYearByYear('2025'), '2025-06-20', 24000.0, $hasVat, $eThirdParty, self::CLASS_ANCILLARY);
				}

				if($datePaid !== NULL) {
					$this->pay($this->financialYearByYear(substr($datePaid, 0, 4)), $datePaid, 24000.0, $eThirdParty, self::CLASS_ANCILLARY);
				}

				if($isDue) {
					$this->sell($this->financialYearByYear('2025'), '2025-06-15', 1200.0, $hasVat, $this->createThirdParty());
				}

				$threshold = $this->getThreshold('2027');
				$unpaid = ($isRead and $this->isBook === FALSE) ? [] : [2025];

				$this->assertEquals([[], []], [$threshold['unranged'], $threshold['partial']], $label.' : '.$case.', 2025 est rangée et couverte');
				$this->assertEquals([$unpaid, $unpaid === [] ? 0.0 : NULL], [$threshold['unpaid'], $threshold['receipts'][2025]], $label.' : '.$case);
				$this->assertEquals(($isOutside and $unpaid !== []) ? [2025] : [], $threshold['unpaidOutside'], $label.' : '.$case.', les ventes payées hors du seuil');

			}

			$this->setAncillaryActivity(FALSE);

		});

	}

	/**
	 * 2026 n'a que des ventes du 707 payées, après une année au livre des recettes ou sans exercice : rien ne dit les ventes
	 * agricoles d'avant encore dues, et 2026 manque. La créance reprise à l'ouverture n'y change rien, due ou perdue, faute de
	 * dire de quelle vente elle vient. Payée, elle compte pour sa somme. Saisie à zéro, 2026 se lit.
	 */
	public function testAnUnknownYearBeforeHoldsTheYear(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			foreach(['après le livre' => TRUE, 'première année' => FALSE] as $before => $isBookBefore) {

				$eFinancialYearBefore = $this->financialYearByYear('2025');

				if($isBookBefore) {
					$this->applyRegime($eFinancialYearBefore, \financialYear\FinancialYear::CASH_RECEIPTS, $hasVat, \financialYear\FinancialYear::CASH);
				} else {
					$this->applyRegime($eFinancialYearBefore, \financialYear\FinancialYear::ACCOUNTING, $hasVat, \financialYear\FinancialYear::CASH);
					$this->updateFinancialYear($eFinancialYearBefore, ['startDate' => '1995-01-01', 'endDate' => '1995-12-31']);
					$this->eStructure['startedAt'] = 2026;
				}

				foreach([
					['sans créance reprise', FALSE, NULL, NULL],
					['une créance reprise, encore due', TRUE, NULL, NULL],
					['une créance reprise, perdue', TRUE, '654', NULL],
					['une créance reprise, payée', TRUE, '512', 1200.0],
				] as [$case, $isCarried, $class, $receipts]) {

					$this->clean();

					if($isBookBefore) {
						$this->createReceipts([2024 => 60000.0, 2025 => 60000.0]);
					}

					$this->write($this->financialYearByYear('2026'), '2026-06-20', [
						['512', \journal\Operation::DEBIT, 20000.0],
						['707', \journal\Operation::CREDIT, 20000.0],
					]);

					$eThirdParty = $this->createThirdParty();

					if($isCarried) {
						$this->createOperation($this->financialYearByYear('2026'), '411', \journal\Operation::DEBIT, 1200.0, '2026-01-01', isOpening: TRUE, eThirdParty: $eThirdParty, hash: \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED));
					}

					if($class !== NULL) {
						$this->write($this->financialYearByYear('2026'), '2026-10-01', [
							[$class, \journal\Operation::DEBIT, 1200.0],
							['411', \journal\Operation::CREDIT, 1200.0],
						], $eThirdParty);
					}

					$threshold = $this->getThreshold('2027');

					$this->assertEquals([$receipts === NULL ? [2026] : [], $receipts], [$threshold['missing'], $threshold['receipts'][2026]], $label.', '.$before.' : '.$case);
					$this->assertEquals($receipts === NULL ? [] : [2026 => $receipts], $threshold['carried'], $label.', '.$before.' : '.$case.', la part reprise');

				}

				$this->clean();
				$this->write($this->financialYearByYear('2026'), '2026-06-20', [
					['512', \journal\Operation::DEBIT, 20000.0],
					['707', \journal\Operation::CREDIT, 20000.0],
				]);

				if($isBookBefore) {
					$this->createReceipts([2024 => 60000.0, 2025 => 60000.0]);
				}

				$isAsked = fn() => str_contains(new ThresholdUi(isCashReceipts: FALSE)->getList([ThresholdLib::MICRO_BA => $this->getThreshold('2027')], TRUE), 'Aucune vente agricole de 2026 n\'est enregistrée comme payée.');

				$this->assertTrue($isAsked(), $label.', '.$before.' : la carte demande 2026');

				$this->enter(2026, 0.0);

				$threshold = $this->getThreshold('2027');

				$this->assertEquals([[], [2026], 0.0, ThresholdLib::UNDER], [$threshold['missing'], $threshold['entered'], $threshold['receipts'][2026], $threshold['state']], $label.', '.$before.' : saisie à zéro, 2026 se lit');
				$this->assertFalse($isAsked(), $label.', '.$before.' : la carte ne la demande plus');

				\financialYear\Income::model()->whereYear(2026)->delete();

				if($isBookBefore === FALSE) {
					$this->updateFinancialYear($eFinancialYearBefore, ['startDate' => '2025-01-01', 'endDate' => '2025-12-31']);
				}

			}

		});

	}

	/**
	 * 2026 n'a que des ventes du 707 payées, après une année en comptabilité où rien n'est dû. Tenue au livre des recettes, elle
	 * manque : il n'écrit pas ce que les clients doivent encore. En comptabilité, elle se lit pour zéro.
	 */
	public function testABookYearAfterAnAccountingYearIsMissing(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			$this->createReceipts([2024 => 60000.0, 2025 => 60000.0]);
			$this->write($this->financialYearByYear('2026'), '2026-06-20', [
				['512', \journal\Operation::DEBIT, 20000.0],
				['707', \journal\Operation::CREDIT, 20000.0],
			]);

			foreach([
				[\financialYear\FinancialYear::ACCOUNTING, [], 0.0],
				[\financialYear\FinancialYear::CASH_RECEIPTS, [2026], NULL],
			] as [$accountingMode, $unpaid, $receipts]) {

				$this->applyRegime($this->financialYearByYear('2026'), $accountingMode, $hasVat, \financialYear\FinancialYear::CASH);

				$threshold = $this->getThreshold('2027');

				$this->assertEquals([$unpaid, $receipts], [$threshold['unpaid'], $threshold['receipts'][2026]], $label.', 2026 en '.$accountingMode);

			}

		});

	}

	/** Une vente d'achat-revente que le client doit encore ne dit rien des ventes agricoles : l'année se lit pour zéro. */
	public function testADueResaleDoesNotHoldTheYear(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			$this->createReceipts([2024 => 60000.0, 2026 => 60000.0]);
			$this->sell($this->financialYearByYear('2025'), '2025-06-15', 1200.0, $hasVat, $this->createThirdParty(), '707');
			$this->write($this->financialYearByYear('2025'), '2025-06-20', [
				['512', \journal\Operation::DEBIT, 20000.0],
				['707', \journal\Operation::CREDIT, 20000.0],
			]);

			$threshold = $this->getThreshold('2027');
			$unpaid = $this->isBook ? [2025] : [];

			$this->assertEquals([$unpaid, $unpaid === [] ? 0.0 : NULL], [$threshold['unpaid'], $threshold['receipts'][2025]], $label);

		});

	}

	/** Avec une activité annexe et aucune vente payée en 2025, la ligne de l'année dit seule ce qui manque, au dossier comme au PDF. */
	public function testAnAncillaryStructureWithoutPaidSales(): void {

		$this->eachCollectedRegime(function(string $label) {

			$this->createReceipts([2024 => 60000.0, 2026 => 60000.0]);

			$threshold = ManagementFileLib::computeMicroThreshold($this->close('2026'));

			$this->assertEquals([[2025], []], [$threshold['unpaid'], $threshold['unpaidOutside']], $label.' : 2025 manque, sans autre vente payée');

			$this->setAncillaryActivity(TRUE);

			foreach($this->getManagementFiles($threshold) as $screen => $text) {
				$this->assertEquals([1, 0], [substr_count($text, 'Aucune vente agricole de 2025 n\'est enregistrée comme payée.'), substr_count($text, 'Aucune vente payée')], $label.', '.$screen);
			}

			$this->setAncillaryActivity(FALSE);

			$this->updateFinancialYear($this->financialYearByYear('2026'), ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);

		});

	}

	/** Le dossier de gestion sait lui aussi que l'année qui manque a des ventes payées hors du seuil. */
	public function testTheManagementFileKnowsTheOtherSales(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			$this->createReceipts([2024 => 60000.0, 2026 => 60000.0]);
			$this->sell($this->financialYearByYear('2025'), '2025-06-15', 1200.0, $hasVat, $this->createThirdParty());
			$this->write($this->financialYearByYear('2025'), '2025-06-20', [
				['512', \journal\Operation::DEBIT, 20000.0],
				['707', \journal\Operation::CREDIT, 20000.0],
			]);

			$threshold = ManagementFileLib::computeMicroThreshold($this->close('2026'));

			$this->assertEquals([[2025], [2025]], [$threshold['unpaid'], $threshold['unpaidOutside']], $label.' : 2025 manque, avec des ventes du 707 payées');

			// À la place du montant de l'année, et pas une seconde fois sous les années
			foreach($this->getManagementFiles($threshold) as $screen => $text) {
				$this->assertEquals([1, 0], [substr_count($text, 'Aucune vente agricole de 2025 n\'est enregistrée comme payée.'), substr_count($text, 'Aucune vente payée')], $label.', '.$screen.' : aucune vente agricole');
			}

			$this->updateFinancialYear($this->financialYearByYear('2026'), ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);

			$this->clean();
			$this->createReceipts([2024 => 60000.0, 2026 => 60000.0]);
			$this->sell($this->financialYearByYear('2025'), '2025-06-15', 1200.0, $hasVat, $this->createThirdParty());
			$this->forget();

			foreach($this->getManagementFiles(ManagementFileLib::computeMicroThreshold($this->close('2026'))) as $screen => $text) {
				$this->assertEquals([0, 1, 0], [substr_count($text, 'Aucune vente agricole'), substr_count($text, 'Aucune vente payée'), substr_count($text, 'Enregistrez les paiements')], $label.', '.$screen.' : aucune vente, dite une fois et sans rien demander');
			}

			// Sans aucune vente payée en 2024, et avec le 707 payé en 2025
			$this->clean();
			$this->createReceipts([2026 => 60000.0]);
			$this->sell($this->financialYearByYear('2025'), '2025-06-15', 1200.0, $hasVat, $this->createThirdParty());
			$this->write($this->financialYearByYear('2025'), '2025-06-20', [
				['512', \journal\Operation::DEBIT, 20000.0],
				['707', \journal\Operation::CREDIT, 20000.0],
			]);
			$this->forget();

			$threshold = ManagementFileLib::computeMicroThreshold($this->financialYearByYear('2026'));

			$this->assertEquals([[2024, 2025], [2025]], [$threshold['unpaid'], $threshold['unpaidOutside']], $label.' : deux années manquent, une seule a des ventes du 707 payées');

			foreach($this->getManagementFiles($threshold) as $screen => $text) {
				$this->assertEquals([1, 1], [substr_count($text, 'Aucune vente payée'), substr_count($text, 'Aucune vente agricole de 2025 n\'est enregistrée comme payée.')], $label.', '.$screen.' : chaque année dit ce qui lui manque, sur sa ligne');
			}

			$this->updateFinancialYear($this->financialYearByYear('2026'), ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);

		});

	}

	/** La carte et le dossier reçoivent la même part reprise, celle des seules années lues. */
	public function testEveryScreenKnowsTheCarriedPart(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			$eThirdParty = $this->createThirdParty();

			$this->createReceipts([2025 => 60000.0, 2026 => 60000.0]);
			$this->carry(1200.0, $eThirdParty);
			$this->write($this->financialYearByYear('2024'), '2024-06-20', [
				['512', \journal\Operation::DEBIT, 1200.0],
				['411', \journal\Operation::CREDIT, 1200.0],
			], $eThirdParty);

			$threshold = $this->getThreshold('2027');
			$thresholdFile = ManagementFileLib::computeMicroThreshold($this->close('2026'));

			$this->assertEquals([[2024 => 1200.0], [2024 => 1200.0]], [$threshold['carried'], $thresholdFile['carried']], $label.' : la carte et le dossier');

			$phrase = 'Le montant de 2024 est estimé. Il comprend '.\util\TextUi::money(1200.0, precision: 0).' de ventes d\'avant 2024, qui ne sont peut-être pas toutes agricoles.';

			foreach($this->getCards($threshold) + $this->getManagementFiles($thresholdFile) as $screen => $text) {
				$this->assertEquals([1, 1], [substr_count($text, $phrase), substr_count($text, 'est estimé')], $label.', '.$screen.' : l\'année est dite estimée, une fois');
			}

			$this->updateFinancialYear($this->financialYearByYear('2026'), ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);

			$this->write($this->financialYearByYear('2024'), '2024-09-20', [
				[self::CLASS_AGRICULTURAL, \journal\Operation::DEBIT, 1200.0],
				['512', \journal\Operation::CREDIT, 1200.0],
			]);

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([[2024], []], [$threshold['unpaid'], $threshold['carried']], $label.' : une année qui manque n\'a pas de part reprise');

			foreach($this->getCards($threshold) as $screen => $text) {
				$this->assertEquals(0, substr_count($text, 'est estimé'), $label.', '.$screen.' : une année qui manque n\'est pas dite estimée');
			}

		});

	}

	/** 120,00 repris à l'ouverture de 2024 et soldés le premier jour au 455 dans l'écriture d'une vente de 60,00 : 180,00 comptent, dont 120,00 estimés. */
	public function testACarriedReceivableSettledWithASaleIsEstimated(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			$eThirdParty = $this->createThirdParty();

			$this->createReceipts([2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0]);
			$this->carry(120.0, $eThirdParty);
			$this->write($this->financialYearByYear('2024'), '2024-01-01', [
				['455', \journal\Operation::DEBIT, 180.0],
				['411', \journal\Operation::CREDIT, 120.0],
				['701', \journal\Operation::CREDIT, 60.0],
			], $eThirdParty);

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([60180.0, [2024 => 120.0]], [$threshold['receipts'][2024], $threshold['carried']], $label);

		});

	}

	/**
	 * Une aide de 1 441,30 reprise à l'ouverture de 2024, extournée puis versée au produit : la carte, le dossier et la moyenne
	 * conditionnelle disent ce qui manque à 2024, sans changer son montant. Un versement que rien n'explique en 2025 la dit estimée, sans montant.
	 */
	public function testEveryScreenKnowsTheUncountedGrant(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			$eFinancialYearFirst = $this->financialYearByYear('2024');

			$this->createReceipts([2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0]);
			$this->createOperation($eFinancialYearFirst, '4487', \journal\Operation::DEBIT, 1441.30, '2024-01-01', isOpening: TRUE, hash: \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED));
			$this->write($eFinancialYearFirst, '2024-01-01', [
				[self::CLASS_GRANT, \journal\Operation::DEBIT, 1441.30],
				['4487', \journal\Operation::CREDIT, 1441.30],
			]);
			$this->write($eFinancialYearFirst, '2024-03-05', [
				['512', \journal\Operation::DEBIT, 1441.30],
				[self::CLASS_GRANT, \journal\Operation::CREDIT, 1441.30],
			]);
			$this->write($this->financialYearByYear('2025'), '2025-03-05', [
				['512', \journal\Operation::DEBIT, 80.0],
				['4487', \journal\Operation::CREDIT, 80.0],
			]);

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([60000.0, [2024 => 1441.30, 2025 => 0.0]], [$threshold['receipts'][2024], $threshold['uncounted']], $label.' : la carte');

			$thresholdFile = ManagementFileLib::computeMicroThreshold($this->close('2026'));

			$this->assertEquals([2024 => 1441.30, 2025 => 0.0], $thresholdFile['uncounted'], $label.' : le dossier');

			foreach($this->getCards($threshold) + $this->getManagementFiles($thresholdFile) as $screen => $text) {
				$this->assertEquals([1, 0], [substr_count($text, 'Le montant de 2024 est estimé. Le montant de 2025 est estimé.'), substr_count($text, 'Il comprend')], $label.', '.$screen.' : deux années estimées, sans montant');
			}

			$this->updateFinancialYear($this->financialYearByYear('2026'), ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);

		});

	}

	/**
	 * Reçue sur un autre compte de l'État que le sien, ou en une fois pour trois ans dont deux sont reportés au 487, une aide laisse une
	 * somme à vérifier : l'année est estimée, sans montant. Au 468, le même doute peut ne pas venir d'une aide, et ne se dit pas.
	 */
	public function testAGrantToCheckMakesTheYearEstimated(): void {

		$this->eachCollectedRegime(function(string $label) {

			if($this->isBook) {
				return;
			}

			$d = \journal\Operation::DEBIT;
			$c = \journal\Operation::CREDIT;

			foreach([
				'constatée au 4487, versée au 441' => ['2025', [['4487', $d, 300.0], [self::CLASS_GRANT, $c, 300.0]], '441', 300.0, 60000.0, [2026 => 0.0]],
				'trois ans versés en une fois' => ['2026', [['441', $d, 9000.0], [self::CLASS_GRANT, $c, 3000.0], ['487', $c, 6000.0]], '441', 9000.0, 63000.0, [2026 => 0.0]],
				'deux aides possibles, versement au 468' => ['2025', [['467', $d, 5170.0], [self::CLASS_GRANT, $c, 2585.0], [self::CLASS_GRANT, $c, 2585.0]], '468', 2585.0, 60000.0, []],
			] as $case => [$year, $accrual, $account, $amount, $receipts, $uncounted]) {

				$this->clean();
				$this->createReceipts([2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0]);
				$this->write($this->financialYearByYear($year), ($year === '2025') ? '2025-12-31' : '2026-02-10', $accrual, isReversable: $year === '2025');

				if($year === '2025') {
					$this->reverse('2025', '2026');
				}

				$this->write($this->financialYearByYear('2026'), '2026-03-05', [['512', $d, $amount], [$account, $c, $amount]]);

				$threshold = $this->getThreshold('2027');

				$this->assertEquals([$receipts, $uncounted], [$threshold['receipts'][2026], $threshold['uncounted']], $label.', '.$case);

			}

		});

	}

	/**
	 * 1 200,00 repris à l'ouverture de 2024, payés la même année et rendus en 2025 : 2024 dit sa part reprise, 2025 qu'elle est
	 * estimée. Une aide à vérifier en 2024 s'ajoute au même doute, qui ne se dit qu'une fois.
	 */
	public function testAnEstimatedYearIsToldOnce(): void {

		$this->eachCollectedRegime(function(string $label) {

			if($this->isBook) {
				return;
			}

			$eThirdParty = $this->createThirdParty();

			$this->createReceipts([2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0]);
			$this->carry(1200.0, $eThirdParty);
			$this->pay($this->financialYearByYear('2024'), '2024-07-10', 1200.0, $eThirdParty);
			$this->write($this->financialYearByYear('2025'), '2025-02-10', [
				['411', \journal\Operation::DEBIT, 1200.0],
				['512', \journal\Operation::CREDIT, 1200.0],
			], $eThirdParty);
			$this->write($this->financialYearByYear('2024'), '2024-03-05', [
				['512', \journal\Operation::DEBIT, 80.0],
				['4487', \journal\Operation::CREDIT, 80.0],
			]);

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([[2024 => 1200.0, 2025 => -1200.0], [2024 => 0.0]], [$threshold['carried'], $threshold['uncounted']], $label.' : les deux doutes de 2024, et la somme rendue en 2025');

			$phrase = 'Le montant de 2024 est estimé. Il comprend '.\util\TextUi::money(1200.0, precision: 0).' de ventes d\'avant 2024, qui ne sont peut-être pas toutes agricoles. Le montant de 2025 est estimé.';

			foreach($this->getCards($threshold) as $screen => $text) {
				$this->assertEquals([1, 2, 1], [substr_count($text, $phrase), substr_count($text, 'est estimé'), substr_count($text, 'Il comprend')], $label.', '.$screen);
			}

		});

	}

	/**
	 * La somme n'est dite que si elle vient d'une créance reprise et se lit à l'euro, et les années vont dans leur ordre. La création
	 * d'un exercice, qui ne montre pas ces montants, nomme les recettes.
	 */
	public function testTheAmountOfAnEstimatedYear(): void {

		$getPhrase = fn(int $year, float $amount) => 'Le montant de '.$year.' est estimé. Il comprend '.\util\TextUi::money($amount, precision: 0).' de ventes d\'avant '.$year.', qui ne sont peut-être pas toutes agricoles.';
		$getCreationPhrase = fn(int $year, float $amount) => 'Les recettes de '.$year.' sont estimées. Elles comprennent '.\util\TextUi::money($amount, precision: 0).' de ventes d\'avant '.$year.', qui ne sont peut-être pas toutes agricoles.';

		foreach([
			'rien d\'estimé' => [[], [], '', ''],
			'une aide en trop' => [[], [2025 => -300.0], 'Le montant de 2025 est estimé.', 'Les recettes de 2025 sont estimées.'],
			'moins de cinquante centimes repris' => [[2025 => 0.4], [], 'Le montant de 2025 est estimé.', 'Les recettes de 2025 sont estimées.'],
			'une créance reprise en 2026, une aide en 2024' => [[2026 => 500.0], [2024 => 100.0], 'Le montant de 2024 est estimé. '.$getPhrase(2026, 500.0), 'Les recettes de 2024 sont estimées. '.$getCreationPhrase(2026, 500.0)],
		] as $label => [$carried, $uncounted, $expected, $expectedCreation]) {

			$threshold = ['carried' => $carried, 'uncounted' => $uncounted];

			$this->assertEquals($expected, ThresholdUi::getEstimated($threshold), $label);
			$this->assertEquals($expectedCreation, ThresholdUi::getEstimated($threshold, isCreation: TRUE), $label.', à la création d\'un exercice');

		}

	}

	/**
	 * 1 200,00 repris à l'ouverture de 2024 et soldés contre le compte de l'associé ou de l'exploitant. Le premier jour, rien ne dit
	 * qu'ils ont été reçus : ils ne comptent pas, et l'année est estimée, sauf avec une vente dans l'écriture, qui les fait compter.
	 * Un autre jour, ils comptent si l'écriture ne régularise rien d'autre. Contre un compte de tiers ou d'attente, jamais.
	 */
	public function testAReceivableSettledByTheOwnerOnTheFirstDay(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			$d = \journal\Operation::DEBIT;
			$c = \journal\Operation::CREDIT;
			$eThirdParty = $this->createThirdParty();

			foreach(['455', '108'] as $owner) {

				$settlement = [[$owner, $d, 1200.0], ['411', $c, 1200.0]];

				foreach([
					'le premier jour' => ['2024-01-01', $settlement, 60000.0, [], [2024 => 0.0]],
					'le premier jour, avec une aide' => ['2024-01-01', [[$owner, $d, 1260.0], ['411', $c, 1200.0], [self::CLASS_GRANT, $c, 60.0]], 60060.0, [], [2024 => 0.0]],
					'le premier jour, avec une vente' => ['2024-01-01', [[$owner, $d, 1260.0], ['411', $c, 1200.0], ['701', $c, 60.0]], 61260.0, [2024 => 1200.0], []],
					'en juin' => ['2024-06-10', $settlement, 61200.0, [2024 => 1200.0], []],
					'en juin, avec une aide' => ['2024-06-10', [[$owner, $d, 1260.0], ['411', $c, 1200.0], [self::CLASS_GRANT, $c, 60.0]], 60060.0, [], [2024 => 0.0]],
					'le premier jour, contre un compte d\'attente' => ['2024-01-01', [['471', $d, 1200.0], ['411', $c, 1200.0]], 60000.0, [], [2024 => 0.0]],
					'le premier jour, contre un tiers' => ['2024-01-01', [['467', $d, 1200.0], ['411', $c, 1200.0]], 60000.0, [], [2024 => 0.0]],
					'en juin, contre un compte d\'attente' => ['2024-06-10', [['471', $d, 1200.0], ['411', $c, 1200.0]], 60000.0, [], [2024 => 0.0]],
					'encore due' => [NULL, [], 60000.0, [], []],
				] as $case => [$date, $lines, $receipts, $carried, $uncounted]) {

					$this->clean();
					$this->createReceipts([2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0]);
					$this->carry(1200.0, $eThirdParty);

					if($date !== NULL) {
						$this->write($this->financialYearByYear('2024'), $date, $lines, $eThirdParty);
					}

					$threshold = $this->getThreshold('2027');

					$this->assertEquals([$receipts, $carried, $uncounted], [$threshold['receipts'][2024], $threshold['carried'], $threshold['uncounted']], $label.', '.$owner.', '.$case);

				}

				$this->clean();
				$this->createReceipts([2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0]);

				$this->assertEquals([[], []], [$this->getThreshold('2027')['carried'], $this->getThreshold('2027')['uncounted']], $label.', '.$owner.', sans créance reprise');

				$this->carry(1200.0, $eThirdParty);
				$this->write($this->financialYearByYear('2024'), '2024-01-01', $settlement, $eThirdParty);

				$threshold = $this->getThreshold('2027');
				$thresholdFile = ManagementFileLib::computeMicroThreshold($this->close('2026'));

				foreach($this->getCards($threshold) + $this->getManagementFiles($thresholdFile) as $screen => $text) {
					$this->assertEquals([1, 1, 0], [substr_count($text, 'Le montant de 2024 est estimé.'), substr_count($text, 'est estimé'), substr_count($text, 'comprend ')], $label.', '.$owner.', '.$screen.' : 2024 est dite estimée, sans montant');
				}

				$this->updateFinancialYear($this->financialYearByYear('2026'), ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);

				// L'ouverture de 2026 reporte une vente de 2025, qui sort de 2025 sans entrer en 2026
				$this->clean();
				$this->createReceipts([2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0]);
				$this->sell($this->financialYearByYear('2025'), '2025-06-15', 1200.0, $hasVat, $eThirdParty);
				$this->createOperation($this->financialYearByYear('2026'), '411', $d, 1200.0, '2026-01-01', isOpening: TRUE, eThirdParty: $eThirdParty, hash: \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED));
				$this->write($this->financialYearByYear('2026'), '2026-01-01', $settlement, $eThirdParty);

				$threshold = $this->getThreshold('2027');

				$this->assertEquals([[2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0], [2026 => 0.0]], [$threshold['receipts'], $threshold['uncounted']], $label.', '.$owner.', une vente de l\'année d\'avant');

				// Le premier jour de l'exercice est en 2023, que la carte ne lit pas
				$eFinancialYearFirst = $this->financialYearByYear('2024');

				$this->clean();
				$this->createReceipts([2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0]);
				$this->carry(1200.0, $eThirdParty, date: '2023-07-01');
				$this->write($eFinancialYearFirst, '2023-07-01', $settlement, $eThirdParty);
				$this->updateFinancialYear($eFinancialYearFirst, ['startDate' => '2023-07-01']);

				$threshold = $this->getThreshold('2027');

				$this->assertEquals([[2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0], []], [$threshold['receipts'], $threshold['uncounted']], $label.', '.$owner.', soldée en 2023');

				$this->updateFinancialYear($eFinancialYearFirst, ['startDate' => '2024-01-01']);

			}

		});

	}

	/**
	 * Une vente de 1 200,00 de 2024 que rien ne dit payée ne compte pas. Celle où elle est soldée est estimée, ou celle de sa
	 * facture, sans montant, et les deux autres ne le sont pas. Une vente que le seuil ne retient pas n'y change rien.
	 */
	public function testASaleWithoutProofOfPaymentMakesItsYearEstimated(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			$d = \journal\Operation::DEBIT;
			$c = \journal\Operation::CREDIT;
			$eThirdParty = $this->createThirdParty();
			$eThirdPartyOther = $this->createThirdParty();

			$sale = $hasVat ? [['701', $c, 1000.0], ['44571', $c, 200.0]] : [['701', $c, 1200.0]];

			foreach([
				// Les débits de la facture de 2024, ce qui solde le client en 2025, les recettes de 2025 et l'année estimée
				'455 et une aide' => [NULL, [['455', $d, 1260.0], [self::CLASS_GRANT, $c, 60.0]], 60060.0, 2025],
				'108 et le report à nouveau' => [NULL, [['108', $d, 1500.0], ['129', $c, 300.0]], 60000.0, 2025],
				'455 et un stock' => [NULL, [['455', $d, 900.0], ['37', $d, 300.0]], 60000.0, 2025],
				'467' => [NULL, [['467', $d, 1200.0]], 60000.0, 2025],
				'471' => [NULL, [['471', $d, 1200.0]], 60000.0, 2025],
				'fournisseur d\'un autre nom' => [NULL, [['401', $d, 1200.0]], 60000.0, 2025],
				'part au 467' => [[['411', $d, 600.0], ['467', $d, 600.0]], [], 60000.0, 2024],
				'part au 471' => [[['411', $d, 600.0], ['471', $d, 600.0]], [], 60000.0, 2024],
				'avance jamais enregistrée' => [[['4191', $d, 600.0], ['411', $d, 600.0]], [], 60000.0, 2024],
			] as $case => [$debits, $counterparts, $receipts, $year]) {

				$this->clean();
				$this->createReceipts([2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0]);
				$this->write($this->financialYearByYear('2024'), '2024-06-15', [...$debits ?? [['411', $d, 1200.0]], ...$sale], $eThirdParty);

				if($counterparts !== []) {

					$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

					$this->createOperation($this->financialYearByYear('2025'), '411', $c, 1200.0, '2025-06-10', eThirdParty: $eThirdParty, hash: $hash);

					foreach($counterparts as [$class, $type, $amount]) {
						$this->createOperation($this->financialYearByYear('2025'), $class, $type, $amount, '2025-06-10', eThirdParty: ($class === '401') ? $eThirdPartyOther : $eThirdParty, hash: $hash);
					}

				}

				$threshold = $this->getThreshold('2027');

				$this->assertEquals([[2024 => 60000.0, 2025 => $receipts, 2026 => 60000.0], [], [$year => 0.0]], [$threshold['receipts'], $threshold['carried'], $threshold['uncounted']], $label.', '.$case);

				$thresholdFile = ManagementFileLib::computeMicroThreshold($this->close('2026'));

				foreach($this->getCards($threshold) + $this->getManagementFiles($thresholdFile) as $screen => $text) {
					$this->assertEquals([1, 1, 0], [substr_count($text, 'Le montant de '.$year.' est estimé.'), substr_count($text, 'est estimé'), substr_count($text, 'comprend ')], $label.', '.$case.', '.$screen.' : '.$year.' seule est dite estimée, sans montant');
				}

				$this->updateFinancialYear($this->financialYearByYear('2026'), ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);

			}

			// Soldée en 2025 contre un compte d'attente, puis payée : la même année, plus rien n'est à dire, et l'année d'après, 2025 garde le doute
			foreach(['2025-09-10' => [], '2026-02-10' => [2025 => 0.0]] as $datePaid => $uncounted) {

				$yearPaid = (int)substr($datePaid, 0, 4);

				$this->clean();
				$this->createReceipts([2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0]);
				$this->sell($this->financialYearByYear('2024'), '2024-06-15', 1200.0, $hasVat, $eThirdParty);
				$this->write($this->financialYearByYear('2025'), '2025-06-10', [['471', $d, 1200.0], ['411', $c, 1200.0]], $eThirdParty);
				$this->pay($this->financialYearByYear((string)$yearPaid), $datePaid, 1200.0, $eThirdParty);

				$threshold = $this->getThreshold('2027');

				$this->assertEquals([array_replace([2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0], [$yearPaid => $hasVat ? 61000.0 : 61200.0]), $uncounted], [$threshold['receipts'], $threshold['uncounted']], $label.', payée le '.$datePaid);
				$this->assertEquals(($uncounted === []) ? '' : 'Le montant de 2025 est estimé.', ThresholdUi::getEstimated($threshold), $label.', payée le '.$datePaid.' : ce que la carte en dit');

			}

			$this->clean();
			$this->createReceipts([2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0]);
			$this->sell($this->financialYearByYear('2024'), '2024-06-15', 1200.0, $hasVat, $eThirdParty, '707');
			$this->write($this->financialYearByYear('2025'), '2025-06-10', [['471', $d, 1200.0], ['411', $c, 1200.0]], $eThirdParty);

			$this->assertEquals([], $this->getThreshold('2027')['uncounted'], $label.', une vente au 707');

		});

	}

	/**
	 * Les ventes dont rien ne dit si elles sont payées rendent l'année estimée à partir de 1,00 hors taxes au total. Une aide à vérifier et une
	 * créance reprise le font seules, et une vente passée en perte ne le fait pas. À côté d'une perte, la part d'un compte courant compte aussi.
	 */
	public function testAnAmountUnderOneEuroDoesNotMakeItsYearEstimated(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			$d = \journal\Operation::DEBIT;
			$c = \journal\Operation::CREDIT;
			$eThirdParty = $this->createThirdParty();

			// Une vente de 2024, puis ce qui solde son client
			$getSale = fn(float $ht) => ['2024', '2024-06-15', [['411', $d, round($ht + ($hasVat ? 0.2 : 0.0), 2)], ['701', $c, $ht], ...($hasVat ? [['44571', $c, 0.2]] : [])]];
			$getSettlement = fn(float $ht, string $date) => [substr($date, 0, 4), $date, [['471', $d, round($ht + ($hasVat ? 0.2 : 0.0), 2)], ['411', $c, round($ht + ($hasVat ? 0.2 : 0.0), 2)]]];
			$saleLost = ['2024', '2024-06-15', [['411', $d, 1200.0], ['701', $c, 1200.0]]];

			foreach([
				'0,99' => [[$getSale(0.99), $getSettlement(0.99, '2025-06-10')], []],
				'1,00' => [[$getSale(1.0), $getSettlement(1.0, '2025-06-10')], [2025 => 0.0]],
				'deux fois 0,60 la même année' => [[$getSale(0.6), $getSale(0.6), $getSettlement(0.6, '2025-06-10'), $getSettlement(0.6, '2025-07-10')], [2025 => 0.0]],
				'0,60 deux années de suite' => [[$getSale(0.6), $getSale(0.6), $getSettlement(0.6, '2025-06-10'), $getSettlement(0.6, '2026-06-10')], []],
				'un retour plus grand que la vente retenue' => [[['2024', '2024-06-15', [['411', $d, 1200.0], ['707', $c, 2400.0], ['701', $d, 1200.0]]], ['2025', '2025-06-10', [['471', $d, 1200.0], ['411', $c, 1200.0]]]], [2025 => 0.0]],
				'0,60 et une aide à vérifier' => [[$getSale(0.6), $getSettlement(0.6, '2025-06-10'), ['2025', '2025-03-05', [['512', $d, 80.0], ['4487', $c, 80.0]]]], [2025 => 0.0]],
				'passée en perte au 654' => [[$saleLost, ['2025', '2025-06-10', [['654', $d, 1200.0], ['411', $c, 1200.0]]]], []],
				'passée en perte au 671' => [[$saleLost, ['2025', '2025-06-10', [['671', $d, 1200.0], ['411', $c, 1200.0]]]], []],
				'passée en perte à côté du 455' => [[$saleLost, ['2025', '2025-06-10', [['654', $d, 200.0], ['455', $d, 1000.0], ['411', $c, 1200.0]]]], [2025 => 0.0]],
			] as $case => [$entries, $uncounted]) {

				$receipts = ($case === 'passée en perte à côté du 455') ? 61000.0 : 60000.0;

				$this->clean();
				$this->createReceipts([2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0]);

				foreach($entries as [$year, $date, $lines]) {
					$this->write($this->financialYearByYear($year), $date, $lines, $eThirdParty);
				}

				$threshold = $this->getThreshold('2027');

				$this->assertEquals([[2024 => 60000.0, 2025 => $receipts, 2026 => 60000.0], [], $uncounted], [$threshold['receipts'], $threshold['carried'], $threshold['uncounted']], $label.', '.$case);

			}

			$this->clean();
			$this->createReceipts([2024 => 60000.0, 2025 => 60000.0, 2026 => 60000.0]);
			$this->carry(0.6, $eThirdParty);
			$this->write($this->financialYearByYear('2024'), '2024-06-10', [['455', $d, 0.6], ['411', $c, 0.6]], $eThirdParty);

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([[2024 => 0.6], []], [$threshold['carried'], $threshold['uncounted']], $label.', une créance reprise de 0,60, payée');

		});

	}

	/**
	 * Une vente de 120,00 de 2026, ou constatée en 2025, passée en perte au 31/12/2026 et payée en 2027 au 758 : elle compte une fois, en 2027, et
	 * aucune année n'est estimée. Sans paiement, ou provisionnée, elle ne compte pas. Perdue, elle ne dit plus que des paiements manquent.
	 */
	public function testASaleLostAtTheClosingCountsWhenItIsPaid(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			$d = \journal\Operation::DEBIT;
			$c = \journal\Operation::CREDIT;
			$write = \journal\JournalSetting::HASH_LETTER_WRITE;
			$accrual = \journal\JournalSetting::HASH_LETTER_ACCRUAL;
			$eThirdParty = $this->createThirdParty();

			$ht = $hasVat ? 113.74 : 120.0;
			$getVat = fn(string $class, string $type) => $hasVat ? [[$class, $type, 6.26]] : [];

			$sale = [['411', $d, 120.0], ['701', $c, $ht], ...$getVat('44588', $c)];
			$loss = [['654', $d, $ht], ...$getVat('44588', $d), ['411', $c, 120.0]];
			$payment = ['2027-03-10', $write, [['512', $d, 120.0], ['758', $c, $ht], ...$getVat('44571', $c)]];

			foreach([\financialYear\FinancialYear::CASH, \financialYear\FinancialYear::ACCRUAL] as $accountingType) {

				foreach(['2025', '2026', '2027'] as $year) {
					$this->applyRegime($this->financialYearByYear($year), \financialYear\FinancialYear::ACCOUNTING, $hasVat, $accountingType);
				}

				foreach([
					'constatée et perdue à la clôture' => [['2026-12-31', $accrual, [...$sale, ...$loss]]],
					'perdue à la main' => [['2026-06-10', $write, $sale], ['2026-12-31', $write, $loss]],
					'constatée à la clôture d\'avant' => [['2025-12-31', $accrual, $sale], ['2026-12-31', $accrual, $loss]],
				] as $case => $entries) {

					foreach(['pas payée' => [[], 60000.0], 'payée au 758' => [[$payment], round(60000.0 + $ht, 2)]] as $paid => [$payments, $receipts]) {

						$this->clean();
						$this->createReceipts([2025 => 60000.0, 2026 => 60000.0, 2027 => 60000.0]);

						foreach([...$entries, ...$payments] as [$date, $letter, $lines]) {
							$this->write($this->financialYearByYear(substr($date, 0, 4)), $date, $lines, $eThirdParty, $letter);
						}

						$reading = $this->read([2025, 2026, 2027]);

						$this->assertEquals([[2025 => 60000.0, 2026 => 60000.0, 2027 => $receipts], [], []], [$this->getReceipts($reading), ThresholdLib::getMicroBaUncounted($reading), $reading['yearsUnpaid']], $label.', '.$accountingType.', '.$case.', '.$paid);

					}

				}

				// Provisionnée, elle reste due
				$this->clean();
				$this->createReceipts([2025 => 60000.0, 2026 => 60000.0, 2027 => 60000.0]);
				$this->write($this->financialYearByYear('2026'), '2026-06-10', $sale, $eThirdParty);
				$this->write($this->financialYearByYear('2026'), '2026-12-31', [['6817', $d, $ht], ['491', $c, $ht]], $eThirdParty);

				$reading = $this->read([2025, 2026, 2027]);

				$this->assertEquals([[2025 => 60000.0, 2026 => 60000.0, 2027 => 60000.0], []], [$this->getReceipts($reading), ThresholdLib::getMicroBaUncounted($reading)], $label.', '.$accountingType.', provisionnée');

				// Sans autre vente que de l'achat-revente, 2026 manque tant que la vente est due, et compte pour zéro une fois la vente perdue
				foreach([FALSE => [2026], TRUE => []] as $isLost => $yearsUnpaid) {

					$this->clean();
					$this->createReceipts([2025 => 60000.0]);
					$this->write($this->financialYearByYear('2026'), '2026-06-20', [['512', $d, 20000.0], ['707', $c, 20000.0]]);
					$this->write($this->financialYearByYear('2026'), '2026-12-31', $isLost ? [...$sale, ...$loss] : $sale, $eThirdParty, $accrual);

					$this->assertEquals($yearsUnpaid, $this->read([2025, 2026])['yearsUnpaid'], $label.', '.$accountingType.($isLost ? ', perdue' : ', encore due').' : les années qui manquent');

				}

			}

		});

	}

	/** Une aide à vérifier rend une année estimée, sauf si aucune vente n'y est payée : elle manque, et n'a pas de montant à nuancer. */
	public function testAMissingYearIsNotEstimated(): void {

		$this->eachCollectedRegime(function(string $label) {

			if($this->isBook) {
				return;
			}

			$this->createReceipts([2024 => 60000.0, 2026 => 60000.0]);
			$this->write($this->financialYearByYear('2025'), '2025-03-05', [
				['512', \journal\Operation::DEBIT, 80.0],
				['4487', \journal\Operation::CREDIT, 80.0],
			]);

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([[2025], []], [$threshold['unpaid'], $threshold['uncounted']], $label.' : sans vente payée');
			$this->assertEquals('', ThresholdUi::getEstimated($threshold), $label.' : sans vente payée, rien à dire');

			$this->createReceipts([2025 => 60000.0]);

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([[], [2025 => 0.0]], [$threshold['unpaid'], $threshold['uncounted']], $label.' : avec une vente payée');
			$this->assertEquals('Le montant de 2025 est estimé.', ThresholdUi::getEstimated($threshold), $label.' : avec une vente payée, estimée sans montant');

		});

	}

	/**
	 * 1 200,00 repris à l'ouverture de 2024 et autant de ventes que le seuil ne retient pas, au même compte sans nom : la moitié
	 * des 600,00 payés en 2025 est à la créance reprise, et compte pour elle seule.
	 */
	public function testACarriedReceivableKeepsItsOwnAccount(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			foreach(['707', '7041', '7083', self::CLASS_ANCILLARY] as $class) {

				if($class === self::CLASS_ANCILLARY) {

					$this->setAncillaryActivity(TRUE);

					// À rebours : un compte créé se recopie sur les exercices suivants qui ne l'ont pas encore
					foreach(['2027', '2026', '2025', '2024'] as $year) {
						$this->createAccount($class, $this->financialYearByYear($year), \financialYear\Income::COMMERCIAL_SALES);
					}

				}

				foreach($hasVat ? [TRUE, FALSE] : [FALSE] as $hasOpenedVat) {

					$this->clean();
					$this->createReceipts([2025 => 60000.0, 2026 => 60000.0]);
					$this->carry(1200.0, new \thirdParty\ThirdParty(), $hasOpenedVat);
					$this->sell($this->financialYearByYear('2024'), '2024-03-10', 1200.0, $hasVat, new \thirdParty\ThirdParty(), $class);
					$this->pay($this->financialYearByYear('2025'), '2025-02-10', 600.0, new \thirdParty\ThirdParty());

					$amount = $hasVat ? 250.0 : 300.0;
					$threshold = $this->getThreshold('2027');

					$this->assertEquals([60000.0 + $amount, [2025 => $amount]], [$threshold['receipts'][2025], $threshold['carried']], $label.', mêlée au '.$class.($hasOpenedVat ? ', avec sa TVA' : ''));

				}

			}

			$this->setAncillaryActivity(FALSE);

		});

	}

	/**
	 * Une créance reprise puis payée ne dit pas que les ventes agricoles payées sont enregistrées : 2024 manque si l'une d'elles
	 * attend son paiement, ou si le reste de la créance l'attend l'année de l'ouverture. Sinon l'année se lit pour la somme.
	 */
	public function testAYearOfCarriedReceivablesOnly(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			foreach([
				// Le cas, la créance reprise, ce qui est payé en 2024, la vente agricole due, la vente au comptant, les recettes
				['rien d\'autre n\'est dû', 1200.0, 1200.0, 0.0, 0.0, 1200.0],
				['140 000 de ventes dues', 1200.0, 1200.0, 140000.0, 0.0, NULL],
				['140 000 repris, dont 1 200 payés', 140000.0, 1200.0, 0.0, 0.0, NULL],
				['140 000 dus, et une vente au comptant', 1200.0, 1200.0, 140000.0, 600.0, $hasVat ? 1700.0 : 1800.0],
			] as [$case, $opened, $paid, $due, $sold, $receipts]) {

				$this->clean();
				$this->createReceipts([2025 => 60000.0, 2026 => 60000.0]);

				$eThirdParty = $this->createThirdParty();

				$this->carry($opened, $eThirdParty);
				$this->pay($this->financialYearByYear('2024'), '2024-07-10', $paid, $eThirdParty);

				if($due > 0.0) {
					$this->sell($this->financialYearByYear('2024'), '2024-06-20', $due, $hasVat, $this->createThirdParty());
				}

				if($sold > 0.0) {
					$this->sellInCash($this->financialYearByYear('2024'), '2024-06-10', $sold, $hasVat);
				}

				$threshold = $this->getThreshold('2027');
				$isRead = ($receipts !== NULL);

				$this->assertEquals([$isRead ? [] : [2024], $receipts, $isRead ? [2024 => 1200.0] : []], [$threshold['unpaid'], $threshold['receipts'][2024], $threshold['carried']], $label.', '.$case);
				$this->assertEquals($isRead ? [] : [2024], $threshold['unpaidOutside'], $label.', '.$case.' : l\'écran ne dit pas qu\'aucune vente n\'est payée');

				if($isRead === FALSE) {

					$this->enter(2024, 0.0);

					$threshold = $this->getThreshold('2027');

					$this->assertEquals([[], [2024], 0.0], [$threshold['unpaid'], $threshold['entered'], $threshold['receipts'][2024]], $label.', '.$case.' : saisie à zéro, 2024 se lit');

					\financialYear\Income::model()->whereYear(2024)->delete();

				}

			}

			// Le reste d'une créance reprise n'attend plus rien de l'année d'après l'ouverture
			$this->clean();
			$this->createReceipts([2024 => 60000.0, 2026 => 60000.0]);

			$eThirdParty = $this->createThirdParty();

			$this->carry(140000.0, $eThirdParty);
			$this->pay($this->financialYearByYear('2025'), '2025-07-10', 1200.0, $eThirdParty);

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([[], 1200.0], [$threshold['unpaid'], $threshold['receipts'][2025]], $label.', l\'année d\'après l\'ouverture');

		});

	}

	/**
	 * 1 200,00 repris avec leur TVA, payés en trois fois en 2024 : 333,33 trois fois, à un centime près, et rien d'autre n'est payé.
	 * 140 000,00 de ventes sont dues, 2024 manque.
	 */
	public function testACarriedReceivablePaidInThreeTimes(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			$eThirdParty = $this->createThirdParty();

			$this->createReceipts([2025 => 60000.0, 2026 => 60000.0]);
			$this->carry(1200.0, $eThirdParty, $hasVat);
			$this->sell($this->financialYearByYear('2024'), '2024-06-20', 140000.0, $hasVat, $this->createThirdParty());

			foreach(['2024-07-10', '2024-08-10', '2024-09-10'] as $date) {
				$this->pay($this->financialYearByYear('2024'), $date, 400.0, $eThirdParty);
			}

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([[2024], NULL, []], [$threshold['unpaid'], $threshold['receipts'][2024], $threshold['carried']], $label);

		});

	}

	/** La même créance, dont 200,00 sont payés en deux fois en 2024 : son reste n'attend plus rien de 2025, qui se lit pour zéro. */
	public function testTheRestOfACarriedReceivablePaidTwice(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			$eThirdParty = $this->createThirdParty();

			$this->createReceipts([2024 => 60000.0, 2026 => 60000.0]);
			$this->carry(1200.0, $eThirdParty, $hasVat);

			foreach(['2024-07-10', '2024-08-10'] as $date) {
				$this->pay($this->financialYearByYear('2024'), $date, 100.0, $eThirdParty);
			}

			$this->sellInCash($this->financialYearByYear('2025'), '2025-06-20', 20000.0, $hasVat, '707');

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([[], 0.0], [$threshold['unpaid'], $threshold['receipts'][2025]], $label);

		});

	}

	/**
	 * 1 200,00 dus sans nom depuis juin 2024, et des ventes du 707 seules payées en 2026. Ni une vente sans nom de 2027, ni une
	 * vente sans nom de 2026 au 707 ne rendent récente celle de 2024 : 2026 se lit pour zéro.
	 */
	public function testAnOldUnnamedSaleStaysOld(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			foreach([
				'seule' => NULL,
				'avec une vente de 2027' => ['2027-03-10', '701'],
				'avec une vente de 2026 au 707' => ['2026-03-10', '707'],
			] as $case => $sale) {

				$this->clean();
				$this->createReceipts([2024 => 60000.0, 2025 => 60000.0]);
				$this->sell($this->financialYearByYear('2024'), '2024-06-15', 1200.0, $hasVat, new \thirdParty\ThirdParty());
				$this->sellInCash($this->financialYearByYear('2026'), '2026-06-20', 20000.0, $hasVat, '707');

				if($sale !== NULL) {
					$this->sell($this->financialYearByYear(substr($sale[0], 0, 4)), $sale[0], 1200.0, $hasVat, new \thirdParty\ThirdParty(), $sale[1]);
				}

				$threshold = $this->getThreshold('2027');

				$this->assertEquals([[], 0.0], [$threshold['unpaid'], $threshold['receipts'][2026]], $label.', '.$case);

			}

		});

	}

	/** Une masse de créances sans nom garde une vente récente à côté d'une plus ancienne : 2026 manque. */
	public function testARecentSaleAmongOlderUnnamedOnes(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			$this->createReceipts([2024 => 60000.0, 2025 => 60000.0]);
			$this->sell($this->financialYearByYear('2024'), '2024-06-15', 1200.0, $hasVat, new \thirdParty\ThirdParty());
			$this->sell($this->financialYearByYear('2025'), '2025-11-15', 1200.0, $hasVat, new \thirdParty\ThirdParty());
			$this->write($this->financialYearByYear('2026'), '2026-06-20', [
				['512', \journal\Operation::DEBIT, 20000.0],
				['707', \journal\Operation::CREDIT, 20000.0],
			]);

			$this->assertEquals([2026], $this->getThreshold('2027')['unpaid'], $label);

		});

	}

	/**
	 * Une dépense refacturée sans nom prend le compte de la vente sans nom qu'elle rejoint, et garde son année : de 2026, elle dit que
	 * des paiements de 2026 manquent peut-être.
	 */
	public function testARecentSaleOfUnknownVatAmongUnnamedOnes(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			foreach(['2024-09-10' => [], '2026-03-10' => [2026]] as $date => $unpaid) {

				$this->clean();
				$this->createReceipts([2024 => 60000.0, 2025 => 60000.0]);
				$this->sell($this->financialYearByYear('2024'), '2024-06-15', 1200.0, $hasVat, new \thirdParty\ThirdParty());
				$this->write($this->financialYearByYear(substr($date, 0, 4)), $date, [
					['411', \journal\Operation::DEBIT, 300.0],
					['606', \journal\Operation::CREDIT, 300.0],
				]);
				$this->sellInCash($this->financialYearByYear('2026'), '2026-06-20', 20000.0, $hasVat, '707');

				$this->assertEquals($unpaid, $this->getThreshold('2027')['unpaid'], $label.', refacturée le '.$date);

			}

		});

	}

	/**
	 * Premier exercice ouvert le 1er juillet 2024 : au dossier, 2024 manque et n'a pas de montant à dire estimé. La moyenne
	 * d'une exploitation créée en 2024 compte les 1 200,00 repris, et le dit : (1 200 + 60 000 + 60 000) / 3 = 40 400.
	 */
	public function testTheManagementFileHasNoCarriedPartOfAMissingYear(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			if($this->isBook) {
				return;
			}

			$this->updateFinancialYear($this->financialYearByYear('2024'), ['startDate' => '2024-07-01']);

			$eThirdParty = $this->createThirdParty();

			$this->createReceipts([2025 => 60000.0, 2026 => 60000.0]);
			$this->carry(1200.0, $eThirdParty, date: '2024-07-01');
			$this->pay($this->financialYearByYear('2024'), '2024-10-10', 1200.0, $eThirdParty);

			foreach(['2024', '2025'] as $year) {
				$this->close($year);
			}

			$threshold = ManagementFileLib::computeMicroThreshold($this->close('2026'));

			$this->assertEquals([[2024], NULL, []], [$threshold['missing'], $threshold['receipts'][2024], $threshold['carried']], $label);
			$this->assertEquals(['yearFirst' => 2024, 'average' => 40400.0, 'carried' => [2024 => 1200.0], 'uncounted' => []], $threshold['conditional'], $label.' : la moyenne conditionnelle');

			// La moyenne ne contient qu'un tiers des 1 200 repris : elle est dite estimée, sans leur montant
			foreach($this->getManagementFiles($threshold) as $screen => $text) {
				$this->assertEquals([1, 0, 0], [substr_count($text, 'la moyenne est de '.\util\TextUi::money(40400.0, precision: 0).'. La moyenne est estimée.'), substr_count($text, 'Le montant de'), substr_count($text, 'comprend ')], $label.', '.$screen.' : la moyenne est dite estimée, pas 2024');
			}

			$threshold['conditional']['carried'] = [2024 => -600.0];

			foreach($this->getManagementFiles($threshold) as $screen => $text) {
				$this->assertEquals([1, 0], [substr_count($text, 'La moyenne est estimée.'), substr_count($text, 'comprend ')], $label.', '.$screen.' : une somme rendue rend la moyenne estimée');
			}

			// Payée pour moitié en 2025, dont le montant est sur la page : 2025 y est dite estimée, et la moyenne pour 2024 seule
			$this->clean();
			$this->createReceipts([2025 => 60000.0, 2026 => 60000.0]);
			$this->sellInCash($this->financialYearByYear('2024'), '2024-08-10', 600.0, $hasVat);
			$this->carry(1200.0, $eThirdParty, date: '2024-07-01');
			$this->pay($this->financialYearByYear('2024'), '2024-10-10', 600.0, $eThirdParty);
			$this->pay($this->financialYearByYear('2025'), '2025-02-10', 600.0, $eThirdParty);
			$this->forget();

			$threshold = ManagementFileLib::computeMicroThreshold($this->financialYearByYear('2026'));

			$this->assertEquals([[2025 => 600.0], [2024 => 600.0, 2025 => 600.0]], [$threshold['carried'], $threshold['conditional']['carried']], $label.' : une moitié chaque année');

			foreach($this->getManagementFiles($threshold) as $screen => $text) {
				$this->assertEquals([1, 1, 1, 1], [substr_count($text, 'Le montant de 2025 est estimé. Il comprend '.\util\TextUi::money(600.0, precision: 0).' de ventes d\'avant 2025, '), substr_count($text, 'Le montant de'), substr_count($text, 'La moyenne est estimée.'), substr_count($text, 'comprend ')], $label.', '.$screen.' : chaque année une fois');
			}

			// Payée en 2025 seulement : 2025 est dite estimée, et la moyenne ne le redit pas
			$this->clean();
			$this->createReceipts([2025 => 60000.0, 2026 => 60000.0]);
			$this->sellInCash($this->financialYearByYear('2024'), '2024-08-10', 600.0, $hasVat);
			$this->carry(1200.0, $eThirdParty, date: '2024-07-01');
			$this->pay($this->financialYearByYear('2025'), '2025-02-10', 1200.0, $eThirdParty);
			$this->forget();

			$threshold = ManagementFileLib::computeMicroThreshold($this->financialYearByYear('2026'));

			$this->assertEquals([[2025 => 1200.0], [2025 => 1200.0]], [$threshold['carried'], $threshold['conditional']['carried']], $label.' : payée en 2025');

			foreach($this->getManagementFiles($threshold) as $screen => $text) {
				$this->assertEquals([1, 0], [substr_count($text, 'Le montant de 2025 est estimé.'), substr_count($text, 'La moyenne est estimée')], $label.', '.$screen.' : payée en 2025, la moyenne ne le redit pas');
			}

			// Soldée par l'associé le premier jour du premier exercice, qui n'a pas de montant sur la page
			$this->clean();
			$this->createReceipts([2025 => 60000.0, 2026 => 60000.0]);
			$this->sellInCash($this->financialYearByYear('2024'), '2024-08-10', 600.0, $hasVat);
			$this->carry(1200.0, $eThirdParty, date: '2024-07-01');
			$this->write($this->financialYearByYear('2024'), '2024-07-01', [
				['455', \journal\Operation::DEBIT, 1200.0],
				['411', \journal\Operation::CREDIT, 1200.0],
			], $eThirdParty);
			$this->forget();

			$threshold = ManagementFileLib::computeMicroThreshold($this->financialYearByYear('2026'));

			$this->assertEquals([[], [], [2024 => 0.0]], [$threshold['uncounted'], $threshold['conditional']['carried'], $threshold['conditional']['uncounted']], $label.' : soldée par l\'associé le premier jour');

			foreach($this->getManagementFiles($threshold) as $screen => $text) {
				$this->assertEquals([1, 0], [substr_count($text, 'La moyenne est estimée.'), substr_count($text, 'Le montant de')], $label.', '.$screen.' : soldée par l\'associé le premier jour');
			}

			// Sans créance reprise, rien n'est dit estimé
			$this->clean();
			$this->createReceipts([2025 => 60000.0, 2026 => 60000.0]);
			$this->sellInCash($this->financialYearByYear('2024'), '2024-08-10', 600.0, $hasVat);
			$this->forget();

			$threshold = ManagementFileLib::computeMicroThreshold($this->financialYearByYear('2026'));

			$this->assertEquals([2024, []], [$threshold['conditional']['yearFirst'], $threshold['conditional']['carried']], $label.' : rien de repris');

			foreach($this->getManagementFiles($threshold) as $screen => $text) {
				$this->assertEquals([1, 0], [substr_count($text, 'la moyenne est de '), substr_count($text, 'estimé')], $label.', '.$screen.' : la moyenne se dit seule');
			}

			// Une aide à vérifier en 2025, dont le montant est sur la page, puis une autre en 2024, qui n'en a pas
			foreach(['2025' => 0, '2024' => 1] as $year => $isAverageEstimated) {

				$this->write($this->financialYearByYear((string)$year), $year.'-10-05', [
					['512', \journal\Operation::DEBIT, 80.0],
					['4487', \journal\Operation::CREDIT, 80.0],
				]);
				$this->forget();

				$threshold = ManagementFileLib::computeMicroThreshold($this->financialYearByYear('2026'));

				$this->assertEquals([[2025 => 0.0], $isAverageEstimated === 1], [$threshold['uncounted'], array_key_exists(2024, $threshold['conditional']['uncounted'])], $label.', '.$year.' : une aide à vérifier');

				foreach($this->getManagementFiles($threshold) as $screen => $text) {
					$this->assertEquals([1, 1, $isAverageEstimated, 0], [substr_count($text, 'Le montant de 2025 est estimé.'), substr_count($text, 'Le montant de'), substr_count($text, 'La moyenne est estimée.'), substr_count($text, 'comprend ')], $label.', '.$screen.', '.$year.' : la moyenne n\'est dite estimée que pour 2024, sans montant');
				}

			}

			foreach(['2024', '2025', '2026'] as $year) {
				$this->updateFinancialYear($this->financialYearByYear($year), ['status' => \financialYear\FinancialYear::OPEN, 'closeDate' => NULL]);
			}

			$this->updateFinancialYear($this->financialYearByYear('2024'), ['startDate' => '2024-01-01']);

		});

	}

	/** Une année qui n'a que des aides manque, puis se lit à sa saisie, qui les comprend (BOI-BA-REG-10-20-10 § 260). */
	public function testAYearOfAidsOnlyIsReadOnceEntered(): void {

		$this->eachCollectedRegime(function(string $label) {

			$this->createReceipts([2024 => 60000.0, 2026 => 60000.0]);
			$this->write($this->financialYearByYear('2025'), '2025-06-20', [
				['512', \journal\Operation::DEBIT, 4000.0],
				[self::CLASS_GRANT, \journal\Operation::CREDIT, 4000.0],
			]);

			$this->assertEquals([2025], $this->getThreshold('2027')['unpaid'], $label.' : elle manque');

			$this->enter(2025, 4000.0);

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([[], [2025], 4000.0, 41333.33], [$threshold['unpaid'], $threshold['entered'], $threshold['receipts'][2025], $threshold['lines'][0]['amount']], $label.' : 124 000 sur trois ans, l\'aide comptée une fois');

			\financialYear\Income::model()->whereYear(2025)->delete();

		});

	}

	/**
	 * Deux années sans exercice, dont une pas finie : la carte invite à saisir celle qui l'est, et dit l'autre à part.
	 */
	public function testAnUnfinishedYearKeepsTheInvitationOfTheOthers(): void {

		$threshold = ['missing' => [2024, 2026], 'writable' => [2024], 'unpaid' => [], 'unpaidOutside' => [], 'partial' => [], 'unranged' => [], 'conditional' => NULL, 'type' => ThresholdLib::MICRO_BA];

		$getMissing = new \ReflectionMethod(ThresholdUi::class, 'getMissing');
		$h = $getMissing->invoke(new ThresholdUi(isCashReceipts: FALSE), $threshold, TRUE, TRUE);

		$this->assertEquals([
			'Il manque un exercice en 2024 pour calculer la moyenne. Saisissez les recettes de cette année pour la calculer.',
			'Il manque un exercice en 2026 pour calculer la moyenne.',
		], array_values(array_filter(explode("\n", strip_tags(str_replace('</p>', "\n", $h))))), 'une phrase par cas');

	}

	/** Une saisie d'une année que ses ventes payées suffisent à lire reste remplacée par l'exercice. */
	public function testPaidYearReplacesItsEntry(): void {

		$this->eachCollectedRegime(function(string $label) {

			$this->createReceipts([2024 => 60000.0, 2025 => 30000.0, 2026 => 60000.0]);
			$this->enter(2025, 90000.0);

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([[], [2025]], [$threshold['entered'], array_keys($threshold['replaced'])], $label.' : l\'exercice fait foi');
			$this->assertEquals(50000.0, $threshold['lines'][0]['amount'], $label.' : 150 000 sur trois ans');

			\financialYear\Income::model()->whereYear(2025)->delete();

		});

	}

	/** L'année en cours ne se saisit pas encore : la carte n'ouvre la saisie que des années finies, à qui en a le droit. */
	public function testOnlyAFinishedYearIsOffered(): void {

		$this->eachCollectedRegime(function(string $label) {

			$this->createReceipts([2024 => 60000.0]);

			$this->setClock('2026-12-15 10:00:00');

			$threshold = $this->getThreshold('2027');

			$this->assertEquals([[2025, 2026], [2025]], [$threshold['unpaid'], $threshold['writable']], $label.' : 2026 n\'est pas finie');

			foreach([[TRUE, TRUE], [FALSE, FALSE]] as [$canWriteIncome, $isOffered]) {

				$h = new ThresholdUi(isCashReceipts: FALSE)->getList([ThresholdLib::MICRO_BA => $threshold], $canWriteIncome);

				$this->assertEquals([$isOffered, FALSE], [
					str_contains($h, '"'.\financialYear\IncomeUi::url(2025).'"'),
					str_contains($h, '"'.\financialYear\IncomeUi::url(2026).'"'),
				], $label.($canWriteIncome ? ' : la saisie de 2025 seule' : ' : aucune saisie sans le droit'));

			}

			$this->setClock('2027-01-01 10:00:00');

			$this->assertEquals([2025, 2026], $this->getThreshold('2027')['writable'], $label.' : 2026 peut se saisir dès le 1er janvier');

			$this->setClock('2027-11-15 10:00:00');

		});

	}

	/**
	 * L'année en cours ne se saisit pas encore : la carte demande ses paiements, et annonce la saisie du total des recettes, ou des
	 * ventes agricoles et des aides quand cette année a d'autres ventes payées. Celles d'une autre année n'y changent rien.
	 */
	public function testTheYearInProgressAsksForItsPayments(): void {

		$total = 'Enregistrez les paiements reçus en 2026. À partir du 1er janvier 2027, vous pourrez aussi saisir ici le total de vos recettes de 2026, même s\'il est de '.\util\TextUi::money(0.0, precision: 0).'.';
		$agricultural = 'Enregistrez les paiements reçus en 2026. À partir du 1er janvier 2027, vous pourrez aussi saisir ici les ventes agricoles et les aides payées en 2026, même si vous n\'en avez encaissé aucune.';

		$this->eachCollectedRegime(function(string $label, bool $hasVat) use ($total, $agricultural) {

			$this->setClock('2026-12-15 10:00:00');

			$sellOthers = function(string $year) use ($hasVat) {
				$this->sell($this->financialYearByYear($year), $year.'-06-15', 1200.0, $hasVat, $this->createThirdParty());
				$this->write($this->financialYearByYear($year), $year.'-06-20', [
					['512', \journal\Operation::DEBIT, 20000.0],
					['707', \journal\Operation::CREDIT, 20000.0],
				]);
			};

			$assertPhrases = function(array $threshold, array $unpaid, array $unpaidOutside, array $expected, string $case) use ($label, $total, $agricultural) {

				$this->assertEquals([$unpaid, $unpaidOutside], [$threshold['unpaid'], $threshold['unpaidOutside']], $label.', '.$case.' : les années qui manquent');

				foreach($this->getCards($threshold) as $screen => $text) {
					$this->assertEquals([...$expected, 1], [substr_count($text, $total), substr_count($text, $agricultural), substr_count($text, 'À partir du 1er janvier')], $label.', '.$case.', '.$screen);
				}

			};

			$this->createReceipts([2024 => 60000.0, 2025 => 60000.0]);

			$threshold = $this->getThreshold('2027');

			$assertPhrases($threshold, [2026], [], [1, 0], 'aucune vente payée');

			$this->setAncillaryActivity(TRUE);

			$assertPhrases($threshold, [2026], [], [0, 1], 'aucune vente payée, avec une activité annexe');

			$this->setAncillaryActivity(FALSE);

			$sellOthers('2026');

			$assertPhrases($this->getThreshold('2027'), [2026], [2026], [0, 1], 'des ventes du 707 payées en 2026');

			$this->clean();
			$this->createReceipts([2024 => 60000.0]);
			$sellOthers('2025');

			$assertPhrases($this->getThreshold('2027'), [2025, 2026], [2025], [1, 0], 'des ventes du 707 payées en 2025 seulement');

			$this->setClock('2027-11-15 10:00:00');

		});

	}

	/** Le compte rangé en annexe après la vente : son paiement n'est pas une recette agricole. */
	public function testAncillarySaleStaysOut(): void {

		$this->eachCollectedRegime(function(string $label, bool $hasVat) {

			$this->setAncillaryActivity(TRUE);

			// À rebours : un compte créé se recopie sur les exercices suivants qui ne l'ont pas encore
			foreach(['2027', '2026'] as $year) {
				$this->createAccount(self::CLASS_ANCILLARY, $this->financialYearByYear($year), \financialYear\Income::COMMERCIAL_SALES);
			}

			$eThirdParty = $this->createThirdParty();

			$this->sell($this->financialYearByYear('2026'), '2026-12-15', 120.0, $hasVat, $eThirdParty, self::CLASS_ANCILLARY);
			$this->pay($this->financialYearByYear('2027'), '2027-01-10', 120.0, $eThirdParty, self::CLASS_ANCILLARY);

			$reading = $this->read([2026, 2027]);

			$this->assertEquals([2026 => 0.0, 2027 => 0.0], $this->getReceipts($reading), $label.' : ni à la vente ni au paiement');
			$this->assertEquals($hasVat ? 100.0 : 120.0, $reading['years'][$this->isBook ? 2027 : 2026]['ancillary'], $label.' : la vente reste à l\'activité annexe, à la date de son écriture');

			$this->setAncillaryActivity(FALSE);

		});

	}

	/** @param int[] $years */
	private function read(array $years): array {

		$this->forget();

		$cFinancialYearByYear = [];
		$cFinancialYear = new \Collection();

		foreach($years as $year) {
			$cFinancialYearByYear[$year] = \journal\IncomeBookLib::getFinancialYears($year);
			$cFinancialYear->mergeCollection($cFinancialYearByYear[$year]);
		}

		return ThresholdLib::getMicroBaReceipts($cFinancialYearByYear, \journal\IncomeBookLib::getCategoriesByClass($cFinancialYear));

	}

	private function getReceipts(array $reading): array {
		return array_map(fn(array $year) => $year['receipts'], $reading['years']);
	}

	/** Les recettes agricoles que lit le seuil du réel normal. */
	private function getAcquired(string $year): float {

		$eFinancialYear = $this->financialYearByYear($year);

		return ThresholdLib::getIncomeByFinancialYear(new \Collection([$eFinancialYear['id'] => $eFinancialYear]))[$eFinancialYear['id']][\financialYear\Income::AGRICULTURAL];

	}

	private function getThreshold(string $year): array {

		$this->forget();

		return ThresholdLib::getMicroBa($this->eStructure, $this->financialYearByYear($year))[ThresholdLib::MICRO_BA];

	}

	/** Le texte de la carte de la synthèse et celui du panneau des seuils. */
	private function getCards(array $threshold): array {

		$thresholds = [ThresholdLib::MICRO_BA => $threshold];
		$ui = new ThresholdUi(isCashReceipts: $this->isBook);

		return [
			'la carte' => strip_tags($ui->getList($thresholds, TRUE)),
			'le panneau' => strip_tags($ui->getPanel($threshold['eFinancialYear'], $thresholds, TRUE, FALSE)->body),
		];

	}

	/** Le texte de la page du seuil du dossier de gestion, à l'écran et au PDF. */
	private function getManagementFiles(array $threshold): array {

		return [
			'le dossier' => strip_tags(new ThresholdUi($this->isBook)->getManagementFile($threshold)),
			'le PDF' => strip_tags(new ThresholdUi($this->isBook, isPdf: TRUE)->getManagementFile($threshold)),
		];

	}

	private function createReceipts(array $receipts): void {

		foreach($receipts as $year => $amount) {
			$this->createOperation($this->financialYearByYear((string)$year), self::CLASS_AGRICULTURAL, \journal\Operation::CREDIT, $amount, $year.'-06-01');
		}

	}

	/** Un groupe d'écritures d'une même date, sous une seule empreinte : une ligne par compte, sens et montant. */
	private function write(\financialYear\FinancialYear $eFinancialYear, string $date, array $lines, \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty(), string $letter = \journal\JournalSetting::HASH_LETTER_WRITE, bool $isReversable = FALSE): void {

		$hash = \journal\OperationLib::generateHash($letter);

		foreach($lines as [$class, $type, $amount]) {
			$this->createOperation($eFinancialYear, $class, $type, $amount, $date, eThirdParty: $eThirdParty, hash: $hash);
		}

		if($isReversable) {
			// Sans build() : `createOperation()` écrit au journal des opérations diverses, et le cas en veut un extournable
			\journal\Operation::model()->whereHash($hash)->update(['journalCode' => \journal\JournalCodeLib::askReversable()]);
		}

	}

	/** Une créance de client que reprend l'ouverture de 2024, premier exercice tenu ici, avec ou sans sa TVA en attente. */
	private function carry(float $amount, \thirdParty\ThirdParty $eThirdParty, bool $hasOpenedVat = FALSE, string $date = '2024-01-01'): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED);

		$this->createOperation($this->financialYearByYear('2024'), '411', \journal\Operation::DEBIT, $amount, $date, isOpening: TRUE, eThirdParty: $eThirdParty, hash: $hash);

		if($hasOpenedVat) {
			$this->createOperation($this->financialYearByYear('2024'), '44588', \journal\Operation::CREDIT, round($amount / 6, 2), $date, isOpening: TRUE, hash: $hash);
		}

	}

	private function sell(\financialYear\FinancialYear $eFinancialYear, string $date, float $amount, bool $hasVat, \thirdParty\ThirdParty $eThirdParty, string $class = '701', string $customer = '411'): void {

		// Le livre n'écrit la vente qu'à son paiement (`pay()`)
		if($this->isBook and $customer === '411') {
			return;
		}

		$vat = $hasVat ? round($amount / 6, 2) : 0.0;

		$this->write($eFinancialYear, $date, [
			[$customer, \journal\Operation::DEBIT, $amount],
			[$class, \journal\Operation::CREDIT, round($amount - $vat, 2)],
			...($hasVat ? [['44571', \journal\Operation::CREDIT, $vat]] : []),
		], $eThirdParty);

	}

	/** Une vente de 120,00 au compte du client dans un journal extournable en 2026, que l'ouverture de 2027 contre-passe. */
	private function sellReversed(bool $hasVat, \thirdParty\ThirdParty $eThirdParty): void {

		$this->write($this->financialYearByYear('2026'), '2026-12-15', [
			['411', \journal\Operation::DEBIT, 120.0],
			['701', \journal\Operation::CREDIT, $hasVat ? 100.0 : 120.0],
			...($hasVat ? [['44588', \journal\Operation::CREDIT, 20.0]] : []),
		], $eThirdParty, isReversable: TRUE);
		$this->reverse('2026', '2027');

	}

	private function sellInCash(\financialYear\FinancialYear $eFinancialYear, string $date, float $amount, bool $hasVat, string $class = '701'): void {
		$this->sell($eFinancialYear, $date, $amount, $hasVat, new \thirdParty\ThirdParty(), $class, customer: '512');
	}

	private function pay(\financialYear\FinancialYear $eFinancialYear, string $date, float $amount, \thirdParty\ThirdParty $eThirdParty, string $class = '701'): void {

		if($this->isBook) {
			$this->sell($eFinancialYear, $date, $amount, \structure\Structure::getConnected()->hasVat(), $eThirdParty, $class, customer: '512');
			return;
		}

		$this->write($eFinancialYear, $date, [
			['512', \journal\Operation::DEBIT, $amount],
			['411', \journal\Operation::CREDIT, $amount],
		], $eThirdParty, \journal\JournalSetting::HASH_LETTER_CASHFLOW);

	}

	/** Une année saisie à la main. Sans build(), qui veut une session web : des montants que le panneau accepterait. */
	private function enter(int $year, float $amount): void {

		\financialYear\IncomeLib::create(new \financialYear\Income([
			'year' => $year,
			'incomeCategory' => \financialYear\Income::AGRICULTURAL,
			'amountExcludingVat' => $amount,
			'amountIncludingVat' => $amount,
			'amountTaxableIncludingVat' => NULL,
			'amountSubsidy' => 0.0,
			'createdBy' => \user\User::model()->select(['id'])->sort(['id' => SORT_ASC])->get(),
		]));

	}

	/** Ce que l'ouverture d'un exercice contre-passe du journal extournable du précédent. */
	private function reverse(string $yearBefore, string $yearAfter): void {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_RETAINED);

		[, $ccOperation] = \financialYear\OpeningLib::getReversableData($this->financialYearByYear($yearBefore), $this->financialYearByYear($yearAfter), $hash);

		$this->assertDecorPresent($ccOperation->notEmpty(), 'une écriture à contre-passer');

		foreach($ccOperation as $cOperation) {
			foreach($cOperation as $eOperation) {
				$eOperation['description'] = self::DESCRIPTION;
				\journal\Operation::model()->insert($eOperation);
			}
		}

	}

	private function close(string $year): \financialYear\FinancialYear {

		$eFinancialYear = $this->financialYearByYear($year);

		$this->updateFinancialYear($eFinancialYear, ['status' => \financialYear\FinancialYear::CLOSE, 'closeDate' => $eFinancialYear['endDate']]);

		return $this->financialYearByYear($year);

	}

	/** 2026 de juillet à juin, entre un 2025 et un 2027 qui le touchent, ou les exercices civils de F1. */
	private function shift(bool $isShifted): void {

		$this->updateFinancialYear($this->financialYearByYear('2025'), ['endDate' => $isShifted ? '2026-06-30' : '2025-12-31']);
		$this->updateFinancialYear($this->financialYearByYear('2026'), $isShifted ? ['startDate' => '2026-07-01', 'endDate' => '2027-06-30'] : ['startDate' => '2026-01-01', 'endDate' => '2026-12-31']);
		$this->updateFinancialYear($this->financialYearByYear('2027'), ['startDate' => $isShifted ? '2027-07-01' : '2027-01-01']);

	}

	private function clean(): void {
		\journal\Operation::model()->whereDescription(self::DESCRIPTION)->delete();
	}

	/**
	 * Les quatre régimes, sur les exercices de F1 au micro-BA et tenus en trésorerie, sans activité annexe. Chaque tour
	 * efface les écritures du précédent.
	 */
	private function eachCollectedRegime(\Closure $scenario): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use ($scenario) {

			$this->clean();
			$this->setAncillaryActivity(FALSE);
			$this->eStructure['startedAt'] = 2010;

			foreach(['2024', '2025', '2026', '2027'] as $year) {
				$this->setMicroBa((int)$year);
				$this->applyRegime($this->financialYearByYear($year), $accountingMode, $hasVat, \financialYear\FinancialYear::CASH);
			}

			$this->forget();
			$this->isBook = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			$scenario($accountingMode.($hasVat ? ', assujettie' : ', non assujettie'), $hasVat);

		});

	}

}
?>
