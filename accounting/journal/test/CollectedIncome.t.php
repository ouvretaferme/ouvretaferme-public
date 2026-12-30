<?php
namespace journal;

/**
 * Les recettes d'un micro-BA à la date de leur encaissement (`CollectedIncomeLib`).
 *
 * Chaque cas écrit ses groupes d'écritures, puis lit les recettes de l'année comme le feront le livre-journal, qui retire
 * les lignes remplacées par leur identifiant, et le seuil, qui les soustrait par exercice, compte et année
 * (`getReceipts()`) : les deux doivent rendre le même total. Les montants attendus sont calculés à la main dans chaque
 * cas ; sauf mention contraire, une vente vaut 120,00 TTC, soit 100,00 hors taxes chez un assujetti et 120,00 sinon.
 *
 * Le décor vit à des années lointaines, qu'aucun exercice de F1 ne touche : la première année de chaque passage est
 * précédée d'un trou, qui fait oublier les créances des autres.
 *
 * Lancement : dev/test package=journal file=CollectedIncome
 */
class CollectedIncomeTest extends MicroBookFixtureTest {

	const DESCRIPTION = 'Écriture du décor des encaissements';

	const D = Operation::DEBIT;
	const C = Operation::CREDIT;

	const CASH = \financialYear\FinancialYear::CASH;
	const ACCRUAL = \financialYear\FinancialYear::ACCRUAL;

	const YEAR_FIRST = 2700;

	/** L'année du passage en cours : chacune laisse un trou derrière elle */
	private int $year;

	public function setUp(): void {

		parent::setUp();

		// Les exercices d'une méthode sont annulés avec elle : les suivants reprennent les mêmes années, sans jamais approcher de 9999
		$this->year = self::YEAR_FIRST;

	}

	private function createFinancialYear(int $year, bool $hasVat, string $accountingType = self::ACCRUAL, string $accountingMode = \financialYear\FinancialYear::ACCOUNTING, string $taxSystem = \financialYear\FinancialYear::MICRO_BA): \financialYear\FinancialYear {

		// Sans build() ni plan de comptes : la lecture prend une vente sans compte au plan pour une vente agricole
		$eFinancialYear = new \financialYear\FinancialYear([
			'startDate' => $year.'-01-01',
			'endDate' => $year.'-12-31',
			'status' => \financialYear\FinancialYear::OPEN,
			'taxSystem' => $taxSystem,
			'accountingMode' => $accountingMode,
			'accountingType' => $accountingType,
			'plan' => \financialYear\FinancialYear::AGRICULTURAL,
			'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL,
			// SPECIAL(user) ne se peuple pas hors session web
			'createdBy' => \user\User::model()->select(['id'])->sort(['id' => SORT_ASC])->get(),
		]);

		\financialYear\FinancialYear::model()->insert($eFinancialYear);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$this->applyRegime($eFinancialYear, $accountingMode, $hasVat, $accountingType);

		return $eFinancialYear;

	}

	/** Deux exercices qui se suivent, en comptabilité, après un trou. */
	private function createFinancialYears(bool $hasVat, string $typeBefore = self::ACCRUAL, string $typeAfter = self::ACCRUAL): array {

		$this->year += 10;

		return [$this->createFinancialYear($this->year, $hasVat, $typeBefore), $this->createFinancialYear($this->year + 1, $hasVat, $typeAfter)];

	}

	/**
	 * Écrit un groupe d'écritures et rend son empreinte.
	 *
	 * @param array $lines Une ligne par écriture : compte, sens, montant, puis au besoin pièce, tiers et lettre
	 */
	private function write(\financialYear\FinancialYear $eFinancialYear, string $date, array $lines, string $letter = JournalSetting::HASH_LETTER_WRITE, bool $isOpening = FALSE): string {

		$hash = OperationLib::generateHash($letter);

		foreach($lines as $line) {

			[$accountLabel, $type, $amount] = $line;

			// Sans build() : le décor veut des écritures que la saisie refuserait, un groupe d'un seul compte ou déséquilibré comme en porte le FEC d'un cabinet, et leurs lettres
			$eOperation = new Operation([
				'financialYear' => $eFinancialYear,
				'date' => $date,
				'accountNumber' => substr($accountLabel, 0, 3),
				'accountLabel' => \account\AccountLabelLib::pad($accountLabel),
				'journalCode' => JournalCodeLib::askByCode(JournalSetting::JOURNAL_CODE_OD),
				'hash' => $hash,
				'description' => self::DESCRIPTION,
				'type' => $type,
				'amount' => $amount,
				'isOpening' => $isOpening,
				'document' => $line[3] ?? NULL,
				'thirdParty' => $line[4] ?? new \thirdParty\ThirdParty(),
				'lettering' => $line[5] ?? NULL,
				'occurredAt' => $date,
			]);

			Operation::model()->insert($eOperation);

		}

		return $hash;

	}

	/** Une vente au compte d'un client, son hors taxes calculé d'un TTC à 20 % chez un assujetti. */
	private function sell(\financialYear\FinancialYear $eFinancialYear, string $date, float $amount, bool $hasVat, ?string $document = NULL, \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty(), ?string $lettering = NULL, string $customer = '411'): string {

		$vat = $hasVat ? round($amount / 6, 2) : 0.0;

		return $this->write($eFinancialYear, $date, [
			[$customer, self::D, $amount, $document, $eThirdParty, $lettering],
			['701', self::C, round($amount - $vat, 2), $document, $eThirdParty],
			...($hasVat ? [['44571', self::C, $vat, $document, $eThirdParty]] : []),
		]);

	}

	private function pay(\financialYear\FinancialYear $eFinancialYear, string $date, float $amount, ?string $document = NULL, \thirdParty\ThirdParty $eThirdParty = new \thirdParty\ThirdParty(), ?string $lettering = NULL, string $customer = '411'): string {

		return $this->write($eFinancialYear, $date, [
			['512', self::D, $amount],
			[$customer, self::C, $amount, $document, $eThirdParty, $lettering],
		], JournalSetting::HASH_LETTER_CASHFLOW);

	}

	/** Range un compte dans une catégorie annexe, qu'il soit déjà au plan de l'exercice ou non. */
	private function setIncomeCategory(string $class, \financialYear\FinancialYear $eFinancialYear, string $incomeCategory): void {

		$this->createAccount($class, $eFinancialYear, $incomeCategory);

		// Sans build() : la catégorie se pose au formulaire du plan, que ce cas n'éprouve pas
		\account\Account::model()
			->whereFinancialYear($eFinancialYear)
			->whereClass($class)
			->update(['incomeCategory' => $incomeCategory]);

		$this->forget();

	}

	private function getLines(\financialYear\FinancialYear ...$financialYears): array {

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

		$cFinancialYear = new \Collection();

		foreach($financialYears as $eFinancialYear) {
			$cFinancialYear[$eFinancialYear['id']] = $eFinancialYear;
		}

		return CollectedIncomeLib::getLines($cFinancialYear);

	}

	/**
	 * Les recettes de chaque exercice : sa classe 7 et l'écart de règlement du cahier, hors des groupes de l'ouverture et de
	 * la clôture, moins ce que les encaissements remplacent, plus les encaissements.
	 */
	private function getReceipts(string $label, array $lines, \financialYear\FinancialYear ...$financialYears): array {

		$receipts = [];

		foreach($financialYears as $eFinancialYear) {

			$cOperation = Operation::model()
				->select(['id', 'accountLabel', 'type', 'amount'])
				->whereFinancialYear($eFinancialYear)
				->where('(m1.accountLabel LIKE "7%" OR '.IncomeBookLib::getCashGapSql().')')
				->where('RIGHT(m1.hash, 1) NOT IN ("'.implode('", "', CollectedIncomeLib::HASH_LETTERS_EXCLUDED).'")')
				->getCollection(index: 'id');

			$isYear = fn(array $line) => $line['eFinancialYear']->is($eFinancialYear);
			$added = array_filter($lines['added'], $isYear);
			$replaced = array_filter($lines['replaced'], $isYear);

			$byId = 0.0;
			$byAccount = [];

			foreach($cOperation as $eOperation) {
				if(in_array($eOperation['id'], array_column($replaced, 'id'), TRUE) === FALSE) {
					$byId -= $eOperation->getSignedAmount();
				}
				$byAccount[$eOperation['accountLabel']] = ($byAccount[$eOperation['accountLabel']] ?? 0.0) - $eOperation->getSignedAmount();
			}

			foreach($replaced as $line) {
				$byAccount[$line['accountLabel']] -= $line['amount'];
			}

			foreach($added as $line) {
				$byId += $line['amount'];
				$byAccount[$line['accountLabel']] = ($byAccount[$line['accountLabel']] ?? 0.0) + $line['amount'];
			}

			$this->assertEquals(round($byId, 2), round(array_sum($byAccount), 2), $label.' : retirer par identifiant ou par compte rend le même total');

			$receipts[] = round($byId, 2);

		}

		return $receipts;

	}

	private function assertReceipts(array $expected, string $label, \financialYear\FinancialYear ...$financialYears): array {

		$lines = $this->getLines(...$financialYears);

		$this->assertEquals($expected, $this->getReceipts($label, $lines, ...$financialYears), $label.' : les recettes de chaque année');

		return $lines;

	}

	/**
	 * Écrit les pièces de deux exercices et contrôle tout ce qui s'en lit : les recettes de chaque année, ce qui est à
	 * vérifier, compté ou non, et ce qui reste dû à la fin de chaque année. Toutes années réunies, les ventes d'un compte ne comptent
	 * jamais plus que leur hors taxes, sauf pour ce que la banque a payé et qui s'affiche à vérifier.
	 *
	 * @param array $entries Une pièce par ligne : 0 pour le premier exercice ou 1 pour le suivant, mois et jour, écritures de `write()`
	 */
	private function assertEntries(string $label, array $entries, array $receipts, array $unpaid = [], float $toCheck = 0.0, float $toCheckPaid = 0.0, float $toCheckCounted = 0.0): array {

		$financialYears = $this->createFinancialYears(TRUE);

		foreach($entries as [$position, $day, $lines]) {
			$this->write($financialYears[$position], ($this->year + $position).'-'.$day, $lines);
		}

		$lines = $this->assertReceipts($receipts, $label, ...$financialYears);

		$this->assertEquals($unpaid, $this->getUnpaid($lines), $label.' : ce qui reste dû');
		$this->assertEquals([$toCheck, $toCheckPaid, $toCheckCounted], [$this->sumAmounts($lines['toCheck']), $this->sumAmounts($lines['toCheckPaid']), $this->sumAmounts($lines['toCheckCounted'])], $label.' : à vérifier, reçu, payé et déjà compté');

		$sold = [];

		foreach(array_merge(...array_column($entries, 2)) as [$account, $type, $amount]) {
			if($account[0] === '7' and $type === self::C) {
				$accountLabel = \account\AccountLabelLib::pad($account);
				$sold[$accountLabel] = ($sold[$accountLabel] ?? 0.0) + $amount;
			}
		}

		$exceeded = 0.0;

		foreach($sold as $accountLabel => $amount) {
			$exceeded += max($this->sumAmounts(array_filter($lines['added'], fn(array $line) => $line['accountLabel'] === (string)$accountLabel)) - $amount, 0.0);
		}

		$this->assertTrue($exceeded <= $toCheckPaid + 0.01, $label.' : une vente ne compte jamais plus que son hors taxes');

		// La scène suivante reprend les mêmes clients et le même compte collectif : un remboursement y rendrait ces règlements
		foreach($financialYears as $eFinancialYear) {
			Operation::model()
				->whereFinancialYear($eFinancialYear)
				->delete();
		}

		return $lines;

	}

	private function sumAmounts(array $lines): float {
		return round(array_sum(array_column($lines, 'amount')), 2);
	}

	/** Ce qui reste dû à la fin de chaque année. */
	private function getUnpaid(array $lines): array {

		$unpaid = [];

		foreach($lines['unpaid'] as $line) {
			$unpaid[$line['year'] - $this->year] = round(($unpaid[$line['year'] - $this->year] ?? 0.0) + $line['amount'], 2);
		}

		return $unpaid;

	}

	/** Les deux passages d'une tenue à l'autre, assujetti ou non. Les années de même tenue sont à `testInvoicePaidNextYear()`. */
	private function eachTenure(\Closure $scenario): void {

		foreach([[self::ACCRUAL, self::CASH], [self::CASH, self::ACCRUAL]] as [$typeBefore, $typeAfter]) {

			foreach([TRUE, FALSE] as $hasVat) {
				$scenario($hasVat, $typeBefore, $typeAfter, $typeBefore.' puis '.$typeAfter.', '.($hasVat ? 'assujetti' : 'non assujetti'));
			}

		}

	}

	/**
	 * En trésorerie, la vente saisie à la main au compte du client compte à ce que la caisse en a reçu, chaque année pour sa part, et
	 * reste due au 31 décembre tant qu'elle n'est pas payée.
	 */
	public function testInvoicePaidNextYearInCash(): void {

		foreach([TRUE, FALSE] as $hasVat) {
			foreach(['client nommé' => $this->createThirdParty(), 'sans nom' => new \thirdParty\ThirdParty()] as $customer => $eThirdParty) {

				$ht = $hasVat ? 100.0 : 120.0;

				foreach([
					'réglée l\'année suivante' => [[], [120.0], [0.0, $ht], [0 => $ht]],
					'réglée en deux fois' => [[60.0], [60.0], [$ht / 2, $ht / 2], [0 => $ht / 2]],
					'jamais réglée' => [[], [], [0.0, 0.0], [0 => $ht, 1 => $ht]],
				] as $settlement => [$paidBefore, $paidAfter, $receipts, $unpaid]) {

					$label = ($hasVat ? 'avec' : 'sans').' TVA, '.$customer.', '.$settlement;
					$getReceipt = fn(float $amount) => [['531', self::D, $amount], ['411', self::C, $amount, 'F1', $eThirdParty]];

					$this->assertReversable($label, $hasVat, [
						[0, '06-10', JournalSetting::HASH_LETTER_WRITE, FALSE, $this->getSoldLines($hasVat, ['411', self::D, 120.0, 'F1', $eThirdParty], 100.0, '44571')],
						...array_map(fn(float $amount) => [0, '09-10', JournalSetting::HASH_LETTER_CASH_LEDGER, FALSE, $getReceipt($amount)], $paidBefore),
						...array_map(fn(float $amount) => [1, '02-10', JournalSetting::HASH_LETTER_CASH_LEDGER, FALSE, $getReceipt($amount)], $paidAfter),
					], $receipts, $unpaid);

				}

			}
		}

	}

	/**
	 * Comptée à sa facture, la vente de décembre serait déclarée un an trop tôt, et son règlement de janvier nulle part. Le
	 * livre des recettes écrit la même vente à son encaissement : le même total, sans rien remplacer.
	 */
	public function testInvoicePaidNextYear(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$ht = $hasVat ? 100.0 : 120.0;
			$isBook = ($accountingMode === \financialYear\FinancialYear::CASH_RECEIPTS);

			foreach($isBook ? [[self::CASH, self::CASH]] : [[self::CASH, self::CASH], [self::ACCRUAL, self::ACCRUAL], [self::ACCRUAL, self::CASH], [self::CASH, self::ACCRUAL]] as [$typeBefore, $typeAfter]) {

				$label = $accountingMode.', '.$typeBefore.' puis '.$typeAfter.', '.($hasVat ? 'assujetti' : 'non assujetti');

				$this->year += 10;
				$eFinancialYearBefore = $this->createFinancialYear($this->year, $hasVat, $typeBefore, $accountingMode);
				$eFinancialYearAfter = $this->createFinancialYear($this->year + 1, $hasVat, $typeAfter, $accountingMode);

				if($isBook) {
					$this->write($eFinancialYearAfter, ($this->year + 1).'-01-15', [['701', self::C, $ht]]);
				} else {
					$eThirdParty = $this->createThirdParty();
					$this->sell($eFinancialYearBefore, $this->year.'-12-10', 120.0, $hasVat, 'F1', $eThirdParty);
					$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-15', 120.0, 'F1', $eThirdParty);
				}

				$lines = $this->assertReceipts([0.0, $ht], $label, $eFinancialYearBefore, $eFinancialYearAfter);

				$this->assertEquals($isBook ? 0 : 1, count($lines['replaced']), $label.' : la vente au compte d\'un client est remplacée, celle du livre jamais');
				$this->assertEquals($isBook ? [] : [0 => $ht], $this->getUnpaid($lines), $label.' : due au 31 décembre, plus l\'année d\'après');

			}

		});

	}

	/** 48,00 en décembre et 72,00 en janvier : 40,00 et 60,00. Trois règlements de 100,00 redonnent la vente au centime. */
	public function testPartialSettlements(): void {

		$this->eachTenure(function(bool $hasVat, string $typeBefore, string $typeAfter, string $label) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears($hasVat, $typeBefore, $typeAfter);

			$eThirdParty = $this->createThirdParty();
			$this->sell($eFinancialYearBefore, $this->year.'-11-10', 120.0, $hasVat, NULL, $eThirdParty);
			$this->pay($eFinancialYearBefore, $this->year.'-12-10', 48.0, NULL, $eThirdParty);
			$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-10', 72.0, NULL, $eThirdParty);

			$this->assertReceipts($hasVat ? [40.0, 60.0] : [48.0, 72.0], $label, $eFinancialYearBefore, $eFinancialYearAfter);

		});

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		// 100,00 TTC en deux ventes : 47,39 à 5,5 % (2,61) et 41,67 à 20 % (8,33)
		$eThirdParty = $this->createThirdParty();
		$this->write($eFinancialYearBefore, $this->year.'-11-10', [
			['411', self::D, 100.0, 'F2', $eThirdParty], ['701', self::C, 47.39], ['44571', self::C, 2.61], ['706', self::C, 41.67], ['44571', self::C, 8.33],
		]);

		foreach([33.33, 33.33, 33.34] as $position => $amount) {
			$this->pay($eFinancialYearBefore, $this->year.'-12-0'.($position + 1), $amount, 'F2', $eThirdParty);
		}

		$lines = $this->assertReceipts([89.06, 0.0], 'trois règlements', $eFinancialYearBefore, $eFinancialYearAfter);
		// 47,39 × 33,33 / 100 = 15,80, puis 31,59 × 33,33 / 66,67 = 15,79, puis le reste, 15,80
		$this->assertEquals([15.80, 13.89, 15.79, 13.89, 15.80, 13.89], array_column($lines['added'], 'amount'), 'chaque règlement prend sa part de chaque ligne, le dernier le reste');

	}

	/**
	 * Une avance de 30,00 en décembre, puis en janvier une facture de 49,56 TTC et 45,38 hors taxes, dont 19,56 à payer :
	 * 27,47 l'année de l'avance et 17,91 l'année du solde, 45,38 en tout, que l'avance soit entrée TVA comprise au 4191, avec
	 * sa TVA à côté, ou par une facture d'acompte réglée au 411, et que la facture la reprenne dans sa pièce ou à part.
	 */
	public function testAdvance(): void {

		foreach(['TVA comprise', 'TVA à côté', 'facture d\'acompte', 'reprise à part'] as $form) {

			foreach([[self::ACCRUAL, self::ACCRUAL], [self::CASH, self::CASH]] as [$typeBefore, $typeAfter]) {

				[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE, $typeBefore, $typeAfter);

				$label = $form.', '.$typeBefore;
				$isNet = in_array($form, ['TVA à côté', 'facture d\'acompte'], TRUE);
				$eThirdParty = $this->createThirdParty();

				if($form === 'facture d\'acompte') {
					$this->write($eFinancialYearBefore, $this->year.'-12-01', [['411', self::D, 30.0, 'A1', $eThirdParty], ['4191', self::C, 27.47, 'A1', $eThirdParty], ['44571', self::C, 2.53]]);
					$this->pay($eFinancialYearBefore, $this->year.'-12-05', 30.0, 'A1', $eThirdParty);
				} else {
					$this->write($eFinancialYearBefore, $this->year.'-12-05', $isNet ?
						[['512', self::D, 30.0], ['4191', self::C, 27.47, 'A1', $eThirdParty], ['44571', self::C, 2.53]] :
						[['512', self::D, 30.0], ['4191', self::C, 30.0, 'A1', $eThirdParty]]);
				}

				// La facture n'est pas encore écrite : l'avance compte déjà, TVA comprise quand rien ne dit sa taxe
				$this->assertReceipts([$isNet ? 27.47 : 30.0], $label.', avant la facture', $eFinancialYearBefore);

				if($form === 'reprise à part') {
					$this->write($eFinancialYearAfter, ($this->year + 1).'-01-11', [['4191', self::D, 30.0, 'A1', $eThirdParty], ['411', self::C, 30.0, 'F3', $eThirdParty]]);
				}

				$this->write($eFinancialYearAfter, ($this->year + 1).'-01-10', ($form === 'reprise à part') ? [
					['411', self::D, 49.56, 'F3', $eThirdParty], ['701', self::C, 45.38], ['44571', self::C, 4.18],
				] : [
					['411', self::D, 19.56, 'F3', $eThirdParty], ['701', self::C, 45.38], ['44571', self::C, 4.18],
					...($isNet ? [['4191', self::D, 27.47, 'A1', $eThirdParty], ['44571', self::D, 2.53]] : [['4191', self::D, 30.0, 'A1', $eThirdParty]]),
				]);
				$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-20', 19.56, 'F3', $eThirdParty);

				$lines = $this->assertReceipts([27.47, 17.91], $label, $eFinancialYearBefore, $eFinancialYearAfter);

				$this->assertEquals([], $lines['toCheck'], $label.' : la reprise de l\'avance retrouve l\'avance');
				$this->assertEquals([], $this->getUnpaid($lines), $label.' : rien ne reste dû');

			}

		}

	}

	/**
	 * La pièce que l'import écrit pour une facture de janvier déjà payée en décembre, en partie ou en entier : le client y est
	 * au débit pour le total, puis au crédit de l'avance reprise, et la taxe de l'avance y passe par le 44587, que celle de la
	 * facture soit collectée ou en attente au 44588. 30,00 reçus sur 49,56 comptent 27,47 en décembre, et 49,56 en comptent 45,38.
	 */
	public function testInvoicePaidInAdvance(): void {

		foreach(['44571', '44588'] as $vatAccount) {

			foreach([[30.0, 2.53, [27.47, 17.91]], [49.56, 4.18, [45.38, 0.0]]] as [$advance, $vat, $expected]) {

				[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

				$label = $advance.' reçus d\'avance, TVA de la facture au '.$vatAccount;
				$eThirdParty = $this->createThirdParty();

				$this->write($eFinancialYearBefore, $this->year.'-12-15', [
					['512', self::D, $advance], ['4191', self::C, $advance, 'V1', $eThirdParty], ['44587', self::D, $vat], ['44571', self::C, $vat],
				]);
				$this->assertReceipts([$expected[0]], $label.', avant la facture', $eFinancialYearBefore);

				$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', [
					['411', self::D, 49.56, 'F3', $eThirdParty], ['701', self::C, 45.38, 'F3', $eThirdParty], [$vatAccount, self::C, 4.18, 'F3', $eThirdParty],
					['4191', self::D, $advance, 'F3', $eThirdParty], ['44587', self::C, $vat, 'F3', $eThirdParty], [$vatAccount, self::D, $vat, 'F3', $eThirdParty], ['411', self::C, $advance, 'F3', $eThirdParty],
				]);

				$left = round(49.56 - $advance, 2);
				$lines = $this->getLines($eFinancialYearBefore, $eFinancialYearAfter);

				$this->assertEquals($left > 0.0 ? [1 => 17.91] : [], $this->getUnpaid($lines), $label.' : seul le solde reste dû');

				if($left > 0.0) {
					$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-20', $left, 'F3', $eThirdParty);
				}

				$lines = $this->assertReceipts($expected, $label, $eFinancialYearBefore, $eFinancialYearAfter);

				$this->assertEquals([], $lines['toCheck'], $label.' : la facture retrouve son avance');

			}

		}

	}

	/** Une facture qui reprend une avance qu'aucune écriture n'a reçue : sa part de la vente se signale, elle ne disparaît pas. */
	public function testAdvanceNeverReceived(): void {

		[$eFinancialYearBefore] = $this->createFinancialYears(FALSE);

		$eThirdParty = $this->createThirdParty();
		$this->write($eFinancialYearBefore, $this->year.'-03-10', [['4191', self::D, 30.0, 'A1', $eThirdParty], ['411', self::D, 90.0, 'F1', $eThirdParty], ['701', self::C, 120.0]]);
		$this->pay($eFinancialYearBefore, $this->year.'-03-20', 90.0, 'F1', $eThirdParty);

		$lines = $this->assertReceipts([90.0], 'avance inconnue', $eFinancialYearBefore);
		$this->assertEquals(30.0, $this->sumAmounts($lines['toCheck']), 'la reprise de l\'avance est à vérifier');

	}

	/**
	 * Un avoir de 24,00 sur une vente due : le client paie 96,00, soit 80,00. Sur une vente payée puis remboursée l'année
	 * d'après : 100,00 la première année, 20,00 en moins la seconde.
	 */
	public function testCreditNote(): void {

		$this->eachTenure(function(bool $hasVat, string $typeBefore, string $typeAfter, string $label) {

			$creditNote = $hasVat ? [['701', self::D, 20.0], ['44571', self::D, 4.0]] : [['701', self::D, 24.0]];

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears($hasVat, $typeBefore, $typeAfter);

			$eThirdParty = $this->createThirdParty();
			$this->sell($eFinancialYearBefore, $this->year.'-11-10', 120.0, $hasVat, NULL, $eThirdParty);
			$this->write($eFinancialYearBefore, $this->year.'-11-20', [...$creditNote, ['411', self::C, 24.0, NULL, $eThirdParty]]);
			$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-10', 96.0, NULL, $eThirdParty);

			$lines = $this->assertReceipts([0.0, $hasVat ? 80.0 : 96.0], $label.', avoir sur une vente due', $eFinancialYearBefore, $eFinancialYearAfter);
			$this->assertEquals([0 => $hasVat ? 80.0 : 96.0], $this->getUnpaid($lines), $label.' : l\'avoir a soldé sa part');

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears($hasVat, $typeBefore, $typeAfter);

			$eThirdParty = $this->createThirdParty();
			$this->sell($eFinancialYearBefore, $this->year.'-11-10', 120.0, $hasVat, NULL, $eThirdParty);
			$this->pay($eFinancialYearBefore, $this->year.'-11-15', 120.0, NULL, $eThirdParty);
			$this->write($eFinancialYearAfter, ($this->year + 1).'-01-10', [...$creditNote, ['411', self::C, 24.0, NULL, $eThirdParty]]);
			$this->write($eFinancialYearAfter, ($this->year + 1).'-01-20', [['411', self::D, 24.0, NULL, $eThirdParty], ['512', self::C, 24.0]]);

			$this->assertReceipts($hasVat ? [100.0, -20.0] : [120.0, -24.0], $label.', avoir remboursé', $eFinancialYearBefore, $eFinancialYearAfter);

		});

	}

	/** La moitié d'une vente est payée, l'autre perdue avec sa TVA reprise : 50,00, et plus rien de dû. */
	public function testLoss(): void {

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->sell($eFinancialYearBefore, $this->year.'-03-10', 120.0, TRUE, NULL, $eThirdParty);
		$this->write($eFinancialYearBefore, $this->year.'-06-10', [['654', self::D, 50.0], ['44571', self::D, 10.0], ['411', self::C, 60.0, NULL, $eThirdParty]]);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-02-10', 60.0, NULL, $eThirdParty);

		$lines = $this->assertReceipts([0.0, 50.0], 'perte', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([0 => 50.0], $this->getUnpaid($lines), 'la perte a soldé sa moitié');
		$this->assertEquals([], $lines['toCheck'], 'une perte n\'est pas à vérifier');

	}

	/** Le passage d'un client au 416 ne compte rien ; le paiement reçu ensuite compte pour le hors taxes de la vente. */
	public function testDoubtfulCustomerPays(): void {

		foreach([TRUE, FALSE] as $isCollective) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

			$eThirdParty = $isCollective ? new \thirdParty\ThirdParty() : $this->createThirdParty();
			$this->sell($eFinancialYearBefore, $this->year.'-03-10', 120.0, TRUE, NULL, $eThirdParty);
			$this->write($eFinancialYearBefore, $this->year.'-12-31', [['416', self::D, 120.0, NULL, $eThirdParty], ['411', self::C, 120.0, NULL, $eThirdParty]]);
			$this->pay($eFinancialYearAfter, ($this->year + 1).'-02-10', 120.0, NULL, $eThirdParty, customer: '416');

			$this->assertReceipts([0.0, 100.0], $isCollective ? 'sans tiers' : 'avec un tiers', $eFinancialYearBefore, $eFinancialYearAfter);

		}

	}

	/**
	 * Une vente de 100,00 agricole et 200,00 commerciale, 360,00 TTC, réglée de moitié : 50,00 agricoles comptent à
	 * l'encaissement, et les 200,00 commerciales restent à la date de la vente. Un règlement sans vente connue ne compte pas
	 * en agricole quand la structure range tout le 70 en commercial.
	 */
	public function testAncillaryShareStaysAtTheSale(): void {

		$this->setAncillaryActivity(TRUE);

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		foreach([$eFinancialYearBefore, $eFinancialYearAfter] as $eFinancialYear) {
			$this->setIncomeCategory('709', $eFinancialYear, \account\Account::COMMERCIAL_SALES);
		}

		$eThirdParty = $this->createThirdParty();
		$this->write($eFinancialYearBefore, $this->year.'-12-10', [['411', self::D, 360.0, NULL, $eThirdParty], ['701', self::C, 100.0], ['709', self::C, 200.0], ['44571', self::C, 60.0]]);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-02-10', 180.0, NULL, $eThirdParty);

		$lines = $this->assertReceipts([200.0, 50.0], 'vente mêlée', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals(['701'], array_values(array_unique(array_column($lines['added'], 'accountNumber'))), 'seule la part agricole passe à l\'encaissement');
		$this->assertEquals([0 => 100.0, 1 => 50.0], $this->getUnpaid($lines), 'la part commerciale n\'est pas dite due');

		$this->setIncomeCategory('70', $eFinancialYearAfter, \account\Account::COMMERCIAL_SALES);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-03-10', 36.0, NULL, $this->createThirdParty());

		$lines = $this->assertReceipts([200.0, 50.0], 'le 70 commercial', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals(36.0, $this->sumAmounts($lines['toCheck']), 'le règlement sans vente connue est à vérifier');

	}

	/**
	 * Le FEC d'un cabinet écrit chaque règlement seul dans son groupe : au crédit il compte, au débit il ne compte rien. Sans
	 * vente connue, il compte TVA comprise au 70 chez un assujetti, et rien n'est à signaler sans TVA.
	 */
	public function testLineAloneInItsGroup(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			[$eFinancialYearBefore] = $this->createFinancialYears($hasVat);

			$this->write($eFinancialYearBefore, $this->year.'-03-10', [['411PARD', self::C, 50.0]], JournalSetting::HASH_LETTER_FEC_IMPORT);
			$this->write($eFinancialYearBefore, $this->year.'-04-10', [['411DUP', self::D, 80.0]], JournalSetting::HASH_LETTER_FEC_IMPORT);

			$label = $hasVat ? 'assujetti' : 'non assujetti';
			$lines = $this->assertReceipts([50.0], $label, $eFinancialYearBefore);

			$this->assertEquals([['70', $hasVat ? CollectedIncomeLib::RATE_NONE : CollectedIncomeLib::RATE_EXACT]], array_map(fn(array $line) => [$line['accountNumber'], $line['rate']], $lines['added']), $label.' : au 70, et le hors taxes manque seulement s\'il y a une TVA');
			$this->assertEquals($hasVat ? [[50.0, $eFinancialYearBefore['id'], $this->year.'-03-10', '411PARD']] : [], array_map(fn(array $line) => [$line['amount'], $line['eFinancialYear']['id'], $line['date'], rtrim($line['eOperation']['accountLabel'], '0')], $lines['toCheckCounted']), $label.' : à vérifier avec sa date et son écriture, sauf sans TVA');

		}

	}

	/**
	 * Une compensation avec un fournisseur, la MSA ou le compte courant compte. La même somme au 455 dans une écriture qui
	 * régularise aussi le report à nouveau est à vérifier, hors du total.
	 */
	public function testCompensation(): void {

		foreach([
			'fournisseur' => [[['401', self::D, 120.0]], 100.0, 0.0],
			'MSA' => [[['646', self::D, 120.0]], 100.0, 0.0],
			'compte courant' => [[['455', self::D, 120.0]], 100.0, 0.0],
			'compte de l\'exploitant' => [[['108', self::D, 120.0]], 100.0, 0.0],
			'compte courant et report à nouveau' => [[['455', self::D, 120.0], ['129', self::D, 30.0], ['455', self::C, 30.0]], 0.0, 120.0],
			'compte courant et stock' => [[['455', self::D, 90.0], ['301', self::D, 30.0]], 0.0, 120.0],
			'compte courant, écart et report à nouveau' => [[['455', self::D, 118.0], ['658', self::D, 2.0], ['129', self::D, 30.0], ['455', self::C, 30.0]], 0.0, 120.0],
		] as $label => [$counterparts, $receipts, $toCheck]) {

			[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

			$eThirdParty = $this->createThirdParty();
			$this->sell($eFinancialYearBefore, $this->year.'-03-10', 120.0, TRUE, NULL, $eThirdParty);
			$this->write($eFinancialYearBefore, $this->year.'-04-10', [...$counterparts, ['411', self::C, 120.0, NULL, $eThirdParty]]);

			$lines = $this->assertReceipts([$receipts], $label, $eFinancialYearBefore);
			$this->assertEquals($toCheck, $this->sumAmounts($lines['toCheck']), $label.' : à vérifier');

		}

	}

	/** Un achat de matériel payé en partie par le compte d'un client : rien ne dit que les 300,00 ont été reçus. */
	public function testPurchaseThroughACustomerAccount(): void {

		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$this->write($eFinancialYearBefore, $this->year.'-04-10', [['215', self::D, 1000.0], ['44562', self::D, 200.0], ['512', self::C, 900.0], ['411', self::C, 300.0]]);

		$lines = $this->assertReceipts([0.0], 'achat', $eFinancialYearBefore);
		$this->assertEquals(300.0, $this->sumAmounts($lines['toCheck']), 'à vérifier');

	}

	/** Un règlement dont la vente manque, et dont l'écriture passe la TVA de l'attente au collecté : 100,00, sans estimation. */
	public function testPaymentCollectsItsPendingVat(): void {

		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$this->write($eFinancialYearBefore, $this->year.'-02-10', [['512', self::D, 120.0], ['411', self::C, 120.0, NULL, $this->createThirdParty()], ['44588', self::D, 20.0], ['44571', self::C, 20.0]]);

		$lines = $this->assertReceipts([100.0], 'TVA en attente', $eFinancialYearBefore);
		$this->assertEquals([CollectedIncomeLib::RATE_EXACT], array_column($lines['added'], 'rate'), 'le hors taxes vient de l\'écriture');

	}

	/**
	 * Le port refacturé au crédit du 624 rend sa TVA au 44566 : la facture de 163,67 vaut 118,18 + 28,06 l'année où elle est
	 * payée. Sans TVA dans son écriture, la somme compte entière et le dit.
	 */
	public function testExpenseInvoicedToTheCustomer(): void {

		foreach([
			'port d\'une vente' => [163.67, [['701', self::C, 118.18], ['44571', self::C, 11.82], ['624', self::C, 28.06], ['44566', self::C, 5.61]], 146.24, CollectedIncomeLib::RATE_EXACT],
			'dépense seule' => [406.06, [['617', self::C, 338.38], ['44566', self::C, 67.68]], 338.38, CollectedIncomeLib::RATE_EXACT],
			'dépense sans TVA' => [120.0, [['624', self::C, 120.0]], 120.0, CollectedIncomeLib::RATE_NONE],
		] as $label => [$amount, $counterparts, $receipts, $rate]) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

			$this->write($eFinancialYearBefore, $this->year.'-12-10', [['411', self::D, $amount, 'F1'], ...$counterparts]);
			$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-10', $amount, 'F1');

			$lines = $this->assertReceipts([0.0, $receipts], $label, $eFinancialYearBefore, $eFinancialYearAfter);
			$this->assertEquals([$rate], array_values(array_unique(array_column($lines['added'], 'rate'))), $label.' : d\'où vient le hors taxes');

		}

	}

	/**
	 * Le port d'une vente, 28,06 au 624 ou au 626 et sa TVA au 44566 : 118,18 + 28,06 = 146,24, que la vente soit payée par le
	 * compte du client ou au comptant. Il suit les comptes de sa vente : le port d'une vente commerciale ne compte pas ici.
	 */
	public function testShippingInvoicedWithItsSale(): void {

		$sale = [['701', self::C, 118.18], ['44571', self::C, 11.82]];

		foreach([
			'624' => [[...$sale, ['624', self::C, 28.06], ['44566', self::C, 5.61]], 163.67, 146.24],
			'626' => [[...$sale, ['6261', self::C, 28.06], ['44571', self::C, 5.61]], 163.67, 146.24],
			'sans TVA' => [[['701', self::C, 130.0], ['624', self::C, 33.67]], 163.67, 163.67],
			// Le 401 débité : une dépense de transport annulée
			'fournisseur' => [[...$sale, ['401', self::D, 33.67], ['624', self::C, 28.06], ['44566', self::C, 5.61]], 130.0, 118.18],
		] as $label => [$counterparts, $amount, $receipts]) {

			foreach(['411', '512', '531'] as $account) {

				[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

				$eThirdParty = $this->createThirdParty();
				$this->write($eFinancialYearBefore, $this->year.'-04-10', [[$account, self::D, $amount, 'F1', $eThirdParty], ...$counterparts]);

				if($account === '411') {
					$this->pay($eFinancialYearBefore, $this->year.'-05-10', $amount, 'F1', $eThirdParty);
				}

				$lines = $this->assertReceipts([$receipts], $label.' au '.$account, $eFinancialYearBefore);
				$this->assertEquals([], $lines['toCheck'], $label.' au '.$account.' : rien à vérifier');
				$this->assertEquals(0, count(array_filter($lines['added'], fn(array $line) => $line['rate'] !== CollectedIncomeLib::RATE_EXACT)), $label.' au '.$account.' : rien d\'estimé');

			}

		}

		foreach(['411', '512'] as $account) {

			[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);
			$this->setIncomeCategory('707', $eFinancialYearBefore, \account\Account::COMMERCIAL_SALES);

			$eThirdParty = $this->createThirdParty();
			$this->write($eFinancialYearBefore, $this->year.'-04-10', [[$account, self::D, 324.0, 'F1', $eThirdParty], ['701', self::C, 100.0], ['707', self::C, 200.0], ['624', self::C, 24.0]]);

			if($account === '411') {
				$this->pay($eFinancialYearBefore, $this->year.'-05-10', 324.0, 'F1', $eThirdParty);
			}

			$lines = $this->getLines($eFinancialYearBefore);
			$this->assertEquals(($account === '411') ? 108.0 : 8.0, $this->sumAmounts($lines['added']), 'vente mêlée au '.$account.' : 100,00 et 8,00 de port, le tiers agricole');

		}

	}

	/** Un crédit au 624 seul face à la banque est aussi bien le remboursement d'un transporteur. Un avoir reprend le port de sa vente. */
	public function testShippingThatIsNoReceipt(): void {

		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$this->write($eFinancialYearBefore, $this->year.'-04-10', [['512', self::D, 33.67], ['624', self::C, 28.06], ['44566', self::C, 5.61]]);

		$this->assertReceipts([0.0], 'remboursement d\'un transporteur', $eFinancialYearBefore);

		// La banque d'un mois : une vente de 100,00 réglée, une remise de 10,00 rendue, et un transport de 50,00 payé
		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->sell($eFinancialYearBefore, $this->year.'-03-10', 100.0, FALSE, NULL, $eThirdParty);
		$this->write($eFinancialYearBefore, $this->year.'-04-30', [['512', self::D, 100.0], ['411', self::C, 100.0, NULL, $eThirdParty], ['701', self::D, 10.0], ['624', self::D, 50.0], ['512', self::C, 60.0]]);

		$this->assertReceipts([90.0], 'transport payé dans le relevé du mois', $eFinancialYearBefore);

		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->write($eFinancialYearBefore, $this->year.'-04-10', [['411', self::D, 163.67, 'F1', $eThirdParty], ['701', self::C, 118.18], ['44571', self::C, 11.82], ['624', self::C, 28.06], ['44566', self::C, 5.61]]);
		$this->write($eFinancialYearBefore, $this->year.'-05-10', [['411', self::C, 163.67, 'F1', $eThirdParty], ['701', self::D, 118.18], ['44571', self::D, 11.82], ['624', self::D, 28.06], ['44566', self::D, 5.61]]);

		$lines = $this->assertReceipts([0.0], 'avoir', $eFinancialYearBefore);
		$this->assertEquals([], $lines['added'], 'avoir : rien n\'est encaissé');
		$this->assertEquals([], $this->getUnpaid($lines), 'avoir : rien ne reste dû');

	}

	/**
	 * Le cabinet écrit la banque d'un mois en un groupe, dépenses comprises : le règlement de 120,00 y compte. Une commission
	 * retenue par la banque ne réduit pas la recette. Un relevé des seules lignes nettes non plus.
	 */
	public function testBankCoversTheCustomer(): void {

		foreach([
			'relevé du mois' => [['512', self::D, 120.0], ['606', self::D, 30.0], ['641', self::D, 20.0], ['512', self::C, 50.0]],
			'commission et sa TVA' => [['512', self::D, 117.6], ['627', self::D, 2.0], ['44566', self::D, 0.4]],
			'virement interne' => [['58', self::D, 120.0]],
		] as $label => $counterparts) {

			[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

			$eThirdParty = $this->createThirdParty();
			$this->sell($eFinancialYearBefore, $this->year.'-03-10', 120.0, TRUE, NULL, $eThirdParty);
			$this->write($eFinancialYearBefore, $this->year.'-04-30', [...$counterparts, ['411', self::C, 120.0, NULL, $eThirdParty]]);

			$lines = $this->assertReceipts([100.0], $label, $eFinancialYearBefore);
			$this->assertEquals([], $lines['toCheck'], $label.' : rien à vérifier');

		}

	}

	/** Une vente payée en partie sur-le-champ : 40,00 à sa date, 60,00 l'année où le client paie le reste. */
	public function testSalePartlyPaidOnTheSpot(): void {

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->write($eFinancialYearBefore, $this->year.'-12-10', [['512', self::D, 48.0], ['411', self::D, 72.0, NULL, $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 20.0]]);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-10', 72.0, NULL, $eThirdParty);

		$this->assertReceipts([40.0, 60.0], 'comptant et crédit', $eFinancialYearBefore, $eFinancialYearAfter);

	}

	/**
	 * Le chèque de 2700 revient impayé l'année suivante : 100,00 en moins cette année-là, et la vente redevient due. Payée
	 * de nouveau, elle compte de nouveau.
	 */
	public function testBouncedCheque(): void {

		foreach([FALSE, TRUE] as $isPaidAgain) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

			$eThirdParty = $this->createThirdParty();
			$this->sell($eFinancialYearBefore, $this->year.'-11-10', 120.0, TRUE, NULL, $eThirdParty);
			$this->pay($eFinancialYearBefore, $this->year.'-12-20', 120.0, NULL, $eThirdParty);
			$this->write($eFinancialYearAfter, ($this->year + 1).'-01-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['512', self::C, 120.0]]);

			if($isPaidAgain) {
				$this->pay($eFinancialYearAfter, ($this->year + 1).'-03-10', 120.0, NULL, $eThirdParty);
			}

			$lines = $this->assertReceipts([100.0, $isPaidAgain ? 0.0 : -100.0], $isPaidAgain ? 'payé de nouveau' : 'impayé', $eFinancialYearBefore, $eFinancialYearAfter);
			$this->assertEquals($isPaidAgain ? [] : [1 => 100.0], $this->getUnpaid($lines), 'la vente redevient due jusqu\'à son paiement');

		}

	}

	/** Une avance rendue la même année ne laisse rien, même sans facture. */
	public function testAdvanceGivenBack(): void {

		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->write($eFinancialYearBefore, $this->year.'-03-10', [['512', self::D, 160.83], ['4191', self::C, 160.83, NULL, $eThirdParty]]);
		$this->write($eFinancialYearBefore, $this->year.'-04-10', [['4191', self::D, 160.83, NULL, $eThirdParty], ['512', self::C, 160.83]]);

		$lines = $this->assertReceipts([0.0], 'avance rendue', $eFinancialYearBefore);
		$this->assertEquals([], $lines['toCheck'], 'rien à vérifier');

	}

	/**
	 * L'extourne d'une créance ne compte rien, quelle que soit la lettre de son groupe : la vente de décembre extournée puis
	 * encaissée au produit compte une fois, l'année de son encaissement. « t » est une lettre que le code ne connaît pas.
	 */
	public function testReversalOfAnUnknownLetter(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$ht = $hasVat ? 100.0 : 120.0;
			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears($hasVat, self::ACCRUAL, self::CASH);

			$eThirdParty = $this->createThirdParty();
			$this->sell($eFinancialYearBefore, $this->year.'-12-10', 120.0, $hasVat, NULL, $eThirdParty);
			$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', [['701', self::D, $ht], ...($hasVat ? [['44571', self::D, 20.0]] : []), ['411', self::C, 120.0, NULL, $eThirdParty]], 't');
			$this->write($eFinancialYearAfter, ($this->year + 1).'-01-15', [['512', self::D, 120.0], ['701', self::C, $ht], ...($hasVat ? [['44571', self::C, 20.0]] : [])], JournalSetting::HASH_LETTER_CASHFLOW);

			$lines = $this->assertReceipts([0.0, $ht], $hasVat ? 'assujetti' : 'non assujetti', $eFinancialYearBefore, $eFinancialYearAfter);
			$this->assertEquals([0 => $ht], $this->getUnpaid($lines), 'l\'extourne a soldé la créance');

			// Encaissée au 411, la vente est déjà soldée : le règlement compte TVA comprise, à vérifier s'il y en a une
			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears($hasVat, self::ACCRUAL, self::CASH);

			$this->sell($eFinancialYearBefore, $this->year.'-12-10', 120.0, $hasVat, NULL, $eThirdParty);
			$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', [['701', self::D, $ht], ...($hasVat ? [['44571', self::D, 20.0]] : []), ['411', self::C, 120.0, NULL, $eThirdParty]], 't');
			$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-15', 120.0, NULL, $eThirdParty);

			$lines = $this->assertReceipts([0.0, 120.0], 'encaissée au 411', $eFinancialYearBefore, $eFinancialYearAfter);
			$this->assertEquals($hasVat ? 120.0 : 0.0, $this->sumAmounts($lines['toCheckCounted']), 'encaissée au 411 : compté et à vérifier');

		}

	}

	/** Un paiement de 60,00 et un avoir de 60,00 dans le même groupe : 50,00 reçus. */
	public function testPaymentAndCreditNoteInOneGroup(): void {

		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->sell($eFinancialYearBefore, $this->year.'-03-10', 120.0, TRUE, NULL, $eThirdParty);
		$this->write($eFinancialYearBefore, $this->year.'-04-10', [['512', self::D, 60.0], ['701', self::D, 50.0], ['44571', self::D, 10.0], ['411', self::C, 120.0, NULL, $eThirdParty]]);

		$lines = $this->assertReceipts([50.0], 'paiement et avoir', $eFinancialYearBefore);
		$this->assertEquals([], $this->getUnpaid($lines), 'la vente est soldée');

	}

	/**
	 * La facture à établir saisie à la main le 31 décembre et contre-passée à l'ouverture, puis la facture et son paiement :
	 * une seule vente, l'année du paiement. La vente la plus ancienne du client, elle, reste due.
	 */
	public function testManualAccrualReversedByTheOpening(): void {

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		// À un autre taux : le reste de la facture à établir aurait sinon le même hors taxes que cette vente
		$this->sell($eFinancialYearBefore, $this->year.'-06-10', 60.0, FALSE, NULL, $eThirdParty);
		$this->sell($eFinancialYearBefore, $this->year.'-12-31', 120.0, TRUE, NULL, $eThirdParty, customer: '4181');
		$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', [['4181', self::C, 120.0, 'Ouverture', $eThirdParty], ['701', self::D, 100.0], ['44571', self::D, 20.0], ['401', self::D, 10.0], ['606', self::C, 10.0]], JournalSetting::HASH_LETTER_RETAINED);
		$this->sell($eFinancialYearAfter, ($this->year + 1).'-01-20', 120.0, TRUE, 'F9', $eThirdParty);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-02-10', 120.0, 'F9', $eThirdParty);

		$lines = $this->assertReceipts([0.0, 100.0], 'contre-passation', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([0 => 160.0, 1 => 60.0], $this->getUnpaid($lines), 'la contre-passation solde sa facture à établir, pas la plus ancienne');

		// Une vente plus ancienne de ce montant, sans taxe et à un autre compte : la contre-passation ne la solde pas
		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$this->sell($eFinancialYearBefore, $this->year.'-02-10', 120.0, FALSE, NULL, $eThirdParty);
		$this->sell($eFinancialYearBefore, $this->year.'-12-31', 120.0, TRUE, NULL, $eThirdParty, customer: '4181');
		$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', [['4181', self::C, 120.0, 'Ouverture', $eThirdParty], ['701', self::D, 100.0], ['44571', self::D, 20.0]], JournalSetting::HASH_LETTER_RETAINED);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-02-10', 120.0, NULL, $eThirdParty);

		$lines = $this->assertReceipts([0.0, 120.0], 'contre-passation du montant d\'une autre vente', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([0 => 220.0], $this->getUnpaid($lines), 'la contre-passation solde la vente de son compte');

		// La même vente au 411, payée ensuite en recette sans repasser par le compte du client
		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE, self::ACCRUAL, self::CASH);

		$this->sell($eFinancialYearBefore, $this->year.'-12-31', 120.0, TRUE, NULL, $eThirdParty);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', [['411', self::C, 120.0, 'Ouverture', $eThirdParty], ['701', self::D, 100.0], ['44571', self::D, 20.0]], JournalSetting::HASH_LETTER_RETAINED);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-02-10', [['512', self::D, 120.0], ['701', self::C, 100.0], ['44571', self::C, 20.0]], JournalSetting::HASH_LETTER_CASHFLOW);

		$lines = $this->assertReceipts([0.0, 100.0], 'payée au produit', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([0 => 100.0], $this->getUnpaid($lines), 'une seule vente, soldée à l\'ouverture');

	}

	/**
	 * Le micro-BA puis le réel : la vente de décembre, payée sous le réel, ne compte pas en recettes du micro-BA. Sa créance de
	 * 100,00 hors taxes s'ajoute au premier bénéfice réel (CGI, art. 72 E bis), et serait sinon imposée deux fois.
	 */
	public function testRealAfterMicro(): void {

		$this->year += 10;
		$eFinancialYearBefore = $this->createFinancialYear($this->year, TRUE);
		$eFinancialYearAfter = $this->createFinancialYear($this->year + 1, TRUE, taxSystem: \financialYear\FinancialYear::BA_REEL_SIMPLIFIE);

		$eThirdParty = $this->createThirdParty();
		$this->sell($eFinancialYearBefore, $this->year.'-12-10', 120.0, TRUE, 'F1', $eThirdParty);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-15', 120.0, 'F1', $eThirdParty);

		$lines = $this->assertReceipts([0.0], 'réel après micro-BA', $eFinancialYearBefore);
		$this->assertEquals([0 => 100.0], $this->getUnpaid($lines), 'due à la fin du micro-BA');
		$this->assertEquals([100.0], array_column(CollectedIncomeLib::getReceivables($eFinancialYearBefore), 'ht'), 'la créance du bilan garde son hors taxes');

	}

	/**
	 * La créance que la clôture constate n'a jamais compté. Contre-passée à l'ouverture, elle n'est rien ; gardée par un
	 * exercice à l'engagement, son règlement au 411 compte pour son hors taxes.
	 */
	public function testClosingAccrual(): void {

		foreach([TRUE, FALSE] as $isReversed) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE, self::CASH, $isReversed ? self::CASH : self::ACCRUAL);

			$eThirdParty = $this->createThirdParty();
			$this->write($eFinancialYearBefore, $this->year.'-12-31', [
				['411', self::D, 120.0, 'F1', $eThirdParty], ['701', self::C, 100.0], ['44588', self::C, 20.0],
				['401', self::C, 60.0], ['606', self::D, 60.0],
			], JournalSetting::HASH_LETTER_ACCRUAL);

			if($isReversed) {
				$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', [['411', self::C, 120.0, 'Ouverture', $eThirdParty], ['701', self::D, 100.0], ['44588', self::D, 20.0]], JournalSetting::HASH_LETTER_ACCRUAL.JournalSetting::HASH_LETTER_RETAINED);
				$this->write($eFinancialYearAfter, ($this->year + 1).'-01-15', [['512', self::D, 120.0], ['701', self::C, 100.0], ['44571', self::C, 20.0]], JournalSetting::HASH_LETTER_CASHFLOW);
			} else {
				$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', [['411', self::D, 120.0, 'F1', $eThirdParty]], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);
				$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-15', 120.0, 'F1', $eThirdParty);
			}

			$lines = $this->assertReceipts([0.0, 100.0], $isReversed ? 'contre-passée' : 'gardée', $eFinancialYearBefore, $eFinancialYearAfter);
			$this->assertEquals($isReversed ? [] : [0 => 100.0], $this->getUnpaid($lines), 'une constatation contre-passée ne laisse pas de créance');

		}

	}

	/**
	 * L'à-nouveau d'un premier exercice est une créance dont la vente manque : son règlement compte TVA comprise, ou hors
	 * taxes quand l'ouverture reporte sa TVA en attente. Saisi à la main contre un compte de capital, rien ne dit que c'en soit
	 * un : il est à vérifier.
	 */
	public function testOpeningOfAFirstYear(): void {

		foreach([
			'à-nouveau' => [[['411', self::D, 120.0, 'F1']], 120.0, CollectedIncomeLib::RATE_NONE],
			'à-nouveau et sa TVA' => [[['411', self::D, 120.0, 'F1'], ['44588', self::C, 20.0]], 100.0, CollectedIncomeLib::RATE_ESTIMATED],
		] as $label => [$opening, $receipts, $rate]) {

			[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

			$this->write($eFinancialYearBefore, $this->year.'-01-01', $opening, JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);
			$this->pay($eFinancialYearBefore, $this->year.'-02-10', 120.0, 'F1');

			$lines = $this->assertReceipts([$receipts], $label, $eFinancialYearBefore);
			$this->assertEquals([$rate], array_column($lines['added'], 'rate'), $label.' : d\'où vient le hors taxes');
			$this->assertEquals([], $this->getUnpaid($lines), $label.' : rien ne reste dû');

		}

		// Sa vente n'est pas dans les écritures, mais celle du règlement passe sa TVA de l'attente au collecté
		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$this->write($eFinancialYearBefore, $this->year.'-01-01', [['411', self::D, 120.0, 'F1']], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);
		$this->write($eFinancialYearBefore, $this->year.'-02-10', [['512', self::D, 120.0], ['411', self::C, 120.0, 'F1'], ['44588', self::D, 20.0], ['44571', self::C, 20.0]]);

		$this->assertEquals([CollectedIncomeLib::RATE_EXACT], array_column($this->assertReceipts([100.0], 'TVA collectée au règlement', $eFinancialYearBefore)['added'], 'rate'), 'TVA collectée au règlement : le hors taxes est connu');

		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$this->write($eFinancialYearBefore, $this->year.'-01-01', [['411', self::D, 120.0, 'F1'], ['101', self::C, 120.0]]);
		$this->pay($eFinancialYearBefore, $this->year.'-02-10', 120.0, 'F1');

		$this->assertEquals(120.0, $this->sumAmounts($this->assertReceipts([0.0], 'saisi à la main', $eFinancialYearBefore)['toCheck']), 'saisi à la main : à vérifier');

		// Le numéro de l'à-nouveau revient l'année d'après sur une vente de 113,74 et du même montant TVA comprise
		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$this->write($eFinancialYearBefore, $this->year.'-01-01', [['411', self::D, 120.0, 'F1'], ['44588', self::C, 20.0]], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);
		$this->pay($eFinancialYearBefore, $this->year.'-02-10', 120.0, 'F1');
		$this->write($eFinancialYearAfter, ($this->year + 1).'-03-10', [['411', self::D, 120.0, 'F1'], ['701', self::C, 113.74], ['44571', self::C, 6.26]]);

		$this->assertEquals([1 => 113.74], $this->getUnpaid($this->assertReceipts([100.0, 0.0], 'numéro qui revient', $eFinancialYearBefore, $eFinancialYearAfter)), 'numéro qui revient : la vente reste due');

		// Payée d'avance, la F9 à 5,5 % s'écrit dans l'exercice qui suit, où un port refacturé du même numéro n'attendait pas encore
		$eThirdParty = $this->createThirdParty();

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$this->sell($eFinancialYearBefore, $this->year.'-11-01', 240.0, TRUE, 'V1', $eThirdParty);
		$this->pay($eFinancialYearBefore, $this->year.'-12-10', 105.5, 'F9', $eThirdParty);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-01-05', [['411', self::D, 60.0, 'F9', $eThirdParty], ['624', self::C, 60.0]]);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-03-10', [['411', self::D, 105.5, 'F9', $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 5.5]]);

		$this->assertReceipts([100.0, 0.0], 'même numéro après le règlement', $eFinancialYearBefore, $eFinancialYearAfter);

	}

	/**
	 * Chaque règlement dit ce qu'il paie d'une créance reprise à une ouverture : toute la somme quand il ne paie qu'elle, rien
	 * quand il paie une vente lue, et sa part quand le compte mêle les deux.
	 */
	public function testWhatPaysACarriedReceivable(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getReceipt = fn(int $year, string $day, float $amount, \thirdParty\ThirdParty $eThirdPartyReceived) => [$year, $day, [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdPartyReceived]]];
		$getSale = fn(\thirdParty\ThirdParty $eThirdPartySale) => [0, '03-10', [['411', self::D, 120.0, NULL, $eThirdPartySale], ['701', self::C, 100.0], ['44571', self::C, 20.0]]];

		foreach([
			'payée, sans TVA à l\'ouverture' => [$eThirdParty, FALSE, [$getReceipt(0, '02-10', 120.0, $eThirdParty)], [120.0, 0.0], [120.0, 0.0]],
			'payée, avec sa TVA' => [$eThirdParty, TRUE, [$getReceipt(0, '02-10', 120.0, $eThirdParty)], [100.0, 0.0], [100.0, 0.0]],
			'payée en deux ans' => [$eThirdParty, TRUE, [$getReceipt(0, '02-10', 60.0, $eThirdParty), $getReceipt(1, '02-10', 60.0, $eThirdParty)], [50.0, 50.0], [50.0, 50.0]],
			'encore due' => [$eThirdParty, TRUE, [], [0.0, 0.0], [0.0, 0.0]],
			'une vente lue, payée elle aussi' => [$eThirdParty, TRUE, [$getReceipt(0, '02-10', 120.0, $eThirdParty), $getSale($eThirdParty), $getReceipt(1, '02-10', 120.0, $eThirdParty)], [100.0, 100.0], [100.0, 0.0]],
			'payée, puis rendue' => [$eThirdParty, TRUE, [$getReceipt(0, '02-10', 120.0, $eThirdParty), [1, '02-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['512', self::C, 120.0]]]], [100.0, -100.0], [100.0, -100.0]],
			'mêlée à une vente du même compte, sans nom' => [$eThirdPartyEmpty, TRUE, [$getSale($eThirdPartyEmpty), $getReceipt(1, '02-10', 60.0, $eThirdPartyEmpty)], [0.0, 50.0], [0.0, 25.0]],
		] as $label => [$eThirdPartyOpened, $hasOpenedVat, $entries, $receipts, $carried]) {

			$financialYears = $this->createFinancialYears(TRUE);

			$this->write($financialYears[0], $this->year.'-01-01', [['411', self::D, 120.0, NULL, $eThirdPartyOpened], ...($hasOpenedVat ? [['44588', self::C, 20.0]] : [])], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);

			foreach($entries as [$position, $day, $lines]) {
				$this->write($financialYears[$position], ($this->year + $position).'-'.$day, $lines);
			}

			$lines = $this->assertReceipts($receipts, $label, ...$financialYears);

			foreach($financialYears as $position => $eFinancialYear) {

				$linesOfYear = array_filter($lines['added'], fn(array $line) => $line['eFinancialYear']->is($eFinancialYear));

				$this->assertEquals($carried[$position], round(array_sum(array_column($linesOfYear, 'carried')), 2), $label.', exercice '.($position + 1).' : la part reprise');

			}

		}

	}

	/**
	 * La part reprise reste sur la ligne de la créance quand le compte la mêle à d'autres ventes, avec ou sans sa TVA : 120,00
	 * repris et une vente de 120,00 au 707, dont 60,00 payés. L'avoir, la perte et la compensation la réduisent avec elle. Un avoir
	 * de 180,00 sur 120,00 repris et 120,00 vendus défait la vente, et prend ses 60,00 de plus à la créance reprise.
	 */
	public function testCarriedPartOfEachLine(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getReceipt = fn(int $year, string $day, float $amount, \thirdParty\ThirdParty $eThirdPartyReceived) => [$year, $day, [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdPartyReceived]]];
		$getSale = fn(string $class) => [0, '03-10', [['411', self::D, 120.0], [$class, self::C, 100.0], ['44571', self::C, 20.0]]];

		$note = [0, '03-10', [['701', self::D, 50.0], ['44571', self::D, 10.0], ['411', self::C, 60.0, NULL, $eThirdParty]]];
		$noteExceeding = [0, '04-10', [['701', self::D, 150.0], ['44571', self::D, 30.0], ['411', self::C, 180.0]]];
		$loss = [0, '03-10', [['654', self::D, 60.0], ['411', self::C, 60.0, NULL, $eThirdParty]]];
		$purchase = [0, '12-01', [['607', self::D, 100.0], ['44566', self::D, 20.0], ['411', self::C, 120.0, NULL, $eThirdParty]]];

		foreach([
			'mêlée au 707' => [$eThirdPartyEmpty, TRUE, [$getSale('707'), $getReceipt(1, '02-10', 60.0, $eThirdPartyEmpty)], [0.0, 50.0], ['70' => [25.0, 25.0], '707' => [25.0, 0.0]]],
			'mêlée au 707, sans TVA à l\'ouverture' => [$eThirdPartyEmpty, FALSE, [$getSale('707'), $getReceipt(1, '02-10', 60.0, $eThirdPartyEmpty)], [0.0, 50.0], ['70' => [25.0, 25.0], '707' => [25.0, 0.0]]],
			'mêlée au 701, sans TVA à l\'ouverture' => [$eThirdPartyEmpty, FALSE, [$getSale('701'), $getReceipt(1, '02-10', 60.0, $eThirdPartyEmpty)], [0.0, 50.0], ['70' => [25.0, 25.0], '701' => [25.0, 0.0]]],
			'un avoir de la moitié, le reste payé' => [$eThirdParty, TRUE, [$note, $getReceipt(1, '02-10', 60.0, $eThirdParty)], [0.0, 50.0], ['70' => [100.0, 100.0], '701' => [-50.0, -50.0]]],
			'un avoir plus grand que la vente, le reste payé' => [$eThirdPartyEmpty, TRUE, [$getSale('701'), $noteExceeding, $getReceipt(1, '02-10', 60.0, $eThirdPartyEmpty)], [0.0, 50.0], ['70' => [100.0, 100.0], '701' => [-50.0, -50.0]]],
			'la moitié perdue, le reste payé' => [$eThirdParty, TRUE, [$loss, $getReceipt(1, '02-10', 60.0, $eThirdParty)], [0.0, 50.0], ['70' => [50.0, 50.0]]],
			'compensée par un achat' => [$eThirdParty, TRUE, [$purchase], [100.0, 0.0], ['70' => [100.0, 100.0]]],
			'compensée, puis payée quand même' => [$eThirdParty, TRUE, [$purchase, $getReceipt(1, '02-10', 120.0, $eThirdParty)], [0.0, 100.0], ['70' => [100.0, 100.0]]],
		] as $label => [$eThirdPartyOpened, $hasOpenedVat, $entries, $receipts, $expected]) {

			$financialYears = $this->createFinancialYears(TRUE);

			$this->write($financialYears[0], $this->year.'-01-01', [['411', self::D, 120.0, NULL, $eThirdPartyOpened], ...($hasOpenedVat ? [['44588', self::C, 20.0]] : [])], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);

			foreach($entries as [$position, $day, $lines]) {
				$this->write($financialYears[$position], ($this->year + $position).'-'.$day, $lines);
			}

			$added = [];

			foreach($this->assertReceipts($receipts, $label, ...$financialYears)['added'] as $line) {

				$added[$line['accountNumber']] ??= [0.0, 0.0];
				$added[$line['accountNumber']][0] = round($added[$line['accountNumber']][0] + $line['amount'], 2);
				$added[$line['accountNumber']][1] = round($added[$line['accountNumber']][1] + $line['carried'], 2);

			}

			ksort($added);

			$this->assertEquals($expected, $added, $label.' : par compte, le montant et sa part reprise');

		}

	}

	/** L'à-nouveau d'un exercice suivant redit une créance déjà lue : lettré avec son règlement, il mène à la bonne vente. */
	public function testLetteringThroughTheOpening(): void {

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();

		// La plus ancienne n'a pas de TVA : la lettre, et non l'ordre des dates, doit choisir
		$this->sell($eFinancialYearBefore, $this->year.'-06-10', 120.0, FALSE, 'F1', $eThirdParty);
		$this->sell($eFinancialYearBefore, $this->year.'-07-10', 120.0, TRUE, 'F2', $eThirdParty);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', [['411', self::D, 120.0, 'F1', $eThirdParty], ['411', self::D, 120.0, 'F2', $eThirdParty, 'AA']], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-02-10', 120.0, NULL, $eThirdParty, 'AA');

		$lines = $this->assertReceipts([0.0, 100.0], 'lettre derrière un à-nouveau', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([0 => 220.0, 1 => 120.0], $this->getUnpaid($lines), 'l\'à-nouveau n\'est pas une seconde créance');

		// L'à-nouveau ne reprend pas le tiers de la vente à 10 % : sa pièce et son montant y mènent, s'ils ne désignent qu'elle.
		// Sinon, le second client étant à 20 %, les 126,00 suivent le taux moyen du compte, 126 × 319,55 / 372 = 108,23
		foreach([
			'à-nouveau sans tiers' => [['N1'], 126.0, 126.0, [0.0, 114.55], [0 => 214.55, 1 => 100.0]],
			'à-nouveau sans tiers, payé en partie' => [['N4'], 126.0, 84.0, [0.0, 76.37], [0 => 214.55, 1 => 138.18]],
			'à-nouveau sans tiers, deux clients' => [['N2', 'N2'], 126.0, 126.0, [0.0, 108.23], [0 => 319.55, 1 => 211.32]],
			'à-nouveau sans tiers, un autre montant' => [['N3'], 120.0, 120.0, [0.0, 100.0], [0 => 214.55, 1 => 114.55]],
		] as $label => [$documents, $amount, $paid, $receipts, $unpaid]) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

			foreach($documents as $position => $document) {
				$ht = ($position === 0) ? 114.55 : 105.0;
				$this->write($eFinancialYearBefore, $this->year.'-12-31', [['411', self::D, 126.0, $document, $this->createThirdParty()], ['701', self::C, $ht], ['44571', self::C, round(126.0 - $ht, 2)]]);
			}

			$this->sell($eFinancialYearBefore, $this->year.'-12-31', 120.0, TRUE);
			$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', [['411', self::D, $amount, $documents[0], new \thirdParty\ThirdParty(), 'AA'], ['411', self::D, 120.0]], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);
			$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-24', $paid, '1234', lettering: 'AA');

			$this->assertEquals($unpaid, $this->getUnpaid($this->assertReceipts($receipts, $label, $eFinancialYearBefore, $eFinancialYearAfter)), $label.' : ce qui reste dû');

		}

	}

	/**
	 * Un client dont les factures reprennent chaque année le même numéro. La lettre d'un à-nouveau ne mène qu'aux ventes d'avant
	 * l'ouverture : 240,00 reçus pour 120,00 sans TVA et 120,00 à 20 % valent 220,00, et la facture F1 de l'année, du même
	 * montant, reste due. Entre deux ventes d'avant, elle mène à celle du montant reporté. Sans lettre, le règlement d'une
	 * pièce solde la plus proche.
	 */
	public function testDocumentNumberUsedAgain(): void {

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();

		$this->sell($eFinancialYearBefore, $this->year.'-06-10', 120.0, FALSE, 'F1', $eThirdParty);
		$this->sell($eFinancialYearBefore, $this->year.'-07-10', 120.0, TRUE, 'F2', $eThirdParty);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', [['411', self::D, 120.0, 'F1', $eThirdParty, 'AA'], ['411', self::D, 120.0, 'F2', $eThirdParty, 'AA']], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);
		$this->sell($eFinancialYearAfter, ($this->year + 1).'-01-20', 120.0, FALSE, 'F1', $eThirdParty);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-02-10', 240.0, NULL, $eThirdParty, 'AA');

		$lines = $this->assertReceipts([0.0, 220.0], 'numéro repris, avec une lettre', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([0 => 220.0, 1 => 120.0], $this->getUnpaid($lines), 'la facture de l\'année reste due');

		// La première F1 est payée sans pièce, seule la seconde est reportée
		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();

		$this->sell($eFinancialYearBefore, $this->year.'-06-10', 60.0, FALSE, 'F1', $eThirdParty);
		$this->pay($eFinancialYearBefore, $this->year.'-07-10', 60.0, NULL, $eThirdParty);
		$this->sell($eFinancialYearBefore, $this->year.'-09-10', 120.0, TRUE, 'F1', $eThirdParty);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', [['411', self::D, 120.0, 'F1', $eThirdParty, 'AA']], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-02-10', 120.0, NULL, $eThirdParty, 'AA');

		$this->assertReceipts([60.0, 100.0], 'numéro repris dans l\'année d\'avant', $eFinancialYearBefore, $eFinancialYearAfter);

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();

		$this->sell($eFinancialYearBefore, $this->year.'-06-10', 120.0, FALSE, 'F1', $eThirdParty);
		$this->sell($eFinancialYearAfter, ($this->year + 1).'-06-10', 120.0, TRUE, 'F1', $eThirdParty);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-07-10', 120.0, 'F1', $eThirdParty);

		$this->assertReceipts([0.0, 100.0], 'numéro repris, sans lettre', $eFinancialYearBefore, $eFinancialYearAfter);

	}

	/**
	 * Le FEC d'un cabinet nomme le client sur la vente ou sur la banque, et laisse vide la ligne du 411. Le tiers rapproche
	 * quand même le règlement de sa vente : 120,00 du second client, à 20 %, valent 100,00, et non 110,00 au taux moyen des deux.
	 */
	public function testThirdPartyNamedByAnotherLine(): void {

		foreach(['au 411', 'à la banque'] as $label) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

			$eThirdParty = $this->createThirdParty();

			$this->write($eFinancialYearBefore, $this->year.'-06-10', [['411', self::D, 120.0], ['701', self::C, 120.0, NULL, $this->createThirdParty()]]);
			$this->write($eFinancialYearBefore, $this->year.'-07-10', [['411', self::D, 120.0], ['701', self::C, 100.0, NULL, $eThirdParty], ['44571', self::C, 20.0, NULL, $eThirdParty]]);
			$this->write($eFinancialYearAfter, ($this->year + 1).'-02-10', ($label === 'au 411') ?
				[['512', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]] :
				[['512', self::D, 120.0, NULL, $eThirdParty], ['411', self::C, 120.0]]);

			$lines = $this->assertReceipts([0.0, 100.0], 'tiers du règlement '.$label, $eFinancialYearBefore, $eFinancialYearAfter);
			$this->assertEquals([0 => 220.0, 1 => 120.0], $this->getUnpaid($lines), 'tiers du règlement '.$label.' : seule la vente de l\'autre client reste due');

		}

	}

	/**
	 * Le client est nommé au 70 par sa vente à deux taux, 225,50 pour 200,00, et à la banque par son règlement. Un autre doit
	 * 120,00 sans TVA au même compte. Reçus en deux fois, 100,00 valent 44,35 par taux, 88,70, et le reste 111,30. Deux noms
	 * à la banque ne désignent personne : 225,50 soldent la seule vente de ce montant.
	 */
	public function testThirdPartyNamedOnceOrTwice(): void {

		foreach([
			'un tiers' => [[100.0, 1], [125.5, 1]],
			'deux tiers' => [[120.0, 1], [105.5, 2]],
			'deux tiers, dans le second ordre' => [[105.5, 2], [120.0, 1]],
		] as $label => $payments) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

			$thirdParties = [1 => $this->createThirdParty(), 2 => $this->createThirdParty()];

			$this->write($eFinancialYearBefore, $this->year.'-06-10', [['411', self::D, 120.0], ['701', self::C, 120.0, NULL, $thirdParties[2]]]);
			$this->write($eFinancialYearBefore, $this->year.'-07-10', [['411', self::D, 225.5], ['701', self::C, 100.0, NULL, $thirdParties[1]], ['706', self::C, 100.0, NULL, $thirdParties[1]], ['44571', self::C, 25.5]]);

			$lines = array_map(fn(array $payment) => ['512', self::D, $payment[0], NULL, $thirdParties[$payment[1]]], $payments);

			if($label === 'un tiers') {

				$this->write($eFinancialYearBefore, $this->year.'-08-10', [$lines[0], ['411', self::C, 100.0]]);
				$this->write($eFinancialYearAfter, ($this->year + 1).'-02-10', [$lines[1], ['411', self::C, 125.5]]);

				$lines = $this->assertReceipts([88.70, 111.30], $label, $eFinancialYearBefore, $eFinancialYearAfter);
				$this->assertEquals([CollectedIncomeLib::RATE_EXACT], array_values(array_unique(array_column($lines['added'], 'rate'))), $label.' : le taux de sa vente');

			} else {

				$this->write($eFinancialYearBefore, $this->year.'-08-10', [...$lines, ['411', self::C, 225.5]]);

				$lines = $this->assertReceipts([200.0, 0.0], $label, $eFinancialYearBefore, $eFinancialYearAfter);
				$this->assertEquals([CollectedIncomeLib::RATE_EXACT], array_values(array_unique(array_column($lines['added'], 'rate'))), $label.' : la seule vente de ce montant');

			}

		}

	}

	/** Sans lettre, la pièce choisit la vente ; sans pièce, la plus ancienne du client. */
	public function testWhichSaleIsSettled(): void {

		foreach([['F2', NULL, 100.0], [NULL, 'AA', 100.0], [NULL, NULL, 120.0]] as [$document, $lettering, $receipts]) {

			[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

			$eThirdParty = $this->createThirdParty();
			$this->sell($eFinancialYearBefore, $this->year.'-06-10', 120.0, FALSE, 'F1', $eThirdParty);
			$this->sell($eFinancialYearBefore, $this->year.'-07-10', 120.0, TRUE, 'F2', $eThirdParty, $lettering);
			$this->pay($eFinancialYearBefore, $this->year.'-08-10', 120.0, $document, $eThirdParty, $lettering);

			$this->assertReceipts([$receipts], ($document ?? 'sans pièce').', '.($lettering ?? 'sans lettre'), $eFinancialYearBefore);

		}

	}

	/**
	 * Un compte collectif sans tiers, lettre ni pièce, avec deux taux : 1 000,00 à 5,5 % et 1 000,00 à 20 %, 2 255,00 TTC.
	 * 1 000,00 reçus la première année valent 1 000 × 2 000 / 2 255 = 886,92. Le reste, 1 113,08 pour 1 255,00, ouvre la
	 * seconde année avec une vente de 240,00 TTC et 200,00 : 1 495,00 reçus valent 1 313,08, et le tout redonne 2 200,00.
	 */
	public function testCollectiveAccountFollowsTheAverageRate(): void {

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$this->write($eFinancialYearBefore, $this->year.'-03-10', [['411', self::D, 1055.0], ['701', self::C, 1000.0], ['44571', self::C, 55.0]]);
		$this->pay($eFinancialYearBefore, $this->year.'-05-10', 1000.0);
		$this->write($eFinancialYearBefore, $this->year.'-09-10', [['411', self::D, 1200.0], ['706', self::C, 1000.0], ['44571', self::C, 200.0]]);
		$this->sell($eFinancialYearAfter, ($this->year + 1).'-06-10', 240.0, TRUE);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-02-10', 495.0);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-07-10', 1000.0);

		$lines = $this->assertReceipts([886.92, 1313.08], 'taux moyen', $eFinancialYearBefore, $eFinancialYearAfter);

		$this->assertEquals([CollectedIncomeLib::RATE_ESTIMATED], array_values(array_unique(array_column($lines['added'], 'rate'))), 'le montant est dit estimé');
		$this->assertEquals([0 => 1113.08], $this->getUnpaid($lines), 'le reste garde le taux de l\'année');

		// Une pièce ou une lettre connue sort du taux moyen, pour elle et pour les autres
		$this->year += 10;
		$eFinancialYear = $this->createFinancialYear($this->year, TRUE);

		$this->write($eFinancialYear, $this->year.'-03-10', [['411', self::D, 1055.0, 'F1'], ['701', self::C, 1000.0], ['44571', self::C, 55.0]]);
		$this->write($eFinancialYear, $this->year.'-04-10', [['411', self::D, 1200.0], ['706', self::C, 1000.0], ['44571', self::C, 200.0]]);
		$this->pay($eFinancialYear, $this->year.'-05-10', 120.0);
		$this->pay($eFinancialYear, $this->year.'-06-10', 1055.0, 'F1');

		$this->assertReceipts([1100.0], 'la vente payée par sa pièce', $eFinancialYear);

	}

	/**
	 * Le cahier de caisse encaisse 95,00 pour une vente de 100,00 et loge l'écart au 658 : 95,00, et non 90,00. Reçu 105,00,
	 * l'écart est au 758 : 105,00. Avec de la TVA, l'écart en plus n'en porte pas : 83,33 et 5,00.
	 */
	public function testSettlementGap(): void {

		$eRegister = $this->createRegister();

		foreach([
			'95,00 pour 100,00' => [FALSE, 95.0, ['658', self::D, 5.0], 95.0],
			'105,00 pour 100,00' => [FALSE, 105.0, ['758', self::C, 5.0], 105.0],
			'95,00 pour 100,00, assujetti' => [TRUE, 95.0, ['658', self::D, 5.0], 79.16],
			'105,00 pour 100,00, assujetti' => [TRUE, 105.0, ['758', self::C, 5.0], 88.33],
		] as $label => [$hasVat, $received, $gap, $receipts]) {

			[$eFinancialYearBefore] = $this->createFinancialYears($hasVat);

			$eThirdParty = $this->createThirdParty();
			$this->sell($eFinancialYearBefore, $this->year.'-03-10', 100.0, $hasVat, NULL, $eThirdParty);
			$hash = $this->write($eFinancialYearBefore, $this->year.'-04-10', [['531', self::D, $received], $gap, ['411', self::C, 100.0, NULL, $eThirdParty]], JournalSetting::HASH_LETTER_IMPORT_SELLING);
			$this->createCash($eRegister, $this->year.'-04-10', \cash\Cash::CREDIT, \cash\Cash::SELL_INVOICE, $received, accountingHash: $hash);

			$lines = $this->assertReceipts([$receipts], $label, $eFinancialYearBefore);
			$this->assertEquals([], $this->getUnpaid($lines), $label.' : la vente est soldée');

		}

	}

	/**
	 * Un virement de 149,00 règle un acompte de 29,00 et une facture de 120,00 dans le même groupe : 24,17 et 100,00. Lu
	 * aussi ailleurs, l'acompte n'est pas ajouté une seconde fois, et la facture ne disparaît pas avec lui. L'acompte d'un
	 * groupe qui n'est pas lu ici entre.
	 */
	public function testTransferForADepositAndAnInvoice(): void {

		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->sell($eFinancialYearBefore, $this->year.'-03-10', 120.0, TRUE, 'F1', $eThirdParty);
		$this->write($eFinancialYearBefore, $this->year.'-03-12', [['411', self::D, 29.0, 'A1', $eThirdParty], ['4191', self::C, 24.17, 'A1', $eThirdParty], ['44571', self::C, 4.83]]);
		$hash = $this->write($eFinancialYearBefore, $this->year.'-04-10', [['512', self::D, 149.0], ['411', self::C, 29.0, 'A1', $eThirdParty], ['411', self::C, 120.0, 'F1', $eThirdParty]], JournalSetting::HASH_LETTER_CASHFLOW);

		$this->assertReceipts([124.17], 'le virement entier', $eFinancialYearBefore);

		$getDeposit = fn(string $hash) => ['eFinancialYear' => $eFinancialYearBefore, 'date' => $this->year.'-04-10', 'accountNumber' => '701', 'accountLabel' => '70100000', 'vatRate' => 20.0, 'amount' => 24.17, 'eOperation' => new Operation(['id' => 1, 'hash' => $hash])];

		$this->assertEquals(124.17, $this->sumAmounts(CollectedIncomeLib::getLines(new \Collection([$eFinancialYearBefore]), [$getDeposit($hash)])['added']), 'l\'acompte lu ailleurs ne compte pas deux fois');
		$this->assertEquals(148.34, $this->sumAmounts(CollectedIncomeLib::getLines(new \Collection([$eFinancialYearBefore]), [$getDeposit('groupe-non-lu')])['added']), 'l\'acompte d\'un groupe non lu entre');

	}

	/**
	 * La cagnotte tenue au 4191, à côté d'une vraie avance de 60,00 : la recharge de 100,00 ne compte pas, la vente de 40,00
	 * qu'elle paie compte l'année suivante, et l'avance compte à sa réception. La recharge rendue et le trop-perçu versé en
	 * cagnotte ne comptent pas non plus.
	 */
	public function testWallet(): void {

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(FALSE);

		$eCustomer = $this->createCustomer();

		$this->write($eFinancialYearBefore, $this->year.'-03-01', [['512', self::D, 60.0], ['4191', self::C, 60.0]]);

		$recharge = $this->write($eFinancialYearBefore, $this->year.'-03-10', [['512', self::D, 100.0], ['4191', self::C, 100.0]], JournalSetting::HASH_LETTER_IMPORT_SELLING);
		$this->createWalletPayment($eCustomer, $recharge, 100.0);

		$sale = $this->write($eFinancialYearAfter, ($this->year + 1).'-02-10', [['4191', self::D, 40.0], ['701', self::C, 40.0]], JournalSetting::HASH_LETTER_IMPORT_SELLING);
		$this->createWallet($eCustomer, \payment\Wallet::OUT_SALE, -40.0, $sale);

		$back = $this->write($eFinancialYearAfter, ($this->year + 1).'-03-10', [['4191', self::D, 25.0], ['531', self::C, 25.0]], JournalSetting::HASH_LETTER_IMPORT_SELLING);
		$this->createWalletPayment($eCustomer, $back, -25.0);

		$lines = $this->assertReceipts([60.0, 40.0], 'cagnotte et avance', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([], $lines['toCheck'], 'rien à vérifier');

		// La cagnotte paie une facture due au 411 : 30,00 reçus par elle
		$eThirdParty = $this->createThirdParty();
		$this->sell($eFinancialYearBefore, $this->year.'-05-10', 30.0, FALSE, 'F1', $eThirdParty);
		$invoice = $this->write($eFinancialYearAfter, ($this->year + 1).'-05-10', [['4191', self::D, 30.0], ['411', self::C, 30.0, 'F1', $eThirdParty]], JournalSetting::HASH_LETTER_IMPORT_SELLING);
		$this->createWallet($eCustomer, \payment\Wallet::OUT_INVOICE, -30.0, $invoice);

		$this->assertReceipts([60.0, 70.0], 'facture payée par la cagnotte', $eFinancialYearBefore, $eFinancialYearAfter);

		// La même au compte que la structure a choisi, puis au même compte sans cagnotte, qui ne dit rien de reçu
		$this->sell($eFinancialYearBefore, $this->year.'-05-11', 24.0, FALSE, 'F3', $eThirdParty);
		$invoice = $this->write($eFinancialYearAfter, ($this->year + 1).'-05-11', [['467', self::D, 24.0], ['411', self::C, 24.0, 'F3', $eThirdParty]], JournalSetting::HASH_LETTER_IMPORT_SELLING);

		$lines = $this->assertReceipts([60.0, 70.0], 'compte 467 inconnu', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals(24.0, $this->sumAmounts($lines['toCheck']), 'à vérifier sans cagnotte');

		$this->createWallet($eCustomer, \payment\Wallet::OUT_INVOICE, -24.0, $invoice);

		$lines = $this->assertReceipts([60.0, 94.0], 'cagnotte au 467', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([], $lines['toCheck'], 'rien à vérifier avec sa cagnotte');

		// 50,00 reçus pour une facture de 45,00, le trop-perçu versé en cagnotte
		$this->sell($eFinancialYearAfter, ($this->year + 1).'-06-10', 45.0, FALSE, 'F2', $eThirdParty);
		$overpaid = $this->write($eFinancialYearAfter, ($this->year + 1).'-06-20', [['512', self::D, 50.0], ['411', self::C, 45.0, 'F2', $eThirdParty], ['4191', self::C, 5.0]], JournalSetting::HASH_LETTER_IMPORT_SELLING);
		$eSaleOverpaid = $this->createOverpaidPayment($eCustomer, $overpaid);

		$this->assertReceipts([60.0, 139.0], 'trop-perçu versé en cagnotte', $eFinancialYearBefore, $eFinancialYearAfter);

		// Rendus ensuite par la banque
		$refund = $this->write($eFinancialYearAfter, ($this->year + 1).'-07-20', [['4191', self::D, 5.0], ['512', self::C, 5.0]], JournalSetting::HASH_LETTER_IMPORT_SELLING);
		$this->createPayment($eCustomer, $refund, -5.0, ['source' => \payment\Payment::SALE, 'sale' => $eSaleOverpaid]);

		$lines = $this->assertReceipts([60.0, 139.0], 'trop-perçu rendu depuis la cagnotte', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([], $lines['toCheck'], 'rien à vérifier quand la cagnotte est rendue');

	}

	private function createCustomer(): \selling\Customer {

		// Sans build() : il demanderait une adresse de facturation, et ce client ne fait que porter une cagnotte
		$eCustomer = new \selling\Customer([
			'structure' => $this->eStructure,
			'type' => \selling\Customer::PRIVATE,
			'name' => 'Décor des encaissements '.uniqid(),
			'invoiceCountry' => \user\CountryLib::getByCode('FR'),
			'deliveryCountry' => \user\CountryLib::getByCode('FR'),
		]);

		\selling\Customer::model()->insert($eCustomer);

		return $eCustomer;

	}

	private function createWallet(\selling\Customer $eCustomer, string $source, float $amount, string $hash): void {

		// Sans WalletLib : il recalculerait le solde du client, qu'aucune lecture ici ne regarde
		$eWallet = new \payment\Wallet([
			'customer' => $eCustomer,
			'structure' => $this->eStructure,
			'balance' => 0.0,
			'amount' => $amount,
			'source' => $source,
			'accountingHash' => $hash,
			'createdBy' => new \user\User(),
		]);

		\payment\Wallet::model()->insert($eWallet);

	}

	/** La recharge et son remboursement portent leur empreinte sur le règlement, non sur la cagnotte. */
	private function createWalletPayment(\selling\Customer $eCustomer, string $hash, float $amount): void {

		$this->createPayment($eCustomer, $hash, $amount, ['source' => \payment\Payment::WALLET]);

	}

	/** Le règlement d'une vente dont la structure a versé le trop-perçu en cagnotte. */
	private function createOverpaidPayment(\selling\Customer $eCustomer, string $hash): \selling\Sale {

		$eCustomer = \selling\CustomerLib::getById($eCustomer['id']);

		$eSale = new \selling\Sale([
			'structure' => \structure\StructureLib::getById($this->eStructure['id']),
			'profile' => \selling\Sale::SALE,
			'customer' => $eCustomer,
			'type' => $eCustomer['type'],
			'taxes' => \selling\Sale::INCLUDING,
			'hasVat' => FALSE,
			'vatApplication' => \selling\Sale::NORMAL,
			'preparationStatus' => \selling\Sale::DELIVERED,
			'deliveredAt' => \Clock::date(),
			'shop' => new \shop\Shop(),
			'shopDate' => new \shop\Date(),
		]);

		// Sans build() : une vente sans article, dont seul compte le choix de son trop-perçu
		\selling\SaleLib::create($eSale);
		\selling\Sale::model()->update($eSale, ['priceIncludingVat' => 45.0, 'overpaidAllocation' => \selling\Sale::WALLET, 'overpaidAllocationAmount' => 5.0]);

		$this->createPayment($eCustomer, $hash, 50.0, ['source' => \payment\Payment::SALE, 'sale' => $eSale]);

		return $eSale;

	}

	private function createPayment(\selling\Customer $eCustomer, string $hash, float $amount, array $values): void {

		// Sans build() : un règlement déjà importé, que l'écran ne crée jamais avec son empreinte
		$ePayment = new \payment\Payment($values + [
			'customer' => $eCustomer,
			'structure' => $this->eStructure,
			'amountIncludingVat' => $amount,
			'method' => $this->getMethodCash(),
			'methodName' => 'Espèces',
			'status' => \payment\Payment::PAID,
			'accountingHash' => $hash,
		]);

		\payment\Payment::model()->insert($ePayment);

	}

	/**
	 * Une année à l'engagement puis le livre des recettes, qui écrit le règlement en recette sans compte de client : la vente
	 * compte une fois, l'année de son encaissement, et n'est plus due sous le livre.
	 */
	public function testBookAfterAnAccrualYear(): void {

		$this->year += 10;
		$eFinancialYearBefore = $this->createFinancialYear($this->year, TRUE);
		$eFinancialYearAfter = $this->createFinancialYear($this->year + 1, TRUE, self::CASH, \financialYear\FinancialYear::CASH_RECEIPTS);

		$this->sell($eFinancialYearBefore, $this->year.'-12-10', 120.0, TRUE, 'F1', $this->createThirdParty());
		$this->write($eFinancialYearAfter, ($this->year + 1).'-01-15', [['701', self::C, 100.0, 'F1']], JournalSetting::HASH_LETTER_IMPORT_SELLING);

		$lines = $this->assertReceipts([0.0, 100.0], 'livre', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([0 => 100.0], $this->getUnpaid($lines), 'rien ne reste dû sous le livre');

	}

	/** Demandé seul, un exercice rend ce qu'il rend avec son voisin : la vente d'avant se lit quand même. */
	public function testOneYearAskedAlone(): void {

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->sell($eFinancialYearBefore, $this->year.'-12-10', 120.0, TRUE, NULL, $eThirdParty);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-15', 120.0, NULL, $eThirdParty);

		$this->assertReceipts([0.0], 'la première', $eFinancialYearBefore);
		$this->assertReceipts([100.0], 'la seconde', $eFinancialYearAfter);

	}

	/**
	 * Une aide de 300,00 constatée au 441 en décembre et versée en janvier est comptée avant son encaissement, avec un
	 * produit à recevoir de 40,00 au 468. Versée la même année, elle ne se dit plus.
	 */
	public function testGrantsCountedBeforeTheirReceipt(): void {

		foreach([FALSE, TRUE] as $isPaidInYear) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(FALSE);

			$this->write($eFinancialYearBefore, $this->year.'-12-01', [['441', self::D, 300.0], ['743', self::C, 300.0]]);
			$this->write($eFinancialYearBefore, $this->year.'-12-02', [['468', self::D, 40.0], ['758', self::C, 40.0]]);
			$this->write($eFinancialYearBefore, $this->year.'-12-03', [['441', self::D, 5000.0], ['131', self::C, 5000.0]]);
			$this->write($isPaidInYear ? $eFinancialYearBefore : $eFinancialYearAfter, ($this->year + ($isPaidInYear ? 0 : 1)).($isPaidInYear ? '-12-20' : '-01-20'), [['512', self::D, 5300.0], ['441', self::C, 5300.0]]);

			$lines = $this->assertReceipts([340.0, 0.0], $isPaidInYear ? 'versée dans l\'année' : 'versée l\'année d\'après', $eFinancialYearBefore, $eFinancialYearAfter);

			$this->assertEquals($isPaidInYear ? ['758' => 40.0] : ['743' => 300.0, '758' => 40.0], array_column($lines['grants'], 'amount', 'accountNumber'), 'ce que la classe 7 compte avant l\'encaissement');

		}

	}

	/**
	 * Joue des pièces sur deux exercices en trésorerie et contrôle les recettes du seuil, puis ce qui leur manque d'aides encaissées.
	 *
	 * @param array $entries Une pièce par ligne : 0 pour le premier exercice ou 1 pour le suivant, mois et jour, écritures de `write()`, puis `opening`, `reversable` ou `unjournaled`
	 * @param array $uncounted L'exercice, le montant, la forme, et l'exercice où la classe 7 compte déjà la somme
	 */
	private function assertUncounted(string $label, array $entries, array $receipts, array $uncounted, bool $isReversed = FALSE, bool $isAfterBook = FALSE): void {

		foreach([TRUE, FALSE] as $hasVat) {

			if($isAfterBook) {
				$this->year += 10;
				$financialYears = [$this->createFinancialYear($this->year, $hasVat, self::CASH, \financialYear\FinancialYear::CASH_RECEIPTS), $this->createFinancialYear($this->year + 1, $hasVat, self::CASH)];
			} else {
				$financialYears = $this->createFinancialYears($hasVat, self::CASH, self::CASH);
			}

			foreach($entries as $entry) {

				[$position, $day, $lines] = $entry;
				$kind = $entry[3] ?? NULL;

				$hash = $this->write($financialYears[$position], ($this->year + $position).'-'.$day, $lines, ($kind === 'opening') ? JournalSetting::HASH_LETTER_RETAINED : JournalSetting::HASH_LETTER_WRITE, isOpening: $kind === 'opening');

				if(in_array($kind, ['reversable', 'unjournaled'], TRUE)) {
					Operation::model()
						->whereHash($hash)
						->update(['journalCode' => ($kind === 'reversable') ? JournalCodeLib::askReversable() : NULL]);
				}

			}

			if($isReversed) {
				$this->reverse(...$financialYears);
			}

			$lines = $this->getLines(...$financialYears);
			$getPosition = fn(?int $year) => ($year === NULL) ? NULL : $year - $this->year;

			$this->assertEquals($uncounted, array_map(fn(array $line) => [$getPosition((int)substr($line['date'], 0, 4)), $line['amount'], $line['form'], $getPosition($line['yearCounted'])], $lines['uncounted']), $label.' : ce qui manque');
			$this->assertEquals($receipts, $this->readThreshold(...$financialYears), $label.' : le total du seuil ne change pas');

			$this->deleteOperations($financialYears);

		}

	}

	/**
	 * Une aide de 1 441,30 constatée chez le cabinet, reprise au 4487 par la première ouverture et extournée au journal ordinaire :
	 * l'extourne retire 1 441,30 à d'autres recettes, que l'aide soit versée ensuite ou non. Une extourne plus grande que la reprise,
	 * écrite un autre jour ou après un exercice tenu ici, n'est pas reconnue.
	 */
	public function testGrantReversedWithoutItsAccrual(): void {

		$opening = [0, '01-01', [['4487', self::D, 1441.30], ['101', self::C, 1441.30]], 'opening'];
		$getReversal = fn(int $position, string $day, float $amount) => [$position, $day, [['7452', self::D, $amount], ['4487', self::C, $amount]]];
		$getReceipt = fn(float $amount, string $account = '7452') => [0, '03-05', [['512', self::D, $amount], [$account, self::C, $amount]]];
		$missing = [0, 1441.30, CollectedIncomeLib::UNCOUNTED_REVERSAL, NULL];

		$this->assertUncounted('versée au produit', [$opening, $getReversal(0, '01-01', 1441.30), $getReceipt(1441.30)], [0.0, 0.0], [$missing]);
		$this->assertUncounted('jamais versée', [$opening, $getReversal(0, '01-01', 1441.30)], [-1441.30, 0.0], [$missing]);
		$this->assertUncounted('versée pour un autre montant', [$opening, $getReversal(0, '01-01', 1441.30), $getReceipt(1400.0)], [-41.30, 0.0], [$missing]);
		$this->assertUncounted('versée au compte de tiers', [$opening, $getReversal(0, '01-01', 1441.30), $getReceipt(1441.30, '4487')], [-1441.30, 0.0], [$missing, [0, 1441.30, CollectedIncomeLib::UNCOUNTED_OPENED, NULL]]);
		$this->assertUncounted('versée au 468', [$opening, $getReversal(0, '01-01', 1441.30), $getReceipt(1441.30, '468')], [-1441.30, 0.0], [$missing, [0, 1441.30, CollectedIncomeLib::UNCOUNTED_AMOUNT, NULL]]);
		$this->assertUncounted('reprise et versée au 467', [[0, '01-01', [['467', self::D, 500.0], ['101', self::C, 500.0]], 'opening'], [0, '01-01', [['7452', self::D, 500.0], ['467', self::C, 500.0]]], $getReceipt(500.0, '467')], [-500.0, 0.0], [[0, 500.0, CollectedIncomeLib::UNCOUNTED_REVERSAL, NULL], [0, 500.0, CollectedIncomeLib::UNCOUNTED_OPENED, NULL]]);
		$this->assertUncounted('versée au produit, puis la même somme au compte de tiers', [$opening, $getReversal(0, '01-01', 1441.30), $getReceipt(1441.30), [0, '09-05', [['512', self::D, 1441.30], ['4487', self::C, 1441.30]]]], [0.0, 0.0], [$missing, [0, 1441.30, CollectedIncomeLib::UNCOUNTED_TO_CHECK, NULL]]);
		$this->assertUncounted('extournée en deux fois', [$opening, $getReversal(0, '01-01', 1000.0), $getReversal(0, '01-01', 441.30)], [-1441.30, 0.0], [[0, 1000.0, CollectedIncomeLib::UNCOUNTED_REVERSAL, NULL], [0, 441.30, CollectedIncomeLib::UNCOUNTED_REVERSAL, NULL]]);

		$this->assertUncounted('plus grande que la reprise', [$opening, $getReversal(0, '01-01', 1500.0)], [-1500.0, 0.0], []);
		$this->assertUncounted('écrite le lendemain', [$opening, $getReversal(0, '01-02', 1441.30)], [-1441.30, 0.0], []);
		foreach([FALSE, TRUE] as $isAfterBook) {
			$this->assertUncounted('après un exercice tenu ici'.($isAfterBook ? ', au livre des recettes' : ''), [[1, '01-01', $opening[2], 'opening'], $getReversal(1, '01-01', 1441.30)], [0.0, -1441.30], [], isAfterBook: $isAfterBook);
		}

		$this->assertUncounted('au journal extournable', [$opening, [...$getReversal(0, '01-01', 1441.30), 'reversable']], [0.0, 0.0], []);

	}

	/**
	 * Une aide de 8 985,00 en deux lignes, 2 585,00 et 6 400,00, constatée au 467 puis extournée, et versée au 468 : elle se reconnaît quand
	 * les versements du jour font au centime une de ses lignes, ou le tout, et qu'une seule a ce montant.
	 */
	public function testGrantReceivedOnAnotherAccount(): void {

		$lines = [['467', self::D, 8985.0], ['7458', self::C, 2585.0], ['7453', self::C, 6400.0]];
		$accrual = [0, '12-31', $lines, 'reversable'];
		$getReceipt = fn(float $amount, string $day = '08-27', string $account = '468') => [1, $day, [['512', self::D, $amount], [$account, self::C, $amount]]];

		$this->assertUncounted('versée en deux fois le même jour', [$accrual, $getReceipt(1292.50), $getReceipt(1292.50)], [0.0, 0.0], [[1, 2585.0, CollectedIncomeLib::UNCOUNTED_AMOUNT, NULL]], isReversed: TRUE);
		$this->assertUncounted('versée en entier', [$accrual, $getReceipt(8985.0)], [0.0, 0.0], [[1, 8985.0, CollectedIncomeLib::UNCOUNTED_AMOUNT, NULL]], isReversed: TRUE);
		$this->assertUncounted('chaque ligne à sa date', [$accrual, $getReceipt(2585.0), $getReceipt(6400.0, '09-10')], [0.0, 0.0], [[1, 2585.0, CollectedIncomeLib::UNCOUNTED_AMOUNT, NULL], [1, 6400.0, CollectedIncomeLib::UNCOUNTED_AMOUNT, NULL]], isReversed: TRUE);
		$this->assertUncounted('extournée à la main', [[0, '12-31', $lines], [1, '01-01', [['7458', self::D, 2585.0], ['7453', self::D, 6400.0], ['467', self::C, 8985.0]]], $getReceipt(2585.0)], [8985.0, -8985.0], [[0, -8985.0, CollectedIncomeLib::UNCOUNTED_ACCRUED, NULL], [1, 8985.0, CollectedIncomeLib::UNCOUNTED_REVERSAL, NULL], [1, 2585.0, CollectedIncomeLib::UNCOUNTED_AMOUNT, NULL]]);
		$this->assertUncounted('l\'autre ligne déjà versée au 740', [$accrual, [1, '03-27', [['512', self::D, 6400.0], ['740', self::C, 6400.0]]], $getReceipt(6400.0, '09-10')], [0.0, 6400.0], [], isReversed: TRUE);

		$this->assertUncounted('un versement de plus le même jour', [$accrual, $getReceipt(1292.50), $getReceipt(1292.50), $getReceipt(50.0)], [0.0, 0.0], [], isReversed: TRUE);
		$this->assertUncounted('à côté d\'une aide du même compte', [$accrual, [0, '12-31', [['468', self::D, 100.0], ['743', self::C, 100.0]], 'reversable'], $getReceipt(100.0), $getReceipt(2585.0)], [0.0, 0.0], [[1, 100.0, CollectedIncomeLib::UNCOUNTED_GRANT, NULL]], isReversed: TRUE);
		$this->assertUncounted('versée en deux jours', [$accrual, $getReceipt(1292.50), $getReceipt(1292.50, '08-28')], [0.0, 0.0], [], isReversed: TRUE);
		$this->assertUncounted('déjà versée', [$accrual, $getReceipt(2585.0), $getReceipt(2585.0, '09-10')], [0.0, 0.0], [[1, 2585.0, CollectedIncomeLib::UNCOUNTED_AMOUNT, NULL]], isReversed: TRUE);
		$this->assertUncounted('petits crédits sans rapport', [$accrual, ...array_map(fn(int $day) => $getReceipt(10.0 + $day, '02-0'.$day, '4671'), range(1, 6))], [0.0, 0.0], [], isReversed: TRUE);
		$this->assertUncounted('versement avant la constatation', [[0, '11-20', [['512', self::D, 2585.0], ['468', self::C, 2585.0]]], $accrual], [0.0, 0.0], [], isReversed: TRUE);

		$accrualTwice = [0, '12-31', [['467', self::D, 5170.0], ['7458', self::C, 2585.0], ['7453', self::C, 2585.0]], 'reversable'];

		$this->assertUncounted('deux lignes du même montant', [$accrualTwice, $getReceipt(2585.0)], [0.0, 0.0], [[1, 2585.0, CollectedIncomeLib::UNCOUNTED_TO_CHECK, NULL]], isReversed: TRUE);

	}

	/**
	 * Le versement au compte de tiers de l'aide manque l'année où il est reçu, sauf quand la classe 7 la compte cette année-là : avance
	 * reçue en octobre d'un produit de janvier, aide versée l'année d'après, solde contre un compte courant.
	 */
	public function testGrantReceivedOnItsAccount(): void {

		$getAccrual = fn(int $position, string $day, float $amount, ?string $kind = NULL) => [$position, $day, [['441', self::D, $amount], ['743', self::C, $amount]], $kind];
		$getReversal = fn(int $position, string $day, float $amount, string $class = '743') => [$position, $day, [[$class, self::D, $amount], ['441', self::C, $amount]]];
		$getReceipt = fn(int $position, string $day, float $amount, string $money = '512') => [$position, $day, [[$money, self::D, $amount], ['441', self::C, $amount]]];

		$this->assertUncounted('extournée, puis versée', [$getAccrual(0, '12-31', 300.0, 'reversable'), $getReceipt(1, '03-05', 300.0)], [0.0, 0.0], [[1, 300.0, CollectedIncomeLib::UNCOUNTED_GRANT, NULL]], isReversed: TRUE);
		$this->assertUncounted('extournée, puis versée en deux fois', [$getAccrual(0, '12-31', 300.0, 'reversable'), $getReceipt(1, '03-05', 100.0), $getReceipt(1, '04-05', 250.0)], [0.0, 0.0], [[1, 100.0, CollectedIncomeLib::UNCOUNTED_GRANT, NULL], [1, 200.0, CollectedIncomeLib::UNCOUNTED_GRANT, NULL], [1, 50.0, CollectedIncomeLib::UNCOUNTED_TO_CHECK, NULL]], isReversed: TRUE);

		foreach(['108', '455'] as $money) {
			foreach([FALSE, TRUE] as $isReversed) {
				$this->assertUncounted('soldée au '.$money.($isReversed ? ', puis extournée' : ''), [$getAccrual(0, '06-10', 300.0, 'reversable'), $getReceipt(0, '06-20', 300.0, $money)], [0.0, 0.0], [[0, 300.0, CollectedIncomeLib::UNCOUNTED_GRANT, NULL]], $isReversed);
			}
		}

		$this->assertUncounted('versée l\'année d\'après', [$getAccrual(0, '12-01', 300.0), $getReceipt(1, '01-20', 300.0)], [300.0, 0.0], [[0, -300.0, CollectedIncomeLib::UNCOUNTED_ACCRUED, NULL], [1, 300.0, CollectedIncomeLib::UNCOUNTED_GRANT, 0]]);
		$this->assertUncounted('versée pour moitié l\'année d\'après', [$getAccrual(0, '12-01', 300.0), $getReceipt(1, '01-20', 150.0)], [300.0, 0.0], [[0, -300.0, CollectedIncomeLib::UNCOUNTED_ACCRUED, NULL], [1, 150.0, CollectedIncomeLib::UNCOUNTED_GRANT, 0]]);
		$this->assertUncounted('versée pour moitié dans l\'année', [$getAccrual(0, '12-01', 300.0), $getReceipt(0, '12-20', 150.0)], [300.0, 0.0], [[0, -150.0, CollectedIncomeLib::UNCOUNTED_ACCRUED, NULL]]);
		$this->assertUncounted('annulée pour un tiers, le reste versé', [$getAccrual(0, '12-01', 3000.0), $getReversal(1, '01-10', 1000.0), $getReceipt(1, '03-05', 2000.0)], [3000.0, -1000.0], [[0, -3000.0, CollectedIncomeLib::UNCOUNTED_ACCRUED, NULL], [1, 1000.0, CollectedIncomeLib::UNCOUNTED_REVERSAL, NULL], [1, 2000.0, CollectedIncomeLib::UNCOUNTED_GRANT, 0]]);
		$this->assertUncounted('réduite et versée dans l\'année', [$getAccrual(0, '06-10', 500.0), $getReversal(0, '07-10', 100.0), $getReceipt(0, '09-10', 400.0)], [400.0, 0.0], []);
		$this->assertUncounted('annulée par un autre produit dans l\'année', [$getAccrual(0, '06-10', 500.0), $getReversal(0, '09-10', 500.0, '745')], [0.0, 0.0], []);
		$this->assertUncounted('perdue en partie', [[0, '01-01', [['441', self::D, 100.0], ['101', self::C, 100.0]], 'opening'], [0, '02-10', [['654', self::D, 20.0], ['441', self::C, 20.0]]], $getReceipt(0, '03-05', 100.0)], [0.0, 0.0], [[0, 80.0, CollectedIncomeLib::UNCOUNTED_OPENED, NULL], [0, 20.0, CollectedIncomeLib::UNCOUNTED_TO_CHECK, NULL]]);
		$this->assertUncounted('à côté d\'une pénalité', [[0, '01-01', [['441', self::D, 100.0], ['101', self::C, 100.0]], 'opening'], [0, '02-10', [['671', self::D, 20.0], ['441', self::C, 20.0]]], $getReceipt(0, '03-05', 100.0)], [0.0, 0.0], [[0, 100.0, CollectedIncomeLib::UNCOUNTED_OPENED, NULL]]);
		$this->assertUncounted('deux aides dues, le versement paie celle de son montant', [$getAccrual(0, '11-10', 300.0), $getAccrual(0, '12-10', 500.0), $getReceipt(1, '01-20', 500.0)], [800.0, 0.0], [[0, -300.0, CollectedIncomeLib::UNCOUNTED_ACCRUED, NULL], [0, -500.0, CollectedIncomeLib::UNCOUNTED_ACCRUED, NULL], [1, 500.0, CollectedIncomeLib::UNCOUNTED_GRANT, 0]]);
		$this->assertUncounted('deux aides dues, l\'annulation ôte celle de son montant', [$getAccrual(0, '10-10', 300.0), $getAccrual(1, '02-10', 500.0), $getReversal(1, '03-10', 300.0, '745'), $getReceipt(1, '05-10', 500.0)], [300.0, 200.0], [[0, -300.0, CollectedIncomeLib::UNCOUNTED_ACCRUED, NULL], [1, 300.0, CollectedIncomeLib::UNCOUNTED_REVERSAL, NULL]]);
		$this->assertUncounted('annulée dans l\'année', [$getAccrual(0, '06-10', 300.0), $getReversal(0, '09-10', 300.0)], [0.0, 0.0], []);
		$this->assertUncounted('sans journal, versée l\'année d\'après', [$getAccrual(0, '12-01', 300.0, 'unjournaled'), $getReceipt(1, '01-20', 300.0)], [300.0, 0.0], [[0, -300.0, CollectedIncomeLib::UNCOUNTED_ACCRUED, NULL], [1, 300.0, CollectedIncomeLib::UNCOUNTED_GRANT, 0]]);
		$this->assertUncounted('avance d\'octobre, produit de janvier', [$getReceipt(0, '10-16', 300.0), $getAccrual(1, '01-10', 300.0)], [0.0, 300.0], [[0, 300.0, CollectedIncomeLib::UNCOUNTED_GRANT, 1], [1, -300.0, CollectedIncomeLib::UNCOUNTED_ACCRUED, NULL]]);
		$this->assertUncounted('avance sans produit', [$getReceipt(0, '10-16', 300.0)], [0.0, 0.0], [[0, 300.0, CollectedIncomeLib::UNCOUNTED_TO_CHECK, NULL]]);

		$this->assertUncounted('avance et produit de la même année', [$getReceipt(0, '10-16', 2236.17), $getAccrual(0, '12-03', 4395.28), $getReceipt(0, '12-04', 2159.11)], [4395.28, 0.0], []);
		$this->assertUncounted('versée au produit', [[0, '03-05', [['512', self::D, 300.0], ['743', self::C, 300.0]]]], [300.0, 0.0], []);
		$this->assertUncounted('la même aide chaque année', [$getAccrual(0, '12-31', 300.0, 'reversable'), [1, '02-01', [['512', self::D, 290.0], ['743', self::C, 290.0]]], $getAccrual(1, '06-10', 300.0), $getReceipt(1, '09-10', 300.0)], [0.0, 590.0], [], isReversed: TRUE);

	}

	/**
	 * Une aide de 300,00 constatée au journal extournable et extournée au journal ordinaire, comme un cabinet l'importe : l'extourne retire
	 * 300,00 à d'autres recettes. D'un autre montant ou d'un autre produit, c'est une vraie annulation, qui reste lue.
	 */
	public function testReversableGrantReversedInAnOrdinaryJournal(): void {

		$accrual = [0, '12-31', [['441', self::D, 300.0], ['743', self::C, 300.0]], 'reversable'];
		$getReversal = fn(float $amount, string $class = '743') => [1, '01-01', [[$class, self::D, $amount], ['441', self::C, $amount]]];
		$receipt = [1, '03-05', [['512', self::D, 300.0], ['743', self::C, 300.0]]];
		$missing = [1, 300.0, CollectedIncomeLib::UNCOUNTED_REVERSAL, NULL];

		$this->assertUncounted('versée au produit', [$accrual, $getReversal(300.0), $receipt], [0.0, 0.0], [$missing]);
		$this->assertUncounted('jamais versée', [$accrual, $getReversal(300.0)], [0.0, -300.0], [$missing]);
		$this->assertUncounted('extournée aussi par l\'ouverture', [$accrual, $getReversal(300.0), $receipt], [0.0, 0.0], [$missing], isReversed: TRUE);
		$this->assertUncounted('d\'un autre montant', [$accrual, $getReversal(250.0), $receipt], [0.0, 50.0], []);
		$this->assertUncounted('d\'un autre produit', [$accrual, $getReversal(300.0, '745'), $receipt], [0.0, 0.0], []);

	}

	/** Reprise à l'ouverture ou constatée avant, l'aide soldée le premier jour contre un compte courant est à vérifier. Le lendemain, elle est versée. */
	public function testOpenedGrantSettledByTheOwner(): void {

		$opening = [0, '01-01', [['441', self::D, 500.0], ['101', self::C, 500.0]], 'opening'];
		$accrual = [0, '12-31', [['441', self::D, 500.0], ['743', self::C, 500.0]], 'reversable'];

		foreach(['108', '455'] as $owner) {

			$getSettlement = fn(int $position, string $day, string $money) => [$position, $day, [[$money, self::D, 500.0], ['441', self::C, 500.0]]];

			$this->assertUncounted('reprise, soldée le premier jour au '.$owner, [$opening, $getSettlement(0, '01-01', $owner)], [0.0, 0.0], [[0, 500.0, CollectedIncomeLib::UNCOUNTED_TO_CHECK, NULL]]);
			$this->assertUncounted('reprise, soldée le lendemain au '.$owner, [$opening, $getSettlement(0, '01-02', $owner)], [0.0, 0.0], [[0, 500.0, CollectedIncomeLib::UNCOUNTED_OPENED, NULL]]);
			$this->assertUncounted('constatée, soldée le premier jour au '.$owner, [$accrual, $getSettlement(1, '01-01', $owner)], [0.0, 0.0], [[1, 500.0, CollectedIncomeLib::UNCOUNTED_TO_CHECK, NULL]], isReversed: TRUE);

		}

		$this->assertUncounted('reprise, versée le premier jour par la banque', [$opening, [0, '01-01', [['512', self::D, 500.0], ['441', self::C, 500.0]]]], [0.0, 0.0], [[0, 500.0, CollectedIncomeLib::UNCOUNTED_OPENED, NULL]]);

	}

	/**
	 * Une vente de 120,00 constatée chez le cabinet, reprise par la première ouverture et extournée au journal ordinaire : l'extourne éteint
	 * la créance reprise et ne retire rien aux recettes, où le règlement compte.
	 */
	public function testSaleReversedWithoutItsAccrual(): void {

		foreach(['411', '418'] as $customer) {

			$entries = [
				[0, '01-01', [[$customer, self::D, 120.0], ['101', self::C, 120.0]], 'opening'],
				[0, '01-01', [['701', self::D, 120.0], [$customer, self::C, 120.0]]],
			];

			$this->assertUncounted('au '.$customer.', jamais payée', $entries, [0.0, 0.0], []);
			$this->assertUncounted('au '.$customer.', payée au produit', [...$entries, [0, '03-05', [['512', self::D, 120.0], ['701', self::C, 120.0]]]], [120.0, 0.0], []);

		}

	}

	/** Le financement d'un investissement et la quote-part virée au résultat ne sont pas des recettes : leur versement ne manque pas. */
	public function testInvestmentGrantIsNotMissing(): void {

		$getReceipt = fn(int $position, string $day, float $amount) => [$position, $day, [['512', self::D, $amount], ['441', self::C, $amount]]];
		$opening = [0, '01-01', [['441', self::D, 500.0], ['101', self::C, 500.0]], 'opening'];

		$this->assertUncounted('un 131 en face', [[0, '06-10', [['441', self::D, 5000.0], ['131', self::C, 5000.0]]], $getReceipt(0, '09-10', 5000.0)], [0.0, 0.0], []);
		$this->assertUncounted('un 131 et un 74 en face', [[0, '06-10', [['441', self::D, 5000.0], ['131', self::C, 4000.0], ['743', self::C, 1000.0]], 'reversable'], $getReceipt(0, '09-10', 5000.0)], [0.0, 0.0], []);
		$this->assertUncounted('reprise à l\'ouverture', [$opening, $getReceipt(0, '03-05', 300.0), $getReceipt(1, '03-05', 300.0)], [0.0, 0.0], [[0, 300.0, CollectedIncomeLib::UNCOUNTED_OPENED, NULL], [1, 200.0, CollectedIncomeLib::UNCOUNTED_OPENED, NULL], [1, 100.0, CollectedIncomeLib::UNCOUNTED_TO_CHECK, NULL]]);
		$this->assertUncounted('reprise à l\'ouverture d\'un compte qui sert au 131', [$opening, $getReceipt(0, '03-05', 500.0), [1, '06-10', [['441', self::D, 5000.0], ['131', self::C, 5000.0]]]], [0.0, 0.0], []);
		$this->assertUncounted('remboursement forfaitaire de TVA', [[0, '12-31', [['441', self::D, 300.0], ['741', self::C, 300.0]], 'reversable'], $getReceipt(1, '03-05', 300.0)], [0.0, 0.0], [[1, 300.0, CollectedIncomeLib::UNCOUNTED_TO_CHECK, NULL]], isReversed: TRUE);

	}

	/**
	 * Une créance reprise à l'ouverture et soldée contre un compte courant le premier jour est à vérifier, hors du total. En cours
	 * d'année, avec une vente dans l'écriture ou reçue par la banque, elle compte. Une aide, un autre produit ou un autre compte ne disent
	 * pas qu'elle est payée, et la part que la banque n'a pas reçue reste à vérifier.
	 */
	public function testOpenedReceivableSettledByTheOwner(): void {

		$sale = [0, '03-10', [['411', self::D, 120.0], ['701', self::C, 120.0]]];

		foreach(['455', '108'] as $owner) {

			$settlement = [[$owner, self::D, 120.0], ['411', self::C, 120.0]];

			foreach([
				'le premier jour' => [[[0, '01-01', $settlement]], [0.0, 0.0], 120.0, 0.0],
				'le lendemain' => [[[0, '01-02', $settlement]], [120.0, 0.0], 0.0, 120.0],
				'en juin' => [[[0, '06-10', $settlement]], [120.0, 0.0], 0.0, 120.0],
				'le premier jour, avec un écart' => [[[0, '01-01', [[$owner, self::D, 118.0], ['658', self::D, 2.0], ['411', self::C, 120.0]]]], [0.0, 0.0], 118.0, 0.0],
				'le premier jour, avec une vente' => [[[0, '01-01', [[$owner, self::D, 180.0], ['411', self::C, 120.0], ['701', self::C, 60.0]]]], [180.0, 0.0], 0.0, 120.0],
				'le premier jour, avec un écart en plus' => [[[0, '01-01', [[$owner, self::D, 122.0], ['411', self::C, 120.0], ['758', self::C, 2.0]]]], [2.0, 0.0], 120.0, 0.0],
				'le premier jour, avec une vente et le report à nouveau' => [[[0, '01-01', [[$owner, self::D, 180.0], ['129', self::D, 30.0], [$owner, self::C, 30.0], ['411', self::C, 120.0], ['701', self::C, 60.0]]]], [60.0, 0.0], 120.0, 0.0],
				'en juin, avec une vente' => [[[0, '06-10', [[$owner, self::D, 180.0], ['411', self::C, 120.0], ['701', self::C, 60.0]]]], [180.0, 0.0], 0.0, 120.0],
				'le premier jour, avec une aide' => [[[0, '01-01', [[$owner, self::D, 180.0], ['411', self::C, 120.0], ['743', self::C, 60.0]]]], [60.0, 0.0], 120.0, 0.0],
				'en juin, avec une aide' => [[[0, '06-10', [[$owner, self::D, 180.0], ['411', self::C, 120.0], ['743', self::C, 60.0]]]], [60.0, 0.0], 120.0, 0.0],
				'en juin, avec un produit de gestion' => [[[0, '06-10', [[$owner, self::D, 180.0], ['411', self::C, 120.0], ['752', self::C, 60.0]]]], [60.0, 0.0], 120.0, 0.0],
				'en juin, avec une cession' => [[[0, '06-10', [[$owner, self::D, 180.0], ['411', self::C, 120.0], ['775', self::C, 60.0]]]], [60.0, 0.0], 120.0, 0.0],
				'en juin, avec une vente que le seuil ne retient pas' => [[[0, '06-10', [[$owner, self::D, 180.0], ['411', self::C, 120.0], ['707', self::C, 60.0]]]], [60.0, 0.0], 120.0, 0.0],
				'le premier jour, avec une remise' => [[[0, '01-01', [[$owner, self::D, 110.0], ['709', self::D, 10.0], ['411', self::C, 120.0]]]], [0.0, 0.0], 110.0, 0.0],
				'en juin, avec une vente et la banque' => [[[0, '06-10', [[$owner, self::D, 100.0], ['512', self::D, 80.0], ['411', self::C, 120.0], ['701', self::C, 60.0]]]], [140.0, 0.0], 40.0, 80.0],
				'en juin, avec une vente et la caisse' => [[[0, '06-10', [[$owner, self::D, 100.0], ['531', self::D, 80.0], ['411', self::C, 120.0], ['701', self::C, 60.0]]]], [140.0, 0.0], 40.0, 80.0],
				'en juin, avec une vente et un autre compte' => [[[0, '06-10', [[$owner, self::D, 100.0], ['467', self::D, 80.0], ['411', self::C, 120.0], ['701', self::C, 60.0]]]], [60.0, 0.0], 120.0, 0.0],
				'en juin, avec une vente et un écart' => [[[0, '06-10', [[$owner, self::D, 178.0], ['658', self::D, 2.0], ['411', self::C, 120.0], ['701', self::C, 60.0]]]], [178.0, 0.0], 0.0, 120.0],
				'le premier jour, avec une perte' => [[[0, '01-01', [[$owner, self::D, 100.0], ['654', self::D, 20.0], ['411', self::C, 120.0]]]], [0.0, 0.0], 100.0, 0.0],
				'le premier jour, reçue en partie par la banque, avec une perte' => [[[0, '01-01', [['512', self::D, 50.0], [$owner, self::D, 50.0], ['654', self::D, 20.0], ['411', self::C, 120.0]]]], [50.0, 0.0], 50.0, 50.0],
				'le premier jour, passée en perte' => [[[0, '01-01', [['671', self::D, 120.0], ['411', self::C, 120.0]]]], [0.0, 0.0], 0.0, 0.0],
				'le premier jour, passée en perte, puis payée' => [[[0, '01-01', [['671', self::D, 120.0], ['411', self::C, 120.0]]], [0, '06-10', [['512', self::D, 120.0], ['411', self::C, 120.0]]]], [120.0, 0.0], 0.0, 120.0],
				'le premier jour, reçue par la banque, avec un retrait' => [[[0, '01-01', [['512', self::D, 120.0], ['411', self::C, 120.0], [$owner, self::D, 50.0], ['512', self::C, 50.0]]]], [120.0, 0.0], 0.0, 120.0],
				'le premier jour, reçue en partie par la banque' => [[[0, '01-01', [['512', self::D, 70.0], [$owner, self::D, 50.0], ['411', self::C, 120.0]]]], [70.0, 0.0], 50.0, 70.0],
				'le premier jour, reçue par la banque' => [[[0, '01-01', [['512', self::D, 120.0], ['411', self::C, 120.0]]]], [120.0, 0.0], 0.0, 120.0],
				'le premier jour, contre un compte d\'attente' => [[[0, '01-01', [['471', self::D, 120.0], ['411', self::C, 120.0]]]], [0.0, 0.0], 120.0, 0.0],
				'le premier jour, contre un tiers' => [[[0, '01-01', [['467', self::D, 120.0], ['411', self::C, 120.0]]]], [0.0, 0.0], 120.0, 0.0],
				'en juin, contre un compte d\'attente' => [[[0, '06-10', [['471', self::D, 120.0], ['411', self::C, 120.0]]]], [0.0, 0.0], 120.0, 0.0],
			] as $label => [$entries, $receipts, $toCheck, $carried]) {

				$financialYears = $this->createFinancialYears(FALSE);

				$this->write($financialYears[0], $this->year.'-01-01', [['411', self::D, 120.0]], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);

				foreach($entries as [$position, $day, $lines]) {
					$this->write($financialYears[$position], ($this->year + $position).'-'.$day, $lines);
				}

				$lines = $this->assertReceipts($receipts, $owner.', '.$label, ...$financialYears);
				$this->assertEquals([$toCheck, $carried], [$this->sumAmounts($lines['toCheck']), round(array_sum(array_column($lines['added'], 'carried')), 2)], $owner.', '.$label.' : à vérifier, puis la part reprise');
				$this->assertEquals($toCheck, $this->sumAmounts($lines['unproven']), $owner.', '.$label.' : la part de la créance reprise dont rien ne dit si elle est payée');

				$this->deleteOperations($financialYears);

			}

			// En juin, à côté d'une vente et d'une perte : la créance reprise compte, et rien ne dit qu'elle est payée
			$financialYears = $this->createFinancialYears(FALSE);

			$this->write($financialYears[0], $this->year.'-01-01', [['411', self::D, 120.0]], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);
			$this->write($financialYears[0], $this->year.'-06-10', [[$owner, self::D, 178.0], ['654', self::D, 2.0], ['411', self::C, 120.0], ['701', self::C, 60.0]]);

			$lines = $this->assertReceipts([178.0, 0.0], $owner.', en juin, avec une vente et une perte', ...$financialYears);
			$this->assertEquals([[], 120.0], [$lines['toCheck'], $this->sumAmounts($lines['unproven'])], $owner.', en juin, avec une vente et une perte : la créance seule est incertaine');

			$this->deleteOperations($financialYears);

			// L'ouverture suivante redit une vente lue : la même règle vaut pour elle, pas pour une vente du jour même
			foreach(['01-01' => [0.0, 120.0], '06-10' => [120.0, 0.0]] as $day => [$receipts, $toCheck]) {

				$financialYears = $this->createFinancialYears(FALSE);

				$this->write($financialYears[0], $this->year.'-'.$sale[1], $sale[2]);
				$this->write($financialYears[1], ($this->year + 1).'-01-01', [['411', self::D, 120.0]], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);
				$this->write($financialYears[1], ($this->year + 1).'-'.$day, $settlement);

				$lines = $this->assertReceipts([0.0, $receipts], $owner.', vente de l\'année d\'avant, '.$day, ...$financialYears);
				$this->assertEquals($toCheck, $this->sumAmounts($lines['toCheck']), $owner.', vente de l\'année d\'avant, '.$day.' : à vérifier');
				$this->assertEquals(($toCheck > 0.0) ? [[($this->year + 1).'-01-01', 120.0]] : [], array_map(fn(array $line) => [$line['date'], $line['amount']], $lines['unproven']), $owner.', vente de l\'année d\'avant, '.$day.' : le jour où elle est soldée');

				$this->deleteOperations($financialYears);

			}

			$financialYears = $this->createFinancialYears(FALSE);

			$this->write($financialYears[0], $this->year.'-01-01', $sale[2]);
			$this->write($financialYears[0], $this->year.'-01-01', $settlement);

			$this->assertEquals([], $this->assertReceipts([120.0, 0.0], $owner.', vente du premier jour', ...$financialYears)['toCheck'], $owner.', vente du premier jour : rien à vérifier');

			$this->deleteOperations($financialYears);

			$financialYears = $this->createFinancialYears(FALSE);

			$this->write($financialYears[0], $this->year.'-01-01', $sale[2]);
			$this->write($financialYears[0], $this->year.'-01-01', [[$owner, self::D, 180.0], ['411', self::C, 120.0], ['743', self::C, 60.0]]);

			$lines = $this->assertReceipts([60.0, 0.0], $owner.', vente du premier jour, soldée avec une aide', ...$financialYears);
			$this->assertEquals([120.0, 120.0], [$this->sumAmounts($lines['toCheck']), $this->sumAmounts($lines['unproven'])], $owner.', vente du premier jour, soldée avec une aide : à vérifier');

			$this->deleteOperations($financialYears);

		}

	}

	/**
	 * Une vente de 120,00 que son écriture ou celle de son solde ne dit ni payée ni impayée : elle ne compte aucune année, et ses
	 * 100,00 hors taxes se disent l'année où elle est soldée, ou celle de sa facture. Payée ensuite une autre année, elle y compte, et le
	 * doute reste à la première. Une somme à vérifier qui ne solde aucune vente n'en dit rien, ni la vente payée ensuite la même année,
	 * due de nouveau ou compensée avec un achat du même client.
	 */
	public function testSaleWithoutProofOfPayment(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();

		$getCredit = fn(int $position, string $day, array ...$counterparts) => [$position, $day, [['411', self::C, 120.0, NULL, $eThirdParty], ...$counterparts]];
		$getSale = fn(int $position, string $day, array ...$debits) => [$position, $day, [...$debits, ['701', self::C, 100.0], ['44571', self::C, 20.0]]];
		$getReceipt = fn(int $position, string $day, float $amount) => [$position, $day, [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdParty]]];

		$sale = $getSale(0, '11-10', ['411', self::D, 120.0, NULL, $eThirdParty]);
		$suspense = ['471', self::D, 120.0];

		foreach([
			// Les écritures, les recettes de chaque année, ce qui reste dû, ce qui est à vérifier reçu puis payé, et les ventes sans preuve
			'soldée au 455 avec une aide' => [[$sale, $getCredit(1, '06-10', ['455', self::D, 180.0], ['743', self::C, 60.0])], [0.0, 60.0], [0 => 100.0], 120.0, 0.0, [[1, 100.0]]],
			'soldée au 108 avec le report à nouveau' => [[$sale, $getCredit(1, '06-10', ['108', self::D, 150.0], ['129', self::C, 30.0])], [0.0, 0.0], [0 => 100.0], 120.0, 0.0, [[1, 100.0]]],
			'soldée au 455 avec un stock' => [[$sale, $getCredit(1, '06-10', ['455', self::D, 90.0], ['37', self::D, 30.0])], [0.0, 0.0], [0 => 100.0], 120.0, 0.0, [[1, 100.0]]],
			'soldée contre un 467' => [[$sale, $getCredit(1, '06-10', ['467', self::D, 120.0])], [0.0, 0.0], [0 => 100.0], 120.0, 0.0, [[1, 100.0]]],
			'soldée contre un 471' => [[$sale, $getCredit(1, '06-10', $suspense)], [0.0, 0.0], [0 => 100.0], 120.0, 0.0, [[1, 100.0]]],
			'soldée contre un 471 avant sa facture' => [[$getCredit(0, '12-10', $suspense), $getSale(1, '01-20', ['411', self::D, 120.0, NULL, $eThirdParty])], [0.0, 0.0], [], 120.0, 0.0, [[1, 100.0]]],
			'compensée avec un fournisseur d\'un autre nom' => [[$sale, $getCredit(1, '06-10', ['401', self::D, 120.0, NULL, $eThirdPartyOther])], [0.0, 0.0], [0 => 100.0], 120.0, 0.0, [[1, 100.0]]],
			'éteinte par un achat, sans nom' => [[$getSale(0, '11-10', ['411', self::D, 120.0]), [1, '06-10', [['606', self::D, 100.0], ['44566', self::D, 20.0], ['411', self::C, 120.0]]]], [0.0, 0.0], [0 => 100.0], 120.0, 0.0, [[1, 100.0]]],
			'éteinte par un achat, sans nom, puis payée à moitié l\'année d\'après' => [[$getSale(0, '11-10', ['411', self::D, 120.0]), [0, '12-10', [['606', self::D, 100.0], ['44566', self::D, 20.0], ['411', self::C, 120.0]]], [1, '02-10', [['512', self::D, 60.0], ['411', self::C, 60.0]]]], [0.0, 50.0], [], 120.0, 0.0, [[0, 100.0]]],
			'part au 467' => [[$getSale(0, '11-10', ['411', self::D, 72.0, NULL, $eThirdParty], ['467', self::D, 48.0]), $getReceipt(1, '02-10', 72.0)], [0.0, 60.0], [0 => 60.0], 48.0, 0.0, [[0, 40.0]]],
			'part au 471' => [[$getSale(0, '11-10', ['411', self::D, 72.0, NULL, $eThirdParty], ['471', self::D, 48.0]), $getReceipt(1, '02-10', 72.0)], [0.0, 60.0], [0 => 60.0], 48.0, 0.0, [[0, 40.0]]],
			'avance jamais enregistrée' => [[$getSale(0, '11-10', ['4191', self::D, 30.0, NULL, $eThirdParty], ['411', self::D, 90.0, NULL, $eThirdParty]), $getReceipt(1, '02-10', 90.0)], [0.0, 75.0], [0 => 75.0], 30.0, 0.0, [[0, 25.0]]],

			'sans vente' => [[$getCredit(1, '06-10', $suspense)], [0.0, 0.0], [], 120.0, 0.0, []],
			'payée ensuite, la même année' => [[$sale, $getCredit(1, '06-10', $suspense), $getReceipt(1, '08-10', 120.0)], [0.0, 100.0], [0 => 100.0], 120.0, 0.0, []],
			'payée ensuite, l\'année d\'après' => [[$sale, $getCredit(0, '12-10', $suspense), $getReceipt(1, '02-10', 120.0)], [0.0, 100.0], [], 120.0, 0.0, [[0, 100.0]]],
			'payée ensuite à moitié, l\'année d\'après' => [[$sale, $getCredit(0, '12-10', $suspense), $getReceipt(1, '02-10', 60.0)], [0.0, 50.0], [], 120.0, 0.0, [[0, 50.0], [0, 50.0]]],
			'éteinte sous sa lettre, puis payée la même année' => [[
				$getSale(0, '11-10', ['411', self::D, 120.0, NULL, $eThirdParty, 'AA']),
				[0, '11-20', [['411', self::C, 120.0, NULL, $eThirdParty, 'AA'], $suspense]],
				$getReceipt(0, '12-10', 120.0),
			], [100.0, 0.0], [], 120.0, 0.0, []],
			'compensée avec un achat, puis payée l\'année d\'après' => [[$sale, $getCredit(0, '12-10', ['606', self::D, 100.0], ['44566', self::D, 20.0]), $getReceipt(1, '02-10', 120.0)], [0.0, 100.0], [0 => 100.0], 120.0, 0.0, []],
			'due de nouveau' => [[$sale, $getCredit(0, '12-10', $suspense), [1, '02-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['512', self::C, 120.0]]]], [0.0, 0.0], [1 => 100.0], 120.0, 120.0, []],
			'compensée avec un achat du même client' => [[$sale, $getCredit(1, '06-10', ['606', self::D, 100.0], ['44566', self::D, 20.0])], [0.0, 100.0], [0 => 100.0], 0.0, 0.0, []],
			'une consigne' => [[[0, '11-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['467', self::C, 120.0]]], $getCredit(1, '06-10', $suspense)], [0.0, 0.0], [], 120.0, 0.0, []],
			'une dépense refacturée' => [[[0, '11-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['606', self::C, 100.0], ['44566', self::C, 20.0]]], $getCredit(1, '06-10', $suspense)], [0.0, 0.0], [0 => 100.0], 120.0, 0.0, []],
		] as $label => [$entries, $receipts, $unpaid, $toCheck, $toCheckPaid, $unproven]) {

			$lines = $this->assertEntries($label, $entries, $receipts, $unpaid, $toCheck, $toCheckPaid);

			$this->assertEquals($unproven, array_map(fn(array $line) => [(int)substr($line['date'], 0, 4) - $this->year, $line['amount']], $lines['unproven']), $label.' : les ventes dont rien ne dit si elles sont payées');

		}

		// Une consigne n'est pas une vente : ce que le client en paie ensuite est à vérifier, qu'un compte d'attente ou un achat l'ait soldée
		foreach(['un 471' => [$suspense], 'un achat' => [['606', self::D, 100.0], ['44566', self::D, 20.0]]] as $label => $counterparts) {

			$lines = $this->assertEntries('une consigne soldée par '.$label.', puis un règlement', [
				[0, '11-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['467', self::C, 120.0]]],
				$getCredit(0, '12-10', ...$counterparts),
				$getReceipt(1, '02-10', 60.0),
			], [0.0, 0.0], [], 180.0);

			$this->assertEquals([], $lines['unproven'], 'une consigne soldée par '.$label.', puis un règlement : rien à dire');

		}

		// Soldée la deuxième année contre un compte d'attente, et payée la troisième sous sa pièce : seul ce que le paiement en laisse est douteux
		foreach([
			'payée en entier sous sa pièce' => [120.0, 100.0, [0 => 100.0, 1 => 100.0], []],
			'payée en partie sous sa pièce' => [60.0, 50.0, [0 => 100.0, 1 => 50.0], [[1, 50.0]]],
		] as $label => [$amount, $receipts, $unpaid, $unproven]) {

			$financialYears = [...$this->createFinancialYears(TRUE), $this->createFinancialYear($this->year + 2, TRUE)];

			$this->sell($financialYears[0], $this->year.'-11-10', 120.0, TRUE, 'F1', $eThirdParty);
			$this->write($financialYears[1], ($this->year + 1).'-06-10', [$suspense, ['411', self::C, 120.0, NULL, $eThirdParty]]);
			$this->pay($financialYears[2], ($this->year + 2).'-02-10', $amount, 'F1', $eThirdParty);

			$lines = $this->assertReceipts([0.0, 0.0, $receipts], $label, ...$financialYears);

			$this->assertEquals([$unpaid, 120.0], [$this->getUnpaid($lines), $this->sumAmounts($lines['toCheck'])], $label.' : ce qui reste dû, et le crédit à vérifier');
			$this->assertEquals($unproven, array_map(fn(array $line) => [(int)substr($line['date'], 0, 4) - $this->year, $line['amount']], $lines['unproven']), $label.' : la part dont rien ne dit si elle est payée');

			$this->deleteOperations($financialYears);

		}

		// Seul l'exercice où elle est soldée la dit
		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$this->write($eFinancialYearBefore, $this->year.'-11-10', $sale[2]);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-06-10', [$suspense, ['411', self::C, 120.0, NULL, $eThirdParty]]);

		$this->assertEquals([[], 100.0], [$this->getLines($eFinancialYearBefore)['unproven'], $this->sumAmounts($this->getLines($eFinancialYearAfter)['unproven'])], 'chaque exercice, lu seul');

		// Une vente annexe compte déjà à sa date
		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$this->setIncomeCategory('707', $eFinancialYearBefore, \account\Account::COMMERCIAL_SALES);
		$this->write($eFinancialYearBefore, $this->year.'-11-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['707', self::C, 100.0], ['44571', self::C, 20.0]]);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-06-10', [$suspense, ['411', self::C, 120.0, NULL, $eThirdParty]]);

		$this->assertEquals([], $this->assertReceipts([100.0, 0.0], 'vente annexe', $eFinancialYearBefore, $eFinancialYearAfter)['unproven'], 'vente annexe : rien à dire');

	}

	/**
	 * Une vente de 120,00 passée en perte ne compte pas, et rien n'est à vérifier. À côté de la perte, la banque dit ce qu'elle a reçu. La part
	 * d'un compte courant compte, celle d'un compte d'attente non, et rien ne dit si l'une ou l'autre est payée. Payée ensuite, la vente compte à cette date pour son hors taxes.
	 */
	public function testSaleLostByItsCustomer(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getCredit = fn(int $position, string $day, array ...$counterparts) => [$position, $day, [['411', self::C, 120.0, NULL, $eThirdParty], ...$counterparts]];
		$getReceipt = fn(int $position, string $day, float $amount) => [$position, $day, [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdParty]]];

		$sale = [0, '11-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 20.0]]];

		foreach(['654', '671'] as $loss) {

			foreach([
				// Les écritures, les recettes de chaque année, ce qui reste dû, ce qui est à vérifier reçu puis payé, et les ventes sans preuve
				'seule' => [[$sale, $getCredit(1, '06-10', [$loss, self::D, 120.0])], [0.0, 0.0], [0 => 100.0], 0.0, 0.0, []],
				'avec sa TVA' => [[$sale, $getCredit(1, '06-10', [$loss, self::D, 100.0], ['44571', self::D, 20.0])], [0.0, 0.0], [0 => 100.0], 0.0, 0.0, []],
				'à côté du 455' => [[$sale, $getCredit(1, '06-10', [$loss, self::D, 20.0], ['455', self::D, 100.0])], [0.0, 83.33], [0 => 100.0], 0.0, 0.0, [[1, 83.33]]],
				'à côté du 108' => [[$sale, $getCredit(1, '06-10', [$loss, self::D, 20.0], ['108', self::D, 100.0])], [0.0, 83.33], [0 => 100.0], 0.0, 0.0, [[1, 83.33]]],
				'à côté du 467' => [[$sale, $getCredit(1, '06-10', [$loss, self::D, 20.0], ['467', self::D, 100.0])], [0.0, 0.0], [0 => 100.0], 120.0, 0.0, [[1, 100.0]]],
				'à côté du 471' => [[$sale, $getCredit(1, '06-10', [$loss, self::D, 20.0], ['471', self::D, 100.0])], [0.0, 0.0], [0 => 100.0], 120.0, 0.0, [[1, 100.0]]],
				'à côté de la banque' => [[$sale, $getCredit(1, '06-10', [$loss, self::D, 48.0], ['512', self::D, 72.0])], [0.0, 60.0], [0 => 100.0], 0.0, 0.0, []],
				'à côté de la banque et du 455' => [[$sale, $getCredit(1, '06-10', [$loss, self::D, 20.0], ['512', self::D, 60.0], ['455', self::D, 40.0])], [0.0, 83.33], [0 => 100.0], 0.0, 0.0, [[1, 33.33]]],
				'à côté de la banque, du 455 et d\'un stock' => [[$sale, $getCredit(1, '06-10', [$loss, self::D, 10.0], ['512', self::D, 60.0], ['455', self::D, 30.0], ['37', self::D, 20.0])], [0.0, 50.0], [0 => 100.0], 60.0, 0.0, [[1, 50.0]]],
				'à côté du 455 et du 467' => [[$sale, $getCredit(1, '06-10', [$loss, self::D, 20.0], ['455', self::D, 40.0], ['467', self::D, 60.0])], [0.0, 33.33], [0 => 100.0], 80.0, 0.0, [[1, 33.33], [1, 66.67]]],
				'à côté du 455 et du report à nouveau' => [[$sale, $getCredit(1, '06-10', [$loss, self::D, 20.0], ['455', self::D, 70.0], ['129', self::D, 30.0])], [0.0, 0.0], [0 => 100.0], 120.0, 0.0, [[1, 100.0]]],
				'à côté du 455, d\'un 471 et d\'un produit' => [[$sale, $getCredit(1, '06-10', [$loss, self::D, 10.0], ['455', self::D, 40.0], ['471', self::D, 230.0], ['758', self::C, 160.0])], [0.0, 150.0], [0 => 100.0], 120.0, 0.0, [[1, 100.0]]],
				'à côté d\'une dette envers ce client' => [[$sale, $getCredit(1, '06-10', [$loss, self::D, 20.0], ['401', self::D, 100.0, NULL, $eThirdParty])], [0.0, 83.33], [0 => 100.0], 0.0, 0.0, []],
				'payée ensuite, la même année' => [[$sale, $getCredit(1, '06-10', [$loss, self::D, 120.0]), $getReceipt(1, '08-10', 120.0)], [0.0, 100.0], [0 => 100.0], 0.0, 0.0, []],
				'payée ensuite, l\'année d\'après' => [[$sale, $getCredit(0, '12-10', [$loss, self::D, 120.0]), $getReceipt(1, '02-10', 120.0)], [0.0, 100.0], [], 0.0, 0.0, []],
				'payée ensuite à moitié, l\'année d\'après' => [[$sale, $getCredit(0, '12-10', [$loss, self::D, 120.0]), $getReceipt(1, '02-10', 60.0)], [0.0, 50.0], [], 0.0, 0.0, []],
				'seule, puis à côté du 455 l\'année d\'après' => [[$sale, $getCredit(0, '12-10', [$loss, self::D, 120.0]), $getCredit(1, '06-10', [$loss, self::D, 20.0], ['455', self::D, 100.0])], [0.0, 83.33], [], 0.0, 20.0, [[1, 83.33]]],
			] as $label => [$entries, $receipts, $unpaid, $toCheck, $toCheckPaid, $unproven]) {

				$lines = $this->assertEntries($loss.' '.$label, $entries, $receipts, $unpaid, $toCheck, $toCheckPaid);

				$this->assertEquals($unproven, array_map(fn(array $line) => [(int)substr($line['date'], 0, 4) - $this->year, $line['amount']], $lines['unproven']), $loss.' '.$label.' : les ventes dont rien ne dit si elles sont payées');

			}

			// Le client n'a aucune vente : ce que l'associé a reçu compte taxe comprise, et rien ne dit qu'il l'a reçu
			$lines = $this->assertEntries($loss.' à côté du 455, sans vente', [$getCredit(1, '06-10', [$loss, self::D, 20.0], ['455', self::D, 100.0])], [0.0, 100.0], [], 0.0, 20.0, 100.0);

			$this->assertEquals(100.0, $this->sumAmounts($lines['unproven']), $loss.' à côté du 455, sans vente : compté, sans preuve');

			// Le client paie une vente éteinte : la perte, encore due, puis celle dont rien ne dit si elle est payée, puis celle qu'un achat a compensée
			$getSaleTo = fn(\thirdParty\ThirdParty $eThirdPartySold, string $day, float $amount, float $ht) => [0, $day, [['411', self::D, $amount, NULL, $eThirdPartySold], ['701', self::C, $ht], ['44571', self::C, round($amount - $ht, 2)]]];
			$getSale = fn(string $day, float $amount, float $ht) => $getSaleTo($eThirdParty, $day, $amount, $ht);
			$getSettled = fn(string $day, float $amount, string $account) => [0, $day, [[$account, self::D, $amount], ['411', self::C, $amount, NULL, $eThirdParty]]];

			$purchased = $getCredit(0, '04-10', ['606', self::D, 100.0], ['44566', self::D, 20.0]);

			foreach([
				'une vente compensée du même montant et une perte' => [[$getSale('03-10', 120.0, 100.0), $purchased, $getSale('05-10', 600.0, 500.0), $getSettled('12-20', 600.0, $loss), $getReceipt(1, '02-10', 120.0)], [100.0, 100.0], 0.0, [[1, 100.0]]],
				'une vente compensée et une perte du même montant' => [[$getSale('03-10', 120.0, 100.0), $purchased, $getSale('05-10', 120.0, 100.0), $getSettled('12-20', 120.0, $loss), $getReceipt(1, '02-10', 120.0)], [100.0, 100.0], 0.0, []],
				'deux pertes, la plus ancienne du même montant' => [[$getSale('03-10', 120.0, 113.74), $getSettled('04-10', 120.0, $loss), $getSale('05-10', 600.0, 500.0), $getSettled('06-10', 600.0, $loss), $getReceipt(1, '02-10', 120.0)], [0.0, 100.0], 0.0, []],
				'une vente compensée d\'un autre montant et une perte' => [[$getSale('03-10', 120.0, 100.0), $purchased, $getSale('05-10', 600.0, 500.0), $getSettled('12-20', 600.0, $loss), $getReceipt(1, '02-10', 60.0)], [100.0, 50.0], 0.0, []],
				'un achat sans nom du même montant et une perte' => [[
					$getSaleTo($eThirdPartyEmpty, '03-10', 120.0, 100.0),
					[0, '04-10', [['606', self::D, 100.0], ['44566', self::D, 20.0], ['411', self::C, 120.0]]],
					$getSaleTo($eThirdPartyEmpty, '05-10', 600.0, 500.0),
					[0, '12-20', [[$loss, self::D, 600.0], ['411', self::C, 600.0]]],
					[1, '02-10', [['512', self::D, 120.0], ['411', self::C, 120.0]]],
				], [0.0, 100.0], 120.0, [[0, 100.0]]],
				'un 471 du même montant, plus récent, et une perte' => [[$getSale('03-10', 120.0, 113.74), $getSale('05-10', 600.0, 500.0), $getSettled('06-20', 600.0, $loss), $getSettled('11-10', 120.0, '471'), $getReceipt(1, '02-10', 120.0)], [0.0, 100.0], 120.0, [[0, 113.74]]],
				'une vente compensée du même montant et un 471' => [[$getSale('03-10', 120.0, 100.0), $purchased, $getSale('05-10', 240.0, 200.0), $getSettled('06-10', 240.0, '471'), $getReceipt(1, '02-10', 120.0)], [100.0, 100.0], 240.0, [[0, 100.0], [1, 100.0], [0, 100.0]]],
				'deux 471, le plus ancien du même montant' => [[$getSale('03-10', 120.0, 113.74), $getSettled('04-10', 120.0, '471'), $getSale('05-10', 600.0, 500.0), $getSettled('06-10', 600.0, '471'), $getReceipt(1, '02-10', 120.0)], [0.0, 113.74], 720.0, [[0, 113.74], [0, 500.0]]],
				'deux 471, aucun du même montant' => [[$getSale('03-10', 120.0, 113.74), $getSettled('04-10', 120.0, '471'), $getSale('05-10', 600.0, 500.0), $getSettled('06-10', 600.0, '471'), $getReceipt(1, '02-10', 60.0)], [0.0, 50.0], 720.0, [[0, 50.0], [0, 113.74], [0, 450.0]]],
			] as $label => [$entries, $receipts, $toCheck, $unproven]) {

				$lines = $this->assertEntries($loss.', '.$label, $entries, $receipts, [], $toCheck);

				$this->assertEquals($unproven, array_map(fn(array $line) => [(int)substr($line['date'], 0, 4) - $this->year, $line['amount']], $lines['unproven']), $loss.', '.$label.' : les années qui ne sont pas sûres');

			}

		}

		// Une remise, un escompte ou un écart éteint la dette : le client paie d'abord la vente dont rien ne dit si elle est payée
		foreach(['6238', '658', '665'] as $gap) {

			$lines = $this->assertEntries($gap.' du même montant et un 471', [
				[0, '03-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 113.74], ['44571', self::C, 6.26]]],
				[0, '04-10', [[$gap, self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
				[0, '05-10', [['411', self::D, 240.0, NULL, $eThirdParty], ['701', self::C, 200.0], ['44571', self::C, 40.0]]],
				[0, '06-10', [['471', self::D, 240.0], ['411', self::C, 240.0, NULL, $eThirdParty]]],
				$getReceipt(1, '02-10', 120.0),
			], [0.0, 100.0], [], 240.0);

			$this->assertEquals([100.0, 100.0], array_column($lines['unproven'], 'amount'), $gap.' du même montant et un 471 : seule la vente au 471 n\'est pas sûre');

			$this->assertEntries($gap.' de deux ventes, la plus ancienne du même montant', [
				[0, '03-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 113.74], ['44571', self::C, 6.26]]],
				[0, '04-10', [[$gap, self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
				[0, '05-10', [['411', self::D, 600.0, NULL, $eThirdParty], ['701', self::C, 500.0], ['44571', self::C, 100.0]]],
				[0, '06-10', [[$gap, self::D, 600.0], ['411', self::C, 600.0, NULL, $eThirdParty]]],
				$getReceipt(1, '02-10', 120.0),
			], [0.0, 113.74]);

			// À côté d'une vente compensée du même montant, la plus récente. La pièce dit quelle vente est remise
			$lines = $this->assertEntries($gap.', plus récent qu\'une vente compensée', [
				[0, '03-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
				$getCredit(0, '04-10', ['606', self::D, 100.0], ['44566', self::D, 20.0]),
				[0, '05-10', [['411', self::D, 120.0, 'F2', $eThirdParty], ['701', self::C, 113.74], ['44571', self::C, 6.26]]],
				[0, '06-10', [[$gap, self::D, 120.0], ['411', self::C, 120.0, 'F2', $eThirdParty]]],
				$getReceipt(1, '02-10', 120.0),
			], [100.0, 113.74]);

			$this->assertEquals([113.74], array_column($lines['unproven'], 'amount'), $gap.', plus récent qu\'une vente compensée : l\'année du paiement n\'est pas sûre');

			$lines = $this->assertEntries($gap.', plus ancien qu\'une vente compensée', [
				[0, '03-10', [['411', self::D, 120.0, 'F2', $eThirdParty], ['701', self::C, 113.74], ['44571', self::C, 6.26]]],
				[0, '04-10', [[$gap, self::D, 120.0], ['411', self::C, 120.0, 'F2', $eThirdParty]]],
				[0, '05-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
				$getCredit(0, '06-10', ['606', self::D, 100.0], ['44566', self::D, 20.0]),
				$getReceipt(1, '02-10', 120.0),
			], [0.0, 100.0], [0 => 100.0], 120.0);

			$this->assertEquals([], $lines['unproven'], $gap.', plus ancien qu\'une vente compensée : rien à dire');

		}

		// Soldée au 658, puis payée : la vente dit de même le hors taxes de son règlement
		$lines = $this->assertEntries('658, puis un règlement', [$sale, $getCredit(0, '12-10', ['658', self::D, 120.0]), $getReceipt(1, '02-10', 120.0)], [0.0, 100.0]);

		$this->assertEquals([], $lines['unproven'], '658, puis un règlement : rien à dire');

		// Perdue avant des exercices manquants ou un livre des recettes, une vente est oubliée comme celles qui restaient dues : le règlement est celui d'une autre
		foreach(['des exercices manquants' => FALSE, 'un livre des recettes' => TRUE] as $gap => $hasBook) {

			$this->year += 10;

			$eFinancialYearLost = $this->createFinancialYear($this->year, TRUE);

			$this->write($eFinancialYearLost, $this->year.'-05-10', [['411', self::D, 60.0, NULL, $eThirdParty], ['701', self::C, 50.0], ['44571', self::C, 10.0]]);
			$this->write($eFinancialYearLost, $this->year.'-12-20', [['654', self::D, 60.0], ['411', self::C, 60.0, NULL, $eThirdParty]]);

			if($hasBook) {
				$this->createFinancialYear($this->year + 1, TRUE, self::CASH, \financialYear\FinancialYear::CASH_RECEIPTS);
			}

			$this->year += 2;

			$eFinancialYearBefore = $this->createFinancialYear($this->year, TRUE);
			$eFinancialYearAfter = $this->createFinancialYear($this->year + 1, TRUE);

			$this->write($eFinancialYearBefore, $this->year.'-03-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 113.74], ['44571', self::C, 6.26]]);
			$this->write($eFinancialYearBefore, $this->year.'-04-10', [['606', self::D, 100.0], ['44566', self::D, 20.0], ['411', self::C, 120.0, NULL, $eThirdParty]]);
			$this->write($eFinancialYearAfter, ($this->year + 1).'-02-10', [['512', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]]);

			$lines = $this->assertReceipts([0.0, 113.74], 'une perte d\'avant '.$gap, $eFinancialYearBefore, $eFinancialYearAfter);

			$this->assertEquals([], $lines['unproven'], 'une perte d\'avant '.$gap.' : rien à dire');

		}

	}

	/**
	 * Une vente de 120,00 que la clôture passe en perte, avec sa créance ou après elle, ou que la structure passe en perte à la main : elle ne
	 * compte pas et n'est plus due. Payée ensuite, elle compte une fois, que le paiement soit au 758, en une ligne ou une par taux, ou au
	 * compte du client. Une provision la
	 * laisse due, et la reprise de cette provision ne compte pas.
	 */
	public function testSaleLostAtTheClosing(): void {

		$write = JournalSetting::HASH_LETTER_WRITE;
		$accrual = JournalSetting::HASH_LETTER_ACCRUAL;

		foreach([TRUE, FALSE] as $hasVat) {

			$ht = $hasVat ? 113.74 : 120.0;
			$eThirdParty = $this->createThirdParty();

			$getVat = fn(string $class, string $type) => $hasVat ? [[$class, $type, 6.26]] : [];
			$getSale = fn(string $classVat) => [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, $ht], ...$getVat($classVat, self::C)];

			$loss = [['654', self::D, $ht], ...$getVat('44588', self::D), ['411', self::C, 120.0, NULL, $eThirdParty]];
			$credited = [['512', self::D, 120.0], ['758', self::C, $ht], ...$getVat('44571', self::C)];
			$settled = [['512', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]];

			// Deux ventes de 120,00, à 20 % et à 5,5 %, sur la même facture
			$htRates = $hasVat ? 213.74 : 240.0;

			$getRates = fn(string $class, string $type) => [[$class, $type, $hasVat ? 100.0 : 120.0], [$class, $type, $hasVat ? 113.74 : 120.0]];
			$getRatesVat = fn(string $class, string $type) => $hasVat ? [[$class, $type, 26.26]] : [];

			$saleRates = [['411', self::D, 240.0, NULL, $eThirdParty], ...$getRates('701', self::C), ...$getRatesVat('44588', self::C)];
			$lossRates = [...$getRates('654', self::D), ...$getRatesVat('44588', self::D), ['411', self::C, 240.0, NULL, $eThirdParty]];
			$creditedRates = [['512', self::D, 240.0], ...$getRates('758', self::C), ...$getRatesVat('44571', self::C)];

			$closed = [[0, '12-31', $accrual, [...$getSale('44588'), ...$loss]]];
			$entered = [[0, '06-10', $write, $getSale('44588')], [0, '12-31', $write, $loss]];
			$accrued = [[0, '12-31', $accrual, $getSale('44588')], [1, '12-31', $accrual, $loss]];
			$provisioned = [[0, '06-10', $write, $getSale('44571')], [0, '12-31', $write, [['6817', self::D, $ht], ['491', self::C, $ht]]]];

			foreach([
				// Les écritures, les recettes des trois années et ce qui reste dû à la fin de chacune
				'constatée et perdue à la clôture' => [$closed, [0.0, 0.0, 0.0], []],
				'constatée et perdue à la clôture, payée au 758' => [[...$closed, [1, '03-10', $write, $credited]], [0.0, $ht, 0.0], []],
				'constatée et perdue à la clôture, payée au compte du client' => [[...$closed, [1, '03-10', $write, $settled]], [0.0, $ht, 0.0], []],
				'perdue à la main' => [$entered, [0.0, 0.0, 0.0], []],
				'perdue à la main, payée au 758' => [[...$entered, [1, '03-10', $write, $credited]], [0.0, $ht, 0.0], []],
				'perdue à la main, payée au compte du client' => [[...$entered, [1, '03-10', $write, $settled]], [0.0, $ht, 0.0], []],
				'à deux taux, constatée et perdue à la clôture, payée au 758' => [[[0, '12-31', $accrual, [...$saleRates, ...$lossRates]], [1, '03-10', $write, $creditedRates]], [0.0, $htRates, 0.0], []],
				'à deux taux, perdue à la main, payée au 758' => [[[0, '06-10', $write, $saleRates], [0, '12-31', $write, $lossRates], [1, '03-10', $write, $creditedRates]], [0.0, $htRates, 0.0], []],
				'constatée, perdue à la clôture suivante' => [$accrued, [0.0, 0.0, 0.0], [0 => $ht]],
				'constatée, perdue à la clôture suivante, payée au 758' => [[...$accrued, [2, '03-10', $write, $credited]], [0.0, 0.0, $ht], [0 => $ht]],
				'constatée, avec un avoir à établir' => [[[0, '12-31', $accrual, [...$getSale('44588'), ['411', self::C, 20.0, NULL, $eThirdParty], ['701', self::D, 20.0]]]], [0.0, 0.0, 0.0], [0 => $ht, 1 => $ht, 2 => $ht]],
				'provisionnée' => [$provisioned, [0.0, 0.0, 0.0], [0 => $ht, 1 => $ht, 2 => $ht]],
				'provisionnée, puis payée' => [[...$provisioned, [1, '03-10', $write, $settled], [1, '12-31', $write, [['491', self::D, $ht], ['7817', self::C, $ht]]]], [0.0, $ht, 0.0], [0 => $ht]],
			] as $case => [$entries, $receipts, $unpaid]) {

				$label = ($hasVat ? 'assujetti' : 'non assujetti').', '.$case;
				$financialYears = [...$this->createFinancialYears($hasVat), $this->createFinancialYear($this->year + 2, $hasVat)];

				foreach($entries as [$position, $day, $letter, $lines]) {
					$this->write($financialYears[$position], ($this->year + $position).'-'.$day, $lines, $letter);
				}

				$lines = $this->getLines(...$financialYears);

				$this->assertEquals($receipts, $this->readThreshold(...$financialYears), $label.' : les recettes du seuil');
				$this->assertEquals($unpaid, $this->getUnpaid($lines), $label.' : ce qui reste dû');
				$this->assertEquals([[], [], [], []], [$lines['toCheck'], $lines['toCheckPaid'], $lines['toCheckCounted'], $lines['unproven']], $label.' : rien à vérifier');

				$this->deleteOperations($financialYears);

			}

		}

	}

	/** La scène suivante reprend les mêmes comptes. */
	private function deleteOperations(array $financialYears): void {

		foreach($financialYears as $eFinancialYear) {
			Operation::model()
				->whereFinancialYear($eFinancialYear)
				->delete();
		}

	}

	/** Constatée au journal extournable et soldée en juin contre un compte courant, la vente compte une fois, à la date du solde, contre-passée ensuite ou non. */
	public function testReversableReceivableSettledByTheOwner(): void {

		foreach($this->eachCashTenure() as $tenure => [$hasVat, $pending, $eThirdParty]) {

			foreach(['108', '455'] as $owner) {

				foreach([FALSE, TRUE] as $isOpened) {

					$this->assertReversable($tenure.', soldée au '.$owner.($isOpened ? ', puis contre-passée' : ''), $hasVat, [
						[0, '06-10', JournalSetting::HASH_LETTER_WRITE, TRUE, $this->getSoldLines($hasVat, ['411', self::D, 120.0, 'F1', $eThirdParty], 100.0, $pending)],
						[0, '06-20', JournalSetting::HASH_LETTER_WRITE, FALSE, [[$owner, self::D, 120.0], ['411', self::C, 120.0, 'F1', $eThirdParty]]],
					], [$hasVat ? 100.0 : 120.0, 0.0], isOpened: $isOpened);

				}

			}

		}

	}

	/**
	 * Sur une vente lettrée avec son règlement, le hors taxes est celui que lisent déjà la prévision de trésorerie
	 * (`LetteringLib::getSettledCounterparts()`) et le bilan d'entrée (`EntryBalanceLib::getHtRatio()`).
	 */
	public function testSameShareAsTheOtherReadings(): void {

		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$hash = $this->write($eFinancialYearBefore, $this->year.'-03-10', [['411', self::D, 226.0, 'F1', $eThirdParty, 'AA'], ['701', self::C, 100.0], ['44571', self::C, 6.0], ['706', self::C, 100.0], ['44571', self::C, 20.0]]);
		$this->pay($eFinancialYearBefore, $this->year.'-04-10', 113.0, 'F1', $eThirdParty, 'aa');
		Operation::model()->whereHash($hash)->whereLettering('AA')->update(['lettering' => 'aa']);

		$lines = $this->assertReceipts([100.0], 'règlement de moitié', $eFinancialYearBefore);

		$key = LetteringLib::getGroupKey($eFinancialYearBefore['id'], 'aa', '41100000', $eThirdParty['id']);
		$shares = LetteringLib::getSettledCounterparts(new \Collection([$eFinancialYearBefore]), [$key => ['financialYear' => $eFinancialYearBefore['id'], 'lettering' => 'aa', 'accountLabel' => '41100000', 'thirdParty' => $eThirdParty['id']]])[$key];

		foreach($lines['added'] as $line) {
			$this->assertEquals(round(113.0 * $shares[$line['accountLabel']], 2), $line['amount'], $line['accountLabel'].' : la part de la prévision de trésorerie');
		}

		$ratio = \financialYear\EntryBalanceLib::getHtRatio(iterator_to_array(Operation::model()->select(['accountLabel', 'type', 'amount'])->whereHash($hash)->getCollection()));
		$this->assertEquals(round(113.0 * $ratio, 2), $this->sumAmounts($lines['added']), 'la part hors taxes du bilan d\'entrée');

	}

	/**
	 * Ce qu'un client doit sans que l'écriture dise une vente ne compte pas à son paiement, et reste à vérifier : une consigne,
	 * un matériel cédé, une créance apportée par un associé, un compte de produit qui n'encaisse rien. La vente de la même pièce
	 * garde son hors taxes exact, et une subvention d'équipement sort des recettes sans rien à vérifier.
	 */
	public function testDebitWithoutASale(): void {

		$sale = [['701', self::C, 100.0], ['44571', self::C, 20.0]];

		foreach([
			'consigne au 4196' => [132.0, [...$sale, ['4196', self::C, 12.0]], 100.0, 12.0],
			'consigne au 467' => [132.0, [...$sale, ['467', self::C, 12.0]], 100.0, 12.0],
			'matériel cédé' => [12000.0, [['215', self::C, 10000.0], ['44571', self::C, 2000.0]], 0.0, 10000.0],
			'créance apportée' => [500.0, [['455', self::C, 500.0]], 0.0, 500.0],
			'transfert de charges' => [1000.0, [['791', self::C, 1000.0]], 0.0, 1000.0],
			'reprise' => [1000.0, [['781', self::C, 1000.0]], 0.0, 1000.0],
			'production immobilisée' => [1000.0, [['721', self::C, 1000.0]], 0.0, 1000.0],
			'stock' => [50.0, [['603', self::C, 50.0]], 0.0, 50.0],
			'subvention d\'équipement' => [24500.0, [['131', self::C, 24500.0]], 0.0, 0.0],
			'produit au 758, sa TVA à la déduction' => [1344.0, [['44566', self::C, 224.0], ['758', self::C, 1120.0]], 1120.0, 0.0],
		] as $label => [$amount, $counterparts, $receipts, $toCheck]) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

			$eThirdParty = $this->createThirdParty();
			$this->write($eFinancialYearBefore, $this->year.'-12-10', [['411', self::D, $amount, 'F1', $eThirdParty], ...$counterparts]);

			$lines = $this->getLines($eFinancialYearBefore);
			$this->assertEquals([], $lines['toCheck'], $label.' : rien à vérifier avant le paiement');
			$this->assertEquals($receipts > 0.0 ? [0 => $receipts] : [], $this->getUnpaid($lines), $label.' : seule la vente est dite due');

			$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-10', $amount, 'F1', $eThirdParty);

			$lines = $this->getLines($eFinancialYearBefore, $eFinancialYearAfter);
			$this->assertEquals([$receipts, $receipts], [$this->sumAmounts($lines['replaced']), $this->sumAmounts($lines['added'])], $label.' : seule la vente passe au paiement');
			$this->assertEquals($toCheck, $this->sumAmounts($lines['toCheck']), $label.' : à vérifier au paiement');
			$this->assertEquals($receipts > 0.0 ? [CollectedIncomeLib::RATE_EXACT] : [], array_values(array_unique(array_column($lines['added'], 'rate'))), $label.' : le hors taxes de la vente est connu');

		}

		// Sur un compte collectif, un règlement paie la part à vérifier au même rapport que les ventes, sans changer leur taux
		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$this->sell($eFinancialYearBefore, $this->year.'-03-10', 120.0, TRUE);
		$this->write($eFinancialYearBefore, $this->year.'-03-11', [['411', self::D, 120.0], ['467', self::C, 120.0]]);
		$this->pay($eFinancialYearBefore, $this->year.'-04-10', 300.0);

		// 240,00 paient 100,00 hors taxes et 120,00 à vérifier, et rien n'explique les 60,00 de plus, comptés taxe comprise
		$lines = $this->assertReceipts([160.0], 'compte collectif', $eFinancialYearBefore);
		$this->assertEquals(60.0, $this->sumAmounts($lines['toCheckCounted']), 'compte collectif : le surplus');
		$this->assertEquals([CollectedIncomeLib::RATE_EXACT, CollectedIncomeLib::RATE_NONE], array_values(array_unique(array_column($lines['added'], 'rate'))), 'compte collectif : la part à vérifier ne change pas le taux des ventes');
		$this->assertEquals(120.0, $this->sumAmounts($lines['toCheck']), 'compte collectif : la part à vérifier');

		// Le numéro du règlement revient l'année d'après sur un débit que rien n'explique, qu'il n'a pas payé d'avance
		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$this->sell($eFinancialYearBefore, $this->year.'-03-10', 120.0, TRUE);
		$this->pay($eFinancialYearBefore, $this->year.'-04-10', 120.0, 'F1');
		$this->write($eFinancialYearAfter, ($this->year + 1).'-04-10', [['411', self::D, 120.0, 'F1'], ['467', self::C, 120.0]]);

		$lines = $this->assertReceipts([100.0, 0.0], 'numéro qui revient', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([], $lines['toCheck'], 'numéro qui revient : le règlement d\'avant n\'est pas à vérifier');

	}

	/**
	 * Un acompte facturé 120,00, payé en entier ou de moitié, puis annulé par un avoir et rendu l'année suivante : ce qui avait
	 * compté se retire l'année où il est rendu, comme pour une facture ordinaire. Jamais payé, il ne compte ni ne se retire.
	 */
	public function testDepositGivenBack(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			foreach([FALSE, TRUE] as $isCollective) {

				foreach([120.0, 60.0, 0.0] as $paid) {

					[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears($hasVat);

					$eThirdParty = $isCollective ? new \thirdParty\ThirdParty() : $this->createThirdParty();
					$ht = $hasVat ? 100.0 : 120.0;
					$label = ($hasVat ? 'assujetti' : 'non assujetti').', '.($isCollective ? 'sans tiers' : 'avec un tiers').', '.$paid.' payés';

					$this->write($eFinancialYearBefore, $this->year.'-10-01', [['411', self::D, 120.0, NULL, $eThirdParty], ['4191', self::C, $ht, NULL, $eThirdParty], ...($hasVat ? [['44588', self::C, 20.0]] : [])]);

					if($paid > 0.0) {
						$this->pay($eFinancialYearBefore, $this->year.'-10-10', $paid, NULL, $eThirdParty);
					}

					$this->write($eFinancialYearAfter, ($this->year + 1).'-02-01', [['4191', self::D, $ht, NULL, $eThirdParty], ...($hasVat ? [['44588', self::D, 20.0]] : []), ['411', self::C, 120.0, NULL, $eThirdParty]]);

					if($paid > 0.0) {
						$this->write($eFinancialYearAfter, ($this->year + 1).'-02-10', [['411', self::D, $paid, NULL, $eThirdParty], ['512', self::C, $paid]]);
					}

					$receipts = round($paid * $ht / 120.0, 2);
					$lines = $this->assertReceipts([$receipts, -$receipts], $label, $eFinancialYearBefore, $eFinancialYearAfter);

					$this->assertEquals([], [...$lines['toCheck'], ...$lines['toCheckPaid']], $label.' : rien à vérifier');
					$this->assertEquals($paid < 120.0 ? [0 => $ht - $receipts] : [], $this->getUnpaid($lines), $label.' : l\'avoir solde ce qui restait dû');

				}

			}

		}

		// Rendu directement par la banque au compte de l'avance, sans avoir au compte du client
		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->write($eFinancialYearBefore, $this->year.'-10-01', [['411', self::D, 30.0, NULL, $eThirdParty], ['4191', self::C, 27.47, NULL, $eThirdParty], ['44588', self::C, 2.53]]);
		$this->pay($eFinancialYearBefore, $this->year.'-10-10', 30.0, NULL, $eThirdParty);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-02-10', [['4191', self::D, 27.47, NULL, $eThirdParty], ['44571', self::D, 2.53], ['512', self::C, 30.0]]);

		$lines = $this->assertReceipts([27.47, -27.47], 'rendu au 4191', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([CollectedIncomeLib::RATE_EXACT], array_values(array_unique(array_column($lines['added'], 'rate'))), 'rendu au 4191 : la TVA est dans les deux pièces');

		// Jamais payé, et rendu quand même : rien n'a compté, rien ne se retire
		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->write($eFinancialYearBefore, $this->year.'-10-01', [['411', self::D, 120.0, NULL, $eThirdParty], ['4191', self::C, 100.0, NULL, $eThirdParty], ['44588', self::C, 20.0]]);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-02-10', [['4191', self::D, 100.0, NULL, $eThirdParty], ['44571', self::D, 20.0], ['512', self::C, 120.0]]);

		$lines = $this->assertReceipts([0.0, 0.0], 'rendu sans avoir été payé', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([0.0, 100.0], [$this->sumAmounts($lines['toCheck']), $this->sumAmounts($lines['toCheckPaid'])], 'rendu sans avoir été payé : à vérifier');

		// Une avance de 30,00 et un trop-perçu de 60,00 d'avant le premier exercice, rendus dans l'année
		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$this->write($eFinancialYearBefore, $this->year.'-01-01', [['4191', self::C, 30.0, NULL, $eThirdParty], ['411', self::C, 60.0, NULL, $eThirdParty]], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);
		$this->write($eFinancialYearBefore, $this->year.'-02-01', [['4191', self::D, 30.0, NULL, $eThirdParty], ['512', self::C, 30.0]]);
		$this->write($eFinancialYearBefore, $this->year.'-02-02', [['411', self::D, 60.0, NULL, $eThirdParty], ['512', self::C, 60.0]]);

		$lines = $this->assertReceipts([-90.0], 'à-nouveaux rendus', $eFinancialYearBefore);
		$this->assertEquals([], $lines['toCheckPaid'], 'à-nouveaux rendus : rien à vérifier');

		// La même avance, annulée d'abord par un avoir au compte du client, puis rendue
		[$eFinancialYearBefore] = $this->createFinancialYears(FALSE);

		$this->write($eFinancialYearBefore, $this->year.'-01-01', [['4191', self::C, 120.0, NULL, $eThirdParty]], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);
		$this->write($eFinancialYearBefore, $this->year.'-02-01', [['4191', self::D, 120.0, NULL, $eThirdParty], ['411', self::C, 120.0, NULL, $eThirdParty]]);
		$this->write($eFinancialYearBefore, $this->year.'-02-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['512', self::C, 120.0]]);

		$lines = $this->assertReceipts([-120.0], 'à-nouveau annulé puis rendu', $eFinancialYearBefore);
		$this->assertEquals([], $lines['toCheckPaid'], 'à-nouveau annulé puis rendu : rien à vérifier');

	}

	/**
	 * Le livre et le seuil, lus par leurs propres méthodes : chacun retire et ajoute à travers sa liste de comptes. La vente de
	 * 110,00, dont 10,00 au 7084 que le seuil n'a pas, vaut 110,00 au livre et 100,00 au seuil, l'année où elle est payée.
	 */
	public function testTheTwoReadings(): void {

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->write($eFinancialYearBefore, $this->year.'-12-10', [['411', self::D, 132.0, 'F1', $eThirdParty], ['701', self::C, 100.0], ['7084', self::C, 10.0], ['44571', self::C, 22.0]]);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-10', 132.0, 'F1', $eThirdParty);
		$this->write($eFinancialYearBefore, $this->year.'-12-11', [['512', self::D, 60.0], ['701', self::C, 50.0], ['44571', self::C, 10.0]]);

		$lines = $this->getLines($eFinancialYearBefore, $eFinancialYearAfter);

		$this->assertEquals([50.0, 110.0], $this->readBook($lines, $eFinancialYearBefore, $eFinancialYearAfter), 'le livre');
		$this->assertEquals([50.0, 100.0], $this->readThreshold($eFinancialYearBefore, $eFinancialYearAfter), 'le seuil');

		// La vente de décembre que l'ouverture contre-passe, puis encaissée au produit
		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$this->sell($eFinancialYearBefore, $this->year.'-12-31', 120.0, TRUE, NULL, $eThirdParty);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', [['411', self::C, 120.0, 'Ouverture', $eThirdParty], ['701', self::D, 100.0], ['44571', self::D, 20.0]], JournalSetting::HASH_LETTER_RETAINED);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-02-10', [['512', self::D, 120.0], ['701', self::C, 100.0], ['44571', self::C, 20.0]], JournalSetting::HASH_LETTER_CASHFLOW);

		$lines = $this->getLines($eFinancialYearBefore, $eFinancialYearAfter);

		$this->assertEquals([0.0, 100.0], $this->readThreshold($eFinancialYearBefore, $eFinancialYearAfter), 'extourne de l\'ouverture : le seuil l\'écarte');
		$this->assertEquals([0.0, 0.0], $this->readBook($lines, $eFinancialYearBefore, $eFinancialYearAfter), 'extourne de l\'ouverture : le livre la lit encore, pour 100,00 en moins. Brancher cette classe demande que getSections() l\'écarte, et ce montant devient alors 100,00');

	}

	/**
	 * Une structure en trésorerie écrit sa clôture au journal extournable et ouvre l'exercice suivant, qui contre-passe ce journal.
	 * Les recettes et le total du seuil sont les mêmes.
	 *
	 * @param array $entries Une pièce par ligne : 0 pour le premier exercice ou 1 pour le suivant, mois et jour, lettre du groupe, au journal extournable ou non, écritures de `write()`
	 */
	private function assertReversable(string $label, bool $hasVat, array $entries, array $receipts, array $unpaid = [], float $toCheckPaid = 0.0, bool $isOpened = TRUE): array {

		$financialYears = $this->createFinancialYears($hasVat, self::CASH, self::CASH);
		$eJournalCode = JournalCodeLib::askReversable();

		foreach($entries as [$position, $day, $letter, $isReversable, $lines]) {

			$hash = $this->write($financialYears[$position], ($this->year + $position).'-'.$day, $lines, $letter);

			if($isReversable) {
				Operation::model()
					->whereHash($hash)
					->update(['journalCode' => $eJournalCode]);
			}

		}

		if($isOpened) {
			$this->reverse(...$financialYears);
		}

		$lines = $this->assertReceipts($receipts, $label, ...$financialYears);

		$this->assertEquals($receipts, $this->readThreshold(...$financialYears), $label.' : le total du seuil');
		$this->assertEquals($unpaid, $this->getUnpaid($lines), $label.' : ce qui reste dû');
		$this->assertEquals([0.0, $toCheckPaid, 0.0], [$this->sumAmounts($lines['toCheck']), $this->sumAmounts($lines['toCheckPaid']), $this->sumAmounts($lines['toCheckCounted'])], $label.' : à vérifier');

		// La scène suivante reprend le même compte sans nom
		foreach($financialYears as $eFinancialYear) {
			Operation::model()
				->whereFinancialYear($eFinancialYear)
				->delete();
		}

		return $lines;

	}

	/** Ce que l'ouverture du second exercice contre-passe du premier. */
	private function reverse(\financialYear\FinancialYear $eFinancialYearBefore, \financialYear\FinancialYear $eFinancialYearAfter): void {

		[, $ccOperation] = \financialYear\OpeningLib::getReversableData($eFinancialYearBefore, $eFinancialYearAfter, OperationLib::generateHash(JournalSetting::HASH_LETTER_RETAINED));

		foreach($ccOperation as $cOperation) {
			foreach($cOperation as $eOperation) {
				Operation::model()->insert($eOperation);
			}
		}

	}

	/** Les tenues d'une trésorerie, et le compte où la TVA d'une créance attend. */
	private function eachCashTenure(): iterable {

		foreach(['TVA à l\'encaissement' => '44588', 'TVA sur les débits' => '44587', 'sans TVA' => NULL] as $tenure => $pending) {
			foreach(['client nommé' => $this->createThirdParty(), 'sans nom' => new \thirdParty\ThirdParty()] as $customer => $eThirdParty) {
				yield $tenure.', '.$customer => [$pending !== NULL, (string)$pending, $eThirdParty];
			}
		}

	}

	/** Une ligne de client ou de banque, en face d'un produit au 701 et de sa TVA quand la structure y est assujettie. */
	private function getSoldLines(bool $hasVat, array $line, float $ht, string $vatAccount): array {

		$type = ($line[1] === self::D) ? self::C : self::D;

		return [$line, ['701', $type, $hasVat ? $ht : $line[2]], ...($hasVat ? [[$vatAccount, $type, round($line[2] - $ht, 2)]] : [])];

	}

	/**
	 * La clôture constate 66,20 à recevoir d'un client dont 30,00 sont déjà importés au produit, et la structure retire ces 30,00 au
	 * journal extournable. Avant l'ouverture, le client doit 36,20 ; après, les livres n'en disent plus rien et le règlement compte.
	 */
	public function testCorrectionOfAClosingAccrual(): void {

		foreach($this->eachCashTenure() as $tenure => [$hasVat, $pending, $eThirdParty]) {

			$getCustomer = fn(string $type, float $amount, float $ht) => $this->getSoldLines($hasVat, ['411', $type, $amount, 'F1', $eThirdParty], $ht, $pending);
			$getReceived = fn(float $amount, float $ht) => $this->getSoldLines($hasVat, ['512', self::D, $amount], $ht, '44571');

			$entries = [
				[0, '10-10', JournalSetting::HASH_LETTER_CASHFLOW, FALSE, $getReceived(99.3, 90.0)],
				[0, '12-31', JournalSetting::HASH_LETTER_ACCRUAL, TRUE, $getCustomer(self::D, 66.2, 60.0)],
				[0, '12-20', JournalSetting::HASH_LETTER_IMPORT_SELLING, FALSE, $getReceived(30.0, 27.19)],
				[0, '12-31', JournalSetting::HASH_LETTER_WRITE, TRUE, $getCustomer(self::C, 30.0, 27.19)],
			];

			[$receivedBefore, $receivedAfter] = $hasVat ? [117.19, 32.81] : [129.3, 36.2];

			$this->assertReversable($tenure.', suivant pas ouvert', $hasVat, $entries, [$receivedBefore, 0.0], [0 => $receivedAfter, 1 => $receivedAfter], isOpened: FALSE);

			$entries[] = [1, '01-15', JournalSetting::HASH_LETTER_IMPORT_SELLING, FALSE, $getReceived(36.2, 32.81)];

			$this->assertReversable($tenure.', suivant ouvert', $hasVat, $entries, [$receivedBefore, $receivedAfter]);

			// La même correction, écrite en perte
			$entries[3][4] = array_map(fn(array $line) => ($line[0] === '701') ? ['654', ...array_slice($line, 1)] : $line, $entries[3][4]);

			$this->assertReversable($tenure.', corrigée par une perte', $hasVat, $entries, [$receivedBefore, $receivedAfter]);

		}

	}

	/** Sans les deux extournes, sur un autre compte ou un autre client, ou au-delà de la constatation, l'avoir n'annule aucune vente connue et reste à vérifier. */
	public function testCreditNoteBesideAClosingAccrual(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getAccrual = fn(float $amount, float $ht, \thirdParty\ThirdParty $eThirdPartyAccrual, string $account = '411') => [0, '12-31', JournalSetting::HASH_LETTER_ACCRUAL, TRUE, $this->getSoldLines(TRUE, [$account, self::D, $amount, 'F1', $eThirdPartyAccrual], $ht, '44588')];
		$getNote = fn(bool $isReversable, \thirdParty\ThirdParty $eThirdPartyNote, string $day = '12-31') => [0, $day, JournalSetting::HASH_LETTER_WRITE, $isReversable, $this->getSoldLines(TRUE, ['411', self::C, 30.0, 'F1', $eThirdPartyNote], 27.19, '44588')];

		foreach([
			'au journal ordinaire' => [$getAccrual(66.2, 60.0, $eThirdParty), $getNote(FALSE, $eThirdParty)],
			'sans constatation' => [$getNote(TRUE, $eThirdParty)],
			'la constatation d\'un autre client' => [$getAccrual(66.2, 60.0, $eThirdPartyOther), $getNote(TRUE, $eThirdParty)],
			'une constatation sans nom' => [$getAccrual(66.2, 60.0, $eThirdPartyEmpty), $getNote(TRUE, $eThirdParty)],
			'un avoir sans nom' => [$getAccrual(66.2, 60.0, $eThirdParty), $getNote(TRUE, $eThirdPartyEmpty)],
			'la constatation d\'un autre compte' => [$getAccrual(66.2, 60.0, $eThirdParty, '418'), $getNote(TRUE, $eThirdParty)],
			'plus grand que la constatation' => [$getAccrual(20.0, 18.13, $eThirdParty), $getNote(TRUE, $eThirdParty)],
			'le second de deux pour une constatation de 40' => [$getAccrual(40.0, 36.25, $eThirdParty), $getNote(TRUE, $eThirdParty, '12-30'), $getNote(TRUE, $eThirdParty)],
			'un même avoir dans chaque journal' => [$getAccrual(66.2, 60.0, $eThirdParty), $getNote(TRUE, $eThirdParty), $getNote(FALSE, $eThirdParty)],
		] as $label => $entries) {
			$this->assertReversable($label, TRUE, $entries, [0.0, 0.0], toCheckPaid: 30.0);
		}

		// La constatation que l'ouverture garde est une créance, que l'avoir réduit
		$this->assertReversable('une constatation gardée', TRUE, [array_replace($getAccrual(66.2, 60.0, $eThirdParty), [3 => FALSE]), $getNote(TRUE, $eThirdParty)], [0.0, 0.0], [0 => 32.81, 1 => 32.81]);

		$this->assertReversable('deux avoirs dans la constatation', TRUE, [$getAccrual(66.2, 60.0, $eThirdParty), $getNote(TRUE, $eThirdParty, '12-30'), $getNote(TRUE, $eThirdParty)], [0.0, 0.0]);

		// La correction ne touche pas la vente que le même client doit vraiment, et que la banque reçoit l'année d'après
		$this->assertReversable('à côté d\'une vente due', TRUE, [
			[0, '06-10', JournalSetting::HASH_LETTER_WRITE, FALSE, $this->getSoldLines(TRUE, ['411', self::D, 30.0, 'F2', $eThirdParty], 25.0, '44588')],
			$getAccrual(66.2, 60.0, $eThirdParty),
			$getNote(TRUE, $eThirdParty),
			[1, '01-15', JournalSetting::HASH_LETTER_CASHFLOW, FALSE, [['512', self::D, 30.0], ['411', self::C, 30.0, 'F2', $eThirdParty]]],
		], [0.0, 25.0], [0 => 25.0]);

	}

	/** L'avoir de l'exercice suivant ne corrige pas la constatation déjà contre-passée, et le règlement écrit au même journal qu'elle n'est pas un avoir. */
	public function testAccrualWithoutItsCorrection(): void {

		$eThirdParty = $this->createThirdParty();

		$getSold = fn(string $type, float $amount, float $ht) => $this->getSoldLines(TRUE, ['411', $type, $amount, 'F1', $eThirdParty], $ht, '44588');
		$letterReversal = JournalSetting::HASH_LETTER_ACCRUAL.JournalSetting::HASH_LETTER_RETAINED;

		$financialYears = $this->createFinancialYears(TRUE, self::CASH, self::CASH);
		$financialYears[] = $this->createFinancialYear($this->year + 2, TRUE);

		$this->write($financialYears[0], $this->year.'-12-31', $getSold(self::D, 66.2, 60.0), JournalSetting::HASH_LETTER_ACCRUAL);
		$this->write($financialYears[1], ($this->year + 1).'-01-01', $getSold(self::C, 66.2, 60.0), $letterReversal);
		$this->write($financialYears[1], ($this->year + 1).'-12-31', $getSold(self::C, 30.0, 27.19));
		$this->write($financialYears[2], ($this->year + 2).'-01-01', $getSold(self::D, 30.0, 27.19), JournalSetting::HASH_LETTER_RETAINED);

		$this->assertEquals(30.0, $this->sumAmounts($this->getLines(...$financialYears)['toCheckPaid']), 'l\'avoir d\'un autre exercice reste à vérifier');

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE, self::CASH, self::CASH);

		$this->write($eFinancialYearBefore, $this->year.'-12-31', $getSold(self::D, 66.2, 60.0), JournalSetting::HASH_LETTER_ACCRUAL);
		$this->pay($eFinancialYearBefore, $this->year.'-12-31', 30.0, 'F1', $eThirdParty);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', $getSold(self::C, 66.2, 60.0), $letterReversal);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', [['411', self::D, 30.0, 'F1', $eThirdParty], ['512', self::C, 30.0]], JournalSetting::HASH_LETTER_RETAINED);

		$this->assertEquals([30.0, 30.0], [$this->sumAmounts(array_filter(($lines = $this->getLines($eFinancialYearBefore, $eFinancialYearAfter))['added'], fn(array $line) => $line['date'] < ($this->year + 1).'-01-01')), $this->sumAmounts($lines['toCheckCounted'])], 'le règlement compte, à vérifier faute de vente');

	}

	/** Deux clôtures de suite constatent la même somme : la seconde attend encore d'être contre-passée, et reste due. */
	public function testSameClosingAccrualTwice(): void {

		foreach($this->eachCashTenure() as $tenure => [$hasVat, $pending, $eThirdParty]) {

			$accrual = $this->getSoldLines($hasVat, ['411', self::D, 120.0, 'F1', $eThirdParty], 100.0, $pending);

			$this->assertReversable($tenure, $hasVat, [
				[0, '12-31', JournalSetting::HASH_LETTER_ACCRUAL, TRUE, $accrual],
				[1, '12-31', JournalSetting::HASH_LETTER_ACCRUAL, TRUE, $accrual],
			], [0.0, 0.0], [1 => $hasVat ? 100.0 : 120.0]);

		}

	}

	/** Un exercice créé dont l'ouverture n'est pas jouée ne contre-passe rien, même quand l'ouverture d'avant a contre-passé le même montant. */
	public function testSameClosingAccrualBeforeTheNextOpening(): void {

		foreach($this->eachCashTenure() as $tenure => [$hasVat, $pending, $eThirdParty]) {

			$financialYears = [...$this->createFinancialYears($hasVat, self::CASH, self::CASH), $this->createFinancialYear($this->year + 2, $hasVat, self::CASH)];
			$ht = $hasVat ? 100.0 : 120.0;

			foreach([0, 1] as $position) {

				$hash = $this->write($financialYears[$position], $financialYears[$position]['endDate'], $this->getSoldLines($hasVat, ['411', self::D, 120.0, 'F1', $eThirdParty], 100.0, $pending), JournalSetting::HASH_LETTER_ACCRUAL);

				Operation::model()
					->whereHash($hash)
					->update(['journalCode' => JournalCodeLib::askReversable()]);

			}

			$this->reverse($financialYears[0], $financialYears[1]);

			$this->assertEquals([1 => $ht, 2 => $ht], $this->getUnpaid($this->getLines(...$financialYears)), $tenure.' : la seconde constatation reste due');

			// La scène suivante reprend le même compte sans nom
			foreach($financialYears as $eFinancialYear) {
				Operation::model()
					->whereFinancialYear($eFinancialYear)
					->delete();
			}

		}

	}

	/** Clos fin juillet ou au bout de six mois, l'exercice est contre-passé par celui qui le suit, quelle que soit sa date. */
	public function testClosingAccrualOfAnotherYearEnd(): void {

		$eThirdParty = $this->createThirdParty();
		$getSold = fn(string $type, float $amount, float $ht) => $this->getSoldLines(TRUE, ['411', $type, $amount, 'F1', $eThirdParty], $ht, '44588');

		foreach([
			'exercice décalé' => [[0, '08-01', 1, '07-31'], [1, '08-01', 2, '07-31'], 2],
			'exercice court' => [[0, '01-01', 0, '06-30'], [0, '07-01', 0, '09-30'], 0],
		] as $label => [$before, $after, $yearUnpaid]) {

			$financialYears = $this->createFinancialYears(TRUE, self::CASH, self::CASH);

			foreach([$before, $after] as $position => [$startYear, $startDay, $endYear, $endDay]) {

				$financialYears[$position]['startDate'] = ($this->year + $startYear).'-'.$startDay;
				$financialYears[$position]['endDate'] = ($this->year + $endYear).'-'.$endDay;

				\financialYear\FinancialYear::model()
					->select(['startDate', 'endDate'])
					->update($financialYears[$position]);

			}

			$this->forget();

			[$eFinancialYearBefore, $eFinancialYearAfter] = $financialYears;

			$this->write($eFinancialYearBefore, $eFinancialYearBefore['endDate'], $getSold(self::D, 66.2, 60.0), JournalSetting::HASH_LETTER_ACCRUAL);
			$this->write($eFinancialYearBefore, $eFinancialYearBefore['endDate'], $getSold(self::C, 30.0, 27.19));
			$this->write($eFinancialYearAfter, $eFinancialYearAfter['startDate'], $getSold(self::C, 66.2, 60.0), JournalSetting::HASH_LETTER_ACCRUAL.JournalSetting::HASH_LETTER_RETAINED);
			$this->write($eFinancialYearAfter, $eFinancialYearAfter['startDate'], $getSold(self::D, 30.0, 27.19), JournalSetting::HASH_LETTER_RETAINED);
			$this->write($eFinancialYearAfter, $eFinancialYearAfter['endDate'], $getSold(self::D, 66.2, 60.0), JournalSetting::HASH_LETTER_ACCRUAL);

			$lines = $this->getLines(...$financialYears);

			$this->assertEquals([$yearUnpaid => 60.0], $this->getUnpaid($lines), $label.' : la seconde constatation reste due, ni la première ni sa correction');
			$this->assertEquals([[], [], []], [$lines['toCheck'], $lines['toCheckPaid'], $lines['toCheckCounted']], $label.' : rien à vérifier');

		}

	}

	/**
	 * Saisie à la main au journal extournable, la créance compte à son règlement. La vente que la banque ou la caisse a reçue compte à
	 * sa date dans ce journal comme dans un autre : la classe 7 la lit, et rien ne s'y ajoute ni ne s'en retire.
	 */
	public function testReversableJournal(): void {

		foreach($this->eachCashTenure() as $tenure => [$hasVat, $pending, $eThirdParty]) {

			$ht = $hasVat ? 100.0 : 120.0;

			$this->assertReversable($tenure.', créance saisie à la main', $hasVat, [
				[0, '12-31', JournalSetting::HASH_LETTER_WRITE, TRUE, $this->getSoldLines($hasVat, ['411', self::D, 120.0, 'F1', $eThirdParty], 100.0, $pending)],
				[1, '01-15', JournalSetting::HASH_LETTER_CASHFLOW, FALSE, $this->getSoldLines($hasVat, ['512', self::D, 120.0], 100.0, '44571')],
			], [0.0, $ht], [0 => $ht]);

			// L'ouverture contre-passe une créance que la banque a déjà reçue : elle n'éteint plus rien, et rien n'est à vérifier
			$this->assertReversable($tenure.', créance payée avant l\'ouverture', $hasVat, [
				[0, '12-20', JournalSetting::HASH_LETTER_WRITE, TRUE, $this->getSoldLines($hasVat, ['411', self::D, 120.0, 'F1', $eThirdParty], 100.0, $pending)],
				[0, '12-28', JournalSetting::HASH_LETTER_CASHFLOW, FALSE, [['512', self::D, 120.0], ['411', self::C, 120.0, 'F1', $eThirdParty]]],
			], [$ht, 0.0]);

			foreach([['512', FALSE], ['512', TRUE], ['530', TRUE]] as [$account, $isReversable]) {

				$label = $tenure.', encaissée au '.$account.($isReversable ? ', journal extournable' : '');
				$lines = $this->assertReversable($label, $hasVat, [[0, '12-20', JournalSetting::HASH_LETTER_WRITE, $isReversable, $this->getSoldLines($hasVat, [$account, self::D, 120.0], 100.0, '44571')]], [$ht, 0.0]);

				$this->assertEquals([[], []], [$lines['added'], $lines['replaced']], $label.' : laissée à la classe 7');

			}

		}

	}

	/**
	 * La facture à établir, constatée au 418 par la clôture ou à la main, puis reprise à la main ou par l'ouverture : la vente compte une
	 * fois, l'année de son règlement, et jamais sans lui.
	 */
	public function testInvoiceToBeIssued(): void {

		foreach($this->eachCashTenure() as $tenure => [$hasVat, $pending, $eThirdParty]) {

			$ht = $hasVat ? 100.0 : 120.0;
			$getCustomer = fn(string $account, string $type) => $this->getSoldLines($hasVat, [$account, $type, 120.0, 'F1', $eThirdParty], 100.0, $pending);

			foreach([
				'facture réglée' => [[1, '01-20', JournalSetting::HASH_LETTER_WRITE, FALSE, $getCustomer('411', self::D)], [1, '02-10', JournalSetting::HASH_LETTER_CASHFLOW, FALSE, [['512', self::D, 120.0], ['411', self::C, 120.0, 'F1', $eThirdParty]]]],
				'règlement importé au produit' => [[1, '02-10', JournalSetting::HASH_LETTER_IMPORT_SELLING, FALSE, $this->getSoldLines($hasVat, ['512', self::D, 120.0], 100.0, '44571')]],
				'ni facture ni règlement' => [],
			] as $settlement => $entries) {

				foreach(['par la clôture' => JournalSetting::HASH_LETTER_ACCRUAL, 'à la main' => JournalSetting::HASH_LETTER_WRITE] as $origin => $letter) {

					foreach(['reprise à la main' => FALSE, 'reprise par l\'ouverture' => TRUE] as $end => $isReversable) {

						$this->assertReversable($tenure.', constatée '.$origin.', '.$end.', '.$settlement, $hasVat, [
							[0, '12-31', $letter, $isReversable, $getCustomer('418', self::D)],
							...($isReversable ? [] : [[1, '01-20', JournalSetting::HASH_LETTER_WRITE, FALSE, $getCustomer('418', self::C)]]),
							...$entries,
						], [0.0, ($entries === []) ? 0.0 : $ht], ($isReversable and $letter === JournalSetting::HASH_LETTER_ACCRUAL) ? [] : [0 => $ht]);

					}

				}

			}

		}

	}

	/**
	 * À l'engagement comme en trésorerie, et après un exercice au réel comme au micro-BA, la vente estimée au 418 compte ce que le
	 * client a payé, l'année où il l'a payé : l'inscrire à son compte « ne vaut pas encaissement » (BOI-BA-REG-10-20-10 § 110).
	 */
	public function testInvoiceToBeIssuedOnAccrual(): void {

		$eJournalCode = JournalCodeLib::askReversable();

		foreach([\financialYear\FinancialYear::MICRO_BA, \financialYear\FinancialYear::BA_REEL_SIMPLIFIE] as $taxSystem) {
			foreach(['par la clôture' => JournalSetting::HASH_LETTER_ACCRUAL, 'à la main' => JournalSetting::HASH_LETTER_WRITE] as $origin => $letter) {
				foreach(['reprise par l\'ouverture' => TRUE, 'gardée puis reprise à la main' => FALSE] as $end => $isReversed) {
					foreach([
						'réglée' => [TRUE, '411', 120.0, 100.0],
						'jamais réglée' => [TRUE, '411', 0.0, 0.0],
						'réglée pour moitié' => [TRUE, '411', 60.0, 50.0],
						'réglée sans facture, au produit' => [FALSE, '701', 120.0, 100.0],
					] as $settlement => [$isInvoiced, $account, $amount, $ht]) {

						$eFinancialYearBefore = $this->createFinancialYear($this->year += 10, TRUE, taxSystem: $taxSystem);
						$eFinancialYearAfter = $this->createFinancialYear($this->year + 1, TRUE);
						$this->forget();

						$eThirdParty = $this->createThirdParty();
						$getCustomer = fn(string $customer, string $type, string $vatAccount) => $this->getSoldLines(TRUE, [$customer, $type, 120.0, 'F1', $eThirdParty], 100.0, $vatAccount);

						$hash = $this->write($eFinancialYearBefore, $this->year.'-12-31', $getCustomer('418', self::D, '44587'), $letter);

						if($isReversed) {

							Operation::model()
								->whereHash($hash)
								->update(['journalCode' => $eJournalCode]);

							$this->reverse($eFinancialYearBefore, $eFinancialYearAfter);

						} else {
							$this->write($eFinancialYearAfter, ($this->year + 1).'-01-01', [['418', self::D, 120.0, 'F1', $eThirdParty], ['44587', self::C, 20.0]], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);
							$this->write($eFinancialYearAfter, ($this->year + 1).'-01-20', $getCustomer('418', self::C, '44587'));
						}

						if($isInvoiced) {
							$this->write($eFinancialYearAfter, ($this->year + 1).'-01-20', $getCustomer('411', self::D, '44571'));
						}

						if($account === '701') {
							$this->write($eFinancialYearAfter, ($this->year + 1).'-02-10', $this->getSoldLines(TRUE, ['512', self::D, $amount], $ht, '44571'), JournalSetting::HASH_LETTER_CASHFLOW);
						} else if($amount > 0.0) {
							$this->pay($eFinancialYearAfter, ($this->year + 1).'-02-10', $amount, 'F1', $eThirdParty);
						}

						$label = $taxSystem.', estimée '.$origin.', '.$end.', '.$settlement;
						$lines = $this->assertReceipts([0.0, $ht], $label, $eFinancialYearBefore, $eFinancialYearAfter);

						$this->assertEquals([0.0, $ht], $this->readThreshold($eFinancialYearBefore, $eFinancialYearAfter), $label.' : le total du seuil');
						$this->assertEquals([[], [], []], [$lines['toCheck'], $lines['toCheckPaid'], $lines['toCheckCounted']], $label.' : rien à vérifier');

					}
				}
			}
		}

	}

	/** Les recettes agricoles du livre, par ses sections : les lignes remplacées en sortent par leur identifiant. */
	private function readBook(array $lines, \financialYear\FinancialYear ...$financialYears): array {

		$receipts = [];

		foreach($financialYears as $eFinancialYear) {

			$section = IncomeBookLib::getSections($eFinancialYear['startDate'], $eFinancialYear['endDate'], new \Collection([$eFinancialYear['id'] => $eFinancialYear]))[IncomeBookLib::AGRICULTURAL] ?? NULL;

			$isYear = fn(array $line) => $line['eFinancialYear']->is($eFinancialYear);
			$ids = array_column(array_filter($lines['replaced'], $isYear), 'id');

			$total = $section === NULL ? 0.0 : array_sum($section['cOperation']->find(fn(Operation $eOperation) => in_array($eOperation['id'], $ids, TRUE) === FALSE)->getColumn('income'));
			$total += array_sum(array_column(array_filter($lines['added'], fn(array $line) => $isYear($line) and IncomeBookLib::isAgriculturalIncome($line['accountNumber'])), 'amount'));

			$receipts[] = round($total, 2);

		}

		return $receipts;

	}

	/** Les recettes que retient le seuil du micro-BA, qui lit cette classe, par année civile. */
	private function readThreshold(\financialYear\FinancialYear ...$financialYears): array {

		$cFinancialYear = new \Collection();
		$cFinancialYearByYear = [];

		foreach($financialYears as $eFinancialYear) {
			$cFinancialYear[$eFinancialYear['id']] = $eFinancialYear;
			$cFinancialYearByYear[(int)substr($eFinancialYear['startDate'], 0, 4)] = new \Collection([$eFinancialYear['id'] => $eFinancialYear]);
		}

		$years = \overview\ThresholdLib::getMicroBaReceipts($cFinancialYearByYear, IncomeBookLib::getCategoriesByClass($cFinancialYear))['years'];

		return array_column($years, 'receipts');

	}

	/**
	 * Le port rendu au client se retire comme il avait compté, 146,24 pour 163,67 : que la vente ait été payée au comptant ou
	 * par le compte du client, et que l'avoir rende tout par la banque ou une part seulement. Un transport payé à côté d'un
	 * avoir n'est pas un port rendu.
	 */
	public function testShippingGivenBack(): void {

		$sale = [['701', self::C, 118.18], ['44571', self::C, 11.82], ['624', self::C, 28.06], ['44566', self::C, 5.61]];
		$creditNote = array_map(fn(array $line) => [$line[0], self::D, $line[2]], $sale);

		foreach(['512', '411'] as $account) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

			$eThirdParty = $this->createThirdParty();
			$this->write($eFinancialYearBefore, $this->year.'-04-10', [[$account, self::D, 163.67, NULL, $eThirdParty], ...$sale]);

			if($account === '411') {
				$this->pay($eFinancialYearBefore, $this->year.'-05-10', 163.67, NULL, $eThirdParty);
			}

			$this->write($eFinancialYearAfter, ($this->year + 1).'-02-10', [...$creditNote, ['512', self::C, 163.67]]);

			$this->assertReceipts([146.24, -146.24], 'vente au '.$account.' rendue par la banque', $eFinancialYearBefore, $eFinancialYearAfter);

		}

		// Une vente de décembre dont 100,00 n'ont jamais été payés : l'avoir les solde, et rend 63,67, soit 56,89
		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->write($eFinancialYearBefore, $this->year.'-12-10', [['411', self::D, 163.67, NULL, $eThirdParty], ...$sale]);
		$this->pay($eFinancialYearBefore, $this->year.'-12-20', 63.67, NULL, $eThirdParty);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-02-10', [...$creditNote, ['411', self::C, 100.0, NULL, $eThirdParty], ['512', self::C, 63.67]]);

		$lines = $this->assertReceipts([56.89, -56.89], 'avoir dont une part est rendue', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([0 => 89.35], $this->getUnpaid($lines), 'avoir dont une part est rendue : plus rien de dû');

		// Un avoir de 30,00 porté au client, et dans la même pièce un transport de 12,00 payé par la banque
		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$this->sell($eFinancialYearBefore, $this->year.'-12-10', 120.0, TRUE, NULL, $eThirdParty);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-02-10', [['701', self::D, 25.0], ['44571', self::D, 5.0], ['411', self::C, 30.0, NULL, $eThirdParty], ['624', self::D, 10.0], ['44566', self::D, 2.0], ['512', self::C, 12.0]]);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-03-10', 90.0, NULL, $eThirdParty);

		$this->assertReceipts([0.0, 75.0], 'transport payé à côté d\'un avoir', $eFinancialYearBefore, $eFinancialYearAfter);

	}

	/**
	 * Le journal d'un mois en un groupe : deux ventes de 600,00 et l'avoir de 120,00 d'un troisième client, qui avait payé et
	 * qu'on rembourse l'année suivante. L'avoir n'est pas une remise sur les deux ventes.
	 */
	public function testCreditNoteBesideOtherSales(): void {

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$thirdParties = [$this->createThirdParty(), $this->createThirdParty(), $this->createThirdParty()];

		$this->sell($eFinancialYearBefore, $this->year.'-01-10', 120.0, TRUE, NULL, $thirdParties[2]);
		$this->pay($eFinancialYearBefore, $this->year.'-01-20', 120.0, NULL, $thirdParties[2]);
		$this->write($eFinancialYearBefore, $this->year.'-02-28', [
			['411', self::D, 600.0, NULL, $thirdParties[0]], ['411', self::D, 600.0, NULL, $thirdParties[1]], ['701', self::C, 1000.0], ['44571', self::C, 200.0],
			['701', self::D, 100.0], ['44571', self::D, 20.0], ['411', self::C, 120.0, NULL, $thirdParties[2]],
		]);
		$this->pay($eFinancialYearBefore, $this->year.'-03-10', 600.0, NULL, $thirdParties[0]);
		$this->pay($eFinancialYearBefore, $this->year.'-03-11', 480.0, NULL, $thirdParties[1]);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-02-10', [['411', self::D, 120.0, NULL, $thirdParties[2]], ['512', self::C, 120.0]]);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-02-11', 120.0, NULL, $thirdParties[1]);

		$lines = $this->assertReceipts([1000.0, 0.0], 'avoir d\'un autre client', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([0 => 100.0], $this->getUnpaid($lines), 'le second client doit le reste de sa vente, sans remise');

	}

	/**
	 * Une avance de 30,00 en décembre, puis une facture de 120,00 qui reprend aussi un article de 12,00 : 25,00 et 65,00, que
	 * l'avance soit entrée TVA comprise ou avec sa TVA à côté. La TVA de l'article n'est pas celle de l'avance.
	 */
	public function testAdvanceAndReturnInOneInvoice(): void {

		foreach([TRUE, FALSE] as $isNet) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

			$eThirdParty = $this->createThirdParty();
			$this->write($eFinancialYearBefore, $this->year.'-12-05', [['512', self::D, 30.0], ...($isNet ? [['4191', self::C, 25.0, NULL, $eThirdParty], ['44571', self::C, 5.0]] : [['4191', self::C, 30.0, NULL, $eThirdParty]])]);
			$this->write($eFinancialYearAfter, ($this->year + 1).'-01-10', [
				['411', self::D, 78.0, NULL, $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 20.0], ['701', self::D, 10.0], ['44571', self::D, 2.0],
				...($isNet ? [['4191', self::D, 25.0, NULL, $eThirdParty], ['44571', self::D, 5.0]] : [['4191', self::D, 30.0, NULL, $eThirdParty]]),
			]);
			$this->pay($eFinancialYearAfter, ($this->year + 1).'-02-10', 78.0, NULL, $eThirdParty);

			$this->assertReceipts([25.0, 65.0], $isNet ? 'TVA à côté' : 'TVA comprise', $eFinancialYearBefore, $eFinancialYearAfter);

		}

	}

	/** Un achat dans la même pièce que la vente et son port : la TVA qu'il déduit n'est pas celle que le port rend. */
	public function testShippingBesideAPurchase(): void {

		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->write($eFinancialYearBefore, $this->year.'-12-10', [
			['411', self::D, 163.67, NULL, $eThirdParty], ['701', self::C, 118.18], ['44571', self::C, 11.82], ['624', self::C, 28.06], ['44566', self::C, 5.61],
			['606', self::D, 50.0], ['44566', self::D, 10.0], ['401', self::C, 60.0],
		]);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-10', 163.67, NULL, $eThirdParty);

		$lines = $this->assertReceipts([0.0, 146.24], 'port et achat', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([CollectedIncomeLib::RATE_EXACT], array_values(array_unique(array_column($lines['added'], 'rate'))), 'port et achat : la TVA du port est connue');
		$this->assertEquals([], $lines['toCheck'], 'port et achat : rien à vérifier');

	}

	/**
	 * Une avance de 120,00 reçue au réel et reprise au micro-BA : elle compte l'année où elle est reçue, que la moyenne du
	 * micro-BA lit (BOI-BA-BASE-15-10 § 40), et ne compte plus ensuite. Elle n'est pas une créance à retirer du micro-BA.
	 */
	public function testAdvanceAcrossTwoTaxSystems(): void {

		$this->year += 10;
		$eFinancialYearBefore = $this->createFinancialYear($this->year, TRUE, taxSystem: \financialYear\FinancialYear::BA_REEL_SIMPLIFIE);
		$eFinancialYearAfter = $this->createFinancialYear($this->year + 1, TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->write($eFinancialYearBefore, $this->year.'-12-05', [['512', self::D, 120.0], ['4191', self::C, 120.0, NULL, $eThirdParty]]);
		$this->write($eFinancialYearAfter, ($this->year + 1).'-01-10', [['4191', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 20.0]]);

		$this->assertReceipts([100.0, 0.0], 'réel puis micro-BA', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([], CollectedIncomeLib::getReceivables($eFinancialYearBefore), 'une avance n\'est pas une créance');

	}

	/** Un fournisseur ne paie que ce qu'il doit lui-même : la créance d'un autre tiers reste à vérifier. */
	public function testSupplierOfAnotherName(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		foreach([
			'deux tiers nommés' => [$eThirdParty, $eThirdPartyOther, 0.0, 0.0, 120.0],
			'deux tiers nommés et un écart' => [$eThirdParty, $eThirdPartyOther, 2.0, 0.0, 118.0],
			'le même tiers' => [$eThirdParty, $eThirdParty, 0.0, 100.0, 0.0],
			'le client seul nommé' => [$eThirdParty, $eThirdPartyEmpty, 0.0, 100.0, 0.0],
			'le fournisseur seul nommé' => [$eThirdPartyEmpty, $eThirdPartyOther, 0.0, 100.0, 0.0],
		] as $label => [$eThirdPartyCustomer, $eThirdPartySupplier, $gap, $receipts, $toCheck]) {

			[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

			$this->sell($eFinancialYearBefore, $this->year.'-03-10', 120.0, TRUE, NULL, $eThirdPartyCustomer);
			$this->write($eFinancialYearBefore, $this->year.'-04-10', [
				['411', self::C, 120.0, NULL, $eThirdPartyCustomer],
				['401', self::D, 120.0 - $gap, NULL, $eThirdPartySupplier],
				...($gap > 0.0 ? [['658', self::D, $gap]] : []),
			]);

			$lines = $this->assertReceipts([$receipts], $label, $eFinancialYearBefore);
			$this->assertEquals($toCheck, $this->sumAmounts($lines['toCheck']), $label.' : à vérifier');

		}

		// Deux clients en face d'un seul fournisseur : sa propre créance compte, à 5,5 %, et celle de l'autre est à vérifier
		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$this->sell($eFinancialYearBefore, $this->year.'-03-10', 120.0, TRUE, NULL, $eThirdPartyOther);
		$this->write($eFinancialYearBefore, $this->year.'-03-11', [['411', self::D, 105.5, NULL, $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 5.5]]);
		$this->write($eFinancialYearBefore, $this->year.'-04-10', [
			['411', self::C, 120.0, NULL, $eThirdPartyOther],
			['411', self::C, 105.5, NULL, $eThirdParty],
			['401', self::D, 225.5, NULL, $eThirdParty],
		]);

		$lines = $this->assertReceipts([100.0], 'deux clients', $eFinancialYearBefore);
		$this->assertEquals(120.0, $this->sumAmounts($lines['toCheck']), 'deux clients : celui d\'un autre nom est à vérifier');

		// Deux fournisseurs en face d'un client que rien ne nomme : il n'en paie qu'un
		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$this->sell($eFinancialYearBefore, $this->year.'-03-10', 120.0, TRUE, NULL, $eThirdParty);
		$this->write($eFinancialYearBefore, $this->year.'-03-11', [['411', self::D, 105.5, 'F9'], ['701', self::C, 100.0], ['44571', self::C, 5.5]]);
		$this->write($eFinancialYearBefore, $this->year.'-04-10', [
			['411', self::C, 105.5, 'F9'],
			['411', self::C, 120.0, NULL, $eThirdParty],
			['401', self::D, 105.5, NULL, $eThirdPartyOther],
			['401', self::D, 120.0, NULL, $this->createThirdParty()],
		]);

		$lines = $this->assertReceipts([100.0], 'deux fournisseurs', $eFinancialYearBefore);
		$this->assertEquals(120.0, $this->sumAmounts($lines['toCheck']), 'deux fournisseurs : le client d\'un autre nom est à vérifier');

	}

	/**
	 * La commission retenue dans la pièce de la vente n'est pas à retrancher de la recette (BOI-BA-REG-10-20-10 § 100), et ne
	 * compte pas avant que le client ait payé : 96,00 reçus valent 100,00, et 48,00 en valent 50,00. Les ventes d'un
	 * intermédiaire (622) encore dues se disent à part. À côté de la banque ou de la caisse, une autre charge est payée.
	 */
	public function testCommissionRetainedInTheSale(): void {

		$getSale = fn(string $commission, array $received) => [...$received, [$commission, self::D, 20.0], ['44566', self::D, 4.0], ['701', self::C, 100.0], ['44571', self::C, 20.0]];

		foreach([
			'payée en janvier' => ['622', 96.0, [], [[1, 96.0]], [0.0, 100.0], 100.0, 100.0],
			'payée en deux fois' => ['622', 96.0, [], [[0, 48.0], [1, 48.0]], [50.0, 50.0], 50.0, 50.0],
			'payée de moitié dans sa pièce' => ['622', 48.0, [['512', self::D, 48.0]], [[1, 48.0]], [50.0, 50.0], 50.0, 50.0],
			// À côté de la caisse, un 626 est une dépense payée : 60,00 reçus
			'dépense de la caisse' => ['626', 60.0, [['531', self::D, 36.0]], [[1, 60.0]], [50.0, 50.0], 50.0, 0.0],
			'honoraires' => ['6226', 60.0, [['512', self::D, 36.0]], [[1, 60.0]], [50.0, 50.0], 50.0, 0.0],
			'frais d\'actes' => ['6227', 60.0, [['512', self::D, 36.0]], [[1, 60.0]], [50.0, 50.0], 50.0, 0.0],
		] as $label => [$commission, $owed, $received, $payments, $receipts, $unpaid, $intermediated]) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

			$eThirdParty = $this->createThirdParty();
			$this->write($eFinancialYearBefore, $this->year.'-12-10', $getSale($commission, [['411', self::D, $owed, NULL, $eThirdParty], ...$received]));

			foreach($payments as $position => [$year, $amount]) {
				$this->pay($year === 0 ? $eFinancialYearBefore : $eFinancialYearAfter, ($this->year + $year).($year === 0 ? '-12-2' : '-01-1').$position, $amount, NULL, $eThirdParty);
			}

			$lines = $this->assertReceipts($receipts, $label, $eFinancialYearBefore, $eFinancialYearAfter);

			$this->assertEquals([0 => $unpaid], $this->getUnpaid($lines), $label.' : due au 31 décembre');
			$this->assertEquals($intermediated, round(array_sum(array_column($lines['unpaid'], 'intermediated')), 2), $label.' : vendue par un intermédiaire');
			$this->assertEquals([], $lines['toCheck'], $label.' : rien à vérifier');

		}

	}

	/**
	 * Reçu le jour de la vente : son montant, moins ce que le client doit, moins la perte de la même pièce. L'exploitant ou un
	 * associé a reçu l'argent si le 108 ou le 455 est seul, et n'a fait qu'un retrait s'il est à côté de la caisse : 5 640,22
	 * reçus sur 5 722,40 valent 5 346,18. Sans aucun de ces comptes, rien n'est reçu.
	 */
	public function testSaleReceivedByTheOwner(): void {

		$sale = [['701', self::C, 100.0], ['44571', self::C, 20.0]];

		foreach([
			'exploitant' => [72.0, [['108', self::D, 48.0], ...$sale], 40.0, 60.0, 0.0],
			'associé' => [72.0, [['455', self::D, 48.0], ...$sale], 40.0, 60.0, 0.0],
			'associé, avec un écart' => [72.0, [['455', self::D, 42.0], ['658', self::D, 6.0], ...$sale], 35.0, 60.0, 0.0],
			'caisse et retrait' => [82.18, [['701', self::C, 5424.08], ['44571', self::C, 298.32], ['531', self::D, 5640.22], ['108', self::D, 441.03], ['531', self::C, 441.03]], 5346.18, 77.90, 0.0],
			'fournisseur seul' => [72.0, [['401', self::D, 48.0], ...$sale], 0.0, 60.0, 48.0],
		] as $label => [$owed, $counterparts, $receipts, $unpaid, $toCheck]) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

			$eThirdParty = $this->createThirdParty();
			$this->write($eFinancialYearBefore, $this->year.'-12-10', [['411', self::D, $owed, NULL, $eThirdParty], ...$counterparts]);
			$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-10', $owed, NULL, $eThirdParty);

			$lines = $this->assertReceipts([$receipts, $unpaid], $label, $eFinancialYearBefore, $eFinancialYearAfter);
			$this->assertEquals([0 => $unpaid], $this->getUnpaid($lines), $label.' : ce que le client doit');
			$this->assertEquals($toCheck, $this->sumAmounts($lines['toCheck']), $label.' : à vérifier');

		}

	}

	/** Un écart ou une remise laisse compter ce que l'associé a reçu du client : 118,00 pour 98,33, 122,00 pour 102,00, 108,00 pour 90,00. */
	public function testOwnerReceivesWithAGap(): void {

		foreach([
			'écart en moins' => [[['455', self::D, 118.0], ['658', self::D, 2.0]], 98.33],
			'écart en plus' => [[['108', self::D, 122.0], ['758', self::C, 2.0]], 102.0],
			'remise' => [[['455', self::D, 108.0], ['709', self::D, 10.0], ['44571', self::D, 2.0]], 90.0],
		] as $label => [$counterparts, $receipts]) {

			[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

			$eThirdParty = $this->createThirdParty();
			$this->sell($eFinancialYearBefore, $this->year.'-03-10', 120.0, TRUE, NULL, $eThirdParty);
			$this->write($eFinancialYearBefore, $this->year.'-04-10', [...$counterparts, ['411', self::C, 120.0, NULL, $eThirdParty]]);

			$lines = $this->assertReceipts([$receipts], $label, $eFinancialYearBefore);
			$this->assertEquals([], $lines['toCheck'], $label.' : rien à vérifier');
			$this->assertEquals([], $this->getUnpaid($lines), $label.' : la vente est soldée');

		}

	}

	/**
	 * Un achat de 1 000,00 au compte d'un client, dont la banque paie 600,00 : elle paie l'achat, et ne rend rien d'une recette
	 * du même compte. Les deux montants sont à vérifier, chacun le sien. Une vente de l'année d'après compte à son règlement.
	 */
	public function testBankPaysOnACustomerAccount(): void {

		foreach([FALSE, TRUE] as $hasReceipt) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

			$eThirdParty = $this->createThirdParty();

			if($hasReceipt) {
				$this->sell($eFinancialYearBefore, $this->year.'-01-10', 120.0, TRUE, NULL, $eThirdParty);
				$this->pay($eFinancialYearBefore, $this->year.'-01-20', 120.0, NULL, $eThirdParty);
			}

			$this->write($eFinancialYearBefore, $this->year.'-03-10', [['2151', self::D, 1000.0], ['411', self::C, 1000.0, NULL, $eThirdParty]]);
			$this->write($eFinancialYearBefore, $this->year.'-04-10', [['411', self::D, 600.0, NULL, $eThirdParty], ['512', self::C, 600.0]]);

			if($hasReceipt === FALSE) {
				$this->sell($eFinancialYearAfter, ($this->year + 1).'-02-10', 120.0, TRUE, NULL, $eThirdParty);
				$this->pay($eFinancialYearAfter, ($this->year + 1).'-02-20', 120.0, NULL, $eThirdParty);
			}

			$lines = $this->assertReceipts($hasReceipt ? [100.0, 0.0] : [0.0, 100.0], $hasReceipt ? 'après une recette' : 'avant une vente', $eFinancialYearBefore, $eFinancialYearAfter);
			$this->assertEquals([1000.0, 600.0], [$this->sumAmounts($lines['toCheck']), $this->sumAmounts($lines['toCheckPaid'])], 'les deux sens, chacun son montant');

		}

		// Payés sans achat ni vente et jamais rendus : le règlement d'une vente d'après ne les solde pas
		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->write($eFinancialYearBefore, $this->year.'-04-10', [['411', self::D, 480.0, NULL, $eThirdParty], ['512', self::C, 480.0]]);
		$this->sell($eFinancialYearAfter, ($this->year + 1).'-02-10', 120.0, TRUE, NULL, $eThirdParty);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-02-20', 120.0, NULL, $eThirdParty);

		$lines = $this->assertReceipts([0.0, 100.0], 'payés et jamais rendus', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([0.0, 480.0], [$this->sumAmounts($lines['toCheck']), $this->sumAmounts($lines['toCheckPaid'])], 'payés et jamais rendus : le seul paiement est à vérifier');

		$eThirdParty = $this->createThirdParty();
		$this->assertEntries('payés et jamais rendus, puis une vente payée à moitié', [
			[0, '04-10', [['411', self::D, 480.0, NULL, $eThirdParty], ['512', self::C, 480.0]]],
			[1, '02-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
			[1, '02-20', [['512', self::D, 60.0], ['411', self::C, 60.0, NULL, $eThirdParty]]],
		], [0.0, 50.0], [1 => 50.0], toCheckPaid: 480.0);

		// Un achat de 1 000,00 payé par la banque n'attend aucun retour : les 50,00 reçus ensuite sont une recette
		[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

		$eThirdParty = $this->createThirdParty();
		$this->write($eFinancialYearBefore, $this->year.'-03-10', [['2151', self::D, 1000.0], ['411', self::C, 1000.0, NULL, $eThirdParty]]);
		$this->write($eFinancialYearBefore, $this->year.'-04-10', [['411', self::D, 1000.0, NULL, $eThirdParty], ['512', self::C, 1000.0]]);
		$this->pay($eFinancialYearAfter, ($this->year + 1).'-02-20', 50.0, NULL, $eThirdParty);

		$lines = $this->assertReceipts([0.0, 50.0], 'reçus après un achat payé', $eFinancialYearBefore, $eFinancialYearAfter);
		$this->assertEquals([1000.0, 1000.0], [$this->sumAmounts($lines['toCheck']), $this->sumAmounts($lines['toCheckPaid'])], 'reçus après un achat payé : l\'achat seul est à vérifier');

		// 240,00 reçus de deux ventes, dont 80,00 rendus par l'associé et 80,00 par la banque, qui les prend sur ce qui a compté
		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		$this->sell($eFinancialYearBefore, $this->year.'-03-10', 120.0, TRUE);
		$this->sell($eFinancialYearBefore, $this->year.'-03-11', 120.0, TRUE);
		$this->write($eFinancialYearBefore, $this->year.'-04-30', [['411', self::C, 240.0, 'F4'], ['411', self::D, 160.0, 'F4'], ['455', self::C, 80.0], ['512', self::C, 80.0], ['58', self::D, 240.0]]);

		$lines = $this->assertReceipts([66.66], 'rendus par l\'associé et par la banque', $eFinancialYearBefore);
		$this->assertEquals([80.0, 0.0], [$this->sumAmounts($lines['toCheck']), $this->sumAmounts($lines['toCheckPaid'])], 'rendus par l\'associé et par la banque : la part de l\'associé seule est à vérifier');

	}

	/**
	 * Le cabinet écrit le débit du client dans une pièce et le reste dans une autre, le même jour : la seule qui a son montant
	 * se lit avec lui, une vente, un port ou une subvention. À deux du même montant, rien ne dit laquelle : la vente reste à
	 * sa date, et le règlement est à vérifier.
	 */
	public function testSaleWrittenInTwoEntries(): void {

		$sale = [['701', self::C, 100.0], ['44571', self::C, 20.0]];

		foreach([
			'une candidate' => [120.0, [$sale, [['512', self::D, 120.0], ['706', self::C, 120.0]]], [120.0, 100.0], 0.0],
			'port et sa TVA' => [1456.0, [[['624', self::C, 1213.0], ['44566', self::C, 243.0]]], [0.0, 1213.0], 0.0],
			'subvention d\'équipement' => [24500.0, [[['131', self::C, 24500.0]]], [0.0, 0.0], 0.0],
			'deux candidates' => [120.0, [$sale, [['706', self::C, 100.0], ['44571', self::C, 20.0]]], [200.0, 0.0], 120.0],
			'aucune candidate' => [120.0, [[['701', self::C, 100.0]], [['44571', self::C, 20.0]]], [100.0, 0.0], 120.0],
		] as $label => [$amount, $entries, $receipts, $toCheck]) {

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

			$eThirdParty = $this->createThirdParty();
			$this->write($eFinancialYearBefore, $this->year.'-12-31', [['411', self::D, $amount, 'V1', $eThirdParty]], JournalSetting::HASH_LETTER_FEC_IMPORT);

			foreach($entries as $entry) {
				$this->write($eFinancialYearBefore, $this->year.'-12-31', $entry, JournalSetting::HASH_LETTER_FEC_IMPORT);
			}

			$this->pay($eFinancialYearAfter, ($this->year + 1).'-01-10', $amount, 'V1', $eThirdParty);

			$lines = $this->assertReceipts($receipts, $label, $eFinancialYearBefore, $eFinancialYearAfter);
			$this->assertEquals($toCheck, $this->sumAmounts($lines['toCheck']), $label.' : à vérifier');

		}

		// Deux débits du même montant pour une seule vente : rien ne dit lequel elle a
		[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

		foreach([[['411', self::D, 120.0]], [['411', self::D, 120.0]], $sale] as $entry) {
			$this->write($eFinancialYearBefore, $this->year.'-06-30', $entry, JournalSetting::HASH_LETTER_FEC_IMPORT);
		}

		$this->assertEquals([], $this->assertReceipts([100.0], 'deux débits', $eFinancialYearBefore)['replaced'], 'deux débits : la vente reste à sa date');

		// Une ligne par pièce, la banque comprise : ce qu'elle a payé ce jour-là n'est pas la vente, et ne rend pas la première
		$eThirdParty = $this->createThirdParty();
		$sold = [['411', self::D, 120.0, NULL, $eThirdParty], ...$sale];

		$this->assertEntries('la banque seule', [
			[0, '03-10', $sold], [0, '04-10', [['512', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
			...array_map(fn(array $line) => [1, '06-30', [$line]], [...$sold, ['512', self::C, 120.0]]),
		], [100.0, 100.0]);

	}

	/**
	 * Un règlement de 1 055,00 sous le numéro 12 de la banque, que porte aussi la facture de 1 200,00 d'un autre client du même
	 * compte : 879,17, dits estimés. Du montant de la facture, ou d'un tiers nommé des deux côtés, il est exact.
	 */
	public function testDocumentOfAnotherCustomer(): void {

		foreach([
			'autre montant' => [1055.0, FALSE, 879.17, CollectedIncomeLib::RATE_ESTIMATED],
			'même montant' => [1200.0, FALSE, 1000.0, CollectedIncomeLib::RATE_EXACT],
			'tiers nommé' => [1055.0, TRUE, 879.17, CollectedIncomeLib::RATE_EXACT],
		] as $label => [$amount, $isNamed, $receipts, $rate]) {

			[$eFinancialYearBefore] = $this->createFinancialYears(TRUE);

			$eThirdParty = $isNamed ? $this->createThirdParty() : new \thirdParty\ThirdParty();
			$this->write($eFinancialYearBefore, $this->year.'-03-10', [['411', self::D, 1200.0, '12'], ['701', self::C, 1000.0, NULL, $eThirdParty], ['44571', self::C, 200.0]]);
			$this->write($eFinancialYearBefore, $this->year.'-03-11', [['411', self::D, 1055.0, '47'], ['701', self::C, 1000.0], ['44571', self::C, 55.0]]);
			$this->write($eFinancialYearBefore, $this->year.'-04-10', [['512', self::D, $amount, NULL, $eThirdParty], ['411', self::C, $amount, '12']], JournalSetting::HASH_LETTER_CASHFLOW);

			$lines = $this->assertReceipts([$receipts], $label, $eFinancialYearBefore);
			$this->assertEquals([$rate], array_values(array_unique(array_column($lines['added'], 'rate'))), $label.' : d\'où vient le hors taxes');

		}

	}

	/**
	 * Payés par la banque sans achat ni vente, 480,00 que le client rend l'année d'après, en même temps qu'il paie une vente de
	 * 120,00 : rien n'en compte. Son compte propre ou son tiers le disent, à la banque aussi bien qu'au 411. Sur un compte
	 * collectif où rien ne le nomme, 600,00 reçus au taux du compte valent 500,00. De la part d'un autre tiers que celui que la
	 * banque a payé, les 480,00 n'ont ni vente ni taux, et comptent TVA comprise à côté de ses 100,00.
	 */
	public function testCustomerGivesBackWhatTheBankPaid(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		foreach([
			'nommé au 411' => ['411', [$eThirdParty, $eThirdPartyEmpty], [$eThirdParty, $eThirdPartyEmpty], 100.0, 480.0],
			'nommé à la banque' => ['411', [$eThirdPartyEmpty, $eThirdParty], [$eThirdPartyEmpty, $eThirdParty], 100.0, 480.0],
			'compte propre' => ['411DUPONT', [$eThirdPartyEmpty, $eThirdPartyEmpty], [$eThirdPartyEmpty, $eThirdPartyEmpty], 100.0, 480.0],
			'compte collectif' => ['411', [$eThirdPartyEmpty, $eThirdPartyEmpty], [$eThirdPartyEmpty, $eThirdPartyEmpty], 580.0, 0.0],
			'deux tiers à la banque' => ['411', [$eThirdPartyEmpty, $eThirdPartyOther], [$eThirdPartyEmpty, $eThirdParty], 580.0, 0.0],
		] as $label => [$customer, [$eThirdPartyPaid, $eThirdPartyPaidBank], [$eThirdPartyReceived, $eThirdPartyReceivedBank], $receipts, $toCheck]) {

			$this->assertEntries($label, [
				[0, '04-10', [[$customer, self::D, 480.0, NULL, $eThirdPartyPaid], ['512', self::C, 480.0, NULL, $eThirdPartyPaidBank]]],
				[1, '02-10', [[$customer, self::D, 120.0, NULL, $eThirdPartyReceived], ['701', self::C, 100.0, NULL, $eThirdPartyReceivedBank], ['44571', self::C, 20.0]]],
				[1, '02-20', [['512', self::D, 600.0, NULL, $eThirdPartyReceivedBank], [$customer, self::C, 600.0, NULL, $eThirdPartyReceived]]],
			], [0.0, $receipts], [], $toCheck, 480.0, ($receipts === 580.0) ? 480.0 : 0.0);

		}

	}

	/**
	 * Un client qui doit 120,00 est aussi un fournisseur de 1 000,00. La banque paie l'achat d'abord. Ce qu'elle n'en paie pas a
	 * compensé la vente, et vaut encaissement (BOI-BA-REG-10-20-10 § 110) : 880,00 payés laissent 120,00, soit 100,00, le jour où
	 * les deux dettes existent. Sur un compte collectif où rien ne nomme le client, l'achat est peut-être d'un autre : ce reste
	 * éteint la vente sans compter, et l'achat entier est à vérifier. L'exploitant le paie parfois lui-même, au 108.
	 */
	public function testPurchaseFromACustomer(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		foreach([
			'payé en entier, vente payée après' => [$eThirdParty, ['0-01-10 vente', '0-03-10 achat', '0-04-10 banque 1000', '1-01-10 règlement'], [0.0, 100.0], [0 => 100.0], 1000.0, 1000.0],
			'payé en entier, vente payée avant' => [$eThirdParty, ['0-01-10 vente', '0-01-20 règlement', '0-03-10 achat', '0-04-10 banque 1000'], [100.0, 0.0], [], 1000.0, 1000.0],
			'payé 880, vente due' => [$eThirdParty, ['0-01-10 vente', '0-03-10 achat', '0-04-10 banque 880'], [100.0, 0.0], [], 880.0, 880.0],
			'payé 880, vente payée avant' => [$eThirdParty, ['0-01-10 vente', '0-01-20 règlement', '0-03-10 achat', '0-04-10 banque 880'], [100.0, 0.0], [], 1000.0, 880.0],
			'payé 880, vente de l\'année d\'après' => [$eThirdParty, ['0-03-10 achat', '0-04-10 banque 880', '1-02-10 vente'], [0.0, 100.0], [], 880.0, 880.0],
			'payé par l\'exploitant' => [$eThirdParty, ['0-01-10 vente', '0-03-10 achat', '0-04-10 exploitant 1000', '1-01-10 règlement'], [0.0, 100.0], [0 => 100.0], 1000.0, 1000.0],
			'payé par l\'exploitant, vente due' => [$eThirdParty, ['0-01-10 vente', '0-03-10 achat', '0-04-10 exploitant 1000'], [0.0, 0.0], [0 => 100.0, 1 => 100.0], 1000.0, 1000.0],
			'payé 880 par l\'exploitant' => [$eThirdParty, ['0-01-10 vente', '0-03-10 achat', '0-04-10 exploitant 880'], [100.0, 0.0], [], 880.0, 880.0],
			'payé 150 par l\'exploitant pour 100' => [$eThirdParty, ['0-03-10 achat 100', '0-04-10 exploitant 150', '1-01-10 règlement 50'], [0.0, 0.0], [], 150.0, 150.0],
			'payé par un compte d\'attente' => [$eThirdParty, ['0-01-10 vente', '0-03-10 achat', '0-04-10 attente 1000', '1-01-10 règlement'], [0.0, 100.0], [0 => 100.0], 1000.0, 0.0],
			'compte collectif' => [$eThirdPartyEmpty, ['0-01-10 vente', '0-03-10 achat', '0-04-10 banque 880'], [0.0, 0.0], [], 1000.0, 880.0],
			'compte collectif, payé l\'année d\'après' => [$eThirdPartyEmpty, ['0-01-10 vente', '0-12-10 achat', '1-01-10 banque 1000', '1-02-10 règlement'], [0.0, 100.0], [0 => 100.0], 1000.0, 1000.0],
			'compte collectif, même pièce que la vente d\'un client nommé' => [$eThirdPartyEmpty, ['0-01-10 facture', '0-03-10 achat'], [0.0, 0.0], [], 1000.0, 0.0],
		] as $label => [$eThirdPartyCustomer, $steps, $receipts, $unpaid, $toCheck, $toCheckPaid]) {

			foreach([NULL, 'AA'] as $lettering) {

				$entries = [];

				foreach($steps as $step) {

					[$date, $kind, $amount] = explode(' ', $step.' 0');

					$entries[] = [(int)$date[0], substr($date, 2), match($kind) {
						'vente' => [['411', self::D, 120.0, NULL, $eThirdPartyCustomer, $lettering], ['701', self::C, 100.0], ['44571', self::C, 20.0]],
						'facture' => [['411', self::D, 120.0, 'F1', $eThirdParty, $lettering], ['701', self::C, 100.0], ['44571', self::C, 20.0]],
						'règlement' => [['512', self::D, (float)($amount ?: 120)], ['411', self::C, (float)($amount ?: 120), NULL, $eThirdPartyCustomer, $lettering]],
						'achat' => [['606', self::D, round(($amount ?: 1000) / 1.2, 2)], ['44566', self::D, round(($amount ?: 1000) / 6, 2)], ['411', self::C, (float)($amount ?: 1000), 'F1', $eThirdPartyCustomer, $lettering]],
						'banque' => [['411', self::D, (float)$amount, NULL, $eThirdPartyCustomer, $lettering], ['512', self::C, (float)$amount]],
						'exploitant' => [['411', self::D, (float)$amount, NULL, $eThirdPartyCustomer, $lettering], ['108', self::C, (float)$amount]],
						'attente' => [['411', self::D, (float)$amount, NULL, $eThirdPartyCustomer, $lettering], ['471', self::C, (float)$amount]],
					}];

				}

				$this->assertEntries($label.($lettering === NULL ? '' : ', tout sous une lettre'), $entries, $receipts, $unpaid, $toCheck, $toCheckPaid);

			}

		}

	}

	/**
	 * Un crédit au 471 ne dit pas ce qui l'a payé : 120,00 à vérifier, écrits avant ou après la vente. Il éteint la vente de
	 * 240,00 en dernier, et ce que le client paie en compte 100,00. Une vente payée en entier garde ses 100,00.
	 */
	public function testCreditToCheckAndItsSale(): void {

		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		foreach([
			'écrit avant la vente' => [$this->createThirdParty(), '07-10', '12-31', 240.0, [0 => 100.0]],
			'écrit après la vente' => [$this->createThirdParty(), '07-10', '06-10', 240.0, [0 => 100.0]],
			'compte collectif' => [$eThirdPartyEmpty, '07-10', '12-31', 240.0, [0 => 100.0]],
			'vente éteinte, puis payée quand même' => [$this->createThirdParty(), '07-10', '12-31', 120.0, []],
		] as $label => [$eThirdParty, $dayCredit, $daySale, $amount, $unpaid]) {

			$this->assertEntries($label, [
				[0, $dayCredit, [['471', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
				[0, $daySale, [['411', self::D, $amount, NULL, $eThirdParty], ['701', self::C, $amount / 1.2], ['44571', self::C, $amount / 6]]],
				[1, '02-10', [['512', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
			], [0.0, 100.0], $unpaid, 120.0);

		}

		// Payée dans l'année, la plus ancienne est celle du règlement, et le crédit à vérifier éteint l'autre
		$eThirdParty = $this->createThirdParty();

		$this->assertEntries('règlement de la même année', [
			[0, '06-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
			[0, '06-20', [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 113.74], ['44571', self::C, 6.26]]],
			[0, '07-10', [['471', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
			[0, '08-10', [['512', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
		], [100.0, 0.0], [], 120.0);

		// Le crédit à vérifier éteint la plus ancienne, à 20 %, dans l'année : le client paie ensuite l'autre, à 5,5 %
		$eThirdParty = $this->createThirdParty();

		$this->assertEntries('deux ventes à deux taux', [
			[0, '06-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
			[0, '06-20', [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 113.74], ['44571', self::C, 6.26]]],
			[0, '07-10', [['471', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
			[1, '02-10', [['512', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
		], [0.0, 113.74], [0 => 113.74], 120.0);

		// La banque le paie l'année d'après : la vente qu'il avait éteinte est due de nouveau, et le client la règle
		$this->assertEntries('payé par la banque', [
			[0, '06-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
			[0, '07-10', [['471', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
			[1, '02-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['512', self::C, 120.0]]],
			[1, '03-10', [['512', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
		], [0.0, 100.0], [], 120.0, 120.0);

		// Au compte collectif, il éteint la vente de son année : le client paie celle de l'année d'après, à 5,5 %
		$this->assertEntries('compte collectif, une vente par an', [
			[0, '06-10', [['411', self::D, 120.0], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
			[0, '07-10', [['471', self::D, 120.0], ['411', self::C, 120.0]]],
			[1, '01-20', [['411', self::D, 120.0], ['701', self::C, 113.74], ['44571', self::C, 6.26]]],
			[1, '02-10', [['512', self::D, 120.0], ['411', self::C, 120.0]]],
		], [0.0, 113.74], [], 120.0);

	}

	/**
	 * L'avoir d'une vente à commission la défait en entier : 96,00 repris par le client en portent 100,00, et 48,00 la moitié.
	 * D'une vente de 363,22, 339,36 rendus sur 339,61 retirent 362,95. Quand l'intermédiaire garde sa commission, les 24,00 qui
	 * lui restent dus sont une dépense.
	 */
	public function testCreditNoteOfACommissionedSale(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();

		$getSale = fn(\thirdParty\ThirdParty $eThirdPartySale) => [['411', self::D, 96.0, NULL, $eThirdPartySale], ['6222', self::D, 20.0], ['44566', self::D, 4.0], ['701', self::C, 100.0], ['44571', self::C, 20.0]];
		$getCreditNote = fn(float $share, \thirdParty\ThirdParty $eThirdPartySale) => [['411', self::C, 96.0 * $share, NULL, $eThirdPartySale], ['6222', self::C, 20.0 * $share], ['44566', self::C, 4.0 * $share], ['701', self::D, 100.0 * $share], ['44571', self::D, 20.0 * $share]];
		$pay = fn(float $amount, \thirdParty\ThirdParty $eThirdPartySale) => [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdPartySale]];
		$giveBack = fn(float $amount, \thirdParty\ThirdParty $eThirdPartySale) => [['411', self::D, $amount, NULL, $eThirdPartySale], ['512', self::C, $amount]];

		$sold = [0, '12-10', $getSale($eThirdParty)];
		$paid = [0, '12-20', $pay(96.0, $eThirdParty)];

		foreach([
			'payée puis rendue' => [[$sold, $paid, [1, '02-01', $getCreditNote(1.0, $eThirdParty)], [1, '02-10', $giveBack(96.0, $eThirdParty)]], [100.0, -100.0], []],
			'jamais payée' => [[$sold, [1, '02-01', $getCreditNote(1.0, $eThirdParty)]], [0.0, 0.0], [0 => 100.0]],
			'la moitié, le reste payé' => [[$sold, [1, '02-01', $getCreditNote(0.5, $eThirdParty)], [1, '02-10', $pay(48.0, $eThirdParty)]], [0.0, 50.0], [0 => 100.0]],
			'la moitié, payée puis rendue' => [[$sold, $paid, [1, '02-01', $getCreditNote(0.5, $eThirdParty)], [1, '02-10', $giveBack(48.0, $eThirdParty)]], [100.0, -50.0], []],
			'rendue pour moitié dans sa pièce' => [[$sold, $paid, [1, '02-01', [['411', self::C, 48.0, NULL, $eThirdParty], ['512', self::C, 48.0], ['6222', self::C, 20.0], ['44566', self::C, 4.0], ['701', self::D, 100.0], ['44571', self::D, 20.0]]]], [100.0, -50.0], []],
			'à côté de la vente d\'un autre' => [[$sold, $paid, [1, '01-31', [...$getSale($eThirdPartyOther), ...$getCreditNote(0.5, $eThirdParty)]], [1, '02-10', $pay(96.0, $eThirdPartyOther)]], [100.0, 100.0], []],
			'commission gardée, jamais payée' => [[$sold, [1, '02-01', [['701', self::D, 100.0], ['44571', self::D, 20.0], ['411', self::C, 120.0, NULL, $eThirdParty]]], [1, '02-10', $giveBack(24.0, $eThirdParty)]], [0.0, 0.0], [0 => 100.0]],
			'commission gardée, payée' => [[$sold, $paid, [1, '02-01', [['701', self::D, 100.0], ['44571', self::D, 20.0], ['411', self::C, 120.0, NULL, $eThirdParty]]], [1, '02-10', $giveBack(120.0, $eThirdParty)]], [100.0, -100.0], []],
			'339,36 rendus sur 339,61' => [[
				[0, '03-01', [['411', self::D, 339.61, NULL, $eThirdParty], ['622', self::D, 36.32], ['44566', self::D, 7.27], ['701', self::C, 363.22], ['44571', self::C, 19.98]]],
				[0, '04-01', $pay(339.61, $eThirdParty)],
				[1, '04-30', [['411', self::C, 339.61, NULL, $eThirdParty], ['622', self::C, 36.32], ['44566', self::C, 7.27], ['701', self::D, 363.22], ['44571', self::D, 19.98]]],
				[1, '06-06', $giveBack(339.36, $eThirdParty)],
			], [363.22, -362.95], []],
		] as $label => [$entries, $receipts, $unpaid]) {
			$this->assertEntries($label, $entries, $receipts, $unpaid);
		}

	}

	/**
	 * Sans argent dans la pièce, la cotisation du 6284 et la taxe du 634 attendent le client comme une commission : 114,00 reçus
	 * valent 100,00. Une remise au 6238 n'est reçue de personne : 108,00 valent 90,00. Une autre charge est à vérifier. À côté
	 * de la caisse, toutes sont des dépenses payées. L'avoir défait chacune comme sa vente.
	 */
	public function testChargesOfTheSale(): void {

		$eThirdParty = $this->createThirdParty();

		$getEntry = fn(string $customer, string $side, float $amount, array $charges) => [
			['411', $customer, $amount, NULL, $eThirdParty],
			...array_map(fn(array $charge) => [$charge[0], $customer, $charge[1]], $charges),
			['701', $side, 100.0], ['44571', $side, 20.0],
		];

		foreach([
			'cotisation' => [114.0, [['6284', 6.0]], 100.0, 0.0],
			'taxe et sa TVA' => [112.8, [['6342', 6.0], ['44566', 1.2]], 100.0, 0.0],
			'remise' => [108.0, [['6238', 12.0]], 90.0, 0.0],
			'remise et sa TVA' => [108.0, [['6238', 10.0], ['44571', 2.0]], 90.0, 0.0],
			'commission et remise' => [84.0, [['6222', 20.0], ['44566', 4.0], ['6238', 12.0]], 90.0, 0.0],
			'frais postaux' => [108.0, [['626', 10.0], ['44566', 2.0]], 90.0, 12.0],
			'commission et frais postaux' => [84.0, [['6222', 20.0], ['626', 10.0], ['44566', 6.0]], 90.0, 12.0],
			'honoraires' => [96.0, [['6226', 20.0], ['44566', 4.0]], 80.0, 24.0],
			'frais de banque' => [118.8, [['627', 1.0], ['44566', 0.2]], 99.0, 1.2],
		] as $label => [$amount, $charges, $receipts, $toCheck]) {

			$sold = [0, '12-10', $getEntry(self::D, self::C, $amount, $charges)];
			$creditNote = [1, '02-10', $getEntry(self::C, self::D, $amount, $charges)];

			$lines = $this->assertEntries($label, [$sold, [1, '01-10', [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdParty]]]], [0.0, $receipts], [0 => $receipts], $toCheck);
			$this->assertEquals(in_array('6222', array_column($charges, 0), TRUE) ? $receipts : 0.0, round(array_sum(array_column($lines['unpaid'], 'intermediated')), 2), $label.' : vendue par un intermédiaire');

			$this->assertEntries($label.', puis l\'avoir', [$sold, $creditNote], [0.0, 0.0], [0 => $receipts], $toCheck, $toCheck);

		}

		foreach(['6238', '6284', '634'] as $charge) {
			$this->assertEntries($charge.' à côté de la caisse', [
				[0, '12-10', [['411', self::D, 60.0, NULL, $eThirdParty], ['531', self::D, 48.0], [$charge, self::D, 12.0], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
				[1, '01-10', [['512', self::D, 60.0], ['411', self::C, 60.0, NULL, $eThirdParty]]],
			], [50.0, 50.0], [0 => 50.0]);
		}

		// Les 12,00 des frais postaux ne disent pas que le crédit d'un autre client, au 471, ait été reçu
		$eThirdPartyOther = $this->createThirdParty();

		$this->assertEntries('frais postaux à côté du crédit d\'un autre', [
			[0, '06-10', [['411', self::D, 240.0, NULL, $eThirdPartyOther], ['701', self::C, 200.0], ['44571', self::C, 40.0]]],
			[0, '12-10', [...$getEntry(self::D, self::C, 108.0, [['626', 10.0], ['44566', 2.0]]), ['471', self::D, 50.0], ['411', self::C, 50.0, NULL, $eThirdPartyOther]]],
		], [0.0, 0.0], [0 => 248.33, 1 => 248.33], 62.0);

		$this->assertEntries('remise après coup', [
			[0, '12-10', $getEntry(self::D, self::C, 120.0, [])],
			[1, '01-10', [['6238', self::D, 12.0], ['411', self::C, 12.0, NULL, $eThirdParty]]],
			[1, '01-20', [['512', self::D, 108.0], ['411', self::C, 108.0, NULL, $eThirdParty]]],
		], [0.0, 90.0], [0 => 100.0]);

	}

	/**
	 * Le numéro de pièce d'un règlement est aussi celui d'une vente écrite après lui. Un cabinet reprend ses numéros chaque
	 * année : c'est une avance si la vente est au plus tard dans l'exercice qui suit, du même montant, ou, chez le même client,
	 * d'un montant plus grand. Deux tiers différents ne se rapprochent jamais, et la vente de ce numéro déjà due passe d'abord.
	 */
	public function testDocumentOfALaterSale(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$sell = fn(float $amount, float $ht, string $document, \thirdParty\ThirdParty $eThirdPartyLine, \thirdParty\ThirdParty $eThirdPartyOtherLine = new \thirdParty\ThirdParty()) => [['411', self::D, $amount, $document, $eThirdPartyLine], ['701', self::C, $ht, NULL, $eThirdPartyOtherLine], ['44571', self::C, round($amount - $ht, 2)]];
		$pay = fn(float $amount, string $document, \thirdParty\ThirdParty $eThirdPartyLine, \thirdParty\ThirdParty $eThirdPartyOtherLine = new \thirdParty\ThirdParty()) => [['512', self::D, $amount, NULL, $eThirdPartyOtherLine], ['411', self::C, $amount, $document, $eThirdPartyLine]];

		// La vente V1 est due depuis mars, et la F9 s'écrit l'année d'après. Seule due au compte, V1 donne son taux au règlement, sans estimation
		foreach([
			'sans tiers, un autre montant' => [[[0, '03-01', $sell(240.0, 200.0, 'V1', $eThirdPartyEmpty)], [0, '09-30', $pay(120.0, 'F9', $eThirdPartyEmpty)], [1, '01-30', $sell(211.0, 200.0, 'F9', $eThirdPartyEmpty)]], [100.0, 0.0], [0 => 100.0, 1 => 300.0]],
			'sans tiers, le même montant' => [[[0, '03-01', $sell(240.0, 200.0, 'V1', $eThirdPartyEmpty)], [0, '09-30', $pay(105.5, 'F9', $eThirdPartyEmpty)], [1, '01-30', $sell(105.5, 100.0, 'F9', $eThirdPartyEmpty)]], [100.0, 0.0], [0 => 200.0, 1 => 200.0]],
			'même tiers, un acompte' => [[[0, '03-01', $sell(240.0, 200.0, 'V1', $eThirdParty)], [0, '12-10', $pay(48.0, 'F9', $eThirdParty)], [1, '01-30', $sell(105.5, 100.0, 'F9', $eThirdParty)], [1, '02-10', $pay(57.5, 'F9', $eThirdParty)]], [45.5, 54.5], [0 => 200.0, 1 => 200.0]],
			'même tiers, plus que la vente' => [[[0, '03-01', $sell(240.0, 200.0, 'V1', $eThirdParty)], [0, '12-10', $pay(120.0, 'F9', $eThirdParty)], [1, '01-30', $sell(105.5, 100.0, 'F9', $eThirdParty)]], [100.0, 0.0], [0 => 100.0, 1 => 200.0]],
			'même tiers, une ligne de client par taux' => [[[0, '03-01', $sell(240.0, 200.0, 'V1', $eThirdParty)], [0, '12-10', $pay(225.5, 'F9', $eThirdParty)], [1, '01-30', [['411', self::D, 120.0, 'F9', $eThirdParty], ['411', self::D, 105.5, 'F9', $eThirdParty], ['701', self::C, 200.0], ['44571', self::C, 25.5]]]], [200.0, 0.0], [0 => 200.0, 1 => 200.0]],
			'même tiers, nommé par une autre ligne' => [[[0, '03-01', $sell(240.0, 200.0, 'V1', $eThirdPartyEmpty)], [0, '12-10', $pay(48.0, 'F9', $eThirdPartyEmpty, $eThirdParty)], [1, '01-30', $sell(105.5, 100.0, 'F9', $eThirdPartyEmpty, $eThirdParty)], [1, '02-10', $pay(57.5, 'F9', $eThirdPartyEmpty, $eThirdParty)]], [45.5, 54.5], [0 => 200.0, 1 => 200.0]],
			'deux tiers, le même montant' => [[[0, '03-01', $sell(120.0, 100.0, 'V1', $eThirdPartyEmpty)], [0, '09-30', $pay(120.0, 'F9', $eThirdPartyEmpty, $eThirdParty)], [1, '01-30', $sell(120.0, 113.74, 'F9', $eThirdPartyEmpty, $eThirdPartyOther)]], [100.0, 0.0], [1 => 113.74]],
			'deux tiers, la vente déjà écrite' => [[[0, '03-01', $sell(120.0, 113.74, 'F9', $eThirdPartyEmpty, $eThirdPartyOther)], [0, '03-02', $sell(120.0, 100.0, 'V1', $eThirdPartyEmpty, $eThirdParty)], [0, '09-30', $pay(120.0, 'F9', $eThirdPartyEmpty, $eThirdParty)]], [100.0, 0.0], [0 => 113.74, 1 => 113.74]],
			'une F1 de 120 payée de 48, puis une F1 de 48' => [[[0, '11-01', $sell(120.0, 100.0, 'F1', $eThirdParty)], [0, '12-10', $pay(48.0, 'F1', $eThirdParty)], [1, '01-10', $sell(48.0, 45.5, 'F1', $eThirdParty)], [1, '02-10', $pay(72.0, 'F1', $eThirdParty)], [1, '03-10', $pay(48.0, 'F1', $eThirdParty)]], [40.0, 105.5], [0 => 60.0]],
		] as $label => [$entries, $receipts, $unpaid]) {

			$lines = $this->assertEntries($label, $entries, $receipts, $unpaid);
			$this->assertEquals([CollectedIncomeLib::RATE_EXACT], array_values(array_unique(array_column($lines['added'], 'rate'))), $label.' : d\'où vient le hors taxes');

		}

		// Deux exercices plus tard, le numéro et le montant ne disent plus rien : la vente due en paie 100,00
		[$eFinancialYearFirst] = $this->createFinancialYears(TRUE);
		$eFinancialYearLast = $this->createFinancialYear($this->year + 2, TRUE);

		foreach([[$eFinancialYearFirst, '-03-01', 240.0, 200.0, 'V1'], [$eFinancialYearLast, '-01-30', 120.0, 113.74, 'F9']] as [$eFinancialYear, $day, $amount, $ht, $document]) {
			$this->write($eFinancialYear, substr($eFinancialYear['startDate'], 0, 4).$day, $sell($amount, $ht, $document, $eThirdPartyEmpty));
		}

		$this->pay($eFinancialYearFirst, $this->year.'-09-30', 120.0, 'F9');

		$lines = $this->assertReceipts([100.0, 0.0], 'deux exercices plus tard', $eFinancialYearFirst, $eFinancialYearLast);
		$this->assertEquals([0 => 100.0, 1 => 100.0, 2 => 213.74], $this->getUnpaid($lines), 'deux exercices plus tard : les deux ventes sont dues');

	}

	/**
	 * Un cabinet nomme le client à la seule ligne de banque. 211,00 rendus à l'un, à 5,5 %, retirent ses 200,00, et non une part
	 * du dernier règlement d'un autre, à 20 %. Celui qui n'a rien payé ne se fait rien rendre, et un remboursement
	 * sans aucun nom retire le dernier règlement du compte.
	 */
	public function testRefundToANamedCustomer(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$sell = fn(float $amount, \thirdParty\ThirdParty $eThirdPartySale, ?string $document = NULL, string $customer = '411') => [[$customer, self::D, $amount, $document], ['701', self::C, 200.0, NULL, $eThirdPartySale], ['44571', self::C, $amount - 200.0]];
		$pay = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyBank, ?string $document = NULL, string $customer = '411') => [['512', self::D, $amount, NULL, $eThirdPartyBank], [$customer, self::C, $amount, $document]];
		$giveBack = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyBank, string $customer = '411') => [[$customer, self::D, $amount], ['512', self::C, $amount, NULL, $eThirdPartyBank]];

		$sold = [[0, '03-01', $sell(211.0, $eThirdParty)], [0, '03-01', $sell(240.0, $eThirdPartyOther)]];
		$paid = [[0, '06-01', $pay(211.0, $eThirdParty)], [0, '07-01', $pay(240.0, $eThirdPartyOther)]];

		foreach([
			'nommé à la banque' => [[...$sold, ...$paid, [1, '01-10', $giveBack(211.0, $eThirdParty)]], [400.0, -200.0], [1 => 200.0], 0.0],
			'nommé au 411 du remboursement' => [[...$sold, ...$paid, [1, '01-10', [['411', self::D, 211.0, NULL, $eThirdParty], ['512', self::C, 211.0]]]], [400.0, -200.0], [1 => 200.0], 0.0],
			'un règlement sans nom, dont la vente en a un' => [[
				[0, '03-01', $sell(211.0, $eThirdParty, 'F1')], [0, '03-01', $sell(240.0, $eThirdPartyOther, 'F2')],
				[0, '06-01', $pay(211.0, $eThirdPartyEmpty, 'F1')], [0, '07-01', $pay(240.0, $eThirdPartyEmpty, 'F2')],
				[1, '01-10', $giveBack(211.0, $eThirdParty)],
			], [400.0, -200.0], [1 => 200.0], 0.0],
			'deux avoirs attendent' => [[...$sold, ...$paid,
				[0, '08-01', [['701', self::D, 200.0, NULL, $eThirdPartyOther], ['44571', self::D, 40.0], ['411', self::C, 240.0]]],
				[0, '08-02', [['701', self::D, 200.0, NULL, $eThirdParty], ['44571', self::D, 11.0], ['411', self::C, 211.0]]],
				[1, '01-10', $giveBack(211.0, $eThirdParty)],
			], [400.0, -200.0], [], 0.0],
			'après un règlement que rien ne nomme' => [[$sold[0], [0, '03-01', $sell(240.0, $eThirdPartyEmpty)], $paid[0], [0, '07-01', $pay(240.0, $eThirdPartyEmpty)], [1, '01-10', $giveBack(211.0, $eThirdParty)]], [400.0, -200.0], [1 => 200.0], 0.0],
			'il n\'a rien payé' => [[$sold[1], $paid[1], [1, '01-10', $giveBack(211.0, $eThirdParty)]], [200.0, 0.0], [], 211.0],
			'sans nom' => [[...$sold, ...$paid, [1, '01-10', $giveBack(120.0, $eThirdPartyEmpty)]], [400.0, -100.0], [1 => 100.0], 0.0],
			'compte propre, un autre nom à la banque' => [[
				[0, '03-01', $sell(240.0, $eThirdParty, NULL, '411DUPONT')], [0, '06-01', $pay(240.0, $eThirdParty, NULL, '411DUPONT')],
				[1, '01-10', $giveBack(240.0, $eThirdPartyOther, '411DUPONT')],
			], [200.0, -200.0], [1 => 200.0], 0.0],
		] as $label => [$entries, $receipts, $unpaid, $toCheckPaid]) {
			$this->assertEntries($label, $entries, $receipts, $unpaid, 0.0, $toCheckPaid);
		}

	}

	/**
	 * Un achat que rien ne paie compense dans l'année la vente la plus ancienne : le règlement de l'année d'après solde une autre
	 * vente. Payé par la banque, même plus tard, il ne compense rien, et l'année close perd ce qu'elle comptait. Il en va de même
	 * quand le client paie la vente entière.
	 */
	public function testPurchaseCompensatesInItsYear(): void {

		$eThirdParty = $this->createThirdParty();

		$getSale = fn(float $amount, float $ht) => [['411', self::D, $amount, NULL, $eThirdParty], ['701', self::C, $ht], ['44571', self::C, round($amount - $ht, 2)]];
		$getReceipt = fn(float $amount) => [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdParty]];

		$purchase = [['607', self::D, 100.0], ['44566', self::D, 20.0], ['411', self::C, 120.0, NULL, $eThirdParty]];
		$paid = [['411', self::D, 120.0, NULL, $eThirdParty], ['512', self::C, 120.0]];
		$paidInPart = [['411', self::D, 50.0, NULL, $eThirdParty], ['512', self::C, 50.0]];

		foreach([
			'une vente payée l\'année d\'après' => [[[0, '03-01', $getSale(120.0, 100.0)], [0, '04-01', $purchase], [1, '03-01', $getSale(120.0, 100.0)], [1, '04-01', $getReceipt(120.0)]], [100.0, 100.0], [], 0.0, 0.0],
			'la même chose chaque année' => [[[0, '03-01', $getSale(240.0, 200.0)], [0, '04-01', $purchase], [0, '05-01', $getReceipt(120.0)], [1, '03-01', $getSale(240.0, 200.0)], [1, '04-01', $purchase], [1, '05-01', $getReceipt(120.0)]], [200.0, 200.0], [], 0.0, 0.0],
			'deux taux' => [[[0, '03-01', $getSale(120.0, 100.0)], [0, '03-02', $getSale(211.0, 200.0)], [0, '04-01', $purchase], [1, '02-01', $getReceipt(211.0)]], [100.0, 200.0], [0 => 200.0], 0.0, 0.0],
			'au 471' => [[[0, '03-01', $getSale(120.0, 100.0)], [0, '04-01', [['471', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]]], [1, '03-01', $getSale(120.0, 100.0)], [1, '04-01', $getReceipt(120.0)]], [0.0, 100.0], [], 120.0, 0.0],
			'la banque ne l\'a pas encore payé' => [[[0, '03-01', $getSale(120.0, 100.0)], [0, '12-01', $purchase]], [100.0, 0.0], [], 0.0, 0.0],
			'la banque l\'a payé l\'année d\'après' => [[[0, '03-01', $getSale(120.0, 100.0)], [0, '12-01', $purchase], [1, '02-01', $paid], [1, '03-01', $getReceipt(120.0)]], [0.0, 100.0], [0 => 100.0], 120.0, 120.0],
			'le client paie la vente compensée' => [[[0, '03-01', $getSale(120.0, 100.0)], [0, '12-01', $purchase], [1, '02-01', $getReceipt(120.0)]], [0.0, 100.0], [0 => 100.0], 120.0, 0.0],
			'le client la paie, puis la banque une part de l\'achat' => [[[0, '03-01', $getSale(120.0, 100.0)], [0, '12-01', $purchase], [1, '02-01', $getReceipt(120.0)], [1, '03-01', $paidInPart]], [0.0, 100.0], [0 => 100.0], 120.0, 50.0],
			'la banque paie une part de l\'achat, puis le client la vente' => [[[0, '03-01', $getSale(120.0, 100.0)], [0, '12-01', $purchase], [1, '02-01', $paidInPart], [1, '03-01', $getReceipt(120.0)]], [0.0, 100.0], [0 => 100.0], 120.0, 50.0],
			'chacun ne paie qu\'une part' => [[[0, '03-01', $getSale(120.0, 100.0)], [0, '12-01', $purchase], [1, '02-01', $paidInPart], [1, '03-01', $getReceipt(50.0)]], [58.33, 41.67], [0 => 41.67], 50.0, 50.0],
			'deux ventes payées' => [[[0, '03-01', $getSale(120.0, 100.0)], [0, '12-01', $purchase], [1, '02-01', $getSale(120.0, 113.74)], [1, '03-01', $getReceipt(240.0)]], [0.0, 213.74], [0 => 100.0], 120.0, 0.0],
			'un remboursement d\'avant l\'achat ne le paie pas' => [[[0, '02-01', $getSale(120.0, 100.0)], [0, '03-01', $getReceipt(120.0)], [0, '04-01', [['701', self::D, 100.0], ['44571', self::D, 20.0], ['411', self::C, 120.0, NULL, $eThirdParty]]], [0, '05-01', $paid], [1, '03-01', $purchase], [1, '04-01', $paid]], [0.0, 0.0], [], 120.0, 120.0],
		] as $label => [$entries, $receipts, $unpaid, $toCheck, $toCheckPaid]) {
			$this->assertEntries($label, $entries, $receipts, $unpaid, $toCheck, $toCheckPaid);
		}

		// Le compte est au nom du client, et son tiers n'est qu'aux autres lignes
		$getNamedElsewhere = fn(array $lines) => array_map(fn(array $line) => str_starts_with($line[0], '411') ? ['411DUPONT', $line[1], $line[2]] : [$line[0], $line[1], $line[2], NULL, $eThirdParty], $lines);

		$this->assertEntries('tiers à une autre ligne', [
			[0, '03-01', $getNamedElsewhere($getSale(120.0, 100.0))],
			[0, '04-01', $getNamedElsewhere($purchase)],
			[1, '03-01', $getNamedElsewhere($getSale(120.0, 100.0))],
			[1, '04-01', $getNamedElsewhere($getReceipt(120.0))],
		], [100.0, 100.0]);

		$this->assertEntries('tiers à une autre ligne, chaque année', [
			[0, '03-01', $getNamedElsewhere($getSale(240.0, 200.0))],
			[0, '04-01', $getNamedElsewhere($purchase)],
			[0, '05-01', $getNamedElsewhere($getReceipt(120.0))],
			[1, '03-01', $getNamedElsewhere($getSale(240.0, 200.0))],
			[1, '04-01', $getNamedElsewhere($purchase)],
			[1, '05-01', $getNamedElsewhere($getReceipt(120.0))],
		], [200.0, 200.0]);

		$this->assertEntries('tiers à une autre ligne, sur deux comptes', [
			[0, '03-01', $getNamedElsewhere($getSale(120.0, 100.0))],
			[1, '04-01', [['512', self::D, 120.0, NULL, $eThirdParty], ['411DURAND', self::C, 120.0]]],
		], [0.0, 100.0], [0 => 100.0]);

		$this->assertEntries('tiers à une autre ligne, sans achat', [
			[0, '03-01', $getNamedElsewhere($getSale(120.0, 100.0))],
			[1, '03-01', $getNamedElsewhere($getSale(120.0, 113.74))],
			[1, '04-01', $getNamedElsewhere($getReceipt(120.0))],
		], [0.0, 100.0], [0 => 100.0, 1 => 113.74]);

		// L'achat précède la vente d'un an, et le client la paie l'année suivante : la compensation se retire où elle a compté
		$financialYears = $this->createFinancialYears(TRUE);
		$financialYears[] = $this->createFinancialYear($this->year + 2, TRUE);

		foreach([$purchase, $getSale(120.0, 100.0), $getReceipt(120.0)] as $position => $lines) {
			$this->write($financialYears[$position], ($this->year + $position).'-03-01', $lines);
		}

		$this->assertReceipts([0.0, 0.0, 100.0], 'achat d\'avant la vente', ...$financialYears);

	}

	/**
	 * Un compte d'achat au crédit face à qui l'a vendu est un retour : il réduit l'achat, et ce que la banque du fournisseur en
	 * rend n'est pas une recette. Une dépense d'une autre classe, ou refacturée à qui n'a encore rien vendu, compte.
	 */
	public function testPurchaseReturned(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		foreach([
			'puis payé du reste' => ['607', $eThirdParty, ['0-03-01 achat 1000', '0-04-01 retour 200', '0-05-01 banque 800'], [0.0, 0.0], 1000.0, 800.0],
			'à un autre compte de la classe' => ['601', $eThirdParty, ['0-03-01 achat 1000', '0-04-01 retour 200', '0-05-01 banque 800'], [0.0, 0.0], 1000.0, 800.0],
			'rabais sans achat connu' => ['609', $eThirdParty, ['0-04-01 retour 200', '0-05-01 règlement 200'], [0.0, 0.0], 200.0, 0.0],
			'sans paiement' => ['607', $eThirdParty, ['0-03-01 achat 1000', '0-04-01 retour 200'], [0.0, 0.0], 1000.0, 0.0],
			'à une immobilisation' => ['2154', $eThirdParty, ['0-03-01 achat 1000', '0-04-01 retour 200', '0-05-01 banque 800'], [0.0, 0.0], 1000.0, 800.0],
			'rendu par le fournisseur' => ['607', $eThirdParty, ['0-03-01 achat 1000', '0-03-10 banque 1000', '0-04-01 retour 200', '1-01-10 règlement 200'], [0.0, 0.0], 1200.0, 1000.0],
			'rendu, compte collectif' => ['607', $eThirdPartyEmpty, ['0-03-01 achat 1000', '0-03-10 banque 1000', '0-04-01 retour 200', '1-01-10 règlement 200'], [0.0, 166.67], 1000.0, 1000.0],
			'une vente due à côté' => ['607', $eThirdParty, ['0-02-01 vente 120', '0-03-01 achat 1000', '0-04-01 retour 200', '0-05-01 banque 680'], [100.0, 0.0], 880.0, 680.0],
			'une autre classe refacturée' => ['617', $eThirdParty, ['0-03-01 achat 1000', '0-03-10 banque 1000', '0-04-01 retour 120', '1-01-10 règlement 120'], [0.0, 100.0], 1000.0, 1000.0],
			'refacturé avant l\'achat' => ['607', $eThirdParty, ['0-02-01 retour 120', '0-02-10 règlement 120', '0-03-01 achat 1000', '0-03-10 banque 1000'], [100.0, 0.0], 1000.0, 1000.0],
			'refacturé au-delà de l\'achat' => ['607', $eThirdParty, ['0-03-01 achat 120', '0-03-10 banque 120', '0-04-01 retour 240', '0-05-01 règlement 240'], [100.0, 0.0], 240.0, 120.0],
		] as $label => [$account, $eThirdPartyCustomer, $steps, $receipts, $toCheck, $toCheckPaid]) {

			$unpaid = array_filter([0 => $receipts[1]]);

			$entries = [];

			foreach($steps as $step) {

				[$date, $kind, $amount] = explode(' ', $step);

				$ht = round($amount / 1.2, 2);
				$vat = round($amount - $ht, 2);

				$entries[] = [(int)$date[0], substr($date, 2), match($kind) {
					'vente' => [['411', self::D, (float)$amount, NULL, $eThirdPartyCustomer], ['701', self::C, $ht], ['44571', self::C, $vat]],
					'règlement' => [['512', self::D, (float)$amount], ['411', self::C, (float)$amount, NULL, $eThirdPartyCustomer]],
					'achat' => [[($account === '2154') ? $account : '607', self::D, $ht], ['44566', self::D, $vat], ['411', self::C, (float)$amount, NULL, $eThirdPartyCustomer]],
					'retour' => [['411', self::D, (float)$amount, NULL, $eThirdPartyCustomer], [$account, self::C, $ht], ['44566', self::C, $vat]],
					'banque' => [['411', self::D, (float)$amount, NULL, $eThirdPartyCustomer], ['512', self::C, (float)$amount]],
				}];

			}

			$this->assertEntries($label, $entries, $receipts, $unpaid, $toCheck, $toCheckPaid);

		}

	}

	/**
	 * L'exploitant ou l'associé qui rend un avoir le rend comme la banque : il se retire des recettes. Ce qu'il apporte à la
	 * banque, ou un transport qu'il paie, ne rend rien au client. Un compte d'attente ne dit pas à qui la somme est rendue.
	 */
	public function testOwnerGivesBackACreditNote(): void {

		$eThirdParty = $this->createThirdParty();

		$sale = [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 20.0]];
		$creditNote = [['701', self::D, 100.0], ['44571', self::D, 20.0], ['411', self::C, 120.0, NULL, $eThirdParty]];
		$getReceipt = fn(float $amount) => [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdParty]];

		foreach(['108' => TRUE, '455' => TRUE, '467' => FALSE] as $account => $isOwner) {

			$account = (string)$account;

			$this->assertEntries($account.' : avoir pour partie au client', [
				[0, '03-01', $sale],
				[0, '04-01', $getReceipt(100.0)],
				[1, '02-01', [['701', self::D, 100.0], ['44571', self::D, 20.0], ['411', self::C, 20.0, NULL, $eThirdParty], [$account, self::C, 100.0]]],
			], [83.33, $isOwner ? -83.33 : 0.0], [0 => 16.67], 0.0, $isOwner ? 0.0 : 100.0);

			$this->assertEntries($account.' : avoir au client, rendu ensuite', [
				[0, '03-01', $sale],
				[0, '04-01', $getReceipt(120.0)],
				[1, '02-01', $creditNote],
				[1, '03-01', [['411', self::D, 120.0, NULL, $eThirdParty], [$account, self::C, 120.0]]],
			], [100.0, $isOwner ? -100.0 : 0.0], [], 0.0, $isOwner ? 0.0 : 120.0);

		}

		// Sur un compte collectif sans tiers, son écriture ne dit pas si elle rend une somme ou corrige un règlement
		$unnamed = [
			[0, '03-01', [['411', self::D, 240.0], ['701', self::C, 200.0], ['44571', self::C, 40.0]]],
			[0, '04-01', [['512', self::D, 240.0], ['411', self::C, 240.0]]],
		];

		foreach([
			'par l\'associé' => [[[1, '02-01', [['411', self::D, 60.0], ['4551', self::C, 60.0]]]], 0.0, [], 60.0],
			'par l\'exploitant' => [[[1, '02-01', [['411', self::D, 60.0], ['108', self::C, 60.0]]]], 0.0, [], 60.0],
			'par la banque' => [[[1, '02-01', [['411', self::D, 60.0], ['512', self::C, 60.0]]]], -50.0, [1 => 50.0], 0.0],
			'par l\'associé et par la banque' => [[[1, '02-01', [['411', self::D, 60.0], ['512', self::C, 30.0], ['4551', self::C, 30.0]]]], -25.0, [1 => 25.0], 30.0],
			'par l\'associé, avec un avoir' => [[[1, '02-01', [['701', self::D, 50.0], ['44571', self::D, 10.0], ['411', self::C, 60.0]]], [1, '02-02', [['411', self::D, 60.0], ['4551', self::C, 60.0]]]], -50.0, [], 0.0],
		] as $label => [$entries, $receipts, $unpaid, $toCheckPaid]) {
			$this->assertEntries('compte collectif, payé '.$label, [...$unnamed, ...$entries], [200.0, $receipts], $unpaid, 0.0, $toCheckPaid);
		}

		// Au client que son écriture nomme, l'associé rend ce qu'il a reçu
		$this->assertEntries('compte collectif, client nommé', [
			[0, '03-01', [['411', self::D, 240.0, NULL, $eThirdParty], ['701', self::C, 200.0], ['44571', self::C, 40.0]]],
			[0, '04-01', [['512', self::D, 240.0], ['411', self::C, 240.0, NULL, $eThirdParty]]],
			[1, '02-01', [['411', self::D, 60.0, NULL, $eThirdParty], ['4551', self::C, 60.0]]],
		], [200.0, -50.0], [1 => 50.0]);

		// Dans le relevé du mois, l'apport à la banque ne paie pas ce que le client doit d'un autre compte
		$this->assertEntries('apport à la banque', [
			[0, '03-01', $sale],
			[0, '03-31', [['512', self::D, 620.0], ['411', self::C, 120.0, NULL, $eThirdParty], ['108', self::C, 500.0], ['411', self::D, 60.0, NULL, $eThirdParty], ['467', self::C, 60.0]]],
		], [100.0, 0.0]);

		$this->assertEntries('bilan repris en une écriture', [
			[0, '01-01', [['411', self::D, 120.0, NULL, $eThirdParty], ['512', self::D, 80.0], ['101', self::C, 50.0], ['4551', self::C, 150.0]]],
			[0, '04-01', $getReceipt(120.0)],
		], [0.0, 0.0], [], 120.0);

		$this->assertEntries('transport payé par l\'exploitant', [
			[0, '03-01', $sale],
			[0, '04-01', [...$creditNote, ['624', self::D, 30.0], ['108', self::C, 30.0]]],
		], [0.0, 0.0]);

	}

	/**
	 * Un règlement sans tiers solde l'à-nouveau ou la vente de son montant, nommée ou non, que son client ne solde pas lui-même. Si
	 * deux ventes de ce montant n'ont pas le même hors taxes, il compte au taux moyen du compte.
	 */
	public function testReceiptWithoutCustomerOfANamedSale(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getSale = fn(\thirdParty\ThirdParty $eThirdPartySale, float $ht) => [['411', self::D, 120.0, NULL, $eThirdPartySale], ['701', self::C, $ht], ['44571', self::C, round(120.0 - $ht, 2)]];

		foreach([
			'seule de son montant' => [[$getSale($eThirdParty, 100.0)], $eThirdPartyEmpty, 100.0, [0 => 100.0]],
			'deux clients au même montant' => [[$getSale($eThirdParty, 100.0), $getSale($eThirdPartyOther, 113.74)], $eThirdPartyEmpty, 106.87, [0 => 213.74, 1 => 106.87]],
			'une vente sans tiers au même montant' => [[$getSale($eThirdParty, 100.0), $getSale($eThirdPartyEmpty, 113.74)], $eThirdPartyEmpty, 106.87, [0 => 213.74, 1 => 106.87]],
			'un autre nom à la banque' => [[$getSale($eThirdParty, 100.0)], $eThirdPartyOther, 120.0, [0 => 100.0, 1 => 100.0]],
		] as $label => [$sales, $eThirdPartyBank, $receipts, $unpaid]) {

			$this->assertEntries($label, [
				...array_map(fn(array $sale) => [0, '12-01', $sale], $sales),
				[1, '01-10', [['512', self::D, 120.0, NULL, $eThirdPartyBank], ['411', self::C, 120.0]]],
			], [0.0, $receipts], $unpaid, toCheckCounted: ($receipts === 120.0) ? 120.0 : 0.0);

		}

		[$eFinancialYear] = $this->createFinancialYears(TRUE);

		$this->write($eFinancialYear, $this->year.'-01-01', [['411', self::D, 788.0, NULL, $eThirdParty], ['101', self::C, 788.0]], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);
		$this->pay($eFinancialYear, $this->year.'-04-01', 788.0);

		$this->assertEquals([], $this->getUnpaid($this->assertReceipts([788.0], 'à-nouveau', $eFinancialYear)), 'à-nouveau : rien ne reste dû');

		// Le client nommé solde lui-même sa vente, avant ou après : le règlement sans nom paie la vente sans nom
		$getUnnamedSale = fn(float $amount) => [['411', self::D, $amount], ['701', self::C, round($amount / 1.2, 2)], ['44571', self::C, round($amount - round($amount / 1.2, 2), 2)]];
		$getReceipt = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyReceived) => [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdPartyReceived]];

		foreach([
			'par un règlement' => [[0, '04-01', $getReceipt(120.0, $eThirdParty)], [113.74, 200.0], [], 0.0],
			'par un avoir' => [[0, '04-01', [['701', self::D, 113.74], ['44571', self::D, 6.26], ['411', self::C, 120.0, NULL, $eThirdParty]]], [0.0, 200.0], [], 0.0],
			'par un achat' => [[0, '04-01', [['607', self::D, 100.0], ['44566', self::D, 20.0], ['411', self::C, 120.0, NULL, $eThirdParty]]], [113.74, 200.0], [], 0.0],
			'par un règlement venu après' => [[1, '05-01', $getReceipt(120.0, $eThirdParty)], [0.0, 313.74], [0 => 113.74], 0.0],
		] as $label => [$settled, $receipts, $unpaid, $toCheck]) {

			$this->assertEntries('vente soldée '.$label, [
				[0, '03-01', $getSale($eThirdParty, 113.74)],
				$settled,
				[1, '02-01', $getUnnamedSale(240.0)],
				[1, '03-01', $getReceipt(120.0, $eThirdPartyEmpty)],
				[1, '04-01', $getReceipt(120.0, $eThirdPartyEmpty)],
			], $receipts, $unpaid, $toCheck);

		}

		$this->assertEntries('trois ventes de l\'année', [
			[0, '01-10', [['411', self::D, 15.0, NULL, $eThirdParty], ['701', self::C, 12.5], ['44571', self::C, 2.5]]],
			[0, '02-10', $getReceipt(15.0, $eThirdParty)],
			[0, '03-10', $getUnnamedSale(45.0)],
			[0, '04-10', $getReceipt(15.0, $eThirdPartyEmpty)],
			[0, '05-10', $getReceipt(30.0, $eThirdPartyEmpty)],
		], [50.0, 0.0]);

		// Le même client paie ses autres ventes à son nom
		$sales = [[0, '01-10', $getSale($eThirdParty, 100.0)], [0, '01-20', $getReceipt(120.0, $eThirdPartyEmpty)]];
		$smallSale = [['411', self::D, 60.0, NULL, $eThirdParty], ['701', self::C, 50.0], ['44571', self::C, 10.0]];

		foreach([
			'la même année' => [[[0, '02-10', $getSale($eThirdParty, 100.0)], [0, '02-20', $getReceipt(120.0, $eThirdParty)]], [200.0, 0.0], []],
			'l\'année d\'après' => [[[1, '02-10', $getSale($eThirdParty, 100.0)], [1, '02-20', $getReceipt(120.0, $eThirdParty)]], [100.0, 100.0], []],
			'd\'un autre montant' => [[[1, '02-10', $smallSale], [1, '02-20', $getReceipt(60.0, $eThirdParty)]], [100.0, 50.0], []],
			'annulée par un avoir' => [[[1, '02-10', $smallSale], [1, '02-20', [['701', self::D, 50.0], ['44571', self::D, 10.0], ['411', self::C, 60.0, NULL, $eThirdParty]]]], [100.0, 0.0], []],
			'payée d\'avance' => [[[0, '02-10', $getReceipt(60.0, $eThirdParty)], [0, '02-20', $smallSale]], [150.0, 0.0], []],
			'encore due' => [[[0, '02-10', $getSale($eThirdParty, 100.0)], [0, '02-20', $getReceipt(120.0, $eThirdParty)], [1, '02-10', $smallSale]], [200.0, 0.0], [1 => 50.0]],
		] as $label => [$entries, $receipts, $unpaid]) {
			$this->assertEntries('une autre vente, '.$label, [...$sales, ...$entries], $receipts, $unpaid);
		}

		$this->assertEntries('le reste d\'une vente', [
			[0, '01-10', $getSale($eThirdParty, 100.0)],
			[0, '01-20', $getReceipt(50.0, $eThirdParty)],
			[1, '01-20', $getReceipt(70.0, $eThirdPartyEmpty)],
		], [41.67, 58.33], [0 => 58.33]);

		// Son client verse ensuite ce montant, et sa vente à venir l'attend : le règlement sans nom peut payer la première
		$this->assertEntries('la vente de son montant, et une avance de son client', [
			[0, '01-10', $getSale($eThirdParty, 113.74)],
			[0, '01-15', $getUnnamedSale(240.0)],
			[0, '01-20', $getReceipt(120.0, $eThirdPartyEmpty)],
			[0, '02-10', $getReceipt(120.0, $eThirdParty)],
			[1, '02-20', $getSale($eThirdParty, 113.74)],
		], [227.48, 0.0], [0 => 200.0, 1 => 200.0]);

		// Lequel des deux a payé ne change ni les recettes ni ce qui reste dû
		$this->assertEntries('deux clients au même hors taxes', [
			[0, '12-01', $getSale($eThirdParty, 100.0)],
			[1, '01-05', $getSale($eThirdPartyOther, 100.0)],
			[1, '01-10', $getReceipt(120.0, $eThirdPartyEmpty)],
		], [0.0, 100.0], [0 => 100.0, 1 => 100.0]);

		$this->assertEntries('une autre vente, payée avant', [
			[0, '01-10', $getSale($eThirdParty, 100.0)],
			[0, '01-15', $smallSale],
			[0, '01-18', $getReceipt(60.0, $eThirdParty)],
			[0, '01-20', $getReceipt(120.0, $eThirdPartyEmpty)],
		], [150.0, 0.0]);

		// Il n'en doit qu'une aux règlements sans nom, l'autre étant payée à son nom ensuite
		$this->assertEntries('un règlement sans nom de trop', [
			[0, '01-10', $getSale($eThirdParty, 100.0)],
			[0, '01-11', $getSale($eThirdParty, 100.0)],
			[0, '01-20', $getReceipt(120.0, $eThirdPartyEmpty)],
			[0, '01-21', $getReceipt(120.0, $eThirdPartyEmpty)],
			[0, '02-10', $getReceipt(120.0, $eThirdParty)],
		], [320.0, 0.0], toCheckCounted: 120.0);

		// L'achat que la banque a payé n'a pas soldé la vente
		$this->assertEntries('un achat payé', [
			[0, '01-10', $getSale($eThirdParty, 100.0)],
			[0, '01-12', [['607', self::D, 100.0], ['44566', self::D, 20.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
			[0, '01-15', [['411', self::D, 120.0, NULL, $eThirdParty], ['512', self::C, 120.0]]],
			[0, '01-20', $getReceipt(120.0, $eThirdPartyEmpty)],
		], [100.0, 0.0], [], 120.0, 120.0);

		// Ni sa vente, que le client paie à son nom, ni son achat, que la banque lui paie, ne laisse une dette au règlement sans nom
		$this->assertEntries('un achat payé, la vente payée à son nom', [
			[0, '01-10', $getSale($eThirdParty, 113.74)],
			[0, '01-12', [['607', self::D, 100.0], ['44566', self::D, 20.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
			[0, '01-15', [['411', self::D, 120.0, NULL, $eThirdParty], ['512', self::C, 120.0]]],
			[0, '01-16', $getUnnamedSale(240.0)],
			[0, '01-20', $getReceipt(120.0, $eThirdPartyEmpty)],
			[1, '01-20', $getReceipt(120.0, $eThirdParty)],
		], [100.0, 113.74], [0 => 213.74, 1 => 100.0], 120.0, 120.0);

		$this->assertEntries('un avoir rendu, puis une vente', [
			[0, '01-05', $getSale($eThirdParty, 100.0)],
			[0, '01-06', $getReceipt(120.0, $eThirdParty)],
			[0, '01-07', [['701', self::D, 100.0], ['44571', self::D, 20.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
			[0, '01-08', [['411', self::D, 120.0, NULL, $eThirdParty], ['512', self::C, 120.0]]],
			[0, '01-10', $getSale($eThirdParty, 100.0)],
			[0, '01-20', $getReceipt(120.0, $eThirdPartyEmpty)],
		], [100.0, 0.0]);

		$this->assertEntries('un chèque impayé, puis repayé', [
			[0, '01-05', $getSale($eThirdParty, 100.0)],
			[0, '01-06', $getReceipt(120.0, $eThirdParty)],
			[0, '01-08', [['411', self::D, 120.0, NULL, $eThirdParty], ['512', self::C, 120.0]]],
			[0, '01-10', $getSale($eThirdParty, 100.0)],
			[0, '01-12', $getReceipt(120.0, $eThirdParty)],
			[0, '01-20', $getReceipt(120.0, $eThirdPartyEmpty)],
		], [200.0, 0.0]);

		$this->assertEntries('nommé, la vente sans nom', [
			[0, '01-10', $getUnnamedSale(120.0)],
			[0, '01-20', $getReceipt(120.0, $eThirdParty)],
		], [100.0, 0.0]);

		$this->assertEntries('sans nom, pour deux ventes', [
			[0, '01-10', $getSale($eThirdParty, 100.0)],
			[0, '01-12', $smallSale],
			[0, '01-20', $getReceipt(180.0, $eThirdPartyEmpty)],
		], [150.0, 0.0]);

		// Rendu par la banque, il n'est plus à vérifier que pour ce qui en reste
		$this->assertEntries('rendu en partie', [
			[0, '01-20', $getReceipt(120.0, $eThirdParty)],
			[0, '02-20', [['411', self::D, 50.0, NULL, $eThirdParty], ['512', self::C, 50.0]]],
		], [70.0, 0.0], toCheckCounted: 70.0);

		$this->assertEntries('un débit qui n\'est pas une vente', [
			[0, '01-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['471', self::C, 120.0]]],
			[0, '01-20', $getReceipt(120.0, $eThirdPartyEmpty)],
		], [0.0, 0.0], toCheck: 120.0);

		$this->assertEntries('écrite après le règlement', [
			[0, '03-01', $getReceipt(120.0, $eThirdPartyEmpty)],
			[1, '03-01', $getSale($eThirdParty, 100.0)],
		], [100.0, 0.0]);

		// Un crédit dont la contrepartie ne dit rien l'éteint sans compter
		$this->assertEntries('éteinte par une régularisation', [
			[0, '12-01', $getSale($eThirdParty, 100.0)],
			[1, '01-10', [['129', self::D, 120.0], ['411', self::C, 120.0]]],
		], [0.0, 0.0], [0 => 100.0], 120.0);

	}

	/**
	 * Le client se lit à la ligne du 411 ou, quand elle est vide, à celle qui nomme quelqu'un : la réponse est la même d'une
	 * année à l'autre, et d'une écriture à l'autre.
	 */
	public function testCustomerNamedOnAnotherLine(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		// Deux clients : celui de la ligne du 411, puis celui de l'autre ligne
		$getSale = fn(float $amount, float $ht, \thirdParty\ThirdParty $eThirdPartyCustomer, \thirdParty\ThirdParty $eThirdPartySale) => [['411', self::D, $amount, NULL, $eThirdPartyCustomer], ['701', self::C, $ht, NULL, $eThirdPartySale], ['44571', self::C, round($amount - $ht, 2)]];
		$getReceipt = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyCustomer, \thirdParty\ThirdParty $eThirdPartyBank) => [['512', self::D, $amount, NULL, $eThirdPartyBank], ['411', self::C, $amount, NULL, $eThirdPartyCustomer]];
		$getRefund = fn(float $amount) => [['411', self::D, $amount], ['512', self::C, $amount, NULL, $eThirdParty]];

		$creditNote = [['701', self::D, 100.0], ['44571', self::D, 20.0], ['411', self::C, 120.0, NULL, $eThirdParty]];
		$getPurchase = fn(float $amount) => [['607', self::D, round($amount / 1.2, 2)], ['44566', self::D, round($amount - round($amount / 1.2, 2), 2)], ['411', self::C, $amount, NULL, $eThirdParty]];

		foreach([
			'deux taux' => [[$getReceipt(120.0, $eThirdParty, $eThirdPartyEmpty)], 113.74, [100.0, 113.74]],
			'un taux' => [[$getReceipt(120.0, $eThirdParty, $eThirdPartyEmpty)], 100.0, [100.0, 100.0]],
			'un achat' => [[$getPurchase(120.0)], 100.0, [100.0, 100.0]],
			'un achat et le reste' => [[$getPurchase(30.0), $getReceipt(90.0, $eThirdParty, $eThirdPartyEmpty)], 100.0, [100.0, 100.0]],
			'un avoir' => [[$creditNote], 113.74, [0.0, 113.74]],
		] as $label => [$settlements, $ht, $receipts]) {

			$this->assertEntries('à sa ligne puis à la banque, '.$label, [
				[0, '03-01', $getSale(120.0, 100.0, $eThirdParty, $eThirdPartyEmpty)],
				...array_map(fn(array $settlement) => [0, '04-01', $settlement], $settlements),
				[1, '03-01', $getSale(120.0, $ht, $eThirdParty, $eThirdPartyEmpty)],
				[1, '04-01', $getReceipt(120.0, $eThirdPartyEmpty, $eThirdParty)],
			], $receipts);

		}

		// Il n'est nommé qu'à la banque : ni son taux ni sa dette ne sont ceux des autres
		$salesOther = [0, '01-05', $getSale(633.0, 600.0, $eThirdPartyEmpty, $eThirdPartyEmpty)];

		foreach(['à sa ligne' => [$eThirdParty, $eThirdPartyEmpty], 'à celle de la vente' => [$eThirdPartyEmpty, $eThirdParty]] as $place => $customer) {

			$this->assertEntries('la veille de sa facture, nommé '.$place, [
				$salesOther,
				[0, '03-01', $getReceipt(120.0, $eThirdPartyEmpty, $eThirdParty)],
				[0, '03-02', $getSale(120.0, 100.0, ...$customer)],
			], [100.0, 0.0], [0 => 600.0, 1 => 600.0]);

			$this->assertEntries('en décembre, sa facture en janvier, nommé '.$place, [
				$salesOther,
				[0, '12-30', $getReceipt(120.0, $eThirdPartyEmpty, $eThirdParty)],
				[1, '01-02', $getSale(120.0, 100.0, ...$customer)],
			], [100.0, 0.0], [0 => 600.0, 1 => 600.0]);

			$this->assertEntries('plus que sa vente, nommé '.$place, [
				$salesOther,
				[0, '03-02', $getSale(120.0, 100.0, ...$customer)],
				[0, '04-01', $getReceipt(130.0, $eThirdPartyEmpty, $eThirdParty)],
			], [110.0, 0.0], [0 => 600.0, 1 => 600.0], toCheckCounted: 10.0);

		}

		$this->assertEntries('la ligne du 411 l\'emporte sur la banque', [
			[0, '02-01', $getSale(120.0, 100.0, $eThirdParty, $eThirdPartyEmpty)],
			[0, '02-02', $getSale(120.0, 113.74, $eThirdPartyOther, $eThirdPartyEmpty)],
			[0, '04-01', $getReceipt(120.0, $eThirdParty, $eThirdPartyOther)],
		], [100.0, 0.0], [0 => 113.74, 1 => 113.74]);

		$this->assertEntries('deux noms hors de la ligne du 411', [
			[0, '02-01', $getSale(120.0, 100.0, $eThirdParty, $eThirdPartyEmpty)],
			[0, '02-02', $getSale(240.0, 227.48, $eThirdPartyEmpty, $eThirdPartyEmpty)],
			[0, '04-01', [['512', self::D, 70.0, NULL, $eThirdParty], ['531', self::D, 50.0, NULL, $eThirdPartyOther], ['411', self::C, 120.0]]],
		], [100.0, 0.0], [0 => 227.48, 1 => 227.48]);

		// Rendu sans avoir, il redevient dû ; sans vente à lui, il ne baisse pas les recettes
		$this->assertEntries('un remboursement', [
			$salesOther,
			[0, '02-02', $getSale(120.0, 100.0, $eThirdParty, $eThirdPartyEmpty)],
			[0, '04-01', $getReceipt(120.0, $eThirdPartyEmpty, $eThirdParty)],
			[1, '02-01', $getRefund(60.0)],
		], [100.0, -50.0], [0 => 600.0, 1 => 650.0]);

		$this->assertEntries('un remboursement sans vente à lui', [
			$salesOther,
			[0, '04-01', $getReceipt(633.0, $eThirdPartyEmpty, $eThirdPartyEmpty)],
			[1, '02-01', $getRefund(60.0)],
		], [600.0, 0.0], toCheckPaid: 60.0);

	}

	/**
	 * Un payeur sans aucune vente à son nom paie peut-être une vente que rien ne nomme : celle de son montant, sinon toutes au
	 * taux moyen. Jamais celle d'un autre client, et le reste est à vérifier.
	 */
	public function testPayerWithoutSale(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getSale = fn(float $amount, float $ht, \thirdParty\ThirdParty $eThirdPartySale) => [['411', self::D, $amount], ['701', self::C, $ht, NULL, $eThirdPartySale], ['44571', self::C, round($amount - $ht, 2)]];
		$getReceipt = fn(float $amount) => [['512', self::D, $amount, NULL, $eThirdParty], ['411', self::C, $amount]];

		foreach([
			'au taux moyen' => [[$getSale(633.0, 600.0, $eThirdPartyEmpty)], 120.0, 113.74, 486.26, 0.0],
			'les ventes sont à un autre' => [[$getSale(633.0, 600.0, $eThirdPartyOther)], 120.0, 120.0, 600.0, 120.0],
			'la vente de son montant' => [[$getSale(633.0, 600.0, $eThirdPartyEmpty), $getSale(120.0, 100.0, $eThirdPartyEmpty)], 120.0, 100.0, 600.0, 0.0],
			'celle de son montant est à un autre' => [[$getSale(120.0, 100.0, $eThirdPartyOther)], 120.0, 120.0, 100.0, 120.0],
			'deux de son montant, au même taux' => [[$getSale(633.0, 600.0, $eThirdPartyEmpty), $getSale(120.0, 100.0, $eThirdPartyEmpty), $getSale(120.0, 100.0, $eThirdPartyEmpty)], 120.0, 100.0, 700.0, 0.0],
			'deux de son montant, à deux taux' => [[$getSale(120.0, 100.0, $eThirdPartyEmpty), $getSale(120.0, 113.74, $eThirdPartyEmpty)], 120.0, 106.87, 106.87, 0.0],
			'plus que les ventes sans nom' => [[$getSale(120.0, 100.0, $eThirdPartyEmpty)], 150.0, 130.0, 0.0, 30.0],
			'sa vente, et trop' => [[$getSale(120.0, 100.0, $eThirdParty), $getSale(30.0, 25.0, $eThirdPartyEmpty)], 150.0, 130.0, 25.0, 30.0],
		] as $label => [$sales, $amount, $receipts, $unpaid, $toCheckCounted]) {

			$this->assertEntries('payeur, '.$label, [
				...array_map(fn(array $sale) => [0, '02-01', $sale], $sales),
				[0, '04-01', $getReceipt($amount)],
			], [$receipts, 0.0], array_filter([$unpaid, $unpaid]), toCheckCounted: $toCheckCounted);

		}

		foreach(['la veille' => [0, '04-02'], 'l\'année d\'avant' => [1, '01-02']] as $label => [$position, $day]) {

			$this->assertEntries('sa vente vient après, payée '.$label, [
				[0, '02-01', $getSale(120.0, 113.74, $eThirdPartyEmpty)],
				[0, '04-01', $getReceipt(120.0)],
				[$position, $day, $getSale(120.0, 100.0, $eThirdParty)],
			], [100.0, 0.0], [0 => 113.74, 1 => 113.74]);

		}

		// Un règlement sans aucun nom paie de même la vente de son montant
		$this->assertEntries('sans aucun nom, le montant de la première vente', [
			[0, '02-01', $getSale(120.0, 100.0, $eThirdPartyEmpty)],
			[0, '02-02', $getSale(211.0, 200.0, $eThirdPartyEmpty)],
			[0, '04-01', [['512', self::D, 120.0], ['411', self::C, 120.0]]],
		], [100.0, 0.0], [0 => 200.0, 1 => 200.0]);

		// Ce que la banque lui rend n'est pas une vente à son nom
		$this->assertEntries('payeur, remboursé', [
			[0, '02-01', $getSale(633.0, 600.0, $eThirdPartyEmpty)],
			[0, '04-01', $getReceipt(120.0)],
			[1, '02-01', [['411', self::D, 60.0, NULL, $eThirdParty], ['512', self::C, 60.0]]],
		], [113.74, -56.87], [0 => 486.26, 1 => 543.13]);

		$this->assertEntries('payeur, un avoir à son nom', [
			[0, '02-01', $getSale(240.0, 200.0, $eThirdPartyEmpty)],
			[0, '03-01', [['701', self::D, 100.0, NULL, $eThirdParty], ['44571', self::D, 20.0], ['411', self::C, 120.0]]],
			[0, '04-01', $getReceipt(120.0)],
		], [100.0, 0.0]);

		// Sa vente et son règlement ne sont nommés que d'un côté : la pièce les relie
		$this->assertEntries('la pièce d\'une vente nommée ailleurs', [
			[0, '02-01', [['411', self::D, 120.0, 'F1'], ['701', self::C, 100.0, NULL, $eThirdPartyOther], ['44571', self::C, 20.0]]],
			[0, '02-02', [['411', self::D, 240.0, 'F2'], ['701', self::C, 227.48, NULL, $eThirdPartyOther], ['44571', self::C, 12.52]]],
			[0, '04-01', [['512', self::D, 180.0], ['411', self::C, 180.0, 'F2']]],
		], [170.61, 0.0], [0 => 156.87, 1 => 156.87]);

		// Celle de l'année d'avant a déjà été payée
		$this->assertEntries('payeur, une vente par année', [
			[0, '04-01', $getSale(360.0, 300.0, $eThirdPartyEmpty)],
			[0, '04-08', [['512', self::D, 360.0], ['411', self::C, 360.0]]],
			[1, '02-28', $getSale(360.0, 300.0, $eThirdPartyEmpty)],
			[1, '05-23', $getReceipt(360.0)],
		], [300.0, 300.0]);

	}

	/** Celui que nomme une charge verse l'argent des clients, ou porte leurs colis : il n'en est un que s'il a une vente. */
	public function testIntermediaryIsNotTheCustomer(): void {

		$eThirdParty = $this->createThirdParty();
		$sale = [0, '01-05', [['411', self::D, 633.0], ['701', self::C, 600.0], ['44571', self::C, 33.0]]];
		$receipt = [0, '04-01', [['512', self::D, 103.0, NULL, $eThirdParty], ['6222', self::D, 2.5, NULL, $eThirdParty], ['411', self::C, 105.5]]];

		$this->assertEntries('nommé à la commission', [$sale, $receipt], [100.0, 0.0], [0 => 500.0, 1 => 500.0]);

		$this->assertEntries('son virement sans commission', [
			$sale,
			$receipt,
			[0, '05-01', [['512', self::D, 105.5, NULL, $eThirdParty], ['411', self::C, 105.5]]],
		], [200.0, 0.0], [0 => 400.0, 1 => 400.0]);

		$this->assertEntries('il a aussi une vente', [
			$sale,
			[0, '02-01', [['411', self::D, 211.0], ['701', self::C, 175.84, NULL, $eThirdParty], ['44571', self::C, 35.16]]],
			$receipt,
		], [87.92, 0.0], [0 => 687.92, 1 => 687.92]);

		// Son virement est celui de clients inconnus, l'excédent d'un payeur est à vérifier
		$smallSale = [0, '01-05', [['411', self::D, 60.0], ['701', self::C, 50.0], ['44571', self::C, 10.0]]];

		$this->assertEntries('nommé une fois par la ligne du 411', [
			$smallSale,
			$receipt,
			[0, '05-01', [['512', self::D, 40.0], ['411', self::C, 40.0, NULL, $eThirdParty]]],
		], [135.5, 0.0], toCheckCounted: 85.5);

		$this->assertEntries('transporteur nommé au port refacturé', [
			[0, '02-01', [['411', self::D, 120.0], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
			[0, '02-02', [['411', self::D, 60.0], ['6261', self::C, 50.0, NULL, $eThirdParty], ['44571', self::C, 10.0]]],
			[0, '03-01', [['512', self::D, 180.0], ['411', self::C, 180.0]]],
		], [150.0, 0.0]);

		[$eFinancialYear] = $this->createFinancialYears(TRUE);

		foreach([$smallSale, $receipt] as [, $day, $lines]) {
			$this->write($eFinancialYear, $this->year.'-'.$day, $lines);
		}

		$lines = $this->assertReceipts([95.5], 'plus que les ventes', $eFinancialYear);
		$this->assertEquals(45.5, $this->sumAmounts($lines['toCheckCounted']), 'plus que les ventes : le surplus est à vérifier, comme sans nom');

		$this->assertEntries('la ligne du 411 le nomme', [
			$sale,
			[0, '04-01', [['512', self::D, 103.0, NULL, $eThirdParty], ['6222', self::D, 2.5, NULL, $eThirdParty], ['411', self::C, 105.5, NULL, $eThirdParty]]],
		], [105.5, 0.0], [0 => 600.0, 1 => 600.0], toCheckCounted: 105.5);

	}

	/** Le hors taxes de deux ventes est le même, mais pas leurs comptes : le règlement se répartit entre eux au rapport des ventes. */
	public function testReceiptBetweenTwoAccounts(): void {

		$getSale = fn(array $lines) => [['411', self::D, 120.0, NULL, $this->createThirdParty()], ...$lines, ['44571', self::C, 20.0]];

		$lines = $this->assertEntries('deux comptes de vente', [
			[0, '12-01', $getSale([['701', self::C, 100.0]])],
			[1, '01-05', $getSale([['701', self::C, 40.0], ['707', self::C, 60.0]])],
			[1, '01-10', [['512', self::D, 120.0], ['411', self::C, 120.0]]],
		], [0.0, 100.0], [0 => 100.0, 1 => 100.0]);

		$this->assertEquals(70.0, $this->sumAmounts(array_filter($lines['added'], fn(array $line) => str_starts_with($line['accountLabel'], '701'))), 'deux comptes de vente : la moitié de 140,00 au 701');

		$lines = $this->assertEntries('un autre compte de vente', [
			[0, '12-01', $getSale([['701', self::C, 100.0]])],
			[1, '01-05', $getSale([['707', self::C, 100.0]])],
			[1, '01-10', [['512', self::D, 120.0], ['411', self::C, 120.0]]],
		], [0.0, 100.0], [0 => 100.0, 1 => 100.0]);

		$this->assertEquals(50.0, $this->sumAmounts(array_filter($lines['added'], fn(array $line) => str_starts_with($line['accountLabel'], '701'))), 'un autre compte de vente : la moitié de chaque vente');

		$eThirdParty = $this->createThirdParty();

		$lines = $this->assertEntries('reçu puis rendu en entier', [
			[0, '01-20', [['512', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
			[0, '02-20', [['411', self::D, 120.0, NULL, $eThirdParty], ['512', self::C, 120.0]]],
		], [0.0, 0.0]);

		$this->assertEquals([120.0, -120.0], array_column($lines['toCheckCounted'], 'amount'), 'rendu en entier : ses deux écritures se compensent');

	}

	/**
	 * Des suites tirées au hasard, toujours les mêmes, dont la réponse se calcule sans rien rapprocher : chacun a son taux et ses
	 * montants, ses recettes sont ce qu'il verse, et son dû le solde de son compte.
	 *
	 * Le premier client se nomme à chaque règlement, qu'il paie en une fois, en deux ou d'avance : la moitié d'une vente sans nom
	 * a le montant des siennes. Les deux suivants ne se nomment pas toujours, mais personne d'autre ne doit leurs montants. Le
	 * dernier a son propre compte.
	 */
	public function testReceiptsDrawnAtRandom(): void {

		$customers = [
			['411', $this->createThirdParty(), 100, [240 => 227.48, 120 => 113.74], [4, 7]],
			['411', $this->createThirdParty(), 50, [66 => 55.0, 132 => 110.0], [0, 4]],
			['411', $this->createThirdParty(), 50, [422 => 400.0, 211 => 200.0], [0, 4]],
			['411', new \thirdParty\ThirdParty(), 0, [240 => 200.0], [5, 5]],
			['411DUPONT', new \thirdParty\ThirdParty(), 0, [240 => 200.0, 120 => 100.0], [4, 7]],
		];

		// Une pièce sur deux nomme le client à la ligne d'en face
		$eThirdPartyPayer = $this->createThirdParty();

		$place = function(array $lines, int $position) use($eThirdPartyPayer): array {

			$from = array_find_key($lines, fn(array $line) => str_starts_with($line[0], '411'));
			$to = ($from === 0) ? 1 : 0;

			// Les ventes sans nom sont payées par quelqu'un qui n'en a aucune à son nom
			if($lines[$from][1] === self::C and $lines[$from][2] === 120.0 and $lines[$from][4]->empty() and $lines[$from][0] === '411') {
				$lines[$to][3] = NULL;
				$lines[$to][4] = $eThirdPartyPayer;
			} else if($position % 2 === 1) {
				$lines[$to] = [$lines[$to][0], $lines[$to][1], $lines[$to][2], NULL, $lines[$from][4]];
				$lines[$from][4] = new \thirdParty\ThirdParty();
			}

			return $lines;

		};

		mt_srand(7);

		for($draw = 1; $draw <= 25; $draw++) {

			$pieces = [];
			$receipts = [0.0, 0.0];
			$unpaid = [0.0, 0.0];

			foreach($customers as [$account, $eThirdParty, $named, $amounts, $settlementsPossible]) {

				$balances = [0.0, 0.0];

				for($sales = mt_rand(0, 4); $sales > 0; $sales--) {

					$amount = array_rand($amounts);
					$ht = $amounts[$amount];
					$day = mt_rand(30, 600);
					$dayAfter = $day + mt_rand(1, 120);

					// Le jour, la part de la vente, et si elle est reçue : un avoir ne l'est pas
					$settlements = match(mt_rand(...$settlementsPossible)) {
						0, 1, 2, 6 => [[$dayAfter, 1, TRUE]],
						3 => [],
						4 => [[$dayAfter, 1, FALSE]],
						5 => [[$dayAfter, 2, TRUE], [$dayAfter + 5, 2, TRUE]],
						7 => [[$day - 20, 1, TRUE]],
					};

					$pieces[] = [$day, 0, $place([[$account, self::D, (float)$amount, NULL, $eThirdParty], ['701', self::C, $ht], ['44571', self::C, round($amount - $ht, 2)]], count($pieces))];

					for($year = intdiv($day, 365); $year <= 1; $year++) {
						$balances[$year] += $ht;
					}

					foreach($settlements as [$daySettled, $parts, $isReceived]) {

						$receipts[intdiv($daySettled, 365)] += $isReceived ? $ht / $parts : 0.0;

						for($year = intdiv($daySettled, 365); $year <= 1; $year++) {
							$balances[$year] -= $ht / $parts;
						}

						$pieces[] = [$daySettled, 1, $place([
							...($isReceived ? [['512', self::D, $amount / $parts]] : [['701', self::D, $ht], ['44571', self::D, round($amount - $ht, 2)]]),
							[$account, self::C, (float)($amount / $parts), NULL, (mt_rand(1, 100) <= $named) ? $eThirdParty : new \thirdParty\ThirdParty()],
						], count($pieces))];

					}

				}

				foreach($balances as $year => $balance) {
					$unpaid[$year] += max($balance, 0.0);
				}

			}

			usort($pieces, fn(array $piece1, array $piece2) => [$piece1[0], $piece1[1]] <=> [$piece2[0], $piece2[1]]);

			$this->assertEntries(
				'suite '.$draw,
				array_map(fn(array $piece) => [intdiv($piece[0], 365), date('m-d', strtotime('2031-01-01 + '.($piece[0] % 365).' days')), $piece[2]], $pieces),
				array_map(fn(float $amount) => round($amount, 2), $receipts),
				array_filter(array_map(fn(float $amount) => round($amount, 2), $unpaid)),
			);

		}

		mt_srand();

	}

	/**
	 * Un règlement que rien ne nomme peut être celui de n'importe quel client du compte : il paie la vente nommée que son client
	 * ne paiera pas, celle de son montant d'abord, sinon tout ce qui reste dû au taux moyen. Seul le surplus est à vérifier.
	 */
	public function testUnnamedReceiptPaysANamedSale(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getSale = fn(float $amount, float $ht, \thirdParty\ThirdParty $eThirdPartySale) => [['411', self::D, $amount, NULL, $eThirdPartySale], ['701', self::C, $ht], ['44571', self::C, round($amount - $ht, 2)]];
		$getReceipt = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyReceived) => [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdPartyReceived]];

		// Sans attendre le règlement d'avril, celui de mars prendrait la vente de janvier, et son client paierait pour rien
		foreach(['411' => [NULL, $eThirdParty], '512' => [$eThirdParty, NULL]] as $account => [$eThirdPartyBank, $eThirdPartyLine]) {
			$this->assertEntries('payée en avril par son client, nommé au '.$account, [
				[0, '01-10', $getSale(120.0, 100.0, $eThirdParty)],
				[0, '01-20', $getSale(633.0, 600.0, $eThirdPartyOther)],
				[0, '03-10', $getReceipt(120.0, $eThirdPartyEmpty)],
				[0, '04-10', [['512', self::D, 120.0, NULL, $eThirdPartyBank ?? $eThirdPartyEmpty], ['411', self::C, 120.0, NULL, $eThirdPartyLine ?? $eThirdPartyEmpty]]],
			], [213.74, 0.0], [0 => 486.26, 1 => 486.26]);
		}

		$receipt = [1, '02-10', $getReceipt(120.0, $eThirdPartyEmpty)];
		$named = [NULL, $eThirdParty];

		foreach([
			'au client' => [['411', self::D, 240.0, ...$named], ['701', self::C, 200.0], ['44571', self::C, 40.0]],
			'à la vente' => [['411', self::D, 240.0], ['701', self::C, 200.0, ...$named], ['44571', self::C, 40.0]],
			'à la banque de la vente' => [['411', self::D, 240.0], ['512', self::D, 120.0, ...$named], ['701', self::C, 300.0], ['44571', self::C, 60.0]],
		] as $label => $sale) {

			$isPaid = (count($sale) === 4);

			$lines = $this->assertEntries('une seule vente due, d\'un autre montant, nommée '.$label, [
				[0, '03-01', $sale],
				$receipt,
			], [$isPaid ? 100.0 : 0.0, 100.0], [0 => 200.0, 1 => 100.0]);

			$this->assertEquals([CollectedIncomeLib::RATE_EXACT], array_values(array_unique(array_column($lines['added'], 'rate'))), 'nommée '.$label.' : un seul taux, rien n\'est estimé');

		}

		$lines = $this->assertEntries('deux clients à deux taux', [
			[0, '03-01', $getSale(240.0, 200.0, $eThirdParty)],
			[0, '03-02', $getSale(211.0, 200.0, $eThirdPartyOther)],
			$receipt,
		], [0.0, 106.43], [0 => 400.0, 1 => 293.57]);

		$this->assertEquals([CollectedIncomeLib::RATE_ESTIMATED], array_values(array_unique(array_column($lines['added'], 'rate'))), 'deux clients à deux taux : estimé');

		$this->assertEntries('deux clients au même taux, plus que leur dû', [
			[0, '03-01', $getSale(240.0, 200.0, $eThirdParty)],
			[0, '03-02', $getSale(60.0, 50.0, $eThirdPartyOther)],
			[1, '02-10', $getReceipt(330.0, $eThirdPartyEmpty)],
		], [0.0, 280.0], [0 => 250.0], toCheckCounted: 30.0);

		$this->assertEntries('un compte propre à un client', [
			[0, '03-01', [['411DUPONT', self::D, 120.0], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
			$receipt,
		], [0.0, 120.0], [0 => 100.0, 1 => 100.0], toCheckCounted: 120.0);

		// Un chèque rendu par la banque fait devoir de nouveau la vente, qu'un règlement sans nom peut payer
		$this->assertEntries('un chèque impayé, puis un règlement sans nom', [
			[0, '03-01', $getSale(120.0, 100.0, $eThirdParty)],
			[0, '03-10', $getReceipt(120.0, $eThirdParty)],
			[1, '01-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['512', self::C, 120.0]]],
			$receipt,
		], [100.0, 0.0]);

		$this->assertEntries('une créance passée d\'un compte propre au compte collectif', [
			[0, '03-01', [['411DUPONT', self::D, 120.0], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
			[0, '12-31', [['411', self::D, 120.0], ['411DUPONT', self::C, 120.0]]],
			$receipt,
		], [0.0, 100.0], [0 => 100.0]);

		// L'acompte facturé n'est dû qu'une fois : son client le paie, et le règlement sans nom paie l'autre vente
		$this->assertEntries('un acompte facturé, payé par son client', [
			[0, '03-01', [['411', self::D, 120.0, NULL, $eThirdParty], ['4191', self::C, 100.0, NULL, $eThirdParty], ['44588', self::C, 20.0]]],
			[0, '03-02', $getSale(240.0, 200.0, $eThirdPartyOther)],
			$receipt,
			[1, '03-10', $getReceipt(120.0, $eThirdParty)],
		], [0.0, 200.0], [0 => 300.0, 1 => 100.0]);

		// Le client ne doit rien et n'aura pas de vente de ce montant : son règlement est celui d'une vente sans nom
		$getPaid = fn(string $label, array $sales, array $receipts, array $unpaid) => $this->assertEntries('un client nommé, '.$label, [
			...$sales,
			[0, '04-01', $getReceipt(120.0, $eThirdParty)],
		], $receipts, $unpaid);

		$unnamedSales = [[0, '02-01', $getSale(120.0, 100.0, $eThirdPartyEmpty)], [0, '02-02', $getSale(633.0, 600.0, $eThirdPartyEmpty)]];

		$getPaid('sans vente', $unnamedSales, [100.0, 0.0], [0 => 600.0, 1 => 600.0]);
		$getPaid('deux ventes sans nom au même hors taxes', [...$unnamedSales, [0, '02-03', $getSale(120.0, 100.0, $eThirdPartyEmpty)]], [100.0, 0.0], [0 => 700.0, 1 => 700.0]);
		$getPaid('sa vente vient après', [...$unnamedSales, [1, '02-01', $getSale(120.0, 113.74, $eThirdParty)]], [113.74, 0.0], [0 => 700.0, 1 => 700.0]);
		$getPaid('il doit déjà une vente', [...$unnamedSales, [0, '02-04', $getSale(240.0, 227.48, $eThirdParty)]], [113.74, 0.0], [0 => 813.74, 1 => 813.74]);

	}

	/**
	 * Le client, la vente et la trésorerie désignent un client. Le nom que porte un autre compte est celui de l'associé, du
	 * fournisseur ou de l'intermédiaire : le règlement est celui d'un client inconnu, qui paie la vente due.
	 */
	/**
	 * Un règlement sans nom prend la seule vente de son montant qui reste à payer, parmi d'autres dues à un autre taux. Chaque suite
	 * change ce qui reste dû ce jour-là : ce que le client a payé, repayé, rendu, ou doit pour une vente écrite plus tard.
	 */
	public function testUnnamedReceiptAmongOtherSales(): void {

		$eThirdPartyA = $this->createThirdParty();
		$eThirdPartyB = $this->createThirdParty();
		$eThirdPartyC = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getSale = fn(float $amount, float $ht, \thirdParty\ThirdParty $eThirdPartySale) => [['411', self::D, $amount, NULL, $eThirdPartySale], ['701', self::C, $ht], ['44571', self::C, round($amount - $ht, 2)]];
		$getReceipt = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyReceived) => [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdPartyReceived]];
		$getRefund = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyPaid) => [['411', self::D, $amount, NULL, $eThirdPartyPaid], ['512', self::C, $amount]];

		foreach([
			'son client a déjà payé la première' => [[
				[0, '01-10', $getSale(120.0, 100.0, $eThirdPartyA)], [0, '02-10', $getReceipt(120.0, $eThirdPartyA)],
				[0, '03-01', $getSale(240.0, 200.0, $eThirdPartyA)], [0, '03-02', $getSale(120.0, 113.74, $eThirdPartyB)],
				[0, '04-10', $getReceipt(120.0, $eThirdPartyEmpty)],
			], [213.74, 0.0], [0 => 200.0, 1 => 200.0]],
			'un autre règlement sans nom a pris la première' => [[
				[0, '01-10', $getSale(120.0, 100.0, $eThirdPartyA)], [0, '01-11', $getSale(120.0, 100.0, $eThirdPartyA)], [0, '02-10', $getReceipt(120.0, $eThirdPartyEmpty)],
				[0, '03-01', $getSale(120.0, 113.74, $eThirdPartyB)], [0, '03-02', $getSale(240.0, 200.0, $eThirdPartyC)],
				[0, '04-10', $getReceipt(120.0, $eThirdPartyEmpty)], [0, '06-10', $getReceipt(120.0, $eThirdPartyA)],
			], [313.74, 0.0], [0 => 200.0, 1 => 200.0]],
			'la vente de son montant est écrite après' => [[
				[0, '01-10', $getSale(240.0, 227.49, $eThirdPartyB)], [0, '02-10', $getReceipt(120.0, $eThirdPartyEmpty)], [0, '03-10', $getSale(120.0, 100.0, $eThirdPartyA)],
			], [109.16, 0.0], [0 => 218.33, 1 => 218.33]],
			'son client en a payé une autre, de ce montant' => [[
				[0, '01-10', $getSale(240.0, 227.49, $eThirdPartyA)], [0, '01-11', $getSale(633.0, 527.5, $eThirdPartyB)], [0, '02-10', $getSale(120.0, 100.0, $eThirdPartyA)],
				[0, '03-01', $getReceipt(120.0, $eThirdPartyA)], [0, '04-10', $getReceipt(240.0, $eThirdPartyEmpty)],
			], [327.49, 0.0], [0 => 527.5, 1 => 527.5]],
			'son client a repayé un chèque impayé' => [[
				[0, '01-10', $getSale(120.0, 100.0, $eThirdPartyA)], [0, '01-11', $getSale(633.0, 527.5, $eThirdPartyB)],
				[0, '02-01', $getReceipt(120.0, $eThirdPartyA)], [0, '02-10', $getRefund(120.0, $eThirdPartyA)], [0, '02-20', $getSale(240.0, 227.49, $eThirdPartyA)],
				[0, '03-01', $getReceipt(120.0, $eThirdPartyA)], [0, '04-10', $getReceipt(240.0, $eThirdPartyEmpty)],
			], [327.49, 0.0], [0 => 527.5, 1 => 527.5]],
			'la banque a rendu un avoir à son client' => [[
				[0, '01-10', $getSale(120.0, 100.0, $eThirdPartyA)], [0, '01-11', $getSale(633.0, 527.5, $eThirdPartyB)], [0, '02-01', $getReceipt(120.0, $eThirdPartyA)],
				[0, '02-10', [['701', self::D, 100.0], ['44571', self::D, 20.0], ['411', self::C, 120.0, NULL, $eThirdPartyA]]], [0, '02-12', $getRefund(120.0, $eThirdPartyA)],
				[0, '02-20', $getSale(240.0, 227.49, $eThirdPartyA)], [0, '04-10', $getReceipt(240.0, $eThirdPartyEmpty)],
			], [227.49, 0.0], [0 => 527.5, 1 => 527.5]],
			'une vente du même hors taxes, l\'année d\'avant' => [[
				[0, '01-10', $getSale(120.0, 100.0, $eThirdPartyA)], [0, '01-11', $getSale(240.0, 227.49, $eThirdPartyC)],
				[1, '01-10', $getSale(120.0, 100.0, $eThirdPartyB)], [1, '02-10', $getReceipt(120.0, $eThirdPartyEmpty)],
			], [0.0, 100.0], [0 => 327.49, 1 => 327.49]],
			'la perte a soldé la seconde vente de son client' => [[
				[0, '02-10', $getSale(180.0, 170.62, $eThirdPartyA)], [0, '04-10', $getSale(120.0, 100.0, $eThirdPartyA)], [0, '05-10', [['654', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdPartyA]]],
				[0, '06-10', $getSale(180.0, 150.0, $eThirdPartyB)], [1, '02-10', $getReceipt(180.0, $eThirdPartyEmpty)],
			], [0.0, 160.31], [0 => 320.62, 1 => 160.31]],
			'un chèque impayé après un premier règlement sans nom' => [[
				[0, '01-10', $getSale(240.0, 227.49, $eThirdPartyB)], [0, '01-11', $getSale(120.0, 100.0, $eThirdPartyA)],
				[0, '02-01', $getReceipt(120.0, $eThirdPartyA)], [0, '02-10', $getReceipt(60.0, $eThirdPartyEmpty)], [0, '03-01', $getRefund(120.0, $eThirdPartyA)], [0, '04-10', $getReceipt(200.0, $eThirdPartyEmpty)],
			], [237.28, 0.0], [0 => 90.21, 1 => 90.21]],
		] as $label => [$entries, $receipts, $unpaid]) {
			$this->assertEntries($label, $entries, $receipts, $unpaid);
		}

		$this->assertEntries('la banque a payé l\'achat fait à son client', [
			[0, '01-10', $getSale(120.0, 100.0, $eThirdPartyA)], [0, '01-11', $getSale(633.0, 600.0, $eThirdPartyB)],
			[0, '01-20', [['607', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdPartyA]]], [0, '02-01', $getRefund(120.0, $eThirdPartyA)],
			[0, '04-10', $getReceipt(120.0, $eThirdPartyEmpty)],
		], [100.0, 0.0], [0 => 600.0, 1 => 600.0], 120.0, 120.0);

		$this->assertEntries('un avoir sans nom, sa vente payée en deux fois', [
			[0, '02-10', $getSale(120.0, 100.0, $eThirdPartyA)], [0, '02-20', $getReceipt(60.0, $eThirdPartyA)], [0, '02-25', $getReceipt(60.0, $eThirdPartyA)],
			[0, '04-10', [['701', self::D, 100.0], ['44571', self::D, 20.0], ['411', self::C, 120.0]]],
			[0, '05-10', $getSale(240.0, 227.49, $eThirdPartyB)], [1, '02-10', $getReceipt(60.0, $eThirdPartyB)],
		], [100.0, 56.87], [0 => 227.49, 1 => 170.62], toCheckPaid: 120.0);

		$this->assertEntries('une régularisation sans nom du montant de la vente', [
			[0, '01-10', $getSale(120.0, 100.0, $eThirdPartyA)], [0, '01-11', $getSale(240.0, 227.49, $eThirdPartyB)],
			[0, '03-01', [['471', self::D, 120.0], ['411', self::C, 120.0]]],
		], [0.0, 0.0], [0 => 227.49, 1 => 227.49], 120.0);

	}

	public function testNameThatIsNotACustomer(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyCustomer = $this->createThirdParty();
		$sale = [0, '02-01', [['411', self::D, 633.0, NULL, $eThirdPartyCustomer], ['701', self::C, 600.0], ['44571', self::C, 33.0]]];

		foreach([
			'l\'associé qui l\'a reçu' => [['455', self::D, 105.5, NULL, $eThirdParty]],
			'l\'exploitant qui l\'a reçu' => [['108', self::D, 105.5, NULL, $eThirdParty]],
			'une commission' => [['512', self::D, 100.0], ['6222', self::D, 5.5, NULL, $eThirdParty]],
		] as $label => $lines) {
			$this->assertEntries('nommé seulement par '.$label, [
				$sale,
				[0, '04-01', [...$lines, ['411', self::C, 105.5]]],
			], [100.0, 0.0], [0 => 500.0, 1 => 500.0]);
		}

		$this->assertEntries('nommé par la banque', [
			$sale,
			[0, '04-01', [['512', self::D, 105.5, NULL, $eThirdParty], ['411', self::C, 105.5]]],
		], [105.5, 0.0], [0 => 600.0, 1 => 600.0], toCheckCounted: 105.5);

		$this->assertEntries('nommé par la caisse', [
			$sale,
			[0, '04-01', [['531', self::D, 105.5, NULL, $eThirdParty], ['411', self::C, 105.5]]],
		], [105.5, 0.0], [0 => 600.0, 1 => 600.0], toCheckCounted: 105.5);

		// La TVA suit la ligne qu'elle accompagne : seule, elle ne nomme personne
		$this->assertEntries('nommé par la seule TVA', [
			$sale,
			[0, '04-01', [['512', self::D, 105.5], ['44574', self::D, 5.5, NULL, $eThirdParty], ['44571', self::C, 5.5, NULL, $eThirdParty], ['411', self::C, 105.5]]],
		], [100.0, 0.0], [0 => 500.0, 1 => 500.0]);

		// L'associé qui achète aussi est un client
		$this->assertEntries('l\'associé a une vente', [
			$sale,
			[0, '02-10', [['411', self::D, 105.5, NULL, $eThirdParty], ['701', self::C, 87.92], ['44571', self::C, 17.58]]],
			[0, '04-01', [['455', self::D, 105.5, NULL, $eThirdParty], ['411', self::C, 105.5]]],
		], [87.92, 0.0], [0 => 600.0, 1 => 600.0]);

		$this->assertEntries('l\'associé a une vente, que nomme sa seule ligne du 70', [
			$sale,
			[0, '02-10', [['411', self::D, 211.0], ['701', self::C, 175.83, NULL, $eThirdParty], ['44571', self::C, 35.17]]],
			[0, '04-01', [['455', self::D, 105.5, NULL, $eThirdParty], ['411', self::C, 105.5]]],
		], [87.92, 0.0], [0 => 687.91, 1 => 687.91]);

		// Une ligne du 411 le nomme aussi : c'est un payeur
		$this->assertEntries('l\'associé que nomme aussi une ligne de client', [
			$sale,
			[0, '03-01', [['512', self::D, 50.0], ['411', self::C, 50.0, NULL, $eThirdParty]]],
			[0, '04-01', [['455', self::D, 105.5, NULL, $eThirdParty], ['411', self::C, 105.5]]],
		], [155.5, 0.0], [0 => 600.0, 1 => 600.0], toCheckCounted: 155.5);

		$this->assertEntries('nommé par la banque et par la TVA', [
			$sale,
			[0, '04-01', [['512', self::D, 105.5, NULL, $eThirdParty], ['44574', self::D, 5.5, NULL, $eThirdParty], ['44571', self::C, 5.5, NULL, $eThirdParty], ['411', self::C, 105.5]]],
		], [100.0, 0.0], [0 => 600.0, 1 => 600.0]);

		// L'avoir d'un payeur ne défait pas la vente d'un autre client : il est à vérifier
		$this->assertEntries('nommé par un avoir', [
			[0, '02-01', [['411', self::D, 120.0, NULL, $eThirdPartyCustomer], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
			[0, '04-01', [['701', self::D, 100.0, NULL, $eThirdParty], ['44571', self::D, 20.0], ['411', self::C, 120.0]]],
		], [0.0, 0.0], [0 => 100.0, 1 => 100.0], toCheckPaid: 120.0);

	}

	/**
	 * Des suites tirées au hasard, toujours les mêmes, où des règlements ne nomment personne. À la fin de chaque année, ce qui est dû
	 * moins ce qui n'a rien soldé est le solde du compte. À la fin, chacun a payé en trop ce qui dépasse ses ventes, et les règlements
	 * sans nom ce qui dépasse le reste. Ce surplus mis à part, les recettes et le dû redonnent les ventes, et à un seul taux les
	 * recettes de l'année sont ce qui a été reçu.
	 *
	 * Les ventes sans nom ont leurs montants à elles, et sont payées par quelqu'un que seule la banque nomme. Les suites restent au
	 * journal : le trou qui suit chacune fait oublier ses créances et ses crédits.
	 */
	public function testUnnamedReceiptsDrawnAtRandom(): void {

		$eThirdPartyPayer = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();
		$customers = [[$eThirdPartyEmpty, 70], [$this->createThirdParty(), 60], [$this->createThirdParty(), 60], [$this->createThirdParty(), 60]];

		mt_srand(9);

		for($draw = 1; $draw <= 30; $draw++) {

			$isOneRate = (mt_rand(0, 1) === 1);
			$rates = [mt_rand(0, 1) ? 1.055 : 1.2];
			$rates[] = $isOneRate ? $rates[0] : 2.255 - $rates[0];

			$pieces = [];
			$sold = 0.0;
			$received = [0.0, 0.0];
			$unnamed = 0.0;
			$unpaid = 0.0;
			$surplus = 0.0;

			foreach($customers as $position => [$eThirdParty, $unit]) {

				$rate = $rates[$position % 2];
				$balance = 0.0;

				for($sales = mt_rand(0, 3); $sales > 0; $sales--) {

					$amount = (float)($unit * mt_rand(1, 3));
					$ht = round($amount / $rate, 2);
					$day = mt_rand(30, 500);
					$dayAfter = $day + mt_rand(1, 200);

					$pieces[] = [$day, $amount, [['411', self::D, $amount, NULL, $eThirdParty], ['701', self::C, $ht], ['44571', self::C, round($amount - $ht, 2)]]];
					$sold += $ht;
					$balance += $amount;

					$settlements = match(mt_rand(0, 5)) {
						0, 1 => [[$dayAfter, $amount]],
						2 => [],
						3 => [[$dayAfter, $amount / 2], [$dayAfter + 20, $amount / 2]],
						4 => [[$dayAfter, $amount + 25.0]],
						5 => [[$day - 20, $amount]],
					};

					$isUnnamed = (mt_rand(0, 1) === 1);

					foreach($settlements as [$daySettled, $settled]) {

						$isPayer = ($isUnnamed === FALSE and $eThirdParty->empty());

						$pieces[] = [$daySettled, -$settled, [
							['512', self::D, $settled, NULL, $isPayer ? $eThirdPartyPayer : $eThirdPartyEmpty],
							['411', self::C, $settled, NULL, $isUnnamed ? $eThirdPartyEmpty : $eThirdParty],
						]];

						$received[intdiv($daySettled, 365)] += $settled / $rate;

						if($isUnnamed) {
							$unnamed += $settled;
						} else {
							$balance -= $settled;
						}

					}

				}

				$unpaid += max($balance, 0.0);
				$surplus += max(-$balance, 0.0);

			}

			$surplus += max($unnamed - $unpaid, 0.0);

			usort($pieces, fn(array $piece1, array $piece2) => [$piece1[0], -$piece1[1]] <=> [$piece2[0], -$piece2[1]]);

			$financialYears = $this->createFinancialYears(TRUE);
			$balances = [0.0, 0.0];

			foreach($pieces as [$day, $amount, $lines]) {

				$position = intdiv($day, 365);
				$this->write($financialYears[$position], ($this->year + $position).'-'.date('m-d', strtotime('2031-01-01 + '.($day % 365).' days')), $lines);

				for($year = $position; $year <= 1; $year++) {
					$balances[$year] += $amount;
				}

			}

			$lines = $this->getLines(...$financialYears);
			$receipts = $this->getReceipts('suite '.$draw, $lines, ...$financialYears);

			foreach($financialYears as $position => $eFinancialYear) {

				['receivables' => $receivables, 'credits' => $credits] = CollectedIncomeLib::getBalances($eFinancialYear);
				$owed = array_column($receivables, 'amount');

				$this->assertEquals(round($balances[$position], 2), round(array_sum($owed) - array_sum($credits), 2), 'suite '.$draw.', année '.($position + 1).' : le dû moins les crédits est le solde du compte');

			}

			$this->assertEquals([round($surplus, 2), round($surplus, 2)], [round(array_sum($credits), 2), $this->sumAmounts($lines['toCheckCounted'])], 'suite '.$draw.' : le surplus, et lui seul, est à vérifier');

			$due = $this->getUnpaid($lines)[1] ?? 0.0;
			$this->assertTrue(abs(array_sum($receipts) + $due - $sold - $surplus) < 0.1, 'suite '.$draw.' : les recettes et le dû redonnent les ventes');

			if($isOneRate and $surplus === 0.0) {
				$this->assertTrue(abs($receipts[0] - $received[0]) < 0.1 and abs($receipts[1] - $received[1]) < 0.1, 'suite '.$draw.' : à un seul taux, les recettes sont ce qui a été reçu');
				$this->assertEquals([], array_filter($lines['added'], fn(array $line) => $line['rate'] !== CollectedIncomeLib::RATE_EXACT), 'suite '.$draw.' : à un seul taux, rien n\'est estimé');
			}

		}

		mt_srand();

	}

	/**
	 * L'avoir annule la vente de son montant, au même hors taxes et au même compte, que quelque chose le nomme ou non : 670 à 20 % en
	 * septembre, que son client n'a pas payée. Ses 310 d'avril paient donc sa vente de mai, 258,33, et les 310 sans nom de juin la vente
	 * sans nom, 293,84 à 5,5 %.
	 */
	public function testCreditNoteCancelsTheSaleOfItsAmount(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getSale = fn(float $amount, float $ht, \thirdParty\ThirdParty $eThirdPartySale) => [['411', self::D, $amount, NULL, $eThirdPartySale], ['701', self::C, $ht], ['44571', self::C, round($amount - $ht, 2)]];
		$getReceipt = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyReceived) => [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdPartyReceived]];
		$getCreditNote = fn(float $amount, float $ht, \thirdParty\ThirdParty $eThirdPartyNote, string $account = '701') => [[$account, self::D, $ht], ['44571', self::D, round($amount - $ht, 2)], ['411', self::C, $amount, NULL, $eThirdPartyNote]];
		$getRefund = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyRefunded) => [['411', self::D, $amount, NULL, $eThirdPartyRefunded], ['512', self::C, $amount]];

		foreach(['sans nom' => $eThirdPartyEmpty, 'nommé' => $eThirdParty] as $label => $eThirdPartyNote) {

			$this->assertEntries('avoir '.$label, [
				[0, '06-25', $getSale(310.0, 293.84, $eThirdPartyEmpty)],
				[0, '09-03', $getSale(670.0, 558.33, $eThirdParty)],
				[1, '04-10', $getReceipt(310.0, $eThirdParty)],
				[1, '05-07', $getSale(310.0, 258.33, $eThirdParty)],
				[1, '05-17', $getCreditNote(670.0, 558.33, $eThirdPartyNote)],
				[1, '06-30', $getReceipt(310.0, $eThirdPartyEmpty)],
			], [0.0, 552.17], [0 => 852.17]);

		}

		$sale = [0, '01-10', $getSale(120.0, 100.0, $eThirdParty)];
		$saleOther = [0, '01-20', $getSale(211.0, 200.0, $eThirdPartyOther)];

		$this->assertEntries('une partie de la vente', [$sale, [0, '02-10', $getCreditNote(60.0, 50.0, $eThirdPartyEmpty)], [0, '03-10', $getReceipt(60.0, $eThirdParty)]], [50.0, 0.0], [], toCheckPaid: 60.0);

		foreach(['à un autre taux' => [113.74, '701'], 'à un autre compte' => [100.0, '709']] as $label => [$ht, $account]) {
			$this->assertEntries('le même montant '.$label, [$sale, [0, '02-10', $getCreditNote(120.0, $ht, $eThirdPartyEmpty, $account)]], [0.0, 0.0], [], toCheckPaid: 120.0);
		}

		$this->assertEntries('écrit avant la vente', [[0, '01-05', $getCreditNote(120.0, 100.0, $eThirdPartyEmpty)], $sale], [0.0, 0.0], [], toCheckPaid: 120.0);

		$this->assertEntries('deux avoirs pour une vente', [
			$sale, $saleOther,
			[0, '02-10', $getCreditNote(120.0, 100.0, $eThirdPartyEmpty)],
			[0, '02-20', $getCreditNote(120.0, 100.0, $eThirdPartyEmpty)],
		], [0.0, 0.0], [0 => 100.0, 1 => 100.0], toCheckPaid: 120.0);

		// Payée pour son montant, la vente ne s'annule plus : l'avoir n'éteint pas celle d'un autre et attend la banque
		$paid = [$sale, $saleOther, [0, '02-10', $getReceipt(120.0, $eThirdParty)], [0, '03-10', $getCreditNote(120.0, 100.0, $eThirdPartyEmpty)]];

		$this->assertEntries('vente payée', $paid, [100.0, 0.0], [0 => 200.0, 1 => 200.0], toCheckPaid: 120.0);
		$this->assertEntries('vente payée, puis rendue', [...$paid, [1, '02-10', $getRefund(120.0, $eThirdPartyEmpty)]], [100.0, -100.0], [0 => 200.0, 1 => 200.0]);

		// Le règlement sans nom de mars a payé la vente que l'avoir nommé et la banque rendent
		$this->assertEntries('vente payée sans nom, puis rendue', [
			$sale, $saleOther,
			[0, '02-10', $getReceipt(120.0, $eThirdPartyEmpty)],
			[0, '03-10', $getCreditNote(120.0, 100.0, $eThirdParty)],
			[1, '02-10', $getRefund(120.0, $eThirdParty)],
		], [100.0, -100.0], [0 => 200.0, 1 => 200.0]);

	}

	/**
	 * Un client doit 140 à 20 %, 350 sans taxe et 160 à 20 %. L'avoir de 140 annule la première, son règlement de 350 paie la deuxième, et
	 * ses 160 la dernière, 133,33 : pris sur la plus ancienne, le règlement laissait à l'avoir une vente d'un autre taux, et 23,33 de
	 * recettes n'étaient dans aucune année. Un avoir qu'aucune vente ne dit reste à vérifier quand il en éteint une d'un autre taux.
	 */
	public function testCreditNoteOfACustomerWithTwoRates(): void {

		$eThirdParty = $this->createThirdParty();

		$getSale = fn(float $amount, float $vat) => [['411', self::D, $amount, NULL, $eThirdParty], ['701', self::C, round($amount - $vat, 2)], ...(($vat > 0.0) ? [['44571', self::C, $vat]] : [])];
		$getReceipt = fn(float $amount) => [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdParty]];
		$getCreditNote = fn(float $amount, float $vat) => [['701', self::D, round($amount - $vat, 2)], ['44571', self::D, $vat], ['411', self::C, $amount, NULL, $eThirdParty]];

		$this->assertEntries('trois ventes à deux taux', [
			[0, '03-31', $getSale(140.0, 23.33)],
			[0, '08-19', $getSale(350.0, 0.0)],
			[0, '08-22', $getSale(160.0, 26.67)],
			[0, '08-25', $getReceipt(350.0)],
			[0, '10-03', $getCreditNote(140.0, 23.33)],
			[1, '02-15', $getReceipt(160.0)],
		], [350.0, 133.33], [0 => 133.33]);

		$this->assertEntries('la plus ancienne reste due', [
			[0, '03-31', $getSale(350.0, 0.0)],
			[0, '08-22', $getSale(160.0, 26.67)],
			[0, '10-03', $getCreditNote(160.0, 26.67)],
			[1, '02-15', $getReceipt(160.0)],
		], [0.0, 160.0], [0 => 350.0, 1 => 190.0]);

		$this->assertEntries('aucune vente de son hors taxes', [
			[0, '03-31', $getSale(120.0, 6.26)],
			[0, '04-10', $getCreditNote(120.0, 20.0)],
		], [0.0, 0.0], [], toCheckPaid: 120.0);

		// Redevenue due, la première est la plus ancienne : l'avoir de la seconde l'éteint, et le règlement compte au taux de l'autre
		$this->assertEntries('la première est redevenue due après un impayé', [
			[0, '03-31', $getSale(120.0, 20.0)],
			[0, '04-10', $getReceipt(120.0)],
			[0, '04-20', [['411', self::D, 120.0, NULL, $eThirdParty], ['512', self::C, 120.0]]],
			[0, '09-10', $getSale(120.0, 6.26)],
			[0, '12-10', $getCreditNote(120.0, 6.26)],
			[1, '03-10', $getReceipt(60.0)],
		], [0.0, 56.87], [0 => 113.74, 1 => 56.87], toCheckPaid: 120.0);

		// L'avoir ne prend pas la vente que les règlements du client paient
		$this->assertEntries('payée à moitié, avoir et remboursement', [
			[0, '03-31', $getSale(120.0, 20.0)],
			[0, '04-10', $getReceipt(60.0)],
			[1, '02-01', $getCreditNote(120.0, 20.0)],
			[1, '02-10', [['411', self::D, 60.0, NULL, $eThirdParty], ['512', self::C, 60.0]]],
		], [50.0, -50.0], [0 => 50.0]);

	}

	/**
	 * L'acompte facturé que la banque rend sans qu'il ait été payé est à vérifier, nommé ou non, même quand un règlement sans nom a payé
	 * une part du compte. Payé pour son montant, il se retire. Soldé par un règlement d'un autre montant parce qu'il était le plus
	 * ancien, il ne se retire pas tant que son client doit autre chose.
	 */
	public function testUnpaidDepositGivenBack(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getDeposit = fn(float $ht, \thirdParty\ThirdParty $eThirdPartyDeposit) => [['411', self::D, $ht * 1.2, NULL, $eThirdPartyDeposit], ['4191', self::C, $ht, NULL, $eThirdPartyDeposit], ['44588', self::C, $ht * 0.2]];
		$getGivenBack = fn(float $ht, \thirdParty\ThirdParty $eThirdPartyDeposit) => [['4191', self::D, $ht, NULL, $eThirdPartyDeposit], ['44571', self::D, $ht * 0.2], ['512', self::C, $ht * 1.2]];
		$getSale = fn(float $amount, float $ht, \thirdParty\ThirdParty $eThirdPartySale) => [['411', self::D, $amount, NULL, $eThirdPartySale], ['701', self::C, $ht], ['44571', self::C, round($amount - $ht, 2)]];
		$getReceipt = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyReceived) => [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdPartyReceived]];

		foreach(['nommé' => $eThirdParty, 'sans nom' => $eThirdPartyEmpty] as $label => $eThirdPartyDeposit) {

			// 60 × 700 / 753, au taux moyen de ce que doit le compte
			$this->assertEntries('jamais payé, '.$label, [
				[0, '09-01', $getSale(633.0, 600.0, $eThirdPartyOther)],
				[0, '10-01', $getDeposit(100.0, $eThirdPartyDeposit)],
				[0, '11-01', $getReceipt(60.0, $eThirdPartyEmpty)],
				[1, '02-10', $getGivenBack(100.0, $eThirdPartyDeposit)],
			], [55.78, 0.0], [0 => 644.22, 1 => 644.22], toCheckPaid: 100.0);

		}

		$this->assertEntries('payé pour son montant', [
			[0, '09-01', $getSale(240.0, 200.0, $eThirdParty)],
			[0, '09-10', $getReceipt(240.0, $eThirdParty)],
			[0, '10-01', $getDeposit(100.0, $eThirdParty)],
			[0, '10-10', $getReceipt(120.0, $eThirdParty)],
			[0, '11-01', $getSale(360.0, 300.0, $eThirdParty)],
			[1, '02-10', $getGivenBack(100.0, $eThirdParty)],
		], [300.0, -100.0], [0 => 300.0, 1 => 300.0]);

		$this->assertEntries('celui d\'un autre montant est payé', [
			[0, '09-01', $getDeposit(150.0, $eThirdParty)],
			[0, '09-10', $getReceipt(180.0, $eThirdParty)],
			[0, '10-01', $getDeposit(100.0, $eThirdParty)],
			[1, '02-10', $getGivenBack(100.0, $eThirdParty)],
		], [150.0, 0.0], [0 => 100.0, 1 => 100.0], toCheckPaid: 100.0);

		$this->assertEntries('le plus ancien, et le règlement est celui d\'une vente', [
			[0, '09-01', $getDeposit(100.0, $eThirdParty)],
			[0, '10-01', $getSale(240.0, 200.0, $eThirdParty)],
			[0, '10-10', $getReceipt(240.0, $eThirdParty)],
			[1, '02-10', $getGivenBack(100.0, $eThirdParty)],
		], [200.0, 0.0], [0 => 100.0, 1 => 100.0], toCheckPaid: 100.0);

		$this->assertEntries('le règlement n\'a le montant ni de l\'un ni de l\'autre', [
			[0, '09-01', $getDeposit(100.0, $eThirdParty)],
			[0, '10-01', $getSale(240.0, 200.0, $eThirdParty)],
			[0, '10-10', $getReceipt(200.0, $eThirdParty)],
			[1, '02-10', $getGivenBack(100.0, $eThirdParty)],
		], [166.67, 0.0], [0 => 133.33, 1 => 133.33], toCheckPaid: 100.0);

	}

	/**
	 * Un remboursement que rien ne nomme : il rend l'avoir de son montant, à son taux, à défaut le règlement de son montant. Sinon la
	 * somme se retire des derniers règlements du compte, et le taux est estimé quand ils en ont plusieurs.
	 */
	public function testUnnamedRefund(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getSale = fn(float $amount, float $ht, \thirdParty\ThirdParty $eThirdPartySale) => [['411', self::D, $amount, NULL, $eThirdPartySale], ['701', self::C, $ht], ['44571', self::C, round($amount - $ht, 2)]];
		$getReceipt = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyReceived) => [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdPartyReceived]];
		$getNote = fn(float $amount, float $ht, \thirdParty\ThirdParty $eThirdPartyNote) => [['701', self::D, $ht], ['44571', self::D, round($amount - $ht, 2)], ['411', self::C, $amount, NULL, $eThirdPartyNote]];
		$getRefund = fn(float $amount) => [['411', self::D, $amount], ['512', self::C, $amount]];

		$paid = [[0, '01-10', $getSale(120.0, 100.0, $eThirdParty)], [0, '01-20', $getReceipt(120.0, $eThirdParty)]];
		$paidOther = [[0, '01-12', $getSale(211.0, 200.0, $eThirdPartyOther)], [0, '02-20', $getReceipt(211.0, $eThirdPartyOther)]];
		$paidSame = [[0, '01-12', $getSale(120.0, 113.74, $eThirdPartyOther)], [0, '01-25', $getReceipt(120.0, $eThirdPartyOther)]];
		$note = [0, '02-10', $getNote(120.0, 100.0, $eThirdParty)];

		$scenes = [
			'l\'avoir d\'un client nommé' => [[...$paid, ...$paidOther, $note, [1, '02-10', $getRefund(120.0)]], [300.0, -100.0], [], [0.0, 0.0]],
			'deux avoirs équivalents' => [[...$paid, [0, '01-12', $getSale(120.0, 100.0, $eThirdPartyOther)], [0, '01-25', $getReceipt(120.0, $eThirdPartyOther)], $note, [0, '02-12', $getNote(120.0, 100.0, $eThirdPartyOther)], [1, '02-10', $getRefund(120.0)]], [200.0, -100.0], [], [0.0, 0.0]],
			'deux avoirs à deux taux' => [[...$paid, ...$paidSame, $note, [0, '02-12', $getNote(120.0, 113.74, $eThirdPartyOther)], [1, '02-10', $getRefund(120.0)]], [213.74, -100.0], [], [0.0, -100.0]],
			'un seul avoir pour deux remboursements' => [[...$paid, ...$paidOther, $note, [1, '02-10', $getRefund(120.0)], [1, '03-10', $getRefund(120.0)]], [300.0, -200.0], [1 => 100.0], [0.0, 0.0]],
			'l\'avoir est déjà rendu à son client' => [[...$paid, ...$paidSame, $note, [0, '03-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['512', self::C, 120.0]]], [0, '04-10', $getNote(120.0, 113.74, $eThirdPartyEmpty)], [1, '02-10', $getRefund(120.0)]], [113.74, -113.74], [], [0.0, 0.0]],
			'le second remboursement ne reprend pas l\'avoir que le premier a rendu' => [[
				...$paidSame, $paid[0], [1, '01-20', $getReceipt(120.0, $eThirdPartyEmpty)], [1, '02-10', $getNote(120.0, 113.74, $eThirdPartyOther)], [1, '03-10', $getRefund(120.0)], [1, '04-10', $getRefund(120.0)],
			], [113.74, -113.74], [0 => 100.0, 1 => 100.0], [0.0, -100.0]],
			'l\'avoir est écrit après le remboursement' => [[
				...$paid, [0, '12-30', $getRefund(120.0)], [1, '06-10', $getSale(120.0, 113.74, $eThirdParty)], [1, '09-10', $getNote(120.0, 113.74, $eThirdParty)],
			], [0.0, 0.0], [0 => 100.0, 1 => 100.0], [0.0, 0.0]],
			'aucun avoir, le règlement de son montant' => [[...$paid, ...$paidOther, [1, '02-10', $getRefund(120.0)]], [300.0, -100.0], [1 => 100.0], [0.0, 0.0]],
			'la vente de l\'avoir est encore due' => [[$paid[0], ...$paidOther, $note, [1, '02-10', $getRefund(120.0)]], [200.0, -113.74], [1 => 113.74], [0.0, 0.0]],
			'aucun avoir, deux taux' => [[...$paid, ...$paidOther, [1, '02-10', $getRefund(60.0)]], [300.0, -56.87], [1 => 56.87], [0.0, -56.87]],
			'aucun avoir, un seul taux' => [[...$paid, [0, '01-12', $getSale(240.0, 200.0, $eThirdPartyOther)], [0, '02-20', $getReceipt(240.0, $eThirdPartyOther)], [1, '02-10', $getRefund(60.0)]], [300.0, -50.0], [1 => 50.0], [0.0, 0.0]],
			'tout ce que le compte a reçu' => [[...$paid, ...$paidOther, [1, '02-10', $getRefund(331.0)]], [300.0, -300.0], [1 => 300.0], [0.0, 0.0]],
			// L'avoir et son remboursement ne changent rien à ce que le client doit entre leurs deux dates : 211 paient toujours la vente de mai
			'l\'avoir et son remboursement entre deux ventes' => [[
				[0, '10-22', $getSale(820.0, 683.33, $eThirdParty)], [0, '11-21', $getReceipt(410.0, $eThirdPartyEmpty)], [1, '05-25', $getSale(211.0, 200.0, $eThirdParty)], [1, '07-13', $getSale(480.0, 400.0, $eThirdParty)],
				[1, '09-20', $getReceipt(480.0, $eThirdParty)], [1, '09-30', $getNote(480.0, 400.0, $eThirdParty)], [1, '10-10', $getRefund(480.0)], [1, '10-12', $getReceipt(211.0, $eThirdParty)],
			], [341.67, 200.0], [0 => 341.66, 1 => 341.66], [0.0, 0.0]],
		];

		foreach($scenes as $label => [$entries, $receipts, $unpaid, $estimated]) {
			$this->assertEquals($estimated, $this->getEstimated($this->assertEntries($label, $entries, $receipts, $unpaid)), $label.' : estimé');
		}

		$this->assertEntries('plus que le compte n\'a reçu', [...$paid, ...$paidOther, [1, '02-10', $getRefund(400.0)]], [300.0, -300.0], [1 => 300.0], toCheckPaid: 69.0);

	}

	/**
	 * Un acompte facturé, le règlement sans nom de son montant, puis la banque qui rend l'acompte. Le règlement pouvait payer une autre
	 * vente due ce jour-là : rien ne dit que l'acompte ait été payé, et rien ne se retire.
	 */
	public function testDepositGivenBackAfterAnUnnamedReceipt(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getReceipt = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyReceived) => [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdPartyReceived]];

		$deposit = [0, '01-15', [['411', self::D, 120.0, NULL, $eThirdParty], ['4191', self::C, 100.0, NULL, $eThirdParty], ['44588', self::C, 20.0]]];
		$sale = [['411', self::D, 211.0, NULL, $eThirdPartyOther], ['701', self::C, 200.0], ['44571', self::C, 11.0]];
		$receipt = [0, '02-01', $getReceipt(120.0, $eThirdPartyEmpty)];
		$givenBack = [1, '02-10', [['4191', self::D, 100.0, NULL, $eThirdParty], ['44571', self::D, 20.0], ['512', self::C, 120.0]]];

		$this->assertEntries('une autre vente est due', [[0, '01-12', $sale], $deposit, $receipt, $givenBack], [100.0, 0.0], [0 => 200.0, 1 => 200.0], toCheckPaid: 100.0);
		$this->assertEntries('l\'acompte seul est dû', [$deposit, $receipt, $givenBack], [100.0, -100.0]);
		$this->assertEntries('l\'autre vente est écrite ensuite', [$deposit, $receipt, [0, '03-01', $sale], $givenBack], [100.0, -100.0], [0 => 200.0, 1 => 200.0]);
		$this->assertEntries('son client paie ensuite l\'autre vente', [[0, '01-12', $sale], $deposit, $receipt, [0, '02-20', $getReceipt(211.0, $eThirdPartyOther)], $givenBack], [300.0, -100.0]);
		$this->assertEntries('le règlement est nommé', [[0, '01-12', $sale], $deposit, [0, '02-01', $getReceipt(120.0, $eThirdParty)], $givenBack], [100.0, -100.0], [0 => 200.0, 1 => 200.0]);

	}

	/**
	 * L'avoir et la perte au nom d'un client éteignent la vente sans nom de leur montant. Un avoir qui n'en trouve pas est à vérifier.
	 */
	public function testNamedCreditOfAnUnnamedSale(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getSale = fn(float $ht, \thirdParty\ThirdParty $eThirdPartySale) => [['411', self::D, 120.0, NULL, $eThirdPartySale], ['701', self::C, $ht], ['44571', self::C, round(120.0 - $ht, 2)]];
		$getReceipt = fn(\thirdParty\ThirdParty $eThirdPartyReceived) => [['512', self::D, 120.0], ['411', self::C, 120.0, NULL, $eThirdPartyReceived]];
		$getCredit = fn(string $account, float $ht, \thirdParty\ThirdParty $eThirdPartyCredit) => [[$account, self::D, $ht], ['44571', self::D, round(120.0 - $ht, 2)], ['411', self::C, 120.0, NULL, $eThirdPartyCredit]];

		$sale = [0, '03-01', $getSale(100.0, $eThirdPartyEmpty)];
		$note = [0, '04-01', $getCredit('701', 100.0, $eThirdParty)];
		$paidUnnamed = [0, '03-15', $getReceipt($eThirdPartyEmpty)];
		$ownPaid = [[0, '01-10', $getSale(100.0, $eThirdParty)], [0, '01-20', $getReceipt($eThirdParty)]];

		$this->assertEntries('l\'avoir', [$sale, $note], [0.0, 0.0]);
		$this->assertEntries('la perte', [$sale, [0, '04-01', $getCredit('654', 100.0, $eThirdParty)]], [0.0, 0.0]);
		$this->assertEntries('l\'avoir sans nom', [$sale, [0, '04-01', $getCredit('701', 100.0, $eThirdPartyEmpty)]], [0.0, 0.0]);
		$this->assertEntries('le règlement', [$sale, [0, '04-01', $getReceipt($eThirdParty)]], [100.0, 0.0]);

		$this->assertEntries('l\'avoir est à un autre taux', [$sale, [0, '04-01', $getCredit('701', 113.74, $eThirdParty)]], [0.0, 0.0], [0 => 100.0, 1 => 100.0], toCheckPaid: 120.0);
		$this->assertEntries('la vente est déjà payée sans nom', [$sale, $paidUnnamed, $note], [100.0, 0.0], toCheckPaid: 120.0);
		$this->assertEntries('une des deux ventes est payée sans nom', [$sale, [0, '03-02', $getSale(100.0, $eThirdPartyEmpty)], $paidUnnamed, $note], [100.0, 0.0]);

		// Il doit une autre vente : le montant exact dit laquelle est annulée
		$owed = [0, '01-10', [['411', self::D, 211.0, NULL, $eThirdParty], ['701', self::C, 200.0], ['44571', self::C, 11.0]]];
		$owedLess = [0, '01-10', [['411', self::D, 105.5, NULL, $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 5.5]]];

		foreach(['701' => 'l\'avoir', '654' => 'la perte'] as $account => $name) {
			$this->assertEntries($name.' d\'un client qui doit une vente plus petite', [$owedLess, $sale, [0, '04-01', $getCredit((string)$account, 100.0, $eThirdParty)]], [0.0, 0.0], [0 => 100.0, 1 => 100.0]);
		}

		// D'une vente plus grosse, la perte est peut-être une part. L'avoir n'en est pas une : il n'a pas son taux
		$this->assertEntries('l\'avoir d\'un client qui doit une vente plus grosse', [$owed, $sale, $note], [0.0, 0.0], [0 => 200.0, 1 => 200.0]);
		$this->assertEntries('la perte d\'un client qui doit une vente plus grosse', [$owed, $sale, [0, '04-01', $getCredit('654', 100.0, $eThirdParty)]], [0.0, 0.0], [0 => 186.26, 1 => 186.26], toCheckPaid: 120.0);

		// L'avoir est celui de sa propre vente, qu'il a payée : la vente sans nom reste due
		$this->assertEntries('son client a payé sa vente', [...$ownPaid, $sale, $note], [100.0, 0.0], [0 => 100.0, 1 => 100.0]);

	}

	/**
	 * Une écriture au compte d'un client : `sale`, `receipt`, `note` pour un avoir, `loss` pour une perte, `refund` pour ce que la banque
	 * rend, `deposit` pour un acompte facturé et `returned` pour le même que la banque rend. Le hors taxes ne sert pas à la banque.
	 */
	private function getEntry(int $position, string $day, string $kind, \thirdParty\ThirdParty $eThirdParty, float $amount, float $ht = 0.0, string $customer = '411', ?string $document = NULL): array {

		$vat = round($amount - $ht, 2);

		return [$position, $day, array_values(array_filter(match($kind) {
			'sale' => [[$customer, self::D, $amount, $document, $eThirdParty], ['701', self::C, $ht], ['44571', self::C, $vat]],
			'receipt' => [['512', self::D, $amount], [$customer, self::C, $amount, $document, $eThirdParty]],
			'note' => [['701', self::D, $ht], ['44571', self::D, $vat], [$customer, self::C, $amount, $document, $eThirdParty]],
			'loss' => [['654', self::D, $ht], ['44571', self::D, $vat], [$customer, self::C, $amount, $document, $eThirdParty]],
			'refund' => [[$customer, self::D, $amount, $document, $eThirdParty], ['512', self::C, $amount]],
			'deposit' => [[$customer, self::D, $amount, $document, $eThirdParty], ['4191', self::C, $ht, NULL, $eThirdParty], ['44588', self::C, $vat]],
			'returned' => [['4191', self::D, $ht, NULL, $eThirdParty], ['44571', self::D, $vat], ['512', self::C, $amount]],
		}, fn(array $line) => $line[2] > 0.0))];

	}

	/** @param array $scenes Par libellé : les pièces, les recettes et le dû de chaque année, ce que la banque a payé à vérifier, et la part estimée */
	private function assertScenes(array $scenes): void {

		foreach($scenes as $label => [$entries, $receipts, $unpaid, $toCheckPaid, $estimated]) {
			$this->assertEquals($estimated, $this->getEstimated($this->assertEntries($label, $entries, $receipts, $unpaid, toCheckPaid: $toCheckPaid)), $label.' : estimé');
		}

	}

	/**
	 * La banque rend une partie d'un avoir de 120 à 5,5 %, ou deux avoirs ensemble, et le client a payé une vente du même montant à 20 % :
	 * c'est l'avoir qu'elle rend, et le taux est estimé. Sans avoir, ou s'il ne suffit pas, elle rend le règlement de son montant.
	 */
	public function testPartialRefundOfACreditNote(): void {

		$eThirdParty = $this->createThirdParty();
		$scenes = [];

		foreach(['collectif' => '411', 'propre' => '411DUPONT'] as $name => $customer) {

			$get = fn(int $position, string $day, string $kind, float $amount, float $ht = 0.0) => $this->getEntry($position, $day, $kind, $eThirdParty, $amount, $ht, $customer);

			$paid = [$get(0, '01-10', 'sale', 120.0, 113.74), $get(0, '01-20', 'receipt', 120.0), $get(0, '02-10', 'sale', 60.0, 50.0), $get(0, '02-20', 'receipt', 60.0)];
			$note = $get(0, '03-01', 'note', 120.0, 113.74);
			$refund = $get(0, '04-01', 'refund', 60.0);

			$scenes += [
				$name.', la moitié de l\'avoir' => [[...$paid, $note, $refund], [106.87, 0.0], [], 0.0, [-56.87, 0.0]],
				$name.', l\'autre moitié l\'année suivante' => [[...$paid, $note, $refund, $get(1, '04-01', 'refund', 60.0)], [106.87, -56.87], [], 0.0, [-56.87, -56.87]],
				$name.', deux avoirs ensemble' => [[
					$get(0, '01-10', 'sale', 240.0, 227.49), $get(0, '01-20', 'receipt', 240.0), $get(0, '02-10', 'sale', 120.0, 100.0), $get(0, '02-20', 'receipt', 120.0),
					$get(0, '03-01', 'note', 60.0, 56.87), $get(0, '03-02', 'note', 60.0, 56.87), $get(0, '04-01', 'refund', 120.0),
				], [213.75, 0.0], [], 0.0, [-113.74, 0.0]],
				$name.', aucun avoir' => [[...$paid, $refund], [113.74, 0.0], [0 => 50.0, 1 => 50.0], 0.0, [0.0, 0.0]],
				// La banque rend plus tard l'un des deux avoirs en entier : les 120 ne sont donc pas les deux ensemble, mais le règlement de 120
				$name.', un avoir rendu ensuite pour son montant' => [[
					$get(0, '01-10', 'sale', 120.0, 100.0), $get(0, '01-20', 'receipt', 120.0),
					$get(0, '02-10', 'sale', 60.0, 56.87), $get(0, '02-20', 'receipt', 60.0), $get(0, '03-10', 'sale', 60.0, 56.87), $get(0, '03-20', 'receipt', 60.0),
					$get(0, '04-01', 'note', 60.0, 56.87), $get(0, '04-02', 'note', 60.0, 56.87), $get(1, '02-01', 'refund', 120.0), $get(1, '03-01', 'refund', 60.0),
				], [213.74, -156.87], [1 => 43.13], 60.0, [0.0, 0.0]],
			];

		}

		$this->assertScenes($scenes);

		// Un débit au 4111 n'est pas le remboursement d'un règlement du 411
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$this->assertEntries('un autre compte', [
			$this->getEntry(0, '01-10', 'sale', $eThirdParty, 120.0, 100.0), $this->getEntry(0, '01-20', 'receipt', $eThirdParty, 120.0),
			$this->getEntry(0, '02-01', 'refund', $eThirdPartyEmpty, 120.0, customer: '4111'),
		], [100.0, 0.0], toCheckPaid: 120.0);

	}

	/**
	 * Un règlement sans nom de 120 a payé la plus ancienne des ventes nommées de ce montant, quel que soit le client que le compte nomme en
	 * premier. Le règlement nommé qui suit paie donc la vente de son client, et la vente sans nom reste due.
	 */
	public function testUnnamedReceiptPaysTheOldestSale(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getScene = fn(\thirdParty\ThirdParty $eThirdPartyFirst, int $position) => [
			$this->getEntry(0, '01-01', 'sale', $eThirdPartyFirst, 211.0, 200.0), $this->getEntry(0, '01-02', 'receipt', $eThirdPartyFirst, 211.0),
			$this->getEntry(0, '02-01', 'sale', $eThirdPartyOther, 120.0, 100.0), $this->getEntry(0, '03-01', 'sale', $eThirdParty, 120.0, 100.0),
			$this->getEntry(0, '04-01', 'receipt', $eThirdPartyEmpty, 120.0),
			$this->getEntry($position, '05-01', 'sale', $eThirdPartyEmpty, 120.0, 113.74), $this->getEntry($position, '06-01', 'receipt', $eThirdParty, 120.0),
		];

		$this->assertScenes([
			'son client est nommé en premier' => [$getScene($eThirdParty, 0), [400.0, 0.0], [0 => 113.74, 1 => 113.74], 0.0, [0.0, 0.0]],
			'l\'autre client est nommé en premier' => [$getScene($eThirdPartyOther, 0), [400.0, 0.0], [0 => 113.74, 1 => 113.74], 0.0, [0.0, 0.0]],
			'sur deux années' => [$getScene($eThirdParty, 1), [300.0, 100.0], [0 => 100.0, 1 => 113.74], 0.0, [0.0, 0.0]],
			// La vente sans nom déjà écrite passe avant celle d'un client, même plus ancienne
			'une vente sans nom est due' => [[
				$this->getEntry(0, '02-01', 'sale', $eThirdParty, 120.0, 113.74), $this->getEntry(0, '03-01', 'sale', $eThirdPartyEmpty, 120.0, 100.0),
				$this->getEntry(0, '04-01', 'receipt', $eThirdPartyEmpty, 120.0), $this->getEntry(1, '05-01', 'receipt', $eThirdParty, 120.0),
			], [100.0, 113.74], [0 => 113.74], 0.0, [0.0, 0.0]],
		]);

		// Une même écriture vend au client en janvier et en mars : la vente de l'autre client, en février, est la plus ancienne qui reste
		$financialYears = $this->createFinancialYears(TRUE);

		foreach([
			[0, '01-10', [['411', self::D, 240.0, NULL, $eThirdParty], ['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 300.0], ['44571', self::C, 60.0]]],
			$this->getEntry(0, '01-20', 'receipt', $eThirdParty, 240.0), $this->getEntry(0, '02-10', 'sale', $eThirdPartyOther, 120.0, 100.0), $this->getEntry(0, '04-01', 'receipt', $eThirdPartyEmpty, 120.0),
			$this->getEntry(1, '05-01', 'sale', $eThirdPartyEmpty, 120.0, 113.74), $this->getEntry(1, '06-01', 'receipt', $eThirdParty, 120.0),
		] as $index => [$position, $day, $lines]) {

			$hash = $this->write($financialYears[$position], ($this->year + $position).'-'.$day, $lines);

			if($index === 0) {
				Operation::model()
					->whereHash($hash)
					->whereAmount(120.0)
					->update(['date' => $this->year.'-03-10']);
			}

		}

		$this->assertEquals([0 => 100.0, 1 => 113.74], $this->getUnpaid($this->assertReceipts([300.0, 100.0], 'une écriture à deux dates', ...$financialYears)), 'une écriture à deux dates : ce qui reste dû');

	}

	/**
	 * Un client a payé 240, et son avoir de 120 en rend la moitié : la vente sans nom de 120 reste due. Tant que rien n'est rendu,
	 * l'avoir est à vérifier.
	 */
	public function testCreditNoteOfAPartOfASale(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$sale = $this->getEntry(0, '01-10', 'sale', $eThirdPartyEmpty, 120.0, 100.0);
		$note = $this->getEntry(0, '03-01', 'note', $eThirdParty, 120.0, 100.0);
		$refund = $this->getEntry(1, '02-01', 'refund', $eThirdParty, 120.0);
		$paid = [$sale, $this->getEntry(0, '02-01', 'sale', $eThirdParty, 240.0, 200.0), $this->getEntry(0, '02-20', 'receipt', $eThirdParty, 240.0), $note];
		$paidUnnamed = [$sale, $this->getEntry(0, '01-20', 'receipt', $eThirdParty, 120.0), $this->getEntry(0, '02-01', 'sale', $eThirdPartyEmpty, 120.0, 100.0), $note];
		$owed = [$sale, $this->getEntry(0, '02-01', 'sale', $eThirdParty, 240.0, 200.0)];

		$this->assertScenes([
			'rien n\'est rendu' => [$paid, [200.0, 0.0], [0 => 100.0, 1 => 100.0], 120.0, [0.0, 0.0]],
			'la moitié est rendue' => [[...$paid, $refund], [200.0, -100.0], [0 => 100.0, 1 => 100.0], 0.0, [0.0, 0.0]],
			'un autre paie la vente sans nom avant' => [[...$paid, $this->getEntry(1, '01-15', 'receipt', $eThirdPartyOther, 120.0), $refund], [200.0, 0.0], [0 => 100.0], 0.0, [0.0, 0.0]],
			'l\'avoir est à un autre taux que la vente du client' => [[$sale, $this->getEntry(0, '02-01', 'sale', $eThirdParty, 211.0, 200.0), $this->getEntry(0, '02-20', 'receipt', $eThirdParty, 211.0), $note], [200.0, 0.0], [], 0.0, [0.0, 0.0]],
			'il a payé une vente sans nom' => [$paidUnnamed, [100.0, 0.0], [0 => 100.0, 1 => 100.0], 120.0, [0.0, 0.0]],
			'il a payé une vente sans nom, et l\'avoir est rendu' => [[...$paidUnnamed, $refund], [100.0, -100.0], [0 => 100.0, 1 => 100.0], 0.0, [0.0, 0.0]],
			'une perte, et le client doit encore 240' => [[...$owed, $this->getEntry(0, '03-01', 'loss', $eThirdParty, 120.0, 100.0)], [0.0, 0.0], [0 => 200.0, 1 => 200.0], 120.0, [0.0, 0.0]],
			'une perte, et le client a payé 240' => [[...$owed, $this->getEntry(0, '02-20', 'receipt', $eThirdParty, 240.0), $this->getEntry(0, '03-01', 'loss', $eThirdParty, 120.0, 100.0)], [200.0, 0.0], [], 0.0, [0.0, 0.0]],
		]);

	}

	/**
	 * Le règlement sans nom de 120 a pu payer l'acompte ou une autre vente due, y compris celle dont le chèque est revenu impayé : l'acompte
	 * rendu est à vérifier. Un acompte passé en perte n'a pas été payé non plus.
	 */
	public function testDepositGivenBackAfterABouncedCheque(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$bounced = fn(float $amount, float $ht) => [
			$this->getEntry(0, '01-10', 'sale', $eThirdPartyOther, $amount, $ht), $this->getEntry(0, '01-20', 'receipt', $eThirdPartyOther, $amount), $this->getEntry(0, '02-01', 'refund', $eThirdPartyOther, $amount),
		];
		$deposit = $this->getEntry(0, '02-10', 'deposit', $eThirdParty, 120.0, 100.0);
		$receipt = $this->getEntry(0, '03-01', 'receipt', $eThirdPartyEmpty, 120.0);
		$returned = $this->getEntry(1, '02-10', 'returned', $eThirdParty, 120.0, 100.0);

		$this->assertScenes([
			'une vente d\'un autre montant' => [[...$bounced(211.0, 200.0), $deposit, $receipt, $returned], [100.0, 0.0], [0 => 200.0, 1 => 200.0], 100.0, [0.0, 0.0]],
			'une vente du même montant' => [[...$bounced(120.0, 100.0), $deposit, $receipt, $returned], [100.0, 0.0], [0 => 100.0, 1 => 100.0], 100.0, [0.0, 0.0]],
			'l\'autre client ne doit plus rien' => [[...array_slice($bounced(211.0, 200.0), 0, 2), $deposit, $receipt, $returned], [300.0, -100.0], [], 0.0, [0.0, 0.0]],
			'l\'acompte passe en perte' => [[$deposit, $this->getEntry(0, '03-01', 'loss', $eThirdParty, 120.0, 100.0), $returned], [0.0, 0.0], [], 100.0, [0.0, 0.0]],
		]);

	}

	/**
	 * Un avoir qui attend réduit la vente suivante du client. À un autre taux qu'elle, il est à vérifier, même si la banque en rend ensuite
	 * une partie. Et le règlement du montant de la vente qu'il a annulée est estimé : il payait peut-être celle-là.
	 */
	public function testCreditNoteOfAnotherRate(): void {

		$eThirdParty = $this->createThirdParty();
		$get = fn(int $position, string $day, string $kind, float $amount, float $ht = 0.0, ?string $document = NULL) => $this->getEntry($position, $day, $kind, $eThirdParty, $amount, $ht, document: $document);

		$sales = [$get(0, '03-01', 'sale', 60.0, 50.0), $get(0, '04-01', 'sale', 60.0, 56.87)];
		$receipt = $get(1, '02-01', 'receipt', 60.0);
		$note = $get(1, '03-01', 'note', 60.0, 56.87);

		$this->assertScenes([
			'60 sur une vente à un autre taux, et 60 rendus' => [[
				$get(0, '01-10', 'sale', 120.0, 100.0), $get(0, '01-20', 'receipt', 120.0), $get(0, '02-10', 'sale', 60.0, 56.87), $get(0, '03-01', 'note', 120.0, 100.0), $get(1, '02-01', 'refund', 60.0),
			], [100.0, -43.13], [], 60.0, [0.0, 0.0]],
			'l\'avoir annule l\'une des deux ventes' => [[...$sales, $receipt, $note], [0.0, 50.0], [0 => 106.87], 0.0, [0.0, 50.0]],
			'le client n\'a rien payé avant l\'avoir' => [[...$sales, $note, $get(1, '04-01', 'receipt', 60.0)], [0.0, 50.0], [0 => 106.87], 0.0, [0.0, 0.0]],
			// Deux ventes de 120 à 20 %, l'une payée, l'autre à moitié : l'avoir annule peut-être la première, et il est à vérifier
			'une vente semblable est déjà payée' => [[
				$get(0, '01-10', 'sale', 120.0, 100.0), $get(0, '01-20', 'receipt', 120.0), $get(0, '02-10', 'sale', 120.0, 100.0), $get(0, '02-20', 'sale', 120.0, 113.74),
				$get(0, '03-01', 'receipt', 60.0), $get(0, '03-10', 'note', 120.0, 100.0),
			], [156.87, 0.0], [0 => 56.87, 1 => 56.87], 120.0, [0.0, 0.0]],
			'la pièce dit la vente que l\'avoir annule' => [[$sales[0], $get(0, '04-01', 'sale', 60.0, 56.87, 'F2'), $receipt, $get(1, '03-01', 'note', 60.0, 56.87, 'F2')], [0.0, 50.0], [0 => 106.87], 0.0, [0.0, 0.0]],
		]);

	}

	/**
	 * Un avoir et le débit de son montant, alors qu'aucun règlement n'a son taux et qu'une vente de son montant reste due : le débit est
	 * peut-être un chèque revenu impayé, et l'avoir est à vérifier. Rien à vérifier quand la vente de l'avoir a été payée.
	 */
	public function testCreditNoteThatNothingCollected(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$paid = [$this->getEntry(0, '01-10', 'sale', $eThirdParty, 120.0, 100.0), $this->getEntry(0, '01-20', 'receipt', $eThirdParty, 120.0)];
		$sale = $this->getEntry(0, '02-01', 'sale', $eThirdPartyEmpty, 120.0, 120.0);
		$note = $this->getEntry(0, '03-01', 'note', $eThirdPartyEmpty, 120.0, 120.0);
		$refund = $this->getEntry(0, '04-01', 'refund', $eThirdPartyEmpty, 120.0);

		$this->assertEntries('aucun règlement à ce taux', [...$paid, $sale, $note, $refund], [-20.0, 0.0], [0 => 120.0, 1 => 120.0], toCheckPaid: 120.0);
		$this->assertEntries('la vente a été payée', [...$paid, $sale, $this->getEntry(0, '02-10', 'receipt', $eThirdPartyEmpty, 120.0), $note, $refund], [100.0, 0.0]);

	}

	/**
	 * Une perte ne compte jamais en recette. Entre deux ventes de son montant à deux taux, elle prend la plus ancienne, et le règlement de
	 * l'autre est estimé, sauf quand sa pièce dit laquelle. Sans vente à éteindre, elle est à vérifier.
	 */
	public function testLossAndItsSale(): void {

		$eThirdParty = $this->createThirdParty();
		$get = fn(int $position, string $day, string $kind, float $amount, float $ht = 0.0, ?string $document = NULL) => $this->getEntry($position, $day, $kind, $eThirdParty, $amount, $ht, document: $document);

		$sales = [$get(0, '01-10', 'sale', 120.0, 100.0, 'F1'), $get(0, '01-11', 'sale', 120.0, 113.74, 'F2')];
		$receipt = $get(1, '03-01', 'receipt', 120.0);

		$this->assertScenes([
			'deux ventes à deux taux' => [[...$sales, $get(0, '02-01', 'loss', 120.0, 113.74), $receipt], [0.0, 113.74], [0 => 113.74], 0.0, [0.0, 113.74]],
			'sa pièce dit la vente' => [[...$sales, $get(0, '02-01', 'loss', 120.0, 113.74, 'F2'), $receipt], [0.0, 100.0], [0 => 100.0], 0.0, [0.0, 0.0]],
			'la vente est déjà payée' => [[$sales[0], $get(0, '01-20', 'receipt', 120.0), $get(1, '02-01', 'loss', 120.0, 100.0)], [100.0, 0.0], [], 120.0, [0.0, 0.0]],
			'plus que ce que le client doit' => [[$sales[0], $get(1, '02-01', 'loss', 150.0, 125.0)], [0.0, 0.0], [0 => 100.0], 30.0, [0.0, 0.0]],
		]);

		// La vente d'avant le premier exercice n'est qu'à l'ouverture : la perte l'éteint, et rien n'est à vérifier
		$financialYears = $this->createFinancialYears(TRUE);

		$this->write($financialYears[0], $this->year.'-01-01', [['411', self::D, 120.0, NULL, $eThirdParty], ['101', self::C, 120.0]], JournalSetting::HASH_LETTER_RETAINED, isOpening: TRUE);
		$this->write($financialYears[0], $this->year.'-02-01', $get(0, '02-01', 'loss', 120.0, 100.0)[2]);

		$lines = $this->assertReceipts([0.0, 0.0], 'la vente est à l\'ouverture', ...$financialYears);

		$this->assertEquals([[], []], [$this->getUnpaid($lines), $lines['toCheckPaid']], 'la vente est à l\'ouverture : ni dû, ni à vérifier');

	}

	/**
	 * Une perte de 60 entre deux ventes de 120 à deux taux réduit la plus ancienne, sans que rien ne dise laquelle elle vise : le règlement
	 * de 120 qui suit est estimé. De même quand la perte solde d'abord une plus petite vente, ou quand il reste autant à payer sur deux
	 * ventes de montants différents. Il ne l'est pas si les ventes ont le même taux, si la pièce de la perte dit la sienne, ou si aucune
	 * autre vente n'a son montant.
	 */
	public function testPartialLossAndItsSale(): void {

		$eThirdParty = $this->createThirdParty();
		$scenes = [];

		foreach(['collectif' => '411', 'propre' => '411DUPONT'] as $name => $customer) {

			$get = fn(int $position, string $day, string $kind, float $amount, float $ht = 0.0, ?string $document = NULL) => $this->getEntry($position, $day, $kind, $eThirdParty, $amount, $ht, $customer, $document);

			$sales = [$get(0, '01-10', 'sale', 120.0, 113.74), $get(0, '02-10', 'sale', 120.0, 100.0)];
			$receipt = $get(1, '03-01', 'receipt', 120.0);

			$scenes += [
				$name.', la moitié d\'une vente' => [[...$sales, $get(0, '03-01', 'loss', 60.0, 56.87), $receipt], [0.0, 100.0], [0 => 156.87, 1 => 56.87], 0.0, [0.0, 100.0]],
				$name.', perte écrite sans TVA' => [[...$sales, $get(0, '03-01', 'loss', 60.0, 60.0), $receipt], [0.0, 100.0], [0 => 156.87, 1 => 56.87], 0.0, [0.0, 100.0]],
				$name.', une vente sans TVA' => [[
					$get(0, '01-10', 'sale', 1200.0, 1200.0), $get(0, '02-10', 'sale', 1200.0, 1000.0), $get(0, '03-01', 'loss', 600.0, 500.0), $get(1, '03-01', 'receipt', 1200.0),
				], [0.0, 1000.0], [0 => 1600.0, 1 => 600.0], 0.0, [0.0, 1000.0]],
				$name.', une vente entière' => [[...$sales, $get(0, '03-01', 'loss', 120.0, 113.74), $receipt], [0.0, 100.0], [0 => 100.0], 0.0, [0.0, 100.0]],
				$name.', un seul taux' => [[
					$get(0, '01-10', 'sale', 120.0, 100.0), $sales[1], $get(0, '03-01', 'loss', 60.0, 50.0), $receipt,
				], [0.0, 100.0], [0 => 150.0, 1 => 50.0], 0.0, [0.0, 0.0]],
				$name.', sa pièce dit la vente' => [[
					$get(0, '01-10', 'sale', 120.0, 113.74, 'F1'), $sales[1], $get(0, '03-01', 'loss', 60.0, 56.87, 'F1'), $receipt,
				], [0.0, 100.0], [0 => 156.87, 1 => 56.87], 0.0, [0.0, 0.0]],
				$name.', une petite vente avant les deux' => [[
					$get(0, '01-10', 'sale', 60.0, 50.0), $get(0, '01-20', 'sale', 120.0, 113.74), $sales[1], $get(0, '03-01', 'loss', 90.0, 85.31), $receipt,
				], [0.0, 100.0], [0 => 185.3, 1 => 85.3], 0.0, [0.0, 100.0]],
				$name.', le même reste sur deux montants' => [[
					$get(0, '01-10', 'sale', 240.0, 227.49, 'F1'), $get(0, '01-15', 'receipt', 120.0, document: 'F1'),
					$get(0, '02-10', 'sale', 180.0, 150.0, 'F2'), $get(0, '02-15', 'receipt', 60.0, document: 'F2'), $get(0, '03-01', 'loss', 120.0, 113.74), $receipt,
				], [163.75, 100.0], [0 => 100.0], 0.0, [0.0, 100.0]],
				$name.', une vente d\'un autre montant' => [[
					$sales[0], $get(0, '02-10', 'sale', 240.0, 200.0), $get(0, '03-01', 'loss', 60.0, 56.87), $get(1, '03-01', 'receipt', 240.0),
				], [0.0, 200.0], [0 => 256.87, 1 => 56.87], 0.0, [0.0, 0.0]],
			];

		}

		$this->assertScenes($scenes);

	}

	/** Le client verse 180 pour une vente de 120 à 20 % : les 60 de trop paient une part de sa vente suivante. À un autre taux, cette part est estimée. */
	public function testOverpaidSaleBeforeAnotherRate(): void {

		$eThirdParty = $this->createThirdParty();
		$paid = [$this->getEntry(0, '01-10', 'sale', $eThirdParty, 120.0, 100.0), $this->getEntry(0, '02-01', 'receipt', $eThirdParty, 180.0)];

		$this->assertScenes([
			'la suivante à un autre taux' => [[...$paid, $this->getEntry(1, '01-10', 'sale', $eThirdParty, 120.0, 113.74)], [156.87, 0.0], [1 => 56.87], 0.0, [56.87, 0.0]],
			'la suivante au même taux' => [[...$paid, $this->getEntry(1, '01-10', 'sale', $eThirdParty, 120.0, 100.0)], [150.0, 0.0], [1 => 50.0], 0.0, [0.0, 0.0]],
		]);

	}

	/**
	 * Un avoir sans nom prend le reste d'une vente entamée alors qu'aucun client ne doit plus rien : la lecture va au bout, et la vente payée
	 * compte une fois. Limite : le règlement sans nom passe à la vente de l'année d'après, et la première dit 160 encore dus au lieu de 60.
	 */
	public function testUnnamedCreditNoteWhenNothingIsOwed(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();
		$financialYears = $this->createFinancialYears(TRUE);

		foreach([
			$this->getEntry(0, '04-08', 'sale', $eThirdParty, 120.0, 100.0),
			$this->getEntry(0, '05-14', 'sale', $eThirdParty, 120.0, 120.0, document: 'F1'),
			$this->getEntry(0, '06-30', 'loss', $eThirdParty, 60.0, 60.0, document: 'F1'),
			$this->getEntry(0, '10-02', 'receipt', $eThirdPartyEmpty, 120.0),
			$this->getEntry(1, '03-10', 'note', $eThirdPartyEmpty, 60.0, 60.0, document: 'F1'),
			$this->getEntry(1, '04-15', 'note', $eThirdParty, 120.0, 100.0),
			$this->getEntry(1, '07-01', 'sale', $eThirdParty, 120.0, 100.0),
		] as [$position, $day, $lines]) {
			$this->write($financialYears[$position], ($this->year + $position).'-'.$day, $lines);
		}

		$this->assertEquals([0 => 160.0], $this->getUnpaid($this->assertReceipts([100.0, 0.0], 'plus rien n\'est dû', ...$financialYears)), 'plus rien n\'est dû : ce qui reste dû');

	}

	/**
	 * Une vente nommée payée sans nom, puis une vente sans nom payée au nom du même client : chaque règlement solde la vente de son
	 * montant, et le premier n'attend pas celle de l'année d'après.
	 */
	public function testUnnamedReceiptBeforeAnUnnamedSale(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getSale = fn(float $amount, float $ht, \thirdParty\ThirdParty $eThirdPartySale) => [['411', self::D, $amount, NULL, $eThirdPartySale], ['701', self::C, $ht], ['44571', self::C, round($amount - $ht, 2)]];
		$getReceipt = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyReceived) => [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdPartyReceived]];

		$sale = [0, '03-01', $getSale(300.0, 250.0, $eThirdParty)];
		$receipt = [0, '03-10', $getReceipt(300.0, $eThirdPartyEmpty)];
		$receiptAfter = [1, '03-01', $getReceipt(120.0, $eThirdParty)];

		$this->assertEntries('la vente suivante est sans nom', [$sale, $receipt, [1, '02-01', $getSale(120.0, 113.74, $eThirdPartyEmpty)], $receiptAfter], [250.0, 113.74]);
		$this->assertEntries('la vente suivante est nommée', [$sale, $receipt, [1, '02-01', $getSale(120.0, 113.74, $eThirdParty)], $receiptAfter], [250.0, 113.74]);
		$this->assertEntries('le premier règlement est nommé', [$sale, [0, '03-10', $getReceipt(300.0, $eThirdParty)], [1, '02-01', $getSale(120.0, 113.74, $eThirdPartyEmpty)], $receiptAfter], [250.0, 113.74]);
		$this->assertEntries('la première année seule', [$sale, $receipt], [250.0, 0.0]);
		$this->assertEntries('deux fois le même montant', [$sale, $receipt, [1, '02-01', $getSale(300.0, 284.36, $eThirdPartyEmpty)], [1, '03-01', $getReceipt(300.0, $eThirdParty)]], [250.0, 284.36]);

		// Le chèque du client revient impayé, il le repaie sans nom : il ne doit plus rien
		$this->assertEntries('le premier règlement est rendu et repayé', [
			$sale, [0, '03-10', $getReceipt(300.0, $eThirdParty)], [0, '03-20', [['411', self::D, 300.0, NULL, $eThirdParty], ['512', self::C, 300.0]]], [0, '04-01', $getReceipt(300.0, $eThirdPartyEmpty)],
			[1, '02-01', $getSale(120.0, 113.74, $eThirdPartyEmpty)], $receiptAfter,
		], [250.0, 113.74]);

		// Rien n'a payé la première vente : le règlement au nom du client est à elle, qui reste due du reste
		$this->assertEntries('la première vente est impayée', [$sale, [1, '02-01', $getSale(120.0, 113.74, $eThirdPartyEmpty)], $receiptAfter], [0.0, 100.0], [0 => 250.0, 1 => 263.74]);

	}

	/**
	 * La banque a rendu 60 à un client qui doit une vente de 60 : l'avoir de ce montant annule la vente, et non ce que la banque a rendu. Le
	 * règlement qui suit n'a plus de vente, et il est à vérifier au lieu de compter au taux de celle que l'avoir a annulée.
	 */
	public function testCreditNoteAfterAGivenBackReceipt(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$this->assertEntries('avoir de la vente due', [
			$this->getEntry(0, '04-23', 'sale', $eThirdPartyEmpty, 60.0, 60.0), $this->getEntry(0, '09-07', 'receipt', $eThirdPartyEmpty, 60.0),
			$this->getEntry(0, '11-23', 'sale', $eThirdParty, 60.0, 56.87), $this->getEntry(1, '04-12', 'refund', $eThirdParty, 60.0),
			$this->getEntry(1, '08-23', 'note', $eThirdParty, 60.0, 56.87), $this->getEntry(1, '10-31', 'receipt', $eThirdParty, 60.0),
		], [60.0, 0.0], [0 => 56.87], 60.0, 60.0);

	}

	/**
	 * Un chèque revenu impayé, nommé ou non, retire le règlement de son montant, même s'il n'est pas le dernier. Sans règlement de ce
	 * montant, le dernier est retiré, et le taux est estimé quand il y en a plusieurs.
	 */
	public function testUnpaidChequeTakesItsOwnReceipt(): void {

		$eThirdParty = $this->createThirdParty();

		foreach(['compte collectif' => '411', 'compte propre' => '411DUPONT'] as $name => $customer) {

			$getSale = fn(float $amount, float $ht) => [[$customer, self::D, $amount, NULL, $eThirdParty], ['701', self::C, $ht], ['44571', self::C, round($amount - $ht, 2)]];
			$getReceipt = fn(float $amount) => [['512', self::D, $amount], [$customer, self::C, $amount, NULL, $eThirdParty]];
			$getRefund = fn(float $amount) => [[$customer, self::D, $amount, NULL, $eThirdParty], ['512', self::C, $amount]];

			$sales = [[0, '01-10', $getSale(120.0, 100.0)], [0, '01-11', $getSale(211.0, 200.0)]];
			$receipt = [0, '04-01', $getReceipt(120.0)];
			$receiptOther = [0, '05-01', $getReceipt(211.0)];
			$salesSame = [[0, '01-10', $getSale(120.0, 100.0)], [0, '01-11', $getSale(120.0, 113.74)]];

			foreach([
				'le premier des deux' => [[...$sales, $receipt, $receiptOther, [0, '06-01', $getRefund(120.0)]], [200.0, 0.0], [0 => 100.0, 1 => 100.0], [0.0, 0.0]],
				'le dernier des deux' => [[...$sales, [0, '04-01', $getReceipt(211.0)], [0, '05-01', $getReceipt(120.0)], [0, '06-01', $getRefund(120.0)]], [200.0, 0.0], [0 => 100.0, 1 => 100.0], [0.0, 0.0]],
				'nommé à la banque' => [[...$sales, $receipt, $receiptOther, [0, '06-01', [[$customer, self::D, 120.0], ['512', self::C, 120.0, NULL, $eThirdParty]]]], [200.0, 0.0], [0 => 100.0, 1 => 100.0], [0.0, 0.0]],
				'repayé l\'année d\'après' => [[...$sales, $receipt, $receiptOther, [0, '12-28', $getRefund(120.0)], [1, '01-15', $getReceipt(120.0)]], [200.0, 100.0], [0 => 100.0], [0.0, 0.0]],
				'un chèque pour deux ventes' => [[...$sales, [0, '04-01', $getReceipt(331.0)], [0, '05-01', $getSale(60.0, 50.0)], [0, '05-02', $getReceipt(60.0)], [0, '06-01', $getRefund(331.0)]], [50.0, 0.0], [0 => 300.0, 1 => 300.0], [0.0, 0.0]],
				'aucun règlement de son montant' => [[...$sales, $receipt, $receiptOther, [1, '06-01', $getRefund(60.0)]], [300.0, -56.87], [1 => 56.87], [0.0, -56.87]],
				'deux règlements de son montant' => [[...$salesSame, $receipt, [0, '05-01', $getReceipt(120.0)], [1, '06-01', $getRefund(120.0)]], [213.74, -113.74], [1 => 113.74], [100.0, -113.74]],
			] as $label => [$entries, $receipts, $unpaid, $estimated]) {
				$this->assertEquals($estimated, $this->getEstimated($this->assertEntries($name.', '.$label, $entries, $receipts, $unpaid)), $name.', '.$label.' : estimé');
			}

			// Reçus après l'avoir, les 120 paient la vente suivante : le remboursement les retire, et l'avoir a annulé la première
			$this->assertEntries($name.', un avoir avant le règlement', [
				[0, '01-10', $getSale(120.0, 100.0)], [0, '02-01', [['701', self::D, 100.0], ['44571', self::D, 20.0], [$customer, self::C, 120.0, NULL, $eThirdParty]]],
				[0, '02-15', $getSale(120.0, 113.74)], [0, '03-01', $getReceipt(120.0)], [1, '04-01', $getRefund(120.0)],
			], [113.74, -113.74], [1 => 113.74]);

		}

	}

	/** L'avance de décembre est celle que reprend la facture de janvier : elle compte hors taxes, et celle d'août reste à vérifier. */
	public function testOldestAdvanceTakenOverFirst(): void {

		foreach(['nommées' => $this->createThirdParty(), 'sans nom' => new \thirdParty\ThirdParty()] as $label => $eThirdParty) {

			$this->assertEntries('deux avances, '.$label, [
				[0, '12-10', [['512', self::D, 120.0], ['4191', self::C, 120.0, NULL, $eThirdParty]]],
				[1, '01-10', [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
				[1, '01-10', [['4191', self::D, 120.0, NULL, $eThirdParty], ['411', self::C, 120.0, NULL, $eThirdParty]]],
				[1, '08-10', [['512', self::D, 90.0], ['4191', self::C, 90.0, NULL, $eThirdParty]]],
			], [100.0, 90.0], toCheckCounted: 90.0);

		}

	}

	/** L'avoir et ce qui l'entoure : ce que son client a payé, ce que la banque a rendu avant ou après lui, un débit qui n'est pas une vente. */
	public function testCreditNoteAmongOtherEntries(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getSale = fn(float $amount, float $ht, \thirdParty\ThirdParty $eThirdPartySale, ?string $document = NULL) => [['411', self::D, $amount, $document, $eThirdPartySale], ['701', self::C, $ht], ['44571', self::C, round($amount - $ht, 2)]];
		$getReceipt = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyReceived, ?string $document = NULL) => [['512', self::D, $amount], ['411', self::C, $amount, $document, $eThirdPartyReceived]];
		$getCreditNote = fn(float $amount, float $ht, \thirdParty\ThirdParty $eThirdPartyNote) => [['701', self::D, $ht], ['44571', self::D, round($amount - $ht, 2)], ['411', self::C, $amount, NULL, $eThirdPartyNote]];
		$getRefund = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyRefunded) => [['411', self::D, $amount, NULL, $eThirdPartyRefunded], ['512', self::C, $amount]];

		// Son client doit encore une autre vente : l'avoir n'annule pas pour autant celle qui est payée
		$this->assertEntries('vente payée, son client doit encore', [
			[0, '01-10', $getSale(120.0, 100.0, $eThirdParty)],
			[0, '01-20', $getSale(211.0, 200.0, $eThirdParty)],
			[0, '02-10', $getReceipt(120.0, $eThirdParty)],
			[0, '03-10', $getCreditNote(120.0, 100.0, $eThirdPartyEmpty)],
		], [100.0, 0.0], [0 => 200.0, 1 => 200.0], toCheckPaid: 120.0);

		$this->assertEntries('vente payée par sa pièce, puis rendue', [
			[0, '01-10', $getSale(120.0, 100.0, $eThirdParty, 'F1')],
			[0, '02-10', $getReceipt(120.0, $eThirdParty, 'F1')],
			[0, '03-10', $getCreditNote(120.0, 100.0, $eThirdPartyEmpty)],
			[1, '02-10', $getRefund(120.0, $eThirdPartyEmpty)],
		], [100.0, -100.0]);

		// Les 50 de février avaient commencé à payer la vente annulée : ils paient l'autre, qui n'en doit plus que 150
		$this->assertEntries('vente payée en partie', [
			[0, '01-10', $getSale(120.0, 100.0, $eThirdParty)],
			[0, '01-20', $getSale(200.0, 200.0, $eThirdParty)],
			[0, '01-20', $getSale(200.0, 189.57, $eThirdPartyOther)],
			[0, '02-10', $getReceipt(50.0, $eThirdParty)],
			[0, '03-10', $getCreditNote(120.0, 100.0, $eThirdPartyEmpty)],
			[1, '02-10', $getReceipt(150.0, $eThirdPartyEmpty)],
		], [50.0, 150.0], [0 => 339.57, 1 => 189.57]);

		// Le second avoir a le montant de ce que le premier a laissé payer : cette vente est soldée, il n'en annule rien
		$this->assertEntries('avoir du reste d\'une vente payée', [
			[0, '04-16', $getSale(180.0, 150.0, $eThirdParty)],
			[0, '05-02', $getCreditNote(45.0, 37.5, $eThirdPartyEmpty)],
			[0, '05-22', $getReceipt(135.0, $eThirdPartyEmpty)],
			[0, '11-22', $getSale(180.0, 150.0, $eThirdParty)],
			[1, '07-03', $getCreditNote(45.0, 37.5, $eThirdPartyEmpty)],
		], [112.5, 0.0], [0 => 150.0, 1 => 112.5], toCheckPaid: 90.0);

		$lines = $this->assertEntries('deux ventes dues, une par année', [
			[0, '01-10', $getSale(120.0, 100.0, $eThirdParty)],
			[1, '01-10', $getSale(120.0, 100.0, $eThirdParty)],
		], [0.0, 0.0], [0 => 100.0, 1 => 200.0]);

		$this->assertEquals(2, count($lines['unpaid']), 'une ligne par année et par compte, quel que soit l\'exercice de la vente');

		$this->assertEntries('remboursement avant deux avoirs', [
			[0, '09-22', $getSale(120.0, 120.0, $eThirdParty)],
			[0, '10-29', $getRefund(120.0, $eThirdParty)],
			[1, '04-09', $getCreditNote(120.0, 120.0, $eThirdPartyEmpty)],
			[1, '10-10', $getCreditNote(120.0, 120.0, $eThirdParty)],
		], [0.0, 0.0], [0 => 120.0], toCheckPaid: 120.0);

		// Les 60 rendus en mai étaient de trop : ceux de l'année suivante paient la vente de juillet
		$this->assertEntries('trop-perçu rendu avant la vente suivante', [
			[0, '02-01', $getSale(120.0, 100.0, $eThirdPartyEmpty)],
			[0, '03-17', $getReceipt(180.0, $eThirdPartyEmpty)],
			[0, '05-23', $getRefund(60.0, $eThirdPartyEmpty)],
			[0, '07-01', $getSale(120.0, 113.74, $eThirdPartyEmpty)],
			[1, '02-10', $getReceipt(120.0, $eThirdPartyEmpty)],
		], [100.0, 113.74], [0 => 113.74]);

		// L'avoir réduit d'abord ce que doit son client : 180 au lieu de 300 au hors taxes, que le règlement paie au taux moyen. Il n'est pas
		// au taux de cette vente, et il est à vérifier
		$this->assertEntries('avoir d\'un autre montant, puis règlement sans nom', [
			[0, '12-10', $getSale(180.0, 150.0, $eThirdParty)],
			[0, '12-20', $getSale(180.0, 150.0, $eThirdPartyEmpty)],
			[0, '12-28', $getCreditNote(120.0, 120.0, $eThirdParty)],
			[1, '08-15', $getReceipt(120.0, $eThirdPartyEmpty)],
		], [0.0, 90.0], [0 => 180.0, 1 => 90.0], toCheckPaid: 120.0);

		$lines = $this->assertEntries('avoir face à un débit qui n\'est pas une vente', [
			[0, '01-10', [['411', self::D, 180.0, NULL, $eThirdParty], ['471', self::C, 180.0]]],
			[1, '02-10', $getCreditNote(180.0, 150.0, $eThirdParty)],
		], [0.0, 0.0], [], toCheckPaid: 180.0);

		$this->assertEquals([$this->year.'-01-10'], array_column($lines['toCheckPaid'], 'date'), 'c\'est le débit qui est à vérifier, à sa date');

	}

	/**
	 * Des suites tirées au hasard, toujours les mêmes : trois clients à plusieurs taux, chaque vente d'un montant à elle, payée, due,
	 * annulée ou diminuée d'un quart par un avoir. Sans nom, l'avoir donne ce qu'il donne nommé, et celui d'un quart est à vérifier. Ce que
	 * l'année laisse dû, payé en entier l'année suivante, y compte le hors taxes annoncé (`getBalances()`).
	 */
	public function testCreditNotesDrawnAtRandom(): void {

		$customers = [$this->createThirdParty(), $this->createThirdParty(), $this->createThirdParty()];
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getSale = fn(float $amount, float $rate) => fn(\thirdParty\ThirdParty $eThirdParty) => [['411', self::D, $amount, NULL, $eThirdParty], ['701', self::C, round($amount / $rate, 2)], ['44571', self::C, round($amount - round($amount / $rate, 2), 2)]];
		$getReceipt = fn(float $amount) => fn(\thirdParty\ThirdParty $eThirdParty) => [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdParty]];
		$getCreditNote = fn(float $amount, float $rate) => fn(\thirdParty\ThirdParty $eThirdParty) => [['701', self::D, round($amount / $rate, 2)], ['44571', self::D, round($amount - round($amount / $rate, 2), 2)], ['411', self::C, $amount, NULL, $eThirdParty]];

		for($draw = 1; $draw <= 12; $draw++) {

			mt_srand($draw);

			$pieces = [];
			$rank = 0;
			$amountToCheck = 0.0;

			foreach($customers as $eThirdParty) {

				for($sales = mt_rand(2, 3); $sales > 0; $sales--) {

					$amount = 60.0 + 40 * $rank++;
					$rate = [1.0, 1.055, 1.2][mt_rand(0, 2)];
					$day = mt_rand(1, 200);
					$daySettled = $day + mt_rand(1, 150);

					$pieces[] = [$day, $eThirdParty, FALSE, $getSale($amount, $rate)];

					switch(mt_rand(0, 3)) {

						case 0 :
							$pieces[] = [$daySettled, $eThirdParty, FALSE, $getReceipt($amount)];
							break;

						case 1 :
							$pieces[] = [$daySettled, $eThirdParty, TRUE, $getCreditNote($amount, $rate)];
							break;

						case 2 :
							$pieces[] = [$daySettled, $eThirdParty, TRUE, $getCreditNote($amount / 4, $rate)];
							$amountToCheck += $amount / 4;
							break;

					}

				}

			}

			usort($pieces, fn(array $piece1, array $piece2) => $piece1[0] <=> $piece2[0]);

			// L'avoir d'un quart réduit la vente de 260 : son règlement entame celle de 180, dont l'avoir réduit alors une vente d'un autre taux
			if($draw === 1) {
				$amountToCheck += 180.0;
			}

			$results = [];

			foreach(($amountToCheck > 0.0) ? [FALSE] : [TRUE, FALSE] as $isNamed) {

				[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

				foreach($pieces as [$day, $eThirdParty, $isCreditNote, $getLines]) {
					$this->write($eFinancialYearBefore, date('Y-m-d', strtotime($this->year.'-01-01 + '.$day.' days')), $getLines(($isCreditNote and $isNamed === FALSE) ? $eThirdPartyEmpty : $eThirdParty));
				}

				$this->getLines($eFinancialYearBefore);
				$receivables = CollectedIncomeLib::getBalances($eFinancialYearBefore)['receivables'];

				foreach($receivables as $receivable) {
					$this->write($eFinancialYearAfter, ($this->year + 1).'-02-15', [
						['512', self::D, $receivable['amount']],
						['411', self::C, $receivable['amount'], NULL, ($receivable['thirdPartyId'] === NULL) ? $eThirdPartyEmpty : array_find($customers, fn(\thirdParty\ThirdParty $eThirdParty) => $eThirdParty['id'] === $receivable['thirdPartyId'])],
					]);
				}

				$lines = $this->getLines($eFinancialYearBefore, $eFinancialYearAfter);
				$receipts = $this->getReceipts('suite '.$draw, $lines, $eFinancialYearBefore, $eFinancialYearAfter);

				$base = round(array_sum(array_column(CollectedIncomeLib::getBalances($eFinancialYearBefore)['receivables'], 'ht')), 2);

				$this->assertEquals($base, $receipts[1], 'suite '.$draw.', avoirs '.($isNamed ? 'nommés' : 'sans nom').' : le règlement compte ce qui était annoncé');
				$this->assertEquals([$amountToCheck, 0.0], [round(array_sum(array_column($lines['toCheckPaid'], 'amount')), 2), round(array_sum(array_column($lines['toCheckCounted'], 'amount')), 2)], 'suite '.$draw.' : à vérifier');

				$results[] = $receipts;

			}

			if(count($results) === 2) {
				$this->assertEquals($results[0], $results[1], 'suite '.$draw.' : l\'avoir sans nom annule la vente de son montant');
			}

		}

		mt_srand();

	}

	/** Le hors taxes dit estimé, année par année. */
	private function getEstimated(array $lines): array {

		$estimated = [0.0, 0.0];

		foreach($lines['added'] as $line) {
			if($line['rate'] === CollectedIncomeLib::RATE_ESTIMATED) {
				$estimated[(int)substr($line['date'], 0, 4) - $this->year] += $line['amount'];
			}
		}

		return array_map(fn(float $amount) => round($amount, 2), $estimated);

	}

	/**
	 * Un client doit 105,50 à 5,5 % puis 240,00 à 20 %. Le règlement paie la vente de son montant, sinon la plus ancienne, et il est alors
	 * estimé : pas quand les ventes dues ont le même taux, ni quand il solde tout. Ce qui reste d'une vente entamée n'est pas son montant.
	 */
	public function testNamedReceiptOfACustomerWithTwoRates(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getSale = fn(float $amount, float $ht, \thirdParty\ThirdParty $eThirdPartySale, string $account = '411') => [[$account, self::D, $amount, NULL, $eThirdPartySale], ['701', self::C, $ht], ['44571', self::C, round($amount - $ht, 2)]];
		$getReceipt = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyReceived, string $account = '411', string $bank = '512') => [[$bank, self::D, $amount], [$account, self::C, $amount, NULL, $eThirdPartyReceived]];

		foreach(['compte collectif' => ['411', $eThirdParty], 'compte propre' => ['411DUPONT', $eThirdPartyEmpty]] as $label => [$account, $eThirdPartySale]) {

			$sales = [[0, '01-10', $getSale(105.5, 100.0, $eThirdPartySale, $account)], [0, '01-20', $getSale(240.0, 200.0, $eThirdPartySale, $account)]];

			foreach([
				'le montant de la seconde' => [240.0, 200.0, 0.0],
				'le montant d\'aucune' => [60.0, 56.87, 56.87],
				'tout ce qui est dû' => [345.5, 300.0, 0.0],
			] as $case => [$amount, $receipts, $estimated]) {
				$lines = $this->assertEntries($label.', '.$case, [...$sales, [0, '02-10', $getReceipt($amount, $eThirdPartySale, $account)]], [$receipts, 0.0], ($receipts === 300.0) ? [] : [0 => 300.0 - $receipts, 1 => 300.0 - $receipts]);
				$this->assertEquals([$estimated, 0.0], $this->getEstimated($lines), $label.', '.$case.' : estimé');
			}

		}

		$sale = [0, '01-10', $getSale(120.0, 100.0, $eThirdParty)];
		$saleReduced = [0, '01-20', $getSale(211.0, 200.0, $eThirdParty)];
		$begun = [0, '01-15', $getReceipt(60.0, $eThirdParty)];

		$dueReduced = [0, '01-10', $getSale(60.0, 50.0, $eThirdParty)];
		$dueWhole = [0, '01-20', $getSale(180.0, 180.0, $eThirdParty)];
		$note = [0, '02-10', [['701', self::D, 150.0], ['44571', self::D, 30.0], ['411', self::C, 180.0, NULL, $eThirdParty]]];

		$scenes = [
			'un seul taux' => [[$sale, [0, '01-20', $getSale(240.0, 200.0, $eThirdParty)], [0, '02-10', $getReceipt(60.0, $eThirdParty)]], [50.0, 0.0], [0 => 250.0, 1 => 250.0], [0.0, 0.0]],
			'un seul taux, à l\'arrondi près' => [[[0, '01-10', $getSale(240.0, 227.49, $eThirdParty)], [0, '01-20', $getSale(120.0, 113.74, $eThirdParty)], [1, '02-10', $getReceipt(180.0, $eThirdParty)]], [0.0, 170.62], [0 => 341.23, 1 => 170.61], [0.0, 0.0]],
			'au comptant du compte courant' => [[$sale, $saleReduced, [0, '02-10', $getReceipt(211.0, $eThirdParty, bank: '455')]], [200.0, 0.0], [0 => 100.0, 1 => 100.0], [0.0, 0.0]],
			'la vente à venir n\'est pas due' => [[$sale, $begun, [0, '03-10', $getSale(211.0, 200.0, $eThirdParty)]], [50.0, 0.0], [0 => 250.0, 1 => 250.0], [0.0, 0.0]],
			'le reste d\'une vente entamée' => [[$sale, $begun, $saleReduced, [1, '02-10', $getReceipt(60.0, $eThirdParty)]], [50.0, 50.0], [0 => 250.0, 1 => 200.0], [0.0, 50.0]],
			'une vente entière avant le reste d\'une autre' => [[$sale, $begun, [0, '01-20', $getSale(60.0, 56.87, $eThirdParty)], [1, '02-10', $getReceipt(60.0, $eThirdParty)]], [50.0, 56.87], [0 => 106.87, 1 => 50.0], [0.0, 0.0]],
			'deux ventes du même montant' => [[$sale, [0, '01-20', $getSale(120.0, 113.74, $eThirdParty)], [0, '02-10', $getReceipt(120.0, $eThirdParty)]], [100.0, 0.0], [0 => 113.74, 1 => 113.74], [100.0, 0.0]],
			'passée au 416' => [[$sale, $saleReduced, [0, '02-10', [['416', self::D, 211.0, NULL, $eThirdParty], ['411', self::C, 211.0, NULL, $eThirdParty]]], [1, '02-10', $getReceipt(211.0, $eThirdParty, '416')]], [0.0, 200.0], [0 => 300.0, 1 => 100.0], [0.0, 0.0]],
			'l\'avoir d\'une partie' => [[$sale, $saleReduced, [0, '02-10', [['701', self::D, 56.87], ['44571', self::D, 3.13], ['411', self::C, 60.0, NULL, $eThirdParty]]], [1, '02-10', $getReceipt(271.0, $eThirdParty)]], [0.0, 243.13], [0 => 243.13], [0.0, 43.13], 60.0],
			'la perte d\'une partie' => [[$sale, $saleReduced, [0, '02-10', [['654', self::D, 60.0], ['411', self::C, 60.0, NULL, $eThirdParty]]], [1, '02-10', $getReceipt(271.0, $eThirdParty)]], [0.0, 250.0], [0 => 250.0], [0.0, 50.0]],
			'la perte du montant de la seconde' => [[$sale, $saleReduced, [0, '02-10', [['654', self::D, 211.0], ['411', self::C, 211.0, NULL, $eThirdParty]]], [1, '02-10', $getReceipt(120.0, $eThirdParty)]], [0.0, 100.0], [0 => 100.0], [0.0, 0.0]],
			'sans nom, le reste d\'une vente entamée' => [[$sale, $begun, [0, '01-20', $getSale(211.0, 200.0, $eThirdPartyOther)], [1, '02-10', $getReceipt(60.0, $eThirdPartyEmpty)]], [50.0, 50.0], [0 => 250.0, 1 => 200.0], [0.0, 50.0]],
			'l\'avoir du montant de la seconde, à un autre taux' => [[$dueReduced, $dueWhole, $note], [0.0, 0.0], [0 => 80.0, 1 => 80.0], [0.0, 0.0], 120.0],
			'le même, à côté d\'un règlement sans nom' => [[$dueReduced, $dueWhole, $note, [0, '03-01', $getSale(105.5, 100.0, $eThirdPartyOther)], [1, '02-10', $getReceipt(105.5, $eThirdPartyEmpty)]], [0.0, 100.0], [0 => 180.0, 1 => 80.0], [0.0, 0.0], 120.0],
			// Payée en entier l'année suivante, la vente d'octobre ne laisse pas prendre à sa place ce que le règlement de septembre a payé
			'un règlement sans nom avant une vente payée en entier' => [[
				[0, '01-10', $getSale(120.0, 113.74, $eThirdPartyEmpty)], [0, '01-28', $getSale(180.0, 170.62, $eThirdParty)], [0, '09-24', $getReceipt(60.0, $eThirdParty)], [0, '10-03', $getReceipt(120.0, $eThirdPartyEmpty)],
				[0, '10-08', $getSale(60.0, 56.87, $eThirdParty)], [1, '07-13', $getSale(60.0, 56.87, $eThirdParty)], [1, '07-25', $getReceipt(60.0, $eThirdParty)],
			], [170.62, 56.87], [0 => 170.61, 1 => 170.61], [0.0, 0.0]],
			// Le règlement sans nom, au taux moyen, n'entame pas la vente que le client paie en entier
			'deux ventes du même montant, puis un règlement sans nom' => [[[0, '10-12', $getSale(120.0, 113.74, $eThirdParty)], [1, '01-31', $getSale(120.0, 100.0, $eThirdParty)], [1, '03-11', $getReceipt(120.0, $eThirdParty)], [1, '03-26', $getReceipt(60.0, $eThirdPartyEmpty)]], [0.0, 163.74], [0 => 113.74, 1 => 50.0], [0.0, 113.74]],
		];

		foreach($scenes as $label => $scene) {

			[$entries, $receipts, $unpaid, $estimated] = $scene;

			// Un avoir retiré d'une vente d'un autre taux que la sienne est à vérifier
			$toCheckPaid = $scene[4] ?? 0.0;

			$this->assertEquals($estimated, $this->getEstimated($this->assertEntries($label, $entries, $receipts, $unpaid, toCheckPaid: $toCheckPaid)), $label.' : estimé');

		}

	}

	/**
	 * Des suites tirées au hasard, toujours les mêmes : un client à plusieurs taux, qui paie une vente, une partie, plusieurs ou tout ce qu'il
	 * doit. En face, la règle écrite à part : la vente entière de ce montant, sinon le reste d'une autre, sinon les plus anciennes, et
	 * l'estimation de ce qui se choisit entre plusieurs taux.
	 */
	public function testNamedReceiptsDrawnAtRandom(): void {

		$eThirdParty = $this->createThirdParty();

		for($draw = 1; $draw <= 16; $draw++) {

			mt_srand($draw);

			$owed = [];
			$entries = [];
			$receipts = [0.0, 0.0];
			$estimated = [0.0, 0.0];
			$day = 0;

			for($piece = 1; $piece <= 12; $piece++) {

				$day += mt_rand(5, 55);
				$position = ($day > 364) ? 1 : 0;
				$date = date('m-d', strtotime('2001-01-01 + '.($day % 365).' days'));
				$total = round(array_sum(array_column($owed, 'left')), 2);

				if($total === 0.0 or mt_rand(1, 100) <= 45) {
					$amount = 60.0 * mt_rand(1, 4);
					$rate = [1.0, 1.055, 1.2][mt_rand(0, 2)];
					$ht = round($amount / $rate, 2);
					$owed[] = ['amount' => $amount, 'left' => $amount, 'rate' => $rate];
					$entries[] = [$position, $date, [['411', self::D, $amount, NULL, $eThirdParty], ['701', self::C, $ht], ['44571', self::C, round($amount - $ht, 2)]]];
					continue;
				}

				$amount = [$owed[array_rand($owed)]['left'], $total, round($total / 2, 2), $owed[array_rand($owed)]['left'] / 2][mt_rand(0, 3)];
				$entries[] = [$position, $date, [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdParty]]];

				$same = array_filter($owed, fn(array $sale) => $sale['left'] === $amount);
				$whole = array_filter($same, fn(array $sale) => $sale['amount'] === $amount);
				$isEstimated = ($amount < $total and count(array_unique(array_map(fn(array $sale) => (string)$sale['rate'], ($whole === []) ? $owed : $whole))) > 1);
				$left = $amount;

				foreach(($whole !== []) ? $whole : (($same !== []) ? $same : $owed) as $key => $sale) {

					$paid = min($left, $sale['left']);
					$left = round($left - $paid, 2);
					$owed[$key]['left'] = round($sale['left'] - $paid, 2);
					$receipts[$position] += $paid / $sale['rate'];
					$estimated[$position] += $isEstimated ? $paid / $sale['rate'] : 0.0;

					if($owed[$key]['left'] === 0.0) {
						unset($owed[$key]);
					}

					if($left <= 0.0) {
						break;
					}

				}

			}

			[$eFinancialYearBefore, $eFinancialYearAfter] = $this->createFinancialYears(TRUE);

			foreach($entries as [$position, $date, $lines]) {
				$this->write([$eFinancialYearBefore, $eFinancialYearAfter][$position], ($this->year + $position).'-'.$date, $lines);
			}

			$lines = $this->getLines($eFinancialYearBefore, $eFinancialYearAfter);

			// Chaque vente s'arrondit au centime
			foreach(['recettes' => [$receipts, $this->getReceipts('suite '.$draw, $lines, $eFinancialYearBefore, $eFinancialYearAfter)], 'estimé' => [$estimated, $this->getEstimated($lines)]] as $label => [$expected, $read]) {
				$this->assertTrue(max(abs($expected[0] - $read[0]), abs($expected[1] - $read[1])) < 0.08, 'suite '.$draw.', '.$label.' : '.json_encode([array_map(fn(float $amount) => round($amount, 2), $expected), $read]));
			}

		}

		mt_srand();

	}

	/** L'exercice qui suit commence le lendemain : après une interruption, un numéro de pièce ne dit plus rien. */
	public function testDocumentAfterAnInterruption(): void {

		$eThirdParty = $this->createThirdParty();

		foreach([1 => [113.74, 100.0], 4 => [100.0, 113.74]] as $gap => $receipts) {

			$this->year += 10;
			$eFinancialYearBefore = $this->createFinancialYear($this->year, TRUE);
			$eFinancialYearAfter = $this->createFinancialYear($this->year + $gap, TRUE);

			$this->sell($eFinancialYearBefore, $this->year.'-03-01', 120.0, TRUE, 'V1', $eThirdParty);
			$this->pay($eFinancialYearBefore, $this->year.'-05-01', 120.0, 'F1', $eThirdParty);
			$this->write($eFinancialYearAfter, ($this->year + $gap).'-03-01', [['411', self::D, 120.0, 'F1', $eThirdParty], ['701', self::C, 113.74], ['44571', self::C, 6.26]]);
			$this->pay($eFinancialYearAfter, ($this->year + $gap).'-04-01', 120.0, 'F1', $eThirdParty);

			$this->assertReceipts($receipts, $gap.' an plus tard', $eFinancialYearBefore, $eFinancialYearAfter);

		}

	}

	/**
	 * Quand la banque a reçu de l'argent dans l'écriture, le client a payé en entier, même si le fournisseur payé à côté porte un
	 * autre nom. Cet achat payé ne compense plus rien ensuite, et reste à vérifier.
	 */
	public function testSupplierPaidWithTheReceipt(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyCard = $this->createThirdParty();

		$getSale = fn(\thirdParty\ThirdParty $eThirdPartySale) => [['411', self::D, 120.0, NULL, $eThirdPartySale], ['701', self::C, 100.0], ['44571', self::C, 20.0]];

		$this->assertEntries('deux noms et la banque', [
			[0, '03-01', $getSale($eThirdParty)],
			[1, '04-01', [['512', self::D, 60.0], ['401', self::D, 60.0, NULL, $eThirdPartyOther], ['411', self::C, 120.0, NULL, $eThirdParty]]],
		], [0.0, 100.0], [0 => 100.0]);

		$this->assertEntries('deux noms sans la banque', [
			[0, '03-01', $getSale($eThirdParty)],
			[1, '04-01', [['401', self::D, 120.0, NULL, $eThirdPartyOther], ['411', self::C, 120.0, NULL, $eThirdParty]]],
		], [0.0, 0.0], [0 => 100.0], 120.0);

		// Une banque qui ne fait que payer un autre fournisseur ne montre pas que le client a payé
		foreach([['deux noms', $eThirdPartyOther, 0.0, 120.0], ['le même nom', $eThirdParty, 100.0, 0.0]] as [$label, $eThirdPartySupplier, $receipts, $toCheck]) {
			$this->assertEntries($label.', la banque au seul crédit', [
				[0, '03-01', $getSale($eThirdParty)],
				[1, '04-01', [['401', self::D, 120.0, NULL, $eThirdPartySupplier], ['401', self::D, 50.0, NULL, $eThirdPartyCard], ['512', self::C, 50.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
			], [0.0, $receipts], [0 => 100.0], $toCheck);
		}

		$this->assertEntries('deux clients et des frais de carte', [
			[0, '03-01', $getSale($eThirdParty)],
			[0, '03-01', $getSale($eThirdPartyOther)],
			[1, '04-01', [['512', self::D, 234.0], ['401', self::D, 6.0, NULL, $eThirdPartyCard], ['411', self::C, 120.0, NULL, $eThirdParty], ['411', self::C, 120.0, NULL, $eThirdPartyOther]]],
		], [0.0, 200.0], [0 => 200.0]);

		$this->assertEntries('achat payé, une vente ensuite', [
			[0, '03-01', $getSale($eThirdParty)],
			[0, '03-10', [['607', self::D, 50.0], ['44566', self::D, 10.0], ['411', self::C, 60.0, NULL, $eThirdParty]]],
			[0, '04-01', [['512', self::D, 60.0], ['401', self::D, 60.0, NULL, $eThirdParty], ['411', self::C, 120.0, NULL, $eThirdParty]]],
			[1, '03-01', $getSale($eThirdParty)],
		], [100.0, 0.0], [1 => 100.0], 60.0);

	}

	/**
	 * Une carte encaissée à la caisse puis déposée à la banque par un compte de client a déjà compté à sa vente. Une vente due
	 * passe d'abord, et un autre montant compte : rien ne dit alors qu'il vienne de la caisse.
	 */
	public function testCardTakenOutOfTheCash(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();
		$eThirdPartyEmpty = new \thirdParty\ThirdParty();

		$getCash = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyPaid) => [['411', self::D, $amount, NULL, $eThirdPartyPaid], ['531', self::C, $amount]];
		$getReceipt = fn(float $amount, \thirdParty\ThirdParty $eThirdPartyReceived) => [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdPartyReceived]];
		$getSale = fn(float $amount, \thirdParty\ThirdParty $eThirdPartySale) => [['411', self::D, $amount, NULL, $eThirdPartySale], ['701', self::C, round($amount / 1.2, 2)], ['44571', self::C, round($amount - round($amount / 1.2, 2), 2)]];

		foreach([
			'dans l\'année' => [[[0, '03-01', $getCash(28.65, $eThirdPartyEmpty)], [0, '03-05', $getReceipt(28.65, $eThirdPartyEmpty)]], [0.0, 0.0], [], 28.65, 28.65, 0.0],
			'une vente due passe d\'abord' => [[[0, '02-01', $getSale(28.65, $eThirdPartyEmpty)], [0, '03-01', $getCash(28.65, $eThirdPartyEmpty)], [0, '03-05', $getReceipt(28.65, $eThirdPartyEmpty)], [1, '01-05', $getReceipt(28.65, $eThirdPartyEmpty)]], [23.88, 0.0], [], 28.65, 28.65, 0.0],
			'de part et d\'autre de la clôture' => [[[0, '02-01', $getSale(60.0, $eThirdPartyEmpty)], [0, '02-10', $getReceipt(60.0, $eThirdPartyEmpty)], [0, '12-30', $getCash(28.65, $eThirdPartyEmpty)], [1, '01-05', $getReceipt(28.65, $eThirdPartyEmpty)]], [50.0, 0.0], [], 28.65, 28.65, 0.0],
			'un autre montant' => [[[0, '03-01', $getCash(28.65, $eThirdPartyEmpty)], [0, '03-05', $getReceipt(30.0, $eThirdPartyEmpty)]], [30.0, 0.0], [], 0.0, 28.65, 30.0],
			'un autre montant, une vente due' => [[[0, '02-01', $getSale(30.0, $eThirdPartyEmpty)], [0, '03-01', $getCash(28.65, $eThirdPartyEmpty)], [0, '03-05', $getReceipt(30.0, $eThirdPartyEmpty)]], [25.0, 0.0], [], 0.0, 28.65, 0.0],
			'trois débits dans une écriture' => [[[0, '03-01', [['411', self::D, 10.0], ['411', self::D, 12.0], ['411', self::D, 8.22], ['531', self::C, 30.22]]], [0, '03-05', $getReceipt(12.0, $eThirdPartyEmpty)], [0, '03-06', $getReceipt(8.22, $eThirdPartyEmpty)], [0, '03-07', $getReceipt(10.0, $eThirdPartyEmpty)]], [0.0, 0.0], [], 30.22, 30.22, 0.0],
			'reçu d\'abord' => [[[0, '03-01', $getReceipt(28.65, $eThirdPartyEmpty)], [1, '03-05', $getCash(28.65, $eThirdPartyEmpty)]], [28.65, -28.65], [], 0.0, 0.0, 0.0],
			'reçu d\'un autre nom' => [[[0, '03-01', $getCash(40.0, $eThirdParty)], [0, '03-05', $getReceipt(40.0, $eThirdPartyOther)]], [40.0, 0.0], [], 0.0, 40.0, 40.0],
			'rendu à un client nommé' => [[[0, '02-01', $getSale(120.0, $eThirdParty)], [0, '02-10', $getReceipt(120.0, $eThirdParty)], [0, '03-01', $getCash(120.0, $eThirdParty)], [1, '03-05', $getReceipt(120.0, $eThirdParty)]], [0.0, 100.0], [0 => 100.0], 0.0, 0.0, 0.0],
		] as $label => [$entries, $receipts, $unpaid, $toCheck, $toCheckPaid, $toCheckCounted]) {
			$this->assertEntries($label, $entries, $receipts, $unpaid, $toCheck, $toCheckPaid, $toCheckCounted);
		}

	}

	/** La commission, la cotisation ou la taxe que l'acheteur rend a déjà compté avec sa vente. Au-delà de ce qu'il a retenu, elle est à vérifier. */
	public function testRetainedChargeGivenBack(): void {

		$eThirdParty = $this->createThirdParty();
		$eThirdPartyOther = $this->createThirdParty();

		foreach([
			'6284' => ['6284', $eThirdParty, [6.0], 100.0, 0.0],
			'634' => ['634', $eThirdParty, [6.0], 100.0, 0.0],
			'6222' => ['6222', $eThirdParty, [6.0], 100.0, 0.0],
			'plus que retenu' => ['6284', $eThirdParty, [10.0], 100.0, 4.0],
			'rendu deux fois' => ['6284', $eThirdParty, [6.0, 6.0], 100.0, 6.0],
			'retenu par un autre' => ['6284', $eThirdPartyOther, [6.0], 100.0, 6.0],
			'port refacturé' => ['624', $eThirdParty, [6.0], 106.0, 0.0],
		] as $label => [$account, $eThirdPartyRetaining, $amounts, $receipts, $toCheck]) {

			$entries = [
				[0, '03-01', [['411', self::D, 114.0, NULL, $eThirdPartyRetaining], [($account === '624') ? '6284' : $account, self::D, 6.0], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
				[0, '04-01', [['512', self::D, 114.0], ['411', self::C, 114.0, NULL, $eThirdPartyRetaining]]],
			];

			foreach($amounts as $position => $amount) {
				$entries[] = [0, '0'.(5 + $position).'-01', [['411', self::D, $amount, NULL, $eThirdParty], [$account, self::C, $amount]]];
				$entries[] = [0, '0'.(5 + $position).'-10', [['512', self::D, $amount], ['411', self::C, $amount, NULL, $eThirdParty]]];
			}

			$this->assertEntries($label, $entries, [$receipts, 0.0], [], $toCheck, toCheckCounted: ($account === '624') ? 6.0 : 0.0);

		}

		$this->assertEntries('retenu au règlement, avec sa TVA', [
			[0, '03-01', [['411', self::D, 120.0, NULL, $eThirdParty], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
			[0, '04-01', [['512', self::D, 108.0], ['6222', self::D, 10.0], ['44566', self::D, 2.0], ['411', self::C, 120.0, NULL, $eThirdParty]]],
			[1, '05-01', [['411', self::D, 12.0, NULL, $eThirdParty], ['6222', self::C, 10.0], ['44566', self::C, 2.0]]],
			[1, '06-01', [['512', self::D, 12.0], ['411', self::C, 12.0, NULL, $eThirdParty]]],
		], [100.0, 0.0]);

		$this->assertEntries('rendue avant d\'être retenue', [
			[0, '02-01', [['411', self::D, 6.0, NULL, $eThirdParty], ['6284', self::C, 6.0]]],
			[0, '02-10', [['512', self::D, 6.0], ['411', self::C, 6.0, NULL, $eThirdParty]]],
			[0, '03-01', [['411', self::D, 114.0, NULL, $eThirdParty], ['6284', self::D, 6.0], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
			[0, '04-01', [['512', self::D, 114.0], ['411', self::C, 114.0, NULL, $eThirdParty]]],
		], [100.0, 0.0], [], 6.0);

		// L'avoir a déjà rendu la cotisation : une seconde fois est à vérifier
		$this->assertEntries('déjà rendue par l\'avoir', [
			[0, '03-01', [['411', self::D, 114.0, NULL, $eThirdParty], ['6284', self::D, 6.0], ['701', self::C, 100.0], ['44571', self::C, 20.0]]],
			[0, '04-01', [['701', self::D, 100.0], ['44571', self::D, 20.0], ['6284', self::C, 6.0], ['411', self::C, 114.0, NULL, $eThirdParty]]],
			[1, '05-01', [['411', self::D, 6.0, NULL, $eThirdParty], ['6284', self::C, 6.0]]],
			[1, '06-01', [['512', self::D, 6.0], ['411', self::C, 6.0, NULL, $eThirdParty]]],
		], [0.0, 0.0], [], 6.0);

	}

}
?>
