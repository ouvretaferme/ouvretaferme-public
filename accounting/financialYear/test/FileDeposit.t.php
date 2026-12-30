<?php
namespace financialYear;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/UploadedFileFixture.php';

/**
 * Le dépôt de la feuille de comptage (`financialYear/inventory:doFile`) et du dossier comptable
 * (`overview/index:doAccountingFile`), du formulaire de l'écran à la réponse de la page.
 *
 * Un fichier refusé arrive par `FailAction`, que seul un envoi ajax affiche dans l'écran : un formulaire classique
 * remplaçait la page par son message en texte nu. Chaque cas part donc du formulaire que l'écran rend, adresse et champs
 * cachés compris. Un refus n'écrit rien et laisse la pièce déjà déposée, un dépôt accepté recharge l'écran avec son message.
 *
 * L'attente du bouton et le même fichier repris après un refus tiennent au JavaScript, que ce test ne joue pas.
 *
 * Le dossier comptable est celui de l'exercice affiché, même quand un autre exercice a été consulté depuis, dans un
 * autre onglet : déposer, télécharger et supprimer le nomment.
 *
 * Le décor : F5, exercice 2026 terminé, l'horloge posée au 15 janvier 2027, une première pièce de chaque type déjà
 * déposée, et 2027 pour dernier exercice consulté. Chaque fichier envoyé est retiré du disque avec l'envoi.
 *
 * php framework/lime.php -e dev dev/test package=financialYear file=FileDeposit
 */
class FileDepositTest extends \account\AccountingTest {

	use \structure\PageReplayFixture;

	const STRUCTURE = \structure\FixtureLib::F5;

	const MESSAGES = [
		FileLib::TYPE_INVENTORY => 'Inventory::fileStored',
		FileLib::TYPE_ACCOUNTING => 'File::accountingStored',
	];

	public function setUp(): void {

		parent::setUp();

		$this->setClock('2027-01-15 10:00:00');

	}

	public function tearDown(): void {

		// L'exercice consulté est gardé dans Redis, hors de la transaction du test
		$key = 'structure-member-view-'.static::STRUCTURE.'-'.$this->getUser()['id'];

		\Cache::redis()->delete($key);

		$viewsCached = new \ReflectionProperty(\structure\MemberLib::class, 'viewsCached');
		$viewsCached->setValue(NULL, array_diff_key($viewsCached->getValue(), [$key => TRUE]));

		parent::tearDown();

	}

	public function testARefusedFileIsToldInTheScreen(): void {

		foreach(array_keys(self::MESSAGES) as $type) {

			// Une première pièce, que le refus ne doit pas emporter
			FileLib::save($this->financialYearByYear('2026'), $type, 'premier.pdf', 'Premier');

			$form = $this->getForm($type);

			$this->assertTrue($form['url'] !== NULL, $type.' : le formulaire part en ajax');
			$this->assertEquals('multipart/form-data', $form['enctype'], $type.' : il porte un fichier');

			foreach([
				'non reçu' => ['File::fileInvalid', fn() => $this->send($type, 'second.pdf', 'Second', isUploaded: FALSE)],
				'vide' => ['File::fileInvalid', fn() => $this->send($type, 'second.pdf', '')],
				'trop lourd' => ['File::fileTooBig', fn() => $this->send($type, 'second.pdf', 'Second', size: FileLib::MAX_SIZE + 1)],
			] as $case => [$fail, $send]) {

				$thrown = $send();

				$this->assertTrue(($thrown instanceof \FailAction and $thrown->getFailWatch()->has($fail)), $type.', '.$case.' : refusé par '.$fail.' ('.$this->describeThrown($thrown).')');
				$this->assertEquals(['premier.pdf' => 'Premier'], $this->getFiles($type), $type.', '.$case.' : la première pièce est restée');

			}

			// Le même envoi passe une fois la cause retirée
			$this->assertStored($type, $this->send($type, 'second.pdf', 'Second'));
			$this->assertEquals(['second.pdf' => 'Second'], $this->getFiles($type), $type.' : la seconde pièce a remplacé la première');

		}

	}

	public function testTheAccountingFileIsTheOneOfTheFinancialYearShown(): void {

		foreach(['2026', '2027'] as $year) {
			FileLib::save($this->financialYearByYear($year), FileLib::TYPE_ACCOUNTING, $year.'.pdf', 'Dossier '.$year);
		}

		$eFinancialYear = $this->financialYearByYear('2026');

		$document = \Dom\HTMLDocument::createFromString(
			new FinancialYearUi()->getAccountingFile($this->eStructure, $eFinancialYear, FileLib::getByType($eFinancialYear, FileLib::TYPE_ACCOUNTING)),
			LIBXML_NOERROR
		);

		$links = $document->querySelectorAll('a[data-ajax-download]');
		$delete = $document->querySelector('button[data-ajax]');

		$this->assertEquals(2, $links->length, 'le nom de la pièce et le bouton la téléchargent');
		$this->assertTrue($delete !== NULL, 'un bouton la supprime');

		foreach($links as $link) {

			$thrown = $this->follow($link->getAttribute('href'), 'downloadAccountingFile', 'GET');

			$this->assertTrue($thrown instanceof \DataAction, 'le téléchargement rend un fichier ('.$this->describeThrown($thrown).')');
			$this->assertEquals('Dossier 2026', new \ReflectionProperty(\DataAction::class, 'data')->getValue($thrown), 'celui de l\'exercice affiché');

		}

		$thrown = $this->follow($delete->getAttribute('data-ajax'), 'doDeleteAccountingFile', 'POST');

		$this->assertTrue($thrown instanceof \ReloadAction, 'la suppression recharge l\'écran ('.$this->describeThrown($thrown).')');
		$this->assertEquals([], $this->getFiles(FileLib::TYPE_ACCOUNTING), 'la pièce de 2026 est supprimée');
		$this->assertEquals(['2027.pdf' => 'Dossier 2027'], $this->getFiles(FileLib::TYPE_ACCOUNTING, '2027'), 'celle de 2027 est restée');

	}

	/** Suit une adresse que l'écran rend vers une action de la page du dossier comptable. */
	private function follow(string $url, string $action, string $method): \Throwable {

		[$path, $query] = explode('?', $url);
		parse_str($query, $address);

		$this->assertEquals('/overview/index:'.$action, $path);

		$this->viewLastFinancialYear();

		return $this->replayPage('overview/index', $action, $method, $this->getUser(), $method === 'GET' ? $address : [], $address);

	}

	/** L'exercice 2027 consulté dans un autre onglet, que la page retient pour les adresses qui n'en nomment aucun. */
	private function viewLastFinancialYear(): void {

		$this->replayPage('overview/index', 'downloadAccountingFile', 'GET', $this->getUser(), [
			'structure' => (string)static::STRUCTURE,
			'financialYear' => (string)$this->financialYearByYear('2027')['id'],
		]);

	}

	private function assertStored(string $type, \Throwable $thrown): void {

		$this->assertTrue($thrown instanceof \ReloadAction, $type.' : le dépôt recharge l\'écran ('.$this->describeThrown($thrown).')');

		if($thrown instanceof \ReloadAction) {
			$this->assertEquals(self::MESSAGES[$type], new \ReflectionProperty(\ReloadAction::class, 'fqn')->getValue($thrown), $type.' : avec son message');
		}

	}

	/**
	 * Le formulaire de dépôt tel que l'écran le rend.
	 *
	 * @return array{url: ?string, enctype: ?string, input: array<string, string>, field: string}
	 */
	private function getForm(string $type): array {

		$eFinancialYear = $this->financialYearByYear('2026');
		$eFile = FileLib::getByType($eFinancialYear, $type);

		$eFinancialYear['eFile'] = $eFile;

		$lines = InventoryLib::getLines($this->eStructure, $eFinancialYear);

		[$html, $id, $field] = match($type) {
			FileLib::TYPE_INVENTORY => [new InventoryUi()->index($this->eStructure, $eFinancialYear, $lines, InventoryLib::getAddableAccounts($this->eStructure, $eFinancialYear, $lines)), 'account-inventory-file', 'inventoryFile'],
			FileLib::TYPE_ACCOUNTING => [new FinancialYearUi()->getAccountingFile($this->eStructure, $eFinancialYear, $eFile), 'accounting-file', 'accountingFile'],
		};

		$document = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR);
		$form = $document->querySelector('form#'.$id);

		$this->assertTrue($form !== NULL, $type.' : l\'écran a son formulaire de dépôt');
		$this->assertTrue($document->querySelector('input[type="file"][name="'.$field.'"]') !== NULL, $type.' : et son champ de fichier');

		$input = [];

		foreach($form->querySelectorAll('input[type="hidden"]') as $hidden) {
			$input[$hidden->getAttribute('name')] = $hidden->getAttribute('value');
		}

		return [
			'url' => $form->getAttribute('data-ajax-form'),
			'enctype' => $form->getAttribute('enctype'),
			'input' => $input,
			'field' => $field,
		];

	}

	/**
	 * Envoie un fichier par le formulaire de l'écran, posé sur le disque le temps du rejeu.
	 *
	 * @param bool $isUploaded FALSE pour un fichier du serveur, que l'envoi nommerait sans l'avoir téléversé
	 * @param ?int $size Le poids annoncé par PHP, celui du contenu par défaut
	 */
	private function send(string $type, string $name, string $content, bool $isUploaded = TRUE, ?int $size = NULL): \Throwable {

		$form = $this->getForm($type);

		[$request, $action] = match($type) {
			FileLib::TYPE_INVENTORY => ['financialYear/inventory', 'doFile'],
			FileLib::TYPE_ACCOUNTING => ['overview/index', 'doAccountingFile'],
		};

		[$path, $query] = explode('?', $form['url']);
		parse_str($query, $address);

		$this->assertEquals('/'.$request.':'.$action, $path, $type.' : le formulaire vise sa page');

		$this->viewLastFinancialYear();

		$filename = tempnam(sys_get_temp_dir(), 'file-deposit');
		file_put_contents($filename, $content);

		if($isUploaded) {
			\invoicing\UploadedFileFixture::admit($filename);
		}

		$filesInitial = $_FILES;
		$_FILES = [$form['field'] => ['name' => $name, 'type' => 'application/octet-stream', 'tmp_name' => $filename, 'error' => UPLOAD_ERR_OK, 'size' => $size ?? strlen($content)]];

		try {
			return $this->replayPage($request, $action, 'POST', $this->getUser(), $form['input'], $address);
		} finally {

			$_FILES = $filesInitial;

			\invoicing\UploadedFileFixture::forget();
			unlink($filename);

		}

	}

	private function getUser(): \user\User {

		return \user\User::model()
			->select(\user\User::getSelection())
			->whereEmail('decor.f5.admin@example.org')
			->get();

	}

	/** @return array<string, string> Les pièces de ce type relues en base, contenu par nom */
	private function getFiles(string $type, string $year = '2026'): array {

		$files = [];

		foreach(File::model()->select(['name', 'content'])->whereFinancialYear($this->financialYearByYear($year))->whereType($type)->getCollection() as $eFile) {
			$files[$eFile['name']] = $eFile['content'];
		}

		return $files;

	}

}
?>
