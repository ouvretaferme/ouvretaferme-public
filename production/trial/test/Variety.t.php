<?php
namespace trial;

/**
 * Les variétés d'un essai : le rattachement au référentiel par le nom ou par l'une de ses graphies,
 * les doublons que la collation confond, l'espèce que le référentiel a retirée, le plafond, le
 * rangement et le retrait, et l'écriture refusée depuis un autre groupe.
 *
 * Lancement : dev/test package=trial file=Variety
 */
class VarietyTest extends TrialDecorTest {

	public function testReference(): void {

		$eTrial = $this->createTrial();

		$this->assertTrue($this->createVariety($eTrial, 'noire de crimee')->ok());
		$this->assertTrue($this->createVariety($eTrial, 'Tomate du jardin de Lucien')->ok());

		$cVariety = VarietyLib::getByTrial($eTrial);

		$eVarietyReference = $cVariety->first();
		$eVarietyFree = $cVariety->last();

		$this->assertTrue($eVarietyReference['reference']->notEmpty(), 'un nom du référentiel s\'y rattache');
		$this->assertEquals('Noire de Crimée', $eVarietyReference['name'], 'le nom retenu est celui du référentiel');
		$this->assertTrue($eVarietyFree->isFree(), 'un nom inconnu reste libre');

		// Renommée vers un nom du référentiel, la variété libre s'y rattache.
		$eVarietyFree['name'] = 'Green Zebra';
		VarietyLib::update($eVarietyFree, ['name']);

		$this->assertTrue(VarietyLib::getByTrial($eTrial)->last()['reference']->notEmpty(), 'le renommage relit le référentiel');

	}

	public function testAlias(): void {

		$eTrial = $this->createTrial();

		$this->assertDecorPresent(\reference\PlantVarietyNameLib::getVarietyByReference($this->ePlantTomato, 'Allongée San Marzano')->notEmpty(), 'la graphie « Allongée San Marzano » au référentiel de la tomate');

		$this->assertTrue($this->createVariety($eTrial, 'Allongée San Marzano')->ok());

		$eVariety = VarietyLib::getByTrial($eTrial)->first();

		$this->assertTrue($eVariety['reference']->notEmpty(), 'une graphie du référentiel mène à sa variété');
		$this->assertEquals('San Marzano', $eVariety['name'], 'sous le nom que le référentiel retient');

		$this->assertTrue($this->createVariety($eTrial, 'San Marzano')->has('Variety::name.duplicate'), 'la même variété sous une autre graphie est un doublon');
		$this->assertEquals(1, VarietyLib::getByTrial($eTrial)->count());

	}

	/** La recherche rend le nom tapé en dernier, sauf quand une variété trouvée le porte déjà. */
	public function testFreeNameProposed(): void {

		$search = function(string $query): array {
			$cPlantVariety = \reference\PlantVarietyNameLib::queryByReference($this->ePlantTomato, $query, TrialSetting::QUERY_LIMIT);
			return array_column(VarietyUi::getResults($cPlantVariety, $query), 'value');
		};

		$names = $search('noire de crim');
		$this->assertDecorPresent(in_array('Noire de Crimée', $names, TRUE), 'la variété « Noire de Crimée » au référentiel de la tomate');

		$this->assertEquals('noire de crim', end($names), 'un nom contenu dans celui d\'une variété connue se propose');
		$this->assertFalse(in_array('noire de crimée', $search('noire de crimée'), TRUE), 'celui d\'une variété trouvée ne se propose pas deux fois');
		$this->assertEquals([], $search('zz inconnue au référentiel'), 'sans rien trouver, le champ propose lui-même le nom tapé');

	}

	public function testPlantMissing(): void {

		$eTrial = $this->createTrial();

		$this->assertTrue($this->createVariety($eTrial, 'Green Zebra')->ok());

		// Le référentiel retire l'espèce après la création de l'essai : un décor de test, que le
		// produit n'écrit par aucun écran, d'où l'écriture sans build().
		\reference\Plant::model()->update($this->ePlantTomato, ['status' => \reference\Plant::INACTIVE]);

		$this->assertFalse(TrialLib::getById($eTrial['id'])->acceptCreateVariety(), 'l\'ajout se ferme');

		$html = new VarietyUi()->getList(TrialLib::getById($eTrial['id']), VarietyLib::getByTrial($eTrial));
		$this->assertEquals([TRUE, FALSE], [str_contains($html, AlertUi::getError('Variety::plant.missing', [])), str_contains($html, s("Un essai compte {value} variétés au plus.", TrialSetting::VARIETIES_MAX))], 'et la liste dit pourquoi, sans parler du plafond');

		// L'écran ouvert avant le retrait poste encore : la relecture sous verrou refuse.
		$this->assertTrue($this->createVariety($eTrial, 'Noire de Crimée')->has('Variety::plant.missing'), 'refusé sous le verrou de l\'essai');
		$this->assertEquals(1, VarietyLib::getByTrial($eTrial)->count(), 'l\'essai garde ses variétés');

	}

	public function testDuplicate(): void {

		$eTrial = $this->createTrial();

		$this->assertTrue($this->createVariety($eTrial, 'Ma variété')->ok());
		$this->assertTrue($this->createVariety($eTrial, 'MA VARIETE')->has('Variety::name.duplicate'), 'casse et accents confondus');
		$this->assertTrue($this->createVariety($eTrial, 'Ma   variété')->has('Variety::name.duplicate'), 'les espaces resserrés avant la comparaison');
		$this->assertEquals(1, VarietyLib::getByTrial($eTrial)->count());

	}

	public function testMax(): void {

		$eTrial = $this->createTrial();

		// La liste porte la ligne d'ajout, ou ce qui la remplace
		$read = function() use($eTrial): array {
			$html = new VarietyUi()->getList(TrialLib::getById($eTrial['id']), VarietyLib::getByTrial($eTrial));
			return [str_contains($html, '/trial/variety:doCreate'), str_contains($html, s("Un essai compte {value} variétés au plus.", TrialSetting::VARIETIES_MAX))];
		};

		for($number = 1; $number < TrialSetting::VARIETIES_MAX; $number++) {
			$this->createVariety($eTrial, 'Variété '.$number);
		}

		$this->assertEquals([TRUE, FALSE], $read(), 'une place libre : l\'ajout, sans parler du plafond');

		$this->createVariety($eTrial, 'Variété '.TrialSetting::VARIETIES_MAX);

		$this->assertEquals([FALSE, TRUE], $read(), 'le plafond se dit une fois atteint, à la place de l\'ajout');
		$this->assertEquals(TrialSetting::VARIETIES_MAX, VarietyLib::getByTrial($eTrial)->count());

		$eTrial = TrialLib::getById($eTrial['id']);

		$this->assertFalse($eTrial->acceptCreateVariety(), 'le plafond ferme l\'ajout');

		// L'écran ouvert avant la trentième poste encore : la relecture sous verrou refuse.
		$eTrial['varieties'] = 0;

		$fw = new \FailWatch();

		$eVariety = new Variety(['trial' => $eTrial]);
		$eVariety->build(VarietyLib::getPropertiesCreate(), ['name' => 'Une de trop']);
		VarietyLib::create($eVariety);

		$this->assertTrue($fw->has('Variety::trial.max'), 'la trente et unième refusée sous verrou');
		$this->assertEquals(TrialSetting::VARIETIES_MAX, VarietyLib::getByTrial($eTrial)->count());

	}

	public function testPositions(): void {

		$eTrial = $this->createTrial();

		foreach(['A', 'B', 'C'] as $name) {
			$this->createVariety($eTrial, 'Variété '.$name);
		}

		$ids = VarietyLib::getByTrial($eTrial)->getIds();

		$fw = new \FailWatch();

		VarietyLib::updatePositions($eTrial, array_reverse($ids));

		$this->assertTrue($fw->ok());
		$this->assertEquals(array_reverse($ids), VarietyLib::getByTrial($eTrial)->getIds(), 'l\'ordre posté est l\'ordre lu');

		VarietyLib::updatePositions($eTrial, array_slice($ids, 0, 2));
		$this->assertTrue($fw->has('Trial::positions'), 'une liste incomplète est refusée');

		$fw = new \FailWatch();

		$eTrialOther = $this->createTrial($this->ePlantZucchini);
		$this->createVariety($eTrialOther, 'Variété étrangère');

		VarietyLib::updatePositions($eTrial, [$ids[0], $ids[1], VarietyLib::getByTrial($eTrialOther)->first()['id']]);
		$this->assertTrue($fw->has('Trial::positions'), 'une variété d\'un autre essai est refusée');

		$fw = new \FailWatch();

		VarietyLib::updatePositions($eTrial, [$ids[0], $ids[0], $ids[1]]);
		$this->assertTrue($fw->has('Trial::positions'), 'un doublon est refusé');

	}

	public function testDeleteClosesPositions(): void {

		$eTrial = $this->createTrial();

		foreach(['A', 'B', 'C'] as $name) {
			$this->createVariety($eTrial, 'Variété '.$name);
		}

		VarietyLib::delete(VarietyLib::getByTrial($eTrial)->first());

		$this->assertEquals([0, 1], array_values(VarietyLib::getByTrial($eTrial)->getColumn('position')), 'les suivantes reculent d\'un rang');

	}

	public function testRights(): void {

		$eTrial = $this->createTrial();
		$this->createVariety($eTrial, 'Green Zebra');

		$eVariety = VarietyLib::getByTrial($eTrial)->first();
		$eVarietyNew = new Variety(['trial' => TrialLib::getById($eTrial['id'])]);

		$this->assertTrue($eVariety->canUpdate() and $eVariety->acceptUpdate(), 'l\'équipe renomme');
		$this->assertTrue($eVarietyNew->canCreate() and $eVarietyNew->acceptCreate(), 'l\'équipe ajoute');

		foreach([$this->eUserMember, $this->eUserOther, $this->eUserOutside] as $eUser) {

			$this->setUser($eUser);

			$this->assertFalse($eVarietyNew->canCreate(), 'seule l\'équipe du groupe ajoute');
			$this->assertFalse($eVariety->canUpdate(), 'seule l\'équipe du groupe renomme');
			$this->assertFalse($eVariety->canDelete(), 'seule l\'équipe du groupe retire');
			$this->assertFalse($eVariety['trial']->canWrite(), 'seule l\'équipe du groupe range');

		}

		$eVariety['trial']['status'] = Trial::OPEN;
		$this->assertFalse($eVariety->acceptUpdate(), 'un essai lancé ne se compose plus');

	}

}
?>
