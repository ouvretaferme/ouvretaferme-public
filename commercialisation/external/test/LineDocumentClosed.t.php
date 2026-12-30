<?php
namespace external;

/**
 * Une ligne ne s'écrit plus sur un document fermé depuis que la page l'a jugé à importer.
 *
 * La page juge le document à importer avant la transaction (`Line::acceptUpdateLines()`), et un import ou un abandon
 * peut le fermer avant que l'écriture prenne son verrou (`LineLib::lockDocument()`). Chaque cas lit la ligne, ferme
 * le document comme le ferait un autre onglet, puis appelle l'écriture avec la ligne lue avant : le statut relu sous
 * verrou la refuse, et la ligne reste telle quelle.
 *
 * Lancement : dev/test package=external file=LineDocumentClosed
 */
class LineDocumentClosedTest extends ImportFixtureTest {

	private function getLine(Document $eDocument, string $label): Line {
		return LineLib::getByDocument($eDocument)->find(fn(Line $eLine) => $eLine['label'] === $label, limit: 1);
	}

	// Ce que fait l'import ou l'abandon d'un autre onglet, sans passer par eux : seul le statut compte ici
	private function close(Document $eDocument, string $status): void {
		Document::model()->update($eDocument, ['status' => $status]);
	}

	public function testDeleteRefusedOnImported(): void {

		$this->setClock(self::NOW);

		$eDocument = $this->createDocument();
		$count = LineLib::getByDocument($eDocument)->count();

		$eLine = $this->getLine($eDocument, 'Fenouil');
		$this->assertTrue($eLine->acceptDelete(), 'la page juge la ligne supprimable');

		$this->close($eDocument, Document::IMPORTED);

		$fw = new \FailWatch();

		LineLib::delete($eLine);

		$this->assertTrue($fw->has('Document::status'), 'la suppression est refusée');
		$this->assertEquals($count, LineLib::getByDocument($eDocument)->count(), 'la ligne reste');

	}

	public function testCreateRefusedOnAbandoned(): void {

		$this->setClock(self::NOW);

		$eDocument = $this->createDocument();
		$count = LineLib::getByDocument($eDocument)->count();

		$this->close($eDocument, Document::ABANDONED);

		$fw = new \FailWatch();

		// Sans `build()` : c'est le verrou de l'écriture qu'on éprouve, la page en a jugé la forme
		LineLib::create(new Line([
			'document' => $eDocument,
			'label' => 'Persil',
			'quantity' => 1.0,
			'amountIncludingVat' => 1.00,
			'vatAmount' => 0.05,
		]));

		$this->assertTrue($fw->has('Document::status'), 'l\'ajout est refusé');
		$this->assertEquals($count, LineLib::getByDocument($eDocument)->count(), 'aucune ligne ajoutée');

	}

	public function testUpdateRefusedOnImported(): void {

		$this->setClock(self::NOW);

		$eDocument = $this->createDocument();

		$eLine = $this->getLine($eDocument, 'Fenouil');
		$amount = $eLine['amountIncludingVat'];

		$this->close($eDocument, Document::IMPORTED);

		$fw = new \FailWatch();

		$eLine['amountIncludingVat'] = $amount + 1.00;

		LineLib::update($eLine, LineLib::getPropertiesUpdate());

		$this->assertTrue($fw->has('Document::status'), 'la correction est refusée');
		$this->assertEquals($amount, $this->getLine($eDocument, 'Fenouil')['amountIncludingVat'], 'le montant reste celui lu');

	}

	public function testUpdateSaleRefusedOnImported(): void {

		$this->setClock(self::NOW);

		$eDocument = $this->createDocument();

		$eLine = $this->getLine($eDocument, 'Fenouil');
		$unitPrice = $eLine['unitPrice'];

		$this->close($eDocument, Document::IMPORTED);

		$eLine['unitPrice'] = 9.99;

		$thrown = NULL;

		try {
			LineLib::updateSale($eLine, new \product\Product());
		} catch(\FailAction $exception) {
			$thrown = $exception;
		}

		$this->assertTrue($thrown !== NULL and $thrown->getFailWatch()->has('Document::status'), 'la saisie du prix est refusée');

		$this->assertEquals($unitPrice, $this->getLine($eDocument, 'Fenouil')['unitPrice'], 'le prix reste celui lu');

	}

	/** « Sans produit » sur une ligne d'un document importé entre la lecture de la page et l'écriture (`doAssociate`). */
	public function testAssociateRefusedOnImported(): void {

		$this->setClock(self::NOW);

		$eDocument = $this->createDocument();

		$eLine = $this->getLine($eDocument, 'Fenouil');
		$this->assertTrue($eLine->acceptUpdate(), 'la page juge la ligne à associer');
		$free = $eLine['free'];

		$this->close($eDocument, Document::IMPORTED);

		$fw = new \FailWatch();

		LineLib::associate($eLine, $free ? 'product' : 'free');

		$this->assertTrue($fw->has('Document::status'), 'l\'association est refusée');
		$this->assertEquals($free, $this->getLine($eDocument, 'Fenouil')['free'], 'la ligne garde son association');

	}

	/**
	 * La TVA d'une ligne d'un document abandonné entre la lecture de la page et l'écriture (`doUpdateVat`). Le verrou
	 * ne lit que le statut du document : une ligne d'un ticket suffit à l'éprouver, la page ayant jugé la feuille.
	 */
	public function testUpdateVatRefusedOnAbandoned(): void {

		$this->setClock(self::NOW);

		$eDocument = $this->createDocument();

		$eLine = $this->getLine($eDocument, 'Fenouil');
		$vatAmount = $eLine['vatAmount'];

		$this->close($eDocument, Document::ABANDONED);

		$fw = new \FailWatch();

		$eLine['vatAmount'] = round(($vatAmount ?? 0.0) + 1.00, 2);

		LineLib::updateVat($eLine);

		$this->assertTrue($fw->has('Document::status'), 'la TVA est refusée');
		$this->assertEquals($vatAmount, $this->getLine($eDocument, 'Fenouil')['vatAmount'], 'la TVA reste celle lue');

	}

}
?>
