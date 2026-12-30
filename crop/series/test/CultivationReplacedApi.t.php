<?php
namespace series;

/**
 * Une valeur que la conduite, l'implantation ou la période de récolte d'une culture n'emploie pas était écartée derrière
 * un 200 ou un 201 : elle est maintenant refusée sous le nom de son champ. Des mois envoyés avec la période en semaines
 * et sans semaines effaçaient même la récolte prévue.
 *
 * La densité d'une culture en écartements, et les mois ou les semaines que la période ne choisit pas, se calculent :
 * une culture relue les porte, et se renvoie avec un seul écartement ou une seule liste modifiés. La densité est refusée
 * quand elle ne suit aucun écartement que le calcul lit, qui dépend de l'utilisation du sol.
 *
 * Lancement : dev/test package=series file=CultivationReplacedApi
 */
class CultivationReplacedApiTest extends SeriesFixtureTest {

	const CONDUCT = ['distance', 'density', 'rows', 'plantSpacing', 'rowSpacing'];
	const HARVEST = ['harvestPeriodExpected', 'harvestMonthsExpected', 'harvestWeeksExpected'];
	const READ = [...self::CONDUCT, ...self::HARVEST, 'seedling', 'seedlingSeeds'];

	/** Une culture en écartements sur une série en surface libre, récoltée en juin et en juillet. */
	private function getBody(array $more = []): array {

		return $more + [
			'series' => $this->createSeries()['id'],
			'plant' => $this->createPlant()['id'],
			'distance' => Cultivation::SPACING,
			'density' => NULL,
			'rows' => NULL,
			'plantSpacing' => 30,
			'rowSpacing' => 40,
			'seedling' => Cultivation::YOUNG_PLANT,
			'seedlingSeeds' => 2,
			'yieldExpected' => NULL,
			'mainUnit' => Cultivation::KG,
			'harvestPeriodExpected' => Cultivation::MONTH,
			'harvestMonthsExpected' => [$this->getSeason().'-06', $this->getSeason().'-07'],
			'harvestWeeksExpected' => NULL,
			'varietiesUnit' => Cultivation::PERCENT,
			'varietiesTool' => NULL,
			'varieties' => []
		];

	}

	private function createByApi(array $more = []): array {

		$response = $this->callApi('POST', 'seriesCultivation', body: $this->getBody($more));

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		return $response['body'];

	}

	private function getWeeks(array $numbers): array {
		return array_map(fn(int $number) => $this->getSeason().'-W'.$number, $numbers);
	}

	/** Des cultures anciennes portent entre leurs deux listes un écart qu'aucune route n'écrit : le modèle le pose. */
	private function setMonthsAndWeeks(array $cultivation, array $months, array $weeks): void {
		Cultivation::model()->whereId($cultivation['id'])->update(['harvestMonthsExpected' => $months, 'harvestWeeksExpected' => $weeks]);
	}

	private function put(array $cultivation, array $properties, array $more): array {

		return $this->callApi('PUT', 'seriesCultivation/{id}',
			body: ['properties' => $properties] + $more + array_intersect_key($cultivation, array_flip($properties)),
			get: ['id' => $cultivation['id']]
		);

	}

	private function read(array $cultivation): array {
		return array_intersect_key($this->callApi('GET', 'seriesCultivation/{id}', get: ['id' => $cultivation['id']])['body'], array_flip(self::READ));
	}

	private function assertRefused(string $property, array $response, string $label = ''): void {

		$this->assertEquals([400, ['Cultivation::'.$property.'.unavailable']], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));
		$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => $property]), $response['body'][0]['message'] ?? NULL, 'la phrase est celle du champ');

	}

	/** Le plan de culture affichait une culture sans la valeur que le client venait d'envoyer. */
	public function testCreateRefusesUnusedValue(): void {

		$density = ['distance' => Cultivation::DENSITY, 'density' => 12, 'plantSpacing' => NULL, 'rowSpacing' => NULL];
		$week = ['harvestPeriodExpected' => Cultivation::WEEK, 'harvestMonthsExpected' => NULL];

		$cases = [
			['seedlingSeeds', ['seedling' => Cultivation::YOUNG_PLANT_BOUGHT]],
			['seedlingSeeds', ['seedling' => NULL]],
			['rows', ['rows' => 3] + $density],
			['plantSpacing', ['plantSpacing' => 30] + $density],
			['rowSpacing', ['rowSpacing' => 40] + $density],
			['density', ['density' => 6, 'plantSpacing' => NULL, 'rowSpacing' => NULL]],
			['density', ['density' => 55, 'rows' => 3, 'rowSpacing' => NULL]],
			['density', ['density' => 55, 'plantSpacing' => NULL]],
			['density', ['density' => 55, 'series' => $this->createSeriesBed()['id']]],
			['harvestMonthsExpected', ['harvestMonthsExpected' => [$this->getSeason().'-06']] + $week],
			['harvestWeeksExpected', ['harvestMonthsExpected' => NULL, 'harvestWeeksExpected' => $this->getWeeks([24])]],
		];

		foreach($cases as [$property, $more]) {

			$body = $this->getBody($more);
			$this->assertRefused($property, $this->callApi('POST', 'seriesCultivation', body: $body), json_encode($more));
			$this->assertFalse(Cultivation::model()->whereSeries($body['series'])->exists(), 'la culture ne se crée pas');

			// La phrase demande null : la même culture se crée alors
			$response = $this->callApi('POST', 'seriesCultivation', body: [$property => NULL] + $body);
			$this->assertEquals(201, $response['status'], $property.' : '.json_encode($response['body']));

		}

	}

	public function testUpdateRefusesUnusedSeeds(): void {

		$cultivation = $this->createByApi(['seedling' => Cultivation::YOUNG_PLANT_BOUGHT, 'seedlingSeeds' => NULL]);
		$before = $this->read($cultivation);

		$this->assertRefused('seedlingSeeds', $this->put($cultivation, ['seedlingSeeds'], ['seedlingSeeds' => 3]));
		$this->assertEquals($before, $this->read($cultivation), 'rien ne s\'écrit');

		// Les graines relues accompagnent le passage au plant acheté, et s'effacent avec lui
		$cultivation = $this->createByApi();
		$response = $this->put($cultivation, ['seedling', 'seedlingSeeds'], ['seedling' => Cultivation::YOUNG_PLANT_BOUGHT]);

		$this->assertEquals([200, NULL], [$response['status'], $response['body']['seedlingSeeds'] ?? NULL], json_encode($response['body']));

	}

	public function testUpdateRefusesSpacingUnderDensity(): void {

		$cultivation = $this->createByApi(['distance' => Cultivation::DENSITY, 'density' => 12, 'plantSpacing' => NULL, 'rowSpacing' => NULL]);
		$before = $this->read($cultivation);

		foreach(['rows' => 3, 'plantSpacing' => 30, 'rowSpacing' => 40] as $property => $value) {
			$this->assertRefused($property, $this->put($cultivation, self::CONDUCT, [$property => $value]));
			$this->assertEquals($before, $this->read($cultivation), 'rien ne s\'écrit');
		}

		// Les écartements relus accompagnent le passage à la densité, et s'effacent avec lui
		$cultivation = $this->createByApi();
		$response = $this->put($cultivation, self::CONDUCT, ['distance' => Cultivation::DENSITY, 'density' => 12]);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals([12.0, NULL, NULL, NULL], [$response['body']['density'], $response['body']['rows'], $response['body']['plantSpacing'], $response['body']['rowSpacing']]);

	}

	/** 40 cm sur 30 cm donnent 8,33 plantes par m² : le client envoyait 6, et la culture gardait 8,33 derrière un 200. */
	public function testUpdateRefusesDensityUnderSpacing(): void {

		$cultivation = $this->createByApi();
		$before = $this->read($cultivation);

		$this->assertEquals(8.33, $before['density'], 'la densité vient des écartements');

		$this->assertRefused('density', $this->put($cultivation, self::CONDUCT, ['density' => 6]));
		$this->assertRefused('density', $this->put($cultivation, self::CONDUCT, ['density' => 6, 'plantSpacing' => '30', 'rowSpacing' => '40,0']), 'les mêmes écartements écrits autrement');
		$this->assertEquals($before, $this->read($cultivation), 'rien ne s\'écrit');

		// Un écartement change : le calcul remplace la densité qui part avec lui, relue ou non
		foreach(['plantSpacing' => 60, 'rowSpacing' => 80] as $property => $value) {
			foreach([[], ['density' => 6]] as $more) {

				$cultivation = $this->createByApi();
				$response = $this->put($cultivation, self::CONDUCT, [$property => $value] + $more);

				$this->assertEquals([200, 4.17], [$response['status'], $response['body']['density'] ?? NULL], $property.' : '.json_encode($response['body']));

			}
		}

		// La densité s'écrit dès que la conduite la choisit
		$response = $this->put($response['body'], self::CONDUCT, ['distance' => Cultivation::DENSITY, 'density' => 6]);

		$this->assertEquals([200, 6.0], [$response['status'], $response['body']['density'] ?? NULL], json_encode($response['body']));

	}

	/** L'écartement que l'utilisation du sol n'emploie pas s'enregistre, mais la densité envoyée avec lui se perdait. */
	public function testUpdateRefusesDensityWithoutCalculation(): void {

		foreach([[$this->createSeries(), 'rows', 'rowSpacing'], [$this->createSeriesBed(), 'rowSpacing', 'rows']] as [$eSeries, $property, $propertyRead]) {

			$cultivation = $this->createByApi(['series' => $eSeries['id'], 'rows' => 3]);
			$before = $this->read($cultivation);

			$this->assertEquals(8.33, $before['density'], 'la densité vient des écartements');

			$this->assertRefused('density', $this->put($cultivation, self::CONDUCT, ['density' => 55, $property => 5]), $property.' changé');

			// Une culture sans l'un des deux écartements du calcul n'a plus de densité
			foreach([$propertyRead, 'plantSpacing'] as $propertyMissing) {
				$this->assertRefused('density', $this->put($cultivation, self::CONDUCT, ['density' => 55, $propertyMissing => NULL]), $propertyMissing.' retiré');
			}

			$this->assertEquals($before, $this->read($cultivation), 'rien ne s\'écrit');

			// La densité relue accompagne l'écartement changé, et reste
			$response = $this->put($cultivation, self::CONDUCT, [$property => 5]);
			$this->assertEquals([200, 5.0, 8.33], [$response['status'], (float)$response['body'][$property], $response['body']['density'] ?? NULL], $property.' : '.json_encode($response['body']));

		}

	}

	/** Une conduite refusée porte seule son erreur : la densité et les écartements ne se jugent pas sur elle. */
	public function testInvalidChoiceIsNotJudged(): void {

		$cultivation = $this->createByApi();

		// Les écartements relus, puis l'un d'eux changé
		foreach([['density' => 6], ['density' => 6, 'rows' => 3]] as $more) {

			$response = $this->put($cultivation, self::CONDUCT, ['distance' => 'x'] + $more);
			$this->assertEquals([400, ['Cultivation::distance.check']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

		}

		$response = $this->put($cultivation, self::CONDUCT, ['density' => 6, 'plantSpacing' => 'x']);
		$this->assertEquals([400, ['Cultivation::plantSpacing.check']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

		$eSeries = $this->createSeries();
		Series::model()->update($eSeries, ['status' => Series::CLOSED]);

		$response = $this->callApi('POST', 'seriesCultivation', body: $this->getBody(['series' => $eSeries['id'], 'density' => 6]));
		$this->assertEquals([400, ['Cultivation::series.open']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

		$response = $this->put($cultivation, self::HARVEST, ['harvestPeriodExpected' => 'x', 'harvestWeeksExpected' => $this->getWeeks([24])]);
		$this->assertEquals([400, ['Cultivation::harvestPeriodExpected.check']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

		$response = $this->put($cultivation, self::HARVEST, ['harvestMonthsExpected' => [$this->getSeason().'-13'], 'harvestWeeksExpected' => $this->getWeeks([24])]);
		$this->assertEquals([400, ['Cultivation::harvestMonthsExpected.months']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

	}

	/** Des mois sous la période en semaines, sans semaines, effaçaient la récolte prévue derrière un 200. */
	public function testUpdateRefusesMonthsUnderWeek(): void {

		$weeks = $this->getWeeks([24, 25]);
		$cultivation = $this->createByApi(['harvestPeriodExpected' => Cultivation::WEEK, 'harvestMonthsExpected' => NULL, 'harvestWeeksExpected' => $weeks]);
		$before = $this->read($cultivation);

		$this->assertEquals([[$this->getSeason().'-06'], $weeks], [$before['harvestMonthsExpected'], $before['harvestWeeksExpected']], 'les mois viennent des semaines');

		$months = ['harvestMonthsExpected' => [$this->getSeason().'-08']];

		$this->assertRefused('harvestMonthsExpected', $this->put($cultivation, self::HARVEST, ['harvestWeeksExpected' => NULL] + $months), 'sans semaines');
		$this->assertRefused('harvestMonthsExpected', $this->put($cultivation, self::HARVEST, $months), 'avec les semaines relues');
		$this->assertEquals($before, $this->read($cultivation), 'la récolte prévue reste');

		// Les semaines changent : les mois relus partent avec elles, et le calcul les remplace
		$response = $this->put($cultivation, self::HARVEST, ['harvestWeeksExpected' => $this->getWeeks([33])]);

		$this->assertEquals([200, [$this->getSeason().'-08']], [$response['status'], $response['body']['harvestMonthsExpected'] ?? NULL], json_encode($response['body']));

	}

	/** Les mois s'écrivent avant que les semaines se jugent : elles se comparent à la récolte d'avant l'envoi. */
	public function testUpdateRefusesWeeksUnderMonth(): void {

		$cultivation = $this->createByApi();
		$before = $this->read($cultivation);

		$this->assertTrue(count($before['harvestWeeksExpected']) > 4, 'les semaines viennent des mois');

		$weeks = ['harvestWeeksExpected' => $this->getWeeks([33])];

		$this->assertRefused('harvestWeeksExpected', $this->put($cultivation, self::HARVEST, ['harvestMonthsExpected' => NULL] + $weeks), 'sans mois');
		$this->assertRefused('harvestWeeksExpected', $this->put($cultivation, self::HARVEST, $weeks), 'avec les mois relus');
		$this->assertEquals($before, $this->read($cultivation), 'la récolte prévue reste');

		// Les mois changent, ou s'effacent : les semaines relues partent avec eux
		$response = $this->put($cultivation, self::HARVEST, ['harvestMonthsExpected' => [$this->getSeason().'-09']]);

		$this->assertEquals(200, $response['status'], json_encode($response['body']));
		$this->assertEquals([[$this->getSeason().'-09'], \util\DateLib::convertMonthsToWeeks([$this->getSeason().'-09'])], [$response['body']['harvestMonthsExpected'], $response['body']['harvestWeeksExpected']]);

		$response = $this->put($response['body'], self::HARVEST, ['harvestMonthsExpected' => NULL]);

		$this->assertEquals([200, NULL, NULL], [$response['status'], $response['body']['harvestMonthsExpected'], $response['body']['harvestWeeksExpected']], json_encode($response['body']));

	}

	/** La base porte des écarts entre les mois et les semaines : la valeur que le calcul va écrire n'en est pas un refus. */
	public function testComputedMonthsAreAccepted(): void {

		$weeks = $this->getWeeks([24, 25]);
		$cultivation = $this->createByApi(['harvestPeriodExpected' => Cultivation::WEEK, 'harvestMonthsExpected' => NULL, 'harvestWeeksExpected' => $weeks]);

		foreach([[$this->getSeason().'-06'], []] as $months) {

			$this->setMonthsAndWeeks($cultivation, [$this->getSeason().'-07'], $weeks);

			$response = $this->put(['harvestWeeksExpected' => $weeks] + $cultivation, self::HARVEST, ['harvestMonthsExpected' => $months]);

			$this->assertEquals([200, [$this->getSeason().'-06'], $weeks], [$response['status'], $response['body']['harvestMonthsExpected'] ?? NULL, $response['body']['harvestWeeksExpected'] ?? NULL], json_encode($response['body']));

		}

	}

	/** L'unité des variétés ne revient au pourcentage qu'avec une liste vide. */
	public function testVarietiesUnitIsKept(): void {

		$ePlant = $this->createPlant();
		$cultivation = $this->createByApi(['series' => $this->createSeriesBed()['id'], 'plant' => $ePlant['id'], 'rows' => 3]);

		$put = fn(array $varieties): array => $this->put($cultivation, ['plant', 'varietiesUnit', 'varietiesTool', 'varieties'], ['varietiesUnit' => Cultivation::LENGTH, 'varieties' => $varieties]);

		$response = $put([['variety' => $this->createVariety($ePlant)['id'], 'partLength' => 100]]);
		$this->assertEquals(200, $response['status'], json_encode($response['body']));

		$read = $this->callApi('GET', 'seriesCultivation/{id}', get: ['id' => $cultivation['id']])['body'];
		$this->assertEquals([Cultivation::LENGTH, [100]], [$read['varietiesUnit'], array_column($read['varieties'], 'partLength')], json_encode($read['varieties']));

		$response = $put([]);
		$this->assertEquals([200, Cultivation::PERCENT], [$response['status'], $response['body']['varietiesUnit'] ?? NULL], json_encode($response['body']));

	}

	/** Une période échangée garde la récolte : la liste relue devient celle qui s'écrit, et l'autre repart avec elle. */
	public function testPeriodSwitchKeepsHarvest(): void {

		$cultivation = $this->createByApi();

		$response = $this->put($cultivation, self::HARVEST, ['harvestPeriodExpected' => Cultivation::WEEK]);

		$this->assertEquals([200, $cultivation['harvestWeeksExpected']], [$response['status'], $response['body']['harvestWeeksExpected'] ?? NULL], json_encode($response['body']));

	}

	/** Une culture relue se renvoie et se recrée telle quelle, dans chacune de ses conduites. */
	public function testReadCultivationIsAccepted(): void {

		$conducts = [
			[],
			['distance' => Cultivation::DENSITY, 'density' => 12, 'plantSpacing' => NULL, 'rowSpacing' => NULL],
			['plantSpacing' => NULL, 'rowSpacing' => NULL, 'harvestMonthsExpected' => NULL, 'seedling' => NULL, 'seedlingSeeds' => NULL],
			['rows' => 3, 'harvestPeriodExpected' => Cultivation::WEEK, 'harvestMonthsExpected' => NULL, 'harvestWeeksExpected' => $this->getWeeks([22, 23])],
		];

		foreach($conducts as $more) {

			$cultivation = $this->createByApi($more);

			$read = $this->callApi('GET', 'seriesCultivation/{id}', get: ['id' => $cultivation['id']])['body'];
			$body = array_intersect_key($read, array_diff_key($this->getBody(), ['series' => TRUE]));

			$response = $this->callApi('PUT', 'seriesCultivation/{id}', body: $body + ['unitWeight' => NULL, 'bunchWeight' => NULL], get: ['id' => $cultivation['id']]);
			$this->assertEquals(200, $response['status'], json_encode($response['body']));

			$expected = array_intersect_key($read, array_flip(self::READ));
			$this->assertEquals($expected, array_intersect_key($response['body'], $expected));

			$response = $this->callApi('POST', 'seriesCultivation', body: ['series' => $this->createSeries()['id']] + $body);
			$this->assertEquals(201, $response['status'], json_encode($response['body']));
			$this->assertEquals($expected, array_intersect_key($response['body'], $expected), 'la culture recréée est la même');

		}

	}

	/** L'écart d'une culture ancienne entre ses mois et ses semaines ne l'empêche ni de se renvoyer ni de se recréer. */
	public function testReadHarvestGapIsAccepted(): void {

		$months = [$this->getSeason().'-06'];
		$weeks = $this->getWeeks([28, 29]);

		foreach([Cultivation::MONTH, Cultivation::WEEK] as $period) {

			$cultivation = $this->createByApi(['harvestPeriodExpected' => $period, 'harvestMonthsExpected' => ($period === Cultivation::MONTH) ? $months : NULL, 'harvestWeeksExpected' => ($period === Cultivation::WEEK) ? $weeks : NULL]);
			$this->setMonthsAndWeeks($cultivation, $months, $weeks);

			$harvest = array_intersect_key($this->read($cultivation), array_flip(self::HARVEST));

			$this->assertEquals([$months, $weeks], [$harvest['harvestMonthsExpected'], $harvest['harvestWeeksExpected']]);

			$response = $this->put($harvest + $cultivation, self::HARVEST, []);
			$this->assertEquals(200, $response['status'], $period.' : '.json_encode($response['body']));

			$response = $this->callApi('POST', 'seriesCultivation', body: $this->getBody($harvest));
			$this->assertEquals(201, $response['status'], $period.' : '.json_encode($response['body']));

		}

	}

	/** L'écran envoie les champs qu'il cache, et enregistre comme avant. */
	public function testScreenIsNotJudged(): void {

		$cultivation = $this->createByApi(['rows' => 3]);

		$build = function(array $input, ?string $origin) use($cultivation): array {

			$eCultivation = Cultivation::model()
				->select(Cultivation::getSelection())
				->whereId($cultivation['id'])
				->get();

			$properties = array_keys($input);

			$fw = new \FailWatch();
			$eCultivation->build($properties, $input, new \PropertyList('update', $origin));

			return [$fw->ok(), $eCultivation->extracts($properties)];

		};

		$week = ['harvestPeriodExpected' => Cultivation::WEEK, 'harvestMonthsExpected' => [$this->getSeason().'-08'], 'harvestWeeksExpected' => $this->getWeeks([24])];
		$density = ['distance' => Cultivation::DENSITY, 'density' => '12', 'rows' => '4', 'plantSpacing' => '35', 'rowSpacing' => '45'];
		$seeds = ['seedling' => Cultivation::YOUNG_PLANT_BOUGHT, 'seedlingSeeds' => '3'];

		foreach([NULL, 'page', 'quick'] as $origin) {

			$this->assertEquals([TRUE, array_replace($density, ['density' => 12.0, 'rows' => NULL, 'plantSpacing' => NULL, 'rowSpacing' => NULL])], $build($density, $origin));
			$this->assertEquals([TRUE, array_replace($seeds, ['seedlingSeeds' => NULL])], $build($seeds, $origin));
			$this->assertEquals([TRUE, array_replace($week, ['harvestMonthsExpected' => [$this->getSeason().'-06']])], $build($week, $origin));

		}

		$this->assertFalse($build($density, 'api')[0], 'la même conduite est refusée à l\'API');
		$this->assertFalse($build($seeds, 'api')[0]);
		$this->assertTrue($build($week, 'api')[0], 'les semaines changent, les mois ne sont pas jugés');

	}

	/** Une culture en plants enregistrée sans nombre de graines se modifie, et changer d'implantation le demande de nouveau. */
	public function testTheReadCultivationWithoutSeeds(): void {

		$cultivation = $this->createByApi();
		$get = ['id' => $cultivation['id']];

		// Par le modèle : la saisie demande ce nombre
		Cultivation::model()->whereId($cultivation['id'])->update(['seedlingSeeds' => NULL]);

		$read = $this->callApi('GET', 'seriesCultivation/{id}', get: $get)['body'];

		$response = $this->callApi('PUT', 'seriesCultivation/{id}', body: ['yieldExpected' => 3] + $read, get: $get);
		$this->assertEquals([200, NULL, 3.0], [$response['status'], $response['body']['seedlingSeeds'] ?? NULL, (float)($response['body']['yieldExpected'] ?? 0)], json_encode($response['body']));

		$response = $this->callApi('PUT', 'seriesCultivation/{id}', body: ['properties' => ['seedling', 'seedlingSeeds'], 'seedling' => Cultivation::SOWING, 'seedlingSeeds' => NULL], get: $get);
		$this->assertEquals([400, ['Cultivation::seedlingSeeds.check']], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));

		$eCultivation = CultivationLib::getById($cultivation['id']);

		$fw = new \FailWatch();
		$eCultivation->build(['seedlingSeeds'], ['seedlingSeeds' => ''], new \PropertyList('update'));
		$this->assertEquals(['Cultivation::seedlingSeeds.check'], array_map(fn($fail) => $fail[1], $fw->get()), 'l\'écran le demande, comme avant');

	}

}
?>
