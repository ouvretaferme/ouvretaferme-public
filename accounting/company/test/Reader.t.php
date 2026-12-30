<?php
namespace company;

/**
 * La façade du classement (`ReaderLib`) : ce que deviennent ses opérations et la file quand aucun classement
 * n'est déclaré.
 *
 * Lancement : dev/test package=company file=Reader
 */
class ReaderTest extends \account\AccountingTest {

	public function tearDown(): void {

		self::getReaderProperty()->setValue(NULL, NULL);

		parent::tearDown();

	}

	private function getReader(): array {
		return array_fill_keys(ReaderLib::OPERATIONS, fn() => NULL);
	}

	/**
	 * Sans classement déclaré, une lecture rend le vide, une écriture lève sous un code autre que 400, et
	 * aucune tâche ne naît : les articles restent en attente.
	 */
	public function testNoReaderDeclared(): void {

		self::getReaderProperty()->setValue(NULL, []);

		$this->assertFalse(ReaderLib::exists());

		try {
			ReaderLib::classify('premier', [], \Clock::timestamp() + 60);
			$this->assertTrue(FALSE, 'le classement lève');
		} catch(ReaderMissingException $exception) {
			$this->assertEquals(500, $exception->getCode(), 'une installation mal câblée, pas une donnée refusée');
		}

		$ranking = [
			['supplier' => 'premier', 'nature' => NatureLib::MOBILIER, 'confidence' => DictionaryItem::HIGH],
			['supplier' => 'second', 'nature' => NatureLib::QUINCAILLERIE, 'confidence' => DictionaryItem::HIGH],
		];

		$eDictionaryItem = new DictionaryItem([
			'ranking' => $ranking,
			'natureRemoved' => NULL,
		]);

		$this->assertEquals([], ReaderLib::getSuppliers(), 'aucun fournisseur');
		$this->assertEquals(['nature' => NULL, 'natures' => []], ReaderLib::arbitrate($eDictionaryItem), 'aucune nature des modèles');
		$this->assertFalse(ReaderLib::disagrees($ranking), 'aucun désaccord');
		$this->assertEquals('NULL', ReaderLib::arbitrateSql(), 'ni en SQL');

		$this->deleteTask();

		$eDictionaryItem = new DictionaryItem([
			'siren' => '9'.str_pad((string)random_int(0, 99999999), 8, '0', STR_PAD_LEFT),
			'direction' => DictionaryItem::IN,
			'itemKey' => 'article-'.random_int(0, 99999999),
			'itemName' => 'Article du décor',
			'sellerName' => 'Vendeur du décor',
			'status' => DictionaryItem::PENDING,
		]);

		// Sans build() : l'article naît de la réception d'une facture, que le test ne rejoue pas
		DictionaryItemLib::createIgnore($eDictionaryItem);

		DictionaryItemLib::push();

		$this->assertFalse($this->hasTask(), 'aucune tâche ne naît');
		$this->assertEquals(DictionaryItem::PENDING, DictionaryItem::model()->whereId($eDictionaryItem)->getValue('status'), 'l\'article attend');

		self::getReaderProperty()->setValue(NULL, $this->getReader());

		DictionaryItemLib::push();

		$this->assertTrue($this->hasTask(), 'contrôle du contrôle : avec un classement, la tâche naît');

	}

	/** Par le modèle : seule compte ici l'absence de la tâche du parc, que la transaction de la méthode rend telle quelle. */
	private function deleteTask(): void {

		\queue\Task::model()
			->whereReference(0)
			->whereAction(DictionaryItemLib::CLASSIFY)
			->whereElement(0)
			->delete();

	}

	private static function getReaderProperty(): \ReflectionProperty {
		return new \ReflectionProperty(ReaderLib::class, 'reader');
	}

	private function hasTask(): bool {

		return \queue\Task::model()
			->whereReference(0)
			->whereAction(DictionaryItemLib::CLASSIFY)
			->whereElement(0)
			->whereStatus(\queue\Task::PENDING)
			->exists();

	}

}
?>
