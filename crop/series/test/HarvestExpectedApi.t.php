<?php
namespace series;

/**
 * La récolte prévue qu'un client envoie par l'API dure deux ans au plus, comme celle du formulaire. L'API enregistrait
 * une récolte de n'importe quelle durée, à la création d'une série ou d'une culture comme à sa modification.
 *
 * Des cultures déjà enregistrées la dépassent, et d'autres gardent leurs semaines sous des clés, que l'API rend en
 * objet : un client les renvoie telles qu'il les a lues.
 *
 * Lancement : dev/test package=series file=HarvestExpectedApi
 */
class HarvestExpectedApiTest extends SeriesFixtureTest {

	const HARVEST = ['harvestPeriodExpected', 'harvestMonthsExpected', 'harvestWeeksExpected'];

	/**
	 * Par période, la liste qui porte la récolte, une récolte de deux ans pile, et la même avec un mois ou une semaine de
	 * plus. La fin y précède le début : l'ordre de la liste ne compte pas. Toutes commencent l'année d'avant la saison et
	 * finissent l'année d'après au plus tard, sans quoi CultivationLib::acceptHarvestSeason() les refuserait d'abord.
	 */
	private function getSpans(): array {

		$season = $this->getSeason();
		$getWeek = fn(int $interval): string => date('o-\WW', strtotime(($season - 1).'-W10 + '.$interval.' weeks'));

		return [
			Cultivation::MONTH => ['harvestMonthsExpected', [$season.'-12', ($season - 1).'-01'], [($season + 1).'-01', ($season - 1).'-01']],
			Cultivation::WEEK => ['harvestWeeksExpected', [$getWeek(104), ($season - 1).'-W10'], [$getWeek(105), ($season - 1).'-W10']],
		];

	}

	/** Une récolte donnée par une seule des deux listes, l'autre laissée au calcul. */
	private function getHarvest(string $period, ?array $periods): array {

		return [
			'harvestPeriodExpected' => $period,
			'harvestMonthsExpected' => ($period === Cultivation::MONTH) ? $periods : NULL,
			'harvestWeeksExpected' => ($period === Cultivation::WEEK) ? $periods : NULL
		];

	}

	private function getCultivationBody(array $harvest): array {

		return $harvest + [
			'plant' => $this->createPlant()['id'],
			'varietiesUnit' => Cultivation::PERCENT,
			'varietiesTool' => NULL,
			'varieties' => [],
			'distance' => Cultivation::SPACING,
			'density' => NULL,
			'rows' => NULL,
			'plantSpacing' => 30,
			'rowSpacing' => 40,
			'seedling' => Cultivation::YOUNG_PLANT,
			'seedlingSeeds' => 2,
			'mainUnit' => Cultivation::KG,
			'yieldExpected' => NULL
		];

	}

	private function post(array $harvest): array {
		return $this->callApi('POST', 'seriesCultivation', body: ['series' => $this->createSeries()['id']] + $this->getCultivationBody($harvest));
	}

	private function put(int $id, array $harvest): array {
		return $this->callApi('PUT', 'seriesCultivation/{id}', body: ['properties' => self::HARVEST] + $harvest, get: ['id' => $id]);
	}

	private function createRecorded(array $harvest): int {

		$id = $this->createCultivation($this->createSeries())['id'];

		$this->record($id, $harvest);

		return $id;

	}

	/** Hors build(), qui refuserait une récolte trop longue et rangerait des semaines sous des clés. */
	private function record(int $id, array $harvest): void {

		Cultivation::model()->whereId($id)->update($harvest);

		$this->assertEquals($harvest, $this->getRecorded($id), 'la récolte est en base telle quelle');

	}

	private function getRecorded(int $id): array {

		return Cultivation::model()
			->select(self::HARVEST)
			->whereId($id)
			->get()
			->extracts(self::HARVEST);

	}

	private function read(int $id): array {
		return $this->callApi('GET', 'seriesCultivation/{id}', get: ['id' => $id])['body'];
	}

	private function assertSpan(string $property, array $response, string $label): void {

		$this->assertEquals([400, ['Cultivation::'.$property.'.span']], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));
		$this->assertEquals(AlertUi::getError('Cultivation::harvestWeeksExpected.span'), $response['body'][0]['message'] ?? NULL, $label.', la phrase de l\'écran');

	}

	/** Une culture se crée avec ses mois ou ses semaines, l'autre liste restant nulle. */
	public function testCreateIsBoundToTwoYears(): void {

		foreach($this->getSpans() as $period => [$property, $periods, $periodsBeyond]) {

			$before = Cultivation::model()->whereStructure($this->eStructure)->count();

			$this->assertSpan($property, $this->post($this->getHarvest($period, $periodsBeyond)), $period);
			$this->assertEquals($before, Cultivation::model()->whereStructure($this->eStructure)->count(), 'la culture ne se crée pas');

			$response = $this->post($this->getHarvest($period, $periods));

			$this->assertEquals([201, $periods], [$response['status'], $response['body'][$property] ?? NULL], $period.' sur deux ans : '.json_encode($response['body']));

		}

	}

	/**
	 * Seule la liste de la période choisie se juge, quand elle est remplie : l'autre se calcule, et une période inconnue ne
	 * dit pas laquelle lire.
	 */
	public function testOnlyTheHarvestReadIsJudged(): void {

		$season = $this->getSeason();
		$short = ['harvestMonthsExpected' => [$season.'-06'], 'harvestWeeksExpected' => [$season.'-W23']];

		foreach($this->getSpans() as $period => [$property, , $periodsBeyond]) {

			$periodOther = ($period === Cultivation::MONTH) ? Cultivation::WEEK : Cultivation::MONTH;
			$warnings = \dev\ErrorPhpLib::countErrors();

			$response = $this->post(['harvestPeriodExpected' => $periodOther, $property => $periodsBeyond] + $short);
			$this->assertEquals(201, $response['status'], $property.' avec '.$periodOther.' : '.json_encode($response['body']));

			foreach([NULL, []] as $periods) {

				$response = $this->post($this->getHarvest($period, $periods));
				$this->assertEquals(201, $response['status'], $period.', '.json_encode($periods).' : '.json_encode($response['body']));

			}

			$response = $this->post(['harvestPeriodExpected' => 'x', $property => $periodsBeyond] + $short);

			$this->assertEquals([400, ['Cultivation::harvestPeriodExpected.check']], [$response['status'], array_column($response['body'], 'code')], $property.' sans période : '.json_encode($response['body']));

			$this->assertEquals(0, \dev\ErrorPhpLib::countErrors() - $warnings, 'aucun avertissement PHP');

		}

	}

	/** Une série arrive avec ses cultures : une seule trop longue suffit à la refuser, quel que soit son rang. */
	public function testSeriesCreateIsBoundToTwoYears(): void {

		$post = fn(array $cultivations): array => $this->callApi('POST', 'series', body: [
			'sequence' => NULL,
			'name' => 'Série du décor',
			'cycle' => Series::ANNUAL,
			'use' => Series::BLOCK,
			'mode' => Series::OPEN_FIELD,
			'season' => $this->getSeason(),
			'areaTarget' => 100,
			'lengthTarget' => NULL,
			'bedWidth' => NULL,
			'alleyWidth' => NULL,
			'cultivations' => $cultivations
		]);

		foreach($this->getSpans() as $period => [$property, $periods, $periodsBeyond]) {

			$before = Series::model()->whereStructure($this->eStructure)->count();
			$cultivations = [$this->getCultivationBody($this->getHarvest($period, $periods)), $this->getCultivationBody($this->getHarvest($period, $periodsBeyond))];

			$this->assertSpan($property, $post($cultivations), $period.', la seconde');
			$this->assertSpan($property, $post(array_reverse($cultivations)), $period.', la première');
			$this->assertEquals($before, Series::model()->whereStructure($this->eStructure)->count(), 'la série ne se crée pas');

			$response = $post([$cultivations[0]]);

			if($this->assertEquals(201, $response['status'], $period.' sur deux ans : '.json_encode($response['body']))) {
				$this->assertEquals([$periods], Cultivation::model()->select($property)->whereSeries($response['body']['id'])->getCollection()->getColumn($property));
			}

		}

	}

	/** Une modification donne ses mois ou ses semaines, l'autre liste restant nulle. */
	public function testUpdateIsBoundToTwoYears(): void {

		foreach($this->getSpans() as $period => [$property, $periods, $periodsBeyond]) {

			$id = $this->createCultivation($this->createSeries())['id'];

			$this->assertEquals(200, $this->put($id, $this->getHarvest(Cultivation::MONTH, [$this->getSeason().'-06']))['status']);
			$before = $this->getRecorded($id);

			$this->assertSpan($property, $this->put($id, $this->getHarvest($period, $periodsBeyond)), $period);
			$this->assertEquals($before, $this->getRecorded($id), 'la récolte reste');

			$response = $this->put($id, $this->getHarvest($period, $periods));

			$this->assertEquals([200, $periods], [$response['status'], $this->getRecorded($id)[$property]], $period.' sur deux ans : '.json_encode($response['body']));

		}

	}

	/** Une récolte de trois ans déjà enregistrée ne bloque pas le client qui modifie autre chose et renvoie le reste. */
	public function testLongHarvestIsSentBack(): void {

		$season = $this->getSeason();
		$months = [$season.'-06', ($season + 3).'-06'];
		$weeks = [$season.'-W23', ($season + 3).'-W23'];

		// Plus de deux ans entre l'année d'avant la saison et celle d'après : seule la durée les refuse
		$cases = [
			Cultivation::MONTH => ['harvestMonthsExpected', $months, [[($season - 1).'-01', ($season + 1).'-12'], [($season - 1).'-06', ($season + 1).'-09']]],
			Cultivation::WEEK => ['harvestWeeksExpected', $weeks, [[($season - 1).'-W01', ($season + 1).'-W52'], [($season - 1).'-W23', ($season + 1).'-W36']]],
		];

		foreach($cases as $period => [$property, $periods, $periodsBeyond]) {

			$id = $this->createRecorded(['harvestPeriodExpected' => $period, 'harvestMonthsExpected' => $months, 'harvestWeeksExpected' => $weeks]);

			$body = array_intersect_key($this->read($id), array_flip(CultivationLib::getPropertiesUpdate('api')));
			$response = $this->callApi('PUT', 'seriesCultivation/{id}', body: ['yieldExpected' => 12.5] + $body, get: ['id' => $id]);

			$this->assertEquals([200, 12.5], [$response['status'], $response['body']['yieldExpected'] ?? NULL], $period.', le corps entier : '.json_encode($response['body']));
			$this->assertEquals($periods, $this->getRecorded($id)[$property], 'la récolte reste');

			$harvest = array_intersect_key($this->read($id), array_flip(self::HARVEST));

			foreach($periodsBeyond as $periodsNew) {
				$this->assertSpan($property, $this->put($id, [$property => $periodsNew] + $harvest), $period.', '.implode(' à ', $periodsNew));
			}

		}

	}

	/** Un client renvoie en objet les semaines qu'il a lues en objet : elles s'enregistrent en liste. */
	public function testKeyedHarvestIsStoredAsList(): void {

		$season = $this->getSeason();
		$keyed = ['harvestPeriodExpected' => Cultivation::WEEK, 'harvestMonthsExpected' => [$season.'-06'], 'harvestWeeksExpected' => [0 => $season.'-W23', 2 => $season.'-W25']];
		$list = [$season.'-W23', $season.'-W25'];

		$id = $this->createRecorded($keyed);
		$read = array_intersect_key($this->read($id), array_flip(self::HARVEST));

		$this->assertEquals($keyed['harvestWeeksExpected'], $read['harvestWeeksExpected'], 'le client lit des clés');

		$response = $this->put($id, $read);

		$this->assertEquals([200, $list], [$response['status'], $response['body']['harvestWeeksExpected'] ?? NULL], json_encode($response['body']));
		$this->assertEquals($list, $this->getRecorded($id)['harvestWeeksExpected'], 'une liste en base');

		// La récolte passe aux mois relus : les semaines relues avec elle ne sont pas une valeur nouvelle
		$this->record($id, $keyed);
		$response = $this->put($id, ['harvestPeriodExpected' => Cultivation::MONTH] + $read);

		$this->assertEquals([200, [$season.'-06']], [$response['status'], $response['body']['harvestMonthsExpected'] ?? NULL], json_encode($response['body']));

		// Des mois changés à côté des semaines relues se perdraient, et restent refusés
		$this->record($id, $keyed);

		foreach([$keyed['harvestWeeksExpected'], $list] as $weeks) {

			$response = $this->put($id, ['harvestMonthsExpected' => [$season.'-08'], 'harvestWeeksExpected' => $weeks] + $read);

			$this->assertEquals([400, ['Cultivation::harvestMonthsExpected.unavailable']], [$response['status'], array_column($response['body'], 'code')], json_encode($weeks).' : '.json_encode($response['body']));
			$this->assertEquals($keyed, $this->getRecorded($id), 'le refus n\'écrit rien');

		}

		// Une récolte longue sous des clés se renvoie aussi
		$weeks = [0 => $season.'-W23', 5 => ($season + 3).'-W23'];

		$this->record($id, array_replace($keyed, ['harvestWeeksExpected' => $weeks]));
		$response = $this->put($id, array_intersect_key($this->read($id), array_flip(self::HARVEST)));

		$this->assertEquals([200, array_values($weeks)], [$response['status'], $response['body']['harvestWeeksExpected'] ?? NULL], json_encode($response['body']));

		// Une création range de même les mois
		$response = $this->post($this->getHarvest(Cultivation::MONTH, [1 => $season.'-06', 3 => $season.'-07']));

		$this->assertEquals([201, [$season.'-06', $season.'-07']], [$response['status'], $response['body']['harvestMonthsExpected'] ?? NULL], json_encode($response['body']));

	}

	/** Un itinéraire qui récolte deux fois la même semaine n'en donne qu'une à la série, sans trou dans la liste. */
	public function testHarvestOfSequenceIsStoredAsList(): void {

		if($this->requireAction(ACTION_RECOLTE) === FALSE) {
			return;
		}

		$season = $this->getSeason();
		$weeks = [$season.'-W20', $season.'-W22'];

		$eSequence = $this->createSequence(1, 'Itinéraire à récoltes '.uniqid());
		$eCrop = $this->getCrops($eSequence)->first();

		foreach([22, 20, 20] as $week) {
			$this->createFlow($eSequence, $eCrop, ACTION_RECOLTE, $week);
		}

		$response = $this->callApi('POST', 'series', body: ['season' => $season, 'sequence' => $eSequence['id'], 'lengthTarget' => 25]);

		if($this->assertEquals(201, $response['status'], json_encode($response['body'])) === FALSE) {
			return;
		}

		$id = Cultivation::model()
			->select('id')
			->whereSeries($response['body']['id'])
			->get()['id'];

		$this->assertEquals($weeks, $this->getRecorded($id)['harvestWeeksExpected'], 'une liste en base');
		$this->assertEquals($weeks, $this->read($id)['harvestWeeksExpected'], 'une liste rendue');

	}

}
?>
