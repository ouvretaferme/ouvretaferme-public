<?php
namespace sequence;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';
require_once __DIR__.'/RelativeScreenFixture.php';

/**
 * Le lien sous la semaine d'une intervention d'itinéraire technique (`FlowUi::getRelativeField()`) : un nombre de semaines
 * avant ou après une plantation ou un semis direct remplit la semaine et l'année du formulaire, que l'itinéraire écrit
 * comme si elles avaient été choisies.
 *
 * Les formulaires sont ceux que rendent les pages, joués sous node. Leur dessin se juge dans Chrome.
 *
 * Lancement : dev/test package=sequence file=FlowRelative
 */
class FlowRelativeTest extends \series\SeriesFixtureTest {

	use \structure\PageReplayFixture;
	use RelativeScreenFixture;

	protected function getTransactionModel(): \ModuleModel {
		return new SequenceModel();
	}

	private function requireActions(): bool {

		return (
			$this->requireMember() and
			$this->requireAction(ACTION_PLANTATION) and
			$this->requireAction(ACTION_SEMIS_DIRECT) and
			$this->requireAction(ACTION_SEMIS_PEPINIERE) and
			$this->requireAction(ACTION_FERTILISATION)
		);

	}

	/** Une implantation répétée compte, une pépinière, une fertilisation ou l'intervention elle-même non. */
	public function testTheImplantationsOfASequence(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		$eSequence = $this->createSequence();
		$cCrop = $this->getCrops($eSequence);

		$eFlowPlantation = $this->createFlow($eSequence, $cCrop->first(), ACTION_PLANTATION, 20);
		$eFlowSowing = $this->createRepeated($eSequence, $cCrop->last(), ACTION_SEMIS_DIRECT, 10, 14);
		$eFlowNursery = $this->createFlow($eSequence, $cCrop->first(), ACTION_SEMIS_PEPINIERE, 12);
		$this->createFlow($eSequence, $cCrop->first(), ACTION_FERTILISATION, 18);
		$eSequenceOther = $this->createSequence();
		$this->createFlow($eSequenceOther, $this->getCrops($eSequenceOther)->first(), ACTION_PLANTATION, 21);

		$getIds = function(\Collection $cFlow): array {
			$ids = $cFlow->getIds();
			sort($ids);
			return $ids;
		};

		$this->assertEquals([$eFlowPlantation['id'], $eFlowSowing['id']], $getIds($this->open('create', ['sequence' => $eSequence['id']])->cFlowImplantation), 'une intervention neuve');
		$this->assertEquals([$eFlowPlantation['id'], $eFlowSowing['id']], $getIds($this->open('update', ['id' => $eFlowNursery['id']])->cFlowImplantation), 'une intervention modifiée');
		$this->assertEquals([$eFlowSowing['id']], $getIds($this->open('update', ['id' => $eFlowPlantation['id']])->cFlowImplantation), 'la plantation modifiée');

	}

	/** Un itinéraire annuel va de l'année N-1 à l'année N+1, de 52 semaines chacune. */
	public function testTheGapOfAnAnnualSequence(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		$cases = [
			[4, 'after', '24', '0', FALSE],
			[32, 'after', '52', '0', FALSE],
			[33, 'after', '1', '1', FALSE],
			[84, 'after', '52', '1', FALSE],
			[85, 'after', '', '0', TRUE],
			[0, 'before', '20', '0', FALSE],
			[20, 'before', '52', '-1', FALSE],
			[71, 'before', '1', '-1', FALSE],
			[72, 'before', '', '0', TRUE],
			[951400, 'after', '', '0', TRUE],
			[20000000, 'after', '', '0', TRUE],
		];

		$this->assertGaps($cases, $this->playCreate($this->createPlanted(), $this->getGapsScenario($cases)));

	}

	/** Une intervention d'une saison pérenne reste dans son année, qu'aucun champ ne porte. */
	public function testTheGapOfAPerennialSequence(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		$cases = [
			[32, 'after', '52', NULL, FALSE],
			[33, 'after', '', NULL, TRUE],
			[19, 'before', '1', NULL, FALSE],
			[20, 'before', '', NULL, TRUE],
		];

		$eSequence = $this->createPlanted();
		Sequence::model()->update($eSequence, ['cycle' => Sequence::PERENNIAL, 'perennialLifetime' => 3]);
		Flow::model()->whereSequence($eSequence)->update(['yearOnly' => NULL, 'seasonStart' => 1]);

		$this->assertGaps($cases, $this->playCreate($eSequence, $this->getGapsScenario($cases)));

	}

	private function getGapsScenario(array $cases): string {

		return '
			const parent = get("#flow-period-only");
			const outside = parent.querySelector("[data-sequence-relative]").dataset.outside;
			openRelative(parent);
			return '.json_encode($cases).'.map(([weeks, side]) => {
				setGap(weeks, side, parent);
				return [...getSent("weekOnlyWeek", "yearOnly"), isRefused(parent), getRefusal(parent) === outside];
			});
		';

	}

	private function assertGaps(array $cases, ?array $sent): void {
		$this->assertEquals(array_map(fn(array $case) => [...array_slice($case, 2), end($case)], $cases), $sent, 'la semaine et l\'année de chaque écart, l\'envoi retenu et le refus dit, un écart refusé ne laissant aucune semaine');
	}

	/** Un écart refusé ou effacé rend la semaine et l'année d'avant l'ouverture, et non celles du nombre à moitié tapé. */
	public function testARefusedGapGivesTheWeekBack(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		$eSequence = $this->createPlanted();
		$eFlow = $this->createFlow($eSequence, $this->getCrops($eSequence)->first(), ACTION_SEMIS_PEPINIERE, 12);
		Flow::model()->update($eFlow, ['weekOnly' => 5, 'yearOnly' => 1]);

		$this->assertEquals([
			['35', '0', FALSE],
			['5', '1', TRUE],
			['35', '0', FALSE],
			['5', '1', FALSE],
			['20', '0', FALSE],
			['5', '1', TRUE],
			['5', '1', FALSE]
		], $this->playUpdate($eFlow, '
			const parent = get("#flow-period-only");
			const read = () => [...getSent("weekOnlyWeek", "yearOnly"), getRefusal(parent) !== null];
			openRelative(parent);
			const seen = ["15", "150", "15", "", "0", "-3"].map(weeks => {
				setGap(weeks, "after", parent);
				return read();
			});
			openRelative(parent);
			return [...seen, read()];
		'), '15 semaines, 150, 15 de nouveau, rien, 0, un nombre négatif, puis le tiroir refermé');

	}

	/** Le tiroir s'ouvre sur l'écart de la semaine et de l'année choisies, ou vide sur une intervention sans semaine. */
	public function testItOpensOnTheChosenWeek(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		$eSequence = $this->createPlanted();
		$eFlow = $this->createFlow($eSequence, $this->getCrops($eSequence)->first(), ACTION_SEMIS_PEPINIERE, 12);

		$scenario = '
			const parent = get("#flow-period-only");
			const seen = [getGap(parent), isRefused(parent)];
			openRelative(parent);
			return [...seen, getGap(parent), isRefused(parent), getSent("weekOnlyWeek", "yearOnly")];
		';

		$this->assertEquals([NULL, FALSE, ['8', 'before'], FALSE, ['12', '0']], $this->playUpdate($eFlow, $scenario), 'en semaine 12 de la même année');

		Flow::model()->update($eFlow, ['weekOnly' => 5, 'yearOnly' => 1]);
		$this->assertEquals([NULL, FALSE, ['37', 'after'], FALSE, ['5', '1']], $this->playUpdate($eFlow, $scenario), 'en semaine 5 de l\'année suivante');

		$this->assertEquals([NULL, FALSE, ['', 'after'], TRUE, ['', '0']], $this->playCreate($eSequence, $scenario), 'sans semaine');

	}

	/** La semaine ou l'année choisies autrement referment le tiroir, dont l'écart serait faux et retiendrait l'envoi. */
	public function testAnotherWeekClosesIt(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		foreach([
			'la semaine' => 'press(parent.querySelector(".field-week-line"));',
			'l\'année' => 'choose(parent.querySelector("[name=yearOnly]"), "1");',
			'une répétition' => 'press(get("a[data-action=flow-period-interval]"));',
			'le lien' => 'openRelative(parent);'
		] as $case => $gesture) {

			$this->assertEquals([TRUE, NULL, FALSE], $this->playCreate($this->createPlanted(), '
				const parent = get("#flow-period-only");
				openRelative(parent);
				const seen = [isRefused(parent)];
				'.$gesture.'
				return [...seen, getGap(parent), isRefused(parent)];
			'), $case);

		}

	}

	/** D'une intervention répétée, l'écart donne la première semaine, et choisir la dernière ne referme rien. */
	public function testTheGapGivesTheStartOfARepetition(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		$this->assertEquals([['22', '0', '', '0'], ['22', '0', '', '1'], ['2', 'after']], $this->playCreate($this->createPlanted(), '
			press(get("a[data-action=flow-period-interval]"));
			const parent = get("#flow-period-interval");
			const read = () => getSent("weekStartWeek", "yearStart", "weekStopWeek", "yearStop");
			openRelative(parent);
			setGap("2", "after", parent);
			const seen = [read()];
			press(parent.querySelectorAll(".field-week-line")[1]);
			choose(parent.querySelector("[name=yearStop]"), "1");
			return [...seen, read(), getGap(parent)];
		'));

	}

	/** D'une implantation répétée, l'écart se compte depuis sa première semaine. */
	public function testTheGapFromARepeatedImplantation(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		$eSequence = $this->createSequence(1);
		$this->createRepeated($eSequence, $this->getCrops($eSequence)->first(), ACTION_SEMIS_DIRECT, 10, 14);

		$this->assertEquals(['13', '0'], $this->playCreate($eSequence, '
			const parent = get("#flow-period-only");
			openRelative(parent);
			setGap("3", "after", parent);
			return getSent("weekOnlyWeek", "yearOnly");
		'));

	}

	/** Le formulaire rempli par un écart s'enregistre avec la semaine et l'année où il mène, et rien de l'écart. */
	public function testTheGapIsSaved(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		$eSequence = $this->createPlanted();

		$input = $this->playCreate($eSequence, '
			const parent = get("#flow-period-only");
			openRelative(parent);
			setGap("40", "after", parent);
			return run(get("form"), "return Object.fromEntries(new FormData(this));");
		');

		$thrown = $this->replayPage('sequence/flow', 'doCreate', 'POST', $this->getMember(), ['action' => $this->getAction(ACTION_FERTILISATION)['id']] + $input);

		$this->assertTrue($thrown instanceof \ReloadAction or $thrown instanceof \ViewAction, 'l\'enregistrement est refusé : '.$this->describeThrown($thrown));

		$cFlow = Flow::model()
			->select(['weekOnly', 'yearOnly', 'weekStart'])
			->whereSequence($eSequence)
			->whereAction($this->getAction(ACTION_FERTILISATION))
			->getCollection();

		$this->assertEquals([1, 8, 1, NULL], [$cFlow->count(), ...array_values($cFlow->first()->extracts(['weekOnly', 'yearOnly', 'weekStart']))]);

	}

	/** La semaine où mène l'écart dit ce qui est en place : le matériel à retirer se redemande pour elle. */
	public function testTheGapAsksWhatIsInPlace(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		$eSequence = $this->createPlanted();
		$eFlow = $this->createFlow($eSequence, $this->getCrops($eSequence)->first(), ACTION_FERTILISATION, 22);

		$this->assertEquals(['/sequence/flow:getFields', (string)$eFlow['id'], (string)$eFlow['action']['id'], '8', '1'], $this->playUpdate($eFlow, '
			const parent = get("#flow-period-only");
			openRelative(parent);
			setGap("40", "after", parent);
			const {url, body} = requests.at(-1);
			return [url, ...["id", "action", "week", "year"].map(name => body.get(name))];
		'));

	}

	/** Sans plantation ni semis direct, il n'y a rien d'où compter. */
	public function testNothingToCountFrom(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		$eSequence = $this->createSequence(1);
		$this->createFlow($eSequence, $this->getCrops($eSequence)->first(), ACTION_SEMIS_PEPINIERE, 12);

		$this->assertEquals([0], $this->playCreate($eSequence, 'return [document.querySelectorAll("[data-sequence-relative]").length];'));

	}

	/** « La plantation » se dit d'une seule : entre deux, ou de l'autre que celle qu'on modifie, la liste les nomme. */
	public function testAnAmbiguousPlantationIsListed(): void {

		if($this->requireActions() === FALSE) {
			return;
		}

		$eSequence = $this->createSequence();
		$cCrop = $this->getCrops($eSequence);

		$eFlowPlantation = $this->createFlow($eSequence, $cCrop->first(), ACTION_PLANTATION, 20);
		$eFlowNursery = $this->createFlow($eSequence, $cCrop->first(), ACTION_SEMIS_PEPINIERE, 12);

		$scenario = '
			const parent = get("#flow-period-only");
			return [parent.querySelectorAll("[data-sequence-relative-from] option").length, parent.querySelector("a[data-action=flow-relative]").textContent];
		';

		[$countSingle, $linkSingle] = $this->playUpdate($eFlowNursery, $scenario);

		$this->createFlow($eSequence, $cCrop->last(), ACTION_PLANTATION, 30);

		[$countSeveral, $linkSeveral] = $this->playUpdate($eFlowNursery, $scenario);
		[$countOther, $linkOther] = $this->playUpdate($eFlowPlantation, $scenario);

		$this->assertEquals([0, 2, 1], [$countSingle, $countSeveral, $countOther], 'les implantations listées depuis un semis en pépinière, avant et après la seconde plantation, puis depuis la première plantation');
		$this->assertTrue($linkSingle !== $linkSeveral, 'le lien nomme la plantation quand il y en a deux');
		$this->assertEquals($linkSeveral, $linkOther, 'le lien nomme la plantation quand il s\'agit de l\'autre');

	}

	/** Un itinéraire d'une production, plantée en semaine 20 de l'année N. */
	private function createPlanted(): Sequence {

		$eSequence = $this->createSequence(1);
		$this->createFlow($eSequence, $this->getCrops($eSequence)->first(), ACTION_PLANTATION, 20);

		return $eSequence;

	}

	private function createRepeated(Sequence $eSequence, Crop $eCrop, string $actionFqn, int $weekStart, int $weekStop): Flow {

		$eFlow = $this->createFlow($eSequence, $eCrop, $actionFqn, $weekStart);

		Flow::model()->update($eFlow, [
			'weekOnly' => NULL, 'yearOnly' => NULL,
			'weekStart' => $weekStart, 'yearStart' => 0,
			'weekStop' => $weekStop, 'yearStop' => 0,
			'frequency' => Flow::W1
		]);

		return $eFlow;

	}

	private function open(string $name, array $input): \stdClass {

		$thrown = $this->replayPage('sequence/flow', $name, 'GET', $this->getMember(), $input + ['structure' => $this->eStructure['id']]);

		$this->assertTrue($thrown instanceof \ViewAction, 'la page '.$name.' ne s\'ouvre pas : '.$this->describeThrown($thrown));

		return new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

	}

	private function playCreate(Sequence $eSequence, string $scenario): ?array {

		$data = $this->open('create', ['sequence' => $eSequence['id']]);

		return $this->play(new FlowUi()->create($data->e, $data->cAction, $data->cFlowImplantation), $scenario);

	}

	private function playUpdate(Flow $eFlow, string $scenario): ?array {

		$data = $this->open('update', ['id' => $eFlow['id']]);

		return $this->play(new FlowUi()->update($data->eSequence, $data->e, $data->cAction, $data->cFlowImplantation), $scenario);

	}

	private function play(\Panel $panel, string $scenario): ?array {
		return $this->playRelative(['production/work/static/js/tool.js', 'crop/sequence/static/js/flow.js'], $panel->dialogOpen.$panel->body.$panel->dialogClose, [], $scenario);
	}

}
?>
