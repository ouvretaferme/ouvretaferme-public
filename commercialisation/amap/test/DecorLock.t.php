<?php
namespace amap;

/**
 * Le verrou du décor de l'AMAP (`lockDecor()`) prend ses réglages par leur identifiant, puis sa fiche, dans l'ordre où
 * les autres décors les prennent. Dans l'ordre inverse, deux tests s'interbloquent.
 *
 * Ne voit que `lockDecor()` : un test qui prend la fiche, ou une autre ligne de l'AMAP, sans l'avoir appelé peut encore
 * s'interbloquer.
 *
 * Lancement : dev/test package=amap file=DecorLock
 */
class DecorLockTest extends AmapFixtureTest {

	public function testTheSettingsAreLockedBeforeTheStructure(): void {

		if($this->assertFixtures() === FALSE) {
			return;
		}

		$eStructureAmap = $this->getStructure($this->amap);
		$eConfiguration = ConfigurationLib::readByStructure($eStructureAmap);

		$queries = \Database::capture(fn() => self::lockDecor());

		$configuration = $this->findLock($queries, $eConfiguration);
		$structure = $this->findLock($queries, $eStructureAmap);

		$this->assertTrue($configuration !== NULL, 'les réglages de l\'AMAP ne sont pas verrouillés par leur identifiant');
		$this->assertTrue($structure !== NULL, 'la fiche de l\'AMAP n\'est pas verrouillée');
		$this->assertEquals($configuration, $this->findLockOn($queries), 'une ligne est verrouillée avant les réglages de l\'AMAP pris par leur identifiant');

	}

}
?>
