<?php
namespace sequence;

/**
 * Une valeur que la conduite ou l'implantation d'une espèce d'itinéraire n'emploie pas, et la durée de vie d'un
 * itinéraire annuel, étaient écartées derrière un 200 ou un 201 : elles sont maintenant refusées sous le nom de leur
 * champ.
 *
 * La densité d'une espèce en écartements se calcule : une espèce relue la porte, et se renvoie avec un seul écartement
 * modifié.
 *
 * Lancement : dev/test package=sequence file=SequenceReplacedApi
 */
class SequenceReplacedApiTest extends \series\SeriesFixtureTest {

	const CONDUCT = ['distance', 'density', 'rows', 'plantSpacing', 'rowSpacing'];
	const READ = [...self::CONDUCT, 'seedling', 'seedlingSeeds'];
	const BLOCK = ['use' => Sequence::BLOCK, 'bedWidth' => NULL, 'alleyWidth' => NULL];

	protected function getTransactionModel(): \ModuleModel {
		return new SequenceModel();
	}

	private function getSequenceBody(array $more = []): array {

		return $more + [
			'name' => 'Itinéraire du décor '.uniqid(),
			'cycle' => Sequence::ANNUAL,
			'perennialLifetime' => NULL,
			'description' => NULL,
			'use' => Sequence::BED,
			'bedWidth' => 80,
			'alleyWidth' => 40,
			'plantsList' => [$this->createPlant()['id']]
		];

	}

	private function createSequenceByApi(array $more = []): array {

		$response = $this->callApi('POST', 'sequence', body: $this->getSequenceBody($more));

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		return $response['body'];

	}

	/** Une espèce en écartements sur des planches de 80 cm et des passe-pieds de 40 : 3 rangs à 30 cm font 8,33 plantes par m². */
	private function getCropBody(array $more = []): array {

		return $more + [
			'sequence' => $more['sequence'] ?? $this->createSequenceByApi()['id'],
			'plant' => $this->createPlant()['id'],
			'distance' => Crop::SPACING,
			'density' => NULL,
			'rows' => 3,
			'plantSpacing' => 30,
			'rowSpacing' => 25,
			'seedling' => Crop::YOUNG_PLANT,
			'seedlingSeeds' => 2,
			'yieldExpected' => NULL,
			'mainUnit' => Crop::KG,
			'varieties' => [],
			'actions' => []
		];

	}

	private function createCropByApi(array $more = []): array {

		$response = $this->callApi('POST', 'sequenceCrop', body: $this->getCropBody($more));

		$this->assertEquals(201, $response['status'], json_encode($response['body']));

		return $response['body'];

	}

	private function put(array $crop, array $properties, array $more): array {

		return $this->callApi('PUT', 'sequenceCrop/{id}',
			body: ['properties' => $properties] + $more + array_intersect_key($crop, array_flip($properties)),
			get: ['id' => $crop['id']]
		);

	}

	private function read(array $crop): array {
		return array_intersect_key($this->callApi('GET', 'sequenceCrop/{id}', get: ['id' => $crop['id']])['body'], array_flip(self::READ));
	}

	private function assertRefused(string $property, array $response, string $label = ''): void {

		$name = explode('::', $property)[1];

		$this->assertEquals([400, [$property.'.unavailable']], [$response['status'], array_column($response['body'], 'code')], $label.' : '.json_encode($response['body']));
		$this->assertDiffer(\api\AlertUi::getError('Api::property.unavailable', ['property' => $name]), $response['body'][0]['message'] ?? NULL, 'la phrase est celle du champ');

	}

	/** L'itinéraire se relisait sans la durée de vie que le client venait d'envoyer. */
	public function testAnnualRefusesLifetime(): void {

		$before = Sequence::model()->whereStructure($this->eStructure)->count();

		$this->assertRefused('Sequence::perennialLifetime', $this->callApi('POST', 'sequence', body: $this->getSequenceBody(['perennialLifetime' => 4])));
		$this->assertEquals($before, Sequence::model()->whereStructure($this->eStructure)->count(), 'aucun itinéraire ne se crée');

		$sequence = $this->createSequenceByApi();
		$put = fn(array $sequence, ?int $lifetime): array => $this->callApi('PUT', 'sequence/{id}', body: ['properties' => ['perennialLifetime'], 'perennialLifetime' => $lifetime], get: ['id' => $sequence['id']]);

		$this->assertRefused('Sequence::perennialLifetime', $put($sequence, 4));
		$this->assertEquals(200, $put($sequence, NULL)['status'], 'la valeur relue');

		// Une culture pérenne garde la sienne
		$sequence = $this->createSequenceByApi(['cycle' => Sequence::PERENNIAL, 'perennialLifetime' => 4]);

		$this->assertEquals(4, $sequence['perennialLifetime']);
		$this->assertEquals([200, 5], [($response = $put($sequence, 5))['status'], $response['body']['perennialLifetime'] ?? NULL], json_encode($response['body']));

	}

	public function testCropCreateRefusesUnusedValue(): void {

		$density = ['distance' => Crop::DENSITY, 'density' => 12, 'rows' => NULL, 'plantSpacing' => NULL, 'rowSpacing' => NULL];

		$cases = [
			['seedlingSeeds', ['seedling' => Crop::YOUNG_PLANT_BOUGHT]],
			['seedlingSeeds', ['seedling' => NULL]],
			['rows', ['rows' => 3] + $density],
			['plantSpacing', ['plantSpacing' => 30] + $density],
			['rowSpacing', ['rowSpacing' => 40] + $density],
			['density', ['density' => 6, 'rows' => NULL, 'plantSpacing' => NULL, 'rowSpacing' => NULL]],
			['density', ['density' => 55, 'rows' => NULL]],
			['density', ['density' => 55, 'plantSpacing' => NULL]],
			['density', ['density' => 55, 'rowSpacing' => NULL, 'sequence' => $this->createSequenceByApi(self::BLOCK)['id']]],
		];

		foreach($cases as [$property, $more]) {

			$body = $this->getCropBody($more);
			$count = fn(): int => Crop::model()->whereSequence($body['sequence'])->count();
			$before = $count();

			$this->assertRefused('Crop::'.$property, $this->callApi('POST', 'sequenceCrop', body: $body), json_encode($more));
			$this->assertEquals($before, $count(), 'l\'espèce ne s\'ajoute pas');

			// La phrase demande null : la même espèce s'ajoute alors
			$response = $this->callApi('POST', 'sequenceCrop', body: [$property => NULL] + $body);
			$this->assertEquals(201, $response['status'], $property.' : '.json_encode($response['body']));

		}

	}

	public function testCropUpdateRefusesUnusedValue(): void {

		$crop = $this->createCropByApi(['seedling' => Crop::YOUNG_PLANT_BOUGHT, 'seedlingSeeds' => NULL]);
		$before = $this->read($crop);

		$this->assertRefused('Crop::seedlingSeeds', $this->put($crop, ['seedlingSeeds'], ['seedlingSeeds' => 3]));
		$this->assertRefused('Crop::density', $this->put($crop, self::CONDUCT, ['density' => 6]));
		$this->assertRefused('Crop::density', $this->put($crop, self::CONDUCT, ['density' => 6, 'rows' => '3', 'plantSpacing' => '30,0']), 'les mêmes écartements écrits autrement');
		$this->assertEquals($before, $this->read($crop), 'rien ne s\'écrit');

		$crop = $this->createCropByApi(['distance' => Crop::DENSITY, 'density' => 12, 'rows' => NULL, 'plantSpacing' => NULL, 'rowSpacing' => NULL]);
		$before = $this->read($crop);

		foreach(['rows' => 3, 'plantSpacing' => 30, 'rowSpacing' => 40] as $property => $value) {
			$this->assertRefused('Crop::'.$property, $this->put($crop, self::CONDUCT, [$property => $value]));
			$this->assertEquals($before, $this->read($crop), 'rien ne s\'écrit');
		}

	}

	/** L'écartement que l'utilisation du sol n'emploie pas s'enregistre, mais la densité envoyée avec lui se perdait. */
	public function testCropUpdateRefusesDensityWithoutCalculation(): void {

		foreach([[[], 'rowSpacing', 'rows', 8.33], [self::BLOCK, 'rows', 'rowSpacing', 13.33]] as [$more, $property, $propertyRead, $density]) {

			$crop = $this->createCropByApi(['sequence' => $this->createSequenceByApi($more)['id']]);
			$before = $this->read($crop);

			$this->assertEquals($density, $before['density'], 'la densité vient des écartements');

			$this->assertRefused('Crop::density', $this->put($crop, self::CONDUCT, ['density' => 55, $property => 5]), $property.' changé');

			// Une espèce sans l'un des deux écartements du calcul n'a plus de densité
			foreach([$propertyRead, 'plantSpacing'] as $propertyMissing) {
				$this->assertRefused('Crop::density', $this->put($crop, self::CONDUCT, ['density' => 55, $propertyMissing => NULL]), $propertyMissing.' retiré');
			}

			$this->assertEquals($before, $this->read($crop), 'rien ne s\'écrit');

			// La densité relue accompagne l'écartement changé, et reste
			$response = $this->put($crop, self::CONDUCT, [$property => 5]);
			$this->assertEquals([200, 5.0, $density], [$response['status'], (float)$response['body'][$property], $response['body']['density'] ?? NULL], $property.' : '.json_encode($response['body']));

		}

	}

	/** Le calcul remplace la densité qui part avec un écartement modifié, relue ou non. */
	public function testCropDensityFollowsSpacing(): void {

		foreach(['plantSpacing' => 60, 'rows' => 6] as $property => $value) {
			foreach([[], ['density' => 6]] as $more) {

				$crop = $this->createCropByApi();

				$this->assertEquals(8.33, $crop['density'], 'la densité vient des écartements');

				$response = $this->put($crop, self::CONDUCT, [$property => $value] + $more);

				$this->assertEquals([200, ($property === 'rows') ? 16.67 : 4.17], [$response['status'], $response['body']['density'] ?? NULL], $property.' : '.json_encode($response['body']));

			}
		}

	}

	/**
	 * Une espèce relue se renvoie et se recrée telle quelle, sur des planches comme en surface libre, et ses écartements
	 * relus accompagnent le passage à la densité, celui que l'utilisation du sol n'emploie pas compris.
	 */
	public function testReadCropIsAccepted(): void {

		foreach([Sequence::BED => [], Sequence::BLOCK => self::BLOCK] as $use => $more) {

			$sequence = $this->createSequenceByApi($more);

			$conducts = [
				[],
				['distance' => Crop::DENSITY, 'density' => 12, 'rows' => NULL, 'plantSpacing' => NULL, 'rowSpacing' => NULL],
				['seedling' => NULL, 'seedlingSeeds' => NULL],
			];

			foreach($conducts as $conduct) {

				$crop = $this->createCropByApi(['sequence' => $sequence['id']] + $conduct);
				$before = $this->read($crop);

				$body = array_intersect_key($crop, $this->getCropBody()) + ['actions' => []];

				$response = $this->callApi('PUT', 'sequenceCrop/{id}', body: array_diff_key($body, ['sequence' => TRUE]), get: ['id' => $crop['id']]);
				$this->assertEquals(200, $response['status'], $use.' : '.json_encode($response['body']));
				$this->assertEquals($before, $this->read($crop));

				$response = $this->callApi('POST', 'sequenceCrop', body: ['sequence' => $this->createSequenceByApi($more)['id']] + $body);
				$this->assertEquals(201, $response['status'], $use.' : '.json_encode($response['body']));
				$this->assertEquals($before, $this->read($response['body']), 'l\'espèce recréée est la même');

			}

			$crop = $this->createCropByApi(['sequence' => $sequence['id']]);

			$this->assertEquals([3, 30.0, 25.0], [$crop['rows'], $crop['plantSpacing'], $crop['rowSpacing']], $use.' : les trois écartements se gardent');

			$response = $this->put($crop, self::CONDUCT, ['distance' => Crop::DENSITY, 'density' => 12]);

			$this->assertEquals(200, $response['status'], $use.' : '.json_encode($response['body']));
			$this->assertEquals([12.0, NULL, NULL, NULL], [$response['body']['density'], $response['body']['rows'], $response['body']['plantSpacing'], $response['body']['rowSpacing']]);

		}

	}

	/** La frise envoie les champs qu'elle cache, et enregistre comme avant. */
	public function testScreenIsNotJudged(): void {

		$input = ['distance' => Crop::DENSITY, 'density' => '12', 'rows' => '4', 'plantSpacing' => '35', 'rowSpacing' => '45', 'seedling' => Crop::YOUNG_PLANT_BOUGHT, 'seedlingSeeds' => '3'];
		$properties = array_keys($input);

		foreach([Sequence::BED, Sequence::BLOCK] as $use) {
			foreach(['create', 'update'] as $for) {

				$build = function(array $input, ?string $origin) use($use, $for, $properties): array {

					$eCrop = new Crop(['id' => ($for === 'update') ? 1 : NULL, 'sequence' => new Sequence(['use' => $use])] + array_fill_keys($properties, NULL));

					$fw = new \FailWatch();
					$eCrop->build($properties, $input, new \PropertyList($for, $origin));

					return [$fw->ok(), $eCrop->extracts($properties)];

				};

				$this->assertEquals([TRUE, array_replace($input, ['density' => 12.0, 'rows' => NULL, 'plantSpacing' => NULL, 'rowSpacing' => NULL, 'seedlingSeeds' => NULL])], $build($input, 'page'), $use.' '.$for);

				// En écartements, celui que l'utilisation du sol n'emploie pas s'enregistre aussi
				$this->assertEquals([TRUE, array_replace($input, ['distance' => Crop::SPACING, 'density' => NULL, 'rows' => 4, 'plantSpacing' => 35.0, 'rowSpacing' => 45.0, 'seedlingSeeds' => NULL])], $build(['distance' => Crop::SPACING] + $input, 'page'), $use.' '.$for);

				$this->assertFalse($build($input, 'api')[0], 'la même conduite est refusée à l\'API');

			}
		}

		$fw = new \FailWatch();

		$eSequence = new Sequence(['id' => 1, 'cycle' => Sequence::ANNUAL, 'perennialLifetime' => NULL]);
		$eSequence->build(['perennialLifetime'], ['perennialLifetime' => '4'], new \PropertyList('update', 'page'));

		$this->assertEquals([TRUE, NULL], [$fw->ok(), $eSequence['perennialLifetime']]);

	}

}
?>
