<?php
namespace series;

/**
 * Une série se crée par l'API avec ses cultures : une valeur que la conduite, l'implantation ou la période de récolte de
 * l'une d'elles n'emploie pas, et la durée de vie d'une série annuelle, étaient écartées derrière un 201. Elles sont
 * maintenant refusées sous le nom de leur champ.
 *
 * Les cultures que la route tire elle-même d'un itinéraire ne sont pas celles de l'appelant et ne se jugent pas. L'écran,
 * l'import et le bac à sable créent leurs séries par la même méthode (`SeriesLib::prepareCreate()`) sans être jugés.
 *
 * Lancement : dev/test package=series file=SeriesReplacedApi
 */
class SeriesReplacedApiTest extends SeriesFixtureTest {

	private function getCultivationBody(array $more = []): array {

		return $more + [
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
			'yieldExpected' => NULL,
			'harvestPeriodExpected' => Cultivation::MONTH,
			'harvestMonthsExpected' => [$this->getSeason().'-06', $this->getSeason().'-07'],
			'harvestWeeksExpected' => NULL
		];

	}

	private function getSeriesBody(array $cultivations, array $more = []): array {

		return $more + [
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
		];

	}

	private function assertRefused(string $code, array $response): void {

		$this->assertEquals([400, [$code]], [$response['status'], array_column($response['body'], 'code')], json_encode($response['body']));
		$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => explode('.', explode('::', $code)[1])[0]]), $response['body'][0]['message'] ?? NULL, 'la phrase est celle du champ');

	}

	/**
	 * Une seule culture fautive sur deux suffit, et aucune série ne se crée. `SeriesLib::prepareCreate()` rend quand même
	 * la série quand la première seule est fautive : c'est la garde de la route qui arrête la création.
	 */
	public function testCreateRefusesUnusedValue(): void {

		$density = ['distance' => Cultivation::DENSITY, 'density' => 12, 'plantSpacing' => NULL, 'rowSpacing' => NULL];

		$cases = [
			'seedlingSeeds' => ['seedling' => Cultivation::YOUNG_PLANT_BOUGHT],
			'rows' => ['rows' => 3] + $density,
			'plantSpacing' => ['plantSpacing' => 30] + $density,
			'rowSpacing' => ['rowSpacing' => 40] + $density,
			'density' => ['density' => 6, 'rowSpacing' => NULL],
			'harvestMonthsExpected' => ['harvestPeriodExpected' => Cultivation::WEEK],
			'harvestWeeksExpected' => ['harvestMonthsExpected' => NULL, 'harvestWeeksExpected' => [$this->getSeason().'-W24']],
		];

		$before = Series::model()->whereStructure($this->eStructure)->count();

		foreach($cases as $property => $more) {

			$cultivations = [$this->getCultivationBody(), $this->getCultivationBody($more)];

			foreach([$cultivations, array_reverse($cultivations)] as $body) {
				$this->assertRefused('Cultivation::'.$property.'.unavailable', $this->callApi('POST', 'series', body: $this->getSeriesBody($body)));
			}

		}

		$this->assertEquals($before, Series::model()->whereStructure($this->eStructure)->count(), 'aucune série ne se crée');

	}

	/** La durée de vie se perdait sur une série annuelle, que le corps porte ses cultures ou ses seules espèces. */
	public function testAnnualRefusesLifetime(): void {

		$plants = $this->getSeriesBody([], ['plants' => [$this->createPlant()['id']]]);
		unset($plants['cultivations']);

		foreach(['cultures' => $this->getSeriesBody([$this->getCultivationBody()]), 'espèces' => $plants] as $case => $body) {

			$this->assertRefused('Series::perennialLifetime.unavailable', $this->callApi('POST', 'series', body: ['perennialLifetime' => 3] + $body));

			$response = $this->callApi('POST', 'series', body: ['perennialLifetime' => NULL] + $body);
			$this->assertEquals([201, NULL], [$response['status'], $response['body']['perennialLifetime'] ?? NULL], $case.' : '.json_encode($response['body']));

			$response = $this->callApi('POST', 'series', body: ['perennialLifetime' => 3, 'cycle' => Series::PERENNIAL] + $body);
			$this->assertEquals([201, 3], [$response['status'], $response['body']['perennialLifetime'] ?? NULL], $case.' : '.json_encode($response['body']));

		}

	}

	/** L'itinéraire fixe le cycle : la durée de vie envoyée avec lui reste sans effet. */
	public function testLifetimeWithSequenceIsAccepted(): void {

		$eSequence = $this->createSequence(1);
		$eCrop = $this->getCrops($eSequence)->first();

		$bodies = [
			'cultures' => $this->getSeriesBody([$this->getCultivationBody(['plant' => $eCrop['plant']['id'], 'crop' => $eCrop['id']])]),
			'itinéraire seul' => ['season' => $this->getSeason(), 'areaTarget' => 100, 'use' => Series::BLOCK]
		];

		foreach($bodies as $case => $body) {

			$response = $this->callApi('POST', 'series', body: ['sequence' => $eSequence['id'], 'perennialLifetime' => 3] + $body);

			$this->assertEquals([201, Series::ANNUAL, NULL], [$response['status'], $response['body']['cycle'] ?? NULL, $response['body']['perennialLifetime'] ?? NULL], $case.' : '.json_encode($response['body']));

		}

	}

	/**
	 * Un itinéraire ancien garde des graines sur un plant acheté : la série tirée de lui ne porte aucune valeur de
	 * l'appelant, et se crée.
	 */
	public function testSequenceValuesAreNotJudged(): void {

		$eSequence = $this->createSequence(1);
		$eCrop = $this->getCrops($eSequence)->first();

		\sequence\Crop::model()->update($eCrop, ['rows' => 3, 'plantSpacing' => 30.0, 'density' => 8.33, 'seedling' => \sequence\Crop::YOUNG_PLANT_BOUGHT, 'seedlingSeeds' => 1]);

		$response = $this->callApi('POST', 'series', body: [
			'season' => $this->getSeason(),
			'sequence' => $eSequence['id'],
			'use' => Series::BLOCK,
			'areaTarget' => 100
		]);

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		$eCultivation = Cultivation::model()->select('seedlingSeeds', 'rows')->whereSeries($response['body']['id'])->get();
		$this->assertEquals([NULL, 3], [$eCultivation['seedlingSeeds'], $eCultivation['rows']]);

	}

	/** Une série relue avec ses cultures se recrée telle quelle, dans chacune de leurs conduites. */
	public function testReadSeriesIsRecreated(): void {

		$create = $this->callApi('POST', 'series', body: $this->getSeriesBody([
			$this->getCultivationBody(),
			$this->getCultivationBody(['distance' => Cultivation::DENSITY, 'density' => 12, 'plantSpacing' => NULL, 'rowSpacing' => NULL]),
			$this->getCultivationBody(['harvestPeriodExpected' => Cultivation::WEEK, 'harvestMonthsExpected' => NULL, 'harvestWeeksExpected' => [$this->getSeason().'-W24', $this->getSeason().'-W25']]),
			$this->getCultivationBody(['harvestMonthsExpected' => NULL, 'seedling' => NULL, 'seedlingSeeds' => NULL]),
		], ['cycle' => Series::PERENNIAL, 'perennialLifetime' => 4]));

		$this->assertEquals(201, $create['status'], json_encode($create['body']));

		$read = fn(int $id): array => $this->callApi('GET', 'seriesList', get: ['ids' => [$id], 'withCultivations' => TRUE, 'season' => $this->getSeason()])['body']['list'][0];

		$series = $read($create['body']['id']);

		$this->assertEquals(4, count($series['cultivations']));

		$again = $this->callApi('POST', 'series', body: array_intersect_key($series, $this->getSeriesBody([]) + ['perennialLifetime' => TRUE]));

		$this->assertEquals(201, $again['status'], json_encode($again['body']));

		$properties = array_flip(['plant', 'distance', 'density', 'rows', 'plantSpacing', 'rowSpacing', 'seedling', 'seedlingSeeds', 'harvestPeriodExpected', 'harvestMonthsExpected', 'harvestWeeksExpected']);
		$getCultivations = fn(array $series): array => array_map(fn(array $cultivation) => array_intersect_key($cultivation, $properties), $series['cultivations']);

		$seriesAgain = $read($again['body']['id']);

		$this->assertEquals($getCultivations($series), $getCultivations($seriesAgain));
		$this->assertEquals([Series::PERENNIAL, 4], [$seriesAgain['cycle'], $seriesAgain['perennialLifetime']]);

	}

	/** L'écran, l'import et le bac à sable n'envoient pas l'origine des cultures : ils enregistrent comme avant. */
	public function testScreenIsNotJudged(): void {

		$input = $this->getSeriesBody([], ['perennialLifetime' => '3', 'index' => [0]]);

		foreach($this->getCultivationBody(['density' => '6', 'plantSpacing' => '', 'rowSpacing' => '', 'varieties' => ['variety' => [], 'varietyCreate' => [], 'varietyPartPercent' => []], 'seedling' => Cultivation::YOUNG_PLANT_BOUGHT, 'harvestWeeksExpected' => [$this->getSeason().'-W24']]) as $property => $value) {
			$input[$property] = [$value];
		}

		foreach(['page', NULL] as $origin) {

			$fw = new \FailWatch();

			[$eSeries, $cCultivation] = SeriesLib::prepareCreate($input, $this->eStructure, origin: $origin);

			$this->assertTrue($fw->ok(), json_encode($fw->format()));
			$this->assertEquals([NULL, NULL], [$eSeries['perennialLifetime'], $cCultivation->first()['seedlingSeeds']]);

		}

	}

}
?>
