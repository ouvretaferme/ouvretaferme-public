<?php
namespace api;

/**
 * Le canal des écrans qui relisent : un événement ne s'écrit que pour une structure écoutée, une fois par sujet et par
 * transaction validée, et le dernier événement d'un sujet se lit par son témoin, ou en base quand il manque.
 *
 * Les références sont des entiers sans structure derrière, et les clés Redis qu'un cas pose s'effacent une à une en
 * `tearDown()`. Les types du fichier envoient `gauge`, une ressource que l'API expose (`testCatalogIsReadable()`).
 *
 * Lancement : dev/test package=api file=Live
 */
class LiveTest extends \dev\TransactionTest {

	const REFERENCE = 999999981;
	const REFERENCE_OTHER = 999999983;

	const TYPE = 'api.test.live.changed';
	const TYPE_OTHER = 'api.test.live.moved';
	const TYPE_LATE = 'api.test.live.late';

	const RESOURCE = 'gauge';
	const ELEMENT = 4343;
	const ELEMENT_OTHER = 4344;

	const LISTEN_SECONDS = 90;

	protected function getTransactionModel(): \ModuleModel {
		return new WebhookEventModel();
	}

	public function init(): void {
		LiveLib::autoload(fn() => [self::TYPE => self::RESOURCE, self::TYPE_OTHER => self::RESOURCE]);
	}

	public function tearDown(): void {

		ApiSetting::setLiveActive(ApiSetting::IS_LIVE_ACTIVE);

		foreach([self::REFERENCE, self::REFERENCE_OTHER] as $reference) {

			\Cache::redis()->delete(LiveLib::getListenKey($reference));

			foreach([self::ELEMENT, self::ELEMENT_OTHER] as $element) {
				\Cache::redis()->delete(LiveLib::getLastKey($reference, self::RESOURCE, $element));
			}

		}

		parent::tearDown();

	}

	/**
	 * Joue `$gesture` dans une transaction ouverte par l'appelant d'`emit()`, au-dessus de celle du test : `afterCommit()`
	 * n'attend qu'au-dessus d'elle. La valide, ou l'annule sous `$commit` à FALSE.
	 */
	private function inCallerTransaction(\Closure $gesture, bool $commit = TRUE): void {

		$mWebhookEvent = WebhookEvent::model();

		$mWebhookEvent->beginTransaction();

		$gesture();

		if($commit) {
			$mWebhookEvent->commit();
		} else {
			$mWebhookEvent->rollBack();
		}

	}

	private function countEvents(int $reference): int {

		return WebhookEvent::model()
			->whereReference($reference)
			->count();

	}

	public function testEmitWithoutListener(): void {

		LiveLib::emit(self::REFERENCE, self::TYPE, self::RESOURCE, self::ELEMENT);

		$this->assertEquals(0, $this->countEvents(self::REFERENCE), 'sans écran qui écoute, rien ne s\'écrit');
		$this->assertFalse(\Cache::redis()->exists(LiveLib::getLastKey(self::REFERENCE, self::RESOURCE, self::ELEMENT)), 'et aucun témoin ne se pose');
		$this->assertEquals(0, LiveLib::getLast(self::REFERENCE, self::RESOURCE, self::ELEMENT), 'le sujet n\'a aucun événement');

		LiveLib::listen(self::REFERENCE_OTHER, self::LISTEN_SECONDS);
		LiveLib::emit(self::REFERENCE, self::TYPE, self::RESOURCE, self::ELEMENT);

		$this->assertEquals(0, $this->countEvents(self::REFERENCE), 'l\'écoute d\'une autre structure ne fait rien écrire');

	}

	public function testListenExpires(): void {

		LiveLib::listen(self::REFERENCE, self::LISTEN_SECONDS);

		$ttl = \Cache::redis()->getClient()->ttl(LiveLib::getListenKey(self::REFERENCE));

		$this->assertTrue($ttl > 0 and $ttl <= self::LISTEN_SECONDS, 'l\'écoute expire seule, au bout de la durée demandée : '.$ttl);

	}

	public function testEmitOncePerSubjectAndTransaction(): void {

		LiveLib::listen(self::REFERENCE, self::LISTEN_SECONDS);

		$this->inCallerTransaction(function(): void {

			LiveLib::emit(self::REFERENCE, self::TYPE, self::RESOURCE, self::ELEMENT);
			LiveLib::emit(self::REFERENCE, self::TYPE_OTHER, self::RESOURCE, self::ELEMENT);
			LiveLib::emit(self::REFERENCE, self::TYPE, self::RESOURCE, self::ELEMENT);
			LiveLib::emit(self::REFERENCE, self::TYPE, self::RESOURCE, self::ELEMENT_OTHER);

			$this->assertEquals(0, $this->countEvents(self::REFERENCE), 'rien ne s\'écrit avant la validation du geste');

		});

		$cWebhookEvent = WebhookEvent::model()
			->select(WebhookEvent::getSelection())
			->whereReference(self::REFERENCE)
			->sort(['id' => SORT_ASC])
			->getCollection();

		$this->assertEquals([self::ELEMENT, self::ELEMENT_OTHER], $cWebhookEvent->getColumn('element'), 'une ligne par sujet, quel que soit le nombre de faits du geste');

		$eWebhookEvent = $cWebhookEvent->first();

		$this->assertEquals([self::TYPE, self::RESOURCE], [$eWebhookEvent['type'], $eWebhookEvent['resource']], 'sous le type du dernier fait');
		$this->assertEquals(0, WebhookDelivery::model()->whereEvent($eWebhookEvent)->count(), 'sans aucun envoi');
		$this->assertEquals($eWebhookEvent['id'], LiveLib::getLast(self::REFERENCE, self::RESOURCE, self::ELEMENT), 'le dernier événement du sujet est cette ligne');
		$this->assertEquals($eWebhookEvent['id'], \Cache::redis()->get(LiveLib::getLastKey(self::REFERENCE, self::RESOURCE, self::ELEMENT)), 'lu par son témoin');

		$ttl = \Cache::redis()->getClient()->ttl(LiveLib::getLastKey(self::REFERENCE, self::RESOURCE, self::ELEMENT));

		$this->assertTrue($ttl > 0 and $ttl <= ApiSetting::LIVE_WITNESS_SECONDS, 'le témoin expire : '.$ttl);

	}

	public function testEmitForgottenOnRollBack(): void {

		LiveLib::listen(self::REFERENCE, self::LISTEN_SECONDS);

		$this->inCallerTransaction(fn() => LiveLib::emit(self::REFERENCE, self::TYPE, self::RESOURCE, self::ELEMENT), commit: FALSE);

		// Le commit d'un geste suivant ne fait pas partir ce que l'annulation a oublié
		$this->inCallerTransaction(fn() => NULL);

		$this->assertEquals(0, $this->countEvents(self::REFERENCE), 'un geste annulé n\'écrit rien');
		$this->assertFalse(\Cache::redis()->exists(LiveLib::getLastKey(self::REFERENCE, self::RESOURCE, self::ELEMENT)), 'et ne pose aucun témoin');

	}

	public function testEmitNeverBreaksTheCommittedGesture(): void {

		LiveLib::listen(self::REFERENCE, self::LISTEN_SECONDS);

		$messages = [];

		set_error_handler(function(int $code, string $message) use (&$messages): bool {
			$messages[] = $message;
			return TRUE;
		});

		// Un id négatif, que la colonne refuse : l'écriture qui suit la validation lève
		try {
			$this->inCallerTransaction(fn() => LiveLib::emit(self::REFERENCE, self::TYPE, self::RESOURCE, -1));
			$this->assertPass();
		} catch(\Throwable $throwable) {
			$this->assertFail('une levée après la validation remonte au geste : '.$throwable->getMessage());
		} finally {
			restore_error_handler();
		}

		$this->assertEquals(1, count($messages), 'la levée part une fois au journal d\'erreurs');
		$this->assertTrue(str_starts_with($messages[0] ?? '', 'Live event '.self::TYPE.' of reference '.self::REFERENCE.' could not be recorded: '), 'sous le type et la structure de l\'événement : '.($messages[0] ?? ''));
		$this->assertEquals(0, $this->countEvents(self::REFERENCE), 'sans rien écrire');
		$this->assertTrue(WebhookEvent::model()->inTransaction(), 'la transaction du test reste celle qui suit le geste');

	}

	public function testGetLastReadsTheBaseWithoutWitness(): void {

		LiveLib::listen(self::REFERENCE, self::LISTEN_SECONDS);

		$this->inCallerTransaction(fn() => LiveLib::emit(self::REFERENCE, self::TYPE, self::RESOURCE, self::ELEMENT));
		$this->inCallerTransaction(fn() => LiveLib::emit(self::REFERENCE, self::TYPE, self::RESOURCE, self::ELEMENT_OTHER));

		$last = LiveLib::getLast(self::REFERENCE, self::RESOURCE, self::ELEMENT);

		$this->assertTrue($last > 0, 'le sujet a son dernier événement');

		\Cache::redis()->delete(LiveLib::getLastKey(self::REFERENCE, self::RESOURCE, self::ELEMENT));

		$this->assertEquals($last, LiveLib::getLast(self::REFERENCE, self::RESOURCE, self::ELEMENT), 'le témoin effacé, le dernier id du sujet se relit en base, sans celui d\'un autre élément');
		$this->assertEquals($last, \Cache::redis()->get(LiveLib::getLastKey(self::REFERENCE, self::RESOURCE, self::ELEMENT)), 'et le témoin se repose');

	}

	public function testClosedChannel(): void {

		ApiSetting::setLiveActive(FALSE);

		LiveLib::listen(self::REFERENCE, self::LISTEN_SECONDS);

		$this->assertFalse(\Cache::redis()->exists(LiveLib::getListenKey(self::REFERENCE)), 'un canal coupé n\'écoute pas');

		ApiSetting::setLiveActive(TRUE);
		LiveLib::listen(self::REFERENCE, self::LISTEN_SECONDS);
		ApiSetting::setLiveActive(FALSE);

		$this->inCallerTransaction(fn() => LiveLib::emit(self::REFERENCE, self::TYPE, self::RESOURCE, self::ELEMENT));

		$this->assertEquals(0, $this->countEvents(self::REFERENCE), 'ni n\'écrit, même pour une structure écoutée avant la coupure');

	}

	public function testWithoutCache(): void {

		LiveLib::listen(self::REFERENCE, self::LISTEN_SECONDS);

		\Cache::disable();

		try {
			$this->inCallerTransaction(fn() => LiveLib::emit(self::REFERENCE, self::TYPE, self::RESOURCE, self::ELEMENT));
			$last = LiveLib::getLast(self::REFERENCE, self::RESOURCE, self::ELEMENT);
		} finally {
			\Cache::enable();
		}

		$this->assertEquals([0, 0], [$this->countEvents(self::REFERENCE), $last], 'sans cache, aucune écoute ne se lit : le geste passe sans rien écrire, et le sujet n\'avance pas');

	}

	/**
	 * Redis qui refuse chaque connexion : l'écoute, le geste et la relecture passent, et le journal le dit une fois par
	 * panne, quand une relecture le touche jusqu'à trois fois. Redis revenu, la panne suivante d'un même processus se dit
	 * aussi.
	 */
	public function testOneWarningPerRedisOutage(): void {

		$broken = new class extends \RedisCache {
			public function getClient(...$arguments) {
				throw new \RedisException('Connection refused');
			}
		};

		$instances = new \ReflectionProperty(\Cache::class, 'instances');
		$instancesSaved = $instances->getValue();

		$warned = new \ReflectionProperty(LiveLib::class, 'cacheWarned');

		$messages = [];

		$warned->setValue(NULL, FALSE);
		set_error_handler(function(int $code, string $message) use(&$messages): bool {
			$messages[] = $message;
			return TRUE;
		}, E_USER_WARNING);

		try {

			$instances->setValue(NULL, ['redis' => $broken] + $instancesSaved);

			LiveLib::listen(self::REFERENCE, self::LISTEN_SECONDS);
			$this->inCallerTransaction(fn() => LiveLib::emit(self::REFERENCE, self::TYPE, self::RESOURCE, self::ELEMENT));
			$last = LiveLib::getLast(self::REFERENCE, self::RESOURCE, self::ELEMENT);

			$instances->setValue(NULL, $instancesSaved);

			LiveLib::listen(self::REFERENCE_OTHER, self::LISTEN_SECONDS);

			$instances->setValue(NULL, ['redis' => $broken] + $instancesSaved);

			LiveLib::getLast(self::REFERENCE_OTHER, self::RESOURCE, self::ELEMENT);

		} finally {
			restore_error_handler();
			$instances->setValue(NULL, $instancesSaved);
			$warned->setValue(NULL, FALSE);
		}

		$this->assertEquals([0, 0], [$this->countEvents(self::REFERENCE), $last], 'sans Redis, le geste passe sans rien écrire, et le sujet n\'avance pas');
		$this->assertEquals([
			'Live channel of reference '.self::REFERENCE.' could not be listened to: RedisException Connection refused',
			'Live witness of reference '.self::REFERENCE_OTHER.' could not be read: RedisException Connection refused',
		], $messages, 'sans Redis, un avertissement par panne, et la panne qui suit le retour de Redis se dit aussi');

	}

	public function testEmitRefusesWhatTheCatalogDoesNotDeclare(): void {

		LiveLib::listen(self::REFERENCE, self::LISTEN_SECONDS);

		try {
			LiveLib::emit(self::REFERENCE, 'api.test.live.absent', self::RESOURCE, self::ELEMENT);
			$this->assertFail('un type hors catalogue passe');
		} catch(\Exception $exception) {
			$this->assertEquals('Live type api.test.live.absent is not declared', $exception->getMessage());
		}

		try {
			LiveLib::emit(self::REFERENCE, self::TYPE, 'sale', self::ELEMENT);
			$this->assertFail('une ressource qui n\'est pas celle du type passe');
		} catch(\Exception $exception) {
			$this->assertEquals('Live type '.self::TYPE.' sends resource '.self::RESOURCE.', not sale', $exception->getMessage());
		}

	}

	public function testCatalog(): void {

		$property = new \ReflectionProperty(LiveLib::class, 'types');
		$types = $property->getValue();

		$propertyWebhook = new \ReflectionProperty(WebhookLib::class, 'types');
		$typesWebhook = $propertyWebhook->getValue();

		$this->assertEquals(self::RESOURCE, LiveLib::getTypes()[self::TYPE] ?? NULL, 'le catalogue porte les types déclarés par le fichier');

		try {

			LiveLib::autoload(fn() => [self::TYPE => self::RESOURCE]);

			try {
				LiveLib::getTypes();
				$this->assertFail('un type déclaré deux fois passe');
			} catch(\Exception $exception) {
				$this->assertEquals('Live type '.self::TYPE.' is declared twice', $exception->getMessage());
			}

			$property->setValue(NULL, $types);

			WebhookLib::autoload(fn() => [self::TYPE_LATE => self::RESOURCE]);
			LiveLib::autoload(fn() => [self::TYPE_LATE => self::RESOURCE]);

			try {
				LiveLib::getTypes();
				$this->assertFail('un type du catalogue des webhooks passe');
			} catch(\Exception $exception) {
				$this->assertEquals('Live type '.self::TYPE_LATE.' is already a webhook type', $exception->getMessage());
			}

			$propertyWebhook->setValue(NULL, $typesWebhook);
			new \ReflectionProperty(WebhookLib::class, 'catalog')->setValue(NULL, NULL);
			$property->setValue(NULL, $types);

			[, $length] = WebhookEvent::model()->getPropertyRange('type');
			$typeLong = str_pad('api.test.live.', $length + 1, 'x');

			LiveLib::autoload(fn() => [$typeLong => self::RESOURCE]);

			try {
				LiveLib::getTypes();
				$this->assertFail('un nom plus long que la colonne passe');
			} catch(\Exception $exception) {
				$this->assertEquals('Live type '.$typeLong.' exceeds '.$length.' characters, the size of the column that stores it', $exception->getMessage());
			}

			$property->setValue(NULL, $types);

			[, $lengthResource] = WebhookEvent::model()->getPropertyRange('resource');
			$resourceLong = str_pad('resource', $lengthResource + 1, 'x');

			LiveLib::autoload(fn() => [self::TYPE_LATE => $resourceLong]);

			try {
				LiveLib::getTypes();
				$this->assertFail('une ressource plus longue que la colonne passe');
			} catch(\Exception $exception) {
				$this->assertEquals('Resource '.$resourceLong.' of live type '.self::TYPE_LATE.' exceeds '.$lengthResource.' characters, the size of the column that stores it', $exception->getMessage());
			}

		} finally {

			// Les déclarations vivent le temps du processus : elles retrouvent celles d'avant le cas, et la mémoire des
			// deux catalogues, qu'un refus a pu laisser, se vide
			$property->setValue(NULL, $types);
			$propertyWebhook->setValue(NULL, $typesWebhook);
			new \ReflectionProperty(LiveLib::class, 'catalog')->setValue(NULL, NULL);
			new \ReflectionProperty(WebhookLib::class, 'catalog')->setValue(NULL, NULL);

		}

		$this->assertFalse(array_key_exists(self::TYPE_LATE, LiveLib::getTypes()), 'le catalogue est revenu à celui du fichier');

	}

	/**
	 * Le catalogue ne charge aucune route : qu'une ressource déclarée par un package ait sa route de lecture se juge
	 * ici, sur le catalogue du produit. Une ressource sans route lève `route_not_allowed`.
	 */
	public function testCatalogIsReadable(): void {

		foreach(LiveLib::getTypes() as $type => $resource) {

			try {
				$this->assertTrue(str_ends_with(\ApiRoute::getReadScope(ApiSetting::getVersionLatest(), $resource), ':read'), $type.' désigne une ressource lue sous un scope de lecture');
			} catch(\ApiException $exception) {
				$this->assertFail($type.' désigne une ressource sans route de lecture : '.$exception->getMessage());
			}

		}

	}

}
?>
