<?php
namespace series;

/**
 * La quantité récoltée d'une intervention (`harvestMore`, `harvestDay`) se lit d'une chaîne ou d'un nombre : une liste,
 * postée par un envoi forgé, se refuse au lieu de lever sur le paramètre typé du cast.
 *
 * Lancement : dev/test package=series file=TaskHarvestNotString
 */
class TaskHarvestNotStringTest extends \Test {

	public function testListIsRefused(): void {

		foreach(['harvestMore', 'harvestDay'] as $property) {

			$fw = new \FailWatch();

			try {
				new Task()->build([$property], [$property => ['12']]);
			} catch(\TypeError $e) {
				$this->assertFail($property.' en liste lève une erreur de type : '.$e->getMessage());
				continue;
			}

			$this->assertFalse($fw->ok(), $property.' en liste se refuse');

		}

	}

}
?>
