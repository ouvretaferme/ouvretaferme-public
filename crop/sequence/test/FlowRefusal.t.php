<?php
namespace sequence;

require_once __DIR__.'/../../../base/structure/test/PageReplayFixture.php';

/**
 * Le refus d'une intervention d'itinéraire dit ce qui ne va pas, au tiers comme à l'écran : une fréquence oubliée, un
 * produit mal désigné, une récolte sans production, une semaine hors de l'itinéraire. Sans phrase à elle, l'écran marquait
 * le champ sans un mot, et l'API répondait que la valeur n'est pas acceptée.
 *
 * Lancement : dev/test package=sequence file=FlowRefusal
 */
class FlowRefusalTest extends \series\SeriesFixtureTest {

	use \structure\PageReplayFixture;

	const WEEK = ['weekOnly' => 8, 'yearOnly' => 0];
	const PERIOD = ['weekStart' => 10, 'yearStart' => 0, 'weekStop' => 32, 'yearStop' => 0, 'frequency' => Flow::W2];

	const PERIOD_PROPERTIES = ['weekOnly', 'yearOnly', 'weekStart', 'yearStart', 'weekStop', 'yearStop', 'frequency'];
	const SEASON_PROPERTIES = ['seasonOnly', 'seasonStart', 'seasonStop'];
	const ACTION_PROPERTIES = ['action', 'methods', 'tools', 'products', 'fertilizer'];

	protected function getTransactionModel(): \ModuleModel {
		return new SequenceModel();
	}

	private function requireDecor(): bool {

		return (
			$this->requireMember() and
			$this->requireAction(ACTION_PLANTATION) and
			$this->requireAction(ACTION_RECOLTE) and
			$this->requireAction(ACTION_FERTILISATION)
		);

	}

	/** Une période sans fréquence se refuse sur sa fréquence, à la création comme en modification, et s'enregistre avec elle. */
	public function testMissingFrequencyIsNamed(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'annuel' => [$this->getSequence(), []],
			'pérenne' => [$this->getSequencePerennial(), ['yearStart' => NULL, 'yearStop' => NULL, 'seasonOnly' => 1]]
		] as $label => [$eSequence, $more]) {

			$period = $more + self::PERIOD;

			$this->assertPost(['Flow::frequency.empty' => 'fréquence'], ['frequency' => NULL] + $period, $eSequence, $label);

			$flow = $this->createByApi($this->getBody($period, $eSequence));
			$before = $this->read($flow);

			$response = $this->put($flow, self::PERIOD_PROPERTIES, ['frequency' => NULL]);

			$this->assertRefusals(['Flow::frequency.empty' => 'fréquence'], $response, $label.', en modification');
			$this->assertEquals($before, $this->read($flow), $label.' : rien ne s\'écrit');

		}

	}

	/** La fréquence, la semaine et la saison refusées disent les valeurs admises. */
	public function testAdmittedValuesAreSaid(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$this->assertPost(['Flow::frequency.check' => implode(', ', [Flow::W1, Flow::W2, Flow::W3, Flow::W4]).' ou '.Flow::M1], ['frequency' => 'w5'] + self::PERIOD);

		$this->assertPost(['Flow::weekOnly.check' => '1 à 52'], ['weekOnly' => 53] + self::WEEK);
		$this->assertPost(['Flow::weekStart.check' => '1 à 52'], ['weekStart' => 0] + self::PERIOD);
		$this->assertPost(['Flow::weekStop.check' => '1 à 52'], ['weekStop' => 53] + self::PERIOD);

		$this->assertPost(['Flow::yearOnly.check' => '-1, 0 ou 1'], ['yearOnly' => 'n'] + self::WEEK);
		$this->assertPost(['Flow::yearStart.check' => '-1, 0 ou 1'], ['yearStart' => 'n'] + self::PERIOD);
		$this->assertPost(['Flow::yearStop.check' => '-1, 0 ou 1'], ['yearStop' => 'n'] + self::PERIOD);

		$eSequence = $this->getSequencePerennial();
		$season = ['weekOnly' => 8, 'yearOnly' => NULL];

		$this->assertPost(['Flow::seasonOnly.check' => '1 à 100'], $season + ['seasonOnly' => 101], $eSequence);
		$this->assertPost(['Flow::seasonStart.check' => '1 à 100'], $season + ['seasonStart' => 101], $eSequence);
		$this->assertPost(['Flow::seasonStop.check' => '1 à 100'], $season + ['seasonStart' => 1, 'seasonStop' => 101], $eSequence);

		$this->createByApi($this->getBody(['weekOnly' => 52, 'yearOnly' => 0]));
		$this->createByApi($this->getBody($season + ['seasonOnly' => 100], $eSequence));

	}

	/** Chaque refus d'une année dit les semaines de cette année-là, et la première comme la dernière sont acceptées. */
	public function testTheSaidWeekIsAccepted(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$before = 'N-1, indiquez une semaine de 26 à 52';
		$after = 'N+1, indiquez une semaine de 1 à 26';

		foreach([
			'weekOnly.consistency0' => [$before, ['weekOnly' => 25, 'yearOnly' => -1], [['weekOnly' => 26], ['weekOnly' => 52]]],
			'weekOnly.consistency2' => [$after, ['weekOnly' => 27, 'yearOnly' => 1], [['weekOnly' => 1], ['weekOnly' => 26]]],
			'weekStart.consistency0' => [$before, ['weekStart' => 25, 'yearStart' => -1] + self::PERIOD, [['weekStart' => 26], ['weekStart' => 52]]],
			'weekStop.consistency2' => [$after, ['weekStop' => 27, 'yearStop' => 1] + self::PERIOD, [['weekStop' => 1], ['weekStop' => 26]]],
			'weekStop.consistency0' => [$before, ['weekStart' => 26, 'yearStart' => -1, 'weekStop' => 25, 'yearStop' => -1] + self::PERIOD, [['weekStop' => 52]]],
			'weekStart.consistency2' => [$after, ['weekStart' => 27, 'yearStart' => 1, 'weekStop' => 26, 'yearStop' => 1] + self::PERIOD, [['weekStart' => 1]]],
		] as $refusal => [$said, $refused, $accepted]) {

			$response = $this->post($refused);
			$messages = array_column($response['body'], 'message', 'code');

			$this->assertEquals(400, $response['status'], $refusal);
			$this->assertSaid($said, $messages['Flow::'.$refusal] ?? '', $refusal.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

			foreach($accepted as $weeks) {
				$this->createByApi($this->getBody($weeks + $refused));
			}

		}

	}

	/** Un numéro d'AMM n'est jamais accepté ici, et aucun des deux refus d'un produit ne le propose. */
	public function testProductIsDesignatedByItsReference(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach([
			'Flow::products.type' => ['compost'],
			'Flow::products.unavailable' => ['amm-2190018']
		] as $code => $products) {

			$response = $this->assertPost([$code => 'référence'], ['action' => $this->getAction(ACTION_FERTILISATION)['id'], 'products' => $products] + self::WEEK);
			$this->assertFalse(str_contains($response['body'][0]['message'], 'AMM'), $code.' : '.$response['body'][0]['message']);

		}

	}

	/** Une récolte sans production se refuse sur la production, seule en faute. Une autre action peut valoir pour tout l'itinéraire. */
	public function testHarvestWithoutCropIsNamed(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$harvest = $this->getAction(ACTION_RECOLTE)['id'];

		$this->assertPost(['Flow::crop.empty' => 'production récoltée'], ['action' => $harvest, 'crop' => NULL] + self::WEEK);

		$this->createByApi($this->getBody(['action' => $harvest] + self::WEEK));
		$this->createByApi($this->getBody(['crop' => NULL] + self::WEEK));

	}

	/** La production d'un autre itinéraire, ou aucune production, se refuse en modification, et la production reste. */
	public function testCropOfAnotherSequenceIsNamed(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$flow = $this->createByApi($this->getBody(self::WEEK));
		$before = $this->read($flow);

		foreach([
			'Flow::crop.harvest' => $this->getCrops($this->createSequence())->first()['id'],
			'Flow::crop.check' => 'tomate'
		] as $code => $crop) {

			$this->assertRefusals([$code => 'production de l\'itinéraire'], $this->put($flow, ['crop'], ['crop' => $crop]), $code);
			$this->assertEquals($before, $this->read($flow), $code.' : rien ne s\'écrit');

		}

	}

	/**
	 * Une action refusée l'est seule, à la création comme en modification : la production, la période et les listes envoyées
	 * avec elle ne sont pas mises en cause, que ces listes soient vides, justes ou fausses.
	 */
	public function testRefusedActionStaysAlone(): void {

		if($this->requireDecor() === FALSE or $this->requireStructureForeign() === FALSE) {
			return;
		}

		$eAction = $this->getAction(ACTION_PLANTATION);

		// Une plantation comme celle de la structure, à une autre structure
		$eActionForeign = new \work\Action($eAction->extracts(['name', 'categories']) + [
			'structure' => $this->getStructureForeign()
		]);
		\work\Action::model()->insert($eActionForeign);

		$eMethod = new \work\Method(['structure' => $this->eStructure, 'name' => 'Méthode du décor '.uniqid(), 'action' => $eAction]);
		\work\MethodLib::create($eMethod);

		$eTool = new \work\Tool([
			'structure' => $this->eStructure, 'name' => 'Matériel du décor '.uniqid(), 'action' => $eAction,
			'stock' => NULL, 'comment' => NULL, 'routineName' => NULL, 'routineValue' => NULL
		]);
		\work\ToolLib::create($eTool);

		$lists = ['methods' => [$eMethod['id']], 'tools' => [$eTool['id']]];

		$flow = $this->createByApi($this->getBody($lists + self::WEEK));
		$before = $this->read($flow);

		$this->assertEquals($lists, array_intersect_key($before, $lists), 'témoin : les deux listes sont justes');

		// Un matériel n'est pas un produit
		$filled = $lists + ['products' => [$eTool['id']], 'fertilizer' => ['n' => 10]] + self::PERIOD;
		$properties = ['crop', ...self::ACTION_PROPERTIES, ...self::PERIOD_PROPERTIES];

		foreach([
			'aucune action' => [NULL, 'Flow::action.check', 'Choisissez une intervention'],
			'action mal écrite' => ['plantation', 'Flow::action.check', 'Choisissez une intervention'],
			'action d\'une autre structure' => [$eActionForeign['id'], 'Flow::action.usable', 'de votre structure']
		] as $label => [$action, $code, $said]) {

			foreach([$label.', listes vides' => self::WEEK, $label.', listes remplies' => $filled] as $sent => $more) {

				$more = ['action' => $action] + $more;

				$this->assertPost([$code => $said], $more, label: $sent);

				$this->assertRefusals([$code => $said], $this->put($flow, $properties, array_intersect_key($this->getBody($more), array_flip($properties))), $sent.', en modification');
				$this->assertEquals($before, $this->read($flow), $sent.' : rien ne s\'écrit');

			}

		}

	}

	/** Le formulaire envoyé avec un oubli dit lequel, sous un champ qu'il montre, et n'enregistre rien. */
	public function testTheFormSaysWhatIsMissing(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eSequence = $this->createSequence();
		$form = $this->getForm('create', ['sequence' => $eSequence['id']]);

		$input = [
			'sequence' => $eSequence['id'],
			'crop' => $this->getCrops($eSequence)->first()['id'],
			'action' => $this->getAction(ACTION_PLANTATION)['id'],
			'period' => 'only',
			'weekOnlyWeek' => '8',
			'yearOnly' => '0',
			'yearStart' => '0',
			'yearStop' => '0',
			'frequency' => Flow::W1,
			'description' => ''
		];

		$interval = ['period' => 'interval', 'weekStartWeek' => '10', 'weekStopWeek' => '14'];

		foreach([
			'sans fréquence' => [['frequency' => ''] + $interval, 'frequency', 'Indiquez la fréquence'],
			'sans intervention' => [['action' => ''], 'action', 'Choisissez une intervention'],
			'semaine 53' => [['weekOnlyWeek' => '53'], 'weekOnly', '1 à 52'],
			'début avant la semaine 26' => [['weekStartWeek' => '25', 'yearStart' => '-1'] + $interval, 'weekStart', 'N-1, indiquez une semaine de 26 à 52'],
		] as $label => [$more, $wrapper, $said]) {

			$this->assertForm($wrapper, $said, $form, $this->play('doCreate', $more + $input), $label);
			$this->assertEquals(0, Flow::model()->whereSequence($eSequence)->count(), $label.' : rien ne s\'enregistre');

		}

		$this->assertSaved($this->play('doCreate', $interval + $input), 'la même période avec sa fréquence');
		$this->assertEquals(1, Flow::model()->whereSequence($eSequence)->count());

	}

	/** Une récolte passée à « Toutes les productions » se refuse sous la production, et garde la sienne. */
	public function testTheFormAsksForTheHarvestedCrop(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		$eSequence = $this->createSequence();
		$eCrop = $this->getCrops($eSequence)->first();
		$eFlow = $this->createFlow($eSequence, $eCrop, ACTION_RECOLTE, 30);

		$input = [
			'id' => $eFlow['id'],
			'action' => $this->getAction(ACTION_RECOLTE)['id'],
			'period' => 'only',
			'weekOnlyWeek' => '31',
			'yearOnly' => '0',
			'description' => ''
		];

		$this->assertForm('crop', 'production récoltée', $this->getForm('update', ['id' => $eFlow['id']]), $this->play('doUpdate', ['crop' => ''] + $input), 'toutes les productions');

		$eFlow = FlowLib::getById($eFlow['id']);
		$this->assertEquals([$eCrop['id'], 30], [$eFlow['crop']['id'], $eFlow['weekOnly']], 'la récolte refusée garde sa production et sa semaine');

		$this->assertSaved($this->play('doUpdate', ['crop' => $eCrop['id']] + $input), 'la récolte de sa production');

	}

	/** Décaler ou supprimer une sélection vide demande une intervention. */
	public function testAnEmptySelectionIsNamed(): void {

		if($this->requireDecor() === FALSE) {
			return;
		}

		foreach(['incrementWeekCollection' => 'GET', 'doIncrementWeekCollection' => 'POST', 'doDeleteCollection' => 'POST'] as $name => $method) {

			$thrown = $this->play($name, ['ids' => [], 'increment' => '2'], $method);

			$this->assertEquals(['Flow::flows.check'], array_keys($this->getSaid($thrown)), $name.' : '.$this->describeThrown($thrown));
			$this->assertSaid('au moins une intervention', $this->getSaid($thrown)['Flow::flows.check'][0] ?? '', $name);

		}

	}

	private function getSequencePerennial(): Sequence {

		return $this->once('sequencePerennialRefusal', function() {

			$response = $this->callApi('POST', 'sequence', body: [
				'name' => 'Itinéraire pérenne du décor '.uniqid(),
				'cycle' => Sequence::PERENNIAL,
				'perennialLifetime' => 100,
				'description' => NULL,
				'use' => Sequence::BED,
				'bedWidth' => 80,
				'alleyWidth' => 40,
				'plantsList' => [$this->createPlant()['id']]
			]);

			$this->assertEquals(201, $response['status'], json_encode($response['body']));

			return SequenceLib::getById($response['body']['id']);

		});

	}

	/** Une plantation de la première production, sans semaine ni saison : chaque cas pose les siennes. */
	private function getBody(array $more, Sequence $eSequence = new Sequence()): array {

		if($eSequence->empty()) {
			$eSequence = $this->getSequence();
		}

		return $more + [
			'sequence' => $eSequence['id'],
			'crop' => $this->getCrops($eSequence)->first()['id'],
			'action' => $this->getAction(ACTION_PLANTATION)['id'],
			'methods' => [],
			'tools' => [],
			'products' => [],
			'description' => NULL,
			'fertilizer' => NULL
		] + array_fill_keys([...self::PERIOD_PROPERTIES, ...self::SEASON_PROPERTIES], NULL);

	}

	private function post(array $more, Sequence $eSequence = new Sequence()): array {
		return $this->callApi('POST', 'sequenceFlow', body: $this->getBody($more, $eSequence));
	}

	private function createByApi(array $body): array {

		$response = $this->callApi('POST', 'sequenceFlow', body: $body);

		$this->assertEquals(201, $response['status'], json_encode($response['body'], JSON_UNESCAPED_UNICODE));

		return $response['body'];

	}

	private function read(array $flow): array {
		return $this->callApi('GET', 'sequenceFlow/{id}', get: ['id' => $flow['id']])['body'];
	}

	private function put(array $flow, array $properties, array $more): array {

		return $this->callApi('PUT', 'sequenceFlow/{id}',
			body: ['properties' => $properties] + $more + array_intersect_key($this->read($flow), array_flip($properties)),
			get: ['id' => $flow['id']]
		);

	}

	/**
	 * L'intervention envoyée se refuse par ces seuls codes, chacun avec ce que sa phrase doit dire, et rien ne se crée.
	 *
	 * @param array<string, string> $refusals
	 */
	private function assertPost(array $refusals, array $more, Sequence $eSequence = new Sequence(), string $label = ''): array {

		$count = Flow::model()->whereStructure($this->eStructure)->count();
		$response = $this->post($more, $eSequence);

		$this->assertRefusals($refusals, $response, $label);
		$this->assertEquals($count, Flow::model()->whereStructure($this->eStructure)->count(), $label.' '.array_key_first($refusals).' : rien ne se crée');

		return $response;

	}

	private function assertRefusals(array $refusals, array $response, string $label): void {

		$messages = array_column($response['body'], 'message', 'code');

		$this->assertEquals([400, array_keys($refusals)], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body'], JSON_UNESCAPED_UNICODE));

		foreach($refusals as $code => $said) {
			$this->assertSaid($said, $messages[$code] ?? '', $label.' '.$code);
		}

	}

	private function assertSaid(string $said, string $message, string $label): void {
		$this->assertTrue(str_contains($message, $said), $label.' : « '.$message.' » ne dit pas « '.$said.' »');
	}

	private function play(string $name, array $input, string $method = 'POST'): \Throwable {
		return $this->replayPage('sequence/flow', $name, $method, $this->getMember(), ['structure' => $this->eStructure['id']] + $input);
	}

	/** Le formulaire que rend la page. */
	private function getForm(string $name, array $input): string {

		$thrown = $this->play($name, $input, 'GET');

		$this->assertTrue($thrown instanceof \ViewAction, 'la page '.$name.' ne s\'ouvre pas : '.$this->describeThrown($thrown));

		$data = new \ReflectionProperty(\ViewAction::class, 'data')->getValue($thrown);

		$panel = match($name) {
			'create' => new FlowUi()->create($data->e, $data->cAction, $data->cFlowImplantation),
			'update' => new FlowUi()->update($data->eSequence, $data->e, $data->cAction, $data->cFlowImplantation)
		};

		return $panel->body;

	}

	/** Ce que l'écran reçoit d'un refus, son code => [sa phrase, le champ visé]. */
	private function getSaid(\Throwable $thrown): array {

		if($thrown instanceof \FailAction === FALSE) {
			return [];
		}

		return array_map(fn(array $fail) => [$fail[1], $fail[2]], array_column($thrown->getFailWatch()->format(), NULL, 0));

	}

	private function assertForm(string $wrapper, string $said, string $form, \Throwable $thrown, string $label): void {

		$refusals = array_values($this->getSaid($thrown));

		$this->assertEquals([$wrapper], array_column($refusals, 1), $label.' : '.$this->describeThrown($thrown));
		$this->assertSaid($said, $refusals[0][0] ?? '', $label);
		$this->assertEquals(1, preg_match('/data-wrapper="([^"]* )?'.$wrapper.'( [^"]*)?"/', $form), $label.' : le formulaire montre le champ '.$wrapper);

	}

	private function assertSaved(\Throwable $thrown, string $label): void {
		$this->assertTrue($thrown instanceof \FailAction === FALSE and $thrown instanceof \Action, $label.' s\'enregistre : '.$this->describeThrown($thrown));
	}

}
?>
