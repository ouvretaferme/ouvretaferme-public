<?php
namespace trial;

/**
 * Un essai : qui le lit, qui l'écrit, ce qu'il porte à sa naissance, l'espèce qui se ferme à la
 * première variété, les bornes de ses réglages et sa suppression.
 *
 * Lancement : dev/test package=trial file=Trial
 */
class TrialTest extends TrialDecorTest {

	public function testRights(): void {

		$eTrial = $this->createTrial();

		$this->setUser($this->eUserStaff);
		$this->assertTrue($eTrial->canWrite(), 'l\'équipe du groupe écrit');
		$this->assertTrue($eTrial->assertRead(), 'l\'équipe lit un essai en préparation');

		$this->setUser($this->eUserMember);
		$this->assertTrue($eTrial->canRead(), 'un membre lit les essais de son groupe');
		$this->assertFalse($eTrial->canWrite(), 'un membre hors de l\'équipe n\'écrit pas');
		$this->assertFalse($eTrial->assertRead(), 'un membre ne voit pas un essai en préparation');

		$eTrial['status'] = Trial::OPEN;
		$this->assertTrue($eTrial->assertRead(), 'un membre voit un essai lancé');
		$eTrial['status'] = Trial::DRAFT;

		$this->setUser($this->eUserOther);
		$this->assertFalse($eTrial->canRead(), 'l\'équipe d\'un autre groupe ne lit pas');
		$this->assertFalse($eTrial->canWrite(), 'l\'équipe d\'un autre groupe n\'écrit pas');
		$this->assertFalse($eTrial->canCreate(), 'l\'équipe d\'un autre groupe ne crée pas dans celui-ci');
		$this->assertFalse($eTrial->canDelete(), 'l\'équipe d\'un autre groupe ne supprime pas');

		$this->setUser($this->eUserOutside);
		$this->assertFalse($eTrial->canRead(), 'sans adhésion, rien ne se lit');

	}

	public function testListWithoutDraft(): void {

		$eTrial = $this->createTrial();

		$this->assertTrue(TrialLib::getByCommunity($this->eStructureA, withDraft: TRUE)->offsetExists($eTrial['id']), 'l\'équipe reçoit les essais en préparation');
		$this->assertFalse(TrialLib::getByCommunity($this->eStructureA, withDraft: FALSE)->offsetExists($eTrial['id']), 'les autres membres ne les reçoivent pas');

	}

	public function testFeatureOff(): void {

		$eTrial = $this->createTrial();

		\structure\FeatureLib::updateFeature($this->eStructureA, 'hasCommunityTrial', FALSE);

		$eTrial = TrialLib::getById($eTrial['id']);

		$this->assertFalse($eTrial->acceptWrite(), 'éteints, les essais ne s\'écrivent plus');
		$this->assertFalse($eTrial->acceptCreate(), 'éteints, aucun essai ne se crée');
		$this->assertFalse($eTrial->acceptCompose(), 'éteints, rien ne se compose');
		$this->assertFalse($eTrial->assertRead(), 'éteints, l\'essai ne se lit plus');

	}

	/**
	 * La note globale en tête, puis les critères communs actifs de l'espèce, dans l'ordre de sa fiche.
	 */
	public function testCreateSeedsCriteria(): void {

		$eTrial = $this->createTrial();
		$cCriterion = CriterionLib::getByTrial($eTrial);

		$cPlantCriterion = \reference\PlantCriterion::model()
			->select(['id'])
			->whereId('IN', $this->ePlantTomato['criteria'])
			->whereStatus(\reference\PlantCriterion::ACTIVE)
			->getCollection(index: 'id');

		$expected = array_values(array_filter($this->ePlantTomato['criteria'], fn(int $id) => $cPlantCriterion->offsetExists($id)));

		$this->assertEquals(1 + count($expected), $cCriterion->count(), 'note globale et critères communs');
		$this->assertEquals(range(0, $cCriterion->count() - 1), array_values($cCriterion->getColumn('position')), 'positions de 0 à n-1');

		$eCriterionOverall = $cCriterion->first();

		$this->assertTrue($eCriterionOverall['overall'], 'la note globale en tête');
		$this->assertEquals(NULL, $eCriterionOverall['name'], 'la note globale n\'a pas de nom en base');

		$references = [];

		foreach($cCriterion as $eCriterion) {
			if($eCriterion->isCommon()) {
				$references[] = $eCriterion['reference']['id'];
			}
		}

		$this->assertEquals($expected, $references, 'les critères communs, dans l\'ordre de la fiche');

	}

	public function testPlantLockedAfterVariety(): void {

		$eTrial = $this->createTrial();

		$fw = new \FailWatch();

		$eTrial->build(['plant'], ['plant' => $this->ePlantZucchini['id']]);
		TrialLib::update($eTrial, ['plant']);

		$this->assertTrue($fw->ok(), 'sans variété, l\'espèce change');

		$eTrial = TrialLib::getById($eTrial['id']);

		$this->assertTrue($eTrial['plant']->is($this->ePlantZucchini), 'l\'espèce est la courgette');

		foreach(CriterionLib::getByTrial($eTrial) as $eCriterion) {
			if($eCriterion->isCommon()) {
				$this->assertTrue(in_array($eCriterion['reference']['id'], $this->ePlantZucchini['criteria'], TRUE), 'les critères communs sont ceux de la courgette');
			}
		}

		$this->assertTrue($this->createVariety($eTrial, 'Variété libre')->ok());

		$eTrial = TrialLib::getById($eTrial['id']);

		$this->assertFalse($eTrial->acceptUpdatePlant(), 'une variété ferme l\'espèce');
		$this->assertFalse(in_array('plant', TrialLib::getPropertiesUpdate()($eTrial), TRUE), 'le panneau ne la propose plus');

		// Le panneau ouvert avant la variété poste encore l'espèce : la relecture sous verrou la refuse.
		$eTrial['varieties'] = 0;
		$eTrial->build(['plant'], ['plant' => $this->ePlantTomato['id']]);
		TrialLib::update($eTrial, ['plant']);

		$this->assertTrue($fw->has('Trial::plant.varieties'), 'l\'espèce refusée sous verrou');
		$this->assertTrue(TrialLib::getById($eTrial['id'])['plant']->is($this->ePlantZucchini), 'l\'espèce n\'a pas changé');

	}

	public function testSeasonRange(): void {

		$eTrial = new Trial(['community' => $this->eStructureA]);

		$fw = new \FailWatch();
		$eTrial->build(['season'], ['season' => \Clock::year() + 2]);
		$this->assertTrue($fw->has('Trial::season.range'), 'une saison hors de la liste est refusée');

		$fw = new \FailWatch();
		$eTrial->build(['season'], ['season' => \Clock::year() - 5]);
		$this->assertTrue($fw->ok(), 'cinq ans en arrière restent dans la liste');

	}

	/**
	 * La liste des saisons arrive sur celle de l'essai, sans choix vide. Six ans après, la saison de l'essai
	 * n'est plus dans la fenêtre : la liste la garde, sans quoi le navigateur enverrait la première à sa place.
	 */
	public function testSeasonKept(): void {

		$eTrial = $this->createTrial();
		$season = $eTrial['season'];

		$this->assertEquals([['value' => (string)($season + 1), 'selected' => FALSE], ['value' => (string)$season, 'selected' => TRUE]], array_slice($this->getSeasonOptions($eTrial), 0, 2), 'aucun choix vide, et la saison de l\'essai choisie');

		$this->setClock(($season + 6).'-06-15 12:00:00');

		$this->assertEquals([['value' => (string)$season, 'selected' => TRUE]], array_values(array_filter($this->getSeasonOptions($eTrial), fn(array $option) => $option['selected'])), 'six ans après, l\'essai garde sa saison dans la liste');

		$fw = new \FailWatch();
		$eTrial->build(['season', 'name'], ['season' => $season, 'name' => 'Essai repris'], new \PropertyList('update'));
		$this->assertTrue($fw->ok(), 'son titre se modifie');

		TrialLib::update($eTrial, ['season', 'name']);

		$eTrialUpdated = TrialLib::getById($eTrial['id']);
		$this->assertEquals([$season, 'Essai repris'], [$eTrialUpdated['season'], $eTrialUpdated['name']], 'et sa saison ne change pas');

		$fw = new \FailWatch();
		$eTrialUpdated->build(['season'], ['season' => $season - 1], new \PropertyList('update'));
		$this->assertTrue($fw->has('Trial::season.range'), 'une autre saison hors de la fenêtre reste refusée');

		$fw = new \FailWatch();
		new Trial(['community' => $this->eStructureA])->build(['season'], ['season' => $season], new \PropertyList('create'));
		$this->assertTrue($fw->has('Trial::season.range'), 'et un essai neuf ne la prend pas');

	}

	/** Les choix de la liste des saisons, tels que le navigateur les reçoit. */
	private function getSeasonOptions(Trial $eTrial): array {

		$document = new \DOMDocument();
		$document->loadHTML('<?xml encoding="UTF-8">'.new \util\FormUi()->dynamicField($eTrial, 'season'), LIBXML_NOERROR);

		return array_map(fn(\DOMElement $option) => [
			'value' => $option->getAttribute('value'),
			'selected' => $option->hasAttribute('selected'),
		], iterator_to_array($document->getElementsByTagName('option'), FALSE));

	}

	public function testDeadlineRequiredWithReminder(): void {

		$eTrial = new Trial(['community' => $this->eStructureA]);

		$fw = new \FailWatch();
		$eTrial->build(['reminder', 'deadline'], ['reminder' => 1, 'deadline' => '']);
		$this->assertTrue($fw->has('Trial::deadline.required'), 'une relance demande une date limite');

		$fw = new \FailWatch();
		$eTrial->build(['reminder', 'deadline'], ['reminder' => 0, 'deadline' => '']);
		$this->assertTrue($fw->ok(), 'sans relance, la date reste facultative');

	}

	public function testNameSpaces(): void {

		$eTrial = new Trial(['community' => $this->eStructureA]);

		$eTrial->build(['name'], ['name' => '  Tomate   2027 ']);
		$this->assertEquals('Tomate 2027', $eTrial['name'], 'les espaces se resserrent');

	}

	/**
	 * Légumes et fruitiers, sans la vigne : la recherche ne propose pas le reste, et un POST direct ne
	 * l'écrit pas. La fleur, l'engrais vert et la fraise (petit fruit au référentiel) sortent
	 * avec la vigne.
	 */
	public function testPlantProposed(): void {

		$cPlant = \reference\PlantLib::getByFqns(['vigne', 'cosmos', 'engrais-vert', 'fraise', 'tomate', 'pomme']);

		if($this->assertDecorPresent($cPlant->count() === 6, 'la vigne, le cosmos, l\'engrais vert, la fraise, la tomate et la pomme au référentiel') === FALSE) {
			return;
		}

		$search = fn(string $query): array => \reference\PlantLib::search($query, TrialSetting::QUERY_LIMIT, TrialSetting::PLANT_PRODUCTIONS, TrialSetting::PLANT_EXCLUDED)->getColumn('fqn');

		foreach($cPlant as $ePlant) {

			$proposed = in_array($ePlant['fqn'], ['tomate', 'pomme'], TRUE);

			$this->assertEquals($proposed, in_array($ePlant['fqn'], $search($ePlant['name']), TRUE), $ePlant['name'].($proposed ? ' proposée' : ' écartée').' à la recherche');
			$this->assertEquals($proposed, Trial::acceptPlant($ePlant), $ePlant['name'].($proposed ? ' admise' : ' refusée').' par l\'essai');

			$eTrial = new Trial([
				'community' => $this->eStructureA,
				'status' => Trial::DRAFT,
				'varieties' => 0,
				'criteria' => 0,
			]);

			$fw = new \FailWatch();

			$eTrial->build(TrialLib::getPropertiesCreate(), [
				'plant' => $ePlant['id'],
				'season' => \Clock::year(),
				'name' => $ePlant['name'].' '.\Clock::year(),
				'reminder' => 0,
			], new \PropertyList('create'));

			$this->assertEquals($proposed === FALSE, $fw->has('Trial::plant.proposed'), $ePlant['name'].($proposed ? ' créée' : ' refusée').' à l\'écriture');

		}

		$this->assertTrue(in_array('vigne', \reference\PlantLib::search('vigne', TrialSetting::QUERY_LIMIT)->getColumn('fqn'), TRUE), 'sans réglage, la recherche du référentiel trouve encore la vigne');

	}

	/**
	 * Un essai posé sur la vigne avant le lot 9a se modifie encore : le panneau reposte son espèce, que
	 * l'essai garde, mais il ne passe pas à une autre espèce écartée.
	 */
	public function testPlantExcludedKept(): void {

		$cPlant = \reference\PlantLib::getByFqns(['vigne', 'fraise']);

		if($this->assertDecorPresent($cPlant->count() === 2, 'la vigne et la fraise au référentiel') === FALSE) {
			return;
		}

		$eTrial = $this->createTrial();

		// Hors du Lib et de build(), qui refuseraient la vigne (`proposed`) : c'est l'essai d'avant le lot 9a, que le produit ne fabrique plus.
		Trial::model()->update($eTrial, ['plant' => $cPlant['vigne']]);

		$eTrial = TrialLib::getById($eTrial['id']);
		$properties = TrialLib::getPropertiesUpdate()($eTrial);

		$this->assertTrue(in_array('plant', $properties, TRUE), 'sans variété, le panneau reposte l\'espèce');

		$fw = new \FailWatch();

		$eTrial->build($properties, [
			'plant' => $cPlant['vigne']['id'],
			'season' => \Clock::year(),
			'name' => 'Vigne renommée',
			'reminder' => 0,
		]);
		TrialLib::update($eTrial, $properties);

		$this->assertTrue($fw->ok(), 'l\'essai vigne se renomme, lu : '.json_encode($fw->get()));
		$this->assertEquals('Vigne renommée', TrialLib::getById($eTrial['id'])['name'], 'le nom est écrit');

		$eTrial = TrialLib::getById($eTrial['id']);

		$fw = new \FailWatch();

		$eTrial->build(['plant'], ['plant' => $cPlant['fraise']['id']]);

		$this->assertTrue($fw->has('Trial::plant.proposed'), 'l\'essai vigne ne passe pas à la fraise');

	}

	public function testDelete(): void {

		$eTrial = $this->createTrial();
		$this->createVariety($eTrial, 'Green Zebra');

		TrialLib::delete(TrialLib::getById($eTrial['id']));

		$this->assertTrue(TrialLib::getById($eTrial['id'])->empty(), 'l\'essai est supprimé');
		$this->assertEquals(0, Variety::model()->whereTrial($eTrial)->count(), 'ses variétés aussi');
		$this->assertEquals(0, Criterion::model()->whereTrial($eTrial)->count(), 'ses critères aussi');

	}

}
?>
