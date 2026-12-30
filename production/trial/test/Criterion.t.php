<?php
namespace trial;

/**
 * Les critères d'un essai : la note globale qui ne se touche pas, l'unité réservée aux nombres, le
 * nom requis hors note globale, le plafond, le rangement et le retrait.
 *
 * Lancement : dev/test package=trial file=Criterion
 */
class CriterionTest extends TrialDecorTest {

	public function testOverall(): void {

		$eTrial = $this->createTrial();

		$eCriterionOverall = CriterionLib::getByTrial($eTrial)->first();

		$this->assertTrue($eCriterionOverall['overall']);
		$this->assertFalse($eCriterionOverall->acceptUpdate(), 'la note globale ne se modifie pas');
		$this->assertFalse($eCriterionOverall->acceptDelete(), 'la note globale ne se retire pas');

		$eCriterionCommon = CriterionLib::getByTrial($eTrial)->find(fn(Criterion $e) => $e->isCommon())->first();

		$this->assertTrue($eCriterionCommon->acceptDelete(), 'un critère commun se retire');
		$this->assertFalse($eCriterionCommon->acceptUpdate(), 'un critère commun reste celui du référentiel');

	}

	public function testUnit(): void {

		$eTrial = $this->createTrial();

		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::NUMBER, 'name' => 'Poids', 'unit' => 'g'])->ok());
		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::RATING, 'name' => 'Goût', 'unit' => 'g'])->ok());

		$cCriterion = CriterionLib::getByTrial($eTrial);

		$this->assertEquals('g', $cCriterion->find(fn(Criterion $e) => $e['name'] === 'Poids')->first()['unit'], 'un nombre garde son unité');
		$this->assertEquals(NULL, $cCriterion->find(fn(Criterion $e) => $e['name'] === 'Goût')->first()['unit'], 'une note perd la sienne');

	}

	public function testYield(): void {

		$eTrial = $this->createTrial();

		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::YIELD, 'name' => 'Rendement mesuré', 'yieldBasis' => Criterion::PLANT])->ok());
		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::YIELD, 'name' => 'Rendement sans base'])->has('Criterion::yieldBasis.required'), 'un rendement dit sa base');
		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::DATE, 'name' => 'Première récolte', 'yieldBasis' => Criterion::PLANT])->ok());

		$cCriterion = CriterionLib::getByTrial($eTrial);

		$eCriterionYield = $cCriterion->find(fn(Criterion $e) => $e['name'] === 'Rendement mesuré')->first();

		$this->assertEquals(Criterion::PLANT, $eCriterionYield['yieldBasis'], 'un rendement garde sa base');
		$this->assertEquals(NULL, $cCriterion->find(fn(Criterion $e) => $e['name'] === 'Première récolte')->first()['yieldBasis'], 'une date perd la sienne');

		// Passé à un autre type, le rendement perd sa base.
		$fw = new \FailWatch();

		$eCriterionYield->build(CriterionLib::getPropertiesUpdate(), ['type' => Criterion::NUMBER, 'name' => 'Rendement mesuré', 'yieldBasis' => Criterion::PLANT, 'unit' => 'kg']);
		CriterionLib::update($eCriterionYield, CriterionLib::getPropertiesUpdate());

		$this->assertTrue($fw->ok());
		$this->assertEquals(NULL, CriterionLib::getById($eCriterionYield['id'])['yieldBasis']);

	}

	public function testChoices(): void {

		$eTrial = $this->createTrial();

		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::CHOICE_MULTIPLE, 'name' => 'Défauts'], ['name' => ['Éclatement', 'Collet vert', 'Cul noir']])->ok());

		$eCriterion = CriterionLib::getByTrial($eTrial)->find(fn(Criterion $e) => $e['name'] === 'Défauts')->first();

		$this->assertEquals(['Éclatement', 'Collet vert', 'Cul noir'], array_values($eCriterion['cCriterionChoice']->getColumn('name')), 'les choix gardent l\'ordre posté');
		$this->assertEquals([0, 1, 2], array_values($eCriterion['cCriterionChoice']->getColumn('position')));

		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::CHOICE_SINGLE, 'name' => 'Doublon'], ['name' => ['Faible', 'FAIBLE']])->has('Criterion::choices.duplicate'), 'casse confondue');
		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::CHOICE_SINGLE, 'name' => 'Accents'], ['name' => ['Élevée', 'elevee']])->has('Criterion::choices.duplicate'), 'accents confondus');
		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::CHOICE_SINGLE, 'name' => 'Vide'], ['name' => ['Faible', '']])->has('CriterionChoice::name.check'), 'un choix vide est refusé');
		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::CHOICE_SINGLE, 'name' => 'Seul'], ['name' => ['Faible']])->has('Criterion::choices.count'), 'un seul choix ne suffit pas');
		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::CHOICE_SINGLE, 'name' => 'Trop'], ['name' => array_map(fn(int $number) => 'Choix '.$number, range(1, Criterion::CHOICES_MAX + 1))])->has('Criterion::choices.count'), 'treize choix sont de trop');
		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::TEXT, 'name' => 'Texte'], ['name' => ['Ignoré']])->ok(), 'un autre type ignore les choix postés');

		$this->assertEquals(0, CriterionChoice::model()->whereCriterion(CriterionLib::getByTrial($eTrial)->find(fn(Criterion $e) => $e['name'] === 'Texte')->first())->count());

		// Un id posté d'un autre critère est un appel forgé.
		$eTrialOther = $this->createTrial($this->ePlantZucchini);
		$this->createCriterion($eTrialOther, ['type' => Criterion::CHOICE_SINGLE, 'name' => 'Ailleurs'], ['name' => ['Un', 'Deux']]);

		$eCriterionChoiceOther = CriterionLib::getByTrial($eTrialOther)->find(fn(Criterion $e) => $e['name'] === 'Ailleurs')->first()['cCriterionChoice']->first();

		$forged = FALSE;

		try {
			CriterionChoiceLib::buildForCriterion($eCriterion, ['name' => ['Un', 'Deux'], 'id' => [$eCriterionChoiceOther['id'], 0]]);
		} catch(\NotExpectedAction) {
			$forged = TRUE;
		}

		$this->assertTrue($forged, 'le choix d\'un autre critère est refusé');

		// Passé à un autre type, le critère perd ses choix.
		$fw = new \FailWatch();

		$eCriterion->build(CriterionLib::getPropertiesUpdate(), ['type' => Criterion::TEXT, 'name' => 'Défauts']);
		CriterionLib::update($eCriterion, CriterionLib::getPropertiesUpdate(), CriterionChoiceLib::buildForCriterion($eCriterion, ['name' => ['Éclatement', 'Collet vert']]));

		$this->assertTrue($fw->ok());
		$this->assertEquals(0, CriterionChoice::model()->whereCriterion($eCriterion)->count(), 'ses choix partent');

	}

	public function testName(): void {

		$eTrial = $this->createTrial();

		$fw = $this->createCriterion($eTrial, ['type' => Criterion::TEXT, 'name' => '']);
		$this->assertTrue($fw->has('Criterion::name.required') or $fw->has('Criterion::name.check'), 'un critère se nomme');

		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::TEXT, 'name' => 'Remarques'])->ok());
		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::BOOLEAN, 'name' => 'REMARQUES'])->has('Criterion::name.duplicate'), 'un nom déjà pris est refusé');

	}

	public function testMax(): void {

		$eTrial = $this->createTrial();

		for($number = CriterionLib::getByTrial($eTrial)->count(); $number < TrialSetting::CRITERIA_MAX; $number++) {
			$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::RATING, 'name' => 'Critère '.$number])->ok());
		}

		$this->assertFalse(TrialLib::getById($eTrial['id'])->acceptCreateCriterion(), 'le plafond ferme l\'ajout');

		$fw = new \FailWatch();

		$eTrialStale = TrialLib::getById($eTrial['id']);
		$eTrialStale['criteria'] = 0;

		$eCriterion = new Criterion(['trial' => $eTrialStale, 'overall' => FALSE, 'reference' => new \reference\PlantCriterion()]);
		$eCriterion->build(CriterionLib::getPropertiesCreate(), ['type' => Criterion::RATING, 'name' => 'De trop']);
		CriterionLib::create($eCriterion);

		$this->assertTrue($fw->has('Criterion::trial.max'), 'le seizième refusé sous verrou');
		$this->assertEquals(TrialSetting::CRITERIA_MAX, CriterionLib::getByTrial($eTrial)->count());

	}

	/**
	 * Une espèce changée ne pose ses critères communs que dans les places libres. L'essai a retiré
	 * ceux de la tomate puis comblé ses quinze places : le changement n'en retire aucun, et ceux de
	 * la courgette n'ont plus de place.
	 */
	public function testPlantChangeKeepsMax(): void {

		$this->assertDecorPresent($this->ePlantZucchini['criteria'] !== [], 'la courgette porte des critères communs');

		$eTrial = $this->createTrial();

		foreach(CriterionLib::getByTrial($eTrial)->find(fn(Criterion $e) => $e->isCommon()) as $eCriterion) {
			CriterionLib::delete($eCriterion);
		}

		for($number = CriterionLib::getByTrial($eTrial)->count(); $number < TrialSetting::CRITERIA_MAX; $number++) {
			$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::RATING, 'name' => 'Critère '.$number])->ok());
		}

		$eTrial = TrialLib::getById($eTrial['id']);
		$eTrial->build(['plant'], ['plant' => $this->ePlantZucchini['id']]);
		TrialLib::update($eTrial, ['plant']);

		$cCriterion = CriterionLib::getByTrial($eTrial);

		$this->assertEquals(TrialSetting::CRITERIA_MAX, $cCriterion->count(), 'le plafond tient');
		$this->assertTrue($cCriterion->find(fn(Criterion $e) => $e->isCommon())->empty(), 'aucun critère commun sans place');
		$this->assertEquals(range(0, $cCriterion->count() - 1), array_values($cCriterion->getColumn('position')), 'positions de 0 à n-1');

	}

	public function testPositionsAndDelete(): void {

		$eTrial = $this->createTrial();

		$ids = CriterionLib::getByTrial($eTrial)->getIds();
		$overallId = array_shift($ids);

		$fw = new \FailWatch();

		CriterionLib::updatePositions($eTrial, array_merge([$overallId], array_reverse($ids)));

		$this->assertTrue($fw->ok());
		$this->assertEquals(array_merge([$overallId], array_reverse($ids)), CriterionLib::getByTrial($eTrial)->getIds(), 'l\'ordre posté est l\'ordre lu');

		CriterionLib::updatePositions($eTrial, array_slice($ids, 1));
		$this->assertTrue($fw->has('Trial::positions'), 'une liste incomplète est refusée');

		$eCriterion = CriterionLib::getByTrial($eTrial)->find(fn(Criterion $e) => $e['overall'] === FALSE)->first();
		CriterionLib::delete($eCriterion);

		$cCriterion = CriterionLib::getByTrial($eTrial);

		$this->assertEquals(count($ids), $cCriterion->count());
		$this->assertEquals(range(0, $cCriterion->count() - 1), array_values($cCriterion->getColumn('position')), 'les positions se referment');

	}

	/**
	 * La note globale ouvre toujours la liste, quel que soit l'ordre posté : le geste de la fiche d'essai (cas 4), où
	 * le deuxième critère montait d'un rang devant elle, l'avait mise en deuxième place.
	 */
	public function testOverallStaysFirst(): void {

		$eTrial = $this->createTrial();

		$cCriterion = CriterionLib::getByTrial($eTrial);
		$overallId = $cCriterion->find(fn(Criterion $e) => $e['overall'])->first()['id'];
		$idsOther = array_values(array_diff($cCriterion->getIds(), [$overallId]));

		$this->assertEquals($overallId, $cCriterion->first()['id'], 'la note globale ouvre la liste à la création');

		$fw = new \FailWatch();

		CriterionLib::updatePositions($eTrial, array_merge([$idsOther[0], $overallId], array_slice($idsOther, 1)));
		$this->assertTrue($fw->ok(), 'l\'ordre est accepté');
		$this->assertEquals(array_merge([$overallId], $idsOther), CriterionLib::getByTrial($eTrial)->getIds(), 'la note globale reste en tête');

		CriterionLib::updatePositions($eTrial, array_merge(array_reverse($idsOther), [$overallId]));
		$this->assertEquals(array_merge([$overallId], array_reverse($idsOther)), CriterionLib::getByTrial($eTrial)->getIds(), 'postée en dernier, elle revient en tête');

		CriterionLib::updatePositions($eTrial, $idsOther);
		$this->assertTrue($fw->ok(), 'l\'ordre de l\'écran, sans la note globale, est accepté');
		$this->assertEquals(array_merge([$overallId], $idsOther), CriterionLib::getByTrial($eTrial)->getIds(), 'et la garde en tête');
		$this->assertEquals(range(0, count($idsOther)), array_values(CriterionLib::getByTrial($eTrial)->getColumn('position')), 'positions de 0 à n-1');

		CriterionLib::updatePositions($eTrial, array_slice($idsOther, 1));
		$this->assertTrue($fw->has('Trial::positions'), 'il manque un autre critère : la liste est refusée');

	}

	/**
	 * Les critères proposés aux arbres fruitiers : ceux de tous les arbres, puis ceux des fruits à
	 * pépins ou à noyau. Un légume n'en reçoit aucun, et l'essai d'arbres part avec sa seule note
	 * globale, rien de coché d'avance.
	 */
	public function testProposedLists(): void {

		$cPlant = \reference\PlantLib::getByFqns(['pomme', 'cerise', 'figue', 'tomate', 'vigne', 'fraise', 'engrais-vert']);

		if($this->assertDecorPresent($cPlant->count() === 7, 'la pomme, la cerise, la figue, la tomate, la vigne, la fraise et l\'engrais vert au référentiel') === FALSE) {
			return;
		}

		$plant = fn(string $fqn): \reference\Plant => $cPlant->find(fn(\reference\Plant $ePlant) => $ePlant['fqn'] === $fqn)->first();

		$eTrialApple = $this->createTrial($plant('pomme'));

		$this->assertEquals(1, CriterionLib::getByTrial($eTrialApple)->count(), 'un essai de pommes part avec sa note globale seule');
		$this->assertTrue($eTrialApple->isFruit());

		$proposed = TrialSetting::getCriteriaProposed($eTrialApple['plant']);

		$this->assertEquals(22, count($proposed), 'la pomme : 16 critères de tous les arbres et 6 des fruits à pépins');
		$this->assertEquals(Criterion::SYMPTOM, $proposed['scab']['type'], 'la tavelure se note en symptômes');
		$this->assertEquals(Criterion::SYMPTOM, $proposed['frost']['type'], 'les dégâts de gel se notent en symptômes');
		$this->assertEquals(Criterion::PLANT, $proposed['yield']['yieldBasis'], 'le rendement se compte par arbre');

		$eTrialCherry = $this->createTrial($plant('cerise'));
		$proposedCherry = TrialSetting::getCriteriaProposed($eTrialCherry['plant']);

		$this->assertEquals(23, count($proposedCherry), 'la cerise : 16 critères de tous les arbres et 7 des fruits à noyau');
		$this->assertEquals(Criterion::SYMPTOM, $proposedCherry['cracking']['type'], 'l\'éclatement des fruits se note en symptômes');
		$this->assertFalse(isset($proposedCherry['scab']), 'pas de tavelure pour un fruit à noyau');

		$this->assertEquals(16, count(TrialSetting::getCriteriaProposed($this->createTrial($plant('figue'))['plant'])), 'la figue : les critères de tous les arbres');
		$this->assertEquals([], TrialSetting::getCriteriaProposed($this->createTrial($plant('tomate'))['plant']), 'un légume ne reçoit aucun critère proposé');

		$this->assertEquals(16, count(TrialSetting::getCriteriaProposed($cPlant->find(fn(\reference\Plant $e) => $e['fqn'] === 'vigne')->first())), 'la vigne : les critères de tous les arbres');

		foreach(['fraise', 'engrais-vert'] as $fqn) {
			$this->assertEquals([], TrialSetting::getCriteriaProposed($cPlant->find(fn(\reference\Plant $e) => $e['fqn'] === $fqn)->first()), $fqn.' : aucun critère proposé');
		}

	}

	/**
	 * Les critères cochés s'ajoutent dans l'ordre de la liste, avec leur type, leur unité et leurs
	 * choix ; un nom déjà porté est passé ; une clé hors de la liste est refusée ; le plafond se
	 * compte avant toute écriture.
	 */
	public function testCreateProposed(): void {

		$cPlant = \reference\PlantLib::getByFqns(['pomme']);

		if($this->assertDecorPresent($cPlant->count() === 1, 'la pomme au référentiel') === FALSE) {
			return;
		}

		$eTrial = $this->createTrial($cPlant->first());

		$fw = new \FailWatch();
		$this->assertEquals(0, CriterionLib::createProposed($eTrial, ['scab', 'tomato']));
		$this->assertTrue($fw->has('Criterion::proposed.check'), 'une clé hors de la liste est refusée');
		$this->assertEquals(1, CriterionLib::getByTrial($eTrial)->count(), 'rien n\'est écrit');

		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::RATING, 'name' => 'TAVELURE'])->ok());

		$fw = new \FailWatch();
		$this->assertEquals(3, CriterionLib::createProposed($eTrial, ['sugar', 'scab', 'vigour', 'yield']));
		$this->assertTrue($fw->ok(), 'lu : '.json_encode($fw->get()));

		$cCriterion = CriterionLib::getByTrial($eTrial);

		$this->assertEquals(['Note globale', 'TAVELURE', 'Rendement', 'Vigueur', 'Taux de sucre'], array_values($cCriterion->makeArray(fn(Criterion $e) => $e['overall'] ? 'Note globale' : $e['name'])), 'dans l\'ordre de la liste, la tavelure déjà portée passée');
		$this->assertEquals([0, 1, 2, 3, 4], array_values($cCriterion->getColumn('position')));

		$eCriterionSugar = $cCriterion->find(fn(Criterion $e) => $e['name'] === 'Taux de sucre')->first();
		$this->assertEquals('°Brix', $eCriterionSugar['unit']);
		$this->assertTrue($eCriterionSugar['hasNote'], 'le taux de sucre demande comment il a été mesuré');
		$this->assertTrue($eCriterionSugar->isSugar());
		$this->assertTrue($eCriterionSugar['reference']->empty(), 'un critère proposé n\'est pas un critère commun');

		$eCriterionVigour = $cCriterion->find(fn(Criterion $e) => $e['name'] === 'Vigueur')->first();
		$this->assertEquals(['Faible', 'Moyenne', 'Forte'], array_values($eCriterionVigour['cCriterionChoice']->getColumn('name')), 'les choix dans leur ordre');

		$this->assertEquals(Criterion::PLANT, $cCriterion->find(fn(Criterion $e) => $e['name'] === 'Rendement')->first()['yieldBasis']);

		$fw = new \FailWatch();
		$this->assertEquals(0, CriterionLib::createProposed($eTrial, ['scab']));
		$this->assertTrue($fw->has('Criterion::proposed.carried'), 'un critère déjà porté ne s\'ajoute pas deux fois');

		$fw = new \FailWatch();
		CriterionLib::createProposed($eTrial, []);
		$this->assertTrue($fw->has('Criterion::proposed.empty'), 'rien de coché');

		// Dix places restent : onze cochés sont refusés en bloc.
		$keys = array_slice(array_keys(CriterionLib::getProposed(TrialLib::getById($eTrial['id']), $cCriterion)), 0, TrialSetting::CRITERIA_MAX - $cCriterion->count() + 1);

		$fw = new \FailWatch();
		$this->assertEquals(0, CriterionLib::createProposed($eTrial, $keys));
		$this->assertTrue($fw->has('Criterion::proposed.max'), 'le plafond refuse le lot entier');
		$this->assertEquals(5, CriterionLib::getByTrial($eTrial)->count(), 'rien n\'est écrit');

		$fw = new \FailWatch();
		$this->assertEquals(10, CriterionLib::createProposed($eTrial, array_slice($keys, 0, 10)));
		$this->assertEquals(TrialSetting::CRITERIA_MAX, CriterionLib::getByTrial($eTrial)->count(), 'les dix places se remplissent');

		$fw = new \FailWatch();
		CriterionLib::createProposed($eTrial, ['photos']);
		$this->assertTrue($fw->has('Criterion::proposed.max'), 'plus de place');

	}

	// La collation du UNIQUE confond « ß » et « ss », que toFqn() distingue : la base juge, sans exception.
	public function testCreateProposedCollation(): void {

		$cPlant = \reference\PlantLib::getByFqns(['cerise']);

		if($this->assertDecorPresent($cPlant->count() === 1, 'la cerise au référentiel') === FALSE) {
			return;
		}

		$eTrial = $this->createTrial($cPlant->first());

		$this->assertTrue($this->createCriterion($eTrial, ['type' => Criterion::RATING, 'name' => 'Puceronß'])->ok());

		$fw = new \FailWatch();
		$this->assertEquals(1, CriterionLib::createProposed($eTrial, ['aphids', 'cracking']));
		$this->assertTrue($fw->ok(), 'lu : '.json_encode($fw->get()));

		$names = CriterionLib::getByTrial($eTrial)->getColumn('name');
		$this->assertTrue(in_array('Éclatement des fruits', $names, TRUE), 'l\'autre critère coché s\'ajoute');
		$this->assertFalse(in_array('Pucerons', $names, TRUE), 'le nom que la base confond est passé');

	}

	public function testRights(): void {

		$eTrial = $this->createTrial();

		$eCriterionNew = new Criterion(['trial' => TrialLib::getById($eTrial['id']), 'overall' => FALSE]);

		$this->assertTrue($eCriterionNew->canCreate() and $eCriterionNew->acceptCreate(), 'l\'équipe ajoute');

		foreach([$this->eUserMember, $this->eUserOther, $this->eUserOutside] as $eUser) {
			$this->setUser($eUser);
			$this->assertFalse($eCriterionNew->canCreate(), 'seule l\'équipe du groupe ajoute');
		}

	}

}
?>
