<?php
namespace pass;

/**
 * Le package est ouvert à toutes les structures (`PassSetting::isActive()`), et une liste le borne ou le ferme
 * (`PassSetting::$structures`). Fermés, la console, une action et l'interrupteur de la fonctionnalité sont refusés à une
 * structure qui les ouvre sans cette liste.
 *
 * Isolation : la transaction de la méthode, annulée en tearDown().
 *
 * Lancement : dev/test package=pass file=Active
 */
class ActiveTest extends PassFixtureTest {

	public function testActive(): void {

		$eStructureOther = new \structure\Structure(['id' => \structure\FixtureLib::F2]);

		$read = fn(): array => array_map(PassSetting::isActive(...), [$this->eStructure, $eStructureOther, new \structure\Structure()]);

		$this->assertEquals([TRUE, TRUE, FALSE], $this->runEverywhere($read), 'ouvert à toute structure, jamais à une structure vide');
		$this->assertEquals([TRUE, FALSE, FALSE], $this->runOpen($read), 'une liste le borne à ses structures');
		$this->assertEquals([FALSE, FALSE, FALSE], $read(), 'une liste vide le ferme');

	}

	public function testConsoleRefused(): void {

		$open = fn(): \Action => $this->runPage('pass/index', '/ferme/{id}/abonnements', 'GET', ['id' => (string)$this->eStructure['id']]);

		$this->assertTrue($open() instanceof \NotExistsAction, 'fermé, la console n\'existe pas');
		$this->assertTrue($this->runEverywhere($open) instanceof \ViewAction, 'témoin : sans liste, elle s\'ouvre');

	}

	public function testActionRefused(): void {

		$offers = Offer::model()->whereStructure($this->eStructure)->count();

		$action = $this->runPage('pass/offer', 'doCreate', 'POST', [
			'structure' => (string)$this->eStructure['id'],
			'name' => 'Panier refusé',
			'type' => Offer::DATES,
			'deliveries' => '6',
			'frequency' => Offer::W1,
			'weekday' => '2',
			'price' => '30',
		]);

		$this->assertTrue($action instanceof \NotExistsAction, 'fermé, l\'action n\'existe pas');
		$this->assertEquals($offers, Offer::model()->whereStructure($this->eStructure)->count(), 'aucune offre n\'est écrite');

	}

	public function testSwitchRefused(): void {

		$this->assertTrue($this->refusesContracts(TRUE), 'fermé, allumer est refusé');
		$this->assertFalse($this->refusesContracts(FALSE), 'éteindre n\'est jamais refusé par la liste');
		$this->assertFalse($this->runEverywhere(fn() => $this->refusesContracts(TRUE)), 'sans liste, allumer n\'est pas refusé à une structure quelconque');

	}

	// `$run` sous la valeur que le produit déclare, celle de la production
	private function runEverywhere(\Closure $run): mixed {

		$structures = PassSetting::$structures;
		PassSetting::$structures = new \ReflectionProperty(PassSetting::class, 'structures')->getDefaultValue();

		try {
			return $run();
		} finally {
			PassSetting::$structures = $structures;
		}

	}

	// L'interrupteur tel que `feature:doUpdateContracts` le construit : refuse-t-il pour la liste ?
	private function refusesContracts(bool $value): bool {

		$eFeature = new \structure\Feature([
			'structure' => $this->eStructure,
		]);

		$fw = new \FailWatch();

		$eFeature->build(['hasContracts'], ['hasContracts' => $value ? '1' : '0']);

		return $fw->has('Feature::hasContracts.open');

	}

}
?>
