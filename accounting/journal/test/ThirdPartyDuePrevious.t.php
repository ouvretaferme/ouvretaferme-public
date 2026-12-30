<?php
namespace journal;

/**
 * Les sommes d'un exercice précédent encore dues à la clôture d'un exercice en trésorerie
 * (`ThirdPartyBalanceLib::getDuePrevious()`).
 *
 * Une structure en trésorerie écrit une vente au 411, le client paie l'année suivante, et le paiement importé
 * s'enregistre au produit : la vente compte deux fois. La liste doit donc montrer chaque créance et chaque dette qu'aucun
 * règlement ne solde, et ne montrer qu'elles :
 *  - la somme dont le paiement est enregistré comme une nouvelle vente y est ;
 *  - une somme réglée au 411, extournée ou passée en perte n'y est plus, une somme réglée en partie y est pour son reste ;
 *  - une lettre dit ce qui solde quoi, avant toute autre règle ;
 *  - un règlement solde la somme du même montant avant une plus ancienne, et la plus ancienne quand plusieurs ont ce
 *    montant ;
 *  - entre deux comptes du même tiers, seul le montant exact dit ce qui est réglé ;
 *  - une vente enregistrée puis perdue d'un même geste ne solde pas la créance de l'année d'avant ;
 *  - une créance sans tiers est soldée par un règlement qui en a un, sur le même compte ; deux tiers ne se soldent jamais
 *    entre eux ;
 *  - un à-nouveau ne compte pas une seconde fois la somme qu'il reporte, sauf dans le plus ancien exercice, où rien
 *    d'autre ne la dit ; saisi à la main, il est distingué d'une extourne par le sens de ses lignes, prises ensemble ;
 *  - à l'engagement et au livre des recettes, il n'y a pas de liste.
 *
 * Les montants attendus sont posés à la main. F1 n'a aucune écriture : chaque ligne de tiers lue ici est celle du cas.
 *
 * Lancement : dev/test package=journal file=ThirdPartyDuePrevious
 */
class ThirdPartyDuePreviousTest extends HistoryFixtureTest {

	const CUSTOMER = '41100000';
	const SUPPLIER = '40100000';
	const SUPPLIER_ASSET = '40400000';

	public function setUp(): void {

		parent::setUp();

		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail(\structure\FixtureLib::AUTHOR)->get());
		\structure\Structure::setConnected(\structure\StructureLib::getById(static::STRUCTURE));

		foreach(['2024', '2025', '2026'] as $year) {
			$this->applyRegime($this->financialYearByYear($year), \financialYear\FinancialYear::ACCOUNTING, TRUE, \financialYear\FinancialYear::CASH);
		}

	}

	/** La tenue ouvre la liste, l'imposition ne la change pas : le micro-BA et le réel se tiennent tous deux en trésorerie. */
	public function testListExistsOnlyInCashAccounting(): void {

		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 217.17, self::thirdParty('Épicerie du décor'));

		$this->eachAccountingMode(function(string $accountingMode) {

			$types = match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => [\financialYear\FinancialYear::CASH => [217.17], \financialYear\FinancialYear::ACCRUAL => []],
				\financialYear\FinancialYear::CASH_RECEIPTS => [\financialYear\FinancialYear::CASH => []],
			};

			foreach($types as $accountingType => $expected) {

				foreach([\financialYear\FinancialYear::MICRO_BA, \financialYear\FinancialYear::BA_REEL_SIMPLIFIE] as $taxSystem) {

					$eFinancialYear = $this->financialYearByYear('2026');
					$eFinancialYear->merge(['accountingMode' => $accountingMode, 'accountingType' => $accountingType, 'taxSystem' => $taxSystem]);

					$this->assertEquals($expected, array_column($this->getDues($eFinancialYear), 'total'), $accountingMode.', '.$accountingType.', '.$taxSystem);

				}

			}

		});

	}

	public function testEachUnpaidSumIsALine(): void {

		$eCustomer = self::thirdParty('Épicerie du décor');
		$eSupplier = self::thirdParty('Garage du décor');

		$eOperation = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 217.17, $eCustomer, date: '2025-11-08');
		$this->write('2024', self::CUSTOMER, Operation::DEBIT, 80.00, $eCustomer);
		$this->write('2025', self::SUPPLIER, Operation::CREDIT, 60.50, $eSupplier);
		$this->write('2025', self::SUPPLIER_ASSET, Operation::CREDIT, 1500.00, $eSupplier);

		// Dues de l'exercice qu'on clôture : leur règlement n'est attendu que l'an prochain
		$this->write('2026', self::CUSTOMER, Operation::DEBIT, 999.00, $eCustomer);
		$this->write('2026', self::SUPPLIER, Operation::CREDIT, 888.00, $eSupplier);

		$dues = $this->getDues();

		$this->assertEquals([
			['Épicerie du décor', ThirdPartyBalanceLib::CUSTOMER, self::CUSTOMER, 80.00],
			['Épicerie du décor', ThirdPartyBalanceLib::CUSTOMER, self::CUSTOMER, 217.17],
			['Garage du décor', ThirdPartyBalanceLib::SUPPLIER, self::SUPPLIER, 60.50],
			['Garage du décor', ThirdPartyBalanceLib::SUPPLIER, self::SUPPLIER_ASSET, 1500.00],
		], $this->summarize($dues), 'une ligne par somme due, par tiers puis de la plus ancienne à la plus récente, 404 compris');

		$this->assertEquals([$eOperation['id'], '2025-11-08', 'D-1'], [$dues[1]['eOperation']['id'], $dues[1]['eOperation']['date'], $dues[1]['eOperation']['document']], 'chaque ligne a son écriture et sa pièce');

	}

	/** Les clients, puis les fournisseurs, comme le point des sommes anciennes. De chaque côté, le nom affiché et non l'ordre des écritures. */
	public function testSortedBySideThenName(): void {

		$this->write('2024', self::CUSTOMER, Operation::DEBIT, 10.00, self::thirdParty('Zoé du décor'));
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 20.00, self::thirdParty('Épicerie du décor'));
		$this->write('2025', self::SUPPLIER, Operation::CREDIT, 30.00, self::thirdParty('Garage du décor'));
		$this->write('2025', self::SUPPLIER, Operation::CREDIT, 40.00, self::thirdParty('Atelier du décor'));

		$this->assertEquals([20.00, 10.00, 40.00, 30.00], array_column($this->getDues(), 'total'), 'Épicerie et Zoé, puis Atelier et Garage');

	}

	public function testSettledSumLeavesTheList(): void {

		$eThirdParty = self::thirdParty();

		$settlements = [
			'réglée au 411 dans l\'exercice' => ['2026', 217.17, JournalSetting::HASH_LETTER_CASHFLOW, []],
			'réglée au 411 l\'année même' => ['2025', 217.17, JournalSetting::HASH_LETTER_CASHFLOW, []],
			'réglée en partie' => ['2026', 100.00, JournalSetting::HASH_LETTER_CASHFLOW, [117.17]],
			'extournée à la main' => ['2026', 217.17, JournalSetting::HASH_LETTER_WRITE, []],
			'extournée par l\'ouverture' => ['2026', 217.17, JournalSetting::HASH_LETTER_RETAINED, []],
			'réglée au-delà' => ['2026', 300.00, JournalSetting::HASH_LETTER_CASHFLOW, []],
		];

		foreach($settlements as $name => [$year, $amount, $letter, $expected]) {

			$this->clear();

			$this->write('2025', self::CUSTOMER, Operation::DEBIT, 217.17, $eThirdParty);
			$this->assertEquals([217.17], array_column($this->getDues(), 'total'), $name.' : due avant');

			$this->write($year, self::CUSTOMER, Operation::CREDIT, $amount, $eThirdParty, letter: $letter, date: ($letter === JournalSetting::HASH_LETTER_RETAINED) ? $year.'-01-01' : $year.'-12-20');
			$this->assertEquals($expected, array_column($this->getDues(), 'total'), $name);

		}

		// La dette, dans l'autre sens
		$this->clear();
		$this->write('2025', self::SUPPLIER, Operation::CREDIT, 90.00, $eThirdParty);
		$this->write('2026', self::SUPPLIER, Operation::DEBIT, 40.00, $eThirdParty);
		$this->assertEquals([50.00], array_column($this->getDues(), 'total'), 'une dette réglée en partie');

	}

	/** Le doublon à trouver : le paiement importé comme une nouvelle vente laisse la créance en place, que l'exercice clos soit validé ou non. */
	public function testPaymentRecordedAsASaleKeepsTheSum(): void {

		$eThirdParty = self::thirdParty();

		foreach([NULL, 900001] as $number) {

			$this->clear();

			$eOperationReceivable = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 217.17, $eThirdParty);
			Operation::model()->update($eOperationReceivable, ['number' => $number]);

			$hash = OperationLib::generateHash(JournalSetting::HASH_LETTER_CASHFLOW);
			$this->write('2026', '51200000', Operation::DEBIT, 217.17, $eThirdParty, hash: $hash);
			$this->write('2026', '70700000', Operation::CREDIT, 205.85, $eThirdParty, hash: $hash);
			$this->write('2026', '44571000', Operation::CREDIT, 11.32, $eThirdParty, hash: $hash);

			$this->assertEquals([217.17], array_column($this->getDues(), 'total'), 'la vente comptée deux fois est dans la liste, écriture '.($number === NULL ? 'provisoire' : 'définitive'));

			$this->write('2026', self::CUSTOMER, Operation::CREDIT, 217.17, $eThirdParty);
			$this->assertEquals([], $this->getDues(), 'le règlement au 411 l\'en sort');

		}

	}

	/** Le client a payé la seconde vente : c'est la première qui reste à examiner, et pas 150 € de la seconde. */
	public function testSettlementTakesTheSameAmountFirst(): void {

		$eThirdParty = self::thirdParty();

		$eOperationFirst = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 100.00, $eThirdParty, date: '2025-03-01');
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 250.00, $eThirdParty, date: '2025-06-01');
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 250.00, $eThirdParty);

		$dues = $this->getDues();
		$this->assertEquals([100.00], array_column($dues, 'total'), 'la vente du même montant est soldée');
		$this->assertEquals($eOperationFirst['id'], $dues[0]['eOperation']['id'], 'et l\'autre reste');

		// 120 € d'aucune des deux : les plus anciennes d'abord
		$this->clear();
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 100.00, $eThirdParty, date: '2025-03-01');
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 250.00, $eThirdParty, date: '2025-06-01');
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 120.00, $eThirdParty);

		$this->assertEquals([230.00], array_column($this->getDues(), 'total'), '100 soldés, puis 20 sur 250');

	}

	/**
	 * À montant égal, la plus ancienne est réglée d'abord. Le client qui rachète le même montant et le paie efface donc la
	 * somme de 2025 : un doublon entre deux montants égaux ne se voit pas dans cette liste.
	 */
	public function testOldestOfTheSameAmountIsSettledFirst(): void {

		$eThirdParty = self::thirdParty();

		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 100.00, $eThirdParty);
		$this->write('2026', self::CUSTOMER, Operation::DEBIT, 100.00, $eThirdParty, date: '2026-03-01');
		$this->assertEquals([100.00], array_column($this->getDues(), 'total'), 'avant le paiement, la vente de 2025 est dans la liste');

		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 100.00, $eThirdParty, date: '2026-04-01');
		$this->assertEquals([], $this->getDues(), 'le paiement d\'avril règle 2025, la vente de mars reste due et elle est de l\'année');

		// Deux ventes de 2025, dont une constatée au 31 décembre
		$this->clear();
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 100.00, $eThirdParty, date: '2025-11-28');
		$eOperationAccrual = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 100.00, $eThirdParty, letter: JournalSetting::HASH_LETTER_ACCRUAL, date: '2025-12-31');
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 100.00, $eThirdParty, letter: JournalSetting::HASH_LETTER_RETAINED, date: '2026-01-01');

		$this->assertEquals([[$eOperationAccrual['id'], 100.00]], $this->identify($this->getDues()), 'une des deux reste due, et la liste montre la plus récente');

	}

	/**
	 * Un loyer ou un abonnement : treize sommes de 50, de décembre 2025 à décembre 2026, chacune payée le mois suivant. La
	 * dernière est due au 31 décembre, et aucune de 2025 ne l'est, que le paiement arrive avant ou après la somme du mois.
	 */
	public function testMonthlySumIsNotDue(): void {

		$eThirdParty = self::thirdParty();

		foreach([[self::CUSTOMER, Operation::DEBIT, Operation::CREDIT], [self::SUPPLIER, Operation::CREDIT, Operation::DEBIT]] as [$accountLabel, $due, $settlement]) {

			foreach(['10' => 'avant', '28' => 'après'] as $day => $label) {

				$this->clear();
				$this->write('2025', $accountLabel, $due, 50.00, $eThirdParty, date: '2025-12-15');

				foreach(range(1, 12) as $month) {
					$date = '2026-'.sprintf('%02d', $month).'-';
					$this->write('2026', $accountLabel, $due, 50.00, $eThirdParty, date: $date.'15');
					$this->write('2026', $accountLabel, $settlement, 50.00, $eThirdParty, date: $date.$day);
				}

				$this->assertEquals([], $this->getDues(), $accountLabel.', payé le '.$day.', '.$label.' la somme du mois : décembre 2025 est payé en janvier');

			}

		}

	}

	/** Un cabinet ouvre parfois plusieurs comptes au même tiers : ce qui est réglé sur l'un laisse l'autre dû. */
	public function testAccountOfTheSettlementComesFirst(): void {

		$eThirdParty = self::thirdParty();

		// Le même montant sur les deux comptes, le plus récent payé sur le sien
		$eOperationFirst = $this->write('2024', self::SUPPLIER, Operation::CREDIT, 50.00, $eThirdParty);
		$this->write('2024', '40120000', Operation::CREDIT, 50.00, $eThirdParty, date: '2024-06-01');
		$this->write('2025', '40120000', Operation::DEBIT, 50.00, $eThirdParty, date: '2025-01-03');

		$this->assertEquals([[$eOperationFirst['id'], 50.00]], $this->identify($this->getDues()), 'le 40120000 est à zéro, sa dette n\'est pas dans la liste');

		// Un règlement repris sur son propre compte, comme un chèque rejeté
		$this->clear();
		$eOperationReceivable = $this->write('2025', '411DUE01', Operation::DEBIT, 841.95, $eThirdParty);
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 841.95, $eThirdParty, date: '2026-03-25');
		$this->assertEquals([], $this->getDues(), 'le règlement solde la vente, même sur un autre compte du client');

		$this->write('2026', self::CUSTOMER, Operation::DEBIT, 841.95, $eThirdParty, date: '2026-04-07');
		$this->assertEquals([[$eOperationReceivable['id'], 841.95]], $this->identify($this->getDues()), 'le règlement repris, la vente est de nouveau due');

		// Un règlement partiel
		$this->clear();
		$eOperationFirst = $this->write('2024', self::SUPPLIER, Operation::CREDIT, 60.00, $eThirdParty);
		$eOperationSecond = $this->write('2025', '40120000', Operation::CREDIT, 100.00, $eThirdParty);
		$this->write('2026', '40120000', Operation::DEBIT, 40.00, $eThirdParty);

		$this->assertEquals([[$eOperationFirst['id'], 60.00], [$eOperationSecond['id'], 60.00]], $this->identify($this->getDues()), 'la dette du même compte est réglée en partie, avant une plus ancienne sur un autre');

		// D'un compte à l'autre, seul le montant exact dit ce qui est réglé : un règlement partiel laisse la somme entière
		$this->clear();
		$eOperationFirst = $this->write('2025', '411DUE01', Operation::DEBIT, 100.00, $eThirdParty, date: '2025-03-01');
		$eOperationSecond = $this->write('2025', '411DUE01', Operation::DEBIT, 250.00, $eThirdParty, date: '2025-06-01');
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 30.00, $eThirdParty);
		$this->assertEquals([[$eOperationFirst['id'], 100.00], [$eOperationSecond['id'], 250.00]], $this->identify($this->getDues()), '30 réglés sur un autre compte ne disent pas quelle vente ils règlent');

		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 250.00, $eThirdParty);
		$this->assertEquals([[$eOperationFirst['id'], 100.00]], $this->identify($this->getDues()), 'la vente de 250 est réglée');

		// De vieux règlements d'un compte ne réduisent pas un achat récent de l'autre : ils soldent les sommes sans tiers du leur
		$this->clear();
		$eOperationPurchase = $this->write('2025', self::SUPPLIER, Operation::CREDIT, 227.69, $eThirdParty, date: '2025-12-31');
		$this->write('2024', '40110000', Operation::DEBIT, 36.52, $eThirdParty, date: '2024-01-30');
		$this->write('2024', '40110000', Operation::DEBIT, 10.80, $eThirdParty, date: '2024-04-30');
		$this->write('2024', '40110000', Operation::DEBIT, 10.80, $eThirdParty, date: '2024-07-24');
		$this->write('2024', '40110000', Operation::CREDIT, 23.94, date: '2024-02-19');
		$this->write('2024', '40110000', Operation::CREDIT, 34.18, date: '2024-03-14');

		$this->assertEquals([[$eOperationPurchase['id'], 227.69]], $this->identify($this->getDues()), 'l\'achat de 2025 reste entier, et le 40110000 est à zéro');

	}

	/** Le lettrage d'un exercice à l'engagement, ou d'un FEC, dit quelles lignes se soldent entre elles, quels que soient les montants. */
	public function testLetteredSumLeavesTheList(): void {

		$eThirdParty = self::thirdParty();

		$eOperationFirst = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 100.00, $eThirdParty, date: '2025-02-01');
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 250.00, $eThirdParty, date: '2025-03-01', lettering: 'AA');
		$this->write('2025', self::CUSTOMER, Operation::CREDIT, 150.00, $eThirdParty, date: '2025-04-01', lettering: 'AA');
		$this->write('2025', self::CUSTOMER, Operation::CREDIT, 100.00, $eThirdParty, date: '2025-05-01', lettering: 'AA');

		$this->assertEquals([[$eOperationFirst['id'], 100.00]], $this->identify($this->getDues()), 'la vente de 250 est réglée en deux fois, celle de 100 reste');

		// La même lettre sur un autre compte est un autre lettrage
		$this->clear();
		$eOperationFirst = $this->write('2025', '411DUE01', Operation::DEBIT, 80.00, $eThirdParty, date: '2025-02-01', lettering: 'AA');
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 80.00, $eThirdParty, date: '2025-03-01', lettering: 'AA');
		$this->write('2025', self::CUSTOMER, Operation::CREDIT, 80.00, $eThirdParty, date: '2025-04-01', lettering: 'AA');

		$this->assertEquals([[$eOperationFirst['id'], 80.00]], $this->identify($this->getDues()), 'la lettre ne vaut que dans son compte');

		// Une lettre partielle ne solde rien : le montant exact désigne la vente réglée
		$this->clear();
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 40.00, $eThirdParty, date: '2025-02-01');
		$eOperationPartial = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 100.00, $eThirdParty, date: '2025-03-01', lettering: 'aa', isLettered: FALSE);
		$this->write('2025', self::CUSTOMER, Operation::CREDIT, 40.00, $eThirdParty, date: '2025-04-01', lettering: 'aa', isLettered: FALSE);

		$this->assertEquals([[$eOperationPartial['id'], 100.00]], $this->identify($this->getDues()), 'la vente de 40 est réglée, celle de 100 reste entière');

		// La lettre pointe parfois l'à-nouveau, qui n'est pas lu : son règlement solde la vente qu'il reportait
		$this->clear();
		$this->write('2024', self::CUSTOMER, Operation::DEBIT, 250.00, $eThirdParty);
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 250.00, letter: JournalSetting::HASH_LETTER_FEC_IMPORT, date: '2025-01-01', isOpening: TRUE, lettering: 'AA');
		$this->write('2025', self::CUSTOMER, Operation::CREDIT, 250.00, $eThirdParty, date: '2025-04-01', lettering: 'AA');

		$this->assertEquals([], $this->getDues(), 'la vente de 2024 est réglée');

	}

	/**
	 * La créance saisie en 2025 et la même vente déclarée perdue en 2026 dans le logiciel : cette perte est une écriture
	 * entière, vente et perte, et la créance de 2025 est toujours au bilan. Passée en perte à la main, elle n'y est plus.
	 */
	public function testLostSaleDoesNotSettleThePreviousReceivable(): void {

		$eThirdParty = self::thirdParty();
		$hash = OperationLib::generateHash(JournalSetting::HASH_LETTER_IMPORT_SELLING);

		$eOperationReceivable = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 217.17, $eThirdParty);
		$this->write('2026', self::CUSTOMER, Operation::DEBIT, 217.17, $eThirdParty, hash: $hash);
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 217.17, $eThirdParty, hash: $hash);

		$dues = $this->getDues();
		$this->assertEquals([217.17], array_column($dues, 'total'), 'la créance de 2025 reste dans la liste');
		$this->assertEquals($eOperationReceivable['id'], $dues[0]['eOperation']['id'], 'c\'est bien elle');

		$hashLoss = OperationLib::generateHash(JournalSetting::HASH_LETTER_WRITE);
		$this->write('2026', '65400000', Operation::DEBIT, 217.17, $eThirdParty, hash: $hashLoss);
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 217.17, $eThirdParty, hash: $hashLoss);

		$this->assertEquals([], $this->getDues(), 'soldée par une perte au 654, elle n\'est plus à examiner');

	}

	/** Une reprise de cabinet laisse la créance sans tiers, et la banque importe son règlement avec un tiers. */
	public function testLineWithoutThirdParty(): void {

		$eThirdParty = self::thirdParty('Épicerie du décor');
		$eThirdPartyOther = self::thirdParty('Garage du décor');

		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 217.17);

		$dues = $this->getDues();
		$this->assertEquals([[NULL, ThirdPartyBalanceLib::CUSTOMER, self::CUSTOMER, 217.17]], $this->summarize($dues), 'une créance sans tiers est listée à son compte, que le compte collectif ne nomme pas');
		$this->assertTrue($dues[0]['eThirdParty']->empty(), 'sans tiers');

		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 200.00, $eThirdParty);
		$this->assertEquals([17.17], array_column($this->getDues(), 'total'), 'un règlement avec tiers la solde sur le même compte');

		// Le même compte, dans l'autre sens : la créance a un tiers, l'écriture qui la solde n'en a pas
		$this->clear();
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 217.17, $eThirdParty);
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 217.17);
		$this->assertEquals([], $this->getDues(), 'une écriture sans tiers solde la créance d\'un tiers');

		// Un autre compte
		$this->clear();
		$this->write('2025', '411DUE01', Operation::DEBIT, 217.17);
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 217.17, $eThirdParty);
		$this->assertEquals([217.17], array_column($this->getDues(), 'total'), 'un règlement sur un autre compte ne la solde pas');

		// Deux tiers
		$this->clear();
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 217.17, $eThirdParty);
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 217.17, $eThirdPartyOther);
		$this->assertEquals([['Épicerie du décor', ThirdPartyBalanceLib::CUSTOMER, self::CUSTOMER, 217.17]], $this->summarize($this->getDues()), 'le règlement d\'un autre client ne la solde pas');

	}

	/** Un FEC sans tiers met tous ses clients sur un même compte : le montant exact désigne la somme réglée avant les plus anciennes. */
	public function testExactAmountCrossesTheUnknownThirdParty(): void {

		$eThirdParty = self::thirdParty();

		$eOperationUnknown = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 95.00, date: '2025-11-20');
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 126.60, $eThirdParty, date: '2025-12-10');
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 126.60);

		$this->assertEquals([[$eOperationUnknown['id'], 95.00]], $this->identify($this->getDues()), 'un règlement sans tiers solde la vente du même montant');

		$this->clear();
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 217.17, date: '2025-11-20');
		$eOperationKnown = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 300.00, $eThirdParty, date: '2025-12-10');
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 217.17, $eThirdParty);

		$this->assertEquals([[$eOperationKnown['id'], 300.00]], $this->identify($this->getDues()), 'le règlement d\'un client solde la vente sans tiers du même montant');

		// La vente d'un client et une vente sans tiers du même montant : le règlement sans tiers va d'abord à celle du client
		$this->clear();
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 80.00, $eThirdParty, date: '2025-11-20');
		$eOperationUnknown = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 80.00, date: '2025-10-20');
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 80.00);

		$this->assertEquals([[$eOperationUnknown['id'], 80.00]], $this->identify($this->getDues()), 'la vente du client est réglée');

		// Le client règle d'abord sa propre vente, même sur un autre compte que celui où il paie
		$this->clear();
		$this->write('2025', '411DUE01', Operation::DEBIT, 100.00, $eThirdParty, date: '2025-10-01');
		$eOperationUnknown = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 100.00, date: '2025-11-01');
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 100.00, $eThirdParty);

		$this->assertEquals([[$eOperationUnknown['id'], 100.00]], $this->identify($this->getDues()), 'le client règle sa vente avant celle sans tiers');

		// Rien que des lignes sans tiers
		$this->clear();
		$eOperationOldest = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 45.00, date: '2025-05-22');
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 216.00, date: '2025-12-03');
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 216.00);

		$this->assertEquals([[$eOperationOldest['id'], 45.00]], $this->identify($this->getDues()), 'le règlement de 216 solde la vente de 216, pas une plus ancienne');

	}

	/** Une ligne sans tiers prend celui dont la fiche porte son compte, du bon côté : le solde des tiers fait de même. */
	public function testLineFindsItsThirdPartyByAccountNumber(): void {

		$eThirdParty = self::thirdParty('Épicerie du décor');

		// Sans build() : la saisie d'une fiche contrôle son numéro contre le plan, et ce compte n'est qu'au décor
		$eThirdParty['customerAccountNumber'] = '411DUE01';
		\thirdParty\ThirdParty::model()
			->select('customerAccountNumber')
			->update($eThirdParty);

		$this->write('2025', '411DUE01', Operation::DEBIT, 100.00);
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 40.00, $eThirdParty);

		$dues = $this->getDues();

		$this->assertEquals([
			['Épicerie du décor', ThirdPartyBalanceLib::CUSTOMER, '411DUE01', 100.00],
			['Épicerie du décor', ThirdPartyBalanceLib::CUSTOMER, self::CUSTOMER, 40.00],
		], $this->summarize($dues), 'les deux sommes sont au même tiers');
		$this->assertEquals([$dues[0]['key'], $dues[0]['key']], array_column($dues, 'key'), 'compté une fois');

	}

	/** L'à-nouveau reporte la somme sans la créer. Repris de la clôture ou saisi à la main, il ne l'ajoute pas une seconde fois. */
	public function testOpeningDoesNotCountTwice(): void {

		$eThirdParty = self::thirdParty();

		$openings = [
			'reporté par la clôture' => [JournalSetting::HASH_LETTER_RETAINED, TRUE, new JournalCode()],
			'apporté par un FEC' => [JournalSetting::HASH_LETTER_FEC_IMPORT, TRUE, new JournalCode()],
			'saisi à la main au journal de bilan' => [JournalSetting::HASH_LETTER_WRITE, FALSE, JournalCodeLib::getForBilan()->first()],
		];

		foreach($openings as $name => [$letter, $isOpening, $eJournalCode]) {

			$this->clear();

			$this->write('2024', self::CUSTOMER, Operation::DEBIT, 217.17, $eThirdParty);
			$this->write('2025', self::CUSTOMER, Operation::DEBIT, 217.17, letter: $letter, date: '2025-01-01', isOpening: $isOpening, eJournalCode: $eJournalCode);
			$this->write('2026', self::CUSTOMER, Operation::DEBIT, 217.17, letter: $letter, date: '2026-01-01', isOpening: $isOpening, eJournalCode: $eJournalCode);

			$this->assertEquals([[$eThirdParty['name'], ThirdPartyBalanceLib::CUSTOMER, self::CUSTOMER, 217.17]], $this->summarize($this->getDues()), $name.' : la vente de 2024, une fois');

			$this->write('2025', self::CUSTOMER, Operation::CREDIT, 217.17, $eThirdParty);
			$this->assertEquals([], $this->getDues(), $name.' : réglée en 2025, l\'à-nouveau de 2025 ne la fait pas revenir');

		}

	}

	/** Rien d'autre que ses à-nouveaux ne dit ce qui était dû avant le plus ancien exercice, y compris quand c'est lui qu'on clôture. */
	public function testOpeningOfTheOldestFinancialYear(): void {

		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 300.00, letter: JournalSetting::HASH_LETTER_FEC_IMPORT, date: '2025-01-01', isOpening: TRUE);
		$this->write('2025', self::CUSTOMER, Operation::CREDIT, 120.00, self::thirdParty());

		$this->assertEquals([180.00], array_column($this->getDues(), 'total'), 'les à-nouveaux de 2025, sans écriture en 2024, moins ce qui a été réglé');

		$this->clear();

		$this->write('2026', self::CUSTOMER, Operation::DEBIT, 300.00, letter: JournalSetting::HASH_LETTER_FEC_IMPORT, date: '2026-01-01', isOpening: TRUE);
		$this->write('2026', self::SUPPLIER, Operation::CREDIT, 45.00, letter: JournalSetting::HASH_LETTER_WRITE, date: '2026-01-01', eJournalCode: JournalCodeLib::getForBilan()->first());
		$this->write('2026', self::CUSTOMER, Operation::DEBIT, 999.00);

		$this->assertEquals([300.00, 45.00], array_column($this->getDues(), 'total'), 'les à-nouveaux de l\'exercice clôturé, repris ou saisis, et pas sa vente de l\'année');

	}

	/** Chaque côté a son plus ancien exercice : un achat de 2024 ne dit rien de ce que les clients devaient. */
	public function testOldestFinancialYearIsReadBySide(): void {

		$eThirdParty = self::thirdParty();

		$this->write('2024', self::SUPPLIER, Operation::CREDIT, 12.00, $eThirdParty, date: '2024-11-20');
		$this->write('2024', self::SUPPLIER, Operation::DEBIT, 12.00, $eThirdParty);
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 300.00, letter: JournalSetting::HASH_LETTER_FEC_IMPORT, date: '2025-01-01', isOpening: TRUE);

		$this->assertEquals([300.00], array_column($this->getDues(), 'total'), 'la créance que le FEC de 2025 reprend');

	}

	/** Saisie le premier jour au journal de bilan, une ligne reporte le solde du compte ou le reprend : son sens le dit. */
	public function testManualReversalIsNotAnOpening(): void {

		$eThirdParty = self::thirdParty();
		$eJournalCode = JournalCodeLib::getForBilan()->first();

		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 217.17, $eThirdParty);
		$this->write('2026', self::CUSTOMER, Operation::DEBIT, 217.17, letter: JournalSetting::HASH_LETTER_RETAINED, date: '2026-01-01', isOpening: TRUE);
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 217.17, $eThirdParty, date: '2026-01-01', eJournalCode: $eJournalCode);

		$this->assertEquals([], $this->getDues(), 'extournée à la main le 1er janvier, la vente n\'est plus due');

		// Une vente et une avance extournées ensemble : la première ligne ramène le compte à zéro, la seconde reste une extourne
		$eThirdPartyAdvance = self::thirdParty('Avance du décor');

		$this->clear();
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 300.00, $eThirdParty);
		$this->write('2025', self::CUSTOMER, Operation::CREDIT, 100.00, $eThirdPartyAdvance);
		$eOperationUnknown = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 100.00);
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 300.00, $eThirdParty, date: '2026-01-01', eJournalCode: $eJournalCode);
		$this->write('2026', self::CUSTOMER, Operation::DEBIT, 100.00, $eThirdPartyAdvance, date: '2026-01-01', eJournalCode: $eJournalCode);

		$this->assertEquals([[$eOperationUnknown['id'], 100.00]], $this->identify($this->getDues()), 'l\'avance extournée ne solde pas la vente de 100');

		// Reportée à la main en 2025, extournée à la main en 2026 : chaque exercice a son sens
		$this->clear();
		$this->write('2024', self::CUSTOMER, Operation::DEBIT, 300.00, $eThirdParty);
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 300.00, date: '2025-01-01', eJournalCode: $eJournalCode);
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 300.00, $eThirdParty, date: '2026-01-01', eJournalCode: $eJournalCode);

		$this->assertEquals([], $this->getDues(), 'reportée un an, puis extournée');

	}

	/** Une ouverture détaillée reporte des créances et des avances : aucune de ses lignes ne solde une vente. */
	public function testDetailedOpeningSettlesNothing(): void {

		$eThirdParty = self::thirdParty();
		$eThirdPartyAdvance = self::thirdParty('Avance du décor');
		$eJournalCode = JournalCodeLib::getForBilan()->first();

		$types = [
			'la créance en premier' => [Operation::DEBIT => 300.00, Operation::CREDIT => 200.00],
			'l\'avance en premier' => [Operation::CREDIT => 200.00, Operation::DEBIT => 300.00],
		];

		foreach($types as $order => $amounts) {

			$this->clear();
			$eOperation = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 300.00, $eThirdParty);
			$this->write('2025', self::CUSTOMER, Operation::CREDIT, 200.00, $eThirdPartyAdvance);

			foreach($amounts as $type => $amount) {
				$this->write('2026', self::CUSTOMER, $type, $amount, date: '2026-01-01', eJournalCode: $eJournalCode);
			}

			$this->assertEquals([[$eOperation['id'], 300.00]], $this->identify($this->getDues()), 'saisie à la main, '.$order);

		}

		// Reprise d'un FEC, l'ouverture est sûre : même contraire au solde du compte, elle n'est pas une extourne
		$this->clear();
		$eOperation = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 300.00, $eThirdParty);
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 200.00, letter: JournalSetting::HASH_LETTER_FEC_IMPORT, date: '2026-01-01', isOpening: TRUE);

		$this->assertEquals([[$eOperation['id'], 300.00]], $this->identify($this->getDues()), 'reprise d\'un FEC, une avance ne solde pas la vente');

		// Le solde reporté est celui d'avant l'exercice : une vente du 1er janvier enregistrée avant l'ouverture n'y est pas
		$this->clear();
		$eOperation = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 50.00, $eThirdParty);
		$this->write('2025', self::CUSTOMER, Operation::CREDIT, 200.00, $eThirdPartyAdvance);
		$this->write('2026', self::CUSTOMER, Operation::DEBIT, 400.00, self::thirdParty('Client de janvier'), date: '2026-01-01');
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 150.00, date: '2026-01-01', eJournalCode: $eJournalCode);

		$this->assertEquals([[$eOperation['id'], 50.00]], $this->identify($this->getDues()), 'une vente du même jour ne change pas le sens de l\'ouverture');

		// Le sens se lit sur le compte de la ligne, pas sur celui des autres comptes du même côté
		$this->clear();
		$eOperation = $this->write('2025', self::CUSTOMER, Operation::DEBIT, 500.00, $eThirdParty);
		$eOperationOther = $this->write('2025', '411DUE01', Operation::DEBIT, 50.00, self::thirdParty('Vente du décor'));
		$this->write('2025', '411DUE01', Operation::CREDIT, 150.00, $eThirdPartyAdvance);
		$this->write('2026', self::CUSTOMER, Operation::DEBIT, 500.00, date: '2026-01-01', eJournalCode: $eJournalCode);
		$this->write('2026', '411DUE01', Operation::CREDIT, 100.00, date: '2026-01-01', eJournalCode: $eJournalCode);

		$dues = $this->identify($this->getDues());
		sort($dues);

		$this->assertEquals([[$eOperation['id'], 500.00], [$eOperationOther['id'], 50.00]], $dues, 'chaque compte a son ouverture');

	}

	/** Une vente constatée le 31 décembre 2025, extournée à l'ouverture, puis constatée de nouveau : rien ne reste de 2025. */
	public function testReversedAccrualIsNotAnOpening(): void {

		$eThirdParty = self::thirdParty();

		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 59.40, $eThirdParty, letter: JournalSetting::HASH_LETTER_ACCRUAL, date: '2025-12-31');
		$this->write('2026', self::CUSTOMER, Operation::DEBIT, 59.40, letter: JournalSetting::HASH_LETTER_RETAINED, date: '2026-01-01', isOpening: TRUE);
		$this->write('2026', self::CUSTOMER, Operation::CREDIT, 59.40, letter: JournalSetting::HASH_LETTER_RETAINED, date: '2026-01-01');

		$this->assertEquals([], $this->getDues(), 'l\'extourne sans tiers solde la créance constatée');

		$this->write('2026', self::CUSTOMER, Operation::DEBIT, 59.40, $eThirdParty, letter: JournalSetting::HASH_LETTER_ACCRUAL, date: '2026-12-31');
		$this->assertEquals([], $this->getDues(), 'constatée de nouveau, c\'est une somme de 2026');

		// Un avoir constaté : son extourne va dans le sens du solde du compte, comme irait un à-nouveau
		$this->clear();
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 500.00, $eThirdParty);
		$this->write('2025', self::CUSTOMER, Operation::CREDIT, 59.40, $eThirdParty, letter: JournalSetting::HASH_LETTER_ACCRUAL, date: '2025-12-31');
		$this->write('2026', self::CUSTOMER, Operation::DEBIT, 440.60, letter: JournalSetting::HASH_LETTER_RETAINED, date: '2026-01-01', isOpening: TRUE);
		$this->write('2026', self::CUSTOMER, Operation::DEBIT, 59.40, $eThirdParty, letter: JournalSetting::HASH_LETTER_RETAINED, date: '2026-01-01');

		$this->assertEquals([500.00], array_column($this->getDues(), 'total'), 'l\'avoir extourné, la vente de 500 est due en entier');

	}

	/** Le livre des recettes n'a pas de comptes de tiers : la lecture s'arrête à lui, et reprend après. */
	public function testCashReceiptsYearStopsTheReading(): void {

		$this->write('2024', self::CUSTOMER, Operation::DEBIT, 80.00);
		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 217.17);
		$this->assertEquals([80.00, 217.17], array_column($this->getDues(), 'total'), 'les deux exercices se lisent');

		$this->applyRegime($this->financialYearByYear('2025'), \financialYear\FinancialYear::CASH_RECEIPTS, TRUE);
		$this->assertEquals([], $this->getDues(), '2025 au livre, rien ne se lit au-delà');

	}

	/** Un exercice à l'engagement tient les mêmes comptes : ce qu'il laisse dû l'est encore quand on passe en trésorerie. */
	public function testAccrualYearIsRead(): void {

		$this->applyRegime($this->financialYearByYear('2025'), \financialYear\FinancialYear::ACCOUNTING, TRUE, \financialYear\FinancialYear::ACCRUAL);

		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 217.17);

		$this->assertEquals([217.17], array_column($this->getDues(), 'total'), 'la créance de l\'exercice à l\'engagement');

	}

	/** La clôture lit déjà le plan, les exercices et les journaux : la liste ajoute ses écritures et ses tiers. */
	public function testQueries(): void {

		$this->write('2025', self::CUSTOMER, Operation::DEBIT, 217.17, self::thirdParty());
		$this->write('2025', self::SUPPLIER, Operation::CREDIT, 45.00);
		$this->write('2026', self::SUPPLIER, Operation::CREDIT, 45.00, date: '2026-01-01', eJournalCode: JournalCodeLib::getForBilan()->first());

		$eFinancialYear = $this->financialYearByYear('2026');
		$cAccount = \account\AccountLib::deferred($this->eStructure, $eFinancialYear);

		$this->assertEquals(2, $this->countQueries(fn() => ThirdPartyBalanceLib::getDuePrevious($eFinancialYear, $cAccount)), 'les écritures, puis les tiers');

		$eFinancialYear['accountingType'] = \financialYear\FinancialYear::ACCRUAL;
		$this->assertEquals(0, $this->countQueries(fn() => ThirdPartyBalanceLib::getDuePrevious($eFinancialYear, $cAccount)), 'rien à l\'engagement');

	}

	/** La liste à la clôture de 2026, ou de l'exercice donné. */
	private function getDues(\financialYear\FinancialYear $eFinancialYear = new \financialYear\FinancialYear()): array {

		if($eFinancialYear->empty()) {
			$eFinancialYear = $this->financialYearByYear('2026');
		}

		return ThirdPartyBalanceLib::getDuePrevious($eFinancialYear, \account\AccountLib::deferred($this->eStructure, $eFinancialYear));

	}

	private function summarize(array $dues): array {
		return array_map(fn(array $due) => [$due['name'], $due['side'], $due['accounts'][0], $due['total']], $dues);
	}

	/** @return list<array{0: int, 1: float}> L'écriture de chaque somme et ce qui en reste dû */
	private function identify(array $dues): array {
		return array_map(fn(array $due) => [$due['eOperation']['id'], $due['total']], $dues);
	}

	/** Chaque cas d'une boucle repart sans ligne de tiers : la transaction du test rend F1 comme elle était. */
	private function clear(): void {

		Operation::model()
			->whereFinancialYear('IN', \financialYear\FinancialYearLib::getAll())
			->delete();

	}

	/**
	 * Une ligne d'écriture. Sans build() : 2024 et 2025 sont clos, et la saisie n'écrit ni à-nouveau, ni extourne, ni
	 * ligne reprise d'un FEC.
	 */
	private function write(
		string $year, string $accountLabel, string $type, float $amount, \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty(),
		string $letter = JournalSetting::HASH_LETTER_WRITE, ?string $hash = NULL, ?string $date = NULL, bool $isOpening = FALSE, JournalCode $eJournalCode = new JournalCode(),
		?string $lettering = NULL, bool $isLettered = TRUE
	): Operation {

		$eOperation = new Operation([
			'financialYear' => $this->financialYearByYear($year),
			'journalCode' => $eJournalCode,
			'accountNumber' => substr($accountLabel, 0, 3),
			'accountLabel' => $accountLabel,
			'thirdParty' => $eThirdParty,
			'date' => $date ?? $year.'-12-20',
			'occurredAt' => $date ?? $year.'-12-20',
			'description' => 'Vente du décor',
			'document' => 'D-1',
			'documentDate' => $date ?? $year.'-12-20',
			'amount' => $amount,
			'type' => $type,
			'hash' => $hash ?? OperationLib::generateHash($letter),
			'isOpening' => $isOpening,
			'lettering' => $lettering,
			'letteredAt' => ($lettering !== NULL and $isLettered) ? $year.'-12-31' : NULL,
			'createdBy' => \user\ConnectionLib::getOnline(),
		]);

		Operation::model()->insert($eOperation);

		return $eOperation;

	}

}
?>
