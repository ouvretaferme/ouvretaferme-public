<?php
namespace proof;

/**
 * Une page ajoutée ou retirée depuis la fiche d'un justificatif photo : la réponse se rend, la page
 * passée en base. La fiche est une page entière depuis le 2026-10-07, et non plus un panneau posé sur la
 * liste : la réponse n'a aucune ligne de la liste à redessiner. Le 2026-11-18, la réponse redessinait
 * encore cette ligne, avec un justificatif que `ProofLib::fillList()` n'avait pas complété, et levait
 * sur ce qu'il pose, `eLoan` compris, après avoir écrit la page.
 *
 * Le second retrait d'une page déjà partie s'y joue aussi, depuis la fiche, le panneau de dépôt et « Mes
 * justificatifs » : la réponse dit pourquoi, ôte de l'écran toutes les pages parties et renumérote les autres.
 *
 * Lancement : dev/test package=proof file=FileRead
 */
class FileReadTest extends ProofFixtureTest {

	private string $output = '';

	public function testDeleteFromSheetRenders(): void {

		$eProof = $this->depositOk(self::getJpeg(), 'ticket.jpg');
		$eFileSecond = $this->addFile($eProof);

		$this->connectAuthor();

		$action = $this->runPage('doDeleteFile', 'POST', ['id' => (string)$eFileSecond['id'], 'origin' => 'read'], 'proof/proof');

		$this->assertTrue($action instanceof \ViewAction, 'la page se retire depuis la fiche');
		$this->assertEquals(1, Proof::model()->select('files')->whereId($eProof)->get()['files'], 'le justificatif garde une page');
		$this->assertEquals('', $this->render(new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action), 'doDeleteFile'), 'et la réponse de la fiche se rend');

	}

	public function testSecondRemovalFromSheet(): void {

		[$eProof, $eFileFirst, $eFileSecond] = $this->depositTwo();

		$this->remove($eFileSecond, $eProof, 'read');

		$data = $this->assertAnswer($this->remove($eFileSecond, $eProof, 'read'), 'File::page.removed', 'proof/proof');

		$this->assertEquals([$eFileFirst['id']], $data->eProof['cFile']->getIds(), 'l\'aperçu est rendu avec la page qui reste');
		$this->assertTrue(str_contains($this->output, '#proof-read-preview .proof-pages'), 'à la place de celui qui montrait la page partie');

	}

	public function testSecondRemovalFromDeposit(): void {
		$this->assertDepositShows(['Page 1', 'Page 2'], [2], 2, 'proof/proof');
	}

	public function testSecondRemovalFromMine(): void {

		$this->connectAs(\structure\Role::DENIED);
		$this->assertDepositShows(['Page 1', 'Page 2'], [2], 2, 'proof/mine');

	}

	/** Trois pages dans le panneau de dépôt, deux retirées dans un autre onglet, puis la croix de la première des deux. */
	public function testSeveralPagesGoneLeaveTheDeposit(): void {

		$this->assertDepositShows(['Page 1'], [1, 2], 1, 'proof/proof');

		$this->connectAs(\structure\Role::DENIED);
		$this->assertDepositShows(['Page 1'], [1, 2], 1, 'proof/mine');

	}

	/** La première page partie, celles qui restent prennent leur nouvelle place à l'écran. */
	public function testRemainingPagesAreRenumbered(): void {

		$this->assertDepositShows(['Page 1', 'Page 2'], [0], 0, 'proof/proof');

		$this->connectAs(\structure\Role::DENIED);
		$this->assertDepositShows(['Page 1', 'Page 2'], [0], 0, 'proof/mine');

	}

	/** À la corbeille avec son justificatif, la dernière page est encore en base. */
	public function testSecondRemovalOfTheLastPageTrashed(): void {

		$eProof = $this->depositOk(self::getJpeg(), 'ticket.jpg');
		$eFile = $this->getFile($eProof);

		$this->connectAuthor();

		$this->remove($eFile, $eProof, 'read');

		$this->assertEquals(Proof::DELETED, $this->reload($eProof)['status'], 'contrôle du décor : le justificatif est à la corbeille');

		$action = $this->remove($eFile, $eProof, 'read');

		$this->assertTrue($action instanceof \FailAction and $action->getFailWatch()->has('File::proof.deleted'), 'depuis la fiche, le refus dit que le justificatif est supprimé');

		$data = $this->assertAnswer($this->remove($eFile, $eProof, 'deposit'), 'File::proof.deleted', 'proof/proof');

		$this->assertTrue($data->eProof->empty(), 'depuis le panneau, la réponse n\'a plus de page à montrer');

	}

	/** Qui lit la comptabilité sans la gérer ne retire rien, et n'apprend rien d'une page absente. */
	public function testAbsentPageStaysNotFoundWithoutTheRight(): void {

		[$eProof, , $eFileSecond] = $this->depositTwo();

		$this->remove($eFileSecond, $eProof, 'read');

		$this->assertEquals(\NotExistsAction::class, get_class($this->remove($eFileSecond, new Proof(['id' => $eProof['id'] + 1000]), 'read')), 'avec un justificatif absent, la page est introuvable');

		$this->connectAs(\structure\Role::LIMITED);

		$this->assertEquals(\NotExistsAction::class, get_class($this->remove($eFileSecond, $eProof, 'read')), 'sans le droit de gérer la comptabilité, la page est introuvable');

	}

	/** Le justificatif et ses deux pages, dans leur ordre. */
	private function depositTwo(): array {

		$eProof = $this->depositOk(self::getJpeg(), 'ticket.jpg');
		$eFileSecond = $this->addFile($eProof);

		$this->connectAuthor();

		return [$eProof, $this->getFile($eProof), $eFileSecond];

	}

	/**
	 * Le retrait tel que l'écran l'envoie : la page, le justificatif où il la montrait et, depuis le panneau, le nom que
	 * prend le justificatif quand sa première page part.
	 */
	private function remove(File $eFile, Proof $eProof, string $origin, string $page = 'proof/proof'): \Action {
		return $this->runPage('doDeleteFile', 'POST', ['id' => (string)$eFile['id'], 'proof' => (string)$eProof['id'], 'origin' => $origin] + ($origin === 'deposit' ? ['fileName' => 'suite.jpg'] : []), $page);
	}

	/**
	 * Le panneau de dépôt tel que la réponse le laisse à l'écran : il montre trois pages, `$gone` partent d'un autre
	 * onglet, puis la croix de la page `$clicked` est touchée. Les pages sont désignées par leur rang, à partir de zéro.
	 */
	private function assertDepositShows(array $expected, array $gone, int $clicked, string $page): void {

		$eProof = $this->depositOk(self::getJpeg(), 'ticket.jpg');
		$this->addFile($eProof);
		$this->addFile($eProof);

		if($page === 'proof/proof') {
			$this->connectAuthor();
		}

		$eProofShown = ProofLib::getById($eProof['id'], Proof::getSelection());

		ProofLib::fillLinks(new \Collection([$eProofShown]));
		ProofLib::fillFiles(new \Collection([$eProofShown]));

		$files = [];
		$previews = '';

		foreach($eProofShown['cFile'] as $eFile) {
			$files[] = $eFile;
			$previews .= new ProofUi()->getPage($eFile, 'deposit');
		}

		$document = \Dom\HTMLDocument::createFromString('<div id="proof-deposit"><div class="proof-deposit-current">'.$previews.'</div></div>', LIBXML_NOERROR);

		$this->assertEquals(['Page 1', 'Page 2', 'Page 3'], $this->getPagesShown($document), 'contrôle du décor : trois pages à l\'écran, '.$page);

		foreach($gone as $rank) {
			$this->remove($files[$rank], $eProof, 'deposit', $page);
		}

		$this->assertAnswer($this->remove($files[$clicked], $eProof, 'deposit', $page), 'File::page.removed', $page);
		$this->playAnswer($document);

		$this->assertEquals($expected, $this->getPagesShown($document), 'le panneau montre les pages qui restent, à leur place, '.$page);

	}

	private function getPagesShown(\Dom\HTMLDocument $document): array {
		return array_map(fn(\Dom\Element $node) => $node->textContent, iterator_to_array($document->querySelectorAll('[data-proof-file] > span'), FALSE));
	}

	/** Les vignettes ôtées ou redessinées par la réponse gardée dans `$output`, comme `ajax.js` le fait. */
	private function playAnswer(\Dom\HTMLDocument $document): void {

		foreach(json_decode($this->output, TRUE)['__instructions'] as $instruction) {

			// Une instruction `js` n'a pas de sélecteur
			if($instruction[0] !== 'qs' and $instruction[0] !== 'qsa') {
				continue;
			}

			[$mode, $selector, $changes] = $instruction;

			$nodes = iterator_to_array($document->querySelectorAll($selector), FALSE);

			foreach(($mode === 'qs') ? array_slice($nodes, 0, 1) : $nodes as $node) {

				foreach($changes as [$name, $arguments]) {

					if($name === 'remove') {
						$node->remove();
					} else if($name === 'outerHtml') {
						$node->outerHTML = $arguments[0];
					}

				}

			}

		}

	}

	/** Une réponse qui redessine l'écran et porte le refus, avec son texte. */
	private function assertAnswer(\Action $action, string $fail, string $page): \stdClass {

		$this->assertEquals(\ViewAction::class, get_class($action), 'le second retrait rend l\'écran');

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);
		$fails = $data->fw->format();

		$this->assertEquals([$fail], array_column($fails, 0), 'avec le refus');
		$this->assertEquals('', $this->render($data, 'doDeleteFile', $page), 'et la réponse se rend');
		$this->assertTrue($fails[0][1] !== $fail and str_contains($this->output, trim(json_encode($fails[0][1], JSON_UNESCAPED_UNICODE), '"')), 'le texte du refus est dans la réponse');

		return $data;

	}

	/**
	 * La réponse de `doCreateFile` à la fiche, sur les données que la route lui pose. La route elle-même ne
	 * se joue pas en ligne de commande : `FileLib::getUploaded()` passe par `is_uploaded_file()`, qui
	 * refuse tout fichier qu'aucun envoi HTTP n'a déposé.
	 */
	public function testCreateFromSheetRenders(): void {

		$eProof = $this->depositOk(self::getJpeg(), 'ticket.jpg');
		$eFileSecond = $this->addFile($eProof);

		$this->connectAuthor();

		$eProofRead = ProofLib::getById($eProof['id'], Proof::getSelection());

		ProofLib::fillLinks(new \Collection([$eProofRead]));
		ProofLib::fillVatRequired(new \Collection([$eProofRead]));
		ProofLib::fillDocumented(new \Collection([$eProofRead]));
		SuggestionLib::fillProofs(new \Collection([$eProofRead]));
		ProofLib::fillFolders(new \Collection([$eProofRead]), FolderLib::getAll());
		ProofLib::fillFiles(new \Collection([$eProofRead]));

		$data = new \stdClass();
		$data->origin = 'read';
		$data->row = NULL;
		$data->page = 1;
		$data->converted = FALSE;
		$data->e = $eProofRead['cFile'][$eFileSecond['id']];

		$this->assertEquals('', $this->render($data, 'doCreateFile'), 'la réponse de la fiche se rend après l\'ajout');

	}

	/**
	 * La vue `$name` de la page rendue sur `$data` comme pour le navigateur, gardée dans `$output` : rien en cas de
	 * succès, sinon ce qui l'a interrompue. Une vue s'enregistre sous son nom dans un registre unique du processus
	 * (`View::__construct()`), où deux fichiers de vue qui déclarent `index` se refusent : le fichier se
	 * charge sur un registre vide, que le test rend ensuite tel qu'il l'a trouvé.
	 */
	private function render(\stdClass $data, string $name, string $page = 'proof/proof'): string {

		$views = new \ReflectionProperty(\View::class, 'views');
		$viewsBefore = $views->getValue();
		$views->setValue(NULL, []);

		ob_start();

		try {
			require \Package::getFileFromUri($page, 'view');
			new \ViewAction($data, view: $views->getValue()[$name])->run();
			return '';
		} catch(\Throwable $exception) {
			return get_class($exception).' '.$exception->getMessage();
		} finally {
			$this->output = ob_get_clean();
			$views->setValue(NULL, $viewsBefore);
		}

	}

	/** Une page de plus, comme `doCreateFile` l'écrit, `build()` compris. */
	private function addFile(Proof $eProof): File {

		$eFile = new File([
			'proof' => ProofLib::getById($eProof['id'], Proof::getSelection()),
		]);

		ProofLib::fillLinks(new \Collection([$eFile['proof']]));

		$fw = new \FailWatch();

		$eFile->build(['content'], ['content' => self::getJpeg()], new \PropertyList('create', 'page'));

		if($fw->ko()) {
			throw new \Exception('page refusée : '.json_encode($fw->get()));
		}

		FileLib::create($eFile);

		return $eFile;

	}

	/** Un JPEG différent à chaque appel, une page déjà déposée étant refusée comme doublon. */
	private static function getJpeg(): string {

		$image = new \Imagick();
		$image->newPseudoImage(120, 80, 'gradient:#4a7c2f-#f2e8cf');
		$image->setImageFormat('jpeg');
		$image->setImageProperty('comment', bin2hex(random_bytes(8)));

		$content = $image->getImageBlob();
		$image->clear();

		return $content;

	}

}
?>
