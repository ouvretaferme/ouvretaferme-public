<?php
namespace vat;

/**
 * Le compte d'une écriture déjà déclarée, corrigé par une nouvelle écriture sur un exercice rouvert ou jamais clos : ce
 * que l'écran de clôture propose (`FinancialYearUi::getAccountGesture()`) ne change aucune case déjà remplie de la
 * déclaration. Une aide passée du 758 au 74 entre en plus en ligne 02 du 3517-AGR, où elle manquait.
 *
 * La nouvelle écriture passe par la saisie (`OperationLib::prepareOperations()`), sans taux et avec la règle hors champ.
 * La règle que propose chaque compte ne suffit pas : au taux 0, un produit passé du 758 au 70 entrerait parmi les
 * opérations non imposables, et sa base serait déclarée deux fois.
 *
 * Test auto-contenu : écrit ses pièces sur une date isolée, dans la transaction annulée de `AccountingTest`.
 *
 * Lancement : dev/test package=vat file=ReopenedCorrection
 */
class ReopenedCorrectionTest extends \account\AccountingTest {

	const DATE = '2026-08-27'; // fenêtre isolée : aucune autre écriture ce jour-là

	const NEXT_PERIOD = ['2026-09-01', '2026-09-30'];

	const CERFAS = [
		Declaration::CA3 => [2026, \financialYear\FinancialYear::REEL_NORMAL, \financialYear\FinancialYear::MONTHLY],
		Declaration::CA12 => [2025, \financialYear\FinancialYear::REEL_SIMPLIFIE, \financialYear\FinancialYear::ANNUALLY],
		Declaration::CA12A => [2026, \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::ANNUALLY],
	];

	// Le plan du décor n'a pas de compte 777, retiré en 2025 : il y est saisi au compte 77, détaillé
	const CLASSES_OUTSIDE_PLAN = ['777' => '77'];

	private bool $ready = FALSE;

	public function init(): void {

		parent::init();

		// Les déclarations lisent le pays, le régime et l'assujettissement : la structure entière.
		$this->eStructure = \structure\Structure::model()->select(\structure\Structure::getSelection())->whereId(static::STRUCTURE)->get();

		$this->ready = (
			$this->financialYear()->notEmpty() and
			\asset\AssetFixtureTest::getUserByStructure($this->eStructure)->notEmpty()
		);

	}

	public function setUp(): void {

		parent::setUp();

		if($this->ready) {
			// Une écriture a pour auteur l'utilisateur connecté, que la ligne de commande n'a pas.
			\user\ConnectionLib::setOnline(\asset\AssetFixtureTest::getUserByStructure($this->eStructure));
		}

	}

	/** Changer le compte sans taxe : la déclaration d'avant reste juste, sur les trois formulaires. */
	public function testCorrectionChangesNoField(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->writeDecor();

		foreach([
			'achat en charge passé en immobilisation' => ['215', '6063'],
			'charge exceptionnelle passée au 658' => ['658', '671'],
			'produit passé du 758 au 70' => ['758', '7011'],
			'vente passée du 70 au 758' => ['7011', '758'],
			'cotisations passées du 645 au 646' => ['646', '645'],
			'quote-part de subvention passée du 777 au 747' => ['777', '747'],
		] as $label => [$debit, $credit]) {

			$before = $this->readFields();

			$this->enter([[$debit, \journal\Operation::DEBIT], [$credit, \journal\Operation::CREDIT]], 500.0, \journal\Operation::VAT_HC);

			$this->assertEquals($before, $this->readFields(), $label.' : aucune case ne change');

		}

	}

	/**
	 * À la première clôture : des écritures qu'une déclaration déposée a prises, sur un exercice jamais clos. Elles ne se
	 * modifient plus, la nouvelle écriture passe, et ni la déclaration déposée ni la suivante, qui reprend toute écriture
	 * libre d'avant sa période, n'y gagnent une case. Avec la règle du compte, la suivante déclarerait la vente deux fois.
	 */
	public function testDeclaredEntryOfANeverClosedYear(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->writeDecor();

		$eDeclaration = $this->createDeclared();

		$cOperation = \journal\Operation::model()
			->select(\journal\Operation::getSelection())
			->whereDate(self::DATE)
			->whereAccountNumber('IN', ['6063', '758'])
			->getCollection();

		$this->assertEquals([NULL, FALSE], [$this->financialYear()['closeDate'], $this->financialYear()->acceptReClose()], 'l\'exercice n\'a jamais été clos');
		$this->assertEquals(['vatDeclaration', 'vatDeclaration'], array_values($cOperation->makeArray(fn(\journal\Operation $eOperation) => $eOperation->getWriteRefusal())), 'l\'achat et la vente déclarés ne se modifient plus');

		$readBoth = fn() => [$this->readFields([$eDeclaration['from'], $eDeclaration['to']]), $this->readFields(self::NEXT_PERIOD)];

		$before = $readBoth();

		$this->assertEquals([200.0, 100.0], [(float)$before[0][Declaration::CA3]['0702'], (float)$before[0][Declaration::CA3]['0207']], 'la déclaration déposée a pris les deux pièces');

		foreach([
			'achat en charge passé en immobilisation' => ['215', '6063'],
			'produit passé du 758 au 70' => ['758', '7011'],
		] as $label => [$debit, $credit]) {

			$this->enter([[$debit, \journal\Operation::DEBIT], [$credit, \journal\Operation::CREDIT]], 500.0, \journal\Operation::VAT_HC);

			$this->assertEquals($before, $readBoth(), $label.' : aucune case ne change, ni dans la déclaration déposée ni dans la suivante');

		}

		$this->enter([['758', \journal\Operation::DEBIT], ['7011', \journal\Operation::CREDIT]], 500.0, NULL);

		[$declared, $next] = $readBoth();

		$this->assertEquals($before[0], $declared, 'la déclaration déposée garde ses écritures');
		$this->assertEquals(500.0, (float)($next[Declaration::CA3]['0033'] ?? 0.0) - (float)($before[1][Declaration::CA3]['0033'] ?? 0.0), 'avec la règle du compte, la suivante déclarerait la vente une seconde fois');

	}

	/** Une aide reçue au 758 manque à la ligne 02 du 3517-AGR. Passée au 74, elle y entre une fois, et nulle part ailleurs. */
	public function testAidEntersTheAgriculturalFormOnce(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->writeDecor();

		$empty = $this->readFields();

		$hash = \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE);

		foreach(['512' => \journal\Operation::DEBIT, '758' => \journal\Operation::CREDIT] as $class => $type) {
			\journal\OperationLib::createFromValues([
				'financialYear' => $this->financialYear()['id'],
				'date' => self::DATE,
				'description' => 'Aide reçue',
				'hash' => $hash,
				'accountNumber' => (string)$class,
				'accountLabel' => \account\AccountLabelLib::pad((string)$class),
				'amount' => 300.0,
				'type' => $type,
				'vatRate' => 0.0,
				'vatRule' => \journal\Operation::VAT_HC,
			]);
		}

		$before = $this->readFields();

		$this->assertEquals($empty, $before, 'reçue au 758, l\'aide n\'entre dans aucune case');

		$this->enter([['758', \journal\Operation::DEBIT], ['74', \journal\Operation::CREDIT]], 300.0, \journal\Operation::VAT_HC);

		$after = $this->readFields();

		foreach([Declaration::CA3, Declaration::CA12] as $cerfa) {
			$this->assertEquals($before[$cerfa], $after[$cerfa], $cerfa.' : aucune case ne change');
		}

		$this->assertEquals(300.0, round((float)($after[Declaration::CA12A]['0033'] ?? 0.0) - (float)($before[Declaration::CA12A]['0033'] ?? 0.0), 2), 'l\'aide entre une fois en ligne 02');

		unset($before[Declaration::CA12A]['0033'], $after[Declaration::CA12A]['0033']);

		$this->assertEquals($before[Declaration::CA12A], $after[Declaration::CA12A], 'aucune autre case du 3517-AGR ne change');

	}

	/** Pourquoi la règle est dite à l'écran : celle que propose le compte 70 déclare la base une seconde fois. */
	public function testAccountRuleDeclaresTheBaseTwice(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->writeDecor();
		$this->enter([['758', \journal\Operation::DEBIT], ['7011', \journal\Operation::CREDIT]], 500.0, NULL);

		$fields = $this->readFields();

		foreach([Declaration::CA3, Declaration::CA12A] as $cerfa) {
			$this->assertEquals(500.0, (float)($fields[$cerfa]['0033'] ?? 0.0), $cerfa.' : la vente déjà déclarée entre aussi parmi les opérations non imposables');
		}

	}

	/** Une TVA récupérée à tort, rendue au crédit du 44552 : la ligne du reversement la prend, la TVA déduite ne change pas. */
	public function testVatDeductedByMistakeIsReversed(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->writeDecor();

		$before = $this->readFields();

		$this->enter([['6063', \journal\Operation::DEBIT], [\account\AccountSetting::VAT_DEDUCTED_TO_REVERSE_CLASS, \journal\Operation::CREDIT]], 200.0, NULL);

		foreach($this->readFields() as $cerfa => $fields) {
			$this->assertEquals([0.0, 200.0], [(float)($before[$cerfa]['0600'] ?? 0.0), (float)($fields['0600'] ?? 0.0)], $cerfa.' : la TVA à rendre est lue');
			$this->assertEquals($before[$cerfa]['0702'], $fields['0702'], $cerfa.' : la TVA déjà déduite reste');
		}

	}

	private function requireDecor(): bool {

		return $this->assertDecorPresent($this->ready, 'un exercice 2026 et un membre sur la structure '.self::STRUCTURE.', que le décor (FixtureLib) pose');

	}

	private function financialYear(): \financialYear\FinancialYear {

		foreach(\financialYear\FinancialYearLib::getAll() as $e) {
			if(str_starts_with($e['startDate'], '2026')) {
				return $e;
			}
		}

		return new \financialYear\FinancialYear();

	}

	/** Un achat de 1 000,00 au 6063 et une vente de 500,00 au 758, à 20 %, payés par la banque. */
	private function writeDecor(): void {

		foreach([
			['6063', \journal\Operation::DEBIT, 1000.0, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT],
			['758', \journal\Operation::CREDIT, 500.0, \account\AccountSetting::VAT_SELL_CLASS_ACCOUNT],
		] as [$class, $type, $amount, $vatClass]) {

			$values = [
				'financialYear' => $this->financialYear()['id'],
				'date' => self::DATE,
				'description' => 'Pièce déclarée',
				'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
				'vatRule' => \journal\Operation::VAT_STD,
			];

			$eOperation = \journal\OperationLib::createFromValues($values + [
				'accountNumber' => $class,
				'accountLabel' => \account\AccountLabelLib::pad($class),
				'amount' => $amount,
				'type' => $type,
				'vatRate' => 20.0,
			]);

			\journal\OperationLib::createFromValues($values + [
				'accountNumber' => $vatClass,
				'accountLabel' => \account\AccountLabelLib::pad($vatClass),
				'amount' => $amount * 0.2,
				'type' => $type,
				'vatRate' => 20.0,
				'operation' => $eOperation['id'],
			]);

			\journal\OperationLib::createFromValues($values + [
				'accountNumber' => '512',
				'accountLabel' => \account\AccountLabelLib::pad('512'),
				'amount' => $amount * 1.2,
				'type' => ($type === \journal\Operation::DEBIT) ? \journal\Operation::CREDIT : \journal\Operation::DEBIT,
				'vatRate' => 0.0,
			]);

		}

	}

	/** Deux lignes sans taux par « Enregistrer une écriture », `$vatRule` à NULL pour laisser la règle que propose le compte. */
	private function enter(array $lines, float $amount, ?string $vatRule): void {

		$input = ['financialYear' => $this->financialYear()['id']];

		foreach($lines as $index => [$class, $type]) {

			$input['date'][$index] = self::DATE;
			$input['accountNumber'][$index] = self::CLASSES_OUTSIDE_PLAN[$class] ?? $class;
			$input['accountLabel'][$index] = \account\AccountLabelLib::pad($class);
			$input['description'][$index] = 'Changement de compte';
			$input['document'][$index] = '';
			$input['thirdParty'][$index] = '';
			$input['type'][$index] = $type;
			$input['amount'][$index] = $amount;
			$input['vatRate'][$index] = 0.0;
			$input['vatValue'][$index] = 0.0;

			if($vatRule !== NULL) {
				$input['vatRule'][$index] = $vatRule;
			}

		}

		$this->assertEquals(count($lines), \journal\OperationLib::prepareOperations($this->eStructure, $input)->count(), 'la saisie écrit deux lignes, sans ligne de TVA');

	}

	/** La déclaration d'août 2026, déposée après avoir pris les écritures du mois par le geste du produit. */
	private function createDeclared(): Declaration {

		$eDeclaration = new Declaration([
			'from' => '2026-08-01',
			'to' => '2026-08-31',
			'limit' => '2026-09-24',
			'status' => Declaration::DRAFT,
			'cerfa' => Declaration::CA3,
			'data' => [],
			'expertMode' => TRUE,
			'accountedWithOperations' => FALSE,
			'financialYear' => $this->financialYear(),
			'createdBy' => \user\ConnectionLib::getOnline(),
			'updatedBy' => \user\ConnectionLib::getOnline(),
		]);

		// Insertion directe : le décor est une déclaration déjà déposée, ses cases enregistrées ne sont pas ce que le cas lit
		Declaration::model()->insert($eDeclaration);

		DeclarationLib::attachOperations($eDeclaration);

		$eDeclaration['status'] = Declaration::DECLARED;
		Declaration::model()->select(['status'])->update($eDeclaration);

		return $eDeclaration;

	}

	/** Les cases non nulles de chaque formulaire, sur la période isolée, ou sur la période de TVA donnée. */
	private function readFields(?array $period = NULL): array {

		[$from, $to] = $period ?? [self::DATE, self::DATE];

		$fields = [];

		foreach(self::CERFAS as $cerfa => [$cerfaYear, $vatSystem, $vatFrequency]) {

			// Le formulaire applicable se lit sur l'exercice : le régime se pose sur une copie, que les appels reçoivent
			$eFinancialYear = clone $this->financialYear();
			$eFinancialYear['vatSystem'] = $vatSystem;
			$eFinancialYear['vatFrequency'] = $vatFrequency;

			$this->eStructure['eFinancialYear'] = $eFinancialYear;

			$data = VatLib::getVatDataDeclaration(
				$this->eStructure, $eFinancialYear,
				($period === NULL) ? new \Search(['minDate' => $from, 'maxDate' => $to, 'financialYear' => new \financialYear\FinancialYear()]) : VatLib::getSearchForPeriod($from, $to),
				precision: 2,
				input: [],
				eDeclaration: new Declaration([
					'from' => $from,
					'to' => $to,
					'cerfa' => $cerfa,
					'refundEvent' => NULL,
					'cerfaYear' => $cerfaYear,
					'data' => [],
					'financialYear' => $eFinancialYear,
				])
			);

			$fields[$cerfa] = array_filter($data, fn($value) => is_numeric($value) and (float)$value !== 0.0);
			ksort($fields[$cerfa]);

		}

		return $fields;

	}

}
?>
