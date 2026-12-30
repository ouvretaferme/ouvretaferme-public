<?php
namespace loan;

/**
 * La façade de la lecture (`ReaderLib`) : ce que deviennent le geste et les deux dépôts quand aucune lecture
 * n'est déclarée.
 *
 * Lancement : dev/test package=loan file=Reader
 */
class ReaderTest extends ReadingFixtureTest {

	/**
	 * Sans lecture déclarée, le geste lève sous un code autre que 400, et les deux dépôts font naître le
	 * document interrompu, sans tâche dans la file.
	 */
	public function testNoReaderDeclared(): void {

		$property = new \ReflectionProperty(ReaderLib::class, 'reader');
		$saved = $property->getValue();
		$property->setValue(NULL, []);

		try {

			$this->assertFalse(ReaderLib::exists());

			try {
				ReaderLib::read('%PDF-1.4', Reading::CREATE, \structure\Structure::getConnected(), \Clock::timestamp() + 60);
				$this->assertTrue(FALSE, 'la lecture lève');
			} catch(ReaderMissingException $exception) {
				$this->assertEquals(500, $exception->getCode(), 'une installation mal câblée, pas une donnée refusée');
			}

			$tasks = $this->countTasks();

			$eReading = $this->deposit();

			$this->assertEquals(Reading::INTERRUPTED, $eReading['status'], 'le document déposé naît interrompu');
			$this->assertEquals(\media\Media::ACTIVE, $this->getMediaStatus($eReading['hash']), 'et garde son fichier pour la saisie à la main');

			$eProof = $this->createProof('offre-de-pret.pdf', \proof\Proof::LOAN);

			$dataView = new \stdClass();
			$this->assertEquals(\ViewAction::class, $this->executePage('POST', 'loan/reading:doCreateFromProof', ['proof' => $eProof['id']], $dataView), 'la lecture d\'un justificatif aboutit');
			$this->assertEquals(Reading::INTERRUPTED, ReadingLib::getById($dataView->e['id'])['status'], 'interrompue elle aussi');

			$this->assertEquals($tasks, $this->countTasks(), 'aucune lecture n\'attend dans la file');

			$this->assertEquals(\RedirectAction::class, $this->executePage('POST', 'loan/index:doCreate', $this->input(['reading' => $eReading['id'], 'accountLabel' => ''])), 'l\'emprunt se saisit à la main');
			$this->assertTrue(ReadingLib::getById($eReading['id'])['loan']->notEmpty(), 'et garde le document');

		} finally {
			$property->setValue(NULL, $saved);
		}

	}

	/** La lecture déclarée par le décor (`ReadingFixtureTest::setUp()`), sans dépendre du package qui déclare celle de l'installation. */
	public function testAReaderDeclared(): void {

		$this->assertTrue(ReaderLib::exists());

		$tasks = $this->countTasks();

		$this->assertEquals(Reading::PROCESSING, $this->deposit()['status'], 'le document déposé attend sa lecture');
		$this->assertEquals($tasks + 1, $this->countTasks(), 'dans la file');

	}

	private function countTasks(): int {

		return \queue\Task::model()
			->whereReference(static::STRUCTURE)
			->whereAction(ReadLib::TREAT)
			->count();

	}

}
?>
