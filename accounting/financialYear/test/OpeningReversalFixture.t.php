<?php
namespace financialYear;

require_once(LIME_DIRECTORY.'/base/structure/test/PageReplayFixture.php');

/**
 * Le décor des extournes d'ouverture, sur F2 et annulé à chaque formulaire : une pièce de décembre 2026 dans un journal
 * extournable, 2026 clos, 2027 ouvert, et la TVA que lit la première déclaration de 2027.
 */
abstract class OpeningReversalFixtureTest extends SelfConsumptionFixtureTest {

	use \structure\PageReplayFixture;

	const DECEMBER = '2026-12-05';
	const OPENING = '2027-01-01';
	const JANUARY = '2027-01-10';

	const FORMS = [
		\vat\Declaration::CA3 => [FinancialYear::SIMPLIFIE_AGRICOLE, FinancialYear::MONTHLY],
		\vat\Declaration::CA12 => [FinancialYear::REEL_SIMPLIFIE, FinancialYear::ANNUALLY],
		\vat\Declaration::CA12A => [FinancialYear::SIMPLIFIE_AGRICOLE, FinancialYear::ANNUALLY],
	];

	protected \journal\JournalCode $eJournalCode;
	protected FinancialYear $eFinancialYearPrevious;
	protected FinancialYear $eFinancialYearNext;

	/**
	 * Écrit la pièce dans un journal extournable, clôt 2026 et ouvre 2027, qui devient l'exercice du cas.
	 *
	 * @param \Closure $write rend l'empreinte de la pièce, que `$change` reçoit une fois la pièce au journal
	 */
	protected function reverse(\Closure $write, ?\Closure $change = NULL): void {

		$this->createReversableJournal();

		$hash = $write();
		$this->moveToReversableJournal();

		if($change !== NULL) {
			$change($hash);
		}

		$eFinancialYearNext = $this->createNext();

		$fw = new \FailWatch();

		// Un refus lève : l'ouverture, refusée à son tour, annulerait la transaction du cas
		if(ClosingLib::closeFinancialYear($this->eStructure, FinancialYearLib::getById($this->eFinancialYear['id'])) === FALSE) {
			throw new \Exception('2026 ne se clôt pas : '.json_encode($fw->get()));
		}

		FinancialYearLib::openFinancialYear(FinancialYearLib::getById($eFinancialYearNext['id']), [(string)$this->eJournalCode['id']]);

		$this->eFinancialYearPrevious = FinancialYearLib::getById($this->eFinancialYear['id']);
		$this->eFinancialYear = FinancialYearLib::getById($eFinancialYearNext['id']);
		$this->eStructure['eFinancialYear'] = $this->eFinancialYear;

	}

	protected function createReversableJournal(): void {

		// Sans build() : le journal ne sert qu'à sa contre-passation
		$this->eJournalCode = new \journal\JournalCode(['code' => 'EXT', 'name' => 'Extourne', 'isReversable' => TRUE]);
		\journal\JournalCodeLib::create($this->eJournalCode);

		$this->setClock('2027-02-05 10:00:00');

	}

	protected function moveToReversableJournal(): void {
		\journal\Operation::model()->whereDate('>=', self::DECEMBER)->update(['journalCode' => $this->eJournalCode]);
	}

	protected function createNext(array $values = []): FinancialYear {

		// Sans build() : 2027 reprend le régime de 2026, que chaque formulaire a posé
		$eFinancialYearNext = new FinancialYear($values + [
			'startDate' => self::OPENING,
			'endDate' => '2027-12-31',
			'status' => FinancialYear::OPEN,
		] + $this->eFinancialYear->extracts(['accountingMode', 'accountingType', 'vatSystem', 'vatFrequency', 'legalCategory', 'taxSystem', 'plan']));

		FinancialYearLib::create($eFinancialYearNext);

		return $eFinancialYearNext;

	}

	/** Les lignes que l'ouverture a extournées, dans leur ordre d'écriture. */
	protected function getReversals(): \Collection {

		return \journal\Operation::model()
			->select(['id', 'hash', 'accountLabel', 'type', 'amount', 'vatRate', 'description', 'operation', 'vatDeclaration', 'vatRectifiedAt', 'lettering', 'letteredAt'])
			->whereFinancialYear($this->eFinancialYear)
			->whereDate(self::OPENING)
			->whereIsOpening(FALSE)
			->whereDescription('LIKE', 'Décor %')
			->whereHash('LIKE', '%'.\journal\JournalSetting::HASH_LETTER_RETAINED)
			->sort(['id' => SORT_ASC])
			->getCollection();

	}

	/** La base rend les lignes d'une pièce dans l'ordre qu'elle veut. */
	protected static function sort(array $values): array {
		sort($values);
		return $values;
	}

	/** Le solde de chaque compte des lignes du décor en 2027, sans ceux à zéro. */
	protected function getTotals(): array {

		$totals = [];

		foreach(\journal\Operation::model()
			->select(['accountLabel', 'type', 'amount'])
			->whereFinancialYear($this->eFinancialYear)
			->whereIsOpening(FALSE)
			->whereDescription('LIKE', 'Décor %')
			->getCollection() as $eOperation) {
			$totals[$eOperation['accountLabel']] = round(($totals[$eOperation['accountLabel']] ?? 0.0) + ($eOperation['type'] === \journal\Operation::DEBIT ? 1 : -1) * $eOperation['amount'], 2);
		}

		return array_filter($totals, fn(float $total) => $total !== 0.0);

	}

	/**
	 * Clôt 2026, 2027 créé et pas encore ouvert. Ne fait rien au second appel.
	 *
	 * @param array $values ce qui change en 2027 dans le régime de 2026
	 */
	protected function closeBeforeOpening(array $values = []): void {

		if(FinancialYearLib::getById($this->eFinancialYear['id'])->isClosed()) {
			return;
		}

		$this->eFinancialYearNext = $this->createNext($values);
		$fw = new \FailWatch();

		// Un refus lève : l'ouverture, refusée à son tour, annulerait la transaction du cas
		if(ClosingLib::closeFinancialYear($this->eStructure, FinancialYearLib::getById($this->eFinancialYear['id'])) === FALSE) {
			throw new \Exception('2026 ne se clôt pas : '.json_encode($fw->get()));
		}

	}

	/**
	 * Clôt 2026, puis ouvre 2027 par la page que l'écran d'ouverture envoie. L'exercice du cas devient 2027 quand elle l'a ouvert.
	 *
	 * @param array $kept la réponse de chaque écriture, par empreinte
	 * @param ?array $journalCodes les journaux cochés, NULL pour le journal extournable du décor
	 */
	protected function openByPage(array $kept, ?array $journalCodes = NULL): \Throwable {

		$this->closeBeforeOpening();

		$thrown = $this->replayPage('financialYear/index', 'doOpen', 'POST', \user\ConnectionLib::getOnline(), [
			'id' => (string)$this->eFinancialYearNext['id'],
			'journalCode' => $journalCodes ?? [(string)$this->eJournalCode['id']],
			'kept' => $kept,
		], ['structure' => (string)static::STRUCTURE]);

		if($thrown instanceof \RedirectAction) {
			$this->eFinancialYearPrevious = FinancialYearLib::getById($this->eFinancialYear['id']);
			$this->eFinancialYear = FinancialYearLib::getById($this->eFinancialYearNext['id']);
			$this->eStructure['eFinancialYear'] = $this->eFinancialYear;
			\structure\Structure::setConnected($this->eStructure);
		}

		return $thrown;

	}

	protected function assertOpened(\Throwable $thrown, string $label): void {
		$this->assertTrue($thrown instanceof \RedirectAction, $label.' : l\'exercice s\'ouvre ('.$this->describeThrown($thrown).')');
	}

	/** Rattache la pièce à la déclaration de l'exercice de sa date, comme son dépôt, ou la dit déclarée par une rectificative. */
	protected function declareEntry(string $hash, bool $isRectified = FALSE): void {

		if($isRectified) {
			\journal\Operation::model()->whereHash($hash)->update(['vatRectifiedAt' => '2026-12-20']);
			return;
		}

		$date = \journal\Operation::model()->whereHash($hash)->getValue('date');
		[$from, $to] = [substr($date, 0, 7).'-01', substr($date, 0, 7).'-31'];

		$eDeclaration = \vat\Declaration::model()->select(['id'])->whereFrom($from)->whereTo($to)->get();

		if($eDeclaration->empty()) {

			// Sans build() ni dépôt : seul le lien de l'écriture à une déclaration déposée se lit ici
			$eDeclaration = new \vat\Declaration([
				'from' => $from,
				'to' => $to,
				'limit' => '2027-01-20',
				'status' => \vat\Declaration::DECLARED,
				'cerfa' => \vat\Declaration::CA3,
				'financialYear' => $this->eFinancialYear,
				'declaredAt' => '2027-01-15 10:00:00',
			]);

			\vat\Declaration::model()->insert($eDeclaration);

		}

		\journal\Operation::model()->whereHash($hash)->update(['vatDeclaration' => $eDeclaration]);

	}

	/** Relie la taxe écrite avant sa base à la ligne qui la suit, ce que la saisie ne sait pas faire. */
	protected function linkTaxBeforeItsBase(): void {

		$cOperation = \journal\Operation::model()->select(['id', 'accountLabel', 'operation'])->whereDate(self::DECEMBER)->sort(['id' => SORT_ASC])->getCollection();
		$eOperationTax = $cOperation->find(fn($eOperation) => $eOperation['accountLabel'] === '44571000' and $eOperation['operation']->empty())->first();
		$eOperationTax['operation'] = $cOperation->find(fn($eOperation) => $eOperation['id'] > $eOperationTax['id'])->first();

		\journal\OperationLib::update($eOperationTax, ['operation']);

	}

	protected function writeSale(string $date, float $base): string {
		return $this->write($date, [['7011', -$base, ['vatRate' => 20.0]], ['44571', -$base * 0.2, ['base' => 0]], ['411', $base * 1.2]]);
	}

	protected function writePurchase(string $date, float $base): string {
		return $this->write($date, [['6011', $base, ['vatRate' => 20.0]], ['44566', $base * 0.2, ['base' => 0]], ['401', -$base * 1.2]]);
	}

	/** Une pièce, une ligne par compte et montant signé, débit positif. `base` désigne la ligne que la taxe suit. */
	protected function write(string $date, array $lines): string {

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);
		$cOperation = new \Collection();

		foreach($lines as $key => $line) {

			[$class, $amount] = $line;
			$values = $line[2] ?? [];

			if(array_key_exists('base', $values)) {
				$values['operation'] = $cOperation[$values['base']]['id'];
				unset($values['base']);
			}

			$cOperation[$key] = \journal\OperationLib::createFromValues($values + [
				'vatRule' => NULL,
				'financialYear' => $this->eFinancialYear['id'],
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'date' => $date,
				'description' => 'Décor du '.$date,
				'amount' => abs($amount),
				'type' => ($amount > 0) ? \journal\Operation::DEBIT : \journal\Operation::CREDIT,
				'hash' => $hash,
			]);

		}

		return $hash;

	}

	protected function field(string $field, string $cerfa): float {

		$period = ($cerfa === \vat\Declaration::CA3) ? [self::OPENING, '2027-01-31'] : [self::OPENING, '2027-12-31'];

		return round((float)(\vat\VatLib::getVatDataDeclaration($this->eStructure, $this->eFinancialYear, \vat\VatLib::getSearchForPeriod(...$period), precision: 2)[$field] ?? 0.0), 2);

	}

	protected function assertField(float $expected, string $field, string $cerfa, string $label): void {
		$this->assertEquals($expected, $this->field($field, $cerfa), $cerfa.', '.$label.', case '.$field);
	}

	/** La TVA nette de la première période : due au total moins déduite au total, l'avoir du 3517-AGR passant par la ligne 14. */
	protected function assertVat(float $expected, string $cerfa, string $label, float $tolerance = 0.0): void {

		$net = round($this->field('8900', $cerfa) - $this->field('0705', $cerfa), 2);

		$this->assertTrue(abs(round($net - $expected, 2)) <= $tolerance, $cerfa.', '.$label.', TVA nette attendue '.$expected.', lue '.$net);

	}

	/** Chaque formulaire repart d'une base sans écriture ni déclaration, la transaction du précédent annulée. */
	protected function eachForm(\Closure $case): void {

		foreach(array_keys(self::FORMS) as $cerfa) {
			$this->restart(FinancialYear::ACCOUNTING, TRUE, $cerfa, FinancialYear::ACCRUAL);
			$case($cerfa);
		}

	}

	protected function restart(string $accountingMode, bool $hasVat, string $cerfa, string $accountingType): void {

		$this->tearDown();
		$this->setUp();

		$this->setClock('2026-09-05 10:00:00');
		$this->setRegime($accountingMode, $hasVat, \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL);

		[$vatSystem, $vatFrequency] = self::FORMS[$cerfa];

		// Par le modèle : l'écran ne change pas le régime d'un exercice qui a déjà ses déclarations
		FinancialYear::model()->update($this->eFinancialYear, ['vatSystem' => $vatSystem, 'vatFrequency' => $vatFrequency, 'accountingType' => $accountingType]);
		FinancialYearLib::deleteCache($this->eStructure);
		$this->eFinancialYear = FinancialYearLib::getById($this->eFinancialYear['id']);

		// La structure entière : les déclarations lisent son pays, la liquidation son plan de comptes
		$this->eStructure = \structure\StructureLib::getById(static::STRUCTURE);
		$this->eStructure['eFinancialYear'] = $this->eFinancialYear;
		\structure\Structure::setConnected($this->eStructure);

		// Les périodes du cas sont les seules : une déclaration du décor en serait la précédente
		\vat\DeclarationHistory::model()->whereId('!=', NULL)->delete();
		\vat\Declaration::model()->whereId('!=', NULL)->delete();

		$this->assertDecorPresent(\journal\Operation::model()->whereDate('>=', '2026-07-01')->count() === 0, 'aucune écriture depuis juillet 2026');

	}

}
