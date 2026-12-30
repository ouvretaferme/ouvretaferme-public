<?php
namespace dev;

/**
 * `Property::acceptStored()` : à une modification par l'API, une valeur renvoyée telle qu'elle a été lue passe les étapes
 * nommées, tant qu'aucune des dépendances nommées ne change dans l'envoi. `Property::keepStored()` : dans les mêmes
 * conditions, ce que les étapes nommées en font ne la remplace pas.
 *
 * Les sondes jouent build() sur une liste dont le cas pose ce qui a changé, sans toucher la base. Ce que la route pose
 * elle-même se joue sur `tool/{id}`, où le réglage d'un matériel se juge avec son nom, construit avant lui.
 *
 * Lancement : dev/test package=dev file=PropertyStored
 */

class ProbeStored extends \toolbox\Maintenance {

	/** Les étapes jouées, dans l'ordre */
	public static array $played = [];

	/** L'étape `changed` refuse par FailException, ou par FALSE */
	public static bool $thrown = FALSE;

	public static function properties(\PropertyList $l): void {

		$l->property('everyMonths')
			->addAfterCheck('even', function(int $value): bool {
				self::$played[] = 'even';
				return $value % 2 === 0;
			})
			->addAfterCheck('small', function(int $value): bool {
				self::$played[] = 'small';
				return $value <= 400;
			})
			->acceptStored(['check', 'even'], ['plannedValue']);

		$l->property('plannedDate')
			->required()
			->acceptStored(['required'], []);

		$l->property('everyValue')
			->addAfterCheck('thrown', function(?int $value): bool {
				throw new \FailException('toolbox\Maintenance::everyValue.thrown');
			})
			->acceptStored(['thrown'], []);

		// Remplacée après le cast, la valeur jugée n'est plus celle qui est enregistrée
		$l->property('name')
			->addAfterCast('replace', function(string &$value): bool {
				$value = 'Sept';
				return TRUE;
			})
			->addAfterCheck('never', fn(string $value): bool => FALSE)
			->acceptStored(['never'], []);

		// La dépendance manque à la construction : ce refus ne juge pas la valeur
		$l->property('ignoredDate')
			->addAfterCheck('built', function(string $value, \PropertyList $l): bool {
				$l->expectsBuilt('plannedValue');
				return TRUE;
			})
			->acceptStored(['built'], []);

		// L'étape nommée change elle-même la valeur qu'elle refuse
		$l->property('postponedDate')
			->addAfterCheck('changed', function(string &$value): bool {
				$value = '2026-07-01';
				return self::$thrown ? throw new \FailException('toolbox\Maintenance::postponedDate.changed') : FALSE;
			})
			->acceptStored(['changed'], []);

	}

}

class ProbeStoredStep extends \toolbox\Maintenance {

	public static function properties(\PropertyList $l): void {
		$l->property('everyMonths')->acceptStored(['even'], []);
	}

}

class ProbeStoredDependency extends \toolbox\Maintenance {

	public static function properties(\PropertyList $l): void {
		$l->property('everyMonths')->acceptStored(['check'], ['plannedValues']);
	}

}

class ProbeKept extends \toolbox\Maintenance {

	/** Ce que reçoit l'étape qui suit la valeur rétablie */
	public static mixed $judged = NULL;

	/** L'étape `both` refuse par FailException, ou par FALSE */
	public static bool $thrown = FALSE;

	/** L'objet que reçoit l'étape qui suit la valeur rétablie */
	public static mixed $equipment = NULL;

	public static function properties(\PropertyList $l): void {

		$l->property('everyMonths')
			->addAfterCast('double', function(?int &$value): bool {
				$value = (int)$value * 2;
				return TRUE;
			})
			->addAfterCast('judged', function(int $value): bool {
				self::$judged = $value;
				return TRUE;
			})
			->keepStored(['double'], ['plannedValue']);

		// L'étape que la déclaration ne nomme pas remplace encore
		$l->property('everyValue')
			->addAfterCast('double', function(?int &$value): bool {
				$value = (int)$value * 2;
				return TRUE;
			})
			->addAfterCast('more', function(int &$value): bool {
				$value++;
				return TRUE;
			})
			->keepStored(['double'], []);

		$l->property('plannedValue')
			->addAfterCheck('refused', function(?int &$value): bool {
				$value = 9;
				return FALSE;
			})
			->keepStored(['refused'], []);

		// Une étape dont le refus tombe et dont l'effet ne reste pas
		$l->property('ignoredDate')
			->addAfterCheck('both', fn(): bool => self::$thrown ? throw new \FailException('toolbox\Maintenance::ignoredDate.both') : FALSE)
			->acceptStored(['both'], [])
			->keepStored(['both'], []);

		$l->property('equipment')
			->replaceCheck(fn(): bool => TRUE)
			->addAfterCheck('emptied', function(\toolbox\Equipment &$e): bool {
				$e = new \toolbox\Equipment();
				return TRUE;
			})
			->addAfterCheck('judged', function(\toolbox\Equipment $e): bool {
				self::$equipment = $e;
				return TRUE;
			})
			->keepStored(['emptied'], []);

	}

}

class ProbeKeptStep extends \toolbox\Maintenance {

	public static function properties(\PropertyList $l): void {
		$l->property('everyMonths')->keepStored(['double'], []);
	}

}

class ProbeKeptDependency extends \toolbox\Maintenance {

	public static function properties(\PropertyList $l): void {

		$l->property('everyMonths')
			->addAfterCast('double', fn(): bool => TRUE)
			->keepStored(['double'], ['plannedValues']);

	}

}

class PropertyStoredTest extends ApiTest {

	protected function getTransactionModel(): \ModuleModel {
		return \work\Tool::model();
	}

	/**
	 * @param array|null $changed Les clés que le corps change, NULL quand personne ne les a relevées
	 */
	private function getRefused(string $property, mixed $value, ?array $changed): array {

		$l = new \PropertyList('update', 'api');

		if($changed !== NULL) {
			$l->setChanged($changed, new ProbeStored());
		}

		ProbeStored::$played = [];

		$fw = new \FailWatch();
		$e = new ProbeStored(['plannedValue' => 3]);
		$e->build([$property], [$property => $value], $l);

		$refused = array_map(fn($fail) => $fail[1], $fw->get());

		$this->assertEquals($refused === [], $l->isBuilt($property), $property.' est construite quand rien ne la refuse');
		$this->assertEquals($refused === [], $e->offsetExists($property), $property.' est posée quand rien ne la refuse');

		return $refused;

	}

	private function assertThrows(\Closure $act, string $message): void {

		try {
			$act();
		} catch(\Exception $e) {
			$this->assertEquals($message, $e->getMessage());
			return;
		}

		$this->assertFail('Aucune exception levée, attendu : '.$message);

	}

	/** Une étape nommée accepte la valeur enregistrée, et les suivantes se jouent encore. */
	public function testStoredValuePassesItsSteps(): void {

		$this->assertEquals([], $this->getRefused('everyMonths', 301, []), 'au-delà de la borne du schéma et impaire');
		$this->assertEquals(['even', 'small'], ProbeStored::$played, 'chaque étape se joue, la nommée comprise');

		$this->assertEquals([], $this->getRefused('everyMonths', 301, ['plannedDate']), 'une autre propriété change');
		$this->assertEquals([], $this->getRefused('plannedDate', NULL, []), 'required');
		$this->assertEquals([], $this->getRefused('everyValue', 5, []), 'un refus levé par FailException');

	}

	/** L'étape que la déclaration ne nomme pas refuse encore : la dispense vaut par étape, pas par propriété. */
	public function testOtherStepsStillRefuse(): void {

		$this->assertEquals(['Maintenance::everyMonths.small'], $this->getRefused('everyMonths', 401, []));
		$this->assertEquals(['even', 'small'], ProbeStored::$played);

	}

	public function testChangedValueIsJudged(): void {

		$this->assertEquals(['Maintenance::everyMonths.check'], $this->getRefused('everyMonths', 301, ['everyMonths']));
		$this->assertEquals(['Maintenance::everyMonths.even'], $this->getRefused('everyMonths', 7, ['everyMonths']));
		$this->assertEquals(['Maintenance::plannedDate.required'], $this->getRefused('plannedDate', NULL, ['plannedDate']));
		$this->assertEquals(['Maintenance::everyValue.thrown'], $this->getRefused('everyValue', 5, ['everyValue']));

	}

	public function testChangedDependencyJudgesTheStoredValue(): void {
		$this->assertEquals(['Maintenance::everyMonths.even'], $this->getRefused('everyMonths', 7, ['plannedValue']));
	}

	/** L'écran, un import et une création ne posent rien sur la liste : tout s'y juge comme avant. */
	public function testNothingPassesOutsideAnUpdate(): void {
		$this->assertEquals(['Maintenance::everyMonths.even'], $this->getRefused('everyMonths', 7, NULL));
	}

	public function testValueReplacedByAStepIsJudged(): void {
		$this->assertEquals(['Maintenance::name.never'], $this->getRefused('name', 'Neuf', []));
		$this->assertEquals([], $this->getRefused('name', 'Sept', []), 'contrôle du contrôle : égale à celle que pose l\'étape, elle passe');
	}

	/** Une étape nommée qui change la valeur avant de la refuser la refuse encore : la valeur changée n'est pas celle de la base. */
	public function testValueChangedByItsOwnRefusingStepIsJudged(): void {

		foreach(['FALSE' => FALSE, 'FailException' => TRUE] as $label => $thrown) {

			ProbeStored::$thrown = $thrown;

			$this->assertEquals(['Maintenance::postponedDate.changed'], $this->getRefused('postponedDate', '2026-06-01', []), 'refus par '.$label);
			$this->assertEquals([], $this->getRefused('postponedDate', '2026-07-01', []), 'contrôle du contrôle : égale à celle que pose l\'étape, elle passe');

		}

	}

	public function testMissingDependencyIsNotAStoredRefusal(): void {
		$this->assertEquals(['Maintenance::ignoredDate.built'], $this->getRefused('ignoredDate', '2026-06-01', []));
	}

	/**
	 * Construit `$property` d'un élément qui en porte une autre valeur que l'élément relu sous verrou, et que le corps `$input`.
	 *
	 * @param array|null $changed Les clés que le corps change, NULL quand personne ne les a relevées
	 */
	private function buildKept(string $property, array $input, ?array $changed, array $stored, ?\FailWatch $fw = NULL): ProbeKept {

		$l = new \PropertyList('update', 'api');

		if($changed !== NULL) {
			$l->setChanged($changed, new ProbeKept($stored));
		}

		ProbeKept::$judged = NULL;

		$fw ??= new \FailWatch();
		$e = new ProbeKept([$property => 77]);
		$e->build([$property], $input, $l);

		return $e;

	}

	/** L'étape s'exécute, et la suivante reçoit déjà la valeur enregistrée. */
	public function testReplacedValueIsRestored(): void {

		$input = ['everyMonths' => 5];
		$stored = ['everyMonths' => 5];

		$this->assertEquals([5, 5], [$this->buildKept('everyMonths', $input, [], $stored)['everyMonths'], ProbeKept::$judged], 'rien ne change');
		$this->assertEquals([5, 5], [$this->buildKept('everyMonths', $input, ['name'], $stored)['everyMonths'], ProbeKept::$judged], 'une autre propriété change');
		$this->assertEquals([5, 5], [$this->buildKept('everyMonths', [], [], $stored)['everyMonths'], ProbeKept::$judged], 'une propriété que le corps ne porte pas');

		$this->assertEquals([10, 10], [$this->buildKept('everyMonths', $input, ['everyMonths'], $stored)['everyMonths'], ProbeKept::$judged], 'la valeur change');
		$this->assertEquals([10, 10], [$this->buildKept('everyMonths', $input, ['plannedValue'], $stored)['everyMonths'], ProbeKept::$judged], 'une dépendance change');
		$this->assertEquals([10, 10], [$this->buildKept('everyMonths', $input, NULL, $stored)['everyMonths'], ProbeKept::$judged], 'à l\'écran, à la création et à l\'import, personne ne relève ce qui change');

	}

	public function testOtherStepsStillReplace(): void {
		$this->assertEquals(6, $this->buildKept('everyValue', ['everyValue' => 5], [], ['everyValue' => 5])['everyValue'], 'ni 11, sans rétablir, ni 5, en rétablissant à la fin');
	}

	public function testRestoredValueDoesNotLiftARefusal(): void {

		$fw = new \FailWatch();
		$this->buildKept('plannedValue', ['plannedValue' => 5], [], ['plannedValue' => 5], $fw);

		$this->assertEquals(['Maintenance::plannedValue.refused'], array_map(fn($fail) => $fail[1], $fw->get()));

	}

	/** Une propriété construite sans être envoyée vaut NULL : sans être rétablie, le refus tombé écrirait NULL. */
	public function testAcceptedRefusalRestoresAValueNotSent(): void {

		foreach(['FALSE' => FALSE, 'FailException' => TRUE] as $label => $thrown) {

			ProbeKept::$thrown = $thrown;

			$fw = new \FailWatch();
			$e = $this->buildKept('ignoredDate', [], [], ['ignoredDate' => '2026-06-01'], $fw);

			$this->assertEquals([[], '2026-06-01'], [$fw->get(), $e['ignoredDate']], 'refus par '.$label);

			$fw = new \FailWatch();
			$this->buildKept('ignoredDate', ['ignoredDate' => '2026-07-01'], ['ignoredDate'], ['ignoredDate' => '2026-06-01'], $fw);

			$this->assertEquals(['Maintenance::ignoredDate.both'], array_map(fn($fail) => $fail[1], $fw->get()), 'une autre date se refuse, par '.$label);

		}

	}

	/** Une étape modifie parfois sur place l'objet qu'elle reçoit : celui de l'élément relu ne lui est pas donné. */
	public function testRestoredObjectIsACopy(): void {

		$eEquipment = new \toolbox\Equipment(['id' => 12]);

		$this->buildKept('equipment', ['equipment' => 12], [], ['equipment' => $eEquipment]);

		$this->assertEquals(12, ProbeKept::$equipment['id'] ?? NULL);
		$this->assertFalse(ProbeKept::$equipment === $eEquipment, 'l\'objet est copié');

	}

	/** Lue à NULL, une propriété que la route n'a pas chargée effacerait la valeur de la base. */
	public function testPropertyNotLoadedThrows(): void {
		$this->assertThrows(fn() => $this->buildKept('everyMonths', ['everyMonths' => 5], [], ['name' => 'Vidange']), 'Property everyMonths of Element dev\ProbeKept is not set');
	}

	public function testKeptDeclarationIsGuarded(): void {

		foreach([[], ['required'], ['cast'], ['check'], ['unavailable'], ['set'], ['end'], ['argument'], ['double', 'check']] as $steps) {
			$this->assertThrows(fn() => new \Property('x')->keepStored($steps, []), 'Property \'x\': keepStored() needs steps other than required, cast, check, unavailable, set and end');
		}

		$this->assertThrows(fn() => new \Property('x')->keepStored(['double'], [])->keepStored(['double'], []), 'Property \'x\': keepStored() is declared twice');

		$build = fn(\Element $e) => $e->build(['everyMonths'], ['everyMonths' => 20]);

		$this->assertThrows(fn() => $build(new ProbeKeptStep()), 'Property \'everyMonths\': keepStored() names an unknown step (everyMonths.double)');
		$this->assertThrows(fn() => $build(new ProbeKeptDependency()), 'Property \'everyMonths\': keepStored() names an unknown dependency (plannedValues)');

	}

	public function testDeclarationIsGuarded(): void {

		foreach([[], ['cast'], ['unavailable'], ['set'], ['end'], ['argument'], ['check', 'cast']] as $steps) {
			$this->assertThrows(fn() => new \Property('x')->acceptStored($steps, []), 'Property \'x\': acceptStored() needs steps other than cast, unavailable, set and end');
		}

		$this->assertThrows(fn() => new \Property('x')->acceptStored(['check'], [])->acceptStored(['check'], []), 'Property \'x\': acceptStored() is declared twice');

		$build = fn(\Element $e) => $e->build(['everyMonths'], ['everyMonths' => 20]);

		$this->assertThrows(fn() => $build(new ProbeStoredStep()), 'Property \'everyMonths\': acceptStored() names an unknown step (everyMonths.even)');
		$this->assertThrows(fn() => $build(new ProbeStoredDependency()), 'Property \'everyMonths\': acceptStored() names an unknown dependency (plannedValues)');

	}

	/** build() ne contrôle que ce qu'il construit : chaque déclaration du produit se contrôle ici, sans attendre son écran. */
	public function testEveryDeclarationIsValid(): void {

		$declared = 0;
		$written = 0;

		foreach(array_keys(\Package::getList()) as $package) {

			foreach(glob(\Package::getPath($package).'/module/*.e.php') as $path) {

				$count = preg_match_all('/->(accept|keep)Stored\(/', file_get_contents($path));

				if($count === 0) {
					continue;
				}

				$written += $count;

				$class = '\\'.$package.'\\'.basename($path, '.e.php');
				$properties = \Element::declaredFor($class);

				// Les noms que validateStored() admet comme dépendances
				$l = new \PropertyList();
				array_walk($properties, fn(\Property $property, string $name) => $l->property($name));

				foreach($properties as $property) {

					$n = (int)($property->storedSteps !== NULL) + (int)($property->keptSteps !== NULL);

					if($n === 0) {
						continue;
					}

					$declared += $n;

					try {
						$property->validateStored($class::model(), $l);
					} catch(\Exception $e) {
						$this->assertFail($class.' : '.$e->getMessage());
					}

				}

			}

		}

		$this->assertTrue($written > 0, 'le relevé trouve des déclarations');
		$this->assertEquals($written, $declared, 'chaque déclaration écrite est contrôlée');

	}

	/** Sans élément relu sous verrou, rien ne se compare : le relevé reste vide, sans erreur, et tout se juge. */
	public function testNothingIsToldWithoutALockedElement(): void {

		// La lecture d'une route charge la correspondance de la ressource
		$this->callApi('GET', 'toolList', get: ['limit' => 1]);

		$data = new \ApiData(['class' => \work\Tool_0_1betaApi::class], new \api\AccessToken());
		$data->e = new \work\Tool();
		$data->module = $data->e->getModule();
		$data->body = ['routineValue' => NULL];

		$l = new \PropertyList('update', 'api');
		$data->api->convertProperties($data, ['routineValue'], $l);

		$this->assertFalse($l->isStored(\Element::declaredFor($data->module)['routineValue'], []));

	}

	/**
	 * La route relève ce qui change avant de construire. Le nom du réglage se construit avant sa valeur : relevé pendant la
	 * construction, il vaudrait déjà celui de l'élément, et passerait pour inchangé.
	 */
	public function testTheRouteTellsWhatChanges(): void {

		$action = fn(string $fqn): int => \work\ActionLib::getByStructure($this->eStructure, fqn: $fqn)['id'];
		$treatment = $action(ACTION_TRAITEMENT);

		$create = $this->callApi('POST', 'tool', ['name' => 'Matériel relu '.uniqid(), 'action' => $treatment, 'stock' => NULL, 'comment' => NULL, 'routineName' => NULL, 'routineValue' => NULL]);

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		$get = ['id' => $create['body']['id']];
		$read = fn(): array => $this->callApi('GET', 'tool/{id}', get: $get)['body'];
		$put = fn(array $changes): array => $this->callApi('PUT', 'tool/{id}', $changes + $read(), $get);

		$response = $put(['routineName' => 'sprayer']);

		$this->assertEquals([400, ['Tool::routineValue.routine']], [$response['status'], array_column($response['body'], 'code')], 'le nom change, la valeur vide se juge : '.json_encode($response['body']));

		// Un réglage sans valeur, que la construction refuse : par le modèle, comme une ligne plus ancienne que la règle
		\work\Tool::model()->update(new \work\Tool($get), ['routineName' => 'sprayer', 'routineValue' => NULL]);

		$response = $put(['comment' => 'Relu']);

		$this->assertEquals([200, 'Relu', 'sprayer', NULL], [$response['status'], $response['body']['comment'] ?? NULL, $response['body']['routineName'] ?? NULL, $response['body']['routineValue'] ?? NULL], json_encode($response['body']));

		$response = $put(['action' => $action(ACTION_SEMIS_PEPINIERE), 'routineName' => 'tray']);

		$this->assertEquals([400, ['Tool::routineValue.routine']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

		// La création n'a rien d'enregistré
		$response = $this->callApi('POST', 'tool', ['name' => 'Matériel neuf '.uniqid(), 'action' => $treatment, 'stock' => NULL, 'comment' => NULL, 'routineName' => 'sprayer', 'routineValue' => NULL]);

		$this->assertEquals([400, ['Tool::routineValue.routine']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

	}

}
?>
