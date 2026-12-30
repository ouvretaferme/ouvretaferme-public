<?php
namespace taxReturn;

/**
 * La période que déclare une liasse (PeriodLib), aux trois formulaires : l'ouverture se corrige sans exercice
 * précédent, la clôture sans exercice suivant, chacune dans son mois, et la date corrigée va dans la photo, dans
 * l'impôt, dans le premier acompte de l'exercice suivant et dans l'exonération des petites entreprises, recettes et
 * années d'activité. Les montants de l'impôt lui-même sont dans CorporateTax, et ce qui part aux impôts dans
 * `edi/TaxReturnPeriod`.
 *
 * Décor : F5 (`FixtureLib`), dont l'exercice 2025 n'a pas de précédent, 2026 a ses deux voisins et 2027 n'a pas de
 * suivant ni d'écriture. Les années d'activité se jugent sur 2026, devenu le dernier (`getLastFinancialYear()`). Tout
 * s'écrit dans la transaction d'AccountingTest, les saisies par `build()` puis `EntryLib::saveCase()`, comme la page
 * `:doUpdateCase`. La page elle-même ne se joue pas ici : la liasse ne s'ouvre qu'aux structures de
 * FinancialYearSetting::TAX_RETURN_STRUCTURE_BETA, qui ne nomme aucune structure de test. Ni la tenue de l'exercice ni
 * l'assujettissement à la TVA n'entrent dans ces règles : rien ne passe par `eachRegime()`.
 *
 * Pas de cas pour l'exercice que son activité annexe fait passer à l'impôt sur les sociétés, dont
 * `getByFinancialYears()` lit la correction sur la 2065 : F5 n'est pas dans la bêta de l'activité annexe.
 *
 * Lancement : dev/test package=taxReturn file=Period
 */
class PeriodTest extends \journal\MicroBookFixtureTest {

	const STRUCTURE = \structure\FixtureLib::F5;

	const DESCRIPTION = 'Écriture du décor de la période déclarée';

	const CLASS_AGRICULTURAL = '70111';

	const FORMS = [TaxReturnLib::FORM_2139, TaxReturnLib::FORM_2065_2033, TaxReturnLib::FORM_2143];

	/** Une saisie porte son auteur, et le CLI n'a personne de connecté. */
	public function setUp(): void {

		parent::setUp();

		\user\ConnectionLib::setOnline($this->getAdministrator());

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline(new \user\User());

		parent::tearDown();

	}

	/** Une date entre deux exercices se recopie, une date au bord de la vie de la structure se corrige. */
	public function testWhichDatesAreEditable(): void {

		$expected = [
			'2025' => [ResultLib::PRECOMPUTED, ResultLib::COPIED],
			'2026' => [ResultLib::COPIED, ResultLib::COPIED],
			'2027' => [ResultLib::COPIED, ResultLib::PRECOMPUTED],
		];

		foreach($expected as $year => $natures) {

			$eFinancialYear = $this->financialYearByYear((string)$year);

			foreach(self::FORMS as $form) {
				$this->assertEquals($natures, array_column($this->getPeriodCases($form, $eFinancialYear), 'nature'), $year.', '.$form.' : l\'ouverture puis la clôture');
			}

		}

	}

	/** Une saisie d'avant la création de l'exercice voisin reste en base, et la liasse n'en tient plus compte. */
	public function testAnEntryBetweenTwoExercisesIsIgnored(): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		foreach(self::FORMS as $form) {

			$this->saveBeforeNeighbours($eFinancialYear, [PeriodLib::CODES[$form]['startDate'] => '2026-01-15', PeriodLib::CODES[$form]['endDate'] => '2026-12-10']);

			$this->assertEquals(2, $this->countEntries($eFinancialYear, PeriodLib::CODES[$form]), $form.' : les deux saisies sont en base');

			$taxReturnData = $this->getTaxReturnData($form, $eFinancialYear);

			$this->assertEquals(['startDate' => '2026-01-01', 'endDate' => '2026-12-31'], PeriodLib::getDeclared($form, $taxReturnData), $form.' : la liasse déclare les dates de l\'exercice');
			$this->assertEquals([[], [], [], []], $this->getPeriodGaps($taxReturnData), $form.' : et ne signale rien');

		}

	}

	/** La date corrigée remplace celle de l'exercice à l'écran et dans la photo, et le retour au calcul la rend. */
	public function testTheCorrectedDateIsDeclared(): void {

		$cases = [
			['2025', 'startDate', '2025-01-15', ['startDate' => '2025-01-15', 'endDate' => '2025-12-31'], ['startDate' => '2025-01-01', 'endDate' => '2025-12-31']],
			['2027', 'endDate', '2027-12-10', ['startDate' => '2027-01-01', 'endDate' => '2027-12-10'], ['startDate' => '2027-01-01', 'endDate' => '2027-12-31']],
		];

		foreach($cases as [$year, $property, $date, $declared, $initial]) {

			$eFinancialYear = $this->financialYearByYear($year);

			foreach(self::FORMS as $form) {

				$code = PeriodLib::CODES[$form][$property];

				$this->assertEquals($initial, PeriodLib::getDeclared($form, $this->getTaxReturnData($form, $eFinancialYear)), $form.', '.$property.' : sans saisie, les dates de l\'exercice');

				$this->save($eFinancialYear, $code, $date);

				$photo = DepositLib::getPhoto($this->getStructure(), $eFinancialYear, $form);
				$case = $this->getPeriodCases($form, $eFinancialYear)[$property];

				$this->assertEquals([$date, $initial[$property], TRUE], [$case['value'], $case['computed'], $case['isManual']], $form.', '.$property.' : la date saisie, avec celle qu\'elle remplace');
				$this->assertEquals($declared, PeriodLib::getDeclared($form, $photo['taxReturnData']), $form.', '.$property.' : la liasse déclare la date saisie');

				$eDeposit = new Deposit(['form' => $form, 'photo' => DepositLib::encodePhoto($photo, $form)]);

				EntryLib::reset($eFinancialYear, $code);

				$this->assertEquals($initial, PeriodLib::getDeclared($form, $this->getTaxReturnData($form, $eFinancialYear)), $form.', '.$property.' : revenue au calcul, la date de l\'exercice');
				$this->assertEquals($declared, PeriodLib::getDeclared($form, DepositLib::getFromPhoto($eDeposit)['taxReturnData']), $form.', '.$property.' : et la photo relue garde la date qu\'elle a déclarée');

			}

		}

	}

	/**
	 * L'en-tête du PDF donne la période que sa liasse déclare, comme la page d'envoi : la date corrigée d'un brouillon, et
	 * celle de la photo sur une liasse déposée, que le retour au calcul ne touche plus. L'exercice y garde son nom.
	 */
	public function testThePdfHeaderGivesTheDeclaredPeriod(): void {

		$eFinancialYear = $this->financialYearByYear('2027');
		$eStructure = $this->getStructure();

		$getPeriod = fn(string $endDate): string => s("Exercice {exercice} du {startDate} au {endDate}", [
			'exercice' => '2027',
			'startDate' => \util\DateUi::numeric('2027-01-01', \util\DateUi::DATE),
			'endDate' => \util\DateUi::numeric($endDate, \util\DateUi::DATE),
		]);

		foreach(self::FORMS as $form) {

			$code = PeriodLib::CODES[$form]['endDate'];

			$isInHeader = fn(Deposit $eDepositShown, string $endDate): bool => str_contains(
				new PdfUi()->getHeader($eStructure, $eFinancialYear, PeriodLib::getByDeposit($eFinancialYear, $form, $eDepositShown), $form, $eDepositShown, new \Collection(), '2027-12-31 10:00:00'),
				$getPeriod($endDate)
			);

			$this->assertTrue($isInHeader(new Deposit(), '2027-12-31'), $form.' : sans correction, les dates de l\'exercice');

			$this->save($eFinancialYear, $code, '2027-12-10');
			$this->assertTrue($isInHeader(new Deposit(), '2027-12-10'), $form.' : la clôture corrigée du brouillon');

			// L'état de son envoi aux impôts, que la page pose sur la liasse affichée (`$getDepositShown`, page index)
			$eDeposit = new Deposit([
				'id' => 1,
				'financialYear' => $eFinancialYear,
				'form' => $form,
				'depositedOn' => '2028-05-12',
				'withdrawnAt' => NULL,
				'hasTransmissionPending' => FALSE, 'transmissionSentAt' => NULL, 'transmissionAnsweredAt' => NULL, 'isSentTransmissionRejected' => FALSE,
				'photo' => DepositLib::encodePhoto(DepositLib::getPhoto($eStructure, $eFinancialYear, $form), $form),
			]);

			EntryLib::reset($eFinancialYear, $code);

			$this->assertEquals([TRUE, TRUE], [$isInHeader($eDeposit, '2027-12-10'), $isInHeader(new Deposit(), '2027-12-31')], $form.' : revenue au calcul, la liasse déposée garde la sienne');

		}

	}

	/** Une date se corrige dans son mois, jour exact, et chaque refus a son nom. */
	public function testRefusedDates(): void {

		$cases = [
			['2025', 'startDate', [
				'2025-01-01' => [],
				'2025-01-31' => [],
				'2025-02-01' => ['Entry::text.openingMonth'],
				'2024-12-31' => ['Entry::text.openingMonth'],
				'2024-01-15' => ['Entry::text.openingMonth'],
				'2025-01-32' => ['Entry::text.date'],
				'2025-01-15abc' => ['Entry::text.date'],
				'2025-01-1' => ['Entry::text.date'],
				'2025-01-1a' => ['Entry::text.date'],
			]],
			['2027', 'endDate', [
				'2027-12-01' => [],
				'2027-12-31' => [],
				'2027-11-30' => ['Entry::text.closingMonth'],
				'2028-01-01' => ['Entry::text.closingMonth'],
				'2026-12-15' => ['Entry::text.closingMonth'],
				'2027-12-32' => ['Entry::text.date'],
				'2027-12-15abc' => ['Entry::text.date'],
				'2027-12-1' => ['Entry::text.date'],
				'2027-12-1a' => ['Entry::text.date'],
			]],
		];

		foreach($cases as [$year, $property, $dates]) {

			$eFinancialYear = $this->financialYearByYear($year);

			foreach(self::FORMS as $form) {
				foreach($dates as $date => $fails) {
					$this->assertEquals($fails, $this->getFails($eFinancialYear, PeriodLib::CODES[$form][$property], $date), $form.', '.$property.' au '.$date);
				}
			}

		}

		// Une autre date de la page 1 garde sa règle : la cessation peut tomber dans tout l'exercice, et hors de lui
		$this->assertEquals([], $this->getFails($this->financialYearByYear('2025'), DeclarationLib::CESSATION_DATE, '2025-06-15'), 'la date de cessation n\'a pas de mois imposé');

	}

	/** Une date que fixe un exercice voisin se refuse, même quand elle est bien dans son mois, et le refus a son message. */
	public function testADateFixedByANeighbourIsRefused(): void {

		$cases = [
			['2025', 'endDate', '2025-12-10', 'Entry::text.next'],
			['2026', 'startDate', '2026-01-15', 'Entry::text.previous'],
			['2026', 'endDate', '2026-12-10', 'Entry::text.next'],
			['2027', 'startDate', '2027-01-15', 'Entry::text.previous'],
		];

		foreach($cases as [$year, $property, $date, $fail]) {
			foreach(self::FORMS as $form) {
				$this->assertEquals([$fail], $this->getFails($this->financialYearByYear($year), PeriodLib::CODES[$form][$property], $date), $year.', '.$form.', '.$property);
			}
		}

	}

	/** Dans un exercice d'un seul mois, les deux dates se corrigent dans le même : elles peuvent se rejoindre, pas se croiser. */
	public function testOrderInAOneMonthExercise(): void {

		// L'exercice 2025 raccourci en mémoire : ses saisies s'écrivent sous son identifiant
		$eFinancialYear = clone $this->financialYearByYear('2025');
		$eFinancialYear['endDate'] = '2025-01-31';

		foreach(self::FORMS as $form) {

			['startDate' => $start, 'endDate' => $end] = PeriodLib::CODES[$form];

			$this->assertEquals([], $this->getFails($eFinancialYear, $start, '2025-01-31'), $form.' : sans clôture saisie, l\'ouverture se compare à celle de l\'exercice');

			$this->save($eFinancialYear, $end, '2025-01-20');

			$this->assertEquals(['Entry::text.order'], $this->getFails($eFinancialYear, $start, '2025-01-21'), $form.' : l\'ouverture après la clôture saisie');
			$this->assertEquals([], $this->getFails($eFinancialYear, $start, '2025-01-20'), $form.' : le même jour');

			$this->save($eFinancialYear, $start, '2025-01-10');

			$this->assertEquals(['Entry::text.order'], $this->getFails($eFinancialYear, $end, '2025-01-09'), $form.' : la clôture avant l\'ouverture saisie');
			$this->assertEquals([], $this->getFails($eFinancialYear, $end, '2025-01-10'), $form.' : le même jour');

		}

	}

	/**
	 * Une date saisie se compare à l'autre telle que la liasse la lit : une saisie hors du mois, ou que fixe désormais un
	 * exercice voisin, reste en base sans plus rien refuser.
	 */
	public function testAnIgnoredDateDoesNotBlockTheOther(): void {

		$eFinancialYear2026 = $this->financialYearByYear('2026');

		$eFinancialYear = clone $this->financialYearByYear('2025');
		$eFinancialYear['endDate'] = '2025-01-31';

		// L'exercice commençait en mars le jour de la première saisie
		$eFinancialYearBefore = clone $eFinancialYear;
		$eFinancialYearBefore['startDate'] = '2025-03-01';

		foreach(self::FORMS as $form) {

			['startDate' => $start, 'endDate' => $end] = PeriodLib::CODES[$form];

			$this->save($eFinancialYearBefore, $start, '2025-03-15');
			$this->assertEquals([], $this->getFails($eFinancialYear, $end, '2025-01-20'), $form.' : une ouverture saisie hors du mois ne refuse pas la clôture');

			EntryLib::reset($eFinancialYear, $start);

			$this->save($eFinancialYear, $end, '2025-01-10');
			$this->assertEquals(['Entry::text.order'], $this->getFails($eFinancialYear, $start, '2025-01-20'), $form.' : la clôture saisie, sans exercice suivant');

		}

		$this->updateFinancialYear($eFinancialYear2026, ['startDate' => '2025-02-01']);

		foreach(self::FORMS as $form) {
			$this->assertEquals([], $this->getFails($eFinancialYear, PeriodLib::CODES[$form]['startDate'], '2025-01-20'), $form.' : la même clôture, que l\'exercice suivant fixe désormais');
		}

	}

	/**
	 * Deux dates qui se croisent bloquent le dépôt, l'impôt se calcule sur l'exercice, et l'une comme l'autre se corrige
	 * encore. Le mois de mars 2027 donne un douzième de 42 500 €, soit 3 542 €.
	 */
	public function testCrossedDatesBlock(): void {

		$this->updateFinancialYear($this->financialYearByYear('2027'), ['startDate' => '2027-03-01', 'endDate' => '2027-03-31']);
		$eFinancialYear = $this->financialYearByYear('2027');

		// Deux enregistrements simultanés ne se voient pas : la clôture s'enregistre sous un exercice de deux mois, où rien ne
		// se compare
		$eFinancialYearLonger = clone $eFinancialYear;
		$eFinancialYearLonger['startDate'] = '2027-02-01';

		// Avant l'ouverture déclarée et après la clôture déclarée : une date croisée ne le dit pas en plus
		$this->createOperation($eFinancialYear, '512', \journal\Operation::DEBIT, 100.0, '2027-03-15');

		foreach(self::FORMS as $form) {

			['startDate' => $start, 'endDate' => $end] = PeriodLib::CODES[$form];

			$this->assertEquals([], $this->findControls($this->getTaxReturnData($form, $eFinancialYear), 'periodOrder'), $form.' : sans saisie, rien ne se croise');

			$this->save($eFinancialYear, $start, '2027-03-20');
			$this->save($eFinancialYearLonger, $end, '2027-03-10');

			$taxReturnData = $this->getTaxReturnData($form, $eFinancialYear);
			$controls = $this->findControls($taxReturnData, 'periodOrder');

			$this->assertEquals([[ControlLib::BLOCKING, $start, ['startDate' => '2027-03-20', 'endDate' => '2027-03-10']]], array_map(fn(array $found) => [$found['level'], $found['case'], $found['gap']], $controls), $form.' : un contrôle bloquant, sur la case de l\'ouverture');
			$this->assertEquals('blocking', DepositLib::getRefusal($eFinancialYear, $controls, TRUE), $form.' : qui refuse le dépôt');
			$this->assertEquals([[], [], [], []], $this->getPeriodGaps($taxReturnData), $form.' : et le seul que les dates lèvent');
			$this->assertTrue(str_contains($this->getControlUi($form)->getPdf($controls, [], FALSE), s("La date d'ouverture ne peut pas suivre la date de clôture.")), $form.' : avec la phrase du refus');

			$cases = array_combine(PeriodLib::CODES[$form], $this->getPeriodCases($form, $eFinancialYear));

			$this->assertEquals(['startDate' => '2027-03-01', 'endDate' => '2027-03-31'], PeriodLib::getComputable($form, PeriodLib::getIdentity($eFinancialYear, new \financialYear\FinancialYear()), $cases), $form.' : les calculs gardent les dates de l\'exercice');

			if($form === TaxReturnLib::FORM_2065_2033) {
				$this->assertEquals(3542, $taxReturnData['corporateTax']['ceiling'], '42 500 € / 12');
			}

			$this->assertEquals(['Entry::text.order'], $this->getFails($eFinancialYear, $start, '2027-03-15'), $form.' : une ouverture encore après la clôture saisie se refuse');
			$this->assertEquals([], $this->getFails($eFinancialYear, $start, '2027-03-05'), $form.' : l\'ouverture se corrige');
			$this->assertEquals([], $this->getFails($eFinancialYear, $end, '2027-03-25'), $form.' : ou la clôture');

		}

	}

	/**
	 * Une saisie d'avant un changement de dates de l'exercice tombe hors de son mois : elle bloque le dépôt, se dit avec
	 * ses deux dates, et l'impôt se calcule sur la date de l'exercice.
	 */
	public function testADateOutOfTheMonthBlocks(): void {

		$cases = [
			['2025', 'startDate', '2025-03-01', '2025-03-15', 'openingDate', '2025-01-01'],
			['2027', 'endDate', '2027-10-31', '2027-10-15', 'closingDate', '2027-12-31'],
		];

		foreach($cases as [$year, $property, $before, $date, $control, $limit]) {

			$eFinancialYear = $this->financialYearByYear($year);

			// La date qu'avait l'exercice le jour de la saisie
			$eFinancialYearBefore = clone $eFinancialYear;
			$eFinancialYearBefore[$property] = $before;

			foreach(self::FORMS as $form) {

				$code = PeriodLib::CODES[$form][$property];

				$this->assertEquals([], $this->findControls($this->getTaxReturnData($form, $eFinancialYear), $control), $form.' : sans saisie, aucun contrôle '.$control);

				$this->save($eFinancialYearBefore, $code, $date);

				$taxReturnData = $this->getTaxReturnData($form, $eFinancialYear);
				$controls = $this->findControls($taxReturnData, $control);

				$this->assertEquals([[ControlLib::BLOCKING, $code, ['date' => $date, 'limit' => $limit]]], array_map(fn(array $found) => [$found['level'], $found['case'], $found['gap']], $controls), $form.' : '.$control.' bloque sur sa case, avec les deux dates');
				$this->assertEquals('blocking', DepositLib::getRefusal($eFinancialYear, $controls, TRUE), $form.' : et refuse le dépôt');
				$this->assertEquals([], array_merge($taxReturnData['gaps']['openingOperations'], $taxReturnData['gaps']['closingOperations']), $form.' : sans le dire une seconde fois par les écritures');
				$this->assertEquals([[], []], [$this->findControls($taxReturnData, 'openingPeriod'), $this->findControls($taxReturnData, 'closingPeriod')], $form.' : ni demander si l\'activité a commencé ou cessé à cette date, qui est à corriger');

				$text = $this->getControlUi($form)->getPdf($controls, [], FALSE);

				$this->assertEquals([TRUE, TRUE], [str_contains($text, \util\DateUi::numeric($date, \util\DateUi::DATE)), str_contains($text, \util\DateUi::numeric($limit, \util\DateUi::DATE))], $form.' : la phrase donne la date déclarée et celle de l\'exercice');

				if($form === TaxReturnLib::FORM_2065_2033) {
					$this->assertEquals(42500, $taxReturnData['corporateTax']['ceiling'], 'le plafond reste celui des douze mois de l\'exercice');
				}

			}

		}

	}

	/**
	 * Une valeur mal formée du bon mois, enregistrée avant que la saisie ne la refuse, bloque le dépôt aux trois
	 * formulaires, et l'impôt se calcule sur la date de l'exercice.
	 */
	public function testAMalformedDateBlocks(): void {

		$cases = [
			['2025', 'startDate', '2025-01-15', 'openingDate', '2025-01-01'],
			['2027', 'endDate', '2027-12-10', 'closingDate', '2027-12-31'],
		];

		foreach($cases as [$year, $property, $date, $control, $limit]) {

			$eFinancialYear = $this->financialYearByYear($year);

			foreach(self::FORMS as $form) {

				$code = PeriodLib::CODES[$form][$property];

				$this->save($eFinancialYear, $code, $date);

				// Hors build(), qui refuse une date mal formée : le cas est celui d'une valeur restée en base
				Entry::model()
					->whereFinancialYear($eFinancialYear)
					->whereCode($code)
					->update(['text' => $date.'abc']);

				$taxReturnData = $this->getTaxReturnData($form, $eFinancialYear);
				$controls = $this->findControls($taxReturnData, $control);

				$this->assertEquals([[ControlLib::BLOCKING, $code, ['date' => $date.'abc', 'limit' => $limit]]], array_map(fn(array $found) => [$found['level'], $found['case'], $found['gap']], $controls), $form.' : '.$control.' bloque sur sa case');
				$this->assertEquals('blocking', DepositLib::getRefusal($eFinancialYear, $controls, TRUE), $form.' : et refuse le dépôt');

				if($form === TaxReturnLib::FORM_2065_2033) {
					$this->assertEquals(42500, $taxReturnData['corporateTax']['ceiling'], 'le plafond reste celui des douze mois de l\'exercice');
				}

			}

		}

	}

	/**
	 * Une date corrigée dit que l'activité a commencé, ou cessé, ce jour-là : la 2139 demande alors de choisir « Oui » à
	 * « Création ou cessation en cours d'année », sans bloquer ni rien choisir. Les deux autres formulaires n'ont pas
	 * cette case.
	 */
	public function testACorrectedDateAsksForTheCreationBox(): void {

		$eStructure = $this->getStructure();

		$corrections = [
			['2025', 'startDate', '2025-01-15', 'openingPeriod', 'closingPeriod', s("L'ouverture est déclarée au {date}, et « Création ou cessation en cours d'année » est à « Non ». Si votre activité a commencé ce jour-là, choisissez « Oui ».", ['date' => \util\DateUi::numeric('2025-01-15', \util\DateUi::DATE)])],
			['2027', 'endDate', '2027-12-10', 'closingPeriod', 'openingPeriod', s("La clôture est déclarée au {date}, et « Création ou cessation en cours d'année » est à « Non ». Si la cessation a eu lieu ce jour-là, choisissez « Oui », puis renseignez « Cessation » et « Date de la cessation ».", ['date' => \util\DateUi::numeric('2027-12-10', \util\DateUi::DATE)])],
		];

		foreach($corrections as [$year, $property, $date, $alert, $alertOther, $sentence]) {

			$eFinancialYear = $this->financialYearByYear($year);

			$getAlerts = fn(string $form): array => array_map(fn(string $code) => count($this->findControls($this->getTaxReturnData($form, $eFinancialYear), $code)), [$alert, $alertOther]);

			$this->assertEquals([0, 0], $getAlerts(TaxReturnLib::FORM_2139), $alert.' : sans correction, rien');

			foreach(self::FORMS as $form) {

				$this->save($eFinancialYear, PeriodLib::CODES[$form][$property], $date);

				$this->assertEquals([($form === TaxReturnLib::FORM_2139) ? 1 : 0, 0], $getAlerts($form), $alert.' : à la 2139 seulement, et pour la date corrigée seulement, '.$form);

			}

			$taxReturnData = $this->getTaxReturnData(TaxReturnLib::FORM_2139, $eFinancialYear);
			$control = first($this->findControls($taxReturnData, $alert));

			$this->assertEquals([ControlLib::ALERT, DeclarationLib::PERIOD, NULL], [$control['level'], $control['case'], $taxReturnData['declaration']['cases'][DeclarationLib::PERIOD]['value']], $alert.' : une alerte sur la case, qui reste décochée');

			$read = function(bool $isWritable) use ($eStructure, $eFinancialYear, $control): string {
				return new ControlUi()->get($eStructure, $eFinancialYear, [$control], FALSE, [], $isWritable);
			};

			// La seconde phrase est le geste : une liasse qui ne se modifie pas ne garde que le constat
			$finding = substr($sentence, 0, strpos($sentence, '.') + 1);

			$this->assertEquals([TRUE, TRUE, FALSE], [str_contains($read(TRUE), $sentence), str_contains($read(FALSE), $finding), str_contains($read(FALSE), $sentence)], $alert.' : la phrase, et son geste à qui modifie la liasse');
			$this->assertTrue(str_contains($read(TRUE), 'href="#tax-return-case-'.DeclarationUi::getBodyCode(DeclarationLib::PERIOD).'"'), $alert.' : la ligne mène à la case');

			$this->tick($eFinancialYear, DeclarationLib::PERIOD);

			$this->assertEquals([0, 0], $getAlerts(TaxReturnLib::FORM_2139), $alert.' : la case cochée, plus rien');

		}

	}

	/** Une écriture d'avant l'ouverture déclarée se signale sans bloquer, à-nouveau compris. */
	public function testAnOperationBeforeTheDeclaredOpening(): void {

		$eFinancialYear = $this->financialYearByYear('2025');

		$this->createOperation($eFinancialYear, '512', \journal\Operation::DEBIT, 100.0, '2025-01-01', isOpening: TRUE);
		$this->createOperation($eFinancialYear, '101', \journal\Operation::CREDIT, 100.0, '2025-01-01', isOpening: TRUE);

		foreach(self::FORMS as $form) {

			$code = PeriodLib::CODES[$form]['startDate'];

			$this->assertEquals([], $this->findControls($this->getTaxReturnData($form, $eFinancialYear), 'openingOperations'), $form.' : une date qui ne se corrige pas ne signale rien');

			$this->save($eFinancialYear, $code, '2025-01-15');

			$controls = $this->findControls($this->getTaxReturnData($form, $eFinancialYear), 'openingOperations');

			$this->assertEquals([[ControlLib::ALERT, $code, ['date' => '2025-01-15', 'operation' => '2025-01-01']]], array_map(fn(array $found) => [$found['level'], $found['case'], $found['gap']], $controls), $form.' : la première écriture est d\'avant l\'ouverture');

			$text = $this->getControlUi($form)->getPdf($controls, [], FALSE);

			$this->assertEquals([TRUE, TRUE], [str_contains($text, \util\DateUi::numeric('2025-01-15', \util\DateUi::DATE)), str_contains($text, \util\DateUi::numeric('2025-01-01', \util\DateUi::DATE))], $form.' : la phrase donne les deux dates');

		}

		// Hors Lib : le cas veut un exercice dont la première écriture suit l'ouverture déclarée, le même jour compris
		\journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->whereDate('<', '2025-01-15')
			->delete();

		$this->createOperation($eFinancialYear, '512', \journal\Operation::DEBIT, 100.0, '2025-01-15');

		$this->assertEquals('2025-01-15', PeriodLib::getOperationDates($eFinancialYear)['first'], 'la première écriture est désormais celle du 15 janvier');

		foreach(self::FORMS as $form) {
			$this->assertEquals([], $this->findControls($this->getTaxReturnData($form, $eFinancialYear), 'openingOperations'), $form.' : une écriture du jour de l\'ouverture ne se signale pas');
		}

	}

	/**
	 * Une écriture d'après la clôture déclarée se signale sans bloquer. Celles que la clôture passe elle-même au dernier
	 * jour de l'exercice ne disent rien, une écriture du même jour que la structure a saisie, si.
	 */
	public function testAnOperationAfterTheDeclaredClosing(): void {

		$eFinancialYear = $this->financialYearByYear('2027');

		$this->assertEquals(['first' => NULL, 'last' => NULL], PeriodLib::getOperationDates($eFinancialYear), 'l\'exercice 2027 de F5 n\'a aucune écriture');

		foreach(self::FORMS as $form) {
			$this->save($eFinancialYear, PeriodLib::CODES[$form]['endDate'], '2027-12-10');
			$this->assertEquals([], $this->getGap($form, $eFinancialYear), $form.' : sans écriture, rien à signaler');
		}

		$this->createOperation($eFinancialYear, '512', \journal\Operation::DEBIT, 100.0, '2027-12-10');
		$this->assertEquals([[], [], []], $this->getGapByForm($eFinancialYear), 'une écriture du jour de la clôture ne se signale pas');

		$letters = [
			\journal\JournalSetting::HASH_LETTER_ASSETS,
			\journal\JournalSetting::HASH_LETTER_DEFERRAL,
			\journal\JournalSetting::HASH_LETTER_INVENTORY,
			\journal\JournalSetting::HASH_LETTER_RECONCILIATION,
			\journal\JournalSetting::HASH_LETTER_ACCRUAL,
			\journal\JournalSetting::HASH_LETTER_SELF_CONSUMPTION,
		];

		foreach($letters as $letter) {
			$this->createOperation($eFinancialYear, '512', \journal\Operation::DEBIT, 100.0, '2027-12-31', hash: \journal\OperationLib::generateHash($letter));
			$this->assertEquals([[], [], []], $this->getGapByForm($eFinancialYear), 'une écriture de la clôture ne se signale pas, lettre '.$letter);
		}

		// Avant le dernier jour, la même lettre est une écriture de l'exercice : une cession porte celle des immobilisations
		$this->createOperation($eFinancialYear, '512', \journal\Operation::DEBIT, 100.0, '2027-12-28', hash: \journal\OperationLib::generateHash(\journal\JournalSetting::HASH_LETTER_ASSETS));
		$gap = ['date' => '2027-12-10', 'operation' => '2027-12-28'];
		$this->assertEquals([$gap, $gap, $gap], $this->getGapByForm($eFinancialYear), 'une écriture d\'immobilisation du 28 décembre se signale');

		// Celles de la clôture la suivent, au 31 : la phrase ne dit pas que l'écriture du 28 est la dernière
		$text = s("Vous déclarez une clôture le {date}, et une écriture de l'exercice est datée du {operation}.", array_map(fn(string $date) => \util\DateUi::numeric($date, \util\DateUi::DATE), $gap));

		foreach(self::FORMS as $form) {
			$controls = $this->findControls($this->getTaxReturnData($form, $eFinancialYear), 'closingOperations');
			$this->assertTrue(str_contains($this->getControlUi($form)->getPdf($controls, [], FALSE), $text), $form.' : la phrase, avec les deux dates');
		}

		$this->createOperation($eFinancialYear, '512', \journal\Operation::DEBIT, 100.0, '2027-12-31');
		$gap = ['date' => '2027-12-10', 'operation' => '2027-12-31'];
		$this->assertEquals([$gap, $gap, $gap], $this->getGapByForm($eFinancialYear), 'une écriture saisie au dernier jour aussi');

		foreach(self::FORMS as $form) {

			$controls = $this->findControls($this->getTaxReturnData($form, $eFinancialYear), 'closingOperations');

			$this->assertEquals([[ControlLib::ALERT, PeriodLib::CODES[$form]['endDate']]], array_map(fn(array $found) => [$found['level'], $found['case']], $controls), $form.' : une alerte, sur la case de la clôture');

		}

	}

	/**
	 * Le plafond du taux réduit et le chiffre d'affaires ramené à douze mois suivent l'ouverture corrigée : du 17 janvier
	 * au 31 décembre, onze mois et demi. L'exercice précédent, que la note du premier acompte nomme, ne bouge pas. Les deux
	 * bases du cadre C1 bougent avec le plafond, et l'écran les reçoit. L'activité commençant ce jour-là, rien n'est dû au
	 * premier acompte : 24 677 € d'impôt font 25 750 € sur douze mois, 6 438 € par quart.
	 */
	public function testTheTaxFollowsTheDeclaredOpening(): void {

		$eFinancialYear = $this->financialYearByYear('2025');

		$this->setSales($eFinancialYear, 115000.0);
		$this->createAssociate($eFinancialYear);

		$taxReturnDataBefore = $this->getTaxReturnData(TaxReturnLib::FORM_2065_2033, $eFinancialYear);

		$this->assertEquals([42500, 115000], [$taxReturnDataBefore['corporateTax']['ceiling'], $taxReturnDataBefore['valueAdded']['turnover']], 'douze mois');

		$this->save($eFinancialYear, Form2065_2026Lib::START, '2025-01-17');

		$taxReturnData = $this->getTaxReturnData(TaxReturnLib::FORM_2065_2033, $eFinancialYear);

		$this->assertEquals(40729, $taxReturnData['corporateTax']['ceiling'], '42 500 € × 11,5 / 12');
		$this->assertEquals(120000, $taxReturnData['valueAdded']['turnover'], '115 000 € × 12 / 11,5');
		$this->assertEquals(['startDate' => '2024-01-01', 'endDate' => '2024-12-31'], $taxReturnData['corporateTax']['previous'], 'l\'exercice précédent finit la veille de l\'exercice, et non de l\'ouverture déclarée');
		$this->assertEquals(['startDate' => '2026-01-01', 'endDate' => '2026-12-31'], $taxReturnData['corporateTax']['next'], 'et un exercice suit');
		$this->assertEquals([CorporateTaxLib::FIRST_UNKNOWN, CorporateTaxLib::FIRST_INCOME_TAX], [$taxReturnDataBefore['corporateTax']['instalments']['first'], $taxReturnData['corporateTax']['instalments']['first']], 'sans correction, rien ne dit ce qu\'était l\'exercice précédent ; corrigée, l\'ouverture dit qu\'il n\'y en a pas');
		$this->assertEquals([0, 12876, 6438, 6438], array_column($taxReturnData['corporateTax']['instalments']['list'], 'amount'), 'rien, deux quarts, puis un quart à chaque échéance');
		$this->assertBasesFollow($taxReturnDataBefore, $taxReturnData, Form2065_2026Lib::START);

	}

	/**
	 * Le premier acompte de 2027 se calcule sur l'impôt que la liasse déposée de 2025 ramène à douze mois, et dit s'il l'a
	 * ramené. La durée est celle de cette liasse : les dates de l'exercice, douze mois, ne disent rien d'une ouverture
	 * corrigée au 17 janvier. 115 000 € de bénéfice font 24 500 € d'impôt sur douze mois, 25 209 € sur dix, 23 438 € sur
	 * quinze et 24 677 € sur onze et demi.
	 */
	public function testTheFirstInstalmentReadsTheMonthsOfThePreviousDeposit(): void {

		$eFinancialYear = $this->financialYearByYear('2026');
		$eFinancialYearPrevious = $this->financialYearByYear('2025');

		foreach([$eFinancialYearPrevious, $eFinancialYear] as $e) {
			$this->setSales($e, 115000.0);
			$this->createAssociate($e);
		}

		// Ouverture de l'exercice, ouverture que sa liasse déclare, impôt sur douze mois, premier acompte du suivant
		$cases = [
			'douze mois' => ['2025-01-01', NULL, 24500, 6125, CorporateTaxLib::FIRST_PREVIOUS],
			'dix mois' => ['2025-03-01', NULL, 30251, 7563, CorporateTaxLib::FIRST_PREVIOUS_PRORATED],
			'quinze mois' => ['2024-10-01', NULL, 18750, 4688, CorporateTaxLib::FIRST_PREVIOUS_PRORATED],
			'douze mois, ouverture corrigée' => ['2025-01-01', '2025-01-17', 25750, 6438, CorporateTaxLib::FIRST_PREVIOUS_PRORATED],
		];

		foreach($cases as $label => [$startDate, $declaredDate, $annual, $amount, $first]) {

			$this->updateFinancialYear($eFinancialYearPrevious, ['startDate' => $startDate, 'incomeTax' => \financialYear\FinancialYear::IS]);
			$eFinancialYearPrevious = \financialYear\FinancialYearLib::getPreviousFinancialYear($eFinancialYear);

			if($declaredDate !== NULL) {
				$this->save($eFinancialYearPrevious, Form2065_2026Lib::START, $declaredDate);
			}

			$photo = DepositLib::getPhoto($this->getStructure(), $eFinancialYearPrevious, TaxReturnLib::FORM_2065_2033);

			$eDeposit = new Deposit([
				'financialYear' => $eFinancialYearPrevious,
				'depositedOn' => \Clock::date(),
				'withdrawnAt' => NULL,
				'photo' => DepositLib::encodePhoto($photo, TaxReturnLib::FORM_2065_2033),
			]);

			// Hors Lib : DepositLib::create() refuse une liasse qui porte un contrôle bloquant, ce que le décor ne garantit pas.
			// La photo est celle que l'écran aurait déposée
			Deposit::model()->insert($eDeposit);

			$taxReturnData = $this->getTaxReturnData(TaxReturnLib::FORM_2065_2033, $eFinancialYear);
			$corporateTax = $taxReturnData['corporateTax'];

			$this->assertEquals(['startDate' => $startDate, 'endDate' => '2025-12-31'], $corporateTax['previous'], $label.' : les dates de l\'exercice précédent, sans la correction');
			$this->assertEquals([$annual, $amount], [$taxReturnData['corporateTaxPrevious'], $corporateTax['instalments']['list'][0]['amount']], $label.' : l\'impôt sur douze mois de sa liasse, dont le premier acompte est le quart');
			$this->assertEquals($first, $corporateTax['instalments']['first'], $label.' : ce que l\'écran dit de cet impôt');

			// Une liasse déposée ne se corrige plus : le cas suivant part d'un brouillon
			DepositLib::withdraw($eDeposit);

		}

	}

	/** Une clôture corrigée est celle d'une liquidation : le solde se paie d'après elle, et aucun exercice ne suit. */
	public function testTheTaxFollowsTheDeclaredClosing(): void {

		$eFinancialYear = $this->financialYearByYear('2027');

		$this->setSales($eFinancialYear, 115000.0);
		$this->createAssociate($eFinancialYear);

		$taxReturnDataBefore = $this->getTaxReturnData(TaxReturnLib::FORM_2065_2033, $eFinancialYear);
		$corporateTax = $taxReturnDataBefore['corporateTax'];

		$this->assertEquals([42500, '2028-05-15', ['startDate' => '2028-01-01', 'endDate' => '2028-12-31']], [$corporateTax['ceiling'], $corporateTax['deadline'], $corporateTax['next']], 'sans correction');

		$this->save($eFinancialYear, Form2065_2026Lib::END, '2027-12-15');

		$taxReturnData = $this->getTaxReturnData(TaxReturnLib::FORM_2065_2033, $eFinancialYear);
		$corporateTax = $taxReturnData['corporateTax'];

		$this->assertEquals([40729, '2028-04-15', NULL, NULL], [$corporateTax['ceiling'], $corporateTax['deadline'], $corporateTax['next'], $corporateTax['instalments']], 'onze mois et demi, un solde au 15 du quatrième mois, ni exercice suivant ni acompte');
		$this->assertBasesFollow($taxReturnDataBefore, $taxReturnData, Form2065_2026Lib::END);

	}

	/**
	 * Un bénéfice de 115 000 € : 42 500 € au taux réduit sur douze mois et 72 500 € au taux normal, puis 40 729 € et
	 * 74 271 € sur onze mois et demi. L'enregistrement de la date renvoie à l'écran toute case qu'elle fait changer.
	 */
	private function assertBasesFollow(array $before, array $after, string $code): void {

		$bases = [Form2065_2026Lib::REDUCED_BASE, Form2065_2026Lib::NORMAL_BASE];
		$read = fn(array $taxReturnData): array => array_map(fn(string $base) => $taxReturnData['form2065']['cases'][$base]['value'], $bases);

		$this->assertEquals([[42500, 72500], [40729, 74271]], [$read($before), $read($after)], $code.' : les deux bases, avant puis après');

		$changed = Form2065_2026Lib::getChanged($before['form2065'], $after['form2065']);

		$this->assertEquals([], array_values(array_diff($changed, Form2065_2026Lib::getDependents($code))), $code.' : et toute case qui change est renvoyée à l\'écran');

	}

	/**
	 * Les recettes moyennes de l'exonération des petites entreprises se ramènent à douze mois sur la période que la liasse
	 * de chaque exercice lu déclare : 115 000 € du 17 janvier au 31 décembre 2025 font 120 000 €.
	 */
	public function testTheExemptionReadsTheDeclaredPeriods(): void {

		$eFinancialYear2025 = $this->setIncomeTax('2025');
		$eFinancialYear2026 = $this->setIncomeTax('2026');

		$this->assertEquals(TaxReturnLib::FORM_2139, TaxReturnLib::getForm($eFinancialYear2025), 'F5 dépose une 2139 pour 2025');

		$this->setSales($eFinancialYear2025, 115000.0);
		$this->setSales($eFinancialYear2026, 60000.0);

		$this->assertEquals(87500.0, $this->getReceipts(), 'sans correction, la moyenne de 115 000 € et 60 000 €');

		$this->save($eFinancialYear2025, Form2065_2026Lib::START, '2025-01-17');
		$this->assertEquals(87500.0, $this->getReceipts(), 'la saisie d\'un formulaire que l\'exercice ne dépose pas ne compte pas');

		$this->saveBeforeNeighbours($eFinancialYear2026, [DeclarationLib::START => '2026-01-17']);
		$this->assertEquals(87500.0, $this->getReceipts(), 'ni celle d\'une date que fixe un exercice voisin');

		$this->save($eFinancialYear2025, DeclarationLib::START, '2025-01-17');
		$this->assertEquals(90000.0, $this->getReceipts(), 'l\'ouverture corrigée de 2025, la moyenne de 120 000 € et 60 000 €');

	}

	/**
	 * Les cinq ans d'activité courent jusqu'à la clôture que la liasse déclare (BOI-BIC-PVMV-40-10-10-20 § 150), que la
	 * fiche du bien lit comme elle. Commencée en 2021, l'activité les a au 31/12/2026 quel que soit son premier jour, et
	 * au 10/12/2026 seulement si elle a commencé au plus tard le 11/12/2021.
	 */
	public function testTheActivityEndsAtTheDeclaredClosing(): void {

		$eFinancialYear = $this->getLastFinancialYear();
		$eStructure = $this->getStructureStartedIn(2021);

		$this->setReceipts();

		$eAsset = $this->sellAsset($eFinancialYear);

		$read = function() use($eStructure, $eAsset): array {

			$eFinancialYearDisposal = \asset\AssetLib::getDisposalFinancialYear($eAsset);

			return array_map(fn(array $exemption) => [$exemption['activity'], $exemption['endDate'], $exemption['limitDate'], $exemption['rate'], $exemption['reason']], [
				'liasse' => ExemptionLib::getSmallBusiness($eStructure, $eFinancialYearDisposal),
				'fiche du bien' => \asset\AssetLib::getFiscalExemption($eStructure, $eFinancialYearDisposal, \asset\AssetLib::getFiscalDisposal($eAsset, $eFinancialYearDisposal)),
			]);

		};

		$met = [TRUE, '2026-12-31', '2022-01-01', 1.0, ExemptionLib::RECEIPTS];
		$this->assertEquals(['liasse' => $met, 'fiche du bien' => $met], $read(), 'au 31/12/2026, la condition est remplie');

		$this->save($eFinancialYear, DeclarationLib::END, '2026-12-10');

		$undecided = [NULL, '2026-12-10', '2021-12-11', NULL, ExemptionLib::ACTIVITY_UNDECIDED];
		$this->assertEquals(['liasse' => $undecided, 'fiche du bien' => $undecided], $read(), 'corrigée au 10/12/2026, elle est à vérifier');

	}

	/** Un exercice civil dont la clôture est corrigée reste civil : les recettes de 2024, sans exercice, se demandent toujours. */
	public function testACorrectedCivilExerciseStillAsksForTheMissingYear(): void {

		$eFinancialYear = $this->getLastFinancialYear();
		$eStructure = $this->getStructureStartedIn(2021);

		$this->deleteIncomes();
		$this->setSales($this->financialYearByYear('2025'), 60000.0);

		$read = fn() => array_intersect_key(ExemptionLib::getSmallBusiness($eStructure, $eFinancialYear), ['endDate' => TRUE, 'yearsMissing' => TRUE, 'receiptsReason' => TRUE]);

		$this->assertEquals(['endDate' => '2026-12-31', 'receiptsReason' => ExemptionLib::RECEIPTS_MISSING, 'yearsMissing' => [2024]], $read(), 'sans correction');

		$this->save($eFinancialYear, DeclarationLib::END, '2026-12-10');

		$this->assertEquals(['endDate' => '2026-12-10', 'receiptsReason' => ExemptionLib::RECEIPTS_MISSING, 'yearsMissing' => [2024]], $read(), 'clôture corrigée');

	}

	/**
	 * Une clôture corrigée refait l'exonération dès l'enregistrement de la case, sur la lecture faite avant d'écrire
	 * comme le fait `:doUpdateCase`, et la photo la garde. Un tracteur de 1 200 € vendu 2 000 € après 179 jours sur cinq
	 * ans, soit 119,33 € d'amortissement, donne une plus-value à court terme de 919,33 €. Un terrain de 1 000 € acheté en
	 * 2023 et vendu 3 000 €, une plus-value à long terme de 2 000 €.
	 */
	public function testTheExemptionIsRedoneAtOnce(): void {

		$eFinancialYear = $this->getLastFinancialYear();
		$eStructure = $this->getStructureStartedIn(2021);

		$this->setReceipts();

		$this->assertEquals([], $this->readTaxReturn(TaxReturnLib::FORM_2139, $eStructure, $eFinancialYear)['exemption'], 'le décor de F5 n\'a aucune cession en 2026');

		$this->sellAsset($eFinancialYear);
		$this->sellLand($eFinancialYear);

		$exempt = [1.0, ExemptionLib::RECEIPTS, '2026-12-31', 919, 2000];
		$undecided = [NULL, ExemptionLib::ACTIVITY_UNDECIDED, '2026-12-10', NULL, NULL];

		// La 2143 laisse saisir en A2 la part exonérée du long terme (Form2143_2026Lib::RESULT_LONG_GAIN_PARTS) : elle ne la
		// déclare pas d'elle-même
		$forms = [
			[TaxReturnLib::FORM_2139, \financialYear\FinancialYear::BA_REEL_SIMPLIFIE, [DeclarationLib::SHORT_EXEMPT => 919, DeclarationLib::LONG_EXEMPT => 2000]],
			[TaxReturnLib::FORM_2143, \financialYear\FinancialYear::BA_REEL_NORMAL, [Form2143_2026Lib::DECLARATION_SHORT_EXEMPT => 919]],
		];

		foreach($forms as [$form, $taxSystem, $declared]) {

			$codesExempt = array_keys($declared);
			$undeclared = array_fill_keys($codesExempt, NULL);

			$this->updateFinancialYear($eFinancialYear, ['taxSystem' => $taxSystem]);
			$eFinancialYear = $this->financialYearByYear('2026');

			$this->assertEquals($form, TaxReturnLib::getForm($eFinancialYear), 'F5 dépose la '.$form);

			$codeEnd = PeriodLib::CODES[$form]['endDate'];

			$before = $this->readTaxReturn($form, $eStructure, $eFinancialYear);
			$this->assertEquals([$exempt, $declared], $this->describeExemption($before, $codesExempt), $form.' : les deux plus-values sont exonérées');

			$this->save($eFinancialYear, $codeEnd, '2026-12-10');

			$after = $this->refreshTaxReturn($form, $eFinancialYear, $before);
			$this->assertEquals([$undecided, $undeclared], $this->describeExemption($after, $codesExempt), $form.' : la clôture enregistrée, l\'exonération est à vérifier');

			if($form === TaxReturnLib::FORM_2139) {

				$cases = $before['declaration']['cases'];
				$changed = array_values(array_filter(array_keys($cases), fn(string $code) => ResultLib::isChanged($cases[$code], $after['declaration']['cases'][$code])));

				$this->assertEquals([], array_values(array_diff([...$codesExempt, DeclarationLib::LONG_GAIN, DeclarationLib::LONG_NET], $changed)), 'les deux cases de l\'exonération, la ligne 7 et son net changent avec la clôture');
				$this->assertEquals([], array_values(array_diff($changed, DeclarationLib::getDependents($codeEnd))), 'et toute case qui change est renvoyée à l\'écran');

			}

			$photo = DepositLib::getPhoto($eStructure, $eFinancialYear, $form);
			$eDeposit = new Deposit(['form' => $form, 'photo' => DepositLib::encodePhoto($photo, $form)]);

			$this->assertEquals([$undecided, $undeclared], $this->describeExemption(DepositLib::getFromPhoto($eDeposit)['taxReturnData'], $codesExempt), $form.' : la photo aussi');
			$this->assertEquals([$form === TaxReturnLib::FORM_2143, FALSE], [array_key_exists('disposalsRegistry', $before), array_key_exists('disposalsRegistry', $photo['taxReturnData'])], $form.' : les cessions du registre, que seule la 2143 garde pour ce calcul, n\'entrent pas dans la photo');

			EntryLib::reset($eFinancialYear, $codeEnd);

			$this->assertEquals([$exempt, $declared], $this->describeExemption($this->refreshTaxReturn($form, $eFinancialYear, $after), $codesExempt), $form.' : revenue au calcul, la clôture rend l\'exonération');

		}

	}

	/** Ce que la liasse dit de l'exonération, puis les plus-values exonérées qu'elle déclare, à court et à long terme. */
	private function describeExemption(array $taxReturnData, array $codesExempt): array {

		$exemption = $taxReturnData['exemption'];

		return [
			[$exemption['rate'], $exemption['reason'], $exemption['endDate'], $exemption['shortExempt'], $exemption['longExempt']],
			array_map(fn(string $code) => $taxReturnData['declaration']['cases'][$code]['value'], array_combine($codesExempt, $codesExempt)),
		];

	}

	private function readTaxReturn(string $form, \structure\Structure $eStructure, \financialYear\FinancialYear $eFinancialYear): array {

		$ancillary = TaxReturnLib::getAncillary($eFinancialYear, \overview\ThresholdLib::getArticle75($eStructure, $eFinancialYear));

		return match($form) {
			TaxReturnLib::FORM_2139 => TaxReturnLib::getData($eStructure, $eFinancialYear, FALSE, $ancillary),
			TaxReturnLib::FORM_2143 => TaxReturnLib::getData2143($eStructure, $eFinancialYear, FALSE, $ancillary),
		};

	}

	private function refreshTaxReturn(string $form, \financialYear\FinancialYear $eFinancialYear, array $taxReturnData): array {

		return match($form) {
			TaxReturnLib::FORM_2139 => TaxReturnLib::refreshEntries($eFinancialYear, $taxReturnData),
			TaxReturnLib::FORM_2143 => TaxReturnLib::refreshEntries2143($eFinancialYear, $taxReturnData),
		};

	}

	/** L'exercice 2026 devenu le dernier de la structure : sa clôture ne se corrige qu'alors. */
	private function getLastFinancialYear(): \financialYear\FinancialYear {

		// Sans `FinancialYearLib::delete()` : 2027 vient du décor, sans écriture ni document, et la suppression de l'écran
		// n'aurait rien à y relever.
		\financialYear\FinancialYear::model()->delete($this->financialYearByYear('2027'));

		return $this->setIncomeTax('2026');

	}

	/** Le décor de F5 ne dit pas l'impôt de ses exercices, et le formulaire dont l'exonération lit les dates en dépend. */
	private function setIncomeTax(string $year): \financialYear\FinancialYear {

		$this->updateFinancialYear($this->financialYearByYear($year), ['incomeTax' => \financialYear\FinancialYear::IR]);

		return $this->financialYearByYear($year);

	}

	/** Des recettes sous le premier seuil : 60 000 € de ventes en 2025, et 10 000 € saisis pour 2024, sans exercice. */
	private function setReceipts(): void {

		$this->deleteIncomes();
		$this->setSales($this->financialYearByYear('2025'), 60000.0);

		// Sans build() : il vérifierait l'année et le signe des montants que le décor pose lui-même, sans $_POST à valider
		\financialYear\IncomeLib::create(new \financialYear\Income([
			'year' => 2024,
			'incomeCategory' => \financialYear\Income::AGRICULTURAL,
			'amountExcludingVat' => 10000.0,
			'amountIncludingVat' => 11000.0,
			'amountTaxableIncludingVat' => NULL,
			'amountSubsidy' => 0.0,
			'createdBy' => $this->getAdministrator(),
		]));

	}

	/** Hors Lib : le cas veut une année 2024 sans recettes saisies, quel que soit ce que le décor de F5 en garde. */
	private function deleteIncomes(): void {

		\financialYear\Income::model()
			->whereYear(2024)
			->delete();

	}

	/** Un tracteur de 1 200 €, acquis à l'ouverture de l'exercice et vendu 2 000 € le 30/06/2026. */
	private function sellAsset(\financialYear\FinancialYear $eFinancialYear): \asset\Asset {

		$eAsset = \asset\AssetFixtureTest::asset($eFinancialYear, ['description' => 'Tracteur vendu']);

		return $this->dispose($eAsset, '2000');

	}

	/** Un terrain de 1 000 €, détenu depuis plus de deux ans et vendu 3 000 € le même jour. */
	private function sellLand(\financialYear\FinancialYear $eFinancialYear): void {

		$eAsset = \asset\AssetFixtureTest::asset($eFinancialYear, [
			'description' => 'Terrain vendu',
			'accountNumber' => '211',
			'accountLabel' => '21100000',
			'acquisitionDate' => '2023-03-01',
			'startDate' => '2023-03-01',
			'value' => 1000.0,
			'economicMode' => \asset\Asset::WITHOUT,
			'economicDuration' => NULL,
			'fiscalMode' => \asset\Asset::WITHOUT,
			'fiscalDuration' => NULL,
		]);

		$this->dispose($eAsset, '3000');

	}

	private function dispose(\asset\Asset $eAsset, string $amountSold): \asset\Asset {

		\asset\AssetLib::disposeFromInput($eAsset, [
			'endedDate' => '2026-06-30',
			'amountSold' => $amountSold,
			'disposalReason' => \asset\Asset::SALE,
		], sale: FALSE);

		return \asset\AssetLib::getById($eAsset['id']);

	}

	/** Un associé personne physique, à lui seul tout le capital : sans lui, le taux réduit ne se calcule pas. */
	private function createAssociate(\financialYear\FinancialYear $eFinancialYear): void {

		$eAssociate = new Associate(['financialYear' => $eFinancialYear, 'form' => TaxReturnLib::FORM_2065_2033]);

		$fw = new \FailWatch();
		$eAssociate->build(AssociateLib::getPropertiesCreate()($eAssociate), [
			'type' => Associate::NATURAL,
			'title' => Associate::MR,
			'lastName' => 'Dupont',
			'firstNames' => 'Jean-Baptiste',
			'street1' => 'Le Bourg',
			'postcode' => '15130',
			'city' => 'Ytrac',
			'country' => (string)\user\CountryLib::getByCode('FR')['id'],
			'quality' => Associate::MANAGER,
			'capitalShare' => '100',
			'shares' => '500',
			'profitShare' => '100',
		], new \PropertyList('create'));
		$this->assertEquals([], array_column($fw->get(), 1), 'l\'associé du décor se construit');

		AssociateLib::create($eAssociate);

	}

	/** L'année de création se pose en mémoire : seule l'exonération la lit, sur la structure que la page lui passe. */
	private function getStructureStartedIn(int $startedAt): \structure\Structure {

		$eStructure = $this->getStructure();
		$eStructure['startedAt'] = $startedAt;

		return $eStructure;

	}

	private function getReceipts(): ?float {

		$this->eStructure['startedAt'] = 2010;

		return ExemptionLib::getSmallBusiness($this->eStructure, $this->financialYearByYear('2027'))['receipts'];

	}

	/** Les seules écritures de l'exercice : ses ventes. Hors Lib, le décor de F5 en portant d'autres. */
	private function setSales(\financialYear\FinancialYear $eFinancialYear, float $amount): void {

		\journal\Operation::model()
			->whereFinancialYear($eFinancialYear)
			->delete();

		$date = substr($eFinancialYear['startDate'], 0, 4).'-06-01';

		$this->createOperation($eFinancialYear, '512', \journal\Operation::DEBIT, $amount, $date);
		$this->createOperation($eFinancialYear, self::CLASS_AGRICULTURAL, \journal\Operation::CREDIT, $amount, $date);

	}

	private function getTaxReturnData(string $form, \financialYear\FinancialYear $eFinancialYear): array {
		return DepositLib::getPhoto($this->getStructure(), $eFinancialYear, $form)['taxReturnData'];
	}

	/** Les deux cases, l'ouverture puis la clôture, par propriété de l'exercice. */
	private function getPeriodCases(string $form, \financialYear\FinancialYear $eFinancialYear): array {

		$taxReturnData = $this->getTaxReturnData($form, $eFinancialYear);
		$cases = ($form === TaxReturnLib::FORM_2065_2033) ? $taxReturnData['form2065']['cases'] : $taxReturnData['declaration']['cases'];

		return array_map(fn(string $code) => $cases[$code], PeriodLib::CODES[$form]);

	}

	private function getPeriodGaps(array $taxReturnData): array {
		return array_map(fn(string $code) => $taxReturnData['gaps'][$code], ['openingDate', 'closingDate', 'openingOperations', 'closingOperations']);
	}

	private function getGap(string $form, \financialYear\FinancialYear $eFinancialYear): array {
		return $this->getTaxReturnData($form, $eFinancialYear)['gaps']['closingOperations'];
	}

	private function getGapByForm(\financialYear\FinancialYear $eFinancialYear): array {
		return array_map(fn(string $form) => $this->getGap($form, $eFinancialYear), self::FORMS);
	}

	private function findControls(array $taxReturnData, string $code): array {
		return array_values(array_filter($taxReturnData['controls'], fn(array $control) => $control['code'] === $code));
	}

	private function getControlUi(string $form): ControlUi {

		return match($form) {
			TaxReturnLib::FORM_2139 => new ControlUi(),
			TaxReturnLib::FORM_2065_2033 => new Form2033ControlUi(),
			TaxReturnLib::FORM_2143 => new Form2143ControlUi(),
		};

	}

	private function save(\financialYear\FinancialYear $eFinancialYear, string $code, string $date): void {

		$eEntry = new Entry(['financialYear' => $eFinancialYear]);

		$fw = new \FailWatch();
		$eEntry->build(['code', 'text'], ['code' => $code, 'text' => $date]);
		$this->assertEquals([], array_column($fw->get(), 1), $code.' au '.$date.' se construit');

		EntryLib::saveCase($eEntry, $eFinancialYear[PeriodLib::getProperty($code)]);

	}

	private function tick(\financialYear\FinancialYear $eFinancialYear, string $code): void {

		$eEntry = new Entry(['financialYear' => $eFinancialYear]);

		$fw = new \FailWatch();
		$eEntry->build(['code', 'value'], ['code' => $code, 'value' => '1']);
		$this->assertEquals([], array_column($fw->get(), 1), $code.' se coche');

		EntryLib::saveCase($eEntry, NULL);

	}

	/** Des dates enregistrées quand rien ne touchait l'exercice 2026 : ses voisins s'écartent d'un mois, puis reviennent. */
	private function saveBeforeNeighbours(\financialYear\FinancialYear $eFinancialYear, array $dates): void {

		$eFinancialYearPrevious = $this->financialYearByYear('2025');
		$eFinancialYearNext = $this->financialYearByYear('2027');

		$this->updateFinancialYear($eFinancialYearPrevious, ['endDate' => '2025-11-30']);
		$this->updateFinancialYear($eFinancialYearNext, ['startDate' => '2027-02-01']);

		foreach($dates as $code => $date) {
			$this->save($eFinancialYear, $code, $date);
		}

		$this->updateFinancialYear($eFinancialYearPrevious, ['endDate' => '2025-12-31']);
		$this->updateFinancialYear($eFinancialYearNext, ['startDate' => '2027-01-01']);

	}

	private function getFails(\financialYear\FinancialYear $eFinancialYear, string $code, string $date): array {

		$fw = new \FailWatch();
		new Entry(['financialYear' => $eFinancialYear])->build(['code', 'text'], ['code' => $code, 'text' => $date]);

		return array_column($fw->get(), 1);

	}

	private function countEntries(\financialYear\FinancialYear $eFinancialYear, array $codes): int {

		return Entry::model()
			->whereFinancialYear($eFinancialYear)
			->whereCode('IN', array_values($codes))
			->count();

	}

	/** L'identité de la liasse lit le nom, l'adresse et le SIRET, que l'élément d'AccountingTest ne charge pas. */
	private function getStructure(): \structure\Structure {

		return \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(self::STRUCTURE)
			->get();

	}

	private function getAdministrator(): \user\User {

		return \structure\Member::model()
			->select(['user'])
			->join(\structure\Role::model(), 'm1.role = m2.id AND m2.admin = 1')
			->where('m1.structure', $this->eStructure['id'])
			->where('m1.status', \structure\Member::IN)
			->sort(['m1.id' => SORT_ASC])
			->get()['user'];

	}

}
?>
