<?php
namespace financialYear;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Les dates d'un exercice se modifient tant que rien n'a été produit pour sa période.
 *
 * Le panneau « Modifier un exercice comptable » affichait les dates modifiables sur un exercice sans
 * écriture, mais elles ne figuraient plus dans getPropertiesUpdate() depuis le 02/02/2026 : la
 * saisie était ignorée et le bandeau de succès s'affichait quand même (sur le second exercice d'une structure,
 * signalé le 05/10/2026). Arbitrages du 05/10/2026 :
 * - les dates sont modifiables tant que l'exercice n'a ni écriture, ni déclaration ou option de TVA,
 *   ni calcul sur les immobilisations, ni import FEC en cours, ni élément de clôture ;
 * - seul un bord libre bouge : le début quand aucun exercice ne finit la veille, la fin quand aucun
 *   ne commence le lendemain, et le voisin n'est jamais touché ;
 * - un exercice ouvert garde ses dates modifiables, ses documents déjà produits sont refaits.
 *
 * Au réel simplifié de TVA, le début ne passe pas après le 31/12/2026 (vat\VatSetting::SIMPLIFIED_END), dernier jour où
 * un exercice peut s'ouvrir à ce régime. Ce cas se joue par la page du panneau, `financialYear/index:doUpdate`.
 *
 * Les exercices du test sont posés à partir de 2041, loin de tout exercice réel de la structure de
 * référence, sauf ceux de la fin du réel simplifié, à qui ces exercices laissent la place.
 *
 * Lancement : dev/test package=financialYear file=DatesUpdate
 */
class DatesUpdateTest extends \account\AccountingTest {

	use \structure\PageReplayFixture;

	private function createFinancialYear(string $startDate, string $endDate, string $taxSystem = FinancialYear::BA_REEL_NORMAL, string $accountingMode = FinancialYear::ACCOUNTING): FinancialYear {

		\structure\Structure::setConnected(\structure\StructureLib::getById(self::STRUCTURE));
		\user\ConnectionLib::setOnline(new \user\User(['id' => 1]));

		$eFinancialYear = new FinancialYear([
			'startDate' => $startDate,
			'endDate' => $endDate,
			'status' => FinancialYear::OPEN,
			'taxSystem' => $taxSystem,
			'plan' => FinancialYear::AGRICULTURAL,
			'accountingType' => match($accountingMode) {
				FinancialYear::CASH_RECEIPTS => FinancialYear::CASH,
				FinancialYear::ACCOUNTING => FinancialYear::ACCRUAL,
			},
			'accountingMode' => $accountingMode,
			'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL,
		]);

		FinancialYearLib::create($eFinancialYear);

		return $this->reload($eFinancialYear);

	}

	private function reload(FinancialYear $eFinancialYear): FinancialYear {

		$eFinancialYear = FinancialYearLib::getById($eFinancialYear['id']);
		$eFinancialYear['nOperation'] = 0;
		$eFinancialYear['eOld'] = clone $eFinancialYear;

		return $eFinancialYear;

	}

	/** Le chemin du panneau : la liste de getPropertiesUpdate(), build() sur le POST, puis update(). */
	private function updateDates(FinancialYear $eFinancialYear, string $startDate, string $endDate, ?string $accountingMode = NULL): \FailWatch {

		$properties = (FinancialYearLib::getPropertiesUpdate())($eFinancialYear);

		$fw = new \FailWatch();

		$eFinancialYear->build($properties, [
			'startDate' => $startDate,
			'endDate' => $endDate,
			'taxSystem' => $eFinancialYear['taxSystem'],
			'incomeTax' => $eFinancialYear->isMicro() ? NULL : FinancialYear::IR,
			'legalCategory' => $eFinancialYear['legalCategory'],
			'accountingMode' => $accountingMode ?? $eFinancialYear['accountingMode'],
			'accountingType' => $eFinancialYear['accountingType'],
			'plan' => $eFinancialYear['plan'],
		], new \PropertyList('update'));

		if($fw->ok()) {
			FinancialYearLib::update($eFinancialYear, $properties);
		}

		return $fw;

	}

	public function testFreeDatesAreSaved(): void {

		$eFinancialYear = $this->createFinancialYear('2041-01-01', '2041-12-31');

		$this->assertEquals(NULL, FinancialYearLib::getDatesLock($eFinancialYear), 'un exercice neuf n\'a rien qui fige ses dates');

		$properties = (FinancialYearLib::getPropertiesUpdate())($eFinancialYear);
		$this->assertEquals(['startDate', 'endDate'], array_slice($properties, 0, 2), 'les dates sont construites, et en premier');

		// ModulePage appelle la liste par Closure::call() sur la page : self:: n'y désigne plus le Lib
		$properties = FinancialYearLib::getPropertiesUpdate()->call(new class {}, $eFinancialYear);
		$this->assertEquals(['startDate', 'endDate'], array_slice($properties, 0, 2), 'la liste tient appelée depuis la page');

		$fw = $this->updateDates($eFinancialYear, '2041-04-01', '2042-03-31');

		$this->assertEquals(TRUE, $fw->ok(), 'la nouvelle période est acceptée');

		$eFinancialYearSaved = FinancialYearLib::getById($eFinancialYear['id']);
		$this->assertEquals('2041-04-01', $eFinancialYearSaved['startDate'], 'le début est enregistré');
		$this->assertEquals('2042-03-31', $eFinancialYearSaved['endDate'], 'la fin est enregistrée');

	}

	/** L'API garde ses dates hors d'atteinte (FinancialYearApi.t.php, PUT sans les dates). */
	public function testApiDoesNotBuildDates(): void {

		$eFinancialYear = $this->createFinancialYear('2041-01-01', '2041-12-31');

		$properties = (FinancialYearLib::getPropertiesUpdate('api'))($eFinancialYear);

		$this->assertEquals(FALSE, in_array('startDate', $properties, TRUE), 'l\'API ne construit pas le début');
		$this->assertEquals(FALSE, in_array('endDate', $properties, TRUE), 'ni la fin');

	}

	/**
	 * Au livre des recettes, les dates suivent l'année civile : au micro, les recettes s'entendent des
	 * sommes encaissées au cours de l'année civile (CGI art. 64 bis, I, deuxième alinéa). Le parcours
	 * ne demande pas de dates pour cette tenue, le panneau ne les rouvre pas ensuite (décision
	 * du 07/10/2026, « Borner le produit », vu sur une structure où elles se modifiaient sans écriture).
	 *
	 * C'est la tenue qui fige, et non le régime : le même micro-BA tenu en comptabilité complète garde
	 * ses dates libres.
	 *
	 * Le verrou se lit sur la tenue enregistrée, et ne suffit donc pas seul : un exercice repassé en
	 * comptabilité complète, puis remis au livre des recettes dans le même POST que de nouvelles dates,
	 * le contournait (relecteur, 07/10, sur la même structure). `endDate.civilYear` refuse ce second POST, sous la
	 * date de fin qu'il faut corriger. Les chemins qui ne construisent pas les dates sont dans
	 * `CashReceiptsCivilYear`.
	 */
	public function testCashReceiptsDatesFollowCivilYear(): void {

		$eFinancialYear = $this->createFinancialYear('2041-01-01', '2041-12-31', FinancialYear::MICRO_BA, FinancialYear::CASH_RECEIPTS);

		$this->assertEquals(FinancialYear::DATES_LOCK_CASH_RECEIPTS, FinancialYearLib::getDatesLock($eFinancialYear), 'le livre des recettes fige les dates');

		$properties = (FinancialYearLib::getPropertiesUpdate())($eFinancialYear);
		$this->assertEquals(FALSE, in_array('startDate', $properties, TRUE), 'le début n\'est pas construit');
		$this->assertEquals(FALSE, in_array('endDate', $properties, TRUE), 'ni la fin');

		$fw = $this->updateDates($eFinancialYear, '2041-04-01', '2042-03-31');
		$this->assertEquals(TRUE, $fw->ok(), 'un POST qui porte d\'autres dates ne lève rien');

		$eFinancialYearSaved = FinancialYearLib::getById($eFinancialYear['id']);
		$this->assertEquals('2041-01-01', $eFinancialYearSaved['startDate'], 'mais le début reste au 1er janvier');
		$this->assertEquals('2041-12-31', $eFinancialYearSaved['endDate'], 'et la fin au 31 décembre');

		$eFinancialYearAccounting = $this->createFinancialYear('2043-01-01', '2043-12-31', FinancialYear::MICRO_BA, FinancialYear::ACCOUNTING);
		$this->assertEquals(NULL, FinancialYearLib::getDatesLock($eFinancialYearAccounting), 'le micro-BA en comptabilité complète garde ses dates libres');

	}

	public function testCashReceiptsBackWithOtherDatesIsRefused(): void {

		$eFinancialYear = $this->createFinancialYear('2045-01-01', '2045-12-31', FinancialYear::MICRO_BA, FinancialYear::ACCOUNTING);

		$fw = $this->updateDates($eFinancialYear, '2045-04-01', '2046-03-31', FinancialYear::CASH_RECEIPTS);
		$this->assertEquals(TRUE, $fw->has('FinancialYear::endDate.civilYear'), 'le retour au livre des recettes sur une période décalée est refusé, lu : '.json_encode(array_column($fw->get(), 1)));

		$eFinancialYearSaved = FinancialYearLib::getById($eFinancialYear['id']);
		$this->assertEquals('2045-01-01', $eFinancialYearSaved['startDate'], 'le début n\'a pas bougé');
		$this->assertEquals(FinancialYear::ACCOUNTING, $eFinancialYearSaved['accountingMode'], 'ni la tenue');

		$fw = $this->updateDates($this->reload($eFinancialYear), '2045-03-01', '2045-12-31', FinancialYear::CASH_RECEIPTS);
		$this->assertEquals(TRUE, $fw->ok(), 'une première année partielle close au 31 décembre reste acceptée');

	}

	/**
	 * Un exercice au livre des recettes déjà posé hors de l'année civile, sans écriture, garde ses
	 * dates ouvertes, pour revenir à l'année civile et seulement à elle. Avec des écritures (une structure en
	 * dev au 07/10), c'est le verrou des écritures qui le fige, comme tout autre exercice.
	 */
	public function testOffCalendarCashReceiptsCanBeRepaired(): void {

		$eFinancialYear = $this->createFinancialYear('2047-04-01', '2048-03-31', FinancialYear::MICRO_BA, FinancialYear::CASH_RECEIPTS);

		$this->assertEquals(NULL, FinancialYearLib::getDatesLock($eFinancialYear), 'une période décalée ne fige pas les dates');

		$fw = $this->updateDates($eFinancialYear, '2047-05-01', '2048-04-30');
		$this->assertEquals(TRUE, $fw->has('FinancialYear::endDate.civilYear'), 'une autre période décalée est refusée');

		$fw = $this->updateDates($this->reload($eFinancialYear), '2047-04-01', '2047-12-31');
		$this->assertEquals(TRUE, $fw->ok(), 'le retour à l\'année civile est accepté');

		$eFinancialYearSaved = FinancialYearLib::getById($eFinancialYear['id']);
		$this->assertEquals('2047-12-31', $eFinancialYearSaved['endDate'], 'la fin est enregistrée au 31 décembre');
		$this->assertEquals(FinancialYear::DATES_LOCK_CASH_RECEIPTS, FinancialYearLib::getDatesLock($this->reload($eFinancialYear)), 'et les dates se figent ensuite');

	}

	public function testLocks(): void {

		$eFinancialYear = $this->createFinancialYear('2041-01-01', '2041-12-31');

		$eFinancialYear['nOperation'] = 3;
		$this->assertEquals(FinancialYear::DATES_LOCK_OPERATION, FinancialYearLib::getDatesLock($eFinancialYear), 'une écriture fige les dates');
		$this->assertEquals(FALSE, in_array('startDate', (FinancialYearLib::getPropertiesUpdate())($eFinancialYear), TRUE), 'et les sort de la liste');
		$eFinancialYear['nOperation'] = 0;

		$eFinancialYear['vatOptionDate'] = '2041-03-01';
		$this->assertEquals(FinancialYear::DATES_LOCK_VAT, FinancialYearLib::getDatesLock($eFinancialYear), 'une option de TVA notifiée fige les dates');
		$this->assertEquals(FALSE, in_array('endDate', (FinancialYearLib::getPropertiesUpdate())($eFinancialYear), TRUE), 'et les sort de la liste');
		$eFinancialYear['vatOptionDate'] = NULL;

		// Un exercice rouvert garde sa date de clôture : le bilan de clôture a déjà été produit
		$eFinancialYear['closeDate'] = '2042-02-15';
		$this->assertEquals(FinancialYear::DATES_LOCK_CLOSING, FinancialYearLib::getDatesLock($eFinancialYear), 'un exercice déjà clôturé une fois fige ses dates');
		$eFinancialYear['closeDate'] = NULL;

		// Décor : build() refuserait un import sans fichier analysé, le test ne pose que le statut que getDatesLock() lit
		$eImport = new Import([
			'financialYear' => $eFinancialYear,
			'filename' => 'test.txt',
			'status' => Import::WAITING,
			'content' => '',
		]);
		Import::model()->insert($eImport);

		$this->assertEquals(FinancialYear::DATES_LOCK_IMPORT, FinancialYearLib::getDatesLock($eFinancialYear), 'un import FEC en attente fige les dates');

		Import::model()->update($eImport, ['status' => Import::DONE]);

		$this->assertEquals(NULL, FinancialYearLib::getDatesLock($eFinancialYear), 'un import terminé ne fige plus rien : ses écritures, elles, le feraient');

	}

	public function testNeighboursFixTheirSide(): void {

		$eFinancialYearFirst = $this->createFinancialYear('2041-01-01', '2041-12-31');
		$eFinancialYearSecond = $this->createFinancialYear('2042-01-01', '2042-12-31');

		$fw = $this->updateDates($eFinancialYearSecond, '2042-02-01', '2042-12-31');
		$this->assertEquals(TRUE, $fw->has('FinancialYear::startDate.previous'), 'le début qui suit un exercice précédent ne bouge pas');

		$fw = $this->updateDates($this->reload($eFinancialYearFirst), '2041-01-01', '2041-11-30');
		$this->assertEquals(TRUE, $fw->has('FinancialYear::endDate.next'), 'la fin qui précède un exercice suivant ne bouge pas');

		$fw = $this->updateDates($this->reload($eFinancialYearFirst), '2040-07-01', '2041-12-31');
		$this->assertEquals(TRUE, $fw->ok(), 'le début, lui, est un bord libre');

		$fw = $this->updateDates($this->reload($eFinancialYearSecond), '2042-01-01', '2043-06-30');
		$this->assertEquals(TRUE, $fw->ok(), 'la fin du dernier exercice aussi');

		$this->assertEquals('2041-12-31', FinancialYearLib::getById($eFinancialYearFirst['id'])['endDate'], 'le voisin n\'a pas été touché');

	}

	public function testPeriodCannotCoverAnotherFinancialYear(): void {

		$this->createFinancialYear('2047-06-01', '2047-06-30');
		$eFinancialYear = $this->createFinancialYear('2048-01-01', '2048-12-31');

		$fw = $this->updateDates($eFinancialYear, '2047-03-01', '2048-12-31');

		$this->assertEquals(FALSE, $fw->has('FinancialYear::startDate.overlap'), 'le début pris seul ne tombe dans aucun exercice');
		$this->assertEquals(TRUE, $fw->has('FinancialYear::endDate.cover'), 'mais la période en englobe un entier');

	}

	/**
	 * Le refus d'une date se formate sur l'année en construction : à la création, elle n'existe pas
	 * encore et `accountingMode` se construit après les dates, le message lit donc la tenue au moment
	 * où il s'affiche, pas au moment où la date est refusée.
	 */
	public function testOverlapMessageFollowsTheTenue(): void {

		$this->createFinancialYear('2049-01-01', '2049-12-31', FinancialYear::MICRO_BA, FinancialYear::CASH_RECEIPTS);

		$message = function(string $accountingMode): ?string {

			$fw = new \FailWatch();

			FinancialYearLib::getNewElementForCreate()->build(FinancialYearLib::getPropertiesCreate(), [
				'startDate' => '2049-06-01',
				'endDate' => '2049-12-31',
				// Le livre des recettes ne se tient qu'au micro : un régime réel ramène la tenue à la comptabilité
				'taxSystem' => FinancialYear::MICRO_BA,
				'incomeTax' => NULL,
				'legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL,
				'associates' => 1,
				'accountingMode' => $accountingMode,
				'accountingType' => FinancialYear::CASH,
				'plan' => FinancialYear::AGRICULTURAL,
			]);

			foreach($fw->format() as [$failName, $text]) {
				if($failName === 'FinancialYear::startDate.overlap') {
					return $text;
				}
			}

			return NULL;

		};

		$this->assertEquals('Cette date est incluse dans une autre année.', $message(FinancialYear::CASH_RECEIPTS), 'au livre des recettes, le refus parle d\'année');
		$this->assertEquals('Cette date est incluse dans un autre exercice.', $message(FinancialYear::ACCOUNTING), 'en comptabilité, il parle d\'exercice');

	}

	/** Une date vide ou impossible n'est dans aucun autre exercice : le refus demande la date. */
	public function testInvalidDateAsksForADate(): void {

		foreach(['' => 'vide', '2049-02-31' => 'impossible'] as $date => $label) {

			$fw = new \FailWatch();

			FinancialYearLib::getNewElementForCreate()->build(['startDate', 'endDate'], ['startDate' => $date, 'endDate' => $date]);

			$this->assertEquals([
				['FinancialYear::startDate.check', 'Indiquez une date de début.'],
				['FinancialYear::endDate.check', 'Indiquez une date de fin.'],
			], array_map(fn(array $fail) => [$fail[0], $fail[1]], array_values($fw->format())), 'une date '.$label);

		}

	}

	public function testHistoryAndDocumentsFollowTheDates(): void {

		$eFinancialYear = $this->createFinancialYear('2041-01-01', '2041-12-31');

		\structure\ConfigurationHistoryLib::createForPeriod($this->eStructure, 'hasVat', TRUE, '2041-01-01', '2041-12-31');

		// Décor : un document déjà produit, que seul le générateur écrit d'ordinaire
		$eDocument = new Document([
			'financialYear' => $eFinancialYear,
			'type' => DocumentLib::OPENING,
			'generation' => Document::SUCCESS,
		]);
		Document::model()->insert($eDocument);

		$fw = $this->updateDates($eFinancialYear, '2040-10-01', '2042-03-31');
		$this->assertEquals(TRUE, $fw->ok(), 'la nouvelle période est acceptée');

		$this->assertEquals(TRUE, \structure\ConfigurationLib::getConfigurationForDate($this->eStructure, 'hasVat', '2040-10-01'), 'l\'assujettissement part du nouveau début');
		$this->assertEquals(TRUE, \structure\ConfigurationLib::getConfigurationForDate($this->eStructure, 'hasVat', '2042-03-31'), 'et court jusqu\'à la nouvelle fin');
		$this->assertEquals(NULL, \structure\ConfigurationLib::getConfigurationForDate($this->eStructure, 'hasVat', '2042-04-01'), 'la période d\'après reste sans réponse');

		$generation = Document::model()
			->whereFinancialYear($eFinancialYear)
			->whereType(DocumentLib::OPENING)
			->getValue('generation');

		$this->assertEquals(Document::WAITING, $generation, 'le document déjà produit est remis à refaire');

	}

	/**
	 * Le réel simplifié de TVA ne s'ouvre plus après le 31/12/2026 : un exercice qui le porte ne peut pas voir son début
	 * repoussé au 1er janvier 2027, ce que le contrôle du régime, fait à son choix, ne verrait pas.
	 */
	public function testSimplifiedVatHoldsTheStartIn2026(): void {

		$this->clearFinancialYears();

		$eFinancialYear = $this->createGeneralFinancialYear('2026-12-01', '2027-11-30', FinancialYear::REEL_SIMPLIFIE, FinancialYear::ANNUALLY);

		$thrown = $this->postDates($eFinancialYear, '2027-01-01', '2027-11-30');

		$this->assertTrue($thrown instanceof \FailAction, 'la page refuse, et a levé : '.$this->describeThrown($thrown));
		$this->assertEquals(['financialYear\FinancialYear::startDate.vatAbolished'], $this->getFails($thrown), 'le refus dit la fin du réel simplifié, et lui seul');
		$this->assertEquals(['2026-12-01', '2027-11-30', FinancialYear::REEL_SIMPLIFIE], $this->getSavedPeriod($eFinancialYear), 'l\'exercice garde ses dates et son régime');

	}

	/** Le même envoi au réel normal est accepté : c'est le régime qui retient le début, pas la date. */
	public function testNormalVatLetsTheStartGoTo2027(): void {

		$this->clearFinancialYears();

		$eFinancialYear = $this->createGeneralFinancialYear('2026-12-01', '2027-11-30', FinancialYear::REEL_NORMAL, FinancialYear::QUARTERLY);

		$thrown = $this->postDates($eFinancialYear, '2027-01-01', '2027-11-30');

		$this->assertTrue($thrown instanceof \ReloadAction, 'la page enregistre, et a levé : '.$this->describeThrown($thrown));
		$this->assertEquals(['2027-01-01', '2027-11-30', FinancialYear::REEL_NORMAL], $this->getSavedPeriod($eFinancialYear), 'le début est enregistré');

	}

	/**
	 * Au réel simplifié, le début se repousse encore jusqu'au 1er décembre 2026, dernier 1er du mois avant la fin du régime :
	 * le 31/12/2026 lui-même est refusé, comme tout début hors du 1er d'un mois. La fin de l'exercice, en 2027, n'y change rien.
	 */
	public function testSimplifiedVatLetsTheStartMoveWithin2026(): void {

		$this->clearFinancialYears();

		$eFinancialYear = $this->createGeneralFinancialYear('2026-11-01', '2027-10-31', FinancialYear::REEL_SIMPLIFIE, FinancialYear::ANNUALLY);

		$thrown = $this->postDates($eFinancialYear, '2026-12-31', '2027-10-31');

		$this->assertTrue($thrown instanceof \FailAction, 'la page refuse le 31/12/2026, et a levé : '.$this->describeThrown($thrown));
		$this->assertEquals(['financialYear\FinancialYear::startDate.date'], $this->getFails($thrown), 'parce qu\'un exercice commence un 1er du mois, et non pour son régime de TVA');

		$thrown = $this->postDates($eFinancialYear, '2026-12-01', '2027-10-31');

		$this->assertTrue($thrown instanceof \ReloadAction, 'la page enregistre le 01/12/2026, et a levé : '.$this->describeThrown($thrown));
		$this->assertEquals(['2026-12-01', '2027-10-31', FinancialYear::REEL_SIMPLIFIE], $this->getSavedPeriod($eFinancialYear), 'le début est enregistré, l\'exercice garde le réel simplifié');

	}

	/** Les exercices de la structure de référence couvrent 2026 et 2027 : ils laissent la place à celui du cas, le temps de la transaction. */
	private function clearFinancialYears(): void {

		// Sans le Lib : il efface aussi les documents, les déclarations de TVA et le plan de comptes de l'exercice, que le cas ne lit pas
		FinancialYear::model()
			->whereId('IN', FinancialYearLib::getAll()->getIds())
			->delete();

		FinancialYearLib::deleteCache($this->eStructure);

		$this->assertTrue(FinancialYearLib::getAll()->empty(), 'précondition : la structure n\'a plus d\'exercice');

	}

	/** Un exercice au bénéfice industriel et commercial, seul à ouvrir le réel simplifié et le réel normal de TVA. */
	private function createGeneralFinancialYear(string $startDate, string $endDate, string $vatSystem, string $vatFrequency): FinancialYear {

		$eFinancialYear = $this->createFinancialYear($startDate, $endDate, FinancialYear::REEL_SIMPLIFIE_GENERAL);

		// Sans build() : il contrôlerait le régime de TVA, que l'écran accepte ici, un exercice ouvert en 2026 admettant les deux
		FinancialYear::model()->update($eFinancialYear, [
			'plan' => FinancialYear::GENERAL,
			'vatSystem' => $vatSystem,
			'vatFrequency' => $vatFrequency,
		]);

		FinancialYearLib::deleteCache($this->eStructure);

		return $this->reload($eFinancialYear);

	}

	/** Le panneau « Modifier un exercice comptable » envoyé à sa page, avec les seules dates changées. */
	private function postDates(FinancialYear $eFinancialYear, string $startDate, string $endDate): \Throwable {

		return $this->replayPage('financialYear/index', 'doUpdate', 'POST', \user\UserLib::getByEmail(\structure\FixtureLib::AUTHOR), [
			'structure' => (string)static::STRUCTURE,
			'id' => (string)$eFinancialYear['id'],
			'startDate' => $startDate,
			'endDate' => $endDate,
			'taxSystem' => $eFinancialYear['taxSystem'],
			'incomeTax' => FinancialYear::IR,
			'legalCategory' => (string)$eFinancialYear['legalCategory'],
			'accountingMode' => $eFinancialYear['accountingMode'],
			'accountingType' => $eFinancialYear['accountingType'],
			'plan' => $eFinancialYear['plan'],
		]);

	}

	/** Les refus que la page a levés, aucun quand elle a enregistré. */
	private function getFails(\Throwable $thrown): array {
		return ($thrown instanceof \FailAction) ? array_map(fn(array $fail) => $fail[0].'\\'.$fail[1], $thrown->getFailWatch()->get()) : [];
	}

	/** Ce que la base porte de l'exercice : son début, sa fin, son régime de TVA. */
	private function getSavedPeriod(FinancialYear $eFinancialYear): array {

		return array_values(FinancialYear::model()
			->select(['startDate', 'endDate', 'vatSystem'])
			->whereId($eFinancialYear['id'])
			->get()
			->extracts(['startDate', 'endDate', 'vatSystem']));

	}

}
?>
