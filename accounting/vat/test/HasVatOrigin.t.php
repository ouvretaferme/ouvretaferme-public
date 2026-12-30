<?php
namespace vat;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le premier changement de redevabilité de la TVA garde celle d'avant lui, qu'il soit déclaré à l'avance, le jour même ou
 * après : une structure qui n'est plus redevable au 01/01/2027 a encore sa TVA de 2026 à déclarer, et ses ventes de
 * décembre importées en janvier portent encore leur TVA. L'historique reçoit la valeur d'avant depuis la création du
 * compte ou le début du premier exercice, le plus ancien des deux (`ConfigurationHistoryLib::putOrigin()`). Sans exercice,
 * un changement du jour ou du passé n'y pose rien, aucune période n'étant à garder.
 *
 * Le changement se déclare par la page des réglages de TVA, avec les champs que poste son formulaire. Ce qui se juge est
 * l'historique relu en base, les périodes de déclaration que la structure peut ouvrir, et l'import d'une vente.
 *
 * Une structure sans comptabilité est éprouvée dans `base/structure/test/ConfigurationFutureVat.t.php`.
 *
 * Lancement : dev/test package=vat file=HasVatOrigin
 */
class HasVatOriginTest extends \preaccounting\FecFixtureTest {

	use \structure\PageReplayFixture;

	/** Deux exercices ouverts, 2026 et 2027. */
	const STRUCTURE = \structure\FixtureLib::F8;

	private const SIRET = '00000005900014';
	private const VAT_NUMBER = 'FR92000000059';

	/** Un compte créé avant le début du premier exercice, et un compte créé pendant. */
	private const CREATED_BEFORE = '2025-03-14';
	private const CREATED_DURING = '2026-09-28';

	/** Le jour où le changement du 01/01/2027 est déclaré : à l'avance, le jour même, après. */
	private const DECLARED = ['2026-12-10', '2027-01-01', '2027-01-05'];

	private const MONTHS = [
		'2026-01-01|2026-01-31', '2026-02-01|2026-02-28', '2026-03-01|2026-03-31', '2026-04-01|2026-04-30',
		'2026-05-01|2026-05-31', '2026-06-01|2026-06-30', '2026-07-01|2026-07-31', '2026-08-01|2026-08-31',
		'2026-09-01|2026-09-30', '2026-10-01|2026-10-31', '2026-11-01|2026-11-30', '2026-12-01|2026-12-31',
	];

	private const QUARTERS = [
		'2026-01-01|2026-03-31', '2026-04-01|2026-06-30', '2026-07-01|2026-09-30', '2026-10-01|2026-12-31',
	];

	private const YEAR = ['2026-01-01|2026-12-31'];

	/** Les colonnes d'un FEC, dont l'import ne lit ici que la date des écritures. */
	private const FEC_HEADER = 'JournalCode|JournalLib|EcritureNum|EcritureDate|CompteNum|CompteLib|CompAuxNum|CompAuxLib|PieceRef|PieceDate|EcritureLib|Debit|Credit|EcritureLet|DateLet|ValidDate|Montantdevise|Idevise';

	public function setUp(): void {

		parent::setUp();

		$this->assertDecorPresent($this->getFinancialYears()->count() === 2, 'deux exercices sur la structure '.self::STRUCTURE);

	}

	/** Une sortie au 01/01/2027 : toutes les périodes de 2026 restent à déclarer, à chaque fréquence, et aucune de 2027. */
	public function testAnExitKeepsThePeriodsOfTheYearBefore(): void {

		$frequencies = [
			\financialYear\FinancialYear::MONTHLY => self::MONTHS,
			\financialYear\FinancialYear::QUARTERLY => self::QUARTERS,
			\financialYear\FinancialYear::ANNUALLY => self::YEAR,
		];

		foreach($frequencies as $vatFrequency => $periods) {

			foreach([self::CREATED_BEFORE, self::CREATED_DURING] as $createdAt) {

				foreach(self::DECLARED as $day) {

					$label = $vatFrequency.', compte créé le '.$createdAt.', déclarée le '.$day;

					$this->setDecor(TRUE, $createdAt, $vatFrequency);
					$this->setClock($day.' 10:00:00');

					$this->assertEquals($periods, $this->getPeriods('2026'), $label.' : les périodes de 2026, avant la sortie');

					$this->declareHasVat(FALSE, '2027-01-01', $label);

					$this->assertEquals([[min($createdAt, '2026-01-01'), TRUE], ['2027-01-01', FALSE]], $this->getHistory('hasVat'), $label.' : l\'historique garde la redevabilité d\'avant la sortie');
					$this->assertEquals($periods, $this->getPeriods('2026'), $label.' : les périodes de 2026, après la sortie');
					$this->assertEquals([], $this->getPeriods('2027'), $label.' : aucune période en 2027');

				}

			}

		}

	}

	/** Les deux sens sous les deux tenues : la redevabilité lue à chaque date est celle d'avant, puis celle d'après. */
	public function testEachRegimeTheChangeKeepsTheValueBefore(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			foreach([self::CREATED_BEFORE, self::CREATED_DURING] as $createdAt) {

				foreach(self::DECLARED as $day) {

					$label = $accountingMode.', '.json_encode($hasVat).' puis '.json_encode($hasVat === FALSE).', compte créé le '.$createdAt.', déclaré le '.$day;

					$this->setDecor($hasVat, $createdAt, accountingMode: $accountingMode);
					$this->setClock($day.' 10:00:00');

					$this->declareHasVat($hasVat === FALSE, '2027-01-01', $label);

					$this->assertEquals(
						['2026-01-01' => $hasVat, '2026-06-30' => $hasVat, '2026-12-31' => $hasVat, '2027-01-01' => $hasVat === FALSE],
						\structure\ConfigurationLib::getConfigurationForDates($this->eStructure, 'hasVat', ['2026-01-01', '2026-06-30', '2026-12-31', '2027-01-01']),
						$label.' : la redevabilité à chaque date'
					);

					$this->assertEquals(
						[$hasVat ? self::MONTHS : [], $hasVat ? 0 : 12],
						[$this->getPeriods('2026'), count($this->getPeriods('2027'))],
						$label.' : les périodes de 2026, puis le nombre de celles de 2027'
					);

				}

			}

		});

	}

	/** Une sortie en cours d'exercice, déclarée après coup : les mois d'avant elle restent à déclarer, et eux seuls. */
	public function testAnExitDuringTheYearKeepsTheMonthsBefore(): void {

		$this->setDecor(TRUE, self::CREATED_DURING);
		$this->setClock('2026-12-10 10:00:00');

		$this->declareHasVat(FALSE, '2026-07-01', 'sortie au 01/07/2026');

		$this->assertEquals([['2026-01-01', TRUE], ['2026-07-01', FALSE]], $this->getHistory('hasVat'), 'l\'origine est au début de l\'exercice, avant la sortie, quand le compte est créé après elle');
		$this->assertEquals(array_slice(self::MONTHS, 0, 6), $this->getPeriods('2026'), 'janvier à juin');

	}

	/** Rien n'est posé quand le changement est daté de l'origine ou d'avant elle : il est le premier jour de l'historique. */
	public function testAChangeFromTheFirstDayHasNoOrigin(): void {

		foreach(['2026-01-01' => 'du premier jour de l\'exercice', '2025-06-01' => 'd\'avant l\'exercice'] as $effectiveAt => $label) {

			$this->setDecor(TRUE, self::CREATED_DURING);
			$this->setClock('2026-12-10 10:00:00');

			$this->declareHasVat(FALSE, $effectiveAt, 'sortie '.$label);

			$this->assertEquals([[$effectiveAt, FALSE]], $this->getHistory('hasVat'), 'sortie '.$label.' : elle est seule dans l\'historique');

			// Écrasés compris : une origine posée puis écrasée par la sortie resterait à l'écran comme un choix que personne n'a fait
			$this->assertEquals(1, \structure\ConfigurationHistory::model()
				->whereStructure($this->eStructure)
				->whereField('hasVat')
				->count(), 'sortie '.$label.' : aucun choix écrasé');

			$this->assertEquals([], $this->getPeriods('2026'), 'sortie '.$label.' : aucune période en 2026');

		}

	}

	/** Un exercice décalé : l'origine est à son début, et l'annuelle de l'exercice s'arrête à la sortie. */
	public function testAnOffsetFinancialYearStartsTheHistory(): void {

		$this->setDecor(TRUE, '2026-02-10', startDate: '2025-07-01');
		$this->setClock('2027-01-05 10:00:00');

		$this->declareHasVat(FALSE, '2027-01-01', 'exercice décalé');

		$this->assertEquals([['2025-07-01', TRUE], ['2027-01-01', FALSE]], $this->getHistory('hasVat'), 'l\'origine est au début du premier exercice, commencé en 2025');
		$this->assertEquals(self::MONTHS, array_values(array_unique(array_merge($this->getPeriods('2026', 0), $this->getPeriods('2026', 1)))), 'les douze mois de 2026, sur les deux exercices qu\'ils traversent');

	}

	/**
	 * Un exercice ouvert en cours de trimestre : aucun trimestre ne se perd, et le premier commence avec l'exercice, comme
	 * après une réponse à l'accueil comptable (`OnboardingLib::createHasVatHistoryForFirstFinancialYear()`).
	 */
	public function testAnOpeningQuarterStartsWithTheFinancialYear(): void {

		$this->setDecor(TRUE, self::CREATED_DURING, \financialYear\FinancialYear::QUARTERLY, startDate: '2026-02-01');
		$this->setClock('2026-12-10 10:00:00');

		$this->assertEquals(self::QUARTERS, $this->getPeriods('2026'), 'avant la sortie, le trimestre civil entier');

		$this->declareHasVat(FALSE, '2027-01-01', 'exercice ouvert le 01/02/2026');

		$this->assertEquals(['2026-02-01|2026-03-31', ...array_slice(self::QUARTERS, 1)], $this->getPeriods('2026'), 'après la sortie, les quatre trimestres, le premier depuis l\'ouverture');

	}

	/** Une sortie, puis un retour : l'origine ne se pose qu'une fois, et chaque période garde sa valeur. */
	public function testASecondChangeAddsNoOrigin(): void {

		$this->setDecor(TRUE, self::CREATED_DURING);
		$this->setClock('2027-01-05 10:00:00');
		$this->declareHasVat(FALSE, '2027-01-01', 'la sortie');

		$this->setClock('2027-04-02 10:00:00');
		$this->declareHasVat(TRUE, '2027-04-01', 'le retour');

		$this->assertEquals([['2026-01-01', TRUE], ['2027-01-01', FALSE], ['2027-04-01', TRUE]], $this->getHistory('hasVat'), 'une origine et deux changements');
		$this->assertEquals([self::MONTHS, 9], [$this->getPeriods('2026'), count($this->getPeriods('2027'))], 'les douze mois de 2026 et neuf mois de 2027');

	}

	/** La sortie annulée depuis l'historique, à venir ou passée : la structure est redevable comme avant, sans trou. */
	public function testCancelingTheFirstChangeGivesTheValueBack(): void {

		foreach(self::DECLARED as $day) {

			$this->setDecor(TRUE, self::CREATED_DURING);
			$this->setClock($day.' 10:00:00');
			$this->declareHasVat(FALSE, '2027-01-01', 'déclarée le '.$day);

			$thrown = $this->deleteChange('hasVat', '2027-01-01');

			$this->assertTrue($thrown instanceof \ReloadAction, 'déclarée le '.$day.' : l\'annulation passe, lu : '.$this->describeThrown($thrown));
			$this->assertEquals([['2026-01-01', TRUE]], $this->getHistory('hasVat'), 'déclarée le '.$day.' : l\'origine reste seule');
			$this->assertTrue(\structure\ConfigurationLib::readByStructure($this->eStructure)['hasVat'], 'déclarée le '.$day.' : le réglage dit redevable');
			$this->assertEquals([12, 12], [count($this->getPeriods('2026')), count($this->getPeriods('2027'))], 'déclarée le '.$day.' : douze mois en 2026 et en 2027');

		}

	}

	/** L'origine ne se supprime pas tant que le changement la suit : ses périodes ne seraient plus à déclarer. */
	public function testTheOriginStaysWhileAChangeFollows(): void {

		foreach(self::DECLARED as $day) {

			$label = 'déclarée le '.$day;

			$this->setDecor(TRUE, self::CREATED_DURING);
			$this->setClock($day.' 10:00:00');
			$this->declareHasVat(FALSE, '2027-01-01', $label);

			$hasVat = \structure\ConfigurationLib::readByStructure($this->eStructure)['hasVat'];

			$this->assertEquals(['2027-01-01'], $this->getDeletable('hasVat'), $label.' : la corbeille est sur la sortie seule');

			$thrown = $this->deleteChange('hasVat', '2026-01-01');

			$this->assertTrue($thrown instanceof \NotExpectedAction, $label.' : l\'envoi forgé est refusé, lu : '.$this->describeThrown($thrown));
			$this->assertEquals([['2026-01-01', TRUE], ['2027-01-01', FALSE]], $this->getHistory('hasVat'), $label.' : l\'historique n\'a pas bougé');
			$this->assertEquals($hasVat, \structure\ConfigurationLib::readByStructure($this->eStructure)['hasVat'], $label.' : le réglage n\'a pas bougé');
			$this->assertEquals(self::MONTHS, $this->getPeriods('2026'), $label.' : les périodes de 2026');

			$this->deleteChange('hasVat', '2027-01-01');

			$this->assertEquals(['2026-01-01'], $this->getDeletable('hasVat'), $label.' : la sortie supprimée, rien ne suit l\'origine et elle a sa corbeille');

			$thrown = $this->deleteChange('hasVat', '2026-01-01');

			$this->assertTrue($thrown instanceof \ReloadAction, $label.' : l\'origine seule se supprime, lu : '.$this->describeThrown($thrown));
			$this->assertEquals([[], self::MONTHS], [$this->getHistory('hasVat'), $this->getPeriods('2026')], $label.' : sans historique, le réglage vaut pour toutes les dates');

		}

	}

	/** L'exigibilité d'avant son plus ancien choix se déduit : son origine se supprime sans rien perdre. */
	public function testTheOriginOfTheChargeabilityIsDeletable(): void {

		$this->setDecor(TRUE, self::CREATED_DURING, vatChargeability: \structure\Configuration::CASH);
		$this->setClock('2026-12-10 10:00:00');
		$this->declare(['vatChargeability' => \structure\Configuration::DEBIT, 'vatChargeabilityEffectiveAt' => '2027-01-01'], 'les débits au 01/01/2027');

		$this->assertEquals(['2027-01-01', '2026-01-01'], $this->getDeletable('vatChargeability'), 'chaque ligne a sa corbeille');

		$thrown = $this->deleteChange('vatChargeability', '2026-01-01');

		$this->assertTrue($thrown instanceof \ReloadAction, 'la suppression passe, lu : '.$this->describeThrown($thrown));
		$this->assertEquals([['2027-01-01', \structure\Configuration::DEBIT]], $this->getHistory('vatChargeability'), 'le changement reste seul');
		$this->assertEquals(\structure\Configuration::CASH, \structure\ConfigurationLib::getVatChargeabilityByDate($this->eStructure, '2026-06-30'), 'les encaissements se lisent toujours en 2026');

	}

	/**
	 * L'exigibilité d'avant son premier changement est celle qu'il a remplacée, à toutes les dates : un changement du jour
	 * ou du passé n'a pas d'origine à poser. Celui à venir en pose une, d'avant laquelle se lit l'autre valeur : au
	 * début du premier exercice, elle couvre la comptabilité entière.
	 */
	public function testTheChargeabilityIsKnownBeforeItsFirstChange(): void {

		$dates = ['2026-01-01', '2026-06-30', '2026-12-31', '2027-01-01'];
		$ways = [\structure\Configuration::CASH => \structure\Configuration::DEBIT, \structure\Configuration::DEBIT => \structure\Configuration::CASH];

		foreach($ways as $before => $after) {

			foreach(self::DECLARED as $day) {

				$label = $before.' puis '.$after.', déclaré le '.$day;

				$this->setDecor(TRUE, self::CREATED_DURING, vatChargeability: $before);
				$this->setClock($day.' 10:00:00');

				$this->declare(['vatChargeability' => $after, 'vatChargeabilityEffectiveAt' => '2027-01-01'], $label);

				$this->assertEquals(
					($day < '2027-01-01') ? [['2026-01-01', $before], ['2027-01-01', $after]] : [['2027-01-01', $after]],
					$this->getHistory('vatChargeability'),
					$label.' : l\'historique'
				);
				$this->assertEquals(
					array_combine($dates, [$before, $before, $before, $after]),
					\structure\ConfigurationLib::getVatChargeabilityByDates($this->eStructure, $dates),
					$label.' : l\'exigibilité à chaque date'
				);
				$this->assertEquals([], $this->getHistory('hasVat'), $label.' : la redevabilité n\'a pas changé');

			}

		}

	}

	/** Un second changement d'exigibilité daté avant le premier l'écrase : il vaut depuis sa date, et rien n'est posé. */
	public function testAnEarlierChargeabilityChangeReplacesTheFirst(): void {

		$this->setDecor(TRUE, self::CREATED_DURING, vatChargeability: \structure\Configuration::CASH);
		$this->setClock('2026-12-10 10:00:00');

		$this->declare(['vatChargeability' => \structure\Configuration::DEBIT, 'vatChargeabilityEffectiveAt' => '2026-07-01'], 'les débits au 01/07/2026');
		$this->declare(['vatChargeability' => \structure\Configuration::CASH, 'vatChargeabilityEffectiveAt' => '2026-03-01', 'vatChargeabilityHistoryConfirmed' => '1'], 'les encaissements au 01/03/2026');

		$dates = ['2026-03-01', '2026-07-01', '2026-12-31'];

		$this->assertEquals([['2026-03-01', \structure\Configuration::CASH]], $this->getHistory('vatChargeability'), 'le second changement seul');
		$this->assertEquals(array_fill_keys($dates, \structure\Configuration::CASH), \structure\ConfigurationLib::getVatChargeabilityByDates($this->eStructure, $dates), 'les encaissements depuis le 01/03/2026');

	}

	public function testAnAccountingImportAfterTheExitKeepsTheVatOfDecember(): void {
		$this->importDecemberAfterTheExit(\financialYear\FinancialYear::ACCOUNTING);
	}

	public function testACashReceiptsImportAfterTheExitKeepsTheVatOfDecember(): void {
		$this->importDecemberAfterTheExit(\financialYear\FinancialYear::CASH_RECEIPTS);
	}

	/**
	 * Des ventes de décembre 2026 importées en janvier 2027, après la sortie : celles d'avant elle, avec et sans TVA, et une
	 * saisie après elle, qui garde sa TVA. Le mois de décembre se déclare avec les trois.
	 */
	private function importDecemberAfterTheExit(string $accountingMode): void {

		$this->setDecor(TRUE, self::CREATED_DURING, accountingMode: $accountingMode);
		$this->setClock('2026-12-20 10:00:00');
		$this->setAdminOnline();

		$eRegister = $this->getRegister();

		$this->createSaleOfDecember($eRegister, 20.0);
		$this->createSaleOfDecember($eRegister, 0.0);

		$this->setClock('2027-01-05 10:00:00');
		$this->declareHasVat(FALSE, '2027-01-01', 'la sortie');
		$this->setAdminOnline();

		$this->createSaleOfDecember(\cash\RegisterLib::getById($eRegister['id']), 20.0);
		\cash\CashLib::validateUntilDate(\cash\RegisterLib::getById($eRegister['id']), '2026-12-31');

		\preaccounting\ImportLib::do($this->getStructureAccounting(), 'cash', '2026-12-01', \cash\RegisterLib::getById($eRegister['id']));

		$sales = \journal\Operation::model()
			->select('amount', 'vatRule')
			->whereDate('2026-12-15')
			->whereAccountLabel('LIKE', self::ACCOUNT_SALE.'%')
			->sort(['amount' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\journal\Operation $eOperation) => [$eOperation['amount'], $eOperation['vatRule']]);

		$this->assertEquals(
			[[100.0, \journal\Operation::VAT_STD_COLLECTED], [100.0, \journal\Operation::VAT_STD_COLLECTED], [120.0, \journal\Operation::VAT_STD_COLLECTED]],
			$sales,
			'les trois ventes sont taxables, hors taxe quand elles portent leur TVA'
		);

		$this->assertTrue(in_array('2026-12-01|2026-12-31', $this->getPeriods('2026')), 'décembre 2026 se déclare');

		$check = VatLib::getForCheck($this->getStructureAccounting(), VatLib::getSearchForPeriod('2026-12-01', '2026-12-31'));

		$this->assertEquals([200.0, 40.0], [round((float)($check['sales']['20']['amount'] ?? 0), 2), round((float)($check['sales']['20']['tax'] ?? 0), 2)], 'les deux ventes à 20 % et leur TVA sont dans la déclaration de décembre');

	}

	/**
	 * Une facture d'achat d'avant le premier exercice, payée pendant lui et importée une fois la sortie enregistrée. En
	 * trésorerie sa pièce est au jour du paiement, et sa TVA se lit à sa date (`RatioTransactionLib`) : l'origine la couvre
	 * depuis la création du compte, et non depuis le premier exercice seulement.
	 */
	public function testAPurchaseInvoicedBeforeTheFirstYearKeepsItsVat(): void {

		foreach(self::DECLARED as $day) {

			$label = 'sortie déclarée le '.$day;

			$this->setDecor(TRUE, self::CREATED_BEFORE);

			// Hors Lib, comme setDecor() : la tenue en trésorerie, où l'achat entre avec son paiement
			\financialYear\FinancialYear::model()
				->whereId('IN', $this->getFinancialYears())
				->update(['accountingType' => \financialYear\FinancialYear::CASH]);

			$this->setClock('2026-01-12 10:00:00');
			$this->forget();
			$this->setAdminOnline();

			$eInvoicing = $this->createInvoicingIn(120.00, 20.0, ['date' => '2025-12-15']);
			$ePayment = $this->createPaymentOnInvoicing($eInvoicing, 120.00, $this->createCashflowOnBankAccount(\bank\Cashflow::DEBIT, 120.00, 'Virement fournisseur du décor'));

			$this->setClock($day.' 10:00:00');
			$this->declareHasVat(FALSE, '2027-01-01', $label);
			$this->setAdminOnline();

			\preaccounting\ImportLib::do($this->getStructureAccounting(), 'invoicing', '2026-01-01', $this->getRegister(), \invoicing\Invoicing::IN);

			$hash = \payment\PaymentLib::getById($ePayment['id'])['accountingHash'];

			$this->assertDiffer(NULL, $hash, $label.' : le paiement est importé');

			$aggregate = $this->aggregateOperations((string)$hash);

			$this->assertEquals(
				[100.00, 20.00],
				[$this->sumFromClass($aggregate, self::ACCOUNT_PURCHASE), $this->sumFromClass($aggregate, \account\AccountSetting::VAT_BUY_CLASS_ACCOUNT)],
				$label.' : la charge hors taxe et la TVA déductible, lu : '.json_encode($aggregate)
			);

		}

	}

	private function createSaleOfDecember(\cash\Register $eRegister, float $vatRate): void {

		\cash\CashLib::create(new \cash\Cash($this->splitVat(120.00, $vatRate) + [
			'register' => $eRegister,
			'date' => '2026-12-15',
			'source' => \cash\Cash::SELL_MANUAL,
			'type' => \cash\Cash::CREDIT,
			'amountIncludingVat' => 120.00,
			'accountNumber' => self::ACCOUNT_SALE,
			'description' => 'Vente de décembre à '.$vatRate.' %',
		]));

	}

	/** Sans exercice, aucune période n'est à garder : seul un changement à venir donne une origine, à la création du compte. */
	public function testWithoutFinancialYearOnlyAFutureChangeHasAnOrigin(): void {

		$histories = [
			'2026-12-10' => [['2026-09-28', TRUE], ['2027-01-01', FALSE]],
			'2027-01-01' => [['2027-01-01', FALSE]],
			'2027-01-05' => [['2027-01-01', FALSE]],
		];

		foreach($histories as $day => $history) {

			$this->setDecor(TRUE, '2026-09-28');
			$this->deleteFinancialYears();
			$this->setClock($day.' 10:00:00');

			$this->declareHasVat(FALSE, '2027-01-01', 'sans exercice, déclarée le '.$day);

			$this->assertEquals($history, $this->getHistory('hasVat'), 'sans exercice, déclarée le '.$day.' : l\'historique');

		}

	}

	/**
	 * L'accueil de la comptabilité date sa réponse du 1er janvier de l'année, et elle vaut pour le premier exercice même
	 * quand il commence avant (décidé le 2026-09-28), que le compte soit créé avant lui ou pendant.
	 */
	public function testTheAnswerOfTheStartHoldsForTheWholeFirstYear(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			// L'accueil crée un livre des recettes sur l'année du jour : seul l'engagement choisit un exercice plus ancien
			$year = match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => '2026',
				\financialYear\FinancialYear::CASH_RECEIPTS => '2027',
			};

			$label = $accountingMode.', '.json_encode($hasVat === FALSE).' puis '.json_encode($hasVat);

			$this->setDecor($hasVat === FALSE, self::CREATED_DURING);
			$this->deleteFinancialYears();
			$this->setClock('2027-01-05 10:00:00');

			$this->openAccounting($hasVat, '2026', $label, $accountingMode);

			$this->assertEquals([$year.'-01-01'], \financialYear\FinancialYear::model()->getColumn('startDate'), $label.' : le premier exercice');

			$dates = [$year.'-01-01', $year.'-06-30', $year.'-10-15', $year.'-12-31'];

			$this->assertEquals(
				array_fill_keys($dates, $hasVat),
				\structure\ConfigurationLib::getConfigurationForDates($this->eStructure, 'hasVat', $dates),
				$label.' : la réponse vaut pour tout l\'exercice'
			);

		});

	}

	/**
	 * Un changement déclaré avant d'ouvrir la comptabilité ne répond pas pour l'exercice repris ensuite, le réglage remplacé
	 * n'ayant peut-être jamais été choisi : la question est posée, et la réponse vaut pour l'exercice entier, que le compte
	 * soit créé avant lui ou pendant.
	 */
	public function testAnImportedYearIsAskedAfterAChangeWithoutAccounting(): void {

		foreach(['2025-04-10', '2026-05-14'] as $createdAt) {

			foreach([[TRUE, FALSE, []], [FALSE, TRUE, self::MONTHS]] as [$hasVat, $answer, $periods]) {

				$label = 'compte créé le '.$createdAt.', '.json_encode($hasVat).' puis '.json_encode($hasVat === FALSE).', '.json_encode($answer).' pour 2026';

				$this->setDecor($hasVat, $createdAt);
				$this->deleteFinancialYears();
				$this->setClock('2027-01-15 10:00:00');

				$this->declareHasVat($hasVat === FALSE, '2027-01-01', $label);
				$this->openAccounting($hasVat === FALSE, '2027', $label);

				$this->importYear('2026', $answer, $label);

				$this->assertEquals([['2026-01-01', $answer], ['2027-01-01', $hasVat === FALSE]], $this->getHistory('hasVat'), $label.' : l\'historique ne dit que la réponse et le changement');
				$this->assertEquals($periods, $this->getPeriods('2026'), $label.' : les périodes de 2026');

			}

		}

	}

	/**
	 * Une sortie enregistrée à l'avance, sans comptabilité, garde la redevabilité depuis la création du compte. La réponse de
	 * l'accueil, donnée après la sortie, écrit le début du premier exercice sans la retirer : ces mois restent à déclarer.
	 */
	public function testAnExitDeclaredBeforeTheAccountingKeepsItsPeriods(): void {

		$this->setDecor(TRUE, '2026-09-28');
		$this->deleteFinancialYears();
		$this->setClock('2026-12-10 10:00:00');
		$this->declareHasVat(FALSE, '2027-01-01', 'la sortie à venir');

		$this->setClock('2027-01-01 00:05:00');
		\structure\ConfigurationLib::synchronizeHistory();
		$this->forget();

		$this->setClock('2027-01-05 10:00:00');
		$this->openAccounting(FALSE, '2026', 'la comptabilité ouverte après la sortie');

		$this->assertEquals([['2026-01-01', FALSE], ['2026-09-28', TRUE], ['2027-01-01', FALSE]], $this->getHistory('hasVat'), 'l\'historique garde la redevabilité d\'avant la sortie');
		$this->assertEquals(['2026-09-28|2026-09-30', ...array_slice(self::MONTHS, 9)], $this->getPeriods('2026'), 'les périodes depuis la création du compte');

	}

	/** Un choix que la structure a daté elle-même du jour de la création de son compte reste en vigueur après l'accueil. */
	public function testAChoiceDatedFromTheCreationSurvivesTheStart(): void {

		$this->setDecor(TRUE, '2026-09-28');
		$this->deleteFinancialYears();
		$this->setClock('2026-10-15 10:00:00');
		$this->declareHasVat(FALSE, '2026-09-28', 'le choix du 28/09/2026');

		$this->setClock('2027-01-05 10:00:00');
		$this->openAccounting(TRUE, '2026', 'redevable à l\'accueil');

		$this->assertEquals([['2026-01-01', TRUE], ['2026-09-28', FALSE], ['2027-01-01', TRUE]], $this->getHistory('hasVat'), 'le choix du 28/09/2026 est gardé');
		$this->assertEquals(array_slice(self::MONTHS, 0, 9), $this->getPeriods('2026'), 'janvier à septembre');

	}

	public function testAYearImportedAsLiableBeforeTheOriginIsAsked(): void {
		$this->importTheYearBeforeTheOrigin(TRUE);
	}

	public function testAYearImportedAsNotLiableBeforeTheOriginIsAsked(): void {
		$this->importTheYearBeforeTheOrigin(FALSE);
	}

	/** Un exercice importé avant celui où l'origine est posée : sa redevabilité est demandée, et les périodes d'après restent. */
	private function importTheYearBeforeTheOrigin(bool $answer): void {

		$this->setDecor(TRUE, self::CREATED_DURING);
		$this->setClock('2027-01-05 10:00:00');
		$this->declareHasVat(FALSE, '2027-01-01', 'la sortie');

		$this->assertFalse(\financialYear\FinancialYearLib::isHasVatMissing($this->eStructure, $this->getFinancialYears()->first()), 'la redevabilité de 2026 est connue');

		$this->importYear('2025', $answer, 'l\'exercice 2025');

		$this->assertEquals([['2025-01-01', $answer], ['2026-01-01', TRUE], ['2027-01-01', FALSE]], $this->getHistory('hasVat'), 'l\'origine reste en vigueur');
		$this->assertEquals([$answer ? 12 : 0, self::MONTHS], [count($this->getPeriods('2025', 0)), $this->getPeriods('2026', 1)], 'les périodes de 2025, puis celles de 2026');

	}

	/**
	 * Une structure de réglages connus, sans historique. Hors Lib : le décor veut un état que des mois d'usage ont laissé,
	 * et la transaction de la méthode l'emporte.
	 */
	private function setDecor(
		bool $hasVat, string $createdAt, string $vatFrequency = \financialYear\FinancialYear::MONTHLY,
		string $accountingMode = \financialYear\FinancialYear::ACCOUNTING, string $startDate = '2026-01-01',
		string $vatChargeability = \structure\Configuration::CASH
	): void {

		\structure\Structure::model()
			->whereId(self::STRUCTURE)
			->update(['createdAt' => $createdAt.' 12:00:00', 'verifiedCountry' => TRUE, 'siret' => self::SIRET, 'legalName' => 'Le Clos des Monts', 'legalStreet1' => '1 rue du décor', 'legalPostcode' => '63000']);

		\structure\ConfigurationHistory::model()
			->whereStructure($this->eStructure)
			->delete();

		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat, 'vatNumber' => self::VAT_NUMBER, 'vatChargeability' => $vatChargeability, 'vatDebitsOption' => ($vatChargeability === \structure\Configuration::DEBIT)]);

		$start = $startDate;

		foreach($this->getFinancialYears() as $eFinancialYear) {

			$startNext = date('Y-m-d', strtotime($start.' + 1 year'));

			\financialYear\FinancialYear::model()
				->whereId($eFinancialYear)
				->update([
					'startDate' => $start,
					'endDate' => date('Y-m-d', strtotime($startNext.' - 1 day')),
					'accountingMode' => $accountingMode,
					'accountingType' => match($accountingMode) {
						\financialYear\FinancialYear::ACCOUNTING => \financialYear\FinancialYear::ACCRUAL,
						\financialYear\FinancialYear::CASH_RECEIPTS => \financialYear\FinancialYear::CASH,
					},
					'vatSystem' => \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE,
					'vatFrequency' => $vatFrequency,
				]);

			$start = $startNext;

		}

		$this->forget();

	}

	/** L'accueil de la comptabilité, de la réponse sur la structure au premier exercice, qui déclare sa TVA au mois. */
	private function openAccounting(bool $hasVat, string $year, string $label, string $accountingMode = \financialYear\FinancialYear::ACCOUNTING): void {

		$requests = [
			'doOnboardingStructure' => [
				'siret' => self::SIRET,
				'legalName' => 'Le Clos des Monts',
				'legalCity' => 'Clermont-Ferrand',
				'legalCategory' => \structure\StructureSetting::CATEGORIE_EARL,
				'hasVat' => $hasVat ? '1' : '0',
				'hasVatEffectiveAt' => '2027-01-01',
				'vatNumber' => self::VAT_NUMBER,
			],
			'doCreate' => [
				'accountingMode' => $accountingMode,
				'accountingType' => \financialYear\FinancialYear::ACCRUAL,
				'taxSystem' => \financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
				'startDate' => $year.'-01-01',
				'endDate' => $year.'-12-31',
			],
		];

		foreach($requests as $name => $input) {

			$thrown = $this->replayPage('company/public', $name, 'POST', $this->getAdmin(), ['structure' => (string)self::STRUCTURE] + $input);

			$this->forget();

			$this->assertTrue($thrown instanceof \ReloadAction, $label.' : '.$name.' passe, lu : '.$this->describeThrown($thrown));

		}

		$this->setMonthly();

	}

	/**
	 * Un exercice que crée l'import d'un FEC, comme `ImportLib::createLot()` : la question de sa redevabilité, la réponse
	 * écrite dans l'historique, puis l'exercice.
	 */
	private function importYear(string $year, bool $answer, string $label): void {

		$cImport = new \Collection([
			new \financialYear\Import([
				'financialYear' => new \financialYear\FinancialYear(),
				'content' => self::FEC_HEADER."\n".'AC|ACHATS|1|'.$year.'0110|60100000|ACHATS|||F1|'.$year.'0110|Achat de janvier|100,00|0,00|||||',
			]),
		]);

		$this->assertEquals([$year.'-01-01'], array_keys(\financialYear\ImportLib::getLotHasVat($this->eStructure, $cImport)), $label.' : la redevabilité de '.$year.' est demandée');

		$eConfiguration = \structure\ConfigurationLib::readByStructure($this->eStructure);
		$eConfiguration['hasVatOld'] = $eConfiguration['hasVat'];
		$eConfiguration['hasVat'] = $answer;

		\structure\ConfigurationLib::updateHasVatForPeriod($eConfiguration, $year.'-01-01', $year.'-12-31');

		\financialYear\FinancialYearLib::create(new \financialYear\FinancialYear([
			'startDate' => $year.'-01-01',
			'endDate' => $year.'-12-31',
			'status' => \financialYear\FinancialYear::OPEN,
			'taxSystem' => \financialYear\FinancialYear::BA_REEL_SIMPLIFIE,
			'plan' => \financialYear\FinancialYear::AGRICULTURAL,
			'accountingMode' => \financialYear\FinancialYear::ACCOUNTING,
			'accountingType' => \financialYear\FinancialYear::ACCRUAL,
			'legalCategory' => \structure\StructureSetting::CATEGORIE_EARL,
		]));

		$this->setMonthly();

	}

	/** Hors Lib : la fréquence des déclarations se règle sur la page de la TVA, que ces scènes n'ouvrent pas. */
	private function setMonthly(): void {

		\financialYear\FinancialYear::model()
			->whereId('IN', $this->getFinancialYears())
			->update(['vatSystem' => \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, 'vatFrequency' => \financialYear\FinancialYear::MONTHLY]);

		$this->forget();

	}

	/** Hors Lib : le produit ne supprime pas tous les exercices d'une structure, et la transaction de la méthode les rend. */
	private function deleteFinancialYears(): void {

		\financialYear\FinancialYear::model()
			->whereId('IN', $this->getFinancialYears())
			->delete();

		$this->forget();

	}

	private function getFinancialYears(): \Collection {

		return \financialYear\FinancialYear::model()
			->select(\financialYear\FinancialYear::getSelection())
			->sort(['startDate' => SORT_ASC])
			->getCollection();

	}

	/** Les réglages et les exercices se lisent une fois par processus : une écriture au model ne les oublie pas. */
	private function forget(): void {
		\structure\ConfigurationLib::forget($this->eStructure);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);
	}

	private function getAdmin(): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.c.admin@example.org')
			->get();

	}

	private function declareHasVat(bool $hasVat, string $effectiveAt, string $label): void {
		$this->declare(['hasVat' => $hasVat ? '1' : '0', 'hasVatEffectiveAt' => $effectiveAt], $label);
	}

	/** L'envoi du formulaire des réglages de TVA, qui poste tous ses champs, les dates d'effet comprises. */
	private function declare(array $input, string $label): void {

		$eConfiguration = \structure\ConfigurationLib::readByStructure($this->eStructure);
		$vatChargeability = $input['vatChargeability'] ?? $eConfiguration['vatChargeability'];

		$thrown = $this->replayPage('structure/configuration', 'doUpdateVat', 'POST', $this->getAdmin(), $input + [
			'id' => (string)$eConfiguration['id'],
			'hasVat' => $eConfiguration['hasVat'] ? '1' : '0',
			'hasVatEffectiveAt' => '2026-01-01',
			'vatNumber' => self::VAT_NUMBER,
			'vatChargeability' => $vatChargeability,
			'vatChargeabilityEffectiveAt' => '2026-01-01',
			'vatDebitsOption' => ($vatChargeability === \structure\Configuration::DEBIT) ? '1' : '0',
		]);

		$this->forget();

		$this->assertTrue($thrown instanceof \ReloadAction, $label.' : le changement passe, lu : '.$this->describeThrown($thrown));

	}

	private function deleteChange(string $field, string $date): \Throwable {

		$thrown = $this->replayPage('structure/configuration', 'doDeleteVatHistory', 'POST', $this->getAdmin(), [
			'id' => (string)self::STRUCTURE,
			'field' => $field,
			'date' => $date,
		]);

		$this->forget();

		return $thrown;

	}

	/** Les dates des changements que l'écran de l'historique permet de supprimer, du plus récent au plus ancien. */
	private function getDeletable(string $field): array {

		$thrown = $this->replayPage('structure/configuration', 'updateVatHistory', 'GET', $this->getAdmin(), [
			'id' => (string)self::STRUCTURE,
			'field' => $field,
		]);

		$this->forget();

		$this->assertTrue($thrown instanceof \ViewAction, 'l\'historique s\'ouvre, lu : '.$this->describeThrown($thrown));

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

		preg_match_all('/post-date="([0-9-]{10})"/', new \structure\ConfigurationUi()->updateVatHistory($data->eStructure, $data->field, $data->periods)->body, $matches);

		return $matches[1];

	}

	/** L'historique en vigueur, relu en base, du plus ancien au plus récent. */
	private function getHistory(string $field): array {

		return \structure\ConfigurationHistory::model()
			->select('effectiveAt', 'value')
			->whereStructure($this->eStructure)
			->whereField($field)
			->whereOverwrittenBy(NULL)
			->sort(['effectiveAt' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\structure\ConfigurationHistory $eConfigurationHistory) => [$eConfigurationHistory['effectiveAt'], $eConfigurationHistory['value'][$field]]);

	}

	/** Les périodes de l'année que propose l'écran des déclarations d'un exercice, celui de cette année sans précision. */
	private function getPeriods(string $year, ?int $position = NULL): array {

		$cFinancialYear = $this->getFinancialYears();
		$position ??= (int)$year - 2026;

		$periods = array_keys(VatLib::getAllPeriodForDeclaration(\structure\StructureLib::getById(self::STRUCTURE), $cFinancialYear->makeArray(fn(\financialYear\FinancialYear $eFinancialYear) => $eFinancialYear)[$position]));

		return array_values(array_filter($periods, fn(string $period) => str_starts_with($period, $year)));

	}

}
?>
