<?php
namespace amap;

/**
 * L'AMAP déclarée aux leçons des tutoriels (`StructureObserverLib::getFeatures()`), sous le drapeau
 * (`AmapSetting::getStructures()`) : lancée pour toutes les structures, pas encore sur le bac à sable pour aucune.
 * Le dev la lance, les autres environnements se lisent donc en les passant.
 *
 * Lancement : dev/test package=amap file=FeatureDeclaration
 */
class FeatureDeclarationTest extends \Test {

	const KEY = 'amap-amap';

	public function testDeclaration(): void {

		$this->assertTrue(in_array(self::KEY, \structure\FeatureLib::getKeys(), TRUE), 'la clé est déclarée');

		$cStructure = new \Collection([new \structure\Structure(['id' => \structure\FixtureLib::F2])]);

		foreach([ENV_DEV, ENV_PROD, ENV_DEMO, ENV_YESTERDAY] as $environment) {
			foreach([$cStructure, new \Collection()] as $c) {
				$this->assertEquals(\structure\FeatureLib::LAUNCHED, \structure\FeatureLib::getStatusByDeclaration(StructureObserverLib::getFeatures($environment)[self::KEY], $c), $environment.' ne lance pas l\'AMAP pour tous');
			}
		}

		$this->assertEquals(\structure\FeatureLib::NOT_YET, \structure\FeatureLib::getStatusByDeclaration(StructureObserverLib::getFeatures(ENV_SANDBOX)[self::KEY], $cStructure), 'le bac à sable annonce l\'AMAP');

	}

}
?>
