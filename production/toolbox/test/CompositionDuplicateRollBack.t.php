<?php
namespace toolbox;

/**
 * Deux tailles du même nom dans un seul envoi (lot r40) : le contrôle `CompositionFormula::name.duplicate`
 * compare chaque taille à la base, où aucune des deux ne porte encore ce nom, et c'est l'unicité
 * `(plan, name)` du schéma qui refuse la seconde. Le départ (`CompositionPlanLib::create()`) et
 * « Modifier les paniers » (`CompositionFormulaLib::updateByPlan()`) ont alors déjà écrit, et annulent
 * tout par `rollBack()` avant de lever le refus.
 *
 * Ce que le cas a écrit avant l'envoi survit à ce `rollBack()` (`openTestTransaction()`,
 * `framework/core/Module.php`) : chaque cas vérifie que plus aucune transaction n'est ouverte, puis que la
 * structure n'a toujours pas de plan, ou que ses tailles sont celles d'avant l'envoi.
 *
 * Lancement : dev/test package=toolbox file=CompositionDuplicateRollBack
 */
class CompositionDuplicateRollBackTest extends CompositionDuplicateFixtureTest {

	/**
	 * Le départ avec deux tailles du même nom n'écrit rien : ni plan, ni taille, ni espèce.
	 */
	public function testStartWritesNothing(): void {

		$eStructure = $this->getStructureWithoutPlan();

		$eCompositionPlan = CompositionPlanLib::getForStart($eStructure, 2026);
		$eCompositionPlan['weeks'] = range(10, 40);
		$eCompositionPlan['reference'] = CompositionPlan::COMMUNITY;
		$eCompositionPlan['climate'] = NULL;
		$eCompositionPlan['cCompositionFormula']->first()->merge(['name' => 'Le panier', 'price' => 18.0, 'baskets' => 10]);
		$eCompositionPlan['cCompositionFormula'][] = new CompositionFormula(['name' => 'Le panier', 'price' => 30.0, 'baskets' => 5]);

		$this->assertEquals(['CompositionFormula::name.duplicate'], $this->getFails(fn() => CompositionPlanLib::create($eCompositionPlan)), 'le départ lève le refus du contrôle');
		$this->assertFalse(CompositionPlan::model()->inTransaction(), 'le refus a annulé sa transaction');
		$this->assertTrue(CompositionPlanLib::getByStructure($eStructure)->empty(), 'aucun plan ne reste de l\'envoi refusé');

	}

	/**
	 * « Modifier les paniers » qui donne le même nom neuf à deux tailles ne garde rien de l'envoi : la
	 * première, déjà renommée quand la base refuse la seconde, est annulée avec elle.
	 */
	public function testSettingsWritesNothing(): void {

		$eCompositionPlan = $this->createStarted();

		CompositionFormulaLib::add($this->getFormula($eCompositionPlan, 'Le grand panier', 30.0));

		$cCompositionFormula = CompositionFormulaLib::getByPlan($eCompositionPlan);
		$cCompositionFormula->setColumn('plan', $eCompositionPlan);

		$this->assertEquals(2, $cCompositionFormula->count(), 'deux tailles à renommer : le cas est monté');

		$before = $this->readFormulas($eCompositionPlan);

		// Les noms se posent sans `build()` : chacun y passerait, « Le panier commun » n'étant porté par
		// aucune taille en base, et c'est l'écriture des deux qu'on éprouve.
		$cCompositionFormula->setColumn('name', 'Le panier commun');

		$this->assertEquals(['CompositionFormula::name.duplicate'], $this->getFails(fn() => CompositionFormulaLib::updateByPlan($eCompositionPlan, $cCompositionFormula)), 'l\'envoi lève le refus du contrôle');
		$this->assertFalse(CompositionFormula::model()->inTransaction(), 'le refus a annulé sa transaction');
		$this->assertEquals($before, $this->readFormulas($eCompositionPlan), 'la première taille garde son nom, la seconde ayant été refusée');

	}

	/**
	 * « Modifier les paniers » qui fait d'une taille la base d'une autre et lui donne une base dans le même envoi ne
	 * garde rien : chaque taille passe `base.chain` contre la base, où aucune n'a encore de base, et la chaîne se
	 * rejuge sur l'état écrit (décidé le 2026-12-18).
	 */
	public function testSettingsChainWritesNothing(): void {

		$eCompositionPlan = $this->createStarted();

		CompositionFormulaLib::add($this->getFormula($eCompositionPlan, 'Le moyen panier', 30.0));
		CompositionFormulaLib::add($this->getFormula($eCompositionPlan, 'Le grand panier', 40.0));

		$cCompositionFormula = CompositionFormulaLib::getByPlan($eCompositionPlan);
		$cCompositionFormula->setColumn('plan', $eCompositionPlan);

		$this->assertEquals(3, $cCompositionFormula->count(), 'trois tailles à enchaîner : le cas est monté');

		$before = $this->readFormulas($eCompositionPlan);

		[$compositionFormulaSmallId, $compositionFormulaMediumId, $compositionFormulaLargeId] = $cCompositionFormula->getIds();

		// Les bases se posent sans `build()` : chacune y passerait, aucune taille n'ayant de base en base, et c'est
		// l'écriture des deux qu'on éprouve.
		$cCompositionFormula[$compositionFormulaMediumId]['base'] = new CompositionFormula(['id' => $compositionFormulaSmallId]);
		$cCompositionFormula[$compositionFormulaLargeId]['base'] = new CompositionFormula(['id' => $compositionFormulaMediumId]);

		$this->assertEquals(['CompositionFormula::base.chain'], $this->getFails(fn() => CompositionFormulaLib::updateByPlan($eCompositionPlan, $cCompositionFormula)), 'l\'envoi lève le refus de la chaîne');
		$this->assertFalse(CompositionFormula::model()->inTransaction(), 'le refus a annulé sa transaction');
		$this->assertEquals($before, $this->readFormulas($eCompositionPlan), 'aucune base ne reste de l\'envoi refusé');

	}

	/** Le nom et la base de chaque taille du plan, dans l'ordre de leur création. */
	private function readFormulas(CompositionPlan $eCompositionPlan): array {

		return CompositionFormula::model()
			->select(['name', 'base'])
			->wherePlan($eCompositionPlan)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->makeArray(fn(CompositionFormula $eCompositionFormula) => [$eCompositionFormula['name'], $eCompositionFormula['base']['id'] ?? NULL]);

	}

	/**
	 * Les refus que porte la `FailAction` levée par `$call`, `[]` quand rien n'est levé.
	 */
	private function getFails(\Closure $call): array {

		try {
			$call();
		} catch(\FailAction $action) {

			$fail = new \ReflectionProperty(\FailAction::class, 'fail')->getValue($action);

			// Le refus est porté par son nom complet, `toolbox\CompositionFormula::name.duplicate`.
			return [substr($fail, strlen(__NAMESPACE__) + 1)];

		}

		return [];

	}

}
?>
