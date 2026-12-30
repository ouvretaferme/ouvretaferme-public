<?php
namespace journal;

/**
 * La pièce de la contrepartie de banque, quand une opération bancaire règle plusieurs pièces : la liste des pièces
 * distinctes, bornée par la colonne. Sans borne, une vingtaine de factures réglées par un même virement faisait
 * refuser la contrepartie, donc toute la saisie, alors que chaque pièce était valide.
 *
 * Aucun de ces tests ne touche la base.
 *
 * Lancement : dev/test package=journal file=BankDocument
 */
class BankDocumentTest extends \Test {

	public function testDocumentsAreListedOnce(): void {

		$this->assertEquals('FA-001', OperationLib::getBankDocument(['FA-001', 'FA-001']), 'une seule pièce, telle quelle');
		$this->assertEquals('FA-001, FA-002', OperationLib::getBankDocument(['FA-001', 'FA-002', 'FA-001']), 'les pièces distinctes, dans l\'ordre des lignes');
		$this->assertEquals('FA-002', OperationLib::getBankDocument([NULL, 'FA-002', '']), 'une ligne sans pièce n\'en donne aucune');
		$this->assertEquals(NULL, OperationLib::getBankDocument([NULL]), 'aucune pièce, aucune pièce');

	}

	public function testManyDocumentsStayWithinTheColumn(): void {

		[, $max] = Operation::model()->getPropertyRange('document');

		$documents = array_map(fn(int $number) => 'FACT-'.str_pad((string)$number, 6, '0', STR_PAD_LEFT), range(1, 40));

		$document = OperationLib::getBankDocument($documents);

		$this->assertTrue(mb_strlen($document) <= $max, 'la liste tient dans la colonne');
		$this->assertTrue(str_starts_with($document, 'FACT-000001, FACT-000002'), 'elle commence par les premières pièces');

		$fw = new \FailWatch();
		new Operation()->build(['document'], ['document' => $document]);

		$this->assertTrue($fw->ok(), 'et build() l\'accepte');

	}

}
?>
