<?php
namespace util;

require_once __DIR__.'/PositionFixture.php';

/**
 * `PositionLib` : l'ordre qu'il écrit, l'envoi qu'il refuse, et le verrou qui empêche deux gestes simultanés de laisser
 * deux éléments au même rang.
 *
 * Tout s'écrit pour de bon, parce qu'une seconde connexion lit et écrit la même liste. Le décor appartient à une
 * formation qui n'existe pas, et se retire par ses identifiants même après un échec.
 *
 * Lancement : dev/test package=util file=Position
 */
class PositionTest extends \Test {

	/** Aucune formation ne porte cet identifiant, et la base n'a pas de clé étrangère. */
	const COURSE = 999999978;

	private \Collection $cChapter;
	private \learning\Chapter $eChapter;

	public function setUp(): void {

		$this->cChapter = new \Collection();
		$this->eChapter = $this->createChapter();

	}

	public function tearDown(): void {

		// Un cas interrompu laisse sa transaction ouverte, et le retrait du décor n'y serait jamais validé
		\ModuleModel::rollBackEverything();

		\learning\Lesson::model()->whereChapter('IN', $this->cChapter)->delete();
		\learning\Chapter::model()->delete($this->cChapter);

	}

	// ---- L'ordre

	public function testOrderIsWritten(): void {

		[$a, $b, $c] = $this->createLessons($this->eChapter, [0, 1, 2]);

		$eChapterOther = $this->createChapter();
		[$other] = $this->createLessons($eChapterOther, [5]);

		// Une rotation, dont l'ordre inverse donnerait d'autres rangs
		PositionFixture::updatePositions($this->eChapter, [$c, $a, $b]);
		$this->assertEquals([$a => 1, $b => 2, $c => 0], $this->getPositions($this->eChapter), 'chaque leçon prend le rang de sa place dans l\'envoi');

		PositionFromOneFixture::updatePositions($this->eChapter, ['x' => $c, 'y' => $a, 'z' => $b]);
		$this->assertEquals([$a => 2, $b => 3, $c => 1], $this->getPositions($this->eChapter), 'la première prend le premier rang de la liste, sans égard aux clés de l\'envoi');

		$this->assertEquals([$other => 5], $this->getPositions($eChapterOther), 'la liste voisine ne bouge pas');

	}

	public function testIncompleteListIsRefused(): void {

		[$a, $b, $c] = $this->createLessons($this->eChapter, [0, 1, 2]);
		[$other] = $this->createLessons($this->createChapter(), [0]);

		$this->assertRefused([], 'une liste vide');
		$this->assertRefused([$c, $b], 'une liste où manque une leçon');
		$this->assertRefused([$c, $b, $a, $other], 'une liste complète avec une leçon d\'un autre module en plus');
		$this->assertRefused([$c, $b, $other], 'une liste où une leçon d\'un autre module en remplace une');
		$this->assertRefused([$c, $b, $b], 'une liste où un doublon remplace une leçon');

		$fw = new \FailWatch();

		PositionFixture::updatePositions($this->eChapter, [$c, $b, $a]);

		$this->assertTrue($fw->ok(), 'la liste complète est acceptée');
		$this->assertEquals([$a => 2, $b => 1, $c => 0], $this->getPositions($this->eChapter), 'et s\'écrit');

	}

	public function testMalformedValueIsRefused(): void {

		[$a, $b, $c] = $this->createLessons($this->eChapter, [0, 1, 2]);

		$warnings = [];

		set_error_handler(function(int $code, string $message) use(&$warnings): bool {
			$warnings[] = $message;
			return TRUE;
		});

		try {
			$this->assertRefused([$c, $b, [$a]], 'une valeur imbriquée');
			$this->assertRefused([$c, $b, 'abc'], 'un texte');
			$this->assertRefused([$c, $b, NULL], 'une valeur nulle');
		} finally {
			restore_error_handler();
		}

		$this->assertEquals([], $warnings, 'aucune de ces valeurs ne lève d\'avertissement PHP');

	}

	public function testRefusalKeepsTheWritesOfTheCaller(): void {

		$this->createLessons($this->eChapter, [0, 1]);

		$fw = new \FailWatch();

		PositionFixture::inTransaction(function() {

			\learning\Chapter::model()->update($this->eChapter, ['name' => 'Écrit avant le refus']);
			PositionFixture::updatePositions($this->eChapter, []);

		});

		$this->assertTrue($fw->has('Lesson::positionsIncomplete'), 'l\'envoi est refusé');
		$this->assertEquals('Écrit avant le refus', \learning\Chapter::model()->whereId($this->eChapter)->getValue('name'), 'et ce que l\'appelant avait écrit reste écrit');

	}

	public function testMoveSwapsWithTheNearest(): void {

		// Une suppression a laissé vides les rangs 2 et 3
		[$a, $b, $c] = $this->createLessons($this->eChapter, [0, 1, 4]);

		$this->move($c, -1);
		$this->assertEquals([$a => 0, $b => 4, $c => 1], $this->getPositions($this->eChapter), 'monter échange avec la plus proche au-dessus, malgré les rangs vides');

		$this->move($a, 1);
		$this->assertEquals([$a => 1, $b => 4, $c => 0], $this->getPositions($this->eChapter), 'descendre échange avec la plus proche au-dessous');

		$this->move($c, -1);
		$this->move($b, 1);
		$this->assertEquals([$a => 1, $b => 4, $c => 0], $this->getPositions($this->eChapter), 'la première ne monte pas et la dernière ne descend pas');

		$this->move($a, 0);
		$this->move($a, 2);
		$this->assertEquals([$a => 1, $b => 4, $c => 0], $this->getPositions($this->eChapter), 'un déplacement ne se fait que d\'un cran');

	}

	/** À rang égal, la liste se lit par identifiant, et la plus proche au-dessus est la dernière créée. */
	public function testMoveAboveEqualRanks(): void {

		[$a, $b, $c] = $this->createLessons($this->eChapter, [0, 0, 1]);

		$this->move($c, -1);
		$this->assertEquals([$a => 0, $b => 1, $c => 0], $this->getPositions($this->eChapter), 'monter échange avec la dernière créée des deux leçons au même rang');

	}

	public function testMoveOfADeletedElement(): void {

		[$a, $b, $c] = $this->createLessons($this->eChapter, [0, 1, 2]);

		\learning\Lesson::model()->delete(new \learning\Lesson(['id' => $b]));

		$this->move($b, -1);
		$this->move($b, 1);

		$this->assertEquals([$a => 0, $c => 2], $this->getPositions($this->eChapter), 'déplacer une leçon supprimée entre-temps ne change pas les autres');

	}

	public function testRenumber(): void {

		// Deux leçons au même rang, un rang vide, et la dernière créée en tête
		[$a, $b, $c, $d] = $this->createLessons($this->eChapter, [3, 3, 7, 0]);

		PositionFixture::reorder($this->eChapter);
		$this->assertEquals([$a => 1, $b => 2, $c => 3, $d => 0], $this->getPositions($this->eChapter), 'les rangs se suivent dans l\'ordre d\'avant, la plus ancienne d\'abord à rang égal');

		PositionFromOneFixture::reorder($this->eChapter);
		$this->assertEquals([$a => 2, $b => 3, $c => 4, $d => 1], $this->getPositions($this->eChapter), 'et partent du premier rang de la liste');

	}

	public function testAddedLast(): void {

		$eChapterOther = $this->createChapter();

		PositionFixture::create($this->getLesson($this->eChapter));
		PositionFixture::create($this->getLesson($this->eChapter));

		PositionFromOneFixture::create($this->getLesson($eChapterOther));
		PositionFromOneFixture::create($this->getLesson($eChapterOther));

		$this->assertEquals([0, 1], array_values($this->getPositions($this->eChapter)), 'une leçon s\'ajoute en dernier');
		$this->assertEquals([1, 2], array_values($this->getPositions($eChapterOther)), 'à partir du premier rang de la liste');

	}

	// ---- Le verrou

	public function testEveryGestureStartsWithTheLock(): void {

		[$a, $b] = $this->createLessons($this->eChapter, [0, 1]);

		foreach([
			'le rangement' => fn() => PositionFixture::updatePositions($this->eChapter, [$b, $a]),
			'le déplacement' => fn() => $this->move($b, 1),
			'la renumérotation' => fn() => PositionFixture::reorder($this->eChapter),
			'l\'ajout' => fn() => PositionFixture::create($this->getLesson($this->eChapter)),
		] as $gesture => $run) {
			$this->assertEquals(0, $this->findLock(\Database::capture($run), $this->eChapter), $gesture.' commence par prendre la ligne du module');
		}

	}

	/** Hors transaction, le verrou tomberait à la fin de son instruction, et le geste suivant lirait les mêmes rangs. */
	public function testOutsideATransactionIsRefused(): void {

		$this->assertFalse(\learning\Lesson::model()->inTransaction(), 'aucune transaction n\'est ouverte, pas même par le test');

		foreach([PositionFixture::class, PositionByRowsFixture::class] as $fixture) {

			try {
				$fixture::getNext($this->eChapter);
				$this->assertFail($fixture.' donne un rang sans tenir la liste');
			} catch(\Exception $e) {
				$this->assertTrue(str_contains($e->getMessage(), 'called outside a transaction'), $fixture.' lève : '.$e->getMessage());
			}

		}

	}

	public function testOtherConnectionWaits(): void {

		[$a, $b] = $this->createLessons($this->eChapter, [0, 1]);

		$lock = 'UPDATE '.$this->getTable(\learning\Chapter::model()).' SET name = name WHERE id = '.$this->eChapter['id'];

		PositionFixture::inTransaction(function() use($a, $b, $lock) {

			PositionFixture::updatePositions($this->eChapter, [$b, $a]);

			$this->assertTrue($this->isWaiting($lock), 'une autre connexion attend le module tant que la transaction est ouverte');

		});

		$this->assertFalse($this->isWaiting($lock), 'et le prend une fois la transaction validée');

	}

	public function testListWithoutParentIsHeldByItsRows(): void {

		[$a] = $this->createLessons($this->eChapter, [0, 1]);

		$update = 'UPDATE '.$this->getTable(\learning\Lesson::model()).' SET name = name WHERE id = '.$a;
		$insert = $this->getInsert($this->eChapter, 9);

		PositionFixture::inTransaction(function() use($update, $insert) {

			PositionByRowsFixture::create($this->getLesson($this->eChapter));

			$this->assertTrue($this->isWaiting($update), 'une autre connexion attend une leçon que l\'ajout n\'écrit pas');
			$this->assertTrue($this->isWaiting($insert), 'et ne peut pas en ajouter une');

		});

		$this->assertFalse($this->isWaiting($update), 'la leçon se prend une fois la transaction validée');
		$this->assertFalse($this->isWaiting($insert), 'et une autre s\'ajoute');

	}

	/** Le premier élément d'une liste et celui de la liste voisine s'insèrent dans le même intervalle de l'index. */
	public function testFirstElementsOfTwoLists(): void {

		$insert = $this->getInsert($this->createChapter(), 0);

		PositionFixture::inTransaction(function() use($insert) {

			PositionFixture::create($this->getLesson($this->eChapter));

			$this->assertFalse($this->isWaiting($insert), 'le premier ajout d\'une liste n\'arrête pas celui de la liste voisine');

		});

	}

	// ---- L'instantané : l'appelant a déjà lu la liste quand une autre connexion la change

	public function testMoveStartsFromTheCommittedRanks(): void {

		[$a, $b, $c] = $this->createLessons($this->eChapter, [0, 1, 2]);

		$this->playAfterCommit(
			'UPDATE '.$this->getTable(\learning\Lesson::model()).' SET position = 3 - position WHERE id IN ('.$b.', '.$c.')',
			fn() => $this->move($b, -1)
		);

		// L'autre connexion a échangé B et C : lue au rang 1, B aurait pris la place de A, et C serait restée au rang 1
		$this->assertEquals([$a => 0, $b => 1, $c => 2], $this->getPositions($this->eChapter), 'le déplacement part des rangs validés');

	}

	public function testOrderIsCheckedOnTheCommittedList(): void {

		[$a, $b] = $this->createLessons($this->eChapter, [0, 1]);

		$fw = new \FailWatch();

		$this->playAfterCommit(
			$this->getInsert($this->eChapter, 2),
			fn() => PositionFixture::updatePositions($this->eChapter, [$b, $a])
		);

		$this->assertTrue($fw->has('Lesson::positionsIncomplete'), 'la leçon ajoutée entre-temps manque à l\'envoi');
		$this->assertEquals([0, 1, 2], array_values($this->getPositions($this->eChapter)), 'et rien ne s\'écrit');

	}

	public function testRenumberStartsFromTheCommittedList(): void {

		[$a, $b, $c] = $this->createLessons($this->eChapter, [0, 1, 2]);

		$this->playAfterCommit(
			'DELETE FROM '.$this->getTable(\learning\Lesson::model()).' WHERE id = '.$b,
			fn() => PositionFixture::reorder($this->eChapter)
		);

		$this->assertEquals([$a => 0, $c => 1], $this->getPositions($this->eChapter), 'la leçon supprimée entre-temps ne laisse pas de rang vide');

	}

	// ---- Décor

	/** Écrit sans `ChapterLib`, qui daterait la formation, et sans `build()`, qui contrôlerait un nom saisi : le décor n'a ni l'une ni l'autre. */
	private function createChapter(): \learning\Chapter {

		$eChapter = new \learning\Chapter([
			'course' => new \learning\Course(['id' => self::COURSE]),
			'name' => 'Position',
			'position' => 0
		]);

		\learning\Chapter::model()->insert($eChapter);

		$this->cChapter[] = $eChapter;

		return $eChapter;

	}

	/**
	 * Les identifiants de leçons créées aux rangs `$positions`, écrits tels quels : `build()` et le trait refuseraient les
	 * rangs égaux ou vides que ces cas demandent.
	 */
	private function createLessons(\learning\Chapter $eChapter, array $positions): array {

		$ids = [];

		foreach($positions as $position) {

			$eLesson = $this->getLesson($eChapter);
			$eLesson['position'] = $position;

			\learning\Lesson::model()->insert($eLesson);

			$ids[] = $eLesson['id'];

		}

		return $ids;

	}

	private function getLesson(\learning\Chapter $eChapter): \learning\Lesson {

		return new \learning\Lesson([
			'course' => new \learning\Course(['id' => self::COURSE]),
			'chapter' => $eChapter,
			'name' => 'Position'
		]);

	}

	private function move(int $id, int $increment): void {
		PositionFixture::incrementPosition(new \learning\Lesson(['id' => $id, 'chapter' => $this->eChapter]), $increment);
	}

	/** Les rangs relus en base, par identifiant de leçon. */
	private function getPositions(\learning\Chapter $eChapter): array {

		return \learning\Lesson::model()
			->select(['id', 'position'])
			->whereChapter($eChapter)
			->sort(['id' => SORT_ASC])
			->getCollection()
			->getColumn('position', 'id');

	}

	private function assertRefused(array $ids, string $case): void {

		$positions = $this->getPositions($this->eChapter);

		$fw = new \FailWatch();

		PositionFixture::updatePositions($this->eChapter, $ids);

		$this->assertTrue($fw->has('Lesson::positionsIncomplete'), $case.' est refusée');
		$this->assertEquals($positions, $this->getPositions($this->eChapter), $case.' ne change aucun rang');
		$this->assertFalse(\learning\Lesson::model()->inTransaction(), $case.' ne laisse pas de transaction ouverte');

	}

	// ---- L'autre connexion

	/** Joue `$run` dans la transaction d'un appelant qui a lu la liste avant qu'une autre connexion valide `$sql`. */
	private function playAfterCommit(string $sql, \Closure $run): void {

		PositionFixture::inTransaction(function() use($sql, $run) {

			$this->getPositions($this->eChapter);

			new \Database('learning')->exec($sql);

			$run();

		});

	}

	/** Si une autre connexion attend un verrou pour jouer `$sql`. Sans verrou, `$sql` s'écrit, et se retire avec le décor. */
	private function isWaiting(string $sql): bool {

		$database = new \Database('learning');
		$database->exec('SET SESSION innodb_lock_wait_timeout = 1');

		try {

			$database->exec($sql);

			return FALSE;

		} catch(\QueryDatabaseException $e) {

			if(str_contains($e->getMessage(), 'Lock wait timeout exceeded') === FALSE) {
				throw $e;
			}

			return TRUE;

		}

	}

	private function getInsert(\learning\Chapter $eChapter, int $position): string {
		return 'INSERT INTO '.$this->getTable(\learning\Lesson::model()).' (course, chapter, name, position, createdAt, updatedAt) VALUES ('.self::COURSE.', '.$eChapter['id'].', \'Position\', '.$position.', NOW(), NOW())';
	}

	private function getTable(\ModuleModel $m): string {
		return '`'.$m->getDatabase().'`.`'.$m->getTable().'`';
	}

}
?>
