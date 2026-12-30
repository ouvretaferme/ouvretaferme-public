<?php
namespace map;

/**
 * L'ombrage et les saisons des cultures du plan 3D (`static/js/scene.js`), éprouvés sous node tels que le navigateur charge les
 * fichiers.
 *
 * Les paliers d'ombrage (`MapScene.draw()`). Le plan donne aux cultures une seconde rampe, les quatre mêmes valeurs fondues l'une dans
 * l'autre : les pieds, le feuillage des ligneux et les fruits posés la prennent, la butte et la terre des planches gardent les
 * marches franches du reste de la scène. Un champ monté sans cette rampe (`MapSceneField`, option `gradientMapCrops`) ombre ses
 * cultures par celle qu'il reçoit pour tout le reste : c'est ce qu'attend une scène qui pose le champ tel quel.
 *
 * L'année des ligneux (`MapSceneCrops.plant()`), sur une planche de pommiers, une de framboisiers, une de mures, une de
 * myrtilliers, une de sureaux et une d'eucalyptus sans récolte, et une de kiwis récoltés jusqu'à fin novembre. Leur feuillage
 * roussit puis tombe aux dates des arbres du décor, le curseur arrêté comme pendant la lecture, et repousse à la mi-mars, ou plus
 * tard pour un fruitier qui fleurit, un kiwi, une vigne, un figuier et un noyer, chacun à sa date. Le framboisier et la mure passent
 * l'hiver sur leurs cannes, les autres sur leur bois rigide, l'eucalyptus et les agrumes gardent leurs feuilles.
 * Du 14 septembre au 3 janvier, où l'année montrée finit, et du 29 décembre, où elle commence, au 21 avril, où les kiwis ont pris
 * leurs jeunes fruits, un jour ne change qu'un peu du jour d'avant, et l'image d'un jour ne dépend pas des jours montrés avant lui.
 *
 * La fleur des fruitiers, sur deux planches par espèce, où chacun des huit retards se trouve. Chaque espèce s'ouvre, fleurit et passe
 * à ses jours, dans ses tons, du bois nu à la feuille, ou sur ses premières feuilles pour le poirier et le pommier, et passe par le
 * vert de sa jeune feuille, les petits morceaux d'abord. Un cerisier, un poirier et un pommier plantés l'année d'avant attendent la
 * fin de leur fleur pour porter leurs fruits. Huit planches de poiriers tiennent plus de pieds que la première réserve d'une
 * variante. Le nuanceur des feuilles se rejoue en JavaScript : aucune carte graphique ne tourne ici, et la compilation du nuanceur
 * se constate dans Chrome. Que les tons soient beaux se juge à l'œil.
 *
 * Les fruits et la récolte, sur une planche seule par calendrier de récolte. Au printemps, un pied ne porte pas de fruits avant
 * d'avoir toutes ses feuilles. À l'automne, il les perd quand il lui reste moins de la moitié de ses feuilles en surface, et une
 * récolte en cours ou à venir dans l'année lui garde ses fruits et cette moitié, à laquelle ils tiennent. Ils suivent jour après jour les
 * feuilles qui rétrécissent, même ceux qu'une planche étroite ou une série courte a ramenés vers leur pied. La couleur du roux et la
 * forme des cannes se jugent à l'œil, pas ici.
 *
 * Les touffes, sur une planche de chaque ligneux du catalogue (`tuftsOf()` et `anchorsOf()`, `crop.js`). Une coque peinte de plusieurs
 * verts rétrécit et repousse d'un bloc, chaque jour, vers le bois, et sa fleur s'ouvre vert par vert. Les feuilles détachées vont au bois
 * chacune de son côté.
 *
 * La couleur des fruits, sur une planche seule par espèce. Ceux d'une espèce qui a un vert (`UNRIPE`, `fruit.js`) le gardent tant
 * qu'ils grossissent, tous de la même couleur, et ont viré avant la première récolte de leur culture, prévue ou saisie. Une espèce de
 * deux couleurs vire vers chacune, et trois cultures associées murissent chacune à sa récolte. Une culture sans récolte, une espèce
 * qui se cueille aussi verte ou dont la couleur est peinte dans la forme, et un appelant qui ne dit rien de la maturité, comme le
 * bourg, gardent la couleur mûre. Que ces verts se détachent du feuillage se juge à l'œil.
 *
 * Aucune écriture, aucune base ouverte : le plan est écrit dans le scénario, le rendu, le document et les textes sont des
 * doublures.
 *
 * Lancement : dev/test package=map file=SceneCropsRamp
 */
class SceneCropsRampTest extends \Test {

	public function testCropsTakeTheBlendedRamp(): void {

		$result = $this->run()['plan'] ?? [];

		$this->assertEquals(['linear', 'linear', 'linear'], $result['crops'] ?? NULL, 'les pieds, le feuillage des ligneux et les fruits posés sont ombrés en paliers fondus');
		$this->assertTrue($result['shared'] ?? NULL, 'les trois matières des cultures partagent une seule rampe');
		$this->assertEquals([150, 192, 228, 255], $result['values'] ?? NULL, 'la rampe fondue porte les quatre valeurs de la rampe franche');

	}

	public function testRidgeAndSoilKeepTheSteps(): void {

		$result = $this->run()['plan'] ?? [];

		$this->assertEquals(['nearest', 'nearest', 'nearest'], $result['ground'] ?? NULL, 'la butte, la terre des planches et la terre sous abri gardent les marches franches');
		$this->assertTrue($result['ridgeIsSoil'] ?? NULL, 'la butte est ombrée par la rampe même de la terre de sa planche');

	}

	public function testBothRampsAreReleased(): void {

		$result = $this->run()['plan'] ?? [];

		$this->assertEquals([TRUE, TRUE], $result['released'] ?? NULL, 'la scène tient les deux rampes parmi ce qu\'elle libère en se fermant');

	}

	public function testFieldWithoutCropsRampKeepsItsOwn(): void {

		$result = $this->run()['field'] ?? [];

		$this->assertEquals([TRUE, TRUE, TRUE, TRUE], $result['same'] ?? NULL, 'sans rampe des cultures, pieds, feuillage, fruits et butte prennent la rampe du champ');

	}

	public function testOrchardTurnsAndShedsWhileStopped(): void {

		$result = $this->run()['orchard'] ?? [];
		$apple = $result['apple'] ?? [];
		$feet = $apple['2026-09-30']['pomme']['count'] ?? 0;

		$this->assertTrue($feet >= 8, 'la planche porte assez de pommiers pour que chacun des huit retards y soit');
		$this->assertEquals(['pomme'], array_keys($apple['2026-09-30'] ?? []), 'le 30 septembre, chaque pommier est vert et entier');

		$rust = $apple['2026-10-12']['pomme+feuilles']['rust'] ?? [0, 0];

		$this->assertTrue($rust[0] < $rust[1], 'le 12 octobre, les pommiers ne sont pas tous au même roux : '.implode(' à ', $rust));

		$this->assertEquals([$feet, $feet], [$apple['2026-10-21']['pomme+nu']['count'] ?? NULL, $apple['2026-10-21']['pomme+feuilles']['count'] ?? NULL], 'le 21 octobre, chaque pommier est posé en bois et feuillage');
		$this->assertEquals([1, 1], $apple['2026-10-21']['pomme+feuilles']['leaf'] ?? NULL, 'le 21 octobre, aucun pommier n\'a perdu de feuilles');
		$this->assertTrue(($apple['2026-10-21']['pomme+feuilles']['rust'][0] ?? 0) > .3, 'le 21 octobre, chaque pommier est roux');

		$leaf = $apple['2026-11-05']['pomme+feuilles']['leaf'] ?? [0, 1];

		$this->assertTrue($leaf[0] > .2 and $leaf[1] < .9, 'le 5 novembre, chaque pommier a perdu une part de ses feuilles et en garde une : '.implode(' à ', $leaf));
		$this->assertEquals([.7, .7], $apple['2026-11-05']['pomme+feuilles']['rust'] ?? NULL, 'le 5 novembre, chaque pommier a fini de roussir');
		$this->assertEquals(['pomme+nu' => $feet], array_map(fn($variant) => $variant['count'], $apple['2026-11-24'] ?? []), 'le 24 novembre, il ne reste que le bois de chaque pommier');

		$this->assertEquals([
			'rust' => '2026-10-05',
			'fall' => '2026-10-22',
			'decorFall' => '2026-10-22',
			'last' => '2026-11-23'
		], $result['days'] ?? NULL, 'les pommiers commencent à perdre leurs feuilles le même jour que les arbres du décor, et la dernière tombe la veille du 24 novembre');

		$this->assertEquals(0, $result['strayed'] ?? NULL, 'le feuillage de chaque pied reste sur son bois');

	}

	public function testCanesStayBareInWinter(): void {

		$result = $this->run()['orchard'] ?? [];
		$feet = $result['feet'] ?? [];

		$this->assertEquals(['pomme', 'framboise', 'mure', 'myrtille', 'sureau', 'eucalyptus', 'kiwi'], array_keys($feet), 'chaque espèce du plan est posée le 15 août');

		$this->assertEquals([
			'pomme+nu' => $feet['pomme'] ?? NULL,
			'framboise+nu' => $feet['framboise'] ?? NULL,
			'mure+nu' => $feet['mure'] ?? NULL,
			'myrtille+nu' => $feet['myrtille'] ?? NULL,
			'sureau+nu' => $feet['sureau'] ?? NULL,
			'eucalyptus' => $feet['eucalyptus'] ?? NULL,
			'kiwi+nu' => $feet['kiwi'] ?? NULL
		], $result['winter'] ?? NULL, 'le 5 janvier, chaque ligneux est nu sauf l\'eucalyptus');

		$this->assertEquals([
			'pomme' => [0],
			'framboise' => [0, .2],
			'mure' => [0, .2],
			'myrtille' => [0],
			'sureau' => [0],
			'kiwi' => [0]
		], $result['wood'] ?? NULL, 'le framboisier et la mure gardent leurs cannes, qui balancent un peu, avec leurs fils ; le bois des autres est rigide');

	}

	/**
	 * `$dates` donne, dans l'ordre : le premier jour où les planches montrent une fleur, le premier et le dernier où les huit dixièmes de
	 * leurs houppiers sont en fleur, le dernier où il en reste une, et celui d'où tous les pieds sont entiers et verts jusqu'au dernier jour
	 * lu, le 17 mai, ou le 5 juin pour l'aubépine.
	 * `$leaf` est le premier jour où elles montrent une feuille, `$tones` les tons de la pleine fleur, le plus étendu d'abord, et `$young`
	 * les verts de jeune feuille.
	 */
	private function assertFlowers(string $slug, array $dates, string $leaf, array $tones, array $young, int $walked = 91): void {

		$result = $this->run()['flowers'][$slug] ?? [];

		$this->assertTrue(($result['feet'] ?? 0) >= 8, $slug.' : les planches portent assez de pieds pour chacun des huit retards');
		$this->assertEquals($walked, $result['walked'] ?? NULL, $slug.' : chaque jour depuis le 16 février est lu');
		$this->assertEquals($dates, $result['dates'] ?? NULL, $slug.' : la fleur s\'ouvre, tient et passe à ses jours, puis les pieds sont verts : '.implode(', ', array_map(strval(...), $result['dates'] ?? [])));
		$this->assertEquals($leaf, $result['leaf'] ?? NULL, $slug.' : la première feuille vient à son jour : '.($result['leaf'] ?? ''));
		$this->assertEquals($tones, $result['tones'] ?? NULL, $slug.' : en pleine fleur, les houppiers n\'ont que les tons de l\'espèce : '.implode(', ', $result['tones'] ?? []));
		$this->assertEquals($young, $result['young'] ?? NULL, $slug.' : au printemps, les houppiers passent par le vert de leur jeune feuille : '.implode(', ', $result['young'] ?? []));
		$this->assertEquals([TRUE, TRUE], $result['small'] ?? NULL, $slug.' : les petits morceaux du houppier fleurissent et défleurissent les premiers');

	}

	public function testApricotFlowers(): void {
		$this->assertFlowers('abricot', ['2026-03-03', '2026-03-08', '2026-03-22', '2026-03-26', '2026-03-30'], '2026-03-21', ['#fdf8fb', '#f7dbe3'], ['#a3c469', '#a9cb6a', '#b4d36f']);
	}

	public function testPeachFlowers(): void {
		$this->assertFlowers('peche', ['2026-03-10', '2026-03-15', '2026-03-29', '2026-04-02', '2026-04-06'], '2026-03-28', ['#ee8fb4', '#f8bcd2', '#d9608f'], ['#a4c56a', '#aecf6d', '#b0bc69']);
	}

	public function testPlumFlowers(): void {
		$this->assertFlowers('prune', ['2026-03-24', '2026-03-29', '2026-04-05', '2026-04-09', '2026-04-13'], '2026-04-04', ['#fdfbff', '#dde4b8'], ['#9fbd68', '#a1c169', '#a6c66b']);
	}

	public function testMirabelleFlowers(): void {
		$this->assertFlowers('mirabelle', ['2026-03-31', '2026-04-05', '2026-04-12', '2026-04-16', '2026-04-20'], '2026-04-11', ['#fdfbfa', '#dde4b8'], ['#a3c369', '#a8ca6c', '#aed06f']);
	}

	public function testCherryFlowers(): void {
		$this->assertFlowers('cerise', ['2026-03-31', '2026-04-05', '2026-04-12', '2026-04-16', '2026-04-20'], '2026-04-11', ['#f8dfe8', '#fdf7fb'], ['#a0bf68', '#a3c669']);
	}

	public function testPearFlowers(): void {
		$this->assertFlowers('poire', ['2026-03-31', '2026-04-10', '2026-04-12', '2026-04-16', '2026-04-20'], '2026-03-31', ['#fdfcff', '#dde4b8'], ['#9fbd68', '#a1c169', '#a3c469']);
	}

	public function testAppleFlowers(): void {
		$this->assertFlowers('pomme', ['2026-04-14', '2026-04-19', '2026-04-26', '2026-04-30', '2026-05-04'], '2026-04-02', ['#e4e8cb', '#f7dfe7', '#fdf4f8'], ['#a1bf68', '#a4c669', '#a8cb6b']);
		$this->assertEquals(['#a1bf68', '#a4c669', '#a8cb6b'], $this->run()['flowers']['pomme']['bud'] ?? NULL, 'avant sa fleur, un pommier n\'a que le vert de sa jeune feuille');
	}

	public function testServiceberryFlowers(): void {
		$this->assertFlowers('amelanchier', ['2026-04-09', '2026-04-14', '2026-04-18', '2026-04-21', '2026-04-26'], '2026-04-17', ['#fdfdfb', '#eef0dc'], ['#a1c168', '#a6c66b', '#aecd6f']);
	}

	public function testHawthornFlowersOnItsLeaves(): void {
		$this->assertFlowers('aubepine', ['2026-05-04', '2026-05-09', '2026-05-23', '2026-05-26', '2026-05-31'], '2026-04-02', ['#fdfbf8', '#dde4b8'], ['#a0bd67', '#a1bf68', '#a6c66a'], 110);
	}

	public function testAlmondFlowers(): void {
		$this->assertFlowers('amande', ['2026-02-19', '2026-02-24', '2026-03-10', '2026-03-14', '2026-03-18'], '2026-03-09', ['#fdf3f7', '#f6d3de'], ['#a2c169', '#a8c76c', '#b2cf76']);
	}

	public function testPomegranateFlowersRedOnItsLeaves(): void {

		$grenade = $this->run()['south']['grenade'] ?? [];

		$this->assertEquals([0, 0, 0], [$grenade['2026-05-20']['red'] ?? NULL, $grenade['2026-07-20']['red'] ?? NULL, $grenade['2026-10-01']['red'] ?? NULL], 'aucune fleur le 20 mai, le 20 juillet ni le 1er octobre');
		$this->assertTrue($grenade['2026-06-20']['red'] > .02 and $grenade['2026-06-20']['red'] < .2, 'le 20 juin, le rouge pique le feuillage sans le couvrir : '.$grenade['2026-06-20']['red']);
		$this->assertEquals(['#3a702e', '#559038', '#86b84a'], $grenade['2026-10-01']['greens'] ?? NULL, 'le houppier a trois verts, le plus clair aux bourgeons');
		$this->assertEquals([['#3a702e', '#559038'], ['#3a702e', '#559038']], [array_slice($grenade['2026-05-20']['greens'], 0, 2), $grenade['2026-06-20']['greens']], 'avant la fleur et sous elle, les feuilles gardent leurs deux verts');
		$this->assertEquals([[], ['#b3bf5c']], [$grenade['2026-06-20']['fruits'], $grenade['2026-08-15']['fruits']], 'aucun fruit sous les fleurs, des grenades vertes à la mi-aout');
		$this->assertTrue(array_diff($grenade['2026-10-12']['fruits'] ?? [], ['#c92f2f', '#dc6a3a']) === [] and ($grenade['2026-10-12']['fruits'] ?? []) !== [], 'mûres à leur récolte : '.implode(', ', $grenade['2026-10-12']['fruits'] ?? []));

	}

	public function testPersimmonsHangOnBareWood(): void {

		$kaki = $this->run()['south']['kaki'] ?? [];

		$this->assertEquals([0, 0], [$kaki['2026-12-05']['leaf'] ?? NULL, $kaki['2026-12-13']['leaf'] ?? NULL], 'le 5 et le 13 décembre, les plaqueminiers sont nus, en pleine récolte');
		$this->assertTrue($kaki['2026-10-20']['fruits'] > 50, 'le 20 octobre, avant la récolte, ils portent leurs fruits');
		$this->assertEquals([$kaki['2026-10-20']['fruits'], $kaki['2026-10-20']['fruits']], [$kaki['2026-12-05']['fruits'], $kaki['2026-12-13']['fruits']], 'aucun fruit ne tombe avec les feuilles');
		$this->assertEquals([0, 0], [$kaki['2026-12-05']['loose'], $kaki['2026-12-13']['loose']], 'chaque fruit touche le bois');
		$this->assertEquals([0, 0], [$kaki['2026-12-14']['fruits'], $kaki['2026-03-20']['fruits']], 'plus aucun une fois la récolte finie, ni au printemps');

	}

	public function testPersimmonsPassTheNewYear(): void {

		$passed = $this->run()['south']['passed'] ?? [];

		$this->assertEquals(['2026-W45 2026-W53', '2026-W45 2027-W03', '2027-W02 2027-W04', ''], array_keys($passed), 'chaque récolte est jouée, celle qu\'aucune semaine ne prévoit comprise');

		foreach($passed as $weeks => $fruits) {

			$this->assertTrue($fruits['2026-12-31'] > 50, $weeks.' : le 31 décembre, les plaqueminiers portent leurs fruits');
			$this->assertEquals([$fruits['2026-12-31'], $fruits['2026-12-31']], [$fruits['2027-01-01'], $fruits['2027-01-03']], $weeks.' : ils les gardent au nouvel an, jusqu\'au 3 janvier que l\'année montre encore');
			$this->assertEquals([0, 0], [$fruits['2025-12-31'], $fruits['2026-01-10']], $weeks.' : au début de la saison, ils n\'en ont pas encore');

		}

		$this->assertTrue(($this->run()['south']['late']['2026-10-01'] ?? 0) > 0, 'récoltés l\'année d\'après seulement, ils portent des fruits verts le 1er octobre');
		$this->assertEquals([0, 0], [$this->run()['south']['late']['2026-12-31'] ?? NULL, $this->run()['south']['late']['2027-01-01'] ?? NULL], 'mais ne les gardent pas un an sur le bois nu');
		$this->assertEquals([0, 0], [$this->run()['south']['settled']['2025-12-31'] ?? NULL, $this->run()['south']['settled']['2026-01-10'] ?? NULL], 'plantés depuis deux ans et sans récolte prévue, ils ne portent pas les fruits de l\'hiver d\'avant');
		$this->assertTrue(($this->run()['south']['settled']['2026-12-31'] ?? 0) > 50, 'mais bien ceux de l\'année');

	}

	public function testCitrusKeepLeavesAndFruitsInWinter(): void {

		$citrus = $this->run()['south']['citrus'] ?? [];

		$this->assertEquals(['citron', 'clementine', 'kumquat', 'mandarine', 'orange', 'pomelo'], array_keys($citrus), 'chaque agrume est joué');

		foreach($citrus as $slug => $tree) {
			$this->assertEquals([[$slug], [$slug]], [$tree['summer'], $tree['winter']], $slug.' : le 15 aout comme du 1er novembre au 3 janvier, le pied est entier, ni nu ni roux');
			$this->assertTrue($tree['fewest'] > 0 and $tree['fewest'] === $tree['most'], $slug.' : récolté de novembre à février, il porte tous ses fruits chaque jour jusqu\'au 3 janvier : '.$tree['fewest'].' à '.$tree['most']);
		}

	}

	public function testEachCitrusHasItsOwnFruit(): void {

		$fruits = array_map(fn($tree) => $tree['fruit'], $this->run()['south']['citrus'] ?? []);

		$this->assertEquals([
			'citron' => ['fuseau', ['#efc81e', '#f7dc2e']],
			'clementine' => ['gousse', ['#f2701c', '#f58a24']],
			'kumquat' => ['gousse', ['#f28318', '#f59a24']],
			'mandarine' => ['gousse', ['#f5892a', '#f7a03a']],
			'orange' => ['gousse', ['#f28318', '#f59a2a']],
			'pomelo' => ['gousse', ['#efd982', '#f3e48c']]
		], array_map(fn($fruit) => [implode(' ', $fruit['shapes']), $fruit['colors']], $fruits), 'en récolte, chaque agrume a la forme et les teintes de son fruit : jaune pour le citron et le pomelo, orange pour les autres');

		$widths = array_map(fn($fruit) => $fruit['width'], $fruits);

		foreach(['pomelo' => 'orange', 'orange' => 'mandarine', 'mandarine' => 'clementine', 'clementine' => 'kumquat'] as $larger => $smaller) {
			$this->assertTrue($widths[$larger] > 1.05 * $widths[$smaller], $larger.' : son fruit est plus large que celui de l\'espèce '.$smaller.' : '.$widths[$larger].' contre '.$widths[$smaller].' m');
		}

		$this->assertTrue($widths['pomelo'] > 1.4 * $widths['orange'], 'un pomelo est près d\'une fois et demie plus large qu\'une orange');

		$tall = array_map(fn($fruit) => $fruit['tall'], $fruits);

		$this->assertTrue($tall['citron'] > 1.3 and $tall['kumquat'] > 1.3, 'le citron et le kumquat sont plus hauts que larges : '.$tall['citron'].' et '.$tall['kumquat']);
		$this->assertTrue($tall['mandarine'] < .8, 'la mandarine est aplatie : '.$tall['mandarine']);
		$this->assertTrue(abs($tall['clementine'] - 1) < .1 and abs($tall['orange'] - 1) < .1 and abs($tall['pomelo'] - 1) < .1, 'la clémentine, l\'orange et le pomelo sont ronds : '.$tall['clementine'].', '.$tall['orange'].' et '.$tall['pomelo']);

	}

	/**
	 * Quatre espèces se montraient par le modèle d'une voisine : chacune a le sien, et ses fruits au bout de ses propres branches.
	 */
	public function testFormerBorrowersHaveTheirOwnShape(): void {

		$freed = $this->run()['freed'] ?? [];

		$this->assertEquals(array_keys(self::NEIGHBOURS), array_keys($freed['shapes'] ?? []), 'chaque espèce est lue');

		foreach($freed['shapes'] ?? [] as $slug => ['found' => $found, 'gap' => $gap]) {
			$this->assertEquals(array_fill(0, count($found), $slug), $found, $slug.' : son fqn et ses noms trouvent son entrée');
			$this->assertTrue($gap > .04, $slug.' : son pied ne se superpose pas à celui de l\'espèce '.self::NEIGHBOURS[$slug].', ramenés à la même taille : '.$gap);
		}

		$this->assertEquals(['amande', 'jujube', 'pistache'], array_keys($freed['fruits'] ?? []), 'chaque arbre a ses fruits');

		foreach($freed['fruits'] ?? [] as $slug => $gap) {
			$this->assertTrue($gap > .02, $slug.' : ses fruits ne sont pas aux places de ceux de l\'espèce '.self::NEIGHBOURS[$slug].' : '.$gap);
		}

	}

	public function testJujubeHasItsOwnBark(): void {

		$bark = $this->run()['south']['bark'] ?? [];

		$this->assertEquals(['#6b3a2c', '#c08f72'], $bark['cerise'] ?? NULL, 'le cerisier garde son écorce rouge et ses bagues claires');
		$this->assertEquals(['#75695b'], $bark['jujube'] ?? NULL, 'le jujubier a un bois gris brun d\'une seule teinte, sans bague');

	}

	public function testSouthernFruitsHaveTheirTree(): void {

		$named = $this->run()['south']['named'] ?? [];

		$this->assertEquals(array_map(fn($slug) => [$slug, $slug], array_combine(self::SOUTH, self::SOUTH)), $named, 'chaque espèce du référentiel, et l\'arbre qu\'une structure nomme elle-même, trouvent leur entrée');

		$sizes = $this->run()['south']['sizes'] ?? [];
		$this->assertEquals(6, count(array_unique(array_map(json_encode(...), array_intersect_key($sizes, array_flip(['citron', 'clementine', 'kumquat', 'mandarine', 'orange', 'pomelo']))))), 'six agrumes partagent un modèle, chacun à sa taille');
		$this->assertEquals([[1.8, 2], [3.5, 3.3]], [$sizes['kumquat'] ?? NULL, $sizes['amande'] ?? NULL], 'l\'emprise et la hauteur du catalogue passent avant celles du modèle, que le kumquat emprunte et que l\'amandier a en propre');

	}

	public function testFlowerDependsOnTheDateOnly(): void {

		$result = $this->run();
		$flowers = $result['flowers'] ?? [];

		$this->assertEquals(10, count($flowers), 'chaque espèce qui fleurit est lue');

		foreach($flowers as $slug => $flower) {

			// Sur le bois nu, une fleur s'ouvre en cinq jours ; une feuille pousse en douze
			$leaf = in_array($slug, ['poire', 'pomme', 'aubepine']) ? .125 : .3;

			$this->assertEquals([], $flower['apart'], $slug.' : le curseur arrêté et la lecture montrent les mêmes pieds chaque jour');
			$this->assertTrue($flower['jump']['leaf'] > 0 and $flower['jump']['leaf'] <= $leaf, $slug.' : d\'un jour au suivant, un houppier ne sort que d\'une part de sa taille : '.$flower['jump']['leaf']);
			$this->assertTrue($flower['jump']['flower'] > 0 and $flower['jump']['flower'] <= .27, $slug.' : d\'un jour au suivant, les planches ne fleurissent ou ne défleurissent que d\'un quart : '.$flower['jump']['flower']);

		}

		$this->assertEquals([TRUE, TRUE, TRUE], $result['together']['paths'] ?? NULL, 'le 14 avril est le même après l\'hiver, après l\'été et après une lecture');
		$this->assertEquals([0, 0, 0], $result['together']['winter'] ?? NULL, 'le 5 janvier, le 28 février et le 2 janvier d\'après, les sept fruitiers sont en bois nu');
		$this->assertEquals('2028-03-30', $result['leapFlower'] ?? NULL, 'une année bissextile, la fleur vient au même jour de l\'année, une date plus tôt');

	}

	public function testOtherWoodyPlantsDoNotFlower(): void {

		$result = $this->run();
		$flowerless = $result['flowerless'] ?? [];

		$this->assertEquals(['coing', 'sureau', 'kiwi', 'noix', 'figue', 'vigne', 'framboise', 'cassis', 'caseille', 'noisette', 'pistache', 'kaki', 'jujube', 'verveine-citronnee', 'houblon'], array_keys($flowerless), 'chaque ligneux sans fleur est lu');

		foreach($flowerless as $slug => $plant) {
			$this->assertTrue($plant['feet'] > 0, $slug.' : la planche est plantée');
			$this->assertEquals([], $plant['flowered'], $slug.' : aucune fleur du 16 février au 17 mai');
		}

		$this->assertEquals([], $result['borrowed'] ?? NULL, 'un nashi, qui se montre par le poirier, fleurit chaque jour comme lui');

	}

	public function testEachWoodyPlantLeafsAtItsDate(): void {

		$flowerless = $this->run()['flowerless'] ?? [];
		$march = ['2026-03-17', '2026-04-04'];

		$this->assertEquals([
			'coing' => $march,
			'sureau' => $march,
			'kiwi' => ['2026-04-02', '2026-04-20'],
			'noix' => ['2026-04-21', '2026-05-09'],
			'figue' => ['2026-04-16', '2026-05-04'],
			'vigne' => ['2026-04-16', '2026-05-04'],
			'framboise' => $march,
			'cassis' => $march,
			'caseille' => $march,
			'noisette' => ['2026-04-02', '2026-04-20'],
			'pistache' => ['2026-04-16', '2026-05-04'],
			'kaki' => ['2026-04-16', '2026-05-04'],
			'jujube' => ['2026-05-07', NULL],
			'verveine-citronnee' => ['2026-04-16', '2026-05-04'],
			'houblon' => ['2026-04-16', '2026-05-04']
		], array_map(fn($plant) => [$plant['leaf'], $plant['whole']], $flowerless), 'la première feuille de chaque ligneux sans fleur, puis le jour où tous ses pieds sont en feuilles : '.json_encode($flowerless));

	}

	public function testWalnutOrchardIsBareInAprilAndLeafyInMay(): void {

		$walnut = $this->run()['walnut'] ?? [];
		$feet = $walnut['feet'] ?? 0;

		$this->assertTrue($feet >= 8, 'les planches portent assez de noyers pour que chacun des huit retards y soit : '.$feet);
		$this->assertEquals(['noix+nu' => $feet], $walnut['april'] ?? NULL, 'le 13 avril, chaque noyer est en bois nu');
		$this->assertEquals(['noix' => $feet], $walnut['may'] ?? NULL, 'le 15 mai, chaque noyer est en feuilles');

	}

	public function testFruitsWaitForTheEndOfTheFlower(): void {

		$fruited = $this->run()['fruited'] ?? [];

		foreach(['cerise' => ['2026-04-16', '2026-04-20'], 'poire' => ['2026-04-16', '2026-04-20'], 'pomme' => ['2026-04-30', '2026-05-04']] as $slug => [$some, $full]) {
			$this->assertEquals(['bald' => 0, 'some' => $some, 'full' => $full], $fruited[$slug] ?? NULL, $slug.' : chaque pied porte ses fruits quand sa fleur est passée, le premier le '.$some.' et le dernier le '.$full);
		}

	}

	public function testLargeOrchardIsWholeInFlower(): void {

		$this->assertEquals([80, 80, 0], $this->run()['large'] ?? NULL, 'le 10 avril, quatre-vingts poiriers sur huit planches sont tous en fleur, chaque feuillage sur son bois');

	}

	public function testFlowerAddsNoTriangle(): void {

		foreach($this->run()['flowers'] ?? ['aucune' => []] as $slug => $flower) {
			$this->assertEquals(0, $flower['most'] ?? NULL, $slug.' : aucun jour du printemps ne dessine plus de triangles que l\'été');
			$this->assertEquals(3, $flower['draws'] ?? NULL, $slug.' : les pieds entiers, puis le bois et le feuillage des autres');
		}

	}

	public function testLeafShaderPaintsTheFlower(): void {

		$shader = $this->run()['shader'] ?? [];

		$this->assertTrue(($shader['read'] ?? 0) > 0 and $shader['gap'] < .001, 'à chaque floraison, le nuanceur donne à chaque sommet la couleur que ce fichier lit : '.($shader['gap'] ?? ''));

		foreach($shader['widths'] ?? [[], []] as $at => $widths) {
			$this->assertTrue(in_array('instanceLeaf', array_column($widths, 0)), 'le nuanceur '.$at.' lit la taille du feuillage');
			$this->assertEquals([], array_values(array_filter($widths, fn($width) => $width[1] !== $width[2])), 'le nuanceur '.$at.' déclare chaque attribut à la largeur de son tampon');
		}

	}

	public function testLeafShaderShrinksToTheAnchor(): void {

		$this->assertEquals([0, 0], $this->run()['shader']['shrunk'] ?? NULL, 'à chaque taille du feuillage, l\'image et son ombre ramènent chaque sommet vers son attache, comme ce fichier le lit');

	}

	public function testRuinsKeepTheFlower(): void {

		$ruins = $this->run()['together']['ruins'] ?? [];

		$this->assertTrue(($ruins['flower'][0] ?? 0) > 0, 'une planche de cerisiers en ruines recopie des feuillages');
		$this->assertEquals(['#f8dfe8', '#fdf7fb'], $ruins['flower'][1] ?? NULL, 'le 8 avril, ils gardent les tons de la fleur');
		$this->assertEquals(['#2f6e2c', '#539b36'], $ruins['autumn'][1] ?? NULL, 'le 26 octobre, ceux de la feuille, que le roux teinte ensuite');

	}

	public function testFruitsWaitForTheLeavesInSpring(): void {

		$spring = $this->run()['spring'] ?? [];

		$this->assertEquals(0, $spring['bald'] ?? NULL, 'du 1er janvier au 21 avril, aucun fruit n\'est posé sur un kiwi qui n\'a pas toutes ses feuilles');
		$this->assertTrue(($spring['full'] ?? 0) > 0, 'le 21 avril, les kiwis portent leurs jeunes fruits');
		$this->assertTrue(($spring['some'] ?? 0) > 0 and $spring['some'] < ($spring['full'] ?? 0), 'le 16 avril, une partie des kiwis seulement en porte : '.($spring['some'] ?? 0));

	}

	public function testGrapesStayGreenThenTurnTogether(): void {

		$grapes = $this->run()['ripening']['vigne'] ?? [];

		// La série part le 29 décembre et se récolte la semaine 30, dont le lundi est le 20 juillet, au jour 203. Le raisin se noue au jour
		// 122, vire à partir de la taille 13 sur 16, au jour 180, et finit à 15 sur 16, au jour 193
		$this->assertEquals([
			['2026-04-30', ['#a9cb5f']],
			['2026-06-27', ['#a7c95e']],
			['2026-07-04', ['#778c4d']],
			['2026-07-10', ['#2a1a3a']]
		], $grapes['steps'] ?? NULL, 'le raisin est vert tant qu\'il grossit, vire d\'un seul tenant et a toute sa couleur dix jours avant sa récolte : '.json_encode($grapes['steps'] ?? NULL));
		$this->assertEquals([TRUE, TRUE], [$grapes['fruits']['2026-06-15'] > 0, $grapes['fruits']['2026-07-20'] > 0], 'le 15 juin comme le 20 juillet, les pieds portent des grappes');

	}

	public function testEveryTurningFruitIsGreenThenRipe(): void {

		$turning = $this->run()['turning'] ?? [];

		$this->assertEquals(['vigne', 'cassis', 'framboise', 'mure', 'groseille', 'myrtille', 'figue', 'noix', 'sureau', 'pomme', 'cerise', 'mirabelle', 'abricot', 'coing', 'peche', 'prune', 'melon', 'melon-galia', 'melon-jaune', 'courge-spaghetti', 'courge-spaghetti-orange', 'physalis', 'caseille', 'noisette', 'amelanchier', 'aubepine', ...array_diff(self::SOUTH, ['grenade'])], array_keys($turning), 'chaque espèce est jouée');

		foreach($turning as $slug => $fruit) {

			$this->assertEquals(1, count($fruit['young']), $slug.' : le 15 juin, tous ses fruits ont la même couleur : '.implode(', ', $fruit['young']));

			[$red, $green, $blue] = sscanf($fruit['young'][0] ?? '#ffffff', '#%2x%2x%2x');
			$this->assertTrue($green > $red and $green > $blue, $slug.' : cette couleur est un vert : '.($fruit['young'][0] ?? ''));

			$this->assertTrue($fruit['bare'] !== [] and $fruit['young'] !== $fruit['bare'], $slug.' : ses fruits mûrs ne sont pas ainsi : '.implode(', ', $fruit['bare']));
			$this->assertEquals([$fruit['bare'], $fruit['bare']], [$fruit['eve'], $fruit['harvest']], $slug.' : la veille et le premier jour de sa récolte, ses fruits ont la couleur mûre');

		}

	}

	public function testARaspberryTurnsToEachOfItsReds(): void {

		// Mêmes jours que le raisin. Les teintes du milieu sont à 2 % puis à 57 % du chemin, en couleurs linéaires, du vert à chaque rouge
		$this->assertEquals([
			['2026-04-30', ['#b4c77c']],
			['2026-06-27', ['#b4c57b', '#b5c57c']],
			['2026-07-04', ['#c08a5f', '#ce987b']],
			['2026-07-10', ['#c8213e', '#e0607a']]
		], $this->run()['ripening']['framboise']['steps'] ?? NULL, 'les framboises, vertes tant qu\'elles grossissent, virent chacune vers son rouge : '.json_encode($this->run()['ripening']['framboise']['steps'] ?? NULL));

	}

	public function testAssociatedCropsRipenEachAtItsHarvest(): void {

		$associated = $this->run()['associated'] ?? [];

		$this->assertEquals([['#c8213e', '#e0607a'], ['#a9cb5f']], [$associated['june']['framboise'] ?? NULL, $associated['june']['vigne'] ?? NULL], 'le 10 juin, à cinq jours de sa récolte, la framboise est mûre, et le raisin de la même série, récolté en septembre, est vert');
		$this->assertEquals([['#a9cb5f'], ['#141a3a']], [$associated['august']['vigne'] ?? NULL, $associated['august']['cassis'] ?? NULL], 'le 12 aout, le raisin est encore vert, et le cassis de la même série, sans récolte prévue ni saisie, a sa couleur mûre');

	}

	public function testRipenessFollowsTheHarvest(): void {

		$ripening = $this->run()['ripening'] ?? [];

		$this->assertEquals(['2026-07-10', '2026-09-02', '2026-06-22'], [array_last($ripening['vigne']['steps'] ?? [])[0] ?? NULL, array_last($ripening['later']['steps'] ?? [])[0] ?? NULL, array_last($ripening['entered']['steps'] ?? [])[0] ?? NULL], 'une vigne prévue six semaines plus tard murit plus tard, une vigne récoltée dès le 1er juillet murit plus tôt');

		$this->assertEquals([['#2a1a3a']], array_column($ripening['without']['steps'] ?? [], 1), 'sans récolte prévue ni saisie, le raisin garde sa couleur mûre');

	}

	public function testFruitsPickedGreenKeepTheirColour(): void {

		$kept = $this->run()['kept'] ?? [];

		$this->assertEquals(['tomate', 'poivron', 'piment', 'poire', 'kiwi', 'fraise', 'courge', 'aubergine', 'melon-charentais', 'melon-vert', 'tomate-cerise', 'tomate-coeur', 'tomate-allongee-noire', 'poivron-chocolat', 'poivron-cornu-jaune', 'haricot-beurre', 'haricot-violet'], array_keys($kept), 'chaque espèce est jouée');

		foreach($kept as $slug => $fruit) {
			$this->assertTrue($fruit['young'] !== [], $slug.' : le 15 juin, les pieds portent des fruits');
			$this->assertEquals([$fruit['bare'], $fruit['bare']], [$fruit['young'], $fruit['harvest']], $slug.' : ses fruits ont la même couleur en grossissant et à la récolte');
		}

	}

	public function testFruitsLeaveWithTheLeavesWithoutHarvest(): void {

		$harvests = $this->run()['harvests'] ?? [];
		$none = $harvests['none'] ?? [];

		$this->assertEquals(['2026-10-01', '2026-11-06', 37], $none['fruited'] ?? NULL, 'sans récolte, des pommiers portent des fruits jusqu\'au 6 novembre, où le dernier a encore la moitié de ses feuilles');
		$this->assertTrue(($none['fruits']['2026-11-03'] ?? 0) > 0 and $none['fruits']['2026-11-03'] < ($none['fruits']['2026-10-30'] ?? 0), 'le 3 novembre, une partie des pommiers a perdu ses fruits');
		$this->assertEquals('2026-11-24', $none['bare'] ?? NULL, 'sans récolte, les pommiers sont nus du 24 novembre au 3 janvier');

		// Un verger planté dans l\'année, que sa première récolte attend l\'année d\'après
		$next = $harvests['nextYear'] ?? [];

		$this->assertEquals('2026-11-06', $next['fruited'][1] ?? NULL, 'une première récolte de l\'année suivante ne garde pas de fruits après le 6 novembre');
		$this->assertEquals($none['leaves'] ?? NULL, $next['leaves'] ?? [], 'ni de feuilles : chaque jour, le pommier a celles d\'un pommier sans récolte');

	}

	public function testHarvestKeepsFruitsAndHalfTheLeaves(): void {

		$harvests = $this->run()['harvests'] ?? [];

		foreach([
			'november' => ['une pomme récoltée jusqu\'au 29 novembre', '2026-11-29', 60, '2026-12-09'],
			'kiwi' => ['un kiwi récolté jusqu\'au 29 novembre', '2026-11-29', 60, '2026-12-09'],
			'late' => ['une pomme récoltée du 16 novembre au 13 décembre', '2026-12-13', 74, '2026-12-23'],
			'newYear' => ['une pomme récoltée jusqu\'au 3 janvier, que la scène arrête au 21 décembre', '2026-12-21', 82, '2026-12-31']
		] as $case => [$name, $last, $days, $bare]) {

			$harvest = $harvests[$case] ?? [];

			$this->assertEquals(['2026-10-01', $last, $days], $harvest['fruited'] ?? NULL, $name.' porte des fruits chaque jour jusqu\'au '.$last);
			$this->assertEquals([.707, .707], $harvest['leaves'][$last] ?? NULL, $name.' garde la moitié de ses feuilles, en surface, jusqu\'au '.$last);
			$this->assertEquals([.7, .7], $harvest['rust'] ?? NULL, $name.' les garde rousses');
			$this->assertEquals($bare, $harvest['bare'] ?? NULL, $name.' est nu à partir du '.$bare.' et jusqu\'au 3 janvier');

		}

		$this->assertEquals('2026-10-25', $harvests['october']['fruited'][1] ?? NULL, 'une récolte finie le 25 octobre emporte ses fruits ce jour-là');
		$this->assertEquals($harvests['none']['leaves'] ?? NULL, $harvests['october']['leaves'] ?? [], 'et le pommier a chaque jour les feuilles d\'un pommier sans récolte');

		$this->assertEquals(['2026-11-19', '2026-12-06'], [$harvests['entered']['fruited'][1] ?? NULL, $harvests['entered']['bare'] ?? NULL], 'une récolte saisie le 20 novembre, après la période prévue, garde les fruits jusqu\'à la veille et ses feuilles la semaine qui la suit');

	}

	public function testNoFruitHangsOnBareWood(): void {

		$harvests = $this->run()['harvests'] ?? [];

		$this->assertEquals(['none', 'nextYear', 'november', 'kiwi', 'late', 'newYear', 'october', 'entered'], array_keys($harvests), 'chaque calendrier de récolte est joué');

		foreach($harvests as $case => $harvest) {
			$this->assertEquals(0, $harvest['opening'], $case.' : les 29, 30 et 31 décembre où l\'année commence, chaque pied est nu');
			$this->assertEquals(95, count($harvest['leaves']), $case.' : chaque jour du 1er octobre au 3 janvier est lu');
			$this->assertEquals(0, $harvest['bald'], $case.' : aucun fruit n\'est posé sur un pied qui a moins de la moitié de ses feuilles');
			$this->assertTrue($harvest['jump'] > 0 and $harvest['jump'] <= .125, $case.' : d\'un jour au suivant, un pied perd au plus un huitième de son feuillage : '.$harvest['jump']);
		}

	}

	public function testFruitsHoldToTheKeptLeaves(): void {

		$loose = $this->run()['loose'] ?? [];

		$this->assertEquals(['pomme', 'poire', 'cerise', 'myrtille', 'amande', 'jujube', 'pistache'], array_keys($loose), 'chaque espèce est jouée');

		foreach($loose as $slug => [$free, $all]) {
			$this->assertTrue($all > 0 and $free < $all / 20, $slug.' : le 23 novembre, en pleine récolte, moins d\'un fruit sur vingt ne touche ni feuille ni bois : '.$free.' sur '.$all);
		}

	}

	public function testFruitPulledOntoItsBedFollowsTheLeafThatHoldsIt(): void {

		$floating = $this->run()['floating'] ?? [];

		$this->assertEquals(['mure', 'mure jeune', 'myrtille', 'cassis'], array_keys($floating), 'chaque cas est joué');

		foreach($floating as $case => ['fruits' => $fruits, 'whole' => $whole, 'shrunk' => $shrunk]) {
			$this->assertTrue($fruits > 100, $case.' : les dix séries portent leurs fruits : '.$fruits);
			$this->assertEquals([0, 0], [$whole, $shrunk], $case.' : aucun fruit n\'est en l\'air, sur un feuillage entier ni quand il a rétréci');
		}

	}

	public function testFruitsFollowTheFallDayByDay(): void {

		$fall = $this->run()['fall'] ?? [];

		$this->assertEquals([34, 1], [$fall['days'] ?? NULL, count($fall['counts'] ?? [])], 'chaque jour du 21 octobre au 23 novembre est lu, et les pommiers y portent toujours autant de fruits');
		$this->assertTrue($fall['counts'][0] > 0 and $fall['step'] > 0, 'ces pommiers portent des fruits, et ils bougent avec les feuilles');
		$this->assertTrue($fall['step'] < .12, 'd\'un jour au suivant, aucun fruit ne saute : '.$fall['step'].' m au plus');
		$this->assertTrue($fall['lag'] < .02, 'chaque jour, un fruit est à moins de deux centimètres de sa place dans une scène montée le jour même : '.$fall['lag'].' m au plus');

	}

	public function testFruitsOfAShortRowHoldToTheirPlant(): void {

		$short = $this->run()['short'] ?? [];

		$this->assertEquals(self::LOOSE, array_keys($short), 'chaque espèce dont les feuilles sont détachées est jouée');

		foreach($short as $slug => ['fruits' => $fruits, 'whole' => $whole, 'shrunk' => $shrunk]) {
			$this->assertTrue($fruits > 50, $slug.' : dix séries d\'un mètre portent leurs fruits : '.$fruits);
			$this->assertEquals([0, 0], [$whole, $shrunk], $slug.' : le 23 novembre, en pleine récolte, aucun fruit n\'est en l\'air, sur un feuillage entier ni quand il a rétréci');
		}

	}

	public function testFruitsFollowTheLooseLeavesDayByDay(): void {

		$fall = $this->run()['shed'] ?? [];

		$this->assertEquals([34, 1], [$fall['days'] ?? NULL, count($fall['counts'] ?? [])], 'chaque jour du 21 octobre au 23 novembre est lu, et une série d\'un mètre de chaque espèce à feuilles détachées y porte toujours autant de fruits');
		$this->assertTrue($fall['counts'][0] > 0 and $fall['step'] > 0, 'elles portent des fruits, et ils bougent avec les feuilles');
		$this->assertTrue($fall['step'] < .05, 'd\'un jour au suivant, aucun fruit ne saute : '.$fall['step'].' m au plus');
		$this->assertTrue($fall['lag'] < .02, 'chaque jour, un fruit est à moins de deux centimètres de sa place dans une scène montée le jour même : '.$fall['lag'].' m au plus');

	}

	public function testFruitsOnTheWoodStayInPlace(): void {

		[$moved, $all] = $this->run()['still'] ?? [NULL, 0];

		$this->assertTrue($all > 0, 'une planche de vigne récoltée de septembre à novembre porte ses grappes');
		$this->assertEquals(0, $moved, 'du 12 octobre au 23 novembre, où elle a perdu la moitié de ses feuilles, aucune de ses '.$all.' grappes, tenues par le bois, ne bouge');

	}

	public function testEachTuftShrinksInOnePiece(): void {

		$tufts = $this->run()['tufts'] ?? [];

		$this->assertEquals(['citron', 'clementine', 'kumquat', 'mandarine', 'orange', 'pomelo', 'eucalyptus', 'laurier'], $tufts['evergreen'] ?? NULL, 'des ligneux du catalogue, seuls les agrumes, l\'eucalyptus et le laurier gardent leurs feuilles : tous les autres sont lus');

		foreach($tufts['read'] ?? [] as $slug => $crown) {
			$this->assertTrue($crown['autumn'] > 20 and $crown['spring'] > 3, $slug.' : les jours où le feuillage tombe et ceux où il pousse sont lus : '.$crown['autumn'].' et '.$crown['spring']);
			$this->assertEquals([0, NULL], [$crown['open'], $crown['opened']], $slug.' : aucun des '.$crown['edges'].' bords communs à deux triangles du feuillage ne s\'ouvre quand il rétrécit ('.$crown['open'].' le '.$crown['opened'].')');
		}

	}

	public function testTuftsShrinkToTheWood(): void {

		$crowns = $this->run()['tufts']['read'] ?? [];

		$this->assertEquals(29, count($crowns), 'les ligneux du catalogue qui perdent leurs feuilles');
		$this->assertEquals(self::LOOSE, array_keys(array_filter($crowns, fn($crown) => $crown['bridges'] === 0)), 'ceux dont chaque feuille est détachée et d\'un seul vert en sont');

		foreach($crowns as $slug => $crown) {
			$this->assertTrue($crown['tufts'] > 5, $slug.' : le houppier rétrécit en plusieurs touffes, pas vers un seul point : '.$crown['tufts']);
			$this->assertTrue($crown['wood'] < .02, $slug.' : la dernière feuille de chaque touffe est à moins de deux centimètres du bois : '.$crown['wood'].' m');
			$this->assertTrue($crown['detour'] < .1, $slug.' : aucune touffe ne va à plus de dix centimètres au-delà du bois le plus proche d\'elle : '.$crown['detour'].' m');
			$this->assertEquals(0, $crown['outside'], $slug.' : aucune touffe ne finit sous terre ni hors du pied');
		}

	}

	public function testFlowerOpensGreenByGreen(): void {

		$flowered = array_filter($this->run()['tufts']['read'] ?? [], fn($crown) => $crown['ranked'] !== NULL);

		$this->assertEquals(['abricot', 'amande', 'amelanchier', 'aubepine', 'grenade', 'cerise', 'mirabelle', 'peche', 'poire', 'pomme', 'prune'], array_keys($flowered), 'chaque espèce qui fleurit est lue');
		$this->assertEquals(0, $flowered['grenade']['ranked'], 'les bourgeons du grenadier rougissent seuls : aucun bord entre deux verts de son houppier ne fleurit');
		unset($flowered['grenade']);

		foreach($flowered as $slug => $crown) {
			$this->assertEquals($crown['bridges'], $crown['ranked'], $slug.' : de part et d\'autre d\'un bord entre deux verts d\'une même coque, la fleur ne s\'ouvre pas au même moment');
		}

	}

	public function testLeapYearFollowsTheDecor(): void {

		$this->assertEquals([
			'rust' => '2028-10-05',
			'fall' => '2028-10-22',
			'decorFall' => '2028-10-22'
		], $this->run()['leap'] ?? NULL, 'une année bissextile, les pommiers et les arbres du décor perdent leurs premières feuilles le même jour');

	}

	public function testNoJumpFromWeek38To17(): void {

		$result = $this->run()['orchard'] ?? [];

		$this->assertEquals(226, $result['walked'] ?? NULL, 'chaque jour du 14 septembre au 3 janvier et du 29 décembre au 21 avril est lu');
		$this->assertEquals([], $result['apart'] ?? NULL, 'le curseur arrêté et la lecture montrent les mêmes pieds chaque jour');
		$this->assertEquals([TRUE, TRUE, TRUE], $result['paths'] ?? NULL, 'le 9 novembre est le même après l\'hiver, après l\'été et après une lecture');

		$jump = $result['jump'] ?? ['leaf' => 1, 'rust' => 1];

		$this->assertTrue($jump['leaf'] > 0 and $jump['leaf'] <= .125, 'd\'un jour au suivant, un pied gagne ou perd au plus un huitième de son feuillage : '.$jump['leaf']);
		$this->assertTrue($jump['rust'] > 0 and $jump['rust'] <= .088, 'd\'un jour au suivant, un pied roussit d\'un cran au plus : '.$jump['rust']);

	}

	public function testOrchardAddsNoTriangle(): void {

		$cost = $this->run()['orchard']['cost'] ?? [];

		$this->assertTrue(($cost['summer'] ?? 0) > 0, 'le plan porte des triangles en été');
		$this->assertEquals($cost['summer'] ?? NULL, $cost['most'] ?? NULL, 'aucun jour de la semaine 38 à la 17 ne dessine plus de triangles que l\'été');
		$this->assertTrue(($cost['winter'] ?? 0) < ($cost['summer'] ?? 0), 'l\'hiver en dessine moins');
		$this->assertEquals(3, $cost['draws'] ?? NULL, 'une espèce se dessine en trois fois au plus, ses pieds entiers, puis le bois et le feuillage des autres');

	}

	private ?array $result = NULL;

	const array SOUTH = ['amande', 'citron', 'clementine', 'grenade', 'jujube', 'kaki', 'kumquat', 'mandarine', 'orange', 'pistache', 'pomelo'];

	// Les espèces qui ont quitté le modèle d'une voisine, et cette voisine
	const array NEIGHBOURS = ['scorsonere' => 'salsifis', 'amande' => 'peche', 'jujube' => 'cerise', 'pistache' => 'noix'];

	// Les espèces dont le feuillage est fait de feuilles et de dômes d'un seul vert
	const array LOOSE = ['caseille', 'cassis', 'figue', 'framboise', 'groseille', 'mure', 'myrtille', 'vigne'];

	private function run(): array {

		if($this->result !== NULL) {
			return $this->result;
		}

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
				for(const name of ["geometry", "species", "stage", "crop", "fruit", "figure", "building"]) {
					modules[name] = await import("file://" + js + name + ".js");
				}

				const read = file => readFileSync(directory + "/" + file);
				const json = file => JSON.parse(read(file).toString("utf8"));

				// Ce que la page tient hors du champ (rendu, contrôles, document, observateurs) répond à tout sans rien faire
				const any = () => new Proxy(function() {}, {
					get: (target, key) => (key === Symbol.toPrimitive) ? () => 0 : (key === Symbol.iterator) ? function* () {} : (key === "then") ? undefined : (key in target) ? target[key] : (target[key] = any()),
					set: (target, key, value) => { target[key] = value; return true; },
					apply: () => any(),
					construct: () => any()
				});

				const files = ["base/scene/static/js/loader.js", "base/scene/static/js/plan.js", "base/scene/static/js/crew.js", "crop/series/static/js/seriesSheet.js", "production/map/static/js/scene.js", "production/map/static/js/sceneBreak.js", "production/map/static/js/sceneLayer.js", "production/map/static/js/sceneMore.js", "production/map/static/js/sceneRecord.js", "production/map/static/js/sceneDecor.js", "production/map/static/js/sceneDecorDefault.js", "production/map/static/js/sceneFauna.js", "production/map/static/js/sceneHedgehog.js", "production/map/static/js/sceneLimits.js"];
				const source = files.map(file => read(file).toString("utf8")).join("\n");
				const media = () => ({ matches: false, addEventListener: () => {} });
				const context = vm.createContext({ window: { devicePixelRatio: 1, addEventListener: () => {}, removeEventListener: () => {}, matchMedia: media }, document: any(), console, clearTimeout, setTimeout, requestAnimationFrame: () => 0, cancelAnimationFrame: () => {}, matchMedia: media, getComputedStyle: () => ({ getPropertyValue: () => "#ffffff" }), ResizeObserver: any(), IntersectionObserver: any(), localStorage: { getItem: () => null, setItem: () => {} }, SceneScroll: any(), SceneSwap: any(), SceneSpeed: any(), SceneDropdown: any(), Intl, location: { search: "" }, URLSearchParams, structuredClone, performance });
				const { MapScene, MapSceneCrops, MapSceneField, SceneLoader, ScenePlanGeometry: G } = vm.runInContext(source + "\n;({ MapScene, MapSceneCrops, MapSceneField, SceneLoader, ScenePlanGeometry })", context);

				const bin = read("base/scene/static/model/models.bin");
				const baked = { index: json("base/scene/static/model/models.json"), buffer: bin.buffer.slice(bin.byteOffset, bin.byteOffset + bin.byteLength) };
				const catalog = { species: json("base/scene/model/species.json"), alias: json("base/scene/model/alias.json") };
				const CSS2DObject = class extends THREE.Object3D { constructor(element) { super(); this.element = element; this.center = new THREE.Vector2(); } };
				const socle = SceneLoader.create({ three: { THREE: { ...THREE, WebGLRenderer: any() }, addons: { mergeGeometries: utils.mergeGeometries, mergeVertices: utils.mergeVertices, toCreasedNormals: utils.toCreasedNormals, CSS2DObject, CSS2DRenderer: any(), MapControls: any() }, sceneBuildModel }, modules, baked, catalog }, ["species.get", "species.woody", "crop.models", "crop.flowered", "crop.layout", "crop.scatter", "crop.material", "crop.pool", "crop.tint", "crop.ridge", "crop.ridgeGeometry", "crop.placeRidges", "fruit.registry", "fruit.shapes", "fruit.material", "fruit.place", "fruit.harvestedWhole", "fruit.underground", "stage.timeline", "stage.at", "stage.monday", "stage.week", "figure.prop", "figure.assemble", "figure.hold", "figure.pose", "figure.face"]);

				// Un texte de la page qui se lit comme une chaine à toute profondeur
				const text = new Proxy(new String("{week}"), { get: (target, key) => (key in target) ? ((typeof target[key] === "function") ? target[key].bind(target) : target[key]) : text });

				// Une zone de 200 m sur 250, six jardins de 231 m² déclarés sans tracé, de cinq planches de 30 m chacun, et un septième
				// sans planche, que le rectangle de sa zone ferait couvrir celles des six autres. Le huitième, sans planche lui aussi, est
				// tracé sur presque toute la zone. Le septième porte un jardin entier (`plotFill`), planté de la même tomate
				const plan = mode => {
					const [lng0, lat0] = [-1.42, 47.245];
					const kx = 111320 * Math.cos(lat0 * Math.PI / 180);
					const ky = 110540;
					const at = (x, n) => [lng0 + x / kx, lat0 + n / ky];
					const gardens = Array.from({ length: 6 }, (_, index) => index + 1);
					const plots = [...gardens, 7, 8];
					const traces = { 8: [at(-90, -115), at(90, -115), at(90, 115), at(-90, 115), at(-90, -115)] };
					const beds = gardens.flatMap(plot => Array.from({ length: 5 }, (_, index) => ({ id: plot * 10 + index, name: String(index + 1), plot, zoneFill: false, plotFill: false, length: 30, width: 80, alleyWidth: 40 })));
					return {
						version: 2, structure: 1, name: "La ferme", season: 2026, center: [lng0, lat0],
						zones: [{ id: 1, name: "La serre", area: 50000, coordinates: [at(-100, -125), at(100, -125), at(100, 125), at(-100, 125), at(-100, -125)] }],
						plots: plots.map(id => ({ id, name: "Abri " + id, zone: 1, zoneFill: false, mode, decorGreenhouse: "straight", length: null, width: null, area: 231, coordinates: traces[id] ?? null })),
						beds: [...beds, { id: 70, name: "1", plot: 7, zoneFill: false, plotFill: true, length: null, width: null, alleyWidth: null }], bedsDrawn: [], layers: [], decor: [], buildings: [], objects: [], decorAdopted: true, decorReach: null,
						terrain: { grass: "tender", soil: "loam", meadow: "mixed" },
						places: [{ id: 1, bed: 10, series: 1, length: 30, area: 24 }, { id: 2, bed: 70, series: 1, length: null, area: 200 }],
						series: [{ id: 1, name: "Tomate", season: 2026, area: 24, cycle: "annual", status: "open", start: "2026-04-13", stop: "2026-09-27", cultivations: [{ id: 1, fqn: "tomate", plant: "Tomate", color: "#e42e13", varieties: [], startAction: "planting", harvested: null, unit: "kg", weights: [], harvestWeeks: [], harvestWeeksExpected: ["2026-W30"], harvestDone: false }] }],
						actions: [],
						columns: { tasks: ["id", "series", "cultivation", "action", "plannedWeek", "doneWeek", "doneDate", "done", "harvest", "harvestUnit"], harvests: ["date", "series", "cultivation", "quantity", "unit"], crew: ["date", "members"] },
						tasks: [], harvests: [], crew: [], team: [], relief: null
					};
				};

				const filter = texture => (texture.magFilter === THREE.LinearFilter && texture.minFilter === THREE.LinearFilter) ? "linear" : (texture.magFilter === THREE.NearestFilter && texture.minFilter === THREE.NearestFilter) ? "nearest" : "autre";

				const container = any();
				container.dataset = { public: "true" };

				const scene = new MapScene(container);
				scene.texts = text;
				scene.draw(socle, plan("open-field"), any(), null);

				const crops = scene.crops;
				const ramps = [crops.material, crops.leafMaterial, crops.fruitMaterial].map(material => material.gradientMap);

				// Un champ seul, monté comme une scène qui ne lui donne qu\'une rampe
				const own = new THREE.DataTexture(new Uint8Array([150, 192, 228, 255]), 4, 1, THREE.RedFormat);
				const mount = (plan, gradientMap) => new MapSceneField({
					socle, plan, geometry: scene.geometry, parent: new THREE.Group(), gradientMap, wind: { value: 0 },
					soil: scene.materials.soil, soilGreenhouse: scene.materials.soilGreenhouse,
					shelter: () => ({ film: any(), meshes: [], pieces: [], rectangle: null }), arches: any(),
					spacing: 1, diameterLabel: null, changed: () => {}, crew: false
				});
				const field = mount(plan("open-field"), own);

				const round = value => Math.round(value * 1000) / 1000;
				const triangles = geometry => (geometry.index?.count ?? geometry.attributes.position.count) / 3;
				const days = (from, count) => Array.from({ length: count }, (_, index) => MapScene.addDays(from, index));

				// Un plan de planches de ligneux, `{ slug, bed, start, stop, weeks }` chacune, en place toute la saison si rien n\'est dit.
				// `weeks` est leur récolte prévue, `beside` les cultures associées à la leur, et `harvests` les jours où la première a été récoltée
				const grow = (rows, { season = 2026, harvests = [] } = {}) => {

					const slugs = rows.map(({ slug }) => slug);
					const planted = plan("open-field");
					planted.season = season;
					planted.places = rows.map(({ bed = 10, length = 30 }, index) => ({ id: index + 1, bed, series: index + 1, length, area: 24 }));
					planted.series = rows.map(({ slug, plant = slug, start = "2025-12-29", stop = "2027-01-03", weeks = [], beside = [] }, index) => ({ ...planted.series[0], id: index + 1, name: slug, season, cycle: "perennial", start, stop, cultivations: [{ slug, plant, weeks }, ...beside].map(({ slug, plant = slug, weeks }, rank) => ({ ...planted.series[0].cultivations[0], id: index + 1 + rank * 100, fqn: slug, plant, plantCycle: "perennial", harvestWeeksExpected: weeks })) }));
					planted.harvests = harvests.map(date => [date, 1, 1, 10, "kg"]);

					const { crops, decor } = mount(planted, ramps[0]);

					// Les formes posées un jour, dans l\'ordre des planches, et chaque pied par sa place : ce qu\'il porte de feuilles et de roux.
					// `strayed` compte les feuillages posés ailleurs que sur le bois d\'un pied, `bald` les fruits qu\'aucun pied défleuri qui a au
					// moins la part `least` de ses feuilles ne porte, à portée de son emprise
					const show = (date, playing = false, least = 1) => {

						crops.render(date, null, null, playing, null);

						const shown = {}, feet = new Map(), drawn = {};
						const standing = [...crops.pools].filter(([, { mesh }]) => mesh.count > 0).sort(([a], [b]) => slugs.indexOf(a.split("+")[0]) - slugs.indexOf(b.split("+")[0]) || b.localeCompare(a));
						let sum = 0, strayed = 0;

						for(const [key, { mesh, leaf, tints }] of standing) {

							const rows = Array.from({ length: mesh.count }, (_, i) => ({
								spot: mesh.instanceMatrix.array.slice(i * 16, i * 16 + 16).join(" "),
								leaf: (leaf === null) ? (key.includes("+") ? 0 : 1) : leaf.getX(i),
								flower: (leaf === null) ? 0 : leaf.getY(i),
								rust: round(tints.array[i * 4 + 3])
							}));

							// Le bois passe avant le feuillage, qui se pose sur lui
							for(const { spot, leaf: left, rust, flower } of rows) {
								strayed += (leaf !== null && feet.has(spot) === false) ? 1 : 0;
								feet.set(spot, { leaf: left, rust, flower, mesh });
							}

							const span = name => [Math.min(...rows.map(row => row[name])), Math.max(...rows.map(row => row[name]))];

							shown[key] = { count: mesh.count, leaf: span("leaf"), rust: span("rust") };
							drawn[key.split("+")[0]] = (drawn[key.split("+")[0]] ?? 0) + 1;
							sum += mesh.count * triangles(mesh.geometry);

						}

						const spots = [...crops.fruitPools.values()].flatMap(({ mesh }) => Array.from({ length: mesh.count }, (_, i) => mesh.instanceMatrix.array.slice(i * 16 + 12, i * 16 + 15)));
						const leafy = [...feet].filter(([, { leaf, flower }]) => leaf >= least && flower === 0).map(([spot]) => spot.split(" ").map(Number)).map(at => ({ x: at[12], z: at[14], reach: .6 * Math.hypot(at[0], at[2]) }));
						const bald = spots.filter(([x, , z]) => leafy.every(foot => Math.hypot(foot.x - x, foot.z - z) > foot.reach)).length;

						return { shown, feet, strayed, bald, fruits: spots.length, triangles: sum, draws: Math.max(...Object.values(drawn)), print: JSON.stringify([[...feet].map(([spot, { leaf, rust, flower }]) => [spot, leaf, rust, flower]), spots.map(spot => [...spot])]) };

					};

					return { crops, decor, slugs, show };

				};

				// Une planche par espèce. Les kiwis, plantés l\'année d\'avant, ont noué leurs fruits dès l\'hiver
				const kiwi = { slug: "kiwi", bed: 11, start: "2025-01-06", weeks: ["2026-W41", "2026-W48"] };

				const orchard = () => {

					const { crops, decor, slugs, show } = grow([...["pomme", "framboise", "mure", "myrtille", "sureau", "eucalyptus"].map((slug, index) => ({ slug, bed: (index + 1) * 10 })), kiwi]);

					const counts = shown => Object.fromEntries(Object.entries(shown).map(([key, { count }]) => [key, count]));
					const apple = date => Object.fromEntries(Object.entries(show(date).shown).filter(([key]) => key.startsWith("pomme")));
					const summer = show("2026-08-15");

					const jump = { leaf: 0, rust: 0 };
					const cost = { summer: summer.triangles, winter: show("2026-01-05").triangles, most: 0, draws: 0 };
					const seen = { rust: null, fall: null, decorFall: null, last: null };
					const apart = [];
					let walked = 0, strayed = 0;

					for(const walk of [days("2026-09-14", 112), days("2025-12-29", 114)]) {

						let before = null;

						for(const date of walk) {

							const stopped = show(date);

							if(show(date, true).print !== stopped.print) {
								apart.push(date);
							}

							for(const [spot, { leaf, rust }] of stopped.feet) {

								const past = before?.get(spot) ?? null;

								if(past !== null) {
									jump.leaf = Math.max(jump.leaf, Math.abs(leaf - past.leaf));
									jump.rust = Math.max(jump.rust, (leaf > 0 && past.leaf > 0) ? Math.abs(rust - past.rust) : 0);
								}

							}

							const leaves = stopped.shown["pomme+feuilles"] ?? null;

							if(date > "2026-09") {

								decor.season(date, [1, 1, 1]);
								seen.rust ??= (leaves !== null && leaves.rust[1] > 0) ? date : null;
								seen.fall ??= (leaves !== null && leaves.leaf[0] < 1) ? date : null;
								seen.decorFall ??= (decor.leaves(0) < 1) ? date : null;
								seen.last = (leaves !== null) ? date : seen.last;

							}

							before = stopped.feet;
							cost.most = Math.max(cost.most, stopped.triangles);
							cost.draws = Math.max(cost.draws, stopped.draws);
							strayed += stopped.strayed;
							walked++;

						}

					}

					// Le même lundi, atteint par trois chemins
					const reached = path => {
						path.forEach(([date, playing]) => show(date, playing));
						return show("2026-11-09").print;
					};
					const direct = show("2026-11-09").print;

					return {
						apple: Object.fromEntries(["2026-09-30", "2026-10-12", "2026-10-21", "2026-11-05", "2026-11-24"].map(date => [date, apple(date)])),
						days: seen, strayed, walked, apart, cost,
						jump: { leaf: round(jump.leaf), rust: round(jump.rust) },
						feet: counts(summer.shown),
						winter: counts(show("2026-01-05").shown),
						wood: Object.fromEntries(slugs.filter(slug => crops.models.get(slug).bare !== null).map(slug => [slug, [...new Set(Array.from(crops.models.get(slug).bare.geometry.attributes.sway.array, round))].sort()])),
						paths: [[["2026-01-05", false]], [["2026-08-15", false]], days("2026-10-01", 39).map(date => [date, true])].map(path => reached(path) === direct)
					};

				};

				// Le printemps des kiwis seuls
				const spring = () => {

					const { show } = grow([kiwi]);
					const read = days("2026-01-01", 111).map(date => ({ date, ...show(date) }));

					return {
						bald: read.reduce((sum, { bald }) => sum + bald, 0),
						some: read.find(({ date }) => date === "2026-04-16").fruits,
						full: read.at(-1).fruits
					};

				};

				// L\'automne d\'une planche selon sa récolte, du 1er octobre au 3 janvier : ses fruits, le premier jour, le dernier et le
				// nombre de jours où elle en porte, ses feuilles, leur roux au dernier de ces jours, et celui d\'où elle reste nue. `opening` est
				// ce qu\'elle a de feuilles les trois derniers jours de décembre, où l\'année montrée commence
				const harvest = (row, harvests = []) => {

					const { show } = grow([row], { harvests });
					const opening = Math.max(...days("2025-12-29", 3).flatMap(date => [...show(date).feet.values()].map(({ leaf }) => leaf)));
					const out = { opening, fruited: [], fruits: {}, leaves: {}, rust: null, bare: null, bald: 0, jump: 0 };
					let before = null;

					for(const date of days("2026-10-01", 95)) {

						const { feet, fruits, bald } = show(date, false, .7);
						const span = name => [Math.min(...[...feet.values()].map(foot => foot[name])), Math.max(...[...feet.values()].map(foot => foot[name]))].map(round);

						out.fruits[date] = fruits;
						out.leaves[date] = span("leaf");
						out.bald += bald;

						if(fruits > 0) {
							out.fruited = [out.fruited[0] ?? date, date, (out.fruited[2] ?? 0) + 1];
							out.rust = span("rust");
						}

						out.bare = (out.leaves[date][1] > 0) ? null : out.bare ?? date;

						for(const [spot, { leaf }] of feet) {
							out.jump = Math.max(out.jump, round(Math.abs(leaf - (before?.get(spot)?.leaf ?? leaf))));
						}

						before = feet;

					}

					return out;

				};

				const apple = { slug: "pomme" }, loosely = '.json_encode(self::LOOSE).';

				// Les triangles d\'un modèle posé par sa matrice. Une feuille rétrécit vers son attache, comme sous le nuanceur du feuillage
				const facesOf = ({ index, attributes: { position, anchor } }, matrix, leaf) => {

					const end = new THREE.Vector3();
					const corner = k => {
						const at = index?.getX(k) ?? k, spot = new THREE.Vector3().fromBufferAttribute(position, at);
						return ((anchor === undefined) ? spot : spot.lerp(end.fromBufferAttribute(anchor, at), 1 - leaf)).applyMatrix4(matrix);
					};

					return Array.from({ length: (index ?? position).count / 3 }, (_, i) => new THREE.Triangle(corner(i * 3), corner(i * 3 + 1), corner(i * 3 + 2)));

				};

				// Chaque forme posée, par sa matrice
				const eachOf = (pools, read) => [...pools.values()].flatMap(pool => Array.from({ length: pool.mesh.count }, (_, i) => {
					const matrix = new THREE.Matrix4();
					pool.mesh.getMatrixAt(i, matrix);
					return read(pool, matrix, i);
				}));

				// Chaque fruit posé, par la sphère qui l\'entoure
				const berriesOf = pools => eachOf(pools, ({ mesh: { geometry } }, matrix) => {
					geometry.computeBoundingSphere();
					return geometry.boundingSphere.clone().applyMatrix4(matrix);
				});

				// Ce qui sépare le centre d\'un fruit du triangle le plus proche
				const apartFrom = (faces, { center }) => {
					const near = new THREE.Vector3();
					return Math.min(...faces.map(face => face.closestPointToPoint(center, near).distanceTo(center)));
				};

				// Les fruits d\'une planche en pleine récolte qui ne touchent ni feuille ni bois, et tous ceux qu\'elle porte. Elle les a
				// d\'abord portés sur un feuillage entier, au même nombre et à la même taille
				const loose = slug => {

					const { crops, show } = grow([{ slug, weeks: ["2026-W38", "2026-W48"] }]);
					show("2026-10-12");
					show("2026-11-23");

					const faces = eachOf(crops.pools, ({ mesh, leaf }, matrix, i) => facesOf(mesh.geometry, matrix, leaf?.getX(i) ?? 1)).flat(), berries = berriesOf(crops.fruitPools);

					return [berries.filter(berry => apartFrom(faces, berry) > berry.radius).length, berries.length];

				};

				// Les fruits en l\'air de dix séries de `length` mètres, sur des planches larges de 80 centimètres, en pleine récolte le 23 novembre,
				// sur un feuillage entier puis à la taille du jour. Un fruit qui en touche un autre que le pied tient n\'est pas en l\'air : les mures
				// pendent par grappes de trois. `posed` rend le pied à lire d\'après celui que la scène pose
				const floating = (slug, length, posed) => {

					const { crops, show } = grow([10, 11, 12, 13, 14, 20, 21, 22, 23, 24].map(bed => ({ slug, bed, length, weeks: ["2026-W38", "2026-W48"] })));
					const place = crops.fruit.place;
					let plants = [];

					crops.fruit = { ...crops.fruit, place: (...args) => { plants = args[3]; return place(...args); } };
					show("2026-11-23");

					const { bare, leaves } = crops.models.get(slug), out = { fruits: 0, whole: 0, shrunk: 0 };

					for(const plant of plants.map(posed)) {

						const { x, y, z, rot, d, h } = plant;
						const matrix = new THREE.Matrix4().compose(new THREE.Vector3(x, y, z), new THREE.Quaternion().setFromAxisAngle(new THREE.Vector3(0, 1, 0), rot), new THREE.Vector3(d, h, d));

						for(const [name, leaf] of [["whole", 1], ["shrunk", plant.leaf]]) {

							const pools = new Map();
							place(new THREE.Group(), crops.fruitMaterial, crops.fruitShapes, [{ ...plant, leaf }], pools, MapSceneCrops.random, { grow: MapSceneCrops.FRUIT_GROW, models: crops.models });

							const faces = [bare, leaves].flatMap(({ geometry }) => facesOf(geometry, matrix, leaf)), berries = berriesOf(pools);
							const held = berries.filter(berry => apartFrom(faces, berry) <= berry.radius);

							for(let count = 0; count < held.length;) {
								count = held.length;
								held.push(...berries.filter(berry => held.includes(berry) === false && held.some(other => other.intersectsSphere(berry))));
							}

							out[name] += berries.length - held.length;
							out.fruits += (leaf === 1) ? berries.length : 0;

						}

					}

					return out;

				};

				// Une série d\'un mètre ramène des myrtilles et des cassis vers leur pied, que ce cas lit tel que la scène le pose. Une planche de 30
				// mètres ne ramène presque aucune mure, la scène couchant ses pieds le long du rang : ils sont tournés ici chacun d\'un angle, à la
				// part `wide` de leur emprise et `tall` de leur hauteur, leurs fruits à la taille `grown`, ce que `fruit.place()` accepte
				const pulled = () => {
					const turned = (wide, tall, grown) => (plant, index) => ({ ...plant, rot: index * .7, d: plant.d * wide, h: plant.h * tall, fruit: grown });
					return {
						mure: floating("mure", 30, turned(1, 1, 1)), "mure jeune": floating("mure", 30, turned(.5, .6, .7)),
						myrtille: floating("myrtille", 1, plant => plant), cassis: floating("cassis", 1, plant => plant)
					};
				};

				// Les fruits d\'une série de chaque espèce en pleine récolte, chaque jour de la chute des feuilles : combien elles en portent, le plus long
				// chemin d\'un fruit entre deux jours (`step`), et le plus grand écart (`lag`) à la place que lui donne une scène montée le jour même,
				// qui n\'a rien gardé des jours d\'avant. La première scène pose toute la chute avant que les autres se montent : elles se partagent
				// les tirages des fruits, qu\'un autre plan fait refaire
				const fall = (slugs, length) => {

					const rows = slugs.map((slug, index) => ({ slug, bed: 10 * (1 + Math.floor(index / 5)) + index % 5, length, weeks: ["2026-W38", "2026-W48"] }));
					const laid = ({ crops, show }, date) => {
						show(date);
						return [...crops.fruitPools.values()].flatMap(({ mesh }) => Array.from({ length: mesh.count }, (_, i) => mesh.instanceMatrix.array.slice(i * 16, i * 16 + 16)));
					};

					const apart = (some, others) => Math.max(...some.slice(0, others.length).map((matrix, i) => Math.hypot(...[12, 13, 14].map(at => matrix[at] - others[i][at]))));

					const dates = days("2026-10-21", 34), kept = grow(rows), falling = dates.map(date => laid(kept, date));
					let step = 0, lag = 0;

					for(const [rank, now] of falling.entries()) {
						step = Math.max(step, apart(now, falling[rank - 1] ?? now));
						lag = Math.max(lag, apart(now, laid(grow(rows), dates[rank])));
					}

					return { counts: [...new Set(falling.map(({ length }) => length))], days: falling.length, step: round(step), lag: round(lag) };

				};

				// Les grappes d\'une vigne en pleine récolte qui ont bougé pendant que ses feuilles tombaient, et toutes celles qu\'elle porte
				const still = () => {
					const { crops, show } = grow([{ slug: "vigne", weeks: ["2026-W38", "2026-W48"] }]);
					const laid = date => {
						show(date);
						return [...crops.fruitPools.values()].flatMap(({ mesh }) => Array.from({ length: mesh.count }, (_, i) => mesh.instanceMatrix.array.slice(i * 16, i * 16 + 16).join(" ")));
					};
					const [before, after] = ["2026-10-12", "2026-11-23"].map(laid);
					return [before.filter((matrix, i) => matrix !== after[i]).length, after.length];
				};

				// Le feuillage de chaque ligneux du catalogue qui perd ses feuilles, en mètres. `edges` compte les bords communs à deux
				// triangles, `bridges` ceux qui séparent deux verts, et `ranked` ceux dont la fleur s\'ouvre à deux moments. `open` est le plus grand
				// nombre de bords ouverts un jour de la chute ou de la pousse, `opened` ce jour, chaque sommet rétréci vers son attache comme sous le
				// nuanceur. Une touffe se lit par ses triangles, ceux d\'un même vert qui se touchent et ceux qui ont un bord commun, jamais par son
				// attache. `tufts` compte les points du bois où elles finissent, `wood` est le plus grand écart d\'une attache au bois, `detour` ce dont elle
				// est plus loin du centre de sa touffe que le bois le plus proche de ce centre, `outside` les attaches sous terre ou hors du pied. Le bois le
				// plus proche se cherche aux proportions du modèle, et la scène dessine le figuier plus haut et plus étroit : `detour` y prend quelques centimètres
				const tufts = () => {

					const woody = catalog.species.filter(entry => socle.species.woody(entry)).map(({ slug }) => slug);
					const { crops, show } = grow(woody.map((slug, index) => ({ slug, bed: 10 * (1 + Math.floor(index / 10)) + Math.floor(index % 10 / 2), length: 15 })));
					const crowns = new Map();
					const near = new THREE.Vector3(), other = new THREE.Vector3();
					const spots = ({ index, attributes }, name, size) => Array.from({ length: index.count }, (_, i) => new THREE.Vector3().fromBufferAttribute(attributes[name], index.getX(i)).multiply(size));

					// Au dixième de millimètre : sur un pommier, deux coques voisines ne sont qu\'à trois
					const named = point => point.toArray().map(value => Math.round(value * 1e4)).join();

					for(const slug of woody.filter(slug => crops.models.get(slug).leaves !== null)) {

						const { geometry, leaves, bare, d, h } = crops.models.get(slug), size = new THREE.Vector3(d, h, d);
						const { index, attributes: { color, flower } } = leaves.geometry;
						const corners = spots(leaves.geometry, "position", size), anchors = spots(leaves.geometry, "anchor", size);
						const wood = spots(bare.geometry, "position", size), box = new THREE.Box3().setFromPoints(spots(geometry, "position", size)).expandByScalar(.001);
						const faces = Array.from({ length: wood.length / 3 }, (_, i) => new THREE.Triangle(...wood.slice(i * 3, i * 3 + 3)));
						const green = i => new THREE.Color().fromBufferAttribute(color, index.getX(i)).getHexString(), rank = i => flower.getW(index.getX(i));
						const sides = new Map(), groups = new Map(), firsts = new Map(), tied = corners.map((_, i) => i - i % 3);
						const tuftOf = i => (tied[i] === i) ? i : tied[i] = tuftOf(tied[i]);
						const tie = (name, i) => {
							tied[tuftOf(i)] = tuftOf(firsts.get(name) ?? i);
							firsts.set(name, i);
						};

						corners.forEach((corner, i) => {

							const next = (i % 3 === 2) ? i - 2 : i + 1, [a, b] = [named(corner), named(corners[next])];
							const key = (a < b) ? a + " " + b : b + " " + a;
							sides.set(key, [...sides.get(key) ?? [], (a < b) ? [i, next] : [next, i]]);
							tie(key, i);
							tie(a + " " + green(i), i);

						});

						corners.forEach((corner, i) => {
							const group = groups.get(tuftOf(i)) ?? { anchor: anchors[i], center: new THREE.Vector3(), count: 0 };
							group.center.add(corner);
							group.count++;
							groups.set(tuftOf(i), group);
						});

						groups.forEach(({ center, count }) => center.divideScalar(count));

						const edges = [...sides.values()].filter(shared => shared.length > 1), bridges = edges.filter(shared => new Set(shared.map(([i]) => green(i))).size > 1);

						crowns.set(slug, {
							corners, anchors, sides: edges, edges: edges.length, open: 0, opened: null, autumn: 0, spring: 0, bridges: bridges.length,
							ranked: (flower === undefined) ? null : bridges.filter(shared => new Set(shared.map(([i]) => rank(i))).size > 1).length,
							tufts: new Set(anchors.map(named)).size,
							wood: Math.max(...[...groups.values()].map(({ anchor }) => Math.min(...faces.map(face => face.closestPointToPoint(anchor, near).distanceTo(anchor))))),
							detour: Math.max(...[...groups.values()].map(({ anchor, center }) => center.distanceTo(anchor) - Math.min(...faces.map(face => face.closestPointToPoint(center, near).distanceTo(center))))),
							outside: [...groups.values()].filter(({ anchor }) => anchor.y < 0 || box.containsPoint(anchor) === false).length
						});

					}

					for(const [season, walk] of [["autumn", days("2026-10-21", 40)], ["spring", days("2026-02-16", 103)]]) {
						for(const date of walk) {

							show(date);

							for(const [slug, crown] of crowns) {

								const pool = crops.pools.get(slug + "+feuilles");
								const sizes = new Set(Array.from({ length: pool?.mesh.count ?? 0 }, (_, i) => pool.leaf.getX(i)).filter(leaf => leaf < 1));

								crown[season] += (sizes.size > 0) ? 1 : 0;

								for(const leaf of sizes) {

									const { corners, anchors, sides } = crown;
									const moved = (i, spot) => spot.lerpVectors(anchors[i], corners[i], leaf);
									const open = sides.filter(([first, ...others]) => others.some(side => side.some((i, end) => moved(i, near).distanceTo(moved(first[end], other)) > .005))).length;

									if(open > crown.open) {
										crown.open = open;
										crown.opened = date;
									}

								}

							}

						}
					}

					return {
						evergreen: woody.filter(slug => crowns.has(slug) === false),
						read: Object.fromEntries([...crowns].map(([slug, { corners, anchors, sides, ...crown }]) => [slug, { ...crown, wood: round(crown.wood), detour: round(crown.detour) }]))
					};

				};

				// La part de sa surface que chaque couleur tient dans un feuillage, à une floraison
				const paints = new Map();
				const painted = ({ geometry }, flower) => {

					const key = geometry.uuid + " " + flower;

					if(paints.has(key) === false) {

						const { index, attributes: { position, color } } = socle.crop.flowered(geometry, flower);
						const face = new THREE.Triangle(), tone = new THREE.Color(), areas = new Map();
						let sum = 0;

						for(let i = 0; i < index.count; i += 3) {
							const area = face.setFromAttributeAndIndices(position, index.getX(i), index.getX(i + 1), index.getX(i + 2)).getArea();
							const name = "#" + tone.fromBufferAttribute(color, index.getX(i)).getHexString();
							areas.set(name, (areas.get(name) ?? 0) + area);
							sum += area;
						}

						paints.set(key, new Map([...areas].map(([name, area]) => [name, area / sum]).sort(([, a], [, b]) => b - a)));

					}

					return paints.get(key);

				};

				// Le printemps de deux planches d\'une espèce, jour par jour depuis le 16 février, le curseur arrêté puis en lecture.
				// `tones` sont ses tons, d\'après lesquels se compte la part en fleur de chaque houppier, à sa taille du jour. `young` réunit les
				// verts qu\'un houppier n\'a qu\'au printemps, `bud` toutes ses couleurs avant la première fleur, et `small` dit si les morceaux que la
				// fleur prend d\'abord, puis ceux qu\'elle quitte d\'abord, sont en moyenne plus petits que les autres
				const flowers = (slug, tones, length = 91) => {

					const { crops, show } = grow([{ slug, bed: 10 }, { slug, bed: 11 }]);
					const summer = show("2026-08-15"), count = summer.feet.size;
					const out = { feet: count, dates: [null, null, null, null, null], leaf: null, tones: [], young: new Set(), bud: new Set(), small: [], apart: [], jump: { leaf: 0, flower: 0 }, most: 0, draws: 0, walked: 0 };
					let before = null, widest = 0;

					for(const flowering of [.25, 1.12]) {

						const { leaves: { geometry }, d, h } = crops.models.get(slug), size = new THREE.Vector3(d, h, d);
						const { index, attributes: { position, color, flower } } = socle.crop.flowered(geometry, flowering);
						const face = new THREE.Triangle(), tone = new THREE.Color(), pieces = new Map();

						for(let i = 0; i < index.count; i += 3) {
							const at = index.getX(i), key = flower.getW(at);
							face.setFromAttributeAndIndices(position, at, index.getX(i + 1), index.getX(i + 2));
							[face.a, face.b, face.c].forEach(corner => corner.multiply(size));
							pieces.set(key, { area: (pieces.get(key)?.area ?? 0) + face.getArea(), flowered: tones.includes("#" + tone.fromBufferAttribute(color, at).getHexString()) });
						}

						const [open, green] = [true, false].map(flowered => [...pieces.values()].filter(piece => piece.flowered === flowered)).map(group => group.reduce((sum, { area }) => sum + area, 0) / group.length);
						out.small.push(flowering < 1 ? open < green : green < open);

					}

					for(const date of days("2026-02-16", length)) {

						const stopped = show(date), shares = new Map();
						const seen = new Set();
						let flowered = 0, green = false;

						for(const [spot, { leaf, flower, mesh }] of stopped.feet) {

							const colours = (leaf === 0) ? new Map() : painted(mesh, flower);
							const share = tones.reduce((sum, tone) => sum + (colours.get(tone) ?? 0), 0);

							for(const colour of colours.keys()) {
								seen.add(colour);
								if(tones.includes(colour) === false && painted(mesh, 0).has(colour) === false) {
									out.young.add(colour);
								}
							}

							shares.set(spot, share);
							flowered += leaf * share / count;
							green ||= (leaf > 0 && share < .999);

							if(before !== null) {
								out.jump.leaf = Math.max(out.jump.leaf, round(Math.abs(leaf - before.feet.get(spot).leaf)));
							}

						}

						if(flowered > widest) {
							widest = flowered;
							out.tones = [...painted(stopped.feet.values().next().value.mesh, 1).keys()];
						}

						out.jump.flower = Math.max(out.jump.flower, (before === null) ? 0 : round(Math.abs(flowered - before.flowered)));
						out.leaf ??= green ? date : null;
						out.dates[0] ??= (flowered > 0) ? date : null;
						if(out.dates[0] === null) {
							seen.forEach(colour => out.bud.add(colour));
						}
						out.dates[1] ??= (flowered >= .8) ? date : null;
						out.dates[2] = (flowered >= .8) ? date : out.dates[2];
						out.dates[3] = (flowered > 0) ? date : out.dates[3];
						out.dates[4] = (stopped.shown[slug]?.count === count && stopped.triangles === summer.triangles) ? out.dates[4] ?? date : null;
						out.most = Math.max(out.most, stopped.triangles - summer.triangles);
						out.draws = Math.max(out.draws, stopped.draws);
						out.walked++;

						if(show(date, true).print !== stopped.print) {
							out.apart.push(date);
						}

						before = { feet: stopped.feet, flowered };

					}

					return { ...out, young: [...out.young].sort(), bud: [...out.bud].sort() };

				};

				// Les mêmes espèces ensemble, avant et après leur printemps, le même jour de fleur atteint par trois chemins, et ce que les
				// ruines d\'une planche recopient de son feuillage
				const orchardInFlower = slugs => {

					const { crops, show } = grow(slugs.map((slug, index) => ({ slug, bed: 10 + 10 * Math.floor(index / 2) + index % 2 })));
					const reached = path => {
						path.forEach(([date, playing]) => show(date, playing));
						return show("2026-04-14").print;
					};
					const direct = show("2026-04-14").print;
					const copied = (slug, date) => {
						show(date);
						const parts = crops.parts(crops.beds.get(10 + 10 * Math.floor(slugs.indexOf(slug) / 2) + slugs.indexOf(slug) % 2).rectangle).filter(({ geometry }) => geometry.attributes.flower !== undefined);
						return [parts.length, [...new Set(parts.flatMap(part => [...painted(part, 0).keys()]))]];
					};

					return {
						winter: ["2026-01-05", "2026-02-28", "2027-01-02"].map(date => Object.keys(show(date).shown).filter(key => key.endsWith("+nu") === false).length),
						paths: [[["2026-01-05", false]], [["2026-08-15", false]], days("2026-03-01", 44).map(date => [date, true])].map(path => reached(path) === direct),
						ruins: { flower: copied("cerise", "2026-04-08"), autumn: copied("cerise", "2026-10-26") }
					};

				};

				// Les fruitiers du sud : ce que le catalogue répond à leur fqn et au nom de leur arbre, leur taille, la fleur du grenadier, les
				// fruits du plaqueminier sur son bois nu et l\'hiver des agrumes. `loose` compte les fruits qui ne touchent pas leur pied
				const south = () => {

					const slugs = '.json_encode(self::SOUTH).', winter = days("2026-11-01", 64);
					const trees = { amande: "Amandier", citron: "Citronnier", clementine: "Clémentinier", grenade: "Grenadier", jujube: "Jujubier", kaki: "Plaqueminier", kumquat: "Kumquat", mandarine: "Mandarinier", orange: "Oranger", pistache: "Pistachier", pomelo: "Pamplemousse" };
					const models = socle.crop.models(baked, slugs.map(slug => socle.species.get(slug, "")), { flowers: MapSceneCrops.FLOWERING });

					const garnet = grow([{ slug: "grenade", weeks: ["2026-W41", "2026-W44"] }]);
					const persimmon = grow([{ slug: "kaki", weeks: ["2026-W43", "2026-W50"] }]);

					const flowered = date => {
						const { leaf, flower, mesh } = garnet.show(date).feet.values().next().value;
						const tones = painted({ geometry: (mesh.geometry.attributes.flower === undefined) ? garnet.crops.models.get("grenade").leaves.geometry : mesh.geometry }, flower);
						return { leaf, red: round(tones.get("#e2401f") ?? 0), greens: [...tones.keys()].filter(tone => tone !== "#e2401f").sort(), fruits: colours(garnet.crops.fruitPools) };
					};

					const hung = date => {
						const { feet, fruits } = persimmon.show(date);
						const faces = eachOf(persimmon.crops.pools, ({ mesh, leaf }, matrix, i) => facesOf(mesh.geometry, matrix, leaf?.getX(i) ?? 1)).flat();
						return { leaf: Math.max(...[...feet.values()].map(({ leaf }) => leaf)), fruits, loose: berriesOf(persimmon.crops.fruitPools).filter(berry => apartFrom(faces, berry) > berry.radius).length };
					};

					// Les fruits du plaqueminier autour du nouvel an, d\'après ses semaines de récolte
					const passed = (weeks, start) => {
						const { show } = grow([{ slug: "kaki", weeks, start }]);
						return Object.fromEntries(["2025-12-31", "2026-01-10", "2026-10-01", "2026-12-31", "2027-01-01", "2027-01-03"].map(date => [date, show(date).fruits]));
					};

					// Le fruit d\'un agrume en pleine récolte : ses formes, ses teintes, sa largeur moyenne en mètres et sa hauteur en part de cette largeur
					const fruitOf = ({ fruitPools }) => {
						const scale = new THREE.Vector3(), sizes = eachOf(fruitPools, ({ mesh }, matrix) => scale.setFromMatrixScale(matrix).toArray());
						const mean = read => sizes.reduce((sum, size) => sum + read(size), 0) / sizes.length, width = mean(([x, , z]) => (x + z) / 2);
						return { shapes: [...fruitPools].filter(([, { mesh }]) => mesh.count > 0).map(([shape]) => shape), colors: colours(fruitPools), width: round(width), tall: round(mean(([, y]) => y) / width) };
					};

					const evergreen = slug => {
						const { crops, show } = grow([{ slug, weeks: ["2026-W44", "2027-W08"] }]);
						const summer = Object.keys(show("2026-08-15").shown), read = winter.map(date => show(date)), counts = read.map(({ fruits }) => fruits);
						return { fruit: fruitOf(crops), summer, winter: [...new Set(read.flatMap(({ shown }) => Object.keys(shown)))], fewest: Math.min(...counts), most: Math.max(...counts) };
					};

					return {
						named: Object.fromEntries(slugs.map(slug => [slug, [socle.species.get(slug, "")?.slug ?? null, socle.species.get(null, trees[slug])?.slug ?? null]])),
						sizes: Object.fromEntries([...models].map(([slug, { d, h }]) => [slug, [d, h]])),
						grenade: Object.fromEntries(["2026-05-20", "2026-06-20", "2026-07-20", "2026-08-15", "2026-10-01", "2026-10-12"].map(date => [date, flowered(date)])),
						kaki: Object.fromEntries(["2026-03-20", "2026-10-20", "2026-12-05", "2026-12-13", "2026-12-14"].map(date => [date, hung(date)])),
						passed: Object.fromEntries([["2026-W45", "2026-W53"], ["2026-W45", "2027-W03"], ["2027-W02", "2027-W04"], []].map(weeks => [weeks.join(" "), passed(weeks)])),
						late: passed(["2027-W43", "2027-W50"], "2025-01-06"),
						settled: passed([], "2024-01-01"),
						bark: Object.fromEntries(["cerise", "jujube"].map(slug => [slug, [...painted(socle.crop.models(baked, [socle.species.get(slug, "")]).get(slug).bare, 0).keys()].sort()])),
						citrus: Object.fromEntries(["citron", "clementine", "kumquat", "mandarine", "orange", "pomelo"].map(slug => [slug, evergreen(slug)]))
					};

				};

				// Ce qui sépare une espèce de la voisine dont elle a quitté le modèle, en part de l\'emprise et de la hauteur : la moyenne, sur les
				// sommets de l\'une, de la distance au plus proche sommet de l\'autre, puis la même sur les attaches de leurs fruits
				const freed = () => {

					const neighbours = Object.entries('.json_encode(self::NEIGHBOURS).');
					const names = { scorsonere: ["Scorsonère", "Salsifis noir"], amande: ["Amande", "Amandier"], jujube: ["Jujube", "Jujubier"], pistache: ["Pistache", "Pistachier"] };
					const gap = (some, others) => round(some.reduce((sum, point) => sum + Math.min(...others.map(other => point.distanceTo(other))), 0) / some.length);

					const pointsOf = entry => {
						const { position } = socle.crop.models(baked, [entry]).get(entry.slug).geometry.attributes, box = new THREE.Box3().setFromBufferAttribute(position), size = box.getSize(new THREE.Vector3());
						return Array.from({ length: position.count }, (_, i) => new THREE.Vector3().fromBufferAttribute(position, i).sub(box.min).divide(size));
					};
					const fruitsOf = slug => socle.fruit.registry[slug]?.(() => .5).map(({ x, y, z }) => new THREE.Vector3(x, y, z));

					return {
						shapes: Object.fromEntries(neighbours.map(([slug, neighbour]) => {
							const found = [socle.species.get(slug, ""), ...names[slug].map(name => socle.species.get(null, name))];
							return [slug, { found: found.map(entry => entry?.slug ?? null), gap: gap(pointsOf(found[1]), pointsOf(socle.species.get(neighbour, ""))) }];
						})),
						fruits: Object.fromEntries(neighbours.filter(([slug]) => fruitsOf(slug)?.length > 0).map(([slug, neighbour]) => [slug, gap(fruitsOf(slug), fruitsOf(neighbour))]))
					};

				};

				// Les jours où une planche d\'une autre plante montre une fleur, celui de sa première feuille et celui d\'où tous ses pieds sont
				// entiers
				const flowerless = (slug, plant = slug) => {

					const { show } = grow([{ slug, plant }]);
					const out = { feet: show("2026-08-15").feet.size, flowered: [], leaf: null, whole: null };

					for(const date of days("2026-02-16", 91)) {
						const { feet, shown } = show(date);
						out.flowered.push(...[...feet.values()].some(({ flower }) => flower > 0) ? [date] : []);
						out.leaf ??= [...feet.values()].some(({ leaf }) => leaf > 0) ? date : null;
						out.whole = Object.keys(shown).some(key => key.endsWith("+feuilles") || key.endsWith("+nu")) ? null : out.whole ?? date;
					}

					return out;

				};

				// Deux planches de noyers, un jour d\'avril et un jour de mai
				const walnut = () => {
					const { show } = grow([10, 11].map(bed => ({ slug: "noix", bed })));
					const posed = date => Object.fromEntries(Object.entries(show(date).shown).map(([key, { count }]) => [key, count]));
					return { feet: show("2026-08-15").feet.size, april: posed("2026-04-13"), may: posed("2026-05-15") };
				};

				// Les couleurs des fruits posés, sans leur pédoncule, dont la couleur ne dit rien de la maturité
				const colours = pools => {
					const tone = new THREE.Color();
					return [...new Set([...pools].flatMap(([shape, { mesh }]) => (shape === "cylindre" || shape === "pedoncule") ? [] : Array.from({ length: mesh.count }, (_, i) => { mesh.getColorAt(i, tone); return "#" + tone.getHexString(); })))].sort();
				};

				// Une planche d\'une espèce, en place depuis le début de la saison et récoltée aux semaines `weeks` : ses fruits en croissance le 15
				// juin, puis la veille et le jour de la première récolte prévue. `bare` est ce que rend la pose des mêmes pieds par un appelant qui ne
				// dit rien de leur maturité
				const tones = slug => {

					const { crops, show } = grow([{ slug, weeks: ["2026-W30", "2026-W34"] }]);
					const place = crops.fruit.place;
					let plants = [];

					crops.fruit = { ...crops.fruit, place: (...args) => { plants = args[3]; return place(...args); } };

					const read = date => {
						show(date);
						return colours(crops.fruitPools);
					};

					const out = { young: read("2026-06-15"), eve: read("2026-07-19"), harvest: read("2026-07-20") };
					const pools = new Map();
					place(new THREE.Group(), crops.fruitMaterial, crops.fruitShapes, plants.map(({ ripeness, ...plant }) => plant), pools, MapSceneCrops.random, { models: crops.models });

					return { ...out, bare: colours(pools) };

				};

				// Trois cultures d\'une même série sur une planche, une framboise récoltée en juin, un raisin en septembre et un cassis sans récolte :
				// les couleurs des fruits de chacune, reposés seuls comme la scène les envoie
				const associated = () => {

					const { crops, show } = grow([{ slug: "framboise", weeks: ["2026-W25"], beside: [{ slug: "vigne", weeks: ["2026-W38"] }, { slug: "cassis", weeks: [] }] }]);
					const place = crops.fruit.place;
					let plants = [];

					crops.fruit = { ...crops.fruit, place: (...args) => { plants = args[3]; return place(...args); } };

					const read = date => {
						show(date);
						return Object.fromEntries(["framboise", "vigne", "cassis"].map(slug => {
							const pools = new Map();
							place(new THREE.Group(), crops.fruitMaterial, crops.fruitShapes, plants.filter(plant => plant.slug === slug), pools, MapSceneCrops.random, { models: crops.models });
							return [slug, colours(pools)];
						}));
					};

					return { june: read("2026-06-10"), august: read("2026-08-12") };

				};

				// Les couleurs des fruits d\'une planche, chaque fois qu\'elles changent, du 1er janvier à la fin d\'octobre
				const ripening = (slug, weeks, harvests = []) => {

					const { crops, show } = grow([{ slug, weeks }], { harvests });
					const out = { steps: [], fruits: {} };

					for(const date of days("2026-01-01", 304)) {

						out.fruits[date] = show(date).fruits;

						const worn = colours(crops.fruitPools);

						if(worn.length > 0 && JSON.stringify(worn) !== JSON.stringify(out.steps.at(-1)?.[1])) {
							out.steps.push([date, worn]);
						}

					}

					return out;

				};

				// Une espèce qui emprunte le poirier, sur la planche d\'un poirier
				const borrowed = () => {
					const [pear, nashi] = [grow([{ slug: "poire" }]), grow([{ slug: "nashi", plant: "Nashi" }])];
					return days("2026-02-16", 91).filter(date => pear.show(date).print !== nashi.show(date).print);
				};

				// Un verger de poiriers en pleine fleur, plus grand que la première réserve d\'une variante : ses pieds, ceux qui sont en fleur et
				// les feuillages posés ailleurs que sur un bois
				const large = () => {
					const { feet, strayed } = grow([10, 11, 20, 21, 30, 31, 40, 41].map(bed => ({ slug: "poire", bed }))).show("2026-04-10");
					return [feet.size, [...feet.values()].filter(({ flower }) => flower > 0).length, strayed];
				};

				// Un fruitier planté l\'année d\'avant, récolté aux semaines `weeks` : le premier jour où un pied porte ses fruits, celui où tous
				// les portent, et ceux posés sur un pied en fleur ou sans toutes ses feuilles
				const fruited = (slug, weeks) => {
					const { show } = grow([{ slug, start: "2025-01-06", weeks }]);
					const read = days("2026-02-16", 91).map(date => ({ date, ...show(date) }));
					const most = Math.max(...read.map(({ fruits }) => fruits));
					return { bald: read.reduce((sum, { bald }) => sum + bald, 0), some: read.find(({ fruits }) => fruits > 0)?.date ?? null, full: read.find(({ fruits }) => fruits === most)?.date ?? null };
				};

				const leapFlower = () => {
					const { show } = grow([{ slug: "cerise", start: "2028-01-03", stop: "2028-12-31" }], { season: 2028 });
					return days("2028-02-16", 91).find(date => [...show(date).feet.values()].some(({ flower }) => flower > 0)) ?? null;
				};

				// Le nuanceur des feuilles, tel que three le reçoit, joué en JavaScript composante par composante : la couleur qu\'il donne à chaque
				// sommet, face à celle de `flowered()`, et la largeur des attributs qu\'il déclare, face à celle des tampons
				const shader = slugs => {

					const { crops } = grow(slugs.map((slug, index) => ({ slug, bed: 10 + 10 * Math.floor(index / 2) + index % 2 })));

					// En octobre le feuillage est à part, que le printemps ait ses fleurs ou non
					crops.render("2026-10-26", null, null, false, null);

					const compile = material => {
						const shader = { uniforms: {}, vertexShader: "#include <color_vertex>\n#include <begin_vertex>" };
						material.onBeforeCompile(shader);
						return shader.vertexShader;
					};
					const source = compile(crops.leafMaterial);
					const rule = source.slice(source.indexOf("#include <color_vertex>") + 23, source.indexOf("#include <begin_vertex>"))
						.replaceAll("float ", "let ").replaceAll("vColor.rgb", "color").replaceAll("flower.rgb", "tone").replaceAll("flower.a", "rank").replaceAll("instanceLeaf.y", "flowering")
						.replaceAll("instanceTint.rgb", "tint").replaceAll("instanceTint.a", "0").replace(/vec3\(([^)]*)\)/g, "[$1][k]");
					const drawn = new Function("color", "tone", "rank", "flowering", "k", "tint", "mix", rule + "\nreturn color;");
					const mix = (a, b, share) => a + (b - a) * share;
					let gap = 0, read = 0;

					for(const slug of slugs) {

						const { geometry } = crops.models.get(slug).leaves, { color, flower } = geometry.attributes;

						// Une espèce sans tons rougit dans son propre cas
						if(flower === undefined) {
							continue;
						}

						for(const flowering of [0, .01, .3, .7, 1, 1.1, 1.3, 1.5, 1.8, 2]) {

							const expected = socle.crop.flowered(geometry, flowering).attributes.color;

							for(let i = 0; i < color.count; i++) {
								for(let k = 0; k < 3; k++) {
									gap = Math.max(gap, Math.abs(expected.getComponent(i, k) - drawn(color.getComponent(i, k), flower.getComponent(i, k), flower.getW(i), flowering, k, 0, mix)));
									read++;
								}
							}

						}

					}

					// Les deux nuanceurs, celui de l\'image et celui de l\'ombre, avant que le vent s\'y ajoute : où finit chaque sommet d\'un feuillage de la
					// taille `leaf`, face au chemin droit vers son attache que ce fichier lit partout
					const { mesh } = crops.pools.get("cerise+feuilles");
					const shrunk = [crops.leafMaterial, mesh.customDepthMaterial].map(material => {

						const { position, anchor } = mesh.geometry.attributes;
						const rule = compile(material).split("#include <begin_vertex>")[1].split("vec3 windRoot")[0].replaceAll("instanceLeaf.x", "leaf");
						const ends = new Function("transformed", "anchor", "leaf", "mix", rule + "\nreturn transformed;");
						let away = 0;

						for(const leaf of [0, .3, .707, 1]) {
							for(let i = 0; i < position.count * 3; i++) {
								const [from, to] = [position, anchor].map(({ array }) => array[i]);
								away = Math.max(away, Math.abs(ends(from, to, leaf, mix) - mix(to, from, leaf)));
							}
						}

						return Math.round(away * 1e4) / 1e4;

					});
					const widths = text => Object.fromEntries([...text.matchAll(/attribute (float|vec\d) (\w+);/g)].map(([, type, name]) => [name, (type === "float") ? 1 : Number(type.slice(3))]));

					return { gap: Math.round(gap * 1e4) / 1e4, read, shrunk, widths: [crops.leafMaterial, mesh.customDepthMaterial].map(material => Object.entries(widths(compile(material))).map(([name, width]) => [name, width, mesh.geometry.attributes[name]?.itemSize ?? null])) };

				};

				// Le début de l\'automne d\'une année bissextile
				const leap = () => {

					const { decor, show } = grow([{ ...apple, start: "2028-01-03", stop: "2028-12-31" }], { season: 2028 });
					const seen = { rust: null, fall: null, decorFall: null };

					for(const date of days("2028-10-01", 31)) {

						const leaves = show(date).shown["pomme+feuilles"] ?? null;
						decor.season(date, [1, 1, 1]);

						seen.rust ??= (leaves !== null && leaves.rust[1] > 0) ? date : null;
						seen.fall ??= (leaves !== null && leaves.leaf[0] < 1) ? date : null;
						seen.decorFall ??= (decor.leaves(0) < 1) ? date : null;

					}

					return seen;

				};

				emit({
					plan: {
						crops: ramps.map(filter),
						shared: ramps.every(ramp => ramp === ramps[0]),
						values: Array.from(ramps[0].image.data),
						ground: [crops.ridgeMaterial, scene.materials.soil, scene.materials.soilGreenhouse].map(material => filter(material.gradientMap)),
						ridgeIsSoil: crops.ridgeMaterial.gradientMap === scene.materials.soil.gradientMap,
						released: [ramps[0], scene.materials.soil.gradientMap].map(ramp => scene.disposables.includes(ramp))
					},
					field: {
						same: [field.crops.material, field.crops.leafMaterial, field.crops.fruitMaterial, field.crops.ridgeMaterial].map(material => material.gradientMap === own)
					},
					orchard: orchard(),
					spring: spring(),
					harvests: {
						none: harvest(apple),
						nextYear: harvest({ ...apple, stop: "2028-01-02", weeks: ["2027-W18", "2027-W25"] }),
						november: harvest({ ...apple, weeks: ["2026-W38", "2026-W48"] }),
						kiwi: harvest(kiwi),
						late: harvest({ ...apple, weeks: ["2026-W47", "2026-W50"] }),
						newYear: harvest({ ...apple, weeks: ["2026-W45", "2026-W53"] }),
						october: harvest({ ...apple, weeks: ["2026-W38", "2026-W43"] }),
						entered: harvest({ ...apple, weeks: ["2026-W38", "2026-W40"] }, ["2026-11-20"])
					},
					still: still(),
					fall: fall(["pomme"], 30),
					shed: fall(loosely, 1),
					floating: pulled(),
					short: Object.fromEntries(loosely.map(slug => [slug, floating(slug, 1, plant => plant)])),
					tufts: tufts(),
					loose: Object.fromEntries(["pomme", "poire", "cerise", "myrtille", "amande", "jujube", "pistache"].map(slug => [slug, loose(slug)])),
					leap: leap(),
					together: orchardInFlower(["abricot", "peche", "prune", "mirabelle", "cerise", "poire", "pomme"]),
					shader: shader(["amande", "grenade", "abricot", "peche", "prune", "mirabelle", "cerise", "poire", "pomme"]),
					large: large(),
					south: south(),
					freed: freed(),
					flowerless: Object.fromEntries(["coing", "sureau", "kiwi", "noix", "figue", "vigne", "framboise", "cassis", "caseille", "noisette", "pistache", "kaki", "jujube", "verveine-citronnee", "houblon"].map(slug => [slug, flowerless(slug)])),
					borrowed: borrowed(),
					walnut: walnut(),
					ripening: { vigne: ripening("vigne", ["2026-W30"]), framboise: ripening("framboise", ["2026-W30"]), later: ripening("vigne", ["2026-W38"]), entered: ripening("vigne", ["2026-W30"], ["2026-07-01"]), without: ripening("vigne", []) },
					associated: associated(),
					turning: Object.fromEntries(["vigne", "cassis", "framboise", "mure", "groseille", "myrtille", "figue", "noix", "sureau", "pomme", "cerise", "mirabelle", "abricot", "coing", "peche", "prune", "melon", "melon-galia", "melon-jaune", "courge-spaghetti", "courge-spaghetti-orange", "physalis", "caseille", "noisette", "amelanchier", "aubepine", ...'.json_encode(array_values(array_diff(self::SOUTH, ['grenade']))).'].map(slug => [slug, tones(slug)])),
					kept: Object.fromEntries(["tomate", "poivron", "piment", "poire", "kiwi", "fraise", "courge", "aubergine", "melon-charentais", "melon-vert", "tomate-cerise", "tomate-coeur", "tomate-allongee-noire", "poivron-chocolat", "poivron-cornu-jaune", "haricot-beurre", "haricot-violet"].map(slug => [slug, tones(slug)])),
					fruited: Object.fromEntries(Object.entries({
						cerise: ["2026-W23", "2026-W26"],
						poire: ["2026-W33", "2026-W38"],
						pomme: ["2026-W36", "2026-W41"]
					}).map(([slug, weeks]) => [slug, fruited(slug, weeks)])),
					leapFlower: leapFlower(),
					flowers: Object.fromEntries(Object.entries({
						amande: ["#fdf3f7", "#f6d3de"],
						abricot: ["#fdf8fb", "#f7dbe3"],
						peche: ["#ee8fb4", "#f8bcd2", "#d9608f"],
						prune: ["#fdfbff", "#dde4b8"],
						mirabelle: ["#fdfbfa", "#dde4b8"],
						cerise: ["#fdf7fb", "#f8dfe8"],
						poire: ["#fdfcff", "#dde4b8"],
						pomme: ["#fdf4f8", "#f7dfe7", "#e4e8cb"],
						amelanchier: ["#fdfdfb", "#eef0dc"],
						aubepine: ["#fdfbf8", "#dde4b8"]
					}).map(([slug, tones]) => [slug, flowers(slug, tones, (slug === "aubepine") ? 110 : 91)]))
				});
			})();
		';

		$this->result = \scene\NodeTest::run($this, $script, 'ce test éprouve l\'ombrage et les saisons des cultures du plan 3D');

		return $this->result;

	}

}
?>
