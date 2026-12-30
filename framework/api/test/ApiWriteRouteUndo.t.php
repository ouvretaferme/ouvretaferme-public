<?php
namespace api;

/**
 * `\ApiRoute::writeRoute()` défait l'écriture d'une route qui refuse après avoir écrit, comme `task/{id}/harvest`
 * qui rejuge ses refus après `TaskLib::update()` : l'appelant lit un refus, rien ne doit rester en base. Une route
 * d'essai le fait exprès (`WriteRouteProbe_0_1betaApi`), sur une espèce de F1.
 *
 * Le cas ferme la transaction du test : sous une transaction ouverte par l'appelant, `writeRoute()` ne défait rien et
 * rend la pile au niveau d'entrée. L'espèce s'écrit donc pour de bon, et se retire en sortant.
 *
 * Une route hors de `ModuleApi` n'ouvre pas de transaction propre : `writeRoute()` défait alors celle qu'un Lib laisse
 * ouverte sur son refus, sans quoi la clôture du journal resterait dedans (`WriteRouteOpenProbe_0_1betaApi`).
 *
 * Lancement : dev/test package=api file=ApiWriteRouteUndo
 */
class ApiWriteRouteUndoTest extends \dev\ApiTest {

	const CLOSED_BY_TEST = TRUE;

	protected function getTransactionModel(): \ModuleModel {
		return new AccessTokenModel();
	}

	public function tearDown(): void {

		parent::tearDown();

		\user\ConnectionLib::unrestrict();

	}

	public function testRefusalAfterTheWriteIsUndone(): void {

		$this->getTransactionModel()->closeTestTransaction();

		$ePlant = $this->createPlant();

		try {

			\ApiRoute::getDeclaredRoutes(self::VERSION);
			new WriteRouteProbe_0_1betaApi();

			try {
				\ApiRoute::writeRoute(self::VERSION, 'PATCH', 'writeRouteProbe/{id}', $ePlant['id'], json_encode(['name' => 'Écrit puis refusé']), $this->getAccessToken(), ScopeLib::getNamesWithRead(ApiSetting::PERSONAL_SCOPE_NAMES));
				$this->assertTrue(FALSE, 'la route refuse');
			} catch(\ApiException $e) {
				$this->assertEquals('probe_refused', $e->getCode());
			}

			$this->assertEquals($ePlant['name'], \plant\Plant::model()->select('name')->whereId($ePlant['id'])->get()['name'], 'l\'écriture est défaite');
			$this->assertFalse(\plant\Plant::model()->inTransaction(), 'aucune transaction ne reste ouverte');

			$eLog = Log::model()
				->select('status', 'responseStatusCode')
				->whereReference($this->eStructure['id'])
				->whereRoute('writeRouteProbe/{id}')
				->sort(['id' => SORT_DESC])
				->get();

			$this->assertEquals([Log::ERROR, 400], [$eLog['status'], $eLog['responseStatusCode']], 'la ligne du journal reste, close sur le refus');

		} finally {

			\plant\PlantLib::delete($ePlant);

			Log::model()
				->whereReference($this->eStructure['id'])
				->whereRoute('writeRouteProbe/{id}')
				->delete();

		}

	}

	public function testTransactionLeftOpenIsUndone(): void {

		$this->getTransactionModel()->closeTestTransaction();

		$ePlant = $this->createPlant();

		try {

			\ApiRoute::getDeclaredRoutes(self::VERSION);
			new WriteRouteOpenProbe_0_1betaApi();

			try {
				\ApiRoute::writeRoute(self::VERSION, 'PATCH', 'writeRouteOpenProbe/{id}', $ePlant['id'], json_encode(['name' => 'Écrit sous une transaction laissée ouverte']), $this->getAccessToken(), ScopeLib::getNamesWithRead(ApiSetting::PERSONAL_SCOPE_NAMES));
				$this->assertTrue(FALSE, 'la route refuse');
			} catch(\ApiException $e) {
				$this->assertEquals('probe_refused', $e->getCode());
			}

			$this->assertEquals([], array_keys(array_filter(\ModuleModel::getTransactionStates(), fn(array $state) => $state['connection'])), 'aucune transaction MySQL ne reste ouverte : la clôture du journal est écrite pour de bon');
			$this->assertEquals($ePlant['name'], \plant\Plant::model()->select('name')->whereId($ePlant['id'])->get()['name'], 'l\'écriture de la transaction laissée ouverte est défaite');

			$eLog = Log::model()
				->select('status', 'responseStatusCode')
				->whereReference($this->eStructure['id'])
				->whereRoute('writeRouteOpenProbe/{id}')
				->sort(['id' => SORT_DESC])
				->get();

			$this->assertEquals([Log::ERROR, 400], [$eLog['status'], $eLog['responseStatusCode']], 'la clôture du journal est écrite pour de bon');

		} finally {

			\plant\PlantLib::delete($ePlant);

			Log::model()
				->whereReference($this->eStructure['id'])
				->whereRoute('writeRouteOpenProbe/{id}')
				->delete();

		}

	}

	/**
	 * L'élément se charge avant que la transaction de la route s'ouvre : en REPEATABLE-READ, la première lecture simple
	 * d'une transaction fige ce que liront les suivantes, et le verrou que la route pose doit en être la première.
	 */
	public function testElementLoadsBeforeTheTransaction(): void {

		$this->getTransactionModel()->closeTestTransaction();

		$ePlant = $this->createPlant();

		try {

			\ApiRoute::getDeclaredRoutes(self::VERSION);
			new WriteRouteLoadProbe_0_1betaApi();

			WriteRouteLoadProbe_0_1betaApi::$states = [];

			\ApiRoute::writeRoute(self::VERSION, 'PATCH', 'writeRouteLoadProbe/{id}', $ePlant['id'], '{}', $this->getAccessToken(), ScopeLib::getNamesWithRead(ApiSetting::PERSONAL_SCOPE_NAMES));

			$this->assertEquals(['load' => FALSE, 'route' => TRUE], WriteRouteLoadProbe_0_1betaApi::$states, 'l\'élément se lit hors de la transaction, la route dedans');

		} finally {

			\plant\PlantLib::delete($ePlant);

			Log::model()
				->whereReference($this->eStructure['id'])
				->whereRoute('writeRouteLoadProbe/{id}')
				->delete();

		}

	}

	/**
	 * Une modification qui verrouille d'autres lignes avant la sienne les cherche par une lecture simple. Ce qu'une autre
	 * personne valide entre cette lecture et les verrous se lit ensuite dans la route, qui écrirait sinon d'après des
	 * lignes périmées. Les deux gestes qui verrouillent sont joués.
	 */
	public function testRouteReadsWhatWasWrittenBeforeItsLocks(): void {

		$this->getTransactionModel()->closeTestTransaction();

		$ePlant = $this->createPlant();
		$ePlantLinked = $this->createPlant();

		$mPlant = \plant\Plant::model();

		try {

			\ApiRoute::getDeclaredRoutes(self::VERSION);
			new WriteRouteLockProbe_0_1betaApi();

			foreach([
				'PUT' => ['properties' => ['name'], 'name' => 'Espèce modifiée '.uniqid()],
				'DELETE' => []
			] as $method => $body) {

				$name = $method.' par une autre personne '.uniqid();

				WriteRouteLockProbe_0_1betaApi::$ePlantLinked = $ePlantLinked;
				WriteRouteLockProbe_0_1betaApi::$names = [];

				// L'autre personne écrit par sa propre connexion, juste après la lecture simple
				WriteRouteLockProbe_0_1betaApi::$onRead = function() use($mPlant, $ePlantLinked, $name) {
					new \Database('plant')->exec('UPDATE `'.$mPlant->getDatabase().'`.`'.$mPlant->getTable().'` SET name = '.$mPlant->format($name).' WHERE id = '.(int)$ePlantLinked['id']);
				};

				\ApiRoute::writeRoute(self::VERSION, $method, 'writeRouteLockProbe/{id}', $ePlant['id'], ($body === []) ? '' : json_encode($body), $this->getAccessToken(), ScopeLib::getNamesWithRead(ApiSetting::PERSONAL_SCOPE_NAMES));

				$this->assertEquals([$ePlantLinked['name'], $name], WriteRouteLockProbe_0_1betaApi::$names, $method.' : le nom lu avant les verrous, puis celui que l\'autre personne a écrit');

				$ePlantLinked['name'] = $name;

			}

			$this->assertFalse($mPlant->whereId($ePlant['id'])->exists(), 'témoin : la route a écrit');

		} finally {

			foreach([$ePlant, $ePlantLinked] as $eCreated) {

				if(\plant\Plant::model()->whereId($eCreated['id'])->exists()) {
					\plant\PlantLib::delete($eCreated);
				}

			}

			Log::model()
				->whereReference($this->eStructure['id'])
				->whereRoute('writeRouteLockProbe/{id}')
				->delete();

		}

	}

	private function createPlant(): \plant\Plant {

		$ePlant = new \plant\Plant([
			'name' => 'Espèce de writeRoute '.uniqid(),
			'structure' => $this->eStructure,
			'cycle' => \plant\Plant::ANNUAL,
		]);

		\plant\PlantLib::create($ePlant);

		return $ePlant;

	}

	private function getAccessToken(): AccessToken {

		$eAccessToken = $this->getDevAccessToken($this->eStructure['id']);
		$eAccessToken['client'] = new Client(['isOfficial' => FALSE, 'isPersonal' => FALSE]);

		return $eAccessToken;

	}

}

/**
 * Une route qui écrit puis refuse, posée par le seul cas qui l'appelle.
 */
class WriteRouteProbe_0_1betaApi extends \ModuleApi {

	public string $scopeName = 'production';
	public string $scopeUsage = 'library';

	public function __construct() {

		$this->requestPatch('writeRouteProbe/{id}', [], function(\ApiData $data) {

			$data->e['name'] = $data->body['name'];

			\plant\PlantLib::update($data->e, ['name']);

			throw new \ApiException('Refused after the write', 'probe_refused', 400);

		});

	}

	public function getNewModel(\ApiData $data): \plant\PlantModel {

		return new \plant\PlantModel()
			->whereStructure($data->eStructure);

	}

	public function getNewElement(\ApiData $data): \plant\Plant {

		return new \plant\Plant([
			'structure' => $data->eStructure
		]);

	}

}
/**
 * Une route hors de `ModuleApi` dont l'écriture ouvre une transaction et refuse sans la fermer, posée par le seul cas
 * qui l'appelle.
 */
class WriteRouteOpenProbe_0_1betaApi extends \Api {

	public string $scopeName = 'production';
	public string $scopeUsage = 'library';

	public function __construct() {

		$this->requestPatch('writeRouteOpenProbe/{id}', [], function(\ApiData $data) {

			$ePlant = \plant\Plant::model()
				->select('id', 'name', 'structure')
				->whereId((int)$data->query['id'])
				->get();

			\plant\Plant::model()->beginTransaction();

			$ePlant['name'] = $data->body['name'];

			\plant\PlantLib::update($ePlant, ['name']);

			throw new \ApiException('Refused with a transaction left open', 'probe_refused', 400);

		});

	}

}

/**
 * Une route qui note si une transaction est ouverte quand l'élément se charge, puis quand elle se joue, posée par le
 * seul cas qui l'appelle.
 */
class WriteRouteLoadProbe_0_1betaApi extends \ModuleApi {

	public static array $states = [];

	public string $scopeName = 'production';
	public string $scopeUsage = 'library';

	public function __construct() {

		$this->requestPatch('writeRouteLoadProbe/{id}', [], function(\ApiData $data) {
			self::$states['route'] = \plant\Plant::model()->inTransaction();
		});

	}

	#[\Override]
	public function getById(\ApiData $data): \Element {

		self::$states['load'] = \plant\Plant::model()->inTransaction();

		return parent::getById($data);

	}

	public function getNewModel(\ApiData $data): \plant\PlantModel {

		return new \plant\PlantModel()
			->whereStructure($data->eStructure);

	}

	public function getNewElement(\ApiData $data): \plant\Plant {

		return new \plant\Plant([
			'structure' => $data->eStructure
		]);

	}

}

/**
 * Une modification et une suppression qui verrouillent une autre espèce avant la leur, et notent son nom à chaque
 * lecture simple : avant les verrous, puis une fois l'élément relu. Posées par le seul cas qui les appelle.
 */
class WriteRouteLockProbe_0_1betaApi extends \plant\Plant_0_1betaApi {

	public static \plant\Plant $ePlantLinked;
	public static \Closure $onRead;

	public static array $names = [];

	public function __construct() {

		$this->update('writeRouteLockProbe/{id}');
		$this->delete('writeRouteLockProbe/{id}');

	}

	#[\Override]
	protected function getLockBefore(\Element $e): array {

		$this->readLinked();

		(self::$onRead)();

		return [self::$ePlantLinked];

	}

	#[\Override]
	public function getById(\ApiData $data): \Element {

		$e = parent::getById($data);

		if($data->lockForUpdate) {
			$this->readLinked();
		}

		return $e;

	}

	private function readLinked(): void {
		self::$names[] = \plant\Plant::model()->select('name')->whereId(self::$ePlantLinked['id'])->get()['name'];
	}

}
?>
