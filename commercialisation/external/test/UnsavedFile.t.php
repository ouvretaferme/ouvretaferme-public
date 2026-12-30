<?php
namespace external;

/**
 * Un dépôt de vente qui échoue ne laisse aucun fichier sur le disque. `FileLib::create()` envoie chaque photo avant sa
 * ligne `externalFile`, et l'annulation retire les lignes, celles de `media` comprises, sans toucher au disque :
 * `DocumentLib::create()` retire donc les fichiers après elle, par `FileLib::deleteUnsaved()`. Aucun ménage ne les
 * rattraperait, `FileLib::cleanMedia()` ne voyant que les lignes `media`.
 *
 * Lancement : dev/test package=external file=UnsavedFile
 */
class UnsavedFileTest extends ImportFixtureTest {

	public function setUp(): void {

		\proof\StoredFileTest::record();

		parent::setUp();

	}

	public function tearDown(): void {

		parent::tearDown();

		\proof\StoredFileTest::clear();

	}

	public function testADepositLeavesItsFiles(): void {

		$this->createDocument(files: 2);

		$this->assertEquals(2, count(\proof\StoredFileTest::getLeft()), 'un dépôt qui aboutit pose ses deux photos sur le disque');

	}

	public function testAFailedDepositLeavesNoFile(): void {

		$eFile = FileLib::build(base64_decode(self::PNG), 0);

		$eFileFailing = new class($eFile->getArrayCopy()) extends File {

			public function offsetSet(mixed $key, mixed $value): void {

				// L'insertion de la ligne pose son id : lever ici, c'est échouer après l'envoi du fichier
				if($key === 'id') {
					throw new \Exception('insertion refusée');
				}

				File::offsetSet($key, $value);

			}

		};

		// La troisième photo n'est jamais envoyée : la deuxième lève avant elle
		$cFile = new \Collection([$eFile, $eFileFailing, FileLib::build(base64_decode(self::PNG), 2)]);

		$message = '';

		try {
			DocumentLib::create(new Document(['customer' => $this->getCustomer()]), $cFile);
		} catch(\Exception $exception) {
			$message = $exception->getMessage();
		}

		$this->assertEquals('insertion refusée', $message, 'l\'erreur d\'origine remonte à qui dépose');
		$this->assertTrue($eFile->offsetExists('hash') and $eFileFailing->offsetExists('hash'), 'les deux premières photos étaient envoyées');
		$this->assertEquals([], \proof\StoredFileTest::getLeft(), 'aucune ne reste sur le disque');
		$this->assertFalse(Document::model()->inTransaction(), 'aucune transaction ne reste ouverte');

	}

}
