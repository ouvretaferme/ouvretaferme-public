<?php
namespace dev;

/**
 * Ce que JsonTemplate::pushCollection() (framework/core/Template.php) rend : un objet JSON indexé comme la
 * collection, vide compris, et seulement les propriétés demandées
 *
 * Lancement : dev/test package=dev file=JsonTemplate
 */
class JsonTemplateTest extends \Test {

	public function testCollectionIsPushedAsObject(): void {

		$cUser = new \Collection([
			12 => new \user\User(['id' => 12, 'firstName' => 'Zoé', 'lastName' => 'Zz', 'email' => 'zz@example.org']),
			15 => new \user\User(['id' => 15, 'firstName' => 'Yann', 'lastName' => 'Zz', 'email' => 'yy@example.org']),
		]);

		$t = new \JsonTemplate();
		$t->pushCollection('c', $cUser, ['id', 'firstName']);

		$this->assertEquals('{"c":{"12":{"id":12,"firstName":"Zoé"},"15":{"id":15,"firstName":"Yann"}}}', json_encode($t->export(), JSON_UNESCAPED_UNICODE), 'l\'adresse ne sort pas');

		$t = new \JsonTemplate();
		$t->pushCollection('c', new \Collection(), ['id']);

		$this->assertEquals('{"c":{}}', json_encode($t->export()), 'une collection vide reste un objet');

	}

}
?>
