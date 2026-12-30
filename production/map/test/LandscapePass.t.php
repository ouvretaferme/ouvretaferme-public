<?php
namespace map;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * La passe de nuit du paysage, jouée par sa page (`map/cron/landscape`) : une structure dont la base ne se lit pas, a disparu avant
 * son tour ou refuse une écriture se journalise, et les suivantes sont lues. Les appels d'une structure en échec comptent dans le
 * plafond de la nuit. Le service qui ne répond plus arrête la nuit, et la passe dit alors combien de tuiles ont échoué.
 *
 * Chaque méthode crée une base par structure, et une base commune qui ne porte qu'elles, supprimées à la fin : la passe ne voit aucune
 * structure de la dev. Sans transaction, que `CREATE DATABASE` validerait et sous laquelle `StructureLib::runInPass()` laisse
 * remonter l'erreur. Un lancement arrêté au milieu laisse ses bases, que le lancement suivant retire (`createBase()`). Le service n'est
 * jamais appelé : `MapSetting::$landscapeTransport` rend une maison par tuile.
 *
 * Lancement : dev/test package=map file=LandscapePass
 */
class LandscapePassTest extends \Test {

	use \structure\PageReplayFixture;

	// Hors des identifiants de la base de dev : la base commune du test, puis ses structures à la suite
	const STRUCTURE_COMMON = 99999200;

	// Une parcelle à cheval sur six tuiles une fois élargie, et une de dix kilomètres, qui atteint LANDSCAPE_TILES_MAX
	const SMALL = [[3.099, 45.599], [3.1, 45.599], [3.1, 45.6], [3.099, 45.6], [3.099, 45.599]];
	const LARGE = [[3.0, 45.5], [3.13, 45.5], [3.13, 45.59], [3.0, 45.59], [3.0, 45.5]];

	const SMALL_TILES = 6;

	private \Database $pdo;

	// Le décor est à ce lancement, et non à un autre qui tournerait au même moment
	private \Database $lock;

	private \Closure $transport;
	private array $packages;

	// Les bases créées, par identifiant de structure
	private array $bases = [];

	// Les appels reçus par le faux service
	private int $calls = 0;

	// Ce que la passe a écrit sur sa sortie
	private string $output = '';

	public function setUp(): void {

		$this->pdo = \structure\Structure::model()->pdo();
		$this->packages = \Database::getPackages();
		$this->transport = MapSetting::$landscapeTransport;
		$this->bases = [];
		$this->calls = 0;

		$this->lock = new \Database('structure');

		if((int)$this->lock->selectUnique('SELECT GET_LOCK("map-landscape-pass", 60)') !== 1) {
			throw new \Exception('Un autre lancement de LandscapePass tient encore le décor');
		}

		MapSetting::$landscapeTransport = fn(string $url, array $arguments): ?string => $this->answer($arguments);

	}

	public function tearDown(): void {

		MapSetting::$landscapeTransport = $this->transport;

		\structure\StructureLib::disconnectDatabase($this->packages);

		foreach($this->bases as $base) {
			$this->pdo->exec('DROP DATABASE IF EXISTS '.$this->pdo->api->field($base));
		}

		$this->lock->selectUnique('SELECT RELEASE_LOCK("map-landscape-pass")');

	}

	/** La base d'une structure en retard d'une table : la liste des structures à lire ne s'arrête pas sur elle. */
	public function testAStructureThatCannotBeListedDoesNotStopTheNight(): void {

		[$first, $broken, $last] = $this->createStructures(3, self::SMALL);

		$this->pdo->exec('DROP TABLE '.$this->table($broken, Zone::model()->getTable()));

		$warnings = $this->play();

		$this->assertEquals([$first => self::SMALL_TILES, $broken => 0, $last => self::SMALL_TILES], $this->countTiles([$first, $broken, $last]), 'la structure d\'avant et celle d\'après sont lues');
		$this->assertWarning('LandscapeLib::getStructures', $broken, $warnings);

	}

	/** Une base qui disparait entre la liste et son tour : la structure ne s'ouvre pas, la suivante est lue. */
	public function testAStructureThatCannotBeOpenedDoesNotStopTheNight(): void {

		[$first, $broken, $last] = $this->createStructures(3, self::SMALL);

		MapSetting::$landscapeTransport = function(string $url, array $arguments) use($broken): ?string {

			// Au premier appel de la première structure, la liste est faite
			if($this->calls === 0) {
				$this->pdo->exec('DROP DATABASE '.$this->pdo->api->field($this->bases[$broken]));
			}

			return $this->answer($arguments);

		};

		$warnings = $this->play();

		$this->assertEquals([$first => self::SMALL_TILES, $last => self::SMALL_TILES], $this->countTiles([$first, $last]), 'la structure d\'avant et celle d\'après sont lues');
		$this->assertWarning('map/cron/landscape', $broken, $warnings);

	}

	/** Une tuile lue que la base refuse d'écrire : la structure s'arrête là, la suivante est lue. */
	public function testAStructureThatFailsWhileReadingDoesNotStopTheNight(): void {

		[$first, $broken, $last] = $this->createStructures(3, self::SMALL);

		$this->refuseTiles($broken);

		$warnings = $this->play();

		$this->assertEquals([$first => self::SMALL_TILES, $broken => 0, $last => self::SMALL_TILES], $this->countTiles([$first, $broken, $last]), 'la structure d\'avant et celle d\'après sont lues');
		$this->assertWarning('map/cron/landscape', $broken, $warnings);

	}

	/**
	 * Assez de structures pour atteindre le plafond de la nuit, et une en échec parmi elles : ses appels sont partis, donc la nuit s'arrête
	 * au plafond et non au-delà.
	 */
	public function testTheCallsOfAFailingStructureCountInTheNight(): void {

		$callsByTile = count(MapSetting::LANDSCAPE_LAYERS);
		$callsByStructure = MapSetting::LANDSCAPE_TILES_MAX * $callsByTile;

		$structures = $this->createStructures(intdiv(MapSetting::LANDSCAPE_CALLS_MAX, $callsByStructure) + 2, self::LARGE);

		$this->refuseTiles($structures[1]);

		$warnings = $this->play();
		$tiles = $this->countTiles($structures);

		$this->assertWarning('map/cron/landscape', $structures[1], $warnings);
		$this->assertEquals(MapSetting::LANDSCAPE_TILES_MAX, $tiles[$structures[0]], 'une structure lue entière');
		$this->assertTrue($tiles[array_last($structures)] < MapSetting::LANDSCAPE_TILES_MAX, 'le décor : la nuit atteint son plafond avant la fin');
		$this->assertEquals(intdiv(MapSetting::LANDSCAPE_CALLS_MAX, $callsByTile) * $callsByTile, $this->calls, 'les appels de la nuit, ceux de la structure en échec compris');

	}

	/** Un service muet retient chaque tuile trente secondes : la nuit s'arrête à la deuxième structure, et la troisième n'attend rien. */
	public function testASilentServiceStopsTheNight(): void {

		$this->createStructures(3, self::LARGE);

		MapSetting::$landscapeTransport = function(string $url, array $arguments): ?string {
			$this->calls++;
			return NULL;
		};

		$this->assertEquals([], $this->play(), 'aucune structure en erreur');

		$this->assertEquals(48, $this->calls, 'un appel par tuile pour deux structures de 24 tuiles, aucun pour la troisième');
		$this->assertEquals("Tuiles en échec : 48, passe arrêtée après 48 à la suite\n", $this->output, 'la passe le dit une fois');

	}

	/** Une structure dont chaque tuile échoue, par des réponses trop grosses, échouera chaque nuit : la suivante est lue quand même. */
	public function testAStructureWhoseTilesAllFailDoesNotStopTheNight(): void {

		[$failing, $last] = $this->createStructures(2, self::LARGE);

		MapSetting::$landscapeTransport = function(string $url, array $arguments): ?string {
			$answer = $this->answer($arguments);
			return ($this->calls <= MapSetting::LANDSCAPE_TILES_MAX) ? NULL : $answer;
		};

		$this->assertEquals([], $this->play(), 'aucune structure en erreur');

		$this->assertEquals([$failing => 0, $last => MapSetting::LANDSCAPE_TILES_MAX], $this->countTiles([$failing, $last]), 'la structure d\'après est lue entière');
		$this->assertEquals("Tuiles en échec : 24\n", $this->output, 'la passe compte les échecs sans annoncer d\'arrêt');

	}

	/** Le service rend une tuile sur vingt-quatre : il répond, donc la nuit va au bout des trois structures. */
	public function testATileReadStartsTheCountAgain(): void {

		$structures = $this->createStructures(3, self::LARGE);
		$box = NULL;

		MapSetting::$landscapeTransport = function(string $url, array $arguments) use(&$box): ?string {
			$box ??= $arguments['BBOX'];
			return ($arguments['BBOX'] === $box) ? $this->answer($arguments) : NULL;
		};

		$this->assertEquals([], $this->play(), 'aucune structure en erreur');

		$this->assertEquals([1, 1, 1], array_values($this->countTiles($structures)), 'chaque structure a sa tuile lue');
		$this->assertEquals("Tuiles en échec : 69\n", $this->output, 'vingt-trois échecs par structure');

	}

	public function testANightWithoutFailureSaysNothing(): void {

		[$structure] = $this->createStructures(1, self::SMALL);

		$this->assertEquals([], $this->play(), 'aucune structure en erreur');

		$this->assertEquals([$structure => self::SMALL_TILES], $this->countTiles([$structure]), 'chaque tuile est lue');
		$this->assertEquals('', $this->output, 'rien à dire');

	}

	/** Joue la page de la passe et rend ce qu'elle journalise. */
	private function play(): array {

		$warnings = [];

		set_error_handler(function(int $level, string $message) use(&$warnings) {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			$thrown = $this->replayPage('map/cron/landscape', 'index', 'GET', new \user\User(), []);
		} finally {
			restore_error_handler();
		}

		$this->assertTrue($thrown instanceof \structure\ReplayWithoutActionException, 'la nuit va à son terme, arrêtée par '.substr($this->describeThrown($thrown), 0, 200));

		$this->output = ($thrown instanceof \structure\ReplayWithoutActionException) ? $thrown->output : '';

		return $warnings;

	}

	private function assertWarning(string $pass, int $structure, array $warnings): void {

		$this->assertEquals(1, count($warnings), 'une seule structure journalisée');
		$this->assertTrue(str_starts_with($warnings[0] ?? '', $pass.': structure '.$structure.': '), 'la structure en échec se nomme, sous '.$pass.', lu : '.substr($warnings[0] ?? 'rien', 0, 200));

	}

	/**
	 * Des structures ouvertes, chacune avec sa base et une parcelle tracée, sous une base commune qui ne porte qu'elles.
	 *
	 * @return int[]
	 */
	private function createStructures(int $count, array $coordinates): array {

		$model = \structure\StructureSetting::getDatabaseName(new \structure\Structure(['id' => \structure\FixtureLib::F1]));
		$common = \structure\Structure::model()->getDatabase();

		$this->createBase(self::STRUCTURE_COMMON, $common, [\structure\Structure::model()->getTable()]);

		\Database::addBase($this->bases[self::STRUCTURE_COMMON], \Database::getServerByBase($common));
		\Database::setPackage('structure', $this->bases[self::STRUCTURE_COMMON]);
		\ModuleModel::resetDatabases();

		$structures = range(self::STRUCTURE_COMMON + 1, self::STRUCTURE_COMMON + $count);

		foreach($structures as $id) {

			$eStructure = new \structure\Structure([
				'id' => $id,
				'name' => 'zztest paysage '.$id,
				'type' => \structure\Structure::PRODUCER,
				'status' => \structure\Structure::ACTIVE,
				'legalEmail' => 'zztest.paysage@example.org',
			]);

			// Par le modèle : StructureLib::create() poserait la base et tout ce qu'une structure neuve reçoit
			\structure\Structure::model()->insert($eStructure);

			$this->createBase($id, $model, [Zone::model()->getTable(), Landscape::model()->getTable()]);

			\structure\StructureLib::runInStructure($eStructure, FALSE, function() use($eStructure, $coordinates) {

				// Par le modèle : ZoneLib::create() poserait aussi son jardin. build() n'aurait vérifié que le contour et la surface
				$eZone = new Zone([
					'name' => 'Paysage',
					'structure' => $eStructure,
					'area' => 8000,
					'coordinates' => $coordinates,
					'createdBy' => new \user\User(['id' => $eStructure['id']]),
				]);

				Zone::model()->insert($eZone);

			});

		}

		return $structures;

	}

	private function createBase(int $id, string $model, array $tables): void {

		$this->bases[$id] = \structure\StructureSetting::getDatabaseName(new \structure\Structure(['id' => $id]));

		$base = $this->pdo->api->field($this->bases[$id]);

		// Un lancement tué laisse ses bases
		$this->pdo->exec('DROP DATABASE IF EXISTS '.$base);
		$this->pdo->exec('CREATE DATABASE '.$base);

		foreach($tables as $table) {
			$this->pdo->exec('CREATE TABLE '.$base.'.'.$this->pdo->api->field($table).' LIKE '.$this->pdo->api->field($model).'.'.$this->pdo->api->field($table));
		}

	}

	private function table(int $structure, string $table): string {
		return $this->pdo->api->field($this->bases[$structure]).'.'.$this->pdo->api->field($table);
	}

	/** La colonne des objets rétrécie : la base lit ses tuiles et refuse d'en écrire une. */
	private function refuseTiles(int $structure): void {
		$this->pdo->exec('ALTER TABLE '.$this->table($structure, Landscape::model()->getTable()).' MODIFY features VARBINARY(4) NULL');
	}

	/** Les tuiles lues de chaque structure, par identifiant */
	private function countTiles(array $structures): array {

		$tiles = [];

		foreach($structures as $structure) {
			$tiles[$structure] = (int)$this->pdo->selectUnique('SELECT COUNT(*) FROM '.$this->table($structure, Landscape::model()->getTable()).' WHERE features IS NOT NULL');
		}

		return $tiles;

	}

	/** Une maison de 6 m au milieu de l'emprise demandée, et rien dans les autres couches */
	private function answer(array $arguments): string {

		$this->calls++;

		[$south, $west, $north, $east] = array_map(floatval(...), array_slice(explode(',', $arguments['BBOX']), 0, 4));
		$at = fn(float $x, float $y): array => [$west + ($east - $west) * $x, $south + ($north - $south) * $y];

		return json_encode(['type' => 'FeatureCollection', 'features' => ($arguments['TYPENAMES'] === 'BDTOPO_V3:batiment') ? [[
			'type' => 'Feature',
			'geometry' => ['type' => 'Polygon', 'coordinates' => [[$at(.4, .4), $at(.6, .4), $at(.6, .6), $at(.4, .6), $at(.4, .4)]]],
			'properties' => ['nature' => 'Indifférenciée', 'etat_de_l_objet' => 'En service', 'hauteur' => 6],
		]] : []]);

	}

}
?>
