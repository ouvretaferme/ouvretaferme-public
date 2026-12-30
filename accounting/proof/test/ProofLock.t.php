<?php
namespace proof;

/**
 * Les gardes que le rangement et la passe d'effacement relisent sous verrou dans la transaction qui écrit. Chaque
 * cas passe au Lib un élément jugé avant qu'une autre écriture validée ne le rende faux : c'est l'état où une
 * seconde requête simultanée laisse la première.
 *
 * Lancement : dev/test package=proof file=ProofLock
 */
class ProofLockTest extends ProofFixtureTest {

	/** Un nom qu'aucun dossier de la dev ne porte. */
	const NAME = 'Coopérative Brindejonc';

	public function testAFilingIntoAFolderDeletedSinceBuildIsRefused(): void {

		$eFolder = $this->createFolder();
		$eProof = $this->depositOk(name: 'rangement-dossier-supprime.pdf');

		$fw = new \FailWatch();

		$properties = new \PropertyList('update');
		$eProof->build(['folder'], ['folder' => $eFolder['id']], $properties);

		$this->assertTrue($fw->ok(), 'contrôle du décor : le dossier existe au build()');

		FolderLib::delete($eFolder);

		ProofLib::update($eProof, $properties->getBuilt());

		$this->assertTrue($fw->has('Proof::folder.customFolderUnknown'), 'le dossier supprimé depuis le build() refuse le rangement');
		$this->assertTrue($this->reload($eProof)['customFolder']->empty(), 'le justificatif reste hors de tout dossier');

	}

	public function testADepositIntoAFolderDeletedSinceBuildLandsOutside(): void {

		$eFolder = $this->createFolder();

		$eFile = new File();
		$eFile->build(['content'], ['content' => self::getPdf()]);

		$eProof = new Proof();
		$eProof->build(['fileName', 'folder'], ['fileName' => 'depot-dossier-supprime.pdf', 'folder' => (string)$eFolder['id']]);

		$this->assertTrue($eProof['customFolder']->is($eFolder), 'contrôle du décor : le dépôt vise le dossier');

		FolderLib::delete($eFolder);

		ProofLib::create($eProof, $eFile);

		$eProof = $this->reload($eProof);

		$this->assertTrue($eProof->notEmpty(), 'le fichier est déposé');
		$this->assertTrue($eProof['customFolder']->empty(), 'hors de tout dossier, comme ceux que la suppression a sortis');

	}

	public function testTheErasePassKeepsAProofFiledSinceItsList(): void {

		$eProofFiled = $this->depositOk(name: 'effacement-range.pdf');
		$eProofFree = $this->depositOk(name: 'effacement-libre.pdf');

		$this->setClockAfterExpiry($eProofFiled);

		$cProofListed = ProofLib::applyStored(Proof::model()->select('id'))
			->whereId('IN', [$eProofFiled['id'], $eProofFree['id']])
			->sort(['id' => SORT_ASC])
			->getCollection(index: 'id');

		$this->assertEquals([$eProofFiled['id'], $eProofFree['id']], $cProofListed->getIds(), 'contrôle du décor : la passe liste les deux');

		$eProofFiled['folder'] = Proof::INSURANCE;
		ProofLib::update($eProofFiled, ['folder']); // Sans build() : seul compte ici le dossier fixe, qui garde le fichier (DO-8).

		$this->assertFalse(ProofLib::erase($cProofListed[$eProofFiled['id']], stored: TRUE), 'rangé depuis la liste, il est gardé');
		$this->assertTrue(FileLib::getByProof($eProofFiled)->first()['hash'] !== NULL, 'son fichier est encore là');

		$this->assertTrue(ProofLib::erase($cProofListed[$eProofFree['id']], stored: TRUE), 'contrôle du contrôle : l\'autre est effacé');
		$this->assertTrue(FileLib::getByProof($eProofFree)->first()['hash'] === NULL, 'son fichier est effacé');

	}

	private function createFolder(): Folder {

		$eFolder = new Folder();

		$fw = new \FailWatch();
		$eFolder->build(['name'], ['name' => self::NAME]);
		$this->assertTrue($fw->ok(), 'contrôle du décor : le dossier se crée');

		FolderLib::create($eFolder);

		return $eFolder;

	}

}
?>
