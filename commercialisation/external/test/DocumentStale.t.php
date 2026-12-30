<?php
namespace external;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Un geste fait depuis la page d'un document restée ouverte, alors qu'il a été importé ou abandonné dans un autre
 * onglet : chaque geste rend l'alerte du document qui n'est plus à importer, et rien ne s'écrit. Les gestes sur une
 * ligne ne se jouent que sur un document importé, l'abandon effaçant les lignes.
 *
 * Lancement : dev/test package=external file=DocumentStale
 */
class DocumentStaleTest extends ImportFixtureTest {

	use \structure\PageReplayFixture;

	const DOCUMENT = [
		['import', 'GET'],
		['doImport', 'POST'],
		['importSheet', 'GET'],
		['doImportSheet', 'POST'],
		['doUpdateSheet', 'POST'],
		['doUpdateCustomer', 'POST'],
		['doUpdateDate', 'POST'],
		['doUpdatePricing', 'POST'],
		['doAbandon', 'POST'],
	];

	const LINE = [
		['update', 'GET'],
		['doUpdate', 'POST'],
		['updateVat', 'GET'],
		['doUpdateVat', 'POST'],
		['doDelete', 'POST'],
		['doAssociate', 'POST'],
		['doUpdatePrice', 'POST'],
		['doUpdateQuantity', 'POST'],
		['query', 'POST'],
		['createProduct', 'GET'],
		['doCreateProduct', 'POST'],
	];

	private function replay(string $request, string $name, string $method, \Element $e, array $input = []): \Throwable {

		return $this->replayPage($request, $name, $method, $this->getAdmin(), $input + [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$e['id'],
		]);

	}

	private function getLines(Document $eDocument): array {
		return LineLib::getByDocument($eDocument)->makeArray(fn(Line $eLine) => [$eLine['label'], $eLine['free'], $eLine['product']->empty() ? NULL : $eLine['product']['id']]);
	}

	private function getState(Document $eDocument): array {

		$eDocumentRead = $this->getDocument($eDocument);

		return [
			$eDocumentRead['status'],
			$eDocumentRead['date'],
			$eDocumentRead['customer']['id'],
			$this->getLines($eDocument),
			\selling\Sale::model()->whereStructure($this->eStructure)->count(),
			\product\Product::model()->whereStructure($this->eStructure)->count(),
		];

	}

	private function assertStale(\Closure $close, array $gesturesLine): void {

		$this->setClock(self::NOW);

		$eDocument = $this->createDocument();
		$eLine = LineLib::getByDocument($eDocument)->first();

		// Le même envoi passe tant que le document est à importer
		$thrown = $this->replay('external/document', 'doUpdateDate', 'POST', $eDocument, ['date' => '2026-10-01']);
		$this->assertEquals([\ReloadAction::class, '2026-10-01'], [get_class($thrown), $this->getDocument($eDocument)['date']], 'à importer, sa date se corrige : '.$this->describeThrown($thrown));

		$thrown = $this->replay('external/line', 'update', 'GET', $eLine);
		$this->assertEquals(\ViewAction::class, get_class($thrown), 'à importer, une ligne s\'ouvre : '.$this->describeThrown($thrown));

		$thrown = $this->replay('external/document', 'create', 'GET', new Document(['id' => NULL]), ['replace' => (string)$eDocument['id']]);
		$this->assertEquals(\ViewAction::class, get_class($thrown), 'à importer, il se dépose de nouveau : '.$this->describeThrown($thrown));

		$close($eDocument);

		$state = $this->getState($eDocument);

		$gestures = [
			...array_map(fn(array $gesture) => ['external/document', $eDocument, ...$gesture], self::DOCUMENT),
			...array_map(fn(array $gesture) => ['external/line', $eLine, ...$gesture], $gesturesLine),
		];

		$status = $state[0];

		$this->assertEquals(count(self::DOCUMENT) + count($gesturesLine), count($gestures));

		foreach($gestures as [$request, $e, $name, $method]) {

			$thrown = $this->replay($request, $name, $method, $e, ['date' => '2026-10-02', 'free' => '1', 'query' => 'Aneth', 'profile' => \product\Product::OTHER]);

			$this->assertEquals(['Document::status'], ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : $this->describeThrown($thrown), $request.':'.$name.' sur un document '.$status);
			$this->assertEquals($state, $this->getState($eDocument), $request.':'.$name.' n\'écrit rien');

		}

		// « Ajouter une photo » dépose le document de nouveau, à la place de celui de la page
		$thrown = $this->replay('external/document', 'create', 'GET', new Document(['id' => NULL]), ['replace' => (string)$eDocument['id']]);
		$this->assertEquals(['Document::status'], ($thrown instanceof \FailAction) ? array_column($thrown->getFailWatch()->get(), 1) : $this->describeThrown($thrown), 'un document '.$status.' ne se dépose plus de nouveau');

	}

	// Le statut seul, comme dans `LineDocumentClosedTest` : l'import garde les lignes du document
	public function testImportedMeanwhile(): void {
		$this->assertStale(fn(Document $eDocument) => Document::model()->update($eDocument, ['status' => Document::IMPORTED]), self::LINE);
	}

	public function testAbandonedMeanwhile(): void {
		$this->assertStale(fn(Document $eDocument) => DocumentLib::abandon($eDocument), []);
	}

}
?>
