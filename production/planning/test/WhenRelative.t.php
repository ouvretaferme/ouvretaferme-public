<?php
namespace planning;

require_once __DIR__.'/../../../crop/sequence/test/RelativeScreenFixture.php';

/**
 * « Par rapport à… » sous « Quand » d'une intervention à faire d'une série (`TaskCreateUi::getWhen()`) : un nombre de
 * semaines avant ou après une plantation ou un semis direct donne la semaine de l'intervention, et rien d'autre ne part.
 *
 * Le composant est joué sur ce que rend l'interface. Son dessin et le focus se jugent dans Chrome.
 *
 * Lancement : dev/test package=planning file=WhenRelative
 */
class WhenRelativeTest extends HarvestFixtureTest {

	use \sequence\RelativeScreenFixture;

	private const string PLANTATION = '2026-W20';
	private const string SOWING = '2026-W25';

	private const string WEEK = '2026-W24';
	private const string CHOSEN = '2026-W21';

	public function setUp(): void {
		parent::setUp();
		$this->setClock('2026-05-04 10:00:00');
	}

	/** 2026 compte 53 semaines, 2025 en compte 52. L'intervention avait un jour, que l'écart retire et que l'ouverture garde. */
	public function testTheGapGivesTheWeek(): void {

		$cases = [
			[2, 'after', '2026-W22'],
			[0, 'after', '2026-W20'],
			[3, 'before', '2026-W17'],
			[33, 'after', '2026-W53'],
			[34, 'after', '2027-W01'],
			[20, 'before', '2025-W52'],
		];

		$sent = $this->playUpdate('
			const sent = [getSent("planned[week]", "planned[date]")];
			openRelative();
			sent.push(getSent("planned[week]", "planned[date]"));
			'.implode('', array_map(fn(array $case) => 'setGap("'.$case[0].'", "'.$case[1].'"); sent.push(getSent("planned[week]", "planned[date]"));', $cases)).'
			return [sent, isRefused()];
		', date: '2026-06-10');

		$this->assertEquals([
			[[self::WEEK, '2026-06-10'], [self::WEEK, '2026-06-10'], ...array_map(fn(array $case) => [$case[2], NULL], $cases)],
			FALSE
		], $sent, 'la semaine et le jour envoyés avant l\'ouverture, à l\'ouverture, puis pour chaque écart');

	}

	/** À la création, la semaine et le jour partent sous d'autres noms. */
	public function testTheGapGivesTheWeekOfANewTask(): void {

		$this->assertEquals([[self::WEEK, '2026-06-10'], [self::WEEK, '2026-06-10'], ['2026-W18', '']], $this->play(FALSE, '
			const sent = [getSent("when", "day")];
			openRelative();
			sent.push(getSent("when", "day"));
			setGap("2", "before");
			sent.push(getSent("when", "day"));
			return sent;
		', date: '2026-06-10'), 'la semaine et le jour envoyés avant l\'ouverture, à l\'ouverture et après l\'écart');

	}

	/** Le tiroir s'ouvre sur l'écart de la semaine choisie, sans la changer, et une semaine choisie depuis le remplace. */
	public function testItOpensOnTheChosenWeek(): void {

		$this->assertEquals([
			NULL,
			['4', 'after'], [self::WEEK],
			['18', 'before'], ['2026-W02'],
		], $this->playUpdate('
			const seen = [getGap()];
			openRelative();
			seen.push(getGap(), getSent("planned[week]"));
			select("2026-W02");
			await answer(0, answers.early);
			openRelative();
			seen.push(getGap(), getSent("planned[week]"));
			return seen;
		'));

	}

	/** Depuis « Non planifié », il n'y a pas de semaine d'où compter : l'écart est à saisir avant d'envoyer. */
	public function testItOpensEmptyOnAnUnplannedTask(): void {

		$this->assertEquals([
			[NULL], NULL, FALSE,
			FALSE, '', TRUE,
			['2026-W21'], FALSE,
			[NULL], NULL, FALSE
		], $this->playUpdate('
			const unplanned = get("[data-planning-task-create-unplanned]");
			const seen = [getSent("planned[week]"), getGap(), isRefused()];
			openRelative();
			seen.push(unplanned.checked, getGap()[0], isRefused());
			setGap("1", "after");
			seen.push(getSent("planned[week]"), isRefused());
			click(unplanned);
			seen.push(getSent("planned[week]"), getGap(), isRefused());
			return seen;
		', unplanned: TRUE), 'fermé sur « Non planifié », puis ouvert vide, rempli, et refermé en revenant sur « Non planifié »');

	}

	/** La saison de la série et ses voisines : au-delà, l'écran le dit, l'envoi est retenu et la semaine d'avant l'ouverture revient. */
	public function testAWeekOutOfTheSeasonsIsRefused(): void {

		$this->assertEquals([
			['2027-W52', FALSE, NULL], [self::WEEK, TRUE, 'outside'],
			['2025-W01', FALSE, NULL], [self::WEEK, TRUE, 'outside'],
			[self::WEEK, TRUE, NULL],
			['2026-W20', FALSE, NULL],
			[self::WEEK, TRUE, 'outside'], [self::WEEK, TRUE, 'outside']
		], $this->playUpdate('
			openRelative();
			const outside = get("[data-sequence-relative]").dataset.outside;
			return [["85", "after"], ["86", "after"], ["71", "before"], ["72", "before"], ["", "before"], ["0", "before"], ["951400", "after"], ["20000000", "after"]].map(([weeks, side]) => {
				setGap(weeks, side);
				return [...getSent("planned[week]"), isRefused(), getRefusal() === outside ? "outside" : getRefusal()];
			});
		'), 'la dernière semaine de 2027 et la suivante, la première de 2025 et la précédente, un nombre effacé, la semaine de la plantation, puis deux écarts qui sortent du calendrier');

	}

	/** « Non planifié » coché puis décoché après un écart refusé redemande la semaine d'avant l'ouverture, pas celle du nombre à moitié tapé. */
	public function testUnplannedGoesBackToTheWeekBefore(): void {

		$this->assertEquals(['2026-W40', self::WEEK], $this->playUpdate('
			const unplanned = get("[data-planning-task-create-unplanned]");
			openRelative();
			setGap("20", "after");
			const [week] = getSent("planned[week]");
			setGap("200", "after");
			click(unplanned);
			click(unplanned);
			return [week, requests[0].body.get("week")];
		'));

	}

	/** Le calendrier d'« Autre… » marque la semaine où l'écart mène, et celui d'une autre année la demandera. */
	public function testTheCalendarFollowsTheGap(): void {

		$this->assertEquals([
			[self::WEEK], [self::WEEK],
			['2026-W30'], ['2026-W30'],
			[], ['2027-W02'],
			[self::WEEK], [self::WEEK]
		], $this->playUpdate('
			const read = () => [
				Array.from(document.querySelectorAll(".field-week-selector-bubble-chosen")).map(node => node.dataset.week),
				Array.from(new Set(Array.from(document.querySelectorAll(".field-week-selector-navigation")).map(link => link.getAttribute("post-default"))))
			];
			const seen = [...read()];
			openRelative();
			setGap("10", "after");
			seen.push(...read());
			setGap("35", "after");
			seen.push(...read());
			setGap("", "after");
			seen.push(...read());
			return seen;
		'), 'la semaine marquée et celle que les autres années reçoivent, à l\'ouverture de l\'écran, à 10 puis 35 semaines, et le nombre effacé');

	}

	/** Une autre semaine choisie referme le tiroir et l'emporte. */
	public function testAnotherWeekClosesIt(): void {

		$this->assertEquals([[self::CHOSEN], NULL, FALSE], $this->playUpdate('
			openRelative();
			setGap("7", "after");
			select(weeks.chosen);
			await answer(0, answers.chosen);
			return [getSent("planned[week]"), getGap(), isRefused()];
		'));

	}

	/** La réponse d'une semaine demandée avant l'ouverture arrive après : l'écart saisi entre-temps reste. */
	public function testALateAnswerDoesNotCloseIt(): void {

		$this->assertEquals([['2026-W23'], ['3', 'after']], $this->playUpdate('
			select(weeks.chosen);
			openRelative();
			setGap("3", "after");
			await answer(0, answers.chosen);
			return [getSent("planned[week]"), getGap()];
		'));

	}

	/** Deux implantations se choisissent, celle de la production de l'intervention d'abord. */
	public function testFromAnotherImplantation(): void {

		$this->assertEquals([['1', 'before'], ['2026-W24'], ['2026-W19']], $this->playUpdate('
			openRelative();
			const seen = [getGap(), getSent("planned[week]")];
			choose(getField("from", document), "0");
			seen.push(getSent("planned[week]"));
			return seen;
		', sowing: TRUE));

	}

	/** « La plantation » se dit d'une seule : entre deux implantations, ou de l'autre que celle qu'on modifie, la liste les nomme. */
	public function testAnAmbiguousPlantationIsListed(): void {

		$scenario = 'return [document.querySelectorAll("[data-sequence-relative-from] option").length, get("[data-sequence-relative-tab]").textContent];';

		[$countSingle, $tabSingle] = $this->playUpdate($scenario);
		[$countSeveral, $tabSeveral] = $this->playUpdate($scenario, sowing: TRUE);
		[$countOther, $tabOther] = $this->playUpdate($scenario, actionFqn: ACTION_PLANTATION);

		$this->assertEquals([0, 2, 1], [$countSingle, $countSeveral, $countOther], 'les implantations listées pour une plantation, une plantation et un semis direct, puis depuis une autre plantation');
		$this->assertTrue($tabSingle !== $tabSeveral, 'l\'onglet nomme la plantation quand un semis direct s\'y ajoute');
		$this->assertEquals($tabSeveral, $tabOther, 'l\'onglet nomme la plantation quand il s\'agit de l\'autre');

	}

	/** Choisir une semaine dit à la route d'où compter : l'intervention modifiée, ou la série où elle se crée. */
	public function testTheRouteKnowsTheSeries(): void {

		$scenario = '
			select(weeks.chosen);
			return [requests[0].body.get("task"), requests[0].body.get("series")];
		';

		$this->assertEquals(['12', NULL], $this->playUpdate($scenario), 'une intervention modifiée');
		$this->assertEquals([NULL, '34'], $this->play(FALSE, $scenario), 'une intervention créée dans une série');

	}

	/** Une série sans plantation ni semis direct daté, une intervention hors série ou faite n'ont rien d'où compter. */
	public function testNothingToCountFrom(): void {
		$this->assertFalse(str_contains($this->getWhen(new \Collection(), new \series\Task(), self::WEEK, 'planned'), 'data-sequence-relative'));
	}

	private function playUpdate(string $scenario, ?string $date = NULL, bool $unplanned = FALSE, bool $sowing = FALSE, string $actionFqn = ACTION_FERTILISATION): ?array {
		return $this->play(TRUE, $scenario, $date, $unplanned, $sowing, $actionFqn);
	}

	/**
	 * « Modifier une intervention » ou « Nouvelle intervention », prévue en `WEEK` dans une série plantée en `PLANTATION`,
	 * et semée en `SOWING` si `$sowing`, l'intervention étant alors celle de la production semée.
	 */
	private function play(bool $update, string $scenario, ?string $date = NULL, bool $unplanned = FALSE, bool $sowing = FALSE, string $actionFqn = ACTION_FERTILISATION): ?array {

		$property = $update ? 'planned' : NULL;

		$cTaskImplantation = $this->getImplantations($sowing);
		$eTask = $update ? new \series\Task(['id' => 12, 'cultivation' => $cTaskImplantation->last()['cultivation'], 'action' => $this->getActionOf($actionFqn)]) : new \series\Task();

		$getWhen = fn(string $week, ?string $date = NULL, bool $unplanned = FALSE): string => $this->getWhen($cTaskImplantation, $eTask, $week, $property, $date, $unplanned);

		$form = new \util\FormUi();

		$h = '<div id="'.($update ? 'panel-task-update' : 'panel-planning-task-create').'">';
			$h .= $form->openAjax('/');
				$h .= '<div class="form-group">';
					$h .= TaskCreateUi::getWhenWrapper($this->eStructure, \series\Task::TODO, $getWhen(self::WEEK, $date, $unplanned), $property, new \series\Series(['id' => 34]), $eTask);
					$h .= TaskCreateUi::getUnplanned($form, $property, $unplanned);
				$h .= '</div>';
			$h .= $form->close();
		$h .= '</div>';

		return $this->playRelative(
			['production/planning/static/js/planning.js'],
			$h,
			['chosen' => ['when' => $getWhen(self::CHOSEN), 'week' => self::CHOSEN], 'early' => ['when' => $getWhen('2026-W02'), 'week' => '2026-W02']],
			'
				const weeks = {chosen: "'.self::CHOSEN.'"};
				const select = week => run(document.body, `PlanningTaskCreateWhen.select("${week}")`);
				'.$scenario
		);

	}

	private function getWhen(\Collection $cTaskImplantation, \series\Task $eTask, string $week, ?string $property, ?string $date = NULL, bool $unplanned = FALSE): string {

		return new TaskCreateUi()->getWhen(
			$this->eStructure,
			TaskCreateLib::getWeeks($this->eStructure, \series\Task::TODO),
			$week,
			TaskCreateLib::getDays($week),
			$date,
			\series\Task::TODO,
			$property,
			$unplanned,
			$cTaskImplantation,
			$eTask
		);

	}

	private function getImplantations(bool $sowing): \Collection {

		$implantations = [[ACTION_PLANTATION, self::PLANTATION]];

		if($sowing) {
			$implantations[] = [ACTION_SEMIS_DIRECT, self::SOWING];
		}

		return new \Collection(array_map(fn(int $i, array $implantation) => new \series\Task([
			'id' => $i + 1,
			'series' => new \series\Series(['id' => 34, 'plants' => count($implantations), 'season' => 2026]),
			'cultivation' => new \series\Cultivation(['id' => $i + 1]),
			'action' => $this->getActionOf($implantation[0]),
			'plant' => new \plant\Plant(),
			'description' => NULL,
			'week' => $implantation[1]
		]), array_keys($implantations), $implantations));

	}

	private function getActionOf(string $fqn): \work\Action {

		return new \work\Action([
			'id' => match($fqn) {
				ACTION_PLANTATION => 1,
				ACTION_SEMIS_DIRECT => 2,
				ACTION_FERTILISATION => 3
			},
			'fqn' => $fqn,
			'name' => $fqn
		]);

	}

}
?>
