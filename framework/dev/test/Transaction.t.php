<?php
namespace dev;

/**
 * Base des tests qui tournent dans une transaction annulée après chaque méthode.
 *
 * Le code éprouvé valide et annule ses propres transactions dans celle du test
 * (`ModuleModel::openTestTransaction()`) : son `rollBack()` défait ce qu'il a écrit et laisse le décor
 * de la méthode, que `tearDown()` annule avec le reste.
 *
 * Une méthode qui a besoin d'une base validée, lue par une seconde connexion ou par un second
 * processus, joue le geste par `outsideTestTransaction()`, ou ferme la transaction pour de bon par
 * `closeTestTransaction()`, ce que sa classe déclare par `CLOSED_BY_TEST`. Elle efface elle-même ce
 * qu'elle a écrit.
 *
 * `tearDown()` vérifie que la transaction ouverte par `setUp()` est encore celle qu'il annule, et
 * nomme ce qu'il trouve à la place. Il ne répare rien : ce qu'un commit implicite a écrit reste écrit.
 * `outsideTestTransaction()` le vérifie aussi avant de la fermer, `tearDown()` ne voyant que celle qu'elle rouvre.
 *
 * Le contrôle lit la pile du cadriciel et la connexion, parce qu'aucune des deux ne suffit : une
 * instruction DDL valide la transaction de la connexion sans toucher à la pile.
 *
 * Un fichier que la méthode dépose par `\storage\DriverLib` suit les lignes qui le citent. Créé dans la
 * transaction du test, `tearDown()` le retire après elle, sans que la méthode ait rien à écrire. Il reste
 * quand ces lignes sont restées ou ont pu rester : écrit ou réécrit hors de la transaction, ou transaction que
 * `tearDown()` ou `outsideTestTransaction()` trouve fermée, validée ou doublée d'une autre sur un second serveur,
 * classe `CLOSED_BY_TEST` comprise.
 *
 * Un fichier déjà là reste, même réécrit. Si la méthode le retire avant de le réécrire, elle le crée, et il part.
 * Ce qu'un second processus écrit n'est pas suivi : la méthode qui le lance le retire. Une transaction validée
 * par un commit implicite, puis fermée et rouverte à la main, ne se distingue plus d'une transaction annulée :
 * les fichiers déposés avant partent, leurs lignes restent.
 *
 * Chaque méthode a son propre cache Redis, vide au départ (`isolateCache()`). Ce qui ne s'y range que hors d'une
 * transaction se range dans `fillCache()`. La méthode qui éprouve un autre cache pose son préfixe après `parent::setUp()`.
 *
 * Abstraite, donc ignorée par `TestLib::run()`.
 */
abstract class TransactionTest extends \Test {

	/**
	 * Un refus est un avertissement tant que la constante vaut FALSE, un échec ensuite.
	 * L'argument strict=1 de dev/test vaut TRUE pour le lancement.
	 */
	const STRICT = FALSE;

	/**
	 * À passer à TRUE dans une classe dont les tests ferment eux-mêmes la transaction, parce que
	 * c'est ce qu'ils éprouvent. Compté par TransactionSentinel.
	 */
	const CLOSED_BY_TEST = FALSE;

	const CLOSED = 'closed';
	const NESTED = 'nested';
	const IMPLICIT_COMMIT = 'implicit-commit';
	const FOREIGN = 'foreign';

	private string $server = '';

	/** Un geste a été joué hors de la transaction, et ce qu'il a validé reste en base. */
	private bool $leftTransaction = FALSE;

	/** Le préfixe du cache trouvé par `setUp()`, que `tearDown()` rend. */
	private ?string $cachePrefix = NULL;

	/** Ce qui distingue les clés de ce processus, puis celles de chaque méthode. */
	private static string $cacheRun = '';
	private static int $cacheRank = 0;

	abstract protected function getTransactionModel(): \ModuleModel;

	public function setUp(): void {

		$states = \ModuleModel::getTransactionStates();

		// Avant l'ouverture, qui lève sur une transaction laissée ouverte par la méthode précédente : les fichiers de
		// celle-ci sont alors oubliés, et non retirés par la méthode qui la suit
		$this->startTrackingFiles();

		$this->isolateCache();
		$this->fillCache();

		$this->getTransactionModel()->openTestTransaction();

		$this->server = self::getOpenedServer($states, \ModuleModel::getTransactionStates());
		$this->leftTransaction = FALSE;

	}

	public function tearDown(): void {

		// Appelé au milieu d'une méthode, il effacerait avec la transaction l'interblocage que le code éprouvé a avalé
		$deadlock = TestLib::getSwallowedDeadlock($this);

		if($deadlock !== NULL) {
			throw $deadlock;
		}

		$undone = self::isReplayable($this->server);

		$this->refuseTransactions();

		$this->server = '';

		$this->getTransactionModel()->closeTestTransaction();

		\storage\DriverLib::stopTracking(delete: $undone);

		if($this->cachePrefix !== NULL) {
			\RedisCache::setPrefix($this->cachePrefix);
			$this->cachePrefix = NULL;
		}

	}

	/**
	 * Le geste hors de la transaction du test, comme une page ou une tâche le joue, puis la transaction rouverte pour la
	 * suite. Ce que la méthode a écrit avant lui est défait, et ce qu'il valide reste en base : la méthode ne se rejoue
	 * plus après un interblocage.
	 */
	protected function outsideTestTransaction(\Closure $gesture): mixed {

		$this->checkTestTransaction();

		// Des lignes ont pu être validées, ce que tearDown() ne verra plus sous la transaction rouverte : les fichiers restent
		if(self::isReplayable($this->server) === FALSE) {
			$this->startTrackingFiles();
		}

		$this->refuseTransactions();

		$this->leftTransaction = TRUE;
		$this->getTransactionModel()->closeTestTransaction();

		try {

			$result = $gesture();

			$this->assertFalse($this->getTransactionModel()->inTransaction(), 'le geste rend la main en laissant sa transaction ouverte');

			return $result;

		} finally {
			// Un geste qui lève au milieu de ses écritures laisse sa transaction ouverte
			$this->getTransactionModel()->closeTestTransaction();
			$this->getTransactionModel()->openTestTransaction();
		}

	}

	#[\Override]
	public function canReplay(): bool {
		return ($this->leftTransaction === FALSE and self::isReplayable($this->server));
	}

	/**
	 * La connexion refuse toute requête tant que la transaction interbloquée n'est pas annulée, et des classes en font
	 * une dans leur tearDown() avant d'appeler celui-ci : il lèverait, et la transaction resterait ouverte pour les
	 * méthodes suivantes.
	 *
	 * Une méthode qui provoque elle-même un interblocage dans la transaction du test l'appelle aussi, une fois
	 * l'exception reçue : le lanceur la rejouerait sinon.
	 */
	#[\Override]
	public function recoverFromDeadlock(): bool {

		self::renewTestTransaction($this->getTransactionModel(), $this->server);

		return TRUE;

	}

	#[\Override]
	public function checkTestTransaction(): void {
		$this->getTransactionModel()->checkTestTransaction();
	}

	/**
	 * Annule la transaction que setUp() a ouverte sur le serveur `$opened`, et en ouvre une neuve.
	 */
	public static function renewTestTransaction(\ModuleModel $mTransaction, string $opened): void {

		$state = \ModuleModel::getTransactionStates()[$opened] ?? NULL;

		// Un commit implicite n'a rien laissé à annuler : l'état reste tel quel, pour que tearDown() le nomme
		if($state !== NULL and $state['test'] and $state['connection'] === FALSE) {
			return;
		}

		$mTransaction->closeTestTransaction();

		// Une méthode qui a fermé la sienne écrit pour de bon : ce que tearDown() range alors ne doit pas s'annuler
		if($state !== NULL and $state['test']) {
			$mTransaction->openTestTransaction();
		}

	}

	/** Une transaction encore ouverte et elle seule : fermée, validée ou doublée d'une autre, elle laisse des écritures. */
	public static function isReplayable(string $opened): bool {

		if($opened === '') {
			return FALSE;
		}

		foreach(self::getRefusals(\ModuleModel::getTransactionStates(), $opened) as [, $refusal]) {
			if($refusal !== self::NESTED) {
				return FALSE;
			}
		}

		return TRUE;

	}

	public static function getOpenedServer(array $before, array $after): string {

		foreach($after as $server => $state) {

			if($state['stack'] === ($before[$server]['stack'] ?? 0) + 1) {
				return $server;
			}

		}

		return '';

	}

	/**
	 * @return array<int, array{0: string, 1: string}> Le serveur et le refus
	 */
	public static function getRefusals(array $states, string $opened): array {

		$refusals = [];

		foreach($states as $server => $state) {

			if($server === $opened) {

				if($state['test'] === FALSE) {
					$refusals[] = [$server, self::CLOSED];
				} else if($state['connection'] === FALSE) {
					$refusals[] = [$server, self::IMPLICIT_COMMIT];
				} else if($state['stack'] > $state['base']) {
					$refusals[] = [$server, self::NESTED];
				}

			} else if($state['stack'] > 0 or $state['connection']) {
				$refusals[] = [$server, self::FOREIGN];
			}

		}

		return $refusals;

	}

	/**
	 * Donne à la méthode un cache vide, que ni les autres tests ni les pages de la dev ne lisent : une valeur mise en
	 * cache sous la transaction du test vient de lignes que `tearDown()` défait, et celle qu'un voisin y range ne les
	 * connait pas. Un second processus lancé par le test garde le cache commun.
	 */
	private function isolateCache(): void {

		if(self::$cacheRun === '') {

			self::$cacheRun = uniqid('test-', TRUE);

			register_shutdown_function(self::deleteCache(...));

		}

		// Encore là quand tearDown() a levé avant de le rendre
		$this->cachePrefix ??= \RedisCache::getPrefix();

		\RedisCache::setPrefix($this->cachePrefix.self::$cacheRun.'-'.(++self::$cacheRank).':');

	}

	/**
	 * Ce que la méthode doit trouver dans son cache, lu avant l'ouverture de sa transaction : une valeur que le produit
	 * ne range pas dans une transaction, comme les rôles (`\structure\RoleLib::deferred()`), se relirait en base à chaque
	 * lecture, et la méthode compterait des requêtes que la page ne fait pas quand son cache est rempli. Rien n'y écrit en
	 * base : `tearDown()` ne le déferait pas.
	 */
	protected function fillCache(): void {
	}

	/** En une fois à la fin du processus : Redis relit toutes ses clés à chaque recherche. */
	private static function deleteCache(): void {

		\RedisCache::setPrefix('');

		$client = \Cache::redis()->getClient();
		$keys = array_filter($client->keys('*test-*'), self::isCacheOver(...));

		if($keys !== []) {
			$client->del(...$keys);
		}

	}

	/** Une clé de ce processus, ou d'un autre lancé la veille ou avant, que rien n'a effacée s'il a été tué. */
	private static function isCacheOver(string $key): bool {

		if(preg_match('/test-([0-9a-f]{8})[0-9a-f]{5}\d\.\d{8}(?=-\d+:)/', $key, $matches) !== 1) {
			return FALSE;
		}

		// uniqid() commence par la seconde de l'horloge de la machine, en hexadécimal
		$start = hexdec(substr(self::$cacheRun, strlen('test-'), 8));

		return ($matches[0] === self::$cacheRun or hexdec($matches[1]) < $start - 86400);

	}

	/** Suit les fichiers déposés sous la transaction du test, et oublie ceux qui l'étaient déjà. */
	private function startTrackingFiles(): void {
		\storage\DriverLib::startTracking(fn() => self::isReplayable($this->server));
	}

	protected function getLogPath(): string {
		return sys_get_temp_dir().'/lime-test-transaction.log';
	}

	protected function isStrict(): bool {
		return (static::STRICT or GET('strict', 'bool'));
	}

	/** Appelée aussi par `ApiWriteTourTest::restartTransaction()`, qui reprend la transaction du test entre deux appels. */
	protected function refuseTransactions(): void {

		// tearDown() tourne aussi quand setUp() a levé avant d'ouvrir : il n'y a alors rien à vérifier.
		if($this->server === '') {
			return;
		}

		foreach(self::getRefusals(\ModuleModel::getTransactionStates(), $this->server) as [$server, $refusal]) {

			if($refusal !== self::CLOSED or static::CLOSED_BY_TEST === FALSE) {
				$this->refuse($server, $refusal);
			}

		}

	}

	private function refuse(string $server, string $refusal): void {

		$text = match($refusal) {
			self::CLOSED => 'the transaction opened by setUp() is closed, nothing written after that point is rolled back',
			self::NESTED => 'a transaction opened by the test is still open',
			self::IMPLICIT_COMMIT => 'the connection holds no transaction, an implicit commit has written what came before it',
			self::FOREIGN => 'a transaction is open on a server this class did not open',
		};

		$message = static::class.'::'.$this->getTestMethod().'() on '.$server.', '.$text;

		if($this->isStrict()) {
			$this->assertFail($message);
		} else {

			TestLib::addWarning($message);

			file_put_contents($this->getLogPath(), date('Y-m-d H:i:s').' '.$message.PHP_EOL, FILE_APPEND | LOCK_EX);

		}

	}

}
?>
