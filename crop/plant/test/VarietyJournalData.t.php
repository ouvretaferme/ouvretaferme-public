<?php
namespace plant;

/**
 * Les lignes du journal des variétés (`varietyJournalData.php`), telles qu'elles partent en production :
 *
 * - un nom saisi mène à une seule variété, sinon la dernière ligne l'emporte sans que rien le dise, ou la clé devient muette ;
 * - un nom détaché d'une variété ne lui est pas rendu par une autre ligne : la structure qui le saisit serait de nouveau
 *   rattachée à la variété qu'on vient de lui retirer.
 *
 * Seul le fichier est lu. Qu'une variété soit la bonne ne se juge pas ici : la source de chaque séparation le dit.
 *
 * Lancement : dev/test package=plant file=VarietyJournalData
 */
class VarietyJournalDataTest extends \Test {

	/** Les noms que le journal pose, moins ceux qu'une ligne suivante retire : `[espèce, variété, nom]`. */
	private function getNames(): array {

		$names = [];

		foreach(VarietyJournalLib::get() as [$operation, $plantFqn, $varietyFqn, $name]) {

			$key = $plantFqn.' '.$varietyFqn.' '.VarietyLib::getNameKey($name);

			if($operation === VarietyJournalLib::GRAPHIE) {
				$names[$key] = [$plantFqn, $varietyFqn, $name];
			} else if($operation === VarietyJournalLib::RETRAIT) {
				unset($names[$key]);
			}

		}

		$this->assertTrue(count($names) > 500, 'témoin : le journal pose des noms');

		return $names;

	}

	public function testANameLeadsToOneVariety(): void {

		$varieties = [];

		foreach($this->getNames() as [$plantFqn, $varietyFqn, $name]) {
			$varieties[$plantFqn.', '.\reference\PlantVarietyNameLib::getSearchKey($name)][$varietyFqn] = TRUE;
		}

		$this->assertEquals([], array_map(array_keys(...), array_filter($varieties, fn(array $fqns) => count($fqns) > 1)));

	}

	public function testADetachedNameIsNotGivenBack(): void {

		$names = [];

		foreach($this->getNames() as [$plantFqn, $varietyFqn, $name]) {
			$names[$plantFqn.' '.$varietyFqn.' '.\reference\PlantVarietyNameLib::getSearchKey($name)] = TRUE;
		}

		$detached = array_filter(VarietyJournalLib::get(), fn(array $entry) => $entry[0] === VarietyJournalLib::DETACHEMENT);
		$givenBack = [];

		foreach($detached as [, $plantFqn, $varietyFqn, $name]) {

			if(isset($names[$plantFqn.' '.$varietyFqn.' '.\reference\PlantVarietyNameLib::getSearchKey($name)])) {
				$givenBack[] = $varietyFqn.', '.$name;
			}

		}

		$this->assertTrue($detached !== [], 'témoin : le journal détache des noms');
		$this->assertEquals([], $givenBack);

	}

}
?>
