<?php
namespace vat;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Enregistrement d'une déclaration : le millésime et le mode expert sont persistés, et les cases
 * dérivées enregistrées sont celles recalculées par le serveur — jamais celles reçues du navigateur.
 *
 * Complète les tests de formules (Ca3_2025, Ca12_2025) sur le maillon qu'ils ne couvrent pas : la
 * chaîne compute() → saveCerfa() → relecture. Ce test existe parce qu'aucune structure annuelle n'a
 * de période de déclaration ouverte, ce qui rend le scénario intestable depuis l'écran.
 *
 * Lancement : dev/test package=vat file=DeclarationSave
 */
class DeclarationSaveTest extends \account\AccountingTest {

	use \structure\PageReplayFixture;

	const FROM = '2024-01-01';
	const TO = '2024-12-31';

	/**
	 * AccountingTest ne charge que l'id et la version. Le calcul a besoin du pays (référentiel des
	 * taux de TVA) et de la configuration (fréquence de déclaration).
	 */
	public function init(): void {

		parent::init();

		$this->eStructure = \structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(self::STRUCTURE)
			->get();

		// saveCerfa horodate la déclaration au nom de l'utilisateur connecté ; en CLI il n'y en a pas
		\user\ConnectionLib::setOnline(
			\user\User::model()->select(['id'])->sort(['id' => SORT_ASC])->get()
		);

	}

	/**
	 * Les cas déclarent 2024 en annuelle au simplifié agricole (3517-AGR), et l'un d'eux résout cette
	 * période depuis 2025 : les deux exercices reçoivent ces réglages, que le décor ne pose pas.
	 */
	public function setUp(): void {

		parent::setUp();

		foreach(['2024', '2025'] as $year) {

			$eFinancialYear = $this->findFinancialYearByYear($year);

			if($eFinancialYear->empty()) {
				throw new \Exception('F1 ne porte pas d\'exercice '.$year.', que le décor (FixtureLib) pose : les cas ne peuvent pas être joués');
			}

			\journal\HistoryFixtureTest::vatSettings($this->eStructure, $eFinancialYear);

		}

	}

	private function financialYear(): \financialYear\FinancialYear {
		return $this->findFinancialYearByYear('2024');
	}

	/**
	 * Le décor clôt 2024, et une déclaration enregistrée ne se réenregistre que sur un exercice ouvert
	 * (Declaration::acceptUpdate()).
	 */
	private function reopen(): void {
		\financialYear\FinancialYearLib::reopen($this->financialYear());
	}

	private function requireFinancialYear(\financialYear\FinancialYear $eFinancialYear, string $year): bool {
		return $this->assertDecorPresent($eFinancialYear->notEmpty(), 'un exercice '.$year.' sur la structure '.static::STRUCTURE);
	}

	/**
	 * Reproduit ce que fait la page : recalcul des cases dérivées à partir des saisies, puis
	 * enregistrement du résultat.
	 */
	private function save(array $input, bool $expertMode = FALSE): Declaration {

		$eFinancialYear = $this->financialYear();

		$search = new \Search([
			'minDate' => self::FROM,
			'maxDate' => self::TO,
			'financialYear' => new \financialYear\FinancialYear(),
		]);

		$data = VatLib::getVatDataToSave($this->eStructure, $eFinancialYear, $search, $input, $expertMode);

		DeclarationLib::saveCerfa($this->eStructure, $eFinancialYear, self::FROM, self::TO, $data, self::TO, $expertMode);

		return DeclarationLib::getByDates(self::FROM, self::TO);

	}

	public function testComputedFieldsAreRecalculatedBeforeSaving(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$search = new \Search([
			'minDate' => self::FROM,
			'maxDate' => self::TO,
			'financialYear' => new \financialYear\FinancialYear(),
		]);

		$saisies = ['0207' => 500, '4220' => 90];

		// Référence : ce que le serveur calcule à partir des seules saisies
		$attendu = VatLib::getVatDataDeclaration($this->eStructure, $this->financialYear(), $search, precision: 0, input: $saisies);

		// Le navigateur envoie en plus des cases dérivées aberrantes. La structure de référence est
		// agricole : le total de TVA brute est la ligne 15 du 3517-AGR.
		$eDeclaration = $this->save($saisies + ['15-number' => 99999, '9992' => 88888]);

		$this->assertDiffer(99999.0, round((float)$eDeclaration['data']['15-number'], 2), 'ligne 15 : la valeur du navigateur est écartée');
		$this->assertDiffer(88888.0, round((float)$eDeclaration['data']['9992'], 2), 'ligne 41 : la valeur du navigateur est écartée');

		$this->assertEquals($attendu['15-number'], round((float)$eDeclaration['data']['15-number'], 2), 'ligne 15 : valeur recalculée par le serveur');
		$this->assertEquals($attendu['9992'], round((float)$eDeclaration['data']['9992'], 2), 'ligne 41 : valeur recalculée par le serveur');
		$this->assertEquals(90.0, round((float)$eDeclaration['data']['4220'], 2), 'la saisie légitime est conservée');

		// Cohérence interne : le total à payer découle des autres lignes
		$this->assertEquals(
			round((float)$eDeclaration['data']['8901'] + (float)$eDeclaration['data']['40-number'] + (float)$eDeclaration['data']['8123'], 2),
			round((float)$eDeclaration['data']['9992'], 2),
			'ligne 41 = lignes 39 + 40 + Z5'
		);

	}

	/**
	 * L'écran propose les périodes de l'exercice sélectionné et du précédent, la période à déclarer
	 * appartenant souvent au second. La période résolue doit alors porter son propre exercice : c'est
	 * lui qui sera enregistré sur la déclaration, et il pilote l'historique et les écritures de
	 * liquidation. Prendre l'exercice sélectionné rattacherait la déclaration au mauvais.
	 */
	public function testPeriodCarriesItsOwnFinancialYear(): void {

		$eFinancialYearPrevious = $this->financialYear();
		$eFinancialYear = $this->findFinancialYearByYear('2025');

		if($this->requireFinancialYear($eFinancialYearPrevious, '2024') === FALSE or $this->requireFinancialYear($eFinancialYear, '2025') === FALSE) { return; }

		// Période de l'exercice précédent, résolue depuis l'exercice sélectionné
		$period = VatLib::getPeriodForDates($this->eStructure, $eFinancialYear, self::FROM, self::TO);

		$this->assertDiffer(NULL, $period, 'la période de l\'exercice précédent est proposée');
		$this->assertEquals($eFinancialYearPrevious['id'], $period['financialYear']['id'], 'elle porte son propre exercice, pas celui sélectionné');

		// Et une période de l'exercice sélectionné porte bien celui-ci
		$periodCurrent = VatLib::getPeriodForDates($this->eStructure, $eFinancialYear, $eFinancialYear['startDate'], $eFinancialYear['endDate']);

		$this->assertEquals($eFinancialYear['id'], $periodCurrent['financialYear']['id'], 'exercice sélectionné');

	}

	/**
	 * La déclaration enregistrée porte l'exercice de sa période.
	 */
	public function testDeclarationIsAttachedToThePeriodFinancialYear(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$eDeclaration = $this->save(['0207' => 100]);

		$this->assertEquals($this->financialYear()['id'], $eDeclaration['financialYear']['id'], 'exercice de la période déclarée');

	}

	public function testVersionAndExpertModeArePersisted(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$eDeclaration = $this->save(['0207' => 100]);

		// Structure agricole en déclaration annuelle : régime simplifié de l'agriculture
		$this->assertEquals(Declaration::CA12A, $eDeclaration['cerfa'], 'formulaire déduit de la fréquence et du plan comptable');
		$this->assertEquals(2024, $eDeclaration['cerfaYear'], 'millésime déduit de la période déclarée');
		$this->assertEquals(FALSE, $eDeclaration['expertMode'], 'mode expert inactif par défaut');
		$this->assertEquals(Ca12a_2025Lib::class, $eDeclaration->getCerfaClass(), 'millésime antérieur : plus ancien formulaire connu');

	}

	/**
	 * La photo de la comptabilité est prise à chaque enregistrement, et ne retient jamais ce que
	 * l'utilisateur a corrigé à la main : c'est ce qui permettra plus tard de distinguer une
	 * écriture passée depuis d'une case volontairement forcée.
	 */
	public function testAccountingSnapshotIsSavedAlongsideValues(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$search = new \Search([
			'minDate' => self::FROM,
			'maxDate' => self::TO,
			'financialYear' => new \financialYear\FinancialYear(),
		]);

		$collected = VatLib::getCollectedData($this->eStructure, $this->financialYear(), $search, precision: 0);

		$eDeclaration = $this->save(['0207' => 100]);

		// La photo dit aussi la règle de la base basculée qu'elle a suivie, qui n'est pas une case
		$this->assertTrue($eDeclaration['collectedData'][VatLib::FLIP_BASE_KEY], 'photo prise avec la base lue sur la facture');

		// La colonne json de MySQL réordonne les clés à la relecture : on compare des tableaux triés
		$saved = array_diff_key($eDeclaration['collectedData'], [VatLib::FLIP_BASE_KEY => TRUE]);
		ksort($collected);
		ksort($saved);

		$this->assertEquals($collected, $saved, 'photo du journal enregistrée avec la déclaration');
		$this->assertEquals([], VatLib::getAccountingChanges($this->eStructure, $search, $eDeclaration), 'journal inchangé juste après l\'enregistrement');

		// Même corrigée à la main, la case 0207 garde la valeur comptable dans la photo
		$eDeclarationCorrigee = $this->save(['0207' => 999999]);

		$this->assertEquals($collected['0207'] ?? 0.0, $eDeclarationCorrigee['collectedData']['0207'] ?? 0.0, 'la correction ne contamine pas la photo');
		$this->assertEquals([], VatLib::getAccountingChanges($this->eStructure, $search, $eDeclarationCorrigee), 'une correction manuelle n\'est pas un changement du journal');

	}

	/**
	 * Une déclaration enregistrée avant l'arrivée de la photo n'a aucune référence : on ne suppose
	 * rien plutôt que de signaler des écarts qu'on ne saurait pas imputer.
	 */
	public function testDeclarationWithoutSnapshotReportsNoChange(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$eDeclaration = $this->save(['0207' => 100]);

		$eDeclaration['collectedData'] = NULL;

		$search = new \Search([
			'minDate' => self::FROM,
			'maxDate' => self::TO,
			'financialYear' => new \financialYear\FinancialYear(),
		]);

		$this->assertEquals([], VatLib::getAccountingChanges($this->eStructure, $search, $eDeclaration), 'sans photo de référence, aucun écart signalé');

	}

	/**
	 * En mode expert, l'utilisateur assume ses valeurs : elles sont enregistrées telles quelles.
	 */
	public function testExpertModeKeepsSubmittedValues(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$eDeclaration = $this->save(['0207' => 500, '15-number' => 12345], expertMode: TRUE);

		$this->assertEquals(TRUE, $eDeclaration['expertMode'], 'mode expert enregistré');
		$this->assertEquals(12345.0, round((float)$eDeclaration['data']['15-number'], 2), 'valeur forcée conservée');

	}

	/**
	 * Le mode expert garde les saisies, pas les cases des ventes à un taux sans ligne : elles disent ce que la
	 * comptabilité constate, et l'envoi aux impôts les lit pour refuser la déclaration (R-96). Un trimestre au
	 * simplifié agricole se déclare en CA3, seul formulaire qui les porte.
	 */
	public function testExpertModeKeepsUnlinedFieldsFromAccounting(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		\journal\HistoryFixtureTest::vatSettings($this->eStructure, $this->financialYear(), \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::QUARTERLY);

		$from = '2024-01-01';
		$to = '2024-03-31';

		$search = new \Search([
			'minDate' => $from,
			'maxDate' => $to,
			'financialYear' => new \financialYear\FinancialYear(),
		]);

		$this->assertEquals(Declaration::CA3, DeclarationLib::getCerfa($this->financialYear()), 'formulaire du trimestre');

		$computed = VatLib::getVatDataDeclaration($this->eStructure, $this->financialYear(), $search, precision: 0);

		$this->assertEquals(TRUE, $computed['unlined-disposal'] !== 999.0, 'la comptabilité ne constate pas la valeur postée');

		$data = VatLib::getVatDataToSave($this->eStructure, $this->financialYear(), $search, ['0207' => 500, 'unlined-disposal' => 999], TRUE);

		$this->assertEquals(500, $data['0207'], 'saisie conservée');
		$this->assertEquals($computed['unlined-disposal'], $data['unlined-disposal'], 'case postée remplacée par la comptabilité');
		$this->assertEquals($computed['unlined-in-kind'], $data['unlined-in-kind'], 'case absente du POST posée depuis la comptabilité');
		$this->assertEquals($computed['unlined-rate'], $data['unlined-rate'], 'taux constaté posé depuis la comptabilité');

		DeclarationLib::saveCerfa($this->eStructure, $this->financialYear(), $from, $to, $data, $to, TRUE);

		$this->assertEquals($computed['unlined-disposal'], DeclarationLib::getByDates($from, $to)['data']['unlined-disposal'], 'case enregistrée depuis la comptabilité');

	}

	/**
	 * Règle opposée au POST par la route saveCerfa : le formulaire grise ses champs sur une période
	 * qu'on ne peut plus modifier, mais c'est ce contrôle-ci qui fait foi, le POST étant contournable.
	 *
	 * Ce qui ferme une déclaration, depuis le 08/09/2026 : les écritures de liquidation ont été
	 * créées, ou l'exercice de rattachement est clos et la déclaration déposée (depuis le 15/12/2026). Le délai de vingt jours après la date limite
	 * ne ferme plus rien — il fermait des périodes que rien n'empêchait de corriger, alors que la
	 * télédéclaration se rectifie auprès de l'administration bien après son dépôt.
	 */
	public function testPeriodMustBeUpdatable(): void {

		$today = date('Y-m-d');

		// Les exercices portent un id parce que isCashReceipts() n'en reconnaît pas d'autre, faute de quoi le livre
		// des recettes ne se parcourrait jamais
		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($today) {

			$label = $accountingMode.($hasVat ? ' assujettie' : ' non assujettie');

			$eFinancialYearOpen = new \financialYear\FinancialYear([
				'id' => 1,
				'accountingMode' => $accountingMode,
				'status' => \financialYear\FinancialYear::OPEN,
				'closeDate' => NULL,
			]);

			$eFinancialYearClosed = new \financialYear\FinancialYear([
				'id' => 2,
				'accountingMode' => $accountingMode,
				'status' => \financialYear\FinancialYear::CLOSE,
				'closeDate' => date('Y-m-d', strtotime($today.' - 1 month')),
			]);

			// Une période encore vierge, telle que vat.p.php, VatUi::getCerfa() et CerfaUi la construisent
			$declaration = fn(array $values) => new Declaration($values + [
				'accountedWithOperations' => FALSE,
				'declaredAt' => NULL,
				'financialYear' => $eFinancialYearOpen,
			]);

			$future = $declaration([
				'from' => date('Y-m-d', strtotime($today.' + 1 month')),
				'to' => date('Y-m-d', strtotime($today.' + 2 month')),
				'limit' => date('Y-m-d', strtotime($today.' + 3 month')),
			]);

			$this->assertFalse($future->acceptUpdate(), $label.' : période non échue, rien à déclarer');

			$open = $declaration([
				'from' => date('Y-m-d', strtotime($today.' - 2 month')),
				'to' => date('Y-m-d', strtotime($today.' - 1 month')),
				'limit' => $today,
			]);

			$this->assertTrue($open->acceptUpdate(), $label.' : période échue, exercice ouvert, aucune écriture');

			// Le cas réel du 08/09/2026 : déclaration d'avril-juin, limite dépassée de
			// plus de vingt jours, que l'ancienne règle fermait alors que rien n'avait été écrit.
			$afterLimit = $declaration([
				'from' => date('Y-m-d', strtotime($today.' - 1 year')),
				'to' => date('Y-m-d', strtotime($today.' - 11 month')),
				'limit' => date('Y-m-d', strtotime($today.' - 10 month')),
			]);

			$this->assertTrue($afterLimit->acceptUpdate(), $label.' : le délai après la date limite ne ferme plus');

			// accountedAt est posé par tout passage au statut comptabilisé, y compris quand l'utilisateur
			// déclare avoir comptabilisé ailleurs : cela ne ferme plus la déclaration.
			$accountedByHand = $declaration([
				'from' => date('Y-m-d', strtotime($today.' - 2 month')),
				'to' => date('Y-m-d', strtotime($today.' - 1 month')),
				'limit' => $today,
				'accountedAt' => '2026-01-01 10:00:00',
			]);

			$this->assertTrue($accountedByHand->acceptUpdate(), $label.' : comptabilisée à la main, encore modifiable');

			$accountedWithOperations = $declaration([
				'from' => date('Y-m-d', strtotime($today.' - 2 month')),
				'to' => date('Y-m-d', strtotime($today.' - 1 month')),
				'limit' => $today,
				'accountedWithOperations' => TRUE,
			]);

			$this->assertFalse($accountedWithOperations->acceptUpdate(), $label.' : écritures créées, plus modifiable');

			$closedFinancialYear = $declaration([
				'from' => date('Y-m-d', strtotime($today.' - 2 month')),
				'to' => date('Y-m-d', strtotime($today.' - 1 month')),
				'limit' => $today,
				'financialYear' => $eFinancialYearClosed,
			]);

			// L'annuelle se dépose souvent après la clôture : la clôture ne ferme que la déclaration déjà déposée
			// (décidé le 2026-12-15)
			$this->assertTrue($closedFinancialYear->acceptUpdate(), $label.' : exercice clos, déclaration pas encore déposée, encore modifiable');

			$closedFinancialYearDeclared = $declaration([
				'from' => date('Y-m-d', strtotime($today.' - 2 month')),
				'to' => date('Y-m-d', strtotime($today.' - 1 month')),
				'limit' => $today,
				'financialYear' => $eFinancialYearClosed,
				'declaredAt' => '2026-01-01 10:00:00',
			]);

			$this->assertFalse($closedFinancialYearDeclared->acceptUpdate(), $label.' : exercice clos, déclaration déposée, plus modifiable');

		});

	}

	/**
	 * Réinitialiser est plus strict qu'éditer.
	 *
	 * L'action supprime la déclaration enregistrée (declaration.p.php, doReset). Une déclaration dite
	 * comptabilisée reste donc en place, y compris quand c'est l'utilisateur qui a comptabilisé
	 * ailleurs et que OTF n'a écrit aucune écriture : c'est le seul cas où les deux règles divergent.
	 */
	public function testResetIsStricterThanUpdate(): void {

		$today = date('Y-m-d');

		$eFinancialYearOpen = new \financialYear\FinancialYear([
			'status' => \financialYear\FinancialYear::OPEN,
			'closeDate' => NULL,
		]);

		$values = [
			'id' => 1,
			'from' => date('Y-m-d', strtotime($today.' - 2 month')),
			'to' => date('Y-m-d', strtotime($today.' - 1 month')),
			'limit' => $today,
			'accountedWithOperations' => FALSE,
			'financialYear' => $eFinancialYearOpen,
			'declaredAt' => NULL,
			'hasOperations' => FALSE,
			'hasDeclarationPurchase' => FALSE,
			'hasTransmission' => FALSE,
			'hasTransmissionPending' => FALSE,
		];

		$open = new Declaration($values + ['accountedAt' => NULL]);

		$this->assertTrue($open->acceptUpdate(), 'modifiable');
		$this->assertTrue($open->acceptReset(), 'et réinitialisable');

		$accountedByHand = new Declaration($values + ['accountedAt' => '2026-01-01 10:00:00']);

		$this->assertTrue($accountedByHand->acceptUpdate(), 'comptabilisée à la main : encore modifiable');
		$this->assertFalse($accountedByHand->acceptReset(), 'mais plus réinitialisable');

	}

	/**
	 * Réenregistrer met la déclaration à jour en place.
	 *
	 * L'enregistrement passait par un REPLACE, c'est-à-dire un DELETE suivi d'un INSERT : la ligne
	 * changeait d'id à chaque sauvegarde et repartait avec la date et l'utilisateur du dernier
	 * passage en guise de création. Les colonnes absentes des valeurs insérées — accountedAt,
	 * paidAt... — étaient remises à NULL au passage, seul acceptUpdate() empêchant la perte.
	 */
	public function testSavingTwiceUpdatesTheSameRow(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();

		$eDeclaration = $this->save(['0207' => 100]);

		// Date de création distincte de l'instant du test, pour que l'assertion ne puisse pas passer
		// par coïncidence sur deux enregistrements faits dans la même seconde
		$eDeclaration['createdAt'] = '2020-01-02 03:04:05';
		Declaration::model()->select(['createdAt'])->update($eDeclaration);

		$eDeclarationFirst = DeclarationLib::getByDates(self::FROM, self::TO);

		$eDeclarationSecond = $this->save(['0207' => 200]);

		$this->assertEquals($eDeclarationFirst['id'], $eDeclarationSecond['id'], 'la déclaration garde son id');
		$this->assertEquals('2020-01-02 03:04:05', $eDeclarationSecond['createdAt'], 'la date de création est conservée');
		$this->assertEquals($eDeclarationFirst['createdBy']['id'], $eDeclarationSecond['createdBy']['id'], 'l\'auteur de la création est conservé');
		$this->assertEquals(200.0, round((float)$eDeclarationSecond['data']['0207'], 2), 'les nouvelles valeurs sont bien enregistrées');

	}

	/**
	 * En comptabilité d'engagement, réenregistrer rouvre la déclaration : ses montants ne sont plus
	 * ceux qui ont été déposés aux impôts, la mention « déclarée » ne veut donc plus rien dire, et la
	 * réouverture entre dans l'historique comme celle du livre des recettes. Au livre, une déclaration
	 * déposée ne s'enregistre plus (Declaration::acceptUpdate()). L'assujettissement ne change rien à
	 * l'enregistrement : les deux réponses mènent au même résultat.
	 */
	public function testSavingAgainReopensADeclaredDeclaration(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.($hasVat ? ' assujettie' : ' non assujettie');

			$this->setRegime($accountingMode, $hasVat);

			// Chaque régime part d'une période vierge
			$eDeclarationPrevious = DeclarationLib::getByDates(self::FROM, self::TO);

			if($eDeclarationPrevious->notEmpty()) {
				DeclarationLib::delete($eDeclarationPrevious);
			}

			$eDeclaration = $this->save(['0207' => 100]);

			DeclarationLib::declare($eDeclaration);

			$eDeclarationDeclared = DeclarationLib::getByDates(self::FROM, self::TO);

			$this->assertDiffer(NULL, $eDeclarationDeclared['declaredAt'], $label.' : déclaration déposée');
			$this->assertEquals([DeclarationHistory::DECLARE], $this->history($eDeclaration), $label.' : le dépôt entre dans l\'historique');

			$fw = new \FailWatch();

			$eDeclarationSaved = $this->save(['0207' => 200]);

			if($accountingMode === \financialYear\FinancialYear::ACCOUNTING) {

				$this->assertTrue($fw->ok(), $label.' : l\'enregistrement est accepté');
				$this->assertEquals(Declaration::DRAFT, $eDeclarationSaved['status'], $label.' : retour au brouillon');
				$this->assertEquals(NULL, $eDeclarationSaved['declaredAt'], $label.' : la date de dépôt est effacée');
				// Propriété déléguée : une valeur NULL en base est hydratée en élément vide
				$this->assertTrue($eDeclarationSaved['declaredBy']->empty(), $label.' : l\'auteur du dépôt est effacé');
				$this->assertEquals([DeclarationHistory::REOPEN, DeclarationHistory::DECLARE], $this->history($eDeclaration), $label.' : la réouverture entre dans l\'historique, au-dessus du dépôt');

				// Un brouillon réenregistré n'a rien à rouvrir
				$this->save(['0207' => 300]);

				$this->assertEquals([DeclarationHistory::REOPEN, DeclarationHistory::DECLARE], $this->history($eDeclaration), $label.' : un brouillon réenregistré ne laisse pas de trace');

			} else {

				$this->assertTrue($fw->has('Declaration::status.locked'), $label.' : l\'enregistrement est refusé');
				$this->assertEquals(Declaration::DECLARED, $eDeclarationSaved['status'], $label.' : la déclaration reste déposée');
				$this->assertEquals([DeclarationHistory::DECLARE], $this->history($eDeclaration), $label.' : et l\'historique n\'a pas bougé');

			}

		});

	}

	private function history(Declaration $eDeclaration): array {
		return array_values(DeclarationHistoryLib::getByDeclaration($eDeclaration)->getColumn('action'));
	}

	private function setRegime(string $accountingMode, bool $hasVat): void {

		// Sans build() : l'écran de l'exercice refuse de changer la tenue d'un exercice clos ou qui porte des écritures
		\financialYear\FinancialYear::model()->update($this->financialYear(), [
			'accountingMode' => $accountingMode,
			'accountingType' => match($accountingMode) {
				\financialYear\FinancialYear::ACCOUNTING => \financialYear\FinancialYear::ACCRUAL,
				\financialYear\FinancialYear::CASH_RECEIPTS => \financialYear\FinancialYear::CASH,
			},
		]);

		// Sans ConfigurationLib : la TVA se pose ici pour la matrice des régimes, pas comme un choix de la structure
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\Structure::getConnected()->conf()['hasVat'] = $hasVat;

		\financialYear\FinancialYearLib::deleteCache($this->eStructure);

	}

	/**
	 * Une déclaration enregistrée avant le versionnage n'a pas de millésime : il se déduit de sa
	 * période, ce qui redonne le formulaire en vigueur à l'époque.
	 */
	public function testMissingVersionFallsBackOnPeriod(): void {

		$eDeclaration = new Declaration([
			'cerfa' => Declaration::CA3,
			'cerfaYear' => NULL,
			'from' => '2023-04-01',
		]);

		$this->assertEquals(2023, $eDeclaration->getCerfaYear(), 'millésime déduit de la période');
		$this->assertEquals(Ca3_2025Lib::class, $eDeclaration->getCerfaClass(), 'plus ancien formulaire connu');

	}

	/**
	 * Une déclaration déjà enregistrée est relue avec son propre formulaire, même si la structure
	 * relève d'un autre depuis (changement de plan comptable ou de fréquence).
	 *
	 * Le cas est courant : le 3517-AGR est arrivé après coup, et les déclarations annuelles des
	 * structures agricoles avaient été enregistrées en 3517-S. Si les cases dérivées et les valeurs
	 * comptables de référence suivaient la configuration du jour plutôt que la déclaration, l'écran
	 * verrouillerait les totaux d'un formulaire tout en en rendant un autre — et le réenregistrement
	 * calculerait les montants avec le mauvais CERFA.
	 */
	public function testSavedDeclarationKeepsItsOwnForm(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$search = new \Search([
			'minDate' => self::FROM,
			'maxDate' => self::TO,
			'financialYear' => new \financialYear\FinancialYear(),
		]);

		// La structure de référence est agricole : sans déclaration, c'est le 3517-AGR qui s'applique
		$this->assertEquals(Declaration::CA12A, DeclarationLib::getCerfa($this->financialYear()), 'formulaire applicable à la structure');

		// Une déclaration de l'époque du 3517-S
		$eDeclaration = $this->save(['0207' => 500]);
		$eDeclaration['cerfa'] = Declaration::CA12;
		DeclarationLib::update($eDeclaration, ['cerfa']);

		$eDeclaration = DeclarationLib::getByDates(self::FROM, self::TO);

		$computed = VatLib::getComputedFields($this->eStructure, $this->financialYear(), $search, $eDeclaration);

		$this->assertEquals(TRUE, in_array('19-number', $computed, TRUE), 'cases dérivées du 3517-S');
		$this->assertEquals(FALSE, in_array('15-number', $computed, TRUE), 'pas celles du 3517-AGR');

		$collected = VatLib::getCollectedData($this->eStructure, $this->financialYear(), $search, 0, $eDeclaration);

		$this->assertEquals(FALSE, array_key_exists('0031-base', $collected), 'ligne 13 du 3517-AGR, absente du 3517-S');

		$data = VatLib::getVatDataDeclaration($this->eStructure, $this->financialYear(), $search, 0, ['0207' => 500], $eDeclaration);

		$this->assertEquals(TRUE, array_key_exists('19-number', $data), 'calcul sur le formulaire de la déclaration');

		// Réenregistrer ne fait pas changer le formulaire sous les pieds de l'utilisateur
		DeclarationLib::saveCerfa($this->eStructure, $this->financialYear(), self::FROM, self::TO, $data, self::TO, FALSE, $eDeclaration);

		$this->assertEquals(Declaration::CA12, DeclarationLib::getByDates(self::FROM, self::TO)['cerfa'], 'formulaire conservé');

	}

	/**
	 * La colonne qui porte la déclaration est un JSON sans schéma : seul ce qui a la forme d'une
	 * case de CERFA a le droit d'y entrer.
	 */
	public function testPostedFieldsAreFilteredToCerfaShape(): void {

		$kept = CerfaLib::sanitizeInput([
			'0207' => 1000,            // code de télédéclaration
			'0207-base' => 5000,       // suffixe de base
			'56a-c1' => 12,            // colonne d'une ligne composée
			'65-deposit-a' => 3,       // bloc à plusieurs suffixes
			'X1' => 40,                // repère d'accise
			'total-3310A' => 7,        // nom de bloc
			'4291-amount' => [0 => 111, 1 => 222],           // ligne répétée
			'deposit' => [0 => ['paid' => 300]],             // acomptes du 3517-S
			'4301-denomination' => [0 => 'SARL Exemple'],    // saisie libre
		]);

		$this->assertEquals(
			['0207', '0207-base', '56a-c1', '65-deposit-a', 'X1', 'total-3310A', '4291-amount', 'deposit', '4301-denomination'],
			array_keys($kept),
			'toutes les formes servies par les formulaires sont admises'
		);

		$this->assertEquals([0 => 111, 1 => 222], $kept['4291-amount'], 'ligne répétée conservée telle quelle');
		$this->assertEquals(300, $kept['deposit'][0]['paid'], 'acompte conservé sur deux niveaux');

		$dropped = CerfaLib::sanitizeInput([
			'0207' => 1000,
			'id' => 42,                                   // clé du framework, pas une case
			'0207;DROP' => 1,                             // ponctuation
			'champ_avec_underscore' => 1,
			'case avec espace' => 1,
			'' => 1,
			str_repeat('a', 41) => 1,                     // nom trop long
			'0105' => str_repeat('x', 101),               // valeur trop longue
			'0151' => ['a' => ['b' => ['c' => 1]]],       // trois niveaux
		]);

		$this->assertEquals(['0207', 'id', '0151'], array_keys($dropped), 'seuls les noms bien formés passent');
		$this->assertEquals([], $dropped['0151']['a'], 'le troisième niveau est coupé');

		// Le nombre de cases est borné : le formulaire le plus fourni en compte un peu plus de 400
		$flood = [];
		for($i = 0; $i < CerfaLib::FIELD_MAX_COUNT + 50; $i++) {
			$flood['f'.$i] = 1;
		}

		$this->assertEquals(CerfaLib::FIELD_MAX_COUNT, count(CerfaLib::sanitizeInput($flood)), 'plafond du nombre de cases');

	}

	/**
	 * Le report du crédit vient de la déclaration qui s'achève la veille : l'écran doit savoir dire
	 * qu'il n'y en a pas, sans quoi un crédit antérieur se perd en silence.
	 */
	public function testPreviousDeclarationIsDetected(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->save(['0207' => 100]);

		$this->assertTrue(
			VatLib::getPreviousDeclaration(date('Y-m-d', strtotime(self::TO.' + 1 day')))->notEmpty(),
			'la période qui suit celle enregistrée a bien une précédente'
		);

		// Un jour plus loin, plus rien ne s'achève la veille : c'est le trou entre deux périodes
		$this->assertFalse(
			VatLib::getPreviousDeclaration(date('Y-m-d', strtotime(self::TO.' + 2 days')))->notEmpty(),
			'une période qui ne suit aucune déclaration n\'en a pas'
		);

	}

	/**
	 * Le report du crédit ne vient pas du journal : sans déclaration précédente déposée, la
	 * comptabilité n'en connaît pas la valeur, et la photo n'en porte pas, pour que l'écran ne
	 * présente pas son zéro comme celui de la comptabilité.
	 */
	public function testUnknownCarryOverHasNoAccountingValue(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$eFinancialYear = $this->findFinancialYearByYear('2025');

		$search = new \Search([
			'minDate' => '2025-01-01',
			'maxDate' => '2025-12-31',
			'financialYear' => new \financialYear\FinancialYear(),
		]);

		$collected = fn() => VatLib::getCollectedData($this->eStructure, $eFinancialYear, $search, precision: 0);

		Declaration::model()->whereFrom(self::FROM)->whereTo(self::TO)->delete();
		$this->assertFalse(array_key_exists(Ca12a_2025Lib::PREVIOUS_CREDIT_FIELD, $collected()), 'sans déclaration précédente');

		$this->save(['0207' => 100]);
		$this->assertFalse(array_key_exists(Ca12a_2025Lib::PREVIOUS_CREDIT_FIELD, $collected()), 'la précédente en brouillon');

		// Sans DeclarationLib : le dépôt passe par la plateforme, et le cas ne veut que le statut
		Declaration::model()->whereFrom(self::FROM)->whereTo(self::TO)->update(['status' => Declaration::DECLARED]);
		$this->assertTrue(array_key_exists(Ca12a_2025Lib::PREVIOUS_CREDIT_FIELD, $collected()), 'la précédente déposée');

	}

	/** Le formulaire d'un régime et d'une fréquence sans exercice, le même que celui d'un exercice qui les porte. */
	public function testTheFormFollowsTheSystemWithoutFinancialYear(): void {

		foreach([
			[\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::ANNUALLY, Declaration::CA12A],
			[\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::QUARTERLY, Declaration::CA3],
			[\financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::MONTHLY, Declaration::CA3],
			[\financialYear\FinancialYear::REEL_SIMPLIFIE, \financialYear\FinancialYear::ANNUALLY, Declaration::CA12],
			[\financialYear\FinancialYear::REEL_NORMAL, \financialYear\FinancialYear::QUARTERLY, Declaration::CA3],
		] as [$vatSystem, $vatFrequency, $cerfa]) {

			$this->assertEquals($cerfa, DeclarationLib::getCerfaBySystem($vatSystem, $vatFrequency), $vatSystem.' '.$vatFrequency);

			$eFinancialYear = clone $this->financialYear();
			$eFinancialYear['vatSystem'] = $vatSystem;
			$eFinancialYear['vatFrequency'] = $vatFrequency;

			$this->assertEquals($cerfa, DeclarationLib::getCerfa($eFinancialYear), $vatSystem.' '.$vatFrequency.', comme l\'exercice');

		}

	}

	/** La dernière déclaration déposée qui s'achève avant une date : un brouillon ne compte pas. */
	public function testTheLastDeclaredIgnoresDrafts(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->save(['0207' => 100]);

		$eDeclaration = DeclarationLib::getLastDeclaredBefore('2025-01-01');

		$this->assertTrue($eDeclaration->empty() or $eDeclaration['to'] < self::FROM, 'un brouillon ne compte pas');

		// Sans DeclarationLib : le dépôt passe par la plateforme, et le cas ne veut que le statut
		Declaration::model()->whereFrom(self::FROM)->whereTo(self::TO)->update(['status' => Declaration::DECLARED]);

		$this->assertEquals(self::TO, DeclarationLib::getLastDeclaredBefore('2025-01-01')['to'], 'la déclaration déposée');

		$eDeclaration = DeclarationLib::getLastDeclaredBefore(self::TO);

		$this->assertTrue($eDeclaration->empty() or $eDeclaration['to'] < self::TO, 'pas celle qui s\'achève le jour même');

	}

	/**
	 * L'enregistrement suit le formulaire de l'exercice de la PÉRIODE, pas celui de l'exercice
	 * sélectionné dans l'application.
	 *
	 * Les deux diffèrent tout le temps où deux exercices sont ouverts, c'est-à-dire au moment même où
	 * l'on déclare l'année écoulée. Et la divergence est silencieuse : le formulaire enregistré est
	 * juste, mais la photo de la comptabilité qui l'accompagne — celle qui dira plus tard ce qui a
	 * bougé dans le journal — serait relevée sur un autre formulaire.
	 *
	 * ⚠️ Ce test existe parce que le décor de ce fichier donne le même régime aux deux exercices :
	 * la divergence n'y apparaissait pas, et quatre relectures de suite ont trouvé ce défaut à
	 * l'exécution sans qu'aucun test ne rougisse. Il se pose donc les deux exercices lui-même.
	 */
	public function testTheSaveFollowsThePeriodFinancialYear(): void {

		// clone : FinancialYearLib::getAll() mémoïse ses éléments, écrire dessus les poserait sur
		// l'exercice que les autres méthodes du fichier reliront
		$ePeriod = clone $this->financialYear();

		if($this->requireFinancialYear($ePeriod, '2024') === FALSE) { return; }

		// L'exercice de la période déclare en CA12A ; celui que l'application a sous la main, en CA3
		$ePeriod['vatSystem'] = \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE;
		$ePeriod['vatFrequency'] = \financialYear\FinancialYear::ANNUALLY;

		$eSelected = clone $ePeriod;
		$eSelected['vatSystem'] = \financialYear\FinancialYear::REEL_NORMAL;
		$eSelected['vatFrequency'] = \financialYear\FinancialYear::QUARTERLY;

		$this->eStructure['eFinancialYear'] = $eSelected;

		$this->assertEquals(Declaration::CA12A, DeclarationLib::getCerfa($ePeriod), 'la période relève du 3517-AGR');
		$this->assertEquals(Declaration::CA3, DeclarationLib::getCerfa($eSelected), 'et l\'exercice sélectionné de la CA3 : les deux diffèrent bien');

		DeclarationLib::saveCerfa($this->eStructure, $ePeriod, self::FROM, self::TO, ['0207' => 100], self::TO);

		$eDeclaration = DeclarationLib::getByDates(self::FROM, self::TO);

		$this->assertEquals(Declaration::CA12A, $eDeclaration['cerfa'], 'le formulaire enregistré est celui de la période');

		// La photo comptable doit être relevée sur le même formulaire que celui qu'on enregistre :
		// la ligne 10 du 3517-AGR n'existe que là, la ligne 0979 de la CA3 que sur la CA3.
		$collected = $eDeclaration['collectedData'] ?? [];

		$this->assertEquals(TRUE, array_key_exists('0970', $collected), 'la photo porte une case du 3517-AGR');
		$this->assertEquals(FALSE, array_key_exists('0979', $collected), 'et aucune case propre à la CA3');

	}

	/** Les pièces du décor, chacune avec son identifiant. */
	private int $pieces = 0;

	/** Un achat à 20 % de plus au journal de 2024, dont la TVA de `$amount` entre dans la case 0702. Rend sa ligne de TVA. */
	private function addDeductibleTax(float $amount, Declaration $eDeclaration = new Declaration()): \journal\Operation {

		$hash = 'keep'.str_pad((string)++$this->pieces, 16, '0', STR_PAD_LEFT);
		$eOperation = new \journal\Operation();

		foreach([['601', $amount * 5], [\account\AccountSetting::VAT_BUY_CLASS_ACCOUNT, $amount]] as [$account, $value]) {

			$eOperation = new \journal\Operation([
				'financialYear' => $this->financialYear(),
				'accountNumber' => $account,
				'accountLabel' => \account\AccountLabelLib::pad($account),
				'date' => '2024-06-15',
				'occurredAt' => '2024-06-15',
				'description' => 'Achat du décor',
				'amount' => $value,
				'type' => \journal\Operation::DEBIT,
				'vatRate' => 20.0,
				'vatRule' => \journal\Operation::VAT_STD,
				'operation' => $eOperation,
				'hash' => $hash,
				'vatDeclaration' => $eDeclaration,
			]);

			// Hors build() : le cas ne veut que la charge et sa taxe dans la période, sans la dette de la pièce
			\journal\Operation::model()->insert($eOperation);

		}

		return $eOperation;

	}

	private function getSaved(): Declaration {
		return DeclarationLib::getByDates(self::FROM, self::TO);
	}

	private function getCollectedNow(string $field): float {
		return round((float)VatLib::getCollectedData($this->eStructure, $this->financialYear(), VatLib::getSearchForPeriod(self::FROM, self::TO), 0, $this->getSaved())[$field], 2);
	}

	/** Les cases que l'avis de l'écran annonce. */
	private function getNotice(): array {
		return VatLib::getAccountingChanges($this->eStructure, VatLib::getSearchForPeriod(self::FROM, self::TO), $this->getSaved());
	}

	/** Les cases que l'envoi aux impôts refuse (`accountingChanged`). */
	private function getRefusal(): array {
		return VatLib::getAccountingChanges($this->eStructure, VatLib::getSearchForPeriod(self::FROM, self::TO), $this->getSaved(), sending: TRUE);
	}

	/** Joue la page de l'onglet au nom d'un administrateur de la structure, l'exercice 2024 ouvert à l'écran. */
	private function replay(string $name, array $input, string $request = 'vat/vat', string $method = 'POST', ?\stdClass $data = NULL): \Throwable {

		$eUser = \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f1.admin@example.org')
			->get();

		// L'exercice regardé en mémoire seulement : l'adresse le garderait pour ce membre au-delà du test
		$viewsCached = new \ReflectionProperty(\structure\MemberLib::class, 'viewsCached');
		$viewsCachedInitial = $viewsCached->getValue();
		$viewsCached->setValue(NULL, ['structure-member-view-'.static::STRUCTURE.'-'.$eUser['id'] => ['viewAccountingYear' => $this->financialYear()['id']]] + $viewsCachedInitial);

		try {
			return $this->replayPage($request, $name, $method, $eUser, ['structure' => (string)static::STRUCTURE, 'from' => self::FROM, 'to' => self::TO] + $input, data: $data);
		} finally {
			$viewsCached->setValue(NULL, $viewsCachedInitial);
		}

	}

	/** Ce que l'écran montre de la comptabilité à cet instant, comme le formulaire le renvoie. */
	private function getScreen(): string {

		$collected = VatLib::getCollectedData($this->eStructure, $this->financialYear(), VatLib::getSearchForPeriod(self::FROM, self::TO), 0, $this->getSaved());
		$changes = $this->getSaved()->empty() ? [] : $this->getNotice();

		return json_encode([
			'fields' => array_replace($collected, array_map(fn(array $change) => $change['after'], $changes)),
			'invoicings' => [],
		]);

	}

	/**
	 * Enregistre le formulaire par sa page : les cases que porte la déclaration, comme le navigateur les renvoie, et `$changes`
	 * saisies par-dessus. `$screen` est ce que l'écran montrait, celui de l'instant par défaut, et '' ne l'envoie pas.
	 */
	private function postCerfa(array $changes = [], bool $expertMode = FALSE, ?string $screen = NULL): void {

		$screen ??= $this->getScreen();

		$eDeclaration = $this->getSaved();
		$input = $eDeclaration->empty() ? [] : array_filter($eDeclaration['data'], fn(mixed $value) => is_scalar($value));

		$thrown = $this->replay('/vat/saveCerfa', array_map(strval(...), $changes + $input) + ($expertMode ? ['expertMode' => '1'] : []) + ($screen === '' ? [] : ['accounting_shown' => $screen]));

		$this->assertTrue($thrown instanceof \ReloadAction, 'la page enregistre la déclaration ('.get_class($thrown).' '.mb_substr($thrown->getMessage(), 0, 200).')');

	}

	/** Ce que la page de la déclaration prépare pour un onglet. */
	private function openTab(string $tab, string $label): \stdClass {

		$data = new \stdClass();
		$thrown = $this->replay('/declaration-de-tva', ['tab' => $tab], method: 'GET', data: $data);

		$this->assertTrue($thrown instanceof \ViewAction, $label.' : l\'onglet '.$tab.' s\'ouvre ('.get_class($thrown).' '.mb_substr($thrown->getMessage(), 0, 200).')');

		return $data;

	}

	/**
	 * Une case vidée à la main est enregistrée vide et vaut 0 : la déclaration se rouvre sur chaque onglet, et l'historique
	 * dit son montant. La ligne des omissions seule, comme dans le formulaire ordinaire, puis toutes les cases, totaux
	 * compris, que seul le mode expert laisse vider.
	 */
	public function testAnEmptiedBoxReopensTheDeclaration(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();

		foreach([\financialYear\FinancialYear::ACCOUNTING, \financialYear\FinancialYear::CASH_RECEIPTS] as $accountingMode) {

			// Une structure non assujettie n'a pas de déclaration : la page la renvoie avant de lire une case
			$this->setRegime($accountingMode, TRUE);

			foreach([Declaration::CA3, Declaration::CA12, Declaration::CA12A] as $cerfa) {

				$label = $accountingMode.' '.$cerfa;

				if($this->getSaved()->notEmpty()) {
					DeclarationLib::delete($this->getSaved());
				}

				$this->postCerfa(['0059' => 40]);

				$eDeclaration = $this->getSaved();
				$eDeclaration['cerfa'] = $cerfa;
				DeclarationLib::update($eDeclaration, ['cerfa']);

				$this->postCerfa(['0059' => '']);

				$this->assertEquals('', $this->getSaved()['data']['0059'], $label.' : la case est enregistrée vide');
				$this->assertEquals('', $this->openTab('cerfa', $label.', case vidée')->cerfa['0059'] ?? NULL, $label.' : le formulaire la rend vide');

				$boxes = array_filter($this->getSaved()['data'], fn(mixed $value) => is_scalar($value));

				$this->assertTrue($boxes !== [], $label.' : la déclaration a des cases à vider');

				$this->postCerfa(array_map(fn(mixed $value) => '', $boxes), expertMode: TRUE);

				$this->assertEquals('', $this->getSaved()['data']['8900'], $label.' : le total est enregistré vide');

				foreach(['journal-sell', 'journal-buy', 'check', 'cerfa'] as $tab) {
					$this->openTab($tab, $label.', toutes les cases vidées');
				}

				$data = $this->openTab('history', $label.', toutes les cases vidées');

				$this->assertEquals([$this->getSaved()['id']], $data->cDeclaration->find(fn(Declaration $e) => $e['from'] === self::FROM)->getIds(), $label.' : l\'historique porte la déclaration');
				$this->assertTrue(str_contains(new DeclarationUi()->getHistory($this->eStructure, $data->cDeclaration, $data->allPeriods, $data->withAccounted), \util\TextUi::money(0.0)), $label.' : l\'historique dit un montant nul');

			}

		}

	}

	private function keepAmounts(?string $screen = NULL): void {

		$thrown = $this->replay('/vat/doKeepAmounts', ['accounting_shown' => $screen ?? $this->getScreen()]);

		$this->assertTrue($thrown instanceof \ReloadAction, 'la page garde les montants ('.get_class($thrown).' '.mb_substr($thrown->getMessage(), 0, 200).')');

	}

	/**
	 * Une déclaration enregistrée, une TVA déductible de 800 € entrée depuis au journal : réenregistrer le formulaire sans y
	 * toucher garde l'ancien montant, et l'avis comme le refus d'envoi restent, un second enregistrement compris. Une autre
	 * case modifiée au passage ne les fait pas tomber.
	 */
	public function testSavingWithoutTakingKeepsTheNotice(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();
		$this->postCerfa();

		$before = $this->getCollectedNow('0702');

		$this->assertEquals($before, round((float)$this->getSaved()['data']['0702'], 2), 'la déclaration part de la comptabilité');
		$this->assertEquals([], $this->getNotice(), 'aucun écart après l\'enregistrement');

		$this->addDeductibleTax(800.0);

		$expected = ['before' => $before, 'after' => $before + 800.0];

		foreach(['un enregistrement' => [], 'un second enregistrement' => [], 'une autre case saisie' => ['0033' => 77]] as $label => $changes) {

			$this->postCerfa($changes);

			$this->assertEquals($before, round((float)$this->getSaved()['data']['0702'], 2), $label.' : le montant enregistré reste');
			$this->assertEquals(['0702'], array_keys($this->getNotice()), $label.' : l\'avis reste, sur la seule case changée');
			$this->assertEquals($expected, array_intersect_key($this->getNotice()['0702'] ?? [], $expected), $label.' : l\'avis dit l\'ancienne valeur et celle du jour');
			$this->assertEquals(['0702'], array_keys($this->getRefusal()), $label.' : l\'envoi reste refusé');

		}

		$this->assertEquals(77.0, round((float)$this->getSaved()['data']['0033'], 2), 'l\'autre case est enregistrée');

	}

	/** La valeur du jour reprise, ou une autre saisie à la main, est un choix de la structure : l'avis et le refus tombent. */
	public function testAModifiedCaseTakesTheSnapshotOfTheDay(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();
		$this->postCerfa();

		$before = $this->getCollectedNow('0702');

		$this->addDeductibleTax(800.0);
		$this->postCerfa();
		$this->assertEquals(['0702'], array_keys($this->getNotice()), 'l\'avis est là avant la reprise');

		$this->postCerfa(['0702' => $before + 800.0]);

		$this->assertEquals([], $this->getNotice(), 'le montant du jour repris : plus d\'avis');
		$this->assertEquals([], $this->getRefusal(), 'le montant du jour repris : l\'envoi n\'est plus refusé');

		$this->addDeductibleTax(300.0);
		$this->postCerfa(['0702' => $before + 5000.0]);

		$this->assertEquals([], $this->getNotice(), 'un montant saisi à la main : plus d\'avis');
		$this->assertEquals($before + 1100.0, round((float)$this->getSaved()['collectedData']['0702'], 2), 'un montant saisi à la main : la photo est celle du jour');

		// La case corrigée à la main garde sa correction, et une écriture de plus est de nouveau annoncée
		$this->addDeductibleTax(10.0);
		$this->postCerfa();

		$this->assertEquals($before + 5000.0, round((float)$this->getSaved()['data']['0702'], 2), 'la correction reste');
		$this->assertEquals(['before' => $before + 1100.0, 'after' => $before + 1110.0], array_intersect_key($this->getNotice()['0702'] ?? [], ['before' => TRUE, 'after' => TRUE]), 'une écriture passée depuis la correction est annoncée');

	}

	/** Une écriture passée puis retirée : la comptabilité est revenue à la photo, l'avis tombe de lui-même. */
	public function testANoticeEndsWhenTheAccountingComesBack(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();
		$this->postCerfa();

		$eOperation = $this->addDeductibleTax(800.0);
		$this->postCerfa();
		$this->assertEquals(['0702'], array_keys($this->getNotice()), 'l\'avis est là');

		\journal\Operation::model()->delete($eOperation);

		$this->assertEquals([], $this->getNotice(), 'l\'écriture retirée : plus d\'avis');

	}

	/**
	 * Le geste qui garde les montants : l'avis et le refus tombent, ni les cases ni le statut ne changent, déclaration
	 * déposée comprise ; la prochaine écriture est de nouveau annoncée.
	 */
	public function testKeepingTheAmountsEndsTheNotice(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();
		$this->postCerfa();

		$before = $this->getCollectedNow('0702');

		foreach([Declaration::DRAFT, Declaration::DECLARED] as $status) {

			// Hors DeclarationLib : le dépôt rattacherait les écritures, et le cas ne veut que l'état
			Declaration::model()->whereFrom(self::FROM)->whereTo(self::TO)->update(['status' => $status, 'declaredAt' => ($status === Declaration::DRAFT) ? NULL : '2025-04-01 10:00:00']);

			// Une déclaration déposée ne lit que ses écritures rattachées, dont l'achat du premier tour
			if($status === Declaration::DECLARED) {
				\journal\Operation::model()->whereHash('LIKE', 'keep%')->update(['vatDeclaration' => $this->getSaved()]);
			}

			$this->assertEquals([], $this->getNotice(), $status.' : aucun écart au départ');

			$this->addDeductibleTax(800.0, ($status === Declaration::DRAFT) ? new Declaration() : $this->getSaved());

			$this->assertEquals(['0702'], array_keys($this->getNotice()), $status.' : l\'avis est là');

			$data = $this->getSaved()['data'];
			$this->keepAmounts();
			$eDeclaration = $this->getSaved();

			$this->assertEquals([], $this->getNotice(), $status.' : plus d\'avis');
			$this->assertEquals([], $this->getRefusal(), $status.' : l\'envoi n\'est plus refusé');
			$this->assertEquals($data, $eDeclaration['data'], $status.' : les cases ne changent pas');
			$this->assertEquals($status, $eDeclaration['status'], $status.' : le statut ne change pas');

		}

		Declaration::model()->whereFrom(self::FROM)->whereTo(self::TO)->update(['status' => Declaration::DRAFT, 'declaredAt' => NULL]);

		$this->postCerfa();
		$this->assertEquals([], $this->getNotice(), 'un enregistrement ensuite ne ramène pas l\'avis');
		$this->assertEquals($before, round((float)$this->getSaved()['data']['0702'], 2), 'et garde le montant');

		$this->addDeductibleTax(10.0);
		$this->assertEquals(['0702'], array_keys($this->getNotice()), 'l\'écriture suivante est annoncée');

	}

	/** La page ne garde ni les montants d'une période sans déclaration, ni ceux d'une déclaration figée. */
	public function testKeepingTheAmountsIsRefused(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();

		Declaration::model()->whereFrom(self::FROM)->whereTo(self::TO)->delete();
		$thrown = $this->replay('/vat/doKeepAmounts', ['accounting_shown' => $this->getScreen()]);
		$this->assertTrue($thrown instanceof \NotExpectedAction, 'sans déclaration enregistrée ('.get_class($thrown).')');

		$this->postCerfa();
		$this->addDeductibleTax(800.0);

		foreach([[], ['accounting_shown' => 'null'], ['accounting_shown' => '{"fields":12,"invoicings":[]}']] as $input) {
			$thrown = $this->replay('/vat/doKeepAmounts', $input);
			$this->assertTrue($thrown instanceof \NotExpectedAction, 'sans ce que l\'écran montrait ('.json_encode($input).', '.get_class($thrown).')');
			$this->assertEquals(['0702'], array_keys($this->getNotice()), 'l\'avis reste');
		}

		// Hors DeclarationLib : seul l'état que pose la création des écritures de liquidation compte ici
		Declaration::model()->whereFrom(self::FROM)->whereTo(self::TO)->update(['accountedWithOperations' => TRUE]);

		$thrown = $this->replay('/vat/doKeepAmounts', ['accounting_shown' => $this->getScreen()]);

		$this->assertTrue(($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Declaration::status.locked')), 'une déclaration figée ('.get_class($thrown).')');

		Declaration::model()->whereFrom(self::FROM)->whereTo(self::TO)->update(['accountedWithOperations' => FALSE]);
		$this->assertEquals(['0702'], array_keys($this->getNotice()), 'l\'avis reste');

	}

	/** En mode expert, la même règle vaut sur les saisies gardées telles quelles. */
	public function testExpertModeKeepsTheNotice(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();
		$this->postCerfa(expertMode: TRUE);
		$this->postCerfa(['0702' => $this->getCollectedNow('0702')], TRUE);

		$before = $this->getCollectedNow('0702');

		$this->addDeductibleTax(800.0);
		$this->postCerfa(expertMode: TRUE);

		$this->assertEquals(TRUE, $this->getSaved()['expertMode'], 'mode expert enregistré');
		$this->assertEquals(['0702'], array_keys($this->getNotice()), 'l\'avis reste');

		$this->postCerfa(['0702' => $before + 800.0], TRUE);
		$this->assertEquals([], $this->getNotice(), 'le montant du jour repris : plus d\'avis');

	}

	/** Une case que l'enregistrement ne porte pas, un repère que le mode expert ne reçoit pas du formulaire, n'a pas de montant à garder, et prend la photo du jour quand rien ne dit ce que l'écran montrait. */
	public function testAFieldOutOfTheSaveTakesTheSnapshotOfTheDay(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();

		$save = fn() => DeclarationLib::saveCerfa($this->eStructure, $this->financialYear(), self::FROM, self::TO, ['0207' => 100], self::TO, TRUE);

		$save();
		$before = $this->getCollectedNow('0702');
		$this->addDeductibleTax(800.0);
		$save();

		$this->assertEquals($before + 800.0, round((float)$this->getSaved()['collectedData']['0702'], 2), 'la photo du jour');

	}

	/**
	 * Une photo d'avant la clé de la base basculée, réenregistrée sans rien reprendre : la case changée garde l'ancienne
	 * valeur, et la photo suit désormais la règle du jour. Une photo absente prend celle du jour.
	 */
	public function testAnOldSnapshotKeepsTheChangedCase(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();
		$this->postCerfa();

		$eDeclaration = $this->getSaved();
		$before = round((float)$eDeclaration['data']['0702'], 2);

		// Sans build() : le décor remet la photo qu'un enregistrement d'avant la clé écrivait
		Declaration::model()->update($eDeclaration, ['collectedData' => array_diff_key($eDeclaration['collectedData'], [VatLib::FLIP_BASE_KEY => TRUE])]);

		$this->addDeductibleTax(800.0);
		$this->postCerfa();

		$this->assertEquals($before, round((float)$this->getSaved()['collectedData']['0702'], 2), 'l\'ancienne valeur reste dans la photo');
		$this->assertTrue($this->getSaved()['collectedData'][VatLib::FLIP_BASE_KEY] ?? FALSE, 'la photo suit la règle du jour');
		$this->assertEquals(['0702'], array_keys($this->getNotice()), 'l\'avis reste');

		Declaration::model()->update($eDeclaration, ['collectedData' => NULL]);
		$this->postCerfa();

		$this->assertEquals($before + 800.0, round((float)$this->getSaved()['collectedData']['0702'], 2), 'sans photo, celle du jour');

	}

	/** Un montant saisi à la main que la comptabilité a rejoint depuis n'est plus un écart : l'enregistrer fait tomber l'avis. */
	public function testAnAmountTheAccountingReachesTakesTheSnapshot(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();
		$this->postCerfa();

		$before = $this->getCollectedNow('0702');

		$this->postCerfa(['0702' => $before + 800.0]);
		$this->addDeductibleTax(800.0);
		$this->assertEquals(['0702'], array_keys($this->getNotice()), 'la comptabilité a changé depuis la photo');

		$this->postCerfa();

		$this->assertEquals([], $this->getNotice(), 'le montant enregistré est celui du jour');

	}

	/**
	 * Une case qui n'est servie qu'avec un montant (B5 et le détail de la ligne 21 de la CA3), absente de la photo jusqu'à un
	 * avoir de 1 000 000 € HT à 20 % qui dépasse les ventes du trimestre : réenregistrer sans rien reprendre laisse l'avis
	 * entier, et reprendre les montants du jour le retire.
	 */
	public function testAServedFieldKeepsTheNotice(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();
		\journal\HistoryFixtureTest::vatSettings($this->eStructure, $this->financialYear(), \financialYear\FinancialYear::SIMPLIFIE_AGRICOLE, \financialYear\FinancialYear::QUARTERLY);

		$from = '2024-01-01';
		$to = '2024-03-31';

		$get = fn(): Declaration => DeclarationLib::getByDates($from, $to);
		$getNotice = fn(): array => VatLib::getAccountingChanges($this->eStructure, VatLib::getSearchForPeriod($from, $to), $get());

		$save = function(array $changes = [], ?array $shown = NULL) use($from, $to, $get, $getNotice): void {

			$eDeclaration = $get();
			$input = $changes + ($eDeclaration->empty() ? [] : array_filter($eDeclaration['data'], fn(mixed $value) => is_scalar($value)));
			// Le formulaire porte ces deux cases vides quand elles ne sont pas servies, et le navigateur les renvoie
			$input += ['0036' => '0', '0059-other' => '0'];

			$search = VatLib::getSearchForPeriod($from, $to);
			$shown ??= DeclarationLib::getShown(VatLib::getCollectedData($this->eStructure, $this->financialYear(), $search, 0, $eDeclaration), $eDeclaration->empty() ? [] : $getNotice(), []);

			$data = VatLib::getVatDataToSave($this->eStructure, $this->financialYear(), $search, $input, FALSE, $eDeclaration);
			DeclarationLib::saveCerfa($this->eStructure, $this->financialYear(), $from, $to, $data, $to, FALSE, $eDeclaration, shown: $shown);

		};

		$save();
		$this->assertEquals(Declaration::CA3, $get()['cerfa'], 'la CA3 du trimestre');
		$this->assertFalse(array_key_exists('0036', $get()['collectedData']), 'B5 n\'est pas servie');

		$eOperation = new \journal\Operation();

		foreach([['701', 1000000.0], [\account\AccountSetting::VAT_SELL_CLASS_ACCOUNT, 200000.0]] as [$account, $value]) {

			$eOperation = new \journal\Operation([
				'financialYear' => $this->financialYear(),
				'accountNumber' => $account,
				'accountLabel' => \account\AccountLabelLib::pad($account),
				'date' => '2024-02-15',
				'occurredAt' => '2024-02-15',
				'description' => 'Avoir du décor',
				'amount' => $value,
				'type' => \journal\Operation::DEBIT,
				'vatRate' => 20.0,
				'vatRule' => \journal\Operation::VAT_STD,
				'operation' => $eOperation,
				'hash' => 'keepcreditnote000000',
			]);

			// Hors build() : le cas ne veut que le produit et sa taxe, sans la créance de la pièce
			\journal\Operation::model()->insert($eOperation);

		}

		$notice = $getNotice();
		$this->assertTrue(isset($notice['0036']) and $notice['0036']['before'] === 0.0, 'l\'avis annonce la ligne B5');

		$save();
		$noticeSaved = $getNotice();
		ksort($notice);
		ksort($noticeSaved);
		$this->assertEquals($notice, $noticeSaved, 'l\'avis reste entier');

		$save(array_map(fn(array $change) => $change['after'], $notice));
		$this->assertEquals([], $getNotice(), 'les montants du jour repris : plus d\'avis');

		// L'avoir parti, la comptabilité ne sert plus B5
		\journal\Operation::model()->whereHash('keepcreditnote000000')->delete();

		$notice = $getNotice();
		$this->assertTrue(isset($notice['0036']) and $notice['0036']['after'] === 0.0, 'l\'avis annonce la ligne B5 vidée');

		$save();
		$this->assertEquals($notice, $getNotice(), 'l\'avis reste entier, B5 vidée');

		$save(array_map(fn(array $change) => $change['after'], $notice));
		$this->assertEquals([], $getNotice(), 'B5 vidée reprise : plus d\'avis');

		// Saisie à la main sur une ligne que la comptabilité ne sert pas, l'écran envoyé
		$save(['0036' => 50], ['fields' => [], 'invoicings' => []]);
		$this->assertFalse(array_key_exists('0036', $get()['collectedData']), 'la photo ne gagne pas une case non servie');

	}

	/**
	 * Une écriture passée entre l'affichage et le geste n'a été vue par personne. L'avis montre 800 € de plus, 300 € arrivent,
	 * la structure reprend 800 € et enregistre : l'avis reste pour 300 €, et l'envoi est refusé.
	 */
	public function testAnEntryUnseenWhenTakingIsStillAnnounced(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();
		$this->postCerfa();

		$before = $this->getCollectedNow('0702');

		$this->addDeductibleTax(800.0);
		$screen = $this->getScreen();
		$this->addDeductibleTax(300.0);

		$this->postCerfa(['0702' => $before + 800.0], screen: $screen);

		$expected = ['before' => $before + 800.0, 'after' => $before + 1100.0];
		$this->assertEquals($expected, array_intersect_key($this->getNotice()['0702'] ?? [], $expected), 'l\'avis reste pour l\'écriture non vue');
		$this->assertEquals(['0702'], array_keys($this->getRefusal()), 'l\'envoi reste refusé');

		$this->postCerfa(['0702' => $before + 1100.0]);
		$this->assertEquals([], $this->getNotice(), 'le second écart repris : plus d\'avis');

	}

	/** Le même décalage au geste qui garde les montants : seul l'écart affiché est accepté. */
	public function testAnEntryUnseenWhenKeepingIsStillAnnounced(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();
		$this->postCerfa();

		$before = $this->getCollectedNow('0702');

		$this->addDeductibleTax(10.0);
		$screen = $this->getScreen();
		$this->addDeductibleTax(500.0);

		$this->keepAmounts($screen);

		$expected = ['before' => $before + 10.0, 'after' => $before + 510.0];
		$this->assertEquals($expected, array_intersect_key($this->getNotice()['0702'] ?? [], $expected), 'l\'avis reste pour l\'écriture non vue');
		$this->assertEquals(['0702'], array_keys($this->getRefusal()), 'l\'envoi reste refusé');

	}

	/** Le premier enregistrement suit la même règle : une écriture passée depuis l'ouverture du formulaire est annoncée. */
	public function testAnEntryUnseenAtTheFirstSaveIsAnnounced(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();
		Declaration::model()->whereFrom(self::FROM)->whereTo(self::TO)->delete();

		$before = $this->getCollectedNow('0702');
		$screen = $this->getScreen();
		$this->addDeductibleTax(800.0);

		$this->postCerfa(['0702' => $before], screen: $screen);

		$expected = ['before' => $before, 'after' => $before + 800.0];
		$this->assertEquals($expected, array_intersect_key($this->getNotice()['0702'] ?? [], $expected), 'l\'écriture non vue est annoncée');

	}

	/**
	 * Un formulaire qui ne dit pas ce qu'il montrait, ouvert avant que l'écran ne l'envoie, ou qui le dit mal : changer une
	 * case qui compte les factures d'achat reçues est refusé, et la déclaration reste telle quelle, le même montant que le
	 * jour compris. Sans y toucher, l'enregistrement passe et laisse l'avis. Le même envoi passe une fois l'écran dit.
	 */
	public function testAnUnreadableScreenIsRefused(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();
		$this->postCerfa();

		$before = $this->getCollectedNow('0702');
		$this->addDeductibleTax(800.0);

		$screens = [
			'absent' => '',
			'hors JSON' => '{"fields":',
			'sans factures' => json_encode(['fields' => ['0702' => $before + 800.0]]),
		];

		foreach($screens as $label => $screen) {

			foreach(['0702' => $before + 100.0, '0703' => 41.0, '0059' => 42.0, '0600' => 43.0] as $field => $amount) {
				$this->assertUnseenRefused([$field => $amount], $screen, $label.', '.$field);
			}

			$this->assertUnseenRefused(['0702' => $before + 800.0], $screen, $label.', le montant du jour');

			$this->postCerfa(['0033' => 77], screen: $screen);
			$this->assertEquals(77.0, (float)$this->getSaved()['data']['0033'], $label.' : une autre case passe');
			$this->assertEquals(['0702'], array_keys($this->getNotice()), $label.' : l\'avis reste');

		}

		$this->postCerfa(['0702' => $before + 800.0]);
		$this->assertEquals([], $this->getNotice(), 'l\'écran dit, le même envoi passe');

	}

	/** Au premier enregistrement, sans rien pour dire ce que l'écran montrait, seul le montant de la comptabilité du jour passe. */
	public function testAFirstSaveWithoutItsScreenOnlyTakesTheAccounting(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();

		$today = $this->getCollectedNow('0702');

		$this->assertUnseenRefused(['0702' => $today + 20.0], '', 'premier enregistrement');

		$this->postCerfa(['0702' => $today], screen: '');
		$this->assertEquals($today, (float)$this->getSaved()['data']['0702'], 'au montant du jour, la déclaration est enregistrée');

	}

	/** L'enregistrement des cases `$changes` est refusé, et rien n'est écrit. */
	private function assertUnseenRefused(array $changes, string $screen, string $label): void {

		$before = $this->getSaved();
		$input = $before->empty() ? [] : array_filter($before['data'], fn(mixed $value) => is_scalar($value));

		$thrown = $this->replay('/vat/saveCerfa', array_map(strval(...), $changes + $input) + ($screen === '' ? [] : ['accounting_shown' => $screen]));

		$this->assertTrue($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Declaration::accountingUnseen'), $label.' : refusé ('.get_class($thrown).' '.mb_substr($thrown->getMessage(), 0, 200).')');

		$after = $this->getSaved();

		$this->assertEquals($before->empty() ? NULL : [$before['data'], $before['collectedData'], $before['updatedAt']], $after->empty() ? NULL : [$after['data'], $after['collectedData'], $after['updatedAt']], $label.' : rien n\'est écrit');

	}

	/**
	 * Une valeur affichée qui ne se lit pas comme un nombre n'est pas tenue pour vue : l'enregistrement passe, et l'avis reste.
	 */
	public function testAnUnreadableValueKeepsTheNotice(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();
		$this->postCerfa();

		$before = $this->getCollectedNow('0702');
		$this->addDeductibleTax(800.0);

		$amount = $before + 100.0;

		foreach(['un texte' => (string)($before + 800.0), 'un tableau' => [$before + 800.0]] as $label => $value) {
			$this->postCerfa(['0702' => ++$amount], screen: json_encode(['fields' => ['0702' => $value], 'invoicings' => ['x']]));
			$this->assertEquals($before, round((float)$this->getSaved()['collectedData']['0702'], 2), $label.' : la photo garde l\'ancienne valeur');
			$this->assertEquals(['0702'], array_keys($this->getNotice()), $label.' : l\'avis reste');
		}

	}

	/** Rien de ce que l'écran renvoie n'entre dans la déclaration hors des cases qu'elle connait. */
	public function testTheScreenOnlyBringsKnownFields(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$this->reopen();
		$this->postCerfa();

		$screen = json_decode($this->getScreen(), TRUE);
		$screen['fields'] += ['inconnue' => 12, DeclarationPurchaseLib::COLLECTED_KEY => 5, VatLib::FLIP_BASE_KEY => 0];
		$screen['invoicings'] = [999999999];

		$this->postCerfa(['0702' => 4321], screen: json_encode($screen));

		$eDeclaration = $this->getSaved();

		$this->assertFalse(array_key_exists('inconnue', $eDeclaration['collectedData']), 'une case inconnue n\'entre pas dans la photo');
		$this->assertTrue($eDeclaration['collectedData'][VatLib::FLIP_BASE_KEY], 'la règle de la base reste celle du serveur');
		$this->assertDiffer(5.0, $eDeclaration['collectedData'][DeclarationPurchaseLib::COLLECTED_KEY] ?? NULL, 'ni la liste des factures');
		$this->assertFalse(array_key_exists('accounting_shown', $eDeclaration['data']), 'ni ce champ dans les cases');

	}

	/**
	 * Le crédit reporté quitte la comptabilité quand la déclaration précédente repasse en brouillon : 2023 déposée avec un
	 * crédit de 100 €, 2024 enregistrée à 100, 2023 rouverte, 2024 réenregistrée sans rien reprendre, 2023 déposée à 40.
	 * L'avis reste à chaque étape. Le même parcours où la structure garde ses 100 pendant que 2023 est rouverte : l'avis
	 * tombe, et revient au dépôt à 40.
	 */
	public function testAReopenedCreditKeepsTheNotice(): void {

		if($this->requireFinancialYear($this->financialYear(), '2024') === FALSE) { return; }

		$field = Ca12a_2025Lib::PREVIOUS_CREDIT_FIELD;

		foreach(['sans rien garder' => FALSE, 'montants gardés' => TRUE] as $label => $isKeeping) {

			$this->tearDown();
			$this->setUp();
			$this->reopen();

			Declaration::model()->whereTo('<=', self::TO)->delete();

			// Sans build() ni DeclarationLib : le cas ne veut que le crédit que porte la déclaration précédente et son statut
			$eDeclarationPrevious = new Declaration([
				'from' => '2023-01-01',
				'to' => '2023-12-31',
				'limit' => '2024-05-04',
				'status' => Declaration::DECLARED,
				'declaredAt' => '2024-05-01 10:00:00',
				'cerfa' => Declaration::CA12A,
				'cerfaYear' => 2023,
				'data' => ['8003' => 100],
				'expertMode' => TRUE,
				'accountedWithOperations' => FALSE,
				'financialYear' => $this->financialYear(),
			]);
			Declaration::model()->insert($eDeclarationPrevious);

			$setPrevious = fn(string $status, float $credit) => Declaration::model()->update($eDeclarationPrevious, ['status' => $status, 'data' => ['8003' => $credit]]);

			$setPrevious(Declaration::DECLARED, 100.0);
			$this->postCerfa();
			$this->assertEquals(100.0, round((float)$this->getSaved()['data'][$field], 2), $label.' : 2024 part du crédit de 100');
			$this->assertEquals([], $this->getNotice(), $label.' : aucun écart au départ');

			$setPrevious(Declaration::DRAFT, 100.0);
			$this->assertEquals([$field], array_keys($this->getNotice()), $label.' : 2023 rouverte, l\'avis est là');

			if($isKeeping) {
				$this->keepAmounts();
				$this->assertEquals([], $this->getNotice(), $label.' : plus d\'avis');
			} else {
				$this->postCerfa();
				$this->assertEquals([$field], array_keys($this->getNotice()), $label.' : 2024 réenregistrée, l\'avis reste');
				$this->assertEquals([$field], array_keys($this->getRefusal()), $label.' : 2024 réenregistrée, l\'envoi est refusé');
			}

			$setPrevious(Declaration::DECLARED, 40.0);
			$expected = ['before' => $isKeeping ? 0.0 : 100.0, 'after' => 40.0];
			$this->assertEquals($expected, array_intersect_key($this->getNotice()[$field] ?? [], $expected), $label.' : 2023 déposée à 40');
			$this->assertEquals([$field], array_keys($this->getRefusal()), $label.' : l\'envoi est refusé');

			$this->postCerfa([$field => 40]);
			$this->assertEquals([], $this->getNotice(), $label.' : le crédit du jour repris, plus d\'avis');

		}

	}

	/** Enregistrée de nouveau après sa comptabilisation, la déclaration est à déposer : elle ne se paie qu'ensuite. */
	public function testThePaymentPageRefusesACorrectedDeclaration(): void {

		$this->reopen();
		$this->save([]);

		DeclarationLib::declare($this->getSaved());
		DeclarationLib::account($this->getSaved());

		$this->assertTrue($this->getSaved()->acceptPay(), 'contrôle du décor : la page propose de la payer');

		$this->save([]);

		$eDeclaration = $this->getSaved();
		$input = ['id' => (string)$eDeclaration['id']];

		$this->assertEquals([Declaration::DRAFT, TRUE], [$eDeclaration['status'], $eDeclaration->isAccounted()], 'contrôle du décor : un brouillon qui garde la date de sa comptabilisation');

		$thrown = $this->replay('doUpdatePaymentStatus', $input, 'vat/declaration');

		$this->assertTrue(($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Declaration::status.changed')), 'le paiement est refusé, et la personne lit pourquoi : '.$this->describeThrown($thrown));
		$this->assertEquals([Declaration::DRAFT, NULL], [$this->getSaved()['status'], $this->getSaved()['paidAt']], 'la déclaration reste à déposer');

		DeclarationLib::declare($this->getSaved());

		$thrown = $this->replay('doUpdatePaymentStatus', $input, 'vat/declaration');

		$this->assertTrue($thrown instanceof \ReloadAction, 'déposée de nouveau, elle se paie : '.$this->describeThrown($thrown));
		$this->assertEquals(Declaration::PAID, $this->getSaved()['status'], 'et son statut le dit');

	}

	/** « J'ai payé », par sa page : la déclaration comptabilisée est payée, et un second envoi ne l'écrit pas deux fois. */
	public function testThePaymentPageMarksTheDeclarationPaid(): void {

		$this->reopen();
		$this->save([]);

		DeclarationLib::declare($this->getSaved());
		DeclarationLib::account($this->getSaved());

		$input = ['id' => (string)$this->getSaved()['id']];

		$thrown = $this->replay('doUpdatePaymentStatus', $input, 'vat/declaration');

		$this->assertTrue($thrown instanceof \ReloadAction, 'le paiement est accepté : '.$this->describeThrown($thrown));
		$this->assertEquals(Declaration::PAID, $this->getSaved()['status'], 'la déclaration est payée');
		$this->assertTrue($this->getSaved()->isPaid(), 'avec sa date');

		$thrown = $this->replay('doUpdatePaymentStatus', $input, 'vat/declaration');

		$this->assertTrue(($thrown instanceof \FailAction and $thrown->getFailWatch()->has('Declaration::status.alreadyPaid')), 'le second envoi est refusé, et la personne lit pourquoi : '.$this->describeThrown($thrown));
		$this->assertEquals(1, count(array_filter($this->history($this->getSaved()), fn($action) => $action === DeclarationHistory::PAY)), 'l\'historique ne porte qu\'un paiement');

	}

}
?>
