<?php
namespace dev;

/**
 * Un fichier déposé par `\storage\DriverLib` part avec la transaction du test qui l'a créé, et lui seul.
 *
 * Chaque cas joue `setUp()` et `tearDown()` d'une sonde comme le lanceur le fait, sur un stockage qui lui est propre :
 * aucun fichier de la dev n'est lu, écrit ni retiré.
 *
 * Le fichier que le code éprouvé dépose dans sa propre transaction, puis annule, est joué par `TransactionCheckTest`,
 * dont une sonde ouvre cette transaction.
 *
 * Lancement : dev/test package=dev file=TransactionStorage
 */
class TransactionStorageTest extends \Test {

	/** Les méthodes publiques du pilote qui n'écrivent aucun fichier. Toute autre se joue dans `getWrites()`. */
	const WITHOUT_WRITE = ['startTracking', 'stopTracking', 'getFileResource', 'getMetadata', 'delete', 'getFileName', 'directory'];

	private string $basePath = '';
	private string $directory = '';

	public function setUp(): void {

		$this->basePath = \storage\StorageSetting::$basePath;
		$this->directory = sys_get_temp_dir().'/otf-test-transaction-storage-'.bin2hex(random_bytes(8));

		mkdir($this->directory.'/essai', 0700, TRUE);

		\storage\StorageSetting::$basePath = $this->directory;

	}

	public function tearDown(): void {

		\user\User::model()->closeTestTransaction();
		\storage\DriverLib::stopTracking(delete: FALSE);

		\storage\StorageSetting::$basePath = $this->basePath;

		remove_tree($this->directory);

	}

	public function testANewFileLeavesWithTheTransaction(): void {

		foreach($this->getWrites() as $name => $write) {

			$probe = $this->getProbe();

			$probe->setUp();

			$file = $write('neuf-'.$name);

			$this->assertTrue(is_file($file), 'témoin : '.$name.'() écrit le fichier');

			$write('neuf-'.$name);

			$probe->tearDown();

			$this->assertFalse(is_file($file), 'le fichier de '.$name.'(), écrit puis réécrit, est resté');

		}

		$this->assertEquals([], $this->getFiles());

	}

	/** Une écriture ajoutée au pilote sans être suivie laisserait ses fichiers, et aucun autre cas ne la jouerait. */
	public function testEveryWriteOfTheDriverIsPlayed(): void {

		$methods = array_map(
			fn(\ReflectionMethod $method) => $method->getName(),
			new \ReflectionClass(\storage\DriverLib::class)->getMethods(\ReflectionMethod::IS_PUBLIC)
		);

		$declared = array_merge(self::WITHOUT_WRITE, array_keys($this->getWrites()));

		$this->assertEquals([], array_values(array_diff($methods, $declared)), 'méthode du pilote : si elle écrit un fichier, appeler self::track() avant l\'écriture et la jouer dans getWrites(), sinon la déclarer dans WITHOUT_WRITE : '.implode(', ', array_diff($methods, $declared)));
		$this->assertEquals([], array_values(array_diff($declared, $methods)), 'méthode qui n\'est plus au pilote, à retirer d\'ici : '.implode(', ', array_diff($declared, $methods)));

	}

	public function testAFileAlreadyThereStays(): void {

		file_put_contents($this->getPath('voisin'), 'contenu du voisin');

		foreach($this->getWrites() as $name => $write) {

			$file = $write('ancien-'.$name);
			file_put_contents($file, 'contenu d\'avant');

			$probe = $this->getProbe();

			$probe->setUp();
			$write('ancien-'.$name);
			$probe->tearDown();

			$this->assertTrue(is_file($file), 'le fichier que '.$name.'() réécrit était là avant la méthode, il a été retiré');
			$this->assertFalse(file_get_contents($file) === 'contenu d\'avant', 'témoin : '.$name.'() l\'a bien réécrit');

		}

		$this->assertEquals('contenu du voisin', file_get_contents($this->getPath('voisin')), 'un fichier que la méthode n\'écrit pas ne bouge pas');

	}

	/** Un commit implicite a validé la ligne qui cite le fichier. La validation de la connexion seule laisse la pile en place, comme une instruction DDL. */
	public function testAFileOfACommittedTransactionStays(): void {

		$probe = $this->getProbe();

		$probe->setUp();
		$this->send('valide');
		\user\User::model()->pdo()->commit();
		$probe->tearDown();

		$this->assertEquals(1, $probe->getKo(), 'prémisse : tearDown() a vu la transaction validée');
		$this->assertEquals(['valide'], $this->getFiles());

	}

	/** La transaction rouverte après le geste est saine : seul le geste a vu que la précédente était validée. */
	public function testAFileOfACommittedTransactionStaysOnceReopened(): void {

		$probe = $this->getProbe();

		$probe->setUp();
		$this->send('valide');
		\user\User::model()->pdo()->commit();
		$probe->playOutside(fn() => NULL);

		$this->assertEquals(1, $probe->getKo(), 'prémisse : le geste a nommé la transaction validée');

		$this->send('apres');
		$probe->tearDown();

		$this->assertEquals(1, $probe->getKo(), 'prémisse : tearDown() trouve une transaction de test ouverte');
		$this->assertEquals(['valide'], $this->getFiles(), 'seul reste celui dont la ligne est validée');

	}

	/** Une classe `CLOSED_BY_TEST` ferme la transaction puis écrit pour de bon, et retire elle-même ses lignes et leurs fichiers. */
	public function testAFileOfAClosedTransactionStays(): void {

		$probe = $this->getProbe();

		$probe->setUp();
		$this->send('avant');
		\user\User::model()->closeTestTransaction();
		$this->send('apres');
		$probe->tearDown();

		$this->assertEquals(1, $probe->getKo(), 'prémisse : tearDown() a vu la transaction fermée');
		$this->assertEquals(['apres', 'avant'], $this->getFiles());

	}

	public function testAFileWrittenOutsideTheTransactionStays(): void {

		$probe = $this->getProbe();

		$probe->setUp();
		$this->send('avant');
		$this->send('meme');
		$probe->playOutside(function() {
			$this->send('dehors');
			$this->send('meme');
		});
		$this->send('apres');

		$this->assertEquals(['apres', 'avant', 'dehors', 'meme'], $this->getFiles(), 'témoin : les quatre sont écrits');

		$probe->tearDown();

		$this->assertEquals(0, $probe->getKo(), 'prémisse : tearDown() trouve la transaction du test');
		$this->assertEquals(['dehors', 'meme'], $this->getFiles(), 'seuls restent ceux qu\'une ligne validée cite, réécrit compris');

	}

	/** Le fichier n'est plus là quand le geste l'écrit : il se crée, cette fois hors de la transaction. */
	public function testAFileRemovedThenWrittenOutsideTheTransactionStays(): void {

		$probe = $this->getProbe();

		$probe->setUp();
		$this->send('retire');
		\storage\DriverLib::delete('essai/retire');
		$probe->playOutside(fn() => $this->send('retire'));
		$probe->tearDown();

		$this->assertEquals(0, $probe->getKo(), 'prémisse : tearDown() trouve la transaction du test');
		$this->assertEquals(['retire'], $this->getFiles());

	}

	/** Hors d'un test, le pilote ne note rien. Joué sans la transaction, dont la condition écarterait déjà ces fichiers. */
	public function testTheDriverTracksOnlyBetweenStartAndStop(): void {

		$this->send('jamais');
		\storage\DriverLib::stopTracking(delete: TRUE);

		\storage\DriverLib::startTracking(fn() => TRUE);
		$this->send('garde');
		\storage\DriverLib::stopTracking(delete: FALSE);

		$this->send('eteint');
		\storage\DriverLib::stopTracking(delete: TRUE);

		$this->assertEquals(['eteint', 'garde', 'jamais'], $this->getFiles());

		\storage\DriverLib::startTracking(fn() => TRUE);
		$this->send('suivi');
		\storage\DriverLib::stopTracking(delete: TRUE);

		$this->assertEquals(['eteint', 'garde', 'jamais'], $this->getFiles(), 'témoin : un fichier suivi part');

	}

	/** Le même chemin relatif, dans un autre stockage, est le fichier de quelqu'un d'autre. */
	public function testAFileLeavesFromTheStorageItWasWrittenIn(): void {

		$probe = $this->getProbe();
		$probe->setUp();
		$this->send('deplace');

		$other = $this->directory.'/autre';
		mkdir($other.'/essai', 0700, TRUE);
		file_put_contents($other.'/essai/deplace', 'fichier d\'un autre stockage');

		\storage\StorageSetting::$basePath = $other;
		$probe->tearDown();
		\storage\StorageSetting::$basePath = $this->directory;

		$this->assertTrue(is_file($other.'/essai/deplace'));
		$this->assertEquals([], $this->getFiles());

	}

	public function testAFileTheMethodRemovesRaisesNothing(): void {

		$errors = [];
		$probe = $this->getProbe();

		set_error_handler(function(int $code, string $message) use(&$errors): bool {
			$errors[] = $message;
			return TRUE;
		});

		try {

			$probe->setUp();
			$this->send('pilote');
			$this->send('direct');
			$this->send('laisse');

			\storage\DriverLib::delete('essai/pilote');
			unlink($this->getPath('direct'));

			$probe->tearDown();

		} finally {
			restore_error_handler();
		}

		$this->assertEquals([], $errors);
		$this->assertEquals([], $this->getFiles(), 'le troisième part quand même');

	}

	/** Le lanceur appelle `tearDown()` même quand `setUp()` lève : le décor déjà déposé part avec la transaction. */
	public function testASetUpThatRaisesLeavesNoFile(): void {

		$probe = $this->getProbe(function() {
			$this->send('decor');
			throw new \Exception('décor refusé');
		});

		$this->assertEquals('décor refusé', $this->raise($probe->setUp(...)));
		$this->assertEquals(['decor'], $this->getFiles(), 'témoin : le décor est écrit');

		$probe->tearDown();

		$this->assertEquals([], $this->getFiles());

	}

	/**
	 * Un `tearDown()` arrêté avant celui de `TransactionTest` laisse la transaction ouverte, et la méthode suivante
	 * échoue à ouvrir la sienne : elle ferme le suivi sans retirer ce que la précédente a déposé.
	 */
	public function testAFailedOpeningLeavesTheFilesOfThePreviousMethod(): void {

		$probe = $this->getProbe();

		$probe->setUp();
		$this->send('precedente');

		$this->assertTrue(str_contains($this->raise($probe->setUp(...)), 'transaction already open'), 'prémisse : la seconde méthode n\'ouvre pas');

		$probe->tearDown();

		$this->assertEquals(['precedente'], $this->getFiles());

		$probe->setUp();
		$this->send('suivante');
		$probe->tearDown();

		$this->assertEquals(['precedente'], $this->getFiles(), 'la méthode d\'après ne retire que le sien');

	}

	public function testAReplayedMethodStartsWithoutTheFilesOfTheFirstAttempt(): void {

		$counters = TestLib::getCounters();
		$seen = [];

		$probe = $this->getProbe(played: function(int $try) use(&$seen) {

			$seen[] = $this->getFiles();
			$this->send('essai-'.$try);

			if($try === 1) {
				throw new \DeadLockException('Interblocage voulu');
			}

		});

		// Les interblocages voulus ici n'entrent pas au journal du poste
		TestLib::$deadlockLog = '/dev/null';

		ob_start();

		try {
			new \ReflectionMethod(TestLib::class, 'play')->invoke(NULL, $probe, 'testProbe');
		} finally {
			TestLib::$deadlockLog = NULL;
			ob_end_clean();
			TestLib::setCounters($counters);
		}

		$this->assertEquals([[], []], $seen, 'la méthode se joue deux fois, et la seconde ne trouve pas le fichier de la première');
		$this->assertEquals([], $this->getFiles());
		$this->assertEquals(0, $probe->getKo());

	}

	/**
	 * Les écritures du pilote : chacune prend un nom et rend le chemin absolu du fichier qu'elle écrit.
	 *
	 * @return array<string, \Closure>
	 */
	private function getWrites(): array {

		$image = new \Imagick();
		$image->newImage(2, 2, new \ImagickPixel('red'));
		$image->setImageFormat('gif');

		$sequence = clone $image;
		$sequence->addImage(clone $image);

		file_put_contents($this->directory.'/source', 'source');

		return [
			'sendResource' => function(string $name) use($image): string {
				\storage\DriverLib::sendResource($image, 'essai/'.$name);
				return $this->getPath($name);
			},
			'sendSequence' => function(string $name) use($sequence): string {
				\storage\DriverLib::sendSequence($sequence, 'essai/'.$name);
				return $this->getPath($name);
			},
			'sendBinary' => $this->send(...),
			'saveMetadata' => function(string $name): string {
				\storage\DriverLib::saveMetadata('essai/'.$name, ['width' => 2]);
				return $this->getPath($name.'.txt');
			},
			'copy' => function(string $name): string {
				\storage\DriverLib::copy('source', 'essai/'.$name);
				return $this->getPath($name);
			},
		];

	}

	private function send(string $name): string {

		\storage\DriverLib::sendBinary('contenu', 'essai/'.$name);

		return $this->getPath($name);

	}

	private function getPath(string $name): string {
		return $this->directory.'/essai/'.$name;
	}

	/** Les fichiers du stockage du cas, dans l'ordre alphabétique. */
	private function getFiles(): array {
		return array_map(basename(...), glob($this->directory.'/essai/*'));
	}

	private function raise(\Closure $gesture): string {

		try {
			$gesture();
		} catch(\Exception $e) {
			return $e->getMessage();
		}

		return '';

	}

	private function getProbe(?\Closure $decor = NULL, ?\Closure $played = NULL): TransactionStorageProbe {

		$probe = new TransactionStorageProbe($decor, $played);
		$probe->setTestMethod('testProbe');

		// Connecte le serveur avant le premier relevé
		\user\User::model()->pdo();

		return $probe;

	}

}

class TransactionStorageProbe extends TransactionTest {

	/** Un refus de `tearDown()` ou de `outsideTestTransaction()` se compte sur la sonde, sans avertissement ni journal. */
	const STRICT = TRUE;

	private int $tries = 0;

	public function __construct(
		private readonly ?\Closure $decor,
		private readonly ?\Closure $played,
	) {
	}

	protected function getTransactionModel(): \ModuleModel {
		return \user\User::model();
	}

	public function setUp(): void {

		parent::setUp();

		if($this->decor !== NULL) {
			($this->decor)();
		}

	}

	public function testProbe(): void {
		($this->played)(++$this->tries);
	}

	public function playOutside(\Closure $gesture): mixed {
		return $this->outsideTestTransaction($gesture);
	}

}
?>
