<?php
namespace financialYear;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le nombre d'associés exploitants d'un exercice n'est écrit que si la structure l'a choisi.
 *
 * Le menu du formulaire s'ouvrait sur 1 quand l'exercice n'avait pas de nombre, et tout enregistrement écrivait 1 : une
 * EARL de trois associés en déclarait un seul, et le plafond de la déduction pour épargne de précaution se comptait
 * pour un (relevé le 2026-12-22). Une EARL garde maintenant un nombre inconnu, un GAEC le doit, une autre forme garde
 * ce que la base porte. L'exercice suivant reprend l'impôt sur les bénéfices sans regarder ce nombre.
 *
 * L'envoi est celui du formulaire que la page rend, lu comme un navigateur le lit : un menu sans option choisie envoie
 * sa première option. L'exercice du test suit le dernier de la F5 du décor, une EARL, dans la transaction.
 *
 * Lancement : dev/test package=financialYear file=OperatingAssociates
 */
class OperatingAssociatesTest extends \account\AccountingApiTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	const ADMIN = 'decor.f5.admin@example.org';

	const EARL = \structure\StructureSetting::CATEGORIE_EARL;
	const GAEC = \structure\StructureSetting::CATEGORIE_GAEC;
	const SCEA = 6597;
	const INDIVIDUAL = \structure\StructureSetting::CATEGORIE_JURIDIQUE_ENTREPRENEUR_INDIVIDUEL;

	/** Les régimes que chaque tenue permet, avec l'impôt sur les bénéfices que l'exercice porte. */
	const TAX_SYSTEMS = [
		FinancialYear::ACCOUNTING => [
			[FinancialYear::MICRO_BA, NULL],
			[FinancialYear::BA_REEL_SIMPLIFIE, FinancialYear::IR],
			[FinancialYear::BA_REEL_NORMAL, FinancialYear::IR],
			[FinancialYear::BA_REEL_SIMPLIFIE, FinancialYear::IS],
		],
		FinancialYear::CASH_RECEIPTS => [
			[FinancialYear::MICRO_BA, NULL],
		],
	];

	public function testEarlWithoutNumberKeepsItUnknown(): void {

		$this->eachTaxSystem(function(string $label, array $values): void {

			$eFinancialYear = $this->createFinancialYear($values + ['legalCategory' => self::EARL, 'associates' => NULL]);
			$fields = $this->getUpdateFields($eFinancialYear);

			$this->assertEquals('', $fields['associates'] ?? 'absent', $label.'le menu s\'ouvre sur l\'option vide');

			$thrown = $this->postUpdate($fields);

			$this->assertTrue($thrown instanceof \ReloadAction, $label.'l\'exercice s\'enregistre sans répondre ('.$this->describeThrown($thrown).')');
			$this->assertEquals(NULL, $this->reload($eFinancialYear)['associates'], $label.'le nombre reste inconnu');

		});

	}

	/** Le geste du signalement : seule une date change. */
	public function testChangingADateWritesNoNumber(): void {

		$eFinancialYear = $this->createFinancialYear(['legalCategory' => self::EARL, 'associates' => NULL]);
		$endDate = date('Y-m-t', strtotime($eFinancialYear['startDate'].' + 5 MONTHS'));

		$thrown = $this->postUpdate(['endDate' => $endDate] + $this->getUpdateFields($eFinancialYear));

		$this->assertTrue($thrown instanceof \ReloadAction, 'la date s\'enregistre ('.$this->describeThrown($thrown).')');

		$eFinancialYearSaved = $this->reload($eFinancialYear);

		$this->assertEquals($endDate, $eFinancialYearSaved['endDate'], 'la date est écrite');
		$this->assertEquals(NULL, $eFinancialYearSaved['associates'], 'et le nombre reste inconnu');

	}

	public function testEarlChoosesANumberThenRemovesIt(): void {

		$eFinancialYear = $this->createFinancialYear(['legalCategory' => self::EARL, 'associates' => NULL]);

		$this->postUpdate(['associates' => '3'] + $this->getUpdateFields($eFinancialYear));
		$this->assertEquals(3, $this->reload($eFinancialYear)['associates'], 'le nombre choisi est écrit');

		$fields = $this->getUpdateFields($eFinancialYear);
		$this->assertEquals('3', $fields['associates'], 'le formulaire rouvert le montre');

		$this->postUpdate(['associates' => ''] + $fields);
		$this->assertEquals(NULL, $this->reload($eFinancialYear)['associates'], 'l\'option vide le retire');

	}

	/** Sans nombre, un GAEC est refusé à son champ et rien ne s'écrit, que le nombre soit inconnu ou nul. */
	public function testGaecOwesItsNumber(): void {

		$this->eachTaxSystem(function(string $label, array $values): void {

			foreach([NULL, 0] as $associates) {

				$eFinancialYear = $this->createFinancialYear($values + ['legalCategory' => self::GAEC, 'gaecFormat' => FinancialYear::TOTAL, 'associates' => $associates]);
				$fields = $this->getUpdateFields($eFinancialYear);

				$this->assertEquals('', $fields['associates'] ?? 'absent', $label.'le menu s\'ouvre sur l\'option vide');

				$thrown = $this->postUpdate(['gaecFormat' => FinancialYear::PARTIAL] + $fields);

				$this->assertEquals(['FinancialYear::associates.gaec'], $this->getFails($thrown), $label.'le nombre est demandé');

				$eFinancialYearSaved = $this->reload($eFinancialYear);
				$this->assertEquals([FinancialYear::TOTAL, $associates], [$eFinancialYearSaved['gaecFormat'], $eFinancialYearSaved['associates']], $label.'rien n\'est écrit');

				$this->postUpdate(['associates' => '2'] + $fields);
				$this->assertEquals(2, $this->reload($eFinancialYear)['associates'], $label.'le même envoi passe avec un nombre');

			}

		});

	}

	/** L'écran de TVA d'un GAEC incomplet demande les deux réponses sur sa propre route, avec le même menu. */
	public function testVatScreenOfGaecOwesItsNumber(): void {

		$eFinancialYear = $this->createFinancialYear(['legalCategory' => self::GAEC, 'gaecFormat' => NULL, 'associates' => NULL]);
		$eFinancialYear['hasVat'] = TRUE;
		$eFinancialYear['hasDeclared'] = FALSE;
		$eFinancialYear['cDeclarationDraft'] = new \Collection();

		\user\ConnectionLib::setOnline($this->getAdministrator());
		$fields = $this->getFields(new \vat\VatUi()->getGaecInformation(\structure\Structure::getConnected(), $eFinancialYear));
		\user\ConnectionLib::setOnline(new \user\User());

		$this->assertEquals('', $fields['associates'] ?? 'absent', 'le menu s\'ouvre sur l\'option vide');

		$post = fn(array $input) => $this->replayPage('financialYear/index', 'doUpdateGaec', 'POST', $this->getAdministrator(), $input);

		$this->assertEquals(['FinancialYear::associates.gaec'], $this->getFails($post(['gaecFormat' => FinancialYear::TOTAL] + $fields)), 'le nombre est demandé');
		$this->assertEquals(NULL, $this->reload($eFinancialYear)['gaecFormat'], 'et le type du même envoi n\'est pas écrit');

		$post(['gaecFormat' => FinancialYear::TOTAL, 'associates' => '2'] + $fields);

		$eFinancialYearSaved = $this->reload($eFinancialYear);
		$this->assertEquals([FinancialYear::TOTAL, 2], [$eFinancialYearSaved['gaecFormat'], $eFinancialYearSaved['associates']], 'les deux réponses sont écrites');

	}

	/** Le champ est masqué sous les autres formes : l'enregistrement laisse ce que la base porte. */
	public function testOtherFormsKeepWhatIsStored(): void {

		$this->eachTaxSystem(function(string $label, array $values): void {

			foreach([self::INDIVIDUAL, self::SCEA] as $legalCategory) {

				foreach([NULL, 1, 3] as $associates) {

					$eFinancialYear = $this->createFinancialYear($values + ['legalCategory' => $legalCategory, 'associates' => $associates]);
					$thrown = $this->postUpdate($this->getUpdateFields($eFinancialYear));

					$this->assertTrue($thrown instanceof \ReloadAction, $label.'forme '.$legalCategory.', enregistrée ('.$this->describeThrown($thrown).')');
					$this->assertEquals($associates, $this->reload($eFinancialYear)['associates'], $label.'forme '.$legalCategory.', '.json_encode($associates).' laissé tel quel');

				}

			}

		});

	}

	/** Le menu va de 1 à 9, et l'API écrit au-delà : le nombre enregistré y entre, à la borne comme plus loin. */
	public function testNumberBeyondTheMenuIsKept(): void {

		foreach([9, 10, 12] as $associates) {

			$eFinancialYear = $this->createFinancialYear(['legalCategory' => self::EARL, 'associates' => $associates]);

			$this->postUpdate($this->getUpdateFields($eFinancialYear));
			$this->assertEquals($associates, $this->reload($eFinancialYear)['associates'], $associates.' associés restent enregistrés');

		}

	}

	public function testChangingFormInTheSameForm(): void {

		$eFinancialYear = $this->createFinancialYear(['legalCategory' => self::EARL, 'associates' => NULL]);
		$fields = ['legalCategory' => (string)self::GAEC, 'gaecFormat' => FinancialYear::TOTAL] + $this->getUpdateFields($eFinancialYear);

		$this->assertEquals(['FinancialYear::associates.gaec'], $this->getFails($this->postUpdate($fields)), 'une EARL sans nombre qui devient un GAEC le doit');

		$this->postUpdate(['associates' => '2'] + $fields);
		$eFinancialYearSaved = $this->reload($eFinancialYear);
		$this->assertEquals([self::GAEC, 2], [$eFinancialYearSaved['legalCategory'], $eFinancialYearSaved['associates']], 'avec son nombre, la forme change');

		$this->postUpdate(['legalCategory' => (string)self::EARL, 'associates' => ''] + $this->getUpdateFields($eFinancialYear));
		$eFinancialYearSaved = $this->reload($eFinancialYear);
		$this->assertEquals([self::EARL, NULL], [$eFinancialYearSaved['legalCategory'], $eFinancialYearSaved['associates']], 'un GAEC qui devient une EARL peut retirer le sien');

	}

	/** L'exercice créé après une EARL ou un exploitant individuel sans nombre : son impôt suit, son nombre reste inconnu. */
	public function testCreationFormAfterAnExerciseWithoutNumber(): void {

		foreach([self::EARL, self::INDIVIDUAL] as $legalCategory) {

			$eFinancialYear = $this->createFinancialYear(['legalCategory' => $legalCategory, 'associates' => NULL, 'incomeTax' => FinancialYear::IS]);

			// Sans ClosingLib, qui jouerait la clôture : le cas ne veut que libérer une place d'exercice ouvert
			FinancialYear::model()
				->whereId('!=', $eFinancialYear['id'])
				->update(['status' => FinancialYear::CLOSE]);
			FinancialYearLib::deleteCache($this->eStructure);

			$thrown = $this->replayPage('financialYear/index', 'create', 'GET', $this->getAdministrator(), ['structure' => (string)self::STRUCTURE]);
			$this->assertTrue($thrown instanceof \ViewAction, 'le formulaire de création s\'ouvre ('.$this->describeThrown($thrown).')');

			$eStructure = \structure\Structure::getConnected();
			$eStructure['eFinancialYear'] = $eFinancialYear;

			$fields = $this->getFields(new FinancialYearUi()->createForm($eStructure, $this->getElementReplayed()));
			$this->assertEquals('', $fields['associates'] ?? 'absent', 'forme '.$legalCategory.' : le menu s\'ouvre sur l\'option vide');

			$thrown = $this->replayPage('financialYear/index', 'doCreate', 'POST', $this->getAdministrator(), $fields);
			$this->assertTrue($thrown instanceof \RedirectAction, 'forme '.$legalCategory.' : l\'exercice est créé ('.$this->describeThrown($thrown).')');

			FinancialYearLib::deleteCache($this->eStructure);
			$eFinancialYearNext = FinancialYearLib::getLastFinancialYear();

			$this->assertTrue($eFinancialYearNext['startDate'] > $eFinancialYear['endDate'], 'forme '.$legalCategory.' : c\'est bien le suivant');
			$this->assertEquals([FinancialYear::IS, NULL], [$eFinancialYearNext['incomeTax'], $eFinancialYearNext['associates']], 'forme '.$legalCategory.' : l\'impôt est repris, le nombre reste inconnu');

		}

	}

	/**
	 * L'exercice créé d'après son voisin sans formulaire, comme par l'import d'un FEC : l'impôt suit quels que soient la
	 * forme, le nombre d'associés et le type de GAEC du voisin, et reste absent quand le voisin n'en porte pas.
	 */
	public function testNeighbourGivesItsIncomeTax(): void {

		foreach([
			[self::EARL, NULL, NULL],
			[self::EARL, NULL, 2],
			[self::INDIVIDUAL, NULL, NULL],
			[self::INDIVIDUAL, NULL, 1],
			[self::SCEA, NULL, NULL],
			[self::GAEC, NULL, NULL],
			[self::GAEC, FinancialYear::TOTAL, 2],
		] as [$legalCategory, $gaecFormat, $associates]) {

			foreach([FinancialYear::IR, FinancialYear::IS, NULL] as $incomeTax) {

				$label = 'forme '.$legalCategory.', '.json_encode([$gaecFormat, $associates, $incomeTax]).' : ';

				[$fails, $eFinancialYearNext] = $this->buildNext(['legalCategory' => $legalCategory, 'gaecFormat' => $gaecFormat, 'associates' => $associates, 'incomeTax' => $incomeTax]);

				$this->assertEquals([], $fails, $label.'aucun refus');
				$this->assertEquals(
					[$incomeTax, $gaecFormat, $associates],
					[$eFinancialYearNext['incomeTax'] ?? NULL, $eFinancialYearNext['gaecFormat'] ?? NULL, $eFinancialYearNext['associates'] ?? NULL],
					$label.'l\'impôt, le type et le nombre du voisin'
				);

			}

		}

	}

	/** Ce qui se refusait d'un voisin se refuse encore : l'impôt que son plan exclut, et un GAEC renseigné à moitié. */
	public function testNeighbourRefusals(): void {

		foreach([NULL, 1] as $associates) {

			$association = ['legalCategory' => \structure\StructureSetting::CATEGORIE_JURIDIQUE_AUTRE, 'plan' => FinancialYear::ASSOCIATION, 'associates' => $associates];

			[$fails] = $this->buildNext($association + ['incomeTax' => FinancialYear::IR]);
			$this->assertEquals(['FinancialYear::incomeTax.neighbour'], $fails, 'l\'impôt sur le revenu d\'une association ne se recopie pas, nombre '.json_encode($associates));

			[$fails, $eFinancialYearNext] = $this->buildNext($association + ['incomeTax' => FinancialYear::IS]);
			$this->assertEquals([[], FinancialYear::IS], [$fails, $eFinancialYearNext['incomeTax'] ?? NULL], 'l\'impôt sur les sociétés d\'une association se recopie');

		}

		[$fails] = $this->buildNext(['legalCategory' => self::GAEC, 'gaecFormat' => FinancialYear::TOTAL, 'associates' => NULL]);
		$this->assertEquals(['FinancialYear::associates.gaec'], $fails, 'un GAEC dont seul le nombre manque le doit');

		[$fails] = $this->buildNext(['legalCategory' => self::GAEC, 'gaecFormat' => NULL, 'associates' => 2]);
		$this->assertEquals(['FinancialYear::gaecFormat.gaec'], $fails, 'un GAEC dont seul le type manque le doit');

	}

	/** Les questions de l'import suivent la même règle : rien à une EARL, ce qui manque à un GAEC renseigné à moitié. */
	public function testImportAsksOnlyAHalfAnsweredGaec(): void {

		foreach([
			[self::EARL, NULL, NULL, []],
			[self::GAEC, NULL, NULL, []],
			[self::GAEC, FinancialYear::TOTAL, NULL, ['associates']],
			[self::GAEC, FinancialYear::TOTAL, 0, ['associates']],
			[self::GAEC, NULL, 2, ['gaecFormat']],
			[self::GAEC, FinancialYear::TOTAL, 2, []],
		] as [$legalCategory, $gaecFormat, $associates, $expected]) {

			$this->assertEquals($expected, FinancialYearLib::getGaecMissing(new FinancialYear([
				'legalCategory' => $legalCategory,
				'gaecFormat' => $gaecFormat,
				'associates' => $associates,
			])), 'forme '.$legalCategory.', '.json_encode([$gaecFormat, $associates]));

		}

	}

	/** La fiche de l'exercice invite un GAEC à dire ce qui manque, nombre inconnu compris, et n'invite pas une EARL. */
	public function testRecordInvitesTheGaec(): void {

		foreach([
			[self::GAEC, FinancialYear::TOTAL, NULL, s("Renseigner le nombre d'associés")],
			[self::GAEC, FinancialYear::TOTAL, 0, s("Renseigner le nombre d'associés")],
			[self::GAEC, NULL, NULL, s("Renseigner le type de GAEC et le nombre d'associés")],
			[self::GAEC, NULL, 2, s("Renseigner le type de GAEC")],
			[self::GAEC, FinancialYear::TOTAL, 2, NULL],
			[self::EARL, NULL, NULL, NULL],
		] as [$legalCategory, $gaecFormat, $associates, $expected]) {

			$eFinancialYear = $this->createFinancialYear(['legalCategory' => $legalCategory, 'gaecFormat' => $gaecFormat, 'associates' => $associates]);
			$eFinancialYear['hasThresholds'] = FALSE;
			$eFinancialYear['cImport'] = new \Collection();

			\user\ConnectionLib::setOnline($this->getAdministrator());
			$h = new \ReflectionMethod(FinancialYearUi::class, 'getRecord')->invoke(new FinancialYearUi(), \structure\Structure::getConnected(), $eFinancialYear, FALSE);
			\user\ConnectionLib::setOnline(new \user\User());

			$invitations = [];

			foreach($this->getDocument($h)->getElementsByTagName('a') as $link) {
				if(str_ends_with($link->getAttribute('href'), '/financialYear/:update?structure='.self::STRUCTURE.'&id='.$eFinancialYear['id'])) {
					$invitations[] = $link->textContent;
				}
			}

			$this->assertEquals($expected === NULL ? [] : [$expected], $invitations, 'forme '.$legalCategory.', '.json_encode([$gaecFormat, $associates]));

		}

	}

	/** La reprise d'une comptabilité crée l'exercice avec le nombre donné en argument, inconnu sans lui, et un GAEC le doit. */
	public function testRepriseWritesOnlyTheGivenNumber(): void {

		$arguments = ['user' => (string)$this->getAdministrator()['id']];

		foreach([[[], NULL], [['associates' => '3'], 3]] as [$given, $expected]) {

			$eFinancialYear = $this->createByReprise($arguments + $given + ['legalCategory' => (string)self::EARL]);

			$this->assertTrue($eFinancialYear->notEmpty(), 'l\'exercice est créé, '.json_encode($given));
			$this->assertEquals($expected, $eFinancialYear['associates'], 'le nombre écrit, '.json_encode($given));

			FinancialYear::model()->delete($eFinancialYear);

		}

		$fails = [];

		try {
			$this->createByReprise($arguments + ['legalCategory' => (string)self::GAEC, 'gaecFormat' => FinancialYear::TOTAL]);
		} catch(\FailAction $e) {
			$fails = $this->getFails($e);
		}

		$this->assertEquals(['FinancialYear::associates.gaec'], $fails, 'un GAEC sans nombre est refusé');

	}

	/** L'exercice qui suit le dernier du décor, vide quand la reprise n'en crée pas. */
	private function createByReprise(array $arguments): FinancialYear {

		FinancialYearLib::deleteCache($this->eStructure);

		$startDate = date('Y-m-d', strtotime(FinancialYearLib::getLastFinancialYear()['endDate'].' + 1 DAY'));
		$endDate = date('Y-m-d', strtotime($startDate.' + 1 YEAR - 1 DAY'));

		RepriseLib::years($this->eStructure, $arguments + ['years' => substr($endDate, 0, 4), 'startDate' => $startDate, 'endDate' => $endDate], TRUE, function(string $line): void {});

		return FinancialYear::model()
			->select(FinancialYear::getSelection())
			->whereStartDate($startDate)
			->get();

	}

	/** Une modification par l'API dont la liste ne nomme pas le nombre le laisse, et une EARL peut l'envoyer inconnu. */
	public function testApiWritesTheNumberOnlyWhenNamed(): void {

		$eFinancialYear = $this->createFinancialYear(['legalCategory' => self::EARL, 'associates' => 3]);

		$response = $this->callApi('PUT', 'financialYear/{id}', ['properties' => ['incomeTax'], 'incomeTax' => FinancialYear::IS], ['id' => $eFinancialYear['id']]);
		$this->assertEquals([200, FinancialYear::IS, 3], [$response['status'], $response['body']['incomeTax'] ?? NULL, $response['body']['associates'] ?? NULL], 'une liste qui ne le nomme pas le laisse');

		$response = $this->callApi('PUT', 'financialYear/{id}', ['properties' => ['associates'], 'associates' => NULL], ['id' => $eFinancialYear['id']]);
		$this->assertEquals([200, NULL], [$response['status'], $response['body']['associates'] ?? NULL], 'une EARL peut dire son nombre inconnu');
		$this->assertEquals(NULL, $this->reload($eFinancialYear)['associates'], 'et il est écrit');

	}

	private function getAdministrator(): \user\User {
		return \user\UserLib::getByEmail(self::ADMIN);
	}

	/** Joue le scénario sur les quatre régimes, et sous chacun sur les régimes fiscaux qu'il permet. */
	private function eachTaxSystem(\Closure $scenario): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($scenario): void {

			$this->setRegime($accountingMode, $hasVat);

			foreach(self::TAX_SYSTEMS[$accountingMode] as [$taxSystem, $incomeTax]) {

				$scenario(self::getRegimeLabel($accountingMode, $hasVat).$taxSystem.' '.json_encode($incomeTax).', ', [
					'accountingMode' => $accountingMode,
					'accountingType' => ($taxSystem === FinancialYear::BA_REEL_NORMAL) ? FinancialYear::ACCRUAL : FinancialYear::CASH,
					'taxSystem' => $taxSystem,
					'incomeTax' => $incomeTax,
				]);

			}

		});

	}

	/**
	 * Un exercice ouvert, sans écriture, à la suite du dernier. Sans build(), qui refuserait un GAEC sans nombre : c'est
	 * l'état que le démarrage enregistre, et le cas part de lui. Celui du cas précédent laisse sa place.
	 */
	private function createFinancialYear(array $values): FinancialYear {

		if($this->eFinancialYearTest->notEmpty()) {
			FinancialYear::model()->whereStartDate('>=', $this->eFinancialYearTest['startDate'])->delete();
			FinancialYearLib::deleteCache($this->eStructure);
		}

		$startDate = date('Y-m-d', strtotime(FinancialYearLib::getLastFinancialYear()['endDate'].' + 1 DAY'));

		$eFinancialYear = new FinancialYear($values + [
			'startDate' => $startDate,
			'endDate' => date('Y-m-d', strtotime($startDate.' + 1 YEAR - 1 DAY')),
			'status' => FinancialYear::OPEN,
			'taxSystem' => FinancialYear::BA_REEL_SIMPLIFIE,
			'incomeTax' => FinancialYear::IR,
			'accountingMode' => FinancialYear::ACCOUNTING,
			'accountingType' => FinancialYear::CASH,
			'plan' => FinancialYear::AGRICULTURAL,
			'gaecFormat' => NULL,
		]);

		FinancialYear::model()->insert($eFinancialYear);

		$this->eFinancialYearTest = $this->reload($eFinancialYear);

		return $this->eFinancialYearTest;

	}

	private FinancialYear $eFinancialYearTest;

	public function setUp(): void {

		parent::setUp();

		$this->eFinancialYearTest = new FinancialYear();

	}

	private function reload(FinancialYear $eFinancialYear): FinancialYear {

		FinancialYearLib::deleteCache($this->eStructure);

		return FinancialYearLib::getById($eFinancialYear['id']);

	}

	/** @return array{0: string[], 1: FinancialYear} les refus et l'exercice que construit `buildFromNeighbour()` */
	private function buildNext(array $neighbour): array {

		$eFinancialYearNeighbour = $this->createFinancialYear($neighbour);

		$fw = new \FailWatch();

		$eFinancialYearNext = FinancialYearLib::buildFromNeighbour(
			\structure\Structure::getConnected(),
			$eFinancialYearNeighbour,
			FinancialYearLib::getNextFinancialYearDates($eFinancialYearNeighbour)
		);

		return [array_column($fw->get(), 1), $eFinancialYearNext];

	}

	/** Ce que le formulaire de modification envoie quand personne n'y touche. */
	private function getUpdateFields(FinancialYear $eFinancialYear): array {

		$thrown = $this->replayPage('financialYear/index', 'update', 'GET', $this->getAdministrator(), ['structure' => (string)self::STRUCTURE, 'id' => (string)$eFinancialYear['id']]);

		$this->assertTrue($thrown instanceof \ViewAction, 'le formulaire s\'ouvre ('.$this->describeThrown($thrown).')');

		return $this->getFields(new FinancialYearUi()->update(\structure\Structure::getConnected(), $this->getElementReplayed())->body);

	}

	private function postUpdate(array $input): \Throwable {
		return $this->replayPage('financialYear/index', 'doUpdate', 'POST', $this->getAdministrator(), $input);
	}

	/** @return string[] */
	private function getFails(\Throwable $thrown): array {

		if($thrown instanceof \FailAction) {
			return array_column($thrown->getFailWatch()->get(), 1);
		}

		return [$this->describeThrown($thrown)];

	}

	private function getDocument(string $h): \DOMDocument {

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="utf-8"?>'.$h, LIBXML_NOERROR);

		return $document;

	}

	/** Les champs d'un formulaire non touché, comme un navigateur les envoie : ni désactivé, ni bouton radio non coché. */
	private function getFields(string $h): array {

		$document = $this->getDocument($h);
		$fields = [];

		foreach($document->getElementsByTagName('input') as $input) {

			if(
				$input->getAttribute('name') === '' or
				$input->hasAttribute('disabled') or
				(in_array($input->getAttribute('type'), ['radio', 'checkbox'], TRUE) and $input->hasAttribute('checked') === FALSE)
			) {
				continue;
			}

			$fields[$input->getAttribute('name')] = $input->getAttribute('value');

		}

		foreach($document->getElementsByTagName('select') as $select) {

			if($select->hasAttribute('disabled')) {
				continue;
			}

			$options = iterator_to_array($select->getElementsByTagName('option'));
			$selected = array_find($options, fn(\DOMElement $option) => $option->hasAttribute('selected')) ?? $options[0];

			$fields[$select->getAttribute('name')] = $selected->getAttribute('value');

		}

		return $fields;

	}

}
?>
