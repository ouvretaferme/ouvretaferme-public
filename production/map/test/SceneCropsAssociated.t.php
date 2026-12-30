<?php
namespace map;

/**
 * Les cultures associées d'une même série sur les planches du plan 3D (`static/js/scene.js`, `MapSceneCrops`), éprouvées sous node avec
 * les modèles cuits et three.
 *
 * La série ne dit ni la part de chacune ni sa place : elles se suivent à tour de rôle le long de la planche, une ligne de pieds
 * chacune, chacune à son calendrier. Une place garde la sienne d'un bout à l'autre de la saison, plantée ou non, et l'image ne dépend pas
 * de l'ordre où les cultures arrivent. Une annuelle récoltée entière quitte la planche même dans une série pérenne, sauf seule dans sa
 * série. La liste des cultures nomme une culture que la scène sait dessiner, et la fiche en a la couleur.
 *
 * Aucune écriture, aucune base ouverte : les plans sont écrits ici, au format de `SceneLib::getByStructure()`, et le visiteur reçoit le
 * sien de `SceneLib::blankForPublic()`. Que l'alternance se lise à l'écran se juge à l'œil.
 *
 * Lancement : dev/test package=map file=SceneCropsAssociated
 */
class SceneCropsAssociatedTest extends \Test {

	// La série et ses cultures. Sur la première place, la suite commence par la première culture, qu'elles soient deux, trois ou six
	const SERIES = 1;
	const CULTIVATION = 21;
	const PLACE = 12;

	const TREES = ['cerise', 'prune', 'figue', 'pomme', 'poire', 'coing'];

	// Les espèces de ces plans que le référentiel dit pérennes
	const PERENNIALS = [...self::TREES, 'fraise'];

	public function testEveryBedOfAnOrchardShowsEverySpecies(): void {

		$result = $this->run(['orchard' => $this->orchard()], '
			const crops = render(PLANS.orchard, "2026-07-15");
			emit([1, 2, 3].map(bed => lines(crops, bed).map(({ slug }) => slug)));
		');

		$this->assertEquals(3, count($result), 'les trois planches se lisent');

		foreach($result as $bed => $slugs) {

			$turn = [...array_slice(self::TREES, $bed), ...array_slice(self::TREES, 0, $bed)];

			$this->assertEquals([...$turn, ...$turn], $slugs, 'la planche '.($bed + 1).' porte deux fois les six espèces à tour de rôle, une espèce plus loin que la planche d\'avant : '.implode(', ', $slugs));

		}

	}

	public function testTheOrderReceivedDoesNotChangeTheImage(): void {

		$plan = $this->orchard();
		$shuffled = $plan;
		$cultivations = $plan['series'][0]['cultivations'];
		$shuffled['series'][0]['cultivations'] = [$cultivations[3], $cultivations[5], $cultivations[0], $cultivations[4], $cultivations[1], $cultivations[2]];

		$result = $this->run(['received' => $plan, 'shuffled' => $shuffled], '
			const dates = ["2026-04-08", "2026-07-15", "2026-10-26", "2026-12-20"];
			emit(dates.map(date => [feet(render(PLANS.received, date)).length, print(render(PLANS.received, date)) === print(render(PLANS.shuffled, date))]));
		');

		$this->assertEquals(array_fill(0, 4, [12, TRUE]), $result, 'les six cultures reçues dans un autre ordre laissent chaque arbre à sa place, en avril, en juillet, en octobre et en décembre');

	}

	public function testEachTreeFlowersInItsOwnWeek(): void {

		$result = $this->run(['orchard' => $this->orchard()], '
			const crops = render(PLANS.orchard, "2026-04-08");
			emit(Object.fromEntries(["cerise", "pomme"].map(slug => {
				const { mesh, leaf } = crops.pools.get(slug + "+feuilles");
				return [slug, [...new Set(Array.from({ length: mesh.count }, (_, i) => round(leaf.getY(i))))]];
			})));
		');

		$this->assertEquals(['cerise' => [1], 'pomme' => [.01]], $result, 'le 8 avril, les cerisiers sont en pleine fleur et les pommiers encore en bouton');

	}

	public function testEachCropKeepsItsRows(): void {

		$result = $this->run(['bed' => $this->plan([['radis-botte', ['2026-W17', '2026-W18']], ['carotte', ['2026-W24', '2026-W27']]], width: 100)], '
			emit(lines(render(PLANS.bed, "2026-04-15"), 1));
		');

		$this->assertEquals(14, count($result), 'dix mètres portent sept lignes de radis et sept de carottes');

		foreach($result as $index => $line) {
			$this->assertEquals(($index % 2 === 0) ? ['radis-botte', 2] : ['carotte', 1], [$line['slug'], $line['feet']], 'la ligne '.($index + 1).' est une ligne de radis sur deux rangs, puis une carotte sur un seul');
			$this->assertTrue($index === 0 or $line['along'] - $result[$index - 1]['along'] > .4, 'la ligne '.($index + 1).' ne se pose pas sur la précédente : '.json_encode($line));
		}

	}

	/**
	 * La récolte saisie du radis n'est pas celle de la carotte, qui garde ses pieds et leurs places quand le radis est parti.
	 */
	public function testAHarvestedCropLeavesItsPlaceEmpty(): void {

		$result = $this->run(['bed' => $this->plan(
			[['radis-botte', ['2026-W17', '2026-W18']], ['carotte', ['2026-W24', '2026-W27']]],
			harvests: [['2026-04-22', self::SERIES, self::CULTIVATION, 10, 'kg'], ['2026-04-28', self::SERIES, self::CULTIVATION, 10, 'kg']]
		)], '
			emit(Object.fromEntries(["2026-04-15", "2026-04-23", "2026-05-06", "2026-06-28"].map(date => {
				const standing = feet(render(PLANS.bed, date));
				return [date, Object.fromEntries(["radis-botte", "carotte"].map(slug => [slug, standing.filter(foot => foot.slug === slug).map(({ along }) => along)]))];
			}).concat([["listed", ["2026-06-28", "2026-07-10"].map(date => mount(PLANS.bed).render(date, null, null, false).shown.size)]])));
		');

		$before = $result['2026-04-15'] ?? ['radis-botte' => [], 'carotte' => []];

		$this->assertEquals([7, 7], [count($before['radis-botte']), count($before['carotte'])], 'le 15 avril, sept radis et sept carottes sont en place');
		$this->assertTrue(count($result['2026-04-23']['radis-botte']) > 0 and count($result['2026-04-23']['radis-botte']) < 7, 'le 23 avril, une partie des radis est arrachée : '.count($result['2026-04-23']['radis-botte']));
		$this->assertEquals($before['carotte'], $result['2026-04-23']['carotte'], 'aucune carotte n\'est partie ni n\'a bougé pendant la récolte des radis');
		$this->assertEquals([], $result['2026-05-06']['radis-botte'], 'le 6 mai, il n\'y a plus de radis');
		$this->assertEquals($before['carotte'], $result['2026-05-06']['carotte'], 'les carottes sont restées où elles étaient');
		$this->assertTrue(count($result['2026-06-28']['carotte']) < 7, 'le 28 juin, les carottes partent à leur tour : '.count($result['2026-06-28']['carotte']));
		$this->assertEquals([1, 0], $result['listed'], 'la planche quitte la liste des cultures quand la dernière carotte est partie, le 10 juillet');

	}

	/**
	 * Le plan montre ce que la série porte. Une série pérenne reprend chaque saison les cultures de sa plantation, et leur récolte prévue
	 * avance d'une saison avec elle (`SeriesLib::buildDuplicateCultivations()`). Celle d'une série continuée avant le 2026-12-25 peut être
	 * restée à l'année de la plantation.
	 */
	public function testAnAnnualLeavesThePerennialSeriesItIsPartOf(): void {

		$crops = [['laitue', ['2026-W23', '2026-W26']], ['fraise', ['2026-W18', '2026-W26']]];
		$next = fn(array $crops) => ['season' => 2027] + $this->plan($crops, series: ['season' => 2027, 'cycle' => 'perennial', 'start' => '2027-01-04', 'stop' => '2028-01-02']);

		$result = $this->run([
			'planted' => $this->plan($crops, series: ['cycle' => 'perennial', 'start' => '2026-03-09', 'stop' => '2027-01-03']),
			'kept' => $next($crops),
			'shifted' => $next([['laitue', ['2027-W23', '2027-W26']], ['fraise', ['2027-W18', '2027-W26']]])
		], '
			const along = (plan, date) => {
				const standing = feet(render(plan, date));
				return Object.fromEntries(["laitue", "fraise"].map(slug => [slug, standing.filter(foot => foot.slug === slug).map(({ along }) => along)]));
			};
			emit([
				along(PLANS.planted, "2026-05-20"), along(PLANS.planted, "2026-07-15"),
				along(PLANS.kept, "2027-01-20"), along(PLANS.kept, "2027-07-15"),
				along(PLANS.shifted, "2027-07-15"), along(PLANS.shifted, "2027-05-20"),
				feet(render(PLANS.planted, "2026-05-20")).map(({ slug }) => slug)
			]);
		');

		$this->assertEquals(7, count($result), 'les deux saisons se lisent');

		[$planted] = $result;

		$this->assertEquals(
			['laitue', 'fraise', 'laitue', 'fraise', 'laitue', 'fraise', 'laitue', 'fraise', 'laitue', 'fraise', 'laitue'],
			$result[6],
			'le 20 mai de la plantation, six laitues et cinq fraisiers se suivent à tour de rôle sur les dix mètres de la planche'
		);

		foreach([
			'le 15 juillet, après la récolte des laitues',
			'en janvier de la saison suivante, la récolte prévue restée à l\'année d\'avant',
			'en juillet de cette saison',
			'en juillet de la saison suivante, la récolte prévue avancée d\'une saison'
		] as $index => $when) {
			$this->assertEquals(['laitue' => [], 'fraise' => $planted['fraise']], $result[$index + 1], $when.', il n\'y a pas de laitue et chaque fraisier est à sa place');
		}

		$this->assertEquals($planted, $result[5], 'le 20 mai de la saison suivante, des laitues à récolter en juin sont là, aux mêmes places que l\'année d\'avant');

	}

	/**
	 * Le cycle de l'espèce ne sert qu'à départager des cultures associées.
	 */
	public function testACropAloneFollowsTheCycleOfItsSeries(): void {

		$crops = [['laitue', ['2026-W23', '2026-W26']]];
		$plan = fn(string $cycle) => $this->plan($crops, series: ['cycle' => $cycle, 'start' => '2026-03-09', 'stop' => '2027-01-03']);

		$result = $this->run(['perennial' => $plan('perennial'), 'annual' => $plan('annual')], '
			emit([PLANS.perennial, PLANS.annual].map(plan => ["2026-05-20", "2026-07-15"].map(date => feet(render(plan, date)).length)));
		');

		[[$before, $after], $annual] = $result;

		$this->assertTrue($before > 5, 'le 20 mai, la planche porte ses laitues : '.$before);
		$this->assertEquals($before, $after, 'seules dans une série pérenne, elles y restent après leur récolte');
		$this->assertEquals([$before, 0], $annual, 'dans une série annuelle, elles sont parties le 15 juillet');

	}

	public function testEachTreeBearsFruitUntilItsOwnHarvestEnds(): void {

		$result = $this->run(['orchard' => $this->plan(
			[['cerise', ['2026-W23', '2026-W25']], ['pomme', ['2026-W36', '2026-W41']], ['coing', ['2026-W42', '2026-W45']]],
			length: 45, width: 75, series: ['cycle' => 'perennial', 'start' => '2025-12-29', 'stop' => '2027-01-03']
		)], '
			emit(Object.fromEntries(["2026-06-10", "2026-06-24", "2026-09-15", "2026-10-20"].map(date => [date, Object.keys(fruits(render(PLANS.orchard, date))).sort()])));
		');

		$this->assertEquals([
			'2026-06-10' => ['cerise', 'pomme'],
			'2026-06-24' => ['coing', 'pomme'],
			'2026-09-15' => ['coing', 'pomme'],
			'2026-10-20' => ['coing']
		], $result, 'les cerisiers sont vides dès la fin des cerises, le 21 juin, et les pommiers dès la fin des pommes, le 11 octobre');

	}

	/**
	 * Les tomates sont attendues jusqu'en semaine 38, mais une série close n'attend plus de récolte.
	 */
	public function testAClosedSeriesKeepsNoFruit(): void {

		$weeks = ['2026-W28', '2026-W38'];
		$harvests = [['2026-07-21', self::SERIES, self::CULTIVATION, 10, 'kg'], ['2026-07-21', self::SERIES, self::CULTIVATION + 1, 10, 'kg']];
		$plan = fn(string $status) => $this->plan([['tomate', $weeks], ['poivron', $weeks]], length: 14, series: ['status' => $status], harvests: $harvests);

		$result = $this->run(['open' => $plan('open'), 'closed' => $plan('closed')], '
			emit([PLANS.open, PLANS.closed].map(plan => {
				const crops = render(plan, "2026-07-23");
				return [[...new Set(feet(crops).map(({ slug }) => slug))].sort(), Object.keys(fruits(crops)).sort()];
			}));
		');

		$this->assertEquals([['poivron', 'tomate'], ['poivron', 'tomate']], $result[0], 'deux jours après une récolte, une série ouverte garde les fruits des prochaines');
		$this->assertEquals([['poivron', 'tomate'], []], $result[1], 'une série close garde ses pieds, sans leurs fruits');

	}

	public function testACropWaitsForItsPlantation(): void {

		$crops = [['tomate', ['2026-W30', '2026-W38']], ['basilic', ['2026-W30', '2026-W38']]];
		$planting = fn(int $id, ?int $cultivation, string $week, ?string $date) => [$id, self::SERIES, $cultivation, 2, $week, ($date === NULL) ? NULL : $week, $date, $date !== NULL, NULL, NULL];

		$common = $this->plan($crops, tasks: [$planting(1, NULL, '2026-W19', '2026-05-04')]);
		$alone = $this->plan([$crops[0]], tasks: [$planting(1, NULL, '2026-W19', '2026-05-04')]);

		$result = $this->run([
			'apart' => $this->plan($crops, tasks: [$planting(1, self::CULTIVATION, '2026-W16', '2026-04-13'), $planting(2, self::CULTIVATION + 1, '2026-W23', NULL)]),
			'common' => $common,
			'alone' => $alone
		], '
			const standing = date => feet(render(PLANS.apart, date));
			const tomatoes = date => standing(date).filter(({ slug }) => slug === "tomate").map(({ along }) => along);

			emit({
				slugs: ["2026-04-10", "2026-05-20", "2026-06-03"].map(date => [...new Set(standing(date).map(({ slug }) => slug))].sort()),
				kept: [tomatoes("2026-05-20").length, JSON.stringify(tomatoes("2026-05-20")) === JSON.stringify(tomatoes("2026-06-03"))],
				common: ["2026-05-03", "2026-05-04"].map(date => [...new Set(feet(render(PLANS.common, date)).map(({ slug }) => slug))].sort()),
				sizes: [PLANS.common, PLANS.alone].map(plan => feet(render(plan, "2026-06-10")).find(({ slug }) => slug === "tomate").size)
			});
		');

		$this->assertEquals([[], ['tomate'], ['basilic', 'tomate']], $result['slugs'], 'le basilic planté en semaine 23 n\'est pas encore là le 20 mai, à côté des tomates du 13 avril');
		$this->assertEquals([3, TRUE], $result['kept'], 'sa plantation ne déplace pas les tomates');
		$this->assertEquals([[], ['basilic', 'tomate']], $result['common'], 'une plantation qui ne nomme aucune culture est celle de toutes');
		$this->assertEquals($result['sizes'][1], $result['sizes'][0], 'et la tomate a la taille d\'une tomate seule plantée ce jour-là');

	}

	/**
	 * Une espèce que la scène ne sait pas dessiner ne laisse pas de trou, où qu'elle vienne parmi les cultures.
	 */
	public function testACropWithoutAModelTakesNoPlace(): void {

		$weeks = ['2026-W30', '2026-W38'];
		$plans = [
			'three' => $this->plan([[NULL, $weeks], ['tomate', $weeks], ['basilic', $weeks]]),
			'two' => $this->plan([[NULL, $weeks], ['tomate', $weeks]]),
			'none' => $this->plan([[NULL, $weeks], [NULL, $weeks]])
		];

		foreach(['three' => 'pair', 'two' => 'single'] as $from => $to) {
			$plans[$to] = $plans[$from];
			array_shift($plans[$to]['series'][0]['cultivations']);
		}

		$result = $this->run($plans, '
			const show = plan => {
				const crops = render(plan, "2026-07-01");
				return { print: print(crops), feet: feet(crops).length, names: crops.names.filter(({ visible }) => visible).length };
			};
			const { three, pair, two, single, none } = Object.fromEntries(Object.entries(PLANS).map(([name, plan]) => [name, show(plan)]));

			emit({ three: [three.feet, three.names, three.print === pair.print], two: [two.feet, two.names, two.print === single.print], none: [none.feet, none.names] });
		');

		$this->assertEquals([6, 0, TRUE], $result['three'], 'à côté d\'une espèce inconnue, la tomate et le basilic se suivent comme s\'ils n\'étaient que deux, sans nom couché');
		$this->assertEquals([5, 0, TRUE], $result['two'], 'une seule espèce connue se pose comme une culture seule');
		$this->assertEquals([0, 1], $result['none'], 'quand aucune n\'a de modèle, le nom reste couché sur la planche');

	}

	public function testTheListNamesACropTheSceneDraws(): void {

		$weeks = ['2026-W30', '2026-W38'];
		$known = $this->plan([[NULL, $weeks], ['tomate', $weeks], ['basilic', $weeks]]);
		// Les cultures arrivent par semaine de départ, que leurs identifiants ne suivent pas
		$earlier = $known;
		$earlier['series'][0]['cultivations'] = array_reverse($known['series'][0]['cultivations']);

		$result = $this->run(['known' => $known, 'earlier' => $earlier, 'none' => $this->plan([[NULL, $weeks], [NULL, $weeks]])], '
			emit([PLANS.known, PLANS.earlier, PLANS.none].map(plan => [...mount(plan).render("2026-07-01", null, null, false).shown]));
		');

		$this->assertEquals([
			[['Tomate', '#000002']],
			[['Basilic', '#000003']],
			[['Plante inconnue', '#000001']]
		], $result, 'la première culture que la scène sait dessiner donne son nom et sa couleur, et la première de toutes quand elle n\'en sait dessiner aucune');

	}

	/**
	 * Le liseré est la seule marque, sur le plan, de la culture choisie dans la liste : l'emprise de chacune de ses séries, et rien d'une autre.
	 */
	public function testTheCropChosenInTheListIsOutlined(): void {

		$weeks = ['2026-W30', '2026-W38'];

		$result = $this->run(['bed' => $this->plan([['tomate', $weeks], ['basilic', $weeks]])], '
			emit(["Tomate", "Basilic", null].map(species => {
				const { chosen } = mount(PLANS.bed).render("2026-07-01", null, species, false);
				return [chosen.outline.map(points => points.length), chosen.framed.length];
			}));
		');

		$this->assertEquals([[[4], 4], [[], 0], [[], 0]], $result, 'la série de la culture choisie se cerne et se cadre, sans culture choisie aucune ne se cerne');

	}

	/**
	 * La fiche d'une série, puis la ligne de cette série dans la fiche de sa planche. Sans dates, la série n'est pas dans la scène.
	 */
	public function testTheSheetHasTheColorOfTheBed(): void {

		$weeks = ['2026-W30', '2026-W38'];
		$crops = [[NULL, $weeks], ['tomate', $weeks]];

		$result = $this->run(['drawn' => $this->plan($crops), 'undated' => $this->plan($crops, series: ['start' => NULL, 'stop' => NULL])], '
			const colors = node => (typeof node === "string") ? [] : [...(node.color === null) ? [] : [node.color], ...node.children.flatMap(colors)];

			emit([PLANS.drawn, PLANS.undated].map(plan => {

				const crops = mount(plan), container = element();
				const { shown } = crops.render("2026-07-01", null, null, false);
				container.qs("[data-scene-sheet]").dataset.seriesUrl = "";

				const texts = new Proxy({ kind: { series: "", bed: "" } }, { get: (texts, key) => texts[key] ?? "" });
				const sheet = new MapSceneSheet({ container, texts, plan, crops, weekText: date => date, chosen: () => {}, closed: () => {} });
				// Le corps de la fiche d\'une série vient du plan d\'assolement, seul son titre est lu
				sheet.seriesSheet.render = () => {};

				return [[...shown.values()], ...["series", "bed"].map(kind => {
					sheet.show({ kind, id: 1, bed: 1 }, "2026-07-01");
					return colors((kind === "series") ? sheet.title : sheet.body);
				})];

			}));
		');

		$this->assertEquals([['#000002'], ['#000002'], ['#000002']], $result[0], 'la planche, la fiche de la série et celle de la planche ont la couleur de la tomate, seule dessinée');
		$this->assertEquals([[], ['#000001'], ['#000001']], $result[1], 'une série sans dates n\'est pas sur la planche, et la fiche a la couleur de sa première culture');

	}

	public function testTheSequenceFillsTheBed(): void {

		$plan = $this->orchard();
		$plan['beds'] = array_map(fn(array $bed) => ['length' => 1] + $bed, $plan['beds']);
		$plan['places'] = array_map(fn(array $place) => ['length' => 1] + $place, $plan['places']);

		$result = $this->run(['short' => $plan], '
			const turns = (counts, first) => MapSceneCrops.turns(counts, first).map(places => places.map(round));
			emit({
				turns: [turns([2, 5], 0), turns([2, 5], 1), turns([4, 1], 0)],
				short: [1, 2, 3].map(bed => lines(render(PLANS.short, "2026-07-15"), bed))
			});
		');

		// Une ligne sur deux et une sur cinq : une demie, un cinquième et une demie font six cinquièmes, que la planche ramène à un
		$this->assertEquals([[.208, .792], [.5]], $result['turns'][0], 'une suite un peu trop longue se resserre jusqu\'au bout');
		$this->assertEquals([[.5], [.111, .889]], $result['turns'][1], 'une suite un peu trop courte s\'étire jusqu\'au bout');
		$this->assertEquals([[.1], [.6]], $result['turns'][2], 'chaque ligne garde sa part de la longueur');

		$this->assertEquals(3, count($result['short']), 'les trois planches se lisent');

		foreach($result['short'] as $bed => $lines) {
			$this->assertEquals([self::TREES[$bed]], array_column($lines, 'slug'), 'une planche d\'un mètre ne porte qu\'un arbre, le premier de sa suite');
			$this->assertTrue($lines[0]['along'] > .3 and $lines[0]['along'] < .7, 'il en tient le milieu : '.$lines[0]['along']);
		}

	}

	public function testTheSequenceAlwaysEnds(): void {

		$result = $this->run([], '
			emit([[2, NaN], [NaN, 2], []].map(counts => MapSceneCrops.turns(counts, 0)));
		');

		$this->assertEquals([[[.5], []], [[], []], []], $result, 'une suite s\'arrête devant une culture dont le nombre de lignes n\'est pas un nombre, et sans culture elle est vide, sinon la page se fige');

	}

	public function testAnAssociatedPotatoHasNoRidgeUnderItsNeighbour(): void {

		$weeks = ['2026-W28', '2026-W30'];

		$result = $this->run(['alone' => $this->plan([['pomme-de-terre', $weeks]]), 'pair' => $this->plan([['pomme-de-terre', $weeks], ['haricot', $weeks]])], '
			emit([PLANS.alone, PLANS.pair].map(plan => {
				const crops = render(plan, "2026-06-20");
				return [[...new Set(feet(crops).map(({ slug }) => slug))].sort(), crops.ridgePool.mesh.count];
			}));
		');

		$this->assertEquals([['pomme-de-terre'], 1], $result[0], 'une pomme de terre seule tient une butte d\'un bout à l\'autre');
		$this->assertEquals([['haricot', 'pomme-de-terre'], 0], $result[1], 'associée à un haricot, elle n\'a que la butte de chaque pied');

	}

	/**
	 * D'un jour à l'autre, deux cultures d'autant de pieds portent tour à tour leurs fruits : ceux de la première ne restent pas.
	 */
	public function testFruitsMoveToTheCropThatBearsThem(): void {

		$planting = fn(int $id, int $cultivation, string $week) => [$id, self::SERIES, $cultivation, 2, $week, NULL, NULL, FALSE, NULL, NULL];

		$result = $this->run(['bed' => $this->plan(
			[['tomate', ['2026-W28', '2026-W30']], ['poivron', ['2026-W38', '2026-W40']]],
			length: 14, tasks: [$planting(1, self::CULTIVATION, '2026-W16'), $planting(2, self::CULTIVATION + 1, '2026-W28')]
		)], '
			const crops = mount(PLANS.bed);
			emit(["2026-07-15", "2026-09-16"].map(date => {
				crops.render(date, null, null, false);
				return { fruits: Object.keys(fruits(crops)), feet: ["tomate", "poivron"].map(slug => feet(crops).filter(foot => foot.slug === slug).length) };
			}));
		');

		$this->assertTrue($result[0]['feet'][0] > 1 and $result[0]['feet'][0] === $result[0]['feet'][1], 'la planche porte autant de tomates que de poivrons : '.json_encode($result[0]['feet']));
		$this->assertEquals([['tomate'], ['poivron']], array_column($result, 'fruits'), 'les fruits sont sur les tomates le 15 juillet, sur les poivrons le 16 septembre');

	}

	/**
	 * Une planche d'arbres et d'une culture basse : les oiseaux y trouvent chaque arbre, et les papillons sa plus haute culture.
	 */
	public function testBirdsAndButterfliesReadEveryCrop(): void {

		$weeks = ['2026-W36', '2026-W41'];

		$result = $this->run(['bed' => $this->plan([['pomme', $weeks], ['coing', $weeks], ['fraise', $weeks]], length: 45, series: ['cycle' => 'perennial', 'start' => '2025-12-29', 'stop' => '2027-01-03'])], '
			const crops = mount(PLANS.bed);
			emit(["2026-07-14", "2026-07-15", "2026-07-15"].map(date => {
				crops.render(date, null, null, false);
				const standing = feet(crops), [bloom] = [...crops.blooms.values()];
				const trees = standing.filter(({ slug }) => slug !== "fraise");
				return { places: crops.blooms.size, trees: trees.length, low: standing.length - trees.length, perches: bloom.perches.length, height: bloom.height / Math.max(...standing.map(({ tall }) => tall)) };
			}));
		');

		$this->assertEquals(3, count($result), 'les trois passages se lisent');

		foreach($result as $index => $read) {
			$this->assertTrue($read['trees'] > 4 and $read['low'] > 2, 'la planche porte des pommiers, des cognassiers et des fraisiers : '.json_encode($read));
			$this->assertEquals([1, $read['trees']], [$read['places'], $read['perches']], 'au passage '.($index + 1).', la planche publie chaque arbre une fois');
			$this->assertTrue($read['height'] > .88 and $read['height'] < 1.13, 'sa hauteur est celle de son plus grand arbre : '.$read['height']);
		}

	}

	public function testAGardenWithoutBedsSharesItsPlants(): void {

		$weeks = ['2026-W28', '2026-W31'];

		$result = $this->run(['alone' => $this->plan([['ble', $weeks]], whole: TRUE), 'pair' => $this->plan([['ble', $weeks], ['feverole', $weeks]], whole: TRUE)], '
			emit([PLANS.alone, PLANS.pair].map(plan => {
				const counts = {};
				feet(render(plan, "2026-06-15")).forEach(({ slug }) => { counts[slug] = (counts[slug] ?? 0) + 1; });
				return counts;
			}));
		');

		[$alone, $pair] = $result;

		$this->assertTrue(($alone['ble'] ?? 0) > 100, 'un champ de blé porte ses pieds : '.json_encode($alone));

		if($this->assertEquals(['ble', 'feverole'], array_keys($pair), 'un champ de blé et de féverole porte les deux : '.json_encode($pair)) === FALSE) {
			return;
		}

		$this->assertTrue(abs(array_sum($pair) - $alone['ble']) <= $alone['ble'] / 5, 'sans plus de pieds qu\'un champ de blé, à un cinquième près : '.json_encode($pair));
		$this->assertTrue(abs($pair['ble'] - $pair['feverole']) <= $alone['ble'] / 5, 'et autant de l\'un que de l\'autre : '.json_encode($pair));

	}

	public function testTheVisitorSeesTheSameCrops(): void {

		$plan = $this->plan(
			[['radis-botte', ['2026-W17', '2026-W18']], ['carotte', ['2026-W24', '2026-W27']]],
			harvests: [['2026-04-22', self::SERIES, self::CULTIVATION, 10, 'kg'], ['2026-04-28', self::SERIES, self::CULTIVATION, 10, 'kg'], ['2026-06-10', self::SERIES, self::CULTIVATION + 1, 80, 'kg'], ['2026-06-24', self::SERIES, self::CULTIVATION + 1, 20, 'kg']]
		);

		$result = $this->run(['member' => $plan, 'visitor' => SceneLib::blankForPublic($plan)], '
			emit(["2026-04-15", "2026-04-23", "2026-05-06", "2026-06-12"].map(date => [feet(render(PLANS.member, date)).length, print(render(PLANS.member, date)) === print(render(PLANS.visitor, date))]));
		');

		$this->assertEquals([TRUE, TRUE, TRUE, TRUE], array_column($result, 1), 'le visiteur voit les mêmes pieds, avant, pendant et entre les récoltes');
		$this->assertTrue(($result[0][0] ?? 0) === 14 and $result[1][0] < 14 and $result[2][0] === 7 and $result[3][0] < 7, 'et ces récoltes ont changé la planche : '.json_encode(array_column($result, 0)));

	}

	// Le verger de six espèces, une série sur trois planches de 45 m, récolté l'année d'après
	private function orchard(): array {
		return $this->plan(array_map(fn(string $fqn) => [$fqn, ['2027-W30', '2027-W35']], self::TREES), beds: 3, length: 45, width: 75, series: ['cycle' => 'perennial', 'start' => '2025-12-29', 'stop' => '2028-01-02']);
	}

	/**
	 * Une série sur `$beds` planches côte à côte, une place par planche. `$crops` porte l'espèce et les semaines de récolte prévues de
	 * chaque culture, dans l'ordre de leurs identifiants ; une espèce à `NULL` est hors du catalogue. `$whole` met la série sur un jardin
	 * de 60 m sur 40 sans planche.
	 */
	private function plan(array $crops, int $beds = 1, int $length = 10, int $width = 80, array $series = [], array $tasks = [], array $harvests = [], bool $whole = FALSE): array {

		[$lng, $lat] = $center = [3.1, 45.6];

		$at = fn(float $x, float $n) => [$lng + $x / (111320 * cos(deg2rad($lat))), $lat + $n / 110540];
		$ground = [$at(-30, -20), $at(30, -20), $at(30, 20), $at(-30, 20), $at(-30, -20)];
		$numbers = range(1, $beds);

		return [
			'version' => MapSetting::SCENE_VERSION, 'structure' => 1, 'name' => 'La plaine', 'season' => 2026, 'center' => $center,
			'zones' => [['id' => 1, 'name' => 'Parcelle', 'area' => 2400, 'coordinates' => $ground]],
			'plots' => [['id' => 1, 'name' => NULL, 'zone' => 1, 'zoneFill' => TRUE, 'mode' => Plot::OPEN_FIELD, 'decorGreenhouse' => NULL, 'length' => NULL, 'width' => NULL, 'area' => 2400, 'coordinates' => NULL]],
			'beds' => array_map(fn(int $number) => ['id' => $number, 'name' => (string)$number, 'plot' => 1, 'zoneFill' => FALSE, 'plotFill' => $whole, 'length' => $whole ? NULL : $length, 'width' => $whole ? NULL : $width, 'alleyWidth' => $whole ? NULL : 50], $numbers),
			'bedsDrawn' => $whole ? [] : array_map(fn(int $number) => ['bed' => $number, 'plot' => 1, 'season' => 2026, 'corner' => $at($number * 1.5, -20 + $length), 'angle' => M_PI / 2], $numbers),
			'layers' => [], 'decor' => [], 'buildings' => [], 'objects' => [],
			'decorAdopted' => FALSE, 'decorReach' => ['center' => $center, 'distance' => 5000], 'terrain' => ['grass' => 'tender', 'soil' => 'loam'],
			'places' => array_map(fn(int $number) => ['id' => self::PLACE + $number - 1, 'bed' => $number, 'series' => self::SERIES, 'length' => $whole ? NULL : $length, 'area' => $whole ? 2400 : $length * $width / 100], $numbers),
			'series' => [$series + [
				'id' => self::SERIES, 'name' => 'Série', 'season' => 2026, 'cycle' => 'annual', 'status' => 'open', 'start' => '2026-03-02', 'stop' => '2026-10-25',
				'cultivations' => array_map(fn(int $index, array $crop) => [
					'id' => self::CULTIVATION + $index, 'fqn' => $crop[0], 'plant' => ($crop[0] === NULL) ? 'Plante inconnue' : ucfirst($crop[0]), 'color' => '#00000'.($index + 1),
					'plantCycle' => in_array($crop[0], self::PERENNIALS, TRUE) ? 'perennial' : 'annual', 'varieties' => [], 'harvested' => NULL, 'harvestWeeksExpected' => $crop[1]
				], array_keys($crops), $crops)
			]],
			'actions' => [['id' => 1, 'fqn' => 'recolte', 'name' => 'Récolte'], ['id' => 2, 'fqn' => 'plantation', 'name' => 'Plantation']],
			'columns' => ['tasks' => SceneLib::COLUMNS_TASK, 'harvests' => SceneLib::COLUMNS_HARVEST, 'crew' => SceneLib::COLUMNS_CREW],
			'tasks' => $tasks, 'harvests' => $harvests, 'crew' => [], 'team' => []
		];

	}

	/**
	 * `PLANS` sous node, et de quoi les lire : `render()` monte un plan et le montre à une date, `feet()` rend les pieds d'une planche
	 * d'un bout à l'autre, `lines()` les réunit par ligne, `fruits()` compte les fruits de chaque espèce, et `print()` est l'image entière.
	 */
	private function run(array $plans, string $scenario): array {

		$script = '
			const directory = '.json_encode(LIME_DIRECTORY).';
			const PLANS = '.json_encode($plans).';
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
				for(const name of ["geometry", "species", "stage", "crop", "fruit"]) {
					modules[name] = await import("file://" + js + name + ".js");
				}

				const read = file => readFileSync(directory + "/" + file);
				const json = file => JSON.parse(read(file).toString("utf8"));
				const bin = read("base/scene/static/model/models.bin");
				const baked = { index: json("base/scene/static/model/models.json"), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.byteLength) };
				const catalog = { species: json("base/scene/model/species.json"), alias: json("base/scene/model/alias.json") };

				const source = ["base/scene/static/js/loader.js", "base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneDecor.js"].map(file => read(file).toString("utf8")).join("\n");
				// De la page, ce qu\'il faut pour écrire le nom d\'une culture hors du catalogue sur sa planche, et pour remplir la fiche : un
				// élément garde ses enfants et la couleur de sa pastille, et rend le même élément au même sélecteur
				const element = () => {

					const found = new Map();
					const node = {
						color: null, children: [], dataset: {}, style: { setProperty: (name, value) => { node.color = value; } },
						classList: { add: () => {}, remove: () => {}, toggle: () => {} },
						addEventListener: () => {},
						append: (...children) => { node.children.push(...children); },
						replaceChildren: (...children) => { node.children = children; },
						qs: selector => found.get(selector) ?? found.set(selector, element()).get(selector),
						getContext: () => ({ measureText: name => ({ width: 40 * name.length }), strokeText: () => {}, fillText: () => {} })
					};

					return node;

				};
				const context = vm.createContext({ window: {}, document: { documentElement: { lang: "fr" }, addEventListener: () => {}, createElement: element }, visibleThousands: text => text, console, clearTimeout, structuredClone });
				const { SceneLoader, ScenePlanGeometry, MapSceneCrops, MapSceneSheet } = vm.runInContext(source + "\n;({ SceneLoader, ScenePlanGeometry, MapSceneCrops, MapSceneSheet })", context);

				const addons = { mergeGeometries: utils.mergeGeometries, mergeVertices: utils.mergeVertices, toCreasedNormals: utils.toCreasedNormals };
				const socle = SceneLoader.create({ three: { THREE, addons, sceneBuildModel }, modules, baked, catalog }, ["species.get", "species.woody", "crop.models", "crop.layout", "crop.scatter", "crop.material", "crop.pool", "crop.tint", "crop.ridge", "crop.ridgeGeometry", "crop.placeRidges", "fruit.shapes", "fruit.material", "fruit.place", "fruit.registry", "fruit.harvestedWhole", "fruit.underground", "stage.timeline", "stage.at", "stage.monday", "stage.week"]);

				const soil = new THREE.MeshToonMaterial();
				const mount = plan => new MapSceneCrops(socle, plan, new ScenePlanGeometry(plan), new THREE.Group(), null, null, { value: 0 }, soil, soil, 1, false, false);
				const round = value => Math.round(value * 1000) / 1000;

				const render = (plan, date) => {
					const crops = mount(plan);
					crops.render(date, null, null, false);
					return crops;
				};

				// Un pied nu ou roux est un bois et un feuillage à la même place, il se compte par son bois
				const feet = (crops, bed = 1) => {

					const r = crops.beds.get(bed).rectangle;

					return [...crops.pools].filter(([key]) => key.endsWith("+feuilles") === false && key.endsWith("+seuls") === false).flatMap(([key, { mesh }]) => Array.from({ length: mesh.count }, (_, i) => {
						const at = mesh.instanceMatrix.array.subarray(i * 16, i * 16 + 16), x = at[12] - r.origin.x, n = -at[14] - r.origin.n;
						return { slug: key.split("+")[0], along: round(x * r.u.x + n * r.u.n), across: round(x * r.w.x + n * r.w.n), size: round(Math.hypot(at[0], at[2])), tall: at[5], x: at[12], z: at[14] };
					})).filter(({ across }) => across > 0 && across < r.width).sort((a, b) => a.along - b.along || a.across - b.across);

				};

				const lines = (crops, bed) => feet(crops, bed).reduce((lines, { slug, along }) => {
					if(lines.at(-1)?.along === along && lines.at(-1).slug === slug) {
						lines.at(-1).feet++;
					} else {
						lines.push({ slug, along, feet: 1 });
					}
					return lines;
				}, []);

				// Un fruit est à l\'espèce du pied le plus proche
				const fruits = crops => {

					const standing = feet(crops), counts = {};

					for(const { mesh } of crops.fruitPools.values()) {
						for(let i = 0; i < mesh.count; i++) {
							const [x, , z] = mesh.instanceMatrix.array.subarray(i * 16 + 12, i * 16 + 15);
							const { slug } = standing.reduce((near, foot) => (Math.hypot(foot.x - x, foot.z - z) < Math.hypot(near.x - x, near.z - z)) ? foot : near);
							counts[slug] = (counts[slug] ?? 0) + 1;
						}
					}

					return counts;

				};

				const print = crops => JSON.stringify([
					...[...crops.pools].filter(([, { mesh }]) => mesh.count > 0).sort(([a], [b]) => a.localeCompare(b)).map(([key, { mesh, leaf, tints }]) => [key, [[mesh.instanceMatrix, 16], [leaf, 2], [tints, 4]].map(([attribute, size]) => (attribute === null) ? null : [...attribute.array.subarray(0, mesh.count * size)])]),
					...[...crops.fruitPools].filter(([, { mesh }]) => mesh.count > 0).sort(([a], [b]) => a.localeCompare(b)).map(([key, { mesh }]) => [key, [...mesh.instanceMatrix.array.subarray(0, mesh.count * 16)]])
				]);

				'.$scenario.'
			})().catch(error => {
				process.stderr.write(String(error.stack));
				process.exit(1);
			});
		';

		return \scene\NodeTest::run($this, $script, 'ce test éprouve les cultures associées du plan 3D');

	}

}
?>
