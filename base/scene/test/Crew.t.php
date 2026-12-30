<?php
namespace scene;

/**
 * L'équipe du plan 3D (`static/js/crew.js`, `SceneCrew`), éprouvée sous node sur les fichiers servis, avec three, les modèles
 * cuits de la paire commune et le socle monté comme `SceneLoader.create()` le monte dans la page : le travail que chaque semaine du
 * planning lui donne, l'outil qu'elle y tient et la caisse ou la brouette qu'elle y remplit, ses avatars, le moment où leurs modèles se
 * construisent, et le poste devant un abri, qui n'est qu'un repli.
 *
 * Ce que le planning dit d'une semaine se lit dans `production/map/test/CrewWork.t.php`. Qu'un geste ait l'air juste se juge à l'œil.
 *
 * Les plans sont écrits ici, au format de `\map\SceneLib::getByStructure()` : aucune base n'est lue.
 *
 * Lancement : dev/test package=scene file=Crew
 */
class CrewTest extends \Test {

	/**
	 * Les passe-pieds pris par les autres ne ferment que des passe-pieds : à plusieurs, on change de rang à pied, en promenade comme
	 * au travail.
	 */
	public function testPeopleChangeRowsOnFootWhileOthersAreAround(): void {

		$result = $this->run($this->getWork().'
			const walks = (members, works, seconds) => {
				const crew = mount(field({ members }), works);
				show(crew, WEEKS[0]);
				play(crew, 2);
				const rows = new Map(present(crew).map(farmer => [farmer, { alley: farmer.alley, count: 0 }]));
				play(crew, seconds, () => rows.forEach((row, farmer) => {
					if(farmer.alley !== row.alley) {
						row.alley = farmer.alley;
						row.count += (farmer.shown === 1 && farmer.path.length > 1) ? 1 : 0;
					}
				}));
				return [...rows.values()].map(({ count }) => count);
			};

			emit({
				alone: walks(1, null, 60),
				strolling: walks(3, null, 60),
				working: walks(3, { [WEEKS[0]]: work("hoe", 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12) }, 120)
			});
		');

		if($this->assertDecorPresent(count($result['alone'] ?? []) === 1 and $result['alone'][0] > 0, 'une personne seule change de rang à pied en une minute ('.json_encode($result).')') === FALSE) {
			return;
		}

		foreach(['strolling' => 'en promenade, en une minute', 'working' => 'à la houe, en deux minutes'] as $activity => $when) {
			$this->assertEquals(3, count($result[$activity]), 'trois personnes '.$when);
			$this->assertTrue(min($result[$activity]) > 0, 'à trois, chacune change aussi de rang à pied '.$when.' : '.json_encode($result[$activity]));
		}

	}

	/**
	 * Une planche a deux passe-pieds, et le plus proche est toujours celui de l'autre côté : qui y va fait la navette toute la journée. Trois
	 * personnes et douze planches de 24 m, dix minutes.
	 */
	public function testPeopleAtWorkDoNotWalkTheSameLoop(): void {

		$result = $this->run($this->getWork().$this->getTrails().'
			emit(["hoe", "harvest"].map(kind => {
				const crew = mount(field({ members: 3, long: 24 }), { [WEEKS[0]]: work(kind, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12) });
				show(crew, WEEKS[0]);
				let shared = 0;
				const { trails, jumps } = follow(crew, 600, () => {
					const alleys = present(crew).map(({ alley }) => alley);
					shared += (new Set(alleys).size < alleys.length) ? 1 : 0;
				});
				return { shared, jumps, people: trails.map(trail => {
					const visits = visitsOf(trail), beds = visits.map(({ bed }) => bed);
					return { beds, back: beds.filter((bed, i) => i > 0 && (bed === beds[i - 1] || bed === beds[i - 2])).length, stops: visits.slice(1, -1).map(({ stops }) => stops.length), again: again(trail) };
				}) };
			}));
		');

		foreach(['à la houe', 'à la récolte'] as $index => $activity) {

			$people = $result[$index]['people'] ?? [];

			$this->assertEquals([0, 0], [$result[$index]['shared'] ?? NULL, $result[$index]['jumps'] ?? NULL], $activity.', jamais deux dans le même passe-pied, et personne ne saute');
			$this->assertEquals(3, count(array_filter($people, fn($person) => count(array_unique($person['beds'])) > 3)), $activity.', chacun passe par plus de trois planches : '.json_encode(array_column($people, 'beds')));
			$this->assertEquals([0, 0, 0], array_column($people, 'back'), $activity.', jamais de retour à la planche qu\'on vient de quitter, ni à son autre côté : '.json_encode(array_column($people, 'beds')));
			$this->assertEquals([0, 0, 0], array_column($people, 'again'), $activity.', personne ne reprend deux places à la suite dans l\'ordre où il les a déjà faites');

			$stops = array_merge(...array_column($people, 'stops'));
			$this->assertTrue(count(array_unique($stops)) > 3 and min($stops) > 2 and max($stops) > 8, $activity.', on ne reste pas toujours le même temps à une planche, et parfois jusqu\'au bout du rang : '.json_encode($stops));

		}

	}

	/**
	 * Une seule planche au travail, dont une personne seule fait les deux côtés, et deux personnes chacune le sien.
	 */
	public function testTheOnlyBedIsWorkedToTheEndOfItsRow(): void {

		$result = $this->run($this->getWork().$this->getTrails().'
			emit([["hoe", 1], ["harvest", 1], ["hoe", 2], ["harvest", 2], ["harvest", 2, "barrow"]].map(([kind, members, own = "crate"]) => WEEKS.slice(0, 3).flatMap(monday => {
				const crew = mount(field({ members, long: 24 }), { [monday]: work(kind, 5) });
				crew.farmers.forEach(farmer => { farmer.own = own; });
				show(crew, monday);
				return follow(crew, 1200).trails.map(trail => {
					// Où il change de passe-pied ou de sens, et ce qu\'il a devant lui juste après
					const turns = trail.slice(1, -1).filter(({ row, way }, i) => trail[i + 2].row !== row || trail[i + 2].way !== way);
					const starts = trail.slice(2).filter(({ row, way }, i) => trail[i + 1].row !== row || trail[i + 1].way !== way);
					return { rows: new Set(trail.map(({ row }) => row)).size, stops: trail.length, least: Math.min(...trail.slice(1).map(({ k, way }) => restOf(k, way))), turns: turns.map(({ k, way }) => restOf(k, way)), starts: starts.map(({ k, way }) => restOf(k, way)),
						far: Math.max(...trail.slice(1).map(({ row, k }, i) => (trail[i].row === row) ? Math.abs(k - trail[i].k) * 25.4 : 0)) };
				});
			})));
		');

		// Ce qu'il faut au moins et au plus devant soi au dernier arrêt : une caisse ou une brouette ne sort pas du rang
		$cases = ['une personne à la houe' => [1, 3], 'une caisse' => [2, 4], 'deux personnes à la houe' => [1, 3], 'deux caisses' => [2, 4], 'deux brouettes' => [3.6, 5.5]];

		foreach(array_keys($cases) as $index => $who) {

			$people = $result[$index] ?? [];
			[$least, $most] = $cases[$who];
			$this->assertEquals(($index < 2) ? 3 : 6, count(array_filter($people, fn($person) => count($person['turns']) > 2 and $person['stops'] > 70)), $who.' : en vingt minutes, chaque rang se finit au moins trois fois : '.json_encode(array_column($people, 'turns')));

			$turns = array_merge([0], ...array_column($people, 'turns'));
			$starts = array_merge([0], ...array_column($people, 'starts'));
			$this->assertTrue(max($turns) < $most, $who.' : le rang se fait jusqu\'au bout avant d\'en changer ou d\'y revenir : il restait '.json_encode($turns).' m');
			$this->assertTrue(min([99, ...array_column($people, 'least')]) > $least, $who.' : rien ne dépasse dans l\'allée du bout : '.json_encode(array_column($people, 'least')).' m devant soi au plus près');
			$this->assertTrue(count($starts) > 1 and min(array_slice($starts, 1)) > 20, $who.' : le suivant commence avec tout le rang devant soi : '.json_encode($starts).' m');
			$this->assertTrue($index > 2 or max(array_column($people, 'far')) < 3, $who.' : jamais tout un rang à vide : '.json_encode(array_column($people, 'far')).' m d\'un arrêt au suivant');

		}

		$this->assertEquals([2, 2, 1, 1, 1], array_map(fn($people) => max(array_column($people, 'rows')), $result), 'seule, elle fait les deux côtés de la planche ; à deux, chacune garde le sien');

	}

	/**
	 * Entre deux planches seulement, on revient à celle qu'on a quittée, et on y reprend son rang un pas après l'endroit où on l'avait laissé
	 * en venant du même bout.
	 */
	public function testARowLeftHalfDoneIsTakenUpWhereItStopped(): void {

		$result = $this->run($this->getWork().$this->getTrails().'
			emit(["hoe", "harvest"].map(kind => WEEKS.slice(0, 3).map(monday => {
				const crew = mount(field({ members: 1, long: 24 }), { [monday]: work(kind, 3, 5) });
				show(crew, monday);
				const visits = visitsOf(follow(crew, 600).trails[0]), left = new Map();
				const steps = [], starts = [];
				visits.forEach(({ row, stops }, i) => {
					const [{ k, way }] = stops, before = left.get(row + " " + way);
					if(i > 0 && before === undefined) {
						starts.push(24.7 - restOf(k, way));
					} else if(i > 0 && restOf(before, way) > 3.7) {
						// Plus près du bout, il a pu finir le rang : il le reprend au début
						steps.push((k - before) * way * 25.4);
					}
					left.set(row + " " + stops.at(-1).way, stops.at(-1).k);
				});
				return { beds: visits.map(({ bed }) => bed), steps, starts };
			})));
		');

		foreach(['à la houe', 'à la récolte'] as $index => $activity) {

			$weeks = $result[$index] ?? [];
			$steps = array_merge(...array_column($weeks, 'steps'));

			$this->assertEquals(3, count(array_filter($weeks, fn($week) => count($week['beds']) > 4)), $activity.', plusieurs allers et retours en dix minutes, trois semaines : '.json_encode(array_column($weeks, 'beds')));
			$this->assertEquals(0, array_sum(array_map(fn($week) => count(array_filter($week['beds'], fn($bed, $visit) => $visit > 0 and $bed === $week['beds'][$visit - 1], ARRAY_FILTER_USE_BOTH)), $weeks)), $activity.', toujours d\'une planche à l\'autre');
			$this->assertTrue(count($steps) > 2 and min($steps) > 0.9 and max($steps) < 1.6, $activity.', le rang reprend un pas plus loin, entre 1 et 1,5 m : '.json_encode($steps));

			$starts = array_merge(...array_column($weeks, 'starts'));
			$this->assertTrue(count($starts) > 2 and max($starts) < 2.1, $activity.', et du bout quand il n\'a pas encore été pris par là : '.json_encode($starts));

		}

	}

	/**
	 * Une caisse sort du rang par le bout qui lui fait face. Le bout le plus proche du suivant, à vol d'oiseau, peut être l'autre : qui le
	 * traverserait pour l'y commencer tournerait le dos à tout son rang.
	 */
	public function testARowIsStartedFromTheEndItIsEnteredBy(): void {

		$result = $this->run($this->getWork().$this->getTrails().'
			emit(WEEKS.flatMap(monday => {
				const crew = mount(field({ members: 1, long: 24 }), { [monday]: work("harvest", 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12) });
				show(crew, monday);
				const done = new Set();
				return follow(crew, 400).trails.flatMap(trail => visitsOf(trail).filter(({ row }, i) => {
					const fresh = i > 0 && done.has(row) === false;
					done.add(row);
					return fresh;
				}).map(({ stops: [{ k, way }] }) => restOf(k, way)));
			}));
		');

		$this->assertTrue(count($result) > 15, 'des rangs commencés par une personne seule, huit semaines : '.count($result));
		$this->assertTrue(min($result) > 20, 'elle a devant elle les 24 m du rang, à un pas ou deux près : '.json_encode(array_map(fn($meters) => round($meters, 1), $result)));

	}

	/**
	 * Une planche à 60 m se gagne après une minute de marche : on n'y va jamais, même la sienne finie des deux côtés, alors qu'à 15 m on y va.
	 * Et parmi douze planches côte à côte, la suivante est toujours une des plus proches.
	 */
	public function testTheNextBedIsCloseBy(): void {

		$result = $this->run($this->getWork().$this->getTrails().'
			const beds = (built, weeks, ...at) => WEEKS.slice(0, weeks).map(monday => {
				const crew = mount(field({ members: 1, ...built }), { [monday]: work("hoe", ...at) });
				show(crew, monday);
				return visitsOf(follow(crew, 900).trails[0]).map(({ row, bed }) => ({ row, bed }));
			});
			emit([beds({ away: 60 }, 1, 1, 9), beds({ away: 5, north: 0 }, 1, 1, 9), beds({}, 4, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12)]);
		');

		[[$far], [$near], $side] = $result + [[[]], [[]], []];

		$this->assertEquals([1], array_values(array_unique(array_column($far, 'bed'))), 'une autre planche à 60 m : elle reste à la sienne');
		$this->assertEquals(2, count(array_unique(array_column($far, 'row'))), 'une autre planche à 60 m : elle fait les deux côtés de la sienne');
		$this->assertEquals([1, 9], array_values(array_unique(array_column($near, 'bed'))), 'une autre planche à 15 m : elle y va');

		$jumps = array_merge([0], ...array_map(function($visits) {
			$beds = array_column($visits, 'bed');
			return array_map(fn($from, $to) => abs($to - $from), array_slice($beds, 0, -1), array_slice($beds, 1));
		}, $side));

		$this->assertTrue(count($jumps) > 40 and max($jumps) < 6, 'douze planches côte à côte, la suivante est une des quatre places les plus proches : '.json_encode($jumps).' planches plus loin');

	}

	/**
	 * Une caisse et une brouette ne sortent d'un rang que par le bout qui leur fait face. Deux voisins arrêtés au même bout, ce qu'ils tiennent
	 * dépassant dans l'allée, se fermeraient l'un l'autre le passage : des rangs de 10 m, autant de personnes que de planches ou presque.
	 */
	public function testNobodyIsShutInAtTheEndOfARow(): void {

		$result = $this->run($this->getWork().'
			const longest = (members, beds, barrows = false) => WEEKS.slice(0, 4).flatMap(monday => {
				const crew = mount(field({ members }), { [monday]: work("harvest", ...beds) });
				if(barrows) {
					crew.farmers.forEach(farmer => { farmer.own = "barrow"; });
				}
				show(crew, monday);
				play(crew, .1);
				const people = present(crew).map(farmer => ({ farmer, still: 0, most: 0 }));
				for(let i = 0; i < 6000; i++) {
					crew.update((images += 6) * 1000 / 60);
					for(const person of people) {
						person.still = (person.farmer.path.length > 0) ? 0 : person.still + .1;
						person.most = Math.max(person.most, person.still);
					}
				}
				return people.map(({ farmer: { role }, most }) => ({ role, most: Math.round(most) }));
			});
			emit([longest(3, [1, 2, 3, 4]), longest(4, [1, 2, 3, 4]), longest(2, [1, 2]), longest(3, [1, 2, 3, 4], true)]);
		');

		foreach(['trois personnes, quatre planches' => 12, 'quatre personnes, quatre planches' => 16, 'deux personnes, deux planches' => 8, 'trois brouettes, quatre planches' => 12] as $who => $count) {
			$people = array_shift($result) ?? [];
			$this->assertEquals($count, count($people), $who.', quatre semaines');
			$this->assertTrue(max([0, ...array_column($people, 'most')]) <= 60, $who.' : personne ne reste plus d\'une minute au même endroit, en dix minutes : '.json_encode(array_column($people, 'most')).' s');
		}

		$this->assertEquals(['barrow'], array_values(array_unique(array_column($people, 'role'))), 'au dernier essai, chacun pousse sa brouette');

	}

	public function testARowIsNeverSharedTheSameWeek(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field({ members: 5 }), {
				[WEEKS[0]]: [...work("harvest", 1, 2), ...work("hoe", 2)],
				[WEEKS[1]]: [...work("hoe", 2, 3), ...work("plant", 3)],
				[WEEKS[2]]: work("fork", 7),
				[WEEKS[3]]: work("harvest", 1, 2, 3, 4, 5, 6, 7, 8)
			});

			emit(WEEKS.slice(0, 4).map(monday => {
				let shared = 0;
				show(crew, monday);
				play(crew, 20, () => {
					const alleys = crew.farmers.filter(farmer => farmer.shown > 0).map(({ alley }) => alley);
					shared += (new Set(alleys).size < alleys.length) ? 1 : 0;
				});
				// Le plan de la saison ne donne pas non plus le même passe-pied à deux personnes
				const planned = present(crew).map(farmer => crew.seatOf(farmer)?.alley ?? null).filter(alley => alley !== null);
				return { shared, twice: planned.length - new Set(planned).size, seen: present(crew).filter(({ shown }) => shown === 1).length, busy: present(crew).filter(({ task }) => task !== null).length };
			}));
		');

		$this->assertEquals(4, count($result), 'les quatre semaines se jouent');

		foreach($result as $index => $week) {
			$this->assertEquals(5, $week['seen'], 'semaine '.($index + 1).', les cinq personnes se voient');
			$this->assertTrue($week['busy'] > 0, 'semaine '.($index + 1).', quelqu\'un travaille');
			$this->assertEquals([0, 0], [$week['shared'], $week['twice']], 'semaine '.($index + 1).', deux personnes ne sont jamais dans le même passe-pied, ni placées dans le même');
		}

	}

	public function testPlacesDependOnThePlanOnly(): void {

		$result = $this->run($this->getWork().'
			const works = {
				[WEEKS[0]]: [...work("harvest", 1, 2, 3), ...work("hoe", 9, 10)],
				[WEEKS[1]]: [...work("harvest", 2, 3), ...work("plant", 11, 12)],
				[WEEKS[2]]: [...work("fork", 5, 6), ...work("hoe", 7, 8)],
				[WEEKS[3]]: [...work("harvest", 6, 7, 8), ...work("hoe", 1, 2), ...work("plant", 12)]
			};
			const decided = crew => present(crew).map(farmer => [farmer.key, crew.seatOf(farmer)?.work ?? null, crew.seatOf(farmer)?.bed ?? null]);
			const done = crew => present(crew).map(({ key, task }) => [key, task?.work ?? null]);

			const follow = weeks => {
				const crew = mount(field({ members: 3 }), works);
				weeks.forEach(week => {
					show(crew, WEEKS[week]);
					play(crew, 1);
				});
				return crew;
			};

			// Les places prises à l\'ouverture, avant que personne ne marche
			const opened = monday => {
				const crew = mount(field({ members: 3 }), works);
				show(crew, monday);
				play(crew, .05);
				return present(crew).map(({ key, at, facing }) => [key, at.x, at.n, facing]);
			};

			const paths = [[3], [0, 1, 2, 3], [3, 0, 2, 3]].map(follow);
			const seats = paths.map(decided);
			paths.forEach(crew => play(crew, 20));

			emit({ first: decided(follow([0])), seats, done: paths.map(done), opened: [WEEKS[0], WEEKS[3]].map(monday => [opened(monday), opened(monday), opened(monday)]) });
		');

		$this->assertEquals(3, count($result['seats'][0] ?? []), 'les trois personnes ont une place la quatrième semaine');
		$this->assertTrue($result['first'] !== $result['seats'][0], 'témoin : leurs places ne sont pas celles de la première semaine');

		foreach($result['opened'] as [$first, $second, $third]) {
			$this->assertEquals([$first, $first], [$second, $third], 'la page rechargée deux fois montre chacun où il était');
		}

		foreach([1 => 'en passant par chaque semaine', 2 => 'en revenant en arrière'] as $path => $how) {
			$this->assertEquals($result['seats'][0], $result['seats'][$path], 'la planche de chacun est la même '.$how.' qu\'en ouvrant cette semaine-là');
			$this->assertEquals($result['done'][0], $result['done'][$path], 'et vingt secondes après, il y fait le même travail');
		}

	}

	public function testAnotherDayOfTheWeekMovesNobody(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field({ members: 3 }), { [WEEKS[0]]: [...work("harvest", 1, 2), ...work("hoe", 9, 10)] });
			show(crew, WEEKS[0]);
			play(crew, 5);

			const state = () => present(crew).map(({ key, at, facing, task, due, move, goal }) => [key, at.x, at.n, facing, task?.bed ?? null, due, move, goal]);
			const before = state();

			emit({ before, after: days(WEEKS[0]).slice(1).map(date => {
				show(crew, WEEKS[0], { date });
				return state();
			}) });
		');

		$this->assertEquals(3, count($result['before'] ?? []), 'trois personnes au travail le lundi');
		$this->assertEquals(array_fill(0, 6, $result['before']), $result['after'] ?? [], 'du mardi au dimanche, chacun reste où il est, à ce qu\'il fait');

	}

	/**
	 * Une planche trop loin pour y aller à pied : on s'efface à l'ancienne, on parait à la nouvelle, et jamais deux à la fois.
	 */
	public function testPeopleFadeToAFarBedOneAfterTheOther(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field({ members: 4, away: 50 }), { [WEEKS[0]]: work("hoe", 1, 2, 3, 4), [WEEKS[1]]: work("hoe", 9, 10, 11, 12) });
			show(crew, WEEKS[0]);
			play(crew, 5);
			const before = present(crew).map(({ task }) => task.bed);
			show(crew, WEEKS[1]);
			emit({ before, ...watch(crew, 10), after: present(crew).map(({ task, shown }) => [task.bed, shown]) });
		');

		if($this->assertDecorPresent(count($result['before'] ?? []) === 4 and max($result['before']) <= 4, 'quatre personnes dans le premier jardin ('.json_encode($result).')') === FALSE) {
			return;
		}

		$this->assertTrue(min(array_column($result['after'], 0)) >= 9 and array_unique(array_column($result['after'], 1)) === [1], 'dix secondes après, elles se voient toutes les quatre dans le second jardin : '.json_encode($result['after']));
		$this->assertEquals(0, $result['jumps'], 'personne n\'a changé de place en restant visible');

		$starts = $result['starts'];
		$gaps = array_map(fn(float $start, float $next) => $next - $start, array_slice($starts, 0, -1), array_slice($starts, 1));

		$this->assertEquals(8, count($starts), 'chacune s\'efface une fois et parait une fois');
		$this->assertTrue(min($gaps) > .2, 'deux fondus ne commencent jamais ensemble : '.json_encode($starts));

	}

	public function testANearbyBedIsReachedOnFoot(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field({ members: 1 }), { [WEEKS[0]]: work("hoe", 1), [WEEKS[1]]: work("hoe", 3) });
			show(crew, WEEKS[0]);
			play(crew, 5);
			const before = present(crew).map(({ task }) => task.bed);
			show(crew, WEEKS[1]);
			emit({ before, ...watch(crew, 40), after: present(crew).map(({ task, shown, at }) => [task.bed, shown, gap(crew, 3, at) < SceneCrew.WORK_REACH]) });
		');

		$this->assertEquals([1], $result['before'] ?? NULL, 'elle bine la planche 1');
		$this->assertEquals([], $result['starts'] ?? NULL, 'la semaine d\'après, elle ne s\'efface pas');
		$this->assertEquals(0, $result['jumps'] ?? NULL, 'ni ne saute');
		$this->assertEquals([[3, 1, TRUE]], $result['after'] ?? NULL, 'et se retrouve au travail à la planche 3');

	}

	/**
	 * Deux autres se tiennent aux deux bouts de son rang : elle attend qu'ils s'en aillent, cinq secondes au plus.
	 */
	public function testSomeoneBlockedWaitsFiveSeconds(): void {

		$result = $this->run($this->getWork().'
			const blocked = () => {
				const crew = mount(field({ members: 3 }), { [WEEKS[0]]: work("hoe", 1), [WEEKS[1]]: work("hoe", 5) });
				show(crew, WEEKS[0]);
				play(crew, 5);
				// Ce qu\'on a attendu avant ne raccourcit pas l\'attente de cette semaine
				crew.farmers.forEach(farmer => {
					farmer.held = 3;
				});
				show(crew, WEEKS[1]);
				const worker = present(crew).find(({ task }) => task !== null);
				const others = present(crew).filter(farmer => farmer !== worker);
				// Ils ne tiennent aucun rang voisin du sien ni du suivant, et ne bougent pas
				const far = alley => gap(crew, 5, crew.pointOf(alley, .5));
				const rows = [...crew.alleys].sort((a, b) => far(b) - far(a));
				const place = points => others.forEach((other, index) => Object.assign(other, { at: points[index], alley: rows[index], path: [], through: [], due: null, move: null, task: null, wait: 1000 }));
				place([worker.alley.top, worker.alley.bottom].map(node => crew.nodes[node].p));
				const state = () => [worker.task.bed, worker.shown];
				return { crew, place, state };
			};

			const stay = blocked();
			const first = [watch(stay.crew, 4).starts.length, ...stay.state()];
			const then = watch(stay.crew, 6);

			const leave = blocked();
			const early = watch(leave.crew, 2).starts.length;
			leave.place([{ x: 40, n: 40 }, { x: 44, n: 40 }]);
			const walk = watch(leave.crew, 40);

			emit({ first, start: 4 + then.starts[0], then: [then.starts.length, then.jumps, ...stay.state()], early, walk: [walk.starts.length, walk.jumps, ...leave.state()] });
		');

		$this->assertEquals([0, 1, 1], $result['first'] ?? NULL, 'quatre secondes après, elle est encore à la planche 1, entière');
		$this->assertTrue(($result['start'] ?? 0) > 4.5 and $result['start'] < 5.5, 'elle s\'efface à la cinquième seconde ('.json_encode($result['start'] ?? NULL).')');
		$this->assertEquals([2, 0, 5, 1], $result['then'] ?? NULL, 'et parait à la planche 5');
		$this->assertEquals([0, 0, 0, 5, 1], [$result['early'] ?? NULL, ...($result['walk'] ?? [])], 'eux partis au bout de deux secondes, elle y va à pied');

	}

	/**
	 * Le tour des planches dépasse 60 m : personne ne la retient, elle n'attend rien, qu'un autre ait croisé sa route avant ou pas.
	 */
	public function testALongWayRoundFadesAtOnce(): void {

		$result = $this->run($this->getWork().'
			emit([[0, 0], [.5, 0], [0, .5]].map(([before, after]) => {
				const crew = mount(field({ members: 1, long: 130 }), { [WEEKS[0]]: work("hoe", 1), [WEEKS[1]]: work("hoe", 8) });
				show(crew, WEEKS[0]);
				play(crew, 3);
				const [farmer] = present(crew);
				Object.assign(farmer, { at: crew.pointOf(farmer.alley, .5), path: [], held: before });
				show(crew, WEEKS[1]);
				farmer.held = Math.max(farmer.held, after);
				const { starts, jumps } = watch(crew, 6);
				return [starts[0] < 1, jumps, farmer.task.bed, farmer.shown, gap(crew, 8, farmer.at) < SceneCrew.WORK_REACH];
			}));
		');

		$this->assertEquals(array_fill(0, 3, [TRUE, 0, 8, 1, TRUE]), $result, 'elle s\'efface dans la seconde, et six secondes après elle est entière à la planche 8');

	}

	/**
	 * Une présence d'un jour à l'autre : trois des quatre s'en vont le lundi, et reviennent le mardi avant d'avoir disparu.
	 */
	public function testSomeoneCalledBackWorksAtTheWeekShown(): void {

		$result = $this->run($this->getWork().'
			emit([.1, .5, 1, 2].map(wait => {
				const built = field({ members: 4 });
				built.crew = built.crew.map(([date, members]) => [date, (date === WEEKS[1]) ? 1 : members]);
				const crew = mount(built, { [WEEKS[0]]: work("hoe", 1, 2, 3, 4), [WEEKS[1]]: work("harvest", 9, 10, 11, 12) });
				show(crew, WEEKS[0]);
				play(crew, 5);
				show(crew, WEEKS[1]);
				play(crew, wait);
				const visible = crew.farmers.filter(({ on, shown }) => on === false && shown > 0).length;
				show(crew, WEEKS[1], { date: days(WEEKS[1])[1] });
				const { jumps } = watch(crew, 40);
				return { visible, jumps, after: present(crew).map(({ task, shown }) => [task?.work ?? null, task?.bed > 8, shown]) };
			}));
		');

		if($this->assertDecorPresent(($result[0]['visible'] ?? 0) === 3, 'trois absents encore visibles au moment du rappel ('.json_encode($result).')') === FALSE) {
			return;
		}

		foreach($result as ['jumps' => $jumps, 'after' => $after]) {
			$this->assertEquals(array_fill(0, 4, ['harvest', TRUE, 1]), $after, 'rappelés, tous les quatre récoltent, aucun ne bine sa planche de la semaine passée');
			$this->assertEquals(0, $jumps, 'et personne ne saute');
		}

	}

	/**
	 * Le mode photo ne rejoue plus l'équipe image par image : ce qui était en cours à son ouverture y resterait.
	 */
	public function testAPhotoHoldsNobodyHalfWay(): void {

		$result = $this->run($this->getWork().'
			const settled = ({ on, shown, goal, due, move }) => on && shown === 1 && goal === 1 && due === null && move === null;

			const photos = [.3, 1, 2, 4, 7].map(wait => {
				const built = field({ members: 9 });
				built.crew = built.crew.map(([date, members]) => [date, (date >= WEEKS[1]) ? 7 : members]);
				const beds = Array.from({ length: 12 }, (_, index) => index + 1);
				const crew = mount(built, { [WEEKS[0]]: work("hoe", ...beds), [WEEKS[1]]: work("harvest", ...beds) });
				show(crew, WEEKS[0]);
				play(crew, 8);
				show(crew, WEEKS[1]);
				play(crew, wait);
				const place = ({ at, alley, task }) => JSON.stringify([at.x, at.n, crew.alleys.indexOf(alley), task.bed]);
				const still = crew.farmers.filter(settled).map(farmer => [farmer, place(farmer)]);
				const moving = present(crew).length - still.length;
				const walking = still.filter(([{ path }]) => path.length > 0).length;
				freeze(crew);
				const first = crew.farmers.map(matrices);
				freeze(crew);
				return {
					moving, walking, visible: crew.farmers.filter(({ root }) => root.visible).length,
					shown: present(crew).filter(({ root, shown }) => shown === 1 && Math.abs(root.scale.x - crew.scale) < 1e-9).length,
					works: [...new Set(present(crew).map(({ task }) => task?.work ?? null))],
					rows: new Set(present(crew).map(({ alley }) => alley)).size,
					kept: still.every(([farmer, before]) => place(farmer) === before),
					held: crew.farmers.every((farmer, index) => matrices(farmer) === first[index]),
					jumps: watch(crew, 5).jumps
				};
			});

			// Le planning lu après l\'ouverture de la photo : l\'équipe y parait
			const late = mount(field({ members: 3 }), { [WEEKS[0]]: work("hoe", 1, 2, 3) });
			show(late, WEEKS[0]);
			late.update(++images * 1000 / 60);
			freeze(late);
			freeze(late);

			emit({ photos, late: present(late).map(({ root, task }) => [root.visible, task?.work ?? null]) });
		');

		$photos = $result['photos'] ?? [];

		if($this->assertDecorPresent(($photos[0]['moving'] ?? 0) > 0 and array_sum(array_column($photos, 'walking')) > 0, 'à l\'ouverture de la photo, des personnes encore à leur planche d\'avant, et d\'autres déjà en marche à celle d\'après ('.json_encode($result).')') === FALSE) {
			return;
		}

		foreach($photos as $photo) {
			$this->assertEquals([7, 7, ['harvest'], 7], [$photo['visible'], $photo['shown'], $photo['works'], $photo['rows']], 'les sept présents de la semaine montrée récoltent, entiers, chacun dans son rang, et les deux absents ne se voient plus');
			$this->assertEquals([TRUE, TRUE], [$photo['kept'], $photo['held']], 'qui était à sa planche ou marchait vers elle ne bouge pas, et plus personne ensuite');
			$this->assertEquals(0, $photo['jumps'], 'la photo fermée, chacun reprend de là');
		}

		$this->assertEquals(array_fill(0, 3, [TRUE, 'hoe']), $result['late'] ?? NULL, 'un planning lu une fois la photo ouverte y montre l\'équipe à ses planches');

	}

	/**
	 * Entre deux planches de la même semaine, qui marche n'a rien à finir : la photo le prend où il est.
	 */
	public function testAPhotoOfTheSameWeekMovesNobody(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field({ members: 9 }), { [WEEKS[0]]: work("harvest", ...Array.from({ length: 12 }, (_, index) => index + 1)) });
			show(crew, WEEKS[0]);

			emit(Array.from({ length: 24 }, () => {
				play(crew, 5);
				const walking = present(crew).filter(between).length;
				const before = crew.farmers.map(matrices);
				freeze(crew);
				return { walking, moved: crew.farmers.filter((farmer, index) => matrices(farmer) !== before[index]).length };
			}));
		');

		if($this->assertDecorPresent(count(array_filter(array_column($result, 'walking'))) > 5, 'des photos ouvertes pendant que quelqu\'un marche d\'une planche à l\'autre ('.json_encode($result).')') === FALSE) {
			return;
		}

		$this->assertEquals(array_fill(0, 24, 0), array_column($result, 'moved'), 'aucune des vingt-quatre photos ne déplace personne');

	}

	/**
	 * Trois voisins au milieu de leur rang, tournés l'un vers l'autre : une caisse tenue ne déborde pas du sien.
	 */
	public function testNeighboursInHarvestDoNotHoldEachOther(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field({ members: 3 }), { [WEEKS[0]]: work("harvest", 3, 4) });
			show(crew, WEEKS[0]);
			play(crew, 1);

			const from = present(crew).sort((a, b) => crew.pointOf(a.alley, .5).x - crew.pointOf(b.alley, .5).x).map((farmer, index) => {
				const at = crew.pointOf(farmer.alley, .5);
				const facing = SceneCrew.heading(ScenePlanGeometry.sub(crew.pointOf(farmer.alley, (index % 2 === 0) ? .9 : .1), at));
				Object.assign(farmer, { at, facing, heading: facing, path: [], wait: 1 });
				return [farmer, at];
			});
			play(crew, 45);

			emit(from.map(([farmer, at]) => [farmer.role, Math.hypot(farmer.at.x - at.x, farmer.at.n - at.n)]));
		');

		if($this->assertDecorPresent(count($result) === 3 and in_array('crate', array_column($result, 0), TRUE), 'trois personnes à la récolte, une au moins à la caisse ('.json_encode($result).')') === FALSE) {
			return;
		}

		$this->assertTrue(min(array_column($result, 1)) > 1, 'en quarante-cinq secondes, chacune a avancé le long de sa planche : '.json_encode($result));

	}

	/**
	 * Le 1er janvier 2026 est de la semaine du 29 décembre 2025, et le 1er janvier 2027 de celle du 28 décembre 2026.
	 */
	public function testTheWeeksAcrossTheYearHaveTheirWork(): void {

		$result = $this->run($this->getWork().'
			const built = field({ members: 1 });
			built.crew = [["2026-01-01", 1], ["2027-01-01", 1]];
			const crew = mount(built, { "2025-12-29": work("hoe", 1), "2026-12-28": work("plant", 3) });
			emit([["2025-12-29", "2026-01-01"], ["2026-12-28", "2027-01-01"]].map(([monday, date]) => {
				show(crew, monday, { date });
				play(crew, 5);
				return present(crew).map(({ task, shown }) => [task?.work ?? null, task?.bed ?? null, shown]);
			}));
		');

		$this->assertEquals([[['hoe', 1, 1]], [['plant', 3, 1]]], $result, 'le 1er janvier 2026 à la planche de la semaine 1, le 1er janvier 2027 à celle de la semaine 53 de 2026');

	}

	public function testSomeoneFadingDoesNotComeBackToTheOldBed(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field({ members: 3, away: 50 }), { [WEEKS[0]]: work("hoe", 1, 2, 3), [WEEKS[1]]: work("hoe", 9, 10, 11), [WEEKS[2]]: work("hoe", 6, 7, 8) });
			show(crew, WEEKS[0]);
			play(crew, 5);
			show(crew, WEEKS[1]);
			play(crew, .2);
			const fading = present(crew).filter(({ goal, shown }) => goal === 0 && shown > 0).length;

			// La semaine d\'après arrive avant qu\'il ait fini de s\'effacer
			show(crew, WEEKS[2]);
			emit({ fading, ...watch(crew, 15), after: present(crew).map(({ task, shown }) => [task.bed, shown]) });
		');

		if($this->assertDecorPresent(($result['fading'] ?? 0) > 0, 'quelqu\'un en train de s\'effacer ('.json_encode($result).')') === FALSE) {
			return;
		}

		$this->assertEquals(0, $result['revived'], 'personne ne reparait avant d\'avoir fini de s\'effacer');
		$this->assertEquals(0, $result['jumps'], 'ni ne change de place en restant visible');
		$this->assertEquals([], array_diff(array_column($result['after'], 0), [6, 7, 8]), 'les trois vont aux planches de la dernière semaine montrée : '.json_encode($result['after']));

	}

	public function testTheCrateIsNeverSetDown(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field({ members: 3 }), { [WEEKS[0]]: work("harvest", 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12) });
			const box = new THREE.Box3();
			const seen = { lowest: Infinity, picking: 0, walking: 0, dropped: 0 };
			show(crew, WEEKS[0]);
			play(crew, 2);

			play(crew, 90, () => present(crew).filter(({ crate }) => crate !== null).forEach(({ crate, body, root, pose }) => {
				root.updateWorldMatrix(true, true);
				seen.lowest = Math.min(seen.lowest, box.setFromObject(crate).min.y);
				seen.picking += (pose === "crouch") ? 1 : 0;
				seen.walking += (pose === "walk") ? 1 : 0;
				seen.dropped += (crate.parent === body.torso) ? 0 : 1;
			}));

			emit(seen);
		');

		if($this->assertDecorPresent(($result['picking'] ?? 0) > 0 and $result['walking'] > 0, 'une cueillette à la caisse, à genoux puis d\'un rang à l\'autre ('.json_encode($result).')') === FALSE) {
			return;
		}

		$this->assertEquals(0, $result['dropped'], 'la caisse reste dans les bras de qui cueille');
		$this->assertTrue($result['lowest'] > .25, 'son fond ne descend pas à moins de 25 cm du sol : '.round($result['lowest'], 2).' m');

	}

	/**
	 * Un passe-pied de quarante centimètres, plus étroit que la caisse : à son bout, rien ne la laisse tourner sans toucher une
	 * planche, et tous les gestes se comparent. Jugés jusqu'au bout, ceux d'un seul coude font 16 700 instants, et la scène se fige
	 * jusqu'à un dixième de seconde quand quelqu'un part avec sa caisse.
	 */
	public function testATightCornerJudgesNoGestureToTheEndOnceItIsLost(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field());
			const [farmer] = crew.farmers;
			crew.equip(farmer, "crate");

			let judged = 0;
			const { crateExcess } = SceneCrew.prototype;
			crew.crateExcess = function(...at) {
				judged++;
				return crateExcess.apply(this, at);
			};

			// Par le bout d\'un passe-pied, de chaque voisin à chaque autre
			const { p, links } = crew.nodes[crew.alleys[5].bottom];
			const corners = links.flatMap(([from]) => links.filter(([to]) => to !== from).map(([to]) => {
				judged = 0;
				crew.manoeuvres.clear();
				crew.crateManoeuvre(crew.nodes[from].p, p, crew.nodes[to].p);
				return judged;
			}));

			emit({ corners: corners.length, tight: corners.filter(count => count > 4000).length, most: Math.max(...corners) });
		');

		if($this->assertDecorPresent(($result['tight'] ?? 0) > 0, 'un coude où tous les gestes se comparent ('.json_encode($result).')') === FALSE) {
			return;
		}

		$this->assertTrue($result['most'] < 8350, 'le pire coude juge moins de la moitié des 16 700 instants : '.$result['most']);

	}

	public function testHandsHoldTheToolOfTheWeek(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field({ members: 1 }), { [WEEKS[0]]: work("harvest", 1), [WEEKS[1]]: work("plant", 2), [WEEKS[2]]: work("hoe", 3), [WEEKS[3]]: work("fork", 4) });
			show(crew, WEEKS[0]);
			play(crew, .05);
			const [farmer] = present(crew);
			let swaps = 0;

			const weeks = WEEKS.slice(0, 4).map(monday => {
				show(crew, monday);
				const poses = new Set();
				let before = held(crew, farmer).join();
				play(crew, 8, () => {
					const now = held(crew, farmer).join();
					swaps += (now !== before && farmer.shown > 0) ? 1 : 0;
					before = now;
					if(farmer.goal === 1 && farmer.path.length === 0 && farmer.pose !== "stand" && farmer.task.work === crew.seatOf(farmer).work) {
						poses.add(farmer.pose);
					}
				});
				return [farmer.task.work, held(crew, farmer), [...poses]];
			});

			emit({ weeks, swaps });
		');

		$this->assertEquals([
			['harvest', ['crate'], ['crouch']],
			['plant', [], ['crouch']],
			['hoe', ['hoe'], ['hoe']],
			['fork', ['fork'], ['hoe']]
		], $result['weeks'] ?? NULL, 'la caisse à la récolte, les mains nues à la plantation, la houe puis la fourche, et rien d\'autre en main : '.json_encode($result));
		$this->assertEquals(0, $result['swaps'], 'ce qu\'elle tient ne change jamais sous les yeux');

	}

	/**
	 * Les six corps anonymes et un avatar en doudoune, à la houe puis à la fourche, sur un terrain plat puis en pente : à chaque image
	 * d'un coup, les deux poings sont sur le bois, écartés, et au bas du coup le fer touche la planche sans y disparaitre. La fourche, qui
	 * frappe à droite des pieds, mord autant en pente qu'à plat, sur des planches en biais du plan.
	 */
	public function testBothHandsHoldTheToolThatStrikesTheGround(): void {

		$result = $this->run($this->getAvatars().$this->getWork().'
			const RISE = .1;
			const planned = field({ members: 7, beds: 16, turn: 2 * Math.PI / 3 });
			planned.columns.crew = ["date", "members", "team"];
			planned.team = [{ fiche: wearing("doudoune-longue"), upload: null }, ...Array(6).fill(null)];
			planned.crew = planned.crew.map(([date, members]) => [date, members, [0, 1, 2, 3, 4, 5, 6]]);
			const avatars = await prepareAvatars(planned);

			// La distance de `p` au plus proche des triangles de l\'outil
			const [face, near, corner] = [new THREE.Triangle(), new THREE.Vector3(), new THREE.Vector3()];
			const wood = (mesh, p) => {
				const { position } = mesh.geometry.attributes;
				let least = Infinity;
				for(let i = 0; i < position.count; i += 3) {
					face.setFromAttributeAndIndices(position, i, i + 1, i + 2);
					[face.a, face.b, face.c].forEach(point => point.applyMatrix4(mesh.matrixWorld));
					least = Math.min(least, face.closestPointToPoint(p, near).distanceTo(p));
				}
				return least;
			};

			// Le bas de l\'outil au-dessus de la terre qui est sous lui
			const over = ({ geometry }, mesh, ground) => {
				const { position } = mesh.geometry.attributes;
				let low = corner.set(0, Infinity, 0).clone();
				for(let i = 0; i < position.count; i++) {
					corner.fromBufferAttribute(position, i).applyMatrix4(mesh.matrixWorld);
					low = (corner.y < low.y) ? corner.clone() : low;
				}
				return low.y - geometry.height(low.x, -low.z) - ground;
			};

			const strike = (kind, slope) => {
				const crew = mount(planned, { [WEEKS[0]]: work(kind, ...Array.from({ length: 16 }, (_, bed) => bed + 1)) }, { avatars, rise: () => RISE });
				crew.geometry.height = (x, n) => slope * (x + n);
				show(crew, WEEKS[0]);
				const seen = new Map();
				play(crew, 14, () => present(crew).filter(({ shown, pose, facing, heading, path }) => shown === 1 && pose === "hoe" && SceneCrew.turnGap(heading, facing) < 1e-9 && path.length === 0).forEach(farmer => {
					farmer.root.updateWorldMatrix(true, true);
					const { arms, elbows, fists, tool: { mesh } } = farmer.body;
					const hands = arms.map((arm, k) => elbows[k].localToWorld(fists[k].clone().sub(elbows[k].position)));
					const height = over(crew, mesh, RISE);
					const one = seen.get(farmer) ?? { off: 0, apart: Infinity, low: Infinity, high: 0 };
					seen.set(farmer, { ...one, off: Math.max(one.off, ...hands.map(hand => wood(mesh, hand))), apart: Math.min(one.apart, hands[0].distanceTo(hands[1])), low: Math.min(one.low, height), high: Math.max(one.high, height) });
				}));
				return [...seen.values()];
			};

			emit(Object.fromEntries(["hoe", "fork"].flatMap(kind => [0, .06].map(slope => [kind + " " + slope, strike(kind, slope)]))));
		');

		$this->assertEquals(['hoe 0', 'hoe 0.06', 'fork 0', 'fork 0.06'], array_keys($result), 'la houe et la fourche, à plat et en pente');

		foreach($result as $case => $people) {
			$this->assertEquals(7, count($people), $case.' : les six corps et l\'avatar en doudoune sont au travail');
			$this->assertTrue(max(array_column($people, 'off')) < 0.04, $case.' : aucun des deux poings ne quitte le manche, à '.json_encode(array_column($people, 'off')).' m du bois au pire');
			$this->assertTrue(min(array_column($people, 'apart')) > 0.3, $case.' : et ils le tiennent à deux endroits, à '.json_encode(array_column($people, 'apart')).' m l\'un de l\'autre');
			$this->assertTrue(max(array_column($people, 'low')) < 0.01, $case.' : le fer descend jusqu\'à la planche, à '.json_encode(array_column($people, 'low')).' m d\'elle');
			$this->assertTrue(min(array_column($people, 'low')) > -0.07, $case.' : sans y disparaitre, à '.json_encode(array_column($people, 'low')).' m d\'elle');
			$this->assertTrue(min(array_column($people, 'high')) > 0.35, $case.' : et se relève, à '.json_encode(array_column($people, 'high')).' m');
		}

		$gaps = array_map(fn($flat, $sloping) => abs($sloping - $flat), array_column($result['fork 0'], 'low'), array_column($result['fork 0.06'], 'low'));
		$this->assertTrue(max($gaps) < 0.015, 'la fourche mord autant en pente qu\'à plat, à un centimètre et demi près : '.json_encode($gaps).' m d\'écart');

	}

	/**
	 * Une prise se mesure sur les bras du corps : les coudes que la houe a pliés mettraient la caisse hors de leur portée.
	 */
	public function testTheCrateFollowsTheHoe(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field({ members: 6, beds: 16 }), { [WEEKS[0]]: work("hoe", 1, 2, 3, 4, 5, 6, 7, 8), [WEEKS[1]]: work("harvest", 1, 2, 3, 4, 5, 6, 7, 8), [WEEKS[2]]: [] });
			const folded = () => Math.max(...present(crew).flatMap(({ body }) => body.elbows.map(({ quaternion: { w } }) => 2 * Math.acos(Math.min(1, Math.abs(w))))));
			show(crew, WEEKS[0]);
			play(crew, 6);
			const hoeing = folded();
			show(crew, WEEKS[1]);
			play(crew, 25);
			emit({ hoeing, picking: folded(), hands: present(crew).map(farmer => held(crew, farmer).join()) });
		');

		if($this->assertDecorPresent(($result['hoeing'] ?? 0) > 0.3, 'des coudes pliés sur la houe ('.json_encode($result).')') === FALSE) {
			return;
		}

		$this->assertEquals([6, []], [count($result['hands']), array_values(array_diff($result['hands'], ['crate', 'barrow']))], 'la semaine suivante, chacun des six corps tient sa caisse ou sa brouette : '.json_encode($result['hands']));
		$this->assertTrue($result['picking'] < 1e-6, 'bras dépliés : '.$result['picking'].' rad');

	}

	/**
	 * Ce qui se cueille est rouge à la planche 1 et bleu à la 2. La caisse part vide, se remplit en trois paliers de plus en plus hauts,
	 * et repart vide à la planche suivante, où elle prend sa couleur.
	 */
	public function testTheCrateFillsWithTheCropOfItsBed(): void {

		$result = $this->run($this->getWork().$this->getLoads().'
			const crew = mount(field({ members: 1 }), { [WEEKS[0]]: work("harvest", 1, 2) }, { load: ({ bed }) => crop((bed === 1) ? "red" : "blue") });
			show(crew, WEEKS[0]);
			const seen = [];
			play(crew, 150, () => present(crew).filter(({ shown }) => shown === 1).forEach(farmer => {
				const now = { bed: farmer.task.bed, walks: farmer.path.length > 0, ...load(farmer.crate.geometry) };
				if(["bed", "color", "height"].some(key => now[key] !== seen.at(-1)?.[key])) {
					seen.push({ ...now, at: images / 60 });
				}
			}));
			emit(seen);
		');

		$this->assertTrue(count($result) >= 8, 'deux planches cueillies en deux minutes et demie : '.json_encode($result));

		if(count($result) < 8) {
			return;
		}

		$first = array_slice($result, 0, 4);
		$color = ($first[0]['bed'] === 1) ? 'red' : 'blue';

		$this->assertEquals([NULL, $color, $color, $color], array_column($first, 'color'), 'une caisse vide, puis trois paliers à la couleur de sa planche');
		$this->assertEquals(1, count(array_unique(array_column($first, 'bed'))), 'à la même planche');

		$heights = array_column($first, 'height');
		$this->assertTrue($heights[1] < $heights[2] and $heights[2] < $heights[3], 'chaque palier est plus haut que le précédent : '.json_encode($heights));
		$this->assertTrue($first[1]['at'] > 3 and $first[3]['at'] > 20 and $first[3]['at'] < 45, 'le premier après quelques secondes, le dernier en moins de trois quarts de minute : '.json_encode(array_column($first, 'at')));

		$next = array_values(array_filter($result, fn($state) => $state['bed'] !== $first[0]['bed'] and $state['walks'] === FALSE));

		$this->assertEquals([NULL, ($color === 'red') ? 'blue' : 'red'], array_slice(array_column($next, 'color'), 0, 2), 'à la planche suivante, vide, puis à sa couleur : '.json_encode($next));

	}

	/**
	 * Une caisse commencée ne se vide qu'à la planche suivante, ou quand la planche passe à une autre culture : ni la semaine d'après à la
	 * même planche, en lecture ou non, ni le tour d'après quand c'est la seule à récolter. Qui y revient après une semaine sans travail la
	 * recommence.
	 */
	public function testAStartedCrateIsNotEmptiedOnTheSpot(): void {

		$result = $this->run($this->getWork().$this->getLoads().'
			const levels = (second, playing, seconds, { rest = false } = {}) => {
				let color = "red";
				const crew = mount(field({ members: 1 }), { [WEEKS[0]]: work("harvest", 1), [WEEKS[1]]: work("harvest", 1), [WEEKS[2]]: [] }, { load: () => crop(color) });
				show(crew, WEEKS[0]);
				const seen = [];
				const read = () => present(crew).filter(({ shown }) => shown === 1).forEach(farmer => {
					const level = SceneCrew.level(farmer);
					if(level !== seen.at(-1)) {
						seen.push(level);
					}
				});
				play(crew, 25, read);
				// Encore à côté de sa planche quand la semaine suivante l\'y rappelle, il y revient à pied, sans fondu
				if(rest) {
					show(crew, WEEKS[2]);
					play(crew, .5, read);
				}
				if(second !== null) {
					color = second;
					show(crew, WEEKS[1], { playing });
				}
				play(crew, seconds, read);
				return seen;
			};
			emit({ week: levels("red", false, 40), playing: levels("red", true, 8), turns: levels(null, false, 180), crop: levels("blue", false, 40), rest: levels("red", false, 50, { rest: true }) });
		');

		foreach(['week' => 'la semaine d\'après à la même planche', 'playing' => 'pendant la lecture', 'turns' => 'au tour d\'après de la seule planche'] as $case => $label) {
			$this->assertEquals([0, 1, 2, 3], $result[$case] ?? NULL, $label.', une caisse commencée finit de se remplir sans se vider : '.json_encode($result[$case] ?? NULL));
		}

		foreach(['crop' => 'à une autre culture', 'rest' => 'après une semaine sans travail'] as $case => $label) {
			$this->assertEquals([0, 1, 2, 0, 1, 2, 3], $result[$case] ?? NULL, $label.', elle repart vide : '.json_encode($result[$case] ?? NULL));
		}

	}

	/**
	 * Une semaine qui change pendant qu'il va à la planche suivante ne vide pas sa caisse en chemin : elle repart vide à l'arrivée, à la
	 * même culture aussi.
	 */
	public function testTheCrateEmptiesOnArrival(): void {

		$result = $this->run($this->getWork().$this->getLoads().'
			const crew = mount(field({ members: 1 }), { [WEEKS[0]]: work("harvest", 1, 2), [WEEKS[1]]: work("harvest", 1, 2) }, { load: () => crop("red") });
			show(crew, WEEKS[0]);
			play(crew, 2);
			const [farmer] = present(crew);

			// Une image à la fois, trois minutes au plus
			const until = reached => {
				for(let i = 0; i < 10800 && reached() === false; i++) {
					play(crew, 1 / 60);
				}
			};

			const { bed } = farmer.task;
			until(() => farmer.path.length > 0 && farmer.task.bed !== bed);
			const before = SceneCrew.level(farmer);
			show(crew, WEEKS[1]);
			const walked = new Set();
			until(() => {
				if(farmer.path.length > 0) {
					walked.add(SceneCrew.level(farmer));
				}
				return farmer.path.length === 0;
			});

			emit({ before, walked: [...walked], arrived: SceneCrew.level(farmer) });
		');

		if($this->assertDecorPresent(($result['before'] ?? 0) > 0 and count($result['walked'] ?? []) > 0, 'quelqu\'un en chemin avec une caisse commencée ('.json_encode($result).')') === FALSE) {
			return;
		}

		$this->assertEquals([$result['before']], $result['walked'], 'en chemin, elle garde ce qu\'elle porte');
		$this->assertEquals(0, $result['arrived'], 'à l\'arrivée, elle est vide');

	}

	/**
	 * Personne ne voit une caisse se remplir pendant la lecture, où l'on reste trois secondes à une planche, ni quand l'équipe est immobile :
	 * elle est pleine avant de repartir, et pleine tout de suite.
	 */
	public function testTheCrateIsFullBeforeThePlaybackLeaves(): void {

		$result = $this->run($this->getWork().$this->getLoads().'
			const levels = (still, playing, seconds) => {
				const crew = mount(field({ members: 1 }), { [WEEKS[0]]: work("harvest", 1, 2) }, { still, load: () => crop("red") });
				show(crew, WEEKS[0], { playing });
				const seen = new Set();
				play(crew, seconds, () => present(crew).filter(({ shown }) => shown === 1).forEach(farmer => seen.add(SceneCrew.level(farmer))));
				return [...seen];
			};
			emit({ playing: levels(false, true, 4), still: levels(true, false, 1) });
		');

		$this->assertEquals([0, 1, 2, 3], $result['playing'] ?? NULL, 'pendant la lecture, les trois paliers passent en quatre secondes, fondu compris');
		$this->assertEquals([3], $result['still'] ?? NULL, 'immobile, elle est pleine dès la première image');

	}

	/**
	 * À la récolte, la brouette porte ce qui se cueille et plus de terre, sans peser plus que le modèle. Qui part ensuite se promener la
	 * garde comme elle est, et qui revient après une absence a de nouveau la terre du modèle.
	 */
	public function testTheBarrowCarriesTheHarvestInsteadOfSoil(): void {

		$result = $this->run($this->getWork().$this->getLoads().'
			const built = field({ members: 3 });
			built.beds.forEach(bed => { bed.alleyWidth = 100; });
			const crew = mount(built, { [WEEKS[0]]: work("harvest", 1, 2, 3, 4), [WEEKS[1]]: [] }, { load: () => crop("red") });
			const pushed = () => present(crew).find(({ barrow }) => barrow !== null)?.barrow.geometry ?? null;
			const print = geometry => ({ soil: share(geometry, "#9a6b48"), ...load(geometry), triangles: geometry.attributes.position.count / 3 });

			show(crew, WEEKS[1]);
			play(crew, 3);
			const strolling = print(pushed());
			show(crew, WEEKS[0]);
			const levels = [];
			play(crew, 90, () => {
				const farmer = present(crew).find(({ task, shown, barrow }) => task !== null && shown === 1 && barrow !== null);
				if(farmer !== undefined && SceneCrew.level(farmer) === levels.length) {
					levels.push(print(farmer.barrow.geometry));
				}
			});
			show(crew, WEEKS[1]);
			play(crew, 5);
			const kept = print(pushed());
			show(crew, WEEKS[1], { date: "2020-01-06" });
			play(crew, 5);
			const away = present(crew).length;
			show(crew, WEEKS[1]);
			play(crew, 5);
			emit({ strolling, levels, kept, away, back: print(pushed()) });
		');

		if($this->assertDecorPresent(($result['strolling']['soil'] ?? 0) > 0, 'une brouette de terre en promenade ('.json_encode($result).')') === FALSE) {
			return;
		}

		$this->assertEquals([0, 0, 0, 0], array_column($result['levels'], 'soil'), 'à la récolte, plus de terre, vide ou pleine');
		$this->assertEquals([NULL, 'red', 'red', 'red'], array_column($result['levels'], 'color'), 'mais ce qui se cueille');
		$this->assertTrue(max(array_column($result['levels'], 'triangles')) <= $result['strolling']['triangles'], 'sans un triangle de plus que le modèle, '.$result['strolling']['triangles'].' : '.json_encode(array_column($result['levels'], 'triangles')));
		$this->assertEquals(0, $result['kept']['soil'], 'la semaine sans travail qui suit, il se promène avec ce qu\'il a cueilli');
		$this->assertEquals([0, $result['strolling']], [$result['away'], $result['back']], 'et après un jour où personne ne vient, la terre du modèle est revenue');

	}

	/**
	 * Une caisse garnie n'est dans la scène que le temps de son palier : celles que personne ne porte à la fermeture se libèrent aussi.
	 */
	public function testClosingFreesEveryFilledCrate(): void {

		$result = $this->run($this->getWork().$this->getLoads().'
			const crew = mount(field({ members: 1 }), { [WEEKS[0]]: work("harvest", 1, 2) }, { load: () => crop("red") });
			show(crew, WEEKS[0]);
			play(crew, 45);
			const [{ gear: { crate } }] = present(crew);
			const made = [crate.garnish, ...crew.loads.values()], freed = new Set();
			made.forEach(geometry => geometry.addEventListener("dispose", () => freed.add(geometry)));
			crew.dispose();
			emit({ made: made.length, freed: freed.size });
		');

		$this->assertEquals(5, $result['made'] ?? NULL, 'la caisse de promenade, la vide et les trois paliers');
		$this->assertEquals(5, $result['freed'] ?? NULL, 'toutes libérées');

	}

	/**
	 * Le modèle qu'un membre a téléversé a les bras de son auteur : il travaille accroupi, les mains nues, là où un avatar composé prend
	 * la houe ou la fourche, et une caisse qu'il ne peut pas tenir ne fait pas tomber la scène.
	 */
	public function testAnUploadedModelWorksBareHanded(): void {

		$result = $this->run($this->getAvatars().$this->getWork().'
			loaded.uploaded = () => loaded.avatar.build(structuredClone(fiche));

			const staffed = async upload => {
				const built = field({ members: 1 });
				built.columns.crew = ["date", "members", "team"];
				built.team = [{ fiche, upload }];
				built.crew = built.crew.map(([date, members]) => [date, members, [0]]);
				return mount(built, { [WEEKS[0]]: work("hoe", 1), [WEEKS[1]]: work("fork", 2), [WEEKS[2]]: work("harvest", 3) }, { avatars: await prepareAvatars(built) });
			};

			const at = (crew, monday) => {
				show(crew, monday);
				play(crew, 8);
				return present(crew).map(farmer => [farmer.uploaded, farmer.task.work, held(crew, farmer)]);
			};

			const upload = { url: "/modele", index: {} };
			const [composed, uploaded, short] = [await staffed(null), await staffed(upload), await staffed(upload)];
			const works = crew => WEEKS.slice(0, 3).map(monday => at(crew, monday));
			const free = { composed: works(composed), uploaded: works(uploaded) };

			// Ses bras ne vont pas jusqu\'à la caisse
			const { hold } = socle.figure;
			socle.figure.hold = () => {
				throw new Error("bras trop courts");
			};
			const stuck = works(short);
			socle.figure.hold = hold;

			emit({ ...free, stuck });
		');

		$this->assertEquals([[[FALSE, 'hoe', ['hoe']]], [[FALSE, 'fork', ['fork']]], [[FALSE, 'harvest', ['crate']]]], $result['composed'] ?? NULL, 'témoin : un avatar composé prend la houe, la fourche et la caisse');
		$this->assertEquals([[[TRUE, 'hoe', []]], [[TRUE, 'fork', []]], [[TRUE, 'harvest', ['crate']]]], $result['uploaded'] ?? NULL, 'un modèle téléversé n\'a ni houe ni fourche, et porte la caisse');
		$this->assertEquals([[[TRUE, 'hoe', []]], [[TRUE, 'fork', []]], [[TRUE, 'harvest', []]]], $result['stuck'] ?? NULL, 'quand il ne peut pas la tenir, il cueille les mains nues');

	}

	/**
	 * La main qui cueille passe au-dessus de la planche cueillie, où qu'elle soit de part et d'autre du corps, et qui plante, bine ou
	 * épand a la sienne en face.
	 */
	public function testWorkersReachTheirOwnBed(): void {

		$result = $this->run($this->getWork().'
			const weeks = {};
			WEEKS.forEach((monday, index) => {
				weeks[monday] = work(["harvest", "plant", "harvest", "hoe", "harvest", "fork", "harvest", "harvest"][index], ...[1, 4, 7, 10].map(bed => bed + index % 3));
			});

			const crew = mount(field({ members: 4 }), weeks);
			const picks = [], faces = [];

			WEEKS.forEach(monday => {

				show(crew, monday);
				play(crew, 12);
				const near = new Map();

				// Un aller et retour de la main dure moins de trois secondes
				play(crew, 3, () => present(crew).filter(({ goal, path, task }) => goal === 1 && path.length === 0 && task !== null).forEach(farmer => {

					// Arrivé dans le rang, il lui faut un instant pour se tourner
					if(SceneCrew.turnGap(farmer.heading, farmer.facing) > .01) {
						return;
					}

					if(farmer.task.work !== "harvest") {
						faces.push(crew.beds.filter(({ id }) => id === farmer.task.bed).map(({ origin, w, width }) => {
							const ahead = crew.ahead(farmer), across = (farmer.at.x - origin.x) * w.x + (farmer.at.n - origin.n) * w.n;
							return (ahead.x * w.x + ahead.n * w.n) * ((across < width / 2) ? 1 : -1);
						})[0]);
					} else if(farmer.pose === "crouch") {
						farmer.root.updateWorldMatrix(true, true);
						const { frames, hand } = near.get(farmer) ?? { frames: 0, hand: Infinity };
						const { x, z } = farmer.body.arms[farmer.pick].localToWorld(farmer.body.fists[farmer.pick].clone());
						const reached = gap(crew, farmer.task.bed, { x, n: -z });
						near.set(farmer, { frames: frames + 1, arm: farmer.pick, hand: Math.min(hand, reached) });
					}

				}));

				// Qui a fait un pas entre-temps n\'a pas fini son geste
				near.forEach(({ frames, arm, hand }, farmer) => {
					if(frames === 180) {
						picks.push([arm, hand, gap(crew, farmer.task.bed, farmer.at)]);
					}
				});

			});

			emit({ picks, turned: faces.length, least: Math.min(...faces) });
		');

		$picks = $result['picks'] ?? [];
		$arms = array_values(array_unique(array_column($picks, 0)));
		sort($arms);

		if($this->assertDecorPresent($arms === [0, 1] and $result['turned'] > 0, 'des planches cueillies de chaque côté du corps, et d\'autres plantées ou binées ('.json_encode($result).')') === FALSE) {
			return;
		}

		foreach($picks as [$arm, $hand, $body]) {
			$this->assertTrue($body > 0, 'le corps reste dans le passe-pied, à '.round($body, 2).' m de la planche');
			$this->assertTrue($hand < 1e-6, 'la main '.($arm === 0 ? 'droite' : 'gauche').' va au-dessus de la planche cueillie, elle s\'arrête à '.round($hand, 2).' m');
		}

		$this->assertTrue($result['least'] > .99, 'qui plante, bine ou épand a sa planche en face : '.$result['least']);

	}

	public function testAWideLaneKeepsWorkersAtTheirBed(): void {

		$result = $this->run($this->getWork().'
			// Deux planches du même jardin, un passage de plus de six mètres entre elles
			const crew = mount(field({ beds: 2, members: 2, away: 6, from: 1, north: 0 }), { [WEEKS[0]]: work("hoe", 1) });
			let farthest = 0;
			show(crew, WEEKS[0]);
			play(crew, 60, () => present(crew).filter(({ shown, path }) => shown === 1 && path.length === 0).forEach(farmer => {
				farthest = Math.max(farthest, gap(crew, farmer.task.bed, farmer.at));
			}));
			emit({ lane: Math.max(...present(crew).map(({ alley }) => alley.beds.length)), farthest });
		');

		if($this->assertDecorPresent(($result['lane'] ?? 0) === 2, 'une personne dans le passage entre les deux planches ('.json_encode($result).')') === FALSE) {
			return;
		}

		$this->assertTrue($result['farthest'] > 0 and $result['farthest'] < .81, 'elle bine au bord de sa planche, pas au milieu du passage : '.round($result['farthest'], 2).' m');

	}

	public function testWithoutWorkPeopleOnlyWalkAndStand(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field({ members: 4 }), { [WEEKS[0]]: work("hoe", 1) });
			const poses = (monday, settle) => {
				show(crew, monday);
				play(crew, settle);
				const seen = new Map(present(crew).map(({ key }) => [key, new Set()]));
				play(crew, 30, () => present(crew).forEach(({ key, pose }) => seen.get(key).add(pose)));
				return present(crew).map(({ key, task }) => [task?.work ?? null, [...seen.get(key)].sort()]);
			};
			emit({ short: poses(WEEKS[0], 3), empty: poses(WEEKS[1], 15) });
		');

		$short = $result['short'] ?? [];

		$this->assertEquals([2, 2], [count(array_filter($short, fn(array $farmer) => $farmer[0] === 'hoe')), count(array_filter($short, fn(array $farmer) => $farmer[0] === NULL))], 'une seule planche à biner, longée par deux passe-pieds, occupe deux personnes sur quatre');
		$this->assertEquals(4, count($result['empty'] ?? []), 'les quatre personnes sont là la semaine sans travail');

		foreach([...array_filter($short, fn(array $farmer) => $farmer[0] === NULL), ...$result['empty']] as [$work, $poses]) {
			$this->assertEquals([NULL, []], [$work, array_values(array_diff($poses, ['stand', 'walk']))], 'qui n\'a rien au planning marche et s\'arrête, sans aucun geste de travail : '.json_encode($poses));
		}

	}

	/**
	 * « Moins d'animations » : la semaine montrée se voit d'un coup, immobile, la même quel que soit le chemin pris sur la frise.
	 */
	public function testReducedMotionShowsTheWeekAtOnce(): void {

		$result = $this->run($this->getWork().'
			const works = {
				[WEEKS[0]]: work("hoe", 1, 2, 3, 4),
				[WEEKS[1]]: [...work("harvest", 1, 2), ...work("hoe", 3)],
				[WEEKS[2]]: [...work("plant", 2, 3), ...work("hoe", 1)]
			};
			const print = crew => present(crew).map(farmer => {
				const places = [];
				farmer.root.updateWorldMatrix(true, true);
				farmer.root.traverse(object => places.push(...object.matrixWorld.elements.map(value => Math.round(value * 1e6))));
				return [farmer.root.visible, farmer.task?.work ?? null, places.join(" ")];
			});

			const through = weeks => {
				const crew = mount(field({ members: 3 }), works, { still: true });
				play(crew, .05);
				return weeks.map(week => {
					show(crew, WEEKS[week]);
					play(crew, 1 / 60);
					const first = print(crew);
					play(crew, 20);
					return { first, still: JSON.stringify(print(crew)) === JSON.stringify(first) };
				}).at(-1);
			};

			const [direct, long] = [through([1]), through([0, 2, 0, 1])];
			emit({ shown: direct.first.filter(([visible]) => visible).length, works: [...new Set(direct.first.map(([, work]) => work))].sort(), still: [direct.still, long.still], same: JSON.stringify(direct.first) === JSON.stringify(long.first) });
		');

		$this->assertEquals(3, $result['shown'] ?? NULL, 'dès la première image, les trois personnes se voient');
		$this->assertEquals(['harvest', 'hoe'], $result['works'] ?? NULL, 'aux deux travaux de la semaine montrée');
		$this->assertEquals([TRUE, TRUE], $result['still'] ?? NULL, 'elles ne bougent plus pendant vingt secondes');
		$this->assertTrue($result['same'] ?? FALSE, 'et sont aux mêmes places après d\'autres semaines');

	}

	public function testPlaybackLeavesABedAfterThreeSeconds(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field({ members: 1, away: 50 }), { [WEEKS[0]]: work("hoe", 1, 2, 3), [WEEKS[1]]: work("hoe", 9, 10, 11) });
			const state = seconds => {
				play(crew, seconds);
				return present(crew).map(({ task, shown }) => [task.bed > 8, shown]);
			};
			show(crew, WEEKS[0], { playing: true });
			const first = state(1.5);
			show(crew, WEEKS[1], { playing: true });
			emit([first, state(1), state(4)]);
		');

		$this->assertEquals([[[FALSE, 1]], [[FALSE, 1]], [[TRUE, 1]]], $result, 'pendant la lecture, elle finit ses trois secondes à la planche de la semaine passée, puis parait à celle de la semaine montrée');

	}

	public function testWhatIsPickedUpWhileFadedKeepsItsSize(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field({ members: 1, away: 50 }), { [WEEKS[0]]: work("hoe", 1, 2), [WEEKS[1]]: work("harvest", 9, 10) });
			show(crew, WEEKS[0]);
			play(crew, 3);
			const [farmer] = present(crew);
			const before = held(crew, farmer);
			show(crew, WEEKS[1]);
			play(crew, 5);

			let finite = true;
			farmer.root.updateWorldMatrix(true, true);
			farmer.root.traverse(object => { finite &&= object.matrixWorld.elements.every(Number.isFinite); });

			const size = new THREE.Box3().setFromObject(farmer.crate).getSize(new THREE.Vector3());
			emit({ before, after: held(crew, farmer), finite, wide: Math.max(size.x, size.z) });
		');

		$this->assertEquals([['hoe'], ['crate']], [$result['before'] ?? NULL, $result['after'] ?? NULL], 'la houe laissée pour la caisse, le corps effacé entre les deux planches');
		$this->assertTrue($result['finite'] ?? FALSE, 'la caisse et les bras qui la tiennent ont une place');
		$this->assertTrue(($result['wide'] ?? 0) > .3, 'et elle garde sa taille : '.round($result['wide'] ?? 0, 2).' m');

	}

	public function testAnElementOfTheDecorMovesOnlyWhoItCovers(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field({ members: 2 }), { [WEEKS[0]]: [...work("hoe", 2), ...work("plant", 9)] });
			show(crew, WEEKS[0]);
			play(crew, 2);

			const [covered, ...others] = present(crew);
			const { origin, u, w, length, width } = crew.beds.find(({ id }) => id === covered.task.bed);
			const solid = { origin: { x: origin.x - u.x - w.x * .4, n: origin.n - u.n - w.n * .4 }, u, w, length: length + 2, width: width + .8 };
			const inside = ({ x, n }) => {
				const along = (x - solid.origin.x) * u.x + (n - solid.origin.n) * u.n, across = (x - solid.origin.x) * w.x + (n - solid.origin.n) * w.n;
				return along > 0 && along < solid.length && across > 0 && across < solid.width;
			};
			const places = () => others.map(({ at, task }) => [at.x, at.n, task.bed]);

			const before = places();
			const was = inside(covered.at);
			crew.reroute(crew.geometry, [solid], []);
			const after = places();

			let lost = 0, entered = 0;
			play(crew, 60, () => present(crew).forEach(({ alley, task, at }) => {
				lost += (crew.alleys.includes(alley) && (task === null || task.alley === alley)) ? 0 : 1;
				entered += inside(at) ? 1 : 0;
			}));

			emit({ was, before, after, lost, entered, seen: present(crew).length });
		');

		if($this->assertDecorPresent(($result['was'] ?? FALSE) === TRUE, 'quelqu\'un là où l\'élément se pose ('.json_encode($result).')') === FALSE) {
			return;
		}

		$this->assertEquals($result['before'], $result['after'], 'l\'autre personne reste à sa planche');
		$this->assertEquals([2, 0, 0], [$result['seen'], $result['lost'], $result['entered']], 'pendant une minute, les deux sont là, chacun dans un passe-pied qui existe, personne dans l\'élément posé');

	}

	/**
	 * Le planning d'une saison se lit une fois la scène à l'écran : pas avant sa première image, ni dans le même temps libre que les
	 * places qu'il donne, ni une fois la scène fermée.
	 */
	public function testThePlanningIsReadAfterTheFirstImage(): void {

		$result = $this->run($this->getWork().'
			let reads = 0;
			const watched = built => {
				const crew = mount(built);
				crew.assign(() => {
					reads++;
					return new Map([[WEEKS[0], work("hoe", 1, 2)]]);
				});
				show(crew, WEEKS[0]);
				return crew;
			};
			const state = crew => [reads, crew.works !== null, present(crew).length];

			const crew = watched(field());
			drain();
			const steps = [state(crew)];
			crew.update(1000);
			steps.push(state(crew));
			idles.shift()?.();
			steps.push(state(crew));
			idles.shift()?.();
			steps.push(state(crew));

			reads = 0;
			const closed = watched(field());
			closed.update(1000);
			closed.dispose();
			drain();

			emit({ steps, closed: reads });
		');

		$this->assertEquals([[0, FALSE, 0], [0, FALSE, 0], [1, FALSE, 0], [1, TRUE, 2]], $result['steps'] ?? NULL, 'rien avant la première image ni pendant elle, la lecture dans un temps libre, les places dans le suivant');
		$this->assertEquals(0, $result['closed'] ?? NULL, 'une scène fermée ne lit plus son planning');

	}

	public function testAPlanningThatCannotBeReadLeavesTheCrewWalking(): void {

		$result = $this->run($this->getWork().'
			const crew = mount(field({ members: 3 }));
			crew.assign(() => {
				throw new Error("planning illisible");
			});
			show(crew, WEEKS[0]);
			crew.update(++images * 1000 / 60);

			let error = null;
			try {
				drain();
			} catch({ message }) {
				error = message;
			}

			play(crew, 5);
			emit({ error, crew: present(crew).map(({ shown, task }) => [shown, task]) });
		');

		$this->assertEquals('planning illisible', $result['error'] ?? NULL, 'l\'erreur remonte');
		$this->assertEquals(array_fill(0, 3, [1, NULL]), $result['crew'] ?? NULL, 'et les trois présents sont là, sans travail');

	}

	/**
	 * La page publique ne reçoit aucune présence (`testContent()` dans `production/map/test/ScenePublic.t.php`) : sans équipe, la scène
	 * ne lit pas le planning.
	 */
	public function testWithoutACrewThePlanningIsNotRead(): void {

		$result = $this->run($this->getWork().'
			const reads = built => {
				let count = 0;
				const crew = mount(built);
				crew.assign(() => {
					count++;
					return new Map();
				});
				show(crew, WEEKS[0]);
				play(crew, 1);
				return [count, present(crew).length];
			};
			emit([reads(field()), reads({ ...field(), crew: [] })]);
		');

		$this->assertEquals([[1, 2], [0, 0]], $result, 'le planning se lit une fois pour une équipe de deux, et jamais quand le plan n\'a personne');

	}

	/**
	 * L'équipe du plan avec ses avatars (`SceneCrew.prepare()`, lot 4b de A9) : un présent qui a un avatar paraît sous son
	 * corps à lui, le garde d'un jour à l'autre et ne porte que la caisse ou la brouette ; un modèle téléversé que la fabrique
	 * ne sait pas monter laisse la composition ; sans aucun avatar dans `plan.team`, `prepare()` rend null sans rien charger,
	 * et l'équipe reste celle de `CAST`.
	 */
	public function testCrewMountsTheAvatars(): void {

		$result = $this->run($this->getAvatars().'
			const built6 = plan({ beds: 6, planted: 2 });
			built6.columns.crew = ["date", "members", "team"];
			built6.team = [{ fiche, upload: null }, null, { fiche, upload: { url: "/modele", index: {} } }];
			built6.crew = [["2026-06-15", 3, [0, 1, 2]], ["2026-06-16", 2, [0, 1]], ["2026-06-17", 1, [2]]];

			const avatars = await prepareAvatars(built6);

			const crew = new SceneCrew(socle, built6, new ScenePlanGeometry(built6), new THREE.Group(), null, [], [], random, avatars);
			drain();
			const week = Array.from({ length: 7 }, (_, k) => "2026-06-" + String(15 + k).padStart(2, "0"));
			const shown = () => crew.farmers.filter(farmer => farmer.on).map(farmer => crew.cast.includes(farmer) ? "cast " + farmer.role : "avatar " + farmer.role);

			crew.staff("2026-06-15", week, false, 1);
			const first = shown();
			const actor = crew.actors.get(0);

			crew.staff("2026-06-16", week, false, 1);
			const second = shown();
			const kept = crew.actors.get(0) === actor && actor.on;

			crew.staff("2026-06-17", week, false, 1);
			const third = shown();
			const fallback = crew.actors.get(2).body.root.children.length > 0 && crew.actors.get(0).on === false;

			crew.staff("2026-06-15", week, true, 1);
			const playing = shown();

			const prepared = (await SceneCrew.prepare({}, { team: [null, null] })) === null;

			// Un binaire lu avant le délai, puis un qui n\'arrive jamais : le premier annule son délai, le second tombe dessus
			const timers = new Map();
			context.setTimeout = (callback, ms) => {
				timers.set(timers.size + 1, callback);
				return timers.size;
			};
			context.clearTimeout = id => timers.delete(id);

			const readInitial = SceneLoader.read;
			SceneLoader.read = () => Promise.resolve(new ArrayBuffer(4));
			const fast = await SceneLoader.readUpload({ url: "/modele", index: {} });
			const pending = timers.size;

			SceneLoader.read = () => new Promise(() => {});
			const slow = SceneLoader.readUpload({ url: "/modele", index: {} });
			[...timers.values()].forEach(callback => callback());
			const late = await slow;
			SceneLoader.read = readInitial;

			emit({ first, second, third, kept, fallback, playing, actors: crew.actors.size, farmers: crew.farmers.length, prepared, fast: fast !== null && fast.buffer.byteLength === 4, pending, late: late === null });
		');

		$this->assertEquals(['cast hoe', 'avatar crate', 'avatar crate'], $result['first'] ?? NULL, 'le 15 : les deux avatars à leur geste, et un corps anonyme pour le présent sans avatar');
		$this->assertEquals(['cast hoe', 'avatar crate'], $result['second'] ?? NULL, 'le 16 : l\'avatar du rang 0 et le présent sans avatar');
		$this->assertTrue($result['kept'] ?? FALSE, 'le rang 0 garde son corps d\'un jour à l\'autre');
		$this->assertEquals(['avatar crate'], $result['third'] ?? NULL, 'le 17 : le rang 2 seul');
		$this->assertTrue($result['fallback'] ?? FALSE, 'un binaire illisible laisse la composition, montée');
		$this->assertEquals(3, count($result['playing'] ?? []), 'pendant la lecture, l\'équipe du jour le plus chargé de la semaine');
		$this->assertEquals(2, $result['actors'] ?? NULL, 'un corps par avatar paru, gardé');
		$this->assertEquals(11, $result['farmers'] ?? NULL, 'les neuf corps anonymes et les deux avatars');
		$this->assertTrue($result['prepared'] ?? FALSE, 'sans avatar dans l\'équipe, prepare() rend null');
		$this->assertTrue($result['fast'] ?? FALSE, 'un binaire lu à temps arrive avec son modèle');
		$this->assertEquals(0, $result['pending'] ?? NULL, 'et son délai est annulé, sans rejet après la course');
		$this->assertTrue($result['late'] ?? FALSE, 'un binaire qui n\'arrive pas laisse la composition au bout du délai');

	}

	/**
	 * Construire le modèle d'un avatar prend plusieurs images (A3 de 3d-avatars, de 32 à 111 ms par modèle sur la structure 7) :
	 * l'équipe montée (`new SceneCrew()`) les fait construire un à un quand la page a le temps, et la lecture, qui fait paraître
	 * chaque avatar au premier jour où il est présent, n'en construit plus aucun, ni composé ni téléversé. Un avatar qui paraît
	 * avant que son modèle soit construit le construit en paraissant, une seule fois. `prepare()` seul ne fait rien construire, une
	 * scène fermée cesse de construire, et un modèle qui ne se construit pas laisse construire les suivants. L'attente d'un temps
	 * libre porte une échéance, sans laquelle la boucle de rendu laisserait la lecture construire les modèles.
	 */
	public function testCrewBuildsNoAvatarWhilePlaying(): void {

		$result = $this->run($this->getAvatars().'
			const built6 = plan({ beds: 6, planted: 2 });
			built6.columns.crew = ["date", "members", "team"];
			built6.team = [{ fiche, upload: null }, null, { fiche, upload: { url: "/modele", index: {} } }];
			built6.crew = [["2026-06-15", 1, [0]], ["2026-06-22", 3, [2, 1, 0]]];

			const avatars = await prepareAvatars(built6);

			let builds = 0;
			const { build } = loaded.avatar;
			const { uploaded } = loaded;
			loaded.avatar.build = value => {
				builds++;
				if(value.broken) {
					throw new Error("fiche illisible");
				}
				return build(value);
			};
			loaded.uploaded = (...values) => {
				builds++;
				return uploaded(...values);
			};

			const crew = new SceneCrew(socle, built6, new ScenePlanGeometry(built6), new THREE.Group(), null, [], [], random, avatars);
			drain();
			// Le compte part de la lecture : ce que la page a construit en ayant le temps n\'en fait pas partie
			builds = 0;
			const week = monday => Array.from({ length: 7 }, (_, k) => "2026-06-" + String(monday + k).padStart(2, "0"));

			crew.staff("2026-06-15", week(15), true, 1);
			const first = crew.actors.size;

			crew.staff("2026-06-22", week(22), true, 1);
			const played = builds;

			// Une page qui n\'a pas encore eu le temps : les deux avatars se construisent en paraissant, puis plus rien
			const early = await prepareAvatars(built6);
			const pending = idles.length;
			const crewEarly = new SceneCrew(socle, built6, new ScenePlanGeometry(built6), new THREE.Group(), null, [], [], random, early);
			const scheduled = idles.length;
			crewEarly.staff("2026-06-22", week(22), true, 1);
			const mounted = builds - played;
			drain();

			const drained = builds;

			// Une scène fermée avant que la page ait eu le temps ne construit plus rien
			const closing = await prepareAvatars(built6);
			new SceneCrew(socle, built6, new ScenePlanGeometry(built6), new THREE.Group(), null, [], [], random, closing).dispose();
			drain();
			const closed = builds - drained;

			// Un modèle qui ne se construit pas laisse construire les suivants
			const broken = { ...built6, team: [{ fiche: { ...fiche, broken: true }, upload: null }, null, { fiche, upload: null }] };
			const failing = await prepareAvatars(broken);
			new SceneCrew(socle, broken, new ScenePlanGeometry(broken), new THREE.Group(), null, [], [], random, failing);
			let thrown = 0;
			while(idles.length > 0) {
				try {
					idles.shift()();
				} catch(error) {
					thrown++;
				}
			}

			emit({ builds: played, first, actors: crew.actors.size, pending, scheduled, actorsEarly: crewEarly.actors.size, mounted, after: drained - played - mounted, closed, thrown, next: failing.team[2].model !== null, deadlines: [...new Set(deadlines.map(deadline => deadline === SceneCrew.BUILDING && deadline > 0))] });
		');

		$this->assertEquals(1, $result['first'] ?? NULL, 'la première semaine, l\'avatar du rang 0 paraît pendant la lecture');
		$this->assertEquals(2, $result['actors'] ?? NULL, 'la seconde, celui du rang 2, au modèle téléversé illisible, paraît à son tour');
		$this->assertEquals(0, $result['builds'] ?? NULL, 'aucun modèle ne se construit pendant la lecture, tous l\'ont été avant');
		$this->assertEquals(0, $result['pending'] ?? NULL, 'prepare() ne fait rien construire : une scène fermée pendant son chargement ne monte pas d\'équipe');
		$this->assertEquals(1, $result['scheduled'] ?? NULL, 'l\'équipe montée attend que la page ait le temps pour construire ses modèles');
		$this->assertEquals(2, $result['actorsEarly'] ?? NULL, 'les avatars d\'une page qui n\'a pas eu le temps paraissent quand même');
		$this->assertEquals(4, $result['mounted'] ?? NULL, 'en construisant leur modèle à ce moment : une composition, et un téléversé illisible qui retombe sur la sienne');
		$this->assertEquals(0, $result['after'] ?? NULL, 'un modèle construit en paraissant ne se reconstruit pas quand la page a le temps');
		$this->assertEquals(0, $result['closed'] ?? NULL, 'une scène fermée ne construit plus ses modèles');
		$this->assertEquals(1, $result['thrown'] ?? NULL, 'un modèle qui ne se construit pas lève');
		$this->assertTrue($result['next'] ?? FALSE, 'et le suivant se construit quand même');
		$this->assertEquals([TRUE], $result['deadlines'] ?? NULL, 'chaque modèle attend un temps libre avec une échéance : la boucle de rendu n\'en laisse presque jamais');

	}

	/**
	 * Le poste devant un abri, dans l'herbe et face à la bâche, n'est qu'un repli (lot 4c de A9) : un paysan ne s'y place, et ne s'y
	 * rend, que si aucun passe-pied libre ne convient à son geste. Chaque placement (`seat()`) et chaque destination (`nextStop()`)
	 * se juge au moment où il se décide, contre les passe-pieds alors libres, sur un plan qui a des planches en plein champ et un abri,
	 * pendant 60 jours d'une équipe de un à neuf, puis 900 images de `update()`. Sur un plan qui n'a que l'abri, ses postes restent pris.
	 */
	public function testShelterPostIsOnlyAFallback(): void {

		$result = $this->run('
			// Une serre de 30 m sur 8 dans la zone 1, ses trois planches dans le long, et six planches de plein champ dans la zone 2
			const build = field => {
				const built = plan({ beds: field ? 9 : 3 });
				const [lng0, lat0] = built.center;
				const kx = 111320 * Math.cos(lat0 * Math.PI / 180);
				const ky = 110540;
				const at = (x, n) => [lng0 + x / kx, lat0 + n / ky];
				const box = (x, n, length, width) => [at(x, n), at(x + length, n), at(x + length, n + width), at(x, n + width), at(x, n)];
				built.zones = [{ id: 1, name: "Serre", area: 240, coordinates: box(-15, -4, 30, 8) }, { id: 2, name: "Champ", area: 1600, coordinates: box(-20, 30, 40, 40) }];
				built.plots = [
					{ id: 1, name: "Serre", zone: 1, zoneFill: true, mode: "greenhouse", decorGreenhouse: "straight", length: null, width: null, area: 240, coordinates: null },
					{ id: 2, name: null, zone: 2, zoneFill: true, mode: "open-field", decorGreenhouse: "straight", length: null, width: null, area: 1600, coordinates: null }
				];
				built.beds = built.beds.map((bed, index) => (index < 3) ? { ...bed, length: 26, width: 120, alleyWidth: 80 } : { ...bed, plot: 2 });
				built.bedsDrawn = built.bedsDrawn.map((drawn, index) => (index < 3) ? { ...drawn, plot: 1, corner: at(-13, -3.4 + index * 2.4), angle: 0 } : { ...drawn, plot: 2, corner: at(-10 + (index - 3) * 1.6, 40), angle: Math.PI / 2 });
				built.places = [];
				built.crew = Array.from({ length: 60 }, (_, day) => [new Date(Date.UTC(2026, 3, 1 + day)).toISOString().slice(0, 10), 1 + day % 9]);
				return built;
			};

			const watch = built => {

				const crew = new SceneCrew(socle, built, new ScenePlanGeometry(built), new THREE.Group(), null, [], [], random);
				const post = alley => alley.face !== undefined;
				const free = farmer => {
					const taken = crew.taken(farmer);
					return crew.alleys.filter(alley => post(alley) === false && taken.has(alley) === false && crew.fits(farmer, alley));
				};

				const seen = { seats: 0, stops: 0, posts: 0, wrong: [] };

				const seat = crew.seat;
				crew.seat = function(farmer, r) {
					const open = free(farmer).length;
					seat.call(this, farmer, r);
					seen.seats++;
					if(farmer.on && post(farmer.alley)) {
						seen.posts++;
						if(open > 0) {
							seen.wrong.push("seat " + farmer.role + " au poste, " + open + " passe-pieds libres");
						}
					}
				};

				const nextStop = crew.nextStop;
				crew.nextStop = function(farmer, taken) {
					const open = crew.alleys.filter(alley => post(alley) === false && alley.component === farmer.alley.component && taken.has(alley) === false && crew.fits(farmer, alley)).length;
					const stop = nextStop.call(this, farmer, taken);
					seen.stops++;
					if(stop.alley !== null && post(stop.alley)) {
						seen.posts++;
						if(open > 0) {
							seen.wrong.push("nextStop " + farmer.role + " vers le poste, " + open + " passe-pieds libres");
						}
					}
					return stop;
				};

				const dates = built.crew.map(([date]) => date);

				dates.forEach((date, day) => {
					crew.staff(date, dates.slice(day - day % 7, day - day % 7 + 7), false, 1);
				});

				// Moins de paysans que de passe-pieds : nextStop() ne peut fauter que s\'il reste un passe-pied libre où aller
				crew.staff(dates[2], dates.slice(0, 7), false, 1);

				for(let frame = 0; frame <= 900; frame++) {
					crew.update(frame * 1000 / 10);
				}

				return { ...seen, shelter: crew.alleys.filter(post).length, alleys: crew.alleys.filter(alley => post(alley) === false).length, wrong: seen.wrong.slice(0, 5), count: seen.wrong.length };

			};

			emit({ mixed: watch(build(true)), shelter: watch(build(false)) });
		');

		$mixed = $result['mixed'] ?? [];
		$shelter = $result['shelter'] ?? [];

		if($this->assertDecorPresent(($mixed['shelter'] ?? 0) > 0 and ($mixed['alleys'] ?? 0) > 0, 'un plan avec un poste d\'abri et des passe-pieds de plein champ ('.json_encode($mixed).')') === FALSE) {
			return;
		}

		$this->assertTrue(($mixed['seats'] ?? 0) > 0 and ($mixed['stops'] ?? 0) > 0, 'l\'équipe se place et repart ('.json_encode($mixed).')');
		$this->assertEquals(0, $mixed['count'] ?? NULL, 'personne au poste d\'abri quand un passe-pied libre convient à son geste ('.json_encode($mixed['wrong'] ?? []).')');
		$this->assertTrue(($shelter['posts'] ?? 0) > 0, 'sans passe-pied de plein champ, les postes de l\'abri restent pris ('.json_encode($shelter).')');

	}

	/**
	 * Le début d'un scénario d'avatars : la fiche par défaut d'un avatar composé, `fiche`, le corps commun que
	 * `SceneLoader.loadAvatar()` rendrait, `loaded`, dont la fabrique ne sait monter aucun modèle téléversé, et
	 * `prepareAvatars(plan)`, qui passe par `SceneCrew.prepare()` avec ce corps et un binaire de quatre octets par modèle
	 * téléversé.
	 */
	private function getAvatars(): string {

		$fiche = \user\UserAvatarLib::getFiche(new \user\UserAvatar([
			'source' => \user\UserAvatar::EDITOR,
			'composition' => \user\UserAvatarLib::getDefault()
		]));

		return '
			const fiche = '.json_encode($fiche).';
			const addons = { mergeGeometries: utils.mergeGeometries, mergeVertices: utils.mergeVertices, toCreasedNormals: utils.toCreasedNormals };

			// Comme `SceneLoader.loadAvatar()`, qui importe ses modules par une adresse versionnée que node ne lit pas
			const built = (THREE, model) => ({ ...model, parts: model.parts.map(part => ({ ...part, color: part.color.replace("#", "") })) });
			const loaded = {
				avatar: modules.avatar.sceneCreateAvatar(THREE),
				figure: modules.figure.sceneCreateFigure(THREE, addons, modules.geometry.sceneCreateGeometry(THREE, addons), built),
				uploaded: () => {
					throw new Error("binaire illisible");
				}
			};

			// Une fiche en `vetement`, par-dessus un pull
			const wearing = vetement => ({ corps: fiche.corps, elements: [["yeux-rond", "#1d4b53"], ["bouche-moyenne"], ["peau-lisse"], ["courte", "#483e30"], ["pull", "#b8413a"], [vetement, "#2f4a7a"], ["pantalon", "#1d4b53"], ["chaussures", "#3d4250"]]
				.map(([catalogue, couleur = null]) => ({ catalogue, reglages: (couleur === null) ? {} : { couleur } })) });

			const prepareAvatars = async planned => {
				const { loadAvatar, readUpload } = SceneLoader;
				SceneLoader.loadAvatar = () => Promise.resolve(loaded);
				SceneLoader.readUpload = upload => Promise.resolve({ ...upload, buffer: new ArrayBuffer(4) });
				const avatars = await SceneCrew.prepare({}, planned);
				SceneLoader.loadAvatar = loadAvatar;
				SceneLoader.readUpload = readUpload;
				return avatars;
			};
		';

	}

	/**
	 * Le début d'un scénario de l'équipe au travail, sur huit semaines qui commencent les lundis `WEEKS`. `field()` écrit un plan de
	 * `beds` planches, tournées de `turn`, où `members` personnes sont là chaque jour ; à partir de la planche `from`, elles sont `away`
	 * mètres plus à l'est et `north` mètres plus au nord, ce qui en fait un autre jardin. `work()` nomme les planches d'un travail, `mount()`
	 * monte l'équipe avec ses travaux par semaine, `show()` montre une semaine, et `play()` la joue à 60 images par seconde, la page ayant du
	 * temps libre après chacune.
	 */
	private function getWork(): string {

		return '
			const days = monday => Array.from({ length: 7 }, (_, day) => new Date(Date.parse(monday) + day * 86400000).toISOString().slice(0, 10));
			const WEEKS = Array.from({ length: 8 }, (_, week) => new Date(Date.UTC(2026, 5, 1 + week * 7)).toISOString().slice(0, 10));

			const field = ({ beds = 12, members = 2, away = 0, from = 8, north = (away > 0) ? 5 : 0, long = 10, turn = 0 } = {}) => {
				const built = plan({ beds, planted: beds, turn });
				built.crew = WEEKS.flatMap(days).map(date => [date, members]);
				built.beds.forEach(bed => {
					bed.length = long;
				});
				// La parcelle s\'agrandit autour de son centre pour les contenir
				built.zones[0].coordinates = built.zones[0].coordinates.map(at => at.map((value, axis) => built.center[axis] + (value - built.center[axis]) * Math.max(1, long / 40)));
				built.bedsDrawn.slice(from).forEach(drawn => {
					drawn.corner = [drawn.corner[0] + away / (111320 * Math.cos(built.center[1] * Math.PI / 180)), drawn.corner[1] + north / 110540];
				});
				return built;
			};

			const work = (kind, ...beds) => beds.map(bed => ({ bed, series: bed, work: kind }));

			const mount = (built, works = null, { still = false, avatars = null, load, rise } = {}) => {
				const crew = new SceneCrew(socle, built, new ScenePlanGeometry(built), new THREE.Group(), null, [], [], random, avatars);
				drain();
				crew.still = still;
				if(works !== null) {
					crew.assign(() => new Map(Object.entries(works)), { load, rise });
				}
				return crew;
			};

			const show = (crew, monday, { playing = false, date = monday } = {}) => crew.staff(date, days(monday), playing, 1);
			const present = crew => crew.farmers.filter(farmer => farmer.on);

			let images = 0;
			const play = (crew, seconds, each = () => {}) => {
				for(let i = 0; i < seconds * 60; i++) {
					crew.update(++images * 1000 / 60);
					drain();
					each();
				}
			};

			// Pendant `seconds` secondes : les instants où un fondu commence, les places changées et les retours en étant visible
			const watch = (crew, seconds) => {
				const seen = { starts: [], jumps: 0, revived: 0 };
				const state = ({ goal, shown, at }) => ({ goal, shown, x: at.x, n: at.n });
				const was = new Map(crew.farmers.map(farmer => [farmer, state(farmer)]));
				const from = images;
				play(crew, seconds, () => crew.farmers.forEach(farmer => {
					const before = was.get(farmer), now = state(farmer);
					if(now.goal !== before.goal) {
						seen.starts.push((images - from) / 60);
						seen.revived += (now.goal === 1 && before.shown > 0) ? 1 : 0;
					}
					seen.jumps += (now.shown > 0 && before.shown > 0 && Math.hypot(now.x - before.x, now.n - before.n) > .1) ? 1 : 0;
					was.set(farmer, now);
				}));
				return seen;
			};

			// Le mode photo, une image à la fois
			const freeze = crew => {
				crew.freeze(++images * 1000 / 60);
				drain();
			};

			// Où se dessine chaque pièce d\'un paysan
			const matrices = farmer => {
				const places = [];
				farmer.root.updateWorldMatrix(true, true);
				farmer.root.traverse(object => places.push(...object.matrixWorld.elements.map(value => Math.round(value * 1e6))));
				return places.join(" ");
			};

			// Vrai pour qui a fini ses pas à une planche et marche vers une autre
			const between = ({ path, steps, task }) => task !== null && path.length > 0 && steps === 0;

			// Ce qui pend du corps, hors de ses vêtements
			const held = (crew, farmer) => {
				const found = [];
				farmer.root.traverse(object => {
					["crate", "barrow"].filter(role => object === farmer.gear[role]?.mesh).forEach(role => found.push(role));
					["hoe", "fork"].filter(role => object.geometry === crew.tools[role].geometry).forEach(role => found.push(role));
				});
				return found;
			};

			// La distance d\'un point au bord d\'une planche, 0 au-dessus d\'elle
			const gap = (crew, bed, p) => {
				const { origin, u, w, length, width } = crew.beds.find(({ id }) => id === bed);
				const along = (p.x - origin.x) * u.x + (p.n - origin.n) * u.n, across = (p.x - origin.x) * w.x + (p.n - origin.n) * w.n;
				return Math.hypot(Math.max(0, -along, along - length), Math.max(0, -across, across - width));
			};
		';

	}

	/**
	 * Le chemin de chacun, d'arrêt en arrêt : `follow()` joue l'équipe à dix images par seconde et rend, par personne, ses arrêts
	 * `{ row, bed, k, way, at }`, `k` de 0 à 1 le long du passe-pied et `way` le sens où il marchait en arrivant. `restOf()` rend les
	 * mètres qui lui restent devant lui, sur un rang de 24 m. `visitsOf()` réunit les arrêts à la suite dans un même passe-pied, et
	 * `again()` compte ceux qui refont, à moins d'un mètre, deux arrêts déjà faits dans cet ordre.
	 */
	private function getTrails(): string {

		return '
			const follow = (crew, seconds, each = () => {}) => {
				play(crew, .1);
				const people = present(crew).map(farmer => ({ farmer, trail: [], walks: true, was: farmer.at }));
				let jumps = 0;
				for(let i = 0; i < seconds * 10; i++) {
					crew.update((images += 6) * 1000 / 60);
					each();
					for(const person of people) {
						const { farmer, trail, was } = person;
						jumps += (Math.hypot(farmer.at.x - was.x, farmer.at.n - was.n) > .2) ? 1 : 0;
						person.was = farmer.at;
						if(farmer.path.length === 0 && person.walks) {
							const [top, bottom] = [farmer.alley.top, farmer.alley.bottom].map(node => crew.nodes[node].p);
							const [x, n] = [bottom.x - top.x, bottom.n - top.n];
							const [k, before] = [farmer.at, was].map(at => ((at.x - top.x) * x + (at.n - top.n) * n) / (x * x + n * n));
							trail.push({ row: crew.alleys.indexOf(farmer.alley), bed: farmer.task.bed, k, way: Math.sign(k - before), at: farmer.at });
						}
						person.walks = farmer.path.length > 0;
					}
				}
				return { trails: people.map(({ trail }) => trail), jumps };
			};

			// Une planche de 24 m et, de chaque côté, 70 cm jusqu\'à l\'allée du bout
			const restOf = (k, way) => ((way > 0) ? 1 - k : k) * 25.4;

			const visitsOf = trail => trail.reduce((visits, stop) => {
				if(visits.at(-1)?.row === stop.row) {
					visits.at(-1).stops.push(stop);
				} else {
					visits.push({ row: stop.row, bed: stop.bed, stops: [stop] });
				}
				return visits;
			}, []);

			const again = trail => {
				const same = (a, b) => a.row === b.row && Math.hypot(a.at.x - b.at.x, a.at.n - b.at.n) < 1;
				return trail.filter((stop, i) => trail.slice(1, i).some((before, j) => same(before, stop) && same(trail[j], trail[i - 1]))).length;
			};
		';

	}

	/**
	 * De quoi garnir une caisse et la lire : `crop()` rend ce qui se cueille d'une couleur, en un pavé qui couvre la place demandée,
	 * `share()` compte les triangles d'une couleur, et `load()` dit ce que porte une caisse, sa couleur et la hauteur de son dessus, sans
	 * couleur quand elle est vide.
	 */
	private function getLoads(): string {

		return '
			const CROPS = { red: "#ff0000", blue: "#0000ff" };

			const crop = name => ({ key: name, heap: ({ long, wide }) => {
				const geometry = new THREE.PlaneGeometry(long, wide).rotateX(-Math.PI / 2).toNonIndexed();
				const { r, g, b } = new THREE.Color(CROPS[name]);
				geometry.deleteAttribute("uv");
				geometry.setAttribute("color", new THREE.Float32BufferAttribute(Array.from({ length: 6 }, () => [r, g, b]).flat(), 3));
				geometry.userData.tint = new THREE.Color("#888888");
				return geometry;
			} });

			const colored = ({ attributes: { position, color } }, hex) => {
				const { r, g, b } = new THREE.Color(hex);
				return Array.from({ length: position.count / 3 }, (_, i) => i * 3).filter(i => Math.abs(color.getX(i) - r) + Math.abs(color.getY(i) - g) + Math.abs(color.getZ(i) - b) < .01);
			};

			const share = (geometry, hex) => colored(geometry, hex).length;

			const load = geometry => {
				const name = Object.keys(CROPS).find(name => share(geometry, CROPS[name]) > 0) ?? null;
				return { color: name, height: (name === null) ? null : Math.max(...colored(geometry, CROPS[name]).map(i => geometry.attributes.position.getY(i))) };
			};
		';

	}

	/**
	 * Joue un scénario sous node avec les fichiers de l'équipe chargés comme le navigateur les charge, three, la paire commune et
	 * le socle des personnages, et rend ce qu'il émet. Le scénario dispose de `plan(options)`, qui écrit un plan, et de
	 * `random(seed)`, le hasard rejouable que la scène passe à l'équipe. Les rappels de `requestIdleCallback` que pose une équipe
	 * attendent dans `idles`, leurs échéances dans `deadlines`, et `drain()` les joue tous, comme une page qui a du temps libre.
	 */
	private function run(string $scenario): array {

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';
			const emit = value => process.stdout.write(JSON.stringify(value));

			// Les crochets de la cuisson font lire three en module ES, qu\'aucun package.json ne déclare tel
			require("node:module").register("file://" + directory + "/base/scene/bake/resolve.mjs");

			(async () => {
				const { readFileSync } = await import("node:fs");
				const vm = await import("node:vm");
				const lib = directory + "/base/scene/static/lib/";
				const js = directory + "/base/scene/static/js/";
				const THREE = await import("file://" + lib + "three-0.170.0.module.min.js");
				const utils = await import("file://" + lib + "three-0.170.0.BufferGeometryUtils.js");
				const { sceneBuildModel } = await import("file://" + js + "model.js");

				const modules = {};
				for(const name of ["geometry", "stage", "figure", "avatar"]) {
					modules[name] = await import("file://" + js + name + ".js");
				}

				const read = file => readFileSync(directory + "/" + file);
				const json = file => JSON.parse(read(file).toString("utf8"));
				const bin = read("base/scene/static/model/models.bin");
				const baked = { index: json("base/scene/static/model/models.json"), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.byteLength) };

				const files = ["base/scene/static/js/loader.js", "base/scene/static/js/plan.js", "base/scene/static/js/crew.js"];
				const source = files.map(file => read(file).toString("utf8")).join("\n");
				const context = vm.createContext({ window: {}, document: { addEventListener: () => {} }, console, clearTimeout, structuredClone });
				const { SceneLoader, SceneCrew, ScenePlanGeometry } = vm.runInContext(source + "\n;({ SceneLoader, SceneCrew, ScenePlanGeometry })", context);

				const socle = SceneLoader.create({ three: { THREE, addons: { mergeGeometries: utils.mergeGeometries, mergeVertices: utils.mergeVertices, toCreasedNormals: utils.toCreasedNormals }, sceneBuildModel }, modules, baked, catalog: null }, ["figure.assemble", "figure.prop", "figure.pose", "figure.hold", "stage.monday", "stage.week"]);

				const idles = [];
				const deadlines = [];
				context.requestIdleCallback = (callback, options) => {
					deadlines.push(options?.timeout ?? null);
					idles.push(callback);
				};

				const drain = () => {
					while(idles.length > 0) {
						idles.shift()();
					}
				};

				const random = seed => {
					let state = (seed % 2147483646) + 1;
					return () => (state = state * 16807 % 2147483647) / 2147483647;
				};

				// Une parcelle de 100 m sur 100 au centre du plan, ses planches côte à côte, tournées ensemble de `turn` radians autour de la
				// première, une équipe de neuf le 15 de chaque mois
				const plan = ({ beds = 2, planted = 1, season = 2026, turn = 0 } = {}) => {
					const [lng0, lat0] = [3.1, 45.6];
					const kx = 111320 * Math.cos(lat0 * Math.PI / 180);
					const ky = 110540;
					const at = (x, n) => [lng0 + x / kx, lat0 + n / ky];
					const rows = Array.from({ length: beds }, (_, index) => index);
					const corner = (x, n) => at(-40 + x * Math.cos(turn) - n * Math.sin(turn), -30 + x * Math.sin(turn) + n * Math.cos(turn));
					return {
						version: 2, structure: 1, name: null, season, center: [lng0, lat0],
						zones: [{ id: 1, name: "Parcelle", area: 10000, coordinates: [at(-50, -50), at(50, -50), at(50, 50), at(-50, 50), at(-50, -50)] }],
						plots: [{ id: 1, name: null, zone: 1, zoneFill: true, mode: "open-field", decorGreenhouse: "straight", length: null, width: null, area: 10000, coordinates: null }],
						beds: rows.map(index => ({ id: index + 1, name: String(index + 1), plot: 1, zoneFill: false, plotFill: false, length: 10, width: 80, alleyWidth: 40 })),
						bedsDrawn: rows.map(index => ({ bed: index + 1, plot: 1, season, corner: corner((index % 60) * 1.2, Math.floor(index / 60) * 12), angle: Math.PI / 2 - turn })),
						layers: [],
						decor: [],
						buildings: [],
						decorAdopted: false,
						decorReach: { center: [lng0, lat0], distance: 5000 },
						terrain: { grass: "tender", soil: "loam" },
						places: Array.from({ length: Math.min(planted, beds) }, (_, index) => ({ id: index + 1, bed: index + 1, series: 1, length: 10 })),
						series: [{ id: 1, name: "Laitue", season, cycle: "annual", status: "open", start: season + "-04-01", stop: season + "-07-31", cultivations: [{ id: 1, fqn: "laitue", plant: "Laitue", color: "#9cc45a", varieties: [], startAction: "planting", harvested: 0, unit: "kg", harvestWeeks: [], harvestWeeksExpected: [season + "-W26"], harvestDone: false }] }],
						actions: [],
						columns: { tasks: ["id", "series", "cultivation", "action", "plannedWeek", "doneWeek", "doneDate", "done", "harvest", "harvestUnit"], harvests: ["date", "series", "cultivation", "quantity", "unit"], crew: ["date", "members"] },
						tasks: [], harvests: [], crew: Array.from({ length: 12 }, (_, month) => [season + "-" + String(month + 1).padStart(2, "0") + "-15", 9])
					};
				};

				'.$scenario.'
			})().catch(error => {
				process.stderr.write(String(error.stack));
				process.exit(1);
			});
		';

		return NodeTest::run($this, $script, 'ce test éprouve la scène');

	}

}
?>
