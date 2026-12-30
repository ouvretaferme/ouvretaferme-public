<?php
namespace external;

/**
 * La façade de la lecture des documents de vente (`ReaderLib`) : ce que devient un document déposé quand aucune
 * lecture n'est déclarée.
 *
 * Lancement : dev/test package=external file=Reader
 */
class ReaderTest extends ImportFixtureTest {

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

	}

	/**
	 * Sans lecture déclarée, les deux gestes lèvent sous un code autre que 400, et une photo déposée passe
	 * en lecture interrompue sans lever : la file ne la rejoue pas. Le Factur-X d'un PDF se cherche encore.
	 */
	public function testNoReaderDeclared(): void {

		new \ReflectionProperty(ReaderLib::class, 'reader')->setValue(NULL, []);

		$this->assertFalse(ReaderLib::exists());

		$cFile = new \Collection([FileLib::build(base64_decode(self::PNG), 0)]);

		$operations = [
			'read' => fn() => ReaderLib::read($this->eStructure, $cFile, '2026-10-05', FALSE, fn() => [], fn() => NULL, \Clock::timestamp() + 60),
			'readWhole' => fn() => ReaderLib::readWhole($this->eStructure, $cFile, '2026-10-05', FALSE, fn() => [], fn() => NULL, \Clock::timestamp() + 60),
		];

		foreach($operations as $operation => $call) {

			try {
				$call();
				$this->assertTrue(FALSE, $operation.' lève');
			} catch(ReaderMissingException $exception) {
				$this->assertEquals(500, $exception->getCode(), $operation.' : une installation mal câblée, pas une donnée refusée');
			}

		}

		$eDocument = $this->deposit(FileLib::build(base64_decode(self::PNG), 0));

		$this->assertEquals(Document::FAILED, $eDocument['status'], 'la photo passe en lecture interrompue');
		$this->assertTrue(LineLib::getByDocument($eDocument)->empty());

		$calls = 0;

		$eDocument = $this->deposit(FileLib::build(self::PDF, 0), function() use(&$calls) {
			$calls++;
			return NULL;
		});

		$this->assertEquals(1, $calls, 'le Factur-X du PDF se cherche');
		$this->assertEquals(Document::FAILED, $eDocument['status'], 'le PDF sans Factur-X passe en lecture interrompue');

	}

	/** Sans lecture déclarée, une feuille AmapJ se relève encore : elle ne part à aucune lecture. */
	public function testNoReaderDeclaredReadsASheet(): void {

		new \ReflectionProperty(ReaderLib::class, 'reader')->setValue(NULL, []);

		$eDocument = $this->deposit(FileLib::build(\util\XlsBookTest::getBook([
			0 => [0 => 'AMAP du banc '.uniqid().' - Feuille de distribution producteur du 15 octobre 2026'],
			1 => [0 => 'Contrat légumes'],
			2 => [0 => 'Producteur'],
			3 => [0 => 'Extrait le 10/10/2026 02:47:43'],
			5 => [0 => 'Nom', 1 => 'Prénom', 2 => 'Montant total', 3 => '15/10/2026'],
			6 => [3 => 'Panier à 20 €'],
			7 => [3 => 20.0],
			8 => [3 => 'Panier de légumes'],
			9 => [0 => 'Cumul', 2 => 20.0, 3 => 1.0],
			11 => [0 => 'Martin '.uniqid(), 1 => 'Jeanne', 2 => 20.0, 3 => 1.0],
		]), 0));

		$this->assertEquals(Document::READ, $eDocument['status']);
		$this->assertEquals(1, LineLib::getByDocument($eDocument)->count(), 'le panier de l\'adhérent');

	}

	/** La lecture déclarée par le décor (`ImportFixtureTest::setUp()`), sans dépendre du package qui déclare celle de l'installation. */
	public function testAReaderDeclared(): void {

		$this->assertTrue(ReaderLib::exists());

		$eDocument = new Document(['customer' => $this->getCustomer()]);

		DocumentLib::create($eDocument, new \Collection([FileLib::build(base64_decode(self::PNG), 0)]));

		$this->read($eDocument, fn() => NULL);

		$this->assertEquals(Document::UNREADABLE, $this->getDocument($eDocument)['status'], 'la lecture déclarée lit la photo');

	}

	private function deposit(File $eFile, ?\Closure $facturx = NULL): Document {

		$eDocument = new Document(['customer' => $this->getCustomer()]);

		DocumentLib::create($eDocument, new \Collection([$eFile]));

		ReadLib::treatByTask(new \queue\Task([
			'reference' => $this->eStructure['id'],
			'element' => $eDocument['id'],
			'tries' => 0,
		]), $facturx ?? fn() => NULL);

		return $this->getDocument($eDocument);

	}

}
?>
