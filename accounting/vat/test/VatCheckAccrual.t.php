<?php
namespace vat;

/**
 * L'onglet « Contrôle » de la déclaration de TVA à l'engagement (bout 31 de l'étude, lot 4, décision D17).
 *
 * Deux lectures que l'écran montre et que la déclaration ne calcule pas :
 * - la TVA en attente (`PendingLib::getBalances()`), soldes du 44588 et du 44589 à la fin de la
 *   période, derrière la porte de l'engagement ;
 * - la TVA saisie sans écriture liée (`VatLib::getUnlinkedOperations()`), lignes de 4456 ou de 4457
 *   avec un taux, sans lien, dont la pièce ne porte pas de compte d'attente, et lignes sans taux hors
 *   d'une pièce de liquidation, de 4456 au débit et de 4457 au crédit. Celle-ci se lit dans toutes les
 *   tenues.
 *
 * Les écritures sont posées à la main : l'import ne produit ni sous-compte d'attente, ni solde
 * inversé, ni ligne de TVA orpheline. Elles sont datées des bornes de l'exercice du jour et non du
 * jour, pour que les bornes de date se lisent le 1er janvier comme un autre jour.
 *
 * Lancement : dev/test package=vat file=VatCheckAccrual
 */
class VatCheckAccrualTest extends \preaccounting\FecFixtureTest {

	private const DOCUMENT = 'DECOR-TVA-31';

	/** Les quatre régimes : la TVA en attente ne se montre qu'à l'engagement, donc jamais au livre des recettes. */
	public function testBalancesAcrossRegimes(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::VAT_SELL_PENDING_CLASS, 20.00, \journal\Operation::CREDIT, \journal\Operation::VAT_HC, 0.0],
			[\account\AccountSetting::VAT_BUY_PENDING_CLASS, 8.13, \journal\Operation::DEBIT, \journal\Operation::VAT_HC, 0.0],
		]);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

			$this->setRegime($accountingMode);

			$expected = match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => ['collected' => 20.00, 'deductible' => 8.13],
				\financialYear\FinancialYear::CASH_RECEIPTS => [],
			};

			$this->assertEquals($expected, $this->getBalances($this->getEndDate()), $label.' : la TVA en attente suit la tenue');

		});

		$this->setAccountingMode(\financialYear\FinancialYear::ACCOUNTING);
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		$this->assertEquals([], $this->getBalances($this->getEndDate()), 'comptabilité complète en trésorerie : porte close, rien à montrer même avec des écritures');

	}

	/** Chaque compte dans son sens normal, le sous-compte sous son compte, et le sens inverse en négatif. */
	public function testBalancesSides(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$this->assertEquals([], $this->getBalances($this->getEndDate()), 'la structure de référence ne porte aucune TVA en attente : les soldes lus sont ceux du décor');

		$this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::VAT_SELL_PENDING_CLASS, 20.00, \journal\Operation::CREDIT, \journal\Operation::VAT_HC, 0.0],
			[\account\AccountSetting::VAT_SELL_PENDING_CLASS, 5.00, \journal\Operation::DEBIT, \journal\Operation::VAT_HC, 0.0],
			[\account\AccountSetting::VAT_BUY_PENDING_CLASS, 8.13, \journal\Operation::DEBIT, \journal\Operation::VAT_HC, 0.0],
		]);

		$this->assertEquals(['collected' => 15.00, 'deductible' => 8.13], $this->getBalances($this->getEndDate()), 'collectée : crédit moins débit, déductible : débit moins crédit');

		$this->insertLines($this->getStartDate(), [
			['445881', 1.10, \journal\Operation::CREDIT, \journal\Operation::VAT_HC, 0.0],
			['445891', 2.20, \journal\Operation::DEBIT, \journal\Operation::VAT_HC, 0.0],
		]);

		$this->assertEquals(['collected' => 16.10, 'deductible' => 10.33], $this->getBalances($this->getEndDate()), 'un sous-compte se range sous son compte d\'attente');

		$this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::VAT_SELL_PENDING_CLASS, 50.00, \journal\Operation::DEBIT, \journal\Operation::VAT_HC, 0.0],
			[\account\AccountSetting::VAT_BUY_PENDING_CLASS, 10.33, \journal\Operation::CREDIT, \journal\Operation::VAT_HC, 0.0],
		]);

		$this->assertEquals(['collected' => -33.90, 'deductible' => 0.00], $this->getBalances($this->getEndDate()), 'un solde dans l\'autre sens sort négatif, et un compte soldé reste montré à côté de l\'autre');

		$this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::VAT_SELL_PENDING_CLASS, 33.90, \journal\Operation::CREDIT, \journal\Operation::VAT_HC, 0.0],
		]);

		$this->assertEquals([], $this->getBalances($this->getEndDate()), 'deux soldes nuls : rien à montrer');

	}

	/** Le solde se lit à la date de fin de la période, dans l'exercice, à-nouveaux compris. */
	public function testBalancesBounds(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::VAT_SELL_PENDING_CLASS, 20.00, \journal\Operation::CREDIT, \journal\Operation::VAT_HC, 0.0],
		]);
		$this->insertLines($this->getEndDate(), [
			[\account\AccountSetting::VAT_SELL_PENDING_CLASS, 7.00, \journal\Operation::CREDIT, \journal\Operation::VAT_HC, 0.0],
		]);

		$this->assertEquals(['collected' => 20.00, 'deductible' => 0.00], $this->getBalances($this->getStartDate()), 'à la date d\'ouverture : l\'à-nouveau compte, la ligne de clôture pas encore');
		$this->assertEquals(['collected' => 27.00, 'deductible' => 0.00], $this->getBalances($this->getEndDate()), 'la borne est incluse');
		$this->assertEquals([], $this->getBalances(date('Y-m-d', strtotime($this->getStartDate().' - 1 DAY'))), 'avant l\'exercice : rien');

		$eFinancialYearOther = new \financialYear\FinancialYear(['id' => $this->getFinancialYear()['id'] + 1000]);

		$this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::VAT_SELL_PENDING_CLASS, 100.00, \journal\Operation::CREDIT, \journal\Operation::VAT_HC, 0.0],
		], eFinancialYear: $eFinancialYearOther);

		$this->assertEquals(['collected' => 27.00, 'deductible' => 0.00], $this->getBalances($this->getEndDate()), 'une écriture d\'un autre exercice ne compte pas');

	}

	/** La TVA saisie sans écriture liée se trouve dans les quatre régimes et dans les deux tenues : rien n'est derrière la porte. */
	public function testUnlinkedAcrossRegimes(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, 81.26, \journal\Operation::DEBIT, \journal\Operation::VAT_STD_DEDUCTIBLE, 20.0],
			[\account\AccountSetting::BANK_ACCOUNT_CLASS, 81.26, \journal\Operation::CREDIT, NULL, 0.0],
		]);

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$this->setRegime($accountingMode);

			$this->assertEquals([['44566', 81.26, 20.0]], $this->getUnlinked(), $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA').' : la ligne seule est listée');

		});

		$this->setAccountingMode(\financialYear\FinancialYear::ACCOUNTING);
		$this->setAccountingType(\financialYear\FinancialYear::CASH);

		$this->assertEquals([['44566', 81.26, 20.0]], $this->getUnlinked(), 'comptabilité complète en trésorerie : listée aussi');

	}

	/** Le critère, cas par cas : ce qui est listé, et chacun des voisins qui ne l'est pas. */
	public function testUnlinkedCriteria(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$this->assertEquals([], $this->getUnlinked(), 'avant le décor : rien sous sa pièce');

		$flipsBefore = VatLib::getPendingFlipOperations($this->getSearchStartDay())->count();

		$eOperationCharge = $this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::CHARGE_ACCOUNT_CLASS.'0', 150.00, \journal\Operation::DEBIT, \journal\Operation::VAT_STD_DEDUCTIBLE, 20.0],
		])[0];

		// Liée à sa charge : le contrôle la lit déjà par sa base
		$this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, 30.00, \journal\Operation::DEBIT, \journal\Operation::VAT_STD_DEDUCTIBLE, 20.0],
		], eOperationLinked: $eOperationCharge);

		// Sans taux : une écriture de liquidation de la TVA
		$this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, 40.00, \journal\Operation::CREDIT, \journal\Operation::VAT_STD_DEDUCTIBLE, 0.0],
		]);

		// Le crédit de TVA à reporter n'est pas une TVA déductible
		$this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::VAT_CREDIT_CLASS, 50.00, \journal\Operation::DEBIT, \journal\Operation::VAT_STD_DEDUCTIBLE, 20.0],
		]);

		// Une bascule : sa pièce porte le compte d'attente, et la déclaration la lit
		$this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, 12.00, \journal\Operation::DEBIT, \journal\Operation::VAT_STD_DEDUCTIBLE, 20.0],
			[\account\AccountSetting::VAT_BUY_PENDING_CLASS, 12.00, \journal\Operation::CREDIT, \journal\Operation::VAT_HC, 0.0],
		]);

		// Hors de la période
		$this->insertLines($this->getEndDate(), [
			[\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, 60.00, \journal\Operation::DEBIT, \journal\Operation::VAT_STD_DEDUCTIBLE, 20.0],
		]);

		$this->assertEquals([], $this->getUnlinked(), 'ligne liée, ligne sans taux, 44567, bascule, hors période : aucune n\'est listée');
		$this->assertEquals($flipsBefore + 1, VatLib::getPendingFlipOperations($this->getSearchStartDay())->count(), 'la bascule reste lue par la déclaration, et elle seule');

		$this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 11.00, \journal\Operation::CREDIT, \journal\Operation::VAT_STD_COLLECTED, 5.5],
		]);
		$this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, 81.26, \journal\Operation::DEBIT, \journal\Operation::VAT_STD_DEDUCTIBLE, 20.0],
		]);

		$this->assertEquals([['44571', 11.00, 5.5], ['44566', 81.26, 20.0]], $this->getUnlinked(), 'collectée et déductible, dans l\'ordre de saisie');

	}

	/** Sans taux, une TVA déductible au débit est listée, sauf dans une pièce qui liquide la TVA et aux à-nouveaux. */
	public function testUnlinkedWithoutRate(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$line = fn(string $class, float $amount, string $type) => [$class, $amount, $type, \journal\Operation::VAT_STD_DEDUCTIBLE, 0.0];
		$other = fn(string $class, float $amount, string $type) => [$class, $amount, $type, NULL, 0.0];

		// Les pièces qui liquident la TVA ou en défont la liquidation : à décaisser, crédit à reporter, à régulariser
		foreach([\account\AccountSetting::VAT_DEBIT_CLASS, \account\AccountSetting::VAT_CREDIT_CLASS, \account\AccountSetting::VAT_CHARGES_TO_PAY_CLASS] as $class) {
			$this->insertLines($this->getStartDate(), [
				$line(\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, 70.00, \journal\Operation::DEBIT),
				$other($class, 70.00, \journal\Operation::CREDIT),
			]);
		}

		// Aux à-nouveaux, la ligne est le solde d'un exercice précédent
		$eOperationOpening = $this->insertLines($this->getStartDate(), [
			$line(\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, 90.00, \journal\Operation::DEBIT),
		])[0];
		\journal\Operation::model()->update($eOperationOpening, ['isOpening' => TRUE]);

		// Au crédit, c'est ainsi que la liquidation solde le compte
		$this->insertLines($this->getStartDate(), [
			$line(\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, 40.00, \journal\Operation::CREDIT),
		]);

		// La TVA collectée au débit : une liquidation qui passe par le 445 sans sous-compte de liquidation, dont la
		// pièce ne se reconnaît pas autrement
		$this->insertLines($this->getStartDate(), [
			$other(\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 2954.72, \journal\Operation::DEBIT),
		]);
		$this->insertLines($this->getStartDate(), [
			$other(\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 80.00, \journal\Operation::CREDIT),
			$other(\account\AccountSetting::VAT_DEBIT_CLASS, 80.00, \journal\Operation::DEBIT),
		]);

		// La pièce d'une omission de TVA collectée, produit au débit contre le 44571 : la déclaration la compte en
		// régularisation
		$this->insertLines($this->getStartDate(), [
			$other(\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'1', 2.61, \journal\Operation::DEBIT),
			$other(\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 2.61, \journal\Operation::CREDIT),
		]);

		$this->assertEquals([], $this->getUnlinked(), 'liquidation, régularisation, à-nouveau, crédit, débit de TVA collectée, omission : aucune n\'est listée');

		// La TVA payée seule, puis celle d'un achat dont la charge est dans la pièce sans lui être liée
		$this->insertLines($this->getStartDate(), [
			$line(\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, 1019.33, \journal\Operation::DEBIT),
			$other(\account\AccountSetting::BANK_ACCOUNT_CLASS, 1019.33, \journal\Operation::CREDIT),
		]);
		$this->insertLines($this->getStartDate(), [
			$line(\account\AccountSetting::VAT_ASSET_CLASS, 22.38, \journal\Operation::DEBIT),
			$other(\account\AccountSetting::CHARGE_ACCOUNT_CLASS.'0', 111.90, \journal\Operation::DEBIT),
			$other(\account\AccountSetting::BANK_ACCOUNT_CLASS, 134.28, \journal\Operation::CREDIT),
		]);

		// Un import sans règle de TVA, et une règle qui n'est pas celle d'un achat
		$this->insertLines($this->getStartDate(), [
			$other(\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, 5.20, \journal\Operation::DEBIT),
			$other(\account\AccountSetting::BANK_ACCOUNT_CLASS, 5.20, \journal\Operation::CREDIT),
		]);
		$this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, 6.30, \journal\Operation::DEBIT, \journal\Operation::VAT_HC, 0.0],
		]);

		// La TVA collectée d'une vente dont le produit est dans la pièce sans lui être lié, une fois avec la règle de
		// TVA, une fois sans, comme l'importe un FEC
		$this->insertLines($this->getStartDate(), [
			[\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 8.25, \journal\Operation::CREDIT, \journal\Operation::VAT_STD_COLLECTED, 0.0],
			$other(\account\AccountSetting::PRODUCT_SOLD_ACCOUNT_CLASS.'1', 150.00, \journal\Operation::CREDIT),
			$other(\account\AccountSetting::BANK_ACCOUNT_CLASS, 158.25, \journal\Operation::DEBIT),
		]);
		$this->insertLines($this->getStartDate(), [
			$other(\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 3.23, \journal\Operation::CREDIT),
			$other(\account\AccountSetting::BANK_ACCOUNT_CLASS, 3.23, \journal\Operation::DEBIT),
		]);

		$this->assertEquals([['44566', 1019.33, 0.0], ['44562', 22.38, 0.0], ['44566', 5.20, 0.0], ['44571', 8.25, 0.0], ['44571', 3.23, 0.0]], $this->getUnlinked(), 'TVA payée seule, TVA non liée à sa charge ou à son produit, TVA sans règle');

	}

	/** L'écran ne demande pas de régulariser une écriture que la structure ne peut pas modifier. Une vente, due, passe devant. */
	public function testLockedUnlinkedAsksNothing(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$startDate = $this->getStartDate();
		$eOperationBuy = $this->insertUnlinked($startDate, '61', 100.0, 20.0);

		$this->assertScreens($startDate, ['Régularisez cette écriture'], ['validée', 'perdue', 'est due'], 'modifiable : le geste est demandé');

		$this->validate($eOperationBuy);
		$this->assertScreens($startDate, ['1 ligne de TVA sur vos achats est dans une écriture validée, qui ne peut plus être modifiée', '20,00', 'déposée avant le 31/12/'.((int)substr($startDate, 0, 4) + 2).', si la facture indique la TVA', '<table'], ['Régularisez', 'est due', 'Vérifiez'], 'un achat validé');

		$this->validate($this->insertUnlinked($startDate, '701', -200.0, -11.0));

		foreach($this->assertScreens($startDate, ['1 ligne de TVA sur vos ventes', '11,00', 'est due', '1 ligne de TVA sur vos achats'], ['Régularisez'], 'une vente validée') as $screen) {
			$this->assertTrue(strpos($screen, 'vos ventes') < strpos($screen, 'vos achats'), 'la taxe due passe devant');
		}

		$this->insertUnlinked($startDate, '61', 50.0, 10.0);
		$this->assertScreens($startDate, ['Régularisez cette écriture', '1 ligne de TVA sur vos achats', '1 ligne de TVA sur vos ventes'], [], 'validées et modifiable ensemble');

		// Passé le 31 décembre de la deuxième année, la déduction ne se rattrape plus
		$this->setClock(((int)substr($startDate, 0, 4) + 2).'-12-30 10:00:00');
		$this->assertScreens($startDate, ['déposée avant le 31/12/'], ['aujourd\'hui', 'dépassé'], 'la veille');

		$this->setClock(((int)substr($startDate, 0, 4) + 2).'-12-31 10:00:00');
		$this->assertScreens($startDate, ['déposée aujourd\'hui, si la facture'], ['déposée avant', 'dépassé'], 'dernier jour du délai');

		$this->setClock(((int)substr($startDate, 0, 4) + 3).'-01-01 10:00:00');
		$this->assertScreens($startDate, ['1 ligne de TVA sur vos achats', 'Le délai pour déduire cette TVA est dépassé.'], ['Elle peut encore', 'Vérifiez'], 'délai passé');

	}

	/** Une taxe que rien ne justifie en face n'est pas annoncée comme déductible. */
	public function testDoubtfulTaxIsToCheck(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$startDate = $this->getStartDate();

		foreach([
			'une assurance' => ['616', 100.0, 20.0, FALSE],
			'un impôt' => ['635', 100.0, 20.0, FALSE],
			'une taxe sur un produit' => ['634', 100.0, 20.0, FALSE],
			'un salaire' => ['641', 100.0, 20.0, FALSE],
			'une autre charge de personnel' => ['648', 100.0, 20.0, FALSE],
			'une TVA calculée sur le TTC' => ['606', 77.28, 19.32, FALSE],
			'un écart de deux centimes' => ['61', 100.0, 20.02, FALSE],
			'aucune charge en face' => [NULL, 0.0, 20.0, FALSE],
			'un centime sans charge en face' => [NULL, 0.0, 0.01, FALSE],
			'une charge de sens inverse' => ['61', -100.0, 20.0, FALSE],
			'un écart d\'un centime' => ['61', 100.0, 20.01, TRUE],
			'une immobilisation' => ['215', 100.0, 20.0, TRUE],
			'un acompte versé' => ['4091', 100.0, 20.0, TRUE],
		] as $case => [$account, $amount, $vat, $isCertain]) {

			$eOperation = $this->insertUnlinked($startDate, $account, $amount, $vat);
			$this->validate($eOperation);

			$check = 'Vérifiez cette TVA avec sa facture. Elle est déductible seulement si la facture indique ce montant de TVA.';
			$this->assertScreens($startDate, [$isCertain ? 'Elle peut encore' : $check], [$isCertain ? 'Vérifiez' : 'Elle peut encore'], $case);

			\journal\Operation::model()->whereHash($eOperation['hash'])->delete();

		}

		// Deux charges sous une seule TVA : leur total la justifie, sauf si l'une d'elles ne peut pas en avoir
		foreach([['61', TRUE], ['616', FALSE]] as [$account, $isCertain]) {

			$eOperation = $this->insertUnlinked($startDate, '61', 100.0, 30.0, [[$account, 50.0]]);
			$this->validate($eOperation);
			$this->assertScreens($startDate, [$isCertain ? 'Elle peut encore' : 'Vérifiez'], [$isCertain ? 'Vérifiez' : 'Elle peut encore'], 'deux charges, 61 et '.$account);
			\journal\Operation::model()->whereHash($eOperation['hash'])->delete();

		}

	}

	/** Le montant d'un groupe est net des avoirs, qui ne sont ni à déduire ni dus. */
	public function testLockedAmountsAreNetOfCreditNotes(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$startDate = $this->getStartDate();

		foreach([
			'achat' => [\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, '61', \journal\Operation::DEBIT, \journal\Operation::CREDIT, \journal\Operation::VAT_STD_DEDUCTIBLE, 'à retirer de la TVA déduite', 'Elle peut encore'],
			'vente' => [\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, '701', \journal\Operation::CREDIT, \journal\Operation::DEBIT, \journal\Operation::VAT_STD_COLLECTED, 'à retirer de la TVA due', 'est due'],
		] as $case => [$vatAccount, $account, $type, $typeCredit, $rule, $toRemove, $normal]) {

			$write = fn(string $typeLine, float $vat) => $this->validate($this->insertLines($startDate, [
				[$vatAccount, $vat, $typeLine, $rule, 20.0], [$account, $vat * 5, $typeLine, $rule, 0.0],
			])[0]);

			$write($typeCredit, 20.0);
			$this->assertScreens($startDate, ['20,00', $toRemove], [$normal, 'est due et'], $case.', un avoir seul');

			$write($type, 30.0);
			$this->assertScreens($startDate, ['2 lignes de TVA', \util\TextUi::money(10.0), $normal], ['TVA de 50,00', 'TVA de 30,00', $toRemove], $case.', facture et avoir');

			$write($typeCredit, 10.0);
			$this->assertScreens($startDate, ['3 lignes de TVA', 'Le total de cette TVA est de '.\util\TextUi::money(0.0)], [$toRemove, $normal], $case.', un total nul');

			\journal\Operation::model()->whereDocument(self::DOCUMENT)->delete();

		}

	}

	/** Une charge qui a déjà sa TVA n'en justifie pas une seconde. */
	public function testSecondTaxOfAChargeIsToCheck(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$startDate = $this->getStartDate();
		$rule = \journal\Operation::VAT_STD_DEDUCTIBLE;
		$line = fn(string $account, float $amount, float $rate = 0.0) => [$account, $amount, \journal\Operation::DEBIT, $rule, $rate];

		[$eOperationCharge, $eOperationLinked, $eOperation] = $this->insertLines($startDate, [$line('607', 100.0, 20.0), $line('44566', 20.0), $line('44566', 20.0)]);
		\journal\Operation::model()->update($eOperationLinked, ['operation' => $eOperationCharge]);
		$this->validate($eOperation);

		$this->assertScreens($startDate, ['1 ligne de TVA sur vos achats', 'Vérifiez cette TVA avec sa facture'], ['Elle peut encore'], 'une seconde TVA');

	}

	/** La TVA d'une immobilisation est celle d'un achat, et un groupe compte et additionne toutes ses lignes. */
	public function testLockedGroupCountsEveryLine(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$startDate = $this->getStartDate();
		$rule = \journal\Operation::VAT_STD_DEDUCTIBLE;

		foreach([[\account\AccountSetting::VAT_ASSET_CLASS, '215', 200.0], [\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, '61', 20.0]] as [$vatAccount, $account, $vat]) {
			$this->validate($this->insertLines($startDate, [[$vatAccount, $vat, \journal\Operation::DEBIT, $rule, 0.0], [$account, $vat * 5, \journal\Operation::DEBIT, $rule, 0.0]])[0]);
		}

		foreach($this->assertScreens($startDate, ['2 lignes de TVA sur vos achats sont dans des écritures validées', 'TVA de 220,00'], ['vos ventes'], 'un bien et une charge') as $name => $screen) {
			$this->assertEquals(2, substr_count($screen, 't-highlight'), $name.' : le tableau a ses deux lignes');
		}

	}

	/** Un exercice à cheval sur deux années civiles a deux délais, un par année de l'achat. */
	public function testDeadlineFollowsTheCalendarYear(): void {

		$texts = [];

		foreach(['2026-12-31', '2027-01-01'] as $date) {
			$texts[] = [
				'number' => 1, 'date' => $date, 'isPurchaseTax' => TRUE, 'isDeductionLost' => FALSE, 'isTaxCertain' => TRUE,
				'tax' => 20.0, 'deductionYear' => (int)substr($date, 0, 4) + 2,
			];
		}

		$cOperation = new \Collection();
		foreach($texts as $values) {
			$cOperation->append(new \journal\Operation($values));
		}

		$screens = new \ReflectionMethod(VatUi::class, 'getUnlinkedLocked')->invoke(NULL, $cOperation);

		$this->assertEquals(2, count($screens), 'une phrase par année');
		$this->assertTrue(str_contains($screens[0], '31/12/2028'), 'acheté le 31/12/2026');
		$this->assertTrue(str_contains($screens[1], '31/12/2029'), 'acheté le 01/01/2027');

	}

	/** Une écriture de clôture ne se retouche pas : l'écran ne demande ni de la supprimer ni de la régulariser. */
	public function testClosingEntryAsksNothing(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$startDate = $this->getStartDate();

		foreach([\journal\JournalSetting::HASH_LETTER_ACCRUAL, \journal\JournalSetting::HASH_LETTER_RETAINED] as $letter) {

			$eOperation = $this->insertUnlinked($startDate, '61', 100.0, 20.0);
			\journal\Operation::model()->whereHash($eOperation['hash'])->update(['hash' => \journal\OperationLib::generateHash($letter)]);
			$this->assertScreens($startDate, ['1 ligne de TVA sur vos achats est dans une écriture de clôture ou d\'ouverture, qui ne peut pas être modifiée', 'Elle peut encore'], ['Régularisez', 'supprimez', 'validée'], 'lettre '.$letter);
			\journal\Operation::model()->whereDocument(self::DOCUMENT)->delete();

		}

	}

	/** Déposée, une déclaration a pu compter la ligne dans une case corrigée à la main : rien ne la dit encore à compter. */
	public function testDeclaredDeclarationListsNothing(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$startDate = $this->getStartDate();
		$this->insertUnlinked($startDate, '61', 100.0, 20.0);
		$search = VatLib::getSearchForPeriod($startDate, $startDate);

		foreach(['aucune déclaration' => new Declaration(), 'un brouillon' => new Declaration(['id' => 1, 'status' => Declaration::DRAFT])] as $case => $eDeclaration) {
			$this->assertTrue(VatLib::getUnlinkedForDeclaration($eDeclaration, $search)->notEmpty(), $case);
		}

		foreach([Declaration::DECLARED, Declaration::PAID] as $status) {
			$this->assertTrue(VatLib::getUnlinkedForDeclaration(new Declaration(['id' => 1, 'status' => $status]), $search)->empty(), $status);
		}

	}

	/** Un exercice clos se rouvre, une déclaration se corrige : l'écran ne dit pas que l'écriture ne se modifiera plus. */
	public function testReversibleLockIsNotSaidDefinitive(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$this->setRegime(\financialYear\FinancialYear::ACCOUNTING);

		$startDate = $this->getStartDate();
		$eFinancialYear = $this->getFinancialYear();
		$eOperation = $this->insertUnlinked($startDate, '61', 100.0, 20.0);

		$expected = ['1 ligne de TVA sur vos achats est dans une écriture déclarée ou d\'un exercice clos', 'Elle peut encore'];
		$absent = ['ne peut plus', 'Régularisez'];

		// Sans build() : seul l'état lu par l'écran compte, pas le chemin de la clôture ni du dépôt
		\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => \financialYear\FinancialYear::CLOSE]);
		$this->assertScreens($startDate, $expected, $absent, 'un exercice clos');

		$eDeclaration = new Declaration(['id' => 1, 'declaredAt' => \Clock::now()]);

		\financialYear\FinancialYear::model()->update($eFinancialYear, ['status' => \financialYear\FinancialYear::OPEN]);
		\journal\Operation::model()->whereHash($eOperation['hash'])->update(['vatDeclaration' => $eDeclaration]);
		$this->assertScreens($startDate, $expected, $absent, 'une écriture déclarée', $eDeclaration);

		$this->validate($eOperation);
		$this->assertScreens($startDate, ['validée, qui ne peut plus être modifiée'], ['déclarée', 'Régularisez'], 'validée et déclarée : le numéro reste', $eDeclaration);

	}

	/** Une TVA sans lien et sa contrepartie, au crédit quand les montants sont négatifs. Rend la ligne de TVA. */
	private function insertUnlinked(string $date, ?string $account, float $amount, float $vat, array $others = []): \journal\Operation {

		$isBuy = ($vat > 0.0);
		$type = $isBuy ? \journal\Operation::DEBIT : \journal\Operation::CREDIT;
		$rule = $isBuy ? \journal\Operation::VAT_STD_DEDUCTIBLE : \journal\Operation::VAT_STD_COLLECTED;

		$lines = [[$isBuy ? \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT : \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, abs($vat), $type, $rule, 0.0]];

		foreach([[$account, $amount], ...$others] as [$accountOther, $amountOther]) {
			if($accountOther !== NULL) {
				// Un montant du signe opposé à la taxe est dans l'autre sens
				$typeOther = (($amountOther > 0.0) === $isBuy) ? $type : ($isBuy ? \journal\Operation::CREDIT : \journal\Operation::DEBIT);
				$lines[] = [$accountOther, abs($amountOther), $typeOther, $rule, 0.0];
			}
		}

		$total = array_sum(array_column($lines, 1));
		$lines[] = [\account\AccountSetting::BANK_ACCOUNT_CLASS, $total, $isBuy ? \journal\Operation::CREDIT : \journal\Operation::DEBIT, NULL, 0.0];

		return $this->insertLines($date, $lines)[0];

	}

	private function validate(\journal\Operation $eOperation): void {
		\journal\Operation::model()->whereHash($eOperation['hash'])->update(['number' => 999000 + $eOperation['id'] % 1000]);
	}

	/** Le contrôle et la carte du formulaire, sur les seules lignes du décor. */
	private function assertScreens(string $date, array $texts, array $textsAbsent, string $message, Declaration $eDeclaration = new Declaration()): array {

		$search = VatLib::getSearchForPeriod($date, $date);

		// Une déclaration déposée ne lit que les écritures qu'elle a rattachées
		if($eDeclaration->notEmpty()) {
			$search->set('vatDeclaration', $eDeclaration);
		}

		$cOperation = VatLib::getUnlinkedOperations($search)->find(fn(\journal\Operation $eOperation) => $eOperation['document'] === self::DOCUMENT);
		$ui = new VatUi();

		$screens = [
			'contrôle' => new \ReflectionMethod($ui, 'getUnlinkedOperations')->invoke($ui, $this->getStructureAccounting(), $cOperation),
			'carte' => $ui->getUnlinkedReport($this->getStructureAccounting(), $cOperation, '/'),
		];

		foreach($screens as $name => $screen) {

			$screen = html_entity_decode($screen);

			foreach($texts as $text) {
				$this->assertTrue(str_contains($screen, $text), $message.', '.$name.' : « '.$text.' » est dit');
			}

			foreach($textsAbsent as $text) {
				$this->assertFalse(str_contains($screen, $text), $message.', '.$name.' : « '.$text.' » n\'est pas dit');
			}

		}

		return $screens;

	}

	private function getBalances(string $date): array {

		return PendingLib::getBalances($this->getFinancialYear(), $date);

	}

	/** Les lignes sans lien du premier jour de l'exercice, réduites au décor : [compte, montant, taux]. */
	private function getUnlinked(): array {

		return VatLib::getUnlinkedOperations($this->getSearchStartDay())
			->find(fn(\journal\Operation $eOperation) => $eOperation['document'] === self::DOCUMENT)
			->makeArray(fn(\journal\Operation $eOperation) => [$eOperation['accountNumber'], $eOperation['amount'], $eOperation['vatRate']]);

	}

	private function getSearchStartDay(): \Search {

		return VatLib::getSearchForPeriod($this->getStartDate(), $this->getStartDate());

	}

	private function getStartDate(): string {

		return $this->getFinancialYear()['startDate'];

	}

	private function getEndDate(): string {

		return $this->getFinancialYear()['endDate'];

	}

	/**
	 * Des écritures posées sous une même empreinte : [compte, montant, sens, règle, taux].
	 *
	 * @return \journal\Operation[]
	 */
	private function insertLines(string $date, array $lines, \journal\Operation $eOperationLinked = new \journal\Operation(), \financialYear\FinancialYear $eFinancialYear = new \financialYear\FinancialYear()): array {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		if($eFinancialYear->empty()) {
			$eFinancialYear = $this->getFinancialYear();
		}

		$eUser = \user\User::model()
			->select(['id'])
			->whereId(\structure\Member::model()->select('user')->whereStructure($this->eStructure)->getValue('user'))
			->get();

		$operations = [];

		foreach($lines as [$class, $amount, $type, $vatRule, $vatRate]) {

			$eOperation = new \journal\Operation([
				'financialYear' => $eFinancialYear,
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'date' => $date,
				'description' => 'Écriture du décor de l\'écran de TVA',
				'document' => self::DOCUMENT,
				'documentDate' => $date,
				'amount' => $amount,
				'type' => $type,
				'vatRate' => $vatRate,
				'vatRule' => $vatRule,
				'vatAccountNumber' => NULL,
				'operation' => $eOperationLinked,
				'hash' => $hash,
				'createdBy' => $eUser,
			]);

			// Hors build() : seule la saisie (`OperationLib::prepareOperations()`, formulaire indexé et structure connectée) construit `vatRule`,
			// que `createFromValues()` ne construit pas, quand le cas pose la règle qu'il mesure. La transaction de la méthode emporte la ligne.
			$eOperation['occurredAt'] ??= $eOperation['date'];
			\journal\Operation::model()->insert($eOperation);

			$operations[] = $eOperation;

		}

		return $operations;

	}

}
?>
