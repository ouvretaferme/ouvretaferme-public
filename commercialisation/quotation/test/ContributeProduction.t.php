<?php
namespace quotation;

require_once __DIR__.'/QuotationBaseFixture.php';

/**
 * Une ferme inscrite par la mercuriale reçoit un atelier par filière cochée, dont le métier est celui que la filière
 * cite par son id au référentiel (`Sector.production`), et aucun pour une filière qui n'en cite pas.
 *
 * `ContributeLib::createProductions()` est jouée seule, sur une ferme du décor et dans la transaction du test : la
 * création de la structure qui la précède est éprouvée par `structure/ProducerTypeChoice`.
 *
 * Lancement : dev/test package=quotation file=ContributeProduction
 */
class ContributeProductionTest extends \dev\TransactionTest {

	use QuotationBaseFixture;

	protected function getTransactionModel(): \ModuleModel {
		return \structure\Production::model();
	}

	public function tearDown(): void {

		parent::tearDown();

		// L'atelier créé part avec la transaction, pas le cache qui a pu le lire
		\structure\ProductionLib::deleteCache(new \structure\Structure(['id' => \structure\FixtureLib::F1]));

	}

	public function testEachSectorOpensTheProductionItCites(): void {

		$eStructure = \structure\StructureLib::getById(\structure\FixtureLib::F1);

		$eSectorMushroom = $this->getSectorBase(Sector::MUSHROOM);

		$eProductionReference = \reference\ProductionLib::getByFqn('champignon');

		$this->assertTrue($eSectorMushroom['production']->is($eProductionReference), 'le témoin : la filière des champignons cite le métier par son id');

		$cProductionBefore = $this->getProductions($eStructure);

		$this->assertFalse(in_array('champignon', $cProductionBefore->getColumn('fqn'), TRUE), 'le témoin : la ferme du décor n\'a pas d\'atelier de champignons');

		new \ReflectionMethod(ContributeLib::class, 'createProductions')->invoke(NULL, $eStructure, [$eSectorMushroom['id']], \structure\Production::NO);

		$cProductionAfter = $this->getProductions($eStructure)->find(fn(\structure\Production $eProduction) => $eProduction['fqn'] === 'champignon');

		$this->assertEquals(1, $cProductionAfter->count(), 'un atelier de champignons est créé');
		$this->assertTrue($cProductionAfter->first()['production']->is($eProductionReference), 'il cite le métier de la filière');

	}

	private function getProductions(\structure\Structure $eStructure): \Collection {

		return \structure\Production::model()
			->select(['fqn', 'production'])
			->whereStructure($eStructure)
			->getCollection();

	}

}
?>
