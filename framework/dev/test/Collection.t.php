<?php
namespace dev;

/**
 * Lancement : dev/test package=dev file=Collection
 */
class CollectionTest extends \Test {

	/**
	 * Une liste se lit à un élément de plus que sa limite, puis se coupe : le retour dit s'il en restait.
	 */
	public function testCutKeepsTheFirstElementsUnderTheirKeys(): void {

		$cUser = $this->users([12 => 'Alice', 7 => 'Bruno', 9 => 'Chloé', 3 => 'David']);

		$this->assertTrue($cUser->cut(2), 'la coupe ne dit pas qu\'elle a retiré des éléments');
		$this->assertEquals([12, 7], $cUser->getKeys(), 'la coupe ne garde pas les deux premiers sous leurs clés');
		$this->assertEquals(['Alice', 'Bruno'], $cUser->getColumn('name'), 'la coupe ne garde pas les deux premiers');

	}

	public function testCutAtTheNumberOfElementsKeepsThemAll(): void {

		$cUser = $this->users([12 => 'Alice', 7 => 'Bruno']);

		$this->assertFalse($cUser->cut(2), 'une liste pile à sa limite annonce une suite');
		$this->assertEquals([12, 7], $cUser->getKeys(), 'une liste pile à sa limite perd un élément');

	}

	/**
	 * Une collection de collections (`setDepth(2)`) porte la valeur sur ses éléments, pas sur ses groupes.
	 */
	public function testSetColumnReachesTheElementsOfEachGroup(): void {

		$ccUser = new \Collection([
			'first' => $this->users([12 => 'Alice', 7 => 'Bruno']),
			'second' => $this->users([9 => 'Chloé']),
		])->setDepth(2);

		$ccUser->setColumn('name', fn(\user\User $eUser) => $eUser['name'].' '.$eUser['id']);

		$this->assertEquals(['Alice 12', 'Bruno 7'], $ccUser['first']->getColumn('name'), 'le premier groupe n\'a pas reçu la valeur');
		$this->assertEquals(['Chloé 9'], $ccUser['second']->getColumn('name'), 'le second groupe n\'a pas reçu la valeur');

	}

	private function users(array $names): \Collection {

		$cUser = new \Collection();

		foreach($names as $id => $name) {
			$cUser[$id] = new \user\User(['id' => $id, 'name' => $name]);
		}

		return $cUser;

	}

}
?>
