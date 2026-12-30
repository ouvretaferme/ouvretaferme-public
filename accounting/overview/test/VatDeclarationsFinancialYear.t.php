<?php
namespace overview;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La synthèse et les analyses montrent la TVA de l'exercice affiché, et non celle du réglage du jour : une structure qui
 * n'est plus redevable au 01/01/2027 trouve encore en janvier sa déclaration de décembre sur la synthèse de 2026, et celle qui le
 * devient ce jour-là n'a aucune déclaration à faire sur 2026 (`AnalysisLib::hasVat()`).
 *
 * Les deux pages s'ouvrent à leur adresse, et la vue de la synthèse est rendue : ce qui se juge est le titre des déclarations à
 * l'écran, les périodes que la page lui donne, et l'onglet TVA des analyses.
 *
 * L'historique se pose au model, le réglage étant celui du jour regardé : ce que l'écran des réglages de TVA y écrit est éprouvé
 * dans `accounting/vat/test/HasVatOrigin.t.php`.
 *
 * Lancement : dev/test package=overview file=VatDeclarationsFinancialYear
 */
class VatDeclarationsFinancialYearTest extends \account\AccountingTest {

	use \structure\PageReplayFixture;

	/** Deux exercices ouverts, 2026 et 2027. */
	const STRUCTURE = \structure\FixtureLib::F7;

	/** La veille du changement, le jour même, et quand la déclaration de décembre se dépose. */
	private const DAYS = ['2026-12-31', '2027-01-01', '2027-01-20'];

	private const EXIT = ['2026-01-01' => TRUE, '2027-01-01' => FALSE];
	private const ENTRY = ['2026-01-01' => FALSE, '2027-01-01' => TRUE];

	private const MONTHS = ['01-01', '02-01', '03-01', '04-01', '05-01', '06-01', '07-01', '08-01', '09-01', '10-01', '11-01', '12-01'];

	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		$this->eUserInitial = \user\ConnectionLib::getOnline();

		// Les droits que lit la vue sont ceux du membre connecté
		\user\ConnectionLib::setOnline(\user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.c.admin@example.org')
			->get());

		\structure\Structure::model()
			->whereId(self::STRUCTURE)
			->update(['verifiedCountry' => TRUE, 'siret' => '00000005900014', 'legalName' => 'Le Clos des Monts', 'legalStreet1' => '1 rue du décor', 'legalPostcode' => '63000', 'legalCity' => 'Clermont-Ferrand']);

		// La synthèse d'un exercice sans écriture propose de le commencer, et ne liste aucune déclaration
		foreach(['2026', '2027'] as $year) {
			$this->write('70100000', $year.'-03-10', -100.0);
			$this->write('51200000', $year.'-03-10', 100.0);
		}

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);

		parent::tearDown();

		\structure\ConfigurationLib::forget($this->eStructure);

	}

	/** Une sortie au 01/01/2027 : la synthèse de 2026 garde ses déclarations, à chaque fréquence, et celle de 2027 n'en a pas. */
	public function testAnExitKeepsTheDeclarationsOfTheYearBefore(): void {

		$frequencies = [
			\financialYear\FinancialYear::MONTHLY => self::MONTHS,
			\financialYear\FinancialYear::QUARTERLY => ['01-01', '04-01', '07-01', '10-01'],
			\financialYear\FinancialYear::ANNUALLY => ['01-01'],
		];

		foreach($frequencies as $vatFrequency => $periods) {

			foreach(self::DAYS as $day) {

				$this->setDecor($day, self::EXIT, vatFrequency: $vatFrequency);

				$this->assertVat($periods, '2026', $vatFrequency.', regardée le '.$day);
				$this->assertVat(NULL, '2027', $vatFrequency.', regardée le '.$day);

			}

		}

	}

	/** Une entrée au 01/01/2027 : rien à déclarer ni à régler sur 2026, tout sur 2027, même la veille. */
	public function testAnEntryShowsNothingOnTheYearBefore(): void {

		foreach(self::DAYS as $day) {

			$this->setDecor($day, self::ENTRY);

			$this->assertVat(NULL, '2026', 'regardée le '.$day);
			$this->assertVat(self::MONTHS, '2027', 'regardée le '.$day);

			// Sans régime ni fréquence, l'exercice redevable demande de les choisir, celui d'avant non
			$this->setDecor($day, self::ENTRY, vatFrequency: NULL);

			$this->assertVat(NULL, '2026', 'sans réglages, regardée le '.$day);
			$this->assertVat([], '2027', 'sans réglages, regardée le '.$day);

		}

	}

	/** Un changement au 01/07/2026 : l'exercice garde ses déclarations, avant comme après le changement. */
	public function testAChangeDuringTheYearKeepsItsDeclarations(): void {

		foreach(['2026-06-10', '2026-08-10', '2027-01-20'] as $day) {

			$this->setDecor($day, ['2026-01-01' => TRUE, '2026-07-01' => FALSE]);
			$this->assertVat(array_slice(self::MONTHS, 0, 6), '2026', 'sortie, regardée le '.$day);
			$this->assertVat(NULL, '2027', 'sortie, regardée le '.$day);

			$this->setDecor($day, ['2026-01-01' => FALSE, '2026-07-01' => TRUE]);
			$this->assertVat(array_slice(self::MONTHS, 6), '2026', 'entrée, regardée le '.$day);
			$this->assertVat(self::MONTHS, '2027', 'entrée, regardée le '.$day);

		}

	}

	/** Redevable d'avril à septembre seulement, ni au premier ni au dernier jour : ces mois se déclarent, regardés pendant ou après. */
	public function testAYearLiableInItsMiddleKeepsItsDeclarations(): void {

		foreach(['2026-06-15', '2026-10-20', '2027-01-20'] as $day) {

			$this->setDecor($day, ['2026-01-01' => FALSE, '2026-04-01' => TRUE, '2026-10-01' => FALSE]);

			$this->assertVat(array_slice(self::MONTHS, 3, 6), '2026', 'redevable d\'avril à septembre, regardée le '.$day);
			$this->assertVat(NULL, '2027', 'redevable d\'avril à septembre, regardée le '.$day);

		}

	}

	/** Un historique qui commence en cours d'exercice et finit par une sortie avant sa fin : le début est inconnu, la fin est un non. */
	public function testAnUnknownStartBeforeAnExitKeepsItsDeclarations(): void {

		foreach(['2026-11-20', '2026-12-10'] as $day) {

			$this->setDecor($day, ['2026-05-14' => TRUE, '2026-12-01' => FALSE]);

			$this->assertVat(['05-14', ...array_slice(self::MONTHS, 5, 6)], '2026', 'redevable du 14/05 au 30/11, regardée le '.$day);
			$this->assertVat(NULL, '2027', 'redevable du 14/05 au 30/11, regardée le '.$day);

		}

	}

	/** Un exercice de juillet 2026 à juin 2027, et une entrée au 01/01/2027, en son milieu : ses déclarations commencent avec elle. */
	public function testAnOffsetYearStartsItsDeclarationsAtTheEntry(): void {

		foreach(self::DAYS as $day) {

			$this->setDecor($day, ['2026-07-01' => FALSE, '2027-01-01' => TRUE], isOffset: TRUE);

			$data = $this->assertVat([], '2026', 'décalé, regardé le '.$day);

			$this->assertEquals(
				array_map(fn(string $period) => '2027-'.$period, array_slice(self::MONTHS, 0, 6)),
				array_values(array_column($data->allPeriods ?? [], 'from')),
				'exercice décalé, regardé le '.$day.' : janvier à juin 2027, et aucune période d\'avant l\'entrée'
			);

		}

	}

	/** Les deux tenues, redevable en 2026 puis non, et l'inverse. */
	public function testEachRegimeFollowsTheFinancialYear(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat): void {

			$this->setDecor('2027-01-20', $hasVat ? self::EXIT : self::ENTRY, $accountingMode);

			$this->assertVat($hasVat ? self::MONTHS : NULL, '2026', $accountingMode);
			$this->assertVat($hasVat ? NULL : self::MONTHS, '2027', $accountingMode);

		});

	}

	/** Sans changement enregistré, le réglage vaut pour tous les exercices. */
	public function testWithoutHistoryTheSettingHolds(): void {

		foreach([TRUE, FALSE] as $hasVat) {

			$this->setDecor('2027-01-20', [], hasVat: $hasVat);

			foreach(['2026', '2027'] as $year) {
				$this->assertVat($hasVat ? self::MONTHS : NULL, $year, $hasVat ? 'toujours redevable' : 'jamais redevable');
			}

		}

	}

	/** Un exercice d'avant l'historique, dont la redevabilité n'est pas renseignée : ses déclarations déposées restent lisibles. */
	public function testAnUnknownYearKeepsItsDeclaredPeriods(): void {

		$this->setDecor('2027-01-20', ['2027-01-01' => TRUE]);

		// Sans build() : une déclaration déposée avant que l'historique existe, qu'aucun écran ne sait plus créer
		$eDeclaration = new \vat\Declaration([
			'from' => '2026-11-01',
			'to' => '2026-11-30',
			'limit' => '2026-12-19',
			'status' => \vat\Declaration::DECLARED,
			'cerfa' => \vat\Declaration::CA3,
			'financialYear' => $this->financialYearByYear('2026'),
			'declaredAt' => '2026-12-15 10:00:00',
		]);

		\vat\Declaration::model()->insert($eDeclaration);

		$this->assertVat(['11-01'], '2026', 'redevable depuis 2027');

		$this->setDecor('2027-01-20', ['2027-01-01' => FALSE]);

		$this->assertVat(NULL, '2026', 'non redevable depuis 2027');

	}

	/** @param array<string, bool> $history La redevabilité par date d'effet. Le réglage est celui du jour, comme la tâche de nuit le tient. */
	private function setDecor(
		string $day, array $history, string $accountingMode = \financialYear\FinancialYear::ACCOUNTING,
		?string $vatFrequency = \financialYear\FinancialYear::MONTHLY, bool $hasVat = FALSE, bool $isOffset = FALSE
	): void {

		$this->setClock($day.' 10:00:00');

		foreach($history as $effectiveAt => $value) {
			if($effectiveAt <= $day) {
				$hasVat = $value;
			}
		}

		foreach(['2026', '2027'] as $year) {

			$this->applyRegime($this->financialYearByYear($year), $accountingMode, $hasVat);

			// Hors Lib : l'écran du régime de TVA refuse un exercice non redevable, qui a pu le choisir quand il l'était, et le
			// décor veut un exercice de juillet à juin
			\financialYear\FinancialYear::model()
				->whereId($this->financialYearByYear($year))
				->update([
					'startDate' => $isOffset ? $year.'-07-01' : $year.'-01-01',
					'endDate' => $isOffset ? ((int)$year + 1).'-06-30' : $year.'-12-31',
					'vatSystem' => ($vatFrequency === NULL) ? NULL : \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE,
					'vatFrequency' => $vatFrequency,
				]);

		}

		foreach($history as $effectiveAt => $value) {

			$eConfigurationHistory = new \structure\ConfigurationHistory([
				'structure' => $this->eStructure,
				'field' => 'hasVat',
				'value' => ['hasVat' => $value],
				'effectiveAt' => $effectiveAt,
			]);

			\structure\ConfigurationHistory::model()->insert($eConfigurationHistory);

		}

		\structure\ConfigurationLib::forget($this->eStructure);
		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/** @param ?array $periods Le mois et le jour où commence chaque période de l'année, NULL quand la TVA ne se montre pas */
	private function assertVat(?array $periods, string $year, string $label): \stdClass {

		$label = 'exercice '.$year.', '.$label;
		$data = $this->openPage('overview/index', '/@/etats-financiers/', $year, $label);

		$body = $this->renderBody('overview/index', AnalyzeLib::TAB_FINANCIAL_YEAR, $data);

		$this->assertEquals($periods !== NULL, preg_match('/déclarations? de TVA<\/h3>/', $body) === 1, $label.' : le titre des déclarations à l\'écran');

		$this->assertEquals(
			array_map(fn(string $period) => $year.'-'.$period, $periods ?? []),
			array_values(array_filter(array_column($data->allPeriods ?? [], 'from'), fn(string $from) => str_starts_with($from, $year))),
			$label.' : les périodes de l\'année'
		);

		$this->assertEquals($periods !== NULL, in_array(AnalysisLib::TAB_VAT, $this->openPage('overview/analysis', '/@/analyses/comptabilite', $year, $label)->tabs, TRUE), $label.' : l\'onglet TVA des analyses');

		return $data;

	}

	private function openPage(string $request, string $name, string $year, string $label): \stdClass {

		$thrown = $this->replayPage($request, $name, 'GET', \user\ConnectionLib::getOnline(), [
			'financialYear' => (string)$this->financialYearByYear($year)['id'],
			'structure' => (string)self::STRUCTURE,
		]);

		$this->assertTrue($thrown instanceof \ViewAction, $label.' : la page '.$name.' s\'ouvre, lu : '.$this->describeThrown($thrown));

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

	}

	/** Le corps que rend la vue, sans construire le gabarit, comme `\pass\PassFixtureTest::renderView()`. */
	private function renderBody(string $request, string $name, \stdClass $data): string {

		$view = $this->getView($request, $name);

		$template = new \ReflectionMethod(\View::class, 'getTemplate')->invoke($view);
		$template->setData($data);

		$level = ob_get_level();
		$body = '';

		ob_start();

		try {
			new \ReflectionProperty(\View::class, 'callback')->getValue($view)->call($view, $data, $template);
		} finally {

			while(ob_get_level() > $level) {
				$body = ob_get_clean().$body;
			}

		}

		return $body;

	}

	/** Sans build() : la synthèse ne demande qu'un exercice qui a des écritures, sans pièce ni tiers. */
	private function write(string $accountLabel, string $date, float $amount): void {

		$eOperation = new \journal\Operation([
			'accountNumber' => mb_substr($accountLabel, 0, 3),
			'accountLabel' => $accountLabel,
			'date' => $date,
			'occurredAt' => $date,
			'description' => 'Vente du décor',
			'amount' => abs($amount),
			'type' => $amount < 0 ? \journal\Operation::CREDIT : \journal\Operation::DEBIT,
			'financialYear' => $this->financialYearByYear(mb_substr($date, 0, 4)),
			'hash' => \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_WRITE),
		]);

		\journal\Operation::model()->insert($eOperation);

	}

}
?>
