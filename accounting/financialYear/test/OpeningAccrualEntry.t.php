<?php
namespace financialYear;

/**
 * L'ouverture à l'engagement après une clôture en trésorerie dont plusieurs pièces ont le même numéro : les extournes qu'elle
 * écrit. Une seule clôture a tous les cas de `OpeningAccrualEntryRule`, chacun sous son numéro et son libellé, puis tous sans
 * numéro.
 *
 * Lancement : dev/test package=financialYear file=OpeningAccrualEntry
 */
class OpeningAccrualEntryTest extends \account\AccountingTest {

	const YEAR = 1930;

	private \journal\JournalCode $eJournalCode;
	private \user\User $eUser;

	public function setUp(): void {

		parent::setUp();

		// createdBy vaut l'utilisateur connecté, que la ligne de commande n'a pas
		$this->eUser = \user\User::model()
			->select(['id'])
			->whereId(\structure\Member::model()->select('user')->whereStructure($this->eStructure)->getValue('user'))
			->get();

		\user\ConnectionLib::setOnline($this->eUser);

		$fw = new \FailWatch();

		$this->eJournalCode = new \journal\JournalCode();
		$this->eJournalCode->build(\journal\JournalCodeLib::getPropertiesCreate(), ['code' => 'EXT', 'name' => 'Extourne', 'isReversable' => TRUE]);

		$fw->validate();

		\journal\JournalCodeLib::create($this->eJournalCode);

	}

	public function testEachEntryIsReversedAlone(): void {

		$cases = OpeningAccrualEntryRuleTest::getCases();
		[$eFinancialYearPrevious, $eFinancialYear] = $this->stage(fn(string $case) => $case);

		OpeningLib::open($eFinancialYearPrevious, $eFinancialYear, [(string)$this->eJournalCode['id']]);

		$reversed = $this->getReversed($eFinancialYear);

		foreach($cases as $case => [$entries, $positions]) {
			$this->assertEquals($this->getExpected($entries, $positions), $reversed[$case] ?? [], $case);
		}

		$this->assertTrue(FinancialYearLib::isBalanced($eFinancialYear), 'l\'exercice ouvert est équilibré');

	}

	/** Des pièces sans numéro se suivent sous la même absence de numéro : chacune se lit quand même seule. */
	public function testEntriesWithoutNumber(): void {

		$cases = OpeningAccrualEntryRuleTest::getCases();
		// Deux cas où tout le numéro s'extourne le feraient ici pour toutes les pièces
		unset($cases['le 408 et le 401 dans une seule écriture'], $cases['une part de taxe qui équilibre la pièce attendue']);

		[$eFinancialYearPrevious, $eFinancialYear] = $this->stage(fn(string $case) => NULL, array_keys($cases));

		OpeningLib::open($eFinancialYearPrevious, $eFinancialYear, [(string)$this->eJournalCode['id']]);

		$reversed = $this->getReversed($eFinancialYear);

		foreach($cases as $case => [$entries, $positions]) {
			$this->assertEquals($this->getExpected($entries, $positions), $reversed[$case] ?? [], 'sans numéro, '.$case);
		}

	}

	/**
	 * L'écran de l'ouverture montre les extournes et, dessous, les créances et dettes « qui ne sont pas extournées » : chaque
	 * ligne au 401 ou au 411 est dans l'un des deux, jamais dans les deux, y compris quand tout un numéro s'extourne.
	 */
	public function testCarriedIsNotReversed(): void {

		[$eFinancialYearPrevious, $eFinancialYear] = $this->stage(fn(string $case) => $case);

		[, $ccOperationReversed] = OpeningLib::getReversableData($eFinancialYearPrevious, $eFinancialYear, '');
		$reversedIds = $ccOperationReversed[$this->eJournalCode['id']]->makeArray(fn(\journal\Operation $eOperation) => $eOperation['eOperationReversed']['id']);

		$total = ['receivable' => 0.0, 'debt' => 0.0];
		$reversed = $total;

		foreach(\journal\Operation::model()
			->select(['id', 'accountLabel', 'type', 'amount'])
			->whereFinancialYear($eFinancialYearPrevious)
			->getCollection() as $eOperation) {

			[$side, $type] = match(substr($eOperation['accountLabel'], 0, 3)) {
				'411' => ['receivable', \journal\Operation::DEBIT],
				'401' => ['debt', \journal\Operation::CREDIT],
				default => [NULL, NULL],
			};

			if($side === NULL) {
				continue;
			}

			$amount = ($eOperation['type'] === $type) ? $eOperation['amount'] : -$eOperation['amount'];
			$total[$side] = round($total[$side] + $amount, 2);

			if(in_array($eOperation['id'], $reversedIds, TRUE)) {
				$reversed[$side] = round($reversed[$side] + $amount, 2);
			}

		}

		$this->assertEquals(['receivable' => 0.0, 'debt' => 235.0], $reversed, 'contrôle du décor : les deux numéros qui s\'extournent entiers ont des dettes');
		$this->assertEquals(['receivable' => round($total['receivable'] - $reversed['receivable'], 2), 'debt' => round($total['debt'] - $reversed['debt'], 2)], OpeningLib::getAccrualCarried($eFinancialYearPrevious), 'ce que la phrase dit gardé est ce que le tableau n\'extourne pas');

	}

	/** L'extourne attendue des écritures à ces rangs : chaque ligne à son compte, du côté opposé. */
	private function getExpected(array $entries, array $positions): array {

		$expected = [];

		foreach($positions as $position) {
			foreach($entries[$position] as [$class, $amount]) {
				$expected[] = \account\AccountLabelLib::pad($class).' '.number_format(-$amount, 2, '.', '');
			}
		}

		sort($expected);

		return $expected;

	}

	/** Les lignes que l'ouverture a extournées, par cas. */
	private function getReversed(FinancialYear $eFinancialYear): array {

		$reversed = [];

		foreach(\journal\Operation::model()
			->select(['accountLabel', 'type', 'amount', 'description'])
			->whereFinancialYear($eFinancialYear)
			->whereIsOpening(FALSE)
			->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_ACCRUAL.\journal\JournalSetting::HASH_LETTER_RETAINED)
			->getCollection() as $eOperation) {

			$case = explode(' - ', $eOperation['description'])[0];
			$reversed[$case][] = $eOperation['accountLabel'].' '.number_format(($eOperation['type'] === \journal\Operation::DEBIT) ? $eOperation['amount'] : -$eOperation['amount'], 2, '.', '');

		}

		foreach($reversed as $case => $lines) {
			sort($lines);
			$reversed[$case] = $lines;
		}

		return $reversed;

	}

	/**
	 * Deux exercices consécutifs, le premier en trésorerie avec toutes les écritures des cas dans un seul groupe de
	 * clôture, le second à l'engagement.
	 *
	 * @param \Closure $getDocument Le numéro des pièces d'un cas
	 */
	private function stage(\Closure $getDocument, ?array $names = NULL): array {

		$financialYears = [];

		foreach([self::YEAR => FinancialYear::CASH, self::YEAR + 1 => FinancialYear::ACCRUAL] as $year => $accountingType) {

			$financialYears[] = FinancialYearLib::initializeFirst($this->eStructure, [
				'startDate' => $year.'-01-01',
				'endDate' => $year.'-12-31',
				'taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE,
				'accountingMode' => FinancialYear::ACCOUNTING,
				'accountingType' => $accountingType,
				'plan' => FinancialYear::AGRICULTURAL,
				'legalCategory' => \structure\StructureSetting::CATEGORIE_GAEC,
			], origin: 'onboarding');

		}

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_ACCRUAL);

		foreach(OpeningAccrualEntryRuleTest::getCases() as $case => [$entries]) {

			if($names !== NULL and in_array($case, $names, TRUE) === FALSE) {
				continue;
			}

			foreach(array_merge(...$entries) as [$class, $amount]) {

				// Le groupe tel que la clôture l'écrit (ReconciliationLib::writeEntry()) : sans build(), qui vérifierait une
				// saisie que le cas ne fait pas
				$eOperation = new \journal\Operation([
					'financialYear' => $financialYears[0],
					'journalCode' => $this->eJournalCode,
					'accountNumber' => $class,
					'accountLabel' => \account\AccountLabelLib::pad($class),
					'date' => self::YEAR.'-12-31',
					'occurredAt' => self::YEAR.'-12-31',
					'description' => $case,
					'document' => $getDocument($case),
					'documentDate' => self::YEAR.'-12-31',
					'amount' => abs($amount),
					'type' => ($amount > 0.0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
					'number' => 4243,
					'validatedAt' => (self::YEAR + 1).'-01-24 10:00:00',
					'hash' => $hash,
					'createdBy' => $this->eUser,
				]);

				\journal\Operation::model()->insert($eOperation);

			}

		}

		return $financialYears;

	}

}
?>
