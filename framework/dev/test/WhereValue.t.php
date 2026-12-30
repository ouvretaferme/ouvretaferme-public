<?php
namespace dev;

/**
 * Une égalité ou un `IN` sur une propriété entière écarte une valeur que son type refuse
 * (`ModuleModel::acceptWhereValue()`).
 *
 * MySQL compare une chaîne à une colonne entière par son début numérique, donc sans cette garde
 * `whereId('12abc')` rend la ligne 12 : une API qui passe le corps de la requête à `whereId()`
 * répond sur une ressource que l'appelant n'a pas nommée. Un booléen vaut de même 1 ou 0, et
 * `whereId(TRUE)` rend la ligne 1.
 *
 * Le test ne fait que lire : `user`, par l'identifiant d'une ligne qu'il relève lui-même, et les
 * clients de l'API avec leurs droits, dont la ligne 1 est posée à l'installation.
 *
 * Lancement : dev/test package=dev file=WhereValue
 */
class WhereValueTest extends \Test {

	private function id(): int {

		$eUser = \user\User::model()
			->select(['id'])
			->sort(['id' => SORT_DESC])
			->get();

		$this->assertTrue($eUser->notEmpty(), "la base de dev porte au moins un utilisateur");

		return $eUser['id'];

	}

	private function find(mixed $value): bool {

		return new \user\UserModel()
			->select(['id'])
			->whereId($value)
			->get()
			->notEmpty();

	}

	public function testEqualAcceptsAnInteger() {

		$id = $this->id();

		$this->assertTrue($this->find($id), "un entier trouve sa ligne");
		$this->assertTrue($this->find((string)$id), "une chaîne de chiffres trouve sa ligne");
		$this->assertTrue($this->find(new \user\User(['id' => $id])), "un élément trouve sa ligne");

	}

	public function testEqualRefusesAMalformedValue() {

		$id = $this->id();

		$this->assertFalse($this->find($id.'abc'), "des lettres après l'identifiant ne trouvent rien");
		$this->assertFalse($this->find(' '.$id), "une espace devant l'identifiant ne trouve rien");
		$this->assertFalse($this->find($id.'e0'), "une notation scientifique ne trouve rien");
		$this->assertFalse($this->find($id."\n"), "un saut de ligne après l'identifiant ne trouve rien");
		$this->assertFalse($this->find([$id]), "un tableau ne trouve rien, et ne lève pas");

	}

	public function testInDropsMalformedValues() {

		$id = $this->id();

		$cUser = new \user\UserModel()
			->select(['id'])
			->whereId('IN', [$id, $id.'abc', ' '.$id])
			->getCollection();

		$this->assertTrue($cUser->count() === 1, "seule la valeur bien formée désigne une ligne");

		$cUser = new \user\UserModel()
			->select(['id'])
			->whereId('IN', [$id.'abc'])
			->getCollection();

		$this->assertTrue($cUser->empty(), "une liste sans valeur bien formée ne trouve rien");

	}

	public function testNotInWithoutWellFormedValueExcludesNothing() {

		$id = $this->id();

		$cUser = new \user\UserModel()
			->select(['id'])
			->whereId($id)
			->whereId('NOT IN', [''])
			->getCollection();

		$this->assertTrue($cUser->count() === 1, "une liste postée vide, explode(',', '') = [''], n'exclut aucune ligne");

		$cUser = new \user\UserModel()
			->select(['id'])
			->whereId($id)
			->whereId('NOT IN', [$id, $id.'abc'])
			->getCollection();

		$this->assertTrue($cUser->empty(), "la valeur bien formée exclut toujours sa ligne");

		$cUser = new \user\UserModel()
			->select(['id'])
			->whereId($id)
			->whereId('NOT IN', [])
			->getCollection();

		$this->assertTrue($cUser->empty(), "une liste vide dès l'appel écarte toutes les lignes, l'appelant la garde par if:");

	}

	/** L'élément 1 existe dans chaque table lue : sans lui, un booléen ne trouverait rien pour une autre raison. */
	private function requireFirst(): bool {

		return (
			$this->assertDecorPresent(new \api\ClientModel()->whereId(1)->exists(), 'le client 1 de l\'API') and
			$this->assertDecorPresent(new \api\ClientScopeModel()->whereClient(1)->whereScope(1)->exists(), 'le droit 1 donné au client 1')
		);

	}

	private function countClients(string $property, mixed ...$condition): int {

		return new \api\ClientModel()
			->where($property, ...$condition)
			->count();

	}

	private function countScopes(string $property, mixed ...$condition): int {

		return new \api\ClientScopeModel()
			->where($property, ...$condition)
			->count();

	}

	/** Les droits joints à leur client : `scope` n'est une colonne que de la table jointe, `id` est de l'une et de l'autre. */
	private function countJoined(string $property, mixed ...$condition): int {

		return new \api\ClientModel()
			->join(new \api\ClientScopeModel(), 'm1.id = m2.client')
			->where($property, ...$condition)
			->count();

	}

	public function testEqualRefusesABooleanAsAnIdentifier() {

		if($this->requireFirst() === FALSE) {
			return;
		}

		$this->assertEquals(1, $this->countClients('id', 1), 'le numéro 1 trouve sa ligne');
		$this->assertTrue($this->countScopes('client', 1) > 0, 'le numéro 1 trouve les lignes de son élément');

		foreach([TRUE, FALSE] as $boolean) {

			$this->assertEquals(0, $this->countClients('id', $boolean), 'serial, '.json_encode($boolean));
			$this->assertEquals(0, $this->countScopes('client', $boolean), 'élément, '.json_encode($boolean));

		}

	}

	public function testInDropsABoolean() {

		if($this->requireFirst() === FALSE) {
			return;
		}

		foreach([TRUE, FALSE] as $boolean) {

			$this->assertEquals(0, $this->countClients('id', 'IN', [$boolean]), 'serial, '.json_encode($boolean));
			$this->assertEquals(0, $this->countScopes('client', 'IN', [$boolean]), 'élément, '.json_encode($boolean));
			$this->assertEquals(1, $this->countClients('id', 'IN', [1, $boolean]), 'le numéro de la même liste reste, '.json_encode($boolean));

		}

	}

	/** `FALSE` ne se voit que là : une borne à 0 retient toutes les lignes, alors qu'aucune ne porte l'identifiant 0. */
	public function testBetweenRefusesABooleanBound() {

		if($this->requireFirst() === FALSE) {
			return;
		}

		$count = new \api\ClientModel()->all()->count();

		$this->assertEquals(1, $this->countClients('id', 'BETWEEN', [1, 1]), 'deux bornes en nombres retiennent la ligne 1');

		foreach([TRUE, FALSE] as $boolean) {

			$this->assertEquals(0, $this->countClients('id', 'BETWEEN', [$boolean, 1]), 'serial, '.json_encode($boolean));
			$this->assertEquals(0, $this->countScopes('client', 'BETWEEN', [$boolean, 1]), 'élément, '.json_encode($boolean));
			$this->assertEquals($count, $this->countClients('id', 'NOT BETWEEN', [$boolean, 1]), 'le contraire n\'écarte rien, '.json_encode($boolean));

		}

	}

	public function testNotInWithABooleanExcludesNothing() {

		if($this->requireFirst() === FALSE) {
			return;
		}

		$count = new \api\ClientModel()->all()->count();

		$this->assertEquals($count, $this->countClients('id', 'NOT IN', [TRUE]), 'un booléen seul n\'écarte pas la ligne 1');
		$this->assertEquals($count, $this->countClients('id', 'NOT IN', [FALSE]), 'FALSE seul n\'écarte rien');
		$this->assertEquals($count - 1, $this->countClients('id', 'NOT IN', [1, TRUE]), 'le numéro de la même liste écarte toujours sa ligne');

	}

	/** Une colonne de la table jointe se juge sur son propre type, qu'elle porte ou non un nom de la table principale. */
	public function testJoinedElementRefusesWhatItsTypeRefuses() {

		if($this->requireFirst() === FALSE) {
			return;
		}

		foreach(['m1.id', 'm2.id', 'm2.scope'] as $property) {

			$this->assertTrue($this->countJoined($property, 1) > 0, $property.', le numéro 1 trouve');

			foreach([TRUE, FALSE, '1abc'] as $value) {

				$this->assertEquals(0, $this->countJoined($property, $value), $property.' = '.json_encode($value));
				$this->assertEquals(0, $this->countJoined($property, 'IN', [$value]), $property.' IN '.json_encode($value));
				$this->assertEquals(0, $this->countJoined($property, 'BETWEEN', [$value, 1]), $property.' BETWEEN '.json_encode($value));

			}

		}

	}

	/** La condition s'écrit avant la jointure qu'elle nomme, et la requête la trouve quand même. */
	public function testConditionBeforeItsJoin() {

		if($this->requireFirst() === FALSE) {
			return;
		}

		$count = new \api\ClientModel()
			->join(new \api\ClientScopeModel(), 'm1.id = m2.client')
			->where('m3.name', '!=', '')
			->where('m3.id', 1)
			->join(new \api\ScopeModel(), 'm2.scope = m3.id')
			->count();

		$this->assertEquals($this->countJoined('m2.scope', 1), $count);

	}

	/** Une colonne `int` compare un booléen comme un nombre : `seniority` naît à 1, `seen` à 0. */
	public function testIntegerColumnStillComparesABoolean() {

		$count = fn(string $property, mixed ...$condition): int => new \user\UserModel()->where($property, ...$condition)->count();

		foreach(['seniority' => [1, TRUE], 'seen' => [0, FALSE]] as $property => [$number, $boolean]) {

			$expected = $count($property, $number);

			if($this->assertDecorPresent($expected > 0, 'un utilisateur dont `'.$property.'` vaut '.$number) === FALSE) {
				continue;
			}

			$this->assertEquals($expected, $count($property, $boolean), $property.' =');
			$this->assertEquals($expected, $count($property, 'IN', [$boolean]), $property.' IN');
			$this->assertEquals($expected, $count($property, 'BETWEEN', [$boolean, $boolean]), $property.' BETWEEN');

		}

	}

	public function testStringPropertyIsUntouched() {

		$this->assertTrue(
			\user\User::model()->whereEmail('12abc')->count() === \user\User::model()->where(new \Sql('email = "12abc"'))->count(),
			"une propriété de texte compare la chaîne telle quelle"
		);

	}

}

?>
