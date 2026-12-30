<?php
namespace financialYear;

/**
 * Le panneau qui supprime un exercice annonce ce que `FinancialYearLib::delete()` efface : `getDeletion()` compte chaque
 * nature pour l'exercice désigné, tait celles qui n'ont rien, et ne compte pas les lignes d'un autre exercice. Le
 * panneau s'ouvre sous les gardes de `doDelete`.
 *
 * Décor : F1, celui de `AccountingTest` (2025 clos, 2026 et 2027 ouverts), plus deux exercices suivants posés par le test.
 *
 * Lancement : dev/test package=financialYear file=Deletion
 */
class DeletionTest extends \account\AccountingTest {

	private \structure\Structure $eStructureInitial;
	private \user\User $eUserInitial;

	public function setUp(): void {

		parent::setUp();

		$this->eStructureInitial = \structure\Structure::getConnected();
		\structure\Structure::setConnected(\structure\Structure::model()
			->select(\structure\Structure::getSelection())
			->whereId(static::STRUCTURE)
			->get());

		$this->eUserInitial = \user\ConnectionLib::getOnline();
		$this->connectAs(\structure\FixtureLib::AUTHOR);

	}

	public function tearDown(): void {

		\user\ConnectionLib::setOnline($this->eUserInitial);
		\structure\Structure::setConnected($this->eStructureInitial);

		parent::tearDown();

	}

	public function testEmptyNaturesAreOmitted(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.($hasVat ? ' assujettie' : ' non assujettie');

			$eFinancialYear = $this->createFinancialYearNext($accountingMode);

			if($eFinancialYear->empty()) {
				return;
			}

			$deletion = FinancialYearLib::getDeletion($eFinancialYear);

			$this->assertEquals([], $deletion['deleted'], $label.' : un exercice nu n\'annonce rien d\'autre que lui');
			$this->assertFalse($deletion['isLast'], $label.' : les exercices du décor restent');

			$this->createAccounts($eFinancialYear, 1, 0);

			$this->assertEquals(['account' => 1], FinancialYearLib::getDeletion($eFinancialYear)['deleted'], $label.' : son plan comptable, sans compte personnalisé');

		});

	}

	/**
	 * Chaque nature a son propre nombre, et l'autre exercice porte une ligne de chacune : une requête sans sa borne, ou
	 * qui compte la table d'à côté, rend un autre nombre. La suppression jouée ensuite n'en laisse aucune, ce qui tient
	 * l'annonce et le geste ensemble.
	 */
	public function testEachNatureIsCountedForItsOwnFinancialYear(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $accountingMode.($hasVat ? ' assujettie' : ' non assujettie');

			$eFinancialYear = $this->createFinancialYearNext($accountingMode);

			if($eFinancialYear->empty()) {
				return;
			}

			$eFinancialYearOther = $this->createFinancialYearNext($accountingMode);

			$importWaiting = Import::model()->whereFinancialYear(NULL)->whereStatus(Import::FEEDBACK_REQUESTED)->count();

			$this->fill($eFinancialYear, 2);
			$this->fill($eFinancialYearOther, 1);
			$this->createImport(new FinancialYear(), Import::FEEDBACK_REQUESTED);

			$expected = [
				'account' => 5,
				'accountCustom' => 2,
				'document' => 2,
				'file' => 3,
				'check' => 2,
				'inventory' => 4,
				'reconciliation' => 5,
				'import' => 2,
				'importWaiting' => $importWaiting + 1,
				'amortization' => 4,
				'depreciation' => 2,
				'depreciationRecovery' => 1,
				'revision' => 2,
				'ancillary' => 2,
				'deferral' => 2,
				'accrual' => 2,
				'vatDeclaration' => 2,
				'vatDeclarationProof' => 4,
			];

			$deletion = FinancialYearLib::getDeletion($eFinancialYear);

			$this->assertEquals($expected, $deletion['deleted'], $label.' : chaque nature de l\'exercice, et de lui seul');
			$this->assertTrue($deletion['hasAsset'], $label.' : des immobilisations existent, et restent');

			$deletedOther = FinancialYearLib::getDeletion($eFinancialYearOther)['deleted'];
			$assets = \asset\Asset::model()->count();

			$this->assertTrue($this->read($eFinancialYear)->acceptDelete(), $label.' : l\'exercice se supprime');

			FinancialYearLib::delete($eFinancialYear);

			$this->assertEquals([], FinancialYearLib::getDeletion($eFinancialYear)['deleted'], $label.' : la suppression efface tout ce qui était annoncé');
			$this->assertEquals($assets, \asset\Asset::model()->count(), $label.' : les fiches d\'immobilisations restent');

			unset($deletedOther['importWaiting']);
			$this->assertEquals($deletedOther, FinancialYearLib::getDeletion($eFinancialYearOther)['deleted'], $label.' : l\'autre exercice garde les siens');

		});

	}

	/**
	 * Le geste de la page aux factures à recevoir ou à établir : l'écriture passée, puis tout décoché. L'écriture part et
	 * sa ligne reste, sans montant : le panneau n'annonce pas de montant enregistré, et la suppression emporte la ligne.
	 */
	public function testALineWithoutAmountIsNotAnnounced(): void {

		$eFinancialYear = $this->createFinancialYearNext(FinancialYear::ACCOUNTING);

		if($eFinancialYear->empty()) {
			return;
		}

		$this->createAccounts($eFinancialYear, 1, 0);

		$account = [
			'eAccount' => \account\Account::model()->select(\account\Account::getSelection())->whereFinancialYear($eFinancialYear)->get(),
			'accountLabel' => '60100000',
		];

		$write = fn(array $entry) => ClosingAccrualLib::writeEntry(
			$eFinancialYear,
			ReconciliationLib::getEntryHolder($eFinancialYear, ReconciliationLib::CHECK_ACCRUAL, ReconciliationLib::CHECK_ACCRUAL),
			[],
			$entry,
			'Factures à recevoir du décor'
		);

		$write([
			ReconciliationLib::line($account, \journal\Operation::DEBIT, 10.0),
			ReconciliationLib::line(['accountLabel' => '40800000'] + $account, \journal\Operation::CREDIT, 10.0),
		]);

		$this->assertFalse($this->read($eFinancialYear)->acceptDelete(), 'l\'écriture passée empêche la suppression');

		$write([]);

		$this->assertTrue($this->read($eFinancialYear)->acceptDelete(), 'l\'écriture retirée la permet de nouveau');
		$this->assertEquals(1, Reconciliation::model()->whereFinancialYear($eFinancialYear)->count(), 'la ligne reste');
		$this->assertEquals(['account' => 1], FinancialYearLib::getDeletion($eFinancialYear)['deleted'], 'aucun montant enregistré n\'est annoncé');

		FinancialYearLib::delete($eFinancialYear);

		$this->assertEquals(0, Reconciliation::model()->whereFinancialYear($eFinancialYear)->count(), 'la suppression emporte la ligne sans montant');

	}

	/** La pièce déposée n'existe nulle part ailleurs : le panneau l'annonce avant de l'effacer. */
	public function testThePanelAnnouncesTheDepositedFiles(): void {

		$eFinancialYear = $this->createFinancialYearNext(FinancialYear::ACCOUNTING);

		if($eFinancialYear->empty()) {
			return;
		}

		$this->fill($eFinancialYear, 2);

		$html = (string)new FinancialYearUi()->delete($eFinancialYear, FinancialYearLib::getDeletion($eFinancialYear))->body;

		foreach(['3 fichiers joints à cet exercice', '2 points de clôture', '4 comptes de stock', '5 montants enregistrés pour contrôler vos comptes'] as $text) {
			$this->assertTrue(str_contains($html, $text), $text);
		}

	}

	/**
	 * Le panneau nomme les fichiers jusqu'à trois, et n'en donne que le nombre à partir de quatre. L'autre exercice a le
	 * sien, qui n'y paraît pas, et le contenu des fichiers n'est jamais lu.
	 */
	public function testThePanelNamesUpToThreeFiles(): void {

		$eFinancialYear = $this->createFinancialYearNext(FinancialYear::ACCOUNTING);

		if($eFinancialYear->empty()) {
			return;
		}

		$this->createFile($this->createFinancialYearNext(FinancialYear::ACCOUNTING), 'autre-exercice.pdf');

		$long = str_repeat('comptage', 30).'.pdf';

		$expected = [
			1 => ['comptage-stocks-2023.pdf', '<b>le fichier joint à cet exercice</b> <span class="financial-year-delete-files">(comptage-stocks-2023.pdf)</span></span>'],
			2 => ['<img src=x>&"emprunt".pdf', '<b>les 2 fichiers joints à cet exercice</b> <span class="financial-year-delete-files">(comptage-stocks-2023.pdf, &lt;img src=x&gt;&amp;&quot;emprunt&quot;.pdf)</span></span>'],
			3 => [$long, '<b>les 3 fichiers joints à cet exercice</b> <span class="financial-year-delete-files">(comptage-stocks-2023.pdf, &lt;img src=x&gt;&amp;&quot;emprunt&quot;.pdf, '.$long.')</span></span>'],
			4 => ['quatrieme.pdf', '<b>les 4 fichiers joints à cet exercice</b></span>'],
		];

		foreach($expected as $number => [$name, $text]) {

			$this->createFile($eFinancialYear, $name);

			$deletion = [];

			$queries = \Database::capture(function() use($eFinancialYear, &$deletion) {
				$deletion = FinancialYearLib::getDeletion($eFinancialYear);
			});

			$queriesFile = preg_grep('/`financialYearFile`/', $queries);

			$this->assertEquals([], preg_grep('/`content`/', $queriesFile), $number.' : le contenu des fichiers n\'est pas lu');
			$this->assertEquals(($number > 3) ? 1 : 2, count($queriesFile), $number.' : les noms se lisent jusqu\'à trois fichiers');

			$html = (string)new FinancialYearUi()->delete($eFinancialYear, $deletion)->body;

			$this->assertTrue(str_contains($html, $text), $number.' : '.$text);
			$this->assertFalse(str_contains($html, 'autre-exercice.pdf'), $number.' : le fichier de l\'autre exercice n\'est pas annoncé');

		}

	}

	/** Le livre des recettes se tient par année : le panneau entier l'écrit ainsi, chaque nature comprise. */
	public function testThePanelOfACashReceiptsYearSpeaksOfYears(): void {

		foreach([FinancialYear::CASH_RECEIPTS => FALSE, FinancialYear::ACCOUNTING => TRUE] as $accountingMode => $expected) {

			$eFinancialYear = $this->createFinancialYearNext($accountingMode);

			if($eFinancialYear->empty()) {
				return;
			}

			$this->fill($eFinancialYear, 2);
			$this->createImport(new FinancialYear(), Import::FEEDBACK_REQUESTED);

			foreach([FALSE, TRUE] as $isLast) {

				$panel = new FinancialYearUi()->delete($eFinancialYear, ['isLast' => $isLast] + FinancialYearLib::getDeletion($eFinancialYear));

				$this->assertEquals($expected, mb_stripos(strip_tags($panel->title.$panel->body), 'exercice') !== FALSE, $accountingMode.' : le mot exercice');
				$this->assertEquals($expected === FALSE, str_contains($panel->body, '3 fichiers joints à cette année'), $accountingMode.' : les fichiers joints à l\'année');

			}

		}

	}

	public function testThePanelHasTheGuardsOfTheDeletion(): void {

		$eFinancialYear = $this->createFinancialYearNext(FinancialYear::ACCOUNTING);

		if($eFinancialYear->empty()) {
			return;
		}

		$eFinancialYearClosed = $this->findFinancialYearByYear('2025');

		if($this->assertDecorPresent($eFinancialYearClosed->notEmpty() and $eFinancialYearClosed->isClosed(), '2025, clos') === FALSE) {
			return;
		}

		$this->assertEquals(\ViewAction::class, $this->executeDelete($eFinancialYear), 'un exercice ouvert sans écriture : le panneau s\'ouvre');
		$this->assertTrue($this->read($eFinancialYear)->notEmpty(), 'et n\'efface rien');

		$this->assertEquals(\NotExpectedAction::class, $this->executeDelete($eFinancialYearClosed), 'un exercice clos : refusé');

		$this->createDeclaration($eFinancialYear, 1, \vat\Declaration::DECLARED);
		$this->assertEquals(\NotExpectedAction::class, $this->executeDelete($eFinancialYear), 'une déclaration de TVA déposée : refusé');

		\vat\Declaration::model()->whereFinancialYear($eFinancialYear)->delete();

		$this->connectAs('decor.f1.observateur@example.org');
		$this->assertEquals(\NotAllowedAction::class, $this->executeDelete($eFinancialYear), 'un observateur : refusé par le droit');

	}

	private function connectAs(string $email): void {

		\user\ConnectionLib::setOnline(\user\User::model()
			->select(\user\User::getSelection())
			->whereEmail($email)
			->get());

	}

	/** La classe de l'action que lève la route du panneau, ou ce qui l'a interrompue. */
	private function executeDelete(FinancialYear $eFinancialYear): string {

		if(defined('LIME_URL') === FALSE) {
			define('LIME_URL', \Lime::getUrl());
		}

		$requestMethod = new \ReflectionProperty(\Route::class, 'requestMethod');
		$requestMethodInitial = $requestMethod->getValue();
		$requestMethod->setValue(NULL, 'GET');

		$input = ['id' => (string)$eFinancialYear['id']];

		[$getInitial, $postInitial, $requestInitial] = [$_GET, $_POST, $_REQUEST];
		[$_GET, $_POST, $_REQUEST] = [$input, [], $input + ['structure' => (string)static::STRUCTURE]];

		ob_start();

		try {
			\Page::execute([['financialYear/index', 'delete', [], NULL]], new \stdClass());
			return 'aucune action';
		} catch(\Action $action) {
			return get_class($action);
		} catch(\Throwable $exception) {
			return get_class($exception).' '.$exception->getMessage();
		} finally {
			ob_end_clean();
			[$_GET, $_POST, $_REQUEST] = [$getInitial, $postInitial, $requestInitial];
			$requestMethod->setValue(NULL, $requestMethodInitial);
		}

	}

	private function read(FinancialYear $eFinancialYear): FinancialYear {

		return FinancialYear::model()
			->select(FinancialYear::getSelection())
			->whereId($eFinancialYear['id'])
			->get();

	}

	/**
	 * `$number` lignes de chaque nature, posées sans build() ni Lib : le décor veut des lignes que le produit n'écrit
	 * qu'au terme d'un import, d'une clôture ou d'une déclaration, et le compte ne lit d'elles que leur rattachement. Aucune clé
	 * étrangère ne lie les pièces et les écritures que certaines désignent.
	 */
	private function fill(FinancialYear $eFinancialYear, int $number): void {

		$this->createAccounts($eFinancialYear, 3, $number);

		for($position = 1; $position <= $number; $position++) {

			$this->createImport($eFinancialYear, Import::DONE);
			$this->createDocument($eFinancialYear, 'type'.$position);

			$eAsset = $this->createAsset();

			foreach([\asset\Amortization::ECONOMIC, \asset\Amortization::EXCESS] as $type) {
				$eAmortization = new \asset\Amortization(['asset' => $eAsset, 'amount' => 100.0, 'type' => $type, 'date' => $eFinancialYear['endDate'], 'financialYear' => $eFinancialYear]);
				\asset\Amortization::model()->insert($eAmortization);
			}

			$eDepreciation = $this->createDepreciation($eAsset, $eFinancialYear, \asset\Depreciation::DOTATION);

			$eRevision = new \asset\Revision([
				'asset' => $eAsset,
				'type' => \asset\Revision::DEPRECIATION,
				'date' => $eFinancialYear['endDate'],
				'financialYear' => $eFinancialYear,
				'depreciation' => $eDepreciation,
				'amortizableBase' => 4000.0,
				'createdBy' => \user\ConnectionLib::getOnline(),
			]);
			\asset\Revision::model()->insert($eRevision);

			$eAncillary = new \asset\Ancillary(['asset' => $eAsset, 'financialYear' => $eFinancialYear, 'incomeCategory' => \asset\Ancillary::COMMERCIAL_SALES, 'partPercent' => 50.0, 'createdBy' => \user\ConnectionLib::getOnline()]);
			\asset\Ancillary::model()->insert($eAncillary);

			$eDeferral = new \journal\Deferral([
				'type' => \journal\Deferral::CHARGE,
				'operation' => new \journal\Operation(['id' => $position]),
				'startDate' => $eFinancialYear['startDate'],
				'endDate' => $eFinancialYear['endDate'],
				'amount' => 5.0,
				'financialYear' => $eFinancialYear,
				'status' => \journal\Deferral::RECORDED,
			]);
			\journal\Deferral::model()->insert($eDeferral);

			$eAccrual = new Accrual(['financialYear' => $eFinancialYear, 'type' => Accrual::SUPPLIER, 'invoicing' => new \invoicing\Invoicing(['id' => $position]), 'amountExcludingVat' => 10.0, 'vat' => 2.0]);
			Accrual::model()->insert($eAccrual);

			$eDeclaration = $this->createDeclaration($eFinancialYear, $position, \vat\Declaration::DRAFT);

			for($proof = 1; $proof <= $number; $proof++) {
				$eDeclarationProof = new \vat\DeclarationProof(['declaration' => $eDeclaration, 'proof' => new \proof\Proof(['id' => $proof]), 'thirdPartyName' => 'Fournisseur', 'number' => 'F'.$proof, 'date' => $eFinancialYear['startDate'], 'amount' => 120.0, 'vat' => 20.0]);
				\vat\DeclarationProof::model()->insert($eDeclarationProof);
			}

		}

		for($position = 0; $position <= $number; $position++) {
			$eFile = new File(['financialYear' => $eFinancialYear, 'type' => 'decor', 'reference' => (string)$position, 'name' => 'decor.pdf', 'content' => '%PDF-1.4', 'createdBy' => \user\ConnectionLib::getOnline()]);
			File::model()->insert($eFile);
		}

		for($position = 1; $position <= $number; $position++) {
			$eCheck = new Check(['financialYear' => $eFinancialYear, 'checkKey' => 'decor'.$position, 'signature' => [], 'checkedBy' => \user\ConnectionLib::getOnline()]);
			Check::model()->insert($eCheck);
		}

		for($position = 1; $position <= $number * 2; $position++) {
			$eInventory = new Inventory(['financialYear' => $eFinancialYear, 'accountLabel' => '3100000'.$position, 'value' => 10.0]);
			Inventory::model()->insert($eInventory);
		}

		for($position = 0; $position <= $number * 2; $position++) {
			$eReconciliation = new Reconciliation(['financialYear' => $eFinancialYear, 'checkKey' => ReconciliationLib::CHECK_LOAN, 'accountLabel' => '1640000'.$position, 'amount' => 10.0]);
			Reconciliation::model()->insert($eReconciliation);
		}

		// Une reprise de plus que l'autre exercice : les deux sens se comptent à part
		if($number > 1) {
			$this->createDepreciation($this->createAsset(), $eFinancialYear, \asset\Depreciation::RECOVERY);
		}

	}

	private function createFile(FinancialYear $eFinancialYear, string $name): void {

		FileLib::save($eFinancialYear, FileLib::TYPE_LOAN, $name, '%PDF-1.4', $name);

	}

	private function createAccounts(FinancialYear $eFinancialYear, int $number, int $custom): void {

		for($position = 1; $position <= $number + $custom; $position++) {

			$eAccount = new \account\Account([
				'class' => '60'.$position,
				'description' => 'Compte '.$position,
				'custom' => ($position > $number),
				'financialYear' => $eFinancialYear,
				'createdBy' => \user\ConnectionLib::getOnline(),
			]);

			// Sans AccountLib : le décor ne veut que le rattachement à l'exercice
			\account\Account::model()->insert($eAccount);

		}

	}

	private function createImport(FinancialYear $eFinancialYear, string $status): void {

		$eImport = new Import([
			'financialYear' => $eFinancialYear,
			'filename' => 'decor.txt',
			'status' => $status,
			'content' => '',
			'rules' => [],
			'createdBy' => \user\ConnectionLib::getOnline(),
		]);

		// Sans ImportLib::create() : un import ne prend ses statuts que par son traitement
		Import::model()->insert($eImport);

	}

	/** Un document généré laisse une ligne Pdf et une ligne Document sur le même contenu : un seul document pour l'utilisateur. */
	private function createDocument(FinancialYear $eFinancialYear, string $type): void {

		$ePdfContent = new PdfContent();
		PdfContent::model()->insert($ePdfContent);

		$ePdf = new Pdf(['name' => $type, 'type' => $type, 'financialYear' => $eFinancialYear, 'content' => $ePdfContent]);
		Pdf::model()->insert($ePdf);

		$eDocument = new Document(['financialYear' => $eFinancialYear, 'type' => $type, 'generation' => Document::SUCCESS, 'content' => $ePdfContent]);
		Document::model()->insert($eDocument);

	}

	private function createAsset(): \asset\Asset {

		$eAsset = new \asset\Asset([
			'accountNumber' => '215',
			'accountLabel' => '21540000',
			'value' => 5000.0,
			'description' => 'Décor suppression',
			'economicMode' => \asset\Asset::LINEAR,
			'economicDuration' => 60,
			'fiscalMode' => \asset\Asset::LINEAR,
			'fiscalDuration' => 60,
			'acquisitionVat' => TRUE,
			'acquisitionDate' => '2025-01-01',
			'startDate' => '2025-01-01',
			'createdBy' => \user\ConnectionLib::getOnline(),
		]);

		\asset\Asset::model()->insert($eAsset);

		return $eAsset;

	}

	private function createDepreciation(\asset\Asset $eAsset, FinancialYear $eFinancialYear, string $way): \asset\Depreciation {

		$eDepreciation = new \asset\Depreciation([
			'asset' => $eAsset,
			'amount' => 1000.0,
			'way' => $way,
			'type' => \asset\Depreciation::NORMAL,
			'date' => $eFinancialYear['endDate'],
			'financialYear' => $eFinancialYear,
		]);

		\asset\Depreciation::model()->insert($eDepreciation);

		return $eDepreciation;

	}

	/** La déclaration du mois demandé de l'exercice, dans le statut que le produit n'atteint qu'après un dépôt. */
	private function createDeclaration(FinancialYear $eFinancialYear, int $month, string $status): \vat\Declaration {

		$from = date('Y-m-d', strtotime($eFinancialYear['startDate'].' + '.($month - 1).' MONTH'));
		$to = date('Y-m-t', strtotime($from));

		$eDeclaration = new \vat\Declaration([
			'from' => $from,
			'to' => $to,
			'limit' => date('Y-m-19', strtotime($to.' + 1 DAY')),
			'status' => $status,
			'cerfa' => \vat\Declaration::CA3,
			'cerfaYear' => (int)substr($from, 0, 4),
			'financialYear' => $eFinancialYear,
			'data' => [],
		]);

		\vat\Declaration::model()->insert($eDeclaration);

		return $eDeclaration;

	}

	private function createFinancialYearNext(string $accountingMode): FinancialYear {

		$eFinancialYearLast = FinancialYearLib::getLastFinancialYear();

		if($this->assertDecorPresent($eFinancialYearLast->notEmpty(), 'un exercice dans la structure du décor') === FALSE) {
			return new FinancialYear();
		}

		$startDate = date('Y-m-d', strtotime($eFinancialYearLast['endDate'].' + 1 DAY'));

		$eFinancialYearNext = new FinancialYear(
			[
				'startDate' => $startDate,
				'endDate' => date('Y-m-d', strtotime($startDate.' + 1 YEAR - 1 DAY')),
				'status' => FinancialYear::OPEN,
				'accountingMode' => $accountingMode,
			]
			+ $eFinancialYearLast->extracts(['accountingType', 'taxSystem', 'plan', 'legalCategory'])
			+ ['createdBy' => \user\ConnectionLib::getOnline()]
		);

		// Hors Lib et hors build() : FinancialYearLib::create() dupliquerait le plan comptable, que le cas compte
		FinancialYear::model()->insert($eFinancialYearNext);

		// Les exercices sont mémoïsés par structure : sans la purge, l'exercice suivant se poserait sur les mêmes dates
		FinancialYearLib::deleteCache($this->eStructure);

		return $this->read($eFinancialYearNext);

	}

}
?>
