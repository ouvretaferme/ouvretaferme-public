<?php
namespace financialYear;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/UploadedFileFixture.php';

/**
 * Les pièces déposées pour la clôture, jouées par leur page aux quatre régimes : la pièce d'un compte confronté
 * (`financialYear/index:doReconcileFile`), son retrait (`financialYear/index:doDeleteReconcileFile`) et la feuille de
 * comptage de l'inventaire (`financialYear/inventory:doFile`).
 *
 * Chaque envoi se relit en base, contenu compris, et au journal, puis la pièce gardée se télécharge telle qu'elle est
 * arrivée. Deux comptes reçoivent chacun leur pièce, et le geste sur l'une ne touche pas l'autre. L'avis de la MSA que
 * le logiciel sait lire porte son montant dans la clôture, sauf quand l'utilisateur a saisi le sien. Un fichier qui n'est
 * pas arrivé par un envoi, trop gros ou destiné à un compte étranger au point n'écrit rien. Un livre des recettes n'a
 * aucun des trois gestes.
 *
 * L'exercice clos, pour la pièce d'un compte, et l'envoi sans fichier sont dans `CheckClosed`, la lecture des avis dans
 * `Reconciliation`.
 *
 * Le décor : 2026 de F1, terminé, l'horloge posée au 15 janvier 2027. Les emprunts et les cotisations sont créés dans la
 * transaction, et chaque fichier envoyé est retiré du disque avec l'envoi.
 *
 * Lancement : dev/test package=financialYear file=ClosingFilePage
 */
class ClosingFilePageTest extends \journal\HistoryFixtureTest {

	use \structure\PageReplayFixture;

	const LOAN = '16410000';
	const LOAN_OTHER = '16420000';

	const SOCIAL = '64610000';
	const SOCIAL_OTHER = '64620000';

	private FinancialYear $eFinancialYear;

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2027-01-15 10:00:00');

		\user\ConnectionLib::setOnline($this->getUser());

	}

	public function tearDown(): void {

		parent::tearDown();

		// L'assujettissement part avec la transaction, mais le mémo des réglages survit au cas
		\structure\ConfigurationLib::forget($this->eStructure);

	}

	public function testDeletingALoanScheduleLeavesTheOther(): void {

		$this->eachRegime(function(string $accountingMode, bool $hasVat) {

			$label = $this->openYear($accountingMode, $hasVat);

			self::operations($this->eFinancialYear, [['512', \journal\Operation::DEBIT, 30000.00], ['1641', \journal\Operation::CREDIT, 20000.00], ['1642', \journal\Operation::CREDIT, 10000.00]]);

			$schedules = [
				'loan '.self::LOAN.' tracteur.pdf' => "%PDF-1.4\nÉchéancier du tracteur",
				'loan '.self::LOAN_OTHER.' serre.pdf' => "%PDF-1.4\nÉchéancier de la serre",
			];

			if($accountingMode === FinancialYear::CASH_RECEIPTS) {

				// Par le Lib : la page refuse le dépôt, et ce sont ces pièces que le retrait refusé emporterait
				FileLib::save($this->eFinancialYear, FileLib::TYPE_LOAN, 'tracteur.pdf', "%PDF-1.4\nÉchéancier du tracteur", self::LOAN);
				FileLib::save($this->eFinancialYear, FileLib::TYPE_LOAN, 'serre.pdf', "%PDF-1.4\nÉchéancier de la serre", self::LOAN_OTHER);

				$this->assertRefusedBy('acceptCheck', $this->sendReconcileFile(ReconciliationLib::CHECK_LOAN, self::LOAN, 'neuf.pdf', 'Autre échéancier'), $label.' : le dépôt');
				$this->assertRefusedBy('acceptCheck', $this->deleteReconcileFile(ReconciliationLib::CHECK_LOAN, self::LOAN), $label.' : le retrait');

				$this->assertEquals($schedules, $this->getFiles(), $label.' : les deux pièces sont restées');

				return;

			}

			$deposits = $this->getDeposits();

			$this->assertReloaded('fileStored', $this->sendReconcileFile(ReconciliationLib::CHECK_LOAN, self::LOAN, 'tracteur.pdf', "%PDF-1.4\nÉchéancier du tracteur"), $label.' : la pièce du premier emprunt');
			$this->assertReloaded('fileStored', $this->sendReconcileFile(ReconciliationLib::CHECK_LOAN, self::LOAN_OTHER, 'serre.pdf', "%PDF-1.4\nÉchéancier de la serre"), $label.' : celle du second');

			$this->assertEquals($schedules, $this->getFiles(), $label.' : chaque emprunt a la sienne');
			$this->assertEquals([], $this->getAmounts(), $label.' : aucun montant ne se lit sur un échéancier');
			$this->assertEquals([...$deposits, $this->eFinancialYear['id'].' loan '.self::LOAN.' tracteur.pdf', $this->eFinancialYear['id'].' loan '.self::LOAN_OTHER.' serre.pdf'], $this->getDeposits(), $label.' : le journal dit quel fichier est arrivé sur quel emprunt');

			$deletions = $this->getDeletions();

			$this->assertReloaded('fileDeleted', $this->deleteReconcileFile(ReconciliationLib::CHECK_LOAN, self::LOAN), $label.' : le retrait de la première');

			$this->assertEquals(['loan '.self::LOAN_OTHER.' serre.pdf' => "%PDF-1.4\nÉchéancier de la serre"], $this->getFiles(), $label.' : seule la seconde reste');
			$this->assertEquals([...$deletions, $this->eFinancialYear['id'].' loan '.self::LOAN], $this->getDeletions(), $label.' : le journal dit laquelle est partie');

			$this->assertTrue($this->download('financialYear/index', 'downloadReconcileFile', ['checkKey' => ReconciliationLib::CHECK_LOAN, 'reference' => self::LOAN]) instanceof \NotExistsAction, $label.' : la première ne se télécharge plus');
			$this->assertDownloaded('serre.pdf', "%PDF-1.4\nÉchéancier de la serre", $this->download('financialYear/index', 'downloadReconcileFile', ['checkKey' => ReconciliationLib::CHECK_LOAN, 'reference' => self::LOAN_OTHER]), $label.' : la seconde');

		});

	}

	public function testAReadableNoticeFillsItsAmount(): void {

		$this->createSocialAccounts();

		$notice = self::getNotice('2 239,00');
		$noticeCorrected = self::getNotice('2 412,50');
		$noticeOther = self::getNotice('1 100,00');
		$scan = "%PDF-1.4\nAvis numérisé, sans texte";

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($notice, $noticeCorrected, $noticeOther, $scan) {

			$label = $this->openYear($accountingMode, $hasVat);

			self::operations($this->eFinancialYear, [['6461', \journal\Operation::DEBIT, 2239.00], ['6462', \journal\Operation::DEBIT, 1500.00], ['431', \journal\Operation::CREDIT, 3739.00]]);

			$readings = $this->getReadings();
			$deposits = $this->getDeposits();

			$thrown = $this->sendReconcileFile(ReconciliationLib::CHECK_SOCIAL, self::SOCIAL, 'avis.pdf', $notice);

			if($accountingMode === FinancialYear::CASH_RECEIPTS) {

				$this->assertRefusedBy('acceptCheck', $thrown, $label.' : le dépôt');
				$this->assertEquals([[], [], $deposits], [$this->getFiles(), $this->getAmounts(), $this->getDeposits()], $label.' : ni pièce, ni montant, ni ligne au journal');

				return;

			}

			$this->assertReloaded('fileRead', $thrown, $label.' : l\'avis lisible');

			$this->assertEquals(['social '.self::SOCIAL.' avis.pdf' => $notice], $this->getFiles(), $label.' : la pièce est enregistrée telle quelle');
			$this->assertEquals([self::SOCIAL.' 2239 extracted'], $this->getAmounts(), $label.' : avec le montant de l\'avis, dit lu dans la pièce');

			$readings[] = $this->eFinancialYear['id'].' social 1 extracted';

			$this->assertEquals($readings, $this->getReadings(), $label.' : le journal dit d\'où il vient');

			// Ce que le logiciel ne sait pas lire se garde sans montant
			$this->assertReloaded('fileStored', $this->sendReconcileFile(ReconciliationLib::CHECK_SOCIAL, self::SOCIAL_OTHER, 'scan.pdf', $scan), $label.' : l\'avis numérisé');

			$this->assertEquals([
				'social '.self::SOCIAL.' avis.pdf' => $notice,
				'social '.self::SOCIAL_OTHER.' scan.pdf' => $scan,
			], $this->getFiles(), $label.' : chaque compte a sa pièce');
			$this->assertEquals([self::SOCIAL.' 2239 extracted'], $this->getAmounts(), $label.' : sans montant pour celle-ci');

			// L'avis rectificatif prend la place du premier, et son montant aussi
			$this->assertReloaded('fileRead', $this->sendReconcileFile(ReconciliationLib::CHECK_SOCIAL, self::SOCIAL, 'rectificatif.pdf', $noticeCorrected), $label.' : l\'avis rectificatif');

			$readings[] = $this->eFinancialYear['id'].' social 1 extracted';

			$this->assertEquals([self::SOCIAL.' 2412.5 extracted'], $this->getAmounts(), $label.' : le montant est celui du dernier avis');

			// Une saisie n'est jamais reprise par une lecture
			ReconciliationLib::record($this->eFinancialYear, ReconciliationLib::CHECK_SOCIAL, self::SOCIAL_OTHER, new Reconciliation(['amount' => 1500.00]));

			$this->assertReloaded('fileStored', $this->sendReconcileFile(ReconciliationLib::CHECK_SOCIAL, self::SOCIAL_OTHER, 'autre.pdf', $noticeOther), $label.' : l\'avis d\'un compte déjà saisi');

			$this->assertEquals([
				'social '.self::SOCIAL.' rectificatif.pdf' => $noticeCorrected,
				'social '.self::SOCIAL_OTHER.' autre.pdf' => $noticeOther,
			], $this->getFiles(), $label.' : une pièce par compte, la dernière déposée');
			$this->assertEquals([self::SOCIAL.' 2412.5 extracted', self::SOCIAL_OTHER.' 1500 manual'], $this->getAmounts(), $label.' : le montant saisi reste');
			$this->assertEquals($readings, $this->getReadings(), $label.' : seules les deux lectures retenues sont au journal');

			foreach([
				self::SOCIAL.' avis.pdf',
				self::SOCIAL_OTHER.' scan.pdf',
				self::SOCIAL.' rectificatif.pdf',
				self::SOCIAL_OTHER.' autre.pdf',
			] as $deposit) {
				$deposits[] = $this->eFinancialYear['id'].' social '.$deposit;
			}

			$this->assertEquals($deposits, $this->getDeposits(), $label.' : les quatre envois y sont, dans leur ordre');

			$this->assertDownloaded('rectificatif.pdf', $noticeCorrected, $this->download('financialYear/index', 'downloadReconcileFile', ['checkKey' => ReconciliationLib::CHECK_SOCIAL, 'reference' => self::SOCIAL]), $label.' : l\'avis rectificatif');

		});

	}

	/** Chaque envoi refusé reprend celui qui passe, à une cause près. */
	public function testARefusedNoticeWritesNothing(): void {

		$this->createSocialAccounts();

		$label = $this->openYear(FinancialYear::ACCOUNTING, TRUE);

		self::operations($this->eFinancialYear, [['6461', \journal\Operation::DEBIT, 2239.00], ['431', \journal\Operation::CREDIT, 2239.00]]);

		$notice = self::getNotice('2 239,00');
		$deposits = $this->getDeposits();

		$refusals = [
			'File::fileInvalid' => fn() => $this->sendReconcileFile(ReconciliationLib::CHECK_SOCIAL, self::SOCIAL, 'avis.pdf', $notice, isUploaded: FALSE),
			'File::fileTooBig' => fn() => $this->sendReconcileFile(ReconciliationLib::CHECK_SOCIAL, self::SOCIAL, 'avis.pdf', $notice, size: 10485761),
			'Reconciliation::accountNotReconcilable' => fn() => $this->sendReconcileFile(ReconciliationLib::CHECK_SOCIAL, self::SOCIAL_OTHER, 'avis.pdf', $notice),
			'Reconciliation::checkNotReconcilable' => fn() => $this->sendReconcileFile('stock', self::SOCIAL, 'avis.pdf', $notice),
		];

		foreach($refusals as $fail => $send) {

			$this->assertFailed($fail, $send(), $label);
			$this->assertEquals([[], [], $deposits], [$this->getFiles(), $this->getAmounts(), $this->getDeposits()], $fail.' : ni pièce, ni montant, ni ligne au journal');

		}

		$this->assertReloaded('fileRead', $this->sendReconcileFile(ReconciliationLib::CHECK_SOCIAL, self::SOCIAL, 'avis.pdf', $notice, size: 10485760), $label.' : le même avis, à la taille admise');
		$this->assertEquals([['social '.self::SOCIAL.' avis.pdf' => $notice], [self::SOCIAL.' 2239 extracted']], [$this->getFiles(), $this->getAmounts()], 'est enregistré et lu');

		// Le retrait vise un compte du point, lui aussi
		$this->assertFailed('Reconciliation::accountNotReconcilable', $this->deleteReconcileFile(ReconciliationLib::CHECK_SOCIAL, self::SOCIAL_OTHER), $label.' : le retrait d\'un compte étranger au point');
		$this->assertEquals(['social '.self::SOCIAL.' avis.pdf' => $notice], $this->getFiles(), 'la pièce est restée');

	}

	public function testTheInventorySheetIsGivenBackAsItWas(): void {

		// Un tableur, dont les octets ne font pas un texte
		$sheet = "PK\x03\x04\x00\xff\xfe\r\n\x00Comptage du 31 décembre";
		$sheetCorrected = "PK\x03\x04\x00\xff\xfe\r\n\x00Comptage du 31 décembre, corrigé";

		$this->eachRegime(function(string $accountingMode, bool $hasVat) use($sheet, $sheetCorrected) {

			$label = $this->openYear($accountingMode, $hasVat);

			// Le procès-verbal d'affectation ne porte aucun compte non plus : seul son type le sépare de la feuille
			FileLib::save($this->eFinancialYear, FileLib::TYPE_ALLOCATION, 'affectation.pdf', "%PDF-1.4\nAffectation du résultat");

			$files = ['allocation  affectation.pdf' => "%PDF-1.4\nAffectation du résultat"];
			$deposits = $this->getDeposits();

			$thrown = $this->sendInventoryFile('comptage.xlsx', $sheet);

			if($accountingMode === FinancialYear::CASH_RECEIPTS) {

				$this->assertRefusedBy('acceptInventory', $thrown, $label.' : le dépôt');
				$this->assertSheets($files, $label.' : aucune feuille, et le procès-verbal est resté');

				return;

			}

			$this->assertInventoryStored($thrown, $label.' : la feuille');

			$this->assertSheets($files + ['inventory  comptage.xlsx' => $sheet], $label.' : la feuille est en base, à côté du procès-verbal');
			$this->assertDownloaded('comptage.xlsx', $sheet, $this->download('financialYear/inventory', 'downloadFile', []), $label.' : la feuille');

			foreach([
				'File::fileInvalid' => fn() => $this->sendInventoryFile('comptage-2.xlsx', $sheetCorrected, isUploaded: FALSE),
				'File::fileTooBig' => fn() => $this->sendInventoryFile('comptage-2.xlsx', $sheetCorrected, size: 10485761),
			] as $fail => $send) {

				$this->assertSheetRefused($fail, $send(), $label);
				$this->assertSheets($files + ['inventory  comptage.xlsx' => $sheet], $label.', '.$fail.' : la première feuille est restée');

			}

			$this->assertInventoryStored($this->sendInventoryFile('comptage-2.xlsx', $sheetCorrected), $label.' : la feuille corrigée');

			$this->assertSheets($files + ['inventory  comptage-2.xlsx' => $sheetCorrected], $label.' : elle prend la place de la première, et d\'elle seule');
			$this->assertEquals([...$deposits, $this->eFinancialYear['id'].' inventory  comptage.xlsx', $this->eFinancialYear['id'].' inventory  comptage-2.xlsx'], $this->getDeposits(), $label.' : le journal garde les deux dépôts, et aucun des refus');
			$this->assertDownloaded('comptage-2.xlsx', $sheetCorrected, $this->download('financialYear/inventory', 'downloadFile', []), $label.' : la feuille corrigée');

		});

	}

	private function assertReloaded(string $message, \Throwable $thrown, string $label): void {

		$this->assertTrue($thrown instanceof \ReloadAction, $label.' passe ('.$this->describeThrown($thrown).')');

		if($thrown instanceof \ReloadAction) {
			$this->assertEquals('Reconciliation::'.$message, new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($thrown), $label.', avec son message');
		}

	}

	/** Les pièces attendues en base, comparées en hexadécimal : les octets d'un tableur rendraient l'échec illisible. */
	private function assertSheets(array $expected, string $label): void {
		$this->assertEquals(array_map(bin2hex(...), $expected), array_map(bin2hex(...), $this->getFiles()), $label);
	}

	private function assertInventoryStored(\Throwable $thrown, string $label): void {

		$this->assertTrue($thrown instanceof \ReloadAction, $label.' passe ('.$this->describeThrown($thrown).')');

		if($thrown instanceof \ReloadAction) {
			$this->assertEquals('Inventory::fileStored', new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($thrown), $label.' recharge l\'inventaire avec son message');
		}

	}

	private function assertFailed(string $fail, \Throwable $thrown, string $label): void {
		$this->assertTrue(($thrown instanceof \FailAction and $thrown->getFailWatch()->has($fail)), $label.' : refusé par '.$fail.' ('.$this->describeThrown($thrown).')');
	}

	/** Le refus arrive par l'action qui l'arrête, ou par le retour à l'inventaire que la page prévoit : les deux conviennent. */
	private function assertSheetRefused(string $fail, \Throwable $thrown, string $label): void {

		if($thrown instanceof \RedirectAction) {
			$this->assertTrue(str_ends_with(new \ReflectionProperty(\RedirectAction::class, 'url')->getValue($thrown), '&error=financialYear\\'.$fail), $label.' : refusé par '.$fail);
		} else {
			$this->assertFailed($fail, $thrown, $label);
		}

	}

	private function assertRefusedBy(string $accept, \Throwable $thrown, string $label): void {
		$this->assertTrue(($thrown instanceof \NotExpectedAction and str_contains((string)$this->getRefusedText($thrown), $accept)), $label.' n\'existe pas ('.$this->describeThrown($thrown).')');
	}

	private function assertDownloaded(string $name, string $content, \Throwable $thrown, string $label): void {

		$this->assertTrue($thrown instanceof \DataAction, $label.' se télécharge ('.$this->describeThrown($thrown).')');

		if($thrown instanceof \DataAction) {
			$this->assertTrue(new \ReflectionProperty(\DataAction::class, 'data')->getValue($thrown) === $content, $label.' est rendue à l\'identique');
			$this->assertTrue(str_contains((string)new \ReflectionProperty(\DataAction::class, 'contentDisposition')->getValue($thrown), $name), $label.' garde son nom');
		}

	}

	private function sendReconcileFile(string $checkKey, string $reference, string $name, string $content, bool $isUploaded = TRUE, ?int $size = NULL): \Throwable {
		return $this->send('financialYear/index', 'doReconcileFile', 'reconciliationFile', ['checkKey' => $checkKey, 'reference' => $reference], $name, $content, $isUploaded, $size);
	}

	private function sendInventoryFile(string $name, string $content, bool $isUploaded = TRUE, ?int $size = NULL): \Throwable {
		return $this->send('financialYear/inventory', 'doFile', 'inventoryFile', [], $name, $content, $isUploaded, $size);
	}

	private function deleteReconcileFile(string $checkKey, string $reference): \Throwable {
		return $this->replay('financialYear/index', 'doDeleteReconcileFile', 'POST', ['checkKey' => $checkKey, 'reference' => $reference]);
	}

	private function download(string $request, string $name, array $input): \Throwable {
		return $this->replay($request, $name, 'GET', $input);
	}

	/**
	 * Joue l'envoi d'un fichier : posé sur le disque et décrit par `$_FILES` le temps du rejeu.
	 *
	 * @param bool $isUploaded FALSE pour un fichier du serveur, que l'envoi nommerait sans l'avoir téléversé
	 * @param ?int $size Le poids annoncé par PHP, celui du contenu par défaut
	 */
	private function send(string $request, string $action, string $field, array $input, string $name, string $content, bool $isUploaded, ?int $size): \Throwable {

		$filename = tempnam(sys_get_temp_dir(), 'closing-file');
		file_put_contents($filename, $content);

		if($isUploaded) {
			\invoicing\UploadedFileFixture::admit($filename);
		}

		$filesInitial = $_FILES;
		$_FILES = [$field => ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $filename, 'error' => UPLOAD_ERR_OK, 'size' => $size ?? strlen($content)]];

		try {
			return $this->replay($request, $action, 'POST', $input);
		} finally {

			$_FILES = $filesInitial;

			\invoicing\UploadedFileFixture::forget();
			unlink($filename);

		}

	}

	private function replay(string $request, string $name, string $method, array $input): \Throwable {

		return $this->replayPage($request, $name, $method, $this->getUser(), [
			'structure' => (string)static::STRUCTURE,
			'id' => (string)$this->eFinancialYear['id'],
		] + $input);

	}

	private function getUser(): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail(\structure\FixtureLib::AUTHOR)
			->get();

	}

	/**
	 * 2026 sous ce régime, sans pièce ni montant déjà déposés.
	 *
	 * @return string Le régime, pour les messages
	 */
	private function openYear(string $accountingMode, bool $hasVat): string {

		$eFinancialYear = $this->financialYearByYear('2026');

		FinancialYear::model()->update($eFinancialYear, [
			'accountingMode' => $accountingMode,
			'accountingType' => ($accountingMode === FinancialYear::CASH_RECEIPTS) ? FinancialYear::CASH : FinancialYear::ACCRUAL,
		]);

		FinancialYearLib::deleteCache($this->eStructure);

		// Sans build() : il refuse un changement daté non confirmé, que ce décor ne pose pas
		\structure\Configuration::model()
			->whereStructure($this->eStructure)
			->update(['hasVat' => $hasVat]);

		\structure\ConfigurationLib::forget($this->eStructure);

		$this->eFinancialYear = $this->financialYearByYear('2026');

		foreach([File::model(), Reconciliation::model()] as $module) {

			$module
				->whereFinancialYear($this->eFinancialYear)
				->delete();

		}

		return $accountingMode.' / '.($hasVat ? 'TVA' : 'sans TVA');

	}

	/** Les comptes de cotisations de deux associés, que le plan livré ne détaille pas. */
	private function createSocialAccounts(): void {

		$eFinancialYear = $this->financialYearByYear('2026');

		self::account($eFinancialYear, '6461', 'Cotisations du premier associé');
		self::account($eFinancialYear, '6462', 'Cotisations du second associé');

	}

	/** Les pièces de l'exercice relues en base, « type, compte, nom » => contenu. */
	private function getFiles(): array {

		$files = [];

		$cFile = File::model()
			->select(['type', 'reference', 'name', 'content'])
			->whereFinancialYear($this->eFinancialYear)
			->sort(['type' => SORT_ASC, 'reference' => SORT_ASC])
			->getCollection();

		foreach($cFile as $eFile) {
			$files[$eFile['type'].' '.$eFile['reference'].' '.$eFile['name']] = $eFile['content'];
		}

		return $files;

	}

	/** Les montants confrontés de l'exercice relus en base : compte, montant et provenance. */
	private function getAmounts(): array {

		return Reconciliation::model()
			->select(['accountLabel', 'amount', 'source'])
			->whereFinancialYear($this->eFinancialYear)
			->sort(['accountLabel' => SORT_ASC])
			->getCollection()
			->makeArray(fn(Reconciliation $eReconciliation) => $eReconciliation['accountLabel'].' '.$eReconciliation['amount'].' '.$eReconciliation['source']);

	}

	/** Les pièces déposées, au journal : exercice, type, compte et nom du fichier. */
	private function getDeposits(): array {
		return $this->getLogs(\securing\LogSetting::EVENT_FINANCIAL_YEAR_FILE_STORE, ['type', 'reference', 'name']);
	}

	/** Les pièces retirées, au journal : exercice, type et compte. */
	private function getDeletions(): array {
		return $this->getLogs(\securing\LogSetting::EVENT_FINANCIAL_YEAR_FILE_DELETE, ['type', 'reference']);
	}

	/** Les montants enregistrés, au journal : exercice, point de clôture, nombre de comptes et provenance. */
	private function getReadings(): array {
		return $this->getLogs(\securing\LogSetting::EVENT_FINANCIAL_YEAR_RECONCILE, ['checkKey', 'nAccount', 'source']);
	}

	/** Ce que le journal garde de cet événement, du plus ancien au plus récent : l'exercice, puis ces valeurs. */
	private function getLogs(string $event, array $properties): array {

		return \securing\Log::model()
			->select(['data'])
			->whereEvent($event)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(\securing\Log $eLog) => implode(' ', [$eLog['data']['financialYear']['id'], ...array_map(fn(string $property) => $eLog['data'][$property], $properties)]));

	}

	/** Un bordereau d'appel annuel d'une page, dont le texte se lit : le montant suit la phrase du bordereau réel. */
	private static function getNotice(string $amount): string {

		$stream = 'BT /F1 10 Tf 40 760 Td (Montant total de vos cotisations de l\'ann\\351e 2026     '.$amount.') Tj ET';

		$objects = [
			'<< /Type /Catalog /Pages 2 0 R >>',
			'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
			'<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 5 0 R >> >> /Contents 4 0 R >>',
			'<< /Length '.strlen($stream)." >>\nstream\n".$stream."\nendstream",
			'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
		];

		$pdf = "%PDF-1.4\n";
		$offsets = '';

		foreach($objects as $position => $object) {
			$offsets .= sprintf('%010d 00000 n ', strlen($pdf))."\n";
			$pdf .= ($position + 1)." 0 obj\n".$object."\nendobj\n";
		}

		return $pdf."xref\n0 6\n0000000000 65535 f \n".$offsets."trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";

	}

}
?>
