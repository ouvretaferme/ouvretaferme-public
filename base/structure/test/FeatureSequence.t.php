<?php
namespace structure;

require_once __DIR__.'/PageReplayFixture.php';

/**
 * Les itinéraires techniques s'allument sous la production, depuis la page Fonctionnalités : une structure neuve les a
 * éteints, et éteindre la production ne réécrit pas le réglage.
 *
 * Lancement : dev/test package=structure file=FeatureSequence
 */
class FeatureSequenceTest extends \dev\TransactionTest {

	use PageReplayFixture;

	protected Structure $eStructure;

	protected function getTransactionModel(): \ModuleModel {
		return new FeatureModel();
	}

	public function init(): void {

		$this->eStructure = StructureLib::getById(FixtureLib::F1);

		FixtureLib::connect($this->eStructure, migrate: TRUE);

	}

	public function setUp(): void {

		parent::setUp();

		FeatureLib::forget($this->eStructure);

	}

	/** Le rollback ne défait pas la mémoïsation de `conf()`, qui garde ce qu'elle a lu dans la transaction. */
	public function tearDown(): void {

		parent::tearDown();

		FeatureLib::forget($this->eStructure);

	}

	private function setFeature(string $feature, bool $value): void {

		FeatureLib::updateFeature($this->eStructure, $feature, $value);
		FeatureLib::forget($this->eStructure);

	}

	/** Les refus que `build()` pose sur la colonne des itinéraires, lue et construite comme la page le fait. */
	private function build(bool $value): array {

		$e = FeatureLib::readByStructure($this->eStructure);
		$e['structure'] = StructureLib::getById($this->eStructure['id']);

		$fw = new \FailWatch();

		$e->build(['sequence'], ['sequence' => $value ? '1' : '0']);

		return array_column($fw->get(), 1);

	}

	private function connect(string $email): void {

		\user\ConnectionLib::setOnline(\user\User::model()->select(\user\User::getSelection())->whereEmail($email)->get());
		MemberLib::clearCache();

	}

	private function post(string $route, array $input): \Throwable {

		$eUserOnline = \user\ConnectionLib::getOnline();

		try {
			return $this->replayPost($route, $input);
		} finally {
			\user\ConnectionLib::setOnline($eUserOnline);
			MemberLib::clearCache();
			FeatureLib::forget($this->eStructure);
		}

	}

	public function testSequenceNeedsProduction(): void {

		$this->setFeature('sequence', FALSE);

		$this->assertEquals([], $this->build(TRUE), 'les itinéraires ne s\'allument pas sous la production');

		$this->setFeature('production', FALSE);

		$this->assertEquals(['Feature::sequence.production'], $this->build(TRUE), 'les itinéraires s\'allument production éteinte');
		$this->assertEquals([], $this->build(FALSE), 'les itinéraires ne s\'éteignent plus production éteinte');

	}

	public function testNewStructureStartsWithoutThem(): void {

		Feature::model()->whereStructure($this->eStructure)->delete();

		FeatureLib::createForStructure(StructureLib::getById($this->eStructure['id']));

		$this->assertFalse(FeatureLib::readByStructure($this->eStructure)['sequence'], 'une structure neuve a les itinéraires allumés');

	}

	public function testProductionOffKeepsTheSetting(): void {

		$this->connect('decor.f1.admin@example.org');

		foreach([TRUE, FALSE] as $value) {

			$this->setFeature('production', TRUE);
			$this->setFeature('sequence', $value);

			$eFeature = FeatureLib::readByStructure($this->eStructure);

			$this->assertEquals(\RedirectAction::class, get_class($this->post('structure/feature:doUpdateProduction', ['id' => $eFeature['id'], 'production' => '0'])), 'la production ne s\'éteint pas');
			$this->assertEquals($value, FeatureLib::readByStructure($this->eStructure)['sequence'], 'le réglage est réécrit à l\'extinction');

			$this->assertEquals(\RedirectAction::class, get_class($this->post('structure/feature:doUpdateProduction', ['id' => $eFeature['id'], 'production' => '1'])), 'la production ne se rallume pas');
			$this->assertEquals($value, FeatureLib::readByStructure($this->eStructure)['sequence'], 'le réglage est réécrit au rallumage');

		}

	}

	public function testTheSwitchNeedsManagement(): void {

		$this->setFeature('sequence', FALSE);

		$eFeature = FeatureLib::readByStructure($this->eStructure);

		$this->connect('decor.f1.planning@example.org');

		$this->assertTrue($this->post('structure/feature:doUpdateSequence', ['id' => $eFeature['id'], 'sequence' => '1']) instanceof \NotAllowedAction, 'un membre sans gestion allume les itinéraires');
		$this->assertFalse(FeatureLib::readByStructure($this->eStructure)['sequence'], 'le refus a écrit');

		$this->connect('decor.f1.admin@example.org');

		$this->assertTrue($this->post('structure/feature:doUpdateSequence', ['id' => $eFeature['id'], 'sequence' => '1']) instanceof \RedirectAction, 'qui gère la structure n\'allume pas les itinéraires');
		$this->assertTrue(FeatureLib::readByStructure($this->eStructure)['sequence'], 'rien n\'est écrit');

	}

	/** La confirmation que porte un interrupteur de la page, NULL quand il n'en porte pas. */
	private function getSwitch(string $property): string {

		$h = new FeatureUi()->getFeatures(StructureLib::getById($this->eStructure['id']), FALSE, TRUE);

		preg_match('/<button[^>]*post-'.$property.'="[01]"[^>]*>/', $h, $match);

		return $match[0] ?? '';

	}

	private function getConfirm(string $switch): ?string {

		return preg_match('/data-confirm="([^"]*)"/', $switch, $match) ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5) : NULL;

	}

	public function testTheConfirmationNamesWhatGoesAway(): void {

		$end = ' Les données déjà saisies sont conservées et reviendront si vous rallumez la production. Éteindre la production ?';

		$cases = [
			[TRUE, TRUE, TRUE, "Les itinéraires techniques, le temps de travail et la RH non plus."],
			[TRUE, TRUE, FALSE, "Les itinéraires techniques et le temps de travail non plus."],
			[TRUE, FALSE, TRUE, "Les itinéraires techniques et la RH non plus."],
			[TRUE, FALSE, FALSE, "Les itinéraires techniques non plus."],
			[FALSE, TRUE, TRUE, "Le temps de travail et la RH non plus."],
			[FALSE, TRUE, FALSE, "Le temps de travail non plus."],
			[FALSE, FALSE, TRUE, "La RH non plus."],
			[FALSE, FALSE, FALSE, NULL],
		];

		foreach($cases as [$sequence, $time, $hr, $dependent]) {

			$this->setFeature('sequence', $sequence);
			$this->setFeature('time', $time);
			$this->setFeature('hasHr', $hr);

			$expected = 'La production ne sera plus affichée.'.($dependent === NULL ? '' : ' '.$dependent).$end;

			$this->assertEquals($expected, $this->getConfirm($this->getSwitch('production')), 'confirmation de la production, '.var_export([$sequence, $time, $hr], TRUE));

		}

		$this->setFeature('sequence', TRUE);
		$this->assertEquals('Les itinéraires techniques ne seront plus affichés. Les interventions de vos séries ne changent pas. Les itinéraires déjà créés sont conservés et reviendront si vous rallumez les itinéraires techniques. Éteindre les itinéraires techniques ?', $this->getConfirm($this->getSwitch('sequence')), 'confirmation des itinéraires');

		$this->setFeature('sequence', FALSE);
		$this->assertEquals(NULL, $this->getConfirm($this->getSwitch('sequence')), 'allumer demande une confirmation');

	}

	public function testTheCardIsLockedWithoutProduction(): void {

		$this->setFeature('sequence', TRUE);

		$switch = $this->getSwitch('sequence');
		$this->assertTrue(str_contains($switch, 'post-sequence="0"'), 'allumé, l\'interrupteur n\'éteint pas');
		$this->assertFalse(str_contains($switch, 'disabled'), 'production allumée, l\'interrupteur est verrouillé');

		$this->setFeature('production', FALSE);

		$switch = $this->getSwitch('sequence');
		$this->assertTrue(str_contains($switch, 'disabled'), 'production éteinte, l\'interrupteur reste ouvert');
		$this->assertTrue(str_contains($switch, 'post-sequence="1"'), 'production éteinte, l\'interrupteur se montre allumé');
		$this->assertEquals(NULL, $this->getConfirm($switch), 'production éteinte, l\'interrupteur demande une confirmation');
		$this->assertTrue(str_contains(new FeatureUi()->getFeatures(StructureLib::getById($this->eStructure['id']), FALSE, TRUE), \util\FormUi::info('Activez d\'abord la production pour activer les itinéraires techniques.')), 'la raison du verrou n\'est pas dite');

	}

}
?>
