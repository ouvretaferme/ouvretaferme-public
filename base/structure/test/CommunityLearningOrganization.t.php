<?php
namespace structure;

/**
 * L'organisme de formation qui encaisse les places d'un réseau et délivre ses attestations se nomme
 * par la raison sociale du réseau quand il en saisit une, par le nom du réseau sinon (décidé le
 * 2026-12-16).
 *
 * Lancement : dev/test package=structure file=CommunityLearningOrganization
 */
class CommunityLearningOrganizationTest extends \Test {

	public function testLegalNameNamesOrganization(): void {

		$eStructure = new Structure([
			'type' => Structure::COMMUNITY,
			'communityType' => Structure::NETWORK,
			'name' => 'Toute sa comptabilité',
			'legalName' => 'SAS Organisme'
		]);

		$this->assertEquals('SAS Organisme', Community::getLearningOrganization($eStructure), 'la raison sociale nomme l\'organisme');

	}

	public function testNameStandsInWithoutLegalName(): void {

		$eStructure = new Structure([
			'type' => Structure::COMMUNITY,
			'communityType' => Structure::NETWORK,
			'name' => 'Toute sa comptabilité',
			'legalName' => NULL
		]);

		$this->assertEquals('Toute sa comptabilité', Community::getLearningOrganization($eStructure), 'sans raison sociale, le nom du réseau en tient lieu');

	}

	public function testNetworkLeavesLegalNameEmpty(): void {

		$fw = new \FailWatch();

		$eStructure = new Structure([
			'type' => Structure::COMMUNITY,
			'communityType' => Structure::NETWORK,
			'name' => 'Toute sa comptabilité'
		]);
		$eStructure->build(['legalName'], ['legalName' => '']);

		$this->assertFalse($fw->has('Structure::legalName.empty'), 'un réseau enregistre une raison sociale vide');
		$this->assertEquals(NULL, $eStructure['legalName'], 'et la garde nulle');

	}

	public function testLegalStructureNeedsLegalName(): void {

		$fw = new \FailWatch();

		$eStructure = new Structure([
			'type' => Structure::PRODUCER,
			'communityType' => NULL,
			'isLegal' => TRUE,
			'name' => 'Les Jardins'
		]);
		$eStructure->build(['legalName'], ['legalName' => '']);

		$this->assertTrue($fw->has('Structure::legalName.empty'), 'une structure légale ne vide pas sa raison sociale');

	}

}
?>
