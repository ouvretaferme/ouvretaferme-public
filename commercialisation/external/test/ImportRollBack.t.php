<?php
namespace external;

/**
 * Un import refusé après sa première écriture (R-32). Une vente ne passe en livrée que si sa structure
 * a ses informations légales (`SaleLib::updatePreparationStatusCollection()`) : sans elles, le refus ne
 * tombe qu'une fois la vente, ses articles et ses règlements écrits.
 *
 * L'import annule alors par `rollBack()`. Le cas vérifie le code du refus, que plus aucune transaction n'est ouverte,
 * qu'aucune vente ne porte le client du décor, et que le ticket, rangé dans la base de la structure, est resté tel
 * qu'avant l'import.
 *
 * Lancement : dev/test package=external file=ImportRollBack
 */
class ImportRollBackTest extends ImportFixtureTest {

	public function testRefusedAfterWriting(): void {

		$this->setClock(self::NOW);

		$eDocument = $this->createDocument([
			['14', 'Carotte Conservation', 29.705, 'kg', 104.03, 5.44, [1]],
		], ['total' => 104.03, 'tva' => 5.44, 'especes' => 104.03] + self::HEADER, files: 1);

		$this->assertTrue(DocumentLib::getControl($eDocument, LineLib::getByDocument($eDocument), $this->eStructure)['ready'], 'le ticket passe le contrôle par ses totaux');

		$eCustomer = $this->getCustomer();

		// La vente relit sa structure en base, la structure connectée garde la sienne en mémoire : seule la
		// livraison voit la ville effacée
		\structure\StructureLib::update(new \structure\Structure([
			'id' => $this->eStructure['id'],
			'legalCity' => NULL,
		]), ['legalCity']);

		$initial = $this->getImportState($eDocument);
		$this->assertEquals([Document::READ, TRUE], $initial, 'le ticket attend son import');

		$fw = new \FailWatch();

		try {

			ImportLib::import($eDocument, ['deliveredAt' => '2026-10-03'] + $this->getPaymentsInput([\payment\MethodLib::CASH => 104.03]));

			$this->assertFail('une vente a été livrée par une structure sans informations légales');

		} catch(\FailAction $action) {
			// Le nom du refus n'a pas d'accesseur : une `FailAction` levée sans `FailWatch` ne se lit qu'à l'exécution
			$this->assertEquals('structure\Structure::notLegal', new \ReflectionProperty($action, 'fail')->getValue($action), 'refus inattendu');
		}

		$this->assertTrue($fw->ok(), (string)$fw);
		$this->assertFalse(\selling\Sale::model()->inTransaction(), 'le refus n\'a pas défait l\'écriture');
		$this->assertEquals(0, \selling\Sale::model()->whereCustomer($eCustomer)->count(), 'la vente de l\'import refusé reste en base');

		// Le ticket vit dans la base de la structure, la vente dans la base commune : une seule transaction
		// les couvre, le serveur étant le même.
		$this->assertEquals($initial, $this->getImportState($eDocument), 'le refus n\'a pas défait l\'écriture du ticket dans la base de structure');

	}

	/** Ce que l'import écrit sur le ticket : son statut, et sa vente, absente jusque-là. */
	private function getImportState(Document $eDocument): array {

		$eDocumentSaved = Document::model()
			->select('status', 'sale')
			->whereId($eDocument['id'])
			->get();

		return [$eDocumentSaved['status'], $eDocumentSaved['sale']->empty()];

	}

}
?>
