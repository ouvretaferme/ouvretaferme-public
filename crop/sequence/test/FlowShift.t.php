<?php
namespace sequence;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Décaler plusieurs interventions d'un itinéraire d'un seul geste : la sélection de la liste
 * (flow:doIncrementWeekCollection), une intervention avec les suivantes (flow:doIncrementWeekPlan) et l'itinéraire entier
 * (sequence:doIncrementWeek). Toutes bougent ou aucune : une seule qui sortirait des années de l'itinéraire fait refuser
 * le geste, et les autres restent à leur semaine. Chaque geste se joue par sa page.
 *
 * Lancement : dev/test package=sequence file=FlowShift
 */
class FlowShiftTest extends \series\SeriesFixtureTest {

	use \structure\PageReplayFixture;

	/** Semées semaine 20 et récoltées des semaines 30 à 34 de l'année N, fertilisées semaine 5 de l'année N + 1. */
	const WEEKS = [
		ACTION_SEMIS_DIRECT => ['weekOnly' => 20, 'yearOnly' => 0],
		ACTION_RECOLTE => ['weekStart' => 30, 'yearStart' => 0, 'weekStop' => 34, 'yearStop' => 0],
		ACTION_FERTILISATION => ['weekOnly' => 5, 'yearOnly' => 1],
	];

	/** La fertilisation passerait en semaine 31 de l'année N + 1, après la dernière semaine admise. */
	const INCREMENT_REFUSED = 26;

	protected function getTransactionModel(): \ModuleModel {
		return new SequenceModel();
	}

	public function testTheSelection(): void {

		$this->assertGesture('la sélection', function(Sequence $eSequence, \Collection $cFlow, string $increment): \Throwable {

			return $this->play('sequence/flow:doIncrementWeekCollection', [
				'ids' => $cFlow->getIds(),
				'increment' => $increment
			]);

		});

	}

	public function testWithTheFollowing(): void {

		$this->assertGesture('le semis et les suivantes', function(Sequence $eSequence, \Collection $cFlow, string $increment): \Throwable {

			return $this->play('sequence/flow:doIncrementWeekPlan', [
				'id' => $cFlow[ACTION_SEMIS_DIRECT]['id'],
				'mode' => 'following',
				'increment' => $increment
			]);

		});

	}

	public function testTheWholeSequence(): void {

		$this->assertGesture('l\'itinéraire entier', function(Sequence $eSequence, \Collection $cFlow, string $increment): \Throwable {

			return $this->play('sequence/sequence:doIncrementWeek', [
				'id' => $eSequence['id'],
				'increment' => $increment
			]);

		});

	}

	public function testTheFollowingLeaveThePreviousOnes(): void {

		[$eSequence, $cFlow] = $this->createSequenceWithFlows();

		if($eSequence->empty()) {
			return;
		}

		$thrown = $this->play('sequence/flow:doIncrementWeekPlan', [
			'id' => $cFlow[ACTION_RECOLTE]['id'],
			'mode' => 'following',
			'increment' => '2'
		]);

		$this->assertTrue($thrown instanceof \ReloadAction, 'le décalage passe : '.$this->describeThrown($thrown));

		$this->assertEquals([
			ACTION_FERTILISATION => [7, 1],
			ACTION_RECOLTE => [32, 0, 36, 0],
			ACTION_SEMIS_DIRECT => [20, 0],
		], $this->getWeeks($eSequence), 'le semis, avant la récolte, reste à sa semaine');

	}

	/** Au-delà de SequenceSetting::SHIFT_MAX, que le champ du formulaire retient dans le navigateur seulement. */
	public function testTheSelectionRefusesTooManyWeeks(): void {

		foreach(['30', '-30'] as $increment) {

			[$eSequence, $cFlow] = $this->createSequenceWithFlows();

			if($eSequence->empty()) {
				return;
			}

			$weeks = $this->getWeeks($eSequence);

			$thrown = $this->play('sequence/flow:doIncrementWeekCollection', [
				'ids' => $cFlow->getIds(),
				'increment' => $increment
			]);

			$this->assertRefused($thrown, 'Flow::increment.check', 'la sélection, '.$increment.' semaines');
			$this->assertEquals($weeks, $this->getWeeks($eSequence), 'la sélection, '.$increment.' semaines : rien ne bouge');

		}

	}

	private function assertGesture(string $label, \Closure $gesture): void {

		[$eSequence, $cFlow] = $this->createSequenceWithFlows();

		if($eSequence->empty()) {
			return;
		}

		$weeks = $this->getWeeks($eSequence);

		$this->assertEquals(20, $this->getStartWeek($eSequence), 'témoin : la production démarre à son semis');

		$this->assertRefused($gesture($eSequence, $cFlow, (string)self::INCREMENT_REFUSED), 'Flow::weekTooLateAnnual', $label);
		$this->assertEquals($weeks, $this->getWeeks($eSequence), $label.', refus : aucune intervention ne bouge');
		$this->assertEquals(20, $this->getStartWeek($eSequence), $label.', refus : la production garde son départ');

		$thrown = $gesture($eSequence, $cFlow, '2');

		$this->assertTrue($thrown instanceof \ReloadAction, $label.', deux semaines : '.$this->describeThrown($thrown));

		$this->assertEquals([
			ACTION_FERTILISATION => [7, 1],
			ACTION_RECOLTE => [32, 0, 36, 0],
			ACTION_SEMIS_DIRECT => [22, 0],
		], $this->getWeeks($eSequence), $label.', deux semaines : toutes les interventions bougent');

		$this->assertEquals(22, $this->getStartWeek($eSequence), $label.', deux semaines : la production démarre à son nouveau semis');

	}

	private function assertRefused(\Throwable $thrown, string $fail, string $label): void {
		$this->assertTrue($thrown instanceof \FailAction and str_contains($this->describeThrown($thrown), $fail), $label.' se refuse par '.$fail.' : '.$this->describeThrown($thrown));
	}

	private function play(string $path, array $input): \Throwable {
		return $this->replayPage($path, NULL, 'POST', $this->getMember(), ['structure' => $this->eStructure['id']] + $input);
	}

	/**
	 * L'itinéraire et ses interventions par action. Itinéraire vide sans l'une des actions dans la structure.
	 *
	 * @return array{0: Sequence, 1: \Collection}
	 */
	private function createSequenceWithFlows(): array {

		foreach(array_keys(self::WEEKS) as $fqn) {
			if($this->requireAction($fqn) === FALSE) {
				return [new Sequence(), new \Collection()];
			}
		}

		$eSequence = new Sequence([
			'structure' => $this->eStructure,
			'name' => 'Itinéraire du décor',
			'cycle' => Sequence::ANNUAL,
			'perennialLifetime' => NULL,
			'mode' => Sequence::OPEN_FIELD,
			'use' => Sequence::BED,
			'bedWidth' => 70,
			'alleyWidth' => 50,
			'cPlant' => new \Collection([$this->createPlant()]),
		]);

		SequenceLib::create($eSequence);

		$eCrop = Crop::model()
			->select('id', 'plant')
			->whereSequence($eSequence)
			->get();

		$cFlow = new \Collection();

		foreach(self::WEEKS as $fqn => $weeks) {

			$eFlow = new Flow([
				'structure' => $this->eStructure,
				'sequence' => $eSequence,
				'crop' => $eCrop,
				'plant' => $eCrop['plant'],
				'action' => $this->getAction($fqn),
			] + $weeks);

			Flow::model()->insert($eFlow);

			$cFlow[$fqn] = $eFlow;

		}

		SequenceLib::recalculate($this->eStructure, $eSequence);

		return [$eSequence, $cFlow];

	}

	/** Les semaines relues en base, action => [semaine, année] de leur début et de leur fin. */
	private function getWeeks(Sequence $eSequence): array {

		$weeks = [];

		$cFlow = Flow::model()
			->select(['weekOnly', 'weekStart', 'weekStop', 'yearOnly', 'yearStart', 'yearStop', 'action' => ['fqn']])
			->whereSequence($eSequence)
			->getCollection();

		foreach($cFlow as $eFlow) {
			$weeks[$eFlow['action']['fqn']] = ($eFlow['weekOnly'] !== NULL) ?
				[$eFlow['weekOnly'], $eFlow['yearOnly']] :
				[$eFlow['weekStart'], $eFlow['yearStart'], $eFlow['weekStop'], $eFlow['yearStop']];
		}

		ksort($weeks);

		return $weeks;

	}

	private function getStartWeek(Sequence $eSequence): ?int {

		return Crop::model()
			->whereSequence($eSequence)
			->getValue('startWeek');

	}

}
?>
