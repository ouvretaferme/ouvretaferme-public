<?php
namespace dev;

/**
 * Un booléen envoyé à une route à la place d'un identifiant, que MySQL lit comme 1 ou 0.
 *
 * Son refus ne prouve quelque chose que si un élément de la structure porte ce numéro. Le cas le donne donc à un élément
 * de son décor, dans sa transaction : 1, ou 0 là où une autre structure de la base commune porte déjà le numéro 1.
 *
 * Un trait hors d'un `.t.php`, chargé par `require_once`, comme `base/structure/test/StructureConnectionFixture.php`.
 */
trait BooleanIdentifierFixture {

	/**
	 * Donne un numéro à un élément du décor, et aux lignes du décor qui le désignent.
	 *
	 * @param array<array{\ModuleModel, string}> $references
	 */
	protected function renumber(\ModuleModel $mElement, \Element $e, array $references = [], int $id = 1): void {

		$mTransaction = $this->getTransactionModel();

		// Hors transaction, le numéro resterait dans la base partagée
		if($mTransaction->inTransaction() === FALSE or $mTransaction->pdo()->inTransaction() === FALSE) {
			throw new \Exception('La transaction du cas est close avant renumber() : le cas s\'arrête.');
		}

		$previous = $e['id'];

		// Hors Lib : le produit ne change jamais un identifiant
		$mElement->whereId($previous)->update(['id' => $id]);

		foreach($references as [$mReference, $property]) {
			$mReference->where($property, $previous)->update([$property => $id]);
		}

		$e['id'] = $id;

	}

	/**
	 * Le corps est refusé sous chaque booléen sans rien écrire, puis passe sous le numéro que porte l'élément du décor.
	 *
	 * @param \Closure(): \ModuleModel $getWritten Les lignes que la route écrit
	 */
	protected function assertBooleanRefused(string $route, array $body, string $property, string $code, \Closure $getWritten, int $id = 1, int $status = 404): void {

		$count = $getWritten()->count();

		foreach([TRUE, FALSE] as $boolean) {

			$response = $this->callApi('POST', $route, body: [$property => $boolean] + $body);
			$label = 'POST '.$route.', '.$property.' à '.json_encode($boolean);

			$this->assertEquals($status, $response['status'], $label);
			$this->assertEquals([$code], array_column($response['body'], 'code'), $label);
			$this->assertEquals($count, $getWritten()->count(), $label.' : rien n\'est écrit');

		}

		$response = $this->callApi('POST', $route, body: [$property => $id] + $body);

		$this->assertEquals(201, $response['status'], 'POST '.$route.', '.$property.' à '.$id.' passe : '.json_encode($response['body']));
		$this->assertTrue($getWritten()->count() > $count, 'POST '.$route.', '.$property.' à '.$id.' écrit');

	}

}
?>
