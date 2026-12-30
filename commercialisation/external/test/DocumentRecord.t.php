<?php
namespace external;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La fiche d'un document à vérifier porte tout ce qui l'identifie, une seule fois, et son seul geste d'abandon : le
 * client, la date, ce que le document imprime de lui-même, et à défaut le jour de son dépôt. Chaque texte lu ou saisi y
 * est encodé.
 *
 * Lancement : dev/test package=external file=DocumentRecord
 */
class DocumentRecordTest extends ImportFixtureTest {

	use \structure\PageReplayFixture;

	const VIEW = '/@/vente-externe/{id}';

	public function setUp(): void {

		parent::setUp();

		$this->setClock(self::NOW);

	}

	private function readPage(Document $eDocument): \Dom\HTMLDocument {

		$thrown = $this->replayPage('external/document', self::VIEW, 'GET', $this->getAdmin(), [
			'structure' => (string)$this->eStructure['id'],
			'id' => (string)$eDocument['id'],
		]);

		if($thrown instanceof \ViewAction === FALSE) {
			throw new \Exception('la fiche : '.$this->describeThrown($thrown));
		}

		return \Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>'.$this->renderReplayed($thrown, 'external/document', self::VIEW).'</body>', LIBXML_NOERROR);

	}

	private function countText(\Dom\HTMLDocument $html, string $text): int {
		return substr_count(preg_replace('/\s+/u', ' ', $html->body->textContent), $text);
	}

	private function countAbandon(\Dom\HTMLDocument $html): int {
		return $html->querySelectorAll('[data-ajax$="/external/document:doAbandon"], [data-ajax*="/external/document:doAbandon?"]')->length;
	}

	public function testABalanceTicket(): void {

		$eCustomer = $this->getCustomer();

		// Un nom que `build()` laisserait passer : l'encodage est l'objet du cas
		\selling\Customer::model()->update($eCustomer, ['name' => 'Marché <i>du bourg</i>']);

		$html = $this->readPage($this->createDocument());

		$this->assertEquals(1, $this->countText($html, 'Marché <i>du bourg</i>'), 'le client, encodé, une seule fois');
		$this->assertEquals(1, $this->countText($html, 'rapport 20261003001'), 'le rapport de la balance');
		$this->assertEquals(1, $this->countText($html, '183 ventes'));
		$this->assertEquals(1, $this->countText($html, '03/10/2026'), 'la date de la vente');
		$this->assertEquals(0, $this->countText($html, 'Déposé le'), 'un document qu\'autre chose identifie ne dit pas son dépôt');
		$this->assertEquals(1, $this->countAbandon($html), 'un seul geste pour abandonner');

	}

	public function testADocumentThatNamesItself(): void {

		$html = $this->readPage($this->createTyped(Document::RECEIPT, 'T-<b>118</b>', '2026-10-02'));

		$this->assertEquals(1, $this->countText($html, 'N°T-<b>118</b>'), 'le numéro du ticket, encodé');
		$this->assertEquals(0, $this->countText($html, 'Déposé le'));

	}

	public function testADocumentThatNothingIdentifies(): void {

		$eDocument = $this->createDocument();

		// Un ticket de caisse sans numéro, que la lecture simulée d'une balance ne rend pas
		$eDocument['type'] = Document::RECEIPT;
		DocumentLib::update($eDocument, ['type']);

		$html = $this->readPage($eDocument);

		$this->assertEquals(1, $this->countText($html, 'Déposé le'), 'le jour du dépôt le désigne');
		$this->assertEquals(1, $this->countText($html, '05/10/2026'));

	}

}
?>
