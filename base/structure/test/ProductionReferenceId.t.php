<?php
namespace structure;

/**
 * Un atelier d'une structure cite l'atelier du référentiel par son id (`Production.production`), à côté de `fqn` qu'il
 * garde jusqu'à la bascule du lot R-productions-liens. Chaque création l'écrit, un atelier à la fois comme une liste
 * entière, et les lectures par id rendent les mêmes ateliers que celles par fqn.
 *
 * Les écritures se font sur la structure du décor `FixtureLib::F1`, dans une transaction annulée en `tearDown()`, et le
 * cache de ses ateliers s'efface après chaque contrôle : il vit dans redis, hors de la transaction.
 *
 * Lancement : dev/test package=structure file=ProductionReferenceId
 */
class ProductionReferenceIdTest extends \dev\TransactionTest {

	private Structure $eStructure;

	public function init(): void {

		$this->eStructure = Structure::model()
			->select(Structure::getSelection())
			->whereId(FixtureLib::F1)
			->get();

	}

	protected function getTransactionModel(): \ModuleModel {
		return new ProductionModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		ProductionLib::deleteCache($this->eStructure);

	}

	public function testReferenceById(): void {

		$cProduction = \reference\ProductionLib::getAll();

		foreach($cProduction as $fqn => $eProduction) {

			$this->assertEquals($fqn, \reference\ProductionLib::getById($eProduction['id'])['fqn'], 'l\'id '.$eProduction['id'].' rend '.$fqn);
			$this->assertEquals($eProduction['id'], \reference\ProductionLib::getByFqn($fqn)['id'], $fqn.' rend son id');

		}

		$this->assertTrue(\reference\ProductionLib::getById(max(Production::getIds()) + 1)->empty(), 'un id hors du référentiel rend un atelier vide');
		$this->assertTrue(\reference\ProductionLib::getByFqn('zztest-inconnu')->empty(), 'un fqn hors du référentiel rend un atelier vide');

	}

	public function testIdsFollowFqns(): void {

		$this->assertEquals(
			array_map(fn(string $fqn) => \reference\ProductionLib::getByFqn($fqn)['id'], Production::getAll()),
			Production::getIds(),
			'les ids suivent les fqn, dans l\'ordre de l\'écran'
		);

		foreach(Production::DOMAINS as $domain) {

			$this->assertEquals(
				array_map(fn(string $fqn) => \reference\ProductionLib::getByFqn($fqn)['id'], Production::getByDomain($domain)),
				Production::getIdsByDomain($domain),
				'les ids du domaine '.$domain.' suivent ses fqn'
			);

		}

	}

	public function testCreateWritesProduction(): void {

		if($this->assertDecorPresent($this->eStructure->notEmpty(), 'la structure du décor F1') === FALSE) {
			return;
		}

		$fqn = $this->getFreeFqn();

		$eProduction = new Production([
			'structure' => $this->eStructure,
			'fqn' => $fqn,
			'organic' => Production::NO
		]);

		ProductionLib::create($eProduction);

		$this->assertEquals(\reference\ProductionLib::getByFqn($fqn)['id'], $this->readProduction($eProduction['id']), 'l\'atelier '.$fqn.' créé cite son id');

	}

	public function testReplaceCollectionWritesProduction(): void {

		if($this->assertDecorPresent($this->eStructure->notEmpty(), 'la structure du décor F1') === FALSE) {
			return;
		}

		$cProduction = new \Collection();

		foreach(array_slice(Production::getByDomain(\reference\Production::CROP), 0, 2) as $fqn) {

			$cProduction[] = new Production([
				'structure' => $this->eStructure,
				'fqn' => $fqn,
				'organic' => Production::NO
			]);

		}

		ProductionLib::replaceCollection($this->eStructure, $cProduction);

		$cProductionWritten = Production::model()
			->select(['fqn', 'production'])
			->whereStructure($this->eStructure)
			->getCollection();

		$this->assertEquals(2, $cProductionWritten->count(), 'les deux ateliers remplacent ceux de la structure');

		foreach($cProductionWritten as $eProductionWritten) {
			$this->assertEquals(\reference\ProductionLib::getByFqn($eProductionWritten['fqn'])['id'], $eProductionWritten['production']['id'], 'l\'atelier '.$eProductionWritten['fqn'].' de la liste cite son id');
		}

	}

	/** Un métier que la structure n'a pas encore, la clé (structure, fqn) étant unique. */
	private function getFreeFqn(): string {

		$fqns = Production::model()
			->select(['fqn'])
			->whereStructure($this->eStructure)
			->getCollection()
			->getColumn('fqn');

		return array_values(array_diff(Production::getAll(), $fqns))[0];

	}

	private function readProduction(int $id): ?int {

		$eProduction = Production::model()
			->select(['production'])
			->whereId($id)
			->get();

		return $eProduction['production']->empty() ? NULL : $eProduction['production']['id'];

	}

}
?>
