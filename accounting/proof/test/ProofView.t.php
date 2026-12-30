<?php
namespace proof;

/**
 * « Voir le justificatif » ouvre la fenêtre du document et « Aller au justificatif » mène à sa page
 * (`ProofUi::urlView()`), partout où un justificatif est nommé : la liste, ses dossiers, une écriture, une opération
 * bancaire, une immobilisation, un doublon refusé. Un fichier effacé n'a plus de fenêtre, et son lien mène à la page.
 *
 * Lancement : dev/test package=proof file=ProofView
 */
class ProofViewTest extends ProofFixtureTest {

	public function setUp(): void {

		parent::setUp();

		$this->connectAs(\structure\Role::FULL);

	}

	/** Le bug : la fenêtre ouverte de la liste ou d'une écriture n'a pas le chemin de la page, ou retire une page d'une fiche qui n'est pas à l'écran. */
	public function testTheWindowOutsideTheProofGoesToThePage(): void {

		$eProof = $this->depositOk(self::getImage('jpeg'), 'ticket.jpg');

		$body = $this->getWindow(ProofUi::urlPreview($eProof));

		$this->assertGoesToThePage($body, $eProof, 'proof-pages-open');
		$this->assertFalse(str_contains($body, 'doDeleteFile'), 'aucune page ne se retire hors de la fiche');
		$this->assertFalse(str_contains($body, 'doCreateFile'), 'ni ne s\'ajoute');

	}

	/** Le bug : la fenêtre d'un PDF n'a pas le chemin de la page, ou le met sous le document. */
	public function testTheWindowOfAPdfGoesToThePage(): void {

		$eProof = $this->depositOk();

		$this->assertGoesToThePage($this->getWindow(ProofUi::urlPreview($eProof)), $eProof, '<iframe');
		$this->assertFalse(str_contains($this->getWindow(ProofUi::urlPreview($eProof, read: TRUE)), s("Aller au justificatif")), 'la fiche ne mène pas à elle-même');

	}

	/** Le bug : `ProofPreview.here()` ne reconnait plus la fiche sous un panneau, et la fenêtre propose d'aller là où on est déjà. */
	public function testTheProofSaysWhichOneItIs(): void {

		$eProof = $this->depositOk();

		$eProof = $this->getProof($eProof);
		$eProof['tab'] = ProofLib::getTab($eProof);

		$this->assertTrue(str_contains(new ProofUi()->getReadHeader($eProof), '<div id="proof-read-header" data-proof="'.$eProof['id'].'">'), 'la fiche porte son justificatif');

	}

	/** Le bug : la fiche propose d'aller là où on est déjà, ou perd l'ajout et le retrait de ses pages. */
	public function testTheWindowOfTheProofKeepsItsPages(): void {

		$eProof = $this->depositOk(self::getImage('jpeg'), 'ticket.jpg');

		$actions = new ProofUi()->getReadActions($this->getProof($eProof), TRUE);

		$this->assertTrue(str_contains($actions, 'href="'.encode(ProofUi::urlPreview($eProof, read: TRUE)).'"'), 'la fiche ouvre sa fenêtre : '.$actions);

		$body = $this->getWindow(ProofUi::urlPreview($eProof, read: TRUE));

		$this->assertFalse(str_contains($body, s("Aller au justificatif")), 'la fiche ne mène pas à elle-même');
		$this->assertTrue(str_contains($body, 'doDeleteFile'), 'une page s\'y retire');
		$this->assertTrue(str_contains($body, 'doCreateFile'), 'une page s\'y ajoute');

	}

	/** Le bug : la liste ne montre le document qu'en passant par la page, ou le propose deux fois à la même largeur. */
	public function testTheListOpensTheWindowAndTheRowThePage(): void {

		$eProof = $this->depositOk();

		$row = $this->getRow($eProof);

		$this->assertEquals(['btn btn-only-icon btn-sm btn-outline-primary util-tooltip util-tooltip-end hide-sm-down', 'dropdown-item hide-md-up'], $this->getClasses($row, ProofUi::urlPreview($eProof)), 'l\'œil au bureau, l\'entrée de la roue au téléphone');
		$this->assertEquals(['util-link-cover'], $this->getClasses($row, ProofUi::url($eProof)), 'le rang mène toujours à la page');

	}

	/** Le bug : un rang sans roue, à la corbeille ou pour qui ne corrige pas, n'a plus d'accès au document au téléphone. */
	public function testARowWithoutGearKeepsTheWindow(): void {

		$eProof = $this->depositOk();
		$eProofOther = $this->depositOk(name: 'autre.pdf');

		// Sans build() : l'auteur d'un dépôt n'est pas une saisie, le cadriciel le pose à la création
		Proof::model()->update($eProofOther, ['createdBy' => new \user\User(['id' => self::USER + 1])]);

		ProofLib::delete($this->reload($eProof));

		$this->assertEquals(Proof::DELETED, $this->reload($eProof)['status'], 'contrôle du décor : à la corbeille');

		$class = ['btn btn-only-icon btn-sm btn-outline-primary util-tooltip util-tooltip-end'];

		$this->assertEquals($class, $this->getClasses($this->getRow($eProof), ProofUi::urlPreview($eProof)), 'la corbeille, à toutes les largeurs');

		$this->connectAs(\structure\Role::LIMITED);

		$this->assertEquals($class, $this->getClasses($this->getRow($eProofOther), ProofUi::urlPreview($eProofOther)), 'le dépôt d\'un autre en accès restreint, à toutes les largeurs');

	}

	/** Le bug : dans « Dossiers », le nom ouvre la fenêtre quand il mène à la page dans les autres onglets, ou la carte n'a plus d'accès au document. */
	public function testAFolderNamesThePageAndItsEyeTheWindow(): void {

		$eProof = $this->depositOk(name: 'voir-aller-dossier.pdf');
		Proof::model()->update($eProof, ['folder' => Proof::INSURANCE]); // Sans build() : le rangement a ses propres cas, seule la carte est lue ici

		$search = ProofLib::getSearch('voir-aller-dossier');

		$this->assertEquals([['proof-name'], ['btn btn-only-icon btn-sm btn-outline-primary util-tooltip util-tooltip-end proof-folder-view']], $this->getFolderClasses($search, $eProof), 'le nom et l\'œil');

		ProofLib::erase($this->reload($eProof));

		$this->assertTrue($this->reload($eProof)->isErased(), 'contrôle du décor : le fichier est effacé');
		$this->assertEquals([['proof-name'], []], $this->getFolderClasses($search, $eProof), 'effacé, il ne garde que le nom');

	}

	/** Le bug : la carte « Achats » ne suit pas les dossiers. */
	public function testAPurchaseNamesThePageAndItsEyeTheWindow(): void {

		$eProof = $this->depositOk(name: 'voir-aller-achat.pdf');

		$h = new ProofUi()->getFolders(...$this->getFolderArguments(ProofLib::getSearch(''), [$this->getProof($eProof)]));

		$this->assertEquals(['proof-name'], $this->getClasses($h, ProofUi::url($eProof)), 'le nom mène à la page');
		$this->assertEquals(['btn btn-only-icon btn-sm btn-outline-primary util-tooltip util-tooltip-end proof-folder-view'], $this->getClasses($h, ProofUi::urlPreview($eProof)), 'l\'œil ouvre le document');

	}

	/** Le bug : le document d'une immobilisation quitte sa fiche pour la page du justificatif. */
	public function testAnAssetOpensTheWindow(): void {

		if($this->requireFinancialYear() === FALSE) {
			return;
		}

		$eAsset = $this->createAsset();
		$eProof = $this->depositOk();
		$this->attachAsset($eProof, $eAsset);

		$this->assertEquals(['proof-name'], $this->getClasses($this->getAsset($eAsset), ProofUi::urlPreview($eProof)), 'le nom ouvre le document');

		ProofLib::erase($this->reload($eProof));

		$this->assertTrue($this->reload($eProof)->isErased(), 'contrôle du décor : le fichier est effacé');
		$this->assertEquals(['proof-name'], $this->getClasses($this->getAsset($eAsset), ProofUi::url($eProof)), 'effacé, il mène à la page');

	}

	/** Le bug : l'étiquette d'une écriture, son menu ou la page de l'opération quittent l'écran pour la page du justificatif. */
	public function testAnAttachedProofOpensTheWindow(): void {

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -18.4, 'CB VOIR ALLER');
		$eProof = $this->depositOk();
		$this->attachCashflow($eProof, $eCashflow)->validate();

		$hash = $this->createOperationGroup(18.4, 'Voir et aller');
		$eProofWritten = $this->depositOk(name: 'ecriture.pdf');
		$this->attachOperation($eProofWritten, $hash)->validate();

		$this->assertEquals([ProofUi::urlPreview($eProof)], $this->getLinks($this->getCashflow($eCashflow), $eProof), 'l\'opération bancaire, son icône et sa section');

		$tags = new ProofUi()->getOperationTags($this->getOperation($hash), TRUE);
		$this->assertTrue(str_contains($tags, '<a href="'.ProofUi::urlPreview($eProofWritten).'" class="dropdown-item">'.s("Voir le justificatif").'</a>'), 'le menu de l\'étiquette : '.$tags);

		$tags = new ProofUi()->getOperationTags($this->getOperation($hash), FALSE);
		$this->assertTrue(str_contains($tags, '<a href="'.ProofUi::urlPreview($eProofWritten).'" class="btn'), 'l\'étiquette sans geste : '.$tags);

		$tags = new ProofUi()->getTagRemovable(OperationLib::getByHash($hash)->first(), 'champ');
		$this->assertTrue(str_contains($tags, '<a href="'.ProofUi::urlPreview($eProofWritten).'" class="dropdown-item">'.s("Voir le justificatif").'</a>'), 'l\'étiquette de l\'écriture en saisie : '.$tags);

		foreach(['deux.pdf', 'trois.pdf', 'quatre.pdf'] as $name) {
			$this->attachOperation($this->depositOk(name: $name), $hash)->validate();
		}

		$tags = new ProofUi()->getOperationTags($this->getOperation($hash), TRUE);
		$this->assertEquals(4, substr_count($tags, '/proof/proof:preview'), 'au-delà de trois, chaque nom ouvre son document : '.$tags);

	}

	/** Le bug : « Voir » un fichier effacé ouvre une fenêtre introuvable. */
	public function testAnErasedProofGoesToThePage(): void {

		$eCashflow = $this->createBankCashflow(\bank\Cashflow::DEBIT, -18.4, 'CB VOIR EFFACE');
		$eProof = $this->depositOk();
		$this->attachCashflow($eProof, $eCashflow)->validate();

		$this->assertFalse(str_contains(new ProofUi()->getCashflowSections($this->getCashflow($eCashflow)), s("Justificatif non conservé")), 'contrôle : tant que le fichier est là, rien ne le dit effacé');

		$hash = $this->createOperationGroup(18.4, 'Voir un effacé');
		$this->attachOperation($eProof, $hash)->validate();

		ProofLib::erase($this->reload($eProof));

		$this->assertTrue($this->reload($eProof)->isErased(), 'contrôle du décor : le fichier est effacé');
		$this->assertTrue($this->runPage('preview', 'GET', ['id' => (string)$eProof['id']], 'proof/proof') instanceof \NotExistsAction, 'il n\'a plus de fenêtre');

		$this->assertEquals([ProofUi::url($eProof)], $this->getLinks($this->getCashflow($eCashflow), $eProof), 'l\'opération bancaire mène à la page');
		$this->assertTrue(str_contains(new ProofUi()->getCashflowSections($this->getCashflow($eCashflow)), '<div class="util-annotation">'.s("Justificatif non conservé").'</div>'), 'et le dit sous le nom');

		$tags = new ProofUi()->getTagRemovable(OperationLib::getByHash($hash)->first(), 'champ');
		$this->assertTrue(str_contains($tags, '<a href="'.ProofUi::url($eProof).'" class="dropdown-item">'.s("Aller au justificatif").'</a>'), 'le menu dit où il mène : '.$tags);

		$this->assertEquals([], $this->getClasses($this->getRow($eProof), ProofUi::urlPreview($eProof)), 'la liste ne propose pas de le voir');

		$message = new ProofUi()->getDuplicate($this->reload($eProof));
		$this->assertTrue(str_contains($message, '<a href="'.ProofUi::url($eProof).'">'.s("Aller au justificatif déposé le {date}", ['date' => \util\DateUi::numeric($this->reload($eProof)['createdAt'], \util\DateUi::DATE)]).'</a>'), 'le doublon non plus : '.$message);

	}

	/** Le corps de la fenêtre que la route rend pour cette adresse, comme `proof.v.php` la construit. */
	private function getWindow(string $url): string {

		parse_str(parse_url($url, PHP_URL_QUERY), $input);

		$action = $this->runPage('preview', 'GET', $input, 'proof/proof');

		$this->assertTrue($action instanceof \ViewAction, 'la fenêtre s\'ouvre');

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($action);

		return new ProofUi()->getPreviewPanel($data->e, $data->read)->body;

	}

	/** Le bouton de la fenêtre mène à la page, avant le document, qui remplit l'écran. */
	private function assertGoesToThePage(string $body, Proof $eProof, string $document): void {

		preg_match('/<a href="'.preg_quote(ProofUi::url($eProof), '/').'" class="btn [^>]*>'.s("Aller au justificatif").'<\/a>/', $body, $matches, PREG_OFFSET_CAPTURE);

		$this->assertEquals(1, count($matches), 'la fenêtre mène à la page : '.$body);
		$this->assertTrue(str_contains($body, $document), 'contrôle : le document est montré');
		$this->assertTrue(($matches[0][1] ?? PHP_INT_MAX) < strpos($body, $document), 'au-dessus du document');
		$this->assertTrue(str_contains($matches[0][0] ?? '', 'onrender="ProofPreview.here(this, '.$eProof['id'].')"'), 'et se retire au-dessus de sa propre fiche');

	}

	/** Les classes du lien vers la page, puis de celui qui ouvre la fenêtre, dans l'étagère des dossiers. */
	private function getFolderClasses(\Search $search, Proof $eProof): array {

		$h = new ProofUi()->getFolders(...$this->getFolderArguments($search, []));

		return [$this->getClasses($h, ProofUi::url($eProof)), $this->getClasses($h, ProofUi::urlPreview($eProof))];

	}

	/** L'onglet « Justificatifs » de la fiche d'une immobilisation, comme sa page le lit. */
	private function getAsset(\asset\Asset $eAsset): string {
		return new AssetUi()->getProofs($eAsset, AssetLib::getByAsset($eAsset));
	}

	/** Ce que la page donne à l'étagère des dossiers, sans dossier libre ni immobilisation. */
	private function getFolderArguments(\Search $search, array $purchases): array {
		return [ProofLib::getByFolders($search), array_fill_keys(ProofLib::FOLDERS, 1), new \Collection(), new \Collection(), [], $search, FALSE, $purchases, count($purchases), new \Collection(), 0, 0, 0];
	}

	private function getProof(Proof $eProof): Proof {

		$eProof = $this->reload($eProof);

		ProofLib::fillList(new \Collection([$eProof]), ProofLib::getSearch(''), FolderLib::getAll(), []);

		return $eProof;

	}

	private function getRow(Proof $eProof): string {

		$eProof = $this->getProof($eProof);

		return new ProofUi()->getRow($eProof, $eProof->canWrite());

	}

	private function getCashflow(\bank\Cashflow $eCashflow): \bank\Cashflow {

		$eCashflow = \bank\CashflowLib::getById($eCashflow['id']);

		CashflowLib::fillCashflows(new \Collection([$eCashflow]));

		return $eCashflow;

	}

	private function getOperation(string $hash): \journal\Operation {

		$cOperation = \journal\Operation::model()
			->select(\journal\Operation::getSelection())
			->whereHash($hash)
			->getCollection();

		OperationLib::fillOperations($cOperation, onEveryLine: TRUE);

		return $cOperation->first();

	}

	/** Où mènent l'icône de l'opération dans la liste et le nom du justificatif sur sa page, sans répétition. */
	private function getLinks(\bank\Cashflow $eCashflow, Proof $eProof): array {

		$links = [];

		foreach([implode('', new ProofUi()->getCashflowStates($eCashflow)), new ProofUi()->getCashflowSections($eCashflow)] as $html) {

			preg_match_all('/href="([^"]*\/proof\/proof(?::preview)?[?&][^"]*)"/', $html, $matches);

			$this->assertEquals(1, count($matches[1]), 'un lien vers le justificatif : '.$html);

			$links = [...$links, ...$matches[1]];

		}

		return array_values(array_unique($links));

	}

	/** Les classes des liens qui mènent à cette adresse, dans l'ordre. */
	private function getClasses(string $html, string $url): array {

		preg_match_all('/<a href="'.preg_quote($url, '/').'" class="([^"]*)"/', $html, $matches);

		return $matches[1];

	}

}
?>
